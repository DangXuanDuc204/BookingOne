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
                    $_admShellCounts['bookings_pending'] = (int)$db->query("SELECT COUNT(*) FROM DATPHONG WHERE Trang_Thai_Dat_Phong = 'cho_xac_nhan'")->fetchColumn();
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
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%230194f3'/%3E%3Ctext x='32' y='44' font-family='Arial' font-size='34' font-weight='bold' text-anchor='middle' fill='white'%3EB%3C/text%3E%3C/svg%3E">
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
                <span><i class="fa-solid fa-right-left" style="color:#38bdf8;margin-right:5px"></i> Đổi khách sạn</span>
                <span class="ha-sw-count"><?= count($_haShellManaged) ?></span>
            </div>
            <?php if (empty($_haShellManaged)): ?>
                <div style="font-size:11.5px;color:#fcd34d;padding:4px 2px">Chưa có khách sạn được phân công</div>
            <?php else: ?>
                <form method="GET" action="" style="margin:0">
                    <select name="switch_hotel_id" aria-label="Chọn khách sạn đang quản lý" onchange="this.form.submit()">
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

        <nav class="adm-nav">
            <?php if ($_isHotelAdmin): ?>
            <!-- ═══ HOTEL ADMIN SIDEBAR (BC158 — 100% PRESERVED) ═══ -->
            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Điều hướng chính</div>
                <a href="<?= BASE_URL ?>admin/" class="adm-nav-link <?= preg_match('#/admin/index\.php$#', $_scriptNorm) ? 'active' : '' ?>">
                    <i class="fa-solid fa-table-columns"></i><span>Dashboard</span>
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/khach-san/') && !$_admIsActive('kiem-ke-du-lieu.php') && !$_admIsActive('bao-cao.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-hotel"></i><span>Thông tin khách sạn</span>
                </a>
                <a href="<?= BASE_URL ?>admin/loai-phong/" class="adm-nav-link <?= $_admIsActive('/admin/loai-phong/') ?>">
                    <i class="fa-solid fa-bed"></i><span>Quản lý loại phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/phong/" class="adm-nav-link <?= $_admIsActive('/admin/phong/') ?>">
                    <i class="fa-solid fa-door-closed"></i><span>Quản lý phòng vật lý</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Giá, Tồn &amp; Dịch vụ</div>
                <a href="<?= BASE_URL ?>admin/gia-phong/" class="adm-nav-link <?= $_admIsActive('/admin/gia-phong/') ?>">
                    <i class="fa-solid fa-tags"></i><span>Quản lý giá phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/ton-phong/" class="adm-nav-link <?= $_admIsActive('/admin/ton-phong/') ?>">
                    <i class="fa-solid fa-calendar-days"></i><span>Quản lý tồn phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/dich-vu/" class="adm-nav-link <?= $_admIsActive('/admin/dich-vu/') ?>">
                    <i class="fa-solid fa-concierge-bell"></i><span>Dịch vụ đi kèm</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Booking &amp; Lễ tân</div>
                <?php $_haBkNavBadge = (int)$_admShellCounts['bookings_pending'] + (int)$_admShellCounts['extensions_pending']; ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/" class="adm-nav-link <?= ($_admIsActive('/admin/dat-phong/') && !$_admIsActive('check-in-out.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-calendar-check"></i><span>Booking &amp; Đặt phòng</span>
                    <?php if ($_haBkNavBadge > 0): ?>
                        <span class="adm-nav-badge adm-nav-badge--amber" title="<?= (int)$_admShellCounts['bookings_pending'] ?> đơn chờ XN<?= $_admShellCounts['extensions_pending'] > 0 ? (' · ' . (int)$_admShellCounts['extensions_pending'] . ' yêu cầu gia hạn') : '' ?>"><?= $_haBkNavBadge ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php" class="adm-nav-link <?= $_admIsActive('check-in-out.php') ?>">
                    <i class="fa-solid fa-bell-concierge"></i><span>Check-in / Check-out</span>
                </a>
                <a href="<?= BASE_URL ?>admin/danh-gia/" class="adm-nav-link <?= $_admIsActive('/admin/danh-gia/') ?>">
                    <i class="fa-solid fa-star"></i><span>Đánh giá khách hàng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/tin-nhan/" class="adm-nav-link <?= $_admIsActive('/admin/tin-nhan/') ?>">
                    <i class="fa-solid fa-comments"></i><span>Tin nhắn khách hàng</span>
                    <?php if ($_admShellCounts['messages_unread'] > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admShellCounts['messages_unread'] ?></span>
                    <?php endif; ?>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Tài chính &amp; Báo cáo</div>
                <a href="<?= BASE_URL ?>admin/thanh-toan/" class="adm-nav-link <?= $_admIsActive('/admin/thanh-toan/') ?>">
                    <i class="fa-solid fa-credit-card"></i><span>Thanh toán</span>
                    <?php if ($_admShellCounts['payments_pending'] > 0): ?>
                        <span class="adm-nav-badge adm-nav-badge--amber" title="Giao dịch / đặt cọc chờ xử lý"><?= (int)$_admShellCounts['payments_pending'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="adm-nav-link <?= $_admIsActive('/admin/hoa-hong/') ?>">
                    <i class="fa-solid fa-file-invoice-dollar"></i><span>Đối soát hoa hồng</span>
                    <?php if ($_admShellCounts['commissions_pending'] > 0): ?>
                        <span class="adm-nav-badge" title="Kỳ quyết toán hoa hồng cần xử lý"><?= (int)$_admShellCounts['commissions_pending'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-nav-link <?= $_admIsActive('hop-dong.php') ?>">
                    <i class="fa-solid fa-file-contract"></i><span>Hợp đồng đối tác</span>
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="adm-nav-link <?= $_admIsActive('bao-cao.php') ?>">
                    <i class="fa-solid fa-chart-line"></i><span>Thống kê doanh thu</span>
                </a>
            </div>

            <?php elseif ($_isOperator): ?>
            <!-- ═══ OPERATOR SIDEBAR (BC159 — STRICTLY 12 OPS-PERMITTED ROUTES) ═══ -->
            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Trung tâm vận hành</div>
                <a href="<?= BASE_URL ?>admin/" class="adm-nav-link <?= preg_match('#/admin/index\.php$#', $_scriptNorm) ? 'active' : '' ?>">
                    <i class="fa-solid fa-gauge-high"></i><span>Tổng quan vận hành</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Điều phối &amp; CSKH</div>
                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="adm-nav-link <?= $_admIsActive('/admin/yeu-cau-dat-phong/') ?>">
                    <i class="fa-solid fa-paper-plane"></i><span>Yêu cầu đặt phòng</span>
                    <?php if ($_admShellCounts['requests_open'] > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admShellCounts['requests_open'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="adm-nav-link <?= $_admIsActive('/admin/ho-tro-don/') ?>">
                    <i class="fa-solid fa-headset"></i><span>Hỗ trợ hủy / đổi ngày</span>
                </a>
                <?php $_admOpsInboxBadge = $_admShellCounts['messages_unread'] + $_admShellCounts['tickets_open']; ?>
                <a href="<?= BASE_URL ?>admin/tin-nhan/" class="adm-nav-link <?= $_admIsActive('/admin/tin-nhan/') ?>">
                    <i class="fa-solid fa-comments"></i><span>Tin nhắn &amp; Phiếu hỗ trợ</span>
                    <?php if ($_admOpsInboxBadge > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admOpsInboxBadge ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/danh-gia/" class="adm-nav-link <?= $_admIsActive('/admin/danh-gia/') ?>">
                    <i class="fa-solid fa-star"></i><span>Đánh giá khách sạn</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Kiểm duyệt &amp; Hợp tác</div>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/kiem-duyet-khach-san/') && !$_admIsActive('hop-dong.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-clipboard-check"></i><span>Kiểm duyệt đối tác &amp; KS</span>
                    <?php if ($_admModBadgeTotal > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admModBadgeTotal ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-nav-link <?= $_admIsActive('hop-dong.php') ?>">
                    <i class="fa-solid fa-file-contract"></i><span>Hợp đồng đối tác</span>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="adm-nav-link <?= $_admIsActive('/admin/kiem-duyet-anh/') ?>">
                    <i class="fa-solid fa-images"></i><span>Kiểm duyệt ảnh</span>
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="adm-nav-link <?= $_admIsActive('kiem-ke-du-lieu.php') ?>">
                    <i class="fa-solid fa-clipboard-list"></i><span>Kiểm kê dữ liệu KS</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Tài chính &amp; Nội dung</div>
                <a href="<?= BASE_URL ?>admin/thanh-toan/" class="adm-nav-link <?= $_admIsActive('/admin/thanh-toan/') ?>">
                    <i class="fa-solid fa-credit-card"></i><span>Nhật ký thanh toán</span>
                </a>
                <a href="<?= BASE_URL ?>admin/hoan-tien/" class="adm-nav-link <?= $_admIsActive('/admin/hoan-tien/') ?>">
                    <i class="fa-solid fa-rotate-left"></i><span>Yêu cầu hoàn tiền</span>
                    <?php if ($_admShellCounts['refunds_open'] > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admShellCounts['refunds_open'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="adm-nav-link <?= $_admIsActive('/admin/hoa-hong/') ?>">
                    <i class="fa-solid fa-percent"></i><span>Chiết khấu hoa hồng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/cam-nang/" class="adm-nav-link <?= $_admIsActive('/admin/cam-nang/') ?>">
                    <i class="fa-solid fa-book-open"></i><span>Cẩm nang du lịch</span>
                </a>
            </div>

            <?php elseif ($_isAdmin): ?>
            <!-- ═══ ADMIN TỔNG SIDEBAR (BC159 — GROUPED PER NHÓM 9 HÌNH 5.26–5.33) ═══ -->
            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Tổng quan &amp; Thống kê</div>
                <a href="<?= BASE_URL ?>admin/" class="adm-nav-link <?= preg_match('#/admin/index\.php$#', $_scriptNorm) ? 'active' : '' ?>">
                    <i class="fa-solid fa-table-columns"></i><span>Tổng quan hệ thống</span>
                </a>
                <a href="<?= BASE_URL ?>admin/dashboard/" class="adm-nav-link <?= $_admIsActive('/admin/dashboard/index.php') ?>">
                    <i class="fa-solid fa-chart-line"></i><span>Thống kê doanh thu</span>
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="adm-nav-link <?= $_admIsActive('bao-cao.php') ?>">
                    <i class="fa-solid fa-chart-pie"></i><span>Báo cáo đối tác &amp; Lịch sử</span>
                </a>
                <a href="<?= BASE_URL ?>admin/dashboard/phan-loai-du-lieu.php" class="adm-nav-link <?= $_admIsActive('phan-loai-du-lieu.php') ?>">
                    <i class="fa-solid fa-layer-group"></i><span>Phân loại dữ liệu</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Khách sạn &amp; Đối tác</div>
                <a href="<?= BASE_URL ?>admin/khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/khach-san/') && !$_admIsActive('kiem-ke-du-lieu.php') && !$_admIsActive('bao-cao.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-hotel"></i><span>Quản lý khách sạn</span>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-nav-link <?= ($_admIsActive('/admin/kiem-duyet-khach-san/') && !$_admIsActive('hop-dong.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-handshake"></i><span>Đối tác &amp; Kiểm duyệt KS</span>
                    <?php if ($_admModBadgeTotal > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admModBadgeTotal ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="adm-nav-link <?= $_admIsActive('hop-dong.php') ?>">
                    <i class="fa-solid fa-file-contract"></i><span>Hợp đồng đối tác</span>
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="adm-nav-link <?= $_admIsActive('/admin/kiem-duyet-anh/') ?>">
                    <i class="fa-solid fa-images"></i><span>Kiểm duyệt ảnh</span>
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="adm-nav-link <?= $_admIsActive('kiem-ke-du-lieu.php') ?>">
                    <i class="fa-solid fa-clipboard-list"></i><span>Kiểm kê dữ liệu KS</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Đặt phòng, Giá &amp; Kho</div>
                <a href="<?= BASE_URL ?>admin/dat-phong/" class="adm-nav-link <?= ($_admIsActive('/admin/dat-phong/') && !$_admIsActive('check-in-out.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-calendar-check"></i><span>Đơn đặt phòng</span>
                    <?php if ($_admShellCounts['bookings_pending'] > 0): ?>
                        <span class="adm-nav-badge adm-nav-badge--amber"><?= (int)$_admShellCounts['bookings_pending'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="adm-nav-link <?= $_admIsActive('/admin/yeu-cau-dat-phong/') ?>">
                    <i class="fa-solid fa-paper-plane"></i><span>Yêu cầu đặt phòng</span>
                    <?php if ($_admShellCounts['requests_open'] > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admShellCounts['requests_open'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="adm-nav-link <?= $_admIsActive('/admin/ho-tro-don/') ?>">
                    <i class="fa-solid fa-headset"></i><span>Hỗ trợ hủy / đổi ngày</span>
                </a>
                <?php $_admAllInboxBadge = $_admShellCounts['messages_unread'] + $_admShellCounts['tickets_open']; ?>
                <a href="<?= BASE_URL ?>admin/tin-nhan/" class="adm-nav-link <?= $_admIsActive('/admin/tin-nhan/') ?>">
                    <i class="fa-solid fa-comments"></i><span>Tin nhắn &amp; Phiếu hỗ trợ</span>
                    <?php if ($_admAllInboxBadge > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admAllInboxBadge ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/gia-phong/" class="adm-nav-link <?= $_admIsActive('/admin/gia-phong/') ?>">
                    <i class="fa-solid fa-tags"></i><span>Quản lý giá phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/ton-phong/" class="adm-nav-link <?= $_admIsActive('/admin/ton-phong/') ?>">
                    <i class="fa-solid fa-calendar-days"></i><span>Lịch tồn phòng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/phong/" class="adm-nav-link <?= $_admIsActive('/admin/phong/') ?>">
                    <i class="fa-solid fa-door-closed"></i><span>Quản lý phòng vật lý</span>
                </a>
                <a href="<?= BASE_URL ?>admin/dich-vu/" class="adm-nav-link <?= $_admIsActive('/admin/dich-vu/') ?>">
                    <i class="fa-solid fa-concierge-bell"></i><span>Dịch vụ đi kèm</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Tài chính &amp; Đối soát</div>
                <a href="<?= BASE_URL ?>admin/thanh-toan/" class="adm-nav-link <?= ($_admIsActive('/admin/thanh-toan/') && !$_admIsActive('vnpay-sandbox-test.php')) ? 'active' : '' ?>">
                    <i class="fa-solid fa-credit-card"></i><span>Nhật ký thanh toán</span>
                </a>
                <a href="<?= BASE_URL ?>admin/hoan-tien/" class="adm-nav-link <?= $_admIsActive('/admin/hoan-tien/') ?>">
                    <i class="fa-solid fa-rotate-left"></i><span>Yêu cầu hoàn tiền</span>
                    <?php if ($_admShellCounts['refunds_open'] > 0): ?>
                        <span class="adm-nav-badge"><?= (int)$_admShellCounts['refunds_open'] ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="adm-nav-link <?= $_admIsActive('/admin/hoa-hong/') ?>">
                    <i class="fa-solid fa-file-invoice-dollar"></i><span>Đối soát hoa hồng</span>
                </a>
                <a href="<?= BASE_URL ?>admin/thanh-toan/vnpay-sandbox-test.php" class="adm-nav-link <?= $_admIsActive('vnpay-sandbox-test.php') ?>">
                    <i class="fa-solid fa-vial"></i><span>Kiểm thử VNPay Sandbox</span>
                </a>
            </div>

            <div class="adm-nav-group">
                <div class="adm-nav-group-title">Danh mục, Nội dung &amp; TK</div>
                <a href="<?= BASE_URL ?>admin/danh-muc/" class="adm-nav-link <?= $_admIsActive('/admin/danh-muc/') ?>">
                    <i class="fa-solid fa-ticket"></i><span>Khuyến mãi &amp; Danh mục</span>
                </a>
                <a href="<?= BASE_URL ?>admin/cau-hinh-thanh-vien/" class="adm-nav-link <?= $_admIsActive('/admin/cau-hinh-thanh-vien/') ?>">
                    <i class="fa-solid fa-medal"></i><span>Cấu hình hạng thành viên</span>
                </a>
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="adm-nav-link <?= $_admIsActive('/admin/nguoi-dung/') ?>">
                    <i class="fa-solid fa-users-gear"></i><span>Người dùng &amp; Phân quyền</span>
                </a>
                <a href="<?= BASE_URL ?>admin/danh-gia/" class="adm-nav-link <?= $_admIsActive('/admin/danh-gia/') ?>">
                    <i class="fa-solid fa-star"></i><span>Đánh giá khách sạn</span>
                </a>
                <a href="<?= BASE_URL ?>admin/cam-nang/" class="adm-nav-link <?= $_admIsActive('/admin/cam-nang/') ?>">
                    <i class="fa-solid fa-book-open"></i><span>Cẩm nang du lịch</span>
                </a>
                <a href="<?= BASE_URL ?>admin/he-thong/" class="adm-nav-link <?= $_admIsActive('/admin/he-thong/') ?>">
                    <i class="fa-solid fa-server"></i><span>Giám sát Hệ thống &amp; AI</span>
                </a>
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
                <button type="button" class="adm-menu-btn" id="admDrawerToggle" aria-label="Mở menu quản trị">
                    <i class="fa-solid fa-bars"></i>
                </button>
                <div class="adm-topbar-heading" style="min-width:0;flex:1">
                    <div class="adm-breadcrumb">
                        <a href="<?= BASE_URL ?>admin/"><?= e($_admRoleMeta['portal_name']) ?></a>
                        <span>/</span>
                        <span><?= e($_admShortTitle) ?></span>
                    </div>
                    <h2 class="adm-topbar-title"><?= e($_admShortTitle) ?></h2>
                </div>
            </div>
            <div class="adm-topbar-right">
                <?php if ($_isHotelAdmin && $_haShellSelectedHotel):
                    $_selCov = $_haShellCoverMap[(int)$_haShellSelectedHotel['Ma_Khach_San']] ?? null;
                ?>
                <div class="adm-user-pill ha-topbar-hotel-pill" style="background:#f0f9ff;border-color:#bae6fd;color:#0369a1" title="Đang lọc theo khách sạn được chọn">
                    <?php if (!empty($_selCov['has_real_image'])): ?>
                        <img src="<?= e($_selCov['url']) ?>" alt="" style="width:24px;height:24px;border-radius:6px;object-fit:cover;flex-shrink:0">
                    <?php else: ?>
                        <i class="fa-solid fa-hotel"></i>
                    <?php endif; ?>
                    <span class="adm-user-name ha-topbar-hotel-name">#<?= (int)$_haShellSelectedHotel['Ma_Khach_San'] ?> · <?= e(mb_substr((string)$_haShellSelectedHotel['Ten_Khach_San'], 0, 24, 'UTF-8')) ?></span>
                    <a href="?switch_hotel_id=0" class="ha-topbar-hotel-reset" style="color:#0284c7;text-decoration:none;font-size:11px;font-weight:800" title="Xem tất cả khách sạn được giao">× Tất cả</a>
                </div>
                <?php endif; ?>
                <?php if ($_admPendingNotif > 0): ?>
                <a href="<?= e($_admNotifUrl) ?>" class="adm-notif-pill" title="Mục đang chờ xử lý">
                    <i class="fa-solid fa-bell"></i>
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
                    <img src="<?= e($_selCovMob['url']) ?>" alt="">
                <?php else: ?>
                    <i class="fa-solid fa-hotel"></i>
                <?php endif; ?>
                <span>#<?= (int)$_haShellSelectedHotel['Ma_Khach_San'] ?> · <?= e((string)$_haShellSelectedHotel['Ten_Khach_San']) ?></span>
            </span>
            <a href="?switch_hotel_id=0" class="ha-mobile-scope-reset">× Tất cả</a>
        </div>
        <?php endif; ?>
        <main class="adm-content">
