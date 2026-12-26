<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/port_registry.php';
require_once __DIR__ . '/../includes/marine_helpers.php';

start_session();

$includeChartJs = true;
$includeLiveRefresh = true;
$pageTitle = '首頁儀表板';

$dbError = null;
$allPorts = [];
$validPortCodes = [];
$requestedPort = 'ALL';
$selectedPort = 'ALL';
$portsOverview = [];
$allMarineComparison = null;

$requestedPortRaw = $_GET['port'] ?? 'ALL';
if (is_string($requestedPortRaw)) {
    $requestedPort = strtoupper(trim($requestedPortRaw));
}
if ($requestedPort === '') {
    $requestedPort = 'ALL';
}

$kpi = [
    'movement_total' => 0,
    'on_time_cnt' => 0,
    'evaluated_cnt' => 0,
    'on_time_rate' => null,
    'max_wave_48h' => null,
    'active_incidents' => 0,
];

$delayCounts = [
    'ON_TIME' => 0,
    'SLIGHT_DELAY' => 0,
    'MAJOR_DELAY' => 0,
    'PENDING' => 0,
];

$ruleThresholds = [
    'OPERATIONAL' => null,
    'NON_OPERATIONAL' => null,
];

$weatherCards = [];

$latestMovements = [];

$sourceSummary = [
    'weather_total' => 0,
    'weather_open_meteo' => 0,
    'monthly_total' => 0,
    'movement_total' => 0,
    'movement_twport' => 0,
    'zone_total' => 0,
    'marine_total' => 0,
];

$cwaComparison = null;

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

$statusBadgeClasses = [
    'FORECAST' => 'text-bg-info',
    'BERTHED' => 'text-bg-primary',
    'COMPLETED' => 'text-bg-success',
    'CANCELLED' => 'text-bg-secondary',
];

$delayLevelLabels = [
    'ON_TIME' => '準點',
    'SLIGHT_DELAY' => '輕微延遲',
    'MAJOR_DELAY' => '重大延遲',
    'PENDING' => '待確認',
];

$delayBadgeClasses = [
    'ON_TIME' => 'text-bg-success',
    'SLIGHT_DELAY' => 'text-bg-warning',
    'MAJOR_DELAY' => 'text-bg-danger',
    'PENDING' => 'text-bg-secondary',
];

