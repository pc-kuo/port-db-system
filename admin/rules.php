<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/marine_helpers.php';

start_session();
require_login();
$user = require_role(['ADMIN']);

$pageTitle = '預警規則設定';
$pdo = db();

$categoryLabels = [
    'ALL' => '全部碼頭（ALL）',
    'OPERATIONAL' => '作業碼頭（OPERATIONAL）',
    'NON_OPERATIONAL' => '非作業碼頭（NON_OPERATIONAL）',
];

$formErrors = [];
$editId = 0;
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'POST') {
    verify_csrf();
    $action = admin_post_string('action');
    if ($action === 'save') {
        $editId = (int) admin_post_string('id');
        $rawWave = admin_post_string('max_wave_height_m');
        $rawDraft = admin_post_string('draft_safety_margin_m');
        $rawRatio = admin_post_string('length_ratio_limit');
        $isActive = isset($_POST['is_active']) && (string) $_POST['is_active'] === '1' ? 1 : 0;

        try {
            if ($editId <= 0) {
                throw new InvalidArgumentException('找不到要更新的預警規則。');
            }
            $maxWave = admin_required_decimal($rawWave, '最大浪高門檻', 0.01, 999.99);
            $draftMargin = admin_required_decimal($rawDraft, '吃水安全餘裕', 0.00, 99.99);
            $lengthRatio = admin_required_decimal($rawRatio, '船長比例上限', 0.01, 1.50);

            $stmt = $pdo->prepare(
                'SELECT id, berth_category, max_wave_height_m, draft_safety_margin_m, length_ratio_limit, is_active
                   FROM alert_rules
                  WHERE id = :id
                  LIMIT 1'
            );
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();
            $current = $stmt->fetch();
            if ($current === false) {
                throw new InvalidArgumentException('找不到要更新的預警規則。');
            }

            $stmt = $pdo->prepare(
                'SELECT id
                   FROM alert_rules
                  WHERE max_wave_height_m = :max_wave_height_m
                    AND id <> :id
                  LIMIT 1'
            );
            $stmt->bindValue(':max_wave_height_m', $maxWave, PDO::PARAM_STR);
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->fetchColumn() !== false) {
                throw new InvalidArgumentException('最大浪高門檻不可與其他預警規則重複。');
            }

            if ((int) $current['is_active'] === 1 && $isActive === 0 && (string) $current['berth_category'] === 'ALL') {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*)
                       FROM alert_rules
                      WHERE berth_category = 'ALL'
                        AND is_active = 1
                        AND id <> :id"
                );
                $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
                $stmt->execute();
                if ((int) $stmt->fetchColumn() <= 0) {
                    throw new InvalidArgumentException('不可停用最後一條啟用中的 ALL 規則，否則系統將因無有效安全規則而暫停核准排程。');
                }
            }

            $unchanged = (string) $current['max_wave_height_m'] === $maxWave
                && (string) $current['draft_safety_margin_m'] === $draftMargin
                && (string) $current['length_ratio_limit'] === $lengthRatio
                && (int) $current['is_active'] === $isActive;

            if ($unchanged) {
                set_flash('info', '規則內容未變更，未產生新的稽核紀錄。');
                redirect('admin/rules.php?edit=' . $editId);
            }

            $stmt = $pdo->prepare(
                'UPDATE alert_rules
                    SET max_wave_height_m = :max_wave_height_m,
                        draft_safety_margin_m = :draft_safety_margin_m,
                        length_ratio_limit = :length_ratio_limit,
                        is_active = :is_active
                  WHERE id = :id'
            );
            $stmt->bindValue(':max_wave_height_m', $maxWave, PDO::PARAM_STR);
            $stmt->bindValue(':draft_safety_margin_m', $draftMargin, PDO::PARAM_STR);
            $stmt->bindValue(':length_ratio_limit', $lengthRatio, PDO::PARAM_STR);
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_INT);
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();

            set_flash('success', '預警規則已更新，變更已由資料庫 TRIGGER 自動記錄至稽核日誌。');
            redirect('admin/rules.php?edit=' . $editId);
        } catch (InvalidArgumentException $e) {
            $formErrors[] = $e->getMessage();
        } catch (PDOException $e) {
            admin_log_db_error($e, '更新預警規則 #' . $editId);
            $formErrors[] = '更新預警規則時發生資料庫錯誤，請確認數值範圍後再試；若持續發生請聯絡系統管理員。';
        } catch (Throwable $e) {
            admin_log_db_error($e, '更新預警規則 #' . $editId);
            $formErrors[] = '更新預警規則時發生未預期的錯誤，請稍後再試。';
        }
    }
}

