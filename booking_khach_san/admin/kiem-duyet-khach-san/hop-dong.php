<?php
/**
 * [BC93] Quản lý & Soạn / Ký kết / Xác minh Hợp đồng Hợp tác Đối tác BookingOne (HOP_DONG_DOI_TAC).
 * Hỗ trợ:
 *  - Admin / Operator soạn hợp đồng và gửi cho Đối tác
 *  - Đối tác (hotel_admin / applicant) xem điều khoản & chấp thuận / ký kết điện tử
 *  - Admin xác minh hiệu lực hợp đồng sau khi Đối tác đã ký
 *  - Xuất mẫu Hợp đồng Hợp tác BookingOne chuyên nghiệp (export-hop-dong-pdf.php)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/contract-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';

if (!isLoggedIn()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || isApiOrJsonRequest()) {
        http_response_code(401);
        echo 'Vui lòng đăng nhập.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$userEmail = currentUserEmail();
$csrf     = generateCsrfToken();

$isOpsOrAdmin = canAccessOperations();
$isPartner    = isHotelAdmin();
if (!$isOpsOrAdmin && !$isPartner) {
    renderBookingOne403Page('Bạn không có quyền truy cập phân hệ Hợp đồng Hợp tác.');
}

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $actionError = 'Mã bảo mật CSRF không hợp lệ.';
    } else {
        $act = trim((string)($_POST['contract_action'] ?? ''));
        if ($act === 'create_draft') {
            $res = createOrUpdatePartnerContractDraft($db, $userId, $userRole, $_POST);
        } elseif ($act === 'update_draft') {
            $res = updatePartnerContractDraft($db, $userId, $userRole, (int)($_POST['contract_id'] ?? 0), $_POST);
        } elseif ($act === 'create_renewal_draft') {
            $res = createPartnerContractRenewalDraft($db, $userId, $userRole, (int)($_POST['contract_id'] ?? 0), $_POST);
        } elseif ($act === 'send_to_partner') {
            $res = sendPartnerContractToSign($db, $userId, $userRole, (int)($_POST['contract_id'] ?? 0));
        } elseif ($act === 'partner_sign') {
            $res = partnerSignContract(
                $db,
                $userId,
                $userRole,
                $userEmail,
                (int)($_POST['contract_id'] ?? 0),
                trim((string)($_POST['signer_name'] ?? '')),
                (string)($_SERVER['REMOTE_ADDR'] ?? '')
            );
        } elseif ($act === 'admin_verify') {
            $res = adminVerifySignedContract($db, $userId, $userRole, (int)($_POST['contract_id'] ?? 0));
        } elseif ($act === 'reject_contract') {
            $res = rejectOrCancelPartnerContract($db, $userId, $userRole, (int)($_POST['contract_id'] ?? 0), trim((string)($_POST['reject_reason'] ?? '')));
        } else {
            $res = ['success' => false, 'http_status' => 400, 'message' => 'Thao tác không hợp lệ.'];
        }
        if (!empty($res['success'])) {
            $rawMsg = (string)($res['message'] ?? '');
            $actionSuccess = str_replace(
                ['(ban_thao)', '(cho_doi_tac_ky)', '(doi_tac_da_chap_thuan)', '(da_xac_minh)'],
                ['(Bản thảo)', '(Chờ đối tác ký)', '(Đối tác đã chấp thuận)', '(Đã xác minh hiệu lực)'],
                $rawMsg
            );
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = $res['message'] ?? 'Không thể xử lý hợp đồng.';
        }
    }
}

$prefillReqId     = $isOpsOrAdmin ? (int)($_GET['req_id'] ?? 0) : 0;
$prefillPartnerId = $isOpsOrAdmin ? (int)($_GET['partner_id'] ?? 0) : 0;
$editDraftId      = $isOpsOrAdmin ? (int)($_GET['edit_id'] ?? 0) : 0;
$editingContract  = null;
$prefill = [
    'contract_id' => 0, 'so_hop_dong' => '',
    'ma_yeu_cau' => $prefillReqId, 'ma_doi_tac' => 0, 'ma_khach_san' => 0,
    'ten_phap_nhan' => '', 'ma_so_thue' => '', 'ten_nguoi_dai_dien' => '',
    'chuc_vu_dai_dien' => 'Giám đốc / Đại diện hợp pháp',
    'email_doi_tac' => '', 'so_dien_thoai' => '', 'ten_khach_san' => '', 'dia_chi_khach_san' => '',
    'ty_le_hoa_hong' => '12.0', 'chinh_sach_thanh_toan' => 'deposit_percent',
    'ngay_bat_dau' => date('Y-m-d'), 'ngay_ket_thuc' => date('Y-m-d', strtotime('+1 year')),
    'ngay_hieu_luc' => '',
    'chinh_sach_huy_mac_dinh' => 'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác.',
    'dieu_khoan_bo_sung' => '',
];
if ($isOpsOrAdmin && $editDraftId > 0) {
    $stEdit = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1');
    $stEdit->execute([':id' => $editDraftId]);
    $editRow = $stEdit->fetch(PDO::FETCH_ASSOC);
    if ($editRow && (string)$editRow['Trang_Thai_Hop_Dong'] === 'ban_thao') {
        $editingContract                  = $editRow;
        $prefill['contract_id']           = (int)$editRow['Ma_Hop_Dong'];
        $prefill['so_hop_dong']           = (string)$editRow['So_Hop_Dong'];
        $prefill['ma_yeu_cau']            = (int)($editRow['Ma_Yeu_Cau'] ?? 0);
        $prefill['ma_doi_tac']            = (int)($editRow['Ma_Doi_Tac'] ?? 0);
        $prefill['ma_khach_san']          = (int)($editRow['Ma_Khach_San'] ?? 0);
        $prefill['ten_phap_nhan']         = (string)$editRow['Ten_Phap_Nhan'];
        $prefill['ma_so_thue']            = (string)($editRow['Ma_So_Thue'] ?? '');
        $prefill['ten_nguoi_dai_dien']    = (string)$editRow['Ten_Nguoi_Dai_Dien'];
        $prefill['chuc_vu_dai_dien']      = (string)($editRow['Chuc_Vu_Dai_Dien'] ?? 'Đại diện hợp pháp');
        $prefill['email_doi_tac']         = (string)$editRow['Email_Doi_Tac'];
        $prefill['so_dien_thoai']         = (string)$editRow['So_Dien_Thoai'];
        $prefill['ten_khach_san']         = (string)$editRow['Ten_Khach_San'];
        $prefill['dia_chi_khach_san']     = (string)$editRow['Dia_Chi_Khach_San'];
        $prefill['ty_le_hoa_hong']        = number_format((float)$editRow['Ty_Le_Hoa_Hong'], 1, '.', '');
        $prefill['chinh_sach_thanh_toan'] = (string)$editRow['Chinh_Sach_Thanh_Toan'];
        $prefill['ngay_bat_dau']          = (string)$editRow['Ngay_Bat_Dau'];
        $prefill['ngay_ket_thuc']         = (string)$editRow['Ngay_Ket_Thuc'];
        $prefill['chinh_sach_huy_mac_dinh'] = (string)$editRow['Chinh_Sach_Huy_Mac_Dinh'];
        $prefill['dieu_khoan_bo_sung']    = (string)($editRow['Dieu_Khoan_Bo_Sung'] ?? '');
    } elseif ($editRow) {
        $actionError = 'Hợp đồng ' . (string)$editRow['So_Hop_Dong'] . ' không ở trạng thái Bản thảo nên không thể chỉnh sửa nội dung.';
    }
} elseif ($isOpsOrAdmin && $prefillReqId > 0) {
    $stPre = $db->prepare('SELECT * FROM YEU_CAU_HOP_TAC WHERE Ma_Yeu_Cau = :id LIMIT 1');
    $stPre->execute([':id' => $prefillReqId]);
    if ($rPre = $stPre->fetch(PDO::FETCH_ASSOC)) {
        $prefill['ma_doi_tac'] = (int)($rPre['Ma_Doi_Tac_Tao'] ?? 0);
        $prefill['ma_khach_san'] = (int)($rPre['Ma_Khach_San_Tao'] ?? ($rPre['Ma_Khach_San_Lien_Ket'] ?? 0));
        $prefill['ten_phap_nhan'] = (string)$rPre['Ten_Phap_Nhan'];
        $prefill['ma_so_thue'] = (string)($rPre['Ma_So_Thue'] ?? '');
        $prefill['ten_nguoi_dai_dien'] = (string)$rPre['Ten_Nguoi_Dai_Dien'];
        $prefill['chuc_vu_dai_dien'] = (string)($rPre['Chuc_Vu_Dai_Dien'] ?? 'Đại diện hợp pháp');
        $prefill['email_doi_tac'] = (string)$rPre['Email'];
        $prefill['so_dien_thoai'] = (string)$rPre['So_Dien_Thoai'];
        $prefill['ten_khach_san'] = (string)$rPre['Ten_Khach_San'];
        $prefill['dia_chi_khach_san'] = (string)$rPre['Dia_Chi'];
    }
} elseif ($isOpsOrAdmin && $prefillPartnerId > 0) {
    $stDtPre = $db->prepare("
        SELECT dt.*, u.Ho_Ten AS User_Ho_Ten, u.Email AS User_Email, u.So_Dien_Thoai AS User_Phone,
               k.Ma_Khach_San AS First_Hotel_Id, k.Ten_Khach_San AS First_Hotel_Name, k.Dia_Chi AS First_Hotel_Addr
        FROM   DOITAC dt
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = dt.Ma_Nguoi_Dung
        LEFT JOIN KHACHSAN k  ON k.Ma_Doi_Tac = dt.Ma_Doi_Tac
        WHERE  dt.Ma_Doi_Tac = :pid
        ORDER  BY k.Ma_Khach_San ASC
        LIMIT  1
    ");
    $stDtPre->execute([':pid' => $prefillPartnerId]);
    if ($dPre = $stDtPre->fetch(PDO::FETCH_ASSOC)) {
        $prefill['ma_doi_tac']         = (int)$dPre['Ma_Doi_Tac'];
        $prefill['ma_khach_san']       = (int)($dPre['First_Hotel_Id'] ?? 0);
        $prefill['ten_phap_nhan']      = (string)($dPre['Ten_Cong_Ty'] ?: $dPre['Ten_Doi_Tac']);
        $prefill['ma_so_thue']         = (string)($dPre['Ma_So_Thue'] ?? '');
        $prefill['ten_nguoi_dai_dien'] = (string)($dPre['User_Ho_Ten'] ?? '');
        $prefill['email_doi_tac']      = (string)($dPre['User_Email'] ?? '');
        $prefill['so_dien_thoai']      = (string)($dPre['User_Phone'] ?? '');
        $prefill['ten_khach_san']      = (string)($dPre['First_Hotel_Name'] ?? $dPre['Ten_Doi_Tac']);
        $prefill['dia_chi_khach_san']  = (string)($dPre['First_Hotel_Addr'] ?? ($dPre['Dia_Chi'] ?? ''));
    }
}

$partnerHotels        = [];
$activeScopeHid       = 0;
$partnerScopeProfiles = [];

$contracts = [];
if ($isOpsOrAdmin) {
    // Admin/Operator KPI & paginated listing queries are executed below (after hotel_admin early exit)
} else {
    $partnerHotels = getManageableHotelsForPartner($db, $userId, $userRole);
    $partnerHids   = array_map(static fn($h) => (int)$h['Ma_Khach_San'], $partnerHotels);

    // [BC158 / SEC-04] Chặn chặt tham số hotel_id / switch_hotel_id ngoài phạm vi được phân công (HTTP 403)
    $reqScopeHid = isset($_GET['switch_hotel_id'])
        ? (int)$_GET['switch_hotel_id']
        : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : null);
    if ($reqScopeHid !== null && $reqScopeHid > 0 && !in_array($reqScopeHid, $partnerHids, true)) {
        renderBookingOne403Page(
            'Bạn không có quyền xem hợp đồng hợp tác của khách sạn #' . $reqScopeHid . ' (ngoài phạm vi khách sạn được phân công).',
            BASE_URL . 'admin/kiem-duyet-khach-san/hop-dong.php',
            'Quay về Hợp đồng đối tác'
        );
    }

    $activeScopeHid = resolvePartnerActiveHotelScope($partnerHotels);
    $effectiveHid   = ($reqScopeHid !== null && $reqScopeHid >= 0) ? $reqScopeHid : $activeScopeHid;

    $ownParts = ['LOWER(hd.Email_Doi_Tac) = LOWER(:em)', 'dt.Ma_Nguoi_Dung = :uid'];
    if (!empty($partnerHids)) {
        $ownParts[] = 'hd.Ma_Khach_San IN (' . implode(',', $partnerHids) . ')';
    }
    $whereParts = ['(' . implode(' OR ', $ownParts) . ')'];
    $cParams    = [':em' => $userEmail, ':uid' => $userId];
    if ($effectiveHid > 0 && in_array($effectiveHid, $partnerHids, true)) {
        $whereParts[]          = 'hd.Ma_Khach_San = :scope_hid';
        $cParams[':scope_hid'] = $effectiveHid;
    }

    $stC = $db->prepare("
        SELECT hd.*
        FROM   HOP_DONG_DOI_TAC hd
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = hd.Ma_Doi_Tac
        WHERE  " . implode(' AND ', $whereParts) . "
        ORDER  BY hd.Ma_Hop_Dong DESC
    ");
    $stC->execute($cParams);
    $contracts = $stC->fetchAll(PDO::FETCH_ASSOC);

    $profileHids = ($effectiveHid > 0 && in_array($effectiveHid, $partnerHids, true)) ? [$effectiveHid] : $partnerHids;
    if (!empty($profileHids)) {
        $pIn = implode(',', $profileHids);
        $partnerScopeProfiles = $db->query("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
                   dt.Ma_Doi_Tac, dt.Ten_Doi_Tac, dt.So_Hop_Dong, dt.Trang_Thai_Xac_Minh,
                   dt.Hieu_Luc_Tu, dt.Hieu_Luc_Den, dt.Can_Cu_Hop_Tac
            FROM KHACHSAN k
            LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
            WHERE k.Ma_Khach_San IN ({$pIn})
            ORDER BY k.Ma_Khach_San ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}
$hdCoverMap = !empty($contracts)
    ? getHotelCoverImageMap($db, array_map(static fn($c) => (int)($c['Ma_Khach_San'] ?? 0), $contracts))
    : [];

$pageTitle = (isHotelAdmin() ? 'Hợp đồng đối tác' : 'Hợp đồng Hợp tác Đối tác') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/hop-dong.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// Dữ liệu hồ sơ đối tác (DOITAC) & danh sách khách sạn phục vụ Operator / Admin Tổng (chỉ đọc)
$allPartners = [];
$partnerHotelsList = [];
try {
    $allPartners = $db->query("
        SELECT dt.*, u.Ho_Ten AS User_Ho_Ten, u.Email AS User_Email, u.So_Dien_Thoai AS User_Phone,
               (SELECT COUNT(*) FROM KHACHSAN k WHERE k.Ma_Doi_Tac = dt.Ma_Doi_Tac) AS Hotel_Count,
               (SELECT GROUP_CONCAT(CONCAT('#', k2.Ma_Khach_San, ' ', k2.Ten_Khach_San) ORDER BY k2.Ma_Khach_San SEPARATOR ', ')
                FROM KHACHSAN k2 WHERE k2.Ma_Doi_Tac = dt.Ma_Doi_Tac) AS Hotel_Names
        FROM   DOITAC dt
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = dt.Ma_Nguoi_Dung
        ORDER  BY dt.Ma_Doi_Tac ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $partnerHotelsList = $db->query("
        SELECT Ma_Khach_San, Ten_Khach_San, Ma_Doi_Tac
        FROM   KHACHSAN
        ORDER  BY (Ma_Doi_Tac IS NULL) ASC, Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

$filterStatus = trim((string)($_GET['status'] ?? ''));
$validContractStatuses = ['ban_thao', 'cho_doi_tac_ky', 'doi_tac_da_chap_thuan', 'da_xac_minh', 'tu_choi', 'het_hieu_luc'];
if (!in_array($filterStatus, $validContractStatuses, true)) {
    $filterStatus = '';
}
$filterLifecycle = trim((string)($_GET['lifecycle'] ?? ''));
$validLifecycles = ['active_valid', 'expiring_soon', 'expired', 'not_started'];
if (!in_array($filterLifecycle, $validLifecycles, true)) {
    $filterLifecycle = '';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

// KPI toàn bộ hợp đồng (KHÔNG bị cắt bởi LIMIT 50)
$allContractMetaRows = $db->query("SELECT Ma_Hop_Dong, Trang_Thai_Hop_Dong, Ngay_Bat_Dau, Ngay_Ket_Thuc FROM HOP_DONG_DOI_TAC ORDER BY Ma_Hop_Dong DESC")->fetchAll(PDO::FETCH_ASSOC);
$contractStats = [
    'total'                 => count($allContractMetaRows),
    'ban_thao'              => 0,
    'cho_doi_tac_ky'        => 0,
    'doi_tac_da_chap_thuan' => 0,
    'da_xac_minh'           => 0,
    'other'                 => 0,
    'expiring_soon'         => 0,
    'expired'               => 0,
];
$contractLifecycles = [];
foreach ($allContractMetaRows as $ci) {
    $cidItem = (int)$ci['Ma_Hop_Dong'];
    $cst = (string)($ci['Trang_Thai_Hop_Dong'] ?? '');
    if (isset($contractStats[$cst])) {
        $contractStats[$cst]++;
    } else {
        $contractStats['other']++;
    }
    $lc = evaluateContractDateLifecycle($ci);
    $contractLifecycles[$cidItem] = $lc;
    if (!empty($lc['is_expiring_soon']) && $cst !== 'tu_choi') {
        $contractStats['expiring_soon']++;
    }
    if (!empty($lc['is_expired']) && $cst !== 'tu_choi') {
        $contractStats['expired']++;
    }
}
$contractAuditLogs = getPartnerContractAuditLogs($db, 20);

// Truy vấn phân trang SQL chuẩn cho danh sách hợp đồng hợp tác
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$cWhere  = ['1=1'];
$cParams = [];
if ($filterStatus !== '') {
    $cWhere[]       = 'Trang_Thai_Hop_Dong = :st';
    $cParams[':st'] = $filterStatus;
}
if ($searchQ !== '') {
    $cWhere[]       = '(So_Hop_Dong LIKE :q1 OR Ten_Phap_Nhan LIKE :q2 OR Ten_Khach_San LIKE :q3 OR COALESCE(Ma_So_Thue, "") LIKE :q4 OR Email_Doi_Tac LIKE :q5 OR Ten_Nguoi_Dai_Dien LIKE :q6)';
    $qLike          = '%' . $searchQ . '%';
    $cParams[':q1'] = $qLike;
    $cParams[':q2'] = $qLike;
    $cParams[':q3'] = $qLike;
    $cParams[':q4'] = $qLike;
    $cParams[':q5'] = $qLike;
    $cParams[':q6'] = $qLike;
}
$cWhereSql = implode(' AND ', $cWhere);

if ($filterLifecycle === '') {
    $stCnt = $db->prepare("SELECT COUNT(*) FROM HOP_DONG_DOI_TAC WHERE {$cWhereSql}");
    $stCnt->execute($cParams);
    $totalRows  = (int)$stCnt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $stList = $db->prepare("SELECT * FROM HOP_DONG_DOI_TAC WHERE {$cWhereSql} ORDER BY Ma_Hop_Dong DESC LIMIT {$perPage} OFFSET {$offset}");
    $stList->execute($cParams);
    $filteredContracts = $stList->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stList = $db->prepare("SELECT * FROM HOP_DONG_DOI_TAC WHERE {$cWhereSql} ORDER BY Ma_Hop_Dong DESC");
    $stList->execute($cParams);
    $matchedContracts = array_values(array_filter(
        $stList->fetchAll(PDO::FETCH_ASSOC),
        static fn(array $c): bool => ($contractLifecycles[(int)$c['Ma_Hop_Dong']]['code'] ?? '') === $filterLifecycle
    ));
    $totalRows         = count($matchedContracts);
    $totalPages        = max(1, (int)ceil($totalRows / $perPage));
    $page              = min($page, $totalPages);
    $offset            = ($page - 1) * $perPage;
    $filteredContracts = array_slice($matchedContracts, $offset, $perPage);
}

$contractDocMap = [];
foreach ($filteredContracts as $ci) {
    $cidItem = (int)$ci['Ma_Hop_Dong'];
    $contractDocMap[$cidItem] = getContractSupportingDocumentSummary(
        $db,
        !empty($ci['Ma_Khach_San']) ? (int)$ci['Ma_Khach_San'] : null,
        !empty($ci['Ma_Doi_Tac']) ? (int)$ci['Ma_Doi_Tac'] : null,
        !empty($ci['Ma_Yeu_Cau']) ? (int)$ci['Ma_Yeu_Cau'] : null
    );
}
$hdCoverMap = !empty($filteredContracts)
    ? getHotelCoverImageMap($db, array_map(static fn($c) => (int)($c['Ma_Khach_San'] ?? 0), $filteredContracts))
    : [];

$partnersWithoutContractNo = 0;
$partnersWithEncodingIssue = 0;
foreach ($allPartners as $pItem) {
    if (trim((string)($pItem['So_Hop_Dong'] ?? '')) === '') {
        $partnersWithoutContractNo++;
    }
    $basisStr = (string)($pItem['Can_Cu_Hop_Tac'] ?? '');
    if (strpos($basisStr, '?') !== false || strpos($basisStr, '¶') !== false || strpos($basisStr, 'Ó') !== false) {
        $partnersWithEncodingIssue++;
    }
}

$roleLabelTxt = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : ($userRole === 'operator' ? 'Vận hành' : 'Admin Tổng');

$contractAlerts = [];
if ($contractStats['total'] === 0) {
    $contractAlerts[] = [
        'key'            => 'contract.no_commercial_records',
        'severity'       => 'missing_data',
        'category'       => 'contract',
        'category_label' => 'Hợp đồng đối tác',
        'title'          => 'Chưa phát sinh hợp đồng hợp tác điện tử chính thức (0 bản ghi) — ' . $partnersWithoutContractNo . '/' . count($allPartners) . ' hồ sơ đối tác chưa gắn số hợp đồng thương mại',
        'cause'          => 'Các đối tác hiện tại đang sử dụng căn cứ vận hành nội bộ/kiểm thử cục bộ. Hệ thống không tự sinh hợp đồng thương mại giả; Vận hành hoặc Admin Tổng có thể soạn thảo hợp đồng mới bên dưới.',
        'count'          => $partnersWithoutContractNo,
    ];
} elseif ($contractStats['doi_tac_da_chap_thuan'] > 0) {
    $contractAlerts[] = [
        'key'            => 'contract.awaiting_admin_verify',
        'severity'       => 'action',
        'category'       => 'contract',
        'category_label' => 'Chờ xác minh',
        'title'          => 'Có ' . $contractStats['doi_tac_da_chap_thuan'] . ' hợp đồng đối tác đã ký chờ Admin Tổng xác minh hiệu lực',
        'cause'          => 'Chỉ Admin Tổng có thẩm quyền xác minh hiệu lực sau khi đối chiếu mã kiểm chứng toàn vẹn nội dung SHA-256 và thông tin người đại diện.',
        'count'          => $contractStats['doi_tac_da_chap_thuan'],
    ];
}
if ($contractStats['expiring_soon'] > 0) {
    $contractAlerts[] = [
        'key'            => 'contract.expiring_within_30d',
        'severity'       => 'action',
        'category'       => 'contract',
        'category_label' => 'Sắp hết hạn',
        'title'          => 'Có ' . $contractStats['expiring_soon'] . ' hợp đồng sắp hết hạn trong vòng 30 ngày',
        'cause'          => 'Vui lòng dùng chức năng Tạo bản thảo gia hạn để chuẩn bị hợp đồng kỳ mới (ở trạng thái Bản thảo — tuyệt đối không tự ký thay hay tự xác minh).',
        'count'          => $contractStats['expiring_soon'],
    ];
}
if ($contractStats['expired'] > 0) {
    $contractAlerts[] = [
        'key'            => 'contract.expired_records',
        'severity'       => 'action',
        'category'       => 'contract',
        'category_label' => 'Đã hết hạn',
        'title'          => 'Có ' . $contractStats['expired'] . ' hợp đồng đã quá ngày kết thúc hiệu lực',
        'cause'          => 'Hợp đồng đã hết hạn bị chặn ký mới/xác minh; cần lập bản thảo gia hạn mới để đối tác chấp thuận và Admin Tổng xác minh.',
        'count'          => $contractStats['expired'],
    ];
}
$hasFilters = ($filterStatus !== '' || $filterLifecycle !== '' || $searchQ !== '');
?>
<div class="ha-page">
    <!-- Hero Header -->
    <section style="background:linear-gradient(135deg,#0f766e 0%,#0284c7 62%,#0ea5e9 100%);border-radius:16px;padding:20px 24px;color:#fff;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:16px;box-shadow:0 10px 26px -10px rgba(2,132,199,0.38)">
        <div>
            <div style="font-size:11.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:rgba(255,255,255,0.86)">
                <i class="fa-solid fa-file-contract"></i> Hợp đồng hợp tác đối tác
            </div>
            <h1 style="margin:2px 0 4px;font-size:20px;font-weight:800;color:#fff">Quản lý hợp đồng hợp tác BookingOne</h1>
            <p style="margin:0;font-size:13px;color:rgba(255,255,255,0.92)">
                Soạn thảo, ký kết điện tử, xác minh hiệu lực và xuất bản in PDF cho các đối tác khách sạn.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a href="#contractDraftForm" style="display:inline-flex;align-items:center;gap:7px;padding:9px 15px;border-radius:10px;background:#fff;color:#0f766e;font-weight:700;font-size:13px;text-decoration:none">
                <i class="fa-solid fa-pen-to-square"></i> Soạn hợp đồng mới
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" style="display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;background:rgba(255,255,255,0.18);color:#fff;font-weight:600;font-size:13px;text-decoration:none;border:1px solid rgba(255,255,255,0.32)">
                <i class="fa-solid fa-clipboard-check"></i> Kiểm duyệt đối tác
            </a>
            <a href="<?= BASE_URL ?>admin/hoa-hong/" style="display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;background:rgba(255,255,255,0.18);color:#fff;font-weight:600;font-size:13px;text-decoration:none;border:1px solid rgba(255,255,255,0.32)">
                <i class="fa-solid fa-percent"></i> Hoa hồng
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div><?php endif; ?>
    <?php endif; ?>

    <!-- 5-Metric Contract KPI Strip (Calm neutral white cards) -->
    <section class="ha-grad-grid-5" aria-label="Tổng quan hợp đồng đối tác">
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Tổng hợp đồng</span><span class="adm-stat-ico"><i class="fa-solid fa-file-contract"></i></span></div>
            <div class="adm-stat-val"><?= (int)$contractStats['total'] ?></div>
            <div class="adm-stat-sub">Bản thảo: <?= (int)$contractStats['ban_thao'] ?></div>
        </div>
        <div class="adm-stat-card<?= (int)$contractStats['cho_doi_tac_ky'] > 0 ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Chờ đối tác chấp thuận</span><span class="adm-stat-ico"><i class="fa-solid fa-file-signature"></i></span></div>
            <div class="adm-stat-val"><?= (int)$contractStats['cho_doi_tac_ky'] ?></div>
            <div class="adm-stat-sub">Chỉ đối tác được ký</div>
        </div>
        <div class="adm-stat-card<?= (int)$contractStats['doi_tac_da_chap_thuan'] > 0 ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Chờ Admin xác minh</span><span class="adm-stat-ico"><i class="fa-solid fa-shield-halved"></i></span></div>
            <div class="adm-stat-val"><?= (int)$contractStats['doi_tac_da_chap_thuan'] ?></div>
            <div class="adm-stat-sub">Thẩm quyền Admin Tổng</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Đã xác minh hiệu lực</span><span class="adm-stat-ico"><i class="fa-solid fa-circle-check"></i></span></div>
            <div class="adm-stat-val"><?= (int)$contractStats['da_xac_minh'] ?></div>
            <div class="adm-stat-sub">Đồng bộ hồ sơ đối tác</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Hồ sơ đối tác hệ thống</span><span class="adm-stat-ico"><i class="fa-solid fa-building-user"></i></span></div>
            <div class="adm-stat-val"><?= count($allPartners) ?></div>
            <div class="adm-stat-sub">Chưa gắn số HĐ: <?= (int)$partnersWithoutContractNo ?></div>
        </div>
    </section>

    <?php if (!empty($contractAlerts)): ?>
        <?php if (function_exists('admRenderAlertStack')): ?>
            <?= admRenderAlertStack($contractAlerts, ['max_visible' => 3, 'heading' => 'Lưu ý hợp đồng cần xử lý']) ?>
        <?php elseif (function_exists('haRenderAlertStack')): ?>
            <?= haRenderAlertStack($contractAlerts, ['max_visible' => 3, 'heading' => 'Lưu ý hợp đồng cần xử lý']) ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    $hdDefaultSheet = (!empty($editingContract) || !empty($renewSourceContract) || !empty($_GET['prefill_partner_id']) || !empty($_GET['prefill_req_id']))
        ? 'draft'
        : 'contracts';
    ?>
    <!-- ═══ THANH CHUYỂN SHEET (4 SHEET ĐỘC LẬP — KHÔNG PHẢI KÉO DÀI TRANG) ═══ -->
    <div class="bo-adm-tabs" id="hdSheetTabs" role="tablist" aria-label="Các sheet quản lý hợp đồng" style="margin-bottom:0">
        <button type="button" class="bo-adm-tab-btn <?= $hdDefaultSheet === 'contracts' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $hdDefaultSheet === 'contracts' ? 'true' : 'false' ?>" data-hd-sheet="contracts">
            <i class="fa-solid fa-file-contract" style="color:#0284c7"></i>
            <span>Danh sách hợp đồng</span>
            <span class="bo-adm-tab-cnt"><?= number_format($totalRows) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $hdDefaultSheet === 'partners' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $hdDefaultSheet === 'partners' ? 'true' : 'false' ?>" data-hd-sheet="partners">
            <i class="fa-solid fa-building-shield" style="color:#0f766e"></i>
            <span>Hồ sơ pháp lý đối tác</span>
            <span class="bo-adm-tab-cnt"><?= count($allPartners) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $hdDefaultSheet === 'draft' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $hdDefaultSheet === 'draft' ? 'true' : 'false' ?>" data-hd-sheet="draft">
            <i class="fa-solid fa-pen-to-square" style="color:#7c3aed"></i>
            <span><?= !empty($editingContract) ? 'Chỉnh sửa bản thảo' : 'Soạn hợp đồng mới' ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $hdDefaultSheet === 'audit' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $hdDefaultSheet === 'audit' ? 'true' : 'false' ?>" data-hd-sheet="audit">
            <i class="fa-solid fa-clock-rotate-left" style="color:#64748b"></i>
            <span>Nhật ký kiểm toán</span>
            <span class="bo-adm-tab-cnt"><?= count($contractAuditLogs ?? []) ?></span>
        </button>
    </div>

    <!-- SHEET: Hồ sơ pháp lý đối tác hiện có (DOITAC) -->
    <section class="ha-card bo-adm-tab-pane <?= $hdDefaultSheet === 'partners' ? 'is-active' : '' ?>" data-hd-pane="partners">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-building-shield" style="color:#2563eb;margin-right:6px"></i>Hồ sơ pháp lý đối tác hiện có (<?= count($allPartners) ?>)</h2>
                <p class="ha-card-sub">Chọn <strong>Soạn HĐ</strong> để tự động điền thông tin pháp nhân và khách sạn vào biểu mẫu soạn thảo bên dưới.</p>
            </div>
            <?php if ($partnersWithEncodingIssue > 0): ?>
            <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-font"></i> <?= (int)$partnersWithEncodingIssue ?> hồ sơ có ký tự lỗi mã hóa cũ</span>
            <?php endif; ?>
        </div>
        <?php if (empty($allPartners)): ?>
            <div class="ha-empty"><i class="fa-solid fa-building"></i><div>Chưa có hồ sơ đối tác nào trong hệ thống.</div></div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Đối tác &amp; Pháp nhân</th>
                        <th>Tài khoản quản lý</th>
                        <th>Khách sạn gắn kết</th>
                        <th>Số hợp đồng &amp; Căn cứ hợp tác</th>
                        <th>Xác minh</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allPartners as $pt):
                        $ptId   = (int)$pt['Ma_Doi_Tac'];
                        $soHd   = trim((string)($pt['So_Hop_Dong'] ?? ''));
                        $basis  = trim((string)($pt['Can_Cu_Hop_Tac'] ?? ''));
                        $hasEnc = (strpos($basis, '?') !== false || strpos($basis, '¶') !== false || strpos($basis, 'Ó') !== false);
                        $verSt  = (string)($pt['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh');
                        $effTxt = (!empty($pt['Hieu_Luc_Tu']) || !empty($pt['Hieu_Luc_Den']))
                            ? (function_exists('admFormatDateRange') ? admFormatDateRange($pt['Hieu_Luc_Tu'] ?? null, $pt['Hieu_Luc_Den'] ?? null) : ((string)$pt['Hieu_Luc_Tu'] . ' → ' . (string)$pt['Hieu_Luc_Den']))
                            : '';
                        $ptLc = (!empty($pt['Hieu_Luc_Den']))
                            ? evaluateContractDateLifecycle([
                                'Trang_Thai_Hop_Dong' => $verSt === 'het_hieu_luc' ? 'het_hieu_luc' : 'da_xac_minh',
                                'Ngay_Bat_Dau'        => (string)($pt['Hieu_Luc_Tu'] ?? ''),
                                'Ngay_Ket_Thuc'       => (string)($pt['Hieu_Luc_Den'] ?? ''),
                            ])
                            : null;
                        $ptDoc = getContractSupportingDocumentSummary($db, null, $ptId, null);
                    ?>
                    <tr>
                        <td>
                            <strong>#<?= $ptId ?> · <?= e((string)$pt['Ten_Doi_Tac']) ?></strong>
                            <?php if (!empty($pt['Ma_So_Thue'])): ?>
                            <div style="font-size:11.5px;color:#64748b">MST: <?= e((string)$pt['Ma_So_Thue']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="font-weight:600;color:#0f172a"><?= e((string)($pt['User_Ho_Ten'] ?: ('Tài khoản #' . (int)$pt['Ma_Nguoi_Dung']))) ?></div>
                            <?php if (!empty($pt['User_Email'])): ?>
                            <div style="font-size:11.2px;color:#64748b;word-break:break-all"><?= e((string)$pt['User_Email']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="max-width:250px">
                            <span class="ha-badge ha-badge--blue"><?= (int)$pt['Hotel_Count'] ?> KS</span>
                            <?php if (!empty($pt['Hotel_Names'])):
                                $_hnArr = array_values(array_filter(array_map('trim', explode(',', (string)$pt['Hotel_Names']))));
                                $_hnPreview = implode(', ', array_slice($_hnArr, 0, 2));
                                $_hnMore = max(0, (int)$pt['Hotel_Count'] - count(array_slice($_hnArr, 0, 2)));
                            ?>
                            <div style="font-size:11.6px;color:#475569;margin-top:4px;line-height:1.4">
                                <?= e($_hnPreview) ?><?= $_hnMore > 0 ? (' <span style="color:#0284c7;font-weight:700">+' . $_hnMore . ' cơ sở khác</span>') : '' ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($soHd !== ''): ?>
                                <strong style="color:#0369a1"><?= e($soHd) ?></strong>
                                <?php if ($effTxt !== ''): ?>
                                <div style="font-size:11px;color:#64748b"><?= e($effTxt) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="font-size:12px;color:#64748b;font-style:italic">Chưa gắn số hợp đồng thương mại</span>
                            <?php endif; ?>
                            <?php if ($basis !== ''): ?>
                            <div style="font-size:11.2px;color:#475569;margin-top:3px"><?= e($basis) ?></div>
                            <?php endif; ?>
                            <?php if ($hasEnc): ?>
                            <div style="margin-top:3px"><span class="ha-badge ha-badge--amber" style="font-size:10px">Cần rà soát mã hóa chữ cũ</span></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('partner_verify', $verSt) : e($verSt) ?>
                            <?php if ($ptLc !== null): ?>
                            <div style="margin-top:4px"><span class="ha-badge <?= e((string)$ptLc['badge_class']) ?>" style="font-size:10px"><?= e((string)$ptLc['label']) ?></span></div>
                            <?php endif; ?>
                            <div style="margin-top:4px"><span class="ha-badge <?= e((string)$ptDoc['badge_class']) ?>" style="font-size:10px"><?= e((string)$ptDoc['label']) ?></span></div>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php?partner_id=<?= $ptId ?>#contractDraftForm" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                                    <i class="fa-solid fa-file-pen"></i> Soạn HĐ
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- SHEET: Danh sách hợp đồng hợp tác -->
    <section class="ha-card bo-adm-tab-pane <?= $hdDefaultSheet === 'contracts' ? 'is-active' : '' ?>" data-hd-pane="contracts">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách hợp đồng hợp tác (<?= number_format($totalRows) ?><?= $totalRows !== (int)$contractStats['total'] ? (' / ' . (int)$contractStats['total']) : '' ?>)</h2>
                <p class="ha-card-sub">Theo dõi trạng thái chấp thuận đối tác, đối chiếu mã toàn vẹn SHA-256, xác minh hiệu lực và xuất bản PDF.</p>
            </div>
            <?php if (!isAdmin()): ?>
            <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Chỉ Admin Tổng được xác minh hiệu lực cuối</span>
            <?php endif; ?>
        </div>

        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-filter-bar adm-filter-bar--auto" style="margin-bottom:14px">
            <div class="adm-filter-field">
                <label class="ha-label" for="hdFilterStatus">Trạng thái quy trình</label>
                <select id="hdFilterStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach ($validContractStatuses as $cstOpt):
                        $cmOpt = getPartnerContractStatusMeta($cstOpt);
                    ?>
                    <option value="<?= e($cstOpt) ?>" <?= $filterStatus === $cstOpt ? 'selected' : '' ?>><?= e($cmOpt['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hdFilterLifecycle">Hiệu lực theo ngày</label>
                <select id="hdFilterLifecycle" name="lifecycle" class="ha-select">
                    <option value="">Tất cả kỳ hạn</option>
                    <option value="active_valid" <?= $filterLifecycle === 'active_valid' ? 'selected' : '' ?>>Còn hiệu lực (&gt;30 ngày)</option>
                    <option value="expiring_soon" <?= $filterLifecycle === 'expiring_soon' ? 'selected' : '' ?>>Sắp hết hạn ≤30 ngày</option>
                    <option value="expired" <?= $filterLifecycle === 'expired' ? 'selected' : '' ?>>Đã hết hạn</option>
                    <option value="not_started" <?= $filterLifecycle === 'not_started' ? 'selected' : '' ?>>Chưa đến hiệu lực</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="hdFilterQ">Từ khóa tìm kiếm</label>
                <input id="hdFilterQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Số HĐ, tên pháp nhân, MST, khách sạn, email...">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-filter"></i> Lọc</button>
                <?php if ($hasFilters): ?>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="ha-btn ha-btn--soft">Đặt lại</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if (empty($filteredContracts)): ?>
            <?php if (function_exists('admRenderEmptyState')): ?>
                <?= admRenderEmptyState(
                    $hasFilters ? 'Không tìm thấy hợp đồng phù hợp bộ lọc' : 'Chưa có hợp đồng hợp tác điện tử nào',
                    $hasFilters
                        ? 'Thử xóa bộ lọc trạng thái hoặc từ khóa tìm kiếm.'
                        : 'Sử dụng biểu mẫu Soạn hợp đồng hợp tác bên dưới (hoặc bấm Soạn HĐ từ danh sách đối tác phía trên) để khởi tạo bản thảo hợp đồng mới.',
                    'fa-file-contract',
                    $hasFilters ? 'Xem tất cả hợp đồng' : 'Soạn hợp đồng mới',
                    $hasFilters ? (BASE_URL . 'admin/kiem-duyet-khach-san/hop-dong.php') : '#contractDraftForm'
                ) ?>
            <?php else: ?>
                <div class="ha-empty"><i class="fa-solid fa-file-contract"></i><div>Chưa có hợp đồng hợp tác nào.</div></div>
            <?php endif; ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Số hợp đồng &amp; Kiểm chứng SHA-256</th>
                        <th>Pháp nhân &amp; Khách sạn</th>
                        <th>Hoa hồng &amp; Hiệu lực</th>
                        <th>Trạng thái ký &amp; Xác minh</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($filteredContracts as $c):
                        $cid        = (int)$c['Ma_Hop_Dong'];
                        $cst        = (string)$c['Trang_Thai_Hop_Dong'];
                        $cm         = getPartnerContractStatusMeta($cst);
                        $lc         = $contractLifecycles[$cid] ?? evaluateContractDateLifecycle($c);
                        $docInfo    = $contractDocMap[$cid] ?? ['label' => 'Chưa đối chiếu', 'badge_class' => 'ha-badge--slate'];
                        $storedHash = trim((string)($c['Noi_Dung_Snapshot_Hash'] ?? ''));
                        $hashOk     = ($storedHash !== '' && hash_equals($storedHash, buildContractSnapshotHash($c)));
                        $payPolLbl  = getContractPaymentPolicyLabel((string)($c['Chinh_Sach_Thanh_Toan'] ?? ''));
                        $effRange   = function_exists('admFormatDateRange')
                            ? admFormatDateRange($c['Ngay_Bat_Dau'] ?? null, $c['Ngay_Ket_Thuc'] ?? null)
                            : ((string)$c['Ngay_Bat_Dau'] . ' → ' . (string)$c['Ngay_Ket_Thuc']);
                        $signAt     = !empty($c['Ngay_Doi_Tac_Ky'])
                            ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$c['Ngay_Doi_Tac_Ky']) : (string)$c['Ngay_Doi_Tac_Ky'])
                            : '';
                        $verifyAt   = !empty($c['Ngay_Xac_Minh'])
                            ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$c['Ngay_Xac_Minh']) : (string)$c['Ngay_Xac_Minh'])
                            : '';
                    ?>
                    <tr>
                        <td>
                            <strong style="color:#2563eb"><?= e((string)$c['So_Hop_Dong']) ?></strong>
                            <?php if ($storedHash !== ''): ?>
                            <div style="font-size:10.8px;color:#64748b;font-family:Consolas,monospace;margin-top:2px" title="Mã kiểm chứng toàn vẹn nội dung nội bộ SHA-256: <?= e($storedHash) ?>">
                                SHA-256: <?= e(substr($storedHash, 0, 12)) ?>…
                            </div>
                            <div style="margin-top:3px;display:flex;gap:4px;flex-wrap:wrap">
                                <?php if ($hashOk): ?>
                                    <span class="ha-badge ha-badge--green" style="font-size:10px"><i class="fa-solid fa-shield-halved"></i> Toàn vẹn nội bộ</span>
                                <?php else: ?>
                                    <span class="ha-badge ha-badge--red" style="font-size:10px"><i class="fa-solid fa-triangle-exclamation"></i> Sai lệch SHA-256</span>
                                <?php endif; ?>
                                <span class="ha-badge <?= e((string)$docInfo['badge_class']) ?>" style="font-size:10px"><?= e((string)$docInfo['label']) ?></span>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px">
                                <?= str_replace('loading="lazy"', 'loading="eager"', renderAdminHotelThumbHtml($hdCoverMap[(int)($c['Ma_Khach_San'] ?? 0)] ?? null, (string)$c['Ten_Khach_San'], 46, 34)) ?>
                                <div style="min-width:0">
                                    <div style="font-weight:700;color:#0f172a"><?= e((string)$c['Ten_Khach_San']) ?></div>
                                    <div style="font-size:11.5px;color:#475569"><?= e((string)$c['Ten_Phap_Nhan']) ?></div>
                                    <div style="font-size:11px;color:#64748b">MST: <?= e((string)($c['Ma_So_Thue'] ?: 'Chưa cập nhật')) ?> · <?= e((string)$c['Email_Doi_Tac']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div>Hoa hồng: <strong style="color:#0284c7"><?= number_format((float)$c['Ty_Le_Hoa_Hong'], 1) ?>%</strong></div>
                            <div style="font-size:11.5px;color:#334155"><?= e($payPolLbl) ?></div>
                            <div style="font-size:11.2px;color:#64748b;white-space:nowrap"><?= e($effRange) ?></div>
                            <div style="margin-top:4px;display:flex;gap:4px;align-items:center;flex-wrap:wrap">
                                <span class="ha-badge <?= e((string)$lc['badge_class']) ?>" style="font-size:10px" title="<?= e((string)$lc['detail']) ?>">
                                    <?= e((string)$lc['label']) ?>
                                </span>
                                <?php if (!empty($lc['detail'])): ?>
                                <span style="font-size:10.5px;color:#64748b"><?= e((string)$lc['detail']) ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?php if (function_exists('admRenderStatusBadge')): ?>
                                <?= admRenderStatusBadge('contract', $cst) ?>
                            <?php else: ?>
                                <span class="ha-badge" style="background:<?= e($cm['bg']) ?>;color:<?= e($cm['fg']) ?>"><?= e($cm['label']) ?></span>
                            <?php endif; ?>
                            <?php if ($signAt !== ''): ?>
                                <div style="font-size:11.2px;color:#166534;margin-top:4px">
                                    Đối tác ký: <strong><?= e((string)$c['Ten_Nguoi_Ky_Doi_Tac']) ?></strong> (<?= e($signAt) ?>)
                                </div>
                            <?php else: ?>
                                <div style="font-size:11.2px;color:#b45309;margin-top:4px">Chưa có xác nhận ký từ đối tác</div>
                            <?php endif; ?>
                            <?php if ($verifyAt !== ''): ?>
                                <div style="font-size:11px;color:#0369a1;margin-top:2px">Admin xác minh: <?= e($verifyAt) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell" style="flex-wrap:wrap;justify-content:flex-end">
                                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/export-hop-dong-pdf.php?id=<?= $cid ?>" target="_blank" rel="noopener" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                                    <i class="fa-solid fa-file-pdf"></i> PDF
                                </a>
                                <?php if ($cst === 'ban_thao'): ?>
                                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php?edit_id=<?= $cid ?>#contractDraftForm" class="ha-btn ha-btn--sm ha-btn--outline">
                                    <i class="fa-solid fa-pen"></i> Sửa bản thảo
                                </a>
                                <?php if (empty($lc['is_expired'])): ?>
                                <form method="POST" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="contract_action" value="send_to_partner">
                                    <input type="hidden" name="contract_id" value="<?= $cid ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">Gửi đối tác</button>
                                </form>
                                <?php endif; ?>
                                <form method="POST" style="display:inline;margin:0" data-adm-confirm="Hủy bản thảo hợp đồng <?= e((string)$c['So_Hop_Dong']) ?>?" data-adm-confirm-title="Hủy bản thảo" data-adm-confirm-tone="danger">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="contract_action" value="reject_contract">
                                    <input type="hidden" name="contract_id" value="<?= $cid ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">Hủy</button>
                                </form>
                                <?php endif; ?>
                                <?php if (in_array($cst, ['da_xac_minh', 'het_hieu_luc'], true)): ?>
                                <form method="POST" style="display:inline;margin:0" data-adm-confirm="Tạo BẢN THẢO gia hạn mới (trạng thái Bản thảo, chưa ký &amp; chưa xác minh) kế tiếp kỳ hạn của hợp đồng <?= e((string)$c['So_Hop_Dong']) ?>?" data-adm-confirm-title="Tạo bản thảo gia hạn" data-adm-confirm-tone="primary">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="contract_action" value="create_renewal_draft">
                                    <input type="hidden" name="contract_id" value="<?= $cid ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-blue"><i class="fa-solid fa-rotate"></i> Gia hạn (Bản thảo)</button>
                                </form>
                                <?php endif; ?>
                                <?php if (isAdmin() && $cst === 'doi_tac_da_chap_thuan'): ?>
                                <form method="POST" style="display:inline;margin:0" data-adm-confirm="Xác minh hiệu lực hợp đồng <?= e((string)$c['So_Hop_Dong']) ?> và cập nhật hồ sơ đối tác?" data-adm-confirm-title="Xác minh hiệu lực hợp đồng" data-adm-confirm-tone="emerald">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="contract_action" value="admin_verify">
                                    <input type="hidden" name="contract_id" value="<?= $cid ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--emerald">Xác minh hiệu lực</button>
                                </form>
                                <?php elseif (!isAdmin() && $cst === 'doi_tac_da_chap_thuan'): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10.5px">Chờ Admin Tổng xác minh</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $pgFrom = $totalRows > 0 ? ($offset + 1) : 0;
        $pgTo   = min($totalRows, $offset + count($filteredContracts));
        $pgParams = array_filter([
            'status'    => $filterStatus,
            'lifecycle' => $filterLifecycle,
            'q'         => $searchQ,
        ], static fn($v) => $v !== '' && $v !== 0);
        $pgBuildUrl = static function (int $p) use ($pgParams): string {
            $q = $pgParams;
            $q['page'] = $p;
            return BASE_URL . 'admin/kiem-duyet-khach-san/hop-dong.php?' . http_build_query($q);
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

    <!-- Biểu mẫu soạn / chỉnh sửa bản thảo hợp đồng hợp tác (Operator & Admin Tổng) -->
    <section class="ha-card bo-adm-tab-pane <?= $hdDefaultSheet === 'draft' ? 'is-active' : '' ?>" id="contractDraftForm" data-hd-pane="draft">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">
                    <i class="fa-solid fa-pen-to-square" style="color:#2563eb;margin-right:6px"></i>
                    <?= $editingContract ? ('Chỉnh sửa bản thảo hợp đồng ' . e((string)$editingContract['So_Hop_Dong'])) : 'Soạn hợp đồng hợp tác mới' ?>
                </h2>
                <p class="ha-card-sub">
                    <?= $editingContract
                        ? 'Chỉ chỉnh sửa được khi hợp đồng ở trạng thái Bản thảo (trước khi gửi đối tác). Hệ thống tự tính lại mã kiểm chứng SHA-256 và ghi nhật ký kiểm toán.'
                        : 'Bản thảo tự động sinh mã kiểm chứng toàn vẹn nội dung SHA-256 nội bộ; quản trị viên không thể tự ký thay cho đối tác.' ?>
                </p>
            </div>
            <?php if ($editingContract): ?>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php#contractDraftForm" class="ha-btn ha-btn--sm ha-btn--soft">Hủy chỉnh sửa</a>
            <?php endif; ?>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="contract_action" value="<?= $editingContract ? 'update_draft' : 'create_draft' ?>">
            <?php if ($editingContract): ?>
            <input type="hidden" name="contract_id" value="<?= (int)$prefill['contract_id'] ?>">
            <?php endif; ?>
            <input type="hidden" name="ma_yeu_cau" value="<?= (int)$prefill['ma_yeu_cau'] ?>">
            <div>
                <label class="ha-label" for="hdDraftPartner">Liên kết hồ sơ đối tác (tùy chọn)</label>
                <select id="hdDraftPartner" name="ma_doi_tac" class="ha-select">
                    <option value="0">-- Không gắn / Nhập tự do --</option>
                    <?php foreach ($allPartners as $pOpt): ?>
                    <option value="<?= (int)$pOpt['Ma_Doi_Tac'] ?>" <?= (int)$prefill['ma_doi_tac'] === (int)$pOpt['Ma_Doi_Tac'] ? 'selected' : '' ?>>
                        #<?= (int)$pOpt['Ma_Doi_Tac'] ?> · <?= e((string)$pOpt['Ten_Doi_Tac']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="hdDraftHotel">Liên kết khách sạn (tùy chọn)</label>
                <select id="hdDraftHotel" name="ma_khach_san" class="ha-select">
                    <option value="0">-- Chưa gắn khách sạn --</option>
                    <?php foreach ($partnerHotelsList as $hOpt): ?>
                    <option value="<?= (int)$hOpt['Ma_Khach_San'] ?>" <?= (int)$prefill['ma_khach_san'] === (int)$hOpt['Ma_Khach_San'] ? 'selected' : '' ?>>
                        #<?= (int)$hOpt['Ma_Khach_San'] ?> · <?= e((string)$hOpt['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="hdDraftNo">Số hợp đồng (để trống tự sinh)</label>
                <input id="hdDraftNo" type="text" name="so_hop_dong" value="<?= e($prefill['so_hop_dong']) ?>" placeholder="HD-BO-2026-..." class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftLegalName">Tên pháp nhân / Công ty *</label>
                <input id="hdDraftLegalName" type="text" name="ten_phap_nhan" required value="<?= e($prefill['ten_phap_nhan']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftTaxCode">Mã số thuế</label>
                <input id="hdDraftTaxCode" type="text" name="ma_so_thue" value="<?= e($prefill['ma_so_thue']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftRepName">Người đại diện ký *</label>
                <input id="hdDraftRepName" type="text" name="ten_nguoi_dai_dien" required value="<?= e($prefill['ten_nguoi_dai_dien']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftRepTitle">Chức vụ đại diện</label>
                <input id="hdDraftRepTitle" type="text" name="chuc_vu_dai_dien" value="<?= e($prefill['chuc_vu_dai_dien']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftEmail">Email đối tác *</label>
                <input id="hdDraftEmail" type="email" name="email_doi_tac" required value="<?= e($prefill['email_doi_tac']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftPhone">Số điện thoại đối tác *</label>
                <input id="hdDraftPhone" type="text" name="so_dien_thoai" required value="<?= e($prefill['so_dien_thoai']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftHotelName">Tên khách sạn *</label>
                <input id="hdDraftHotelName" type="text" name="ten_khach_san" required value="<?= e($prefill['ten_khach_san']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftHotelAddr">Địa chỉ khách sạn *</label>
                <input id="hdDraftHotelAddr" type="text" name="dia_chi_khach_san" required value="<?= e($prefill['dia_chi_khach_san']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftCommRate">Tỷ lệ hoa hồng (0,1–50%) *</label>
                <input id="hdDraftCommRate" type="number" step="0.1" min="0.1" max="50" name="ty_le_hoa_hong" value="<?= e($prefill['ty_le_hoa_hong']) ?>" required class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftPayPolicy">Chính sách thanh toán</label>
                <select id="hdDraftPayPolicy" name="chinh_sach_thanh_toan" class="ha-select">
                    <option value="deposit_percent" <?= $prefill['chinh_sach_thanh_toan'] === 'deposit_percent' ? 'selected' : '' ?>>Đặt cọc theo % qua VNPAY</option>
                    <option value="deposit_fixed" <?= $prefill['chinh_sach_thanh_toan'] === 'deposit_fixed' ? 'selected' : '' ?>>Đặt cọc cố định</option>
                    <option value="prepay_100" <?= $prefill['chinh_sach_thanh_toan'] === 'prepay_100' ? 'selected' : '' ?>>Thanh toán trước 100%</option>
                    <option value="no_deposit" <?= $prefill['chinh_sach_thanh_toan'] === 'no_deposit' ? 'selected' : '' ?>>Không yêu cầu đặt cọc</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="hdDraftStartDate">Hiệu lực từ ngày *</label>
                <input id="hdDraftStartDate" type="date" name="ngay_bat_dau" value="<?= e($prefill['ngay_bat_dau']) ?>" required class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftEndDate">Hiệu lực đến ngày *</label>
                <input id="hdDraftEndDate" type="date" name="ngay_ket_thuc" value="<?= e($prefill['ngay_ket_thuc']) ?>" required class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="hdDraftEffDate">Ngày bắt đầu áp dụng (tùy chọn, trong kỳ HĐ)</label>
                <input id="hdDraftEffDate" type="date" name="ngay_hieu_luc" value="<?= e($prefill['ngay_hieu_luc']) ?>" class="ha-input">
            </div>
            <div style="grid-column:1/-1">
                <label class="ha-label" for="hdDraftCancelPolicy">Chính sách hủy / hoàn mặc định</label>
                <input id="hdDraftCancelPolicy" type="text" name="chinh_sach_huy_mac_dinh" value="<?= e($prefill['chinh_sach_huy_mac_dinh']) ?>" class="ha-input">
            </div>
            <div style="grid-column:1/-1">
                <label class="ha-label" for="hdDraftExtraTerms">Điều khoản bổ sung (nếu có)</label>
                <textarea id="hdDraftExtraTerms" name="dieu_khoan_bo_sung" rows="2" class="ha-textarea" placeholder="Nhập các thỏa thuận riêng về thanh toán, đối soát hoặc xuất hóa đơn..."><?= e($prefill['dieu_khoan_bo_sung']) ?></textarea>
            </div>
            <div style="grid-column:1/-1;display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;padding-top:4px">
                <label for="hdDraftSendPartner" style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#334155;cursor:pointer">
                    <input id="hdDraftSendPartner" type="checkbox" name="send_to_partner" value="1" <?= $editingContract ? '' : 'checked' ?>>
                    <span>Gửi ngay sang trạng thái Chờ đối tác xem &amp; xác nhận chấp thuận</span>
                </label>
                <button type="submit" class="ha-btn ha-btn--primary">
                    <i class="fa-solid fa-file-signature"></i> <?= $editingContract ? 'Lưu cập nhật bản thảo' : 'Lưu &amp; Soạn hợp đồng' ?>
                </button>
            </div>
        </form>
    </section>

    <!-- SHEET: Nhật ký kiểm toán hợp đồng & xác minh đối tác -->
    <section class="ha-card bo-adm-tab-pane <?= $hdDefaultSheet === 'audit' ? 'is-active' : '' ?>" data-hd-pane="audit">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i>Nhật ký kiểm toán hợp đồng &amp; xác minh đối tác (<?= count($contractAuditLogs) ?>)</h2>
                <p class="ha-card-sub">Ghi nhận mọi thao tác soạn, chỉnh sửa bản thảo, gia hạn, gửi đối tác, ký điện tử và xác minh hiệu lực.</p>
            </div>
        </div>
        <?php if (empty($contractAuditLogs)): ?>
            <div class="ha-empty" style="padding:20px 12px">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <div>Chưa phát sinh nhật ký thao tác hợp đồng hoặc xác minh đối tác mới.</div>
            </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Hành động</th>
                        <th>Số HĐ / Khách sạn</th>
                        <th>Chuyển trạng thái</th>
                        <th>Người thực hiện</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($contractAuditLogs as $al):
                        $alTime = function_exists('admFormatDateTime') ? admFormatDateTime((string)($al['Thoi_Diem'] ?? '')) : (string)($al['Thoi_Diem'] ?? '—');
                        $alRole = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)($al['Vai_Tro_Thuc_Hien'] ?? '')) : (string)($al['Vai_Tro_Thuc_Hien'] ?? '');
                    ?>
                    <tr>
                        <td class="adm-nowrap" style="font-size:12px"><?= e($alTime) ?></td>
                        <td>
                            <span class="ha-badge ha-badge--blue"><?= e(getContractAuditActionLabel((string)$al['Hanh_Dong'])) ?></span>
                            <?php if (!empty($al['Ghi_Chu'])): ?>
                            <div style="font-size:11px;color:#64748b;margin-top:2px"><?= e((string)$al['Ghi_Chu']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= e((string)($al['So_Hop_Dong'] ?: '—')) ?></strong>
                            <?php if (!empty($al['Ten_Khach_San'])): ?>
                            <div style="font-size:11.2px;color:#64748b">#<?= (int)$al['Ma_Khach_San'] ?> · <?= e((string)$al['Ten_Khach_San']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:11.5px">
                            <?php
                            $stPreCode  = (string)($al['Trang_Thai_Xac_Minh_Truoc'] ?? '');
                            $stPostCode = (string)($al['Trang_Thai_Xac_Minh_Sau'] ?? '');
                            $stPreLbl   = $stPreCode !== '' ? getPartnerContractStatusMeta($stPreCode)['label'] : '';
                            $stPostLbl  = $stPostCode !== '' ? getPartnerContractStatusMeta($stPostCode)['label'] : '—';
                            ?>
                            <?= $stPreLbl !== '' ? e($stPreLbl) . ' → ' : '' ?>
                            <strong><?= e($stPostLbl) ?></strong>
                        </td>
                        <td style="font-size:12px">
                            <strong><?= e((string)($al['Ten_Nguoi_Thuc_Hien'] ?: ('#' . (int)$al['Nguoi_Thuc_Hien']))) ?></strong>
                            <div style="font-size:11px;color:#64748b"><?= e($alRole) ?></div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var tabsRoot = document.getElementById('hdSheetTabs');
    if (!tabsRoot) return;
    var btns = tabsRoot.querySelectorAll('[data-hd-sheet]');
    var panes = document.querySelectorAll('[data-hd-pane]');
    function openSheet(name) {
        btns.forEach(function (b) {
            var active = b.getAttribute('data-hd-sheet') === name;
            b.classList.toggle('is-active', active);
            b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        panes.forEach(function (p) {
            p.classList.toggle('is-active', p.getAttribute('data-hd-pane') === name);
        });
    }
    btns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            openSheet(btn.getAttribute('data-hd-sheet'));
        });
    });
    document.querySelectorAll('a[href="#contractDraftForm"]').forEach(function (lnk) {
        lnk.addEventListener('click', function (ev) {
            ev.preventDefault();
            openSheet('draft');
            var el = document.getElementById('contractDraftForm');
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });
    if (window.location.hash === '#contractDraftForm') {
        openSheet('draft');
    }
})();
</script>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
