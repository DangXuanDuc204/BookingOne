<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
if (isLoggedIn()) {
    enforceForcePasswordChangeIfRequired();
}
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/listing-ui-helpers.php';
require_once __DIR__ . '/includes/rating-functions.php';

$db = (new Database())->getConnection();

// ── Nhận tham số GET ─────────────────────────────────────────────────────────
$destState   = resolveCustomerDestination($_GET);
$keyword     = trim($_GET['keyword']       ?? '');
$demand      = parseSearchDemand($_GET);
$checkin     = $demand['checkin'];
$checkout    = $demand['checkout'];
$guests      = $demand['adults'];
$children    = $demand['children'];
$rooms       = $demand['rooms'] ?? 1;
$tinhThanhId = (int)($_GET['tinh_thanh_id'] ?? 0);
$cityParam   = trim((string)($_GET['city'] ?? ''));
if ($tinhThanhId <= 0 && $cityParam !== '' && !in_array(mb_strtolower($cityParam, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc'], true)) {
    $cityScope = resolveDestinationKeywordScope($db, $cityParam);
    if ((int)($cityScope['matched_tinh_id'] ?? 0) > 0) {
        $tinhThanhId = (int)$cityScope['matched_tinh_id'];
    } elseif ($keyword === '') {
        $keyword = $cityParam;
    }
}
$loaiHinh    = trim($_GET['loai_hinh']     ?? '');
$minPrice    = (int)($_GET['min_price']    ?? 0);
$maxPrice    = (int)($_GET['max_price']    ?? 0);
$soSaoFilter = (int)($_GET['stars']        ?? 0);
$datNgayOnly = !empty($_GET['dat_ngay']);
$isNearMe    = !empty($_GET['near_me']) || (($destState['dest_source'] ?? '') === 'geolocation');
$hasExplicitSort = isset($_GET['sort']) && trim((string)$_GET['sort']) !== '';
$sortBy      = $hasExplicitSort
    ? trim((string)$_GET['sort'])
    : (($isNearMe || (!empty($destState['has_destination']) && !empty($destState['valid']))) ? 'khoang_cach' : 'de_xuat');
$activeRadiusKm = resolveRadiusParam($_GET, $isNearMe);
$page        = max(1, (int)($_GET['page']  ?? 1));
$perPage     = 10;

$hasDateFilter       = $demand['date_valid'];
$sf_checkin_display  = $checkin;
$sf_checkout_display = $checkout;

// ── Dữ liệu sidebar ──────────────────────────────────────────────────────────

// Tỉnh/thành
$stmtTinh = $db->prepare("
    SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh
    FROM   TINH_THANH
    WHERE  Trang_Thai = 'active'
    ORDER  BY Ten_Tinh_Thanh
");
$stmtTinh->execute();
$danhSachTinh = $stmtTinh->fetchAll();

// Loại hình (DISTINCT từ KHACHSAN công khai, loại bỏ giá trị lỗi encoding)
$stmtLoai = $db->prepare("
    SELECT DISTINCT Loai_Hinh
    FROM   KHACHSAN
    WHERE  Trang_Thai IN ('active', 'reference')
      AND  COALESCE(An_Danh_Muc_Chinh, 0) = 0
      AND  Loai_Hinh IN ('Khách sạn','Resort','Homestay','Biệt thự','Căn hộ')
    ORDER  BY Loai_Hinh
");
$stmtLoai->execute();
$danhSachLoai = $stmtLoai->fetchAll(PDO::FETCH_COLUMN);

// Tiện nghi cấp khách sạn đã xác minh từ bảng TIENNGHI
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

// ── Build WHERE + HAVING ─────────────────────────────────────────────────────
$where  = ["k.Trang_Thai IN ('active', 'reference')"];
if (empty($_GET['include_hidden_demo']) || !function_exists('canAccessOperations') || !canAccessOperations()) {
    $where[] = "COALESCE(k.An_Danh_Muc_Chinh, 0) = 0";
    // Không hiển thị khách sạn chưa có loại phòng active trong danh mục "Chọn phòng"
    $where[] = "EXISTS (SELECT 1 FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active')";
}
$params = [];
if ($datNgayOnly) {
    $where[] = buildBookableNowSqlFilter($demand, $rooms, $guests, $children, $params);
}

$kwScope = resolveDestinationKeywordScope($db, $keyword);
$expandDvhc = ($_GET['expand_dvhc'] ?? '') === '1';
if ($keyword !== '') {
    if ($expandDvhc && (int)$kwScope['matched_dvhc_id'] > 0) {
        $where[]           = "tt.Ma_DVHC = :kw_dvhc";
        $params[':kw_dvhc'] = (int)$kwScope['matched_dvhc_id'];
    } elseif ((int)$kwScope['matched_tinh_id'] > 0) {
        $where[]             = "k.Ma_Tinh_Thanh = :kw_tinh";
        $params[':kw_tinh']  = (int)$kwScope['matched_tinh_id'];
    } else {
        $where[]         = "(k.Ten_Khach_San LIKE :kw OR k.Dia_Chi LIKE :kw2 OR tt.Ten_Tinh_Thanh LIKE :kw3)";
        $params[':kw']   = '%' . $keyword . '%';
        $params[':kw2']  = '%' . $keyword . '%';
        $params[':kw3']  = '%' . $keyword . '%';
    }
}
if ($tinhThanhId > 0) {
    $where[]         = "k.Ma_Tinh_Thanh = :tinh";
    $params[':tinh'] = $tinhThanhId;
}
if ($loaiHinh !== '') {
    $where[]         = "k.Loai_Hinh = :loai";
    $params[':loai'] = $loaiHinh;
}
if ($soSaoFilter > 0) {
    $where[]         = "k.So_Sao = :sao";
    $params[':sao']  = $soSaoFilter;
}

// Lọc tiện nghi theo quan hệ MySQL thực tế (bảng TIENNGHI, KHACHSAN_TIENNGHI, LOAI_PHONG_TIENNGHI)
// Khi chọn nhiều tiện nghi: khách sạn phải đáp ứng ĐẦY ĐỦ tất cả các tiện nghi đã chọn (AND)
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

// Kiểm tra sức chứa phòng (So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da) và tồn phòng (PHONG_TON)
// Không tự giả định sức chứa khi dữ liệu thiếu (NULL hoặc <= 0)
$hasAvailFilter = false;
$soDem = $demand['nights'];
$hasAvailFilter = empty($demand['errors']);
if (!empty($demand['errors'])) {
    $where[] = "1 = 0";
}

// HAVING giá
$havingPrice = '';
if ($minPrice > 0 && $maxPrice > 0) {
    $havingPrice       = "HAVING Gia_Thap_Nhat BETWEEN :minp AND :maxp";
    $params[':minp']   = $minPrice;
    $params[':maxp']   = $maxPrice;
} elseif ($minPrice > 0) {
    $havingPrice       = "HAVING Gia_Thap_Nhat >= :minp";
    $params[':minp']   = $minPrice;
} elseif ($maxPrice > 0) {
    $havingPrice       = "HAVING Gia_Thap_Nhat <= :maxp";
    $params[':maxp']   = $maxPrice;
}

// Sắp xếp
$orderBy = match($sortBy) {
    'gia_tang'   => 'Gia_Thap_Nhat ASC',
    'gia_giam'   => 'Gia_Thap_Nhat DESC',
    'danh_gia'   => 'k.Diem_Danh_Gia DESC',
    'sao_giam'   => 'k.So_Sao DESC',
    default      => "(k.Trang_Thai = 'active') DESC, k.Noi_Bat DESC, k.So_Sao DESC, k.Diem_Danh_Gia DESC",
};

$whereSQL = implode(' AND ', $where);

// ── Query đếm tổng ───────────────────────────────────────────────────────────
$sqlCount = "
    SELECT COUNT(*) AS total
    FROM (
        SELECT k.Ma_Khach_San,
               COALESCE(
                   (SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem))
                    FROM   GIA_PHONG gp
                    JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
                    WHERE  lp.Ma_Khach_San = k.Ma_Khach_San
                      AND  gp.Trang_Thai   = 'active'
                      AND  lp.Trang_Thai   = 'active'), 0
               ) AS Gia_Thap_Nhat
        FROM  KHACHSAN k
        JOIN  TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DON_VI_HANH_CHINH dvhc ON dvhc.Ma_DVHC = tt.Ma_DVHC
        WHERE $whereSQL
        $havingPrice
    ) AS sub
";
$stmtCount = $db->prepare($sqlCount);
$stmtCount->execute($params);
$tongKetQua = (int)$stmtCount->fetchColumn();
$tongTrang  = max(1, (int)ceil($tongKetQua / $perPage));
$page       = min($page, $tongTrang);
$offset     = ($page - 1) * $perPage;

// ── Query lấy dữ liệu có phân trang (và tính khoảng cách qua module Python) ─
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
        ) AS Anh_Chinh,
        (
            SELECT a.Mo_Ta
            FROM   ANH_KHACHSAN a
            WHERE  a.Ma_Khach_San = k.Ma_Khach_San
              AND  a.La_Anh_Chinh = 1
            ORDER  BY a.Thu_Tu_Hien_Thi
            LIMIT  1
        ) AS Anh_Chinh_Mo_Ta
    FROM  KHACHSAN k
    JOIN  TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    LEFT JOIN DON_VI_HANH_CHINH dvhc ON dvhc.Ma_DVHC = tt.Ma_DVHC
    WHERE $whereSQL
    $havingPrice
    ORDER BY $orderBy
";

// Hybrid recommendation: één batch call over the complete hard-filtered candidate set,
// then paginate. Other sort modes preserve their existing SQL order.
$hybridRankingActive = false;
$hybridRankingError = '';
if ($sortBy === 'de_xuat') {
    $stmtAll = $db->prepare($sqlSelectBase);
    $stmtAll->execute($params);
    $allRows = $stmtAll->fetchAll();
    $hybrid = rankHotelsWithHybrid($allRows, [
        'checkin' => $checkin, 'checkout' => $checkout, 'adults' => $guests,
        'children' => $children, 'rooms' => $rooms,
        'city' => trim((string)($destState['dest_place'] ?? '')) ?: ($expandDvhc ? '' : ($kwScope['matched_tinh_name'] ?: ($keyword ?: ''))),
        'dest_lat' => $destState['dest_lat'] ?? null, 'dest_lng' => $destState['dest_lng'] ?? null,
        'required_amenities' => $selectedAmenityIds,
    ]);
    $hybridRankingActive = !empty($hybrid['active']);
    $hybridRankingError = (string)($hybrid['error'] ?? '');
    if ($hybridRankingActive) {
        // Các khách sạn không có room_type hợp lệ từ hard-filter Hybrid bị loại,
        // không nối lại theo SQL để tránh vi phạm sức chứa/tiện nghi.
        $tongKetQua = count($hybrid['hotels']);
        $tongTrang = max(1, (int)ceil($tongKetQua / $perPage));
        $page = min($page, $tongTrang);
        $offset = ($page - 1) * $perPage;
    }
    $mapSourceRows = prioritizeExactHotelNameMatches($hybrid['hotels'] ?? $allRows, $keyword);
    $ketQua = array_slice($mapSourceRows, $offset, $perPage);
} else {
    $stmtAll = $db->prepare($sqlSelectBase);
    $stmtAll->execute($params);
    $allRows = $stmtAll->fetchAll();

    $excludedGroupD = [];
    $tierCountsKS = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
    if (!empty($allRows)) {
        $roomsByHotel = bulkFetchHotelRoomTypes($db, array_column($allRows, 'Ma_Khach_San'));
        $matchedRows = [];
        foreach ($allRows as $ksRow) {
            $eval = evaluateHotelForDemand($db, $ksRow, $roomsByHotel[(int)$ksRow['Ma_Khach_San']] ?? [], $demand);
            $tierCountsKS[$eval['tier']] = ($tierCountsKS[$eval['tier']] ?? 0) + 1;
            $ksRow['_demand_eval'] = $eval;
            if ($eval['tier'] === 'D') {
                $excludedGroupD[] = $ksRow;
                continue;
            }
            if ($eval['display_price'] > 0 && !empty($eval['best_plan'])) {
                $ksRow['Gia_Thap_Nhat']       = $eval['best_plan']['avg_nightly'];
                $ksRow['Tong_Tien_Thap_Nhat'] = $eval['best_plan']['total_price'];
                $ksRow['So_Dem_Tim']          = $soDem;
                $ksRow['So_Phong_Tim']        = $eval['best_plan']['total_rooms'];
            }
            $matchedRows[] = $ksRow;
        }
        $allRows = $matchedRows;
    }

    if ($sortBy === 'khoang_cach') {
        $allRows = attachAndSortHotelsByDistance($allRows, $destState, true, 2);
    } else {
        $allRows = attachAndSortHotelsByDistance($allRows, $destState, false, 2);
    }
    if ($activeRadiusKm !== null) {
        $allRows = filterHotelsByRadius($allRows, $destState, $activeRadiusKm);
        $tierCountsKS = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
        foreach ($allRows as $rItem) {
            $tKey = $rItem['_demand_eval']['tier'] ?? 'B';
            $tierCountsKS[$tKey] = ($tierCountsKS[$tKey] ?? 0) + 1;
        }
    }
    $allRows = prioritizeExactHotelNameMatches($allRows, $keyword);
    $tongKetQua = count($allRows);
    $tongTrang  = max(1, (int)ceil($tongKetQua / $perPage));
    $page       = min($page, $tongTrang);
    $offset     = ($page - 1) * $perPage;
    $mapSourceRows = $allRows;
    $ketQua     = array_slice($allRows, $offset, $perPage);
}

// Đồng bộ tóm tắt đánh giá trung thực từ bảng DANHGIA (1 truy vấn gộp, 0 N+1)
if (!empty($ketQua)) {
    $ksRatingSummaries = boFetchHotelRatingSummaries($db, array_column($ketQua, 'Ma_Khach_San'));
    foreach ($ketQua as &$ksItemRow) {
        $hidKey = (int)($ksItemRow['Ma_Khach_San'] ?? 0);
        if (isset($ksRatingSummaries[$hidKey])) {
            $ksItemRow['_rating_summary'] = $ksRatingSummaries[$hidKey];
        }
    }
    unset($ksItemRow);
}

// ── Helper: build URL giữ params ─────────────────────────────────────────────
if (!function_exists('buildPageUrl')) {
    function buildPageUrl(int $p, array $get): string
    {
        global $destState;
        unset($get['dest_lat'], $get['dest_lng'], $get['dest_place'], $get['dest_source']);
        if (function_exists('appendDestinationParamsToArray')) {
            $get = appendDestinationParamsToArray($get, $destState ?? null);
        }
        $get['page'] = $p;
        return BASE_URL . 'khach-san.php?' . http_build_query($get);
    }
}

// ── Page meta ─────────────────────────────────────────────────────────────────
$pageTitle = $keyword
    ? 'Khách sạn: ' . $keyword . ' – ' . SITE_NAME
    : 'Tất cả khách sạn – ' . SITE_NAME;
$pageDesc  = 'Khám phá và đặt phòng khách sạn phù hợp với chuyến đi của bạn. Giá tốt, xác nhận nhanh.';

include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/css/listing-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/listing-tvlk.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/map-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/map-tvlk.css') ?>">
<style>
.tvl-search-utils{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:12px;padding-top:12px;border-top:1px solid #f1f5f9}
.tvl-search-utils .bo-nearme-bar{margin-top:0}
.tvl-search-utils .bo-nearme-fallback{flex:1 0 100%;width:100%}
.tvl-search-utils .dest-map-picker-wrap{margin-top:0 !important;flex:1 1 360px}
@media (max-width:768px){
  .tvl-search-utils{flex-direction:column;align-items:stretch}
  .tvl-search-utils .dest-map-picker-wrap{flex:1 1 auto;width:100%}
}
</style>

<?php
$selectedTinhName = '';
if ($tinhThanhId > 0) {
    foreach ($danhSachTinh as $t) {
        if ((int)$t['Ma_Tinh_Thanh'] === $tinhThanhId) {
            $selectedTinhName = (string)$t['Ten_Tinh_Thanh'];
            break;
        }
    }
}
?>
<!-- ═══ LISTING SEARCH SECTION ═════════════════════════════════════════════ -->
<section class="listing-search-section tvl-list-hero">
    <div class="container">
        <nav class="tvl-breadcrumb" aria-label="Breadcrumb">
            <a href="<?= BASE_URL ?>">Trang chủ</a>
            <span>/</span>
            <a href="<?= BASE_URL ?>khach-san.php">Khách sạn</a>
            <?php if ($selectedTinhName !== ''): ?>
            <span>/</span>
            <span><?= e($selectedTinhName) ?></span>
            <?php elseif ($keyword !== ''): ?>
            <span>/</span>
            <span>Tìm: <?= e($keyword) ?></span>
            <?php endif; ?>
        </nav>
        <div class="listing-page-heading">
            <h1><?= $selectedTinhName !== '' ? 'Khách sạn tại ' . e($selectedTinhName) : 'Khách sạn' ?></h1>
            <p>Khám phá chỗ nghỉ phù hợp cho chuyến đi của bạn</p>
        </div>
        <div class="listing-search-card tvl-search-shell">
            <form class="listing-search-form" method="GET"
                  action="<?= BASE_URL ?>khach-san.php" id="searchFormKS">

                <!-- Điểm đến -->
                <div class="search-field">
                    <label for="ks_keyword">
                        <i class="fa-solid fa-magnifying-glass"></i> Điểm đến / Khách sạn
                    </label>
                    <input type="text" id="ks_keyword" name="keyword"
                           placeholder="Thành phố, khách sạn, điểm đến"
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
                        <i class="fa-regular fa-calendar"></i> Nhận phòng
                    </label>
                    <input type="date" id="ks_checkin" name="checkin"
                           value="<?= e($sf_checkin_display) ?>"
                           min="<?= date('Y-m-d') ?>">
                </div>

                <!-- Trả phòng -->
                <div class="search-field">
                    <label for="ks_checkout">
                        <i class="fa-regular fa-calendar-check"></i> Trả phòng
                    </label>
                    <input type="date" id="ks_checkout" name="checkout"
                           value="<?= e($sf_checkout_display) ?>"
                           min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                </div>

                <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
                <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
                <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
                <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">
                <?php
                $pickerDemand = $demand;
                $pickerIdSuffix = 'KS';
                include __DIR__ . '/includes/guest-room-picker.php';
                ?>

                <!-- Nút tìm -->
                <button type="submit" class="btn-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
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

            <!-- ── SIDEBAR BỘ LỌC ─────────────────────────────────────────── -->
            <div class="filter-drawer-backdrop" id="filterDrawerBackdrop"></div>
            <aside class="filter-sidebar" id="filterSidebar">
                <div class="filter-drawer-head">
                    <strong style="font-size:16px;color:#0f172a"><i class="fa-solid fa-sliders" style="color:#0284c7"></i> Bộ lọc khách sạn</strong>
                    <button type="button" class="filter-drawer-close" id="btnCloseFilterDrawer" aria-label="Đóng bộ lọc">&times;</button>
                </div>
                <form method="GET" action="<?= BASE_URL ?>khach-san.php" id="filterForm">
                    <!-- Giữ params tìm kiếm & tọa độ điểm đến -->
                    <input type="hidden" name="keyword"     value="<?= e($keyword) ?>">
                    <input type="hidden" name="checkin"     value="<?= e($checkin) ?>">
                    <input type="hidden" name="checkout"    value="<?= e($checkout) ?>">
                    <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
                    <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
                    <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
                    <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">

                    <!-- Header bộ lọc -->
                    <?php
                    $resetKsParams = appendDestinationParamsToArray([], $destState);
                    $resetKsUrl = BASE_URL . 'khach-san.php' . (!empty($resetKsParams) ? '?' . http_build_query($resetKsParams) : '');
                    ?>
                    <div class="filter-header">
                        <h3><i class="fa-solid fa-sliders"></i> Bộ lọc</h3>
                        <a href="<?= e($resetKsUrl) ?>" class="filter-reset">
                            <i class="fa-solid fa-rotate-left fa-xs"></i> Xóa lọc
                        </a>
                    </div>

                    <!-- Bộ lọc chuẩn hóa: Có thông tin phòng vs Có thể đặt ngay -->
                    <div style="margin-bottom:12px;padding:10px 12px;border:1.5px solid <?= $datNgayOnly ? '#0194f3' : '#e2e8f0' ?>;border-radius:10px;background:<?= $datNgayOnly ? '#eff6ff' : '#f8fafc' ?>;display:grid;gap:8px">
                        <div style="font-size:12px;color:#0369a1;font-weight:700;display:flex;align-items:center;gap:6px">
                            <i class="fa-solid fa-bed"></i> Có thông tin phòng (chỉ KS có loại phòng hợp lệ)
                        </div>
                        <label style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;font-size:13px;font-weight:700;color:#0f172a">
                            <input type="checkbox" name="dat_ngay" value="1" <?= $datNgayOnly ? 'checked' : '' ?> data-auto-submit="1" style="margin-top:2px">
                            <span>
                                Có thể đặt ngay
                                <small style="display:block;font-weight:400;font-size:11.5px;color:#475569;margin-top:2px">
                                    Chỉ hiển thị khách sạn có giá, tồn phòng và chính sách thanh toán đã xác minh.
                                </small>
                            </span>
                        </label>
                    </div>

                    <!-- Active filter chips helper -->
                    <?php
                    $activeChips = buildActiveFilterChips('khach-san.php', $_GET, [
                        'keyword'         => $keyword,
                        'tinh_thanh_id'   => $tinhThanhId,
                        'tinh_name'       => $selectedTinhName,
                        'stars'           => $soSaoFilter,
                        'loai_hinh'       => $loaiHinh,
                        'amenity_ids'     => $selectedAmenityIds,
                        'tien_nghi_by_id' => $tienNghiById,
                    ]);
                    ?>

                    <!-- Khoảng giá mỗi đêm -->
                    <?php include __DIR__ . '/includes/filter-price-box.php'; ?>

                    <!-- Tỉnh/thành -->
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-location-dot" style="color:#0194f3;margin-right:6px"></i>Thành phố</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body filter-scroll">
                            <label class="filter-radio <?= $tinhThanhId === 0 ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="tinh_thanh_id" value="0"
                                       <?= $tinhThanhId === 0 ? 'checked' : '' ?>>
                                <span>Tất cả</span>
                            </label>
                            <?php foreach ($danhSachTinh as $tinh): ?>
                            <label class="filter-radio <?= $tinhThanhId === (int)$tinh['Ma_Tinh_Thanh'] ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="tinh_thanh_id"
                                       value="<?= (int)$tinh['Ma_Tinh_Thanh'] ?>"
                                       <?= $tinhThanhId === (int)$tinh['Ma_Tinh_Thanh'] ? 'checked' : '' ?>>
                                <span><?= e($tinh['Ten_Tinh_Thanh']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <!-- Hạng sao -->
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-star" style="color:#f59e0b;margin-right:6px"></i>Hạng sao</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body">
                            <label class="filter-radio <?= $soSaoFilter === 0 ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="stars" value="0"
                                       <?= $soSaoFilter === 0 ? 'checked' : '' ?>>
                                <span>Tất cả</span>
                            </label>
                            <?php foreach ([5, 4, 3, 2, 1] as $s): ?>
                            <label class="filter-radio <?= $soSaoFilter === $s ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="stars" value="<?= $s ?>"
                                       <?= $soSaoFilter === $s ? 'checked' : '' ?>>
                                <span class="filter-stars">
                                    <?php for ($i = 1; $i <= $s; $i++): ?>
                                    <i class="fa-solid fa-star star--on"></i>
                                    <?php endfor; ?>
                                    <em><?= $s ?> sao</em>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <!-- Loại hình -->
                    <?php if (!empty($danhSachLoai)): ?>
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-building" style="color:#0194f3;margin-right:6px"></i>Loại hình</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body">
                            <label class="filter-radio <?= $loaiHinh === '' ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="loai_hinh" value=""
                                       <?= $loaiHinh === '' ? 'checked' : '' ?>>
                                <span>Tất cả</span>
                            </label>
                            <?php foreach ($danhSachLoai as $lh): ?>
                            <label class="filter-radio <?= $loaiHinh === $lh ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="loai_hinh" value="<?= e($lh) ?>"
                                       <?= $loaiHinh === $lh ? 'checked' : '' ?>>
                                <span><?= e($lh) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <?php endif; ?>

                    <!-- Sức chứa -->
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-user-group" style="color:#0194f3;margin-right:6px"></i>Sức chứa &amp; Số phòng</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body filter-cap-grid">
                            <label class="filter-cap-field">Số khách
                                <input type="number" name="guests" value="<?= (int)$guests ?>" min="1" max="20">
                            </label>
                            <label class="filter-cap-field">Số phòng
                                <input type="number" name="rooms" value="<?= (int)$rooms ?>" min="1" max="10">
                            </label>
                        </div>
                    </details>

                    <?php if (!empty($destState['has_destination'])): ?>
                    <!-- Khoảng cách khi có điểm đến hợp lệ -->
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-route" style="color:#0194f3;margin-right:6px"></i>Khoảng cách từ điểm đến</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body filter-dist-box">
                            Đang tính khoảng cách tới: <strong><?= e((string)($destState['dest_place'] ?? 'Điểm đến đã chọn')) ?></strong>. Chọn sắp xếp <em>Gần điểm đến nhất</em> bên dưới để ưu tiên vị trí gần.
                        </div>
                    </details>
                    <?php endif; ?>

                    <!-- Tiện nghi & Đặc điểm (từ bảng TIENNGHI) -->
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-circle-check" style="color:#0194f3;margin-right:6px"></i>Tiện nghi &amp; Đặc điểm</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body filter-amenity-grid">
                            <?php foreach ($danhSachTienNghi as $tn):
                                $tnId      = (int)$tn['Ma_Tien_Nghi'];
                                $isChecked = in_array($tnId, $selectedAmenityIds, true);
                                $iconClass = getFilterAmenityIcon($tn['Icon'] ?? '', $tn['Ten_Tien_Nghi'] ?? '');
                            ?>
                            <label class="filter-amenity-chip <?= $isChecked ? 'filter-amenity-chip--active' : '' ?>">
                                <input type="checkbox" name="amenities[]" value="<?= $tnId ?>"
                                       <?= $isChecked ? 'checked' : '' ?>
                                       data-toggle-parent-sel=".filter-amenity-chip"
                                       data-toggle-parent-class="filter-amenity-chip--active">
                                <i class="<?= e($iconClass) ?>"></i>
                                <span><?= e($tn['Ten_Tien_Nghi']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <!-- Sắp xếp -->
                    <details class="tvl-acc" open>
                        <summary class="tvl-acc__sum">
                            <span><i class="fa-solid fa-arrow-up-wide-short" style="color:#0194f3;margin-right:6px"></i>Sắp xếp theo</span>
                            <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                        </summary>
                        <div class="tvl-acc__body">
                            <?php
                            $sortOptions = [
                                'de_xuat'     => ['label'=>'Phù hợp nhất',      'icon'=>'fa-solid fa-ranking-star'],
                                'khoang_cach' => ['label'=>'Gần điểm đến nhất', 'icon'=>'fa-solid fa-location-crosshairs'],
                                'sao_giam'    => ['label'=>'Số sao cao nhất',   'icon'=>'fa-solid fa-crown'],
                            ];
                            foreach ($sortOptions as $val => $opt): ?>
                            <label class="filter-radio <?= $sortBy === $val ? 'filter-radio--active' : '' ?>">
                                <input type="radio" name="sort" value="<?= $val ?>"
                                       <?= $sortBy === $val ? 'checked' : '' ?>>
                                <span>
                                    <i class="<?= $opt['icon'] ?>" style="width:14px;color:#94a3b8"></i>
                                    <?= $opt['label'] ?>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <div class="tvl-filter-sticky-foot">
                        <button type="submit" class="btn btn-primary w-100 filter-apply-btn">
                            <i class="fa-solid fa-filter"></i> Áp dụng bộ lọc
                        </button>
                    </div>
                </form>
            </aside>

            <!-- ── KẾT QUẢ ─────────────────────────────────────────────────── -->
            <div class="hotel-results">
                <div class="mobile-filter-bar">
                    <button type="button" class="btn-filter-drawer" id="btnOpenFilterDrawer">
                        <i class="fa-solid fa-sliders" style="color:#0284c7"></i> Bộ lọc<?= !empty($activeChips) ? ' (' . count($activeChips) . ')' : '' ?>
                    </button>
                    <a href="<?= e($resetKsUrl) ?>" style="font-size:13px;font-weight:700;color:#0284c7;text-decoration:none">Xóa lọc</a>
                </div>

                <!-- Topbar: sort -->
                <div class="results-topbar results-topbar--sort-only">
                    <div class="results-heading">
                        <h2>
                            <?php if ($keyword): ?>
                            Kết quả cho "<em><?= e($keyword) ?></em>"
                            <?php elseif ($tinhThanhId > 0): ?>
                            Khách sạn tại <?php foreach ($danhSachTinh as $t) { if ((int)$t['Ma_Tinh_Thanh'] === $tinhThanhId) { echo e($t['Ten_Tinh_Thanh']); break; } } ?>
                            <?php else: ?>
                            Tất cả khách sạn
                            <?php endif; ?>
                        </h2>
                        <p>Tìm thấy <strong><?= $tongKetQua ?></strong> khách sạn cho <strong><?= e($demand['summary_label']) ?></strong>
                        <?php if ($tongKetQua > 0 && isset($tierCountsKS)):
                            $tierPartsKS = [];
                            if (!empty($tierCountsKS['A'])) $tierPartsKS[] = $tierCountsKS['A'] . ' có phòng xác minh';
                            if (!empty($tierCountsKS['B'])) $tierPartsKS[] = $tierCountsKS['B'] . ' Cần xác nhận phòng';
                            if (!empty($tierCountsKS['C'])) $tierPartsKS[] = $tierCountsKS['C'] . ' Chưa đủ dữ liệu · Cần tư vấn';
                            if (!empty($tierPartsKS)):
                        ?>
                        (<span><?= e(implode(' · ', $tierPartsKS)) ?></span>)
                        <?php endif; endif; ?>
                        <?php if ((int)$kwScope['matched_tinh_id'] === 1): ?>
                        <br><span style="font-size:12px;color:#0369a1">
                            <i class="fa-solid fa-map-pin fa-xs"></i>
                            <?php if ($expandDvhc):
                                $narrowParams = $_GET; unset($narrowParams['expand_dvhc']); $narrowParams['page'] = 1;
                            ?>
                            Phạm vi: <strong>Toàn ĐVHC TP. Hồ Chí Minh mới</strong> (gồm Bà Rịa - Vũng Tàu / Hồ Tràm).
                            <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($narrowParams)) ?>" style="text-decoration:underline;font-weight:700">Thu gọn về khu vực TP.HCM</a>
                            <?php else:
                                $expParams = $_GET; $expParams['expand_dvhc'] = '1'; $expParams['page'] = 1;
                            ?>
                            Phạm vi: <strong>Khu vực đô thị TP. Hồ Chí Minh</strong> (không gộp Hồ Tràm / Vũng Tàu).
                            <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($expParams)) ?>" style="text-decoration:underline;font-weight:700">Mở rộng theo ĐVHC mới</a>
                            <?php endif; ?>
                        </span>
                        <?php endif; ?>
                        </p>
                    </div>
                    <div class="results-sort">
                        <div class="tvl-sort-pills" aria-label="Sắp xếp nhanh">
                            <?php foreach ($sortOptions as $qVal => $qOpt):
                                $qLbl = is_array($qOpt) ? $qOpt['label'] : $qOpt;
                                $qParams = $_GET;
                                unset($qParams['dest_lat'], $qParams['dest_lng'], $qParams['dest_place'], $qParams['dest_source']);
                                $qParams = appendDestinationParamsToArray($qParams, $destState);
                                $qParams['sort'] = $qVal;
                                $qParams['page'] = 1;
                                $qUrl = BASE_URL . 'khach-san.php?' . http_build_query($qParams);
                            ?>
                            <a href="<?= e($qUrl) ?>" class="tvl-sort-pill <?= $sortBy === $qVal ? 'is-active' : '' ?>"><?= e($qLbl) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <button type="button" class="btn-map-results" id="btnOpenResultsMap" aria-controls="customerDestMapPanel">
                            <i class="fa-solid fa-map-location-dot"></i> Xem bản đồ
                        </button>
                        <select data-nav-select="1" class="sort-select">
                            <?php foreach ($sortOptions as $val => $opt):
                                $lbl = is_array($opt) ? $opt['label'] : $opt;
                                $getSort = $_GET;
                                unset($getSort['dest_lat'], $getSort['dest_lng'], $getSort['dest_place'], $getSort['dest_source']);
                                $getSort = appendDestinationParamsToArray($getSort, $destState);
                                $getSort['sort'] = $val;
                                $getSort['page'] = 1;
                                $url = BASE_URL . 'khach-san.php?' . http_build_query($getSort);
                            ?>
                            <option value="<?= e($url) ?>" <?= $sortBy === $val ? 'selected' : '' ?>>
                                <?= $lbl ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <?php if (!empty($activeChips)): ?>
                <div class="tvl-chips-bar" aria-label="Bộ lọc đang áp dụng">
                    <?php foreach ($activeChips as $chip): ?>
                    <a href="<?= e($chip['remove_url']) ?>" class="tvl-chip" title="Bỏ bộ lọc này">
                        <span><?= e($chip['label']) ?></span>
                        <i class="fa-solid fa-xmark"></i>
                    </a>
                    <?php endforeach; ?>
                    <a href="<?= e($resetKsUrl) ?>" class="tvl-chip-clear">Xóa tất cả</a>
                </div>
                <?php endif; ?>

                <?php if (!empty($destState['has_destination']) && !empty($destState['valid'])): ?>
                <div class="bo-radius-bar" id="boRadiusBarKS" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px;padding:10px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;font-size:12.5px">
                    <span style="font-weight:700;color:#0f172a"><i class="fa-solid fa-bullseye" style="color:#0194f3"></i> Bán kính (<?= (defined('GOOGLE_MAPS_API_KEY') && GOOGLE_MAPS_API_KEY !== '') ? 'Google Routes' : 'Khoảng cách đường thẳng' ?>):</span>
                    <?php
                    $radiusChoicesKS = [5 => '5 km', 10 => '10 km', 20 => '20 km', 50 => '50 km', 'all' => 'Toàn quốc'];
                    foreach ($radiusChoicesKS as $rVal => $rLbl):
                        $isAct = ($rVal === 'all' && $activeRadiusKm === null) || ($rVal !== 'all' && $activeRadiusKm !== null && (int)$activeRadiusKm === (int)$rVal);
                        $rParams = $_GET;
                        $rParams['radius'] = $rVal;
                        $rParams['sort'] = 'khoang_cach';
                        $rParams['page'] = 1;
                        $rHref = BASE_URL . 'khach-san.php?' . http_build_query($rParams);
                    ?>
                    <a href="<?= e($rHref) ?>" style="padding:4px 11px;border-radius:999px;text-decoration:none;font-weight:700;border:1.5px solid <?= $isAct ? '#0194f3' : '#cbd5e1' ?>;background:<?= $isAct ? '#0194f3' : '#fff' ?>;color:<?= $isAct ? '#fff' : '#334155' ?>"><?= e($rLbl) ?></a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- Danh sách khách sạn -->
                <?php if (!empty($ketQua)): ?>
                <div class="tvl-split-wrap" id="tvlSplitWrap">
                <div class="hotel-list">
                    <?php foreach ($ketQua as $ks):
                        include __DIR__ . '/includes/hotel-card.php';
                    endforeach; ?>
                </div>
                <div class="tvl-map-pane" id="tvlMapPane" aria-label="Bản đồ khách sạn">
                    <div class="tvl-map-top-bar">
                        <span class="tvl-map-count-pill" id="tvlMapCountPill">Đang tải bản đồ...</span>
                        <button type="button" class="tvl-map-close-btn" id="btnCloseListingMap">
                            <i class="fa-solid fa-xmark"></i> Đóng bản đồ
                        </button>
                    </div>
                    <div class="tvl-map-canvas" id="tvlListingMapCanvas"></div>
                </div>
                </div>

                <!-- Phân trang -->
                <?php if ($tongTrang > 1): ?>
                <nav class="pagination" aria-label="Phân trang">
                    <?php
                    $getBase = $_GET;
                    unset($getBase['page']);
                    if ($page > 1): ?>
                    <a href="<?= e(buildPageUrl($page - 1, $getBase)) ?>" class="page-btn page-btn--prev">
                        <i class="fa-solid fa-chevron-left"></i> Trước
                    </a>
                    <?php endif;
                    $range = 2; $start = max(1, $page - $range); $end = min($tongTrang, $page + $range);
                    if ($start > 1): ?>
                    <a href="<?= e(buildPageUrl(1, $getBase)) ?>" class="page-btn">1</a>
                    <?php if ($start > 2): ?><span class="page-dots">…</span><?php endif; endif;
                    for ($p = $start; $p <= $end; $p++): ?>
                    <a href="<?= e(buildPageUrl($p, $getBase)) ?>"
                       class="page-btn <?= $p === $page ? 'page-btn--active' : '' ?>"><?= $p ?></a>
                    <?php endfor;
                    if ($end < $tongTrang):
                        if ($end < $tongTrang - 1): ?><span class="page-dots">…</span><?php endif; ?>
                    <a href="<?= e(buildPageUrl($tongTrang, $getBase)) ?>" class="page-btn"><?= $tongTrang ?></a>
                    <?php endif;
                    if ($page < $tongTrang): ?>
                    <a href="<?= e(buildPageUrl($page + 1, $getBase)) ?>" class="page-btn page-btn--next">
                        Sau <i class="fa-solid fa-chevron-right"></i>
                    </a>
                    <?php endif; ?>
                </nav>
                <?php endif; ?>

                <?php else:
                    $autoSwitchKS = array_merge($_GET, ['room_mode' => 'auto', 'page' => 1]);
                    unset($autoSwitchKS['rooms']);
                    $suggestedRoomsKS = max(2, (int)ceil($demand['total_guests'] / 4));
                    $splitKS = array_merge($_GET, ['room_mode' => 'manual', 'rooms' => $suggestedRoomsKS, 'page' => 1]);
                ?>
                <div class="no-results">
                    <div class="no-results__icon"><i class="fa-solid fa-hotel"></i></div>
                    <h3>Không tìm thấy khách sạn đáp ứng trực tiếp "<?= e($demand['summary_label']) ?>"</h3>
                    <p>Hãy thử chuyển sang Tự đề xuất phòng, tăng số phòng hoặc gửi yêu cầu đặt phòng đoàn.</p>
                    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                        <?php if ($activeRadiusKm !== null && !empty($destState['has_destination'])):
                            $nextRadKS = match((int)$activeRadiusKm) { 5 => 10, 10 => 20, 20 => 50, default => 'all' };
                            $nextLblKS = $nextRadKS === 'all' ? 'Toàn quốc' : ($nextRadKS . ' km');
                            $expandRadKS = array_merge($_GET, ['radius' => $nextRadKS, 'page' => 1]);
                        ?>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($expandRadKS)) ?>" class="btn btn-primary">
                            <i class="fa-solid fa-expand"></i> Mở rộng tìm kiếm (<?= e($nextLblKS) ?>)
                        </a>
                        <?php endif; ?>
                        <?php if ($demand['room_mode'] === 'manual'): ?>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($autoSwitchKS)) ?>" class="btn btn-primary">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Tự đề xuất phòng
                        </a>
                        <a href="<?= e(BASE_URL . 'khach-san.php?' . http_build_query($splitKS)) ?>" class="btn btn-outline-primary">
                            Thử chia thành <?= $suggestedRoomsKS ?> phòng
                        </a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-outline-primary">
                            <i class="fa-solid fa-rotate-left"></i> Xóa bộ lọc
                        </a>
                    </div>
                </div>
                <?php endif; ?>

            </div><!-- /.hotel-results -->

        </div><!-- /.hotel-list-layout -->
    </div><!-- /.container -->