try {
    $pdo = db();

    // 動態 9 港白名單與港口基本資料（階段 8C-2）
    $validPortCodes = get_valid_port_codes($pdo);
    $allPorts = get_all_ports($pdo);
    if ($requestedPort !== 'ALL' && in_array($requestedPort, $validPortCodes, true)) {
        $selectedPort = $requestedPort;
    }
    $portIdByCode = [];
    foreach ($allPorts as $portRow) {
        $code = (string) $portRow['port_code'];
        $portId = (int) $portRow['id'];
        $portIdByCode[$code] = $portId;
        $weatherCards[$code] = [
            'code' => $code,
            'name' => (string) $portRow['port_name'],
            'port_id' => $portId,
            'port_category' => (string) ($portRow['port_category'] ?? ''),
            'has_monthly_stats' => (int) ($portRow['has_monthly_stats'] ?? 0) === 1,
            'latest' => null,
            'max48' => null,
            'status_key' => 'nodata',
            'status_label' => '無資料',
            'badge_class' => 'text-bg-secondary',
            'card_class' => '',
        ];
    }
    $filterEnabled = $selectedPort === 'ALL' ? 0 : 1;
    $filterPortId = $selectedPort === 'ALL' ? 0 : (int) ($portIdByCode[$selectedPort] ?? 0);
    $filterParams = [
        ':filter_enabled' => $filterEnabled,
        ':port_id' => $filterPortId,
    ];

    // 資料來源透明度摘要（真實外部資料 vs 示範範圍）
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_cnt,
                COALESCE(SUM(CASE WHEN data_source = 'OPEN_METEO' THEN 1 ELSE 0 END), 0) AS open_meteo_cnt
           FROM weather_forecasts"
    );
    $stmt->execute();
    $weatherSummaryRow = $stmt->fetch() ?: [];
    $sourceSummary['weather_total'] = (int) ($weatherSummaryRow['total_cnt'] ?? 0);
    $sourceSummary['weather_open_meteo'] = (int) ($weatherSummaryRow['open_meteo_cnt'] ?? 0);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM port_monthly_stats');
    $stmt->execute();
    $sourceSummary['monthly_total'] = (int) ($stmt->fetchColumn() ?: 0);

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_cnt,
                COALESCE(SUM(CASE WHEN data_source LIKE 'TWPORT_%' THEN 1 ELSE 0 END), 0) AS twport_cnt
           FROM vessel_movements"
    );
    $stmt->execute();
    $movementSummaryRow = $stmt->fetch() ?: [];
    $sourceSummary['movement_total'] = (int) ($movementSummaryRow['total_cnt'] ?? 0);
    $sourceSummary['movement_twport'] = (int) ($movementSummaryRow['twport_cnt'] ?? 0);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM shipping_zones');
    $stmt->execute();
    $sourceSummary['zone_total'] = (int) ($stmt->fetchColumn() ?: 0);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM marine_observations');
    $stmt->execute();
    $sourceSummary['marine_total'] = (int) ($stmt->fetchColumn() ?: 0);

    // KPI 1：船舶動態總數（支援 ?port= 篩選）
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS cnt FROM vessel_movements WHERE (:filter_enabled = 0 OR port_id = :port_id)'
    );
    $stmt->execute($filterParams);
    $kpi['movement_total'] = (int) ($stmt->fetchColumn() ?: 0);

    // KPI 2：準點率（排除 PENDING）
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(CASE WHEN delay_level COLLATE utf8mb4_unicode_ci = 'ON_TIME' THEN 1 ELSE 0 END), 0) AS on_time_cnt,
                COALESCE(SUM(CASE WHEN delay_level COLLATE utf8mb4_unicode_ci <> 'PENDING' THEN 1 ELSE 0 END), 0) AS evaluated_cnt
           FROM v_vessel_delay_summary
          WHERE (:filter_enabled = 0 OR port_id = :port_id)"
    );
    $stmt->execute($filterParams);
    $delayStats = $stmt->fetch() ?: [];
    $kpi['on_time_cnt'] = (int) ($delayStats['on_time_cnt'] ?? 0);
    $kpi['evaluated_cnt'] = (int) ($delayStats['evaluated_cnt'] ?? 0);
    $kpi['on_time_rate'] = $kpi['evaluated_cnt'] > 0
        ? round($kpi['on_time_cnt'] / $kpi['evaluated_cnt'] * 100, 1)
        : null;

    // 延遲等級分布
    $stmt = $pdo->prepare(
        'SELECT delay_level, COUNT(*) AS cnt
           FROM v_vessel_delay_summary
          WHERE (:filter_enabled = 0 OR port_id = :port_id)
          GROUP BY delay_level'
    );
    $stmt->execute($filterParams);
    foreach ($stmt->fetchAll() as $row) {
        $level = (string) $row['delay_level'];
        if (array_key_exists($level, $delayCounts)) {
            $delayCounts[$level] = (int) $row['cnt'];
        }
    }

    // KPI 3：未來 48 小時最大預報浪高
    $stmt = $pdo->prepare(
        'SELECT MAX(wave_height_m) AS max_wave
           FROM weather_forecasts
          WHERE forecast_time >= NOW()
            AND forecast_time <= DATE_ADD(NOW(), INTERVAL 48 HOUR)
            AND (:filter_enabled = 0 OR port_id = :port_id)'
    );
    $stmt->execute($filterParams);
    $maxWaveValue = $stmt->fetchColumn();
    $kpi['max_wave_48h'] = is_numeric($maxWaveValue) ? (float) $maxWaveValue : null;

    // KPI 4：進行中異常通報數
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS cnt
           FROM incidents
          WHERE status IN ('OPEN', 'IN_PROGRESS')
            AND (:filter_enabled = 0 OR port_id = :port_id)"
    );
    $stmt->execute($filterParams);
    $kpi['active_incidents'] = (int) ($stmt->fetchColumn() ?: 0);

    // 啟用中的浪高警戒門檻（由資料庫讀取，不寫死）
    $stmt = $pdo->prepare(
        'SELECT berth_category, max_wave_height_m
           FROM alert_rules
          WHERE is_active = 1'
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $rule) {
        $category = (string) $rule['berth_category'];
        if ($category !== 'OPERATIONAL' && $category !== 'NON_OPERATIONAL') {
            continue;
        }
        $threshold = (float) $rule['max_wave_height_m'];
        if ($ruleThresholds[$category] === null || $threshold < $ruleThresholds[$category]) {
            $ruleThresholds[$category] = $threshold;
        }
    }

    // 各港最新預報與未來 48 小時最高浪高
    $latestStmt = $pdo->prepare(
        'SELECT forecast_time, wave_height_m, wave_period_s, wave_direction_deg, sea_surface_temp_c
           FROM weather_forecasts
          WHERE port_id = :port_id
          ORDER BY ABS(TIMESTAMPDIFF(SECOND, forecast_time, NOW())) ASC, forecast_time ASC
          LIMIT 1'
    );
    $max48Stmt = $pdo->prepare(
        'SELECT MAX(wave_height_m) AS max_wave
           FROM weather_forecasts
          WHERE port_id = :port_id
            AND forecast_time >= NOW()
            AND forecast_time <= DATE_ADD(NOW(), INTERVAL 48 HOUR)'
    );

    foreach ($weatherCards as $code => &$card) {
        if (!isset($portIdByCode[$code])) {
            continue;
        }
        $portId = $portIdByCode[$code];

        $latestStmt->execute([':port_id' => $portId]);
        $latestRow = $latestStmt->fetch();
        $card['latest'] = $latestRow !== false ? $latestRow : null;

        $max48Stmt->execute([':port_id' => $portId]);
        $max48Value = $max48Stmt->fetchColumn();
        $card['max48'] = is_numeric($max48Value) ? (float) $max48Value : null;

        $max48 = $card['max48'];
        if ($max48 === null) {
            $card['status_key'] = 'nodata';
            $card['status_label'] = '無資料';
            $card['badge_class'] = 'text-bg-secondary';
            $card['card_class'] = '';
        } elseif ($ruleThresholds['OPERATIONAL'] !== null && $max48 >= $ruleThresholds['OPERATIONAL']) {
            $card['status_key'] = 'danger';
            $card['status_label'] = '警戒超標';
            $card['badge_class'] = 'text-bg-danger';
            $card['card_class'] = 'level-danger';
        } elseif ($ruleThresholds['NON_OPERATIONAL'] !== null && $max48 >= $ruleThresholds['NON_OPERATIONAL']) {
            $card['status_key'] = 'caution';
            $card['status_label'] = '注意非作業碼頭';
            $card['badge_class'] = 'text-bg-warning';
            $card['card_class'] = 'level-caution';
        } elseif ($ruleThresholds['OPERATIONAL'] !== null || $ruleThresholds['NON_OPERATIONAL'] !== null) {
            $card['status_key'] = 'normal';
            $card['status_label'] = '正常';
            $card['badge_class'] = 'text-bg-success';
            $card['card_class'] = 'level-normal';
        } else {
            $card['status_key'] = 'norule';
            $card['status_label'] = '尚未設定門檻';
            $card['badge_class'] = 'text-bg-secondary';
            $card['card_class'] = '';
        }
    }
    unset($card);

    // 最新 10 筆船舶動態（另取 IMO 供前台顯示；支援 ?port= 篩選）
    $stmt = $pdo->prepare(
        'SELECT s.id, s.port_code, s.port_name, s.vessel_name, s.vessel_type, s.berth_code,
                s.move_type, s.prev_next_port, s.scheduled_time, s.actual_time, s.delay_minutes,
                s.delay_level, s.status, s.data_source, v.imo_no
           FROM v_vessel_delay_summary s
           JOIN vessel_movements vm ON vm.id = s.id
           LEFT JOIN vessels v ON v.id = vm.vessel_id
          WHERE (:filter_enabled = 0 OR s.port_id = :port_id)
          ORDER BY COALESCE(s.actual_time, s.scheduled_time) DESC, s.id DESC
          LIMIT :limit'
    );
    foreach ($filterParams as $paramName => $paramValue) {
        $stmt->bindValue($paramName, $paramValue, PDO::PARAM_INT);
    }
    $stmt->bindValue(':limit', 10, PDO::PARAM_INT);
    $stmt->execute();
    $latestMovements = $stmt->fetchAll();

    // 階段 7C-2／8C-2／8D：中央氣象署即時海況／潮位實測對照（動態 9 港 18 主站＋4 備援站）
    $allMarineComparison = marine_comparison_data($pdo);
    if ($allMarineComparison === null) {
        $cwaComparison = null;
    } elseif ($selectedPort === 'ALL') {
        $cwaComparison = $allMarineComparison;
    } else {
        $cwaComparison = isset($allMarineComparison[$selectedPort])
            ? [$selectedPort => $allMarineComparison[$selectedPort]]
            : [];
    }

    // 9 港營運與海象總覽（SSR 初值；即時刷新由 api_live.php 的 ports_summary 安全更新）
    $movementAgg = [];
    $aggStmt = $pdo->prepare(
        "SELECT port_id,
                SUM(CASE WHEN COALESCE(actual_time, scheduled_time) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                          AND COALESCE(actual_time, scheduled_time) < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                         THEN 1 ELSE 0 END) AS recent_7d
           FROM vessel_movements
          GROUP BY port_id"
    );
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $aggRow) {
        $movementAgg[(int) $aggRow['port_id']] = (int) ($aggRow['recent_7d'] ?? 0);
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
    foreach ($aggStmt->fetchAll() as $aggRow) {
        $noticeAgg[(string) $aggRow['near_port']] = (int) ($aggRow['cnt'] ?? 0);
    }
    $berthAgg = [];
    $aggStmt = $pdo->prepare('SELECT port_id, COUNT(*) AS cnt FROM berths GROUP BY port_id');
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $aggRow) {
        $berthAgg[(int) $aggRow['port_id']] = (int) ($aggRow['cnt'] ?? 0);
    }
    $monthlyAgg = [];
    $aggStmt = $pdo->prepare(
        "SELECT port_id, COUNT(*) AS cnt,
                MAX(CONCAT(stat_year, '-', LPAD(stat_month, 2, '0'))) AS latest_ym
           FROM port_monthly_stats
          GROUP BY port_id"
    );
    $aggStmt->execute();
    foreach ($aggStmt->fetchAll() as $aggRow) {
        $monthlyAgg[(int) $aggRow['port_id']] = [
            'cnt' => (int) ($aggRow['cnt'] ?? 0),
            'latest' => $aggRow['latest_ym'] !== null ? (string) $aggRow['latest_ym'] : null,
        ];
    }

    foreach ($allPorts as $portRow) {
        $code = (string) $portRow['port_code'];
        $portId = (int) $portRow['id'];
        $card = $weatherCards[$code] ?? null;
        $marineEntry = is_array($allMarineComparison[$code] ?? null) ? $allMarineComparison[$code] : null;
        $buoyStation = $marineEntry['stations']['BUOY'] ?? null;
        $buoyRow = is_array($buoyStation['row'] ?? null) ? $buoyStation['row'] : null;
        $buoyMissing = $marineEntry !== null
            ? marine_is_missing_station($buoyStation)
            : true;
        $buoyIsBackup = marine_station_is_backup($buoyStation);
        $tideRow = is_array($marineEntry['stations']['TIDE']['row'] ?? null) ? $marineEntry['stations']['TIDE']['row'] : null;
        $tideMissing = $marineEntry !== null
            ? marine_is_missing_station($marineEntry['stations']['TIDE'] ?? null)
            : true;

        $portsOverview[] = [
            'port_code' => $code,
            'port_name' => (string) $portRow['port_name'],
            'port_category' => (string) ($portRow['port_category'] ?? ''),
            'has_monthly_stats' => (int) ($portRow['has_monthly_stats'] ?? 0) === 1,
            'monthly_stats_rows' => (int) ($monthlyAgg[$portId]['cnt'] ?? 0),
            'monthly_stats_latest' => $monthlyAgg[$portId]['latest'] ?? null,
            'recent_7d_movements' => (int) ($movementAgg[$portId] ?? 0),
            'active_notices' => (int) ($noticeAgg[$code] ?? 0),
            'berths_total' => (int) ($berthAgg[$portId] ?? 0),
            'latest_wave_height_m' => is_array($card['latest'] ?? null) ? ($card['latest']['wave_height_m'] ?? null) : null,
            'latest_forecast_time' => is_array($card['latest'] ?? null) ? ($card['latest']['forecast_time'] ?? null) : null,
            'max_wave_48h' => $card['max48'] ?? null,
            'weather_status_key' => (string) ($card['status_key'] ?? 'nodata'),
            'weather_status_label' => (string) ($card['status_label'] ?? '無資料'),
            'weather_badge_class' => (string) ($card['badge_class'] ?? 'text-bg-secondary'),
            'buoy_wave_height_m' => (!$buoyMissing && is_array($buoyRow)) ? ($buoyRow['wave_height_m'] ?? null) : null,
            'buoy_all_missing' => $buoyMissing,
            'buoy_is_backup' => $buoyIsBackup,
            'tide_height_m' => (!$tideMissing && is_array($tideRow)) ? ($tideRow['tide_height_m'] ?? null) : null,
            'tide_all_missing' => $tideMissing,
        ];
    }
} catch (Throwable $e) {
    error_log('[public/index] 資料庫讀取失敗: ' . $e->getMessage());
    $dbError = '資料庫暫時無法讀取，請稍後再試。';
}

