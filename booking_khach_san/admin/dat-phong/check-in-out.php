<?php
/**
 * [BC157 + BC158] admin/dat-phong/check-in-out.php
 * Màn hình lễ tân Check-in / Check-out chuyên biệt cho Hotel Admin (theo Hình 5.18 Nhóm 9).
 * Tái sử dụng 100% transitionManagedBookingStatus(), executeNoShowHandling(), releaseManagedExpiredBookingHoldById()
 * cùng bộ kiểm soát ngày/công nợ evaluateBookingLifecycleState() và ha-ui-helpers.php.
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
$activeScopeHid = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;

$rawHotelId = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
if ($rawHotelId > 0 && !isset($allowedHotelMap[$rawHotelId])) {
    renderBookingOne403Page('Bạn không có quyền truy cập màn hình Check-in / Check-out của khách sạn #' . $rawHotelId . '.', BASE_URL . 'admin/dat-phong/check-in-out.php', 'Quay về Check-in / Check-out');
}

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $actionError = 'Mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $act = trim((string)($_POST['action'] ?? ''));
        if ($act === 'transition_status') {
            $target = trim((string)($_POST['target_status'] ?? ''));
            if (!in_array($target, ['da_nhan_phong', 'da_tra_phong'], true)) {
                http_response_code(400);
                $actionError = 'Màn hình Check-in / Check-out chỉ hỗ trợ chuyển trạng thái Nhận phòng hoặc Trả phòng.';
            } else {
                $res = transitionManagedBookingStatus(
                    $db,
                    $userId,
                    $userRole,
                    (int)($_POST['booking_id'] ?? 0),
                    $target,
                    '',
                    trim((string)($_POST['ghi_chu_le_tan'] ?? ''))
                );
                if (!empty($res['success'])) {
                    $actionSuccess = $res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể cập nhật trạng thái nhận/trả phòng.';
                }
            }
        } elseif ($act === 'mark_no_show') {
            $res = executeNoShowHandling($db, $userId, $userRole, (int)($_POST['booking_id'] ?? 0), trim((string)($_POST['ly_do_no_show'] ?? 'Khách không đến nhận phòng')));
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể xử lý No-Show.';
            }
        } elseif ($act === 'release_expired_hold') {
            $res = releaseManagedExpiredBookingHoldById($db, $userId, $userRole, (int)($_POST['booking_id'] ?? 0));
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể giải phóng giữ chỗ quá hạn.';
            }
        } else {
            http_response_code(400);
            $actionError = 'Thao tác không hợp lệ.';
        }
    }
}

$tab       = trim((string)($_GET['tab'] ?? 'tat-ca'));
$validTabs = ['sap-nhan', 'dang-o', 'tra-hom-nay', 'da-tra', 'qua-han', 'tat-ca'];
if (!in_array($tab, $validTabs, true)) {
    $tab = 'tat-ca';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

// [BC163] Phân tách phạm vi dữ liệu chuẩn hóa — mặc định 'operational' (Vận hành hiện tại)
$rawScopeInput = isset($_GET['data_scope'])
    ? trim((string)$_GET['data_scope'])
    : (isset($_GET['scope']) ? trim((string)$_GET['scope']) : '');
if (strtolower($rawScopeInput) === 'public') {
    $rawScopeInput = 'operational';
}
$dataScope = function_exists('boNormalizeDataScope')
    ? boNormalizeDataScope($rawScopeInput, 'operational')
    : 'operational';
$scopeMeta = function_exists('boGetDataScopeMeta')
    ? boGetDataScopeMeta($dataScope, 'operational')
    : ['key' => $dataScope, 'label' => 'Vận hành hiện tại', 'short_label' => 'Vận hành', 'badge_class' => 'ha-badge--green', 'description' => ''];
$scopeCounts = getManagedBookingsScopeCounts($db, $userId, $userRole, $rawHotelId);
$isAdminRole = in_array($userRole, ['admin', 'super_admin'], true);

$allRows = getManagedBookingsList($db, $userId, $userRole, [
    'hotel_id'     => $rawHotelId,
    'booking_code' => $searchQ,
    'data_scope'   => $dataScope,
]);
$coverMap = getHotelCoverImageMap($db, array_keys($allowedHotelMap));
$todayYmd = date('Y-m-d');
$scopeAlertIds = $rawHotelId > 0 ? [$rawHotelId] : array_keys($allowedHotelMap);
$cicoAlertsSummary = getHotelBookingAlertsSummary($db, $scopeAlertIds, null, $isAdminRole ? $dataScope : null);

$counts = ['sap_nhan' => 0, 'dang_o' => 0, 'tra_hom_nay' => 0, 'da_tra' => 0, 'qua_han' => 0];
$displayRows = [];
foreach ($allRows as $row) {
    $st = (string)$row['Trang_Thai_Dat_Phong'];
    $co = substr((string)$row['Ngay_Tra_Phong'], 0, 10);
    $lc = $row['_lifecycle'] ?? evaluateBookingLifecycleState($db, $row, $row['_pay_info']);

    // Chỉ tính vào "Sắp nhận" các đơn đã xác nhận chưa qua ngày lưu trú; đơn quá hạn tách riêng sang "Quá hạn"
    $isSapNhan   = ($st === 'da_xac_nhan' && empty($lc['is_stay_ended']));
    $isDangO     = ($st === 'da_nhan_phong');
    $isTraHomNay = ($st === 'da_nhan_phong' && $co <= $todayYmd);
    $isDaTra     = ($st === 'da_tra_phong');
    $isQuaHan    = !empty($lc['is_overdue']);

    if ($isSapNhan)   $counts['sap_nhan']++;
    if ($isDangO)     $counts['dang_o']++;
    if ($isTraHomNay) $counts['tra_hom_nay']++;
    if ($isDaTra)     $counts['da_tra']++;
    if ($isQuaHan)    $counts['qua_han']++;

    $match = match ($tab) {
        'sap-nhan'    => $isSapNhan,
        'dang-o'      => $isDangO,
        'tra-hom-nay' => $isTraHomNay,
        'da-tra'      => $isDaTra,
        'qua-han'     => $isQuaHan,
        default       => true,
    };
    if ($match) {
        $displayRows[] = $row;
    }
}

// [BC163] Phân trang danh sách Check-in / Check-out để tránh dump hàng trăm thẻ lịch sử mẫu
$cicoPerPage    = 12;
$cicoTotalRows  = count($displayRows);
$cicoTotalPages = max(1, (int)ceil($cicoTotalRows / $cicoPerPage));
$cicoPage       = max(1, min($cicoTotalPages, is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1));
$pagedDisplayRows = array_slice($displayRows, ($cicoPage - 1) * $cicoPerPage, $cicoPerPage);

$postQuery = http_build_query(array_filter([
    'tab'        => $tab,
    'q'          => $searchQ !== '' ? $searchQ : null,
    'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
    'data_scope' => $dataScope,
    'page'       => $cicoPage > 1 ? $cicoPage : null,
]));
$postActionUrl = BASE_URL . 'admin/dat-phong/check-in-out.php' . ($postQuery !== '' ? ('?' . $postQuery) : '');
$cicoPaginationQuery = array_filter([
    'tab'        => $tab,
    'q'          => $searchQ !== '' ? $searchQ : null,
    'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
    'data_scope' => $dataScope,
], static fn($v) => $v !== null && $v !== '');
$cicoScopeTabs = [
    'operational'     => ['label' => 'Vận hành hiện tại', 'count' => (int)($scopeCounts['operational'] ?? 0)],
    'historical_demo' => ['label' => 'Lịch sử mẫu',       'count' => (int)($scopeCounts['historical_demo'] ?? 0)],
    'all'             => ['label' => 'Toàn bộ dữ liệu',   'count' => (int)($scopeCounts['all'] ?? 0)],
];
if (!isset($cicoScopeTabs[$dataScope])) {
    $cicoScopeTabs[$dataScope] = [
        'label' => (string)($scopeMeta['label'] ?? $dataScope),
        'count' => (int)($scopeCounts[$dataScope] ?? count($allRows)),
    ];
}

$pageTitle = 'Check-in / Check-out – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- Front Desk Hero (Hinh 5.18) -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-bell-concierge"></i> LỄ TÂN KHÁCH SẠN</span>
            <h1>Check-in / Check-out</h1>
            <p>Quản lý khách sắp nhận phòng, đang lưu trú, dự kiến trả phòng hôm nay, đơn hoàn thành và các đơn quá hạn cần đối soát trong phạm vi khách sạn được phân công.</p>
        </div>
        <div class="ha-fd-counters">
            <div class="ha-fd-counter">
                <span>Sắp nhận</span>
                <strong style="color:#2563eb"><?= $counts['sap_nhan'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Đang ở</span>
                <strong style="color:#7c3aed"><?= $counts['dang_o'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Trả hôm nay</span>
                <strong style="color:#ea580c"><?= $counts['tra_hom_nay'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Đã trả</span>
                <strong style="color:#059669"><?= $counts['da_tra'] ?></strong>
            </div>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <?php if (!empty($cicoAlertsSummary['alerts']) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($cicoAlertsSummary['alerts'], ['heading' => 'Lưu ý lễ tân & đơn quá hạn', 'max_visible' => 2]) ?>
    <?php endif; ?>

    <?php if ($isAdminRole || (int)($scopeCounts['historical_demo'] ?? 0) > 0): ?>
    <!-- [BC163] Bộ chuyển phạm vi dữ liệu lễ tân -->
    <section class="ha-card ha-card--tight" aria-label="Phạm vi dữ liệu lễ tân">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12.4px;font-weight:800;color:#334155"><i class="fa-solid fa-layer-group" style="color:#2563eb;margin-right:4px"></i>Phạm vi dữ liệu:</span>
                <div class="ha-pill-tabs">
                    <?php foreach ($cicoScopeTabs as $sk => $sm):
                        $sLink = http_build_query(array_filter([
                            'data_scope' => $sk,
                            'tab'        => $tab,
                            'q'          => $searchQ !== '' ? $searchQ : null,
                            'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
                        ]));
                    ?>
                    <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?<?= e($sLink) ?>" class="ha-pill-tab <?= $dataScope === $sk ? 'is-active' : '' ?>">
                        <?= e($sm['label']) ?> (<?= number_format($sm['count'], 0, ',', '.') ?>)
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="font-size:12px;color:#475569">
                <?= e((string)($scopeMeta['description'] ?? 'Mặc định chỉ hiển thị đơn vận hành hiện tại.')) ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- Tabs + Search Bar (Hinh 5.18) -->
    <section class="ha-card ha-card--tight" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div class="ha-pill-tabs">
            <?php
            $tabList = [
                'sap-nhan'    => 'Sắp nhận phòng (' . $counts['sap_nhan'] . ')',
                'dang-o'      => 'Đang lưu trú (' . $counts['dang_o'] . ')',
                'tra-hom-nay' => 'Dự kiến trả phòng (' . $counts['tra_hom_nay'] . ')',
                'da-tra'      => 'Đã hoàn thành (' . $counts['da_tra'] . ')',
                'qua-han'     => 'Quá hạn / Cần xử lý (' . $counts['qua_han'] . ')',
                'tat-ca'      => 'Tất cả (' . count($allRows) . ')',
            ];
            foreach ($tabList as $tk => $tl):
                $qLink = http_build_query(array_filter([
                    'tab'        => $tk,
                    'q'          => $searchQ !== '' ? $searchQ : null,
                    'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
                    'data_scope' => $dataScope,
                ]));
            ?>
            <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?<?= e($qLink) ?>" class="ha-pill-tab <?= $tab === $tk ? 'is-active' : '' ?>"><?= e($tl) ?></a>
            <?php endforeach; ?>
        </div>

        <form method="GET" action="<?= BASE_URL ?>admin/dat-phong/check-in-out.php" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <?php if ($rawHotelId > 0): ?><input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>"><?php endif; ?>
            <input type="text" name="q" class="ha-input" style="width:240px" placeholder="Mã đơn, tên khách..." value="<?= e($searchQ) ?>">
            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Tìm</button>
        </form>
    </section>

    <!-- Front Desk Booking Cards (Hinh 5.18) -->
    <?php if (empty($pagedDisplayRows)): ?>
    <section class="ha-card ha-empty">
        <i class="fa-solid fa-door-open"></i>
        <div style="font-weight:700;color:#334155;margin-bottom:4px">Không có đơn lưu trú nào trong mục này</div>
        <div style="font-size:12.8px">Chọn tab "Tất cả" hoặc chuyển phạm vi dữ liệu để tra cứu thêm đơn lịch sử.</div>
    </section>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:14px">
        <?php foreach ($pagedDisplayRows as $bk):
            $st      = (string)$bk['Trang_Thai_Dat_Phong'];
            $payInfo = $bk['_pay_info'];
            $lc      = $bk['_lifecycle'] ?? evaluateBookingLifecycleState($db, $bk, $payInfo);
            $bid     = (int)$bk['Ma_Dat_Phong'];
            $detailUrl = BASE_URL . 'admin/dat-phong/?view_id=' . $bid . '&data_scope=' . urlencode($dataScope) . ($rawHotelId > 0 ? '&hotel_id=' . $rawHotelId : '');
        ?>
        <article class="ha-fd-card">
            <!-- Left Code Box -->
            <div class="ha-fd-codebox">
                <div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase">MÃ ĐƠN</div>
                <div style="font-size:13.4px;font-weight:900;color:#0f172a;word-break:break-word"><?= e($bk['Ma_Don_Dat_Phong']) ?></div>
                <div>
                    <?= haRenderBookingStatusBadge($st) ?>
                </div>
                <div style="font-size:11px;color:#475569;margin-top:2px">#<?= $bid ?> · <?= e($bk['Ten_Khach_San']) ?></div>
            </div>

            <!-- Middle Guest & Metrics -->
            <div style="min-width:0">
                <div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:8px">
                    <div>
                        <div style="font-size:15.5px;font-weight:800;color:#0f172a"><?= e($bk['Ten_Nguoi_Lien_He']) ?></div>
                        <div style="font-size:12px;color:#64748b">
                            <?= e($bk['So_Dien_Thoai_Lien_He']) ?>
                            <?= !empty($bk['Email_Lien_He']) ? ' · ' . e($bk['Email_Lien_He']) : '' ?>
                        </div>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap">
                        <?php if (!empty($bk['_data_source']['scope_label'])): ?>
                        <span class="ha-badge <?= e((string)($bk['_data_source']['badge_class'] ?? 'ha-badge--slate')) ?>"><?= e((string)$bk['_data_source']['scope_label']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($lc['is_protected_booking'])): ?>
                        <span class="ha-badge ha-badge--amber" title="<?= e((string)($lc['protected_hold_note'] ?? '')) ?>"><i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ</span>
                        <?php endif; ?>
                        <span class="ha-badge <?= e($lc['schedule_badge_class']) ?>"><?= e($lc['schedule_badge_label']) ?></span>
                        <?= haRenderPaymentStatusBadge((string)$payInfo['status']) ?>
                    </div>
                </div>

                <div class="ha-fd-metrics">
                    <div class="ha-fd-metric">
                        <span>Nhận phòng</span>
                        <strong><?= e(haFormatDate($bk['Ngay_Nhan_Phong'])) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Trả phòng</span>
                        <strong><?= e(haFormatDate($bk['Ngay_Tra_Phong'])) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Phòng</span>
                        <strong><?= (int)($bk['So_Luong_Phong'] ?? 1) ?> phòng</strong>
                        <div style="font-size:10.5px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e((string)($bk['Ten_Loai_Phong'] ?? '')) ?></div>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Tổng tiền</span>
                        <strong style="color:#ea580c"><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Đã thanh toán</span>
                        <strong style="color:#059669"><?= formatPrice($payInfo['da_thanh_toan']) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Cần thu còn lại</span>
                        <strong style="color:<?= $payInfo['con_lai'] > 0 ? '#dc2626' : '#0f172a' ?>"><?= formatPrice($payInfo['con_lai']) ?></strong>
                    </div>
                </div>

                <div class="ha-grid-2" style="gap:8px">
                    <div class="ha-field-box" style="padding:7px 10px">
                        <div class="ha-field-lbl">Xác nhận khách sạn (PMS)</div>
                        <div style="font-size:12.2px;font-weight:700;color:#334155">
                            <?= !empty($bk['Ma_Xac_Nhan_Khach_San']) ? e($bk['Ma_Xac_Nhan_Khach_San']) : 'Chưa cấp mã xác nhận KS' ?>
                        </div>
                    </div>
                    <div class="ha-field-box" style="padding:7px 10px">
                        <div class="ha-field-lbl">Ghi chú lễ tân / Trạng thái vận hành</div>
                        <div style="font-size:12.2px;font-weight:600;color:#475569">
                            <?php if (!empty($bk['Ghi_Chu_Xac_Nhan_Khach_San'])): ?>
                                <?= e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$bk['Ghi_Chu_Xac_Nhan_Khach_San']) : (string)$bk['Ghi_Chu_Xac_Nhan_Khach_San']) ?>
                            <?php elseif (!empty($lc['is_expired_unpaid_hold'])): ?>
                                Hạn giữ chỗ <?= e(haFormatDateTime($bk['Thoi_Han_Giu_Cho'])) ?> đã quá hạn — cần giải phóng giữ chỗ
                            <?php elseif (!empty($lc['is_past_stay_pending']) && $payInfo['da_thanh_toan'] > 0.01): ?>
                                Đơn đã cọc nhưng quá ngày lưu trú — cần đối soát từ chối / hoàn cọc
                            <?php elseif ($st === 'da_nhan_phong'): ?>
                                Khách đang lưu trú tại khách sạn<?= $payInfo['con_lai'] > 0.01 ? (' · Còn thu tại quầy ' . formatPrice($payInfo['con_lai'])) : '' ?>
                            <?php elseif ($st === 'da_tra_phong'): ?>
                                Đã hoàn tất trả phòng
                            <?php elseif ($st === 'da_huy'): ?>
                                <?= !empty($bk['Ly_Do_Giai_Phong']) ? e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$bk['Ly_Do_Giai_Phong']) : (string)$bk['Ly_Do_Giai_Phong']) : 'Đơn đã hủy' ?>
                            <?php else: ?>
                                Giờ nhận phòng chuẩn: <?= e($lc['checkin_time']) ?><?= $payInfo['con_lai'] > 0.01 ? (' · Còn thu tại quầy ' . formatPrice($payInfo['con_lai'])) : '' ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Action Box -->
            <div class="ha-fd-actionbox">
                <?php if ($st === 'da_xac_nhan'): ?>
                    <?php if (!empty($lc['can_checkin'])):
                        $ciConfirmTxt = 'Đánh dấu khách đã nhận phòng (Check-in) cho đơn ' . $bk['Ma_Don_Dat_Phong'] . '?';
                        if ($lc['checkin_timing_note'] !== '') {
                            $ciConfirmTxt .= ' ' . $lc['checkin_timing_note'] . '.';
                        }
                        if ($lc['checkin_warning'] !== '') {
                            $ciConfirmTxt .= ' ' . $lc['checkin_warning'];
                        }
                    ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="transition_status">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="hidden" name="target_status" value="da_nhan_phong">
                        <button type="submit" class="ha-btn ha-btn--primary" style="width:100%" data-ha-confirm-title="Xác nhận Check-in" data-ha-confirm="<?= e($ciConfirmTxt) ?>">
                            <i class="fa-solid fa-right-to-bracket"></i> Check-in
                        </button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" style="width:100%;opacity:.72;cursor:not-allowed" disabled title="<?= e((string)$lc['checkin_block_reason']) ?>">
                        <i class="fa-solid fa-lock"></i> Chưa thể Check-in
                    </button>
                    <div style="font-size:11px;color:#9a3412;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:6px 8px;line-height:1.4">
                        <?= !empty($lc['is_before_checkin'])
                            ? ('Mở từ ' . e(haFormatDate($bk['Ngay_Nhan_Phong'])) . ' (còn ' . (int)$lc['days_until_checkin'] . ' ngày)')
                            : e((string)$lc['checkin_block_reason']) ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($lc['can_no_show'])): ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="mark_no_show">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="hidden" name="ly_do_no_show" value="Khách không đến nhận phòng theo lịch">
                        <button type="submit" class="ha-btn ha-btn--soft-amber ha-btn--sm" style="width:100%" data-ha-confirm-title="Xác nhận No-Show" data-ha-confirm="Đánh dấu khách không đến (No-Show) và giải phóng tồn phòng cho đơn <?= e($bk['Ma_Don_Dat_Phong']) ?>?">
                            <i class="fa-solid fa-user-slash"></i> No-Show
                        </button>
                    </form>
                    <?php else: ?>
                    <div style="font-size:11px;color:#64748b;text-align:center;padding:4px 6px">
                        <i class="fa-regular fa-clock"></i> No-Show mở từ <?= e($lc['no_show_allowed_at']) ?>
                    </div>
                    <?php endif; ?>

                <?php elseif ($st === 'da_nhan_phong'): ?>
                    <?php if (!empty($lc['can_checkout'])):
                        $coConfirmTxt = 'Hoàn tất thủ tục trả phòng (Check-out) cho đơn ' . $bk['Ma_Don_Dat_Phong'] . '?';
                        if ($lc['checkout_warning'] !== '') {
                            $coConfirmTxt .= ' ' . $lc['checkout_warning'];
                        }
                    ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="transition_status">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="hidden" name="target_status" value="da_tra_phong">
                        <button type="submit" class="ha-btn ha-btn--emerald" style="width:100%" data-ha-confirm-title="Xác nhận Check-out" data-ha-confirm="<?= e($coConfirmTxt) ?>">
                            <i class="fa-solid fa-right-from-bracket"></i> Check-out
                        </button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" style="width:100%;opacity:.72;cursor:not-allowed" disabled title="<?= e((string)$lc['checkout_block_reason']) ?>">
                        <i class="fa-solid fa-lock"></i> Chưa thể Check-out
                    </button>
                    <?php endif; ?>

                <?php elseif ($st === 'cho_xac_nhan'): ?>
                    <?php if (!empty($lc['can_release_expired_hold'])): ?>
                        <?php if (!empty($lc['is_protected_booking'])): ?>
                        <button type="button" class="ha-btn ha-btn--soft-amber ha-btn--sm" style="width:100%;opacity:.88;cursor:not-allowed" disabled title="<?= e((string)($lc['protected_hold_note'] ?? '')) ?>">
                            <i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ (Khóa)
                        </button>
                        <?php else: ?>
                        <form method="POST" action="<?= e($postActionUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="release_expired_hold">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" style="width:100%" data-ha-confirm-title="Giải phóng giữ chỗ quá hạn" data-ha-confirm="Hủy đơn chưa thanh toán đã quá hạn giữ chỗ <?= e($bk['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng về kho?">
                                <i class="fa-solid fa-clock-rotate-left"></i> Giải phóng giữ chỗ
                            </button>
                        </form>
                        <?php endif; ?>
                    <?php elseif (!empty($lc['can_confirm'])): ?>
                    <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--soft-blue ha-btn--sm" style="width:100%">
                        <i class="fa-solid fa-check-double"></i> Xác nhận đơn trước
                    </a>
                    <?php else: ?>
                    <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--soft-amber ha-btn--sm" style="width:100%" title="<?= e((string)$lc['confirm_block_reason']) ?>">
                        <i class="fa-solid fa-scale-balanced"></i> Đối soát / Từ chối đơn
                    </a>
                    <?php endif; ?>

                <?php else: ?>
                <div style="border:1.5px dashed #cbd5e1;border-radius:10px;padding:12px 10px;text-align:center;font-size:12px;font-weight:700;color:#64748b">
                    <i class="fa-regular fa-circle-check"></i> Không có thao tác
                </div>
                <?php endif; ?>

                <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--soft ha-btn--sm" style="width:100%">
                    <i class="fa-regular fa-eye"></i> Chi tiết đơn
                </a>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php if ($cicoTotalPages > 1): ?>
        <?php if (function_exists('admRenderPagination')): ?>
            <?= admRenderPagination($cicoPage, $cicoTotalPages, $cicoTotalRows, BASE_URL . 'admin/dat-phong/check-in-out.php', $cicoPaginationQuery, 'page') ?>
        <?php else: ?>
        <div class="ha-pagination">
            <div>Hiển thị <?= count($pagedDisplayRows) ?> / <?= $cicoTotalRows ?> đơn (Trang <?= $cicoPage ?>/<?= $cicoTotalPages ?>)</div>
            <div class="ha-page-links">
                <?php for ($pg = 1; $pg <= $cicoTotalPages; $pg++):
                    $pgQs = http_build_query(array_merge($cicoPaginationQuery, ['page' => $pg]));
                ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?<?= e($pgQs) ?>" class="ha-page-link <?= $pg === $cicoPage ? 'is-active' : '' ?>"><?= $pg ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
