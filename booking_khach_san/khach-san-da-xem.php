<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

$db       = (new Database())->getConnection();
$loggedIn = isLoggedIn();
$uid      = $loggedIn ? currentUserId() : 0;
$danhSach = [];
$flashMsg = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $flashErr = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng tải lại trang.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'clear_history') {
            $_SESSION['recently_viewed'] = [];
            if ($loggedIn && $uid > 0) {
                $db->prepare("DELETE FROM KHACHSAN_DA_XEM WHERE Ma_Nguoi_Dung = :uid")->execute([':uid' => $uid]);
            }
            $flashMsg = 'Đã xóa toàn bộ lịch sử khách sạn đã xem.';
        } elseif ($action === 'remove_item') {
            $removeId = (int)($_POST['hotel_id'] ?? 0);
            if ($removeId > 0) {
                $_SESSION['recently_viewed'] = array_values(array_filter(
                    (array)($_SESSION['recently_viewed'] ?? []),
                    static fn($v) => (int)$v !== $removeId
                ));
                if ($loggedIn && $uid > 0) {
                    $db->prepare("DELETE FROM KHACHSAN_DA_XEM WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid")
                       ->execute([':uid' => $uid, ':hid' => $removeId]);
                }
                $flashMsg = 'Đã xóa khách sạn khỏi lịch sử đã xem.';
            }
        }
    }
}

$sessIds = array_values(array_unique(array_filter(array_map('intval', (array)($_SESSION['recently_viewed'] ?? [])), static fn($v) => $v > 0)));

if ($loggedIn && $uid > 0) {
    // Đồng bộ các khách sạn công khai đã xem từ Session vào tài khoản (nếu có)
    if (!empty($sessIds)) {
        $phSync = implode(',', array_fill(0, count($sessIds), '?'));
        $chkPub = $db->prepare("SELECT Ma_Khach_San FROM KHACHSAN WHERE Ma_Khach_San IN ($phSync) AND Trang_Thai IN ('active', 'reference') AND COALESCE(An_Danh_Muc_Chinh, 0) = 0");
        $chkPub->execute($sessIds);
        $insStmt = $db->prepare("INSERT INTO KHACHSAN_DA_XEM (Ma_Nguoi_Dung, Ma_Khach_San, Lan_Xem_Cuoi) VALUES (:uid, :hid, NOW()) ON DUPLICATE KEY UPDATE Lan_Xem_Cuoi = NOW()");
        foreach ($chkPub->fetchAll(PDO::FETCH_COLUMN) as $pubId) {
            $insStmt->execute([':uid' => $uid, ':hid' => (int)$pubId]);
        }
    }

    $stmt = $db->prepare("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Trang_Thai,
               k.Diem_Danh_Gia, k.So_Luong_Danh_Gia,
               tt.Ten_Tinh_Thanh,
               COALESCE((SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai,gp.Gia_Moi_Dem))
                         FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=gp.Ma_Loai_Phong
                         WHERE lp.Ma_Khach_San=k.Ma_Khach_San AND gp.Trang_Thai='active' AND lp.Trang_Thai='active'),0) AS Gia_Tu,
               (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1
                ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
        FROM KHACHSAN_DA_XEM dx
        JOIN KHACHSAN k ON k.Ma_Khach_San = dx.Ma_Khach_San
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE dx.Ma_Nguoi_Dung = :uid
          AND k.Trang_Thai IN ('active', 'reference')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        ORDER BY dx.Lan_Xem_Cuoi DESC
        LIMIT 24
    ");
    $stmt->execute([':uid' => $uid]);
    $danhSach = $stmt->fetchAll();
} elseif (!empty($sessIds)) {
    $ph = implode(',', array_fill(0, count($sessIds), '?'));
    $stmt = $db->prepare("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Trang_Thai,
               k.Diem_Danh_Gia, k.So_Luong_Danh_Gia,
               tt.Ten_Tinh_Thanh,
               COALESCE((SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai,gp.Gia_Moi_Dem))
                         FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=gp.Ma_Loai_Phong
                         WHERE lp.Ma_Khach_San=k.Ma_Khach_San AND gp.Trang_Thai='active' AND lp.Trang_Thai='active'),0) AS Gia_Tu,
               (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1
                ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
        FROM KHACHSAN k
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh
        WHERE k.Ma_Khach_San IN ($ph)
          AND k.Trang_Thai IN ('active', 'reference')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
    ");
    $stmt->execute($sessIds);
    $rowsById = [];
    foreach ($stmt->fetchAll() as $r) {
        $rowsById[(int)$r['Ma_Khach_San']] = $r;
    }
    foreach ($sessIds as $sid) {
        if (isset($rowsById[$sid])) {
            $danhSach[] = $rowsById[$sid];
        }
    }
}

