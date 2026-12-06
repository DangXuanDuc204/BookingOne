<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking-request-functions.php';

$db          = (new Database())->getConnection();
$isLogged    = isLoggedIn();
$destState   = resolveCustomerDestination($_GET);

// ── Lấy danh sách tỉnh/thành & tiện nghi thực tế từ MySQL ────────────────────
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

// ── Nhận tiêu chí từ form / URL GET ──────────────────────────────────────────
$defaultCheckin  = date('Y-m-d', strtotime('+1 day'));
$defaultCheckout = date('Y-m-d', strtotime('+2 days'));

$hasExplicitCheckin  = isset($_GET['checkin'])  && trim((string)$_GET['checkin'])  !== '';
$hasExplicitCheckout = isset($_GET['checkout']) && trim((string)$_GET['checkout']) !== '';
$hasExplicitAdults   = isset($_GET['adults'])   && trim((string)$_GET['adults'])   !== '';
$hasExplicitChildren = isset($_GET['children']) && trim((string)$_GET['children']) !== '';
$hasExplicitCity     = isset($_GET['city'])     && trim((string)$_GET['city'])     !== '';
$manualDatesFlag     = isset($_GET['manual_dates'])  && (string)$_GET['manual_dates']  === '1';
$manualGuestsFlag    = isset($_GET['manual_guests']) && (string)$_GET['manual_guests'] === '1';

$checkin   = $hasExplicitCheckin  ? trim((string)$_GET['checkin'])  : $defaultCheckin;
$checkout  = $hasExplicitCheckout ? trim((string)$_GET['checkout']) : $defaultCheckout;
$adults    = max(1, $hasExplicitAdults ? (int)$_GET['adults'] : (isset($_GET['guests']) ? (int)$_GET['guests'] : 2));
$children  = max(0, $hasExplicitChildren ? (int)$_GET['children'] : 0);
$rooms     = max(1, isset($_GET['rooms']) ? (int)$_GET['rooms'] : 1);
$rawBudget = isset($_GET['budget']) && trim((string)$_GET['budget']) !== ''
    ? trim((string)$_GET['budget'])
    : (isset($_GET['budget_max']) ? trim((string)$_GET['budget_max']) : '');
$budget    = ($rawBudget !== '' && is_numeric($rawBudget) && (float)$rawBudget > 0) ? (float)$rawBudget : null;
$topN      = isset($_GET['top_n'])    ? max(1, min(20, (int)$_GET['top_n'])) : 5;
$tripDescription = trim((string)($_GET['trip_description'] ?? ''));
$parsedNeeds = [];
$parsedCity = '';
$parsedTripType = '';
$parsedNights = null;
$parsedChildren = null;
$guestStructureKnown = !isset($_GET['guest_structure_known']) || ((string)$_GET['guest_structure_known'] !== '0');
$totalGuests = null;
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
        // [BC173 AI-UX-P2-01] Áp dụng số khách đã tách từ mô tả chuyến đi vào payload gửi Flask AI
        if (!$manualGuestsFlag && ($adults + $children) !== $totalGuests) {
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
        'vinh' => 'Nghệ An', 'nghe an' => 'Nghệ An', 'hoi an' => 'Quảng Nam', 'sapa' => 'Lào Cai', 'sa pa' => 'Lào Cai',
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
        // [BC173 AI-UX-P2-01] Áp dụng số đêm đã tách từ mô tả vào checkout khi người dùng chưa chỉnh tay ngày trả
        if (!$manualDatesFlag && strtotime($checkin) !== false) {
            $checkout = date('Y-m-d', strtotime($checkin . ' +' . $parsedNights . ' days'));
        }
    }
    if (preg_match('/gia đình|gia dinh|trẻ em|tre em/u', $normalizedTrip)) $parsedTripType = 'gia_dinh';
    elseif (preg_match('/cặp đôi|cap doi|tuần trăng mật|tuan trang mat/u', $normalizedTrip)) $parsedTripType = 'cap_doi';
    elseif (preg_match('/công tác|cong tac|business/u', $normalizedTrip)) $parsedTripType = 'cong_tac';
    elseif (preg_match('/nghỉ dưỡng|nghi duong|resort/u', $normalizedTrip)) $parsedTripType = 'nghi_duong';
    elseif (preg_match('/nhóm bạn|nhom ban/u', $normalizedTrip)) $parsedTripType = 'nhom_ban';
    elseif (preg_match('/một mình|mot minh|solo/u', $normalizedTrip)) $parsedTripType = 'mot_minh';
}
$city = trim((string)($_GET['city'] ?? ''));
if ($city === '' && $parsedCity !== '') $city = $parsedCity;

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
    $amenityKeywords = ['hồ bơi'=>'Hồ bơi', 'ho boi'=>'Hồ bơi', 'gần biển'=>'Gần biển', 'gan bien'=>'Gần biển', 'wifi'=>'Wifi miễn phí', 'spa'=>'Spa', 'bãi đỗ xe'=>'Chỗ để xe', 'bai do xe'=>'Chỗ để xe'];
    foreach ($amenityKeywords as $needle => $amenityName) {
        if (mb_strpos($normalizedTrip, $needle, 0, 'UTF-8') !== false && !in_array($amenityName, $prefAmenityTokens, true)) {
            $prefAmenityTokens[] = $amenityName;
            $parsedNeeds[] = $amenityName;
        }
    }
}

// ── Đóng gói payload JSON & Gọi Flask Hybrid Recommendation API ──────────────
$apiPayload = [
    'checkin'             => $checkin,
    'checkout'            => $checkout,
    'adults'              => $adults,
    'children'            => $children,
    'rooms'               => $rooms,
    'budget'              => $budget,
    'required_amenities'  => $reqAmenityTokens,
    'preferred_amenities' => $prefAmenityTokens,
    'dest_lat'            => $destState['has_destination'] ? $destState['dest_lat'] : null,
    'dest_lng'            => $destState['has_destination'] ? $destState['dest_lng'] : null,
    'top_n'               => $topN,
    'service_budget'      => $serviceBudget,
    'trip_type'           => $tripType !== '' ? $tripType : null,
    'service_needs'       => !empty($serviceNeedsList) ? $serviceNeedsList : null,
    'top_k_services'      => $topKServices,
    'mode'                => 'auto',
    'city'                => $city !== '' ? $city : null,
    'trip_description'    => $tripDescription !== '' ? $tripDescription : null,
    'total_guests'        => $totalGuests,
    'guest_structure_known' => $guestStructureKnown,
];

