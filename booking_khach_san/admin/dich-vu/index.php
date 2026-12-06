<?php
/**
 * [BC159] admin/dich-vu/index.php
 * Quản lý dịch vụ đi kèm (DICHVU, KHACHSAN_DICHVU, LOAI_PHONG_DICHVU)
 * dành cho Quản trị viên Tổng (admin / super_admin) và Chủ khách sạn / Đối tác (hotel_admin).
 *
 * Lưu ý phân tách vai trò:
 * - Hotel Admin (isHotelAdmin()) tiếp tục sử dụng admin/includes/ha-views/dich-vu.php (BC158, 100% giữ nguyên).
 * - Admin Tổng sử dụng giao diện Admin v2 kèm bộ lọc & cảnh báo minh bạch lỗi mã hóa ký tự (DICHVU).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/service-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$isAdmin  = isAdmin();
$csrf     = generateCsrfToken();

$manageableHotels = getManageableHotelsForServices($db, $userId, $userRole);
$hotelsById = [];
foreach ($manageableHotels as $h) {
    $hotelsById[(int)$h['Ma_Khach_San']] = $h;
}
$activeScopeHid = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
$requestedHotelId = (int)($_REQUEST['ma_khach_san'] ?? 0);
if ($requestedHotelId === 0 && isset($_GET['hotel_id'])) {
    $requestedHotelId = (int)$_GET['hotel_id'];
}
if (isset($_GET['switch_hotel_id']) && (int)$_GET['switch_hotel_id'] > 0) {
    $requestedHotelId = (int)$_GET['switch_hotel_id'];
}
$defaultHotelId = ($activeScopeHid > 0 && isset($hotelsById[$activeScopeHid]))
    ? $activeScopeHid
    : (!empty($manageableHotels) ? (int)$manageableHotels[0]['Ma_Khach_San'] : 0);

$selectedHotelId = $requestedHotelId > 0 ? $requestedHotelId : $defaultHotelId;
if ($requestedHotelId > 0 && !isset($hotelsById[$requestedHotelId])) {
    renderBookingOne403Page('Bạn không có quyền quản lý dịch vụ cho khách sạn #' . $requestedHotelId . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/dich-vu/', 'Quay về Dịch vụ khách sạn');
}

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $res = handleServiceManagementAction($db, $userId, $userRole, $_POST);
        if (!empty($res['success'])) {
            $actionSuccess = $res['message'];
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = $res['message'] ?? 'Không thể cập nhật cấu hình dịch vụ.';
        }
    }
}

$selectedHotel    = $hotelsById[$selectedHotelId] ?? null;
$catalogAll       = getServiceCatalogList($db, false);
$catalogActive    = getServiceCatalogList($db, true);
$amenitiesList    = $isAdmin ? getAmenitiesForServiceLink($db) : [];
$hotelServices    = $selectedHotel ? getHotelConfiguredServices($db, $selectedHotelId) : [];
$hotelRoomTypes   = $selectedHotel ? getHotelRoomTypesForServices($db, $selectedHotelId) : [];
$roomTypeServices = $selectedHotel ? getRoomTypeConfiguredServices($db, $selectedHotelId) : [];

$serviceTypeLabels = [
    'an_uong'   => 'Ăn uống',
    'di_chuyen' => 'Di chuyển',
    'thu_gian'  => 'Thư giãn / Spa',
    'tien_ich'  => 'Tiện ích',
    'khac'      => 'Khác',
];

$pageTitle = 'Quản lý dịch vụ đi kèm – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/dich-vu.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// ── Admin Tổng: Encoding diagnostics & filter state for DICHVU catalog ───────
$encAllInfo = function_exists('haAnalyzeServiceCatalogEncoding')
    ? haAnalyzeServiceCatalogEncoding($catalogAll)
    : ['total_issues' => 0, 'qmark_ids' => [], 'mojibake_ids' => [], 'affected_ids' => []];

$dvKw     = trim((string)($_GET['q'] ?? ''));
$dvType   = trim((string)($_GET['loai'] ?? ''));
$dvStatus = trim((string)($_GET['st'] ?? ''));
$dvEnc    = trim((string)($_GET['enc'] ?? ''));

$internalCatalogCnt   = 0;
$commercialCatalogCnt = 0;
foreach ($catalogAll as $_cRow) {
    $_pCode = (string)($_cRow['_provenance']['code'] ?? 'unverified');
    if ($_pCode === 'internal_operational') {
        $internalCatalogCnt++;
    } elseif ($_pCode === 'commercial_verified') {
        $commercialCatalogCnt++;
    }
}

$hotelVerifiedCnt = 0;
$hotelPendingCnt  = 0;
foreach ($hotelServices as $_hsRow) {
    $_hsP = (string)($_hsRow['_provenance']['code'] ?? 'unverified');
    if (!empty($_hsRow['_provenance']['is_verified']) && (string)($_hsRow['Trang_Thai'] ?? '') === 'active') {
        $hotelVerifiedCnt++;
    } elseif ($_hsP === 'pending_verification') {
        $hotelPendingCnt++;
    }
}
$selectedHotelIsInternal = (($selectedHotel['Phuong_Thuc_Xac_Nhan'] ?? '') === 'manual_admin');

$catalogFiltered = [];
foreach ($catalogAll as $dv) {
    $id        = (int)$dv['Ma_Dich_Vu'];
    $nameIssue = function_exists('haDetectEncodingIssue') ? haDetectEncodingIssue((string)($dv['Ten_Dich_Vu'] ?? '')) : null;
    $descIssue = function_exists('haDetectEncodingIssue') ? haDetectEncodingIssue((string)($dv['Mo_Ta'] ?? '')) : null;
    $unitInfo  = function_exists('haFormatServiceUnitDisplay')
        ? haFormatServiceUnitDisplay((string)($dv['Don_Vi_Tinh'] ?? ''))
        : ['display' => (string)($dv['Don_Vi_Tinh'] ?? ''), 'has_issue' => false, 'issue_type' => null, 'raw' => (string)($dv['Don_Vi_Tinh'] ?? '')];
    $issueType = $nameIssue ?? ($unitInfo['issue_type'] ?? null) ?? $descIssue;
    $hasEncErr = ($issueType !== null);

    $dv['_unit_display'] = $unitInfo['display'];
    $dv['_unit_raw']     = $unitInfo['raw'];
    $dv['_unit_issue']   = !empty($unitInfo['has_issue']);
    $dv['_enc_issue']    = $issueType;
    $dv['_has_enc_err']  = $hasEncErr;

    if ($dvKw !== '') {
        $hay = mb_strtolower($dv['Ten_Dich_Vu'] . ' ' . ($dv['Mo_Ta'] ?? '') . ' ' . $dv['Don_Vi_Tinh'] . ' ' . $unitInfo['display'] . ' #' . $id, 'UTF-8');
        if (mb_strpos($hay, mb_strtolower($dvKw, 'UTF-8')) === false) {
            continue;
        }
    }
    if ($dvType !== '' && $dv['Loai_Dich_Vu'] !== $dvType) {
        continue;
    }
    if (in_array($dvStatus, ['active', 'inactive'], true) && $dv['Trang_Thai'] !== $dvStatus) {
        continue;
    }
    if ($dvEnc === 'issues' && !$hasEncErr) {
        continue;
    }
    if ($dvEnc === 'clean' && $hasEncErr) {
        continue;
    }
    $catalogFiltered[] = $dv;
}

// Separate active catalog options cleanly: verified first, then unverified/demo, then encoding-flagged
$verifiedActiveOpts   = [];
$unverifiedActiveOpts = [];
$flaggedActiveOpts    = [];
foreach ($catalogActive as $_dvOpt) {
    $_nErr = function_exists('haDetectEncodingIssue') ? haDetectEncodingIssue((string)($_dvOpt['Ten_Dich_Vu'] ?? '')) : null;
    $_uInf = function_exists('haFormatServiceUnitDisplay')
        ? haFormatServiceUnitDisplay((string)($_dvOpt['Don_Vi_Tinh'] ?? ''))
        : ['display' => (string)($_dvOpt['Don_Vi_Tinh'] ?? '')];
    $_dvOpt['_unit_display'] = $_uInf['display'];
    if ($_nErr !== null) {
        $flaggedActiveOpts[] = $_dvOpt;
    } elseif (!empty($_dvOpt['_provenance']['is_verified'])) {
        $verifiedActiveOpts[] = $_dvOpt;
    } else {
        $unverifiedActiveOpts[] = $_dvOpt;
    }
}
$cleanActiveOpts = array_merge($verifiedActiveOpts, $unverifiedActiveOpts);

$activeCatalogCount = count($catalogActive);
$totalCatalogCount  = count($catalogAll);
$encQmarkCnt        = count($encAllInfo['qmark_ids']);
$encMojiCnt         = count($encAllInfo['mojibake_ids']);
?>
<div class="ha-page">
    <?= admRenderPageHero([
        'eyebrow'      => 'DANH MỤC DỊCH VỤ · TOÀN HỆ THỐNG',
        'eyebrow_tone' => 'blue',
        'icon'         => 'fa-concierge-bell',
        'title'        => 'Quản lý dịch vụ đi kèm',
        'subtitle'     => 'Tài khoản: ' . currentUserName() . ' (' . admGetRoleLabel($userRole) . ') · Quản lý danh mục dịch vụ dùng chung và cấu hình giá dịch vụ cấp khách sạn / loại phòng.',
        'actions_html' => $isAdmin
            ? '<button type="button" class="ha-btn ha-btn--primary" data-dv-action="create"><i class="fa-solid fa-plus"></i> Thêm dịch vụ danh mục</button>'
            : '',
    ]) ?>

    <?php if ($actionSuccess !== ''): ?>
    <div id="serviceSuccessAlert" class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= admEscape($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div id="serviceErrorAlert" class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= admEscape($actionError) ?></span></div>
    <?php endif; ?>

    <!-- 4-Card KPI Strip -->
    <section class="adm-stat-strip-4">
        <?= admRenderKpiCard([
            'label' => 'Danh mục dịch vụ dùng chung',
            'value' => admFormatNumber($totalCatalogCount),
            'sub'   => $internalCatalogCnt . ' nội bộ đồ án · ' . $commercialCatalogCnt . ' xác minh đối tác · ' . $activeCatalogCount . ' đang bật',
            'tone'  => 'blue',
            'icon'  => 'fa-list-check',
        ]) ?>
        <?= admRenderKpiCard([
            'label' => 'Cảnh báo lỗi mã hóa ký tự',
            'value' => admFormatNumber((int)$encAllInfo['total_issues']),
            'sub'   => $encMojiCnt . ' lỗi mã hóa đơn vị tính · ' . $encQmarkCnt . ' mục mất dấu "?"',
            'tone'  => $encAllInfo['total_issues'] > 0 ? 'amber' : 'emerald',
            'icon'  => 'fa-triangle-exclamation',
        ]) ?>
        <?= admRenderKpiCard([
            'label' => 'Dịch vụ cấp khách sạn',
            'value' => admFormatNumber(count($hotelServices)),
            'sub'   => $selectedHotel ? ('KS #' . (int)$selectedHotel['Ma_Khach_San'] . ' · ' . $hotelVerifiedCnt . ' mở đặt · ' . $hotelPendingCnt . ' chờ duyệt') : 'Chưa chọn khách sạn',
            'tone'  => 'cyan',
            'icon'  => 'fa-hotel',
        ]) ?>
        <?= admRenderKpiCard([
            'label' => 'Cấu hình riêng hạng phòng',
            'value' => admFormatNumber(count($roomTypeServices)),
            'sub'   => count($hotelRoomTypes) . ' loại phòng thuộc khách sạn đang chọn',
            'tone'  => 'purple',
            'icon'  => 'fa-bed',
        ]) ?>
    </section>

    <!-- Transparent Encoding Alert Banner for the 9 Corrupted DICHVU Rows -->
    <?php if ((int)$encAllInfo['total_issues'] > 0):
        $encParts = [];
        if ($encMojiCnt > 0) {
            $encParts[] = $encMojiCnt . ' mục lỗi mã hóa đơn vị tính có thể giải mã xác định sang "lượt" (#' . implode(', #', $encAllInfo['mojibake_ids']) . ')';
        }
        if ($encQmarkCnt > 0) {
            $encParts[] = $encQmarkCnt . ' mục dữ liệu thử nghiệm chứa ký tự mất dấu "?" (#' . implode(', #', $encAllInfo['qmark_ids']) . ', 0 đơn phát sinh) — hệ thống KHÔNG tự suy đoán, cần Admin nhập tay chính xác hoặc chuyển Tạm tắt';
        }
        $toggleEncUrl = $dvEnc === 'issues'
            ? (BASE_URL . 'admin/dich-vu/?ma_khach_san=' . (int)$selectedHotelId)
            : (BASE_URL . 'admin/dich-vu/?enc=issues&ma_khach_san=' . (int)$selectedHotelId);
    ?>
    <?= admRenderAlertBanner([
        'key'            => 'services.admin_encoding_diagnostics',
        'severity'       => 'missing_data',
        'category_label' => 'Dữ liệu danh mục',
        'title'          => 'Phát hiện ' . (int)$encAllInfo['total_issues'] . ' / ' . $totalCatalogCount . ' mục dịch vụ dùng chung bị lỗi mã hóa ký tự tiếng Việt',
        'cause'          => 'Chi tiết: ' . implode('; ', $encParts) . '.',
        'action_label'   => $dvEnc === 'issues' ? 'Hiện tất cả dịch vụ' : 'Lọc ' . (int)$encAllInfo['total_issues'] . ' mục lỗi ký tự',
        'action_url'     => $toggleEncUrl,
    ]) ?>
    <?php endif; ?>

    <!-- ═══ PHẦN 1: DANH MỤC DỊCH VỤ DÙNG CHUNG (DICHVU) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-list-check" style="color:#2563eb;margin-right:6px"></i>Danh mục dịch vụ dùng chung</h2>
                <p class="ha-card-sub">Hiển thị <strong><?= count($catalogFiltered) ?></strong> / <?= $totalCatalogCount ?> dịch vụ chuẩn toàn hệ thống.</p>
            </div>
            <?php if ($isAdmin): ?>
            <button type="button" class="ha-btn ha-btn--soft-blue ha-btn--sm" data-dv-action="create">
                <i class="fa-solid fa-plus"></i> Thêm dịch vụ mới
            </button>
            <?php endif; ?>
        </div>

        <form method="GET" action="<?= BASE_URL ?>admin/dich-vu/" class="adm-filter-bar adm-filter-bar--4" style="margin-bottom:14px">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="dvFilterQ">Tìm dịch vụ</label>
                <input id="dvFilterQ" type="text" name="q" value="<?= admEscape($dvKw) ?>" class="ha-input" placeholder="Tìm theo tên, mô tả, đơn vị tính, #ID...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dvFilterLoai">Nhóm dịch vụ</label>
                <select id="dvFilterLoai" name="loai" class="ha-select">
                    <option value="">Tất cả nhóm</option>
                    <?php foreach ($serviceTypeLabels as $tk => $tl): ?>
                    <option value="<?= admEscape($tk) ?>" <?= $dvType === $tk ? 'selected' : '' ?>><?= admEscape($tl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dvFilterSt">Trạng thái</label>
                <select id="dvFilterSt" name="st" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active"   <?= $dvStatus === 'active'   ? 'selected' : '' ?>>Đang hoạt động</option>
                    <option value="inactive" <?= $dvStatus === 'inactive' ? 'selected' : '' ?>>Tạm tắt</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dvFilterEnc">Chất lượng mã hóa</label>
                <select id="dvFilterEnc" name="enc" class="ha-select">
                    <option value="">Tất cả (<?= $totalCatalogCount ?>)</option>
                    <option value="issues" <?= $dvEnc === 'issues' ? 'selected' : '' ?>>Lỗi ký tự (<?= (int)$encAllInfo['total_issues'] ?>)</option>
                    <option value="clean"  <?= $dvEnc === 'clean'  ? 'selected' : '' ?>>Chuẩn UTF-8 (<?= max(0, $totalCatalogCount - (int)$encAllInfo['total_issues']) ?>)</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-filter"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/dich-vu/?ma_khach_san=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
            </div>
        </form>

        <?php if (empty($catalogFiltered)): ?>
            <?= admRenderEmptyState(
                'Không có dịch vụ phù hợp bộ lọc',
                'Thử xóa từ khóa hoặc đặt lại bộ lọc nhóm / trạng thái / mã hóa.',
                'fa-concierge-bell',
                'Xem tất cả dịch vụ',
                BASE_URL . 'admin/dich-vu/?ma_khach_san=' . (int)$selectedHotelId
            ) ?>
        <?php else: ?>
        <div class="adm-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th class="adm-nowrap">Mã</th>
                        <th>Tên dịch vụ &amp; Mô tả</th>
                        <th class="adm-nowrap">Nhóm</th>
                        <th class="adm-nowrap">Đơn vị tính</th>
                        <th class="adm-nowrap">Nguồn xác minh</th>
                        <th>Tiện nghi liên kết</th>
                        <th class="adm-nowrap">Đơn phát sinh</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <?php if ($isAdmin): ?><th class="adm-col-actions">Thao tác</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($catalogFiltered as $dv):
                        $isAct = ($dv['Trang_Thai'] === 'active');
                        $encType = $dv['_enc_issue'];
                        $dvProv = $dv['_provenance'] ?? classifyServiceProvenance((string)($dv['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'), $dv['Nguon_Xac_Minh_URL'] ?? null);
                        $isLegacyDemoDv = isLegacyDemoOrCorruptedServiceName((string)$dv['Ten_Dich_Vu'], (string)$dv['Don_Vi_Tinh']);
                        $editPayload = [
                            'id'   => (int)$dv['Ma_Dich_Vu'],
                            'ten'  => (string)$dv['Ten_Dich_Vu'],
                            'loai' => (string)$dv['Loai_Dich_Vu'],
                            'dvt'  => (string)$dv['Don_Vi_Tinh'],
                            'tn'   => (string)($dv['Ma_Tien_Nghi_Lien_Ket'] ?? ''),
                            'tt'   => (string)$dv['Trang_Thai'],
                            'mota' => (string)($dv['Mo_Ta'] ?? ''),
                            'vmode' => $dvProv['is_commercial'] ? 'commercial' : ($dvProv['is_internal'] ? 'internal' : 'unverified'),
                            'vurl' => (string)($dv['Nguon_Xac_Minh_URL'] ?? ''),
                        ];
                    ?>
                    <tr<?= $dv['_has_enc_err'] ? ' style="background:#fffbeb"' : '' ?>>
                        <td class="adm-nowrap"><span style="color:#64748b;font-weight:700">#<?= (int)$dv['Ma_Dich_Vu'] ?></span></td>
                        <td>
                            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px">
                                <strong><?= admEscape($dv['Ten_Dich_Vu']) ?></strong>
                                <?php if ($encType === 'replacement_qmark'): ?>
                                    <span class="ha-badge ha-badge--red" title="Chuỗi chứa ký tự '?' mất dấu gốc, cần Admin nhập lại thủ công hoặc tắt">Mất dấu "?" · Cần nhập tay</span>
                                <?php elseif ($encType === 'cp437_mojibake'): ?>
                                    <span class="ha-badge ha-badge--amber" title="Đơn vị tính bị lỗi mã hóa ký tự trong dữ liệu gốc">Lỗi mã hóa ĐVT</span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($dv['Mo_Ta'])): ?>
                            <div style="font-size:11.4px;color:#64748b;margin-top:2px"><?= admEscape($dv['Mo_Ta']) ?></div>
                            <?php endif; ?>
                            <?php if (function_exists('boIsLateCheckoutService') && boIsLateCheckoutService((int)$dv['Ma_Dich_Vu'], (string)$dv['Ten_Dich_Vu'])): ?>
                            <div style="font-size:11px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 7px;margin-top:4px;display:inline-block">
                                <i class="fa-regular fa-clock"></i> <?= admEscape(LATE_CHECKOUT_POLICY_DISCLOSURE) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap">
                            <span class="ha-badge ha-badge--slate"><?= admEscape($serviceTypeLabels[$dv['Loai_Dich_Vu']] ?? $dv['Loai_Dich_Vu']) ?></span>
                        </td>
                        <td class="adm-nowrap">
                            <span style="font-weight:700;color:#0f172a"><?= admEscape($dv['_unit_display']) ?></span>
                            <?php if ($dv['_unit_issue'] && $dv['_unit_raw'] !== $dv['_unit_display']): ?>
                            <div style="font-size:10.5px;color:#b45309">Dữ liệu gốc: <code><?= admEscape($dv['_unit_raw']) ?></code></div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap">
                            <span class="ha-badge <?= admEscape($dvProv['badge_class']) ?>" title="<?= admEscape($dvProv['source_url'] !== '' ? ('Nguồn: ' . $dvProv['source_url']) : 'Chưa có chứng từ xác minh') ?>">
                                <?= admEscape($dvProv['label']) ?>
                            </span>
                        </td>
                        <td><?= !empty($dv['Ten_Tien_Nghi']) ? admEscape($dv['Ten_Tien_Nghi']) : '<span style="color:#94a3b8">—</span>' ?></td>
                        <td class="adm-nowrap"><strong><?= (int)$dv['So_Don_Da_Phat_Sinh'] ?></strong> đơn</td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('service', $dv['Trang_Thai']) ?></td>
                        <?php if ($isAdmin): ?>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="adm-icon-btn adm-icon-btn--blue" title="Chỉnh sửa dịch vụ"
                                        data-dv-action="edit"
                                        data-dv-payload="<?= htmlspecialchars(json_encode($editPayload, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen"></i>
                                </button>
                                <?php if (!$isLegacyDemoDv && !$dvProv['is_verified']): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="verify_catalog_service">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$dv['Ma_Dich_Vu'] ?>">
                                    <input type="hidden" name="verification_mode" value="internal">
                                    <button type="submit" class="adm-icon-btn adm-icon-btn--green"
                                            title="Xác nhận là Dịch vụ nội bộ đồ án">
                                        <i class="fa-solid fa-shield-halved"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_catalog">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$dv['Ma_Dich_Vu'] ?>">
                                    <input type="hidden" name="target_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                                    <button type="submit" class="adm-icon-btn <?= $isAct ? 'adm-icon-btn--amber' : 'adm-icon-btn--green' ?>"
                                            title="<?= $isAct ? 'Tạm tắt dịch vụ' : 'Bật hoạt động dịch vụ' ?>">
                                        <i class="fa-solid <?= $isAct ? 'fa-pause' : 'fa-play' ?>"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ PHẦN 2: CHỌN KHÁCH SẠN CẤU HÌNH DỊCH VỤ ═══ -->
    <?php if (empty($manageableHotels)): ?>
        <?= admRenderEmptyState('Chưa có khách sạn nào trong hệ thống', 'Vui lòng tạo khách sạn trước khi cấu hình dịch vụ đi kèm.', 'fa-hotel') ?>
    <?php else: ?>
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/dich-vu/" class="adm-filter-bar adm-filter-bar--2">
            <div class="adm-filter-field">
                <label class="ha-label" for="selHotelId">Khách sạn cần cấu hình dịch vụ (<?= count($manageableHotels) ?> cơ sở)</label>
                <select id="selHotelId" name="ma_khach_san" class="ha-select" data-auto-submit="1">
                    <?php foreach ($manageableHotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $selectedHotelId ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= admEscape($h['Ten_Khach_San']) ?><?= !empty($h['Ten_Doi_Tac']) ? ' — ' . admEscape($h['Ten_Doi_Tac']) : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field" style="align-self:end">
                <span class="ha-badge ha-badge--blue"><?= count($hotelServices) ?> dịch vụ KS</span>
                <span class="ha-badge ha-badge--purple" style="margin-left:4px"><?= count($roomTypeServices) ?> cấu hình phòng</span>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-rotate"></i> Tải cấu hình KS</button>
            </div>
        </form>
    </section>

    <!-- ═══ PHẦN 3: DỊCH VỤ CẤP KHÁCH SẠN (KHACHSAN_DICHVU) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-hotel" style="color:#0284c7;margin-right:6px"></i>Dịch vụ cấp khách sạn: <?= admEscape($selectedHotel['Ten_Khach_San'] ?? '') ?></h2>
                <p class="ha-card-sub">Thiết lập hình thức Thu phí / Miễn phí / Bao gồm trong giá phòng cho khách sạn #<?= (int)$selectedHotelId ?>.</p>
            </div>
        </div>

        <?php if (!empty($catalogActive)): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" id="hotelServiceForm"
              class="adm-filter-bar adm-filter-bar--5"
              style="background:#f8fafc;padding:14px;border-radius:12px;border:1px solid #e2e8f0;margin-bottom:16px">
            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
            <input type="hidden" name="action" value="save_hotel_service">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div class="adm-filter-field">
                <label class="ha-label" for="ksDvId">Dịch vụ từ danh mục *</label>
                <select name="ma_dich_vu" id="ksDvId" class="ha-select" required>
                    <?php if (!empty($verifiedActiveOpts)): ?>
                    <optgroup label="Dịch vụ chuẩn đã xác minh (Nội bộ đồ án / Đối tác)">
                        <?php foreach ($verifiedActiveOpts as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= admEscape($dv['Ten_Dich_Vu']) ?> (<?= admEscape($dv['_unit_display']) ?>) — <?= admEscape($dv['_provenance']['label'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($unverifiedActiveOpts)): ?>
                    <optgroup label="Dịch vụ mẫu (Demo) / chưa xác minh">
                        <?php foreach ($unverifiedActiveOpts as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= admEscape($dv['Ten_Dich_Vu']) ?> (<?= admEscape($dv['_unit_display']) ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($flaggedActiveOpts)): ?>
                    <optgroup label="Mục thử nghiệm / lỗi ký tự (cần chuẩn hóa)">
                        <?php foreach ($flaggedActiveOpts as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= admEscape($dv['Ten_Dich_Vu']) ?> (<?= admEscape($dv['_unit_display']) ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksPricingMode">Hình thức *</label>
                <select name="pricing_mode" id="ksPricingMode" class="ha-select">
                    <option value="paid">Thu phí (VNĐ)</option>
                    <option value="free">Miễn phí (0 ₫)</option>
                    <option value="included">Bao gồm giá phòng (0 ₫)</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksGiaDv">Giá dịch vụ (VNĐ)</label>
                <input type="number" name="gia_dich_vu" id="ksGiaDv" class="ha-input" min="0" step="1000" value="0">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksMinGuests">Từ số khách</label>
                <input type="number" name="ap_dung_tu_so_nguoi" id="ksMinGuests" class="ha-input" min="1" max="50" value="1">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksTrangThai">Trạng thái</label>
                <select name="trang_thai" id="ksTrangThai" class="ha-select">
                    <option value="active">Đang hoạt động</option>
                    <option value="inactive">Tạm tắt</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu cấu hình</button>
            </div>
        </form>
        <?php endif; ?>

        <?php if (empty($hotelServices)): ?>
            <?= admRenderEmptyState('Khách sạn chưa cấu hình dịch vụ đi kèm', 'Chọn dịch vụ từ danh mục chuẩn phía trên để áp dụng cho khách sạn này.', 'fa-bell-concierge') ?>
        <?php else: ?>
        <div class="adm-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Dịch vụ</th>
                        <th class="adm-nowrap">Đơn vị</th>
                        <th class="adm-nowrap">Hình thức</th>
                        <th class="adm-nowrap" style="text-align:right">Giá</th>
                        <th class="adm-nowrap">Điều kiện &amp; Đơn</th>
                        <th class="adm-nowrap">Xác minh &amp; Nguồn</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hotelServices as $hs):
                        $mode = ((int)$hs['Bao_Gom_Trong_Gia_Phong'] === 1) ? 'included' : (((int)$hs['Mien_Phi'] === 1) ? 'free' : 'paid');
                        $hsUnit = function_exists('haFormatServiceUnitDisplay')
                            ? haFormatServiceUnitDisplay((string)$hs['Don_Vi_Tinh'])
                            : ['display' => (string)$hs['Don_Vi_Tinh'], 'has_issue' => false];
                        $isHsAct = ($hs['Trang_Thai'] === 'active');
                        $hsProv  = $hs['_provenance'] ?? classifyServiceProvenance((string)($hs['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'), $hs['Nguon_Xac_Minh_URL'] ?? null);
                        $hsCanVerifyInternal = ($selectedHotelIsInternal && ($hs['DV_Trang_Thai_Xac_Minh'] ?? '') === 'da_xac_minh' && !isLegacyDemoOrCorruptedServiceName((string)$hs['Ten_Dich_Vu'], (string)$hs['Don_Vi_Tinh']));
                    ?>
                    <tr>
                        <td>
                            <strong>#<?= (int)$hs['Ma_Dich_Vu'] ?> · <?= admEscape($hs['Ten_Dich_Vu']) ?></strong>
                            <?php if (function_exists('boIsLateCheckoutService') && boIsLateCheckoutService((int)$hs['Ma_Dich_Vu'], (string)$hs['Ten_Dich_Vu'])): ?>
                            <div style="font-size:11px;color:#92400e;margin-top:2px">
                                <i class="fa-regular fa-clock"></i> <?= admEscape(LATE_CHECKOUT_POLICY_DISCLOSURE) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap"><?= admEscape($hsUnit['display']) ?></td>
                        <td class="adm-nowrap">
                            <span class="ha-badge <?= $mode === 'included' ? 'ha-badge--purple' : ($mode === 'free' ? 'ha-badge--blue' : 'ha-badge--amber') ?>">
                                <?= $mode === 'included' ? 'Bao gồm giá phòng' : ($mode === 'free' ? 'Miễn phí' : 'Thu phí') ?>
                            </span>
                        </td>
                        <td class="adm-money" style="font-weight:800"><?= admFormatMoney((float)$hs['Gia_Dich_Vu']) ?></td>
                        <td class="adm-nowrap">&ge; <?= (int)$hs['Ap_Dung_Tu_So_Nguoi'] ?> khách · <?= (int)$hs['So_Don_Da_Phat_Sinh'] ?> đơn</td>
                        <td class="adm-nowrap">
                            <span class="ha-badge <?= admEscape($hsProv['badge_class']) ?>" title="<?= admEscape($hsProv['source_url'] !== '' ? ('Nguồn: ' . $hsProv['source_url']) : 'Chưa xác minh hiển thị công khai') ?>">
                                <?= admEscape($hsProv['label']) ?>
                            </span>
                        </td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('service', $hs['Trang_Thai']) ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="adm-icon-btn adm-icon-btn--blue" title="Sửa cấu hình dịch vụ KS"
                                        data-dv-action="fill-hotel"
                                        data-dv-payload="<?= htmlspecialchars(json_encode([
                                            'id'     => (int)$hs['Ma_Dich_Vu'],
                                            'mode'   => $mode,
                                            'gia'    => (float)$hs['Gia_Dich_Vu'],
                                            'guests' => (int)$hs['Ap_Dung_Tu_So_Nguoi'],
                                            'tt'     => (string)$hs['Trang_Thai'],
                                        ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen"></i>
                                </button>
                                <?php if ($isAdmin && !$hsProv['is_verified'] && $hsCanVerifyInternal): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="verify_hotel_service">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$hs['Ma_Dich_Vu'] ?>">
                                    <input type="hidden" name="verification_mode" value="internal">
                                    <button type="submit" class="adm-icon-btn adm-icon-btn--green"
                                            title="Xác nhận Dịch vụ nội bộ đồ án">
                                        <i class="fa-solid fa-shield-halved"></i>
                                    </button>
                                </form>
                                <?php elseif ($isAdmin && $hsProv['is_verified']): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="verify_hotel_service">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$hs['Ma_Dich_Vu'] ?>">
                                    <input type="hidden" name="verification_mode" value="revoke">
                                    <button type="submit" class="adm-icon-btn adm-icon-btn--amber"
                                            title="Gỡ xác minh hiển thị công khai">
                                        <i class="fa-solid fa-shield-halved"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_hotel_service">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$hs['Ma_Dich_Vu'] ?>">
                                    <input type="hidden" name="target_status" value="<?= $isHsAct ? 'inactive' : 'active' ?>">
                                    <button type="submit" class="adm-icon-btn <?= $isHsAct ? 'adm-icon-btn--amber' : 'adm-icon-btn--green' ?>"
                                            title="<?= $isHsAct ? 'Tạm tắt' : 'Bật hoạt động' ?>">
                                        <i class="fa-solid <?= $isHsAct ? 'fa-pause' : 'fa-play' ?>"></i>
                                    </button>
                                </form>
                                <?php if ((int)$hs['So_Don_Da_Phat_Sinh'] === 0): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0" data-confirm-submit="Gỡ cấu hình dịch vụ này khỏi khách sạn?">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_hotel_service">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$hs['Ma_Dich_Vu'] ?>">
                                    <button type="submit" class="adm-icon-btn adm-icon-btn--red" title="Gỡ cấu hình (chưa phát sinh đơn)">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ PHẦN 4: CẤU HÌNH RIÊNG THEO LOẠI PHÒNG (LOAI_PHONG_DICHVU) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-bed" style="color:#7c3aed;margin-right:6px"></i>Cấu hình dịch vụ theo loại phòng</h2>
                <p class="ha-card-sub">Thiết lập chính sách miễn phí hoặc bao gồm riêng cho từng hạng phòng thuộc khách sạn #<?= (int)$selectedHotelId ?>.</p>
            </div>
        </div>

        <?php if (!empty($catalogActive) && !empty($hotelRoomTypes)): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" id="roomServiceForm"
              class="adm-filter-bar adm-filter-bar--5"
              style="background:#f8fafc;padding:14px;border-radius:12px;border:1px solid #e2e8f0;margin-bottom:16px">
            <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
            <input type="hidden" name="action" value="save_room_service">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div class="adm-filter-field">
                <label class="ha-label" for="lpRoomId">Loại phòng *</label>
                <select name="ma_loai_phong" id="lpRoomId" class="ha-select" required>
                    <?php foreach ($hotelRoomTypes as $lp): ?>
                    <option value="<?= (int)$lp['Ma_Loai_Phong'] ?>">#<?= (int)$lp['Ma_Loai_Phong'] ?> <?= admEscape($lp['Ten_Loai_Phong']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="lpDvId">Dịch vụ *</label>
                <select name="ma_dich_vu" id="lpDvId" class="ha-select" required>
                    <?php foreach ($cleanActiveOpts as $dv): ?>
                    <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= admEscape($dv['Ten_Dich_Vu']) ?> (<?= admEscape($dv['_unit_display']) ?>)</option>
                    <?php endforeach; ?>
                    <?php if (!empty($flaggedActiveOpts)): ?>
                    <optgroup label="Mục thử nghiệm / lỗi ký tự (cần chuẩn hóa)">
                        <?php foreach ($flaggedActiveOpts as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= admEscape($dv['Ten_Dich_Vu']) ?> (<?= admEscape($dv['_unit_display']) ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="lpPricingMode">Hình thức *</label>
                <select name="pricing_mode" id="lpPricingMode" class="ha-select">
                    <option value="included">Bao gồm giá phòng (0 ₫)</option>
                    <option value="free">Miễn phí (0 ₫)</option>
                    <option value="paid">Thu phí (VNĐ)</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="lpGiaDv">Giá (VNĐ)</label>
                <input type="number" name="gia_dich_vu" id="lpGiaDv" class="ha-input" min="0" step="1000" value="0">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="lpTrangThai">Trạng thái</label>
                <select name="trang_thai" id="lpTrangThai" class="ha-select">
                    <option value="active">Đang hoạt động</option>
                    <option value="inactive">Tạm tắt</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Áp dụng phòng</button>
            </div>
        </form>
        <?php endif; ?>

        <?php if (empty($roomTypeServices)): ?>
            <?= admRenderEmptyState('Chưa có cấu hình dịch vụ riêng theo loại phòng', 'Các hạng phòng hiện áp dụng theo cấu hình dịch vụ chung của khách sạn.', 'fa-bed') ?>
        <?php else: ?>
        <div class="adm-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Loại phòng</th>
                        <th>Dịch vụ</th>
                        <th class="adm-nowrap">Hình thức</th>
                        <th class="adm-nowrap" style="text-align:right">Giá</th>
                        <th class="adm-nowrap">Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($roomTypeServices as $lps):
                        $lpMode = ((int)$lps['Bao_Gom_Trong_Gia_Phong'] === 1) ? 'included' : (((int)$lps['Mien_Phi'] === 1) ? 'free' : 'paid');
                        $lpUnit = function_exists('haFormatServiceUnitDisplay')
                            ? haFormatServiceUnitDisplay((string)$lps['Don_Vi_Tinh'])
                            : ['display' => (string)$lps['Don_Vi_Tinh']];
                        $isLpAct = ($lps['Trang_Thai'] === 'active');
                    ?>
                    <tr>
                        <td><strong>#<?= (int)$lps['Ma_Loai_Phong'] ?> · <?= admEscape($lps['Ten_Loai_Phong']) ?></strong></td>
                        <td>#<?= (int)$lps['Ma_Dich_Vu'] ?> <?= admEscape($lps['Ten_Dich_Vu']) ?> (<?= admEscape($lpUnit['display']) ?>)</td>
                        <td class="adm-nowrap">
                            <span class="ha-badge <?= $lpMode === 'included' ? 'ha-badge--purple' : ($lpMode === 'free' ? 'ha-badge--blue' : 'ha-badge--amber') ?>">
                                <?= $lpMode === 'included' ? 'Bao gồm giá phòng' : ($lpMode === 'free' ? 'Miễn phí' : 'Thu phí') ?>
                            </span>
                        </td>
                        <td class="adm-money" style="font-weight:800"><?= admFormatMoney((float)$lps['Gia_Dich_Vu']) ?></td>
                        <td class="adm-nowrap"><?= admRenderStatusBadge('service', (string)$lps['Trang_Thai']) ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline;margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_room_service">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="ma_loai_phong" value="<?= (int)$lps['Ma_Loai_Phong'] ?>">
                                    <input type="hidden" name="ma_dich_vu" value="<?= (int)$lps['Ma_Dich_Vu'] ?>">
                                    <input type="hidden" name="target_status" value="<?= $isLpAct ? 'inactive' : 'active' ?>">
                                    <button type="submit" class="adm-icon-btn <?= $isLpAct ? 'adm-icon-btn--amber' : 'adm-icon-btn--green' ?>"
                                            title="<?= $isLpAct ? 'Tạm tắt' : 'Bật hoạt động' ?>">
                                        <i class="fa-solid <?= $isLpAct ? 'fa-pause' : 'fa-play' ?>"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<?php if ($isAdmin): ?>
<!-- Create / Edit Shared Service Catalog Modal -->
<div class="ha-modal-backdrop" id="dvCatalogModal" role="dialog" aria-modal="true" aria-labelledby="dvModalTitle">
    <div class="ha-modal" style="max-width:640px">
        <div class="ha-modal-head">
            <h3 class="ha-modal-title" id="dvModalTitle">Thêm dịch vụ vào danh mục dùng chung</h3>
            <button type="button" class="adm-icon-btn" data-adm-modal-close="dvCatalogModal" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" id="catalogForm">
            <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                <input type="hidden" name="csrf_token" value="<?= admEscape($csrf) ?>">
                <input type="hidden" name="action" value="save_catalog">
                <input type="hidden" name="ma_dich_vu" id="catMaDichVu" value="0">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="catTenDichVu">Tên dịch vụ *</label>
                    <input type="text" name="ten_dich_vu" id="catTenDichVu" required maxlength="150" class="ha-input" placeholder="VD: Bữa sáng Buffet">
                </div>
                <div>
                    <label class="ha-label" for="catLoaiDichVu">Nhóm dịch vụ</label>
                    <select name="loai_dich_vu" id="catLoaiDichVu" class="ha-select">
                        <?php foreach ($serviceTypeLabels as $k => $lbl): ?>
                        <option value="<?= admEscape($k) ?>"><?= admEscape($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="catDonViTinh">Đơn vị tính *</label>
                    <input type="text" name="don_vi_tinh" id="catDonViTinh" required maxlength="50" class="ha-input" placeholder="suất/ngày, lượt, kg">
                </div>
                <div>
                    <label class="ha-label" for="catTienNghi">Liên kết tiện nghi</label>
                    <select name="ma_tien_nghi_lien_ket" id="catTienNghi" class="ha-select">
                        <option value="">Không liên kết</option>
                        <?php foreach ($amenitiesList as $tn): ?>
                        <option value="<?= (int)$tn['Ma_Tien_Nghi'] ?>"><?= admEscape($tn['Ten_Tien_Nghi']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="catTrangThai">Trạng thái</label>
                    <select name="trang_thai" id="catTrangThai" class="ha-select">
                        <option value="active">Đang hoạt động</option>
                        <option value="inactive">Tạm tắt</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="catVerifyMode">Nguồn xác minh</label>
                    <select name="verification_mode" id="catVerifyMode" class="ha-select">
                        <option value="unverified">Chưa xác minh</option>
                        <option value="internal">Dịch vụ nội bộ đồ án</option>
                        <option value="commercial">Xác minh đối tác (có URL)</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="catVerifyUrl">URL nguồn xác minh (nếu là đối tác)</label>
                    <input type="text" name="nguon_xac_minh_url" id="catVerifyUrl" maxlength="500" class="ha-input" placeholder="https://... hoặc để trống nếu nội bộ">
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="catMoTa">Mô tả chi tiết dịch vụ</label>
                    <textarea name="mo_ta" id="catMoTa" rows="2" class="ha-textarea" placeholder="Mô tả điều kiện, thời gian phục vụ (tùy chọn)"></textarea>
                </div>
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft" data-adm-modal-close="dvCatalogModal">Hủy</button>
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu danh mục</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
function dvTogglePrice(modeId, priceId) {
    var modeEl = document.getElementById(modeId);
    var priceEl = document.getElementById(priceId);
    if (!modeEl || !priceEl) return;
    if (modeEl.value === 'free' || modeEl.value === 'included') {
        priceEl.value = '0';
        priceEl.readOnly = true;
        priceEl.style.backgroundColor = '#f1f5f9';
    } else {
        priceEl.readOnly = false;
        priceEl.style.backgroundColor = '#ffffff';
    }
}
function dvOpenCreateModal() {
    var form = document.getElementById('catalogForm');
    if (form) form.reset();
    var el = document.getElementById('catMaDichVu');
    if (el) el.value = '0';
    var st = document.getElementById('catTrangThai');
    if (st) st.value = 'active';
    var vm = document.getElementById('catVerifyMode');
    if (vm) vm.value = 'unverified';
    var vu = document.getElementById('catVerifyUrl');
    if (vu) vu.value = '';
    var t = document.getElementById('dvModalTitle');
    if (t) t.textContent = 'Thêm dịch vụ vào danh mục dùng chung';
    if (window.admOpenModal) window.admOpenModal('dvCatalogModal');
}
function dvOpenEditModal(data) {
    if (!data) return;
    document.getElementById('catMaDichVu').value = data.id;
    document.getElementById('catTenDichVu').value = data.ten;
    document.getElementById('catLoaiDichVu').value = data.loai;
    document.getElementById('catDonViTinh').value = data.dvt;
    document.getElementById('catTienNghi').value = data.tn;
    document.getElementById('catTrangThai').value = data.tt;
    document.getElementById('catMoTa').value = data.mota;
    var vm = document.getElementById('catVerifyMode');
    if (vm && data.vmode) vm.value = data.vmode;
    var vu = document.getElementById('catVerifyUrl');
    if (vu) vu.value = data.vurl || '';
    var t = document.getElementById('dvModalTitle');
    if (t) t.textContent = 'Chỉnh sửa dịch vụ dùng chung #' + data.id;
    if (window.admOpenModal) window.admOpenModal('dvCatalogModal');
}
function dvFillHotelForm(data) {
    if (!data) return;
    document.getElementById('ksDvId').value = data.id;
    document.getElementById('ksPricingMode').value = data.mode;
    document.getElementById('ksGiaDv').value = data.gia;
    document.getElementById('ksMinGuests').value = data.guests;
    document.getElementById('ksTrangThai').value = data.tt;
    dvTogglePrice('ksPricingMode', 'ksGiaDv');
    var sec = document.getElementById('hotelServiceForm');
    if (sec && sec.scrollIntoView) sec.scrollIntoView({ behavior: 'smooth', block: 'center' });
}
document.addEventListener('DOMContentLoaded', function () {
    dvTogglePrice('ksPricingMode', 'ksGiaDv');
    dvTogglePrice('lpPricingMode', 'lpGiaDv');

    var ksMode = document.getElementById('ksPricingMode');
    if (ksMode) {
        ksMode.addEventListener('change', function () {
            dvTogglePrice('ksPricingMode', 'ksGiaDv');
        });
    }
    var lpMode = document.getElementById('lpPricingMode');
    if (lpMode) {
        lpMode.addEventListener('change', function () {
            dvTogglePrice('lpPricingMode', 'lpGiaDv');
        });
    }
    document.addEventListener('click', function (ev) {
        var btn = ev.target && ev.target.closest ? ev.target.closest('[data-dv-action]') : null;
        if (!btn) return;
        var act = btn.getAttribute('data-dv-action');
        if (act === 'create') {
            dvOpenCreateModal();
            return;
        }
        var raw = btn.getAttribute('data-dv-payload') || '';
        if (!raw) return;
        try {
            var data = JSON.parse(raw);
            if (act === 'edit') dvOpenEditModal(data);
            else if (act === 'fill-hotel') dvFillHotelForm(data);
        } catch (err) {}
    });
});
</script>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
