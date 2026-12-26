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
$user = require_role(['ADMIN', 'OPERATOR']);
$role = strtoupper((string) $user['role']);
$isAdmin = $role === 'ADMIN';

$pageTitle = '管理總覽';
$dbError = null;
$pendingAllocations = 0;
$openIncidents = 0;
$activeRules = 0;
$latestSync = null;
$portWeatherSummary = [];
$pendingList = [];

try {
    $pdo = db();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM berth_allocations WHERE status = :status");
    $stmt->execute([':status' => 'PENDING']);
    $pendingAllocations = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE status IN ('OPEN', 'IN_PROGRESS')");
    $stmt->execute();
    $openIncidents = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM alert_rules WHERE is_active = 1');
    $stmt->execute();
    $activeRules = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT id, source_name, status, records_processed, encoding_detected, error_message,
                started_at, finished_at
           FROM sync_logs
          ORDER BY id DESC
          LIMIT 1'
    );
    $stmt->execute();
    $latestSyncRow = $stmt->fetch();
    $latestSync = $latestSyncRow !== false ? $latestSyncRow : null;

    $stmt = $pdo->prepare(
        'SELECT a.id, a.start_time, a.end_time, a.purpose, b.berth_code, b.berth_name,
                p.port_name, v.vessel_name
           FROM berth_allocations a
           JOIN berths b ON b.id = a.berth_id
           JOIN ports p ON p.id = b.port_id
           LEFT JOIN vessels v ON v.id = a.vessel_id
          WHERE a.status = :status
          ORDER BY a.start_time ASC, a.id ASC
          LIMIT 5'
    );
    $stmt->execute([':status' => 'PENDING']);
    $pendingList = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT p.port_name, p.port_code,
                (SELECT w.wave_height_m
                   FROM weather_forecasts w
                  WHERE w.port_id = p.id
                  ORDER BY ABS(TIMESTAMPDIFF(SECOND, w.forecast_time, NOW())) ASC, w.forecast_time ASC
                  LIMIT 1) AS nearest_wave,
                (SELECT MAX(w.wave_height_m)
                   FROM weather_forecasts w
                  WHERE w.port_id = p.id
                    AND w.forecast_time BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 48 HOUR)) AS max_wave_48h
           FROM ports p
          ORDER BY p.sort_order ASC, p.id ASC"
    );
    $stmt->execute();
    $portWeatherSummary = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '管理總覽查詢');
    $dbError = '資料庫查詢暫時無法完成，請稍後重新整理頁面。';
}

$syncBadgeMap = [
    'SUCCESS' => 'text-bg-success',
    'PARTIAL' => 'text-bg-warning',
    'FAILED' => 'text-bg-danger',
];
$syncStatusLabels = [
    'SUCCESS' => '成功',
    'PARTIAL' => '部分成功',
    'FAILED' => '失敗',
];

$moduleCards = [
    [
        'title' => '碼頭管理',
        'desc' => '維護港埠碼頭資料、尺寸與開放狀態。',
        'href' => 'admin/berths.php',
        'icon' => 'bi-bounding-box',
        'accent' => 'accent-teal',
        'admin_only' => false,
    ],
    [
        'title' => '船舶管理',
        'desc' => '維護船舶 IMO、規格與代理資料，支援規格完整度篩選。',
        'href' => 'admin/vessels.php',
        'icon' => 'bi-ship',
        'accent' => 'accent-gold',
        'admin_only' => false,
    ],
    [
        'title' => '船席指泊排程',
        'desc' => '指泊與維修排程，核准前自動執行衝突鎖定與規格、海象檢核。',
        'href' => 'admin/allocations.php',
        'icon' => 'bi-calendar2-check',
        'accent' => 'accent-danger',
        'admin_only' => false,
    ],
    [
        'title' => '異常通報',
        'desc' => '管理 OPEN／IN_PROGRESS／RESOLVED 事件通報與處理歷程。',
        'href' => 'admin/incidents.php',
        'icon' => 'bi-exclamation-diamond',
        'accent' => 'accent-danger',
        'admin_only' => false,
    ],
    [
        'title' => '匯入與同步',
        'desc' => '9 港 Open-Meteo 海氣象、中央氣象署、GIS（179037／49099）、月報與 TWPORT 同步，以及 UTF-8／BIG5 CSV 匯入。',
        'href' => 'admin/import_sync.php',
        'icon' => 'bi-cloud-arrow-down',
        'accent' => 'accent-teal',
        'admin_only' => false,
    ],
    [
        'title' => '預警規則設定',
        'desc' => '調整 WMO Sea State Code 浪高分級門檻、吃水餘裕與船長比例；僅管理員可操作。',
        'href' => 'admin/rules.php',
        'icon' => 'bi-sliders',
        'accent' => 'accent-gold',
        'admin_only' => true,
    ],
    [
        'title' => '稽核日誌',
        'desc' => '檢視資料庫 TRIGGER 自動記錄的 INSERT／UPDATE／DELETE 紀錄。',
        'href' => 'admin/audit_logs.php',
        'icon' => 'bi-journal-text',
        'accent' => 'accent-gold',
        'admin_only' => true,
    ],
];