$apiResult       = callFlaskRecommendationApi($apiPayload);
$apiData         = $apiResult['data'] ?? null;
$recommendations = ($apiResult['ok'] && is_array($apiData['recommendations'] ?? null))
    ? $apiData['recommendations']
    : [];

// [BC173 WR-AI-007] Ghi nhận telemetry có cấu trúc & dựng link fallback tim-kiem.php khi Flask AI không phản hồi
$fallbackSearchParams = [
    'checkin'  => $checkin,
    'checkout' => $checkout,
    'adults'   => $adults,
    'guests'   => $adults,
    'children' => $children,
    'rooms'    => $rooms,
];
if ($city !== '') {
    $fallbackSearchParams['keyword'] = $city;
}
if ($budget !== null && $budget > 0) {
    $fallbackSearchParams['max_price'] = (int)$budget;
}
$fallbackSearchParams = appendDestinationParamsToArray($fallbackSearchParams, $destState);
$fallbackSearchUrl = BASE_URL . 'tim-kiem.php?' . http_build_query($fallbackSearchParams);

if (!$apiResult['ok']) {
    if (function_exists('boLogAiOutageEvent')) {
        boLogAiOutageEvent(
            'ai_advisor',
            (string)($apiResult['error_code'] ?? 'flask_unavailable'),
            (int)($apiResult['http_status'] ?? 0),
            [
                'city'     => $city,
                'checkin'  => $checkin,
                'checkout' => $checkout,
                'adults'   => $adults,
                'children' => $children,
                'rooms'    => $rooms,
            ]
        );
    } elseif (function_exists('logAiRuntimeEvent')) {
        logAiRuntimeEvent('ai_advisor', 'fallback', (string)($apiResult['error_code'] ?? 'flask_unavailable'), [
            'http_status' => (int)($apiResult['http_status'] ?? 0),
            'city'        => $city,
        ]);
    }
}

// Gọi /api/price-model-status để hiển thị khung giá tham khảo thống kê trung thực (is_ml_prediction = false)
$vndPriceStatus = function_exists('getVndPriceModelStatus') ? getVndPriceModelStatus() : [];
$statRefVnd     = is_array($vndPriceStatus['statistical_reference_vnd'] ?? null)
    ? $vndPriceStatus['statistical_reference_vnd']
    : null;
$vndReadiness   = (string)($vndPriceStatus['readiness'] ?? 'CHUA_DU_DU_LIEU');
$vndModelReady  = !empty($vndPriceStatus['model_ready']);

// Bổ sung gọi /api/service-recommendations (kèm PHP fallback an toàn) nếu phòng đặt trực tuyến chưa đính kèm danh sách dịch vụ
if (!empty($recommendations)) {
    $aiNights = max(1, (int)($apiData['nights'] ?? max(1, (int)round((strtotime($checkout) - strtotime($checkin)) / 86400))));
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
                $rooms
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

// Lấy ảnh minh họa thực tế từ MySQL cho các hotel_id / room_type_id được Flask trả về
$hotelImages = [];
$roomImages  = [];
if (!empty($recommendations)) {
    $hIds = array_values(array_unique(array_map(fn($x) => (int)$x['hotel_id'], $recommendations)));
    $rIds = array_values(array_unique(array_map(fn($x) => (int)$x['room_type_id'], $recommendations)));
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
    }
}

$pageTitle = 'Gợi ý phòng thông minh (AI Hybrid) – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="<?= $isLogged ? 'user-layout' : '' ?>">
<?php if ($isLogged) include 'includes/user-sidebar.php'; ?>

