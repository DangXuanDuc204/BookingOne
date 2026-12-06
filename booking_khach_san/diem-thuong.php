<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Tính điểm thưởng thực tế từ các đơn đã hoàn tất lưu trú & đã thanh toán đủ (1 điểm / 10.000 VNĐ)
$ledger = [];
$totalPoints = 0;
$totalCompletedSpent = 0.0;

try {
    $stmt = $db->prepare("
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.So_Dem,
               dp.Tong_Tien, dp.Ngay_Cap_Nhat,
               k.Ten_Khach_San,
               COALESCE(
                   (SELECT SUM(t.So_Tien) FROM THANHTOAN t
                    WHERE t.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t.Trang_Thai = 'thanh_cong'),
                   0
               ) AS Tong_Thanh_Toan_TT,
               COALESCE(
                   (SELECT SUM(h.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN h
                    WHERE h.Ma_Dat_Phong = dp.Ma_Dat_Phong AND h.Trang_Thai = 'da_hoan_tien'),
                   0
               ) AS Tong_Da_Hoan
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Ma_Nguoi_Dung = :uid
          AND dp.Trang_Thai_Dat_Phong = 'da_tra_phong'
          AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan'
        ORDER BY dp.Ngay_Tra_Phong DESC, dp.Ma_Dat_Phong DESC
    ");
    $stmt->execute([':uid' => $uid]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $bookingTotal = max(0.0, (float)($r['Tong_Tien'] ?? 0));
        $ttPaid       = max(0.0, (float)($r['Tong_Thanh_Toan_TT'] ?? 0));
        $refunded     = max(0.0, (float)($r['Tong_Da_Hoan'] ?? 0));
        $effectivePaid = ($ttPaid > 0.0) ? min($bookingTotal, $ttPaid) : $bookingTotal;
        $netPaid       = max(0.0, $effectivePaid - $refunded);
        $pts           = (int)floor($netPaid / 10000.0);

        $totalCompletedSpent += $netPaid;
        $totalPoints         += $pts;

        $ledger[] = [
            'Ma_Dat_Phong'     => (int)$r['Ma_Dat_Phong'],
            'Ma_Don_Dat_Phong' => (string)$r['Ma_Don_Dat_Phong'],
            'Ten_Khach_San'    => (string)$r['Ten_Khach_San'],
            'Ngay_Nhan_Phong'  => (string)$r['Ngay_Nhan_Phong'],
            'Ngay_Tra_Phong'   => (string)$r['Ngay_Tra_Phong'],
            'So_Dem'           => (int)$r['So_Dem'],
            'Net_Paid'         => $netPaid,
            'Points'           => $pts,
        ];
    }
} catch (Throwable $e) {
    error_log('[BookingOne][diem-thuong] Query failed: ' . $e->getMessage());
    $ledger = [];
    $totalPoints = 0;
    $totalCompletedSpent = 0.0;
}

// Bảng hạng thành viên chuẩn hóa theo tổng điểm thực tế
$tiers = [
    [
        'key'   => 'dong',
        'name'  => 'Đồng',
        'color' => '#cd7f32',
        'min'   => 0,
        'max'   => 499,
        'icon'  => 'fa-medal',
        'perks' => ['Tích 1 điểm / 10.000₫ thực thanh toán', 'Nhận ưu đãi thành viên tiêu chuẩn'],
    ],
    [
        'key'   => 'bac',
        'name'  => 'Bạc',
        'color' => '#64748b',
        'min'   => 500,
        'max'   => 1999,
        'icon'  => 'fa-award',
        'perks' => ['Hỗ trợ xử lý đơn ưu tiên', 'Tiếp cận sớm mã giảm giá theo mùa'],
    ],
    [
        'key'   => 'vang',
        'name'  => 'Vàng',
        'color' => '#d97706',
        'min'   => 2000,
        'max'   => 4999,
        'icon'  => 'fa-crown',
        'perks' => ['Ưu tiên nhận phòng sớm / trả phòng muộn theo tình trạng phòng', 'Hỗ trợ chuyên biệt 24/7'],
    ],
    [
        'key'   => 'kim_cuong',
        'name'  => 'Kim Cương',
        'color' => '#0194f3',
        'min'   => 5000,
        'max'   => null,
        'icon'  => 'fa-gem',
        'perks' => ['Đặc quyền chăm sóc khách hàng VIP', 'Ưu tiên xử lý đổi lịch & hoàn tiền nhanh'],
    ],
];

$currentTier = $tiers[0];
$nextTier    = null;
foreach ($tiers as $idx => $t) {
    $meetsMin = ($totalPoints >= $t['min']);
    $meetsMax = ($t['max'] === null || $totalPoints <= $t['max']);
    if ($meetsMin && $meetsMax) {
        $currentTier = $t;
        $nextTier    = $tiers[$idx + 1] ?? null;
        break;
    }
}
$pointsToNext = $nextTier ? max(0, $nextTier['min'] - $totalPoints) : 0;

$pageTitle = 'Điểm thưởng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-star"></i> Điểm thưởng</h1>
        <p>Điểm thưởng được tính tự động từ các kỳ lưu trú đã hoàn tất và thanh toán đầy đủ của bạn</p>
    </div>

    <!-- Tổng điểm thực tế -->
    <div class="user-card points-hero-card">
        <div class="phc-left">
            <div class="phc-icon"><i class="fa-solid <?= e($currentTier['icon']) ?>"></i></div>
            <div>
                <div class="phc-num"><?= number_format($totalPoints) ?></div>
                <div class="phc-label">Điểm tích lũy thực tế (<?= count($ledger) ?> đơn hoàn tất)</div>
            </div>
        </div>
        <div class="phc-right">
            <span class="phc-tier"><i class="fa-solid <?= e($currentTier['icon']) ?>"></i> Thành viên Hạng <?= e($currentTier['name']) ?></span>
            <?php if ($nextTier !== null): ?>
            <p>Cần thêm <strong><?= number_format($pointsToNext) ?> điểm</strong> để lên Hạng <?= e($nextTier['name']) ?></p>
            <?php else: ?>
            <p>Bạn đang ở hạng thành viên cao nhất trên BookingOne!</p>
            <?php endif; ?>
            <p style="font-size:12px;margin-top:4px;opacity:.9">Tổng chi tiêu đủ điều kiện: <strong><?= formatPrice($totalCompletedSpent) ?></strong></p>
        </div>
    </div>

    <!-- Quy tắc tính điểm minh bạch -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-circle-info"></i> Quy tắc tích lũy điểm</h2>
        <div class="points-earn-grid">
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#e6f3fe;color:#0194f3"><i class="fa-solid fa-calculator"></i></div>
                <h3>Tỷ lệ quy đổi rõ ràng</h3>
                <p>Nhận <strong>1 điểm</strong> cho mỗi <strong>10.000₫</strong> thanh toán thực tế (làm tròn xuống theo từng đơn).</p>
            </div>
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#f0fdf4;color:#16a34a"><i class="fa-solid fa-circle-check"></i></div>
                <h3>Điều kiện ghi nhận</h3>
                <p>Chỉ tính các đơn có trạng thái <strong>Đã trả phòng</strong> và <strong>Đã thanh toán</strong> (đã trừ khoản hoàn tiền nếu có).</p>
            </div>
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#fff7ed;color:#ea580c"><i class="fa-solid fa-trophy"></i></div>
                <h3>Tự động xét hạng</h3>
                <p>Hệ thống tự động cập nhật hạng <strong>Đồng · Bạc · Vàng · Kim Cương</strong> ngay khi đơn hoàn tất.</p>
            </div>
        </div>
    </div>

    <!-- Hạng thành viên -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-trophy"></i> Hạng thành viên</h2>
        <div class="tier-list">
            <?php foreach ($tiers as $tier):
                $isCurrent = ($tier['key'] === $currentTier['key']);
            ?>
            <div class="tier-item <?= $isCurrent ? 'tier-item--current' : '' ?>">
                <div class="ti-icon" style="color:<?= e($tier['color']) ?>"><i class="fa-solid <?= e($tier['icon']) ?>"></i></div>
                <div class="ti-info">
                    <strong style="color:<?= e($tier['color']) ?>">Hạng <?= e($tier['name']) ?></strong>
                    <span><?= number_format($tier['min']) ?><?= $tier['max'] !== null ? ' – ' . number_format($tier['max']) : '+' ?> điểm</span>
                </div>
                <div class="ti-perks">
                    <?php foreach ($tier['perks'] as $p): ?>
                    <span><i class="fa-solid fa-check" style="color:#16a34a"></i> <?= e($p) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($isCurrent): ?>
                <span class="ti-current-badge">Hạng hiện tại</span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Sổ cái lịch sử tích điểm thực theo từng đơn -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Lịch sử tích điểm theo đơn đặt phòng</h2>
        <?php if (!empty($ledger)): ?>
        <div class="transaction-list">
            <?php foreach ($ledger as $item): ?>
            <div class="transaction-card">
                <div class="tc-left">
                    <div class="tc-icon" style="background:#f0fdf4;color:#16a34a">
                        <i class="fa-solid fa-star"></i>
                    </div>
                    <div class="tc-info">
                        <strong><?= e($item['Ten_Khach_San']) ?></strong>
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= (int)$item['Ma_Dat_Phong'] ?>" class="tc-code" style="text-decoration:none">
                            Đơn <?= e($item['Ma_Don_Dat_Phong']) ?> · <?= (int)$item['So_Dem'] ?> đêm
                        </a>
                        <span class="tc-txid">
                            Lưu trú: <?= e(dateVN($item['Ngay_Nhan_Phong'])) ?> – <?= e(dateVN($item['Ngay_Tra_Phong'])) ?> · Thanh toán thực: <?= formatPrice($item['Net_Paid']) ?>
                        </span>
                    </div>
                </div>
                <div class="tc-right">
                    <span class="tc-amount" style="color:#16a34a">+<?= number_format((int)$item['Points']) ?> điểm</span>
                    <span class="tc-date">Đã trả phòng &amp; thanh toán</span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="user-empty" style="padding:24px 0">
            <i class="fa-solid fa-star"></i>
            <p>Bạn hiện có <strong>0 điểm</strong> vì chưa có đơn đặt phòng nào hoàn tất lưu trú và thanh toán đầy đủ.</p>
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
        </div>
        <?php endif; ?>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
