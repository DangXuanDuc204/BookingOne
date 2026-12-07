<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
if (is_file(__DIR__ . '/includes/booking-hold-functions.php')) {
    require_once __DIR__ . '/includes/booking-hold-functions.php';
}
if (is_file(__DIR__ . '/includes/data-scope-functions.php')) {
    require_once __DIR__ . '/includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/includes/booking-ops-functions.php';
}
require_once __DIR__ . '/includes/mail-functions.php';

$db       = (new Database())->getConnection();
$vnpCfg   = getVnpayConfig();
$vnpEnvSt = getVnpayEnvironmentStatus($vnpCfg);
$res      = inspectVnpayReturn($db, $_GET, $vnpCfg);

if (!empty($res['booking_id'])) {
    $bookingId = (int)$res['booking_id'];
    $pm        = 'vnpay_full';
    $stDp      = $db->prepare("
        SELECT Ma_Don_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung, Trang_Thai_Thanh_Toan,
               Chinh_Sach_Coc_Ap_Dung, COALESCE(Moi_Truong_Du_Lieu, '') AS Moi_Truong_Du_Lieu
        FROM   DATPHONG
        WHERE  Ma_Dat_Phong = :id
        LIMIT  1
    ");
    $stDp->execute([':id' => $bookingId]);
    $dpRow = $stDp->fetch(PDO::FETCH_ASSOC) ?: [];
    $paySt = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
    $csCoc = (string)($dpRow['Chinh_Sach_Coc_Ap_Dung'] ?? '');
    $dpEnv = strtolower(trim((string)($dpRow['Moi_Truong_Du_Lieu'] ?? '')));
    if (in_array($paySt, ['cho_xac_nhan_coc', 'dat_coc'], true) || in_array($csCoc, ['deposit_percent', 'deposit_fixed'], true)) {
        $pm = 'vnpay_deposit';
    }

    // [BC171 + BC173 VNP-BC173-04] Khi Return URL báo 00 nhưng IPN chưa về (vd: localhost chưa có tunnel),
    // tự động gọi VNPAY QueryDR server-to-server chính thức — TUYỆT ĐỐI không tự xác nhận từ Return URL.
    $confirmedViaQueryDr = false;
    if (($res['status'] ?? '') === 'pending_ipn' && (string)($res['code'] ?? '') === '00' && function_exists('queryVnpayTransactionDr')) {
        $qRes = queryVnpayTransactionDr(
            $db,
            $bookingId,
            (string)($res['txn_ref'] ?? ''),
            (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
            $vnpCfg
        );
        if (($qRes['status'] ?? '') === 'confirmed' && !empty($qRes['ok'])) {
            $confirmedViaQueryDr     = true;
            $res['status']           = 'confirmed';
            $res['reconcile_source'] = (string)($qRes['reconcile_source'] ?? 'vnpay_querydr_api');

            // [BC173 VNP-BC173-04] Đồng bộ provenance chuẩn hóa (giống vnpay-ipn.php) sau khi QueryDR xác nhận thành công
            if (function_exists('boEnsureVnpayRecordProvenance')) {
                try {
                    boEnsureVnpayRecordProvenance($db, $bookingId, (string)($res['txn_ref'] ?? ''), [
                        'payment_gateway' => 'vnpay',
                        'channel'         => 'vnpay_return_querydr',
                        'vnpay_config'    => $vnpCfg,
                    ]);
                } catch (Throwable $provErr) {
                    error_log('[BC173] vnpay-return provenance sync failed: ' . $provErr->getMessage());
                }
            }

            $stDp->execute([':id' => $bookingId]);
            $dpRow = $stDp->fetch(PDO::FETCH_ASSOC) ?: [];
            $paySt = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
            $csCoc = (string)($dpRow['Chinh_Sach_Coc_Ap_Dung'] ?? '');
            $dpEnv = strtolower(trim((string)($dpRow['Moi_Truong_Du_Lieu'] ?? '')));
            $pm    = (in_array($paySt, ['cho_xac_nhan_coc', 'dat_coc'], true) || in_array($csCoc, ['deposit_percent', 'deposit_fixed'], true))
                ? 'vnpay_deposit'
                : 'vnpay_full';

            if (function_exists('boEmitInAppBookingAlert')) {
                try {
                    boEmitInAppBookingAlert(
                        $db,
                        $bookingId,
                        (int)($dpRow['Ma_Khach_San'] ?? 0),
                        !empty($dpRow['Ma_Nguoi_Dung']) ? (int)$dpRow['Ma_Nguoi_Dung'] : null,
                        'Xác nhận thanh toán VNPAY thành công',
                        'Đơn ' . (string)($dpRow['Ma_Don_Dat_Phong'] ?? ('#' . $bookingId)) . ' đã được xác thực thanh toán server-to-server qua VNPAY QueryDR.',
                        'vnpay_return_querydr_confirmed',
                        'operator',
                        null
                    );
                } catch (Throwable $alertErr) {
                }
            }
        } elseif (($qRes['status'] ?? '') === 'late_reconciliation_required') {
            $res['status'] = 'late_reconciliation_required';
        }
        // Trường hợp QueryDR thất bại hoặc trả mã khác 00: giữ nguyên pending_ipn an toàn.
    }

    // [BC173 VNP-BC173-04 + BC178 VNP-GAP-04] Ghi nhật ký provenance Return URL ngoài webroot (mask txn_ref & client IP; 0 secret/PII)
    try {
        $retLogDir = dirname(__DIR__) . '/storage_secure_config';
        if (is_dir($retLogDir)) {
            $rawRetRef    = (string)($res['txn_ref'] ?? '');
            $maskedRetRef = function_exists('boMaskHoldPii') ? boMaskHoldPii($rawRetRef, 'txn_ref') : '***';
            $maskedRetIp  = function_exists('boMaskVnpayClientIpForLog') ? boMaskVnpayClientIpForLog((string)($_SERVER['REMOTE_ADDR'] ?? '')) : 'masked';
            $retLine = json_encode([
                'ts'                     => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('c'),
                'booking_id'             => $bookingId,
                'ip_masked'              => $maskedRetIp,
                'txn_ref_masked'         => $maskedRetRef,
                'vnp_response_code'      => (string)($res['code'] ?? ''),
                'status'                 => (string)($res['status'] ?? ''),
                'reconcile_source'       => (string)($res['reconcile_source'] ?? ($confirmedViaQueryDr ? 'vnpay_querydr_api' : 'return_inspect')),
                'env_mode'               => (string)($vnpEnvSt['mode'] ?? 'SANDBOX'),
                'dp_env'                 => $dpEnv,
            ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
            @file_put_contents($retLogDir . '/vnpay_return_requests.log', $retLine, FILE_APPEND | LOCK_EX);
        }
    } catch (Throwable $retLogErr) {
    }

    // [BC173 VNP-BC173-04] Chốt chặn KHÔNG gửi email thương mại thật cho giao dịch Sandbox / test / staging / demo!
    $isSandboxOrNonLive = !empty($vnpEnvSt['is_sandbox'])
        || in_array($dpEnv, ['test', 'staging', 'simulation', 'sandbox', 'historical_demo', 'demo', 'seed'], true);
    if (
        !$isSandboxOrNonLive
        && ($res['status'] ?? '') === 'confirmed'
        && (string)($res['code'] ?? '') === '00'
        && in_array($paySt, ['dat_coc', 'da_thanh_toan'], true)
        && function_exists('sendBookingConfirmationEmail')
    ) {
        try {
            $emailType = ($paySt === 'da_thanh_toan') ? 'payment_full' : 'payment_deposit';
            sendBookingConfirmationEmail($db, $bookingId, $emailType, (string)($res['txn_ref'] ?? ''));
        } catch (Throwable $e) {
            // Không làm lỗi luồng đặt phòng/thanh toán nếu gửi email thất bại
        }
    }

    $redirectUrl = BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $bookingId
        . '&pm=' . urlencode($pm)
        . '&vnpay_status=' . urlencode((string)$res['status'])
        . '&vnpay_code=' . urlencode((string)($res['code'] ?? ''))
        . '&txn_ref=' . urlencode((string)($res['txn_ref'] ?? ''));
    if (!empty($res['reconcile_source'])) {
        $redirectUrl .= '&reconcile_source=' . urlencode((string)$res['reconcile_source']);
    }
    header('Location: ' . $redirectUrl);
    exit;
}

http_response_code(400);
$pageTitle = 'Kết quả thanh toán VNPay – ' . SITE_NAME;
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/navbar.php';
?>
<div style="min-height:60vh;display:flex;align-items:center;justify-content:center;background:#f6f8fb;padding:24px;">
  <div style="background:#fff;padding:36px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.08);max-width:500px;text-align:center;">
    <i class="fa-solid fa-triangle-exclamation" style="font-size:44px;color:var(--bo-danger,#B91C1C);margin-bottom:14px;display:block;" aria-hidden="true"></i>
    <h2 style="margin:0 0 10px;color:#0f172a;">Không thể xác minh phản hồi VNPay</h2>
    <p style="color:#475569;margin-bottom:22px;line-height:1.55;">
      Chữ ký bảo mật (HMAC-SHA512) không hợp lệ hoặc không tìm thấy mã giao dịch tương ứng trên hệ thống. Trạng thái đơn đặt phòng không thay đổi.
    </p>
    <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="btn btn-primary">Xem đơn đặt phòng của tôi</a>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
