<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
if (isLoggedIn()) {
    enforceForcePasswordChangeIfRequired();
}
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/listing-ui-helpers.php';
require_once __DIR__ . '/includes/rating-functions.php';

$db = (new Database())->getConnection();

// [BC179 Wave 2 + BC180 WP5] Đồng bộ TripContext theo phiên (0 PII, cô lập tab_ctx, 1-click reset ?reset_trip_context=1 / ?new_trip=1)
$activeTabCtx = function_exists('boSanitizeTabCtxKey') ? boSanitizeTabCtxKey(is_scalar($_GET['tab_ctx'] ?? null) ? (string)$_GET['tab_ctx'] : '') : '';
$tripCtx = function_exists('boUpdateTripContextFromRequest') ? boUpdateTripContextFromRequest($_GET) : [];

// ── Nhận tham số GET ─────────────────────────────────────────────────────────
$destState   = resolveCustomerDestination($_GET);
$todayIso    = function_exists('boToday') ? boToday() : date('Y-m-d');
// [BC181 #2] Thứ tự ưu tiên điểm đến chuẩn: q= > keyword= > location=/location_query= > city= > tinh_thanh_id=/city_id=
$keyword     = '';
foreach (['q', 'keyword', 'location', 'location_query'] as $kwKeyKS) {
    if (array_key_exists($kwKeyKS, $_GET) && is_scalar($_GET[$kwKeyKS])) {
        $candKwKS = trim((string)$_GET[$kwKeyKS]);
        if ($candKwKS !== '' && !in_array(mb_strtolower($candKwKS, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc', 'vị trí của tôi', 'vi tri cua toi', 'vị trí hiện tại', 'vi tri hien tai', 'gần vị trí của bạn', 'gan vi tri cua ban', 'vị trí đã ghim trên bản đồ', 'gần tôi', 'gan toi'], true)) {
            $keyword = $candKwKS;
            break;
        }
    }
}
$demand      = parseSearchDemand($_GET);
$checkin     = $demand['checkin'];
$checkout    = $demand['checkout'];
$displayCheckin  = (function_exists('boParseIsoDate') && boParseIsoDate($checkin)) ? $checkin : date('Y-m-d', strtotime('+1 day'));
$displayCheckout = (function_exists('boParseIsoDate') && boParseIsoDate($checkout) && $checkout > $displayCheckin)
    ? $checkout
    : date('Y-m-d', strtotime($displayCheckin . ' +1 day'));
$minCheckoutIso  = date('Y-m-d', strtotime(($displayCheckin >= $todayIso ? $displayCheckin : $todayIso) . ' +1 day'));
$guests      = $demand['adults'];
$children    = $demand['children'];
$rooms       = $demand['rooms']; // NULL khi room_mode=auto (TUYỆT ĐỐI không ép về 1!)
$bedTypes    = $demand['bed_types'] ?? [];
$bedMode     = $demand['bed_mode'] ?? 'required';
$tinhThanhId = (int)($_GET['tinh_thanh_id'] ?? 0);
if ($tinhThanhId <= 0 && isset($_GET['city_id']) && is_numeric($_GET['city_id'])) {
    $tinhThanhId = max(0, (int)$_GET['city_id']);
}
$cityParam   = trim((string)($_GET['city'] ?? ''));
if ($tinhThanhId <= 0 && $cityParam !== '' && !in_array(mb_strtolower($cityParam, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc'], true)) {
    $cityScope = resolveDestinationKeywordScope($db, $cityParam);
    if ((int)($cityScope['matched_tinh_id'] ?? 0) > 0) {
        $tinhThanhId = (int)$cityScope['matched_tinh_id'];
    } elseif ($keyword === '') {
        $keyword = $cityParam;
    }
}
if ($keyword !== '' && empty($_GET['expand_dvhc'])) {
    $kwProvSyncKS = resolveDestinationKeywordScope($db, $keyword);
    if ((int)($kwProvSyncKS['matched_tinh_id'] ?? 0) > 0) {
        $tinhThanhId = (int)$kwProvSyncKS['matched_tinh_id'];
    }
}

// [BC176] Nhận diện 41 địa danh du lịch từ landmark_id / landmark_slug hoặc truy vấn tự nhiên ("Khách sạn gần Đại Nam", ...)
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

// [BC175 OWNER-02] Strict Category Integrity:
// Bare khach-san.php defaults cleanly to 'Khách sạn' (NEVER mixing Resorts/Biệt thự!)
// UNLESS loai_hinh=all is explicitly passed.
$rawLoaiParam    = is_scalar($_GET['loai_hinh'] ?? null) ? trim((string)$_GET['loai_hinh']) : '';
if ($rawLoaiParam === '' && $resolvedLandmark !== null && !empty($resolvedLandmark['inferred_property_type'])) {
    $rawLoaiParam = (string)$resolvedLandmark['inferred_property_type'];
}
$catCtx          = boNormalizePropertyTypeFilter($rawLoaiParam, true);
$loaiHinh        = $catCtx['loai_hinh'];
$isAllCategories = $catCtx['is_all'];
$catLabel        = $catCtx['label'];
$catNoun         = $catCtx['plural_noun'];
$catUrlParam     = $catCtx['url_param'];

// Đồng bộ $_GET['loai_hinh'] để navbar active tab, pagination, sort và chip luôn thống nhất 100%
$_GET['loai_hinh'] = $catUrlParam;

$minPrice    = max(0, (int)($_GET['min_price'] ?? 0));
$maxPrice    = max(0, (int)($_GET['max_price'] ?? 0));
$budgetScope = function_exists('boNormalizeBudgetScope')
    ? boNormalizeBudgetScope(isset($_GET['budget_scope']) ? (string)$_GET['budget_scope'] : (string)($tripCtx['budget_scope'] ?? 'per_night_total'), 'per_night_total')
    : 'per_night_total';
$budgetIncludesTax = array_key_exists('budget_includes_tax', $_GET)
    ? in_array(strtolower(trim((string)$_GET['budget_includes_tax'])), ['1', 'true', 'yes', 'on'], true)
    : !empty($tripCtx['budget_includes_tax']);
$tripType    = array_key_exists('trip_type', $_GET)
    ? (function_exists('boNormalizeTripType') ? boNormalizeTripType((string)$_GET['trip_type']) : trim((string)$_GET['trip_type']))
    : (string)($tripCtx['trip_type'] ?? '');
$rawSoftGetKS = $_GET['soft_preferences'] ?? ($tripCtx['soft_preferences'] ?? []);
$softPreferences = is_array($rawSoftGetKS)
    ? array_values(array_unique(array_filter(array_map('trim', array_map('strval', $rawSoftGetKS)))))
    : array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$rawSoftGetKS)))));
