<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/booking-request-functions.php';

header('Content-Type: application/json; charset=utf-8');

$input = $_POST ?: $_GET;
$rawBody = file_get_contents('php://input');
if ($rawBody) {
    $jsonBody = json_decode($rawBody, true);
    if (is_array($jsonBody)) {
        $input = array_merge($input, $jsonBody);
    }
}

$hotelId = (int)($input['hotel_id'] ?? 0);
$roomId  = isset($input['room_type_id']) && (int)$input['room_type_id'] > 0 ? (int)$input['room_type_id'] : null;
$adults  = max(1, (int)($input['adults'] ?? 2));
$children = max(0, (int)($input['children'] ?? 0));
$nights  = max(1, (int)($input['nights'] ?? 1));
$rooms   = max(1, (int)($input['rooms'] ?? 1));
$topK    = max(1, min(20, (int)($input['top_k'] ?? 2)));
$tripType = trim((string)($input['trip_type'] ?? ''));
$needsRaw = $input['service_needs'] ?? [];
$needs = is_array($needsRaw) ? array_map('strval', $needsRaw) : array_filter(array_map('trim', explode(',', (string)$needsRaw)));

$rawSvcBudget = $input['service_budget'] ?? null;
$serviceBudget = null;
if ($rawSvcBudget !== null && trim((string)$rawSvcBudget) !== '') {
    if (!is_numeric($rawSvcBudget) || (float)$rawSvcBudget < 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'service_budget phải là số không âm.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $serviceBudget = (float)$rawSvcBudget;
}
$checkoutDate = trim((string)($input['checkout_date'] ?? ($input['checkout'] ?? '')));
if ($checkoutDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkoutDate)) {
    $checkoutDate = '';
}

if ($hotelId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'hotel_id không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$db = (new Database())->getConnection();
$res = brRecommendServicesForCheckout(
    $db,
    $hotelId,
    $roomId,
    $adults,
    $children,
    $nights,
    $tripType,
    $needs,
    $topK,
    $serviceBudget,
    $checkoutDate !== '' ? $checkoutDate : null,
    $rooms
);
echo json_encode(['success' => true] + $res, JSON_UNESCAPED_UNICODE);
