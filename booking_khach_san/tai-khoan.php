<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Thống kê đặt phòng
$stmtStat = $db->prepare("
    SELECT
        COUNT(*) AS tong,
        SUM(Trang_Thai_Dat_Phong = 'cho_xac_nhan') AS cho_xac_nhan,
        SUM(Trang_Thai_Dat_Phong IN ('da_tra_phong','da_nhan_phong')) AS hoan_thanh,
        SUM(Trang_Thai_Dat_Phong = 'da_huy') AS da_huy
    FROM DATPHONG WHERE Ma_Nguoi_Dung = :uid
");
$stmtStat->execute([':uid' => $uid]);
$stat = $stmtStat->fetch();

// Số yêu thích
$stmtYT = $db->prepare("SELECT COUNT(*) FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung = :uid");
$stmtYT->execute([':uid' => $uid]);
$soYeuThich = (int)$stmtYT->fetchColumn();

// 3 đơn gần nhất
$stmtDP = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, k.Dia_Chi, tt.Ten_Tinh_Thanh,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Nguoi_Dung = :uid
    ORDER BY dp.Ngay_Tao DESC LIMIT 3
");
$stmtDP->execute([':uid' => $uid]);
$donGanNhat = $stmtDP->fetchAll();

// Thông tin user
$stmtUser = $db->prepare("SELECT Ho_Ten, Email, So_Dien_Thoai, Ngay_Tao FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid");
$stmtUser->execute([':uid' => $uid]);
$user = $stmtUser->fetch();

$pageTitle = 'Tài khoản của tôi – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="tva-hero-card">
        <div>
            <h1>Xin chào, <?= e(currentUserName()) ?>!</h1>
            <p>Quản lý đặt phòng, trạng thái thanh toán và ưu đãi dành riêng cho bạn.</p>
        </div>
        <a href="<?= BASE_URL ?>khach-san.php" class="tva-hero-cta">
            <i class="fa-solid fa-magnifying-glass"></i> Tìm khách sạn mới
        </a>
    </div>

    <!-- Thống kê -->
    <div class="user-stat-grid">
        <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="user-stat-card">
            <div class="usc-icon" style="background:#e6f3fe;color:#0194f3"><i class="fa-solid fa-calendar-check"></i></div>
            <div class="usc-info">
                <span class="usc-num"><?= (int)$stat['tong'] ?></span>
                <span class="usc-label">Tổng đặt phòng</span>
            </div>
        </a>
        <a href="<?= BASE_URL ?>dat-phong-cua-toi.php?status=cho_xac_nhan" class="user-stat-card">
            <div class="usc-icon" style="background:#fff7ed;color:#f59e0b"><i class="fa-solid fa-clock"></i></div>
            <div class="usc-info">
                <span class="usc-num"><?= (int)$stat['cho_xac_nhan'] ?></span>
                <span class="usc-label">Chờ xác nhận</span>
            </div>
        </a>
        <a href="<?= BASE_URL ?>dat-phong-cua-toi.php?status=da_tra_phong" class="user-stat-card">
            <div class="usc-icon" style="background:#f0fdf4;color:#16a34a"><i class="fa-solid fa-circle-check"></i></div>
            <div class="usc-info">
                <span class="usc-num"><?= (int)$stat['hoan_thanh'] ?></span>
                <span class="usc-label">Đã hoàn thành</span>
            </div>
        </a>
        <a href="<?= BASE_URL ?>yeu-thich.php" class="user-stat-card">
            <div class="usc-icon" style="background:#fdf4ff;color:#9333ea"><i class="fa-solid fa-heart"></i></div>
            <div class="usc-info">
                <span class="usc-num"><?= $soYeuThich ?></span>
                <span class="usc-label">Yêu thích</span>
            </div>
        </a>
    </div>

    <!-- Truy cập nhanh -->
    <div class="user-card">
        <h2 class="user-card-title">Truy cập nhanh</h2>
        <div class="quick-links">
            <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="quick-link">
                <i class="fa-solid fa-calendar-check"></i><span>Đặt phòng của tôi</span>
            </a>
            <a href="<?= BASE_URL ?>yeu-thich.php" class="quick-link">
                <i class="fa-solid fa-heart"></i><span>Yêu thích</span>
            </a>
            <a href="<?= BASE_URL ?>ma-giam-gia.php" class="quick-link">
                <i class="fa-solid fa-ticket"></i><span>Mã giảm giá</span>
            </a>
            <a href="<?= BASE_URL ?>ho-so.php" class="quick-link">
                <i class="fa-solid fa-user-pen"></i><span>Hồ sơ</span>
            </a>
        </div>
    </div>

    <!-- Đơn gần nhất -->
    <div class="user-card">
        <div class="user-card-header">
            <h2 class="user-card-title">Đặt phòng gần đây</h2>
            <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="user-card-link">Xem tất cả</a>
        </div>
        <?php if (!empty($donGanNhat)): ?>
        <div class="booking-history-list">
            <?php foreach ($donGanNhat as $dp):
                $statusMap = [
                    'cho_xac_nhan' => ['label'=>'Chờ xác nhận','class'=>'status--pending'],
                    'da_xac_nhan'  => ['label'=>'Đã xác nhận', 'class'=>'status--confirmed'],
                    'da_nhan_phong'=> ['label'=>'Đang lưu trú','class'=>'status--checkin'],
                    'da_tra_phong' => ['label'=>'Đã hoàn thành','class'=>'status--done'],
                    'da_huy'       => ['label'=>'Đã hủy',      'class'=>'status--cancelled'],
                ];
                $st = $statusMap[$dp['Trang_Thai_Dat_Phong']] ?? ['label'=>$dp['Trang_Thai_Dat_Phong'],'class'=>''];
            ?>
            <div class="booking-history-card">
                <div class="bhc-img">
                    <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], $dp['Ten_Tinh_Thanh']) ?>"
                         alt="<?= e($dp['Ten_Khach_San']) ?>">
                </div>
                <div class="bhc-body">
                    <div class="bhc-top">
                        <h3><?= e($dp['Ten_Khach_San']) ?></h3>
                        <span class="booking-status-badge <?= $st['class'] ?>"><?= $st['label'] ?></span>
                    </div>
                    <p class="bhc-addr"><i class="fa-solid fa-location-dot"></i> <?= e($dp['Ten_Tinh_Thanh']) ?></p>
                    <div class="bhc-dates">
                        <span><i class="fa-regular fa-calendar"></i> <?= dateVN($dp['Ngay_Nhan_Phong']) ?></span>
                        <i class="fa-solid fa-arrow-right fa-xs"></i>
                        <span><?= dateVN($dp['Ngay_Tra_Phong']) ?></span>
                        <span class="bhc-nights"><?= (int)$dp['So_Dem'] ?> đêm</span>
                    </div>
                    <div class="bhc-footer">
                        <span class="bhc-total"><?= formatPrice($dp['Tong_Tien']) ?></span>
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>"
                           class="btn btn-outline-primary btn-sm">Xem chi tiết</a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="user-empty">
            <i class="fa-solid fa-suitcase-rolling"></i>
            <p>Bạn chưa có đặt phòng nào.</p>
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
        </div>
        <?php endif; ?>
    </div>

</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
