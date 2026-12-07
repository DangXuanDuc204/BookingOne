<?php
/**
 * admin/thanh-toan/index.php
 * Nhật ký & Tra cứu Giao dịch Thanh toán (THANHTOAN + DATPHONG) — chỉ đọc (Read-only Audit Ledger).
 * - admin / operator: xem giao dịch toàn hệ thống (không cho phép POST sửa/giả mạo trạng thái thanh toán).
 * - hotel_admin: chỉ xem giao dịch của các khách sạn mình quản lý.
 * - customer / guest: bị chặn (403 / 302).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/payment-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/vnpay-functions.php')) {
    require_once __DIR__ . '/../../includes/vnpay-functions.php';
}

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
$isOpsOrAdm = canAccessOperations(); // operator, admin, super_admin
$isPartner  = isHotelAdmin();

if (!$isOpsOrAdm && !$isPartner) {
    renderBookingOne403Page('Bạn không có quyền truy cập trang theo dõi giao dịch thanh toán.');
}

$db   = (new Database())->getConnection();
$csrf = generateCsrfToken();

$qdrSuccess = '';
$qdrWarn    = '';
$qdrError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = trim((string)($_POST['action'] ?? ''));
    if (isAdmin() && $postAction === 'querydr_reconcile') {
        if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            $qdrError = 'Mã bảo mật CSRF không hợp lệ. Yêu cầu đối soát QueryDR bị từ chối.';
        } elseif (!function_exists('queryVnpayTransactionDr')) {
            http_response_code(503);
            $qdrError = 'Chưa nạp được hàm queryVnpayTransactionDr() để đối soát VNPAY.';
        } else {
            $txId = (int)($_POST['ma_thanh_toan'] ?? 0);
            if ($txId <= 0) {
                http_response_code(400);
                $qdrError = 'Mã giao dịch thanh toán không hợp lệ.';
            } else {
                $stTx = $db->prepare('SELECT Ma_Thanh_Toan, Ma_Dat_Phong, Ma_Giao_Dich, Cong_Thanh_Toan, Trang_Thai FROM THANHTOAN WHERE Ma_Thanh_Toan = :tid LIMIT 1');
                $stTx->execute([':tid' => $txId]);
                $txRow = $stTx->fetch(PDO::FETCH_ASSOC);
                if (!$txRow) {
                    http_response_code(404);
                    $qdrError = 'Không tìm thấy giao dịch thanh toán #' . $txId . '.';
                } elseif (strtolower((string)$txRow['Cong_Thanh_Toan']) !== 'vnpay') {
                    http_response_code(400);
                    $qdrError = 'Giao dịch #' . $txId . ' không thuộc cổng VNPAY nên không hỗ trợ QueryDR.';
                } elseif ((string)$txRow['Trang_Thai'] !== 'cho_thanh_toan') {
                    $qdrWarn = 'Giao dịch #' . $txId . ' (' . (string)$txRow['Ma_Giao_Dich'] . ') hiện ở trạng thái "' . (string)$txRow['Trang_Thai'] . '", không phải Chờ thanh toán.';
                } else {
                    $clientIp = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
                    if ($clientIp === '' || $clientIp === '::1') {
                        $clientIp = '127.0.0.1';
                    }
                    $qRes = queryVnpayTransactionDr(
                        $db,
                        (int)$txRow['Ma_Dat_Phong'],
                        (string)$txRow['Ma_Giao_Dich'],
                        $clientIp
                    );
                    $qStatus = (string)($qRes['status'] ?? '');
                    $qReason = (string)($qRes['reason'] ?? '');
                    $qMsg    = trim((string)($qRes['message'] ?? ''));
                    $txRefLbl = '#' . $txId . ' (' . (string)$txRow['Ma_Giao_Dich'] . ')';
                    if (!empty($qRes['ok'])) {
                        if ($qStatus === 'late_reconciliation_required') {
                            $qdrWarn = 'QueryDR VNPAY ' . $txRefLbl . ' — CẢNH BÁO THANH TOÁN MUỘN (Tiêu chí 9): ' . ($qMsg !== '' ? $qMsg : 'Đơn đã hủy trước khi tiền về, đã chuyển hàng đợi đối soát ngoại lệ (không tự khôi phục phòng).');
                        } else {
                            $qdrSuccess = 'Đối soát QueryDR VNPAY ' . $txRefLbl . ' thành công: ' . ($qMsg !== '' ? $qMsg : 'Đã đồng bộ trạng thái từ máy chủ VNPAY.');
                        }
                    } else {
                        $extraCode = '';
                        if (!empty($qRes['vnp_response_code'])) {
                            $extraCode = ' [vnp_ResponseCode=' . (string)$qRes['vnp_response_code'] . ']';
                        } elseif ($qReason !== '') {
                            $extraCode = ' [' . $qReason . ']';
                        }
                        $qdrError = 'Đối soát QueryDR VNPAY ' . $txRefLbl . ' chưa xác nhận thành công' . $extraCode . ': ' . ($qMsg !== '' ? $qMsg : 'Máy chủ VNPAY chưa xác nhận giao dịch (hệ thống giữ nguyên trạng thái trung thực).');
                    }
                }
            }
        }
    } else {
        renderBookingOne403Page('Trang giao dịch thanh toán chỉ phục vụ tra cứu đối soát; không cho phép sửa trạng thái giao dịch tại đây.', BASE_URL . 'admin/thanh-toan/', 'Quay về Nhật ký thanh toán');
    }
}
$hotels = $isOpsOrAdm
    ? getManageableHotelsForPartner($db, $userId, 'admin')
    : getManageableHotelsForPartner($db, $userId, $userRole);
$allowedHotelIds = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $hotels);
$activeScopeHid  = $isPartner ? resolvePartnerActiveHotelScope($hotels) : 0;

$filterHotel = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
$scopeError = '';
if ($filterHotel > 0 && !in_array($filterHotel, $allowedHotelIds, true)) {
    renderBookingOne403Page('Bạn không có quyền tra cứu giao dịch của khách sạn #' . $filterHotel . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/thanh-toan/', 'Quay về Nhật ký thanh toán');
}
$filterStatus  = trim((string)($_GET['status'] ?? ''));
$filterGateway = trim((string)($_GET['gateway'] ?? ''));
$searchQ       = trim((string)($_GET['q'] ?? ''));
$fromDate      = trim((string)($_GET['from_date'] ?? ''));
$toDate        = trim((string)($_GET['to_date'] ?? ''));

$ledgerFilters = [
    'hotel_id'  => $filterHotel,
    'status'    => $filterStatus,
    'gateway'   => $filterGateway,
    'q'         => $searchQ,
    'from_date' => $fromDate,
    'to_date'   => $toDate,
];

$rows       = [];
$summary    = getPaymentLedgerReconciliationSummary($db, $allowedHotelIds, $ledgerFilters);
$page       = max(1, (int)($_GET['page'] ?? 1));
$perPage    = 25;
$totalRows  = 0;
$totalPages = 1;
$offset     = 0;

if (!empty($allowedHotelIds)) {
    $scopeIds = ($filterHotel > 0 && in_array($filterHotel, $allowedHotelIds, true))
        ? [$filterHotel]
        : array_map('intval', $allowedHotelIds);
    $inPh   = implode(',', $scopeIds);
    $where  = ["dp.Ma_Khach_San IN ({$inPh})"];
    $params = [];

    if (in_array($filterStatus, VALID_TRANSACTION_STATUSES, true)) {
        $where[]       = 'tt.Trang_Thai = :st';
        $params[':st'] = $filterStatus;
    }
    if (in_array($filterGateway, VALID_PAYMENT_GATEWAYS, true)) {
        $where[]       = 'tt.Cong_Thanh_Toan = :gw';
        $params[':gw'] = $filterGateway;
    }
    if ($searchQ !== '') {
        $where[]       = '(dp.Ma_Don_Dat_Phong LIKE :q1 OR tt.Ma_Giao_Dich LIKE :q2 OR dp.Ten_Nguoi_Lien_He LIKE :q3)';
        $params[':q1'] = '%' . $searchQ . '%';
        $params[':q2'] = '%' . $searchQ . '%';
        $params[':q3'] = '%' . $searchQ . '%';
    }
    if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $where[]       = 'DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= :fd';
        $params[':fd'] = $fromDate;
    }
    if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $where[]       = 'DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) <= :td';
        $params[':td'] = $toDate;
    }

    $whereSql = implode(' AND ', $where);
    $stCount  = $db->prepare("
        SELECT COUNT(*)
        FROM   THANHTOAN tt
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE  {$whereSql}
    ");
    $stCount->execute($params);
    $totalRows  = (int)$stCount->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $stmt = $db->prepare("
        SELECT tt.*, dp.Ma_Don_Dat_Phong, dp.Tong_Tien AS Tong_Tien_Don, dp.Trang_Thai_Dat_Phong,
               dp.Trang_Thai_Thanh_Toan AS Don_Trang_Thai_TT, dp.Chinh_Sach_Coc_Ap_Dung, dp.Ty_Le_Coc_Ap_Dung, dp.So_Tien_Can_Coc,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.Thoi_Han_Giu_Cho, dp.Thoi_Han_Thanh_Toan_Coc,
               dp.Ten_Nguoi_Lien_He,
               k.Ten_Khach_San,
               (SELECT COUNT(*) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = tt.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong') AS Has_Paid_Tx,
               (SELECT COUNT(*) FROM HOANTIEN ht WHERE ht.Ma_Dat_Phong = tt.Ma_Dat_Phong AND ht.Trang_Thai = 'da_hoan_tien') AS So_Chung_Tu_Hoan
        FROM   THANHTOAN tt
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE  {$whereSql}
        ORDER  BY tt.Ma_Thanh_Toan DESC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['_state_meta'] = classifyPaymentTransactionState($r);
        $r['_class_meta'] = getPaymentDataClassMeta($r);
    }
    unset($r);
}

$statusBadges = [
    'cho_thanh_toan' => ['label' => 'Chờ thanh toán', 'bg' => '#fef3c7', 'fg' => '#92400e'],
    'thanh_cong'     => ['label' => 'Thành công',     'bg' => '#dcfce7', 'fg' => '#166534'],
    'that_bai'       => ['label' => 'Thất bại',       'bg' => '#fee2e2', 'fg' => '#991b1b'],
    'hoan_tien'      => ['label' => 'Đã hoàn tiền',   'bg' => '#e0e7ff', 'fg' => '#3730a3'],
];

$pageTitle = (isHotelAdmin() ? 'Thanh toán & Đối soát' : 'Nhật ký giao dịch thanh toán') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/thanh-toan.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// [BC178 / DEF-ADM-03] Tổng giá trị đơn đặt phòng hợp lệ (GMV) & Công nợ đồng bộ phạm vi đang lọc (kể cả ?q=, ?status=, ?gateway=)
$hasTxOnlyFilters = ($searchQ !== '' || $filterStatus !== '' || $filterGateway !== '');
$gmvSummary = [
    'total_bookings'     => 0,
    'valid_bookings'     => 0,
    'cancelled_bookings' => 0,
    'valid_gmv'          => 0.0,
];
$netCollectedDisplay = (float)$summary['net_collected'];
$verifiedRefSumDisp  = (float)$summary['verified_refund_sum'];
$verifiedRefCntDisp  = (int)$summary['verified_refund_cnt'];
$receivablesDisplay  = $summary['receivables'];

if (!empty($allowedHotelIds)) {
    $gmvScopeIds = ($filterHotel > 0 && in_array($filterHotel, $allowedHotelIds, true))
        ? [$filterHotel]
        : array_map('intval', $allowedHotelIds);
    $gmvInPh   = implode(',', $gmvScopeIds);
    $gmvWhere  = ["dp.Ma_Khach_San IN ({$gmvInPh})"];
    $gmvParams = [];

    if ($hasTxOnlyFilters) {
        $txSubWhere = ['tt_f.Ma_Dat_Phong = dp.Ma_Dat_Phong'];
        if (in_array($filterStatus, VALID_TRANSACTION_STATUSES, true)) {
            $txSubWhere[]       = 'tt_f.Trang_Thai = :gst';
            $gmvParams[':gst']  = $filterStatus;
        }
        if (in_array($filterGateway, VALID_PAYMENT_GATEWAYS, true)) {
            $txSubWhere[]       = 'tt_f.Cong_Thanh_Toan = :ggw';
            $gmvParams[':ggw']  = $filterGateway;
        }
        if ($searchQ !== '') {
            $txSubWhere[]       = '(dp.Ma_Don_Dat_Phong LIKE :gq1 OR tt_f.Ma_Giao_Dich LIKE :gq2 OR dp.Ten_Nguoi_Lien_He LIKE :gq3)';
            $gmvParams[':gq1']  = '%' . $searchQ . '%';
            $gmvParams[':gq2']  = '%' . $searchQ . '%';
            $gmvParams[':gq3']  = '%' . $searchQ . '%';
        }
        if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $txSubWhere[]       = 'DATE(COALESCE(tt_f.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= :gfd';
            $gmvParams[':gfd']  = $fromDate;
        }
        if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $txSubWhere[]       = 'DATE(COALESCE(tt_f.Ngay_Thanh_Toan, dp.Ngay_Tao)) <= :gtd';
            $gmvParams[':gtd']  = $toDate;
        }
        $txExistsCond = 'EXISTS (SELECT 1 FROM THANHTOAN tt_f WHERE ' . implode(' AND ', $txSubWhere) . ')';
        $gmvWhere[]   = $txExistsCond;
    } else {
        if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $gmvWhere[]        = 'DATE(dp.Ngay_Tao) >= :gfd';
            $gmvParams[':gfd'] = $fromDate;
        }
        if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $gmvWhere[]        = 'DATE(dp.Ngay_Tao) <= :gtd';
            $gmvParams[':gtd'] = $toDate;
        }
    }

    $gmvWhereSql = implode(' AND ', $gmvWhere);
    $stGmv = $db->prepare("
        SELECT COUNT(*) AS total_cnt,
               SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS valid_cnt,
               SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END) AS cancel_cnt,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS valid_gmv
        FROM   DATPHONG dp
        WHERE  {$gmvWhereSql}
    ");
    $stGmv->execute($gmvParams);
    if ($gRow = $stGmv->fetch(PDO::FETCH_ASSOC)) {
        $gmvSummary['total_bookings']     = (int)$gRow['total_cnt'];
        $gmvSummary['valid_bookings']     = (int)$gRow['valid_cnt'];
        $gmvSummary['cancelled_bookings'] = (int)$gRow['cancel_cnt'];
        $gmvSummary['valid_gmv']          = round((float)$gRow['valid_gmv'], 2);
    }

    if ($hasTxOnlyFilters) {
        $stRefF = $db->prepare("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0) AS total_amt
            FROM   HOANTIEN ht
            JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
            WHERE  ht.Trang_Thai = 'da_hoan_tien'
              AND  {$gmvWhereSql}
        ");
        $stRefF->execute($gmvParams);
        $refFRow            = $stRefF->fetch(PDO::FETCH_ASSOC) ?: [];
        $verifiedRefSumDisp = round((float)($refFRow['total_amt'] ?? 0), 2);
        $verifiedRefCntDisp = (int)($refFRow['cnt'] ?? 0);
        $netCollectedDisplay = round(max(0.0, (float)$summary['thanh_cong'] - $verifiedRefSumDisp), 2);

        $stRecF = $db->prepare("
            SELECT
                COALESCE(SUM(t.rem_amt), 0) AS total_rec,
                COALESCE(SUM(CASE WHEN t.is_overdue = 0 THEN t.rem_amt ELSE 0 END), 0) AS upcoming_rec,
                COALESCE(SUM(CASE WHEN t.is_overdue = 1 THEN t.rem_amt ELSE 0 END), 0) AS overdue_rec,
                SUM(CASE WHEN t.rem_amt > 0.01 THEN 1 ELSE 0 END) AS rec_bk_cnt,
                SUM(CASE WHEN t.rem_amt > 0.01 AND t.is_overdue = 0 THEN 1 ELSE 0 END) AS upcoming_cnt,
                SUM(CASE WHEN t.rem_amt > 0.01 AND t.is_overdue = 1 THEN 1 ELSE 0 END) AS overdue_cnt
            FROM (
                SELECT
                    dp.Ma_Dat_Phong,
                    GREATEST(0,
                        dp.Tong_Tien
                        - COALESCE((SELECT SUM(htg.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg WHERE htg.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htg.Trang_Thai = 'da_hoan_tien' AND htg.Loai_Hoan_Tien = 'boi_thuong_uu_dai'), 0)
                        - GREATEST(0,
                            COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong'), 0)
                            - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien'), 0)
                        )
                    ) AS rem_amt,
                    CASE WHEN dp.Ngay_Tra_Phong < CURDATE()
                           OR (dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(tp2.So_Tien) FROM THANHTOAN tp2 WHERE tp2.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp2.Trang_Thai = 'thanh_cong'), 0) <= 0.01)
                         THEN 1 ELSE 0 END AS is_overdue
                FROM DATPHONG dp
                WHERE dp.Trang_Thai_Dat_Phong != 'da_huy'
                  AND {$gmvWhereSql}
            ) t
        ");
        $stRecF->execute($gmvParams);
        $recFRow = $stRecF->fetch(PDO::FETCH_ASSOC) ?: [];
        $receivablesDisplay = [
            'total'        => round((float)($recFRow['total_rec'] ?? 0), 2),
            'upcoming'     => round((float)($recFRow['upcoming_rec'] ?? 0), 2),
            'overdue'      => round((float)($recFRow['overdue_rec'] ?? 0), 2),
            'bookings_cnt' => (int)($recFRow['rec_bk_cnt'] ?? 0),
            'upcoming_cnt' => (int)($recFRow['upcoming_cnt'] ?? 0),
            'overdue_cnt'  => (int)($recFRow['overdue_cnt'] ?? 0),
        ];
    }
}

$roleLabelTxt = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : ($userRole === 'operator' ? 'Vận hành' : 'Admin Tổng');
$pendingActionUrl = isAdmin()
    ? (BASE_URL . 'admin/dat-phong/?status=cho_xac_nhan' . ($filterHotel > 0 ? '&hotel_id=' . $filterHotel : ''))
    : (BASE_URL . 'admin/ho-tro-don/?overdue=1');

$payAlerts = [];
if ((int)$summary['unverified_hoan_count'] > 0) {
    $payAlerts[] = [
        'key'            => 'payments.unverified_refunds',
        'severity'       => 'action',
        'category'       => 'finance',
        'category_label' => 'Đối soát hoàn tiền',
        'title'          => (int)$summary['unverified_hoan_count'] . ' giao dịch hoàn tiền lịch sử (' . formatPrice($summary['unverified_hoan_sum']) . ') chưa có chứng từ chi hoàn',
        'cause'          => 'Các dòng hoàn tiền cũ chỉ ghi nhận trên sổ giao dịch thanh toán, chưa có chứng từ xác nhận chi hoàn (số chứng từ xác nhận: ' . (int)$summary['verified_refund_cnt'] . '). Hệ thống bảo toàn nguyên trạng lịch sử, không tự tạo chứng từ giả và không trừ vào thực thu thuần.',
        'count'          => (int)$summary['unverified_hoan_count'],
        'action_label'   => 'Mở hàng đợi hoàn tiền',
        'action_url'     => BASE_URL . 'admin/hoan-tien/',
    ];
}
if ((int)$summary['pending_expired_cnt'] > 0 || (int)$summary['pending_cancelled_cnt'] > 0) {
    $parts = [];
    if ((int)$summary['pending_expired_cnt'] > 0) {
        $parts[] = (int)$summary['pending_expired_cnt'] . ' GD quá hạn thanh toán/lưu trú (' . formatPrice($summary['pending_expired_sum']) . ')';
    }
    if ((int)$summary['pending_cancelled_cnt'] > 0) {
        $parts[] = (int)$summary['pending_cancelled_cnt'] . ' GD chờ treo trên đơn đã hủy (' . formatPrice($summary['pending_cancelled_sum']) . ')';
    }
    $payAlerts[] = [
        'key'            => 'payments.pending_breakdown',
        'severity'       => (int)$summary['pending_expired_cnt'] > 0 ? 'action' : 'info',
        'category'       => 'finance',
        'category_label' => 'Chờ thanh toán',
        'title'          => 'Bóc tách khoản Chờ thanh toán (' . formatPrice($summary['cho_thanh_toan']) . '): ' . formatPrice($summary['pending_active_dedup_sum']) . ' đang trong hạn',
        'cause'          => 'Bao gồm ' . implode(' và ', $parts) . '. Hệ thống không cộng dồn lượt thử lại trùng và chưa tính các khoản chờ vào doanh thu thực thu.',
        'count'          => (int)$summary['pending_expired_cnt'] + (int)$summary['pending_cancelled_cnt'],
        'action_label'   => isAdmin() ? 'Kiểm tra đơn đặt phòng' : 'Mở hỗ trợ đơn quá hạn',
        'action_url'     => $pendingActionUrl,
    ];
}
if ((int)$summary['failed_superseded_cnt'] > 0) {
    $payAlerts[] = [
        'key'            => 'payments.failed_superseded',
        'severity'       => 'info',
        'category'       => 'finance',
        'category_label' => 'Lượt thử thanh toán',
        'title'          => 'Có ' . (int)$summary['failed_superseded_cnt'] . ' giao dịch thất bại/hủy link (' . formatPrice($summary['failed_superseded_sum']) . ') thuộc đơn đã thu thành công ở lượt khác',
        'cause'          => 'Đây là link thanh toán cũ đã bị thay thế khi khách thanh toán lại thành công; giá trị thất bại thực sự chưa thu được là ' . formatPrice($summary['failed_unrecovered_sum']) . ' (' . (int)$summary['failed_unrecovered_cnt'] . ' GD).',
        'count'          => (int)$summary['failed_superseded_cnt'],
    ];
}
if ((int)$summary['pending_duplicate_retry_cnt'] > 0) {
    $payAlerts[] = [
        'key'            => 'payments.pending_duplicate_retry',
        'severity'       => 'info',
        'category'       => 'finance',
        'category_label' => 'Chống cộng trùng',
        'title'          => 'Phát hiện ' . (int)$summary['pending_duplicate_retry_cnt'] . ' lượt thử thanh toán chờ trùng trên cùng đơn đặt phòng',
        'cause'          => 'Đã tự động khử trùng theo từng đơn khi tính số tiền chờ trong hạn (' . formatPrice($summary['pending_active_dedup_sum']) . ').',
        'count'          => (int)$summary['pending_duplicate_retry_cnt'],
    ];
}
if ($summary['thanh_cong'] > 0 && $summary['by_class']['actual']['collected'] <= 0) {
    $payAlerts[] = [
        'key'            => 'payments.non_prod_notice',
        'severity'       => 'info',
        'category'       => 'finance',
        'category_label' => 'Phân loại dữ liệu',
        'title'          => 'Toàn bộ thực thu hiện tại (' . formatPrice($summary['thanh_cong']) . ') là dữ liệu lịch sử hoặc kiểm thử Sandbox — Thương mại xác minh: 0 ₫',
        'cause'          => 'Dữ liệu lịch sử chưa xác minh: ' . formatPrice($summary['by_class']['historical']['collected']) . ' (' . (int)$summary['by_class']['historical']['cnt'] . ' GD) · Kiểm thử VNPay Sandbox: ' . formatPrice($summary['by_class']['test']['collected']) . ' (' . (int)$summary['by_class']['test']['cnt'] . ' GD). Chế độ cổng thanh toán thực (LIVE) đang tắt.',
        'action_label'   => isAdmin() ? 'Xem phân loại dữ liệu' : '',
        'action_url'     => isAdmin() ? (BASE_URL . 'admin/dashboard/phan-loai-du-lieu.php') : '',
    ];
}

$hasActiveFilters = ($filterHotel > 0 || $filterGateway !== '' || $filterStatus !== '' || $searchQ !== '' || $fromDate !== '' || $toDate !== '');
?>
<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-credit-card"></i> ĐỐI SOÁT THANH TOÁN TOÀN HỆ THỐNG</span>
            <h1>Nhật ký giao dịch thanh toán</h1>
            <p>
                Vai trò: <strong><?= e($roleLabelTxt) ?></strong> · Sổ đối soát dòng tiền chỉ đọc (không cho phép sửa hoặc giả mạo trạng thái thanh toán).
                Phân tách rõ GMV đơn hợp lệ, thực thu, công nợ phải thu, chờ thanh toán, lượt thử thất bại và hoàn tiền lịch sử.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <?php if (isAdmin()): ?>
            <a href="<?= BASE_URL ?>admin/thanh-toan/vnpay-sandbox-test.php" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-flask-vial"></i> Kiểm thử VNPay Sandbox
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/hoan-tien/" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-rotate-left"></i> Xử lý hoàn tiền
            </a>
            <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                <i class="fa-solid fa-percent"></i> Đối soát hoa hồng
            </a>
        </div>
    </section>

    <?php if ($scopeError !== ''): ?>
    <div class="ha-alert ha-alert--error">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= e($scopeError) ?></span>
    </div>
    <?php endif; ?>
    <?php if ($qdrSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success">
        <i class="fa-solid fa-circle-check"></i>
        <span><?= e($qdrSuccess) ?></span>
    </div>
    <?php endif; ?>
    <?php if ($qdrWarn !== ''): ?>
    <div class="ha-alert ha-alert--warn">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <span><?= e($qdrWarn) ?></span>
    </div>
    <?php endif; ?>
    <?php if ($qdrError !== ''): ?>
    <div class="ha-alert ha-alert--error">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= e($qdrError) ?></span>
    </div>
    <?php endif; ?>

    <?php if ($hasTxOnlyFilters): ?>
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;padding:9px 13px;border-radius:10px;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;font-size:12.4px">
        <span>
            <i class="fa-solid fa-filter" style="margin-right:5px;color:#2563eb"></i>
            <strong>Đang lọc theo bộ lọc giao dịch:</strong>
            Toàn bộ 5 thẻ KPI bên dưới đồng bộ theo <strong><?= number_format($totalRows) ?> giao dịch</strong> / <strong><?= number_format($gmvSummary['total_bookings']) ?> đơn</strong> khớp bộ lọc hiện tại.
        </span>
        <a href="<?= BASE_URL ?>admin/thanh-toan/" class="ha-btn ha-btn--outline ha-btn--sm" style="padding:3px 9px;font-size:11.6px">
            <i class="fa-solid fa-rotate-left"></i> Xóa bộ lọc · Xem toàn hệ thống
        </a>
    </div>
    <?php endif; ?>

    <!-- 5-Metric Financial Reconciliation Strip (Calm neutral white cards) -->
    <section class="ha-grad-grid-5" aria-label="Tổng quan tài chính thanh toán">
        <div class="adm-stat-card">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">
                    Tổng giá trị đơn hợp lệ (GMV)
                    <?php if ($hasTxOnlyFilters): ?>
                    <span class="ha-badge ha-badge--blue" style="font-size:9.8px;padding:1px 5px;margin-left:4px">Theo bộ lọc (<?= number_format($totalRows) ?> GD)</span>
                    <?php endif; ?>
                </span>
                <span class="adm-stat-ico"><i class="fa-solid fa-file-invoice-dollar"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($gmvSummary['valid_gmv']) ?></div>
            <div class="adm-stat-sub"><?= number_format($gmvSummary['valid_bookings']) ?> hợp lệ / <?= number_format($gmvSummary['total_bookings']) ?> đơn (<?= number_format($gmvSummary['cancelled_bookings']) ?> hủy)</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Tiền thực thu thuần</span><span class="adm-stat-ico"><i class="fa-solid fa-sack-dollar"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($netCollectedDisplay) ?></div>
            <div class="adm-stat-sub"><?= (int)$summary['thanh_cong_cnt'] ?> GD thành công · Sandbox: <?= formatPrice($summary['by_class']['test']['collected']) ?></div>
        </div>
        <div class="adm-stat-card<?= (float)$receivablesDisplay['overdue'] > 0 ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top">
                <span class="adm-stat-lbl">
                    Công nợ còn phải thu
                    <?php if ($hasTxOnlyFilters): ?>
                    <span class="ha-badge ha-badge--blue" style="font-size:9.8px;padding:1px 5px;margin-left:4px">Theo bộ lọc</span>
                    <?php endif; ?>
                </span>
                <span class="adm-stat-ico"><i class="fa-solid fa-hourglass-half"></i></span>
            </div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($receivablesDisplay['total']) ?></div>
            <div class="adm-stat-sub">Sắp tới: <?= formatPrice($receivablesDisplay['upcoming']) ?> · Quá hạn: <?= formatPrice($receivablesDisplay['overdue']) ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Chờ thanh toán (<?= (int)$summary['cho_thanh_toan_cnt'] ?> GD)</span><span class="adm-stat-ico"><i class="fa-solid fa-clock"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($summary['cho_thanh_toan']) ?></div>
            <div class="adm-stat-sub">Trong hạn: <?= formatPrice($summary['pending_active_dedup_sum']) ?> · Quá hạn/Hủy: <?= formatPrice($summary['pending_expired_sum'] + $summary['pending_cancelled_sum']) ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Thất bại &amp; Hoàn lịch sử</span><span class="adm-stat-ico"><i class="fa-solid fa-circle-xmark"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($summary['that_bai']) ?></div>
            <div class="adm-stat-sub">Thất bại: <?= (int)$summary['that_bai_cnt'] ?> (cũ đã thu: <?= (int)$summary['failed_superseded_cnt'] ?>) · Hoàn LS: <?= (int)$summary['unverified_hoan_count'] ?></div>
        </div>
    </section>

    <!-- Data Classification & Reconciliation Summary Strip (Calm neutral strip) -->
    <div class="adm-scope-banner" aria-label="Phân tách nguồn thu thanh toán">
        <span>
            <i class="fa-solid fa-scale-balanced" style="color:#0064D2;margin-right:6px"></i>
            <strong>Thương mại xác minh:</strong> <?= formatPrice($summary['by_class']['actual']['collected']) ?> (<?= (int)$summary['by_class']['actual']['cnt'] ?> GD) ·
            <strong>VNPay Sandbox:</strong> <?= formatPrice($summary['by_class']['test']['collected']) ?> (<?= (int)$summary['by_class']['test']['cnt'] ?> GD) ·
            <strong>Lịch sử chưa xác minh:</strong> <?= formatPrice($summary['by_class']['historical']['collected']) ?> (<?= (int)$summary['by_class']['historical']['cnt'] ?> GD)
        </span>
        <span style="font-size:12px;color:#64748b">
            Hoàn xác nhận: <strong><?= formatPrice($verifiedRefSumDisp) ?></strong> (<?= $verifiedRefCntDisp ?>) · Hoàn LS: <?= (int)$summary['unverified_hoan_count'] ?> (<?= formatPrice($summary['unverified_hoan_sum']) ?>)
        </span>
    </div>

    <?php if (!empty($payAlerts)): ?>
        <?php if (function_exists('admRenderAlertStack')): ?>
            <?= admRenderAlertStack($payAlerts, ['max_visible' => 3, 'heading' => 'Cảnh báo & ghi chú đối soát dòng tiền']) ?>
        <?php elseif (function_exists('haRenderAlertStack')): ?>
            <?= haRenderAlertStack($payAlerts, ['max_visible' => 3, 'heading' => 'Cảnh báo & ghi chú đối soát dòng tiền']) ?>
        <?php endif; ?>
    <?php endif; ?>

    <!-- Filter Bar -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/thanh-toan/" class="adm-filter-bar adm-filter-bar--auto">
            <div class="adm-filter-field">
                <label class="ha-label" for="ttFilterHotel">Khách sạn</label>
                <select id="ttFilterHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả khách sạn (<?= count($hotels) ?>)</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= $filterHotel === (int)$h['Ma_Khach_San'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ttFilterGw">Cổng thanh toán</label>
                <select id="ttFilterGw" name="gateway" class="ha-select">
                    <option value="">Tất cả cổng</option>
                    <option value="vnpay" <?= $filterGateway === 'vnpay' ? 'selected' : '' ?>>VNPay</option>
                    <option value="bank_transfer" <?= $filterGateway === 'bank_transfer' ? 'selected' : '' ?>>Chuyển khoản</option>
                    <option value="momo" <?= $filterGateway === 'momo' ? 'selected' : '' ?>>MoMo</option>
                    <option value="cash" <?= $filterGateway === 'cash' ? 'selected' : '' ?>>Tiền mặt</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ttFilterStatus">Trạng thái GD</label>
                <select id="ttFilterStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach ($statusBadges as $k => $meta): ?>
                    <option value="<?= e($k) ?>" <?= $filterStatus === $k ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ttFilterFrom">Từ ngày</label>
                <input id="ttFilterFrom" type="date" name="from_date" class="ha-input" value="<?= e($fromDate) ?>">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ttFilterTo">Đến ngày</label>
                <input id="ttFilterTo" type="date" name="to_date" class="ha-input" value="<?= e($toDate) ?>">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ttFilterQ">Từ khóa</label>
                <input id="ttFilterQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Mã đơn, mã GD, tên khách...">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-filter"></i> Lọc</button>
                <?php if ($hasActiveFilters): ?>
                <a href="<?= BASE_URL ?>admin/thanh-toan/" class="ha-btn ha-btn--soft">Đặt lại</a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- Ledger Table -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách giao dịch thanh toán (<?= number_format($totalRows) ?>)</h2>
                <p class="ha-card-sub">KPI tổng hợp đầy đủ toàn bộ <?= number_format((int)$summary['count']) ?> giao dịch khớp bộ lọc; phân trang <?= $perPage ?> giao dịch mỗi trang.</p>
            </div>
            <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Sổ đối soát chỉ đọc</span>
        </div>

        <?php if (empty($rows)): ?>
            <?php if (function_exists('admRenderEmptyState')): ?>
                <?= admRenderEmptyState('Không có giao dịch thanh toán nào phù hợp', 'Thử thay đổi bộ lọc khách sạn, cổng thanh toán, trạng thái hoặc khoảng thời gian.', 'fa-credit-card', $hasActiveFilters ? 'Xóa bộ lọc' : '', $hasActiveFilters ? (BASE_URL . 'admin/thanh-toan/') : '') ?>
            <?php else: ?>
                <div class="ha-empty">
                    <i class="fa-regular fa-credit-card"></i>
                    <div>Không có giao dịch thanh toán nào phù hợp bộ lọc.</div>
                </div>
            <?php endif; ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Mã GD &amp; Thời gian</th>
                        <th>Đơn đặt phòng &amp; Khách sạn</th>
                        <th>Cổng &amp; Nguồn dữ liệu</th>
                        <th class="adm-money">Số tiền GD / Đơn</th>
                        <th>Trạng thái &amp; Đối soát</th>
                        <th>Nội dung</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $txSt = (string)$row['Trang_Thai'];
                        $bm = $statusBadges[$txSt] ?? ['label' => 'Chưa rõ', 'bg' => '#f1f5f9', 'fg' => '#334155'];
                        $donMeta = getBookingPaymentStatusMeta((string)($row['Don_Trang_Thai_TT'] ?? 'chua_thanh_toan'), $row);
                        $gwLabel = function_exists('admGetPaymentGatewayLabel')
                            ? admGetPaymentGatewayLabel((string)$row['Cong_Thanh_Toan'])
                            : getPaymentGatewayLabel((string)$row['Cong_Thanh_Toan']);
                        $txDateFmt = function_exists('admFormatDateTime')
                            ? admFormatDateTime((string)($row['Ngay_Thanh_Toan'] ?? ''))
                            : (string)($row['Ngay_Thanh_Toan'] ?? '—');
                        $stateMeta = $row['_state_meta'] ?? ['note' => '', 'severity' => 'info'];
                        $classMeta = $row['_class_meta'] ?? ['label' => 'Lịch sử', 'bg' => '#f1f5f9', 'fg' => '#475569'];
                        $bookingUrl = isAdmin()
                            ? (BASE_URL . 'admin/dat-phong/?view_id=' . (int)$row['Ma_Dat_Phong'])
                            : (BASE_URL . 'admin/ho-tro-don/?q=' . urlencode((string)$row['Ma_Don_Dat_Phong']));
                    ?>
                    <tr>
                        <td class="adm-nowrap">
                            <div style="font-weight:800;color:#0f172a;font-variant-numeric:tabular-nums">#<?= (int)$row['Ma_Thanh_Toan'] ?></div>
                            <?php if (!empty($row['Ma_Giao_Dich'])): ?>
                                <div style="font-size:11.2px;color:#0064D2;font-weight:700;font-family:var(--bo-font-mono,monospace);white-space:nowrap"><?= e((string)$row['Ma_Giao_Dich']) ?></div>
                            <?php endif; ?>
                            <div style="font-size:11.2px;color:#64748b"><?= e($txDateFmt) ?></div>
                        </td>
                        <td>
                            <a href="<?= e($bookingUrl) ?>" class="adm-nowrap" style="font-weight:800;color:#0f172a;text-decoration:none;font-variant-numeric:tabular-nums"><?= e((string)$row['Ma_Don_Dat_Phong']) ?></a>
                            <div style="font-size:12px;color:#334155"><?= e((string)$row['Ten_Nguoi_Lien_He']) ?></div>
                            <div style="font-size:11.5px;color:#64748b"><?= e((string)$row['Ten_Khach_San']) ?></div>
                            <div style="font-size:11px;color:#0064D2;font-weight:600;margin-top:2px">TT Đơn: <?= e($donMeta['label']) ?></div>
                        </td>
                        <td>
                            <div><span class="ha-badge ha-badge--slate"><?= e($gwLabel) ?></span></div>
                            <div style="margin-top:4px">
                                <span class="ha-badge" style="background:<?= e($classMeta['bg']) ?>;color:<?= e($classMeta['fg']) ?>;font-size:10.5px"><?= e($classMeta['label']) ?></span>
                            </div>
                        </td>
                        <td class="adm-money">
                            <div style="font-weight:800;white-space:nowrap;color:<?= $txSt === 'thanh_cong' ? '#15803D' : ($txSt === 'that_bai' ? '#B91C1C' : '#0F172A') ?>">
                                <?= formatPrice((float)$row['So_Tien']) ?>
                            </div>
                            <div style="font-size:11.2px;color:#64748b;white-space:nowrap;font-weight:500">Đơn: <?= formatPrice((float)$row['Tong_Tien_Don']) ?></div>
                        </td>
                        <td>
                            <?php if (function_exists('admRenderStatusBadge')): ?>
                                <?= admRenderStatusBadge('payment', $txSt) ?>
                            <?php else: ?>
                                <span class="ha-badge" style="background:<?= e($bm['bg']) ?>;color:<?= e($bm['fg']) ?>"><?= e($bm['label']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($stateMeta['note'])):
                                $cleanStateNote = str_replace(
                                    ['chứng từ chi hoàn (HOANTIEN)', '(HOANTIEN)', 'HOANTIEN', 'THANHTOAN'],
                                    ['hồ sơ chi hoàn', '(chưa có hồ sơ chi hoàn)', 'hồ sơ chi hoàn', 'nhật ký thanh toán'],
                                    (string)$stateMeta['note']
                                );
                            ?>
                            <div style="margin-top:4px;font-size:11px;font-weight:600;line-height:1.35;color:<?= ($stateMeta['severity'] ?? '') === 'danger' ? '#b91c1c' : (($stateMeta['severity'] ?? '') === 'warn' ? '#b45309' : '#0369a1') ?>">
                                <?= e($cleanStateNote) ?>
                            </div>
                            <?php endif; ?>
                            <?php if (isAdmin() && $txSt === 'cho_thanh_toan' && strtolower((string)$row['Cong_Thanh_Toan']) === 'vnpay'):
                                $qdrActionQs = http_build_query(array_filter([
                                    'hotel_id'  => $filterHotel > 0 ? $filterHotel : '',
                                    'gateway'   => $filterGateway,
                                    'status'    => $filterStatus,
                                    'from_date' => $fromDate,
                                    'to_date'   => $toDate,
                                    'q'         => $searchQ,
                                    'page'      => $page > 1 ? $page : '',
                                ], static fn($v) => $v !== '' && $v !== 0));
                                $qdrFormAction = BASE_URL . 'admin/thanh-toan/' . ($qdrActionQs !== '' ? ('?' . $qdrActionQs) : '');
                            ?>
                            <form method="POST" action="<?= e($qdrFormAction) ?>" style="margin-top:6px">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="querydr_reconcile">
                                <input type="hidden" name="ma_thanh_toan" value="<?= (int)$row['Ma_Thanh_Toan'] ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--outline" style="font-size:11px;padding:4px 8px">
                                    <i class="fa-solid fa-rotate"></i> Đối soát QueryDR VNPAY
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:12px;color:#475569;word-break:break-word"><?= e((string)($row['Noi_Dung'] ?? '—')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $pgFrom = $totalRows > 0 ? ($offset + 1) : 0;
        $pgTo   = min($totalRows, $offset + count($rows));
        $pgParams = array_filter([
            'hotel_id'  => $filterHotel > 0 ? $filterHotel : '',
            'gateway'   => $filterGateway,
            'status'    => $filterStatus,
            'from_date' => $fromDate,
            'to_date'   => $toDate,
            'q'         => $searchQ,
        ], static fn($v) => $v !== '' && $v !== 0);
        $pgBuildUrl = static function (int $p) use ($pgParams): string {
            $q = $pgParams;
            $q['page'] = $p;
            return BASE_URL . 'admin/thanh-toan/?' . http_build_query($q);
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
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