$rules = [];
$listError = null;
try {
    $stmt = $pdo->prepare(
        'SELECT id, rule_code, berth_category, max_wave_height_m, draft_safety_margin_m,
                length_ratio_limit, is_active, updated_at
           FROM alert_rules
          ORDER BY max_wave_height_m ASC, id ASC'
    );
    $stmt->execute();
    $rules = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '預警規則列表查詢');
    $listError = '無法載入預警規則列表，請稍後再試。';
}

if ($editId <= 0 && $method !== 'POST') {
    $editIdRaw = admin_get_string('edit');
    if ($editIdRaw !== '' && ctype_digit($editIdRaw)) {
        $editId = (int) $editIdRaw;
    }
}
if ($editId <= 0 && $rules !== []) {
    $editId = (int) $rules[0]['id'];
}

$editingRule = null;
foreach ($rules as $rule) {
    if ((int) $rule['id'] === $editId) {
        $editingRule = $rule;
        break;
    }
}

$formValues = [
    'id' => $editingRule !== null ? (int) $editingRule['id'] : 0,
    'rule_code' => $editingRule !== null ? (string) $editingRule['rule_code'] : '',
    'berth_category' => $editingRule !== null ? (string) $editingRule['berth_category'] : '',
    'max_wave_height_m' => $editingRule !== null ? (string) $editingRule['max_wave_height_m'] : '',
    'draft_safety_margin_m' => $editingRule !== null ? (string) $editingRule['draft_safety_margin_m'] : '',
    'length_ratio_limit' => $editingRule !== null ? (string) $editingRule['length_ratio_limit'] : '',
    'is_active' => $editingRule !== null ? (int) $editingRule['is_active'] : 1,
];

