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

$pageTitle = '船舶管理';
$pdo = db();

$formErrors = [];
$formData = [
    'id' => 0,
    'imo_no' => '',
    'call_sign' => '',
    'vessel_name' => '',
    'vessel_type' => '',
    'flag_country' => '',
    'length_m' => '',
    'draft_m' => '',
    'gross_tonnage' => '',
    'agent_name' => '',
];
$editId = 0;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'POST') {
    verify_csrf();
    $action = admin_post_string('action');

    if ($action === 'delete') {
        $deleteId = (int) admin_post_string('id');
        if ($deleteId <= 0) {
            set_flash('danger', '刪除失敗：找不到指定的船舶資料。');
            redirect('admin/vessels.php');
        }
        try {
            $stmt = $pdo->prepare('DELETE FROM vessels WHERE id = :id');
            $stmt->bindValue(':id', $deleteId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                set_flash('success', '船舶資料已刪除。');
            } else {
                set_flash('warning', '找不到要刪除的船舶資料，可能已被移除。');
            }
        } catch (PDOException $e) {
            admin_log_db_error($e, '刪除船舶 #' . $deleteId);
            if (admin_is_fk_restrict($e)) {
                set_flash('danger', '此船舶尚有關聯的船舶動態紀錄，為維持歷史資料完整性不可刪除。');
            } else {
                set_flash('danger', '刪除船舶時發生資料庫錯誤，請稍後再試；若持續發生請聯絡系統管理員。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '刪除船舶 #' . $deleteId);
            set_flash('danger', '刪除船舶時發生未預期的錯誤，請稍後再試。');
        }
        redirect('admin/vessels.php');
    }

    if ($action === 'save') {
        $formData['id'] = (int) admin_post_string('id');
        $formData['imo_no'] = admin_post_string('imo_no');
        $formData['call_sign'] = admin_post_string('call_sign');
        $formData['vessel_name'] = admin_post_string('vessel_name');
        $formData['vessel_type'] = admin_post_string('vessel_type');
        $formData['flag_country'] = admin_post_string('flag_country');
        $formData['length_m'] = admin_post_string('length_m');
        $formData['draft_m'] = admin_post_string('draft_m');
        $formData['gross_tonnage'] = admin_post_string('gross_tonnage');
        $formData['agent_name'] = admin_post_string('agent_name');
        $editId = (int) $formData['id'];

        try {
            if ($formData['vessel_name'] === '') {
                throw new InvalidArgumentException('船名為必填欄位。');
            }
            if (mb_strlen($formData['vessel_name'], 'UTF-8') > 128) {
                throw new InvalidArgumentException('船名最多 128 個字元。');
            }
            if (mb_strlen($formData['imo_no'], 'UTF-8') > 20) {
                throw new InvalidArgumentException('IMO 編號最多 20 個字元。');
            }
            if (mb_strlen($formData['call_sign'], 'UTF-8') > 20) {
                throw new InvalidArgumentException('呼號最多 20 個字元。');
            }
            if (mb_strlen($formData['vessel_type'], 'UTF-8') > 64) {
                throw new InvalidArgumentException('船舶類型最多 64 個字元。');
            }
            if (mb_strlen($formData['flag_country'], 'UTF-8') > 64) {
                throw new InvalidArgumentException('船旗國最多 64 個字元。');
            }
            if (mb_strlen($formData['agent_name'], 'UTF-8') > 128) {
                throw new InvalidArgumentException('船舶代理最多 128 個字元。');
            }

            $imoNo = $formData['imo_no'] !== '' ? $formData['imo_no'] : null;
            $callSign = $formData['call_sign'] !== '' ? $formData['call_sign'] : null;
            $vesselType = $formData['vessel_type'] !== '' ? $formData['vessel_type'] : null;
            $flagCountry = $formData['flag_country'] !== '' ? $formData['flag_country'] : null;
            $agentName = $formData['agent_name'] !== '' ? $formData['agent_name'] : null;
            $lengthM = admin_nullable_decimal($formData['length_m'], '船舶長度', 0.01, 99999.99);
            $draftM = admin_nullable_decimal($formData['draft_m'], '吃水深度', 0.01, 999.99);
            $grossTonnage = admin_nullable_uint($formData['gross_tonnage'], '總噸位', 4294967295);

            $params = [
                ':imo_no' => $imoNo,
                ':call_sign' => $callSign,
                ':vessel_name' => $formData['vessel_name'],
                ':vessel_type' => $vesselType,
                ':flag_country' => $flagCountry,
                ':length_m' => $lengthM,
                ':draft_m' => $draftM,
                ':gross_tonnage' => $grossTonnage,
                ':agent_name' => $agentName,
            ];

            if ($editId > 0) {
                $params[':id'] = $editId;
                $stmt = $pdo->prepare(
                    'UPDATE vessels
                        SET imo_no = :imo_no,
                            call_sign = :call_sign,
                            vessel_name = :vessel_name,
                            vessel_type = :vessel_type,
                            flag_country = :flag_country,
                            length_m = :length_m,
                            draft_m = :draft_m,
                            gross_tonnage = :gross_tonnage,
                            agent_name = :agent_name
                      WHERE id = :id'
                );
                admin_bind_params($stmt, $params);
                $stmt->execute();
                set_flash('success', '船舶資料已更新。');
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO vessels
                        (imo_no, call_sign, vessel_name, vessel_type, flag_country, length_m, draft_m, gross_tonnage, agent_name)
                     VALUES
                        (:imo_no, :call_sign, :vessel_name, :vessel_type, :flag_country, :length_m, :draft_m, :gross_tonnage, :agent_name)'
                );
                admin_bind_params($stmt, $params);
                $stmt->execute();
                set_flash('success', '船舶資料已新增。');
            }
            redirect('admin/vessels.php');
        } catch (InvalidArgumentException $e) {
            $formErrors[] = $e->getMessage();
        } catch (PDOException $e) {
            admin_log_db_error($e, '儲存船舶資料');
            if (admin_is_duplicate_key($e)) {
                $formErrors[] = '此 IMO 編號已存在，請確認是否重複輸入。';
            } else {
                $formErrors[] = '儲存船舶資料時發生資料庫錯誤，請確認輸入內容後再試；若持續發生請聯絡系統管理員。';
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '儲存船舶資料');
            $formErrors[] = '儲存船舶資料時發生未預期的錯誤，請稍後再試。';
        }
    }
} else {
    $editIdRaw = admin_get_string('edit');
    if ($editIdRaw !== '' && ctype_digit($editIdRaw)) {
        $editId = (int) $editIdRaw;
        try {
            $stmt = $pdo->prepare(
                'SELECT id, imo_no, call_sign, vessel_name, vessel_type, flag_country,
                        length_m, draft_m, gross_tonnage, agent_name
                   FROM vessels
                  WHERE id = :id
                  LIMIT 1'
            );
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();
            $editRow = $stmt->fetch();
            if ($editRow === false) {
                set_flash('warning', '找不到要編輯的船舶資料。');
                redirect('admin/vessels.php');
            }
            $formData = [
                'id' => (int) $editRow['id'],
                'imo_no' => $editRow['imo_no'] !== null ? (string) $editRow['imo_no'] : '',
                'call_sign' => $editRow['call_sign'] !== null ? (string) $editRow['call_sign'] : '',
                'vessel_name' => (string) $editRow['vessel_name'],
                'vessel_type' => $editRow['vessel_type'] !== null ? (string) $editRow['vessel_type'] : '',
                'flag_country' => $editRow['flag_country'] !== null ? (string) $editRow['flag_country'] : '',
                'length_m' => $editRow['length_m'] !== null ? (string) $editRow['length_m'] : '',
                'draft_m' => $editRow['draft_m'] !== null ? (string) $editRow['draft_m'] : '',
                'gross_tonnage' => $editRow['gross_tonnage'] !== null ? (string) $editRow['gross_tonnage'] : '',
                'agent_name' => $editRow['agent_name'] !== null ? (string) $editRow['agent_name'] : '',
            ];
        } catch (Throwable $e) {
            admin_log_db_error($e, '載入船舶編輯資料');
            set_flash('danger', '無法載入船舶資料，請稍後再試。');
            redirect('admin/vessels.php');
        }
    }
}

$isEditMode = $editId > 0;

$filterKeyword = admin_get_string('keyword', 100);
$rawSpec = strtolower(admin_get_string('spec'));
$filterSpec = in_array($rawSpec, ['complete', 'missing'], true) ? $rawSpec : '';

$whereClauses = [];
$whereParams = [];
if ($filterKeyword !== '') {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filterKeyword);
    $like = '%' . $escaped . '%';
    $whereClauses[] = '(imo_no LIKE :kw_imo OR call_sign LIKE :kw_call OR vessel_name LIKE :kw_name OR vessel_type LIKE :kw_type OR flag_country LIKE :kw_flag OR agent_name LIKE :kw_agent)';
    $whereParams[':kw_imo'] = $like;
    $whereParams[':kw_call'] = $like;
    $whereParams[':kw_name'] = $like;
    $whereParams[':kw_type'] = $like;
    $whereParams[':kw_flag'] = $like;
    $whereParams[':kw_agent'] = $like;
}
if ($filterSpec === 'complete') {
    $whereClauses[] = '(imo_no IS NOT NULL AND call_sign IS NOT NULL AND vessel_type IS NOT NULL
        AND flag_country IS NOT NULL AND length_m IS NOT NULL AND draft_m IS NOT NULL
        AND gross_tonnage IS NOT NULL AND agent_name IS NOT NULL)';
} elseif ($filterSpec === 'missing') {
    $whereClauses[] = '(imo_no IS NULL OR call_sign IS NULL OR vessel_type IS NULL
        OR flag_country IS NULL OR length_m IS NULL OR draft_m IS NULL
        OR gross_tonnage IS NULL OR agent_name IS NULL)';
}
$whereSql = $whereClauses !== [] ? ' WHERE ' . implode(' AND ', $whereClauses) : '';

