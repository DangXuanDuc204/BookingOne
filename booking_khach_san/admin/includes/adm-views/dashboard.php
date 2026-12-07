<?php
/**
 * [BC159] Super Admin Overview Dashboard View (Inspired by Nhóm 9 — Hình 5.26)
 * Loaded strictly when isAdmin() is active in admin/index.php.
 * 100% real MySQL aggregates. Honestly separates Verified Commercial Production (0 ₫)
 * from Historical / Sandbox totals.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
if (is_file(__DIR__ . '/../../../includes/data-scope-functions.php')) {
    require_once __DIR__ . '/../../../includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/../../../includes/dashboard-revenue-functions.php')) {
    require_once __DIR__ . '/../../../includes/dashboard-revenue-functions.php';
}
if (is_file(__DIR__ . '/../../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../../includes/admin-v2-helpers.php';
}
if (is_file(__DIR__ . '/../../../includes/admin-alerts-functions.php')) {
    require_once __DIR__ . '/../../../includes/admin-alerts-functions.php';
}

// Normalize period filter (day | week | month | year)
$rawPeriod = is_string($_GET['period'] ?? null) ? trim((string)$_GET['period']) : (isset($admPeriod) && is_string($admPeriod) ? $admPeriod : 'month');
$admPeriod = in_array($rawPeriod, ['day', 'week', 'month', 'year'], true) ? $rawPeriod : 'month';

// [BC163] Normalize 6-scope data governance filter (default: operational)
$rawScope = is_string($_GET['data_scope'] ?? null)
    ? (string)$_GET['data_scope']
    : (is_string($_GET['scope'] ?? null) ? (string)$_GET['scope'] : (isset($admDataScope) && is_string($admDataScope) ? $admDataScope : 'operational'));
$admDataScope = function_exists('boNormalizeDataScope') ? boNormalizeDataScope($rawScope, 'operational') : 'operational';
$admScopeMeta = function_exists('boGetDataScopeMeta')
    ? boGetDataScopeMeta($admDataScope, 'operational')
    : ['key' => 'operational', 'label' => 'Vận hành hiện tại', 'short_label' => 'Vận hành', 'badge_class' => 'ha-badge--green', 'description' => ''];

// Normalize alert filters (hotel_id, partner_id, category, severity, alert_scope)
$admAlertFilters = [
    'hotel_id'    => is_scalar($_GET['alert_hotel_id'] ?? null) ? max(0, (int)$_GET['alert_hotel_id']) : (int)($admAlertFilters['hotel_id'] ?? 0),
    'partner_id'  => is_scalar($_GET['alert_partner_id'] ?? null) ? max(0, (int)$_GET['alert_partner_id']) : (int)($admAlertFilters['partner_id'] ?? 0),
    'category'    => is_string($_GET['alert_category'] ?? null) ? trim((string)$_GET['alert_category']) : (string)($admAlertFilters['category'] ?? ''),
    'severity'    => is_string($_GET['alert_severity'] ?? null) ? trim((string)$_GET['alert_severity']) : (string)($admAlertFilters['severity'] ?? ''),
    'alert_scope' => is_string($_GET['alert_scope'] ?? null) ? trim((string)$_GET['alert_scope']) : (string)($admAlertFilters['alert_scope'] ?? ''),
];

// Local safe formatters (delegate to admin-v2-helpers.php when loaded)
$fmtMoney = static fn(float|int $v): string => function_exists('admFormatMoney') ? admFormatMoney($v) : formatPrice((float)$v);
$fmtNum   = static fn(float|int $v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT    = static fn(?string $v): string => function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');

$admStats = [
    'hotels_total'            => (int)($kpi['hotels_total'] ?? 0),
    'hotels_public'           => (int)($kpi['hotels_public'] ?? 0),
    'hotels_active'           => (int)($kpi['hotels_active'] ?? 0),
    'hotels_active_public'    => 0,
    'hotels_active_hidden'    => 0,
    'hotels_reference'        => (int)($kpi['hotels_reference'] ?? 0),
    'hotels_pending'          => (int)($kpi['hotels_pending'] ?? 0),
    'hotels_inactive'         => (int)($kpi['hotels_inactive'] ?? 0),
    'hotels_hidden'           => 0,
    'partners_total'          => (int)($kpi['partners_total'] ?? 0),
    'partners_pending'        => (int)($kpi['partners_pending'] ?? 0),
    'users_total'             => (int)($kpi['users_total'] ?? 0),
    'bookings_total'          => (int)($kpi['bookings_total'] ?? 0),
    'bookings_pending'        => (int)($kpi['bookings_pending'] ?? 0),
    'bookings_prod_verified'  => 0,
    'bookings_internal_thesis'=> 0,
    'bookings_historical'     => 0,
    'bookings_staging'        => 0,
    'bookings_cancelled'      => 0,
    'requests_open'           => (int)($kpi['requests_open'] ?? 0),
    'refunds_open'            => (int)($kpi['refunds_open'] ?? 0),
    'contracts_total'         => 0,
    'contracts_verified'      => 0,
    'paid_tx_count'           => 0,
    'net_collected_all'       => (float)($kpi['all_time_revenue_net'] ?? 0.0),
    'verified_commercial_rev' => 0.0,
    'hist_refund_count'       => 0,
    'hist_refund_val'         => 0.0,
    'hoantien_paid_val'       => 0.0,
    'commission_expected'     => 0.0,
    'commission_recognized'   => 0.0,
    'promos_active'           => 0,
    'coupons_active'          => 0,
    'reviews_active'          => 0,
    'provinces_active'        => 0,
    'room_types_active'       => 0,
    'chart_labels'            => [],
    'chart_revenue'           => [],
    'chart_bookings'          => [],
];

$admRoleCounts = [
    'customer'    => (int)($roleCounts['customer'] ?? 0),
    'hotel_admin' => (int)($roleCounts['hotel_admin'] ?? 0),
    'operator'    => (int)($roleCounts['operator'] ?? 0),
    'admin'       => (int)($roleCounts['admin'] ?? 0),
];

$admHotelsFilterList   = [];
$admPartnersFilterList = [];
$admAuditList          = is_array($admRecentAudit ?? null) ? $admRecentAudit : [];
$admSixScopes          = [];
$admScopeBookingCounts = [];
$admScopeHotelsCount   = 0;
$admScopePendingCount  = 0;
$admScopeReviewsCount  = 0;
$admActiveScopeMetrics = [
    'bookings'                => 0,
    'valid_bookings'          => 0,
    'cancelled_count'         => 0,
    'valid_booking_value'     => 0.0,
    'paid_count'              => 0,
    'collected'               => 0.0,
    'net_collected'           => 0.0,
    'pending_receivable'      => 0.0,
    'unverified_refund_count' => 0,
    'unverified_refund_value' => 0.0,
];

try {
    // 1. Hotels breakdown (207 total)
    $hRow = $db->query("
        SELECT
            COUNT(*) AS total_ks,
            COALESCE(SUM(Trang_Thai = 'active'), 0) AS ks_active,
            COALESCE(SUM(Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh,0) = 0), 0) AS ks_active_public,
            COALESCE(SUM(Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh,0) = 1), 0) AS ks_active_hidden,
            COALESCE(SUM(Trang_Thai = 'reference'), 0) AS ks_reference,
            COALESCE(SUM(Trang_Thai = 'pending'), 0) AS ks_pending,
            COALESCE(SUM(Trang_Thai = 'inactive'), 0) AS ks_inactive,
            COALESCE(SUM(Trang_Thai IN ('active','reference') AND COALESCE(An_Danh_Muc_Chinh,0) = 0), 0) AS ks_public,
            COALESCE(SUM(COALESCE(An_Danh_Muc_Chinh,0) = 1), 0) AS ks_hidden
        FROM KHACHSAN
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $admStats['hotels_total']         = (int)($hRow['total_ks'] ?? 0);
    $admStats['hotels_active']        = (int)($hRow['ks_active'] ?? 0);
    $admStats['hotels_active_public'] = (int)($hRow['ks_active_public'] ?? 0);
    $admStats['hotels_active_hidden'] = (int)($hRow['ks_active_hidden'] ?? 0);
    $admStats['hotels_reference']     = (int)($hRow['ks_reference'] ?? 0);
    $admStats['hotels_pending']   = (int)($hRow['ks_pending'] ?? 0);
    $admStats['hotels_inactive']  = (int)($hRow['ks_inactive'] ?? 0);
    $admStats['hotels_public']    = (int)($hRow['ks_public'] ?? 0);
    $admStats['hotels_hidden']    = (int)($hRow['ks_hidden'] ?? 0);

    // 2. Partners & Users
    $admStats['partners_total']   = (int)$db->query("SELECT COUNT(*) FROM DOITAC")->fetchColumn();
    $admStats['partners_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_HOP_TAC WHERE Trang_Thai IN ('pending','moi_tiep_nhan','dang_xac_minh','can_bo_sung')")->fetchColumn();
    $admStats['users_total']      = 0;
    $admRoleCounts = ['customer' => 0, 'hotel_admin' => 0, 'operator' => 0, 'admin' => 0];
    foreach ($db->query("SELECT Vai_Tro, COUNT(*) AS cnt FROM NGUOIDUNG GROUP BY Vai_Tro")->fetchAll(PDO::FETCH_ASSOC) as $rc) {
        $rk  = (string)$rc['Vai_Tro'];
        $cnt = (int)$rc['cnt'];
        $admStats['users_total'] += $cnt;
        if (isset($admRoleCounts[$rk])) {
            $admRoleCounts[$rk] = $cnt;
        }
    }

    // 3. Bookings breakdown (Canonical 4-way disjoint: Commercial Verified + Sandbox/Staging + Internal Thesis + Historical Demo)
    $bRow = $db->query("
        SELECT
            COUNT(*) AS total_dp,
            COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'), 0) AS pending_dp,
            COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS cancelled_dp,
            COALESCE(SUM(COALESCE(dp.Moi_Truong_Du_Lieu,'') = 'production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'') = 'da_xac_minh'), 0) AS prod_dp,
            COALESCE(SUM(
                COALESCE(dp.Moi_Truong_Du_Lieu,'') IN ('sandbox','vnpay_sandbox','staging','test','simulation')
                OR COALESCE(dp.Nguon_Du_Lieu_Giao_Dich,'') IN ('vnpay_sandbox','sandbox','test','fixture','simulation')
            ), 0) AS test_dp,
            COALESCE(SUM(
                k.Trang_Thai = 'active' AND COALESCE(k.An_Danh_Muc_Chinh,0) = 0
                AND dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%'
                AND COALESCE(dp.Moi_Truong_Du_Lieu,'') NOT IN ('production','sandbox','vnpay_sandbox','staging','test','simulation','historical_demo','demo','seed')
                AND COALESCE(dp.Nguon_Du_Lieu_Giao_Dich,'') NOT IN ('vnpay_sandbox','sandbox','test','fixture','simulation','demo','seed')
            ), 0) AS internal_dp
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $admStats['bookings_total']           = (int)($bRow['total_dp'] ?? 0);
    $admStats['bookings_pending']         = (int)($bRow['pending_dp'] ?? 0);
    $admStats['bookings_cancelled']       = (int)($bRow['cancelled_dp'] ?? 0);
    $admStats['bookings_prod_verified']   = (int)($bRow['prod_dp'] ?? 0);
    $admStats['bookings_staging']         = (int)($bRow['test_dp'] ?? 0);
    $admStats['bookings_internal_thesis'] = (int)($bRow['internal_dp'] ?? 0);
    $admStats['bookings_historical']      = max(0, $admStats['bookings_total'] - $admStats['bookings_prod_verified'] - $admStats['bookings_staging'] - $admStats['bookings_internal_thesis']);

    // 4. Payments, Verified Commercial Revenue & Refunds
    $pRow = $db->query("
        SELECT
            COALESCE(SUM(tt.Trang_Thai = 'thanh_cong'), 0) AS paid_cnt,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS paid_sum,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong'
                AND COALESCE(dp.Moi_Truong_Du_Lieu,'') = 'production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'') = 'da_xac_minh'
                AND COALESCE(tt.Moi_Truong_Du_Lieu,'') = 'production' AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu,'') = 'da_xac_minh'
                THEN tt.So_Tien ELSE 0 END), 0) AS prod_paid_sum,
            COALESCE(SUM(tt.Trang_Thai = 'hoan_tien'), 0) AS hist_ref_cnt,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'hoan_tien' THEN tt.So_Tien ELSE 0 END), 0) AS hist_ref_sum
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $htRow = $db->query("
        SELECT
            COALESCE(SUM(Trang_Thai IN ('cho_xu_ly','da_chap_thuan')), 0) AS open_cnt,
            COALESCE(SUM(CASE WHEN Trang_Thai = 'da_hoan_tien' THEN So_Tien_Hoan_Thuc_Te ELSE 0 END), 0) AS paid_ref_sum,
            COALESCE(SUM(CASE WHEN Trang_Thai = 'da_hoan_tien'
                AND COALESCE(Moi_Truong_Du_Lieu,'') = 'production' AND COALESCE(Trang_Thai_Xac_Minh_Du_Lieu,'') = 'da_xac_minh'
                THEN So_Tien_Hoan_Thuc_Te ELSE 0 END), 0) AS prod_ref_sum
        FROM HOANTIEN
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $admStats['paid_tx_count']           = (int)($pRow['paid_cnt'] ?? 0);
    $admStats['hoantien_paid_val']       = (float)($htRow['paid_ref_sum'] ?? 0.0);
    $admStats['net_collected_all']       = max(0.0, (float)($pRow['paid_sum'] ?? 0.0) - $admStats['hoantien_paid_val']);
    $admStats['verified_commercial_rev'] = max(0.0, (float)($pRow['prod_paid_sum'] ?? 0.0) - (float)($htRow['prod_ref_sum'] ?? 0.0));
    $admStats['hist_refund_count']       = (int)($pRow['hist_ref_cnt'] ?? 0);
    $admStats['hist_refund_val']         = (float)($pRow['hist_ref_sum'] ?? 0.0);
    $admStats['refunds_open']            = (int)($htRow['open_cnt'] ?? 0);

    // 5. Commission & Operational Queues
    $cRow = $db->query("
        SELECT COALESCE(SUM(Tien_Hoa_Hong_Du_Kien), 0) AS exp_c,
               COALESCE(SUM(Tien_Hoa_Hong_Thuc_Nhan), 0) AS rec_c
        FROM HOA_HONG_DON
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $admStats['commission_expected']   = (float)($cRow['exp_c'] ?? 0.0);
    $admStats['commission_recognized'] = (float)($cRow['rec_c'] ?? 0.0);

    $admStats['requests_open']    = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')")->fetchColumn();
    $admStats['contracts_total']  = (int)$db->query("SELECT COUNT(*) FROM HOP_DONG_DOI_TAC")->fetchColumn();
    $admStats['contracts_verified'] = (int)$db->query("SELECT COUNT(*) FROM HOP_DONG_DOI_TAC WHERE Trang_Thai_Hop_Dong = 'da_xac_minh'")->fetchColumn();
    $admStats['promos_active']    = (int)$db->query("SELECT COUNT(*) FROM KHUYENMAI WHERE Trang_Thai = 'active'")->fetchColumn();
    $admStats['coupons_active']   = (int)$db->query("SELECT COUNT(*) FROM MA_GIAM_GIA WHERE Trang_Thai = 'active'")->fetchColumn();
    $admStats['reviews_active']   = (int)$db->query("
        SELECT COUNT(*) FROM DANHGIA dg
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE dg.Trang_Thai = 'active'
          AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
    ")->fetchColumn();
    $admStats['provinces_active'] = (int)$db->query("SELECT COUNT(*) FROM TINH_THANH WHERE Trang_Thai = 'active'")->fetchColumn();
    $admStats['room_types_active'] = (int)$db->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Trang_Thai = 'active'")->fetchColumn();

    // [BC176 Sections XVI–XVIII, XXII, XXVI] Regional catalog distribution (6 priority regions incl. Bình Dương),
    // structured bed/room breakdown & honest ML VNĐ training readiness (ZERO fake KPIs)
    $bc176RegionOrder = ['TP. Hồ Chí Minh', 'Đà Nẵng', 'Hà Nội', 'Vũng Tàu', 'Đà Lạt', 'Bình Dương'];
    $admCatalogRegions = array_fill_keys($bc176RegionOrder, 0);
    $admCatalogRegions['Các khu vực khác'] = 0;
    $admCatalogPublicTotal = 0;
    try {
        $regRows = $db->query("
            SELECT COALESCE(NULLIF(tt.Ten_Tinh_Thanh, ''), NULLIF(k.Khu_Vuc_Du_Lich, ''), 'Khác') AS Region_Name,
                   COUNT(*) AS cnt
            FROM KHACHSAN k
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
            GROUP BY Region_Name
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($regRows as $rr) {
            $rn = (string)$rr['Region_Name'];
            $rc = (int)$rr['cnt'];
            $admCatalogPublicTotal += $rc;
            if (isset($admCatalogRegions[$rn])) {
                $admCatalogRegions[$rn] += $rc;
            } else {
                $admCatalogRegions['Các khu vực khác'] += $rc;
            }
        }
    } catch (Throwable $e) {
    }

    $admRoomBedBreakdown = [
        'total_rooms'                => 0,
        'structured_rooms'           => 0,
        'total_bed_rows'             => 0,
        'public_has_rooms'           => 0,
        'public_missing_rooms'       => 0,
        'public_exact_coords'        => 0,
        'public_estimated_coords'    => 0,
        'tracked_images_total'       => 0,
        'commercial_verified_images' => 0,
        'shared_room_library_count'  => 0,
        'top_categories'             => [],
    ];
    try {
        $admRoomBedBreakdown['total_rooms']      = (int)$db->query('SELECT COUNT(*) FROM LOAI_PHONG')->fetchColumn();
        $admRoomBedBreakdown['structured_rooms'] = (int)$db->query('SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong')->fetchColumn();
        $admRoomBedBreakdown['total_bed_rows']   = (int)$db->query('SELECT COUNT(*) FROM loai_phong_giuong')->fetchColumn();
        $compStats = $db->query("
            SELECT
                COALESCE(SUM(EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)), 0) AS has_rooms,
                COALESCE(SUM(NOT EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)), 0) AS missing_rooms,
                COALESCE(SUM(COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1), 0) AS est_coords,
                COALESCE(SUM(COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0 AND k.Vi_Do IS NOT NULL AND k.Kinh_Do IS NOT NULL), 0) AS exact_coords
            FROM KHACHSAN k
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $admRoomBedBreakdown['public_has_rooms']        = (int)($compStats['has_rooms'] ?? 0);
        $admRoomBedBreakdown['public_missing_rooms']    = (int)($compStats['missing_rooms'] ?? 0);
        $admRoomBedBreakdown['public_estimated_coords'] = (int)($compStats['est_coords'] ?? 0);
        $admRoomBedBreakdown['public_exact_coords']     = (int)($compStats['exact_coords'] ?? 0);
        $imgStats = $db->query("
            SELECT COUNT(*) AS total_imgs,
                   COALESCE(SUM(Da_Xac_Minh_Thuong_Mai = 1), 0) AS comm_imgs,
                   COALESCE(SUM(Duong_Dan_Anh LIKE 'assets/images/room_library/%'), 0) AS lib_imgs
            FROM QUAN_TRI_BAN_QUYEN_ANH
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $admRoomBedBreakdown['tracked_images_total']       = (int)($imgStats['total_imgs'] ?? 0);
        $admRoomBedBreakdown['commercial_verified_images'] = (int)($imgStats['comm_imgs'] ?? 0);
        $admRoomBedBreakdown['shared_room_library_count']  = (int)($imgStats['lib_imgs'] ?? 0);
        $admRoomBedBreakdown['top_categories']   = $db->query("
            SELECT COALESCE(NULLIF(Hang_Phong_Chuan, ''), 'Chưa gắn hạng') AS Cat_Name, COUNT(*) AS cnt
            FROM LOAI_PHONG
            GROUP BY Cat_Name
            ORDER BY cnt DESC
            LIMIT 6
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
    }

    $admMlReadiness = [
        'status_code'       => 'CHUA_DU_DU_LIEU',
        'model_ready'       => false,
        'paid_rows'         => 0,
        'paid_rows_min'     => 200,
        'hotels_cnt'        => 0,
        'hotels_min'        => 20,
        'months_cnt'        => 0,
        'months_min'        => 12,
        'partner_imports'   => 0,
        'partner_imports_min' => 10,
    ];
    try {
        $mlBkRow = $db->query("
            SELECT COUNT(*) AS paid_rows,
                   COUNT(DISTINCT dp.Ma_Khach_San) AS hotels_cnt,
                   COUNT(DISTINCT DATE_FORMAT(dp.Ngay_Nhan_Phong, '%Y-%m')) AS months_cnt
            FROM DATPHONG dp
            JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND COALESCE(dp.Moi_Truong_Du_Lieu, '') = 'production'
              AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh'
              AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan'
              AND dp.Trang_Thai_Dat_Phong <> 'da_huy'
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $admMlReadiness['paid_rows']  = (int)($mlBkRow['paid_rows'] ?? 0);
        $admMlReadiness['hotels_cnt'] = (int)($mlBkRow['hotels_cnt'] ?? 0);
        $admMlReadiness['months_cnt'] = (int)($mlBkRow['months_cnt'] ?? 0);
    } catch (Throwable $e) {
    }
    try {
        $admMlReadiness['partner_imports'] = (int)$db->query("
            SELECT COUNT(DISTINCT Ma_Khach_San)
            FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC
            WHERE Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND Ma_Ho_So_Dong_Y IS NOT NULL
        ")->fetchColumn();
    } catch (Throwable $e) {
    }
    if (
        $admMlReadiness['paid_rows'] >= $admMlReadiness['paid_rows_min']
        && $admMlReadiness['hotels_cnt'] >= $admMlReadiness['hotels_min']
        && $admMlReadiness['months_cnt'] >= $admMlReadiness['months_min']
        && $admMlReadiness['partner_imports'] >= $admMlReadiness['partner_imports_min']
    ) {
        $admMlReadiness['status_code'] = 'SAN_SANG_HUAN_LUYEN';
        $admMlReadiness['model_ready'] = true;
    }

    // 6. Filter dropdown options for Alerts
    $admHotelsFilterList = $db->query("
        SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai
        FROM KHACHSAN
        ORDER BY FIELD(Trang_Thai, 'active', 'pending', 'reference', 'inactive'), COALESCE(An_Danh_Muc_Chinh,0) ASC, Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $admPartnersFilterList = $db->query("
        SELECT Ma_Doi_Tac, Ten_Doi_Tac
        FROM DOITAC
        ORDER BY Ma_Doi_Tac ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 7. System-wide Audit Log (Accounts + Hotel Moderation + Data Classification — 100% Vietnamese labels)
    $admAuditList = $db->query("
        (SELECT l.Ngay_Thuc_Hien AS Thoi_Gian, 'Phân quyền TK' AS Loai,
                CONCAT('TK #', l.Ma_Nguoi_Dung_Bi_Tac_Dong, ': ',
                    CASE l.Vai_Tro_Truoc WHEN 'admin' THEN 'Admin Tổng' WHEN 'operator' THEN 'Vận hành' WHEN 'hotel_admin' THEN 'Quản trị KS' WHEN 'customer' THEN 'Khách hàng' ELSE COALESCE(l.Vai_Tro_Truoc,'—') END,
                    ' → ',
                    CASE l.Vai_Tro_Sau WHEN 'admin' THEN 'Admin Tổng' WHEN 'operator' THEN 'Vận hành' WHEN 'hotel_admin' THEN 'Quản trị KS' WHEN 'customer' THEN 'Khách hàng' ELSE COALESCE(l.Vai_Tro_Sau,'—') END,
                    ' (', COALESCE(l.Ly_Do,''), ')') AS Noi_Dung,
                COALESCE(nd.Ho_Ten, CONCAT('Quản trị #', l.Ma_Nguoi_Thuc_Hien)) AS Nguoi_Xu_Ly
         FROM LICH_SU_QUAN_TRI_TAI_KHOAN l
         LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = l.Ma_Nguoi_Thuc_Hien
         ORDER BY l.Ngay_Thuc_Hien DESC LIMIT 5)
        UNION ALL
        (SELECT kd.Ngay_Xu_Ly AS Thoi_Gian, 'Kiểm duyệt KS' AS Loai,
                CONCAT('KS #', kd.Ma_Khach_San, ' (', COALESCE(ks.Ten_Khach_San,''), '): ', COALESCE(kd.Ly_Do,'')) AS Noi_Dung,
                COALESCE(nd2.Ho_Ten, CONCAT('Người dùng #', kd.Ma_Nguoi_Duyet)) AS Nguoi_Xu_Ly
         FROM LICH_SU_KIEM_DUYET_KHACHSAN kd
         LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = kd.Ma_Khach_San
         LEFT JOIN NGUOIDUNG nd2 ON nd2.Ma_Nguoi_Dung = kd.Ma_Nguoi_Duyet
         ORDER BY kd.Ngay_Xu_Ly DESC LIMIT 6)
        UNION ALL
        (SELECT pl.Ngay_Thuc_Hien AS Thoi_Gian, 'Phân loại dữ liệu' AS Loai,
                CONCAT(pl.Loai_Doi_Tuong, ' #', pl.Ma_Doi_Tuong, ': ', COALESCE(pl.Ly_Do,'')) AS Noi_Dung,
                COALESCE(nd3.Ho_Ten, CONCAT('Quản trị #', pl.Nguoi_Thuc_Hien)) AS Nguoi_Xu_Ly
         FROM LICH_SU_PHAN_LOAI_DU_LIEU pl
         LEFT JOIN NGUOIDUNG nd3 ON nd3.Ma_Nguoi_Dung = pl.Nguoi_Thuc_Hien
         ORDER BY pl.Ngay_Thuc_Hien DESC LIMIT 4)
        ORDER BY Thoi_Gian DESC LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);

    // [BC163] Unified 6-Scope Financial & Operational Summary (Agent 05 dashboard-revenue-functions.php)
    if (function_exists('getDashboardSixScopeSummary')) {
        $admSixScopes = getDashboardSixScopeSummary($db);
        foreach ($admSixScopes as $sKey => $sRow) {
            $admScopeBookingCounts[$sKey] = (int)($sRow['bookings'] ?? 0);
        }
        if (isset($admSixScopes[$admDataScope])) {
            $admActiveScopeMetrics = $admSixScopes[$admDataScope];
        }
    }
    if (function_exists('boBuildHotelScopeWhere')) {
        $ksScopeSql = boBuildHotelScopeWhere('k', $admDataScope);
        $admScopeHotelsCount = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN k WHERE {$ksScopeSql}")->fetchColumn();
    } else {
        $admScopeHotelsCount = $admStats['hotels_total'];
    }
    if (function_exists('boBuildBookingScopeWhere')) {
        $dpScopeSql = boBuildBookingScopeWhere('dp', 'k', $admDataScope);
        $admScopePendingCount = (int)$db->query("SELECT COUNT(*) FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpScopeSql} AND dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'")->fetchColumn();
    } else {
        $admScopePendingCount = $admStats['bookings_pending'];
    }
    if (function_exists('boBuildReviewScopeWhere')) {
        $dgScopeSql = boBuildReviewScopeWhere('dg', 'k', $admDataScope);
        $admScopeReviewsCount = (int)$db->query("
            SELECT COUNT(*) FROM DANHGIA dg
            JOIN KHACHSAN k ON k.Ma_Khach_San = dg.Ma_Khach_San
            LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
            WHERE dg.Trang_Thai = 'active'
              AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
              AND {$dgScopeSql}
        ")->fetchColumn();
    } else {
        $admScopeReviewsCount = $admStats['reviews_active'];
    }

    // 8. Real SQL Time-Series Buckets for Chart.js (day | week | month | year), scoped by BC163 data_scope
    $dpChartScope = function_exists('boBuildBookingScopeWhere') ? boBuildBookingScopeWhere('dp', 'k', $admDataScope) : '1=1';
    $ttChartScope = function_exists('boBuildPaymentScopeWhere') ? boBuildPaymentScopeWhere('tt', 'dp', 'k', $admDataScope) : '1=1';
    $htChartScope = function_exists('boBuildRefundScopeWhere') ? boBuildRefundScopeWhere('ht', 'dp', 'k', $admDataScope) : '1=1';
    $buckets = [];
    if ($admPeriod === 'day') {
        for ($i = 13; $i >= 0; $i--) {
            $k = date('Y-m-d', strtotime("-{$i} days"));
            $buckets[$k] = ['label' => date('d/m', strtotime($k)), 'rev' => 0.0, 'bk' => 0];
        }
        $sFrom = date('Y-m-d', strtotime('-13 days'));
        foreach ($db->query("SELECT DATE(dp.Ngay_Tao) AS k, COUNT(*) AS c FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND DATE(dp.Ngay_Tao) >= '{$sFrom}' GROUP BY DATE(dp.Ngay_Tao)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
        }
        foreach ($db->query("SELECT DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$ttChartScope} AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
        }
        foreach ($db->query("SELECT DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$htChartScope} AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
        }
    } elseif ($admPeriod === 'week') {
        for ($i = 7; $i >= 0; $i--) {
            $ts = strtotime("-{$i} weeks");
            $k  = date('o-W', $ts);
            $buckets[$k] = ['label' => 'Tuần ' . date('W', $ts), 'rev' => 0.0, 'bk' => 0];
        }
        $sFrom = date('Y-m-d', strtotime('-56 days'));
        foreach ($db->query("SELECT DATE_FORMAT(dp.Ngay_Tao, '%x-%v') AS k, COUNT(*) AS c FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND DATE(dp.Ngay_Tao) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
        }
        foreach ($db->query("SELECT DATE_FORMAT(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao), '%x-%v') AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$ttChartScope} AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
        }
        foreach ($db->query("SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau), '%x-%v') AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$htChartScope} AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
        }
    } elseif ($admPeriod === 'year') {
        $curY = (int)date('Y');
        for ($y = $curY - 3; $y <= $curY; $y++) {
            $buckets[(string)$y] = ['label' => 'Năm ' . $y, 'rev' => 0.0, 'bk' => 0];
        }
        foreach ($db->query("SELECT YEAR(dp.Ngay_Tao) AS k, COUNT(*) AS c FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ky = (string)$r['k'];
            if (isset($buckets[$ky])) $buckets[$ky]['bk'] = (int)$r['c'];
        }
        foreach ($db->query("SELECT YEAR(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$ttChartScope} AND tt.Trang_Thai = 'thanh_cong' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ky = (string)$r['k'];
            if (isset($buckets[$ky])) $buckets[$ky]['rev'] = (float)$r['s'];
        }
        foreach ($db->query("SELECT YEAR(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$htChartScope} AND ht.Trang_Thai = 'da_hoan_tien' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ky = (string)$r['k'];
            if (isset($buckets[$ky])) $buckets[$ky]['rev'] = max(0.0, $buckets[$ky]['rev'] - (float)$r['s']);
        }
    } else {
        for ($i = 11; $i >= 0; $i--) {
            $ts = strtotime(date('Y-m-01') . " -{$i} months");
            $k  = date('Y-m', $ts);
            $buckets[$k] = ['label' => date('m/Y', $ts), 'rev' => 0.0, 'bk' => 0];
        }
        $sFrom = date('Y-m-01', strtotime('-11 months'));
        foreach ($db->query("SELECT DATE_FORMAT(dp.Ngay_Tao, '%Y-%m') AS k, COUNT(*) AS c FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND DATE(dp.Ngay_Tao) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
        }
        foreach ($db->query("SELECT DATE_FORMAT(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao), '%Y-%m') AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$ttChartScope} AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
        }
        foreach ($db->query("SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau), '%Y-%m') AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$dpChartScope} AND {$htChartScope} AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '{$sFrom}' GROUP BY k")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
        }
    }
    foreach ($buckets as $b) {
        $admStats['chart_labels'][]   = $b['label'];
        $admStats['chart_revenue'][]  = $b['rev'];
        $admStats['chart_bookings'][] = $b['bk'];
    }
} catch (Throwable $e) {
    // Keep safe defaults
}

// System-wide 4-tier alerts from @catalog-alerts-lead's unified engine
if (!isset($admAlerts) || !is_array($admAlerts) || array_filter($admAlertFilters)) {
    $admAlerts = function_exists('getSuperAdminSystemAlerts')
        ? getSuperAdminSystemAlerts($db, $admAlertFilters)
        : [];
}
$sanitizeAdmAlertText = static function (string $txt): string {
    $map = [
        'thuộc nhóm R73-DEMO ẩn danh mục' => 'thuộc đợt dữ liệu kiểm thử nội bộ ẩn danh mục',
        '(nhóm R73-DEMO ẩn danh mục)'      => '(đợt dữ liệu kiểm thử nội bộ ẩn danh mục)',
        '(R73-DEMO / KS ẩn)'               => '(Đợt dữ liệu kiểm thử nội bộ / KS ẩn)',
        '(KS #5..#50 / R73-DEMO)'          => '(KS ẩn danh mục / Đợt dữ liệu kiểm thử nội bộ)',
        'đơn R73-DEMO đang lưu trú'        => 'đơn thuộc đợt dữ liệu kiểm thử nội bộ đang lưu trú',
    ];
    $out = str_replace(array_keys($map), array_values($map), $txt);
    return str_ireplace('R73-DEMO', 'Đợt dữ liệu kiểm thử nội bộ', $out);
};
foreach ($admAlerts as &$_aaItem) {
    if (!is_array($_aaItem)) {
        continue;
    }
    foreach (['title', 'cause', 'action_label', 'category_label'] as $_aaKey) {
        if (isset($_aaItem[$_aaKey]) && is_string($_aaItem[$_aaKey])) {
            $_aaItem[$_aaKey] = $sanitizeAdmAlertText($_aaItem[$_aaKey]);
        }
    }
}
unset($_aaItem);
$alertCategoryOptions = function_exists('getAdminAlertCategoryOptions')
    ? getAdminAlertCategoryOptions('admin')
    : [
        'booking_ops'  => 'Vận hành & Đơn đặt phòng',
        'pricing'      => 'Giá phòng',
        'inventory'    => 'Tồn phòng',
        'finance'      => 'Thanh toán & Hoàn tiền',
        'commission'   => 'Hoa hồng & Đối soát',
        'contract'     => 'Hợp đồng đối tác',
        'moderation'   => 'Kiểm duyệt KS & Đối tác',
        'catalog_data' => 'Danh mục & Chất lượng dữ liệu',
        'promotion'    => 'Khuyến mãi & Mã giảm giá',
    ];
$alertSummary = function_exists('summarizeAdminAlertsBySeverity')
    ? summarizeAdminAlertsBySeverity($admAlerts)
    : ['total' => count($admAlerts), 'critical' => 0, 'action' => 0, 'missing_data' => 0, 'info' => 0];
$alertScopeSummary = function_exists('summarizeAdminAlertsByScope')
    ? summarizeAdminAlertsByScope($admAlerts)
    : ['total' => count($admAlerts), 'operational' => count($admAlerts), 'historical_archive' => 0, 'governance_external' => 0, 'archive_and_governance' => 0];
$alertScopeOptions = function_exists('getAdminAlertScopeOptions')
    ? getAdminAlertScopeOptions()
    : ['operational' => 'Vận hành hiện tại', 'historical_archive' => 'Lưu trữ lịch sử mẫu', 'governance_external' => 'Quản trị thương mại'];

$hasActiveAlertFilter = ($admAlertFilters['hotel_id'] > 0
    || $admAlertFilters['partner_id'] > 0
    || $admAlertFilters['category'] !== ''
    || $admAlertFilters['severity'] !== ''
    || $admAlertFilters['alert_scope'] !== '');

$periodQueryBase = ['data_scope' => $admDataScope];
foreach (['alert_hotel_id' => $admAlertFilters['hotel_id'], 'alert_partner_id' => $admAlertFilters['partner_id'], 'alert_category' => $admAlertFilters['category'], 'alert_severity' => $admAlertFilters['severity'], 'alert_scope' => $admAlertFilters['alert_scope']] as $qk => $qv) {
    if ($qv !== 0 && $qv !== '') {
        $periodQueryBase[$qk] = $qv;
    }
}
$scopeSwitcherParams = $periodQueryBase;
unset($scopeSwitcherParams['data_scope']);
$scopeSwitcherParams['period'] = $admPeriod;

$buildPeriodUrl = static function (string $p) use ($periodQueryBase): string {
    $q = array_merge($periodQueryBase, ['period' => $p]);
    return BASE_URL . 'admin/?' . http_build_query($q);
};
?>
<div class="ha-page">
    <!-- ═══ HEADER QUẢN TRỊ TỔNG (Gọn, trung tính, 0 lặp KPI) ═══ -->
    <section class="ha-page-hero">
        <div style="min-width:0;flex:1 1 360px">
            <span class="ha-eyebrow"><i class="fa-solid fa-shield-halved"></i> HỆ THỐNG QUẢN TRỊ TỔNG · BOOKINGONE</span>
            <h1>Bảng điều khiển Quản trị Toàn hệ thống</h1>
            <p style="margin:0 0 10px">
                Theo dõi tập trung cơ sở lưu trú, đối tác, đơn đặt phòng, thực thu theo phạm vi và trung tâm cảnh báo 4 tầng trên dữ liệu vận hành thực tế.
            </p>
            <div class="adm-scope-banner" style="margin-top:6px">
                <span>
                    <i class="fa-solid fa-shield-halved" style="color:#0064D2;margin-right:5px"></i>
                    <strong>Thương mại xác minh: <?= $fmtMoney($admStats['verified_commercial_rev']) ?></strong>
                    (<?= $admStats['bookings_prod_verified'] ?> đơn) ·
                    Cổng thanh toán đang ở chế độ <strong>Sandbox</strong> (Chưa mở thanh toán thật)
                </span>
                <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-flask"></i> Chế độ kiểm thử Sandbox</span>
            </div>
        </div>
        <div class="adm-hero-right">
            <div class="adm-hero-actions">
                <a href="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($admDataScope) ?>" class="ha-btn ha-btn--primary ha-btn--sm">
                    <i class="fa-solid fa-calendar-check"></i> Quản lý đơn đặt phòng
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/?data_scope=<?= urlencode($admDataScope) ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-hotel"></i> Khách sạn (<?= $fmtNum($admStats['hotels_total']) ?>)
                </a>
                <a href="<?= BASE_URL ?>admin/dashboard/?scope=<?= urlencode($admDataScope) ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-chart-line"></i> Thống kê doanh thu
                </a>
            </div>
        </div>
    </section>

    <!-- ═══ BỘ CHUYỂN 6 PHẠM VI DỮ LIỆU THỐNG KÊ ═══ -->
    <?php
    if (function_exists('admRenderDataScopeSwitcher')) {
        echo admRenderDataScopeSwitcher($admDataScope, BASE_URL . 'admin/', $scopeSwitcherParams, $admScopeBookingCounts, 'data_scope');
    }
    ?>

    <!-- ═══ 4 THẺ KPI TỔNG QUAN KINH DOANH & VẬN HÀNH (THẺ TRẮNG TRUNG TÍNH, 0 LẶP) ═══ -->
    <section class="adm-stat-strip-4" aria-label="Chỉ số tổng quan hệ thống">
        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Cơ sở lưu trú (<?= e((string)$admScopeMeta['short_label']) ?>)</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-hotel"></i></span>
            </div>
            <div class="adm-stat-val"><?= $fmtNum($admScopeHotelsCount) ?> <span style="font-size:14px;font-weight:600;color:#64748b">/ <?= $fmtNum($admStats['hotels_total']) ?></span></div>
            <div class="adm-stat-sub">
                <?= $admStats['hotels_active_public'] ?> mở bán công khai<?= $admStats['hotels_active_hidden'] > 0 ? (' (' . $admStats['hotels_active_hidden'] . ' mẫu ẩn)') : '' ?> · <?= $admStats['hotels_public'] ?> hiển thị công khai · <?= $admStats['hotels_pending'] ?> chờ duyệt · <?= $fmtNum($admScopeReviewsCount) ?> đánh giá
            </div>
            <div style="margin-top:8px;padding-top:8px;border-top:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;font-size:12px">
                <span style="color:#64748b"><?= $admStats['hotels_reference'] ?> tham khảo · <?= $admStats['hotels_inactive'] ?> ngưng</span>
                <a href="<?= BASE_URL ?>admin/khach-san/?data_scope=<?= urlencode($admDataScope) ?>" style="color:#0064D2;font-weight:600;text-decoration:none">Chi tiết →</a>
            </div>
        </div>

        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Đối tác &amp; Tài khoản</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-users-gear"></i></span>
            </div>
            <div class="adm-stat-val"><?= $fmtNum($admStats['partners_total']) ?> đối tác · <?= $fmtNum($admStats['users_total']) ?> TK</div>
            <div class="adm-stat-sub">
                <?= $admRoleCounts['customer'] ?> Khách hàng · <?= $admRoleCounts['hotel_admin'] ?> Quản trị KS · <?= $admRoleCounts['operator'] ?> Vận hành · <?= $admRoleCounts['admin'] ?> Admin Tổng
            </div>
            <div style="margin-top:8px;padding-top:8px;border-top:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;font-size:12px">
                <span style="color:#64748b"><?= $fmtNum($admStats['contracts_total']) ?> hợp đồng (<?= $fmtNum($admStats['contracts_verified']) ?> XN)</span>
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" style="color:#0064D2;font-weight:600;text-decoration:none">Quản lý →</a>
            </div>
        </div>

        <div class="adm-stat-card<?= $admScopePendingCount > 0 ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Đơn đặt phòng (<?= e((string)$admScopeMeta['short_label']) ?>)</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-calendar-check"></i></span>
            </div>
            <div class="adm-stat-val"><?= $fmtNum((int)($admActiveScopeMetrics['bookings'] ?? $admStats['bookings_total'])) ?> <span style="font-size:14px;font-weight:600;color:#64748b">/ <?= $fmtNum($admStats['bookings_total']) ?></span></div>
            <div class="adm-stat-sub">
                <?= $fmtNum((int)($admActiveScopeMetrics['valid_bookings'] ?? 0)) ?> hợp lệ · <?= $fmtNum((int)($admActiveScopeMetrics['cancelled_count'] ?? 0)) ?> hủy · GMV <?= $fmtMoney((float)($admActiveScopeMetrics['valid_booking_value'] ?? 0)) ?>
            </div>
            <div style="margin-top:8px;padding-top:8px;border-top:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;font-size:12px">
                <span style="color:<?= $admScopePendingCount > 0 ? '#B45309' : '#64748b' ?>;font-weight:<?= $admScopePendingCount > 0 ? '700' : '500' ?>"><?= $fmtNum($admScopePendingCount) ?> chờ XN · <?= $fmtNum($admStats['requests_open']) ?> YC tư vấn</span>
                <a href="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($admDataScope) ?>" style="color:#0064D2;font-weight:600;text-decoration:none">Xem đơn →</a>
            </div>
        </div>

        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">Thực thu thuần (<?= e((string)$admScopeMeta['short_label']) ?>)</span>
                <span class="adm-stat-ico"><i class="fa-solid fa-wallet"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:21px"><?= $fmtMoney((float)($admActiveScopeMetrics['net_collected'] ?? $admStats['net_collected_all'])) ?></div>
            <div class="adm-stat-sub">
                Thương mại xác minh: <strong><?= $fmtMoney($admStats['verified_commercial_rev']) ?></strong> · Công nợ: <?= $fmtMoney((float)($admActiveScopeMetrics['pending_receivable'] ?? 0)) ?>
            </div>
            <div style="margin-top:8px;padding-top:8px;border-top:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;font-size:12px">
                <span style="color:#64748b"><?= $fmtNum((int)($admActiveScopeMetrics['paid_count'] ?? 0)) ?> GD thành công · Hoàn LS: <?= $fmtNum((int)($admActiveScopeMetrics['unverified_refund_count'] ?? 0)) ?></span>
                <a href="<?= BASE_URL ?>admin/dashboard/?scope=<?= urlencode($admDataScope) ?>" style="color:#0064D2;font-weight:600;text-decoration:none">Báo cáo →</a>
            </div>
        </div>
    </section>

    <!-- ═══ BIỂU ĐỒ DOANH THU & BOOKING TOÀN HỆ THỐNG (Nhóm 9 Hình 5.26) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-chart-column"></i> THỐNG KÊ HỆ THỐNG · <?= e(mb_strtoupper((string)$admScopeMeta['label'], 'UTF-8')) ?></span>
                <h2 class="ha-card-title">Xu hướng doanh thu thực thu và lượng đặt phòng theo thời gian</h2>
                <p class="ha-card-sub">
                    Đang hiển thị phạm vi <strong><?= e((string)$admScopeMeta['label']) ?></strong> (<?= $fmtNum((int)($admActiveScopeMetrics['bookings'] ?? 0)) ?> đơn · thực thu <?= $fmtMoney((float)($admActiveScopeMetrics['net_collected'] ?? 0)) ?>; doanh thu thương mại xác minh luôn là <strong><?= $fmtMoney($admStats['verified_commercial_rev']) ?></strong>).
                </p>
            </div>
            <div class="ha-seg-group" role="group" aria-label="Chuyển kỳ thống kê">
                <?php foreach (['day' => 'Ngày', 'week' => 'Tuần', 'month' => 'Tháng', 'year' => 'Năm'] as $pk => $pl): ?>
                <a href="<?= e($buildPeriodUrl($pk)) ?>" class="ha-seg-btn <?= $admPeriod === $pk ? 'is-active' : '' ?>"><?= e($pl) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <div style="position:relative;height:285px;width:100%">
            <canvas id="admSystemTrendChart"></canvas>
            <?php
            $admChartHasData = false;
            foreach ($admStats['chart_revenue'] as $_rv) { if ((float)$_rv > 0) { $admChartHasData = true; break; } }
            if (!$admChartHasData) {
                foreach ($admStats['chart_bookings'] as $_bk) { if ((int)$_bk > 0) { $admChartHasData = true; break; } }
            }
            if (!$admChartHasData): ?>
            <div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none">
                <div style="background:rgba(255,255,255,0.92);border:1px solid #e2e8f0;border-radius:8px;padding:10px 16px;font-size:12.5px;color:#475569;text-align:center">
                    <i class="fa-solid fa-circle-info" style="color:#0064D2;margin-right:5px"></i>
                    Chưa phát sinh đơn đặt phòng hoặc thực thu trong phạm vi <strong><?= e((string)$admScopeMeta['label']) ?></strong> ở kỳ này.
                </div>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ═══ TRUNG TÂM CẢNH BÁO QUẢN TRỊ 4 TẦNG PHÂN TÁCH PHẠM VI (BC159 / BC163) ═══ -->
    <section class="ha-card" id="admAlertsSection">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow ha-eyebrow--amber"><i class="fa-solid fa-bell"></i> GIÁM SÁT TOÀN HỆ THỐNG</span>
                <h2 class="ha-card-title">Trung tâm Cảnh báo Quản trị 4 tầng (<?= (int)$alertSummary['total'] ?>)</h2>
                <p class="ha-card-sub">Tách rõ <strong><?= (int)$alertScopeSummary['operational'] ?> cảnh báo vận hành hiện tại</strong> khỏi <strong><?= (int)$alertScopeSummary['historical_archive'] ?> mục lưu trữ lịch sử mẫu</strong> và <strong><?= (int)$alertScopeSummary['governance_external'] ?> mục quản trị thương mại</strong> — không ẩn bất kỳ cảnh báo hợp lệ nào.</p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge ha-badge--orange"><i class="fa-solid fa-bolt"></i> <?= (int)$alertScopeSummary['operational'] ?> Vận hành</span>
                <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-box-archive"></i> <?= (int)$alertScopeSummary['historical_archive'] ?> Lịch sử mẫu</span>
                <span class="ha-badge ha-badge--blue"><i class="fa-solid fa-file-contract"></i> <?= (int)$alertScopeSummary['governance_external'] ?> Thương mại</span>
                <span class="ha-badge ha-badge--red"><?= (int)$alertSummary['critical'] ?> Khẩn cấp</span>
            </div>
        </div>

        <form method="GET" action="<?= BASE_URL ?>admin/#admAlertsSection" class="adm-filter-bar adm-filter-bar--5" style="margin-bottom:14px">
            <input type="hidden" name="period" value="<?= e($admPeriod) ?>">
            <input type="hidden" name="data_scope" value="<?= e($admDataScope) ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="admAlertScope">Nhóm cảnh báo</label>
                <select id="admAlertScope" name="alert_scope" class="ha-select">
                    <option value="">Tất cả nhóm (<?= (int)$alertSummary['total'] ?>)</option>
                    <?php foreach ($alertScopeOptions as $sk => $sl): ?>
                    <option value="<?= e($sk) ?>" <?= $admAlertFilters['alert_scope'] === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="admAlertSev">Mức độ ưu tiên</label>
                <select id="admAlertSev" name="alert_severity" class="ha-select">
                    <option value="">Tất cả mức độ</option>
                    <option value="critical" <?= $admAlertFilters['severity'] === 'critical' ? 'selected' : '' ?>>Khẩn cấp</option>
                    <option value="action" <?= $admAlertFilters['severity'] === 'action' ? 'selected' : '' ?>>Cần xử lý</option>
                    <option value="missing_data" <?= $admAlertFilters['severity'] === 'missing_data' ? 'selected' : '' ?>>Thiếu dữ liệu</option>
                    <option value="info" <?= $admAlertFilters['severity'] === 'info' ? 'selected' : '' ?>>Thông tin</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="admAlertCat">Phân hệ nghiệp vụ</label>
                <select id="admAlertCat" name="alert_category" class="ha-select">
                    <option value="">Tất cả phân hệ</option>
                    <?php foreach ($alertCategoryOptions as $ck => $cl): ?>
                    <option value="<?= e($ck) ?>" <?= $admAlertFilters['category'] === $ck ? 'selected' : '' ?>><?= e($cl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="admAlertHotel">Khách sạn</label>
                <select id="admAlertHotel" name="alert_hotel_id" class="ha-select">
                    <option value="0">Toàn hệ thống (<?= $fmtNum($admStats['hotels_total']) ?> KS)</option>
                    <?php foreach ($admHotelsFilterList as $hf): ?>
                    <option value="<?= (int)$hf['Ma_Khach_San'] ?>" <?= (int)$hf['Ma_Khach_San'] === $admAlertFilters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$hf['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$hf['Ten_Khach_San'], 0, 38, '...', 'UTF-8')) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="admAlertPartner">Đối tác</label>
                <select id="admAlertPartner" name="alert_partner_id" class="ha-select">
                    <option value="0">Tất cả đối tác (<?= $fmtNum($admStats['partners_total']) ?>)</option>
                    <?php foreach ($admPartnersFilterList as $pf): ?>
                    <option value="<?= (int)$pf['Ma_Doi_Tac'] ?>" <?= (int)$pf['Ma_Doi_Tac'] === $admAlertFilters['partner_id'] ? 'selected' : '' ?>>
                        #<?= (int)$pf['Ma_Doi_Tac'] ?> · <?= e((string)$pf['Ten_Doi_Tac']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-filter"></i> Lọc</button>
                <?php if ($hasActiveAlertFilter): ?>
                <a href="<?= BASE_URL ?>admin/?period=<?= urlencode($admPeriod) ?>&amp;data_scope=<?= urlencode($admDataScope) ?>#admAlertsSection" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
                <?php endif; ?>
            </div>
        </form>

        <?php
        if (function_exists('admRenderAlertStack')) {
            echo admRenderAlertStack($admAlerts, [
                'group_by_scope'          => true,
                'max_visible_operational' => 10,
                'max_visible_archive'     => 10,
                'all_clear_title'         => $hasActiveAlertFilter ? 'Không có cảnh báo phù hợp với bộ lọc đang chọn' : 'Toàn hệ thống vận hành ổn định',
                'all_clear_cause'         => $hasActiveAlertFilter ? 'Hãy đặt lại bộ lọc để theo dõi đầy đủ tất cả cảnh báo toàn hệ thống.' : 'Không phát hiện cảnh báo khẩn cấp, tồn đọng hay thiếu dữ liệu.',
            ]);
        } elseif (function_exists('haRenderAlertStack')) {
            echo haRenderAlertStack($admAlerts, [
                'group_by_scope'          => true,
                'max_visible_operational' => 10,
                'max_visible_archive'     => 10,
                'all_clear_title'         => 'Không có cảnh báo phù hợp',
                'all_clear_cause'         => 'Toàn hệ thống không ghi nhận cảnh báo trong phạm vi đang chọn.',
            ]);
        }
        ?>
    </section>

    <!-- ═══ NHỊP HOẠT ĐỘNG HỆ THỐNG & TÁC VỤ QUẢN TRỊ NHANH (Nhóm 9 Hình 5.26 đáy) ═══ -->
    <section class="ha-grid-2">
        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <span class="ha-eyebrow ha-eyebrow--green"><i class="fa-solid fa-wave-square"></i> TỔNG QUAN HÀNG ĐỢI</span>
                    <h2 class="ha-card-title">Nhịp hoạt động &amp; Hàng đợi chờ xử lý</h2>
                </div>
                <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-clipboard-list"></i> Kiểm kê dữ liệu
                </a>
            </div>
            <div class="adm-pulse-grid" style="grid-template-columns:repeat(2,minmax(0,1fr))">
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="adm-pulse-tile" style="text-decoration:none">
                    <div style="font-size:11.5px;font-weight:700;color:#64748b">KS chờ kiểm duyệt</div>
                    <div style="font-size:22px;font-weight:900;color:<?= $admStats['hotels_pending'] > 0 ? '#d97706' : '#0f172a' ?>;margin-top:4px"><?= $fmtNum($admStats['hotels_pending']) ?></div>
                    <div style="font-size:11px;color:#64748b;margin-top:2px">Hồ sơ đang chờ xét duyệt</div>
                </a>
                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="adm-pulse-tile" style="text-decoration:none">
                    <div style="font-size:11.5px;font-weight:700;color:#64748b">Yêu cầu tư vấn mở</div>
                    <div style="font-size:22px;font-weight:900;color:<?= $admStats['requests_open'] > 0 ? '#ea580c' : '#0f172a' ?>;margin-top:4px"><?= $fmtNum($admStats['requests_open']) ?></div>
                    <div style="font-size:11px;color:#64748b;margin-top:2px">Cần liên hệ &amp; điều phối</div>
                </a>
                <a href="<?= BASE_URL ?>admin/hoan-tien/" class="adm-pulse-tile" style="text-decoration:none">
                    <div style="font-size:11.5px;font-weight:700;color:#64748b">Hoàn tiền đang mở</div>
                    <div style="font-size:22px;font-weight:900;color:<?= $admStats['refunds_open'] > 0 ? '#dc2626' : '#0f172a' ?>;margin-top:4px"><?= $fmtNum($admStats['refunds_open']) ?></div>
                    <div style="font-size:11px;color:#64748b;margin-top:2px">Chờ phê duyệt chứng từ</div>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=applications" class="adm-pulse-tile" style="text-decoration:none">
                    <div style="font-size:11.5px;font-weight:700;color:#64748b">Hồ sơ đối tác / HĐ</div>
                    <div style="font-size:22px;font-weight:900;color:#0f172a;margin-top:4px"><?= $fmtNum($admStats['partners_pending']) ?> / <?= $fmtNum($admStats['contracts_verified']) ?></div>
                    <div style="font-size:11px;color:#64748b;margin-top:2px">Chờ duyệt / HĐ xác minh</div>
                </a>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:14px;padding-top:12px;border-top:1px solid #edf2f7;font-size:12.2px;color:#475569">
                <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-map-location-dot"></i> <?= $fmtNum($admStats['provinces_active']) ?> tỉnh thành</span>
                <span class="ha-badge ha-badge--blue"><i class="fa-solid fa-ticket"></i> <?= $fmtNum($admStats['promos_active']) ?> khuyến mãi · <?= $fmtNum($admStats['coupons_active']) ?> mã giảm giá</span>
                <span class="ha-badge ha-badge--green"><i class="fa-solid fa-star"></i> <?= $fmtNum($admStats['reviews_active']) ?> đánh giá hiển thị</span>
            </div>
        </div>

        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <span class="ha-eyebrow ha-eyebrow--purple"><i class="fa-solid fa-bolt"></i> TRUY CẬP NHANH</span>
                    <h2 class="ha-card-title">Tác vụ quản trị toàn hệ thống</h2>
                </div>
            </div>
            <div class="ha-quick-tiles">
                <a href="<?= BASE_URL ?>admin/khach-san/" class="ha-qtile">
                    <i class="fa-solid fa-hotel"></i>
                    <span>Khách sạn (<?= $admStats['hotels_total'] ?>)</span>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=partners" class="ha-qtile">
                    <i class="fa-solid fa-handshake"></i>
                    <span>Đối tác (<?= $admStats['partners_total'] ?>)</span>
                </a>
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="ha-qtile">
                    <i class="fa-solid fa-users-gear"></i>
                    <span>Tài khoản (<?= $admStats['users_total'] ?>)</span>
                </a>
                <a href="<?= BASE_URL ?>admin/dashboard/" class="ha-qtile">
                    <i class="fa-solid fa-chart-line"></i>
                    <span>Báo cáo doanh thu</span>
                </a>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-qtile">
                    <i class="fa-solid fa-percent"></i>
                    <span>Đối soát hoa hồng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/danh-muc/" class="ha-qtile">
                    <i class="fa-solid fa-folder-tree"></i>
                    <span>Danh mục &amp; KM</span>
                </a>
            </div>
        </div>
    </section>

    <!-- ═══ [BC176] PHÂN BỐ DANH MỤC 6 VÙNG TRỌNG ĐIỂM & SẴN SÀNG HUẤN LUYỆN ML GIÁ VNĐ ═══ -->
    <section class="ha-grid-2" aria-label="Phân bố danh mục 6 vùng và Sẵn sàng ML giá VNĐ">
        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <span class="ha-eyebrow"><i class="fa-solid fa-map-location-dot"></i> DANH MỤC CÔNG KHAI (<?= $fmtNum($admCatalogPublicTotal ?? 0) ?> CƠ SỞ)</span>
                    <h2 class="ha-card-title">Phân bố 6 vùng trọng điểm &amp; Hạng phòng / Giường</h2>
                    <p class="ha-card-sub">Tính trên danh mục công khai (loại trừ 46 mẫu lịch sử ẩn) · Bao gồm khu vực mới <strong>Bình Dương</strong>.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/khach-san/?scope=all&amp;visibility=public" class="ha-btn ha-btn--sm ha-btn--outline">Mở danh mục</a>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;margin-bottom:12px">
                <?php foreach (($admCatalogRegions ?? []) as $regName => $regCnt):
                    $regHref = $regName === 'Các khu vực khác'
                        ? (BASE_URL . 'admin/khach-san/?scope=all&visibility=public&region=other')
                        : (BASE_URL . 'admin/khach-san/?scope=all&visibility=public&region=' . urlencode($regName));
                ?>
                <a href="<?= e($regHref) ?>" style="text-decoration:none;border:1px solid #e2e8f0;border-radius:10px;padding:9px 10px;background:#f8fafc;color:inherit;display:block">
                    <div style="font-size:11.4px;font-weight:700;color:#475569"><?= e($regName) ?></div>
                    <div style="font-size:20px;font-weight:900;color:#0f172a;margin-top:2px"><?= $fmtNum($regCnt) ?></div>
                </a>
                <?php endforeach; ?>
            </div>
            <div style="border-top:1px solid #edf2f7;padding-top:10px">
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%, 145px),1fr));gap:8px;margin-bottom:10px">
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;room_filter=has_rooms" style="text-decoration:none;border:1px solid #e2e8f0;border-radius:9px;padding:8px 10px;background:#ffffff;color:inherit;display:block">
                        <div style="font-size:11px;font-weight:700;color:#475569">KS công khai có / thiếu phòng</div>
                        <div style="font-size:15.5px;font-weight:900;color:#0f172a;margin-top:2px">
                            <?= $fmtNum($admRoomBedBreakdown['public_has_rooms'] ?? 0) ?> <span style="font-size:11.5px;font-weight:700;color:#b45309">/ <?= $fmtNum($admRoomBedBreakdown['public_missing_rooms'] ?? 0) ?> chờ</span>
                        </div>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;coord_filter=estimated" style="text-decoration:none;border:1px solid #e2e8f0;border-radius:9px;padding:8px 10px;background:#ffffff;color:inherit;display:block">
                        <div style="font-size:11px;font-weight:700;color:#475569">Tọa độ chính xác / ước lượng</div>
                        <div style="font-size:15.5px;font-weight:900;color:#0f172a;margin-top:2px">
                            <?= $fmtNum($admRoomBedBreakdown['public_exact_coords'] ?? 0) ?> <span style="font-size:11.5px;font-weight:700;color:#b45309">/ <?= $fmtNum($admRoomBedBreakdown['public_estimated_coords'] ?? 0) ?> ước lượng</span>
                        </div>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/?tab=governance" style="text-decoration:none;border:1px solid #e2e8f0;border-radius:9px;padding:8px 10px;background:#ffffff;color:inherit;display:block">
                        <div style="font-size:11px;font-weight:700;color:#475569">Kho ảnh thật (v2.3)</div>
                        <div style="font-size:15.5px;font-weight:900;color:#0f172a;margin-top:2px">
                            <?= $fmtNum($admRoomBedBreakdown['tracked_images_total'] ?? 0) ?> <span style="font-size:11px;font-weight:700;color:#0e7490">· <?= $fmtNum($admRoomBedBreakdown['shared_room_library_count'] ?? 0) ?> thư viện</span>
                        </div>
                    </a>
                </div>
                <div style="font-size:12px;font-weight:800;color:#334155;margin-bottom:6px">
                    <i class="fa-solid fa-bed" style="color:#0284c7"></i>
                    Độ phủ hạng phòng &amp; giường: <strong><?= $fmtNum($admRoomBedBreakdown['total_rooms'] ?? 0) ?></strong> hạng phòng
                    (<strong><?= $fmtNum($admRoomBedBreakdown['structured_rooms'] ?? 0) ?></strong> có cấu trúc giường · <strong><?= $fmtNum($admRoomBedBreakdown['total_bed_rows'] ?? 0) ?></strong> dòng <code>loai_phong_giuong</code>)
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px">
                    <?php foreach (($admRoomBedBreakdown['top_categories'] ?? []) as $catRow): ?>
                    <span class="ha-badge ha-badge--slate" style="font-size:11px">
                        <?= e((string)$catRow['Cat_Name']) ?>: <strong><?= $fmtNum($catRow['cnt']) ?></strong>
                    </span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <span class="ha-eyebrow"><i class="fa-solid fa-database"></i> QUẢN TRỊ DỮ LIỆU HUẤN LUYỆN ML GIÁ VNĐ</span>
                    <h2 class="ha-card-title">Trạng thái sẵn sàng dữ liệu mô hình giá</h2>
                    <p class="ha-card-sub">Báo cáo trung thực trực tiếp từ CSDL thương mại — tuyệt đối không tạo chỉ số dự báo hay RMSE giả.</p>
                </div>
                <?php $mlReady = !empty($admMlReadiness['model_ready']); ?>
                <span class="ha-badge <?= $mlReady ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                    <?= e((string)($admMlReadiness['status_code'] ?? 'CHUA_DU_DU_LIEU')) ?>
                </span>
            </div>
            <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;margin-bottom:12px">
                <div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px;background:#f8fafc">
                    <div style="font-size:11.4px;color:#64748b;font-weight:700">Đơn thương mại đã thanh toán</div>
                    <div style="font-size:19px;font-weight:900;color:#0f172a;margin-top:2px">
                        <?= $fmtNum($admMlReadiness['paid_rows'] ?? 0) ?> <span style="font-size:12px;color:#64748b;font-weight:700">/ <?= (int)($admMlReadiness['paid_rows_min'] ?? 200) ?></span>
                    </div>
                </div>
                <div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px;background:#f8fafc">
                    <div style="font-size:11.4px;color:#64748b;font-weight:700">Khách sạn thương mại có giao dịch</div>
                    <div style="font-size:19px;font-weight:900;color:#0f172a;margin-top:2px">
                        <?= $fmtNum($admMlReadiness['hotels_cnt'] ?? 0) ?> <span style="font-size:12px;color:#64748b;font-weight:700">/ <?= (int)($admMlReadiness['hotels_min'] ?? 20) ?></span>
                    </div>
                </div>
                <div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px;background:#f8fafc">
                    <div style="font-size:11.4px;color:#64748b;font-weight:700">Độ phủ chuỗi thời gian (tháng)</div>
                    <div style="font-size:19px;font-weight:900;color:#0f172a;margin-top:2px">
                        <?= $fmtNum($admMlReadiness['months_cnt'] ?? 0) ?> <span style="font-size:12px;color:#64748b;font-weight:700">/ <?= (int)($admMlReadiness['months_min'] ?? 12) ?></span>
                    </div>
                </div>
                <div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px;background:#f8fafc">
                    <div style="font-size:11.4px;color:#64748b;font-weight:700">Đối tác đồng thuận chia sẻ giá</div>
                    <div style="font-size:19px;font-weight:900;color:#0f172a;margin-top:2px">
                        <?= $fmtNum($admMlReadiness['partner_imports'] ?? 0) ?> <span style="font-size:12px;color:#64748b;font-weight:700">/ <?= (int)($admMlReadiness['partner_imports_min'] ?? 10) ?></span>
                    </div>
                </div>
            </div>
            <div style="background:#FFFBEB;border:1px solid #FDE68A;border-radius:10px;padding:9px 11px;font-size:12px;color:#92400E;line-height:1.5">
                <i class="fa-solid fa-circle-info" style="color:#B45309"></i>
                <strong>Nguyên tắc trung thực dữ liệu:</strong> Khi <code>model_ready = false</code> (<code>CHUA_DU_DU_LIEU</code>), hệ thống không huấn luyện dự báo giá VNĐ từ dữ liệu giả lập. Mọi báo giá &amp; thanh toán luôn đọc trực tiếp từ bảng <code>GIA_PHONG</code>.
                <a href="<?= BASE_URL ?>admin/dashboard/phan-loai-du-lieu.php#ml-readiness-panel" style="color:#0284c7;font-weight:700;text-decoration:none;margin-left:4px">Xem chi tiết phân loại &rarr;</a>
            </div>
        </div>
    </section>

    <!-- ═══ NHẬT KÝ QUẢN TRỊ & KIỂM DUYỆT TOÀN HỆ THỐNG GẦN NHẤT ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i> Nhật ký Quản trị &amp; Kiểm duyệt gần nhất</h2>
                <p class="ha-card-sub">Ghi nhận thao tác phân quyền tài khoản, kiểm duyệt khách sạn và phân loại dữ liệu giao dịch.</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="ha-btn ha-btn--outline ha-btn--sm">Nhật ký tài khoản</a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels" class="ha-btn ha-btn--soft ha-btn--sm">Nhật ký kiểm duyệt</a>
            </div>
        </div>
        <?php if (empty($admAuditList)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có nhật ký quản trị gần đây', 'Các thao tác thay đổi phân quyền, kiểm duyệt khách sạn và phân loại dữ liệu sẽ hiển thị tại đây.', 'fa-clock-rotate-left')
                : '<div class="ha-empty"><p>Chưa có nhật ký quản trị hệ thống.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:140px">Thời điểm</th>
                        <th style="width:145px">Phân hệ</th>
                        <th>Nội dung thao tác</th>
                        <th style="width:180px">Người thực hiện</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($admAuditList as $ar): ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($ar['Thoi_Gian'] ?? ''))) ?></td>
                        <td>
                            <span class="ha-badge ha-badge--blue"><?= e((string)($ar['Loai'] ?? 'Quản trị')) ?></span>
                        </td>
                        <td style="white-space:normal;word-break:break-word"><?= e((string)($ar['Noi_Dung'] ?? '')) ?></td>
                        <td><strong><?= e((string)($ar['Nguoi_Xu_Ly'] ?? '—')) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<script src="<?= BASE_URL ?>assets/js/vendor/chart.umd.min.js"></script>
<script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
(function () {
    if (typeof Chart === 'undefined') return;
    var el = document.getElementById('admSystemTrendChart');
    if (!el) return;
    var labels   = <?= json_encode($admStats['chart_labels'], JSON_UNESCAPED_UNICODE) ?>;
    var revenues = <?= json_encode($admStats['chart_revenue'], JSON_UNESCAPED_UNICODE) ?>.map(function (v) { return Number(v || 0); });
    var bookings = <?= json_encode($admStats['chart_bookings'], JSON_UNESCAPED_UNICODE) ?>.map(function (v) { return Number(v || 0); });
    var maxRev   = revenues.reduce(function (m, v) { return v > m ? v : m; }, 0);
    var maxBk    = bookings.reduce(function (m, v) { return v > m ? v : m; }, 0);

    var trendChart = new Chart(el, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    type: 'bar',
                    label: 'Thực thu thuần (₫)',
                    data: revenues,
                    backgroundColor: 'rgba(0, 100, 210, 0.84)',
                    borderColor: '#0064D2',
                    borderWidth: 1,
                    borderRadius: 6,
                    maxBarThickness: 34,
                    yAxisID: 'yRev'
                },
                {
                    type: 'line',
                    label: 'Số đơn đặt phòng',
                    data: bookings,
                    borderColor: '#0D9488',
                    backgroundColor: 'rgba(13, 148, 136, 0.10)',
                    borderWidth: 2.5,
                    pointRadius: 3.5,
                    pointBackgroundColor: '#0D9488',
                    fill: false,
                    tension: 0.25,
                    yAxisID: 'yBk'
                }
            ]
        },
        options: {
            animation: false,
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'bottom', labels: { usePointStyle: true, padding: 14, color: '#475569', font: { size: 12, weight: '600' } } },
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            var v = Number(ctx.raw || 0);
                            if (ctx.dataset.yAxisID === 'yRev') {
                                return ' ' + ctx.dataset.label + ': ' + Math.round(v).toLocaleString('vi-VN') + ' ₫';
                            }
                            return ' ' + ctx.dataset.label + ': ' + Math.round(v).toLocaleString('vi-VN') + ' đơn';
                        }
                    }
                }
            },
            scales: {
                yRev: {
                    type: 'linear',
                    position: 'left',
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
                },
                yBk: {
                    type: 'linear',
                    position: 'right',
                    beginAtZero: true,
                    suggestedMax: maxBk > 0 ? undefined : 5,
                    ticks: { precision: 0, stepSize: maxBk > 0 ? undefined : 1, color: '#64748B' },
                    grid: { drawOnChartArea: false }
                },
                x: { type: 'category', ticks: { color: '#475569' }, grid: { display: false } }
            }
        }
    });
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () { trendChart.resize(); });
    }
})();
</script>
