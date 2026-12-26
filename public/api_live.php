<?php
declare(strict_types=1);

/**
 * 階段 7C-3／8C-2：前台免 F5 即時資料端點（唯讀）。
 *
 * GET public/api_live.php?port=ALL|{9 港代碼}&limit=10..50
 *
 * - 僅接受白名單查詢參數；非法參數回傳 HTTP 400 JSON。
 * - 階段 8C-2：port 白名單由 includes/port_registry.php 動態讀取 ports（ALL＋9 港）。
 * - 全部透過 PDO Prepared Statements 查詢公開非敏感資料。
 * - kpis 的既有首頁核心數字（movement_total／on_time_cnt／evaluated_cnt／
 *   on_time_rate／max_wave_48h／active_incidents）與 public/index.php 計算口徑一致。
 * - marine 呼叫 includes/marine_helpers.php 共用查詢（動態 9 港 18 主站 + 4 備援站），缺測以 null 表示，不輸出 -99；備援站以 is_backup 標記。
 * - ports_summary 提供 9 港分類、近期動態數、有效礙航布告、碼頭數、月報覆蓋與代表測站海象摘要。
 * - last_sync 僅輸出公開來源標籤與最近成功時間，排除 TEST_FAILURE:*，不輸出錯誤訊息或 URL。
 * - 發生例外僅寫入伺服器端 error_log，回應泛用 500 JSON，不暴露 SQL／堆疊細節。
 */

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Taipei');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';
require_once __DIR__ . '/../includes/marine_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

/**
 * 輸出 JSON 並結束。
 *
 * @param array<string, mixed> $payload
 */
function api_live_respond(int $status, array $payload): never
{
    http_response_code($status);
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        http_response_code(500);
        echo '{"ok":false,"error":"伺服器暫時無法提供即時資料，請稍後再試。"}';
        exit;
    }
    echo $json;
    exit;
}

function api_live_error(int $status, string $message): never
{
    api_live_respond($status, ['ok' => false, 'error' => $message]);
}

/**
 * 依值型別綁定參數。
 *
 * @param array<string, mixed> $params
 */
function api_live_bind(PDOStatement $stmt, array $params = []): void
{
    foreach ($params as $name => $value) {
        if (is_int($value)) {
            $type = PDO::PARAM_INT;
        } elseif ($value === null) {
            $type = PDO::PARAM_NULL;
        } else {
            $type = PDO::PARAM_STR;
        }
        $stmt->bindValue($name, $value, $type);
    }
}

/**
 * 依值型別綁定參數並執行 Prepared Statement。
 *
 * @param array<string, mixed> $params
 */
function api_live_execute(PDOStatement $stmt, array $params = []): void
{
    api_live_bind($stmt, $params);
    $stmt->execute();
}

/**
 * 執行單一純量查詢。
 *
 * @param array<string, mixed> $params
 */
function api_live_scalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $stmt = $pdo->prepare($sql);
    api_live_execute($stmt, $params);
    return $stmt->fetchColumn();
}

/**
 * 執行單列查詢。
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>|false
 */
function api_live_row(PDO $pdo, string $sql, array $params = []): array|false
{
    $stmt = $pdo->prepare($sql);
    api_live_execute($stmt, $params);
    return $stmt->fetch();
}

function api_live_nullable_float(mixed $value): ?float
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return null;
    }
    return (float) $value;
}

function api_live_nullable_str(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    $str = (string) $value;
    return $str !== '' ? $str : null;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET') {
    api_live_error(405, '僅支援 GET 請求。');
}

// 查詢參數白名單驗證
foreach (array_keys($_GET) as $queryKey) {
    if (!in_array((string) $queryKey, ['port', 'limit'], true)) {
        api_live_error(400, '不支援的查詢參數；僅支援 port 與 limit。');
    }
}

$port = 'ALL';
if (array_key_exists('port', $_GET)) {
    if (!is_string($_GET['port'])) {
        api_live_error(400, '非法的 port 參數；合法值：ALL 或系統登錄之港口代碼。');
    }
    $portRaw = strtoupper(trim($_GET['port']));
    if ($portRaw === '') {
        api_live_error(400, '非法的 port 參數；合法值：ALL 或系統登錄之港口代碼。');
    }
    $port = $portRaw;
}

