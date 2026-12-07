<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
if (is_file(__DIR__ . '/includes/booking-hold-functions.php')) {
    require_once __DIR__ . '/includes/booking-hold-functions.php';
}
require_once __DIR__ . '/includes/data-scope-functions.php';
require_once __DIR__ . '/includes/booking-ops-functions.php';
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

$tzVnNow = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('c');
try {
    $ipnLogDir = dirname(__DIR__) . '/storage_secure_config';
    if (is_dir($ipnLogDir)) {
        // [BC178 VNP-GAP-04] Mask vnp_TxnRef, vnp_TransactionNo & client IP per 09_SECRET_ROTATION_AND_LOG_REDACTION.md Sec 3.1
        $rawIpnTxnRef = (string)($_GET['vnp_TxnRef'] ?? '');
        $rawIpnTxnNo  = (string)($_GET['vnp_TransactionNo'] ?? '');
        $maskedIpnRef = function_exists('boMaskHoldPii') ? boMaskHoldPii($rawIpnTxnRef, 'txn_ref') : '***';
        $maskedIpnTno = $rawIpnTxnNo !== '' ? (function_exists('boMaskHoldPii') ? boMaskHoldPii($rawIpnTxnNo, 'trans_no') : '****') : '';
        $maskedIpnIp  = function_exists('boMaskVnpayClientIpForLog') ? boMaskVnpayClientIpForLog((string)($_SERVER['REMOTE_ADDR'] ?? '')) : 'masked';
        $logLine = json_encode([
            'ts'                       => $tzVnNow,
            'ip_masked'                => $maskedIpnIp,
            'txn_ref_masked'           => $maskedIpnRef,
            'response_code'            => (string)($_GET['vnp_ResponseCode'] ?? ''),
            'txn_status'               => (string)($_GET['vnp_TransactionStatus'] ?? ''),
            'txn_no_masked'            => $maskedIpnTno,
            'pay_date'                 => (string)($_GET['vnp_PayDate'] ?? ''),
            'amount'                   => (string)($_GET['vnp_Amount'] ?? ''),
            'rsp_code'                 => (string)($res['RspCode'] ?? ''),
            'late_callback_guarded'    => !empty($res['late_callback_guarded']),
            'reconciliation_required'  => !empty($res['reconciliation_required']),
            'message'                  => (string)($res['Message'] ?? ''),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        @file_put_contents($ipnLogDir . '/vnpay_ipn_requests.log', $logLine, FILE_APPEND | LOCK_EX);
    }
} catch (Throwable $logErr) {
    // Do not break IPN JSON response
}

$isLateGuarded = !empty($res['late_callback_guarded']) || !empty($res['reconciliation_required']);
$bid           = !empty($res['booking_id']) ? (int)$res['booking_id'] : 0;
$vnpCfg        = getVnpayConfig();
$vnpEnvSt      = getVnpayEnvironmentStatus($vnpCfg);

if (($res['RspCode'] ?? '') === '00' && $bid > 0 && !empty($res['txn_ref'])) {
    // [BC164] Guarantee canonical non-NULL provenance & commercial guard on IPN-confirmed THANHTOAN & DATPHONG
    if (function_exists('boEnsureVnpayRecordProvenance')) {
        try {
            boEnsureVnpayRecordProvenance($db, $bid, (string)$res['txn_ref'], [
                'payment_gateway' => 'vnpay',
                'channel'         => 'vnpay_ipn',
                'vnpay_config'    => $vnpCfg,
            ]);
        } catch (Throwable $provErr) {
            error_log('[BC164] vnpay-ipn provenance sync failed: ' . $provErr->getMessage());
        }
    }

    // [BC173 VNP-BC173-03] Tạo cảnh báo/thông báo trong ứng dụng nhanh (DB-only, <5ms) cho IPN thành công & ngoại lệ Criterion 9
    if ((string)($_GET['vnp_ResponseCode'] ?? '') === '00' && function_exists('boEmitInAppBookingAlert')) {
        try {
            $alertHid  = (int)($res['hotel_id'] ?? 0);
            $alertUid  = !empty($res['user_id']) ? (int)$res['user_id'] : null;
            $alertCode = (string)($res['booking_code'] ?? ('#' . $bid));
            $alertAmt  = (float)($res['amount'] ?? 0.0);
            if ($isLateGuarded) {
                boEmitInAppBookingAlert(
                    $db,
                    $bid,
                    $alertHid,
                    $alertUid,
                    'Cảnh báo VNPAY IPN đến muộn sau khi hết hạn giữ chỗ',
                    'Giao dịch VNPAY (' . number_format($alertAmt, 0, ',', '.') . ' ₫) cho đơn ' . $alertCode . ' đến sau khi đơn đã hủy quá hạn giữ chỗ — cần đối soát hoàn tiền thủ công.',
                    'vnpay_ipn_late_reconciliation_alert',
                    'operator',
                    null
                );
            } else {
                $payStRes = (string)($res['pay_status'] ?? '');
                $payLabel = ($payStRes === 'da_thanh_toan') ? 'thanh toán đầy đủ' : 'đặt cọc';
                boEmitInAppBookingAlert(
                    $db,
                    $bid,
                    $alertHid,
                    $alertUid,
                    'Xác nhận ' . $payLabel . ' qua VNPAY thành công',
                    'Đơn ' . $alertCode . ' đã ghi nhận ' . number_format($alertAmt, 0, ',', '.') . ' ₫ qua cổng VNPAY (xác thực server-to-server).',
                    'vnpay_ipn_payment_confirmed',
                    'operator',
                    null
                );
            }
        } catch (Throwable $notifErr) {
            error_log('[BC173] vnpay-ipn in-app alert failed: ' . $notifErr->getMessage());
        }
    }
}

// [BC173 VNP-BC173-03] Phản hồi JSON RspCode='00' NGAY LẬP TỨC cho VNPAY trước khi chạy SMTP để không bao giờ block 8s!
$jsonBody = json_encode([
    'RspCode' => $res['RspCode'] ?? '99',
    'Message' => $res['Message'] ?? 'Unknown error',
]);
if (!is_string($jsonBody)) {
    $jsonBody = '{"RspCode":"99","Message":"Unknown error"}';
}

$shouldSendEmailAfterFlush = false;
$emailTypeToSend           = '';
if (!$isLateGuarded && ($res['RspCode'] ?? '') === '00' && (string)($_GET['vnp_ResponseCode'] ?? '') === '00' && $bid > 0) {
    try {
        $stDp = $db->prepare("SELECT Trang_Thai_Thanh_Toan, COALESCE(Moi_Truong_Du_Lieu, '') AS Moi_Truong_Du_Lieu FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1");
        $stDp->execute([':id' => $bid]);
        $dpRow = $stDp->fetch(PDO::FETCH_ASSOC);
        $paySt = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
        $dpEnv = strtolower(trim((string)($dpRow['Moi_Truong_Du_Lieu'] ?? '')));
        $isNonLiveEnv = !empty($vnpEnvSt['is_sandbox'])
            || in_array($dpEnv, ['test', 'staging', 'simulation', 'sandbox', 'historical_demo', 'demo', 'seed'], true);
        if (!$isNonLiveEnv && in_array($paySt, ['dat_coc', 'da_thanh_toan'], true)) {
            $shouldSendEmailAfterFlush = true;
            $emailTypeToSend = ($paySt === 'da_thanh_toan') ? 'payment_full' : 'payment_deposit';
        }
    } catch (Throwable $checkErr) {
        $shouldSendEmailAfterFlush = false;
    }
}

if (!headers_sent()) {
    header('Connection: close');
    header('Content-Length: ' . strlen($jsonBody));
}
echo $jsonBody;

if (function_exists('fastcgi_finish_request')) {
    @fastcgi_finish_request();
} else {
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
}

if ($shouldSendEmailAfterFlush && $emailTypeToSend !== '' && function_exists('sendBookingConfirmationEmail')) {
    @ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(8);
    }
    try {
        sendBookingConfirmationEmail($db, $bid, $emailTypeToSend, (string)($res['txn_ref'] ?? ''));
    } catch (Throwable $mailErr) {
        error_log('[BC173] vnpay-ipn post-flush email error: ' . $mailErr->getMessage());
    }
}
exit;
