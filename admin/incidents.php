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
$userId = (int) $user['id'];

$pageTitle = '異常通報';
$pdo = db();

$severityLabels = [
    'LOW' => '低',
    'MEDIUM' => '中',
    'HIGH' => '高',
    'CRITICAL' => '嚴重',
];
$severityBadgeClasses = [
    'LOW' => 'port-status-badge status-sev-low',
    'MEDIUM' => 'port-status-badge status-sev-medium',
    'HIGH' => 'port-status-badge status-sev-high',
    'CRITICAL' => 'port-status-badge status-sev-critical',
];
$statusLabels = [
    'OPEN' => '待處理（OPEN）',
    'IN_PROGRESS' => '處理中（IN_PROGRESS）',
    'RESOLVED' => '已結案（RESOLVED）',
];
$statusBadgeClasses = [
    'OPEN' => 'port-status-badge status-open',
    'IN_PROGRESS' => 'port-status-badge status-in-progress',
    'RESOLVED' => 'port-status-badge status-resolved',
];

$formErrors = [];
$formData = [
    'id' => 0,
    'port_id' => '',
    'berth_id' => '',
    'vessel_id' => '',
    'severity' => 'MEDIUM',
    'title' => '',
    'description' => '',
    'status' => 'OPEN',
    'resolution_note' => '',
];
$editId = 0;

$ports = [];
$berths = [];
$vessels = [];
try {
    $stmt = $pdo->prepare('SELECT id, port_code, port_name FROM ports ORDER BY id ASC');
    $stmt->execute();
    $ports = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        'SELECT b.id, b.port_id, b.berth_code, b.berth_name, p.port_name
           FROM berths b
           JOIN ports p ON p.id = b.port_id
          ORDER BY b.port_id ASC, b.berth_code ASC'
    );
    $stmt->execute();
    $berths = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, vessel_name FROM vessels ORDER BY vessel_name ASC, id ASC');
    $stmt->execute();
    $vessels = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '異常通報選項載入');
    set_flash('danger', '無法載入港口、碼頭或船舶選項，請稍後再試。');
}

