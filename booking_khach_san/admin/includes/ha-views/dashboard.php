<?php
/**
 * [BC157] Hotel Admin Operations Dashboard View (Inspired by Nhom 9 — Hinh 5.16)
 * Loaded strictly when isHotelAdmin() is active in admin/index.php.
 * All KPIs, alerts, and chart buckets are computed from real MySQL data.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
if (is_file(__DIR__ . '/../../../includes/rating-functions.php')) {
    require_once __DIR__ . '/../../../includes/rating-functions.php';
}

$haPeriod = trim((string)($_GET['period'] ?? 'month'));
if (!in_array($haPeriod, ['day', 'week', 'month', 'year'], true)) {
    $haPeriod = 'month';
}

$haDash = [
    'room_types_total'   => 0,
    'avail_rooms_today'  => 0,
    'checkout_today'     => 0,
    'in_house_now'       => 0,
    'avg_rating'         => null,
    'rating_scale'       => null,
    'review_count'       => 0,
    'missing_price_days' => 0,
    'missing_stock_days' => 0,
    'stopped_stock_days' => 0,
    'upcoming_frontdesk' => [],
    'chart_labels'       => [],
    'chart_revenue'      => [],
    'chart_bookings'     => [],
];

$haScopeIds = [];
if (!empty($haManaged)) {
    $allManagedIds = array_map(static fn($h) => (int)$h['Ma_Khach_San'], $haManaged);
    $haScopeIds    = $haSelectedHotelId > 0 ? [$haSelectedHotelId] : $allManagedIds;
    $idsSql        = implode(',', $haScopeIds);

    try {
        $haDash['room_types_total'] = (int)$db->query("
            SELECT COUNT(*) FROM LOAI_PHONG
            WHERE Ma_Khach_San IN ($idsSql) AND Trang_Thai != 'inactive'
        ")->fetchColumn();

        $haDash['avail_rooms_today'] = (int)$db->query("
            SELECT COALESCE(SUM(CASE WHEN pt.Dung_Ban = 0 THEN GREATEST(0, pt.So_Phong_Con_Trong) ELSE 0 END), 0)
            FROM PHONG_TON pt
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San IN ($idsSql)
              AND pt.Ngay_Luu_Tru = CURDATE()
        ")->fetchColumn();

        $haDash['checkout_today'] = (int)$db->query("
            SELECT COUNT(*) FROM DATPHONG
            WHERE Ma_Khach_San IN ($idsSql)
              AND DATE(Ngay_Tra_Phong) = CURDATE()
              AND Trang_Thai_Dat_Phong = 'da_nhan_phong'
        ")->fetchColumn();

        $haDash['in_house_now'] = (int)$db->query("
            SELECT COUNT(*) FROM DATPHONG
            WHERE Ma_Khach_San IN ($idsSql)
              AND Trang_Thai_Dat_Phong = 'da_nhan_phong'
        ")->fetchColumn();

        $scaleColSql = (function_exists('boDanhGiaHasScaleColumn') && boDanhGiaHasScaleColumn($db)) ? ', dg.Thang_Diem' : '';
        $rvRows = $db->query("
            SELECT dg.So_Diem{$scaleColSql}
            FROM DANHGIA dg
            LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
            WHERE dg.Ma_Khach_San IN ($idsSql)
              AND dg.Trang_Thai = 'active'
              AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
        ")->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rvRows)) {
            if (function_exists('boSummarizeHotelReviews')) {
                $rvSum = boSummarizeHotelReviews($rvRows);
                if (!empty($rvSum['has_reviews']) && (int)($rvSum['total_count'] ?? 0) > 0 && $rvSum['primary_score'] !== null) {
                    $haDash['review_count'] = (int)$rvSum['total_count'];
                    $haDash['avg_rating']   = round((float)$rvSum['primary_score'], 1);
                    $haDash['rating_scale'] = (int)($rvSum['primary_scale'] ?? 5);
                }
            } else {
                $scores = array_values(array_filter(array_map(static fn($r) => (float)($r['So_Diem'] ?? 0), $rvRows), static fn($v) => $v > 0.0));
                if (!empty($scores)) {
                    $haDash['review_count'] = count($scores);
                    $haDash['avg_rating']   = round(array_sum($scores) / count($scores), 1);
                    $haDash['rating_scale'] = (max($scores) > 5.0) ? 10 : 5;
                }
            }
        }

        // Unified, deduplicated, severity-tiered operational alerts across all domains (BC158)
        $haDashboardAlerts = haCollectDashboardAlerts($db, $haScopeIds, $haSelectedHotelId);

        // Front desk upcoming arrivals / in-house preview (matches CICO: excludes past-stay confirmed bookings; aggregated for multi-room)
        $haDash['upcoming_frontdesk'] = $db->query("
            SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San, dp.Ten_Nguoi_Lien_He,
                   dp.So_Dien_Thoai_Lien_He, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
                   dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Tong_Tien,
                   ks.Ten_Khach_San,
                   (SELECT GROUP_CONCAT(CONCAT(lp2.Ten_Loai_Phong, ' ×', dpp2.So_Luong_Phong) ORDER BY dpp2.Ma_Loai_Phong ASC SEPARATOR ', ')
                    FROM DATPHONG_PHONG dpp2
                    JOIN LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = dpp2.Ma_Loai_Phong
                    WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
                   (SELECT COALESCE(SUM(dpp3.So_Luong_Phong), 0)
                    FROM DATPHONG_PHONG dpp3
                    WHERE dpp3.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
                   (SELECT COUNT(*)
                    FROM DATPHONG_PHONG dpp4
                    WHERE dpp4.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Type_Count
            FROM DATPHONG dp
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ($idsSql)
              AND (
                  dp.Trang_Thai_Dat_Phong = 'da_nhan_phong'
                  OR (dp.Trang_Thai_Dat_Phong = 'da_xac_nhan' AND DATE(dp.Ngay_Tra_Phong) >= CURDATE())
              )
            ORDER BY FIELD(dp.Trang_Thai_Dat_Phong, 'da_nhan_phong', 'da_xac_nhan'), dp.Ngay_Nhan_Phong ASC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Real time-series buckets for Chart.js (day | week | month | year), refund-netted
        $buckets = [];
        if ($haPeriod === 'day') {
            for ($i = 13; $i >= 0; $i--) {
                $k = date('Y-m-d', strtotime("-$i days"));
                $buckets[$k] = ['label' => date('d/m', strtotime($k)), 'rev' => 0.0, 'bk' => 0];
            }
            $sFrom = date('Y-m-d', strtotime('-13 days'));
            $stB = $db->query("SELECT DATE(Ngay_Tao) AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) AND DATE(Ngay_Tao) >= '$sFrom' GROUP BY DATE(Ngay_Tao)");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '$sFrom' GROUP BY DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao))");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '$sFrom' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
            }
        } elseif ($haPeriod === 'week') {
            for ($i = 7; $i >= 0; $i--) {
                $ts = strtotime("-$i weeks");
                $k  = date('o-W', $ts);
                $buckets[$k] = ['label' => 'Tuần ' . date('W', $ts), 'rev' => 0.0, 'bk' => 0];
            }
            $sFrom = date('Y-m-d', strtotime('-56 days'));
            $stB = $db->query("SELECT DATE_FORMAT(Ngay_Tao, '%x-%v') AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) AND DATE(Ngay_Tao) >= '$sFrom' GROUP BY k");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT DATE_FORMAT(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao), '%x-%v') AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '$sFrom' GROUP BY k");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau), '%x-%v') AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '$sFrom' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
            }
        } elseif ($haPeriod === 'year') {
            $curY = (int)date('Y');
            for ($y = $curY - 3; $y <= $curY; $y++) {
                $buckets[(string)$y] = ['label' => 'Năm ' . $y, 'rev' => 0.0, 'bk' => 0];
            }
            $stB = $db->query("SELECT YEAR(Ngay_Tao) AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) GROUP BY k");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ky = (string)$r['k'];
                if (isset($buckets[$ky])) $buckets[$ky]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT YEAR(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' GROUP BY k");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ky = (string)$r['k'];
                if (isset($buckets[$ky])) $buckets[$ky]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT YEAR(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ky = (string)$r['k'];
                if (isset($buckets[$ky])) $buckets[$ky]['rev'] = max(0.0, $buckets[$ky]['rev'] - (float)$r['s']);
            }
        } else {
            for ($i = 11; $i >= 0; $i--) {
                $ts = strtotime(date('Y-m-01') . " -$i months");
                $k  = date('Y-m', $ts);
                $buckets[$k] = ['label' => date('m/Y', $ts), 'rev' => 0.0, 'bk' => 0];
            }
            $sFrom = date('Y-m-01', strtotime('-11 months'));
            $stB = $db->query("SELECT DATE_FORMAT(Ngay_Tao, '%Y-%m') AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) AND DATE(Ngay_Tao) >= '$sFrom' GROUP BY k");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT DATE_FORMAT(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao), '%Y-%m') AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '$sFrom' GROUP BY k");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau), '%Y-%m') AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '$sFrom' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
            }
        }

        foreach ($buckets as $b) {
            $haDash['chart_labels'][]   = $b['label'];
            $haDash['chart_revenue'][]  = $b['rev'];
            $haDash['chart_bookings'][] = $b['bk'];
        }
    } catch (Throwable $e) {
        // Keep safe empty defaults
    }
}

$haDashboardAlerts = $haDashboardAlerts ?? [];
$haHeroTitle = $haSelectedHotel
    ? ('Tổng quan vận hành — ' . (string)$haSelectedHotel['Ten_Khach_San'])
    : (!empty($haManaged) ? ('Tổng quan vận hành ' . count($haManaged) . ' khách sạn đối tác') : 'Trung tâm điều hành khách sạn đối tác');
?>
<div class="ha-page">
    <?php if (empty($haManaged)): ?>
    <?= haRenderAlertBanner([
        'key'      => 'scope.no_assigned_hotels',
        'severity' => 'action',
        'category' => 'scope',
        'title'    => 'Tài khoản chưa được phân công khách sạn quản lý',
        'cause'    => 'Tài khoản Quản trị khách sạn của bạn hiện chưa có cơ sở lưu trú nào được Admin Tổng phân công. Vui lòng liên hệ Quản trị viên BookingOne để được cấp phạm vi quản lý.',
    ]) ?>
    <?php endif; ?>

    <!-- ═══ HERO OPERATIONS PANEL (Hinh 5.16) ═══ -->
    <section class="ha-dash-hero">
        <div style="display:flex;flex-direction:column;justify-content:space-between">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-gauge-high"></i> TRUNG TÂM ĐIỀU HÀNH KHÁCH SẠN · BOOKINGONE</span>
                <h1 class="ha-dash-hero-title"><?= e($haHeroTitle) ?></h1>

                <div class="ha-mini-meta-row">
                    <div class="ha-mini-meta-box">
                        <div class="ha-mini-meta-lbl"><?= $haSelectedHotel ? 'Khách sạn đang chọn' : 'Phạm vi điều hành' ?></div>
                        <div class="ha-mini-meta-val">
                            <?= $haSelectedHotel ? ('#' . (int)$haSelectedHotel['Ma_Khach_San'] . ' · ' . e($haSelectedHotel['Ten_Khach_San'])) : (!empty($haManaged) ? ('Tổng hợp ' . count($haManaged) . ' khách sạn') : 'Chưa có khách sạn') ?>
                        </div>
                    </div>
                    <div class="ha-mini-meta-box">
                        <div class="ha-mini-meta-lbl"><?= $haSelectedHotel ? 'Tỉnh / Thành phố' : 'Số hạng phòng' ?></div>
                        <div class="ha-mini-meta-val">
                            <?= $haSelectedHotel ? e((string)($haSelectedHotel['Ten_Tinh_Thanh'] ?? 'Việt Nam')) : ($haDash['room_types_total'] . ' loại phòng') ?>
                        </div>
                    </div>
                    <div class="ha-mini-meta-box">
                        <div class="ha-mini-meta-lbl">Trạng thái</div>
                        <div class="ha-mini-meta-val">
                            <?php if ($haSelectedHotel): ?>
                                <?= haRenderEntityStatusBadge((string)$haSelectedHotel['Trang_Thai'], 'hotel') ?>
                            <?php elseif (empty($haManaged)): ?>
                                <span class="ha-badge ha-badge--amber">Chưa phân công KS</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--green">Đang hoạt động</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:9px;align-items:center">
                <a href="<?= BASE_URL ?>admin/dat-phong/" class="ha-btn ha-btn--primary">
                    <i class="fa-solid fa-calendar-check"></i> Quản lý booking
                </a>
                <a href="<?= BASE_URL ?>admin/loai-phong/" class="ha-btn ha-btn--outline">
                    <i class="fa-solid fa-bed"></i> Quản lý loại phòng
                </a>
                <a href="<?= BASE_URL ?>admin/ton-phong/" class="ha-btn ha-btn--soft-blue">
                    <i class="fa-solid fa-calendar-days"></i> Lịch tồn phòng
                </a>
                <?php if ($haSelectedHotelId > 0): ?>
                <a href="<?= BASE_URL ?>admin/?switch_hotel_id=0" class="ha-btn ha-btn--soft">
                    <i class="fa-solid fa-layer-group"></i> Xem tất cả (<?= count($haManaged) ?>)
                </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Vibrant Royal-Blue Revenue Highlight Card (Hinh 5.16 right) -->
        <div class="ha-hero-revenue">
            <div>
                <div class="ha-hero-rev-lbl">Doanh thu đã thanh toán (Thực thu thuần lũy kế)</div>
                <div class="ha-hero-rev-val"><?= formatPrice($kpi['all_time_revenue_net']) ?></div>
            </div>
            <div class="ha-hero-rev-rows">
                <div class="ha-hero-rev-row">
                    <span>Thực thu tháng <?= date('m/Y') ?></span>
                    <strong><?= formatPrice($kpi['month_revenue_net']) ?></strong>
                </div>
                <div class="ha-hero-rev-row">
                    <span>Điểm đánh giá trung bình</span>
                    <strong><?= ($haDash['review_count'] > 0 && $haDash['avg_rating'] !== null) ? (haFormatHotelRatingLabel((float)$haDash['avg_rating'], (int)$haDash['review_count'], $haDash['rating_scale']) . ' (' . $haDash['review_count'] . ')') : 'Chưa có đánh giá' ?></strong>
                </div>
                <div class="ha-hero-rev-row">
                    <span>Booking chờ xác nhận</span>
                    <strong><?= number_format($kpi['bookings_pending']) ?> đơn</strong>
                </div>
                <div class="ha-hero-rev-row">
                    <span>Phòng còn trống hôm nay</span>
                    <strong><?= number_format($haDash['avail_rooms_today']) ?> phòng</strong>
                </div>
            </div>
        </div>
    </section>

    <!-- ═══ 6-COLUMN ACCENT KPI STRIP (Hinh 5.16) ═══ -->
    <section class="ha-kpi-strip-6">
        <div class="ha-kpi-accent">
            <div class="ha-kpi-accent-top">
                <span><?= $haSelectedHotel ? 'Tổng loại phòng' : 'Khách sạn & Phòng' ?></span>
                <i class="fa-solid fa-hotel" style="color:#2563eb"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= $haSelectedHotel ? number_format($haDash['room_types_total']) : (number_format($kpi['hotels_total']) . ' KS') ?></div>
            <div class="ha-kpi-accent-sub"><?= number_format($haDash['room_types_total']) ?> loại phòng đang cấu hình</div>
        </div>

        <div class="ha-kpi-accent ha-kpi-accent--cyan">
            <div class="ha-kpi-accent-top">
                <span>Tổng booking</span>
                <i class="fa-solid fa-calendar-check" style="color:#06b6d4"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($kpi['bookings_total']) ?></div>
            <div class="ha-kpi-accent-sub">Đơn thuộc phạm vi đang chọn</div>
        </div>

        <div class="ha-kpi-accent ha-kpi-accent--orange">
            <div class="ha-kpi-accent-top">
                <span>Booking chờ xử lý</span>
                <i class="fa-solid fa-hourglass-half" style="color:#f97316"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($kpi['bookings_pending']) ?></div>
            <div class="ha-kpi-accent-sub">Cần xác nhận mã đặt phòng KS</div>
        </div>

        <div class="ha-kpi-accent ha-kpi-accent--green">
            <div class="ha-kpi-accent-top">
                <span>Nhận / Trả hôm nay</span>
                <i class="fa-solid fa-door-open" style="color:#10b981"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($kpi['checkin_today']) ?> / <?= number_format($haDash['checkout_today']) ?></div>
            <div class="ha-kpi-accent-sub">Đang lưu trú: <?= number_format($haDash['in_house_now']) ?> · Trống: <?= number_format($haDash['avail_rooms_today']) ?></div>
        </div>

        <div class="ha-kpi-accent ha-kpi-accent--indigo">
            <div class="ha-kpi-accent-top">
                <span>Thực thu đã thanh toán</span>
                <i class="fa-solid fa-wallet" style="color:#4f46e5"></i>
            </div>
            <div class="ha-kpi-accent-val" style="font-size:18px"><?= formatPrice($kpi['all_time_revenue_net']) ?></div>
            <div class="ha-kpi-accent-sub">Tháng <?= date('m/Y') ?>: <?= formatPrice($kpi['month_revenue_net']) ?></div>
        </div>

        <div class="ha-kpi-accent ha-kpi-accent--purple">
            <div class="ha-kpi-accent-top">
                <span>Điểm đánh giá TB</span>
                <i class="fa-solid fa-star" style="color:#f59e0b"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= ($haDash['review_count'] > 0 && $haDash['avg_rating'] !== null) ? number_format((float)$haDash['avg_rating'], 1) : '—' ?></div>
            <div class="ha-kpi-accent-sub"><?= $haDash['review_count'] > 0 ? ($haDash['review_count'] . ' đánh giá thực tế') : 'Chưa có đánh giá' ?></div>
        </div>
    </section>

    <!-- ═══ UNIFIED SEVERITY-TIERED OPERATIONAL ALERTS (BC158 / BC163) ═══ -->
    <?php if (!empty($haManaged)): ?>
        <?= haRenderAlertStack($haDashboardAlerts, [
            'heading'                 => 'Trung tâm cảnh báo vận hành',
            'group_by_scope'          => true,
            'max_visible_operational' => 8,
            'max_visible_archive'     => 6,
            'all_clear_title'         => 'Tình trạng vận hành 14 ngày tới ổn định',
            'all_clear_cause'         => 'Lịch giá, lịch tồn kho, đơn đặt phòng và cấu hình đối tác trong phạm vi đang chọn đều không phát hiện cảnh báo.',
        ]) ?>
    <?php endif; ?>

    <!-- ═══ COMBO CHART: DOANH THU & BOOKING THEO THỜI GIAN (Hinh 5.16) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <div class="ha-eyebrow" style="margin-bottom:4px">THỐNG KÊ KHÁCH SẠN</div>
                <h2 class="ha-card-title">Doanh thu thực thu và số booking theo thời gian</h2>
                <p class="ha-card-sub">Tổng hợp thực tế từ đơn đặt phòng và giao dịch thanh toán thành công (đã trừ hoàn tiền) trong phạm vi đang chọn.</p>
            </div>
            <div class="ha-seg-group" role="tablist" aria-label="Chọn chu kỳ biểu đồ">
                <?php foreach (['day' => 'Ngày', 'week' => 'Tuần', 'month' => 'Tháng', 'year' => 'Năm'] as $pk => $pl): ?>
                <a href="<?= BASE_URL ?>admin/?period=<?= $pk ?>" class="ha-seg-btn <?= $haPeriod === $pk ? 'is-active' : '' ?>"><?= e($pl) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <div style="height:285px;position:relative">
            <canvas id="haDashComboChart"></canvas>
        </div>
    </section>

    <!-- ═══ MIDDLE 2-COL: PENDING BOOKINGS & FRONT DESK ARRIVALS ═══ -->
    <div class="ha-grid-2">
        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-bell" style="color:#f97316;margin-right:6px"></i>Đơn đặt phòng cần xác nhận (<?= (int)$kpi['bookings_pending'] ?>)</h2>
                    <p class="ha-card-sub">Các đơn mới chờ khách sạn đối chiếu phòng và cấp mã xác nhận.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/dat-phong/?status=cho_xac_nhan<?= $haSelectedHotelId > 0 ? '&hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue">Xem tất cả</a>
            </div>
            <?php if (empty($haPendingRows)): ?>
            <div class="ha-empty" style="padding:22px 12px">
                <i class="fa-solid fa-circle-check" style="color:#10b981;font-size:28px"></i>
                <div>Không có đơn đặt phòng nào đang chờ xác nhận.</div>
            </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table ha-table--compact">
                    <thead>
                        <tr>
                            <th>Đơn &amp; Khách sạn</th>
                            <th>Lưu trú</th>
                            <th style="text-align:right">Tổng tiền</th>
                            <th style="text-align:right">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($haPendingRows as $pr): ?>
                        <tr>
                            <td style="min-width:0">
                                <div style="display:flex;align-items:center;gap:8px;min-width:0">
                                    <?= renderAdminHotelThumbHtml($haCoverMap[(int)$pr['Ma_Khach_San']] ?? null, (string)$pr['Ten_Khach_San'], 36, 26) ?>
                                    <div style="min-width:0">
                                        <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$pr['Ma_Dat_Phong'] ?>" style="font-weight:800;color:#1d4ed8;text-decoration:none;font-size:12px;display:block;white-space:nowrap"><?= e((string)$pr['Ma_Don_Dat_Phong']) ?></a>
                                        <div style="font-size:11px;color:#475569;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:165px">#<?= (int)$pr['Ma_Dat_Phong'] ?> · <?= e((string)$pr['Ten_Khach_San']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td style="white-space:nowrap;font-size:11.6px;line-height:1.35">
                                <div><?= e(haFormatDate((string)$pr['Ngay_Nhan_Phong'])) ?></div>
                                <div style="color:#64748b">→ <?= e(haFormatDate((string)$pr['Ngay_Tra_Phong'])) ?></div>
                                <?php if (!empty($pr['Trang_Thai_Thanh_Toan'])): ?>
                                <div style="margin-top:3px"><?= haRenderPaymentStatusBadge((string)$pr['Trang_Thai_Thanh_Toan']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;font-weight:800;white-space:nowrap;font-size:12px"><?= formatPrice((float)$pr['Tong_Tien']) ?></td>
                            <td style="text-align:right;white-space:nowrap">
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$pr['Ma_Dat_Phong'] ?>" class="ha-btn ha-btn--sm ha-btn--primary" style="padding:5px 10px;font-size:11.6px">Xử lý</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-bell-concierge" style="color:#10b981;margin-right:6px"></i>Khách dự kiến nhận / đang lưu trú</h2>
                    <p class="ha-card-sub">Chuyển nhanh sang màn hình lễ tân Check-in / Check-out.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php" class="ha-btn ha-btn--sm ha-btn--emerald">Mở Check-in/Out</a>
            </div>
            <?php if (empty($haDash['upcoming_frontdesk'])): ?>
            <div class="ha-empty" style="padding:22px 12px">
                <i class="fa-solid fa-bed" style="font-size:28px"></i>
                <div>Hiện chưa có khách đang lưu trú hoặc đã xác nhận chờ nhận phòng.</div>
            </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table ha-table--compact">
                    <thead>
                        <tr>
                            <th>Khách / Mã đơn</th>
                            <th>Phòng &amp; KS</th>
                            <th>Ngày ở</th>
                            <th>Trạng thái</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($haDash['upcoming_frontdesk'] as $uf): ?>
                        <tr>
                            <td>
                                <strong style="font-size:12.2px"><?= e((string)$uf['Ten_Nguoi_Lien_He']) ?></strong>
                                <div style="font-size:11px;color:#2563eb;font-weight:700;white-space:nowrap"><?= e((string)$uf['Ma_Don_Dat_Phong']) ?></div>
                            </td>
                            <td>
                                <div style="font-weight:600;font-size:12px"><?= e((string)$uf['Ten_Khach_San']) ?></div>
                                <?php
                                $ufRoomSum = trim((string)($uf['Room_Summary'] ?? ''));
                                $ufTotalRm = max(1, (int)($uf['Total_Rooms'] ?? 1));
                                $ufTypeCnt = (int)($uf['Room_Type_Count'] ?? 1);
                                ?>
                                <div style="font-size:11.2px;color:#64748b">
                                    <?= $ufRoomSum !== '' ? e($ufRoomSum) : ('Hạng phòng ×' . $ufTotalRm) ?>
                                </div>
                                <?php if ($ufTypeCnt > 1): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 6px;margin-top:2px">Nhiều hạng phòng · <?= $ufTotalRm ?>P</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;font-size:11.6px;line-height:1.35">
                                <div><?= e(haFormatDate((string)$uf['Ngay_Nhan_Phong'])) ?></div>
                                <div style="color:#64748b">→ <?= e(haFormatDate((string)$uf['Ngay_Tra_Phong'])) ?></div>
                            </td>
                            <td style="white-space:nowrap">
                                <?= haRenderBookingStatusBadge((string)$uf['Trang_Thai_Dat_Phong']) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- ═══ BOTTOM 2-COL: THÔNG TIN VẬN HÀNH & TÁC VỤ QUẢN TRỊ (Hinh 5.16 bottom) ═══ -->
    <div class="ha-grid-2">
        <section class="ha-card">
            <div class="ha-eyebrow" style="margin-bottom:6px">TỔNG QUAN NHANH</div>
            <h2 class="ha-card-title" style="margin-bottom:14px">Thông tin vận hành khách sạn</h2>
            <div class="ha-field-grid-2">
                <div class="ha-field-box">
                    <div class="ha-field-lbl"><?= $haSelectedHotel ? 'Tên khách sạn' : 'Phạm vi quản lý' ?></div>
                    <div class="ha-field-val"><?= $haSelectedHotel ? e((string)$haSelectedHotel['Ten_Khach_San']) : (count($haManaged) . ' khách sạn đối tác') ?></div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl"><?= $haSelectedHotel ? 'Thành phố' : 'Tài khoản điều hành' ?></div>
                    <div class="ha-field-val"><?= $haSelectedHotel ? e((string)($haSelectedHotel['Ten_Tinh_Thanh'] ?? '—')) : e(currentUserName()) ?></div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Trạng thái hoạt động</div>
                    <div class="ha-field-val">
                        <?php if ($haSelectedHotel): ?>
                            <?= haRenderEntityStatusBadge((string)$haSelectedHotel['Trang_Thai'], 'hotel') ?>
                        <?php elseif (empty($haManaged)): ?>
                            <span class="ha-badge ha-badge--amber">Chưa phân công KS</span>
                        <?php else: ?>
                            <span class="ha-badge ha-badge--green">Đang hoạt động</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Điểm đánh giá</div>
                    <div class="ha-field-val"><?= haFormatHotelRatingLabel($haDash['avg_rating'] !== null ? (float)$haDash['avg_rating'] : null, (int)$haDash['review_count'], $haDash['rating_scale'], 'Chưa có đánh giá') ?></div>
                </div>
            </div>
        </section>

        <section class="ha-card">
            <div class="ha-eyebrow ha-eyebrow--purple" style="margin-bottom:6px">TRUY CẬP NHANH</div>
            <h2 class="ha-card-title" style="margin-bottom:14px">Tác vụ quản trị</h2>
            <div class="ha-quick-tiles">
                <a href="<?= BASE_URL ?>admin/khach-san/" class="ha-qtile ha-qtile--navy">
                    <i class="fa-solid fa-hotel"></i>
                    <span>Thông tin khách sạn</span>
                </a>
                <a href="<?= BASE_URL ?>admin/loai-phong/" class="ha-qtile ha-qtile--sky">
                    <i class="fa-solid fa-bed"></i>
                    <span>Quản lý loại phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/gia-phong/" class="ha-qtile ha-qtile--amber">
                    <i class="fa-solid fa-tags"></i>
                    <span>Quản lý giá phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/ton-phong/" class="ha-qtile ha-qtile--purple">
                    <i class="fa-solid fa-calendar-days"></i>
                    <span>Lịch vận hành tồn phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php" class="ha-qtile ha-qtile--green">
                    <i class="fa-solid fa-bell-concierge"></i>
                    <span>Check-in / Check-out</span>
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="ha-qtile ha-qtile--indigo">
                    <i class="fa-solid fa-chart-line"></i>
                    <span>Thống kê doanh thu</span>
                </a>
            </div>
        </section>
    </div>

    <!-- ═══ ASSIGNED HOTELS GALLERY (BookingOne Multi-Hotel Feature) ═══ -->
    <?php if (!empty($haManaged)): ?>
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-building-circle-check" style="color:#2563eb;margin-right:6px"></i>Danh sách khách sạn được phân công (<?= count($haManaged) ?> cơ sở)</h2>
                <p class="ha-card-sub">Chuyển nhanh khách sạn đang làm việc hoặc mở trực tiếp hồ sơ, loại phòng và báo cáo.</p>
            </div>
            <a href="<?= BASE_URL ?>admin/?switch_hotel_id=0" class="ha-btn ha-btn--sm <?= $haSelectedHotelId === 0 ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                Tổng hợp tất cả (<?= count($haManaged) ?>)
            </a>
        </div>
        <div class="ha-grid-hotels">
            <?php foreach ($haManaged as $hm):
                $hid   = (int)$hm['Ma_Khach_San'];
                $cov   = $haCoverMap[$hid] ?? ['has_real_image' => false, 'url' => ''];
                $stMeta = haGetEntityStatusMeta((string)$hm['Trang_Thai'], 'hotel');
                $isSel = ($haSelectedHotelId === $hid);
            ?>
            <div style="border:<?= $isSel ? '2px solid #2563eb' : '1px solid #e2e8f0' ?>;border-radius:14px;overflow:hidden;background:#fff;display:flex;flex-direction:column;transition:transform 0.15s">
                <div style="position:relative;height:142px;background:#f1f5f9">
                    <?php if (!empty($cov['has_real_image'])): ?>
                        <img src="<?= e($cov['url']) ?>" alt="<?= e($hm['Ten_Khach_San']) ?>" style="width:100%;height:100%;object-fit:cover;display:block">
                    <?php else: ?>
                        <?= haRenderMissingImagePlaceholder('Chưa có ảnh đại diện', '', 'md') ?>
                    <?php endif; ?>
                    <span class="ha-badge <?= e($stMeta['badge_class']) ?>" style="position:absolute;top:10px;left:10px;box-shadow:0 2px 8px rgba(0,0,0,0.12)"><?= e($stMeta['label']) ?></span>
                    <span class="ha-badge" style="position:absolute;top:10px;right:10px;background:rgba(15,23,42,0.8);color:#facc15"><i class="fa-solid fa-star"></i> <?= (int)($hm['So_Sao'] ?? 3) ?></span>
                </div>
                <div style="padding:13px 14px;display:flex;flex-direction:column;gap:6px;flex:1">
                    <div style="font-size:14.2px;font-weight:800;color:#0f172a">#<?= $hid ?> · <?= e($hm['Ten_Khach_San']) ?></div>
                    <div style="font-size:12px;color:#64748b;flex:1"><i class="fa-solid fa-location-dot" style="color:#0284c7"></i> <?= e($hm['Dia_Chi']) ?><?= !empty($hm['Ten_Tinh_Thanh']) ? ' · ' . e($hm['Ten_Tinh_Thanh']) : '' ?></div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;padding-top:8px;border-top:1px solid #f1f5f9">
                        <a href="<?= BASE_URL ?>admin/?switch_hotel_id=<?= $hid ?>" class="ha-btn ha-btn--sm <?= $isSel ? 'ha-btn--primary' : 'ha-btn--soft-blue' ?>">
                            <?= $isSel ? 'Đang chọn' : 'Chọn quản lý' ?>
                        </a>
                        <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= $hid ?>" class="ha-btn ha-btn--sm ha-btn--soft">Hồ sơ</a>
                        <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $hid ?>" class="ha-btn ha-btn--sm ha-btn--soft">Phòng</a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</div>

<script src="<?= BASE_URL ?>assets/js/vendor/chart.umd.min.js"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    if (typeof Chart === 'undefined') return;
    var el = document.getElementById('haDashComboChart');
    if (!el) return;
    var labels   = <?= json_encode($haDash['chart_labels'], JSON_UNESCAPED_UNICODE) ?>;
    var revData  = <?= json_encode($haDash['chart_revenue']) ?>;
    var bkData   = <?= json_encode($haDash['chart_bookings']) ?>;
    new Chart(el, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    type: 'line',
                    label: 'Doanh thu thực thu (₫)',
                    data: revData,
                    yAxisID: 'yRev',
                    borderColor: '#059669',
                    backgroundColor: 'rgba(16, 185, 129, 0.14)',
                    fill: true,
                    tension: 0.35,
                    borderWidth: 2.5,
                    pointRadius: 3.5,
                    pointBackgroundColor: '#059669'
                },
                {
                    type: 'bar',
                    label: 'Số booking',
                    data: bkData,
                    yAxisID: 'yBk',
                    backgroundColor: 'rgba(59, 130, 246, 0.78)',
                    borderRadius: 6,
                    maxBarThickness: 36
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'bottom' },
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            if (ctx.dataset.yAxisID === 'yRev') {
                                return ctx.dataset.label + ': ' + Number(ctx.parsed.y || 0).toLocaleString('vi-VN') + ' ₫';
                            }
                            return ctx.dataset.label + ': ' + (ctx.parsed.y || 0) + ' đơn';
                        }
                    }
                }
            },
            scales: {
                yRev: {
                    type: 'linear',
                    position: 'left',
                    beginAtZero: true,
                    ticks: {
                        callback: function (v) { return Number(v).toLocaleString('vi-VN') + ' đ'; }
                    },
                    grid: { color: '#f1f5f9' }
                },
                yBk: {
                    type: 'linear',
                    position: 'right',
                    beginAtZero: true,
                    ticks: { precision: 0 },
                    grid: { drawOnChartArea: false }
                }
            }
        }
    });
})();
</script>
