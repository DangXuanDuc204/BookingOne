<?php
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden - Direct access to internal include file is not allowed.';
    exit;
}

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();
if (!canManageInventory() && !canAccessOperations()) {
    renderBookingOne403Page('Bạn không có quyền truy cập khu vực quản trị BookingOne.');
}
