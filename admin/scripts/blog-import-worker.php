<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../includes/blog-import-worker.php';

$options = getopt('', ['limit:', 'max-seconds:', 'poll:', 'concurrency:', 'daemon', 'status', 'help']);
if (isset($options['help'])) {
    echo "Usage: php admin/scripts/blog-import-worker.php [--status] [--daemon] [--poll=3] [--concurrency=1] [--limit=1] [--max-seconds=45]\n";
    echo "Run once by default. In daemon mode, poll every 1–60 seconds when idle. See admin/scripts/BLOG-IMPORT.md.\n";
    exit;
}
$limit = max(1, min(500, (int) ($options['limit'] ?? 1)));
$seconds = max(1, min(3600, (int) ($options['max-seconds'] ?? 45)));
$poll = max(1, min(60, (int) ($options['poll'] ?? 3)));
$concurrency = max(1, min(8, (int) ($options['concurrency'] ?? 1)));
$daemon = isset($options['daemon']);
$stop = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $shutdown = static function () use (&$stop): void { $stop = true; };
    pcntl_signal(SIGTERM, $shutdown);
    pcntl_signal(SIGINT, $shutdown);
}
try {
    $pdo = blogs_pdo();
    blog_import_queue_init($pdo);
    if (isset($options['status'])) {
        echo json_encode(blog_import_queue_stats($pdo), JSON_THROW_ON_ERROR) . "\n";
        exit;
    }
    $nextCleanup = 0;
    do {
        if (time() >= $nextCleanup) {
            blog_import_queue_cleanup($pdo);
            $nextCleanup = time() + 900;
        }
        $deadline = microtime(true) + $seconds;
        for ($i = 0; !$stop && $i < $limit && microtime(true) < $deadline; $i++) {
            $result = blog_import_queue_process($pdo, $concurrency);
            if (!$result) {
                if ($daemon && !$stop) sleep($poll);
                break;
            }
            printf("[%s] batch=%s item=%d attempt=%d status=%s\n", gmdate('c'), $result['batch'],
                $result['item'], $result['attempt'], $result['status']);
        }
    } while ($daemon && !$stop);
} catch (Throwable $error) {
    fwrite(STDERR, '[' . gmdate('c') . '] Import worker error: ' . $error->getMessage() . "\n");
    exit(1);
}
