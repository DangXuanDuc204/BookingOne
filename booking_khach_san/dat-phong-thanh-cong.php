<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/hotel-management-functions.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
require_once __DIR__ . '/includes/deposit-policy-functions.php';
if (is_file(__DIR__ . '/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/includes/booking-ops-functions.php';
}
$db = (new Database())->getConnection();

$bookingId     = (int)($_GET['booking_id'] ?? 0);
$rawPm         = trim((string)($_GET['pm'] ?? ''));
$validPm       = ['pay_at_hotel', 'vnpay_deposit', 'vnpay_full'];
$paymentMethod = '';
if (in_array($rawPm, $validPm, true)) {
    $paymentMethod = $rawPm;
} elseif ($rawPm === 'deposit') {
    $paymentMethod = 'vnpay_deposit';
} elseif ($rawPm === 'full_payment') {
    $paymentMethod = 'vnpay_full';
}
$vnpayStatus = trim((string)($_GET['vnpay_status'] ?? ''));
$vnpayError  = trim((string)($_GET['vnpay_error'] ?? ''));
$vnpayTxnRef = trim((string)($_GET['txn_ref'] ?? ''));
$receiptTokenIn = trim((string)($_GET['receipt_token'] ?? ''));

// [BC172 SEC-P0-01] Strict authorization gate BEFORE loading or rendering ANY booking PII/totals.
// Allowed ONLY for:
//   (a) Logged-in customer owning DATPHONG.Ma_Nguoi_Dung
//   (b) Logged-in staff (admin/operator, or hotel_admin verified via userCanManageHotel())
//   (c) Valid session receipt proof ($_SESSION['bo_recent_booking_ids'][$bookingId] or fresh checkout $_SESSION['last_booking_id'])
//       or valid HMAC receipt token bound to Ma_Dat_Phong & Ma_Don_Dat_Phong.
$isLogged = isLoggedIn();
$curUid   = $isLogged ? currentUserId() : 0;
$curRole  = $isLogged ? currentUserRole() : '';

if ($bookingId <= 0) {
    if (!$isLogged) {
        renderBookingOne403Page('Bạn không có quyền truy cập trang xác nhận đặt phòng này. Vui lòng đăng nhập để xem đơn đặt phòng của bạn.');
    }
    $authRow = null;
} else {
    $stAuth = $db->prepare('SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Nguoi_Dung, Ma_Khach_San FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
    $stAuth->execute([':id' => $bookingId]);
    $authRow = $stAuth->fetch(PDO::FETCH_ASSOC) ?: null;

    $authorized = false;
    if ($authRow) {
        $ownerId = (int)($authRow['Ma_Nguoi_Dung'] ?? 0);
        $hotelId = (int)($authRow['Ma_Khach_San'] ?? 0);

        // (a) Logged-in booking owner
        if ($isLogged && $ownerId > 0 && $ownerId === $curUid) {
            $authorized = true;
        }
        // (b) Authorized staff (admin, operator, or assigned hotel_admin)
        if (!$authorized && $isLogged) {
            if (isAdmin() || isOperator()) {
                $authorized = true;
            } elseif (isHotelAdmin() && $hotelId > 0) {
                $perm = userCanManageHotel($db, $curUid, $curRole, $hotelId);
                if (!empty($perm['allowed'])) {
                    $authorized = true;
                }
            }
        }
        // (c) Valid session receipt proof (recent VNPAY Return / fresh checkout in this session)
        if (!$authorized && function_exists('boHasValidSessionBookingReceipt') && boHasValidSessionBookingReceipt($bookingId)) {
            $authorized = true;
        }
        if (!$authorized && isset($_SESSION['last_booking_id']) && (int)$_SESSION['last_booking_id'] === $bookingId) {
            $authorized = true;
            if (function_exists('boGrantSessionBookingReceipt')) {
                boGrantSessionBookingReceipt($bookingId);
            }
        }
        // (c2) Valid HMAC receipt token matched to Ma_Dat_Phong & Ma_Don_Dat_Phong
        if (!$authorized && $receiptTokenIn !== '' && function_exists('boComputeBookingReceiptToken')) {
            $expectedTok = boComputeBookingReceiptToken($bookingId, (string)($authRow['Ma_Don_Dat_Phong'] ?? ''));
            if ($expectedTok !== '' && hash_equals($expectedTok, strtolower($receiptTokenIn))) {
                $authorized = true;
                if (function_exists('boGrantSessionBookingReceipt')) {
                    boGrantSessionBookingReceipt($bookingId);
                }
            }
        }
    } elseif ($isLogged && (isAdmin() || isOperator())) {
        // Logged-in staff looking up a nonexistent ID sees clean not-found card
        $authorized = true;
    }

    if (!$authorized) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'booking_receipt_idor_blocked', 'warning', $curUid > 0 ? $curUid : null, $curRole !== '' ? $curRole : 'guest', 'Blocked unauthorized access to dat-phong-thanh-cong.php for booking_id=' . $bookingId);
        }
        renderBookingOne403Page('Bạn không có quyền xem thông tin đơn đặt phòng này. Vui lòng đăng nhập bằng tài khoản đã đặt phòng để xem chi tiết.');
    }
}

