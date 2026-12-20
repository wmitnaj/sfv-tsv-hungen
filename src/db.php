<?php
declare(strict_types=1);

function sfv_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) sfv_config('db.host', '127.0.0.1');
    $port = (int) sfv_config('db.port', 3306);
    $name = (string) sfv_config('db.name', '');
    $user = (string) sfv_config('db.user', '');
    $pass = (string) sfv_config('db.pass', '');
    $charset = (string) sfv_config('db.charset', 'utf8mb4');

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}
