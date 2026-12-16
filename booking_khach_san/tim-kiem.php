<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
if (isLoggedIn()) {
    enforceForcePasswordChangeIfRequired();
}
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/listing-ui-helpers.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/rating-functions.php';

$db = (new Database())->getConnection();

// [BC179 Wave 2 + BC180 WP5] Đồng bộ TripContext theo phiên (0 PII, cô lập tab_ctx, 1-click reset ?reset_trip_context=1 / ?new_trip=1)
$activeTabCtx = function_exists('boSanitizeTabCtxKey') ? boSanitizeTabCtxKey(is_scalar($_GET['tab_ctx'] ?? null) ? (string)$_GET['tab_ctx'] : '') : '';
$tripCtx = function_exists('boUpdateTripContextFromRequest') ? boUpdateTripContextFromRequest($_GET) : [];

// ── Nhận tham số GET ─────────────────────────────────────────────────────────
$destState      = resolveCustomerDestination($_GET);
$todayIso       = boToday();
$defaultStay    = boDefaultStayDates($todayIso, 0, 1);
$rawGetCheckin  = is_scalar($_GET['checkin'] ?? null) ? trim((string)$_GET['checkin']) : '';
$rawGetCheckout = is_scalar($_GET['checkout'] ?? null) ? trim((string)$_GET['checkout']) : '';
$boUsingDefaultDates = ($rawGetCheckin === '' && $rawGetCheckout === '');

$demandSrc = $_GET;
// [BC178 W3-UX-01] Hỗ trợ alias tham số tiếng Việt (nguoi_lon, tre_em, so_phong) khi thiếu tham số chuẩn (ưu tiên canonical)
if ((!isset($demandSrc['adults']) || trim((string)$demandSrc['adults']) === '')
    && (!isset($demandSrc['guests']) || trim((string)$demandSrc['guests']) === '')
    && isset($demandSrc['nguoi_lon']) && trim((string)$demandSrc['nguoi_lon']) !== '') {
    $demandSrc['adults'] = trim((string)$demandSrc['nguoi_lon']);
}
if ((!isset($demandSrc['children']) || trim((string)$demandSrc['children']) === '')
    && isset($demandSrc['tre_em']) && trim((string)$demandSrc['tre_em']) !== '') {
    $demandSrc['children'] = trim((string)$demandSrc['tre_em']);
}
if ((!isset($demandSrc['rooms']) || trim((string)$demandSrc['rooms']) === '')
    && isset($demandSrc['so_phong']) && trim((string)$demandSrc['so_phong']) !== '') {
    $demandSrc['rooms'] = trim((string)$demandSrc['so_phong']);
}
if ($boUsingDefaultDates) {
    $demandSrc['checkin']  = $defaultStay['checkin'];
    $demandSrc['checkout'] = $defaultStay['checkout'];
}
$demand = parseSearchDemand($demandSrc);
$demand['using_default_dates'] = $boUsingDefaultDates;

if (!$boUsingDefaultDates) {
    $stayDateCheck = boValidateStayDateRange($rawGetCheckin, $rawGetCheckout, false, $todayIso);
    $nonDateErrors = array_values(array_filter(
        $demand['errors'] ?? [],
        static fn($msg) => (mb_strpos((string)$msg, 'Ngày nhận phòng', 0, 'UTF-8') === false)
            && (mb_strpos((string)$msg, 'Ngày trả phòng', 0, 'UTF-8') === false)
    ));
    if ($stayDateCheck['valid']) {
        $demand['checkin']    = $stayDateCheck['checkin'];
        $demand['checkout']   = $stayDateCheck['checkout'];
        $demand['nights']     = $stayDateCheck['nights'];
        $demand['date_valid'] = true;
        $demand['errors']     = $nonDateErrors;
        $demand['url_params']['checkin']  = $stayDateCheck['checkin'];
        $demand['url_params']['checkout'] = $stayDateCheck['checkout'];
    } else {
        $demand['date_valid'] = false;
        $demand['nights']     = 0;
        $demand['errors']     = array_merge($stayDateCheck['errors'], $nonDateErrors);
    }
} else {
    $demand['nights'] = boComputeNights($demand['checkin'], $demand['checkout']);
}

// [BC181 #2] Thứ tự ưu tiên điểm đến chuẩn: q= > keyword= > location=/location_query= > city= > tinh_thanh_id=/city_id=
$keyword = '';
foreach (['q', 'keyword', 'location', 'location_query'] as $kwKey) {
    if (array_key_exists($kwKey, $_GET) && is_scalar($_GET[$kwKey])) {
        $candKw = trim((string)$_GET[$kwKey]);
        if ($candKw !== '' && !in_array(mb_strtolower($candKw, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc', 'vị trí của tôi', 'vi tri cua toi', 'vị trí hiện tại', 'vi tri hien tai', 'gần vị trí của bạn', 'gan vi tri cua ban', 'vị trí đã ghim trên bản đồ', 'gần tôi', 'gan toi'], true)) {
            $keyword = $candKw;
            break;
        }
    }
}
$checkin         = $demand['checkin'];
$checkout        = $demand['checkout'];
$displayCheckin  = boParseIsoDate($checkin) ? $checkin : $defaultStay['checkin'];
$displayCheckout = (boParseIsoDate($checkout) && $checkout > $displayCheckin)
    ? $checkout
    : (string)boAddDays($displayCheckin, 1);
$minCheckoutIso  = (string)boAddDays($displayCheckin >= $todayIso ? $displayCheckin : $todayIso, 1);
$guests          = $demand['adults'];
$children        = $demand['children'];
$rooms           = $demand['rooms']; // NULL khi room_mode=auto (TUYỆT ĐỐI không ép về 1!)
$bedTypes        = $demand['bed_types'] ?? [];
$bedMode         = $demand['bed_mode'] ?? 'required';
$tinhThanhId     = (int)($_GET['tinh_thanh_id'] ?? 0);
if ($tinhThanhId <= 0 && isset($_GET['city_id']) && is_numeric($_GET['city_id'])) {
    $tinhThanhId = max(0, (int)$_GET['city_id']);
}
$cityParam       = trim((string)($_GET['city'] ?? ''));
if ($tinhThanhId <= 0 && $cityParam !== '' && !in_array(mb_strtolower($cityParam, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc'], true)) {
    $cityScope = resolveDestinationKeywordScope($db, $cityParam);
    if ((int)($cityScope['matched_tinh_id'] ?? 0) > 0) {
        $tinhThanhId = (int)$cityScope['matched_tinh_id'];
    } elseif ($keyword === '') {
        $keyword = $cityParam;
    }
}
if ($keyword !== '' && empty($_GET['expand_dvhc'])) {
    $kwProvSync = resolveDestinationKeywordScope($db, $keyword);
    if ((int)($kwProvSync['matched_tinh_id'] ?? 0) > 0) {
        $tinhThanhId = (int)$kwProvSync['matched_tinh_id'];
    }
}

// [BC176] Nhận diện 41 địa danh du lịch từ landmark_id / landmark_slug hoặc truy vấn tự nhiên ("Khách sạn gần Đại Nam", "gần chợ Đà Lạt", ...)
$resolvedLandmark = null;
$reqLandmarkId   = isset($_GET['landmark_id']) && is_numeric($_GET['landmark_id']) ? max(0, (int)$_GET['landmark_id']) : 0;
$reqLandmarkSlug = isset($_GET['landmark_slug']) && is_scalar($_GET['landmark_slug']) ? trim((string)$_GET['landmark_slug']) : '';
if ($reqLandmarkId > 0 || $reqLandmarkSlug !== '') {
    $resolvedLandmark = boGetLandmarkByIdOrSlug($db, $reqLandmarkId, $reqLandmarkSlug);
} elseif ($keyword !== '' && empty($_GET['clear_dest'])) {
    $resolvedLandmark = boResolveLandmarkFromQuery($db, $keyword, true);
}
if ($resolvedLandmark !== null) {
    $destState = [
        'has_destination' => true,
        'valid'           => true,
        'is_null'         => false,
        'dest_lat'        => (float)$resolvedLandmark['Vi_Do'],
        'dest_lng'        => (float)$resolvedLandmark['Kinh_Do'],
        'dest_place'      => (string)$resolvedLandmark['Ten_Dia_Danh'],
        'dest_source'     => 'db_landmark',
        'landmark_id'     => (int)$resolvedLandmark['Ma_Dia_Danh'],
        'landmark_slug'   => (string)$resolvedLandmark['Slug'],
        'error_reason'    => 'ok',
        'error_message'   => '',
    ];
}

$rawLoaiParam    = is_scalar($_GET['loai_hinh'] ?? null) ? trim((string)$_GET['loai_hinh']) : '';
if ($rawLoaiParam === '' && $resolvedLandmark !== null && !empty($resolvedLandmark['inferred_property_type'])) {
    $rawLoaiParam = (string)$resolvedLandmark['inferred_property_type'];
}
$catCtx          = boNormalizePropertyTypeFilter($rawLoaiParam, false);
$loaiHinh        = $catCtx['loai_hinh'];
$isAllCategories = $catCtx['is_all'];
$catLabel        = $catCtx['label'];
$catNoun         = $catCtx['plural_noun'];

$minPrice        = max(0, (int)($_GET['min_price'] ?? 0));
$maxPrice        = max(0, (int)($_GET['max_price'] ?? 0));
$budgetScope     = function_exists('boNormalizeBudgetScope')
    ? boNormalizeBudgetScope(isset($_GET['budget_scope']) ? (string)$_GET['budget_scope'] : (string)($tripCtx['budget_scope'] ?? 'per_night_total'), 'per_night_total')
    : 'per_night_total';
$budgetIncludesTax = array_key_exists('budget_includes_tax', $_GET)
    ? in_array(strtolower(trim((string)$_GET['budget_includes_tax'])), ['1', 'true', 'yes', 'on'], true)
    : !empty($tripCtx['budget_includes_tax']);
$tripType        = array_key_exists('trip_type', $_GET)
    ? (function_exists('boNormalizeTripType') ? boNormalizeTripType((string)$_GET['trip_type']) : trim((string)$_GET['trip_type']))
    : (string)($tripCtx['trip_type'] ?? '');
$rawSoftGet      = $_GET['soft_preferences'] ?? ($tripCtx['soft_preferences'] ?? []);
$softPreferences = is_array($rawSoftGet)
    ? array_values(array_unique(array_filter(array_map('trim', array_map('strval', $rawSoftGet)))))
    : array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$rawSoftGet)))));
$freeTextIntent  = array_key_exists('free_text_intent', $_GET)
    ? (function_exists('boSanitizeFreeTextIntent') ? boSanitizeFreeTextIntent((string)$_GET['free_text_intent']) : trim((string)$_GET['free_text_intent']))
    : (string)($tripCtx['free_text_intent'] ?? '');
$stars           = (int)($_GET['stars'] ?? 0);
$soSao           = (int)($_GET['so_sao'] ?? 0);
$soSaoFilter     = max(0, min(5, $stars ?: $soSao));
$minRating       = max(0.0, min(10.0, (float)($_GET['min_rating'] ?? 0)));
$datNgayOnly     = !empty($_GET['dat_ngay']) || !empty($_GET['co_the_dat']);
$isNearMe        = !empty($_GET['near_me']) || (($destState['dest_source'] ?? '') === 'geolocation');
$hasExplicitSort = isset($_GET['sort']) && trim((string)$_GET['sort']) !== '';
$sortBy          = $hasExplicitSort
    ? trim((string)$_GET['sort'])
    : (($resolvedLandmark !== null || $isNearMe || (!empty($destState['has_destination']) && !empty($destState['valid']))) ? 'khoang_cach' : 'de_xuat');
if (!in_array($sortBy, ['de_xuat', 'khoang_cach', 'gia_tang', 'gia_giam', 'danh_gia', 'sao_giam'], true)) {
    $sortBy = 'de_xuat';
}
$landmarkDefaultRadius = ($resolvedLandmark !== null && (float)($resolvedLandmark['Ban_Kinh_Mac_Dinh_Km'] ?? 0) > 0)
    ? (float)$resolvedLandmark['Ban_Kinh_Mac_Dinh_Km']
    : null;
$activeRadiusKm  = resolveRadiusParam($_GET, $isNearMe, $landmarkDefaultRadius);

$hasDateFilter   = $demand['date_valid'];
$soDem           = max(1, (int)($demand['nights'] ?? 1));

// ── Danh sách loại hình & tiện nghi ──────────────────────────────────────────
$danhSachLoai = boGetCanonicalPropertyTypes();