$datPhong = null;
if ($bookingId > 0 && $authRow) {
    $stmt = $db->prepare("
        SELECT dp.*,
               k.Ten_Khach_San, k.Dia_Chi, k.So_Sao,
               tt.Ten_Tinh_Thanh
        FROM   DATPHONG dp
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = dp.Ma_Khach_San
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE  dp.Ma_Dat_Phong = :id
        LIMIT  1
    ");
    $stmt->execute([':id' => $bookingId]);
    $datPhong = $stmt->fetch();
}

// Consume one-time QueryDR flash message from session (never reflect arbitrary $_GET['qdr_msg'])
$qdrFlashMsg = '';
if ($bookingId > 0 && !empty($_SESSION['bo_qdr_flash'][$bookingId]) && is_string($_SESSION['bo_qdr_flash'][$bookingId])) {
    $qdrFlashMsg = (string)$_SESSION['bo_qdr_flash'][$bookingId];
    unset($_SESSION['bo_qdr_flash'][$bookingId]);
}

// Chi tiết phòng (đa loại phòng — sắp xếp cố định theo Ma_Loai_Phong ASC)
$chiTietPhong = [];
$tongSoPhongDat = 0;
if ($datPhong) {
    $stmtP = $db->prepare("
        SELECT dpp.*, lp.Ten_Loai_Phong, lp.Loai_Giuong
        FROM   DATPHONG_PHONG dpp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
        WHERE  dpp.Ma_Dat_Phong = :id
        ORDER  BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
    ");
    $stmtP->execute([':id' => $bookingId]);
    $chiTietPhong = $stmtP->fetchAll(PDO::FETCH_ASSOC);
    foreach ($chiTietPhong as $_ctp) {
        $tongSoPhongDat += max(1, (int)($_ctp['So_Luong_Phong'] ?? 1));
    }
}

// Chi phí phát sinh tại khách sạn (tách biệt khỏi DATPHONG.Tong_Tien & HOA_HONG_DON)
$incidentalSummary = ($datPhong && function_exists('boGetBookingIncidentalCharges'))
    ? boGetBookingIncidentalCharges($db, $bookingId)
    : ['items' => [], 'count' => 0, 'total' => 0.0, 'gross_total' => 0.0, 'paid_at_desk' => 0.0, 'unpaid' => 0.0, 'waived' => 0.0];

// Lịch sử điểm thưởng liên quan đến đơn (nếu có)
$loyaltyRedeemedPts = (int)($datPhong['Diem_Thuong_Su_Dung'] ?? 0);
$loyaltyDiscountAmt = round(max(0.0, (float)($datPhong['So_Tien_Giam_Diem'] ?? 0)), 2);
$loyaltyEarnedPts   = 0;
if ($datPhong) {
    try {
        $stLp = $db->prepare("
            SELECT Loai_Giao_Dich, So_Diem
            FROM   LICH_SU_DIEM_THUONG
            WHERE  Ma_Dat_Phong = :id
            ORDER  BY Ma_Giao_Dich_Diem ASC
        ");
        $stLp->execute([':id' => $bookingId]);
        foreach ($stLp->fetchAll(PDO::FETCH_ASSOC) as $lpRow) {
            $lpType = (string)($lpRow['Loai_Giao_Dich'] ?? '');
            $lpPts  = (int)($lpRow['So_Diem'] ?? 0);
            if ($lpType === 'earn_booking' && $lpPts > 0) {
                $loyaltyEarnedPts += $lpPts;
            } elseif ($lpType === 'redeem_booking' && $loyaltyRedeemedPts <= 0) {
                $loyaltyRedeemedPts += abs($lpPts);
            }
        }
    } catch (Throwable $lpErr) {
        // Bỏ qua an toàn nếu bảng chưa đồng bộ
    }
}

// Chi tiết dịch vụ đi kèm
$chiTietDichVu = $datPhong ? getBookingServicesByBookingId($db, $bookingId) : [];
$tongTienDichVu = 0.0;
foreach ($chiTietDichVu as $dvRow) {
    $tongTienDichVu += (float)$dvRow['Thanh_Tien'];
}

// Giao dịch thanh toán gần nhất & phân tách số tiền thực tế từ DB
$thanhToan = null;
if ($datPhong) {
    $stmtTT = $db->prepare('SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC LIMIT 1');
    $stmtTT->execute([':id' => $bookingId]);
    $thanhToan = $stmtTT->fetch();
}
$confirmedPaid     = $datPhong ? getConfirmedPaidAmount($db, $bookingId) : 0.0;
$refundSummary     = $datPhong ? getRefundObligationSummary($db, $bookingId) : null;
$completedRefunded = $refundSummary ? $refundSummary['total_refunded'] : 0.0;
$payInfo     = $datPhong ? calculateBookingPaymentBreakdown($datPhong, $thanhToan ?: null, $confirmedPaid, $completedRefunded, $refundSummary) : calculateBookingPaymentBreakdown([]);
$tongTien    = $payInfo['tong_phai_thanh_toan'];
$daThanhToan = $payInfo['da_thanh_toan'];
$conLai      = $payInfo['con_lai'];
$tienCoc     = $payInfo['so_tien_can_coc'];
$depVnShort  = $payInfo['deposit_vn_short'] ?? 'Đặt cọc';

// [BC172 DEF-CUST-01] Infer payment method from DB booking + latest THANHTOAN when $_GET['pm'] is omitted or invalid
if ($paymentMethod === '') {
    if ($datPhong) {
        $inferredPolicy  = (string)($payInfo['chinh_sach_coc'] ?? ($datPhong['Chinh_Sach_Coc_Ap_Dung'] ?? ''));
        $inferredPayStat = (string)($payInfo['status'] ?? ($datPhong['Trang_Thai_Thanh_Toan'] ?? ''));
        $inferredTiming  = (string)($datPhong['Thoi_Diem_Thanh_Toan_Con_Lai'] ?? '');
        $latestGateway   = is_array($thanhToan) ? strtolower(trim((string)($thanhToan['Cong_Thanh_Toan'] ?? ''))) : '';
        $latestTxAmount  = is_array($thanhToan) ? round((float)($thanhToan['So_Tien'] ?? 0), 2) : 0.0;
        $isLatestVnpay   = ($latestGateway === 'vnpay');
        $isVnpayPartial  = $isLatestVnpay && $tongTien > 0.01 && $latestTxAmount > 0.01 && $latestTxAmount < ($tongTien - 0.01);
        $isVnpayFullTx   = $isLatestVnpay && $tongTien > 0.01 && $latestTxAmount >= ($tongTien - 0.01);

        if ($inferredPayStat === 'da_thanh_toan' && ($isLatestVnpay || $inferredPolicy !== 'no_deposit')) {
            $paymentMethod = 'vnpay_full';
        } elseif ($inferredPolicy === 'prepay_100' || $isVnpayFullTx) {
            $paymentMethod = 'vnpay_full';
        } elseif (
            in_array($inferredPolicy, ['deposit_percent', 'deposit_fixed'], true)
            || in_array($inferredPayStat, ['cho_xac_nhan_coc', 'dat_coc'], true)
            || $isVnpayPartial
        ) {
            $paymentMethod = 'vnpay_deposit';
        } elseif ($inferredPolicy === 'no_deposit' || $inferredTiming === 'at_checkin') {
            $paymentMethod = 'pay_at_hotel';
        } elseif ($isLatestVnpay) {
            $paymentMethod = 'vnpay_full';
        } else {
            $paymentMethod = 'pay_at_hotel';
        }
    } else {
        $paymentMethod = 'pay_at_hotel';
    }
}

// Config hiển thị đồng bộ theo trạng thái thanh toán thực tế trong DB
$pmConfig = [
    'pay_at_hotel' => [
        'icon'        => 'fa-hotel',
        'icon_color'  => '#16a34a',
        'icon_bg'     => '#f0fdf4',
        'title'       => 'Đặt phòng thành công!',
        'subtitle'    => 'Đặt phòng của bạn đã được ghi nhận. Vui lòng thanh toán khi nhận phòng.',
        'status_text' => $payInfo['label'],
        'status_icon' => $payInfo['icon'],
        'status_color'=> '#d97706',
        'pay_note'    => '<i class="fa-solid fa-hotel"></i> Số tiền cần thanh toán tại khách sạn: <strong>' . formatPrice($conLai) . '</strong>.',
        'pay_note_bg' => '#f0fdf4',
        'pay_note_color' => '#15803d',
    ],
    'deposit' => [
        'icon'        => 'fa-hand-holding-dollar',
        'icon_color'  => '#ea580c',
        'icon_bg'     => '#fff7ed',
        'title'       => ($payInfo['status'] === 'dat_coc') ? ('Đã xác nhận ' . $depVnShort . '!') : ('Đặt phòng thành công (Chờ xác nhận ' . $depVnShort . ')!'),
        'subtitle'    => ($payInfo['status'] === 'dat_coc')
            ? ('Khoản ' . $depVnShort . ' đã được xác nhận.')
            : ('Đơn đặt phòng đã được ghi nhận với hình thức ' . $depVnShort . '. Trạng thái hiện tại: ' . $payInfo['label'] . '.'),
        'status_text' => $payInfo['label'],
        'status_icon' => $payInfo['icon'],
        'status_color'=> '#ea580c',
        'pay_note'    => null, // render riêng
        'pay_note_bg' => '#fff7ed',
        'pay_note_color' => '#9a3412',
    ],
    'full_payment' => [
        'icon'        => ($payInfo['status'] === 'da_thanh_toan') ? 'fa-circle-check' : 'fa-clock',
        'icon_color'  => '#0194f3',
        'icon_bg'     => '#e6f3fe',
        'title'       => ($payInfo['status'] === 'da_thanh_toan') ? 'Thanh toán thành công!' : 'Đặt phòng thành công (Chờ xác nhận thanh toán)!',
        'subtitle'    => ($payInfo['status'] === 'da_thanh_toan')
            ? 'Đặt phòng và thanh toán toàn bộ đã được xác nhận.'
            : 'Đơn đặt phòng đã được ghi nhận. Hệ thống chưa tự động đánh dấu đã thanh toán khi chưa có xác nhận giao dịch.',
        'status_text' => $payInfo['label'],
        'status_icon' => $payInfo['icon'],
        'status_color'=> '#0194f3',
        'pay_note'    => ($payInfo['status'] === 'da_thanh_toan')
            ? '<i class="fa-solid fa-circle-check"></i> Đã thanh toán đủ <strong>' . formatPrice($daThanhToan) . '</strong>.'
            : '<i class="fa-solid fa-clock"></i> Trạng thái: <strong>' . e($payInfo['label']) . '</strong>. Số tiền còn phải thanh toán: <strong>' . formatPrice($conLai) . '</strong>.',
        'pay_note_bg' => '#e6f3fe',
        'pay_note_color' => '#1e40af',
    ],
    'vnpay_deposit' => [
        'icon'        => ($vnpayStatus === 'late_reconciliation_required')
            ? 'fa-triangle-exclamation'
            : (($payInfo['status'] === 'dat_coc') ? 'fa-circle-check' : ((in_array($vnpayStatus, ['cancelled', 'failed', 'amount_mismatch', 'invalid_signature'], true)) ? 'fa-circle-xmark' : 'fa-building-columns')),
        'icon_color'  => ($vnpayStatus === 'late_reconciliation_required')
            ? '#b45309'
            : (($payInfo['status'] === 'dat_coc') ? '#16a34a' : (in_array($vnpayStatus, ['cancelled', 'failed', 'amount_mismatch', 'invalid_signature'], true) ? '#dc2626' : '#1d4ed8')),
        'icon_bg'     => ($vnpayStatus === 'late_reconciliation_required')
            ? '#fef3c7'
            : (($payInfo['status'] === 'dat_coc') ? '#f0fdf4' : (in_array($vnpayStatus, ['cancelled', 'failed', 'amount_mismatch', 'invalid_signature'], true) ? '#fef2f2' : '#eef2ff')),
        'title'       => ($vnpayStatus === 'late_reconciliation_required')
            ? 'Thanh toán đến sau khi hết hạn giữ chỗ — Đã ghi nhận đối soát'
            : (($payInfo['status'] === 'dat_coc')
                ? ('Đã đặt cọc thành công (' . $depVnShort . ')!')
                : (($vnpayStatus === 'cancelled')
                    ? 'Đã hủy giao dịch đặt cọc VNPAY'
                    : (in_array($vnpayStatus, ['failed', 'amount_mismatch', 'invalid_signature'], true)
                        ? 'Giao dịch đặt cọc VNPAY chưa thành công'
                        : ('Đơn đặt phòng đang chờ ' . $depVnShort . ' qua VNPAY')))),
        'subtitle'    => ($vnpayStatus === 'late_reconciliation_required')
            ? 'Giao dịch VNPAY đã được xác nhận sau thời điểm đơn hết hạn giữ chỗ và tự động hủy. Bằng chứng thanh toán đã được chuyển cho Quản trị viên đối soát và hoàn tiền.'
            : (($payInfo['status'] === 'dat_coc')
                ? ('Hệ thống đã xác thực server-to-server khoản ' . $depVnShort . ' qua VNPAY (IPN/QueryDR). Vui lòng thanh toán phần còn lại đúng thời hạn.')
                : (($vnpayStatus === 'pending_ipn')
                    ? 'Trình duyệt đã quay lại từ VNPAY Sandbox và đang chờ xác nhận server-to-server từ máy chủ VNPAY (hệ thống không tự đánh dấu đã cọc tại Return URL).'
                    : (in_array($vnpayStatus, ['cancelled', 'failed'], true)
                        ? 'Đơn đặt phòng vẫn giữ nguyên trạng thái Chưa đặt cọc. Bạn có thể thử lại an toàn bằng mã giao dịch mới bên dưới.'
                        : 'Trạng thái thanh toán hiện tại: ' . $payInfo['label'] . '.'))),
        'status_text' => $payInfo['label'],
        'status_icon' => $payInfo['icon'],
        'status_color'=> ($vnpayStatus === 'late_reconciliation_required') ? '#b45309' : (($payInfo['status'] === 'dat_coc') ? '#16a34a' : '#1d4ed8'),
        'pay_note'    => null,
        'pay_note_bg' => ($vnpayStatus === 'late_reconciliation_required') ? '#fffbeb' : '#eef2ff',
        'pay_note_color' => ($vnpayStatus === 'late_reconciliation_required') ? '#92400e' : '#1e3a8a',
    ],
    'vnpay_full' => [
        'icon'        => ($vnpayStatus === 'late_reconciliation_required')
            ? 'fa-triangle-exclamation'
            : (($payInfo['status'] === 'da_thanh_toan') ? 'fa-circle-check' : (($payInfo['status'] === 'that_bai') ? 'fa-circle-xmark' : 'fa-credit-card')),
        'icon_color'  => ($vnpayStatus === 'late_reconciliation_required')
            ? '#b45309'
            : (($payInfo['status'] === 'that_bai') ? '#dc2626' : (($payInfo['status'] === 'da_thanh_toan') ? '#16a34a' : '#0e7490')),
        'icon_bg'     => ($vnpayStatus === 'late_reconciliation_required')
            ? '#fef3c7'
            : (($payInfo['status'] === 'that_bai') ? '#fef2f2' : (($payInfo['status'] === 'da_thanh_toan') ? '#f0fdf4' : '#ecfeff')),
        'title'       => ($vnpayStatus === 'late_reconciliation_required')
            ? 'Thanh toán đến sau khi hết hạn giữ chỗ — Đã ghi nhận đối soát'
            : (($payInfo['status'] === 'da_thanh_toan') ? 'Thanh toán VNPay thành công!' : (($payInfo['status'] === 'that_bai') ? 'Thanh toán VNPay thất bại' : 'Đơn đặt phòng đang chờ thanh toán VNPay')),
        'subtitle'    => ($vnpayStatus === 'late_reconciliation_required')
            ? 'Giao dịch VNPAY đã được xác nhận sau thời điểm đơn hết hạn giữ chỗ và tự động hủy. Bằng chứng thanh toán đã được chuyển cho Quản trị viên đối soát và hoàn tiền.'
            : (($payInfo['status'] === 'da_thanh_toan')
                ? 'Hệ thống đã xác thực server-to-server thanh toán đầy đủ cho đơn đặt phòng của bạn qua VNPAY (IPN/QueryDR).'
                : (($vnpayStatus === 'pending_ipn')
                    ? 'Giao dịch đã trở về từ VNPay và đang chờ xác nhận server-to-server từ máy chủ VNPAY.'
                    : 'Hệ thống chỉ ghi nhận thanh toán khi nhận được xác thực server-to-server hợp lệ từ VNPay.')),
        'status_text' => $payInfo['label'],
        'status_icon' => $payInfo['icon'],
        'status_color'=> ($vnpayStatus === 'late_reconciliation_required') ? '#b45309' : (($payInfo['status'] === 'da_thanh_toan') ? '#16a34a' : '#0e7490'),
        'pay_note'    => ($vnpayStatus === 'late_reconciliation_required')
            ? '<i class="fa-solid fa-triangle-exclamation"></i> Đơn đã hết hạn giữ chỗ trước khi VNPAY xác nhận giao dịch. Bằng chứng thanh toán đã được lưu để Quản trị viên đối soát và hoàn tiền.'
            : (($payInfo['status'] === 'da_thanh_toan')
                ? '<i class="fa-solid fa-circle-check"></i> Đã thanh toán đủ <strong>' . formatPrice($daThanhToan) . '</strong> qua VNPay (xác thực server-to-server).'
                : '<i class="fa-solid fa-clock"></i> Trạng thái: <strong>' . e($payInfo['label']) . '</strong>. Số tiền còn phải thanh toán: <strong>' . formatPrice($conLai) . '</strong>.'),
        'pay_note_bg' => ($vnpayStatus === 'late_reconciliation_required') ? '#fffbeb' : '#ecfeff',
        'pay_note_color' => ($vnpayStatus === 'late_reconciliation_required') ? '#92400e' : '#155e75',
    ],
];
$cfg = $pmConfig[$paymentMethod];

$pageTitle = 'Đặt phòng thành công – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>

<div class="booking-success-page">
<div class="booking-container">

<?php if (!$datPhong): ?>
<div class="booking-error-card">
    <i class="fa-solid fa-circle-exclamation"></i>
    <div>
        <h3>Không tìm thấy thông tin đặt phòng</h3>
        <p>Mã đặt phòng không hợp lệ hoặc đã bị xóa.</p>
    </div>
    <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">
        <i class="fa-solid fa-arrow-left"></i> Về danh sách khách sạn
    </a>
</div>
<?php else: ?>

<div class="booking-success-card">

    <!-- Icon thành công -->
    <div class="success-icon-wrap">
        <div class="success-icon" style="background:<?= $cfg['icon_bg'] ?>;color:<?= $cfg['icon_color'] ?>">
            <i class="fa-solid <?= $cfg['icon'] ?>"></i>
        </div>
    </div>

    <h1 class="success-title"><?= $cfg['title'] ?></h1>
    <p class="success-subtitle"><?= $cfg['subtitle'] ?></p>

    <!-- Mã đặt phòng + trạng thái -->
    <div class="booking-code-box">
        <span class="bc-label">Mã đặt phòng BookingOne</span>
        <span class="bc-code"><?= e($datPhong['Ma_Don_Dat_Phong']) ?></span>
        <span class="bc-status" style="color:<?= $cfg['status_color'] ?>">
            <i class="fa-solid <?= $cfg['status_icon'] ?>"></i> <?= $cfg['status_text'] ?>
        </span>
        <div style="width:100%;margin-top:6px;font-size:12.5px;color:#475569">
            Mã xác nhận từ Khách sạn (PMS):
            <?php if (!empty($datPhong['Ma_Xac_Nhan_Khach_San'])): ?>
                <strong style="color:#0369a1;background:#e0f2fe;padding:2px 8px;border-radius:6px"><?= e($datPhong['Ma_Xac_Nhan_Khach_San']) ?></strong>
            <?php else: ?>
                <span style="color:#d97706;font-weight:600">Chờ bộ phận đặt phòng khách sạn xác nhận</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Thông tin chi tiết -->
    <div class="success-detail-grid">

        <!-- Khách sạn -->
        <div class="success-detail-card">
            <h3><i class="fa-solid fa-hotel"></i> Khách sạn</h3>
            <p class="sd-name"><?= e($datPhong['Ten_Khach_San']) ?></p>
            <p class="sd-addr">
                <i class="fa-solid fa-location-dot"></i>
                <?= e($datPhong['Dia_Chi']) ?>
                <?php if (!empty($datPhong['Ten_Tinh_Thanh'])): ?>
                · <?= e($datPhong['Ten_Tinh_Thanh']) ?>
                <?php endif; ?>
            </p>
            <div class="sd-stars">
                <?php for ($i = 1; $i <= 5; $i++): ?>
                <i class="fa-solid fa-star <?= $i <= (int)($datPhong['So_Sao'] ?? 0) ? 'star--on' : 'star--off' ?>"></i>
                <?php endfor; ?>
            </div>
        </div>

        <!-- Ngày lưu trú -->
        <div class="success-detail-card">
            <h3><i class="fa-regular fa-calendar"></i> Ngày lưu trú</h3>
            <div class="sd-dates">
                <div>
                    <span class="sd-date-label">Nhận phòng</span>
                    <span class="sd-date-val"><?= dateVN($datPhong['Ngay_Nhan_Phong']) ?></span>
                </div>
                <i class="fa-solid fa-arrow-right sd-arrow"></i>
                <div>
                    <span class="sd-date-label">Trả phòng</span>
                    <span class="sd-date-val"><?= dateVN($datPhong['Ngay_Tra_Phong']) ?></span>
                </div>
            </div>
            <p class="sd-nights"><i class="fa-solid fa-moon"></i> <?= (int)$datPhong['So_Dem'] ?> đêm</p>
        </div>

        <!-- Phòng (hỗ trợ đầy đủ đặt nhiều loại phòng) -->
        <?php if (!empty($chiTietPhong)): ?>
        <div class="success-detail-card"<?= count($chiTietPhong) > 1 ? ' style="grid-column:1 / -1"' : '' ?>>
            <h3>
                <i class="fa-solid fa-door-open"></i> Phòng đã đặt
                <?php if (count($chiTietPhong) > 1): ?>
                <span style="background:#e0f2fe;color:#0369a1;font-size:11px;padding:2px 8px;border-radius:999px;margin-left:6px;font-weight:700"><?= count($chiTietPhong) ?> hạng phòng · <?= $tongSoPhongDat ?> phòng</span>
                <?php endif; ?>
            </h3>
            <?php foreach ($chiTietPhong as $idxCt => $ct):
                $ctQty   = max(1, (int)($ct['So_Luong_Phong'] ?? 1));
                $ctAdult = max(1, (int)($ct['So_Nguoi_Lon'] ?? 1));
                $ctChild = max(0, (int)($ct['So_Tre_Em'] ?? 0));
                $ctSub   = (float)($ct['Thanh_Tien'] ?? 0);
                $ctRate  = (float)($ct['Gia_Moi_Dem'] ?? 0);
            ?>
            <div style="<?= $idxCt > 0 ? 'margin-top:10px;padding-top:10px;border-top:1px dashed #e2e8f0;' : '' ?>display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap">
                <div>
                    <p class="sd-name" style="margin-bottom:3px"><?= e($ct['Ten_Loai_Phong']) ?> <span style="color:#0284c7;font-weight:700">× <?= $ctQty ?> phòng</span></p>
                    <p style="font-size:13px;color:#475569;margin:2px 0">
                        <?php if (!empty($ct['Loai_Giuong'])): ?>
                        <i class="fa-solid fa-bed"></i> <?= e($ct['Loai_Giuong']) ?> ·
                        <?php endif; ?>
                        <i class="fa-solid fa-users"></i> <?= $ctAdult ?> người lớn<?= $ctChild > 0 ? (', ' . $ctChild . ' trẻ em') : '' ?>
                    </p>
                    <?php if ($ctRate > 0): ?>
                    <p style="font-size:12.5px;color:#64748b;margin:2px 0">Giá TB: <?= formatPrice($ctRate) ?>/phòng/đêm</p>
                    <?php endif; ?>
                </div>
                <?php if ($ctSub > 0): ?>
                <div style="text-align:right;font-weight:700;color:#0f172a;font-size:14px">
                    <?= formatPrice($ctSub) ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Người liên hệ -->
        <div class="success-detail-card">
            <h3><i class="fa-solid fa-user"></i> Người liên hệ</h3>
            <p><?= e($datPhong['Ten_Nguoi_Lien_He']) ?></p>
            <p><i class="fa-solid fa-envelope"></i> <?= e($datPhong['Email_Lien_He']) ?></p>
            <p><i class="fa-solid fa-phone"></i> <?= e($datPhong['So_Dien_Thoai_Lien_He']) ?></p>
        </div>

        <?php if (!empty($chiTietDichVu)): ?>
        <!-- Dịch vụ đi kèm -->
        <div class="success-detail-card" id="successServicesCard" style="grid-column:1 / -1">
            <h3><i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm đã chọn</h3>
            <?php foreach ($chiTietDichVu as $dv): ?>
            <div style="display:flex;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:1px dashed #e2e8f0;font-size:13.5px">
                <span>
                    <strong><?= e($dv['Ten_Dich_Vu']) ?></strong>
                    × <?= (int)$dv['So_Luong'] ?> <?= e($dv['Don_Vi_Tinh']) ?>
                    <?php if ((float)$dv['Don_Gia'] == 0.0): ?>
                        <span style="background:#dbeafe;color:#1e40af;font-size:11px;padding:1px 6px;border-radius:10px;margin-left:4px">Miễn phí</span>
                    <?php else: ?>
                        <span style="color:#64748b">(<?= formatPrice((float)$dv['Don_Gia']) ?>/<?= e($dv['Don_Vi_Tinh']) ?>)</span>
                    <?php endif; ?>
                </span>
                <strong><?= (float)$dv['Thanh_Tien'] == 0.0 ? '0 ₫' : formatPrice((float)$dv['Thanh_Tien']) ?></strong>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    </div>

    <!-- ── Bảng thanh toán theo phương thức ──────────────────────────────── -->
    <div class="success-payment-box">
        <div style="font-size:12px;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px">
            Chi tiết thanh toán
        </div>

        <?php
        $tamTinhPhong    = round((float)($datPhong['Tam_Tinh'] ?? 0), 2);
        $soTienGiam      = round(max(0.0, (float)($datPhong['So_Tien_Giam'] ?? 0)), 2);
        $reconciledTax   = round($tongTien - ($tamTinhPhong + $tongTienDichVu - $soTienGiam), 2);
        $storedTax       = isset($datPhong['Thue_Phi']) ? round((float)$datPhong['Thue_Phi'], 2) : 0.0;
        $thuePhiHienThi  = ($storedTax > 0.01 && abs($storedTax - $reconciledTax) <= 1.0)
            ? $storedTax
            : max(0.0, $reconciledTax);
        ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b">Tạm tính tiền phòng</span>
            <span style="font-weight:600"><?= formatPrice($tamTinhPhong) ?></span>
        </div>
        <?php if (!empty($chiTietDichVu) || $tongTienDichVu > 0.01): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b">Tiền dịch vụ đi kèm</span>
            <span style="font-weight:600"><?= formatPrice($tongTienDichVu) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($thuePhiHienThi > 0.01): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b">Thuế VAT &amp; phí dịch vụ</span>
            <span style="font-weight:600"><?= formatPrice($thuePhiHienThi) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($soTienGiam > 0.01): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#16a34a">Giảm giá khuyến mãi<?= !empty($datPhong['Ma_Code_Giam_Gia']) ? ' (' . e((string)$datPhong['Ma_Code_Giam_Gia']) . ')' : '' ?></span>
            <span style="font-weight:600;color:#16a34a">-<?= formatPrice($soTienGiam) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($loyaltyRedeemedPts > 0 || $loyaltyDiscountAmt > 0.01): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#7c3aed"><i class="fa-solid fa-coins"></i> Đổi điểm thưởng (<?= number_format($loyaltyRedeemedPts) ?> điểm)</span>
            <span style="font-weight:600;color:#7c3aed"><?= $loyaltyDiscountAmt > 0.01 ? ('-' . formatPrice($loyaltyDiscountAmt)) : (number_format($loyaltyRedeemedPts) . ' điểm') ?></span>
        </div>
        <?php endif; ?>
        <?php if ($loyaltyEarnedPts > 0): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#0284c7"><i class="fa-solid fa-award"></i> Điểm thưởng đã tích lũy</span>
            <span style="font-weight:600;color:#0284c7">+<?= number_format($loyaltyEarnedPts) ?> điểm</span>
        </div>
        <?php endif; ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b">Trạng thái thanh toán</span>
            <span class="booking-status-badge <?= e($payInfo['class']) ?>"><?= e($payInfo['label']) ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b">Tổng tiền đặt phòng</span>
            <span style="font-weight:700"><?= formatPrice($tongTien) ?></span>
        </div>
        <?php if ($tienCoc > 0.01 && ($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit'): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b">Mức cọc xác minh (<?= e($depVnShort) ?>)</span>
            <span style="font-weight:700;color:#1d4ed8"><?= formatPrice($tienCoc) ?></span>
        </div>
        <?php if ($payInfo['status'] !== 'dat_coc' && $daThanhToan <= 0.01): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#1e3a8a;font-weight:600">Tiền cần chuyển qua VNPAY</span>
            <span style="font-weight:700;color:#1d4ed8"><?= formatPrice($tienCoc) ?></span>
        </div>
        <?php endif; ?>
        <?php endif; ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
            <span style="color:#64748b"><?= $payInfo['status'] === 'dat_coc' ? ('Số tiền đã đặt cọc (' . e($depVnShort) . ')') : 'Số tiền đã thanh toán' ?></span>
            <span style="font-weight:700;color:#16a34a"><?= formatPrice($daThanhToan) ?></span>
        </div>
        <?php if (!empty($datPhong['Thoi_Han_Thanh_Toan_Coc']) && $payInfo['status'] !== 'dat_coc' && $daThanhToan <= 0.01): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:13px">
            <span style="color:#64748b">Thời hạn thanh toán cọc</span>
            <span style="font-weight:600;color:#b45309"><?= e(date('H:i d/m/Y', strtotime((string)$datPhong['Thoi_Han_Thanh_Toan_Coc']))) ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($datPhong['Thoi_Diem_Thanh_Toan_Con_Lai'])): ?>
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f1f5f9;font-size:13px">
            <span style="color:#64748b">Thời hạn thanh toán phần còn lại</span>
            <span style="font-weight:600;color:#334155"><?= e(getBalanceTimingLabel((string)$datPhong['Thoi_Diem_Thanh_Toan_Con_Lai'])) ?></span>
        </div>
        <?php endif; ?>
        <div style="display:flex;justify-content:space-between;padding:12px 0 0;font-size:15px">
            <span style="font-weight:700;color:#1e293b">Số tiền còn lại</span>
            <span style="font-weight:700;font-size:18px;color:#ea580c"><?= formatPrice($conLai) ?></span>
        </div>
        <?php if ((int)($incidentalSummary['count'] ?? 0) > 0): ?>
        <div style="margin-top:14px;padding-top:12px;border-top:1px dashed #cbd5e1">
            <div style="font-size:12px;font-weight:700;color:#9a3412;text-transform:uppercase;letter-spacing:.4px;margin-bottom:6px">
                <i class="fa-solid fa-receipt"></i> Chi phí phát sinh tại khách sạn (<?= (int)$incidentalSummary['count'] ?> mục · tách khỏi tiền phòng OTA)
            </div>
            <?php foreach ($incidentalSummary['items'] as $incItem): ?>
            <div style="display:flex;justify-content:space-between;gap:8px;padding:4px 0;font-size:13px;color:#334155">
                <span><?= e((string)$incItem['Mo_Ta']) ?> <em style="color:#64748b">(<?= e((string)$incItem['Trang_Thai_Label']) ?>)</em></span>
                <strong><?= formatPrice((float)$incItem['So_Tien']) ?></strong>
            </div>
            <?php endforeach; ?>
            <div style="display:flex;justify-content:space-between;padding:6px 0 0;font-size:13.5px;font-weight:700;color:#0f172a">
                <span>Tổng chi phí phát sinh (Đã thu tại quầy: <?= formatPrice((float)$incidentalSummary['paid_at_desk']) ?> · Chưa thu: <?= formatPrice((float)$incidentalSummary['unpaid']) ?>)</span>
                <span style="color:#b45309"><?= formatPrice((float)$incidentalSummary['total']) ?></span>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Ghi chú thanh toán -->
    <?php if ($vnpayError !== '' || $vnpayStatus !== ''): ?>
    <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 16px;margin:14px 0;font-size:13.5px;color:#334155;">
        <?php if ($vnpayError === 'not_configured'): ?>
            <i class="fa-solid fa-triangle-exclamation" style="color:#d97706"></i>
            VNPay Sandbox chưa được cấu hình <code>VNPAY_TMN_CODE</code> / <code>VNPAY_HASH_SECRET</code>. Đơn đặt phòng giữ trạng thái chưa đặt cọc.
        <?php elseif ($vnpayError === 'deposit_already_paid'): ?>
            <i class="fa-solid fa-shield-halved" style="color:#16a34a"></i>
            Đơn đặt phòng này đã được xác nhận đặt cọc trước đó — hệ thống chặn đặt cọc trùng.
        <?php elseif ($vnpayError === 'duplicate_submit'): ?>
            <i class="fa-solid fa-clock" style="color:#d97706"></i>
            Phiên giao dịch VNPAY vừa được tạo cách đây ít giây. Vui lòng chờ vài giây trước khi thử lại bằng mã giao dịch mới.
        <?php elseif ($vnpayError !== ''): ?>
            <i class="fa-solid fa-circle-exclamation" style="color:#dc2626"></i>
            Không thể khởi tạo giao dịch VNPAY (mã: <code><?= e($vnpayError) ?></code>). Trạng thái đơn được giữ nguyên.
        <?php elseif ($vnpayStatus === 'confirmed'): ?>
            <i class="fa-solid fa-circle-check" style="color:#16a34a"></i>
            <strong><?= $conLai <= 0.01 ? 'Thanh toán thành công' : 'Thanh toán đặt cọc thành công' ?></strong> — Giao dịch VNPAY <code><?= e($vnpayTxnRef) ?></code> đã được xác thực hợp lệ server-to-server (IPN/QueryDR). Số tiền đã xác nhận: <strong><?= formatPrice($daThanhToan) ?></strong> (Trạng thái: <strong><?= e($payInfo['label']) ?></strong>).
        <?php elseif ($vnpayStatus === 'late_reconciliation_required'): ?>
            <i class="fa-solid fa-triangle-exclamation" style="color:#b45309"></i>
            <strong>Thanh toán đến sau khi hết hạn giữ chỗ (Chờ đối soát &amp; hoàn tiền)</strong> — Giao dịch VNPAY <code><?= e($vnpayTxnRef) ?></code> đã được máy chủ VNPAY xác nhận, nhưng đơn đặt phòng đã quá hạn giữ chỗ và tự động hủy trước đó. Hệ thống <strong>không tự hồi sinh đơn đã hủy</strong>; bằng chứng giao dịch đã được ghi nhận để Quản trị viên/Vận hành đối soát và hoàn tiền cho bạn.
        <?php elseif ($vnpayStatus === 'pending_ipn'): ?>
            <i class="fa-solid fa-hourglass-half" style="color:#d97706"></i>
            <strong>Đang xác minh thanh toán</strong> — Trình duyệt đã quay lại từ VNPAY Sandbox (mã <code><?= e($vnpayTxnRef) ?></code>), đang chờ IPN thật từ máy chủ VNPAY xác nhận giao dịch.
            <form method="POST" action="<?= BASE_URL ?>vnpay-query-status.php" style="display:inline-block;margin-left:8px;">
                <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
                <input type="hidden" name="txn_ref" value="<?= e($vnpayTxnRef) ?>">
                <input type="hidden" name="from" value="success">
                <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 10px;font-size:12px">
                    <i class="fa-solid fa-rotate"></i> Kiểm tra lại trạng thái (QueryDR)
                </button>
            </form>
            <?php if ($qdrFlashMsg !== ''): ?>
            <div style="margin-top:6px;font-size:12.5px;color:#475569"><?= e($qdrFlashMsg) ?></div>
            <?php endif; ?>
        <?php elseif ($vnpayStatus === 'cancelled'): ?>
            <i class="fa-solid fa-ban" style="color:#dc2626"></i>
            Bạn đã hủy giao dịch trên cổng VNPAY (Mã phản hồi: 24 · Mã GD cũ: <code><?= e($vnpayTxnRef) ?></code>). Đơn giữ nguyên trạng thái <strong><?= e($payInfo['label']) ?></strong> — bạn có thể bấm <strong>Đặt cọc <?= formatPrice($tienCoc) ?> qua VNPAY</strong> bên dưới để thử lại bằng mã giao dịch mới.
        <?php elseif ($vnpayStatus === 'invalid_signature'): ?>
            <i class="fa-solid fa-shield-exclamation" style="color:#dc2626"></i>
            Chữ ký phản hồi VNPAY không hợp lệ. Hệ thống giữ nguyên trạng thái chưa đặt cọc.
        <?php elseif ($vnpayStatus === 'rate_limited'): ?>
            <i class="fa-solid fa-gauge-high" style="color:#b45309"></i>
            <strong>Giới hạn tần suất kiểm tra giao dịch</strong> — <?= e($qdrFlashMsg !== '' ? $qdrFlashMsg : 'Bạn thao tác kiểm tra QueryDR quá nhanh. Vui lòng chờ vài giây rồi thử lại.') ?>
        <?php elseif ($vnpayStatus === 'failed' || $vnpayStatus === 'amount_mismatch'): ?>
            <i class="fa-solid fa-circle-xmark" style="color:#dc2626"></i>
            Giao dịch VNPAY không thành công (mã GD cũ: <code><?= e($vnpayTxnRef) ?></code>). Đơn giữ nguyên trạng thái <strong><?= e($payInfo['label']) ?></strong> — bạn có thể thử lại an toàn bằng mã giao dịch mới bên dưới.
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div style="background:<?= $cfg['pay_note_bg'] ?>;border-radius:10px;padding:14px 18px;margin:16px 0;font-size:14px;color:<?= $cfg['pay_note_color'] ?>;line-height:1.6">
        <?php if ($paymentMethod === 'vnpay_deposit' || in_array(($payInfo['chinh_sach_coc'] ?? ''), ['deposit_percent', 'deposit_fixed'], true)): ?>
        <div style="margin-bottom:6px">
            <i class="fa-solid <?= e($payInfo['icon']) ?>"></i>
            <?= $payInfo['status'] === 'dat_coc'
                ? 'Đã đặt cọc <strong>' . formatPrice($daThanhToan) . '</strong> (' . e($depVnShort) . ') qua VNPAY Sandbox.'
                : 'Tiền cần chuyển qua VNPAY (' . e($depVnShort) . '): <strong>' . formatPrice($tienCoc) . '</strong> (Trạng thái: <strong>' . e($payInfo['label']) . '</strong>).' ?>
        </div>
        <div>
            <i class="fa-solid fa-hotel"></i>
            Số tiền còn lại cần thanh toán: <strong><?= formatPrice($conLai) ?></strong><?= !empty($datPhong['Thoi_Diem_Thanh_Toan_Con_Lai']) ? ' (' . e(getBalanceTimingLabel((string)$datPhong['Thoi_Diem_Thanh_Toan_Con_Lai'])) . ')' : '' ?>.
        </div>
        <?php else: ?>
        <?= $cfg['pay_note'] ?>
        <?php endif; ?>
    </div>

    <?php if ($conLai > 0 && ($datPhong['Trang_Thai_Dat_Phong'] ?? '') !== 'da_huy' && $payInfo['status'] !== 'da_thanh_toan'): ?>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin:12px 0;">
        <?php if ($payInfo['status'] !== 'dat_coc' && $daThanhToan <= 0 && $tienCoc > 0 && ($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit'): ?>
        <form method="POST" action="<?= BASE_URL ?>vnpay-create-payment.php" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="pay_type" value="deposit">
            <button type="submit" class="btn btn-primary" style="background:#1d4ed8;border-color:#1d4ed8">
                <i class="fa-solid fa-building-columns"></i> Đặt cọc <?= formatPrice($tienCoc) ?> qua VNPAY
            </button>
        </form>
        <?php endif; ?>
        <?php if (($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit' || $daThanhToan > 0): ?>
        <form method="POST" action="<?= BASE_URL ?>vnpay-create-payment.php" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="pay_type" value="full">
            <button type="submit" class="btn btn-outline" style="border-color:#0e7490;color:#0e7490">
                <i class="fa-solid fa-credit-card"></i> Thanh toán <?= $daThanhToan > 0 ? 'còn lại ' : '' ?><?= formatPrice($conLai) ?> qua VNPAY
            </button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!isLoggedIn()): ?>
    <div class="success-login-hint">
        <i class="fa-solid fa-circle-info"></i>
        <span>
            <a href="<?= BASE_URL ?>dang-ky.php">Đăng ký tài khoản</a> hoặc
            <a href="<?= BASE_URL ?>dang-nhap.php">đăng nhập</a>
            để theo dõi và quản lý đặt phòng dễ dàng hơn.
        </span>
    </div>
    <?php endif; ?>

    <!-- Nút hành động -->
    <div class="success-actions">
        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bookingId ?>" class="btn btn-primary">
            <i class="fa-solid fa-file-invoice"></i> Xem chi tiết đơn
        </a>
        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bookingId ?>#paymentHistory" class="btn btn-outline-primary">
            <i class="fa-solid fa-clock-rotate-left"></i> Xem lịch sử thanh toán
        </a>
        <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="btn btn-outline-primary">
            <i class="fa-solid fa-calendar-check"></i> Đặt phòng của tôi
        </a>
        <a href="<?= BASE_URL ?>in-phieu-dat-phong.php?id=<?= $bookingId ?>" target="_blank"
           class="btn btn-outline-primary">
            <i class="fa-solid fa-print"></i> In phiếu
        </a>
    </div>
</div>

<?php endif; ?>
</div><!-- /.booking-container -->
</div><!-- /.booking-success-page -->

<?php include 'includes/footer.php'; ?>
