<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/csrf.php';

start_session();

$includeLeaflet = $includeLeaflet ?? false;
$includeChartJs = $includeChartJs ?? false;
$pageTitle = $pageTitle ?? '';
$user = current_user();

$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$activeKey = 'home';
if (str_contains($scriptName, '/admin/')) {
    $activeKey = 'admin';
} elseif (str_ends_with($scriptName, '/public/movements.php')) {
    $activeKey = 'movements';
} elseif (str_ends_with($scriptName, '/public/map.php')) {
    $activeKey = 'map';
} elseif (str_ends_with($scriptName, '/public/analytics.php')) {
    $activeKey = 'analytics';
}

$navItems = [
    'home' => ['label' => '首頁', 'href' => BASE_URL . '/public/index.php', 'icon' => 'bi-house-door'],
    'movements' => ['label' => '船舶動態', 'href' => BASE_URL . '/public/movements.php', 'icon' => 'bi-ship'],
    'map' => ['label' => '航道地圖', 'href' => BASE_URL . '/public/map.php', 'icon' => 'bi-geo-alt'],
    'analytics' => ['label' => '營運分析', 'href' => BASE_URL . '/public/analytics.php', 'icon' => 'bi-bar-chart-line'],
    'admin' => ['label' => '後台管理', 'href' => BASE_URL . '/admin/index.php', 'icon' => 'bi-gear'],
];

$roleLabels = [
    'ADMIN' => '系統管理員',
    'OPERATOR' => '營運人員',
    'VIEWER' => '檢視者',
];

$fullTitle = $pageTitle !== '' ? $pageTitle . ' | ' . SITE_NAME : SITE_NAME;
$bodyClass = trim('d-flex flex-column min-vh-100 bg-system-harbor ' . (string) ($pageBodyClass ?? ''));
?>
<!doctype html>
<html lang="zh-Hant-TW">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($fullTitle) ?></title>
  <link rel="stylesheet" href="<?= h(BOOTSTRAP_CSS_URL) ?>">
  <link rel="stylesheet" href="<?= h(BOOTSTRAP_ICONS_CSS_URL) ?>">
  <?php if ($includeLeaflet): ?>
  <link rel="stylesheet" href="<?= h(LEAFLET_CSS_URL) ?>">
  <?php endif; ?>
  <link rel="stylesheet" href="<?= h(BASE_URL . '/assets/css/style.css') ?>">
</head>
<body class="<?= h($bodyClass) ?>">
<nav class="navbar navbar-expand-lg navbar-dark port-navbar sticky-top">
  <div class="container">
    <a class="navbar-brand d-flex align-items-center gap-2" href="<?= h(BASE_URL . '/public/index.php') ?>">
      <span class="port-brand-mark"><i class="bi bi-water"></i></span>
      <span class="d-flex flex-column lh-sm">
        <span class="port-brand-title">港灣動態資料庫</span>
        <span class="port-brand-sub d-none d-sm-inline">歸檔・指泊・營運分析</span>
      </span>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#portMainNav" aria-controls="portMainNav" aria-expanded="false" aria-label="切換導覽列">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="portMainNav">
      <ul class="navbar-nav me-auto mb-2 mb-lg-0">
        <?php foreach ($navItems as $key => $item): ?>
        <li class="nav-item">
          <a class="nav-link<?= $activeKey === $key ? ' active' : '' ?>" href="<?= h($item['href']) ?>"<?= $activeKey === $key ? ' aria-current="page"' : '' ?>>
            <i class="bi <?= h($item['icon']) ?> me-1"></i><?= h($item['label']) ?>
          </a>
        </li>
        <?php endforeach; ?>
      </ul>
      <div class="d-flex flex-column flex-lg-row align-items-lg-center gap-2 port-auth-area">
        <?php if ($user !== null): ?>
          <div class="d-flex align-items-center gap-2 text-white">
            <i class="bi bi-person-circle fs-5"></i>
            <span class="small"><?= h($user['display_name']) ?>（<?= h($user['username']) ?>）</span>
            <span class="badge rounded-pill port-role-badge"><?= h($roleLabels[$user['role']] ?? $user['role']) ?></span>
          </div>
          <form method="post" action="<?= h(BASE_URL . '/public/logout.php') ?>" class="d-inline">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm btn-outline-light port-logout-btn">
              <i class="bi bi-box-arrow-right me-1"></i>登出
            </button>
          </form>
        <?php else: ?>
          <a href="<?= h(BASE_URL . '/public/login.php') ?>" class="btn btn-sm btn-port-accent">
            <i class="bi bi-box-arrow-in-right me-1"></i>登入
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</nav>

<main class="container py-4 flex-grow-1">
  <?php foreach (get_flashes() as $flash): ?>
    <?php
      $flashType = (string) ($flash['type'] ?? 'info');
      if (!in_array($flashType, ['success', 'danger', 'warning', 'info'], true)) {
          $flashType = 'info';
      }
    ?>
    <div class="alert alert-<?= h($flashType) ?> alert-dismissible fade show port-flash" role="alert">
      <?= h($flash['message'] ?? '') ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="關閉"></button>
    </div>
  <?php endforeach; ?>
