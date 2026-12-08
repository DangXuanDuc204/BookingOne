<?php
/**
 * booking_khach_san/api/service-recommendations.php
 * [BC179 Wave 2 — Dynamic Single & Multi-Room Cart Service Recommendations AJAX Endpoint]
 *
 * - Hỗ trợ cả `room_type_id` đơn lẻ VÀ `room_type_ids` (mảng hoặc CSV cho giỏ đa phòng trên chi-tiet-khach-san.php).
 * - Chống tính phí trùng trên toàn bộ giỏ phòng (`included` tách riêng khỏi `recommended` & `other`).
 * - Tự động suy luận ngữ cảnh tình huống (`children > 0`, `nights >= 3`, `rooms >= 2`, công tác ngắn ngày) khi `trip_type` trống.
 * - Tuyệt đối giữ `default_selected = false` trên mọi dịch vụ trả phí.
 */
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

$roomTypeIds = [];
$roomTypeQuantities = [];
if (isset($input['room_type_quantities']) && is_array($input['room_type_quantities'])) {
    foreach ($input['room_type_quantities'] as $qRid => $qVal) {
        if ((int)$qRid > 0 && (int)$qVal > 0) {
            $roomTypeQuantities[(int)$qRid] = max(1, min(20, (int)$qVal));
            $roomTypeIds[] = (int)$qRid;
        }
    }
}
if (isset($input['room_type_ids'])) {
    $rawIds = is_array($input['room_type_ids'])
        ? $input['room_type_ids']
        : explode(',', (string)$input['room_type_ids']);
    foreach ($rawIds as $ridVal) {
        if ((int)$ridVal > 0) {
            $roomTypeIds[] = (int)$ridVal;
        }
    }
}
if ($roomId !== null && $roomId > 0) {
    array_unshift($roomTypeIds, $roomId);
}
$roomTypeIds = array_values(array_unique($roomTypeIds));
if ($roomId === null && !empty($roomTypeIds)) {
    $roomId = $roomTypeIds[0];
}

$adults   = max(1, (int)($input['adults'] ?? 2));
$children = max(0, (int)($input['children'] ?? 0));
$rooms    = max(1, (int)($input['rooms'] ?? max(1, count($roomTypeIds))));
$topK     = max(1, min(20, (int)($input['top_k'] ?? 4)));

$checkinDate = trim((string)($input['checkin_date'] ?? ($input['checkin'] ?? '')));
if ($checkinDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkinDate)) {
    $checkinDate = '';
}
$checkoutDate = trim((string)($input['checkout_date'] ?? ($input['checkout'] ?? '')));
if ($checkoutDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkoutDate)) {
    $checkoutDate = '';
}

$nights = isset($input['nights']) && (int)$input['nights'] > 0 ? (int)$input['nights'] : 0;
if ($nights <= 0) {
    if ($checkinDate !== '' && $checkoutDate !== '' && $checkoutDate > $checkinDate) {
        $nights = max(1, (int)round((strtotime($checkoutDate) - strtotime($checkinDate)) / 86400));
    } else {
        $nights = 1;
    }
}

$tripType = array_key_exists('trip_type', $input)
    ? trim((string)$input['trip_type'])
    : (function_exists('boGetTripContext') ? (string)(boGetTripContext()['trip_type'] ?? '') : '');
$needsRaw = $input['service_needs'] ?? [];
$needs = is_array($needsRaw)
    ? array_values(array_filter(array_map('strval', $needsRaw)))
    : array_values(array_filter(array_map('trim', explode(',', (string)$needsRaw))));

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
    $rooms,
    $roomTypeIds,
    $checkinDate !== '' ? $checkinDate : null,
    $roomTypeQuantities
);

echo json_encode(
    [
        'success'          => true,
        'hotel_id'         => $hotelId,
        'room_type_id'     => $roomId,
        'room_type_ids'    => $roomTypeIds,
        'default_selected' => false,
    ] + $res,
    JSON_UNESCAPED_UNICODE
);