$selectedPortName = '全部 9 港';
if ($selectedPort !== 'ALL') {
    foreach ($allPorts as $portRow) {
        if ((string) $portRow['port_code'] === $selectedPort) {
            $selectedPortName = (string) $portRow['port_name'] . '（' . $selectedPort . '）';
            break;
        }
    }
}
$portScopeInvalid = $requestedPort !== 'ALL' && $selectedPort === 'ALL';

$formatDateTime = static function (?string $value, string $format = 'Y-m-d H:i'): string {
    if ($value === null || $value === '') {
        return '—';
    }
    $timestamp = strtotime($value);
    return $timestamp !== false ? date($format, $timestamp) : $value;
};

$formatNullableNumber = static function (mixed $value, int $decimals = 2, string $suffix = ''): string {
    if ($value === null || $value === '' || !is_numeric($value)) {
        return '—';
    }
    return number_format((float) $value, $decimals) . $suffix;
};

$delayChartPayload = [
    'labels' => ['準點', '輕微延遲', '重大延遲', '待確認'],
    'values' => [
        $delayCounts['ON_TIME'],
        $delayCounts['SLIGHT_DELAY'],
        $delayCounts['MAJOR_DELAY'],
        $delayCounts['PENDING'],
    ],
    'colors' => ['#2a9d8f', '#e0a800', '#c0392b', '#8d99ae'],
];

