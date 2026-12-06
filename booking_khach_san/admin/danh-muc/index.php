<?php
/**
 * [BC159] admin/danh-muc/index.php
 * Quản lý Danh mục dùng chung & Khuyến mãi / Mã giảm giá (Nhóm 9 — Hình 5.32)
 * Dành riêng cho Quản trị viên Tổng (requireAdminStrict).
 *
 * Bao gồm 4 phân hệ:
 *  - khuyen_mai  : Chương trình khuyến mãi (KHUYENMAI)
 *  - ma_giam_gia : Mã giảm giá / Voucher (MA_GIAM_GIA) kèm phạm vi khách sạn (Ma_Khach_San) & lịch sử sử dụng (DATPHONG)
 *  - tinh_thanh  : Tỉnh / Thành phố (TINH_THANH liên kết DON_VI_HANH_CHINH theo NQ 202/2025/QH15)
 *  - tien_nghi   : Tiện nghi khách sạn & phòng (TIENNGHI)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/catalog-functions.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireAdminStrict();

$db        = (new Database())->getConnection();
$actorRole = currentUserRole();
$csrf      = generateCsrfToken();

$validTabs = ['tinh_thanh', 'tien_nghi', 'khuyen_mai', 'ma_giam_gia'];
$tab = trim((string)($_REQUEST['tab'] ?? 'tinh_thanh'));
if (!in_array($tab, $validTabs, true)) {
    $tab = 'tinh_thanh';
}

/**
 * Lưu mới / cập nhật Mã giảm giá (MA_GIAM_GIA) có đầy đủ phạm vi khách sạn (Ma_Khach_San)
 * và kiểm tra điều kiện hợp lệ tại server (không sửa includes/catalog-functions.php).
 */
function saveCatalogCouponWithScope(PDO $db, string $actorRole, array $input): array
{
    if (!in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên mới được phép thay đổi mã giảm giá.'];
    }

    $id      = (int)($input['item_id'] ?? 0);
    $code    = strtoupper(trim((string)($input['code'] ?? '')));
    $kmId    = (int)($input['ma_khuyen_mai'] ?? 0);
    $hotelId = (int)($input['ma_khach_san'] ?? 0);
    $loai    = trim((string)($input['loai_giam'] ?? 'phan_tram'));
    $giaTri  = $input['gia_tri_giam'] ?? '';
    $donMin  = $input['gia_tri_don_toi_thieu'] ?? '0';
    $soLg    = trim((string)($input['so_luong'] ?? ''));
    $stVal   = trim((string)($input['trang_thai'] ?? 'active'));
    $tuDong  = !empty($input['tu_dong_ap_dung']) ? 1 : 0;
    $pvNgay  = trim((string)($input['pham_vi_ap_dung'] ?? 'booking_date'));
    if (!in_array($pvNgay, ['booking_date', 'check_in'], true)) {
        $pvNgay = 'booking_date';
    }

    if (!preg_match('/^[A-Z0-9_-]{3,50}$/', $code)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã giảm giá chỉ gồm chữ hoa, số, dấu gạch dưới (_) hoặc gạch ngang (-) dài 3–50 ký tự.'];
    }
    if (!in_array($loai, ['phan_tram', 'so_tien'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Loại giảm giá không hợp lệ.'];
    }
    if (!is_numeric($giaTri) || (float)$giaTri <= 0 || ($loai === 'phan_tram' && (float)$giaTri > 100) || ($loai === 'so_tien' && (float)$giaTri > 100000000)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị giảm không hợp lệ (Phần trăm: >0 đến 100%; Số tiền: >0 đến 100.000.000 ₫).'];
    }
    if (!is_numeric($donMin) || (float)$donMin < 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị đơn tối thiểu không được âm.'];
    }
    if (!in_array($stVal, ['active', 'inactive'], true)) {
        $stVal = 'active';
    }

    $soLgVal = null;
    if ($soLg !== '') {
        if (!ctype_digit($soLg) || (int)$soLg < 1) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Giới hạn số lượng mã phải là số nguyên lớn hơn hoặc bằng 1.'];
        }
        $soLgVal = (int)$soLg;
    }

    if ($kmId > 0) {
        $stKm = $db->prepare('SELECT Ngay_Ket_Thuc, Trang_Thai FROM KHUYENMAI WHERE Ma_Khuyen_Mai = :km LIMIT 1');
        $stKm->execute([':km' => $kmId]);
        $kmRow = $stKm->fetch(PDO::FETCH_ASSOC);
        if (!$kmRow) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Chương trình khuyến mãi liên kết không tồn tại.'];
        }
        if ($stVal === 'active' && (string)$kmRow['Ngay_Ket_Thuc'] < date('Y-m-d')) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Không thể kích hoạt mã gắn với chương trình khuyến mãi đã hết hạn.'];
        }
    }

    $hotelIdVal = null;
    if ($hotelId > 0) {
        $stKs = $db->prepare('SELECT Ma_Khach_San, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
        $stKs->execute([':hid' => $hotelId]);
        $ksRow = $stKs->fetch(PDO::FETCH_ASSOC);
        if (!$ksRow) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Khách sạn áp dụng không tồn tại trong hệ thống.'];
        }
        if ($stVal === 'active' && ((string)$ksRow['Trang_Thai'] !== 'active' || (int)$ksRow['An_Danh_Muc_Chinh'] === 1)) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Không thể kích hoạt mã giảm giá cho khách sạn đang ẩn khỏi danh mục công khai hoặc chưa mở bán.'];
        }
        $hotelIdVal = $hotelId;
    }

    $chkDup = $db->prepare('SELECT Ma_Giam_Gia FROM MA_GIAM_GIA WHERE Code = :code AND Ma_Giam_Gia <> :id LIMIT 1');
    $chkDup->execute([':code' => $code, ':id' => $id]);
    if ($chkDup->fetchColumn()) {
        return ['success' => false, 'http_status' => 409, 'message' => 'Mã giảm giá "' . $code . '" đã tồn tại.'];
    }

    $hasMggAuto = function_exists('boCatalogHasColumn') && boCatalogHasColumn($db, 'MA_GIAM_GIA', 'Tu_Dong_Ap_Dung');
    $hasMggPv   = function_exists('boCatalogHasColumn') && boCatalogHasColumn($db, 'MA_GIAM_GIA', 'Pham_Vi_Ap_Dung');

    if ($id > 0) {
        $stCur = $db->prepare('SELECT So_Lan_Da_Dung FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :id LIMIT 1');
        $stCur->execute([':id' => $id]);
        $used = $stCur->fetchColumn();
        if ($used === false) {
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy mã giảm giá cần cập nhật.'];
        }
        if ($soLgVal !== null && $soLgVal < (int)$used) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Giới hạn số lượng (' . $soLgVal . ') không thể nhỏ hơn số lượt đã sử dụng (' . (int)$used . ').'];
        }

        $updExtra = '';
        $updParams = [
            ':km'   => $kmId > 0 ? $kmId : null,
            ':ks'   => $hotelIdVal,
            ':code' => $code,
            ':loai' => $loai,
            ':gt'   => round((float)$giaTri, 2),
            ':dmin' => round((float)$donMin, 2),
            ':sl'   => $soLgVal,
            ':st'   => $stVal,
            ':id'   => $id,
        ];
        if ($hasMggAuto) {
            $updExtra .= ', Tu_Dong_Ap_Dung = :td';
            $updParams[':td'] = $tuDong;
        }
        if ($hasMggPv) {
            $updExtra .= ', Pham_Vi_Ap_Dung = :pv';
            $updParams[':pv'] = $pvNgay;
        }

        $upd = $db->prepare("
            UPDATE MA_GIAM_GIA
            SET    Ma_Khuyen_Mai = :km,
                   Ma_Khach_San = :ks,
                   Code = :code,
                   Loai_Giam = :loai,
                   Gia_Tri_Giam = :gt,
                   Gia_Tri_Don_Toi_Thieu = :dmin,
                   So_Luong = :sl,
                   Trang_Thai = :st{$updExtra}
            WHERE  Ma_Giam_Gia = :id
        ");
        $upd->execute($updParams);
        return ['success' => true, 'http_status' => 200, 'message' => 'Đã cập nhật mã giảm giá #' . $id . ' (' . $code . ').'];
    }

    $insCols = ['Ma_Khuyen_Mai', 'Ma_Khach_San', 'Code', 'Loai_Giam', 'Gia_Tri_Giam', 'Gia_Tri_Don_Toi_Thieu', 'So_Luong', 'Trang_Thai'];
    $insVals = [':km', ':ks', ':code', ':loai', ':gt', ':dmin', ':sl', ':st'];
    $insParams = [
        ':km'   => $kmId > 0 ? $kmId : null,
        ':ks'   => $hotelIdVal,
        ':code' => $code,
        ':loai' => $loai,
        ':gt'   => round((float)$giaTri, 2),
        ':dmin' => round((float)$donMin, 2),
        ':sl'   => $soLgVal,
        ':st'   => $stVal,
    ];
    if ($hasMggAuto) {
        $insCols[] = 'Tu_Dong_Ap_Dung';
        $insVals[] = ':td';
        $insParams[':td'] = $tuDong;
    }
    if ($hasMggPv) {
        $insCols[] = 'Pham_Vi_Ap_Dung';
        $insVals[] = ':pv';
        $insParams[':pv'] = $pvNgay;
    }

    $ins = $db->prepare('INSERT INTO MA_GIAM_GIA (' . implode(', ', $insCols) . ') VALUES (' . implode(', ', $insVals) . ')');
    $ins->execute($insParams);
    return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm mã giảm giá mới #' . (int)$db->lastInsertId() . ' (' . $code . ').'];
}

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $postTab = trim((string)($_POST['tab'] ?? $tab));
        $postAct = trim((string)($_POST['action'] ?? ''));
        if ($postTab === 'ma_giam_gia' && $postAct === 'save') {
            $res = saveCatalogCouponWithScope($db, $actorRole, $_POST);
        } elseif ($postTab === 'ma_giam_gia' && $postAct === 'toggle' && trim((string)($_POST['new_status'] ?? '')) === 'active') {
            $chkId = (int)($_POST['item_id'] ?? 0);
            $stHid = $db->prepare("
                SELECT ks.Ma_Khach_San, ks.Trang_Thai, COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
                FROM   MA_GIAM_GIA mg
                JOIN   KHACHSAN ks ON ks.Ma_Khach_San = mg.Ma_Khach_San
                WHERE  mg.Ma_Giam_Gia = :id
                LIMIT  1
            ");
            $stHid->execute([':id' => $chkId]);
            $ksScopeRow = $stHid->fetch(PDO::FETCH_ASSOC);
            if ($ksScopeRow && ((string)$ksScopeRow['Trang_Thai'] !== 'active' || (int)$ksScopeRow['An_Danh_Muc_Chinh'] === 1)) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Không thể kích hoạt lại mã giảm giá gắn với khách sạn mẫu ẩn danh mục (KS #' . (int)$ksScopeRow['Ma_Khach_San'] . ').'];
            } else {
                $res = handleCatalogAdminAction($db, $actorRole, $_POST);
                if (!empty($res['success'])) {
                    $res['message'] = 'Đã cập nhật trạng thái mục #' . $chkId . ' sang Hoạt động.';
                }
            }
        } else {
            $res = handleCatalogAdminAction($db, $actorRole, $_POST);
            if (!empty($res['success']) && $postAct === 'toggle') {
                $stLbl = (($_POST['new_status'] ?? '') === 'active') ? 'Hoạt động' : 'Tạm tắt';
                $res['message'] = 'Đã cập nhật trạng thái mục #' . (int)($_POST['item_id'] ?? 0) . ' sang ' . $stLbl . '.';
            }
        }
        if (!empty($res['success'])) {
            $actionSuccess = (string)$res['message'];
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = (string)($res['message'] ?? 'Không thể xử lý thao tác danh mục.');
        }
    }
}

