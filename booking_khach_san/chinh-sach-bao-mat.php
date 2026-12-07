<?php
require_once __DIR__ . '/config/config.php';
$pageTitle = 'Chính sách bảo mật – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';

$sections = [
    ['icon'=>'fa-database','color'=>'#0064D2','bg'=>'#EFF6FF','title'=>'Thông tin chúng tôi thu thập',
     'content'=>'Chúng tôi thu thập các thông tin sau khi bạn sử dụng dịch vụ: Họ tên, địa chỉ email, số điện thoại khi đăng ký tài khoản; Thông tin đặt phòng bao gồm ngày lưu trú, loại phòng, số khách; Thông tin thanh toán (không lưu trữ số thẻ đầy đủ); Dữ liệu sử dụng như trang đã xem, tìm kiếm, thời gian truy cập.'],
    ['icon'=>'fa-shield-halved','color'=>'#15803D','bg'=>'#F0FDF4','title'=>'Cách chúng tôi bảo vệ thông tin',
     'content'=>'Tất cả dữ liệu được mã hóa bằng SSL/TLS khi truyền tải. Mật khẩu được băm (hash) an toàn trước khi lưu trữ. Chúng tôi không bao giờ chia sẻ thông tin cá nhân của bạn với bên thứ ba vì mục đích thương mại. Hệ thống được kiểm tra bảo mật định kỳ.'],
    ['icon'=>'fa-share-nodes','color'=>'#6D28D9','bg'=>'#F5F3FF','title'=>'Chia sẻ thông tin',
     'content'=>'Chúng tôi chỉ chia sẻ thông tin cần thiết với khách sạn đối tác để hoàn tất đặt phòng của bạn. Chúng tôi không bán, cho thuê hoặc trao đổi thông tin cá nhân của bạn với bên thứ ba. Trong trường hợp pháp lý bắt buộc, chúng tôi có thể cung cấp thông tin theo yêu cầu của cơ quan có thẩm quyền.'],
    ['icon'=>'fa-cookie','color'=>'#B45309','bg'=>'#FFFBEB','title'=>'Cookie và theo dõi',
     'content'=>'Chúng tôi sử dụng cookie để cải thiện trải nghiệm người dùng, ghi nhớ thông tin đăng nhập và phân tích hành vi sử dụng. Bạn có thể tắt cookie trong cài đặt trình duyệt, tuy nhiên một số tính năng có thể không hoạt động đầy đủ.'],
    ['icon'=>'fa-user-shield','color'=>'#B91C1C','bg'=>'#FEF2F2','title'=>'Quyền của bạn theo Luật Bảo vệ dữ liệu cá nhân (91/2025/QH15)',
     'content'=>'Bạn có quyền: Truy cập và tải bản sao dữ liệu cá nhân định dạng JSON ngay trong mục Hồ sơ cá nhân; Yêu cầu chỉnh sửa thông tin không chính xác; Gửi yêu cầu xóa hoặc ẩn danh dữ liệu cá nhân có mã phiếu theo dõi; Từ chối nhận email tiếp thị; Khiếu nại về việc xử lý dữ liệu cá nhân.'],
    ['icon'=>'fa-clock-rotate-left','color'=>'#475569','bg'=>'#F1F5F9','title'=>'Thay đổi chính sách',
     'content'=>'Chúng tôi có thể cập nhật chính sách bảo mật này theo thời gian. Mọi thay đổi quan trọng sẽ được thông báo qua email hoặc thông báo trên website. Việc tiếp tục sử dụng dịch vụ sau khi thay đổi có hiệu lực đồng nghĩa với việc bạn chấp nhận chính sách mới.'],
];
?>
<style>
.bo-privacy-page { overflow-x: clip; }
.bo-privacy-card { margin-bottom: 16px; overflow-wrap: anywhere; }
.bo-privacy-heading { font-size: 16px; font-weight: 700; color: #0F172A; display: flex; align-items: center; gap: 10px; margin: 0 0 12px; line-height: 1.4; }
.bo-privacy-icon { width: 34px; height: 34px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; font-size: 15px; flex-shrink: 0; }
.bo-privacy-body { font-size: 14px; color: #334155; line-height: 1.8; margin: 0; }
.bo-privacy-actions { display: flex; justify-content: center; gap: 10px; flex-wrap: wrap; }
</style>
<main id="mainContent" class="simple-page bo-privacy-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#1E3A5F,#0F172A);padding:48px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Chính sách bảo mật</h1>
                <p style="color:#E2E8F0">Cập nhật lần cuối: <?= date('d/m/Y') ?></p>
            </div>
        </div>
    </div>
    <div class="page-container">
        <div class="user-card bo-privacy-card" style="margin-bottom:20px;padding:20px 24px;background:#EFF6FF;border:1px solid #BFDBFE">
            <p style="font-size:14px;color:#1E3A8A;margin:0;line-height:1.65">
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                BookingOne cam kết bảo vệ quyền riêng tư và thông tin cá nhân của bạn theo Luật Bảo vệ dữ liệu cá nhân (91/2025/QH15).
                Chính sách này mô tả cách chúng tôi thu thập, sử dụng, lưu trữ và bảo vệ dữ liệu của bạn.
            </p>
        </div>
        <?php foreach ($sections as $s): ?>
        <section class="user-card bo-privacy-card">
            <h2 class="bo-privacy-heading">
                <span class="bo-privacy-icon" style="background:<?= e($s['bg']) ?>;color:<?= e($s['color']) ?>">
                    <i class="fa-solid <?= e($s['icon']) ?>" aria-hidden="true"></i>
                </span>
                <span><?= e($s['title']) ?></span>
            </h2>
            <p class="bo-privacy-body"><?= e($s['content']) ?></p>
        </section>
        <?php endforeach; ?>
        <section class="user-card bo-privacy-card" style="text-align:center;padding:28px 20px">
            <h2 style="font-size:17px;font-weight:700;color:#0F172A;margin:0 0 8px">Thực hiện quyền dữ liệu hoặc đặt câu hỏi về bảo mật?</h2>
            <p style="color:#475569;margin:0 0 18px;font-size:14px;line-height:1.6">
                Bạn có thể tải bản sao dữ liệu hoặc gửi yêu cầu xóa / ẩn danh trực tiếp trong Hồ sơ cá nhân, hoặc liên hệ bộ phận bảo mật qua email: <strong>privacy@bookingone.vn</strong>
            </p>
            <div class="bo-privacy-actions">
                <a href="<?= BASE_URL ?>ho-so.php#privacyRightsCard" class="btn btn-primary" style="background:#0064D2;border-color:#0064D2;color:#FFFFFF">
                    <i class="fa-solid fa-user-shield" aria-hidden="true"></i> Quản lý quyền dữ liệu cá nhân
                </a>
                <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-outline-primary" style="border-color:#0064D2;color:#0064D2;background:#FFFFFF">
                    <i class="fa-solid fa-envelope" aria-hidden="true"></i> Gửi liên hệ bảo mật
                </a>
                <a href="<?= BASE_URL ?>ho-tro.php" class="btn btn-outline-primary" style="border-color:#CBD5E1;color:#334155;background:#FFFFFF">
                    <i class="fa-solid fa-life-ring" aria-hidden="true"></i> Trung tâm hỗ trợ
                </a>
            </div>
        </section>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
