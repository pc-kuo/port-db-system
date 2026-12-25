<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

/**
 * PDO 單例連線。
 * 連線後立即設定 utf8mb4 / utf8mb4_unicode_ci 與 +08:00 時區，
 * 不依賴可能隨驅動版本異動的 init command 常數。
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        (string) app_config('host'),
        (int) app_config('port'),
        (string) app_config('db'),
        (string) app_config('charset')
    );

    $pdo = new PDO(
        $dsn,
        (string) app_config('user'),
        (string) app_config('pass'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec("SET time_zone = '+08:00'");

    return $pdo;
}