</section><!-- /.hotel-list-section -->

<?php
$mapHotelsPayload = [];
foreach (($mapSourceRows ?? $ketQua) as $mk) {
    $mLat = (float)($mk['Vi_Do'] ?? 0);
    $mLng = (float)($mk['Kinh_Do'] ?? 0);
    if ($mLat < 8.0 || $mLat > 24.0 || $mLng < 102.0 || $mLng > 110.0) continue;
    $mParams = appendDestinationParamsToArray($demand['url_params'], $destState);
    $mParams['id'] = (int)$mk['Ma_Khach_San'];
    $mPrice = (float)($mk['Gia_Thap_Nhat'] ?? 0);
    $mPriceVerified = (($mk['Trang_Thai'] ?? '') === 'active') && $mPrice > 0;
    $mDistText = (($mk['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && !empty($mk['Nhan_Khoang_Cach']))
        ? (string)$mk['Nhan_Khoang_Cach']
        : '';
    $mapHotelsPayload[] = [
        'id'            => (int)$mk['Ma_Khach_San'],
        'name'          => (string)$mk['Ten_Khach_San'],
        'shortName'     => mb_strimwidth((string)$mk['Ten_Khach_San'], 0, 22, '…', 'UTF-8'),
        'address'       => (string)($mk['Dia_Chi'] ?? ''),
        'city'          => (string)($mk['Ten_Tinh_Thanh'] ?? ''),
        'lat'           => $mLat,
        'lng'           => $mLng,
        'price'         => $mPrice,
        'priceText'     => $mPrice > 0 ? number_format($mPrice, 0, ',', '.') . ' ₫/đêm' : 'Giá cần xác nhận',
        'priceVerified' => $mPriceVerified,
        'distanceText'  => $mDistText,
        'image'         => imageUrlKhachSan($mk['Anh_Chinh'] ?? null, $mk['Ten_Khach_San'] ?? '', $mk['Ten_Tinh_Thanh'] ?? '', $mk['Loai_Hinh'] ?? ''),
        'url'           => BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($mParams) . '#rooms',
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

    if (window.BookingOneMap) {
        window.BookingOneMap.initListingMap({
            hotels: <?= json_encode($mapHotelsPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>,
            openOnLoad: <?= (!empty($_GET['open_map']) || !empty($_GET['near_me'])) ? 'true' : 'false' ?>,
            userLocation: <?= (!empty($destState['has_destination']) && !empty($destState['valid'])) ? json_encode([
                'lat' => (float)$destState['dest_lat'],
                'lng' => (float)$destState['dest_lng'],
                'label' => (string)($destState['dest_place'] ?: 'Vị trí của tôi'),
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) : 'null' ?>
        });
    }
})();
</script>

<?php include 'includes/footer.php'; ?>
