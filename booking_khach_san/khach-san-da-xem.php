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
        $flashErr = 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'clear_history') {
            $_SESSION['recently_viewed'] = [];
            if ($loggedIn && $uid > 0) {
                $db->prepare("DELETE FROM KHACHSAN_DA_XEM WHERE Ma_Nguoi_Dung = :uid")->execute([':uid' => $uid]);
            }
            $flashMsg = 'Đã xóa toàn bộ lịch sử chỗ nghỉ đã xem.';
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
                $flashMsg = 'Đã xóa chỗ nghỉ khỏi lịch sử đã xem.';
            }
        }
    }
}

$sessIds = array_values(array_unique(array_filter(array_map('intval', (array)($_SESSION['recently_viewed'] ?? [])), static fn($v) => $v > 0)));

if ($loggedIn && $uid > 0) {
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
$recentTypes = [];
if (!empty($danhSach)) {
    $ratingSummaries = boFetchHotelRatingSummaries($db, array_column($danhSach, 'Ma_Khach_San'));
    foreach ($danhSach as $r) {
        $lh = trim((string)($r['Loai_Hinh'] ?? ''));
        if ($lh !== '') $recentTypes[$lh] = ($recentTypes[$lh] ?? 0) + 1;
    }
}

$pageTitle = 'Chỗ nghỉ đã xem – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<style>
.bo-saved-img-wrap {
    position: relative;
    width: 100%;
    aspect-ratio: 4 / 3;
    overflow: hidden;
    background: var(--bo-surface-subtle, #F1F5F9);
}
.bo-saved-img-wrap img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    display: block;
}
.bo-saved-type-pill {
    position: absolute;
    top: 10px;
    left: 10px;
    z-index: 2;
    background: rgba(15, 23, 42, 0.84);
    color: #FFFFFF;
    font-size: 11px;
    font-weight: 700;
    padding: 3px 9px;
    border-radius: 6px;
}
.bo-saved-cat-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 16px;
}
.bo-saved-cat-tab {
    padding: 6px 13px;
    border-radius: 999px;
    border: 1px solid var(--bo-border-strong, #CBD5E1);
    background: var(--bo-surface, #FFFFFF);
    color: var(--bo-text-secondary, #475569);
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}
.bo-saved-cat-tab.is-active {
    background: var(--bo-primary, #0064D2);
    border-color: var(--bo-primary, #0064D2);
    color: #FFFFFF;
}
.bo-saved-empty-card {
    background: var(--bo-surface, #FFFFFF);
    border: 1px solid var(--bo-border, #E2E8F0);
    border-radius: var(--bo-radius-lg, 12px);
    padding: 44px 24px;
    text-align: center;
    box-shadow: var(--bo-shadow-1);
}
</style>
<div class="user-page">
<div class="container">
<div class="user-layout" <?= !$loggedIn ? 'style="grid-template-columns:1fr"' : '' ?>>
<?php if ($loggedIn) { include 'includes/user-sidebar.php'; } ?>
<main class="user-content" id="mainContent">
    <div class="user-page-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <div>
            <h1><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Chỗ nghỉ đã xem</h1>
            <p style="color:var(--bo-text-secondary,#475569)">Các nơi lưu trú bạn đã xem gần đây (tối đa 24 cơ sở mới nhất)</p>
        </div>
        <?php if (!empty($danhSach)): ?>
        <form method="POST" action="<?= BASE_URL ?>khach-san-da-xem.php" data-confirm-submit="Bạn có chắc muốn xóa toàn bộ lịch sử chỗ nghỉ đã xem?">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="clear_history">
            <button type="submit" class="bo-btn bo-btn--danger bo-btn--sm" id="btnClearHistory">
                <i class="fa-solid fa-trash-can" aria-hidden="true"></i> Xóa lịch sử đã xem
            </button>
        </form>
        <?php endif; ?>
    </div>

    <?php if ($flashMsg): ?>
    <div class="auth-alert auth-alert--success" style="margin-bottom:16px;"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= e($flashMsg) ?></div>
    <?php endif; ?>
    <?php if ($flashErr): ?>
    <div class="auth-alert auth-alert--error" style="margin-bottom:16px;"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> <?= e($flashErr) ?></div>
    <?php endif; ?>

    <?php if (count($recentTypes) > 1): ?>
    <div class="bo-saved-cat-tabs" role="tablist" aria-label="Lọc lịch sử đã xem theo loại hình">
        <button type="button" class="bo-saved-cat-tab is-active" data-recent-type="all" role="tab" aria-selected="true">Tất cả (<?= count($danhSach) ?>)</button>
        <?php foreach ($recentTypes as $tName => $tCnt): ?>
        <button type="button" class="bo-saved-cat-tab" data-recent-type="<?= e($tName) ?>" role="tab" aria-selected="false"><?= e($tName) ?> (<?= $tCnt ?>)</button>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($danhSach)): ?>
    <div class="favorite-grid" id="recentHotelGrid">
        <?php foreach ($danhSach as $ks):
            $hid = (int)$ks['Ma_Khach_San'];
            $ks['_rating_summary'] = $ratingSummaries[$hid] ?? null;
            $rating = boResolveHotelCardRating($ks, $db);
            $isRef  = (($ks['Trang_Thai'] ?? 'active') === 'reference');
            $isEstCoord = ((int)($ks['Toa_Do_Uoc_Luong'] ?? 0) === 1);
            $soSao  = max(0, min(5, (int)($ks['So_Sao'] ?? 0)));
            $loai   = trim((string)($ks['Loai_Hinh'] ?? 'Khách sạn'));
        ?>
        <article class="favorite-card" data-property-type="<?= e($loai) ?>">
            <div class="bo-saved-img-wrap">
                <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>&amp;loai_hinh=<?= urlencode($loai) ?>" aria-label="Xem <?= e($ks['Ten_Khach_San']) ?>">
                    <img src="<?= imageUrlKhachSan($ks['Anh_KS'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $loai) ?>"
                         alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
                </a>
                <?php if ($loai !== ''): ?>
                <span class="bo-saved-type-pill"><?= e($loai) ?></span>
                <?php endif; ?>
                <form method="POST" action="<?= BASE_URL ?>khach-san-da-xem.php" style="position:absolute;top:10px;right:10px;margin:0;z-index:2;" data-confirm-submit="Xóa chỗ nghỉ này khỏi lịch sử đã xem?">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="action" value="remove_item">
                    <input type="hidden" name="hotel_id" value="<?= $hid ?>">
                    <button type="submit" class="fav-heart-btn" title="Xóa khỏi lịch sử" aria-label="Xóa <?= e($ks['Ten_Khach_San']) ?> khỏi lịch sử" style="background:rgba(255,255,255,0.94);color:var(--bo-danger,#B91C1C);">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </form>
            </div>
            <div class="fav-body">
                <h3><a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>&amp;loai_hinh=<?= urlencode($loai) ?>"><?= e($ks['Ten_Khach_San']) ?></a></h3>
                <p class="fav-addr"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></p>
                <?php if ($isEstCoord): ?>
                <div style="margin:2px 0 6px">
                    <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:6px;background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);color:var(--bo-warning,#B45309);font-size:11px;font-weight:600">
                        <i class="fa-solid fa-map-pin" aria-hidden="true"></i> Vị trí ước lượng theo khu vực
                    </span>
                </div>
                <?php endif; ?>
                <?php if ($soSao > 0): ?>
                <div class="fav-stars" aria-label="Tiêu chuẩn <?= $soSao ?> sao">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                    <i class="fa-solid fa-star <?= $i <= $soSao ? 'star--on' : 'star--off' ?>" aria-hidden="true"></i>
                    <?php endfor; ?>
                    <span style="margin-left:4px;font-size:11.5px;color:var(--bo-text-muted,#64748B);font-weight:600"><?= $soSao ?> sao</span>
                </div>
                <?php endif; ?>
                <?php if (!empty($rating['has_reviews'])): ?>
                <span class="fav-rating" <?= !empty($rating['scale_note']) ? 'title="' . e($rating['scale_note']) . '"' : '' ?>>
                    <?= e($rating['formatted_score']) ?> · <?= e($rating['primary_label']) ?> (<?= number_format((int)$rating['total_count']) ?>)
                </span>
                <?php else: ?>
                <span style="display:inline-block;font-size:12px;color:var(--bo-text-muted,#64748B);margin-top:4px">
                    <i class="fa-regular fa-comment-dots" aria-hidden="true"></i> Chưa có đánh giá
                </span>
                <?php endif; ?>
                <div class="fav-footer">
                    <?php if (!$isRef && (float)$ks['Gia_Tu'] > 0): ?>
                    <div class="fav-price" style="font-variant-numeric:tabular-nums">Giá từ <strong style="color:var(--bo-cta-text,#C2410C)"><?= formatPrice($ks['Gia_Tu']) ?></strong>/đêm</div>
                    <?php else: ?>
                    <div class="fav-price" style="color:var(--bo-text-muted,#64748B);font-size:12.5px">Liên hệ để biết giá</div>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>&amp;loai_hinh=<?= urlencode($loai) ?>#rooms" class="bo-btn bo-btn--cta bo-btn--sm"><?= $isRef ? 'Xem chi tiết' : 'Xem phòng' ?></a>
                </div>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="bo-empty-state bo-saved-empty-card">
        <div style="font-size:34px;color:var(--bo-text-muted,#94A3B8);margin-bottom:10px">
            <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>
        </div>
        <h2 style="margin:0 0 6px;font-size:18px;font-weight:800;color:var(--bo-text,#0F172A)">Bạn chưa xem chỗ nghỉ nào gần đây</h2>
        <p style="margin:0 auto 18px;max-width:440px;font-size:14px;color:var(--bo-text-secondary,#475569)">
            Lịch sử các khách sạn, resort và biệt thự bạn ghé xem sẽ được lưu lại tại đây để tiện quay lại so sánh.
        </p>
        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>khach-san.php?loai_hinh=<?= urlencode('Khách sạn') ?>" class="bo-btn bo-btn--primary">Khám phá khách sạn</a>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="bo-btn bo-btn--secondary">Xem tất cả chỗ nghỉ</a>
        </div>
    </div>
    <?php endif; ?>
</main>
</div>
</div>
</div>
<?php if (count($recentTypes) > 1): ?>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    document.querySelectorAll('.bo-saved-cat-tab').forEach(function(tab){
        tab.addEventListener('click', function(){
            var target = tab.getAttribute('data-recent-type');
            document.querySelectorAll('.bo-saved-cat-tab').forEach(function(t){
                var act = (t === tab);
                t.classList.toggle('is-active', act);
                t.setAttribute('aria-selected', act ? 'true' : 'false');
            });
            document.querySelectorAll('#recentHotelGrid .favorite-card').forEach(function(card){
                var pType = card.getAttribute('data-property-type') || '';
                card.style.display = (target === 'all' || pType === target) ? '' : 'none';
            });
        });
    });
})();
</script>
<?php endif; ?>
<?php include 'includes/footer.php'; ?>