$limit = 10;
if (array_key_exists('limit', $_GET)) {
    if (!is_string($_GET['limit'])) {
        api_live_error(400, '非法的 limit 參數；須為 10～50 的整數。');
    }
    $limitRaw = trim($_GET['limit']);
    if ($limitRaw === '' || !ctype_digit($limitRaw)) {
        api_live_error(400, '非法的 limit 參數；須為 10～50 的整數。');
    }
    $limitValue = (int) $limitRaw;
    if ($limitValue < 10 || $limitValue > 50) {
        api_live_error(400, 'limit 超出範圍；須為 10～50 的整數。');
    }
    $limit = $limitValue;
}

$moveTypeLabels = [
    'ARRIVAL' => '進港抵達',
    'DEPARTURE' => '離港出發',
    'SHIFT' => '碼頭移泊',
];

$statusLabels = [
    'FORECAST' => '預報中',
    'BERTHED' => '已靠泊',
    'COMPLETED' => '已完成',
    'CANCELLED' => '已取消',
];

$delayLevelLabels = [
    'ON_TIME' => '準點',
    'SLIGHT_DELAY' => '輕微延遲',
    'MAJOR_DELAY' => '重大延遲',
    'PENDING' => '待確認',
];

try {
    $pdo = db();

    // 動態港口白名單（ALL＋ports 表全部港口代碼，目前 9 港）
    $validPortCodes = get_valid_port_codes($pdo);
    if ($port !== 'ALL' && !in_array($port, $validPortCodes, true)) {
        api_live_error(
            400,
            '不支援的 port 參數；合法值：ALL、' . implode('、', $validPortCodes) . '。'
        );
    }

    $allPorts = get_all_ports($pdo);
    $activePorts = [];
    foreach ($allPorts as $portRow) {
        $activePorts[(string) $portRow['port_code']] = $portRow;
    }

    if ($port !== 'ALL' && !isset($activePorts[$port])) {
        throw new RuntimeException('找不到指定港口基本資料。');
    }

    $filterEnabled = $port === 'ALL' ? 0 : 1;
    $filterPortId = $port === 'ALL' ? 0 : (int) $activePorts[$port]['id'];
    $filterParams = [
        ':filter_enabled' => $filterEnabled,
        ':port_id' => $filterPortId,
    ];

    // --- KPI：與 public/index.php 相同計算口徑 ---
    $movementTotal = (int) api_live_scalar(
        $pdo,
        'SELECT COUNT(*) FROM vessel_movements WHERE (:filter_enabled = 0 OR port_id = :port_id)',
        $filterParams
    );

    $delayStatsRow = api_live_row(
        $pdo,
        "SELECT COALESCE(SUM(CASE WHEN delay_level COLLATE utf8mb4_unicode_ci = 'ON_TIME' THEN 1 ELSE 0 END), 0) AS on_time_cnt,
                COALESCE(SUM(CASE WHEN delay_level COLLATE utf8mb4_unicode_ci <> 'PENDING' THEN 1 ELSE 0 END), 0) AS evaluated_cnt
           FROM v_vessel_delay_summary
          WHERE (:filter_enabled = 0 OR port_id = :port_id)",
        $filterParams
    );
    $onTimeCnt = is_array($delayStatsRow) ? (int) ($delayStatsRow['on_time_cnt'] ?? 0) : 0;
    $evaluatedCnt = is_array($delayStatsRow) ? (int) ($delayStatsRow['evaluated_cnt'] ?? 0) : 0;
    $onTimeRate = $evaluatedCnt > 0 ? round($onTimeCnt / $evaluatedCnt * 100, 1) : null;

    $maxWaveRaw = api_live_scalar(
        $pdo,
        'SELECT MAX(wave_height_m)
           FROM weather_forecasts
          WHERE forecast_time >= NOW()
            AND forecast_time <= DATE_ADD(NOW(), INTERVAL 48 HOUR)
            AND (:filter_enabled = 0 OR port_id = :port_id)',
        $filterParams
    );
    $maxWave48h = is_numeric($maxWaveRaw) ? (float) $maxWaveRaw : null;

    $activeIncidents = (int) api_live_scalar(
        $pdo,
        "SELECT COUNT(*)
           FROM incidents
          WHERE status IN ('OPEN', 'IN_PROGRESS')
            AND (:filter_enabled = 0 OR port_id = :port_id)",
        $filterParams
    );

    $delaySummaryTotal = (int) api_live_scalar(
        $pdo,
        'SELECT COUNT(*) FROM v_vessel_delay_summary WHERE (:filter_enabled = 0 OR port_id = :port_id)',
        $filterParams
    );

    $todayMovements = (int) api_live_scalar(
        $pdo,
        'SELECT COUNT(*)
           FROM vessel_movements
          WHERE COALESCE(actual_time, scheduled_time) >= CURDATE()
            AND COALESCE(actual_time, scheduled_time) < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
            AND (:filter_enabled = 0 OR port_id = :port_id)',
        $filterParams
    );

    $recent7dMovements = (int) api_live_scalar(
        $pdo,
        'SELECT COUNT(*)
           FROM vessel_movements
          WHERE COALESCE(actual_time, scheduled_time) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
            AND COALESCE(actual_time, scheduled_time) < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
            AND (:filter_enabled = 0 OR port_id = :port_id)',
        $filterParams
    );

    $activeNotices = (int) api_live_scalar(
        $pdo,
        "SELECT COUNT(*)
           FROM navigation_notices
          WHERE (end_date IS NULL OR end_date >= NOW())
            AND near_port IN (SELECT port_code FROM ports)
            AND (:filter_enabled = 0 OR near_port = :port_code)",
        [
            ':filter_enabled' => $filterEnabled,
            ':port_code' => $port === 'ALL' ? '' : $port,
        ]
    );

    if ($port === 'ALL') {
        $vesselsTotal = (int) api_live_scalar($pdo, 'SELECT COUNT(*) FROM vessels');
    } else {
        $vesselsTotal = (int) api_live_scalar(
            $pdo,
            'SELECT COUNT(DISTINCT vessel_id) FROM vessel_movements WHERE port_id = :port_id',
            [':port_id' => $filterPortId]
        );
    }

    $berthsTotal = (int) api_live_scalar(
        $pdo,
        'SELECT COUNT(*) FROM berths WHERE (:filter_enabled = 0 OR port_id = :port_id)',
        $filterParams
    );

    $kpis = [
        'movement_total' => $movementTotal,
        'on_time_cnt' => $onTimeCnt,
        'evaluated_cnt' => $evaluatedCnt,
        'on_time_rate' => $onTimeRate,
        'max_wave_48h' => $maxWave48h,
        'active_incidents' => $activeIncidents,
        'delay_summary_total' => $delaySummaryTotal,
        'today_movements' => $todayMovements,
        'recent_7d_movements' => $recent7dMovements,
        'active_notices' => $activeNotices,
        'vessels_total' => $vesselsTotal,
        'berths_total' => $berthsTotal,
    ];

    // --- 中央氣象署即時海況／潮位（沿用 7C-2 共用函式） ---
    $comparison = marine_comparison_data($pdo);
    $marine = [
        'ok' => $comparison !== null,
        'ports' => [],
    ];
    $marineByCode = [];
    if ($comparison !== null) {
        foreach ($comparison as $portCode => $entry) {
            $stations = [];
            foreach (['BUOY', 'TIDE'] as $obsType) {
                $station = $entry['stations'][$obsType] ?? null;
                if (!is_array($station)) {
                    $stations[$obsType] = null;
                    continue;
                }
                $row = is_array($station['row'] ?? null) ? $station['row'] : [];
                $forecast = is_array($station['forecast'] ?? null) ? $station['forecast'] : null;

                $observed = [
                    'wave_height_m' => api_live_nullable_float($row['wave_height_m'] ?? null),
                    'wave_period_s' => api_live_nullable_float($row['wave_period_s'] ?? null),
                    'wave_direction_deg' => api_live_nullable_float($row['wave_direction_deg'] ?? null),
                    'sea_temp_c' => api_live_nullable_float($row['sea_temp_c'] ?? null),
                    'tide_height_m' => api_live_nullable_float($row['tide_height_m'] ?? null),
                    'tide_status' => api_live_nullable_str($row['tide_status'] ?? null),
                    'wind_speed_ms' => api_live_nullable_float($row['wind_speed_ms'] ?? null),
                ];
                $forecastOut = $forecast === null ? null : [
                    'forecast_time' => (string) ($forecast['forecast_time'] ?? ''),
                    'wave_height_m' => api_live_nullable_float($forecast['wave_height_m'] ?? null),
                    'wave_period_s' => api_live_nullable_float($forecast['wave_period_s'] ?? null),
                    'wave_direction_deg' => api_live_nullable_float($forecast['wave_direction_deg'] ?? null),
                    'sea_surface_temp_c' => api_live_nullable_float($forecast['sea_surface_temp_c'] ?? null),
                ];

                $diff = static function (?float $obs, ?float $fc, int $decimals = 2): ?float {
                    if ($obs === null || $fc === null) {
                        return null;
                    }
                    return round($obs - $fc, $decimals);
                };

                $stations[$obsType] = [
                    'station_id' => api_live_nullable_str($row['station_id'] ?? null),
                    'station_name' => api_live_nullable_str($row['station_name'] ?? null),
                    'distance_km' => api_live_nullable_float($row['distance_km'] ?? null),
                    'obs_time' => (string) ($station['obs_time'] ?? ''),
                    'latest_obs_time' => (string) ($station['latest_obs_time'] ?? ''),
                    'latest_is_missing' => (bool) ($station['latest_is_missing'] ?? false),
                    'all_missing' => (bool) ($station['all_missing'] ?? false),
                    'is_backup' => (bool) ($station['is_backup'] ?? false),
                    'station_role' => (string) ($station['station_role'] ?? 'PRIMARY'),
                    'fallback_reason' => api_live_nullable_str($station['fallback_reason'] ?? null),
                    'fallback_reason_label' => api_live_nullable_str($station['fallback_reason_label'] ?? null),
                    'primary_station_id' => api_live_nullable_str($station['primary_station_id'] ?? null),
                    'primary_station_name' => api_live_nullable_str($station['primary_station_name'] ?? null),
                    'observed' => $observed,
                    'forecast' => $forecastOut,
                    'diff' => [
                        'wave_height_m' => $diff($observed['wave_height_m'], $forecastOut['wave_height_m'] ?? null),
                        'wave_period_s' => $diff($observed['wave_period_s'], $forecastOut['wave_period_s'] ?? null),
                        'sea_temp_c' => $diff($observed['sea_temp_c'], $forecastOut['sea_surface_temp_c'] ?? null, 1),
                    ],
                ];
            }
            $portMarine = [
                'port_code' => (string) $portCode,
                'port_name' => (string) ($entry['port_name'] ?? ''),
                'stations' => $stations,
            ];
            $marineByCode[(string) $portCode] = $portMarine;
            if ($port === 'ALL' || $portCode === $port) {
                $marine['ports'][] = $portMarine;
            }
        }
    }

    // --- 9 港摘要（供首頁「9 港營運與海象總覽」與 JS 安全更新使用） ---
    $movementAgg = [];
    $aggStmt = $pdo->prepare(
        "SELECT port_id,
                SUM(CASE WHEN COALESCE(actual_time, scheduled_time) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                          AND COALESCE(actual_time, scheduled_time) < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                         THEN 1 ELSE 0 END) AS recent_7d,
                SUM(CASE WHEN COALESCE(actual_time, scheduled_time) >= CURDATE()
                          AND COALESCE(actual_time, scheduled_time) < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                         THEN 1 ELSE 0 END) AS today_cnt
           FROM vessel_movements
          GROUP BY port_id"
    );
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $row) {
        $movementAgg[(int) $row['port_id']] = [
            'recent_7d' => (int) ($row['recent_7d'] ?? 0),
            'today' => (int) ($row['today_cnt'] ?? 0),
        ];
    }

    $noticeAgg = [];
    $aggStmt = $pdo->prepare(
        "SELECT near_port, COUNT(*) AS cnt
           FROM navigation_notices
          WHERE (end_date IS NULL OR end_date >= NOW())
            AND near_port IN (SELECT port_code FROM ports)
          GROUP BY near_port"
    );
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $row) {
        $noticeAgg[(string) $row['near_port']] = (int) ($row['cnt'] ?? 0);
    }

    $incidentAgg = [];
    $aggStmt = $pdo->prepare(
        "SELECT port_id, COUNT(*) AS cnt
           FROM incidents
          WHERE status IN ('OPEN', 'IN_PROGRESS')
          GROUP BY port_id"
    );
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $row) {
        $incidentAgg[(int) $row['port_id']] = (int) ($row['cnt'] ?? 0);
    }

    $berthAgg = [];
    $aggStmt = $pdo->prepare('SELECT port_id, COUNT(*) AS cnt FROM berths GROUP BY port_id');
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $row) {
        $berthAgg[(int) $row['port_id']] = (int) ($row['cnt'] ?? 0);
    }

    $monthlyAgg = [];
    $aggStmt = $pdo->prepare(
        "SELECT port_id, COUNT(*) AS cnt,
                MAX(CONCAT(stat_year, '-', LPAD(stat_month, 2, '0'))) AS latest_ym
           FROM port_monthly_stats
          GROUP BY port_id"
    );
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $row) {
        $monthlyAgg[(int) $row['port_id']] = [
            'cnt' => (int) ($row['cnt'] ?? 0),
            'latest' => $row['latest_ym'] !== null ? (string) $row['latest_ym'] : null,
        ];
    }

    $ruleThresholds = [
        'OPERATIONAL' => null,
        'NON_OPERATIONAL' => null,
    ];
    $ruleStmt = $pdo->prepare(
        'SELECT berth_category, max_wave_height_m FROM alert_rules WHERE is_active = 1'
    );
    $ruleStmt->execute();
    foreach ($ruleStmt->fetchAll() as $rule) {
        $category = (string) $rule['berth_category'];
        if ($category !== 'OPERATIONAL' && $category !== 'NON_OPERATIONAL') {
            continue;
        }
        $threshold = (float) $rule['max_wave_height_m'];
        if ($ruleThresholds[$category] === null || $threshold < $ruleThresholds[$category]) {
            $ruleThresholds[$category] = $threshold;
        }
    }
    $latestWeatherStmt = $pdo->prepare(
        'SELECT forecast_time, wave_height_m
           FROM weather_forecasts
          WHERE port_id = :port_id
          ORDER BY ABS(TIMESTAMPDIFF(SECOND, forecast_time, NOW())) ASC, forecast_time ASC
          LIMIT 1'
    );
    $max48WeatherStmt = $pdo->prepare(
        'SELECT MAX(wave_height_m)
           FROM weather_forecasts
          WHERE port_id = :port_id
            AND forecast_time >= NOW()
            AND forecast_time <= DATE_ADD(NOW(), INTERVAL 48 HOUR)'
    );

    $portsSummary = [];
    foreach ($allPorts as $portRow) {
        $code = (string) $portRow['port_code'];
        $portId = (int) $portRow['id'];

        $latestWeatherStmt->execute([':port_id' => $portId]);
        $latestWeatherRow = $latestWeatherStmt->fetch();
        $max48WeatherStmt->execute([':port_id' => $portId]);
        $max48WaveRaw = $max48WeatherStmt->fetchColumn();
        $max48Wave = is_numeric($max48WaveRaw) ? (float) $max48WaveRaw : null;
        if ($max48Wave === null) {
            $weatherStatusKey = 'nodata';
            $weatherStatusLabel = '無資料';
            $weatherBadgeClass = 'text-bg-secondary';
        } elseif ($ruleThresholds['OPERATIONAL'] !== null && $max48Wave >= $ruleThresholds['OPERATIONAL']) {
            $weatherStatusKey = 'danger';
            $weatherStatusLabel = '警戒超標';
            $weatherBadgeClass = 'text-bg-danger';
        } elseif ($ruleThresholds['NON_OPERATIONAL'] !== null && $max48Wave >= $ruleThresholds['NON_OPERATIONAL']) {
            $weatherStatusKey = 'caution';
            $weatherStatusLabel = '注意非作業碼頭';
            $weatherBadgeClass = 'text-bg-warning';
        } elseif ($ruleThresholds['OPERATIONAL'] !== null || $ruleThresholds['NON_OPERATIONAL'] !== null) {
            $weatherStatusKey = 'normal';
            $weatherStatusLabel = '正常';
            $weatherBadgeClass = 'text-bg-success';
        } else {
            $weatherStatusKey = 'norule';
            $weatherStatusLabel = '尚未設定門檻';
            $weatherBadgeClass = 'text-bg-secondary';
        }
        $marineSummary = ['BUOY' => null, 'TIDE' => null];
        $entry = $marineByCode[$code] ?? null;
        if ($entry !== null) {
            foreach (['BUOY', 'TIDE'] as $obsType) {
                $station = $entry['stations'][$obsType] ?? null;
                if (!is_array($station)) {
                    continue;
                }
                $observed = is_array($station['observed'] ?? null) ? $station['observed'] : [];
                $forecast = is_array($station['forecast'] ?? null) ? $station['forecast'] : null;
                $marineSummary[$obsType] = [
                    'station_id' => $station['station_id'] ?? null,
                    'station_name' => $station['station_name'] ?? null,
                    'distance_km' => $station['distance_km'] ?? null,
                    'obs_time' => $station['obs_time'] ?? null,
                    'latest_obs_time' => $station['latest_obs_time'] ?? null,
                    'latest_is_missing' => (bool) ($station['latest_is_missing'] ?? false),
                    'all_missing' => (bool) ($station['all_missing'] ?? false),
                    'is_backup' => (bool) ($station['is_backup'] ?? false),
                    'station_role' => (string) ($station['station_role'] ?? 'PRIMARY'),
                    'primary_station_id' => $station['primary_station_id'] ?? null,
                    'wave_height_m' => $observed['wave_height_m'] ?? null,
                    'wave_period_s' => $observed['wave_period_s'] ?? null,
                    'tide_height_m' => $observed['tide_height_m'] ?? null,
                    'sea_temp_c' => $observed['sea_temp_c'] ?? null,
                    'forecast_time' => $forecast['forecast_time'] ?? null,
                    'forecast_wave_height_m' => $forecast['wave_height_m'] ?? null,
                ];
            }
        }

        $portsSummary[] = [
            'port_code' => $code,
            'port_name' => (string) $portRow['port_name'],
            'port_category' => (string) ($portRow['port_category'] ?? ''),
            'has_monthly_stats' => (int) ($portRow['has_monthly_stats'] ?? 0) === 1,
            'monthly_stats_rows' => (int) ($monthlyAgg[$portId]['cnt'] ?? 0),
            'monthly_stats_latest' => $monthlyAgg[$portId]['latest'] ?? null,
            'lat' => api_live_nullable_float($portRow['lat'] ?? null),
            'lng' => api_live_nullable_float($portRow['lng'] ?? null),
            'sort_order' => (int) ($portRow['sort_order'] ?? 0),
            'latest_wave_height_m' => is_array($latestWeatherRow)
                ? api_live_nullable_float($latestWeatherRow['wave_height_m'] ?? null)
                : null,
            'latest_forecast_time' => is_array($latestWeatherRow)
                && ($latestWeatherRow['forecast_time'] ?? null) !== null
                    ? (string) $latestWeatherRow['forecast_time']
                    : null,
            'max_wave_48h' => $max48Wave,
            'weather_status_key' => $weatherStatusKey,
            'weather_status_label' => $weatherStatusLabel,
            'weather_badge_class' => $weatherBadgeClass,
            'recent_7d_movements' => (int) ($movementAgg[$portId]['recent_7d'] ?? 0),
            'today_movements' => (int) ($movementAgg[$portId]['today'] ?? 0),
            'active_notices' => (int) ($noticeAgg[$code] ?? 0),
            'active_incidents' => (int) ($incidentAgg[$portId] ?? 0),
            'berths_total' => (int) ($berthAgg[$portId] ?? 0),
            'marine' => $marineSummary,
        ];
    }

    // --- 最新船舶動態（僅公開欄位） ---
    $movementSql = "SELECT d.id, d.port_code, d.port_name, d.vessel_name, d.vessel_type, d.imo_no,
                           d.berth_code, d.move_type, d.prev_next_port, d.scheduled_time, d.actual_time,
                           d.delay_minutes,
                           CASE WHEN d.delay_minutes IS NULL THEN 'PENDING'
                                WHEN d.delay_minutes <= 30 THEN 'ON_TIME'
                                WHEN d.delay_minutes <= 120 THEN 'SLIGHT_DELAY'
                                ELSE 'MAJOR_DELAY' END AS delay_level,
                           d.status, d.data_source
                      FROM (
                            SELECT vm.id, p.id AS port_id, p.port_code, p.port_name, v.vessel_name, v.vessel_type,
                                   v.imo_no, b.berth_code, vm.move_type, vm.prev_next_port,
                                   vm.scheduled_time, vm.actual_time,
                                   COALESCE(vm.delay_minutes, TIMESTAMPDIFF(MINUTE, vm.scheduled_time, vm.actual_time)) AS delay_minutes,
                                   vm.status, vm.data_source
                              FROM vessel_movements vm
                              JOIN ports p ON p.id = vm.port_id
                              JOIN vessels v ON v.id = vm.vessel_id
                              LEFT JOIN berths b ON b.id = vm.berth_id
                             WHERE (:filter_enabled = 0 OR vm.port_id = :port_id)
                           ) d
                     ORDER BY COALESCE(d.actual_time, d.scheduled_time) DESC, d.id DESC
                     LIMIT :limit";
    $movementStmt = $pdo->prepare($movementSql);
    api_live_bind($movementStmt, $filterParams);
    $movementStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $movementStmt->execute();
    $latestMovements = [];
    foreach ($movementStmt->fetchAll() as $row) {
        $moveType = (string) $row['move_type'];
        $status = (string) $row['status'];
        $delayLevel = (string) $row['delay_level'];
        $source = (string) $row['data_source'];
        $isDemo = strtoupper($source) === 'DEMO_SEED';
        $latestMovements[] = [
            'id' => (int) $row['id'],
            'port_code' => (string) $row['port_code'],
            'port_name' => (string) $row['port_name'],
            'vessel_name' => (string) $row['vessel_name'],
            'vessel_type' => api_live_nullable_str($row['vessel_type'] ?? null),
            'imo_no' => api_live_nullable_str($row['imo_no'] ?? null),
            'berth_code' => api_live_nullable_str($row['berth_code'] ?? null),
            'move_type' => $moveType,
            'move_type_label' => $moveTypeLabels[$moveType] ?? $moveType,
            'prev_next_port' => api_live_nullable_str($row['prev_next_port'] ?? null),
            'scheduled_time' => api_live_nullable_str($row['scheduled_time'] ?? null),
            'actual_time' => api_live_nullable_str($row['actual_time'] ?? null),
            'delay_minutes' => $row['delay_minutes'] !== null ? (int) $row['delay_minutes'] : null,
            'delay_level' => $delayLevel,
            'delay_level_label' => $delayLevelLabels[$delayLevel] ?? $delayLevel,
            'status' => $status,
            'status_label' => $statusLabels[$status] ?? $status,
            'data_source' => $source,
            'source_label' => $isDemo ? '示範資料 DEMO_SEED' : '外部資料 ' . $source,
        ];
    }

    // --- 各資料來源最近一次成功同步時間（排除 TEST_FAILURE:*，不含錯誤訊息／URL） ---
    $lastSyncStmt = $pdo->prepare(
        "SELECT source_name, MAX(COALESCE(finished_at, started_at)) AS last_success_at
           FROM sync_logs
          WHERE status = 'SUCCESS'
            AND LEFT(source_name, 13) <> 'TEST_FAILURE:'
          GROUP BY source_name
          ORDER BY last_success_at DESC, source_name ASC"
    );
    $lastSyncStmt->execute();
    $lastSync = [];
    foreach ($lastSyncStmt->fetchAll() as $row) {
        $lastSync[] = [
            'source' => (string) $row['source_name'],
            'last_success_at' => api_live_nullable_str($row['last_success_at'] ?? null),
        ];
    }

    api_live_respond(200, [
        'ok' => true,
        'server_time' => date('Y-m-d H:i:s'),
        'server_time_iso' => date('c'),
        'port' => $port,
        'limit' => $limit,
        'kpis' => $kpis,
        'ports_summary' => $portsSummary,
        'marine' => $marine,
        'latest_movements' => $latestMovements,
        'last_sync' => $lastSync,
    ]);
} catch (Throwable $e) {
    error_log('[api_live] ' . get_class($e) . ': ' . $e->getMessage());
    api_live_error(500, '伺服器暫時無法提供即時資料，請稍後再試。');
}
