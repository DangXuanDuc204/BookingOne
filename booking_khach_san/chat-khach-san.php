<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db      = (new Database())->getConnection();
$uid     = currentUserId();
$bid     = (int)($_GET['booking_id'] ?? 0);
$hotelId = (int)($_GET['hotel_id'] ?? 0);

$dp    = null;
$hotel = null;

// 1. Nếu có booking_id: xác thực chặt quyền sở hữu thuộc currentUserId()
if ($bid > 0) {
    $stmtBk = $db->prepare("
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Nguoi_Dung, dp.Ma_Khach_San,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.Trang_Thai_Dat_Phong
        FROM DATPHONG dp
        WHERE dp.Ma_Dat_Phong = :id
        LIMIT 1
    ");
    $stmtBk->execute([':id' => $bid]);
    $bkRow = $stmtBk->fetch(PDO::FETCH_ASSOC);

    if (!$bkRow) {
        header('Location: ' . BASE_URL . 'tin-nhan.php');
        exit;
    }
    if ((int)$bkRow['Ma_Nguoi_Dung'] !== $uid) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'chat_booking_idor_blocked', 'warning', $uid, currentUserRole(), 'Blocked cross-user access to chat-khach-san.php?booking_id=' . $bid);
        }
        renderBookingOne403Page('Bạn không có quyền truy cập cuộc trò chuyện của đơn đặt phòng này.', BASE_URL . 'tin-nhan.php', 'Quay lại Trung tâm tin nhắn');
    }
    $dp      = $bkRow;
    $hotelId = (int)$bkRow['Ma_Khach_San'];
}

if ($hotelId <= 0) {
    header('Location: ' . BASE_URL . 'tin-nhan.php');
    exit;
}

