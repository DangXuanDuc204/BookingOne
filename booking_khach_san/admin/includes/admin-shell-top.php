<?php
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
}

$_isHotelAdmin = (function_exists('isHotelAdmin') && isHotelAdmin());
$_isOperator   = (function_exists('isOperator') && isOperator());
$_isAdmin      = (function_exists('isAdmin') && isAdmin());
$_isAdmV2      = ($_isHotelAdmin || $_isOperator || $_isAdmin);

if ($_isAdmV2 && is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}
if ($_isHotelAdmin && is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

$_admUserRole = function_exists('currentUserRole') ? (string)currentUserRole() : '';
$_admRoleMeta = function_exists('admGetRoleMeta')
    ? admGetRoleMeta($_admUserRole)
    : [
        'key'         => $_admUserRole,
        'label'       => $_isHotelAdmin ? 'Quản trị KS' : ($_isOperator ? 'Vận hành' : 'Admin Tổng'),
        'short_label' => $_isHotelAdmin ? 'Quản trị KS' : ($_isOperator ? 'Vận hành' : 'Admin Tổng'),
        'brand_sub'   => $_isHotelAdmin ? 'QUẢN TRỊ KHÁCH SẠN' : ($_isOperator ? 'VẬN HÀNH NỀN TẢNG' : 'QUẢN TRỊ TOÀN HỆ THỐNG'),
        'portal_name' => $_isHotelAdmin ? 'Hệ thống quản trị khách sạn' : ($_isOperator ? 'Trung tâm vận hành BookingOne' : 'Hệ thống quản trị BookingOne'),
        'body_class'  => $_isHotelAdmin ? 'adm-role-hotel' : ($_isOperator ? 'adm-role-operator' : 'adm-role-admin'),
        'tag_class'   => $_isHotelAdmin ? 'adm-role-tag--hotel' : ($_isOperator ? 'adm-role-tag--operator' : 'adm-role-tag--admin'),
        'avatar_icon' => $_isHotelAdmin ? 'fa-hotel' : ($_isOperator ? 'fa-headset' : 'fa-shield-halved'),
    ];

$_admTitle = isset($pageTitle) ? (string)$pageTitle : ('Quản trị – ' . SITE_NAME);
$_admShortTitle = trim(preg_replace('/\s*[–-]\s*' . preg_quote(SITE_NAME, '/') . '.*$/u', '', $_admTitle));
if ($_admShortTitle === '') {
    $_admShortTitle = 'Quản trị hệ thống';
}

$_scriptNorm = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$_admIsActive = static function (string $needle) use ($_scriptNorm): string {
    return (strpos($_scriptNorm, $needle) !== false) ? 'active' : '';
};

$_admPendingNotif = 0;
$_admNotifUrl = BASE_URL . 'admin/yeu-cau-dat-phong/';
$_admShellCounts = [
    'requests_open'       => 0,
    'partners_pending'    => 0,
    'hotels_pending'      => 0,
    'refunds_open'        => 0,
    'bookings_pending'    => 0,
    'payments_pending'    => 0,
    'commissions_pending' => 0,
    'extensions_pending'  => 0,
    'messages_unread'     => 0,
    'tickets_open'        => 0,
];
$_haShellManaged = [];
$_haShellSelectedId = 0;
$_haShellSelectedHotel = null;
$_haShellCoverMap = [];

try {
    if (isset($db) && $db instanceof PDO) {
        if ($_isAdmin || $_isOperator) {
            try {
                $_admShellCounts['requests_open'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')")->fetchColumn();
            } catch (Throwable $e) {
                $_admShellCounts['requests_open'] = 0;
            }
            try {
                $_admShellCounts['partners_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_HOP_TAC WHERE Trang_Thai IN ('pending','moi_tiep_nhan','dang_xac_minh','can_bo_sung')")->fetchColumn();
            } catch (Throwable $e) {
                $_admShellCounts['partners_pending'] = 0;
            }
            try {
                $_admShellCounts['hotels_pending'] = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'pending'")->fetchColumn();
            } catch (Throwable $e) {
                $_admShellCounts['hotels_pending'] = 0;
            }
            try {
                $_admShellCounts['refunds_open'] = (int)$db->query("SELECT COUNT(*) FROM HOANTIEN WHERE Trang_Thai IN ('cho_xu_ly','da_chap_thuan','cho_doi_soat_vnpay')")->fetchColumn();
            } catch (Throwable $e) {
                $_admShellCounts['refunds_open'] = 0;
            }
            try {
                $_admShellCounts['messages_unread'] = (int)$db->query("SELECT COUNT(*) FROM TINNHAN_KHACHSAN WHERE Vai_Tro_Gui = 'customer' AND Da_Doc = 0")->fetchColumn();
            } catch (Throwable $e) {
                $_admShellCounts['messages_unread'] = 0;
            }
            try {
                $_admShellCounts['tickets_open'] = (int)$db->query("SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Trang_Thai IN ('moi','dang_xu_ly')")->fetchColumn();
            } catch (Throwable $e) {
                $_admShellCounts['tickets_open'] = 0;
            }
            if ($_isAdmin) {
                try {
                    if (!function_exists('boBuildBookingScopeWhere') && is_file(__DIR__ . '/../../includes/data-scope-functions.php')) {
                        require_once __DIR__ . '/../../includes/data-scope-functions.php';
                    }
                    $_admPendingScopeSql = function_exists('boBuildBookingScopeWhere')
                        ? boBuildBookingScopeWhere('dp', 'k', 'operational')
                        : 'COALESCE(k.An_Danh_Muc_Chinh, 0) = 0';
                    $_admShellCounts['bookings_pending'] = (int)$db->query("
                        SELECT COUNT(*)
                        FROM DATPHONG dp
                        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                        WHERE dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'
                          AND {$_admPendingScopeSql}
                    ")->fetchColumn();
                } catch (Throwable $e) {
                    $_admShellCounts['bookings_pending'] = 0;
                }
            }

            $_admModPending = $_admShellCounts['partners_pending'] + $_admShellCounts['hotels_pending'];
            $_admPendingNotif = $_admShellCounts['requests_open'] + $_admModPending + $_admShellCounts['refunds_open'];
            if ($_admShellCounts['requests_open'] > 0) {
                $_admNotifUrl = BASE_URL . 'admin/yeu-cau-dat-phong/';
            } elseif ($_admModPending > 0) {
                $_admNotifUrl = BASE_URL . 'admin/kiem-duyet-khach-san/' . ($_admShellCounts['hotels_pending'] > 0 ? '?tab=hotels&status=pending' : '?tab=applications');
            } elseif ($_admShellCounts['refunds_open'] > 0) {
                $_admNotifUrl = BASE_URL . 'admin/hoan-tien/';
            }
        } elseif ($_isHotelAdmin) {
            $hmPath = __DIR__ . '/../../includes/hotel-management-functions.php';
            if (is_file($hmPath)) {
                require_once $hmPath;
                $_haShellManaged = getManageableHotelsForPartner($db, currentUserId(), currentUserRole());
                $_haShellSelectedId = resolvePartnerActiveHotelScope($_haShellManaged);
                // [BC173 / WR-HA-002] Enforce Manager PIN gate when Hotel Admin selects a PIN-protected hotel (opt-in only; default 0)
                if (
                    $_haShellSelectedId > 0
                    && strpos($_scriptNorm, 'xac-thuc-pin.php') === false
                    && strpos($_scriptNorm, 'dang-xuat.php') === false
                    && function_exists('boRequireHotelManagerPinOrRedirect')
                ) {
                    boRequireHotelManagerPinOrRedirect(
                        $db,
                        $_haShellSelectedId,
                        (string)($_SERVER['REQUEST_URI'] ?? (BASE_URL . 'admin/'))
                    );
                }
                if (!empty($_haShellManaged)) {
                    $allIds = array_map(static fn($h) => (int)$h['Ma_Khach_San'], $_haShellManaged);
                    $_haShellCoverMap = getHotelCoverImageMap($db, $allIds);
                    foreach ($_haShellManaged as $_hItem) {
                        if ((int)$_hItem['Ma_Khach_San'] === $_haShellSelectedId) {
                            $_haShellSelectedHotel = $_hItem;
                            break;
                        }
                    }
                    $scopeIds = $_haShellSelectedId > 0 ? [$_haShellSelectedId] : $allIds;
                    $ids = implode(',', $scopeIds);
                    try {
                        $_admShellCounts['bookings_pending'] = (int)$db->query("SELECT COUNT(*) FROM DATPHONG WHERE Ma_Khach_San IN ($ids) AND Trang_Thai_Dat_Phong = 'cho_xac_nhan'")->fetchColumn();
                    } catch (Throwable $e) {
                        $_admShellCounts['bookings_pending'] = 0;
                    }
                    try {
                        $_admShellCounts['extensions_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_GIA_HAN WHERE Ma_Khach_San IN ($ids) AND Trang_Thai = 'cho_duyet'")->fetchColumn();
                    } catch (Throwable $e) {
                        $_admShellCounts['extensions_pending'] = 0;
                    }
                    try {
                        $_admShellCounts['payments_pending'] = (int)$db->query("
                            SELECT COUNT(*) FROM (
                                SELECT DISTINCT dp.Ma_Dat_Phong
                                FROM DATPHONG dp
                                LEFT JOIN THANHTOAN tt ON tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'cho_thanh_toan'
                                WHERE dp.Ma_Khach_San IN ($ids)
                                  AND dp.Trang_Thai_Dat_Phong != 'da_huy'
                                  AND (dp.Trang_Thai_Thanh_Toan = 'cho_xac_nhan_coc' OR tt.Ma_Thanh_Toan IS NOT NULL)
                            ) t_pay_pend
                        ")->fetchColumn();
                    } catch (Throwable $e) {
                        $_admShellCounts['payments_pending'] = 0;
                    }
                    try {
                        $_admShellCounts['commissions_pending'] = (int)$db->query("
                            SELECT COUNT(*)
                            FROM KY_QUYET_TOAN_HOA_HONG
                            WHERE Ma_Khach_San IN ($ids)
                              AND Trang_Thai IN ('nhap', 'cho_xac_nhan_chi')
                        ")->fetchColumn();
                    } catch (Throwable $e) {
                        $_admShellCounts['commissions_pending'] = 0;
                    }
                    try {
                        $_admShellCounts['messages_unread'] = (int)$db->query("SELECT COUNT(*) FROM TINNHAN_KHACHSAN WHERE Ma_Khach_San IN ($ids) AND Vai_Tro_Gui = 'customer' AND Da_Doc = 0")->fetchColumn();
                    } catch (Throwable $e) {
                        $_admShellCounts['messages_unread'] = 0;
                    }
                    $_admPendingNotif = $_admShellCounts['bookings_pending']
                        + $_admShellCounts['extensions_pending']
                        + $_admShellCounts['payments_pending']
                        + $_admShellCounts['commissions_pending'];
                    if ($_admShellCounts['bookings_pending'] > 0 || $_admShellCounts['extensions_pending'] > 0) {
                        $_admNotifUrl = BASE_URL . 'admin/dat-phong/?status=cho_xac_nhan' . ($_haShellSelectedId > 0 ? '&hotel_id=' . $_haShellSelectedId : '');
                    } elseif ($_admShellCounts['payments_pending'] > 0) {
                        $_admNotifUrl = BASE_URL . 'admin/thanh-toan/?status=cho_thanh_toan' . ($_haShellSelectedId > 0 ? '&hotel_id=' . $_haShellSelectedId : '');
                    } elseif ($_admShellCounts['commissions_pending'] > 0) {
                        $_admNotifUrl = BASE_URL . 'admin/hoa-hong/' . ($_haShellSelectedId > 0 ? '?hotel_id=' . $_haShellSelectedId : '');
                    } else {
                        $_admNotifUrl = BASE_URL . 'admin/dat-phong/' . ($_haShellSelectedId > 0 ? '?hotel_id=' . $_haShellSelectedId : '');
                    }
                }
            }
        }
    }
} catch (Throwable $e) {
    $_admPendingNotif = 0;
}

$_admModBadgeTotal = $_admShellCounts['partners_pending'] + $_admShellCounts['hotels_pending'];
$_admBodyClass = $_isAdmV2 ? trim('adm-v2 ' . ($_admRoleMeta['body_class'] ?? '')) : '';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($_admTitle) ?></title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%230064D2'/%3E%3Ctext x='32' y='44' font-family='Arial' font-size='34' font-weight='bold' text-anchor='middle' fill='white'%3EB%3C/text%3E%3C/svg%3E">
    <link rel="stylesheet" href="<?= asset('assets/vendor/fonts/inter/inter.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/vendor/fonts/inter/inter.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/vendor/fontawesome/css/all.min.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/responsive.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/css/responsive.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/design-system.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/css/design-system.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/admin.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/css/admin.css') ?>">
    <?php if ($_isAdmV2 && is_file(__DIR__ . '/../../assets/css/admin-v2.css')): ?>
    <link rel="stylesheet" href="<?= asset('assets/css/admin-v2.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/css/admin-v2.css') ?>">
    <?php endif; ?>
</head>
<body<?= $_admBodyClass !== '' ? (' class="' . e($_admBodyClass) . '"') : '' ?>>
<div class="adm-shell">
    <div class="adm-backdrop" id="admDrawerBackdrop"></div>
    <aside class="adm-sidebar" id="admSidebar" aria-label="Menu quản trị">
        <div class="adm-brand">
            <?php if ($_isHotelAdmin):
                $_sbBrandTitle = $_haShellSelectedHotel ? (string)$_haShellSelectedHotel['Ten_Khach_San'] : 'BookingOne';
                $_sbBrandSub   = $_haShellSelectedHotel ? ('BOOKINGONE · KS #' . (int)$_haShellSelectedHotel['Ma_Khach_San']) : 'QUẢN TRỊ KHÁCH SẠN';
                $_sbCoverItem  = $_haShellSelectedHotel ? ($_haShellCoverMap[(int)$_haShellSelectedHotel['Ma_Khach_San']] ?? null) : null;
            ?>
            <a href="<?= BASE_URL ?>admin/" class="ha-sb-brand" title="<?= e($_sbBrandTitle) ?>">
                <span class="ha-sb-avatar">
                    <?php if (!empty($_sbCoverItem['has_real_image'])): ?>
                        <img src="<?= e($_sbCoverItem['url']) ?>" alt="<?= e($_sbBrandTitle) ?>">
                    <?php else: ?>
                        <i class="fa-solid fa-hotel"></i>
                    <?php endif; ?>
                </span>
                <span style="min-width:0">
                    <span class="ha-sb-title" style="display:block"><?= e($_sbBrandTitle) ?></span>
                    <span class="ha-sb-sub" style="display:block"><?= e($_sbBrandSub) ?></span>
                </span>
            </a>
            <?php elseif ($_isOperator || $_isAdmin): ?>
            <a href="<?= BASE_URL ?>admin/" class="ha-sb-brand" title="<?= e($_admRoleMeta['portal_name']) ?>">
                <span class="ha-sb-avatar">
                    <i class="fa-solid <?= e($_admRoleMeta['avatar_icon']) ?>"></i>
                </span>
                <span style="min-width:0">
                    <span class="ha-sb-title" style="display:block">BookingOne</span>
                    <span class="ha-sb-sub" style="display:block"><?= e($_admRoleMeta['brand_sub']) ?></span>
                </span>
            </a>
            <?php else: ?>
            <a href="<?= BASE_URL ?>admin/" class="adm-brand-link">
                <i class="fa-solid fa-hotel"></i>
                <span>BookingOne</span>
                <span class="adm-brand-badge"><?= e($_admRoleMeta['short_label']) ?></span>
            </a>
            <?php endif; ?>
            <button type="button" class="adm-sidebar-close" id="admSidebarClose" aria-label="Đóng menu">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <?php if ($_isHotelAdmin): ?>
        <div class="adm-hotel-switcher">
            <div class="adm-hotel-switcher-lbl">
                <span><i class="fa-solid fa-right-left" style="color:#94a3b8;margin-right:5px" aria-hidden="true"></i> Đổi khách sạn</span>
                <span class="ha-sw-count"><?= count($_haShellManaged) ?></span>
            </div>
            <?php if (empty($_haShellManaged)): ?>
                <div style="font-size:11.5px;color:#fcd34d;padding:4px 2px">Chưa có khách sạn được phân công</div>
            <?php else: ?>
                <form method="GET" action="" style="margin:0">
                    <label for="admHotelSwitcherSelect" class="sr-only">Chọn khách sạn đang quản lý</label>
                    <select id="admHotelSwitcherSelect" name="switch_hotel_id" aria-label="Chọn khách sạn đang quản lý" data-auto-submit="1">
                        <option value="0" <?= $_haShellSelectedId === 0 ? 'selected' : '' ?>>
                            Tất cả KS được giao (<?= count($_haShellManaged) ?>)
                        </option>
                        <?php foreach ($_haShellManaged as $_hOpt): ?>
                        <option value="<?= (int)$_hOpt['Ma_Khach_San'] ?>" <?= (int)$_hOpt['Ma_Khach_San'] === $_haShellSelectedId ? 'selected' : '' ?>>
                            #<?= (int)$_hOpt['Ma_Khach_San'] ?> · <?= e($_hOpt['Ten_Khach_San']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <nav class="adm-nav" aria-label="Điều hướng chính">
            <?php if ($_isHotelAdmin): ?>
            <!-- ═══ HOTEL ADMIN SIDEBAR (BC175 — 15/15 ROUTES IN 4 COLLAPSIBLE DOMAIN GROUPS) ═══ -->
            <div class="adm-nav-group" data-adm-nav-group="ha_overview">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ha_overview" aria-expanded="true" aria-controls="admNavItems_ha_overview">
                    <span>Tổng quan</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ha_overview">
                    <a href="<?= BASE_URL ?>admin/" class="adm-nav-link <?= preg_match('#/admin/index\.php$#', $_scriptNorm) ? 'active' : '' ?>">
                        <i class="fa-solid fa-table-columns" aria-hidden="true"></i><span>Bảng điều khiển</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="ha_ops_booking">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ha_ops_booking" aria-expanded="true" aria-controls="admNavItems_ha_ops_booking">
                    <span>Vận hành &amp; Đặt phòng</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ha_ops_booking">
                    <?php $_haBkNavBadge = (int)$_admShellCounts['bookings_pending'] + (int)$_admShellCounts['extensions_pending']; ?>
                    <a href="<?= BASE_URL ?>admin/dat-phong/" class="adm-nav-link <?= ($_admIsActive('/admin/dat-phong/') && !$_admIsActive('check-in-out.php')) ? 'active' : '' ?>">
                        <i class="fa-solid fa-calendar-check" aria-hidden="true"></i><span>Booking &amp; Đặt phòng</span>
                        <?php if ($_haBkNavBadge > 0): ?>
                            <span class="adm-nav-badge adm-nav-badge--amber" title="<?= (int)$_admShellCounts['bookings_pending'] ?> đơn chờ XN<?= $_admShellCounts['extensions_pending'] > 0 ? (' · ' . (int)$_admShellCounts['extensions_pending'] . ' yêu cầu gia hạn') : '' ?>"><?= $_haBkNavBadge ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php" class="adm-nav-link <?= $_admIsActive('check-in-out.php') ?>">
                        <i class="fa-solid fa-bell-concierge" aria-hidden="true"></i><span>Check-in / Check-out</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/phong/" class="adm-nav-link <?= $_admIsActive('/admin/phong/') ?>">
                        <i class="fa-solid fa-door-closed" aria-hidden="true"></i><span>Phòng vật lý</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/ton-phong/" class="adm-nav-link <?= $_admIsActive('/admin/ton-phong/') ?>">
                        <i class="fa-solid fa-calendar-days" aria-hidden="true"></i><span>Lịch tồn phòng</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="ha_hotel_pricing">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ha_hotel_pricing" aria-expanded="true" aria-controls="admNavItems_ha_hotel_pricing">
                    <span>Khách sạn &amp; Giá</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ha_hotel_pricing">
                    <a href="<?= BASE_URL ?>admin/khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/khach-san/') && !$_admIsActive('kiem-ke-du-lieu.php') && !$_admIsActive('bao-cao.php')) ? 'active' : '' ?>">
                        <i class="fa-solid fa-hotel" aria-hidden="true"></i><span>Thông tin khách sạn</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/loai-phong/" class="adm-nav-link <?= $_admIsActive('/admin/loai-phong/') ?>">
                        <i class="fa-solid fa-bed" aria-hidden="true"></i><span>Quản lý loại phòng</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/gia-phong/" class="adm-nav-link <?= $_admIsActive('/admin/gia-phong/') ?>">
                        <i class="fa-solid fa-tags" aria-hidden="true"></i><span>Quản lý giá phòng</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/dich-vu/" class="adm-nav-link <?= $_admIsActive('/admin/dich-vu/') ?>">
                        <i class="fa-solid fa-concierge-bell" aria-hidden="true"></i><span>Dịch vụ đi kèm</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="ha_engage_finance">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ha_engage_finance" aria-expanded="true" aria-controls="admNavItems_ha_engage_finance">
                    <span>Tương tác &amp; Tài chính</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ha_engage_finance">
                    <a href="<?= BASE_URL ?>admin/tin-nhan/" class="adm-nav-link <?= $_admIsActive('/admin/tin-nhan/') ?>">
                        <i class="fa-solid fa-comments" aria-hidden="true"></i><span>Tin nhắn khách hàng</span>
                        <?php if ($_admShellCounts['messages_unread'] > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admShellCounts['messages_unread'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/danh-gia/" class="adm-nav-link <?= $_admIsActive('/admin/danh-gia/') ?>">
                        <i class="fa-solid fa-star" aria-hidden="true"></i><span>Đánh giá khách hàng</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/thanh-toan/" class="adm-nav-link <?= $_admIsActive('/admin/thanh-toan/') ?>">
                        <i class="fa-solid fa-credit-card" aria-hidden="true"></i><span>Thanh toán</span>
                        <?php if ($_admShellCounts['payments_pending'] > 0): ?>
                            <span class="adm-nav-badge adm-nav-badge--amber" title="Giao dịch / đặt cọc chờ xử lý"><?= (int)$_admShellCounts['payments_pending'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/hoa-hong/" class="adm-nav-link <?= $_admIsActive('/admin/hoa-hong/') ?>">
                        <i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i><span>Đối soát hoa hồng</span>
                        <?php if ($_admShellCounts['commissions_pending'] > 0): ?>
                            <span class="adm-nav-badge" title="Kỳ quyết toán hoa hồng cần xử lý"><?= (int)$_admShellCounts['commissions_pending'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-nav-link <?= $_admIsActive('hop-dong.php') ?>">
                        <i class="fa-solid fa-file-contract" aria-hidden="true"></i><span>Hợp đồng đối tác</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="adm-nav-link <?= $_admIsActive('bao-cao.php') ?>">
                        <i class="fa-solid fa-chart-line" aria-hidden="true"></i><span>Thống kê doanh thu</span>
                    </a>
                </div>
            </div>

            <?php elseif ($_isOperator): ?>
            <!-- ═══ OPERATOR SIDEBAR (BC175 — 13/13 OPS-PERMITTED ROUTES IN 3 COLLAPSIBLE GROUPS) ═══ -->
            <div class="adm-nav-group" data-adm-nav-group="ops_queues">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ops_queues" aria-expanded="true" aria-controls="admNavItems_ops_queues">
                    <span>Hàng đợi công việc</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ops_queues">
                    <a href="<?= BASE_URL ?>admin/" class="adm-nav-link <?= preg_match('#/admin/index\.php$#', $_scriptNorm) ? 'active' : '' ?>">
                        <i class="fa-solid fa-gauge-high" aria-hidden="true"></i><span>Tổng quan vận hành</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="adm-nav-link <?= $_admIsActive('/admin/yeu-cau-dat-phong/') ?>">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span>Yêu cầu đặt phòng</span>
                        <?php if ($_admShellCounts['requests_open'] > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admShellCounts['requests_open'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="adm-nav-link <?= $_admIsActive('/admin/ho-tro-don/') ?>">
                        <i class="fa-solid fa-headset" aria-hidden="true"></i><span>Hỗ trợ hủy / đổi ngày</span>
                    </a>
                    <?php $_admOpsInboxBadge = $_admShellCounts['messages_unread'] + $_admShellCounts['tickets_open']; ?>
                    <a href="<?= BASE_URL ?>admin/tin-nhan/" class="adm-nav-link <?= $_admIsActive('/admin/tin-nhan/') ?>">
                        <i class="fa-solid fa-comments" aria-hidden="true"></i><span>Tin nhắn &amp; Phiếu hỗ trợ</span>
                        <?php if ($_admOpsInboxBadge > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admOpsInboxBadge ?></span>
                        <?php endif; ?>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="ops_moderation">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ops_moderation" aria-expanded="true" aria-controls="admNavItems_ops_moderation">
                    <span>Hỗ trợ &amp; Kiểm duyệt</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ops_moderation">
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/kiem-duyet-khach-san/') && !$_admIsActive('hop-dong.php')) ? 'active' : '' ?>" title="Kiểm duyệt đối tác &amp; khách sạn">
                        <i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><span>Kiểm duyệt đối tác</span>
                        <?php if ($_admModBadgeTotal > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admModBadgeTotal ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-nav-link <?= $_admIsActive('hop-dong.php') ?>">
                        <i class="fa-solid fa-file-contract" aria-hidden="true"></i><span>Hợp đồng đối tác</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="adm-nav-link <?= $_admIsActive('/admin/kiem-duyet-anh/') ?>">
                        <i class="fa-solid fa-images" aria-hidden="true"></i><span>Kiểm duyệt ảnh</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="adm-nav-link <?= $_admIsActive('kiem-ke-du-lieu.php') ?>">
                        <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i><span>Kiểm kê dữ liệu KS</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/danh-gia/" class="adm-nav-link <?= $_admIsActive('/admin/danh-gia/') ?>">
                        <i class="fa-solid fa-star" aria-hidden="true"></i><span>Đánh giá khách sạn</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/cam-nang/" class="adm-nav-link <?= $_admIsActive('/admin/cam-nang/') ?>">
                        <i class="fa-solid fa-book-open" aria-hidden="true"></i><span>Cẩm nang du lịch</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="ops_finance">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="ops_finance" aria-expanded="true" aria-controls="admNavItems_ops_finance">
                    <span>Tài chính hỗ trợ</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_ops_finance">
                    <a href="<?= BASE_URL ?>admin/hoan-tien/" class="adm-nav-link <?= $_admIsActive('/admin/hoan-tien/') ?>">
                        <i class="fa-solid fa-rotate-left" aria-hidden="true"></i><span>Yêu cầu hoàn tiền</span>
                        <?php if ($_admShellCounts['refunds_open'] > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admShellCounts['refunds_open'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/thanh-toan/" class="adm-nav-link <?= $_admIsActive('/admin/thanh-toan/') ?>">
                        <i class="fa-solid fa-credit-card" aria-hidden="true"></i><span>Nhật ký thanh toán</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/hoa-hong/" class="adm-nav-link <?= $_admIsActive('/admin/hoa-hong/') ?>">
                        <i class="fa-solid fa-percent" aria-hidden="true"></i><span>Chiết khấu hoa hồng</span>
                    </a>
                </div>
            </div>

            <?php elseif ($_isAdmin): ?>
            <!-- ═══ ADMIN TỔNG SIDEBAR (BC175 — 27/27 ROUTES IN 4 COLLAPSIBLE DOMAIN GROUPS) ═══ -->
            <div class="adm-nav-group" data-adm-nav-group="adm_biz_overview">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="adm_biz_overview" aria-expanded="true" aria-controls="admNavItems_adm_biz_overview">
                    <span>Tổng quan kinh doanh</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_adm_biz_overview">
                    <a href="<?= BASE_URL ?>admin/" class="adm-nav-link <?= preg_match('#/admin/index\.php$#', $_scriptNorm) ? 'active' : '' ?>">
                        <i class="fa-solid fa-table-columns" aria-hidden="true"></i><span>Tổng quan hệ thống</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/dashboard/" class="adm-nav-link <?= $_admIsActive('/admin/dashboard/index.php') ?>">
                        <i class="fa-solid fa-chart-line" aria-hidden="true"></i><span>Thống kê doanh thu</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="adm-nav-link <?= $_admIsActive('bao-cao.php') ?>" title="Báo cáo đối tác &amp; Lịch sử">
                        <i class="fa-solid fa-chart-pie" aria-hidden="true"></i><span>Báo cáo đối tác</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/dashboard/phan-loai-du-lieu.php" class="adm-nav-link <?= $_admIsActive('phan-loai-du-lieu.php') ?>">
                        <i class="fa-solid fa-layer-group" aria-hidden="true"></i><span>Phân loại dữ liệu</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="adm_ops_partners">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="adm_ops_partners" aria-expanded="true" aria-controls="admNavItems_adm_ops_partners">
                    <span>Vận hành &amp; Đối tác</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_adm_ops_partners">
                    <a href="<?= BASE_URL ?>admin/khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/khach-san/') && !$_admIsActive('kiem-ke-du-lieu.php') && !$_admIsActive('bao-cao.php')) ? 'active' : '' ?>">
                        <i class="fa-solid fa-hotel" aria-hidden="true"></i><span>Quản lý khách sạn</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/kiem-duyet-khach-san/') && !$_admIsActive('hop-dong.php')) ? 'active' : '' ?>" title="Đối tác &amp; Kiểm duyệt khách sạn">
                        <i class="fa-solid fa-handshake" aria-hidden="true"></i><span>Kiểm duyệt đối tác</span>
                        <?php if ($_admModBadgeTotal > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admModBadgeTotal ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-nav-link <?= $_admIsActive('hop-dong.php') ?>">
                        <i class="fa-solid fa-file-contract" aria-hidden="true"></i><span>Hợp đồng đối tác</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="adm-nav-link <?= $_admIsActive('/admin/kiem-duyet-anh/') ?>">
                        <i class="fa-solid fa-images" aria-hidden="true"></i><span>Kiểm duyệt ảnh</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="adm-nav-link <?= $_admIsActive('kiem-ke-du-lieu.php') ?>">
                        <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i><span>Kiểm kê dữ liệu KS</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/dat-phong/" class="adm-nav-link <?= ($_admIsActive('/admin/dat-phong/') && !$_admIsActive('check-in-out.php')) ? 'active' : '' ?>">
                        <i class="fa-solid fa-calendar-check" aria-hidden="true"></i><span>Đơn đặt phòng</span>
                        <?php if ($_admShellCounts['bookings_pending'] > 0): ?>
                            <span class="adm-nav-badge adm-nav-badge--amber"><?= (int)$_admShellCounts['bookings_pending'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="adm-nav-link <?= $_admIsActive('/admin/yeu-cau-dat-phong/') ?>">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span>Yêu cầu đặt phòng</span>
                        <?php if ($_admShellCounts['requests_open'] > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admShellCounts['requests_open'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="adm-nav-link <?= $_admIsActive('/admin/ho-tro-don/') ?>">
                        <i class="fa-solid fa-headset" aria-hidden="true"></i><span>Hỗ trợ hủy / đổi ngày</span>
                    </a>
                    <?php $_admAllInboxBadge = $_admShellCounts['messages_unread'] + $_admShellCounts['tickets_open']; ?>
                    <a href="<?= BASE_URL ?>admin/tin-nhan/" class="adm-nav-link <?= $_admIsActive('/admin/tin-nhan/') ?>">
                        <i class="fa-solid fa-comments" aria-hidden="true"></i><span>Tin nhắn &amp; Phiếu hỗ trợ</span>
                        <?php if ($_admAllInboxBadge > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admAllInboxBadge ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/gia-phong/" class="adm-nav-link <?= $_admIsActive('/admin/gia-phong/') ?>">
                        <i class="fa-solid fa-tags" aria-hidden="true"></i><span>Quản lý giá phòng</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/ton-phong/" class="adm-nav-link <?= $_admIsActive('/admin/ton-phong/') ?>">
                        <i class="fa-solid fa-calendar-days" aria-hidden="true"></i><span>Lịch tồn phòng</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/phong/" class="adm-nav-link <?= $_admIsActive('/admin/phong/') ?>">
                        <i class="fa-solid fa-door-closed" aria-hidden="true"></i><span>Phòng vật lý</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/dich-vu/" class="adm-nav-link <?= $_admIsActive('/admin/dich-vu/') ?>">
                        <i class="fa-solid fa-concierge-bell" aria-hidden="true"></i><span>Dịch vụ đi kèm</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/danh-gia/" class="adm-nav-link <?= $_admIsActive('/admin/danh-gia/') ?>">
                        <i class="fa-solid fa-star" aria-hidden="true"></i><span>Đánh giá khách sạn</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/cam-nang/" class="adm-nav-link <?= $_admIsActive('/admin/cam-nang/') ?>">
                        <i class="fa-solid fa-book-open" aria-hidden="true"></i><span>Cẩm nang du lịch</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="adm_finance_policy">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="adm_finance_policy" aria-expanded="true" aria-controls="admNavItems_adm_finance_policy">
                    <span>Tài chính &amp; Chính sách</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_adm_finance_policy">
                    <a href="<?= BASE_URL ?>admin/thanh-toan/" class="adm-nav-link <?= ($_admIsActive('/admin/thanh-toan/') && !$_admIsActive('vnpay-sandbox-test.php')) ? 'active' : '' ?>">
                        <i class="fa-solid fa-credit-card" aria-hidden="true"></i><span>Nhật ký thanh toán</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/hoan-tien/" class="adm-nav-link <?= $_admIsActive('/admin/hoan-tien/') ?>">
                        <i class="fa-solid fa-rotate-left" aria-hidden="true"></i><span>Yêu cầu hoàn tiền</span>
                        <?php if ($_admShellCounts['refunds_open'] > 0): ?>
                            <span class="adm-nav-badge"><?= (int)$_admShellCounts['refunds_open'] ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/hoa-hong/" class="adm-nav-link <?= $_admIsActive('/admin/hoa-hong/') ?>">
                        <i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i><span>Đối soát hoa hồng</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/danh-muc/" class="adm-nav-link <?= $_admIsActive('/admin/danh-muc/') ?>">
                        <i class="fa-solid fa-ticket" aria-hidden="true"></i><span>Khuyến mãi &amp; Danh mục</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/cau-hinh-thanh-vien/" class="adm-nav-link <?= $_admIsActive('/admin/cau-hinh-thanh-vien/') ?>" title="Cấu hình hạng thành viên">
                        <i class="fa-solid fa-medal" aria-hidden="true"></i><span>Hạng thành viên</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="adm-nav-link <?= $_admIsActive('/admin/nguoi-dung/') ?>">
                        <i class="fa-solid fa-users-gear" aria-hidden="true"></i><span>Người dùng &amp; Phân quyền</span>
                    </a>
                </div>
            </div>

            <div class="adm-nav-group" data-adm-nav-group="adm_sys_monitor">
                <button type="button" class="adm-nav-group-toggle" data-adm-nav-toggle="adm_sys_monitor" aria-expanded="true" aria-controls="admNavItems_adm_sys_monitor">
                    <span>Giám sát hệ thống</span>
                    <i class="fa-solid fa-chevron-down adm-nav-chev" aria-hidden="true"></i>
                </button>
                <div class="adm-nav-group-items" id="admNavItems_adm_sys_monitor">
                    <a href="<?= BASE_URL ?>admin/he-thong/" class="adm-nav-link <?= $_admIsActive('/admin/he-thong/') ?>">
                        <i class="fa-solid fa-server" aria-hidden="true"></i><span>Giám sát Hệ thống &amp; AI</span>
                    </a>
                    <a href="<?= BASE_URL ?>admin/thanh-toan/vnpay-sandbox-test.php" class="adm-nav-link <?= $_admIsActive('vnpay-sandbox-test.php') ?>">
                        <i class="fa-solid fa-vial" aria-hidden="true"></i><span>Kiểm thử VNPay Sandbox</span>
                    </a>
                </div>
            </div>
            <?php endif; ?>
        </nav>

        <div class="adm-sidebar-foot">
            <a href="<?= BASE_URL ?>" class="adm-foot-link">
                <i class="fa-solid fa-arrow-up-right-from-square"></i><span>Xem trang khách hàng</span>
            </a>
            <?php $_admLogoutCsrf = function_exists('generateCsrfToken') ? generateCsrfToken() : ''; ?>
            <form method="POST" action="<?= BASE_URL ?>admin/dang-xuat.php" style="margin:0" data-no-lock="1">
                <input type="hidden" name="csrf_token" value="<?= e($_admLogoutCsrf) ?>">
                <button type="submit" class="adm-foot-link adm-foot-link--danger" style="width:100%;background:transparent;border:0;cursor:pointer;font:inherit;text-align:left">
                    <i class="fa-solid fa-right-from-bracket"></i><span>Đăng xuất</span>
                </button>
            </form>
        </div>
    </aside>

    <div class="adm-main">
        <header class="adm-topbar">
            <div class="adm-topbar-left">
                <button type="button" class="adm-menu-btn" id="admDrawerToggle" aria-label="Mở menu quản trị" aria-expanded="false" aria-controls="admSidebar">
                    <i class="fa-solid fa-bars" aria-hidden="true"></i>
                </button>
                <div class="adm-topbar-heading" style="min-width:0;flex:1">
                    <div class="adm-breadcrumb">
                        <a href="<?= BASE_URL ?>admin/"><?= e($_admRoleMeta['portal_name']) ?></a>
                        <span aria-hidden="true">/</span>
                        <span><?= e($_admShortTitle) ?></span>
                    </div>
                    <div class="adm-topbar-title"><?= e($_admShortTitle) ?></div>
                </div>
            </div>
            <div class="adm-topbar-right">
                <?php if ($_isHotelAdmin && $_haShellSelectedHotel):
                    $_selCov = $_haShellCoverMap[(int)$_haShellSelectedHotel['Ma_Khach_San']] ?? null;
                ?>
                <div class="adm-user-pill ha-topbar-hotel-pill" style="background:#eff6ff;border-color:#bfdbfe;color:#0064d2" title="Đang lọc theo khách sạn được chọn">
                    <?php if (!empty($_selCov['has_real_image'])): ?>
                        <img src="<?= e($_selCov['url']) ?>" alt="<?= e((string)$_haShellSelectedHotel['Ten_Khach_San']) ?>" style="width:24px;height:24px;border-radius:6px;object-fit:cover;flex-shrink:0">
                    <?php else: ?>
                        <i class="fa-solid fa-hotel" aria-hidden="true"></i>
                    <?php endif; ?>
                    <span class="adm-user-name ha-topbar-hotel-name">#<?= (int)$_haShellSelectedHotel['Ma_Khach_San'] ?> · <?= e(mb_substr((string)$_haShellSelectedHotel['Ten_Khach_San'], 0, 24, 'UTF-8')) ?></span>
                    <a href="?switch_hotel_id=0" class="ha-topbar-hotel-reset" style="color:#0064d2;text-decoration:none;font-size:11px;font-weight:700" title="Xem tất cả khách sạn được giao">× Tất cả</a>
                </div>
                <?php endif; ?>
                <?php if ($_admPendingNotif > 0): ?>
                <a href="<?= e($_admNotifUrl) ?>" class="adm-notif-pill" title="Mục đang chờ xử lý">
                    <i class="fa-solid fa-bell" aria-hidden="true"></i>
                    <span><?= (int)$_admPendingNotif ?></span>
                    <span class="adm-notif-label">chờ xử lý</span>
                </a>
                <?php endif; ?>
                <div class="adm-user-pill">
                    <span class="adm-user-avatar"><?= e(mb_substr((string)currentUserName(), 0, 1, 'UTF-8')) ?></span>
                    <span class="adm-user-name"><?= e(currentUserName()) ?></span>
                    <span class="adm-role-tag <?= e($_admRoleMeta['tag_class']) ?>"><?= e($_admRoleMeta['label']) ?></span>
                </div>
            </div>
        </header>
        <?php if ($_isHotelAdmin && $_haShellSelectedHotel):
            $_selCovMob = $_haShellCoverMap[(int)$_haShellSelectedHotel['Ma_Khach_San']] ?? null;
        ?>
        <div class="ha-mobile-scope-bar" aria-label="Khách sạn đang chọn">
            <span class="ha-mobile-scope-info">
                <?php if (!empty($_selCovMob['has_real_image'])): ?>
                    <img src="<?= e($_selCovMob['url']) ?>" alt="<?= e((string)$_haShellSelectedHotel['Ten_Khach_San']) ?>">
                <?php else: ?>
                    <i class="fa-solid fa-hotel" aria-hidden="true"></i>
                <?php endif; ?>
                <span>#<?= (int)$_haShellSelectedHotel['Ma_Khach_San'] ?> · <?= e((string)$_haShellSelectedHotel['Ten_Khach_San']) ?></span>
            </span>
            <a href="?switch_hotel_id=0" class="ha-mobile-scope-reset">× Tất cả</a>
        </div>
        <?php endif; ?>
        <main class="adm-content">
