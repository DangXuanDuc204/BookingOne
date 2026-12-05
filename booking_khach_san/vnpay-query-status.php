<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/vnpay-functions.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$bookingId = (int)($_REQUEST['booking_id'] ?? 0);
$txnRef    = trim((string)($_REQUEST['txn_ref'] ?? ''));
$from      = trim((string)($_REQUEST['from'] ?? 'detail'));

$db = (new Database())->getConnection();
$st = $db->prepare('SELECT Ma_Dat_Phong, Ma_Nguoi_Dung FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
$st->execute([':id' => $bookingId]);
$dp = $st->fetch(PDO::FETCH_ASSOC);

if (!$dp) {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

$isOwner = canAccessOperations() || ((int)($dp['Ma_Nguoi_Dung'] ?? 0) === currentUserId());
if (!$isOwner) {
    http_response_code(403);
    echo 'Bạn không có quyền kiểm tra giao dịch cho đơn này.';
    exit;
}

$res = queryVnpayTransactionDr($db, $bookingId, $txnRef, (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
$msgParam = urlencode((string)($res['message'] ?? ''));

if ($from === 'success') {
    $stCode = !empty($res['ok']) ? 'confirmed' : 'pending_ipn';
    header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $bookingId . '&vnpay_status=' . $stCode . '&txn_ref=' . urlencode((string)($res['txn_ref'] ?? $txnRef)) . '&qdr_msg=' . $msgParam);
} else {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bookingId . '&qdr_msg=' . $msgParam);
}
exit;