require __DIR__ . '/../includes/header.php';
?>
<div class="row g-4">
  <div class="col-12 col-lg-3">
    <?php require __DIR__ . '/../includes/admin_nav.php'; ?>
  </div>
  <div class="col-12 col-lg-9">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
      <div>
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-speedometer2 me-2"></i>管理總覽</h1>
        <p class="text-muted small mb-0">歡迎，<?= h($user['display_name']) ?>。以下為後台即時待辦與系統狀態。</p>
      </div>
      <span class="badge rounded-pill text-bg-light border"><?= h(admin_role_label($role)) ?></span>
    </div>

    <?php if ($dbError !== null): ?>
      <div class="alert alert-danger" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-1"></i><?= h($dbError) ?>
      </div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
      <div class="col-12 col-sm-6 col-xl-3">
        <div class="port-stat-card port-kpi-card h-100">
          <div class="d-flex align-items-start gap-3">
            <span class="kpi-icon"><i class="bi bi-hourglass-split"></i></span>
            <div class="flex-grow-1">
              <div class="port-kpi-label">待審核排程</div>
              <div class="port-kpi-value"><?= h((string) $pendingAllocations) ?></div>
              <div class="stat-sub">PENDING 指泊／維修申請</div>
            </div>
          </div>
        </div>
      </div>
      <div class="col-12 col-sm-6 col-xl-3">
        <div class="port-stat-card port-kpi-card accent-danger h-100">
          <div class="d-flex align-items-start gap-3">
            <span class="kpi-icon"><i class="bi bi-exclamation-triangle"></i></span>
            <div class="flex-grow-1">
              <div class="port-kpi-label">進行中異常</div>
              <div class="port-kpi-value"><?= h((string) $openIncidents) ?></div>
              <div class="stat-sub">OPEN＋IN_PROGRESS 通報</div>
            </div>
          </div>
        </div>
      </div>
      <div class="col-12 col-sm-6 col-xl-3">
        <div class="port-stat-card port-kpi-card accent-teal h-100">
          <div class="d-flex align-items-start gap-3">
            <span class="kpi-icon"><i class="bi bi-sliders"></i></span>
            <div class="flex-grow-1">
              <div class="port-kpi-label">啟用中預警規則</div>
              <div class="port-kpi-value"><?= h((string) $activeRules) ?></div>
              <div class="stat-sub">alert_rules 啟用筆數</div>
            </div>
          </div>
        </div>
      </div>
      <div class="col-12 col-sm-6 col-xl-3">
        <div class="port-stat-card port-kpi-card accent-gold h-100">
          <div class="d-flex align-items-start gap-3">
            <span class="kpi-icon"><i class="bi bi-cloud-arrow-down"></i></span>
            <div class="flex-grow-1">
              <div class="port-kpi-label">最新同步狀態</div>
              <?php if ($latestSync === null): ?>
                <div class="port-kpi-value fs-5">尚無紀錄</div>
                <div class="stat-sub">尚未執行同步或匯入</div>
              <?php else: ?>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                  <span class="badge <?= h($syncBadgeMap[(string) $latestSync['status']] ?? 'text-bg-secondary') ?>">
                    <?= h($syncStatusLabels[(string) $latestSync['status']] ?? (string) $latestSync['status']) ?>
                  </span>
                  <span class="small fw-semibold text-dark"><?= h((string) $latestSync['source_name']) ?></span>
                </div>
                <div class="stat-sub">
                  <?= h(admin_format_dt((string) $latestSync['finished_at'])) ?>
                  ／<?= h((string) ($latestSync['records_processed'] ?? '0')) ?> 筆
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="row g-3 mb-4">
      <div class="col-12 col-xl-7">
        <div class="card port-card h-100">
          <div class="port-card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-grid me-1"></i>後台功能模組</span>
            <span class="small fw-normal text-muted">依角色顯示可用模組</span>
          </div>
          <div class="card-body">
            <div class="row g-3">
              <?php foreach ($moduleCards as $card): ?>
                <?php $lockedForRole = $card['admin_only'] && !$isAdmin; ?>
                <div class="col-12 col-sm-6">
                  <?php if ($lockedForRole): ?>
                    <div class="port-module-card locked h-100" aria-disabled="true">
                      <div class="d-flex align-items-start gap-3">
                        <span class="port-module-icon"><i class="bi bi-lock"></i></span>
                        <div>
                          <div class="fw-bold d-flex align-items-center gap-2">
                            <?= h($card['title']) ?>
                            <span class="badge port-admin-only-badge">僅管理員</span>
                          </div>
                          <p class="small text-muted mb-0 mt-1"><?= h($card['desc']) ?></p>
                        </div>
                      </div>
                    </div>
                  <?php else: ?>
                    <a href="<?= h(BASE_URL . '/' . $card['href']) ?>" class="port-module-card h-100 d-block text-decoration-none">
                      <div class="d-flex align-items-start gap-3">
                        <span class="port-module-icon"><i class="bi <?= h($card['icon']) ?>"></i></span>
                        <div>
                          <div class="fw-bold d-flex align-items-center gap-2">
                            <?= h($card['title']) ?>
                            <?php if ($card['admin_only']): ?>
                              <span class="badge port-admin-only-badge">管理員</span>
                            <?php endif; ?>
                          </div>
                          <p class="small text-muted mb-0 mt-1"><?= h($card['desc']) ?></p>
                        </div>
                      </div>
                    </a>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>

      <div class="col-12 col-xl-5">
        <div class="card port-card h-100">
          <div class="port-card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-broadcast-pin me-1"></i>各港海象摘要（動態 9 港）</span>
            <a href="<?= h(BASE_URL . '/admin/import_sync.php') ?>" class="small text-decoration-none">前往同步</a>
          </div>
          <div class="card-body">
            <?php if ($portWeatherSummary === []): ?>
              <div class="port-empty-state py-4">
                <i class="bi bi-cloud-slash"></i>目前無港口海象資料
              </div>
            <?php else: ?>
              <div style="max-height: 420px; overflow-y: auto;">
              <?php foreach ($portWeatherSummary as $pw): ?>
                <div class="d-flex justify-content-between align-items-center border rounded-3 px-3 py-2 mb-2">
                  <div>
                    <div class="fw-semibold"><?= h($pw['port_name']) ?></div>
                    <div class="small text-muted"><?= h($pw['port_code']) ?></div>
                  </div>
                  <div class="text-end small">
                    <div>最近浪高：<strong><?= h(admin_format_number($pw['nearest_wave'], 2, '—')) ?></strong> m</div>
                    <div class="text-muted">48 小時最高：<?= h(admin_format_number($pw['max_wave_48h'], 2, '—')) ?> m</div>
                  </div>
                </div>
              <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-hourglass-split me-1"></i>待審核排程（最近 5 筆）</span>
        <a href="<?= h(BASE_URL . '/admin/allocations.php') ?>" class="small text-decoration-none">管理排程</a>
      </div>
      <div class="card-body p-0">
        <?php if ($pendingList === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-check2-circle"></i>目前尚無正式靠泊排程紀錄
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>港口／碼頭</th>
                  <th>船舶</th>
                  <th>起迄時間</th>
                  <th>用途</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pendingList as $row): ?>
                  <tr>
                    <td><code><?= h((string) $row['id']) ?></code></td>
                    <td><?= h((string) $row['port_name']) ?>／<?= h((string) $row['berth_code']) ?></td>
                    <td><?= h($row['vessel_name'] !== null ? (string) $row['vessel_name'] : '（維修／無船舶）') ?></td>
                    <td class="text-nowrap small">
                      <?= h(admin_format_dt((string) $row['start_time'])) ?><br>
                      <span class="text-muted">至 <?= h(admin_format_dt((string) $row['end_time'])) ?></span>
                    </td>
                    <td><?= h((string) $row['purpose']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
