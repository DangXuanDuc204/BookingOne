<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
require_once __DIR__ . '/includes/multiroom-booking-functions.php';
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
           tt.Ten_Tinh_Thanh,
           dt.Ten_Doi_Tac, dt.Ten_Cong_Ty, dt.Ma_So_Thue, dt.Dia_Chi AS Dia_Chi_Doi_Tac
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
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

// [BC178 PMS-BUG-12] Sequential folio/receipt code FO-YYYY-<Ma_Dat_Phong>, partner MST/VAT, itemized THANHTOAN/HOANTIEN ledger
$folioYear = !empty($dp['Ngay_Tao']) ? date('Y', strtotime((string)$dp['Ngay_Tao'])) : date('Y');
$folioCode = 'FO-' . $folioYear . '-' . $id;
$folioTaxInfo = boGetHotelTaxFeeRate($db, (int)$dp['Ma_Khach_San']);
$vatRatePct = (float)$folioTaxInfo['vat_pct'];
$svcFeePct  = (float)$folioTaxInfo['service_fee_pct'];
$partnerMst = trim((string)($dp['Ma_So_Thue'] ?? ''));
$partnerLegalName = trim((string)($dp['Ten_Cong_Ty'] ?? '')) !== ''
    ? trim((string)$dp['Ten_Cong_Ty'])
    : trim((string)($dp['Ten_Doi_Tac'] ?? ''));

$paymentLedger = [];
try {
    $stPayLedger = $db->prepare('SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Cong_Thanh_Toan, So_Tien, Trang_Thai, Ngay_Thanh_Toan, Noi_Dung FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan ASC, Ma_Thanh_Toan ASC');
    $stPayLedger->execute([':id' => $id]);
    $paymentLedger = $stPayLedger->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $plErr) {
    $paymentLedger = [];
}

$refundLedger = [];
try {
    $stRefLedger = $db->prepare('SELECT Ma_Hoan_Tien, Loai_Hoan_Tien, Phuong_Thuc, Kenh_Hoan_Tien, So_Tien_De_Nghi, So_Tien_Hoan_Thuc_Te, Trang_Thai, Ma_Tham_Chieu_Hoan_Tien, Ngay_Yeu_Cau, Ngay_Hoan_Thanh FROM HOANTIEN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Yeu_Cau ASC, Ma_Hoan_Tien ASC');
    $stRefLedger->execute([':id' => $id]);
    $refundLedger = $stRefLedger->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $rlErr) {
    $refundLedger = [];
}

$incBillableTotal    = round((float)($incidentalSummary['total'] ?? 0.0), 2);
$incPaidAtDeskTotal  = round((float)($incidentalSummary['paid_at_desk'] ?? 0.0), 2);
$incRemainingCounter = max(0.0, round($incBillableTotal - $incPaidAtDeskTotal, 2));
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Phiếu đặt phòng <?= e($dp['Ma_Don_Dat_Phong']) ?> – <?= SITE_NAME ?></title>
<link rel="stylesheet" href="<?= asset('assets/vendor/fonts/inter/inter.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    font-size: 13.5px;
    color: #0f172a;
    background: #eef2f7;
    padding: 24px 16px 48px;
    line-height: 1.5;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}
