<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
require_once __DIR__ . '/includes/data-scope-functions.php';
require_once __DIR__ . '/includes/mail-functions.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $db = (new Database())->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Database unavailable');
    }
    $res = processVnpayIpn($db, $_GET);
} catch (Throwable $e) {
    echo json_encode([
        'RspCode' => '99',
        'Message' => 'Unknown error',
    ]);
    exit;
}

try {
    $ipnLogDir = dirname(__DIR__) . '/storage_secure_config';
    if (is_dir($ipnLogDir)) {
        $logLine = json_encode([
            'ts' => date('c'),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            'txn_ref' => (string)($_GET['vnp_TxnRef'] ?? ''),
            'response_code' => (string)($_GET['vnp_ResponseCode'] ?? ''),
            'txn_status' => (string)($_GET['vnp_TransactionStatus'] ?? ''),
            'txn_no' => (string)($_GET['vnp_TransactionNo'] ?? ''),
            'amount' => (string)($_GET['vnp_Amount'] ?? ''),
            'rsp_code' => (string)($res['RspCode'] ?? ''),
            'message' => (string)($res['Message'] ?? ''),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        @file_put_contents($ipnLogDir . '/vnpay_ipn_requests.log', $logLine, FILE_APPEND | LOCK_EX);
    }
} catch (Throwable $logErr) {
    // Do not break IPN JSON response
}

if (($res['RspCode'] ?? '') === '00' && !empty($res['booking_id']) && !empty($res['txn_ref'])) {
    // [BC164] Guarantee canonical non-NULL provenance & commercial guard on IPN-confirmed THANHTOAN & DATPHONG
    if (function_exists('boEnsureVnpayRecordProvenance')) {
        try {
            boEnsureVnpayRecordProvenance($db, (int)$res['booking_id'], (string)$res['txn_ref'], [
                'payment_gateway' => 'vnpay',
                'channel'         => 'vnpay_ipn',
                'vnpay_config'    => getVnpayConfig(),
            ]);
        } catch (Throwable $provErr) {
            error_log('[BC164] vnpay-ipn provenance sync failed: ' . $provErr->getMessage());
        }
    }
}

if (($res['RspCode'] ?? '') === '00' && (string)($_GET['vnp_ResponseCode'] ?? '') === '00' && !empty($res['booking_id'])) {
    try {
        $bid = (int)$res['booking_id'];
        $stDp = $db->prepare('SELECT Trang_Thai_Thanh_Toan, COALESCE(Moi_Truong_Du_Lieu, \'\') AS Moi_Truong_Du_Lieu FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stDp->execute([':id' => $bid]);
        $dpRow = $stDp->fetch(PDO::FETCH_ASSOC);
        $paySt = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
        $dpEnv = strtolower((string)($dpRow['Moi_Truong_Du_Lieu'] ?? ''));
        if (!in_array($dpEnv, ['test', 'staging', 'simulation', 'sandbox', 'historical_demo', 'demo', 'seed'], true) && in_array($paySt, ['dat_coc', 'da_thanh_toan'], true)) {
            $emailType = ($paySt === 'da_thanh_toan') ? 'payment_full' : 'payment_deposit';
            sendBookingConfirmationEmail($db, $bid, $emailType, (string)($res['txn_ref'] ?? ''));
        }
    } catch (Throwable $mailErr) {
        // Không làm ảnh hưởng phản hồi JSON của IPN
    }
}

echo json_encode([
    'RspCode' => $res['RspCode'] ?? '99',
    'Message' => $res['Message'] ?? 'Unknown error',
]);
exit;
