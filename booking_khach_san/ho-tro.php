<?php
require_once __DIR__ . '/config/config.php';

$pageTitle = 'Trung tâm hỗ trợ – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';

$categories = [
    ['key'=>'booking', 'icon'=>'fa-hotel',       'color'=>'#0064D2', 'bg'=>'#eff6ff', 'title'=>'Đặt phòng khách sạn'],
    ['key'=>'payment', 'icon'=>'fa-credit-card', 'color'=>'#16a34a', 'bg'=>'#f0fdf4', 'title'=>'Thanh toán'],
    ['key'=>'cancel',  'icon'=>'fa-ban',         'color'=>'#dc2626', 'bg'=>'#fef2f2', 'title'=>'Hủy đặt phòng'],
    ['key'=>'refund',  'icon'=>'fa-rotate-left', 'color'=>'#d97706', 'bg'=>'#fff7ed', 'title'=>'Hoàn tiền'],
    ['key'=>'account', 'icon'=>'fa-user-pen',    'color'=>'#9333ea', 'bg'=>'#fdf4ff', 'title'=>'Tài khoản'],
    ['key'=>'coupon',  'icon'=>'fa-ticket',      'color'=>'#ea580c', 'bg'=>'#fff7ed', 'title'=>'Ưu đãi & Mã giảm giá'],
];

$faqs = [
    [
        'cat' => 'booking',
        'q'   => 'Làm sao để đặt phòng khách sạn?',
        'a'   => 'Bạn tìm kiếm khách sạn theo điểm đến và ngày lưu trú, chọn loại phòng và dịch vụ đi kèm phù hợp, điền thông tin liên hệ và xác nhận đặt phòng. Bạn sẽ nhận được mã đơn và email xác nhận ngay sau đó.',
    ],
    [
        'cat' => 'booking',
        'q'   => 'Khi nào tôi nhận được xác nhận đặt phòng?',
        'a'   => 'Xác nhận đặt phòng sẽ được gửi qua email ngay sau khi bạn hoàn tất đặt phòng. Nếu không nhận được trong 15 phút, hãy kiểm tra hộp thư spam hoặc mở mục "Đặt chỗ của tôi" để xem chi tiết.',
    ],
    [
        'cat' => 'booking',
        'q'   => 'Làm sao để gia hạn phòng hoặc đổi lịch lưu trú?',
        'a'   => 'Vào "Đặt chỗ của tôi", chọn đơn đặt phòng đang hoạt động và bấm "Gia hạn phòng" hoặc "Đổi ngày lưu trú". Hệ thống sẽ kiểm tra phòng trống thực tế và hiển thị chênh lệch giá minh bạch trước khi xác nhận.',
    ],
    [
        'cat' => 'payment',
        'q'   => 'Tôi có thể thanh toán tại khách sạn hoặc qua VNPAY không?',
        'a'   => 'Có. Tùy theo chính sách đặt cọc của từng khách sạn, bạn có thể chọn thanh toán tại nơi lưu trú (nếu không yêu cầu đặt cọc) hoặc đặt cọc / thanh toán 100% trực tuyến qua cổng VNPAY.',
    ],
    [
        'cat' => 'cancel',
        'q'   => 'Tôi có thể hủy đặt phòng không?',
        'a'   => 'Có. Bạn vào mục "Đặt chỗ của tôi", chọn đơn cần hủy và bấm "Hủy đặt phòng". Mức miễn phí hủy hay phí hủy muộn sẽ áp dụng đúng theo chính sách đã hiển thị tại thời điểm bạn đặt phòng.',
    ],
    [
        'cat' => 'refund',
        'q'   => 'Quy trình yêu cầu hoàn tiền mất bao lâu?',
        'a'   => 'Với các đơn đã thanh toán đủ điều kiện hoàn tiền sau khi hủy, bạn có thể gửi yêu cầu hoàn tiền ngay trong chi tiết đơn (hoặc mục "Hoàn tiền") kèm thông tin tài khoản nhận. Đội ngũ vận hành BookingOne sẽ đối soát và xử lý trong 3–7 ngày làm việc.',
    ],
    [
        'cat' => 'coupon',
        'q'   => 'Làm sao để xem và sử dụng mã giảm giá?',
        'a'   => 'Bạn có thể xem danh sách mã khả dụng trong mục "Mã giảm giá" của tài khoản, bấm sao chép mã và nhập vào ô "Mã khuyến mãi" tại bước xác nhận đặt phòng. Hệ thống sẽ tự động kiểm tra điều kiện đơn tối thiểu và áp dụng mức giảm.',
    ],
    [
        'cat' => 'account',
        'q'   => 'Tôi quên mật khẩu tài khoản thì làm gì?',
        'a'   => 'Bạn vào trang đăng nhập, bấm "Quên mật khẩu?" và nhập email đã đăng ký. Hệ thống sẽ gửi liên kết đặt lại mật khẩu an toàn có hiệu lực giới hạn thời gian qua email của bạn.',
    ],
    [
        'cat' => 'account',
        'q'   => 'Tôi có thể đánh giá khách sạn và tích điểm thưởng sau khi lưu trú không?',
        'a'   => 'Có. Sau khi hoàn tất lưu trú và thanh toán đầy đủ, bạn có thể đánh giá khách sạn trong "Đặt chỗ của tôi", đồng thời hệ thống tự động tích lũy điểm thưởng vào mục "Điểm thưởng" theo quy tắc 1 điểm / 10.000₫ thanh toán hoàn tất.',
    ],
];
?>

