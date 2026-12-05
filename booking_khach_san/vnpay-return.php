<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
require_once __DIR__ . '/includes/mail-functions.php';

$db  = (new Database())->getConnection();
$res = inspectVnpayReturn($db, $_GET);

if (!empty($res['booking_id'])) {
    $bookingId = (int)$res['booking_id'];
    $pm        = 'vnpay_full';
    $stDp      = $db->prepare('SELECT Trang_Thai_Thanh_Toan, Chinh_Sach_Coc_Ap_Dung FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
    $stDp->execute([':id' => $bookingId]);
    $dpRow = $stDp->fetch(PDO::FETCH_ASSOC) ?: [];
    $paySt = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
    $csCoc = (string)($dpRow['Chinh_Sach_Coc_Ap_Dung'] ?? '');
    if (in_array($paySt, ['cho_xac_nhan_coc', 'dat_coc'], true) || in_array($csCoc, ['deposit_percent', 'deposit_fixed'], true)) {
        $pm = 'vnpay_deposit';
    }

    // [BC171] Khi Return URL báo 00 nhưng IPN chưa về (vd: localhost chưa có tunnel),
    // tự động gọi VNPAY QueryDR server-to-server chính thức — TUYỆT ĐỐI không tự xác nhận từ Return URL.
    if (($res['status'] ?? '') === 'pending_ipn' && (string)($res['code'] ?? '') === '00' && function_exists('queryVnpayTransactionDr')) {
        $qRes = queryVnpayTransactionDr(
            $db,
            $bookingId,
            (string)($res['txn_ref'] ?? ''),
            (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')
        );
        if (($qRes['status'] ?? '') === 'confirmed' && !empty($qRes['ok'])) {
            $res['status']           = 'confirmed';
            $res['reconcile_source'] = (string)($qRes['reconcile_source'] ?? 'vnpay_querydr_api');
            $stDp->execute([':id' => $bookingId]);
            $dpRow = $stDp->fetch(PDO::FETCH_ASSOC) ?: [];
            $paySt = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
            $csCoc = (string)($dpRow['Chinh_Sach_Coc_Ap_Dung'] ?? '');
            $pm    = (in_array($paySt, ['cho_xac_nhan_coc', 'dat_coc'], true) || in_array($csCoc, ['deposit_percent', 'deposit_fixed'], true))
                ? 'vnpay_deposit'
                : 'vnpay_full';
        } elseif (($qRes['status'] ?? '') === 'late_reconciliation_required') {
            $res['status'] = 'late_reconciliation_required';
        }
        // Trường hợp QueryDR thất bại hoặc trả mã khác 00: giữ nguyên pending_ipn an toàn.
    }

    if (($res['status'] ?? '') === 'confirmed' && (string)($res['code'] ?? '') === '00' && in_array($paySt, ['dat_coc', 'da_thanh_toan'], true) && function_exists('sendBookingConfirmationEmail')) {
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
    <i class="fa-solid fa-shield-exclamation" style="font-size:44px;color:#dc2626;margin-bottom:14px;display:block;"></i>
    <h2 style="margin:0 0 10px;color:#0f172a;">Không thể xác minh phản hồi VNPay</h2>
    <p style="color:#475569;margin-bottom:22px;line-height:1.55;">
      Chữ ký bảo mật (HMAC-SHA512) không hợp lệ hoặc không tìm thấy mã giao dịch tương ứng trên hệ thống. Trạng thái đơn đặt phòng không thay đổi.
    </p>
    <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="btn btn-primary">Xem đơn đặt phòng của tôi</a>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
