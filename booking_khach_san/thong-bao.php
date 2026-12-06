<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Đọc/ghi trạng thái đã đọc bền vững ngoài webroot kết hợp đồng bộ $_SESSION
$readStateFile = dirname(__DIR__) . '/storage/notifications/read_u' . (int)$uid . '.json';
$loadPersistentReadKeys = static function (string $file): array {
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded) || !isset($decoded['keys']) || !is_array($decoded['keys'])) {
        return [];
    }
    $out = [];
    foreach ($decoded['keys'] as $k => $v) {
        if (is_string($k) && $k !== '' && $v) {
            $out[$k] = true;
        }
    }
    return $out;
};
$savePersistentReadKeys = static function (string $file, array $keys): void {
    try {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        // Giữ tối đa 300 khóa gần nhất để tránh phình tệp
        if (count($keys) > 300) {
            $keys = array_slice($keys, -300, null, true);
        }
        $payload = json_encode(['updated_at' => date('c'), 'keys' => $keys], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($payload)) {
            @file_put_contents($file, $payload, LOCK_EX);
        }
    } catch (Throwable $e) {
        // Fallback an toàn vào session nếu filesystem chỉ đọc
    }
};

if (!isset($_SESSION['read_notifs']) || !is_array($_SESSION['read_notifs'])) {
    $_SESSION['read_notifs'] = [];
}
if (!isset($_SESSION['read_notifs'][$uid]) || !is_array($_SESSION['read_notifs'][$uid])) {
    $_SESSION['read_notifs'][$uid] = [];
}
// Hợp nhất trạng thái đã lưu bền vững với session hiện tại
$persistedKeys = $loadPersistentReadKeys($readStateFile);
if (!empty($persistedKeys)) {
    $_SESSION['read_notifs'][$uid] = array_merge($persistedKeys, $_SESSION['read_notifs'][$uid]);
}
$readNotifsMap = $_SESSION['read_notifs'][$uid];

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
            $savePersistentReadKeys($readStateFile, $_SESSION['read_notifs'][$uid]);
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
            $savePersistentReadKeys($readStateFile, $_SESSION['read_notifs'][$uid]);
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
    ORDER BY dp.Ngay_Tao DESC LIMIT 8
");
$stmtDP->execute([':uid' => $uid]);
$donGanNhat = $stmtDP->fetchAll(PDO::FETCH_ASSOC);

// Tạo danh sách thông báo từ dữ liệu thật
$notifications = [];

foreach ($donGanNhat as $dp) {
    $statusLabel = [
        'cho_xac_nhan'  => 'đang chờ xác nhận',
        'da_xac_nhan'   => 'đã được xác nhận',
        'da_nhan_phong' => 'đang lưu trú',
        'da_tra_phong'  => 'đã hoàn thành',
        'da_huy'        => 'đã bị hủy',
        'khong_den'     => 'không đến nhận phòng',
    ][$dp['Trang_Thai_Dat_Phong']] ?? 'đang được cập nhật';

    $icon = [
        'cho_xac_nhan' => ['fa-clock', '#f59e0b'],
        'da_xac_nhan'  => ['fa-circle-check', '#16a34a'],
        'da_tra_phong' => ['fa-circle-check', '#0194f3'],
        'da_huy'       => ['fa-ban', '#ef4444'],
    ][$dp['Trang_Thai_Dat_Phong']] ?? ['fa-bell', '#64748b'];

    $dpKey = 'dp_' . (int)$dp['Ma_Dat_Phong'] . '_' . (string)$dp['Trang_Thai_Dat_Phong'];
    $notifications[] = [
        'key'     => $dpKey,
        'icon'    => $icon[0],
        'color'   => $icon[1],
        'title'   => 'Đặt phòng ' . $statusLabel,
        'content' => 'Đơn ' . $dp['Ma_Don_Dat_Phong'] . ' tại ' . $dp['Ten_Khach_San'],
        'time'    => $dp['Ngay_Tao'],
        'link'    => BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . (int)$dp['Ma_Dat_Phong'],
        'read'    => !empty($readNotifsMap[$dpKey]),
    ];

    // Nhắc check-in nếu trong 2 ngày tới
    $daysToCheckin = (int)((strtotime((string)$dp['Ngay_Nhan_Phong']) - time()) / 86400);
    if ($daysToCheckin >= 0 && $daysToCheckin <= 2 && $dp['Trang_Thai_Dat_Phong'] === 'da_xac_nhan') {
        $ciKey = 'ci_' . (int)$dp['Ma_Dat_Phong'] . '_' . (string)$dp['Ngay_Nhan_Phong'];
        $notifications[] = [
            'key'     => $ciKey,
            'icon'    => 'fa-bell',
            'color'   => '#ff5e1f',
            'title'   => 'Nhắc nhở nhận phòng',
            'content' => 'Bạn sẽ nhận phòng tại ' . $dp['Ten_Khach_San'] . ' vào ' . dateVN($dp['Ngay_Nhan_Phong']),
            'time'    => date('Y-m-d H:i:s'),
            'link'    => BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . (int)$dp['Ma_Dat_Phong'],
            'read'    => !empty($readNotifsMap[$ciKey]),
        ];
    }
}

