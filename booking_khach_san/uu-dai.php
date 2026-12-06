<?php
require_once __DIR__ . '/config/config.php';

$db = (new Database())->getConnection();

// Lấy dữ liệu thật từ DB (chỉ hiển thị mã toàn hệ thống hoặc mã thuộc khách sạn công khai đang mở bán)
$vouchers = [];
try {
    $stmt = $db->prepare("
        SELECT mg.Code, mg.Ma_Khach_San, mg.Loai_Giam, mg.Gia_Tri_Giam, mg.Gia_Tri_Don_Toi_Thieu,
               mg.So_Luong, mg.So_Lan_Da_Dung, mg.Trang_Thai,
               km.Ten_Khuyen_Mai, km.Mo_Ta, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc,
               k.Ten_Khach_San
        FROM MA_GIAM_GIA mg
        JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = mg.Ma_Khach_San
        WHERE mg.Trang_Thai = 'active'
          AND km.Trang_Thai = 'active'
          AND km.Ngay_Ket_Thuc >= CURDATE()
          AND (mg.So_Luong IS NULL OR mg.So_Lan_Da_Dung < mg.So_Luong)
          AND (mg.Ma_Khach_San IS NULL OR (k.Trang_Thai = 'active' AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0))
          AND UPPER(mg.Code) NOT LIKE 'DEMO%'
          AND COALESCE(km.Mo_Ta, '') NOT LIKE '%Demo%'
          AND COALESCE(km.Ten_Khuyen_Mai, '') NOT LIKE '%Demo%'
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
                <span class="ph-tag"><i class="fa-solid fa-tag" aria-hidden="true"></i> ƯU ĐÃI ĐANG ÁP DỤNG</span>
                <h1>Ưu đãi đặt phòng</h1>
                <p>Khám phá mã giảm giá đang mở áp dụng cho chuyến đi của bạn</p>
            </div>
        </div>
    </div>

    <!-- Danh sách voucher -->
    <div class="page-container">
        <div class="deals-section-header">
            <h2>Mã giảm giá đang có</h2>
            <p>Sử dụng mã khi đặt phòng để tiết kiệm hơn</p>
        </div>

        <?php if (!empty($vouchers)): ?>
        <div class="deal-grid">
            <?php foreach ($vouchers as $v):
                $exp = $v['Ngay_Ket_Thuc'] ?? '';
                $daysLeft = $exp ? (int)floor((strtotime($exp) - strtotime(date('Y-m-d'))) / 86400) : 999;
                $discText = in_array((string)($v['Loai_Giam'] ?? ''), ['phan_tram', 'percent'], true)
                    ? '-' . (int)$v['Gia_Tri_Giam'] . '%'
                    : '-' . number_format((float)$v['Gia_Tri_Giam'], 0, ',', '.') . '₫';
                $scopeLabel = !empty($v['Ten_Khach_San']) ? (string)$v['Ten_Khach_San'] : 'Toàn hệ thống';
                $useUrl = !empty($v['Ma_Khach_San'])
                    ? BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$v['Ma_Khach_San']
                    : BASE_URL . 'tim-kiem.php';
            ?>
            <div class="deal-card">
                <div class="deal-card-left">
                    <div class="deal-discount bo-tabular"><?= e($discText) ?></div>
                    <div class="deal-type" title="<?= e($scopeLabel) ?>"><?= e(mb_substr($scopeLabel, 0, 18, 'UTF-8')) ?></div>
                </div>
                <div class="deal-card-right">
                    <div class="deal-header">
                        <h3><?= e($v['Ten_Khuyen_Mai']) ?></h3>
                        <?php if ($daysLeft <= 7): ?>
                        <span class="bo-badge bo-badge--warning"><i class="fa-regular fa-clock" aria-hidden="true"></i> Còn <?= max(0, $daysLeft) ?> ngày</span>
                        <?php else: ?>
                        <span class="bo-badge bo-badge--success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Đang áp dụng</span>
                        <?php endif; ?>
                    </div>
                    <p class="deal-desc"><?= e($v['Mo_Ta']) ?></p>
                    <?php if (!empty($v['Gia_Tri_Don_Toi_Thieu']) && $v['Gia_Tri_Don_Toi_Thieu'] > 0): ?>
                    <p class="deal-cond bo-tabular"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Đơn tối thiểu <?= number_format((float)$v['Gia_Tri_Don_Toi_Thieu'],0,',','.') ?>₫</p>
                    <?php endif; ?>
                    <?php if ($exp): ?>
                    <p class="deal-exp"><i class="fa-regular fa-clock" aria-hidden="true"></i> HSD: <?= dateVN($exp) ?></p>
                    <?php endif; ?>
                    <div class="deal-footer">
                        <div class="deal-code-wrap">
                            <span class="deal-code bo-col-code"><?= e($v['Code']) ?></span>
                            <button type="button" class="deal-copy-btn" data-code="<?= e($v['Code']) ?>">
                                <i class="fa-regular fa-copy" aria-hidden="true"></i> Sao chép mã
                            </button>
                        </div>
                        <a href="<?= e($useUrl) ?>" class="bo-btn bo-btn--primary bo-btn--sm">
                            <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> Dùng ngay
                        </a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="bo-empty-state" style="margin:24px 0">
            <i class="fa-solid fa-ticket" aria-hidden="true"></i>
            <h3>Hiện chưa có chương trình mã giảm giá công khai</h3>
            <p>Bạn vẫn có thể tìm kiếm chỗ nghỉ với mức giá tốt nhất trên BookingOne.</p>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="bo-btn bo-btn--primary">Tìm chỗ nghỉ ngay</a>
        </div>
        <?php endif; ?>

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
