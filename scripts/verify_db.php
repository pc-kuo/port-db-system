<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden：此腳本僅限命令列（CLI）執行。';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';

$expectedTables = [
    'ports', 'berths', 'vessels', 'shipping_zones', 'vessel_movements',
    'weather_forecasts', 'alert_rules', 'users', 'berth_allocations',
    'incidents', 'port_monthly_stats', 'audit_logs', 'sync_logs',
    'navigation_notices', 'artificial_reefs', 'marine_observations',
    'port_cwa_stations', 'port_data_sources',
];
$expectedViews = [
    'v_vessel_delay_summary',
    'v_port_monthly_kpi',
    'v_berth_utilization',
];
$expectedTriggers = [
    'trg_berth_allocations_ai',
    'trg_berth_allocations_au',
    'trg_berth_allocations_ad',
    'trg_alert_rules_au',
];

$errors = [];

try {
    $pdo = db();
    $info = $pdo->query(
        "SELECT VERSION() AS version,
                DATABASE() AS db_name,
                @@session.time_zone AS session_tz,
                @@global.time_zone AS global_tz,
                @@session.character_set_client AS charset_client,
                @@session.collation_connection AS collation_conn"
    )->fetch();
} catch (Throwable $e) {
    fwrite(STDERR, '[verify_db] 資料庫連線失敗：' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo '=== 資料庫驗證報告 ===' . PHP_EOL;
echo 'PHP 版本       : ' . PHP_VERSION . '（SAPI: ' . PHP_SAPI . '）' . PHP_EOL;
echo 'PHP 時區       : ' . date_default_timezone_get() . PHP_EOL;
echo 'MariaDB 版本   : ' . ($info['version'] ?? '?') . PHP_EOL;
echo '目前資料庫     : ' . ($info['db_name'] ?? '?') . PHP_EOL;
echo '連線時區       : ' . ($info['session_tz'] ?? '?') . '（global: ' . ($info['global_tz'] ?? '?') . '）' . PHP_EOL;
echo '連線字元集     : ' . ($info['charset_client'] ?? '?') . PHP_EOL;
echo '連線 Collation : ' . ($info['collation_conn'] ?? '?') . PHP_EOL;

// --------------------------------------------------------------------
// 資料表
// --------------------------------------------------------------------
echo PHP_EOL . '--- 資料表（應有 ' . count($expectedTables) . ' 張）---' . PHP_EOL;
$stmt = $pdo->prepare(
    "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
       FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
);
$stmt->execute();
$existingTables = [];
foreach ($stmt->fetchAll() as $row) {
    $existingTables[(string) $row['TABLE_NAME']] = $row;
}

$foundTables = 0;
foreach ($expectedTables as $table) {
    if (!isset($existingTables[$table])) {
        $errors[] = '缺少資料表：' . $table;
        printf("%-22s %s\n", $table, '缺少');
        continue;
    }
    $foundTables++;
    $meta = $existingTables[$table];
    try {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    } catch (Throwable $e) {
        $errors[] = '查詢資料表失敗：' . $table . '（' . $e->getMessage() . '）';
        $count = -1;
    }
    $engine = (string) ($meta['ENGINE'] ?? '');
    $collation = (string) ($meta['TABLE_COLLATION'] ?? '');
    if ($engine !== 'InnoDB') {
        $errors[] = '資料表引擎非 InnoDB：' . $table . '（' . $engine . '）';
    }
    if ($collation !== 'utf8mb4_unicode_ci') {
        $errors[] = '資料表 collation 非 utf8mb4_unicode_ci：' . $table . '（' . $collation . '）';
    }
    printf("%-22s %8d 筆  [%s / %s]\n", $table, $count, $engine, $collation);
}

// --------------------------------------------------------------------
// VIEW
// --------------------------------------------------------------------
echo PHP_EOL . '--- VIEW（應有 ' . count($expectedViews) . ' 個，各查詢 1 筆）---' . PHP_EOL;
$stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()');
$stmt->execute();
$existingViews = array_map(static fn (array $row): string => (string) $row['TABLE_NAME'], $stmt->fetchAll());

$foundViews = 0;
foreach ($expectedViews as $view) {
    if (!in_array($view, $existingViews, true)) {
        $errors[] = '缺少 VIEW：' . $view;
        printf("%-26s %s\n", $view, '缺少');
        continue;
    }
    $foundViews++;
    try {
        $rows = $pdo->query('SELECT * FROM `' . $view . '` LIMIT 1')->fetchAll();
        $note = '查詢成功，回傳 ' . count($rows) . ' 列';
    } catch (Throwable $e) {
        $errors[] = 'VIEW 查詢失敗：' . $view . '（' . $e->getMessage() . '）';
        $note = '查詢失敗：' . $e->getMessage();
    }
    printf("%-26s %s\n", $view, $note);
}

// --------------------------------------------------------------------
// TRIGGER
// --------------------------------------------------------------------
echo PHP_EOL . '--- TRIGGER（應有 ' . count($expectedTriggers) . ' 個）---' . PHP_EOL;
$stmt = $pdo->prepare(
    'SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING
       FROM information_schema.TRIGGERS
      WHERE TRIGGER_SCHEMA = DATABASE()'
);
$stmt->execute();
$existingTriggers = [];
foreach ($stmt->fetchAll() as $row) {
    $existingTriggers[(string) $row['TRIGGER_NAME']] = $row;
}

$foundTriggers = 0;
foreach ($expectedTriggers as $trigger) {
    if (!isset($existingTriggers[$trigger])) {
        $errors[] = '缺少 TRIGGER：' . $trigger;
        printf("%-26s %s\n", $trigger, '缺少');
        continue;
    }
    $foundTriggers++;
    $meta = $existingTriggers[$trigger];
    printf(
        "%-26s %s %s ON %s\n",
        $trigger,
        (string) $meta['ACTION_TIMING'],
        (string) $meta['EVENT_MANIPULATION'],
        (string) $meta['EVENT_OBJECT_TABLE']
    );
}

// --------------------------------------------------------------------
// 總結
// --------------------------------------------------------------------
echo PHP_EOL . '=== 總結 ===' . PHP_EOL;
echo sprintf(
    '資料表 %d/%d、VIEW %d/%d、TRIGGER %d/%d' . PHP_EOL,
    $foundTables,
    count($expectedTables),
    $foundViews,
    count($expectedViews),
    $foundTriggers,
    count($expectedTriggers)
);

if ($errors !== []) {
    echo '驗證結果：失敗' . PHP_EOL;
    foreach ($errors as $error) {
        echo ' - ' . $error . PHP_EOL;
    }
    exit(1);
}

echo '驗證結果：全部通過' . PHP_EOL;
exit(0);
