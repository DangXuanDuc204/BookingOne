<?php
/**
 * admin/dat-phong/index.php
 * Quản lý đơn đặt phòng dành cho Chủ khách sạn/Đối tác (hotel_admin) & Quản trị viên (admin).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/booking-management-functions.php';
require_once __DIR__ . '/../../includes/booking-ops-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/data-scope-functions.php')) {
    require_once __DIR__ . '/../../includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$manageableHotels = getManageableHotelsForPartner($db, $userId, $userRole);
$allowedHotelMap  = [];
foreach ($manageableHotels as $_mh) {
    $allowedHotelMap[(int)$_mh['Ma_Khach_San']] = true;
}
$activeScopeHid   = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
$actionSuccess    = '';
$actionError      = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        if ($action === 'transition_status') {
            $res = transitionManagedBookingStatus(
                $db,
                $userId,
                $userRole,
                (int)($_POST['booking_id'] ?? 0),
                trim((string)($_POST['target_status'] ?? '')),
                trim((string)($_POST['ma_xac_nhan_khach_san'] ?? '')),
                trim((string)($_POST['ghi_chu_xac_nhan'] ?? ''))
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể cập nhật trạng thái đơn.';
            }
        } elseif ($action === 'reject_booking') {
            $res = rejectManagedBooking(
                $db,
                $userId,
                $userRole,
                (int)($_POST['booking_id'] ?? 0),
                trim((string)($_POST['ly_do_tu_choi'] ?? ''))
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể từ chối đơn.';
            }
        } elseif ($action === 'mark_no_show') {
            $res = executeNoShowHandling($db, $userId, $userRole, (int)($_POST['booking_id'] ?? 0), trim((string)($_POST['ly_do_no_show'] ?? '')));
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể xử lý No-Show.';
            }
        } elseif ($action === 'release_expired_hold') {
            $res = releaseManagedExpiredBookingHoldById(
                $db,
                $userId,
                $userRole,
                (int)($_POST['booking_id'] ?? 0),
                [
                    'allow_protected_override' => !empty($_POST['allow_protected_override']),
                    'override_reason'          => trim((string)($_POST['override_reason'] ?? '')),
                ]
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể giải phóng giữ chỗ quá hạn.';
            }
        } elseif ($action === 'sweep_expired_holds' || $action === 'controlled_hold_release') {
            if (!in_array($userRole, ['admin', 'super_admin'], true)) {
                http_response_code(403);
                $actionError = 'Chỉ Quản trị viên Tổng mới có quyền quét và giải phóng giữ chỗ quá hạn hàng loạt.';
            } else {
                $holdMode       = trim((string)($_POST['hold_mode'] ?? ($action === 'controlled_hold_release' ? 'preview' : 'execute')));
                $isDryRun       = ($holdMode !== 'execute');
                $reqSweepHid    = isset($_POST['hotel_id']) ? (int)$_POST['hotel_id'] : 0;
                $reqLimit       = max(1, min(50, (int)($_POST['hold_limit'] ?? 50)));
                $allowOverride  = !empty($_POST['allow_protected_override']);
                $overrideReason = trim((string)($_POST['override_reason'] ?? ''));

                $sweepRes = releaseManagedExpiredBookingHoldsScoped(
                    $db,
                    $userId,
                    $userRole,
                    $reqSweepHid,
                    $reqLimit,
                    [
                        'dry_run'                  => $isDryRun,
                        'trigger_source'           => $isDryRun ? 'admin_ui_preview' : 'admin_manual_controlled',
                        'allow_protected_override' => $allowOverride,
                        'override_reason'          => $overrideReason,
                    ]
                );
                if (!empty($sweepRes['success'])) {
                    $actionSuccess = (string)$sweepRes['message'];
                    if ($isDryRun) {
                        $postedHoldPreview = $sweepRes;
                    }
                } else {
                    if (!empty($sweepRes['http_status']) && (int)$sweepRes['http_status'] >= 400) {
                        http_response_code((int)$sweepRes['http_status']);
                    }
                    $actionError = $sweepRes['message'] ?? 'Không thể quét giữ chỗ quá hạn.';
                }
            }
        } else {
            http_response_code(400);
            $actionError = 'Thao tác không được hỗ trợ.';
        }
    }
}

$rawHotelId = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
if ($rawHotelId > 0 && !isset($allowedHotelMap[$rawHotelId])) {
    renderBookingOne403Page('Bạn không có quyền xem đơn đặt phòng của khách sạn #' . $rawHotelId . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/dat-phong/', 'Quay về Đơn đặt phòng');
}

// [BC163] Phân tách phạm vi dữ liệu chuẩn hóa — mặc định 'operational' (Vận hành hiện tại)
$rawScopeInput = isset($_GET['data_scope'])
    ? trim((string)$_GET['data_scope'])
    : (isset($_GET['scope']) ? trim((string)$_GET['scope']) : '');
if (strtolower($rawScopeInput) === 'public') {
    $rawScopeInput = 'operational';
}
$dataScope = function_exists('boResolveScopeForRole')
    ? boResolveScopeForRole($rawScopeInput, $userRole, 'operational')
    : (function_exists('boNormalizeDataScope')
        ? boNormalizeDataScope($rawScopeInput, 'operational')
        : 'operational');
$scopeMeta = function_exists('boGetDataScopeMeta')
    ? boGetDataScopeMeta($dataScope, 'operational')
    : ['key' => $dataScope, 'label' => 'Vận hành hiện tại', 'short_label' => 'Vận hành', 'badge_class' => 'ha-badge--green', 'description' => ''];
$scopeCounts = getManagedBookingsScopeCounts($db, $userId, $userRole, $rawHotelId);

$filters = [
    'hotel_id'     => $rawHotelId,
    'booking_code' => trim((string)($_GET['booking_code'] ?? '')),
    'stay_date'    => trim((string)($_GET['stay_date'] ?? '')),
    'status'       => trim((string)($_GET['status'] ?? '')),
    'data_scope'   => $dataScope,
];

$bookings     = getManagedBookingsList($db, $userId, $userRole, $filters);
$bkHotelIds   = array_map(static fn($b) => (int)($b['Ma_Khach_San'] ?? 0), $bookings);
$bkCoverMap   = getHotelCoverImageMap($db, array_merge(array_keys($allowedHotelMap), $bkHotelIds));
$transitions  = getPartnerBookingTransitions();
$sweepHistory = getHoldSweepRunHistory($db, 10);
$scopeAlertIds = $rawHotelId > 0 ? [$rawHotelId] : array_keys($allowedHotelMap);
$bookingAlertsSummary = getHotelBookingAlertsSummary($db, $scopeAlertIds, null, isHotelAdmin() ? null : $dataScope);
$holdPreviewLimit = max(1, min(50, (int)($_REQUEST['hold_limit'] ?? 50)));
$holdPreview = isset($postedHoldPreview) && is_array($postedHoldPreview)
    ? $postedHoldPreview
    : previewExpiredBookingHolds($db, [
        'hotel_ids'  => $rawHotelId > 0 ? [$rawHotelId] : [],
        'limit'      => $holdPreviewLimit,
        'actor_role' => $userRole,
    ]);
$expandHoldPreview = isset($postedHoldPreview) || ((string)($_GET['preview_holds'] ?? '') === '1');

$viewId     = (int)($_REQUEST['view_id'] ?? ($_POST['booking_id'] ?? 0));
$detailData = null;
if ($viewId > 0) {
    $detailRes = getManagedBookingDetail($db, $userId, $userRole, $viewId);
    if (!empty($detailRes['allowed'])) {
        $detailData = $detailRes;
    } elseif ($actionError === '' && !empty($detailRes['http_status']) && (int)$detailRes['http_status'] >= 400) {
        http_response_code((int)$detailRes['http_status']);
        $actionError = $detailRes['message'];
    }
}

// [BC172 / AI-P1-01 / DEF-HADM-01] Batch-load booked services (DATPHONG_DICHVU + DICHVU) for BOTH Hotel Admin & Admin Tổng list tables
$dpServicesMap = [];
if (!empty($bookings)) {
    $dpBids = array_values(array_unique(array_filter(array_map(
        static fn(array $r): int => (int)($r['Ma_Dat_Phong'] ?? 0),
        $bookings
    ))));
    if (!empty($dpBids)) {
        $dpInSql = implode(',', $dpBids);
        try {
            $stDpSvc = $db->query("
                SELECT dpdv.Ma_Dat_Phong, dpdv.Ma_Dich_Vu, dpdv.So_Luong, dpdv.Don_Gia, dpdv.Thanh_Tien,
                       dv.Ten_Dich_Vu
                FROM DATPHONG_DICHVU dpdv
                JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                WHERE dpdv.Ma_Dat_Phong IN ({$dpInSql})
                ORDER BY dpdv.Ma_Dat_Phong ASC, dpdv.Ma_DP_Dich_Vu ASC
            ");
            foreach ($stDpSvc->fetchAll(PDO::FETCH_ASSOC) as $svRow) {
                $dpServicesMap[(int)$svRow['Ma_Dat_Phong']][] = $svRow;
            }
        } catch (Throwable $e) {
            $dpServicesMap = [];
        }
    }
}

$pageTitle = (isHotelAdmin() ? 'Quản lý booking và thanh toán' : 'Quản lý đơn đặt phòng') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/booking.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

$fmtMoney = static fn($v): string => function_exists('admFormatMoney') ? admFormatMoney($v) : formatPrice((float)$v);
$fmtNum   = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT    = static fn(?string $v): string => function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');
$fmtDate  = static fn(?string $v): string => function_exists('admFormatDate') ? admFormatDate($v) : ($v ? dateVN($v) : '—');

$bkKpi = ['total' => count($bookings), 'pending' => 0, 'confirmed' => 0, 'inhouse_done' => 0, 'cancelled' => 0];
foreach ($bookings as $_bItem) {
    $_st = (string)($_bItem['Trang_Thai_Dat_Phong'] ?? '');
    if ($_st === 'cho_xac_nhan') $bkKpi['pending']++;
    elseif ($_st === 'da_xac_nhan') $bkKpi['confirmed']++;
    elseif (in_array($_st, ['da_nhan_phong', 'da_tra_phong'], true)) $bkKpi['inhouse_done']++;
    elseif (in_array($_st, ['da_huy', 'khong_den', 'no_show'], true)) $bkKpi['cancelled']++;
}
$bkPage       = max(1, is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1);
$bkPerPage    = 20;
$bkTotalRows  = count($bookings);
$bkTotalPages = max(1, (int)ceil($bkTotalRows / $bkPerPage));
if ($bkPage > $bkTotalPages) {
    $bkPage = $bkTotalPages;
}
$pagedBookings = array_slice($bookings, ($bkPage - 1) * $bkPerPage, $bkPerPage);
$scopeBaseQuery = array_filter([
    'booking_code' => $filters['booking_code'],
    'stay_date'    => $filters['stay_date'],
    'status'       => $filters['status'],
], static fn($v) => $v !== '' && $v !== 0);
$scopeSwitcherTabs = [
    'operational'     => ['label' => 'Vận hành hiện tại', 'count' => (int)($scopeCounts['operational'] ?? 0)],
    'historical_demo' => ['label' => 'Lịch sử mẫu',       'count' => (int)($scopeCounts['historical_demo'] ?? 0)],
    'all'             => ['label' => 'Toàn bộ dữ liệu',   'count' => (int)($scopeCounts['all'] ?? 0)],
];
if (!isset($scopeSwitcherTabs[$dataScope])) {
    $scopeSwitcherTabs[$dataScope] = [
        'label' => (string)($scopeMeta['label'] ?? $dataScope),
        'count' => (int)($scopeCounts[$dataScope] ?? count($bookings)),
    ];
}
$hotelDropdownOptions = array_values(array_filter($manageableHotels, static function (array $h) use ($dataScope, $rawHotelId): bool {
    $hid = (int)($h['Ma_Khach_San'] ?? 0);
    if ($hid === $rawHotelId && $rawHotelId > 0) {
        return true;
    }
    $isHidden = ((int)($h['An_Danh_Muc_Chinh'] ?? 0) === 1);
    $st = (string)($h['Trang_Thai'] ?? '');
    if ($dataScope === 'operational') {
        return !$isHidden && $st === 'active';
    }
    if ($dataScope === 'historical_demo') {
        return $isHidden && $st === 'active';
    }
    return true;
}));
$curViewQuerySuffix = '&data_scope=' . urlencode($dataScope) . ($rawHotelId > 0 ? ('&hotel_id=' . $rawHotelId) : '');
?>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-calendar-check"></i> QUẢN LÝ ĐẶT PHÒNG · <?= e(mb_strtoupper((string)($scopeMeta['label'] ?? 'VẬN HÀNH HIỆN TẠI'), 'UTF-8')) ?></span>
            <h1>Quản lý Đơn đặt phòng Toàn hệ thống</h1>
            <p>
                Theo dõi, tra cứu chi tiết, xác nhận mã đặt phòng khách sạn, nhận/trả phòng, xử lý quá hạn giữ chỗ và kiểm soát toàn bộ vòng đời đơn đặt phòng.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a href="#controlled-hold-panel" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-shield-halved"></i> Quét &amp; giải phóng giữ chỗ quá hạn (có xem trước)
                <span class="ha-badge <?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'ha-badge--red' : 'ha-badge--amber' ?>" style="margin-left:4px">
                    <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đủ ĐK · <?= (int)($holdPreview['protected_skipped_count'] ?? 0) ?> bảo vệ
                </span>
            </a>
            <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                <i class="fa-solid fa-headset"></i> Hỗ trợ hủy / đổi đơn
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><div><?= e($actionSuccess) ?></div></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><div><?= e($actionError) ?></div></div><?php endif; ?>
    <?php endif; ?>

    <!-- [BC163] Bộ chuyển phạm vi dữ liệu: Vận hành hiện tại (mặc định) / Lịch sử mẫu / Toàn bộ dữ liệu -->
    <section class="ha-card ha-card--tight" aria-label="Phạm vi dữ liệu đơn đặt phòng">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12.4px;font-weight:800;color:#334155"><i class="fa-solid fa-layer-group" style="color:#2563eb;margin-right:4px"></i>Phạm vi dữ liệu:</span>
                <div class="ha-pill-tabs">
                    <?php foreach ($scopeSwitcherTabs as $sk => $sm):
                        $tabQs = http_build_query(array_merge($scopeBaseQuery, ['data_scope' => $sk]));
                    ?>
                    <a href="<?= BASE_URL ?>admin/dat-phong/?<?= e($tabQs) ?>" class="ha-pill-tab <?= $dataScope === $sk ? 'is-active' : '' ?>">
                        <?= e($sm['label']) ?> (<?= $fmtNum($sm['count']) ?>)
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="font-size:12px;color:#475569;max-width:520px">
                <?= e((string)($scopeMeta['description'] ?? 'Mặc định hiển thị đơn vận hành hiện tại, tách riêng kho lịch sử mẫu.')) ?>
            </div>
        </div>
    </section>

    <section class="adm-stat-strip-4">
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Đơn đang hiển thị</span><i class="fa-solid fa-calendar-check" style="color:#2563eb"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($bkKpi['total']) ?></div>
            <div class="ha-kpi-accent-sub">Theo bộ lọc hiện tại</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Chờ xác nhận</span><i class="fa-solid fa-hourglass-half" style="color:#d97706"></i></div>
            <div class="ha-kpi-accent-val" style="color:#d97706"><?= $fmtNum($bkKpi['pending']) ?></div>
            <div class="ha-kpi-accent-sub">Cần nhập mã XN hoặc xử lý quá hạn</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Đã xác nhận / Lưu trú</span><i class="fa-solid fa-bed" style="color:#15803d"></i></div>
            <div class="ha-kpi-accent-val" style="color:#15803d"><?= $fmtNum($bkKpi['confirmed'] + $bkKpi['inhouse_done']) ?></div>
            <div class="ha-kpi-accent-sub"><?= $bkKpi['confirmed'] ?> đã XN · <?= $bkKpi['inhouse_done'] ?> lưu trú/hoàn tất</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Đã hủy / Không đến</span><i class="fa-solid fa-ban" style="color:#dc2626"></i></div>
            <div class="ha-kpi-accent-val" style="color:#dc2626"><?= $fmtNum($bkKpi['cancelled']) ?></div>
            <div class="ha-kpi-accent-sub">Đã đóng vòng đời đơn</div>
        </div>
    </section>

    <?php if (!empty($bookingAlertsSummary['alerts']) && function_exists('admRenderAlertStack')): ?>
        <?= admRenderAlertStack($bookingAlertsSummary['alerts'], [
            'heading'     => 'Cảnh báo vòng đời đơn đặt phòng',
            'max_visible' => 3,
        ]) ?>
    <?php endif; ?>

    <!-- [BC162] Quét & giải phóng giữ chỗ quá hạn có xem trước (Admin Tổng) -->
    <section id="controlled-hold-panel" class="ha-card ha-card--tight" style="border-color:#bfdbfe;background:#f8fbff">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <h2 class="ha-card-title" style="font-size:15.5px">
                    <i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i>
                    Quét &amp; giải phóng giữ chỗ quá hạn (có xem trước)
                </h2>
                <p class="ha-card-sub" style="margin-top:2px">
                    Chỉ Quản trị viên Tổng được giải phóng hàng loạt (tối đa <?= (int)($holdPreview['max_limit'] ?? 50) ?> đơn/lượt, có khóa chống chạy trùng). Đơn đã cọc/thanh toán và danh sách đơn bảo vệ được khóa an toàn; lịch quét tự động máy chủ hiện <strong title="Windows Task Scheduler \BookingOne_ReleaseExpiredHolds = Disabled">đang tắt (chờ duyệt thương mại)</strong>.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge <?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'ha-badge--red' : 'ha-badge--green' ?>">
                    Đủ ĐK tự giải phóng: <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn (<?= (int)($holdPreview['eligible_rooms_total'] ?? 0) ?> phòng)
                </span>
                <span class="ha-badge ha-badge--amber" title="Danh sách bảo vệ: #<?= e(implode(', #', (array)($holdPreview['protected_booking_ids'] ?? []))) ?>">
                    <i class="fa-solid fa-shield-halved"></i> Khóa bảo vệ: <?= (int)($holdPreview['protected_skipped_count'] ?? 0) ?> đơn
                </span>
                <span class="ha-badge ha-badge--blue">
                    <i class="fa-solid fa-lock"></i> Đã cọc/TT bảo vệ tuyệt đối: <?= (int)($holdPreview['paid_protected_count'] ?? 0) ?> đơn
                </span>
            </div>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:10px">
            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>&preview_holds=1#controlled-hold-panel" style="display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="controlled_hold_release">
                <input type="hidden" name="hold_mode" value="preview">
                <input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>">
                <label class="ha-label" for="dpHoldLimit" style="margin:0">Giới hạn lượt:</label>
                <select id="dpHoldLimit" name="hold_limit" class="ha-select" style="width:auto;padding:5px 10px">
                    <?php foreach ([10, 25, 50] as $limOpt): ?>
                    <option value="<?= $limOpt ?>" <?= $holdPreviewLimit === $limOpt ? 'selected' : '' ?>><?= $limOpt ?> đơn</option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-magnifying-glass"></i> Xem trước ngay (0 ghi dữ liệu)
                </button>
            </form>

            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>#controlled-hold-panel"
                  style="display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center"
                  data-adm-confirm="Thực thi giải phóng <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn giữ chỗ quá hạn đủ điều kiện (KHÔNG đụng đơn bảo vệ hoặc đơn đã cọc/thanh toán)?"
                  data-adm-confirm-title="Giải phóng giữ chỗ quá hạn có kiểm soát"
                  data-adm-confirm-tone="danger">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="controlled_hold_release">
                <input type="hidden" name="hold_mode" value="execute">
                <input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>">
                <input type="hidden" name="hold_limit" value="<?= (int)$holdPreviewLimit ?>">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" <?= ((int)($holdPreview['eligible_count'] ?? 0) === 0) ? 'disabled style="opacity:.6;cursor:not-allowed"' : '' ?>>
                    <i class="fa-solid fa-broom"></i> Giải phóng <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn đủ điều kiện
                </button>
            </form>
        </div>

        <details <?= $expandHoldPreview ? 'open' : '' ?>>
            <summary style="cursor:pointer;font-size:12.6px;font-weight:700;color:#1e3a8a">
                Chi tiết đối chiếu xem trước (<?= (int)($holdPreview['scanned_total'] ?? 0) ?> đơn hết hạn giữ chỗ được kiểm tra lúc <?= e($fmtDT((string)($holdPreview['reference_now'] ?? ''))) ?>)
            </summary>
            <?php
            $previewRowsAll = array_merge(
                (array)($holdPreview['eligible_items'] ?? []),
                (array)($holdPreview['protected_items'] ?? []),
                (array)($holdPreview['paid_blocked_items'] ?? []),
                (array)($holdPreview['confirmed_blocked_items'] ?? [])
            );
            ?>
            <?php if (empty($previewRowsAll)): ?>
                <div style="font-size:12.4px;color:#475569;padding:10px 4px">Hiện không có đơn chờ xác nhận nào quá hạn giữ chỗ trong phạm vi đang chọn.</div>
            <?php else: ?>
            <div class="ha-table-wrap" style="margin-top:8px">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th style="width:140px">Đơn đặt phòng</th>
                            <th>Khách sạn &amp; Lưu trú</th>
                            <th style="width:130px">Hạn giữ chỗ</th>
                            <th style="width:130px">Thanh toán</th>
                            <th style="width:170px">Quyết định bảo vệ</th>
                            <th>Lý do chi tiết</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previewRowsAll as $piRow):
                            $dec = (string)($piRow['decision'] ?? '');
                            $decBadge = match ($dec) {
                                'eligible'                  => '<span class="ha-badge ha-badge--red"><i class="fa-solid fa-unlock"></i> Đủ ĐK giải phóng</span>',
                                'protected_locked'          => '<span class="ha-badge ha-badge--amber"><i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ (Khóa)</span>',
                                'blocked_paid_or_deposited' => '<span class="ha-badge ha-badge--green"><i class="fa-solid fa-lock"></i> Đã cọc/TT (Bảo vệ)</span>',
                                default                     => '<span class="ha-badge ha-badge--blue"><i class="fa-solid fa-lock"></i> Đã xác nhận</span>',
                            };
                        ?>
                        <tr>
                            <td>
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$piRow['booking_id'] ?>" style="font-weight:800;color:#1d4ed8;text-decoration:none">
                                    #<?= (int)$piRow['booking_id'] ?> · <?= e((string)$piRow['booking_code']) ?>
                                </a>
                            </td>
                            <td>
                                <strong><?= e((string)$piRow['hotel_name']) ?></strong>
                                <div style="font-size:11.6px;color:#475569">
                                    <?= e((string)$piRow['room_summary']) ?> · <?= e($fmtDate((string)$piRow['checkin'])) ?> → <?= e($fmtDate((string)$piRow['checkout'])) ?>
                                </div>
                            </td>
                            <td class="adm-nowrap"><?= e($fmtDT((string)$piRow['hold_expires_at'])) ?></td>
                            <td class="adm-nowrap">
                                <strong><?= $fmtMoney((float)$piRow['total_amount']) ?></strong>
                                <div style="font-size:11.4px;color:#15803d">Đã thu: <?= $fmtMoney((float)$piRow['confirmed_paid']) ?></div>
                            </td>
                            <td><?= $decBadge ?></td>
                            <td style="font-size:12px;color:#334155;white-space:normal">
                                <div><?= e((string)$piRow['reason']) ?></div>
                                <?php if ($dec !== 'blocked_paid_or_deposited' && $dec !== 'blocked_confirmed' && (!empty($piRow['stock_release_preview']) || !empty($piRow['pending_tx_impact']))):
                                    $impParts = [];
                                    if (!empty($piRow['room_nights_impact'])) {
                                        $impParts[] = '+' . (int)$piRow['room_nights_impact'] . ' đêm phòng trả kho';
                                    }
                                    if (!empty($piRow['stock_release_preview'][0])) {
                                        $sp0 = $piRow['stock_release_preview'][0];
                                        $impParts[] = 'Ngày ' . $fmtDate((string)$sp0['ngay_luu_tru']) . ': ' . (int)$sp0['before_con_trong'] . '→' . (int)$sp0['projected_after_con_trong'] . ' trống';
                                    }
                                    if (!empty($piRow['pending_tx_ids'])) {
                                        $impParts[] = 'Đóng GD chờ #' . implode(', #', (array)$piRow['pending_tx_ids']);
                                    }
                                ?>
                                <div style="font-size:11.3px;color:#0369a1;margin-top:3px">
                                    <strong>Dự kiến nếu duyệt giải phóng:</strong> <?= e(implode(' · ', $impParts)) ?>
                                </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </details>
    </section>

    <?php if (empty($manageableHotels)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Chưa có khách sạn trong phạm vi quản lý', 'Tài khoản hiện chưa có cơ sở lưu trú nào thuộc quyền quản lý.', 'fa-calendar-xmark')
            : '<div class="ha-empty"><p>Chưa có khách sạn thuộc quyền quản lý.</p></div>' ?>
    </section>
    <?php else: ?>

    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/dat-phong/" class="adm-filter-bar adm-filter-bar--5">
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="dpHotel">Khách sạn</label>
                <select id="dpHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả trong phạm vi (<?= count($hotelDropdownOptions) ?>)</option>
                    <?php foreach ($hotelDropdownOptions as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$h['Ten_Khach_San'], 0, 38, '...', 'UTF-8')) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dpCode">Mã đơn / Tên khách</label>
                <input id="dpCode" type="text" name="booking_code" placeholder="VD: BK2026..." value="<?= e($filters['booking_code']) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dpStayDate">Ngày lưu trú</label>
                <input id="dpStayDate" type="date" name="stay_date" value="<?= e($filters['stay_date']) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dpStatus">Trạng thái đơn</label>
                <select id="dpStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach (['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'da_huy'] as $stCode):
                        $stMeta = getPartnerBookingStatusMeta($stCode);
                    ?>
                    <option value="<?= e($stCode) ?>" <?= $filters['status'] === $stCode ? 'selected' : '' ?>><?= e($stMeta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
            </div>
        </form>
    </section>

    <?php if ($detailData):
        $dp       = $detailData['booking'];
        $payInfo  = $detailData['pay_info'];
        $nextOpts = $transitions[(string)$dp['Trang_Thai_Dat_Phong']] ?? [];
    ?>
    <section class="ha-card" style="border:1.5px solid #93c5fd">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-file-invoice"></i> CHI TIẾT ĐƠN ĐẶT PHÒNG</span>
                <h2 class="ha-card-title">Đơn <?= e($dp['Ma_Don_Dat_Phong']) ?> (#<?= (int)$dp['Ma_Dat_Phong'] ?>)</h2>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <?php if (!empty($detailData['lifecycle']['is_protected_booking'])): ?>
                <span class="ha-badge ha-badge--amber" title="<?= e((string)($detailData['lifecycle']['protected_hold_note'] ?? '')) ?>">
                    <i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ
                </span>
                <?php endif; ?>
                <?= function_exists('admRenderStatusBadge')
                    ? admRenderStatusBadge('booking', (string)$dp['Trang_Thai_Dat_Phong'])
                    : '<span class="ha-badge ha-badge--blue">' . e((string)$dp['Trang_Thai_Dat_Phong']) . '</span>' ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft ha-btn--sm">Đóng chi tiết</a>
            </div>
        </div>

        <div class="ha-grid-3" style="margin-bottom:14px">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin khách hàng</div>
                <div class="ha-field-val" style="font-weight:700"><?= e($dp['Ten_Nguoi_Lien_He']) ?></div>
                <div style="font-size:12.4px;color:#475569;margin-top:4px">
                    SĐT: <?= e($dp['So_Dien_Thoai_Lien_He']) ?><br>
                    Email: <?= e((string)($dp['Email_Lien_He'] ?? '—')) ?>
                </div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Lưu trú &amp; Phòng</div>
                <div style="display:flex;align-items:center;gap:8px;margin:4px 0">
                    <?= renderAdminHotelThumbHtml($bkCoverMap[(int)($dp['Ma_Khach_San'] ?? 0)] ?? null, (string)$dp['Ten_Khach_San'], 48, 34) ?>
                    <strong><?= e($dp['Ten_Khach_San']) ?></strong>
                </div>
                <div style="font-size:12.4px;color:#334155;line-height:1.55">
                    <?php foreach ($detailData['rooms'] as $rm): ?>
                    <?= e($rm['Ten_Loai_Phong']) ?> × <?= (int)$rm['So_Luong_Phong'] ?> phòng<br>
                    <?php endforeach; ?>
                    Thời gian: <strong><?= e($fmtDate((string)$dp['Ngay_Nhan_Phong'])) ?> → <?= e($fmtDate((string)$dp['Ngay_Tra_Phong'])) ?></strong> (<?= (int)$dp['So_Dem'] ?> đêm)<br>
                    Mã xác nhận KS:
                    <?php if (!empty($dp['Ma_Xac_Nhan_Khach_San'])): ?>
                        <span class="ha-badge ha-badge--blue"><?= e($dp['Ma_Xac_Nhan_Khach_San']) ?></span>
                    <?php else: ?>
                        <span style="color:#d97706;font-weight:700">Chưa có mã xác nhận</span>
                    <?php endif; ?>
                    <?php if (!empty($dp['Ghi_Chu_Xac_Nhan_Khach_San'])): ?>
                    <br>Ghi chú xử lý: <strong><?= e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) : (string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($dp['Thoi_Han_Giu_Cho'])): ?>
                    <br>Hạn giữ chỗ: <strong><?= e($fmtDT((string)$dp['Thoi_Han_Giu_Cho'])) ?></strong>
                    <?php if (!empty($dp['Da_Giai_Phong_Giu_Cho'])): ?>
                        <span class="ha-badge ha-badge--red">Đã giải phóng quá hạn</span>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php
                $dpTongTien  = round((float)($payInfo['tong_phai_thanh_toan'] ?? ($dp['Tong_Tien'] ?? 0)), 2);
                $dpTamTinh   = round((float)($dp['Tam_Tinh'] ?? 0), 2);
                $dpSvcTotal  = 0.0;
                foreach ((array)($detailData['services'] ?? []) as $_svItem) {
                    $dpSvcTotal += (float)($_svItem['Thanh_Tien'] ?? 0);
                }
                $dpSvcTotal  = round($dpSvcTotal, 2);
                $dpDiscount  = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);
                $dpStoredTax = isset($dp['Thue_Phi']) ? round(max(0.0, (float)$dp['Thue_Phi']), 2) : 0.0;
                $dpResidTax  = ($dpTamTinh > 0.01)
                    ? round($dpTongTien - ($dpTamTinh + $dpSvcTotal - $dpDiscount), 2)
                    : $dpStoredTax;
                $dpTaxShow   = ($dpStoredTax > 0.01 && abs($dpStoredTax - $dpResidTax) <= 1.0)
                    ? $dpStoredTax
                    : max(0.0, $dpResidTax);
            ?>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thanh toán (Chỉ đọc)</div>
                <div style="font-size:12.6px;color:#334155;line-height:1.6">
                    <div style="margin-bottom:6px">
                        Trạng thái: <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)($payInfo['status'] ?? '')) : e((string)$payInfo['label']) ?>
                    </div>
                    <div style="border-top:1px dashed #cbd5e1;padding-top:6px;margin-bottom:6px;display:flex;flex-direction:column;gap:2px;font-size:12.2px">
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Tiền phòng (Tạm tính):</span>
                            <strong><?= $fmtMoney($dpTamTinh) ?></strong>
                        </div>
                        <?php if ($dpSvcTotal > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Dịch vụ đi kèm:</span>
                            <strong><?= $fmtMoney($dpSvcTotal) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php if ($dpDiscount > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#15803d">Giảm giá<?= !empty($dp['Ma_Code_Giam_Gia']) ? ' (' . e((string)$dp['Ma_Code_Giam_Gia']) . ')' : '' ?>:</span>
                            <strong style="color:#15803d">-<?= $fmtMoney($dpDiscount) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php if ($dpTaxShow > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Thuế VAT &amp; phí:</span>
                            <strong><?= $fmtMoney($dpTaxShow) ?></strong>
                        </div>
                        <?php endif; ?>
                        <div style="display:flex;justify-content:space-between;gap:8px;border-top:1px solid #e2e8f0;margin-top:3px;padding-top:4px;font-size:12.8px">
                            <span style="font-weight:700;color:#0f172a">Tổng thanh toán:</span>
                            <strong style="color:#0f172a"><?= $fmtMoney($dpTongTien) ?></strong>
                        </div>
                    </div>
                    <?php if (($payInfo['so_tien_can_coc'] ?? 0) > 0 && ($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit'): ?>
                    Mức cọc: <strong style="color:#1d4ed8"><?= $fmtMoney($payInfo['so_tien_can_coc']) ?></strong><br>
                    <?php endif; ?>
                    Đã thu: <strong style="color:#15803d"><?= $fmtMoney($payInfo['da_thanh_toan']) ?></strong> ·
                    <?php if (($payInfo['tra_du'] ?? 0) > 0): ?>
                    Trả dư: <strong style="color:#0284c7"><?= $fmtMoney($payInfo['tra_du']) ?></strong>
                    <?php else: ?>
                    Còn lại: <strong style="color:#ea580c"><?= $fmtMoney($payInfo['con_lai']) ?></strong>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($detailData['services'])): ?>
        <div style="margin-bottom:14px;font-size:12.8px">
            <strong>Dịch vụ đi kèm:</strong>
            <?php foreach ($detailData['services'] as $sv): ?>
            <span class="ha-badge ha-badge--slate" style="margin:4px 4px 0 0">
                <?= e($sv['Ten_Dich_Vu']) ?> × <?= (int)$sv['So_Luong'] ?> (<?= (float)$sv['Thanh_Tien'] == 0.0 ? 'Miễn phí' : $fmtMoney((float)$sv['Thanh_Tien']) ?>)
            </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($nextOpts)):
            $lc = $detailData['lifecycle'] ?? evaluateBookingLifecycleState($db, $dp, $payInfo);
        ?>
        <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:12px;border-top:1px solid #edf2f7;align-items:center">
            <?php foreach ($nextOpts as $nextCode => $nextLabel):
                $canRunNext = match ($nextCode) {
                    'da_xac_nhan'   => !empty($lc['can_confirm']),
                    'da_nhan_phong' => !empty($lc['can_checkin']),
                    'da_tra_phong'  => !empty($lc['can_checkout']),
                    default         => true,
                };
                $blockWhy = match ($nextCode) {
                    'da_xac_nhan'   => (string)($lc['confirm_block_reason'] ?? ''),
                    'da_nhan_phong' => (string)($lc['checkin_block_reason'] ?? ''),
                    'da_tra_phong'  => (string)($lc['checkout_block_reason'] ?? ''),
                    default         => '',
                };
            ?>
            <?php if ($canRunNext): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="transition_status">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <input type="hidden" name="target_status" value="<?= e($nextCode) ?>">
                <?php if ($nextCode === 'da_xac_nhan'): ?>
                <input type="text" name="ma_xac_nhan_khach_san" required minlength="4" maxlength="80"
                       placeholder="Nhập Mã xác nhận KS *" value="<?= e((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? '')) ?>"
                       class="ha-input" style="width:220px;padding:7px 10px">
                <input type="text" name="ghi_chu_xac_nhan" maxlength="255" placeholder="Ghi chú xác nhận (tùy chọn)"
                       class="ha-input" style="width:200px;padding:7px 10px">
                <?php endif; ?>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> <?= e($nextLabel) ?></button>
            </form>
            <?php else: ?>
            <div class="ha-alert ha-alert--warn" style="padding:7px 12px;font-size:12.4px">
                <i class="fa-solid fa-lock"></i>
                <div><strong><?= e($nextLabel) ?> bị khóa:</strong> <?= e($blockWhy) ?></div>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>

            <?php if (!empty($lc['can_release_expired_hold'])): ?>
                <?php if (!empty($lc['is_protected_booking'])): ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center"
                      data-adm-confirm="Đơn #<?= (int)$dp['Ma_Dat_Phong'] ?> thuộc DANH SÁCH ĐƠN BẢO VỆ. Bạn chắc chắn muốn ghi đè khóa bảo vệ để giải phóng giữ chỗ quá hạn cho đơn này?"
                      data-adm-confirm-title="Ghi đè khóa đơn bảo vệ (Admin)"
                      data-adm-confirm-tone="danger">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="release_expired_hold">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <input type="hidden" name="allow_protected_override" value="1">
                    <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-shield-halved"></i> Khóa đơn bảo vệ</span>
                    <input type="text" name="override_reason" required minlength="8" maxlength="200" placeholder="Lý do Admin ghi đè (>= 8 ký tự)..." class="ha-input" style="width:230px;padding:7px 10px">
                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-unlock-keyhole"></i> Ghi đè &amp; giải phóng</button>
                </form>
                <?php else: ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline"
                      data-adm-confirm="Giải phóng giữ chỗ quá hạn và trả lại tồn phòng cho đơn này?">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="release_expired_hold">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-clock-rotate-left"></i> Giải phóng giữ chỗ quá hạn</button>
                </form>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'cho_xac_nhan'): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center"
                  data-adm-confirm="Xác nhận từ chối đơn này và giải phóng tồn phòng?">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="reject_booking">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <input type="text" name="ly_do_tu_choi" required minlength="4" maxlength="200" placeholder="Lý do từ chối (tối thiểu 4 ký tự)" class="ha-input" style="width:210px;padding:7px 10px">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-ban"></i> Từ chối đơn</button>
            </form>
            <?php endif; ?>

            <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_xac_nhan'): ?>
                <?php if (!empty($lc['can_no_show'])): ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="mark_no_show">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <input type="text" name="ly_do_no_show" required minlength="4" maxlength="200" placeholder="Ghi chú khách không đến..." class="ha-input" style="width:200px;padding:7px 10px">
                    <button type="submit" class="ha-btn ha-btn--soft-amber ha-btn--sm"><i class="fa-solid fa-user-slash"></i> Đánh dấu không đến</button>
                </form>
                <?php else: ?>
                <span style="font-size:12px;color:#64748b"><i class="fa-regular fa-clock"></i> <?= e((string)($lc['no_show_block_reason'] ?? '')) ?></span>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách Đơn đặt phòng (<?= count($bookings) ?>)</h2>
                <p class="ha-card-sub">Hiển thị mã đơn, khách hàng, khách sạn, lịch lưu trú, trạng thái thanh toán và thao tác vòng đời.</p>
            </div>
        </div>

        <?php if (empty($bookings)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Không có đơn đặt phòng phù hợp', 'Hãy thử đặt lại bộ lọc khách sạn, mã đơn hoặc trạng thái để xem toàn bộ danh sách.', 'fa-calendar-xmark', 'Xem tất cả đơn', BASE_URL . 'admin/dat-phong/')
                : '<div class="ha-empty"><p>Không có đơn đặt phòng phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:145px">Mã đơn</th>
                        <th style="width:155px">Khách hàng</th>
                        <th>Khách sạn &amp; Lưu trú</th>
                        <th style="width:170px">Thanh toán</th>
                        <th style="width:125px">Trạng thái</th>
                        <th class="adm-col-actions" style="width:150px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pagedBookings as $bk):
                        $payInfo  = $bk['_pay_info'];
                        $nextOpts = $transitions[(string)$bk['Trang_Thai_Dat_Phong']] ?? [];
                        $bkLc     = $bk['_lifecycle'] ?? evaluateBookingLifecycleState($db, $bk, $payInfo);
                        $bkCov    = $bkCoverMap[(int)($bk['Ma_Khach_San'] ?? 0)] ?? null;
                    ?>
                    <tr>
                        <td>
                            <div style="font-weight:800;color:#0f172a;word-break:break-all"><?= e($bk['Ma_Don_Dat_Phong']) ?></div>
                            <div style="font-size:11.5px;color:#64748b">#<?= (int)$bk['Ma_Dat_Phong'] ?></div>
                            <?php if (!empty($bk['_data_source']['scope_label'])): ?>
                            <div style="margin-top:3px"><span class="ha-badge <?= e((string)($bk['_data_source']['badge_class'] ?? 'ha-badge--slate')) ?>" style="font-size:10px;padding:1.5px 6px"><?= e((string)$bk['_data_source']['scope_label']) ?></span></div>
                            <?php endif; ?>
                            <?php if (!empty($bkLc['is_protected_booking'])): ?>
                            <div style="margin-top:3px"><span class="ha-badge ha-badge--amber" style="font-size:10.5px;padding:2px 6px" title="<?= e((string)($bkLc['protected_hold_note'] ?? '')) ?>"><i class="fa-solid fa-shield-halved"></i> Bảo vệ</span></div>
                            <?php endif; ?>
                            <?php if (!empty($bk['Ma_Xac_Nhan_Khach_San'])): ?>
                            <div style="font-size:11px;color:#0369a1;font-weight:700">KS: <?= e($bk['Ma_Xac_Nhan_Khach_San']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= e($bk['Ten_Nguoi_Lien_He']) ?></strong>
                            <div style="font-size:11.8px;color:#64748b"><?= e($bk['So_Dien_Thoai_Lien_He']) ?></div>
                        </td>
                        <td>
                            <div style="display:flex;align-items:flex-start;gap:8px;min-width:0">
                                <?php if (!empty($bkCov['has_real_image'])): ?>
                                    <span class="adm-thumb adm-thumb--sm"><img src="<?= e($bkCov['url']) ?>" alt="<?= e((string)$bk['Ten_Khach_San']) ?>"></span>
                                <?php else: ?>
                                    <span class="adm-thumb adm-thumb--sm adm-thumb-empty"><i class="fa-solid fa-hotel"></i></span>
                                <?php endif; ?>
                                <div style="min-width:0">
                                    <strong style="color:#0f172a"><?= e($bk['Ten_Khach_San']) ?></strong>
                                    <div style="font-size:11.6px;color:#64748b"><?= e((string)($bk['Ten_Loai_Phong'] ?? '')) ?> × <?= (int)($bk['So_Luong_Phong'] ?? 1) ?></div>
                                    <div style="font-size:11.6px;color:#334155;margin-top:2px">
                                        <?= e($fmtDate((string)$bk['Ngay_Nhan_Phong'])) ?> → <?= e($fmtDate((string)$bk['Ngay_Tra_Phong'])) ?> (<?= (int)$bk['So_Dem'] ?> đêm)
                                    </div>
                                    <?php
                                    $rowSvcs = $dpServicesMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                                    if (!empty($rowSvcs)):
                                    ?>
                                    <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px">
                                        <?php foreach ($rowSvcs as $rsv):
                                            $rsvName = (string)($rsv['Ten_Dich_Vu'] ?? 'Dịch vụ');
                                            $rsvQty  = max(1, (int)($rsv['So_Luong'] ?? 1));
                                            $rsvAmt  = (float)($rsv['Thanh_Tien'] ?? 0);
                                            $rsvLow  = mb_strtolower($rsvName, 'UTF-8');
                                            $rsvLate = ((int)($rsv['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($rsvLow, 'trả phòng muộn') || str_contains($rsvLow, 'late checkout'));
                                        ?>
                                        <span class="ha-badge <?= $rsvLate ? 'ha-badge--amber' : 'ha-badge--blue' ?>" style="font-size:10.3px;padding:1.5px 6px" title="<?= e($rsvName . ' × ' . $rsvQty . ' (' . ($rsvAmt > 0 ? $fmtMoney($rsvAmt) : 'Miễn phí') . ')') ?>">
                                            <i class="fa-solid <?= $rsvLate ? 'fa-clock' : 'fa-concierge-bell' ?>"></i>
                                            <?= e($rsvName) ?> ×<?= $rsvQty ?> (<?= $rsvAmt > 0 ? $fmtMoney($rsvAmt) : 'Miễn phí' ?>)
                                        </span>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <strong><?= $fmtMoney($payInfo['tong_phai_thanh_toan']) ?></strong>
                            <div style="font-size:11.4px;color:#15803d">Đã thu: <?= $fmtMoney($payInfo['da_thanh_toan']) ?></div>
                            <div style="margin-top:3px">
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)($payInfo['status'] ?? '')) : e((string)$payInfo['label']) ?>
                            </div>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('booking', (string)$bk['Trang_Thai_Dat_Phong'])
                                : '<span class="ha-badge ha-badge--blue">' . e((string)$bk['Trang_Thai_Dat_Phong']) . '</span>' ?>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$bk['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" class="ha-btn ha-btn--outline ha-btn--sm">Chi tiết</a>
                                <?php foreach ($nextOpts as $nextCode => $nextLabel): ?>
                                    <?php if ($nextCode === 'da_xac_nhan'): ?>
                                        <?php if (!empty($bkLc['can_confirm'])): ?>
                                        <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$bk['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" class="ha-btn ha-btn--primary ha-btn--sm">Xác nhận</a>
                                        <?php elseif (!empty($bkLc['can_release_expired_hold'])): ?>
                                            <?php if (!empty($bkLc['is_protected_booking'])): ?>
                                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$bk['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" class="ha-btn ha-btn--soft-amber ha-btn--sm" title="<?= e((string)($bkLc['protected_hold_note'] ?? '')) ?>"><i class="fa-solid fa-shield-halved"></i> Bảo vệ</a>
                                            <?php else: ?>
                                            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" style="display:inline" data-adm-confirm="Giải phóng giữ chỗ quá hạn cho đơn này?">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                <input type="hidden" name="action" value="release_expired_hold">
                                                <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm">Giải phóng</button>
                                            </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    <?php elseif (($nextCode === 'da_nhan_phong' && !empty($bkLc['can_checkin'])) || ($nextCode === 'da_tra_phong' && !empty($bkLc['can_checkout']))): ?>
                                    <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" style="display:inline">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="transition_status">
                                        <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                        <input type="hidden" name="target_status" value="<?= e($nextCode) ?>">
                                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><?= e($nextLabel) ?></button>
                                    </form>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $bkQueryParams = array_filter($filters, static fn($v) => $v !== '' && $v !== 0);
        if (function_exists('admRenderPagination')) {
            echo admRenderPagination($bkPage, $bkTotalPages, $bkTotalRows, BASE_URL . 'admin/dat-phong/', $bkQueryParams, 'page');
        }
        ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i> Lịch sử Quét &amp; Giải phóng Giữ chỗ Quá hạn</h2>
                <p class="ha-card-sub">Theo dõi các lượt chạy thủ công hoặc định kỳ với cơ chế khóa chống chạy đồng thời.</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:60px">ID</th>
                        <th style="width:155px">Nguồn kích hoạt</th>
                        <th style="width:140px">Bắt đầu</th>
                        <th style="width:140px">Kết thúc</th>
                        <th style="width:115px">Trạng thái</th>
                        <th style="width:190px">Kết quả quét</th>
                        <th>Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($sweepHistory)): ?>
                    <tr><td colspan="7" style="text-align:center;color:#64748b;padding:16px">Chưa có lượt chạy nào được ghi nhận.</td></tr>
                    <?php else: foreach ($sweepHistory as $run):
                        $trigLbl = function_exists('haGetSweepTriggerLabel') ? haGetSweepTriggerLabel((string)($run['Nguon_Kich_Hoat'] ?? '')) : (string)($run['Nguon_Kich_Hoat'] ?? '');
                        $stBadge = function_exists('haRenderSweepStatusBadge') ? haRenderSweepStatusBadge((string)($run['Trang_Thai'] ?? '')) : e((string)($run['Trang_Thai'] ?? ''));
                    ?>
                    <tr>
                        <td><strong>#<?= (int)$run['Ma_Lan_Chay'] ?></strong></td>
                        <td><?= e($trigLbl) ?></td>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($run['Thoi_Gian_Bat_Dau'] ?? ''))) ?></td>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($run['Thoi_Gian_Ket_Thuc'] ?? ''))) ?></td>
                        <td><?= $stBadge ?></td>
                        <td class="adm-nowrap"><?= (int)$run['So_Don_Quet'] ?> quét · <strong><?= (int)$run['So_Don_Giai_Phong'] ?></strong> đơn · <?= (int)$run['So_Phong_Giai_Phong'] ?> phòng</td>
                        <td style="white-space:normal;word-break:break-word;color:#475569"><?= e($run['Chi_Tiet_Loi'] ? (function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$run['Chi_Tiet_Loi']) : (string)$run['Chi_Tiet_Loi']) : 'Hoàn tất bình thường') ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
