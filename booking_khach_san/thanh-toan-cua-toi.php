<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Lấy 5 giao dịch gần nhất
$stmt = $db->prepare("
    SELECT tt.Ma_Giao_Dich, tt.So_Tien, tt.Trang_Thai, tt.Cong_Thanh_Toan, tt.Ngay_Thanh_Toan,
           dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Chinh_Sach_Coc_Ap_Dung, dp.Ty_Le_Coc_Ap_Dung,
           k.Ten_Khach_San
    FROM THANHTOAN tt
    JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
    WHERE dp.Ma_Nguoi_Dung = :uid
    ORDER BY tt.Ngay_Thanh_Toan DESC, tt.Ma_Thanh_Toan DESC LIMIT 5
");
$stmt->execute([':uid' => $uid]);
$recentTT = $stmt->fetchAll();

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
        <p>Quản lý phương thức thanh toán và lịch sử</p>
    </div>

    <!-- Phương thức thanh toán -->
    <div class="user-card">
        <div class="user-card-header">
            <h2 class="user-card-title"><i class="fa-solid fa-wallet"></i> Phương thức thanh toán</h2>
            <a href="<?= BASE_URL ?>giao-dich.php" class="btn btn-outline-primary btn-sm"><i class="fa-solid fa-receipt"></i> Xem giao dịch</a>
        </div>
        <div class="payment-method-grid">
            <div class="payment-method-card payment-method-card--active">
                <div class="pmc-icon"><i class="fa-solid fa-hotel"></i></div>
                <div class="pmc-info">
                    <strong>Thanh toán tại khách sạn</strong>
                    <span>Thanh toán khi nhận phòng</span>
                </div>
                <span class="pmc-badge">Mặc định</span>
            </div>
            <div class="payment-method-card payment-method-card--demo">
                <div class="pmc-icon"><i class="fa-solid fa-credit-card"></i></div>
                <div class="pmc-info">
                    <strong>Thẻ ngân hàng (ATM / Visa / MasterCard)</strong>
                    <span>Thanh toán trực tiếp qua cổng VNPay khi đặt phòng (không lưu số thẻ trên hệ thống)</span>
                </div>
                <span class="pmc-badge" style="background:#f1f5f9;color:#475569">Qua cổng VNPay</span>
            </div>
            <div class="payment-method-card payment-method-card--demo">
                <div class="pmc-icon" style="color:#0068ff"><i class="fa-solid fa-mobile-screen"></i></div>
                <div class="pmc-info">
                    <strong>Cổng thanh toán điện tử (VNPay Sandbox)</strong>
                    <span>Chọn trực tiếp tại bước xác nhận thanh toán đặt phòng</span>
                </div>
                <span class="pmc-badge" style="background:#e0f2fe;color:#0369a1">Khả dụng khi đặt</span>
            </div>
        </div>
    </div>

    <!-- Lịch sử thanh toán gần nhất -->
    <div class="user-card">
        <div class="user-card-header">
            <h2 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Giao dịch gần đây</h2>
            <a href="<?= BASE_URL ?>giao-dich.php" class="user-card-link">Xem tất cả</a>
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
                        <strong><?= e($tt['Ten_Khach_San']) ?></strong>
                        <span class="tc-code"><?= e($tt['Ma_Don_Dat_Phong']) ?> · Đơn: <strong><?= e($dpMeta['label']) ?></strong></span>
                        <span class="tc-method"><?= e(getPaymentGatewayLabel((string)($tt['Cong_Thanh_Toan'] ?? ''))) ?></span>
                    </div>
                </div>
                <div class="tc-right">
                    <span class="tc-amount"><?= formatPrice($tt['So_Tien']) ?></span>
                    <span class="booking-status-badge <?= e($stClass) ?>">GD: <?= e($stLabel) ?></span>
                    <span class="tc-date"><?= dateVN($tt['Ngay_Thanh_Toan']) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="user-empty" style="padding:24px 0">
            <i class="fa-solid fa-receipt"></i>
            <p>Chưa có giao dịch nào.</p>
        </div>
        <?php endif; ?>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
