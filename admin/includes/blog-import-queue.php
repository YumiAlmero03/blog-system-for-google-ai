<?php
declare(strict_types=1);

require_once __DIR__ . '/blog-import-batches.php';
require_once __DIR__ . '/blog-import-schema.php';
require_once __DIR__ . '/blog-wordpress-stream.php';
require_once __DIR__ . '/blog-import-update.php';

const BLOG_IMPORT_RETAIN_SECONDS = 7 * 86400;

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

function blog_import_queue_stage(PDO $pdo, string $source, string $owner, bool $updateOnly = false): array
{
    blog_import_queue_init($pdo);
    if (!is_file($source) || !is_readable($source) || filesize($source) > BLOG_IMPORT_MAX_BYTES) {
        throw new InvalidArgumentException('Select a WordPress XML file up to 100 MB.');
    }
    $fileHash = hash_file('sha256', $source);
    $hash = $updateOnly ? hash('sha256', 'update-existing:' . $fileHash) : $fileHash;
    $id = bin2hex(random_bytes(24));
    $existing = blog_import_write($pdo, static function () use ($pdo, $hash, $id, $owner, $updateOnly, $fileHash) {
        if ($updateOnly) {
            // Explicit re-imports may be repeated after completion. Concurrent
            // uploads still share one active review or running update.
            $pdo->prepare("UPDATE blog_import_batches SET file_hash=NULL
                WHERE owner=? AND file_hash=? AND status='finished' AND update_source_hash IS NOT NULL")
                ->execute([$owner, $hash]);
        }
        $find = $pdo->prepare('SELECT id FROM blog_import_batches WHERE owner=? AND file_hash=?');
        $find->execute([$owner, $hash]);
        if ($found = $find->fetchColumn()) return $found;
        $pdo->prepare("INSERT INTO blog_import_batches(id,owner,file_hash,update_source_hash,status,created_at,updated_at) VALUES(?,?,?,?,'staging',?,?)")
            ->execute([$id, $owner, $hash, $updateOnly ? $fileHash : null, time(), time()]);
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
        $review = $updateOnly;
        $lookup = $updateOnly ? blog_import_update_lookup($pdo) : null;
        $targets = [];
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
            $id, $flush, $lookup, &$targets, &$chunk, &$bytes, &$seenSources, &$seenSlugs, &$position, &$review
        ): void {
            $seo = $record['wordpressSeo'];
            $review = $review || $seo['bybet'];
            $fallback = $seo['bybet'] && ($seo['title'] !== '_bybet_seo_title' || $seo['description'] !== '_bybet_meta_description');
            $slug = $record['slug'];
            $wpId = $record['wordpressId'];
            $site = preg_replace('~^https?://~i', '', rtrim($record['wordpressSite'], '/'));
            $key = hash('sha256', strtolower($site) . ($wpId === '' ? '|slug:' . $slug : '|id:' . $wpId));
            $stage = $fallback ? 'seo_fallback' : 'waiting';
            $skip = null;
            if (isset($seenSources[$key]) || ($slug !== '' && isset($seenSlugs[$slug]))) {
                $stage = 'duplicate';
                $skip = 'Duplicate WordPress ID or slug in this export.';
            } elseif ($lookup) {
                $target = blog_import_update_target($lookup, $key, $slug);
                if (!$target || isset($targets[$target['id']])) {
                    $stage = 'unmatched';
                    $skip = 'No unique existing blog matches this WordPress ID or slug.';
                } else {
                    $record['updateId'] = $target['id'];
                    $record['updateVersion'] = blog_import_update_version($target);
                    $targets[$target['id']] = true;
                }
            }
            $json = null;
            $images = 0;
            if ($skip === null) {
                $seenSources[$key] = $seenSlugs[$slug] = true;
                if (!$lookup) $images = blog_import_prepare_images($record);
                $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $bytes += strlen($json);
            }
            $now = time();
            $chunk[] = [[
                $id, ++$position, $wpId, $key, mb_substr($record['title'], 0, 160), $slug,
                $skip !== null ? 'skipped' : 'queued', $stage,
                $skip, $images, $now, $now, $skip !== null ? $now : null,
            ], $json];
            if (count($chunk) >= 25 || $bytes >= 1024 * 1024) $flush();
        });
        $flush();
        $emptyUpdate = $updateOnly && !$targets;
        $pdo->prepare("UPDATE blog_import_batches SET status=?,updated_at=?,completed_at=? WHERE id=? AND status='staging'")
            ->execute([$emptyUpdate ? 'finished' : ($review ? 'review' : 'running'), time(), $emptyUpdate ? time() : null, $id]);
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
        SUM(CASE WHEN stage = \'cancelled\' THEN 1 ELSE 0 END) AS cancelled,
        SUM(CASE WHEN stage = \'seo_fallback\' THEN 1 ELSE 0 END) AS fallbacks
        FROM blog_import_items' . ($id === null ? '' : ' WHERE batch_id=?') . ' GROUP BY status');
    $stmt->execute($id === null ? [] : [$id]);
    $stats = array_fill_keys(['total','queued','processing','completed','warnings','skipped','failed',
        'imagesTotal','imagesDownloaded','imagesFailed','cancelled','fallbacks'], 0);
    foreach ($stmt as $row) {
        $status = $row['status'] === 'uploading_images' ? 'processing' : $row['status'];
        $stats[$status] += (int) $row['amount'];
        $stats['total'] += (int) $row['amount'];
        $stats['imagesTotal'] += (int) $row['images'];
        $stats['imagesDownloaded'] += (int) $row['downloaded'];
        $stats['imagesFailed'] += (int) $row['broken'];
        $stats['cancelled'] += (int) $row['cancelled'];
        $stats['fallbacks'] += (int) $row['fallbacks'];
    }
    $stats['completed'] += $stats['warnings'];
    return $stats;
}

// Avoid running the full schema initializer and SQLite integrity scan every four seconds.
function blog_import_status_pdo(bool $requireQueue = true): ?PDO
{
    if (app_database_driver() === 'mysql') $pdo = app_mysql_pdo();
    else {
        if (!is_file(blogs_db_path())) return null;
        $pdo = new PDO('sqlite:' . blogs_db_path(), null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA query_only = ON');
        $pdo->exec('PRAGMA busy_timeout = 3000');
    }
    return !$requireQueue || app_db_has_table($pdo, 'blog_import_payloads') ? $pdo : null;
}

function blog_import_queue_view(?PDO $pdo, string $owner, ?string $id = null, int $page = 1, bool $fallbacksOnly = false): array
{
    $empty = ['ok' => true, 'jobId' => null, 'items' => [], 'history' => []];
    if (!$pdo) return $empty;
    // A read-only dashboard may be opened before the next upload migrates an older database.
    $updateColumn = in_array('update_source_hash', app_db_columns($pdo, 'blog_import_batches'), true)
        ? 'update_source_hash IS NOT NULL' : '0';
    $columns = "id,status,created_at,completed_at,$updateColumn AS update_only";
    $history = $pdo->prepare("SELECT $columns FROM blog_import_batches
        WHERE owner=? ORDER BY CASE WHEN status='finished' THEN 1 ELSE 0 END, created_at DESC,id DESC LIMIT 25");
    $history->execute([$owner]);
    $batches = $history->fetchAll(PDO::FETCH_ASSOC);
    $id ??= $batches[0]['id'] ?? null;
    if (!$id) return $empty;
    $find = $pdo->prepare("SELECT $columns FROM blog_import_batches WHERE id=? AND owner=?");
    $find->execute([$id, $owner]);
    $batch = $find->fetch(PDO::FETCH_ASSOC);
    if (!$batch) throw new InvalidArgumentException('Import is unavailable.');
    $pendingOriginal = 0;
    if ($batch['update_only'] && $batch['status'] === 'review') {
        $pending = $pdo->prepare("SELECT COUNT(*) FROM blog_import_batches u
            JOIN blog_import_batches b ON b.owner=u.owner AND b.file_hash=u.update_source_hash
            JOIN blog_import_items i ON i.batch_id=b.id
            WHERE u.id=? AND b.status='running' AND i.status='queued'");
        $pending->execute([$id]);
        $pendingOriginal = (int) $pending->fetchColumn();
    }
    if (!in_array($id, array_column($batches, 'id'), true)) $batches[] = $batch;
    $stats = blog_import_queue_stats($pdo, $id);
    $fallbacksOnly = $batch['status'] === 'review' && $stats['fallbacks'] > 0 && $fallbacksOnly;
    $visible = $fallbacksOnly ? $stats['fallbacks'] : $stats['total'];
    $pages = max(1, (int) ceil($visible / BLOG_IMPORT_PAGE_SIZE));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * BLOG_IMPORT_PAGE_SIZE;
    $where = $fallbacksOnly ? "stage='seo_fallback'" : "position_no>$offset";
    $limit = BLOG_IMPORT_PAGE_SIZE . ($fallbacksOnly ? " OFFSET $offset" : '');
    $stmt = $pdo->prepare("SELECT id,position_no,source_id,title,slug,status,stage,attempts,last_error,image_error,
        images_total,images_downloaded,images_failed,available_at,post_id FROM blog_import_items
        WHERE batch_id=? AND $where ORDER BY position_no LIMIT $limit");
    $stmt->execute([$id]);
    return [
        'ok' => true, 'queued' => true, 'jobId' => $id, 'status' => $batch['status'], 'history' => $batches,
        'done' => $batch['status'] === 'finished', 'page' => $page, 'pages' => $pages,
        'updateOnly' => (bool) $batch['update_only'], 'pendingOriginal' => $pendingOriginal,
        'fallbacksOnly' => $fallbacksOnly, 'visible' => $visible,
        'retryable' => !$batch['completed_at'] || (int) $batch['completed_at'] + BLOG_IMPORT_RETAIN_SECONDS > time(),
        'total' => $stats['total'], 'imagesTotal' => $stats['imagesTotal'], 'stats' => $stats,
        'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

// A preview reads one private payload on demand. Do not return the raw HTML
// or run any remote image, embed or custom-code processing during review.
function blog_import_queue_review(PDO $pdo, string $owner, string $id, int $item): array
{
    $stmt = $pdo->prepare("SELECT p.record_json,i.source_key,i.slug FROM blog_import_batches b
        JOIN blog_import_items i ON i.batch_id=b.id JOIN blog_import_payloads p ON p.item_id=i.id
        WHERE b.owner=? AND b.id=? AND b.status='review' AND i.id=? AND i.status='queued'");
    $stmt->execute([$owner, $id, $item]);
    $payload = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$payload) throw new InvalidArgumentException('Import preview is unavailable. Refresh the queue.');
    $record = json_decode($payload['record_json'], true, 32, JSON_THROW_ON_ERROR);
    $html = $record['wordpressHtml'];
    if (strlen($html) > 1024 * 1024) throw new InvalidArgumentException('Post HTML exceeds 1 MB.');
    if (isset($record['updateId'])) {
        $target = blog_import_update_target(blog_import_update_lookup($pdo), $payload['source_key'], $payload['slug']);
        if (!blog_import_update_matches($target, $record)) {
            throw new InvalidArgumentException('This blog changed after upload. It will be skipped to protect your edits.');
        }
        $review = blog_import_update_values($record, $target);
        $review['current'] = [
            'slug' => $target['slug'], 'title' => $target['title'], 'seoTitle' => $target['seo_title'],
            'description' => $target['excerpt'], 'content' => $target['content'],
        ];
        // Preview the actual destinations after retaining the existing site's
        // URLs. Only render escaped inline markup, never embeds or scripts.
        require_once __DIR__ . '/blog-renderer.php';
        $html = blog_render_inline_markdown(blog_h($review['content']));
    } else {
        $review = [
            'title' => mb_strcut($record['title'], 0, 160, 'UTF-8'),
            'seoTitle' => normalize_seo_title(mb_strcut($record['seoTitle'], 0, 160, 'UTF-8')),
            'description' => mb_strcut($record['excerpt'], 0, 360, 'UTF-8'),
            'sources' => $record['wordpressSeo'],
            'content' => blog_wordpress_markdown($html, $record['wordpressSite']),
        ];
    }
    $links = [];
    $total = 0;
    foreach (blog_wordpress_document($html)->getElementsByTagName('a') as $anchor) {
        $url = blog_wordpress_link_url($anchor->getAttribute('href'));
        if ($url === '' || ++$total > 200) continue;
        $image = $anchor->getElementsByTagName('img')->item(0);
        $label = trim($anchor->textContent) ?: ($image?->getAttribute('alt') ?? '');
        $links[] = ['url' => $url, 'label' => mb_substr($label, 0, 200), 'image' => (bool) $image,
            'nofollow' => blog_wordpress_nofollow($anchor)];
    }
    $review['oversized'] = strlen($review['content']) > 60000;
    $review['content'] = mb_strcut($review['content'], 0, 60000, 'UTF-8');
    return ['ok' => true, 'review' => $review + [
        'permalink' => $record['wordpressLink'],
        'links' => $links, 'linksTotal' => $total,
    ]];
}

// Called under the same short write lock as the final item transition.
function blog_import_queue_finish(PDO $pdo, string $id): void
{
    $stmt = $pdo->prepare("UPDATE blog_import_batches SET status='finished',completed_at=?,updated_at=?,refresh_pending=1
        WHERE id=? AND status IN ('running','updating','paused','review') AND NOT EXISTS
        (SELECT 1 FROM blog_import_items WHERE batch_id=? AND status IN ('queued','processing','uploading_images'))");
    $stmt->execute([time(), time(), $id, $id]);
}

function blog_import_queue_control(PDO $pdo, string $owner, string $id, string $action, ?int $item = null): void
{
    blog_import_write($pdo, static function () use ($pdo, $owner, $id, $action, $item): void {
        $find = $pdo->prepare('SELECT status,completed_at,update_source_hash FROM blog_import_batches WHERE id=? AND owner=?');
        $find->execute([$id, $owner]);
        $batch = $find->fetch(PDO::FETCH_ASSOC);
        if (!$batch || $batch['status'] === 'staging') throw new InvalidArgumentException('Import is unavailable.');
        $now = time();
        $status = $batch['status'];
        if ($status === 'review' && !in_array($action, ['start', 'cancel'], true)) {
            throw new InvalidArgumentException('Review the posts and select Start Queue to begin.');
        }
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
            if ($action === 'start' && $batch['update_source_hash'] && in_array($status, ['review','finished'], true)) {
                // Do not let a worker create the remaining unmatched posts from
                // an earlier upload when the admin starts an existing-only run.
                $pdo->prepare("UPDATE blog_import_batches SET status='paused',updated_at=?
                    WHERE owner=? AND file_hash=? AND status='running'")
                    ->execute([$now, $owner, $batch['update_source_hash']]);
            }
            if ($action === 'start' || $status !== 'paused') $status = 'running';
        } else {
            throw new InvalidArgumentException('Invalid queue action.');
        }
        // Pre-upgrade daemons only claim 'running'. Never let an old worker
        // route a reviewed update through its regular insert/upsert path.
        if ($batch['update_source_hash'] && $status === 'running') $status = 'updating';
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
            WHERE status='finished' AND completed_at<=?
            AND EXISTS (SELECT 1 FROM blog_import_items i JOIN blog_import_payloads p ON p.item_id=i.id WHERE i.batch_id=blog_import_batches.id
                AND (i.status IN ('failed','warnings') OR i.stage='cancelled')) LIMIT 5");
        $expired->execute([time() - BLOG_IMPORT_RETAIN_SECONDS]);
        foreach ($expired->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $pdo->prepare('DELETE FROM blog_import_payloads WHERE item_id IN (SELECT id FROM blog_import_items WHERE batch_id=?)')->execute([$id]);
            $pdo->prepare('UPDATE blog_import_batches SET file_hash=NULL WHERE id=?')->execute([$id]);
        }
    });
    blog_import_jobs_init($pdo);
}
