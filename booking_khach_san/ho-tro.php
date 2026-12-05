<?php
require_once __DIR__ . '/config/config.php';

$pageTitle = 'Trung tâm hỗ trợ – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';

$faqs = [
    ['q'=>'Làm sao để đặt phòng khách sạn?',
     'a'=>'Bạn tìm kiếm khách sạn theo điểm đến và ngày lưu trú, chọn phòng phù hợp, điền thông tin liên hệ và xác nhận đặt phòng. Bạn sẽ nhận được email xác nhận ngay sau đó.'],
    ['q'=>'Tôi có thể hủy đặt phòng không?',
     'a'=>'Có. Bạn vào mục "Đặt chỗ của tôi", chọn đơn cần hủy và bấm "Hủy đặt phòng". Chính sách hủy phụ thuộc vào từng khách sạn. Vui lòng kiểm tra chính sách trước khi đặt.'],
    ['q'=>'Khi nào tôi nhận được xác nhận đặt phòng?',
     'a'=>'Xác nhận đặt phòng sẽ được gửi qua email ngay sau khi bạn hoàn tất đặt phòng. Nếu không nhận được trong 15 phút, hãy kiểm tra hộp thư spam hoặc liên hệ hỗ trợ.'],
    ['q'=>'Tôi có thể thanh toán tại khách sạn không?',
     'a'=>'Có. Hầu hết các khách sạn trên BookingOne hỗ trợ thanh toán tại nơi ở. Bạn chỉ cần chọn tùy chọn "Thanh toán tại khách sạn" khi đặt phòng.'],
    ['q'=>'Làm sao để dùng mã giảm giá?',
     'a'=>'Khi đặt phòng, bạn nhập mã giảm giá vào ô "Mã khuyến mãi" ở trang xác nhận đặt phòng. Giảm giá sẽ được áp dụng tự động nếu mã hợp lệ.'],
    ['q'=>'Tôi quên mật khẩu thì làm gì?',
     'a'=>'Bạn vào trang đăng nhập, bấm "Quên mật khẩu?" và nhập email đã đăng ký. Chúng tôi sẽ gửi hướng dẫn đặt lại mật khẩu qua email của bạn.'],
    ['q'=>'Làm sao để gia hạn phòng?',
     'a'=>'Vào "Đặt chỗ của tôi", chọn đơn đặt phòng đang hoạt động và bấm "Gia hạn phòng". Chọn ngày trả phòng mới và xác nhận. Phí gia hạn sẽ được tính theo giá phòng hiện tại.'],
    ['q'=>'Tôi có thể đánh giá khách sạn sau khi lưu trú không?',
     'a'=>'Có. Sau khi hoàn tất lưu trú, bạn vào "Đặt chỗ của tôi", chọn đơn đã hoàn thành và bấm "Đánh giá". Đánh giá của bạn giúp cộng đồng có lựa chọn tốt hơn.'],
];

$categories = [
    ['icon'=>'fa-hotel',        'color'=>'#0194f3', 'bg'=>'#e6f3fe', 'title'=>'Đặt phòng khách sạn'],
    ['icon'=>'fa-credit-card',  'color'=>'#16a34a', 'bg'=>'#f0fdf4', 'title'=>'Thanh toán'],
    ['icon'=>'fa-ban',          'color'=>'#dc2626', 'bg'=>'#fef2f2', 'title'=>'Hủy đặt phòng'],
    ['icon'=>'fa-rotate-left',  'color'=>'#d97706', 'bg'=>'#fff7ed', 'title'=>'Hoàn tiền'],
    ['icon'=>'fa-user-pen',     'color'=>'#9333ea', 'bg'=>'#fdf4ff', 'title'=>'Tài khoản'],
    ['icon'=>'fa-ticket',       'color'=>'#ea580c', 'bg'=>'#fff7ed', 'title'=>'Ưu đãi & Mã giảm giá'],
];
?>

