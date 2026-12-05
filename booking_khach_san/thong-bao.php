<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
if (!isset($_SESSION['read_notifs']) || !is_array($_SESSION['read_notifs'])) {
    $_SESSION['read_notifs'] = [];
}
if (!isset($_SESSION['read_notifs'][$uid]) || !is_array($_SESSION['read_notifs'][$uid])) {
    $_SESSION['read_notifs'][$uid] = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        echo 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
        exit;
    }
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'mark_read') {
        $k = trim((string)($_POST['notif_key'] ?? ''));
        if ($k !== '') {
            $_SESSION['read_notifs'][$uid][$k] = true;
        }
    } elseif ($act === 'mark_all_read') {
        $keys = $_POST['notif_keys'] ?? [];
        if (is_array($keys)) {
            foreach ($keys as $k) {
                $k = trim((string)$k);
                if ($k !== '') {
                    $_SESSION['read_notifs'][$uid][$k] = true;
                }
            }
        }
    }
    header('Location: ' . BASE_URL . 'thong-bao.php');
    exit;
}

// Lấy đơn đặt phòng gần nhất để tạo thông báo thật
$stmtDP = $db->prepare("
    SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong,
           dp.Ngay_Nhan_Phong, dp.Ngay_Tao, k.Ten_Khach_San
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    WHERE dp.Ma_Nguoi_Dung = :uid
    ORDER BY dp.Ngay_Tao DESC LIMIT 5
");
$stmtDP->execute([':uid'=>$uid]);
$donGanNhat = $stmtDP->fetchAll();

// Tạo danh sách thông báo từ dữ liệu thật + demo
$notifications = [];

foreach ($donGanNhat as $dp) {
    $statusLabel = [
        'cho_xac_nhan' => 'đang chờ xác nhận',
        'da_xac_nhan'  => 'đã được xác nhận',
        'da_nhan_phong'=> 'đang lưu trú',
        'da_tra_phong' => 'đã hoàn thành',
        'da_huy'       => 'đã bị hủy',
    ][$dp['Trang_Thai_Dat_Phong']] ?? $dp['Trang_Thai_Dat_Phong'];

    $icon = [
        'cho_xac_nhan' => ['fa-clock','#f59e0b'],
        'da_xac_nhan'  => ['fa-circle-check','#16a34a'],
        'da_tra_phong' => ['fa-circle-check','#0194f3'],
        'da_huy'       => ['fa-ban','#ef4444'],
    ][$dp['Trang_Thai_Dat_Phong']] ?? ['fa-bell','#64748b'];

    $notifications[] = [
        'icon'    => $icon[0],
        'color'   => $icon[1],
        'title'   => 'Đặt phòng ' . $statusLabel,
        'content' => 'Đơn ' . $dp['Ma_Don_Dat_Phong'] . ' tại ' . $dp['Ten_Khach_San'],
        'time'    => $dp['Ngay_Tao'],
        'link'    => BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $dp['Ma_Dat_Phong'],
        'read'    => false,
    ];

    // Nhắc check-in nếu trong 2 ngày tới
    $daysToCheckin = (int)((strtotime($dp['Ngay_Nhan_Phong']) - time()) / 86400);
    if ($daysToCheckin >= 0 && $daysToCheckin <= 2 && $dp['Trang_Thai_Dat_Phong'] === 'da_xac_nhan') {
        $notifications[] = [
            'icon'    => 'fa-bell-ring',
            'color'   => '#ff5e1f',
            'title'   => 'Nhắc nhở nhận phòng',
            'content' => 'Bạn sẽ nhận phòng tại ' . $dp['Ten_Khach_San'] . ' vào ' . dateVN($dp['Ngay_Nhan_Phong']),
            'time'    => date('Y-m-d H:i:s'),
            'link'    => BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $dp['Ma_Dat_Phong'],
            'read'    => false,
        ];
    }
}

// Thông báo trạng thái hồ sơ hợp tác đối tác (BC84.2)
$userEmail = trim((string)($_SESSION['user_email'] ?? ''));
try {
    $stHT = $db->prepare("
        SELECT Ma_Ho_So, Ten_Khach_San, Trang_Thai, Phan_Hoi_Admin, Ngay_Cap_Nhat
        FROM   YEU_CAU_HOP_TAC
        WHERE  Ma_Nguoi_Dung_Gui = :uid1
            OR Ma_Tai_Khoan_Doi_Tac = :uid2
            OR (:uemail <> '' AND LOWER(Email) = LOWER(:uemail2))
        ORDER  BY Ngay_Cap_Nhat DESC
        LIMIT  5
    ");
    $stHT->execute([':uid1' => $uid, ':uid2' => $uid, ':uemail' => $userEmail, ':uemail2' => $userEmail]);
    foreach ($stHT->fetchAll(PDO::FETCH_ASSOC) as $ht) {
        $htLabel = [
            'moi_tiep_nhan' => 'đã được tiếp nhận (Chờ xác minh)',
            'dang_xac_minh' => 'đang được Admin xác minh',
            'can_bo_sung'   => 'cần bổ sung hồ sơ',
            'da_duyet'      => 'đã được phê duyệt cấp quyền đối tác',
            'tu_choi'       => 'đã bị từ chối',
        ][$ht['Trang_Thai']] ?? $ht['Trang_Thai'];
        $htColor = [
            'moi_tiep_nhan' => '#0284c7',
            'dang_xac_minh' => '#d97706',
            'can_bo_sung'   => '#ea580c',
            'da_duyet'      => '#16a34a',
            'tu_choi'       => '#dc2626',
        ][$ht['Trang_Thai']] ?? '#64748b';
        $notifications[] = [
            'icon'    => 'fa-handshake',
            'color'   => $htColor,
            'title'   => 'Hồ sơ hợp tác ' . $ht['Ma_Ho_So'] . ' ' . $htLabel,
            'content' => $ht['Ten_Khach_San'] . (!empty($ht['Phan_Hoi_Admin']) ? ' — Phản hồi: ' . $ht['Phan_Hoi_Admin'] : ''),
            'time'    => $ht['Ngay_Cap_Nhat'],
            'link'    => BASE_URL . ($ht['Trang_Thai'] === 'da_duyet' ? 'admin/khach-san/' : 'hop-tac.php#partner-lookup'),
            'read'    => false,
        ];
    }
} catch (Throwable $e) {
}

// Thông báo thay đổi trạng thái yêu cầu đặt phòng (BC88.3)
try {
    $stYC = $db->prepare("
        SELECT y.Ma_Tra_Cuu, y.Trang_Thai, y.Ghi_Chu_Xu_Ly, y.Ngay_Tao, y.Ngay_Xu_Ly, k.Ten_Khach_San
        FROM YEU_CAU_DAT_PHONG y
        JOIN KHACHSAN k ON k.Ma_Khach_San = y.Ma_Khach_San
        WHERE y.Ma_Nguoi_Dung = :uid
        ORDER BY COALESCE(y.Ngay_Xu_Ly, y.Ngay_Tao) DESC
        LIMIT 10
    ");
    $stYC->execute([':uid' => $uid]);
    foreach ($stYC->fetchAll(PDO::FETCH_ASSOC) as $yc) {
        $ycTitleMap = [
            'cho_xu_ly'              => ['Yêu cầu ' . $yc['Ma_Tra_Cuu'] . ' đang chờ xử lý', 'fa-clock', '#d97706'],
            'dang_lien_he'           => ['Yêu cầu ' . $yc['Ma_Tra_Cuu'] . ' đang được liên hệ', 'fa-phone-volume', '#0284c7'],
            'cho_khach_san_xac_nhan' => ['Yêu cầu ' . $yc['Ma_Tra_Cuu'] . ' đang chờ khách sạn xác nhận', 'fa-hourglass-half', '#0369a1'],
            'da_xac_nhan'            => ['Yêu cầu ' . $yc['Ma_Tra_Cuu'] . ' đã được khách sạn xác nhận', 'fa-circle-check', '#16a34a'],
            'tu_choi'                => ['Yêu cầu ' . $yc['Ma_Tra_Cuu'] . ' không thể đáp ứng', 'fa-circle-xmark', '#dc2626'],
            'da_huy'                 => ['Yêu cầu ' . $yc['Ma_Tra_Cuu'] . ' đã hủy', 'fa-ban', '#64748b'],
        ];
        $metaYC = $ycTitleMap[$yc['Trang_Thai']] ?? ['Cập nhật yêu cầu ' . $yc['Ma_Tra_Cuu'], 'fa-paper-plane', '#0284c7'];
        $contentYC = $yc['Ten_Khach_San'];
        if ($yc['Trang_Thai'] === 'da_xac_nhan') {
            $contentYC .= ' — Yêu cầu đã được xác nhận (chưa phải đặt phòng được đảm bảo hoặc đã thanh toán).';
        } elseif ($yc['Trang_Thai'] === 'tu_choi' && !empty($yc['Ghi_Chu_Xu_Ly'])) {
            $contentYC .= ' — Lý do: ' . $yc['Ghi_Chu_Xu_Ly'];
        } elseif (!empty($yc['Ghi_Chu_Xu_Ly'])) {
            $contentYC .= ' — ' . $yc['Ghi_Chu_Xu_Ly'];
        }
        $nKey = 'yc_' . $yc['Ma_Tra_Cuu'] . '_' . $yc['Trang_Thai'];
        $notifications[] = [
            'key'     => $nKey,
            'icon'    => $metaYC[1],
            'color'   => $metaYC[2],
            'title'   => $metaYC[0],
            'content' => $contentYC,
            'time'    => !empty($yc['Ngay_Xu_Ly']) ? $yc['Ngay_Xu_Ly'] : $yc['Ngay_Tao'],
            'link'    => BASE_URL . 'yeu-cau-cua-toi.php',
            'read'    => ($yc['Trang_Thai'] === 'cho_xu_ly') || !empty($_SESSION['read_notifs'][$uid][$nKey]),
        ];
    }
} catch (Throwable $e) {
}

$unreadCount = count(array_filter($notifications, fn($n) => !$n['read']));

$pageTitle = 'Thông báo – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
        <div style="display:flex;align-items:center;gap:10px">
            <h1><i class="fa-solid fa-bell"></i> Thông báo</h1>
            <?php if ($unreadCount > 0): ?>
            <span class="notif-unread-badge"><?= $unreadCount ?> chưa đọc</span>
            <?php endif; ?>
        </div>
        <?php if ($unreadCount > 0): ?>
        <form method="POST" action="<?= BASE_URL ?>thong-bao.php" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="mark_all_read">
            <?php foreach ($notifications as $ni): if (!$ni['read']): ?>
            <input type="hidden" name="notif_keys[]" value="<?= e((string)($ni['key'] ?? md5($ni['title'] . $ni['time']))) ?>">
            <?php endif; endforeach; ?>
            <button type="submit" class="btn btn-outline btn-sm" style="font-size:12.5px"><i class="fa-solid fa-check-double"></i> Đánh dấu tất cả đã đọc</button>
        </form>
        <?php endif; ?>
    </div>

    <?php if (!empty($notifications)): ?>
    <div class="notification-list">
        <?php foreach ($notifications as $n): ?>
        <a href="<?= e($n['link']) ?>" class="notification-card <?= !$n['read']?'notif--unread':'' ?>">
            <div class="notif-icon" style="background:<?= $n['color'] ?>22;color:<?= $n['color'] ?>">
                <i class="fa-solid <?= $n['icon'] ?>"></i>
            </div>
            <div class="notif-body">
                <div class="notif-title"><?= e($n['title']) ?></div>
                <div class="notif-content"><?= e($n['content']) ?></div>
                <div class="notif-time">
                    <i class="fa-regular fa-clock"></i>
                    <?php
                    $diff = time() - strtotime($n['time']);
                    if ($diff < 60) echo 'Vừa xong';
                    elseif ($diff < 3600) echo (int)($diff/60) . ' phút trước';
                    elseif ($diff < 86400) echo (int)($diff/3600) . ' giờ trước';
                    else echo dateVN($n['time']);
                    ?>
                </div>
            </div>
            <?php if (!$n['read']): ?>
            <div class="notif-dot"></div>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-regular fa-bell"></i>
        <p>Bạn chưa có thông báo nào.</p>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
