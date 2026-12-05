<?php
require_once __DIR__ . '/config/config.php';
$pageTitle = 'Về chúng tôi – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="simple-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#0194f3,#0064d2);padding:56px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Về BookingOne</h1>
                <p>Nền tảng đặt phòng khách sạn trực tuyến uy tín hàng đầu Việt Nam</p>
            </div>
        </div>
    </div>
    <div class="page-container">
        <!-- Sứ mệnh -->
        <div class="user-card" style="margin-bottom:24px;text-align:center;padding:40px">
            <div style="font-size:48px;margin-bottom:16px">🏨</div>
            <h2 style="font-size:24px;font-weight:800;margin-bottom:12px">Sứ mệnh của chúng tôi</h2>
            <p style="font-size:16px;color:#64748b;max-width:600px;margin:0 auto;line-height:1.8">
                BookingOne ra đời với sứ mệnh kết nối du khách với những khách sạn tốt nhất trên toàn quốc,
                mang đến trải nghiệm đặt phòng đơn giản, nhanh chóng và giá tốt nhất.
            </p>
        </div>
        <!-- Số liệu -->
        <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:24px">
            <?php
            $stats = [
                ['num'=>'500+',  'label'=>'Khách sạn đối tác', 'icon'=>'fa-hotel',        'color'=>'#0194f3'],
                ['num'=>'50+',   'label'=>'Tỉnh thành',        'icon'=>'fa-map-location-dot','color'=>'#16a34a'],
                ['num'=>'10K+',  'label'=>'Lượt đặt phòng',    'icon'=>'fa-calendar-check','color'=>'#f59e0b'],
                ['num'=>'4.8★',  'label'=>'Đánh giá trung bình','icon'=>'fa-star',         'color'=>'#ff5e1f'],
            ];
            foreach ($stats as $s): ?>
            <div class="user-card" style="text-align:center;padding:24px">
                <i class="fa-solid <?= $s['icon'] ?>" style="font-size:28px;color:<?= $s['color'] ?>;margin-bottom:10px;display:block"></i>
                <div style="font-size:28px;font-weight:900;color:#0f172a"><?= $s['num'] ?></div>
                <div style="font-size:13px;color:#64748b;margin-top:4px"><?= $s['label'] ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <!-- Câu chuyện -->
        <div class="user-card" style="margin-bottom:24px">
            <h2 class="user-card-title"><i class="fa-solid fa-book-open"></i> Câu chuyện của chúng tôi</h2>
            <p style="font-size:14px;color:#374151;line-height:1.8;margin-bottom:12px">
                BookingOne được thành lập với mục tiêu đơn giản hóa việc tìm kiếm và đặt phòng khách sạn tại Việt Nam.
                Chúng tôi hiểu rằng mỗi chuyến đi đều quan trọng, và việc tìm được chỗ nghỉ phù hợp là yếu tố then chốt
                tạo nên một kỳ nghỉ hoàn hảo.
            </p>
            <p style="font-size:14px;color:#374151;line-height:1.8">
                Với đội ngũ chuyên nghiệp và công nghệ hiện đại, BookingOne cam kết mang đến cho bạn
                trải nghiệm đặt phòng tốt nhất: giá cả minh bạch, xác nhận tức thì, và hỗ trợ 24/7.
            </p>
        </div>
        <!-- Giá trị cốt lõi -->
        <div class="user-card" style="margin-bottom:24px">
            <h2 class="user-card-title"><i class="fa-solid fa-heart"></i> Giá trị cốt lõi</h2>
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:16px">
                <?php
                $values = [
                    ['icon'=>'fa-shield-halved','color'=>'#0194f3','title'=>'Tin cậy','desc'=>'Thông tin khách sạn chính xác, giá cả minh bạch, không phí ẩn'],
                    ['icon'=>'fa-bolt',         'color'=>'#f59e0b','title'=>'Nhanh chóng','desc'=>'Đặt phòng trong vài phút, xác nhận tức thì qua email'],
                    ['icon'=>'fa-headset',      'color'=>'#16a34a','title'=>'Hỗ trợ 24/7','desc'=>'Đội ngũ hỗ trợ luôn sẵn sàng giải đáp mọi thắc mắc'],
                ];
                foreach ($values as $v): ?>
                <div style="text-align:center;padding:20px;background:#f6f8fb;border-radius:12px">
                    <i class="fa-solid <?= $v['icon'] ?>" style="font-size:28px;color:<?= $v['color'] ?>;margin-bottom:10px;display:block"></i>
                    <h3 style="font-size:15px;font-weight:700;margin-bottom:6px"><?= $v['title'] ?></h3>
                    <p style="font-size:13px;color:#64748b"><?= $v['desc'] ?></p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <!-- Liên hệ -->
        <div class="user-card" style="text-align:center;padding:32px">
            <h3 style="font-size:18px;font-weight:700;margin-bottom:8px">Liên hệ với chúng tôi</h3>
            <p style="color:#64748b;margin-bottom:20px">Chúng tôi luôn sẵn sàng lắng nghe và hỗ trợ bạn</p>
            <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary"><i class="fa-solid fa-envelope"></i> Liên hệ</a>
                <a href="<?= BASE_URL ?>hop-tac.php" class="btn btn-outline-primary"><i class="fa-solid fa-handshake"></i> Hợp tác</a>
            </div>
        </div>
    </div>
</div>
<?php include 'includes/footer.php'; ?>
