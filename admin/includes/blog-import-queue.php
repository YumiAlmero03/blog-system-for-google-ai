<?php
declare(strict_types=1);

require_once __DIR__ . '/blog-import-batches.php';
require_once __DIR__ . '/blog-import-schema.php';
require_once __DIR__ . '/blog-wordpress-stream.php';

const BLOG_IMPORT_RETAIN_SECONDS = 7 * 86400;
const BLOG_IMPORT_PAGE_SIZE = 20;

// Serialize short state transitions using the application's MySQL write lock
// or SQLite BEGIN IMMEDIATE. Never call a downloader inside this callback.
function blog_import_write(PDO $pdo, callable $action): mixed
{
    app_db_begin_write($pdo);
    try {
        $result = $action();
        app_db_commit_write($pdo);
        return $result;
    } catch (Throwable $error) {
        app_db_rollback_write($pdo);
        throw $error;
    }
}

function blog_import_prepare_images(array &$record): int
{
    $site = $record['wordpressSite'];
    $urls = [];
    $missing = (int) $record['missingThumbnail'];
    $add = static function (string $url) use (&$urls, &$missing): void {
        if (isset($urls[$url]) || str_starts_with($url, '/uploads/blogs/')) return;
        if (!preg_match('~^https?://~i', $url) || strlen($url) > 2048 || count($urls) >= 256) $missing++;
        else $urls[$url] = true;
    };
    if ($record['featuredImage'] !== '') {
        $record['featuredImage'] = blog_wordpress_image_url($record['featuredImage'], $site);
        $add($record['featuredImage']);
    }
    if (stripos($record['wordpressHtml'], '<img') !== false) {
        $doc = blog_wordpress_document($record['wordpressHtml']);
        foreach ($doc->getElementsByTagName('img') as $image) $add(blog_wordpress_image_source($image, $site));
    }
    // Some WordPress plugins export inline Markdown without an <img> tag.
    if (str_contains($record['wordpressHtml'], '![')) {
        preg_replace_callback('~!\[[^\]]*\]\((https?://[^\s)]+)\)~i', static function ($match) use ($add) {
            $add(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $match[0];
        }, $record['wordpressHtml']);
    }
    $record['imageUrls'] = array_keys($urls);
    $record['missingImages'] = $missing;
    return count($urls) + $missing;
}

function blog_import_queue_stage(PDO $pdo, string $source, string $owner): array
{
    blog_import_queue_init($pdo);
    if (!is_file($source) || !is_readable($source) || filesize($source) > BLOG_IMPORT_MAX_BYTES) {
        throw new InvalidArgumentException('Select a WordPress XML file up to 100 MB.');
    }
    $hash = hash_file('sha256', $source);
    $id = bin2hex(random_bytes(24));
    $existing = blog_import_write($pdo, static function () use ($pdo, $hash, $id, $owner) {
        $find = $pdo->prepare('SELECT id FROM blog_import_batches WHERE owner=? AND file_hash=?');
        $find->execute([$owner, $hash]);
        if ($found = $find->fetchColumn()) return $found;
        $pdo->prepare("INSERT INTO blog_import_batches(id,owner,file_hash,status,created_at,updated_at) VALUES(?,?,?,'staging',?,?)")
            ->execute([$id, $owner, $hash, time(), time()]);
        return null;
    });
    if ($existing) return blog_import_queue_view($pdo, $owner, $existing) + ['reused' => true];

    try {
        $insert = $pdo->prepare('INSERT INTO blog_import_items
            (batch_id,position_no,source_id,source_key,title,slug,status,stage,last_error,images_total,created_at,updated_at,completed_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $payload = $pdo->prepare("INSERT INTO blog_import_payloads(item_id,record_json,image_map) VALUES(?,?,'{}')");
        $chunk = $seenSources = $seenSlugs = [];
        $bytes = $position = 0;
        // The batch remains invisible to workers until the last chunk commits.
        $flush = static function () use ($pdo, $insert, $payload, &$chunk, &$bytes): void {
            if (!$chunk) return;
            $pdo->beginTransaction();
            try {
                foreach ($chunk as [$row, $json]) {
                    $insert->execute($row);
                    if ($json !== null) $payload->execute([$pdo->lastInsertId(), $json]);
                }
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            $chunk = [];
            $bytes = 0;
        };
        blog_wordpress_stream($source, static function (array $record) use (
            $id, $flush, &$chunk, &$bytes, &$seenSources, &$seenSlugs, &$position
        ): void {
            $slug = $record['slug'];
            $wpId = $record['wordpressId'];
            $site = preg_replace('~^https?://~i', '', rtrim($record['wordpressSite'], '/'));
            $key = hash('sha256', strtolower($site) . ($wpId === '' ? '|slug:' . $slug : '|id:' . $wpId));
            $duplicate = isset($seenSources[$key]) || ($slug !== '' && isset($seenSlugs[$slug]));
            $json = null;
            $images = 0;
            if (!$duplicate) {
                $seenSources[$key] = $seenSlugs[$slug] = true;
                $images = blog_import_prepare_images($record);
                $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $bytes += strlen($json);
            }
            $now = time();
            $chunk[] = [[
                $id, ++$position, $wpId, $key, mb_substr($record['title'], 0, 160), $slug,
                $duplicate ? 'skipped' : 'queued', $duplicate ? 'duplicate' : 'waiting',
                $duplicate ? 'Duplicate WordPress ID or slug in this export.' : null, $images, $now, $now, $duplicate ? $now : null,
            ], $json];
            if (count($chunk) >= 25 || $bytes >= 1024 * 1024) $flush();
        });
        $flush();
        $pdo->prepare("UPDATE blog_import_batches SET status='running',updated_at=? WHERE id=? AND status='staging'")
            ->execute([time(), $id]);
    } catch (Throwable $error) {
        $pdo->prepare("DELETE FROM blog_import_batches WHERE id=? AND status='staging'")->execute([$id]);
        throw $error;
    }
    return blog_import_queue_view($pdo, $owner, $id);
}

function blog_import_queue_stats(PDO $pdo, ?string $id = null): array
{
    $stmt = $pdo->prepare('SELECT status,COUNT(*) AS amount,SUM(images_total) AS images,
        SUM(images_downloaded) AS downloaded,SUM(images_failed) AS broken,
        SUM(CASE WHEN stage = \'cancelled\' THEN 1 ELSE 0 END) AS cancelled
        FROM blog_import_items' . ($id === null ? '' : ' WHERE batch_id=?') . ' GROUP BY status');
    $stmt->execute($id === null ? [] : [$id]);
    $stats = array_fill_keys(['total','queued','processing','completed','warnings','skipped','failed',
        'imagesTotal','imagesDownloaded','imagesFailed','cancelled'], 0);
    foreach ($stmt as $row) {
        $status = $row['status'] === 'uploading_images' ? 'processing' : $row['status'];
        $stats[$status] += (int) $row['amount'];
        $stats['total'] += (int) $row['amount'];
        $stats['imagesTotal'] += (int) $row['images'];
        $stats['imagesDownloaded'] += (int) $row['downloaded'];
        $stats['imagesFailed'] += (int) $row['broken'];
        $stats['cancelled'] += (int) $row['cancelled'];
    }
    $stats['completed'] += $stats['warnings'];
    return $stats;
}

// Avoid running the full schema initializer and SQLite integrity scan every four seconds.
function blog_import_status_pdo(): ?PDO
{
    if (app_database_driver() === 'mysql') $pdo = app_mysql_pdo();
    else {
        if (!is_file(blogs_db_path())) return null;
        $pdo = new PDO('sqlite:' . blogs_db_path(), null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA query_only = ON');
        $pdo->exec('PRAGMA busy_timeout = 3000');
    }
    return app_db_has_table($pdo, 'blog_import_payloads') ? $pdo : null;
}

function blog_import_queue_view(?PDO $pdo, string $owner, ?string $id = null, int $page = 1): array
{
    $empty = ['ok' => true, 'jobId' => null, 'items' => [], 'history' => []];
    if (!$pdo) return $empty;
    $history = $pdo->prepare("SELECT id,status,created_at,completed_at FROM blog_import_batches
        WHERE owner=? ORDER BY CASE WHEN status='finished' THEN 1 ELSE 0 END, created_at DESC,id DESC LIMIT 25");
    $history->execute([$owner]);
    $batches = $history->fetchAll(PDO::FETCH_ASSOC);
    $id ??= $batches[0]['id'] ?? null;
    if (!$id) return $empty;
    $find = $pdo->prepare('SELECT id,status,created_at,completed_at FROM blog_import_batches WHERE id=? AND owner=?');
    $find->execute([$id, $owner]);
    $batch = $find->fetch(PDO::FETCH_ASSOC);
    if (!$batch) throw new InvalidArgumentException('Import is unavailable.');
    if (!in_array($id, array_column($batches, 'id'), true)) $batches[] = $batch;
    $stats = blog_import_queue_stats($pdo, $id);
    $pages = max(1, (int) ceil($stats['total'] / BLOG_IMPORT_PAGE_SIZE));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * BLOG_IMPORT_PAGE_SIZE;
    $stmt = $pdo->prepare('SELECT id,position_no,source_id,title,slug,status,stage,attempts,last_error,image_error,
        images_total,images_downloaded,images_failed,available_at,post_id FROM blog_import_items
        WHERE batch_id=? AND position_no>? ORDER BY position_no LIMIT ' . BLOG_IMPORT_PAGE_SIZE);
    $stmt->execute([$id, $offset]);
    return [
        'ok' => true, 'queued' => true, 'jobId' => $id, 'status' => $batch['status'], 'history' => $batches,
        'done' => $batch['status'] === 'finished', 'page' => $page, 'pages' => $pages,
        'retryable' => !$batch['completed_at'] || (int) $batch['completed_at'] + BLOG_IMPORT_RETAIN_SECONDS > time(),
        'total' => $stats['total'], 'imagesTotal' => $stats['imagesTotal'], 'stats' => $stats,
        'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

// Called under the same short write lock as the final item transition.
function blog_import_queue_finish(PDO $pdo, string $id): void
{
    $stmt = $pdo->prepare("UPDATE blog_import_batches SET status='finished',completed_at=?,updated_at=?,refresh_pending=1
        WHERE id=? AND status IN ('running','paused') AND NOT EXISTS
        (SELECT 1 FROM blog_import_items WHERE batch_id=? AND status IN ('queued','processing','uploading_images'))");
    $stmt->execute([time(), time(), $id, $id]);
}

function blog_import_queue_control(PDO $pdo, string $owner, string $id, string $action, ?int $item = null): void
{
    blog_import_write($pdo, static function () use ($pdo, $owner, $id, $action, $item): void {
        $find = $pdo->prepare('SELECT status,completed_at FROM blog_import_batches WHERE id=? AND owner=?');
        $find->execute([$id, $owner]);
        $batch = $find->fetch(PDO::FETCH_ASSOC);
        if (!$batch || $batch['status'] === 'staging') throw new InvalidArgumentException('Import is unavailable.');
        $now = time();
        $status = $batch['status'];
        if ($action === 'pause' || $action === 'resume') {
            if ($status === 'finished') return;
            $status = $action === 'pause' ? 'paused' : 'running';
        } elseif ($action === 'cancel') {
            $pdo->prepare("UPDATE blog_import_items SET status='skipped',stage='cancelled',last_error='Cancelled by administrator.',
                completed_at=?,updated_at=? WHERE batch_id=? AND status='queued'")->execute([$now, $now, $id]);
            blog_import_queue_finish($pdo, $id);
            return;
        } elseif (in_array($action, ['start', 'retry_failed', 'retry_item'], true)) {
            if ($batch['completed_at'] && (int) $batch['completed_at'] + BLOG_IMPORT_RETAIN_SECONDS <= $now) {
                throw new InvalidArgumentException('Retry data has expired. Upload the export again.');
            }
            $condition = match ($action) {
                'start' => "stage='cancelled'",
                'retry_failed' => "status='failed'",
                'retry_item' => "id=? AND status IN ('failed','warnings')",
            };
            $stmt = $pdo->prepare("UPDATE blog_import_items SET status='queued',stage='waiting',attempts=0,
                available_at=0,last_error=NULL,image_error=NULL,images_failed=0,completed_at=NULL,updated_at=?
                WHERE batch_id=? AND $condition AND EXISTS (SELECT 1 FROM blog_import_payloads WHERE item_id=blog_import_items.id)");
            $stmt->execute($action === 'retry_item' ? [$now, $id, $item] : [$now, $id]);
            if (!$stmt->rowCount() && ($action !== 'start' || $status === 'finished')) return;
            if ($action === 'start' || $status !== 'paused') $status = 'running';
        } else {
            throw new InvalidArgumentException('Invalid queue action.');
        }
        $pdo->prepare('UPDATE blog_import_batches SET status=?,updated_at=?,completed_at=NULL WHERE id=?')->execute([$status, $now, $id]);
    });
}

function blog_import_queue_cleanup(PDO $pdo): void
{
    $pdo->prepare("DELETE FROM blog_import_batches WHERE status='staging' AND updated_at<?")->execute([time() - 3600]);
    // Completed posts drop their payload immediately. Retain only retryable
    // payloads for seven days after a batch ends. Never expire live or paused work.
    blog_import_write($pdo, static function () use ($pdo): void {
        $expired = $pdo->prepare("SELECT id FROM blog_import_batches
            WHERE status='finished' AND completed_at<=? AND file_hash IS NOT NULL
            AND EXISTS (SELECT 1 FROM blog_import_items i WHERE i.batch_id=blog_import_batches.id
                AND (i.status IN ('failed','warnings') OR i.stage='cancelled')) LIMIT 5");
        $expired->execute([time() - BLOG_IMPORT_RETAIN_SECONDS]);
        foreach ($expired->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $pdo->prepare('DELETE FROM blog_import_payloads WHERE item_id IN (SELECT id FROM blog_import_items WHERE batch_id=?)')->execute([$id]);
            $pdo->prepare('UPDATE blog_import_batches SET file_hash=NULL WHERE id=?')->execute([$id]);
        }
    });
    blog_import_jobs_init($pdo);
}
