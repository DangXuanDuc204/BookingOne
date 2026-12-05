<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/refund-functions.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'hoan-tien.php');
    exit;
}

$db  = (new Database())->getConnection();
$uid = currentUserId();
$bid = (int)($_POST['booking_id'] ?? 0);

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    exit;
}

$res = createRefundRequest($db, $uid, $bid, $_POST);
if (!empty($res['success'])) {
    header('Location: ' . BASE_URL . 'hoan-tien.php?sent=1');
    exit;
}

$_SESSION['refund_flash_error'] = (string)($res['message'] ?? 'Không thể gửi yêu cầu hoàn tiền.');
header('Location: ' . BASE_URL . 'hoan-tien.php' . ($bid > 0 ? '?booking_id=' . $bid : ''));
exit;