.v-toolbar {
    max-width: 820px;
    margin: 0 auto 18px;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 12px 18px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    box-shadow: 0 4px 16px -6px rgba(15, 23, 42, 0.08);
}
.v-toolbar-brand {
    display: flex;
    align-items: center;
    gap: 10px;
    font-weight: 800;
    font-size: 14.5px;
    color: #0f172a;
}
.v-toolbar-brand i { color: #0064D2; font-size: 18px; }
.v-toolbar-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.v-btn {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 9px 18px;
    border-radius: 10px;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    border: 1px solid transparent;
    transition: transform .15s, background .15s;
}
.v-btn-primary {
    background: linear-gradient(135deg, #0064D2, #0284c7);
    color: #fff;
    box-shadow: 0 4px 12px rgba(0, 100, 210, 0.28);
}
.v-btn-primary:hover { transform: translateY(-1px); }
.v-btn-soft {
    background: #f8fafc;
    color: #334155;
    border-color: #cbd5e1;
}
.v-btn-soft:hover { background: #f1f5f9; }

.voucher {
    max-width: 820px;
    margin: 0 auto;
    background: #ffffff;
    border: 1px solid #dbe4ee;
    border-radius: 18px;
    overflow: hidden;
    box-shadow: 0 18px 44px -18px rgba(15, 23, 42, 0.18);
}

/* Top Brand Bar */
.v-topbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 16px 28px;
    background: #ffffff;
    border-bottom: 1px solid #e2e8f0;
}
.v-brand-left { display: flex; align-items: center; gap: 12px; }
.v-brand-logo {
    width: 40px; height: 40px; border-radius: 11px;
    background: linear-gradient(135deg, #0057b8, #0ea5e9);
    color: #fff; display: flex; align-items: center; justify-content: center; font-size: 18px;
}
.v-brand-name { font-size: 17px; font-weight: 900; color: #0057b8; letter-spacing: -0.02em; }
.v-brand-sub { font-size: 10.8px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.08em; }
.v-topbar-right { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.v-folio-pill {
    font-size: 12px; font-weight: 700; color: #475569; background: #f1f5f9;
    padding: 5px 11px; border-radius: 8px; font-variant-numeric: tabular-nums;
}
.v-status-pill {
    display: inline-flex; align-items: center; gap: 6px; padding: 5px 13px;
    border-radius: 999px; font-size: 12px; font-weight: 800;
}
.v-st-green { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.v-st-blue  { background: #eff6ff; color: #0369a1; border: 1px solid #bae6fd; }
.v-st-amber { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
.v-st-red   { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

/* Hotel Hero Banner */
.v-hero {
    background: linear-gradient(135deg, #004b9b 0%, #0064D2 55%, #0ea5e9 100%);
    color: #ffffff;
    padding: 24px 28px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
}
.v-hero-info { flex: 1 1 360px; min-width: 0; }
.v-stars { color: #fde047; font-size: 12.5px; margin-bottom: 5px; letter-spacing: 2px; }
.v-hero h1 { font-size: 22px; font-weight: 800; color: #fff; line-height: 1.25; margin-bottom: 6px; }
.v-hero-addr { font-size: 13px; color: rgba(255,255,255,0.92); display: flex; align-items: flex-start; gap: 6px; }
.v-hero-legal { font-size: 11.6px; color: rgba(255,255,255,0.82); margin-top: 8px; }

.v-code-card {
    background: #ffffff;
    color: #0f172a;
    border-radius: 14px;
    padding: 14px 18px;
    min-width: 235px;
    text-align: center;
    box-shadow: 0 10px 24px rgba(0, 0, 0, 0.16);
}
.v-code-lbl { font-size: 10.5px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.08em; }
.v-code-val {
    font-size: 18px; font-weight: 900; color: #0057b8; letter-spacing: 1.5px;
    margin: 4px 0 6px; font-variant-numeric: tabular-nums; font-family: 'Inter', monospace;
}
.v-pms-code { font-size: 11.5px; color: #475569; margin-bottom: 8px; }
.v-barcode { display: flex; justify-content: center; opacity: 0.85; }

/* Stay Timeline Strip */
.v-body { padding: 24px 28px 28px; display: flex; flex-direction: column; gap: 22px; }
.v-stay-strip {
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: center;
    gap: 16px;
    background: #f8fafc;
    border: 1.5px solid #e2e8f0;
    border-radius: 14px;
    padding: 18px 22px;
}
@media (max-width: 600px) { .v-stay-strip { grid-template-columns: 1fr; text-align: center; } }
.v-stay-col--right { text-align: right; }
@media (max-width: 600px) { .v-stay-col--right { text-align: center; } }
.v-stay-lbl { font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.06em; }
.v-stay-date { font-size: 18px; font-weight: 800; color: #0f172a; margin: 3px 0 2px; font-variant-numeric: tabular-nums; }
.v-stay-time { font-size: 12px; color: #64748b; }
.v-stay-mid {
    display: flex; flex-direction: column; align-items: center; gap: 4px;
    padding: 8px 18px; border-radius: 999px; background: #e0f2fe; color: #0369a1;
    font-size: 12.5px; font-weight: 800; white-space: nowrap;
}

/* Info Cards 2-col */
.v-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
@media (max-width: 640px) { .v-grid-2 { grid-template-columns: 1fr; } }
.v-box {
    border: 1px solid #e2e8f0;
    border-radius: 13px;
    padding: 16px 18px;
    background: #ffffff;
}
.v-sec-title {
    font-size: 12px; font-weight: 800; color: #0f172a; text-transform: uppercase;
    letter-spacing: 0.05em; margin-bottom: 12px; padding-bottom: 8px;
    border-bottom: 1px solid #f1f5f9; display: flex; align-items: center; gap: 7px;
}
.v-sec-title i { color: #0284c7; }
.v-kv-list { display: flex; flex-direction: column; gap: 8px; }
.v-kv { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; font-size: 13px; }
.v-kv span { color: #64748b; flex-shrink: 0; }
.v-kv strong { color: #0f172a; font-weight: 700; text-align: right; word-break: break-word; }

/* Tables */
.v-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.v-table th {
    background: #f8fafc; color: #475569; font-size: 11.2px; font-weight: 700;
    text-transform: uppercase; letter-spacing: 0.04em; padding: 10px 12px;
    border-bottom: 1.5px solid #e2e8f0; text-align: left;
}
.v-table td { padding: 11px 12px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
.v-table tr:last-child td { border-bottom: none; }
.v-table th:last-child, .v-table td:last-child { text-align: right; white-space: nowrap; }

/* Payment Summary */
.v-pay-summary {
    border: 1px solid #e2e8f0;
    border-radius: 13px;
    overflow: hidden;
}
.v-pay-row {
    display: flex; justify-content: space-between; align-items: center; gap: 12px;
    padding: 10px 16px; border-bottom: 1px solid #f1f5f9; font-size: 13.2px;
}
.v-pay-row span { color: #475569; }
.v-pay-row strong { color: #0f172a; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
.v-pay-total {
    display: flex; justify-content: space-between; align-items: center; gap: 12px;
    padding: 15px 18px; background: linear-gradient(90deg, #eff6ff, #f8fafc);
    border-top: 1.5px solid #bfdbfe;
}
.v-pay-total span { font-size: 14.5px; font-weight: 800; color: #0f172a; }
.v-pay-total strong { font-size: 21px; font-weight: 900; color: #ea580c; font-variant-numeric: tabular-nums; white-space: nowrap; }

/* Notes & Footer */
.v-notes {
    background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px;
    padding: 14px 18px; font-size: 12.2px; color: #475569;
}
.v-notes ul { margin: 6px 0 0 18px; display: flex; flex-direction: column; gap: 4px; }
.v-footer {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px;
    padding: 14px 28px; background: #f8fafc; border-top: 1px dashed #cbd5e1;
    font-size: 12px; color: #64748b;
}

@media print {
    body { background: #fff; padding: 0; }
    .no-print { display: none !important; }
    .voucher { box-shadow: none; border: 1px solid #cbd5e1; border-radius: 0; max-width: 100%; }
}
</style>
</head>
<body>
<?php
if (isOperator() && !$isOwner) {
    $voucherBackUrl = BASE_URL . 'admin/ho-tro-don/index.php';
} elseif ((isAdmin() || isHotelAdmin()) && !$isOwner) {
    $voucherBackUrl = BASE_URL . 'admin/dat-phong/index.php';
} else {
    $voucherBackUrl = BASE_URL . 'dat-phong-cua-toi.php';
}

$confirmedPaid     = getConfirmedPaidAmount($db, $id);
$refundSummary     = getRefundObligationSummary($db, $id);
$completedRefunded = $refundSummary['total_refunded'];
$payInfo           = calculateBookingPaymentBreakdown($dp, null, $confirmedPaid, $completedRefunded, $refundSummary);
$isCancelledVoucher = (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
$bkStCode = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
$bkStMeta = match ($bkStCode) {
    'da_xac_nhan'   => ['label' => 'Đã xác nhận',   'cls' => 'v-st-green', 'ico' => 'fa-circle-check'],
    'da_nhan_phong' => ['label' => 'Đang lưu trú',  'cls' => 'v-st-blue',  'ico' => 'fa-door-open'],
    'da_tra_phong'  => ['label' => 'Đã hoàn thành', 'cls' => 'v-st-green', 'ico' => 'fa-check-double'],
    'da_huy'        => ['label' => 'Đã hủy',        'cls' => 'v-st-red',   'ico' => 'fa-ban'],
    default         => ['label' => 'Chờ xác nhận',  'cls' => 'v-st-amber', 'ico' => 'fa-clock'],
};
$soSaoInt = max(1, min(5, (int)($dp['So_Sao'] ?? 3)));
$voucherPayLabel = str_replace('Chờ xác nhận IPN', 'Chờ xác nhận thanh toán', (string)($payInfo['label'] ?? ''));
$cleanVoucherReq = trim((string)preg_replace('/(?:\s*\|\s*)?\[LOYALTY_REDEEM:[^\]]*\](?:\s*\|\s*)?/i', ' | ', (string)($dp['Yeu_Cau_Dac_Biet'] ?? '')));
$cleanVoucherReq = trim($cleanVoucherReq, " \t\n\r\0\x0B|");
?>

<div class="v-toolbar no-print">
    <div class="v-toolbar-brand">
        <i class="fa-solid fa-file-invoice"></i>
        <span>Phiếu xác nhận đặt phòng · <?= e($dp['Ma_Don_Dat_Phong']) ?></span>
    </div>
    <div class="v-toolbar-actions">
        <button type="button" id="btnPrintVoucher" class="v-btn v-btn-primary">
            <i class="fa-solid fa-print"></i> In / Lưu PDF
        </button>
        <a href="<?= e($voucherBackUrl) ?>" class="v-btn v-btn-soft">
            <i class="fa-solid fa-arrow-left"></i> Quay lại
        </a>
    </div>
</div>

<div class="voucher">
    <!-- Top Brand & Status Bar -->
    <div class="v-topbar">
        <div class="v-brand-left">
            <div class="v-brand-logo"><i class="fa-solid fa-hotel"></i></div>
            <div>
                <div class="v-brand-name">BookingOne</div>
                <div class="v-brand-sub">Phiếu xác nhận đặt phòng · Hotel Voucher</div>
            </div>
        </div>
        <div class="v-topbar-right">
            <span class="v-folio-pill">Folio: <?= e($folioCode) ?></span>
            <span class="v-status-pill <?= e($bkStMeta['cls']) ?>">
                <i class="fa-solid <?= e($bkStMeta['ico']) ?>"></i> <?= e($bkStMeta['label']) ?>
            </span>
        </div>
    </div>

    <!-- Hotel Hero & Reference Code -->
    <div class="v-hero">
        <div class="v-hero-info">
            <div class="v-stars" aria-label="<?= $soSaoInt ?> sao">
                <?php for ($si = 0; $si < $soSaoInt; $si++): ?><i class="fa-solid fa-star"></i><?php endfor; ?>
            </div>
            <h1><?= e($dp['Ten_Khach_San']) ?></h1>
            <div class="v-hero-addr">
                <i class="fa-solid fa-location-dot" style="margin-top:3px"></i>
                <span><?= e($dp['Dia_Chi']) ?>, <?= e($dp['Ten_Tinh_Thanh']) ?></span>
            </div>
            <?php if ($partnerLegalName !== '' || $partnerMst !== ''): ?>
            <div class="v-hero-legal">
                Đơn vị vận hành: <strong><?= e($partnerLegalName !== '' ? $partnerLegalName : (string)$dp['Ten_Khach_San']) ?></strong>
                <?php if ($partnerMst !== ''): ?> · MST: <strong><?= e($partnerMst) ?></strong><?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="v-code-card">
            <div class="v-code-lbl">Mã đặt phòng BookingOne</div>
            <div class="v-code-val"><?= e($dp['Ma_Don_Dat_Phong']) ?></div>
            <div class="v-pms-code">
                Mã XN khách sạn:
                <strong><?= !empty($dp['Ma_Xac_Nhan_Khach_San']) ? e((string)$dp['Ma_Xac_Nhan_Khach_San']) : ($isCancelledVoucher ? 'Không áp dụng' : 'Đang cập nhật') ?></strong>
            </div>
            <div class="v-barcode" aria-hidden="true">
                <svg width="170" height="28" viewBox="0 0 170 28" xmlns="http://www.w3.org/2000/svg">
                    <rect x="0" y="0" width="3" height="28" fill="#0f172a"/><rect x="5" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="9" y="0" width="4" height="28" fill="#0f172a"/><rect x="16" y="0" width="2" height="28" fill="#0f172a"/><rect x="20" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="24" y="0" width="3.5" height="28" fill="#0f172a"/><rect x="30" y="0" width="2" height="28" fill="#0f172a"/><rect x="35" y="0" width="4" height="28" fill="#0f172a"/><rect x="42" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="46" y="0" width="3" height="28" fill="#0f172a"/><rect x="52" y="0" width="2" height="28" fill="#0f172a"/><rect x="57" y="0" width="3.5" height="28" fill="#0f172a"/><rect x="63" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="68" y="0" width="4" height="28" fill="#0f172a"/><rect x="75" y="0" width="2" height="28" fill="#0f172a"/><rect x="80" y="0" width="3" height="28" fill="#0f172a"/><rect x="86" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="90" y="0" width="4" height="28" fill="#0f172a"/><rect x="97" y="0" width="2" height="28" fill="#0f172a"/><rect x="102" y="0" width="3.5" height="28" fill="#0f172a"/><rect x="108" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="113" y="0" width="3" height="28" fill="#0f172a"/><rect x="119" y="0" width="4" height="28" fill="#0f172a"/><rect x="126" y="0" width="2" height="28" fill="#0f172a"/><rect x="131" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="135" y="0" width="3.5" height="28" fill="#0f172a"/><rect x="142" y="0" width="2" height="28" fill="#0f172a"/><rect x="147" y="0" width="4" height="28" fill="#0f172a"/><rect x="154" y="0" width="1.5" height="28" fill="#0f172a"/><rect x="158" y="0" width="3" height="28" fill="#0f172a"/><rect x="164" y="0" width="2" height="28" fill="#0f172a"/><rect x="167.5" y="0" width="2.5" height="28" fill="#0f172a"/>
                </svg>
            </div>
        </div>
    </div>

    <div class="v-body">
        <!-- Check-in / Nights / Check-out Timeline -->
        <div class="v-stay-strip">
            <div>
                <div class="v-stay-lbl"><i class="fa-solid fa-right-to-bracket" style="color:#0284c7"></i> Nhận phòng (Check-in)</div>
                <div class="v-stay-date"><?= dateVN($dp['Ngay_Nhan_Phong']) ?></div>
                <div class="v-stay-time">Từ 14:00 (giờ địa phương)</div>
            </div>
            <div class="v-stay-mid">
                <span><i class="fa-solid fa-moon"></i> <?= (int)$dp['So_Dem'] ?> đêm · <?= max(1, $tongSoPhongVoucher) ?> phòng</span>
            </div>
            <div class="v-stay-col--right">
                <div class="v-stay-lbl"><i class="fa-solid fa-right-from-bracket" style="color:#0284c7"></i> Trả phòng (Check-out)</div>
                <div class="v-stay-date"><?= dateVN($dp['Ngay_Tra_Phong']) ?></div>
                <div class="v-stay-time">Trước 12:00 (giờ địa phương)</div>
            </div>
        </div>

        <!-- Guest Contact & Payment Snapshot -->
        <div class="v-grid-2">
            <div class="v-box">
                <div class="v-sec-title"><i class="fa-solid fa-user"></i> Thông tin người liên hệ</div>
                <div class="v-kv-list">
                    <div class="v-kv"><span>Họ và tên</span><strong><?= e($dp['Ten_Nguoi_Lien_He']) ?></strong></div>
                    <div class="v-kv"><span>Điện thoại</span><strong><?= e($dp['So_Dien_Thoai_Lien_He']) ?></strong></div>
                    <div class="v-kv"><span>Email</span><strong><?= e($dp['Email_Lien_He']) ?></strong></div>
                    <?php if ($cleanVoucherReq !== ''): ?>
                    <div class="v-kv"><span>Yêu cầu đặc biệt</span><strong><?= e($cleanVoucherReq) ?></strong></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="v-box">
                <div class="v-sec-title"><i class="fa-solid fa-receipt"></i> Tóm tắt thanh toán</div>
                <div class="v-kv-list">
                    <div class="v-kv"><span>Ngày đặt phòng</span><strong><?= dateVN($dp['Ngay_Tao']) ?></strong></div>
                    <div class="v-kv"><span>Trạng thái</span><strong><?= ($isCancelledVoucher && $payInfo['da_thanh_toan'] <= 0.01 && ($payInfo['status'] ?? '') !== 'hoan_tien') ? 'Đã hủy' : e($voucherPayLabel) ?></strong></div>
                    <div class="v-kv"><span>Đã thanh toán</span><strong style="color:#059669"><?= formatPrice($payInfo['da_thanh_toan']) ?></strong></div>
                    <?php if (!$isCancelledVoucher): ?>
                    <div class="v-kv"><span>Còn phải thanh toán</span><strong style="color:<?= (float)$payInfo['con_lai'] > 0.01 ? '#ea580c' : '#059669' ?>"><?= formatPrice($payInfo['con_lai']) ?></strong></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Room Details -->
        <?php if (!empty($phongs)): ?>
        <div class="v-box">
            <div class="v-sec-title"><i class="fa-solid fa-bed"></i> Chi tiết phòng đã đặt (<?= count($phongs) ?> hạng · <?= $tongSoPhongVoucher ?> phòng)</div>
            <table class="v-table">
                <thead>
                    <tr>
                        <th>Hạng phòng &amp; Giường</th>
                        <th>Số lượng &amp; Khách</th>
                        <th>Giá TB / đêm</th>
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
                            <strong style="color:#0f172a"><?= e((string)$p['Ten_Loai_Phong']) ?></strong>
                            <?php if (!empty($p['Loai_Giuong'])): ?>
                            <div style="font-size:11.8px;color:#64748b;margin-top:2px"><?= e((string)$p['Loai_Giuong']) ?></div>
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
            <div style="margin-top:10px;font-size:12.5px;color:#047857;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:8px 12px">
                <i class="fa-solid fa-key"></i> <strong>Phòng thực tế đã phân bổ:</strong>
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

        <!-- Add-on Services -->
        <?php if (!empty($chiTietDichVu)): ?>
        <div class="v-box">
            <div class="v-sec-title"><i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm (<?= count($chiTietDichVu) ?>)</div>
            <table class="v-table">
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
                        <td><strong><?= (float)($dv['Thanh_Tien'] ?? 0) == 0.0 ? 'Miễn phí' : formatPrice((float)$dv['Thanh_Tien']) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- Staying Guests -->
        <?php if (!empty($stayingGuests)): ?>
        <div class="v-box">
            <div class="v-sec-title"><i class="fa-solid fa-users"></i> Danh sách khách lưu trú (<?= count($stayingGuests) ?> khách)</div>
            <table class="v-table">
                <thead>
                    <tr>
                        <th style="width:42px">#</th>
                        <th>Họ tên khách</th>
                        <th>CCCD / Hộ chiếu</th>
                        <th style="text-align:right">Quốc tịch</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($stayingGuests as $gIdx => $sg): ?>
                    <tr>
                        <td><?= $gIdx + 1 ?></td>
                        <td><strong><?= e((string)($sg['Ho_Ten'] ?? '')) ?></strong></td>
                        <td><?= !empty($sg['So_Giay_To']) ? e((string)$sg['So_Giay_To']) : '—' ?></td>
                        <td><?= !empty($sg['Quoc_Tich']) ? e((string)$sg['Quoc_Tich']) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- Detailed Payment Breakdown -->
        <div class="v-pay-summary">
            <div class="v-pay-row">
                <span>Tạm tính tiền phòng</span>
                <strong><?= formatPrice($tamTinhPhong) ?></strong>
            </div>
            <?php if (!empty($chiTietDichVu)): ?>
            <div class="v-pay-row">
                <span>Dịch vụ đi kèm (<?= count($chiTietDichVu) ?> mục)</span>
                <strong><?= formatPrice($tongTienDichVu) ?></strong>
            </div>
            <?php endif; ?>
            <?php if ($soTienGiam > 0.01): ?>
            <div class="v-pay-row">
                <span>Giảm giá<?= !empty($dp['Ma_Code_Giam_Gia']) ? ' (' . e((string)$dp['Ma_Code_Giam_Gia']) . ')' : '' ?></span>
                <strong style="color:#059669">-<?= formatPrice($soTienGiam) ?></strong>
            </div>
            <?php endif; ?>
            <?php if ($loyaltyRedeemedPts > 0 || $loyaltyDiscountAmt > 0.01): ?>
            <div class="v-pay-row">
                <span>Đổi điểm thưởng (<?= number_format($loyaltyRedeemedPts) ?> điểm)</span>
                <strong style="color:#7c3aed"><?= $loyaltyDiscountAmt > 0.01 ? ('-' . formatPrice($loyaltyDiscountAmt)) : (number_format($loyaltyRedeemedPts) . ' điểm') ?></strong>
            </div>
            <?php endif; ?>
            <?php if ($loyaltyEarnedPts > 0): ?>
            <div class="v-pay-row">
                <span>Điểm thưởng tích lũy</span>
                <strong style="color:#0284c7">+<?= number_format($loyaltyEarnedPts) ?> điểm</strong>
            </div>
            <?php endif; ?>
            <div class="v-pay-row">
                <span>Thuế VAT (<?= number_format($vatRatePct, 2, ',', '.') ?>%)<?= $svcFeePct > 0.0 ? (' &amp; phí dịch vụ (' . number_format($svcFeePct, 2, ',', '.') . '%)') : ' &amp; phí dịch vụ' ?></span>
                <strong><?= formatPrice($thuePhi) ?></strong>
            </div>
            <div class="v-pay-total">
                <span>Tổng tiền đặt phòng</span>
                <strong><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></strong>
            </div>
        </div>

        <!-- Payment & Refund Ledger -->
        <?php if (!empty($paymentLedger) || !empty($refundLedger)): ?>
        <div class="v-box">
            <div class="v-sec-title"><i class="fa-solid fa-credit-card"></i> Lịch sử giao dịch thanh toán &amp; hoàn tiền</div>
            <table class="v-table">
                <thead>
                    <tr>
                        <th>Thời gian</th>
                        <th>Kênh giao dịch</th>
                        <th>Mã tham chiếu</th>
                        <th>Trạng thái</th>
                        <th>Số tiền</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $txStMap = ['thanh_cong' => 'Thành công', 'cho_thanh_toan' => 'Chờ thanh toán', 'that_bai' => 'Thất bại / Hủy', 'hoan_tien' => 'Đã hoàn tiền'];
                    $rfStMap = ['cho_xu_ly' => 'Chờ xử lý', 'da_chap_thuan' => 'Đã chấp thuận', 'da_hoan_tien' => 'Đã hoàn tiền', 'tu_choi' => 'Từ chối'];
                    $gwMap   = ['vnpay' => 'VNPAY', 'bank_transfer' => 'Chuyển khoản', 'momo' => 'MoMo', 'cash' => 'Tiền mặt tại quầy'];
                    foreach ($paymentLedger as $pl):
                        $plSt = (string)($pl['Trang_Thai'] ?? '');
                        $plRef = trim((string)($pl['Ma_Giao_Dich'] ?? '')) ?: ('TT#' . (int)$pl['Ma_Thanh_Toan']);
                        $plGw = strtolower(trim((string)($pl['Cong_Thanh_Toan'] ?? '')));
                    ?>
                    <tr>
                        <td style="white-space:nowrap"><?= !empty($pl['Ngay_Thanh_Toan']) ? e(date('d/m/Y H:i', strtotime((string)$pl['Ngay_Thanh_Toan']))) : '—' ?></td>
                        <td>Thanh toán · <?= e($gwMap[$plGw] ?? strtoupper($plGw ?: 'VNPAY')) ?></td>
                        <td style="font-family:monospace;font-size:12px"><?= e($plRef) ?></td>
                        <td><?= e($txStMap[$plSt] ?? $plSt) ?></td>
                        <td><strong style="color:<?= $plSt === 'thanh_cong' ? '#059669' : '#64748b' ?>">+<?= formatPrice((float)($pl['So_Tien'] ?? 0)) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php foreach ($refundLedger as $rl):
                        $rlSt  = (string)($rl['Trang_Thai'] ?? '');
                        $rlAmt = ($rlSt === 'da_hoan_tien' && (float)($rl['So_Tien_Hoan_Thuc_Te'] ?? 0) > 0) ? (float)$rl['So_Tien_Hoan_Thuc_Te'] : (float)$rl['So_Tien_De_Nghi'];
                        $rlRef = trim((string)($rl['Ma_Tham_Chieu_Hoan_Tien'] ?? '')) ?: ('HT#' . (int)$rl['Ma_Hoan_Tien']);
                    ?>
                    <tr>
                        <td style="white-space:nowrap"><?= !empty($rl['Ngay_Hoan_Thanh']) ? e(date('d/m/Y H:i', strtotime((string)$rl['Ngay_Hoan_Thanh']))) : (!empty($rl['Ngay_Yeu_Cau']) ? e(date('d/m/Y H:i', strtotime((string)$rl['Ngay_Yeu_Cau']))) : '—') ?></td>
                        <td>Hoàn tiền · <?= e((string)($rl['Phuong_Thuc'] ?? '')) ?></td>
                        <td style="font-family:monospace;font-size:12px"><?= e($rlRef) ?></td>
                        <td><?= e($rfStMap[$rlSt] ?? $rlSt) ?></td>
                        <td><strong style="color:<?= $rlSt === 'da_hoan_tien' ? '#dc2626' : '#64748b' ?>">-<?= formatPrice($rlAmt) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- Incidental Charges -->
        <?php if ((int)($incidentalSummary['count'] ?? 0) > 0):
            $totalRemainingAtCounter = $isCancelledVoucher ? $incRemainingCounter : round((float)$payInfo['con_lai'] + $incRemainingCounter, 2);
        ?>
        <div class="v-box">
            <div class="v-sec-title"><i class="fa-solid fa-receipt"></i> Chi phí phát sinh tại khách sạn (<?= (int)$incidentalSummary['count'] ?> mục)</div>
            <table class="v-table">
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
            <div style="margin-top:12px;display:flex;justify-content:space-between;align-items:center;padding:10px 14px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;font-size:13px">
                <span>Số dư còn phải quyết toán tại quầy</span>
                <strong style="color:#c2410c;font-size:15px"><?= formatPrice($totalRemainingAtCounter) ?></strong>
            </div>
        </div>
        <?php endif; ?>

        <!-- Guest Check-in Notes -->
        <div class="v-notes">
            <strong><i class="fa-solid fa-circle-info" style="color:#0284c7"></i> Lưu ý quan trọng khi nhận phòng:</strong>
            <ul>
                <li>Vui lòng xuất trình <strong>Phiếu đặt phòng này</strong> (bản in hoặc trên điện thoại) cùng <strong>CCCD / Hộ chiếu bản gốc</strong> tại quầy lễ tân.</li>
                <li>Giờ nhận phòng tiêu chuẩn từ <strong>14:00</strong> và trả phòng trước <strong>12:00</strong>. Nhận phòng sớm hoặc trả phòng muộn tùy theo tình trạng phòng thực tế.</li>
                <li>Phiếu này là chứng từ xác nhận đặt phòng &amp; Guest Folio (hóa đơn GTGT điện tử do cơ sở lưu trú xuất theo yêu cầu).</li>
            </ul>
        </div>
    </div>

    <div class="v-footer">
        <span><i class="fa-solid fa-shield-check" style="color:#059669"></i> Xác thực bởi <strong><?= SITE_NAME ?></strong></span>
        <span>Ngày xuất phiếu: <?= date('d/m/Y H:i') ?></span>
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