// ── Tab counters (always live SQL) ───────────────────────────────────────────
$tabCounts = [
    'khuyen_mai'  => 0,
    'ma_giam_gia' => 0,
    'tinh_thanh'  => 0,
    'tien_nghi'   => 0,
];
$dvhcTotal = 0;
try {
    $tabCounts['tinh_thanh']  = (int)$db->query('SELECT COUNT(*) FROM TINH_THANH')->fetchColumn();
    $tabCounts['tien_nghi']   = (int)$db->query('SELECT COUNT(*) FROM TIENNGHI')->fetchColumn();
    $tabCounts['khuyen_mai']  = (int)$db->query('SELECT COUNT(*) FROM KHUYENMAI')->fetchColumn();
    $tabCounts['ma_giam_gia'] = (int)$db->query('SELECT COUNT(*) FROM MA_GIAM_GIA')->fetchColumn();
    $dvhcTotal                = (int)$db->query('SELECT COUNT(*) FROM DON_VI_HANH_CHINH')->fetchColumn();
} catch (Throwable $e) {
}

// ── Filters ──────────────────────────────────────────────────────────────────
$keyword   = trim((string)($_GET['keyword'] ?? ''));
$status    = trim((string)($_GET['status'] ?? ''));
$loaiFilter = trim((string)($_GET['loai'] ?? ''));
$timeFilter = trim((string)($_GET['time_state'] ?? ''));
$scopeFilter = trim((string)($_GET['scope'] ?? ''));
$kmFilter  = max(0, (int)($_GET['km_id'] ?? 0));
$dvhcFilter = max(0, (int)($_GET['dvhc_id'] ?? 0));
$todayYmd  = date('Y-m-d');

$kmList       = [];
$hotelsList   = [];
$dvhcList     = [];
$couponUsageMap = [];
$kmCodesMap   = [];
$items        = [];
$page         = max(1, (int)($_GET['page'] ?? 1));
$perPage      = 25;
$totalRows    = 0;
$totalPages   = 1;
$offset       = 0;