if ($method === 'POST') {
    $formValues['max_wave_height_m'] = admin_post_string('max_wave_height_m');
    $formValues['draft_safety_margin_m'] = admin_post_string('draft_safety_margin_m');
    $formValues['length_ratio_limit'] = admin_post_string('length_ratio_limit');
    $formValues['is_active'] = isset($_POST['is_active']) ? 1 : 0;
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
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-sliders me-2"></i>預警規則設定</h1>
        <p class="text-muted small mb-0">僅系統管理員可維護；浪高分級依據 WMO Sea State Code；更新將由資料庫 TRIGGER 自動寫入 audit_logs。</p>
      </div>
      <span class="badge port-admin-only-badge">管理員專區</span>
    </div>

    <?php $waveBasis = marine_wave_alert_basis(); ?>
    <div class="card port-card mb-4">
      <div class="port-card-header">
        <i class="bi bi-water me-1"></i>浪高分級依據與免責聲明
      </div>
      <div class="card-body">
        <p class="small mb-3">
          系統浪高警戒分級採用 <strong><?= h((string) $waveBasis['source']) ?></strong>，以海象代碼門檻作為港區海象燈號與靠泊排程海象警示（<code>wave_warning</code>）之參考分級：
        </p>
        <div class="table-responsive">
          <table class="table table-sm table-bordered small mb-0">
            <thead class="table-light">
              <tr>
                <th>分級代碼</th>
                <th>WMO Sea State Code</th>
                <th>參考浪高門檻（m）</th>
                <th>系統規則代碼</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($waveBasis['levels'] as $level): ?>
                <tr>
                  <td>SS<?= h((string) $level['sea_state']) ?></td>
                  <td><?= h((string) $level['label']) ?></td>
                  <td><?= h(number_format((float) $level['threshold_m'], 2)) ?> m</td>
                  <td><code><?= h((string) $level['rule_code']) ?></code></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="port-data-note mt-3">
          <i class="bi bi-exclamation-circle me-1"></i><?= h((string) $waveBasis['disclaimer']) ?>
        </div>
        <div class="small text-muted mt-2">
          說明：<code>alert_rules</code> 資料表無說明文字欄位（階段 8F 維持零 DDL），完整依據與免責聲明由程式常數與本頁呈現；調整門檻時請確認仍符合分級定義。
        </div>
      </div>
    </div>

    <?php if ($formErrors !== []): ?>
      <div class="alert alert-danger" role="alert">
        <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>規則更新失敗</div>
        <ul class="mb-0 ps-3">
          <?php foreach ($formErrors as $msg): ?>
            <li><?= h($msg) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="card port-card mb-4">
      <div class="port-card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-table me-1"></i>預警規則列表</span>
        <span class="small fw-normal text-muted">共 <?= h((string) count($rules)) ?> 筆</span>
      </div>
      <div class="card-body p-0">
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($rules === []): ?>
          <div class="port-empty-state"><i class="bi bi-inbox"></i>目前尚無預警規則</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>順序</th>
                  <th>#</th>
                  <th>規則代碼</th>
                  <th>適用碼頭類別</th>
                  <th>最大浪高（m）</th>
                  <th>分級說明（WMO）</th>
                  <th>吃水安全餘裕（m）</th>
                  <th>船長比例上限</th>
                  <th>啟用</th>
                  <th>更新時間</th>
                  <th class="text-end">操作</th>
                </tr>
              </thead>
              <tbody>
                <?php $orderIndex = 0; ?>
                <?php foreach ($rules as $rule): ?>
                  <?php $orderIndex++; ?>
                  <tr<?= (int) $rule['id'] === $editId ? ' class="table-active"' : '' ?>>
                    <td><?= h((string) $orderIndex) ?></td>
                    <td><code><?= h((string) $rule['id']) ?></code></td>
                    <td class="fw-semibold"><?= h((string) $rule['rule_code']) ?></td>
                    <td><?= h($categoryLabels[(string) $rule['berth_category']] ?? (string) $rule['berth_category']) ?></td>
                    <td><?= h(admin_format_number($rule['max_wave_height_m'], 2)) ?></td>
                    <td><?= h(marine_wave_alert_level_label((float) $rule['max_wave_height_m'])) ?></td>
                    <td><?= h(admin_format_number($rule['draft_safety_margin_m'], 2)) ?></td>
                    <td><?= h(admin_format_number($rule['length_ratio_limit'], 2)) ?></td>
                    <td>
                      <?php if ((int) $rule['is_active'] === 1): ?>
                        <span class="port-status-badge status-active">啟用中</span>
                      <?php else: ?>
                        <span class="port-status-badge status-cancelled">停用</span>
                      <?php endif; ?>
                    </td>
                    <td class="small text-nowrap"><?= h(admin_format_dt((string) $rule['updated_at'])) ?></td>
                    <td class="text-end">
                      <a href="<?= h(BASE_URL . '/admin/rules.php?edit=' . (string) $rule['id']) ?>"
                         class="btn btn-sm btn-outline-primary<?= (int) $rule['id'] === $editId ? ' active' : '' ?>">
                        <i class="bi bi-pencil me-1"></i>編輯
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="port-data-note m-3 mt-2">
            <i class="bi bi-info-circle me-1"></i>規則清單依最大浪高門檻遞增排序；船長／吃水檢核依啟用規則最嚴格基準執行（船長比例上限取最小值、吃水安全餘裕取最大值）。
          </div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($editingRule !== null): ?>
      <div class="card port-card">
        <div class="port-card-header">
          <i class="bi bi-pencil-square me-1"></i>編輯規則：<?= h((string) $editingRule['rule_code']) ?>
          <span class="small fw-normal text-muted ms-1">（<?= h($categoryLabels[(string) $editingRule['berth_category']] ?? (string) $editingRule['berth_category']) ?>）</span>
        </div>
        <div class="card-body">
          <form method="post" action="<?= h(BASE_URL . '/admin/rules.php') ?>" data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= h((string) $formValues['id']) ?>">
            <div class="row g-3">
              <div class="col-md-4">
                <label for="max_wave_height_m" class="form-label">最大浪高門檻（公尺） <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0.01" max="999.99" class="form-control" id="max_wave_height_m"
                       name="max_wave_height_m" value="<?= h($formValues['max_wave_height_m']) ?>" required>
                <div class="form-text">資料庫約束：必須大於 0（DECIMAL(5,2)）。</div>
              </div>
              <div class="col-md-4">
                <label for="draft_safety_margin_m" class="form-label">吃水安全餘裕（公尺） <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0" max="99.99" class="form-control" id="draft_safety_margin_m"
                       name="draft_safety_margin_m" value="<?= h($formValues['draft_safety_margin_m']) ?>" required>
                <div class="form-text">資料庫約束：必須大於或等於 0（DECIMAL(4,2)）。</div>
              </div>
              <div class="col-md-4">
                <label for="length_ratio_limit" class="form-label">船長比例上限 <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0.01" max="1.50" class="form-control" id="length_ratio_limit"
                       name="length_ratio_limit" value="<?= h($formValues['length_ratio_limit']) ?>" required>
                <div class="form-text">資料庫約束：大於 0 且小於等於 1.50。</div>
              </div>
              <div class="col-12">
                <div class="form-check form-switch">
                  <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1"
                         <?= $formValues['is_active'] === 1 ? 'checked' : '' ?>>
                  <label class="form-check-label" for="is_active">啟用此預警規則</label>
                </div>
              </div>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3">
              <button type="submit" class="btn btn-port-primary">
                <i class="bi bi-save me-1"></i>更新規則
              </button>
              <a href="<?= h(BASE_URL . '/admin/rules.php') ?>" class="btn btn-outline-secondary">取消／重設</a>
            </div>
            <div class="port-data-note mt-2">
              <i class="bi bi-info-circle me-1"></i>規則代碼與適用碼頭類別（<code>ALL</code>）為系統分級識別，不由此表單修改；更新成功後，audit_logs 會由 trg_alert_rules_au TRIGGER 自動記錄更新前後值（old_data / new_data）。
            </div>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
