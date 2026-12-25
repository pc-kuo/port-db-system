<?php
declare(strict_types=1);

// 全站時區（本機 CLI 預設為 Europe/Berlin，必須在入口明確指定）
date_default_timezone_set('Asia/Taipei');

define('SITE_NAME', '港灣動態歸檔、碼頭指泊與營運分析資料庫系統');
define('BASE_URL', '/port-db-system');

// 前端 CDN（僅限鎖定版本）
define('BOOTSTRAP_VERSION', '5.3.9');
define('BOOTSTRAP_CSS_URL', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css');
define('BOOTSTRAP_JS_URL', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js');
define('BOOTSTRAP_ICONS_CSS_URL', 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css');

define('LEAFLET_VERSION', '1.9.4');
define('LEAFLET_CSS_URL', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css');
define('LEAFLET_JS_URL', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js');

define('CHARTJS_VERSION', '4.6.3');
define('CHARTJS_URL', 'https://cdn.jsdelivr.net/npm/chart.js@4.6.3/dist/chart.umd.min.js');

// 載入本地資料庫設定（不進版控）
$localConfigFile = __DIR__ . '/config.local.php';
if (!is_file($localConfigFile)) {
    throw new RuntimeException(
        '找不到設定檔 config/config.local.php，請先將 config/config.local.example.php 複製為 config/config.local.php，並確認資料庫連線設定。'
    );
}

$loadedConfig = require $localConfigFile;
if (!is_array($loadedConfig)) {
    throw new RuntimeException('設定檔 config/config.local.php 格式錯誤：必須回傳陣列。');
}

foreach (['host', 'port', 'db', 'user', 'pass', 'charset'] as $requiredKey) {
    if (!array_key_exists($requiredKey, $loadedConfig)) {
        throw new RuntimeException('設定檔 config/config.local.php 缺少必要欄位：' . $requiredKey);
    }
}

$GLOBALS['APP_CONFIG'] = $loadedConfig;

/**
 * 取得 config/config.local.php 的設定值。
 */
function app_config(string $key): mixed
{
    $config = $GLOBALS['APP_CONFIG'] ?? null;
    if (!is_array($config) || !array_key_exists($key, $config)) {
        throw new RuntimeException('設定檔缺少欄位：' . $key);
    }
    return $config[$key];
}
