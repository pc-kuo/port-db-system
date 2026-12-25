<?php
declare(strict_types=1);

/**
 * 階段 8B：GIS 全 9 港最近港歸屬重算（僅 CLI；本階段僅支援 --dry-run）。
 *
 * 依 ports 表非空 lat／lng 動態計算 Haversine 最近港：
 *   - 超過 --radius（預設 35 公里）或無座標者歸 OTHER；
 *   - 距離相同時以 port_code 字母序決定（穩定決策）；
 *   - --dry-run 不改動 navigation_notices／artificial_reefs 既有 near_port。
 *
 * 正式寫入與 sync_logs（BACKFILL:GIS_NEAR_PORT）留待 8C-1 與新版
 * scripts/sync_gis_open_data.php 同步執行。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden：此腳本僅限命令列（CLI）執行。';
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';

date_default_timezone_set('Asia/Taipei');

$dryRun = false;
$radiusKm = 35.0;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if (preg_match('/^--radius=([0-9]+(?:\.[0-9]+)?)$/', $arg, $matches) === 1) {
        $radiusKm = (float) $matches[1];
        if ($radiusKm <= 0.0 || !is_finite($radiusKm)) {
            fwrite(STDERR, '[recompute_gis] --radius 必須為正數。' . PHP_EOL);
            exit(2);
        }
        continue;
    }
    fwrite(STDERR, '[recompute_gis] 不支援的參數：' . $arg . PHP_EOL);
    fwrite(STDERR, '用法：php scripts/recompute_gis_near_port.php --dry-run [--radius=35]' . PHP_EOL);
    exit(2);
}

if (!$dryRun) {
    fwrite(STDERR, '[recompute_gis] 本階段僅支援 --dry-run；正式寫入留待 8C-1 同步改造。' . PHP_EOL);
    exit(2);
}

try {
    $pdo = db();
    $allPorts = get_all_ports($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, '[recompute_gis] 無法載入港口資料：' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$portsForGeo = [];
foreach ($allPorts as $port) {
    if (!isset($port['lat'], $port['lng']) || $port['lat'] === null || $port['lng'] === null || $port['lat'] === '' || $port['lng'] === '') {
        continue;
    }
    if (!is_numeric($port['lat']) || !is_numeric($port['lng'])) {
        continue;
    }
    $portsForGeo[] = $port;
}
// 先以字母序排序，配合嚴格小於比較可實現「距離相同時以 port_code 字母序」的穩定決策。
usort($portsForGeo, static function (array $a, array $b): int {
    return strcmp((string) $a['port_code'], (string) $b['port_code']);
});

if ($portsForGeo === []) {
    fwrite(STDERR, '[recompute_gis] ports 表沒有可用的座標資料。' . PHP_EOL);
    exit(1);
}

/**
 * Haversine 球面距離（公里）。
 */
function recompute_gis_haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    $a = max(0.0, min(1.0, $a));

    return 2.0 * $earthRadiusKm * asin(sqrt($a));
}

/**
 * 解析單筆座標的最近港；無座標或超出半徑回傳 OTHER。
 *
 * @param array<int, array<string, mixed>> $portsForGeo
 */
function recompute_gis_resolve_near_port(mixed $latRaw, mixed $lngRaw, array $portsForGeo, float $radiusKm): string
{
    if ($latRaw === null || $lngRaw === null || $latRaw === '' || $lngRaw === '') {
        return 'OTHER';
    }
    if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
        return 'OTHER';
    }
    $lat = (float) $latRaw;
    $lng = (float) $lngRaw;
    if (!is_finite($lat) || !is_finite($lng)) {
        return 'OTHER';
    }

    $bestCode = 'OTHER';
    $bestDistance = null;
    foreach ($portsForGeo as $port) {
        $portLat = (float) $port['lat'];
        $portLng = (float) $port['lng'];
        $distance = recompute_gis_haversine_km($lat, $lng, $portLat, $portLng);
        if ($distance > $radiusKm) {
            continue;
        }
        if ($bestDistance === null || $distance < $bestDistance - 1e-12) {
            $bestDistance = $distance;
            $bestCode = (string) $port['port_code'];
            continue;
        }
        if (abs($distance - $bestDistance) <= 1e-12) {
            $candidateCode = (string) $port['port_code'];
            if (strcmp($candidateCode, $bestCode) < 0) {
                $bestDistance = $distance;
                $bestCode = $candidateCode;
            }
        }
    }

    return $bestCode;
}

