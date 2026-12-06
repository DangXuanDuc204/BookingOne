<?php
require_once __DIR__ . '/config/config.php';

$pageTitle = 'Chính sách hủy phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';

$policies = [
    [
        'icon'  => 'fa-calendar-xmark',
        'color' => '#ef4444',
        'title' => 'Chính sách hủy phòng',
        'items' => [
            'Hủy trước 24 giờ so với giờ nhận phòng: Miễn phí hủy, hoàn tiền 100%.',
            'Hủy trong vòng 24 giờ trước giờ nhận phòng: Phí hủy 1 đêm đầu tiên.',
            'Không đến (No-show): Phí hủy toàn bộ số tiền đặt phòng.',
            'Một số khách sạn có chính sách hủy riêng, vui lòng kiểm tra trước khi đặt.',
        ],
    ],
    [
        'icon'  => 'fa-rotate-left',
        'color' => '#d97706',
        'title' => 'Điều kiện hoàn tiền',
        'items' => [
            'Hoàn tiền được xử lý trong 3-7 ngày làm việc sau khi yêu cầu được duyệt.',
            'Tiền hoàn về phương thức thanh toán ban đầu hoặc theo yêu cầu của khách.',
            'Phí giao dịch ngân hàng (nếu có) sẽ do khách hàng chịu.',
            'Hoàn tiền chỉ áp dụng cho các đơn đã thanh toán qua hệ thống.',
        ],
    ],
    [
        'icon'  => 'fa-right-to-bracket',
        'color' => '#0194f3',
        'title' => 'Quy định nhận phòng',
        'items' => [
            'Giờ nhận phòng tiêu chuẩn: 14:00 (có thể khác tùy khách sạn).',
            'Nhận phòng sớm (Early check-in): Liên hệ khách sạn trước ít nhất 24 giờ.',
            'Khách cần xuất trình CMND/CCCD hoặc hộ chiếu khi nhận phòng.',
            'Mã đặt phòng cần được cung cấp khi làm thủ tục nhận phòng.',
        ],
    ],
    [
        'icon'  => 'fa-right-from-bracket',
        'color' => '#16a34a',
        'title' => 'Quy định trả phòng',
        'items' => [
            'Giờ trả phòng tiêu chuẩn: 12:00 (có thể khác tùy khách sạn).',
            'Trả phòng muộn (Late check-out): Liên hệ khách sạn, có thể phát sinh phí.',
            'Khách chịu trách nhiệm về mọi thiệt hại tài sản trong thời gian lưu trú.',
            'Thanh toán các dịch vụ phát sinh (minibar, dịch vụ phòng...) khi trả phòng.',
        ],
    ],
    [
        'icon'  => 'fa-shield-halved',
        'color' => '#9333ea',
        'title' => 'Điều khoản sử dụng',
        'items' => [
            'BookingOne chỉ là nền tảng trung gian kết nối khách hàng và khách sạn.',
            'Mọi tranh chấp về chất lượng dịch vụ cần được giải quyết trực tiếp với khách sạn.',
            'BookingOne không chịu trách nhiệm về các thay đổi từ phía khách sạn.',
            'Thông tin cá nhân được bảo mật theo chính sách bảo mật của BookingOne.',
        ],
    ],
];

$faqs = [
    ['q'=>'Tôi có thể hủy đặt phòng miễn phí không?',
     'a'=>'Có, nếu bạn hủy trước 24 giờ so với giờ nhận phòng. Một số khách sạn có chính sách linh hoạt hơn, vui lòng kiểm tra chi tiết khi đặt phòng.'],
    ['q'=>'Tiền hoàn về tài khoản trong bao lâu?',
     'a'=>'Thông thường 3-7 ngày làm việc sau khi yêu cầu được duyệt. Thời gian thực tế phụ thuộc vào ngân hàng của bạn.'],
    ['q'=>'Tôi có thể thay đổi ngày đặt phòng không?',
     'a'=>'Bạn có thể gia hạn phòng (kéo dài ngày trả phòng) thông qua tính năng "Gia hạn phòng". Để thay đổi ngày nhận phòng, vui lòng liên hệ khách sạn trực tiếp.'],
    ['q'=>'Nếu khách sạn không đúng mô tả thì sao?',
     'a'=>'Vui lòng liên hệ hỗ trợ BookingOne ngay khi phát hiện vấn đề. Chúng tôi sẽ hỗ trợ giải quyết và xem xét hoàn tiền nếu phù hợp.'],
    ['q'=>'Tôi có thể đặt phòng cho người khác không?',
     'a'=>'Có. Khi đặt phòng, bạn điền thông tin người liên hệ là người sẽ nhận phòng. Người đó cần xuất trình CMND/CCCD khi nhận phòng.'],
];
?>

