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

// ── Nhận tham số GET ─────────────────────────────────────────────────────────
$destState      = resolveCustomerDestination($_GET);
$todayIso       = boToday();
$defaultStay    = boDefaultStayDates($todayIso, 0, 1); // Mặc định động: hôm nay -> ngày mai
$rawGetCheckin  = is_scalar($_GET['checkin'] ?? null) ? trim((string)$_GET['checkin']) : '';
$rawGetCheckout = is_scalar($_GET['checkout'] ?? null) ? trim((string)$_GET['checkout']) : '';
$boUsingDefaultDates = ($rawGetCheckin === '' && $rawGetCheckout === '');

$demandSrc = $_GET;
if ($boUsingDefaultDates) {
    $demandSrc['checkin']  = $defaultStay['checkin'];
    $demandSrc['checkout'] = $defaultStay['checkout'];
}
$demand = parseSearchDemand($demandSrc);
$demand['using_default_dates'] = $boUsingDefaultDates;

if (!$boUsingDefaultDates) {
    $stayDateCheck = boValidateStayDateRange($rawGetCheckin, $rawGetCheckout, false, $todayIso);
    // Loại bỏ thông báo lỗi ngày thô YYYY-MM-DD từ parseSearchDemand và thay bằng kiểm tra lịch chuẩn hóa dd/mm/yyyy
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

$keyword       = trim($_GET['keyword']       ?? '');
$checkin       = $demand['checkin'];
$checkout      = $demand['checkout'];
$displayCheckin  = boParseIsoDate($checkin) ? $checkin : $defaultStay['checkin'];
$displayCheckout = (boParseIsoDate($checkout) && $checkout > $displayCheckin)
    ? $checkout
    : (string)boAddDays($displayCheckin, 1);
$minCheckoutIso  = (string)boAddDays($displayCheckin >= $todayIso ? $displayCheckin : $todayIso, 1);
$guests        = $demand['adults'];
$children      = $demand['children'];
$rooms         = $demand['rooms'] ?? 1;
$tinhThanhId   = (int)($_GET['tinh_thanh_id'] ?? 0);
$cityParam     = trim((string)($_GET['city'] ?? ''));
if ($tinhThanhId <= 0 && $cityParam !== '' && !in_array(mb_strtolower($cityParam, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc'], true)) {
    $cityScope = resolveDestinationKeywordScope($db, $cityParam);
    if ((int)($cityScope['matched_tinh_id'] ?? 0) > 0) {
        $tinhThanhId = (int)$cityScope['matched_tinh_id'];
    } elseif ($keyword === '') {
        $keyword = $cityParam;
    }
}
$loaiHinh      = trim($_GET['loai_hinh']     ?? '');
$minPrice      = (int)($_GET['min_price']    ?? 0);
$maxPrice      = (int)($_GET['max_price']    ?? 0);
$stars         = (int)($_GET['stars']        ?? 0);
$soSao         = (int)($_GET['so_sao']       ?? 0);   // alias từ ptypes
$datNgayOnly   = !empty($_GET['dat_ngay']) || !empty($_GET['co_the_dat']);
$isNearMe      = !empty($_GET['near_me']) || (($destState['dest_source'] ?? '') === 'geolocation');
$hasExplicitSort = isset($_GET['sort']) && trim((string)$_GET['sort']) !== '';
$sortBy        = $hasExplicitSort
    ? trim((string)$_GET['sort'])
    : (($isNearMe || (!empty($destState['has_destination']) && !empty($destState['valid']))) ? 'khoang_cach' : 'de_xuat');
$activeRadiusKm = resolveRadiusParam($_GET, $isNearMe);

$hasDateFilter = $demand['date_valid'];
$soDem         = $demand['nights'];

$soSaoFilter = $stars ?: $soSao;

// ── Lấy danh sách loại hình lưu trú & tiện nghi khách sạn từ MySQL ──────────
$danhSachLoai = $db->query("
    SELECT DISTINCT Loai_Hinh
    FROM   KHACHSAN
    WHERE  Trang_Thai IN ('active', 'reference')
      AND  COALESCE(An_Danh_Muc_Chinh, 0) = 0
      AND  Loai_Hinh IN ('Khách sạn','Resort','Homestay','Biệt thự','Căn hộ')
    ORDER  BY Loai_Hinh
")->fetchAll(PDO::FETCH_COLUMN);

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
            // Tiện nghi không tồn tại trong DB -> ép điều kiện không khớp
            $selectedAmenityIds[] = -1;
        }
    }
}
$selectedAmenityIds = array_values(array_unique($selectedAmenityIds));

// ── Lấy danh sách tỉnh/thành cho sidebar ─────────────────────────────────────
$stmtTinh = $db->prepare("
    SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh
    FROM   TINH_THANH
    WHERE  Trang_Thai = 'active'
    ORDER  BY Ten_Tinh_Thanh
");
$stmtTinh->execute();
$danhSachTinh = $stmtTinh->fetchAll();

// ── Build query tìm kiếm ─────────────────────────────────────────────────────
$where  = ["k.Trang_Thai IN ('active', 'reference')"];
if (empty($_GET['include_hidden_demo']) || !function_exists('canAccessOperations') || !canAccessOperations()) {
    $where[] = "COALESCE(k.An_Danh_Muc_Chinh, 0) = 0";
    $where[] = "EXISTS (SELECT 1 FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active')";
}
$params = [];
if ($datNgayOnly) {
    $where[] = buildBookableNowSqlFilter($demand, $rooms, $guests, $children, $params);
}

// Keyword: tách biệt phạm vi đô thị (17 KS TP.HCM) và ĐVHC mới (26 KS khi expand_dvhc=1), không tự gộp
$kwScope = resolveDestinationKeywordScope($db, $keyword);
$expandDvhc = ($_GET['expand_dvhc'] ?? '') === '1';
if ($keyword !== '') {
    if ($expandDvhc && (int)$kwScope['matched_dvhc_id'] > 0) {
        $where[]            = "tt.Ma_DVHC = :kw_dvhc";
        $params[':kw_dvhc'] = (int)$kwScope['matched_dvhc_id'];
    } elseif ((int)$kwScope['matched_tinh_id'] > 0) {
        $where[]            = "k.Ma_Tinh_Thanh = :kw_tinh";
        $params[':kw_tinh'] = (int)$kwScope['matched_tinh_id'];
    } else {
        $where[]         = "(k.Ten_Khach_San LIKE :kw OR k.Dia_Chi LIKE :kw2 OR tt.Ten_Tinh_Thanh LIKE :kw3)";
        $params[':kw']   = '%' . $keyword . '%';
        $params[':kw2']  = '%' . $keyword . '%';
        $params[':kw3']  = '%' . $keyword . '%';
    }
}

// Tỉnh/thành
if ($tinhThanhId > 0) {
    $where[]              = "k.Ma_Tinh_Thanh = :tinh";
    $params[':tinh']      = $tinhThanhId;
}

// Loại hình
if ($loaiHinh !== '') {
    $where[]              = "k.Loai_Hinh = :loai";
    $params[':loai']      = $loaiHinh;
}

// Số sao
if ($soSaoFilter > 0) {
    $where[]              = "k.So_Sao = :sao";
    $params[':sao']       = $soSaoFilter;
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

// Tách lọc SQL theo điểm đến khỏi phân bổ sức chứa & tồn phòng để hỗ trợ tự đề xuất phòng,
// tổ hợp nhiều loại phòng và phân nhóm A/B/C/D (không loại 144 khách sạn công khai chỉ vì thiếu tồn phòng).
$hasAvailFilter = empty($demand['errors']);
if (!empty($demand['errors'])) {
    $where[] = "1 = 0";
}

// Khoảng giá: chỉ lọc SQL bằng MIN khi chưa chọn ngày checkin/checkout;
// khi đã chọn ngày, lọc chính xác theo giá trung bình/đêm của kỳ lưu trú từ GIA_PHONG.
$havingPrice = '';
if (!$hasAvailFilter) {
    if ($minPrice > 0 && $maxPrice > 0) {
        $havingPrice          = "HAVING Gia_Thap_Nhat BETWEEN :minp AND :maxp";
        $params[':minp']      = $minPrice;
        $params[':maxp']      = $maxPrice;
    } elseif ($minPrice > 0) {
        $havingPrice          = "HAVING Gia_Thap_Nhat >= :minp";
        $params[':minp']      = $minPrice;
    } elseif ($maxPrice > 0) {
        $havingPrice          = "HAVING Gia_Thap_Nhat <= :maxp";
        $params[':maxp']      = $maxPrice;
    }
}

// Sắp xếp
$orderBy = match($sortBy) {
    'gia_tang'   => "(k.Trang_Thai = 'active' AND Gia_Thap_Nhat > 0) DESC, Gia_Thap_Nhat ASC",
    'gia_giam'   => "(k.Trang_Thai = 'active' AND Gia_Thap_Nhat > 0) DESC, Gia_Thap_Nhat DESC",
    'danh_gia'   => 'k.Diem_Danh_Gia DESC',
    'sao_giam'   => 'k.So_Sao DESC',
    default      => "(k.Trang_Thai = 'active') DESC, k.Noi_Bat DESC, k.So_Sao DESC, k.Diem_Danh_Gia DESC",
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
    $havingPrice
    ORDER BY $orderBy
";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$ketQua = $stmt->fetchAll();

// Đánh giá sức chứa, phân bổ phòng & phân loại A/B/C/D bằng 1 truy vấn bulk LOAI_PHONG (không N+1)
$excludedGroupD = [];
$tierCounts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
if (!empty($ketQua)) {
    $hotelIds = array_column($ketQua, 'Ma_Khach_San');
    $roomsByHotel = bulkFetchHotelRoomTypes($db, $hotelIds);
    $matchedHotels = [];

    foreach ($ketQua as $ksRow) {
        $hid = (int)$ksRow['Ma_Khach_San'];
        $eval = evaluateHotelForDemand($db, $ksRow, $roomsByHotel[$hid] ?? [], $demand);
        $tierCounts[$eval['tier']] = ($tierCounts[$eval['tier']] ?? 0) + 1;
        $ksRow['_demand_eval'] = $eval;

        if ($eval['tier'] === 'D') {
            $excludedGroupD[] = $ksRow;
            continue;
        }
        if ($minPrice > 0 && ($eval['display_price'] <= 0 || $eval['display_price'] < $minPrice)) {
            continue;
        }
        if ($maxPrice > 0 && $eval['display_price'] > 0 && $eval['display_price'] > $maxPrice) {
            continue;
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

    // Helper lấy giá thực tế > 0 để sắp xếp gia_tang / gia_giam (khách sạn chưa có giá / reference luôn xếp sau)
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

    // Xếp hạng ưu tiên Nhóm A -> Nhóm B -> Nhóm C (nếu sort mặc định de_xuat), hoặc theo giá thực tế
    $tierOrder = ['A' => 1, 'B' => 2, 'C' => 3];
    if ($sortBy === 'de_xuat') {
        usort($matchedHotels, static function ($a, $b) use ($tierOrder) {
            $ta = $tierOrder[$a['_demand_eval']['tier'] ?? 'C'] ?? 9;
            $tb = $tierOrder[$b['_demand_eval']['tier'] ?? 'C'] ?? 9;
            if ($ta !== $tb) return $ta <=> $tb;
            return 0;
        });
    } elseif ($sortBy === 'gia_tang') {
        usort($matchedHotels, static function ($a, $b) use ($getEffectiveSortPrice) {
            $pa = $getEffectiveSortPrice($a);
            $pb = $getEffectiveSortPrice($b);
            $hasA = $pa > 0;
            $hasB = $pb > 0;
            if ($hasA !== $hasB) {
                return $hasA ? -1 : 1;
            }
            if ($hasA && $hasB && $pa != $pb) {
                return $pa <=> $pb;
            }
            $actA = (($a['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            $actB = (($b['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            if ($actA !== $actB) return $actA <=> $actB;
            return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
        });
    } elseif ($sortBy === 'gia_giam') {
        usort($matchedHotels, static function ($a, $b) use ($getEffectiveSortPrice) {
            $pa = $getEffectiveSortPrice($a);
            $pb = $getEffectiveSortPrice($b);
            $hasA = $pa > 0;
            $hasB = $pb > 0;
            if ($hasA !== $hasB) {
                return $hasA ? -1 : 1;
            }
            if ($hasA && $hasB && $pa != $pb) {
                return $pb <=> $pa;
            }
            $actA = (($a['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            $actB = (($b['Trang_Thai'] ?? '') === 'active') ? 0 : 1;
            if ($actA !== $actB) return $actA <=> $actB;
            return ((int)($b['So_Sao'] ?? 0)) <=> ((int)($a['So_Sao'] ?? 0));
        });
    }
    $ketQua = prioritizeExactHotelNameMatches($matchedHotels, $keyword);
}

$ketQua = attachAndSortHotelsByDistance($ketQua, $destState, $sortBy === 'khoang_cach', 2);

// [BC173 Priority 6] Loại bỏ hiển thị khoảng cách chính xác giả tạo (VD: 0.0 km tâm tỉnh) cho khách sạn có Toa_Do_Uoc_Luong = 1
$estimatedCoordHotelsCount = 0;
foreach ($ketQua as &$estH) {
    if ((int)($estH['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
        $estimatedCoordHotelsCount++;
        $estH['Trang_Thai_Khoang_Cach']    = 'estimated_centroid';
        $estH['Khoang_Cach_Km']            = null;
        $estH['Khoang_Cach_Duong_Thang_Km']= null;
        $estH['Khoang_Cach_Duong_Bo_Km']   = null;
        $estH['Nhan_Khoang_Cach']          = 'Vị trí ước lượng theo khu vực';
        $estH['Ghi_Chu_Khoang_Cach']       = 'Tọa độ ước lượng theo trung tâm tỉnh/khu vực — không tính khoảng cách chính xác.';
    }
}
unset($estH);

// Khi sắp xếp theo khoảng cách: luôn đặt các khách sạn có tọa độ xác thực lên trước, tọa độ ước lượng / thiếu tọa độ xuống sau
if ($sortBy === 'khoang_cach' && !empty($destState['has_destination']) && !empty($destState['valid'])) {
    $verifiedDistHotels = [];
    $nonVerifiedDistHotels = [];
    foreach ($ketQua as $hDist) {
        if (($hDist['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && $hDist['Khoang_Cach_Km'] !== null) {
            $verifiedDistHotels[] = $hDist;
        } else {
            $nonVerifiedDistHotels[] = $hDist;
        }
    }
    usort($verifiedDistHotels, static fn(array $a, array $b): int => (float)$a['Khoang_Cach_Km'] <=> (float)$b['Khoang_Cach_Km']);
    $ketQua = array_merge($verifiedDistHotels, $nonVerifiedDistHotels);
}

$excludedEstimatedInRadius = 0;
if ($activeRadiusKm !== null) {
    foreach ($ketQua as $chkEst) {
        if ((int)($chkEst['Toa_Do_Uoc_Luong'] ?? 0) === 1) {
            $excludedEstimatedInRadius++;
        }
    }
    $ketQua = filterHotelsByRadius($ketQua, $destState, $activeRadiusKm);
    $tierCounts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
    foreach ($ketQua as $rItem) {
        $tKey = $rItem['_demand_eval']['tier'] ?? 'B';
        $tierCounts[$tKey] = ($tierCounts[$tKey] ?? 0) + 1;
    }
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
    'checkin'            => $checkin,
    'checkout'           => $checkout,
    'adults'             => $guests,
    'children'           => $children,
    'rooms'              => $rooms,
    'max_price'          => $maxPrice,
    'city'               => $aiCityFilter,
    'dest_lat'           => $destState['dest_lat'] ?? null,
    'dest_lng'           => $destState['dest_lng'] ?? null,
    'radius_km'          => $activeRadiusKm,
    'required_amenities' => $selectedAmenityIds,
    'sort_by'            => $sortBy,
]);
$ketQua = $aiEnrichRes['hotels'];
$aiSearchSource = $aiEnrichRes['source'] ?? 'fallback';
$tongKetQua = count($ketQua);

// Tính lại chính xác số lượng từng nhóm từ danh sách $ketQua sau tất cả các bộ lọc
// đảm bảo A + B + C === $tongKetQua dưới mọi bộ lọc (max_price, min_price, radius, ...)
$tierCounts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
foreach ($ketQua as $tkCountRow) {
    $tKey = (string)($tkCountRow['_demand_eval']['tier'] ?? 'B');
    if (!in_array($tKey, ['A', 'B', 'C'], true)) {
        $tKey = 'B';
    }
    $tierCounts[$tKey]++;
}

// Đồng bộ tóm tắt đánh giá hợp lệ sau lưu trú từ bảng DANHGIA (1 truy vấn gộp, 0 N+1)
if (!empty($ketQua)) {
    $tkRatingSummaries = boFetchHotelRatingSummaries($db, array_column($ketQua, 'Ma_Khach_San'));
    foreach ($ketQua as &$tkItemRow) {
        $hidKey = (int)($tkItemRow['Ma_Khach_San'] ?? 0);
        if (isset($tkRatingSummaries[$hidKey])) {
            $tkItemRow['_rating_summary'] = $tkRatingSummaries[$hidKey];
        }
    }
    unset($tkItemRow);
}

// [WR-SRCH-013] Khi tìm kiếm không có kết quả (hết phòng hoặc lọc quá chặt): truy vấn tối đa 4 khách sạn thay thế còn phòng trống thực tế (PHONG_TON > 0)
$searchAlternativeHotels = [];
if ($tongKetQua === 0 && empty($demand['errors'])) {
    try {
        $altTargetTinh = $tinhThanhId > 0 ? $tinhThanhId : (int)($kwScope['matched_tinh_id'] ?? 0);
        $stAltSrch = $db->prepare("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.So_Sao, k.Dia_Chi, k.Ma_Tinh_Thanh,
                   tt.Ten_Tinh_Thanh,
                   (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1 ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Chinh
            FROM   KHACHSAN k
            JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            JOIN   DOITAC dt     ON dt.Ma_Doi_Tac    = k.Ma_Doi_Tac
            WHERE  k.Trang_Thai = 'active'
              AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND  dt.Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND  dt.Duoc_Phep_Nhan_Booking = 1
            ORDER  BY (k.Ma_Tinh_Thanh = :same_tinh) DESC, k.So_Sao DESC, k.Ma_Khach_San ASC
            LIMIT  10
        ");
        $stAltSrch->execute([':same_tinh' => $altTargetTinh]);
        foreach ($stAltSrch->fetchAll(PDO::FETCH_ASSOC) as $sah) {
            if (count($searchAlternativeHotels) >= 4) break;
            $sahId = (int)$sah['Ma_Khach_San'];
            $stSahLp = $db->prepare("SELECT Ma_Loai_Phong, Ten_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = :hid AND Trang_Thai = 'active' ORDER BY Ma_Loai_Phong ASC");
            $stSahLp->execute([':hid' => $sahId]);
            $minSahPrice = null;
            $minSahAvail = 0;
            foreach ($stSahLp->fetchAll(PDO::FETCH_ASSOC) as $sLp) {
                $avS = checkRoomAvailability($db, (int)$sLp['Ma_Loai_Phong'], $checkin, $checkout, 1);
                if (!empty($avS['available'])) {
                    $prS = calculateMultiNightRoomPrice($db, (int)$sLp['Ma_Loai_Phong'], $checkin, $checkout, 1);
                    if (!empty($prS['ok'])) {
                        $pAvgS = (float)$prS['avg_nightly_price'];
                        if ($minSahPrice === null || $pAvgS < $minSahPrice) {
                            $minSahPrice = $pAvgS;
                            $minSahAvail = (int)$avS['min_available'];
                        }
                    }
                }
            }
            if ($minSahPrice !== null) {
                $altP = appendDestinationParamsToArray($demand['url_params'], $destState);
                $altP['id'] = $sahId;
                $searchAlternativeHotels[] = [
                    'hotel_id'  => $sahId,
                    'name'      => (string)$sah['Ten_Khach_San'],
                    'city'      => (string)$sah['Ten_Tinh_Thanh'],
                    'stars'     => (int)($sah['So_Sao'] ?? 0),
                    'image'     => imageUrlKhachSan($sah['Anh_Chinh'] ?? null, (string)$sah['Ten_Khach_San'], (string)$sah['Ten_Tinh_Thanh']),
                    'min_price' => $minSahPrice,
                    'min_avail' => $minSahAvail,
                    'url'       => BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($altP) . '#rooms',
                ];
            }
        }
    } catch (Throwable $e) {
        $searchAlternativeHotels = [];
    }
}

// Phân trang cho danh sách thẻ hiển thị (giữ nguyên toàn bộ $ketQua cho MapLibre payload)
$searchPerPage    = 20;
$searchTotalPages = max(1, (int)ceil($tongKetQua / $searchPerPage));
$searchPageNum    = max(1, min($searchTotalPages, (int)($_GET['page'] ?? 1)));
$searchOffset     = ($searchPageNum - 1) * $searchPerPage;
$ketQuaTrang      = array_slice($ketQua, $searchOffset, $searchPerPage);

// ── Page meta ─────────────────────────────────────────────────────────────────
$pageTitle = $keyword
    ? 'Tìm kiếm: ' . $keyword . ' – ' . SITE_NAME
    : 'Tìm kiếm khách sạn – ' . SITE_NAME;
$pageDesc  = 'Tìm kiếm và đặt phòng khách sạn phù hợp với chuyến đi của bạn.';

include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/css/listing-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/listing-tvlk.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/map-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/map-tvlk.css') ?>">
<style>
#customerDestPickerWrap #selectedDestBadge{display:inline-block;margin-top:3px;max-width:100%;white-space:normal;overflow-wrap:break-word;vertical-align:middle}
#customerDestPickerWrap .dest-map-picker-info{min-width:0;flex:1 1 200px}
#customerDestPickerWrap .dest-map-picker-actions{display:flex;flex-wrap:wrap;gap:6px;max-width:100%}
@media (max-width:480px){
  #customerDestPickerWrap .dest-map-picker-bar{flex-direction:column;align-items:stretch;gap:10px !important;padding:12px !important}
  #customerDestPickerWrap .dest-map-picker-info{flex:0 0 auto !important;width:100%}
  #customerDestPickerWrap .dest-map-picker-actions{width:100%;justify-content:flex-start}
}
.tvl-search-shell .search-field label{flex-wrap:wrap;row-gap:2px}
.tvl-search-utils{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:12px;padding-top:12px;border-top:1px solid #f1f5f9}
.tvl-search-utils .bo-nearme-bar{margin-top:0}
.tvl-search-utils .bo-nearme-fallback{flex:1 0 100%;width:100%}
.tvl-search-utils .dest-map-picker-wrap{margin-top:0 !important;flex:1 1 360px}
@media (max-width:768px){
  .tvl-search-utils{flex-direction:column;align-items:stretch}
  .tvl-search-utils .dest-map-picker-wrap{flex:1 1 auto;width:100%}
}
.bo-pagination{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-top:20px;padding:12px 16px;background:#fff;border:1px solid #e2e8f0;border-radius:12px}
.bo-pagination__info{font-size:13px;font-weight:600;color:#475569;white-space:nowrap}
.bo-pagination__links{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.bo-pagination__btn{display:inline-flex;align-items:center;justify-content:center;min-width:34px;height:34px;padding:0 11px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;color:#1e293b;font-size:13px;font-weight:600;text-decoration:none;transition:background .15s,border-color .15s,color .15s}
.bo-pagination__btn:hover{background:#eff6ff;border-color:#0194f3;color:#0264c8}
.bo-pagination__btn.is-active{background:#0194f3;border-color:#0194f3;color:#fff;pointer-events:none}
.bo-pagination__btn.is-disabled{opacity:.45;pointer-events:none;background:#f8fafc;color:#94a3b8}
.bo-pagination__dots{padding:0 4px;color:#94a3b8;font-size:13px;user-select:none}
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
            <a href="<?= BASE_URL ?>tim-kiem.php">Tìm kiếm khách sạn</a>
            <?php if ($selectedTinhName !== ''): ?>
            <span>/</span>
            <span><?= e($selectedTinhName) ?></span>
            <?php elseif ($keyword !== ''): ?>
            <span>/</span>
            <span><?= e($keyword) ?></span>
            <?php endif; ?>
        </nav>
        <div class="listing-page-heading">
            <?php $headingPlace = $keyword !== '' ? $keyword : $selectedTinhName; ?>
            <h1><?= $headingPlace !== '' ? 'Khách sạn tại ' . e($headingPlace) : 'Tìm kiếm khách sạn' ?></h1>
            <p>Tìm chỗ nghỉ phù hợp với điểm đến, ngày lưu trú và số khách của bạn</p>
        </div>
        <div class="listing-search-card tvl-search-shell">
            <form class="listing-search-form" method="GET"
                  action="<?= BASE_URL ?>tim-kiem.php" id="searchFormListing" data-bo-stay-date-form="1">

                <!-- Điểm đến -->
                <div class="search-field">
                    <label for="ls_keyword">
                        <i class="fa-solid fa-magnifying-glass"></i> Điểm đến / Khách sạn
                    </label>
                    <input type="text" id="ls_keyword" name="keyword"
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
                    <label for="ls_checkin">
                        <i class="fa-regular fa-calendar"></i> <span style="white-space:nowrap">Nhận phòng</span>
                        <span data-bo-vn-date-for="ls_checkin" style="margin-left:auto;text-transform:none;letter-spacing:0;font-size:11px;font-weight:700;color:#0284c7;white-space:nowrap"><?= e(boFormatVnDate($displayCheckin)) ?></span>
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
                        <i class="fa-regular fa-calendar-check"></i> <span style="white-space:nowrap">Trả phòng</span>
                        <span data-bo-vn-date-for="ls_checkout" style="margin-left:auto;text-transform:none;letter-spacing:0;font-size:11px;font-weight:700;color:#0284c7;white-space:nowrap"><?= e(boFormatVnDate($displayCheckout)) ?></span>
                        <span id="lsNightsPill" data-bo-nights-badge="1" style="text-transform:none;letter-spacing:0;font-size:10.5px;font-weight:700;color:#0369a1;background:#e0f2fe;padding:1px 6px;border-radius:999px;white-space:nowrap"><?= max(1, boComputeNights($displayCheckin, $displayCheckout)) ?> đêm</span>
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
                <?php
                $pickerDemand = $demand;
                $pickerIdSuffix = 'LS';
                ob_start();
                include __DIR__ . '/includes/guest-room-picker.php';
                echo str_replace('Từ 0 đến 17 tuổi', 'Từ 0 đến 11 tuổi', (string)ob_get_clean());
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

    <!-- ── SIDEBAR BỘ LỌC ─────────────────────────────────────────────────── -->
    <div class="filter-drawer-backdrop" id="filterDrawerBackdrop"></div>
    <aside class="filter-sidebar" id="filterSidebar">
        <div class="filter-drawer-head">
            <strong style="font-size:16px;color:#0f172a"><i class="fa-solid fa-sliders" style="color:#0284c7"></i> Bộ lọc tìm kiếm</strong>
            <button type="button" class="filter-drawer-close" id="btnCloseFilterDrawer" aria-label="Đóng bộ lọc">&times;</button>
        </div>
        <form method="GET" action="<?= BASE_URL ?>tim-kiem.php" id="filterForm">
            <!-- Giữ lại các param tìm kiếm & tọa độ điểm đến -->
            <input type="hidden" name="keyword"     value="<?= e($keyword) ?>">
            <input type="hidden" name="checkin"     value="<?= e($checkin) ?>">
            <input type="hidden" name="checkout"    value="<?= e($checkout) ?>">
            <input type="hidden" name="children"    value="<?= (int)$children ?>">
            <input type="hidden" name="room_mode"   value="<?= e((string)$demand['room_mode']) ?>">
            <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
            <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
            <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
            <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">

            <?php
            $resetParams = [
                'keyword'  => $keyword,
                'checkin'  => $checkin,
                'checkout' => $checkout,
                'guests'   => $guests,
                'rooms'    => $rooms,
            ];
            $resetParams = appendDestinationParamsToArray($resetParams, $destState);
            ?>
            <div class="filter-header">
                <h3><i class="fa-solid fa-sliders"></i> Bộ lọc</h3>
                <a href="<?= BASE_URL . 'tim-kiem.php?' . http_build_query($resetParams) ?>"
                   class="filter-reset"><i class="fa-solid fa-rotate-left fa-xs"></i> Xóa lọc</a>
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
            $activeChips = buildActiveFilterChips('tim-kiem.php', $_GET, [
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

            <!-- Loại hình lưu trú -->
            <?php if (!empty($danhSachLoai)): ?>
            <details class="tvl-acc" open>
                <summary class="tvl-acc__sum">
                    <span><i class="fa-solid fa-building" style="color:#0194f3;margin-right:6px"></i>Loại hình lưu trú</span>
                    <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
                </summary>
                <div class="tvl-acc__body">
                    <label class="filter-radio <?= $loaiHinh === '' ? 'filter-radio--active' : '' ?>">
                        <input type="radio" name="loai_hinh" value="" <?= $loaiHinh === '' ? 'checked' : '' ?>>
                        <span>Tất cả</span>
                    </label>
                    <?php foreach ($danhSachLoai as $lh): ?>
                    <label class="filter-radio <?= $loaiHinh === $lh ? 'filter-radio--active' : '' ?>">
                        <input type="radio" name="loai_hinh" value="<?= e($lh) ?>" <?= $loaiHinh === $lh ? 'checked' : '' ?>>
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

            <!-- Tiện nghi & Đặc điểm -->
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
                        'de_xuat'     => ['label'=>'Phù hợp nhất',       'icon'=>'fa-solid fa-ranking-star'],
                        'khoang_cach' => ['label'=>'Gần điểm đến nhất',   'icon'=>'fa-solid fa-location-crosshairs'],
                        'sao_giam'    => ['label'=>'Số sao cao nhất',    'icon'=>'fa-solid fa-crown'],
                    ];
                    foreach ($sortOptions as $val => $opt): ?>
                    <label class="filter-radio <?= $sortBy === $val ? 'filter-radio--active' : '' ?>">
                        <input type="radio" name="sort" value="<?= $val ?>"
                               <?= $sortBy === $val ? 'checked' : '' ?>>
                        <span><i class="<?= $opt['icon'] ?>" style="width:14px;color:#94a3b8"></i> <?= $opt['label'] ?></span>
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

    <!-- ── KẾT QUẢ ─────────────────────────────────────────────────────────── -->
    <div class="hotel-results">
        <div class="mobile-filter-bar">
            <button type="button" class="btn-filter-drawer" id="btnOpenFilterDrawer">
                <i class="fa-solid fa-sliders" style="color:#0284c7"></i> Bộ lọc<?= !empty($activeChips) ? ' (' . count($activeChips) . ')' : '' ?>
            </button>
            <a href="<?= BASE_URL . 'tim-kiem.php?' . http_build_query($resetParams) ?>" style="font-size:13px;font-weight:700;color:#0284c7;text-decoration:none">Xóa lọc</a>
        </div>

        <!-- Topbar: sort -->
        <div class="results-topbar results-topbar--sort-only">
            <div class="results-heading">
                <h2>
                    <?php if ($keyword): ?>
                    Kết quả cho "<em><?= e($keyword) ?></em>"
                    <?php else: ?>
                    Tất cả khách sạn
                    <?php endif; ?>
                </h2>
                <p>Tìm thấy <strong><?= $tongKetQua ?></strong> khách sạn cho <strong><?= e($demand['summary_label']) ?></strong>
                <?php if ($tongKetQua > 0):
                    $tierParts = [];
                    if (!empty($tierCounts['A'])) $tierParts[] = $tierCounts['A'] . ' có phòng xác minh';
                    if (!empty($tierCounts['B'])) $tierParts[] = $tierCounts['B'] . ' Cần xác nhận phòng';
                    if (!empty($tierCounts['C'])) $tierParts[] = $tierCounts['C'] . ' Chưa đủ dữ liệu · Cần tư vấn';
                    if (!empty($tierParts)):
                ?>
                (<span><?= e(implode(' · ', $tierParts)) ?></span>)
                <?php endif; endif; ?>
                <?php if ($demand['using_default_dates']): ?>
                · <span style="color:#475569;font-size:12.5px">Ngày mặc định: <?= e(boFormatVnDate($checkin)) ?> → <?= e(boFormatVnDate($checkout)) ?> (<?= $soDem ?> đêm)</span>
                <?php endif; ?>
                <?php if ((int)($kwScope['matched_tinh_id'] ?? 0) === 1): ?>
                <br><span style="font-size:12px;color:#0369a1">
                    <i class="fa-solid fa-map-pin fa-xs"></i>
                    <?php if ($expandDvhc):
                        $narrowParams = $_GET; unset($narrowParams['expand_dvhc']); $narrowParams['page'] = 1;
                    ?>
                    Phạm vi: <strong>Toàn ĐVHC TP. Hồ Chí Minh mới</strong> (gồm Bà Rịa - Vũng Tàu / Hồ Tràm).
                    <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($narrowParams)) ?>" style="text-decoration:underline;font-weight:700">Thu gọn về khu vực TP.HCM</a>
                    <?php else:
                        $expParams = $_GET; $expParams['expand_dvhc'] = '1'; $expParams['page'] = 1;
                    ?>
                    Phạm vi: <strong>Khu vực đô thị TP. Hồ Chí Minh</strong> (không gộp Hồ Tràm / Vũng Tàu).
                    <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($expParams)) ?>" style="text-decoration:underline;font-weight:700">Mở rộng theo ĐVHC mới</a>
                    <?php endif; ?>
                </span>
                <?php endif; ?>
                </p>
            </div>
            <div class="results-sort">
                <div class="tvl-sort-pills" aria-label="Sắp xếp nhanh">
                    <?php
                    $quickSortMap = [
                        'de_xuat'  => 'Đề xuất',
                        'gia_tang' => 'Giá thấp → cao',
                        'danh_gia' => 'Đánh giá cao',
                        'sao_giam' => 'Số sao',
                    ];
                    foreach ($quickSortMap as $qVal => $qLbl):
                        $qParams = $_GET;
                        unset($qParams['dest_lat'], $qParams['dest_lng'], $qParams['dest_place'], $qParams['dest_source'], $qParams['page']);
                        $qParams = appendDestinationParamsToArray($qParams, $destState);
                        $qParams['sort'] = $qVal;
                        $qUrl = BASE_URL . 'tim-kiem.php?' . http_build_query($qParams);
                    ?>
                    <a href="<?= e($qUrl) ?>" class="tvl-sort-pill <?= $sortBy === $qVal ? 'is-active' : '' ?>"><?= e($qLbl) ?></a>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn-map-results" id="btnOpenResultsMap" aria-controls="customerDestMapPanel">
                    <i class="fa-solid fa-map-location-dot"></i> Xem bản đồ
                </button>
                <select data-nav-select="1" class="sort-select">
                    <?php
                    $sortOptions = [
                        'de_xuat'     => 'Đề xuất',
                        'khoang_cach' => 'Gần điểm đến nhất',
                        'gia_tang'    => 'Giá thấp → cao',
                        'gia_giam'    => 'Giá cao → thấp',
                        'danh_gia'    => 'Điểm đánh giá',
                        'sao_giam'    => 'Số sao',
                    ];
                    foreach ($sortOptions as $val => $lbl):
                        $getSort = $_GET;
                        unset($getSort['dest_lat'], $getSort['dest_lng'], $getSort['dest_place'], $getSort['dest_source'], $getSort['page']);
                        $getSort = appendDestinationParamsToArray($getSort, $destState);
                        $getSort['sort'] = $val;
                        $url = BASE_URL . 'tim-kiem.php?' . http_build_query($getSort);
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
            <a href="<?= BASE_URL . 'tim-kiem.php?' . http_build_query($resetParams) ?>" class="tvl-chip-clear">Xóa tất cả</a>
        </div>
        <?php endif; ?>

        <?php if (!empty($demand['errors']) || !empty($demand['warnings'])): ?>
        <div style="margin-bottom:14px;display:flex;flex-direction:column;gap:8px">
            <?php if (!empty($demand['errors'])): ?>
            <div class="alert alert-danger" style="padding:10px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px">
                <i class="fa-solid fa-circle-exclamation"></i> <?= e(implode(' ', $demand['errors'])) ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($demand['warnings'])): ?>
            <div class="alert alert-warning" style="padding:10px 14px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:13px">
                <i class="fa-solid fa-triangle-exclamation"></i> <?= e(implode(' ', $demand['warnings'])) ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($destState['has_destination']) && !empty($destState['valid'])): ?>
        <div class="bo-radius-bar" id="boRadiusBar" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px;padding:10px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;font-size:12.5px">
            <span style="font-weight:700;color:#0f172a"><i class="fa-solid fa-bullseye" style="color:#0194f3"></i> Bán kính (<?= (defined('GOOGLE_MAPS_API_KEY') && GOOGLE_MAPS_API_KEY !== '') ? 'Google Routes' : 'Khoảng cách đường thẳng' ?>):</span>
            <?php
            $radiusChoices = [5 => '5 km', 10 => '10 km', 20 => '20 km', 50 => '50 km', 'all' => 'Toàn quốc'];
            foreach ($radiusChoices as $rVal => $rLbl):
                $isAct = ($rVal === 'all' && $activeRadiusKm === null) || ($rVal !== 'all' && $activeRadiusKm !== null && (int)$activeRadiusKm === (int)$rVal);
                $rParams = $_GET;
                unset($rParams['page']);
                $rParams['radius'] = $rVal;
                $rParams['sort'] = 'khoang_cach';
                $rHref = BASE_URL . 'tim-kiem.php?' . http_build_query($rParams);
            ?>
            <a href="<?= e($rHref) ?>" style="padding:4px 11px;border-radius:999px;text-decoration:none;font-weight:700;border:1.5px solid <?= $isAct ? '#0194f3' : '#cbd5e1' ?>;background:<?= $isAct ? '#0194f3' : '#fff' ?>;color:<?= $isAct ? '#fff' : '#334155' ?>"><?= e($rLbl) ?></a>
            <?php endforeach; ?>
            <?php if ($activeRadiusKm !== null && $excludedEstimatedInRadius > 0): ?>
            <span style="font-size:11.8px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;padding:3px 9px;border-radius:999px" data-excluded-estimated-radius="<?= (int)$excludedEstimatedInRadius ?>">
                <i class="fa-solid fa-location-crosshairs"></i> Không tính <?= (int)$excludedEstimatedInRadius ?> cơ sở có tọa độ ước lượng khu vực vào lọc bán kính chính xác
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Danh sách kết quả -->
        <?php if (!empty($ketQua)): ?>
        <div class="tvl-split-wrap" id="tvlSplitWrap">
        <div class="hotel-list">
            <?php foreach ($ketQuaTrang as $ks):
                $isEstCard = ((int)($ks['Toa_Do_Uoc_Luong'] ?? 0) === 1);
                if ($isEstCard) {
                    ob_start();
                    include __DIR__ . '/includes/hotel-card.php';
                    $hCardHtml = (string)ob_get_clean();
                    $estBadgeHtml = '<div class="tvl-hcard__est-coord" data-estimated-coords="1" style="margin-top:4px;display:inline-flex;align-items:center;gap:5px;width:fit-content;padding:2px 8px;border-radius:6px;background:#fef3c7;border:1px solid #fcd34d;color:#92400e;font-size:11.5px;font-weight:700"><i class="fa-solid fa-location-crosshairs"></i> Vị trí ước lượng theo khu vực</div>';
                    $locPos = strpos($hCardHtml, '<div class="tvl-hcard__loc">');
                    if ($locPos !== false) {
                        $locClose = strpos($hCardHtml, '</div>', $locPos);
                        if ($locClose !== false) {
                            $hCardHtml = substr_replace($hCardHtml, '</div>' . "\n        " . $estBadgeHtml, $locClose, 6);
                        }
                    }
                    echo $hCardHtml;
                } else {
                    include __DIR__ . '/includes/hotel-card.php';
                }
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
            <span class="bo-pagination__info">Trang <?= $searchPageNum ?> / <?= $searchTotalPages ?> (<?= $tongKetQua ?> khách sạn)</span>
            <div class="bo-pagination__links">
                <a href="<?= $searchPageNum > 1 ? e($buildPageUrl($searchPageNum - 1)) : '#' ?>"
                   class="bo-pagination__btn <?= $searchPageNum <= 1 ? 'is-disabled' : '' ?>"
                   aria-disabled="<?= $searchPageNum <= 1 ? 'true' : 'false' ?>">
                    <i class="fa-solid fa-chevron-left fa-xs" style="margin-right:4px"></i> Trước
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
                    Sau <i class="fa-solid fa-chevron-right fa-xs" style="margin-left:4px"></i>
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
        <div class="no-results" style="text-align:left;padding:28px;background:#fff;border-radius:14px;border:1px solid #e2e8f0">
            <div style="display:flex;align-items:flex-start;gap:14px;flex-wrap:wrap">
                <div class="no-results__icon" style="margin:0"><i class="fa-solid fa-hotel"></i></div>
                <div style="flex:1;min-width:260px">
                    <h3 style="margin:0 0 6px">Không tìm thấy khách sạn đáp ứng trực tiếp "<?= e($demand['summary_label']) ?>"</h3>
                    <?php if (!empty($excludedGroupD)): ?>
                    <p style="margin:0 0 12px;color:#475569">
                        Có <strong><?= count($excludedGroupD) ?></strong> khách sạn tại khu vực này nhưng không có hạng phòng đơn lẻ nào đủ sức chứa <?= (int)$demand['total_guests'] ?> khách trong <?= (int)($demand['rooms'] ?? 1) ?> phòng.
                    </p>
                    <?php else: ?>
                    <p style="margin:0 0 12px;color:#475569">Không có khách sạn nào khớp toàn bộ tiêu chí địa điểm/ngày/bộ lọc hiện tại.</p>
                    <?php endif; ?>
                    <div style="display:flex;gap:8px;flex-wrap:wrap">
                        <?php if ($activeRadiusKm !== null && !empty($destState['has_destination'])):
                            $nextRad = match((int)$activeRadiusKm) { 5 => 10, 10 => 20, 20 => 50, default => 'all' };
                            $nextLbl = $nextRad === 'all' ? 'Toàn quốc' : ($nextRad . ' km');
                            $expandRadParams = array_merge($_GET, ['radius' => $nextRad]);
                        ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($expandRadParams)) ?>" class="btn btn-primary">
                            <i class="fa-solid fa-expand"></i> Mở rộng tìm kiếm (<?= e($nextLbl) ?>)
                        </a>
                        <?php endif; ?>
                        <?php if ($demand['room_mode'] === 'manual'): ?>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($autoSwitchParams)) ?>" class="btn btn-primary">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Chuyển sang Tự đề xuất phòng
                        </a>
                        <a href="<?= e(BASE_URL . 'tim-kiem.php?' . http_build_query($splitRoomParams)) ?>" class="btn btn-outline-primary" style="border:1.5px solid #0194f3;color:#0264c8;padding:8px 14px;border-radius:8px;text-decoration:none;font-weight:700">
                            Thử chia thành <?= $suggestedRooms ?> phòng
                        </a>
                        <?php endif; ?>
                        <?php if ($demand['is_group_request']): ?>
                        <a href="<?= e(BASE_URL . 'lien-he.php') ?>" class="btn btn-outline-secondary" style="border:1.5px solid #ff5e1f;color:#ff5e1f;padding:8px 14px;border-radius:8px;text-decoration:none;font-weight:700">
                            <i class="fa-solid fa-people-group"></i> Gửi yêu cầu đặt phòng đoàn (<?= (int)$demand['total_guests'] ?> khách)
                        </a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>tim-kiem.php" class="btn btn-outline-secondary" style="border:1.5px solid #cbd5e1;color:#334155;padding:8px 14px;border-radius:8px;text-decoration:none;font-weight:600">
                            <i class="fa-solid fa-rotate-left"></i> Xóa bộ lọc
                        </a>
                    </div>
                </div>
            </div>
            <?php if (!empty($searchAlternativeHotels)): ?>
            <div id="boSearchAlternativesBox" style="margin-top:18px;padding-top:16px;border-top:1px dashed #cbd5e1">
                <div style="font-size:14px;font-weight:800;color:#0f172a;margin-bottom:10px;display:flex;align-items:center;gap:7px">
                    <i class="fa-solid fa-sparkles" style="color:#0284c7"></i>
                    <span>Gợi ý khách sạn thay thế còn phòng trống (<?= e(boFormatVnDate($checkin)) ?> → <?= e(boFormatVnDate($checkout)) ?>)</span>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
                    <?php foreach ($searchAlternativeHotels as $sahItem): ?>
                    <a href="<?= e($sahItem['url']) ?>" style="display:flex;gap:10px;align-items:center;padding:10px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;text-decoration:none;color:#0f172a">
                        <img src="<?= e($sahItem['image']) ?>" alt="<?= e($sahItem['name']) ?>" style="width:58px;height:58px;border-radius:8px;object-fit:cover;flex-shrink:0" loading="lazy">
                        <div style="min-width:0">
                            <div style="font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($sahItem['name']) ?></div>
                            <div style="font-size:11.5px;color:#475569"><?= e($sahItem['city']) ?> · Còn <?= (int)$sahItem['min_avail'] ?> phòng</div>
                            <div style="font-size:12.5px;font-weight:800;color:#ff5e1f">Từ <?= formatPrice($sahItem['min_price']) ?>/đêm</div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div><!-- /.hotel-results -->
</div><!-- /.hotel-list-layout -->
</div><!-- /.container -->
</section><!-- /.hotel-list-section -->

<?php
$mapHotelsPayload = [];
foreach ($ketQua as $mk) {
    $mLat = (float)($mk['Vi_Do'] ?? 0);
    $mLng = (float)($mk['Kinh_Do'] ?? 0);
    if ($mLat < 8.0 || $mLat > 24.0 || $mLng < 102.0 || $mLng > 110.0) continue;
    $mParams = appendDestinationParamsToArray($demand['url_params'], $destState);
    $mParams['id'] = (int)$mk['Ma_Khach_San'];
    $mPrice = (float)($mk['Gia_Thap_Nhat'] ?? 0);
    $mPriceVerified = (($mk['Trang_Thai'] ?? '') === 'active') && $mPrice > 0;
    $mCoordsEstimated = ((int)($mk['Toa_Do_Uoc_Luong'] ?? 0) === 1);
    $mDistText = $mCoordsEstimated
        ? 'Vị trí ước lượng theo khu vực'
        : ((($mk['Trang_Thai_Khoang_Cach'] ?? '') === 'valid' && !empty($mk['Nhan_Khoang_Cach']))
            ? (string)$mk['Nhan_Khoang_Cach']
            : '');
    $mapHotelsPayload[] = [
        'id'              => (int)$mk['Ma_Khach_San'],
        'name'            => (string)$mk['Ten_Khach_San'],
        'shortName'       => mb_strimwidth((string)$mk['Ten_Khach_San'], 0, 22, '…', 'UTF-8'),
        'address'         => (string)($mk['Dia_Chi'] ?? ''),
        'city'            => (string)($mk['Ten_Tinh_Thanh'] ?? ''),
        'lat'             => $mLat,
        'lng'             => $mLng,
        'coordsEstimated' => $mCoordsEstimated,
        'coordPrecision'  => (string)($mk['Muc_Do_Chinh_Xac_Toa_Do'] ?? 'chua_xac_minh'),
        'price'           => $mPrice,
        'priceText'       => $mPrice > 0 ? number_format($mPrice, 0, ',', '.') . ' ₫/đêm' : 'Giá cần xác nhận',
        'priceVerified'   => $mPriceVerified,
        'distanceText'    => $mDistText,
        'image'           => imageUrlKhachSan($mk['Anh_Chinh'] ?? null, $mk['Ten_Khach_San'] ?? '', $mk['Ten_Tinh_Thanh'] ?? '', $mk['Loai_Hinh'] ?? ''),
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
