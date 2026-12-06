<?php
require_once __DIR__ . '/config/config.php';

$db = (new Database())->getConnection();

// Lấy dữ liệu thật từ DB (chỉ hiển thị mã toàn hệ thống hoặc mã thuộc khách sạn công khai đang mở bán)
$vouchers = [];
try {
    $stmt = $db->prepare("
        SELECT mg.Code, mg.Loai_Giam, mg.Gia_Tri_Giam, mg.Gia_Tri_Don_Toi_Thieu,
               mg.So_Luong, mg.So_Lan_Da_Dung, mg.Trang_Thai,
               km.Ten_Khuyen_Mai, km.Mo_Ta, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc
        FROM MA_GIAM_GIA mg
        JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = mg.Ma_Khach_San
        WHERE mg.Trang_Thai = 'active'
          AND km.Trang_Thai = 'active'
          AND km.Ngay_Ket_Thuc >= CURDATE()
          AND (mg.So_Luong IS NULL OR mg.So_Lan_Da_Dung < mg.So_Luong)
          AND (mg.Ma_Khach_San IS NULL OR (k.Trang_Thai = 'active' AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0))
        ORDER BY km.Ngay_Ket_Thuc ASC, mg.Ma_Giam_Gia ASC
    ");
    $stmt->execute();
    $vouchers = $stmt->fetchAll();
} catch (Exception $e) {
    $vouchers = [];
}

$pageTitle = 'Ưu đãi khách sạn – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>

<div class="simple-page">

    <!-- Hero -->
    <div class="page-hero page-hero--deals">
        <div class="container">
            <div class="ph-content">
                <span class="ph-tag"><i class="fa-solid fa-tag"></i> HOT DEALS</span>
                <h1>Ưu đãi khách sạn</h1>
                <p>Săn deal đặt phòng giá tốt cho chuyến đi của bạn</p>
            </div>
        </div>
    </div>

    <!-- Danh sách voucher -->
    <div class="page-container">
        <div class="deals-section-header">
            <h2>Mã giảm giá đang có</h2>
            <p>Sử dụng mã khi đặt phòng để tiết kiệm hơn</p>
        </div>

        <div class="deal-grid">
            <?php foreach ($vouchers as $v):
                $exp = $v['Ngay_Ket_Thuc'] ?? '';
                $daysLeft = $exp ? (int)((strtotime($exp) - time()) / 86400) : 999;
                $discText = $v['Loai_Giam'] === 'phan_tram'
                    ? '-' . (int)$v['Gia_Tri_Giam'] . '%'
                    : '-' . number_format((float)$v['Gia_Tri_Giam'], 0, ',', '.') . '₫';
            ?>
            <div class="deal-card">
                <div class="deal-card-left">
                    <div class="deal-discount"><?= $discText ?></div>
                    <div class="deal-type">Khách sạn</div>
                </div>
                <div class="deal-card-right">
                    <div class="deal-header">
                        <h3><?= e($v['Ten_Khuyen_Mai']) ?></h3>
                        <?php if ($daysLeft <= 7): ?>
                        <span class="deal-badge deal-badge--warn">Còn <?= $daysLeft ?> ngày</span>
                        <?php else: ?>
                        <span class="deal-badge deal-badge--ok">Đang áp dụng</span>
                        <?php endif; ?>
                    </div>
                    <p class="deal-desc"><?= e($v['Mo_Ta']) ?></p>
                    <?php if (!empty($v['Gia_Tri_Don_Toi_Thieu']) && $v['Gia_Tri_Don_Toi_Thieu'] > 0): ?>
                    <p class="deal-cond"><i class="fa-solid fa-circle-info"></i> Đơn tối thiểu <?= number_format((float)$v['Gia_Tri_Don_Toi_Thieu'],0,',','.') ?>₫</p>
                    <?php endif; ?>
                    <?php if ($exp): ?>
                    <p class="deal-exp"><i class="fa-regular fa-clock"></i> HSD: <?= dateVN($exp) ?></p>
                    <?php endif; ?>
                    <div class="deal-footer">
                        <div class="deal-code-wrap">
                            <span class="deal-code"><?= e($v['Code']) ?></span>
                            <button type="button" class="deal-copy-btn" data-code="<?= e($v['Code']) ?>">
                                <i class="fa-regular fa-copy"></i> Sao chép mã
                            </button>
                        </div>
                        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary btn-sm">
                            <i class="fa-solid fa-arrow-right"></i> Dùng ngay
                        </a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Hướng dẫn dùng mã -->
        <div class="deal-howto">
            <h3><i class="fa-solid fa-circle-question"></i> Cách sử dụng mã giảm giá</h3>
            <div class="deal-steps">
                <div class="deal-step"><div class="ds-num">1</div><p>Chọn khách sạn và phòng phù hợp</p></div>
                <div class="deal-step"><div class="ds-num">2</div><p>Nhập mã giảm giá khi đặt phòng</p></div>
                <div class="deal-step"><div class="ds-num">3</div><p>Xác nhận và hoàn tất đặt phòng</p></div>
                <div class="deal-step"><div class="ds-num">4</div><p>Tận hưởng ưu đãi!</p></div>
            </div>
        </div>
    </div>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function copyDealCode(btn) {
    var code = btn.dataset.code;
    navigator.clipboard.writeText(code).then(function() {
        var orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
        btn.style.background = '#16a34a'; btn.style.color = '#fff';
        setTimeout(function(){ btn.innerHTML = orig; btn.style.background=''; btn.style.color=''; }, 2000);
    }).catch(function() {
        var ta = document.createElement('textarea');
        ta.value = code; document.body.appendChild(ta); ta.select();
        document.execCommand('copy'); document.body.removeChild(ta);
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
        setTimeout(function(){ btn.innerHTML = '<i class="fa-regular fa-copy"></i> Sao chép mã'; }, 2000);
    });
}
document.querySelectorAll('.deal-copy-btn[data-code]').forEach(function(btn) {
    btn.addEventListener('click', function() { copyDealCode(btn); });
});
</script>

<?php include 'includes/footer.php'; ?>
