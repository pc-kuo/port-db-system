<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

// 登出僅接受 POST；GET 直接導回首頁
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('public/index.php');
}

start_session();
verify_csrf();
logout_user();

start_session();
set_flash('info', '您已成功登出系統。');
redirect('public/index.php');
