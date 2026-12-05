<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'tin-nhan.php'); exit;
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.');
}

$db  = (new Database())->getConnection();
$uid = currentUserId();
$bid = (int)($_POST['booking_id'] ?? 0);
$msg = trim($_POST['message'] ?? '');

if ($bid <= 0 || empty($msg)) {
    header('Location: ' . BASE_URL . 'chat-khach-san.php?booking_id=' . $bid); exit;
}

// Kiểm tra đơn thuộc user
$stmt = $db->prepare("SELECT Ma_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong=:id AND Ma_Nguoi_Dung=:uid LIMIT 1");
$stmt->execute([':id'=>$bid,':uid'=>$uid]);
if (!$stmt->fetchColumn()) { header('Location: ' . BASE_URL . 'tin-nhan.php'); exit; }

// Lưu tin nhắn vào session demo
if (!isset($_SESSION['chat_demo'])) $_SESSION['chat_demo'] = [];
if (!isset($_SESSION['chat_demo'][$bid])) $_SESSION['chat_demo'][$bid] = [];

$_SESSION['chat_demo'][$bid][] = [
    'from' => 'user',
    'text' => $msg,
    'time' => date('H:i'),
];

// Phản hồi tự động demo từ khách sạn
$autoReplies = [
    'giờ nhận phòng' => 'Giờ nhận phòng là 14:00. Nếu bạn đến sớm, chúng tôi sẽ cố gắng sắp xếp phòng sớm hơn.',
    'bãi đỗ xe'      => 'Khách sạn có bãi đỗ xe miễn phí cho khách lưu trú.',
    'gia hạn'        => 'Bạn có thể gia hạn phòng tại đây: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid,
    'hồ bơi'         => 'Khách sạn có hồ bơi ngoài trời, mở cửa từ 6:00 - 22:00.',
    'yên tĩnh'       => 'Chúng tôi đã ghi nhận yêu cầu phòng yên tĩnh của bạn.',
];
$autoReply = 'Cảm ơn bạn đã liên hệ! Chúng tôi sẽ phản hồi trong thời gian sớm nhất.';
foreach ($autoReplies as $kw => $reply) {
    if (mb_stripos($msg, $kw) !== false) { $autoReply = $reply; break; }
}
$_SESSION['chat_demo'][$bid][] = [
    'from' => 'hotel',
    'text' => $autoReply,
    'time' => date('H:i'),
];

header('Location: ' . BASE_URL . 'chat-khach-san.php?booking_id=' . $bid);
exit;
