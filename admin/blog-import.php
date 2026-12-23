<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/blog-import-queue.php';

require_auth();
require_post();
require_valid_csrf();
header('Content-Type: application/json; charset=UTF-8');

// Session IDs rotate during long imports. Scope jobs to the authenticated account.
$owner = hash('sha256', 'blog-import:' . $_SESSION['user']['id']);
$csrf = csrf_token();
session_write_close();

try {
    $action = request_string('queue_action', 32);
    $id = request_string('job_id', 48);
    if (isset($_POST['job_id']) && (!$id || !preg_match('/^[a-f0-9]{48}$/D', $id))) {
        throw new InvalidArgumentException('Invalid import batch.');
    }
    if ($action === 'failures') {
        $pdo = blog_import_status_pdo(false);
        if (!$id || !$pdo) throw new InvalidArgumentException('Import is unavailable.');
        $result = blog_import_failure_log($pdo, $owner, $id, request_positive_int('page', 1, 1, 1000000), request_string('kind', 8) ?? '');
    } elseif ($action === 'review') {
        $item = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $pdo = blog_import_status_pdo();
        if (!$id || !$item || !$pdo) throw new InvalidArgumentException('Invalid import item.');
        $result = blog_import_queue_review($pdo, $owner, $id, $item);
    } elseif (isset($_POST['queue_action'])) {
        $page = request_positive_int('page', 1, 1, 10000);
        if ($action === 'list') {
            $pdo = blog_import_status_pdo();
        } else {
            if (!$id || !in_array($action, ['start', 'pause', 'resume', 'retry_failed', 'retry_item', 'cancel'], true)) {
                throw new InvalidArgumentException('Invalid queue action.');
            }
            $item = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($action === 'retry_item' && !$item) throw new InvalidArgumentException('Invalid import item.');
            $pdo = blogs_pdo();
            blog_import_queue_init($pdo);
            blog_import_queue_control($pdo, $owner, $id, $action, $item ?: null);
        }
        $result = blog_import_queue_view($pdo, $owner, $id, $page, ($_POST['fallbacks_only'] ?? '') === '1');
    } elseif ($id) {
        // Only ZIP and JSON use the revision-based importer.
        $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT);
        if ($revision === false || $revision < 0) throw new InvalidArgumentException('Invalid import batch.');
        $result = blog_import_batch(blogs_pdo(), $id, $owner, $revision);
    } else {
        $file = $_FILES['import_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Select a blog export ZIP, WordPress XML, or JSON file.');
        }
        if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > BLOG_IMPORT_MAX_BYTES) throw new InvalidArgumentException('Select an import file up to 100 MB.');
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, ['zip', 'xml', 'json'], true)) throw new InvalidArgumentException('Select a blog export ZIP, WordPress XML, or JSON file.');
        @set_time_limit(60);
        $mode = $_POST['import_mode'] ?? 'import';
        if (!in_array($mode, ['import', 'update_existing'], true)) throw new InvalidArgumentException('Invalid blog import mode.');
        $result = blog_import_start(blogs_pdo(), $file['tmp_name'], $extension, $owner, $mode === 'update_existing');
    }
    echo json_encode($result + ['csrfToken' => $csrf], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    http_response_code($error instanceof InvalidArgumentException ? 422 : 500);
    error_log('Blog import error: ' . $error->getMessage());
    echo json_encode(['ok' => false, 'error' => get_class($error) === RuntimeException::class || $error instanceof InvalidArgumentException ? $error->getMessage() : 'Blog import failed. Refresh status or try again.', 'csrfToken' => $csrf], JSON_INVALID_UTF8_SUBSTITUTE);
}