$pageTitle = 'Khách sạn đã xem – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout" <?= !$loggedIn ? 'style="grid-template-columns:1fr"' : '' ?>>
<?php if ($loggedIn) { include 'includes/user-sidebar.php'; } ?>
<main class="user-content">
    <div class="user-page-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <div>
            <h1><i class="fa-solid fa-clock-rotate-left"></i> Khách sạn đã xem</h1>
            <p>Các khách sạn bạn đã xem gần đây (tối đa 24 cơ sở mới nhất)</p>
        </div>
        <?php if (!empty($danhSach)): ?>
        <form method="POST" action="<?= BASE_URL ?>khach-san-da-xem.php" onsubmit="return confirm('Bạn có chắc muốn xóa toàn bộ lịch sử khách sạn đã xem?');">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="clear_history">
            <button type="submit" class="btn btn-outline btn-sm" style="border-color:#ef4444;color:#dc2626;" id="btnClearHistory">
                <i class="fa-solid fa-trash-can"></i> Xóa lịch sử đã xem
            </button>
        </form>
        <?php endif; ?>
    </div>

    <?php if ($flashMsg): ?>
    <div class="auth-alert auth-alert--success" style="margin-bottom:16px;"><i class="fa-solid fa-circle-check"></i> <?= e($flashMsg) ?></div>
    <?php endif; ?>
    <?php if ($flashErr): ?>
    <div class="auth-alert auth-alert--error" style="margin-bottom:16px;"><i class="fa-solid fa-circle-exclamation"></i> <?= e($flashErr) ?></div>
    <?php endif; ?>

    <?php if (!empty($danhSach)): ?>
    <div class="favorite-grid">
        <?php foreach ($danhSach as $ks): ?>
        <div class="favorite-card">
            <div class="fav-img-wrap">
                <img src="<?= imageUrlKhachSan($ks['Anh_KS'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh']) ?>"
                     alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
                <form method="POST" action="<?= BASE_URL ?>khach-san-da-xem.php" style="position:absolute;top:10px;right:10px;margin:0;" onsubmit="return confirm('Xóa khách sạn này khỏi lịch sử đã xem?');">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="action" value="remove_item">
                    <input type="hidden" name="hotel_id" value="<?= (int)$ks['Ma_Khach_San'] ?>">
                    <button type="submit" class="fav-heart-btn" title="Xóa khỏi lịch sử" style="background:rgba(255,255,255,0.92);color:#dc2626;">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </form>
            </div>
            <div class="fav-body">
                <h3><a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $ks['Ma_Khach_San'] ?>"><?= e($ks['Ten_Khach_San']) ?></a></h3>
                <p class="fav-addr"><i class="fa-solid fa-location-dot"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></p>
                <div class="fav-stars">
                    <?php for ($i=1;$i<=5;$i++): ?>
                    <i class="fa-solid fa-star <?= $i<=(int)$ks['So_Sao']?'star--on':'star--off' ?>"></i>
                    <?php endfor; ?>
                </div>
                <div class="fav-footer">
                    <?php if ($ks['Gia_Tu'] > 0): ?>
                    <div class="fav-price">Từ <strong><?= formatPrice($ks['Gia_Tu']) ?></strong>/đêm</div>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $ks['Ma_Khach_San'] ?>" class="btn btn-primary btn-sm">Xem phòng</a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-solid fa-clock-rotate-left"></i>
        <p>Bạn chưa xem khách sạn nào gần đây.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Khám phá khách sạn</a>
    </div>
    <?php endif; ?>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
