<?php
declare(strict_types=1);

/**
 * 後台共用導覽片段（側邊欄）。
 * 依登入角色顯示可用選單；ADMIN-only 項目加上「管理員」標示。
 */
$navUser = current_user();
$navRole = strtoupper((string) ($navUser['role'] ?? ''));
$navIsAdmin = $navRole === 'ADMIN';
$navScript = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

$adminNavItems = [
    [
        'file' => 'index.php',
        'label' => '管理總覽',
        'icon' => 'bi-speedometer2',
        'desc' => '後台狀態總覽',
        'admin_only' => false,
    ],
    [
        'file' => 'berths.php',
        'label' => '碼頭管理',
        'icon' => 'bi-bounding-box',
        'desc' => '碼頭基本資料維護',
        'admin_only' => false,
    ],
    [
        'file' => 'vessels.php',
        'label' => '船舶管理',
        'icon' => 'bi-ship',
        'desc' => '船舶規格資料維護',
        'admin_only' => false,
    ],
    [
        'file' => 'allocations.php',
        'label' => '船席指泊排程',
        'icon' => 'bi-calendar2-check',
        'desc' => '指泊與維修封閉排程',
        'admin_only' => false,
    ],
    [
        'file' => 'incidents.php',
        'label' => '異常通報',
        'icon' => 'bi-exclamation-diamond',
        'desc' => '事件通報單管理',
        'admin_only' => false,
    ],
    [
        'file' => 'import_sync.php',
        'label' => '匯入與同步',
        'icon' => 'bi-cloud-arrow-down',
        'desc' => 'Open-Meteo 與 CSV 匯入',
        'admin_only' => false,
    ],
    [
        'file' => 'rules.php',
        'label' => '預警規則設定',
        'icon' => 'bi-sliders',
        'desc' => '浪高、吃水與船長門檻',
        'admin_only' => true,
    ],
    [
        'file' => 'audit_logs.php',
        'label' => '稽核日誌',
        'icon' => 'bi-journal-text',
        'desc' => '資料庫 TRIGGER 紀錄',
        'admin_only' => true,
    ],
];
?>
<aside class="card port-card port-admin-nav" aria-label="後台功能導覽">
  <div class="port-admin-nav-head">
    <div class="d-flex align-items-center gap-2">
      <span class="port-admin-nav-mark"><i class="bi bi-grid-1x2"></i></span>
      <div>
        <div class="fw-bold">後台管理</div>
        <div class="small text-white-50"><?= h(admin_role_label($navRole)) ?></div>
      </div>
    </div>
    <?php if ($navUser !== null): ?>
    <div class="small text-white-50 mt-2">
      <i class="bi bi-person-circle me-1"></i><?= h($navUser['display_name'] ?? '') ?>
    </div>
    <?php endif; ?>
  </div>
  <div class="list-group list-group-flush port-admin-nav-list">
    <?php foreach ($adminNavItems as $item): ?>
      <?php if ($item['admin_only'] && !$navIsAdmin) { continue; } ?>
      <?php $isActive = $navScript === $item['file']; ?>
      <a href="<?= h(BASE_URL . '/admin/' . $item['file']) ?>"
         class="list-group-item list-group-item-action port-admin-nav-link<?= $isActive ? ' active' : '' ?>"
         <?= $isActive ? 'aria-current="page"' : '' ?>>
        <span class="port-admin-nav-icon"><i class="bi <?= h($item['icon']) ?>"></i></span>
        <span class="flex-grow-1">
          <span class="d-block fw-semibold"><?= h($item['label']) ?></span>
          <span class="d-block small port-admin-nav-desc"><?= h($item['desc']) ?></span>
        </span>
        <?php if ($item['admin_only']): ?>
          <span class="badge port-admin-only-badge">管理員</span>
        <?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>
  <div class="port-admin-nav-foot small">
    <a href="<?= h(BASE_URL . '/public/index.php') ?>" class="text-decoration-none">
      <i class="bi bi-arrow-left-circle me-1"></i>返回前台首頁
    </a>
  </div>
</aside>
