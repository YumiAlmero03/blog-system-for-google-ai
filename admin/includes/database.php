<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

function app_database_driver(): string
{
    $driver = strtolower(trim(env_value('DB_TYPE') ?? 'sqlite'));
    if ($driver === '') {
        return 'sqlite';
    }
    if (!in_array($driver, ['sqlite', 'mysql'], true)) {
        throw new RuntimeException('Set DB_TYPE to sqlite or mysql.');
    }
    return $driver;
}

function app_mysql_pdo(): PDO
{
    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('MySQL requires the PHP pdo_mysql extension.');
    }

    $database = trim(env_value('MYSQL_DATABASE') ?? '');
    $user = trim(env_value('MYSQL_USER') ?? '');
    $socket = trim(env_value('MYSQL_SOCKET') ?? '');
    $host = trim(env_value('MYSQL_HOST') ?? '127.0.0.1');
    if (strcasecmp($host, 'localhost') === 0) {
        $host = '127.0.0.1';
    }
    $port = filter_var(env_value('MYSQL_PORT') ?? '3306', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
    if ($database === '' || $user === '') {
        throw new RuntimeException('Set MYSQL_DATABASE and MYSQL_USER when DB_TYPE=mysql.');
    }
    if (preg_match('/[;\x00]/', $database . $socket . $host) || ($socket === '' && ($host === '' || $port === false))) {
        throw new RuntimeException('MySQL connection settings are invalid.');
    }

    $server = $socket !== '' ? 'unix_socket=' . $socket : 'host=' . $host . ';port=' . $port;
    $pdo = new AppMysqlPdo('mysql:' . $server . ';dbname=' . $database . ';charset=utf8mb4', $user, env_value('MYSQL_PASSWORD') ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // Existing queries can bind a named parameter at several positions.
        PDO::ATTR_EMULATE_PREPARES => true,
        (defined('Pdo\\Mysql::ATTR_FOUND_ROWS') ? constant('Pdo\\Mysql::ATTR_FOUND_ROWS') : PDO::MYSQL_ATTR_FOUND_ROWS) => true,
        (defined('Pdo\\Mysql::ATTR_MULTI_STATEMENTS') ? constant('Pdo\\Mysql::ATTR_MULTI_STATEMENTS') : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false,
    ]);
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY,NO_ENGINE_SUBSTITUTION,PIPES_AS_CONCAT'");
    $pdo->exec('SET SESSION default_storage_engine = InnoDB');
    return $pdo;
}

function app_db_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function app_db_has_table(PDO $pdo, string $table): bool
{
    $sql = app_db_is_mysql($pdo)
        ? 'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'
        : "SELECT 1 FROM main.sqlite_master WHERE type='table' AND name=?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

function app_db_columns(PDO $pdo, string $table): array
{
    if (app_db_is_mysql($pdo)) {
        $stmt = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? ORDER BY ordinal_position');
        $stmt->execute([$table]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    return $pdo->query('PRAGMA table_info(' . $pdo->quote($table) . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
}

function app_mysql_named_lock(PDO $pdo, string $purpose, bool $acquire): void
{
    $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $name = hash('sha256', $database . ':app:' . $purpose);
    $stmt = $pdo->prepare($acquire ? 'SELECT GET_LOCK(?, 10)' : 'SELECT RELEASE_LOCK(?)');
    $stmt->execute([$name]);
    if ((int) $stmt->fetchColumn() !== 1 && $acquire) {
        throw new RuntimeException('Timed out waiting for a MySQL database lock.');
    }
}

function app_mysql_schema(PDO $pdo, string $scope, callable $create): void
{
    static $initialized;
    $initialized ??= new WeakMap();
    if (isset($initialized[$pdo][$scope])) {
        return;
    }
    app_mysql_named_lock($pdo, 'schema:' . $scope, true);
    try {
        $create($pdo);
        $scopes = $initialized[$pdo] ?? [];
        $scopes[$scope] = true;
        $initialized[$pdo] = $scopes;
    } finally {
        app_mysql_named_lock($pdo, 'schema:' . $scope, false);
    }
}

function app_db_begin_write(PDO $pdo): void
{
    if (!app_db_is_mysql($pdo)) {
        $pdo->exec('BEGIN IMMEDIATE');
        return;
    }
    app_mysql_named_lock($pdo, 'write', true);
    try {
        $pdo->beginTransaction();
    } catch (Throwable $error) {
        app_mysql_named_lock($pdo, 'write', false);
        throw $error;
    }
}

function app_db_commit_write(PDO $pdo): void
{
    if (!app_db_is_mysql($pdo)) {
        $pdo->exec('COMMIT');
        return;
    }
    $pdo->commit();
    app_mysql_named_lock($pdo, 'write', false);
}

function app_db_rollback_write(PDO $pdo): void
{
    if (!app_db_is_mysql($pdo)) {
        $pdo->exec('ROLLBACK');
        return;
    }
    try {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } finally {
        app_mysql_named_lock($pdo, 'write', false);
    }
}

/** Translate the shared application's SQLite-style DML. MySQL schemas are defined explicitly. */
final class AppMysqlPdo extends PDO
{
    public function exec(string $statement): int|false
    {
        if (preg_match('/^\s*(CREATE\s+(?:UNIQUE\s+)?INDEX)\s+IF\s+NOT\s+EXISTS\s+(.+)$/is', $statement, $match)) {
            try {
                return parent::exec($match[1] . ' ' . $match[2]);
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1061) {
                    return 0;
                }
                throw $error;
            }
        }
        return parent::exec(self::mysqlSql($statement));
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::mysqlSql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return parent::query(self::mysqlSql($query), $fetchMode, ...$fetchModeArgs);
    }

    private static function mysqlSql(string $sql): string
    {
        if (preg_match('/^\s*RELEASE\s+SAVEPOINT\b/i', $sql)) {
            return $sql;
        }
        $sql = str_replace("ESCAPE '\\'", 'ESCAPE 0x5c', $sql);

        // Keep quoted values, quoted identifiers and named parameters out of keyword rewrites.
        $sql = preg_replace_callback(<<<'REGEX'
            ~'(?:''|\\.|[^'\\])*'|"(?:""|\\.|[^"\\])*"|`(?:``|[^`])*`|:\w+|\b(?:COLLATE\s+NOCASE|release)\b~i
            REGEX, static function (array $match): string {
            return match (strtolower($match[0])) {
                'release' => '`release`',
                'collate nocase' => 'COLLATE utf8mb4_0900_as_ci',
                default => $match[0],
            };
        }, $sql);

        $sql = preg_replace('/^\s*INSERT\s+OR\s+REPLACE\b/i', 'REPLACE', $sql);
        $sql = preg_replace('/^\s*INSERT\s+OR\s+IGNORE\b/i', 'INSERT IGNORE', $sql);
        if (preg_match('/\s+ON CONFLICT\s*\([^)]*\)\s+DO NOTHING\s*$/i', $sql, $match, PREG_OFFSET_CAPTURE)) {
            return preg_replace('/^\s*INSERT\b/i', 'INSERT IGNORE', substr($sql, 0, $match[0][1]));
        }
        if (preg_match('/\s+ON CONFLICT\s*\([^)]*\)\s+DO UPDATE SET\s+(.+)$/is', $sql, $match, PREG_OFFSET_CAPTURE)) {
            $updates = preg_replace('/\bexcluded\.(`?\w+`?)/i', 'VALUES($1)', $match[1][0]);
            return substr($sql, 0, $match[0][1]) . ' ON DUPLICATE KEY UPDATE ' . $updates;
        }
        return $sql;
    }
}
