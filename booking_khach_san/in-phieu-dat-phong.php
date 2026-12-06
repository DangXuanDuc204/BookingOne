<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
if (is_file(__DIR__ . '/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/includes/booking-ops-functions.php';
}
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao,
           tt.Ten_Tinh_Thanh
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Dat_Phong = :id LIMIT 1
");
$stmt->execute([':id' => $id]);
$dp = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$dp) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

$isOwner = ((int)($dp['Ma_Nguoi_Dung'] ?? 0) === $uid);
$isStaffAllowed = isAdmin() || isOperator();
if (!$isOwner && !$isStaffAllowed && isHotelAdmin()) {
    require_once __DIR__ . '/includes/hotel-management-functions.php';
    if (function_exists('userCanManageHotel')) {
        $perm = userCanManageHotel($db, $uid, currentUserRole(), (int)$dp['Ma_Khach_San']);
        $isStaffAllowed = is_array($perm) ? !empty($perm['allowed']) : (bool)$perm;
    }
}
if (!$isOwner && !$isStaffAllowed) {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($db, 'voucher_idor_blocked', 'warning', $uid, currentUserRole(), 'Blocked unauthorized access to in-phieu-dat-phong.php for booking_id=' . $id);
    }
    if (function_exists('renderBookingOne403Page')) {
        renderBookingOne403Page('Bạn không có quyền xem hoặc in phiếu đặt phòng này.');
    }
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"><title>403 Forbidden</title></head><body><h1>403 - Không có quyền truy cập</h1><p>Bạn không có quyền xem hoặc in phiếu đặt phòng này.</p></body></html>';
    exit;
}

$stmtP = $db->prepare("
    SELECT dpp.*, lp.Ten_Loai_Phong, lp.Loai_Giuong
    FROM DATPHONG_PHONG dpp
    JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
    WHERE dpp.Ma_Dat_Phong = :id
    ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
");
$stmtP->execute([':id' => $id]);
$phongs = $stmtP->fetchAll(PDO::FETCH_ASSOC);
$tongSoPhongVoucher = 0;
foreach ($phongs as $_pv) {
    $tongSoPhongVoucher += max(1, (int)($_pv['So_Luong_Phong'] ?? 1));
}

// Chi phí phát sinh tại khách sạn (WR-HA-019 — tách biệt khỏi DATPHONG.Tong_Tien & HOA_HONG_DON)
$incidentalSummary = function_exists('boGetBookingIncidentalCharges')
    ? boGetBookingIncidentalCharges($db, $id)
    : ['items' => [], 'count' => 0, 'total' => 0.0, 'gross_total' => 0.0, 'paid_at_desk' => 0.0, 'unpaid' => 0.0, 'waived' => 0.0];

// Phòng thực tế đã phân bổ (nếu có)
$assignedRooms = [];
try {
    $stAsg = $db->prepare("
        SELECT p.So_Phong, lp.Ten_Loai_Phong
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

// Danh sách khách lưu trú (KHACH_O — nếu có) [DEF-BC173-OPS-03]
$stayingGuests = [];
try {
    $stGuests = $db->prepare('SELECT Ma_Khach_O, Ho_Ten, So_Giay_To, Quoc_Tich, Ngay_Sinh FROM KHACH_O WHERE Ma_Dat_Phong = :id ORDER BY Ma_Khach_O ASC');
    $stGuests->execute([':id' => $id]);
    $stayingGuests = $stGuests->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $gErr) {
    $stayingGuests = [];
}

// Điểm thưởng áp dụng / tích lũy (nếu có)
$loyaltyRedeemedPts = (int)($dp['Diem_Thuong_Su_Dung'] ?? 0);
$loyaltyDiscountAmt = round(max(0.0, (float)($dp['So_Tien_Giam_Diem'] ?? 0)), 2);
$loyaltyEarnedPts   = 0;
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
        }
    }
} catch (Throwable $lpErr) {
    // Bỏ qua an toàn
}

// Dịch vụ đi kèm (DATPHONG_DICHVU)
$chiTietDichVu = getBookingServicesByBookingId($db, $id);
$tongTienDichVu = 0.0;
foreach ($chiTietDichVu as $dvRow) {
    $tongTienDichVu += (float)($dvRow['Thanh_Tien'] ?? 0);
}

