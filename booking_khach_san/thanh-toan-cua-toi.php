<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Tổng hợp số liệu giao dịch thực tế từ bảng THANHTOAN của tài khoản
$stmtSummary = $db->prepare("
    SELECT COUNT(*) AS total_tx,
           SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN 1 ELSE 0 END) AS paid_tx,
           COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS total_paid_amount,
           SUM(CASE WHEN tt.Trang_Thai = 'cho_thanh_toan' THEN 1 ELSE 0 END) AS pending_tx
    FROM THANHTOAN tt
    JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    WHERE dp.Ma_Nguoi_Dung = :uid
");
$stmtSummary->execute([':uid' => $uid]);
$paySummary = $stmtSummary->fetch(PDO::FETCH_ASSOC) ?: [
    'total_tx' => 0, 'paid_tx' => 0, 'total_paid_amount' => 0, 'pending_tx' => 0,
];

// Lấy các kênh thanh toán thực tế đã từng phát sinh trên THANHTOAN
$stmtGw = $db->prepare("
    SELECT tt.Cong_Thanh_Toan, COUNT(*) AS tx_count,
           MAX(tt.Ngay_Thanh_Toan) AS last_used
    FROM THANHTOAN tt
    JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    WHERE dp.Ma_Nguoi_Dung = :uid
    GROUP BY tt.Cong_Thanh_Toan
    ORDER BY last_used DESC
");
$stmtGw->execute([':uid' => $uid]);
$usedGateways = $stmtGw->fetchAll(PDO::FETCH_ASSOC);

// Lấy 15 bản ghi giao dịch VNPAY / ngân hàng thực tế gần nhất từ THANHTOAN
$stmt = $db->prepare("
    SELECT tt.Ma_Thanh_Toan, tt.Ma_Giao_Dich, tt.So_Tien, tt.Trang_Thai, tt.Cong_Thanh_Toan, tt.Ngay_Thanh_Toan,
           dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Chinh_Sach_Coc_Ap_Dung, dp.Ty_Le_Coc_Ap_Dung,
           k.Ten_Khach_San
    FROM THANHTOAN tt
    JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
    WHERE dp.Ma_Nguoi_Dung = :uid
    ORDER BY tt.Ngay_Thanh_Toan DESC, tt.Ma_Thanh_Toan DESC
    LIMIT 15
");
$stmt->execute([':uid' => $uid]);
$recentTT = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Thanh toán của tôi – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-credit-card"></i> Thanh toán của tôi</h1>
        <p>Theo dõi lịch sử giao dịch VNPAY và chuyển khoản ngân hàng thực tế của bạn</p>
    </div>

    <!-- Tổng quan thanh toán thực tế từ bảng THANHTOAN (không dùng thẻ demo ảo) -->
    <div class="user-card">
        <div class="user-card-header">
            <h2 class="user-card-title"><i class="fa-solid fa-wallet"></i> Tổng quan thanh toán thực tế</h2>
            <a href="<?= BASE_URL ?>giao-dich.php" class="btn btn-outline-primary btn-sm"><i class="fa-solid fa-receipt"></i> Xem tất cả giao dịch</a>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:14px">
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px">
                <div style="font-size:12px;color:#64748b">Tổng đã thanh toán xác nhận</div>
                <div style="font-size:18px;font-weight:800;color:#16a34a;margin-top:4px"><?= formatPrice((float)$paySummary['total_paid_amount']) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px">
                <div style="font-size:12px;color:#64748b">Giao dịch thành công</div>
                <div style="font-size:18px;font-weight:800;color:#0f172a;margin-top:4px"><?= (int)$paySummary['paid_tx'] ?> / <?= (int)$paySummary['total_tx'] ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px">
                <div style="font-size:12px;color:#64748b">Đang chờ thanh toán / đối soát</div>
                <div style="font-size:18px;font-weight:800;color:#d97706;margin-top:4px"><?= (int)$paySummary['pending_tx'] ?></div>
            </div>
        </div>

        <div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;padding:11px 14px;font-size:13px;color:#0369a1;line-height:1.5">
            <i class="fa-solid fa-shield-halved"></i>
            BookingOne <strong>không lưu trữ số thẻ ngân hàng</strong> trên hệ thống. Mọi giao dịch thanh toán trực tuyến được xử lý trực tiếp qua cổng <strong>VNPAY</strong> hoặc thanh toán tại khách sạn theo chính sách cọc của từng đơn đặt phòng.
        </div>

        <?php if (!empty($usedGateways)): ?>
        <div style="margin-top:12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <span style="font-size:12.5px;color:#64748b;font-weight:600">Kênh bạn đã sử dụng:</span>
            <?php foreach ($usedGateways as $gw): ?>
            <span style="display:inline-flex;align-items:center;gap:6px;background:#f1f5f9;border:1px solid #e2e8f0;color:#1e293b;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600">
                <i class="fa-solid fa-building-columns" style="color:#0284c7"></i>
                <?= e(getPaymentGatewayLabel((string)($gw['Cong_Thanh_Toan'] ?? ''))) ?>
                <span style="color:#64748b">(<?= (int)$gw['tx_count'] ?>)</span>
            </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Lịch sử giao dịch VNPAY / ngân hàng thực tế từ THANHTOAN -->
    <div class="user-card">
        <div class="user-card-header">
            <h2 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Bản ghi thanh toán thực tế (VNPAY / Ngân hàng)</h2>
            <a href="<?= BASE_URL ?>giao-dich.php" class="user-card-link">Xem đầy đủ</a>
        </div>
        <?php if (!empty($recentTT)): ?>
        <div class="transaction-list">
            <?php foreach ($recentTT as $tt):
                $txMeta  = getTransactionStatusMeta((string)($tt['Trang_Thai'] ?? ''));
                $stClass = $txMeta['class'];
                $stLabel = $txMeta['label'];
                $dpMeta  = getBookingPaymentStatusMeta((string)($tt['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), $tt);
            ?>
            <div class="transaction-card">
                <div class="tc-left">
                    <div class="tc-icon"><i class="fa-solid fa-receipt"></i></div>
                    <div class="tc-info">
                        <strong>
                            <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= (int)$tt['Ma_Dat_Phong'] ?>" style="color:inherit;text-decoration:none">
                                <?= e($tt['Ten_Khach_San']) ?>
                            </a>
                        </strong>
                        <span class="tc-code">
                            Đơn <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= (int)$tt['Ma_Dat_Phong'] ?>" style="color:#0284c7;font-weight:700"><?= e($tt['Ma_Don_Dat_Phong']) ?></a>
                            · Trạng thái đơn: <strong><?= e($dpMeta['label']) ?></strong>
                        </span>
                        <span class="tc-method">
                            <?= e(getPaymentGatewayLabel((string)($tt['Cong_Thanh_Toan'] ?? ''))) ?>
                            <?php if (!empty($tt['Ma_Giao_Dich'])): ?>
                            · Mã GD: <code style="font-size:11.5px;color:#0f172a"><?= e((string)$tt['Ma_Giao_Dich']) ?></code>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
                <div class="tc-right">
                    <span class="tc-amount"><?= formatPrice((float)$tt['So_Tien']) ?></span>
                    <span class="booking-status-badge <?= e($stClass) ?>">GD: <?= e($stLabel) ?></span>
                    <span class="tc-date"><?= dateVN($tt['Ngay_Thanh_Toan']) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="user-empty" style="padding:24px 0">
            <i class="fa-solid fa-receipt"></i>
            <p>Bạn chưa có giao dịch thanh toán nào được ghi nhận.</p>
        </div>
        <?php endif; ?>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
