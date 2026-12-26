<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';

start_session();

$pageTitle = '船舶動態查詢';
$includeLiveRefresh = true;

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

$delayLevelOptions = [
    'ON_TIME' => '準點（≤ 30 分）',
    'SLIGHT_DELAY' => '輕微延遲（31–120 分）',
    'MAJOR_DELAY' => '重大延遲（> 120 分）',
    'PENDING' => '待確認（尚無實際時間）',
];

$delayLevelBadgeClasses = [
    'ON_TIME' => 'text-bg-success',
    'SLIGHT_DELAY' => 'text-bg-warning',
    'MAJOR_DELAY' => 'text-bg-danger',
    'PENDING' => 'text-bg-secondary',
];

$dataSourceOptions = [
    'TWPORT_8157' => 'TWPORT_8157（高雄港進港預報）',
    'TWPORT_16826' => 'TWPORT_16826（高雄港最近 24 小時出港）',
    'TWPORT_16826_IN' => 'TWPORT_16826_IN（高雄 24h 實際進港/移泊 16826 type=6）',
    'TWPORT_17017' => 'TWPORT_17017（基隆港最近 24 小時出港）',
    'TWPORT_17018' => 'TWPORT_17018（基隆進港預報 17018）',
];
// 階段 8C-2：7 港 tpnet type 5／6／7 來源（進港預報／進港實際／出港實際）
$tpnetMultiPortLabels = [
    'TWTPE' => '臺北港',
    'TWTXG' => '臺中港',
    'TWHUN' => '花蓮港',
    'TWSUO' => '蘇澳港',
    'TWAPG' => '安平港',
    'TWBDA' => '布袋港',
    'TWMZG' => '澎湖港（馬公）',
];
$tpnetMultiPortKeys = [
    'TWTPE' => 'TPE',
    'TWTXG' => 'TXG',
    'TWHUN' => 'HUN',
    'TWSUO' => 'SUO',
    'TWAPG' => 'APG',
    'TWBDA' => 'PUT',
    'TWMZG' => 'MZG',
];
$tpnetTypeLabels = [
    '5' => '進港預報',
    '6' => '進港實際',
    '7' => '出港實際',
];
foreach ($tpnetMultiPortLabels as $tpnetPortCode => $tpnetPortName) {
    $tpnetKey = $tpnetMultiPortKeys[$tpnetPortCode];
    foreach ($tpnetTypeLabels as $tpnetType => $tpnetTypeLabel) {
        $tpnetSourceKey = 'TWPORT_' . $tpnetKey . '_T' . $tpnetType;
        $dataSourceOptions[$tpnetSourceKey] = $tpnetSourceKey . '（' . $tpnetPortName . ' tpnet type=' . $tpnetType . ' ' . $tpnetTypeLabel . '）';
    }
}

$perPage = 15;
$pdo = null;
$dbError = null;
$ports = [];

try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id, port_code, port_name FROM ports ORDER BY sort_order ASC, id ASC');
    $stmt->execute();
    $ports = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('[public/movements] 港口清單讀取失敗: ' . $e->getMessage());
    $dbError = '資料庫暫時無法讀取，請稍後再試。';
}

$validPortIds = [];
foreach ($ports as $port) {
    $validPortIds[] = (int) $port['id'];
}

$validateDate = static function (string $value): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return '';
    }
    try {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    } catch (Throwable $e) {
        return '';
    }
    if ($date === false || $date->format('Y-m-d') !== $value) {
        return '';
    }
    return $value;
};

$rawPortId = trim((string) ($_GET['port_id'] ?? ''));
$filterPortId = '';
if ($rawPortId !== '' && ctype_digit($rawPortId) && in_array((int) $rawPortId, $validPortIds, true)) {
    $filterPortId = (string) (int) $rawPortId;
}

$rawSource = strtoupper(trim((string) ($_GET['source'] ?? '')));
$filterSource = array_key_exists($rawSource, $dataSourceOptions) ? $rawSource : '';

