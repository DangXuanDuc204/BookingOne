<?php
ob_start();
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/coupon-functions.php';
ob_end_clean();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Phương thức không hợp lệ.']);
    exit;
}

if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.']);
    exit;
}

$hotelId  = (int)($_POST['hotel_id'] ?? 0);
$roomId   = (int)($_POST['room_id'] ?? 0);
$checkin  = trim((string)($_POST['checkin'] ?? ''));
$checkout = trim((string)($_POST['checkout'] ?? ''));
$rooms    = max(1, (int)($_POST['rooms'] ?? 1));
$code     = trim((string)($_POST['code'] ?? ''));

if ($hotelId <= 0 || $roomId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkin) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkout) || $checkout <= $checkin) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Thông tin đặt phòng không hợp lệ.']);
    exit;
}

$db        = (new Database())->getConnection();
$priceCalc = calculateMultiNightRoomPrice($db, $roomId, $checkin, $checkout, $rooms);
if (empty($priceCalc['ok'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => (string)($priceCalc['message'] ?? 'Chưa có bảng giá hợp lệ.')]);
    exit;
}

$guests          = max(1, (int)($_POST['guests'] ?? 2));
$children        = max(0, (int)($_POST['children'] ?? 0));
$selectedSvcIds  = is_array($_POST['selected_services'] ?? null) ? $_POST['selected_services'] : [];
$rawServiceQtys  = is_array($_POST['service_qty'] ?? null) ? $_POST['service_qty'] : [];
$svcValidation   = validateAndCalculateBookingServices($db, $hotelId, $roomId, $guests + $children, $selectedSvcIds, $rawServiceQtys, $checkout, $rooms);
if (empty($svcValidation['ok'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => (string)($svcValidation['message'] ?? 'Dịch vụ không hợp lệ.')]);
    exit;
}

$tienPhong  = (float)$priceCalc['room_total'];
$tienDichVu = (float)($svcValidation['services_subtotal'] ?? 0);
$thuePhi    = round($tienPhong * 0.10);

$res = validateAndCalculateCoupon($db, $code, $hotelId, $tienPhong, $tienDichVu, $thuePhi, false);
echo json_encode($res);