require __DIR__ . '/../includes/header.php';
?>
<div class="port-hero mb-4">
  <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-start gap-3">
    <div>
      <h1>港灣營運儀表板</h1>
      <p>彙整船舶動態準點表現、港區海象預警、延遲等級分布與最新進出港動態。</p>
    </div>
    <div class="text-lg-end">
      <span class="badge rounded-pill text-bg-light text-dark px-3 py-2">Asia/Taipei（UTC+08:00）</span>
      <div class="mt-2 small">資料更新時間：<span data-live-page-time><?= h(date('Y-m-d H:i:s')) ?></span></div>
    </div>
  </div>
</div>

<div class="card port-card mb-4">
  <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div>
      <div class="port-section-title"><i class="bi bi-geo-alt me-1"></i>港口範圍切換（動態 9 港）</div>
      <div class="small text-muted mt-1">目前範圍：<strong><?= h($selectedPortName) ?></strong>；KPI、最新船舶動態與中央氣象署實測對照會依所選港口篩選，9 港總覽與海象燈號固定顯示全部港口。</div>
    </div>
    <form method="get" action="<?= h(BASE_URL . '/public/index.php') ?>" class="d-flex flex-wrap align-items-center gap-2">
      <label for="home-port" class="form-label mb-0 small fw-semibold">港口</label>
      <select id="home-port" name="port" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
        <option value="ALL"<?= $selectedPort === 'ALL' ? ' selected' : '' ?>>全部 9 港</option>
        <?php foreach ($allPorts as $portOption): ?>
          <option value="<?= h((string) $portOption['port_code']) ?>"<?= $selectedPort === (string) $portOption['port_code'] ? ' selected' : '' ?>>
            <?= h((string) $portOption['port_name']) ?>（<?= h((string) $portOption['port_code']) ?>）
          </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-sm btn-port-primary">套用</button>
      <a href="<?= h(BASE_URL . '/public/index.php') ?>" class="btn btn-sm btn-outline-secondary">重設</a>
    </form>
  </div>
</div>

<?php if ($portScopeInvalid): ?>
  <div class="alert alert-warning" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>查無指定的港口代碼，已改為顯示全部 9 港。
  </div>
<?php endif; ?>

<!-- 免 F5 自動刷新狀態列（每 60 秒；JS 僅以安全 DOM 更新） -->
<div class="port-live-bar card port-card mb-4"
     data-live-refresh
     data-live-endpoint="<?= h(BASE_URL . '/public/api_live.php') ?>"
     data-live-port="<?= h($selectedPort) ?>"
     data-live-limit="10"
     data-live-mode="dashboard"
     data-live-update-list="1"
     data-live-initial-time="<?= h(date('H:i:s')) ?>">
  <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center gap-2">
    <span class="port-live-indicator" data-live-status>自動更新中（每 60 秒）</span>
    <span class="small text-muted" data-live-updated>上次更新：<?= h(date('H:i:s')) ?></span>
    <span class="small text-muted" data-live-sync>最近成功同步：—</span>
    <span class="small text-muted" data-live-stats></span>
    <div class="ms-auto d-flex flex-wrap align-items-center gap-2">
      <span class="small text-muted d-none" data-live-note></span>
      <button type="button" class="btn btn-sm btn-outline-primary" data-live-refresh-now>
        <i class="bi bi-arrow-clockwise me-1"></i>立即更新
      </button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-live-toggle aria-pressed="false">
        暫停自動更新
      </button>
    </div>
  </div>
</div>

<?php if ($dbError !== null): ?>
  <div class="alert alert-danger" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>
    <strong>資料庫連線或查詢失敗：</strong><?= h($dbError) ?>
  </div>
<?php endif; ?>

