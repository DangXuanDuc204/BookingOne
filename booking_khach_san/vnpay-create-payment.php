<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
require_once __DIR__ . '/includes/data-scope-functions.php';

$bookingId = (int)($_REQUEST['booking_id'] ?? 0);
$payType   = trim((string)($_REQUEST['pay_type'] ?? 'full'));
if (!in_array($payType, ['deposit', 'full'], true)) {
    $payType = 'full';
}
$from = trim((string)($_REQUEST['from'] ?? ''));

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if (!canExecuteVnpaySandboxPayment(currentUserId(), currentUserRole(), currentUserEmail())) {
    http_response_code(403);
    echo 'Giai đoạn VNPay Sandbox (VNPAY LIVE = OFF): Tài khoản chưa được cấp quyền khởi tạo giao dịch Sandbox trên môi trường hiện tại.';
    exit;
}

$db = (new Database())->getConnection();
$st = $db->prepare('SELECT Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung, Moi_Truong_Du_Lieu, Nguon_Du_Lieu_Giao_Dich, Trang_Thai_Xac_Minh_Du_Lieu FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
$st->execute([':id' => $bookingId]);
$dp = $st->fetch(PDO::FETCH_ASSOC);

if (!$dp) {
    header('Location: ' . BASE_URL . 'index.php');
    exit;
}

$ownerId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
$isOwner = canAccessOperations() || ($ownerId > 0 && $ownerId === currentUserId());

if (!$isOwner) {
    http_response_code(403);
    echo 'Bạn không có quyền khởi tạo thanh toán cho đơn đặt phòng này.';
    exit;
}

$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
$res      = createVnpayTransactionAndUrl($db, $bookingId, $payType, $clientIp);

if (!empty($res['ok'])) {
    // [BC164] Enforce canonical non-NULL provenance on the newly created VNPAY THANHTOAN (and untagged parent DATPHONG)
    if (!empty($res['txn_ref']) && function_exists('boEnsureVnpayRecordProvenance')) {
        try {
            boEnsureVnpayRecordProvenance($db, $bookingId, (string)$res['txn_ref'], [
                'hotel_id'        => (int)($dp['Ma_Khach_San'] ?? 0),
                'payment_method'  => ($payType === 'deposit') ? 'vnpay_deposit' : 'vnpay_full',
                'payment_gateway' => 'vnpay',
                'channel'         => 'vnpay_create',
                'vnpay_config'    => getVnpayConfig(),
                'force_tx_tag'    => true,
            ]);
        } catch (Throwable $provErr) {
            error_log('[BC164] vnpay-create-payment provenance sync failed: ' . $provErr->getMessage());
        }
    }
    header('Location: ' . $res['payment_url']);
    exit;
}

$pmParam = ($payType === 'deposit') ? 'vnpay_deposit' : 'vnpay_full';
$errCode = urlencode((string)($res['reason'] ?? 'vnpay_error'));
if ($from === 'detail' && isLoggedIn()) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bookingId . '&vnpay_error=' . $errCode);
} else {
    header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $bookingId . '&pm=' . urlencode($pmParam) . '&vnpay_error=' . $errCode);
}
exit;
