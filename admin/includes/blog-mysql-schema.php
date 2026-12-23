<?php
declare(strict_types=1);

function blogs_mysql_schema(PDO $pdo): void
{
    app_mysql_schema($pdo, 'blogs', static function (PDO $pdo): void {
        $options = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin';
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_users (
            id BIGINT PRIMARY KEY AUTO_INCREMENT,
            username VARCHAR(191) COLLATE utf8mb4_0900_as_ci NOT NULL UNIQUE,
            display_name TEXT NOT NULL, password_hash TEXT NOT NULL,
            role VARCHAR(16) NOT NULL DEFAULT 'editor' CHECK(role IN ('editor','admin','super_user')),
            active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)), auth_version INTEGER NOT NULL DEFAULT 1,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, last_login_at BIGINT,
            written_name TEXT NOT NULL DEFAULT (''), bio TEXT NOT NULL DEFAULT (''),
            profile_image TEXT NOT NULL DEFAULT (''), role_name TEXT NOT NULL DEFAULT (''),
            auth_source VARCHAR(16) NOT NULL DEFAULT 'local',
            environment_identity INTEGER GENERATED ALWAYS AS (CASE WHEN auth_source='environment' THEN 1 END) VIRTUAL UNIQUE
        )" . $options);
        $pdo->exec("CREATE TABLE IF NOT EXISTS writer_social_links (
            id BIGINT PRIMARY KEY AUTO_INCREMENT, user_id BIGINT NOT NULL,
            platform TEXT NOT NULL, url TEXT NOT NULL, label TEXT NOT NULL DEFAULT (''), sort_order INTEGER NOT NULL,
            INDEX writer_social_user (user_id,sort_order),
            FOREIGN KEY (user_id) REFERENCES admin_users(id) ON DELETE CASCADE
        )" . $options);
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_categories (
            id VARCHAR(128) PRIMARY KEY, name VARCHAR(191) NOT NULL UNIQUE, description TEXT NOT NULL DEFAULT (''),
            sort_order INTEGER NOT NULL DEFAULT 0, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            slug VARCHAR(128) UNIQUE, parent_id VARCHAR(128),
            INDEX idx_blog_categories_sort_order (sort_order,name), INDEX blog_category_parent (parent_id),
            FOREIGN KEY (parent_id) REFERENCES blog_categories(id) ON DELETE RESTRICT
        )" . $options);
        $pdo->exec("CREATE TABLE IF NOT EXISTS blog_posts (
            id VARCHAR(128) PRIMARY KEY, slug VARCHAR(128) NOT NULL UNIQUE,
            title TEXT NOT NULL, seo_title TEXT NOT NULL DEFAULT (''), category TEXT NOT NULL, author TEXT NOT NULL,
            excerpt TEXT NOT NULL, content LONGTEXT NOT NULL, featured_image TEXT NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'published', focus_keyphrase TEXT NOT NULL DEFAULT (''),
            date_label TEXT NOT NULL, published_at BIGINT, scheduled_at BIGINT, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            writer_id BIGINT, category_id VARCHAR(128), countdown_enabled INTEGER NOT NULL DEFAULT 0,
            countdown_target TEXT NOT NULL DEFAULT (''), countdown_title TEXT NOT NULL DEFAULT (''), countdown_end_text TEXT NOT NULL DEFAULT (''),
            INDEX blog_writer (writer_id), INDEX blog_post_category (category_id),
            INDEX idx_blog_posts_updated_at (updated_at DESC), INDEX idx_blog_posts_status_updated_at (status,updated_at DESC),
            INDEX idx_blog_posts_published_at (published_at DESC), INDEX idx_blog_posts_status_published_at (status,published_at DESC),
            INDEX idx_blog_posts_scheduled_at (status,scheduled_at),
            FOREIGN KEY (writer_id) REFERENCES admin_users(id) ON DELETE SET NULL,
            FOREIGN KEY (category_id) REFERENCES blog_categories(id) ON DELETE RESTRICT
        )" . $options);
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings (
            setting_key VARCHAR(191) PRIMARY KEY, setting_value LONGTEXT NOT NULL, updated_at BIGINT NOT NULL
        )' . $options);
        $pdo->exec('CREATE TABLE IF NOT EXISTS blog_engagements (
            post_id VARCHAR(128) NOT NULL, action VARCHAR(16) NOT NULL, ip_hash VARCHAR(128) NOT NULL,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (post_id,action,ip_hash),
            FOREIGN KEY (post_id) REFERENCES blog_posts(id) ON DELETE CASCADE
        )' . $options);
        $pdo->exec('CREATE TABLE IF NOT EXISTS tags (
            id VARCHAR(128) PRIMARY KEY, name VARCHAR(191) COLLATE utf8mb4_0900_as_ci NOT NULL UNIQUE,
            slug VARCHAR(128) NOT NULL UNIQUE, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL
        )' . $options);
        $pdo->exec('CREATE TABLE IF NOT EXISTS blog_post_tags (
            post_id VARCHAR(128) NOT NULL, tag_id VARCHAR(128) NOT NULL, PRIMARY KEY (post_id,tag_id),
            INDEX blog_post_tags_tag (tag_id), FOREIGN KEY (post_id) REFERENCES blog_posts(id) ON DELETE CASCADE,
            FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
        )' . $options);
        $pdo->exec('CREATE TABLE IF NOT EXISTS blog_import_jobs (
            id VARCHAR(48) PRIMARY KEY, owner TEXT NOT NULL, state LONGTEXT NOT NULL, expires_at BIGINT NOT NULL
        )' . $options);
        require_once __DIR__ . '/blog-import-schema.php';
        blog_import_queue_init($pdo);

        blog_settings_seed($pdo);
        $stmt = $pdo->prepare('INSERT IGNORE INTO blog_categories(id,name,slug,sort_order,created_at,updated_at) VALUES(?,?,?,?,?,?)');
        foreach (BLOG_CATEGORIES as $index => $name) {
            $slug = normalize_slug($name);
            $stmt->execute([$slug, $name, $slug, ($index + 1) * 10, time(), time()]);
        }
    });
}