$vessels = [];
$listError = null;
try {
    $stmt = $pdo->prepare(
        'SELECT id, imo_no, call_sign, vessel_name, vessel_type, flag_country,
                length_m, draft_m, gross_tonnage, agent_name, updated_at
           FROM vessels' . $whereSql . '
          ORDER BY id ASC'
    );
    admin_bind_params($stmt, $whereParams);
    $stmt->execute();
    $vessels = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '船舶管理列表查詢');
    $listError = '無法載入船舶列表，請稍後再試。';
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
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-ship me-2"></i>船舶管理</h1>
        <p class="text-muted small mb-0">維護船舶基本與規格資料；IMO、呼號、類型、船旗、長度、吃水、總噸位、代理空白一律存為 NULL。</p>
      </div>
      <?php if ($isEditMode): ?>
        <a href="<?= h(BASE_URL . '/admin/vessels.php') ?>" class="btn btn-sm btn-outline-secondary">
          <i class="bi bi-plus-lg me-1"></i>切換為新增船舶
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
        <?= $isEditMode ? '編輯船舶資料（#' . h((string) $editId) . '）' : '新增船舶' ?>
      </div>
      <div class="card-body">
        <form method="post" action="<?= h(BASE_URL . '/admin/vessels.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= h((string) $formData['id']) ?>">
          <div class="row g-3">
            <div class="col-md-4">
              <label for="vessel_name" class="form-label">船名 <span class="text-danger">*</span></label>
              <input type="text" class="form-control" id="vessel_name" name="vessel_name" maxlength="128"
                     value="<?= h($formData['vessel_name']) ?>" required>
            </div>
            <div class="col-md-4">
              <label for="imo_no" class="form-label">IMO 編號</label>
              <input type="text" class="form-control" id="imo_no" name="imo_no" maxlength="20"
                     value="<?= h($formData['imo_no']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="call_sign" class="form-label">呼號</label>
              <input type="text" class="form-control" id="call_sign" name="call_sign" maxlength="20"
                     value="<?= h($formData['call_sign']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="vessel_type" class="form-label">船舶類型</label>
              <input type="text" class="form-control" id="vessel_type" name="vessel_type" maxlength="64"
                     value="<?= h($formData['vessel_type']) ?>" placeholder="例如 貨櫃船">
            </div>
            <div class="col-md-4">
              <label for="flag_country" class="form-label">船旗國</label>
              <input type="text" class="form-control" id="flag_country" name="flag_country" maxlength="64"
                     value="<?= h($formData['flag_country']) ?>">
            </div>
            <div class="col-md-4">
              <label for="agent_name" class="form-label">船舶代理</label>
              <input type="text" class="form-control" id="agent_name" name="agent_name" maxlength="128"
                     value="<?= h($formData['agent_name']) ?>">
            </div>
            <div class="col-md-4">
              <label for="length_m" class="form-label">船長（公尺）</label>
              <input type="number" step="0.01" min="0.01" class="form-control" id="length_m" name="length_m"
                     value="<?= h($formData['length_m']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="draft_m" class="form-label">吃水（公尺）</label>
              <input type="number" step="0.01" min="0.01" class="form-control" id="draft_m" name="draft_m"
                     value="<?= h($formData['draft_m']) ?>" placeholder="空白將存為 NULL">
            </div>
            <div class="col-md-4">
              <label for="gross_tonnage" class="form-label">總噸位（GT）</label>
              <input type="number" step="1" min="0" class="form-control" id="gross_tonnage" name="gross_tonnage"
                     value="<?= h($formData['gross_tonnage']) ?>" placeholder="空白將存為 NULL">
            </div>
          </div>
          <div class="d-flex gap-2 mt-3">
            <button type="submit" class="btn btn-port-primary">
              <i class="bi bi-save me-1"></i><?= $isEditMode ? '更新船舶資料' : '新增船舶' ?>
            </button>
            <?php if ($isEditMode): ?>
              <a href="<?= h(BASE_URL . '/admin/vessels.php') ?>" class="btn btn-outline-secondary">取消編輯</a>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-list-ul me-1"></i>船舶清單</span>
        <span class="small fw-normal text-muted">符合條件 <?= h((string) count($vessels)) ?> 筆</span>
      </div>
      <div class="card-body border-bottom">
        <form method="get" action="<?= h(BASE_URL . '/admin/vessels.php') ?>" class="row g-2 align-items-end port-filter-card">
          <div class="col-12 col-md-5">
            <label for="keyword" class="form-label">關鍵字搜尋</label>
            <input type="text" class="form-control form-control-sm" id="keyword" name="keyword" maxlength="100"
                   value="<?= h($filterKeyword) ?>" placeholder="船名、IMO、呼號、類型、船旗或代理">
          </div>
          <div class="col-12 col-md-4">
            <label for="spec" class="form-label">規格完整度</label>
            <select class="form-select form-select-sm" id="spec" name="spec">
              <option value="">全部</option>
              <option value="complete" <?= $filterSpec === 'complete' ? 'selected' : '' ?>>僅看規格完整</option>
              <option value="missing" <?= $filterSpec === 'missing' ? 'selected' : '' ?>>僅看規格缺漏</option>
            </select>
          </div>
          <div class="col-12 col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-port-primary"><i class="bi bi-search me-1"></i>查詢</button>
            <a href="<?= h(BASE_URL . '/admin/vessels.php') ?>" class="btn btn-sm btn-outline-secondary">清除</a>
          </div>
        </form>
      </div>
      <div class="card-body p-0">
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($vessels === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-inbox"></i>查無符合條件的船舶資料
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>船名／IMO／呼號</th>
                  <th>類型／船旗</th>
                  <th>長度／吃水／GT</th>
                  <th>代理</th>
                  <th>規格</th>
                  <th class="text-end">操作</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($vessels as $v): ?>
                  <?php
                    $specFields = ['imo_no', 'call_sign', 'vessel_type', 'flag_country', 'length_m', 'draft_m', 'gross_tonnage', 'agent_name'];
                    $missingCount = 0;
                    foreach ($specFields as $field) {
                        if ($v[$field] === null) {
                            $missingCount++;
                        }
                    }
                    $isComplete = $missingCount === 0;
                  ?>
                  <tr>
                    <td><code><?= h((string) $v['id']) ?></code></td>
                    <td>
                      <span class="fw-semibold"><?= h((string) $v['vessel_name']) ?></span><br>
                      <span class="small text-muted">IMO <?= $v['imo_no'] !== null ? h((string) $v['imo_no']) : '—' ?>／呼號 <?= $v['call_sign'] !== null ? h((string) $v['call_sign']) : '—' ?></span>
                    </td>
                    <td class="small">
                      <?= $v['vessel_type'] !== null ? h((string) $v['vessel_type']) : '<span class="text-muted">NULL</span>' ?><br>
                      <span class="text-muted"><?= $v['flag_country'] !== null ? h((string) $v['flag_country']) : '—' ?></span>
                    </td>
                    <td class="small text-nowrap">
                      <?= h(admin_format_number($v['length_m'], 2, '—')) ?> m／
                      <?= h(admin_format_number($v['draft_m'], 2, '—')) ?> m／
                      <?= $v['gross_tonnage'] !== null ? h(number_format((int) $v['gross_tonnage'])) : '—' ?>
                    </td>
                    <td class="small"><?= $v['agent_name'] !== null ? h((string) $v['agent_name']) : '<span class="text-muted">NULL</span>' ?></td>
                    <td>
                      <?php if ($isComplete): ?>
                        <span class="port-status-badge status-complete">規格完整</span>
                      <?php else: ?>
                        <span class="port-status-badge status-missing">缺漏 <?= h((string) $missingCount) ?> 項</span>
                      <?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap">
                      <a href="<?= h(BASE_URL . '/admin/vessels.php?edit=' . (string) $v['id']) ?>" class="btn btn-sm btn-outline-primary" title="編輯">
                        <i class="bi bi-pencil"></i>
                      </a>
                      <form method="post" action="<?= h(BASE_URL . '/admin/vessels.php') ?>" class="d-inline"
                            data-confirm="確定要刪除船舶 <?= h((string) $v['vessel_name']) ?> 嗎？">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= h((string) $v['id']) ?>">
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