<style>
.support-category-card.is-active {
    border-color: var(--bo-primary, #0064D2);
    background: #eff6ff;
    color: var(--bo-primary, #0064D2);
    box-shadow: 0 4px 16px rgba(0,100,210,.16);
}
.faq-filter-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}
.faq-active-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 12px;
    border-radius: 20px;
    background: #e6f3fe;
    color: #0369a1;
    font-size: 13px;
    font-weight: 600;
}
.faq-reset-btn {
    background: none;
    border: none;
    color: #0369a1;
    font-weight: 700;
    cursor: pointer;
    padding: 0 2px;
    font-size: 13px;
}
.faq-reset-btn:hover { text-decoration: underline; }
</style>

<main id="mainContent" class="simple-page">

    <!-- Hero -->
    <div class="page-hero page-hero--support">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Chúng tôi có thể giúp gì cho bạn?</h1>
                <div class="support-search-box">
                    <label for="faqSearch" class="sr-only">Tìm kiếm câu hỏi hỗ trợ</label>
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="text" id="faqSearch" placeholder="Tìm kiếm vấn đề bạn cần hỗ trợ...">
                </div>
            </div>
        </div>
    </div>

    <div class="page-container">

        <!-- Danh mục hỗ trợ -->
        <section class="support-section">
            <h2 class="support-section-title">Chủ đề hỗ trợ</h2>
            <div class="support-category-grid" id="supportCategoryGrid">
                <?php foreach ($categories as $cat): ?>
                <a href="#faq-section"
                   class="support-category-card"
                   data-cat="<?= e($cat['key']) ?>"
                   data-title="<?= e($cat['title']) ?>">
                    <div class="scc-icon" style="background:<?= e($cat['bg']) ?>;color:<?= e($cat['color']) ?>">
                        <i class="fa-solid <?= e($cat['icon']) ?>"></i>
                    </div>
                    <span><?= e($cat['title']) ?></span>
                    <i class="fa-solid fa-chevron-right fa-xs" style="color:#94a3b8;margin-left:auto"></i>
                </a>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- FAQ -->
        <section class="support-section" id="faq-section" style="scroll-margin-top:90px">
            <div class="faq-filter-bar">
                <h2 class="support-section-title" style="margin:0">Câu hỏi thường gặp</h2>
                <div id="faqFilterIndicator" class="faq-active-chip" style="display:none">
                    <i class="fa-solid fa-filter"></i>
                    <span id="faqFilterLabel"></span>
                    <button type="button" class="faq-reset-btn" id="btnResetFaqFilter">Xem tất cả ×</button>
                </div>
            </div>
            <div class="faq-list" id="faqList">
                <?php foreach ($faqs as $i => $faq): ?>
                <div class="faq-item"
                     data-cat="<?= e($faq['cat']) ?>"
                     data-q="<?= e(mb_strtolower($faq['q'] . ' ' . $faq['a'], 'UTF-8')) ?>">
                    <button class="faq-question" type="button" aria-expanded="false">
                        <span><?= e($faq['q']) ?></span>
                        <i class="fa-solid fa-chevron-down faq-icon"></i>
                    </button>
                    <div class="faq-answer">
                        <p><?= e($faq['a']) ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="faq-empty" id="faqEmpty" style="display:none">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <p>Không tìm thấy câu hỏi phù hợp. Vui lòng gửi yêu cầu hỗ trợ trực tiếp bên dưới.</p>
                </div>
            </div>
        </section>

        <!-- Liên hệ -->
        <section class="support-section">
            <h2 class="support-section-title">Liên hệ hỗ trợ</h2>
            <div class="support-contact-grid">
                <div class="support-contact-card">
                    <div class="scc-icon" style="background:#eff6ff;color:#0064D2;width:52px;height:52px;font-size:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px">
                        <i class="fa-solid fa-phone"></i>
                    </div>
                    <h3>Hotline</h3>
                    <p class="scc-value">1900 1234</p>
                    <p class="scc-note">Miễn phí · 24/7</p>
                </div>
                <div class="support-contact-card">
                    <div class="scc-icon" style="background:#f0fdf4;color:#16a34a;width:52px;height:52px;font-size:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px">
                        <i class="fa-solid fa-envelope"></i>
                    </div>
                    <h3>Email</h3>
                    <p class="scc-value">support@bookingone.vn</p>
                    <p class="scc-note">Phản hồi trong 2 giờ</p>
                </div>
                <div class="support-contact-card">
                    <div class="scc-icon" style="background:#fdf4ff;color:#9333ea;width:52px;height:52px;font-size:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px">
                        <i class="fa-solid fa-comments"></i>
                    </div>
                    <h3>Nhắn tin khách sạn</h3>
                    <p class="scc-value">Trung tâm tin nhắn</p>
                    <p class="scc-note">Trao đổi trực tiếp trên BookingOne</p>
                </div>
            </div>
            <div style="text-align:center;margin-top:24px;display:flex;justify-content:center;gap:12px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu hỗ trợ
                </a>
                <a href="<?= BASE_URL ?>tin-nhan.php" class="btn btn-outline-primary btn-lg">
                    <i class="fa-solid fa-comments"></i> Mở trung tâm tin nhắn
                </a>
            </div>
        </section>

    </div>