$tamTinhPhong = (float)($dp['Tam_Tinh'] ?? 0);
$soTienGiam   = (float)($dp['So_Tien_Giam'] ?? 0);
$tongTienDon  = (float)($dp['Tong_Tien'] ?? 0);
$thuePhi      = (isset($dp['Thue_Phi']) && (float)$dp['Thue_Phi'] > 0.01)
    ? (float)$dp['Thue_Phi']
    : max(0.0, round($tongTienDon - ($tamTinhPhong + $tongTienDichVu - $soTienGiam), 2));
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Phiếu đặt phòng <?= e($dp['Ma_Don_Dat_Phong']) ?></title>
<style>
* { box-sizing:border-box; margin:0; padding:0; }
body { font-family:'Segoe UI',sans-serif; font-size:14px; color:#0f172a; background:#fff; padding:32px; }
.ticket { max-width:680px; margin:0 auto; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden; }
.ticket-header { background:linear-gradient(135deg,#0064D2,#0052AD); color:#fff; padding:24px 28px; }
.ticket-header h1 { font-size:22px; font-weight:800; margin-bottom:4px; }
.ticket-header p  { font-size:13px; opacity:.9; }
.ticket-code { background:#fff; color:#0064D2; font-size:18px; font-weight:900; padding:6px 16px; border-radius:8px; display:inline-block; margin-top:12px; letter-spacing:2px; font-variant-numeric:tabular-nums; }
.ticket-body { padding:24px 28px; }
.section { margin-bottom:20px; padding-bottom:20px; border-bottom:1px solid #f1f5f9; }
.section:last-child { border-bottom:none; margin-bottom:0; }
.section-title { font-size:12px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:.5px; margin-bottom:10px; }
.info-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.info-item span { display:block; font-size:11px; color:#94a3b8; margin-bottom:2px; }
.info-item strong { font-size:14px; font-weight:700; }
.breakdown-list { border:1px solid #e5e7eb; border-radius:8px; overflow:hidden; margin-bottom:10px; }
.breakdown-row { display:flex; justify-content:space-between; align-items:center; gap:12px; padding:8px 14px; border-bottom:1px solid #f1f5f9; font-size:13.5px; }
.breakdown-row:last-child { border-bottom:none; }
.breakdown-row span { color:#475569; }
.breakdown-row strong { color:#0f172a; font-weight:700; }
.service-table { width:100%; border-collapse:collapse; font-size:13.5px; }
.service-table th, .service-table td { padding:7px 10px; border-bottom:1px solid #f1f5f9; text-align:left; }
.service-table th { font-size:11.5px; color:#64748b; text-transform:uppercase; background:#f8fafc; }
.service-table td:last-child, .service-table th:last-child { text-align:right; }
.total-row { display:flex; justify-content:space-between; align-items:center; background:#f6f8fb; border-radius:8px; padding:12px 16px; margin-top:12px; }
.total-row span { font-size:14px; font-weight:600; }
.total-row strong { font-size:20px; font-weight:900; color:#C2410C; font-variant-numeric:tabular-nums; }
.status-badge { display:inline-block; padding:4px 12px; border-radius:20px; font-size:12px; font-weight:700; background:#fff7ed; color:#d97706; border:1px solid #fed7aa; }
.footer-note { text-align:center; font-size:12px; color:#94a3b8; margin-top:20px; padding-top:16px; border-top:1px dashed #e5e7eb; }
@media print {
    body { padding:0; }
    .no-print { display:none; }
}
</style>
</head>
<body>
<?php
// [DEF-BC173-OPS-02] Role-aware back URL: operator -> admin/ho-tro-don/index.php, admin/hotel_admin -> admin/dat-phong/index.php, customer -> dat-phong-cua-toi.php / chi-tiet-don-dat-phong.php
if (isOperator() && !$isOwner) {
    $voucherBackUrl = BASE_URL . 'admin/ho-tro-don/index.php';
} elseif ((isAdmin() || isHotelAdmin()) && !$isOwner) {
    $voucherBackUrl = BASE_URL . 'admin/dat-phong/index.php';
} elseif ($isOwner) {
    $voucherBackUrl = BASE_URL . 'dat-phong-cua-toi.php';
} else {
    $voucherBackUrl = BASE_URL . 'dat-phong-cua-toi.php';
}
?>
<div class="no-print" style="text-align:center;margin-bottom:20px">
    <button type="button" id="btnPrintVoucher" style="background:#0064D2;color:#fff;border:none;padding:10px 24px;border-radius:8px;font-size:14px;font-weight:700;cursor:pointer;margin-right:8px">
        In phiếu đặt phòng
    </button>
    <a href="<?= e($voucherBackUrl) ?>" style="background:#f6f8fb;color:#374151;border:1px solid #e5e7eb;padding:10px 24px;border-radius:8px;font-size:14px;font-weight:700;text-decoration:none">
        ← Quay lại
    </a>
</div>

<div class="ticket">
    <div class="ticket-header">
        <h1>🏨 <?= e($dp['Ten_Khach_San']) ?></h1>
        <p><?= e($dp['Dia_Chi']) ?> · <?= e($dp['Ten_Tinh_Thanh']) ?></p>
        <div class="ticket-code"><?= e($dp['Ma_Don_Dat_Phong']) ?></div>
    </div>
    <div class="ticket-body">
        <?php
        $confirmedPaid     = getConfirmedPaidAmount($db, $id);
        $refundSummary     = getRefundObligationSummary($db, $id);
        $completedRefunded = $refundSummary['total_refunded'];
        $payInfo           = calculateBookingPaymentBreakdown($dp, null, $confirmedPaid, $completedRefunded, $refundSummary);
        $isCancelledVoucher = (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
        $bkStMap = [
            'cho_xac_nhan'  => 'Chờ xác nhận',
            'da_xac_nhan'   => 'Đã xác nhận',
            'da_nhan_phong' => 'Đang lưu trú',
            'da_tra_phong'  => 'Đã hoàn thành',
            'da_huy'        => 'Đã hủy',
        ];
        $bkStLabel = $bkStMap[(string)($dp['Trang_Thai_Dat_Phong'] ?? '')] ?? (string)$dp['Trang_Thai_Dat_Phong'];
        ?>
        <div class="section">
            <div class="section-title">Thông tin lưu trú</div>
            <div class="info-grid">
                <div class="info-item"><span>Nhận phòng</span><strong><?= dateVN($dp['Ngay_Nhan_Phong']) ?></strong></div>
                <div class="info-item"><span>Trả phòng</span><strong><?= dateVN($dp['Ngay_Tra_Phong']) ?></strong></div>
                <div class="info-item"><span>Số đêm</span><strong><?= (int)$dp['So_Dem'] ?> đêm</strong></div>
                <div class="info-item"><span>Trạng thái đơn</span><span class="status-badge"><?= e($bkStLabel) ?></span></div>
                <div class="info-item">
                    <span>Mã xác nhận từ khách sạn</span>
                    <strong>
                        <?php if (!empty($dp['Ma_Xac_Nhan_Khach_San'])): ?>
                            <?= e((string)$dp['Ma_Xac_Nhan_Khach_San']) ?>
                        <?php elseif ($isCancelledVoucher): ?>
                            Không áp dụng (đơn đã hủy)
                        <?php else: ?>
                            Đang chờ khách sạn xác nhận
                        <?php endif; ?>
                    </strong>
                </div>
                <div class="info-item"><span>Ngày đặt</span><strong><?= dateVN($dp['Ngay_Tao']) ?></strong></div>
            </div>
        </div>
        <?php if (!empty($phongs)): ?>
        <div class="section">
            <div class="section-title">Phòng đã đặt (<?= count($phongs) ?> hạng · <?= $tongSoPhongVoucher ?> phòng)</div>
            <table class="service-table">
                <thead>
                    <tr>
                        <th>Hạng phòng</th>
                        <th>SL &amp; Khách</th>
                        <th>Giá TB/đêm</th>
                        <th>Thành tiền</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($phongs as $p):
                        $pQty   = max(1, (int)($p['So_Luong_Phong'] ?? 1));
                        $pAdult = max(1, (int)($p['So_Nguoi_Lon'] ?? 1));
                        $pChild = max(0, (int)($p['So_Tre_Em'] ?? 0));
                    ?>
                    <tr>
                        <td>
                            <strong><?= e((string)$p['Ten_Loai_Phong']) ?></strong>
                            <?php if (!empty($p['Loai_Giuong'])): ?>
                            <div style="font-size:11.5px;color:#64748b"><?= e((string)$p['Loai_Giuong']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= $pQty ?> phòng · <?= $pAdult ?> NL<?= $pChild > 0 ? (', ' . $pChild . ' TE') : '' ?></td>
                        <td><?= formatPrice((float)($p['Gia_Moi_Dem'] ?? 0)) ?></td>
                        <td><strong><?= formatPrice((float)($p['Thanh_Tien'] ?? 0)) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!empty($assignedRooms)): ?>
            <div style="margin-top:8px;font-size:12.5px;color:#15803d;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;padding:6px 10px">
                <strong>Phòng thực tế đã phân bổ:</strong>
                <?php
                $arLabels = [];
                foreach ($assignedRooms as $ar) {
                    $arLabels[] = 'Phòng ' . (string)$ar['So_Phong'] . (!empty($ar['Ten_Loai_Phong']) ? (' (' . (string)$ar['Ten_Loai_Phong'] . ')') : '');
                }
                echo e(implode(', ', $arLabels));
                ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($chiTietDichVu)): ?>
        <div class="section">
            <div class="section-title">Dịch vụ đi kèm đã đặt (<?= count($chiTietDichVu) ?>)</div>
            <table class="service-table">
                <thead>
                    <tr>
                        <th>Dịch vụ</th>
                        <th>Số lượng</th>
                        <th>Đơn giá</th>
                        <th>Thành tiền</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($chiTietDichVu as $dv): ?>
                    <tr>
                        <td><strong><?= e((string)$dv['Ten_Dich_Vu']) ?></strong></td>
                        <td><?= (int)$dv['So_Luong'] ?> <?= e((string)($dv['Don_Vi_Tinh'] ?? '')) ?></td>
                        <td><?= (float)($dv['Don_Gia'] ?? 0) == 0.0 ? 'Miễn phí' : formatPrice((float)$dv['Don_Gia']) ?></td>
                        <td><strong><?= (float)($dv['Thanh_Tien'] ?? 0) == 0.0 ? 'Miễn phí (0 ₫)' : formatPrice((float)$dv['Thanh_Tien']) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div class="section">
            <div class="section-title">Người liên hệ</div>
            <div class="info-grid">
                <div class="info-item"><span>Họ tên</span><strong><?= e($dp['Ten_Nguoi_Lien_He']) ?></strong></div>
                <div class="info-item"><span>Email</span><strong><?= e($dp['Email_Lien_He']) ?></strong></div>
                <div class="info-item"><span>Điện thoại</span><strong><?= e($dp['So_Dien_Thoai_Lien_He']) ?></strong></div>
                <?php
                $cleanVoucherReq = trim((string)preg_replace('/(?:\s*\|\s*)?\[LOYALTY_REDEEM:[^\]]*\](?:\s*\|\s*)?/i', ' | ', (string)($dp['Yeu_Cau_Dac_Biet'] ?? '')));
                $cleanVoucherReq = trim($cleanVoucherReq, " \t\n\r\0\x0B|");
                if ($cleanVoucherReq !== ''): ?>
                <div class="info-item"><span>Yêu cầu đặc biệt</span><strong><?= e($cleanVoucherReq) ?></strong></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!empty($stayingGuests)): ?>
        <div class="section">
            <div class="section-title">Danh sách khách lưu trú (<?= count($stayingGuests) ?> khách)</div>
            <table class="service-table">
                <thead>
                    <tr>
                        <th style="width:40px">#</th>
                        <th>Họ tên khách lưu trú</th>
                        <th>Số giấy tờ (CCCD / Hộ chiếu)</th>
                        <th style="text-align:left">Quốc tịch</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($stayingGuests as $gIdx => $sg): ?>
                    <tr>
                        <td><?= $gIdx + 1 ?></td>
                        <td><strong><?= e((string)($sg['Ho_Ten'] ?? '')) ?></strong></td>
                        <td><?= !empty($sg['So_Giay_To']) ? e((string)$sg['So_Giay_To']) : '—' ?></td>
                        <td style="text-align:left"><?= !empty($sg['Quoc_Tich']) ? e((string)$sg['Quoc_Tich']) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <div class="section">
            <div class="section-title">Chi tiết thanh toán &amp; thuế VAT</div>
            <div class="breakdown-list">
                <div class="breakdown-row">
                    <span>Tạm tính tiền phòng</span>
                    <strong><?= formatPrice($tamTinhPhong) ?></strong>
                </div>
                <?php if (!empty($chiTietDichVu)): ?>
                <div class="breakdown-row">
                    <span>Dịch vụ đi kèm (<?= count($chiTietDichVu) ?> mục)</span>
                    <strong><?= formatPrice($tongTienDichVu) ?></strong>
                </div>
                <?php endif; ?>
                <?php if ($soTienGiam > 0.01): ?>
                <div class="breakdown-row">
                    <span>Giảm giá<?= !empty($dp['Ma_Code_Giam_Gia']) ? ' (' . e((string)$dp['Ma_Code_Giam_Gia']) . ')' : '' ?></span>
                    <strong style="color:#16a34a">-<?= formatPrice($soTienGiam) ?></strong>
                </div>
                <?php endif; ?>
                <?php if ($loyaltyRedeemedPts > 0 || $loyaltyDiscountAmt > 0.01): ?>
                <div class="breakdown-row">
                    <span>Đổi điểm thưởng (<?= number_format($loyaltyRedeemedPts) ?> điểm)</span>
                    <strong style="color:#7c3aed"><?= $loyaltyDiscountAmt > 0.01 ? ('-' . formatPrice($loyaltyDiscountAmt)) : (number_format($loyaltyRedeemedPts) . ' điểm') ?></strong>
                </div>
                <?php endif; ?>
                <?php if ($loyaltyEarnedPts > 0): ?>
                <div class="breakdown-row">
                    <span>Điểm thưởng tích lũy</span>
                    <strong style="color:#0284c7">+<?= number_format($loyaltyEarnedPts) ?> điểm</strong>
                </div>
                <?php endif; ?>
                <div class="breakdown-row">
                    <span>Thuế VAT &amp; phí dịch vụ</span>
                    <strong><?= formatPrice($thuePhi) ?></strong>
                </div>
            </div>
            <div class="total-row">
                <span>Tổng tiền đặt phòng</span>
                <strong><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></strong>
            </div>
            <div class="info-grid" style="margin-top:10px">
                <div class="info-item">
                    <span>Trạng thái thanh toán</span>
                    <?php $voucherPayLabel = str_replace('Chờ xác nhận IPN', 'Chờ xác nhận thanh toán', (string)($payInfo['label'] ?? '')); ?>
                    <strong><?= ($isCancelledVoucher && $payInfo['da_thanh_toan'] <= 0.01 && ($payInfo['status'] ?? '') !== 'hoan_tien') ? 'Đã hủy — Chưa phát sinh thanh toán' : e($voucherPayLabel) ?></strong>
                </div>
                <div class="info-item"><span>Đã thanh toán / đặt cọc</span><strong style="color:#16a34a"><?= formatPrice($payInfo['da_thanh_toan']) ?></strong></div>
                <?php if (!$isCancelledVoucher): ?>
                <div class="info-item"><span>Số tiền còn lại</span><strong style="color:#ea580c"><?= formatPrice($payInfo['con_lai']) ?></strong></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if ((int)($incidentalSummary['count'] ?? 0) > 0): ?>
        <div class="section">
            <div class="section-title">Chi phí phát sinh tại khách sạn (<?= (int)$incidentalSummary['count'] ?> mục · quyết toán riêng tại quầy)</div>
            <table class="service-table">
                <thead>
                    <tr>
                        <th>Nội dung phát sinh</th>
                        <th>Trạng thái</th>
                        <th>Số tiền</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($incidentalSummary['items'] as $inc): ?>
                    <tr>
                        <td><strong><?= e((string)$inc['Mo_Ta']) ?></strong></td>
                        <td><?= e((string)$inc['Trang_Thai_Label']) ?></td>
                        <td><strong><?= formatPrice((float)$inc['So_Tien']) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="total-row" style="background:#fff7ed;border:1px solid #fed7aa">
                <span>Tổng chi phí lưu trú bao gồm phụ thu tại quầy (Tiền phòng <?= formatPrice($payInfo['tong_phai_thanh_toan']) ?> + Phát sinh <?= formatPrice((float)$incidentalSummary['total']) ?>)</span>
                <strong style="color:#9a3412"><?= formatPrice(round($payInfo['tong_phai_thanh_toan'] + (float)$incidentalSummary['total'], 2)) ?></strong>
            </div>
        </div>
        <?php endif; ?>
        <div class="footer-note">
            Phiếu đặt phòng này được cấp bởi <?= SITE_NAME ?> · <?= date('d/m/Y H:i') ?><br>
            Vui lòng xuất trình phiếu này khi nhận phòng
        </div>
    </div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    var btn = document.getElementById('btnPrintVoucher');
    if (btn) btn.addEventListener('click', function(){ window.print(); });
})();
</script>
</body>
</html>
