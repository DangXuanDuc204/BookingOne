<?php
require_once __DIR__ . '/config/config.php';
$pageTitle = 'Điều khoản sử dụng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';

$terms = [
    ['title'=>'1. Chấp nhận điều khoản',
     'content'=>'Bằng cách truy cập và sử dụng BookingOne, bạn đồng ý tuân thủ các điều khoản và điều kiện này. Nếu bạn không đồng ý với bất kỳ phần nào, vui lòng không sử dụng dịch vụ của chúng tôi.'],
    ['title'=>'2. Tài khoản người dùng',
     'content'=>'Bạn chịu trách nhiệm bảo mật thông tin đăng nhập của mình. Không được chia sẻ tài khoản với người khác. Bạn phải cung cấp thông tin chính xác khi đăng ký. Chúng tôi có quyền đình chỉ tài khoản vi phạm điều khoản.'],
    ['title'=>'3. Đặt phòng và thanh toán',
     'content'=>'Mọi đặt phòng đều phải được xác nhận bởi khách sạn. Giá hiển thị là giá tại thời điểm đặt và có thể thay đổi. Thanh toán được thực hiện trực tiếp tại khách sạn hoặc qua cổng thanh toán an toàn. BookingOne không chịu trách nhiệm về sự thay đổi giá từ phía khách sạn.'],
    ['title'=>'4. Hủy và hoàn tiền',
     'content'=>'Chính sách hủy phụ thuộc vào từng khách sạn và được hiển thị rõ ràng trước khi đặt. Yêu cầu hoàn tiền cần được gửi trong thời hạn quy định. BookingOne sẽ hỗ trợ xử lý hoàn tiền nhưng thời gian thực tế phụ thuộc vào ngân hàng.'],
    ['title'=>'5. Trách nhiệm của người dùng',
     'content'=>'Không sử dụng dịch vụ cho mục đích bất hợp pháp. Không đăng thông tin sai lệch hoặc gian lận. Không can thiệp vào hệ thống hoặc cơ sở dữ liệu. Tôn trọng quyền riêng tư của người dùng khác và nhân viên khách sạn.'],
    ['title'=>'6. Giới hạn trách nhiệm',
     'content'=>'BookingOne là nền tảng trung gian và không chịu trách nhiệm về chất lượng dịch vụ của khách sạn. Chúng tôi không đảm bảo tính liên tục của dịch vụ và có thể tạm ngừng để bảo trì. Trách nhiệm tối đa của chúng tôi không vượt quá số tiền bạn đã thanh toán cho đặt phòng liên quan.'],
    ['title'=>'7. Sở hữu trí tuệ',
     'content'=>'Tất cả nội dung trên BookingOne bao gồm logo, hình ảnh, văn bản đều thuộc sở hữu của chúng tôi hoặc đối tác. Không được sao chép, phân phối hoặc sử dụng thương mại mà không có sự cho phép bằng văn bản.'],
    ['title'=>'8. Thay đổi điều khoản',
     'content'=>'Chúng tôi có quyền cập nhật điều khoản này bất cứ lúc nào. Thay đổi quan trọng sẽ được thông báo trước 30 ngày. Việc tiếp tục sử dụng dịch vụ sau khi thay đổi có hiệu lực đồng nghĩa với việc bạn chấp nhận điều khoản mới.'],
];
?>
<div class="simple-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#1e3a5f,#0f172a);padding:48px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Điều khoản sử dụng</h1>
                <p>Cập nhật lần cuối: <?= date('d/m/Y') ?></p>
            </div>
        </div>
    </div>
    <div class="page-container">
        <div class="user-card" style="margin-bottom:20px;padding:20px 24px;background:#fff7ed;border:1px solid #fed7aa">
            <p style="font-size:14px;color:#92400e;margin:0">
                <i class="fa-solid fa-triangle-exclamation"></i>
                Vui lòng đọc kỹ các điều khoản này trước khi sử dụng dịch vụ BookingOne.
                Việc sử dụng dịch vụ đồng nghĩa với việc bạn đã đọc và đồng ý với tất cả điều khoản dưới đây.
            </p>
        </div>
        <?php foreach ($terms as $term): ?>
        <div class="user-card" style="margin-bottom:14px">
            <h2 style="font-size:15px;font-weight:700;color:#0f172a;margin-bottom:10px"><?= e($term['title']) ?></h2>
            <p style="font-size:14px;color:#374151;line-height:1.8"><?= e($term['content']) ?></p>
        </div>
        <?php endforeach; ?>
        <div class="user-card" style="text-align:center;padding:28px">
            <h3 style="font-size:16px;font-weight:700;margin-bottom:8px">Câu hỏi về điều khoản?</h3>
            <p style="color:#64748b;margin-bottom:16px;font-size:14px">Email: <strong>legal@bookingone.vn</strong></p>
            <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary"><i class="fa-solid fa-envelope"></i> Liên hệ</a>
        </div>
    </div>
</div>
<?php include 'includes/footer.php'; ?>
