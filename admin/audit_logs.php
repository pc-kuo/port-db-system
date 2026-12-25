<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/admin_helpers.php';

start_session();
require_login();
$user = require_role(['ADMIN']);

$pageTitle = '稽核日誌';
$pdo = db();

$actionLabels = [
    'INSERT' => '新增',
    'UPDATE' => '更新',
    'DELETE' => '刪除',
];
$actionBadgeClasses = [
    'INSERT' => 'port-status-badge status-active',
    'UPDATE' => 'port-status-badge status-pending',
    'DELETE' => 'port-status-badge status-rejected',
];

/**
 * 將 JSON 欄位格式化為易讀縮排文字；非 JSON 時保留原文。
 */
function audit_format_json(?string $raw): string
{
    if ($raw === null || $raw === '') {
        return '—';
    }
    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return $raw;
    }
    $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    return $encoded === false ? $raw : $encoded;
}

$tableOptions = [];
try {
    $stmt = $pdo->prepare('SELECT DISTINCT table_name FROM audit_logs ORDER BY table_name ASC');
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        $tableOptions[] = (string) $row['table_name'];
    }
} catch (Throwable $e) {
    admin_log_db_error($e, '稽核日誌資料表清單');
}

$filterTable = admin_get_string('table_name');
if ($filterTable !== '' && !in_array($filterTable, $tableOptions, true)) {
    $filterTable = '';
}
$filterAction = strtoupper(admin_get_string('action'));
if (!array_key_exists($filterAction, $actionLabels)) {
    $filterAction = '';
}
$filterDateFrom = admin_validate_date(admin_get_string('date_from'));
$filterDateTo = admin_validate_date(admin_get_string('date_to'));

$perPage = 20;
$page = 1;
$pageRaw = admin_get_string('page');
if ($pageRaw !== '' && ctype_digit($pageRaw) && (int) $pageRaw > 0) {
    $page = min((int) $pageRaw, 1000000);
}

$whereClauses = [];
$whereParams = [];
if ($filterTable !== '') {
    $whereClauses[] = 'table_name = :table_name';
    $whereParams[':table_name'] = $filterTable;
}
if ($filterAction !== '') {
    $whereClauses[] = 'action = :action';
    $whereParams[':action'] = $filterAction;
}
if ($filterDateFrom !== '') {
    $whereClauses[] = 'changed_at >= :date_from';
    $whereParams[':date_from'] = $filterDateFrom . ' 00:00:00';
}
if ($filterDateTo !== '') {
    $whereClauses[] = 'changed_at <= :date_to';
    $whereParams[':date_to'] = $filterDateTo . ' 23:59:59';
}
$whereSql = $whereClauses !== [] ? ' WHERE ' . implode(' AND ', $whereClauses) : '';

$totalRows = 0;
$totalPages = 1;
$logs = [];
$listError = null;

try {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM audit_logs' . $whereSql);
    admin_bind_params($stmt, $whereParams);
    $stmt->execute();
    $totalRows = (int) $stmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        'SELECT id, table_name, record_id, action, old_data, new_data, changed_at
           FROM audit_logs' . $whereSql . '
          ORDER BY changed_at DESC, id DESC
          LIMIT :limit_rows OFFSET :offset_rows'
    );
    admin_bind_params($stmt, $whereParams);
    $stmt->bindValue(':limit_rows', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset_rows', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $logs = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '稽核日誌查詢');
    $listError = '無法載入稽核日誌，請稍後再試。';
}

$filterQuery = [];
if ($filterTable !== '') {
    $filterQuery['table_name'] = $filterTable;
}
if ($filterAction !== '') {
    $filterQuery['action'] = $filterAction;
}
if ($filterDateFrom !== '') {
    $filterQuery['date_from'] = $filterDateFrom;
}
if ($filterDateTo !== '') {
    $filterQuery['date_to'] = $filterDateTo;
}

$buildPageUrl = static function (int $targetPage) use ($filterQuery): string {
    $query = $filterQuery;
    if ($targetPage > 1) {
        $query['page'] = $targetPage;
    }
    $qs = http_build_query($query);
    return BASE_URL . '/admin/audit_logs.php' . ($qs !== '' ? '?' . $qs : '');
};

