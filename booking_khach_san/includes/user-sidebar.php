<?php
$_activePage = basename($_SERVER['PHP_SELF']);
$_uid = currentUserId();

// [BC173 DEF-BC173-CUST-05] Tái sử dụng cache từ navbar.php (zero N+1) hoặc nạp 1 query PK dự phòng
$_sbPoints    = 0;
$_sbTierLabel = 'Thành viên Đồng';
$_sbAvatarUrl = '';
if ($_uid > 0) {
    if (isset($GLOBALS['__boNavUserProfileCache'][$_uid]) && is_array($GLOBALS['__boNavUserProfileCache'][$_uid])) {
        $_sbProfile = $GLOBALS['__boNavUserProfileCache'][$_uid];
    } else {
        $_sbProfile = [
            'points'     => 0,
            'tier_code'  => 'bronze',
            'tier_label' => 'Thành viên Đồng',
            'tier_icon'  => 'fa-medal',
            'avatar_url' => '',
        ];
        try {
            $_sbDb = (isset($db) && $db instanceof PDO)
                ? $db
                : (class_exists('Database') ? (new Database())->getConnection() : null);
            if ($_sbDb instanceof PDO) {
                $_sbSt = $_sbDb->prepare('SELECT Diem_Tich_Luy, Cap_Thanh_Vien, Anh_Dai_Dien FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
                $_sbSt->execute([':uid' => $_uid]);
                $_sbRow = $_sbSt->fetch(PDO::FETCH_ASSOC);
                if (is_array($_sbRow)) {
                    $_sbPts = max(0, (int)($_sbRow['Diem_Tich_Luy'] ?? 0));
                    if (isset($loyaltySummary) && is_array($loyaltySummary) && isset($loyaltySummary['available_points']) && (int)($loyaltySummary['user_id'] ?? $_uid) === $_uid) {
                        $_sbPts = max(0, (int)$loyaltySummary['available_points']);
                    }
                    $_sbProfile['points'] = $_sbPts;

                    $_sbTierCode = strtolower(trim((string)($_sbRow['Cap_Thanh_Vien'] ?? '')));
                    if ($_sbTierCode === '') {
                        if ($_sbPts >= 5000) {
                            $_sbTierCode = 'platinum';
                        } elseif ($_sbPts >= 2000) {
                            $_sbTierCode = 'gold';
                        } elseif ($_sbPts >= 500) {
                            $_sbTierCode = 'silver';
                        } else {
                            $_sbTierCode = 'bronze';
                        }
                    }
                    $_sbProfile['tier_code'] = $_sbTierCode;
                    if (in_array($_sbTierCode, ['platinum', 'diamond', 'kim_cuong', 'bach_kim'], true)) {
                        $_sbProfile['tier_label'] = 'Thành viên Bạch Kim';
                        $_sbProfile['tier_icon']  = 'fa-gem';
                    } elseif (in_array($_sbTierCode, ['gold', 'vang'], true)) {
                        $_sbProfile['tier_label'] = 'Thành viên Vàng';
                        $_sbProfile['tier_icon']  = 'fa-crown';
                    } elseif (in_array($_sbTierCode, ['silver', 'bac'], true)) {
                        $_sbProfile['tier_label'] = 'Thành viên Bạc';
                        $_sbProfile['tier_icon']  = 'fa-award';
                    }

                    $_sbRawAvatar = trim((string)($_sbRow['Anh_Dai_Dien'] ?? ''));
                    if ($_sbRawAvatar !== '') {
                        $_sbNormAv = ltrim(str_replace('\\', '/', $_sbRawAvatar), '/');
                        if (
                            strpos($_sbNormAv, '..') === false
                            && preg_match('#^assets/images/[a-zA-Z0-9/._-]+$#', $_sbNormAv)
                            && is_file(__DIR__ . '/../' . $_sbNormAv)
                        ) {
                            $_sbProfile['avatar_url'] = function_exists('asset') ? asset($_sbNormAv) : (BASE_URL . $_sbNormAv);
                        } elseif (preg_match('#^https://[^\s"\'<>]+$#i', $_sbRawAvatar)) {
                            $_sbProfile['avatar_url'] = $_sbRawAvatar;
                        }
                    }
                }
            }
        } catch (\Throwable $_sbErr) {
            // Safe fallback
        }
        $GLOBALS['__boNavUserProfileCache'][$_uid] = $_sbProfile;
    }
    $_sbPoints    = max(0, (int)($_sbProfile['points'] ?? 0));
    $_sbTierLabel = (string)($_sbProfile['tier_label'] ?? 'Thành viên Đồng');
    $_sbAvatarUrl = (string)($_sbProfile['avatar_url'] ?? '');
}
$_sbUserInitial = mb_strtoupper(mb_substr(trim((string)currentUserName()), 0, 1, 'UTF-8'), 'UTF-8') ?: 'U';

// Không hiển thị số badge giả lập khi chưa có bộ đếm chưa đọc thực từ hệ thống
$_unreadMsg   = 0;
$_unreadNotif = 0;

function _sidebarLink(string $href, string $icon, string $label, string $active, int $badge = 0): string {
    $isCurrent = basename($active) === basename($href);
    $isActive  = $isCurrent ? 'active' : '';
    $ariaAttr  = $isCurrent ? ' aria-current="page"' : '';
    $badgeHtml = $badge > 0 ? '<span class="menu-badge">' . $badge . '</span>' : '';
    return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" class="user-menu-link ' . $isActive . '"' . $ariaAttr . '>'
         . '<i class="fa-solid ' . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"></i> ' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . $badgeHtml . '</a>';
}
?>
<link rel="stylesheet" href="<?= asset('assets/css/account-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/account-tvlk.css') ?>">
<aside class="user-sidebar">
    <div class="user-profile-mini">
        <div class="upm-avatar"<?= $_sbAvatarUrl !== '' ? ' style="overflow:hidden;padding:0"' : '' ?>><?php if ($_sbAvatarUrl !== ''): ?><img src="<?= htmlspecialchars($_sbAvatarUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars(currentUserName(), ENT_QUOTES, 'UTF-8') ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block"><?php else: ?><?= e($_sbUserInitial) ?><?php endif; ?></div>
        <div class="upm-info">
            <strong><?= e(currentUserName()) ?></strong>
            <span><?= e(currentUserEmail()) ?></span>
            <span class="upm-points bo-tabular" style="display:inline-flex;align-items:center;gap:4px;margin-top:4px;font-size:11.5px;font-weight:700;color:#b45309"><i class="fa-solid fa-star" style="color:#f59e0b;font-size:10.5px" aria-hidden="true"></i> <?= number_format($_sbPoints, 0, ',', '.') ?> Điểm · <?= htmlspecialchars($_sbTierLabel, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    </div>
    <nav class="user-menu" aria-label="Menu tài khoản">
        <div class="tva-menu-group">Tài khoản &amp; Chuyến đi</div>
        <?= _sidebarLink(BASE_URL.'tai-khoan.php',         'fa-house-user',        'Tổng quan',            $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'dat-phong-cua-toi.php', 'fa-calendar-check',    'Đặt chỗ của tôi',      $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'yeu-cau-cua-toi.php',   'fa-paper-plane',       'Yêu cầu đặt phòng',    $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'yeu-thich.php',         'fa-heart',             'Khách sạn yêu thích',  $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'khach-san-da-xem.php',  'fa-clock-rotate-left', 'Khách sạn đã xem',     $_activePage) ?>

        <div class="tva-menu-group">Ưu đãi &amp; Giao dịch</div>
        <?= _sidebarLink(BASE_URL.'diem-thuong.php',       'fa-star',              'Điểm thưởng',          $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'ma-giam-gia.php',       'fa-ticket',            'Mã giảm giá',          $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'giao-dich.php',         'fa-list-check',        'Danh sách giao dịch',  $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'thanh-toan-cua-toi.php','fa-credit-card',       'Thanh toán',           $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'hoan-tien.php',         'fa-rotate-left',       'Hoàn tiền',            $_activePage) ?>

        <div class="tva-menu-group">Hồ sơ &amp; Hỗ trợ</div>
        <?= _sidebarLink(BASE_URL.'tin-nhan.php',          'fa-comments',          'Tin nhắn',             $_activePage, $_unreadMsg) ?>
        <?= _sidebarLink(BASE_URL.'thong-bao.php',         'fa-bell',              'Thông báo',            $_activePage, $_unreadNotif) ?>
        <?= _sidebarLink(BASE_URL.'ho-so.php',             'fa-user-pen',          'Hồ sơ cá nhân',        $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'hanh-khach.php',        'fa-users',             'Hành khách đã lưu',    $_activePage) ?>
        <?= _sidebarLink(BASE_URL.'chinh-sach-huy.php',    'fa-file-lines',        'Chính sách hủy',       $_activePage) ?>

        <div class="user-menu-divider"></div>

        <?php $_sidebarLogoutCsrf = function_exists('generateCsrfToken') ? generateCsrfToken() : ''; ?>
        <form method="POST" action="<?= BASE_URL ?>dang-xuat.php" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= e($_sidebarLogoutCsrf) ?>">
            <button type="submit" class="user-menu-link user-menu-link--danger" style="width:100%;border:0;background:transparent;font:inherit;text-align:left;cursor:pointer">
                <i class="fa-solid fa-right-from-bracket"></i> Đăng xuất
            </button>
        </form>
    </nav>

    <?php
    $mobileGroups = [
        'Đặt phòng' => [
            ['tai-khoan.php',         'fa-house-user',        'Tổng quan'],
            ['dat-phong-cua-toi.php', 'fa-calendar-check',    'Đặt chỗ của tôi'],
            ['yeu-cau-cua-toi.php',   'fa-paper-plane',       'Yêu cầu đặt phòng'],
            ['yeu-thich.php',         'fa-heart',             'Yêu thích'],
            ['khach-san-da-xem.php',  'fa-clock-rotate-left', 'Đã xem'],
        ],
        'Tài khoản' => [
            ['ho-so.php',             'fa-user-pen',          'Hồ sơ cá nhân'],
            ['hanh-khach.php',        'fa-users',             'Hành khách đã lưu'],
            ['tin-nhan.php',          'fa-comments',          'Tin nhắn'],
            ['thong-bao.php',         'fa-bell',              'Thông báo'],
        ],
        'Ưu đãi' => [
            ['diem-thuong.php',       'fa-star',              'Điểm thưởng'],
            ['ma-giam-gia.php',       'fa-ticket',            'Mã giảm giá'],
        ],
        'Hỗ trợ' => [
            ['giao-dich.php',         'fa-list-check',        'Giao dịch'],
            ['thanh-toan-cua-toi.php','fa-credit-card',       'Thanh toán'],
            ['hoan-tien.php',         'fa-rotate-left',       'Hoàn tiền'],
            ['chinh-sach-huy.php',    'fa-file-lines',        'Chính sách hủy'],
        ],
    ];
    $activeLabel = 'Tổng quan';
    $activeIcon  = 'fa-house-user';
    foreach ($mobileGroups as $grpItems) {
        foreach ($grpItems as $it) {
            if ($_activePage === $it[0]) {
                $activeIcon  = $it[1];
                $activeLabel = $it[2];
                break 2;
            }
        }
    }
    ?>
    <div class="user-mobile-nav">
        <button type="button" class="user-mobile-trigger" id="userMobileMenuBtn" aria-expanded="false" aria-controls="userMobileDrawer">
            <span class="user-mobile-trigger-left">
                <i class="fa-solid <?= e($activeIcon) ?>"></i>
                <span>Menu: <?= e($activeLabel) ?></span>
            </span>
            <i class="fa-solid fa-chevron-down" style="font-size:12px;color:#64748b"></i>
        </button>
        <div class="user-mobile-drawer" id="userMobileDrawer">
            <?php foreach ($mobileGroups as $grpTitle => $grpItems): ?>
            <div>
                <div class="user-mobile-group-title"><?= e($grpTitle) ?></div>
                <div class="user-mobile-group-links">
                    <?php foreach ($grpItems as $it):
                        $isAct = ($_activePage === $it[0]) ? 'active' : '';
                    ?>
                    <a href="<?= BASE_URL . e($it[0]) ?>" class="user-mobile-link <?= $isAct ?>"<?= $isAct !== '' ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid <?= e($it[1]) ?>" aria-hidden="true"></i>
                        <span><?= e($it[2]) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <form method="POST" action="<?= BASE_URL ?>dang-xuat.php" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($_sidebarLogoutCsrf) ?>">
                <button type="submit" class="user-mobile-link user-mobile-link--danger" style="width:100%;border:0;background:transparent;font:inherit;text-align:left;cursor:pointer">
                    <i class="fa-solid fa-right-from-bracket"></i>
                    <span>Đăng xuất</span>
                </button>
            </form>
        </div>
    </div>
</aside>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    var btn = document.getElementById('userMobileMenuBtn');
    var drawer = document.getElementById('userMobileDrawer');
    if (btn && drawer) {
        btn.addEventListener('click', function(){
            var open = drawer.classList.toggle('is-open');
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        document.addEventListener('keydown', function(e){
            if (e.key === 'Escape' && drawer.classList.contains('is-open')) {
                drawer.classList.remove('is-open');
                btn.setAttribute('aria-expanded', 'false');
                btn.focus();
            }
        });
    }
})();
</script>