<div class="simple-page">

    <!-- Hero -->
    <div class="page-hero page-hero--support">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Chúng tôi có thể giúp gì cho bạn?</h1>
                <div class="support-search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="faqSearch" placeholder="Tìm kiếm vấn đề bạn cần hỗ trợ..."
                           oninput="filterFaq(this.value)">
                </div>
            </div>
        </div>
    </div>

    <div class="page-container">

        <!-- Danh mục hỗ trợ -->
        <section class="support-section">
            <h2 class="support-section-title">Chủ đề hỗ trợ</h2>
            <div class="support-category-grid">
                <?php foreach ($categories as $cat): ?>
                <a href="#faq-section" class="support-category-card" onclick="filterFaq('<?= $cat['title'] ?>')">
                    <div class="scc-icon" style="background:<?= $cat['bg'] ?>;color:<?= $cat['color'] ?>">
                        <i class="fa-solid <?= $cat['icon'] ?>"></i>
                    </div>
                    <span><?= $cat['title'] ?></span>
                    <i class="fa-solid fa-chevron-right fa-xs" style="color:#94a3b8;margin-left:auto"></i>
                </a>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- FAQ -->
        <section class="support-section" id="faq-section">
            <h2 class="support-section-title">Câu hỏi thường gặp</h2>
            <div class="faq-list" id="faqList">
                <?php foreach ($faqs as $i => $faq): ?>
                <div class="faq-item" data-q="<?= htmlspecialchars(mb_strtolower($faq['q'])) ?>">
                    <button class="faq-question" onclick="toggleFaq(this)" type="button">
                        <span><?= htmlspecialchars($faq['q']) ?></span>
                        <i class="fa-solid fa-chevron-down faq-icon"></i>
                    </button>
                    <div class="faq-answer">
                        <p><?= htmlspecialchars($faq['a']) ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="faq-empty" id="faqEmpty" style="display:none">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <p>Không tìm thấy câu hỏi phù hợp. Vui lòng liên hệ hỗ trợ trực tiếp.</p>
                </div>
            </div>
        </section>

        <!-- Liên hệ -->
        <section class="support-section">
            <h2 class="support-section-title">Liên hệ hỗ trợ</h2>
            <div class="support-contact-grid">
                <div class="support-contact-card">
                    <div class="scc-icon" style="background:#e6f3fe;color:#0194f3;width:52px;height:52px;font-size:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin-bottom:12px">
                        <i class="fa-solid fa-phone"></i>
                    </div>
                    <h3>Hotline</h3>
                    <p class="scc-value">1900 1234</p>
                    <p class="scc-note">Miễn phí · 24/7</p>
                </div>
                <div class="support-contact-card">
                    <div class="scc-icon" style="background:#f0fdf4;color:#16a34a;width:52px;height:52px;font-size:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin-bottom:12px">
                        <i class="fa-solid fa-envelope"></i>
                    </div>
                    <h3>Email</h3>
                    <p class="scc-value">support@bookingone.vn</p>
                    <p class="scc-note">Phản hồi trong 2 giờ</p>
                </div>
                <div class="support-contact-card">
                    <div class="scc-icon" style="background:#fdf4ff;color:#9333ea;width:52px;height:52px;font-size:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin-bottom:12px">
                        <i class="fa-brands fa-facebook-messenger"></i>
                    </div>
                    <h3>Chat trực tuyến</h3>
                    <p class="scc-value">Facebook Messenger</p>
                    <p class="scc-note">Thứ 2 – CN · 8:00–22:00</p>
                </div>
            </div>
            <div style="text-align:center;margin-top:24px">
                <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu hỗ trợ
                </a>
            </div>
        </section>

    </div>
</div>

<script>
function toggleFaq(btn) {
    var item = btn.closest('.faq-item');
    var answer = item.querySelector('.faq-answer');
    var icon = btn.querySelector('.faq-icon');
    var isOpen = item.classList.contains('open');
    // Đóng tất cả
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
function filterFaq(q) {
    var kw = q.toLowerCase().trim();
    var items = document.querySelectorAll('.faq-item');
    var found = 0;
    items.forEach(function(item) {
        var text = (item.dataset.q || '') + ' ' + item.textContent.toLowerCase();
        var show = !kw || text.includes(kw);
        item.style.display = show ? '' : 'none';
        if (show) found++;
    });
    var empty = document.getElementById('faqEmpty');
    if (empty) empty.style.display = found === 0 ? 'flex' : 'none';
}
</script>

<?php include 'includes/footer.php'; ?>