<!-- KPI 卡片 -->
<div class="row g-3 mb-4">
  <div class="col-12 col-sm-6 col-xl-3">
    <div class="port-stat-card port-kpi-card h-100">
      <div class="d-flex align-items-start gap-3">
        <span class="kpi-icon"><i class="bi bi-ship"></i></span>
        <div class="flex-grow-1">
          <div class="port-kpi-label">船舶動態總數</div>
          <div class="port-kpi-value" data-live-kpi="movement_total"><?= h(number_format($kpi['movement_total'])) ?></div>
          <div class="stat-sub">目前範圍：<?= h($selectedPortName) ?></div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-12 col-sm-6 col-xl-3">
    <div class="port-stat-card port-kpi-card accent-teal h-100">
      <div class="d-flex align-items-start gap-3">
        <span class="kpi-icon"><i class="bi bi-stopwatch"></i></span>
        <div class="flex-grow-1">
          <div class="port-kpi-label">準點率</div>
          <div class="port-kpi-value" data-live-kpi="on_time_rate">
            <?= $kpi['on_time_rate'] !== null ? h(number_format((float) $kpi['on_time_rate'], 1) . '%') : '—' ?>
          </div>
          <div class="stat-sub" data-live-kpi-sub="on-time">
            ON_TIME <?= h(number_format($kpi['on_time_cnt'])) ?> 筆／已評定 <?= h(number_format($kpi['evaluated_cnt'])) ?> 筆（排除 PENDING）
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-12 col-sm-6 col-xl-3">
    <div class="port-stat-card port-kpi-card accent-gold h-100">
      <div class="d-flex align-items-start gap-3">
        <span class="kpi-icon"><i class="bi bi-tsunami"></i></span>
        <div class="flex-grow-1">
          <div class="port-kpi-label">未來 48 小時最大預報浪高</div>
          <div class="port-kpi-value" data-live-kpi="max_wave_48h"><?= h($formatNullableNumber($kpi['max_wave_48h'], 2, ' m')) ?></div>
          <div class="stat-sub">目前範圍：<?= h($selectedPortName) ?> weather_forecasts 最大值</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-12 col-sm-6 col-xl-3">
    <div class="port-stat-card port-kpi-card accent-danger h-100">
      <div class="d-flex align-items-start gap-3">
        <span class="kpi-icon"><i class="bi bi-exclamation-octagon"></i></span>
        <div class="flex-grow-1">
          <div class="port-kpi-label">進行中異常通報數</div>
          <div class="port-kpi-value" data-live-kpi="active_incidents"><?= h(number_format($kpi['active_incidents'])) ?></div>
          <div class="stat-sub">incidents：OPEN + IN_PROGRESS</div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- 資料來源說明／即時狀態 -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-database-check me-1"></i>資料來源說明／即時狀態</span>
    <span class="small text-muted fw-normal">區分真實外部資料、系統紀錄與示範範圍</span>
  </div>
  <div class="card-body">
    <div class="row g-3 small">
      <div class="col-12 col-md-6 col-xl-3">
        <div class="border rounded-3 p-3 h-100">
          <div class="fw-semibold mb-1"><i class="bi bi-cloud-sun me-1"></i>海氣象預報</div>
          <div class="mb-1"><code>weather_forecasts</code> <span class="badge port-badge-live">真實外部資料</span></div>
          <div class="text-muted">來源：<strong>OPEN_METEO</strong>；目前 <?= h(number_format($sourceSummary['weather_open_meteo'])) ?>／<?= h(number_format($sourceSummary['weather_total'])) ?> 筆為 OPEN_METEO。</div>
        </div>
      </div>
      <div class="col-12 col-md-6 col-xl-3">
        <div class="border rounded-3 p-3 h-100">
          <div class="fw-semibold mb-1"><i class="bi bi-bar-chart-line me-1"></i>月營運統計</div>
          <div class="mb-1"><code>port_monthly_stats</code> <span class="badge port-badge-live">真實外部資料</span></div>
          <div class="text-muted">來源：<strong>8365／8368／8369／8366／43488／43479</strong> 真實統計，共 <?= h(number_format($sourceSummary['monthly_total'])) ?> 筆。7 港具月營運統計（2001-01～2026-10）；<strong>布袋港（TWBDA）與澎湖港（TWMZG）無月報資料</strong>，不臆造數字。郵輪旅客人次口徑為「郵輪母港人次＋郵輪掛靠港人次」（2001～2011 無來源資料，維持 NULL）；門哨進出車輛涵蓋 2024～2025 年（2026 官方尚未發布）。</div>
        </div>
      </div>
      <div class="col-12 col-md-6 col-xl-3">
        <div class="border rounded-3 p-3 h-100">
          <div class="fw-semibold mb-1"><i class="bi bi-ship me-1"></i>船舶動態</div>
          <div class="mb-1"><code>vessel_movements</code> <span class="badge port-badge-live">真實外部資料</span></div>
          <div class="text-muted">來源：<strong>TWPORT 8157／16826／16826_in／17017／17018</strong> 及 7 港 <strong>tpnet type 5／6／7</strong> 真實動態，共 <?= h(number_format($sourceSummary['movement_total'])) ?> 筆（TWPORT <?= h(number_format($sourceSummary['movement_twport'])) ?> 筆）。</div>
        </div>
      </div>
      <div class="col-12 col-md-6 col-xl-3">
        <div class="border rounded-3 p-3 h-100">
          <div class="fw-semibold mb-1"><i class="bi bi-geo-alt me-1"></i>航行區域</div>
          <div class="mb-1"><code>shipping_zones</code> <span class="badge port-badge-demo">示範範圍</span></div>
          <div class="text-muted">仍為示範 WGS84 範圍（<?= h(number_format($sourceSummary['zone_total'])) ?> 筆），待官方座標覆蓋（T7 暫未找到）。</div>
        </div>
      </div>
    </div>
    <div class="port-data-note mt-3">
      <i class="bi bi-water me-1"></i><code>marine_observations</code> 為<span class="badge port-badge-live ms-1">真實外部資料</span>：中央氣象署 O-B0076-001（測站中繼資料 84 站）＋O-B0075-001（逐時海況／潮位數值），目前共 <?= h(number_format($sourceSummary['marine_total'])) ?> 筆；缺測值（None／-／-99／-999）清洗為 NULL，前台以「—／缺測」誠實顯示。
    </div>
  </div>
</div>

