<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php?redirect=' . urlencode(BASE_URL . 'admin/index.php'));
    exit;
}

if (!canManageInventory() && !canAccessOperations()) {
    http_response_code(403);
    echo 'Bạn không có quyền truy cập khu vực quản trị.';
    exit;
}

header('Location: ' . BASE_URL . 'admin/index.php');
exit;
