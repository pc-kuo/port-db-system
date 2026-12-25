<?php
declare(strict_types=1);

// 複製本檔為 config/config.local.php 後，依實際環境調整資料庫連線設定。
// config.local.php 已列入 .gitignore，不可提交版本控制。
return [
    'host' => '127.0.0.1',
    'port' => 3306,
    'db' => 'port_db',
    'user' => 'root',
    'pass' => '',
    'charset' => 'utf8mb4',
];
