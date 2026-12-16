<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
if (is_file(__DIR__ . '/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/includes/booking-ops-functions.php';
}
if (is_file(__DIR__ . '/includes/loyalty-functions.php')) {
    require_once __DIR__ . '/includes/loyalty-functions.php';
}
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

// Lấy đơn – bắt buộc thuộc user hiện tại
$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Ma_Khach_San AS KS_Id,
           tt.Ten_Tinh_Thanh,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
    LIMIT 1
");
$stmt->execute([':id' => $id, ':uid' => $uid]);
$dp = $stmt->fetch();

if (!$dp) {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

// Chi tiết phòng (đa loại phòng — sắp xếp cố định theo Ma_Loai_Phong ASC)
$stmtP = $db->prepare("
    SELECT dpp.*, lp.Ten_Loai_Phong, lp.Loai_Giuong, lp.Dien_Tich_M2
    FROM DATPHONG_PHONG dpp
    JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
    WHERE dpp.Ma_Dat_Phong = :id
    ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
");
$stmtP->execute([':id' => $id]);
$chiTietPhong = $stmtP->fetchAll(PDO::FETCH_ASSOC);
$tongSoPhongDat = 0;
foreach ($chiTietPhong as $_cpCnt) {
    $tongSoPhongDat += max(1, (int)($_cpCnt['So_Luong_Phong'] ?? 1));
}

// Chi phí phát sinh tại khách sạn (WR-HA-019 — tách biệt khỏi DATPHONG.Tong_Tien & HOA_HONG_DON)
$incidentalSummary = function_exists('boGetBookingIncidentalCharges')
    ? boGetBookingIncidentalCharges($db, $id)
    : ['items' => [], 'count' => 0, 'total' => 0.0, 'gross_total' => 0.0, 'paid_at_desk' => 0.0, 'unpaid' => 0.0, 'waived' => 0.0];

// Phòng vật lý đã phân (nếu có) & danh sách khách lưu trú (KHACH_O)
$assignedRooms = [];
try {
    $stAsg = $db->prepare("
        SELECT ppl.Ma_Phan_Phong, ppl.Trang_Thai, p.So_Phong, p.Tang, lp.Ten_Loai_Phong
        FROM   PHAN_PHONG_LUUTRU ppl
        JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
        LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
        WHERE  ppl.Ma_Dat_Phong = :id
          AND  ppl.Trang_Thai NOT IN ('da_huy', 'da_chuyen')
        ORDER  BY ppl.Ma_Phan_Phong ASC
    ");
    $stAsg->execute([':id' => $id]);
    $assignedRooms = $stAsg->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $asgErr) {
    $assignedRooms = [];
}

$guestList = [];
try {
    $stGu = $db->prepare('SELECT Ho_Ten, So_Giay_To, Quoc_Tich FROM KHACH_O WHERE Ma_Dat_Phong = :id ORDER BY Ma_Khach_O ASC');
    $stGu->execute([':id' => $id]);
    $guestList = $stGu->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $guErr) {
    $guestList = [];
}

// Lịch sử điểm thưởng của đơn (nếu có)
$loyaltyRedeemedPts = (int)($dp['Diem_Thuong_Su_Dung'] ?? 0);
$loyaltyDiscountAmt = round(max(0.0, (float)($dp['So_Tien_Giam_Diem'] ?? 0)), 2);
$loyaltyEarnedPts   = 0;
$loyaltyRefundedPts = 0;
try {
    $stLp = $db->prepare('SELECT Loai_Giao_Dich, So_Diem FROM LICH_SU_DIEM_THUONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Giao_Dich_Diem ASC');
    $stLp->execute([':id' => $id]);
    foreach ($stLp->fetchAll(PDO::FETCH_ASSOC) as $lpRow) {
        $lpType = (string)($lpRow['Loai_Giao_Dich'] ?? '');
        $lpPts  = (int)($lpRow['So_Diem'] ?? 0);
        if ($lpType === 'earn_booking' && $lpPts > 0) {
            $loyaltyEarnedPts += $lpPts;
        } elseif ($lpType === 'redeem_booking' && $loyaltyRedeemedPts <= 0) {
            $loyaltyRedeemedPts += abs($lpPts);
        } elseif ($lpType === 'refund_cancel' && $lpPts > 0) {
            $loyaltyRefundedPts += $lpPts;
        }
    }
} catch (Throwable $lpErr) {
    // Bỏ qua an toàn nếu bảng chưa sẵn sàng
}

// Chi tiết dịch vụ đi kèm
$chiTietDichVu = getBookingServicesByBookingId($db, $id);
$tongTienDichVu = 0.0;
foreach ($chiTietDichVu as $dvRow) {
    $tongTienDichVu += (float)$dvRow['Thanh_Tien'];
}

// Thanh toán (danh sách đầy đủ để đối soát các lần thử lại mã GD VNPAY)
$stmtTT = $db->prepare("SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC");
$stmtTT->execute([':id' => $id]);
$danhSachThanhToan = $stmtTT->fetchAll(PDO::FETCH_ASSOC);
$thanhToan = $danhSachThanhToan[0] ?? null;

$latestVnpayTx = null;
foreach ($danhSachThanhToan as $txCand) {
    $gwCand  = strtolower(trim((string)($txCand['Cong_Thanh_Toan'] ?? '')));
    $refCand = strtoupper(trim((string)($txCand['Ma_Giao_Dich'] ?? '')));
    if (str_contains($gwCand, 'vnpay') || str_starts_with($refCand, 'VNP')) {
        $latestVnpayTx = $txCand;
        break;
    }
}

// Đã đánh giá chưa (lấy đầy đủ bản ghi đánh giá để hiển thị review card)
$stmtDG = $db->prepare("SELECT * FROM DANHGIA WHERE Ma_Dat_Phong = :id AND Ma_Nguoi_Dung = :uid ORDER BY Ma_Danh_Gia DESC LIMIT 1");
$stmtDG->execute([':id' => $id, ':uid' => $uid]);
$daDanhGia = $stmtDG->fetch(PDO::FETCH_ASSOC) ?: null;

$statusMap = [
    'cho_xac_nhan' => ['label'=>'Chờ xác nhận','class'=>'status--pending',  'icon'=>'fa-clock'],
    'da_xac_nhan'  => ['label'=>'Đã xác nhận', 'class'=>'status--confirmed','icon'=>'fa-circle-check'],
    'da_nhan_phong'=> ['label'=>'Đang lưu trú','class'=>'status--checkin',  'icon'=>'fa-door-open'],
    'da_tra_phong' => ['label'=>'Đã hoàn thành','class'=>'status--done',    'icon'=>'fa-circle-check'],
    'da_huy'       => ['label'=>'Đã hủy',      'class'=>'status--cancelled','icon'=>'fa-ban'],
];

$ttThanhToanMap = [
    'unpaid'        => ['label'=>'Chưa thanh toán',       'class'=>'status--pending'],
    'chua_thanh_toan'=>['label'=>'Chưa thanh toán',       'class'=>'status--pending'],
    'deposit_paid'  => ['label'=>'Đã đặt cọc',            'class'=>'status--confirmed'],
    'deposit_pending'=>['label'=>'Chờ xác nhận cọc',      'class'=>'status--pending'],
    'paid'          => ['label'=>'Đã thanh toán',          'class'=>'status--done'],
    'da_thanh_toan' => ['label'=>'Đã thanh toán',          'class'=>'status--done'],
    'refunded'      => ['label'=>'Đã hoàn tiền',           'class'=>'status--cancelled'],
];
$st = $statusMap[$dp['Trang_Thai_Dat_Phong']] ?? ['label'=>$dp['Trang_Thai_Dat_Phong'],'class'=>'','icon'=>'fa-circle'];

$canCancel = in_array($dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan','da_xac_nhan']);
// Cho gia hạn: chỉ đơn đã xác nhận hoặc đang lưu trú (đồng bộ với gia-han-phong.php)
$canExtend = in_array($dp['Trang_Thai_Dat_Phong'], ['da_xac_nhan','da_nhan_phong'], true);
// Cho đổi ngày: chỉ pending hoặc confirmed
$canChangeDate = in_array($dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan','da_xac_nhan']);

// Tính phí hủy theo snapshot chính sách hủy đã khóa của đơn (và chính sách theo hạng thành viên nếu bật)
require_once __DIR__ . '/includes/deposit-policy-functions.php';
$netPaidForCancel = max(0.0, (float)getNetPaidAmount($db, $id));
$hasPaidForCancel = ($netPaidForCancel > 0.01);
$refundInfo = $canCancel
    ? calculateBookingCancelRefundByPolicy($dp, $netPaidForCancel)
    : null;
if ($canCancel && $refundInfo && function_exists('boEvaluateTierCancelPolicy')) {
    try {
        $tierEval = boEvaluateTierCancelPolicy($db, $dp, $uid, $netPaidForCancel);
        if (is_array($tierEval) && isset($tierEval['refund_amount'], $tierEval['fee_amount']) && (float)$tierEval['refund_amount'] > (float)($refundInfo['refund_amount'] ?? 0) + 0.01) {
            $refundInfo['refund_amount'] = round((float)$tierEval['refund_amount'], 2);
            $refundInfo['fee_amount']    = round((float)$tierEval['fee_amount'], 2);
            if (isset($tierEval['refund_pct'])) {
                $refundInfo['refund_pct'] = (float)$tierEval['refund_pct'];
            }
            if (!empty($tierEval['policy_label'])) {
                $refundInfo['policy_label'] = (string)$tierEval['policy_label'];
            }
        }
    } catch (Throwable $tierErr) {
        // Fallback giữ nguyên $refundInfo theo snapshot đơn
    }
}

// Tải công nợ thanh toán, yêu cầu hoàn tiền gần nhất và lịch sử đổi ngày/gia hạn trước khi render
$confirmedPaid     = getConfirmedPaidAmount($db, $id);
$refundSummary     = getRefundObligationSummary($db, $id);
$completedRefunded = $refundSummary['total_refunded'];
$payInfo           = calculateBookingPaymentBreakdown($dp, $thanhToan ?: null, $confirmedPaid, $completedRefunded, $refundSummary);
if (isset($payInfo['label'])) {
    $payInfo['label'] = str_replace('Chờ xác nhận IPN', 'Chờ xác nhận thanh toán', (string)$payInfo['label']);
}

$stHtLatest = $db->prepare('SELECT Ma_Hoan_Tien, Trang_Thai, So_Tien_De_Nghi, So_Tien_Hoan_Thuc_Te FROM HOANTIEN WHERE Ma_Dat_Phong = :id ORDER BY Ma_Hoan_Tien DESC LIMIT 1');
$stHtLatest->execute([':id' => $id]);
$latestRefund = $stHtLatest->fetch(PDO::FETCH_ASSOC) ?: null;

$stDateDiff = $db->prepare("SELECT Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Ly_Do, Ngay_Thuc_Hien FROM LICH_SU_HO_TRO_DON WHERE Ma_Dat_Phong = :id AND Thao_Tac = 'change_date' AND COALESCE(Ly_Do, '') NOT LIKE '[TU_CHOI_DOI_NGAY %' ORDER BY Ma_Ho_Tro DESC LIMIT 1");
$stDateDiff->execute([':id' => $id]);
$latestDateChange = $stDateDiff->fetch(PDO::FETCH_ASSOC) ?: null;

// [BC174 WR-POST-006] Tải toàn bộ yêu cầu đổi ngày lưu trú (YEU_CAU_DOI_NGAY) của đơn
$dateChangeRequests = function_exists('boGetDateChangeRequestsForBooking')
    ? boGetDateChangeRequestsForBooking($db, $id)
    : [];
$activePendingDateChange = null;
$latestApprovedDateChange = null;
foreach ($dateChangeRequests as $_dcRow) {
    $_dcSt = (string)($_dcRow['Trang_Thai'] ?? '');
    if ($activePendingDateChange === null && $_dcSt === 'cho_duyet') {
        $activePendingDateChange = $_dcRow;
    }
    if ($latestApprovedDateChange === null && $_dcSt === 'da_duyet') {
        $latestApprovedDateChange = $_dcRow;
    }
}

// Consume one-time QueryDR flash message from session (fallback GET qdr_msg)
$qdrFlashDetail = '';
if (!empty($_SESSION['bo_qdr_flash'][$id]) && is_string($_SESSION['bo_qdr_flash'][$id])) {
    $qdrFlashDetail = (string)$_SESSION['bo_qdr_flash'][$id];
    unset($_SESSION['bo_qdr_flash'][$id]);
} elseif (!empty($_GET['qdr_msg'])) {
    $qdrFlashDetail = (string)$_GET['qdr_msg'];
}

$showPayDiffCta = (
    $payInfo['con_lai'] > 0.01
    && in_array((string)$dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong'], true)
    && (
        isset($_GET['pay_balance'])
        || ($latestDateChange && (float)($latestDateChange['Chenh_Lech_Tien'] ?? 0) > 0.01)
        || ($latestApprovedDateChange && (float)($latestApprovedDateChange['Chenh_Lech_Tien'] ?? 0) > 0.01)
    )
);

$allowedReviewStatuses = ['da_tra_phong','completed','checked_out','hoan_thanh','success'];
$isCompleted = in_array($dp['Trang_Thai_Dat_Phong'], $allowedReviewStatuses)
               && strtotime($dp['Ngay_Tra_Phong']) <= strtotime(date('Y-m-d'));
$canReview   = $isCompleted && !$daDanhGia;

$msgCancelled = isset($_GET['cancelled']) ? 'Đặt phòng đã được hủy thành công.' : '';
if (isset($_GET['cancelled']) && isset($_GET['refund'])) {
    $refundAmt = (float)$_GET['refund'];
    $msgCancelled = $refundAmt > 0
        ? 'Đặt phòng đã hủy thành công. Số tiền hoàn dự kiến: <strong>' . formatPrice($refundAmt) . '</strong>.'
        : 'Đặt phòng đã hủy thành công. Không có hoàn tiền theo chính sách hủy.';
}
$msgExtended  = isset($_GET['extended'])    ? 'Gia hạn phòng thành công. Ngày trả phòng đã được cập nhật.' : '';
$msgReviewed  = isset($_GET['reviewed'])    ? 'Cảm ơn bạn đã đánh giá!' : '';
$msgDateChg   = isset($_GET['date_changed'])? 'Đổi ngày thành công. Thông tin đặt phòng đã được cập nhật.' : '';
$msgReschedReq = '';
if (isset($_GET['reschedule_requested'])) {
    $reqIdGet = (int)($_GET['req_id'] ?? 0);
    $msgReschedReq = 'Đã gửi yêu cầu đổi ngày lưu trú' . ($reqIdGet > 0 ? (' #' . $reqIdGet) : '') . ' thành công! Khách sạn sẽ xem xét và phản hồi trong thời hạn quy định; lịch lưu trú hiện tại của bạn vẫn được giữ nguyên cho đến khi được duyệt.';
}
$msgReqCancelled = isset($_GET['req_cancelled']) ? 'Đã hủy yêu cầu đổi ngày lưu trú. Lịch lưu trú hiện tại của đơn vẫn được giữ nguyên.' : '';
$msgError     = '';
if (isset($_GET['error'])) {
    $msgError = match($_GET['error']) {
        'cannot_cancel'     => 'Đơn đặt phòng này không thể hủy.',
        'cancel_failed'     => 'Hủy đặt phòng thất bại. Vui lòng thử lại.',
        'cannot_extend'     => 'Đơn đặt phòng này không thể gia hạn.',
        'cannot_change_date'=> 'Đơn đặt phòng này không thể đổi ngày.',
        'cancel_req_failed' => 'Không thể hủy yêu cầu đổi ngày (yêu cầu có thể đã được xử lý trước đó).',
        default             => 'Có lỗi xảy ra.',
    };
}

$pageTitle = 'Chi tiết đặt phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <?php if ($msgCancelled): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= $msgCancelled ?></div>
    <?php endif; ?>
    <?php if ($msgExtended): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($msgExtended) ?></div>
    <?php endif; ?>
    <?php if ($msgDateChg): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($msgDateChg) ?></div>
    <?php endif; ?>
    <?php if ($msgReschedReq): ?>
    <div class="alert-success"><i class="fa-solid fa-paper-plane"></i> <?= e($msgReschedReq) ?></div>
    <?php endif; ?>
    <?php if ($msgReqCancelled): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($msgReqCancelled) ?></div>
    <?php endif; ?>
    <?php if ($showPayDiffCta):
        $bannerDateDiffAmt = 0.0;
        if ($latestApprovedDateChange && (float)($latestApprovedDateChange['Chenh_Lech_Tien'] ?? 0) > 0.01) {
            $bannerDateDiffAmt = (float)$latestApprovedDateChange['Chenh_Lech_Tien'];
        } elseif ($latestDateChange && (float)($latestDateChange['Chenh_Lech_Tien'] ?? 0) > 0.01) {
            $bannerDateDiffAmt = (float)$latestDateChange['Chenh_Lech_Tien'];
        }
        $bannerHasPaid = ($payInfo['da_thanh_toan'] > 0.01);
    ?>
    <div id="priceDiffPayBanner" style="background:#eff6ff;border:1.5px solid #93c5fd;border-radius:12px;padding:16px 20px;margin-bottom:16px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div style="color:#1e3a8a;font-size:14px;line-height:1.5;max-width:680px">
            <div style="font-weight:800;font-size:15px;margin-bottom:4px">
                <i class="fa-solid fa-building-columns" style="color:#1d4ed8"></i>
                <?= $bannerHasPaid ? 'Thanh toán phần chênh lệch / số tiền còn lại qua VNPAY' : 'Thanh toán đơn đặt phòng sau khi cập nhật ngày lưu trú qua VNPAY' ?>
            </div>
            <?php if ($bannerDateDiffAmt > 0.01): ?>
            <strong style="color:#b45309">+<?= formatPrice($bannerDateDiffAmt) ?> chênh lệch đổi ngày</strong>
            ·
            <?php endif; ?>
            Tổng cần thanh toán sau đổi ngày: <strong style="color:#dc2626;font-size:15.5px"><?= formatPrice($payInfo['con_lai']) ?></strong>
            <span style="font-size:12.5px;color:#334155">(<?= $bannerHasPaid ? ('đã thanh toán ' . formatPrice($payInfo['da_thanh_toan'])) : 'đơn chưa thanh toán trước đó' ?>)</span>.
            <span style="display:block;font-size:12.5px;color:#475569;margin-top:2px">Trạng thái thanh toán sẽ tự động cập nhật ngay khi cổng VNPAY xác nhận giao dịch thành công.</span>
        </div>
        <form method="POST" action="<?= BASE_URL ?>vnpay-create-payment.php" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id" value="<?= $id ?>">
            <input type="hidden" name="pay_type" value="full">
            <input type="hidden" name="from" value="detail">
            <button type="submit" class="btn btn-primary" style="background:#1d4ed8;border-color:#1d4ed8;font-weight:700">
                <i class="fa-solid fa-credit-card"></i> <?= $bannerHasPaid ? ('Thanh toán phần còn lại ' . formatPrice($payInfo['con_lai']) . ' qua VNPAY') : ('Thanh toán tổng ' . formatPrice($payInfo['con_lai']) . ' qua VNPAY') ?>
            </button>
        </form>
    </div>
    <?php endif; ?>
    <?php if ($msgReviewed): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($msgReviewed) ?></div>
    <?php endif; ?>
    <?php if ($msgError): ?>
    <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:14px 18px;margin-bottom:16px;color:#dc2626;display:flex;align-items:center;gap:10px">
        <i class="fa-solid fa-circle-exclamation"></i> <?= e($msgError) ?>
    </div>
    <?php endif; ?>

    <!-- Header trạng thái -->
    <div class="booking-detail-status user-card">
        <div class="bds-icon <?= $st['class'] ?>">
            <i class="fa-solid <?= $st['icon'] ?>"></i>
        </div>
        <div class="bds-info">
            <h2><?= $st['label'] ?></h2>
            <p>Mã đặt phòng BookingOne: <strong class="bo-col-code"><?= e($dp['Ma_Don_Dat_Phong']) ?></strong></p>
            <p>Mã xác nhận từ khách sạn:
                <?php if (!empty($dp['Ma_Xac_Nhan_Khach_San'])): ?>
                    <strong class="bo-col-code" style="color:var(--bo-primary,#0064D2);background:var(--bo-primary-soft,#EFF6FF);padding:2px 8px;border-radius:6px"><?= e($dp['Ma_Xac_Nhan_Khach_San']) ?></strong>
                <?php elseif (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy'): ?>
                    <span style="color:#64748b;font-weight:600">Không áp dụng (đơn đã hủy)</span>
                <?php else: ?>
                    <span style="color:#B45309;font-weight:600">Đang chờ khách sạn xác nhận &amp; cấp mã</span>
                <?php endif; ?>
            </p>
            <p>Ngày đặt: <?= dateVN($dp['Ngay_Tao']) ?></p>
        </div>
    </div>

    <div class="booking-detail-grid">

        <!-- Khách sạn -->
        <div class="user-card">
            <h3 class="user-card-title"><i class="fa-solid fa-hotel"></i> Khách sạn</h3>
            <div class="bd-hotel">
                <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], $dp['Ten_Tinh_Thanh']) ?>"
                     alt="<?= e($dp['Ten_Khach_San']) ?>" class="bd-hotel-img" style="aspect-ratio:4/3;object-fit:cover;object-position:center" loading="lazy" decoding="async">
                <div>
                    <h4><?= e($dp['Ten_Khach_San']) ?></h4>
                    <p><i class="fa-solid fa-location-dot"></i> <?= e($dp['Dia_Chi']) ?> · <?= e($dp['Ten_Tinh_Thanh']) ?></p>
                    <div class="bd-stars">
                        <?php for ($i=1;$i<=5;$i++): ?>
                        <i class="fa-solid fa-star <?= $i<=(int)$dp['So_Sao']?'star--on':'star--off' ?>"></i>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Thông tin lưu trú & các hạng phòng -->
        <div class="user-card">
            <h3 class="user-card-title">
                <i class="fa-regular fa-calendar"></i> Thông tin lưu trú
                <?php if (count($chiTietPhong) > 1): ?>
                <span style="background:#e0f2fe;color:#0369a1;font-size:11.5px;padding:2px 8px;border-radius:999px;margin-left:6px;font-weight:700"><?= count($chiTietPhong) ?> hạng phòng · <?= $tongSoPhongDat ?> phòng</span>
                <?php endif; ?>
            </h3>
            <div class="bd-info-grid">
                <div class="bd-info-item"><span>Nhận phòng</span><strong><?= dateVN($dp['Ngay_Nhan_Phong']) ?></strong></div>
                <div class="bd-info-item"><span>Trả phòng</span><strong><?= dateVN($dp['Ngay_Tra_Phong']) ?></strong></div>
                <div class="bd-info-item"><span>Số đêm</span><strong><?= (int)$dp['So_Dem'] ?> đêm</strong></div>
                <div class="bd-info-item"><span>Tổng số phòng</span><strong><?= $tongSoPhongDat ?> phòng</strong></div>
            </div>
            <?php if (!empty($chiTietPhong)): ?>
            <div style="margin-top:12px;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden">
                <?php foreach ($chiTietPhong as $idxCp => $cp):
                    $cpQty   = max(1, (int)($cp['So_Luong_Phong'] ?? 1));
                    $cpAdult = max(1, (int)($cp['So_Nguoi_Lon'] ?? 1));
                    $cpChild = max(0, (int)($cp['So_Tre_Em'] ?? 0));
                    $cpRate  = (float)($cp['Gia_Moi_Dem'] ?? 0);
                    $cpSub   = (float)($cp['Thanh_Tien'] ?? 0);
                ?>
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding:10px 12px;<?= $idxCp > 0 ? 'border-top:1px solid #f1f5f9;' : '' ?>background:<?= $idxCp % 2 === 0 ? '#f8fafc' : '#fff' ?>;font-size:13.5px">
                    <div>
                        <strong style="color:#0f172a"><?= e((string)$cp['Ten_Loai_Phong']) ?></strong>
                        <span style="color:#0284c7;font-weight:700"> × <?= $cpQty ?> phòng</span>
                        <div style="font-size:12px;color:#64748b;margin-top:2px">
                            <?= $cpAdult ?> người lớn<?= $cpChild > 0 ? (', ' . $cpChild . ' trẻ em') : '' ?>
                            <?= !empty($cp['Loai_Giuong']) ? (' · ' . e((string)$cp['Loai_Giuong'])) : '' ?>
                            <?= $cpRate > 0 ? (' · ' . formatPrice($cpRate) . '/phòng/đêm') : '' ?>
                        </div>
                    </div>
                    <strong style="color:#0f172a;white-space:nowrap"><?= formatPrice($cpSub) ?></strong>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($assignedRooms)): ?>
            <div style="margin-top:10px;padding:9px 12px;border-radius:8px;background:#f0fdf4;border:1px solid #bbf7d0;font-size:12.8px;color:#166534">
                <strong><i class="fa-solid fa-key"></i> Phòng thực tế đã bố trí:</strong>
                <?php
                $asgLabels = [];
                foreach ($assignedRooms as $ar) {
                    $asgLabels[] = 'Phòng ' . (string)$ar['So_Phong'] . (!empty($ar['Ten_Loai_Phong']) ? (' (' . (string)$ar['Ten_Loai_Phong'] . ')') : '');
                }
                echo e(implode(', ', $asgLabels));
                ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($guestList)): ?>
            <div style="margin-top:10px;padding:9px 12px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;font-size:12.5px;color:#334155">
                <strong><i class="fa-solid fa-id-card"></i> Khách lưu trú đăng ký (<?= count($guestList) ?>):</strong>
                <?php
                $guLabels = [];
                foreach ($guestList as $gu) {
                    $guLabels[] = trim((string)($gu['Ho_Ten'] ?? '')) . (!empty($gu['Quoc_Tich']) ? (' (' . (string)$gu['Quoc_Tich'] . ')') : '');
                }
                echo e(implode(', ', array_filter($guLabels)));
                ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- Người liên hệ -->
        <div class="user-card">
            <h3 class="user-card-title"><i class="fa-solid fa-user"></i> Người liên hệ</h3>
            <div class="bd-info-grid">
                <div class="bd-info-item"><span>Họ tên</span><strong><?= e($dp['Ten_Nguoi_Lien_He']) ?></strong></div>
                <div class="bd-info-item"><span>Email</span><strong><?= e($dp['Email_Lien_He']) ?></strong></div>
                <div class="bd-info-item"><span>Điện thoại</span><strong><?= e($dp['So_Dien_Thoai_Lien_He']) ?></strong></div>
                <?php
                // [OBS-CUST-BC174-01] Ẩn thẻ kỹ thuật nội bộ [LOYALTY_REDEEM:...] khỏi mục Yêu cầu đặc biệt hiển thị cho khách
                $visibleSpecialReq = trim((string)preg_replace('/(?:\s*\|\s*)?\[LOYALTY_REDEEM:[^\]]*\](?:\s*\|\s*)?/i', ' | ', (string)($dp['Yeu_Cau_Dac_Biet'] ?? '')));
                $visibleSpecialReq = trim($visibleSpecialReq, " \t\n\r\0\x0B|");
                if ($visibleSpecialReq !== ''):
                ?>
                <div class="bd-info-item bd-info-item--full"><span>Yêu cầu đặc biệt</span><strong><?= e($visibleSpecialReq) ?></strong></div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Thanh toán -->
        <div class="user-card">
            <h3 class="user-card-title"><i class="fa-solid fa-receipt"></i> Thanh toán</h3>
            <div class="bd-payment">
                <div class="bd-pay-row"><span>Tạm tính phòng</span><span><?= formatPrice($dp['Tam_Tinh']) ?></span></div>
                <?php if (!empty($chiTietDichVu)): ?>
                <div class="bd-pay-row"><span>Dịch vụ đi kèm (<?= count($chiTietDichVu) ?>)</span><span><?= formatPrice($tongTienDichVu) ?></span></div>
                <div style="margin:6px 0 8px;padding:8px 10px;background:#f8fafc;border-radius:8px;border:1px solid #e2e8f0;font-size:12.5px">
                    <?php foreach ($chiTietDichVu as $dv): ?>
                    <div style="display:flex;justify-content:space-between;gap:8px;padding:3px 0">
                        <span><?= e($dv['Ten_Dich_Vu']) ?> × <?= (int)$dv['So_Luong'] ?> <?= e($dv['Don_Vi_Tinh']) ?></span>
                        <strong><?= (float)$dv['Thanh_Tien'] == 0.0 ? 'Miễn phí (0 ₫)' : formatPrice((float)$dv['Thanh_Tien']) ?></strong>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if ($dp['So_Tien_Giam'] > 0):
                    $dpDiscountLabel = trim((string)($dp['Ma_Code_Giam_Gia'] ?? ''));
                    if (strcasecmp($dpDiscountLabel, 'DIEM_THUONG') === 0) {
                        $dpDiscountLabel = 'Điểm thưởng BookingOne';
                    }
                ?>
                <div class="bd-pay-row"><span>Giảm giá<?= $dpDiscountLabel !== '' ? ' (' . e($dpDiscountLabel) . ')' : '' ?></span><span style="color:#15803D">-<?= formatPrice($dp['So_Tien_Giam']) ?></span></div>
                <?php endif; ?>
                <?php if ($loyaltyRedeemedPts > 0 || $loyaltyDiscountAmt > 0.01): ?>
                <div class="bd-pay-row">
                    <span>Đổi điểm thưởng (<?= number_format($loyaltyRedeemedPts) ?> điểm)</span>
                    <span style="color:#7c3aed;font-weight:600"><?= $loyaltyDiscountAmt > 0.01 ? ('-' . formatPrice($loyaltyDiscountAmt)) : (number_format($loyaltyRedeemedPts) . ' điểm') ?></span>
                </div>
                <?php endif; ?>
                <?php if ($loyaltyEarnedPts > 0): ?>
                <div class="bd-pay-row">
                    <span>Điểm thưởng tích lũy</span>
                    <span style="color:#0284c7;font-weight:600">+<?= number_format($loyaltyEarnedPts) ?> điểm</span>
                </div>
                <?php endif; ?>
                <?php if ($loyaltyRefundedPts > 0): ?>
                <div class="bd-pay-row">
                    <span>Điểm thưởng đã hoàn lại khi hủy</span>
                    <span style="color:#16a34a;font-weight:600">+<?= number_format($loyaltyRefundedPts) ?> điểm</span>
                </div>
                <?php endif; ?>
                <?php
                $thuePhiDetail = (isset($dp['Thue_Phi']) && (float)$dp['Thue_Phi'] > 0.01)
                    ? (float)$dp['Thue_Phi']
                    : max(0.0, round((float)$dp['Tong_Tien'] - ((float)$dp['Tam_Tinh'] + $tongTienDichVu - (float)($dp['So_Tien_Giam'] ?? 0)), 2));
                if ($thuePhiDetail > 0.01):
                ?>
                <div class="bd-pay-row"><span>Thuế VAT &amp; phí dịch vụ</span><span><?= formatPrice($thuePhiDetail) ?></span></div>
                <?php endif; ?>
                <div class="bd-pay-row bd-pay-total"><span>Tổng tiền đặt phòng<?= $latestDateChange ? ' (mới)' : '' ?></span><span><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></span></div>
                <?php if (!empty($dp['Chinh_Sach_Coc_Ap_Dung'])):
                    require_once __DIR__ . '/includes/deposit-policy-functions.php';
                    $snapHuyArr = !empty($dp['Snapshot_Chinh_Sach_Huy']) ? json_decode((string)$dp['Snapshot_Chinh_Sach_Huy'], true) : null;
                    $isCancelledOrder = (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
                    $isPaidInFull = (!$isCancelledOrder && ((float)($payInfo['con_lai'] ?? 0) <= 0.01) && ((float)($payInfo['da_thanh_toan'] ?? 0) > 0.01));
                ?>
                <?php if (!$isPaidInFull): ?>
                <div class="bd-pay-row">
                    <span>Số tiền đặt cọc / trả trước (<?= e($payInfo['deposit_vn_short']) ?>)</span>
                    <span class="bo-tabular" style="color:<?= $isCancelledOrder ? '#64748b' : 'var(--bo-primary,#0064D2)' ?>;font-weight:700"><?= formatPrice($payInfo['so_tien_can_coc']) ?></span>
                </div>
                <?php if (!$isCancelledOrder && $payInfo['status'] !== 'dat_coc' && $payInfo['da_thanh_toan'] <= 0.01 && $payInfo['so_tien_can_coc'] > 0.01 && ($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit'): ?>
                <div class="bd-pay-row">
                    <span style="color:#1e3a8a;font-weight:600">Tiền cần chuyển qua VNPAY</span>
                    <span style="color:#1d4ed8;font-weight:700"><?= formatPrice($payInfo['so_tien_can_coc']) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!$isCancelledOrder && !empty($dp['Thoi_Han_Thanh_Toan_Coc']) && $payInfo['status'] !== 'dat_coc' && $payInfo['da_thanh_toan'] <= 0.01): ?>
                <div class="bd-pay-row" style="font-size:12.5px;color:#b45309">
                    <span>Thời hạn thanh toán cọc</span>
                    <span style="font-weight:600"><?= e(date('H:i d/m/Y', strtotime((string)$dp['Thoi_Han_Thanh_Toan_Coc']))) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($dp['Thoi_Diem_Thanh_Toan_Con_Lai'])): ?>
                <div class="bd-pay-row" style="font-size:12.5px;color:#475569">
                    <span>Thời hạn thanh toán phần còn lại</span>
                    <span><?= e(getBalanceTimingLabel((string)$dp['Thoi_Diem_Thanh_Toan_Con_Lai'])) ?></span>
                </div>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (is_array($snapHuyArr) && !empty($snapHuyArr['summary'])): ?>
                <div class="bd-pay-row" style="font-size:12px;color:#475569">
                    <span>Chính sách hoàn/hủy đã khóa</span>
                    <span style="text-align:right;max-width:62%"><?= e((string)$snapHuyArr['summary']) ?></span>
                </div>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($payInfo['giam_nghia_vu_hoan'] > 0): ?>
                <div class="bd-pay-row"><span>Bồi thường / Giảm trừ nghĩa vụ đã hoàn</span><span style="color:#0284c7;font-weight:600">-<?= formatPrice($payInfo['giam_nghia_vu_hoan']) ?></span></div>
                <div class="bd-pay-row"><span>Nghĩa vụ thanh toán sau điều chỉnh</span><strong><?= formatPrice($payInfo['nghia_vu_phai_thu']) ?></strong></div>
                <?php endif; ?>

                <div class="bd-pay-row" style="margin-top:8px;padding-top:8px;border-top:1px dashed #e2e8f0">
                    <span><?= $payInfo['status'] === 'dat_coc' ? ('Số tiền đã đặt cọc (' . e($payInfo['deposit_vn_short']) . ')') : ('Đã thanh toán' . ($completedRefunded > 0 ? ' (ròng)' : '')) ?></span>
                    <span style="color:#16a34a;font-weight:700"><?= formatPrice($payInfo['da_thanh_toan']) ?></span>
                </div>
                <?php if ($completedRefunded > 0): ?>
                <div class="bd-pay-row" style="font-size:12px;color:#64748b">
                    <span>Chi tiết (Đã thu − Đã hoàn)</span>
                    <span><?= formatPrice($confirmedPaid) ?> − <?= formatPrice($completedRefunded) ?></span>
                </div>
                <?php endif; ?>
                <?php $isCancelledDetail = (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy'); ?>
                <?php if ($payInfo['tra_du'] > 0): ?>
                <div class="bd-pay-row">
                    <span>Số tiền trả dư</span>
                    <span style="color:#0284c7;font-weight:700"><?= formatPrice($payInfo['tra_du']) ?></span>
                </div>
                <?php elseif (!$isCancelledDetail): ?>
                <div class="bd-pay-row">
                    <span>Số tiền còn lại cần thanh toán</span>
                    <span style="color:#ea580c;font-weight:700"><?= formatPrice($payInfo['con_lai']) ?></span>
                </div>
                <?php endif; ?>

                <div class="bd-pay-row" style="margin-top:8px">
                    <span>Trạng thái thanh toán</span>
                    <?php if ($isCancelledDetail && $payInfo['da_thanh_toan'] <= 0.01 && ($payInfo['status'] ?? '') !== 'hoan_tien'): ?>
                    <span class="booking-status-badge status--cancelled">Đã hủy — Chưa phát sinh thanh toán</span>
                    <?php else: ?>
                    <span class="booking-status-badge <?= e($payInfo['class']) ?>">
                        <?= e($payInfo['label']) ?>
                    </span>
                    <?php endif; ?>
                </div>
                <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy' && !empty($dp['Ghi_Chu_Xac_Nhan_Khach_San'])): ?>
                <div style="margin-top:10px;padding:10px 12px;border-radius:8px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px">
                    <i class="fa-solid fa-circle-info"></i>
                    <strong>Thông tin hủy / từ chối:</strong> <?= e((string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) ?>
                </div>
                <?php endif; ?>
                <?php if ($latestDateChange || $latestRefund || $payInfo['giam_nghia_vu_hoan'] > 0 || ($payInfo['tong_phai_thanh_toan'] <= 0.01 && (float)($dp['So_Tien_Giam'] ?? 0) > 0.01) || $payInfo['diff_status'] !== 'settled'): ?>
                <div class="bd-pay-row">
                    <span>Xử lý chênh lệch</span>
                    <span style="font-size:12.5px;font-weight:600;color:<?= $payInfo['tra_du'] > 0 ? '#0284c7' : ($payInfo['con_lai'] > 0 ? '#ea580c' : '#16a34a') ?>">
                        <?= e($payInfo['diff_label']) ?>
                        <?php if ($latestRefund):
                            $rfStLabel = match ((string)$latestRefund['Trang_Thai']) {
                                'cho_xu_ly'     => 'Chờ xử lý hoàn tiền',
                                'da_chap_thuan' => 'Đã chấp thuận (Chờ chi)',
                                'da_hoan_tien'  => 'Đã hoàn tiền thành công',
                                'tu_choi'       => 'Từ chối hoàn tiền',
                                default         => (string)$latestRefund['Trang_Thai'],
                            };
                        ?>
                            (Yêu cầu hoàn #<?= (int)$latestRefund['Ma_Hoan_Tien'] ?>: <?= e($rfStLabel) ?> · <?= formatPrice((float)$latestRefund['So_Tien_De_Nghi']) ?>)
                        <?php endif; ?>
                    </span>
                </div>
                <?php endif; ?>

                <?php if ($thanhToan):
                    $gwCustomerLabel = str_ireplace('VNPAY Sandbox', 'Cổng thanh toán VNPAY', getPaymentGatewayLabel((string)($thanhToan['Cong_Thanh_Toan'] ?? '')));
                ?>
                <div class="bd-pay-row">
                    <span>Phương thức</span>
                    <span style="color:#64748b;font-size:13px">
                        <?= e($gwCustomerLabel) ?>
                    </span>
                </div>
                <?php if (!empty($thanhToan['Ma_Giao_Dich'])): ?>
                <div class="bd-pay-row">
                    <span>Mã giao dịch gần nhất</span>
                    <span class="bo-col-code" style="color:#475569;font-size:12.5px"><?= e($thanhToan['Ma_Giao_Dich']) ?></span>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <?php if (!empty($danhSachThanhToan)):
                    $txPrimaryList = [];
                    $txCancelledList = [];
                    foreach ($danhSachThanhToan as $txItem) {
                        $txSt = strtolower(trim((string)($txItem['Trang_Thai'] ?? '')));
                        if (in_array($txSt, ['that_bai', 'da_huy', 'het_han'], true)) {
                            $txCancelledList[] = $txItem;
                        } else {
                            $txPrimaryList[] = $txItem;
                        }
                    }
                    $txVisibleList = !empty($txPrimaryList) ? $txPrimaryList : $danhSachThanhToan;
                    $txCollapsedList = !empty($txPrimaryList) ? $txCancelledList : [];
                ?>
                <div style="margin-top:10px;padding:8px 10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:12px">
                    <div id="paymentHistory" style="font-weight:700;color:#334155;margin-bottom:5px">Lịch sử giao dịch thanh toán (<?= count($txVisibleList) ?>):</div>
                    <?php foreach ($txVisibleList as $txRow):
                        $txMeta = getTransactionStatusMeta((string)($txRow['Trang_Thai'] ?? ''));
                        $txMetaLabel = str_replace('Chờ xác nhận IPN', 'Chờ xác nhận thanh toán', (string)($txMeta['label'] ?? ''));
                    ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;padding:4px 0;border-bottom:1px dashed #e2e8f0">
                        <div>
                            <code class="bo-col-code" style="font-size:11.5px;color:#0f172a"><?= e((string)($txRow['Ma_Giao_Dich'] ?: '#' . (int)$txRow['Ma_Thanh_Toan'])) ?></code>
                            <span class="bo-tabular" style="color:#64748b">· <?= formatPrice((float)$txRow['So_Tien']) ?></span>
                        </div>
                        <span class="booking-status-badge <?= e($txMeta['class']) ?>" style="font-size:11px;padding:2px 7px"><?= e($txMetaLabel) ?></span>
                    </div>
                    <?php endforeach; ?>
                    <?php if (!empty($txCollapsedList)): ?>
                    <details style="margin-top:6px">
                        <summary style="cursor:pointer;color:#64748b;font-size:11.5px;user-select:none">Xem thêm <?= count($txCollapsedList) ?> lượt thử đã hủy / chưa hoàn tất</summary>
                        <div style="margin-top:4px;opacity:0.85">
                        <?php foreach ($txCollapsedList as $txRow):
                            $txMeta = getTransactionStatusMeta((string)($txRow['Trang_Thai'] ?? ''));
                            $txMetaLabel = str_replace('Chờ xác nhận IPN', 'Chờ xác nhận thanh toán', (string)($txMeta['label'] ?? ''));
                        ?>
                            <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;padding:4px 0;border-bottom:1px dashed #e2e8f0">
                                <div>
                                    <code class="bo-col-code" style="font-size:11.5px;color:#475569"><?= e((string)($txRow['Ma_Giao_Dich'] ?: '#' . (int)$txRow['Ma_Thanh_Toan'])) ?></code>
                                    <span class="bo-tabular" style="color:#64748b">· <?= formatPrice((float)$txRow['So_Tien']) ?></span>
                                </div>
                                <span class="booking-status-badge <?= e($txMeta['class']) ?>" style="font-size:11px;padding:2px 7px"><?= e($txMetaLabel) ?></span>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </details>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php
                $vnpErrGet = trim((string)($_GET['vnpay_error'] ?? ''));
                if ($vnpErrGet !== ''):
                ?>
                <div style="margin-top:10px;padding:10px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:12.5px;color:#92400e">
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <?php if ($vnpErrGet === 'deposit_already_paid'): ?>
                        Đơn đặt phòng đã được xác nhận đặt cọc — hệ thống chặn thanh toán trùng.
                    <?php elseif ($vnpErrGet === 'duplicate_submit'): ?>
                        Vui lòng chờ vài giây trước khi tạo phiên thanh toán VNPAY mới.
                    <?php elseif ($vnpErrGet === 'not_configured'): ?>
                        Cổng thanh toán trực tuyến tạm thời chưa sẵn sàng. Vui lòng thử lại sau hoặc liên hệ hỗ trợ.
                    <?php else: ?>
                        Không thể khởi tạo phiên thanh toán VNPAY lúc này. Vui lòng thử lại sau.
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($payInfo['con_lai'] > 0.01 && in_array($dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong'], true)): ?>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
                    <?php if ($payInfo['status'] !== 'dat_coc' && $payInfo['da_thanh_toan'] <= 0.01 && $payInfo['so_tien_can_coc'] > 0.01 && ($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit'): ?>
                    <form method="POST" action="<?= BASE_URL ?>vnpay-create-payment.php" style="display:inline-block;margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                        <input type="hidden" name="booking_id" value="<?= $id ?>">
                        <input type="hidden" name="pay_type" value="deposit">
                        <input type="hidden" name="from" value="detail">
                        <button type="submit" class="btn btn-primary btn-sm" style="background:#1d4ed8;border-color:#1d4ed8">
                            <i class="fa-solid fa-building-columns"></i> Đặt cọc <?= formatPrice($payInfo['so_tien_can_coc']) ?> qua VNPAY
                        </button>
                    </form>
                    <?php endif; ?>
                    <?php if (($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit' || $payInfo['da_thanh_toan'] > 0.01): ?>
                    <form method="POST" action="<?= BASE_URL ?>vnpay-create-payment.php" style="display:inline-block;margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                        <input type="hidden" name="booking_id" value="<?= $id ?>">
                        <input type="hidden" name="pay_type" value="full">
                        <input type="hidden" name="from" value="detail">
                        <button type="submit" class="btn btn-outline btn-sm" style="border-color:#0e7490;color:#0e7490">
                            <i class="fa-solid fa-credit-card"></i> <?= $payInfo['da_thanh_toan'] > 0.01 ? 'Thanh toán còn lại ' . formatPrice($payInfo['con_lai']) . ' qua VNPAY' : 'Thanh toán ' . formatPrice($payInfo['con_lai']) . ' qua VNPAY' ?>
                        </button>
                    </form>
                    <?php endif; ?>
                    <?php if (!empty($latestVnpayTx) && ($latestVnpayTx['Trang_Thai'] ?? '') === 'cho_thanh_toan'): ?>
                    <form method="POST" action="<?= BASE_URL ?>vnpay-query-status.php" style="display:inline-block;margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                        <input type="hidden" name="booking_id" value="<?= $id ?>">
                        <input type="hidden" name="txn_ref" value="<?= e((string)($latestVnpayTx['Ma_Giao_Dich'] ?? '')) ?>">
                        <input type="hidden" name="from" value="detail">
                        <button type="submit" class="btn btn-outline btn-sm" style="border-color:#475569;color:#334155">
                            <i class="fa-solid fa-magnifying-glass-dollar" aria-hidden="true"></i> Kiểm tra lại trạng thái thanh toán
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php if ($qdrFlashDetail !== ''): ?>
                <div style="margin-top:10px;padding:9px 12px;border-radius:8px;background:#f8fafc;border:1px solid #cbd5e1;font-size:12.5px;color:#334155">
                    <i class="fa-solid fa-circle-info" style="color:#0284c7"></i> <?= e($qdrFlashDetail) ?>
                </div>
                <?php endif; ?>
                <?php elseif ($payInfo['tra_du'] > 0.01): ?>
                <div style="margin-top:12px;padding:10px 12px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;font-size:12.5px;color:#0369a1">
                    <i class="fa-solid fa-rotate-left"></i> Đơn đang có khoản trả dư <strong><?= formatPrice($payInfo['tra_du']) ?></strong>.
                    <a href="<?= BASE_URL ?>hoan-tien.php" style="color:#0284c7;font-weight:700;text-decoration:underline">Theo dõi hoàn tiền</a>
                </div>
                <?php endif; ?>
            </div>
        </div>

    </div>

    <?php if (!empty($dateChangeRequests)): ?>
    <!-- [BC174 WR-POST-006] Trạng thái & lịch sử yêu cầu đổi ngày lưu trú (YEU_CAU_DOI_NGAY) -->
    <div class="user-card" id="rescheduleRequestsCard" style="border:1.5px solid <?= $activePendingDateChange ? '#f59e0b' : '#cbd5e1' ?>">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
            <h3 class="user-card-title" style="margin:0;color:#0f172a">
                <i class="fa-solid fa-calendar-days" style="color:#0194f3"></i>
                Yêu cầu đổi ngày lưu trú (<?= count($dateChangeRequests) ?>)
            </h3>
            <?php if ($activePendingDateChange): ?>
            <span class="booking-status-badge status--pending"><i class="fa-solid fa-clock"></i> Đang có yêu cầu chờ KS duyệt</span>
            <?php endif; ?>
        </div>
        <div style="display:flex;flex-direction:column;gap:10px">
            <?php foreach ($dateChangeRequests as $dcItem):
                $dcId   = (int)$dcItem['Ma_Yeu_Cau_Doi_Ngay'];
                $dcSt   = (string)($dcItem['Trang_Thai'] ?? 'cho_duyet');
                $dcMeta = function_exists('boGetDateChangeRequestStatusMeta')
                    ? boGetDateChangeRequestStatusMeta($dcSt)
                    : ['label' => $dcSt, 'short_label' => $dcSt, 'icon' => 'fa-clock', 'bg' => '#f8fafc', 'border' => '#cbd5e1', 'color' => '#334155'];
                $dcDiff = (float)($dcItem['Chenh_Lech_Tien'] ?? 0);
                $dcDue  = (float)($dcItem['Con_Thieu_Sau_Doi'] ?? 0);
                $dcOver = (float)($dcItem['Tra_Du_Sau_Doi'] ?? 0);
            ?>
            <div style="background:<?= e($dcMeta['bg']) ?>;border:1px solid <?= e($dcMeta['border']) ?>;border-radius:10px;padding:12px 14px">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap">
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px">
                            <strong style="color:#0f172a">Yêu cầu #<?= $dcId ?></strong>
                            <span style="display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:#fff;color:<?= e($dcMeta['color']) ?>;border:1px solid <?= e($dcMeta['border']) ?>">
                                <i class="fa-solid <?= e($dcMeta['icon']) ?>"></i> <?= e($dcMeta['short_label']) ?>
                            </span>
                            <span style="font-size:12px;color:#64748b">Gửi lúc <?= date('d/m/Y H:i', strtotime((string)$dcItem['Ngay_Tao'])) ?></span>
                        </div>
                        <div style="font-size:13.5px;color:#334155">
                            Lịch cũ: <span><?= dateVN((string)$dcItem['Ngay_Nhan_Cu']) ?> → <?= dateVN((string)$dcItem['Ngay_Tra_Cu']) ?> (<?= (int)$dcItem['So_Dem_Cu'] ?> đêm)</span>
                            &nbsp;⇒&nbsp;
                            Lịch mới: <strong style="color:#0194f3"><?= dateVN((string)$dcItem['Ngay_Nhan_Moi']) ?> → <?= dateVN((string)$dcItem['Ngay_Tra_Moi']) ?> (<?= (int)$dcItem['So_Dem_Moi'] ?> đêm)</strong>
                        </div>
                        <div style="font-size:13px;color:#334155;margin-top:4px">
                            Tổng tiền đơn: <strong><?= formatPrice((float)$dcItem['Tong_Tien_Cu']) ?></strong> → <strong><?= formatPrice((float)$dcItem['Tong_Tien_Moi']) ?></strong>
                            · <strong style="color:<?= $dcDiff > 0.01 ? '#b45309' : ($dcDiff < -0.01 ? '#15803d' : '#475569') ?>"><?= $dcDiff > 0.01 ? '+' : '' ?><?= formatPrice($dcDiff) ?> chênh lệch đổi ngày</strong>
                            <?php if ($dcSt === 'cho_duyet' && !empty($dcItem['Han_Xu_Ly'])): ?>
                            · Hạn xét duyệt: <strong><?= date('H:i d/m/Y', strtotime((string)$dcItem['Han_Xu_Ly'])) ?></strong>
                            <?php endif; ?>
                        </div>
                        <?php
                        $dcPaidSnap = max(0.0, (float)($dcItem['Da_Thanh_Toan_Luc_Gui'] ?? 0));
                        if ($dcSt === 'cho_duyet' && $dcDue > 0.01):
                        ?>
                        <div style="margin-top:4px;font-size:12.5px;color:#92400e">
                            <i class="fa-solid fa-calculator"></i>
                            Dự kiến khi được duyệt:
                            <?php if ($dcDiff > 0.01): ?>
                            <strong>+<?= formatPrice($dcDiff) ?> chênh lệch đổi ngày</strong> ·
                            <?php endif; ?>
                            Tổng cần thanh toán sau đổi ngày: <strong><?= formatPrice($dcDue) ?></strong>
                            <span style="color:#64748b">(<?= $dcPaidSnap > 0.01 ? ('đã thanh toán ' . formatPrice($dcPaidSnap)) : 'đơn chưa thanh toán' ?>)</span>.
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($dcItem['Ly_Do_Khach'])): ?>
                        <div style="font-size:12.5px;color:#475569;margin-top:4px">
                            <strong>Lý do của bạn:</strong> <?= e((string)$dcItem['Ly_Do_Khach']) ?>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($dcItem['Ly_Do_Xu_Ly'])): ?>
                        <div style="font-size:12.5px;color:#0f172a;margin-top:3px">
                            <strong>Phản hồi xử lý:</strong> <?= e((string)$dcItem['Ly_Do_Xu_Ly']) ?>
                            <?php if (!empty($dcItem['Ngay_Xu_Ly'])): ?>
                            <span style="color:#64748b"> (<?= date('d/m/Y H:i', strtotime((string)$dcItem['Ngay_Xu_Ly'])) ?>)</span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($dcSt === 'da_duyet' && $dcDiff > 0.01 && $payInfo['con_lai'] > 0.01): ?>
                        <div style="margin-top:6px;font-size:12.5px;color:#1d4ed8;font-weight:700">
                            <i class="fa-solid fa-credit-card"></i>
                            Yêu cầu đã được duyệt (<span style="color:#b45309">+<?= formatPrice($dcDiff) ?> chênh lệch đổi ngày</span>).
                            Tổng cần thanh toán sau đổi ngày: <strong><?= formatPrice($payInfo['con_lai']) ?></strong>
                            <span style="font-weight:500;color:#475569">(<?= $payInfo['da_thanh_toan'] > 0.01 ? ('đã thanh toán ' . formatPrice($payInfo['da_thanh_toan'])) : 'đơn chưa thanh toán' ?>)</span> — thanh toán qua VNPAY ở khung phía trên.
                        </div>
                        <?php elseif ($dcSt === 'da_duyet' && $dcOver > 0.01): ?>
                        <div style="margin-top:6px;font-size:12.5px;color:#0369a1;font-weight:600">
                            <i class="fa-solid fa-rotate-left"></i>
                            Phát sinh khoản trả dư <?= formatPrice($dcOver) ?> đã được ghi nhận vào hàng đợi hoàn tiền.
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php if ($dcSt === 'cho_duyet'): ?>
                    <form method="POST" action="<?= BASE_URL ?>xu-ly-doi-ngay-dat-phong.php" style="margin:0" data-bo-double-submit-guard="1">
                        <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                        <input type="hidden" name="action" value="cancel_date_change_request">
                        <input type="hidden" name="booking_id" value="<?= $id ?>">
                        <input type="hidden" name="request_id" value="<?= $dcId ?>">
                        <input type="hidden" name="from" value="detail">
                        <button type="submit" class="btn btn-sm" style="background:var(--bo-danger,#B91C1C);color:#fff;border:none;font-weight:600">
                            <i class="fa-solid fa-ban"></i> Hủy yêu cầu đổi ngày
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ((int)($incidentalSummary['count'] ?? 0) > 0): ?>
    <!-- [BC173 WR-HA-019] Chi phí phát sinh tại khách sạn (tách biệt khỏi tiền phòng OTA & HOA_HONG_DON) -->
    <div class="user-card" id="incidentalChargesCard">
        <h3 class="user-card-title" style="color:#9a3412">
            <i class="fa-solid fa-receipt"></i> Chi phí phát sinh tại khách sạn (<?= (int)$incidentalSummary['count'] ?> mục)
        </h3>
        <p style="font-size:12.8px;color:#64748b;margin:0 0 12px">
            Các khoản phụ thu phát sinh trong quá trình lưu trú (minibar, giặt ủi, phụ thu tại quầy...) được khách sạn quyết toán riêng, tách biệt khỏi tổng tiền đặt phòng.
        </p>
        <div style="border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;margin-bottom:10px">
            <?php foreach ($incidentalSummary['items'] as $idxInc => $inc):
                $incBadgeBg = $inc['Trang_Thai_Key'] === 'paid' ? '#dcfce7' : ($inc['Trang_Thai_Key'] === 'waived' ? '#f1f5f9' : '#fef3c7');
                $incBadgeFg = $inc['Trang_Thai_Key'] === 'paid' ? '#15803d' : ($inc['Trang_Thai_Key'] === 'waived' ? '#475569' : '#b45309');
            ?>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 14px;<?= $idxInc > 0 ? 'border-top:1px solid #f1f5f9;' : '' ?>font-size:13.5px">
                <div>
                    <strong style="color:#0f172a"><?= e((string)$inc['Mo_Ta']) ?></strong>
                    <div style="font-size:11.8px;color:#64748b;margin-top:2px">
                        Ghi nhận: <?= e(date('d/m/Y H:i', strtotime((string)$inc['Ngay_Tao']))) ?>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;justify-content:flex-end">
                    <span style="padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:<?= $incBadgeBg ?>;color:<?= $incBadgeFg ?>">
                        <?= e((string)$inc['Trang_Thai_Label']) ?>
                    </span>
                    <strong style="color:#0f172a"><?= formatPrice((float)$inc['So_Tien']) ?></strong>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;padding:10px 14px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;font-size:13.5px">
            <span>
                Đã thu tại quầy: <strong style="color:#15803d"><?= formatPrice((float)$incidentalSummary['paid_at_desk']) ?></strong> ·
                Chưa thu: <strong style="color:#b45309"><?= formatPrice((float)$incidentalSummary['unpaid']) ?></strong>
                <?php if ((float)$incidentalSummary['waived'] > 0.01): ?>
                · Miễn phí: <strong><?= formatPrice((float)$incidentalSummary['waived']) ?></strong>
                <?php endif; ?>
            </span>
            <span>
                Tổng cộng lưu trú (Tiền đặt phòng + phát sinh):
                <strong class="bo-tabular" style="color:#9a3412"><?= formatPrice(round($payInfo['tong_phai_thanh_toan'] + (float)$incidentalSummary['total'], 2)) ?></strong>
            </span>
        </div>
    </div>
    <?php endif; ?>

    <!-- Card đánh giá -->
    <?php if ($isCompleted): ?>
    <div class="user-card booking-review-card">
        <?php if ($canReview): ?>
        <div class="brc-prompt">
            <div class="brc-icon"><i class="fa-solid fa-star"></i></div>
            <div class="brc-text">
                <strong>Bạn đã hoàn tất lưu trú!</strong>
                <p>Hãy chia sẻ trải nghiệm của bạn để giúp những khách hàng khác.</p>
            </div>
            <a href="<?= BASE_URL ?>danh-gia.php?booking_id=<?= $id ?>" class="btn booking-review-action">
                <i class="fa-solid fa-star"></i> Đánh giá khách sạn
            </a>
        </div>
        <?php elseif (is_array($daDanhGia)): ?>
        <div class="brc-done">
            <div class="brc-done-score">
                <span><?= (int)($daDanhGia['So_Diem'] ?? 0) ?></span>
                <small>/ <?= (int)($daDanhGia['Thang_Diem'] ?? 10) ?></small>
            </div>
            <div class="brc-done-info">
                <strong><i class="fa-solid fa-circle-check"></i> Bạn đã đánh giá khách sạn này</strong>
                <?php if (!empty($daDanhGia['Tieu_De'])): ?>
                <p class="brc-title">"<?= e((string)$daDanhGia['Tieu_De']) ?>"</p>
                <?php endif; ?>
                <?php if (!empty($daDanhGia['Noi_Dung'])):
                    $reviewText = (string)$daDanhGia['Noi_Dung'];
                ?>
                <p class="brc-content"><?= e(mb_strlen($reviewText, 'UTF-8') > 160 ? mb_substr($reviewText, 0, 160, 'UTF-8') . '...' : $reviewText) ?></p>
                <?php endif; ?>
                <?php if (!empty($daDanhGia['Ngay_Tao'])): ?>
                <span class="brc-date"><i class="fa-regular fa-clock"></i> <?= dateVN($daDanhGia['Ngay_Tao']) ?></span>
                <?php endif; ?>
                <?php if (!empty($daDanhGia['Phan_Hoi_Khach_San'])): ?>
                <div style="margin-top:8px;padding:8px 12px;border-radius:8px;background:#f0f9ff;border:1px solid #bae6fd;font-size:12.5px;color:#0f172a">
                    <strong style="color:#0369a1"><i class="fa-solid fa-reply"></i> Phản hồi từ khách sạn:</strong>
                    <span><?= e((string)$daDanhGia['Phan_Hoi_Khach_San']) ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Thao tác -->
    <div class="booking-action-bar" id="cancel">
        <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="btn btn-outline-primary">
            <i class="fa-solid fa-arrow-left"></i> Quay lại
        </a>
        <a href="<?= BASE_URL ?>in-phieu-dat-phong.php?id=<?= $id ?>" target="_blank"
           class="btn btn-outline-primary">
            <i class="fa-solid fa-print"></i> In phiếu
        </a>
        <?php if ($canChangeDate): ?>
        <a href="<?= BASE_URL ?>doi-ngay-dat-phong.php?id=<?= $id ?>" class="btn btn-outline-primary"
           style="border-color:#0194f3;color:#0194f3">
            <i class="fa-solid fa-calendar-days"></i> Đổi ngày
        </a>
        <?php endif; ?>
        <?php if ($canExtend): ?>
        <a href="<?= BASE_URL ?>gia-han-phong.php?id=<?= $id ?>" class="btn btn-primary">
            <i class="fa-solid fa-calendar-plus"></i> Gia hạn phòng
        </a>
        <?php endif; ?>
        <?php if ($canReview): ?>
        <a href="<?= BASE_URL ?>danh-gia.php?booking_id=<?= $id ?>" class="btn booking-review-action">
            <i class="fa-solid fa-star"></i> Đánh giá khách sạn
        </a>
        <?php elseif ($isCompleted && $daDanhGia): ?>
        <span class="booking-reviewed-badge">
            <i class="fa-solid fa-circle-check"></i> Đã đánh giá
        </span>
        <?php endif; ?>
        <?php if ($canCancel): ?>
        <button type="button" id="btnOpenCancelModal" data-cancel-modal-action="open" class="btn" style="background:var(--bo-danger,#B91C1C);color:#fff;border:none">
            <i class="fa-solid fa-ban"></i> Hủy đặt phòng
        </button>
        <?php endif; ?>
    </div>

</main>
</div>
</div>
</div>

<?php if ($canCancel && $refundInfo): ?>
<!-- ── Modal xác nhận hủy ──────────────────────────────────────────────────── -->
<div id="cancelModal" role="dialog" aria-modal="true" aria-labelledby="cancelModalTitle" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;align-items:center;justify-content:center;padding:16px;overflow-y:auto;max-height:100vh">
    <div style="background:#fff;border-radius:16px;max-width:480px;width:100%;max-height:90vh;overflow-y:auto;margin:auto;box-shadow:0 8px 40px rgba(0,0,0,.18)">

        <!-- Header modal -->
        <div style="background:#fef2f2;padding:20px 24px 16px;border-bottom:1px solid #fecaca;display:flex;align-items:center;gap:12px">
            <div style="width:44px;height:44px;background:#fee2e2;border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0">
                <i class="fa-solid fa-ban" style="color:#B91C1C;font-size:18px" aria-hidden="true"></i>
            </div>
            <div>
                <h3 id="cancelModalTitle" style="margin:0;font-size:17px;color:#1e293b">Xác nhận hủy đặt phòng</h3>
                <p style="margin:2px 0 0;font-size:13px;color:#64748b">Mã đặt phòng: <strong><?= e($dp['Ma_Don_Dat_Phong']) ?></strong></p>
            </div>
            <button type="button" data-cancel-modal-action="close" aria-label="Đóng"
                    style="margin-left:auto;background:none;border:none;cursor:pointer;color:#94a3b8;font-size:20px;line-height:1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Thông tin phí hủy -->
        <div style="padding:20px 24px">

            <?php
            $cancelRefundPct = (float)($refundInfo['refund_pct'] ?? 0);
            $cancelRefundAmt = $hasPaidForCancel ? (float)($refundInfo['refund_amount'] ?? 0) : 0.0;
            $cancelFeeAmt    = $hasPaidForCancel ? (float)($refundInfo['fee_amount'] ?? 0) : 0.0;
            ?>
            <!-- Chính sách áp dụng -->
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;margin-bottom:16px">
                <div style="font-size:13px;color:#64748b;margin-bottom:8px;font-weight:600;text-transform:uppercase;letter-spacing:.4px">
                    Chính sách hủy áp dụng
                </div>
                <div style="display:flex;align-items:center;gap:8px">
                    <?php if (!$hasPaidForCancel): ?>
                    <i class="fa-solid fa-circle-info" style="color:#0284c7;font-size:16px"></i>
                    <span style="color:#0369a1;font-weight:600">Đơn chưa phát sinh thanh toán — Hủy đơn không phát sinh hoàn tiền</span>
                    <?php elseif ($cancelRefundPct >= 99.99): ?>
                    <i class="fa-solid fa-circle-check" style="color:#16a34a;font-size:16px"></i>
                    <span style="color:#15803d;font-weight:600"><?= e((string)$refundInfo['policy_label']) ?></span>
                    <?php elseif ($cancelRefundPct > 0.01): ?>
                    <i class="fa-solid fa-circle-exclamation" style="color:#d97706;font-size:16px"></i>
                    <span style="color:#b45309;font-weight:600"><?= e((string)$refundInfo['policy_label']) ?></span>
                    <?php else: ?>
                    <i class="fa-solid fa-circle-xmark" style="color:#dc2626;font-size:16px"></i>
                    <span style="color:#dc2626;font-weight:600"><?= e((string)$refundInfo['policy_label']) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Bảng tính tiền -->
            <div style="border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;margin-bottom:16px">
                <div style="display:flex;justify-content:space-between;padding:10px 16px;border-bottom:1px solid #f1f5f9;font-size:14px">
                    <span style="color:#64748b">Tổng tiền đặt phòng</span>
                    <span style="font-weight:600"><?= formatPrice($dp['Tong_Tien']) ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;padding:10px 16px;border-bottom:1px solid #f1f5f9;font-size:14px">
                    <span style="color:#64748b">Đã thanh toán thực tế</span>
                    <span style="font-weight:600;color:<?= $hasPaidForCancel ? '#16a34a' : '#64748b' ?>"><?= $hasPaidForCancel ? formatPrice($netPaidForCancel) : '0 ₫ (Chưa thanh toán)' ?></span>
                </div>
                <?php if ($hasPaidForCancel): ?>
                <div style="display:flex;justify-content:space-between;padding:10px 16px;border-bottom:1px solid #f1f5f9;font-size:14px">
                    <span style="color:#64748b">Phí hủy (<?= round(max(0.0, 100.0 - $cancelRefundPct), 2) ?>%)</span>
                    <span style="color:<?= $cancelFeeAmt > 0.01 ? '#dc2626' : '#16a34a' ?>;font-weight:600">
                        <?= $cancelFeeAmt > 0.01 ? '-' . formatPrice($cancelFeeAmt) : 'Miễn phí' ?>
                    </span>
                </div>
                <div style="display:flex;justify-content:space-between;padding:12px 16px;background:<?= $cancelRefundAmt > 0.01 ? '#f0fdf4' : '#fef2f2' ?>;font-size:15px">
                    <span style="font-weight:700;color:#1e293b">Số tiền hoàn dự kiến</span>
                    <span style="font-weight:700;font-size:17px;color:<?= $cancelRefundAmt > 0.01 ? '#16a34a' : '#dc2626' ?>">
                        <?= $cancelRefundAmt > 0.01 ? formatPrice($cancelRefundAmt) : 'Không hoàn' ?>
                    </span>
                </div>
                <?php else: ?>
                <div style="display:flex;justify-content:space-between;padding:12px 16px;background:#f8fafc;font-size:15px">
                    <span style="font-weight:700;color:#1e293b">Số tiền hoàn dự kiến</span>
                    <span style="font-weight:700;font-size:15px;color:#475569">0 ₫ (Chưa thanh toán)</span>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($hasPaidForCancel && $cancelRefundAmt > 0.01): ?>
            <p style="font-size:12px;color:#94a3b8;margin:0 0 16px;line-height:1.5">
                <i class="fa-solid fa-circle-info"></i>
                Số tiền hoàn sẽ được xử lý trong 3–5 ngày làm việc sau khi hủy thành công.
            </p>
            <?php endif; ?>

            <!-- Form hủy -->
            <form method="POST" action="<?= BASE_URL ?>huy-dat-phong.php">
                <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                <input type="hidden" name="booking_id" value="<?= $id ?>">
                <div style="margin-bottom:14px">
                    <label for="cancelReasonSelect" style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px">
                        Lý do hủy <span style="color:#64748b;font-weight:400">(tùy chọn)</span>
                    </label>
                    <select id="cancelReasonSelect" name="ly_do" style="width:100%;padding:9px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:14px;color:#374151;background:#fff">
                        <option value="Khách hủy">Thay đổi kế hoạch</option>
                        <option value="Tìm được chỗ tốt hơn">Tìm được chỗ tốt hơn</option>
                        <option value="Lý do cá nhân">Lý do cá nhân</option>
                        <option value="Sự cố khẩn cấp">Sự cố khẩn cấp</option>
                        <option value="Khác">Khác</option>
                    </select>
                </div>
                <div style="display:flex;gap:10px">
                    <button type="button"
                            data-cancel-modal-action="close"
                            style="flex:1;padding:11px;border:1.5px solid #d1d5db;background:#fff;border-radius:8px;font-size:14px;font-weight:600;color:#374151;cursor:pointer">
                        Giữ đặt phòng
                    </button>
                    <button type="submit"
                            style="flex:1;padding:11px;border:none;background:var(--bo-danger,#B91C1C);border-radius:8px;font-size:14px;font-weight:600;color:#fff;cursor:pointer">
                        <i class="fa-solid fa-ban"></i> Xác nhận hủy
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
(function () {
    var modal = document.getElementById('cancelModal');
    if (!modal) return;
    document.querySelectorAll('[data-cancel-modal-action="open"]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            modal.style.display = 'flex';
        });
    });
    document.querySelectorAll('[data-cancel-modal-action="close"]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            modal.style.display = 'none';
        });
    });
    // Đóng modal khi click nền
    modal.addEventListener('click', function (e) {
        if (e.target === this) this.style.display = 'none';
    });
    // Đóng bằng Escape
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            modal.style.display = 'none';
        }
    });
})();
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
