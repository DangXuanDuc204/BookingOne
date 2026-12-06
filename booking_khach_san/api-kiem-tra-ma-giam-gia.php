<?php
ob_start();
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/coupon-functions.php';
require_once __DIR__ . '/includes/multiroom-booking-functions.php';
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

$hotelId   = (int)($_POST['hotel_id'] ?? 0);
$roomItems = boParseBookingRoomItems($_POST);
$checkin   = trim((string)($_POST['checkin'] ?? ''));
$checkout  = trim((string)($_POST['checkout'] ?? ''));
$code      = trim((string)($_POST['code'] ?? ''));
$guests    = max(1, (int)($_POST['adults'] ?? $_POST['guests'] ?? 2));
$children  = max(0, (int)($_POST['children'] ?? 0));

if (
    $hotelId <= 0
    || empty($roomItems)
    || !validateStrictYmdDate($checkin)
    || !validateStrictYmdDate($checkout)
    || $checkout <= $checkin
) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Thông tin đặt phòng không hợp lệ.']);
    exit;
}

$db = (new Database())->getConnection();

// [WR-BOOK-002] Tính tổng tiền phòng cho 1 hoặc nhiều loại phòng từ live MariaDB GIA_PHONG + thuế thật từ DOITAC (không hardcode 10%)
$multiEval = boValidateAndPriceMultiRoomItems($db, $hotelId, $roomItems, $checkin, $checkout, $guests, $children);
if (empty($multiEval['capacity_ok']) || empty($multiEval['pricing_ok'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => (string)($multiEval['message'] ?? 'Chưa có bảng giá hợp lệ cho các phòng đã chọn.')]);
    exit;
}

$soDem          = max(1, (int)($multiEval['nights'] ?? 1));
$selectedSvcIds = is_array($_POST['selected_services'] ?? null) ? $_POST['selected_services'] : [];
$rawServiceQtys = is_array($_POST['service_qty'] ?? null) ? $_POST['service_qty'] : [];
$svcValidation  = validateAndCalculateBookingServicesMulti(
    $db,
    $hotelId,
    $roomItems,
    $soDem,
    $guests + $children,
    $selectedSvcIds,
    $rawServiceQtys,
    $checkout
);
if (empty($svcValidation['ok'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => (string)($svcValidation['message'] ?? 'Dịch vụ không hợp lệ.')]);
    exit;
}

$tienPhong  = (float)$multiEval['room_subtotal'];
$tienDichVu = (float)($svcValidation['services_subtotal'] ?? 0.0);
$thuePhi    = (float)$multiEval['tax_fee_amount'];
$taxFeePct  = (float)$multiEval['tax_fee_pct'];

// [WR-BOOK-007 & WR-ADM-012] Kiểm tra mã giảm giá kèm phạm vi ngày (check_in vs booking_date) & phạm vi khách sạn KHUYENMAI
$res = boValidateCouponExtended($db, $code, $hotelId, $tienPhong, $tienDichVu, $thuePhi, $checkin, false);
$res['tien_phong']         = $tienPhong;
$res['tien_dich_vu']       = $tienDichVu;
$res['thue_phi']           = $thuePhi;
$res['tax_fee_pct']        = $taxFeePct;
$res['is_multi_room_type'] = !empty($multiEval['is_multi_room_type']);
echo json_encode($res);
