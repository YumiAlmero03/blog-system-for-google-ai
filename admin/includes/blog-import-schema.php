<?php
declare(strict_types=1);
require_once __DIR__ . '/blog-import-failures.php';

// Separate from the session-bound ZIP/JSON jobs and the prototype's unleased
// image/post rows. Never replay a legacy row whose source identity is unknown.
function blog_import_queue_init(PDO $pdo): void
{
    blog_import_failures_init($pdo);
    if (app_db_has_table($pdo, 'blog_import_payloads')) {
        if (in_array('update_source_hash', app_db_columns($pdo, 'blog_import_batches'), true)) return;
        $upgrade = static function (PDO $pdo): void {
            if (!in_array('update_source_hash', app_db_columns($pdo, 'blog_import_batches'), true)) {
                $pdo->exec('ALTER TABLE blog_import_batches ADD COLUMN update_source_hash VARCHAR(64)');
            }
        };
        if (app_db_is_mysql($pdo)) {
            app_mysql_schema($pdo, 'blog-import', $upgrade);
        } else {
            app_db_begin_write($pdo);
            try {
                $upgrade($pdo);
                app_db_commit_write($pdo);
            } catch (Throwable $error) {
                app_db_rollback_write($pdo);
                throw $error;
            }
        }
        return;
    }
    $create = static function (PDO $pdo): void {
        $mysql = app_db_is_mysql($pdo);
        $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin' : '';
        $serial = $mysql ? 'BIGINT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_import_batches (
            id VARCHAR(48) PRIMARY KEY, owner VARCHAR(64) NOT NULL, file_hash VARCHAR(64), update_source_hash VARCHAR(64),
            status VARCHAR(16) NOT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            completed_at BIGINT, refresh_pending INTEGER NOT NULL DEFAULT 0,
            UNIQUE(owner, file_hash)
        )" . $options);
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_import_items (
            id $serial, batch_id VARCHAR(48) NOT NULL, position_no INTEGER NOT NULL,
            source_id VARCHAR(20) NOT NULL, source_key VARCHAR(64) NOT NULL, post_id VARCHAR(128),
            title TEXT NOT NULL, slug VARCHAR(96) NOT NULL,
            status VARCHAR(24) NOT NULL, stage VARCHAR(24) NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0, available_at BIGINT NOT NULL DEFAULT 0,
            lock_token VARCHAR(48), lease_until BIGINT, last_error TEXT, image_error TEXT,
            images_total INTEGER NOT NULL DEFAULT 0, images_downloaded INTEGER NOT NULL DEFAULT 0,
            images_failed INTEGER NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, completed_at BIGINT,
            UNIQUE(batch_id, position_no),
            FOREIGN KEY (batch_id) REFERENCES blog_import_batches(id) ON DELETE CASCADE
        )" . $options);
        $pdo->exec('CREATE INDEX IF NOT EXISTS import_items_due ON blog_import_items(status,available_at,id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS import_items_lease ON blog_import_items(lease_until)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS import_items_batch ON blog_import_items(batch_id,status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS import_items_source ON blog_import_items(source_key,status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS import_items_slug ON blog_import_items(slug,status)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_import_sources (
            source_key VARCHAR(64) PRIMARY KEY, post_id VARCHAR(128) NOT NULL UNIQUE,
            FOREIGN KEY (post_id) REFERENCES blog_posts(id) ON DELETE CASCADE
        )" . $options);
        // Keep all WordPress assignments alongside the editor's single primary category.
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_post_categories (
            post_id VARCHAR(128) NOT NULL, category_id VARCHAR(128) NOT NULL,
            PRIMARY KEY(post_id,category_id),
            FOREIGN KEY (post_id) REFERENCES blog_posts(id) ON DELETE CASCADE,
            FOREIGN KEY (category_id) REFERENCES blog_categories(id) ON DELETE CASCADE
        )" . $options);
        // Created last so the existence check above is also safe after an interrupted migration.
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_import_payloads (
            item_id BIGINT PRIMARY KEY, record_json $text NOT NULL, image_map $text NOT NULL, original_featured TEXT,
            FOREIGN KEY (item_id) REFERENCES blog_import_items(id) ON DELETE CASCADE
        )" . $options);
    };
    if (app_db_is_mysql($pdo)) app_mysql_schema($pdo, 'blog-import', $create);
    else $create($pdo);
}
