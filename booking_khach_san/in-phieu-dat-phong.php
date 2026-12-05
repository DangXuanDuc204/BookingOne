<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-functions.php';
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
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid LIMIT 1
");
$stmt->execute([':id'=>$id,':uid'=>$uid]);
$dp = $stmt->fetch();

if (!$dp) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

$stmtP = $db->prepare("
    SELECT dpp.*, lp.Ten_Loai_Phong, lp.Loai_Giuong
    FROM DATPHONG_PHONG dpp
    JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
    WHERE dpp.Ma_Dat_Phong = :id
");
$stmtP->execute([':id'=>$id]);
$phongs = $stmtP->fetchAll();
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
.ticket-header { background:linear-gradient(135deg,#0194f3,#0064d2); color:#fff; padding:24px 28px; }
.ticket-header h1 { font-size:22px; font-weight:800; margin-bottom:4px; }
.ticket-header p  { font-size:13px; opacity:.85; }
.ticket-code { background:#fff; color:#0194f3; font-size:18px; font-weight:900; padding:6px 16px; border-radius:8px; display:inline-block; margin-top:12px; letter-spacing:2px; }
.ticket-body { padding:24px 28px; }
.section { margin-bottom:20px; padding-bottom:20px; border-bottom:1px solid #f1f5f9; }
.section:last-child { border-bottom:none; margin-bottom:0; }
.section-title { font-size:12px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:.5px; margin-bottom:10px; }
.info-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.info-item span { display:block; font-size:11px; color:#94a3b8; margin-bottom:2px; }
.info-item strong { font-size:14px; font-weight:700; }
.total-row { display:flex; justify-content:space-between; align-items:center; background:#f6f8fb; border-radius:8px; padding:12px 16px; margin-top:12px; }
.total-row span { font-size:14px; font-weight:600; }
.total-row strong { font-size:20px; font-weight:900; color:#ff5e1f; }
.status-badge { display:inline-block; padding:4px 12px; border-radius:20px; font-size:12px; font-weight:700; background:#fff7ed; color:#d97706; border:1px solid #fed7aa; }
.footer-note { text-align:center; font-size:12px; color:#94a3b8; margin-top:20px; padding-top:16px; border-top:1px dashed #e5e7eb; }
@media print {
    body { padding:0; }
    .no-print { display:none; }
}
</style>
</head>
<body>
<div class="no-print" style="text-align:center;margin-bottom:20px">
    <button onclick="window.print()" style="background:#0194f3;color:#fff;border:none;padding:10px 24px;border-radius:8px;font-size:14px;font-weight:700;cursor:pointer;margin-right:8px">
        🖨️ In phiếu
    </button>
    <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $id ?>" style="background:#f6f8fb;color:#374151;border:1px solid #e5e7eb;padding:10px 24px;border-radius:8px;font-size:14px;font-weight:700;text-decoration:none">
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
            </div>
        </div>
        <?php if (!empty($phongs)): ?>
        <div class="section">
            <div class="section-title">Phòng đã đặt</div>
            <?php foreach ($phongs as $p): ?>
            <div class="info-grid" style="margin-bottom:8px">
                <div class="info-item"><span>Loại phòng</span><strong><?= e($p['Ten_Loai_Phong']) ?></strong></div>
                <div class="info-item"><span>Số phòng</span><strong><?= (int)$p['So_Luong_Phong'] ?></strong></div>
                <?php if (!empty($p['Loai_Giuong'])): ?>
                <div class="info-item"><span>Loại giường</span><strong><?= e($p['Loai_Giuong']) ?></strong></div>
                <?php endif; ?>
                <div class="info-item"><span>Giá/đêm</span><strong><?= formatPrice($p['Gia_Moi_Dem']) ?></strong></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="section">
            <div class="section-title">Người liên hệ</div>
            <div class="info-grid">
                <div class="info-item"><span>Họ tên</span><strong><?= e($dp['Ten_Nguoi_Lien_He']) ?></strong></div>
                <div class="info-item"><span>Email</span><strong><?= e($dp['Email_Lien_He']) ?></strong></div>
                <div class="info-item"><span>Điện thoại</span><strong><?= e($dp['So_Dien_Thoai_Lien_He']) ?></strong></div>
            </div>
        </div>
        <div class="section">
            <div class="section-title">Thanh toán</div>
            <div class="total-row">
                <span>Tổng tiền đặt phòng</span>
                <strong><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></strong>
            </div>
            <div class="info-grid" style="margin-top:10px">
                <div class="info-item"><span>Trạng thái thanh toán</span><strong><?= e($payInfo['label']) ?></strong></div>
                <div class="info-item"><span>Đã thanh toán / đặt cọc</span><strong style="color:#16a34a"><?= formatPrice($payInfo['da_thanh_toan']) ?></strong></div>
                <div class="info-item"><span>Số tiền còn lại</span><strong style="color:#ea580c"><?= formatPrice($payInfo['con_lai']) ?></strong></div>
            </div>
        </div>
        <div class="footer-note">
            Phiếu đặt phòng này được cấp bởi <?= SITE_NAME ?> · <?= date('d/m/Y H:i') ?><br>
            Vui lòng xuất trình phiếu này khi nhận phòng
        </div>
    </div>
</div>
</body>
</html>
