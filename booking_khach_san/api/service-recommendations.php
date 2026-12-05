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
$tripType = trim((string)($input['trip_type'] ?? ''));
$needsRaw = $input['service_needs'] ?? [];
$needs = is_array($needsRaw) ? array_map('strval', $needsRaw) : array_filter(array_map('trim', explode(',', (string)$needsRaw)));

if ($hotelId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'hotel_id không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$db = (new Database())->getConnection();
$res = brRecommendServicesForCheckout($db, $hotelId, $roomId, $adults, $children, $nights, $tripType, $needs, 2);
echo json_encode(['success' => true] + $res, JSON_UNESCAPED_UNICODE);
