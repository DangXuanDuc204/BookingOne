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

// [BC179 DEF-178A-03/04] Hỗ trợ đủ 3 phạm vi ngân sách + tùy chọn tính gồm thuế/phí (0 hằng số cứng 10%)
$defaultAiBudgetScope = ($roomMode === 'auto' || ($rooms !== null && $rooms >= 2)) ? 'per_night_total' : 'per_room_night';
$budgetScope = function_exists('boNormalizeBudgetScope')
    ? boNormalizeBudgetScope(isset($_GET['budget_scope']) ? (string)$_GET['budget_scope'] : (string)($tripCtx['budget_scope'] ?? $defaultAiBudgetScope), $defaultAiBudgetScope)
    : $defaultAiBudgetScope;
$budgetIncludesTax = array_key_exists('budget_includes_tax', $_GET) || array_key_exists('include_tax_in_budget', $_GET)
    ? in_array(strtolower(trim((string)($_GET['budget_includes_tax'] ?? $_GET['include_tax_in_budget'] ?? '0'))), ['1', 'true', 'yes', 'on'], true)
    : !empty($tripCtx['budget_includes_tax']);
$freeTextIntent = array_key_exists('free_text_intent', $_GET)
    ? (function_exists('boSanitizeFreeTextIntent') ? boSanitizeFreeTextIntent((string)$_GET['free_text_intent']) : trim((string)$_GET['free_text_intent']))
    : (string)($tripCtx['free_text_intent'] ?? '');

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