$rawMoveType = strtoupper(trim((string) ($_GET['move_type'] ?? '')));
$filterMoveType = array_key_exists($rawMoveType, $moveTypeLabels) ? $rawMoveType : '';

$rawStatus = strtoupper(trim((string) ($_GET['status'] ?? '')));
$filterStatus = array_key_exists($rawStatus, $statusLabels) ? $rawStatus : '';

$rawDelayLevel = strtoupper(trim((string) ($_GET['delay_level'] ?? '')));
$filterDelayLevel = array_key_exists($rawDelayLevel, $delayLevelLabels) ? $rawDelayLevel : '';

$filterDateFrom = $validateDate(trim((string) ($_GET['date_from'] ?? '')));
$filterDateTo = $validateDate(trim((string) ($_GET['date_to'] ?? '')));

$filterKeyword = trim((string) ($_GET['keyword'] ?? ''));
if ($filterKeyword !== '') {
    $filterKeyword = mb_substr($filterKeyword, 0, 100, 'UTF-8');
}

$filters = [
    'source' => $filterSource,
    'port_id' => $filterPortId,
    'move_type' => $filterMoveType,
    'status' => $filterStatus,
    'delay_level' => $filterDelayLevel,
    'date_from' => $filterDateFrom,
    'date_to' => $filterDateTo,
    'keyword' => $filterKeyword,
];

$rawPage = trim((string) ($_GET['page'] ?? '1'));
$page = (ctype_digit($rawPage) && (int) $rawPage > 0) ? min((int) $rawPage, 1000000) : 1;

$export = strtolower(trim((string) ($_GET['export'] ?? '')));

$whereClauses = [];
$whereParams = [];

if ($filters['source'] !== '') {
    $whereClauses[] = 'data_source = :data_source';
    $whereParams[':data_source'] = $filters['source'];
}
if ($filters['port_id'] !== '') {
    $whereClauses[] = 'port_id = :port_id';
    $whereParams[':port_id'] = (int) $filters['port_id'];
}
if ($filters['move_type'] !== '') {
    $whereClauses[] = 'move_type = :move_type';
    $whereParams[':move_type'] = $filters['move_type'];
}
if ($filters['status'] !== '') {
    $whereClauses[] = 'status = :status';
    $whereParams[':status'] = $filters['status'];
}
if ($filters['delay_level'] !== '') {
    $whereClauses[] = 'delay_level COLLATE utf8mb4_unicode_ci = :delay_level';
    $whereParams[':delay_level'] = $filters['delay_level'];
}
if ($filters['date_from'] !== '') {
    $whereClauses[] = 'COALESCE(actual_time, scheduled_time) >= :date_from';
    $whereParams[':date_from'] = $filters['date_from'] . ' 00:00:00';
}
if ($filters['date_to'] !== '') {
    $whereClauses[] = 'COALESCE(actual_time, scheduled_time) <= :date_to';
    $whereParams[':date_to'] = $filters['date_to'] . ' 23:59:59';
}
if ($filters['keyword'] !== '') {
    $escapedKeyword = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['keyword']);
    $likeKeyword = '%' . $escapedKeyword . '%';
    $whereClauses[] = '(vessel_name LIKE :kw_vessel OR berth_code LIKE :kw_berth OR prev_next_port LIKE :kw_port)';
    $whereParams[':kw_vessel'] = $likeKeyword;
    $whereParams[':kw_berth'] = $likeKeyword;
    $whereParams[':kw_port'] = $likeKeyword;
}

$whereSql = $whereClauses !== [] ? ' WHERE ' . implode(' AND ', $whereClauses) : '';

$bindParams = static function (PDOStatement $stmt, array $params): void {
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
};

$selectColumns = 'id, port_id, port_code, port_name, vessel_name, vessel_type, berth_code,
                  move_type, prev_next_port, scheduled_time, actual_time, delay_minutes,
                  delay_level, status, data_source';

$totalRows = 0;
$totalPages = 1;
$rows = [];

