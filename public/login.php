<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

start_session();

if (current_user() !== null) {
    $existingRole = strtoupper((string) (current_user()['role'] ?? ''));
    if (in_array($existingRole, ['ADMIN', 'OPERATOR'], true)) {
        redirect('admin/index.php');
    }
    redirect('public/index.php');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    try {
        $pdo = db();
        if (attempt_login($pdo, $username, $password)) {
            set_flash('success', '登入成功，歡迎使用港灣動態資料庫系統。');
            $loggedInUser = current_user();
            $loggedInRole = strtoupper((string) ($loggedInUser['role'] ?? ''));
            if (in_array($loggedInRole, ['ADMIN', 'OPERATOR'], true)) {
                redirect('admin/index.php');
            }
            redirect('public/index.php');
        }
    } catch (Throwable $e) {
        // 不暴露資料庫技術細節給使用者
        set_flash('danger', '系統暫時無法驗證登入，請稍後再試。');
        redirect('public/login.php');
    }

    // 帳密錯誤一律相同訊息，不洩漏帳號是否存在
    set_flash('danger', '帳號或密碼錯誤，請重新確認後再試。');
    redirect('public/login.php');
}

$pageTitle = '會員登入';
$pageBodyClass = 'port-login-page';
require __DIR__ . '/../includes/header.php';
?>
<div class="row justify-content-center port-login-row">
  <div class="col-12 col-sm-10 col-md-7 col-lg-5">
    <div class="card glass-card port-card port-login-card">
      <div class="card-body p-4 p-md-5">
        <div class="text-center mb-3">
          <span class="port-login-icon"><i class="bi bi-shield-lock"></i></span>
        </div>
        <h1 class="h4 text-center mb-1">會員登入</h1>
        <p class="text-center text-muted small mb-4">請使用系統帳號登入，以使用後台管理功能</p>
        <form method="post" action="<?= h(BASE_URL . '/public/login.php') ?>" autocomplete="on" data-once>
          <?= csrf_field() ?>
          <div class="mb-3">
            <label for="username" class="form-label">帳號</label>
            <input type="text" class="form-control" id="username" name="username" maxlength="64" required autofocus autocomplete="username">
          </div>
          <div class="mb-4">
            <label for="password" class="form-label">密碼</label>
            <input type="password" class="form-control" id="password" name="password" maxlength="255" required autocomplete="current-password">
          </div>
          <button type="submit" class="btn btn-port-primary w-100 py-2">登入</button>
        </form>
        <div class="text-center mt-3">
          <a href="<?= h(BASE_URL . '/public/index.php') ?>" class="small text-decoration-none">返回首頁</a>
        </div>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
