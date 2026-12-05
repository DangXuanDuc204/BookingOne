<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if (!canManageInventory() && !canAccessOperations()) {
    http_response_code(403);
    echo 'Bạn không có quyền truy cập đường dẫn quản trị này.';
    exit;
}

header('Location: ' . BASE_URL . 'dang-xuat.php');
exit;