require __DIR__ . '/../includes/header.php';
?>
<div class="row g-4">
  <div class="col-12 col-lg-3">
    <?php require __DIR__ . '/../includes/admin_nav.php'; ?>
  </div>
  <div class="col-12 col-lg-9">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-journal-text me-2"></i>稽核日誌</h1>
        <p class="text-muted small mb-0">由資料庫 TRIGGER 自動寫入的異動紀錄；old_data 與 new_data 以格式化 JSON 顯示並經 HTML 跳脫。</p>
      </div>
      <span class="badge port-admin-only-badge">管理員專區</span>
    </div>

    <div class="card port-card port-filter-card mb-4">
      <div class="port-card-header"><i class="bi bi-funnel me-1"></i>複合篩選</div>
      <div class="card-body">
        <form method="get" action="<?= h(BASE_URL . '/admin/audit_logs.php') ?>" class="row g-3 align-items-end">
          <div class="col-12 col-md-6 col-xl-3">
            <label for="table_name" class="form-label">資料表（table_name）</label>
            <select class="form-select form-select-sm" id="table_name" name="table_name">
              <option value="">全部資料表</option>
              <?php foreach ($tableOptions as $tableName): ?>
                <option value="<?= h($tableName) ?>" <?= $filterTable === $tableName ? 'selected' : '' ?>><?= h($tableName) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12 col-md-6 col-xl-2">
            <label for="action" class="form-label">動作（action）</label>
            <select class="form-select form-select-sm" id="action" name="action">
              <option value="">全部動作</option>
              <?php foreach ($actionLabels as $value => $label): ?>
                <option value="<?= h($value) ?>" <?= $filterAction === $value ? 'selected' : '' ?>><?= h($value . '（' . $label . '）') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-6 col-md-3 col-xl-2">
            <label for="date_from" class="form-label">起始日期</label>
            <input type="date" class="form-control form-control-sm" id="date_from" name="date_from" value="<?= h($filterDateFrom) ?>">
          </div>
          <div class="col-6 col-md-3 col-xl-2">
            <label for="date_to" class="form-label">結束日期</label>
            <input type="date" class="form-control form-control-sm" id="date_to" name="date_to" value="<?= h($filterDateTo) ?>">
          </div>
          <div class="col-12 col-md-6 col-xl-3 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-port-primary"><i class="bi bi-search me-1"></i>查詢</button>
            <a href="<?= h(BASE_URL . '/admin/audit_logs.php') ?>" class="btn btn-sm btn-outline-secondary">清除條件</a>
          </div>
        </form>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-list-ul me-1"></i>稽核紀錄列表</span>
        <span class="small fw-normal text-muted">
          共 <?= h((string) $totalRows) ?> 筆，第 <?= h((string) $page) ?>／<?= h((string) $totalPages) ?> 頁（每頁 <?= h((string) $perPage) ?> 筆）
        </span>
      </div>
      <div class="card-body p-0">
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($logs === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-journal-x"></i>查無符合條件的稽核紀錄
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>異動時間</th>
                  <th>資料表／紀錄</th>
                  <th>動作</th>
                  <th>變更前（old_data）</th>
                  <th>變更後（new_data）</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($logs as $log): ?>
                  <tr>
                    <td><code><?= h((string) $log['id']) ?></code></td>
                    <td class="small text-nowrap"><?= h(admin_format_dt_full((string) $log['changed_at'])) ?></td>
                    <td class="small">
                      <span class="fw-semibold"><?= h((string) $log['table_name']) ?></span><br>
                      <span class="text-muted">record_id：<?= h((string) $log['record_id']) ?></span>
                    </td>
                    <td>
                      <span class="<?= h($actionBadgeClasses[(string) $log['action']] ?? 'port-status-badge status-cancelled') ?>">
                        <?= h((string) $log['action']) ?>／<?= h($actionLabels[(string) $log['action']] ?? '') ?>
                      </span>
                    </td>
                    <td>
                      <pre class="port-json-view mb-0"><?= h(audit_format_json($log['old_data'] !== null ? (string) $log['old_data'] : null)) ?></pre>
                    </td>
                    <td>
                      <pre class="port-json-view mb-0"><?= h(audit_format_json($log['new_data'] !== null ? (string) $log['new_data'] : null)) ?></pre>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
      <?php if ($totalPages > 1): ?>
        <div class="card-body border-top">
          <nav aria-label="稽核日誌分頁">
            <ul class="pagination pagination-sm justify-content-center mb-0 flex-wrap">
              <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>">
                <a class="page-link" href="<?= h($page > 1 ? $buildPageUrl($page - 1) : '#') ?>">上一頁</a>
              </li>
              <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                <li class="page-item<?= $p === $page ? ' active' : '' ?>">
                  <a class="page-link" href="<?= h($buildPageUrl($p)) ?>"><?= h((string) $p) ?></a>
                </li>
              <?php endfor; ?>
              <li class="page-item<?= $page >= $totalPages ? ' disabled' : '' ?>">
                <a class="page-link" href="<?= h($page < $totalPages ? $buildPageUrl($page + 1) : '#') ?>">下一頁</a>
              </li>
            </ul>
          </nav>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