$freeTextIntent = array_key_exists('free_text_intent', $_GET)
    ? (function_exists('boSanitizeFreeTextIntent') ? boSanitizeFreeTextIntent((string)$_GET['free_text_intent']) : trim((string)$_GET['free_text_intent']))
    : (string)($tripCtx['free_text_intent'] ?? '');
$soSaoFilter = max(0, min(5, (int)($_GET['stars'] ?? ($_GET['so_sao'] ?? 0))));
$minRating   = max(0.0, min(10.0, (float)($_GET['min_rating'] ?? 0)));
$datNgayOnly = !empty($_GET['dat_ngay']) || !empty($_GET['co_the_dat']);
$isNearMe    = !empty($_GET['near_me']) || (($destState['dest_source'] ?? '') === 'geolocation');
$hasExplicitSort = isset($_GET['sort']) && trim((string)$_GET['sort']) !== '';
$sortBy      = $hasExplicitSort
    ? trim((string)$_GET['sort'])
    : (($resolvedLandmark !== null || $isNearMe || (!empty($destState['has_destination']) && !empty($destState['valid']))) ? 'khoang_cach' : 'de_xuat');
if (!in_array($sortBy, ['de_xuat', 'khoang_cach', 'gia_tang', 'gia_giam', 'danh_gia', 'sao_giam'], true)) {
    $sortBy = 'de_xuat';
}
$landmarkDefaultRadius = ($resolvedLandmark !== null && (float)($resolvedLandmark['Ban_Kinh_Mac_Dinh_Km'] ?? 0) > 0)
    ? (float)$resolvedLandmark['Ban_Kinh_Mac_Dinh_Km']
    : null;
$activeRadiusKm = resolveRadiusParam($_GET, $isNearMe, $landmarkDefaultRadius);
$page        = max(1, (int)($_GET['page'] ?? 1));
$perPage     = 10;

$hasDateFilter = $demand['date_valid'];
$soDem         = max(1, (int)($demand['nights'] ?? 1));

// ── Dữ liệu sidebar ──────────────────────────────────────────────────────────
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

// Nhận danh sách ID tiện nghi đã chọn (hỗ trợ cả amenities[] và tham số am_* cũ)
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

// ── Build WHERE SQL ──────────────────────────────────────────────────────────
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
        // [BC176] Giữ đầy đủ 296 cơ sở lưu trú công khai (gồm 167 cơ sở reference xác minh chưa có phòng giả) khi duyệt thường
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
// Lọc cứng Loại hình (trừ khi loai_hinh=all được chỉ định tường minh)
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

$sqlSelectBase = "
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
               AND  lp.Trang_Thai   = 'active'), 0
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

