<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/loyalty-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Đọc số dư ròng & hạng thành viên chuẩn xác từ sổ cái LICH_SU_DIEM_THUONG (đồng bộ NGUOIDUNG.Diem_Tich_Luy)
$loyaltySummary      = boGetUserLoyaltySummary($db, $uid);
$totalPoints         = (int)($loyaltySummary['available_points'] ?? 0);
$earnedPoints        = (int)($loyaltySummary['earned_points'] ?? 0);
$redeemedPoints      = (int)($loyaltySummary['redeemed_points'] ?? 0);
$refundedPoints      = (int)($loyaltySummary['refunded_points'] ?? 0);
$adjustedPoints      = (int)($loyaltySummary['adjusted_points'] ?? 0);
$completedBookings   = (int)($loyaltySummary['completed_bookings_count'] ?? 0);
$totalCompletedSpent = (float)($loyaltySummary['total_completed_spent'] ?? 0.0);
$tiers               = (array)($loyaltySummary['tiers'] ?? []);
$currentTier         = (array)($loyaltySummary['tier_config'] ?? []);
$nextTier            = $loyaltySummary['next_tier'] ?? null;
$pointsToNext        = (int)($loyaltySummary['points_to_next_tier'] ?? 0);
$progressPct         = (float)($loyaltySummary['progress_pct'] ?? 0.0);
$allLedger           = (array)($loyaltySummary['recent_ledger'] ?? []);
$anyCommercialActive = !empty($loyaltySummary['any_tier_commercial_active']);
$curDiscountActive   = !empty($loyaltySummary['tier_discount_active']);
$curCancelActive     = !empty($loyaltySummary['tier_cancel_policy_active']);

// Bộ lọc loại giao dịch trên sổ cái điểm thưởng
$typeFilter = trim((string)($_GET['type'] ?? 'all'));
$validTypes = ['all', 'earn_booking', 'redeem_booking', 'refund_cancel', 'admin_adjust'];
if (!in_array($typeFilter, $validTypes, true)) {
    $typeFilter = 'all';
}

$filteredLedger = [];
foreach ($allLedger as $row) {
    $lt = (string)($row['Loai_Giao_Dich'] ?? '');
    if ($typeFilter === 'all') {
        $filteredLedger[] = $row;
    } elseif ($typeFilter === 'earn_booking' && in_array($lt, ['earn_booking', 'migration_backfill'], true)) {
        $filteredLedger[] = $row;
    } elseif ($lt === $typeFilter) {
        $filteredLedger[] = $row;
    }
}

