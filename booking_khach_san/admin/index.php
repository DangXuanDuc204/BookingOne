<?php
/**
 * [BC159] admin/index.php — Thin 3-Role Dashboard Dispatcher
 *  - isHotelAdmin() -> admin/includes/ha-views/dashboard.php  (BC158 — 100% preserved)
 *  - isOperator()   -> admin/includes/ops-views/dashboard.php (Agent 02)
 *  - isAdmin()      -> admin/includes/adm-views/dashboard.php (Agent 03)
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../includes/data-scope-functions.php')) {
    require_once __DIR__ . '/../includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/../includes/dashboard-revenue-functions.php')) {
    require_once __DIR__ . '/../includes/dashboard-revenue-functions.php';
}
if (is_file(__DIR__ . '/../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../includes/admin-v2-helpers.php';
}
if (is_file(__DIR__ . '/../includes/admin-alerts-functions.php')) {
    require_once __DIR__ . '/../includes/admin-alerts-functions.php';
}

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}
if (!isAdmin() && !isHotelAdmin() && !isOperator()) {
    renderBookingOne403Page('Bạn không có quyền truy cập khu vực quản trị hoặc vận hành BookingOne.');
}

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$kpi = [
    'hotels_total'         => 0,
    'hotels_public'        => 0,
    'hotels_active'        => 0,
    'hotels_reference'     => 0,
    'hotels_pending'       => 0,
    'hotels_inactive'      => 0,
    'partners_total'       => 0,
    'partners_pending'     => 0,
    'requests_open'        => 0,
    'refunds_open'         => 0,
    'contracts_pending'    => 0,
    'support_logs_total'   => 0,
    'bookings_total'       => 0,
    'bookings_pending'     => 0,
    'checkin_today'        => 0,
    'month_revenue_net'    => 0.0,
    'month_refunded'       => 0.0,
    'all_time_revenue_net' => 0.0,
    'users_total'          => 0,
];
$roleCounts        = ['customer' => 0, 'hotel_admin' => 0, 'operator' => 0, 'admin' => 0];
$haManaged         = [];
$haSelectedHotelId = 0;
$haSelectedHotel   = null;
$haCoverMap        = [];
$haPendingRows     = [];
$opsPeriod         = 'month';
$opsQueueRequests  = [];
$opsRecentLogs     = [];
$opsAlerts         = [];
$admPeriod         = 'month';
$admDataScope      = 'operational';
$admAlertFilters   = ['hotel_id' => 0, 'partner_id' => 0, 'category' => '', 'severity' => '', 'alert_scope' => ''];
$admRecentAudit    = [];
$admAlerts         = [];

try {
    if (isAdmin()) {
        $rawPeriod = trim((string)($_GET['period'] ?? 'month'));
        $admPeriod = in_array($rawPeriod, ['day', 'week', 'month', 'year'], true) ? $rawPeriod : 'month';
        $rawDataScope = is_string($_GET['data_scope'] ?? null)
            ? (string)$_GET['data_scope']
            : (is_string($_GET['scope'] ?? null) ? (string)$_GET['scope'] : 'operational');
        $admDataScope = function_exists('boNormalizeDataScope')
            ? boNormalizeDataScope($rawDataScope, 'operational')
            : 'operational';
        $admAlertFilters = [
            'hotel_id'    => (int)($_GET['alert_hotel_id'] ?? 0),
            'partner_id'  => (int)($_GET['alert_partner_id'] ?? 0),
            'category'    => trim((string)($_GET['alert_category'] ?? '')),
            'severity'    => trim((string)($_GET['alert_severity'] ?? '')),
            'alert_scope' => trim((string)($_GET['alert_scope'] ?? '')),
        ];

        $kpi['hotels_total']     = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN")->fetchColumn();
        $kpi['hotels_public']    = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND COALESCE(An_Danh_Muc_Chinh,0)=0")->fetchColumn();
        $kpi['hotels_active']    = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active'")->fetchColumn();
        $kpi['hotels_reference'] = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'reference'")->fetchColumn();
        $kpi['hotels_pending']   = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'pending'")->fetchColumn();
        $kpi['hotels_inactive']  = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'inactive'")->fetchColumn();
        $kpi['partners_total']   = (int)$db->query("SELECT COUNT(*) FROM DOITAC")->fetchColumn();
        $kpi['partners_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_HOP_TAC WHERE Trang_Thai IN ('pending','moi_tiep_nhan','dang_xac_minh','can_bo_sung')")->fetchColumn();
        $kpi['requests_open']    = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')")->fetchColumn();
        $kpi['refunds_open']     = (int)$db->query("SELECT COUNT(*) FROM HOANTIEN WHERE Trang_Thai IN ('cho_xu_ly','da_chap_thuan','cho_doi_soat_vnpay')")->fetchColumn();
        $kpi['bookings_total']   = (int)$db->query("SELECT COUNT(*) FROM DATPHONG")->fetchColumn();
        $kpi['bookings_pending'] = (int)$db->query("SELECT COUNT(*) FROM DATPHONG WHERE Trang_Thai_Dat_Phong = 'cho_xac_nhan'")->fetchColumn();

        $allPaid = (float)$db->query("SELECT COALESCE(SUM(So_Tien),0) FROM THANHTOAN WHERE Trang_Thai = 'thanh_cong'")->fetchColumn();
        $allRef  = (float)$db->query("SELECT COALESCE(SUM(So_Tien_Hoan_Thuc_Te),0) FROM HOANTIEN WHERE Trang_Thai = 'da_hoan_tien'")->fetchColumn();
        $kpi['all_time_revenue_net'] = max(0.0, $allPaid - $allRef);

        $stRoles = $db->query("SELECT Vai_Tro, COUNT(*) AS cnt FROM NGUOIDUNG GROUP BY Vai_Tro")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($stRoles as $rc) {
            $rk = (string)$rc['Vai_Tro'];
            $cnt = (int)$rc['cnt'];
            $kpi['users_total'] += $cnt;
            if (isset($roleCounts[$rk])) {
                $roleCounts[$rk] = $cnt;
            }
        }

        $admRecentAudit = $db->query("
            (SELECT l.Ngay_Thuc_Hien AS Thoi_Gian, 'Phân quyền TK' AS Loai,
                    CONCAT('TK #', l.Ma_Nguoi_Dung_Bi_Tac_Dong, ': ', COALESCE(l.Vai_Tro_Truoc,'—'), ' → ', COALESCE(l.Vai_Tro_Sau,'—'), ' (', COALESCE(l.Ly_Do,''), ')') AS Noi_Dung,
                    COALESCE(nd.Ho_Ten, CONCAT('Admin #', l.Ma_Nguoi_Thuc_Hien)) AS Nguoi_Xu_Ly
             FROM LICH_SU_QUAN_TRI_TAI_KHOAN l
             LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = l.Ma_Nguoi_Thuc_Hien
             ORDER BY l.Ngay_Thuc_Hien DESC LIMIT 5)
            UNION ALL
            (SELECT kd.Ngay_Xu_Ly AS Thoi_Gian, 'Kiểm duyệt KS' AS Loai,
                    CONCAT('KS #', kd.Ma_Khach_San, ' (', COALESCE(ks.Ten_Khach_San,''), '): ', COALESCE(kd.Trang_Thai_Truoc,'—'), ' → ', COALESCE(kd.Trang_Thai_Sau,'—')) AS Noi_Dung,
                    COALESCE(nd2.Ho_Ten, CONCAT('User #', kd.Ma_Nguoi_Duyet)) AS Nguoi_Xu_Ly
             FROM LICH_SU_KIEM_DUYET_KHACHSAN kd
             LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = kd.Ma_Khach_San
             LEFT JOIN NGUOIDUNG nd2 ON nd2.Ma_Nguoi_Dung = kd.Ma_Nguoi_Duyet
             ORDER BY kd.Ngay_Xu_Ly DESC LIMIT 5)
            ORDER BY Thoi_Gian DESC LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);

        if (function_exists('getSuperAdminSystemAlerts')) {
            $admAlerts = getSuperAdminSystemAlerts($db, $admAlertFilters);
        }
    } elseif (isOperator()) {
        $rawPeriod = trim((string)($_GET['period'] ?? 'month'));
        $opsPeriod = in_array($rawPeriod, ['day', 'week', 'month', 'all'], true) ? $rawPeriod : 'month';

        $kpi['requests_open']      = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')")->fetchColumn();
        $kpi['hotels_pending']     = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'pending'")->fetchColumn();
        $kpi['partners_pending']   = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_HOP_TAC WHERE Trang_Thai IN ('pending','moi_tiep_nhan','dang_xac_minh','can_bo_sung')")->fetchColumn();
        $kpi['refunds_open']       = (int)$db->query("SELECT COUNT(*) FROM HOANTIEN WHERE Trang_Thai IN ('cho_xu_ly','da_chap_thuan','cho_doi_soat_vnpay')")->fetchColumn();
        $kpi['support_logs_total'] = (int)$db->query("SELECT COUNT(*) FROM LICH_SU_HO_TRO_DON")->fetchColumn();
        try {
            $kpi['contracts_pending'] = (int)$db->query("SELECT COUNT(*) FROM HOP_DONG_DOI_TAC WHERE Trang_Thai_Hop_Dong IN ('ban_thao','cho_doi_tac_ky','doi_tac_da_chap_thuan')")->fetchColumn();
        } catch (Throwable $e) {
            $kpi['contracts_pending'] = 0;
        }

        $opsQueueRequests = $db->query("
            SELECT yc.Ma_Yeu_Cau, yc.Ma_Tra_Cuu, yc.Ho_Ten_Lien_He AS Ho_Ten_Khach, yc.SDT_Lien_He AS So_Dien_Thoai,
                   yc.Ngay_Nhan AS Ngay_Nhan_Phong, yc.Ngay_Tra AS Ngay_Tra_Phong,
                   yc.Trang_Thai, yc.Ngay_Tao, ks.Ma_Khach_San, ks.Ten_Khach_San
            FROM YEU_CAU_DAT_PHONG yc
            LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = yc.Ma_Khach_San
            WHERE yc.Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')
            ORDER BY yc.Ma_Yeu_Cau DESC
            LIMIT 8
        ")->fetchAll(PDO::FETCH_ASSOC);

        $opsRecentLogs = $db->query("
            (SELECT l1.Ngay_Tao AS Thoi_Gian, 'Yêu cầu đặt phòng' AS Phan_He,
                    CONCAT('YC #', l1.Ma_Yeu_Cau, ': ', COALESCE(l1.Trang_Thai_Cu,'—'), ' → ', COALESCE(l1.Trang_Thai_Moi,'—'), ' — ', COALESCE(l1.Ghi_Chu,'')) AS Chi_Tiet,
                    COALESCE(u1.Ho_Ten, l1.Vai_Tro_Thuc_Hien) AS Nguoi_Thuc_Hien
             FROM LICH_SU_YEU_CAU_DAT_PHONG l1
             LEFT JOIN NGUOIDUNG u1 ON u1.Ma_Nguoi_Dung = l1.Nguoi_Thuc_Hien
             ORDER BY l1.Ngay_Tao DESC LIMIT 4)
            UNION ALL
            (SELECT l2.Ngay_Thuc_Hien AS Thoi_Gian, 'Hỗ trợ hủy/đổi đơn' AS Phan_He,
                    CONCAT('Đơn #', l2.Ma_Dat_Phong, ' (', COALESCE(l2.Thao_Tac,''), '): ', COALESCE(l2.Ly_Do,'')) AS Chi_Tiet,
                    COALESCE(u2.Ho_Ten, l2.Vai_Tro_Thuc_Hien) AS Nguoi_Thuc_Hien
             FROM LICH_SU_HO_TRO_DON l2
             LEFT JOIN NGUOIDUNG u2 ON u2.Ma_Nguoi_Dung = l2.Ma_Nguoi_Thuc_Hien
             ORDER BY l2.Ngay_Thuc_Hien DESC LIMIT 4)
            UNION ALL
            (SELECT l3.Ngay_Xu_Ly AS Thoi_Gian, 'Kiểm duyệt KS' AS Phan_He,
                    CONCAT('KS #', l3.Ma_Khach_San, ': ', COALESCE(l3.Trang_Thai_Truoc,'—'), ' → ', COALESCE(l3.Trang_Thai_Sau,'—'), ' — ', COALESCE(l3.Ly_Do,'')) AS Chi_Tiet,
                    COALESCE(u3.Ho_Ten, CONCAT('User #', l3.Ma_Nguoi_Duyet)) AS Nguoi_Thuc_Hien
             FROM LICH_SU_KIEM_DUYET_KHACHSAN l3
             LEFT JOIN NGUOIDUNG u3 ON u3.Ma_Nguoi_Dung = l3.Ma_Nguoi_Duyet
             ORDER BY l3.Ngay_Xu_Ly DESC LIMIT 4)
            ORDER BY Thoi_Gian DESC LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);

        if (function_exists('getOperatorOperationalAlerts')) {
            $opsAlerts = getOperatorOperationalAlerts($db);
        }
    } else {
        // ═══ HOTEL ADMIN BRANCH (BC158 — 100% PRESERVED) ═══
        $haManaged = getManageableHotelsForPartner($db, $userId, $userRole);
        $allManagedIdsCheck = array_map(static fn($h) => (int)$h['Ma_Khach_San'], $haManaged);
        $reqScopeHid = isset($_GET['switch_hotel_id'])
            ? (int)$_GET['switch_hotel_id']
            : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : 0);
        if ($reqScopeHid > 0 && !in_array($reqScopeHid, $allManagedIdsCheck, true)) {
            renderBookingOne403Page(
                'Bạn không có quyền truy cập bảng điều khiển của khách sạn #' . $reqScopeHid . ' (ngoài phạm vi được phân công).',
                BASE_URL . 'admin/',
                'Quay về Dashboard'
            );
        }
        $haSelectedHotelId = resolvePartnerActiveHotelScope($haManaged);
        $kpi['hotels_total'] = count($haManaged);
        if (!empty($haManaged)) {
            $allManagedIds = $allManagedIdsCheck;
            $haCoverMap = getHotelCoverImageMap($db, $allManagedIds);
            foreach ($haManaged as $hm) {
                if ((int)$hm['Ma_Khach_San'] === $haSelectedHotelId) {
                    $haSelectedHotel = $hm;
                    break;
                }
            }
            $scopeIds = $haSelectedHotelId > 0 ? [$haSelectedHotelId] : $allManagedIds;
            $ids = implode(',', $scopeIds);

            $kpi['bookings_total']   = (int)$db->query("SELECT COUNT(*) FROM DATPHONG WHERE Ma_Khach_San IN ($ids)")->fetchColumn();
            $kpi['bookings_pending'] = (int)$db->query("SELECT COUNT(*) FROM DATPHONG WHERE Ma_Khach_San IN ($ids) AND Trang_Thai_Dat_Phong = 'cho_xac_nhan'")->fetchColumn();
            $kpi['checkin_today']    = (int)$db->query("SELECT COUNT(*) FROM DATPHONG WHERE Ma_Khach_San IN ($ids) AND DATE(Ngay_Nhan_Phong) = CURDATE() AND Trang_Thai_Dat_Phong = 'da_xac_nhan'")->fetchColumn();

            $monthPaid = (float)$db->query("SELECT COALESCE(SUM(tt.So_Tien),0) FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($ids) AND tt.Trang_Thai = 'thanh_cong' AND YEAR(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) = YEAR(CURDATE()) AND MONTH(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) = MONTH(CURDATE())")->fetchColumn();
            $monthRef  = (float)$db->query("SELECT COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($ids) AND ht.Trang_Thai = 'da_hoan_tien' AND YEAR(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) = YEAR(CURDATE()) AND MONTH(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) = MONTH(CURDATE())")->fetchColumn();
            $kpi['month_refunded']    = $monthRef;
            $kpi['month_revenue_net'] = max(0.0, $monthPaid - $monthRef);

            $allPaid = (float)$db->query("SELECT COALESCE(SUM(tt.So_Tien),0) FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($ids) AND tt.Trang_Thai = 'thanh_cong'")->fetchColumn();
            $allRef  = (float)$db->query("SELECT COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($ids) AND ht.Trang_Thai = 'da_hoan_tien'")->fetchColumn();
            $kpi['all_time_revenue_net'] = max(0.0, $allPaid - $allRef);

            $haPendingRows = $db->query("SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.Tong_Tien, dp.Trang_Thai_Thanh_Toan, ks.Ten_Khach_San FROM DATPHONG dp JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San WHERE dp.Ma_Khach_San IN ($ids) AND dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' ORDER BY dp.Ma_Dat_Phong DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) {
    // Giữ giá trị mặc định an toàn nếu thiếu bảng phụ
}

$roleTitleMap = [
    'admin'       => 'Tổng quan Quản trị Toàn hệ thống',
    'super_admin' => 'Tổng quan Quản trị Toàn hệ thống',
    'operator'    => 'Tổng quan Vận hành Nền tảng',
    'hotel_admin' => 'Dashboard Hotel Admin',
];
$pageTitle = ($roleTitleMap[$userRole] ?? 'Bảng điều khiển Quản trị') . ' – ' . SITE_NAME;

include __DIR__ . '/includes/admin-shell-top.php';

if (isHotelAdmin()) {
    include __DIR__ . '/includes/ha-views/dashboard.php';
} elseif (isOperator()) {
    $opsView = __DIR__ . '/includes/ops-views/dashboard.php';
    if (is_file($opsView)) {
        include $opsView;
    } else {
        echo '<div class="ha-page">';
        echo admRenderPageHero([
            'eyebrow'      => 'Trung tâm vận hành BookingOne',
            'eyebrow_tone' => 'cyan',
            'icon'         => 'fa-headset',
            'title'        => 'Xin chào, ' . currentUserName(),
            'subtitle'     => 'Điều phối yêu cầu đặt phòng, hỗ trợ hủy/đổi ngày, kiểm duyệt đối tác & xử lý hoàn tiền.',
        ]);
        echo admRenderAlertStack($opsAlerts, ['heading' => 'Cảnh báo vận hành']);
        echo '</div>';
    }
} else {
    $admView = __DIR__ . '/includes/adm-views/dashboard.php';
    if (is_file($admView)) {
        include $admView;
    } else {
        echo '<div class="ha-page">';
        echo admRenderPageHero([
            'eyebrow'      => 'Quản trị toàn hệ thống BookingOne',
            'eyebrow_tone' => 'purple',
            'icon'         => 'fa-shield-halved',
            'title'        => 'Xin chào, ' . currentUserName(),
            'subtitle'     => 'Theo dõi tổng thể khách sạn, đối tác, tài khoản, doanh thu và cảnh báo toàn sàn.',
        ]);
        echo admRenderAlertStack($admAlerts, ['heading' => 'Cảnh báo toàn hệ thống']);
        echo '</div>';
    }
}

include __DIR__ . '/includes/admin-shell-bottom.php';
