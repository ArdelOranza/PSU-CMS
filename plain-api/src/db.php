<?php
declare(strict_types=1);

function config(): array
{
    static $config = null;
    return $config ??= require __DIR__ . '/../config.php';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config();
        $pdo = new PDO(
            "mysql:host={$c['db_host']};port={$c['db_port']};dbname={$c['db_name']};charset=utf8mb4",
            $c['db_user'],
            $c['db_pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }
    return $pdo;
}

/** Run a prepared statement. */
function query(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

/** First column of the first row, or false. */
function value(string $sql, array $params = []): mixed
{
    return query($sql, $params)->fetchColumn();
}

/** Philippine time, matching the Laravel app timezone. */
function now(): string
{
    return date('Y-m-d H:i:s');
}
