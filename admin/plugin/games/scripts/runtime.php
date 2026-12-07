<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../../includes/blog-storage.php';
$pdo = blogs_pdo();
if (($argv[1] ?? '') !== '--db-session') {
    echo json_encode([
        'driver' => app_database_driver(),
        'blogs' => blogs_db_path(),
        'games' => games_db_path(),
        'enabled' => games_enabled(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

// MySQL cron scripts share the PHP database configuration through private process pipes.
if (!app_db_is_mysql($pdo)) exit(1);
while (($line = fgets(STDIN)) !== false) {
    try {
        $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $operation = $request['operation'];
        $response = [];
        if ($operation === 'execute') {
            $sql = $request['sql'];
            if (!$pdo->inTransaction() && preg_match('/^\s*(?:INSERT|UPDATE|DELETE)\b/i', $sql)) {
                $pdo->beginTransaction();
            }
            $stmt = $pdo->prepare($sql);
            foreach ($request['params'] as $key => $value) {
                $parameter = is_int($key) ? $key + 1 : $key;
                $type = match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                };
                $stmt->bindValue($parameter, $value, $type);
            }
            $stmt->execute();
            $response = ['rows' => $stmt->columnCount() > 0 ? $stmt->fetchAll() : [], 'rowcount' => $stmt->rowCount()];
        } elseif ($operation === 'begin') {
            $pdo->beginTransaction();
        } elseif ($operation === 'commit' && $pdo->inTransaction()) {
            $pdo->commit();
            blog_clear_api_cache();
        } elseif ($operation === 'rollback' && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode($response, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    } catch (Throwable $error) {
        echo json_encode(['error' => $error->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    }
}
