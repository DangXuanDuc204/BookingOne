<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

$stmt = $db->prepare("
    SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Diem_Danh_Gia, k.So_Luong_Danh_Gia,
           tt.Ten_Tinh_Thanh, yt.Ngay_Tao AS Ngay_Yeu_Thich,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS,
           COALESCE((SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai,gp.Gia_Moi_Dem))
                     FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong=gp.Ma_Loai_Phong
                     WHERE lp.Ma_Khach_San=k.Ma_Khach_San AND gp.Trang_Thai='active' AND lp.Trang_Thai='active'),0) AS Gia_Tu
    FROM YEUTHICH_KHACHSAN yt
    JOIN KHACHSAN k ON k.Ma_Khach_San=yt.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh
    WHERE yt.Ma_Nguoi_Dung=:uid AND k.Trang_Thai IN ('active', 'reference')
    ORDER BY yt.Ngay_Tao DESC
");
$stmt->execute([':uid'=>$uid]);
$danhSach = $stmt->fetchAll();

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
        <p><?= count($danhSach) ?> khách sạn</p>
    </div>

    <?php if (!empty($danhSach)): ?>
    <div class="favorite-grid">
        <?php foreach ($danhSach as $ks): ?>
        <div class="favorite-card">
            <div class="fav-img-wrap">
                <img src="<?= imageUrlKhachSan($ks['Anh_KS'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh']) ?>"
                     alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
                <button class="fav-heart-btn active" data-id="<?= $ks['Ma_Khach_San'] ?>"
                        title="Bỏ yêu thích">
                    <i class="fa-solid fa-heart"></i>
                </button>
            </div>
            <div class="fav-body">
                <h3><a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $ks['Ma_Khach_San'] ?>"><?= e($ks['Ten_Khach_San']) ?></a></h3>
                <p class="fav-addr"><i class="fa-solid fa-location-dot"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></p>
                <div class="fav-stars">
                    <?php for ($i=1;$i<=5;$i++): ?>
                    <i class="fa-solid fa-star <?= $i<=(int)$ks['So_Sao']?'star--on':'star--off' ?>"></i>
                    <?php endfor; ?>
                </div>
                <?php if ($ks['Diem_Danh_Gia'] > 0): ?>
                <span class="fav-rating"><?= number_format((float)$ks['Diem_Danh_Gia'],1) ?></span>
                <?php endif; ?>
                <div class="fav-footer">
                    <?php if ($ks['Gia_Tu'] > 0): ?>
                    <div class="fav-price">Từ <strong><?= formatPrice($ks['Gia_Tu']) ?></strong>/đêm</div>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $ks['Ma_Khach_San'] ?>"
                       class="btn btn-primary btn-sm">Chọn phòng</a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-regular fa-heart"></i>
        <p>Bạn chưa có khách sạn yêu thích nào.</p>
        <p style="font-size:13px;color:#94a3b8">Nhấn biểu tượng ❤ ở khách sạn để lưu lại.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Khám phá khách sạn</a>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>
<script>
document.querySelectorAll('.fav-heart-btn').forEach(function(btn){
    btn.addEventListener('click', function(){
        var id = btn.dataset.id;
        fetch('<?= BASE_URL ?>toggle-yeu-thich.php', {
            method:'POST',
            headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:'hotel_id='+encodeURIComponent(id)+'&csrf_token='+encodeURIComponent('<?= e(generateCsrfToken()) ?>')
        }).then(r=>r.json()).then(function(data){
            if(data && data.success && !data.liked){
                btn.closest('.favorite-card').style.opacity='0.4';
                setTimeout(function(){ btn.closest('.favorite-card').remove(); },400);
            }
        }).catch(function(){});
    });
});
</script>
<?php include 'includes/footer.php'; ?>
