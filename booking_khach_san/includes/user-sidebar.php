<?php
$_activePage = basename($_SERVER['PHP_SELF']);
$_uid = currentUserId();

// Đếm tin nhắn chưa đọc (demo)
$_unreadMsg  = isset($_SESSION['chat_demo']) ? count($_SESSION['chat_demo']) : 0;
$_unreadNotif = 2;

function _sidebarLink(string $href, string $icon, string $label, string $active, int $badge = 0): string {
    $isActive = basename($active) === basename($href) ? 'active' : '';
    $badgeHtml = $badge > 0 ? '<span class="menu-badge">' . $badge . '</span>' : '';
    return '<a href="' . $href . '" class="user-menu-link ' . $isActive . '">'
         . '<i class="fa-solid ' . $icon . '"></i> ' . $label . $badgeHtml . '</a>';
}
?>
<link rel="stylesheet" href="<?= asset('assets/css/account-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/account-tvlk.css') ?>">
<aside class="user-sidebar">
    <div class="user-profile-mini">
        <div class="upm-avatar"><?= mb_substr(currentUserName(), 0, 1, 'UTF-8') ?></div>
        <div class="upm-info">
            <strong><?= e(currentUserName()) ?></strong>
            <span><?= e(currentUserEmail()) ?></span>
        </div>
    </div>
    <nav class="user-menu">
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

        <a href="<?= BASE_URL ?>dang-xuat.php" class="user-menu-link user-menu-link--danger">
            <i class="fa-solid fa-right-from-bracket"></i> Đăng xuất
        </a>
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
                    <a href="<?= BASE_URL . e($it[0]) ?>" class="user-mobile-link <?= $isAct ?>">
                        <i class="fa-solid <?= e($it[1]) ?>"></i>
                        <span><?= e($it[2]) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <a href="<?= BASE_URL ?>dang-xuat.php" class="user-mobile-link user-mobile-link--danger">
                <i class="fa-solid fa-right-from-bracket"></i>
                <span>Đăng xuất</span>
            </a>
        </div>
    </div>
</aside>
<script>
(function(){
    var btn = document.getElementById('userMobileMenuBtn');
    var drawer = document.getElementById('userMobileDrawer');
    if (btn && drawer) {
        btn.addEventListener('click', function(){
            var open = drawer.classList.toggle('is-open');
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }
})();
</script>