$stmtTN = $db->prepare("
    SELECT Ma_Tien_Nghi, Ten_Tien_Nghi, Icon, Loai_Tien_Nghi
    FROM   TIENNGHI
    WHERE  Trang_Thai = 'active' AND Loai_Tien_Nghi = 'hotel'
    ORDER  BY Ma_Tien_Nghi ASC
");
$stmtTN->execute();
$danhSachTienNghi = $stmtTN->fetchAll();

$tienNghiById = [];
foreach ($danhSachTienNghi as $tnRow) {
    $tienNghiById[(int)$tnRow['Ma_Tien_Nghi']] = $tnRow;
}

if (!function_exists('getFilterAmenityIcon')) {
    function getFilterAmenityIcon(?string $dbIcon, string $name = ''): string
    {
        $dbIcon = trim((string)$dbIcon);
        if (strpos($dbIcon, 'fa-') !== false) {
            return $dbIcon;
        }
        $iconMap = [
            'wifi'            => 'fa-solid fa-wifi',
            'pool'            => 'fa-solid fa-person-swimming',
            'parking'         => 'fa-solid fa-square-parking',
            'restaurant'      => 'fa-solid fa-utensils',
            'air-conditioner' => 'fa-solid fa-snowflake',
            'reception'       => 'fa-solid fa-bell-concierge',
            'beach'           => 'fa-solid fa-umbrella-beach',
            'breakfast'       => 'fa-solid fa-mug-hot',
            'family'          => 'fa-solid fa-users',
            'spa'             => 'fa-solid fa-spa',
            'gym'             => 'fa-solid fa-dumbbell',
            'fridge'          => 'fa-solid fa-temperature-low',
            'hot-water'       => 'fa-solid fa-fire',
            'shower'          => 'fa-solid fa-shower',
        ];
        $key = strtolower($dbIcon);
        if (isset($iconMap[$key])) {
            return $iconMap[$key];
        }
        $lowerName = mb_strtolower($name, 'UTF-8');
        if (mb_strpos($lowerName, 'wifi') !== false)      return 'fa-solid fa-wifi';
        if (mb_strpos($lowerName, 'hồ bơi') !== false)    return 'fa-solid fa-person-swimming';
        if (mb_strpos($lowerName, 'đỗ xe') !== false)     return 'fa-solid fa-square-parking';
        if (mb_strpos($lowerName, 'nhà hàng') !== false)  return 'fa-solid fa-utensils';
        if (mb_strpos($lowerName, 'điều hòa') !== false)  return 'fa-solid fa-snowflake';
        if (mb_strpos($lowerName, 'lễ tân') !== false)    return 'fa-solid fa-bell-concierge';
        if (mb_strpos($lowerName, 'biển') !== false)      return 'fa-solid fa-umbrella-beach';
        if (mb_strpos($lowerName, 'bữa sáng') !== false)  return 'fa-solid fa-mug-hot';
        if (mb_strpos($lowerName, 'gia đình') !== false)  return 'fa-solid fa-users';
        if (mb_strpos($lowerName, 'spa') !== false)       return 'fa-solid fa-spa';
        if (mb_strpos($lowerName, 'gym') !== false)       return 'fa-solid fa-dumbbell';
        if (mb_strpos($lowerName, 'tủ lạnh') !== false)   return 'fa-solid fa-temperature-low';
        if (mb_strpos($lowerName, 'nước nóng') !== false) return 'fa-solid fa-fire';
        if (mb_strpos($lowerName, 'vòi tắm') !== false)   return 'fa-solid fa-shower';
        return 'fa-solid fa-circle-check';
    }
}

$selectedAmenityIds = [];
if (isset($_GET['amenities'])) {
    $rawAm = is_array($_GET['amenities']) ? $_GET['amenities'] : explode(',', (string)$_GET['amenities']);
    foreach ($rawAm as $val) {
        $idVal = (int)trim((string)$val);
        if ($idVal > 0) {
            $selectedAmenityIds[] = $idVal;
        }
    }
}
$legacyAmenityMap = [
    'am_wifi'           => 1,
    'am_ho_boi'         => 2,
    'am_cho_de_xe'      => 3,
    'am_bai_do_xe'      => 3,
    'am_nha_hang'       => 4,
    'am_dieu_hoa'       => 5,
    'am_le_tan'         => 6,
    'am_gan_bien'       => 7,
    'am_bua_sang'       => 8,
    'am_phong_gia_dinh' => 9,
    'am_phong_4'        => 9,
    'am_spa'            => 10,
    'am_gym'            => 11,
    'am_tu_lanh'        => 12,
    'am_nuoc_nong'      => 13,
    'am_voi_tam'        => 14,
];
foreach ($_GET as $gKey => $gVal) {
    if (strpos((string)$gKey, 'am_') === 0 && !empty($gVal)) {
        if (isset($legacyAmenityMap[$gKey])) {
            $selectedAmenityIds[] = $legacyAmenityMap[$gKey];
        } elseif (preg_match('/^am_(\d+)$/', (string)$gKey, $mAm)) {
            $selectedAmenityIds[] = (int)$mAm[1];
        } else {
            $selectedAmenityIds[] = -1;
        }
    }
}
$selectedAmenityIds = array_values(array_unique($selectedAmenityIds));

// ── Danh sách tỉnh/thành (sắp xếp phổ biến lên đầu) ─────────────────────────
$stmtTinh = $db->prepare("
    SELECT tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh,
           (SELECT COUNT(*) FROM KHACHSAN k2
            WHERE k2.Ma_Tinh_Thanh = tt.Ma_Tinh_Thanh
              AND k2.Trang_Thai IN ('active', 'reference')
              AND COALESCE(k2.An_Danh_Muc_Chinh, 0) = 0) AS So_KS
    FROM   TINH_THANH tt
    WHERE  tt.Trang_Thai = 'active'
    ORDER  BY So_KS DESC, tt.Ten_Tinh_Thanh ASC
");
$stmtTinh->execute();
$danhSachTinh = $stmtTinh->fetchAll();

// ── Build query tìm kiếm ─────────────────────────────────────────────────────
$where  = ["k.Trang_Thai IN ('active', 'reference')"];
$strictRoomSql = $datNgayOnly
    || !empty($demand['has_strict_room_demand'])
    || ($minPrice > 0)
    || ($maxPrice > 0)
    || (!empty($bedTypes) && $bedMode === 'required');

if (empty($_GET['include_hidden_demo']) || !function_exists('canAccessOperations') || !canAccessOperations()) {
    $where[] = "COALESCE(k.An_Danh_Muc_Chinh, 0) = 0";
    if ($strictRoomSql) {
        $where[] = "EXISTS (SELECT 1 FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active')";
    } else {
        // [BC176] Giữ đầy đủ 296 cơ sở công khai (bao gồm 167 cơ sở reference xác minh chưa có phòng giả) khi duyệt thường
        $where[] = "(k.Trang_Thai = 'reference' OR EXISTS (SELECT 1 FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active'))";
    }
}
$params = [];
if ($datNgayOnly) {
    $where[] = buildBookableNowSqlFilter($demand, $rooms, $guests, $children, $params);
}
if (!empty($bedTypes) && $bedMode === 'required') {
    $bedSql = buildBedFilterSqlClause($bedTypes, $bedMode, $rooms, (string)$demand['room_mode']);
    if ($bedSql !== '') {
        $where[] = $bedSql;
    }
}

$kwScope = $resolvedLandmark === null ? resolveDestinationKeywordScope($db, $keyword) : ['matched_tinh_id' => 0, 'matched_tinh_name' => '', 'matched_dvhc_id' => 0, 'ascii_keyword' => ''];
$expandDvhc = ($_GET['expand_dvhc'] ?? '') === '1';
if ($keyword !== '' && $resolvedLandmark === null) {
    if ($expandDvhc && (int)$kwScope['matched_dvhc_id'] > 0) {
        $where[]            = "tt.Ma_DVHC = :kw_dvhc";
        $params[':kw_dvhc'] = (int)$kwScope['matched_dvhc_id'];
    } elseif ((int)$kwScope['matched_tinh_id'] > 0) {
        $where[]            = "k.Ma_Tinh_Thanh = :kw_tinh";
        $params[':kw_tinh'] = (int)$kwScope['matched_tinh_id'];
    } else {
        $where[]        = "(k.Ten_Khach_San LIKE :kw OR k.Dia_Chi LIKE :kw2 OR tt.Ten_Tinh_Thanh LIKE :kw3 OR COALESCE(k.Khu_Vuc_Du_Lich,'') LIKE :kw4)";
        $params[':kw']  = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
        $params[':kw3'] = '%' . $keyword . '%';
        $params[':kw4'] = '%' . $keyword . '%';
    }
}

if ($tinhThanhId > 0) {
    $where[]         = "k.Ma_Tinh_Thanh = :tinh";
    $params[':tinh'] = $tinhThanhId;
}

if (!$isAllCategories && $loaiHinh !== '') {
    $where[]         = "k.Loai_Hinh = :loai";
    $params[':loai'] = $loaiHinh;
}

if ($soSaoFilter > 0) {
    $where[]        = "k.So_Sao = :sao";
    $params[':sao'] = $soSaoFilter;
}

foreach ($selectedAmenityIds as $idx => $tnId) {
    $phHotel = ':tn_h_' . $idx;
    $phRoom  = ':tn_r_' . $idx;
    $where[] = "(
        EXISTS (
            SELECT 1
            FROM   KHACHSAN_TIENNGHI kt
            JOIN   TIENNGHI t ON t.Ma_Tien_Nghi = kt.Ma_Tien_Nghi
            WHERE  kt.Ma_Khach_San = k.Ma_Khach_San
              AND  kt.Ma_Tien_Nghi = $phHotel
              AND  t.Trang_Thai    = 'active'
        )
        OR EXISTS (
            SELECT 1
            FROM   LOAI_PHONG lp
            JOIN   LOAI_PHONG_TIENNGHI lpt ON lpt.Ma_Loai_Phong = lp.Ma_Loai_Phong
            JOIN   TIENNGHI t              ON t.Ma_Tien_Nghi    = lpt.Ma_Tien_Nghi
            WHERE  lp.Ma_Khach_San  = k.Ma_Khach_San
              AND  lp.Trang_Thai    = 'active'
              AND  lpt.Ma_Tien_Nghi = $phRoom
              AND  t.Trang_Thai     = 'active'
        )
    )";
    $params[$phHotel] = $tnId;
    $params[$phRoom]  = $tnId;
}

$hasAvailFilter = empty($demand['errors']);
if (!empty($demand['errors'])) {
    $where[] = "1 = 0";
}

$orderBy = match($sortBy) {
    'gia_tang' => "(k.Trang_Thai = 'active' AND Gia_Thap_Nhat > 0) DESC, Gia_Thap_Nhat ASC",
    'gia_giam' => "(k.Trang_Thai = 'active' AND Gia_Thap_Nhat > 0) DESC, Gia_Thap_Nhat DESC",
    'danh_gia' => 'k.Diem_Danh_Gia DESC',
    'sao_giam' => 'k.So_Sao DESC',
    default    => "(k.Trang_Thai = 'active') DESC, k.Noi_Bat DESC, k.So_Sao DESC, k.Diem_Danh_Gia DESC",
};

$whereSQL = implode(' AND ', $where);

$sql = "
    SELECT
        k.Ma_Khach_San,
        k.Ten_Khach_San,
        k.Slug,
        k.Dia_Chi,
        k.Mo_Ta_Ngan,
        k.Loai_Hinh,
        k.So_Sao,
        k.Diem_Danh_Gia,
        k.So_Luong_Danh_Gia,
        k.Noi_Bat,
        k.Trang_Thai,
        k.Vi_Do,
        k.Kinh_Do,
        COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
        COALESCE(k.Muc_Do_Chinh_Xac_Toa_Do, 'chua_xac_minh') AS Muc_Do_Chinh_Xac_Toa_Do,
        tt.Ten_Tinh_Thanh,
        tt.Ma_Tinh_Thanh,
        (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active') AS So_Loai_Phong,
        COALESCE(
            (SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem))
             FROM   GIA_PHONG gp
             JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
             WHERE  lp.Ma_Khach_San = k.Ma_Khach_San
               AND  gp.Trang_Thai   = 'active'
               AND  lp.Trang_Thai   = 'active'),
            0
        ) AS Gia_Thap_Nhat,
        (
            SELECT a.Duong_Dan_Anh
            FROM   ANH_KHACHSAN a
            WHERE  a.Ma_Khach_San = k.Ma_Khach_San
              AND  a.La_Anh_Chinh = 1
            ORDER  BY a.Thu_Tu_Hien_Thi
            LIMIT  1
        ) AS Anh_Chinh
    FROM  KHACHSAN k
    JOIN  TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    LEFT JOIN DON_VI_HANH_CHINH dvhc ON dvhc.Ma_DVHC = tt.Ma_DVHC
    WHERE $whereSQL
    ORDER BY $orderBy
";

// [Perf] Cache kết quả tìm kiếm đã tính giá/sức chứa/AI trong 300s (dùng chung mọi trang phân trang; tự xóa khi boInvalidateAiCache() chạy)
$tkListCacheKey = json_encode([
    'v' => 1,
    'sql' => $whereSQL . '|' . $orderBy,
    'params' => $params,
    'checkin' => $checkin,
    'checkout' => $checkout,
    'guests' => $guests,
    'children' => $children,
    'rooms' => $rooms,
    'room_mode' => $demand['room_mode'] ?? '',
    'min_price' => $minPrice,
    'max_price' => $maxPrice,
    'budget_scope' => $budgetScope,
    'budget_inc_tax' => $budgetIncludesTax,
    'min_rating' => $minRating,
    'sort' => $sortBy,
    'trip_type' => $tripType,
    'soft_prefs' => $softPreferences,
    'free_text' => $freeTextIntent,
    'bed_types' => $bedTypes,
    'bed_mode' => $bedMode,
    'loai_hinh' => $loaiHinh,
    'keyword' => $keyword,
    'radius_km' => $activeRadiusKm,
    'dest' => [
        $destState['has_destination'] ?? false,
        $destState['valid'] ?? false,
        $destState['dest_lat'] ?? null,
        $destState['dest_lng'] ?? null,
        $destState['dest_place'] ?? '',
    ],
    'amenities' => $selectedAmenityIds,
    'landmark' => $resolvedLandmark ? (int)$resolvedLandmark['Ma_Dia_Danh'] : null,
], JSON_UNESCAPED_UNICODE);

