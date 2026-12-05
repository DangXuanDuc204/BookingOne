<?php
require_once __DIR__ . '/config/config.php';
$pageTitle = 'Chính sách bảo mật – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';

$sections = [
    ['icon'=>'fa-database','color'=>'#0194f3','title'=>'Thông tin chúng tôi thu thập',
     'content'=>'Chúng tôi thu thập các thông tin sau khi bạn sử dụng dịch vụ: Họ tên, địa chỉ email, số điện thoại khi đăng ký tài khoản; Thông tin đặt phòng bao gồm ngày lưu trú, loại phòng, số khách; Thông tin thanh toán (không lưu trữ số thẻ đầy đủ); Dữ liệu sử dụng như trang đã xem, tìm kiếm, thời gian truy cập.'],
    ['icon'=>'fa-shield-halved','color'=>'#16a34a','title'=>'Cách chúng tôi bảo vệ thông tin',
     'content'=>'Tất cả dữ liệu được mã hóa bằng SSL/TLS khi truyền tải. Mật khẩu được băm (hash) bằng thuật toán bcrypt trước khi lưu trữ. Chúng tôi không bao giờ chia sẻ thông tin cá nhân của bạn với bên thứ ba vì mục đích thương mại. Hệ thống được kiểm tra bảo mật định kỳ.'],
    ['icon'=>'fa-share-nodes','color'=>'#9333ea','title'=>'Chia sẻ thông tin',
     'content'=>'Chúng tôi chỉ chia sẻ thông tin cần thiết với khách sạn đối tác để hoàn tất đặt phòng của bạn. Chúng tôi không bán, cho thuê hoặc trao đổi thông tin cá nhân của bạn với bên thứ ba. Trong trường hợp pháp lý bắt buộc, chúng tôi có thể cung cấp thông tin theo yêu cầu của cơ quan có thẩm quyền.'],
    ['icon'=>'fa-cookie','color'=>'#d97706','title'=>'Cookie và theo dõi',
     'content'=>'Chúng tôi sử dụng cookie để cải thiện trải nghiệm người dùng, ghi nhớ thông tin đăng nhập và phân tích hành vi sử dụng. Bạn có thể tắt cookie trong cài đặt trình duyệt, tuy nhiên một số tính năng có thể không hoạt động đầy đủ.'],
    ['icon'=>'fa-user-shield','color'=>'#ef4444','title'=>'Quyền của bạn',
     'content'=>'Bạn có quyền: Truy cập và xem thông tin cá nhân đã cung cấp; Yêu cầu chỉnh sửa thông tin không chính xác; Yêu cầu xóa tài khoản và dữ liệu liên quan; Từ chối nhận email marketing; Khiếu nại về việc xử lý dữ liệu cá nhân.'],
    ['icon'=>'fa-clock-rotate-left','color'=>'#64748b','title'=>'Thay đổi chính sách',
     'content'=>'Chúng tôi có thể cập nhật chính sách bảo mật này theo thời gian. Mọi thay đổi quan trọng sẽ được thông báo qua email hoặc thông báo trên website. Việc tiếp tục sử dụng dịch vụ sau khi thay đổi có hiệu lực đồng nghĩa với việc bạn chấp nhận chính sách mới.'],
];
?>
<div class="simple-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#1e3a5f,#0f172a);padding:48px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Chính sách bảo mật</h1>
                <p>Cập nhật lần cuối: <?= date('d/m/Y') ?></p>
            </div>
        </div>
    </div>
    <div class="page-container">
        <div class="user-card" style="margin-bottom:20px;padding:20px 24px;background:#f0f9ff;border:1px solid #bae6fd">
            <p style="font-size:14px;color:#0369a1;margin:0">
                <i class="fa-solid fa-circle-info"></i>
                BookingOne cam kết bảo vệ quyền riêng tư và thông tin cá nhân của bạn.
                Chính sách này mô tả cách chúng tôi thu thập, sử dụng và bảo vệ dữ liệu của bạn.
            </p>
        </div>
        <?php foreach ($sections as $s): ?>
        <div class="user-card" style="margin-bottom:16px">
            <h2 style="font-size:16px;font-weight:700;display:flex;align-items:center;gap:10px;margin-bottom:12px">
                <span style="width:34px;height:34px;border-radius:8px;background:<?= $s['color'] ?>22;color:<?= $s['color'] ?>;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0">
                    <i class="fa-solid <?= $s['icon'] ?>"></i>
                </span>
                <?= e($s['title']) ?>
            </h2>
            <p style="font-size:14px;color:#374151;line-height:1.8"><?= e($s['content']) ?></p>
        </div>
        <?php endforeach; ?>
        <div class="user-card" style="text-align:center;padding:28px">
            <h3 style="font-size:16px;font-weight:700;margin-bottom:8px">Có câu hỏi về bảo mật?</h3>
            <p style="color:#64748b;margin-bottom:16px;font-size:14px">Liên hệ với chúng tôi qua email: <strong>privacy@bookingone.vn</strong></p>
            <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary"><i class="fa-solid fa-envelope"></i> Liên hệ</a>
        </div>
    </div>
</div>
<?php include 'includes/footer.php'; ?>