$ledgerTypeMeta = static function (string $type, int $pts): array {
    return match ($type) {
        'earn_booking', 'migration_backfill' => [
            'label' => 'Tích điểm lưu trú',
            'icon'  => 'fa-star',
            'bg'    => '#f0fdf4',
            'color' => '#16a34a',
        ],
        'redeem_booking' => [
            'label' => 'Đổi điểm đặt phòng',
            'icon'  => 'fa-tags',
            'bg'    => '#fff7ed',
            'color' => '#ea580c',
        ],
        'refund_cancel' => [
            'label' => 'Hoàn điểm hủy/hết hạn đơn',
            'icon'  => 'fa-rotate-left',
            'bg'    => '#eff6ff',
            'color' => '#2563eb',
        ],
        'admin_adjust' => [
            'label' => 'Điều chỉnh hệ thống',
            'icon'  => 'fa-sliders',
            'bg'    => '#f5f3ff',
            'color' => $pts >= 0 ? '#7c3aed' : '#dc2626',
        ],
        default => [
            'label' => 'Giao dịch điểm',
            'icon'  => 'fa-coins',
            'bg'    => '#f8fafc',
            'color' => '#475569',
        ],
    };
};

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
        <h1><i class="fa-solid fa-star"></i> Điểm thưởng &amp; Hạng thành viên</h1>
        <p>Số dư thực tế được hạch toán minh bạch trên sổ cái điểm thưởng (tích điểm, đổi điểm và tự động hoàn điểm khi hủy đơn)</p>
    </div>

    <!-- Tổng điểm thực tế -->
    <div class="user-card points-hero-card">
        <div class="phc-left">
            <div class="phc-icon"><i class="fa-solid <?= e((string)($currentTier['icon'] ?? 'fa-medal')) ?>"></i></div>
            <div>
                <div class="phc-num"><?= number_format($totalPoints) ?></div>
                <div class="phc-label">Điểm khả dụng thực tế (<?= $completedBookings ?> đơn hoàn tất)</div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;font-size:12px">
                    <span style="background:rgba(255,255,255,.18);padding:3px 9px;border-radius:999px">
                        <i class="fa-solid fa-plus"></i> Đã tích: <strong><?= number_format($earnedPoints) ?></strong>
                    </span>
                    <span style="background:rgba(255,255,255,.18);padding:3px 9px;border-radius:999px">
                        <i class="fa-solid fa-minus"></i> Đã đổi: <strong><?= number_format($redeemedPoints) ?></strong>
                    </span>
                    <?php if ($refundedPoints > 0): ?>
                    <span style="background:rgba(255,255,255,.18);padding:3px 9px;border-radius:999px">
                        <i class="fa-solid fa-rotate-left"></i> Đã hoàn hủy: <strong>+<?= number_format($refundedPoints) ?></strong>
                    </span>
                    <?php endif; ?>
                    <?php if ($adjustedPoints !== 0): ?>
                    <span style="background:rgba(255,255,255,.18);padding:3px 9px;border-radius:999px">
                        <i class="fa-solid fa-sliders"></i> Điều chỉnh: <strong><?= ($adjustedPoints > 0 ? '+' : '') . number_format($adjustedPoints) ?></strong>
                    </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="phc-right">
            <span class="phc-tier">
                <i class="fa-solid <?= e((string)($currentTier['icon'] ?? 'fa-medal')) ?>"></i>
                <?= e((string)($currentTier['ten_hien_thi'] ?? 'Thành viên Đồng')) ?>
            </span>
            <?php if (is_array($nextTier)): ?>
            <p>Cần thêm <strong><?= number_format($pointsToNext) ?> điểm</strong> để đạt <strong><?= e((string)($nextTier['ten_hien_thi'] ?? '')) ?></strong></p>
            <div style="background:rgba(255,255,255,.22);border-radius:999px;height:7px;overflow:hidden;margin:6px 0 8px">
                <div style="background:#fff;height:100%;width:<?= number_format($progressPct, 1, '.', '') ?>%;border-radius:999px"></div>
            </div>
            <?php else: ?>
            <p>Bạn đang ở hạng thành viên cao nhất trên BookingOne!</p>
            <?php endif; ?>
            <p style="font-size:12px;margin-top:4px;opacity:.92">
                Tổng chi tiêu đủ điều kiện: <strong><?= formatPrice($totalCompletedSpent) ?></strong>
            </p>
        </div>
    </div>

    <!-- Công bố minh bạch trạng thái kích hoạt ưu đãi thương mại theo hạng -->
    <?php if (!$anyCommercialActive || (!$curDiscountActive && !$curCancelActive)): ?>
    <div class="user-card" style="background:#f8fafc;border:1px solid #cbd5e1;padding:16px 18px">
        <div style="display:flex;align-items:flex-start;gap:12px">
            <div style="width:36px;height:36px;border-radius:10px;background:#e0f2fe;color:#0284c7;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
            <div style="font-size:13.5px;color:#334155;line-height:1.6">
                <strong style="color:#0f172a;display:block;margin-bottom:3px">
                    Trạng thái ưu đãi thương mại theo hạng: Đang chờ Chủ hệ thống / Quản trị viên kích hoạt
                </strong>
                Hệ thống hiện ghi nhận đầy đủ <strong>tích điểm tự động</strong>, <strong>xét hạng thành viên</strong>,
                <strong>đổi điểm tại bước đặt phòng</strong> và <strong>tự động hoàn điểm khi hủy/hết hạn đơn</strong>.
                Các ưu đãi chiết khấu % tự động và nới lỏng chính sách hủy theo hạng hiện đang ở chế độ chờ phê duyệt thương mại
                (<code>Kich_Hoat = 0</code>), nên đơn đặt phòng vẫn áp dụng mức giá &amp; chính sách hủy tiêu chuẩn của khách sạn cho đến khi Quản trị viên chính thức bật kích hoạt.
            </div>
        </div>
    </div>
    <?php else: ?>
    <div class="user-card" style="background:#f0fdf4;border:1px solid #bbf7d0;padding:16px 18px">
        <div style="display:flex;align-items:flex-start;gap:12px">
            <div style="width:36px;height:36px;border-radius:10px;background:#dcfce7;color:#15803d;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">
                <i class="fa-solid fa-circle-check"></i>
            </div>
            <div style="font-size:13.5px;color:#166534;line-height:1.6">
                <strong style="display:block;margin-bottom:3px">
                    Ưu đãi hạng <?= e((string)($currentTier['ten_hien_thi'] ?? '')) ?> đang hoạt động
                </strong>
                <?php if ($curDiscountActive): ?>
                    <span>· Giảm <strong><?= e(rtrim(rtrim(number_format((float)$currentTier['ty_le_giam_gia'], 2, '.', ''), '0'), '.')) ?>%</strong> khi đặt phòng<?= ((float)($currentTier['giam_toi_da'] ?? 0) > 0) ? (' (tối đa ' . formatPrice((float)$currentTier['giam_toi_da']) . ')') : '' ?>. </span>
                <?php endif; ?>
                <?php if ($curCancelActive): ?>
                    <span>· Chính sách hủy ưu đãi:
                        <?php if ((int)($currentTier['gio_huy_mien_phi_them'] ?? 0) > 0): ?>
                            gia hạn thêm <strong><?= (int)$currentTier['gio_huy_mien_phi_them'] ?> giờ</strong> cho mốc hủy miễn phí
                        <?php endif; ?>
                        <?php if (($currentTier['ty_le_hoan_tien_uu_dai'] ?? null) !== null): ?>
                            <?= ((int)($currentTier['gio_huy_mien_phi_them'] ?? 0) > 0) ? ' &amp; ' : '' ?>hoàn tối thiểu <strong><?= e(rtrim(rtrim(number_format((float)$currentTier['ty_le_hoan_tien_uu_dai'], 2, '.', ''), '0'), '.')) ?>%</strong> khi hủy muộn
                        <?php endif; ?>.
                    </span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Quy tắc tính điểm minh bạch -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-circle-info"></i> Quy tắc tích lũy &amp; sử dụng điểm</h2>
        <div class="points-earn-grid">
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#e6f3fe;color:#0194f3"><i class="fa-solid fa-calculator"></i></div>
                <h3>Tích điểm rõ ràng</h3>
                <p>Nhận <strong>1 điểm</strong> cho mỗi <strong>10.000₫</strong> thanh toán thực tế (đã trừ khoản hoàn tiền nếu có) khi đơn hoàn tất lưu trú &amp; thanh toán.</p>
            </div>
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#f0fdf4;color:#16a34a"><i class="fa-solid fa-shield-heart"></i></div>
                <h3>Đổi điểm &amp; tự hoàn khi hủy</h3>
                <p>Dùng điểm khả dụng để giảm trừ trực tiếp tại bước đặt phòng (<strong>1 điểm = 100₫</strong>). Nếu đơn bị hủy, từ chối hoặc hết hạn giữ chỗ, điểm sẽ tự động hoàn lại sổ cái.</p>
            </div>
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#fff7ed;color:#ea580c"><i class="fa-solid fa-trophy"></i></div>
                <h3>Tự động đồng bộ hạng</h3>
                <p>Hạng thành viên được tự động tính theo cấu hình hệ thống ngay khi số dư điểm thay đổi.</p>
            </div>
        </div>
    </div>

    <!-- Bảng hạng thành viên (100% dữ liệu từ CAU_HINH_HANG_THANH_VIEN) -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-trophy"></i> Hạng thành viên theo cấu hình hệ thống</h2>
        <div class="tier-list">
            <?php foreach ($tiers as $tier):
                $isCurrent = ((string)($tier['ma_hang'] ?? '') === (string)($currentTier['ma_hang'] ?? ''));
                $minPts    = (int)($tier['diem_toi_thieu'] ?? 0);
                $maxPts    = $tier['diem_toi_da'] ?? null;
                $tActive   = !empty($tier['kich_hoat']);
                $tDiscOn   = !empty($tier['discount_active']);
                $tCancelOn = !empty($tier['cancel_policy_active']);
            ?>
            <div class="tier-item <?= $isCurrent ? 'tier-item--current' : '' ?>">
                <div class="ti-icon" style="color:<?= e((string)($tier['color'] ?? '#cd7f32')) ?>">
                    <i class="fa-solid <?= e((string)($tier['icon'] ?? 'fa-medal')) ?>"></i>
                </div>
                <div class="ti-info">
                    <strong style="color:<?= e((string)($tier['color'] ?? '#cd7f32')) ?>"><?= e((string)($tier['ten_hien_thi'] ?? '')) ?></strong>
                    <span><?= number_format($minPts) ?><?= $maxPts !== null ? ' – ' . number_format((int)$maxPts) : '+' ?> điểm</span>
                </div>
                <div class="ti-perks">
                    <?php if (!empty($tier['mo_ta_quyen_loi'])): ?>
                    <span><i class="fa-solid fa-circle-info" style="color:#0284c7"></i> <?= e((string)$tier['mo_ta_quyen_loi']) ?></span>
                    <?php endif; ?>
                    <?php if ($tDiscOn): ?>
                    <span>
                        <i class="fa-solid fa-percent" style="color:#16a34a"></i>
                        Giảm <?= e(rtrim(rtrim(number_format((float)$tier['ty_le_giam_gia'], 2, '.', ''), '0'), '.')) ?>% giá trị đơn<?= ((float)($tier['giam_toi_da'] ?? 0) > 0) ? (' (tối đa ' . formatPrice((float)$tier['giam_toi_da']) . ')') : '' ?>
                    </span>
                    <?php endif; ?>
                    <?php if ($tCancelOn): ?>
                    <span>
                        <i class="fa-solid fa-calendar-check" style="color:#16a34a"></i>
                        <?php
                        $cParts = [];
                        if ((int)($tier['gio_huy_mien_phi_them'] ?? 0) > 0) {
                            $cParts[] = '+' . (int)$tier['gio_huy_mien_phi_them'] . ' giờ hủy miễn phí';
                        }
                        if (($tier['ty_le_hoan_tien_uu_dai'] ?? null) !== null) {
                            $cParts[] = 'Hoàn muộn tối thiểu ' . rtrim(rtrim(number_format((float)$tier['ty_le_hoan_tien_uu_dai'], 2, '.', ''), '0'), '.') . '%';
                        }
                        echo e(implode(' · ', $cParts));
                        ?>
                    </span>
                    <?php endif; ?>
                    <?php if (!$tActive || (!$tDiscOn && !$tCancelOn)): ?>
                    <span style="color:#64748b"><i class="fa-regular fa-clock" style="color:#94a3b8"></i> Ưu đãi thương mại: Chờ Quản trị viên kích hoạt</span>
                    <?php endif; ?>
                </div>
                <?php if ($isCurrent): ?>
                <span class="ti-current-badge">Hạng hiện tại</span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Sổ cái lịch sử điểm thưởng trực tiếp từ LICH_SU_DIEM_THUONG -->
    <div class="user-card">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px">
            <h2 class="user-card-title" style="margin-bottom:0">
                <i class="fa-solid fa-clock-rotate-left"></i> Sổ cái lịch sử điểm thưởng (<?= count($filteredLedger) ?> giao dịch)
            </h2>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <?php
                $filterTabs = [
                    'all'            => 'Tất cả',
                    'earn_booking'   => 'Tích điểm',
                    'redeem_booking' => 'Đổi điểm',
                    'refund_cancel'  => 'Hoàn hủy đơn',
                    'admin_adjust'   => 'Điều chỉnh',
                ];
                foreach ($filterTabs as $fKey => $fLbl):
                    $isAct = ($typeFilter === $fKey);
                ?>
                <a href="<?= BASE_URL ?>diem-thuong.php?type=<?= e($fKey) ?>"
                   style="font-size:12.5px;padding:5px 11px;border-radius:999px;text-decoration:none;font-weight:600;border:1px solid <?= $isAct ? '#0194f3' : '#e2e8f0' ?>;background:<?= $isAct ? '#0194f3' : '#fff' ?>;color:<?= $isAct ? '#fff' : '#475569' ?>">
                    <?= e($fLbl) ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if (!empty($filteredLedger)): ?>
        <div class="transaction-list">
            <?php foreach ($filteredLedger as $item):
                $pts    = (int)($item['So_Diem'] ?? 0);
                $bal    = (int)($item['So_Du_Sau'] ?? 0);
                $lType  = (string)($item['Loai_Giao_Dich'] ?? '');
                $meta   = $ledgerTypeMeta($lType, $pts);
                $dpId   = (int)($item['Ma_Dat_Phong'] ?? 0);
                $dpCode = trim((string)($item['Ma_Don_Dat_Phong'] ?? ''));
                $ksName = trim((string)($item['Ten_Khach_San'] ?? ''));
                $when   = !empty($item['Ngay_Tao']) ? date('d/m/Y H:i', strtotime((string)$item['Ngay_Tao'])) : '—';
                $sign   = $pts >= 0 ? '+' : '';
            ?>
            <div class="transaction-card">
                <div class="tc-left">
                    <div class="tc-icon" style="background:<?= e($meta['bg']) ?>;color:<?= e($meta['color']) ?>">
                        <i class="fa-solid <?= e($meta['icon']) ?>"></i>
                    </div>
                    <div class="tc-info">
                        <strong><?= e($ksName !== '' ? $ksName : $meta['label']) ?></strong>
                        <span style="font-size:12.5px;color:#334155"><?= e((string)($item['Mo_Ta'] ?? $meta['label'])) ?></span>
                        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:3px">
                            <span style="font-size:11.5px;padding:2px 8px;border-radius:999px;background:<?= e($meta['bg']) ?>;color:<?= e($meta['color']) ?>;font-weight:600">
                                <?= e($meta['label']) ?>
                            </span>
                            <?php if ($dpId > 0): ?>
                            <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $dpId ?>" class="tc-code" style="text-decoration:none;font-size:12px">
                                Đơn <?= e($dpCode !== '' ? $dpCode : ('#' . $dpId)) ?>
                            </a>
                            <?php endif; ?>
                            <span class="tc-txid" style="font-size:12px"><?= e($when) ?></span>
                        </div>
                    </div>
                </div>
                <div class="tc-right">
                    <span class="tc-amount" style="color:<?= $pts >= 0 ? '#16a34a' : '#dc2626' ?>">
                        <?= $sign . number_format($pts) ?> điểm
                    </span>
                    <span class="tc-date">Số dư sau GD: <strong><?= number_format($bal) ?></strong> điểm</span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="user-empty" style="padding:24px 0">
            <i class="fa-solid fa-star"></i>
            <?php if ($typeFilter !== 'all'): ?>
            <p>Không có giao dịch thuộc nhóm <strong><?= e($filterTabs[$typeFilter] ?? '') ?></strong>.</p>
            <a href="<?= BASE_URL ?>diem-thuong.php" class="btn btn-outline">Xem toàn bộ sổ cái</a>
            <?php else: ?>
            <p>Bạn hiện có <strong>0 điểm</strong> vì chưa có giao dịch tích điểm nào trên hệ thống.</p>
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
