<?php
/**
 * admin/hoa-hong/index.php
 * Quản lý Chiết khấu Hoa hồng nền tảng:
 * - operator & admin: cấu hình tỷ lệ, xem lịch sử và báo cáo hoa hồng toàn sàn
 * - hotel_admin: chỉ xem thông tin tỷ lệ & hoa hồng của khách sạn mình quản lý (HTTP 403 nếu POST)
 * - customer / guest: bị chặn
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/commission-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/data-scope-functions.php';

if (!isLoggedIn()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(401);
        echo 'Vui lòng đăng nhập.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$userId     = currentUserId();
$userRole   = currentUserRole();
$canEdit    = canAccessOperations(); // operator hoặc admin (cấu hình tỷ lệ)
$canSettle  = in_array($userRole, ['admin', 'super_admin'], true); // chỉ admin tạo & xác nhận quyết toán
$canView    = $canEdit || isHotelAdmin();

if (!$canView) {
    renderBookingOne403Page('Bạn không có quyền truy cập chức năng quản lý chiết khấu hoa hồng.');
}

$db   = (new Database())->getConnection();
$csrf = generateCsrfToken();

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = trim((string)($_POST['action'] ?? 'save_rate'));
    if (!$canEdit) {
        http_response_code(403);
        $actionError = 'Đối tác chỉ được xem thông tin hoa hồng, không được phép chỉnh sửa hoặc quyết toán.';
    } elseif (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        if ($postAction === 'create_settlement') {
            $res = createCommissionSettlementPeriod($db, $userId, $userRole, $_POST);
        } elseif ($postAction === 'confirm_payout') {
            $res = confirmCommissionSettlementPayout(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_ky_quyet_toan'] ?? 0),
                (string)($_POST['ma_chung_tu'] ?? ''),
                (string)($_POST['ghi_chu'] ?? '')
            );
        } elseif ($postAction === 'cancel_settlement') {
            $res = cancelCommissionSettlementPeriod(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_ky_quyet_toan'] ?? 0),
                (string)($_POST['ghi_chu'] ?? '')
            );
        } elseif ($postAction === 'deactivate_rate') {
            $res = deactivateCommissionRate(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_cau_hinh'] ?? 0),
                trim((string)($_POST['ghi_chu'] ?? ''))
            );
        } else {
            $res = saveCommissionRate($db, $userId, $userRole, $_POST);
        }

        if (!empty($res['success'])) {
            $actionSuccess = $res['message'];
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = $res['message'] ?? 'Không thể thực hiện thao tác hoa hồng.';
        }
    }
}

$hotels = $canEdit
    ? getManageableHotelsForPartner($db, $userId, 'admin')
    : getManageableHotelsForPartner($db, $userId, $userRole);
$allowedHotelIds = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $hotels);
$activeScopeHid  = isHotelAdmin() ? resolvePartnerActiveHotelScope($hotels) : 0;

$rawFilterHotel = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
if ($rawFilterHotel > 0 && !in_array($rawFilterHotel, $allowedHotelIds, true)) {
    if (($_GET['export'] ?? '') === 'csv') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo '403 Forbidden - Khong co quyen xuat bao cao hoa hong khach san nay.';
        exit;
    }
    renderBookingOne403Page('Bạn không có quyền xem dữ liệu hoa hồng của khách sạn #' . $rawFilterHotel . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/hoa-hong/', 'Quay về Hoa hồng');
}

$searchQ     = trim((string)($_GET['q'] ?? ''));
$isCsvExport = (($_GET['export'] ?? '') === 'csv');
$scopeOptions = boGetDataScopeOptions();
$dataScope    = function_exists('boResolveScopeForRole')
    ? boResolveScopeForRole(is_string($_GET['scope'] ?? null) ? $_GET['scope'] : null, $userRole, 'operational')
    : boNormalizeDataScope(is_string($_GET['scope'] ?? null) ? $_GET['scope'] : null, 'operational');
$scopeMeta = $scopeOptions[$dataScope];

$filters = [
    'scope'     => $dataScope,
    'hotel_id'  => $rawFilterHotel,
    'from_date' => trim((string)($_GET['from_date'] ?? '')),
    'to_date'   => trim((string)($_GET['to_date'] ?? '')),
    'status'    => trim((string)($_GET['status'] ?? '')),
    'limit'     => 1,
];
$reportData     = getCommissionReportData($db, $allowedHotelIds, $filters);
$settlementData = getCommissionSettlementPeriods($db, $allowedHotelIds, $filters);

// Phân trang chuẩn SQL cho danh sách đối soát hoa hồng theo đơn (KPI từ $reportData['summary'] giữ nguyên toàn tập dữ liệu)
$page       = max(1, (int)($_GET['page'] ?? 1));
$perPage    = 25;
$totalRows  = 0;
$totalPages = 1;
$offset     = 0;
$filteredCommissionRows = [];

if (!empty($allowedHotelIds)) {
    $commScopeIds = ($rawFilterHotel > 0 && in_array($rawFilterHotel, $allowedHotelIds, true))
        ? [$rawFilterHotel]
        : array_map('intval', $allowedHotelIds);
    $commInPh   = implode(',', $commScopeIds);
    $dpScopeSql = boBuildBookingScopeWhere('dp', 'k', $dataScope);
    $commWhere  = ["hhd.Ma_Khach_San IN ({$commInPh})", $dpScopeSql];
    $commParams = [];

    if ($filters['from_date'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['from_date'])) {
        $commWhere[]        = 'DATE(dp.Ngay_Tao) >= :fd';
        $commParams[':fd']  = $filters['from_date'];
    }
    if ($filters['to_date'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['to_date'])) {
        $commWhere[]        = 'DATE(dp.Ngay_Tao) <= :td';
        $commParams[':td']  = $filters['to_date'];
    }
    if (in_array($filters['status'], ['chua_cau_hinh', 'chua_du_dieu_kien', 'du_kien_dat_coc', 'du_dieu_kien', 'da_huy_hoac_hoan'], true)) {
        $commWhere[]        = 'hhd.Trang_Thai_Ghi_Nhan = :st';
        $commParams[':st']  = $filters['status'];
    }
    if ($searchQ !== '') {
        $commWhere[]        = '(dp.Ma_Don_Dat_Phong LIKE :q1 OR k.Ten_Khach_San LIKE :q2 OR COALESCE(dt.Ten_Doi_Tac, "") LIKE :q3)';
        $qLike              = '%' . $searchQ . '%';
        $commParams[':q1']  = $qLike;
        $commParams[':q2']  = $qLike;
        $commParams[':q3']  = $qLike;
    }

    $commWhereSql = implode(' AND ', $commWhere);
    $stCommCount = $db->prepare("
        SELECT COUNT(*)
        FROM   HOA_HONG_DON hhd
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = hhd.Ma_Khach_San
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        WHERE  {$commWhereSql}
    ");
    $stCommCount->execute($commParams);
    $totalRows  = (int)$stCommCount->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $commLimitSql = $isCsvExport ? '' : "LIMIT {$perPage} OFFSET {$offset}";
    $stCommRows = $db->prepare("
        SELECT hhd.*, dp.Ma_Don_Dat_Phong, dp.Tong_Tien, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
               dp.Ngay_Tao, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
               dp.Moi_Truong_Du_Lieu, dp.Nguon_Du_Lieu_Giao_Dich, dp.Trang_Thai_Xac_Minh_Du_Lieu,
               k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS Hotel_An_Danh_Muc_Chinh, k.Trang_Thai AS Hotel_Trang_Thai
        FROM   HOA_HONG_DON hhd
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = hhd.Ma_Khach_San
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        WHERE  {$commWhereSql}
        ORDER  BY hhd.Ma_Dat_Phong DESC
        {$commLimitSql}
    ");
    $stCommRows->execute($commParams);
    $filteredCommissionRows = $stCommRows->fetchAll(PDO::FETCH_ASSOC);

    // [BC172 / AI-P1-02] Read-only room vs service revenue split for commission rows & scope total
    $bookingServiceMap    = [];
    $scopeValidSvcBase    = 0.0;
    try {
        $stCommSvcTot = $db->prepare("
            SELECT COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' AND hhd.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan' THEN dpdv.Thanh_Tien ELSE 0 END), 0)
            FROM   DATPHONG_DICHVU dpdv
            JOIN   HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
            JOIN   DATPHONG dp      ON dp.Ma_Dat_Phong  = hhd.Ma_Dat_Phong
            JOIN   KHACHSAN k       ON k.Ma_Khach_San   = hhd.Ma_Khach_San
            LEFT JOIN DOITAC dt     ON dt.Ma_Doi_Tac    = k.Ma_Doi_Tac
            WHERE  {$commWhereSql}
        ");
        $stCommSvcTot->execute($commParams);
        $scopeValidSvcBase = round((float)$stCommSvcTot->fetchColumn(), 2);
    } catch (Throwable $e) {
        $scopeValidSvcBase = 0.0;
    }
    if (!empty($filteredCommissionRows)) {
        $commDispBids = array_values(array_unique(array_map(static fn($x) => (int)$x['Ma_Dat_Phong'], $filteredCommissionRows)));
        if (!empty($commDispBids)) {
            $cbIn = implode(',', $commDispBids);
            try {
                $stRowSvc = $db->query("
                    SELECT Ma_Dat_Phong, COALESCE(SUM(Thanh_Tien), 0) AS svc_sum
                    FROM   DATPHONG_DICHVU
                    WHERE  Ma_Dat_Phong IN ({$cbIn})
                    GROUP  BY Ma_Dat_Phong
                ");
                foreach ($stRowSvc->fetchAll(PDO::FETCH_ASSOC) as $_rs) {
                    $bookingServiceMap[(int)$_rs['Ma_Dat_Phong']] = round((float)$_rs['svc_sum'], 2);
                }
            } catch (Throwable $e) {
            }
        }
        foreach ($filteredCommissionRows as &$_cr) {
            $_crSvc  = $bookingServiceMap[(int)$_cr['Ma_Dat_Phong']] ?? 0.0;
            $_crBase = (float)($_cr['Co_So_Tinh'] ?? 0);
            $_cr['Doanh_Thu_Dich_Vu'] = $_crSvc;
            $_cr['Doanh_Thu_Phong']   = round(max(0.0, $_crBase - $_crSvc), 2);
        }
        unset($_cr);
    }
    $reportData['rows'] = $filteredCommissionRows;
    $reportData['summary']['valid_service_base'] = $scopeValidSvcBase;
    $reportData['summary']['valid_room_base']    = round(max(0.0, (float)($reportData['summary']['co_so_tinh_valid'] ?? 0) - $scopeValidSvcBase), 2);
}

// Live booking counts per 6 scopes for pill switcher tabs (Admin/Operator)
$commScopeCounts = [];
if ($canEdit && !empty($allowedHotelIds)) {
    $allInScopeH = implode(',', array_map('intval', $allowedHotelIds));
    foreach (array_keys($scopeOptions) as $scKey) {
        try {
            $scWhere = boBuildBookingScopeWhere('dp', 'k', $scKey);
            $commScopeCounts[$scKey] = (int)$db->query("
                SELECT COUNT(*)
                FROM HOA_HONG_DON hhd
                JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
                JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
                WHERE hhd.Ma_Khach_San IN ({$allInScopeH})
                  AND {$scWhere}
            ")->fetchColumn();
        } catch (Throwable $e) {
            $commScopeCounts[$scKey] = 0;
        }
    }
}

// Map đối tác theo khách sạn (chỉ đọc) phục vụ hiển thị Hình 5.30 & xuất CSV
$hotelPartnerMap = [];
if (!empty($allowedHotelIds)) {
    $allInPh = implode(',', array_map('intval', $allowedHotelIds));
    try {
        $stPm = $db->query("
            SELECT k.Ma_Khach_San, dt.Ten_Doi_Tac
            FROM   KHACHSAN k
            LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
            WHERE  k.Ma_Khach_San IN ({$allInPh})
        ");
        foreach ($stPm->fetchAll(PDO::FETCH_ASSOC) as $pmRow) {
            $hotelPartnerMap[(int)$pmRow['Ma_Khach_San']] = trim((string)($pmRow['Ten_Doi_Tac'] ?? ''));
        }
    } catch (Throwable $e) {
    }
}

if ($isCsvExport) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="Bao_Cao_Hoa_Hong_' . $dataScope . '_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Pham_Vi_Du_Lieu',
        'Ma_Don_Dat_Phong',
        'Ma_Khach_San',
        'Ten_Khach_San',
        'Doi_Tac',
        'Ngay_Dat',
        'Trang_Thai_Don',
        'Doanh_Thu_Phong_Truoc_VAT_VND',
        'Doanh_Thu_Dich_Vu_VND',
        'Co_So_Tinh_VND',
        'Ty_Le_Hoa_Hong_Pct',
        'Hoa_Hong_Du_Kien_VND',
        'Hoa_Hong_Thuc_Nhan_VND',
        'Trang_Thai_Ghi_Nhan',
    ], ',', '"', '\\');
    foreach ($filteredCommissionRows as $row) {
        $cm = getCommissionStatusMeta((string)($row['Trang_Thai_Ghi_Nhan'] ?? ''));
        $pName = $hotelPartnerMap[(int)($row['Ma_Khach_San'] ?? 0)] ?? '';
        fputcsv($out, [
            (string)$scopeMeta['label'],
            (string)($row['Ma_Don_Dat_Phong'] ?? ''),
            (int)($row['Ma_Khach_San'] ?? 0),
            (string)($row['Ten_Khach_San'] ?? ''),
            $pName !== '' ? $pName : 'Chưa liên kết đối tác',
            !empty($row['Ngay_Tao']) ? date('d/m/Y', strtotime((string)$row['Ngay_Tao'])) : '',
            (string)($row['Trang_Thai_Dat_Phong'] ?? ''),
            (float)($row['Doanh_Thu_Phong'] ?? ($row['Co_So_Tinh'] ?? 0)),
            (float)($row['Doanh_Thu_Dich_Vu'] ?? 0),
            (float)($row['Co_So_Tinh'] ?? 0),
            $row['Ty_Le_Hoa_Hong'] !== null ? number_format((float)$row['Ty_Le_Hoa_Hong'], 2, '.', '') : '',
            (float)($row['Tien_Hoa_Hong_Du_Kien'] ?? 0),
            (float)($row['Tien_Hoa_Hong_Thuc_Nhan'] ?? 0),
            $cm['label'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

// Tỷ lệ hiệu lực hiện tại & lịch sử thay đổi (đồng bộ đúng phạm vi khách sạn đang lọc — SEC-06)
$ratesList       = [];
$rateHistory     = [];
$ratesPage       = max(1, (int)($_GET['rates_page'] ?? 1));
$ratesPerPage    = 25;
$ratesTotalRows  = 0;
$ratesTotalPages = 1;
$ratesOffset     = 0;
if (!empty($allowedHotelIds)) {
    $scopeIdsForMeta = ($rawFilterHotel > 0 && in_array($rawFilterHotel, $allowedHotelIds, true))
        ? [$rawFilterHotel]
        : array_map('intval', $allowedHotelIds);
    $inPh = implode(',', $scopeIdsForMeta);
    $ratesTotalRows  = (int)$db->query("SELECT COUNT(*) FROM CAU_HINH_HOA_HONG c WHERE c.Ma_Khach_San IN ({$inPh})")->fetchColumn();
    $ratesTotalPages = max(1, (int)ceil($ratesTotalRows / $ratesPerPage));
    $ratesPage       = min($ratesPage, $ratesTotalPages);
    $ratesOffset     = ($ratesPage - 1) * $ratesPerPage;

    $ratesList = $db->query("
        SELECT c.*, k.Ten_Khach_San
        FROM   CAU_HINH_HOA_HONG c
        JOIN   KHACHSAN k ON k.Ma_Khach_San = c.Ma_Khach_San
        WHERE  c.Ma_Khach_San IN ({$inPh})
        ORDER  BY c.Ngay_Hieu_Luc DESC, c.Ma_Cau_Hinh DESC
        LIMIT  {$ratesPerPage} OFFSET {$ratesOffset}
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rateHistory = $db->query("
        SELECT l.*, k.Ten_Khach_San, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM   LICH_SU_HOA_HONG l
        JOIN   KHACHSAN k ON k.Ma_Khach_San = l.Ma_Khach_San
        JOIN   NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Ma_Nguoi_Thuc_Hien
        WHERE  l.Ma_Khach_San IN ({$inPh})
        ORDER  BY l.Ma_Lich_Su DESC
        LIMIT  30
    ")->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = (isHotelAdmin() ? 'Đối soát hoa hồng' : 'Đối soát & Quản lý hoa hồng') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/hoa-hong.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// Tiền thực thu theo từng đơn hiển thị (chỉ đọc) để hiển thị thẻ đối soát Hình 5.30
$bookingPaidMap = [];
if (!empty($filteredCommissionRows)) {
    $dispBookingIds = array_values(array_unique(array_map(static fn($x) => (int)$x['Ma_Dat_Phong'], $filteredCommissionRows)));
    if (!empty($dispBookingIds)) {
        $bIn = implode(',', $dispBookingIds);
        try {
            $stBp = $db->query("
                SELECT Ma_Dat_Phong, COALESCE(SUM(So_Tien), 0) AS paid_sum
                FROM   THANHTOAN
                WHERE  Ma_Dat_Phong IN ({$bIn}) AND Trang_Thai = 'thanh_cong'
                GROUP  BY Ma_Dat_Phong
            ");
            foreach ($stBp->fetchAll(PDO::FETCH_ASSOC) as $bp) {
                $bookingPaidMap[(int)$bp['Ma_Dat_Phong']] = round((float)$bp['paid_sum'], 2);
            }
        } catch (Throwable $e) {
        }
    }
}

$sum                     = $reportData['summary'];
$scopeValidBase          = (float)($sum['co_so_tinh_valid'] ?? 0);
$scopeCancelBase         = (float)($sum['co_so_tinh_cancelled'] ?? 0);
$scopePaidAmt            = (float)($sum['scope_paid_amt'] ?? 0);
$scopeRefAmt             = (float)($sum['scope_refunded_amt'] ?? 0);
$cancelledUnrefundedCnt  = (int)($sum['cancelled_unrefunded_count'] ?? 0);
$cancelledUnrefundedCash = (float)($sum['cancelled_unrefunded_cash'] ?? 0);
$commEst                 = (float)($sum['du_kien'] ?? 0);
$commAct                 = (float)($sum['thuc_nhan'] ?? 0);
// [BC162 / BUG-FIN-02] Tách tuyệt đối nghĩa vụ hoàn tiền trên đơn đã hủy ra khỏi phần ước tính chuyển khách sạn
$scopeValidNetPaid       = max(0.0, ($scopePaidAmt - $scopeRefAmt) - $cancelledUnrefundedCash);
$partnerNetEst           = max(0.0, $scopeValidNetPaid - $commAct);
$cfgHotels               = (int)($sum['configured_hotels_count'] ?? 0);
$totScopeHotels          = (int)($sum['total_scope_hotels_count'] ?? 0);
$unconfHotels            = max(0, $totScopeHotels - $cfgHotels);
$missValidCnt            = (int)($sum['missing_rate_valid_count'] ?? 0);
$roleLabelTxt            = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : ($userRole === 'operator' ? 'Vận hành' : 'Admin Tổng');
$histCommInfo            = getHistoricalCommissionAuditExplanation($db);

$commAlerts = [];
if ($cancelledUnrefundedCnt > 0 && $cancelledUnrefundedCash > 0.01) {
    $commAlerts[] = [
        'key'            => 'commission.cancelled_unrefunded_cash',
        'severity'       => 'action',
        'category'       => 'commission',
        'category_label' => 'Nghĩa vụ hoàn tiền',
        'title'          => $cancelledUnrefundedCnt . ' đơn đã hủy còn giữ ' . formatPrice($cancelledUnrefundedCash) . ' chờ hoàn trả (KHÔNG chuyển khách sạn, hoa hồng = 0 ₫)',
        'cause'          => 'Khoản tiền thu thành công trên đơn đã hủy là nghĩa vụ hoàn trả bắt buộc cho khách hàng, được loại trừ hoàn toàn khỏi hoa hồng thực nhận, phần chuyển khách sạn và mọi kỳ quyết toán.',
        'count'          => $cancelledUnrefundedCnt,
    ];
}
if ($unconfHotels > 0) {
    $commAlerts[] = [
        'key'            => 'commission.unconfigured_hotels',
        'severity'       => 'missing_data',
        'category'       => 'commission',
        'category_label' => 'Cấu hình tỷ lệ',
        'title'          => $unconfHotels . '/' . $totScopeHotels . ' khách sạn chưa có cấu hình tỷ lệ hoa hồng hiện hành',
        'cause'          => ($missValidCnt > 0 ? "Có {$missValidCnt} đơn hợp lệ chưa có tỷ lệ hiệu lực (đang ghi nhận 0 ₫). " : '')
            . ($commEst > 0 ? 'Số liệu dự kiến (' . formatPrice($commEst) . ') và thực nhận (' . formatPrice($commAct) . ') hiện đến từ snapshot lịch sử đã chốt cố định ' . ($histCommInfo['r73_locked_rate_pct'] !== null ? number_format((float)$histCommInfo['r73_locked_rate_pct'], 0) . '% trên ' . (int)$histCommInfo['r73_valid_count'] . ' đơn lịch sử cũ' : 'trên đơn cũ') . ' trong khi bảng cấu hình hiện hành có ' . (int)$histCommInfo['cau_hinh_active_count'] . ' bản ghi; hệ thống không tự gán tỷ lệ giả định cho đơn mới.' : 'Hệ thống không tự áp tỷ lệ giả định khi chưa có thỏa thuận hợp đồng.'),
        'count'          => $missValidCnt > 0 ? $missValidCnt : $unconfHotels,
    ];
}
if ((int)($sum['cancelled_count'] ?? 0) > 0) {
    $commAlerts[] = [
        'key'            => 'commission.cancelled_excluded',
        'severity'       => 'info',
        'category'       => 'commission',
        'category_label' => 'Loại trừ đơn hủy',
        'title'          => 'Đã loại trừ ' . (int)$sum['cancelled_count'] . ' đơn đã hủy (' . formatPrice($scopeCancelBase) . ') khỏi cơ sở tính hoa hồng hợp lệ',
        'cause'          => 'Cơ sở tính hoa hồng hợp lệ là ' . formatPrice($scopeValidBase) . ' trên ' . (int)$sum['valid_count'] . ' đơn hợp lệ (Tiền phòng trước thuế + Dịch vụ − Giảm giá, loại trừ thuế VAT 10% và không cộng thêm vào giá khách trả). Nguyên tắc ghi nhận hiện hành tính theo tỷ lệ thực thu ròng trên cơ sở doanh thu trước thuế VAT (chờ phê duyệt chính sách nếu chuyển sang mốc hoàn tất lưu trú).',
        'count'          => (int)$sum['cancelled_count'],
    ];
}

$exportQuery = http_build_query([
    'scope'     => $dataScope,
    'hotel_id'  => $filters['hotel_id'],
    'from_date' => $filters['from_date'],
    'to_date'   => $filters['to_date'],
    'status'    => $filters['status'],
    'q'         => $searchQ,
    'export'    => 'csv',
]);
$hasFilters = ($filters['hotel_id'] > 0 || $filters['from_date'] !== '' || $filters['to_date'] !== '' || $filters['status'] !== '' || $searchQ !== '' || $dataScope !== 'operational');
?>
<div class="ha-page">
    <!-- Hero Header (Ocean-blue modern theme) -->
    <section class="ha-page-hero" style="background:linear-gradient(135deg,#0c4a6e 0%,#0284c7 58%,#0ea5e9 100%);color:#fff;border:0;box-shadow:0 12px 30px -12px rgba(2,132,199,0.5)">
        <div>
            <span class="ha-eyebrow" style="color:#bae6fd"><i class="fa-solid fa-percent"></i> ĐỐI SOÁT HOA HỒNG &amp; QUYẾT TOÁN ĐỐI TÁC</span>
            <h1 style="color:#fff">Quản lý tiền chuyển khách sạn &amp; công nợ hoa hồng</h1>
            <p style="color:#e0f2fe">
                Cơ sở tính: Tiền phòng trước thuế + Dịch vụ − Giảm giá (loại trừ thuế VAT 10%, không cộng thêm vào giá khách trả).
            </p>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/dashboard/" class="ha-btn ha-btn--sm" style="background:#fff;color:#0369a1;border-color:#fff;font-weight:700">
                <i class="fa-solid fa-chart-line"></i> Thống kê doanh thu
            </a>
            <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="ha-btn ha-btn--sm" style="background:rgba(255,255,255,0.16);color:#fff;border-color:rgba(255,255,255,0.32)">
                <i class="fa-solid fa-chart-pie"></i> Báo cáo đối tác
            </a>
            <a href="<?= BASE_URL ?>admin/hoa-hong/?<?= e($exportQuery) ?>" class="ha-btn ha-btn--sm" style="background:rgba(255,255,255,0.16);color:#fff;border-color:rgba(255,255,255,0.32)">
                <i class="fa-solid fa-file-csv"></i> Xuất CSV
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div><?php endif; ?>
    <?php endif; ?>

    <!-- 5-Metric Commission Financial Strip (Calm neutral white cards, 0 duplicate hero box) -->
    <?php
    $commValidSvcBase  = (float)($sum['valid_service_base'] ?? 0.0);
    $commValidRoomBase = (float)($sum['valid_room_base'] ?? max(0.0, $scopeValidBase - $commValidSvcBase));
    ?>
    <section class="ha-grad-grid-5" aria-label="Tổng quan tài chính hoa hồng">
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Cơ sở tính hợp lệ (trước VAT)</span><span class="adm-stat-ico"><i class="fa-solid fa-file-invoice-dollar"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($scopeValidBase) ?></div>
            <div class="adm-stat-sub">Phòng <?= formatPrice($commValidRoomBase) ?> · DV <?= formatPrice($commValidSvcBase) ?> (<?= (int)$sum['valid_count'] ?>/<?= (int)$sum['count'] ?> đơn)</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Thực thu theo bộ lọc</span><span class="adm-stat-ico"><i class="fa-solid fa-wallet"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($scopePaidAmt) ?></div>
            <div class="adm-stat-sub">Đã hoàn xác nhận: <?= formatPrice($scopeRefAmt) ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Hoa hồng dự kiến</span><span class="adm-stat-ico"><i class="fa-solid fa-percent"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($commEst) ?></div>
            <div class="adm-stat-sub">Thiếu tỷ lệ (đơn hợp lệ): <?= (int)$missValidCnt ?> đơn</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Hoa hồng thực nhận</span><span class="adm-stat-ico"><i class="fa-solid fa-sack-dollar"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($commAct) ?></div>
            <div class="adm-stat-sub">KS cấu hình tỷ lệ: <?= $cfgHotels ?>/<?= $totScopeHotels ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Phần chuyển KS (ước tính)</span><span class="adm-stat-ico"><i class="fa-solid fa-building-columns"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($partnerNetEst) ?></div>
            <div class="adm-stat-sub">Chờ chi kỳ: <?= formatPrice($settlementData['pending_payout_total']) ?></div>
        </div>
    </section>

    <?php if (!empty($commAlerts)): ?>
        <?php if (function_exists('admRenderAlertStack')): ?>
            <?= admRenderAlertStack($commAlerts, ['max_visible' => 3, 'heading' => 'Ghi chú cấu hình & đối soát hoa hồng']) ?>
        <?php elseif (function_exists('haRenderAlertStack')): ?>
            <?= haRenderAlertStack($commAlerts, ['max_visible' => 3, 'heading' => 'Ghi chú cấu hình & đối soát hoa hồng']) ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    $hhDefaultSheet = 'orders';
    $hhReqSheet = trim((string)($_GET['sheet'] ?? ''));
    if (in_array($hhReqSheet, ['orders', 'settlements', 'rates', 'history'], true)) {
        $hhDefaultSheet = $hhReqSheet;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $pAct = trim((string)($_POST['action'] ?? ''));
        if (in_array($pAct, ['create_settlement', 'confirm_payout', 'cancel_settlement'], true)) {
            $hhDefaultSheet = 'settlements';
        } elseif (in_array($pAct, ['save_rate', 'deactivate_rate'], true)) {
            $hhDefaultSheet = 'rates';
        }
    } elseif (isset($_GET['rates_page']) && (int)$_GET['rates_page'] > 1) {
        $hhDefaultSheet = 'rates';
    }
    $settlementCnt = count($settlementData['rows'] ?? []);
    ?>
    <div class="bo-adm-tabs" role="tablist" aria-label="Phân khu đối soát hoa hồng" style="margin-bottom:0">
        <button type="button" class="bo-adm-tab-btn <?= $hhDefaultSheet === 'orders' ? 'is-active' : '' ?>" data-hh-sheet="orders" role="tab" aria-selected="<?= $hhDefaultSheet === 'orders' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-list-check" style="color:#0284c7"></i>
            <span>Hoa hồng theo đơn</span>
            <span class="bo-adm-tab-cnt"><?= number_format($totalRows) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $hhDefaultSheet === 'settlements' ? 'is-active' : '' ?>" data-hh-sheet="settlements" role="tab" aria-selected="<?= $hhDefaultSheet === 'settlements' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-file-invoice-dollar" style="color:#d97706"></i>
            <span>Quyết toán theo kỳ</span>
            <span class="bo-adm-tab-cnt"><?= number_format($settlementCnt) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $hhDefaultSheet === 'rates' ? 'is-active' : '' ?>" data-hh-sheet="rates" role="tab" aria-selected="<?= $hhDefaultSheet === 'rates' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-sliders" style="color:#059669"></i>
            <span>Tỷ lệ hoa hồng KS</span>
            <span class="bo-adm-tab-cnt"><?= number_format($ratesTotalRows) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $hhDefaultSheet === 'history' ? 'is-active' : '' ?>" data-hh-sheet="history" role="tab" aria-selected="<?= $hhDefaultSheet === 'history' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-clock-rotate-left" style="color:#6366f1"></i>
            <span>Lịch sử thay đổi</span>
            <span class="bo-adm-tab-cnt"><?= count($rateHistory) ?></span>
        </button>
    </div>

    <!-- ═══ SHEET 1: HOA HỒNG THEO ĐƠN ═══ -->
    <div class="bo-adm-tab-pane <?= $hhDefaultSheet === 'orders' ? 'is-active' : '' ?>" data-hh-pane="orders" style="display:<?= $hhDefaultSheet === 'orders' ? 'flex' : 'none' ?>;flex-direction:column;gap:20px">
    <!-- Filter Bar (Hình 5.30) -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/hoa-hong/" class="adm-filter-bar adm-filter-bar--auto">
            <input type="hidden" name="scope" value="<?= e($dataScope) ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="hhFilterQ">Từ khóa</label>
                <input id="hhFilterQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Mã đơn, khách sạn, đối tác...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhFilterHotel">Khách sạn</label>
                <select id="hhFilterHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả khách sạn (<?= count($hotels) ?>)</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhFilterStatus">Trạng thái ghi nhận</label>
                <select id="hhFilterStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach (['chua_cau_hinh', 'chua_du_dieu_kien', 'du_kien_dat_coc', 'du_dieu_kien', 'da_huy_hoac_hoan'] as $sc):
                        $sm = getCommissionStatusMeta($sc);
                    ?>
                    <option value="<?= e($sc) ?>" <?= $filters['status'] === $sc ? 'selected' : '' ?>><?= e($sm['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhFilterFrom">Từ ngày</label>
                <input id="hhFilterFrom" type="date" name="from_date" class="ha-input" value="<?= e($filters['from_date']) ?>">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhFilterTo">Đến ngày</label>
                <input id="hhFilterTo" type="date" name="to_date" class="ha-input" value="<?= e($filters['to_date']) ?>">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-filter"></i> Lọc</button>
                <?php if ($hasFilters): ?>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-btn ha-btn--soft">Xóa</a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- (Biểu mẫu cấu hình tỷ lệ được đưa vào Sheet 3: Tỷ lệ hoa hồng KS) -->

    <!-- Commission Reconciliation Cards (Nhóm 9 Hình 5.30 Layout) -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Bản ghi đối soát hoa hồng theo đơn (<?= number_format($totalRows) ?>)</h2>
                <p class="ha-card-sub">Hiển thị tách biệt giá trị thanh toán, tỷ lệ áp dụng, hoa hồng nền tảng và phần chuyển đối tác khách sạn.</p>
            </div>
            <span class="ha-badge ha-badge--slate">Trang <?= $page ?> / <?= $totalPages ?> · <?= $perPage ?> đơn/trang</span>
        </div>

        <?php if (empty($filteredCommissionRows)): ?>
            <?php if (function_exists('admRenderEmptyState')): ?>
                <?= admRenderEmptyState('Không có bản ghi đối soát hoa hồng nào phù hợp', 'Thử mở rộng khoảng thời gian hoặc đặt lại bộ lọc khách sạn/trạng thái.', 'fa-percent', $hasFilters ? 'Xóa bộ lọc' : '', $hasFilters ? (BASE_URL . 'admin/hoa-hong/') : '') ?>
            <?php else: ?>
                <div class="ha-empty"><i class="fa-solid fa-percent"></i><div>Không có dữ liệu phù hợp.</div></div>
            <?php endif; ?>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:12px">
            <?php foreach ($filteredCommissionRows as $row):
                $bid       = (int)$row['Ma_Dat_Phong'];
                $hid       = (int)$row['Ma_Khach_San'];
                $stCode    = (string)$row['Trang_Thai_Ghi_Nhan'];
                $cm        = getCommissionStatusMeta($stCode);
                $partnerNm = $hotelPartnerMap[$hid] ?? '';
                $baseVal   = (float)$row['Co_So_Tinh'];
                $paidVal   = $bookingPaidMap[$bid] ?? 0.0;
                $hhEst     = (float)$row['Tien_Hoa_Hong_Du_Kien'];
                $hhAct     = (float)$row['Tien_Hoa_Hong_Thuc_Nhan'];
                $rateTxt   = $row['Ty_Le_Hoa_Hong'] !== null ? number_format((float)$row['Ty_Le_Hoa_Hong'], 1) . '%' : 'Chưa cấu hình';
                $isCancel  = ((string)($row['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
                $toHotel   = $isCancel ? 0.0 : max(0.0, $paidVal - $hhAct);
                $cancelRefundDue = ($isCancel && $paidVal > 0.01) ? $paidVal : 0.0;
                $dtOrder   = function_exists('admFormatDateTime') ? admFormatDateTime((string)($row['Ngay_Tao'] ?? '')) : (string)($row['Ngay_Tao'] ?? '—');
                $detailUrl = isAdmin()
                    ? (BASE_URL . 'admin/dat-phong/?view_id=' . $bid)
                    : (BASE_URL . 'admin/ho-tro-don/?q=' . urlencode((string)$row['Ma_Don_Dat_Phong']));
                $flowDesc = match ($stCode) {
                    'du_dieu_kien'      => 'Đơn đã thanh toán đủ — Nền tảng ghi nhận hoa hồng thực nhận và đối soát chuyển phần còn lại cho khách sạn.',
                    'du_kien_dat_coc'   => 'Đơn đã đặt cọc / thanh toán một phần — Hoa hồng thực nhận tính trên doanh thu tính hoa hồng trước thuế VAT theo tỷ lệ thực thu ròng (loại trừ phần thuế VAT trong tiền cọc).',
                    'chua_du_dieu_kien' => 'Đơn chưa phát sinh thanh toán thành công — Chỉ theo dõi hoa hồng dự kiến, chưa đủ điều kiện quyết toán.',
                    'da_huy_hoac_hoan'  => 'Đơn đã hủy hoặc hoàn toàn bộ — Loại trừ khỏi cơ sở tính hoa hồng hợp lệ (0 ₫).',
                    default             => 'Khách sạn chưa có tỷ lệ hoa hồng hiệu lực tại thời điểm đặt — Không tự gán tỷ lệ giả định.',
                };
            ?>
            <article class="adm-recon-card" <?= $isCancel ? 'style="opacity:0.84"' : '' ?>>
                <div class="adm-recon-head">
                    <div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                            <a href="<?= e($detailUrl) ?>" style="font-weight:800;font-size:14.5px;color:#2563eb;text-decoration:none"><?= e((string)$row['Ma_Don_Dat_Phong']) ?></a>
                            <?php if (function_exists('admRenderStatusBadge')): ?>
                                <?= admRenderStatusBadge('booking', (string)($row['Trang_Thai_Dat_Phong'] ?? '')) ?>
                            <?php endif; ?>
                        </div>
                        <div style="font-weight:700;color:#0f172a;font-size:13.5px;margin-top:3px">#<?= $hid ?> · <?= e((string)$row['Ten_Khach_San']) ?></div>
                        <div style="font-size:12px;color:#64748b">
                            <i class="fa-regular fa-building"></i> <?= e($partnerNm !== '' ? $partnerNm : 'Chưa liên kết hồ sơ đối tác') ?>
                        </div>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <?php if (function_exists('admRenderStatusBadge')): ?>
                            <?= admRenderStatusBadge('commission', $stCode) ?>
                        <?php else: ?>
                            <span class="ha-badge" style="background:<?= e($cm['bg']) ?>;color:<?= e($cm['fg']) ?>"><?= e($cm['label']) ?></span>
                        <?php endif; ?>
                        <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--sm ha-btn--outline">Chi tiết</a>
                    </div>
                </div>

                <div class="adm-recon-banner">
                    <i class="fa-solid fa-circle-info" style="color:#0284c7;margin-right:6px"></i><?= e($flowDesc) ?>
                </div>

                <div class="adm-recon-metrics">
                    <?php
                    $rowSvcVal  = (float)($row['Doanh_Thu_Dich_Vu'] ?? 0.0);
                    $rowRoomVal = (float)($row['Doanh_Thu_Phong'] ?? max(0.0, $baseVal - $rowSvcVal));
                    ?>
                    <div class="adm-recon-metric">
                        <span>Cơ sở tính (Phòng / Dịch vụ) &amp; Thực thu</span>
                        <strong><?= formatPrice($baseVal) ?></strong>
                        <small style="color:#64748b">Phòng: <?= formatPrice($rowRoomVal) ?> · DV: <span style="color:#0284c7;font-weight:700"><?= formatPrice($rowSvcVal) ?></span> · Thực thu: <?= formatPrice($paidVal) ?></small>
                    </div>
                    <div class="adm-recon-metric">
                        <span>Tỷ lệ hoa hồng / <?= $cancelRefundDue > 0.01 ? 'Nghĩa vụ hoàn khách' : 'Chuyển KS' ?></span>
                        <strong><?= e($rateTxt) ?></strong>
                        <?php if ($cancelRefundDue > 0.01): ?>
                        <small style="color:#dc2626;font-weight:700">Chờ hoàn khách: <?= formatPrice($cancelRefundDue) ?></small>
                        <?php else: ?>
                        <small style="color:#334155">Chuyển KS (ước tính): <?= formatPrice($toHotel) ?></small>
                        <?php endif; ?>
                    </div>
                    <div class="adm-recon-metric">
                        <span>Hoa hồng dự kiến / Thực nhận</span>
                        <strong style="color:#059669"><?= formatPrice($hhAct) ?></strong>
                        <small style="color:#0284c7">Dự kiến: <?= formatPrice($hhEst) ?> · Ngày đặt: <?= e($dtOrder) ?></small>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
        <?php
        $pgFrom = $totalRows > 0 ? ($offset + 1) : 0;
        $pgTo   = min($totalRows, $offset + count($filteredCommissionRows));
        $pgParams = array_filter([
            'scope'     => $dataScope,
            'hotel_id'  => $filters['hotel_id'] > 0 ? $filters['hotel_id'] : '',
            'from_date' => $filters['from_date'],
            'to_date'   => $filters['to_date'],
            'status'    => $filters['status'],
            'q'         => $searchQ,
        ], static fn($v) => $v !== '' && $v !== 0);
        $pgBuildUrl = static function (int $p) use ($pgParams): string {
            $q = $pgParams;
            $q['page'] = $p;
            return BASE_URL . 'admin/hoa-hong/?' . http_build_query($q);
        };
        ?>
        <div class="ha-pagination">
            <div>Hiển thị <strong><?= number_format($pgFrom) ?>–<?= number_format($pgTo) ?></strong> / <strong><?= number_format($totalRows) ?></strong> bản ghi &bull; Trang <strong><?= $page ?></strong> / <strong><?= $totalPages ?></strong></div>
            <?php if ($totalPages > 1): ?>
            <div class="ha-page-links">
                <?php if ($page > 1): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($page - 1)) ?>" aria-label="Trang trước"><i class="fa-solid fa-chevron-left"></i></a>
                <?php endif; ?>
                <?php
                $pgStart = max(1, $page - 2);
                $pgEnd   = min($totalPages, $page + 2);
                if ($pgStart > 1): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl(1)) ?>">1</a>
                <?php if ($pgStart > 2): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <?php endif;
                for ($i = $pgStart; $i <= $pgEnd; $i++): ?>
                <a class="ha-page-link<?= $i === $page ? ' is-active' : '' ?>" href="<?= e($pgBuildUrl($i)) ?>"><?= $i ?></a>
                <?php endfor;
                if ($pgEnd < $totalPages): ?>
                <?php if ($pgEnd < $totalPages - 1): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($totalPages)) ?>"><?= $totalPages ?></a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($page + 1)) ?>" aria-label="Trang sau"><i class="fa-solid fa-chevron-right"></i></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
    </div><!-- /SHEET 1 -->

    <!-- ═══ SHEET 2: QUYẾT TOÁN THEO KỲ ═══ -->
    <div class="bo-adm-tab-pane <?= $hhDefaultSheet === 'settlements' ? 'is-active' : '' ?>" data-hh-pane="settlements" style="display:<?= $hhDefaultSheet === 'settlements' ? 'flex' : 'none' ?>;flex-direction:column;gap:20px">
    <!-- Kỳ đối soát & Quyết toán hoa hồng -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-file-invoice-dollar" style="color:#2563eb;margin-right:6px"></i>Đối soát &amp; Quyết toán hoa hồng theo kỳ</h2>
                <p class="ha-card-sub">
                    Chờ chi trả: <strong style="color:#d97706"><?= formatPrice($settlementData['pending_payout_total']) ?></strong> ·
                    Đã quyết toán: <strong style="color:#059669"><?= formatPrice($settlementData['settled_total']) ?></strong>
                </p>
            </div>
            <?php if (!$canSettle): ?>
            <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Chỉ Admin Tổng được tạo &amp; xác nhận quyết toán</span>
            <?php endif; ?>
        </div>

        <?php if ($canSettle): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/hoa-hong/" class="adm-filter-bar adm-filter-bar--auto" style="background:#f8fafc;padding:12px 14px;border-radius:12px;border:1px solid #e2e8f0;margin-bottom:16px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="create_settlement">
            <div class="adm-filter-field" style="min-width:210px">
                <label class="ha-label" for="hhSettleHotel">Khách sạn đối soát *</label>
                <select id="hhSettleHotel" name="ma_khach_san" required class="ha-select">
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>">#<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhSettleFrom">Từ ngày *</label>
                <input id="hhSettleFrom" type="date" name="tu_ngay" value="<?= date('Y-m-01') ?>" required class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhSettleTo">Đến ngày *</label>
                <input id="hhSettleTo" type="date" name="den_ngay" value="<?= date('Y-m-d') ?>" required class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhSettleNote">Ghi chú kỳ</label>
                <input id="hhSettleNote" type="text" name="ghi_chu" placeholder="VD: Đối soát tháng <?= date('m/Y') ?>" class="ha-input">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-plus"></i> Tạo kỳ đối soát</button>
            </div>
        </form>
        <?php endif; ?>

        <?php if (empty($settlementData['periods'])): ?>
            <?php if (function_exists('admRenderEmptyState')): ?>
                <?= admRenderEmptyState('Chưa có kỳ đối soát quyết toán nào', $canSettle ? 'Chọn khách sạn và khoảng ngày phía trên để tạo kỳ quyết toán từ các đơn đủ điều kiện.' : 'Các kỳ quyết toán do Admin Tổng khởi tạo và xác nhận chi trả sẽ hiển thị tại đây.', 'fa-file-invoice-dollar') ?>
            <?php else: ?>
                <div class="ha-empty"><i class="fa-solid fa-file-invoice-dollar"></i><div>Chưa có kỳ đối soát quyết toán nào.</div></div>
            <?php endif; ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Kỳ &amp; Khách sạn</th>
                        <th style="text-align:center">Số đơn</th>
                        <th style="text-align:right">Doanh thu thuần</th>
                        <th style="text-align:right">Hoa hồng quyết toán</th>
                        <th>Trạng thái &amp; Chứng từ</th>
                        <?php if ($canSettle): ?><th class="adm-col-actions">Xác nhận chi trả</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($settlementData['periods'] as $per):
                        $sm  = getSettlementStatusMeta((string)$per['Trang_Thai']);
                        $pid = (int)$per['Ma_Ky_Quyet_Toan'];
                        $dets = $settlementData['details_by_period'][$pid] ?? [];
                        $rangeTxt = function_exists('admFormatDateRange')
                            ? admFormatDateRange($per['Tu_Ngay'] ?? null, $per['Den_Ngay'] ?? null)
                            : ((string)$per['Tu_Ngay'] . ' → ' . (string)$per['Den_Ngay']);
                        $paidAt = !empty($per['Ngay_Xac_Nhan_Chuyen_Tien'])
                            ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$per['Ngay_Xac_Nhan_Chuyen_Tien']) : (string)$per['Ngay_Xac_Nhan_Chuyen_Tien'])
                            : '';
                    ?>
                    <tr>
                        <td>
                            <strong>Kỳ #<?= $pid ?></strong> · <?= e((string)$per['Ten_Khach_San']) ?>
                            <div style="font-size:11.5px;color:#64748b"><?= e($rangeTxt) ?></div>
                            <?php if (!empty($dets)): ?>
                            <div style="font-size:11px;color:#475569;margin-top:3px">
                                Đơn: <?= e(implode(', ', array_map(static fn($x) => $x['Ma_Don_Dat_Phong'] . ' (' . number_format((float)$x['Ty_Le_Hoa_Hong_Snapshot'], 1) . '%)', $dets))) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;font-weight:700"><?= (int)$per['So_Don_Hop_Le'] ?></td>
                        <td style="text-align:right">
                            <div style="font-weight:800;white-space:nowrap"><?= formatPrice((float)$per['Doanh_Thu_Thuan']) ?></div>
                            <div style="font-size:11px;color:#64748b;white-space:nowrap">Thu <?= formatPrice((float)$per['Tong_Thu_Hop_Le']) ?> − Hoàn <?= formatPrice((float)$per['Tong_Hoan_Thuc_Te']) ?></div>
                        </td>
                        <td style="text-align:right;font-weight:800;color:#059669;white-space:nowrap"><?= formatPrice((float)$per['Tong_Hoa_Hong_Phai_Quyet_Toan']) ?></td>
                        <td>
                            <?php if (function_exists('admRenderStatusBadge')): ?>
                                <?= admRenderStatusBadge('settlement', (string)$per['Trang_Thai']) ?>
                            <?php else: ?>
                                <span class="ha-badge" style="background:<?= e($sm['bg']) ?>;color:<?= e($sm['fg']) ?>"><?= e($sm['label']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($per['Ma_Chung_Tu_Chuyen_Tien'])): ?>
                            <div style="font-size:11.5px;color:#166534;margin-top:4px">
                                Chứng từ: <strong><?= e((string)$per['Ma_Chung_Tu_Chuyen_Tien']) ?></strong><?= $paidAt !== '' ? (' · ' . e($paidAt)) : '' ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <?php if ($canSettle): ?>
                        <td class="adm-col-actions">
                            <?php if (in_array((string)$per['Trang_Thai'], ['nhap', 'cho_xac_nhan_chi'], true)): ?>
                            <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="confirm_payout">
                                <input type="hidden" name="ma_ky_quyet_toan" value="<?= $pid ?>">
                                <label class="sr-only" for="hhChungTu_<?= $pid ?>">Mã chứng từ chuyển tiền kỳ #<?= $pid ?></label>
                                <input id="hhChungTu_<?= $pid ?>" type="text" name="ma_chung_tu" placeholder="Mã chứng từ..." required class="ha-input" style="width:128px;padding:5px 8px;font-size:12px">
                                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">Xác nhận chi</button>
                            </form>
                            <form method="POST" style="display:inline" data-adm-confirm="Bạn muốn hủy kỳ quyết toán #<?= $pid ?> và giải phóng các đơn liên quan?" data-adm-confirm-title="Hủy kỳ quyết toán" data-adm-confirm-tone="danger">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="cancel_settlement">
                                <input type="hidden" name="ma_ky_quyet_toan" value="<?= $pid ?>">
                                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm">Hủy kỳ</button>
                            </form>
                            <?php else: ?>
                            <span style="color:#64748b;font-size:12px">—</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    </div><!-- /SHEET 2 -->

    <!-- ═══ SHEET 3: TỶ LỆ HOA HỒNG KHÁCH SẠN ═══ -->
    <div class="bo-adm-tab-pane <?= $hhDefaultSheet === 'rates' ? 'is-active' : '' ?>" data-hh-pane="rates" style="display:<?= $hhDefaultSheet === 'rates' ? 'flex' : 'none' ?>;flex-direction:column;gap:20px">
    <?php if ($canEdit): ?>
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-sliders" style="color:#2563eb;margin-right:6px"></i>Cấu hình tỷ lệ hoa hồng theo khách sạn</h2>
                <p class="ha-card-sub">Giới hạn chính sách 0,1%–50%, chặn chồng lấn khoảng ngày hiệu lực trên cùng khách sạn; không ghi đè snapshot lịch sử các đơn đã khóa.</p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= number_format($ratesTotalRows) ?> cấu hình đã lưu</span>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/hoa-hong/" class="adm-filter-bar adm-filter-bar--auto">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_rate">
            <div class="adm-filter-field" style="min-width:210px">
                <label class="ha-label" for="hhRateHotel">Khách sạn *</label>
                <select id="hhRateHotel" name="ma_khach_san" required class="ha-select">
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhRatePct">Tỷ lệ (0,1–50%) *</label>
                <input id="hhRatePct" type="number" name="ty_le_phan_tram" step="0.1" min="0.1" max="50" required placeholder="VD: 12.0" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhRateFrom">Hiệu lực từ ngày *</label>
                <input id="hhRateFrom" type="date" name="ngay_hieu_luc" required value="<?= date('Y-m-d') ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhRateTo">Hiệu lực đến ngày (tùy chọn)</label>
                <input id="hhRateTo" type="date" name="hieu_luc_den" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhRateStatus">Trạng thái áp dụng</label>
                <select id="hhRateStatus" name="trang_thai" class="ha-select">
                    <option value="active">Đang áp dụng</option>
                    <option value="inactive">Ngưng áp dụng</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hhRateNote">Ghi chú hợp đồng</label>
                <input id="hhRateNote" type="text" name="ghi_chu" placeholder="VD: Phụ lục hợp đồng Q4/2026" class="ha-input">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu tỷ lệ</button>
            </div>
        </form>
    </section>
    <?php endif; ?>
        <section class="ha-card">
            <div class="ha-card-head">
                <h2 class="ha-card-title">Danh sách cấu hình tỷ lệ hiện hành (<?= number_format($ratesTotalRows) ?>)</h2>
            </div>
            <?php if (empty($ratesList)): ?>
                <div class="ha-empty" style="padding:22px 12px">
                    <i class="fa-solid fa-sliders"></i>
                    <div>Chưa có khách sạn nào được cấu hình tỷ lệ hoa hồng hiện hành.</div>
                </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table adm-table adm-table--dense">
                    <thead>
                        <tr><th>Khách sạn</th><th>Tỷ lệ</th><th>Kỳ hiệu lực</th><th>Trạng thái</th><?php if ($canEdit): ?><th class="adm-col-actions">Thao tác</th><?php endif; ?></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ratesList as $rl):
                            $effStartFmt = function_exists('admFormatDate') ? admFormatDate((string)($rl['Ngay_Hieu_Luc'] ?? '')) : (string)($rl['Ngay_Hieu_Luc'] ?? '—');
                            $effEndRaw   = extractCommissionEffectiveEndDate($rl);
                            $effEndFmt   = $effEndRaw !== null ? (function_exists('admFormatDate') ? admFormatDate($effEndRaw) : $effEndRaw) : 'Không giới hạn';
                            $cleanNote   = stripCommissionMetadataFromNote($rl['Ghi_Chu'] ?? null);
                            $isAct       = ((string)($rl['Trang_Thai'] ?? '') === 'active');
                        ?>
                        <tr>
                            <td>
                                <strong>#<?= (int)$rl['Ma_Khach_San'] ?> · <?= e((string)$rl['Ten_Khach_San']) ?></strong>
                                <?php if ($cleanNote !== ''): ?>
                                <div style="font-size:11.2px;color:#64748b"><?= e($cleanNote) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><strong style="color:#0284c7"><?= number_format((float)$rl['Ty_Le_Phan_Tram'], 1) ?>%</strong></td>
                            <td style="white-space:nowrap;font-size:12px"><?= e($effStartFmt) ?> → <?= e($effEndFmt) ?></td>
                            <td><span class="ha-badge <?= $isAct ? 'ha-badge--green' : 'ha-badge--slate' ?>"><?= $isAct ? 'Đang áp dụng' : 'Ngưng áp dụng' ?></span></td>
                            <?php if ($canEdit): ?>
                            <td class="adm-col-actions">
                                <?php if ($isAct): ?>
                                <form method="POST" style="display:inline;margin:0" data-adm-confirm="Ngưng áp dụng cấu hình hoa hồng #<?= (int)$rl['Ma_Cau_Hinh'] ?> của khách sạn #<?= (int)$rl['Ma_Khach_San'] ?>?" data-adm-confirm-title="Ngưng áp dụng tỷ lệ" data-adm-confirm-tone="danger">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="deactivate_rate">
                                    <input type="hidden" name="ma_cau_hinh" value="<?= (int)$rl['Ma_Cau_Hinh'] ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">Ngưng</button>
                                </form>
                                <?php else: ?>
                                <span style="color:#64748b;font-size:12px">—</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($ratesTotalRows > 0):
                $rpFrom = $ratesOffset + 1;
                $rpTo   = min($ratesTotalRows, $ratesOffset + count($ratesList));
                $rpParams = array_filter([
                    'scope'     => $dataScope,
                    'hotel_id'  => $filters['hotel_id'] > 0 ? $filters['hotel_id'] : '',
                    'from_date' => $filters['from_date'],
                    'to_date'   => $filters['to_date'],
                    'status'    => $filters['status'],
                    'q'         => $searchQ,
                    'page'      => $page > 1 ? $page : '',
                ], static fn($v) => $v !== '' && $v !== 0);
                $rpBuildUrl = static function (int $p) use ($rpParams): string {
                    $q = $rpParams;
                    $q['rates_page'] = $p;
                    return BASE_URL . 'admin/hoa-hong/?' . http_build_query($q);
                };
            ?>
            <div class="ha-pagination">
                <div>Hiển thị <strong><?= number_format($rpFrom) ?>–<?= number_format($rpTo) ?></strong> / <strong><?= number_format($ratesTotalRows) ?></strong> bản ghi &bull; Trang <strong><?= $ratesPage ?></strong> / <strong><?= $ratesTotalPages ?></strong></div>
                <?php if ($ratesTotalPages > 1): ?>
                <div class="ha-page-links">
                    <?php if ($ratesPage > 1): ?>
                    <a class="ha-page-link" href="<?= e($rpBuildUrl($ratesPage - 1)) ?>" aria-label="Trang trước"><i class="fa-solid fa-chevron-left"></i></a>
                    <?php endif; ?>
                    <?php
                    $rpStart = max(1, $ratesPage - 2);
                    $rpEnd   = min($ratesTotalPages, $ratesPage + 2);
                    for ($i = $rpStart; $i <= $rpEnd; $i++): ?>
                    <a class="ha-page-link<?= $i === $ratesPage ? ' is-active' : '' ?>" href="<?= e($rpBuildUrl($i)) ?>"><?= $i ?></a>
                    <?php endfor; ?>
                    <?php if ($ratesPage < $ratesTotalPages): ?>
                    <a class="ha-page-link" href="<?= e($rpBuildUrl($ratesPage + 1)) ?>" aria-label="Trang sau"><i class="fa-solid fa-chevron-right"></i></a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </section>
    </div><!-- /SHEET 3 -->

    <!-- ═══ SHEET 4: LỊCH SỬ THAY ĐỔI TỶ LỆ ═══ -->
    <div class="bo-adm-tab-pane <?= $hhDefaultSheet === 'history' ? 'is-active' : '' ?>" data-hh-pane="history" style="display:<?= $hhDefaultSheet === 'history' ? 'flex' : 'none' ?>;flex-direction:column;gap:20px">
        <section class="ha-card">
            <div class="ha-card-head">
                <h2 class="ha-card-title">Lịch sử thay đổi tỷ lệ hoa hồng (<?= count($rateHistory) ?>)</h2>
            </div>
            <?php if (empty($rateHistory)): ?>
                <div class="ha-empty" style="padding:22px 12px">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                    <div>Chưa phát sinh lịch sử điều chỉnh tỷ lệ hoa hồng.</div>
                </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table adm-table adm-table--dense">
                    <thead>
                        <tr><th>Thời điểm &amp; KS</th><th>Tỷ lệ</th><th>Người thực hiện</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rateHistory as $rh):
                            $chgFmt = function_exists('admFormatDateTime') ? admFormatDateTime((string)($rh['Ngay_Thay_Doi'] ?? '')) : (string)($rh['Ngay_Thay_Doi'] ?? '—');
                            $effFmt = function_exists('admFormatDate') ? admFormatDate((string)($rh['Ngay_Hieu_Luc'] ?? '')) : (string)($rh['Ngay_Hieu_Luc'] ?? '—');
                        ?>
                        <tr>
                            <td>
                                <strong><?= e((string)$rh['Ten_Khach_San']) ?></strong>
                                <div style="font-size:11.2px;color:#64748b"><?= e($chgFmt) ?> · Hiệu lực <?= e($effFmt) ?></div>
                            </td>
                            <td style="white-space:nowrap">
                                <?= $rh['Ty_Le_Cu'] !== null ? number_format((float)$rh['Ty_Le_Cu'], 1) . '%' : 'Mới' ?> → <strong><?= number_format((float)$rh['Ty_Le_Moi'], 1) ?>%</strong>
                            </td>
                            <td>
                                <div style="font-weight:600"><?= e((string)$rh['Ten_Nguoi_Thuc_Hien']) ?></div>
                                <?php if (!empty($rh['Ghi_Chu'])): ?>
                                <div style="font-size:11.2px;color:#64748b"><?= e((string)$rh['Ghi_Chu']) ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div><!-- /SHEET 4 -->
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var btns = document.querySelectorAll('[data-hh-sheet]');
    var panes = document.querySelectorAll('[data-hh-pane]');
    if (!btns.length || !panes.length) return;
    btns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = btn.getAttribute('data-hh-sheet');
            btns.forEach(function (b) {
                var act = (b === btn);
                b.classList.toggle('is-active', act);
                b.setAttribute('aria-selected', act ? 'true' : 'false');
            });
            panes.forEach(function (p) {
                var act = (p.getAttribute('data-hh-pane') === target);
                p.classList.toggle('is-active', act);
                p.style.display = act ? 'flex' : 'none';
            });
        });
    });
})();
</script>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