<!-- 9 港營運與海象總覽（SSR 初值；即時刷新由 api_live.php 的 ports_summary 安全更新） -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-grid-3x3-gap me-1"></i>9 港營運與海象總覽</span>
    <span class="small text-muted fw-normal">動態讀取 ports／port_registry；月報僅 7 港具資料，布袋與澎湖誠實標註無月報</span>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover port-table port-table-sm align-middle mb-0">
        <thead>
          <tr>
            <th scope="col">港口</th>
            <th scope="col">分類</th>
            <th scope="col" class="text-end">近 7 日動態</th>
            <th scope="col" class="text-end">有效礙航布告</th>
            <th scope="col" class="text-end">碼頭數</th>
            <th scope="col">月營運統計</th>
            <th scope="col" class="text-end">浮標實測浪高</th>
            <th scope="col" class="text-end">潮位實測</th>
            <th scope="col" class="text-end">48h 最高浪高</th>
            <th scope="col">海象燈號</th>
          </tr>
        </thead>
        <tbody data-live-ports-summary>
          <?php foreach ($portsOverview as $ov): ?>
            <tr data-live-port-row="<?= h($ov['port_code']) ?>">
              <td class="text-nowrap">
                <a class="fw-semibold text-decoration-none" href="<?= h(BASE_URL . '/public/index.php?port=' . rawurlencode($ov['port_code'])) ?>"><?= h($ov['port_name']) ?></a>
                <div class="small text-muted"><?= h($ov['port_code']) ?></div>
              </td>
              <td class="text-nowrap"><?= h($ov['port_category'] === 'DOMESTIC' ? '國內商港' : '國際商港') ?></td>
              <td class="text-end"><?= h(number_format($ov['recent_7d_movements'])) ?></td>
              <td class="text-end"><?= h(number_format($ov['active_notices'])) ?></td>
              <td class="text-end"><?= h(number_format($ov['berths_total'])) ?></td>
              <td class="text-nowrap">
                <?php if ($ov['has_monthly_stats'] && $ov['monthly_stats_rows'] > 0): ?>
                  <?= h(number_format($ov['monthly_stats_rows'])) ?> 筆（至 <?= h($ov['monthly_stats_latest'] ?? '—') ?>）
                <?php else: ?>
                  <span class="text-muted">無月報資料</span>
                <?php endif; ?>
              </td>
              <td class="text-end"><?= h($formatNullableNumber($ov['buoy_wave_height_m'], 2, ' m')) ?><?= $ov['buoy_all_missing'] ? '（缺測）' : '' ?><?= !empty($ov['buoy_is_backup']) ? '（備援）' : '' ?></td>
              <td class="text-end"><?= h($formatNullableNumber($ov['tide_height_m'], 2, ' m')) ?><?= $ov['tide_all_missing'] ? '（缺測）' : '' ?></td>
              <td class="text-end"><?= h($formatNullableNumber($ov['max_wave_48h'], 2, ' m')) ?></td>
              <td class="text-nowrap"><span class="badge rounded-pill <?= h($ov['weather_badge_class']) ?>"><?= h($ov['weather_status_label']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- 港口海象警示燈號 -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-broadcast-pin me-1"></i>港口海象警示燈號</span>
    <span class="small text-muted fw-normal">依未來 48 小時最高浪高對照啟用中 alert_rules 門檻判定（動態 9 港）</span>
  </div>
  <div class="card-body">
    <div class="row g-3">
      <?php foreach ($weatherCards as $card): ?>
        <?php
          $latest = $card['latest'];
          $latestWave = is_array($latest) ? ($latest['wave_height_m'] ?? null) : null;
          $latestTime = is_array($latest) ? ($latest['forecast_time'] ?? null) : null;
        ?>
        <div class="col-12 col-md-6 col-xl-4">
          <div class="port-stat-card port-weather-card <?= h($card['card_class']) ?>">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
              <div class="d-flex align-items-center gap-2">
                <span class="fw-bold fs-5 text-dark"><?= h($card['name']) ?></span>
                <span class="badge text-bg-light border text-muted"><?= h($card['code']) ?></span>
              </div>
              <span class="badge rounded-pill <?= h($card['badge_class']) ?> px-3 py-2"><?= h($card['status_label']) ?></span>
            </div>
            <div class="row g-3">
              <div class="col-6">
                <div class="port-kpi-label">最接近目前時間預報浪高</div>
                <div class="port-kpi-value"><?= h($formatNullableNumber($latestWave, 2, ' m')) ?></div>
                <div class="stat-sub">
                  <?= is_array($latest) && $latestTime !== null ? '預報時間：' . h($formatDateTime((string) $latestTime)) : '尚無預報資料' ?>
                </div>
              </div>
              <div class="col-6">
                <div class="port-kpi-label">未來 48 小時最高浪高</div>
                <div class="port-kpi-value"><?= h($formatNullableNumber($card['max48'], 2, ' m')) ?></div>
                <div class="stat-sub">作為燈號判定依據</div>
              </div>
            </div>
            <div class="port-threshold-note mt-3 pt-2 border-top">
              門檻（alert_rules）：作業碼頭 <?= h($formatNullableNumber($ruleThresholds['OPERATIONAL'], 2, ' m')) ?>／非作業碼頭 <?= h($formatNullableNumber($ruleThresholds['NON_OPERATIONAL'], 2, ' m')) ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- 中央氣象署即時海況／潮位實測（對照 Open-Meteo 預報） -->
<div class="card port-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-water me-1"></i>中央氣象署即時海況／潮位實測</span>
    <span class="small text-muted fw-normal">實測：marine_observations（O-B0075-001 數值；O-B0076-001 測站中繼資料）｜預報：Open-Meteo weather_forecasts</span>
  </div>
  <div class="card-body" data-live-marine>
    <?php if ($cwaComparison === null): ?>
      <div class="port-empty-state">
        <i class="bi bi-cloud-slash"></i>
        <div class="fw-semibold">目前無法載入中央氣象署實測對照資料</div>
        <div class="small mt-1">請稍後再試，或由後台執行中央氣象署同步。</div>
      </div>
    <?php elseif ($cwaComparison === []): ?>
      <div class="port-empty-state">
        <i class="bi bi-inbox"></i>
        <div class="fw-semibold">目前尚無中央氣象署實測資料</div>
        <div class="small mt-1">請執行 <code>scripts/sync_cwa_observations.php</code> 或由後台一鍵同步。</div>
      </div>
    <?php else: ?>
      <div class="row g-3">
        <?php foreach ($cwaComparison as $portCode => $portEntry): ?>
          <div class="col-12 col-xl-6">
            <div class="border rounded-3 p-3 h-100">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <div class="fw-bold fs-5"><?= h((string) $portEntry['port_name']) ?></div>
                <span class="badge text-bg-light border text-muted"><?= h((string) $portCode) ?></span>
              </div>
              <?php if (($portEntry['stations']['BUOY'] ?? null) === null && ($portEntry['stations']['TIDE'] ?? null) === null): ?>
                <div class="small text-muted">此港口尚無代表測站實測資料。</div>
              <?php endif; ?>
              <?php foreach (['BUOY' => '浮標站（海況）', 'TIDE' => '潮位站'] as $obsType => $obsTypeLabel): ?>
                <?php $station = $portEntry['stations'][$obsType] ?? null; ?>
                <?php if ($station === null) { continue; } ?>
                <?php
                  $row = is_array($station['row'] ?? null) ? $station['row'] : [];
                  $forecast = is_array($station['forecast'] ?? null) ? $station['forecast'] : null;
                  $isMissing = marine_is_missing_station($station);
                  $isBackup = marine_station_is_backup($station);
                  $obsTimeText = $formatDateTime((string) ($station['obs_time'] ?? ''));
                ?>
                <div class="mb-3 <?= $obsType === 'TIDE' ? 'mb-0' : '' ?>">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
                    <div class="fw-semibold small">
                      <?= h($obsTypeLabel) ?>：
                      <?php if ($isBackup): ?>
                        <span class="text-info-emphasis">備援測站：<?= h((string) ($row['station_name'] ?? '—')) ?>（距港心 <?= h(marine_format_value($row['distance_km'] ?? null, 2, ' km')) ?>）</span>
                        <span class="text-muted">（<?= h((string) ($row['station_id'] ?? '—')) ?>；主站 <?= h((string) ($station['primary_station_id'] ?? '—')) ?> <?= h((string) ($station['fallback_reason_label'] ?? '主站無有效浮標值')) ?>）</span>
                      <?php else: ?>
                        <?= h((string) ($row['station_name'] ?? '—')) ?>
                        <span class="text-muted">（<?= h((string) ($row['station_id'] ?? '—')) ?>，距港心 <?= h(marine_format_value($row['distance_km'] ?? null, 2, ' km')) ?>）</span>
                      <?php endif; ?>
                    </div>
                    <span class="badge <?= $isMissing ? 'text-bg-secondary' : ($isBackup ? 'text-bg-info' : 'port-badge-live') ?>"><?= h($isMissing ? '缺測' : ($isBackup ? '備援實測' : '氣象署實測')) ?></span>
                  </div>
                  <div class="small text-muted mb-2">
                    觀測時間：<?= h($obsTimeText) ?>
                    <?php if ($isBackup): ?>
                      ｜此為備援測站，非主站數值
                    <?php endif; ?>
                    <?php if (($station['latest_is_missing'] ?? false) === true): ?>
                      ｜最新時段 <?= h($formatDateTime((string) $station['latest_obs_time'])) ?> 全數缺測，改顯示最近有效觀測
                    <?php endif; ?>
                    ｜對照預報時間：<?= h(is_array($forecast) ? $formatDateTime((string) ($forecast['forecast_time'] ?? '')) : '—') ?>
                  </div>
                  <?php if ($isMissing): ?>
                    <div class="small text-muted">此代表測站目前全數缺測（缺測值已清洗為 NULL，不以 0 或 -99 顯示）。</div>
                  <?php else: ?>
                    <div class="table-responsive">
                      <table class="table table-sm port-table port-table-sm align-middle mb-0">
                        <thead>
                          <tr>
                            <th scope="col">項目</th>
                            <th scope="col" class="text-end">氣象署實測</th>
                            <th scope="col" class="text-end">Open-Meteo 預報</th>
                            <th scope="col" class="text-end">差異（實測 − 預報）</th>
                          </tr>
                        </thead>
                        <tbody>
                          <?php if ($obsType === 'BUOY'): ?>
                            <?php
                              $obsWave = $row['wave_height_m'] ?? null;
                              $fcWave = is_array($forecast) ? ($forecast['wave_height_m'] ?? null) : null;
                              $obsPeriod = $row['wave_period_s'] ?? null;
                              $fcPeriod = is_array($forecast) ? ($forecast['wave_period_s'] ?? null) : null;
                              $obsTemp = $row['sea_temp_c'] ?? null;
                              $fcTemp = is_array($forecast) ? ($forecast['sea_surface_temp_c'] ?? null) : null;
                            ?>
                            <tr>
                              <td>浪高</td>
                              <td class="text-end"><?= h(marine_format_value($obsWave, 2, ' m')) ?></td>
                              <td class="text-end"><?= h(marine_format_value($fcWave, 2, ' m')) ?></td>
                              <td class="text-end"><?= h(marine_format_diff($obsWave, $fcWave, 2, ' m')) ?></td>
                            </tr>
                            <tr>
                              <td>浪週期</td>
                              <td class="text-end"><?= h(marine_format_value($obsPeriod, 2, ' s')) ?></td>
                              <td class="text-end"><?= h(marine_format_value($fcPeriod, 2, ' s')) ?></td>
                              <td class="text-end"><?= h(marine_format_diff($obsPeriod, $fcPeriod, 2, ' s')) ?></td>
                            </tr>
                            <tr>
                              <td>海表溫</td>
                              <td class="text-end"><?= h(marine_format_value($obsTemp, 1, ' °C')) ?></td>
                              <td class="text-end"><?= h(marine_format_value($fcTemp, 1, ' °C')) ?></td>
                              <td class="text-end"><?= h(marine_format_diff($obsTemp, $fcTemp, 1, ' °C')) ?></td>
                            </tr>
                            <tr>
                              <td>浪向／風速</td>
                              <td class="text-end">
                                浪向 <?= h(marine_format_value($row['wave_direction_deg'] ?? null, 0, '°')) ?>
                                ／風速 <?= h(marine_format_value($row['wind_speed_ms'] ?? null, 1, ' m/s')) ?>
                              </td>
                              <td class="text-end">浪向 <?= h(marine_format_value(is_array($forecast) ? ($forecast['wave_direction_deg'] ?? null) : null, 0, '°')) ?></td>
                              <td class="text-end">—</td>
                            </tr>
                          <?php else: ?>
                            <?php
                              $obsTide = $row['tide_height_m'] ?? null;
                              $obsTemp = $row['sea_temp_c'] ?? null;
                              $fcTemp = is_array($forecast) ? ($forecast['sea_surface_temp_c'] ?? null) : null;
                            ?>
                            <tr>
                              <td>潮位</td>
                              <td class="text-end"><?= h(marine_format_value($obsTide, 2, ' m')) ?></td>
                              <td class="text-end">—</td>
                              <td class="text-end">—</td>
                            </tr>
                            <tr>
                              <td>潮位狀態</td>
                              <td class="text-end"><?= h(($row['tide_status'] ?? null) !== null && $row['tide_status'] !== '' ? (string) $row['tide_status'] : '—') ?></td>
                              <td class="text-end">—</td>
                              <td class="text-end">—</td>
                            </tr>
                            <tr>
                              <td>海表溫</td>
                              <td class="text-end"><?= h(marine_format_value($obsTemp, 1, ' °C')) ?></td>
                              <td class="text-end"><?= h(marine_format_value($fcTemp, 1, ' °C')) ?></td>
                              <td class="text-end"><?= h(marine_format_diff($obsTemp, $fcTemp, 1, ' °C')) ?></td>
                            </tr>
                          <?php endif; ?>
                        </tbody>
                      </table>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="port-data-note mt-3">
        <i class="bi bi-info-circle me-1"></i>代表測站以 O-B0076-001 測站座標挑選各港港心 35 公里內最近浮標站與潮位站（9 港 18 主站）；另登錄 4 個備援浮標站，主站無有效浮標值或最新時段浪高／海溫缺測且有備援站有效觀測時，明示「備援測站：…（距港心 … km）」改顯示備援，不冒充主站。Open-Meteo 預報為同一小時（最接近觀測時間）之網格預報值，僅供對照。缺測欄位（例如浮標站無潮位、潮位站無浪高、最新時段全數缺測）一律顯示「—／缺測」，不顯示 -99 或假 0。
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="row g-4">
  <!-- 延遲等級分布圖 -->
  <div class="col-12 col-lg-5">
    <div class="card port-card h-100">
      <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-pie-chart me-1"></i>延遲等級分布圖</span>
        <span class="small text-muted fw-normal">v_vessel_delay_summary</span>
      </div>
      <div class="card-body">
        <div class="port-chart-box chart-sm">
          <canvas id="delayChart" aria-label="延遲等級分布圖：準點、輕微延遲、重大延遲、待確認" role="img"></canvas>
        </div>
        <div class="port-data-note text-center mt-2">
          輕微延遲：31–120 分鐘；重大延遲：超過 120 分鐘。
        </div>
      </div>
    </div>
  </div>

  <!-- 最新 10 筆船舶動態 -->
  <div class="col-12 col-lg-7">
    <div class="card port-card h-100">
      <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-clock-history me-1"></i>最新 10 筆船舶動態</span>
        <a class="btn btn-sm btn-outline-primary" href="<?= h(BASE_URL . '/public/movements.php') ?>">
          查看全部動態 <i class="bi bi-arrow-right ms-1"></i>
        </a>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-hover port-table port-table-sm align-middle mb-0">
            <thead>
              <tr>
                <th scope="col">時間</th>
                <th scope="col">港口</th>
                <th scope="col">船名</th>
                <th scope="col">動態／碼頭</th>
                <th scope="col">延遲等級</th>
                <th scope="col">狀態</th>
                <th scope="col">資料來源</th>
              </tr>
            </thead>
            <tbody data-live-movements>
              <?php if ($latestMovements === []): ?>
                <tr>
                  <td colspan="7">
                    <div class="port-empty-state">
                      <i class="bi bi-inbox"></i>
                      <div class="fw-semibold">目前尚無船舶動態資料</div>
                      <div class="small mt-1">請確認資料是否已匯入或同步。</div>
                    </div>
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($latestMovements as $row): ?>
                  <?php
                    $moveType = (string) $row['move_type'];
                    $status = (string) $row['status'];
                    $delayLevel = (string) $row['delay_level'];
                    $source = (string) $row['data_source'];
                    $isDemo = strtoupper($source) === 'DEMO_SEED';
                    $delayMinutes = $row['delay_minutes'];
                    $delayMinutesText = $delayMinutes === null
                        ? '—'
                        : (((int) $delayMinutes > 0 ? '+' : '') . (int) $delayMinutes . ' 分鐘');
                    $effectiveTime = $row['actual_time'] ?? $row['scheduled_time'];
                  ?>
                  <tr>
                    <td class="text-nowrap">
                      <div class="fw-semibold"><?= h($formatDateTime($effectiveTime !== null ? (string) $effectiveTime : null)) ?></div>
                      <?php if ($row['actual_time'] !== null && $row['scheduled_time'] !== null): ?>
                        <div class="small text-muted">表定 <?= h($formatDateTime((string) $row['scheduled_time'])) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="text-nowrap">
                      <div><?= h($row['port_name']) ?></div>
                      <div class="small text-muted"><?= h($row['port_code']) ?></div>
                    </td>
                    <td>
                      <div class="fw-semibold"><?= h($row['vessel_name']) ?></div>
                      <div class="small text-muted"><?= h($row['vessel_type'] ?? '—') ?><?php if (($row['imo_no'] ?? '') !== null && ($row['imo_no'] ?? '') !== ''): ?>｜IMO <?= h((string) $row['imo_no']) ?><?php endif; ?></div>
                    </td>
                    <td>
                      <div><?= h($moveTypeLabels[$moveType] ?? $moveType) ?></div>
                      <div class="small text-muted">
                        碼頭：<?= h($row['berth_code'] ?? '—') ?>
                        <?php if (($row['prev_next_port'] ?? '') !== ''): ?>
                          ／<?= h($row['prev_next_port']) ?>
                        <?php endif; ?>
                      </div>
                    </td>
                    <td class="text-nowrap">
                      <span class="badge <?= h($delayBadgeClasses[$delayLevel] ?? 'text-bg-secondary') ?>">
                        <?= h($delayLevelLabels[$delayLevel] ?? $delayLevel) ?>
                      </span>
                      <div class="small text-muted mt-1"><?= h($delayMinutesText) ?></div>
                    </td>
                    <td class="text-nowrap">
                      <span class="badge <?= h($statusBadgeClasses[$status] ?? 'text-bg-secondary') ?>">
                        <?= h($statusLabels[$status] ?? $status) ?>
                      </span>
                    </td>
                    <td class="text-nowrap">
                      <span class="badge <?= $isDemo ? 'port-badge-demo' : 'port-badge-live' ?>">
                        <?= h($isDemo ? '示範資料 DEMO_SEED' : '外部資料 ' . $source) ?>
                      </span>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<script type="application/json" id="delay-chart-data"><?= json_encode($delayChartPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var canvas = document.getElementById('delayChart');
  var dataEl = document.getElementById('delay-chart-data');
  if (!canvas || !dataEl || !window.Chart) {
    return;
  }
  var payload;
  try {
    payload = JSON.parse(dataEl.textContent || '{}');
  } catch (e) {
    return;
  }
  new window.Chart(canvas, {
    type: 'doughnut',
    data: {
      labels: payload.labels || [],
      datasets: [{
        data: payload.values || [],
        backgroundColor: payload.colors || [],
        borderColor: '#ffffff',
        borderWidth: 2
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      cutout: '55%',
      plugins: {
        legend: {
          position: 'bottom',
          labels: {
            boxWidth: 12,
            padding: 14,
            font: { size: 12 }
          }
        },
        tooltip: {
          callbacks: {
            label: function (ctx) {
              var values = ctx.dataset.data || [];
              var total = 0;
              for (var i = 0; i < values.length; i++) {
                total += Number(values[i] || 0);
              }
              var value = Number(ctx.parsed || 0);
              var pct = total > 0 ? (value / total * 100).toFixed(1) : '0.0';
              return ctx.label + '：' + value.toLocaleString('zh-TW') + ' 筆（' + pct + '%）';
            }
          }
        }
      }
    }
  });
});
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
