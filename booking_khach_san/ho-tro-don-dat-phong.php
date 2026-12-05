<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, k.Ma_Khach_San AS KS_Id, tt.Ten_Tinh_Thanh
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid LIMIT 1
");
$stmt->execute([':id' => $id, ':uid' => $uid]);
$dp = $stmt->fetch();

if (!$dp) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

$status = $dp['Trang_Thai_Dat_Phong'];
$allowedExtend  = ['da_xac_nhan','da_nhan_phong','da_tra_phong','confirmed','completed','checked_in','checked_out'];
$allowedCancel  = ['cho_xac_nhan','da_xac_nhan','pending','confirmed'];
$allowedRefund  = ['da_huy','cancelled'];
$canExtend  = in_array($status, $allowedExtend);
$canCancel  = in_array($status, $allowedCancel);
$canRefund  = in_array($status, $allowedRefund) || $dp['Trang_Thai_Thanh_Toan'] === 'da_thanh_toan';

$options = [
    [
        'icon'  => 'fa-calendar-plus',
        'color' => '#0194f3',
        'bg'    => '#e6f3fe',
        'title' => 'Gia hạn phòng',
        'desc'  => 'Kéo dài thời gian lưu trú thêm vài đêm',
        'btn'   => 'Gia hạn ngay',
        'link'  => BASE_URL . 'gia-han-phong.php?id=' . $id,
        'show'  => $canExtend,
    ],
    [
        'icon'  => 'fa-comments',
        'color' => '#16a34a',
        'bg'    => '#f0fdf4',
        'title' => 'Chat với khách sạn',
        'desc'  => 'Liên hệ trực tiếp với khách sạn về đặt phòng',
        'btn'   => 'Mở chat',
        'link'  => BASE_URL . 'chat-khach-san.php?booking_id=' . $id,
        'show'  => true,
    ],
    [
        'icon'  => 'fa-calendar-xmark',
        'color' => '#ef4444',
        'bg'    => '#fef2f2',
        'title' => 'Hủy đặt phòng',
        'desc'  => 'Hủy đơn đặt phòng này (áp dụng chính sách hủy)',
        'btn'   => 'Hủy đặt phòng',
        'link'  => BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $id . '#cancel',
        'show'  => $canCancel,
    ],
    [
        'icon'  => 'fa-rotate-left',
        'color' => '#d97706',
        'bg'    => '#fff7ed',
        'title' => 'Yêu cầu hoàn tiền',
        'desc'  => 'Gửi yêu cầu hoàn tiền cho đơn đặt phòng này',
        'btn'   => 'Yêu cầu hoàn tiền',
        'link'  => BASE_URL . 'hoan-tien.php?booking_id=' . $id,
        'show'  => $canRefund,
    ],
    [
        'icon'  => 'fa-pen-to-square',
        'color' => '#9333ea',
        'bg'    => '#fdf4ff',
        'title' => 'Cập nhật thông tin liên hệ',
        'desc'  => 'Thay đổi tên, email, số điện thoại liên hệ',
        'btn'   => 'Cập nhật',
        'link'  => BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $id,
        'show'  => true,
    ],
    [
        'icon'  => 'fa-headset',
        'color' => '#0284c7',
        'bg'    => '#f0f9ff',
        'title' => 'Liên hệ hỗ trợ BookingOne',
        'desc'  => 'Gặp vấn đề? Đội ngũ hỗ trợ 24/7 luôn sẵn sàng',
        'btn'   => 'Liên hệ hỗ trợ',
        'link'  => BASE_URL . 'ho-tro.php',
        'show'  => true,
    ],
];

$pageTitle = 'Hỗ trợ đặt phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-headset"></i> Hỗ trợ đặt phòng</h1>
        <p>Chọn vấn đề bạn cần hỗ trợ</p>
    </div>

    <!-- Thông tin đơn -->
    <div class="user-card" style="margin-bottom:20px">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
            <div style="flex:1;min-width:0">
                <strong style="font-size:16px"><?= e($dp['Ten_Khach_San']) ?></strong>
                <div style="font-size:13px;color:#64748b;margin-top:3px">
                    <span><i class="fa-solid fa-hashtag"></i> <?= e($dp['Ma_Don_Dat_Phong']) ?></span>
                    &nbsp;·&nbsp;
                    <span><i class="fa-regular fa-calendar"></i> <?= dateVN($dp['Ngay_Nhan_Phong']) ?> → <?= dateVN($dp['Ngay_Tra_Phong']) ?></span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $id ?>" class="btn btn-outline-primary btn-sm">
                <i class="fa-solid fa-arrow-left"></i> Chi tiết đơn
            </a>
        </div>
    </div>

    <!-- Các lựa chọn hỗ trợ -->
    <div class="support-option-grid">
        <?php foreach ($options as $opt): if (!$opt['show']) continue; ?>
        <div class="support-option-card">
            <div class="soc-icon" style="background:<?= $opt['bg'] ?>;color:<?= $opt['color'] ?>">
                <i class="fa-solid <?= $opt['icon'] ?>"></i>
            </div>
            <div class="soc-body">
                <h3><?= e($opt['title']) ?></h3>
                <p><?= e($opt['desc']) ?></p>
            </div>
            <a href="<?= e($opt['link']) ?>" class="btn btn-outline-primary btn-sm soc-btn">
                <?= e($opt['btn']) ?> <i class="fa-solid fa-chevron-right fa-xs"></i>
            </a>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Chính sách -->
    <div class="user-card" style="margin-top:20px;text-align:center;padding:20px">
        <p style="font-size:14px;color:#64748b;margin:0 0 12px">
            <i class="fa-solid fa-circle-info"></i>
            Xem đầy đủ chính sách hủy phòng và điều kiện hoàn tiền
        </p>
        <a href="<?= BASE_URL ?>chinh-sach-huy.php" class="btn btn-outline-primary btn-sm">
            Chính sách hủy phòng
        </a>
    </div>

</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