// 2. Lấy thông tin khách sạn
$stmtKs = $db->prepare("
    SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
    FROM KHACHSAN k
    WHERE k.Ma_Khach_San = :hid
    LIMIT 1
");
$stmtKs->execute([':hid' => $hotelId]);
$hotel = $stmtKs->fetch(PDO::FETCH_ASSOC);

if (!$hotel) {
    header('Location: ' . BASE_URL . 'tin-nhan.php');
    exit;
}

// Lấy danh sách đơn của user tại khách sạn này (nếu có) để hiển thị ngữ cảnh / chọn đính kèm
$stmtUserBookings = $db->prepare("
    SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ngay_Nhan_Phong, Ngay_Tra_Phong, Trang_Thai_Dat_Phong
    FROM DATPHONG
    WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid
    ORDER BY Ngay_Tao DESC, Ma_Dat_Phong DESC
    LIMIT 20
");
$stmtUserBookings->execute([':uid' => $uid, ':hid' => $hotelId]);
$userHotelBookings = $stmtUserBookings->fetchAll(PDO::FETCH_ASSOC);

if ($dp === null && !empty($userHotelBookings)) {
    $dp  = $userHotelBookings[0];
    $bid = (int)$dp['Ma_Dat_Phong'];
}

// Nếu khách sạn ẩn/không active và khách không có đơn lẫn chưa từng nhắn tin -> chặn truy cập
$hasExistingMessages = false;
try {
    $stmtCnt = $db->prepare('SELECT COUNT(*) FROM TINNHAN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid');
    $stmtCnt->execute([':uid' => $uid, ':hid' => $hotelId]);
    $hasExistingMessages = ((int)$stmtCnt->fetchColumn() > 0);
} catch (Throwable $e) {
    $hasExistingMessages = false;
}

$isPublicActiveHotel = ((string)$hotel['Trang_Thai'] === 'active' && (int)$hotel['An_Danh_Muc_Chinh'] === 0);
if (!$isPublicActiveHotel && empty($userHotelBookings) && !$hasExistingMessages) {
    renderBookingOne403Page('Khách sạn này hiện không mở kênh trao đổi công khai.', BASE_URL . 'tin-nhan.php', 'Quay lại Trung tâm tin nhắn');
}

// 3. Đánh dấu đã đọc các phản hồi từ khách sạn / vận hành / quản trị trong luồng này
try {
    $stmtRead = $db->prepare("
        UPDATE TINNHAN_KHACHSAN
        SET Da_Doc = 1
        WHERE Ma_Nguoi_Dung = :uid
          AND Ma_Khach_San = :hid
          AND Vai_Tro_Gui <> 'customer'
          AND Da_Doc = 0
    ");
    $stmtRead->execute([':uid' => $uid, ':hid' => $hotelId]);
} catch (Throwable $e) {
    error_log('[BookingOne][chat-khach-san] Mark read failed: ' . $e->getMessage());
}

// 4. Đọc toàn bộ lịch sử tin nhắn thực từ TINNHAN_KHACHSAN
$messages = [];
try {
    $stmtMsgs = $db->prepare("
        SELECT tn.Ma_Tin_Nhan, tn.Ma_Dat_Phong, tn.Vai_Tro_Gui, tn.Ma_Nguoi_Gui,
               tn.Noi_Dung, tn.Da_Doc, tn.Ngay_Gui,
               nd.Ho_Ten AS Ten_Nguoi_Gui,
               dp_ref.Ma_Don_Dat_Phong AS Ma_Don_Ref
        FROM TINNHAN_KHACHSAN tn
        LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = tn.Ma_Nguoi_Gui
        LEFT JOIN DATPHONG dp_ref ON dp_ref.Ma_Dat_Phong = tn.Ma_Dat_Phong
        WHERE tn.Ma_Nguoi_Dung = :uid
          AND tn.Ma_Khach_San = :hid
        ORDER BY tn.Ngay_Gui ASC, tn.Ma_Tin_Nhan ASC
        LIMIT 200
    ");
    $stmtMsgs->execute([':uid' => $uid, ':hid' => $hotelId]);
    $messages = $stmtMsgs->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[BookingOne][chat-khach-san] Load messages failed: ' . $e->getMessage());
    $messages = [];
}

// Flash thông báo từ gui-tin-nhan.php
$flashOk  = '';
$flashErr = '';
if (!empty($_SESSION['chat_flash_ok']) && is_string($_SESSION['chat_flash_ok'])) {
    $flashOk = $_SESSION['chat_flash_ok'];
    unset($_SESSION['chat_flash_ok']);
}
if (!empty($_SESSION['chat_flash_err']) && is_string($_SESSION['chat_flash_err'])) {
    $flashErr = $_SESSION['chat_flash_err'];
    unset($_SESSION['chat_flash_err']);
}

$quickQuestions = [
    'Giờ nhận phòng và trả phòng tiêu chuẩn là mấy giờ?',
    'Khách sạn có bãi đỗ xe cho khách lưu trú không?',
    'Tôi muốn gửi yêu cầu phòng yên tĩnh / tầng cao.',
    'Khách sạn có hỗ trợ nhận phòng sớm hoặc gửi hành lý không?',
    'Tôi cần hỗ trợ xuất hóa đơn VAT cho đặt phòng.',
];

function boChatRoleBadge(string $role): array
{
    switch ($role) {
        case 'hotel_admin':
            return ['label' => 'Quản lý khách sạn', 'bg' => '#e0f2fe', 'color' => '#0369a1'];
        case 'operator':
            return ['label' => 'Vận hành BookingOne', 'bg' => '#fef3c7', 'color' => '#b45309'];
        case 'admin':
            return ['label' => 'Quản trị BookingOne', 'bg' => '#ede9fe', 'color' => '#6d28d9'];
        default:
            return ['label' => 'Khách sạn', 'bg' => '#f1f5f9', 'color' => '#334155'];
    }
}

$pageTitle = 'Tin nhắn – ' . $hotel['Ten_Khach_San'] . ' – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="chat-panel">
        <!-- Header chat -->
        <div class="chat-header">
            <a href="<?= BASE_URL ?>tin-nhan.php" class="chat-back" title="Quay lại danh sách"><i class="fa-solid fa-arrow-left"></i></a>
            <img src="<?= e(imageUrlKhachSan($hotel['Anh_KS'], $hotel['Ten_Khach_San'], '')) ?>"
                 alt="<?= e($hotel['Ten_Khach_San']) ?>" class="chat-hotel-img">
            <div class="chat-hotel-info">
                <strong><?= e($hotel['Ten_Khach_San']) ?></strong>
                <?php if ($dp && !empty($dp['Ma_Don_Dat_Phong'])): ?>
                <span class="chat-booking-code">Đơn: <?= e($dp['Ma_Don_Dat_Phong']) ?></span>
                <?php endif; ?>
                <span style="font-size:11px;color:#64748b"><i class="fa-solid fa-shield-halved" style="color:#0194f3"></i> Kênh trao đổi chính thức được lưu lịch sử</span>
            </div>
            <?php if ($bid > 0): ?>
            <a href="<?= BASE_URL ?>ho-tro-don-dat-phong.php?id=<?= (int)$bid ?>" class="btn btn-outline-primary btn-sm" style="margin-left:auto">
                <i class="fa-solid fa-headset"></i> Hỗ trợ đơn
            </a>
            <?php endif; ?>
        </div>

        <?php if ($flashOk !== ''): ?>
        <div style="margin:10px 16px 0;padding:10px 14px;border-radius:10px;background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;font-size:13px">
            <i class="fa-solid fa-circle-check"></i> <?= e($flashOk) ?>
        </div>
        <?php endif; ?>
        <?php if ($flashErr !== ''): ?>
        <div style="margin:10px 16px 0;padding:10px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px">
            <i class="fa-solid fa-circle-exclamation"></i> <?= e($flashErr) ?>
        </div>
        <?php endif; ?>

        <!-- Khung tin nhắn thực từ DB -->
        <div class="chat-body" id="chatBody">
            <?php if (empty($messages)): ?>
            <div style="margin:auto;text-align:center;max-width:440px;padding:28px 18px;color:#64748b">
                <i class="fa-regular fa-comments" style="font-size:36px;color:#94a3b8;margin-bottom:10px;display:block"></i>
                <p style="font-weight:700;color:#0f172a;margin:0 0 6px">Chưa có tin nhắn nào với <?= e($hotel['Ten_Khach_San']) ?></p>
                <p style="font-size:13px;margin:0;line-height:1.6">Hãy nhập câu hỏi của bạn bên dưới. Tin nhắn sẽ được gửi trực tiếp tới quản lý khách sạn và đội ngũ hỗ trợ BookingOne; phản hồi sẽ hiển thị ngay tại đây.</p>
            </div>
            <?php else: ?>
                <?php foreach ($messages as $msg):
                    $isMine = ((string)$msg['Vai_Tro_Gui'] === 'customer');
                    $badge  = !$isMine ? boChatRoleBadge((string)$msg['Vai_Tro_Gui']) : null;
                    $sentAt = !empty($msg['Ngay_Gui']) ? date('H:i · d/m/Y', strtotime((string)$msg['Ngay_Gui'])) : '';
                ?>
                <div class="chat-message <?= $isMine ? 'me' : 'hotel' ?>">
                    <?php if (!$isMine): ?>
                    <div class="cm-avatar" title="<?= e($badge['label']) ?>">
                        <?= e(mb_strtoupper(mb_substr((string)$hotel['Ten_Khach_San'], 0, 1, 'UTF-8'), 'UTF-8')) ?>
                    </div>
                    <?php endif; ?>
                    <div class="cm-bubble">
                        <?php if (!$isMine && $badge): ?>
                        <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px;flex-wrap:wrap">
                            <span style="display:inline-block;padding:2px 8px;border-radius:12px;font-size:11px;font-weight:700;background:<?= e($badge['bg']) ?>;color:<?= e($badge['color']) ?>">
                                <?= e($badge['label']) ?>
                            </span>
                            <?php if (!empty($msg['Ten_Nguoi_Gui'])): ?>
                            <span style="font-size:11px;color:#64748b"><?= e($msg['Ten_Nguoi_Gui']) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <p style="white-space:pre-line;word-break:break-word"><?= e((string)$msg['Noi_Dung']) ?></p>
                        <span class="cm-time">
                            <?php if (!empty($msg['Ma_Don_Ref'])): ?>
                                #<?= e($msg['Ma_Don_Ref']) ?> ·
                            <?php endif; ?>
                            <?= e($sentAt) ?>
                            <?php if ($isMine): ?>
                                · <?= (int)$msg['Da_Doc'] === 1 ? 'Đã xem' : 'Đã gửi' ?>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Gợi ý câu hỏi nhanh (chỉ điền sẵn nội dung để khách gửi thật, không tự trả lời giả) -->
        <div class="quick-question-list" id="quickQuestions">
            <?php foreach ($quickQuestions as $q): ?>
            <button type="button" class="quick-q-btn"><?= e($q) ?></button>
            <?php endforeach; ?>
        </div>

        <!-- Ô nhập tin nhắn -->
        <form class="chat-input-bar" method="POST" action="<?= BASE_URL ?>gui-tin-nhan.php" id="chatForm">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="hotel_id" value="<?= (int)$hotelId ?>">
            <?php if (!empty($userHotelBookings)): ?>
            <select name="booking_id" aria-label="Đính kèm mã đặt phòng" style="height:44px;border:1.5px solid #e5e7eb;border-radius:12px;padding:0 10px;font-size:12px;color:#334155;background:#f8fafc;max-width:165px">
                <?php foreach ($userHotelBookings as $ub): ?>
                <option value="<?= (int)$ub['Ma_Dat_Phong'] ?>" <?= (int)$ub['Ma_Dat_Phong'] === $bid ? 'selected' : '' ?>>
                    <?= e($ub['Ma_Don_Dat_Phong']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <?php else: ?>
            <input type="hidden" name="booking_id" value="0">
            <?php endif; ?>
            <input type="text" name="message" id="chatInput" placeholder="Nhập tin nhắn gửi tới khách sạn..." maxlength="2000" autocomplete="off" required>
            <button type="submit" class="chat-send-btn" title="Gửi tin nhắn">
                <i class="fa-solid fa-paper-plane"></i>
            </button>
        </form>
    </div>

</main>
</div>
</div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
var chatBody = document.getElementById('chatBody');
if (chatBody) {
    chatBody.scrollTop = chatBody.scrollHeight;
}
function fillQuickQuestion(btn) {
    var input = document.getElementById('chatInput');
    if (input) {
        input.value = btn.textContent.trim();
        input.focus();
    }
}
document.querySelectorAll('.quick-q-btn').forEach(function(btn) {
    btn.addEventListener('click', function() { fillQuickQuestion(btn); });
});
</script>
<?php include 'includes/footer.php'; ?>