// Thông báo trạng thái hồ sơ hợp tác đối tác (dùng đúng currentUserEmail() thay vì $_SESSION['user_email'])
$userEmail = trim(currentUserEmail());
if ($userEmail === '' && $uid > 0) {
    try {
        $stUe = $db->prepare('SELECT Email FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
        $stUe->execute([':uid' => $uid]);
        $userEmail = trim((string)($stUe->fetchColumn() ?: ''));
    } catch (Throwable $e) {
    }
}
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
            'moi_tiep_nhan' => 'đã được tiếp nhận và chờ xem xét',
            'dang_xac_minh' => 'đang được bộ phận đối tác kiểm duyệt',
            'can_bo_sung'   => 'cần bổ sung thông tin hồ sơ',
            'da_duyet'      => 'đã được phê duyệt trở thành đối tác',
            'tu_choi'       => 'chưa được phê duyệt',
        ][$ht['Trang_Thai']] ?? 'đang được cập nhật';
        $htColor = [
            'moi_tiep_nhan' => '#0284c7',
            'dang_xac_minh' => '#d97706',
            'can_bo_sung'   => '#ea580c',
            'da_duyet'      => '#16a34a',
            'tu_choi'       => '#dc2626',
        ][$ht['Trang_Thai']] ?? '#64748b';
        $htKey = 'ht_' . (string)$ht['Ma_Ho_So'] . '_' . (string)$ht['Trang_Thai'];
        $notifications[] = [
            'key'     => $htKey,
            'icon'    => 'fa-handshake',
            'color'   => $htColor,
            'title'   => 'Hồ sơ hợp tác ' . $ht['Ma_Ho_So'] . ' ' . $htLabel,
            'content' => $ht['Ten_Khach_San'] . (!empty($ht['Phan_Hoi_Admin']) ? ' — Phản hồi: ' . $ht['Phan_Hoi_Admin'] : ''),
            'time'    => $ht['Ngay_Cap_Nhat'],
            'link'    => BASE_URL . ($ht['Trang_Thai'] === 'da_duyet' ? 'admin/khach-san/' : 'hop-tac.php#partner-lookup'),
            'read'    => !empty($readNotifsMap[$htKey]),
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
            'read'    => ($yc['Trang_Thai'] === 'cho_xu_ly') || !empty($readNotifsMap[$nKey]),
        ];
    }
} catch (Throwable $e) {
}

usort($notifications, static function (array $a, array $b): int {
    return (int)strtotime((string)($b['time'] ?? '')) <=> (int)strtotime((string)($a['time'] ?? ''));
});

$unreadCount = count(array_filter($notifications, fn($n) => !$n['read']));
$csrfToken = generateCsrfToken();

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
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="mark_all_read">
            <?php foreach ($notifications as $ni): if (!$ni['read']): ?>
            <input type="hidden" name="notif_keys[]" value="<?= e((string)$ni['key']) ?>">
            <?php endif; endforeach; ?>
            <button type="submit" class="btn btn-outline btn-sm" style="font-size:12.5px"><i class="fa-solid fa-check-double"></i> Đánh dấu tất cả đã đọc</button>
        </form>
        <?php endif; ?>
    </div>

    <?php if (!empty($notifications)): ?>
    <div class="notification-list">
        <?php foreach ($notifications as $n): ?>
        <div class="notification-card <?= !$n['read'] ? 'notif--unread' : '' ?>" style="display:flex;align-items:center;gap:12px">
            <a href="<?= e($n['link']) ?>" style="display:flex;align-items:center;gap:12px;flex:1;min-width:0;text-decoration:none;color:inherit">
                <div class="notif-icon" style="background:<?= $n['color'] ?>22;color:<?= $n['color'] ?>">
                    <i class="fa-solid <?= $n['icon'] ?>"></i>
                </div>
                <div class="notif-body">
                    <div class="notif-title"><?= e($n['title']) ?></div>
                    <div class="notif-content"><?= e($n['content']) ?></div>
                    <div class="notif-time">
                        <i class="fa-regular fa-clock"></i>
                        <?php
                        $diff = time() - strtotime((string)$n['time']);
                        if ($diff < 60) echo 'Vừa xong';
                        elseif ($diff < 3600) echo (int)($diff / 60) . ' phút trước';
                        elseif ($diff < 86400) echo (int)($diff / 3600) . ' giờ trước';
                        else echo dateVN($n['time']);
                        ?>
                    </div>
                </div>
            </a>
            <?php if (!$n['read']): ?>
            <form method="POST" action="<?= BASE_URL ?>thong-bao.php" style="margin:0;flex-shrink:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="mark_read">
                <input type="hidden" name="notif_key" value="<?= e((string)$n['key']) ?>">
                <button type="submit" title="Đánh dấu đã đọc"
                        style="border:1px solid #cbd5e1;background:#fff;color:#0284c7;border-radius:8px;padding:5px 9px;font-size:11.5px;font-weight:600;cursor:pointer">
                    <i class="fa-solid fa-check"></i> Đã đọc
                </button>
            </form>
            <div class="notif-dot"></div>
            <?php endif; ?>
        </div>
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