$validPortIds = [];
foreach ($ports as $p) {
    $validPortIds[] = (int) $p['id'];
}
$validBerthIds = [];
foreach ($berths as $b) {
    $validBerthIds[] = (int) $b['id'];
}
$validVesselIds = [];
foreach ($vessels as $v) {
    $validVesselIds[] = (int) $v['id'];
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'POST') {
    verify_csrf();
    $action = admin_post_string('action');

    if ($action === 'delete') {
        $deleteId = (int) admin_post_string('id');
        if ($deleteId <= 0) {
            set_flash('danger', '刪除失敗：找不到指定的異常通報單。');
            redirect('admin/incidents.php');
        }
        try {
            $stmt = $pdo->prepare('DELETE FROM incidents WHERE id = :id');
            $stmt->bindValue(':id', $deleteId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                set_flash('success', '異常通報單已刪除。');
            } else {
                set_flash('warning', '找不到要刪除的異常通報單，可能已被移除。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '刪除異常通報單 #' . $deleteId);
            set_flash('danger', '刪除異常通報單時發生資料庫錯誤，請稍後再試。');
        }
        redirect('admin/incidents.php');
    }

    if ($action === 'status') {
        $id = (int) admin_post_string('id');
        $newStatus = strtoupper(admin_post_string('new_status'));
        if ($id <= 0 || !array_key_exists($newStatus, $statusLabels)) {
            set_flash('danger', '狀態流轉失敗：參數不正確。');
            redirect('admin/incidents.php');
        }
        try {
            $stmt = $pdo->prepare('SELECT id FROM incidents WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->fetchColumn() === false) {
                set_flash('danger', '狀態流轉失敗：找不到指定的異常通報單。');
                redirect('admin/incidents.php');
            }

            $stmt = $pdo->prepare(
                "UPDATE incidents
                    SET status = :status,
                        resolved_at = CASE WHEN :status_cmp = 'RESOLVED' THEN COALESCE(resolved_at, NOW()) ELSE NULL END
                  WHERE id = :id"
            );
            $stmt->bindValue(':status', $newStatus, PDO::PARAM_STR);
            $stmt->bindValue(':status_cmp', $newStatus, PDO::PARAM_STR);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            set_flash('success', '異常通報狀態已流轉為「' . $statusLabels[$newStatus] . '」。');
        } catch (Throwable $e) {
            admin_log_db_error($e, '切換異常通報狀態 #' . $id);
            set_flash('danger', '切換異常通報狀態時發生資料庫錯誤，請稍後再試。');
        }
        redirect('admin/incidents.php');
    }

    if ($action === 'save') {
        $formData['id'] = (int) admin_post_string('id');
        $formData['port_id'] = admin_post_string('port_id');
        $formData['berth_id'] = admin_post_string('berth_id');
        $formData['vessel_id'] = admin_post_string('vessel_id');
        $formData['severity'] = strtoupper(admin_post_string('severity'));
        $formData['title'] = admin_post_string('title');
        $formData['description'] = admin_post_string('description');
        $formData['status'] = strtoupper(admin_post_string('status'));
        $formData['resolution_note'] = admin_post_string('resolution_note');
        $editId = (int) $formData['id'];

        try {
            if ($formData['port_id'] === '' || !ctype_digit($formData['port_id']) || !in_array((int) $formData['port_id'], $validPortIds, true)) {
                throw new InvalidArgumentException('請選擇有效的港口。');
            }
            $portId = (int) $formData['port_id'];

            $berthId = null;
            if ($formData['berth_id'] !== '') {
                if (!ctype_digit($formData['berth_id']) || !in_array((int) $formData['berth_id'], $validBerthIds, true)) {
                    throw new InvalidArgumentException('碼頭參數不正確。');
                }
                $berthId = (int) $formData['berth_id'];
            }
            $vesselId = null;
            if ($formData['vessel_id'] !== '') {
                if (!ctype_digit($formData['vessel_id']) || !in_array((int) $formData['vessel_id'], $validVesselIds, true)) {
                    throw new InvalidArgumentException('船舶參數不正確。');
                }
                $vesselId = (int) $formData['vessel_id'];
            }
            if (!array_key_exists($formData['severity'], $severityLabels)) {
                throw new InvalidArgumentException('嚴重度不正確。');
            }
            if (!array_key_exists($formData['status'], $statusLabels)) {
                throw new InvalidArgumentException('狀態不正確。');
            }
            if ($formData['title'] === '') {
                throw new InvalidArgumentException('通報標題為必填欄位。');
            }
            if (mb_strlen($formData['title'], 'UTF-8') > 160) {
                throw new InvalidArgumentException('通報標題最多 160 個字元。');
            }
            if ($formData['description'] === '') {
                throw new InvalidArgumentException('異常描述為必填欄位。');
            }
            if (mb_strlen($formData['description'], 'UTF-8') > 5000) {
                throw new InvalidArgumentException('異常描述最多 5000 個字元。');
            }
            if (mb_strlen($formData['resolution_note'], 'UTF-8') > 5000) {
                throw new InvalidArgumentException('處理說明最多 5000 個字元。');
            }
            $resolutionNote = $formData['resolution_note'] !== '' ? $formData['resolution_note'] : null;

            $params = [
                ':port_id' => $portId,
                ':berth_id' => $berthId,
                ':vessel_id' => $vesselId,
                ':severity' => $formData['severity'],
                ':title' => $formData['title'],
                ':description' => $formData['description'],
                ':status' => $formData['status'],
                ':resolution_note' => $resolutionNote,
            ];

            if ($editId > 0) {
                $params[':id'] = $editId;
                $stmt = $pdo->prepare(
                    "UPDATE incidents
                        SET port_id = :port_id,
                            berth_id = :berth_id,
                            vessel_id = :vessel_id,
                            severity = :severity,
                            title = :title,
                            description = :description,
                            status = :status,
                            resolution_note = :resolution_note,
                            resolved_at = CASE WHEN :status_cmp = 'RESOLVED' THEN COALESCE(resolved_at, NOW()) ELSE NULL END
                      WHERE id = :id"
                );
                $stmt->bindValue(':status_cmp', $formData['status'], PDO::PARAM_STR);
                // 先綁定一般欄位，再覆寫帶有相同命名的 :status（避免 conflict）
                $stmt->bindValue(':port_id', $portId, PDO::PARAM_INT);
                if ($berthId === null) {
                    $stmt->bindValue(':berth_id', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':berth_id', $berthId, PDO::PARAM_INT);
                }
                if ($vesselId === null) {
                    $stmt->bindValue(':vessel_id', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':vessel_id', $vesselId, PDO::PARAM_INT);
                }
                $stmt->bindValue(':severity', $formData['severity'], PDO::PARAM_STR);
                $stmt->bindValue(':title', $formData['title'], PDO::PARAM_STR);
                $stmt->bindValue(':description', $formData['description'], PDO::PARAM_STR);
                $stmt->bindValue(':status', $formData['status'], PDO::PARAM_STR);
                if ($resolutionNote === null) {
                    $stmt->bindValue(':resolution_note', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':resolution_note', $resolutionNote, PDO::PARAM_STR);
                }
                $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
                $stmt->execute();
                set_flash('success', '異常通報單已更新。');
            } else {
                $params[':reported_by'] = $userId;
                $params[':status_cmp'] = $formData['status'];
                $stmt = $pdo->prepare(
                    "INSERT INTO incidents
                        (port_id, berth_id, vessel_id, severity, title, description, status, reported_by, resolution_note, resolved_at)
                     VALUES
                        (:port_id, :berth_id, :vessel_id, :severity, :title, :description, :status, :reported_by, :resolution_note,
                         CASE WHEN :status_cmp = 'RESOLVED' THEN NOW() ELSE NULL END)"
                );
                admin_bind_params($stmt, $params);
                $stmt->execute();
                set_flash('success', '異常通報單已新增。');
            }
            redirect('admin/incidents.php');
        } catch (InvalidArgumentException $e) {
            $formErrors[] = $e->getMessage();
        } catch (PDOException $e) {
            admin_log_db_error($e, '儲存異常通報單');
            $formErrors[] = '儲存異常通報單時發生資料庫錯誤，請確認輸入內容後再試；若持續發生請聯絡系統管理員。';
        } catch (Throwable $e) {
            admin_log_db_error($e, '儲存異常通報單');
            $formErrors[] = '儲存異常通報單時發生未預期的錯誤，請稍後再試。';
        }
    }
} else {
    $editIdRaw = admin_get_string('edit');
    if ($editIdRaw !== '' && ctype_digit($editIdRaw)) {
        $editId = (int) $editIdRaw;
        try {
            $stmt = $pdo->prepare('SELECT * FROM incidents WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();
            $editRow = $stmt->fetch();
            if ($editRow === false) {
                set_flash('warning', '找不到要編輯的異常通報單。');
                redirect('admin/incidents.php');
            }
            $formData = [
                'id' => (int) $editRow['id'],
                'port_id' => (string) $editRow['port_id'],
                'berth_id' => $editRow['berth_id'] !== null ? (string) $editRow['berth_id'] : '',
                'vessel_id' => $editRow['vessel_id'] !== null ? (string) $editRow['vessel_id'] : '',
                'severity' => (string) $editRow['severity'],
                'title' => (string) $editRow['title'],
                'description' => (string) $editRow['description'],
                'status' => (string) $editRow['status'],
                'resolution_note' => $editRow['resolution_note'] !== null ? (string) $editRow['resolution_note'] : '',
            ];
        } catch (Throwable $e) {
            admin_log_db_error($e, '載入異常通報編輯資料');
            set_flash('danger', '無法載入異常通報單，請稍後再試。');
            redirect('admin/incidents.php');
        }
    }
}

$isEditMode = $editId > 0;

$filterStatusRaw = strtoupper(admin_get_string('status'));
$filterStatus = array_key_exists($filterStatusRaw, $statusLabels) ? $filterStatusRaw : '';
$filterSeverityRaw = strtoupper(admin_get_string('severity'));
$filterSeverity = array_key_exists($filterSeverityRaw, $severityLabels) ? $filterSeverityRaw : '';

$whereClauses = [];
$whereParams = [];
if ($filterStatus !== '') {
    $whereClauses[] = 'i.status = :status';
    $whereParams[':status'] = $filterStatus;
}
if ($filterSeverity !== '') {
    $whereClauses[] = 'i.severity = :severity';
    $whereParams[':severity'] = $filterSeverity;
}
$whereSql = $whereClauses !== [] ? ' WHERE ' . implode(' AND ', $whereClauses) : '';

$incidents = [];
$listError = null;
try {
    $stmt = $pdo->prepare(
        'SELECT i.id, i.port_id, i.berth_id, i.vessel_id, i.severity, i.title, i.description,
                i.status, i.reported_by, i.resolution_note, i.created_at, i.resolved_at,
                p.port_name, b.berth_code, v.vessel_name, u.display_name AS reporter_name
           FROM incidents i
           JOIN ports p ON p.id = i.port_id
           LEFT JOIN berths b ON b.id = i.berth_id
           LEFT JOIN vessels v ON v.id = i.vessel_id
           LEFT JOIN users u ON u.id = i.reported_by' . $whereSql . '
          ORDER BY i.created_at DESC, i.id DESC'
    );
    admin_bind_params($stmt, $whereParams);
    $stmt->execute();
    $incidents = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '異常通報列表查詢');
    $listError = '無法載入異常通報列表，請稍後再試。';
}

require __DIR__ . '/../includes/header.php';
?>
<div class="row g-4">
  <div class="col-12 col-lg-3">
    <?php require __DIR__ . '/../includes/admin_nav.php'; ?>
  </div>
  <div class="col-12 col-lg-9">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-exclamation-diamond me-2"></i>異常通報</h1>
        <p class="text-muted small mb-0">狀態流轉：OPEN → IN_PROGRESS → RESOLVED，結案自動填 resolved_at；重新開啟自動清空。</p>
      </div>
      <?php if ($isEditMode): ?>
        <a href="<?= h(BASE_URL . '/admin/incidents.php') ?>" class="btn btn-sm btn-outline-secondary">
          <i class="bi bi-plus-lg me-1"></i>切換為新增通報
        </a>
      <?php endif; ?>
    </div>

    <?php if ($formErrors !== []): ?>
      <div class="alert alert-danger" role="alert">
        <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>資料儲存失敗</div>
        <ul class="mb-0 ps-3">
          <?php foreach ($formErrors as $msg): ?>
            <li><?= h($msg) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="card port-card mb-4">
      <div class="port-card-header">
        <i class="bi <?= $isEditMode ? 'bi-pencil-square' : 'bi-plus-circle' ?> me-1"></i>
        <?= $isEditMode ? '編輯異常通報單（#' . h((string) $editId) . '）' : '新增異常通報單' ?>
      </div>
      <div class="card-body">
        <form method="post" action="<?= h(BASE_URL . '/admin/incidents.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= h((string) $formData['id']) ?>">
          <div class="row g-3">
            <div class="col-md-4">
              <label for="port_id" class="form-label">港口 <span class="text-danger">*</span></label>
              <select class="form-select" id="port_id" name="port_id" required>
                <option value="">請選擇港口</option>
                <?php foreach ($ports as $p): ?>
                  <option value="<?= h((string) $p['id']) ?>" <?= (string) $p['id'] === (string) $formData['port_id'] ? 'selected' : '' ?>>
                    <?= h((string) $p['port_code'] . ' ' . (string) $p['port_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="berth_id" class="form-label">碼頭（選填）</label>
              <select class="form-select" id="berth_id" name="berth_id">
                <option value="">（無特定碼頭）</option>
                <?php foreach ($berths as $b): ?>
                  <option value="<?= h((string) $b['id']) ?>" <?= (string) $b['id'] === (string) $formData['berth_id'] ? 'selected' : '' ?>>
                    <?= h((string) $b['port_name'] . '／' . (string) $b['berth_code'] . ' ' . (string) $b['berth_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="vessel_id" class="form-label">船舶（選填）</label>
              <select class="form-select" id="vessel_id" name="vessel_id">
                <option value="">（無特定船舶）</option>
                <?php foreach ($vessels as $v): ?>
                  <option value="<?= h((string) $v['id']) ?>" <?= (string) $v['id'] === (string) $formData['vessel_id'] ? 'selected' : '' ?>>
                    <?= h((string) $v['vessel_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label for="severity" class="form-label">嚴重度 <span class="text-danger">*</span></label>
              <select class="form-select" id="severity" name="severity" required>
                <?php foreach ($severityLabels as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $formData['severity'] === $value ? 'selected' : '' ?>><?= h($value . '（' . $label . '）') ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label for="status" class="form-label">狀態 <span class="text-danger">*</span></label>
              <select class="form-select" id="status" name="status" required>
                <?php foreach ($statusLabels as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $formData['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label for="title" class="form-label">通報標題 <span class="text-danger">*</span></label>
              <input type="text" class="form-control" id="title" name="title" maxlength="160"
                     value="<?= h($formData['title']) ?>" required>
            </div>
            <div class="col-12">
              <label for="description" class="form-label">異常描述 <span class="text-danger">*</span></label>
              <textarea class="form-control" id="description" name="description" rows="3" required><?= h($formData['description']) ?></textarea>
            </div>
            <div class="col-12">
              <label for="resolution_note" class="form-label">處理／結案說明（選填）</label>
              <textarea class="form-control" id="resolution_note" name="resolution_note" rows="2"><?= h($formData['resolution_note']) ?></textarea>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <button type="submit" class="btn btn-port-primary">
              <i class="bi bi-save me-1"></i><?= $isEditMode ? '更新通報單' : '新增通報單' ?>
            </button>
            <?php if ($isEditMode): ?>
              <a href="<?= h(BASE_URL . '/admin/incidents.php') ?>" class="btn btn-outline-secondary">取消編輯</a>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-list-ul me-1"></i>異常通報單列表</span>
        <span class="small fw-normal text-muted">符合條件 <?= h((string) count($incidents)) ?> 筆</span>
      </div>
      <div class="card-body border-bottom">
        <form method="get" action="<?= h(BASE_URL . '/admin/incidents.php') ?>" class="row g-2 align-items-end port-filter-card">
          <div class="col-12 col-md-4">
            <label for="filter_status" class="form-label">狀態篩選</label>
            <select class="form-select form-select-sm" id="filter_status" name="status">
              <option value="">全部狀態</option>
              <?php foreach ($statusLabels as $value => $label): ?>
                <option value="<?= h($value) ?>" <?= $filterStatus === $value ? 'selected' : '' ?>><?= h($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12 col-md-4">
            <label for="filter_severity" class="form-label">嚴重度篩選</label>
            <select class="form-select form-select-sm" id="filter_severity" name="severity">
              <option value="">全部嚴重度</option>
              <?php foreach ($severityLabels as $value => $label): ?>
                <option value="<?= h($value) ?>" <?= $filterSeverity === $value ? 'selected' : '' ?>><?= h($value . '（' . $label . '）') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12 col-md-4 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-port-primary"><i class="bi bi-funnel me-1"></i>篩選</button>
            <a href="<?= h(BASE_URL . '/admin/incidents.php') ?>" class="btn btn-sm btn-outline-secondary">清除</a>
          </div>
        </form>
      </div>
      <div class="card-body p-0">
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($incidents === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-inbox"></i>查無符合條件的異常通報單
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>港口／碼頭／船舶</th>
                  <th>嚴重度</th>
                  <th>標題與描述</th>
                  <th>狀態／時間</th>
                  <th>通報人</th>
                  <th class="text-end">操作</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($incidents as $inc): ?>
                  <tr>
                    <td><code><?= h((string) $inc['id']) ?></code></td>
                    <td class="small">
                      <?= h((string) $inc['port_name']) ?>
                      <?php if ($inc['berth_code'] !== null): ?><br><span class="text-muted">碼頭 <?= h((string) $inc['berth_code']) ?></span><?php endif; ?>
                      <?php if ($inc['vessel_name'] !== null): ?><br><span class="text-muted">船舶 <?= h((string) $inc['vessel_name']) ?></span><?php endif; ?>
                    </td>
                    <td>
                      <span class="<?= h($severityBadgeClasses[(string) $inc['severity']] ?? 'port-status-badge status-sev-low') ?>">
                        <?= h((string) $inc['severity'] . '／' . ($severityLabels[(string) $inc['severity']] ?? '')) ?>
                      </span>
                    </td>
                    <td class="small" style="min-width: 240px;">
                      <div class="fw-semibold"><?= h((string) $inc['title']) ?></div>
                      <div class="text-muted"><?= nl2br(h((string) $inc['description'])) ?></div>
                      <?php if ($inc['resolution_note'] !== null && $inc['resolution_note'] !== ''): ?>
                        <div class="mt-1"><span class="fw-semibold text-success-emphasis">處理說明：</span><?= nl2br(h((string) $inc['resolution_note'])) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="small text-nowrap">
                      <span class="<?= h($statusBadgeClasses[(string) $inc['status']] ?? 'port-status-badge status-open') ?>">
                        <?= h($statusLabels[(string) $inc['status']] ?? (string) $inc['status']) ?>
                      </span><br>
                      <span class="text-muted">建立：<?= h(admin_format_dt((string) $inc['created_at'])) ?></span>
                      <?php if ($inc['resolved_at'] !== null): ?>
                        <br><span class="text-success-emphasis">結案：<?= h(admin_format_dt((string) $inc['resolved_at'])) ?></span>
                      <?php endif; ?>
                    </td>
                    <td class="small"><?= $inc['reporter_name'] !== null ? h((string) $inc['reporter_name']) : '—' ?></td>
                    <td class="text-end" style="min-width: 230px;">
                      <a href="<?= h(BASE_URL . '/admin/incidents.php?edit=' . (string) $inc['id']) ?>" class="btn btn-sm btn-outline-primary mb-1" title="編輯">
                        <i class="bi bi-pencil"></i>
                      </a>
                      <form method="post" action="<?= h(BASE_URL . '/admin/incidents.php') ?>" class="d-inline"
                            data-confirm="確定要刪除異常通報單 #<?= h((string) $inc['id']) ?> 嗎？">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= h((string) $inc['id']) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger mb-1" title="刪除">
                          <i class="bi bi-trash"></i>
                        </button>
                      </form>
                      <form method="post" action="<?= h(BASE_URL . '/admin/incidents.php') ?>" class="mt-1 d-flex flex-wrap gap-1 justify-content-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="status">
                        <input type="hidden" name="id" value="<?= h((string) $inc['id']) ?>">
                        <select name="new_status" class="form-select form-select-sm" style="width: auto;" aria-label="狀態流轉">
                          <?php foreach ($statusLabels as $value => $label): ?>
                            <option value="<?= h($value) ?>" <?= (string) $inc['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                          <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-sm btn-outline-secondary">流轉</button>
                      </form>
                    </td>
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
