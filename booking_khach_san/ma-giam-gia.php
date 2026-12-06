<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/datetime-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$tab = trim((string)($_GET['tab'] ?? 'all'));
if (!in_array($tab, ['all', 'usable', 'expiring', 'expired'], true)) {
    $tab = 'all';
}

$today = function_exists('boToday') ? boToday() : date('Y-m-d');

// Truy vấn toàn bộ mã giảm giá công khai (bao gồm cả mã đang hoạt động lẫn mã đã hết hạn / ngưng áp dụng / hết lượt)
$vouchers = [];
try {
    $stmt = $db->prepare("
        SELECT mg.Ma_Giam_Gia, mg.Ma_Khuyen_Mai, mg.Ma_Khach_San, mg.Code,
               mg.Loai_Giam, mg.Gia_Tri_Giam, mg.Gia_Tri_Don_Toi_Thieu,
               mg.So_Luong, mg.So_Lan_Da_Dung, mg.Trang_Thai AS Ma_Trang_Thai,
               km.Ten_Khuyen_Mai, km.Mo_Ta, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc,
               km.Trang_Thai AS KM_Trang_Thai,
               k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS KS_An_Danh_Muc
        FROM MA_GIAM_GIA mg
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        LEFT JOIN KHACHSAN k   ON k.Ma_Khach_San   = mg.Ma_Khach_San
        WHERE (
            mg.Ma_Khach_San IS NULL
            OR (COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active')
        )
          AND UPPER(mg.Code) NOT LIKE 'DEMO%'
          AND COALESCE(km.Mo_Ta, '') NOT LIKE '%Demo%'
          AND COALESCE(km.Ten_Khuyen_Mai, '') NOT LIKE '%Demo%'
        ORDER BY
            CASE
                WHEN mg.Trang_Thai = 'active'
                 AND (km.Ma_Khuyen_Mai IS NULL OR (km.Trang_Thai = 'active' AND km.Ngay_Ket_Thuc >= :today1))
                 AND (mg.So_Luong IS NULL OR mg.So_Lan_Da_Dung < mg.So_Luong)
                THEN 0 ELSE 1
            END ASC,
            COALESCE(km.Ngay_Ket_Thuc, '2099-12-31') ASC,
            mg.Ma_Giam_Gia ASC
    ");
    $stmt->execute([':today1' => $today]);
    $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rawRows as $r) {
        $exp      = (string)($r['Ngay_Ket_Thuc'] ?? '');
        $daysLeft = ($exp !== '') ? (int)floor((strtotime($exp) - strtotime($today)) / 86400) : 999;

        $isDateExpired = ($exp !== '' && $daysLeft < 0);
        $isCodeInactive = ((string)($r['Ma_Trang_Thai'] ?? '') !== 'active');
        $isPromoInactive = (!empty($r['Ma_Khuyen_Mai']) && (string)($r['KM_Trang_Thai'] ?? '') !== 'active');
        $isExhausted = ($r['So_Luong'] !== null && (int)$r['So_Lan_Da_Dung'] >= (int)$r['So_Luong']);
        $isUnavailable = ($isDateExpired || $isCodeInactive || $isPromoInactive || $isExhausted);
        $isExpiring = (!$isUnavailable && $exp !== '' && $daysLeft >= 0 && $daysLeft <= 7);

        if ($isDateExpired) {
            $unavailReason = 'Đã hết hạn';
        } elseif ($isExhausted) {
            $unavailReason = 'Đã hết lượt';
        } else {
            $unavailReason = 'Ngưng áp dụng';
        }

        $r['_days_left']      = $daysLeft;
        $r['_is_unavailable'] = $isUnavailable;
        $r['_is_expiring']    = $isExpiring;
        $r['_unavail_reason'] = $unavailReason;
        $vouchers[]           = $r;
    }
} catch (Throwable $e) {
    error_log('[BookingOne][ma-giam-gia] Query failed: ' . $e->getMessage());
    $vouchers = [];
}

$tabCounts = [
    'all'      => count($vouchers),
    'usable'   => 0,
    'expiring' => 0,
    'expired'  => 0,
];
foreach ($vouchers as $v) {
    if (!empty($v['_is_unavailable'])) {
        $tabCounts['expired']++;
    } else {
        $tabCounts['usable']++;
        if (!empty($v['_is_expiring'])) {
            $tabCounts['expiring']++;
        }
    }
}

$filtered = array_values(array_filter($vouchers, static function (array $v) use ($tab): bool {
    if ($tab === 'usable')   return empty($v['_is_unavailable']);
    if ($tab === 'expiring') return !empty($v['_is_expiring']);
    if ($tab === 'expired')  return !empty($v['_is_unavailable']);
    return true;
}));

$pageTitle = 'Mã giảm giá – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main id="mainContent" class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-ticket"></i> Mã giảm giá của tôi</h1>
        <p>Sử dụng mã khi đặt phòng để tiết kiệm hơn.</p>
    </div>

    <!-- Tabs -->
    <div class="booking-tabs">
        <?php
        $tabLabels = [
            'all'      => 'Tất cả',
            'usable'   => 'Có thể dùng',
            'expiring' => 'Sắp hết hạn',
            'expired'  => 'Đã hết hạn / Ngưng áp dụng',
        ];
        foreach ($tabLabels as $k => $lbl): ?>
        <a href="?tab=<?= e($k) ?>" class="booking-tab <?= $tab === $k ? 'active' : '' ?>">
            <?= e($lbl) ?> <span style="opacity:.75;font-size:12px">(<?= (int)$tabCounts[$k] ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if (!empty($filtered)): ?>
    <div class="coupon-grid">
        <?php foreach ($filtered as $v):
            $exp           = (string)($v['Ngay_Ket_Thuc'] ?? '');
            $daysLeft      = (int)$v['_days_left'];
            $isUnavailable = !empty($v['_is_unavailable']);
            $isExpiring    = !empty($v['_is_expiring']);
            $unavailReason = (string)$v['_unavail_reason'];
            $discText = in_array((string)($v['Loai_Giam'] ?? ''), ['phan_tram', 'percent'], true)
                ? '-' . (int)$v['Gia_Tri_Giam'] . '%'
                : '-' . formatPrice((float)$v['Gia_Tri_Giam']);
            $scopeLabel = !empty($v['Ten_Khach_San']) ? (string)$v['Ten_Khach_San'] : 'Toàn hệ thống';
            $titleText  = !empty($v['Ten_Khuyen_Mai']) ? (string)$v['Ten_Khuyen_Mai'] : ('Mã ưu đãi ' . (string)$v['Code']);
            $remainingQuota = ($v['So_Luong'] !== null) ? max(0, (int)$v['So_Luong'] - (int)$v['So_Lan_Da_Dung']) : null;
        ?>
        <div class="coupon-card <?= $isUnavailable ? 'coupon-card--expired' : '' ?>">
            <div class="coupon-left">
                <div class="coupon-discount bo-tabular"><?= e($discText) ?></div>
                <div class="coupon-type" title="<?= e($scopeLabel) ?>"><?= e(mb_substr($scopeLabel, 0, 18, 'UTF-8')) ?></div>
            </div>
            <div class="coupon-right">
                <div class="coupon-header">
                    <h3><?= e($titleText) ?></h3>
                    <?php if ($isUnavailable): ?>
                    <span class="bo-badge bo-badge--neutral"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> <?= e($unavailReason) ?></span>
                    <?php elseif ($isExpiring): ?>
                    <span class="bo-badge bo-badge--warning"><i class="fa-regular fa-clock" aria-hidden="true"></i> Sắp hết hạn</span>
                    <?php else: ?>
                    <span class="bo-badge bo-badge--success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Có thể dùng</span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($v['Mo_Ta'])): ?>
                <p class="coupon-desc"><?= e($v['Mo_Ta']) ?></p>
                <?php endif; ?>
                <?php if (!empty($v['Gia_Tri_Don_Toi_Thieu']) && (float)$v['Gia_Tri_Don_Toi_Thieu'] > 0): ?>
                <p class="coupon-cond bo-tabular">Đơn tối thiểu <?= formatPrice((float)$v['Gia_Tri_Don_Toi_Thieu']) ?></p>
                <?php endif; ?>
                <div class="coupon-footer">
                    <div class="coupon-code-wrap">
                        <span class="coupon-code bo-col-code"><?= e($v['Code']) ?></span>
                        <button type="button" class="coupon-copy-btn" data-code="<?= e($v['Code']) ?>"
                                <?= $isUnavailable ? 'disabled' : '' ?>>
                            <i class="fa-regular fa-copy" aria-hidden="true"></i> Sao chép
                        </button>
                    </div>
                    <?php if (!$isUnavailable):
                        $useUrl = !empty($v['Ma_Khach_San'])
                            ? BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$v['Ma_Khach_San']
                            : BASE_URL . 'tim-kiem.php';
                    ?>
                    <a href="<?= e($useUrl) ?>" class="bo-btn bo-btn--primary bo-btn--sm">Dùng ngay</a>
                    <?php endif; ?>
                </div>
                <p class="coupon-exp">
                    <?php if ($exp !== ''): ?>
                        HSD: <?= e(dateVN($exp)) ?>
                        <?php if ($isExpiring): ?>
                            · Còn <?= $daysLeft ?> ngày
                        <?php elseif ($daysLeft < 0): ?>
                            · Đã hết hạn
                        <?php endif; ?>
                    <?php else: ?>
                        Áp dụng theo chương trình
                    <?php endif; ?>
                    <?php if ($remainingQuota !== null): ?>
                        · Còn <?= (int)$remainingQuota ?> lượt
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-solid fa-ticket"></i>
        <?php if ($tab === 'expired'): ?>
        <p>Hiện không có mã giảm giá công khai nào đã hết hạn hoặc ngưng áp dụng.</p>
        <?php elseif ($tab === 'expiring'): ?>
        <p>Không có mã giảm giá nào sắp hết hạn trong 7 ngày tới.</p>
        <?php else: ?>
        <p>Không có mã giảm giá nào<?= $tab !== 'all' ? ' trong mục này' : '' ?>.</p>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>tim-kiem.php" class="bo-btn bo-btn--primary">Khám phá chỗ nghỉ</a>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function copyCode(btn) {
    if (btn.disabled) return;
    var code = btn.dataset.code;
    if (!code) return;
    navigator.clipboard.writeText(code).then(function() {
        var orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
        btn.style.background = '#16a34a';
        btn.style.color = '#fff';
        setTimeout(function(){ btn.innerHTML = orig; btn.style.background=''; btn.style.color=''; }, 2000);
    }).catch(function() {
        var ta = document.createElement('textarea');
        ta.value = code; document.body.appendChild(ta); ta.select();
        document.execCommand('copy'); document.body.removeChild(ta);
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
        setTimeout(function(){ btn.innerHTML = '<i class="fa-regular fa-copy"></i> Sao chép'; }, 2000);
    });
}
document.querySelectorAll('.coupon-copy-btn[data-code]').forEach(function(btn) {
    btn.addEventListener('click', function() { copyCode(btn); });
});
</script>
<?php include 'includes/footer.php'; ?>
