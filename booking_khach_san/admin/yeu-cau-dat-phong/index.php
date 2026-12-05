<?php
/**
 * admin/yeu-cau-dat-phong/index.php
 * [BC159] Quản lý yêu cầu đặt phòng & tư vấn khách sạn tham khảo (Admin v2).
 * - admin / operator: xem & xử lý toàn bộ.
 * - hotel_admin: chỉ yêu cầu thuộc khách sạn mình quản lý (chặn HTTP 403 nếu vượt phạm vi).
 * - customer / guest: bị chặn. Không thu tiền, không tạo đơn, không trừ tồn kho.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/booking-request-functions.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

if (!isLoggedIn()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || isApiOrJsonRequest()) {
        http_response_code(401);
        echo 'Vui lòng đăng nhập.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$userId    = currentUserId();
$userRole  = currentUserRole();
$isOps     = canAccessOperations();
$isPartner = isHotelAdmin();
if (!$isOps && !$isPartner) {
    renderBookingOne403Page('Bạn không có quyền truy cập trang yêu cầu đặt phòng.');
}

$db = (new Database())->getConnection();
$partnerHotels = [];
$activeScopeHid = 0;
if ($isOps) {
    $allowedIds = null; // toàn bộ
} else {
    $partnerHotels = getManageableHotelsForPartner($db, $userId, $userRole);
    $allowedIds    = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $partnerHotels);

    // [BC159 / SEC-04] Chặn chặt tham số hotel_id / switch_hotel_id vượt phạm vi được phân công
    $reqScopeHid = isset($_GET['switch_hotel_id'])
        ? (int)$_GET['switch_hotel_id']
        : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : null);
    if ($reqScopeHid !== null && $reqScopeHid > 0 && !in_array($reqScopeHid, $allowedIds, true)) {
        renderBookingOne403Page(
            'Bạn không có quyền truy cập yêu cầu đặt phòng của khách sạn #' . $reqScopeHid . ' (ngoài phạm vi được phân công).',
            BASE_URL . 'admin/yeu-cau-dat-phong/',
            'Quay về Yêu cầu đặt phòng'
        );
    }
    $activeScopeHid = resolvePartnerActiveHotelScope($partnerHotels);
}

$flash    = '';
$flashErr = '';
if (!empty($_SESSION['admin_service_flash'])) {
    $flash = (string)$_SESSION['admin_service_flash'];
    unset($_SESSION['admin_service_flash']);
}
if (!empty($_SESSION['admin_service_flash_err'])) {
    $flashErr = (string)$_SESSION['admin_service_flash_err'];
    unset($_SESSION['admin_service_flash_err']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $flashErr = 'Phiên làm việc không hợp lệ (CSRF).';
    } else {
        if (($_POST['service_action'] ?? '') === 'update') {
            $sid = (int)($_POST['service_id'] ?? 0);
            $sst = (string)($_POST['service_status'] ?? '');
            $allowedSvc = ['cho_xac_nhan', 'da_xac_nhan', 'tu_choi'];
            $chk = $db->prepare('SELECT ycd.Ma_Yeu_Cau_Dich_Vu, y.Ma_Khach_San FROM YEU_CAU_DAT_PHONG_DICHVU ycd JOIN YEU_CAU_DAT_PHONG y ON y.Ma_Yeu_Cau = ycd.Ma_Yeu_Cau WHERE ycd.Ma_Yeu_Cau_Dich_Vu = :s');
            $chk->execute([':s' => $sid]);
            $svc = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$svc) {
                http_response_code(404);
                $flashErr = 'Không tìm thấy yêu cầu dịch vụ đi kèm.';
            } elseif ($allowedIds !== null && !in_array((int)$svc['Ma_Khach_San'], $allowedIds, true)) {
                http_response_code(403);
                $flashErr = 'Bạn không có quyền xử lý dịch vụ của khách sạn ngoài phạm vi được giao.';
            } elseif (!in_array($sst, $allowedSvc, true)) {
                http_response_code(400);
                $flashErr = 'Trạng thái dịch vụ không hợp lệ.';
            } else {
                $db->prepare('UPDATE YEU_CAU_DAT_PHONG_DICHVU SET Trang_Thai = :st, Nguoi_Xu_Ly = :u, Ngay_Xu_Ly = NOW(), Ghi_Chu_Xu_Ly = :g WHERE Ma_Yeu_Cau_Dich_Vu = :s')
                   ->execute([
                       ':st' => $sst,
                       ':u'  => $userId,
                       ':g'  => 'Cập nhật nội bộ (chưa phải xác nhận chính thức từ khách sạn)',
                       ':s'  => $sid,
                   ]);
                $_SESSION['admin_service_flash'] = 'Đã cập nhật trạng thái dịch vụ đi kèm #' . $sid . ' và ghi nhận người xử lý.';
                header('Location: ' . BASE_URL . 'admin/yeu-cau-dat-phong/');
                exit;
            }
        } else {
            $id     = (int)($_POST['id'] ?? 0);
            $newSt  = (string)($_POST['trang_thai'] ?? '');
            $note   = mb_substr(trim((string)($_POST['ghi_chu'] ?? '')), 0, 500, 'UTF-8');
            $nguon  = mb_substr(trim((string)($_POST['nguon_xac_nhan'] ?? '')), 0, 255, 'UTF-8');
            $bangCh = mb_substr(trim((string)($_POST['bang_chung_xac_nhan'] ?? '')), 0, 500, 'UTF-8');
            $allowedTargets = ['dang_lien_he', 'cho_khach_san_xac_nhan', 'da_xac_nhan', 'tu_choi'];
            $row = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Khach_San, Trang_Thai FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau = :id');
            $row->execute([':id' => $id]);
            $req = $row->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                http_response_code(404);
                $flashErr = 'Không tìm thấy yêu cầu.';
            } elseif ($allowedIds !== null && !in_array((int)$req['Ma_Khach_San'], $allowedIds, true)) {
                http_response_code(403);
                $flashErr = 'Bạn không có quyền xử lý yêu cầu của khách sạn này.';
            } elseif (!in_array($newSt, $allowedTargets, true)) {
                http_response_code(400);
                $flashErr = 'Trạng thái không hợp lệ.';
            } elseif (!in_array($req['Trang_Thai'], brOpenStatuses(), true)) {
                http_response_code(409);
                $flashErr = 'Yêu cầu đã ở trạng thái cuối, không thể thay đổi.';
            } elseif ($newSt === 'da_xac_nhan' && ($nguon === '' || $bangCh === '')) {
                http_response_code(400);
                $flashErr = 'Chỉ được chuyển sang "Đã được khách sạn xác nhận" khi nhập đầy đủ Nguồn xác nhận và Bằng chứng xác nhận.';
            } elseif ($newSt === 'tu_choi' && $note === '') {
                http_response_code(400);
                $flashErr = 'Vui lòng nhập lý do khi từ chối yêu cầu.';
            } else {
                $db->beginTransaction();
                try {
                    $lockRow = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Khach_San, Trang_Thai FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau = :id FOR UPDATE');
                    $lockRow->execute([':id' => $id]);
                    $locked = $lockRow->fetch(PDO::FETCH_ASSOC);
                    if (!$locked) {
                        $db->rollBack();
                        http_response_code(404);
                        $flashErr = 'Không tìm thấy yêu cầu.';
                    } elseif ($allowedIds !== null && !in_array((int)$locked['Ma_Khach_San'], $allowedIds, true)) {
                        $db->rollBack();
                        http_response_code(403);
                        $flashErr = 'Bạn không có quyền xử lý yêu cầu của khách sạn này.';
                    } elseif (!in_array($locked['Trang_Thai'], brOpenStatuses(), true)) {
                        $db->rollBack();
                        http_response_code(409);
                        $flashErr = 'Yêu cầu đã ở trạng thái cuối, không thể thay đổi.';
                    } elseif ($locked['Trang_Thai'] === $newSt) {
                        $db->rollBack();
                        http_response_code(409);
                        $flashErr = 'Yêu cầu đã ở trạng thái này rồi.';
                    } else {
                        $up = $db->prepare("UPDATE YEU_CAU_DAT_PHONG SET Trang_Thai = :st, Ghi_Chu_Xu_Ly = :nt, Nguon_Xac_Nhan = COALESCE(NULLIF(:nx,''), Nguon_Xac_Nhan), Bang_Chung_Xac_Nhan = COALESCE(NULLIF(:bc,''), Bang_Chung_Xac_Nhan), Nguoi_Xu_Ly = :u, Ngay_Xu_Ly = NOW() WHERE Ma_Yeu_Cau = :id AND Trang_Thai = :old_st");
                        $up->execute([
                            ':st'     => $newSt,
                            ':nt'     => ($note !== '' ? $note : null),
                            ':nx'     => $nguon,
                            ':bc'     => $bangCh,
                            ':u'      => $userId,
                            ':id'     => $id,
                            ':old_st' => $locked['Trang_Thai'],
                        ]);
                        if ($up->rowCount() !== 1) {
                            $db->rollBack();
                            $flashErr = 'Yêu cầu vừa được cập nhật bởi phiên khác. Vui lòng tải lại trang.';
                        } else {
                            $db->prepare('INSERT INTO LICH_SU_YEU_CAU_DAT_PHONG (Ma_Yeu_Cau, Trang_Thai_Cu, Trang_Thai_Moi, Nguon_Xac_Nhan, Bang_Chung_Xac_Nhan, Ghi_Chu, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien) VALUES (:id, :old, :new, :nx, :bc, :gc, :u, :role)')
                               ->execute([
                                   ':id'   => $id,
                                   ':old'  => $locked['Trang_Thai'],
                                   ':new'  => $newSt,
                                   ':nx'   => ($nguon !== '' ? $nguon : null),
                                   ':bc'   => ($bangCh !== '' ? $bangCh : null),
                                   ':gc'   => ($note !== '' ? $note : null),
                                   ':u'    => $userId,
                                   ':role' => $userRole,
                               ]);
                            $db->commit();
                            $stLabelMap = brStatusMeta();
                            $newLbl = $stLabelMap[$newSt]['label'] ?? 'Đã cập nhật';
                            $flash = 'Đã cập nhật yêu cầu #' . $id . ' sang "' . $newLbl . '" và lưu nhật ký xử lý.';
                        }
                    }
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $flashErr = 'Lỗi khi cập nhật trạng thái yêu cầu.';
                }
            }
        }
    }
}

$filterSt   = trim((string)($_GET['status'] ?? ''));
$searchQ    = trim((string)($_GET['q'] ?? ''));
$dateFrom   = trim((string)($_GET['date_from'] ?? ''));
$dateTo     = trim((string)($_GET['date_to'] ?? ''));
$focusId    = max(0, (int)($_GET['id'] ?? 0));
if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}

$meta = brStatusMeta();
$scopeWhere = [];
if ($allowedIds !== null) {
    if ($activeScopeHid > 0 && in_array($activeScopeHid, $allowedIds, true)) {
        $scopeWhere[] = 'y.Ma_Khach_San = ' . (int)$activeScopeHid;
    } elseif (!$allowedIds) {
        $scopeWhere[] = '1=0';
    } else {
        $scopeWhere[] = 'y.Ma_Khach_San IN (' . implode(',', array_map('intval', $allowedIds)) . ')';
    }
}

// Đếm đầy đủ theo phạm vi (không bị ảnh hưởng bởi bộ lọc trạng thái)
$kpiCounts = array_fill_keys(array_keys($meta), 0);
$scopeTotal = 0;
$cntSql = 'SELECT y.Trang_Thai, COUNT(*) AS cnt FROM YEU_CAU_DAT_PHONG y'
        . ($scopeWhere ? ' WHERE ' . implode(' AND ', $scopeWhere) : '')
        . ' GROUP BY y.Trang_Thai';
foreach ($db->query($cntSql)->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
    $sk = (string)$cRow['Trang_Thai'];
    $cv = (int)$cRow['cnt'];
    $scopeTotal += $cv;
    if (isset($kpiCounts[$sk])) {
        $kpiCounts[$sk] = $cv;
    }
}
$openTotal = (int)($kpiCounts['cho_xu_ly'] ?? 0)
           + (int)($kpiCounts['dang_lien_he'] ?? 0)
           + (int)($kpiCounts['cho_khach_san_xac_nhan'] ?? 0);
$confirmedTotal = (int)($kpiCounts['da_xac_nhan'] ?? 0);
$closedOtherTotal = (int)($kpiCounts['tu_choi'] ?? 0) + (int)($kpiCounts['da_huy'] ?? 0);

$where  = $scopeWhere;
$params = [];
if ($focusId > 0) {
    $where[]       = 'y.Ma_Yeu_Cau = :fid';
    $params[':fid'] = $focusId;
}
if ($filterSt !== '' && isset($meta[$filterSt])) {
    $where[]      = 'y.Trang_Thai = :st';
    $params[':st'] = $filterSt;
}
if ($searchQ !== '') {
    $where[]       = '(y.Ma_Tra_Cuu LIKE :q1 OR k.Ten_Khach_San LIKE :q2 OR y.Ho_Ten_Lien_He LIKE :q3 OR y.Email_Lien_He LIKE :q4 OR y.SDT_Lien_He LIKE :q5)';
    $qVal = '%' . $searchQ . '%';
    $params[':q1'] = $qVal;
    $params[':q2'] = $qVal;
    $params[':q3'] = $qVal;
    $params[':q4'] = $qVal;
    $params[':q5'] = $qVal;
}
if ($dateFrom !== '') {
    $where[]        = 'y.Ngay_Nhan >= :df';
    $params[':df']  = $dateFrom;
}
if ($dateTo !== '') {
    $where[]        = 'y.Ngay_Nhan <= :dt';
    $params[':dt']  = $dateTo;
}

$sql = "SELECT y.*, COALESCE(lp.Ten_Loai_Phong, 'Tư vấn lưu trú cấp khách sạn') AS Ten_Loai_Phong,
               k.Ten_Khach_San, u_proc.Ho_Ten AS Ten_Nguoi_Xu_Ly
        FROM YEU_CAU_DAT_PHONG y
        LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = y.Ma_Loai_Phong
        JOIN KHACHSAN k ON k.Ma_Khach_San = y.Ma_Khach_San
        LEFT JOIN NGUOIDUNG u_proc ON u_proc.Ma_Nguoi_Dung = y.Nguoi_Xu_Ly"
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY FIELD(y.Trang_Thai,'cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan','da_xac_nhan','tu_choi','da_huy'), y.Ngay_Tao DESC LIMIT 200";
$st = $db->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$serviceByReq = [];
$logsByReq    = [];
if ($rows) {
    $reqIds = array_map(static fn($x) => (int)$x['Ma_Yeu_Cau'], $rows);
    $idList = implode(',', $reqIds);
    $qSvc = $db->query("SELECT ycd.Ma_Yeu_Cau, ycd.Ma_Yeu_Cau_Dich_Vu, dv.Ten_Dich_Vu, ycd.Trang_Thai FROM YEU_CAU_DAT_PHONG_DICHVU ycd JOIN DICHVU dv ON dv.Ma_Dich_Vu = ycd.Ma_Dich_Vu WHERE ycd.Ma_Yeu_Cau IN ({$idList})");
    foreach ($qSvc->fetchAll(PDO::FETCH_ASSOC) as $sv) {
        $serviceByReq[(int)$sv['Ma_Yeu_Cau']][] = $sv;
    }
    $qLogs = $db->query("SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien FROM LICH_SU_YEU_CAU_DAT_PHONG l LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Nguoi_Thuc_Hien WHERE l.Ma_Yeu_Cau IN ({$idList}) ORDER BY l.Ngay_Tao ASC");
    foreach ($qLogs->fetchAll(PDO::FETCH_ASSOC) as $lg) {
        $logsByReq[(int)$lg['Ma_Yeu_Cau']][] = $lg;
    }
}

$svcStatusLabelMap = [
    'cho_xac_nhan' => ['Chờ xác nhận', 'ha-badge--amber'],
    'da_xac_nhan'  => ['Đã xác nhận nội bộ', 'ha-badge--green'],
    'tu_choi'      => ['Từ chối dịch vụ', 'ha-badge--red'],
];
$csrf = generateCsrfToken();
$todayYmd = date('Y-m-d');
$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : 'Vận hành';

$pageTitle = 'Yêu cầu đặt phòng – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-paper-plane"></i> ĐIỀU PHỐI TƯ VẤN &amp; ĐẶT PHÒNG</span>
            <h1>Quản lý Yêu cầu Đặt phòng</h1>
            <p>
                Vai trò: <strong><?= e($roleLabel) ?></strong> · Tiếp nhận, liên hệ khách hàng và xác nhận thủ công với khách sạn tham khảo.
                Xác nhận ở đây <strong>không thu tiền trực tuyến</strong> và không tự động trừ tồn kho.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($isOps): ?>
            <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="ha-btn ha-btn--outline">
                <i class="fa-solid fa-headset"></i> Hỗ trợ đơn đặt phòng
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-arrow-left"></i> Về trang tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ KPI TỔNG QUAN YÊU CẦU ═══ -->
    <section class="adm-stat-strip-4">
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#64748b">Tổng yêu cầu trong phạm vi</div>
            <div style="font-size:26px;font-weight:900;color:#0f172a;margin:4px 0"><?= number_format($scopeTotal) ?></div>
            <div style="font-size:12px;color:#64748b">Hiển thị theo lọc: <?= number_format(count($rows)) ?></div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#c2410c">Đang mở cần xử lý</div>
            <div style="font-size:26px;font-weight:900;color:#ea580c;margin:4px 0"><?= number_format($openTotal) ?></div>
            <div style="font-size:12px;color:#64748b">Chờ xử lý: <?= (int)$kpiCounts['cho_xu_ly'] ?> · Đang liên hệ: <?= (int)$kpiCounts['dang_lien_he'] ?></div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#15803d">Đã được KS xác nhận</div>
            <div style="font-size:26px;font-weight:900;color:#16a34a;margin:4px 0"><?= number_format($confirmedTotal) ?></div>
            <div style="font-size:12px;color:#64748b">Đã lưu nguồn &amp; bằng chứng xác nhận</div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#64748b">Không đáp ứng / Đã hủy</div>
            <div style="font-size:26px;font-weight:900;color:#475569;margin:4px 0"><?= number_format($closedOtherTotal) ?></div>
            <div style="font-size:12px;color:#64748b">Từ chối: <?= (int)$kpiCounts['tu_choi'] ?> · Khách hủy: <?= (int)$kpiCounts['da_huy'] ?></div>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($flash, $flashErr) ?>
    <?php else: ?>
        <?php if ($flash !== ''): ?><div class="ha-alert ha-alert--success"><?= e($flash) ?></div><?php endif; ?>
        <?php if ($flashErr !== ''): ?><div class="ha-alert ha-alert--error"><?= e($flashErr) ?></div><?php endif; ?>
    <?php endif; ?>

    <!-- ═══ THANH TAB LỌC NHANH TRẠNG THÁI ═══ -->
    <div class="ha-pill-tabs">
        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ha-pill-tab <?= ($filterSt === '' && $focusId === 0) ? 'is-active' : '' ?>">
            Tất cả (<?= $scopeTotal ?>)
        </a>
        <?php foreach ($meta as $mk => $mv): ?>
        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?status=<?= urlencode($mk) ?>"
           class="ha-pill-tab <?= $filterSt === $mk ? 'is-active' : '' ?>">
            <?= e($mv['label']) ?> (<?= (int)($kpiCounts[$mk] ?? 0) ?>)
        </a>
        <?php endforeach; ?>
    </div>

    <!-- ═══ BỘ LỌC TÌM KIẾM & NGÀY LƯU TRÚ ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="adm-filter-bar adm-filter-bar--5">
            <div class="adm-filter-field">
                <label class="ha-label">Từ khóa tra cứu</label>
                <input type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Mã tra cứu, KS, tên, email, SĐT...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label">Trạng thái xử lý</label>
                <select name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach ($meta as $k => $m): ?>
                    <option value="<?= e($k) ?>" <?= $filterSt === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label">Nhận phòng từ ngày</label>
                <input type="date" name="date_from" class="ha-input" value="<?= e($dateFrom) ?>">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label">Nhận phòng đến ngày</label>
                <input type="date" name="date_to" class="ha-input" value="<?= e($dateTo) ?>">
            </div>
            <div class="adm-filter-actions">
                <button class="ha-btn ha-btn--primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a class="ha-btn ha-btn--soft" href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/">Đặt lại</a>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH YÊU CẦU TƯ VẤN & QUY TRÌNH XỬ LÝ ═══ -->
    <?php if (empty($rows)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Không có yêu cầu đặt phòng phù hợp', 'Thử thay đổi từ khóa tìm kiếm, trạng thái hoặc khoảng ngày nhận phòng.', 'fa-inbox', 'Xem tất cả yêu cầu', BASE_URL . 'admin/yeu-cau-dat-phong/')
            : '<div class="ha-empty"><i class="fa-solid fa-inbox"></i><p>Chưa có yêu cầu đặt phòng nào phù hợp.</p></div>' ?>
    </section>
    <?php else: foreach ($rows as $r):
        $reqId    = (int)$r['Ma_Yeu_Cau'];
        $isOpen   = in_array((string)$r['Trang_Thai'], brOpenStatuses(), true);
        $isPast   = !empty($r['Ngay_Tra']) && substr((string)$r['Ngay_Tra'], 0, 10) < $todayYmd;
        $dateRng  = function_exists('admFormatDateRange') ? admFormatDateRange((string)$r['Ngay_Nhan'], (string)$r['Ngay_Tra']) : (date('d/m/Y', strtotime((string)$r['Ngay_Nhan'])) . ' → ' . date('d/m/Y', strtotime((string)$r['Ngay_Tra'])));
        $createdFmt = function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Tao']) : date('d/m/Y H:i', strtotime((string)$r['Ngay_Tao']));
        $typeLabel = ((string)($r['Loai_Yeu_Cau'] ?? '') === 'tu_van_khach_san') ? 'Tư vấn cấp khách sạn' : 'Chọn hạng phòng';
    ?>
    <section class="ha-card" <?= $focusId === $reqId ? 'style="border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.12)"' : '' ?>>
        <div class="ha-card-head" style="margin-bottom:12px">
            <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px">
                    <span class="adm-code-pill">#<?= $reqId ?> · <?= e((string)$r['Ma_Tra_Cuu']) ?></span>
                    <strong style="font-size:15.5px;color:#0f172a"><?= e((string)$r['Ten_Khach_San']) ?></strong>
                    <span class="ha-badge ha-badge--slate"><?= e($typeLabel) ?></span>
                    <?php if ($isOpen && $isPast): ?>
                    <span class="ha-badge ha-badge--red"><i class="fa-solid fa-clock"></i> Ngày lưu trú đã qua</span>
                    <?php endif; ?>
                </div>
                <div style="font-size:12.5px;color:#64748b">
                    Tạo lúc <?= e($createdFmt) ?> · Hạng phòng: <strong style="color:#334155"><?= e((string)$r['Ten_Loai_Phong']) ?></strong>
                </div>
            </div>
            <div>
                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$r['Trang_Thai']) : '<span class="ha-badge ha-badge--amber">' . e($meta[$r['Trang_Thai']]['label'] ?? 'Chờ xử lý') . '</span>' ?>
            </div>
        </div>

        <div class="ha-field-grid-2" style="margin-bottom:12px">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin lưu trú</div>
                <div class="ha-field-val">
                    <?= e($dateRng) ?> · <?= (int)$r['So_Phong'] ?> phòng ·
                    <?= (int)$r['So_Nguoi_Lon'] ?> người lớn<?= (int)$r['So_Tre_Em'] > 0 ? (', ' . (int)$r['So_Tre_Em'] . ' trẻ em') : '' ?>
                </div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin liên hệ khách hàng</div>
                <div class="ha-field-val">
                    <?= e((string)$r['Ho_Ten_Lien_He']) ?> · <?= e((string)$r['SDT_Lien_He']) ?> · <?= e((string)$r['Email_Lien_He']) ?>
                </div>
            </div>
        </div>

        <?php if (!empty($r['Ghi_Chu_Khach'])): ?>
        <div style="margin-bottom:12px;padding:9px 12px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;font-size:13px;color:#334155">
            <strong><i class="fa-regular fa-comment-dots" style="color:#0284c7"></i> Ghi chú từ khách hàng:</strong>
            <?= e((string)$r['Ghi_Chu_Khach']) ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($serviceByReq[$reqId])): ?>
        <div style="margin-bottom:12px;padding:10px 12px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;font-size:13px">
            <div style="font-weight:800;color:#0369a1;margin-bottom:6px"><i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm khách quan tâm</div>
            <div style="display:flex;flex-direction:column;gap:8px">
                <?php foreach ($serviceByReq[$reqId] as $sv):
                    [$svLbl, $svCls] = $svcStatusLabelMap[(string)$sv['Trang_Thai']] ?? ['Chờ xác nhận', 'ha-badge--slate'];
                ?>
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;background:#fff;padding:7px 10px;border-radius:8px;border:1px solid #dbeafe">
                    <div>
                        <strong><?= e((string)$sv['Ten_Dich_Vu']) ?></strong>
                        <span class="ha-badge <?= e($svCls) ?>" style="margin-left:6px"><?= e($svLbl) ?></span>
                    </div>
                    <form method="POST" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="service_action" value="update">
                        <input type="hidden" name="service_id" value="<?= (int)$sv['Ma_Yeu_Cau_Dich_Vu'] ?>">
                        <select name="service_status" class="ha-select" style="width:auto;padding:5px 8px;font-size:12.5px">
                            <option value="cho_xac_nhan" <?= $sv['Trang_Thai'] === 'cho_xac_nhan' ? 'selected' : '' ?>>Chờ xác nhận</option>
                            <option value="da_xac_nhan" <?= $sv['Trang_Thai'] === 'da_xac_nhan' ? 'selected' : '' ?>>Đã xác nhận nội bộ</option>
                            <option value="tu_choi" <?= $sv['Trang_Thai'] === 'tu_choi' ? 'selected' : '' ?>>Từ chối dịch vụ</option>
                        </select>
                        <button class="ha-btn ha-btn--sm ha-btn--soft-blue" type="submit">Cập nhật DV</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($isOpen): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/yeu-cau-dat-phong/<?= $filterSt !== '' ? ('?status=' . urlencode($filterSt)) : '' ?>"
              style="padding:12px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= $reqId ?>">
            <div style="font-size:12px;font-weight:800;color:#334155;margin-bottom:8px">
                <i class="fa-solid fa-sliders" style="color:#2563eb"></i> Cập nhật tiến độ xử lý yêu cầu #<?= $reqId ?>
            </div>
            <div class="adm-filter-bar adm-filter-bar--5" style="gap:8px">
                <div>
                    <label class="ha-label">Trạng thái mới</label>
                    <select name="trang_thai" class="ha-select">
                        <option value="dang_lien_he" <?= $r['Trang_Thai'] === 'cho_xu_ly' ? 'selected' : '' ?>>Đang liên hệ</option>
                        <option value="cho_khach_san_xac_nhan" <?= $r['Trang_Thai'] === 'dang_lien_he' ? 'selected' : '' ?>>Chờ khách sạn xác nhận</option>
                        <option value="da_xac_nhan">Đã được khách sạn xác nhận</option>
                        <option value="tu_choi">Không thể đáp ứng</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label">Nguồn xác nhận</label>
                    <input type="text" name="nguon_xac_nhan" maxlength="255" class="ha-input" placeholder="Email/SĐT khách sạn (bắt buộc khi xác nhận)">
                </div>
                <div>
                    <label class="ha-label">Bằng chứng / Mã KS</label>
                    <input type="text" name="bang_chung_xac_nhan" maxlength="500" class="ha-input" placeholder="Mã xác nhận / ảnh chụp (bắt buộc khi xác nhận)">
                </div>
                <div>
                    <label class="ha-label">Ghi chú / Lý do từ chối</label>
                    <input type="text" name="ghi_chu" maxlength="500" class="ha-input" placeholder="Bắt buộc nhập khi chọn Không thể đáp ứng">
                </div>
                <div class="adm-filter-actions">
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-check"></i> Lưu cập nhật</button>
                </div>
            </div>
        </form>
        <?php else: ?>
            <?php if (!empty($r['Nguon_Xac_Nhan']) || !empty($r['Bang_Chung_Xac_Nhan'])): ?>
            <div style="padding:10px 12px;border-radius:10px;background:#f0fdf4;border:1px solid #bbf7d0;font-size:13px;color:#166534;margin-bottom:8px">
                <strong>Nguồn xác nhận:</strong> <?= e((string)($r['Nguon_Xac_Nhan'] ?? '')) ?> ·
                <strong>Bằng chứng:</strong> <?= e((string)($r['Bang_Chung_Xac_Nhan'] ?? '')) ?>
                <?php if (!empty($r['Ten_Nguoi_Xu_Ly'])): ?> · <strong>Người xử lý:</strong> <?= e((string)$r['Ten_Nguoi_Xu_Ly']) ?><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($r['Ghi_Chu_Xu_Ly'])): ?>
            <div style="font-size:13px;color:#334155"><strong>Ghi chú xử lý:</strong> <?= e((string)$r['Ghi_Chu_Xu_Ly']) ?></div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!empty($logsByReq[$reqId])): ?>
        <div style="margin-top:12px;padding-top:10px;border-top:1px dashed #e2e8f0">
            <div style="font-size:12px;font-weight:800;color:#475569;margin-bottom:6px">
                <i class="fa-solid fa-clock-rotate-left"></i> Nhật ký xử lý (<?= count($logsByReq[$reqId]) ?>)
            </div>
            <div style="display:flex;flex-direction:column;gap:5px;font-size:12.3px;color:#475569">
                <?php foreach ($logsByReq[$reqId] as $lg):
                    $lgTime = function_exists('admFormatDateTime') ? admFormatDateTime((string)$lg['Ngay_Tao']) : date('d/m/Y H:i', strtotime((string)$lg['Ngay_Tao']));
                    $lgActor = trim((string)($lg['Ten_Nguoi_Thuc_Hien'] ?? '')) ?: ('Tài khoản #' . (int)$lg['Nguoi_Thuc_Hien']);
                    $lgRole  = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)$lg['Vai_Tro_Thuc_Hien']) : 'Vận hành';
                ?>
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px">
                    <span style="color:#64748b">[<?= e($lgTime) ?>]</span>
                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$lg['Trang_Thai_Cu']) : e($meta[$lg['Trang_Thai_Cu']]['label'] ?? '') ?>
                    <span>→</span>
                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$lg['Trang_Thai_Moi']) : e($meta[$lg['Trang_Thai_Moi']]['label'] ?? '') ?>
                    <span>· <strong><?= e($lgActor) ?></strong> (<?= e($lgRole) ?>)</span>
                    <?php if (!empty($lg['Nguon_Xac_Nhan'])): ?><span>· Nguồn: <?= e((string)$lg['Nguon_Xac_Nhan']) ?></span><?php endif; ?>
                    <?php if (!empty($lg['Ghi_Chu'])): ?><span>· <?= e((string)$lg['Ghi_Chu']) ?></span><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php endforeach; endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