<main class="<?= $isLogged ? 'user-content' : '' ?>">
    <div class="user-page-header" style="margin-bottom:18px">
        <h1><i class="fa-solid fa-wand-magic-sparkles" style="color:#0194f3"></i> Gợi ý phòng thông minh (AI Hybrid Recommendation)</h1>
        <p>
            Hệ tư vấn kết nối trực tiếp Flask Hybrid API (Content-Based Cosine Similarity 40% · Giá thực tế 25% · Khoảng cách Haversine 20% · Tiện nghi 15%)
            trên dữ liệu sức chứa, tiện nghi và tồn kho thực tế từ MySQL.
        </p>
    </div>

    <!-- ═══ FORM TIÊU CHÍ TƯ VẤN ═══ -->
    <section style="background:#fff;border:1.5px solid #e2e8f0;border-radius:14px;padding:18px 20px;margin-bottom:20px;box-shadow:0 4px 14px rgba(15,23,42,0.04)">
        <form method="GET" action="<?= BASE_URL ?>goi-y-khach-san.php" id="aiRecommendationForm">
            <input type="hidden" name="dest_lat"      value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
            <input type="hidden" name="dest_lng"      value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
            <input type="hidden" name="dest_place"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
            <input type="hidden" name="dest_source"   value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">
            <input type="hidden" name="manual_dates"  id="ai_manual_dates"  value="<?= $manualDatesFlag ? '1' : '0' ?>">
            <input type="hidden" name="manual_guests" id="ai_manual_guests" value="<?= $manualGuestsFlag ? '1' : '0' ?>">

            <div style="background:linear-gradient(135deg,#eff8ff,#f5f3ff);border:1.5px solid #bae6fd;border-radius:12px;padding:14px;margin-bottom:14px">
                <label for="trip_description" style="font-size:14px;font-weight:800;color:#0f172a;display:block;margin-bottom:6px"><i class="fa-solid fa-message" style="color:#0284c7"></i> Mô tả chuyến đi của bạn</label>
                <textarea id="trip_description" name="trip_description" rows="2" placeholder="Ví dụ: Gia đình 4 người đi Đà Nẵng 3 đêm, thích gần biển và có hồ bơi" style="width:100%;padding:11px 12px;border:1.5px solid #93c5fd;border-radius:9px;font:inherit;resize:vertical;box-sizing:border-box"><?= e($tripDescription) ?></textarea>
                <small style="display:block;color:#475569;margin-top:6px">BookingOne chỉ tách tiêu chí có cấu trúc; nội dung này không được dùng để tạo hoặc thực thi SQL.</small>
                <?php if ($parsedNeeds || $city !== ''): ?><div style="margin-top:7px;font-size:12.5px;color:#075985"><strong>Đã nhận diện:</strong> <?= e(implode(' · ', array_unique(array_merge($parsedNeeds, $city !== '' ? ['Điểm đến: '.$city] : [])))) ?></div><?php endif; ?>
            </div>

            <details <?= $tripDescription === '' ? 'open' : '' ?> style="margin-bottom:14px"><summary style="cursor:pointer;font-weight:700;color:#334155;margin-bottom:10px">Tùy chọn nâng cao</summary>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:14px">
                <div>
                    <label for="ai_city" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-city"></i> Tỉnh / Thành phố
                    </label>
                    <select id="ai_city" name="city"
                            style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;background:#fff;box-sizing:border-box">
                        <option value="" <?= $city === '' ? 'selected' : '' ?>>-- Toàn quốc --</option>
                        <?php foreach ($danhSachTinhThanh as $tt):
                            $ttLabel = (string)$tt['Ten_Tinh_Thanh'];
                        ?>
                        <option value="<?= e($ttLabel) ?>" <?= $city === $ttLabel ? 'selected' : '' ?>><?= e($ttLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="ai_checkin" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-regular fa-calendar"></i> Nhận phòng
                    </label>
                    <input type="date" id="ai_checkin" name="checkin" value="<?= e($checkin) ?>" min="<?= date('Y-m-d') ?>" required
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                </div>
                <div>
                    <label for="ai_checkout" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-regular fa-calendar-check"></i> Trả phòng
                    </label>
                    <input type="date" id="ai_checkout" name="checkout" value="<?= e($checkout) ?>" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" required
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                </div>
                <div>
                    <label for="ai_adults" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-user"></i> Người lớn
                    </label>
                    <input type="number" id="ai_adults" name="adults" min="1" max="20" value="<?= (int)$adults ?>" required
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                </div>
                <div>
                    <label for="ai_children" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-child"></i> Trẻ em
                    </label>
                    <input type="number" id="ai_children" name="children" min="0" max="10" value="<?= (int)$children ?>"
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                </div>
                <div>
                    <label for="ai_rooms" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-door-closed"></i> Số phòng
                    </label>
                    <input type="number" id="ai_rooms" name="rooms" min="1" max="10" value="<?= (int)$rooms ?>" required
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                </div>
                <div>
                    <label for="ai_budget" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-wallet"></i> Ngân sách tối đa (VNĐ / phòng / đêm)
                    </label>
                    <input type="number" id="ai_budget" name="budget" min="100000" step="50000"
                           placeholder="VD: 1500000"
                           value="<?= $budget !== null ? e((string)(int)$budget) : '' ?>"
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                </div>
                <div>
                    <label for="ai_top_n" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-list-ol"></i> Số gợi ý (Top-N)
                    </label>
                    <select id="ai_top_n" name="top_n"
                            style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;background:#fff;box-sizing:border-box">
                        <?php foreach ([3, 5, 8, 10] as $nOpt): ?>
                        <option value="<?= $nOpt ?>" <?= $topN === $nOpt ? 'selected' : '' ?>>Top <?= $nOpt ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Tiêu chí dịch vụ đi kèm (tùy chọn) -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px">
                <div>
                    <label for="ai_service_budget" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-concierge-bell" style="color:#0284c7"></i> Ngân sách dịch vụ (VNĐ)
                    </label>
                    <input type="number" id="ai_service_budget" name="service_budget" min="0" step="50000"
                           placeholder="VD: 200000"
                           value="<?= $serviceBudget !== null ? e((string)(int)$serviceBudget) : '' ?>"
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box;background:#fff">
                </div>
                <div>
                    <label for="ai_trip_type" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-suitcase"></i> Loại chuyến đi
                    </label>
                    <select id="ai_trip_type" name="trip_type"
                            style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;background:#fff;box-sizing:border-box">
                        <option value="" <?= $tripType === '' ? 'selected' : '' ?>>-- Tất cả --</option>
                        <option value="cong_tac" <?= $tripType === 'cong_tac' ? 'selected' : '' ?>>Công tác</option>
                        <option value="nghi_duong" <?= $tripType === 'nghi_duong' ? 'selected' : '' ?>>Nghỉ dưỡng</option>
                        <option value="gia_dinh" <?= $tripType === 'gia_dinh' ? 'selected' : '' ?>>Gia đình</option>
                        <option value="cap_doi" <?= $tripType === 'cap_doi' ? 'selected' : '' ?>>Cặp đôi</option>
                        <option value="nhom_ban" <?= $tripType === 'nhom_ban' ? 'selected' : '' ?>>Nhóm bạn</option>
                        <option value="mot_minh" <?= $tripType === 'mot_minh' ? 'selected' : '' ?>>Đi một mình</option>
                    </select>
                </div>
                <div>
                    <label for="ai_service_needs" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-utensils"></i> Nhu cầu dịch vụ
                    </label>
                    <input type="text" id="ai_service_needs" name="service_needs"
                           placeholder="VD: bữa sáng, đậu xe, spa"
                           value="<?= e($serviceNeedsText) ?>"
                           style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box;background:#fff">
                </div>
                <div>
                    <label for="ai_top_k_services" style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                        <i class="fa-solid fa-list"></i> Số dịch vụ/phòng
                    </label>
                    <select id="ai_top_k_services" name="top_k_services"
                            style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;background:#fff;box-sizing:border-box">
                        <?php foreach ([3, 5, 8] as $kOpt): ?>
                        <option value="<?= $kOpt ?>" <?= $topKServices === $kOpt ? 'selected' : '' ?>>Tối đa <?= $kOpt ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Tiện nghi bắt buộc & Tiện nghi mong muốn -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;margin-bottom:14px">
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                    <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-bottom:6px">
                        <i class="fa-solid fa-shield-check" style="color:#dc2626"></i> Tiện nghi BẮT BUỘC (Lọc cứng 100%)
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($danhSachTienNghi as $tn):
                            $tnId   = (int)$tn['Ma_Tien_Nghi'];
                            $tnName = $tn['Ten_Tien_Nghi'];
                            $checked = in_array($tnId, $reqAmenityTokens, true) || in_array($tnName, $reqAmenityTokens, true);
                        ?>
                        <label style="display:inline-flex;align-items:center;gap:4px;background:#fff;border:1px solid #cbd5e1;border-radius:16px;padding:3px 9px;font-size:12px;cursor:pointer">
                            <input type="checkbox" name="required_amenities[]" value="<?= $tnId ?>" <?= $checked ? 'checked' : '' ?>>
                            <span><?= e($tnName) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                    <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-bottom:6px">
                        <i class="fa-solid fa-star" style="color:#0284c7"></i> Tiện nghi MONG MUỐN (Ưu tiên điểm AI)
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($danhSachTienNghi as $tn):
                            $tnId   = (int)$tn['Ma_Tien_Nghi'];
                            $tnName = $tn['Ten_Tien_Nghi'];
                            $checked = in_array($tnId, $prefAmenityTokens, true) || in_array($tnName, $prefAmenityTokens, true);
                        ?>
                        <label style="display:inline-flex;align-items:center;gap:4px;background:#fff;border:1px solid #cbd5e1;border-radius:16px;padding:3px 9px;font-size:12px;cursor:pointer">
                            <input type="checkbox" name="preferred_amenities[]" value="<?= $tnId ?>" <?= $checked ? 'checked' : '' ?>>
                            <span><?= e($tnName) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
                <button type="submit" class="btn btn-primary" style="padding:10px 22px;font-weight:600">
                    <i class="fa-solid fa-wand-magic-sparkles"></i> Nhận gợi ý AI Hybrid
                </button>
                <a href="<?= BASE_URL ?>goi-y-khach-san.php" style="font-size:13px;color:#64748b;text-decoration:none">
                    <i class="fa-solid fa-rotate-left"></i> Đặt lại tiêu chí
                </a>
            </div>
            </details>
        </form>

        <!-- Thành phần chọn điểm đến bản đồ -->
        <?php
        $keywordInputId = 'ai_keyword_unused';
        include __DIR__ . '/includes/destination-map-picker.php';
        ?>
    </section>

    <!-- ═══ KHUNG GIÁ THAM KHẢO THỐNG KÊ TRUNG THỰC (KHÔNG PHẢI DỰ ĐOÁN ML) ═══ -->
    <section id="aiStatisticalRefBox" style="background:#f8fafc;border:1.5px solid #bae6fd;border-radius:12px;padding:14px 16px;margin-bottom:18px">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px">
            <div style="font-size:13.5px;font-weight:800;color:#0f172a">
                <i class="fa-solid fa-chart-simple" style="color:#0284c7"></i>
                Giá tham khảo thống kê VNĐ (lịch giá công khai <code>GIA_PHONG</code>)
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px;font-size:11.5px;font-weight:700">
                <span style="background:#e0f2fe;color:#0369a1;padding:2px 9px;border-radius:999px">
                    Không phải dự đoán Machine Learning (is_ml_prediction: false)
                </span>
                <span style="background:#fef3c7;color:#92400e;padding:2px 9px;border-radius:999px">
                    ML VNĐ: <?= e($vndReadiness) ?> · model_ready: <?= $vndModelReady ? 'true' : 'false' ?>
                </span>
            </div>
        </div>
        <?php if (!empty($statRefVnd['available'])): ?>
        <div style="display:flex;flex-wrap:wrap;gap:14px;font-size:13px;color:#334155;margin-bottom:6px">
            <span>Thấp nhất: <strong style="color:#0f172a"><?= formatPrice((float)$statRefVnd['min_vnd']) ?>/đêm</strong></span>
            <span>Trung vị (Median): <strong style="color:#0284c7"><?= formatPrice((float)$statRefVnd['median_vnd']) ?>/đêm</strong></span>
            <span>Cao nhất: <strong style="color:#0f172a"><?= formatPrice((float)$statRefVnd['max_vnd']) ?>/đêm</strong></span>
            <?php if (!empty($statRefVnd['distinct_room_types'])): ?>
            <span style="color:#64748b">(<?= (int)$statRefVnd['distinct_room_types'] ?> hạng phòng công khai · <?= (int)($statRefVnd['distinct_listed_prices'] ?? 0) ?> mức giá niêm yết)</span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <p style="margin:0;font-size:12px;color:#475569;line-height:1.5">
            <?= e((string)($statRefVnd['disclaimer'] ?? 'Đây là thống kê mô tả tính trực tiếp từ lịch giá niêm yết công khai GIA_PHONG, KHÔNG phải dự đoán Machine Learning, KHÔNG quy đổi từ mô hình EUR và KHÔNG thay thế giá đặt phòng thực tế theo ngày.')) ?>
        </p>
    </section>

    <!-- ═══ HIỂN THỊ KẾT QUẢ TỪ FLASK HYBRID RECOMMENDATION API ═══ -->
    <?php if (!$apiResult['ok']): ?>
        <div id="aiApiErrorAlert" style="background:#fffbeb;border:1.5px solid #fcd34d;border-radius:12px;padding:18px 20px;color:#92400e">
            <div style="display:flex;align-items:center;gap:10px;font-size:15px;font-weight:700;margin-bottom:8px;color:#9a3412">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span>Hệ thống gợi ý AI tạm thời gián đoạn — Bạn vẫn có thể tìm &amp; đặt phòng trực tiếp</span>
            </div>
            <p style="margin:0 0 10px;font-size:13.5px;color:#78350f;line-height:1.55">
                Dịch vụ tư vấn AI hiện chưa phản hồi (HTTP <?= (int)$apiResult['http_status'] ?>).
                <?= e($apiResult['message']) ?>
                BookingOne không hiển thị điểm AI giả; bạn có thể chuyển sang trang tìm kiếm trực tiếp trên dữ liệu tồn phòng và bảng giá thực tế từ MariaDB với đầy đủ tiêu chí đã chọn.
            </p>
            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:12px 0 8px">
                <a href="<?= e($fallbackSearchUrl) ?>" id="aiFallbackSearchCta" class="btn btn-primary btn-sm"
                   style="background:#0194f3;border-color:#0194f3;color:#fff;padding:9px 16px;border-radius:8px;text-decoration:none;font-weight:700;display:inline-flex;align-items:center;gap:7px">
                    <i class="fa-solid fa-magnifying-glass-location"></i>
                    Tìm kiếm phòng trực tiếp với tiêu chí đã chọn<?= $city !== '' ? ' (' . e($city) . ')' : '' ?>
                </a>
                <a href="<?= e($_SERVER['REQUEST_URI'] ?? (BASE_URL . 'goi-y-khach-san.php')) ?>"
                   style="border:1.5px solid #d97706;color:#92400e;background:#fff;padding:8px 14px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;display:inline-flex;align-items:center;gap:6px">
                    <i class="fa-solid fa-rotate-right"></i> Thử lại gợi ý AI
                </a>
            </div>
            <small style="color:#92400e;display:block">
                Mã trạng thái: <code><?= e($apiResult['error_code']) ?></code> ·
                Ngày: <strong><?= e($checkin) ?></strong> → <strong><?= e($checkout) ?></strong> ·
                Khách: <strong><?= (int)$adults ?></strong> người lớn<?= $children > 0 ? ', ' . (int)$children . ' trẻ em' : '' ?> · <?= (int)$rooms ?> phòng.
            </small>
        </div>

    <?php elseif (empty($recommendations)): ?>
        <div id="aiNoResultsAlert" style="background:#fffbeb;border:1.5px solid #fde68a;border-radius:12px;padding:22px;text-align:center;color:#92400e;margin-bottom:18px">
            <i class="fa-solid fa-calendar-xmark" style="font-size:28px;margin-bottom:8px;display:block"></i>
            <h3 style="margin:0 0 6px;font-size:16px">Không tìm thấy loại phòng mở đặt trực tuyến phù hợp với tiêu chí đã chọn</h3>
            <p style="margin:0 0 8px;font-size:13.5px"><?= e($apiResult['message'] ?: 'Không có phòng đáp ứng đầy đủ điều kiện sức chứa, tiện nghi bắt buộc và tồn kho PHONG_TON.') ?></p>
            <small style="display:block;color:#78350f">
                Lưu ý: Hệ thống đã ẩn toàn bộ dữ liệu Demo và chỉ kiểm tra tồn kho thực tế trong bảng <code>PHONG_TON</code> cho mọi đêm từ
                <strong><?= e($checkin) ?></strong> đến trước <strong><?= e($checkout) ?></strong>.
            </small>
        </div>
        <?php
        $refWhere = ["k.Trang_Thai = 'reference'", "COALESCE(k.An_Danh_Muc_Chinh, 0) = 0"];
        $refParams = [];
        if (!empty($destState['has_destination']) && !empty($destState['dest_place'])) {
            $refWhere[] = "(tt.Ten_Tinh_Thanh LIKE :dp OR k.Dia_Chi LIKE :dp2)";
            $refParams[':dp'] = '%' . $destState['dest_place'] . '%';
            $refParams[':dp2'] = '%' . $destState['dest_place'] . '%';
        }
        $stRef = $db->prepare("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Loai_Hinh, tt.Ten_Tinh_Thanh,
                   (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1 ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Chinh
            FROM KHACHSAN k
            JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            WHERE " . implode(' AND ', $refWhere) . "
            ORDER BY k.So_Sao DESC, k.Ma_Khach_San ASC
            LIMIT " . (int)$topN
        );
        $stRef->execute($refParams);
        $refSuggestions = $stRef->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($refSuggestions)): ?>
        <div style="margin-top:14px">
            <h3 style="font-size:16px;font-weight:700;color:#0f172a;margin:0 0 12px">
                <i class="fa-solid fa-hotel" style="color:#0284c7"></i> Gợi ý khách sạn thật đã xác minh
            </h3>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px">
                <?php foreach ($refSuggestions as $rs):
                    $rImg = imageUrlKhachSan($rs['Anh_Chinh'] ?? '', $rs['Ten_Khach_San'], $rs['Ten_Tinh_Thanh'], $rs['Loai_Hinh'] ?? '');
                ?>
                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden">
                    <img src="<?= $rImg ?>" alt="<?= e($rs['Ten_Khach_San']) ?>" style="width:100%;height:140px;object-fit:cover;display:block">
                    <div style="padding:12px">
                        <div style="font-size:11.5px;color:#0284c7;font-weight:600"><?= e($rs['Ten_Tinh_Thanh']) ?> · <?= (int)$rs['So_Sao'] ?> sao</div>
                        <div style="font-weight:700;font-size:14.5px;color:#0f172a;margin:3px 0"><?= e($rs['Ten_Khach_San']) ?></div>
                        <div style="font-size:12px;color:#64748b;margin-bottom:10px"><?= e($rs['Dia_Chi']) ?></div>
                        <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= (int)$rs['Ma_Khach_San'] ?>#rooms" class="btn btn-outline-primary btn-sm">Xem phòng &amp; đặt</a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

    <?php else: ?>
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:14px;font-size:13.5px;color:#334155">
            <div>
                <i class="fa-solid fa-circle-check" style="color:#16a34a"></i>
                Tìm thấy <strong><?= (int)($apiData['total_valid_candidates'] ?? count($recommendations)) ?></strong> loại phòng đáp ứng điều kiện bắt buộc ·
                Hiển thị <strong>Top <?= count($recommendations) ?></strong> theo <strong>Hybrid Score</strong> giảm dần.
            </div>
            <div>
                <span style="background:#e0f2fe;color:#0369a1;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600">
                    <?= e($apiData['algorithm'] ?? 'Hybrid Recommendation') ?>
                </span>
            </div>
        </div>

        <div class="ai-recommendations-list" style="display:flex;flex-direction:column;gap:16px">
            <?php foreach ($recommendations as $cardIdx => $item):
                $hotelId   = (int)$item['hotel_id'];
                $roomId    = (int)$item['room_type_id'];
                $imgPath   = $roomImages[$roomId] ?? ($hotelImages[$hotelId] ?? null);
                $imgUrl    = imageUrlKhachSan($imgPath, (string)$item['hotel_name'], (string)$item['city']);
                $hybridPct = round(((float)$item['hybrid_score']) * 100, 1);
                $isOverBudget = !empty($item['over_budget']);
                $overBudgetRatio = isset($item['over_budget_ratio']) && $item['over_budget_ratio'] !== null ? (float)$item['over_budget_ratio'] : null;
                $overBudgetAmt   = isset($item['over_budget_amount_vnd']) && $item['over_budget_amount_vnd'] !== null ? (float)$item['over_budget_amount_vnd'] : null;

                $recServices      = is_array($item['recommended_services'] ?? null) ? $item['recommended_services'] : [];
                $includedServices = is_array($item['included_services'] ?? null) ? $item['included_services'] : [];
                // Bảo vệ: loại bỏ bất kỳ dịch vụ nào có included_in_room_rate=true khỏi danh sách chọn thêm
                $recServices = array_values(array_filter($recServices, static fn($s) => empty($s['included_in_room_rate'])));
                $svcStatus        = (string)($item['service_status'] ?? 'no_services_configured');
                $svcMessage       = (string)($item['service_message'] ?? '');

                // [BC173 AI-OPTIN-P1-01] TUYỆT ĐỐI KHÔNG tự động tích sẵn dịch vụ có phí mặc định và KHÔNG ghi đè service_budget=0.
                // Người dùng chỉ được tính dịch vụ khi CHỦ ĐỘNG tích chọn trên giao diện (khi đó JS mới gắn ai_svc[] + ai_svc_confirmed=1).
                $defaultCheckedSvcIds = [];

                $detailBaseParams = [
                    'id'       => $hotelId,
                    'checkin'  => $checkin,
                    'checkout' => $checkout,
                    'adults'   => $adults,
                    'guests'   => $adults,
                    'children' => $children,
                    'rooms'    => $rooms,
                ];
                if ($tripType !== '') $detailBaseParams['trip_type'] = $tripType;
                if ($serviceBudget !== null) $detailBaseParams['service_budget'] = (int)$serviceBudget;
                if ($serviceNeedsText !== '') $detailBaseParams['service_needs'] = $serviceNeedsText;
                $detailBaseParams = appendDestinationParamsToArray($detailBaseParams, $destState);
                $detailBaseUrl = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($detailBaseParams);
                $detailUrlParams = $detailBaseParams;
                if (!empty($defaultCheckedSvcIds)) {
                    $detailUrlParams['ai_svc'] = $defaultCheckedSvcIds;
                }
                $detailUrl = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($detailUrlParams) . '#services';

                $bookBaseParams = [
                    'hotel_id' => $hotelId,
                    'room_id'  => $roomId,
                    'checkin'  => $checkin,
                    'checkout' => $checkout,
                    'adults'   => $adults,
                    'children' => $children,
                    'rooms'    => $rooms,
                ];
                if ($tripType !== '') $bookBaseParams['trip_type'] = $tripType;
                if ($serviceBudget !== null) $bookBaseParams['service_budget'] = (int)$serviceBudget;
                $bookBaseUrl = BASE_URL . 'dat-phong.php?' . http_build_query($bookBaseParams);
                $bookUrlParams = $bookBaseParams;
                if (!empty($defaultCheckedSvcIds)) {
                    $bookUrlParams['ai_svc'] = $defaultCheckedSvcIds;
                }
                $bookUrl = BASE_URL . 'dat-phong.php?' . http_build_query($bookUrlParams);

                $consultBaseParams = [
                    'room'     => $roomId,
                    'checkin'  => $checkin,
                    'checkout' => $checkout,
                    'adults'   => $adults,
                    'children' => $children,
                    'rooms'    => $rooms,
                ];
                if ($tripType !== '') $consultBaseParams['trip_type'] = $tripType;
                if ($serviceBudget !== null) $consultBaseParams['service_budget'] = (int)$serviceBudget;
                $consultBaseUrl = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query($consultBaseParams);
                $consultUrlParams = $consultBaseParams;
                if (!empty($defaultCheckedSvcIds)) {
                    $consultUrlParams['ai_svc'] = $defaultCheckedSvcIds;
                }
                $consultUrl = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query($consultUrlParams);
            ?>
            <article class="ai-rec-card" data-ai-card="<?= (int)$cardIdx ?>" style="display:grid;grid-template-columns:230px 1fr;gap:16px;background:#fff;border:1.5px solid <?= $isOverBudget ? '#fcd34d' : '#e2e8f0' ?>;border-radius:14px;overflow:hidden;box-shadow:0 4px 12px rgba(15,23,42,0.05)">
                <div style="position:relative;min-height:190px;background:#f1f5f9">
                    <img src="<?= $imgUrl ?>" alt="<?= e($item['room_type_name']) ?>" loading="lazy"
                         style="width:100%;height:100%;object-fit:cover;display:block">
                    <span style="position:absolute;top:10px;left:10px;background:#0194f3;color:#fff;font-size:12px;font-weight:700;padding:4px 10px;border-radius:20px">
                        #<?= (int)$item['rank'] ?> · Phù hợp <?= $hybridPct ?>%
                    </span>
                </div>

                <div style="padding:14px 18px 14px 0;display:flex;flex-direction:column;justify-content:space-between;gap:10px">
                    <div>
                        <div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:10px">
                            <div>
                                <div style="font-size:12px;color:#0284c7;font-weight:600">
                                    <i class="fa-solid fa-location-dot"></i> <?= e($item['city']) ?> · Mã KS #<?= $hotelId ?> · Mã loại phòng #<?= $roomId ?>
                                </div>
                                <h3 style="margin:3px 0 2px;font-size:17px;color:#0f172a">
                                    <a href="<?= e($detailUrl) ?>" class="ai-card-detail-link" data-base="<?= e($detailBaseUrl) ?>" data-hash="#services" style="color:inherit;text-decoration:none">
                                        <?= e($item['hotel_name']) ?> – <?= e($item['room_type_name']) ?>
                                    </a>
                                </h3>
                            </div>
                            <div style="text-align:right">
                                <?php if (!empty($item['bookable']) && $item['actual_price_vnd'] !== null): ?>
                                <div style="font-size:18px;font-weight:800;color:#ff5e1f">
                                    <?= formatPrice((float)$item['estimated_total_vnd']) ?>
                                </div>
                                <small style="color:#475569;display:block">
                                    Tổng tiền phòng (<?= (int)($apiData['nights'] ?? 1) ?> đêm × <?= (int)$rooms ?> phòng)
                                </small>
                                <small style="color:#64748b">
                                    TB: <strong><?= formatPrice((float)$item['actual_price_vnd']) ?>/đêm</strong>
                                </small>
                                <?php if ($isOverBudget): ?>
                                <div class="ai-over-budget-badge" style="margin-top:5px;display:inline-block;background:#fef3c7;border:1px solid #f59e0b;color:#92400e;font-size:11.5px;font-weight:700;padding:3px 8px;border-radius:8px">
                                    <i class="fa-solid fa-triangle-exclamation"></i> Vượt ngân sách<?= $overBudgetRatio ? ' (×' . number_format($overBudgetRatio, 2) . ')' : '' ?><?= ($overBudgetAmt !== null && $overBudgetAmt > 0) ? ' · +' . formatPrice($overBudgetAmt) : '' ?>
                                </div>
                                <?php endif; ?>
                                <?php else: ?>
                                <span style="display:inline-block;background:#e0f2fe;color:#0369a1;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700">
                                    Nhận yêu cầu đặt phòng
                                </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Khoảng cách & Điểm thành phần Hybrid -->
                        <div style="display:flex;flex-wrap:wrap;gap:8px;margin:8px 0;font-size:12px">
                            <span style="background:#f0f9ff;border:1px solid #bae6fd;color:#0369a1;padding:3px 9px;border-radius:6px;font-weight:600">
                                Hybrid Score: <?= number_format((float)$item['hybrid_score'], 4) ?>
                            </span>
                            <span style="background:#f8fafc;border:1px solid #e2e8f0;color:#334155;padding:3px 8px;border-radius:6px">
                                Content: <?= number_format((float)$item['content_score'], 4) ?>
                            </span>
                            <span style="background:#f8fafc;border:1px solid #e2e8f0;color:#334155;padding:3px 8px;border-radius:6px">
                                Price: <?= $item['price_score'] !== null ? number_format((float)$item['price_score'], 4) : 'N/A' ?>
                            </span>
                            <span style="background:#f8fafc;border:1px solid #e2e8f0;color:#334155;padding:3px 8px;border-radius:6px">
                                Amenity: <?= number_format((float)$item['amenity_score'], 4) ?>
                            </span>
                            <?php if ($item['distance_km'] !== null && empty($item['is_estimated_coordinates'])): ?>
                            <span style="background:#ecfdf5;border:1px solid #a7f3d0;color:#047857;padding:3px 8px;border-radius:6px;font-weight:600">
                                <i class="fa-solid fa-route"></i> <?= number_format((float)$item['distance_km'], 2) ?> km (đường chim bay) · Distance: <?= number_format((float)$item['distance_score'], 4) ?>
                            </span>
                            <?php elseif (!empty($item['is_estimated_coordinates'])): ?>
                            <span style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;padding:3px 8px;border-radius:6px;font-weight:600" title="Tọa độ tham chiếu theo khu vực/tỉnh thành — không tính khoảng cách Haversine 0.0 km">
                                <i class="fa-solid fa-map-pin"></i> Vị trí ước lượng theo khu vực
                            </span>
                            <?php else: ?>
                            <span style="background:#f8fafc;border:1px dashed #cbd5e1;color:#64748b;padding:3px 8px;border-radius:6px">
                                <i class="fa-solid fa-circle-info"></i> Chưa có thông tin khoảng cách
                            </span>
                            <?php endif; ?>
                        </div>

                        <!-- Tiện nghi khớp -->
                        <?php if (!empty($item['matched_amenities'])): ?>
                        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:6px">
                            <?php foreach ($item['matched_amenities'] as $amLabel): ?>
                            <span style="background:#f1f5f9;color:#1e293b;font-size:11.5px;padding:2px 8px;border-radius:12px">
                                <i class="fa-solid fa-check" style="color:#16a34a"></i> <?= e($amLabel) ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <!-- Lý do gợi ý -->
                        <p style="margin:6px 0 0;font-size:12.5px;line-height:1.5;color:#475569;background:#f8fafc;padding:8px 10px;border-radius:8px;border-left:3px solid #0194f3">
                            <strong>Lý do gợi ý:</strong> <?= e($item['reason']) ?>
                        </p>

                        <!-- Dịch vụ đã bao gồm trong giá phòng (không hiển thị nút mua thêm) -->
                        <?php if (!empty($includedServices)): ?>
                        <div class="ai-included-services-box" style="margin-top:10px;background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:10px 12px">
                            <div style="font-size:12.5px;font-weight:700;color:#5b21b6;margin-bottom:6px">
                                <i class="fa-solid fa-gift"></i> Dịch vụ đã bao gồm trong giá phòng
                            </div>
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <?php foreach ($includedServices as $incSvc): ?>
                                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;background:#fff;border:1px solid #ede9fe;border-radius:8px;padding:7px 10px;font-size:12.5px">
                                    <div>
                                        <strong><?= e((string)($incSvc['service_name'] ?? '')) ?></strong>
                                        <span style="background:#ede9fe;color:#5b21b6;font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;margin-left:6px">
                                            Đã bao gồm trong giá phòng
                                        </span>
                                        <?php if (!empty($incSvc['reason'])): ?>
                                        <div style="font-size:11.5px;color:#64748b;margin-top:2px"><?= e((string)$incSvc['reason']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div style="font-size:12px;font-weight:700;color:#5b21b6">
                                        0 đ / <?= e((string)($incSvc['unit'] ?? '')) ?>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Dịch vụ đi kèm được AI gợi ý (tùy chọn chủ động — không tự động tích chọn) -->
                        <div class="ai-recommended-services-box" style="margin-top:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:6px">
                                <div style="font-size:12.5px;font-weight:700;color:#0f172a">
                                    <i class="fa-solid fa-concierge-bell" style="color:#0284c7"></i> Dịch vụ đi kèm được AI gợi ý (tùy chọn — chỉ thêm vào đơn khi bạn chủ động tích chọn)
                                </div>
                                <?php if (!empty($recServices)): ?>
                                <span class="ai-card-svc-count" style="font-size:11.5px;font-weight:700;color:#0369a1">
                                    Đã chọn 0 dịch vụ (tùy chọn)
                                </span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($recServices)): ?>
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <?php foreach ($recServices as $svc):
                                    $svcId        = (int)($svc['service_id'] ?? 0);
                                    $isFreeSvc    = !empty($svc['is_free']) || (($svc['pricing_type'] ?? '') === 'free');
                                    $svcPrice     = $svc['price_vnd'] !== null ? (float)$svc['price_vnd'] : null;
                                    $svcScore     = (float)($svc['suitability_score'] ?? ($svc['score'] ?? 0));
                                    $isOverSvcBdg = !empty($svc['over_service_budget']);
                                    $isSvcChecked = in_array($svcId, $defaultCheckedSvcIds, true);
                                ?>
                                <label class="ai-service-item" style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:8px;background:#fff;border:1px solid <?= $isSvcChecked ? '#7dd3fc' : '#e2e8f0' ?>;border-radius:8px;padding:8px 10px;font-size:12.5px;cursor:pointer">
                                    <div style="display:flex;align-items:flex-start;gap:8px;flex:1;min-width:210px">
                                        <input type="checkbox" class="ai-card-svc-cb" data-card="<?= (int)$cardIdx ?>" value="<?= $svcId ?>" <?= $isSvcChecked ? 'checked' : '' ?> style="margin-top:3px;width:15px;height:15px">
                                        <div>
                                            <div>
                                                <strong><?= e((string)($svc['service_name'] ?? '')) ?></strong>
                                                <?php if ($isFreeSvc): ?>
                                                <span style="background:#dbeafe;color:#1e40af;font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;margin-left:6px">
                                                    Miễn phí
                                                </span>
                                                <?php else: ?>
                                                <span style="background:#fef3c7;color:#92400e;font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;margin-left:6px">
                                                    Thu phí
                                                </span>
                                                <?php endif; ?>
                                                <?php if ($isOverSvcBdg): ?>
                                                <span style="background:#fee2e2;color:#b91c1c;font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;margin-left:4px">
                                                    Vượt ngân sách DV
                                                </span>
                                                <?php endif; ?>
                                                <span style="background:#ecfdf5;color:#047857;font-size:11px;font-weight:600;padding:2px 8px;border-radius:12px;margin-left:4px">
                                                    AI phù hợp <?= number_format($svcScore * 100, 1) ?>%
                                                </span>
                                            </div>
                                            <?php if (!empty($svc['reason'])): ?>
                                            <div style="font-size:11.5px;color:#475569;margin-top:3px">
                                                <?= e((string)$svc['reason']) ?>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div style="text-align:right;white-space:nowrap">
                                        <div style="font-weight:800;color:<?= $isFreeSvc ? '#0284c7' : '#ff5e1f' ?>">
                                            <?= $svcPrice === null ? 'Giá cần xác nhận' : ($isFreeSvc ? 'Miễn phí (0 đ)' : formatPrice($svcPrice)) ?>
                                        </div>
                                        <?php if (!empty($svc['unit'])): ?>
                                        <div style="font-size:11px;color:#64748b">/ <?= e((string)$svc['unit']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?>
                            <div class="ai-service-empty-notice" style="font-size:12px;color:#64748b;padding:4px 2px">
                                <i class="fa-solid fa-circle-info"></i>
                                <?php if ($svcMessage !== ''): ?>
                                    <?= e($svcMessage) ?>
                                <?php elseif ($svcStatus === 'no_eligible_services'): ?>
                                    Hiện không có dịch vụ phụ trợ thu phí/miễn phí bổ sung nào phù hợp thêm cho loại phòng này.
                                <?php else: ?>
                                    Khách sạn hiện chưa cấu hình dịch vụ đi kèm trong cơ sở dữ liệu.
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:flex-end;padding-top:4px">
                        <a href="<?= e($detailUrl) ?>" class="btn btn-outline btn-sm ai-card-detail-link" data-base="<?= e($detailBaseUrl) ?>" data-hash="#services" style="border:1.5px solid #0194f3;color:#0194f3;padding:7px 14px;border-radius:8px;text-decoration:none;font-weight:600">
                            <i class="fa-solid fa-door-open"></i> Xem chi tiết &amp; tùy chỉnh dịch vụ
                        </a>
                        <?php if (!empty($item['bookable']) && $item['actual_price_vnd'] !== null): ?>
                        <a href="<?= e($bookUrl) ?>" class="btn btn-primary btn-sm ai-card-book-link" data-base="<?= e($bookBaseUrl) ?>" data-label-empty="Chọn phòng ngay" data-label-selected="Chọn phòng &amp; {n} dịch vụ đã chọn" style="background:#ff5e1f;border-color:#ff5e1f;color:#fff;padding:7px 16px;border-radius:8px;text-decoration:none;font-weight:600">
                            <i class="fa-solid fa-calendar-check"></i> <span class="ai-book-cta-text">Chọn phòng ngay</span>
                        </a>
                        <?php else: ?>
                        <a href="<?= e($consultUrl) ?>" class="btn btn-primary btn-sm ai-card-book-link" data-base="<?= e($consultBaseUrl) ?>" data-label-empty="Gửi yêu cầu đặt phòng" data-label-selected="Gửi yêu cầu phòng &amp; {n} dịch vụ đã chọn" style="background:#0284c7;border-color:#0284c7;color:#fff;padding:7px 16px;border-radius:8px;text-decoration:none;font-weight:600">
                            <i class="fa-solid fa-paper-plane"></i> <span class="ai-book-cta-text">Gửi yêu cầu đặt phòng</span>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
        <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
        (function(){
            function syncAiCardLinks(card) {
                var cbs = card.querySelectorAll('.ai-card-svc-cb');
                var selected = [];
                cbs.forEach(function(cb){
                    var lbl = cb.closest('.ai-service-item');
                    if (lbl) lbl.style.borderColor = cb.checked ? '#7dd3fc' : '#e2e8f0';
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
                // [BC173 AI-OPTIN-P1-01] Chỉ gắn ai_svc[] + ai_svc_confirmed=1 khi khách chủ động tích chọn dịch vụ
                var qs = selected.length > 0
                    ? (selected.map(function(id){ return 'ai_svc[]=' + encodeURIComponent(id); }).join('&') + '&ai_svc_confirmed=1')
                    : '';
                card.querySelectorAll('.ai-card-book-link, .ai-card-detail-link').forEach(function(link){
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
            document.querySelectorAll('.ai-rec-card[data-ai-card]').forEach(function(card){
                card.querySelectorAll('.ai-card-svc-cb').forEach(function(cb){
                    cb.addEventListener('change', function(){ syncAiCardLinks(card); });
                });
                syncAiCardLinks(card);
            });
        })();
        </script>
    <?php endif; ?>
    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
    (function(){
        var ci = document.getElementById('ai_checkin');
        var co = document.getElementById('ai_checkout');
        var md = document.getElementById('ai_manual_dates');
        var ad = document.getElementById('ai_adults');
        var ch = document.getElementById('ai_children');
        var mg = document.getElementById('ai_manual_guests');
        var td = document.getElementById('trip_description');
        if (ci && md) ci.addEventListener('change', function(){ md.value = '1'; });
        if (co && md) co.addEventListener('change', function(){ md.value = '1'; });
        if (ad && mg) ad.addEventListener('change', function(){ mg.value = '1'; });
        if (ch && mg) ch.addEventListener('change', function(){ mg.value = '1'; });
        if (td) {
            td.addEventListener('input', function(){
                if (md) md.value = '0';
                if (mg) mg.value = '0';
            });
        }
    })();
    </script>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
