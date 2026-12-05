<footer class="site-footer site-footer--tvlk">
    <div class="footer-top">
        <div class="container">
            <div class="footer-grid">

                <!-- Cột 1: Thương hiệu -->
                <div class="footer-col footer-brand">
                    <a href="<?= BASE_URL ?>" class="footer-logo">
                        <i class="fa-solid fa-hotel"></i>
                        <span>Booking<strong>One</strong></span>
                    </a>
                    <p>Nền tảng tra cứu &amp; đặt phòng khách sạn xác minh trên toàn quốc, kết hợp gợi ý AI thông minh.</p>
                    <a href="<?= BASE_URL ?>hop-tac.php" class="footer-partner-cta">
                        <i class="fa-solid fa-handshake"></i> Hợp tác với BookingOne
                    </a>
                    <?php
                    $socialChannels = [
                        ['env' => 'SOCIAL_FACEBOOK_URL',  'label' => 'Facebook',  'icon' => 'fa-brands fa-facebook-f'],
                        ['env' => 'SOCIAL_INSTAGRAM_URL', 'label' => 'Instagram', 'icon' => 'fa-brands fa-instagram'],
                        ['env' => 'SOCIAL_YOUTUBE_URL',   'label' => 'YouTube',   'icon' => 'fa-brands fa-youtube'],
                        ['env' => 'SOCIAL_TIKTOK_URL',    'label' => 'TikTok',    'icon' => 'fa-brands fa-tiktok'],
                    ];
                    $activeSocials = [];
                    foreach ($socialChannels as $ch) {
                        $u = trim((string)(getenv($ch['env']) ?: ($_ENV[$ch['env']] ?? '')));
                        if ($u !== '' && filter_var($u, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $u)) {
                            $ch['url'] = $u;
                            $activeSocials[] = $ch;
                        }
                    }
                    if (!empty($activeSocials)):
                    ?>
                    <div class="footer-social">
                        <?php foreach ($activeSocials as $ch): ?>
                        <a href="<?= e($ch['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e($ch['label']) ?>"><i class="<?= e($ch['icon']) ?>"></i></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Cột 2: Khám phá -->
                <div class="footer-col">
                    <h4>Khám phá</h4>
                    <ul>
                        <li><a href="<?= BASE_URL ?>khach-san.php">Tất cả khách sạn</a></li>
                        <li><a href="<?= BASE_URL ?>uu-dai.php">Ưu đãi khách sạn</a></li>
                        <li><a href="<?= BASE_URL ?>khach-san-da-xem.php">Khách sạn đã xem</a></li>
                        <li><a href="<?= BASE_URL ?>yeu-thich.php">Khách sạn yêu thích</a></li>
                    </ul>
                </div>

                <!-- Cột 3: Hỗ trợ -->
                <div class="footer-col">
                    <h4>Hỗ trợ</h4>
                    <ul>
                        <li><a href="<?= BASE_URL ?>ho-tro.php">Trung tâm hỗ trợ</a></li>
                        <li><a href="<?= BASE_URL ?>lien-he.php">Liên hệ</a></li>
                        <li><a href="<?= BASE_URL ?>chinh-sach-huy.php">Chính sách hủy phòng</a></li>
                        <li><a href="<?= BASE_URL ?>chinh-sach-bao-mat.php">Chính sách bảo mật</a></li>
                        <li><a href="<?= BASE_URL ?>dieu-khoan-su-dung.php">Điều khoản sử dụng</a></li>
                    </ul>
                </div>

                <!-- Cột 4: Về BookingOne -->
                <div class="footer-col">
                    <h4>Về BookingOne</h4>
                    <ul>
                        <li><a href="<?= BASE_URL ?>ve-chung-toi.php">Về chúng tôi</a></li>
                        <li><a href="<?= BASE_URL ?>hop-tac.php">Hợp tác với chúng tôi</a></li>
                        <li><a href="<?= BASE_URL ?>diem-thuong.php">Điểm thưởng</a></li>
                        <li><a href="<?= BASE_URL ?>ma-giam-gia.php">Mã giảm giá</a></li>
                    </ul>
                </div>

                <!-- Cột 5: Liên hệ -->
                <div class="footer-col">
                    <h4>Liên hệ</h4>
                    <ul class="footer-contact">
                        <li><i class="fa-solid fa-location-dot"></i> 123 Nguyễn Huệ, Q.1, TP.HCM</li>
                        <li><i class="fa-solid fa-phone"></i> 1900 1234</li>
                        <li><i class="fa-solid fa-envelope"></i> support@bookingone.vn</li>
                        <li><i class="fa-solid fa-clock"></i> 24/7 – Hỗ trợ mọi lúc</li>
                    </ul>
                </div>

            </div>
        </div>
    </div>

    <div class="footer-bottom">
        <div class="container">
            <p>&copy; <?= date('Y') ?> <?= SITE_NAME ?>. Bảo lưu mọi quyền.</p>
            <p>Thiết kế bởi nhóm sinh viên PTPMMNM</p>
        </div>
    </div>
</footer>

<!-- JS (version bust cache) -->
<script src="<?= asset('assets/js/main.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/main.js') ?>"></script>
<script src="<?= asset('assets/js/bookingone-date-utils.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/bookingone-date-utils.js') ?>"></script>

<?php require_once __DIR__ . '/chat-widget.php'; ?>
</body>
</html>
