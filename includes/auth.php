<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/db.php';

/**
 * 安全啟動 Session（httponly / SameSite=Lax / strict mode）。
 */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (headers_sent()) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => BASE_URL . '/',
        'domain' => '',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_name('PORTDB_SESSID');
    session_start();
}

/**
 * 驗證帳密並登入；成功回傳 true。
 * 任何失敗皆不區分帳號是否存在。
 */
function attempt_login(PDO $pdo, string $username, string $password): bool
{
    $username = trim($username);
    if ($username === '' || $password === '') {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT id, username, password_hash, display_name, role, is_active
           FROM users
          WHERE username = :username
          LIMIT 1'
    );
    $stmt->execute([':username' => $username]);
    $user = $stmt->fetch();

    // 固定 dummy hash，用於帳號不存在時仍執行 password_verify，降低時序差異
    $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    if ($user === false) {
        password_verify($password, $dummyHash);
        return false;
    }

    if ((int) $user['is_active'] !== 1) {
        password_verify($password, $dummyHash);
        return false;
    }

    if (!password_verify($password, (string) $user['password_hash'])) {
        return false;
    }

    start_session();
    session_regenerate_id(true);

    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'username' => (string) $user['username'],
        'display_name' => (string) $user['display_name'],
        'role' => (string) $user['role'],
    ];
    $_SESSION['login_at'] = time();
    // 登入後輪替 CSRF token
    unset($_SESSION['csrf_token']);

    return true;
}

/**
 * 登出：清除 Session 資料、Session Cookie 並銷毀 Session。
 */
function logout_user(): void
{
    start_session();

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => (bool) $params['secure'],
            'httponly' => (bool) $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
    unset($_COOKIE[session_name()]);
}

/**
 * 取得目前登入者；未登入回傳 null。
 *
 * @return array{id:int, username:string, display_name:string, role:string}|null
 */
function current_user(): ?array
{
    start_session();
    $user = $_SESSION['user'] ?? null;
    return is_array($user) ? $user : null;
}

/**
 * 要求登入，否則導向登入頁。
 *
 * @return array{id:int, username:string, display_name:string, role:string}
 */
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['flashes'][] = ['type' => 'warning', 'message' => '請先登入後再存取該頁面。'];
        }
        header('Location: ' . BASE_URL . '/public/login.php', true, 302);
        exit;
    }
    return $user;
}

/**
 * 要求登入且具備指定角色（ADMIN / OPERATOR / VIEWER），否則回傳 HTTP 403。
 *
 * @param array<int, string> $roles
 * @return array{id:int, username:string, display_name:string, role:string}
 */
function require_role(array $roles): array
{
    $user = require_login();
    $allowed = array_map(static fn (mixed $role): string => strtoupper((string) $role), $roles);
    $currentRole = strtoupper((string) ($user['role'] ?? ''));

    if (!in_array($currentRole, $allowed, true)) {
        abort_403('您的帳號角色無權存取此頁面。');
    }

    return $user;
}

/**
 * 輸出 HTTP 403 繁體中文頁面並結束程式。
 */
function abort_403(string $message = '您無權存取此頁面。'): never
{
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }

    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $homeUrl = htmlspecialchars(BASE_URL . '/public/index.php', ENT_QUOTES, 'UTF-8');
    $siteName = htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8');

    echo <<<HTML
<!doctype html>
<html lang="zh-Hant-TW">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>403 存取被拒 | {$siteName}</title>
<style>
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b2545;color:#e8eef7;font-family:"Noto Sans TC","Microsoft JhengHei",system-ui,-apple-system,sans-serif}
.port-403{max-width:520px;margin:24px;padding:36px 32px;background:#13315c;border:1px solid #2a4d7a;border-radius:16px;box-shadow:0 18px 40px rgba(0,0,0,.35);text-align:center}
.port-403-code{font-size:64px;font-weight:800;letter-spacing:4px;margin:0;color:#f4c95d;line-height:1.1}
.port-403 h1{font-size:22px;margin:10px 0 12px}
.port-403 p.port-403-msg{margin:0 0 24px;line-height:1.7;color:#c7d5e8}
.port-403 a{display:inline-block;padding:10px 22px;border-radius:8px;background:#f4c95d;color:#0b2545;font-weight:700;text-decoration:none}
.port-403 a:hover{background:#ffd97a}
</style>
</head>
<body>
<div class="port-403">
<p class="port-403-code">403</p>
<h1>存取被拒</h1>
<p class="port-403-msg">{$safeMessage}</p>
<a href="{$homeUrl}">返回首頁</a>
</div>
</body>
</html>
HTML;
    exit;
}
