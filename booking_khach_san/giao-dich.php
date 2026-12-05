<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Lấy giao dịch từ THANHTOAN join DATPHONG
$stmt = $db->prepare("
    SELECT tt.Ma_Thanh_Toan, tt.Ma_Giao_Dich, tt.Cong_Thanh_Toan,
           tt.So_Tien, tt.Trang_Thai, tt.Noi_Dung, tt.Ngay_Thanh_Toan,
           dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong,
           dp.Trang_Thai_Thanh_Toan, dp.Tong_Tien, dp.Chinh_Sach_Coc_Ap_Dung, dp.Ty_Le_Coc_Ap_Dung, dp.So_Tien_Can_Coc,
           k.Ten_Khach_San, tt2.Ten_Tinh_Thanh
    FROM THANHTOAN tt
    JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
    JOIN TINH_THANH tt2 ON tt2.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Nguoi_Dung = :uid
    ORDER BY tt.Ngay_Thanh_Toan DESC, tt.Ma_Thanh_Toan DESC
");
$stmt->execute([':uid' => $uid]);
$giaoDich = $stmt->fetchAll();

// Nếu không có THANHTOAN thì lấy từ DATPHONG
if (empty($giaoDich)) {
    $stmt2 = $db->prepare("
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Tong_Tien,
               dp.Trang_Thai_Thanh_Toan, dp.Chinh_Sach_Coc_Ap_Dung, dp.Ty_Le_Coc_Ap_Dung, dp.So_Tien_Can_Coc, dp.Ngay_Tao,
               k.Ten_Khach_San, tt.Ten_Tinh_Thanh
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE dp.Ma_Nguoi_Dung = :uid
        ORDER BY dp.Ngay_Tao DESC
    ");
    $stmt2->execute([':uid' => $uid]);
    $fromDP = $stmt2->fetchAll();
}

$pageTitle = 'Danh sách giao dịch – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-list-check"></i> Danh sách giao dịch</h1>
        <p>Lịch sử thanh toán và đặt cọc VNPAY của bạn</p>
    </div>

    <?php if (!empty($giaoDich)): ?>
    <div class="transaction-list">
        <?php foreach ($giaoDich as $gd):
            $txMeta  = getTransactionStatusMeta((string)($gd['Trang_Thai'] ?? ''));
            $stClass = $txMeta['class'];
            $stLabel = $txMeta['label'];
            $dpPayMeta = getBookingPaymentStatusMeta((string)($gd['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), $gd);
        ?>
        <div class="transaction-card">
            <div class="tc-left">
                <div class="tc-icon"><i class="fa-solid fa-receipt"></i></div>
                <div class="tc-info">
                    <strong><?= e($gd['Ten_Khach_San']) ?></strong>
                    <span class="tc-code"><?= e($gd['Ma_Don_Dat_Phong']) ?> · Đơn: <strong><?= e($dpPayMeta['label']) ?></strong></span>
                    <?php if (!empty($gd['Ma_Giao_Dich'])): ?>
                    <span class="tc-txid">Mã GD: <?= e($gd['Ma_Giao_Dich']) ?></span>
                    <?php endif; ?>
                    <span class="tc-method"><i class="fa-solid fa-credit-card"></i> <?= e(getPaymentGatewayLabel((string)($gd['Cong_Thanh_Toan'] ?? ''))) ?></span>
                </div>
            </div>
            <div class="tc-right">
                <span class="tc-amount"><?= formatPrice($gd['So_Tien']) ?></span>
                <span class="booking-status-badge <?= e($stClass) ?>">GD: <?= e($stLabel) ?></span>
                <span class="tc-date"><?= dateVN($gd['Ngay_Thanh_Toan']) ?></span>
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $gd['Ma_Dat_Phong'] ?>" class="btn btn-outline-primary btn-sm">Chi tiết</a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php elseif (!empty($fromDP)): ?>
    <div class="transaction-list">
        <?php foreach ($fromDP as $dp):
            $payMeta = getBookingPaymentStatusMeta((string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), $dp);
            $stClass = $payMeta['class'];
            $stLabel = $payMeta['label'];
        ?>
        <div class="transaction-card">
            <div class="tc-left">
                <div class="tc-icon"><i class="fa-solid fa-receipt"></i></div>
                <div class="tc-info">
                    <strong><?= e($dp['Ten_Khach_San']) ?></strong>
                    <span class="tc-code"><?= e($dp['Ma_Don_Dat_Phong']) ?></span>
                    <span class="tc-method"><i class="fa-solid fa-credit-card"></i> Thanh toán tại khách sạn</span>
                </div>
            </div>
            <div class="tc-right">
                <span class="tc-amount"><?= formatPrice($dp['Tong_Tien']) ?></span>
                <span class="booking-status-badge <?= $stClass ?>"><?= $stLabel ?></span>
                <span class="tc-date"><?= dateVN($dp['Ngay_Tao']) ?></span>
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>" class="btn btn-outline-primary btn-sm">Chi tiết</a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php else: ?>
    <div class="user-empty">
        <i class="fa-solid fa-receipt"></i>
        <p>Bạn chưa có giao dịch nào.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
    </div>
    <?php endif; ?>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
