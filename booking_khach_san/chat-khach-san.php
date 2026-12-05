<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$bid = (int)($_GET['booking_id'] ?? 0);

if ($bid <= 0) { header('Location: ' . BASE_URL . 'tin-nhan.php'); exit; }

$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, k.Ma_Khach_San AS KS_Id,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid LIMIT 1
");
$stmt->execute([':id'=>$bid,':uid'=>$uid]);
$dp = $stmt->fetch();

if (!$dp) { header('Location: ' . BASE_URL . 'tin-nhan.php'); exit; }

// Tin nhắn demo từ session
if (!isset($_SESSION['chat_demo'])) $_SESSION['chat_demo'] = [];
if (!isset($_SESSION['chat_demo'][$bid])) {
    $_SESSION['chat_demo'][$bid] = [
        ['from'=>'hotel','text'=>'Xin chào! Khách sạn ' . $dp['Ten_Khach_San'] . ' có thể hỗ trợ gì cho bạn?','time'=>date('H:i')],
    ];
}
$messages = $_SESSION['chat_demo'][$bid];

$quickQuestions = [
    'Giờ nhận phòng là mấy giờ?',
    'Khách sạn có bãi đỗ xe không?',
    'Tôi muốn yêu cầu phòng yên tĩnh',
    'Tôi muốn gia hạn phòng',
    'Khách sạn có hồ bơi không?',
];

$pageTitle = 'Chat – ' . e($dp['Ten_Khach_San']) . ' – ' . SITE_NAME;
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
            <a href="<?= BASE_URL ?>tin-nhan.php" class="chat-back"><i class="fa-solid fa-arrow-left"></i></a>
            <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], '') ?>"
                 alt="<?= e($dp['Ten_Khach_San']) ?>" class="chat-hotel-img">
            <div class="chat-hotel-info">
                <strong><?= e($dp['Ten_Khach_San']) ?></strong>
                <span class="chat-booking-code"><?= e($dp['Ma_Don_Dat_Phong']) ?></span>
                <span class="chat-online"><i class="fa-solid fa-circle" style="font-size:8px;color:#16a34a"></i> Trực tuyến</span>
            </div>
            <a href="<?= BASE_URL ?>ho-tro-don-dat-phong.php?id=<?= $bid ?>" class="btn btn-outline-primary btn-sm" style="margin-left:auto">
                <i class="fa-solid fa-headset"></i> Hỗ trợ
            </a>
        </div>

        <!-- Khung tin nhắn -->
        <div class="chat-body" id="chatBody">
            <?php foreach ($messages as $msg): ?>
            <div class="chat-message <?= $msg['from'] === 'user' ? 'me' : 'hotel' ?>">
                <?php if ($msg['from'] === 'hotel'): ?>
                <div class="cm-avatar"><?= mb_strtoupper(mb_substr($dp['Ten_Khach_San'],0,1,'UTF-8'),'UTF-8') ?></div>
                <?php endif; ?>
                <div class="cm-bubble">
                    <p><?= e($msg['text']) ?></p>
                    <span class="cm-time"><?= e($msg['time']) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Câu hỏi nhanh -->
        <div class="quick-question-list" id="quickQuestions">
            <?php foreach ($quickQuestions as $q): ?>
            <button type="button" class="quick-q-btn" onclick="sendQuick(this)"><?= e($q) ?></button>
            <?php endforeach; ?>
        </div>

        <!-- Ô nhập tin nhắn -->
        <form class="chat-input-bar" method="POST" action="<?= BASE_URL ?>gui-tin-nhan.php" id="chatForm">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id" value="<?= $bid ?>">
            <input type="text" name="message" id="chatInput" placeholder="Nhập tin nhắn..." autocomplete="off" required>
            <button type="submit" class="chat-send-btn">
                <i class="fa-solid fa-paper-plane"></i>
            </button>
        </form>
    </div>

</main>
</div>
</div>
</div>
<script>
// Scroll xuống cuối chat
var chatBody = document.getElementById('chatBody');
if (chatBody) chatBody.scrollTop = chatBody.scrollHeight;

function sendQuick(btn) {
    var input = document.getElementById('chatInput');
    if (input) { input.value = btn.textContent; input.focus(); }
    document.getElementById('quickQuestions').style.display = 'none';
}
</script>
<?php include 'includes/footer.php'; ?>