</main>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
var activeFaqCat = '';

function normalizeVi(str) {
    return (str || '').toLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/đ/g, 'd').trim();
}

function closeAllFaqs() {
    document.querySelectorAll('.faq-item.open').forEach(function(el) {
        el.classList.remove('open');
        var ans = el.querySelector('.faq-answer');
        var ico = el.querySelector('.faq-icon');
        var btn = el.querySelector('.faq-question');
        if (ans) ans.style.maxHeight = '0';
        if (ico) ico.style.transform = '';
        if (btn) btn.setAttribute('aria-expanded', 'false');
    });
}

function openFaqItem(item) {
    if (!item) return;
    closeAllFaqs();
    var answer = item.querySelector('.faq-answer');
    var icon   = item.querySelector('.faq-icon');
    var btn    = item.querySelector('.faq-question');
    item.classList.add('open');
    if (answer) answer.style.maxHeight = answer.scrollHeight + 'px';
    if (icon)   icon.style.transform = 'rotate(180deg)';
    if (btn)    btn.setAttribute('aria-expanded', 'true');
}

function toggleFaq(btn) {
    var item = btn.closest('.faq-item');
    if (!item) return;
    var isOpen = item.classList.contains('open');
    closeAllFaqs();
    if (!isOpen) {
        openFaqItem(item);
    }
}

