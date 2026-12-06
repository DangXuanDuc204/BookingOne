<?php
/**
 * admin/dashboard/index.php
 * [BC159] Thống kê Doanh thu Toàn hệ thống (Nhóm 9 Hình 5.33) + Fix BL-02 (r.period across day/month/year).
 * Dành riêng cho Quản trị viên Tổng (requireAdminStrict).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/dashboard-functions.php';
require_once __DIR__ . '/../../includes/dashboard-revenue-functions.php';
require_once __DIR__ . '/../../includes/dashboard-export-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/vnpay-functions.php';

requireAdminStrict();

$db = (new Database())->getConnection();

// Scalar-safe GET parameter extraction (supports canonical ?scope= and legacy ?mode=)
$rawScope = is_string($_GET['scope'] ?? null)
    ? trim((string)$_GET['scope'])
    : (is_string($_GET['mode'] ?? null) ? trim((string)$_GET['mode']) : 'operational');
$rawGrain = is_string($_GET['grain'] ?? null) ? trim((string)$_GET['grain']) : 'month';
$rawHotel = is_scalar($_GET['hotel_id'] ?? null) ? (int)$_GET['hotel_id'] : 0;
$rawFrom  = is_string($_GET['from_date'] ?? null) ? trim((string)$_GET['from_date']) : '';
$rawTo    = is_string($_GET['to_date'] ?? null) ? trim((string)$_GET['to_date']) : '';
$isCsvExport = (is_string($_GET['export'] ?? null) && strtolower(trim((string)$_GET['export'])) === 'csv');

$activeScope = dashboardNormalizeMode($rawScope, 'operational');
$filters = [
    'scope'     => $activeScope,
    'mode'      => $activeScope,
    'grain'     => in_array($rawGrain, ['day', 'month', 'year'], true) ? $rawGrain : 'month',
    'hotel_id'  => max(0, $rawHotel),
    'from_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFrom) ? $rawFrom : '',
    'to_date'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawTo) ? $rawTo : '',
];

$metrics = getDashboardRevenueMetrics($db, $filters);

if ($isCsvExport) {
    $csvFile = dashboardExportCsv($metrics, $filters);
    if (!is_file($csvFile) || !is_readable($csvFile)) {
        http_response_code(500);
        echo 'Không thể xuất tệp báo cáo CSV.';
        exit;
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="BookingOne_DoanhThu_' . $activeScope . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Length: ' . filesize($csvFile));
    readfile($csvFile);
    @unlink($csvFile);
    exit;
}

$hotelsList  = $db->query('SELECT Ma_Khach_San, Ten_Khach_San FROM KHACHSAN ORDER BY Ma_Khach_San ASC')->fetchAll(PDO::FETCH_ASSOC);
$k           = $metrics['kpis'];
$modeMeta    = dashboardDataModeMeta();
$exportQuery = http_build_query([
    'scope'     => $filters['scope'],
    'grain'     => $filters['grain'],
    'hotel_id'  => $filters['hotel_id'],
    'from_date' => $filters['from_date'],
    'to_date'   => $filters['to_date'],
]);
$opReadiness = getSystemOperationalReadinessSummary($db);

// Exact live 6-scope counts & Net Collected for transparent quick-switcher tabs
$sixScopeSummary = [];
try {
    $sixScopeSummary = getDashboardSixScopeSummary($db, [
        'hotel_id'  => $filters['hotel_id'],
        'from_date' => $filters['from_date'],
        'to_date'   => $filters['to_date'],
    ]);
} catch (Throwable $e) {
    $sixScopeSummary = [];
}

// Multi-dimension breakdowns respecting current 6-scope / hotel / date range (Hình 5.33)
[$scopeWhere, $scopeParams] = dashboardRevenueFilter($filters, 'dp', 'k');
$childPayScope = boBuildPaymentScopeWhere('tt', 'dp', 'k', $activeScope);

$hotelBreakdown    = [];
$partnerBreakdown  = [];
$provinceBreakdown = [];
$gatewayBreakdown  = [];
try {
    $dp2Scope = boBuildBookingScopeWhere('dp2', 'k', $activeScope);
    $tt2Scope = boBuildPaymentScopeWhere('tt', 'dp2', 'k', $activeScope);
    $stHb = $db->prepare("
        SELECT dp.Ma_Khach_San, k.Ten_Khach_San, tt_t.Ten_Tinh_Thanh,
               COUNT(*) AS bookings,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong != 'da_huy'), 0) AS valid_bookings,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS cancelled_bookings,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS booking_value,
               COALESCE((
                   SELECT SUM(tt.So_Tien)
                   FROM THANHTOAN tt
                   JOIN DATPHONG dp2 ON dp2.Ma_Dat_Phong = tt.Ma_Dat_Phong
                   WHERE dp2.Ma_Khach_San = dp.Ma_Khach_San
                     AND tt.Trang_Thai = 'thanh_cong'
                     AND {$dp2Scope}
                     AND {$tt2Scope}
                     " . ($filters['from_date'] !== '' ? " AND DATE(dp2.Ngay_Tao) >= :fd_hb" : "") . "
                     " . ($filters['to_date'] !== '' ? " AND DATE(dp2.Ngay_Tao) <= :td_hb" : "") . "
               ), 0) AS collected_value
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        LEFT JOIN TINH_THANH tt_t ON tt_t.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE {$scopeWhere}
        GROUP BY dp.Ma_Khach_San, k.Ten_Khach_San, tt_t.Ten_Tinh_Thanh
        ORDER BY bookings DESC, booking_value DESC
        LIMIT 15
    ");
    $hbParams = $scopeParams;
    if ($filters['from_date'] !== '') $hbParams[':fd_hb'] = $filters['from_date'];
    if ($filters['to_date'] !== '')   $hbParams[':td_hb'] = $filters['to_date'];
    $stHb->execute($hbParams);
    $hotelBreakdown = $stHb->fetchAll(PDO::FETCH_ASSOC);

    // [BC172 / AI-P1-02] Separate per-hotel DATPHONG_DICHVU sum within identical scope
    $hotelSvcMap = [];
    $stHbSvc = $db->prepare("
        SELECT dp.Ma_Khach_San,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS service_value
        FROM DATPHONG_DICHVU dpdv
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE {$scopeWhere}
        GROUP BY dp.Ma_Khach_San
    ");
    $stHbSvc->execute($scopeParams);
    foreach ($stHbSvc->fetchAll(PDO::FETCH_ASSOC) as $_hsRow) {
        $hotelSvcMap[(int)$_hsRow['Ma_Khach_San']] = round((float)$_hsRow['service_value'], 2);
    }
    foreach ($hotelBreakdown as &$_hbItem) {
        $_svcVal = $hotelSvcMap[(int)$_hbItem['Ma_Khach_San']] ?? 0.0;
        $_hbItem['service_value'] = $_svcVal;
        $_hbItem['room_value']    = round(max(0.0, (float)$_hbItem['booking_value'] - $_svcVal), 2);
    }
    unset($_hbItem);

    $stPb = $db->prepare("
        SELECT COALESCE(d.Ma_Doi_Tac, 0) AS Ma_Doi_Tac,
               COALESCE(d.Ten_Doi_Tac, 'Chưa gắn hồ sơ đối tác (Khách sạn mẫu/tham khảo)') AS Ten_Doi_Tac,
               COUNT(DISTINCT dp.Ma_Khach_San) AS hotels_cnt,
               COUNT(*) AS bookings,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS cancelled_cnt,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS booking_value
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE {$scopeWhere}
        GROUP BY COALESCE(d.Ma_Doi_Tac, 0), COALESCE(d.Ten_Doi_Tac, 'Chưa gắn hồ sơ đối tác (Khách sạn mẫu/tham khảo)')
        ORDER BY booking_value DESC
    ");
    $stPb->execute($scopeParams);
    $partnerBreakdown = $stPb->fetchAll(PDO::FETCH_ASSOC);

    $stPr = $db->prepare("
        SELECT COALESCE(t.Ten_Tinh_Thanh, 'Chưa phân loại') AS Ten_Tinh_Thanh,
               COUNT(DISTINCT dp.Ma_Khach_San) AS hotels_cnt,
               COUNT(*) AS bookings,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS cancelled_cnt,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS booking_value
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        LEFT JOIN TINH_THANH t ON t.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE {$scopeWhere}
        GROUP BY COALESCE(t.Ten_Tinh_Thanh, 'Chưa phân loại')
        ORDER BY booking_value DESC
        LIMIT 15
    ");
    $stPr->execute($scopeParams);
    $provinceBreakdown = $stPr->fetchAll(PDO::FETCH_ASSOC);

    $stGw = $db->prepare("
        SELECT tt.Cong_Thanh_Toan,
               COUNT(*) AS tx_cnt,
               COALESCE(SUM(tt.So_Tien), 0) AS collected_sum
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE tt.Trang_Thai = 'thanh_cong'
          AND {$scopeWhere}
          AND {$childPayScope}
        GROUP BY tt.Cong_Thanh_Toan
        ORDER BY collected_sum DESC
    ");
    $stGw->execute($scopeParams);
    $gatewayBreakdown = $stGw->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // keep safe empty arrays
}

// [BC173 / WR-ADM-016] Monthly new partners (DOITAC) & partner onboarding applications (YEU_CAU_HOP_TAC) — read-only 12-month series
$partnerMonthlySeries = [];
$partnerGrowthTotals  = [
    'partners_total'       => 0,
    'partners_12m'         => 0,
    'partners_this_month'  => 0,
    'apps_total'           => 0,
    'apps_12m'             => 0,
    'apps_this_month'      => 0,
];
try {
    $pmBuckets = [];
    for ($mi = 11; $mi >= 0; $mi--) {
        $mTs = strtotime(date('Y-m-01') . " -{$mi} months");
        $mKey = date('Y-m', $mTs);
        $pmBuckets[$mKey] = [
            'month'        => $mKey,
            'label'        => date('m/Y', $mTs),
            'new_partners' => 0,
            'new_apps'     => 0,
            'approved_apps'=> 0,
        ];
    }
    $pmFrom = date('Y-m-01', strtotime('-11 months'));
    $curYm  = date('Y-m');

    $partnerGrowthTotals['partners_total'] = (int)$db->query('SELECT COUNT(*) FROM DOITAC')->fetchColumn();
    $stPmDt = $db->prepare("
        SELECT DATE_FORMAT(Ngay_Tao, '%Y-%m') AS ym, COUNT(*) AS cnt
        FROM DOITAC
        WHERE Ngay_Tao IS NOT NULL AND DATE(Ngay_Tao) >= :f
        GROUP BY ym
    ");
    $stPmDt->execute([':f' => $pmFrom]);
    foreach ($stPmDt->fetchAll(PDO::FETCH_ASSOC) as $dtRow) {
        $ym = (string)$dtRow['ym'];
        $cnt = (int)$dtRow['cnt'];
        if (isset($pmBuckets[$ym])) {
            $pmBuckets[$ym]['new_partners'] = $cnt;
            $partnerGrowthTotals['partners_12m'] += $cnt;
        }
        if ($ym === $curYm) {
            $partnerGrowthTotals['partners_this_month'] = $cnt;
        }
    }

    $partnerGrowthTotals['apps_total'] = (int)$db->query('SELECT COUNT(*) FROM YEU_CAU_HOP_TAC')->fetchColumn();
    $stPmYc = $db->prepare("
        SELECT DATE_FORMAT(Ngay_Tao, '%Y-%m') AS ym,
               COUNT(*) AS cnt,
               SUM(CASE WHEN Trang_Thai = 'da_duyet' THEN 1 ELSE 0 END) AS app_ok
        FROM YEU_CAU_HOP_TAC
        WHERE Ngay_Tao IS NOT NULL AND DATE(Ngay_Tao) >= :f
        GROUP BY ym
    ");
    $stPmYc->execute([':f' => $pmFrom]);
    foreach ($stPmYc->fetchAll(PDO::FETCH_ASSOC) as $ycRow) {
        $ym = (string)$ycRow['ym'];
        $cnt = (int)$ycRow['cnt'];
        if (isset($pmBuckets[$ym])) {
            $pmBuckets[$ym]['new_apps']      = $cnt;
            $pmBuckets[$ym]['approved_apps'] = (int)($ycRow['app_ok'] ?? 0);
            $partnerGrowthTotals['apps_12m'] += $cnt;
        }
        if ($ym === $curYm) {
            $partnerGrowthTotals['apps_this_month'] = $cnt;
        }
    }
    $partnerMonthlySeries = array_values($pmBuckets);
} catch (Throwable $e) {
    $partnerMonthlySeries = [];
}

$sysStats = $db->query("
    SELECT
        (SELECT COUNT(*) FROM KHACHSAN) AS ks_total,
        (SELECT COUNT(*) FROM KHACHSAN WHERE COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai IN ('active','reference')) AS ks_public,
        (SELECT COUNT(*) FROM LOAI_PHONG WHERE Trang_Thai='active') AS lp_total,
        (SELECT COALESCE(SUM(So_Phong_Con_Trong),0) FROM PHONG_TON WHERE Dung_Ban=0) AS pt_avail,
        (SELECT COUNT(*) FROM NGUOIDUNG WHERE Vai_Tro='customer') AS cust_total,
        (SELECT COALESCE(SUM(tt.So_Tien),0)
         FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong=tt.Ma_Dat_Phong
         WHERE tt.Trang_Thai='thanh_cong' AND dp.Trang_Thai_Thanh_Toan='dat_coc'
           AND COALESCE(dp.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh'
           AND COALESCE(tt.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh'
        ) AS prod_deposits,
        (SELECT COUNT(*) FROM HOP_DONG_DOI_TAC WHERE Trang_Thai_Hop_Dong='da_xac_minh') AS verified_contracts
")->fetch(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Thống kê doanh thu toàn hệ thống – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';

$fmtMoney = static fn($v): string => function_exists('admFormatMoney') ? admFormatMoney($v) : formatPrice((float)$v);
$fmtNum   = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtPeriod = static function (string $p, string $grain): string {
    if ($grain === 'day' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $p, $m)) {
        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }
    if ($grain === 'month' && preg_match('/^(\d{4})-(\d{2})$/', $p, $m)) {
        return $m[2] . '/' . $m[1];
    }
    if ($grain === 'year' && preg_match('/^\d{4}$/', $p)) {
        return 'Năm ' . $p;
    }
    return $p;
};
$grainLabelVi = $filters['grain'] === 'day' ? 'ngày' : ($filters['grain'] === 'year' ? 'năm' : 'tháng');
$totalBookingsK = (int)$k['bookings'];
$validBookingsK = max(0, $totalBookingsK - (int)$k['cancelled_count']);
$successRatePct = $totalBookingsK > 0 ? round(($validBookingsK / $totalBookingsK) * 100, 1) : 0.0;
$cancelRatePct  = $totalBookingsK > 0 ? round(((int)$k['cancelled_count'] / $totalBookingsK) * 100, 1) : 0.0;

$opStageLabelMap = [
    'STAGE_1_INTERNAL_DEMO'    => 'Giai đoạn 1 — Vận hành kiểm thử nội bộ',
    'STAGE_2_SANDBOX_VERIFIED' => 'Giai đoạn 2 — Đã xác minh môi trường thử nghiệm',
    'STAGE_3_PARTNER_PILOT'    => 'Giai đoạn 3 — Thí điểm đối tác có hợp đồng',
    'STAGE_4_LIVE_COMMERCIAL'  => 'Giai đoạn 4 — Thương mại thực tế (LIVE)',
];
$curStageCode = (string)($opReadiness['current_stage'] ?? '');
$curStageVi   = $opStageLabelMap[$curStageCode] ?? 'Chế độ thử nghiệm nội bộ (Chưa mở thương mại)';
?>

<div class="ha-page">
    <!-- ═══ HEADER THỐNG KÊ DOANH THU (Nhóm 9 Hình 5.33) ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-chart-line"></i> BÁO CÁO &amp; THỐNG KÊ TÀI CHÍNH · TOÀN HỆ THỐNG</span>
            <h1>Thống kê Doanh thu Toàn hệ thống</h1>
            <p>
                Phân tách minh bạch 6 phạm vi dữ liệu chuẩn: <strong>Vận hành hiện tại</strong>, <strong>Nội bộ đồ án</strong>, <strong>Lịch sử mẫu</strong>, <strong>Sandbox VNPAY</strong>, <strong>Thương mại xác minh</strong> và <strong>Toàn bộ dữ liệu</strong> · Hỗ trợ xuất Excel, PDF &amp; CSV đồng nhất theo phạm vi.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a class="ha-btn ha-btn--outline ha-btn--sm" href="<?= BASE_URL ?>admin/dashboard/export-excel.php?<?= e($exportQuery) ?>">
                <i class="fa-solid fa-file-excel"></i> Xuất Excel
            </a>
            <a class="ha-btn ha-btn--outline ha-btn--sm" target="_blank" href="<?= BASE_URL ?>admin/dashboard/export-pdf.php?<?= e($exportQuery) ?>">
                <i class="fa-solid fa-file-pdf"></i> Xuất PDF
            </a>
            <a class="ha-btn ha-btn--outline ha-btn--sm" href="<?= BASE_URL ?>admin/dashboard/?<?= e($exportQuery) ?>&amp;export=csv">
                <i class="fa-solid fa-file-csv"></i> Xuất CSV
            </a>
            <a href="<?= BASE_URL ?>admin/dashboard/phan-loai-du-lieu.php" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-tags"></i> Phân loại dữ liệu
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ CHUYỂN NHANH 6 PHẠM VI DỮ LIỆU MINH BẠCH (BC163) ═══ -->
    <div class="ha-pill-tabs" role="tablist" aria-label="Phạm vi dữ liệu báo cáo tài chính">
        <?php foreach ($modeMeta as $mKey => $mInfo):
            $mQuery = http_build_query([
                'scope'     => $mKey,
                'grain'     => $filters['grain'],
                'hotel_id'  => $filters['hotel_id'],
                'from_date' => $filters['from_date'],
                'to_date'   => $filters['to_date'],
            ]);
            $isActMode = ($activeScope === $mKey);
            $scRow     = $sixScopeSummary[$mKey] ?? ['bookings' => 0, 'net_collected' => 0.0];
        ?>
        <a href="<?= BASE_URL ?>admin/dashboard/?<?= e($mQuery) ?>" class="ha-pill-tab <?= $isActMode ? 'is-active' : '' ?>" title="<?= e($mInfo['note']) ?>">
            <span><?= e($mInfo['short']) ?></span>
            <span class="ha-badge <?= $isActMode ? 'ha-badge--blue' : 'ha-badge--slate' ?>"><?= $fmtNum($scRow['bookings'] ?? 0) ?> đơn</span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- ═══ BỘ LỌC BÁO CÁO (Không lặp dropdown Phạm vi dữ liệu — đã chọn ở thanh tab phía trên) ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/dashboard/" class="adm-filter-bar adm-filter-bar--4">
            <input type="hidden" name="scope" value="<?= e($activeScope) ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="dashHotel">Phạm vi khách sạn</label>
                <select id="dashHotel" name="hotel_id" class="ha-select">
                    <option value="0">Toàn hệ thống (<?= count($hotelsList) ?> KS)</option>
                    <?php foreach ($hotelsList as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$h['Ten_Khach_San'], 0, 42, '...', 'UTF-8')) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dashGrain">Nhóm thời gian</label>
                <select id="dashGrain" name="grain" class="ha-select">
                    <option value="day" <?= $filters['grain'] === 'day' ? 'selected' : '' ?>>Theo ngày</option>
                    <option value="month" <?= $filters['grain'] === 'month' ? 'selected' : '' ?>>Theo tháng</option>
                    <option value="year" <?= $filters['grain'] === 'year' ? 'selected' : '' ?>>Theo năm</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dashFrom">Từ ngày tạo đơn</label>
                <input id="dashFrom" type="date" name="from_date" value="<?= e($filters['from_date']) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dashTo">Đến ngày tạo đơn</label>
                <input id="dashTo" type="date" name="to_date" value="<?= e($filters['to_date']) ?>" class="ha-input">
            </div>
            <div class="adm-filter-actions" style="grid-column:1 / -1;justify-content:flex-end">
                <a href="<?= BASE_URL ?>admin/dashboard/" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-filter"></i> Áp dụng bộ lọc</button>
            </div>
        </form>

        <div class="ha-alert ha-alert--info" style="margin-top:12px">
            <i class="fa-solid fa-circle-info" style="margin-top:2px"></i>
            <div>
                <strong><?= e($metrics['scope_meta']['label']) ?>:</strong> <?= e($metrics['scope_meta']['note']) ?>
                <?php if ($activeScope === 'commercial_verified'): ?>
                    Hệ thống hiện giữ chế độ thanh toán thật ở trạng thái tắt nên doanh thu thương mại xác minh là <strong>0 ₫</strong>.
                <?php elseif ($activeScope === 'operational'): ?>
                    <br>Phân tách nguồn thực thu trong phạm vi vận hành hiện tại (<strong><?= $fmtMoney($k['net_collected']) ?></strong>):
                    Thương mại xác minh <strong><?= $fmtMoney($k['commercial_paid_value'] ?? 0) ?></strong> ·
                    Sandbox VNPAY <strong><?= $fmtMoney($k['sandbox_paid_value'] ?? 0) ?></strong> (<?= (int)($k['sandbox_paid_count'] ?? 0) ?> GD) ·
                    Nội bộ đồ án <strong><?= $fmtMoney($k['internal_paid_value'] ?? 0) ?></strong> (<?= (int)($k['internal_paid_count'] ?? 0) ?> GD).
                <?php elseif ($activeScope === 'historical_demo'): ?>
                    <br>Kho lưu trữ lịch sử mẫu đã tách khỏi vận hành hiện tại (116 đơn trên 46 khách sạn mẫu ẩn · Thực thu mẫu <strong><?= $fmtMoney($k['net_collected']) ?></strong>; cộng với đơn nội bộ tháng 05/2026 trên KS công khai = 321.400.000 ₫ theo nhóm lịch sử cũ).
                <?php elseif ($activeScope === 'all'): ?>
                    <br>Đối chiếu tổng thể: Thương mại xác minh <strong><?= $fmtMoney($k['commercial_paid_value'] ?? 0) ?></strong> ·
                    Sandbox VNPAY <strong><?= $fmtMoney($k['sandbox_paid_value'] ?? 0) ?></strong> ·
                    Nội bộ đồ án <strong><?= $fmtMoney($k['internal_paid_value'] ?? 0) ?></strong> ·
                    Lịch sử mẫu <strong><?= $fmtMoney($k['historical_demo_paid_value'] ?? 0) ?></strong>.
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($k['unverified_refund_count'])): ?>
        <div id="refundReconcileAlert" class="ha-alert ha-alert--warn" style="margin-top:10px">
            <i class="fa-solid fa-triangle-exclamation" style="margin-top:2px"></i>
            <div>
                <strong>Cảnh báo đối soát hoàn tiền lịch sử:</strong>
                Phát hiện <strong><?= (int)$k['unverified_refund_count'] ?></strong> giao dịch thanh toán mang trạng thái hoàn tiền lịch sử
                (tổng giá trị: <strong><?= $fmtMoney($k['unverified_refund_value']) ?></strong>) nhưng chưa có chứng từ chi hoàn xác nhận trong sổ hoàn tiền.
                Hệ thống giữ nguyên dữ liệu lịch sử gốc, <strong>không tự tạo bản ghi hoàn tiền giả</strong> và không trừ khoản chưa có chứng từ này vào Tiền đã hoàn thực tế hay Doanh thu Thương mại xác minh.
            </div>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ TỔNG QUAN KINH DOANH: 4 CHỈ TIÊU TÀI CHÍNH CỐT LÕI (THẺ TRẮNG TRUNG TÍNH) ═══ -->
    <?php
    $validGmvTotal = (float)($k['valid_booking_value'] ?? 0);
    $validRoomRev  = (float)($k['valid_room_revenue'] ?? $validGmvTotal);
    $validSvcRev   = (float)($k['valid_service_revenue'] ?? 0);
    $roomSharePct  = $validGmvTotal > 0 ? round(($validRoomRev / $validGmvTotal) * 100, 1) : 0.0;
    $svcSharePct   = $validGmvTotal > 0 ? round(($validSvcRev / $validGmvTotal) * 100, 1) : 0.0;
    $hasOverdueRec = ((float)($k['overdue_receivable'] ?? 0) > 0);
    ?>
    <section class="adm-stat-strip-4" aria-label="Chỉ tiêu tài chính cốt lõi">
        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Giá trị đơn hợp lệ (GMV)</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-file-invoice-dollar"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:21px"><?= $fmtMoney($validGmvTotal) ?></div>
            <div class="adm-stat-sub">
                Phòng: <strong><?= $fmtMoney($validRoomRev) ?></strong> (<?= $roomSharePct ?>%) ·
                Dịch vụ: <strong><?= $fmtMoney($validSvcRev) ?></strong> (<?= $svcSharePct ?>%)
            </div>
            <div class="adm-stat-sub" style="margin-top:2px">Tổng gồm đơn hủy: <?= $fmtMoney($k['booking_value']) ?></div>
        </div>

        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Thực thu thuần</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-sack-dollar"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:21px"><?= $fmtMoney($k['net_collected']) ?></div>
            <div class="adm-stat-sub">
                Thu thực tế: <strong><?= $fmtMoney($k['collected']) ?></strong> (<?= $fmtNum($k['paid_count']) ?> GD) ·
                Đã hoàn: <strong><?= $fmtMoney($k['refunded']) ?></strong> (<?= $fmtNum($k['refunded_count']) ?>)
            </div>
            <div class="adm-stat-sub" style="margin-top:2px">
                Thương mại xác minh: <strong><?= $fmtMoney($k['commercial_paid_value'] ?? 0) ?></strong>
            </div>
        </div>

        <div class="adm-stat-card<?= $hasOverdueRec ? ' ha-kpi-accent--alert' : '' ?>">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Công nợ còn phải thu</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-hourglass-half"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:21px"><?= $fmtMoney($k['pending_receivable'] ?? 0) ?></div>
            <div class="adm-stat-sub">
                Trong hạn: <strong><?= $fmtMoney($k['active_receivable'] ?? 0) ?></strong> (<?= (int)($k['active_receivable_count'] ?? 0) ?>) ·
                Quá hạn: <strong style="color:<?= $hasOverdueRec ? '#B91C1C' : '#0F172A' ?>"><?= $fmtMoney($k['overdue_receivable'] ?? 0) ?></strong> (<?= (int)($k['overdue_receivable_count'] ?? 0) ?>)
            </div>
            <div class="adm-stat-sub" style="margin-top:2px">
                Hoa hồng DK / GN: <?= $fmtMoney($k['expected_commission']) ?> / <?= $fmtMoney($k['recognized_commission']) ?>
            </div>
        </div>

        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Tổng đơn &amp; Tỷ lệ hoàn tất</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-calendar-check"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:21px"><?= $fmtNum($k['bookings']) ?> đơn</div>
            <div class="adm-stat-sub">
                Hợp lệ: <strong><?= $fmtNum($validBookingsK) ?></strong> (<?= $successRatePct ?>%) ·
                Hủy: <strong style="color:<?= $cancelRatePct >= 50 ? '#B91C1C' : '#475569' ?>"><?= $fmtNum($k['cancelled_count']) ?></strong> (<?= $cancelRatePct ?>%)
            </div>
            <div class="adm-stat-sub" style="margin-top:2px">
                Đơn có dịch vụ đi kèm: <?= $fmtNum($k['service_bookings_count'] ?? 0) ?> (<?= $fmtNum($k['service_items_count'] ?? 0) ?> lượt)
            </div>
        </div>
    </section>

    <!-- Dải phân tách trung thực Thương mại thật vs Sandbox vs Học thuật/Nội bộ -->
    <div class="adm-scope-banner" aria-label="Phân tách nguồn thực thu trung thực">
        <span>
            <i class="fa-solid fa-scale-balanced" style="color:#0064D2;margin-right:6px"></i>
            <strong>Đối chiếu minh bạch:</strong>
            Thương mại xác minh <strong><?= $fmtMoney($k['commercial_paid_value'] ?? 0) ?></strong> ·
            Sandbox VNPAY <strong><?= $fmtMoney($k['sandbox_paid_value'] ?? 0) ?></strong> ·
            Dữ liệu nội bộ/học thuật <strong><?= $fmtMoney($k['internal_paid_value'] ?? 0) ?></strong>
            <?php if ($activeScope === 'all' || $activeScope === 'historical_demo'): ?>
            · Lịch sử mẫu <strong><?= $fmtMoney($k['historical_demo_paid_value'] ?? 0) ?></strong>
            <?php endif; ?>
        </span>
        <span style="font-size:12px;color:#64748b">
            Phòng trước VAT: <?= $fmtMoney($k['valid_room_subtotal'] ?? 0) ?><?= ((float)($k['all_service_revenue'] ?? 0) > $validSvcRev) ? (' · DV trên đơn hủy: ' . $fmtMoney((float)$k['all_service_revenue'] - $validSvcRev)) : '' ?>
        </span>
    </div>

    <!-- ═══ BIỂU ĐỒ CHART.JS (BL-02 FIXED: r.period formatted across day/month/year) ═══ -->
    <?php if ($totalBookingsK === 0 && empty($metrics['series'])): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Không có dữ liệu giao dịch trong phạm vi đã chọn', 'Phạm vi "' . $metrics['scope_meta']['label'] . '" hiện có 0 đơn đặt phòng phù hợp bộ lọc. Chuyển sang phạm vi "Vận hành hiện tại", "Sandbox VNPAY" hoặc "Toàn bộ dữ liệu" để đối chiếu.', 'fa-chart-simple', 'Xem phạm vi Vận hành hiện tại', BASE_URL . 'admin/dashboard/?scope=operational')
            : '<div class="ha-empty"><p>Không có dữ liệu đơn đặt phòng hoặc doanh thu trong khoảng lọc đã chọn.</p></div>' ?>
    </section>
    <?php else: ?>
    <section class="ha-grid-2">
        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Đơn đặt phòng theo <?= e($grainLabelVi) ?></h2>
                    <p class="ha-card-sub">Nhóm dữ liệu trực tiếp theo kỳ <strong><?= e($grainLabelVi) ?></strong></p>
                </div>
                <span class="ha-badge ha-badge--blue"><?= count($metrics['series']) ?> kỳ</span>
            </div>
            <div style="position:relative;height:270px"><canvas id="chartBookingsDate"></canvas></div>
        </div>
        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Giá trị đơn, Tiền thu &amp; Tiền thu thuần theo <?= e($grainLabelVi) ?></h2>
                    <p class="ha-card-sub">Đơn vị: VNĐ (đồng bộ trục thời gian theo kỳ <?= e($grainLabelVi) ?>)</p>
                </div>
                <span class="ha-badge ha-badge--green"><?= e($metrics['mode_meta']['short']) ?></span>
            </div>
            <div style="position:relative;height:270px"><canvas id="chartRevenueMonth"></canvas></div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ═══ BÁO CÁO CHI TIẾT ĐA CHIỀU (Nhóm 9 Hình 5.33: Theo kỳ / Khách sạn / Đối tác / Tỉnh thành / Cổng TT) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-table-list"></i> BÁO CÁO CHI TIẾT HỆ THỐNG</span>
                <h2 class="ha-card-title">Tổng hợp doanh thu theo Kỳ, Khách sạn, Đối tác, Tỉnh/Thành &amp; Cổng thanh toán</h2>
            </div>
            <div class="ha-tabs" role="tablist">
                <button type="button" class="ha-tab-btn is-active" data-adm-tab="period" data-adm-tab-group="revReport">Theo kỳ (<?= count($metrics['series']) ?>)</button>
                <button type="button" class="ha-tab-btn" data-adm-tab="hotels" data-adm-tab-group="revReport">Khách sạn (<?= count($hotelBreakdown) ?>)</button>
                <button type="button" class="ha-tab-btn" data-adm-tab="partners" data-adm-tab-group="revReport">Đối tác (<?= count($partnerBreakdown) ?>)</button>
                <button type="button" class="ha-tab-btn" data-adm-tab="provinces" data-adm-tab-group="revReport">Tỉnh/Thành (<?= count($provinceBreakdown) ?>)</button>
                <button type="button" class="ha-tab-btn" data-adm-tab="gateways" data-adm-tab-group="revReport">Cổng TT (<?= count($gatewayBreakdown) ?>)</button>
            </div>
        </div>

        <!-- Tab 1: Theo kỳ -->
        <div data-adm-pane="period" data-adm-tab-group="revReport">
            <?php if (empty($metrics['series'])): ?>
                <?= function_exists('admRenderEmptyState')
                    ? admRenderEmptyState('Chưa có kỳ thống kê nào', 'Không có bản ghi đặt phòng hoặc thanh toán trong chế độ dữ liệu này.', 'fa-calendar-xmark')
                    : '<p class="ha-card-sub">Không có dữ liệu kỳ thống kê.</p>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Kỳ (<?= e(ucfirst($grainLabelVi)) ?>)</th>
                            <th style="text-align:right">Số đơn</th>
                            <th style="text-align:right">Tổng giá trị đơn</th>
                            <th style="text-align:right">Tiền thu thực tế</th>
                            <th style="text-align:right">Tiền đã hoàn</th>
                            <th style="text-align:right">Tiền thu thuần</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($metrics['series'] as $sr): ?>
                        <tr>
                            <td class="adm-nowrap"><strong><?= e($fmtPeriod((string)$sr['period'], $filters['grain'])) ?></strong></td>
                            <td style="text-align:right"><?= $fmtNum($sr['bookings']) ?></td>
                            <td style="text-align:right"><?= $fmtMoney($sr['booking_value']) ?></td>
                            <td style="text-align:right;color:#0284c7;font-weight:700"><?= $fmtMoney($sr['collected']) ?></td>
                            <td style="text-align:right;color:#dc2626"><?= $fmtMoney($sr['refunded']) ?></td>
                            <td style="text-align:right;color:#15803d;font-weight:800"><?= $fmtMoney($sr['net_collected']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Tab 2: Theo Khách sạn -->
        <div data-adm-pane="hotels" data-adm-tab-group="revReport" style="display:none">
            <?php if (empty($hotelBreakdown)): ?>
                <?= function_exists('admRenderEmptyState')
                    ? admRenderEmptyState('Không có dữ liệu theo khách sạn', 'Không phát sinh đơn đặt phòng theo bộ lọc đang chọn.', 'fa-hotel')
                    : '<p class="ha-card-sub">Không có dữ liệu.</p>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Khách sạn</th>
                            <th>Tỉnh/Thành</th>
                            <th style="text-align:right">Tổng đơn</th>
                            <th style="text-align:right">Hợp lệ / Hủy</th>
                            <th style="text-align:right">Doanh thu phòng</th>
                            <th style="text-align:right">Doanh thu dịch vụ</th>
                            <th style="text-align:right">Giá trị đơn</th>
                            <th style="text-align:right">Tiền đã thu</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($hotelBreakdown as $hb): ?>
                        <tr>
                            <td>
                                <a href="<?= BASE_URL ?>admin/dashboard/?<?= e(http_build_query(['scope' => $activeScope, 'grain' => $filters['grain'], 'hotel_id' => (int)$hb['Ma_Khach_San'], 'from_date' => $filters['from_date'], 'to_date' => $filters['to_date']])) ?>" style="font-weight:700;color:#0f172a;text-decoration:none">
                                    #<?= (int)$hb['Ma_Khach_San'] ?> · <?= e((string)$hb['Ten_Khach_San']) ?>
                                </a>
                            </td>
                            <td><?= e((string)($hb['Ten_Tinh_Thanh'] ?? '—')) ?></td>
                            <td style="text-align:right"><strong><?= $fmtNum($hb['bookings']) ?></strong></td>
                            <td style="text-align:right">
                                <span class="ha-badge ha-badge--green"><?= (int)$hb['valid_bookings'] ?></span>
                                <span class="ha-badge ha-badge--red"><?= (int)$hb['cancelled_bookings'] ?></span>
                            </td>
                            <td style="text-align:right"><?= $fmtMoney($hb['room_value'] ?? $hb['booking_value']) ?></td>
                            <td style="text-align:right;color:#0284c7;font-weight:700"><?= $fmtMoney($hb['service_value'] ?? 0) ?></td>
                            <td style="text-align:right"><?= $fmtMoney($hb['booking_value']) ?></td>
                            <td style="text-align:right;color:#15803d;font-weight:800"><?= $fmtMoney($hb['collected_value']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Tab 3: Theo Đối tác -->
        <div data-adm-pane="partners" data-adm-tab-group="revReport" style="display:none">
            <?php if (empty($partnerBreakdown)): ?>
                <?= function_exists('admRenderEmptyState')
                    ? admRenderEmptyState('Không có dữ liệu theo đối tác', 'Không phát sinh đơn đặt phòng trong phạm vi đã chọn.', 'fa-handshake')
                    : '<p class="ha-card-sub">Không có dữ liệu.</p>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Đối tác</th>
                            <th style="text-align:right">Số KS phát sinh</th>
                            <th style="text-align:right">Tổng đơn</th>
                            <th style="text-align:right">Đơn hủy</th>
                            <th style="text-align:right">Tổng giá trị đơn</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($partnerBreakdown as $pb): ?>
                        <tr>
                            <td>
                                <strong><?= (int)$pb['Ma_Doi_Tac'] > 0 ? ('#' . (int)$pb['Ma_Doi_Tac'] . ' · ') : '' ?><?= e((string)$pb['Ten_Doi_Tac']) ?></strong>
                            </td>
                            <td style="text-align:right"><?= $fmtNum($pb['hotels_cnt']) ?></td>
                            <td style="text-align:right"><strong><?= $fmtNum($pb['bookings']) ?></strong></td>
                            <td style="text-align:right;color:#dc2626"><?= $fmtNum($pb['cancelled_cnt']) ?></td>
                            <td style="text-align:right;font-weight:800"><?= $fmtMoney($pb['booking_value']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Tab 4: Theo Tỉnh/Thành -->
        <div data-adm-pane="provinces" data-adm-tab-group="revReport" style="display:none">
            <?php if (empty($provinceBreakdown)): ?>
                <?= function_exists('admRenderEmptyState')
                    ? admRenderEmptyState('Không có dữ liệu theo tỉnh/thành', 'Không phát sinh đơn đặt phòng trong phạm vi đã chọn.', 'fa-map-location-dot')
                    : '<p class="ha-card-sub">Không có dữ liệu.</p>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Tỉnh / Thành phố</th>
                            <th style="text-align:right">Số KS có đơn</th>
                            <th style="text-align:right">Tổng đơn</th>
                            <th style="text-align:right">Đơn hủy</th>
                            <th style="text-align:right">Tổng giá trị đơn</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($provinceBreakdown as $pr): ?>
                        <tr>
                            <td><strong><?= e((string)$pr['Ten_Tinh_Thanh']) ?></strong></td>
                            <td style="text-align:right"><?= $fmtNum($pr['hotels_cnt']) ?></td>
                            <td style="text-align:right"><strong><?= $fmtNum($pr['bookings']) ?></strong></td>
                            <td style="text-align:right;color:#dc2626"><?= $fmtNum($pr['cancelled_cnt']) ?></td>
                            <td style="text-align:right;font-weight:800"><?= $fmtMoney($pr['booking_value']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Tab 5: Theo Cổng thanh toán -->
        <div data-adm-pane="gateways" data-adm-tab-group="revReport" style="display:none">
            <?php if (empty($gatewayBreakdown)): ?>
                <?= function_exists('admRenderEmptyState')
                    ? admRenderEmptyState('Chưa có giao dịch thanh toán thành công', 'Không có giao dịch thu tiền trong chế độ dữ liệu đang chọn.', 'fa-credit-card')
                    : '<p class="ha-card-sub">Không có dữ liệu.</p>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Cổng / Phương thức thanh toán</th>
                            <th style="text-align:right">Số giao dịch thành công</th>
                            <th style="text-align:right">Tổng tiền đã thu</th>
                            <th style="text-align:right">Tỷ trọng</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $gwTotal = 0.0;
                        foreach ($gatewayBreakdown as $gItem) {
                            $gwTotal += (float)$gItem['collected_sum'];
                        }
                        foreach ($gatewayBreakdown as $gw):
                            $gwLbl = function_exists('admGetPaymentGatewayLabel')
                                ? admGetPaymentGatewayLabel((string)$gw['Cong_Thanh_Toan'])
                                : (string)$gw['Cong_Thanh_Toan'];
                            $gwPct = $gwTotal > 0 ? round(((float)$gw['collected_sum'] / $gwTotal) * 100, 1) : 0.0;
                        ?>
                        <tr>
                            <td><strong><?= e($gwLbl) ?></strong></td>
                            <td style="text-align:right"><?= $fmtNum($gw['tx_cnt']) ?></td>
                            <td style="text-align:right;color:#15803d;font-weight:800"><?= $fmtMoney($gw['collected_sum']) ?></td>
                            <td style="text-align:right"><span class="ha-badge ha-badge--blue"><?= $gwPct ?>%</span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ═══ TĂNG TRƯỞNG ĐỐI TÁC & QUY MÔ KHÁCH SẠN ═══ -->
    <section class="ha-card" id="admPartnerGrowthCard">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-handshake"></i> ĐỐI TÁC &amp; KHÁCH SẠN</span>
                <h2 class="ha-card-title">Đối tác mới theo tháng &amp; Quy mô danh mục lưu trú</h2>
                <p class="ha-card-sub">Thống kê thực tế từ hồ sơ đối tác và đăng ký hợp tác trong 12 tháng gần nhất cùng trạng thái danh mục toàn hệ thống.</p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge ha-badge--slate">KS công khai: <?= $fmtNum($sysStats['ks_public'] ?? 0) ?> / <?= $fmtNum($sysStats['ks_total'] ?? 0) ?></span>
                <span class="ha-badge ha-badge--slate">Đối tác mới (12T): <?= $fmtNum($partnerGrowthTotals['partners_12m']) ?> / <?= $fmtNum($partnerGrowthTotals['partners_total']) ?></span>
                <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-gauge-high"></i> <?= e($curStageVi) ?></span>
            </div>
        </div>

        <div class="ha-grid-2" style="align-items:start;margin-bottom:16px">
            <div style="position:relative;height:260px">
                <canvas id="chartNewPartnersMonth"></canvas>
            </div>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Tháng</th>
                            <th class="adm-money">Hồ sơ đăng ký</th>
                            <th class="adm-money">Đã duyệt</th>
                            <th class="adm-money">Đối tác mới</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_reverse($partnerMonthlySeries) as $pmRow): ?>
                        <tr>
                            <td class="adm-nowrap"><strong><?= e((string)$pmRow['label']) ?></strong></td>
                            <td class="adm-money"><?= $fmtNum($pmRow['new_apps']) ?></td>
                            <td class="adm-money"><?= $fmtNum($pmRow['approved_apps']) ?></td>
                            <td class="adm-money" style="color:#0064D2"><?= $fmtNum($pmRow['new_partners']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="adm-scope-banner" style="margin-bottom:12px">
            <span>
                <strong>Quy mô vận hành:</strong>
                <?= $fmtNum($sysStats['lp_total'] ?? 0) ?> hạng phòng đang mở ·
                <?= $fmtNum($sysStats['pt_avail'] ?? 0) ?> đêm tồn phòng mở bán ·
                <?= $fmtNum($sysStats['cust_total'] ?? 0) ?> tài khoản khách hàng ·
                Tiền cọc xác minh: <strong><?= $fmtMoney($sysStats['prod_deposits'] ?? 0) ?></strong> ·
                Hợp đồng xác minh: <strong><?= $fmtNum($sysStats['verified_contracts'] ?? 0) ?></strong>
            </span>
        </div>

        <div id="operationalReadinessBanner" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px">
            <?php
            $sanitizeSqlCopy = static fn(string $txt): string => str_replace(
                [
                    ' (VNPAY_ALLOW_PRODUCTION=0)',
                    'VNPAY_ALLOW_PRODUCTION=0',
                    'VNPAY_ALLOW_PRODUCTION',
                    'phê duyệt BOOKINGONE_GO_LIVE_APPROVED=1',
                    'BOOKINGONE_GO_LIVE_APPROVED=1',
                    'chống overbooking FOR UPDATE',
                    'pay_at_hotel',
                    '(deposit_30/full_prepay/pay_after_confirm)',
                    'GIA_PHONG', 'DATPHONG', 'THANHTOAN', 'HOANTIEN', 'HOP_DONG_DOI_TAC', 'PHONG_TON', 'LOAI_PHONG', 'KHACHSAN',
                ],
                [
                    ' (chưa bật chế độ vận hành thật)',
                    'chưa bật chế độ thanh toán thật',
                    'cấu hình cổng thanh toán thật',
                    'phê duyệt kích hoạt vận hành chính thức',
                    'phê duyệt kích hoạt vận hành chính thức',
                    'chống đặt trùng phòng đồng thời',
                    'thanh toán tại khách sạn',
                    '(đặt cọc 30%, trả trước toàn phần, thanh toán sau xác nhận)',
                    'bảng giá phòng', 'đơn đặt phòng', 'giao dịch thanh toán', 'sổ hoàn tiền', 'hợp đồng đối tác', 'tồn phòng', 'hạng phòng', 'khách sạn',
                ],
                $txt
            );
            $stageLabelMap = [
                'TECHNICALLY_READY' => 'Sẵn sàng kỹ thuật',
                'PARTNER_VERIFIED'  => 'Đối tác thương mại xác minh',
                'PAYMENT_READY'     => 'Cổng thanh toán thương mại',
                'LIVE'              => 'Vận hành thương mại thực tế',
            ];
            foreach ($opReadiness['stages'] as $stCode => $stInfo): ?>
            <div style="padding:10px 12px;border-radius:10px;border:1px solid #e2e8f0;border-left:3px solid <?= $stInfo['passed'] ? '#15803D' : '#B45309' ?>;background:#ffffff">
                <div style="font-size:12.2px;font-weight:700;color:<?= $stInfo['passed'] ? '#15803D' : '#B45309' ?>;margin-bottom:3px">
                    <i class="fa-solid <?= $stInfo['passed'] ? 'fa-circle-check' : 'fa-lock' ?>"></i>
                    <?= e($stageLabelMap[$stCode] ?? (string)$stInfo['label']) ?>
                </div>
                <div style="font-size:11.8px;color:#475569"><?= e($sanitizeSqlCopy((string)$stInfo['detail'])) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ═══ LIÊN KẾT SANG TRUNG TÂM GIÁM SÁT HỆ THỐNG & AI (TÁCH BIỆT KỸ THUẬT KHỎI BÁO CÁO KINH DOANH) ═══ -->
    <div class="adm-scope-banner">
        <span>
            <i class="fa-solid fa-server" style="color:#0064D2;margin-right:6px"></i>
            <strong>Quản trị mô hình AI &amp; Giám sát hạ tầng:</strong> Trạng thái mô hình giá VNĐ, Flask AI, Scheduler, Hàng đợi Email và Sao lưu mã hóa được quản lý tập trung tại Trung tâm Giám sát Hệ thống.
        </span>
        <a href="<?= BASE_URL ?>admin/he-thong/" class="ha-btn ha-btn--outline ha-btn--sm">
            <i class="fa-solid fa-arrow-up-right-from-square"></i> Mở Giám sát Hệ thống &amp; AI
        </a>
    </div>
</div>

<script src="<?= BASE_URL ?>assets/js/vendor/chart.umd.min.js"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    if (typeof Chart === 'undefined') return;

    var revenueData = <?= json_encode($metrics['series'], JSON_UNESCAPED_UNICODE) ?>;
    var chartGrain  = <?= json_encode($filters['grain'], JSON_UNESCAPED_UNICODE) ?>;

    function formatChartPeriodLabel(period, grain) {
        var s = String(period == null ? '' : period).trim();
        if (!s) return '—';
        if (grain === 'day') {
            var md = s.match(/^(\d{4})-(\d{2})-(\d{2})$/);
            if (md) return md[3] + '/' + md[2] + '/' + md[1];
        } else if (grain === 'month') {
            var mm = s.match(/^(\d{4})-(\d{2})$/);
            if (mm) return mm[2] + '/' + mm[1];
        } else if (grain === 'year') {
            if (/^\d{4}$/.test(s)) return 'Năm ' + s;
        }
        return s;
    }

    var periodLabels = revenueData.map(function (r) {
        return formatChartPeriodLabel(r.period, chartGrain);
    });
    var chartInstances = [];

    var elB = document.getElementById('chartBookingsDate');
    if (elB && revenueData.length) {
        var bkVals = revenueData.map(function (r) { return Number(r.bookings || 0); });
        var maxBk  = bkVals.reduce(function (m, v) { return v > m ? v : m; }, 0);
        chartInstances.push(new Chart(elB, {
            type: 'line',
            data: {
                labels: periodLabels,
                datasets: [{
                    label: 'Số đơn đặt phòng',
                    data: bkVals,
                    borderColor: '#0064D2',
                    backgroundColor: 'rgba(0, 100, 210, 0.10)',
                    borderWidth: 2.5,
                    pointRadius: 4,
                    pointBackgroundColor: '#0064D2',
                    pointBorderColor: '#FFFFFF',
                    pointBorderWidth: 1.5,
                    fill: true,
                    tension: 0.25
                }]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom', labels: { usePointStyle: true, color: '#475569', font: { size: 12, weight: '600' } } },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return ' ' + ctx.dataset.label + ': ' + Math.round(Number(ctx.raw || 0)).toLocaleString('vi-VN') + ' đơn';
                            }
                        }
                    }
                },
                scales: {
                    x: { type: 'category', ticks: { color: '#475569' }, grid: { display: false } },
                    y: {
                        beginAtZero: true,
                        suggestedMax: maxBk > 0 ? undefined : 5,
                        ticks: { precision: 0, stepSize: maxBk > 0 ? undefined : 1, color: '#64748B' },
                        grid: { color: '#F1F5F9' }
                    }
                }
            }
        }));
    }

    var elR = document.getElementById('chartRevenueMonth');
    if (elR && revenueData.length) {
        var gmvVals = revenueData.map(function (r) { return Number(r.booking_value || 0); });
        var colVals = revenueData.map(function (r) { return Number(r.collected || 0); });
        var netVals = revenueData.map(function (r) { return Number(r.net_collected || 0); });
        var maxRev  = Math.max.apply(null, gmvVals.concat(colVals, netVals, [0]));
        chartInstances.push(new Chart(elR, {
            type: 'bar',
            data: {
                labels: periodLabels,
                datasets: [
                    { label: 'Tổng giá trị đơn (₫)', data: gmvVals, backgroundColor: 'rgba(100, 116, 139, 0.55)', borderColor: '#64748B', borderWidth: 1, borderRadius: 5, maxBarThickness: 32 },
                    { label: 'Tiền thu thực tế (₫)', data: colVals, backgroundColor: 'rgba(0, 100, 210, 0.84)', borderColor: '#0064D2', borderWidth: 1, borderRadius: 5, maxBarThickness: 32 },
                    { label: 'Tiền thu thuần (₫)', data: netVals, backgroundColor: 'rgba(13, 148, 136, 0.84)', borderColor: '#0D9488', borderWidth: 1, borderRadius: 5, maxBarThickness: 32 }
                ]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom', labels: { usePointStyle: true, color: '#475569', font: { size: 12, weight: '600' } } },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return ' ' + ctx.dataset.label + ': ' + Math.round(Number(ctx.raw || 0)).toLocaleString('vi-VN') + ' ₫';
                            }
                        }
                    }
                },
                scales: {
                    x: { type: 'category', ticks: { color: '#475569' }, grid: { display: false } },
                    y: {
                        beginAtZero: true,
                        suggestedMax: maxRev > 0 ? undefined : 1000000,
                        ticks: {
                            precision: 0,
                            color: '#64748B',
                            callback: function (v) {
                                var n = Math.round(Number(v || 0));
                                if (n >= 1000000) return (n / 1000000).toLocaleString('vi-VN', { maximumFractionDigits: 1 }) + ' tr';
                                return n.toLocaleString('vi-VN') + ' ₫';
                            }
                        },
                        grid: { color: '#F1F5F9' }
                    }
                }
            }
        }));
    }
    var partnerMonthly = <?= json_encode($partnerMonthlySeries, JSON_UNESCAPED_UNICODE) ?>;
    var elPm = document.getElementById('chartNewPartnersMonth');
    if (elPm && partnerMonthly.length) {
        var appVals = partnerMonthly.map(function (r) { return Number(r.new_apps || 0); });
        var prtVals = partnerMonthly.map(function (r) { return Number(r.new_partners || 0); });
        var maxPm   = Math.max.apply(null, appVals.concat(prtVals, [0]));
        chartInstances.push(new Chart(elPm, {
            type: 'bar',
            data: {
                labels: partnerMonthly.map(function (r) { return r.label; }),
                datasets: [
                    {
                        label: 'Hồ sơ đăng ký đối tác',
                        data: appVals,
                        backgroundColor: 'rgba(100, 116, 139, 0.55)',
                        borderColor: '#64748B',
                        borderWidth: 1,
                        borderRadius: 5,
                        maxBarThickness: 26
                    },
                    {
                        label: 'Đối tác mới được tạo',
                        data: prtVals,
                        backgroundColor: 'rgba(0, 100, 210, 0.84)',
                        borderColor: '#0064D2',
                        borderWidth: 1,
                        borderRadius: 5,
                        maxBarThickness: 26
                    }
                ]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, color: '#475569', font: { size: 12, weight: '600' } } } },
                scales: {
                    x: { type: 'category', ticks: { color: '#475569' }, grid: { display: false } },
                    y: {
                        beginAtZero: true,
                        suggestedMax: maxPm > 0 ? undefined : 5,
                        ticks: { precision: 0, stepSize: maxPm > 0 ? undefined : 1, color: '#64748B' },
                        grid: { color: '#F1F5F9' }
                    }
                }
            }
        }));
    }
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () {
            chartInstances.forEach(function (ch) { ch.resize(); });
        });
    }
})();
</script>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