$apiResult       = callFlaskRecommendationApi($apiPayload);
if (!$apiResult['ok'] && $roomMode === 'auto' && ($apiResult['error_code'] ?? '') === 'invalid_rooms') {
    $retryAiPayload = $apiPayload;
    $retryAiPayload['rooms'] = max(1, min(20, (int)ceil($adults / 2)));
    $apiResult = callFlaskRecommendationApi($retryAiPayload);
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
.bo-ai-pill-radio input{position:absolute;opacity:0;width:1px;height:1px;pointer-events:none}
.bo-ai-pill-radio span{display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:0 13px;border-radius:9999px;border:1px solid var(--bo-border-strong,#CBD5E1);background:#FFFFFF;color:var(--bo-text-secondary,#475569);font-size:13px;font-weight:600;transition:all var(--bo-transition,160ms ease)}
.bo-ai-pill-radio input:checked + span{background:var(--bo-primary-soft,#EFF6FF);border-color:var(--bo-primary,#0064D2);color:var(--bo-primary,#0064D2);font-weight:700}
.bo-ai-pill-radio input:focus-visible + span{outline:var(--bo-focus-ring);outline-offset:2px}

.bo-ai-preset-btn{display:inline-flex;align-items:center;gap:5px;min-height:32px;padding:0 11px;border-radius:9999px;border:1px solid var(--bo-border-strong,#CBD5E1);background:#FFFFFF;color:var(--bo-text-secondary,#475569);font-size:12.5px;font-weight:600;cursor:pointer;transition:all var(--bo-transition,160ms ease)}
.bo-ai-preset-btn:hover,.bo-ai-preset-btn.is-active{background:var(--bo-primary-soft,#EFF6FF);border-color:var(--bo-primary,#0064D2);color:var(--bo-primary,#0064D2)}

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

<div class="user-page bo-ai-page">
<div class="container">
<div class="<?= $isLogged ? 'user-layout' : '' ?>">
<?php if ($isLogged) include 'includes/user-sidebar.php'; ?>

<main id="mainContent" class="<?= $isLogged ? 'user-content' : '' ?>">
    <header class="bo-ai-hero">
        <h1><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Tìm phòng phù hợp với chuyến đi của bạn</h1>
        <p>Chọn điểm đến, ngày lưu trú, loại hình và ngân sách — BookingOne đề xuất hạng phòng còn trống phù hợp nhất với lịch trình của bạn.</p>
    </header>

    <!-- ═══ THANH TIẾN TRÌNH 6 BƯỚC OTA ═══ -->
    <nav class="bo-ai-stepper" aria-label="Quy trình chọn phòng 6 bước">
        <span class="bo-ai-stepper__item <?= ($city !== '' || !empty($destState['has_destination'])) ? 'is-done' : 'is-active' ?>">
            <i class="fa-solid fa-location-dot" aria-hidden="true"></i> 1. Điểm đến
        </span>
        <span class="bo-ai-stepper__item is-done">
            <i class="fa-regular fa-calendar" aria-hidden="true"></i> 2. Ngày &amp; Khách
        </span>
        <span class="bo-ai-stepper__item <?= ($propertyType !== '' || $budget !== null) ? 'is-done' : 'is-active' ?>">
            <i class="fa-solid fa-sliders" aria-hidden="true"></i> 3. Loại hình &amp; Ngân sách
        </span>
        <span class="bo-ai-stepper__item <?= !empty($recommendations) ? 'is-active' : '' ?>">
            <i class="fa-solid fa-bed" aria-hidden="true"></i> 4. Kết quả phòng
        </span>
        <span class="bo-ai-stepper__item">
            <i class="fa-solid fa-concierge-bell" aria-hidden="true"></i> 5. Dịch vụ chọn thêm
        </span>
        <span class="bo-ai-stepper__item">
            <i class="fa-solid fa-calendar-check" aria-hidden="true"></i> 6. Đặt phòng
        </span>
    </nav>

    <?php if (function_exists('boRenderTripContextSummaryBar')) {
        echo boRenderTripContextSummaryBar([
            'context'       => $tripCtx,
            'base_url'      => BASE_URL . 'goi-y-khach-san.php',
            'preserve_keys' => [],
        ]);
    } ?>

    <!-- ═══ FORM TÌM PHÒNG 3 BƯỚC ĐẦU (LUÔN HIỂN THỊ CÁC TRƯỜNG CỐT LÕI & NÚT TÌM KIẾM) ═══ -->
    <section class="bo-ai-panel" id="aiCriteriaFormSection" aria-label="Tiêu chí tìm kiếm chỗ nghỉ">
        <form method="GET" action="<?= BASE_URL ?>goi-y-khach-san.php" id="aiRecommendationForm">
            <input type="hidden" name="dest_lat"      id="ai_dest_lat"    value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_lat']) : '' ?>">
            <input type="hidden" name="dest_lng"      id="ai_dest_lng"    value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_lng']) : '' ?>">
            <input type="hidden" name="dest_place"    id="ai_dest_place"  value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_place']) : '' ?>">
            <input type="hidden" name="dest_source"   id="ai_dest_source" value="<?= !empty($destState['has_destination']) ? e((string)$destState['dest_source']) : '' ?>">
            <input type="hidden" name="manual_dates"  id="ai_manual_dates"  value="<?= $manualDatesFlag ? '1' : '0' ?>">
            <input type="hidden" name="manual_guests" id="ai_manual_guests" value="<?= $manualGuestsFlag ? '1' : '0' ?>">
            <input type="hidden" name="strict_budget" id="ai_strict_budget_hidden" value="<?= $strictBudget ? '1' : '0' ?>">
            <input type="hidden" name="bookable_only" id="ai_bookable_only_hidden" value="<?= $bookableOnly ? '1' : '0' ?>">

            <!-- BƯỚC 1: ĐIỂM ĐẾN, GPS & BÁN KÍNH -->
            <div class="bo-ai-step-block">
                <div class="bo-ai-step-title">
                    <span class="bo-ai-step-num">1</span>
                    <span>Điểm đến, Vị trí bản đồ &amp; Bán kính</span>
                </div>
                <div class="bo-ai-grid" style="align-items:end">
                    <div class="bo-ai-field">
                        <label for="ai_city"><i class="fa-solid fa-city" aria-hidden="true"></i> Tỉnh / Thành phố</label>
                        <select id="ai_city" name="city">
                            <option value="" <?= $city === '' ? 'selected' : '' ?>>Toàn quốc</option>
                            <?php foreach ($danhSachTinhThanh as $tt):
                                $ttLabel = (string)$tt['Ten_Tinh_Thanh'];
                            ?>
                            <option value="<?= e($ttLabel) ?>" <?= $city === $ttLabel ? 'selected' : '' ?>><?= e($ttLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_landmark_slug"><i class="fa-solid fa-landmark" aria-hidden="true"></i> Địa danh du lịch (41 điểm xác minh)</label>
                        <select id="ai_landmark_slug" name="landmark_slug">
                            <option value="" <?= $aiLandmarkSlug === '' ? 'selected' : '' ?>>-- Không chọn địa danh --</option>
                            <?php foreach ($aiLandmarksByRegion as $regName => $regLandmarks): ?>
                            <optgroup label="<?= e($regName) ?>">
                                <?php foreach ($regLandmarks as $lmOpt): ?>
                                <option value="<?= e((string)$lmOpt['Slug']) ?>"
                                        data-lat="<?= e((string)$lmOpt['Vi_Do']) ?>"
                                        data-lng="<?= e((string)$lmOpt['Kinh_Do']) ?>"
                                        data-radius="<?= e((string)$lmOpt['Ban_Kinh_Mac_Dinh_Km']) ?>"
                                        <?= $aiLandmarkSlug === (string)$lmOpt['Slug'] ? 'selected' : '' ?>>
                                    <?= e((string)$lmOpt['Ten_Dia_Danh']) ?>
                                </option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_radius_km" title="Khoảng cách đường chim bay (Haversine)"><i class="fa-solid fa-bullseye" aria-hidden="true"></i> Bán kính đường chim bay</label>
                        <select id="ai_radius_km" name="radius_km" <?= empty($destState['has_destination']) ? 'aria-describedby="aiRadiusHint"' : '' ?>>
                            <option value="" <?= $radiusKm === null ? 'selected' : '' ?>>Không giới hạn bán kính</option>
                            <?php foreach ([2, 3, 5, 8, 10, 20] as $rOpt): ?>
                            <option value="<?= $rOpt ?>" <?= ($radiusKm !== null && abs($radiusKm - (float)$rOpt) < 0.05) ? 'selected' : '' ?>>Trong vòng <?= $rOpt ?> km</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <button type="button" id="aiBtnUseGps" class="bo-btn bo-btn--secondary" style="width:100%">
                            <i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> Gần vị trí hiện tại (GPS)
                        </button>
                    </div>
                </div>
                <div id="aiRadiusHint" style="font-size:12px;color:var(--bo-text-muted,#64748B);margin-top:6px">
                    <?php if (!empty($destState['has_destination'])): ?>
                        <i class="fa-solid fa-circle-check" style="color:var(--bo-success,#15803D)" aria-hidden="true"></i>
                        Đang dùng điểm chọn: <strong><?= e((string)($destState['dest_place'] ?: 'Vị trí đã chọn')) ?></strong><?= $radiusKm !== null ? ' · Bán kính ' . e((string)$radiusKm) . ' km' : '' ?> (Khoảng cách đường chim bay — không phải quãng đường đường bộ).
                    <?php else: ?>
                        Chọn 1 trong 41 địa danh du lịch, ghim trên bản đồ bên dưới hoặc bật GPS để lọc theo khoảng cách đường chim bay.
                    <?php endif; ?>
                </div>
                <div id="aiGpsStatus" role="status" aria-live="polite" style="display:none;margin-top:6px;font-size:12.5px;color:var(--bo-primary,#0064D2);font-weight:600"></div>

                <!-- Mô tả nhanh (tùy chọn, không bao giờ ẩn các ô nhập hoặc nút Tìm phòng!) -->
                <div class="bo-ai-quick-describe">
                    <div class="bo-ai-field">
                        <label for="trip_description" style="color:var(--bo-text,#0F172A);font-weight:700">
                            <i class="fa-regular fa-comment-dots" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Mô tả nhanh chuyến đi (tùy chọn)
                        </label>
                        <textarea id="trip_description" name="trip_description" rows="2"
                                  placeholder="Ví dụ: Gia đình 2 người lớn 1 trẻ em đi Đà Nẵng 2 đêm, thích resort gần biển có hồ bơi"><?= e($tripDescription) ?></textarea>
                    </div>
                    <small style="display:block;color:var(--bo-text-secondary,#475569);margin-top:5px">
                        Nhập ngắn gọn điểm đến, số khách, số đêm và tiện nghi mong muốn — hệ thống sẽ tự điền nhanh các bộ lọc bên dưới.
                    </small>
                    <?php if ($parsedNeeds || $parsedCity !== ''): ?>
                    <div style="margin-top:6px;font-size:12.5px;color:var(--bo-primary,#0064D2);font-weight:600">
                        <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Đã nhận diện: <?= e(implode(' · ', array_unique(array_merge($parsedNeeds, $parsedCity !== '' ? ['Điểm đến: ' . $parsedCity] : [])))) ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- BƯỚC 2: NGÀY LƯU TRÚ, SỐ KHÁCH & SỐ PHÒNG (LUÔN HIỂN THỊ) -->
            <div class="bo-ai-step-block">
                <div class="bo-ai-step-title">
                    <span class="bo-ai-step-num">2</span>
                    <span>Ngày lưu trú, Số khách &amp; Số phòng</span>
                    <span id="aiNightsBadge" class="bo-ai-fact bo-ai-fact--info" style="margin-left:auto;padding:2px 9px;font-size:12px">
                        <?= (int)$stayNightsCount ?> đêm
                    </span>
                </div>

                <?php if ($ambiguousGuestNotice): ?>
                <div id="aiGuestConfirmBanner" role="status" style="margin-bottom:10px;padding:10px 12px;border-radius:8px;background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);color:var(--bo-warning,#B45309);font-size:13px;display:flex;align-items:flex-start;gap:8px">
                    <i class="fa-solid fa-circle-info" style="margin-top:2px" aria-hidden="true"></i>
                    <span>
                        Bạn nhập tổng <strong><?= (int)$totalGuests ?> khách</strong> trong mô tả. Vui lòng kiểm tra lại số <strong>Người lớn</strong> và <strong>Trẻ em</strong> bên dưới để gợi ý sức chứa chính xác nhất.
                    </span>
                </div>
                <?php endif; ?>

                <div class="bo-ai-grid bo-ai-grid--dates">
                    <div class="bo-ai-field">
                        <label for="ai_checkin"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Nhận phòng *</label>
                        <input type="date" id="ai_checkin" name="checkin" value="<?= e($checkin) ?>" min="<?= date('Y-m-d') ?>" required aria-required="true">
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_checkout"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Trả phòng *</label>
                        <input type="date" id="ai_checkout" name="checkout" value="<?= e($checkout) ?>" min="<?= date('Y-m-d', strtotime($checkin . ' +1 day')) ?>" required aria-required="true">
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_adults"><i class="fa-solid fa-user" aria-hidden="true"></i> Người lớn *</label>
                        <input type="number" id="ai_adults" name="adults" min="1" max="20" value="<?= (int)$adults ?>" required aria-required="true">
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_children"><i class="fa-solid fa-child" aria-hidden="true"></i> Trẻ em</label>
                        <input type="number" id="ai_children" name="children" min="0" max="10" value="<?= (int)$children ?>">
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_room_mode"><i class="fa-solid fa-sliders" aria-hidden="true"></i> Chế độ phòng</label>
                        <select id="ai_room_mode" name="room_mode">
                            <option value="auto" <?= $roomMode === 'auto' ? 'selected' : '' ?>>Tự đề xuất tổ hợp phòng</option>
                            <option value="manual" <?= $roomMode === 'manual' ? 'selected' : '' ?>>Tự chọn số phòng</option>
                        </select>
                    </div>
                    <div class="bo-ai-field">
                        <label for="ai_rooms"><i class="fa-solid fa-door-closed" aria-hidden="true"></i> Số phòng</label>
                        <input type="number" id="ai_rooms" name="rooms" min="1" max="20" placeholder="Tự động"
                               value="<?= $roomMode === 'manual' ? (int)$roomsDisplay : '' ?>"
                               <?= $roomMode === 'auto' ? 'disabled' : 'required aria-required="true"' ?>>
                    </div>
                </div>
            </div>

            <!-- BƯỚC 3: LOẠI HÌNH, NGÂN SÁCH & BỘ LỌC NÂNG CAO -->
            <div class="bo-ai-step-block">
                <div class="bo-ai-step-title">
                    <span class="bo-ai-step-num">3</span>
                    <span>Loại hình lưu trú, Ngân sách &amp; Tùy chọn</span>
                </div>

                <!-- Chọn loại hình (Hard Filter) -->
                <div style="margin-bottom:14px">
                    <div style="font-size:12.5px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:7px">
                        Loại hình lưu trú (lọc chính xác theo lựa chọn)
                    </div>
                    <div class="bo-ai-pill-group" role="radiogroup" aria-label="Loại hình lưu trú">
                        <?php foreach ($propertyTypeOptions as $ptVal => $ptMeta): ?>
                        <label class="bo-ai-pill-radio">
                            <input type="radio" name="loai_hinh" value="<?= e($ptVal) ?>" <?= $propertyType === $ptVal ? 'checked' : '' ?>>
                            <span><i class="fa-solid <?= e($ptMeta['icon']) ?>" aria-hidden="true"></i> <?= e($ptMeta['label']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Chọn loại giường & phòng gia đình (BC176) -->
                <?php if (!empty($aiBedCatalog)):
                    $aiPrimaryBeds  = array_filter($aiBedCatalog, static fn($b) => $b['placement'] === 'primary');
                    $aiAdvancedBeds = array_filter($aiBedCatalog, static fn($b) => $b['placement'] === 'advanced');
                    $aiHasAdvBed    = !empty(array_intersect($bedTypes, array_keys($aiAdvancedBeds)));
                ?>
                <div style="margin-bottom:14px">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:7px">
                        <span style="font-size:12.5px;font-weight:600;color:var(--bo-text-secondary,#475569)">
                            Cấu hình giường &amp; phòng gia đình (dữ liệu giường thực tế)
                        </span>
                        <div style="display:inline-flex;align-items:center;gap:6px;font-size:12px">
                            <span style="color:var(--bo-text-muted,#64748B);font-weight:600">Chế độ:</span>
                            <label class="bo-ai-pill-radio">
                                <input type="radio" name="bed_mode" value="required" <?= $bedMode !== 'preferred' ? 'checked' : '' ?>>
                                <span style="min-height:28px;padding:0 10px;font-size:12px">Bắt buộc</span>
                            </label>
                            <label class="bo-ai-pill-radio">
                                <input type="radio" name="bed_mode" value="preferred" <?= $bedMode === 'preferred' ? 'checked' : '' ?>>
                                <span style="min-height:28px;padding:0 10px;font-size:12px">Ưu tiên</span>
                            </label>
                        </div>
                    </div>
                    <div class="bo-ai-pill-group" role="group" aria-label="Loại giường và phòng gia đình">
                        <?php foreach ($aiPrimaryBeds as $bTok => $bMeta):
                            $isBedSel = in_array($bTok, $bedTypes, true);
                        ?>
                        <label class="bo-ai-pill-radio">
                            <input type="checkbox" name="bed_types[]" value="<?= e($bTok) ?>" <?= $isBedSel ? 'checked' : '' ?>>
                            <span><i class="<?= e($bMeta['icon']) ?>" aria-hidden="true"></i> <?= e($bMeta['label_vi']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <details style="margin-top:8px" <?= $aiHasAdvBed ? 'open' : '' ?>>
                        <summary style="cursor:pointer;font-size:12.5px;font-weight:700;color:var(--bo-primary,#0064D2);list-style:none">
                            <i class="fa-solid fa-sliders fa-xs" aria-hidden="true"></i> Thêm tùy chọn giường &amp; phòng nâng cao
                        </summary>
                        <div class="bo-ai-pill-group" style="margin-top:8px">
                            <?php foreach ($aiAdvancedBeds as $bTok => $bMeta):
                                $isBedSel = in_array($bTok, $bedTypes, true);
                            ?>
                            <label class="bo-ai-pill-radio">
                                <input type="checkbox" name="bed_types[]" value="<?= e($bTok) ?>" <?= $isBedSel ? 'checked' : '' ?>>
                                <span><i class="<?= e($bMeta['icon']) ?>" aria-hidden="true"></i> <?= e($bMeta['label_vi']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                </div>
                <?php endif; ?>

                <!-- Ngân sách tối đa + Phạm vi ngân sách + Thuế/phí + Kênh đặt phòng -->
                <?php
                $aiBudgetScopeOptions = function_exists('boGetBudgetScopeCatalog')
                    ? boGetBudgetScopeCatalog()
                    : [
                        'per_night_total' => ['label' => 'Tổng mỗi đêm (tất cả phòng)', 'unit_vi' => '/đêm'],
                        'per_room_night'  => ['label' => 'Tối đa mỗi phòng / mỗi đêm', 'unit_vi' => '/phòng/đêm'],
                        'total_stay'      => ['label' => 'Cả kỳ nghỉ', 'unit_vi' => ' cả kỳ nghỉ'],
                    ];
                ?>
                <div class="bo-ai-grid" style="align-items:start">
                    <div class="bo-ai-field">
                        <label for="ai_budget"><i class="fa-solid fa-wallet" aria-hidden="true"></i> Ngân sách tối đa (VNĐ)</label>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
                            <input type="number" id="ai_budget" name="budget" min="100000" step="50000"
                                   placeholder="Không giới hạn (VD: 1500000)"
                                   value="<?= $budget !== null ? e((string)(int)$budget) : '' ?>">
                            <select id="ai_budget_scope" name="budget_scope" aria-label="Phạm vi ngân sách">
                                <?php foreach ($aiBudgetScopeOptions as $bsKey => $bsMeta): ?>
                                <option value="<?= e($bsKey) ?>" <?= $budgetScope === $bsKey ? 'selected' : '' ?>><?= e((string)$bsMeta['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px">
                            <?php foreach ([500000 => '≤ 500k', 1000000 => '≤ 1 triệu', 1500000 => '≤ 1,5 triệu', 2000000 => '≤ 2 triệu', 0 => 'Không giới hạn'] as $bVal => $bLbl):
                                $isActiveB = ($bVal === 0 && $budget === null) || ($bVal > 0 && $budget !== null && abs($budget - $bVal) < 1);
                            ?>
                            <button type="button" class="bo-ai-preset-btn <?= $isActiveB ? 'is-active' : '' ?>" data-budget-preset="<?= (int)$bVal ?>">
                                <?= e($bLbl) ?>
                            </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div style="display:flex;flex-direction:column;gap:10px;padding-top:22px">
                        <label style="display:inline-flex;align-items:flex-start;gap:8px;font-size:13px;color:var(--bo-text,#0F172A);cursor:pointer;font-weight:600">
                            <input type="checkbox" id="aiStrictBudgetCb" <?= $strictBudget ? 'checked' : '' ?> style="margin-top:2px;width:16px;height:16px">
                            <span>Chỉ hiển thị phòng trong mức ngân sách đã nhập</span>
                        </label>
                        <label style="display:inline-flex;align-items:flex-start;gap:8px;font-size:13px;color:var(--bo-text,#0F172A);cursor:pointer;font-weight:600">
                            <input type="checkbox" id="aiBudgetIncTaxCb" name="budget_includes_tax" value="1" <?= $budgetIncludesTax ? 'checked' : '' ?> style="margin-top:2px;width:16px;height:16px">
                            <span>Ngân sách đã bao gồm thuế VAT &amp; phí dịch vụ theo biểu phí đối tác</span>
                        </label>
                        <label style="display:inline-flex;align-items:flex-start;gap:8px;font-size:13px;color:var(--bo-text,#0F172A);cursor:pointer;font-weight:600">
                            <input type="checkbox" id="aiBookableOnlyCb" <?= $bookableOnly ? 'checked' : '' ?> style="margin-top:2px;width:16px;height:16px">
                            <span>Chỉ hiển thị phòng đặt trực tuyến ngay (tắt để gồm cả cơ sở nhận yêu cầu tư vấn)</span>
                        </label>
                    </div>
                </div>

                <!-- Bộ lọc nâng cao thu gọn (KHÔNG chứa các ô cốt lõi hay nút Tìm phòng!) -->
                <details class="bo-ai-advanced" id="aiAdvancedDrawer" <?= $advancedActiveCount > 0 ? 'open' : '' ?>>
                    <summary>
                        <span>
                            <i class="fa-solid fa-sliders" style="color:var(--bo-primary,#0064D2);margin-right:6px" aria-hidden="true"></i>
                            Tùy chọn nâng cao (Mục đích chuyến đi, Tiện nghi, Dịch vụ đi kèm)
                            <?php if ($advancedActiveCount > 0): ?>
                            <span class="bo-ai-fact bo-ai-fact--info" style="margin-left:6px;padding:1px 8px;font-size:11.5px">Đang bật <?= (int)$advancedActiveCount ?></span>
                            <?php endif; ?>
                        </span>
                        <i class="fa-solid fa-chevron-down" style="color:var(--bo-text-muted,#64748B)" aria-hidden="true"></i>
                    </summary>
                    <div class="bo-ai-advanced__body">
                        <div class="bo-ai-grid" style="margin-bottom:14px">
                            <div class="bo-ai-field">
                                <label for="ai_trip_type"><i class="fa-solid fa-suitcase" aria-hidden="true"></i> Loại chuyến đi</label>
                                <select id="ai_trip_type" name="trip_type">
                                    <option value="" <?= $tripType === '' ? 'selected' : '' ?>>Tất cả</option>
                                    <option value="cong_tac" <?= $tripType === 'cong_tac' ? 'selected' : '' ?>>Công tác</option>
                                    <option value="nghi_duong" <?= $tripType === 'nghi_duong' ? 'selected' : '' ?>>Nghỉ dưỡng</option>
                                    <option value="gia_dinh" <?= $tripType === 'gia_dinh' ? 'selected' : '' ?>>Gia đình</option>
                                    <option value="cap_doi" <?= $tripType === 'cap_doi' ? 'selected' : '' ?>>Cặp đôi</option>
                                    <option value="nhom_ban" <?= $tripType === 'nhom_ban' ? 'selected' : '' ?>>Nhóm bạn</option>
                                    <option value="mot_minh" <?= $tripType === 'mot_minh' ? 'selected' : '' ?>>Đi một mình</option>
                                </select>
                            </div>
                            <div class="bo-ai-field">
                                <label for="ai_service_budget"><i class="fa-solid fa-concierge-bell" aria-hidden="true"></i> Ngân sách dịch vụ thêm (VNĐ)</label>
                                <input type="number" id="ai_service_budget" name="service_budget" min="0" step="50000"
                                       placeholder="VD: 200000"
                                       value="<?= $serviceBudget !== null ? e((string)(int)$serviceBudget) : '' ?>">
                            </div>
                            <div class="bo-ai-field">
                                <label for="ai_service_needs"><i class="fa-solid fa-utensils" aria-hidden="true"></i> Nhu cầu dịch vụ thêm</label>
                                <input type="text" id="ai_service_needs" name="service_needs"
                                       placeholder="VD: bữa sáng, đưa đón, spa"
                                       value="<?= e($serviceNeedsText) ?>">
                            </div>
                            <div class="bo-ai-field">
                                <label for="ai_top_n"><i class="fa-solid fa-list-ol" aria-hidden="true"></i> Số kết quả hiển thị</label>
                                <select id="ai_top_n" name="top_n">
                                    <?php foreach ([3, 5, 8, 10] as $nOpt): ?>
                                    <option value="<?= $nOpt ?>" <?= $topN === $nOpt ? 'selected' : '' ?>><?= $nOpt ?> lựa chọn</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px">
                            <div style="background:var(--bo-bg,#F8FAFC);border:1px solid var(--bo-border,#E2E8F0);border-radius:8px;padding:10px 12px">
                                <div style="font-size:12.5px;font-weight:700;color:var(--bo-text,#0F172A);margin-bottom:8px">
                                    <i class="fa-solid fa-check-double" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Tiện nghi bắt buộc phải có
                                </div>
                                <div style="display:flex;flex-wrap:wrap;gap:6px">
                                    <?php foreach ($danhSachTienNghi as $tn):
                                        $tnId   = (int)$tn['Ma_Tien_Nghi'];
                                        $tnName = (string)$tn['Ten_Tien_Nghi'];
                                        $checked = in_array($tnId, $reqAmenityTokens, true) || in_array($tnName, $reqAmenityTokens, true);
                                    ?>
                                    <label style="display:inline-flex;align-items:center;gap:5px;background:#FFFFFF;border:1px solid var(--bo-border-strong,#CBD5E1);border-radius:9999px;padding:4px 10px;font-size:12px;cursor:pointer">
                                        <input type="checkbox" name="required_amenities[]" value="<?= $tnId ?>" <?= $checked ? 'checked' : '' ?>>
                                        <span><?= e($tnName) ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div style="background:var(--bo-bg,#F8FAFC);border:1px solid var(--bo-border,#E2E8F0);border-radius:8px;padding:10px 12px">
                                <div style="font-size:12.5px;font-weight:700;color:var(--bo-text,#0F172A);margin-bottom:8px">
                                    <i class="fa-regular fa-star" style="color:var(--bo-warning,#B45309)" aria-hidden="true"></i> Tiện nghi ưu tiên thêm
                                </div>
                                <div style="display:flex;flex-wrap:wrap;gap:6px">
                                    <?php foreach ($danhSachTienNghi as $tn):
                                        $tnId   = (int)$tn['Ma_Tien_Nghi'];
                                        $tnName = (string)$tn['Ten_Tien_Nghi'];
                                        $checked = in_array($tnId, $prefAmenityTokens, true) || in_array($tnName, $prefAmenityTokens, true);
                                    ?>
                                    <label style="display:inline-flex;align-items:center;gap:5px;background:#FFFFFF;border:1px solid var(--bo-border-strong,#CBD5E1);border-radius:9999px;padding:4px 10px;font-size:12px;cursor:pointer">
                                        <input type="checkbox" name="preferred_amenities[]" value="<?= $tnId ?>" <?= $checked ? 'checked' : '' ?>>
                                        <span><?= e($tnName) ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </details>
            </div>

            <!-- NÚT TÌM PHÒNG CHÍNH — LUÔN HIỂN THỊ NGAY BÊN NGOÀI DRAWER -->
            <div class="bo-ai-submit-bar">
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px">
                    <button type="submit" id="aiSubmitBtn" class="bo-btn bo-btn--cta bo-btn--lg">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Tìm phòng phù hợp
                    </button>
                    <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="bo-btn bo-btn--ghost">
                        <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Đặt lại tiêu chí
                    </a>
                </div>
                <span style="font-size:12.5px;color:var(--bo-text-muted,#64748B)">
                    <i class="fa-solid fa-shield-halved" style="color:var(--bo-success,#15803D)" aria-hidden="true"></i>
                    Giá và tình trạng phòng trống được kiểm tra theo lịch thực tế từng đêm.
                </span>
            </div>
        </form>

        <!-- Bản đồ ghim điểm đến nội bộ BookingOne -->
        <?php
        $keywordInputId = 'ai_keyword_unused';
        include __DIR__ . '/includes/destination-map-picker.php';
        ?>
    </section>

    <!-- ═══ THANH TÓM TẮT TIÊU CHÍ ĐANG ÁP DỤNG (CHO PHÉP SỬA / BỎ LỌC NHANH TẠI CHỖ) ═══ -->
    <div class="bo-ai-active-bar" aria-label="Tiêu chí đang áp dụng">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px">
            <span style="font-size:12.5px;font-weight:700;color:var(--bo-text-secondary,#475569)">Đang lọc:</span>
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
                $cardImgRoleNote = function_exists('boLookupImageRoleNote')
                    ? boLookupImageRoleNote($imgPath, $aiImgRolesMap)
                    : '';
                if ($cardImgRoleNote === '') {
                    $itemForensic = strtoupper(trim((string)($item['image_forensic_class'] ?? '')));
                    if ($itemForensic === 'REAL_GENERIC_ROOM_PHOTO') {
                        $cardImgRoleNote = 'Ảnh chụp minh họa loại phòng';
                    } elseif ($itemForensic === 'REAL_GENERIC_HOTEL_PHOTO') {
                        $cardImgRoleNote = 'Ảnh chụp minh họa chỗ nghỉ';
                    } elseif ($itemForensic === '' && !empty($item['image_role'])) {
                        if (in_array((string)$item['image_role'], ['shared_room_illustration', 'shared_bed_illustration'], true)) {
                            $cardImgRoleNote = 'Ảnh chụp minh họa loại phòng';
                        } elseif ((string)$item['image_role'] === 'illustrative_hotel_cover') {
                            $cardImgRoleNote = 'Ảnh chụp minh họa chỗ nghỉ';
                        }
                    }
                }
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

    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
    (function () {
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
                    nBadge.textContent = Math.round((d2 - d1) / 86400000) + ' đêm';
                }
            }
        }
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
</div>
<?php include 'includes/footer.php'; ?>
