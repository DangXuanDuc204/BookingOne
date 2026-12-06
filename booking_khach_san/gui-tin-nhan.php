<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'tin-nhan.php');
    exit;
}

if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    renderBookingOne403Page('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.', BASE_URL . 'tin-nhan.php', 'Quay lại Trung tâm tin nhắn');
}

$db      = (new Database())->getConnection();
$uid     = currentUserId();
$bid     = (int)($_POST['booking_id'] ?? 0);
$hotelId = (int)($_POST['hotel_id'] ?? 0);
$msg     = trim((string)($_POST['message'] ?? ''));

// Giới hạn tần suất gửi tin nhắn chống spam (20 tin / 5 phút mỗi tài khoản + IP)
if (function_exists('boRateLimitCheck')) {
    $clientIp = function_exists('boGetClientIp') ? boGetClientIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $rl = boRateLimitCheck('customer_chat_send', $uid . '|' . $clientIp, 20, 300);
    if (empty($rl['allowed'])) {
        $retrySec = max(1, (int)($rl['retry_after'] ?? 60));
        http_response_code(429);
        header('Retry-After: ' . $retrySec);
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'chat_send_rate_limited', 'warning', $uid, currentUserRole(), 'gui-tin-nhan.php exceeded 20 messages / 5 min');
        }
        $_SESSION['chat_flash_err'] = 'Bạn gửi tin nhắn quá nhanh (tối đa 20 tin / 5 phút). Vui lòng thử lại sau khoảng ' . max(1, (int)ceil($retrySec / 60)) . ' phút.';
        $backUrl = BASE_URL . ($hotelId > 0 ? ('chat-khach-san.php?hotel_id=' . $hotelId . ($bid > 0 ? '&booking_id=' . $bid : '')) : ($bid > 0 ? 'chat-khach-san.php?booking_id=' . $bid : 'tin-nhan.php'));
        echo '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"><title>Giới hạn tần suất</title></head><body style="font-family:sans-serif;padding:32px;text-align:center"><h2>Bạn gửi tin nhắn quá nhanh</h2><p>' . e($_SESSION['chat_flash_err']) . '</p><p><a href="' . e($backUrl) . '">Quay lại cuộc trò chuyện</a></p></body></html>';
        exit;
    }
}

// Xác thực phạm vi đơn đặt phòng & khách sạn theo currentUserId()
$verifiedBookingId = null;
$verifiedHotelId   = 0;

if ($bid > 0) {
    $stmtBk = $db->prepare('SELECT Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
    $stmtBk->execute([':id' => $bid]);
    $bkRow = $stmtBk->fetch(PDO::FETCH_ASSOC);
    if (!$bkRow || (int)$bkRow['Ma_Nguoi_Dung'] !== $uid) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'chat_send_booking_idor_blocked', 'warning', $uid, currentUserRole(), 'Blocked cross-user POST gui-tin-nhan.php for booking_id=' . $bid);
        }
        renderBookingOne403Page('Bạn không có quyền gửi tin nhắn cho đơn đặt phòng này.', BASE_URL . 'tin-nhan.php', 'Quay lại Trung tâm tin nhắn');
    }
    $verifiedBookingId = (int)$bkRow['Ma_Dat_Phong'];
    $verifiedHotelId   = (int)$bkRow['Ma_Khach_San'];
} elseif ($hotelId > 0) {
    $stmtKs = $db->prepare("SELECT Ma_Khach_San, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1");
    $stmtKs->execute([':hid' => $hotelId]);
    $ksRow = $stmtKs->fetch(PDO::FETCH_ASSOC);
    if (!$ksRow) {
        header('Location: ' . BASE_URL . 'tin-nhan.php');
        exit;
    }
    $isPublicActive = ((string)$ksRow['Trang_Thai'] === 'active' && (int)$ksRow['An_Danh_Muc_Chinh'] === 0);
    if (!$isPublicActive) {
        // Chỉ cho phép gửi tiếp nếu user đã có đơn hoặc lịch sử nhắn tin với khách sạn này
        $stmtAllow = $db->prepare("
            SELECT (
                EXISTS(SELECT 1 FROM DATPHONG WHERE Ma_Nguoi_Dung = :u1 AND Ma_Khach_San = :h1)
                OR EXISTS(SELECT 1 FROM TINNHAN_KHACHSAN WHERE Ma_Nguoi_Dung = :u2 AND Ma_Khach_San = :h2)
            ) AS allowed
        ");
        $stmtAllow->execute([':u1' => $uid, ':h1' => $hotelId, ':u2' => $uid, ':h2' => $hotelId]);
        if ((int)$stmtAllow->fetchColumn() !== 1) {
            renderBookingOne403Page('Khách sạn này hiện không mở kênh trao đổi công khai.', BASE_URL . 'tin-nhan.php', 'Quay lại Trung tâm tin nhắn');
        }
    }
    $verifiedHotelId = (int)$ksRow['Ma_Khach_San'];
} else {
    header('Location: ' . BASE_URL . 'tin-nhan.php');
    exit;
}

$redirectUrl = BASE_URL . 'chat-khach-san.php?hotel_id=' . $verifiedHotelId
    . ($verifiedBookingId ? '&booking_id=' . $verifiedBookingId : '');

if ($msg === '') {
    $_SESSION['chat_flash_err'] = 'Vui lòng nhập nội dung tin nhắn.';
    header('Location: ' . $redirectUrl);
    exit;
}

if (mb_strlen($msg, 'UTF-8') > 2000) {
    $_SESSION['chat_flash_err'] = 'Nội dung tin nhắn không được vượt quá 2.000 ký tự.';
    header('Location: ' . $redirectUrl);
    exit;
}

try {
    $stmtIns = $db->prepare("
        INSERT INTO TINNHAN_KHACHSAN (
            Ma_Nguoi_Dung, Ma_Khach_San, Ma_Dat_Phong,
            Vai_Tro_Gui, Ma_Nguoi_Gui, Noi_Dung, Da_Doc, Ngay_Gui
        ) VALUES (
            :uid, :hid, :bid,
            'customer', :sender_id, :noi_dung, 0, NOW()
        )
    ");
    $stmtIns->execute([
        ':uid'       => $uid,
        ':hid'       => $verifiedHotelId,
        ':bid'       => $verifiedBookingId,
        ':sender_id' => $uid,
        ':noi_dung'  => $msg,
    ]);
    $_SESSION['chat_flash_ok'] = 'Đã gửi tin nhắn tới khách sạn. Phản hồi từ khách sạn hoặc đội ngũ hỗ trợ sẽ hiển thị ngay tại đây.';
} catch (Throwable $e) {
    error_log('[BookingOne][gui-tin-nhan] Insert failed: ' . $e->getMessage());
    $_SESSION['chat_flash_err'] = 'Không thể lưu tin nhắn lúc này. Vui lòng thử lại sau.';
}

header('Location: ' . $redirectUrl);
exit;
