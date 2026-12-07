<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../includes/database.php';

function sports_livescore_db_path(): string
{
    $directory = env_value('APP_STORAGE_DIR');
    if (!$directory || $directory === '/absolute/path/outside/public/storage') $directory = __DIR__ . '/../../../../storage';
    return rtrim($directory, '/\\') . '/sports-livescore.sqlite';
}

/** Independent connection for livescore and saved layouts. */
function sports_livescore_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $path = sports_livescore_db_path();
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Sports livescore storage unavailable.');
    }
    if (app_database_driver() === 'mysql') {
        $connection = app_mysql_pdo();
        app_mysql_schema($connection, 'sports-livescore', static fn() => sports_livescore_install($connection));
    } else {
        $connection = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        @chmod($path, 0600);
        $connection->exec('PRAGMA busy_timeout=5000');
        $connection->exec('PRAGMA foreign_keys=ON');
        sports_livescore_install($connection);
    }
    return $pdo = $connection;
}

function sports_livescore_install(PDO $pdo): void
{
    $id = app_db_is_mysql($pdo) ? 'BIGINT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY';
    $pdo->exec("CREATE TABLE IF NOT EXISTS matches (
        id $id,
        source VARCHAR(350) NOT NULL,
        source_match_id VARCHAR(350) NOT NULL,
        sport TEXT NOT NULL,
        competition TEXT NOT NULL DEFAULT (''),
        home_name TEXT NOT NULL,
        away_name TEXT NOT NULL,
        home_score TEXT,
        away_score TEXT,
        status VARCHAR(20) NOT NULL DEFAULT 'scheduled'
            CHECK (status IN ('scheduled','live','finished','postponed','cancelled')),
        starts_at BIGINT NOT NULL,
        synced_at BIGINT NOT NULL,
        UNIQUE (source, source_match_id)
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS matches_status_start ON matches(status, starts_at)');
}