if ($tab === 'tinh_thanh') {
    try {
        $dvhcList = $db->query('SELECT Ma_DVHC, Ten_DVHC, Loai FROM DON_VI_HANH_CHINH ORDER BY Ten_DVHC ASC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
    }
    $where  = ['1=1'];
    $params = [];
    if ($keyword !== '') {
        $where[]        = '(t.Ten_Tinh_Thanh LIKE :kw1 OR t.Slug LIKE :kw2 OR COALESCE(d.Ten_DVHC, "") LIKE :kw3)';
        $params[':kw1'] = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
        $params[':kw3'] = '%' . $keyword . '%';
    }
    if (in_array($status, ['active', 'inactive'], true)) {
        $where[]       = 't.Trang_Thai = :st';
        $params[':st'] = $status;
    }
    if ($dvhcFilter > 0) {
        $where[]         = 't.Ma_DVHC = :dvhc';
        $params[':dvhc'] = $dvhcFilter;
    }
    $whereSql = implode(' AND ', $where);
    $stCnt = $db->prepare("SELECT COUNT(*) FROM TINH_THANH t LEFT JOIN DON_VI_HANH_CHINH d ON d.Ma_DVHC = t.Ma_DVHC WHERE {$whereSql}");
    $stCnt->execute($params);
    $totalRows  = (int)$stCnt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $st = $db->prepare("
        SELECT t.*, d.Ten_DVHC, d.Loai AS Loai_DVHC,
               (SELECT COUNT(*) FROM KHACHSAN k WHERE k.Ma_Tinh_Thanh = t.Ma_Tinh_Thanh) AS So_Tham_Chieu,
               (SELECT COUNT(*) FROM KHACHSAN k2 WHERE k2.Ma_Tinh_Thanh = t.Ma_Tinh_Thanh AND k2.Trang_Thai IN ('active','reference') AND COALESCE(k2.An_Danh_Muc_Chinh,0) = 0) AS So_KS_Cong_Khai
        FROM   TINH_THANH t
        LEFT JOIN DON_VI_HANH_CHINH d ON d.Ma_DVHC = t.Ma_DVHC
        WHERE  {$whereSql}
        ORDER  BY t.Ma_Tinh_Thanh ASC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $st->execute($params);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
} elseif ($tab === 'tien_nghi') {
    $where  = ['1=1'];
    $params = [];
    if ($keyword !== '') {
        $where[]       = 'tn.Ten_Tien_Nghi LIKE :kw';
        $params[':kw'] = '%' . $keyword . '%';
    }
    if (in_array($status, ['active', 'inactive'], true)) {
        $where[]       = 'tn.Trang_Thai = :st';
        $params[':st'] = $status;
    }
    if (in_array($loaiFilter, ['hotel', 'room'], true)) {
        $where[]         = 'tn.Loai_Tien_Nghi = :loai';
        $params[':loai'] = $loaiFilter;
    }
    $whereSql = implode(' AND ', $where);
    $stCnt = $db->prepare("SELECT COUNT(*) FROM TIENNGHI tn WHERE {$whereSql}");
    $stCnt->execute($params);
    $totalRows  = (int)$stCnt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $st = $db->prepare("
        SELECT tn.*,
               (SELECT COUNT(*) FROM KHACHSAN_TIENNGHI kt WHERE kt.Ma_Tien_Nghi = tn.Ma_Tien_Nghi) AS Ref_KS,
               (SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI lpt WHERE lpt.Ma_Tien_Nghi = tn.Ma_Tien_Nghi) AS Ref_LP,
               (SELECT COUNT(*) FROM DICHVU dv WHERE dv.Ma_Tien_Nghi_Lien_Ket = tn.Ma_Tien_Nghi) AS Ref_DV
        FROM   TIENNGHI tn
        WHERE  {$whereSql}
        ORDER  BY tn.Loai_Tien_Nghi ASC, tn.Ma_Tien_Nghi ASC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $st->execute($params);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($items as &$it) {
        $it['So_Tham_Chieu'] = (int)$it['Ref_KS'] + (int)$it['Ref_LP'] + (int)$it['Ref_DV'];
    }
    unset($it);
} elseif ($tab === 'khuyen_mai') {
    $hotelsList = $db->query("
        SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
        FROM   KHACHSAN
        ORDER  BY (Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh, 0) = 0) DESC, Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $where  = ['1=1'];
    $params = [];
    if ($keyword !== '') {
        $where[]        = '(km.Ten_Khuyen_Mai LIKE :kw1 OR COALESCE(km.Mo_Ta, "") LIKE :kw2 OR COALESCE(ks.Ten_Khach_San, "") LIKE :kw3)';
        $params[':kw1'] = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
        $params[':kw3'] = '%' . $keyword . '%';
    }
    if (in_array($status, ['active', 'inactive'], true)) {
        $where[]       = 'km.Trang_Thai = :st';
        $params[':st'] = $status;
    }
    if ($scopeFilter === 'global') {
        $where[] = "(COALESCE(km.Pham_Vi_Ap_Dung, 'toan_he_thong') = 'toan_he_thong' AND km.Ma_Khach_San IS NULL)";
    } elseif ($scopeFilter === 'hotel') {
        $where[] = "(km.Pham_Vi_Ap_Dung = 'khach_san' OR km.Ma_Khach_San IS NOT NULL)";
    } elseif ($scopeFilter === 'auto_apply') {
        $where[] = 'COALESCE(km.Tu_Dong_Ap_Dung, 0) = 1';
    }
    if ($timeFilter === 'running') {
        $where[] = 'km.Ngay_Bat_Dau <= :d1 AND km.Ngay_Ket_Thuc >= :d2';
        $params[':d1'] = $todayYmd;
        $params[':d2'] = $todayYmd;
    } elseif ($timeFilter === 'upcoming') {
        $where[] = 'km.Ngay_Bat_Dau > :d1';
        $params[':d1'] = $todayYmd;
    } elseif ($timeFilter === 'expired') {
        $where[] = 'km.Ngay_Ket_Thuc < :d1';
        $params[':d1'] = $todayYmd;
    }
    $whereSql = implode(' AND ', $where);
    $stCnt = $db->prepare("SELECT COUNT(*) FROM KHUYENMAI km LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = km.Ma_Khach_San WHERE {$whereSql}");
    $stCnt->execute($params);
    $totalRows  = (int)$stCnt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $st = $db->prepare("
        SELECT km.*,
               ks.Ten_Khach_San,
               (SELECT COUNT(*) FROM MA_GIAM_GIA mg WHERE mg.Ma_Khuyen_Mai = km.Ma_Khuyen_Mai) AS So_Tham_Chieu,
               (SELECT COUNT(*) FROM MA_GIAM_GIA mg2 WHERE mg2.Ma_Khuyen_Mai = km.Ma_Khuyen_Mai AND mg2.Trang_Thai = 'active') AS So_Ma_Hoat_Dong
        FROM   KHUYENMAI km
        LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = km.Ma_Khach_San
        WHERE  {$whereSql}
        ORDER  BY km.Ma_Khuyen_Mai DESC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $st->execute($params);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);

    try {
        $allCodes = $db->query('SELECT Ma_Khuyen_Mai, Code, Loai_Giam, Gia_Tri_Giam, Trang_Thai FROM MA_GIAM_GIA WHERE Ma_Khuyen_Mai IS NOT NULL ORDER BY Ma_Giam_Gia ASC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($allCodes as $cRow) {
            $kmCodesMap[(int)$cRow['Ma_Khuyen_Mai']][] = $cRow;
        }
    } catch (Throwable $e) {
    }
} else {
    // ma_giam_gia
    $kmList = $db->query('SELECT Ma_Khuyen_Mai, Ten_Khuyen_Mai, Ngay_Bat_Dau, Ngay_Ket_Thuc, Trang_Thai FROM KHUYENMAI ORDER BY Ma_Khuyen_Mai DESC')->fetchAll(PDO::FETCH_ASSOC);
    $hotelsList = $db->query("
        SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
        FROM   KHACHSAN
        ORDER  BY (Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh, 0) = 0) DESC, Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $where  = ['1=1'];
    $params = [];
    if ($keyword !== '') {
        $where[]        = '(mg.Code LIKE :kw1 OR COALESCE(km.Ten_Khuyen_Mai, "") LIKE :kw2 OR COALESCE(ks.Ten_Khach_San, "") LIKE :kw3)';
        $params[':kw1'] = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
        $params[':kw3'] = '%' . $keyword . '%';
    }
    if ($kmFilter > 0) {
        $where[]         = 'mg.Ma_Khuyen_Mai = :kmid';
        $params[':kmid'] = $kmFilter;
    }
    if ($scopeFilter === 'global') {
        $where[] = 'mg.Ma_Khach_San IS NULL';
    } elseif ($scopeFilter === 'hotel') {
        $where[] = 'mg.Ma_Khach_San IS NOT NULL';
    }
    if (in_array($loaiFilter, ['phan_tram', 'so_tien'], true)) {
        $where[]         = 'mg.Loai_Giam = :loai';
        $params[':loai'] = $loaiFilter;
    }
    if ($status === 'active') {
        $where[] = "mg.Trang_Thai = 'active'";
    } elseif ($status === 'inactive') {
        $where[] = "mg.Trang_Thai = 'inactive'";
    } elseif ($status === 'expired') {
        $where[]         = 'km.Ngay_Ket_Thuc IS NOT NULL AND km.Ngay_Ket_Thuc < :d_exp';
        $params[':d_exp'] = $todayYmd;
    } elseif ($status === 'exhausted') {
        $where[] = 'mg.So_Luong IS NOT NULL AND mg.So_Luong > 0 AND mg.So_Lan_Da_Dung >= mg.So_Luong';
    }

    $whereSql = implode(' AND ', $where);
    $stCnt = $db->prepare("
        SELECT COUNT(*)
        FROM   MA_GIAM_GIA mg
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        LEFT JOIN KHACHSAN ks  ON ks.Ma_Khach_San  = mg.Ma_Khach_San
        WHERE  {$whereSql}
    ");
    $stCnt->execute($params);
    $totalRows  = (int)$stCnt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $st = $db->prepare("
        SELECT mg.*,
               km.Ten_Khuyen_Mai, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc, km.Trang_Thai AS KM_Trang_Thai,
               ks.Ten_Khach_San, ks.Trang_Thai AS KS_Trang_Thai, COALESCE(ks.An_Danh_Muc_Chinh, 0) AS KS_An_Danh_Muc
        FROM   MA_GIAM_GIA mg
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        LEFT JOIN KHACHSAN ks  ON ks.Ma_Khach_San  = mg.Ma_Khach_San
        WHERE  {$whereSql}
        ORDER  BY mg.Ma_Giam_Gia DESC
        LIMIT  {$perPage} OFFSET {$offset}
    ");
    $st->execute($params);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);

    // Load real coupon usage history from DATPHONG scoped to the current page's coupons (no silent global LIMIT 200)
    if (!empty($items)) {
        $pageCouponIds = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['Ma_Giam_Gia'], $items)));
        if (!empty($pageCouponIds)) {
            $couponIn = implode(',', $pageCouponIds);
            try {
                $stUse = $db->query("
                    SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Giam_Gia, dp.Ma_Code_Giam_Gia,
                           dp.So_Tien_Giam, dp.Tong_Tien, dp.Trang_Thai_Dat_Phong, dp.Ngay_Tao,
                           dp.Ten_Nguoi_Lien_He, ks.Ten_Khach_San
                    FROM   DATPHONG dp
                    LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San
                    WHERE  dp.Ma_Giam_Gia IN ({$couponIn})
                    ORDER  BY dp.Ma_Dat_Phong DESC
                ");
                foreach ($stUse->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $couponUsageMap[(int)$ur['Ma_Giam_Gia']][] = $ur;
                }
            } catch (Throwable $e) {
            }
        }
    }
}

// ── KPI stats for current tab (unfiltered live SQL so KPIs stay truthful) ───
$kpiCards = [];
try {
    if ($tab === 'khuyen_mai') {
        $kmAll = $db->query('SELECT Ngay_Bat_Dau, Ngay_Ket_Thuc, Trang_Thai FROM KHUYENMAI')->fetchAll(PDO::FETCH_ASSOC);
        $running = 0; $upcoming = 0; $expired = 0; $inactive = 0;
        foreach ($kmAll as $r) {
            if ($r['Trang_Thai'] !== 'active') {
                $inactive++;
            } elseif ($r['Ngay_Ket_Thuc'] < $todayYmd) {
                $expired++;
            } elseif ($r['Ngay_Bat_Dau'] > $todayYmd) {
                $upcoming++;
            } else {
                $running++;
            }
        }
        $linkedCodes = (int)$db->query('SELECT COUNT(*) FROM MA_GIAM_GIA WHERE Ma_Khuyen_Mai IS NOT NULL')->fetchColumn();
        $kpiCards = [
            ['label' => 'Tổng chương trình',  'value' => admFormatNumber(count($kmAll)), 'sub' => 'Toàn bộ chiến dịch khuyến mãi đang quản lý', 'tone' => 'blue',    'icon' => 'fa-bullhorn'],
            ['label' => 'Đang áp dụng',       'value' => admFormatNumber($running),      'sub' => 'Trong thời hạn & trạng thái Hoạt động',     'tone' => 'emerald', 'icon' => 'fa-circle-check'],
            ['label' => 'Sắp diễn ra / Hết hạn', 'value' => $upcoming . ' / ' . $expired, 'sub' => $inactive . ' chương trình đang tạm tắt',   'tone' => 'amber',   'icon' => 'fa-calendar-days'],
            ['label' => 'Mã giảm giá gắn kèm', 'value' => admFormatNumber($linkedCodes), 'sub' => 'Liên kết từ danh sách mã giảm giá',         'tone' => 'purple',  'icon' => 'fa-ticket'],
        ];
    } elseif ($tab === 'ma_giam_gia') {
        $mggAll = $db->query("
            SELECT mg.Ma_Khach_San, mg.So_Luong, mg.So_Lan_Da_Dung, mg.Trang_Thai,
                   km.Ngay_Ket_Thuc, km.Trang_Thai AS KM_Trang_Thai,
                   ks.Trang_Thai AS KS_Trang_Thai, COALESCE(ks.An_Danh_Muc_Chinh, 0) AS KS_Hidden
            FROM   MA_GIAM_GIA mg
            LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
            LEFT JOIN KHACHSAN ks  ON ks.Ma_Khach_San  = mg.Ma_Khach_San
        ")->fetchAll(PDO::FETCH_ASSOC);
        $validAct = 0; $globalCnt = 0; $hotelCnt = 0; $hiddenHotelCnt = 0; $totalUsed = 0;
        foreach ($mggAll as $r) {
            $totalUsed += (int)$r['So_Lan_Da_Dung'];
            if (empty($r['Ma_Khach_San'])) {
                $globalCnt++;
            } else {
                $hotelCnt++;
                if ((string)$r['Trang_Thai'] === 'active' && ((string)$r['KS_Trang_Thai'] !== 'active' || (int)$r['KS_Hidden'] === 1)) {
                    $hiddenHotelCnt++;
                }
            }
            $isExp = !empty($r['Ngay_Ket_Thuc']) && $r['Ngay_Ket_Thuc'] < $todayYmd;
            $isExh = $r['So_Luong'] !== null && (int)$r['So_Luong'] > 0 && (int)$r['So_Lan_Da_Dung'] >= (int)$r['So_Luong'];
            if ($r['Trang_Thai'] === 'active' && !$isExp && !$isExh) {
                $validAct++;
            }
        }
        $kpiCards = [
            ['label' => 'Tổng mã giảm giá',   'value' => admFormatNumber(count($mggAll)), 'sub' => 'Toàn bộ mã ưu đãi trên nền tảng',          'tone' => 'blue',    'icon' => 'fa-ticket'],
            ['label' => 'Đang khả dụng',      'value' => admFormatNumber($validAct),      'sub' => 'Hoạt động, còn hạn & còn lượt dùng',       'tone' => 'emerald', 'icon' => 'fa-circle-check'],
            ['label' => 'Phạm vi áp dụng',    'value' => $globalCnt . ' / ' . $hotelCnt,  'sub' => 'Toàn hệ thống / Riêng theo khách sạn',     'tone' => 'cyan',    'icon' => 'fa-building'],
            ['label' => 'Tổng lượt đã dùng',  'value' => admFormatNumber($totalUsed),     'sub' => 'Đối soát trực tiếp từ đơn đặt phòng',      'tone' => 'purple',  'icon' => 'fa-chart-simple'],
        ];
    } elseif ($tab === 'tinh_thanh') {
        $ttAct = (int)$db->query("SELECT COUNT(*) FROM TINH_THANH WHERE Trang_Thai = 'active'")->fetchColumn();
        $ttWithKs = (int)$db->query('SELECT COUNT(DISTINCT Ma_Tinh_Thanh) FROM KHACHSAN WHERE Ma_Tinh_Thanh IS NOT NULL')->fetchColumn();
        $ttLinkedDvhc = (int)$db->query('SELECT COUNT(*) FROM TINH_THANH WHERE Ma_DVHC IS NOT NULL')->fetchColumn();
        $kpiCards = [
            ['label' => 'Điểm đến / Tỉnh thành', 'value' => admFormatNumber($tabCounts['tinh_thanh']), 'sub' => $ttAct . ' đang hoạt động',                   'tone' => 'blue',    'icon' => 'fa-map-location-dot'],
            ['label' => 'Đơn vị hành chính mới', 'value' => admFormatNumber($dvhcTotal),               'sub' => 'Theo Nghị quyết 202/2025/QH15',              'tone' => 'cyan',    'icon' => 'fa-landmark'],
            ['label' => 'Đã ánh xạ ĐVHC',        'value' => admFormatNumber($ttLinkedDvhc),            'sub' => 'Trên tổng ' . $tabCounts['tinh_thanh'] . ' điểm đến', 'tone' => 'emerald', 'icon' => 'fa-link'],
            ['label' => 'Địa phương có KS',      'value' => admFormatNumber($ttWithKs),                'sub' => 'Có cơ sở lưu trú tham chiếu',                'tone' => 'purple',  'icon' => 'fa-hotel'],
        ];
    } else {
        $tnHotel = (int)$db->query("SELECT COUNT(*) FROM TIENNGHI WHERE Loai_Tien_Nghi = 'hotel'")->fetchColumn();
        $tnRoom  = (int)$db->query("SELECT COUNT(*) FROM TIENNGHI WHERE Loai_Tien_Nghi = 'room'")->fetchColumn();
        $tnAct   = (int)$db->query("SELECT COUNT(*) FROM TIENNGHI WHERE Trang_Thai = 'active'")->fetchColumn();
        $kpiCards = [
            ['label' => 'Tổng tiện nghi',       'value' => admFormatNumber($tabCounts['tien_nghi']), 'sub' => $tnAct . ' đang hoạt động',            'tone' => 'blue',    'icon' => 'fa-wand-magic-sparkles'],
            ['label' => 'Tiện nghi khách sạn',  'value' => admFormatNumber($tnHotel),                'sub' => 'Phân loại cấp cơ sở lưu trú',         'tone' => 'cyan',    'icon' => 'fa-hotel'],
            ['label' => 'Tiện nghi hạng phòng', 'value' => admFormatNumber($tnRoom),                 'sub' => 'Phân loại bên trong phòng nghỉ',       'tone' => 'purple',  'icon' => 'fa-bed'],
            ['label' => 'Bảo vệ tham chiếu',    'value' => '100%',                                   'sub' => 'Chặn xóa cứng khi đang liên kết',     'tone' => 'emerald', 'icon' => 'fa-shield-halved'],
        ];
    }
} catch (Throwable $e) {
}

// ── Edit item preload (when ?edit_id=X) ──────────────────────────────────────
$editId   = (int)($_GET['edit_id'] ?? 0);
$editItem = null;
$pkMap    = ['tinh_thanh' => 'Ma_Tinh_Thanh', 'tien_nghi' => 'Ma_Tien_Nghi', 'khuyen_mai' => 'Ma_Khuyen_Mai', 'ma_giam_gia' => 'Ma_Giam_Gia'];
$pkCol    = $pkMap[$tab];
if ($editId > 0) {
    foreach ($items as $it) {
        if ((int)$it[$pkCol] === $editId) {
            $editItem = $it;
            break;
        }
    }
}

$tabsMeta = [
    'khuyen_mai'  => ['label' => 'Khuyến mãi',         'icon' => 'fa-bullhorn',         'eyebrow' => 'KHUYẾN MÃI · CHƯƠNG TRÌNH ƯU ĐÃI', 'title' => 'Quản lý khuyến mãi',       'sub' => 'Quản lý các chương trình ưu đãi theo khoảng thời gian hiệu lực và danh sách mã giảm giá gắn kèm.', 'add_label' => 'Thêm khuyến mãi'],
    'ma_giam_gia' => ['label' => 'Mã giảm giá',        'icon' => 'fa-ticket',           'eyebrow' => 'MÃ GIẢM GIÁ · VOUCHER ĐẶT PHÒNG', 'title' => 'Quản lý mã giảm giá',      'sub' => 'Thiết lập mã voucher (% hoặc VNĐ), đơn tối thiểu, giới hạn lượt dùng, phạm vi toàn hệ thống hoặc theo khách sạn và tra cứu lịch sử sử dụng.', 'add_label' => 'Thêm mã giảm giá'],
    'tinh_thanh'  => ['label' => 'Tỉnh / Thành phố',   'icon' => 'fa-map-location-dot', 'eyebrow' => 'DANH MỤC ĐỊA LÝ · ĐIỂM ĐẾN',      'title' => 'Quản lý tỉnh / thành phố', 'sub' => 'Danh mục địa phương & điểm đến du lịch liên kết 34 đơn vị hành chính theo Nghị quyết 202/2025/QH15.', 'add_label' => 'Thêm tỉnh / thành'],
    'tien_nghi'   => ['label' => 'Tiện nghi',          'icon' => 'fa-list-check',       'eyebrow' => 'DANH MỤC CHUẨN · TIỆN NGHI',      'title' => 'Quản lý tiện nghi',        'sub' => 'Chuẩn hóa danh mục tiện nghi khách sạn và hạng phòng dùng chung trên toàn nền tảng BookingOne.', 'add_label' => 'Thêm tiện nghi'],
];
$curMeta = $tabsMeta[$tab];

$pageTitle = $curMeta['title'] . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <?= admRenderPageHero([
        'eyebrow'      => $curMeta['eyebrow'],
        'eyebrow_tone' => $tab === 'ma_giam_gia' ? 'purple' : ($tab === 'khuyen_mai' ? 'blue' : 'cyan'),
        'icon'         => $curMeta['icon'],
        'title'        => $curMeta['title'],
        'subtitle'     => $curMeta['sub'],
        'actions_html' => '<button type="button" class="ha-btn ha-btn--primary" data-cat-action="create"><i class="fa-solid fa-plus"></i> ' . admEscape($curMeta['add_label']) . '</button>',
    ]) ?>

    <?= admRenderFlashBanner($actionSuccess, $actionError) ?>

    <!-- Tab Navigation Strip -->
    <nav class="ha-card ha-card--tight" aria-label="Phân loại danh mục dùng chung" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
        <div style="display:flex;flex-wrap:wrap;gap:8px">
            <?php foreach ($tabsMeta as $tk => $tm): ?>
            <a href="<?= BASE_URL ?>admin/danh-muc/?tab=<?= admEscape($tk) ?>"
               class="ha-btn ha-btn--sm <?= $tab === $tk ? 'ha-btn--primary' : 'ha-btn--soft' ?>">
                <i class="fa-solid <?= admEscape($tm['icon']) ?>"></i>
                <span><?= admEscape($tm['label']) ?></span>
                <span class="ha-badge <?= $tab === $tk ? 'ha-badge--cyan' : 'ha-badge--slate' ?>" style="padding:1px 7px;font-size:10.5px"><?= (int)$tabCounts[$tk] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <span style="font-size:12px;color:#64748b;font-weight:600">
            <i class="fa-solid fa-shield-halved" style="color:#0284c7"></i> Chặn xóa cứng bản ghi đang tham chiếu
        </span>
    </nav>

    <!-- 4-Card KPI Strip -->
    <?php if (!empty($kpiCards)): ?>
    <section class="adm-stat-strip-4">
        <?php foreach ($kpiCards as $kc): ?>
            <?= admRenderKpiCard($kc) ?>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <!-- Transparent Info Alert on Hidden-Hotel Scoped Coupons (MA_GIAM_GIA) -->
    <?php if ($tab === 'ma_giam_gia' && !empty($hiddenHotelCnt)): ?>
    <?= admRenderAlertBanner([
        'key'            => 'promo.hidden_hotel_scope_notice',
        'severity'       => 'info',
        'category_label' => 'Phạm vi áp dụng',
        'title'          => 'Có ' . (int)$hiddenHotelCnt . ' mã giảm giá đang hoạt động nhưng gắn phạm vi khách sạn mẫu ẩn danh mục',
        'cause'          => 'Các mã này áp dụng cho cơ sở đang ẩn khỏi danh mục công khai. Khách hàng đặt trên 4 khách sạn đang mở bán công khai sẽ chỉ dùng được các mã Toàn hệ thống hoặc mã gắn đúng khách sạn đó.',
        'action_label'   => 'Lọc mã theo KS',
        'action_url'     => BASE_URL . 'admin/danh-muc/?tab=ma_giam_gia&scope=hotel',
    ]) ?>
    <?php endif; ?>

    <!-- Filter Bar Card (Hình 5.32 style) -->
    <section class="ha-card ha-card--tight">
        <?php
        $filterBarCls = match ($tab) {
            'ma_giam_gia' => 'adm-filter-bar adm-filter-bar--5',
            'khuyen_mai'  => 'adm-filter-bar adm-filter-bar--4',
            'tien_nghi', 'tinh_thanh' => 'adm-filter-bar adm-filter-bar--3',
            default => 'adm-filter-bar adm-filter-bar--2',
        };
        ?>
        <form method="GET" action="<?= BASE_URL ?>admin/danh-muc/" class="<?= $filterBarCls ?>">
            <input type="hidden" name="tab" value="<?= admEscape($tab) ?>">

            <div class="adm-filter-field">
                <label class="ha-label" for="catKw">Từ khóa tìm kiếm</label>
                <input id="catKw" type="text" name="keyword" value="<?= admEscape($keyword) ?>" class="ha-input"
                       placeholder="<?= $tab === 'ma_giam_gia' ? 'Tìm mã giảm giá, chương trình, khách sạn...' : ($tab === 'khuyen_mai' ? 'Tìm tên khuyến mãi, mô tả...' : 'Tìm theo tên / mã định danh...') ?>">
            </div>

            <?php if ($tab === 'khuyen_mai'): ?>
            <div class="adm-filter-field">
                <label class="ha-label" for="catKmScope">Phạm vi &amp; Áp dụng</label>
                <select id="catKmScope" name="scope" class="ha-select">
                    <option value="">Tất cả phạm vi</option>
                    <option value="global"     <?= $scopeFilter === 'global'     ? 'selected' : '' ?>>Toàn hệ thống</option>
                    <option value="hotel"      <?= $scopeFilter === 'hotel'      ? 'selected' : '' ?>>Theo khách sạn</option>
                    <option value="auto_apply" <?= $scopeFilter === 'auto_apply' ? 'selected' : '' ?>>Tự động áp dụng</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="catTimeState">Hiệu lực thời gian</label>
                <select id="catTimeState" name="time_state" class="ha-select">
                    <option value="">Tất cả hiệu lực</option>
                    <option value="running"  <?= $timeFilter === 'running'  ? 'selected' : '' ?>>Đang áp dụng</option>
                    <option value="upcoming" <?= $timeFilter === 'upcoming' ? 'selected' : '' ?>>Sắp diễn ra</option>
                    <option value="expired"  <?= $timeFilter === 'expired'  ? 'selected' : '' ?>>Đã hết hạn</option>
                </select>
            </div>
            <?php elseif ($tab === 'ma_giam_gia'): ?>
            <div class="adm-filter-field">
                <label class="ha-label" for="catKmFilter">Chương trình KM</label>
                <select id="catKmFilter" name="km_id" class="ha-select">
                    <option value="0">Tất cả chương trình</option>
                    <?php foreach ($kmList as $kmOpt): ?>
                    <option value="<?= (int)$kmOpt['Ma_Khuyen_Mai'] ?>" <?= $kmFilter === (int)$kmOpt['Ma_Khuyen_Mai'] ? 'selected' : '' ?>>
                        #<?= (int)$kmOpt['Ma_Khuyen_Mai'] ?> · <?= admEscape($kmOpt['Ten_Khuyen_Mai']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="catScope">Phạm vi áp dụng</label>
                <select id="catScope" name="scope" class="ha-select">
                    <option value="">Tất cả phạm vi</option>
                    <option value="global" <?= $scopeFilter === 'global' ? 'selected' : '' ?>>Toàn hệ thống</option>
                    <option value="hotel"  <?= $scopeFilter === 'hotel'  ? 'selected' : '' ?>>Khách sạn cụ thể</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="catLoaiGiam">Loại giảm</label>
                <select id="catLoaiGiam" name="loai" class="ha-select">
                    <option value="">Tất cả loại giảm</option>
                    <option value="phan_tram" <?= $loaiFilter === 'phan_tram' ? 'selected' : '' ?>>Phần trăm (%)</option>
                    <option value="so_tien"   <?= $loaiFilter === 'so_tien'   ? 'selected' : '' ?>>Số tiền cố định (₫)</option>
                </select>
            </div>
            <?php elseif ($tab === 'tien_nghi'): ?>
            <div class="adm-filter-field">
                <label class="ha-label" for="catLoaiTn">Phân loại tiện nghi</label>
                <select id="catLoaiTn" name="loai" class="ha-select">
                    <option value="">Tất cả phân loại</option>
                    <option value="hotel" <?= $loaiFilter === 'hotel' ? 'selected' : '' ?>>Tiện nghi khách sạn</option>
                    <option value="room"  <?= $loaiFilter === 'room'  ? 'selected' : '' ?>>Tiện nghi hạng phòng</option>
                </select>
            </div>
            <?php elseif ($tab === 'tinh_thanh'): ?>
            <div class="adm-filter-field">
                <label class="ha-label" for="catDvhc">Đơn vị hành chính (34 ĐVHC)</label>
                <select id="catDvhc" name="dvhc_id" class="ha-select">
                    <option value="0">Tất cả ĐVHC</option>
                    <?php foreach ($dvhcList as $dvOpt): ?>
                    <option value="<?= (int)$dvOpt['Ma_DVHC'] ?>" <?= $dvhcFilter === (int)$dvOpt['Ma_DVHC'] ? 'selected' : '' ?>>
                        <?= admEscape($dvOpt['Ten_DVHC']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div class="adm-filter-field">
                <label class="ha-label" for="catStatus">Trạng thái</label>
                <select id="catStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active"   <?= $status === 'active'   ? 'selected' : '' ?>>Hoạt động</option>
                    <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Tạm tắt</option>
                    <?php if ($tab === 'ma_giam_gia'): ?>
                    <option value="expired"   <?= $status === 'expired'   ? 'selected' : '' ?>>Đã hết hạn</option>
                    <option value="exhausted" <?= $status === 'exhausted' ? 'selected' : '' ?>>Hết lượt dùng</option>
                    <?php endif; ?>
                </select>
            </div>

            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">
                    <i class="fa-solid fa-filter"></i> Lọc
                </button>
                <a href="<?= BASE_URL ?>admin/danh-muc/?tab=<?= admEscape($tab) ?>" class="ha-btn ha-btn--soft ha-btn--sm">
                    Đặt lại
                </a>
            </div>
        </form>
    </section>

    <!-- Data Table Card -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách <?= admEscape($curMeta['label']) ?></h2>
                <p class="ha-card-sub">Khớp bộ lọc <strong><?= number_format($totalRows) ?></strong> / <?= (int)$tabCounts[$tab] ?> bản ghi trong hệ thống (<?= $perPage ?> bản ghi/trang).</p>
            </div>
            <button type="button" class="ha-btn ha-btn--soft-blue ha-btn--sm" data-cat-action="create">
                <i class="fa-solid fa-plus"></i> <?= admEscape($curMeta['add_label']) ?>
            </button>
        </div>

        <?php if (empty($items)): ?>
            <?= admRenderEmptyState(
                'Không tìm thấy ' . mb_strtolower($curMeta['label'], 'UTF-8') . ' phù hợp',
                'Thử thay đổi từ khóa, bộ lọc trạng thái hoặc thêm mới bản ghi vào danh mục.',
                $curMeta['icon'],
                'Xóa bộ lọc',
                BASE_URL . 'admin/danh-muc/?tab=' . urlencode($tab)
            ) ?>
        <?php else: ?>
        <div class="adm-table-wrap">
            <table class="adm-table <?= $tab === 'ma_giam_gia' ? 'adm-table--dense' : '' ?>">
                <thead>
                    <?php if ($tab === 'khuyen_mai'): ?>
                    <tr>
                        <th>Tiêu đề &amp; Ưu đãi</th>
                        <th>Phạm vi áp dụng</th>
                        <th>Mã giảm giá gắn kèm</th>
                        <th class="adm-nowrap">Thời gian hiệu lực</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                    <?php elseif ($tab === 'ma_giam_gia'): ?>
                    <tr>
                        <th>Mã giảm giá</th>
                        <th class="adm-nowrap" style="text-align:right">Mức giảm</th>
                        <th class="adm-nowrap" style="text-align:right">Đơn tối thiểu</th>
                        <th>Phạm vi áp dụng</th>
                        <th class="adm-nowrap">Thời gian</th>
                        <th class="adm-nowrap">Lượt dùng</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                    <?php elseif ($tab === 'tinh_thanh'): ?>
                    <tr>
                        <th class="adm-nowrap">Mã</th>
                        <th>Tỉnh / Thành phố</th>
                        <th>Đơn vị hành chính (NQ 202/2025)</th>
                        <th class="adm-nowrap">Khách sạn</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <th class="adm-nowrap">Mã</th>
                        <th>Tiện nghi</th>
                        <th class="adm-nowrap">Phân loại</th>
                        <th class="adm-nowrap">Đang tham chiếu</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                    <?php endif; ?>
                </thead>
                <tbody>
                    <?php foreach ($items as $it):
                        $iid   = (int)$it[$pkCol];
                        $isAct = ($it['Trang_Thai'] ?? 'active') === 'active';
                    ?>
                    <tr>
                        <?php if ($tab === 'khuyen_mai'):
                            $bd = (string)($it['Ngay_Bat_Dau'] ?? '');
                            $kt = (string)($it['Ngay_Ket_Thuc'] ?? '');
                            $effectiveState = !$isAct ? 'inactive' : ($kt < $todayYmd ? 'expired' : ($bd > $todayYmd ? 'upcoming' : 'active'));
                            $linkedCodes = $kmCodesMap[$iid] ?? [];
                            $kmPv   = (string)($it['Pham_Vi_Ap_Dung'] ?? 'toan_he_thong');
                            $kmPvn  = (string)($it['Pham_Vi_Ngay'] ?? 'booking_date');
                            $kmKsId = (int)($it['Ma_Khach_San'] ?? 0);
                            $kmLgg  = (string)($it['Loai_Giam_Gia'] ?? 'percent');
                            $kmGtg  = (float)($it['Gia_Tri_Giam'] ?? 0);
                            $kmDmin = (float)($it['Gia_Tri_Don_Toi_Thieu'] ?? 0);
                            $kmAuto = ((int)($it['Tu_Dong_Ap_Dung'] ?? 0) === 1);
                            $payloadKm = [
                                'id'   => $iid,
                                'ten'  => (string)$it['Ten_Khuyen_Mai'],
                                'bd'   => $bd,
                                'kt'   => $kt,
                                'mota' => (string)($it['Mo_Ta'] ?? ''),
                                'tt'   => (string)$it['Trang_Thai'],
                                'pv'   => $kmPv,
                                'pvn'  => $kmPvn,
                                'ks'   => $kmKsId,
                                'lgg'  => $kmLgg,
                                'gtg'  => $kmGtg,
                                'dmin' => $kmDmin,
                                'auto' => $kmAuto ? 1 : 0,
                            ];
                        ?>
                        <td>
                            <div style="font-weight:800;color:#0f172a">
                                <span style="color:#64748b;font-weight:700">#<?= $iid ?></span> · <?= admEscape($it['Ten_Khuyen_Mai']) ?>
                            </div>
                            <div style="display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin-top:4px">
                                <?php if ($kmGtg > 0): ?>
                                    <span class="ha-badge ha-badge--green" style="font-size:10.5px">
                                        Giảm <?= $kmLgg === 'fixed' ? admFormatMoney($kmGtg) : (rtrim(rtrim(number_format($kmGtg, 2, '.', ''), '0'), '.') . '%') ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($kmAuto): ?>
                                    <span class="ha-badge ha-badge--purple" style="font-size:10.5px"><i class="fa-solid fa-bolt"></i> Tự động áp dụng</span>
                                <?php endif; ?>
                                <?php if ($kmDmin > 0): ?>
                                    <span class="ha-badge ha-badge--slate" style="font-size:10.5px">Đơn từ <?= admFormatMoney($kmDmin) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($it['Mo_Ta'])): ?>
                            <div style="font-size:12px;color:#64748b;margin-top:3px"><?= admEscape($it['Mo_Ta']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($kmPv === 'khach_san' && $kmKsId > 0): ?>
                                <div style="font-weight:700;color:#1e293b;font-size:11.8px">#<?= $kmKsId ?> · <?= admEscape((string)($it['Ten_Khach_San'] ?? 'Khách sạn')) ?></div>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--blue"><i class="fa-solid fa-globe"></i> Toàn hệ thống</span>
                            <?php endif; ?>
                            <div style="font-size:11px;color:#64748b;margin-top:3px">
                                <i class="fa-regular fa-calendar"></i>
                                <?= $kmPvn === 'check_in' ? 'Theo ngày nhận phòng' : 'Theo ngày đặt phòng' ?>
                            </div>
                        </td>
                        <td>
                            <div style="display:flex;flex-wrap:wrap;gap:4px;align-items:center">
                                <?php if (empty($linkedCodes)): ?>
                                    <span style="font-size:12px;color:#94a3b8">Chưa gắn mã</span>
                                <?php else: ?>
                                    <?php foreach (array_slice($linkedCodes, 0, 3) as $lc): ?>
                                    <span class="adm-code-pill"><?= admEscape($lc['Code']) ?></span>
                                    <?php endforeach; ?>
                                    <?php if (count($linkedCodes) > 3): ?>
                                    <a href="<?= BASE_URL ?>admin/danh-muc/?tab=ma_giam_gia&km_id=<?= $iid ?>" class="ha-badge ha-badge--blue" style="text-decoration:none">
                                        +<?= count($linkedCodes) - 3 ?> mã khác
                                    </a>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-nowrap">
                            <div style="font-weight:700;color:#1e293b"><?= admFormatDateRange($bd, $kt) ?></div>
                            <div style="margin-top:3px">
                                <?php if ($effectiveState === 'active'): ?>
                                    <span class="ha-badge ha-badge--blue" style="font-size:10.5px;padding:1.5px 7px">Đang áp dụng</span>
                                <?php elseif ($effectiveState === 'upcoming'): ?>
                                    <span class="ha-badge ha-badge--cyan" style="font-size:10.5px;padding:1.5px 7px">Sắp diễn ra</span>
                                <?php elseif ($effectiveState === 'expired'): ?>
                                    <span class="ha-badge ha-badge--red" style="font-size:10.5px;padding:1.5px 7px">Đã hết hạn</span>
                                <?php else: ?>
                                    <span class="ha-badge ha-badge--slate" style="font-size:10.5px;padding:1.5px 7px">Chưa bật</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('promo', $effectiveState) ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="ha-btn ha-btn--outline ha-btn--sm"
                                        data-cat-action="edit"
                                        data-cat-payload="<?= htmlspecialchars(json_encode($payloadKm, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen"></i> Sửa
                                </button>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <a href="<?= BASE_URL ?>admin/danh-muc/?tab=ma_giam_gia&amp;km_id=<?= $iid ?>" class="adm-action-menu-item" role="menuitem">
                                            <i class="fa-solid fa-ticket"></i> Xem mã giảm giá
                                        </a>
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=khuyen_mai" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="khuyen_mai">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <input type="hidden" name="new_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem">
                                                <i class="fa-solid <?= $isAct ? 'fa-pause' : 'fa-play' ?>"></i> <?= $isAct ? 'Tạm tắt chương trình' : 'Kích hoạt chương trình' ?>
                                            </button>
                                        </form>
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=khuyen_mai" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="khuyen_mai">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem"
                                                    data-adm-confirm="Bạn chắc chắn muốn xóa chương trình khuyến mãi #<?= $iid ?>? Thao tác sẽ bị chặn nếu vẫn còn mã giảm giá tham chiếu."
                                                    data-adm-confirm-title="Xóa chương trình khuyến mãi"
                                                    data-adm-confirm-tone="danger">
                                                <i class="fa-solid fa-trash"></i> Xóa chương trình
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <?php elseif ($tab === 'ma_giam_gia'):
                            $kmEnd  = (string)($it['Ngay_Ket_Thuc'] ?? '');
                            $kmStart = (string)($it['Ngay_Bat_Dau'] ?? '');
                            $soLg   = $it['So_Luong'] !== null ? (int)$it['So_Luong'] : null;
                            $daDung = (int)($it['So_Lan_Da_Dung'] ?? 0);
                            $isExp  = ($kmEnd !== '' && $kmEnd < $todayYmd);
                            $isUpc  = ($kmStart !== '' && $kmStart > $todayYmd);
                            $isExh  = ($soLg !== null && $soLg > 0 && $daDung >= $soLg);
                            $effCouponState = !$isAct ? 'inactive' : ($isExp ? 'expired' : ($isExh ? 'exhausted' : ($isUpc ? 'upcoming' : 'active')));
                            $pctUsed = ($soLg !== null && $soLg > 0) ? min(100, (int)round(($daDung / $soLg) * 100)) : 0;
                            $usageRows = $couponUsageMap[$iid] ?? [];
                            $payloadMgg = [
                                'id'   => $iid,
                                'code' => (string)$it['Code'],
                                'km'   => (int)($it['Ma_Khuyen_Mai'] ?? 0),
                                'ks'   => (int)($it['Ma_Khach_San'] ?? 0),
                                'loai' => (string)$it['Loai_Giam'],
                                'gt'   => (float)$it['Gia_Tri_Giam'],
                                'dmin' => (float)($it['Gia_Tri_Don_Toi_Thieu'] ?? 0),
                                'sl'   => $soLg !== null ? (string)$soLg : '',
                                'tt'   => (string)$it['Trang_Thai'],
                                'auto' => ((int)($it['Tu_Dong_Ap_Dung'] ?? 0) === 1) ? 1 : 0,
                                'pv'   => (string)($it['Pham_Vi_Ap_Dung'] ?? 'booking_date'),
                            ];
                            $usagePayload = [
                                'id'   => $iid,
                                'code' => (string)$it['Code'],
                                'used' => $daDung,
                                'limit' => $soLg,
                                'rows' => array_map(static function (array $u): array {
                                    $stMeta = admGetStatusMeta('booking', (string)($u['Trang_Thai_Dat_Phong'] ?? ''));
                                    return [
                                        'booking_id'   => (int)$u['Ma_Dat_Phong'],
                                        'booking_code' => (string)($u['Ma_Don_Dat_Phong'] ?? ('#' . $u['Ma_Dat_Phong'])),
                                        'guest'        => (string)($u['Ten_Nguoi_Lien_He'] ?? 'Khách hàng'),
                                        'hotel'        => (string)($u['Ten_Khach_San'] ?? '—'),
                                        'discount'     => admFormatMoney((float)($u['So_Tien_Giam'] ?? 0)),
                                        'total'        => admFormatMoney((float)($u['Tong_Tien'] ?? 0)),
                                        'status'       => (string)($stMeta['label'] ?? 'Đã ghi nhận'),
                                        'created_at'   => admFormatDateTime((string)($u['Ngay_Tao'] ?? '')),
                                    ];
                                }, $usageRows),
                            ];
                        ?>
                        <td>
                            <div style="display:flex;flex-wrap:wrap;gap:4px;align-items:center">
                                <span class="adm-code-pill"><?= admEscape($it['Code']) ?></span>
                                <?php if ((int)($it['Tu_Dong_Ap_Dung'] ?? 0) === 1): ?>
                                    <span class="ha-badge ha-badge--purple" style="font-size:10px;padding:1px 6px"><i class="fa-solid fa-bolt"></i> Tự động</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:11.2px;color:#64748b;margin-top:2px">
                                <?= !empty($it['Ten_Khuyen_Mai']) ? admEscape($it['Ten_Khuyen_Mai']) : 'Độc lập (không gắn CT)' ?>
                                · <?= ((string)($it['Pham_Vi_Ap_Dung'] ?? 'booking_date') === 'check_in') ? 'Theo ngày nhận phòng' : 'Theo ngày đặt' ?>
                            </div>
                        </td>
                        <td class="adm-money">
                            <?php if ($it['Loai_Giam'] === 'phan_tram'): ?>
                                <strong style="color:#d97706"><?= rtrim(rtrim(number_format((float)$it['Gia_Tri_Giam'], 2, '.', ''), '0'), '.') ?>%</strong>
                            <?php else: ?>
                                <strong style="color:#059669"><?= admFormatMoney((float)$it['Gia_Tri_Giam']) ?></strong>
                            <?php endif; ?>
                        </td>
                        <td class="adm-money">
                            <?= (float)($it['Gia_Tri_Don_Toi_Thieu'] ?? 0) > 0 ? admFormatMoney((float)$it['Gia_Tri_Don_Toi_Thieu']) : '<span style="color:#94a3b8">Không yêu cầu</span>' ?>
                        </td>
                        <td>
                            <?php if (empty($it['Ma_Khach_San'])): ?>
                                <span class="ha-badge ha-badge--blue"><i class="fa-solid fa-globe"></i> Toàn hệ thống</span>
                            <?php else: ?>
                                <div style="font-weight:700;color:#1e293b;font-size:11.6px">
                                    #<?= (int)$it['Ma_Khach_San'] ?> · <?= admEscape((string)($it['Ten_Khach_San'] ?? 'Khách sạn')) ?>
                                </div>
                                <?php if ((int)($it['KS_An_Danh_Muc'] ?? 0) === 1 || (string)($it['KS_Trang_Thai'] ?? '') !== 'active'): ?>
                                <span class="ha-badge ha-badge--slate" style="margin-top:2px;font-size:10px">KS mẫu / ẩn danh mục</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap" style="font-size:11.5px;color:#334155">
                            <?= ($kmStart !== '' || $kmEnd !== '') ? admFormatDateRange($kmStart, $kmEnd) : '<span style="color:#94a3b8">Không giới hạn</span>' ?>
                        </td>
                        <td class="adm-nowrap">
                            <div style="font-weight:700;font-size:11.6px;color:#0f172a">
                                <?= $daDung ?> / <?= $soLg !== null ? $soLg : '∞' ?>
                            </div>
                            <?php if ($soLg !== null && $soLg > 0): ?>
                            <div class="adm-progress-track" style="width:68px;height:5px;margin-top:3px">
                                <div class="adm-progress-fill" style="width:<?= $pctUsed ?>%"></div>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('promo', $effCouponState) ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="ha-btn ha-btn--outline ha-btn--sm"
                                        data-cat-action="edit"
                                        data-cat-payload="<?= htmlspecialchars(json_encode($payloadMgg, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen"></i> Sửa
                                </button>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <button type="button" class="adm-action-menu-item" role="menuitem"
                                                data-cat-action="usage"
                                                data-cat-payload="<?= htmlspecialchars(json_encode($usagePayload, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-clock-rotate-left"></i> Lịch sử sử dụng
                                        </button>
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=ma_giam_gia" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="ma_giam_gia">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <input type="hidden" name="new_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem">
                                                <i class="fa-solid <?= $isAct ? 'fa-pause' : 'fa-play' ?>"></i> <?= $isAct ? 'Tạm tắt mã' : 'Kích hoạt mã' ?>
                                            </button>
                                        </form>
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=ma_giam_gia" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="ma_giam_gia">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem"
                                                    data-adm-confirm="Bạn chắc chắn muốn xóa mã giảm giá <?= admEscape($it['Code']) ?>? Hệ thống tự động chặn xóa nếu mã đã có lượt sử dụng."
                                                    data-adm-confirm-title="Xóa mã giảm giá"
                                                    data-adm-confirm-tone="danger">
                                                <i class="fa-solid fa-trash"></i> Xóa mã giảm giá
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <?php elseif ($tab === 'tinh_thanh'):
                            $payloadTt = [
                                'id'   => $iid,
                                'ten'  => (string)$it['Ten_Tinh_Thanh'],
                                'slug' => (string)$it['Slug'],
                                'mota' => (string)($it['Mo_Ta'] ?? ''),
                                'tt'   => (string)$it['Trang_Thai'],
                            ];
                            $loaiDvhcLbl = ($it['Loai_DVHC'] ?? '') === 'thanh_pho_trung_uong' ? 'TP trực thuộc TW' : 'Tỉnh';
                        ?>
                        <td class="adm-nowrap"><span style="color:#64748b;font-weight:700">#<?= $iid ?></span></td>
                        <td>
                            <div style="font-weight:800;color:#0f172a">
                                <?= admEscape($it['Ten_Tinh_Thanh']) ?>
                                <span class="adm-code-pill" style="margin-left:6px;font-weight:600"><?= admEscape($it['Slug']) ?></span>
                            </div>
                            <?php if (!empty($it['Mo_Ta'])): ?>
                            <div style="font-size:12px;color:#64748b;margin-top:2px"><?= admEscape($it['Mo_Ta']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($it['Ten_DVHC'])): ?>
                                <span class="ha-badge ha-badge--cyan"><?= admEscape($it['Ten_DVHC']) ?></span>
                                <span style="font-size:11.5px;color:#64748b;margin-left:4px"><?= admEscape($loaiDvhcLbl) ?></span>
                            <?php else: ?>
                                <span style="font-size:12px;color:#94a3b8">Chưa ánh xạ</span>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap">
                            <strong><?= (int)$it['So_Tham_Chieu'] ?></strong> KS
                            <span style="font-size:11.5px;color:#64748b">(<?= (int)($it['So_KS_Cong_Khai'] ?? 0) ?> công khai)</span>
                        </td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('service', $isAct ? 'active' : 'inactive') ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="ha-btn ha-btn--outline ha-btn--sm"
                                        data-cat-action="edit"
                                        data-cat-payload="<?= htmlspecialchars(json_encode($payloadTt, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen"></i> Sửa
                                </button>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=tinh_thanh" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="tinh_thanh">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <input type="hidden" name="new_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem">
                                                <i class="fa-solid <?= $isAct ? 'fa-pause' : 'fa-play' ?>"></i> <?= $isAct ? 'Tạm tắt' : 'Bật hoạt động' ?>
                                            </button>
                                        </form>
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=tinh_thanh" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="tinh_thanh">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem"
                                                    data-adm-confirm="Bạn chắc chắn muốn xóa tỉnh/thành <?= admEscape($it['Ten_Tinh_Thanh']) ?>? Hệ thống chặn xóa nếu đang có khách sạn tham chiếu."
                                                    data-adm-confirm-title="Xóa tỉnh / thành phố"
                                                    data-adm-confirm-tone="danger">
                                                <i class="fa-solid fa-trash"></i> Xóa tỉnh/thành
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <?php else: // tien_nghi
                            $payloadTn = [
                                'id'   => $iid,
                                'ten'  => (string)$it['Ten_Tien_Nghi'],
                                'loai' => (string)$it['Loai_Tien_Nghi'],
                                'icon' => (string)($it['Icon'] ?? 'fa-solid fa-check'),
                                'tt'   => (string)$it['Trang_Thai'],
                            ];
                            $isHotelAmen = ($it['Loai_Tien_Nghi'] ?? 'hotel') === 'hotel';
                        ?>
                        <td class="adm-nowrap"><span style="color:#64748b;font-weight:700">#<?= $iid ?></span></td>
                        <td>
                            <div style="display:flex;align-items:center;gap:9px">
                                <span style="width:30px;height:30px;border-radius:8px;background:#eff6ff;color:#2563eb;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">
                                    <i class="<?= admEscape((string)($it['Icon'] ?: 'fa-solid fa-check')) ?>"></i>
                                </span>
                                <strong><?= admEscape($it['Ten_Tien_Nghi']) ?></strong>
                            </div>
                        </td>
                        <td class="adm-nowrap">
                            <span class="ha-badge <?= $isHotelAmen ? 'ha-badge--blue' : 'ha-badge--purple' ?>">
                                <?= $isHotelAmen ? 'Khách sạn' : 'Hạng phòng' ?>
                            </span>
                        </td>
                        <td class="adm-nowrap" style="font-size:12px;color:#334155">
                            <strong><?= (int)$it['So_Tham_Chieu'] ?></strong> lượt
                            <span style="color:#64748b">(<?= (int)$it['Ref_KS'] ?> KS · <?= (int)$it['Ref_LP'] ?> phòng · <?= (int)$it['Ref_DV'] ?> DV)</span>
                        </td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('service', $isAct ? 'active' : 'inactive') ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="ha-btn ha-btn--outline ha-btn--sm"
                                        data-cat-action="edit"
                                        data-cat-payload="<?= htmlspecialchars(json_encode($payloadTn, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen"></i> Sửa
                                </button>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=tien_nghi" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="tien_nghi">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <input type="hidden" name="new_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem">
                                                <i class="fa-solid <?= $isAct ? 'fa-pause' : 'fa-play' ?>"></i> <?= $isAct ? 'Tạm tắt' : 'Bật hoạt động' ?>
                                            </button>
                                        </form>
                                        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=tien_nghi" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                            <input type="hidden" name="tab" value="tien_nghi">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="item_id" value="<?= $iid ?>">
                                            <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem"
                                                    data-adm-confirm="Bạn chắc chắn muốn xóa tiện nghi <?= admEscape($it['Ten_Tien_Nghi']) ?>? Hệ thống chặn xóa nếu đang được tham chiếu."
                                                    data-adm-confirm-title="Xóa tiện nghi"
                                                    data-adm-confirm-tone="danger">
                                                <i class="fa-solid fa-trash"></i> Xóa tiện nghi
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $pgFrom = $totalRows > 0 ? ($offset + 1) : 0;
        $pgTo   = min($totalRows, $offset + count($items));
        $pgParams = array_filter([
            'tab'        => $tab,
            'keyword'    => $keyword,
            'status'     => $status,
            'loai'       => $loaiFilter,
            'time_state' => $timeFilter,
            'scope'      => $scopeFilter,
            'km_id'      => $kmFilter > 0 ? $kmFilter : '',
            'dvhc_id'    => $dvhcFilter > 0 ? $dvhcFilter : '',
        ], static fn($v) => $v !== '' && $v !== 0);
        $pgBuildUrl = static function (int $p) use ($pgParams): string {
            $q = $pgParams;
            $q['page'] = $p;
            return BASE_URL . 'admin/danh-muc/?' . http_build_query($q);
        };
        ?>
        <div class="ha-pagination">
            <div>Hiển thị <strong><?= number_format($pgFrom) ?>–<?= number_format($pgTo) ?></strong> / <strong><?= number_format($totalRows) ?></strong> bản ghi &bull; Trang <strong><?= $page ?></strong> / <strong><?= $totalPages ?></strong></div>
            <?php if ($totalPages > 1): ?>
            <div class="ha-page-links">
                <?php if ($page > 1): ?>
                <a class="ha-page-link" href="<?= admEscape($pgBuildUrl($page - 1)) ?>" aria-label="Trang trước"><i class="fa-solid fa-chevron-left"></i></a>
                <?php endif; ?>
                <?php
                $pgStart = max(1, $page - 2);
                $pgEnd   = min($totalPages, $page + 2);
                if ($pgStart > 1): ?>
                <a class="ha-page-link" href="<?= admEscape($pgBuildUrl(1)) ?>">1</a>
                <?php if ($pgStart > 2): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <?php endif;
                for ($i = $pgStart; $i <= $pgEnd; $i++): ?>
                <a class="ha-page-link<?= $i === $page ? ' is-active' : '' ?>" href="<?= admEscape($pgBuildUrl($i)) ?>"><?= $i ?></a>
                <?php endfor;
                if ($pgEnd < $totalPages): ?>
                <?php if ($pgEnd < $totalPages - 1): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <a class="ha-page-link" href="<?= admEscape($pgBuildUrl($totalPages)) ?>"><?= $totalPages ?></a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                <a class="ha-page-link" href="<?= admEscape($pgBuildUrl($page + 1)) ?>" aria-label="Trang sau"><i class="fa-solid fa-chevron-right"></i></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Create / Edit Modal -->
<div class="ha-modal-backdrop" id="catFormModal" role="dialog" aria-modal="true" aria-labelledby="catModalTitle">
    <div class="ha-modal" style="max-width:640px">
        <div class="ha-modal-head">
            <h3 class="ha-modal-title" id="catModalTitle"><?= admEscape($curMeta['add_label']) ?></h3>
            <button type="button" class="adm-icon-btn" data-adm-modal-close="catFormModal" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/danh-muc/?tab=<?= admEscape($tab) ?>" id="catModalForm">
            <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                <input type="hidden" name="tab" value="<?= admEscape($tab) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="item_id" id="fItemId" value="0">

                <?php if ($tab === 'khuyen_mai'): ?>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="fKmTen">Tên chương trình khuyến mãi *</label>
                    <input id="fKmTen" type="text" name="ten_khuyen_mai" required maxlength="200" class="ha-input" placeholder="VD: Ưu đãi nghỉ dưỡng mùa hè 2027">
                </div>
                <div>
                    <label class="ha-label" for="fKmBd">Ngày bắt đầu *</label>
                    <input id="fKmBd" type="date" name="ngay_bat_dau" required value="<?= admEscape($todayYmd) ?>" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="fKmKt">Ngày kết thúc *</label>
                    <input id="fKmKt" type="date" name="ngay_ket_thuc" required value="<?= admEscape(date('Y-m-d', strtotime('+30 days'))) ?>" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="fKmPv">Phạm vi áp dụng *</label>
                    <select id="fKmPv" name="pham_vi_ap_dung" class="ha-select">
                        <option value="toan_he_thong">Toàn hệ thống (mọi khách sạn)</option>
                        <option value="khach_san">Gắn với khách sạn cụ thể</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="fKmPvn">Áp dụng thời hạn theo *</label>
                    <select id="fKmPvn" name="pham_vi_ngay" class="ha-select">
                        <option value="booking_date">Ngày đặt phòng</option>
                        <option value="check_in">Ngày nhận phòng</option>
                    </select>
                </div>
                <div id="fKmKsWrap" style="grid-column:1 / -1;display:none">
                    <label class="ha-label" for="fKmKs">Chọn khách sạn áp dụng</label>
                    <select id="fKmKs" name="ma_khach_san" class="ha-select">
                        <option value="0">-- Chọn khách sạn --</option>
                        <?php foreach ($hotelsList as $hlKm): ?>
                        <option value="<?= (int)$hlKm['Ma_Khach_San'] ?>">#<?= (int)$hlKm['Ma_Khach_San'] ?> · <?= admEscape($hlKm['Ten_Khach_San']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="fKmLgg">Loại giảm giá</label>
                    <select id="fKmLgg" name="loai_giam_gia" class="ha-select">
                        <option value="percent">Phần trăm (%)</option>
                        <option value="fixed">Số tiền cố định (₫)</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="fKmGtg">Giá trị giảm (% hoặc ₫)</label>
                    <input id="fKmGtg" type="number" step="0.01" min="0" name="gia_tri_giam" value="0" class="ha-input" placeholder="VD: 10 hoặc 200000">
                </div>
                <div>
                    <label class="ha-label" for="fKmDmin">Giá trị đơn tối thiểu (₫)</label>
                    <input id="fKmDmin" type="number" step="1000" min="0" name="gia_tri_don_toi_thieu" value="0" class="ha-input">
                </div>
                <div style="display:flex;align-items:flex-end;padding-bottom:6px">
                    <label style="display:inline-flex;align-items:center;gap:7px;font-size:12.6px;font-weight:700;color:#4c1d95;cursor:pointer">
                        <input id="fKmAuto" type="checkbox" name="tu_dong_ap_dung" value="1">
                        <span>Tự động áp dụng khi đặt phòng</span>
                    </label>
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="fKmMoTa">Mô tả chi tiết</label>
                    <textarea id="fKmMoTa" name="mo_ta" rows="2" class="ha-textarea" placeholder="Điều kiện áp dụng, khu vực hoặc ghi chú chương trình..."></textarea>
                </div>

                <?php elseif ($tab === 'ma_giam_gia'): ?>
                <div>
                    <label class="ha-label" for="fMggCode">Mã giảm giá (Code) *</label>
                    <input id="fMggCode" type="text" name="code" required maxlength="50" pattern="[A-Za-z0-9_-]{3,50}" class="ha-input" placeholder="VD: SUMMER2027" style="text-transform:uppercase">
                </div>
                <div>
                    <label class="ha-label" for="fMggKm">Chương trình khuyến mãi</label>
                    <select id="fMggKm" name="ma_khuyen_mai" class="ha-select">
                        <option value="0">Độc lập (không gắn chương trình)</option>
                        <?php foreach ($kmList as $km): ?>
                        <option value="<?= (int)$km['Ma_Khuyen_Mai'] ?>">
                            #<?= (int)$km['Ma_Khuyen_Mai'] ?> · <?= admEscape($km['Ten_Khuyen_Mai']) ?> (đến <?= admFormatDate($km['Ngay_Ket_Thuc']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="fMggKs">Phạm vi áp dụng (Khách sạn)</label>
                    <select id="fMggKs" name="ma_khach_san" class="ha-select">
                        <option value="0">Toàn hệ thống (áp dụng mọi khách sạn)</option>
                        <?php
                        $pubOpts = []; $otherOpts = [];
                        foreach ($hotelsList as $hl) {
                            if ((string)$hl['Trang_Thai'] === 'active' && (int)$hl['An_Danh_Muc_Chinh'] === 0) {
                                $pubOpts[] = $hl;
                            } else {
                                $otherOpts[] = $hl;
                            }
                        }
                        if (!empty($pubOpts)):
                        ?>
                        <optgroup label="Khách sạn đang mở bán công khai">
                            <?php foreach ($pubOpts as $hl): ?>
                            <option value="<?= (int)$hl['Ma_Khach_San'] ?>">#<?= (int)$hl['Ma_Khach_San'] ?> · <?= admEscape($hl['Ten_Khach_San']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                        <?php if (!empty($otherOpts)): ?>
                        <optgroup label="Khách sạn khác / tham khảo / mẫu ẩn">
                            <?php foreach ($otherOpts as $hl): ?>
                            <option value="<?= (int)$hl['Ma_Khach_San'] ?>">#<?= (int)$hl['Ma_Khach_San'] ?> · <?= admEscape($hl['Ten_Khach_San']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="fMggLoai">Loại giảm *</label>
                    <select id="fMggLoai" name="loai_giam" class="ha-select">
                        <option value="phan_tram">Phần trăm (%)</option>
                        <option value="so_tien">Số tiền cố định (₫)</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="fMggGt">Giá trị giảm *</label>
                    <input id="fMggGt" type="number" step="0.01" min="0.01" name="gia_tri_giam" required class="ha-input" placeholder="VD: 15 hoặc 200000">
                </div>
                <div>
                    <label class="ha-label" for="fMggDmin">Đơn tối thiểu (₫)</label>
                    <input id="fMggDmin" type="number" step="1000" min="0" name="gia_tri_don_toi_thieu" value="0" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="fMggSl">Giới hạn số lượng lượt dùng</label>
                    <input id="fMggSl" type="number" min="1" name="so_luong" class="ha-input" placeholder="Bỏ trống = không giới hạn">
                </div>
                <div>
                    <label class="ha-label" for="fMggPv">Áp dụng thời hạn theo</label>
                    <select id="fMggPv" name="pham_vi_ap_dung" class="ha-select">
                        <option value="booking_date">Ngày đặt phòng</option>
                        <option value="check_in">Ngày nhận phòng</option>
                    </select>
                </div>
                <div style="display:flex;align-items:flex-end;padding-bottom:6px">
                    <label style="display:inline-flex;align-items:center;gap:7px;font-size:12.6px;font-weight:700;color:#4c1d95;cursor:pointer">
                        <input id="fMggAuto" type="checkbox" name="tu_dong_ap_dung" value="1">
                        <span>Tự động áp dụng (không cần nhập mã)</span>
                    </label>
                </div>

                <?php elseif ($tab === 'tinh_thanh'): ?>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="fTtTen">Tên tỉnh / thành phố *</label>
                    <input id="fTtTen" type="text" name="ten_tinh_thanh" required maxlength="100" class="ha-input" placeholder="VD: Nha Trang">
                </div>
                <div>
                    <label class="ha-label" for="fTtSlug">Đường dẫn (Slug, tự sinh nếu trống)</label>
                    <input id="fTtSlug" type="text" name="slug" maxlength="150" class="ha-input" placeholder="nha-trang">
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="fTtMoTa">Mô tả ngắn</label>
                    <textarea id="fTtMoTa" name="mo_ta" rows="2" class="ha-textarea" placeholder="Giới thiệu điểm đến..."></textarea>
                </div>

                <?php else: // tien_nghi ?>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="fTnTen">Tên tiện nghi *</label>
                    <input id="fTnTen" type="text" name="ten_tien_nghi" required maxlength="120" class="ha-input" placeholder="VD: Hồ bơi vô cực">
                </div>
                <div>
                    <label class="ha-label" for="fTnLoai">Phân loại tiện nghi *</label>
                    <select id="fTnLoai" name="loai_tien_nghi" class="ha-select">
                        <option value="hotel">Tiện nghi khách sạn</option>
                        <option value="room">Tiện nghi hạng phòng</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="fTnIcon">Biểu tượng (FontAwesome)</label>
                    <input id="fTnIcon" type="text" name="icon" value="fa-solid fa-check" maxlength="100" class="ha-input" placeholder="fa-solid fa-wifi">
                </div>
                <?php endif; ?>

                <div>
                    <label class="ha-label" for="fTrangThai">Trạng thái</label>
                    <select id="fTrangThai" name="trang_thai" class="ha-select">
                        <option value="active">Hoạt động</option>
                        <option value="inactive">Tạm tắt</option>
                    </select>
                </div>
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft" data-adm-modal-close="catFormModal">Hủy</button>
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu thay đổi</button>
            </div>
        </form>
    </div>
</div>

<?php if ($tab === 'ma_giam_gia'): ?>
<!-- Coupon Usage History Modal (Hình 5.32: Xem lịch sử sử dụng mã giảm giá) -->
<div class="ha-modal-backdrop" id="catUsageModal" role="dialog" aria-modal="true" aria-labelledby="catUsageTitle">
    <div class="ha-modal" style="max-width:720px">
        <div class="ha-modal-head">
            <h3 class="ha-modal-title" id="catUsageTitle">Lịch sử sử dụng mã giảm giá</h3>
            <button type="button" class="adm-icon-btn" data-adm-modal-close="catUsageModal" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="ha-modal-body" id="catUsageBody"></div>
        <div class="ha-modal-foot">
            <button type="button" class="ha-btn ha-btn--primary" data-adm-modal-close="catUsageModal">Đóng</button>
        </div>
    </div>
</div>
<?php endif; ?>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var currentTab = <?= json_encode($tab) ?>;
    var addTitle   = <?= json_encode($curMeta['add_label'], JSON_UNESCAPED_UNICODE) ?>;
    var tabLabel   = <?= json_encode($curMeta['label'], JSON_UNESCAPED_UNICODE) ?>;

    function setVal(id, val) {
        var el = document.getElementById(id);
        if (el) el.value = (val === null || val === undefined) ? '' : String(val);
    }

    window.catOpenCreateModal = function () {
        var form = document.getElementById('catModalForm');
        if (form) form.reset();
        setVal('fItemId', '0');
        setVal('fTrangThai', 'active');
        if (currentTab === 'khuyen_mai') {
            setVal('fKmPv', 'toan_he_thong');
            setVal('fKmPvn', 'booking_date');
            setVal('fKmKs', '0');
            setVal('fKmLgg', 'percent');
            setVal('fKmGtg', '0');
            setVal('fKmDmin', '0');
            var cbKmA = document.getElementById('fKmAuto');
            if (cbKmA) cbKmA.checked = false;
            var wrapKs = document.getElementById('fKmKsWrap');
            if (wrapKs) wrapKs.style.display = 'none';
        }
        if (currentTab === 'tien_nghi') setVal('fTnIcon', 'fa-solid fa-check');
        if (currentTab === 'ma_giam_gia') {
            setVal('fMggKm', '0');
            setVal('fMggKs', '0');
            setVal('fMggDmin', '0');
            setVal('fMggPv', 'booking_date');
            var cbMggA = document.getElementById('fMggAuto');
            if (cbMggA) cbMggA.checked = false;
        }
        var titleEl = document.getElementById('catModalTitle');
        if (titleEl) titleEl.textContent = addTitle;
        if (window.admOpenModal) window.admOpenModal('catFormModal');
    };

    window.catOpenEditModal = function (d) {
        if (!d) return;
        setVal('fItemId', d.id || 0);
        setVal('fTrangThai', d.tt || 'active');
        if (currentTab === 'khuyen_mai') {
            setVal('fKmTen', d.ten);
            setVal('fKmBd', d.bd);
            setVal('fKmKt', d.kt);
            setVal('fKmMoTa', d.mota);
            setVal('fKmPv', d.pv || 'toan_he_thong');
            setVal('fKmPvn', d.pvn || 'booking_date');
            setVal('fKmKs', d.ks || 0);
            setVal('fKmLgg', d.lgg || 'percent');
            setVal('fKmGtg', d.gtg !== undefined ? d.gtg : 0);
            setVal('fKmDmin', d.dmin !== undefined ? d.dmin : 0);
            var cbKmA = document.getElementById('fKmAuto');
            if (cbKmA) cbKmA.checked = Number(d.auto || 0) === 1;
            var wrapKs = document.getElementById('fKmKsWrap');
            if (wrapKs) wrapKs.style.display = ((d.pv || 'toan_he_thong') === 'khach_san') ? 'block' : 'none';
        } else if (currentTab === 'ma_giam_gia') {
            setVal('fMggCode', d.code);
            setVal('fMggKm', d.km || 0);
            setVal('fMggKs', d.ks || 0);
            setVal('fMggLoai', d.loai || 'phan_tram');
            setVal('fMggGt', d.gt);
            setVal('fMggDmin', d.dmin || 0);
            setVal('fMggSl', d.sl);
            setVal('fMggPv', d.pv || 'booking_date');
            var cbMggA = document.getElementById('fMggAuto');
            if (cbMggA) cbMggA.checked = Number(d.auto || 0) === 1;
        } else if (currentTab === 'tinh_thanh') {
            setVal('fTtTen', d.ten);
            setVal('fTtSlug', d.slug);
            setVal('fTtMoTa', d.mota);
        } else {
            setVal('fTnTen', d.ten);
            setVal('fTnLoai', d.loai || 'hotel');
            setVal('fTnIcon', d.icon || 'fa-solid fa-check');
        }
        var titleEl = document.getElementById('catModalTitle');
        if (titleEl) titleEl.textContent = 'Chỉnh sửa ' + tabLabel + ' #' + (d.id || '');
        if (window.admOpenModal) window.admOpenModal('catFormModal');
    };

    function escHtml(s) {
        return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    window.catOpenUsageModal = function (data) {
        var titleEl = document.getElementById('catUsageTitle');
        var bodyEl  = document.getElementById('catUsageBody');
        if (!bodyEl || !data) return;
        if (titleEl) {
            titleEl.textContent = 'Lịch sử sử dụng mã ' + (data.code || '') + ' (' + (data.used || 0) + (data.limit ? (' / ' + data.limit) : ' lượt') + ')';
        }
        var rows = Array.isArray(data.rows) ? data.rows : [];
        if (rows.length === 0) {
            bodyEl.innerHTML = '<div class="ha-empty" style="padding:24px 12px">'
                + '<i class="fa-solid fa-ticket" style="font-size:28px;color:#94a3b8;margin-bottom:8px"></i>'
                + '<div class="adm-empty-title">Chưa có đơn đặt phòng nào sử dụng mã ' + escHtml(data.code) + '</div>'
                + '<p class="adm-empty-desc">Khi khách hàng áp dụng mã này lúc đặt phòng, lịch sử chi tiết đơn hàng và mức giảm sẽ tự động hiển thị tại đây.</p>'
                + '</div>';
        } else {
            var html = '<div class="adm-table-wrap"><table class="adm-table adm-table--dense"><thead><tr>'
                + '<th>Mã đơn</th><th>Khách hàng</th><th>Khách sạn</th><th style="text-align:right">Giảm giá</th><th>Trạng thái</th><th>Thời gian</th>'
                + '</tr></thead><tbody>';
            rows.forEach(function (r) {
                html += '<tr>'
                    + '<td><span class="adm-code-pill">' + escHtml(r.booking_code) + '</span></td>'
                    + '<td>' + escHtml(r.guest) + '</td>'
                    + '<td>' + escHtml(r.hotel) + '</td>'
                    + '<td class="adm-money"><strong style="color:#059669">' + escHtml(r.discount) + '</strong></td>'
                    + '<td>' + escHtml(r.status) + '</td>'
                    + '<td class="adm-nowrap">' + escHtml(r.created_at) + '</td>'
                    + '</tr>';
            });
            html += '</tbody></table></div>';
            bodyEl.innerHTML = html;
        }
        if (window.admOpenModal) window.admOpenModal('catUsageModal');
    };

    document.addEventListener('DOMContentLoaded', function () {
        var fKmPv = document.getElementById('fKmPv');
        if (fKmPv) {
            fKmPv.addEventListener('change', function () {
                var w = document.getElementById('fKmKsWrap');
                if (w) w.style.display = (fKmPv.value === 'khach_san') ? 'block' : 'none';
            });
        }
        document.addEventListener('click', function (ev) {
            var btn = ev.target && ev.target.closest ? ev.target.closest('[data-cat-action]') : null;
            if (!btn) return;
            var act = btn.getAttribute('data-cat-action');
            if (act === 'create') {
                window.catOpenCreateModal();
                return;
            }
            var raw = btn.getAttribute('data-cat-payload') || '';
            if (!raw) return;
            try {
                var data = JSON.parse(raw);
                if (act === 'edit') window.catOpenEditModal(data);
                else if (act === 'usage') window.catOpenUsageModal(data);
            } catch (err) {}
        });
    });

    <?php if ($editItem): ?>
    document.addEventListener('DOMContentLoaded', function () {
        <?php
        if ($tab === 'khuyen_mai') {
            $autoEdit = [
                'id'   => $editId,
                'ten'  => (string)$editItem['Ten_Khuyen_Mai'],
                'bd'   => (string)$editItem['Ngay_Bat_Dau'],
                'kt'   => (string)$editItem['Ngay_Ket_Thuc'],
                'mota' => (string)($editItem['Mo_Ta'] ?? ''),
                'tt'   => (string)$editItem['Trang_Thai'],
                'pv'   => (string)($editItem['Pham_Vi_Ap_Dung'] ?? 'toan_he_thong'),
                'pvn'  => (string)($editItem['Pham_Vi_Ngay'] ?? 'booking_date'),
                'ks'   => (int)($editItem['Ma_Khach_San'] ?? 0),
                'lgg'  => (string)($editItem['Loai_Giam_Gia'] ?? 'percent'),
                'gtg'  => (float)($editItem['Gia_Tri_Giam'] ?? 0),
                'dmin' => (float)($editItem['Gia_Tri_Don_Toi_Thieu'] ?? 0),
                'auto' => ((int)($editItem['Tu_Dong_Ap_Dung'] ?? 0) === 1) ? 1 : 0,
            ];
        } elseif ($tab === 'ma_giam_gia') {
            $autoEdit = [
                'id'   => $editId,
                'code' => (string)$editItem['Code'],
                'km'   => (int)($editItem['Ma_Khuyen_Mai'] ?? 0),
                'ks'   => (int)($editItem['Ma_Khach_San'] ?? 0),
                'loai' => (string)$editItem['Loai_Giam'],
                'gt'   => (float)$editItem['Gia_Tri_Giam'],
                'dmin' => (float)($editItem['Gia_Tri_Don_Toi_Thieu'] ?? 0),
                'sl'   => $editItem['So_Luong'] !== null ? (string)(int)$editItem['So_Luong'] : '',
                'tt'   => (string)$editItem['Trang_Thai'],
                'auto' => ((int)($editItem['Tu_Dong_Ap_Dung'] ?? 0) === 1) ? 1 : 0,
                'pv'   => (string)($editItem['Pham_Vi_Ap_Dung'] ?? 'booking_date'),
            ];
        } elseif ($tab === 'tinh_thanh') {
            $autoEdit = ['id' => $editId, 'ten' => (string)$editItem['Ten_Tinh_Thanh'], 'slug' => (string)$editItem['Slug'], 'mota' => (string)($editItem['Mo_Ta'] ?? ''), 'tt' => (string)$editItem['Trang_Thai']];
        } else {
            $autoEdit = ['id' => $editId, 'ten' => (string)$editItem['Ten_Tien_Nghi'], 'loai' => (string)$editItem['Loai_Tien_Nghi'], 'icon' => (string)($editItem['Icon'] ?? 'fa-solid fa-check'), 'tt' => (string)$editItem['Trang_Thai']];
        }
        ?>
        window.catOpenEditModal(<?= json_encode($autoEdit, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>);
    });
    <?php endif; ?>
})();
</script>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
