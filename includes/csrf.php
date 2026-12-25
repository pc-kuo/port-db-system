<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';

/**
 * 取得（或建立）Session CSRF Token。
 */
function csrf_token(): string
{
    start_session();

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * 輸出隱藏欄位 csrf_token。
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

/**
 * 驗證 CSRF Token；失敗直接輸出 HTTP 403 並結束程式。
 */
function verify_csrf(?string $token = null): void
{
    start_session();

    if ($token === null) {
        $posted = $_POST['csrf_token'] ?? '';
        $token = is_string($posted) ? $posted : '';
    }

    $expected = $_SESSION['csrf_token'] ?? '';

    if (!is_string($expected) || $expected === '' || $token === '' || !hash_equals($expected, $token)) {
        abort_403('CSRF 驗證失敗，表單已過期或來源不明，請重新整理頁面後再試。');
    }
}