// [Perf] Cache toàn bộ danh sách chỗ nghỉ đã tính giá/sức chứa/xếp hạng AI trong 300s (dùng chung mọi trang phân trang page=1..N; tự xóa khi boInvalidateAiCache() chạy)
$ksListCacheKey = json_encode([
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

$ksListCached = function_exists('boPerfCacheGet') ? boPerfCacheGet('ks_list', (string)$ksListCacheKey, 300) : null;
if (is_array($ksListCached) && isset($ksListCached['allRows']) && is_array($ksListCached['allRows'])) {
    $allRows                   = $ksListCached['allRows'];
    $excludedGroupD            = is_array($ksListCached['excludedGroupD'] ?? null) ? $ksListCached['excludedGroupD'] : [];
    $excludedEstimatedInRadius = (int)($ksListCached['excludedEstimatedInRadius'] ?? 0);
} else {

$stmtAll = $db->prepare($sqlSelectBase);
$stmtAll->execute($params);
$allRows = $stmtAll->fetchAll();

// Đánh giá sức chứa, giá phòng thực tế, điểm đánh giá xác thực & khoảng cách thống nhất cho MỌI chế độ sắp xếp (kể cả de_xuat!)
$excludedGroupD = [];
if (!empty($allRows)) {
    $roomsByHotel = bulkFetchHotelRoomTypes($db, array_column($allRows, 'Ma_Khach_San'));
    $ratingSummariesAll = boFetchHotelRatingSummaries($db, array_column($allRows, 'Ma_Khach_San'));
    $matchedRows = [];

    $demand['min_price']           = $minPrice;
    $demand['max_price']           = $maxPrice;
    $demand['budget_scope']        = $budgetScope;
    $demand['budget_includes_tax'] = $budgetIncludesTax;
    $demand['trip_type']           = $tripType;
    $demand['prefer_cheapest']     = ($sortBy === 'gia_tang' || $tripType === 'tiet_kiem' || $maxPrice > 0);

    foreach ($allRows as $ksRow) {
        $hidKey = (int)$ksRow['Ma_Khach_San'];
        if (isset($ratingSummariesAll[$hidKey])) {
            $ksRow['_rating_summary'] = $ratingSummariesAll[$hidKey];
        }
        $eval = evaluateHotelForDemand($db, $ksRow, $roomsByHotel[$hidKey] ?? [], $demand);
        $ksRow['_demand_eval'] = $eval;

        if ($eval['tier'] === 'D') {
            $excludedGroupD[] = $ksRow;
            continue;
        }
        $compareScopePriceKS = isset($eval['display_price_scope']) && (float)$eval['display_price_scope'] > 0
            ? (float)$eval['display_price_scope']
            : (float)($eval['display_price'] ?? 0);
        $compareScopeMinPriceKS = isset($eval['display_price_scope_min']) && (float)$eval['display_price_scope_min'] > 0
            ? (float)$eval['display_price_scope_min']
            : $compareScopePriceKS;
        if ($minPrice > 0 && ($compareScopeMinPriceKS <= 0 || $compareScopeMinPriceKS < $minPrice)) {
            continue;
        }
        if ($maxPrice > 0 && ($compareScopePriceKS <= 0 || $compareScopePriceKS > $maxPrice)) {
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
            $ksRow['Gia_Thap_Nhat'] = 0;
        }
        $matchedRows[] = $ksRow;
    }
    $allRows = $matchedRows;
}

// Tính khoảng cách & trung thực tọa độ ước lượng (Toa_Do_Uoc_Luong = 1)
$allRows = attachAndSortHotelsByDistance($allRows, $destState, $sortBy === 'khoang_cach', 2);
foreach ($allRows as &$estRowKS) {
    if ((int)($estRowKS['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
        $estRowKS['Trang_Thai_Khoang_Cach']     = 'estimated_centroid';
        $estRowKS['Khoang_Cach_Km']             = null;
        $estRowKS['Khoang_Cach_Duong_Thang_Km'] = null;
        $estRowKS['Khoang_Cach_Duong_Bo_Km']    = null;
        $estRowKS['Nhan_Khoang_Cach']           = 'Vị trí ước lượng theo khu vực';
    }
}
unset($estRowKS);

$excludedEstimatedInRadius = 0;
if ($activeRadiusKm !== null && !empty($destState['has_destination']) && !empty($destState['valid'])) {
    foreach ($allRows as $chkEstKS) {
        if ((int)($chkEstKS['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
            $excludedEstimatedInRadius++;
        }
    }
    $allRows = filterHotelsByRadius($allRows, $destState, $activeRadiusKm);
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

if ($sortBy === 'de_xuat' && !empty($allRows)) {
    $hybrid = rankHotelsWithHybrid($allRows, [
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
        'city'                => trim((string)($destState['dest_place'] ?? '')) ?: ($expandDvhc ? '' : ($kwScope['matched_tinh_name'] ?: ($keyword ?: ''))),
        'dest_lat'            => $destState['dest_lat'] ?? null,
        'dest_lng'            => $destState['dest_lng'] ?? null,
        'required_amenities'  => $selectedAmenityIds,
    ]);
    if (!empty($hybrid['active']) && is_array($hybrid['hotels'])) {
        $allRows = $hybrid['hotels'];
    } else {
        $tierOrder = ['A' => 1, 'B' => 2, 'C' => 3];
        $get4StateSortRankKS = static function (array $row) use ($tierOrder): int {
            $ev = $row['_demand_eval'] ?? [];
            $tier = (string)($ev['tier'] ?? 'C');
            $capState = (string)($ev['capacity_fit_state'] ?? '');
            if ($tier === 'A' && ($capState === '' || $capState === BO_CAP_VERIFIED_FIT)) return 1;
            if ($capState === BO_CAP_VERIFIED_FIT) return 2;
            if ($capState === BO_CAP_CONDITIONAL_FIT) return 3;
            if ($capState === BO_CAP_UNKNOWN_CAPACITY || $tier === 'C') return 4;
            return ($tierOrder[$tier] ?? 9) + 4;
        };
        usort($allRows, static function (array $a, array $b) use ($get4StateSortRankKS): int {
            $ra = $get4StateSortRankKS($a);
            $rb = $get4StateSortRankKS($b);
            if ($ra !== $rb) return $ra <=> $rb;
            $ba = (float)($a['_demand_eval']['best_plan']['bed_match_ratio'] ?? 0);
            $bb = (float)($b['_demand_eval']['best_plan']['bed_match_ratio'] ?? 0);
            if (abs($ba - $bb) > 0.001) return $bb <=> $ba;
            return 0;
        });
    }
} elseif ($sortBy === 'khoang_cach' && !empty($destState['has_destination']) && !empty($destState['valid'])) {
    $verifiedDist = [];
    $otherDist    = [];
    foreach ($allRows as $hDist) {
        if (($hDist['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && $hDist['Khoang_Cach_Km'] !== null) {
            $verifiedDist[] = $hDist;
        } else {
            $otherDist[] = $hDist;
        }
    }
    usort($verifiedDist, static fn(array $a, array $b): int => (float)$a['Khoang_Cach_Km'] <=> (float)$b['Khoang_Cach_Km']);
    $allRows = array_merge($verifiedDist, $otherDist);
} elseif ($sortBy === 'gia_tang') {
    usort($allRows, static function (array $a, array $b) use ($getEffectiveSortPrice): int {
        $pa = $getEffectiveSortPrice($a);
        $pb = $getEffectiveSortPrice($b);
        if (($pa > 0) !== ($pb > 0)) return ($pa > 0) ? -1 : 1;
        if ($pa > 0 && $pb > 0 && $pa != $pb) return $pa <=> $pb;
        return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
    });
} elseif ($sortBy === 'gia_giam') {
    usort($allRows, static function (array $a, array $b) use ($getEffectiveSortPrice): int {
        $pa = $getEffectiveSortPrice($a);
        $pb = $getEffectiveSortPrice($b);
        if (($pa > 0) !== ($pb > 0)) return ($pa > 0) ? -1 : 1;
        if ($pa > 0 && $pb > 0 && $pa != $pb) return $pb <=> $pa;
        return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
    });
} elseif ($sortBy === 'danh_gia') {
    usort($allRows, static function (array $a, array $b): int {
        $ra = !empty($a['_rating_summary']['has_reviews']) ? (float)($a['_rating_summary']['normalized_score_10'] ?? 0) : -1.0;
        $rb = !empty($b['_rating_summary']['has_reviews']) ? (float)($b['_rating_summary']['normalized_score_10'] ?? 0) : -1.0;
        if ($ra !== $rb) return $rb <=> $ra;
        return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
    });
} elseif ($sortBy === 'sao_giam') {
    usort($allRows, static function (array $a, array $b): int {
        $sa = (int)($a['So_Sao'] ?? 0);
        $sb = (int)($b['So_Sao'] ?? 0);
        if ($sa !== $sb) return $sb <=> $sa;
        $actA = (($a['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
        $actB = (($b['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
        return $actA <=> $actB;
    });
}

$allRows = prioritizeExactHotelNameMatches($allRows, $keyword);

if (function_exists('boPerfCacheSet')) {
    boPerfCacheSet('ks_list', (string)$ksListCacheKey, [
        'allRows'                   => $allRows,
        'excludedGroupD'            => $excludedGroupD,
        'excludedEstimatedInRadius' => $excludedEstimatedInRadius,
    ]);
}
} // end ks_list cache

// Đồng bộ 100% tổng số, nhóm trạng thái, phân trang và map markers từ $allRows cuối cùng
$tierCountsKS = ['A' => 0, 'B' => 0, 'C' => 0];
foreach ($allRows as $rItemKS) {
    $tKey = (string)($rItemKS['_demand_eval']['tier'] ?? 'B');
    if (!isset($tierCountsKS[$tKey])) $tKey = 'B';
    $tierCountsKS[$tKey]++;
}

$tongKetQua    = count($allRows);
$tongTrang     = max(1, (int)ceil($tongKetQua / $perPage));
$page          = max(1, min($page, $tongTrang));
$offset        = ($page - 1) * $perPage;
$mapSourceRows = $allRows;
$ketQua        = array_slice($allRows, $offset, $perPage);
$boCardImageRoles = (!empty($ketQua) && function_exists('boGetImageRolesBatch'))
    ? boGetImageRolesBatch($db, array_column($ketQua, 'Anh_Chinh'))
    : [];

// ── Helper build URL giữ params ──────────────────────────────────────────────
if (!function_exists('buildPageUrl')) {
    function buildPageUrl(int $p, array $get): string
    {
        global $destState, $catUrlParam;
        unset($get['dest_lat'], $get['dest_lng'], $get['dest_place'], $get['dest_source']);
        $get['loai_hinh'] = $catUrlParam;
        if (function_exists('appendDestinationParamsToArray')) {
            $get = appendDestinationParamsToArray($get, $destState ?? null);
        }
        $get['page'] = $p;
        return BASE_URL . 'khach-san.php?' . http_build_query($get);
    }
}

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
    ? $catLabel . ': ' . $keyword . ' – ' . SITE_NAME
    : ($selectedTinhName !== '' ? $catLabel . ' tại ' . $selectedTinhName . ' – ' . SITE_NAME : $catLabel . ' – ' . SITE_NAME);
$pageDesc  = 'Khám phá và đặt ' . $catNoun . ' phù hợp cho chuyến đi của bạn trên BookingOne.';

include 'includes/header.php';
include 'includes/navbar.php';

$resetKsParams = ['loai_hinh' => $catUrlParam];
$resetKsParams = appendDestinationParamsToArray($resetKsParams, $destState);
$resetKsUrl = BASE_URL . 'khach-san.php?' . http_build_query($resetKsParams);
$allCategoriesUrl = BASE_URL . 'khach-san.php?loai_hinh=all';

$activeChips = buildActiveFilterChips('khach-san.php', $_GET, [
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
    'show_loai_hinh_chip' => false,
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
            <a href="<?= e(BASE_URL . 'khach-san.php?loai_hinh=' . urlencode($catUrlParam)) ?>"><?= e($catLabel) ?></a>
            <?php if ($selectedTinhName !== ''): ?>
            <span aria-hidden="true">/</span>
            <span aria-current="page"><?= e($selectedTinhName) ?></span>
            <?php elseif ($keyword !== ''): ?>
            <span aria-hidden="true">/</span>
            <span aria-current="page">Tìm: <?= e($keyword) ?></span>
            <?php endif; ?>
        </nav>

        <div class="listing-search-card tvl-search-shell">
            <form class="listing-search-form" method="GET"
                  action="<?= BASE_URL ?>khach-san.php" id="searchFormKS">
                <!-- Bảo toàn loại hình & các bộ lọc đang áp dụng -->
                <input type="hidden" name="loai_hinh" value="<?= e($catUrlParam) ?>">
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
                    <label for="ks_keyword">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Điểm đến / <?= e($isAllCategories ? 'Chỗ nghỉ' : $catLabel) ?>
                    </label>
                    <input type="text" id="ks_keyword" name="keyword"
                           placeholder="Thành phố, tên <?= e($catNoun) ?>, điểm đến"
                           autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"
                           data-bo-dest-picker="1"
                           data-endpoint="<?= BASE_URL ?>ajax/search-destinations.php"
                           data-detail-base="<?= BASE_URL ?>chi-tiet-khach-san.php"
                           value="<?= e($keyword) ?>">
                    <?php include __DIR__ . '/includes/destination-picker-assets.php'; ?>
                </div>

                <!-- Nhận phòng -->
                <div class="search-field">
                    <label for="ks_checkin">
                        <i class="fa-regular fa-calendar" aria-hidden="true"></i> Nhận phòng
                    </label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($displayCheckin))) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="ks_checkin" name="checkin" class="bo-date-vi-input"
                               value="<?= e($displayCheckin) ?>"
                               min="<?= e($todayIso) ?>">
                    </div>
                </div>

                <!-- Trả phòng -->
                <div class="search-field">
                    <label for="ks_checkout">
                        <i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Trả phòng
                    </label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($displayCheckout))) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="ks_checkout" name="checkout" class="bo-date-vi-input"
                               value="<?= e($displayCheckout) ?>"
                               min="<?= e($minCheckoutIso) ?>">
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
                $pickerIdSuffix = 'KS';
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
                $keywordInputId = 'ks_keyword';
                include __DIR__ . '/includes/destination-map-picker.php';
                ?>
            </div>
        </div>
    </div>
</section>

<!-- ═══ HOTEL LIST SECTION ══════════════════════════════════════════════════ -->
<section class="hotel-list-section">
    <div class="container">
        <div class="hotel-list-layout">

            <!-- ── SIDEBAR BỘ LỌC (0 thanh cuộn lồng nhau) ─────────────────── -->
            <div class="filter-drawer-backdrop" id="filterDrawerBackdrop"></div>
            <aside class="filter-sidebar" id="filterSidebar" aria-label="Bộ lọc tìm kiếm">
                <div class="bo-tvl-minimap-card" style="margin-bottom:12px;border-radius:12px;overflow:hidden;border:1px solid #DCE7F2;background:radial-gradient(circle at 20% 25%,#D7F0DC 0%,#D7F0DC 26%,transparent 27%),radial-gradient(circle at 85% 75%,#AADAFF 0%,#AADAFF 24%,transparent 25%),linear-gradient(135deg,#F3F8FC 0%,#E8F3FA 100%);padding:18px 12px;text-align:center;cursor:pointer" data-open-traveloka-map="1">
                    <div style="width:36px;height:36px;margin:0 auto 8px;border-radius:999px;background:#0194F3;color:#FFFFFF;display:flex;align-items:center;justify-content:center;font-size:16px;box-shadow:0 4px 10px rgba(1,148,243,.32)">
                        <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i>
                    </div>
                    <button type="button" data-open-traveloka-map="1" style="border:0;border-radius:999px;background:#0194F3;color:#FFFFFF;font-size:12.5px;font-weight:700;padding:7px 16px;cursor:pointer;box-shadow:0 3px 8px rgba(1,148,243,.28)">Khám phá trên Bản đồ</button>
                </div>
                <div class="filter-drawer-head">
                    <strong style="font-size:16px;color:var(--bo-text,#0F172A)"><i class="fa-solid fa-sliders" aria-hidden="true" style="color:var(--bo-primary,#0064D2)"></i> Bộ lọc <?= e($catNoun) ?></strong>
                    <button type="button" class="filter-drawer-close" id="btnCloseFilterDrawer" aria-label="Đóng bộ lọc">&times;</button>
                </div>
                <form method="GET" action="<?= BASE_URL ?>khach-san.php" id="filterForm">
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
                        <a href="<?= e($resetKsUrl) ?>" class="filter-reset">
                            <i class="fa-solid fa-rotate-left fa-xs" aria-hidden="true"></i> Xóa lọc
                        </a>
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
                                <input type="radio" id="filterTypeAll" name="loai_hinh" value="all" <?= $isAllCategories ? 'checked' : '' ?>>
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

                    <!-- Thành phố (0 nested scrollbar: 8 thành phố phổ biến + tìm nhanh + nút Xem thêm) -->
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

                    <!-- Điểm đánh giá khách hàng (dữ liệu đánh giá thực sau lưu trú) -->
                    <details class="tvl-acc" <?= $minRating > 0 ? 'open' : '' ?>>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-award" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Điểm đánh giá khách</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
                        </summary>
                        <div class="tvl-acc__body">
                            <?php
                            $ratingFilters = [
                                '0'   => 'Tất cả đánh giá',
                                '9'   => 'Từ 9.0+ (Xuất sắc)',
                                '8'   => 'Từ 8.0+ (Rất tốt)',
                                '7'   => 'Từ 7.0+ (Tốt)',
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

            <!-- ── KẾT QUẢ ─────────────────────────────────────────────────── -->
            <main class="hotel-results" id="mainContent">
                <div class="mobile-filter-bar">
                    <button type="button" class="btn-filter-drawer" id="btnOpenFilterDrawer">
                        <i class="fa-solid fa-sliders" aria-hidden="true" style="color:var(--bo-primary,#0064D2)"></i> Bộ lọc<?= !empty($activeChips) ? ' (' . count($activeChips) . ')' : '' ?>
                    </button>
                    <a href="<?= e($resetKsUrl) ?>" style="font-size:13px;font-weight:700;color:var(--bo-primary,#0064D2);text-decoration:none">Xóa lọc</a>
                </div>

                <!-- Traveloka-style compact 1-row results header -->
                <div class="results-topbar" style="background:transparent;border:0;box-shadow:none;padding:2px 0 12px;display:flex;flex-direction:row;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
                    <div class="results-heading" style="width:auto;flex:1 1 auto;min-width:220px;margin:0;padding:0;border:0">
                        <h1 style="font-size:20px;font-weight:800;color:#0f172a;margin:0;line-height:1.25">
                            <?php if ($keyword !== ''): ?>
                                <?= e($catLabel) ?> phù hợp "<em><?= e($keyword) ?></em>"
                            <?php elseif ($selectedTinhName !== ''): ?>
                                <?= e($catLabel) ?> tại <?= e($selectedTinhName) ?>
                            <?php else: ?>
                                <?= e($catLabel) ?>
                            <?php endif; ?>
                        </h1>
                        <p style="margin:4px 0 0;font-size:13px;color:#475569;font-weight:500">
                            Tìm thấy <strong style="color:#0f172a"><?= $tongKetQua ?></strong> <?= e($catNoun) ?> cho <strong style="color:#0f172a"><?= e($demand['summary_label']) ?></strong>
                            <?php if ($tongKetQua > 0):
                                $tierPartsKS = [];
                                if (!empty($tierCountsKS['A'])) $tierPartsKS[] = $tierCountsKS['A'] . ' đặt ngay trực tuyến';
                                if (!empty($tierCountsKS['B'])) $tierPartsKS[] = $tierCountsKS['B'] . ' đặt theo yêu cầu';
                                if (!empty($tierCountsKS['C'])) $tierPartsKS[] = $tierCountsKS['C'] . ' liên hệ hỗ trợ';
                                if (!empty($tierPartsKS)):
                            ?>
                            · <span style="color:#0369a1;font-weight:600"><?= e(implode(' · ', $tierPartsKS)) ?></span>
                            <?php endif; endif; ?>
                            <?php if ((int)($kwScope['matched_tinh_id'] ?? 0) === 1): ?>
                            <br><span style="font-size:12px;color:var(--bo-primary,#0064D2)">
                                <i class="fa-solid fa-map-pin fa-xs" aria-hidden="true"></i>
                                <?php if ($expandDvhc):
                                    $narrowParams = $_GET; unset($narrowParams['expand_dvhc']); $narrowParams['page'] = 1;
                                ?>
                                Phạm vi: <strong>TP. Hồ Chí Minh và khu vực lân cận</strong> (gồm Vũng Tàu, Hồ Tràm).
                                <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($narrowParams)) ?>" style="text-decoration:underline;font-weight:700">Thu gọn về khu vực TP.HCM</a>
                                <?php else:
                                    $expParams = $_GET; $expParams['expand_dvhc'] = '1'; $expParams['page'] = 1;
                                ?>
                                Phạm vi: <strong>Khu vực đô thị TP. Hồ Chí Minh</strong> (không gộp Hồ Tràm / Vũng Tàu).
                                <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($expParams)) ?>" style="text-decoration:underline;font-weight:700">Mở rộng thêm Vũng Tàu / Hồ Tràm</a>
                                <?php endif; ?>
                            </span>
                            <?php endif; ?>
                        </p>
                    </div>

                    <div class="results-sort" style="border:0;padding:0;margin:0;width:auto;flex:0 0 auto">
                        <div class="bo-topbar-row2-controls" style="margin:0;display:flex;align-items:center;gap:8px">
                            <div class="tvl-sort-group" style="display:inline-flex;align-items:center;gap:6px;background:#e6f4ff;border:1px solid #bae6fd;border-radius:999px;padding:6px 14px">
                                <label for="sortSelect" class="tvl-sort-label" style="margin:0;font-size:13px;font-weight:700;color:#0369a1;white-space:nowrap">Xếp theo:</label>
                                <select id="sortSelect" data-nav-select="1" class="sort-select" style="border:0;background:transparent;font-size:13px;font-weight:700;color:#0369a1;padding:0 4px 0 0;cursor:pointer;outline:none;height:auto;box-shadow:none">
                                    <?php foreach ($sortOptions as $val => $lbl):
                                        $getSort = $_GET;
                                        unset($getSort['dest_lat'], $getSort['dest_lng'], $getSort['dest_place'], $getSort['dest_source']);
                                        $getSort = appendDestinationParamsToArray($getSort, $destState);
                                        $getSort['loai_hinh'] = $catUrlParam;
                                        $getSort['sort'] = $val;
                                        $getSort['page'] = 1;
                                        $url = BASE_URL . 'khach-san.php?' . http_build_query($getSort);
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

                <?php if ($maxPrice > 0 || !empty($activeChips)): ?>
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:12px">
                    <?php if ($maxPrice > 0):
                        $raisedMaxPKS = (int)(ceil(($maxPrice * 1.25) / 100000) * 100000);
                        $relaxBdgKS   = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'max_price' => $raisedMaxPKS, 'page' => 1]);
                        $clearPriceKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'page' => 1]);
                        unset($clearPriceKS['max_price'], $clearPriceKS['min_price']);
                    ?>
                    <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($relaxBdgKS)) ?>" class="bo-btn bo-btn--primary" style="font-size:12.5px;padding:6px 12px">
                        <i class="fa-solid fa-wallet" aria-hidden="true"></i> Nâng trần giá lên <?= number_format($raisedMaxPKS, 0, ',', '.') ?> ₫
                    </a>
                    <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($clearPriceKS)) ?>" class="bo-btn bo-btn--secondary" style="font-size:12.5px;padding:6px 12px">
                        Bỏ giới hạn ngân sách
                    </a>
                    <?php endif; ?>
                    <?php if (!empty($activeChips)): ?>
                    <div class="bo-topbar-row2-chips" aria-label="Bộ lọc đang áp dụng">
                        <?php foreach ($activeChips as $chip): ?>
                        <a href="<?= e($chip['remove_url']) ?>" class="tvl-chip" title="Bỏ bộ lọc <?= e($chip['label']) ?>">
                            <span><?= e($chip['label']) ?></span>
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                        </a>
                        <?php endforeach; ?>
                        <a href="<?= e($resetKsUrl) ?>" class="tvl-chip-clear">Xóa lọc</a>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($resolvedLandmark !== null): ?>
                <div class="bo-landmark-banner" id="boLandmarkBannerKS" data-landmark-slug="<?= e((string)$resolvedLandmark['Slug']) ?>">
                    <div class="bo-landmark-banner__main">
                        <span class="bo-landmark-banner__icon"><i class="fa-solid fa-landmark" aria-hidden="true"></i></span>
                        <div>
                            <div style="font-weight:800;color:#0F172A">
                                Địa danh: <?= e((string)$resolvedLandmark['Ten_Dia_Danh']) ?>
                                <span style="font-weight:600;color:#B45309">· <?= e((string)($resolvedLandmark['Khu_Vuc_Du_Lich'] ?: $resolvedLandmark['Ten_Tinh_Thanh'])) ?></span>
                            </div>
                            <div class="bo-landmark-banner__note" title="Khoảng cách đường chim bay (Haversine) — không phải quãng đường di chuyển đường bộ">
                                Khoảng cách đường chim bay — không phải quãng đường di chuyển đường bộ. Chỉ lọc các cơ sở có tọa độ xác minh trên bản đồ.
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($destState['has_destination']) && !empty($destState['valid'])): ?>
                <div class="bo-radius-bar" id="boRadiusBarKS" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:8px;padding:6px 12px;background:var(--bo-surface,#FFFFFF);border:1px solid var(--bo-border,#E2E8F0);border-radius:10px;font-size:12px">
                    <span style="font-weight:700;color:var(--bo-text,#0F172A)" title="Khoảng cách đường chim bay (Haversine) — không phải quãng đường đường bộ"><i class="fa-solid fa-bullseye" aria-hidden="true" style="color:var(--bo-primary,#0194F3)"></i> Bán kính:</span>
                    <?php
                    $radiusChoicesKS = [2 => '2 km', 5 => '5 km', 10 => '10 km', 20 => '20 km', 50 => '50 km', 'all' => 'Toàn quốc'];
                    if ($landmarkDefaultRadius !== null && !isset($radiusChoicesKS[(int)$landmarkDefaultRadius]) && !in_array($landmarkDefaultRadius, [2.0, 5.0, 10.0, 20.0, 50.0], true)) {
                        $rKeyCustom = rtrim(rtrim(number_format($landmarkDefaultRadius, 1, '.', ''), '0'), '.');
                        $radiusChoicesKS = [$rKeyCustom => $rKeyCustom . ' km'] + $radiusChoicesKS;
                    }
                    foreach ($radiusChoicesKS as $rVal => $rLbl):
                        $isAct = ($rVal === 'all' && $activeRadiusKm === null) || ($rVal !== 'all' && $activeRadiusKm !== null && abs((float)$activeRadiusKm - (float)$rVal) < 0.05);
                        $rParams = $_GET;
                        $rParams['loai_hinh'] = $catUrlParam;
                        $rParams['radius'] = $rVal;
                        $rParams['sort'] = 'khoang_cach';
                        $rParams['page'] = 1;
                        $rHref = BASE_URL . 'khach-san.php?' . http_build_query($rParams);
                    ?>
                    <a href="<?= e($rHref) ?>" style="padding:4px 11px;border-radius:999px;text-decoration:none;font-weight:700;border:1.5px solid <?= $isAct ? 'var(--bo-primary,#0064D2)' : 'var(--bo-border-strong,#CBD5E1)' ?>;background:<?= $isAct ? 'var(--bo-primary,#0064D2)' : '#fff' ?>;color:<?= $isAct ? '#fff' : 'var(--bo-text-secondary,#475569)' ?>"><?= e($rLbl) ?></a>
                    <?php endforeach; ?>
                    <?php if ($activeRadiusKm !== null && $excludedEstimatedInRadius > 0): ?>
                    <span style="font-size:12px;color:var(--bo-warning,#B45309);background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);padding:3px 9px;border-radius:999px" data-excluded-estimated-radius="<?= (int)$excludedEstimatedInRadius ?>">
                        <i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> Đang hiển thị các nơi lưu trú có vị trí chính xác trong bán kính đã chọn
                    </span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (function_exists('boRenderTripContextSummaryBar')) {
                    echo boRenderTripContextSummaryBar([
                        'context'       => $tripCtx,
                        'base_url'      => BASE_URL . 'khach-san.php',
                        'preserve_keys' => ['loai_hinh', 'tinh_thanh_id', 'keyword', 'tab_ctx'],
                        'edit_url'      => '#filterSidebar',
                    ]);
                } ?>

                <!-- Danh sách kết quả -->
                <?php if (!empty($ketQua)): ?>
                <div class="tvl-split-wrap" id="tvlSplitWrap">
                    <div class="hotel-list">
                        <?php foreach ($ketQua as $ks):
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

                <!-- Phân trang -->
                <?php if ($tongTrang > 1): ?>
                <nav class="pagination" aria-label="Phân trang kết quả <?= e($catNoun) ?>">
                    <?php
                    $getBase = $_GET;
                    unset($getBase['page']);
                    if ($page > 1): ?>
                    <a href="<?= e(buildPageUrl($page - 1, $getBase)) ?>" class="page-btn page-btn--prev">
                        <i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Trước
                    </a>
                    <?php endif;
                    $range = 2; $start = max(1, $page - $range); $end = min($tongTrang, $page + $range);
                    if ($start > 1): ?>
                    <a href="<?= e(buildPageUrl(1, $getBase)) ?>" class="page-btn">1</a>
                    <?php if ($start > 2): ?><span class="page-dots">…</span><?php endif; endif;
                    for ($p = $start; $p <= $end; $p++): ?>
                    <a href="<?= e(buildPageUrl($p, $getBase)) ?>"
                       class="page-btn <?= $p === $page ? 'page-btn--active' : '' ?>"
                       <?= $p === $page ? 'aria-current="page"' : '' ?>><?= $p ?></a>
                    <?php endfor;
                    if ($end < $tongTrang):
                        if ($end < $tongTrang - 1): ?><span class="page-dots">…</span><?php endif; ?>
                    <a href="<?= e(buildPageUrl($tongTrang, $getBase)) ?>" class="page-btn"><?= $tongTrang ?></a>
                    <?php endif;
                    if ($page < $tongTrang): ?>
                    <a href="<?= e(buildPageUrl($page + 1, $getBase)) ?>" class="page-btn page-btn--next">
                        Sau <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                    </a>
                    <?php endif; ?>
                </nav>
                <?php endif; ?>

                <?php else:
                    $autoSwitchKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'room_mode' => 'auto', 'page' => 1]);
                    unset($autoSwitchKS['rooms']);
                    $suggestedRoomsKS = max(2, (int)ceil($demand['total_guests'] / 4));
                    $splitKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'room_mode' => 'manual', 'rooms' => $suggestedRoomsKS, 'page' => 1]);
                ?>
                <div class="bo-empty-state no-results" style="background:var(--bo-surface,#FFFFFF);border:1px solid var(--bo-border,#E2E8F0);border-radius:12px;padding:36px 24px;text-align:center">
                    <div class="no-results__icon" style="color:var(--bo-text-muted,#94A3B8);font-size:32px;margin-bottom:12px">
                        <i class="fa-solid fa-building-circle-xmark" aria-hidden="true"></i>
                    </div>
                    <?php if (!$isAllCategories && empty($activeChips)): ?>
                    <h2 style="margin:0 0 8px;font-size:18px;font-weight:800;color:var(--bo-text,#0F172A)">
                        Hiện chưa có <?= e($catLabel) ?> công khai phù hợp
                    </h2>
                    <p style="margin:0 auto 18px;max-width:520px;color:var(--bo-text-secondary,#475569);font-size:14px">
                        BookingOne đang cập nhật thêm cơ sở lưu trú thuộc danh mục <?= e($catLabel) ?>. Bạn có thể tham khảo các loại chỗ nghỉ khác đang mở trên hệ thống.
                    </p>
                    <?php else: ?>
                    <h2 style="margin:0 0 8px;font-size:18px;font-weight:800;color:var(--bo-text,#0F172A)">
                        Không tìm thấy <?= e($catNoun) ?> phù hợp tiêu chí đã chọn
                    </h2>
                    <p style="margin:0 auto 18px;max-width:520px;color:var(--bo-text-secondary,#475569);font-size:14px">
                        Hãy thử nới lỏng bộ lọc, mở rộng khu vực tìm kiếm hoặc xem các loại chỗ nghỉ khác.
                    </p>
                    <?php endif; ?>
                    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                        <?php if ($activeRadiusKm !== null && !empty($destState['has_destination'])):
                            $nextRadKS = match((int)$activeRadiusKm) { 5 => 10, 10 => 20, 20 => 50, default => 'all' };
                            $nextLblKS = $nextRadKS === 'all' ? 'Toàn quốc' : ($nextRadKS . ' km');
                            $expandRadKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'radius' => $nextRadKS, 'page' => 1]);
                        ?>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($expandRadKS)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-expand" aria-hidden="true"></i> Mở rộng tìm kiếm (<?= e($nextLblKS) ?>)
                        </a>
                        <?php endif; ?>
                        <?php if ($demand['room_mode'] === 'manual' && !empty($excludedGroupD)): ?>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($autoSwitchKS)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Tự đề xuất phòng
                        </a>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($splitKS)) ?>" class="bo-btn bo-btn--secondary">
                            Thử đổi sang <?= $suggestedRoomsKS ?> phòng
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($bedTypes) && $bedMode === 'required'):
                            $relaxBedPrefKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'bed_mode' => 'preferred', 'page' => 1]);
                            $clearBedKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'page' => 1]);
                            unset($clearBedKS['bed_types'], $clearBedKS['bed_type'], $clearBedKS['bed_mode']);
                        ?>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($relaxBedPrefKS)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-bed" aria-hidden="true"></i> Chuyển giường sang Ưu tiên
                        </a>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($clearBedKS)) ?>" class="bo-btn bo-btn--secondary">
                            Nới lỏng bộ lọc giường
                        </a>
                        <?php endif; ?>
                        <?php if ($maxPrice > 0):
                            $raisedMaxPKS = (int)(ceil(($maxPrice * 1.25) / 100000) * 100000);
                            $relaxBdgKS   = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'max_price' => $raisedMaxPKS, 'page' => 1]);
                            $clearPriceKS = array_merge($_GET, ['loai_hinh' => $catUrlParam, 'page' => 1]);
                            unset($clearPriceKS['max_price'], $clearPriceKS['min_price']);
                        ?>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($relaxBdgKS)) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-wallet" aria-hidden="true"></i> Nâng trần giá lên <?= number_format($raisedMaxPKS, 0, ',', '.') ?> ₫
                        </a>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($clearPriceKS)) ?>" class="bo-btn bo-btn--secondary">
                            Bỏ giới hạn ngân sách
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($activeChips)): ?>
                        <a href="<?= e($resetKsUrl) ?>" class="bo-btn bo-btn--secondary">
                            <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Xóa bộ lọc phụ
                        </a>
                        <?php endif; ?>
                        <?php if (!$isAllCategories): ?>
                        <a href="<?= e($allCategoriesUrl) ?>" class="bo-btn bo-btn--primary">
                            <i class="fa-solid fa-compass" aria-hidden="true"></i> Xem loại chỗ nghỉ khác
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

            </main><!-- /.hotel-results -->

        </div><!-- /.hotel-list-layout -->
    </div><!-- /.container -->
</section><!-- /.hotel-list-section -->

<?php
$mapHotelsPayload = [];
$boMapImageRoles = (!empty($mapSourceRows) && function_exists('boGetImageRolesBatch'))
    ? boGetImageRolesBatch($db, array_column($mapSourceRows, 'Anh_Chinh'))
    : [];
foreach ($mapSourceRows as $mk) {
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
