<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

$isSupportLoggedIn = function_exists('isLoggedIn') && isLoggedIn();
$supportUserId     = $isSupportLoggedIn ? (int)currentUserId() : 0;
$mySupportTickets  = [];

$hasSupportCatCol = false;
$hasSupportPriCol = false;
if ($isSupportLoggedIn && $supportUserId > 0) {
    try {
        $dbSupport = (new Database())->getConnection();
        $lhCols = [];
        try {
            foreach ($dbSupport->query('SHOW COLUMNS FROM LIEN_HE_HOTRO')->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                $lhCols[strtolower((string)$cRow['Field'])] = true;
            }
        } catch (Throwable $ce) {
            $lhCols = [];
        }
        $hasSupportCatCol = isset($lhCols['phan_loai']);
        $hasSupportPriCol = isset($lhCols['muc_do_uu_tien']);
        $extraSelect = '';
        if ($hasSupportCatCol) $extraSelect .= ', Phan_Loai';
        if ($hasSupportPriCol) $extraSelect .= ', Muc_Do_Uu_Tien';

        $stMyTickets = $dbSupport->prepare("
            SELECT Ma_Ticket, Chu_De, Noi_Dung, Trang_Thai, Phan_Hoi_Nhan_Vien, Ngay_Tao, Ngay_Cap_Nhat{$extraSelect}
            FROM   LIEN_HE_HOTRO
            WHERE  Ma_Nguoi_Dung = :uid
            ORDER  BY Ngay_Tao DESC, Ma_Lien_He DESC
            LIMIT  50
        ");
        $stMyTickets->execute([':uid' => $supportUserId]);
        $mySupportTickets = $stMyTickets->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $mySupportTickets = [];
    }
}

if (!function_exists('boSupportTicketCategoryLabel')) {
    function boSupportTicketCategoryLabel(?string $cat, string $ticketCode = ''): string
    {
        $norm = strtolower(trim((string)$cat));
        if ($ticketCode !== '' && str_starts_with(strtoupper(trim($ticketCode)), 'PRV-')
            && in_array($norm, ['', 'chung', 'general', 'khac', 'other'], true)) {
            return 'Dữ liệu cá nhân (PDPL)';
        }
        return match ($norm) {
            'chung', 'general'                       => 'Chung / Hỗ trợ',
            'dat_phong', 'booking'                   => 'Đặt phòng',
            'thanh_toan', 'payment'                  => 'Thanh toán',
            'hoan_tien', 'doi_ngay_huy', 'refund'    => 'Hoàn tiền / Hủy phòng',
            'hoa_don', 'invoice'                     => 'Hóa đơn & Chứng từ',
            'du_lieu_ca_nhan', 'pdpl_privacy', 'pdpl' => 'Dữ liệu cá nhân (PDPL)',
            'ky_thuat', 'technical'                  => 'Kỹ thuật',
            'khieu_nai', 'complaint'                 => 'Khiếu nại',
            'doi_tac', 'partner'                     => 'Đối tác khách sạn',
            'khac', 'other'                          => 'Khác',
            ''                                       => '',
            default                                  => trim((string)$cat),
        };
    }
}

if (!function_exists('boSupportTicketPriorityMeta')) {
    function boSupportTicketPriorityMeta(?string $pri): ?array
    {
        return match (strtolower(trim((string)$pri))) {
            'khan_cap', 'urgent' => ['label' => 'Khẩn cấp', 'bg' => '#FEF2F2', 'color' => '#B91C1C', 'border' => '#FECACA'],
            'cao', 'high'        => ['label' => 'Ưu tiên cao', 'bg' => '#FFF7ED', 'color' => '#C2410C', 'border' => '#FED7AA'],
            'trung_binh', 'normal' => ['label' => 'Bình thường', 'bg' => '#F8FAFC', 'color' => '#475569', 'border' => '#CBD5E1'],
            'thap', 'low'        => ['label' => 'Thấp', 'bg' => '#F1F5F9', 'color' => '#64748B', 'border' => '#CBD5E1'],
            default              => null,
        };
    }
}

if (!function_exists('boSupportTicketStatusMeta')) {
    function boSupportTicketStatusMeta(string $status): array
    {
        return match ($status) {
            'dang_xu_ly'  => ['label' => 'Đang xử lý',    'bg' => '#FFFBEB', 'color' => '#B45309', 'border' => '#FDE68A'],
            'da_phan_hoi' => ['label' => 'Đã phản hồi',   'bg' => '#F0FDF4', 'color' => '#15803D', 'border' => '#BBF7D0'],
            'dong'        => ['label' => 'Đã đóng',       'bg' => '#F1F5F9', 'color' => '#475569', 'border' => '#CBD5E1'],
            default       => ['label' => 'Mới tiếp nhận', 'bg' => '#EFF6FF', 'color' => '#0064D2', 'border' => '#BFDBFE'],
        };
    }
}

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
.bo-support-tickets-card {
    background: #FFFFFF;
    border: 1px solid #E2E8F0;
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}
.bo-support-tickets-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}
.bo-support-table-wrap {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
.bo-support-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13.5px;
    min-width: 640px;
}
.bo-support-table th {
    text-align: left;
    padding: 10px 12px;
    background: #F8FAFC;
    color: #475569;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .03em;
    border-bottom: 1px solid #E2E8F0;
    white-space: nowrap;
}
.bo-support-table td {
    padding: 12px;
    border-bottom: 1px solid #F1F5F9;
    color: #0F172A;
    vertical-align: top;
    line-height: 1.5;
}
.bo-support-table tr:last-child td { border-bottom: none; }
.bo-ticket-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-weight: 700;
    color: #0064D2;
    white-space: nowrap;
}
.bo-ticket-badge {
    display: inline-flex;
    align-items: center;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
    border: 1px solid transparent;
}
.bo-ticket-reply {
    font-size: 12.8px;
    color: #334155;
    background: #F8FAFC;
    border: 1px solid #E2E8F0;
    border-radius: 8px;
    padding: 8px 10px;
    white-space: pre-line;
}
.bo-ticket-pending {
    font-size: 12.5px;
    color: #475569;
}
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
                    <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Gửi yêu cầu hỗ trợ
                </a>
                <a href="<?= BASE_URL ?>tin-nhan.php" class="btn btn-outline-primary btn-lg">
                    <i class="fa-solid fa-comments" aria-hidden="true"></i> Mở trung tâm tin nhắn
                </a>
                <?php if ($isSupportLoggedIn): ?>
                <a href="<?= BASE_URL ?>ho-so.php#privacyRightsCard" class="btn btn-outline-primary btn-lg">
                    <i class="fa-solid fa-user-shield" aria-hidden="true"></i> Quyền dữ liệu cá nhân
                </a>
                <?php endif; ?>
            </div>
        </section>

        <!-- [BC177 W2-SUP-01] Yêu cầu hỗ trợ của bạn (LIEN_HE_HOTRO của tài khoản đăng nhập) -->
        <?php if ($isSupportLoggedIn): ?>
        <section class="support-section" id="my-support-tickets" style="scroll-margin-top:90px">
            <div class="bo-support-tickets-card">
                <div class="bo-support-tickets-head">
                    <div>
                        <h2 class="support-section-title" style="margin:0">Yêu cầu hỗ trợ của bạn</h2>
                        <p style="margin:4px 0 0;font-size:13px;color:#475569">
                            Theo dõi trạng thái xử lý và phản hồi từ đội ngũ BookingOne (bao gồm cả yêu cầu hỗ trợ &amp; bảo vệ dữ liệu cá nhân).
                        </p>
                    </div>
                    <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary" style="font-size:13px;padding:8px 14px;background:#0064D2;border-color:#0064D2;color:#FFFFFF">
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> Tạo yêu cầu mới
                    </a>
                </div>

                <?php if (!empty($mySupportTickets)): ?>
                <div class="bo-support-table-wrap">
                    <table class="bo-support-table">
                        <thead>
                            <tr>
                                <th>Mã ticket</th>
                                <th>Chủ đề &amp; Nội dung</th>
                                <th>Trạng thái</th>
                                <th>Thời gian</th>
                                <th>Phản hồi từ BookingOne</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($mySupportTickets as $tk):
                                $tkMeta    = boSupportTicketStatusMeta((string)($tk['Trang_Thai'] ?? 'moi'));
                                $tkCreated = !empty($tk['Ngay_Tao']) ? date('d/m/Y H:i', strtotime((string)$tk['Ngay_Tao'])) : '—';
                                $tkUpdated = !empty($tk['Ngay_Cap_Nhat']) ? date('d/m/Y H:i', strtotime((string)$tk['Ngay_Cap_Nhat'])) : '';
                                $tkReply   = trim((string)($tk['Phan_Hoi_Nhan_Vien'] ?? ''));
                                $tkBody    = trim((string)($tk['Noi_Dung'] ?? ''));
                                $tkIsLong  = (mb_strlen($tkBody, 'UTF-8') > 140);
                                $tkCatLbl  = $hasSupportCatCol ? boSupportTicketCategoryLabel($tk['Phan_Loai'] ?? null, (string)($tk['Ma_Ticket'] ?? '')) : '';
                                $tkPriMeta = $hasSupportPriCol ? boSupportTicketPriorityMeta($tk['Muc_Do_Uu_Tien'] ?? null) : null;
                            ?>
                            <tr>
                                <td><span class="bo-ticket-code"><?= e((string)$tk['Ma_Ticket']) ?></span></td>
                                <td>
                                    <strong><?= e((string)$tk['Chu_De']) ?></strong>
                                    <?php if ($tkCatLbl !== '' || $tkPriMeta !== null): ?>
                                    <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:4px">
                                        <?php if ($tkCatLbl !== ''): ?>
                                        <span style="display:inline-block;padding:1px 7px;border-radius:999px;font-size:11px;font-weight:700;background:#EFF6FF;color:#1D4ED8;border:1px solid #BFDBFE">
                                            <?= e($tkCatLbl) ?>
                                        </span>
                                        <?php endif; ?>
                                        <?php if ($tkPriMeta !== null): ?>
                                        <span style="display:inline-block;padding:1px 7px;border-radius:999px;font-size:11px;font-weight:700;background:<?= e($tkPriMeta['bg']) ?>;color:<?= e($tkPriMeta['color']) ?>;border:1px solid <?= e($tkPriMeta['border']) ?>">
                                            <?= e($tkPriMeta['label']) ?>
                                        </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($tkBody !== ''): ?>
                                        <?php if ($tkIsLong): ?>
                                        <div style="font-size:12px;color:#475569;margin-top:4px"><?= e(mb_strimwidth($tkBody, 0, 140, '…', 'UTF-8')) ?></div>
                                        <details style="margin-top:4px;font-size:12px">
                                            <summary style="cursor:pointer;color:#0064D2;font-weight:600">Xem toàn bộ nội dung</summary>
                                            <div style="margin-top:5px;padding:8px 10px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:6px;color:#1E293B;white-space:pre-line;line-height:1.5"><?= e($tkBody) ?></div>
                                        </details>
                                        <?php else: ?>
                                        <div style="font-size:12px;color:#475569;margin-top:4px;white-space:pre-line"><?= e($tkBody) ?></div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="bo-ticket-badge" style="background:<?= e($tkMeta['bg']) ?>;color:<?= e($tkMeta['color']) ?>;border-color:<?= e($tkMeta['border']) ?>">
                                        <?= e($tkMeta['label']) ?>
                                    </span>
                                </td>
                                <td style="white-space:nowrap;color:#475569;font-size:12.5px">
                                    <div>Gửi: <?= e($tkCreated) ?></div>
                                    <?php if ($tkUpdated !== '' && $tkUpdated !== $tkCreated): ?>
                                    <div style="color:#64748B;font-size:11.5px;margin-top:2px">Cập nhật: <?= e($tkUpdated) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($tkReply !== ''): ?>
                                    <div class="bo-ticket-reply" style="white-space:pre-line"><?= e($tkReply) ?></div>
                                    <?php if ($tkUpdated !== ''): ?>
                                    <div style="font-size:11px;color:#64748B;margin-top:4px">Thời điểm phản hồi/cập nhật: <?= e($tkUpdated) ?></div>
                                    <?php endif; ?>
                                    <?php else: ?>
                                    <span class="bo-ticket-pending">Đang chờ nhân viên hỗ trợ phản hồi</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div style="text-align:center;padding:24px 16px;background:#F8FAFC;border:1px dashed #CBD5E1;border-radius:10px">
                    <p style="margin:0 0 12px;font-size:14px;color:#475569">
                        Bạn chưa có yêu cầu hỗ trợ nào được ghi nhận trên hệ thống.
                    </p>
                    <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-primary" style="background:#0064D2;border-color:#0064D2;color:#FFFFFF;font-size:13.5px">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Gửi yêu cầu hỗ trợ đầu tiên
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php else: ?>
        <section class="support-section" id="my-support-tickets">
            <div class="bo-support-tickets-card" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;background:#F8FAFC">
                <div style="font-size:13.5px;color:#334155">
                    <i class="fa-solid fa-ticket" style="color:#0064D2;margin-right:6px" aria-hidden="true"></i>
                    <strong>Theo dõi yêu cầu hỗ trợ của bạn:</strong> Đăng nhập để xem danh sách mã ticket đã gửi và phản hồi từ BookingOne.
                </div>
                <a href="<?= BASE_URL ?>dang-nhap.php?redirect=<?= urlencode('ho-tro.php#my-support-tickets') ?>" class="btn btn-outline-primary" style="border-color:#0064D2;color:#0064D2;background:#FFFFFF;font-size:13px;padding:7px 14px;min-height:44px;display:inline-flex;align-items:center;justify-content:center">
                    Đăng nhập để xem
                </a>
            </div>
        </section>
        <?php endif; ?>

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
