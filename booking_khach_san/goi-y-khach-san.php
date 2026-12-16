<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking-request-functions.php';
require_once __DIR__ . '/includes/listing-ui-helpers.php';

$db        = (new Database())->getConnection();
$tripCtx   = function_exists('boUpdateTripContextFromRequest') ? boUpdateTripContextFromRequest($_GET) : [];
$isLogged  = isLoggedIn();
$destState = resolveCustomerDestination($_GET);

// ── Lấy danh sách tỉnh/thành & tiện nghi thực tế từ CSDL ─────────────────────
$stmtTT = $db->query("
    SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh
    FROM   TINH_THANH
    ORDER  BY Ten_Tinh_Thanh ASC
");
$danhSachTinhThanh = $stmtTT->fetchAll(PDO::FETCH_ASSOC);

$stmtTN = $db->query("
    SELECT Ma_Tien_Nghi, Ten_Tien_Nghi, Loai_Tien_Nghi
    FROM   TIENNGHI
    WHERE  Trang_Thai = 'active'
    ORDER  BY Ma_Tien_Nghi ASC
");
$danhSachTienNghi = $stmtTN->fetchAll(PDO::FETCH_ASSOC);
$tienNghiById = [];
foreach ($danhSachTienNghi as $tnRow) {
    $tienNghiById[(int)$tnRow['Ma_Tien_Nghi']] = $tnRow['Ten_Tien_Nghi'];
}

$propertyTypeOptions = [
    ''          => ['label' => 'Tất cả',     'icon' => 'fa-layer-group'],
    'Khách sạn' => ['label' => 'Khách sạn',  'icon' => 'fa-hotel'],
    'Resort'    => ['label' => 'Resort',     'icon' => 'fa-umbrella-beach'],
    'Homestay'  => ['label' => 'Homestay',   'icon' => 'fa-house-chimney'],
    'Biệt thự'  => ['label' => 'Biệt thự',   'icon' => 'fa-house-flag'],
    'Căn hộ'    => ['label' => 'Căn hộ',     'icon' => 'fa-building'],
    'Hostel'    => ['label' => 'Hostel',     'icon' => 'fa-bed'],
];

// [BC176] Tải 41 địa danh du lịch xác minh từ DIA_DANH_DU_LICH (nhóm theo khu vực)
$aiAllLandmarks = function_exists('boLoadActiveLandmarks') ? boLoadActiveLandmarks($db) : [];
$aiLandmarksByRegion = [];
foreach ($aiAllLandmarks as $lmRow) {
    $reg = (string)($lmRow['Khu_Vuc_Du_Lich'] ?: ($lmRow['Ten_Tinh_Thanh'] ?? 'Khác'));
    $aiLandmarksByRegion[$reg][] = $lmRow;
}
$aiBedCatalog = function_exists('boGetBedFilterCatalog') ? boGetBedFilterCatalog() : [];

// ── Nhận tiêu chí từ form / URL GET ──────────────────────────────────────────
$defaultCheckin  = date('Y-m-d', strtotime('+1 day'));
$defaultCheckout = date('Y-m-d', strtotime('+2 days'));

$hasExplicitCheckin   = isset($_GET['checkin'])  && trim((string)$_GET['checkin'])  !== '';
$hasExplicitCheckout  = isset($_GET['checkout']) && trim((string)$_GET['checkout']) !== '';
$hasExplicitAdults    = isset($_GET['adults'])   && trim((string)$_GET['adults'])   !== '';
$hasExplicitChildren  = isset($_GET['children']) && trim((string)$_GET['children']) !== '';
$hasExplicitCity      = isset($_GET['city'])     && trim((string)$_GET['city'])     !== '';
$rawPropTypeGet       = isset($_GET['loai_hinh']) && trim((string)$_GET['loai_hinh']) !== ''
    ? trim((string)$_GET['loai_hinh'])
    : (isset($_GET['property_type']) ? trim((string)$_GET['property_type']) : '');
$propertyType         = function_exists('boNormalizeAiPropertyType')
    ? boNormalizeAiPropertyType($rawPropTypeGet)
    : $rawPropTypeGet;
$manualDatesFlag      = isset($_GET['manual_dates'])  && (string)$_GET['manual_dates']  === '1';
$manualGuestsFlag     = isset($_GET['manual_guests']) && (string)$_GET['manual_guests'] === '1';

$checkin   = $hasExplicitCheckin  ? trim((string)$_GET['checkin'])  : $defaultCheckin;
$checkout  = $hasExplicitCheckout ? trim((string)$_GET['checkout']) : $defaultCheckout;
$adults    = max(1, min(50, $hasExplicitAdults ? (int)$_GET['adults'] : (isset($_GET['guests']) ? (int)$_GET['guests'] : 2)));
$children  = max(0, min(20, $hasExplicitChildren ? (int)$_GET['children'] : 0));

// [BC176] Phân biệt rõ room_mode='auto' (rooms=null) vs room_mode='manual' (rooms=N)
$rawRoomModeGet = strtolower(trim((string)($_GET['room_mode'] ?? ($_GET['rooms_mode'] ?? ''))));
$rawRoomsGet    = isset($_GET['rooms']) && is_scalar($_GET['rooms']) ? trim((string)$_GET['rooms']) : '';
if ($rawRoomModeGet === 'auto' || strtolower($rawRoomsGet) === 'auto') {
    $roomMode = 'auto';
    $rooms    = null;
} elseif ($rawRoomsGet !== '' && is_numeric($rawRoomsGet)) {
    $roomMode = 'manual';
    $rooms    = max(1, min(20, (int)$rawRoomsGet));
} elseif ($rawRoomModeGet === 'manual') {
    $roomMode = 'manual';
    $rooms    = 1;
} else {
    $roomMode = 'auto';
    $rooms    = null;
}
$roomsDisplay = $rooms !== null ? (int)$rooms : 1;

// [BC176] Bộ lọc loại giường & chế độ required / preferred
$rawBedGet = $_GET['bed_types'] ?? ($_GET['bed_type'] ?? ($_GET['bed_preference'] ?? []));
$bedTypes  = function_exists('boNormalizeBedTypes') ? boNormalizeBedTypes($rawBedGet) : [];
$rawBedModeGet = strtolower(trim((string)($_GET['bed_mode'] ?? '')));
$bedMode = in_array($rawBedModeGet, ['required', 'preferred'], true) ? $rawBedModeGet : 'required';

// [BC176] Địa danh du lịch từ landmark_slug / landmark_id
$aiLandmarkId   = isset($_GET['landmark_id']) && is_numeric($_GET['landmark_id']) ? max(0, (int)$_GET['landmark_id']) : 0;
$aiLandmarkSlug = isset($_GET['landmark_slug']) && is_scalar($_GET['landmark_slug']) ? trim((string)$_GET['landmark_slug']) : '';
$aiResolvedLandmark = ($aiLandmarkId > 0 || $aiLandmarkSlug !== '') && function_exists('boGetLandmarkByIdOrSlug')
    ? boGetLandmarkByIdOrSlug($db, $aiLandmarkId, $aiLandmarkSlug)
    : null;

$rawBudget = isset($_GET['budget']) && trim((string)$_GET['budget']) !== ''
    ? trim((string)$_GET['budget'])
    : (isset($_GET['budget_max']) ? trim((string)$_GET['budget_max']) : '');
$budget    = ($rawBudget !== '' && is_numeric($rawBudget) && (float)$rawBudget > 0) ? (float)$rawBudget : null;

// [BC179 DEF-178A-03/04] Hỗ trợ đủ 3 phạm vi ngân sách + tùy chọn tính gồm thuế/phí (không kế thừa phiên cũ khi mở trang mới)
$defaultAiBudgetScope = ($roomMode === 'auto' || ($rooms !== null && $rooms >= 2)) ? 'per_night_total' : 'per_room_night';
$budgetScope = function_exists('boNormalizeBudgetScope')
    ? boNormalizeBudgetScope(isset($_GET['budget_scope']) ? (string)$_GET['budget_scope'] : $defaultAiBudgetScope, $defaultAiBudgetScope)
    : $defaultAiBudgetScope;
$budgetIncludesTax = (array_key_exists('budget_includes_tax', $_GET) || array_key_exists('include_tax_in_budget', $_GET))
    ? in_array(strtolower(trim((string)($_GET['budget_includes_tax'] ?? $_GET['include_tax_in_budget'] ?? '0'))), ['1', 'true', 'yes', 'on'], true)
    : false;
$freeTextIntent = array_key_exists('free_text_intent', $_GET)
    ? (function_exists('boSanitizeFreeTextIntent') ? boSanitizeFreeTextIntent((string)$_GET['free_text_intent']) : trim((string)$_GET['free_text_intent']))
    : '';

// Mặc định strict_budget = true khi khách nhập ngân sách tối đa (trừ khi khách chủ động tắt strict_budget=0)
$strictBudget = isset($_GET['strict_budget'])
    ? ((string)$_GET['strict_budget'] === '1' || strtolower((string)$_GET['strict_budget']) === 'true')
    : true;

// Bán kính tìm kiếm quanh ghim bản đồ / GPS (chỉ áp dụng khi có tọa độ hợp lệ)
$rawRadius = isset($_GET['radius_km']) && trim((string)$_GET['radius_km']) !== ''
    ? trim((string)$_GET['radius_km'])
    : (isset($_GET['radius']) ? trim((string)$_GET['radius']) : '');
$radiusKm = ($rawRadius !== '' && is_numeric($rawRadius) && (float)$rawRadius > 0)
    ? min(100.0, (float)$rawRadius)
    : null;
if (empty($destState['has_destination']) || empty($destState['valid'])) {
    $radiusKm = null;
}

// Kênh đặt phòng: mặc định bookable_only = true (chỉ phòng đặt trực tuyến ngay, KHÔNG silent fallback sang reference!)
$reqModeGet = isset($_GET['mode']) ? strtolower(trim((string)$_GET['mode'])) : '';
if (isset($_GET['bookable_only'])) {
    $bookableOnly = ((string)$_GET['bookable_only'] === '1' || strtolower((string)$_GET['bookable_only']) === 'true');
} elseif ($reqModeGet === 'reference' || $reqModeGet === 'auto') {
    $bookableOnly = false;
} else {
    $bookableOnly = true;
}
$effectiveMode = $bookableOnly
    ? 'bookable'
    : (in_array($reqModeGet, ['reference', 'auto', 'bookable'], true) ? $reqModeGet : 'auto');

$topN = isset($_GET['top_n']) ? max(1, min(20, (int)$_GET['top_n'])) : 5;
$tripDescription = trim((string)($_GET['trip_description'] ?? ''));
$parsedNeeds = [];
$parsedCity = '';
$parsedTripType = '';
$parsedPropertyType = '';
$parsedNights = null;
$parsedChildren = null;
$parsedAdults = null;
$guestStructureKnown = !isset($_GET['guest_structure_known']) || ((string)$_GET['guest_structure_known'] !== '0');
$totalGuests = null;
$ambiguousGuestNotice = false;

if ($tripDescription !== '') {
    $normalizedTrip = mb_strtolower($tripDescription, 'UTF-8');
    $stripAccents = static function (string $s): string {
        $s = mb_strtolower($s, 'UTF-8');
        $map = [
            'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
            'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
            'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
            'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
            'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
            'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d',
        ];
        return strtr($s, $map);
    };
    $asciiTrip = $stripAccents($tripDescription);

    if (preg_match('/(\d+)\s*(người lớn|nguoi lon)/u', $normalizedTrip, $mAdult)) {
        $parsedAdults = max(1, min(20, (int)$mAdult[1]));
        $parsedNeeds[] = $parsedAdults . ' người lớn';
        if (!$manualGuestsFlag || !$hasExplicitAdults) {
            $adults = $parsedAdults;
        }
    }
    if (preg_match('/(\d+)\s*(trẻ em|tre em|bé|be)/u', $normalizedTrip, $mChild)) {
        $parsedChildren = max(0, min(10, (int)$mChild[1]));
        $parsedNeeds[] = $parsedChildren . ' trẻ em';
        if (!$manualGuestsFlag || !$hasExplicitChildren) {
            $children = $parsedChildren;
        }
    }
    if (preg_match('/(\d+)\s*(người|nguoi|khách|khach)/u', $normalizedTrip, $m)) {
        $totalGuests = max(1, min(20, (int)$m[1]));
        $parsedNeeds[] = $totalGuests . ' khách';
        if (!$manualGuestsFlag && $parsedAdults === null && $parsedChildren === null) {
            // Thông báo xác nhận lại cơ cấu Người lớn / Trẻ em khi mô tả chỉ ghi tổng số người (AI-BC175-10)
            $ambiguousGuestNotice = true;
            if (($adults + $children) !== $totalGuests) {
                $adults   = $totalGuests;
                $children = 0;
            }
        } elseif (!$manualGuestsFlag && ($adults + $children) !== $totalGuests) {
            if ($parsedChildren !== null) {
                $children = min($parsedChildren, max(0, $totalGuests - 1));
                $adults   = max(1, $totalGuests - $children);
            } else {
                $adults   = $totalGuests;
                $children = 0;
            }
        }
    }

    $cityAliases = [
        'da nang' => 'Đà Nẵng', 'ha noi' => 'Hà Nội',
        'tp hcm' => 'TP. Hồ Chí Minh', 'tphcm' => 'TP. Hồ Chí Minh', 'ho chi minh' => 'TP. Hồ Chí Minh', 'sai gon' => 'TP. Hồ Chí Minh',
        'nha trang' => 'Nha Trang', 'phu quoc' => 'Phú Quốc', 'da lat' => 'Đà Lạt',
        'vinh' => 'Vinh', 'hoi an' => 'Hội An', 'sapa' => 'Sa Pa', 'sa pa' => 'Sa Pa',
    ];
    foreach ($danhSachTinhThanh as $ttRow) {
        $ttName = trim((string)($ttRow['Ten_Tinh_Thanh'] ?? ''));
        if ($ttName !== '') {
            $cityAliases[$stripAccents($ttName)] = $ttName;
        }
    }
    foreach ($cityAliases as $needle => $canonical) {
        if ($needle !== '' && strpos($asciiTrip, $needle) !== false) {
            $parsedCity = $canonical;
            break;
        }
    }
    if (preg_match('/(\d+)\s*(đêm|dem)/u', $normalizedTrip, $m)) {
        $parsedNights = max(1, min(30, (int)$m[1]));
        $parsedNeeds[] = $parsedNights . ' đêm';
        if (!$manualDatesFlag && strtotime($checkin) !== false) {
            $checkout = date('Y-m-d', strtotime($checkin . ' +' . $parsedNights . ' days'));
        }
    }
    if ($propertyType === '') {
        if (strpos($asciiTrip, 'resort') !== false) $parsedPropertyType = 'Resort';
        elseif (strpos($asciiTrip, 'homestay') !== false) $parsedPropertyType = 'Homestay';
        elseif (strpos($asciiTrip, 'biet thu') !== false || strpos($asciiTrip, 'villa') !== false) $parsedPropertyType = 'Biệt thự';
        elseif (strpos($asciiTrip, 'can ho') !== false) $parsedPropertyType = 'Căn hộ';
        elseif (strpos($asciiTrip, 'khach san') !== false) $parsedPropertyType = 'Khách sạn';
        if ($parsedPropertyType !== '') {
            $propertyType = $parsedPropertyType;
            $parsedNeeds[] = $parsedPropertyType;
        }
    }
    if (preg_match('/gia đình|gia dinh|trẻ em|tre em/u', $normalizedTrip)) $parsedTripType = 'gia_dinh';
    elseif (preg_match('/cặp đôi|cap doi|tuần trăng mật|tuan trang mat/u', $normalizedTrip)) $parsedTripType = 'cap_doi';
    elseif (preg_match('/công tác|cong tac|business/u', $normalizedTrip)) $parsedTripType = 'cong_tac';
    elseif (preg_match('/nghỉ dưỡng|nghi duong|resort/u', $normalizedTrip)) $parsedTripType = 'nghi_duong';
    elseif (preg_match('/nhóm bạn|nhom ban/u', $normalizedTrip)) $parsedTripType = 'nhom_ban';
    elseif (preg_match('/một mình|mot minh|solo/u', $normalizedTrip)) $parsedTripType = 'mot_minh';

    // [BC176] Nhận diện địa danh & loại giường từ mô tả nhanh chuyến đi
    if ($aiResolvedLandmark === null && function_exists('boResolveLandmarkFromQuery')) {
        $tripLm = boResolveLandmarkFromQuery($db, $tripDescription, false);
        if ($tripLm !== null) {
            $aiResolvedLandmark = $tripLm;
            $parsedNeeds[] = 'Gần ' . (string)$tripLm['Ten_Dia_Danh'];
        }
    }
    if (empty($bedTypes)) {
        if (preg_match('/2\s*giuong don|hai giuong don|giuong don tach|twin|giuong rieng/', $asciiTrip)) {
            $bedTypes[] = 'twin';
            $parsedNeeds[] = 'Hai giường đơn';
        }
        if (preg_match('/giuong king|\bking\b/', $asciiTrip)) {
            $bedTypes[] = 'king';
            $parsedNeeds[] = 'Giường King';
        }
        if (preg_match('/giuong doi|double/', $asciiTrip)) {
            $bedTypes[] = 'double';
            $parsedNeeds[] = 'Giường đôi';
        }
        if (preg_match('/phong gia dinh|family/', $asciiTrip)) {
            $bedTypes[] = 'family';
            $parsedNeeds[] = 'Phòng gia đình';
        }
        if (preg_match('/thong nhau|connecting/', $asciiTrip)) {
            $bedTypes[] = 'connecting';
            $parsedNeeds[] = 'Phòng thông nhau';
        }
        $bedTypes = array_values(array_unique($bedTypes));
    }
}

if ($aiResolvedLandmark !== null) {
    $aiLandmarkId   = (int)$aiResolvedLandmark['Ma_Dia_Danh'];
    $aiLandmarkSlug = (string)$aiResolvedLandmark['Slug'];
    $destState = [
        'has_destination' => true,
        'valid'           => true,
        'is_null'         => false,
        'dest_lat'        => (float)$aiResolvedLandmark['Vi_Do'],
        'dest_lng'        => (float)$aiResolvedLandmark['Kinh_Do'],
        'dest_place'      => (string)$aiResolvedLandmark['Ten_Dia_Danh'],
        'dest_source'     => 'db_landmark',
        'landmark_id'     => $aiLandmarkId,
        'landmark_slug'   => $aiLandmarkSlug,
        'error_reason'    => 'ok',
        'error_message'   => '',
    ];
    if ($radiusKm === null && (float)($aiResolvedLandmark['Ban_Kinh_Mac_Dinh_Km'] ?? 0) > 0) {
        $radiusKm = (float)$aiResolvedLandmark['Ban_Kinh_Mac_Dinh_Km'];
    }
}

$city = trim((string)($_GET['city'] ?? ''));
if ($city === '' && $parsedCity !== '' && $aiResolvedLandmark === null) $city = $parsedCity;

// ── Tiêu chí gợi ý dịch vụ đi kèm (tùy chọn) ────────────────────────────────
$rawServiceBudget = isset($_GET['service_budget']) ? trim((string)$_GET['service_budget']) : '';
$serviceBudget    = ($rawServiceBudget !== '' && is_numeric($rawServiceBudget) && (float)$rawServiceBudget >= 0)
    ? (float)$rawServiceBudget
    : null;
$tripType         = isset($_GET['trip_type']) ? trim((string)$_GET['trip_type']) : '';
$validTripTypes   = ['cong_tac', 'nghi_duong', 'gia_dinh', 'cap_doi', 'mot_minh', 'nhom_ban'];
if (!in_array($tripType, $validTripTypes, true)) {
    $tripType = '';
}
if ($tripType === '' && $parsedTripType !== '') $tripType = $parsedTripType;

$rawServiceNeeds  = isset($_GET['service_needs']) ? $_GET['service_needs'] : '';
$serviceNeedsText = is_array($rawServiceNeeds)
    ? implode(', ', array_map('trim', $rawServiceNeeds))
    : trim((string)$rawServiceNeeds);
$serviceNeedsList = [];
if ($serviceNeedsText !== '') {
    foreach (explode(',', $serviceNeedsText) as $sn) {
        $snTrim = trim($sn);
        if ($snTrim !== '') {
            $serviceNeedsList[] = $snTrim;
        }
    }
}
$topKServices = isset($_GET['top_k_services']) ? max(1, min(20, (int)$_GET['top_k_services'])) : 5;

$reqAmenityTokens = [];
if (!empty($_GET['required_amenities'])) {
    $rawReq = is_array($_GET['required_amenities'])
        ? $_GET['required_amenities']
        : explode(',', (string)$_GET['required_amenities']);
    foreach ($rawReq as $v) {
        $s = trim((string)$v);
        if ($s !== '') $reqAmenityTokens[] = ctype_digit($s) ? (int)$s : $s;
    }
}

$prefAmenityTokens = [];
$rawPrefSource = !empty($_GET['preferred_amenities']) ? $_GET['preferred_amenities'] : ($_GET['amenities'] ?? []);
if (!empty($rawPrefSource)) {
    $rawPref = is_array($rawPrefSource)
        ? $rawPrefSource
        : explode(',', (string)$rawPrefSource);
    foreach ($rawPref as $v) {
        $s = trim((string)$v);
        if ($s !== '') $prefAmenityTokens[] = ctype_digit($s) ? (int)$s : $s;
    }
}
if ($tripDescription !== '') {
    $amenityKeywords = [
        'hồ bơi' => 'Hồ bơi', 'ho boi' => 'Hồ bơi',
        'gần biển' => 'Gần biển', 'gan bien' => 'Gần biển',
        'wifi' => 'Wifi miễn phí', 'spa' => 'Spa',
        'bãi đỗ xe' => 'Bãi đỗ xe', 'bai do xe' => 'Bãi đỗ xe',
    ];
    foreach ($amenityKeywords as $needle => $amenityName) {
        if (mb_strpos($normalizedTrip, $needle, 0, 'UTF-8') !== false && !in_array($amenityName, $prefAmenityTokens, true)) {
            $prefAmenityTokens[] = $amenityName;
            $parsedNeeds[] = $amenityName;
        }
    }
}

// Tính số đêm hiển thị an toàn
$stayNightsCount = 1;
$tsIn  = strtotime($checkin);
$tsOut = strtotime($checkout);
if ($tsIn !== false && $tsOut !== false && $tsOut > $tsIn) {
    $stayNightsCount = max(1, (int)round(($tsOut - $tsIn) / 86400));
}

// Đếm số bộ lọc nâng cao đang bật (để hiển thị badge trên nút mở drawer)
$advancedActiveCount = 0;
if ($tripType !== '') $advancedActiveCount++;
if (!empty($reqAmenityTokens)) $advancedActiveCount += count($reqAmenityTokens);
if (!empty($prefAmenityTokens)) $advancedActiveCount += count($prefAmenityTokens);
if ($serviceBudget !== null) $advancedActiveCount++;
if ($serviceNeedsText !== '') $advancedActiveCount++;

// ── Đóng gói payload JSON & Gọi API gợi ý phòng ──────────────────────────────
$apiPayload = [
    'checkin'               => $checkin,
    'checkout'              => $checkout,
    'adults'                => $adults,
    'children'              => $children,
    'rooms'                 => ($roomMode === 'auto') ? null : $rooms,
    'room_mode'             => $roomMode,
    'rooms_mode'            => ($roomMode === 'auto') ? 'auto' : 'exact',
    'bed_types'             => $bedTypes,
    'bed_preference'        => $bedTypes,
    'bed_mode'              => !empty($bedTypes) ? $bedMode : null,
    'landmark_id'           => $aiLandmarkId > 0 ? $aiLandmarkId : null,
    'landmark_slug'         => $aiLandmarkSlug !== '' ? $aiLandmarkSlug : null,
    'landmark_query'        => ($aiResolvedLandmark === null && $tripDescription !== '') ? $tripDescription : null,
    'budget'                => $budget,
    'budget_scope'          => $budgetScope,
    'budget_includes_tax'   => $budgetIncludesTax,
    'include_tax_in_budget' => $budgetIncludesTax,
    'strict_budget'         => ($budget !== null && $strictBudget),
    'property_type'         => $propertyType !== '' ? $propertyType : null,
    'loai_hinh'             => $propertyType !== '' ? $propertyType : null,
    'required_amenities'    => $reqAmenityTokens,
    'preferred_amenities'   => $prefAmenityTokens,
    'soft_preferences'      => $prefAmenityTokens,
    'free_text_intent'      => ($freeTextIntent !== '' ? $freeTextIntent : ($tripDescription !== '' ? $tripDescription : null)),
    'dest_lat'              => !empty($destState['has_destination']) ? $destState['dest_lat'] : null,
    'dest_lng'              => !empty($destState['has_destination']) ? $destState['dest_lng'] : null,
    'radius_km'             => $radiusKm,
    'top_n'                 => $topN,
    'service_budget'        => $serviceBudget,
    'trip_type'             => $tripType !== '' ? $tripType : null,
    'service_needs'         => !empty($serviceNeedsList) ? $serviceNeedsList : null,
    'top_k_services'        => $topKServices,
    'bookable_only'         => $bookableOnly,
    'mode'                  => $effectiveMode,
    'city'                  => $city !== '' ? $city : null,
    'trip_description'      => $tripDescription !== '' ? $tripDescription : null,
    'total_guests'          => $totalGuests,
    'guest_structure_known' => $guestStructureKnown,
];

$hasUserSubmitted = !empty($_GET['submitted'])
    || $city !== ''
    || $tripType !== ''
    || $budget !== null
    || !empty($prefAmenityTokens)
    || !empty($reqAmenityTokens)
    || !empty($bedTypes)
    || $serviceNeedsText !== ''
    || $aiResolvedLandmark !== null
    || $tripDescription !== ''
    || $hasExplicitCheckin;

if ($hasUserSubmitted) {
    $apiResult = callFlaskRecommendationApi($apiPayload);
    if (!$apiResult['ok'] && $roomMode === 'auto' && ($apiResult['error_code'] ?? '') === 'invalid_rooms') {
        $retryAiPayload = $apiPayload;
        $retryAiPayload['rooms'] = max(1, min(20, (int)ceil($adults / 2)));
        $apiResult = callFlaskRecommendationApi($retryAiPayload);
    }
} else {
    $apiResult = ['ok' => true, 'data' => ['recommendations' => []]];
}
$apiData         = $apiResult['data'] ?? null;
$recommendations = ($apiResult['ok'] && is_array($apiData['recommendations'] ?? null))
    ? $apiData['recommendations']
    : [];
$zeroMatchDiag   = ($apiResult['ok'] && is_array($apiData['zero_match_diagnostics'] ?? null))
    ? $apiData['zero_match_diagnostics']
    : null;
$isValidationError = (!$apiResult['ok'] && in_array((int)($apiResult['http_status'] ?? 0), [400, 422], true));

// Giữ bộ tham số hiện tại để dựng URL nới lỏng / xóa nhanh từng tiêu chí
$currentQueryParams = [
    'checkin'       => $checkin,
    'checkout'      => $checkout,
    'adults'        => $adults,
    'children'      => $children,
    'room_mode'     => $roomMode,
    'bookable_only' => $bookableOnly ? '1' : '0',
    'strict_budget' => $strictBudget ? '1' : '0',
    'top_n'         => $topN,
];
if ($roomMode === 'manual' && $rooms !== null) $currentQueryParams['rooms'] = (int)$rooms;
if (!empty($bedTypes)) {
    $currentQueryParams['bed_types'] = $bedTypes;
    $currentQueryParams['bed_mode']  = $bedMode;
}
if ($aiLandmarkSlug !== '') $currentQueryParams['landmark_slug'] = $aiLandmarkSlug;
if ($aiLandmarkId > 0) $currentQueryParams['landmark_id'] = $aiLandmarkId;
if (!$bookableOnly && $effectiveMode !== 'bookable') $currentQueryParams['mode'] = $effectiveMode;
if ($city !== '') $currentQueryParams['city'] = $city;
if ($propertyType !== '') $currentQueryParams['loai_hinh'] = $propertyType;
if ($budget !== null) {
    $currentQueryParams['budget']              = (int)$budget;
    $currentQueryParams['budget_scope']        = $budgetScope;
    $currentQueryParams['budget_includes_tax'] = $budgetIncludesTax ? '1' : '0';
}
if ($radiusKm !== null) $currentQueryParams['radius_km'] = (string)$radiusKm;
if ($tripType !== '') $currentQueryParams['trip_type'] = $tripType;
if ($serviceBudget !== null) $currentQueryParams['service_budget'] = (int)$serviceBudget;
if ($serviceNeedsText !== '') $currentQueryParams['service_needs'] = $serviceNeedsText;
if (!empty($reqAmenityTokens)) $currentQueryParams['required_amenities'] = $reqAmenityTokens;
if (!empty($prefAmenityTokens)) $currentQueryParams['preferred_amenities'] = $prefAmenityTokens;
$currentQueryParams = appendDestinationParamsToArray($currentQueryParams, $destState);

// [BC173/BC175/BC176 WR-AI-007] Dựng link fallback tim-kiem.php bảo toàn ĐẦY ĐỦ tiêu chí đã chọn
$fallbackSearchParams = [
    'checkin'   => $checkin,
    'checkout'  => $checkout,
    'adults'    => $adults,
    'guests'    => $adults,
    'children'  => $children,
    'room_mode' => $roomMode,
];
if ($roomMode === 'manual' && $rooms !== null) $fallbackSearchParams['rooms'] = (int)$rooms;
if (!empty($bedTypes)) {
    $fallbackSearchParams['bed_types'] = $bedTypes;
    $fallbackSearchParams['bed_mode']  = $bedMode;
}
if ($aiLandmarkSlug !== '') $fallbackSearchParams['landmark_slug'] = $aiLandmarkSlug;
if ($aiLandmarkId > 0) $fallbackSearchParams['landmark_id'] = $aiLandmarkId;
if ($city !== '') $fallbackSearchParams['keyword'] = $city;
if ($propertyType !== '') $fallbackSearchParams['loai_hinh'] = $propertyType;
if ($budget !== null && $budget > 0) $fallbackSearchParams['max_price'] = (int)$budget;
if ($radiusKm !== null && $radiusKm > 0) {
    $fallbackSearchParams['radius']    = (string)$radiusKm;
    $fallbackSearchParams['radius_km'] = (string)$radiusKm;
}
if (!empty($reqAmenityTokens)) {
    $fallbackSearchParams['amenities'] = array_values(array_filter($reqAmenityTokens, 'is_int'));
}
if ($bookableOnly) {
    $fallbackSearchParams['bookable_only'] = '1';
}
$fallbackSearchParams = appendDestinationParamsToArray($fallbackSearchParams, $destState);
$fallbackSearchUrl = BASE_URL . 'tim-kiem.php?' . http_build_query($fallbackSearchParams);

if (!$apiResult['ok'] && !$isValidationError) {
    if (function_exists('boLogAiOutageEvent')) {
        boLogAiOutageEvent(
            'ai_advisor',
            (string)($apiResult['error_code'] ?? 'flask_unavailable'),
            (int)($apiResult['http_status'] ?? 0),
            [
                'city'          => $city,
                'property_type' => $propertyType,
                'checkin'       => $checkin,
                'checkout'      => $checkout,
                'adults'        => $adults,
                'children'      => $children,
                'rooms'         => $rooms,
                'budget'        => $budget,
                'radius_km'     => $radiusKm,
            ]
        );
    } elseif (function_exists('logAiRuntimeEvent')) {
        logAiRuntimeEvent('ai_advisor', 'fallback', (string)($apiResult['error_code'] ?? 'flask_unavailable'), [
            'http_status' => (int)($apiResult['http_status'] ?? 0),
            'city'        => $city,
        ]);
    }
}

// Lấy khoảng giá niêm yết tham khảo trung thực (chỉ hiển thị tóm tắt thân thiện cho khách, ZERO mã ML/SQL!)
$vndPriceStatus = function_exists('getVndPriceModelStatus') ? getVndPriceModelStatus() : [];
$statRefVnd     = is_array($vndPriceStatus['statistical_reference_vnd'] ?? null)
    ? $vndPriceStatus['statistical_reference_vnd']
    : null;

// Bổ sung gợi ý dịch vụ cho phòng nếu API chưa đính kèm
if (!empty($recommendations)) {
    $aiNights = max(1, (int)($apiData['nights'] ?? $stayNightsCount));
    foreach ($recommendations as &$recRef) {
        $hasRecSvcs = is_array($recRef['recommended_services'] ?? null) && !empty($recRef['recommended_services']);
        $hasIncSvcs = is_array($recRef['included_services'] ?? null) && !empty($recRef['included_services']);
        if (!$hasRecSvcs && !$hasIncSvcs && !empty($recRef['hotel_id'])) {
            $svcEnrich = brRecommendServicesForCheckout(
                $db,
                (int)$recRef['hotel_id'],
                !empty($recRef['room_type_id']) ? (int)$recRef['room_type_id'] : null,
                $adults,
                $children,
                $aiNights,
                $tripType,
                $serviceNeedsList,
                $topKServices,
                $serviceBudget,
                $checkout,
                $roomsDisplay
            );
            if (!empty($svcEnrich['all_ranked'])) {
                $mappedSvcs = [];
                foreach (array_slice($svcEnrich['all_ranked'], 0, $topKServices) as $es) {
                    $mappedSvcs[] = [
                        'service_id'            => (int)$es['service_id'],
                        'service_name'          => (string)$es['service_name'],
                        'price_vnd'             => $es['price_vnd'],
                        'unit'                  => (string)($es['unit'] ?? ''),
                        'is_free'               => !empty($es['is_free']),
                        'pricing_type'          => !empty($es['is_free']) ? 'free' : 'paid',
                        'included_in_room_rate' => false,
                        'over_service_budget'   => !empty($es['over_service_budget']),
                        'suitability_score'     => (float)($es['score'] ?? 0),
                        'reason'                => (string)($es['reason'] ?? ''),
                    ];
                }
                $recRef['recommended_services'] = $mappedSvcs;
                $recRef['service_status']       = 'ok';
            }
            if (!empty($svcEnrich['included'])) {
                $recRef['included_services'] = $svcEnrich['included'];
            }
        }
    }
    unset($recRef);
}

// Lấy ảnh phòng & khách sạn thực tế + cấu hình giường + vai trò ảnh từ CSDL (bulk, 0 N+1)
$hotelImages = [];
$roomImages  = [];
$aiRoomBedsMap = [];
$aiImgRolesMap = [];
if (!empty($recommendations)) {
    $hIds = array_values(array_unique(array_map(static fn($x) => (int)$x['hotel_id'], $recommendations)));
    $rIds = array_values(array_unique(array_map(static fn($x) => (int)$x['room_type_id'], $recommendations)));
    foreach ($recommendations as $recTmp) {
        foreach ((array)($recTmp['rooms_allocated'] ?? $recTmp['bed_details'] ?? []) as $raTmp) {
            if (!empty($raTmp['room_type_id'])) {
                $rIds[] = (int)$raTmp['room_type_id'];
            }
        }
    }
    $rIds = array_values(array_unique(array_filter($rIds)));
    if (!empty($hIds)) {
        $phH = implode(',', array_fill(0, count($hIds), '?'));
        $stH = $db->prepare("SELECT Ma_Khach_San, Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San IN ($phH) AND La_Anh_Chinh = 1");
        $stH->execute($hIds);
        foreach ($stH->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hotelImages[(int)$row['Ma_Khach_San']] = $row['Duong_Dan_Anh'];
        }
    }
    if (!empty($rIds)) {
        $phR = implode(',', array_fill(0, count($rIds), '?'));
        $stR = $db->prepare("SELECT Ma_Loai_Phong, Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong IN ($phR) AND La_Anh_Chinh = 1");
        $stR->execute($rIds);
        foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roomImages[(int)$row['Ma_Loai_Phong']] = $row['Duong_Dan_Anh'];
        }
        $aiRoomMetaMap = [];
        try {
            $stRm = $db->prepare("SELECT Ma_Loai_Phong, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Gia_Tham_Khao_VND, Trang_Thai_Mo_Ban FROM LOAI_PHONG WHERE Ma_Loai_Phong IN ($phR)");
            $stRm->execute($rIds);
            foreach ($stRm->fetchAll(PDO::FETCH_ASSOC) as $rmRow) {
                $aiRoomMetaMap[(int)$rmRow['Ma_Loai_Phong']] = $rmRow;
            }
        } catch (Throwable $e) {
            $aiRoomMetaMap = [];
        }
        if (function_exists('boGetRoomBedConfigsBatch')) {
            $aiRoomBedsMap = boGetRoomBedConfigsBatch($db, $rIds);
        }
    }
    if (function_exists('boGetImageRolesBatch')) {
        $aiImgRolesMap = boGetImageRolesBatch($db, array_merge(array_values($hotelImages), array_values($roomImages)));
    }
}

$pageTitle = 'Gợi ý chỗ nghỉ phù hợp – ' . SITE_NAME;
$pageDesc  = 'Tìm phòng khách sạn, resort, biệt thự còn trống phù hợp theo điểm đến, ngày lưu trú, ngân sách và tiện nghi trên BookingOne.';
include 'includes/header.php';
include 'includes/navbar.php';
?>
<style>
.bo-ai-page{padding:24px 0 64px;background:var(--bo-bg,#F8FAFC);min-height:70vh}
.bo-ai-hero{margin-bottom:18px}
.bo-ai-hero h1{margin:0 0 6px;font-size:var(--bo-text-2xl,1.5rem);font-weight:800;color:var(--bo-text,#0F172A);display:flex;align-items:center;gap:10px;line-height:1.25}
.bo-ai-hero h1 i{color:var(--bo-primary,#0064D2)}
.bo-ai-hero p{margin:0;color:var(--bo-text-secondary,#475569);font-size:var(--bo-text-sm,0.875rem);line-height:1.55;max-width:780px}

.bo-ai-panel{background:var(--bo-surface,#FFFFFF);border:1px solid var(--bo-border,#E2E8F0);border-radius:var(--bo-radius-lg,12px);padding:20px;margin-bottom:18px;box-shadow:var(--bo-shadow-1)}
.bo-ai-step-block{padding-bottom:16px;margin-bottom:16px;border-bottom:1px solid var(--bo-border,#E2E8F0)}
.bo-ai-step-block:last-of-type{padding-bottom:0;margin-bottom:0;border-bottom:none}
.bo-ai-step-title{display:flex;align-items:center;gap:8px;font-size:13.5px;font-weight:700;color:var(--bo-text,#0F172A);margin-bottom:12px}
.bo-ai-step-num{width:24px;height:24px;border-radius:9999px;background:var(--bo-primary-soft,#EFF6FF);border:1px solid var(--bo-primary-border,#BFDBFE);color:var(--bo-primary,#0064D2);font-size:12px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}

.bo-ai-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px}
.bo-ai-grid > *{min-width:0}
.bo-ai-grid--dates{grid-template-columns:repeat(auto-fit,minmax(145px,1fr))}
#aiBtnUseGps{width:100%;max-width:100%;white-space:normal;text-align:center;line-height:1.3;padding:8px 12px;height:auto;min-height:40px}
.bo-ai-field label{display:block;font-size:12.5px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:5px}
.bo-ai-field input[type="text"],
.bo-ai-field input[type="number"],
.bo-ai-field input[type="date"],
.bo-ai-field select,
.bo-ai-field textarea{width:100%;min-height:40px;padding:8px 11px;border:1px solid var(--bo-border-strong,#CBD5E1);border-radius:var(--bo-radius-sm,6px);font-family:inherit;font-size:14px;color:var(--bo-text,#0F172A);background:#FFFFFF;box-sizing:border-box}
.bo-ai-field textarea{min-height:54px;resize:vertical}

.bo-ai-pill-group{display:flex;flex-wrap:wrap;gap:8px}
.bo-ai-pill-radio{position:relative;display:inline-flex;align-items:center;cursor:pointer}
.bo-ai-page{background:#F8FAFC;padding:0 0 48px}
.bo-ai-page .container{max-width:1120px}
.bo-planner-hero{background:linear-gradient(135deg,#EEF2FF 0%,#E0F2FE 52%,#F5F3FF 100%);border-bottom:1px solid #E2E8F0;padding:28px 0 32px;margin-bottom:24px}
.bo-planner-title{margin:0 0 18px;font-size:26px;font-weight:800;color:#0F172A;letter-spacing:-0.4px;display:flex;align-items:center;gap:10px}
.bo-planner-title i{color:#0194F3}
.bo-planner-card{background:#FFFFFF;border-radius:22px;padding:22px 24px;box-shadow:0 12px 32px rgba(15,23,42,0.08);border:1px solid rgba(255,255,255,0.9);display:grid;grid-template-columns:255px minmax(0,1fr);gap:24px;align-items:stretch;max-width:100%;box-sizing:border-box}
.bo-planner-aside{background:linear-gradient(180deg,#F5F3FF 0%,#EFF6FF 100%);border:1px solid #E0E7FF;border-radius:18px;padding:16px;display:flex;flex-direction:column;align-items:center;justify-content:space-between;gap:12px;text-align:center;min-width:0;max-width:100%}
.bo-planner-bubble{position:relative;background:#FFFFFF;border-radius:16px;padding:12px 14px;font-size:13px;font-weight:600;color:#1E3A8A;line-height:1.45;box-shadow:0 4px 12px rgba(37,99,235,0.08);width:100%}
.bo-planner-bubble::after{content:'';position:absolute;bottom:-7px;left:50%;transform:translateX(-50%);border-width:7px 7px 0;border-style:solid;border-color:#FFFFFF transparent transparent}

/* Animated Friendly Mascot (BookingOne Blue Bird) */
.bo-mascot-stage{position:relative;width:128px;height:124px;display:flex;align-items:center;justify-content:center;margin:2px auto}
.bo-mascot-svg{width:118px;height:118px;overflow:visible;animation:boMascotFloat 3.2s ease-in-out infinite;filter:drop-shadow(0 10px 14px rgba(1,148,243,0.22))}
.bo-mascot-wing-l{transform-origin:34px 72px;animation:boWingWaveL 2.8s ease-in-out infinite}
.bo-mascot-wing-r{transform-origin:86px 72px;animation:boWingWaveR 2.8s ease-in-out infinite}
.bo-mascot-eyes{transform-origin:60px 56px;animation:boEyeBlink 4.2s ease-in-out infinite}
.bo-mascot-star{transform-origin:102px 24px;animation:boStarTwinkle 2.2s ease-in-out infinite}
@keyframes boMascotFloat{0%,100%{transform:translateY(0)}50%{transform:translateY(-7px)}}
@keyframes boWingWaveL{0%,100%{transform:rotate(0deg)}45%{transform:rotate(12deg)}60%{transform:rotate(-4deg)}}
@keyframes boWingWaveR{0%,100%{transform:rotate(0deg)}45%{transform:rotate(-16deg)}60%{transform:rotate(6deg)}}
@keyframes boEyeBlink{0%,92%,100%{transform:scaleY(1)}96%{transform:scaleY(0.1)}}
@keyframes boStarTwinkle{0%,100%{transform:scale(1) rotate(0deg);opacity:1}50%{transform:scale(1.22) rotate(18deg);opacity:0.75}}

.bo-planner-scenarios{display:flex;flex-wrap:wrap;justify-content:center;gap:6px;width:100%}
.bo-wiz-sc-btn{display:inline-flex;align-items:center;gap:5px;padding:6px 10px;border-radius:9999px;border:1px solid #DBEAFE;background:#FFFFFF;color:#334155;font-size:12px;font-weight:700;cursor:pointer;transition:all 150ms ease}
.bo-wiz-sc-btn:hover{border-color:#0194F3;color:#0194F3;background:#F0F9FF}
.bo-wiz-sc-btn.is-active{background:#0194F3;border-color:#0194F3;color:#FFFFFF;box-shadow:0 3px 10px rgba(1,148,243,0.25)}
.bo-wiz-sc-btn i{font-size:11.5px}

.bo-planner-form-col{display:flex;flex-direction:column;gap:14px;min-width:0}
.bo-planner-row{display:flex;flex-direction:column;gap:7px}
.bo-planner-row-head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 8px;font-size:12.5px;font-weight:700;color:#334155}
.bo-planner-row-head > span{white-space:normal;min-width:0;line-height:1.35}
.bo-planner-row-head i{color:#0194F3;margin-right:4px}
.bo-planner-pill-row{display:flex;flex-wrap:wrap;gap:6px}
.bo-ai-preset-btn{display:inline-flex;align-items:center;gap:5px;min-height:30px;padding:0 11px;border-radius:9999px;border:1px solid #E2E8F0;background:#F8FAFC;color:#334155;font-size:12px;font-weight:600;cursor:pointer;transition:all 140ms ease}
.bo-ai-preset-btn:hover{border-color:#7DD3FC;background:#F0F9FF;color:#0369A1}
.bo-ai-preset-btn.is-active{background:#E0F2FE;border-color:#0194F3;color:#0369A1;font-weight:700}

.bo-planner-inputs-2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.bo-planner-inputs-3{display:grid;grid-template-columns:1fr 1fr 0.75fr;gap:10px}
.bo-planner-inputs-4{display:grid;grid-template-columns:0.85fr 0.85fr 1.25fr 1fr;gap:10px}
.bo-planner-field{display:flex;flex-direction:column;gap:4px;min-width:0}
.bo-planner-field label{font-size:11.5px;font-weight:700;color:#475569}
.bo-planner-field input,.bo-planner-field select{width:100%;max-width:100%;min-width:0;height:40px;padding:0 11px;border:1px solid #CBD5E1;border-radius:11px;font-size:13.5px;font-weight:600;color:#0F172A;background:#FFFFFF;box-sizing:border-box;text-overflow:ellipsis}
.bo-planner-field input:focus,.bo-planner-field select:focus{outline:none;border-color:#0194F3;box-shadow:0 0 0 3px rgba(1,148,243,0.12)}
.bo-num-stepper{display:flex;align-items:center;border:1px solid #CBD5E1;border-radius:11px;overflow:hidden;height:40px;background:#FFFFFF}
.bo-num-stepper button{width:32px;height:100%;border:0;background:#F8FAFC;color:#0F172A;font-size:15px;font-weight:700;cursor:pointer;flex-shrink:0}
.bo-num-stepper button:hover{background:#E0F2FE;color:#0194F3}
.bo-num-stepper input{border:0 !important;border-radius:0 !important;text-align:center;padding:0 2px !important;height:100% !important;box-shadow:none !important;min-width:0}

.bo-ai-pill-radio{display:inline-flex;align-items:center;cursor:pointer;position:relative}
.bo-ai-pill-radio input{position:absolute;opacity:0;width:1px;height:1px;pointer-events:none}
.bo-ai-pill-radio span{display:inline-flex;align-items:center;gap:5px;min-height:31px;padding:0 11px;border-radius:9999px;border:1px solid #E2E8F0;background:#FFFFFF;color:#334155;font-size:12px;font-weight:600;transition:all 140ms ease}
.bo-ai-pill-radio input:checked + span{background:#E0F2FE;border-color:#0194F3;color:#0369A1;font-weight:700}

.bo-wiz-hint-banner{display:none;padding:8px 12px;border-radius:10px;background:#F0F9FF;border:1px solid #BAE6FD;color:#0369A1;font-size:12px;font-weight:600;align-items:center;gap:7px}
.bo-wiz-hint-banner.is-show{display:flex}
.bo-ctx-box{background:#F8FAFC;border:1.5px dashed #CBD5E1;border-radius:14px;padding:12px 14px;transition:all 180ms ease}
.bo-ctx-box.is-active{background:#F0F9FF;border-style:solid;border-color:#7DD3FC}
.bo-ctx-empty{font-size:12.5px;color:#64748B;display:flex;align-items:center;gap:8px;margin:0}
.bo-ctx-empty i{color:#0194F3}
.bo-ctx-group-title{font-size:12px;font-weight:800;color:#0369A1;margin:0 0 8px;display:flex;align-items:center;gap:6px}
.bo-ctx-sub-lbl{font-size:11.5px;font-weight:700;color:#475569;margin:8px 0 5px}
.bo-field-highlight{border-color:#0194F3 !important;box-shadow:0 0 0 3px rgba(1,148,243,0.14) !important;background:#F0F9FF !important}

.bo-planner-cta-row{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-top:2px}
.bo-wiz-cta-btn{flex:1;min-width:220px;display:inline-flex;align-items:center;justify-content:center;gap:8px;height:46px;padding:0 24px;border-radius:9999px;border:0;background:linear-gradient(90deg,#0194F3 0%,#4F46E5 100%);color:#FFFFFF;font-size:15px;font-weight:800;cursor:pointer;box-shadow:0 8px 20px rgba(37,99,235,0.28);transition:transform 150ms ease,box-shadow 150ms ease}
.bo-wiz-cta-btn:hover{transform:translateY(-1px);box-shadow:0 10px 24px rgba(37,99,235,0.36);color:#FFFFFF}
.bo-planner-reset{display:inline-flex;align-items:center;gap:5px;height:46px;padding:0 16px;border-radius:9999px;border:1px solid #CBD5E1;background:#FFFFFF;color:#475569;font-size:13px;font-weight:700;text-decoration:none}
.bo-planner-reset:hover{background:#F1F5F9;color:#0F172A}

.bo-planner-more{border-top:1px dashed #E2E8F0;padding-top:10px}
.bo-planner-more > summary{cursor:pointer;font-size:12.5px;font-weight:700;color:#0194F3;list-style:none;display:inline-flex;align-items:center;gap:6px}
.bo-planner-more > summary::-webkit-details-marker{display:none}
.bo-planner-more__body{margin-top:12px;display:flex;flex-direction:column;gap:12px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:12px 14px}

@media (max-width: 960px){
  .bo-planner-card{grid-template-columns:minmax(0,1fr);padding:16px}
  .bo-planner-inputs-3,.bo-planner-inputs-4{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media (max-width: 560px){
  .bo-planner-title{font-size:20px}
  .bo-planner-card{padding:14px;border-radius:16px}
  .bo-planner-inputs-2,.bo-planner-inputs-3,.bo-planner-inputs-4{grid-template-columns:minmax(0,1fr)}
  .bo-wiz-cta-btn{min-width:0;width:100%}
  .bo-planner-reset{width:100%;justify-content:center}
}

.bo-ai-quick-describe{background:var(--bo-primary-soft,#EFF6FF);border:1px solid var(--bo-primary-border,#BFDBFE);border-radius:var(--bo-radius-md,8px);padding:12px 14px;margin-top:12px}
.bo-ai-advanced{margin-top:14px;border:1px solid var(--bo-border,#E2E8F0);border-radius:var(--bo-radius-md,8px);background:var(--bo-bg,#F8FAFC)}
.bo-ai-advanced > summary{padding:11px 14px;cursor:pointer;font-size:13.5px;font-weight:700;color:var(--bo-text,#0F172A);display:flex;align-items:center;justify-content:space-between;gap:8px;list-style:none}
.bo-ai-advanced > summary::-webkit-details-marker{display:none}
.bo-ai-advanced__body{padding:14px;border-top:1px solid var(--bo-border,#E2E8F0);background:#FFFFFF;border-radius:0 0 var(--bo-radius-md,8px) var(--bo-radius-md,8px)}

.bo-ai-submit-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-top:16px;padding-top:14px;border-top:1px solid var(--bo-border,#E2E8F0)}

.bo-ai-active-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;background:#FFFFFF;border:1px solid var(--bo-border,#E2E8F0);border-radius:var(--bo-radius-md,8px);padding:10px 14px;margin-bottom:14px}
.bo-ai-chip{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:9999px;background:var(--bo-surface-subtle,#F1F5F9);border:1px solid var(--bo-border,#E2E8F0);color:var(--bo-text,#0F172A);font-size:12.5px;font-weight:600}
.bo-ai-chip a{color:var(--bo-text-muted,#64748B);text-decoration:none;margin-left:2px;font-weight:700}
.bo-ai-chip a:hover{color:var(--bo-danger,#B91C1C)}

.bo-ai-market-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;background:#FFFFFF;border:1px solid var(--bo-border,#E2E8F0);border-left:3px solid var(--bo-primary,#0064D2);border-radius:var(--bo-radius-md,8px);padding:10px 14px;margin-bottom:16px;font-size:13px;color:var(--bo-text-secondary,#475569)}

.bo-ai-card{display:grid;grid-template-columns:256px minmax(0,1fr);gap:18px;background:#FFFFFF;border:1px solid var(--bo-border,#E2E8F0);border-radius:var(--bo-radius-lg,12px);padding:14px;box-shadow:var(--bo-shadow-1);align-items:start}
.bo-ai-card--warn{border-color:var(--bo-warning-border,#FDE68A)}
.bo-ai-card__media{position:relative;width:100%;aspect-ratio:4 / 3;overflow:hidden;border-radius:var(--bo-radius-md,8px);background:var(--bo-surface-subtle,#F1F5F9);margin:0 !important}
.bo-ai-card__media > img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:center;display:block}
.bo-ai-card__rank{position:absolute;top:10px;left:10px;background:var(--bo-primary,#0064D2);color:#FFFFFF;font-size:12px;font-weight:700;padding:4px 10px;border-radius:9999px;box-shadow:0 2px 6px rgba(15,23,42,0.18)}
.bo-ai-card__body{min-width:0;display:flex;flex-direction:column;gap:10px}
.bo-ai-card__top{display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:12px}
.bo-ai-card__meta{font-size:12.5px;color:var(--bo-primary,#0064D2);font-weight:600;display:flex;align-items:center;flex-wrap:wrap;gap:6px}
.bo-ai-card__title{margin:4px 0 0;font-size:18px;font-weight:700;color:var(--bo-text,#0F172A);line-height:1.3}
.bo-ai-card__title a{color:inherit;text-decoration:none}
.bo-ai-card__title a:hover{color:var(--bo-primary,#0064D2)}
.bo-ai-card__price-col{text-align:right;flex-shrink:0}
.bo-ai-card__price-total{font-size:20px;font-weight:800;color:var(--bo-cta-text,#C2410C);font-variant-numeric:tabular-nums;white-space:nowrap}
.bo-ai-card__price-sub{font-size:12px;color:var(--bo-text-muted,#64748B);display:block;margin-top:2px;font-variant-numeric:tabular-nums}

.bo-ai-facts{display:flex;flex-wrap:wrap;gap:6px}
.bo-ai-fact{display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:6px;font-size:12.5px;font-weight:600;background:var(--bo-surface-subtle,#F1F5F9);color:var(--bo-text-secondary,#475569);border:1px solid var(--bo-border,#E2E8F0)}
.bo-ai-fact--ok{background:var(--bo-success-bg,#F0FDF4);border-color:var(--bo-success-border,#BBF7D0);color:var(--bo-success,#15803D)}
.bo-ai-fact--info{background:var(--bo-primary-soft,#EFF6FF);border-color:var(--bo-primary-border,#BFDBFE);color:var(--bo-primary,#0064D2)}
.bo-ai-fact--warn{background:var(--bo-warning-bg,#FFFBEB);border-color:var(--bo-warning-border,#FDE68A);color:var(--bo-warning,#B45309)}

.bo-ai-svc-box{border:1px solid var(--bo-border,#E2E8F0);border-radius:var(--bo-radius-md,8px);padding:11px 13px;background:var(--bo-bg,#F8FAFC)}
.bo-ai-svc-box--included{background:#F5F3FF;border-color:#DDD6FE}
.bo-ai-svc-row{display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:10px;background:#FFFFFF;border:1px solid var(--bo-border,#E2E8F0);border-radius:var(--bo-radius-sm,6px);padding:8px 10px;font-size:13px;cursor:pointer}
.bo-ai-svc-row.is-selected{border-color:var(--bo-primary,#0064D2);background:var(--bo-primary-soft,#EFF6FF)}

.bo-ai-relax-list{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin-top:14px}
.bo-ai-relax-pill{display:inline-flex;align-items:center;gap:6px;min-height:38px;padding:0 14px;border-radius:9999px;background:#FFFFFF;border:1.5px solid var(--bo-primary,#0064D2);color:var(--bo-primary,#0064D2);font-size:13px;font-weight:700;text-decoration:none;transition:all var(--bo-transition,160ms ease)}
.bo-ai-relax-pill:hover{background:var(--bo-primary,#0064D2);color:#FFFFFF}

.bo-ai-card__footer{display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:10px;padding-top:8px;border-top:1px solid var(--bo-border,#E2E8F0)}

@media (max-width: 960px) {
    .bo-ai-grid:not(.bo-ai-grid--dates){grid-template-columns:repeat(2,minmax(0,1fr))}
}

@media (max-width: 768px) {
    .bo-ai-card{grid-template-columns:1fr;gap:12px;padding:12px}
    .bo-ai-card__media{width:100%;max-height:none !important;aspect-ratio:4 / 3;height:auto !important}
    .bo-ai-card__price-col{text-align:left}
    .bo-ai-panel{padding:14px}
    .bo-ai-submit-bar .bo-btn{width:100%;min-height:44px}
    .bo-ai-card__footer{flex-direction:column;align-items:stretch}
    .bo-ai-card__footer .bo-btn{width:100%;min-height:44px}
    .bo-ai-relax-pill{min-height:44px}
}

@media (max-width: 560px) {
    .bo-ai-grid:not(.bo-ai-grid--dates){grid-template-columns:1fr}
}
</style>

<div class="bo-ai-page">
<?php
$quickCities = ['Vũng Tàu', 'TP. Hồ Chí Minh', 'Đà Nẵng', 'Đà Lạt', 'Nha Trang', 'Hà Nội', 'Phú Quốc', 'Bình Dương'];
$quickAmenityCards = [
    15 => ['label' => 'Ban công / View đẹp', 'icon' => 'fa-mountain-sun'],
    7  => ['label' => 'Gần biển',            'icon' => 'fa-umbrella-beach'],
    2  => ['label' => 'Hồ bơi',              'icon' => 'fa-water-ladder'],
    8  => ['label' => 'Bữa sáng',            'icon' => 'fa-mug-hot'],
    3  => ['label' => 'Bãi đỗ xe',           'icon' => 'fa-square-parking'],
    1  => ['label' => 'Wifi miễn phí',       'icon' => 'fa-wifi'],
    20 => ['label' => 'Bàn làm việc',        'icon' => 'fa-laptop'],
    9  => ['label' => 'Phòng gia đình',      'icon' => 'fa-people-roof'],
];
$quickServiceChips = ['Bữa sáng', 'Bãi đỗ xe', 'Đưa đón sân bay', 'Giặt ủi', 'Spa'];
$activeServiceNeedsLow = array_map(static fn($s) => mb_strtolower(trim($s), 'UTF-8'), $serviceNeedsList);
$aiBudgetScopeOptions = function_exists('boGetBudgetScopeCatalog')
    ? boGetBudgetScopeCatalog()
    : [
        'per_night_total' => ['label' => 'Tổng mỗi đêm', 'unit_vi' => '/đêm'],
        'per_room_night'  => ['label' => 'Mỗi phòng / đêm', 'unit_vi' => '/phòng/đêm'],
        'total_stay'      => ['label' => 'Cả kỳ nghỉ', 'unit_vi' => ' cả kỳ nghỉ'],
    ];
?>

<!-- ═══ KHỐI TRỢ LÝ GỢI Ý GỌN ĐẸP KIỂU TRAVELOKA ═══ -->
<section class="bo-planner-hero" id="aiCriteriaFormSection" aria-label="Trợ lý gợi ý chỗ nghỉ">
    <div class="container">
        <h1 class="bo-planner-title">
            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
            <span>Trợ lý gợi ý chỗ nghỉ thông minh</span>
        </h1>

        <form method="GET" action="<?= BASE_URL ?>goi-y-khach-san.php#aiResultsSection" id="aiRecommendationForm" class="bo-planner-card" autocomplete="off">
            <input type="hidden" name="submitted"     value="1">
            <input type="hidden" name="dest_lat"      id="ai_dest_lat"    value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_lat']) : '' ?>">
            <input type="hidden" name="dest_lng"      id="ai_dest_lng"    value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_lng']) : '' ?>">
            <input type="hidden" name="dest_place"    id="ai_dest_place"  value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_place']) : '' ?>">
            <input type="hidden" name="dest_source"   id="ai_dest_source" value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_source']) : '' ?>">
            <input type="hidden" name="manual_dates"  id="ai_manual_dates"  value="<?= $manualDatesFlag ? '1' : '0' ?>">
            <input type="hidden" name="manual_guests" id="ai_manual_guests" value="<?= $manualGuestsFlag ? '1' : '0' ?>">
            <input type="hidden" name="strict_budget" id="ai_strict_budget_hidden" value="<?= $strictBudget ? '1' : '0' ?>">
            <input type="hidden" name="bookable_only" id="ai_bookable_only_hidden" value="<?= $bookableOnly ? '1' : '0' ?>">
            <input type="hidden" id="ai_trip_type" name="trip_type" value="<?= e($tripType) ?>">
            <input type="hidden" id="ai_service_needs" name="service_needs" value="<?= e($serviceNeedsText) ?>">
            <input type="hidden" name="bed_mode" id="ai_bed_mode_hidden" value="<?= e($bedMode === 'required' && !empty($bedTypes) ? 'required' : 'preferred') ?>">

            <!-- CỘT TRÁI: LINH VẬT CHUYỂN ĐỘNG THÂN THIỆN & CHỌN NHANH PHONG CÁCH -->
            <aside class="bo-planner-aside">
                <div class="bo-planner-bubble" id="boMascotSpeech">
                    Rất vui được gặp bạn! Tôi là <strong>Boo</strong>, trợ lý gợi ý của BookingOne. Hãy nhập hoặc chọn nhu cầu chuyến đi của bạn nhé!
                </div>

                <!-- Linh vật chú chim xanh du lịch chuyển động mượt (SVG thuần, 0 ảnh ngoài) -->
                <div class="bo-mascot-stage" aria-hidden="true">
                    <svg class="bo-mascot-svg" viewBox="0 0 120 120" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <defs>
                            <radialGradient id="booBodyGrad" cx="42%" cy="32%" r="68%">
                                <stop offset="0%" stop-color="#60C5FF"/>
                                <stop offset="55%" stop-color="#1E88E5"/>
                                <stop offset="100%" stop-color="#4338CA"/>
                            </radialGradient>
                            <linearGradient id="booWingGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#38BDF8"/>
                                <stop offset="100%" stop-color="#3B82F6"/>
                            </linearGradient>
                            <linearGradient id="booStarGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#C084FC"/>
                                <stop offset="100%" stop-color="#38BDF8"/>
                            </linearGradient>
                        </defs>
                        <!-- Ngôi sao lấp lánh -->
                        <path class="bo-mascot-star" d="M102 12 L105 20 L113 23 L105 26 L102 34 L99 26 L91 23 L99 20 Z" fill="url(#booStarGrad)"/>
                        <!-- Cánh trái & phải vẫy nhẹ -->
                        <ellipse class="bo-mascot-wing-l" cx="24" cy="76" rx="13" ry="20" transform="rotate(20 24 76)" fill="url(#booWingGrad)"/>
                        <ellipse class="bo-mascot-wing-r" cx="96" cy="74" rx="13" ry="20" transform="rotate(-24 96 74)" fill="url(#booWingGrad)"/>
                        <!-- Thân tròn 3D -->
                        <rect x="26" y="26" width="68" height="74" rx="34" fill="url(#booBodyGrad)"/>
                        <!-- Bụng sáng nhẹ -->
                        <ellipse cx="60" cy="83" rx="22" ry="13" fill="#93C5FD" fill-opacity="0.35"/>
                        <!-- Vùng mặt trắng mềm -->
                        <path d="M36 55 C36 42 46 36 54 39 C58 40 62 40 66 39 C74 36 84 42 84 55 C84 68 74 75 60 75 C46 75 36 68 36 55 Z" fill="#FFFFFF"/>
                        <!-- Mắt chớp tự nhiên -->
                        <g class="bo-mascot-eyes">
                            <ellipse cx="49" cy="54" rx="5.2" ry="6.2" fill="#0F172A"/>
                            <circle cx="50.8" cy="52" r="2" fill="#FFFFFF"/>
                            <ellipse cx="71" cy="54" rx="5.2" ry="6.2" fill="#0F172A"/>
                            <circle cx="72.8" cy="52" r="2" fill="#FFFFFF"/>
                        </g>
                        <!-- Má hồng dễ thương -->
                        <ellipse cx="40" cy="62" rx="4.5" ry="2.6" fill="#FDA4AF" fill-opacity="0.6"/>
                        <ellipse cx="80" cy="62" rx="4.5" ry="2.6" fill="#FDA4AF" fill-opacity="0.6"/>
                        <!-- Mỏ nhỏ -->
                        <path d="M55 60 C55 58 65 58 65 60 C65 64 62 68 60 68 C58 68 55 64 55 60 Z" fill="#0F172A"/>
                        <ellipse cx="60" cy="60.5" rx="2.8" ry="1.1" fill="#475569"/>
                        <!-- Chân nhỏ -->
                        <ellipse cx="47" cy="102" rx="8" ry="4" fill="#1D4ED8"/>
                        <ellipse cx="73" cy="102" rx="8" ry="4" fill="#1D4ED8"/>
                    </svg>
                </div>

                <div style="font-size:12px;color:#475569;line-height:1.45;padding:0 4px">
                    <strong style="color:#0369A1">Mẹo nhanh:</strong> Chọn kiểu chuyến đi bên cạnh để Boo mở sẵn đúng bộ tiện nghi &amp; dịch vụ phù hợp nhất!
                </div>
            </aside>

            <!-- CỘT PHẢI: GIAO DIỆN NHẬP LINH HOẠT KHÔNG GIỚI HẠN + KỊCH BẢN ĐỘNG -->
            <div class="bo-planner-form-col">
                <!-- 0. Chọn kiểu chuyến đi nổi bật ngay đầu form -->
                <div class="bo-planner-row">
                    <div class="bo-planner-row-head">
                        <span><i class="fa-solid fa-compass"></i> Bạn đi chuyến này theo kiểu nào? (bấm chọn để mở đúng tiện nghi &amp; dịch vụ)</span>
                    </div>
                    <div class="bo-planner-pill-row" role="group" aria-label="Mục đích chuyến đi">
                        <button type="button" class="bo-wiz-sc-btn <?= $tripType === 'nghi_duong' ? 'is-active' : '' ?>" data-scenario="nghi_duong" style="padding:8px 14px;font-size:13px">
                            <i class="fa-solid fa-umbrella-beach"></i> Du lịch nghỉ dưỡng
                        </button>
                        <button type="button" class="bo-wiz-sc-btn <?= $tripType === 'cong_tac' ? 'is-active' : '' ?>" data-scenario="cong_tac" style="padding:8px 14px;font-size:13px">
                            <i class="fa-solid fa-briefcase"></i> Đi công tác
                        </button>
                        <button type="button" class="bo-wiz-sc-btn <?= $tripType === 'gia_dinh' ? 'is-active' : '' ?>" data-scenario="gia_dinh" style="padding:8px 14px;font-size:13px">
                            <i class="fa-solid fa-people-roof"></i> Gia đình / Đoàn
                        </button>
                        <button type="button" class="bo-wiz-sc-btn <?= $tripType === 'cap_doi' ? 'is-active' : '' ?>" data-scenario="cap_doi" style="padding:8px 14px;font-size:13px">
                            <i class="fa-solid fa-heart"></i> Cặp đôi
                        </button>
                        <button type="button" class="bo-wiz-sc-btn <?= $tripType === 'nhom_ban' ? 'is-active' : '' ?>" data-scenario="nhom_ban" style="padding:8px 14px;font-size:13px">
                            <i class="fa-solid fa-users"></i> Nhóm bạn
                        </button>
                    </div>
                </div>
                <!-- 1. Điểm đến & Khu vực gần nơi công tác/du lịch -->
                <div class="bo-planner-row">
                    <div class="bo-planner-row-head">
                        <span><i class="fa-solid fa-location-dot"></i> Điểm đến &amp; Vị trí mong muốn</span>
                        <button type="button" id="aiBtnUseGps" style="border:0;background:transparent;color:#0194F3;font-size:12px;font-weight:700;cursor:pointer">
                            <i class="fa-solid fa-location-crosshairs"></i> Gần vị trí của tôi
                        </button>
                    </div>
                    <div class="bo-planner-inputs-2">
                        <div class="bo-planner-field">
                            <label for="ai_city">Tỉnh / Thành phố</label>
                            <select id="ai_city" name="city">
                                <option value="" <?= $city === '' ? 'selected' : '' ?>>Toàn quốc (Tất cả tỉnh thành)</option>
                                <?php foreach ($danhSachTinhThanh as $tt):
                                    $ttLabel = (string)$tt['Ten_Tinh_Thanh'];
                                ?>
                                <option value="<?= e($ttLabel) ?>" <?= $city === $ttLabel ? 'selected' : '' ?>><?= e($ttLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="bo-planner-field">
                            <label for="ai_landmark_slug">Gần địa danh / nơi công tác (tùy chọn)</label>
                            <select id="ai_landmark_slug" name="landmark_slug">
                                <option value="" <?= $aiLandmarkSlug === '' ? 'selected' : '' ?>>-- Không giới hạn khu vực --</option>
                                <?php foreach ($aiLandmarksByRegion as $regName => $regLandmarks): ?>
                                <optgroup label="<?= e($regName) ?>">
                                    <?php foreach ($regLandmarks as $lmOpt): ?>
                                    <option value="<?= e((string)$lmOpt['Slug']) ?>"
                                            data-lat="<?= e((string)$lmOpt['Vi_Do']) ?>"
                                            data-lng="<?= e((string)$lmOpt['Kinh_Do']) ?>"
                                            data-radius="<?= e((string)$lmOpt['Ban_Kinh_Mac_Dinh_Km']) ?>"
                                            data-city="<?= e((string)($lmOpt['Ten_Tinh_Thanh'] ?? $regName)) ?>"
                                            data-region="<?= e($regName) ?>"
                                            <?= $aiLandmarkSlug === (string)$lmOpt['Slug'] ? 'selected' : '' ?>>
                                        <?= e((string)$lmOpt['Ten_Dia_Danh']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="bo-planner-pill-row">
                        <?php foreach (['Vũng Tàu', 'TP. Hồ Chí Minh', 'Đà Nẵng', 'Đà Lạt', 'Nha Trang', 'Hà Nội', 'Phú Quốc', 'Bình Dương'] as $qc): ?>
                        <button type="button" class="bo-ai-preset-btn <?= $city === $qc ? 'is-active' : '' ?>" data-city-preset="<?= e($qc) ?>"><?= e($qc) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <div id="aiGpsStatus" role="status" aria-live="polite" style="display:none;font-size:12px;color:#0194F3;font-weight:600"></div>
                </div>

                <!-- 2. Ngày nhận/trả phòng & Số đêm nhập tự do (1–30 đêm) -->
                <div class="bo-planner-row">
                    <div class="bo-planner-row-head">
                        <span><i class="fa-regular fa-calendar"></i> Thời gian lưu trú (chọn ngày hoặc nhập số đêm tùy ý)</span>
                        <span id="aiNightsBadge" style="color:#0194F3;font-weight:800"><?= (int)$stayNightsCount ?> đêm</span>
                    </div>
                    <div class="bo-planner-inputs-3">
                        <div class="bo-planner-field">
                            <label for="ai_checkin">Ngày nhận phòng</label>
                            <input type="date" id="ai_checkin" name="checkin" value="<?= e($checkin) ?>" min="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="bo-planner-field">
                            <label for="ai_checkout">Ngày trả phòng</label>
                            <input type="date" id="ai_checkout" name="checkout" value="<?= e($checkout) ?>" min="<?= date('Y-m-d', strtotime($checkin . ' +1 day')) ?>" required>
                        </div>
                        <div class="bo-planner-field">
                            <label for="ai_nights_input">Số đêm (1–30)</label>
                            <div class="bo-num-stepper">
                                <button type="button" data-num-step="-1" data-num-target="ai_nights_input" aria-label="Giảm số đêm">−</button>
                                <input type="number" id="ai_nights_input" min="1" max="30" value="<?= (int)$stayNightsCount ?>">
                                <button type="button" data-num-step="1" data-num-target="ai_nights_input" aria-label="Tăng số đêm">+</button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3. Số khách (nhập tự do 1–50) & Ngân sách (nhập tự do bất kỳ số tiền nào) -->
                <div class="bo-planner-row">
                    <div class="bo-planner-row-head">
                        <span><i class="fa-solid fa-users"></i> Số khách &amp; Ngân sách tối đa (nhập tự do không giới hạn)</span>
                    </div>
                    <div class="bo-planner-inputs-4">
                        <div class="bo-planner-field">
                            <label for="ai_adults">Người lớn</label>
                            <div class="bo-num-stepper">
                                <button type="button" data-num-step="-1" data-num-target="ai_adults" aria-label="Giảm người lớn">−</button>
                                <input type="number" id="ai_adults" name="adults" min="1" max="50" value="<?= (int)$adults ?>" required>
                                <button type="button" data-num-step="1" data-num-target="ai_adults" aria-label="Tăng người lớn">+</button>
                            </div>
                        </div>
                        <div class="bo-planner-field">
                            <label for="ai_children">Trẻ em</label>
                            <div class="bo-num-stepper">
                                <button type="button" data-num-step="-1" data-num-target="ai_children" aria-label="Giảm trẻ em">−</button>
                                <input type="number" id="ai_children" name="children" min="0" max="20" value="<?= (int)$children ?>">
                                <button type="button" data-num-step="1" data-num-target="ai_children" aria-label="Tăng trẻ em">+</button>
                            </div>
                        </div>
                        <div class="bo-planner-field">
                            <label for="ai_budget">Ngân sách tối đa (VNĐ)</label>
                            <input type="number" id="ai_budget" name="budget" min="100000" step="50000"
                                   placeholder="Để trống = không giới hạn"
                                   value="<?= $budget !== null ? e((string)(int)$budget) : '' ?>">
                        </div>
                        <div class="bo-planner-field">
                            <label for="ai_budget_scope">Tính ngân sách theo</label>
                            <select id="ai_budget_scope" name="budget_scope">
                                <?php foreach ($aiBudgetScopeOptions as $bsKey => $bsMeta): ?>
                                <option value="<?= e($bsKey) ?>" <?= $budgetScope === $bsKey ? 'selected' : '' ?>><?= e((string)$bsMeta['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- 4. Khối thích ứng động theo kiểu chuyến đi (chỉ hiện đúng tiện nghi & dịch vụ phù hợp thao tác) -->
                <div class="bo-ctx-box <?= $tripType !== '' ? 'is-active' : '' ?>" id="boCtxDynamicBox">
                    <p class="bo-ctx-empty" id="boCtxEmptyHint" style="<?= $tripType !== '' ? 'display:none' : '' ?>">
                        <i class="fa-solid fa-hand-point-up" aria-hidden="true"></i>
                        <span>Bấm chọn 1 kiểu chuyến đi ở hàng trên cùng (<strong>Du lịch nghỉ dưỡng, Đi công tác, Gia đình / Đoàn, Cặp đôi, Nhóm bạn</strong>) để trợ lý Boo mở đúng tiện nghi &amp; dịch vụ phù hợp nhất!</span>
                    </p>
                    <div id="boCtxContent" style="<?= $tripType === '' ? 'display:none' : '' ?>">
                        <div class="bo-ctx-group-title" id="boCtxTitle">
                            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                            <span id="boCtxTitleText">Gợi ý tiêu chí &amp; dịch vụ phù hợp cho chuyến đi của bạn</span>
                        </div>
                        <div class="bo-ctx-sub-lbl">Tiện nghi &amp; yêu cầu phòng nên chọn:</div>
                        <div class="bo-planner-pill-row" id="boCtxAmenitiesRow">
                            <?php
                            $allCtxAmenities = [
                                15 => ['label' => 'Ban công / View đẹp', 'icon' => 'fa-mountain-sun',   'ctx' => 'nghi_duong cap_doi'],
                                7  => ['label' => 'Gần biển',            'icon' => 'fa-umbrella-beach', 'ctx' => 'nghi_duong cap_doi'],
                                2  => ['label' => 'Hồ bơi',              'icon' => 'fa-water-ladder',   'ctx' => 'nghi_duong gia_dinh nhom_ban'],
                                16 => ['label' => 'Bồn tắm nằm',         'icon' => 'fa-bath',           'ctx' => 'nghi_duong cap_doi'],
                                10 => ['label' => 'Spa thư giãn',        'icon' => 'fa-spa',            'ctx' => 'nghi_duong cap_doi'],
                                1  => ['label' => 'Wifi tốc độ cao',     'icon' => 'fa-wifi',           'ctx' => 'cong_tac nhom_ban'],
                                20 => ['label' => 'Bàn làm việc',        'icon' => 'fa-laptop',         'ctx' => 'cong_tac'],
                                6  => ['label' => 'Lễ tân 24h',          'icon' => 'fa-bell-concierge', 'ctx' => 'cong_tac'],
                                3  => ['label' => 'Bãi đỗ xe',           'icon' => 'fa-square-parking', 'ctx' => 'cong_tac gia_dinh nhom_ban'],
                                9  => ['label' => 'Phòng gia đình',      'icon' => 'fa-people-roof',    'ctx' => 'gia_dinh'],
                                8  => ['label' => 'Có bữa sáng',         'icon' => 'fa-mug-hot',        'ctx' => 'nghi_duong cong_tac gia_dinh'],
                            ];
                            foreach ($allCtxAmenities as $amId => $amMeta):
                                $amName = $tienNghiById[$amId] ?? $amMeta['label'];
                                $isAmChecked = in_array($amId, $prefAmenityTokens, true) || in_array($amName, $prefAmenityTokens, true);
                                $isAmVisible = ($tripType !== '' && str_contains($amMeta['ctx'], $tripType)) || $isAmChecked;
                            ?>
                            <label class="bo-ai-pill-radio bo-ctx-item" data-ctx="<?= e($amMeta['ctx']) ?>" style="<?= $isAmVisible ? '' : 'display:none' ?>">
                                <input type="checkbox" class="bo-wiz-am-cb" name="preferred_amenities[]" value="<?= (int)$amId ?>" <?= $isAmChecked ? 'checked' : '' ?> <?= $isAmVisible ? '' : 'disabled' ?>>
                                <span><i class="fa-solid <?= e($amMeta['icon']) ?>"></i> <?= e($amMeta['label']) ?></span>
                            </label>
                            <?php endforeach; ?>

                            <?php
                            $ctxBeds = [
                                'connecting' => ['label' => 'Phòng gần nhau / thông nhau', 'ctx' => 'gia_dinh nhom_ban'],
                                'family'     => ['label' => 'Phòng gia đình rộng',          'ctx' => 'gia_dinh'],
                                'king'       => ['label' => 'Giường King',                  'ctx' => 'cap_doi'],
                                'twin'       => ['label' => '2 giường đơn tách',            'ctx' => 'nhom_ban cong_tac'],
                            ];
                            if (!empty($aiBedCatalog)):
                                foreach ($ctxBeds as $bKey => $bInfo):
                                    if (!isset($aiBedCatalog[$bKey])) continue;
                                    $isBedSel = in_array($bKey, $bedTypes, true);
                                    $isBedVis = ($tripType !== '' && str_contains($bInfo['ctx'], $tripType)) || $isBedSel;
                            ?>
                            <label class="bo-ai-pill-radio bo-ctx-item" data-ctx="<?= e($bInfo['ctx']) ?>" style="<?= $isBedVis ? '' : 'display:none' ?>">
                                <input type="checkbox" class="bo-wiz-bed-cb" name="bed_types[]" value="<?= e($bKey) ?>" <?= $isBedSel ? 'checked' : '' ?> <?= $isBedVis ? '' : 'disabled' ?>>
                                <span><i class="fa-solid fa-bed"></i> <?= e($bInfo['label']) ?></span>
                            </label>
                            <?php endforeach; endif; ?>
                        </div>

                        <div class="bo-ctx-sub-lbl">Dịch vụ đi kèm phù hợp (bấm để hệ tư vấn ưu tiên gợi ý):</div>
                        <div class="bo-planner-pill-row" id="boCtxServicesRow">
                            <?php
                            $ctxServices = [
                                'Bữa sáng'        => 'nghi_duong cong_tac gia_dinh cap_doi nhom_ban',
                                'Giặt ủi'         => 'cong_tac',
                                'Đưa đón sân bay' => 'cong_tac nghi_duong gia_dinh nhom_ban',
                                'Bãi đỗ xe'       => 'cong_tac gia_dinh nhom_ban',
                                'Spa'             => 'nghi_duong cap_doi',
                                'Nhận phòng sớm'  => 'cong_tac cap_doi',
                            ];
                            foreach ($ctxServices as $svcLbl => $svcCtx):
                                $isSvcActive = in_array(mb_strtolower($svcLbl, 'UTF-8'), $activeServiceNeedsLow, true);
                                $isSvcVis = ($tripType !== '' && str_contains($svcCtx, $tripType)) || $isSvcActive;
                            ?>
                            <button type="button" class="bo-ai-preset-btn bo-wiz-svc-chip bo-ctx-item <?= $isSvcActive ? 'is-active' : '' ?>" data-svc-chip="<?= e($svcLbl) ?>" data-ctx="<?= e($svcCtx) ?>" style="<?= $isSvcVis ? '' : 'display:none' ?>">
                                + <?= e($svcLbl) ?>
                            </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Nút CTA chính nổi bật -->
                <div class="bo-planner-cta-row">
                    <button type="submit" id="aiSubmitBtn" class="bo-wiz-cta-btn">
                        <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                        <span>Gợi ý chỗ nghỉ phù hợp</span>
                    </button>
                    <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="bo-planner-reset">
                        <i class="fa-solid fa-rotate-left"></i> Đặt lại
                    </a>
                </div>

                <!-- Tùy chỉnh nâng cao (ẩn gọn mặc định) -->
                <details class="bo-planner-more" id="aiAdvancedDrawer">
                    <summary><i class="fa-solid fa-sliders"></i> Tùy chỉnh nâng cao (Loại hình, Tự chọn số phòng, Bán kính, Mô tả tự do)</summary>
                    <div class="bo-planner-more__body">
                        <div class="bo-ai-grid">
                            <div class="bo-planner-field">
                                <label for="ai_radius_km">Bán kính quanh địa danh</label>
                                <select id="ai_radius_km" name="radius_km">
                                    <option value="" <?= $radiusKm === null ? 'selected' : '' ?>>Không giới hạn</option>
                                    <?php foreach ([2, 3, 5, 8, 10, 20] as $rOpt): ?>
                                    <option value="<?= $rOpt ?>" <?= ($radiusKm !== null && abs($radiusKm - (float)$rOpt) < 0.05) ? 'selected' : '' ?>>Trong <?= $rOpt ?> km</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="bo-planner-field">
                                <label for="ai_room_mode">Chia phòng</label>
                                <select id="ai_room_mode" name="room_mode">
                                    <option value="auto" <?= $roomMode === 'auto' ? 'selected' : '' ?>>Tự chia phòng tối ưu</option>
                                    <option value="manual" <?= $roomMode === 'manual' ? 'selected' : '' ?>>Tự chọn số phòng</option>
                                </select>
                            </div>
                            <div class="bo-planner-field">
                                <label for="ai_rooms">Số phòng</label>
                                <input type="number" id="ai_rooms" name="rooms" min="1" max="20" placeholder="Tự động" value="<?= $roomMode === 'manual' ? (int)$roomsDisplay : '' ?>" <?= $roomMode === 'auto' ? 'disabled' : '' ?>>
                            </div>
                            <div class="bo-planner-field">
                                <label for="ai_top_n">Số kết quả</label>
                                <select id="ai_top_n" name="top_n">
                                    <?php foreach ([3, 5, 8, 10] as $nOpt): ?>
                                    <option value="<?= $nOpt ?>" <?= $topN === $nOpt ? 'selected' : '' ?>><?= $nOpt ?> gợi ý</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="bo-planner-pill-row">
                            <?php foreach ($propertyTypeOptions as $ptVal => $ptMeta): ?>
                            <label class="bo-ai-pill-radio">
                                <input type="radio" name="loai_hinh" value="<?= e($ptVal) ?>" <?= $propertyType === $ptVal ? 'checked' : '' ?>>
                                <span><i class="fa-solid <?= e($ptMeta['icon']) ?>"></i> <?= e($ptMeta['label']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div style="display:flex;flex-wrap:wrap;gap:14px;font-size:12.5px">
                            <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="aiStrictBudgetCb" <?= $strictBudget ? 'checked' : '' ?>> Lọc nghiêm trong ngân sách</label>
                            <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="aiBudgetIncTaxCb" name="budget_includes_tax" value="1" <?= $budgetIncludesTax ? 'checked' : '' ?>> Gồm thuế &amp; phí</label>
                            <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="aiBookableOnlyCb" <?= $bookableOnly ? 'checked' : '' ?>> Chỉ phòng đặt ngay</label>
                        </div>
                        <div class="bo-planner-inputs-2">
                            <div class="bo-planner-field">
                                <label for="ai_service_budget">Ngân sách dịch vụ thêm (VNĐ)</label>
                                <input type="number" id="ai_service_budget" name="service_budget" min="0" step="50000" placeholder="Không giới hạn" value="<?= $serviceBudget !== null ? e((string)(int)$serviceBudget) : '' ?>">
                            </div>
                            <div class="bo-planner-field">
                                <label for="trip_description">Ghi chú thêm cho trợ lý (tùy chọn)</label>
                                <input type="text" id="trip_description" name="trip_description" placeholder="VD: Tránh ồn, gần biển Bãi Sau..." value="<?= e($tripDescription) ?>">
                            </div>
                        </div>
                    </div>
                </details>
            </div>
        </form>
    </div>
</section>

<div class="container">
<main id="mainContent">
<?php if ($hasUserSubmitted): ?>
    <div id="aiResultsSection"></div>
    <!-- ═══ THANH TÓM TẮT TIÊU CHÍ ĐANG ÁP DỤNG (CHO PHÉP SỬA / BỎ LỌC NHANH TẠI CHỖ) ═══ -->
    <div class="bo-ai-active-bar" aria-label="Tiêu chí đang áp dụng">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px">
            <span style="font-size:12.5px;font-weight:700;color:var(--bo-text-secondary,#475569)">Đang lọc:</span>
            <?php if ($tripType !== ''):
                $tripTypeLabelsVi = [
                    'nghi_duong' => 'Du lịch nghỉ dưỡng',
                    'cong_tac'   => 'Đi công tác',
                    'gia_dinh'   => 'Gia đình / Đoàn',
                    'cap_doi'    => 'Cặp đôi',
                    'nhom_ban'   => 'Nhóm bạn',
                    'mot_minh'   => 'Đi một mình',
                ];
            ?>
            <span class="bo-ai-chip" style="background:#E0F2FE;border-color:#7DD3FC;color:#0369A1">
                <i class="fa-solid fa-compass" aria-hidden="true"></i> <?= e($tripTypeLabelsVi[$tripType] ?? $tripType) ?>
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['trip_type' => null])) ?>" aria-label="Bỏ lọc kiểu chuyến đi">×</a>
            </span>
            <?php endif; ?>
            <?php if ($city !== ''): ?>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-city" aria-hidden="true"></i> <?= e($city) ?>
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['city' => null])) ?>" aria-label="Bỏ lọc tỉnh thành">×</a>
            </span>
            <?php endif; ?>
            <?php if ($propertyType !== ''): ?>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-hotel" aria-hidden="true"></i> <?= e($propertyType) ?>
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['property_type' => null])) ?>" aria-label="Bỏ lọc loại hình">×</a>
            </span>
            <?php endif; ?>
            <span class="bo-ai-chip">
                <i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= e(date('d/m', strtotime($checkin) ?: time())) ?> – <?= e(date('d/m', strtotime($checkout) ?: time())) ?> (<?= (int)$stayNightsCount ?> đêm)
            </span>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-users" aria-hidden="true"></i> <?= (int)$adults ?> người lớn<?= $children > 0 ? ', ' . (int)$children . ' trẻ em' : '' ?> · <?= $roomMode === 'auto' ? 'Tự đề xuất phòng' : ((int)$roomsDisplay . ' phòng') ?>
            </span>
            <?php if ($aiResolvedLandmark !== null): ?>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-landmark" aria-hidden="true"></i> Gần <?= e((string)$aiResolvedLandmark['Ten_Dia_Danh']) ?>
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['landmark_slug' => null, 'landmark_id' => null, 'radius_km' => null])) ?>" aria-label="Bỏ lọc địa danh">×</a>
            </span>
            <?php endif; ?>
            <?php if (!empty($bedTypes)):
                foreach ($bedTypes as $btChip):
                    $btLabel = $aiBedCatalog[$btChip]['label_vi'] ?? $btChip;
                    $remainBeds = array_values(array_filter($bedTypes, static fn($x) => $x !== $btChip));
            ?>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-bed" aria-hidden="true"></i> <?= e($btLabel) ?><?= $bedMode === 'preferred' ? ' (Ưu tiên)' : ' (Bắt buộc)' ?>
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['bed_types' => $remainBeds])) ?>" aria-label="Bỏ lọc giường <?= e($btLabel) ?>">×</a>
            </span>
            <?php endforeach; endif; ?>
            <?php if ($budget !== null): ?>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-wallet" aria-hidden="true"></i> ≤ <?= formatPrice($budget) ?>/đêm
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['budget' => null])) ?>" aria-label="Bỏ giới hạn ngân sách">×</a>
            </span>
            <?php endif; ?>
            <?php if ($radiusKm !== null): ?>
            <span class="bo-ai-chip">
                <i class="fa-solid fa-bullseye" aria-hidden="true"></i> Bán kính <?= e((string)$radiusKm) ?> km
                <a href="<?= e(boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, ['radius_km' => null])) ?>" aria-label="Bỏ lọc bán kính">×</a>
            </span>
            <?php endif; ?>
            <span class="bo-ai-chip">
                <?= $bookableOnly ? 'Đặt trực tuyến ngay' : 'Gồm cơ sở gửi yêu cầu tư vấn' ?>
            </span>
        </div>
        <a href="#aiCriteriaFormSection" style="font-size:12.5px;font-weight:700;color:var(--bo-primary,#0064D2);text-decoration:none;white-space:nowrap">
            <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> Sửa nhanh tiêu chí
        </a>
    </div>

    <!-- ═══ GỢI Ý MẶT BẰNG GIÁ PHÒNG THAM KHẢO (1 DÒNG SẠCH, ZERO MÃ ML/SQL) ═══ -->
    <?php if (!empty($statRefVnd['available'])): ?>
    <div class="bo-ai-market-bar" id="aiMarketRateHint">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px">
            <span style="font-weight:700;color:var(--bo-text,#0F172A)">
                <i class="fa-solid fa-chart-simple" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Mặt bằng giá phòng tham khảo theo đêm:
            </span>
            <span>Thấp nhất: <strong class="bo-tabular" style="color:var(--bo-text,#0F172A)"><?= formatPrice((float)$statRefVnd['min_vnd']) ?></strong></span>
            <span>Phổ biến: <strong class="bo-tabular" style="color:var(--bo-primary,#0064D2)"><?= formatPrice((float)$statRefVnd['median_vnd']) ?></strong></span>
            <span>Cao nhất: <strong class="bo-tabular" style="color:var(--bo-text,#0F172A)"><?= formatPrice((float)$statRefVnd['max_vnd']) ?></strong></span>
        </div>
        <span style="font-size:12px;color:var(--bo-text-muted,#64748B)">Tổng hợp từ bảng giá đang mở bán · Giá chính xác tính theo ngày bạn chọn</span>
    </div>
    <?php endif; ?>

    <!-- ═══ BƯỚC 4 & 5: KẾT QUẢ PHÒNG SẠCH HOẶC PHẢN HỒI TRUNG THỰC ═══ -->
    <?php if ($isValidationError): ?>
        <div id="aiValidationAlert" role="alert" style="background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);border-left:3px solid var(--bo-warning,#B45309);border-radius:12px;padding:18px 20px;color:var(--bo-warning,#B45309)">
            <div style="display:flex;align-items:center;gap:8px;font-size:15px;font-weight:700;margin-bottom:6px">
                <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                <span>Vui lòng điều chỉnh thông tin tìm kiếm</span>
            </div>
            <p style="margin:0;font-size:14px;color:var(--bo-text-secondary,#475569)">
                <?= e((string)($apiResult['message'] ?: 'Ngày nhận phòng, số khách hoặc số phòng chưa hợp lệ. Vui lòng kiểm tra lại ở biểu mẫu phía trên.')) ?>
            </p>
        </div>

    <?php elseif (!$apiResult['ok']): ?>
        <div id="aiApiErrorAlert" role="alert" style="background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);border-left:3px solid var(--bo-warning,#B45309);border-radius:12px;padding:20px">
            <div style="display:flex;align-items:center;gap:10px;font-size:15.5px;font-weight:700;margin-bottom:8px;color:var(--bo-text,#0F172A)">
                <i class="fa-solid fa-triangle-exclamation" style="color:var(--bo-warning,#B45309)" aria-hidden="true"></i>
                <span>Tính năng gợi ý nhanh đang tạm bảo trì — Bạn vẫn có thể tìm &amp; đặt phòng trực tiếp</span>
            </div>
            <p style="margin:0 0 14px;font-size:14px;color:var(--bo-text-secondary,#475569);line-height:1.55">
                Hệ thống đang tạm gián đoạn phần gợi ý nhanh. Bạn có thể chuyển sang trang tìm kiếm trực tiếp với đầy đủ tiêu chí đã chọn để xem các hạng phòng còn trống ngay.
            </p>
            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
                <a href="<?= e($fallbackSearchUrl) ?>" id="aiFallbackSearchCta" class="bo-btn bo-btn--cta">
                    <i class="fa-solid fa-magnifying-glass-location" aria-hidden="true"></i>
                    Tìm kiếm phòng trực tiếp với tiêu chí đã chọn<?= $city !== '' ? ' (' . e($city) . ')' : '' ?>
                </a>
                <a href="<?= e($_SERVER['REQUEST_URI'] ?? (BASE_URL . 'goi-y-khach-san.php')) ?>" class="bo-btn bo-btn--secondary">
                    <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Thử tải lại
                </a>
            </div>
        </div>

    <?php elseif (empty($recommendations)): ?>
        <section id="aiNoResultsAlert" class="bo-empty-state" style="background:#FFFFFF;border:1px solid var(--bo-border,#E2E8F0);border-radius:12px;padding:28px 22px;text-align:center;box-shadow:var(--bo-shadow-1)">
            <i class="fa-solid fa-calendar-xmark" style="font-size:32px;color:#94A3B8;margin-bottom:10px;display:block" aria-hidden="true"></i>
            <h2 style="margin:0 0 8px;font-size:18px;font-weight:800;color:var(--bo-text,#0F172A)">
                Không có phòng trống phù hợp tất cả tiêu chí đã chọn
            </h2>
            <p style="margin:0 auto 14px;max-width:640px;font-size:14px;color:var(--bo-text-secondary,#475569);line-height:1.55">
                Hệ thống giữ đúng toàn bộ điều kiện bạn đã đặt (không tự ý bỏ bộ lọc) cho kỳ lưu trú từ
                <strong><?= e(date('d/m/Y', strtotime($checkin) ?: time())) ?></strong> đến
                <strong><?= e(date('d/m/Y', strtotime($checkout) ?: time())) ?></strong>.
            </p>

            <?php
            $failedList = is_array($zeroMatchDiag['failed_constraints'] ?? null) ? $zeroMatchDiag['failed_constraints'] : [];
            $relaxList  = is_array($zeroMatchDiag['relaxation_suggestions'] ?? null)
                ? $zeroMatchDiag['relaxation_suggestions']
                : (is_array($zeroMatchDiag['relaxation_options'] ?? null) ? $zeroMatchDiag['relaxation_options'] : []);
            ?>

            <?php if (!empty($failedList)): ?>
            <div id="aiZeroMatchDiagnostics" style="max-width:640px;margin:0 auto 16px;text-align:left;background:var(--bo-bg,#F8FAFC);border:1px solid var(--bo-border,#E2E8F0);border-radius:10px;padding:12px 14px">
                <div style="font-size:13px;font-weight:700;color:var(--bo-text,#0F172A);margin-bottom:8px">
                    <i class="fa-solid fa-circle-info" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Tiêu chí làm thu hẹp kết quả về 0:
                </div>
                <ul style="margin:0;padding-left:18px;display:flex;flex-direction:column;gap:6px;font-size:13.5px;color:var(--bo-text-secondary,#475569)">
                    <?php foreach ($failedList as $fc): ?>
                    <li>
                        <strong><?= e((string)($fc['label'] ?? 'Tiêu chí lọc')) ?>:</strong>
                        <?= e(boSanitizeAiPublicClause((string)($fc['explanation'] ?? ''))) ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <?php if (!empty($relaxList)): ?>
            <div style="margin-top:12px">
                <div style="font-size:13px;font-weight:700;color:var(--bo-text,#0F172A);margin-bottom:8px">
                    Gợi ý điều chỉnh nhanh (bấm để áp dụng ngay):
                </div>
                <div class="bo-ai-relax-list" id="aiRelaxationPills">
                    <?php foreach ($relaxList as $rOpt):
                        $rAdjust = is_array($rOpt['adjust_params'] ?? null) ? $rOpt['adjust_params'] : [];
                        $rUrl    = boBuildAiRelaxationUrl(BASE_URL . 'goi-y-khach-san.php', $currentQueryParams, $rAdjust);
                    ?>
                    <a href="<?= e($rUrl) ?>" class="bo-ai-relax-pill" data-relax-id="<?= e((string)($rOpt['id'] ?? '')) ?>">
                        <i class="fa-solid fa-sliders" aria-hidden="true"></i>
                        <span><?= e((string)($rOpt['label'] ?? 'Điều chỉnh bộ lọc')) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div style="margin-top:18px;display:flex;flex-wrap:wrap;gap:10px;justify-content:center">
                <a href="<?= e($fallbackSearchUrl) ?>" class="bo-btn bo-btn--secondary">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Tìm kiếm trên toàn danh mục
                </a>
                <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="bo-btn bo-btn--ghost">
                    <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Xóa toàn bộ bộ lọc
                </a>
            </div>
        </section>

    <?php else: ?>
        <?php $totalValid = (int)($apiData['total_valid_candidates'] ?? count($recommendations)); ?>
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:14px">
            <h2 style="margin:0;font-size:17px;font-weight:800;color:var(--bo-text,#0F172A)">
                <i class="fa-solid fa-circle-check" style="color:var(--bo-success,#15803D)" aria-hidden="true"></i>
                Tìm thấy <?= $totalValid ?> lựa chọn phòng phù hợp<?= $city !== '' ? ' tại ' . e($city) : '' ?>
                <span style="font-size:13.5px;font-weight:500;color:var(--bo-text-secondary,#475569)">
                    (hiển thị <?= count($recommendations) ?> đề xuất tốt nhất)
                </span>
            </h2>
            <?php if (!empty($apiData['silent_fallback_applied']) || (($apiData['recommendation_mode'] ?? '') === 'reference')): ?>
            <span class="bo-ai-fact bo-ai-fact--info">
                <i class="fa-regular fa-comment-dots" aria-hidden="true"></i> Đang hiển thị các cơ sở nhận gửi yêu cầu tư vấn
            </span>
            <?php endif; ?>
        </div>

        <div class="ai-recommendations-list" style="display:flex;flex-direction:column;gap:16px">
            <?php foreach ($recommendations as $cardIdx => $item):
                $hotelId         = (int)$item['hotel_id'];
                $roomId          = (int)$item['room_type_id'];
                $rankNum         = (int)($item['rank'] ?? ($cardIdx + 1));
                $propLabel       = (string)($item['property_type'] ?? 'Khách sạn');
                $starsNum        = isset($item['stars']) && $item['stars'] !== null ? (int)$item['stars'] : 0;
                $areaM2          = isset($item['area_m2']) && $item['area_m2'] !== null ? (float)$item['area_m2'] : null;
                $maxAd           = isset($item['max_adults']) && $item['max_adults'] !== null ? (int)$item['max_adults'] : null;
                $maxCh           = isset($item['max_children']) && $item['max_children'] !== null ? (int)$item['max_children'] : null;
                $minAvail        = isset($item['min_available_rooms']) && $item['min_available_rooms'] !== null ? (int)$item['min_available_rooms'] : null;
                $imgPath         = $roomImages[$roomId] ?? ($hotelImages[$hotelId] ?? null);
                $imgUrl          = imageUrlKhachSan($imgPath, (string)$item['hotel_name'], (string)$item['city'], $propLabel);
                $cardImgRoleNote = '';
                $roomMetaDb = $aiRoomMetaMap[$roomId] ?? [];
                // [BC178] Phân loại sức chứa 4 trạng thái từ Flask AI (fallback boClassifyRoomCapacityFit nếu payload cũ)
                $aiFallbackRow = [
                    'So_Nguoi_Lon_Toi_Da'  => $item['max_adults'] ?? ($roomMetaDb['So_Nguoi_Lon_Toi_Da'] ?? null),
                    'So_Tre_Em_Toi_Da'     => $item['max_children'] ?? ($roomMetaDb['So_Tre_Em_Toi_Da'] ?? null),
                    'Tong_Suc_Chua_Toi_Da' => $item['max_total'] ?? ($item['total_max_guests'] ?? ($roomMetaDb['Tong_Suc_Chua_Toi_Da'] ?? null)),
                ];
                $aiLocalFit = function_exists('boClassifyRoomCapacityFit')
                    ? boClassifyRoomCapacityFit($aiFallbackRow, $adults, $children, max(1, (int)($item['rooms_count'] ?? 1)))
                    : null;
                $aiCapState = !empty($item['capacity_fit_state'])
                    ? (string)$item['capacity_fit_state']
                    : (string)($aiLocalFit['state'] ?? BO_CAP_UNKNOWN_CAPACITY);
                $aiCapMeta = function_exists('boCapStateMeta') ? boCapStateMeta($aiCapState) : ['badge_vi' => '', 'badge_tone' => 'slate', 'allow_instant_booking' => false, 'requires_adult_limit_confirmation' => true];
                $aiCapBadgeText = !empty($item['capacity_fit_badge_vi'])
                    ? (string)$item['capacity_fit_badge_vi']
                    : (string)$aiCapMeta['badge_vi'];
                if ($aiCapState === BO_CAP_VERIFIED_FIT) {
                    $aiCapBadgeText = 'Phù hợp số khách';
                }
                $aiCapTone = (string)$aiCapMeta['badge_tone'];
                $aiAllowInstant = array_key_exists('allow_instant_booking', $item)
                    ? ((bool)$item['allow_instant_booking'] && $aiCapState === BO_CAP_VERIFIED_FIT)
                    : ($aiCapState === BO_CAP_VERIFIED_FIT);
                $aiCanInstantBook = !empty($item['bookable']) && $item['actual_price_vnd'] !== null && $aiAllowInstant;

                $refPriceAiVnd = isset($item['reference_price_vnd']) && is_numeric($item['reference_price_vnd']) && (float)$item['reference_price_vnd'] > 0
                    ? (float)$item['reference_price_vnd']
                    : (isset($roomMetaDb['Gia_Tham_Khao_VND']) && is_numeric($roomMetaDb['Gia_Tham_Khao_VND']) && (float)$roomMetaDb['Gia_Tham_Khao_VND'] > 0
                        ? (float)$roomMetaDb['Gia_Tham_Khao_VND']
                        : 0.0);
                $isOverBudget    = !empty($item['over_budget']);
                $overBudgetAmt   = isset($item['over_budget_amount_vnd']) && $item['over_budget_amount_vnd'] !== null ? (float)$item['over_budget_amount_vnd'] : null;
                $publicReasons   = function_exists('boFormatAiPublicReasons') ? boFormatAiPublicReasons($item) : [];
                if (function_exists('boNormalizeComboLabelVi')) {
                    $publicReasons = array_map('boNormalizeComboLabelVi', $publicReasons);
                }

                // [BC176] Tổ hợp nhiều phòng & cấu hình giường từ Flask AI / LOAI_PHONG_GIUONG
                $allocMode       = (string)($item['allocation_mode'] ?? 'single_room');
                $roomsAllocated  = is_array($item['rooms_allocated'] ?? null)
                    ? $item['rooms_allocated']
                    : (is_array($item['bed_details'] ?? null) ? $item['bed_details'] : []);
                $checkoutItems   = is_array($item['checkout_items'] ?? null) ? $item['checkout_items'] : [];
                $itemRoomsCount  = (int)($item['rooms_count'] ?? (!empty($checkoutItems) ? array_sum($checkoutItems) : $roomsDisplay));
                if ($itemRoomsCount < 1) $itemRoomsCount = $roomsDisplay;
                $isMultiCombo    = !empty($item['is_multi_room_combo'])
                    || ($allocMode !== 'single_room')
                    || (count($checkoutItems) > 1)
                    || ($itemRoomsCount > 1);
                $bedSummaryVi    = trim((string)($item['bed_summary_vi'] ?? ($aiRoomBedsMap[$roomId]['summary_vi'] ?? '')));
                $roomTitleDisp   = (string)($item['room_type_name'] ?? '');
                if (function_exists('boNormalizeComboLabelVi')) {
                    $bedSummaryVi  = boNormalizeComboLabelVi($bedSummaryVi);
                    $roomTitleDisp = boNormalizeComboLabelVi($roomTitleDisp);
                }

                $recServices      = is_array($item['recommended_services'] ?? null) ? $item['recommended_services'] : [];
                $includedServices = is_array($item['included_services'] ?? null) ? $item['included_services'] : [];
                $recServices      = array_values(array_filter($recServices, static fn($s) => empty($s['included_in_room_rate'])));
                $svcStatus        = (string)($item['service_status'] ?? 'no_services_configured');

                // [BC173/BC175 AI-OPTIN-P1-01] TUYỆT ĐỐI 0 dịch vụ thu phí được tích chọn sẵn mặc định!
                $defaultCheckedSvcIds = [];

                $detailBaseParams = [
                    'id'        => $hotelId,
                    'checkin'   => $checkin,
                    'checkout'  => $checkout,
                    'adults'    => $adults,
                    'guests'    => $adults,
                    'children'  => $children,
                    'room_mode' => $roomMode,
                ];
                if ($roomMode === 'manual' && $rooms !== null) $detailBaseParams['rooms'] = (int)$rooms;
                if (!empty($bedTypes)) {
                    $detailBaseParams['bed_types'] = $bedTypes;
                    $detailBaseParams['bed_mode']  = $bedMode;
                }
                if ($tripType !== '') $detailBaseParams['trip_type'] = $tripType;
                if ($serviceBudget !== null) $detailBaseParams['service_budget'] = (int)$serviceBudget;
                if ($serviceNeedsText !== '') $detailBaseParams['service_needs'] = $serviceNeedsText;
                $detailBaseParams = appendDestinationParamsToArray($detailBaseParams, $destState);
                $detailBaseUrl = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($detailBaseParams);
                $detailUrl = $detailBaseUrl . '#services';

                // [BC176] Link trực tiếp dat-phong.php?hotel_id=H&items[rt1]=q1&items[rt2]=q2... cho mọi tổ hợp phòng!
                $bookBaseParams = [
                    'hotel_id' => $hotelId,
                    'checkin'  => $checkin,
                    'checkout' => $checkout,
                    'adults'   => $adults,
                    'guests'   => $adults,
                    'children' => $children,
                    'rooms'    => $itemRoomsCount,
                ];
                if ($tripType !== '') $bookBaseParams['trip_type'] = $tripType;
                if ($serviceBudget !== null) $bookBaseParams['service_budget'] = (int)$serviceBudget;
                $bookBaseParams = appendDestinationParamsToArray($bookBaseParams, $destState);
                $bookItemParts = [];
                if (!empty($checkoutItems)) {
                    foreach ($checkoutItems as $cRid => $cQty) {
                        $cRidInt = (int)$cRid;
                        $cQtyInt = (int)$cQty;
                        if ($cRidInt > 0 && $cQtyInt > 0) {
                            $bookItemParts[] = 'items[' . $cRidInt . ']=' . $cQtyInt;
                        }
                    }
                }
                if (!empty($bookItemParts)) {
                    $bookBaseUrl = BASE_URL . 'dat-phong.php?' . http_build_query($bookBaseParams) . '&' . implode('&', $bookItemParts);
                } else {
                    $bookBaseParams['items'] = [$roomId => $itemRoomsCount];
                    $bookBaseUrl = BASE_URL . 'dat-phong.php?' . http_build_query($bookBaseParams);
                }
                $bookUrl = $bookBaseUrl;

                $consultBaseParams = [
                    'room'     => $roomId,
                    'checkin'  => $checkin,
                    'checkout' => $checkout,
                    'adults'   => $adults,
                    'children' => $children,
                    'rooms'    => $itemRoomsCount,
                ];
                if ($tripType !== '') $consultBaseParams['trip_type'] = $tripType;
                if ($serviceBudget !== null) $consultBaseParams['service_budget'] = (int)$serviceBudget;
                $consultBaseUrl = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query($consultBaseParams);
                $consultUrl = $consultBaseUrl;
            ?>
            <article class="ai-rec-card bo-ai-card <?= $isOverBudget ? 'bo-ai-card--warn' : '' ?>" data-ai-card="<?= (int)$cardIdx ?>" data-capacity-fit-state="<?= e($aiCapState) ?>">
                <!-- Khung ảnh khóa cứng tỷ lệ 4:3 + ghi chú minh họa tinh tế bên dưới (không đè lên ảnh, không bị clip) -->
                <div class="bo-ai-card__media-col">
                    <div class="bo-ai-card__media">
                        <img src="<?= $imgUrl ?>" alt="<?= e((string)$item['hotel_name'] . ' – ' . $roomTitleDisp) ?>" loading="lazy" decoding="async" width="1200" height="900">
                        <span class="bo-ai-card__rank">
                            <?= $rankNum === 1 ? '#1 Đề xuất hàng đầu' : ('Lựa chọn #' . $rankNum) ?>
                        </span>
                    </div>
                    <?php if ($cardImgRoleNote !== ''): ?>
                    <span class="bo-media-illus-note"><?= e($cardImgRoleNote) ?></span>
                    <?php endif; ?>
                </div>

                <div class="bo-ai-card__body">
                    <div class="bo-ai-card__top">
                        <div style="min-width:0;flex:1">
                            <div class="bo-ai-card__meta">
                                <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e((string)$item['city']) ?></span>
                                <span>·</span>
                                <span><?= e($propLabel) ?></span>
                                <?php if ($starsNum > 0): ?>
                                <span>·</span>
                                <span><?= $starsNum ?> sao</span>
                                <?php endif; ?>
                            </div>
                            <h3 class="bo-ai-card__title">
                                <a href="<?= e($detailUrl) ?>" class="ai-card-detail-link" data-base="<?= e($detailBaseUrl) ?>" data-hash="#services">
                                    <?= e((string)$item['hotel_name']) ?> – <?= e($roomTitleDisp) ?>
                                </a>
                            </h3>
                        </div>

                        <div class="bo-ai-card__price-col">
                            <?php if ($aiCanInstantBook): ?>
                            <div class="bo-ai-card__price-total">
                                <?= formatPrice((float)$item['estimated_total_vnd']) ?>
                            </div>
                            <span class="bo-ai-card__price-sub">
                                Tổng giá phòng (<?= (int)($apiData['nights'] ?? $stayNightsCount) ?> đêm · <?= (int)$itemRoomsCount ?> phòng)
                            </span>
                            <span class="bo-ai-card__price-sub">
                                Trung bình <strong><?= formatPrice((float)$item['actual_price_vnd']) ?>/đêm</strong>
                            </span>
                            <?php if ($isOverBudget): ?>
                            <div class="bo-ai-fact bo-ai-fact--warn ai-over-budget-badge" style="margin-top:5px">
                                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                Vượt ngân sách<?= ($overBudgetAmt !== null && $overBudgetAmt > 0) ? ' +' . formatPrice($overBudgetAmt) : '' ?>
                            </div>
                            <?php elseif ($budget !== null): ?>
                            <div class="bo-ai-fact bo-ai-fact--ok" style="margin-top:5px">
                                <i class="fa-solid fa-circle-check" aria-hidden="true"></i> Trong ngân sách
                            </div>
                            <?php endif; ?>
                            <?php else: ?>
                            <?php if ($refPriceAiVnd > 0): ?>
                            <div class="bo-ai-card__price-total" style="font-size:14.5px">
                                Giá tham khảo: <?= formatPrice($refPriceAiVnd) ?>/đêm
                            </div>
                            <span class="bo-ai-card__price-sub">(website chính thức · Chưa mở đặt trực tuyến)</span>
                            <?php else: ?>
                            <span class="bo-ai-fact bo-ai-fact--info">
                                <i class="fa-regular fa-comment-dots" aria-hidden="true"></i> Chưa mở đặt trực tuyến · Gửi yêu cầu báo giá
                            </span>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Thông số lưu trú & cấu hình giường thực tế (KHÔNG hiển thị điểm kỹ thuật Hybrid/Content/Price/Amenity/Distance) -->
                    <div class="bo-ai-facts">
                        <?php if ($isMultiCombo): ?>
                        <span class="bo-ai-fact bo-ai-fact--info">
                            <i class="fa-solid fa-layer-group" aria-hidden="true"></i>
                            <?= $allocMode === 'multi_room_heterogeneous' ? 'Tổ hợp ghép nhiều hạng phòng' : ('Tổ hợp ' . $itemRoomsCount . ' phòng') ?>
                        </span>
                        <?php endif; ?>

                        <?php if ($bedSummaryVi !== ''): ?>
                        <span class="bo-ai-fact bo-ai-fact--info">
                            <i class="fa-solid fa-bed" aria-hidden="true"></i> <?= e($bedSummaryVi) ?>
                        </span>
                        <?php endif; ?>

                        <?php if ($item['distance_km'] !== null && empty($item['is_estimated_coordinates'])): ?>
                        <span class="bo-ai-fact bo-ai-fact--ok" title="Khoảng cách đường chim bay (Haversine) — không phải quãng đường di chuyển đường bộ">
                            <i class="fa-solid fa-compass" aria-hidden="true"></i> Cách điểm chọn <?= e(number_format((float)$item['distance_km'], 1, ',', '.')) ?> km (đường chim bay)
                        </span>
                        <?php elseif (!empty($item['is_estimated_coordinates'])): ?>
                        <span class="bo-ai-fact bo-ai-fact--warn">
                            <i class="fa-solid fa-map-pin" aria-hidden="true"></i> Vị trí theo khu vực
                        </span>
                        <?php endif; ?>

                        <?php
                        // [BC178 DEF-QA-CUST-02] Tính tổng sức chứa nhất quán cho tổ hợp nhiều phòng,
                        // tuyệt đối không rơi về Tong_Suc_Chua_Toi_Da của 1 phòng đơn khi hiển thị combo 2+ phòng.
                        $dispMaxAd = isset($item['total_max_adults']) && $item['total_max_adults'] !== null ? (int)$item['total_max_adults'] : $maxAd;
                        $dispMaxCh = isset($item['total_max_children']) && $item['total_max_children'] !== null ? (int)$item['total_max_children'] : $maxCh;
                        $dispMaxTot = null;
                        foreach ([
                            $item['total_max_capacity'] ?? null,
                            $item['total_capacity'] ?? null,
                            $item['tong_suc_chua_to_hop'] ?? null,
                            $item['total_max_guests'] ?? null,
                            is_array($item['guest_allocation'] ?? null) ? ($item['guest_allocation']['total_capacity_total'] ?? null) : null,
                        ] as $candTot) {
                            if ($candTot !== null && $candTot !== '' && is_numeric($candTot) && (int)$candTot > 0) {
                                $dispMaxTot = (int)$candTot;
                                break;
                            }
                        }
                        if ($dispMaxTot === null) {
                            if ($isMultiCombo || count($roomsAllocated) > 1 || $itemRoomsCount > 1) {
                                if (!empty($roomsAllocated)) {
                                    $sumComboTot = 0;
                                    $allAllocKnown = true;
                                    foreach ($roomsAllocated as $raCapLine) {
                                        $raCapQty = max(1, (int)($raCapLine['qty'] ?? 1));
                                        $raEffTot = null;
                                        foreach (['total_cap', 'effective_total', 'max_total', 'Tong_Suc_Chua_Toi_Da'] as $tkCap) {
                                            if (isset($raCapLine[$tkCap]) && is_numeric($raCapLine[$tkCap]) && (int)$raCapLine[$tkCap] > 0) {
                                                $raEffTot = (int)$raCapLine[$tkCap];
                                                break;
                                            }
                                        }
                                        if ($raEffTot === null) {
                                            $raCapRid = (int)($raCapLine['room_type_id'] ?? 0);
                                            if ($raCapRid > 0 && isset($aiRoomMetaMap[$raCapRid]) && function_exists('boExtractRoomCapacityMeta')) {
                                                $rmCapMeta = boExtractRoomCapacityMeta($aiRoomMetaMap[$raCapRid]);
                                                if ($rmCapMeta['effective_total'] !== null && (int)$rmCapMeta['effective_total'] > 0) {
                                                    $raEffTot = (int)$rmCapMeta['effective_total'];
                                                }
                                            }
                                        }
                                        if ($raEffTot === null && isset($raCapLine['max_adults']) && is_numeric($raCapLine['max_adults']) && (int)$raCapLine['max_adults'] > 0) {
                                            $raEffTot = (int)$raCapLine['max_adults'] + max(0, (int)($raCapLine['max_children'] ?? 0));
                                        }
                                        if ($raEffTot === null || $raEffTot <= 0) {
                                            $allAllocKnown = false;
                                            break;
                                        }
                                        $sumComboTot += ($raCapQty * $raEffTot);
                                    }
                                    if ($allAllocKnown && $sumComboTot > 0) {
                                        $dispMaxTot = $sumComboTot;
                                    }
                                }
                                if ($dispMaxTot === null && $itemRoomsCount > 1 && !empty($roomMetaDb)) {
                                    $singleMetaCap = function_exists('boExtractRoomCapacityMeta') ? boExtractRoomCapacityMeta($roomMetaDb) : null;
                                    $singleEffTot = ($singleMetaCap !== null && $singleMetaCap['effective_total'] !== null)
                                        ? (int)$singleMetaCap['effective_total']
                                        : ((isset($roomMetaDb['Tong_Suc_Chua_Toi_Da']) && is_numeric($roomMetaDb['Tong_Suc_Chua_Toi_Da']) && (int)$roomMetaDb['Tong_Suc_Chua_Toi_Da'] > 0)
                                            ? (int)$roomMetaDb['Tong_Suc_Chua_Toi_Da']
                                            : null);
                                    if ($singleEffTot !== null && $singleEffTot > 0) {
                                        $dispMaxTot = $singleEffTot * $itemRoomsCount;
                                    }
                                }
                            } else {
                                if (isset($item['max_total']) && is_numeric($item['max_total']) && (int)$item['max_total'] > 0) {
                                    $dispMaxTot = (int)$item['max_total'];
                                } elseif (isset($roomMetaDb['Tong_Suc_Chua_Toi_Da']) && $roomMetaDb['Tong_Suc_Chua_Toi_Da'] !== null && (int)$roomMetaDb['Tong_Suc_Chua_Toi_Da'] > 0) {
                                    $dispMaxTot = (int)$roomMetaDb['Tong_Suc_Chua_Toi_Da'];
                                }
                            }
                        }
                        $aiCapLabel = function_exists('boFormatRoomCapacityLabelVi')
                            ? boFormatRoomCapacityLabelVi([
                                'So_Nguoi_Lon_Toi_Da'  => $dispMaxAd,
                                'So_Tre_Em_Toi_Da'     => $dispMaxCh,
                                'Tong_Suc_Chua_Toi_Da' => $dispMaxTot,
                            ])
                            : ($dispMaxAd !== null ? ($dispMaxAd . ' người lớn' . ($dispMaxCh !== null && $dispMaxCh > 0 ? ', ' . $dispMaxCh . ' trẻ em' : '')) : 'Liên hệ xác nhận sức chứa');
                        if ($isMultiCombo && $dispMaxAd !== null && $dispMaxTot !== null && $dispMaxTot > 0 && mb_strpos($aiCapLabel, 'tổng tối đa', 0, 'UTF-8') === false) {
                            $aiCapLabel .= ' (tổng tối đa ' . $dispMaxTot . ' khách)';
                        }
                        ?>
                        <span class="bo-ai-fact">
                            <i class="fa-solid fa-user-group" aria-hidden="true"></i> <?= e($aiCapLabel) ?>
                        </span>
                        <?php
                        $aiCapBadgeStyle = match ($aiCapTone) {
                            'emerald' => 'background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46',
                            'amber'   => 'background:#fffbeb;border:1px solid #fcd34d;color:#92400e',
                            'rose'    => 'background:#fff1f2;border:1px solid #fecdd3;color:#9f1239',
                            default   => 'background:#f1f5f9;border:1px solid #cbd5e1;color:#475569',
                        };
                        $aiCapIcon = match ($aiCapState) {
                            BO_CAP_VERIFIED_FIT     => 'fa-circle-check',
                            BO_CAP_CONDITIONAL_FIT  => 'fa-triangle-exclamation',
                            BO_CAP_NOT_FIT          => 'fa-circle-xmark',
                            default                 => 'fa-circle-question',
                        };
                        ?>
                        <span class="bo-ai-fact" data-capacity-fit-state="<?= e($aiCapState) ?>" style="<?= $aiCapBadgeStyle ?>">
                            <i class="fa-solid <?= $aiCapIcon ?>" aria-hidden="true"></i> <?= e($aiCapBadgeText) ?>
                        </span>

                        <?php if ($areaM2 !== null && $areaM2 > 0 && !$isMultiCombo): ?>
                        <span class="bo-ai-fact">
                            <i class="fa-solid fa-maximize" aria-hidden="true"></i> <?= (int)round($areaM2) ?> m²
                        </span>
                        <?php endif; ?>

                        <?php if (!empty($item['bookable']) && $minAvail !== null): ?>
                        <span class="bo-ai-fact bo-ai-fact--ok">
                            <i class="fa-solid fa-door-open" aria-hidden="true"></i> Còn <?= $minAvail ?> phòng trống
                        </span>
                        <?php endif; ?>
                    </div>

                    <!-- Chi tiết phân bổ tổ hợp nhiều phòng (nếu có rooms_allocated / bed_details) -->
                    <?php if (!empty($roomsAllocated) && ($isMultiCombo || count($roomsAllocated) > 1)): ?>
                    <div style="background:var(--bo-primary-soft,#EFF6FF);border:1px solid var(--bo-primary-border,#BFDBFE);border-radius:8px;padding:10px 12px;font-size:12.5px">
                        <div style="font-weight:700;color:var(--bo-primary,#0064D2);margin-bottom:6px;display:flex;align-items:center;gap:6px">
                            <i class="fa-solid fa-cubes" aria-hidden="true"></i>
                            <span>Chi tiết tổ hợp <?= (int)$itemRoomsCount ?> phòng đề xuất</span>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:5px">
                            <?php foreach ($roomsAllocated as $raLine):
                                $raName = (string)($raLine['room_name'] ?? $raLine['room_type_name'] ?? '');
                                $raQty  = max(1, (int)($raLine['qty'] ?? 1));
                                $raBed  = trim((string)($raLine['bed_summary_vi'] ?? ''));
                                $raA    = isset($raLine['max_adults']) ? (int)$raLine['max_adults'] : null;
                                $raC    = isset($raLine['max_children']) ? (int)$raLine['max_children'] : null;
                                $raSub  = $raLine['subtotal_price'] ?? ($raLine['stay_total_vnd'] ?? null);
                            ?>
                            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;background:#fff;border:1px solid #DBEAFE;border-radius:6px;padding:6px 9px">
                                <div>
                                    <strong><?= $raQty ?> × <?= e($raName) ?></strong>
                                    <?php if ($raBed !== ''): ?>
                                    <span style="color:#475569"> · <?= e($raBed) ?></span>
                                    <?php endif; ?>
                                    <?php if ($raA !== null): ?>
                                    <span style="color:var(--bo-text-muted,#475569)"> (<?= $raA ?> NL<?= ($raC !== null && $raC > 0) ? (', ' . $raC . ' TE') : '' ?>/phòng)</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($raSub !== null && is_numeric($raSub) && (float)$raSub > 0): ?>
                                <strong class="bo-tabular" style="color:var(--bo-cta-text,#C2410C)"><?= formatPrice((float)$raSub) ?></strong>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Tiện nghi khớp -->
                    <?php if (!empty($item['matched_amenities'])): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($item['matched_amenities'] as $amLabel): ?>
                        <span style="background:var(--bo-surface-subtle,#F1F5F9);color:var(--bo-text,#0F172A);font-size:12px;font-weight:600;padding:3px 9px;border-radius:9999px">
                            <i class="fa-solid fa-check" style="color:var(--bo-success,#15803D)" aria-hidden="true"></i> <?= e((string)$amLabel) ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Lý do phù hợp dựa trên dữ liệu thực -->
                    <?php if (!empty($publicReasons)): ?>
                    <ul class="bo-ai-reason-list" aria-label="Lý do phù hợp">
                        <?php foreach ($publicReasons as $rBullet): ?>
                        <li>
                            <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                            <span><?= e($rBullet) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <!-- Dịch vụ đã bao gồm trong giá phòng (0 đ, không hiển thị ô tích mua thêm) -->
                    <?php if (!empty($includedServices)): ?>
                    <div class="bo-ai-svc-box bo-ai-svc-box--included ai-included-services-box">
                        <div style="font-size:12.5px;font-weight:700;color:#5B21B6;margin-bottom:6px">
                            <i class="fa-solid fa-gift" aria-hidden="true"></i> Dịch vụ đã bao gồm trong giá phòng
                        </div>
                        <div style="display:flex;flex-direction:column;gap:6px">
                            <?php foreach ($includedServices as $incSvc):
                                $incReasonClean = !empty($incSvc['reason']) && function_exists('boSanitizeAiPublicClause')
                                    ? boSanitizeAiPublicClause((string)$incSvc['reason'])
                                    : '';
                            ?>
                            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;background:#FFFFFF;border:1px solid #EDE9FE;border-radius:6px;padding:7px 10px;font-size:12.5px">
                                <div>
                                    <strong><?= e((string)($incSvc['service_name'] ?? '')) ?></strong>
                                    <span style="background:#EDE9FE;color:#5B21B6;font-size:11px;font-weight:700;padding:2px 8px;border-radius:9999px;margin-left:6px">
                                        Đã bao gồm
                                    </span>
                                    <?php if ($incReasonClean !== ''): ?>
                                    <div style="font-size:12px;color:var(--bo-text-muted,#64748B);margin-top:2px"><?= e($incReasonClean) ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="bo-tabular" style="font-size:12.5px;font-weight:700;color:#5B21B6">
                                    0 đ<?= !empty($incSvc['unit']) ? ' / ' . e((string)$incSvc['unit']) : '' ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- BƯỚC 5: DỊCH VỤ ĐI KÈM CHỦ ĐỘNG CHỌN THÊM (0 TÍCH SẴN MẶC ĐỊNH) -->
                    <div class="bo-ai-svc-box ai-recommended-services-box">
                        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:8px">
                            <div style="font-size:13px;font-weight:700;color:var(--bo-text,#0F172A)">
                                <i class="fa-solid fa-concierge-bell" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i>
                                Dịch vụ đi kèm tùy chọn (chỉ thêm vào đơn khi bạn tích chọn)
                            </div>
                            <?php if (!empty($recServices)): ?>
                            <span class="ai-card-svc-count" style="font-size:12px;font-weight:700;color:var(--bo-primary,#0064D2)">
                                Đã chọn 0 dịch vụ (tùy chọn)
                            </span>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($recServices)): ?>
                        <div style="display:flex;flex-direction:column;gap:6px">
                            <?php foreach ($recServices as $svcIdx => $svc):
                                $svcId        = (int)($svc['service_id'] ?? 0);
                                $isFreeSvc    = !empty($svc['is_free']) || (($svc['pricing_type'] ?? '') === 'free');
                                $svcPrice     = $svc['price_vnd'] !== null ? (float)$svc['price_vnd'] : null;
                                $isOverSvcBdg = !empty($svc['over_service_budget']);
                                $isSvcChecked = in_array($svcId, $defaultCheckedSvcIds, true);
                                $svcReasonRaw = (string)($svc['reason'] ?? '');
                                $svcReason    = function_exists('boSanitizeAiPublicClause')
                                    ? boSanitizeAiPublicClause($svcReasonRaw)
                                    : $svcReasonRaw;
                            ?>
                            <label class="ai-service-item bo-ai-svc-row <?= $isSvcChecked ? 'is-selected' : '' ?>">
                                <div style="display:flex;align-items:flex-start;gap:9px;flex:1;min-width:210px">
                                    <input type="checkbox" class="ai-card-svc-cb" data-card="<?= (int)$cardIdx ?>" value="<?= $svcId ?>" <?= $isSvcChecked ? 'checked' : '' ?> style="margin-top:3px;width:16px;height:16px">
                                    <div>
                                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                                            <strong><?= e((string)($svc['service_name'] ?? '')) ?></strong>
                                            <?php if ($isFreeSvc): ?>
                                            <span style="background:var(--bo-primary-soft,#EFF6FF);color:var(--bo-primary,#0064D2);font-size:11px;font-weight:700;padding:2px 8px;border-radius:9999px">
                                                Miễn phí
                                            </span>
                                            <?php else: ?>
                                            <span style="background:var(--bo-warning-bg,#FFFBEB);color:var(--bo-warning,#B45309);font-size:11px;font-weight:700;padding:2px 8px;border-radius:9999px">
                                                Thu phí
                                            </span>
                                            <?php endif; ?>
                                            <?php if ($isOverSvcBdg): ?>
                                            <span style="background:var(--bo-danger-bg,#FEF2F2);color:var(--bo-danger,#B91C1C);font-size:11px;font-weight:700;padding:2px 8px;border-radius:9999px">
                                                Vượt ngân sách DV
                                            </span>
                                            <?php endif; ?>
                                            <?php if ($svcIdx === 0 && !$isOverSvcBdg): ?>
                                            <span style="background:var(--bo-success-bg,#F0FDF4);color:var(--bo-success,#15803D);font-size:11px;font-weight:700;padding:2px 8px;border-radius:9999px">
                                                Gợi ý phù hợp
                                            </span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($svcReason !== ''): ?>
                                        <div style="font-size:12px;color:var(--bo-text-secondary,#475569);margin-top:3px;line-height:1.45">
                                            <?= e($svcReason) ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div style="text-align:right;white-space:nowrap">
                                    <div class="bo-tabular" style="font-weight:800;color:<?= $isFreeSvc ? 'var(--bo-primary,#0064D2)' : 'var(--bo-cta-text,#C2410C)' ?>">
                                        <?= $svcPrice === null ? 'Báo giá khi xác nhận' : ($isFreeSvc ? 'Miễn phí (0 đ)' : formatPrice($svcPrice)) ?>
                                    </div>
                                    <?php if (!empty($svc['unit'])): ?>
                                    <div style="font-size:11.5px;color:var(--bo-text-muted,#64748B)">/ <?= e((string)$svc['unit']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div class="ai-service-empty-notice" style="font-size:12.5px;color:var(--bo-text-muted,#64748B);padding:2px 0">
                            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                            <?= $svcStatus === 'no_eligible_services'
                                ? 'Hiện không có dịch vụ cộng thêm nào khác ngoài các tiện ích đã bao gồm.'
                                : 'Chỗ nghỉ hiện chưa công bố danh mục dịch vụ cộng thêm.' ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- BƯỚC 6: CHUYỂN SANG CHI TIẾT HOẶC ĐẶT PHÒNG LIỀN MẠCH -->
                    <div class="bo-ai-card__footer">
                        <a href="<?= e($detailUrl) ?>" class="bo-btn bo-btn--secondary ai-card-detail-link" data-base="<?= e($detailBaseUrl) ?>" data-hash="#services">
                            <i class="fa-solid fa-door-open" aria-hidden="true"></i> Xem chi tiết phòng
                        </a>
                        <?php if ($aiCanInstantBook):
                            $ctaEmptyLbl = $isMultiCombo ? 'Đặt tổ hợp phòng này' : 'Chọn phòng ngay';
                            $ctaSelLbl   = $isMultiCombo ? 'Đặt tổ hợp & {n} dịch vụ đã chọn' : 'Chọn phòng & {n} dịch vụ đã chọn';
                        ?>
                        <a href="<?= e($bookUrl) ?>" class="bo-btn bo-btn--cta ai-card-book-link" data-base="<?= e($bookBaseUrl) ?>" data-label-empty="<?= e($ctaEmptyLbl) ?>" data-label-selected="<?= e($ctaSelLbl) ?>">
                            <i class="fa-solid fa-calendar-check" aria-hidden="true"></i> <span class="ai-book-cta-text"><?= e($ctaEmptyLbl) ?></span>
                        </a>
                        <?php else:
                            $consultEmptyLbl = ($aiCapState === BO_CAP_CONDITIONAL_FIT || $aiCapState === BO_CAP_UNKNOWN_CAPACITY)
                                ? 'Kiểm tra sức chứa & gửi yêu cầu'
                                : 'Gửi yêu cầu đặt phòng';
                        ?>
                        <a href="<?= e($consultUrl) ?>" class="bo-btn bo-btn--primary ai-card-book-link" data-base="<?= e($consultBaseUrl) ?>" data-label-empty="<?= e($consultEmptyLbl) ?>" data-label-selected="Gửi yêu cầu &amp; {n} dịch vụ đã chọn">
                            <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <span class="ai-book-cta-text"><?= e($consultEmptyLbl) ?></span>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
    (function () {
        // 0. Khi người dùng bấm F5 / Reload trang đang chứa kết quả cũ -> đưa về trang gợi ý sạch ban đầu
        try {
            var navEntries = performance.getEntriesByType ? performance.getEntriesByType('navigation') : [];
            var isReload = navEntries.length > 0
                ? (navEntries[0].type === 'reload')
                : (performance.navigation && performance.navigation.type === 1);
            if (isReload && window.location.search && window.location.search.length > 1) {
                window.location.replace(window.location.pathname);
                return;
            }
        } catch (e) {}

        // 1. Đồng bộ nút chọn dịch vụ đi kèm chủ động (AI-OPTIN-P1-01: chỉ gắn ai_svc[] + ai_svc_confirmed=1 khi khách tích)
        function syncAiCardLinks(card) {
            var cbs = card.querySelectorAll('.ai-card-svc-cb');
            var selected = [];
            cbs.forEach(function (cb) {
                var row = cb.closest('.ai-service-item');
                if (row) row.classList.toggle('is-selected', cb.checked);
                if (cb.checked) {
                    var sid = parseInt(cb.value, 10);
                    if (sid > 0) selected.push(sid);
                }
            });
            var countEl = card.querySelector('.ai-card-svc-count');
            if (countEl) {
                countEl.textContent = selected.length > 0
                    ? ('Đã chọn ' + selected.length + ' dịch vụ')
                    : 'Đã chọn 0 dịch vụ (tùy chọn)';
            }
            var qs = selected.length > 0
                ? (selected.map(function (id) { return 'ai_svc[]=' + encodeURIComponent(id); }).join('&') + '&ai_svc_confirmed=1')
                : '';
            card.querySelectorAll('.ai-card-book-link, .ai-card-detail-link').forEach(function (link) {
                var base = link.getAttribute('data-base') || '';
                if (!base) return;
                var hash = link.getAttribute('data-hash') || '';
                var url = base + (qs ? (base.indexOf('?') === -1 ? '?' : '&') + qs : '') + hash;
                link.setAttribute('href', url);
                var ctaSpan = link.querySelector('.ai-book-cta-text');
                if (ctaSpan) {
                    var lblEmpty = link.getAttribute('data-label-empty') || '';
                    var lblSel   = link.getAttribute('data-label-selected') || '';
                    if (selected.length > 0 && lblSel) {
                        ctaSpan.textContent = lblSel.replace('{n}', String(selected.length));
                    } else if (lblEmpty) {
                        ctaSpan.textContent = lblEmpty;
                    }
                }
            });
        }
        document.querySelectorAll('.ai-rec-card[data-ai-card]').forEach(function (card) {
            card.querySelectorAll('.ai-card-svc-cb').forEach(function (cb) {
                cb.addEventListener('change', function () { syncAiCardLinks(card); });
            });
            syncAiCardLinks(card);
        });

        // 2. Đồng bộ ngày nhận/trả phòng (checkout.min = checkin + 1 ngày) & số đêm trực tiếp
        var form   = document.getElementById('aiRecommendationForm');
        var ci     = document.getElementById('ai_checkin');
        var co     = document.getElementById('ai_checkout');
        var nBadge = document.getElementById('aiNightsBadge');
        var md     = document.getElementById('ai_manual_dates');
        var ad     = document.getElementById('ai_adults');
        var ch     = document.getElementById('ai_children');
        var mg     = document.getElementById('ai_manual_guests');
        var td     = document.getElementById('trip_description');

        function addDaysYmd(ymd, days) {
            var parts = (ymd || '').split('-');
            if (parts.length !== 3) return '';
            var d = new Date(Date.UTC(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10)));
            if (isNaN(d.getTime())) return '';
            d.setUTCDate(d.getUTCDate() + days);
            return d.toISOString().slice(0, 10);
        }
        function updateNightsDisplay() {
            if (!ci || !co) return;
            var minOut = addDaysYmd(ci.value, 1);
            if (minOut) {
                co.min = minOut;
                if (!co.value || co.value <= ci.value) co.value = minOut;
            }
            if (nBadge && ci.value && co.value) {
                var d1 = Date.parse(ci.value + 'T00:00:00Z');
                var d2 = Date.parse(co.value + 'T00:00:00Z');
                if (!isNaN(d1) && !isNaN(d2) && d2 > d1) {
                    var nDiff = Math.round((d2 - d1) / 86400000);
                    nBadge.textContent = nDiff + ' đêm';
                    var nInp = document.getElementById('ai_nights_input');
                    if (nInp) nInp.value = String(Math.max(1, Math.min(30, nDiff)));
                }
            }
        }
        var nightsInp = document.getElementById('ai_nights_input');
        if (nightsInp) {
            nightsInp.addEventListener('change', function () {
                var n = Math.max(1, Math.min(30, parseInt(nightsInp.value || '1', 10) || 1));
                nightsInp.value = String(n);
                if (ci && co && ci.value) {
                    co.value = addDaysYmd(ci.value, n);
                    if (md) md.value = '1';
                    updateNightsDisplay();
                }
            });
        }
        document.querySelectorAll('[data-num-step]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var tid = btn.getAttribute('data-num-target');
                var step = parseInt(btn.getAttribute('data-num-step') || '0', 10);
                var inp = tid ? document.getElementById(tid) : null;
                if (!inp) return;
                var minV = parseInt(inp.getAttribute('min') || '0', 10);
                var maxV = parseInt(inp.getAttribute('max') || '99', 10);
                var curV = parseInt(inp.value || String(minV), 10) || minV;
                var nextV = Math.max(minV, Math.min(maxV, curV + step));
                inp.value = String(nextV);
                inp.dispatchEvent(new Event('change', { bubbles: true }));
            });
        });
        if (ci) ci.addEventListener('change', function () { if (md) md.value = '1'; updateNightsDisplay(); });
        if (co) co.addEventListener('change', function () { if (md) md.value = '1'; updateNightsDisplay(); });
        if (ad) ad.addEventListener('change', function () { if (mg) mg.value = '1'; });
        if (ch) ch.addEventListener('change', function () { if (mg) mg.value = '1'; });
        if (td) {
            td.addEventListener('input', function () {
                if (md) md.value = '0';
                if (mg) mg.value = '0';
            });
        }
        updateNightsDisplay();

        // 2b. Đồng bộ Chế độ phòng (auto vs manual) & Địa danh (landmark_slug -> lat/lng/radius)
        var rmModeSel = document.getElementById('ai_room_mode');
        var rmInp     = document.getElementById('ai_rooms');
        if (rmModeSel && rmInp) {
            rmModeSel.addEventListener('change', function () {
                var isAuto = (rmModeSel.value === 'auto');
                rmInp.disabled = isAuto;
                if (isAuto) {
                    rmInp.removeAttribute('required');
                    rmInp.value = '';
                } else {
                    rmInp.setAttribute('required', 'required');
                    if (!rmInp.value) rmInp.value = '1';
                }
            });
        }
        var lmSel = document.getElementById('ai_landmark_slug');
        if (lmSel) {
            lmSel.addEventListener('change', function () {
                var opt = lmSel.options[lmSel.selectedIndex];
                var elLat = document.getElementById('ai_dest_lat');
                var elLng = document.getElementById('ai_dest_lng');
                var elPlc = document.getElementById('ai_dest_place');
                var elSrc = document.getElementById('ai_dest_source');
                var radS  = document.getElementById('ai_radius_km');
                if (opt && opt.value) {
                    if (elLat) elLat.value = opt.getAttribute('data-lat') || '';
                    if (elLng) elLng.value = opt.getAttribute('data-lng') || '';
                    if (elPlc) elPlc.value = opt.textContent.trim();
                    if (elSrc) elSrc.value = 'db_landmark';
                    if (radS && !radS.value && opt.getAttribute('data-radius')) {
                        var defR = Math.round(parseFloat(opt.getAttribute('data-radius')));
                        radS.value = String(defR);
                    }
                } else {
                    if (elSrc && elSrc.value === 'db_landmark') {
                        if (elLat) elLat.value = '';
                        if (elLng) elLng.value = '';
                        if (elPlc) elPlc.value = '';
                        elSrc.value = '';
                    }
                }
            });
        }

        // 3. Preset ngân sách nhanh + đồng bộ hidden strict_budget / bookable_only
        var budgetInput = document.getElementById('ai_budget');
        var strictCb    = document.getElementById('aiStrictBudgetCb');
        var strictHid   = document.getElementById('ai_strict_budget_hidden');
        var bookCb      = document.getElementById('aiBookableOnlyCb');
        var bookHid     = document.getElementById('ai_bookable_only_hidden');

        if (strictCb && strictHid) {
            strictCb.addEventListener('change', function () {
                strictHid.value = strictCb.checked ? '1' : '0';
            });
        }
        if (bookCb && bookHid) {
            bookCb.addEventListener('change', function () {
                bookHid.value = bookCb.checked ? '1' : '0';
            });
        }
        document.querySelectorAll('[data-budget-preset]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var val = parseInt(btn.getAttribute('data-budget-preset') || '0', 10);
                if (budgetInput) budgetInput.value = val > 0 ? String(val) : '';
                document.querySelectorAll('[data-budget-preset]').forEach(function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
            });
        });

        // 3b. Chip chọn nhanh 1-chạm + Lọc Địa danh theo đúng Tỉnh / Thành phố đang chọn
        var citySel   = document.getElementById('ai_city');
        var tripInp   = document.getElementById('ai_trip_type');
        var svcInp    = document.getElementById('ai_service_needs');

        var allLandmarkCatalog = [];
        if (lmSel) {
            lmSel.querySelectorAll('option[value]').forEach(function (opt) {
                if (!opt.value) return;
                allLandmarkCatalog.push({
                    value:  opt.value,
                    label:  opt.textContent.trim(),
                    lat:    opt.getAttribute('data-lat') || '',
                    lng:    opt.getAttribute('data-lng') || '',
                    radius: opt.getAttribute('data-radius') || '',
                    city:   opt.getAttribute('data-city') || '',
                    region: opt.getAttribute('data-region') || 'Khác'
                });
            });
        }
        function normVi(s) {
            return String(s || '').toLowerCase()
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').trim();
        }
        function filterLandmarksByCity(selectedCity) {
            if (!lmSel) return;
            var prevVal = lmSel.value || '';
            var normCity = normVi(selectedCity);
            var matched = allLandmarkCatalog.filter(function (item) {
                if (!normCity) return true;
                var nItemCity = normVi(item.city);
                var nItemReg  = normVi(item.region);
                return nItemCity === normCity || nItemReg === normCity
                    || (nItemCity && normCity.indexOf(nItemCity) !== -1)
                    || (nItemCity && nItemCity.indexOf(normCity) !== -1);
            });

            lmSel.innerHTML = '';
            var defOpt = document.createElement('option');
            defOpt.value = '';
            defOpt.textContent = matched.length === 0 && selectedCity
                ? ('-- Chưa có địa danh nổi bật tại ' + selectedCity + ' --')
                : (selectedCity ? ('-- Tất cả khu vực tại ' + selectedCity + ' (' + matched.length + ' địa danh) --') : '-- Không giới hạn khu vực --');
            lmSel.appendChild(defOpt);

            var groups = {};
            matched.forEach(function (item) {
                if (!groups[item.region]) groups[item.region] = [];
                groups[item.region].push(item);
            });
            var regionKeys = Object.keys(groups);
            var keepPrev = false;
            regionKeys.forEach(function (rKey) {
                var container = regionKeys.length > 1 ? document.createElement('optgroup') : lmSel;
                if (regionKeys.length > 1) {
                    container.label = rKey;
                    lmSel.appendChild(container);
                }
                groups[rKey].forEach(function (item) {
                    var o = document.createElement('option');
                    o.value = item.value;
                    o.textContent = item.label;
                    o.setAttribute('data-lat', item.lat);
                    o.setAttribute('data-lng', item.lng);
                    o.setAttribute('data-radius', item.radius);
                    o.setAttribute('data-city', item.city);
                    o.setAttribute('data-region', item.region);
                    if (item.value === prevVal) {
                        o.selected = true;
                        keepPrev = true;
                    }
                    container.appendChild(o);
                });
            });

            if (prevVal && !keepPrev) {
                lmSel.value = '';
                lmSel.dispatchEvent(new Event('change'));
            }
        }

        document.querySelectorAll('[data-city-preset]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var val = btn.getAttribute('data-city-preset') || '';
                if (citySel) citySel.value = val;
                document.querySelectorAll('[data-city-preset]').forEach(function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
                filterLandmarksByCity(val);
            });
        });
        if (citySel) {
            citySel.addEventListener('change', function () {
                var cur = citySel.value || '';
                document.querySelectorAll('[data-city-preset]').forEach(function (b) {
                    b.classList.toggle('is-active', (b.getAttribute('data-city-preset') || '') === cur);
                });
                filterLandmarksByCity(cur);
            });
            filterLandmarksByCity(citySel.value || '');
        }

        document.querySelectorAll('[data-nights-preset]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var n = parseInt(btn.getAttribute('data-nights-preset') || '1', 10);
                if (ci && co && ci.value) {
                    co.value = addDaysYmd(ci.value, n);
                    if (md) md.value = '1';
                    updateNightsDisplay();
                }
                document.querySelectorAll('[data-nights-preset],[data-weekend-preset]').forEach(function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
            });
        });
        document.querySelectorAll('[data-weekend-preset]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var now = new Date();
                var day = now.getDay(); // 0=Sun..6=Sat
                var daysToSat = (6 - day + 7) % 7;
                if (daysToSat === 0) daysToSat = 7;
                var sat = new Date(Date.UTC(now.getFullYear(), now.getMonth(), now.getDate() + daysToSat));
                var sun = new Date(Date.UTC(now.getFullYear(), now.getMonth(), now.getDate() + daysToSat + 1));
                if (ci && co) {
                    ci.value = sat.toISOString().slice(0, 10);
                    co.value = sun.toISOString().slice(0, 10);
                    if (md) md.value = '1';
                    updateNightsDisplay();
                }
                document.querySelectorAll('[data-nights-preset],[data-weekend-preset]').forEach(function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
            });
        });

        document.querySelectorAll('[data-guest-preset]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var parts = (btn.getAttribute('data-guest-preset') || '2,0,auto').split(',');
                if (ad) ad.value = parts[0] || '2';
                if (ch) ch.value = parts[1] || '0';
                if (mg) mg.value = '1';
                if (rmModeSel && parts[2]) {
                    rmModeSel.value = parts[2];
                    rmModeSel.dispatchEvent(new Event('change'));
                }
                document.querySelectorAll('[data-guest-preset]').forEach(function (b) {
                    b.classList.toggle('is-active', b === btn);
                });
            });
        });

        function syncServiceChipsToInput() {
            if (!svcInp) return;
            var picked = [];
            document.querySelectorAll('.bo-wiz-svc-chip.is-active').forEach(function (b) {
                var v = b.getAttribute('data-svc-chip') || '';
                if (v) picked.push(v);
            });
            svcInp.value = picked.join(', ');
        }
        document.querySelectorAll('.bo-wiz-svc-chip').forEach(function (btn) {
            btn.addEventListener('click', function () {
                btn.classList.toggle('is-active');
                syncServiceChipsToInput();
            });
        });

        var scenarioPresets = {
            nghi_duong: {
                title: 'Gợi ý cho chuyến Du lịch nghỉ dưỡng',
                speech: 'Đi nghỉ dưỡng thì ưu tiên <strong>view đẹp &amp; thư giãn</strong>! Chọn tiện ích biển/hồ bơi và dịch vụ spa bạn thích rồi bấm Gợi ý nhé.',
                ams: ['15', '7', '2', '8'],
                beds: [],
                svcs: ['Bữa sáng', 'Spa'],
                highlightLandmark: false
            },
            cong_tac: {
                title: 'Gợi ý cho chuyến Đi công tác',
                speech: 'Đi công tác cần <strong>gần nơi làm việc, Wifi mạnh &amp; đúng giờ</strong>! Chọn khu vực công tác ở trên và các dịch vụ giặt ủi/đưa đón phù hợp nhé.',
                ams: ['1', '20', '6', '3'],
                beds: [],
                svcs: ['Bữa sáng', 'Giặt ủi', 'Đưa đón sân bay'],
                highlightLandmark: true
            },
            gia_dinh: {
                title: 'Gợi ý cho Gia đình / Nhóm đoàn',
                speech: 'Đi cùng gia đình hoặc theo đoàn cần <strong>phòng gần nhau &amp; đủ sức chứa</strong>! Mình đã bật chế độ tự chia tổ hợp phòng tối ưu cho đoàn của bạn.',
                ams: ['9', '8', '3', '2'],
                beds: ['connecting', 'family'],
                svcs: ['Bữa sáng', 'Bãi đỗ xe'],
                guests: [4, 2],
                highlightLandmark: false
            },
            cap_doi: {
                title: 'Gợi ý cho chuyến đi Cặp đôi',
                speech: 'Chuyến đi lãng mạn cho 2 người! Mình mở sẵn <strong>giường King, ban công ngắm cảnh &amp; bồn tắm</strong> để bạn chọn nhé.',
                ams: ['15', '16', '7'],
                beds: ['king'],
                svcs: ['Bữa sáng', 'Spa'],
                guests: [2, 0],
                highlightLandmark: false
            },
            nhom_ban: {
                title: 'Gợi ý cho Nhóm bạn',
                speech: 'Đi nhóm bạn cần <strong>nhiều giường riêng, ở gần nhau &amp; tối ưu chi phí</strong>! Điều chỉnh số thành viên rồi bấm Gợi ý nhé.',
                ams: ['2', '1', '3'],
                beds: ['twin', 'connecting'],
                svcs: ['Bữa sáng', 'Bãi đỗ xe'],
                guests: [4, 0],
                highlightLandmark: false
            }
        };

        var ctxBox    = document.getElementById('boCtxDynamicBox');
        var ctxEmpty  = document.getElementById('boCtxEmptyHint');
        var ctxBody   = document.getElementById('boCtxContent');
        var ctxTitle  = document.getElementById('boCtxTitleText');
        var booSpeech = document.getElementById('boMascotSpeech');
        var defaultBooSpeech = booSpeech ? booSpeech.innerHTML : '';

        function applyScenarioForm(scKey, autoCheckDefaults) {
            var cfg = scKey ? scenarioPresets[scKey] : null;
            if (lmSel) lmSel.classList.toggle('bo-field-highlight', !!(cfg && cfg.highlightLandmark));

            if (!cfg) {
                if (ctxBox) ctxBox.classList.remove('is-active');
                if (ctxEmpty) ctxEmpty.style.display = 'flex';
                if (ctxBody) ctxBody.style.display = 'none';
                if (booSpeech) booSpeech.innerHTML = defaultBooSpeech;
                document.querySelectorAll('.bo-ctx-item').forEach(function (el) {
                    el.style.display = 'none';
                    var inp = el.querySelector('input');
                    if (inp) { inp.checked = false; inp.disabled = true; }
                    if (el.classList.contains('bo-wiz-svc-chip')) el.classList.remove('is-active');
                });
                syncServiceChipsToInput();
                return;
            }

            if (ctxBox) ctxBox.classList.add('is-active');
            if (ctxEmpty) ctxEmpty.style.display = 'none';
            if (ctxBody) ctxBody.style.display = 'block';
            if (ctxTitle) ctxTitle.textContent = cfg.title;
            if (booSpeech) booSpeech.innerHTML = cfg.speech;

            document.querySelectorAll('.bo-ctx-item').forEach(function (el) {
                var ctxList = (el.getAttribute('data-ctx') || '').split(/\s+/);
                var show = ctxList.indexOf(scKey) !== -1;
                el.style.display = show ? '' : 'none';
                var inp = el.querySelector('input');
                if (inp) {
                    inp.disabled = !show;
                    if (!show) {
                        inp.checked = false;
                    } else if (autoCheckDefaults) {
                        if (inp.classList.contains('bo-wiz-am-cb')) {
                            inp.checked = cfg.ams.indexOf(inp.value) !== -1;
                        } else if (inp.classList.contains('bo-wiz-bed-cb')) {
                            inp.checked = cfg.beds.indexOf(inp.value) !== -1;
                        }
                    }
                }
                if (el.classList.contains('bo-wiz-svc-chip')) {
                    if (!show) {
                        el.classList.remove('is-active');
                    } else if (autoCheckDefaults) {
                        var lbl = el.getAttribute('data-svc-chip') || '';
                        el.classList.toggle('is-active', cfg.svcs.indexOf(lbl) !== -1);
                    }
                }
            });
            syncServiceChipsToInput();

            if (autoCheckDefaults && cfg.guests && ad && ch) {
                ad.value = String(cfg.guests[0]);
                ch.value = String(cfg.guests[1]);
                if (mg) mg.value = '1';
                if (rmModeSel) {
                    rmModeSel.value = 'auto';
                    rmModeSel.dispatchEvent(new Event('change'));
                }
            }
        }

        document.querySelectorAll('.bo-wiz-sc-btn[data-scenario]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var scKey = btn.getAttribute('data-scenario') || '';
                var wasActive = btn.classList.contains('is-active');
                document.querySelectorAll('.bo-wiz-sc-btn[data-scenario]').forEach(function (b) {
                    b.classList.remove('is-active');
                });
                if (wasActive) {
                    if (tripInp) tripInp.value = '';
                    applyScenarioForm('', false);
                    return;
                }
                btn.classList.add('is-active');
                if (tripInp) tripInp.value = scKey;
                applyScenarioForm(scKey, true);
            });
        });

        // Đồng bộ lời chào & tiêu đề đúng ngữ cảnh nếu trang tải lại từ URL đã chọn kịch bản
        if (tripInp && tripInp.value && scenarioPresets[tripInp.value]) {
            applyScenarioForm(tripInp.value, false);
        }

        // 4. Nút GPS "Gần vị trí hiện tại"
        var gpsBtn    = document.getElementById('aiBtnUseGps');
        var gpsStatus = document.getElementById('aiGpsStatus');
        var radSel    = document.getElementById('ai_radius_km');
        if (gpsBtn && form) {
            gpsBtn.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    if (gpsStatus) {
                        gpsStatus.style.display = 'block';
                        gpsStatus.textContent = 'Trình duyệt không hỗ trợ định vị GPS. Bạn hãy chọn vị trí trên bản đồ bên dưới.';
                    }
                    return;
                }
                if (gpsStatus) {
                    gpsStatus.style.display = 'block';
                    gpsStatus.textContent = 'Đang lấy vị trí hiện tại của bạn...';
                }
                navigator.geolocation.getCurrentPosition(
                    function (pos) {
                        var lat = pos.coords.latitude;
                        var lng = pos.coords.longitude;
                        var elLat = document.getElementById('ai_dest_lat');
                        var elLng = document.getElementById('ai_dest_lng');
                        var elPlc = document.getElementById('ai_dest_place');
                        var elSrc = document.getElementById('ai_dest_source');
                        if (elLat) elLat.value = lat.toFixed(6);
                        if (elLng) elLng.value = lng.toFixed(6);
                        if (elPlc) elPlc.value = 'Vị trí của tôi';
                        if (elSrc) elSrc.value = 'geolocation';
                        if (radSel && !radSel.value) radSel.value = '10';
                        form.submit();
                    },
                    function () {
                        if (gpsStatus) {
                            gpsStatus.style.display = 'block';
                            gpsStatus.textContent = 'Không thể truy cập vị trí hiện tại. Bạn có thể chọn Tỉnh/Thành phố hoặc ghim trực tiếp trên bản đồ.';
                        }
                    },
                    { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 }
                );
            });
        }
    })();
    </script>
</main>
</div>
</div>
<?php include 'includes/footer.php'; ?>
