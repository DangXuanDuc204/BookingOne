<?php
$currentPage = basename($_SERVER['PHP_SELF']);
$isLoggedIn  = !empty($_SESSION['UserId']) || !empty($_SESSION['user_id']);
$userName    = $_SESSION['UserName'] ?? $_SESSION['ho_ten']  ?? '';
$userRole    = $_SESSION['UserRole'] ?? $_SESSION['vai_tro'] ?? '';
$isAdminUser = in_array($userRole, ['admin', 'super_admin', 'operator', 'hotel_admin'], true);
$avatarChar  = $userName ? mb_strtoupper(mb_substr($userName, 0, 1, 'UTF-8'), 'UTF-8') : 'U';

// [BC173 DEF-BC173-CUST-05] Nạp live điểm thưởng, hạng thành viên & ảnh đại diện (1 query PK, cache theo request, zero N+1)
$_navUid       = $isLoggedIn ? (int)($_SESSION['UserId'] ?? ($_SESSION['user_id'] ?? 0)) : 0;
$_navUserPoints = 0;
$_navTierLabel  = 'Thành viên Đồng';
$_navTierIcon   = 'fa-medal';
$_navAvatarUrl  = '';

if ($_navUid > 0) {
    if (isset($GLOBALS['__boNavUserProfileCache'][$_navUid]) && is_array($GLOBALS['__boNavUserProfileCache'][$_navUid])) {
        $_navProfile = $GLOBALS['__boNavUserProfileCache'][$_navUid];
    } else {
        $_navProfile = [
            'points'     => 0,
            'tier_code'  => 'bronze',
            'tier_label' => 'Thành viên Đồng',
            'tier_icon'  => 'fa-medal',
            'avatar_url' => '',
        ];
        try {
            $_navDb = (isset($db) && $db instanceof PDO)
                ? $db
                : (class_exists('Database') ? (new Database())->getConnection() : null);
            if ($_navDb instanceof PDO) {
                $_navSt = $_navDb->prepare('SELECT Diem_Tich_Luy, Cap_Thanh_Vien, Anh_Dai_Dien FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
                $_navSt->execute([':uid' => $_navUid]);
                $_navRow = $_navSt->fetch(PDO::FETCH_ASSOC);
                if (is_array($_navRow)) {
                    $_navPts = max(0, (int)($_navRow['Diem_Tich_Luy'] ?? 0));
                    if (isset($loyaltySummary) && is_array($loyaltySummary) && isset($loyaltySummary['available_points']) && (int)($loyaltySummary['user_id'] ?? $_navUid) === $_navUid) {
                        $_navPts = max(0, (int)$loyaltySummary['available_points']);
                    }
                    $_navProfile['points'] = $_navPts;

                    $_navTierCode = strtolower(trim((string)($_navRow['Cap_Thanh_Vien'] ?? '')));
                    if ($_navTierCode === '') {
                        if ($_navPts >= 5000) {
                            $_navTierCode = 'platinum';
                        } elseif ($_navPts >= 2000) {
                            $_navTierCode = 'gold';
                        } elseif ($_navPts >= 500) {
                            $_navTierCode = 'silver';
                        } else {
                            $_navTierCode = 'bronze';
                        }
                    }
                    $_navProfile['tier_code'] = $_navTierCode;
                    if (in_array($_navTierCode, ['platinum', 'diamond', 'kim_cuong', 'bach_kim'], true)) {
                        $_navProfile['tier_label'] = 'Thành viên Bạch Kim';
                        $_navProfile['tier_icon']  = 'fa-gem';
                    } elseif (in_array($_navTierCode, ['gold', 'vang'], true)) {
                        $_navProfile['tier_label'] = 'Thành viên Vàng';
                        $_navProfile['tier_icon']  = 'fa-crown';
                    } elseif (in_array($_navTierCode, ['silver', 'bac'], true)) {
                        $_navProfile['tier_label'] = 'Thành viên Bạc';
                        $_navProfile['tier_icon']  = 'fa-award';
                    }

                    $_navRawAvatar = trim((string)($_navRow['Anh_Dai_Dien'] ?? ''));
                    if ($_navRawAvatar !== '') {
                        $_navNormAv = ltrim(str_replace('\\', '/', $_navRawAvatar), '/');
                        if (
                            strpos($_navNormAv, '..') === false
                            && preg_match('#^assets/images/[a-zA-Z0-9/._-]+$#', $_navNormAv)
                            && is_file(__DIR__ . '/../' . $_navNormAv)
                        ) {
                            $_navProfile['avatar_url'] = function_exists('asset') ? asset($_navNormAv) : (BASE_URL . $_navNormAv);
                        } elseif (preg_match('#^https://[^\s"\'<>]+$#i', $_navRawAvatar)) {
                            $_navProfile['avatar_url'] = $_navRawAvatar;
                        }
                    }
                }
            }
        } catch (\Throwable $_navErr) {
            // Safe fallback: 0 điểm & avatar ký tự đầu
        }
        $GLOBALS['__boNavUserProfileCache'][$_navUid] = $_navProfile;
    }
    $_navUserPoints = max(0, (int)($_navProfile['points'] ?? 0));
    $_navTierLabel  = (string)($_navProfile['tier_label'] ?? 'Thành viên Đồng');
    $_navTierIcon   = (string)($_navProfile['tier_icon'] ?? 'fa-medal');
    $_navAvatarUrl  = (string)($_navProfile['avatar_url'] ?? '');

    // Lấy tối đa 5 cập nhật đặt phòng gần nhất cho Popover Chuông thông báo khách hàng
    $_navNotifs = [];
    try {
        $_navDb2 = isset($db) && $db instanceof PDO ? $db : (class_exists('Database') ? (new Database())->getConnection() : null);
        if ($_navDb2 instanceof PDO) {
            $_stN = $_navDb2->prepare("
                SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                       dp.Ngay_Nhan_Phong, dp.Ngay_Cap_Nhat, dp.Ngay_Tao, ks.Ten_Khach_San
                FROM DATPHONG dp
                LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San
                WHERE dp.Ma_Nguoi_Dung = :uid
                ORDER BY COALESCE(dp.Ngay_Cap_Nhat, dp.Ngay_Tao) DESC
                LIMIT 5
            ");
            $_stN->execute([':uid' => $_navUid]);
            foreach ($_stN->fetchAll(PDO::FETCH_ASSOC) as $_nr) {
                $_stCode = (string)($_nr['Trang_Thai_Dat_Phong'] ?? '');
                $_stInfo = match ($_stCode) {
                    'da_xac_nhan'   => ['ico' => 'fa-circle-check', 'bg' => '#ecfdf5', 'col' => '#059669', 'txt' => 'Đơn đã được xác nhận'],
                    'da_nhan_phong' => ['ico' => 'fa-door-open',    'bg' => '#eff6ff', 'col' => '#0284c7', 'txt' => 'Đã nhận phòng'],
                    'da_tra_phong'  => ['ico' => 'fa-star',         'bg' => '#fefce8', 'col' => '#ca8a04', 'txt' => 'Đã hoàn tất lưu trú'],
                    'da_huy'        => ['ico' => 'fa-ban',          'bg' => '#fef2f2', 'col' => '#dc2626', 'txt' => 'Đơn đã hủy'],
                    default         => ['ico' => 'fa-clock',        'bg' => '#fffbeb', 'col' => '#d97706', 'txt' => 'Đơn đang chờ xác nhận'],
                };
                $_navNotifs[] = [
                    'title' => $_stInfo['txt'] . ' · ' . (string)$_nr['Ma_Don_Dat_Phong'],
                    'sub'   => (string)($_nr['Ten_Khach_San'] ?? 'Khách sạn') . (!empty($_nr['Ngay_Nhan_Phong']) ? (' · Nhận ' . date('d/m', strtotime((string)$_nr['Ngay_Nhan_Phong']))) : ''),
                    'ico'   => $_stInfo['ico'],
                    'bg'    => $_stInfo['bg'],
                    'col'   => $_stInfo['col'],
                    'url'   => BASE_URL . 'chi-tiet-dat-phong.php?id=' . (int)$_nr['Ma_Dat_Phong'],
                ];
            }
        }
    } catch (\Throwable $_e) {
        $_navNotifs = [];
    }
}

// i18n đơn giản
$lang = $_SESSION['lang'] ?? 'vi';
$t = $lang === 'en' ? [
    'hotels'       => 'Hotels',
    'all_stays'    => 'All Stays',
    'smart_suggest'=> 'Smart Advisor',
    'favorites'    => 'Favorites',
    'my_requests'  => 'My Bookings',
    'support'      => 'Support',
    'login'        => 'Login',
    'register'     => 'Register',
    'my_bookings'  => 'My Bookings',
    'saved'        => 'Saved',
    'lang_label'   => 'EN',
    'lang_flag'    => '🇬🇧',
] : [
    'hotels'       => 'Khách sạn',
    'all_stays'    => 'Tất cả chỗ nghỉ',
    'smart_suggest'=> 'Gợi ý thông minh',
    'favorites'    => 'Yêu thích',
    'my_requests'  => 'Đặt phòng của tôi',
    'support'      => 'Hỗ trợ',
    'login'        => 'Đăng nhập',
    'register'     => 'Đăng ký',
    'my_bookings'  => 'Đặt chỗ của tôi',
    'saved'        => 'Đã lưu',
    'lang_label'   => 'VI',
    'lang_flag'    => '🇻🇳',
];

// [BC175 OWNER-02] Xác định chính xác trạng thái active từng danh mục lưu trú (không bao giờ trộn Khách sạn với Resort/Biệt thự)
$_navLoaiHinhRaw   = trim((string)($_GET['loai_hinh'] ?? ''));
$_navLoaiHinhLower = mb_strtolower($_navLoaiHinhRaw, 'UTF-8');
$_navHotelUrl      = BASE_URL . 'khach-san.php?loai_hinh=' . urlencode('Khách sạn');
$_navResortUrl     = BASE_URL . 'khach-san.php?loai_hinh=' . urlencode('Resort');
$_navHomestayUrl   = BASE_URL . 'khach-san.php?loai_hinh=' . urlencode('Homestay');
$_navVillaUrl      = BASE_URL . 'khach-san.php?loai_hinh=' . urlencode('Biệt thự');
$_navAllStaysUrl   = BASE_URL . 'tim-kiem.php';
$_navBookingsUrl   = BASE_URL . 'dat-phong-cua-toi.php';

$_navIsHotelTab    = ($currentPage === 'khach-san.php' && $_navLoaiHinhRaw === 'Khách sạn');
$_navIsResortTab   = ($currentPage === 'khach-san.php' && $_navLoaiHinhRaw === 'Resort');
$_navIsHomestayTab = ($currentPage === 'khach-san.php' && $_navLoaiHinhRaw === 'Homestay');
$_navIsVillaTab    = ($currentPage === 'khach-san.php' && $_navLoaiHinhRaw === 'Biệt thự');
$_navIsAllStaysTab = (
    ($currentPage === 'tim-kiem.php' && $_navLoaiHinhRaw === '')
    || ($currentPage === 'khach-san.php' && $_navLoaiHinhLower === 'all')
);
?>
<header class="site-header site-header--tvlk" id="siteHeader" role="banner">
    <div class="container">
        <div class="header-top-row">
            <!-- ── Logo ── -->
            <a href="<?= BASE_URL ?>" class="header-logo" aria-label="BookingOne Trang chủ">
                <span class="header-logo-badge" aria-hidden="true"><i class="fa-solid fa-hotel"></i></span>
                <span class="logo-text">Booking<strong>One</strong></span>
            </a>

            <!-- ── Utility Links Tầng 1 ── -->
            <nav class="header-utility-links" id="headerNav" aria-label="Điều hướng tiện ích">
                <a href="<?= BASE_URL ?>hop-tac.php"
                   class="header-utility-link <?= $currentPage === 'hop-tac.php' ? 'is-active' : '' ?>"<?= $currentPage === 'hop-tac.php' ? ' aria-current="page"' : '' ?>>
                    <i class="fa-solid fa-handshake" aria-hidden="true"></i><span>Hợp tác với chúng tôi</span>
                </a>
                <a href="<?= BASE_URL ?>ho-tro.php"
                   class="header-utility-link <?= $currentPage === 'ho-tro.php' ? 'is-active' : '' ?>"<?= $currentPage === 'ho-tro.php' ? ' aria-current="page"' : '' ?>>
                    <i class="fa-regular fa-circle-question" aria-hidden="true"></i><span><?= $t['support'] ?></span>
                </a>
                <a href="<?= $_navBookingsUrl ?>"
                   class="header-utility-link <?= ($currentPage === 'yeu-cau-cua-toi.php' || $currentPage === 'dat-phong-cua-toi.php') ? 'is-active' : '' ?>"<?= ($currentPage === 'yeu-cau-cua-toi.php' || $currentPage === 'dat-phong-cua-toi.php') ? ' aria-current="page"' : '' ?>>
                    <i class="fa-regular fa-calendar-check" aria-hidden="true"></i><span><?= $t['my_requests'] ?></span>
                </a>
            </nav>

            <!-- ── Khu vực phải ── -->
            <div class="header-right">

                <!-- Chọn tiền tệ & ngôn ngữ (chuẩn Traveloka 2 cột: VND | VI) -->
                <?php
                $_navCurrencies = function_exists('boCurrencyCatalog') ? boCurrencyCatalog() : [
                    'VND' => ['code' => 'VND', 'name' => 'Việt Nam Đồng', 'symbol' => 'VND'],
                    'USD' => ['code' => 'USD', 'name' => 'Đô la Mỹ', 'symbol' => '$'],
                    'EUR' => ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€'],
                ];
                $_navCurrency = function_exists('boGetDisplayCurrency') ? boGetDisplayCurrency() : strtoupper((string)($_SESSION['currency'] ?? 'VND'));
                if (!isset($_navCurrencies[$_navCurrency])) $_navCurrency = 'VND';
                ?>
                <div class="lang-wrap" id="langWrap">
                    <button class="lang-btn" id="langBtn" type="button" aria-label="Chọn đơn vị tiền tệ và ngôn ngữ" style="gap:6px;padding:6px 11px">
                        <span class="lang-flag"><?= $t['lang_flag'] ?></span>
                        <span class="lang-text" style="font-weight:700;letter-spacing:.01em"><?= e($_navCurrency) ?> <span style="opacity:.45;font-weight:400">|</span> <?= $t['lang_label'] ?></span>
                        <i class="fa-solid fa-chevron-down fa-xs"></i>
                    </button>
                    <div class="lang-dropdown bo-locale-popover" id="langDropdown" style="width:600px;max-width:calc(100vw - 24px);padding:16px 18px 14px;border-radius:16px;right:0;left:auto">
                        <div style="display:grid;grid-template-columns:1fr 165px;gap:18px;align-items:start">
                            <!-- Cột trái: Chọn đơn vị tiền tệ (2 cột) -->
                            <div style="min-width:0">
                                <div style="font-size:13.5px;font-weight:800;color:#0f172a;margin:0 0 10px 4px">Chọn đơn vị tiền tệ</div>
                                <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px 8px;max-height:310px;overflow-y:auto;padding-right:4px">
                                    <?php foreach ($_navCurrencies as $_cCode => $_cMeta):
                                        $_isCurActive = ($_navCurrency === $_cCode);
                                    ?>
                                    <a href="<?= BASE_URL ?>doi-ngon-ngu.php?currency=<?= urlencode($_cCode) ?>"
                                       class="lang-option <?= $_isCurActive ? 'lang-option--active' : '' ?>"
                                       style="padding:7px 8px;border-radius:8px;gap:8px;justify-content:flex-start;background:<?= $_isCurActive ? '#f0fdf4' : 'transparent' ?>">
                                        <span style="display:inline-flex;align-items:center;justify-content:center;min-width:36px;padding:2px 5px;border-radius:5px;font-size:11px;font-weight:800;letter-spacing:.02em;background:<?= $_isCurActive ? '#dcfce7' : '#f1f5f9' ?>;color:<?= $_isCurActive ? '#15803d' : '#475569' ?>;flex-shrink:0"><?= e($_cCode) ?></span>
                                        <span style="font-size:12.5px;font-weight:<?= $_isCurActive ? '700' : '500' ?>;color:<?= $_isCurActive ? '#15803d' : '#1e293b' ?>;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($_cMeta['name']) ?> <span style="color:#64748b;font-weight:400">(<?= e($_cMeta['symbol']) ?>)</span></span>
                                    </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <!-- Cột phải: Chọn ngôn ngữ -->
                            <div style="border-left:1px solid #e2e8f0;padding-left:14px;min-width:0">
                                <div style="font-size:13.5px;font-weight:800;color:#0f172a;margin:0 0 10px 4px">Chọn ngôn ngữ</div>
                                <a href="<?= BASE_URL ?>doi-ngon-ngu.php?lang=vi"
                                   class="lang-option <?= $lang === 'vi' ? 'lang-option--active' : '' ?>"
                                   style="justify-content:space-between;padding:8px 10px;border-radius:8px;background:<?= $lang === 'vi' ? '#f0fdf4' : 'transparent' ?>;color:<?= $lang === 'vi' ? '#15803d' : '#1e293b' ?>">
                                    <span style="font-weight:<?= $lang === 'vi' ? '700' : '500' ?>">Tiếng Việt</span>
                                    <?php if ($lang === 'vi'): ?><i class="fa-solid fa-check fa-xs" style="color:#16a34a"></i><?php endif; ?>
                                </a>
                                <a href="<?= BASE_URL ?>doi-ngon-ngu.php?lang=en"
                                   class="lang-option <?= $lang === 'en' ? 'lang-option--active' : '' ?>"
                                   style="justify-content:space-between;padding:8px 10px;border-radius:8px;background:<?= $lang === 'en' ? '#f0fdf4' : 'transparent' ?>;color:<?= $lang === 'en' ? '#15803d' : '#1e293b' ?>">
                                    <span style="font-weight:<?= $lang === 'en' ? '700' : '500' ?>">English</span>
                                    <?php if ($lang === 'en'): ?><i class="fa-solid fa-check fa-xs" style="color:#16a34a"></i><?php endif; ?>
                                </a>
                            </div>
                        </div>
                        <div style="margin-top:10px;padding-top:10px;border-top:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:11.5px;color:#64748b">
                            <span><i class="fa-solid fa-circle-info" style="color:#0194f3;margin-right:4px" aria-hidden="true"></i>Giá ngoại tệ quy đổi theo tỷ giá tham khảo · Thanh toán thực tế xử lý bằng <strong>VND</strong>.</span>
                        </div>
                    </div>
                </div>

                <!-- Divider -->
                <span class="header-divider"></span>

                <!-- Auth -->
                <div class="header-auth" id="headerAuth">
                <?php if ($isLoggedIn): ?>

                <!-- ── Popover Chuông thông báo chuẩn OTA ── -->
                <div class="bo-nav-notif-wrap" id="boNavNotifWrap" style="position:relative;display:inline-flex;align-items:center;margin-right:6px">
                    <button type="button" id="boNavNotifBtn" aria-expanded="false" aria-controls="boNavNotifPop" title="Thông báo của bạn"
                            style="position:relative;width:36px;height:36px;border-radius:50%;border:1px solid #e2e8f0;background:#fff;color:#334155;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:15px">
                        <i class="fa-regular fa-bell" aria-hidden="true"></i>
                        <?php if (!empty($_navNotifs)): ?>
                        <span style="position:absolute;top:-3px;right:-3px;min-width:17px;height:17px;padding:0 4px;border-radius:999px;background:#ef4444;color:#fff;font-size:10px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;border:2px solid #fff"><?= count($_navNotifs) ?></span>
                        <?php endif; ?>
                    </button>
                    <div id="boNavNotifPop" role="dialog" aria-label="Thông báo gần đây"
                         style="display:none;position:absolute;top:calc(100% + 10px);right:0;width:320px;max-width:calc(100vw - 24px);background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 18px 40px -12px rgba(15,23,42,0.22);z-index:1100;overflow:hidden">
                        <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;border-bottom:1px solid #f1f5f9;font-size:13.5px;font-weight:800;color:#0f172a">
                            <span><i class="fa-solid fa-bell" style="color:#0194f3;margin-right:6px"></i>Thông báo của bạn</span>
                            <a href="<?= BASE_URL ?>thong-bao.php" style="font-size:12px;font-weight:700;color:#0194f3;text-decoration:none">Xem tất cả</a>
                        </div>
                        <?php if (empty($_navNotifs)): ?>
                        <div style="padding:22px 16px;text-align:center;color:#64748b;font-size:12.8px">
                            <i class="fa-regular fa-bell-slash" style="font-size:22px;color:#94a3b8;display:block;margin-bottom:6px"></i>
                            Bạn chưa có thông báo đặt phòng nào.
                        </div>
                        <?php else: ?>
                        <div style="max-height:300px;overflow-y:auto;padding:6px">
                            <?php foreach ($_navNotifs as $_ni): ?>
                            <a href="<?= e($_ni['url']) ?>" style="display:flex;align-items:flex-start;gap:10px;padding:9px 10px;border-radius:10px;text-decoration:none;color:#1e293b">
                                <span style="width:32px;height:32px;border-radius:9px;background:<?= e($_ni['bg']) ?>;color:<?= e($_ni['col']) ?>;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:13.5px;margin-top:1px">
                                    <i class="fa-solid <?= e($_ni['ico']) ?>"></i>
                                </span>
                                <span style="min-width:0;flex:1">
                                    <span style="display:block;font-size:12.6px;font-weight:700;color:#0f172a;line-height:1.3"><?= e($_ni['title']) ?></span>
                                    <span style="display:block;font-size:11.6px;color:#64748b;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($_ni['sub']) ?></span>
                                </span>
                            </a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ── Tài khoản kiểu Traveloka ── -->
                <div class="tv-account-wrap" id="tvAccountWrap">
                    <button class="tv-account-btn" id="tvAccountBtn" type="button" aria-expanded="false">
                        <div class="tv-avatar"<?= $_navAvatarUrl !== '' ? ' style="overflow:hidden;padding:0"' : '' ?>><?php if ($_navAvatarUrl !== ''): ?><img src="<?= htmlspecialchars($_navAvatarUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block"><?php else: ?><?= e($avatarChar) ?><?php endif; ?></div>
                        <div class="tv-account-info">
                            <span class="tv-name"><?= e($userName) ?></span>
                            <span class="tv-points"><i class="fa-solid fa-star fa-xs"></i> <?= number_format($_navUserPoints, 0, ',', '.') ?> Điểm</span>
                        </div>
                        <i class="fa-solid fa-chevron-down tv-chevron" id="tvChevron"></i>
                    </button>

                    <!-- Dropdown tài khoản chuyên nghiệp -->
                    <div class="tv-dropdown" id="tvDropdown">

                        <!-- Header gọn sang trọng -->
                        <div class="tv-dropdown-header">
                            <div class="tv-dd-avatar"<?= $_navAvatarUrl !== '' ? ' style="overflow:hidden;padding:0"' : '' ?>><?php if ($_navAvatarUrl !== ''): ?><img src="<?= htmlspecialchars($_navAvatarUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block"><?php else: ?><?= e($avatarChar) ?><?php endif; ?></div>
                            <div class="tv-dd-info">
                                <strong><?= e($userName) ?></strong>
                                <div class="tv-dd-badges">
                                    <span class="tv-member-badge">
                                        <i class="fa-solid <?= htmlspecialchars($_navTierIcon, ENT_QUOTES, 'UTF-8') ?>"></i>
                                        <?= htmlspecialchars($_navTierLabel, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <a href="<?= BASE_URL ?>diem-thuong.php" class="tv-pts-pill">
                                        <i class="fa-solid fa-star"></i> <?= number_format($_navUserPoints, 0, ',', '.') ?> Điểm
                                    </a>
                                </div>
                            </div>
                        </div>

                        <!-- Lối tắt nhanh 2x2 -->
                        <div class="tv-dd-quickgrid">
                            <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="tv-dd-qcard">
                                <span class="tv-dd-qicon" style="background:#ECFDF5;color:#16A34A"><i class="fa-solid fa-calendar-check"></i></span>
                                <span>Đặt chỗ của tôi</span>
                            </a>
                            <a href="<?= BASE_URL ?>yeu-thich.php" class="tv-dd-qcard">
                                <span class="tv-dd-qicon" style="background:#FDF2F8;color:#DB2777"><i class="fa-solid fa-heart"></i></span>
                                <span>Đã lưu</span>
                            </a>
                            <a href="<?= BASE_URL ?>diem-thuong.php" class="tv-dd-qcard">
                                <span class="tv-dd-qicon" style="background:#FFFBEB;color:#D97706"><i class="fa-solid fa-star"></i></span>
                                <span>Điểm thưởng</span>
                            </a>
                            <a href="<?= BASE_URL ?>ma-giam-gia.php" class="tv-dd-qcard">
                                <span class="tv-dd-qicon" style="background:#FFF7ED;color:#EA580C"><i class="fa-solid fa-ticket"></i></span>
                                <span>Khuyến mãi</span>
                            </a>
                        </div>

                        <!-- Danh sách quản lý gọn gàng -->
                        <div class="tv-dd-menu">
                            <?php if ($isAdminUser): ?>
                            <a href="<?= BASE_URL ?>admin/index.php" class="tv-dd-item tv-dd-item--admin">
                                <div class="tv-dd-icon" style="background:#FEF3C7;color:#D97706"><i class="fa-solid fa-gauge"></i></div>
                                <span>Quản trị hệ thống</span>
                                <i class="fa-solid fa-chevron-right tv-dd-arrow"></i>
                            </a>
                            <div class="tv-dd-divider"></div>
                            <?php endif; ?>

                            <a href="<?= BASE_URL ?>ho-so.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#EFF6FF;color:#0194F3"><i class="fa-solid fa-user-pen"></i></div>
                                <span>Hồ sơ cá nhân</span>
                                <i class="fa-solid fa-chevron-right tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>giao-dich.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#F0F9FF;color:#0284C7"><i class="fa-solid fa-receipt"></i></div>
                                <span>Lịch sử giao dịch</span>
                                <i class="fa-solid fa-chevron-right tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>thong-bao.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#F5F3FF;color:#7C3AED"><i class="fa-solid fa-bell"></i></div>
                                <span>Thông báo</span>
                                <i class="fa-solid fa-chevron-right tv-dd-arrow"></i>
                            </a>
                        </div>

                        <!-- Chân khung cố định: Đăng xuất -->
                        <div class="tv-dd-footer">
                            <?php $_navLogoutCsrf = function_exists('generateCsrfToken') ? generateCsrfToken() : ''; ?>
                            <form method="POST" action="<?= BASE_URL ?>dang-xuat.php" style="margin:0">
                                <input type="hidden" name="csrf_token" value="<?= e($_navLogoutCsrf) ?>">
                                <button type="submit" class="tv-dd-logout-btn">
                                    <i class="fa-solid fa-right-from-bracket"></i>
                                    <span>Đăng xuất</span>
                                </button>
                            </form>
                        </div>

                    </div><!-- /.tv-dropdown -->
                </div><!-- /.tv-account-wrap -->

                <?php else: ?>
                    <a href="<?= BASE_URL ?>dang-nhap.php" class="btn btn-outline-primary btn-header"><?= $t['login'] ?></a>
                    <a href="<?= BASE_URL ?>dang-ky.php"   class="btn btn-primary btn-header"><?= $t['register'] ?></a>
                <?php endif; ?>
            </div>
        </div>

            <!-- ── Hamburger mobile ── -->
            <button class="hamburger" id="hamburger" type="button" aria-label="Mở menu điều hướng" aria-expanded="false" aria-controls="boMobileDrawer">
                <span></span><span></span><span></span>
            </button>
        </div>
    </div>

    <!-- ── Tầng 2: Danh mục Lưu trú (trái) & Tiện ích Khám phá (phải) ── -->
    <div class="header-sub-row">
        <div class="container">
            <nav class="header-sub-nav" aria-label="Danh mục lưu trú và tiện ích">
                <div class="bo-stay-group">
                    <a href="<?= $_navHotelUrl ?>" class="sub-nav-item <?= $_navIsHotelTab ? 'active' : '' ?>"<?= $_navIsHotelTab ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid fa-hotel" aria-hidden="true"></i><span><?= $t['hotels'] ?></span>
                    </a>
                    <a href="<?= $_navResortUrl ?>" class="sub-nav-item <?= $_navIsResortTab ? 'active' : '' ?>"<?= $_navIsResortTab ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid fa-umbrella-beach" aria-hidden="true"></i><span>Resort</span>
                    </a>
                    <a href="<?= $_navHomestayUrl ?>" class="sub-nav-item <?= $_navIsHomestayTab ? 'active' : '' ?>"<?= $_navIsHomestayTab ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid fa-house-chimney" aria-hidden="true"></i><span>Homestay</span>
                    </a>
                    <a href="<?= $_navVillaUrl ?>" class="sub-nav-item <?= $_navIsVillaTab ? 'active' : '' ?>"<?= $_navIsVillaTab ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid fa-building-columns" aria-hidden="true"></i><span>Biệt thự</span>
                    </a>
                    <a href="<?= $_navAllStaysUrl ?>" class="sub-nav-item <?= $_navIsAllStaysTab ? 'active' : '' ?>"<?= $_navIsAllStaysTab ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i><span><?= $t['all_stays'] ?></span>
                    </a>
                </div>

                <div class="bo-util-group">
                    <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="bo-util-pill <?= $currentPage === 'goi-y-khach-san.php' ? 'is-active' : '' ?>"<?= $currentPage === 'goi-y-khach-san.php' ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i><span><?= $t['smart_suggest'] ?></span>
                    </a>
                    <a href="<?= BASE_URL ?>yeu-thich.php" class="bo-util-pill <?= $currentPage === 'yeu-thich.php' ? 'is-active' : '' ?>"<?= $currentPage === 'yeu-thich.php' ? ' aria-current="page"' : '' ?>>
                        <i class="fa-regular fa-heart" aria-hidden="true"></i><span><?= $t['favorites'] ?></span>
                    </a>
                </div>
            </nav>
        </div>
    </div>
</header>

<!-- ── Mobile / Tablet Slide-over Navigation Drawer ── -->
<div class="bo-drawer-backdrop" id="boMobileBackdrop" aria-hidden="true"></div>
<aside class="bo-mobile-drawer" id="boMobileDrawer" aria-label="Menu điều hướng di động" aria-hidden="true" inert>
    <div class="bo-drawer-head">
        <a href="<?= BASE_URL ?>" class="header-logo">
            <span class="header-logo-badge" aria-hidden="true"><i class="fa-solid fa-hotel"></i></span>
            <span class="logo-text">Booking<strong>One</strong></span>
        </a>
        <button type="button" class="bo-drawer-close" id="boDrawerClose" aria-label="Đóng menu">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
    </div>

    <div class="bo-drawer-body">
        <div class="bo-drawer-section">
            <div class="bo-drawer-title">Khám phá lưu trú</div>
            <a href="<?= $_navHotelUrl ?>" class="bo-drawer-link <?= $_navIsHotelTab ? 'is-active' : '' ?>"<?= $_navIsHotelTab ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid fa-hotel" aria-hidden="true"></i><span><?= $t['hotels'] ?></span>
            </a>
            <a href="<?= $_navResortUrl ?>" class="bo-drawer-link <?= $_navIsResortTab ? 'is-active' : '' ?>"<?= $_navIsResortTab ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid fa-umbrella-beach" aria-hidden="true"></i><span>Resort</span>
            </a>
            <a href="<?= $_navHomestayUrl ?>" class="bo-drawer-link <?= $_navIsHomestayTab ? 'is-active' : '' ?>"<?= $_navIsHomestayTab ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid fa-house-chimney" aria-hidden="true"></i><span>Homestay</span>
            </a>
            <a href="<?= $_navVillaUrl ?>" class="bo-drawer-link <?= $_navIsVillaTab ? 'is-active' : '' ?>"<?= $_navIsVillaTab ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid fa-building-columns" aria-hidden="true"></i><span>Biệt thự</span>
            </a>
            <a href="<?= $_navAllStaysUrl ?>" class="bo-drawer-link <?= $_navIsAllStaysTab ? 'is-active' : '' ?>"<?= $_navIsAllStaysTab ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i><span><?= $t['all_stays'] ?></span>
            </a>
        </div>

        <div class="bo-drawer-section">
            <div class="bo-drawer-title">Tiện ích</div>
            <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="bo-drawer-link <?= $currentPage === 'goi-y-khach-san.php' ? 'is-active' : '' ?>"<?= $currentPage === 'goi-y-khach-san.php' ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i><span><?= $t['smart_suggest'] ?></span>
            </a>
            <a href="<?= BASE_URL ?>yeu-thich.php" class="bo-drawer-link <?= $currentPage === 'yeu-thich.php' ? 'is-active' : '' ?>"<?= $currentPage === 'yeu-thich.php' ? ' aria-current="page"' : '' ?>>
                <i class="fa-regular fa-heart" aria-hidden="true"></i><span><?= $t['favorites'] ?></span>
            </a>
            <a href="<?= $_navBookingsUrl ?>" class="bo-drawer-link <?= ($currentPage === 'yeu-cau-cua-toi.php' || $currentPage === 'dat-phong-cua-toi.php') ? 'is-active' : '' ?>">
                <i class="fa-regular fa-calendar-check" aria-hidden="true"></i><span><?= $t['my_requests'] ?></span>
            </a>
        </div>

        <div class="bo-drawer-section">
            <div class="bo-drawer-title">Hỗ trợ &amp; Ngôn ngữ</div>
            <a href="<?= BASE_URL ?>hop-tac.php" class="bo-drawer-link <?= $currentPage === 'hop-tac.php' ? 'is-active' : '' ?>">
                <i class="fa-solid fa-handshake"></i><span>Hợp tác với chúng tôi</span>
            </a>
            <a href="<?= BASE_URL ?>ho-tro.php" class="bo-drawer-link <?= $currentPage === 'ho-tro.php' ? 'is-active' : '' ?>">
                <i class="fa-regular fa-circle-question"></i><span><?= $t['support'] ?></span>
            </a>
            <div class="bo-drawer-lang">
                <a href="<?= BASE_URL ?>doi-ngon-ngu.php?lang=vi" class="bo-drawer-lang-btn <?= $lang === 'vi' ? 'is-active' : '' ?>">🇻🇳 Tiếng Việt</a>
                <a href="<?= BASE_URL ?>doi-ngon-ngu.php?lang=en" class="bo-drawer-lang-btn <?= $lang === 'en' ? 'is-active' : '' ?>">🇬🇧 English</a>
            </div>
            <div class="bo-drawer-lang" style="margin-top:8px;flex-wrap:wrap;gap:6px">
                <?php foreach (['VND', 'USD', 'EUR', 'KRW', 'JPY', 'AUD', 'SGD', 'THB'] as $_mCur): ?>
                <a href="<?= BASE_URL ?>doi-ngon-ngu.php?currency=<?= $_mCur ?>" class="bo-drawer-lang-btn <?= $_navCurrency === $_mCur ? 'is-active' : '' ?>" style="flex:0 0 auto;padding:6px 10px"><?= $_mCur ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="bo-drawer-section">
            <div class="bo-drawer-title">Tài khoản</div>
            <?php if ($isLoggedIn): ?>
                <div class="bo-drawer-user">
                    <div class="tv-avatar"<?= $_navAvatarUrl !== '' ? ' style="overflow:hidden;padding:0"' : '' ?>><?php if ($_navAvatarUrl !== ''): ?><img src="<?= htmlspecialchars($_navAvatarUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block"><?php else: ?><?= e($avatarChar) ?><?php endif; ?></div>
                    <div>
                        <strong><?= e($userName) ?></strong>
                        <span><?= htmlspecialchars($_navTierLabel, ENT_QUOTES, 'UTF-8') ?> · <?= number_format($_navUserPoints, 0, ',', '.') ?> Điểm</span>
                    </div>
                </div>
                <?php if ($isAdminUser): ?>
                <a href="<?= BASE_URL ?>admin/index.php" class="bo-drawer-link">
                    <i class="fa-solid fa-gauge"></i><span>Quản trị hệ thống</span>
                </a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="bo-drawer-link">
                    <i class="fa-solid fa-calendar-check"></i><span>Đặt chỗ của tôi</span>
                </a>
                <a href="<?= BASE_URL ?>ho-so.php" class="bo-drawer-link">
                    <i class="fa-solid fa-user-pen"></i><span>Hồ sơ cá nhân</span>
                </a>
                <form method="POST" action="<?= BASE_URL ?>dang-xuat.php" style="margin:0">
                    <input type="hidden" name="csrf_token" value="<?= e($_navLogoutCsrf ?? (function_exists('generateCsrfToken') ? generateCsrfToken() : '')) ?>">
                    <button type="submit" class="bo-drawer-link bo-drawer-link--danger" style="width:100%;border:0;background:transparent;font:inherit;text-align:left;cursor:pointer">
                        <i class="fa-solid fa-right-from-bracket"></i><span>Đăng xuất</span>
                    </button>
                </form>
            <?php else: ?>
                <div class="bo-drawer-auth">
                    <a href="<?= BASE_URL ?>dang-nhap.php" class="btn btn-outline-primary"><?= $t['login'] ?></a>
                    <a href="<?= BASE_URL ?>dang-ky.php" class="btn btn-primary"><?= $t['register'] ?></a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</aside>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var drawer = document.getElementById('boMobileDrawer');
    if (!drawer) return;
    function syncDrawerInert() {
        var isOpen = drawer.classList.contains('is-open') || drawer.classList.contains('open');
        var wantInert = !isOpen;
        if (drawer.inert !== wantInert) {
            drawer.inert = wantInert;
        }
        var wantAria = isOpen ? 'false' : 'true';
        if (drawer.getAttribute('aria-hidden') !== wantAria) {
            drawer.setAttribute('aria-hidden', wantAria);
        }
    }
    syncDrawerInert();
    if (typeof MutationObserver !== 'undefined') {
        new MutationObserver(syncDrawerInert).observe(drawer, {
            attributes: true,
            attributeFilter: ['class']
        });
    }

    // Popover Chuông thông báo Khách hàng trên Navbar
    var cNotifWrap = document.getElementById('boNavNotifWrap');
    var cNotifBtn  = document.getElementById('boNavNotifBtn');
    var cNotifPop  = document.getElementById('boNavNotifPop');
    if (cNotifWrap && cNotifBtn && cNotifPop) {
        function setCNotif(open) {
            cNotifPop.style.display = open ? 'block' : 'none';
            cNotifBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        cNotifBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var want = cNotifPop.style.display !== 'block';
            setCNotif(want);
        });
        document.addEventListener('click', function (ev) {
            if (cNotifPop.style.display === 'block' && !cNotifWrap.contains(ev.target)) {
                setCNotif(false);
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && cNotifPop.style.display === 'block') {
                setCNotif(false);
            }
        });
    }
})();
</script>
