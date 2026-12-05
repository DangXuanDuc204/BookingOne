<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Lấy danh sách đơn đặt phòng để hiển thị cuộc trò chuyện
$stmt = $db->prepare("
    SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Ngay_Tao,
           k.Ten_Khach_San,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    WHERE dp.Ma_Nguoi_Dung = :uid
    ORDER BY dp.Ngay_Tao DESC
");
$stmt->execute([':uid' => $uid]);
$danhSach = $stmt->fetchAll();

// Tin nhắn demo từ session
$chatSessions = $_SESSION['chat_demo'] ?? [];

$pageTitle = 'Tin nhắn – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-comments"></i> Trung tâm tin nhắn</h1>
        <p>Liên hệ trực tiếp với khách sạn về đặt phòng của bạn</p>
    </div>

    <?php if (!empty($danhSach)): ?>
    <div class="conversation-list">
        <?php foreach ($danhSach as $dp):
            $msgs = $chatSessions[$dp['Ma_Dat_Phong']] ?? [];
            $lastMsg = !empty($msgs) ? end($msgs)['text'] : 'Xin chào, khách sạn có thể hỗ trợ gì cho bạn?';
            $unread = empty($msgs) ? 1 : 0;
        ?>
        <a href="<?= BASE_URL ?>chat-khach-san.php?booking_id=<?= $dp['Ma_Dat_Phong'] ?>" class="conversation-item">
            <div class="ci-img">
                <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], '') ?>"
                     alt="<?= e($dp['Ten_Khach_San']) ?>">
            </div>
            <div class="ci-body">
                <div class="ci-top">
                    <strong><?= e($dp['Ten_Khach_San']) ?></strong>
                    <span class="ci-time"><?= dateVN($dp['Ngay_Tao']) ?></span>
                </div>
                <div class="ci-code"><?= e($dp['Ma_Don_Dat_Phong']) ?></div>
                <div class="ci-last"><?= e(mb_substr($lastMsg, 0, 60)) ?>...</div>
            </div>
            <?php if ($unread > 0): ?>
            <span class="ci-unread"><?= $unread ?></span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-regular fa-comments"></i>
        <p>Bạn chưa có cuộc trò chuyện nào.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
    </div>
    <?php endif; ?>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