function selectFaqCategory(catKey, el, ev) {
    if (ev) ev.preventDefault();
    var searchBox = document.getElementById('faqSearch');
    if (searchBox) searchBox.value = '';

    if (activeFaqCat === catKey) {
        resetFaqFilter();
        return;
    }

    activeFaqCat = catKey;
    document.querySelectorAll('.support-category-card').forEach(function(card) {
        card.classList.toggle('is-active', card.dataset.cat === catKey);
    });

    var items = document.querySelectorAll('.faq-item');
    var firstMatch = null;
    var found = 0;
    items.forEach(function(item) {
        var show = (item.dataset.cat === catKey);
        item.style.display = show ? '' : 'none';
        if (show) {
            found++;
            if (!firstMatch) firstMatch = item;
        }
    });

    var indicator = document.getElementById('faqFilterIndicator');
    var label     = document.getElementById('faqFilterLabel');
    if (indicator && label) {
        label.textContent = 'Chủ đề: ' + (el && el.dataset.title ? el.dataset.title : catKey);
        indicator.style.display = 'inline-flex';
    }

    var empty = document.getElementById('faqEmpty');
    if (empty) empty.style.display = found === 0 ? 'flex' : 'none';

    if (firstMatch) {
        openFaqItem(firstMatch);
    } else {
        closeAllFaqs();
    }

    var faqSec = document.getElementById('faq-section');
    if (faqSec && typeof faqSec.scrollIntoView === 'function') {
        faqSec.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

function resetFaqFilter() {
    activeFaqCat = '';
    document.querySelectorAll('.support-category-card').forEach(function(card) {
        card.classList.remove('is-active');
    });
    var searchBox = document.getElementById('faqSearch');
    if (searchBox) searchBox.value = '';
    var indicator = document.getElementById('faqFilterIndicator');
    if (indicator) indicator.style.display = 'none';
    document.querySelectorAll('.faq-item').forEach(function(item) {
        item.style.display = '';
    });
    var empty = document.getElementById('faqEmpty');
    if (empty) empty.style.display = 'none';
    closeAllFaqs();
}

function filterFaqByQuery(q) {
    activeFaqCat = '';
    document.querySelectorAll('.support-category-card').forEach(function(card) {
        card.classList.remove('is-active');
    });
    var indicator = document.getElementById('faqFilterIndicator');
    if (indicator) indicator.style.display = 'none';

    var kw = normalizeVi(q);
    var items = document.querySelectorAll('.faq-item');
    var found = 0;
    var firstMatch = null;
    items.forEach(function(item) {
        var text = normalizeVi((item.dataset.q || '') + ' ' + item.textContent);
        var show = !kw || text.indexOf(kw) !== -1;
        item.style.display = show ? '' : 'none';
        if (show) {
            found++;
            if (!firstMatch) firstMatch = item;
        }
    });
    var empty = document.getElementById('faqEmpty');
    if (empty) empty.style.display = found === 0 ? 'flex' : 'none';

    if (kw && firstMatch) {
        openFaqItem(firstMatch);
    } else if (!kw) {
        closeAllFaqs();
    }
}
(function() {
    var searchInp = document.getElementById('faqSearch');
    if (searchInp) searchInp.addEventListener('input', function() { filterFaqByQuery(searchInp.value); });
    document.querySelectorAll('.support-category-card[data-cat]').forEach(function(card) {
        card.addEventListener('click', function(ev) { selectFaqCategory(card.dataset.cat || '', card, ev); });
    });
    var resetBtn = document.getElementById('btnResetFaqFilter');
    if (resetBtn) resetBtn.addEventListener('click', resetFaqFilter);
    document.querySelectorAll('.faq-question').forEach(function(btn) {
        btn.addEventListener('click', function() { toggleFaq(btn); });
    });
})();
</script>

<?php include 'includes/footer.php'; ?>
