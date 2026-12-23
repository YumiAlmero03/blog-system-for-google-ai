<?php
declare(strict_types=1);

require_once __DIR__ . '/blog-import-queue.php';

const BLOG_IMPORT_LEASE_SECONDS = 120;
const BLOG_IMPORT_MAX_ATTEMPTS = 3;

final class BlogImportLeaseLost extends RuntimeException {}

// Called with the write lock held, including when recovering a dead worker.
function blog_import_queue_failure(PDO $pdo, array $item, string $message): string
{
    $now = time();
    $attempt = (int) $item['attempts'];
    $failed = $attempt >= BLOG_IMPORT_MAX_ATTEMPTS;
    $status = $failed ? 'failed' : 'queued';
    $stmt = $pdo->prepare('UPDATE blog_import_items SET status=?,stage=?,last_error=?,updated_at=?,
        available_at=?,completed_at=?,lock_token=NULL,lease_until=NULL WHERE id=? AND lock_token=?');
    $stmt->execute([$status, $failed ? 'failed' : 'retry', mb_substr($message, 0, 500), $now,
        $failed ? 0 : $now + 15 * (2 ** ($attempt - 1)), $failed ? $now : null, $item['id'], $item['lock_token']]);
    if (!$stmt->rowCount()) throw new BlogImportLeaseLost();
    if ($failed) {
        blog_import_log_failure($pdo, $item['batch_id'], (int) $item['position_no'], $item, $message);
        blog_import_queue_finish($pdo, $item['batch_id']);
    }
    return $status;
}

function blog_import_queue_claim(PDO $pdo, int $concurrency = 1): ?array
{
    return blog_import_write($pdo, static function () use ($pdo, $concurrency): ?array {
        $now = time();
        $expired = $pdo->prepare('SELECT id,batch_id,position_no,title,slug,attempts,lock_token FROM blog_import_items WHERE lease_until<=? LIMIT 16');
        $expired->execute([$now]);
        foreach ($expired->fetchAll(PDO::FETCH_ASSOC) as $row) {
            blog_import_queue_failure($pdo, $row, 'Worker lease expired.');
        }
        $busy = (int) $pdo->query('SELECT COUNT(*) FROM blog_import_items WHERE lease_until IS NOT NULL')->fetchColumn();
        if ($busy >= max(1, min(8, $concurrency))) return null;
        // Also exclude the same source or slug being imported from another export.
        $find = $pdo->prepare("SELECT i.*,b.update_source_hash FROM blog_import_items i JOIN blog_import_batches b ON b.id=i.batch_id
            WHERE b.status IN ('running','updating') AND i.status='queued' AND i.available_at<=?
            AND NOT EXISTS (SELECT 1 FROM blog_import_items active WHERE active.lease_until IS NOT NULL
                AND (active.slug=i.slug OR active.source_key=i.source_key))
            ORDER BY i.available_at,i.id LIMIT 1");
        $find->execute([$now]);
        $item = $find->fetch(PDO::FETCH_ASSOC);
        if (!$item) return null;
        $item['lock_token'] = bin2hex(random_bytes(24));
        $item['attempts'] = (int) $item['attempts'] + 1;
        $item['status'] = 'processing';
        $item['stage'] = 'preparing';
        $item['lease_until'] = $now + BLOG_IMPORT_LEASE_SECONDS;
        $claim = $pdo->prepare("UPDATE blog_import_items SET status='processing',stage='preparing',
            attempts=attempts+1,lock_token=?,lease_until=?,updated_at=? WHERE id=? AND status='queued'");
        $claim->execute([$item['lock_token'], $item['lease_until'], $now, $item['id']]);
        return $claim->rowCount() === 1 ? $item : null;
    });
}

// A suspended worker must never be able to save after another has reclaimed its item.
function blog_import_owned_write(PDO $pdo, array $item, callable $save): mixed
{
    return blog_import_write($pdo, static function () use ($pdo, $item, $save) {
        $now = time();
        $guard = $pdo->prepare('UPDATE blog_import_items SET lease_until=?,updated_at=?
            WHERE id=? AND lock_token=? AND lease_until>?');
        $guard->execute([$now + BLOG_IMPORT_LEASE_SECONDS, $now, $item['id'], $item['lock_token'], $now]);
        if (!$guard->rowCount()) throw new BlogImportLeaseLost();
        return $save();
    });
}

// Resolve identity and persist the base post in the same transaction as the
// checkpoint. A retry after this commit resumes images without rewriting edits.
function blog_import_queue_save_post(PDO $pdo, array $item, array $record): ?string
{
    $lookup = $pdo->prepare('SELECT post_id FROM blog_import_sources WHERE source_key=?');
    $lookup->execute([$item['source_key']]);
    $mapped = $lookup->fetchColumn();
    if ($mapped !== false && $item['post_id'] === $mapped) return $mapped;
    $slug = $item['slug'];
    $lookup = $pdo->prepare('SELECT p.id,p.slug,p.featured_image,s.source_key FROM blog_posts p
        LEFT JOIN blog_import_sources s ON s.post_id=p.id WHERE p.slug=? OR p.id=? OR p.id=?');
    $lookup->execute([$slug, $slug, $mapped ?: null]);
    $postId = $mapped !== false ? $mapped : $slug;
    foreach ($lookup->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (($row['source_key'] !== null && $row['source_key'] !== $item['source_key'])
            || ($mapped !== false && $row['id'] !== $mapped)
            || ($mapped === false && $row['slug'] !== $slug)) return null;
        $postId = $row['id'];
        if ($record['missingThumbnail'] || !str_starts_with($record['featuredImage'], '/uploads/blogs/')) {
            $record['featuredImage'] = $row['featured_image'];
        }
    }
    // The existing storage layer limits these fields by bytes. Keep UTF-8
    // characters whole at the boundary (in particular for generated excerpts).
    foreach (['title'=>160, 'seoTitle'=>160, 'focusKeyphrase'=>160, 'author'=>80, 'excerpt'=>360] as $key => $limit) {
        $record[$key] = mb_strcut(trim($record[$key]), 0, $limit, 'UTF-8');
    }
    $record['date'] = blog_format_date_label($record['publishedAt'] ?? $record['scheduledAt'] ?? $record['createdAt']);
    foreach ($record['wordpressCategories'] as $name) {
        if ($category = normalize_blog_category_name($name)) {
            $record['category'] = $category;
            break;
        }
    }
    $previous = $GLOBALS['blog_import_defer_side_effects'] ?? false;
    $GLOBALS['blog_import_defer_side_effects'] = true;
    try {
        $result = blog_import_record($pdo, $record, true, [], $postId);
    } finally {
        $GLOBALS['blog_import_defer_side_effects'] = $previous;
    }
    if ($result === 'skipped') return null;
    if ($result === 'failed') throw new InvalidArgumentException('Invalid title, slug or content exceeding the editor limit.');
    if ($mapped === false) {
        $pdo->prepare('INSERT INTO blog_import_sources(source_key,post_id) VALUES(?,?)')->execute([$item['source_key'], $postId]);
    }
    $pdo->prepare('DELETE FROM blog_post_categories WHERE post_id=?')->execute([$postId]);
    $assign = $pdo->prepare('INSERT OR IGNORE INTO blog_post_categories(post_id,category_id) SELECT ?,id FROM blog_categories WHERE name=?');
    foreach ($record['wordpressCategories'] as $name) {
        $category = normalize_blog_category_name($name);
        if ($category === null) continue;
        blog_taxonomy_import_category($pdo, $category);
        $assign->execute([$postId, $category]);
    }
    $pdo->prepare("UPDATE blog_import_items SET post_id=?,stage='saved' WHERE id=?")->execute([$postId, $item['id']]);
    return $postId;
}

function blog_import_queue_complete(PDO $pdo, array $item, string $status, ?string $error = null): string
{
    $now = time();
    $pdo->prepare('UPDATE blog_import_items SET status=?,stage=?,last_error=?,completed_at=?,updated_at=?,
        lock_token=NULL,lease_until=NULL WHERE id=?')->execute([$status, $status, $error, $now, $now, $item['id']]);
    if ($status !== 'warnings') {
        $pdo->prepare('DELETE FROM blog_import_payloads WHERE item_id=?')->execute([$item['id']]);
    }
    blog_import_queue_finish($pdo, $item['batch_id']);
    return $status;
}

// An update must never fall through to the normal importer's insert/upsert.
// Prepare outside the write lock, then check the exact reviewed row again.
function blog_import_queue_update_existing(PDO $pdo, array $item, array $record): string
{
    $post = blog_import_update_target(blog_import_update_lookup($pdo), $item['source_key'], $item['slug']);
    $values = null;
    if (blog_import_update_matches($post, $record)) {
        $values = blog_import_update_values($record, $post);
        if ($values['title'] === '' || trim($values['content']) === '' || strlen($values['content']) > 60000) {
            throw new InvalidArgumentException('Invalid title or article content. Existing blog left unchanged.');
        }
    }
    $status = blog_import_owned_write($pdo, $item, static function () use ($pdo, $item, $record, $values) {
        $current = blog_import_update_target(blog_import_update_lookup($pdo, true), $item['source_key'], $item['slug']);
        if (!$values || !blog_import_update_matches($current, $record)) {
            return blog_import_queue_complete($pdo, $item, 'skipped', 'Blog changed or was removed after upload. Review a fresh update.');
        }
        if ($current['title'] !== $values['title'] || $current['seo_title'] !== $values['seoTitle']
            || $current['excerpt'] !== $values['description'] || $current['content'] !== $values['content']) {
            $pdo->prepare('UPDATE blog_posts SET title=?,seo_title=?,excerpt=?,content=?,updated_at=? WHERE id=?')
                ->execute([$values['title'], $values['seoTitle'], $values['description'], $values['content'], time(), $current['id']]);
        }
        $pdo->prepare('UPDATE blog_import_items SET post_id=?,slug=? WHERE id=?')
            ->execute([$current['id'], $current['slug'], $item['id']]);
        return blog_import_queue_complete($pdo, $item, 'completed');
    });
    if ($status === 'completed') blog_clear_api_cache();
    return $status;
}

function blog_import_queue_run_item(PDO $pdo, array $item, ?callable $localize = null): string
{
    $localize ??= 'blog_import_localize_remote_image';
    $payload = $pdo->prepare('SELECT record_json,image_map FROM blog_import_payloads WHERE item_id=?');
    $payload->execute([$item['id']]);
    $data = $payload->fetch(PDO::FETCH_ASSOC);
    $payload->closeCursor();
    if (!$data) throw new RuntimeException('Staged post is unavailable.');
    $record = json_decode($data['record_json'], true, 32, JSON_THROW_ON_ERROR);
    $map = json_decode($data['image_map'], true, 32, JSON_THROW_ON_ERROR);
    unset($data);
    if (strlen($record['wordpressHtml']) > 1024 * 1024) throw new InvalidArgumentException('Post HTML exceeds 1 MB.');
    if (!empty($item['update_source_hash']) || isset($record['updateId'])) {
        return blog_import_queue_update_existing($pdo, $item, $record);
    }
    $record['content'] = blog_wordpress_markdown($record['wordpressHtml'], $record['wordpressSite']);
    unset($record['wordpressHtml']);
    $failed = (int) $record['missingImages'];
    $warning = $failed ? "Missing or invalid image URLs, or images beyond the per-post limit ($failed)." : null;
    $postId = blog_import_owned_write($pdo, $item, static function () use ($pdo, $item, $record, $map, $failed, $warning) {
        $postId = blog_import_queue_save_post($pdo, $item, $record);
        if ($postId === null) {
            blog_import_queue_complete($pdo, $item, 'skipped', 'Slug belongs to a different post.');
        } elseif (!$item['images_total']) {
            blog_import_queue_complete($pdo, $item, 'completed');
        } else {
            if ($warning !== null) {
                blog_import_log_failure($pdo, $item['batch_id'], (int) $item['position_no'], $item, $warning, '');
            }
            if ($item['post_id'] === null && $record['featuredImage'] !== '') {
                // On retry, only replace the featured image if nobody changed it since the initial save.
                $find = $pdo->prepare('SELECT featured_image FROM blog_posts WHERE id=?');
                $find->execute([$postId]);
                $pdo->prepare('UPDATE blog_import_payloads SET original_featured=? WHERE item_id=?')
                    ->execute([$find->fetchColumn(), $item['id']]);
            }
            $pdo->prepare("UPDATE blog_import_items SET status='uploading_images',stage='images',images_downloaded=?,
                images_failed=?,image_error=?,last_error=NULL WHERE id=?")->execute([count($map), $failed, $warning, $item['id']]);
        }
        return $postId;
    });
    if ($postId === null) return 'skipped';
    blog_clear_api_cache();
    if (!$item['images_total']) return 'completed';

    foreach ($record['imageUrls'] as $index => $url) {
        if (isset($map[$url])) continue;
        // No open transaction, row lock, cursor or advisory lock during DNS / HTTP.
        $imageError = null;
        try {
            $map[$url] = $localize($url);
        } catch (Throwable $error) {
            $failed++;
            $imageError = $warning = 'Image ' . ($index + 1) . ' — ' . mb_substr($error->getMessage(), 0, 300);
        }
        blog_import_owned_write($pdo, $item, static function () use ($pdo, $item, $map, $failed, $warning, $imageError, $url): void {
            if ($imageError !== null) {
                blog_import_log_failure($pdo, $item['batch_id'], (int) $item['position_no'], $item, $imageError, $url);
            }
            $pdo->prepare('UPDATE blog_import_payloads SET image_map=? WHERE item_id=?')
                ->execute([json_encode($map, JSON_THROW_ON_ERROR), $item['id']]);
            $pdo->prepare('UPDATE blog_import_items SET images_downloaded=?,images_failed=?,image_error=? WHERE id=?')
                ->execute([count($map), $failed, $warning, $item['id']]);
        });
    }

    // Only localize image references still present. Never overwrite text an
    // administrator edited while the worker was waiting for remote images.
    $status = blog_import_owned_write($pdo, $item, static function () use ($pdo, $item, $record, $map, $failed, $postId) {
        $find = $pdo->prepare('SELECT p.content,p.featured_image,d.original_featured FROM blog_posts p
            JOIN blog_import_payloads d ON d.item_id=? WHERE p.id=?' . (app_db_is_mysql($pdo) ? ' FOR UPDATE' : ''));
        $find->execute([$item['id'], $postId]);
        $current = $find->fetch(PDO::FETCH_ASSOC);
        if (!$current) throw new RuntimeException('The imported post was removed.');
        $content = preg_replace_callback('~(!\[[^\]]*\]\()([^\s)]+)\)~',
            static fn(array $m): string => $m[1] . ($map[$m[2]] ?? $m[2]) . ')', $current['content']);
        $featured = $current['featured_image'];
        if ($featured === $current['original_featured']) $featured = $map[$record['featuredImage']] ?? $featured;
        $pdo->prepare('UPDATE blog_posts SET content=?,featured_image=? WHERE id=?')->execute([$content, $featured, $postId]);
        return blog_import_queue_complete($pdo, $item, $failed ? 'warnings' : 'completed');
    });
    blog_clear_api_cache();
    return $status;
}

function blog_import_queue_refresh(PDO $pdo): void
{
    $batch = $pdo->query("SELECT id,completed_at FROM blog_import_batches WHERE refresh_pending=1 AND status='finished' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$batch) return;
    require_once __DIR__ . '/indexing-queue.php';
    require_once __DIR__ . '/blog-sitemap.php';
    indexing_content_changed($pdo, 'blog');
    blog_sitemap_auto_refresh($pdo);
    $pdo->prepare('UPDATE blog_import_batches SET refresh_pending=0 WHERE id=? AND completed_at=?')
        ->execute([$batch['id'], $batch['completed_at']]);
}

// Exactly one claim per invocation. The CLI controls polling and run duration.
function blog_import_queue_process(PDO $pdo, int $concurrency = 1, ?callable $localize = null): ?array
{
    $item = blog_import_queue_claim($pdo, $concurrency);
    if ($item) {
        try {
            try {
                $status = blog_import_queue_run_item($pdo, $item, $localize);
            } catch (BlogImportLeaseLost $error) {
                throw $error;
            } catch (Throwable $error) {
                error_log('Import item ' . $item['id'] . ' failed: ' . $error->getMessage());
                $message = $error instanceof PDOException ? 'Database write failed. Check the worker log.' : $error->getMessage();
                $status = blog_import_owned_write($pdo, $item, static fn() => blog_import_queue_failure($pdo, $item, $message));
            }
        } catch (BlogImportLeaseLost $error) {
            $status = 'lease_lost';
        }
    }
    blog_import_queue_refresh($pdo);
    return $item ? ['batch' => $item['batch_id'], 'item' => $item['id'], 'attempt' => $item['attempts'], 'status' => $status] : null;
}