$tkListCached = function_exists('boPerfCacheGet') ? boPerfCacheGet('tk_list', (string)$tkListCacheKey, 300) : null;
if (is_array($tkListCached) && isset($tkListCached['ketQua']) && is_array($tkListCached['ketQua'])) {
    $ketQua                    = $tkListCached['ketQua'];
    $excludedGroupD            = is_array($tkListCached['excludedGroupD'] ?? null) ? $tkListCached['excludedGroupD'] : [];
    $excludedEstimatedInRadius = (int)($tkListCached['excludedEstimatedInRadius'] ?? 0);
    $aiRelaxationSuggestions   = is_array($tkListCached['aiRelaxationSuggestions'] ?? null) ? $tkListCached['aiRelaxationSuggestions'] : [];
    $aiEnrichRes               = ['hotels' => $ketQua, 'relaxation_suggestions' => $aiRelaxationSuggestions];
} else {

$stmt = $db->prepare($sql);
$stmt->execute($params);
$ketQua = $stmt->fetchAll();

// Đánh giá sức chứa, giá phòng, đánh giá xác thực sau lưu trú (1 truy vấn bulk, 0 N+1)
$tierOrder = ['A' => 1, 'B' => 2, 'C' => 3];
$get4StateCapacityTierRank = static function (array $row): int {
    $ev = $row['_demand_eval'] ?? [];
    $tier = (string)($ev['tier'] ?? 'C');
    $capState = (string)($ev['capacity_fit_state'] ?? '');
    if ($capState === BO_CAP_VERIFIED_FIT || ($tier === 'A' && $capState === '')) return 1;
    if ($capState === BO_CAP_CONDITIONAL_FIT) return 2;
    if ($capState === BO_CAP_UNKNOWN_CAPACITY || $tier === 'C') return 3;
    return 4;
};
$get4StateSortRank = static function (array $row) use ($tierOrder): int {
    $ev = $row['_demand_eval'] ?? [];
    $tier = (string)($ev['tier'] ?? 'C');
    $capState = (string)($ev['capacity_fit_state'] ?? '');
    if ($tier === 'A' && ($capState === '' || $capState === BO_CAP_VERIFIED_FIT)) return 1;
    if ($capState === BO_CAP_VERIFIED_FIT) return 2;
    if ($capState === BO_CAP_CONDITIONAL_FIT) return 3;
    if ($capState === BO_CAP_UNKNOWN_CAPACITY || $tier === 'C') return 4;
    return ($tierOrder[$tier] ?? 9) + 4;
};
$excludedGroupD = [];
if (!empty($ketQua)) {
    $hotelIds = array_column($ketQua, 'Ma_Khach_San');
    $roomsByHotel = bulkFetchHotelRoomTypes($db, $hotelIds);
    $tkRatingSummariesAll = boFetchHotelRatingSummaries($db, $hotelIds);
    $matchedHotels = [];

    $demand['min_price']           = $minPrice;
    $demand['max_price']           = $maxPrice;
    $demand['budget_scope']        = $budgetScope;
    $demand['budget_includes_tax'] = $budgetIncludesTax;
    $demand['trip_type']           = $tripType;
    $demand['prefer_cheapest']     = ($sortBy === 'gia_tang' || $tripType === 'tiet_kiem' || $maxPrice > 0);

    foreach ($ketQua as $ksRow) {
        $hid = (int)$ksRow['Ma_Khach_San'];
        if (isset($tkRatingSummariesAll[$hid])) {
            $ksRow['_rating_summary'] = $tkRatingSummariesAll[$hid];
        }
        $eval = evaluateHotelForDemand($db, $ksRow, $roomsByHotel[$hid] ?? [], $demand);
        $ksRow['_demand_eval'] = $eval;

        if ($eval['tier'] === 'D') {
            $excludedGroupD[] = $ksRow;
            continue;
        }
        $compareScopePrice = isset($eval['display_price_scope']) && (float)$eval['display_price_scope'] > 0
            ? (float)$eval['display_price_scope']
            : (float)($eval['display_price'] ?? 0);
        $compareScopeMinPrice = isset($eval['display_price_scope_min']) && (float)$eval['display_price_scope_min'] > 0
            ? (float)$eval['display_price_scope_min']
            : $compareScopePrice;
        if ($minPrice > 0 && ($compareScopeMinPrice <= 0 || $compareScopeMinPrice < $minPrice)) {
            continue;
        }
        if ($maxPrice > 0 && ($compareScopePrice <= 0 || $compareScopePrice > $maxPrice)) {
            continue;
        }
        if ($minRating > 0.0) {
            $rSum = $ksRow['_rating_summary'] ?? null;
            $rScore10 = is_array($rSum) && !empty($rSum['has_reviews']) ? (float)($rSum['normalized_score_10'] ?? 0) : 0.0;
            if ($rScore10 < $minRating) {
                continue;
            }
        }
        if ($eval['display_price'] > 0 && !empty($eval['best_plan']) && (($ksRow['Trang_Thai'] ?? '') !== 'reference')) {
            $ksRow['Gia_Thap_Nhat']       = (float)$eval['best_plan']['avg_nightly'];
            $ksRow['Tong_Tien_Thap_Nhat'] = (float)$eval['best_plan']['total_price'];
            $ksRow['So_Dem_Tim']          = $soDem;
            $ksRow['So_Phong_Tim']        = $eval['best_plan']['total_rooms'];
        } else {
            $ksRow['Gia_Thap_Nhat']       = 0;
        }
        $matchedHotels[] = $ksRow;
    }

    $getEffectiveSortPrice = static function (array $row): float {
        if (($row['Trang_Thai'] ?? '') === 'reference') {
            return 0.0;
        }
        $evalPrice = (float)($row['_demand_eval']['display_price'] ?? 0);
        if ($evalPrice > 0) {
            return $evalPrice;
        }
        $rawPrice = (float)($row['Gia_Thap_Nhat'] ?? 0);
        return $rawPrice > 0 ? $rawPrice : 0.0;
    };

    if ($sortBy === 'de_xuat' || $sortBy === 'khoang_cach') {
        usort($matchedHotels, static function ($a, $b) use ($get4StateSortRank) {
            $ra = $get4StateSortRank($a);
            $rb = $get4StateSortRank($b);
            if ($ra !== $rb) return $ra <=> $rb;
            $ba = (float)($a['_demand_eval']['best_plan']['bed_match_ratio'] ?? 0);
            $bb = (float)($b['_demand_eval']['best_plan']['bed_match_ratio'] ?? 0);
            if (abs($ba - $bb) > 0.001) return $bb <=> $ba;
            return 0;
        });
    } elseif ($sortBy === 'gia_tang') {
        usort($matchedHotels, static function ($a, $b) use ($getEffectiveSortPrice) {
            $pa = $getEffectiveSortPrice($a);
            $pb = $getEffectiveSortPrice($b);
            if (($pa > 0) !== ($pb > 0)) return ($pa > 0) ? -1 : 1;
            if ($pa > 0 && $pb > 0 && $pa != $pb) return $pa <=> $pb;
            $actA = (($a['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            $actB = (($b['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            if ($actA !== $actB) return $actA <=> $actB;
            return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
        });
    } elseif ($sortBy === 'gia_giam') {
        usort($matchedHotels, static function ($a, $b) use ($getEffectiveSortPrice) {
            $pa = $getEffectiveSortPrice($a);
            $pb = $getEffectiveSortPrice($b);
            if (($pa > 0) !== ($pb > 0)) return ($pa > 0) ? -1 : 1;
            if ($pa > 0 && $pb > 0 && $pa != $pb) return $pb <=> $pa;
            $actA = (($a['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            $actB = (($b['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            if ($actA !== $actB) return $actA <=> $actB;
            return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
        });
    } elseif ($sortBy === 'danh_gia') {
        usort($matchedHotels, static function ($a, $b) {
            $ra = !empty($a['_rating_summary']['has_reviews']) ? (float)($a['_rating_summary']['normalized_score_10'] ?? 0) : -1.0;
            $rb = !empty($b['_rating_summary']['has_reviews']) ? (float)($b['_rating_summary']['normalized_score_10'] ?? 0) : -1.0;
            if ($ra !== $rb) return $rb <=> $ra;
            return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
        });
    }
    $ketQua = prioritizeExactHotelNameMatches($matchedHotels, $keyword);
}

$ketQua = attachAndSortHotelsByDistance($ketQua, $destState, false, 2);

// [BC173 Geo Honesty] Không tính khoảng cách giả cho tọa độ ước lượng theo khu vực
foreach ($ketQua as &$estH) {
    if ((int)($estH['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
        $estH['Trang_Thai_Khoang_Cach']     = 'estimated_centroid';
        $estH['Khoang_Cach_Km']             = null;
        $estH['Khoang_Cach_Duong_Thang_Km'] = null;
        $estH['Khoang_Cach_Duong_Bo_Km']    = null;
        $estH['Nhan_Khoang_Cach']           = 'Vị trí ước lượng theo khu vực';
    }
}
unset($estH);

if ($sortBy === 'khoang_cach' && !empty($destState['has_destination']) && !empty($destState['valid'])) {
    // [BC178 DEF-QA-CUST-05] Ưu tiên tuyệt đối tầng sức chứa 4 trạng thái
    // (VERIFIED_FIT rank 1 > CONDITIONAL_FIT rank 2 > UNKNOWN_CAPACITY rank 3),
    // sau đó mới sắp xếp tăng dần theo khoảng cách đường chim bay xác thực.
    usort($ketQua, static function (array $a, array $b) use ($get4StateCapacityTierRank, $get4StateSortRank): int {
        $capA = $get4StateCapacityTierRank($a);
        $capB = $get4StateCapacityTierRank($b);
        if ($capA !== $capB) {
            return $capA <=> $capB;
        }
        $validA = (($a['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && $a['Khoang_Cach_Km'] !== null);
        $validB = (($b['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && $b['Khoang_Cach_Km'] !== null);
        if ($validA !== $validB) {
            return $validA ? -1 : 1;
        }
        if ($validA && $validB) {
            $distA = (float)($a['Khoang_Cach_Duong_Thang_Km'] ?? $a['Khoang_Cach_Km']);
            $distB = (float)($b['Khoang_Cach_Duong_Thang_Km'] ?? $b['Khoang_Cach_Km']);
            if (abs($distA - $distB) > 0.0001) {
                return $distA <=> $distB;
            }
        }
        return $get4StateSortRank($a) <=> $get4StateSortRank($b);
    });
}

$excludedEstimatedInRadius = 0;
if ($activeRadiusKm !== null && !empty($destState['has_destination']) && !empty($destState['valid'])) {
    foreach ($ketQua as $chkEst) {
        if ((int)($chkEst['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
            $excludedEstimatedInRadius++;
        }
    }
    $ketQua = filterHotelsByRadius($ketQua, $destState, $activeRadiusKm);
}

$aiCityFilter = '';
$targetTinhForAi = $tinhThanhId > 0 ? $tinhThanhId : (!$expandDvhc ? (int)($kwScope['matched_tinh_id'] ?? 0) : 0);
if ($targetTinhForAi > 0) {
    foreach ($danhSachTinh as $tRowAi) {
        if ((int)$tRowAi['Ma_Tinh_Thanh'] === $targetTinhForAi) {
            $aiCityFilter = (string)$tRowAi['Ten_Tinh_Thanh'];
            break;
        }
    }
}
$aiEnrichRes = enrichSearchResultsWithFlaskAi($ketQua, [
    'checkin'             => $checkin,
    'checkout'            => $checkout,
    'adults'              => $guests,
    'children'            => $children,
    'rooms'               => $rooms,
    'room_mode'           => $demand['room_mode'],
    'bed_types'           => $bedTypes,
    'bed_mode'            => $bedMode,
    'landmark_id'         => $resolvedLandmark ? (int)$resolvedLandmark['Ma_Dia_Danh'] : null,
    'landmark_slug'       => $resolvedLandmark ? (string)$resolvedLandmark['Slug'] : null,
    'max_price'           => $maxPrice,
    'budget_scope'        => $budgetScope,
    'budget_includes_tax' => $budgetIncludesTax,
    'trip_type'           => $tripType,
    'soft_preferences'    => $softPreferences,
    'free_text_intent'    => $freeTextIntent,
    'loai_hinh'           => $loaiHinh,
    'property_type'       => $loaiHinh,
    'city'                => $aiCityFilter,
    'dest_lat'            => $destState['dest_lat'] ?? null,
    'dest_lng'            => $destState['dest_lng'] ?? null,
    'radius_km'           => $activeRadiusKm,
    'required_amenities'  => $selectedAmenityIds,
    'sort_by'             => $sortBy,
]);
$ketQua = $aiEnrichRes['hotels'];
$aiRelaxationSuggestions = is_array($aiEnrichRes['relaxation_suggestions'] ?? null) ? $aiEnrichRes['relaxation_suggestions'] : [];

if (function_exists('boPerfCacheSet')) {
    boPerfCacheSet('tk_list', (string)$tkListCacheKey, [
        'ketQua'                    => $ketQua,
        'excludedGroupD'            => $excludedGroupD,
        'excludedEstimatedInRadius' => $excludedEstimatedInRadius,
        'aiRelaxationSuggestions'   => $aiRelaxationSuggestions,
    ]);
}
} // end tk_list cache
$tongKetQua = count($ketQua);

$tierCounts = ['A' => 0, 'B' => 0, 'C' => 0];
foreach ($ketQua as $tkCountRow) {
    $tKey = (string)($tkCountRow['_demand_eval']['tier'] ?? 'B');
    if (!isset($tierCounts[$tKey])) $tKey = 'B';
    $tierCounts[$tKey]++;
}

// [BC175 Category Integrity] 0-result alternatives:
// 1. Tôn trọng $loaiHinh trước (cùng loại hình đã chọn).
// 2. Chỉ đặt các loại hình khác vào mục RIÊNG BIỆT "Gợi ý loại chỗ nghỉ khác" cần người dùng chủ động nhấn mở!
$searchSameTypeAlternatives  = [];
$searchOtherTypeAlternatives = [];
if ($tongKetQua === 0 && empty($demand['errors'])) {
    try {
        $altTargetTinh = $tinhThanhId > 0 ? $tinhThanhId : (int)($kwScope['matched_tinh_id'] ?? 0);
        $loadAlternatives = static function (string $typeFilterMode, string $typeVal) use ($db, $altTargetTinh, $checkin, $checkout, $demand, $destState): array {
            $sqlAlt = "
                SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Loai_Hinh, k.So_Sao, k.Dia_Chi, k.Ma_Tinh_Thanh,
                       tt.Ten_Tinh_Thanh,
                       (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1 ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Chinh
                FROM   KHACHSAN k
                JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
                JOIN   DOITAC dt     ON dt.Ma_Doi_Tac    = k.Ma_Doi_Tac
                WHERE  k.Trang_Thai = 'active'
                  AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND  dt.Trang_Thai_Xac_Minh = 'da_xac_minh'
                  AND  dt.Duoc_Phep_Nhan_Booking = 1
            ";
            $altParams = [':same_tinh' => $altTargetTinh];
            if ($typeFilterMode === 'same' && $typeVal !== '') {
                $sqlAlt .= " AND k.Loai_Hinh = :alt_loai ";
                $altParams[':alt_loai'] = $typeVal;
            } elseif ($typeFilterMode === 'other' && $typeVal !== '') {
                $sqlAlt .= " AND k.Loai_Hinh <> :alt_loai ";
                $altParams[':alt_loai'] = $typeVal;
            }
            $sqlAlt .= " ORDER BY (k.Ma_Tinh_Thanh = :same_tinh) DESC, k.So_Sao DESC, k.Ma_Khach_San ASC LIMIT 10";
            $stAlt = $db->prepare($sqlAlt);
            $stAlt->execute($altParams);
            $altCandidates = $stAlt->fetchAll(PDO::FETCH_ASSOC);
            // [BC178 PERF-N1-01] Tải theo lô tồn phòng & đơn giá cho tối đa 10 KS ứng viên trong 3 truy vấn IN(...)
            $candHotelIds = array_map(static fn($r) => (int)$r['Ma_Khach_San'], $altCandidates);
            $ratesBatch = function_exists('boBatchLoadAlternativeHotelRates')
                ? boBatchLoadAlternativeHotelRates($db, $candHotelIds, $checkin, $checkout)
                : [];
            $out = [];
            foreach ($altCandidates as $sah) {
                if (count($out) >= 4) break;
                $sahId = (int)$sah['Ma_Khach_San'];
                if (!isset($ratesBatch[$sahId])) {
                    continue;
                }
                $minSahPrice = (float)$ratesBatch[$sahId]['min_price'];
                $minSahAvail = (int)$ratesBatch[$sahId]['min_avail'];
                $altP = appendDestinationParamsToArray($demand['url_params'], $destState);
                $altP['id'] = $sahId;
                if (!empty($sah['Loai_Hinh'])) $altP['loai_hinh'] = (string)$sah['Loai_Hinh'];
                $out[] = [
                    'hotel_id'  => $sahId,
                    'name'      => (string)$sah['Ten_Khach_San'],
                    'type'      => (string)($sah['Loai_Hinh'] ?? 'Khách sạn'),
                    'city'      => (string)$sah['Ten_Tinh_Thanh'],
                    'stars'     => (int)($sah['So_Sao'] ?? 0),
                    'image'     => imageUrlKhachSan($sah['Anh_Chinh'] ?? null, (string)$sah['Ten_Khach_San'], (string)$sah['Ten_Tinh_Thanh'], (string)($sah['Loai_Hinh'] ?? '')),
                    'min_price' => $minSahPrice,
                    'min_avail' => $minSahAvail,
                    'url'       => BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($altP) . '#rooms',
                ];
            }
            return $out;
        };

        if (!$isAllCategories && $loaiHinh !== '') {
            $searchSameTypeAlternatives  = $loadAlternatives('same', $loaiHinh);
            $searchOtherTypeAlternatives = $loadAlternatives('other', $loaiHinh);
        } else {
            $searchSameTypeAlternatives = $loadAlternatives('all', '');
        }
    } catch (Throwable $e) {
        $searchSameTypeAlternatives  = [];
        $searchOtherTypeAlternatives = [];
    }
}

// Phân trang (map payload giữ toàn bộ $ketQua khớp 100% $tongKetQua)
$searchPerPage    = 20;
$searchTotalPages = max(1, (int)ceil($tongKetQua / $searchPerPage));
$searchPageNum    = max(1, min($searchTotalPages, (int)($_GET['page'] ?? 1)));
$searchOffset     = ($searchPageNum - 1) * $searchPerPage;
$ketQuaTrang      = array_slice($ketQua, $searchOffset, $searchPerPage);
$boCardImageRoles = (!empty($ketQuaTrang) && function_exists('boGetImageRolesBatch'))
    ? boGetImageRolesBatch($db, array_column($ketQuaTrang, 'Anh_Chinh'))
    : [];

$selectedTinhName = '';
if ($tinhThanhId > 0) {
    foreach ($danhSachTinh as $t) {
        if ((int)$t['Ma_Tinh_Thanh'] === $tinhThanhId) {
            $selectedTinhName = (string)$t['Ten_Tinh_Thanh'];
            break;
        }
    }
}

$pageTitle = $keyword !== ''
    ? 'Tìm kiếm ' . $catNoun . ': ' . $keyword . ' – ' . SITE_NAME
    : ($isAllCategories ? 'Tìm kiếm chỗ nghỉ – ' . SITE_NAME : 'Tìm kiếm ' . $catLabel . ' – ' . SITE_NAME);
$pageDesc  = 'Tìm kiếm và đặt phòng ' . $catNoun . ' phù hợp với chuyến đi của bạn trên BookingOne.';

include 'includes/header.php';
include 'includes/navbar.php';

$resetParams = [
    'checkin'   => $checkin,
    'checkout'  => $checkout,
    'adults'    => $guests,
    'guests'    => $guests,
    'children'  => $children,
    'room_mode' => $demand['room_mode'],
];
if (!empty($demand['child_ages'])) {
    $resetParams['child_ages'] = implode(',', $demand['child_ages']);
}
if ($demand['room_mode'] === 'manual' && $rooms !== null) {
    $resetParams['rooms'] = (int)$rooms;
}
$emptyResetUrl = $boUsingDefaultDates
    ? (BASE_URL . 'tim-kiem.php')
    : (BASE_URL . 'tim-kiem.php?' . http_build_query([
        'checkin'   => $checkin,
        'checkout'  => $checkout,
        'room_mode' => 'auto',
    ]));
$resetUrl = ($tongKetQua === 0 && !empty($excludedGroupD))
    ? $emptyResetUrl
    : (BASE_URL . 'tim-kiem.php?' . http_build_query($resetParams));

$activeChips = buildActiveFilterChips('tim-kiem.php', $_GET, [
    'keyword'             => $resolvedLandmark === null ? $keyword : '',
    'landmark_name'       => $resolvedLandmark ? (string)$resolvedLandmark['Ten_Dia_Danh'] : '',
    'tinh_thanh_id'       => $tinhThanhId,
    'tinh_name'           => $selectedTinhName,
    'stars'               => $soSaoFilter,
    'min_price'           => $minPrice,
    'max_price'           => $maxPrice,
    'min_rating'          => $minRating,
    'dat_ngay'            => $datNgayOnly,
    'radius_km'           => $activeRadiusKm,
    'bed_types'           => $bedTypes,
    'bed_mode'            => $bedMode,
    'loai_hinh'           => $loaiHinh,
    'show_loai_hinh_chip' => (!$isAllCategories && $loaiHinh !== ''),
    'amenity_ids'         => $selectedAmenityIds,
    'tien_nghi_by_id'     => $tienNghiById,
]);

$sortOptions = [
    'de_xuat'     => 'Phù hợp nhất',
    'khoang_cach' => 'Gần điểm đến nhất',
    'gia_tang'    => 'Giá thấp đến cao',
    'gia_giam'    => 'Giá cao đến thấp',
    'danh_gia'    => 'Điểm đánh giá cao nhất',
    'sao_giam'    => 'Hạng sao cao nhất',
];
?>
<link rel="stylesheet" href="<?= asset('assets/css/listing-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/listing-tvlk.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/map-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/map-tvlk.css') ?>">
<style>
.tvl-search-shell .search-field label{flex-wrap:wrap;row-gap:2px}
.tvl-search-utils{display:none !important}
.bo-trip-context-bar{display:none !important}
.bo-radius-bar{display:none !important}
.bo-breadcrumb,.breadcrumb,.tvl-breadcrumb{display:none !important}
.bo-topbar-row2-chips{display:none !important}
.tvl-search-shell{padding:10px 14px !important}
.results-bar{background:transparent !important;border:0 !important;box-shadow:none !important;padding:2px 0 10px !important;margin-bottom:4px !important;display:flex !important;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px}
.results-bar .bo-topbar-row2{border-top:0 !important;padding-top:0 !important;margin-top:0 !important;width:auto !important}
.results-bar select{background:#EBF5FF !important;color:#0194F3 !important;border:1px solid #CFE8FF !important;border-radius:999px !important;font-weight:700 !important;padding:6px 14px !important}
@media (min-width:993px){.btn-map-results{display:none !important}}
.tvl-search-utils .bo-nearme-bar{margin-top:0}
.tvl-search-utils .bo-nearme-fallback{flex:1 0 100%;width:100%}
.tvl-search-utils .dest-map-picker-wrap{margin-top:0 !important;flex:1 1 360px}
.bo-topbar-row2-chips{display:flex;flex-wrap:wrap;align-items:center;gap:6px;flex:1 1 240px;min-width:0}
.bo-topbar-row2-controls{display:inline-flex;align-items:center;gap:10px;flex-wrap:wrap;margin-left:auto}
.bo-city-item[hidden]{display:none !important}
.bo-media-illus-note{display:inline-block;margin-top:6px;padding:3px 8px;border-radius:6px;background:#F1F5F9;color:#475569;font-size:11px;font-weight:500;line-height:1.35}
.bo-pagination{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-top:20px;padding:12px 16px;background:var(--bo-surface,#FFFFFF);border:1px solid var(--bo-border,#E2E8F0);border-radius:12px}
.bo-pagination__info{font-size:13px;font-weight:600;color:var(--bo-text-secondary,#475569);white-space:nowrap}
.bo-pagination__links{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.bo-pagination__btn{display:inline-flex;align-items:center;justify-content:center;min-width:36px;height:36px;padding:0 11px;border-radius:8px;border:1px solid var(--bo-border-strong,#CBD5E1);background:#fff;color:var(--bo-text,#0F172A);font-size:13px;font-weight:600;text-decoration:none;transition:background .15s,border-color .15s,color .15s}
.bo-pagination__btn:hover{background:var(--bo-primary-soft,#EFF6FF);border-color:var(--bo-primary,#0064D2);color:var(--bo-primary,#0064D2)}
.bo-pagination__btn.is-active{background:var(--bo-primary,#0064D2);border-color:var(--bo-primary,#0064D2);color:#fff;pointer-events:none}
.bo-pagination__btn.is-disabled{opacity:1;pointer-events:none;background:var(--bo-surface-subtle,#F1F5F9);border-color:var(--bo-border-strong,#CBD5E1);color:var(--bo-text-muted,#475569)}
.bo-pagination__dots{padding:0 4px;color:var(--bo-text-muted,#64748B);font-size:13px;user-select:none}
.bo-alt-other-types{margin-top:18px;padding-top:16px;border-top:1px dashed var(--bo-border-strong,#CBD5E1)}
.bo-alt-other-types summary{cursor:pointer;font-size:14px;font-weight:700;color:var(--bo-primary,#0064D2);display:inline-flex;align-items:center;gap:8px;list-style:none}
.bo-alt-other-types summary::-webkit-details-marker{display:none}
.bo-alt-card{display:flex;gap:12px;align-items:center;padding:10px;border-radius:10px;background:var(--bo-bg,#F8FAFC);border:1px solid var(--bo-border,#E2E8F0);text-decoration:none;color:var(--bo-text,#0F172A);transition:border-color .15s,box-shadow .15s}
.bo-alt-card:hover{border-color:var(--bo-primary,#0064D2);box-shadow:var(--bo-shadow-1)}
.bo-alt-card__img{width:80px;aspect-ratio:4/3;border-radius:8px;overflow:hidden;flex-shrink:0;background:var(--bo-surface-subtle,#F1F5F9)}
.bo-alt-card__img img{width:100%;height:100%;object-fit:cover;display:block}
@media (max-width:768px){
  .tvl-search-utils{flex-direction:column;align-items:stretch}
  .tvl-search-utils .dest-map-picker-wrap{flex:1 1 auto;width:100%}
  .bo-topbar-row2-chips{flex:0 0 auto;width:100%}
  .bo-topbar-row2-controls{margin-left:0;width:100%}
}
</style>

<!-- ═══ LISTING SEARCH SECTION ═════════════════════════════════════════════ -->
<section class="listing-search-section tvl-list-hero">
    <div class="container">
        <nav class="tvl-breadcrumb" aria-label="Breadcrumb">
            <a href="<?= BASE_URL ?>">Trang chủ</a>
            <span aria-hidden="true">/</span>
            <a href="<?= BASE_URL ?>tim-kiem.php">Tìm kiếm chỗ nghỉ</a>
            <?php if (!$isAllCategories && $loaiHinh !== ''): ?>
            <span aria-hidden="true">/</span>
            <a href="<?= e(BASE_URL . 'tim-kiem.php?loai_hinh=' . urlencode($loaiHinh)) ?>"><?= e($loaiHinh) ?></a>
            <?php endif; ?>
            <?php if ($selectedTinhName !== ''): ?>
            <span aria-hidden="true">/</span>
            <span aria-current="page"><?= e($selectedTinhName) ?></span>
            <?php elseif ($keyword !== ''): ?>
            <span aria-hidden="true">/</span>
            <span aria-current="page"><?= e($keyword) ?></span>
            <?php endif; ?>
        </nav>

        <div class="listing-search-card tvl-search-shell">
            <form class="listing-search-form" method="GET"
                  action="<?= BASE_URL ?>tim-kiem.php" id="searchFormListing" data-bo-stay-date-form="1">
                <!-- Bảo toàn loại hình & các bộ lọc đang chọn -->
                <?php if (!$isAllCategories && $loaiHinh !== ''): ?>
                <input type="hidden" name="loai_hinh" value="<?= e($loaiHinh) ?>">
                <?php endif; ?>
                <?php if ($sortBy !== ''): ?><input type="hidden" name="sort" value="<?= e($sortBy) ?>"><?php endif; ?>
                <?php if ($soSaoFilter > 0): ?><input type="hidden" name="stars" value="<?= (int)$soSaoFilter ?>"><?php endif; ?>
                <?php if ($minPrice > 0): ?><input type="hidden" name="min_price" value="<?= (int)$minPrice ?>"><?php endif; ?>
                <?php if ($maxPrice > 0): ?><input type="hidden" name="max_price" value="<?= (int)$maxPrice ?>"><?php endif; ?>
                <?php if ($minRating > 0): ?><input type="hidden" name="min_rating" value="<?= e((string)$minRating) ?>"><?php endif; ?>
                <?php if ($datNgayOnly): ?><input type="hidden" name="dat_ngay" value="1"><?php endif; ?>
                <?php if ($activeRadiusKm !== null): ?><input type="hidden" name="radius" value="<?= e((string)$activeRadiusKm) ?>"><?php endif; ?>
                <?php if ($isNearMe): ?><input type="hidden" name="near_me" value="1"><?php endif; ?>
                <?php foreach ($bedTypes as $hidBedTok): ?>
                <input type="hidden" name="bed_types[]" value="<?= e($hidBedTok) ?>">
                <?php endforeach; ?>
                <?php if (!empty($bedTypes)): ?><input type="hidden" name="bed_mode" value="<?= e($bedMode) ?>"><?php endif; ?>
                <?php foreach ($selectedAmenityIds as $hidTnId): if ($hidTnId > 0): ?>
                <input type="hidden" name="amenities[]" value="<?= (int)$hidTnId ?>">
                <?php endif; endforeach; ?>

                <!-- Điểm đến -->
                <div class="search-field">
                    <label for="ls_keyword">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Điểm đến / Chỗ nghỉ
                    </label>
                    <input type="text" id="ls_keyword" name="keyword"
                           placeholder="Thành phố, khách sạn, resort, điểm đến"
                           autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"
                           data-bo-dest-picker="1"
                           data-endpoint="<?= BASE_URL ?>ajax/search-destinations.php"
                           data-detail-base="<?= BASE_URL ?>chi-tiet-khach-san.php"
                           value="<?= e($keyword) ?>">
                    <?php include __DIR__ . '/includes/destination-picker-assets.php'; ?>
                </div>

                <!-- Nhận phòng (không lặp chuỗi ngày phía trên ô input) -->
                <div class="search-field">
                    <label for="ls_checkin">
                        <i class="fa-regular fa-calendar" aria-hidden="true"></i> <span style="white-space:nowrap">Nhận phòng</span>
                    </label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(boFormatVnDate($displayCheckin)) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="ls_checkin" name="checkin" class="bo-date-vi-input"
                               value="<?= e($displayCheckin) ?>"
                               min="<?= e($todayIso) ?>" required>
                    </div>
                </div>

                <!-- Trả phòng -->
                <div class="search-field">
                    <label for="ls_checkout">
                        <i class="fa-regular fa-calendar-check" aria-hidden="true"></i> <span style="white-space:nowrap">Trả phòng</span>
                        <span id="lsNightsPill" data-bo-nights-badge="1" style="margin-left:auto;text-transform:none;letter-spacing:0;font-size:10.5px;font-weight:700;color:var(--bo-primary,#0064D2);background:var(--bo-primary-soft,#EFF6FF);padding:1px 7px;border-radius:999px;white-space:nowrap"><?= max(1, boComputeNights($displayCheckin, $displayCheckout)) ?> đêm</span>
                    </label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(boFormatVnDate($displayCheckout)) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="ls_checkout" name="checkout" class="bo-date-vi-input"
                               value="<?= e($displayCheckout) ?>"
                               min="<?= e($minCheckoutIso) ?>" required>
                    </div>
                </div>

                <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
                <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
                <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
                <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">
                <input type="hidden" name="landmark_id"   value="<?= !empty($destState['landmark_id']) ? (int)$destState['landmark_id'] : '' ?>">
                <input type="hidden" name="landmark_slug" value="<?= !empty($destState['landmark_slug']) ? e((string)$destState['landmark_slug']) : '' ?>">
                <?php
                $pickerDemand = $demand;
                $pickerIdSuffix = 'LS';
                ob_start();
                include __DIR__ . '/includes/guest-room-picker.php';
                echo str_replace('Từ 0 đến 17 tuổi', 'Từ 0 đến 11 tuổi', (string)ob_get_clean());
                ?>

                <!-- Nút tìm -->
                <button type="submit" class="btn-search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <span>Tìm kiếm</span>
                </button>
            </form>
            <div class="tvl-search-utils">
                <?php include __DIR__ . '/includes/near-me-bar.php'; ?>
                <?php
                $keywordInputId = 'ls_keyword';
                include __DIR__ . '/includes/destination-map-picker.php';
                ?>
            </div>
        </div>
    </div>
</section>

<!-- ═══ LAYOUT 2 CỘT ════════════════════════════════════════════════════════ -->
<section class="hotel-list-section">
<div class="container">
<div class="hotel-list-layout">

    <!-- ── SIDEBAR BỘ LỌC (0 thanh cuộn lồng nhau) ────────────────────────── -->
    <div class="filter-drawer-backdrop" id="filterDrawerBackdrop"></div>
    <aside class="filter-sidebar" id="filterSidebar" aria-label="Bộ lọc tìm kiếm">
        <div class="bo-tvl-minimap-card" style="margin-bottom:12px;border-radius:12px;overflow:hidden;border:1px solid #DCE7F2;background:radial-gradient(circle at 20% 25%,#D7F0DC 0%,#D7F0DC 26%,transparent 27%),radial-gradient(circle at 85% 75%,#AADAFF 0%,#AADAFF 24%,transparent 25%),linear-gradient(135deg,#F3F8FC 0%,#E8F3FA 100%);padding:18px 12px;text-align:center;cursor:pointer" data-open-traveloka-map="1">
            <div style="width:36px;height:36px;margin:0 auto 8px;border-radius:999px;background:#0194F3;color:#FFFFFF;display:flex;align-items:center;justify-content:center;font-size:16px;box-shadow:0 4px 10px rgba(1,148,243,.32)">
                <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i>
            </div>
            <button type="button" data-open-traveloka-map="1" style="border:0;border-radius:999px;background:#0194F3;color:#FFFFFF;font-size:12.5px;font-weight:700;padding:7px 16px;cursor:pointer;box-shadow:0 3px 8px rgba(1,148,243,.28)">Khám phá trên Bản đồ</button>
        </div>
        <div class="filter-drawer-head">
            <strong style="font-size:16px;color:var(--bo-text,#0F172A)"><i class="fa-solid fa-sliders" aria-hidden="true" style="color:var(--bo-primary,#0064D2)"></i> Bộ lọc tìm kiếm</strong>
            <button type="button" class="filter-drawer-close" id="btnCloseFilterDrawer" aria-label="Đóng bộ lọc">&times;</button>
        </div>
        <form method="GET" action="<?= BASE_URL ?>tim-kiem.php" id="filterForm">
            <input type="hidden" name="keyword"     value="<?= e($keyword) ?>">
            <?php if ($activeTabCtx !== ''): ?><input type="hidden" name="tab_ctx" value="<?= e($activeTabCtx) ?>"><?php endif; ?>
            <input type="hidden" name="checkin"     value="<?= e($checkin) ?>">
            <input type="hidden" name="checkout"    value="<?= e($checkout) ?>">
            <?php if (!empty($_GET['child_ages']) && is_scalar($_GET['child_ages'])): ?>
            <input type="hidden" name="child_ages"  value="<?= e((string)$_GET['child_ages']) ?>">
            <?php endif; ?>
            <input type="hidden" name="sort"        value="<?= e($sortBy) ?>">
            <?php if ($activeRadiusKm !== null): ?><input type="hidden" name="radius" value="<?= e((string)$activeRadiusKm) ?>"><?php endif; ?>
            <?php if ($isNearMe): ?><input type="hidden" name="near_me" value="1"><?php endif; ?>
            <?php if (!empty($_GET['open_map'])): ?><input type="hidden" name="open_map" value="1"><?php endif; ?>
            <?php if ($expandDvhc): ?><input type="hidden" name="expand_dvhc" value="1"><?php endif; ?>
            <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
            <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
            <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
            <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">
            <input type="hidden" name="landmark_id"   value="<?= !empty($destState['landmark_id']) ? (int)$destState['landmark_id'] : '' ?>">
            <input type="hidden" name="landmark_slug" value="<?= !empty($destState['landmark_slug']) ? e((string)$destState['landmark_slug']) : '' ?>">

            <div class="filter-header">
                <p class="filter-sidebar-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i> Bộ lọc</p>
                <a href="<?= e($resetUrl) ?>" class="filter-reset"><i class="fa-solid fa-rotate-left fa-xs" aria-hidden="true"></i> Xóa lọc</a>
            </div>

            <!-- Tùy chọn đặt phòng -->
            <div style="margin-bottom:12px;padding:10px 12px;border:1.5px solid <?= $datNgayOnly ? 'var(--bo-primary,#0064D2)' : 'var(--bo-border,#E2E8F0)' ?>;border-radius:10px;background:<?= $datNgayOnly ? 'var(--bo-primary-soft,#EFF6FF)' : 'var(--bo-bg,#F8FAFC)' ?>;display:grid;gap:8px">
                <div style="font-size:12.5px;color:var(--bo-primary,#0064D2);font-weight:700;display:flex;align-items:center;gap:6px">
                    <i class="fa-solid fa-bed" aria-hidden="true"></i> Tùy chọn đặt phòng
                </div>
                <div style="display:flex;align-items:flex-start;gap:8px">
                    <input type="checkbox" id="filterDatNgay" name="dat_ngay" value="1" <?= $datNgayOnly ? 'checked' : '' ?> data-auto-submit="1" style="margin-top:3px">
                    <label for="filterDatNgay" style="cursor:pointer;font-size:13px;font-weight:700;color:var(--bo-text,#0F172A)">
                        Đặt ngay trực tuyến
                        <small style="display:block;font-weight:400;font-size:11.5px;color:var(--bo-text-secondary,#475569);margin-top:2px">
                            Chỉ hiển thị nơi lưu trú có giá phòng và xác nhận đặt trực tuyến ngay.
                        </small>
                    </label>
                </div>
            </div>

            <!-- Khoảng giá mỗi đêm -->
            <?php include __DIR__ . '/includes/filter-price-box.php'; ?>

            <!-- Loại hình lưu trú -->
            <details class="tvl-acc" open>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-building" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Loại hình lưu trú</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body">
                    <label class="filter-radio <?= $isAllCategories ? 'filter-radio--active' : '' ?>" for="filterTypeAll">
                        <input type="radio" id="filterTypeAll" name="loai_hinh" value="" <?= $isAllCategories ? 'checked' : '' ?>>
                        <span>Tất cả chỗ nghỉ</span>
                    </label>
                    <?php foreach ($danhSachLoai as $lhIdx => $lh):
                        $lhIdAttr = 'filterType_' . $lhIdx;
                        $lhActive = (!$isAllCategories && $loaiHinh === $lh);
                    ?>
                    <label class="filter-radio <?= $lhActive ? 'filter-radio--active' : '' ?>" for="<?= $lhIdAttr ?>">
                        <input type="radio" id="<?= $lhIdAttr ?>" name="loai_hinh" value="<?= e($lh) ?>" <?= $lhActive ? 'checked' : '' ?>>
                        <span><?= e($lh) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </details>

            <!-- Thành phố (0 nested scrollbar) -->
            <details class="tvl-acc" open>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-location-dot" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Thành phố</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body">
                    <label for="cityFilterSearch" class="sr-only">Tìm nhanh tỉnh hoặc thành phố</label>
                    <input type="search" id="cityFilterSearch" class="bo-filter-city-search" placeholder="Tìm nhanh tỉnh/thành..." autocomplete="off">
                    <div id="boCityFilterList">
                        <label class="filter-radio <?= $tinhThanhId === 0 ? 'filter-radio--active' : '' ?>" for="filterCity_0">
                            <input type="radio" id="filterCity_0" name="tinh_thanh_id" value="0" <?= $tinhThanhId === 0 ? 'checked' : '' ?>>
                            <span>Tất cả thành phố</span>
                        </label>
                        <?php
                        $extraCityCount = 0;
                        foreach ($danhSachTinh as $cIdx => $tinh):
                            $tid = (int)$tinh['Ma_Tinh_Thanh'];
                            $isSelCity = ($tinhThanhId === $tid);
                            $isExtra = ($cIdx >= 8 && !$isSelCity);
                            if ($isExtra) $extraCityCount++;
                        ?>
                        <label class="filter-radio bo-city-item <?= $isSelCity ? 'filter-radio--active' : '' ?>"
                               for="filterCity_<?= $tid ?>"
                               data-city-name="<?= e(mb_strtolower((string)$tinh['Ten_Tinh_Thanh'], 'UTF-8')) ?>"
                               <?= $isExtra ? 'data-city-extra="1" hidden' : '' ?>>
                            <input type="radio" id="filterCity_<?= $tid ?>" name="tinh_thanh_id" value="<?= $tid ?>" <?= $isSelCity ? 'checked' : '' ?>>
                            <span><?= e($tinh['Ten_Tinh_Thanh']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($extraCityCount > 0): ?>
                    <button type="button" class="bo-filter-more-btn" id="btnToggleMoreCities" aria-expanded="false" data-extra-count="<?= $extraCityCount ?>">
                        <i class="fa-solid fa-chevron-down fa-xs" aria-hidden="true"></i>
                        <span>Xem thêm <?= $extraCityCount ?> tỉnh/thành</span>
                    </button>
                    <?php endif; ?>
                </div>
            </details>

            <!-- Hạng sao -->
            <details class="tvl-acc" open>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-star" aria-hidden="true" style="color:#F59E0B;margin-right:6px"></i>Hạng sao</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body">
                    <label class="filter-radio <?= $soSaoFilter === 0 ? 'filter-radio--active' : '' ?>" for="filterStar_0">
                        <input type="radio" id="filterStar_0" name="stars" value="0" <?= $soSaoFilter === 0 ? 'checked' : '' ?>>
                        <span>Tất cả hạng sao</span>
                    </label>
                    <?php foreach ([5, 4, 3, 2, 1] as $s): ?>
                    <label class="filter-radio <?= $soSaoFilter === $s ? 'filter-radio--active' : '' ?>" for="filterStar_<?= $s ?>">
                        <input type="radio" id="filterStar_<?= $s ?>" name="stars" value="<?= $s ?>" <?= $soSaoFilter === $s ? 'checked' : '' ?>>
                        <span class="filter-stars">
                            <?php for ($i = 1; $i <= $s; $i++): ?>
                            <i class="fa-solid fa-star star--on" aria-hidden="true"></i>
                            <?php endfor; ?>
                            <em><?= $s ?> sao</em>
                        </span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </details>

            <!-- Điểm đánh giá khách hàng -->
            <details class="tvl-acc" <?= $minRating > 0 ? 'open' : '' ?>>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-award" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Điểm đánh giá khách</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body">
                    <?php
                    $ratingFilters = [
                        '0' => 'Tất cả đánh giá',
                        '9' => 'Từ 9.0+ (Xuất sắc)',
                        '8' => 'Từ 8.0+ (Rất tốt)',
                        '7' => 'Từ 7.0+ (Tốt)',
                    ];
                    foreach ($ratingFilters as $rKey => $rLabel):
                        $rFloat = (float)$rKey;
                        $rAct = (abs($minRating - $rFloat) < 0.01);
                    ?>
                    <label class="filter-radio <?= $rAct ? 'filter-radio--active' : '' ?>" for="filterRating_<?= $rKey ?>">
                        <input type="radio" id="filterRating_<?= $rKey ?>" name="min_rating" value="<?= $rKey ?>" <?= $rAct ? 'checked' : '' ?>>
                        <span><?= e($rLabel) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </details>

            <!-- Loại giường & Phòng gia đình (BC176: 4 chính + 4 nâng cao thu gọn + Bắt buộc/Ưu tiên) -->
            <?php
            $bedCatalog = boGetBedFilterCatalog();
            $primaryBeds  = array_filter($bedCatalog, static fn($b) => $b['placement'] === 'primary');
            $advancedBeds = array_filter($bedCatalog, static fn($b) => $b['placement'] === 'advanced');
            $hasAdvancedBedChecked = !empty(array_intersect($bedTypes, array_keys($advancedBeds)));
            ?>
            <details class="tvl-acc" open>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-bed" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Loại giường &amp; Gia đình</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body">
                    <div class="bo-bed-filter-list">
                        <?php foreach ($primaryBeds as $bTok => $bMeta):
                            $bChecked = in_array($bTok, $bedTypes, true);
                        ?>
                        <label class="bo-bed-check <?= $bChecked ? 'bo-bed-check--active' : '' ?>" for="filterBed_<?= e($bTok) ?>">
                            <input type="checkbox" id="filterBed_<?= e($bTok) ?>" name="bed_types[]" value="<?= e($bTok) ?>"
                                   <?= $bChecked ? 'checked' : '' ?>
                                   data-toggle-parent-sel=".bo-bed-check"
                                   data-toggle-parent-class="bo-bed-check--active">
                            <i class="<?= e($bMeta['icon']) ?>" aria-hidden="true"></i>
                            <span><?= e($bMeta['label_vi']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <details class="bo-bed-adv" <?= $hasAdvancedBedChecked ? 'open' : '' ?>>
                        <summary>
                            <span>Tùy chọn giường &amp; phòng nâng cao</span>
                            <i class="fa-solid fa-chevron-down fa-xs bo-bed-adv-chev" aria-hidden="true"></i>
                        </summary>
                        <div class="bo-bed-adv__body">
                            <?php foreach ($advancedBeds as $bTok => $bMeta):
                                $bChecked = in_array($bTok, $bedTypes, true);
                            ?>
                            <label class="bo-bed-check <?= $bChecked ? 'bo-bed-check--active' : '' ?>" for="filterBed_<?= e($bTok) ?>">
                                <input type="checkbox" id="filterBed_<?= e($bTok) ?>" name="bed_types[]" value="<?= e($bTok) ?>"
                                       <?= $bChecked ? 'checked' : '' ?>
                                       data-toggle-parent-sel=".bo-bed-check"
                                       data-toggle-parent-class="bo-bed-check--active">
                                <i class="<?= e($bMeta['icon']) ?>" aria-hidden="true"></i>
                                <span><?= e($bMeta['label_vi']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <div class="bo-bed-mode-box">
                        <div class="bo-bed-mode-label">Chế độ lọc giường:</div>
                        <div class="bo-bed-mode-pills" role="radiogroup" aria-label="Chế độ lọc giường">
                            <label class="bo-bed-mode-pill" for="filterBedModeReq">
                                <input type="radio" id="filterBedModeReq" name="bed_mode" value="required" <?= $bedMode !== 'preferred' ? 'checked' : '' ?>>
                                <span>Bắt buộc</span>
                            </label>
                            <label class="bo-bed-mode-pill" for="filterBedModePref">
                                <input type="radio" id="filterBedModePref" name="bed_mode" value="preferred" <?= $bedMode === 'preferred' ? 'checked' : '' ?>>
                                <span>Ưu tiên</span>
                            </label>
                        </div>
                    </div>
                </div>
            </details>

            <!-- Sức chứa & Số phòng -->
            <details class="tvl-acc" open>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-user-group" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Sức chứa &amp; Số phòng</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body">
                    <div class="filter-cap-grid">
                        <div class="filter-cap-field">
                            <label for="filterGuests" style="display:block;font-size:12px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Người lớn</label>
                            <input type="number" id="filterGuests" name="adults" class="bo-input" value="<?= (int)$guests ?>" min="1" max="50">
                        </div>
                        <div class="filter-cap-field">
                            <label for="filterChildren" style="display:block;font-size:12px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Trẻ em</label>
                            <input type="number" id="filterChildren" name="children" class="bo-input" value="<?= (int)$children ?>" min="0" max="20">
                        </div>
                    </div>
                    <div class="filter-cap-grid" style="margin-top:8px">
                        <div class="filter-cap-field">
                            <label for="filterRoomMode" style="display:block;font-size:12px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Chọn phòng</label>
                            <select id="filterRoomMode" name="room_mode" class="bo-input" style="width:100%;min-height:38px;padding:6px 8px;border:1.5px solid var(--bo-border-strong,#CBD5E1);border-radius:6px;font-size:12.5px;background:#fff">
                                <option value="auto" <?= $demand['room_mode'] === 'auto' ? 'selected' : '' ?>>Tự đề xuất</option>
                                <option value="manual" <?= $demand['room_mode'] === 'manual' ? 'selected' : '' ?>>Tự chọn</option>
                            </select>
                        </div>
                        <div class="filter-cap-field">
                            <label for="filterRooms" style="display:block;font-size:12px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Số phòng</label>
                            <input type="number" id="filterRooms" name="rooms" class="bo-input" value="<?= $rooms !== null ? (int)$rooms : '' ?>" placeholder="Tự động" min="1" max="20" <?= $demand['room_mode'] === 'auto' ? 'disabled' : '' ?>>
                        </div>
                    </div>
                </div>
            </details>

            <!-- Tiện nghi -->
            <details class="tvl-acc" <?= !empty($selectedAmenityIds) ? 'open' : '' ?>>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-circle-check" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Tiện nghi nổi bật</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                </summary>
                <div class="tvl-acc__body filter-amenity-grid">
                    <?php foreach ($danhSachTienNghi as $tn):
                        $tnId      = (int)$tn['Ma_Tien_Nghi'];
                        $isChecked = in_array($tnId, $selectedAmenityIds, true);
                        $iconClass = getFilterAmenityIcon($tn['Icon'] ?? '', $tn['Ten_Tien_Nghi'] ?? '');
                    ?>
                    <label class="filter-amenity-chip <?= $isChecked ? 'filter-amenity-chip--active' : '' ?>" for="filterAm_<?= $tnId ?>">
                        <input type="checkbox" id="filterAm_<?= $tnId ?>" name="amenities[]" value="<?= $tnId ?>"
                               <?= $isChecked ? 'checked' : '' ?>
                               data-toggle-parent-sel=".filter-amenity-chip"
                               data-toggle-parent-class="filter-amenity-chip--active">
                        <i class="<?= e($iconClass) ?>" aria-hidden="true"></i>
                        <span><?= e($tn['Ten_Tien_Nghi']) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </details>

            <div class="tvl-filter-sticky-foot">
                <button type="submit" class="btn btn-primary w-100 filter-apply-btn">
                    <i class="fa-solid fa-filter" aria-hidden="true"></i> Áp dụng bộ lọc
                </button>
            </div>
        </form>
    </aside>

    <!-- ── KẾT QUẢ ─────────────────────────────────────────────────────────── -->
    <main class="hotel-results" id="mainContent">
        <div class="mobile-filter-bar">
            <button type="button" class="btn-filter-drawer" id="btnOpenFilterDrawer">
                <i class="fa-solid fa-sliders" aria-hidden="true" style="color:var(--bo-primary,#0064D2)"></i> Bộ lọc<?= !empty($activeChips) ? ' (' . count($activeChips) . ')' : '' ?>
            </button>
            <a href="<?= e($resetUrl) ?>" style="font-size:13px;font-weight:700;color:var(--bo-primary,#0064D2);text-decoration:none">Xóa lọc</a>
        </div>

        <!-- Traveloka-style compact 1-row results header -->
        <div class="results-topbar" style="background:transparent;border:0;box-shadow:none;padding:2px 0 12px;display:flex;flex-direction:row;flex-wrap:nowrap;align-items:center;justify-content:space-between;gap:12px">
            <div class="results-heading" style="width:auto;flex:1 1 auto;min-width:0;margin:0;padding:0;border:0">
                <h1 style="font-size:18px;font-weight:800;color:#0f172a;margin:0;line-height:1.25">
                    <?php if ($keyword !== ''): ?>
                        <?= e($keyword) ?>
                    <?php elseif ($selectedTinhName !== ''): ?>
                        <?= e($selectedTinhName) ?>
                    <?php else: ?>
                        <?= e($catLabel) ?>
                    <?php endif; ?>
                </h1>
                <p style="margin:3px 0 0;font-size:13px;color:#475569;font-weight:600"><?= (int)$tongKetQua ?> nơi lưu trú được tìm thấy</p>
            </div>

            <div class="results-sort" style="border:0;padding:0;margin:0;width:auto;flex:0 0 auto">
                <div class="bo-topbar-row2-controls" style="margin:0;display:flex;align-items:center;gap:8px">
                    <div class="tvl-sort-group" style="display:inline-flex;align-items:center;gap:6px;background:#e6f4ff;border:1px solid #bae6fd;border-radius:999px;padding:6px 14px">
                        <label for="sortSelect" class="tvl-sort-label" style="margin:0;font-size:13px;font-weight:700;color:#0369a1;white-space:nowrap">Xếp theo:</label>
                        <select id="sortSelect" data-nav-select="1" class="sort-select" style="border:0;background:transparent;font-size:13px;font-weight:700;color:#0369a1;padding:0 4px 0 0;cursor:pointer;outline:none;height:auto;box-shadow:none">
                            <?php foreach ($sortOptions as $val => $lbl):
                                $getSort = $_GET;
                                unset($getSort['dest_lat'], $getSort['dest_lng'], $getSort['dest_place'], $getSort['dest_source'], $getSort['page']);
                                $getSort = appendDestinationParamsToArray($getSort, $destState);
                                $getSort['sort'] = $val;
                                $url = BASE_URL . 'tim-kiem.php?' . http_build_query($getSort);
                            ?>
                            <option value="<?= e($url) ?>" <?= $sortBy === $val ? 'selected' : '' ?>>
                                <?= e($lbl) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="button" class="btn-map-results" id="btnOpenResultsMap" aria-controls="tvlMapPane" aria-expanded="false" style="display:none">
                        <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i> Xem bản đồ
                    </button>
                </div>
            </div>
        </div>

        <?php if (function_exists('boRenderTripContextSummaryBar')) {
            echo boRenderTripContextSummaryBar([
                'context'       => $tripCtx,
                'base_url'      => BASE_URL . 'tim-kiem.php',
                'preserve_keys' => ['keyword', 'tinh_thanh_id', 'loai_hinh', 'tab_ctx'],
                'edit_url'      => '#filterSidebar',
            ]);
        } ?>

        <?php if (!empty($demand['errors']) || !empty($demand['warnings'])): ?>
        <div style="margin-bottom:14px;display:flex;flex-direction:column;gap:8px">
            <?php if (!empty($demand['errors'])): ?>
            <div class="alert alert-danger" style="padding:10px 14px;border-radius:10px;background:var(--bo-danger-bg,#FEF2F2);border:1px solid var(--bo-danger-border,#FECACA);color:var(--bo-danger,#B91C1C);font-size:13px">
                <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> <?= e(implode(' ', $demand['errors'])) ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($demand['warnings'])): ?>
            <div class="alert alert-warning" style="padding:10px 14px;border-radius:10px;background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);color:var(--bo-warning,#B45309);font-size:13px">
                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <?= e(implode(' ', $demand['warnings'])) ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($resolvedLandmark !== null): ?>
        <div class="bo-landmark-banner" id="boLandmarkBanner" data-landmark-slug="<?= e((string)$resolvedLandmark['Slug']) ?>">
            <div class="bo-landmark-banner__main">
                <span class="bo-landmark-banner__icon"><i class="fa-solid fa-landmark" aria-hidden="true"></i></span>
                <div>
                    <div style="font-weight:800;color:#0F172A">
                        Địa danh: <?= e((string)$resolvedLandmark['Ten_Dia_Danh']) ?>
                        <span style="font-weight:600;color:#B45309">· <?= e((string)($resolvedLandmark['Khu_Vuc_Du_Lich'] ?: $resolvedLandmark['Ten_Tinh_Thanh'])) ?></span>
                    </div>
                    <div class="bo-landmark-banner__note" title="Khoảng cách đường chim bay (Haversine) — không phải quãng đường đường bộ">
                        Khoảng cách đường chim bay — không phải quãng đường đường bộ. Chỉ lọc các cơ sở có tọa độ xác minh trên bản đồ.
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($destState['has_destination']) && !empty($destState['valid'])): ?>
        <div class="bo-radius-bar" id="boRadiusBar" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:8px;padding:6px 12px;background:var(--bo-surface,#FFFFFF);border:1px solid var(--bo-border,#E2E8F0);border-radius:10px;font-size:12px">
            <span style="font-weight:700;color:var(--bo-text,#0F172A)" title="Khoảng cách đường chim bay (Haversine) — không phải quãng đường đường bộ"><i class="fa-solid fa-bullseye" aria-hidden="true" style="color:var(--bo-primary,#0194F3)"></i> Bán kính:</span>
            <?php
            $radiusChoices = [2 => '2 km', 5 => '5 km', 10 => '10 km', 20 => '20 km', 50 => '50 km', 'all' => 'Toàn quốc'];
            if ($landmarkDefaultRadius !== null && !isset($radiusChoices[(int)$landmarkDefaultRadius]) && !in_array($landmarkDefaultRadius, [2.0, 5.0, 10.0, 20.0, 50.0], true)) {
                $rKeyCustom = rtrim(rtrim(number_format($landmarkDefaultRadius, 1, '.', ''), '0'), '.');
                $radiusChoices = [$rKeyCustom => $rKeyCustom . ' km'] + $radiusChoices;
            }
            foreach ($radiusChoices as $rVal => $rLbl):
                $isAct = ($rVal === 'all' && $activeRadiusKm === null) || ($rVal !== 'all' && $activeRadiusKm !== null && abs((float)$activeRadiusKm - (float)$rVal) < 0.05);
                $rParams = $_GET;
                unset($rParams['page']);
                $rParams['radius'] = $rVal;
                $rParams['sort'] = 'khoang_cach';
                $rHref = BASE_URL . 'tim-kiem.php?' . http_build_query($rParams);
            ?>
            <a href="<?= e($rHref) ?>" style="padding:4px 11px;border-radius:999px;text-decoration:none;font-weight:700;border:1.5px solid <?= $isAct ? 'var(--bo-primary,#0064D2)' : 'var(--bo-border-strong,#CBD5E1)' ?>;background:<?= $isAct ? 'var(--bo-primary,#0064D2)' : '#fff' ?>;color:<?= $isAct ? '#fff' : 'var(--bo-text-secondary,#475569)' ?>"><?= e($rLbl) ?></a>
            <?php endforeach; ?>
            <?php if ($activeRadiusKm !== null && $excludedEstimatedInRadius > 0): ?>
            <span style="font-size:12px;color:var(--bo-warning,#B45309);background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);padding:3px 9px;border-radius:999px" data-excluded-estimated-radius="<?= (int)$excludedEstimatedInRadius ?>">
                <i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> Chỉ hiện vị trí chính xác
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Danh sách kết quả (0 duplicate estimated-coord badge injection — hotel-card.php đã render duy nhất 1 lần!) -->
        <?php if (!empty($ketQua)): ?>
        <div class="tvl-split-wrap" id="tvlSplitWrap">
            <div class="hotel-list">
                <?php foreach ($ketQuaTrang as $ks):
                    include __DIR__ . '/includes/hotel-card.php';
                endforeach; ?>
            </div>
            <div class="tvl-map-pane" id="tvlMapPane" aria-label="Bản đồ <?= e($catNoun) ?>">
                <div class="tvl-map-top-bar">
                    <span class="tvl-map-count-pill" id="tvlMapCountPill">Đang tải bản đồ...</span>
                    <button type="button" class="tvl-map-close-btn" id="btnCloseListingMap">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i> Đóng bản đồ
                    </button>
                </div>
                <div class="tvl-map-canvas" id="tvlListingMapCanvas"></div>
            </div>
        </div>

        <?php if ($searchTotalPages > 1):
            $buildPageUrl = static function (int $p): string {
                $pgParams = $_GET;
                $pgParams['page'] = $p;
                return BASE_URL . 'tim-kiem.php?' . http_build_query($pgParams);
            };
            $pageWindow = [];
            for ($pIdx = 1; $pIdx <= $searchTotalPages; $pIdx++) {
                if ($pIdx === 1 || $pIdx === $searchTotalPages || abs($pIdx - $searchPageNum) <= 2) {
                    $pageWindow[] = $pIdx;
                }
            }
        ?>
        <nav class="bo-pagination" aria-label="Phân trang kết quả tìm kiếm">
            <span class="bo-pagination__info">Trang <?= $searchPageNum ?> / <?= $searchTotalPages ?> (<?= $tongKetQua ?> <?= e($catNoun) ?>)</span>
            <div class="bo-pagination__links">
                <a href="<?= $searchPageNum > 1 ? e($buildPageUrl($searchPageNum - 1)) : '#' ?>"
                   class="bo-pagination__btn <?= $searchPageNum <= 1 ? 'is-disabled' : '' ?>"
                   aria-disabled="<?= $searchPageNum <= 1 ? 'true' : 'false' ?>">
                    <i class="fa-solid fa-chevron-left fa-xs" aria-hidden="true" style="margin-right:4px"></i> Trước
                </a>
                <?php
                $prevP = 0;
                foreach ($pageWindow as $pNum):
                    if ($prevP > 0 && ($pNum - $prevP) > 1):
                ?>
                <span class="bo-pagination__dots">…</span>
                <?php endif; ?>
                <a href="<?= e($buildPageUrl($pNum)) ?>"
                   class="bo-pagination__btn <?= $pNum === $searchPageNum ? 'is-active' : '' ?>"
                   <?= $pNum === $searchPageNum ? 'aria-current="page"' : '' ?>><?= $pNum ?></a>
                <?php
                    $prevP = $pNum;
                endforeach;
                ?>
                <a href="<?= $searchPageNum < $searchTotalPages ? e($buildPageUrl($searchPageNum + 1)) : '#' ?>"
                   class="bo-pagination__btn <?= $searchPageNum >= $searchTotalPages ? 'is-disabled' : '' ?>"
                   aria-disabled="<?= $searchPageNum >= $searchTotalPages ? 'true' : 'false' ?>">
                    Sau <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true" style="margin-left:4px"></i>
                </a>
            </div>
        </nav>
        <?php endif; ?>

        <?php else:
            $autoSwitchParams = array_merge($_GET, ['room_mode' => 'auto']);
            unset($autoSwitchParams['rooms']);
            $suggestedRooms = max(2, (int)ceil($demand['total_guests'] / 4));
            $splitRoomParams = array_merge($_GET, ['room_mode' => 'manual', 'rooms' => $suggestedRooms]);
        ?>
        <div class="no-results bo-empty-state" style="text-align:left;padding:28px;background:var(--bo-surface,#FFFFFF);border-radius:12px;border:1px solid var(--bo-border,#E2E8F0)">
            <div style="display:flex;align-items:flex-start;gap:14px;flex-wrap:wrap">
                <div class="no-results__icon" style="margin:0;color:var(--bo-text-muted,#94A3B8)"><i class="fa-solid fa-building-circle-xmark" aria-hidden="true"></i></div>
                <div style="flex:1;min-width:260px">
                    <h2 style="margin:0 0 6px;font-size:18px;font-weight:800;color:var(--bo-text,#0F172A)">Không tìm thấy <?= e($catNoun) ?> đáp ứng "<?= e($demand['summary_label']) ?>"</h2>
                    <?php if (!empty($excludedGroupD)): ?>
                    <p style="margin:0 0 12px;color:var(--bo-text-secondary,#475569);font-size:14px">
                        Có <strong><?= count($excludedGroupD) ?></strong> <?= e($catNoun) ?> tại khu vực này nhưng không có hạng phòng đơn lẻ nào đủ sức chứa <?= (int)$demand['total_guests'] ?> khách trong <?= (int)($demand['rooms'] ?? 1) ?> phòng.
                    </p>
                    <?php else: ?>
                    <p style="margin:0 0 12px;color:var(--bo-text-secondary,#475569);font-size:14px">Không có <?= e($catNoun) ?> nào khớp toàn bộ tiêu chí địa điểm, ngày lưu trú hoặc bộ lọc hiện tại.</p>
                    <?php endif; ?>
                    <div style="display:flex;gap:8px;flex-wrap:wrap">
                        <?php if ($activeRadiusKm !== null && !empty($destState['has_destination'])):
                            $nextRad = match((int)$activeRadiusKm) { 5 => 10, 10 => 20, 20 => 50, default => 'all' };
                            $nextLbl = $nextRad === 'all' ? 'Toàn quốc' : ($nextRad . ' km');
                            $expandRadParams = array_merge($_GET, ['radius' => $nextRad]);
                        ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($expandRadParams)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-expand" aria-hidden="true"></i> Mở rộng tìm kiếm (<?= e($nextLbl) ?>)
                        </a>
                        <?php endif; ?>
                        <?php if ($demand['room_mode'] === 'manual' && !empty($excludedGroupD)): ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($autoSwitchParams)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Chuyển sang Tự đề xuất phòng
                        </a>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($splitRoomParams)) ?>" class="bo-btn bo-btn--secondary">
                            Thử đổi sang <?= $suggestedRooms ?> phòng
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($bedTypes) && $bedMode === 'required'):
                            $relaxBedPrefTK = array_merge($_GET, ['bed_mode' => 'preferred', 'page' => 1]);
                            $clearBedTK = array_merge($_GET, ['page' => 1]);
                            unset($clearBedTK['bed_types'], $clearBedTK['bed_type'], $clearBedTK['bed_mode']);
                        ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($relaxBedPrefTK)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-bed" aria-hidden="true"></i> Chuyển giường sang Ưu tiên
                        </a>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($clearBedTK)) ?>" class="bo-btn bo-btn--secondary">
                            Nới lỏng bộ lọc giường
                        </a>
                        <?php endif; ?>
                        <?php if ($demand['is_group_request']): ?>
                        <a href="<?= e(BASE_URL . 'lien-he.php') ?>" class="bo-btn bo-btn--cta">
                            <i class="fa-solid fa-people-group" aria-hidden="true"></i> Gửi yêu cầu đặt phòng đoàn (<?= (int)$demand['total_guests'] ?> khách)
                        </a>
                        <?php endif; ?>
                        <?php if ($maxPrice > 0):
                            $raisedMaxP = (int)(ceil(($maxPrice * 1.25) / 100000) * 100000);
                            $relaxBudgetParams = array_merge($_GET, ['max_price' => $raisedMaxP, 'page' => 1]);
                            $clearPriceParams  = array_merge($_GET, ['page' => 1]);
                            unset($clearPriceParams['max_price'], $clearPriceParams['min_price']);
                        ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($relaxBudgetParams)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-wallet" aria-hidden="true"></i> Nâng trần giá lên <?= number_format($raisedMaxP, 0, ',', '.') ?> ₫
                        </a>
                        <?php if ($budgetScope === 'total_stay'):
                            $switchScopeParams = array_merge($_GET, ['budget_scope' => 'per_night_total', 'page' => 1]);
                        ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($switchScopeParams)) ?>" class="bo-btn bo-btn--secondary">
                            Tính trần giá theo mỗi đêm
                        </a>
                        <?php endif; ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($clearPriceParams)) ?>" class="bo-btn bo-btn--secondary">
                            Bỏ giới hạn ngân sách
                        </a>
                        <?php endif; ?>
                        <?php if ($datNgayOnly):
                            $relaxBookableParams = array_merge($_GET, ['page' => 1]);
                            unset($relaxBookableParams['dat_ngay'], $relaxBookableParams['co_the_dat']);
                        ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($relaxBookableParams)) ?>" class="bo-btn bo-btn--secondary">
                            <i class="fa-solid fa-list-check" aria-hidden="true"></i> Xem thêm nơi nhận yêu cầu tư vấn
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($aiRelaxationSuggestions)):
                            foreach (array_slice($aiRelaxationSuggestions, 0, 2) as $relSug):
                                $relLbl = trim((string)($relSug['label_vi'] ?? $relSug['label'] ?? ''));
                                $relAdj = is_array($relSug['adjust_params'] ?? null) ? $relSug['adjust_params'] : [];
                                if ($relLbl === '' || empty($relAdj) || !function_exists('boBuildAiRelaxationUrl')) continue;
                                $relHref = boBuildAiRelaxationUrl(BASE_URL . 'tim-kiem.php', $_GET, $relAdj);
                        ?>
                        <a href="<?= e($relHref) ?>" class="bo-btn bo-btn--secondary">
                            <i class="fa-solid fa-sliders" aria-hidden="true"></i> <?= e($relLbl) ?>
                        </a>
                        <?php endforeach; endif; ?>
                        <a href="<?= e($emptyResetUrl) ?>" class="bo-btn bo-btn--secondary">
                            <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Xóa bộ lọc
                        </a>
                        <?php if (!$isAllCategories): ?>
                        <a href="<?= BASE_URL ?>tim-kiem.php" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-compass" aria-hidden="true"></i> Xem tất cả loại chỗ nghỉ
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if (!empty($searchSameTypeAlternatives)): ?>
            <div id="boSearchAlternativesBox" style="margin-top:18px;padding-top:16px;border-top:1px dashed var(--bo-border-strong,#CBD5E1)">
                <div style="font-size:14px;font-weight:800;color:var(--bo-text,#0F172A);margin-bottom:10px;display:flex;align-items:center;gap:7px">
                    <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true" style="color:var(--bo-primary,#0064D2)"></i>
                    <span>Gợi ý <?= e($catNoun) ?> còn phòng trống (<?= e(boFormatVnDate($checkin)) ?> – <?= e(boFormatVnDate($checkout)) ?>)</span>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px">
                    <?php foreach ($searchSameTypeAlternatives as $sahItem): ?>
                    <a href="<?= e($sahItem['url']) ?>" class="bo-alt-card">
                        <div class="bo-alt-card__img"><img src="<?= e($sahItem['image']) ?>" alt="<?= e($sahItem['name']) ?>" loading="lazy" decoding="async" width="120" height="90"></div>
                        <div style="min-width:0">
                            <div style="font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($sahItem['name']) ?></div>
                            <div style="font-size:11.5px;color:var(--bo-text-secondary,#475569)"><?= e($sahItem['type']) ?> · <?= e($sahItem['city']) ?> · Còn <?= (int)$sahItem['min_avail'] ?> phòng</div>
                            <div style="font-size:12.5px;font-weight:800;color:var(--bo-cta-text,#C2410C);font-variant-numeric:tabular-nums">Từ <?= formatPrice($sahItem['min_price']) ?>/đêm</div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!$isAllCategories && !empty($searchOtherTypeAlternatives)): ?>
            <details class="bo-alt-other-types" id="boOtherCategoryAlternatives">
                <summary>
                    <i class="fa-solid fa-layer-group" aria-hidden="true"></i>
                    <span>Gợi ý loại chỗ nghỉ khác (nhấn để xem <?= count($searchOtherTypeAlternatives) ?> cơ sở còn phòng)</span>
                </summary>
                <p style="margin:8px 0 10px;font-size:12.5px;color:var(--bo-text-muted,#64748B)">
                    Các cơ sở bên dưới thuộc loại hình khác với bộ lọc <strong><?= e($loaiHinh) ?></strong> đang chọn.
                </p>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px">
                    <?php foreach ($searchOtherTypeAlternatives as $othItem): ?>
                    <a href="<?= e($othItem['url']) ?>" class="bo-alt-card">
                        <div class="bo-alt-card__img"><img src="<?= e($othItem['image']) ?>" alt="<?= e($othItem['name']) ?>" loading="lazy" decoding="async" width="120" height="90"></div>
                        <div style="min-width:0">
                            <div style="font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($othItem['name']) ?></div>
                            <div style="font-size:11.5px;color:var(--bo-text-secondary,#475569)"><strong><?= e($othItem['type']) ?></strong> · <?= e($othItem['city']) ?> · Còn <?= (int)$othItem['min_avail'] ?> phòng</div>
                            <div style="font-size:12.5px;font-weight:800;color:var(--bo-cta-text,#C2410C);font-variant-numeric:tabular-nums">Từ <?= formatPrice($othItem['min_price']) ?>/đêm</div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </main><!-- /.hotel-results -->
</div><!-- /.hotel-list-layout -->
</div><!-- /.container -->
</section><!-- /.hotel-list-section -->

<?php
$mapHotelsPayload = [];
$boMapImageRoles = (!empty($ketQua) && function_exists('boGetImageRolesBatch'))
    ? boGetImageRolesBatch($db, array_column($ketQua, 'Anh_Chinh'))
    : [];
foreach ($ketQua as $mk) {
    $mLat = (float)($mk['Vi_Do'] ?? 0);
    $mLng = (float)($mk['Kinh_Do'] ?? 0);
    if ($mLat < 8.0 || $mLat > 24.0 || $mLng < 102.0 || $mLng > 110.0) continue;
    $mParams = appendDestinationParamsToArray($demand['url_params'], $destState);
    $mParams['id'] = (int)$mk['Ma_Khach_San'];
    if (!$isAllCategories && $loaiHinh !== '') {
        $mParams['loai_hinh'] = $loaiHinh;
    }
    $mPrice = (float)($mk['Gia_Thap_Nhat'] ?? 0);
    $mPriceVerified = (($mk['Trang_Thai'] ?? '') === 'active') && $mPrice > 0;
    $mCoordsEstimated = ((int)($mk['Toa_Do_Uoc_Luong'] ?? 0) === 1);
    $mDistText = (!$mCoordsEstimated && ($mk['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && !empty($mk['Nhan_Khoang_Cach']))
        ? ('Cách điểm đến ' . (string)$mk['Nhan_Khoang_Cach'] . ' (đường chim bay — không phải quãng đường đường bộ)')
        : '';
    $mImgRoleNote = function_exists('boLookupImageRoleNote')
        ? boLookupImageRoleNote($mk['Anh_Chinh'] ?? null, $boMapImageRoles)
        : '';
    $mRatingSum = is_array($mk['_rating_summary'] ?? null) ? $mk['_rating_summary'] : null;
    $mHasRev    = !empty($mRatingSum['has_reviews']);
    $mapHotelsPayload[] = [
        'id'              => (int)$mk['Ma_Khach_San'],
        'name'            => (string)$mk['Ten_Khach_San'],
        'propertyType'    => (string)($mk['Loai_Hinh'] ?? 'Khách sạn'),
        'stars'           => (int)($mk['So_Sao'] ?? 0),
        'rating'          => $mHasRev ? (float)($mRatingSum['normalized_score_10'] ?? 0) : 0,
        'reviewCount'     => $mHasRev ? (int)($mRatingSum['total_count'] ?? 0) : 0,
        'address'         => boTruncateWords((string)($mk['Dia_Chi'] ?? ''), 78),
        'city'            => (string)($mk['Ten_Tinh_Thanh'] ?? ''),
        'lat'             => $mLat,
        'lng'             => $mLng,
        'coordsEstimated' => $mCoordsEstimated,
        'coordPrecision'  => (string)($mk['Muc_Do_Chinh_Xac_Toa_Do'] ?? 'chua_xac_minh'),
        'price'           => $mPriceVerified ? $mPrice : 0,
        'priceText'       => $mPriceVerified ? formatPrice($mPrice) : 'Liên hệ để biết giá',
        'priceVerified'   => $mPriceVerified,
        'distanceText'    => $mDistText,
        'image'           => imageUrlKhachSan($mk['Anh_Chinh'] ?? null, $mk['Ten_Khach_San'] ?? '', $mk['Ten_Tinh_Thanh'] ?? '', $mk['Loai_Hinh'] ?? ''),
        'imageRoleNote'   => $mImgRoleNote,
        'url'             => BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($mParams) . '#rooms',
    ];
}
?>
<script src="<?= asset('assets/vendor/maplibre/maplibre-gl.js') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.js') ?>"></script>
<script src="<?= asset('assets/js/bookingone-map.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/bookingone-map.js') ?>"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    var sb = document.getElementById('filterSidebar');
    var bd = document.getElementById('filterDrawerBackdrop');
    var op = document.getElementById('btnOpenFilterDrawer');
    var cl = document.getElementById('btnCloseFilterDrawer');
    function toggleDrawer(show){
        if (!sb || !bd) return;
        sb.classList.toggle('is-open', show);
        bd.classList.toggle('is-open', show);
        document.body.style.overflow = show ? 'hidden' : '';
    }
    if (op) op.addEventListener('click', function(){ toggleDrawer(true); });
    if (cl) cl.addEventListener('click', function(){ toggleDrawer(false); });
    if (bd) bd.addEventListener('click', function(){ toggleDrawer(false); });
    document.addEventListener('keydown', function(ev){
        if (ev.key === 'Escape' && sb && sb.classList.contains('is-open')) toggleDrawer(false);
    });

    // Flat city list search & expand (0 nested scrollbars)
    var citySearch = document.getElementById('cityFilterSearch');
    var cityList   = document.getElementById('boCityFilterList');
    var moreBtn    = document.getElementById('btnToggleMoreCities');
    var citiesExpanded = false;
    function applyCityVisibility() {
        if (!cityList) return;
        var q = citySearch ? citySearch.value.trim().toLowerCase() : '';
        cityList.querySelectorAll('.bo-city-item').forEach(function(item){
            var name = (item.getAttribute('data-city-name') || '').toLowerCase();
            var isExtra = item.getAttribute('data-city-extra') === '1';
            if (q !== '') {
                item.hidden = (name.indexOf(q) === -1);
            } else {
                item.hidden = isExtra && !citiesExpanded;
            }
        });
        if (moreBtn) {
            moreBtn.hidden = (q !== '');
        }
    }
    if (citySearch) citySearch.addEventListener('input', applyCityVisibility);
    if (moreBtn) {
        moreBtn.addEventListener('click', function(){
            citiesExpanded = !citiesExpanded;
            moreBtn.setAttribute('aria-expanded', citiesExpanded ? 'true' : 'false');
            var extraCnt = moreBtn.getAttribute('data-extra-count') || '';
            moreBtn.innerHTML = citiesExpanded
                ? '<i class="fa-solid fa-chevron-up fa-xs" aria-hidden="true"></i> <span>Thu gọn danh sách</span>'
                : '<i class="fa-solid fa-chevron-down fa-xs" aria-hidden="true"></i> <span>Xem thêm ' + extraCnt + ' tỉnh/thành</span>';
            applyCityVisibility();
        });
    }

    var fRoomMode = document.getElementById('filterRoomMode');
    var fRoomsInp = document.getElementById('filterRooms');
    if (fRoomMode && fRoomsInp) {
        fRoomMode.addEventListener('change', function(){
            var isAuto = (fRoomMode.value === 'auto');
            fRoomsInp.disabled = isAuto;
            if (isAuto) {
                fRoomsInp.value = '';
            } else if (!fRoomsInp.value) {
                fRoomsInp.value = '1';
            }
        });
    }

    if (window.BookingOneMap) {
        window.BookingOneMap.initListingMap({
            hotels: <?= json_encode($mapHotelsPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>,
            categoryLabel: <?= json_encode($catNoun, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
            openOnLoad: <?= !empty($_GET['open_map']) ? 'true' : 'false' ?>,
            userLocation: <?= (!empty($destState['has_destination']) && !empty($destState['valid'])) ? json_encode([
                'lat'        => (float)$destState['dest_lat'],
                'lng'        => (float)$destState['dest_lng'],
                'label'      => (string)($destState['dest_place'] ?: 'Vị trí của tôi'),
                'isLandmark' => ($resolvedLandmark !== null || ($destState['dest_source'] ?? '') === 'db_landmark'),
                'city'       => $resolvedLandmark ? (string)($resolvedLandmark['Khu_Vuc_Du_Lich'] ?: $resolvedLandmark['Ten_Tinh_Thanh']) : '',
                'radiusKm'   => $activeRadiusKm,
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) : 'null' ?>
        });
    }
})();
</script>

<?php include 'includes/footer.php'; ?>
