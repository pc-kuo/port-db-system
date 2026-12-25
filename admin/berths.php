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

$pageTitle = '碼頭管理';
$pdo = db();

$categoryLabels = [
    'OPERATIONAL' => '作業碼頭',
    'NON_OPERATIONAL' => '非作業碼頭',
];
$statusLabels = [
    'ACTIVE' => '營運中',
    'MAINTENANCE' => '維護中',
    'CLOSED' => '封閉中',
];
$statusBadgeClasses = [
    'ACTIVE' => 'port-status-badge status-active',
    'MAINTENANCE' => 'port-status-badge status-maintenance',
    'CLOSED' => 'port-status-badge status-closed',
];

$formErrors = [];
$formData = [
    'id' => 0,
    'port_id' => '',
    'berth_code' => '',
    'berth_name' => '',
    'category' => 'OPERATIONAL',
    'length_m' => '',
    'width_m' => '',
    'depth_m' => '',
    'operator_unit' => '',
    'status' => 'ACTIVE',
];
$editId = 0;

try {
    $stmt = $pdo->prepare('SELECT id, port_code, port_name FROM ports ORDER BY id ASC');
    $stmt->execute();
    $ports = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '碼頭管理載入港口');
    $ports = [];
    set_flash('danger', '無法載入港口清單，請稍後再試。');
}

