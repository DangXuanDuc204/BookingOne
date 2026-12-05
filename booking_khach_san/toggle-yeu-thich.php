<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'liked' => false, 'message' => 'Phương thức không hợp lệ.']);
    exit;
}

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'liked' => false, 'message' => 'Chưa đăng nhập']);
    exit;
}

$csrfToken = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if (!verifyCsrfToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'liked' => false, 'message' => 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.']);
    exit;
}

$uid     = currentUserId();
$hotelId = (int)($_POST['hotel_id'] ?? 0);

if ($hotelId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'liked' => false, 'message' => 'Khách sạn không hợp lệ.']);
    exit;
}

try {
    $db = (new Database())->getConnection();

    $check = $db->prepare("SELECT 1 FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung=:uid AND Ma_Khach_San=:hid");
    $check->execute([':uid' => $uid, ':hid' => $hotelId]);
    $exists = (bool)$check->fetchColumn();

    if ($exists) {
        $db->prepare("DELETE FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung=:uid AND Ma_Khach_San=:hid")
           ->execute([':uid' => $uid, ':hid' => $hotelId]);
        echo json_encode(['success' => true, 'liked' => false]);
    } else {
        $chkHotel = $db->prepare("SELECT 1 FROM KHACHSAN WHERE Ma_Khach_San=:hid AND Trang_Thai IN ('active', 'reference') AND COALESCE(An_Danh_Muc_Chinh, 0) = 0 LIMIT 1");
        $chkHotel->execute([':hid' => $hotelId]);
        if (!$chkHotel->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'liked' => false, 'message' => 'Khách sạn không tồn tại hoặc chưa mở công khai.']);
            exit;
        }
        $db->prepare("INSERT INTO YEUTHICH_KHACHSAN(Ma_Nguoi_Dung,Ma_Khach_San,Ngay_Tao) VALUES(:uid,:hid,NOW())")
           ->execute([':uid' => $uid, ':hid' => $hotelId]);
        echo json_encode(['success' => true, 'liked' => true]);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'liked' => false]);
}