if ($pdo !== null && $dbError === null) {
    try {
        $countStmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM v_vessel_delay_summary' . $whereSql);
        $bindParams($countStmt, $whereParams);
        $countStmt->execute();
        $totalRows = (int) ($countStmt->fetchColumn() ?: 0);
        $totalPages = max(1, (int) ceil($totalRows / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        // CSV 匯出：套用相同篩選條件，不受分頁上限限制
        if ($export === 'csv') {
            $exportStmt = $pdo->prepare(
                'SELECT ' . $selectColumns . '
                   FROM v_vessel_delay_summary' . $whereSql . '
                  ORDER BY COALESCE(actual_time, scheduled_time) DESC, id DESC'
            );
            $bindParams($exportStmt, $whereParams);
            $exportStmt->execute();

            $csvHeaders = [
                '編號',
                '港口代碼',
                '港口名稱',
                '船名',
                '船舶類型',
                '碼頭代碼',
                '動態類型',
                '前後港',
                '表定時間',
                '實際時間',
                '延遲分鐘',
                '延遲等級',
                '狀態',
                '資料來源',
            ];

            $csvRows = (static function () use ($exportStmt, $moveTypeLabels, $delayLevelLabels, $statusLabels): Generator {
                while (($row = $exportStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    yield [
                        (string) $row['id'],
                        (string) $row['port_code'],
                        (string) $row['port_name'],
                        (string) $row['vessel_name'],
                        (string) ($row['vessel_type'] ?? ''),
                        (string) ($row['berth_code'] ?? ''),
                        $moveTypeLabels[(string) $row['move_type']] ?? (string) $row['move_type'],
                        (string) ($row['prev_next_port'] ?? ''),
                        (string) ($row['scheduled_time'] ?? ''),
                        (string) ($row['actual_time'] ?? ''),
                        $row['delay_minutes'] !== null ? (string) $row['delay_minutes'] : '',
                        $delayLevelLabels[(string) $row['delay_level']] ?? (string) $row['delay_level'],
                        $statusLabels[(string) $row['status']] ?? (string) $row['status'],
                        (string) $row['data_source'],
                    ];
                }
            })();

            $filename = 'vessel_movements_' . date('Ymd_His') . '.csv';
            safe_csv_download($filename, $csvHeaders, $csvRows);
        }

        // 分頁查詢
        $dataStmt = $pdo->prepare(
            'SELECT ' . $selectColumns . '
               FROM v_vessel_delay_summary' . $whereSql . '
              ORDER BY COALESCE(actual_time, scheduled_time) DESC, id DESC
              LIMIT :limit OFFSET :offset'
        );
        $bindParams($dataStmt, $whereParams);
        $dataStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $dataStmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $dataStmt->execute();
        $rows = $dataStmt->fetchAll();
    } catch (Throwable $e) {
        error_log('[public/movements] 船舶動態查詢失敗: ' . $e->getMessage());
        $dbError = '資料庫暫時無法讀取，請稍後再試。';
        $rows = [];
        $totalRows = 0;
        $totalPages = 1;
    }
}

$activeFilterQuery = array_filter(
    $filters,
    static fn (mixed $value): bool => $value !== '' && $value !== null
);

$pageUrl = static function (int $targetPage) use ($filters): string {
    $query = array_filter(
        $filters,
        static fn (mixed $value): bool => $value !== '' && $value !== null
    );
    if ($targetPage > 1) {
        $query['page'] = $targetPage;
    }
    $queryString = http_build_query($query);
    return BASE_URL . '/public/movements.php' . ($queryString !== '' ? '?' . $queryString : '');
};

$exportQuery = $activeFilterQuery;
$exportQuery['export'] = 'csv';
$exportUrl = BASE_URL . '/public/movements.php?' . http_build_query($exportQuery);

$hasActiveFilters = $activeFilterQuery !== [];
$activeFilterCount = count($activeFilterQuery);

// 階段 7C-3：免 F5 自動刷新參數（非第 1 頁或有篩選條件時僅更新狀態列，保留當前列表）
$livePort = 'ALL';
if ($filterPortId !== '') {
    foreach ($ports as $portRow) {
        if ((string) $portRow['id'] === $filterPortId) {
            $livePort = (string) $portRow['port_code'];
            break;
        }
    }
}
$liveUpdateList = ($dbError === null && $page === 1 && !$hasActiveFilters) ? '1' : '0';
$liveInitialTime = date('H:i:s');

$formatDateTime = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '—';
    }
    $timestamp = strtotime($value);
    return $timestamp !== false ? date('Y-m-d H:i', $timestamp) : $value;
};

$windowStart = max(1, $page - 2);
$windowEnd = min($totalPages, $page + 2);

require __DIR__ . '/../includes/header.php';
?>
<div class="port-hero mb-4">
  <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-start gap-3">
    <div>
      <h1>船舶動態複合查詢</h1>
      <p>依資料來源、港口、動態類型、狀態、延遲等級、日期區間與關鍵字查詢船舶動態，並可將目前篩選結果匯出為 CSV。</p>
    </div>
    <div class="text-lg-end">
      <span class="badge rounded-pill text-bg-light text-dark px-3 py-2">資料來源：v_vessel_delay_summary</span>
      <div class="mt-2 small">每頁 <?= h((string) $perPage) ?> 筆</div>
    </div>
  </div>
</div>

<!-- 免 F5 自動刷新狀態列（每 60 秒；JS 僅以安全 DOM 更新） -->
<div class="port-live-bar card port-card mb-4"
     data-live-refresh
     data-live-endpoint="<?= h(BASE_URL . '/public/api_live.php') ?>"
     data-live-port="<?= h($livePort) ?>"
     data-live-limit="<?= h((string) $perPage) ?>"
     data-live-mode="movements"
     data-live-update-list="<?= h($liveUpdateList) ?>"
     data-live-initial-time="<?= h($liveInitialTime) ?>">
  <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center gap-2">
    <span class="port-live-indicator" data-live-status>自動更新中（每 60 秒）</span>
    <span class="small text-muted" data-live-updated>上次更新：<?= h($liveInitialTime) ?></span>
    <span class="small text-muted" data-live-sync>最近成功同步：—</span>
    <span class="small text-muted" data-live-stats></span>
    <div class="ms-auto d-flex flex-wrap align-items-center gap-2">
      <span class="small text-muted<?= $liveUpdateList === '1' ? ' d-none' : '' ?>" data-live-note><?= $liveUpdateList === '1' ? '' : '篩選檢視中，保留當前列表（僅更新狀態列）' ?></span>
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

<div class="card port-card port-filter-card mb-4">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-funnel me-1"></i>查詢條件</span>
    <?php if ($hasActiveFilters): ?>
      <span class="badge text-bg-primary fw-normal">已套用 <?= h((string) $activeFilterCount) ?> 項篩選條件</span>
    <?php else: ?>
      <span class="small text-muted fw-normal">目前未套用篩選條件</span>
    <?php endif; ?>
  </div>
  <div class="card-body">
    <form method="get" action="<?= h(BASE_URL . '/public/movements.php') ?>">
      <div class="row g-3">
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-source" class="form-label">資料來源</label>
          <select id="filter-source" name="source" class="form-select form-select-sm">
            <option value="">全部來源</option>
            <?php foreach ($dataSourceOptions as $value => $label): ?>
              <option value="<?= h($value) ?>"<?= $filters['source'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-port" class="form-label">港口</label>
          <select id="filter-port" name="port_id" class="form-select form-select-sm">
            <option value="">全部港口</option>
            <?php foreach ($ports as $port): ?>
              <option value="<?= h((string) $port['id']) ?>"<?= $filters['port_id'] === (string) $port['id'] ? ' selected' : '' ?>>
                <?= h($port['port_name']) ?>（<?= h($port['port_code']) ?>）
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-move-type" class="form-label">動態類型</label>
          <select id="filter-move-type" name="move_type" class="form-select form-select-sm">
            <option value="">全部類型</option>
            <?php foreach ($moveTypeLabels as $value => $label): ?>
              <option value="<?= h($value) ?>"<?= $filters['move_type'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-status" class="form-label">狀態</label>
          <select id="filter-status" name="status" class="form-select form-select-sm">
            <option value="">全部狀態</option>
            <?php foreach ($statusLabels as $value => $label): ?>
              <option value="<?= h($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-delay-level" class="form-label">延遲等級</label>
          <select id="filter-delay-level" name="delay_level" class="form-select form-select-sm">
            <option value="">全部等級</option>
            <?php foreach ($delayLevelOptions as $value => $label): ?>
              <option value="<?= h($value) ?>"<?= $filters['delay_level'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-date-from" class="form-label">日期起（含當日 00:00:00）</label>
          <input type="date" id="filter-date-from" name="date_from" class="form-control form-control-sm" value="<?= h($filters['date_from']) ?>">
        </div>
        <div class="col-12 col-sm-6 col-lg-3">
          <label for="filter-date-to" class="form-label">日期迄（含當日 23:59:59）</label>
          <input type="date" id="filter-date-to" name="date_to" class="form-control form-control-sm" value="<?= h($filters['date_to']) ?>">
        </div>
        <div class="col-12 col-lg-6">
          <label for="filter-keyword" class="form-label">關鍵字（船名／碼頭代碼／前後港）</label>
          <input type="text" id="filter-keyword" name="keyword" class="form-control form-control-sm" maxlength="100" value="<?= h($filters['keyword']) ?>" placeholder="例如：貨櫃、KHH-01、高雄">
        </div>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
        <button type="submit" class="btn btn-sm btn-port-primary">
          <i class="bi bi-search me-1"></i>查詢
        </button>
        <a href="<?= h(BASE_URL . '/public/movements.php') ?>" class="btn btn-sm btn-outline-secondary">
          <i class="bi bi-arrow-counterclockwise me-1"></i>重設條件
        </a>
        <a href="<?= h($exportUrl) ?>" class="btn btn-sm btn-outline-success ms-lg-auto">
          <i class="bi bi-filetype-csv me-1"></i>匯出目前篩選結果 CSV
        </a>
      </div>
      <div class="form-text mt-2">
        日期區間比對 COALESCE(actual_time, scheduled_time)；匯出 CSV 會包含目前篩選條件的全部結果，不受每頁 <?= h((string) $perPage) ?> 筆限制。
      </div>
    </form>
  </div>
</div>

<div class="card port-card">
  <div class="port-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-list-ul me-1"></i>查詢結果</span>
    <span class="small text-muted fw-normal">
      共 <strong data-live-total><?= h(number_format($totalRows)) ?></strong> 筆，第 <?= h((string) $page) ?> ／ <?= h((string) $totalPages) ?> 頁
    </span>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover port-table port-table-sm align-middle mb-0">
        <thead>
          <tr>
            <th scope="col">表定／實際時間</th>
            <th scope="col">港口</th>
            <th scope="col">船名／類型</th>
            <th scope="col">碼頭</th>
            <th scope="col">動態／前後港</th>
            <th scope="col">延遲</th>
            <th scope="col">狀態</th>
            <th scope="col">資料來源</th>
          </tr>
        </thead>
        <tbody data-live-movements>
          <?php if ($dbError !== null): ?>
            <tr>
              <td colspan="8">
                <div class="port-empty-state">
                  <i class="bi bi-exclamation-triangle"></i>
                  <div class="fw-semibold">目前無法取得船舶動態資料</div>
                  <div class="small mt-1">請確認資料庫連線狀態後再試。</div>
                </div>
              </td>
            </tr>
          <?php elseif ($rows === []): ?>
            <tr>
              <td colspan="8">
                <div class="port-empty-state">
                  <i class="bi bi-inbox"></i>
                  <div class="fw-semibold">查無符合條件的船舶動態</div>
                  <div class="small mt-1">請調整港口、日期區間或關鍵字條件後再試。</div>
                  <?php if ($hasActiveFilters): ?>
                    <a class="btn btn-sm btn-outline-primary mt-3" href="<?= h(BASE_URL . '/public/movements.php') ?>">
                      <i class="bi bi-arrow-counterclockwise me-1"></i>清除所有篩選條件
                    </a>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($rows as $row): ?>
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
              ?>
              <tr>
                <td class="text-nowrap">
                  <div><span class="small text-muted">表定</span> <?= h($formatDateTime($row['scheduled_time'] !== null ? (string) $row['scheduled_time'] : null)) ?></div>
                  <div><span class="small text-muted">實際</span> <?= h($formatDateTime($row['actual_time'] !== null ? (string) $row['actual_time'] : null)) ?></div>
                </td>
                <td class="text-nowrap">
                  <div class="fw-semibold"><?= h($row['port_name']) ?></div>
                  <div class="small text-muted"><?= h($row['port_code']) ?></div>
                </td>
                <td>
                  <div class="fw-semibold"><?= h($row['vessel_name']) ?></div>
                  <div class="small text-muted"><?= h($row['vessel_type'] ?? '—') ?></div>
                </td>
                <td class="text-nowrap">
                  <?php if (($row['berth_code'] ?? '') !== ''): ?>
                    <code><?= h($row['berth_code']) ?></code>
                  <?php else: ?>
                    <span class="text-muted">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div><?= h($moveTypeLabels[$moveType] ?? $moveType) ?></div>
                  <div class="small text-muted"><?= h(($row['prev_next_port'] ?? '') !== '' ? $row['prev_next_port'] : '—') ?></div>
                </td>
                <td class="text-nowrap">
                  <span class="badge <?= h($delayLevelBadgeClasses[$delayLevel] ?? 'text-bg-secondary') ?>">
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
  <?php if ($dbError === null && $totalRows > 0): ?>
    <div class="card-body border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="small text-muted">
        第 <?= h((string) ($totalRows > 0 ? (($page - 1) * $perPage + 1) : 0)) ?>–<?= h((string) min($totalRows, $page * $perPage)) ?> 筆，共 <?= h(number_format($totalRows)) ?> 筆
      </div>
      <?php if ($totalPages > 1): ?>
        <nav aria-label="船舶動態分頁">
          <ul class="pagination pagination-sm mb-0">
            <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>">
              <a class="page-link" href="<?= h($pageUrl(max(1, $page - 1))) ?>"<?= $page <= 1 ? ' tabindex="-1" aria-disabled="true"' : '' ?>>上一頁</a>
            </li>
            <?php if ($windowStart > 1): ?>
              <li class="page-item">
                <a class="page-link" href="<?= h($pageUrl(1)) ?>">1</a>
              </li>
              <?php if ($windowStart > 2): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
              <?php endif; ?>
            <?php endif; ?>
            <?php for ($pageNo = $windowStart; $pageNo <= $windowEnd; $pageNo++): ?>
              <li class="page-item<?= $pageNo === $page ? ' active' : '' ?>">
                <a class="page-link" href="<?= h($pageUrl($pageNo)) ?>"<?= $pageNo === $page ? ' aria-current="page"' : '' ?>><?= h((string) $pageNo) ?></a>
              </li>
            <?php endfor; ?>
            <?php if ($windowEnd < $totalPages): ?>
              <?php if ($windowEnd < $totalPages - 1): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
              <?php endif; ?>
              <li class="page-item">
                <a class="page-link" href="<?= h($pageUrl($totalPages)) ?>"><?= h((string) $totalPages) ?></a>
              </li>
            <?php endif; ?>
            <li class="page-item<?= $page >= $totalPages ? ' disabled' : '' ?>">
              <a class="page-link" href="<?= h($pageUrl(min($totalPages, $page + 1))) ?>"<?= $page >= $totalPages ? ' tabindex="-1" aria-disabled="true"' : '' ?>>下一頁</a>
            </li>
          </ul>
        </nav>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