$validPortIds = [];
foreach ($ports as $port) {
    $validPortIds[] = (int) $port['id'];
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'POST') {
    verify_csrf();
    $action = admin_post_string('action');

    if ($action === 'delete') {
        $deleteId = (int) admin_post_string('id');
        if ($deleteId <= 0) {
            set_flash('danger', '刪除失敗：找不到指定的碼頭資料。');
            redirect('admin/berths.php');
        }
        try {
            $stmt = $pdo->prepare('DELETE FROM berths WHERE id = :id');
            $stmt->bindValue(':id', $deleteId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                set_flash('success', '碼頭資料已刪除。');
            } else {
                set_flash('warning', '找不到要刪除的碼頭資料，可能已被移除。');
            }
        } catch (PDOException $e) {
            admin_log_db_error($e, '刪除碼頭 #' . $deleteId);
            if (admin_is_fk_restrict($e)) {
                set_flash('danger', '此碼頭尚有關聯資料（船舶動態、指泊排程或異常通報），為維持資料完整性不可刪除；建議改將狀態設為「封閉中」或「維護中」。');
            } else {
                set_flash('danger', '刪除碼頭時發生資料庫錯誤，請稍後再試；若持續發生請聯絡系統管理員。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '刪除碼頭 #' . $deleteId);
            set_flash('danger', '刪除碼頭時發生未預期的錯誤，請稍後再試。');
        }
        redirect('admin/berths.php');
    }

    if ($action === 'save') {
        $formData['id'] = (int) admin_post_string('id');
        $formData['port_id'] = admin_post_string('port_id');
        $formData['berth_code'] = admin_post_string('berth_code');
        $formData['berth_name'] = admin_post_string('berth_name');
        $formData['category'] = strtoupper(admin_post_string('category'));
        $formData['length_m'] = admin_post_string('length_m');
        $formData['width_m'] = admin_post_string('width_m');
        $formData['depth_m'] = admin_post_string('depth_m');
        $formData['operator_unit'] = admin_post_string('operator_unit');
        $formData['status'] = strtoupper(admin_post_string('status'));
        $editId = (int) $formData['id'];

        try {
            if ($formData['port_id'] === '' || !ctype_digit($formData['port_id']) || !in_array((int) $formData['port_id'], $validPortIds, true)) {
                throw new InvalidArgumentException('請選擇有效的港口。');
            }
            if ($formData['berth_code'] === '') {
                throw new InvalidArgumentException('碼頭代碼為必填欄位。');
            }
            if (mb_strlen($formData['berth_code'], 'UTF-8') > 32) {
                throw new InvalidArgumentException('碼頭代碼最多 32 個字元。');
            }
            if ($formData['berth_name'] === '') {
                throw new InvalidArgumentException('碼頭名稱為必填欄位。');
            }
            if (mb_strlen($formData['berth_name'], 'UTF-8') > 64) {
                throw new InvalidArgumentException('碼頭名稱最多 64 個字元。');
            }
            if (!array_key_exists($formData['category'], $categoryLabels)) {
                throw new InvalidArgumentException('碼頭類別不正確。');
            }
            if (!array_key_exists($formData['status'], $statusLabels)) {
                throw new InvalidArgumentException('碼頭狀態不正確。');
            }

            $lengthM = admin_nullable_decimal($formData['length_m'], '碼頭長度', 0.01, 99999.99);
            $widthM = admin_nullable_decimal($formData['width_m'], '碼頭寬度', 0.01, 99999.99);
            $depthM = admin_nullable_decimal($formData['depth_m'], '碼頭水深', 0.01, 999.99);
            $operatorUnit = admin_nullable_text('operator_unit', 128);

            $params = [
                ':port_id' => (int) $formData['port_id'],
                ':berth_code' => $formData['berth_code'],
                ':berth_name' => $formData['berth_name'],
                ':category' => $formData['category'],
                ':length_m' => $lengthM,
                ':width_m' => $widthM,
                ':depth_m' => $depthM,
                ':operator_unit' => $operatorUnit,
                ':status' => $formData['status'],
            ];

            if ($editId > 0) {
                $params[':id'] = $editId;
                $stmt = $pdo->prepare(
                    'UPDATE berths
                        SET port_id = :port_id,
                            berth_code = :berth_code,
                            berth_name = :berth_name,
                            category = :category,
                            length_m = :length_m,
                            width_m = :width_m,
                            depth_m = :depth_m,
                            operator_unit = :operator_unit,
                            status = :status
                      WHERE id = :id'
                );
                admin_bind_params($stmt, $params);
                $stmt->execute();
                set_flash('success', '碼頭資料已更新。');
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO berths
                        (port_id, berth_code, berth_name, category, length_m, width_m, depth_m, operator_unit, status)
                     VALUES
                        (:port_id, :berth_code, :berth_name, :category, :length_m, :width_m, :depth_m, :operator_unit, :status)'
                );
                admin_bind_params($stmt, $params);
                $stmt->execute();
                set_flash('success', '碼頭資料已新增。');
            }
            redirect('admin/berths.php');
        } catch (InvalidArgumentException $e) {
            $formErrors[] = $e->getMessage();
        } catch (PDOException $e) {
            admin_log_db_error($e, '儲存碼頭資料');
            if (admin_is_duplicate_key($e)) {
                $formErrors[] = '同一港口內已有相同的碼頭代碼，請改用其他代碼。';
            } else {
                $formErrors[] = '儲存碼頭資料時發生資料庫錯誤，請確認輸入內容後再試；若持續發生請聯絡系統管理員。';
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '儲存碼頭資料');
            $formErrors[] = '儲存碼頭資料時發生未預期的錯誤，請稍後再試。';
        }
    }
} else {
    $editIdRaw = admin_get_string('edit');
    if ($editIdRaw !== '' && ctype_digit($editIdRaw)) {
        $editId = (int) $editIdRaw;
        try {
            $stmt = $pdo->prepare(
                'SELECT id, port_id, berth_code, berth_name, category, length_m, width_m, depth_m, operator_unit, status
                   FROM berths
                  WHERE id = :id
                  LIMIT 1'
            );
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();
            $editRow = $stmt->fetch();
            if ($editRow === false) {
                set_flash('warning', '找不到要編輯的碼頭資料。');
                redirect('admin/berths.php');
            }
            $formData = [
                'id' => (int) $editRow['id'],
                'port_id' => (string) $editRow['port_id'],
                'berth_code' => (string) $editRow['berth_code'],
                'berth_name' => (string) $editRow['berth_name'],
                'category' => (string) $editRow['category'],
                'length_m' => $editRow['length_m'] !== null ? (string) $editRow['length_m'] : '',
                'width_m' => $editRow['width_m'] !== null ? (string) $editRow['width_m'] : '',
                'depth_m' => $editRow['depth_m'] !== null ? (string) $editRow['depth_m'] : '',
                'operator_unit' => $editRow['operator_unit'] !== null ? (string) $editRow['operator_unit'] : '',
                'status' => (string) $editRow['status'],
            ];
        } catch (Throwable $e) {
            admin_log_db_error($e, '載入碼頭編輯資料');
            set_flash('danger', '無法載入碼頭資料，請稍後再試。');
            redirect('admin/berths.php');
        }
    }
}

$isEditMode = $editId > 0;

$berths = [];
$listError = null;
try {
    $stmt = $pdo->prepare(
        'SELECT b.id, b.port_id, b.berth_code, b.berth_name, b.category,
                b.length_m, b.width_m, b.depth_m, b.operator_unit, b.status,
                p.port_code, p.port_name
           FROM berths b
           JOIN ports p ON p.id = b.port_id
          ORDER BY p.id ASC, b.berth_code ASC'
    );
    $stmt->execute();
    $berths = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '碼頭管理列表查詢');
    $listError = '無法載入碼頭列表，請稍後再試。';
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
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-bounding-box me-2"></i>碼頭管理</h1>
        <p class="text-muted small mb-0">維護港埠碼頭代碼、尺寸、營運單位與狀態；尺寸與營運單位空白時儲存為 NULL。</p>
      </div>
      <?php if ($isEditMode): ?>
        <a href="<?= h(BASE_URL . '/admin/berths.php') ?>" class="btn btn-sm btn-outline-secondary">
          <i class="bi bi-plus-lg me-1"></i>切換為新增碼頭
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
        <?= $isEditMode ? '編輯碼頭資料（#' . h((string) $editId) . '）' : '新增碼頭' ?>
      </div>
      <div class="card-body">
        <form method="post" action="<?= h(BASE_URL . '/admin/berths.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= h((string) $formData['id']) ?>">
          <div class="row g-3">
            <div class="col-md-4">
              <label for="port_id" class="form-label">港口 <span class="text-danger">*</span></label>
              <select class="form-select" id="port_id" name="port_id" required>
                <option value="">請選擇港口</option>
                <?php foreach ($ports as $port): ?>
                  <option value="<?= h((string) $port['id']) ?>" <?= (string) $port['id'] === (string) $formData['port_id'] ? 'selected' : '' ?>>
                    <?= h((string) $port['port_code'] . ' ' . (string) $port['port_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="berth_code" class="form-label">碼頭代碼 <span class="text-danger">*</span></label>
              <input type="text" class="form-control" id="berth_code" name="berth_code" maxlength="32"
                     value="<?= h($formData['berth_code']) ?>" placeholder="例如 KHH-11" required>
            </div>
            <div class="col-md-4">
              <label for="berth_name" class="form-label">碼頭名稱 <span class="text-danger">*</span></label>
              <input type="text" class="form-control" id="berth_name" name="berth_name" maxlength="64"
                     value="<?= h($formData['berth_name']) ?>" required>
            </div>
            <div class="col-md-4">
              <label for="category" class="form-label">碼頭類別 <span class="text-danger">*</span></label>
              <select class="form-select" id="category" name="category" required>
                <?php foreach ($categoryLabels as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $formData['category'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="status" class="form-label">碼頭狀態 <span class="text-danger">*</span></label>
              <select class="form-select" id="status" name="status" required>
                <?php foreach ($statusLabels as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $formData['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="operator_unit" class="form-label">營運單位</label>
              <input type="text" class="form-control" id="operator_unit" name="operator_unit" maxlength="128"
                     value="<?= h($formData['operator_unit']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="length_m" class="form-label">長度（公尺）</label>
              <input type="number" step="0.01" min="0.01" class="form-control" id="length_m" name="length_m"
                     value="<?= h($formData['length_m']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="width_m" class="form-label">寬度（公尺）</label>
              <input type="number" step="0.01" min="0.01" class="form-control" id="width_m" name="width_m"
                     value="<?= h($formData['width_m']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="depth_m" class="form-label">水深（公尺）</label>
              <input type="number" step="0.01" min="0.01" class="form-control" id="depth_m" name="depth_m"
                     value="<?= h($formData['depth_m']) ?>" placeholder="空白將存為 NULL">
            </div>
          </div>
          <div class="d-flex gap-2 mt-3">
            <button type="submit" class="btn btn-port-primary">
              <i class="bi bi-save me-1"></i><?= $isEditMode ? '更新碼頭資料' : '新增碼頭' ?>
            </button>
            <?php if ($isEditMode): ?>
              <a href="<?= h(BASE_URL . '/admin/berths.php') ?>" class="btn btn-outline-secondary">取消編輯</a>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-list-ul me-1"></i>碼頭清單</span>
        <span class="small fw-normal text-muted">共 <?= h((string) count($berths)) ?> 筆</span>
      </div>
      <div class="card-body p-0">
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($berths === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-inbox"></i>目前尚無碼頭資料
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>港口</th>
                  <th>碼頭代碼／名稱</th>
                  <th>類別</th>
                  <th>尺寸（長／寬／深）</th>
                  <th>營運單位</th>
                  <th>狀態</th>
                  <th class="text-end">操作</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($berths as $b): ?>
                  <tr>
                    <td><code><?= h((string) $b['id']) ?></code></td>
                    <td class="text-nowrap"><?= h((string) $b['port_name']) ?><br><span class="small text-muted"><?= h((string) $b['port_code']) ?></span></td>
                    <td>
                      <span class="fw-semibold"><?= h((string) $b['berth_code']) ?></span><br>
                      <span class="small text-muted"><?= h((string) $b['berth_name']) ?></span>
                    </td>
                    <td>
                      <span class="badge rounded-pill <?= ($b['category'] === 'OPERATIONAL') ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                        <?= h($categoryLabels[(string) $b['category']] ?? (string) $b['category']) ?>
                      </span>
                    </td>
                    <td class="small text-nowrap">
                      <?= h(admin_format_number($b['length_m'], 2, '—')) ?> m／
                      <?= h(admin_format_number($b['width_m'], 2, '—')) ?> m／
                      <?= h(admin_format_number($b['depth_m'], 2, '—')) ?> m
                    </td>
                    <td class="small"><?= $b['operator_unit'] !== null ? h((string) $b['operator_unit']) : '<span class="text-muted">NULL</span>' ?></td>
                    <td>
                      <span class="<?= h($statusBadgeClasses[(string) $b['status']] ?? 'port-status-badge status-closed') ?>">
                        <?= h($statusLabels[(string) $b['status']] ?? (string) $b['status']) ?>
                      </span>
                    </td>
                    <td class="text-end text-nowrap">
                      <a href="<?= h(BASE_URL . '/admin/berths.php?edit=' . (string) $b['id']) ?>" class="btn btn-sm btn-outline-primary" title="編輯">
                        <i class="bi bi-pencil"></i>
                      </a>
                      <form method="post" action="<?= h(BASE_URL . '/admin/berths.php') ?>" class="d-inline"
                            data-confirm="確定要刪除碼頭 <?= h((string) $b['berth_code']) ?> 嗎？">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= h((string) $b['id']) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="刪除">
                          <i class="bi bi-trash"></i>
                        </button>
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