<div class="simple-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#0f172a,#1e3a5f);padding:48px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Chính sách hủy phòng &amp; Điều kiện đặt phòng</h1>
                <p>Thông tin đầy đủ về chính sách của BookingOne</p>
            </div>
        </div>
    </div>

    <div class="page-container">

        <!-- Các chính sách -->
        <div style="display:flex;flex-direction:column;gap:20px;margin-bottom:40px">
            <?php foreach ($policies as $pol): ?>
            <div class="user-card">
                <h2 style="font-size:17px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:10px;margin:0 0 16px">
                    <span style="width:36px;height:36px;border-radius:10px;background:<?= $pol['color'] ?>22;color:<?= $pol['color'] ?>;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0">
                        <i class="fa-solid <?= $pol['icon'] ?>"></i>
                    </span>
                    <?= e($pol['title']) ?>
                </h2>
                <ul style="list-style:none;padding:0;margin:0;display:flex;flex-direction:column;gap:10px">
                    <?php foreach ($pol['items'] as $item): ?>
                    <li style="display:flex;align-items:flex-start;gap:10px;font-size:14px;color:#374151;line-height:1.6">
                        <i class="fa-solid fa-circle-check" style="color:<?= $pol['color'] ?>;margin-top:3px;flex-shrink:0;font-size:13px"></i>
                        <?= e($item) ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- FAQ -->
        <div class="user-card" style="margin-bottom:24px">
            <h2 style="font-size:18px;font-weight:700;margin:0 0 20px;display:flex;align-items:center;gap:8px">
                <i class="fa-solid fa-circle-question" style="color:#0194f3"></i> Câu hỏi thường gặp
            </h2>
            <div class="faq-list">
                <?php foreach ($faqs as $faq): ?>
                <div class="faq-item" data-q="<?= htmlspecialchars(mb_strtolower($faq['q'])) ?>">
                    <button class="faq-question" type="button">
                        <span><?= htmlspecialchars($faq['q']) ?></span>
                        <i class="fa-solid fa-chevron-down faq-icon"></i>
                    </button>
                    <div class="faq-answer"><p><?= htmlspecialchars($faq['a']) ?></p></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Liên hệ hỗ trợ -->
        <div class="user-card" style="text-align:center;padding:32px">
            <i class="fa-solid fa-headset" style="font-size:40px;color:#0194f3;margin-bottom:12px;display:block"></i>
            <h3 style="font-size:18px;font-weight:700;margin:0 0 8px">Cần hỗ trợ thêm?</h3>
            <p style="font-size:14px;color:#64748b;margin:0 0 20px">Đội ngũ hỗ trợ BookingOne luôn sẵn sàng 24/7</p>
            <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>ho-tro.php" class="btn btn-primary">
                    <i class="fa-solid fa-headset"></i> Trung tâm hỗ trợ
                </a>
                <a href="tel:19001234" class="btn btn-outline-primary">
                    <i class="fa-solid fa-phone"></i> 1900 1234
                </a>
            </div>
        </div>

    </div>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function toggleFaq(btn) {
    var item = btn.closest('.faq-item');
    var answer = item.querySelector('.faq-answer');
    var icon = btn.querySelector('.faq-icon');
    var isOpen = item.classList.contains('open');
    document.querySelectorAll('.faq-item.open').forEach(function(el) {
        el.classList.remove('open');
        el.querySelector('.faq-answer').style.maxHeight = '0';
        el.querySelector('.faq-icon').style.transform = '';
    });
    if (!isOpen) {
        item.classList.add('open');
        answer.style.maxHeight = answer.scrollHeight + 'px';
        icon.style.transform = 'rotate(180deg)';
    }
}
document.querySelectorAll('.faq-question').forEach(function(btn) {
    btn.addEventListener('click', function() { toggleFaq(btn); });
});
</script>

<?php include 'includes/footer.php'; ?>
