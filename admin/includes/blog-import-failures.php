<?php
declare(strict_types=1);

const BLOG_IMPORT_PAGE_SIZE = 20;

// Earlier workers kept only the last error on each item. This query is also
// usable on a read-only dashboard before a worker has upgraded the database.
function blog_import_legacy_failures_sql(): string
{
    return "SELECT batch_id AS job_id,position_no,title,slug,'blog' AS kind,NULL AS image,
                COALESCE(last_error,'Blog import failed.') AS reason,updated_at AS failed_at
            FROM blog_import_items WHERE status='failed'
            UNION ALL
            SELECT batch_id,position_no,title,slug,'image',NULL,
                COALESCE(image_error,'Image import failed.'),updated_at
            FROM blog_import_items WHERE images_failed>0";
}

function blog_import_failures_init(PDO $pdo): void
{
    if (app_db_has_table($pdo, 'blog_import_failures')) return;
    $create = static function (PDO $pdo): void {
        if (app_db_has_table($pdo, 'blog_import_failures')) return;
        $mysql = app_db_is_mysql($pdo);
        $serial = $mysql ? 'BIGINT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin' : '';
        $pdo->exec("CREATE TABLE blog_import_failures (
            id $serial, job_id VARCHAR(48) NOT NULL, position_no INTEGER NOT NULL,
            title TEXT NOT NULL, slug VARCHAR(96) NOT NULL, kind VARCHAR(8) NOT NULL,
            image TEXT, reason TEXT NOT NULL, failed_at BIGINT NOT NULL
        )" . $options);
        $pdo->exec('CREATE INDEX import_failures_job ON blog_import_failures(job_id,id)');
        if (app_db_has_table($pdo, 'blog_import_items')) {
            $pdo->exec('INSERT INTO blog_import_failures (job_id,position_no,title,slug,kind,image,reason,failed_at) '
                . blog_import_legacy_failures_sql());
        }
    };
    if (app_db_is_mysql($pdo)) {
        app_mysql_schema($pdo, 'blog-import-failures', $create);
        return;
    }
    app_db_begin_write($pdo);
    try {
        $create($pdo);
        app_db_commit_write($pdo);
    } catch (Throwable $error) {
        app_db_rollback_write($pdo);
        throw $error;
    }
}

// Write alongside the item's checkpoint so a lost lease or replay cannot
// leave a log entry for a transaction that did not commit.
function blog_import_log_failure(PDO $pdo, string $jobId, int $position, mixed $post, string $reason, ?string $image = null): void
{
    $title = is_string($post['title'] ?? null) ? trim($post['title']) : '';
    $slug = is_string($post['slug'] ?? null) ? trim($post['slug']) : '';
    if ($image !== null) {
        // Signed URLs can contain private credentials in the query or authority.
        $image = substr($image, 0, strcspn($image, '?#'));
        $image = preg_replace('~^(https?://)[^/]*@~i', '$1', $image) ?? '';
        $image = mb_substr($image, 0, 2048);
    }
    $stmt = $pdo->prepare('INSERT INTO blog_import_failures
        (job_id,position_no,title,slug,kind,image,reason,failed_at) VALUES (?,?,?,?,?,?,?,?)');
    $stmt->execute([$jobId, $position, mb_substr($title, 0, 160), mb_substr($slug, 0, 96),
        $image === null ? 'blog' : 'image', $image, mb_substr($reason, 0, 500), time()]);
}

function blog_import_failure_log(PDO $pdo, string $owner, string $id, int $page = 1, string $kind = ''): array
{
    if (!in_array($kind, ['', 'blog', 'image'], true)) throw new InvalidArgumentException('Unknown failure type.');
    $queue = false;
    if (app_db_has_table($pdo, 'blog_import_batches')) {
        $find = $pdo->prepare('SELECT 1 FROM blog_import_batches WHERE id=? AND owner=?');
        $find->execute([$id, $owner]);
        $queue = (bool) $find->fetchColumn();
    }
    if (!$queue) {
        if (!app_db_has_table($pdo, 'blog_import_jobs')) throw new InvalidArgumentException('Import is unavailable.');
        $find = $pdo->prepare('SELECT 1 FROM blog_import_jobs WHERE id=? AND owner=? AND expires_at>=?');
        $find->execute([$id, $owner, time()]);
        if (!$find->fetchColumn()) throw new InvalidArgumentException('Import is unavailable.');
    }

    $archive = app_db_has_table($pdo, 'blog_import_failures');
    if (!$archive && !$queue) throw new InvalidArgumentException('No failure log is available for this import.');
    $source = $archive ? 'blog_import_failures' : '(' . blog_import_legacy_failures_sql() . ')';
    $where = 'f.job_id=?' . ($kind !== '' ? ' AND f.kind=?' : '');
    $params = $kind !== '' ? [$id, $kind] : [$id];
    $count = $pdo->prepare("SELECT COUNT(*) FROM $source f WHERE $where");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / BLOG_IMPORT_PAGE_SIZE));
    $page = min($pages, max(1, $page));
    $offset = ($page - 1) * BLOG_IMPORT_PAGE_SIZE;
    $current = $queue ? 'i.status,i.post_id' : 'NULL AS status,NULL AS post_id';
    $join = $queue ? 'LEFT JOIN blog_import_items i ON i.batch_id=f.job_id AND i.position_no=f.position_no' : '';
    $order = $archive ? 'f.id DESC' : 'f.failed_at DESC,f.position_no,f.kind';
    $list = $pdo->prepare("SELECT f.position_no,f.title,f.slug,f.kind,f.image,f.reason,f.failed_at,$current
        FROM $source f $join WHERE $where ORDER BY $order LIMIT " . BLOG_IMPORT_PAGE_SIZE . " OFFSET $offset");
    $list->execute($params);
    return ['ok' => true, 'page' => $page, 'pages' => $pages, 'total' => $total, 'entries' => $list->fetchAll(PDO::FETCH_ASSOC)];
}
