<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rating-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// [BC173 WR-SRCH-015] Ẩn khách sạn Demo (An_Danh_Muc_Chinh = 0), lọc Gia_Tu xác minh >= CURDATE() loại legacy_seed & chỉ tính cho Trang_Thai='active'
$stmt = $db->prepare("
    SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Trang_Thai, k.Loai_Hinh,
           k.Diem_Danh_Gia, k.So_Luong_Danh_Gia,
           COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
           tt.Ten_Tinh_Thanh, yt.Ngay_Tao AS Ngay_Yeu_Thich,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS,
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
           ), 0) ELSE 0 END AS Gia_Tu
    FROM YEUTHICH_KHACHSAN yt
    JOIN KHACHSAN k ON k.Ma_Khach_San = yt.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE yt.Ma_Nguoi_Dung = :uid
      AND k.Trang_Thai IN ('active', 'reference')
      AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
    ORDER BY yt.Ngay_Tao DESC
");
$stmt->execute([':uid' => $uid]);
$danhSach = $stmt->fetchAll();

// Đồng bộ điểm đánh giá xác thực sau lưu trú (DANHGIA) cho mọi khách sạn trong danh sách
$ratingSummaries = [];
if (!empty($danhSach)) {
    $ratingSummaries = boFetchHotelRatingSummaries($db, array_column($danhSach, 'Ma_Khach_San'));
}

$pageTitle = 'Khách sạn yêu thích – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-heart"></i> Khách sạn yêu thích</h1>
        <p id="favHotelCount"><?= count($danhSach) ?> khách sạn</p>
    </div>

    <?php if (!empty($danhSach)): ?>
    <div class="favorite-grid" id="favHotelGrid">
        <?php foreach ($danhSach as $ks):
            $hid = (int)$ks['Ma_Khach_San'];
            $ks['_rating_summary'] = $ratingSummaries[$hid] ?? null;
            $rating = boResolveHotelCardRating($ks, $db);
            $isRef  = (($ks['Trang_Thai'] ?? 'active') === 'reference');
            $isEstCoord = ((int)($ks['Toa_Do_Uoc_Luong'] ?? 0) === 1);
        ?>
        <div class="favorite-card" data-hotel-id="<?= $hid ?>">
            <div class="fav-img-wrap">
                <img src="<?= imageUrlKhachSan($ks['Anh_KS'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '') ?>"
                     alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
                <button type="button" class="fav-heart-btn active" data-id="<?= $hid ?>"
                        aria-label="Bỏ khỏi yêu thích" title="Bỏ yêu thích">
                    <i class="fa-solid fa-heart"></i>
                </button>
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
                    <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>"
                       class="btn btn-primary btn-sm"><?= $isRef ? 'Xem chi tiết' : 'Chọn phòng' ?></a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="user-empty" id="favEmptyState" style="<?= empty($danhSach) ? '' : 'display:none;' ?>">
        <i class="fa-regular fa-heart"></i>
        <p>Bạn chưa có khách sạn yêu thích nào.</p>
        <p style="font-size:13px;color:#94a3b8">Nhấn biểu tượng ❤ ở khách sạn để lưu lại.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Khám phá khách sạn</a>
    </div>

</main>
</div>
</div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    var countEl = document.getElementById('favHotelCount');
    var gridEl  = document.getElementById('favHotelGrid');
    var emptyEl = document.getElementById('favEmptyState');
    var csrfTok = <?= json_encode(generateCsrfToken()) ?>;

    document.querySelectorAll('.fav-heart-btn').forEach(function(btn){
        btn.addEventListener('click', function(){
            var id = btn.dataset.id;
            if (!id || btn.disabled) return;
            btn.disabled = true;
            fetch('<?= BASE_URL ?>toggle-yeu-thich.php', {
                method:'POST',
                headers:{
                    'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-CSRF-Token': csrfTok
                },
                body:'hotel_id='+encodeURIComponent(id)+'&csrf_token='+encodeURIComponent(csrfTok)
            }).then(function(r){ return r.json(); }).then(function(data){
                if(data && data.success && !data.liked){
                    var card = btn.closest('.favorite-card');
                    if (card) {
                        card.style.opacity='0.4';
                        setTimeout(function(){
                            card.remove();
                            var remaining = document.querySelectorAll('#favHotelGrid .favorite-card').length;
                            if (countEl) countEl.textContent = remaining + ' khách sạn';
                            if (remaining === 0) {
                                if (gridEl) gridEl.style.display = 'none';
                                if (emptyEl) emptyEl.style.display = '';
                            }
                        }, 300);
                    }
                } else {
                    btn.disabled = false;
                }
            }).catch(function(){ btn.disabled = false; });
        });
    });
})();
</script>
<?php include 'includes/footer.php'; ?>
