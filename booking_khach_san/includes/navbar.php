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

                <!-- Chọn ngôn ngữ -->
                <div class="lang-wrap" id="langWrap">
                    <button class="lang-btn" id="langBtn" type="button" aria-label="Chọn ngôn ngữ">
                        <span class="lang-flag"><?= $t['lang_flag'] ?></span>
                        <span class="lang-text"><?= $t['lang_label'] ?></span>
                        <i class="fa-solid fa-chevron-down fa-xs"></i>
                    </button>
                    <div class="lang-dropdown" id="langDropdown">
                        <a href="<?= BASE_URL ?>doi-ngon-ngu.php?lang=vi"
                           class="lang-option <?= $lang === 'vi' ? 'lang-option--active' : '' ?>">
                            <span>🇻🇳</span> Tiếng Việt
                        </a>
                        <a href="<?= BASE_URL ?>doi-ngon-ngu.php?lang=en"
                           class="lang-option <?= $lang === 'en' ? 'lang-option--active' : '' ?>">
                            <span>🇬🇧</span> English
                        </a>
                    </div>
                </div>

                <!-- Divider -->
                <span class="header-divider"></span>

                <!-- Auth -->
                <div class="header-auth" id="headerAuth">
                <?php if ($isLoggedIn): ?>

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

                    <!-- Dropdown lớn kiểu Traveloka -->
                    <div class="tv-dropdown" id="tvDropdown">

                        <!-- Header dropdown -->
                        <div class="tv-dropdown-header">
                            <div class="tv-dd-avatar"<?= $_navAvatarUrl !== '' ? ' style="overflow:hidden;padding:0"' : '' ?>><?php if ($_navAvatarUrl !== ''): ?><img src="<?= htmlspecialchars($_navAvatarUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block"><?php else: ?><?= e($avatarChar) ?><?php endif; ?></div>
                            <div class="tv-dd-info">
                                <strong><?= e($userName) ?></strong>
                                <span class="tv-member-badge">
                                    <i class="fa-solid <?= htmlspecialchars($_navTierIcon, ENT_QUOTES, 'UTF-8') ?>"></i>
                                    <?= htmlspecialchars($_navTierLabel, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                        </div>

                        <!-- Điểm thưởng -->
                        <div class="tv-dd-points">
                            <div class="tv-dd-points-inner">
                                <i class="fa-solid fa-star"></i>
                                <div>
                                    <span class="tv-dd-pts-num"><?= number_format($_navUserPoints, 0, ',', '.') ?></span>
                                    <span class="tv-dd-pts-label">Điểm tích lũy</span>
                                </div>
                                <a href="<?= BASE_URL ?>tai-khoan.php" class="tv-dd-pts-link">Xem chi tiết</a>
                            </div>
                        </div>

                        <!-- Menu items -->
                        <div class="tv-dd-menu">
                            <?php if ($isAdminUser): ?>
                            <a href="<?= BASE_URL ?>admin/index.php" class="tv-dd-item tv-dd-item--admin">
                                <div class="tv-dd-icon" style="background:#fef3c7;color:#d97706"><i class="fa-solid fa-gauge"></i></div>
                                <span>Quản trị hệ thống</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <div class="tv-dd-divider"></div>
                            <?php endif; ?>

                            <a href="<?= BASE_URL ?>ho-so.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#EFF6FF;color:#0064D2"><i class="fa-solid fa-user-pen"></i></div>
                                <span>Chỉnh sửa hồ sơ</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#f0fdf4;color:#16a34a"><i class="fa-solid fa-calendar-check"></i></div>
                                <span>Đặt chỗ của tôi</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>yeu-thich.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#fdf2f8;color:#db2777"><i class="fa-solid fa-heart"></i></div>
                                <span>Khách sạn đã lưu</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>khach-san-da-xem.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#f6f8fb;color:#64748b"><i class="fa-solid fa-clock-rotate-left"></i></div>
                                <span>Khách sạn đã xem</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>diem-thuong.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#fffbeb;color:#f59e0b"><i class="fa-solid fa-star"></i></div>
                                <span>Điểm thưởng</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>ma-giam-gia.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#fff7ed;color:#ea580c"><i class="fa-solid fa-ticket"></i></div>
                                <span>Khuyến mãi</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>thong-bao.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#fdf4ff;color:#9333ea"><i class="fa-solid fa-bell"></i></div>
                                <span>Thông báo</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <div class="tv-dd-divider"></div>
                            <a href="<?= BASE_URL ?>thanh-toan-cua-toi.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#f0f9ff;color:#0284c7"><i class="fa-solid fa-credit-card"></i></div>
                                <span>Thanh toán</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>giao-dich.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#f0fdf4;color:#059669"><i class="fa-solid fa-list-check"></i></div>
                                <span>Danh sách giao dịch</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>hoan-tien.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#fff1f2;color:#e11d48"><i class="fa-solid fa-rotate-left"></i></div>
                                <span>Hoàn tiền</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <a href="<?= BASE_URL ?>hanh-khach.php" class="tv-dd-item">
                                <div class="tv-dd-icon" style="background:#f8fafc;color:#475569"><i class="fa-solid fa-users"></i></div>
                                <span>Thông tin hành khách đã lưu</span>
                                <i class="fa-solid fa-chevron-right fa-xs tv-dd-arrow"></i>
                            </a>
                            <div class="tv-dd-divider"></div>
                            <?php $_navLogoutCsrf = function_exists('generateCsrfToken') ? generateCsrfToken() : ''; ?>
                            <form method="POST" action="<?= BASE_URL ?>dang-xuat.php" style="margin:0">
                                <input type="hidden" name="csrf_token" value="<?= e($_navLogoutCsrf) ?>">
                                <button type="submit" class="tv-dd-item tv-dd-item--logout" style="width:100%;border:0;background:transparent;font:inherit;text-align:left;cursor:pointer">
                                    <div class="tv-dd-icon" style="background:#fef2f2;color:#dc2626"><i class="fa-solid fa-right-from-bracket"></i></div>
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
})();
</script>
