<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rating-functions.php';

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
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Trang_Thai, k.Loai_Hinh,
               k.Diem_Danh_Gia, k.So_Luong_Danh_Gia,
               COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
               tt.Ten_Tinh_Thanh,
               CASE WHEN k.Trang_Thai = 'active' THEN COALESCE((
                   SELECT MIN(
                       CASE
                           WHEN gp.Gia_Khuyen_Mai IS NOT NULL AND gp.Gia_Khuyen_Mai > 0 AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
                           THEN gp.Gia_Khuyen_Mai
                           ELSE gp.Gia_Moi_Dem
                       END
                   )
                   FROM GIA_PHONG gp
                   JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
                   WHERE lp.Ma_Khach_San = k.Ma_Khach_San
                     AND gp.Trang_Thai = 'active'
                     AND lp.Trang_Thai = 'active'
                     AND gp.Gia_Moi_Dem > 0
                     AND gp.Ngay_Ap_Dung >= CURDATE()
                     AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
               ), 0) ELSE 0 END AS Gia_Tu,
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
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Trang_Thai, k.Loai_Hinh,
               k.Diem_Danh_Gia, k.So_Luong_Danh_Gia,
               COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
               tt.Ten_Tinh_Thanh,
               CASE WHEN k.Trang_Thai = 'active' THEN COALESCE((
                   SELECT MIN(
                       CASE
                           WHEN gp.Gia_Khuyen_Mai IS NOT NULL AND gp.Gia_Khuyen_Mai > 0 AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
                           THEN gp.Gia_Khuyen_Mai
                           ELSE gp.Gia_Moi_Dem
                       END
                   )
                   FROM GIA_PHONG gp
                   JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
                   WHERE lp.Ma_Khach_San = k.Ma_Khach_San
                     AND gp.Trang_Thai = 'active'
                     AND lp.Trang_Thai = 'active'
                     AND gp.Gia_Moi_Dem > 0
                     AND gp.Ngay_Ap_Dung >= CURDATE()
                     AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
               ), 0) ELSE 0 END AS Gia_Tu,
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

$ratingSummaries = [];
if (!empty($danhSach)) {
    $ratingSummaries = boFetchHotelRatingSummaries($db, array_column($danhSach, 'Ma_Khach_San'));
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
        <?php foreach ($danhSach as $ks):
            $hid = (int)$ks['Ma_Khach_San'];
            $ks['_rating_summary'] = $ratingSummaries[$hid] ?? null;
            $rating = boResolveHotelCardRating($ks, $db);
            $isRef  = (($ks['Trang_Thai'] ?? 'active') === 'reference');
            $isEstCoord = ((int)($ks['Toa_Do_Uoc_Luong'] ?? 0) === 1);
        ?>
        <div class="favorite-card">
            <div class="fav-img-wrap">
                <img src="<?= imageUrlKhachSan($ks['Anh_KS'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '') ?>"
                     alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
                <form method="POST" action="<?= BASE_URL ?>khach-san-da-xem.php" style="position:absolute;top:10px;right:10px;margin:0;" onsubmit="return confirm('Xóa khách sạn này khỏi lịch sử đã xem?');">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="action" value="remove_item">
                    <input type="hidden" name="hotel_id" value="<?= $hid ?>">
                    <button type="submit" class="fav-heart-btn" title="Xóa khỏi lịch sử" style="background:rgba(255,255,255,0.92);color:#dc2626;">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </form>
            </div>
            <div class="fav-body">
                <h3><a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>"><?= e($ks['Ten_Khach_San']) ?></a></h3>
                <p class="fav-addr"><i class="fa-solid fa-location-dot"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></p>
                <?php if ($isEstCoord): ?>
                <div style="margin:2px 0 6px">
                    <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:11px;font-weight:600">
                        <i class="fa-solid fa-map-pin"></i> Vị trí ước lượng theo khu vực
                    </span>
                </div>
                <?php endif; ?>
                <div class="fav-stars">
                    <?php for ($i=1;$i<=5;$i++): ?>
                    <i class="fa-solid fa-star <?= $i<=(int)$ks['So_Sao']?'star--on':'star--off' ?>"></i>
                    <?php endfor; ?>
                </div>
                <?php if (!$isRef && !empty($rating['has_reviews'])): ?>
                <span class="fav-rating" <?= !empty($rating['scale_note']) ? 'title="' . e($rating['scale_note']) . '"' : '' ?>>
                    <?= e($rating['formatted_score']) ?> · <?= e($rating['primary_label']) ?> (<?= number_format((int)$rating['total_count']) ?>)
                </span>
                <?php elseif (!$isRef): ?>
                <span style="display:inline-block;font-size:11.5px;color:#64748b;margin-top:4px">
                    <i class="fa-regular fa-star"></i> Chưa có đánh giá sau lưu trú
                </span>
                <?php endif; ?>
                <div class="fav-footer">
                    <?php if (!$isRef && (float)$ks['Gia_Tu'] > 0): ?>
                    <div class="fav-price">Từ <strong><?= formatPrice($ks['Gia_Tu']) ?></strong>/đêm</div>
                    <?php else: ?>
                    <div class="fav-price" style="color:#64748b;font-size:12.5px">Giá cần xác nhận</div>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>" class="btn btn-primary btn-sm"><?= $isRef ? 'Xem chi tiết' : 'Xem phòng' ?></a>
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