$orderedCodes = [];
foreach ($allPorts as $port) {
    $orderedCodes[] = (string) $port['port_code'];
}
$orderedCodes[] = 'OTHER';
$orderedCodes = array_values(array_unique($orderedCodes));

$tableDefs = [
    'navigation_notices' => [
        'label' => '導航布告',
        'sql' => 'SELECT `id`, `center_lat`, `center_lng`, `near_port` FROM `navigation_notices` ORDER BY `id` ASC',
    ],
    'artificial_reefs' => [
        'label' => '人工魚礁',
        'sql' => 'SELECT `id`, `center_lat`, `center_lng`, `near_port` FROM `artificial_reefs` ORDER BY `id` ASC',
    ],
];

echo '=== GIS 最近港歸屬重算（--dry-run，不改動 DB）===' . PHP_EOL;
printf("半徑：%.2f 公里；參與港口：%d 港（%s）\n", $radiusKm, count($portsForGeo), implode('、', array_map(static fn (array $p): string => (string) $p['port_code'], $portsForGeo)));

foreach ($tableDefs as $table => $def) {
    $stmt = $pdo->prepare($def['sql']);
    $stmt->execute();

    $before = array_fill_keys($orderedCodes, 0);
    $after = array_fill_keys($orderedCodes, 0);
    $transitions = [];
    $totalRows = 0;
    $nullCenterRows = 0;

    while ($row = $stmt->fetch()) {
        $totalRows++;
        if ($row['center_lat'] === null || $row['center_lng'] === null || $row['center_lat'] === '' || $row['center_lng'] === '') {
            $nullCenterRows++;
        }
        $fromCode = trim((string) ($row['near_port'] ?? 'OTHER'));
        if ($fromCode === '') {
            $fromCode = 'OTHER';
        }
        if (!array_key_exists($fromCode, $before)) {
            $before[$fromCode] = 0;
        }
        $before[$fromCode]++;

        $toCode = recompute_gis_resolve_near_port($row['center_lat'], $row['center_lng'], $portsForGeo, $radiusKm);
        if (!array_key_exists($toCode, $after)) {
            $after[$toCode] = 0;
        }
        $after[$toCode]++;

        if ($fromCode !== $toCode) {
            $key = $fromCode . ' -> ' . $toCode;
            $transitions[$key] = ($transitions[$key] ?? 0) + 1;
        }
    }

    echo PHP_EOL . '--- ' . $def['label'] . '（' . $table . '）---' . PHP_EOL;
    printf("總筆數：%d；無座標：%d；未變更：%d；變更：%d\n", $totalRows, $nullCenterRows, $totalRows - array_sum($transitions), array_sum($transitions));
    printf("%-10s %10s %10s %10s\n", '港口代碼', '變更前', '重算後', '差異');
    $displayCodes = $orderedCodes;
    foreach (array_keys($before + $after) as $code) {
        if (!in_array($code, $displayCodes, true)) {
            $displayCodes[] = $code;
        }
    }
    foreach ($displayCodes as $code) {
        $beforeCount = (int) ($before[$code] ?? 0);
        $afterCount = (int) ($after[$code] ?? 0);
        printf("%-10s %10d %10d %+10d\n", $code, $beforeCount, $afterCount, $afterCount - $beforeCount);
    }

    echo '轉移摘要：' . PHP_EOL;
    if ($transitions === []) {
        echo '  （無轉移）' . PHP_EOL;
    } else {
        ksort($transitions);
        foreach ($transitions as $transition => $count) {
            echo '  ' . $transition . '：' . $count . PHP_EOL;
        }
    }
}
