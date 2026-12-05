<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$tab = trim($_GET['tab'] ?? 'all');

// Lấy mã giảm giá thật từ DB (chỉ hiển thị mã toàn hệ thống hoặc thuộc khách sạn công khai đang mở bán)
$vouchers = [];
try {
    $stmt = $db->prepare("
        SELECT mg.*, km.Ten_Khuyen_Mai, km.Mo_Ta, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc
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

// Lọc theo tab
$today = date('Y-m-d');
$filtered = array_filter($vouchers, function($v) use ($tab, $today) {
    $exp = $v['Ngay_Ket_Thuc'] ?? '';
    $daysLeft = $exp ? (int)((strtotime($exp) - strtotime($today)) / 86400) : 999;
    if ($tab === 'usable')  return $daysLeft > 7;
    if ($tab === 'expiring') return $daysLeft >= 0 && $daysLeft <= 7;
    if ($tab === 'expired')  return $daysLeft < 0;
    return true;
});

$pageTitle = 'Mã giảm giá – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-ticket"></i> Mã giảm giá của tôi</h1>
        <p>Sử dụng mã khi đặt phòng để tiết kiệm hơn.</p>
    </div>

    <!-- Tabs -->
    <div class="booking-tabs">
        <?php
        $tabLabels = ['all'=>'Tất cả','usable'=>'Có thể dùng','expiring'=>'Sắp hết hạn','expired'=>'Đã hết hạn'];
        foreach ($tabLabels as $k => $lbl): ?>
        <a href="?tab=<?= $k ?>" class="booking-tab <?= $tab===$k?'active':'' ?>"><?= $lbl ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (!empty($filtered)): ?>
    <div class="coupon-grid">
        <?php foreach ($filtered as $v):
            $exp = $v['Ngay_Ket_Thuc'] ?? '';
            $daysLeft = $exp ? (int)((strtotime($exp) - strtotime($today)) / 86400) : 999;
            $isExpired = $daysLeft < 0;
            $isExpiring = $daysLeft >= 0 && $daysLeft <= 7;
            $discText = in_array((string)($v['Loai_Giam'] ?? ''), ['phan_tram', 'percent'], true)
                ? '-' . (int)$v['Gia_Tri_Giam'] . '%'
                : '-' . formatPrice($v['Gia_Tri_Giam']);
        ?>
        <div class="coupon-card <?= $isExpired?'coupon-card--expired':'' ?>">
            <div class="coupon-left">
                <div class="coupon-discount"><?= $discText ?></div>
                <div class="coupon-type">Khách sạn</div>
            </div>
            <div class="coupon-right">
                <div class="coupon-header">
                    <h3><?= e($v['Ten_Khuyen_Mai']) ?></h3>
                    <?php if ($isExpiring && !$isExpired): ?>
                    <span class="coupon-badge coupon-badge--warn">Sắp hết hạn</span>
                    <?php elseif ($isExpired): ?>
                    <span class="coupon-badge coupon-badge--expired">Hết hạn</span>
                    <?php else: ?>
                    <span class="coupon-badge coupon-badge--ok">Có thể dùng</span>
                    <?php endif; ?>
                </div>
                <p class="coupon-desc"><?= e($v['Mo_Ta']) ?></p>
                <?php if (!empty($v['Gia_Tri_Don_Toi_Thieu']) && $v['Gia_Tri_Don_Toi_Thieu'] > 0): ?>
                <p class="coupon-cond">Đơn tối thiểu <?= formatPrice($v['Gia_Tri_Don_Toi_Thieu']) ?></p>
                <?php endif; ?>
                <div class="coupon-footer">
                    <div class="coupon-code-wrap">
                        <span class="coupon-code"><?= e($v['Code']) ?></span>
                        <button class="coupon-copy-btn" data-code="<?= e($v['Code']) ?>"
                                onclick="copyCode(this)" <?= $isExpired?'disabled':'' ?>>
                            <i class="fa-regular fa-copy"></i> Sao chép
                        </button>
                    </div>
                    <?php if (!$isExpired): ?>
                    <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary btn-sm">Dùng ngay</a>
                    <?php endif; ?>
                </div>
                <?php if ($exp): ?>
                <p class="coupon-exp">HSD: <?= dateVN($exp) ?><?= $isExpiring&&!$isExpired?' · Còn '.$daysLeft.' ngày':'' ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-solid fa-ticket"></i>
        <p>Không có mã giảm giá nào<?= $tab!=='all'?' trong mục này':'' ?>.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>
<script>
function copyCode(btn) {
    var code = btn.dataset.code;
    if (!code) return;
    navigator.clipboard.writeText(code).then(function() {
        var orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
        btn.style.background = '#16a34a';
        btn.style.color = '#fff';
        setTimeout(function(){ btn.innerHTML = orig; btn.style.background=''; btn.style.color=''; }, 2000);
    }).catch(function() {
        // Fallback
        var ta = document.createElement('textarea');
        ta.value = code; document.body.appendChild(ta); ta.select();
        document.execCommand('copy'); document.body.removeChild(ta);
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
        setTimeout(function(){ btn.innerHTML = '<i class="fa-regular fa-copy"></i> Sao chép'; }, 2000);
    });
}
</script>
<?php include 'includes/footer.php'; ?>
