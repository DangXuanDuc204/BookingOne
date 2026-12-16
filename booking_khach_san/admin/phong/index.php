<?php
/**
 * booking_khach_san/admin/phong/index.php
 * [BC173 Stage 2B — Section IV] Quản lý Phòng Vật Lý (PHONG), Trạng thái Buồng phòng
 * & Lịch Bảo trì / Ngưng sử dụng đồng bộ tồn kho an toàn (PHONG_BAO_TRI_LICH <-> PHONG_TON).
 *
 * RBAC:
 * - Admin Tổng (admin / super_admin): Toàn quyền xem & quản lý trên mọi khách sạn.
 * - Hotel Admin (hotel_admin): Toàn quyền xem & quản lý CHỈ trong phạm vi khách sạn được giao (userCanManageHotel) + Manager PIN gate nếu bật.
 * - Operator (operator): Chỉ xem để hỗ trợ vận hành / lễ tân (mọi thao tác POST bị chặn HTTP 403).
 * - Customer / Khách vãng lai: HTTP 403 / chuyển hướng đăng nhập.
 *
 * Nguyên tắc dữ liệu trung thực:
 * - KHÔNG tự sinh số phòng giả (P.101, P.102...). Khách sạn có 0 phòng vật lý sẽ hiển thị trạng thái trống sạch sẽ
 *   và màn hình Check-in/Check-out tự động cho phép nhập tay số phòng linh hoạt (Graceful Degradation).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/physical-room-functions.php';
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

if (!isLoggedIn()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || isApiOrJsonRequest()) {
        http_response_code(401);
        echo 'Vui lòng đăng nhập để truy cập quản lý phòng vật lý.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$userId   = currentUserId();
$userRole = currentUserRole();
if (!in_array($userRole, ['admin', 'super_admin', 'hotel_admin', 'operator'], true)) {
    renderBookingOne403Page('Bạn không có quyền truy cập chức năng Quản lý phòng vật lý.');
}

$db       = (new Database())->getConnection();
$csrf     = generateCsrfToken();
$isAdmin  = in_array($userRole, ['admin', 'super_admin'], true);
$isHa     = ($userRole === 'hotel_admin');
$isOp     = ($userRole === 'operator');
$canWrite = ($isAdmin || $isHa);

// Load accessible hotels according to role
$accessibleHotels = [];
if ($isHa) {
    $accessibleHotels = getManageableHotelsForPartner($db, $userId, $userRole);
} else {
    $stHotels = $db->query("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai, tt.Ten_Tinh_Thanh,
               (SELECT COUNT(*) FROM PHONG p WHERE p.Ma_Khach_San = k.Ma_Khach_San AND p.Trang_Thai = 'active') AS So_Phong_Vat_Ly
        FROM   KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE  k.Trang_Thai IN ('active', 'pending')
        ORDER  BY FIELD(k.Trang_Thai, 'active', 'pending'), So_Phong_Vat_Ly DESC, k.Ma_Khach_San ASC
    ");
    $accessibleHotels = $stHotels->fetchAll(PDO::FETCH_ASSOC);
}

$hotelsById = [];
foreach ($accessibleHotels as $_h) {
    $hotelsById[(int)$_h['Ma_Khach_San']] = $_h;
}

$activeScopeHid = $isHa ? resolvePartnerActiveHotelScope($accessibleHotels) : 0;
$requestedHotelId = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);

if ($isHa && $requestedHotelId > 0 && !isset($hotelsById[$requestedHotelId])) {
    renderBookingOne403Page(
        'Bạn không có quyền truy cập phòng vật lý của khách sạn #' . $requestedHotelId . ' (ngoài phạm vi được phân công).',
        BASE_URL . 'admin/phong/',
        'Quay về Quản lý phòng vật lý'
    );
}

$selectedHotelId = $requestedHotelId;
if ($selectedHotelId <= 0 && !empty($accessibleHotels)) {
    $selectedHotelId = (int)$accessibleHotels[0]['Ma_Khach_San'];
}

// Enforce Hotel Manager PIN gate (WR-HA-002) for hotel_admin if hotel explicitly enabled Yeu_Cau_PIN_Quan_Ly = 1
if ($isHa && $selectedHotelId > 0) {
    $scheme  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $curUrl  = !empty($_SERVER['HTTP_HOST']) ? ($scheme . '://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? '')) : (BASE_URL . 'admin/phong/?hotel_id=' . $selectedHotelId);
    boRequireHotelManagerPinOrRedirect($db, $selectedHotelId, $curUrl);
}

$selectedHotel = $selectedHotelId > 0 ? ($hotelsById[$selectedHotelId] ?? null) : null;
if (!$selectedHotel && $selectedHotelId > 0 && ($isAdmin || $isOp)) {
    $stOne = $db->prepare('SELECT k.*, tt.Ten_Tinh_Thanh FROM KHACHSAN k LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh WHERE k.Ma_Khach_San = :hid LIMIT 1');
    $stOne->execute([':hid' => $selectedHotelId]);
    $selectedHotel = $stOne->fetch(PDO::FETCH_ASSOC) ?: null;
}

$actionSuccess = '';
$actionError   = '';

// ── POST Handlers (Strict Write RBAC + CSRF + Audit) ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canWrite) {
        http_response_code(403);
        $actionError = 'Tài khoản Nhân viên vận hành chỉ có quyền xem trạng thái phòng vật lý (chế độ chỉ đọc).';
    } elseif (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $actionError = 'Mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang.';
    } else {
        $act = trim((string)($_POST['action'] ?? ''));
        $res = ['success' => false, 'http_status' => 400, 'message' => 'Thao tác không hợp lệ.'];

        if ($act === 'save_room') {
            $res = boSavePhysicalRoom($db, $userId, $userRole, $_POST);
        } elseif ($act === 'transition_room_status') {
            $res = boTransitionPhysicalRoomStatus(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_phong'] ?? 0),
                trim((string)($_POST['target_status'] ?? '')),
                trim((string)($_POST['note'] ?? ''))
            );
        } elseif ($act === 'mark_room_ready') {
            $res = boMarkPhysicalRoomHousekeepingReady(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_phong'] ?? 0),
                trim((string)($_POST['note'] ?? ''))
            );
        } elseif ($act === 'bulk_mark_clean_ready') {
            $bulkHid = (int)($_POST['ma_khach_san'] ?? $selectedHotelId);
            $bulkScope = boResolvePhysicalRoomActorScope($db, $userId, $userRole, $bulkHid, true);
            if (empty($bulkScope['allowed'])) {
                $res = ['success' => false, 'http_status' => $bulkScope['http_status'] ?? 403, 'message' => $bulkScope['message'] ?? 'Không có quyền cập nhật trạng thái buồng phòng.'];
            } else {
                $stDirty = $db->prepare("SELECT Ma_Phong FROM PHONG WHERE Ma_Khach_San = :hid AND Trang_Thai = 'active' AND Trang_Thai_Phong = 'CLEANING'");
                $stDirty->execute([':hid' => $bulkHid]);
                $dirtyIds = $stDirty->fetchAll(PDO::FETCH_COLUMN);
                $okCnt = 0;
                foreach ($dirtyIds as $_pid) {
                    $rOne = boMarkPhysicalRoomHousekeepingReady($db, $userId, $userRole, (int)$_pid, 'Hoàn tất dọn phòng hàng loạt');
                    if (!empty($rOne['success'])) {
                        $okCnt++;
                    }
                }
                $res = [
                    'success'     => true,
                    'http_status' => 200,
                    'message'     => $okCnt > 0
                        ? "Đã chuyển nhanh {$okCnt} phòng từ Đang dọn sang Sẵn sàng đón khách."
                        : 'Hiện không có phòng nào ở trạng thái Đang dọn.',
                ];
            }
        } elseif ($act === 'delete_room') {
            $res = boDeleteOrDeactivatePhysicalRoom($db, $userId, $userRole, (int)($_POST['ma_phong'] ?? 0));
        } elseif ($act === 'create_maintenance') {
            $res = boCreatePhysicalRoomMaintenanceBlock(
                $db,
                (int)($_POST['ma_phong'] ?? 0),
                trim((string)($_POST['tu_ngay'] ?? '')),
                trim((string)($_POST['den_ngay'] ?? '')),
                trim((string)($_POST['loai_khoa'] ?? 'MAINTENANCE')),
                trim((string)($_POST['ly_do'] ?? '')),
                $userId,
                $userRole
            );
        } elseif ($act === 'close_maintenance') {
            $res = boClosePhysicalRoomMaintenanceBlock(
                $db,
                (int)($_POST['ma_khoa_bao_tri'] ?? 0),
                trim((string)($_POST['target_status'] ?? 'completed')),
                $userId,
                $userRole,
                trim((string)($_POST['room_next_status'] ?? 'AVAILABLE'))
            );
        } elseif ($act === 'sync_maintenance_statuses') {
            $syncHid = (int)($_POST['ma_khach_san'] ?? $selectedHotelId);
            $syncScope = boResolvePhysicalRoomActorScope($db, $userId, $userRole, $syncHid, true);
            if (empty($syncScope['allowed'])) {
                $res = ['success' => false, 'http_status' => $syncScope['http_status'] ?? 403, 'message' => $syncScope['message'] ?? 'Không có quyền đồng bộ trạng thái bảo trì.'];
            } else {
                $syncOut = boSyncActiveMaintenanceRoomStatuses($db, $syncHid);
                $res = [
                    'success'     => !empty($syncOut['ok']),
                    'http_status' => !empty($syncOut['ok']) ? 200 : 500,
                    'message'     => !empty($syncOut['ok'])
                        ? ('Đã đồng bộ trạng thái bảo trì hôm nay: kích hoạt ' . (int)$syncOut['activated_rooms'] . ' phòng, đóng ' . (int)$syncOut['expired_blocks'] . ' lịch quá hạn, khôi phục ' . (int)$syncOut['restored_rooms'] . ' phòng.')
                        : 'Không thể đồng bộ trạng thái bảo trì phòng.',
                ];
            }
        }

        if (!empty($res['success'])) {
            $actionSuccess = (string)($res['message'] ?? 'Đã thực hiện thao tác thành công.');
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = (string)($res['message'] ?? 'Không thể thực hiện thao tác.');
        }
    }
}

// Filters & View Mode (list | matrix — W2-PMS-01 + BC178 PMS-BUG-02 Floor/Zone filters)
$filterRoomTypeId = isset($_GET['room_type_id']) ? (int)$_GET['room_type_id'] : 0;
$filterStatusRaw  = trim((string)($_GET['status'] ?? ''));
$filterStatus     = $filterStatusRaw !== '' ? (boNormalizePhysicalRoomStatus($filterStatusRaw) ?? '') : '';
$filterFloor      = trim((string)($_GET['floor'] ?? ''));
$filterZone       = trim((string)($_GET['zone'] ?? ''));
$filterSearch     = trim((string)($_GET['q'] ?? ''));
$showInactive     = isset($_GET['show_inactive']) && (string)$_GET['show_inactive'] === '1';
$viewModeRaw      = strtolower(trim((string)($_GET['view'] ?? 'list')));
$viewMode         = in_array($viewModeRaw, ['list', 'matrix'], true) ? $viewModeRaw : 'list';

$roomTypes         = [];
$roomStats         = boGetHotelPhysicalRoomStats($db, $selectedHotelId);
$physicalRooms     = [];
$maintenanceBlocks = [];
$floorOptions      = [];
$zoneOptions       = [];
$roomCapWarnings   = [];
$pinStatusInfo     = $selectedHotelId > 0 ? boGetHotelManagerPinStatus($db, $selectedHotelId) : null;

if ($selectedHotelId > 0) {
    $stRt = $db->prepare("
        SELECT Ma_Loai_Phong, Ten_Loai_Phong, So_Luong_Phong, Trang_Thai
        FROM   LOAI_PHONG
        WHERE  Ma_Khach_San = :hid
        ORDER  BY FIELD(Trang_Thai, 'active', 'pending', 'inactive'), Ma_Loai_Phong ASC
    ");
    $stRt->execute([':hid' => $selectedHotelId]);
    $roomTypes = $stRt->fetchAll(PDO::FETCH_ASSOC);

    $stFl = $db->prepare("SELECT DISTINCT Tang FROM PHONG WHERE Ma_Khach_San = :hid AND Tang IS NOT NULL AND TRIM(Tang) <> '' ORDER BY Tang ASC");
    $stFl->execute([':hid' => $selectedHotelId]);
    $floorOptions = array_values(array_filter(array_map('trim', $stFl->fetchAll(PDO::FETCH_COLUMN))));

    $stZn = $db->prepare("SELECT DISTINCT Khu_Vuc FROM PHONG WHERE Ma_Khach_San = :hid AND Khu_Vuc IS NOT NULL AND TRIM(Khu_Vuc) <> '' ORDER BY Khu_Vuc ASC");
    $stZn->execute([':hid' => $selectedHotelId]);
    $zoneOptions = array_values(array_filter(array_map('trim', $stZn->fetchAll(PDO::FETCH_COLUMN))));

    $physicalRooms = boGetHotelPhysicalRooms($db, $selectedHotelId, [
        'room_type_id'     => $filterRoomTypeId,
        'status'           => $filterStatus,
        'floor'            => $filterFloor,
        'zone'             => $filterZone,
        'search'           => $filterSearch,
        'include_inactive' => $showInactive,
    ]);
    $maintenanceBlocks = boGetHotelMaintenanceBlocks($db, $selectedHotelId, ['limit' => 40]);
    if (function_exists('boGetHotelPhysicalRoomInventoryWarnings')) {
        $roomCapWarnings = boGetHotelPhysicalRoomInventoryWarnings($db, $selectedHotelId);
    }
}

$postQuery = http_build_query(array_filter([
    'hotel_id'      => $selectedHotelId > 0 ? $selectedHotelId : null,
    'room_type_id'  => $filterRoomTypeId > 0 ? $filterRoomTypeId : null,
    'status'        => $filterStatus !== '' ? $filterStatus : null,
    'floor'         => $filterFloor !== '' ? $filterFloor : null,
    'zone'          => $filterZone !== '' ? $filterZone : null,
    'q'             => $filterSearch !== '' ? $filterSearch : null,
    'show_inactive' => $showInactive ? '1' : null,
    'view'          => $viewMode !== 'list' ? $viewMode : null,
]));
$postActionUrl = BASE_URL . 'admin/phong/index.php' . ($postQuery !== '' ? ('?' . $postQuery) : '');
$todayYmd      = date('Y-m-d');
$tomorrowYmd   = date('Y-m-d', strtotime('+1 day'));

// [W2-PMS-01] Group real PHONG rows by Tang (Floor) & Khu_Vuc (Zone) for 2D Matrix View (0 synthetic rooms ever)
$pmsMatrixFloors = [];
foreach ($physicalRooms as $_rm) {
    $floorRaw = trim((string)($_rm['Tang'] ?? ''));
    $zoneRaw  = trim((string)($_rm['Khu_Vuc'] ?? ''));
    $floorKey = $floorRaw !== '' ? $floorRaw : 'Chưa phân tầng';
    $zoneKey  = $zoneRaw !== '' ? $zoneRaw : 'Khu vực chung';
    $pmsMatrixFloors[$floorKey][$zoneKey][] = $_rm;
}
uksort($pmsMatrixFloors, static function (string $a, string $b): int {
    if ($a === 'Chưa phân tầng' && $b !== 'Chưa phân tầng') return 1;
    if ($b === 'Chưa phân tầng' && $a !== 'Chưa phân tầng') return -1;
    return strnatcasecmp($a, $b);
});
foreach ($pmsMatrixFloors as $fk => &$zonesArr) {
    uksort($zonesArr, static function (string $a, string $b): int {
        if ($a === 'Khu vực chung' && $b !== 'Khu vực chung') return 1;
        if ($b === 'Khu vực chung' && $a !== 'Khu vực chung') return -1;
        return strnatcasecmp($a, $b);
    });
    foreach ($zonesArr as &$zRooms) {
        usort($zRooms, static fn(array $r1, array $r2): int => strnatcasecmp((string)($r1['So_Phong'] ?? ''), (string)($r2['So_Phong'] ?? '')));
    }
    unset($zRooms);
}
unset($zonesArr);

$pmsMapStatusToMatrixKey = static function (string $statusCode): array {
    return match (strtoupper(trim($statusCode))) {
        'OCCUPIED'     => ['slug' => 'dang_o',   'label' => 'Đang ở',        'badge' => 'ha-badge--purple', 'border' => '#c4b5fd', 'bg' => '#faf5ff', 'dot' => '#7c3aed'],
        'CLEANING'     => ['slug' => 'dang_don', 'label' => 'Đang dọn',      'badge' => 'ha-badge--amber',  'border' => '#fcd34d', 'bg' => '#fffbeb', 'dot' => '#d97706'],
        'MAINTENANCE'  => ['slug' => 'bao_tri',  'label' => 'Bảo trì',       'badge' => 'ha-badge--blue',   'border' => '#93c5fd', 'bg' => '#eff6ff', 'dot' => '#2563eb'],
        'OUT_OF_ORDER' => ['slug' => 'bao_tri',  'label' => 'Ngưng sử dụng', 'badge' => 'ha-badge--red',    'border' => '#fca5a5', 'bg' => '#fef2f2', 'dot' => '#dc2626'],
        default        => ['slug' => 'trong',    'label' => 'Trống',         'badge' => 'ha-badge--green',  'border' => '#86efac', 'bg' => '#f0fdf4', 'dot' => '#16a34a'],
    };
};

$pageTitle = 'Quản lý phòng vật lý – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page pms-page">
    <style>
        body.adm-v2 .pms-page,
        body.adm-v2 .pms-page > section {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .pms-view-toolbar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        body.adm-v2 .pms-floor-card {
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            background: #ffffff;
            padding: 12px 14px;
            margin-bottom: 12px;
        }
        body.adm-v2 .pms-floor-head {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            padding-bottom: 8px;
            margin-bottom: 10px;
            border-bottom: 1px solid #f1f5f9;
        }
        body.adm-v2 .pms-zone-block {
            margin-bottom: 10px;
        }
        body.adm-v2 .pms-zone-block:last-child {
            margin-bottom: 0;
        }
        body.adm-v2 .pms-zone-title {
            font-size: 11.8px;
            font-weight: 800;
            color: #475569;
            margin-bottom: 7px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        body.adm-v2 .pms-matrix-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(100%, 168px), 1fr));
            gap: 9px;
        }
        body.adm-v2 .pms-matrix-tile {
            border-radius: 10px;
            padding: 9px 10px;
            display: flex;
            flex-direction: column;
            gap: 5px;
            min-width: 0;
            box-sizing: border-box;
        }
        body.adm-v2 .pms-legend-row {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
            font-size: 12px;
            color: #475569;
        }
    </style>
    <!-- Hero Section -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-door-open"></i> BUỒNG PHÒNG &amp; SƠ ĐỒ PHÒNG VẬT LÝ</span>
            <h1>Quản lý phòng vật lý</h1>
            <p>
                Quản lý danh sách số phòng thực tế theo hạng phòng, theo dõi trạng thái buồng phòng (Sẵn sàng · Đang ở · Đang dọn · Bảo trì · Ngưng sử dụng) và khóa lịch bảo trì đồng bộ tự động với lịch tồn phòng.
            </p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
                <?php if ($canWrite): ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php<?= $selectedHotelId > 0 ? ('?hotel_id=' . (int)$selectedHotelId) : '' ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-bell-concierge"></i> Lễ tân Check-in / Check-out
                </a>
                <a href="<?= BASE_URL ?>admin/ton-phong/<?= $selectedHotelId > 0 ? ('?hotel_id=' . (int)$selectedHotelId) : '' ?>" class="ha-btn ha-btn--soft ha-btn--sm">
                    <i class="fa-solid fa-calendar-days"></i> Lịch tồn phòng
                </a>
                <?php endif; ?>
                <?php if ($isHa && !empty($pinStatusInfo['require_pin']) && !empty($pinStatusInfo['session_verified'])): ?>
                <a href="<?= BASE_URL ?>admin/xac-thuc-pin.php?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--soft-amber ha-btn--sm">
                    <i class="fa-solid fa-shield-halved"></i> PIN đã mở khóa (<?= max(1, (int)ceil((int)$pinStatusInfo['ttl_remaining'] / 60)) ?>p)
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php $maintOutCnt = (int)$roomStats['MAINTENANCE'] + (int)$roomStats['OUT_OF_ORDER']; ?>
        <div class="ha-fd-counters">
            <div class="ha-fd-counter">
                <span>Tổng phòng</span>
                <strong style="color:#0f172a"><?= (int)$roomStats['total_active'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Sẵn sàng</span>
                <strong style="color:#0f172a"><?= (int)$roomStats['AVAILABLE'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Đang ở</span>
                <strong style="color:#0f172a"><?= (int)$roomStats['OCCUPIED'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Đang dọn</span>
                <strong style="color:#0f172a"><?= (int)$roomStats['CLEANING'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Bảo trì / Ngưng</span>
                <strong style="color:<?= $maintOutCnt > 0 ? '#b91c1c' : '#0f172a' ?>"><?= $maintOutCnt ?></strong>
            </div>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <?php if ($isOp): ?>
    <div class="ha-alert" style="background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a">
        <i class="fa-solid fa-eye"></i>
        <span><strong>Chế độ hỗ trợ vận hành (Chỉ xem):</strong> Bạn có thể tra cứu tình trạng phòng vật lý và khách đang lưu trú; thao tác thêm/sửa/khóa bảo trì thuộc thẩm quyền Quản trị khách sạn hoặc Quản trị viên hệ thống.</span>
    </div>
    <?php endif; ?>

    <?php if (!empty($roomCapWarnings)): ?>
    <!-- [BC178 PMS-BUG-02] Soft warning when active PHONG count exceeds LOAI_PHONG.So_Luong_Phong -->
    <div class="ha-alert ha-alert--warn" style="background:#fffbeb;border:1px solid #fcd34d;color:#92400e">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <div>
            <strong>Cảnh báo đồng bộ số lượng phòng vật lý:</strong>
            <ul style="margin:4px 0 0 18px;padding:0;font-size:12.6px">
                <?php foreach ($roomCapWarnings as $cw): ?>
                <li><?= e((string)$cw['message']) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php endif; ?>

    <!-- Hotel & Filter Bar -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/phong/index.php" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end">
            <input type="hidden" name="view" id="pmsFilterViewInput" value="<?= e($viewMode) ?>">
            <?php if ($isHa): ?>
            <input type="hidden" name="hotel_id" value="<?= (int)$selectedHotelId ?>">
            <?php else: ?>
            <div style="min-width:240px;flex:1.4">
                <label for="haPhysHotelSel" style="display:block;font-size:11.5px;font-weight:800;color:#475569;margin-bottom:4px">Khách sạn đang xem</label>
                <select id="haPhysHotelSel" name="hotel_id" class="ha-select" data-auto-submit="1">
                    <?php if (empty($accessibleHotels)): ?>
                    <option value="0">-- Chưa có khách sạn --</option>
                    <?php else: ?>
                    <?php foreach ($accessibleHotels as $hOpt): ?>
                    <option value="<?= (int)$hOpt['Ma_Khach_San'] ?>" <?= (int)$hOpt['Ma_Khach_San'] === $selectedHotelId ? 'selected' : '' ?>>
                        #<?= (int)$hOpt['Ma_Khach_San'] ?> · <?= e((string)$hOpt['Ten_Khach_San']) ?><?= isset($hOpt['So_Phong_Vat_Ly']) ? (' (' . (int)$hOpt['So_Phong_Vat_Ly'] . ' phòng)') : '' ?>
                    </option>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <?php endif; ?>
            <div style="min-width:170px;flex:1">
                <label for="haPhysRtSel" style="display:block;font-size:11.5px;font-weight:800;color:#475569;margin-bottom:4px">Hạng phòng</label>
                <select id="haPhysRtSel" name="room_type_id" class="ha-select">
                    <option value="0">Tất cả hạng phòng</option>
                    <?php foreach ($roomTypes as $rt): ?>
                    <option value="<?= (int)$rt['Ma_Loai_Phong'] ?>" <?= (int)$rt['Ma_Loai_Phong'] === $filterRoomTypeId ? 'selected' : '' ?>>
                        <?= e((string)$rt['Ten_Loai_Phong']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="min-width:155px">
                <label for="haPhysStatusSel" style="display:block;font-size:11.5px;font-weight:800;color:#475569;margin-bottom:4px">Trạng thái buồng</label>
                <select id="haPhysStatusSel" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="AVAILABLE" <?= $filterStatus === 'AVAILABLE' ? 'selected' : '' ?>>Sẵn sàng</option>
                    <option value="OCCUPIED" <?= $filterStatus === 'OCCUPIED' ? 'selected' : '' ?>>Đang có khách</option>
                    <option value="CLEANING" <?= $filterStatus === 'CLEANING' ? 'selected' : '' ?>>Đang dọn phòng</option>
                    <option value="MAINTENANCE" <?= $filterStatus === 'MAINTENANCE' ? 'selected' : '' ?>>Đang bảo trì</option>
                    <option value="OUT_OF_ORDER" <?= $filterStatus === 'OUT_OF_ORDER' ? 'selected' : '' ?>>Ngưng sử dụng</option>
                </select>
            </div>
            <div style="min-width:130px">
                <label for="haPhysFloorSel" style="display:block;font-size:11.5px;font-weight:800;color:#475569;margin-bottom:4px">Tầng</label>
                <select id="haPhysFloorSel" name="floor" class="ha-select">
                    <option value="">Tất cả tầng</option>
                    <?php foreach ($floorOptions as $flOpt): ?>
                    <option value="<?= e($flOpt) ?>" <?= $filterFloor === $flOpt ? 'selected' : '' ?>><?= e($flOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="min-width:140px">
                <label for="haPhysZoneSel" style="display:block;font-size:11.5px;font-weight:800;color:#475569;margin-bottom:4px">Khu vực</label>
                <select id="haPhysZoneSel" name="zone" class="ha-select">
                    <option value="">Tất cả khu vực</option>
                    <?php foreach ($zoneOptions as $znOpt): ?>
                    <option value="<?= e($znOpt) ?>" <?= $filterZone === $znOpt ? 'selected' : '' ?>><?= e($znOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="min-width:165px;flex:1">
                <label for="haPhysSearchQ" style="display:block;font-size:11.5px;font-weight:800;color:#475569;margin-bottom:4px">Tìm số phòng / tầng</label>
                <input id="haPhysSearchQ" type="text" name="q" class="ha-input" placeholder="VD: P.201, Tầng 2..." value="<?= e($filterSearch) ?>">
            </div>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:12px;color:#475569;font-weight:600;padding-bottom:8px;cursor:pointer">
                <input type="checkbox" name="show_inactive" value="1" <?= $showInactive ? 'checked' : '' ?>> Hiện phòng ngưng HĐ
            </label>
            <div style="display:flex;gap:6px">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-filter"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/phong/index.php?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
            </div>
        </form>
    </section>

    <?php if ($canWrite && $selectedHotelId > 0): ?>
    <!-- Add Physical Room Form -->
    <section class="ha-card">
        <details <?= (int)$roomStats['total_active'] === 0 ? 'open' : '' ?>>
            <summary style="cursor:pointer;font-size:14.5px;font-weight:800;color:#0f172a;user-select:none;display:flex;align-items:center;gap:8px">
                <i class="fa-solid fa-plus-circle" style="color:#0284c7"></i>
                <span>Thêm phòng vật lý mới cho <?= e((string)($selectedHotel['Ten_Khach_San'] ?? ('KS #' . $selectedHotelId))) ?></span>
            </summary>
            <?php if (empty($roomTypes)): ?>
            <div style="margin-top:12px;padding:12px 14px;border-radius:10px;background:#fffbeb;border:1px solid #fde68a;font-size:13px;color:#92400e">
                Khách sạn này chưa có Loại phòng nào. Vui lòng tạo Loại phòng tại <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= (int)$selectedHotelId ?>" style="font-weight:700;color:#b45309">Quản lý loại phòng</a> trước khi thêm số phòng vật lý.
            </div>
            <?php else: ?>
            <form method="POST" action="<?= e($postActionUrl) ?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-top:14px;align-items:end">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_room">
                <input type="hidden" name="ma_phong" value="0">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                <div>
                    <label for="haAddRoomType" style="display:block;font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px">Loại phòng <span style="color:#dc2626">*</span></label>
                    <select id="haAddRoomType" name="ma_loai_phong" required class="ha-select">
                        <?php foreach ($roomTypes as $rt):
                            $rtStOpt = (string)($rt['Trang_Thai'] ?? 'active');
                            $rtStVi  = $rtStOpt === 'pending' ? 'Chờ duyệt' : ($rtStOpt === 'inactive' ? 'Ngưng hoạt động' : $rtStOpt);
                        ?>
                        <option value="<?= (int)$rt['Ma_Loai_Phong'] ?>">
                            <?= e((string)$rt['Ten_Loai_Phong']) ?><?= $rtStOpt !== 'active' ? (' (' . e($rtStVi) . ')') : '' ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="haAddRoomNum" style="display:block;font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px">Số phòng thực tế <span style="color:#dc2626">*</span></label>
                    <input id="haAddRoomNum" type="text" name="so_phong" required maxlength="30" class="ha-input" placeholder="VD: P.201, A-305, Villa 01">
                </div>
                <div>
                    <label for="haAddRoomFloor" style="display:block;font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px">Tầng</label>
                    <input id="haAddRoomFloor" type="text" name="tang" maxlength="20" class="ha-input" placeholder="VD: Tầng 2">
                </div>
                <div>
                    <label for="haAddRoomZone" style="display:block;font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px">Khu vực / Tòa nhà</label>
                    <input id="haAddRoomZone" type="text" name="khu_vuc" maxlength="60" class="ha-input" placeholder="VD: Khu A / Hướng biển">
                </div>
                <div>
                    <label for="haAddRoomNote" style="display:block;font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px">Ghi chú phòng</label>
                    <input id="haAddRoomNote" type="text" name="ghi_chu" maxlength="255" class="ha-input" placeholder="Ghi chú đặc điểm phòng (tùy chọn)">
                </div>
                <div>
                    <button type="submit" class="ha-btn ha-btn--primary" style="width:100%;justify-content:center">
                        <i class="fa-solid fa-plus"></i> Thêm phòng
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </details>
    </section>
    <?php endif; ?>

    <!-- [W2-PMS-01] View Mode Toggle: Danh sách thẻ vs Sơ đồ tầng & khu vực (2D) -->
    <section class="ha-card ha-card--tight" aria-label="Chuyển đổi chế độ hiển thị sơ đồ buồng phòng">
        <div class="pms-view-toolbar">
            <div class="ha-seg-group" role="tablist" aria-label="Chế độ xem phòng vật lý">
                <button type="button"
                        role="tab"
                        id="pmsTabBtnList"
                        class="ha-seg-btn <?= $viewMode === 'list' ? 'is-active' : '' ?>"
                        data-pms-view-btn="list"
                        aria-selected="<?= $viewMode === 'list' ? 'true' : 'false' ?>"
                        aria-controls="pmsListViewPane">
                    <i class="fa-solid fa-list"></i> Danh sách thẻ (<?= count($physicalRooms) ?>)
                </button>
                <button type="button"
                        role="tab"
                        id="pmsTabBtnMatrix"
                        class="ha-seg-btn <?= $viewMode === 'matrix' ? 'is-active' : '' ?>"
                        data-pms-view-btn="matrix"
                        aria-selected="<?= $viewMode === 'matrix' ? 'true' : 'false' ?>"
                        aria-controls="pmsMatrixViewPane">
                    <i class="fa-solid fa-table-cells"></i> Sơ đồ tầng &amp; khu vực (2D)
                </button>
            </div>
            <div class="pms-legend-row" aria-label="Chú giải trạng thái buồng phòng">
                <span style="font-weight:700;color:#334155">Trạng thái:</span>
                <span class="ha-badge ha-badge--green" data-pms-legend="trong">Trống (<?= (int)$roomStats['AVAILABLE'] ?>)</span>
                <span class="ha-badge ha-badge--purple" data-pms-legend="dang_o">Đang ở (<?= (int)$roomStats['OCCUPIED'] ?>)</span>
                <span class="ha-badge ha-badge--amber" data-pms-legend="dang_don">Đang dọn (<?= (int)$roomStats['CLEANING'] ?>)</span>
                <span class="ha-badge ha-badge--blue" data-pms-legend="bao_tri">Bảo trì / Ngưng (<?= (int)$maintOutCnt ?>)</span>
                <?php if ($canWrite && (int)$roomStats['CLEANING'] > 0): ?>
                <form method="POST" action="" style="display:inline;margin:0">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="bulk_mark_clean_ready">
                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" style="background:#059669;border-color:#059669" title="Chuyển tất cả phòng Đang dọn sang Sẵn sàng đón khách trong 1 lần bấm">
                        <i class="fa-solid fa-broom"></i> Hoàn tất dọn tất cả (<?= (int)$roomStats['CLEANING'] ?>)
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- Physical Rooms List + 2D Floor/Zone Matrix View / Clean Empty State -->
    <?php if ((int)$roomStats['total_active'] === 0 && !$showInactive): ?>
    <div id="pmsListViewPane" role="tabpanel" aria-labelledby="pmsTabBtnList" style="<?= $viewMode === 'list' ? '' : 'display:none' ?>">
        <section class="ha-card ha-empty" style="padding:36px 24px">
            <i class="fa-solid fa-bed" style="font-size:34px;color:#0284c7;margin-bottom:10px"></i>
            <div style="font-size:16px;font-weight:800;color:#0f172a;margin-bottom:6px">
                <?= $canWrite ? 'Chưa có số phòng vật lý nào được khai báo cho khách sạn này' : 'Chưa có phòng vật lý nào được tạo cho khách sạn này.' ?>
            </div>
            <p style="max-width:620px;margin:0 auto;font-size:13.2px;color:#475569;line-height:1.65">
                <?php if ($canWrite): ?>
                BookingOne <strong>không tự sinh số phòng giả</strong> (như P.101, P.102...). Khi bạn chưa cấu hình bảng phòng vật lý, lễ tân vẫn thực hiện Check-in / Check-out bình thường bằng ô nhập tay số phòng. Hãy thêm các số phòng thực tế đã xác minh ở biểu mẫu phía trên để kích hoạt sơ đồ buồng phòng, gán phòng tự động, chuyển phòng giữa kỳ và đồng bộ bảo trì tồn kho.
                <?php else: ?>
                BookingOne <strong>không tự sinh số phòng giả</strong> (như P.101, P.102...). Chế độ hiện tại là chỉ xem dành cho Nhân viên vận hành; khi đối tác khách sạn hoặc Quản trị viên Tổng khai báo số phòng thực tế, danh sách sơ đồ buồng phòng sẽ hiển thị tại đây.
                <?php endif; ?>
            </p>
        </section>
    </div>
    <div id="pmsMatrixViewPane" role="tabpanel" aria-labelledby="pmsTabBtnMatrix" style="<?= $viewMode === 'matrix' ? '' : 'display:none' ?>">
        <section class="ha-card ha-empty" style="padding:36px 24px">
            <i class="fa-solid fa-table-cells" style="font-size:34px;color:#0284c7;margin-bottom:10px"></i>
            <div style="font-size:16px;font-weight:800;color:#0f172a;margin-bottom:6px">
                Sơ đồ tầng &amp; khu vực (2D) chưa có phòng vật lý nào (hiện có 0 phòng được khai báo)
            </div>
            <p style="max-width:640px;margin:0 auto 12px;font-size:13.2px;color:#475569;line-height:1.65">
                Hệ thống cam kết <strong>0 phòng vật lý giả lập</strong>. Ngay khi <?= $canWrite ? 'bạn khai báo các số phòng thực tế kèm Tầng &amp; Khu vực ở biểu mẫu phía trên' : 'Quản trị khách sạn hoặc Quản trị viên Tổng khai báo số phòng thực tế' ?>, sơ đồ 2D sẽ tự động gom nhóm trực quan theo từng <strong>Tầng</strong> và <strong>Khu vực</strong> với mã màu trạng thái <strong>Trống</strong> · <strong>Đang ở</strong> · <strong>Đang dọn</strong> · <strong>Bảo trì</strong>.
            </p>
        </section>
    </div>
    <?php elseif (empty($physicalRooms)): ?>
    <div id="pmsListViewPane" role="tabpanel" aria-labelledby="pmsTabBtnList" style="<?= $viewMode === 'list' ? '' : 'display:none' ?>">
        <section class="ha-card ha-empty">
            <i class="fa-solid fa-filter-circle-xmark"></i>
            <div style="font-weight:700;color:#334155;margin-bottom:4px">Không có phòng vật lý nào khớp bộ lọc hiện tại</div>
            <div style="font-size:12.8px">Hãy đặt lại bộ lọc trạng thái hoặc từ khóa tìm kiếm.</div>
        </section>
    </div>
    <div id="pmsMatrixViewPane" role="tabpanel" aria-labelledby="pmsTabBtnMatrix" style="<?= $viewMode === 'matrix' ? '' : 'display:none' ?>">
        <section class="ha-card ha-empty">
            <i class="fa-solid fa-table-cells"></i>
            <div style="font-weight:700;color:#334155;margin-bottom:4px">Không có phòng nào hiển thị trên sơ đồ 2D theo bộ lọc hiện tại</div>
            <div style="font-size:12.8px">Hãy đặt lại bộ lọc để xem toàn bộ tầng và khu vực.</div>
        </section>
    </div>
    <?php else: ?>
    <!-- Pane 1: Existing List Card View (100% preserved) -->
    <div id="pmsListViewPane" role="tabpanel" aria-labelledby="pmsTabBtnList" style="<?= $viewMode === 'list' ? '' : 'display:none' ?>">
    <section class="ha-card">
        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:14px">
            <h2 style="margin:0;font-size:15.5px;font-weight:800;color:#0f172a">
                <i class="fa-solid fa-th-large" style="color:#0284c7"></i> Danh sách phòng vật lý (<?= count($physicalRooms) ?>)
            </h2>
            <div style="font-size:12px;color:#64748b">
                Màu trạng thái: <span class="ha-badge ha-badge--green">Sẵn sàng</span>
                <span class="ha-badge ha-badge--purple">Đang có khách</span>
                <span class="ha-badge ha-badge--amber">Đang dọn</span>
                <span class="ha-badge ha-badge--blue">Bảo trì</span>
                <span class="ha-badge ha-badge--red">Ngưng dùng</span>
            </div>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%, 310px),1fr));gap:14px">
            <?php foreach ($physicalRooms as $rm):
                $pid       = (int)$rm['Ma_Phong'];
                $stCode    = (string)$rm['Trang_Thai_Phong'];
                $stMeta    = boGetPhysicalRoomStatusMeta($stCode);
                $isActive  = ((string)$rm['Trang_Thai'] === 'active');
                $nextMInfo = trim((string)($rm['Next_Maintenance_Info'] ?? ''));
                $nextMParts = $nextMInfo !== '' ? explode('|', $nextMInfo) : [];
            ?>
            <article style="border:1.5px solid <?= !$isActive ? '#cbd5e1' : ($stCode === 'OCCUPIED' ? '#c4b5fd' : ($stCode === 'CLEANING' ? '#fcd34d' : ($stCode === 'OUT_OF_ORDER' ? '#fca5a5' : ($stCode === 'MAINTENANCE' ? '#93c5fd' : '#bbf7d0')))) ?>;border-radius:14px;padding:14px;background:<?= !$isActive ? '#f8fafc' : '#fff' ?>;display:flex;flex-direction:column;gap:10px">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
                    <div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                            <span style="font-size:17px;font-weight:900;color:#0f172a"><?= e((string)$rm['So_Phong']) ?></span>
                            <?php if (!$isActive): ?>
                            <span class="ha-badge ha-badge--slate">Ngưng HĐ</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:12.2px;font-weight:700;color:#0369a1;margin-top:2px"><?= e((string)$rm['Ten_Loai_Phong']) ?></div>
                        <?php if (!empty($rm['Tang']) || !empty($rm['Khu_Vuc'])): ?>
                        <div style="font-size:11.5px;color:#64748b;margin-top:2px">
                            <?= !empty($rm['Tang']) ? ('<i class="fa-solid fa-layer-group"></i> ' . e((string)$rm['Tang'])) : '' ?>
                            <?= (!empty($rm['Tang']) && !empty($rm['Khu_Vuc'])) ? ' · ' : '' ?>
                            <?= !empty($rm['Khu_Vuc']) ? e((string)$rm['Khu_Vuc']) : '' ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <span class="ha-badge <?= e($stMeta['badge_class']) ?>" style="white-space:nowrap">
                        <i class="fa-solid <?= e($stMeta['icon']) ?>"></i> <?= e($stMeta['label']) ?>
                    </span>
                </div>

                <?php if (!empty($rm['Active_Ma_Dat_Phong'])): ?>
                <div style="padding:8px 10px;border-radius:9px;background:#faf5ff;border:1px solid #ddd6fe;font-size:12px">
                    <div style="font-weight:800;color:#6d28d9">
                        <i class="fa-solid fa-user-check"></i> <?= e((string)$rm['Active_Ten_Khach']) ?>
                    </div>
                    <div style="color:#475569;margin-top:2px">
                        Đơn <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$rm['Active_Ma_Dat_Phong'] ?>" style="font-weight:800;color:#2563eb"><?= e((string)$rm['Active_Ma_Don_Dat_Phong']) ?></a>
                        · <?= e(haFormatDate((string)$rm['Active_Ngay_Nhan'])) ?> → <?= e(haFormatDate((string)$rm['Active_Ngay_Tra'])) ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($nextMParts) && count($nextMParts) >= 3): ?>
                <div style="padding:7px 9px;border-radius:9px;background:#eff6ff;border:1px solid #bfdbfe;font-size:11.6px;color:#1e40af">
                    <i class="fa-solid fa-calendar-xmark"></i>
                    Lịch <?= $nextMParts[0] === 'OUT_OF_ORDER' ? 'ngưng sử dụng' : 'bảo trì' ?>:
                    <strong><?= e(haFormatDate($nextMParts[1])) ?> – <?= e(haFormatDate($nextMParts[2])) ?></strong>
                </div>
                <?php endif; ?>

                <?php if (!empty($rm['Ghi_Chu'])): ?>
                <div style="font-size:11.8px;color:#475569;background:#f8fafc;border-radius:8px;padding:6px 9px;border:1px solid #e2e8f0">
                    <i class="fa-regular fa-note-sticky"></i> <?= e((string)$rm['Ghi_Chu']) ?>
                </div>
                <?php endif; ?>

                <?php if ($canWrite): ?>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:auto;padding-top:4px;border-top:1px dashed #e2e8f0">
                    <?php if ($isActive && $stCode === 'CLEANING'): ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>" style="margin:0;flex:1">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="mark_room_ready">
                        <input type="hidden" name="ma_phong" value="<?= $pid ?>">
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="width:100%;justify-content:center">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Đã dọn xong (Sẵn sàng)
                        </button>
                    </form>
                    <?php elseif ($isActive && $stCode === 'AVAILABLE'): ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>" style="margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="transition_room_status">
                        <input type="hidden" name="ma_phong" value="<?= $pid ?>">
                        <input type="hidden" name="target_status" value="CLEANING">
                        <button type="submit" class="ha-btn ha-btn--soft-amber ha-btn--sm" title="Chuyển sang trạng thái Đang dọn phòng">
                            <i class="fa-solid fa-broom"></i> Đang dọn
                        </button>
                    </form>
                    <?php endif; ?>

                    <?php if ($isActive):
                        $maintDefaultFrom = $todayYmd;
                        $maintDefaultTo   = $tomorrowYmd;
                        if ($stCode === 'OCCUPIED' && !empty($rm['Active_Ngay_Tra'])) {
                            $activeCoYmd = substr((string)$rm['Active_Ngay_Tra'], 0, 10);
                            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $activeCoYmd) && $activeCoYmd >= $todayYmd) {
                                $maintDefaultFrom = $activeCoYmd;
                                $nextCoTs = strtotime($activeCoYmd . ' +1 day');
                                $maintDefaultTo = $nextCoTs !== false ? date('Y-m-d', $nextCoTs) : $activeCoYmd;
                            }
                        }
                    ?>
                    <details style="width:100%">
                        <summary style="cursor:pointer;font-size:11.8px;font-weight:700;color:#0064d2;user-select:none">
                            <i class="fa-solid fa-screwdriver-wrench"></i> Lập lịch bảo trì / ngưng dùng (đồng bộ lịch tồn phòng)
                        </summary>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;flex-direction:column;gap:6px;margin-top:7px;padding:8px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="create_maintenance">
                            <input type="hidden" name="ma_phong" value="<?= $pid ?>">
                            <?php if ($stCode === 'OCCUPIED'): ?>
                            <div style="font-size:11.2px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:5px 8px;line-height:1.4">
                                <i class="fa-solid fa-circle-info"></i> Phòng đang có khách — chỉ lập lịch bảo trì cho khoảng ngày sau trả phòng<?= !empty($rm['Active_Ngay_Tra']) ? (' (' . e(haFormatDate((string)$rm['Active_Ngay_Tra'])) . ')') : '' ?>.
                            </div>
                            <?php endif; ?>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
                                <div>
                                    <label for="haMaintFrom_<?= $pid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#475569">Từ ngày</label>
                                    <input id="haMaintFrom_<?= $pid ?>" type="date" name="tu_ngay" required class="ha-input" style="padding:4px 6px;font-size:11.8px" value="<?= e($maintDefaultFrom) ?>">
                                </div>
                                <div>
                                    <label for="haMaintTo_<?= $pid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#475569">Đến ngày</label>
                                    <input id="haMaintTo_<?= $pid ?>" type="date" name="den_ngay" required class="ha-input" style="padding:4px 6px;font-size:11.8px" value="<?= e($maintDefaultTo) ?>">
                                </div>
                            </div>
                            <label for="haMaintType_<?= $pid ?>" class="sr-only">Loại khóa lịch phòng #<?= $pid ?></label>
                            <select id="haMaintType_<?= $pid ?>" name="loai_khoa" class="ha-select" style="padding:4px 6px;font-size:11.8px">
                                <option value="MAINTENANCE">Bảo trì định kỳ</option>
                                <option value="OUT_OF_ORDER">Ngưng sử dụng / Hư hỏng</option>
                            </select>
                            <label for="haMaintReason_<?= $pid ?>" class="sr-only">Lý do bảo trì phòng #<?= $pid ?></label>
                            <input id="haMaintReason_<?= $pid ?>" type="text" name="ly_do" required minlength="3" maxlength="255" class="ha-input" style="padding:4px 7px;font-size:11.8px" placeholder="Lý do bảo trì (VD: Sửa điều hòa, sơn tường...)">
                            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="justify-content:center">
                                <i class="fa-solid fa-lock"></i> Khóa lịch &amp; Trừ 1 tồn bảo trì
                            </button>
                        </form>
                    </details>
                    <?php endif; ?>

                    <details style="width:100%">
                        <summary style="cursor:pointer;font-size:11.6px;font-weight:700;color:#475569;user-select:none">
                            <i class="fa-solid fa-pen-to-square"></i> Sửa thông tin / Xóa phòng
                        </summary>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;flex-direction:column;gap:6px;margin-top:7px;padding:8px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="save_room">
                            <input type="hidden" name="ma_phong" value="<?= $pid ?>">
                            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px">
                                <div>
                                    <label for="haEditRmNum_<?= $pid ?>" class="sr-only">Số phòng</label>
                                    <input id="haEditRmNum_<?= $pid ?>" type="text" name="so_phong" required maxlength="30" class="ha-input" style="padding:4px 7px;font-size:11.8px" value="<?= e((string)$rm['So_Phong']) ?>" placeholder="Số phòng">
                                </div>
                                <div>
                                    <label for="haEditRmFloor_<?= $pid ?>" class="sr-only">Tầng</label>
                                    <input id="haEditRmFloor_<?= $pid ?>" type="text" name="tang" maxlength="20" class="ha-input" style="padding:4px 7px;font-size:11.8px" value="<?= e((string)($rm['Tang'] ?? '')) ?>" placeholder="Tầng">
                                </div>
                            </div>
                            <label for="haEditRmType_<?= $pid ?>" class="sr-only">Loại phòng</label>
                            <select id="haEditRmType_<?= $pid ?>" name="ma_loai_phong" class="ha-select" style="padding:4px 6px;font-size:11.8px">
                                <?php foreach ($roomTypes as $rtOpt): ?>
                                <option value="<?= (int)$rtOpt['Ma_Loai_Phong'] ?>" <?= (int)$rtOpt['Ma_Loai_Phong'] === (int)$rm['Ma_Loai_Phong'] ? 'selected' : '' ?>>
                                    <?= e((string)$rtOpt['Ten_Loai_Phong']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <label for="haEditRmZone_<?= $pid ?>" class="sr-only">Khu vực</label>
                            <input id="haEditRmZone_<?= $pid ?>" type="text" name="khu_vuc" maxlength="60" class="ha-input" style="padding:4px 7px;font-size:11.8px" value="<?= e((string)($rm['Khu_Vuc'] ?? '')) ?>" placeholder="Khu vực">
                            <label for="haEditRmNote_<?= $pid ?>" class="sr-only">Ghi chú phòng</label>
                            <input id="haEditRmNote_<?= $pid ?>" type="text" name="ghi_chu" maxlength="255" class="ha-input" style="padding:4px 7px;font-size:11.8px" value="<?= e((string)($rm['Ghi_Chu'] ?? '')) ?>" placeholder="Ghi chú">
                            <label for="haEditRmStatus_<?= $pid ?>" class="sr-only">Trạng thái hoạt động phòng</label>
                            <select id="haEditRmStatus_<?= $pid ?>" name="trang_thai" class="ha-select" style="padding:4px 6px;font-size:11.8px">
                                <option value="active" <?= $isActive ? 'selected' : '' ?>>Đang hoạt động</option>
                                <option value="inactive" <?= !$isActive ? 'selected' : '' ?>>Ngưng hoạt động</option>
                            </select>
                            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="justify-content:center">
                                <i class="fa-solid fa-floppy-disk"></i> Lưu thay đổi
                            </button>
                        </form>
                        <?php if ($stCode !== 'OCCUPIED'): ?>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="margin-top:6px">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="delete_room">
                            <input type="hidden" name="ma_phong" value="<?= $pid ?>">
                            <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" style="width:100%;justify-content:center" data-ha-confirm-title="Xóa / Ngưng phòng vật lý" data-ha-confirm="Xóa phòng <?= e((string)$rm['So_Phong']) ?>? (Nếu đã phát sinh lịch sử lưu trú, phòng sẽ tự động chuyển sang Ngưng hoạt động để bảo toàn dữ liệu đối soát.)">
                                <i class="fa-solid fa-trash-can"></i> Xóa / Ngưng phòng
                            </button>
                        </form>
                        <?php endif; ?>
                    </details>
                </div>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
    </section>
    </div>

    <!-- Pane 2: [W2-PMS-01] 2D Floor & Zone Matrix View (Tang x Khu_Vuc) -->
    <div id="pmsMatrixViewPane" role="tabpanel" aria-labelledby="pmsTabBtnMatrix" style="<?= $viewMode === 'matrix' ? '' : 'display:none' ?>">
        <section class="ha-card">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:14px">
                <div>
                    <h2 style="margin:0;font-size:15.5px;font-weight:800;color:#0f172a">
                        <i class="fa-solid fa-table-cells" style="color:#0284c7"></i> Sơ đồ tầng &amp; khu vực (2D) — <?= count($pmsMatrixFloors) ?> tầng · <?= count($physicalRooms) ?> phòng thực tế
                    </h2>
                    <p style="margin:3px 0 0;font-size:12.2px;color:#64748b">
                        Gom nhóm trực tiếp theo danh sách phòng vật lý thực tế (Tầng &times; Khu vực) · <?= $canWrite ? 'Có thể chuyển nhanh trạng thái dọn phòng trực tiếp.' : 'Chế độ chỉ xem dành cho Nhân viên vận hành.' ?>
                    </p>
                </div>
            </div>

            <?php foreach ($pmsMatrixFloors as $floorLabel => $zonesMap):
                $floorTotal = 0;
                $floorStCnt = ['trong' => 0, 'dang_o' => 0, 'dang_don' => 0, 'bao_tri' => 0];
                foreach ($zonesMap as $zList) {
                    foreach ($zList as $zr) {
                        $floorTotal++;
                        $mk = $pmsMapStatusToMatrixKey((string)($zr['Trang_Thai_Phong'] ?? 'AVAILABLE'));
                        if (isset($floorStCnt[$mk['slug']])) {
                            $floorStCnt[$mk['slug']]++;
                        }
                    }
                }
            ?>
            <div class="pms-floor-card">
                <div class="pms-floor-head">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <strong style="font-size:14.2px;color:#0f172a">
                            <i class="fa-solid fa-layer-group" style="color:#0284c7"></i> <?= e($floorLabel) ?>
                        </strong>
                        <span class="ha-badge ha-badge--slate"><?= $floorTotal ?> phòng</span>
                    </div>
                    <div style="display:flex;gap:5px;flex-wrap:wrap;font-size:11px">
                        <span class="ha-badge ha-badge--green">Trống: <?= $floorStCnt['trong'] ?></span>
                        <span class="ha-badge ha-badge--purple">Đang ở: <?= $floorStCnt['dang_o'] ?></span>
                        <span class="ha-badge ha-badge--amber">Đang dọn: <?= $floorStCnt['dang_don'] ?></span>
                        <span class="ha-badge ha-badge--blue">Bảo trì: <?= $floorStCnt['bao_tri'] ?></span>
                    </div>
                </div>

                <?php foreach ($zonesMap as $zoneLabel => $zoneRooms): ?>
                <div class="pms-zone-block">
                    <div class="pms-zone-title">
                        <i class="fa-solid fa-location-dot" style="color:#64748b"></i> <?= e($zoneLabel) ?> (<?= count($zoneRooms) ?>)
                    </div>
                    <div class="pms-matrix-grid">
                        <?php foreach ($zoneRooms as $mRm):
                            $mPid   = (int)$mRm['Ma_Phong'];
                            $mCode  = (string)$mRm['Trang_Thai_Phong'];
                            $mAct   = ((string)$mRm['Trang_Thai'] === 'active');
                            $mMeta  = $pmsMapStatusToMatrixKey($mCode);
                        ?>
                        <div class="pms-matrix-tile"
                             data-pms-status="<?= e($mMeta['slug']) ?>"
                             style="border:1.5px solid <?= !$mAct ? '#cbd5e1' : $mMeta['border'] ?>;background:<?= !$mAct ? '#f8fafc' : $mMeta['bg'] ?>">
                            <div style="display:flex;justify-content:space-between;align-items:center;gap:6px">
                                <strong style="font-size:14.5px;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e((string)$mRm['So_Phong']) ?></strong>
                                <span class="ha-badge <?= e($mMeta['badge']) ?>" style="font-size:10px;padding:1px 6px;white-space:nowrap"><?= e($mMeta['label']) ?></span>
                            </div>
                            <div style="font-size:11.4px;font-weight:700;color:#334155;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e((string)$mRm['Ten_Loai_Phong']) ?>">
                                <?= e((string)$mRm['Ten_Loai_Phong']) ?>
                            </div>
                            <?php if (!empty($mRm['Active_Ma_Dat_Phong'])): ?>
                            <div style="font-size:10.8px;color:#5b21b6;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e((string)$mRm['Active_Ten_Khach']) ?>">
                                <i class="fa-solid fa-user"></i> <?= e((string)$mRm['Active_Ten_Khach']) ?>
                            </div>
                            <?php elseif (!$mAct): ?>
                            <div style="font-size:10.6px;color:#64748b">Ngưng hoạt động</div>
                            <?php else: ?>
                            <div style="font-size:10.6px;color:#64748b"><?= e((string)($mRm['Ghi_Chu'] ?: 'Sẵn sàng điều phối')) ?></div>
                            <?php endif; ?>

                            <?php if ($canWrite && $mAct && ($mCode === 'CLEANING' || $mCode === 'AVAILABLE')): ?>
                            <form method="POST" action="<?= e($postActionUrl) ?>" style="margin:3px 0 0">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="ma_phong" value="<?= $mPid ?>">
                                <?php if ($mCode === 'CLEANING'): ?>
                                    <input type="hidden" name="action" value="mark_room_ready">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" style="width:100%;justify-content:center;padding:3px 6px;font-size:10.8px">
                                        <i class="fa-solid fa-check"></i> Dọn xong
                                    </button>
                                <?php else: ?>
                                    <input type="hidden" name="action" value="transition_room_status">
                                    <input type="hidden" name="target_status" value="CLEANING">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-amber" style="width:100%;justify-content:center;padding:3px 6px;font-size:10.8px">
                                        <i class="fa-solid fa-broom"></i> Chuyển dọn
                                    </button>
                                <?php endif; ?>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </section>
    </div>
    <?php endif; ?>

    <!-- Maintenance Blocks Table (PHONG_BAO_TRI_LICH) -->
    <?php if (!empty($maintenanceBlocks)): ?>
    <section class="ha-card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:12px;flex-wrap:wrap">
            <h2 style="margin:0;font-size:15.5px;font-weight:800;color:#0f172a">
                <i class="fa-solid fa-calendar-xmark" style="color:#dc2626"></i> Lịch bảo trì &amp; ngưng sử dụng phòng (<?= count($maintenanceBlocks) ?>)
            </h2>
            <span style="font-size:12px;color:#64748b">Đóng hoặc hủy lịch sẽ tự động hoàn trả 1 phòng khỏi trạng thái bảo trì trên lịch tồn phòng cho các ngày chưa qua.</span>
        </div>
        <div style="overflow-x:auto">
            <table class="ha-table" style="width:100%;border-collapse:collapse;font-size:12.6px">
                <thead>
                    <tr style="border-bottom:1.5px solid #e2e8f0;text-align:left;color:#475569">
                        <th style="padding:8px">Phòng</th>
                        <th style="padding:8px">Hạng phòng</th>
                        <th style="padding:8px">Thời gian</th>
                        <th style="padding:8px">Loại khóa</th>
                        <th style="padding:8px">Lý do</th>
                        <th style="padding:8px">Trạng thái</th>
                        <?php if ($canWrite): ?><th style="padding:8px;text-align:right">Thao tác</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($maintenanceBlocks as $blk):
                        $blkId = (int)$blk['Ma_Khoa_Bao_Tri'];
                        $blkSt = (string)$blk['Trang_Thai'];
                        $blkType = (string)$blk['Loai_Khoa'];
                    ?>
                    <tr style="border-bottom:1px solid #f1f5f9">
                        <td style="padding:8px;font-weight:800;color:#0f172a"><?= e((string)$blk['So_Phong']) ?></td>
                        <td style="padding:8px"><?= e((string)$blk['Ten_Loai_Phong']) ?></td>
                        <td style="padding:8px;white-space:nowrap"><?= e(haFormatDate((string)$blk['Tu_Ngay'])) ?> → <?= e(haFormatDate((string)$blk['Den_Ngay'])) ?></td>
                        <td style="padding:8px">
                            <span class="ha-badge <?= $blkType === 'OUT_OF_ORDER' ? 'ha-badge--red' : 'ha-badge--blue' ?>">
                                <?= $blkType === 'OUT_OF_ORDER' ? 'Ngưng sử dụng' : 'Bảo trì' ?>
                            </span>
                        </td>
                        <td style="padding:8px"><?= e((string)$blk['Ly_Do']) ?></td>
                        <td style="padding:8px">
                            <?php if ($blkSt === 'active'): ?>
                                <span class="ha-badge ha-badge--amber">Đang hiệu lực</span>
                            <?php elseif ($blkSt === 'completed'): ?>
                                <span class="ha-badge ha-badge--green">Đã hoàn tất</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--slate">Đã hủy</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($canWrite): ?>
                        <td style="padding:8px;text-align:right;white-space:nowrap">
                            <?php if ($blkSt === 'active'): ?>
                            <form method="POST" action="<?= e($postActionUrl) ?>" style="display:inline;margin:0">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="close_maintenance">
                                <input type="hidden" name="ma_khoa_bao_tri" value="<?= $blkId ?>">
                                <input type="hidden" name="target_status" value="completed">
                                <input type="hidden" name="room_next_status" value="AVAILABLE">
                                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="padding:4px 9px;font-size:11.5px">Hoàn tất</button>
                            </form>
                            <form method="POST" action="<?= e($postActionUrl) ?>" style="display:inline;margin:0">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="close_maintenance">
                                <input type="hidden" name="ma_khoa_bao_tri" value="<?= $blkId ?>">
                                <input type="hidden" name="target_status" value="cancelled">
                                <input type="hidden" name="room_next_status" value="AVAILABLE">
                                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" style="padding:4px 9px;font-size:11.5px">Hủy lịch</button>
                            </form>
                            <?php else: ?>
                            <span style="color:#94a3b8;font-size:11.5px">—</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>
<script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
document.addEventListener('DOMContentLoaded', function () {
    var btns = document.querySelectorAll('[data-pms-view-btn]');
    var listPane = document.getElementById('pmsListViewPane');
    var matrixPane = document.getElementById('pmsMatrixViewPane');
    var viewInput = document.getElementById('pmsFilterViewInput');
    if (!btns.length || !listPane || !matrixPane) return;

    function applyPmsView(mode) {
        var isMatrix = (mode === 'matrix');
        listPane.style.display = isMatrix ? 'none' : '';
        matrixPane.style.display = isMatrix ? '' : 'none';
        if (viewInput) viewInput.value = isMatrix ? 'matrix' : 'list';
        btns.forEach(function (b) {
            var active = (b.getAttribute('data-pms-view-btn') === (isMatrix ? 'matrix' : 'list'));
            b.classList.toggle('is-active', active);
            b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        if (window.history && typeof window.history.replaceState === 'function') {
            try {
                var u = new URL(window.location.href);
                if (isMatrix) u.searchParams.set('view', 'matrix');
                else u.searchParams.delete('view');
                window.history.replaceState(null, '', u.toString());
            } catch (e) {}
        }
    }

    btns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            applyPmsView(btn.getAttribute('data-pms-view-btn') || 'list');
        });
    });
});
</script>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
