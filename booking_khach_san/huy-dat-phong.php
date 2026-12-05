<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking-ops-functions.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    exit;
}

$db   = (new Database())->getConnection();
$uid  = currentUserId();
$role = currentUserRole();
$bid  = (int)($_POST['booking_id'] ?? 0);
$lyDo = trim($_POST['ly_do'] ?? 'Khách hủy');

if ($bid <= 0) {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

$res = executeBookingCancellation($db, $uid, $role, $bid, $lyDo, false);
if (!empty($res['success'])) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&cancelled=1&refund=' . (float)($res['refund_amount'] ?? 0));
    exit;
}

if (($res['reason'] ?? '') === 'forbidden' || ($res['reason'] ?? '') === 'not_found') {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

$err = ($res['reason'] ?? '') === 'cannot_cancel' || ($res['reason'] ?? '') === 'already_cancelled' ? 'cannot_cancel' : 'cancel_failed';
header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&error=' . $err);
exit;
