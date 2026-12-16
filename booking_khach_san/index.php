<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
if (isLoggedIn()) {
    enforceForcePasswordChangeIfRequired();
}
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/travel-guide-functions.php';
require_once __DIR__ . '/includes/rating-functions.php';

$db = (new Database())->getConnection();
$tripCtx = function_exists('boUpdateTripContextFromRequest') ? boUpdateTripContextFromRequest($_GET) : [];
$destState = resolveCustomerDestination($_GET);
$pageTitle = 'Trang chủ - Khám phá & đặt phòng khách sạn tại Việt Nam';
$pageDesc  = 'Tìm kiếm và đặt phòng khách sạn, resort, homestay khắp Việt Nam cùng gợi ý thông minh trên BookingOne.';

$rawCheckin      = is_scalar($_GET['checkin'] ?? null) ? trim((string)$_GET['checkin']) : (string)($tripCtx['checkin'] ?? '');
$rawCheckout     = is_scalar($_GET['checkout'] ?? null) ? trim((string)$_GET['checkout']) : (string)($tripCtx['checkout'] ?? '');
$defaultCheckin  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawCheckin) ? $rawCheckin : date('Y-m-d', strtotime('+1 day'));
$defaultCheckout = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawCheckout) && $rawCheckout > $defaultCheckin)
    ? $rawCheckout
    : date('Y-m-d', strtotime($defaultCheckin . ' +1 day'));
$defaultGuests   = max(1, (int)($_GET['guests'] ?? ($_GET['adults'] ?? ($tripCtx['adults'] ?? 2))));
$defaultChildren = max(0, (int)($_GET['children'] ?? ($tripCtx['children'] ?? 0)));
$defaultRooms    = max(1, (int)($_GET['rooms']  ?? ($tripCtx['rooms'] ?? 1)));
$homeTripType    = (string)($tripCtx['trip_type'] ?? '');
$cardQueryParams = [
    'checkin'  => $defaultCheckin,
    'checkout' => $defaultCheckout,
    'guests'   => $defaultGuests,
    'rooms'    => $defaultRooms,
];
if ($defaultChildren > 0) $cardQueryParams['children'] = $defaultChildren;
if ($homeTripType !== '') $cardQueryParams['trip_type'] = $homeTripType;
$cardQuerySuffix = http_build_query($cardQueryParams);

// [Perf] Cache danh mục công khai trang chủ trong 300s theo ngày nhận phòng (tự xóa khi boInvalidateAiCache() chạy)
$homeCatalogCacheKey = 'home_catalog_v1|' . $defaultCheckin;
$homeCatalogCached = function_exists('boPerfCacheGet') ? boPerfCacheGet('home', $homeCatalogCacheKey, 300) : null;
if (is_array($homeCatalogCached) && isset($homeCatalogCached['allPublicHotels'], $homeCatalogCached['danhSachTinh'], $homeCatalogCached['cityTabs'], $homeCatalogCached['typeStatsMap'])) {
    $activePromos    = is_array($homeCatalogCached['activePromos'] ?? null) ? $homeCatalogCached['activePromos'] : [];
    $danhSachTinh    = $homeCatalogCached['danhSachTinh'];
    $cityTabs        = $homeCatalogCached['cityTabs'];
    $allPublicHotels = $homeCatalogCached['allPublicHotels'];
    $typeStatsMap    = $homeCatalogCached['typeStatsMap'];
    $allPublicHotelsById = [];
    foreach ($allPublicHotels as $pubHRow) {
        $allPublicHotelsById[(int)$pubHRow['Ma_Khach_San']] = $pubHRow;
    }
} else {

// Ưu đãi / Mã giảm giá thật đang có hiệu lực (tự ẩn nếu không có)
$activePromos = getActivePublicPromotionsForHome($db, 6);

// Điểm đến phổ biến
$stmtTinh = $db->prepare("
    SELECT tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh, tt.Slug,
           COALESCE(NULLIF(tt.Hinh_Anh, ''), (
               SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
               JOIN KHACHSAN k2 ON k2.Ma_Khach_San = a.Ma_Khach_San
               WHERE k2.Ma_Tinh_Thanh = tt.Ma_Tinh_Thanh AND k2.Trang_Thai IN ('active','reference') AND COALESCE(k2.An_Danh_Muc_Chinh,0)=0
               ORDER BY a.La_Anh_Chinh DESC, a.Thu_Tu_Hien_Thi ASC LIMIT 1
           )) AS Hinh_Anh,
           (SELECT COUNT(*) FROM KHACHSAN k WHERE k.Ma_Tinh_Thanh=tt.Ma_Tinh_Thanh AND k.Trang_Thai IN ('active','reference') AND COALESCE(k.An_Danh_Muc_Chinh,0)=0) AS So_KS
    FROM TINH_THANH tt
    WHERE tt.Trang_Thai = 'active'
    HAVING So_KS > 0
    ORDER BY So_KS DESC, tt.Ten_Tinh_Thanh ASC
    LIMIT 8
");
$stmtTinh->execute();
$danhSachTinh = $stmtTinh->fetchAll();

// Tab thành phố nổi bật
$stmtCityTabs = $db->query("
    SELECT tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh, COUNT(*) AS So_KS
    FROM KHACHSAN k
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE k.An_Danh_Muc_Chinh = 0 AND k.Trang_Thai IN ('active','reference')
    GROUP BY tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh
    ORDER BY So_KS DESC, tt.Ten_Tinh_Thanh ASC
    LIMIT 5
");
$cityTabs = $stmtCityTabs->fetchAll();

// Bulk-aggregated public catalog loader (0 N+1)
$baseHotels = $db->query("
    SELECT k.Ma_Khach_San, k.Ma_Tinh_Thanh, k.Ten_Khach_San, k.Slug, tt.Ten_Tinh_Thanh,
           k.So_Sao, k.Trang_Thai, k.Dia_Chi, k.Loai_Hinh, k.Noi_Bat
    FROM KHACHSAN k
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE k.An_Danh_Muc_Chinh = 0
      AND k.Trang_Thai IN ('active', 'reference')
      AND EXISTS (SELECT 1 FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active')
")->fetchAll();

$allPublicHotels = [];
$allPublicHotelsById = [];
if (!empty($baseHotels)) {
    $roomCountMap = [];
    foreach ($db->query("
        SELECT Ma_Khach_San, COUNT(*) AS So_Loai_Phong
        FROM LOAI_PHONG
        WHERE Trang_Thai = 'active'
        GROUP BY Ma_Khach_San
    ")->fetchAll() as $rcRow) {
        $roomCountMap[(int)$rcRow['Ma_Khach_San']] = (string)$rcRow['So_Loai_Phong'];
    }

    $ratingSummariesHome = boFetchHotelRatingSummaries($db, array_column($baseHotels, 'Ma_Khach_San'));

    $minPriceMap = [];
    $stmtMinPrice = $db->prepare("
        SELECT lp2.Ma_Khach_San,
               MIN(
                   CASE
                       WHEN gp.Gia_Khuyen_Mai IS NOT NULL
                        AND gp.Gia_Khuyen_Mai > 0
                        AND gp.Gia_Khuyen_Mai < gp.Gia_Moi_Dem
                       THEN gp.Gia_Khuyen_Mai
                       ELSE gp.Gia_Moi_Dem
                   END
               ) AS Gia_Tu
        FROM (
            SELECT Ma_Loai_Phong, MAX(Ngay_Ap_Dung) AS Max_Ngay
            FROM GIA_PHONG
            WHERE Trang_Thai = 'active'
              AND Gia_Moi_Dem > 0
              AND COALESCE(Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              AND Ngay_Ap_Dung <= :checkin_max
            GROUP BY Ma_Loai_Phong
        ) latest_gp
        JOIN GIA_PHONG gp
          ON gp.Ma_Loai_Phong = latest_gp.Ma_Loai_Phong
         AND gp.Ngay_Ap_Dung = latest_gp.Max_Ngay
         AND gp.Trang_Thai = 'active'
         AND gp.Gia_Moi_Dem > 0
         AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
        JOIN LOAI_PHONG lp2
          ON lp2.Ma_Loai_Phong = gp.Ma_Loai_Phong
         AND lp2.Trang_Thai = 'active'
        GROUP BY lp2.Ma_Khach_San
    ");
    $stmtMinPrice->execute([':checkin_max' => $defaultCheckin]);
    foreach ($stmtMinPrice->fetchAll() as $gpRow) {
        $minPriceMap[(int)$gpRow['Ma_Khach_San']] = $gpRow['Gia_Tu'];
    }

    $coverAggMap = [];
    foreach ($db->query("
        SELECT Ma_Khach_San, Duong_Dan_Anh
        FROM ANH_KHACHSAN
        WHERE La_Anh_Chinh = 1
        ORDER BY Ma_Khach_San ASC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC
    ")->fetchAll() as $covRow) {
        $covHid = (int)$covRow['Ma_Khach_San'];
        if (!isset($coverAggMap[$covHid])) {
            $coverAggMap[$covHid] = $covRow['Duong_Dan_Anh'];
        }
    }

    $sortableHotels = [];
    foreach ($baseHotels as $bh) {
        $hid  = (int)$bh['Ma_Khach_San'];
        $soLp = $roomCountMap[$hid] ?? '0';
        $gia  = ($bh['Trang_Thai'] === 'active' && array_key_exists($hid, $minPriceMap)) ? $minPriceMap[$hid] : null;

        $row = [
            'Ma_Khach_San'    => $bh['Ma_Khach_San'],
            'Ma_Tinh_Thanh'   => $bh['Ma_Tinh_Thanh'],
            'Ten_Khach_San'   => $bh['Ten_Khach_San'],
            'Slug'            => $bh['Slug'],
            'Ten_Tinh_Thanh'  => $bh['Ten_Tinh_Thanh'],
            'So_Sao'          => $bh['So_Sao'],
            'Trang_Thai'      => $bh['Trang_Thai'],
            'Dia_Chi'         => $bh['Dia_Chi'],
            'Loai_Hinh'       => $bh['Loai_Hinh'],
            'So_Loai_Phong'   => $soLp,
            '_rating_summary' => $ratingSummariesHome[$hid] ?? null,
            'Gia_Tu'          => $gia,
            'Anh_Chinh'       => $coverAggMap[$hid] ?? null,
        ];
        $allPublicHotelsById[$hid] = $row;
        $sortableHotels[] = [
            'is_active' => ($bh['Trang_Thai'] === 'active') ? 1 : 0,
            'noi_bat'   => (int)($bh['Noi_Bat'] ?? 0),
            'so_sao'    => (int)($bh['So_Sao'] ?? 0),
            'id'        => $hid,
            'row'       => $row,
        ];
    }

    usort($sortableHotels, static function (array $a, array $b): int {
        if ($a['is_active'] !== $b['is_active']) return $b['is_active'] <=> $a['is_active'];
        if ($a['noi_bat'] !== $b['noi_bat']) return $b['noi_bat'] <=> $a['noi_bat'];
        if ($a['so_sao'] !== $b['so_sao']) return $b['so_sao'] <=> $a['so_sao'];
        return $a['id'] <=> $b['id'];
    });
    $allPublicHotels = array_column($sortableHotels, 'row');
}

// Khám phá theo 4 loại hình lưu trú chính (Khách sạn, Resort, Homestay, Biệt thự) — số lượng thật 100%
$stmtTypes = $db->query("
    SELECT k.Loai_Hinh, COUNT(*) AS So_KS,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            JOIN KHACHSAN k2 ON k2.Ma_Khach_San = a.Ma_Khach_San
            WHERE k2.Loai_Hinh = k.Loai_Hinh AND k2.Trang_Thai IN ('active','reference') AND COALESCE(k2.An_Danh_Muc_Chinh,0) = 0
            ORDER BY a.La_Anh_Chinh DESC, a.Thu_Tu_Hien_Thi ASC LIMIT 1) AS Anh_Dai_Dien
    FROM KHACHSAN k
    WHERE COALESCE(k.An_Danh_Muc_Chinh,0) = 0 AND k.Trang_Thai IN ('active','reference')
      AND EXISTS (SELECT 1 FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active')
      AND k.Loai_Hinh IN ('Khách sạn','Resort','Homestay','Biệt thự')
    GROUP BY k.Loai_Hinh
");
$typeStatsMap = [];
foreach ($stmtTypes->fetchAll() as $tRow) {
    $typeStatsMap[(string)$tRow['Loai_Hinh']] = [
        'count' => (int)$tRow['So_KS'],
        'image' => (string)($tRow['Anh_Dai_Dien'] ?? ''),
    ];
}

if (function_exists('boPerfCacheSet')) {
    boPerfCacheSet('home', $homeCatalogCacheKey, [
        'activePromos'    => $activePromos,
        'danhSachTinh'    => $danhSachTinh,
        'cityTabs'        => $cityTabs,
        'allPublicHotels' => $allPublicHotels,
        'typeStatsMap'    => $typeStatsMap,
    ]);
}
} // end home catalog cache

$danhSachKSAll = $allPublicHotels;
$homeHybrid = rankHotelsWithHybrid($danhSachKSAll, [
    'checkin'            => $defaultCheckin,
    'checkout'           => $defaultCheckout,
    'adults'             => $defaultGuests,
    'children'           => $defaultChildren,
    'rooms'              => $defaultRooms,
    'trip_type'          => $homeTripType,
    'soft_preferences'   => (array)($tripCtx['soft_preferences'] ?? []),
    'free_text_intent'   => (string)($tripCtx['free_text_intent'] ?? ''),
    'city'               => '',
    'required_amenities' => [],
]);
$rankedPublicHotels  = !empty($homeHybrid['active']) && !empty($homeHybrid['hotels']) ? $homeHybrid['hotels'] : $allPublicHotels;
$aiRecommendedHotels = !empty($homeHybrid['active']) ? array_slice($rankedPublicHotels, 0, 4) : [];
$danhSachKSAll       = array_slice($rankedPublicHotels, 0, 8);

$hotelsByCity = ['all' => $danhSachKSAll];
$cityBuckets = [];
foreach ($cityTabs as $ct) {
    $cityBuckets[(string)$ct['Ma_Tinh_Thanh']] = [];
}
// [BC179 Wave 2] Áp dụng thống nhất thứ tự xếp hạng Hybrid lên tất cả các tab thành phố nổi bật
foreach ($rankedPublicHotels as $pubHotel) {
    $tidKey = (string)$pubHotel['Ma_Tinh_Thanh'];
    if (isset($cityBuckets[$tidKey]) && count($cityBuckets[$tidKey]) < 8) {
        $cityBuckets[$tidKey][] = $pubHotel;
    }
}
foreach ($cityTabs as $ct) {
    $tidKey = (string)$ct['Ma_Tinh_Thanh'];
    $hotelsByCity[$tidKey] = $cityBuckets[$tidKey];
}

// [BC177 Section XVII] Ảnh chụp thực tế homestay vùng cao cho thẻ danh mục Homestay (0 inline SVG, 0 ảnh đồ họa)
$homestayCategoryRealRel = 'assets/images/hotels/bc177_homestay_category_real.jpg';
$hotelCategoryRealRel    = 'assets/images/hotels/category_hotel_real.jpg';
$resortCategoryRealRel   = 'assets/images/hotels/category_resort_real.jpg';
$homestayNewRealRel      = 'assets/images/hotels/category_homestay_real.jpg';
$villaCategoryRealRel    = 'assets/images/hotels/category_villa_real.jpg';
$categoryPhotoFallback   = asset(IMAGE_DEFAULTS['property']);

$categoryStrip = [
    [
        'type'     => 'Khách sạn',
        'subtitle' => 'Trung tâm & công tác',
        'count'    => $typeStatsMap['Khách sạn']['count'] ?? 0,
        'image'    => is_file(__DIR__ . '/' . $hotelCategoryRealRel)
            ? asset($hotelCategoryRealRel)
            : (!empty($typeStatsMap['Khách sạn']['image'])
                ? imageUrlKhachSan($typeStatsMap['Khách sạn']['image'], 'Khách sạn', '', 'Khách sạn')
                : $categoryPhotoFallback),
    ],
    [
        'type'     => 'Resort',
        'subtitle' => 'Nghỉ dưỡng biển & núi',
        'count'    => $typeStatsMap['Resort']['count'] ?? 0,
        'image'    => is_file(__DIR__ . '/' . $resortCategoryRealRel)
            ? asset($resortCategoryRealRel)
            : (!empty($typeStatsMap['Resort']['image'])
                ? imageUrlKhachSan($typeStatsMap['Resort']['image'], 'Resort', '', 'Resort')
                : $categoryPhotoFallback),
    ],
    [
        'type'     => 'Homestay',
        'subtitle' => 'Ấm cúng & gần gũi',
        'count'    => $typeStatsMap['Homestay']['count'] ?? 0,
        'image'    => is_file(__DIR__ . '/' . $homestayNewRealRel)
            ? asset($homestayNewRealRel)
            : (is_file(__DIR__ . '/' . $homestayCategoryRealRel)
            ? asset($homestayCategoryRealRel)
            : (!empty($typeStatsMap['Homestay']['image'])
                ? imageUrlKhachSan($typeStatsMap['Homestay']['image'], 'Homestay', '', 'Homestay')
                : $categoryPhotoFallback)),
    ],
    [
        'type'     => 'Biệt thự',
        'subtitle' => 'Riêng tư cho gia đình',
        'count'    => $typeStatsMap['Biệt thự']['count'] ?? 0,
        'image'    => is_file(__DIR__ . '/' . $villaCategoryRealRel)
            ? asset($villaCategoryRealRel)
            : (!empty($typeStatsMap['Biệt thự']['image'])
                ? imageUrlKhachSan($typeStatsMap['Biệt thự']['image'], 'Biệt thự', '', 'Biệt thự')
                : $categoryPhotoFallback),
    ],
];

// Cẩm nang du lịch (chỉ bài viết đã xuất bản)
$guideCategories = getTravelGuideCategories();
$travelGuides    = getPublishedTravelGuides($db, '', 4);

// Chỗ nghỉ đã xem gần đây (chỉ hiển thị khi có lịch sử thực)
$recentHotels = [];
$recentIds = array_values(array_unique(array_filter(array_map('intval', (array)($_SESSION['recently_viewed'] ?? [])), static fn($v) => $v > 0)));
if (!empty($recentIds)) {
    $recentIds = array_slice($recentIds, 0, 4);
    foreach ($recentIds as $recentId) {
        if (isset($allPublicHotelsById[$recentId])) {
            $recentHotels[] = $allPublicHotelsById[$recentId];
        }
    }
}

include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/css/home-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/home-tvlk.css') ?>">
<style>
/* [BC175] Uniform 4:3 cards, WCAG AA colors, focus ring & clean AI advisor invite */
.tv-hotel-card__media,
.tv-type-card { aspect-ratio: 4 / 3 !important; }
.tv-hotel-card:focus-visible,
.tv-dest-card:focus-visible,
.tv-type-card:focus-visible {
    outline: var(--bo-focus-ring, 2px solid #0064D2) !important;
    outline-offset: var(--bo-focus-offset, 2px) !important;
}
.tv-hotel-score { background: var(--bo-primary, #0064D2) !important; }
.tv-hotel-price strong { color: var(--bo-cta-text, #C2410C) !important; font-variant-numeric: tabular-nums; }
.tv-types-grid--4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; }
.tv-type-card__overlay {
    flex-direction: column;
    justify-content: flex-end;
    align-items: flex-start;
    gap: 2px;
    background: linear-gradient(180deg, rgba(15, 23, 42, 0.06) 34%, rgba(15, 23, 42, 0.88) 100%) !important;
}
.tv-type-card__overlay h3 { text-shadow: 0 1px 3px rgba(15, 23, 42, 0.55); }
.tv-type-card__meta { font-size: 12px; font-weight: 600; color: rgba(255,255,255,.94); text-shadow: 0 1px 2px rgba(15, 23, 42, 0.5); }
.bo-ai-invite {
    background: linear-gradient(135deg, #EFF6FF 0%, #FFFFFF 65%);
    border: 1px solid var(--bo-primary-border, #BFDBFE);
    border-radius: var(--bo-radius-lg, 12px);
    padding: 22px 26px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    flex-wrap: wrap;
    box-shadow: var(--bo-shadow-1);
}
.bo-ai-invite__lead { display: flex; align-items: center; gap: 16px; flex: 1 1 340px; min-width: 0; }
.bo-ai-invite__icon {
    width: 52px; height: 52px; border-radius: 12px;
    background: var(--bo-primary, #0064D2); color: #FFFFFF;
    display: inline-flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0;
}
.bo-ai-invite__title { margin: 0 0 4px; font-size: 18px; font-weight: 800; color: var(--bo-text, #0F172A); }
.bo-ai-invite__desc { margin: 0; font-size: 14px; color: var(--bo-text-secondary, #475569); line-height: 1.5; }
.search-field{position:relative}
.bo-autocomplete{position:absolute;z-index:40;left:0;right:0;top:calc(100% + 8px);background:#fff;border:1px solid #dbe4ee;border-radius:12px;box-shadow:0 14px 35px rgba(15,23,42,.18);max-height:320px;overflow:auto;padding:6px}
.bo-autocomplete__item{width:100%;border:0;background:#fff;display:flex;justify-content:space-between;align-items:center;gap:10px;text-align:left;padding:10px 12px;border-radius:8px;color:#0f172a;cursor:pointer}
.bo-autocomplete__item:hover,.bo-autocomplete__item.is-active{background:#eff6ff;color:#0064D2}
.bo-autocomplete__item small{color:#64748b;white-space:nowrap}
@media (max-width: 960px) { .tv-types-grid--4 { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 600px) {
    .bo-autocomplete{position:fixed;left:12px;right:12px;top:150px;max-height:55vh}
    .bo-ai-invite { padding: 18px; }
    .tv-hero-banner { min-height: 210px; }
    .tv-hero-banner__content { padding: 24px 20px 76px; }
}
</style>

<main id="mainContent">
<!-- HERO GỌN + THANH TÌM KIẾM BOOKINGONE -->
<?php
$heroNights = max(1, (int)round((strtotime($defaultCheckout) - strtotime($defaultCheckin)) / 86400));
?>
<section class="tv-hero-shell">
    <div class="container">
        <div class="tv-hero-banner" style="background-image:url('<?= asset('assets/images/banners/hero-banner.jpg') ?>')">
            <div class="tv-hero-banner__scrim"></div>
            <div class="tv-hero-banner__content">
                <span class="tv-hero-eyebrow"><i class="fa-solid fa-hotel" aria-hidden="true"></i> Đặt phòng trực tuyến khắp Việt Nam</span>
                <h1 class="tv-hero-title">Tìm &amp; đặt chỗ nghỉ phù hợp cho mọi chuyến đi</h1>
                <p class="tv-hero-sub">Khám phá hàng trăm điểm lưu trú khắp Việt Nam, xem hạng phòng rõ ràng và chọn vị trí thuận tiện trên bản đồ.</p>
            </div>
        </div>

        <div class="tv-search-float">
            <form class="search-box tv-search-grid" method="GET" action="<?= BASE_URL ?>tim-kiem.php" id="searchForm">
                <div class="search-field search-field--dest">
                    <label for="keyword"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Điểm đến / Chỗ nghỉ</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Thành phố, khách sạn, resort, điểm đến" value="<?= e($_GET['keyword'] ?? '') ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" data-bo-dest-picker="1" data-endpoint="<?= BASE_URL ?>ajax/search-destinations.php" data-detail-base="<?= BASE_URL ?>chi-tiet-khach-san.php">
                    <?php include __DIR__ . '/includes/destination-picker-assets.php'; ?>
                </div>
                <div class="search-field">
                    <label for="checkin"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <span style="white-space:nowrap">Nhận phòng</span></label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($defaultCheckin))) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="checkin" name="checkin" class="bo-date-vi-input" value="<?= e($defaultCheckin) ?>" min="<?= date('Y-m-d') ?>">
                    </div>
                </div>
                <div class="search-field">
                    <label for="checkout">
                        <i class="fa-regular fa-calendar-check" aria-hidden="true"></i> <span style="white-space:nowrap">Trả phòng</span>
                        <span class="tv-nights-pill" id="tvNightsPill" style="white-space:nowrap"><?= $heroNights ?> đêm</span>
                    </label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($defaultCheckout))) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="checkout" name="checkout" class="bo-date-vi-input" value="<?= e($defaultCheckout) ?>" min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                    </div>
                </div>
                <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
                <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
                <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
                <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">
                <?php
                $pickerDemand = parseSearchDemand($_GET);
                $pickerIdSuffix = '';
                ob_start();
                include __DIR__ . '/includes/guest-room-picker.php';
                echo str_replace('Từ 0 đến 17 tuổi', 'Từ 0 đến 11 tuổi', (string)ob_get_clean());
                ?>
                <button type="submit" class="btn-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Tìm kiếm</button>
            </form>
            <div class="tv-search-utils">
                <?php include __DIR__ . '/includes/near-me-bar.php'; ?>
                <?php
                $keywordInputId = 'keyword';
                include __DIR__ . '/includes/destination-map-picker.php';
                ?>
            </div>
            <?php
            // [BC179 Wave 2 — Touchpoint 1] Chip mục đích chuyến đi 1 chạm tích hợp tự nhiên ngay thanh tìm kiếm
            $homeQuickTripChips = [
                ['key' => 'cong_tac',   'label' => 'Công tác',             'icon' => 'fa-solid fa-briefcase',     'params' => ['trip_type' => 'cong_tac',   'adults' => 1, 'children' => 0, 'room_mode' => 'auto']],
                ['key' => 'gia_dinh',   'label' => 'Gia đình có trẻ nhỏ',  'icon' => 'fa-solid fa-children',      'params' => ['trip_type' => 'gia_dinh',   'adults' => 2, 'children' => 1, 'room_mode' => 'auto']],
                ['key' => 'nghi_duong', 'label' => 'Nghỉ dưỡng',           'icon' => 'fa-solid fa-umbrella-beach','params' => ['trip_type' => 'nghi_duong', 'adults' => 2, 'children' => 0, 'room_mode' => 'auto']],
                ['key' => 'cap_doi',    'label' => 'Cặp đôi',              'icon' => 'fa-solid fa-heart',         'params' => ['trip_type' => 'cap_doi',    'adults' => 2, 'children' => 0, 'room_mode' => 'auto']],
                ['key' => 'nhom_ban',   'label' => 'Nhóm đông',            'icon' => 'fa-solid fa-people-group',  'params' => ['trip_type' => 'nhom_ban',   'adults' => 6, 'children' => 0, 'room_mode' => 'auto']],
            ];
            ?>
            <div class="bo-home-trip-chips" role="navigation" aria-label="Chọn nhanh mục đích chuyến đi" style="margin-top:12px;padding-top:11px;border-top:1px dashed #E2E8F0;display:flex;flex-wrap:wrap;align-items:center;gap:8px">
                <span style="font-size:12.5px;font-weight:700;color:#475569;display:inline-flex;align-items:center;gap:5px">
                    <i class="fa-solid fa-compass" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Bạn đi vì mục đích gì?
                </span>
                <?php foreach ($homeQuickTripChips as $qChip):
                    $chipQuery = array_merge(['checkin' => $defaultCheckin, 'checkout' => $defaultCheckout], $qChip['params']);
                    $chipHref  = BASE_URL . 'tim-kiem.php?' . http_build_query($chipQuery);
                    $isChipAct = ($homeTripType === $qChip['key']);
                ?>
                <a href="<?= e($chipHref) ?>"
                   style="display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;font-size:12.5px;font-weight:700;text-decoration:none;border:1.5px solid <?= $isChipAct ? '#0064D2' : '#CBD5E1' ?>;background:<?= $isChipAct ? '#EFF6FF' : '#FFFFFF' ?>;color:<?= $isChipAct ? '#0064D2' : '#1E293B' ?>;transition:all .15s">
                    <i class="<?= e($qChip['icon']) ?>" aria-hidden="true" style="color:var(--bo-primary,#0064D2)"></i>
                    <span><?= e($qChip['label']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="tv-trust-strip" aria-label="Lợi ích đặt phòng tại BookingOne">
            <div class="tv-trust-card">
                <span class="tv-trust-card__icon"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i></span>
                <div>
                    <strong>Thông tin lưu trú minh bạch</strong>
                    <span>Hiển thị rõ ràng hạng phòng, giá phòng và vị trí</span>
                </div>
            </div>
            <div class="tv-trust-card">
                <span class="tv-trust-card__icon"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i></span>
                <div>
                    <strong>Gợi ý thông minh theo nhu cầu</strong>
                    <span>Phù hợp số khách, vị trí &amp; tiện nghi mong muốn</span>
                </div>
            </div>
            <div class="tv-trust-card">
                <span class="tv-trust-card__icon"><i class="fa-solid fa-headset" aria-hidden="true"></i></span>
                <div>
                    <strong>Hỗ trợ đặt phòng 24/7</strong>
                    <span>Đồng hành và giải đáp nhanh trong suốt chuyến đi</span>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- KHÁM PHÁ THEO LOẠI HÌNH LƯU TRÚ (Khách sạn, Resort, Homestay, Biệt thự) -->
<section class="tv-section" id="loai-hinh-luu-tru">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Khám phá theo loại hình lưu trú</h2>
                <p class="tv-sec-sub">Chọn nhanh đúng loại chỗ nghỉ phù hợp với phong cách chuyến đi của bạn</p>
            </div>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="tv-sec-link">Xem tất cả chỗ nghỉ <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-types-grid--4">
            <?php foreach ($categoryStrip as $catIdx => $catItem): ?>
            <a href="<?= BASE_URL ?>khach-san.php?loai_hinh=<?= urlencode($catItem['type']) ?>" class="tv-type-card">
                <img src="<?= e($catItem['image']) ?>" alt="<?= e($catItem['type']) ?>" <?= $catIdx === 0 ? 'loading="eager" fetchpriority="high"' : 'loading="lazy"' ?> decoding="async" width="600" height="400">
                <div class="tv-type-card__overlay">
                    <h3><?= e($catItem['type']) ?></h3>
                    <span class="tv-type-card__meta">
                        <?= $catItem['count'] > 0 ? ($catItem['count'] . ' cơ sở · ' . e($catItem['subtitle'])) : ('Đang cập nhật · ' . e($catItem['subtitle'])) ?>
                    </span>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ĐIỂM ĐẾN PHỔ BIẾN -->
<section class="tv-section tv-section--muted" id="diem-den-pho-bien">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Điểm đến phổ biến</h2>
                <p class="tv-sec-sub">Lựa chọn điểm đến được yêu thích khắp Việt Nam</p>
            </div>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-dest-grid">
            <?php foreach ($danhSachTinh as $tinh): ?>
            <a href="<?= BASE_URL ?>tim-kiem.php?tinh_thanh_id=<?= (int)$tinh['Ma_Tinh_Thanh'] ?>&amp;<?= e($cardQuerySuffix) ?>" class="tv-dest-card">
                <img src="<?= imageUrlKhachSan($tinh['Hinh_Anh'], $tinh['Ten_Tinh_Thanh'], $tinh['Ten_Tinh_Thanh']) ?>" alt="<?= e($tinh['Ten_Tinh_Thanh']) ?>" loading="lazy" decoding="async" width="600" height="400">
                <div class="tv-dest-card__overlay">
                    <div>
                        <h3><?= e($tinh['Ten_Tinh_Thanh']) ?></h3>
                        <span class="tv-dest-card__meta"><?= (int)$tinh['So_KS'] ?> chỗ nghỉ</span>
                    </div>
                    <span class="tv-dest-card__arrow" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></span>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- CHỖ NGHỈ NỔI BẬT THEO ĐIỂM ĐẾN (KHUNG 4:3 SẠCH BADGE) -->
<section class="tv-section" id="khach-san-noi-bat">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Chỗ nghỉ nổi bật theo điểm đến</h2>
                <p class="tv-sec-sub">Khám phá khách sạn và khu nghỉ dưỡng nổi bật khắp Việt Nam</p>
            </div>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>

        <div class="tv-city-tabs" role="tablist" aria-label="Lọc chỗ nghỉ nổi bật theo thành phố">
            <button type="button" class="tv-city-tab is-active" data-city-tab="all" role="tab" aria-selected="true">Nổi bật toàn quốc</button>
            <?php foreach ($cityTabs as $ct): ?>
            <button type="button" class="tv-city-tab" data-city-tab="<?= (int)$ct['Ma_Tinh_Thanh'] ?>" role="tab" aria-selected="false">
                <?= e($ct['Ten_Tinh_Thanh']) ?>
            </button>
            <?php endforeach; ?>
        </div>

        <?php foreach ($hotelsByCity as $tabKey => $tabHotels): ?>
        <div class="tv-carousel-wrap" data-city-panel="<?= e((string)$tabKey) ?>" style="<?= $tabKey === 'all' ? '' : 'display:none' ?>">
            <button type="button" class="tv-carousel-btn tv-carousel-btn--prev" data-carousel-dir="-1" aria-label="Xem trước">
                <i class="fa-solid fa-chevron-left" aria-hidden="true"></i>
            </button>
            <div class="tv-hotels-carousel">
                <?php foreach ($tabHotels as $ks):
                    $anhKS = imageUrlKhachSan($ks['Anh_Chinh'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '');
                    $detailHref = BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$ks['Ma_Khach_San'] . '&' . $cardQuerySuffix . '#rooms';
                    $soPhong = (int)($ks['So_Loai_Phong'] ?? 0);
                    $homeRating = boResolveHotelCardRating($ks, $db);
                    $giaTu = isset($ks['Gia_Tu']) && $ks['Gia_Tu'] !== null ? (float)$ks['Gia_Tu'] : 0;
                    $soSaoHome = max(0, min(5, (int)($ks['So_Sao'] ?? 0)));
                ?>
                <a href="<?= e($detailHref) ?>" class="tv-hotel-card">
                    <div class="tv-hotel-card__media">
                        <img src="<?= $anhKS ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async" width="1200" height="900">
                        <?php if (!empty($ks['Loai_Hinh'])): ?>
                        <span class="tv-hotel-card__type"><?= e($ks['Loai_Hinh']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="tv-hotel-card__body">
                        <div class="tv-hotel-card__meta-row">
                            <span class="tv-hotel-card__loc"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></span>
                            <?php if ($soSaoHome > 0): ?>
                            <span class="tv-hotel-card__stars" aria-label="Tiêu chuẩn <?= $soSaoHome ?> sao">
                                <?php for ($i = 1; $i <= $soSaoHome; $i++): ?><i class="fa-solid fa-star" aria-hidden="true"></i><?php endfor; ?>
                            </span>
                            <?php endif; ?>
                        </div>
                        <h3 class="tv-hotel-card__title"><?= e($ks['Ten_Khach_San']) ?></h3>
                        <div class="tv-hotel-card__rating" <?= !empty($homeRating['scale_note']) ? 'title="' . e($homeRating['scale_note']) . '"' : '' ?>>
                            <?php if (!empty($homeRating['has_reviews'])): ?>
                            <span class="tv-hotel-score"><?= e($homeRating['formatted_score']) ?></span>
                            <span class="tv-hotel-reviews"><?= (int)$homeRating['total_count'] ?> đánh giá</span>
                            <?php else: ?>
                            <span class="tv-hotel-reviews"><i class="fa-regular fa-comment-dots" aria-hidden="true"></i> Chưa có đánh giá</span>
                            <?php endif; ?>
                        </div>
                        <div class="tv-hotel-card__foot">
                            <?php if ($giaTu > 0): ?>
                            <div class="tv-hotel-price">
                                <small>Giá từ</small>
                                <strong><?= number_format($giaTu, 0, ',', '.') ?>đ</strong>
                                <small style="display:inline">/ đêm</small>
                            </div>
                            <?php else: ?>
                            <span class="tv-hotel-price-note"><?= $soPhong > 0 ? 'Liên hệ để biết giá' : 'Xem thông tin chi tiết' ?></span>
                            <?php endif; ?>
                            <span class="tv-hotel-card__cta">Xem phòng <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                        </div>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
            <button type="button" class="tv-carousel-btn tv-carousel-btn--next" data-carousel-dir="1" aria-label="Xem tiếp">
                <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<!-- THẺ MỜI TRỢ LÝ GỢI Ý THÔNG MINH (NGÔN NGỮ TỰ NHIÊN, 0 THUẬT NGỮ KỸ THUẬT) -->
<section class="tv-section tv-section--muted" id="tro-ly-goi-y">
    <div class="container">
        <div class="bo-ai-invite">
            <div class="bo-ai-invite__lead">
                <span class="bo-ai-invite__icon" aria-hidden="true"><i class="fa-solid fa-wand-magic-sparkles"></i></span>
                <div>
                    <h2 class="bo-ai-invite__title">Chưa biết chọn nơi lưu trú nào cho chuyến đi?</h2>
                    <p class="bo-ai-invite__desc">
                        Chia sẻ điểm đến, ngày đi, ngân sách và tiện nghi bạn ưu tiên — BookingOne gợi ý nhanh hạng phòng phù hợp nhất cho lịch trình của bạn.
                    </p>
                </div>
            </div>
            <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="bo-btn bo-btn--primary bo-btn--lg">
                <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Khám phá Gợi ý thông minh
            </a>
        </div>
    </div>
</section>

<!-- ƯU ĐÃI DÀNH CHO BẠN (CHỈ HIỂN THỊ KHI CÓ MÃ GIẢM GIÁ THẬT ĐANG HIỆU LỰC) -->
<?php if (!empty($activePromos)): ?>
<section class="tv-section" id="uu-dai-danh-cho-ban">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Ưu đãi dành cho bạn</h2>
                <p class="tv-sec-sub">Mã giảm giá đang áp dụng khi đặt phòng trên BookingOne</p>
            </div>
            <a href="<?= BASE_URL ?>ma-giam-gia.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-promo-grid">
            <?php foreach (array_slice($activePromos, 0, 3) as $pr):
                $discLabel = ($pr['Loai_Giam'] === 'phan_tram')
                    ? ('Giảm ' . rtrim(rtrim((string)$pr['Gia_Tri_Giam'], '0'), '.') . '%')
                    : ('Giảm ' . number_format((float)$pr['Gia_Tri_Giam'], 0, ',', '.') . 'đ');
                $minOrder = (float)($pr['Gia_Tri_Don_Toi_Thieu'] ?? 0);
            ?>
            <article class="tv-promo-card">
                <div>
                    <div class="tv-promo-top">
                        <h3 class="tv-promo-title"><?= e($pr['Ten_Khuyen_Mai']) ?></h3>
                        <span class="tv-promo-badge"><?= e($discLabel) ?></span>
                    </div>
                    <p class="tv-promo-desc">
                        <?= e($pr['Mo_Ta'] ?? '') ?>
                        <?= $minOrder > 0 ? (' · Đơn từ ' . number_format($minOrder, 0, ',', '.') . 'đ') : '' ?>
                        · HSD: <?= date('d/m/Y', strtotime((string)$pr['Ngay_Ket_Thuc'])) ?>
                    </p>
                </div>
                <div class="tv-promo-foot">
                    <span class="tv-promo-code"><?= e($pr['Code']) ?></span>
                    <button type="button" class="tv-copy-btn" data-copy-code="<?= e($pr['Code']) ?>">
                        <i class="fa-regular fa-copy" aria-hidden="true"></i> Sao chép
                    </button>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- GỢI Ý PHÙ HỢP VỚI BẠN (KHI CÓ DỮ LIỆU GỢI Ý) -->
<?php if (!empty($aiRecommendedHotels)): ?>
<section class="tv-section <?= !empty($activePromos) ? 'tv-section--muted' : '' ?>" id="khach-san-danh-cho-ban">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Gợi ý phù hợp với bạn</h2>
                <p class="tv-sec-sub">Các chỗ nghỉ nổi bật phù hợp với nhu cầu lưu trú phổ biến</p>
            </div>
            <a href="<?= BASE_URL ?>goi-y-khach-san.php" class="tv-sec-link">Tùy chỉnh tiêu chí <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-hotels-grid">
            <?php foreach ($aiRecommendedHotels as $ks):
                $anhAI = imageUrlKhachSan($ks['Anh_Chinh'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '');
                $aiHref = BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$ks['Ma_Khach_San'] . '&' . $cardQuerySuffix . '#rooms';
                $soPhongAI = (int)($ks['So_Loai_Phong'] ?? 0);
                $aiRating = boResolveHotelCardRating($ks, $db);
                $giaTuAI = isset($ks['Gia_Tu']) && $ks['Gia_Tu'] !== null ? (float)$ks['Gia_Tu'] : 0;
                $soSaoAI = max(0, min(5, (int)($ks['So_Sao'] ?? 0)));
            ?>
            <a href="<?= e($aiHref) ?>" class="tv-hotel-card">
                <div class="tv-hotel-card__media">
                    <img src="<?= $anhAI ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async" width="1200" height="900">
                    <?php if (!empty($ks['Loai_Hinh'])): ?>
                    <span class="tv-hotel-card__type"><?= e($ks['Loai_Hinh']) ?></span>
                    <?php endif; ?>
                </div>
                <div class="tv-hotel-card__body">
                    <div class="tv-hotel-card__meta-row">
                        <span class="tv-hotel-card__loc"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></span>
                        <?php if ($soSaoAI > 0): ?>
                        <span class="tv-hotel-card__stars" aria-label="Tiêu chuẩn <?= $soSaoAI ?> sao">
                            <?php for ($i = 1; $i <= $soSaoAI; $i++): ?><i class="fa-solid fa-star" aria-hidden="true"></i><?php endfor; ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    <h3 class="tv-hotel-card__title"><?= e($ks['Ten_Khach_San']) ?></h3>
                    <div class="tv-hotel-card__rating" <?= !empty($aiRating['scale_note']) ? 'title="' . e($aiRating['scale_note']) . '"' : '' ?>>
                        <?php if (!empty($aiRating['has_reviews'])): ?>
                        <span class="tv-hotel-score"><?= e($aiRating['formatted_score']) ?></span>
                        <span class="tv-hotel-reviews"><?= (int)$aiRating['total_count'] ?> đánh giá</span>
                        <?php else: ?>
                        <span class="tv-hotel-reviews"><i class="fa-regular fa-comment-dots" aria-hidden="true"></i> Chưa có đánh giá</span>
                        <?php endif; ?>
                    </div>
                    <div class="tv-hotel-card__foot">
                        <?php if ($giaTuAI > 0): ?>
                        <div class="tv-hotel-price">
                            <small>Giá từ</small>
                            <strong><?= number_format($giaTuAI, 0, ',', '.') ?>đ</strong>
                            <small style="display:inline">/ đêm</small>
                        </div>
                        <?php else: ?>
                        <span class="tv-hotel-price-note"><?= $soPhongAI > 0 ? 'Liên hệ để biết giá' : 'Xem thông tin chi tiết' ?></span>
                        <?php endif; ?>
                        <span class="tv-hotel-card__cta">Xem phòng <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                    </div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- CHỖ NGHỈ ĐÃ XEM GẦN ĐÂY (CHỈ HIỂN THỊ KHI CÓ LỊCH SỬ THỰC) -->
<?php if (!empty($recentHotels)): ?>
<section class="tv-section tv-section--muted" id="khach-san-da-xem">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Chỗ nghỉ bạn đã xem gần đây</h2>
                <p class="tv-sec-sub">Quay lại nhanh các lựa chọn bạn đã tham khảo trước đó</p>
            </div>
            <a href="<?= BASE_URL ?>khach-san-da-xem.php" class="tv-sec-link">Xem lịch sử <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-hotels-grid">
            <?php foreach ($recentHotels as $ks):
                $recentImg = imageUrlKhachSan($ks['Anh_Chinh'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '');
                $recentHref = BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$ks['Ma_Khach_San'] . '&' . $cardQuerySuffix . '#rooms';
            ?>
            <a href="<?= e($recentHref) ?>" class="tv-hotel-card">
                <div class="tv-hotel-card__media">
                    <img src="<?= $recentImg ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async" width="1200" height="900">
                    <?php if (!empty($ks['Loai_Hinh'])): ?>
                    <span class="tv-hotel-card__type"><?= e($ks['Loai_Hinh']) ?></span>
                    <?php endif; ?>
                </div>
                <div class="tv-hotel-card__body">
                    <div class="tv-hotel-card__loc"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></div>
                    <h3 class="tv-hotel-card__title"><?= e($ks['Ten_Khach_San']) ?></h3>
                    <?php if ((int)$ks['So_Sao'] > 0): ?>
                    <div class="tv-hotel-card__stars" aria-label="Tiêu chuẩn <?= (int)$ks['So_Sao'] ?> sao">
                        <?php for ($i = 1; $i <= (int)$ks['So_Sao']; $i++): ?><i class="fa-solid fa-star" aria-hidden="true"></i><?php endfor; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- CẨM NANG DU LỊCH (TỪ CAM_NANG_DU_LICH ĐÃ XUẤT BẢN) -->
<?php if (!empty($travelGuides)): ?>
<section class="tv-section" id="cam-nang-du-lich">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Cẩm nang du lịch</h2>
                <p class="tv-sec-sub">Kinh nghiệm chọn điểm đến, hạng phòng và mẹo đặt phòng hữu ích</p>
            </div>
            <a href="<?= BASE_URL ?>cam-nang.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-guides-grid">
            <?php foreach ($travelGuides as $g):
                $gCat = $guideCategories[$g['Chuyen_Muc']]['label'] ?? 'Cẩm nang';
                $gImg = imageUrlKhachSan($g['Anh_Dai_Dien'], $g['Tieu_De'], '', 'Khách sạn');
            ?>
            <a href="<?= BASE_URL ?>cam-nang.php?slug=<?= urlencode($g['Slug']) ?>" class="tv-guide-article-card">
                <img src="<?= $gImg ?>" alt="<?= e($g['Tieu_De']) ?>" loading="lazy" decoding="async" width="600" height="360">
                <div class="tv-guide-article-card__body">
                    <div class="tv-guide-article-card__meta">
                        <span class="tv-guide-cat-pill"><?= e($gCat) ?></span>
                        <span><?= date('d/m/Y', strtotime((string)($g['Ngay_Xuat_Ban'] ?: date('Y-m-d')))) ?></span>
                    </div>
                    <h3><?= e($g['Tieu_De']) ?></h3>
                    <p><?= e($g['Tom_Tat']) ?></p>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- HƯỚNG DẪN ĐẶT PHÒNG & HỖ TRỢ -->
<section class="tv-section tv-section--muted" id="huong-dan-dat-phong">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Đặt phòng trên <?= SITE_NAME ?> như thế nào?</h2>
                <p class="tv-sec-sub">Ba bước đơn giản từ tìm kiếm đến nhận phòng</p>
            </div>
            <a href="<?= BASE_URL ?>ho-tro.php" class="tv-sec-link">Trung tâm hỗ trợ <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i></a>
        </div>
        <div class="tv-guide-grid">
            <div class="tv-guide-card">
                <span class="tv-guide-step">1</span>
                <h3>Tìm kiếm &amp; chọn vị trí</h3>
                <p>Nhập điểm đến, chọn ngày nhận/trả phòng hoặc ghim trực tiếp vị trí bạn muốn ở gần trên bản đồ.</p>
            </div>
            <div class="tv-guide-card">
                <span class="tv-guide-step">2</span>
                <h3>So sánh hạng phòng &amp; tiện nghi</h3>
                <p>Mở chi tiết chỗ nghỉ để xem ảnh phòng, sức chứa, tiện nghi và chính sách đặt phòng rõ ràng.</p>
            </div>
            <div class="tv-guide-card">
                <span class="tv-guide-step">3</span>
                <h3>Đặt phòng hoặc gửi yêu cầu</h3>
                <p>Hoàn tất giữ chỗ trực tuyến nhanh chóng và theo dõi trạng thái đơn ngay trong tài khoản của bạn.</p>
            </div>
        </div>
    </div>
</section>
</main>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    var ciEl = document.getElementById('checkin');
    var coEl = document.getElementById('checkout');
    var nightsEl = document.getElementById('tvNightsPill');
    function syncNights(){
        if (!ciEl || !coEl || !nightsEl) return;
        var d1 = new Date(ciEl.value + 'T00:00:00');
        var d2 = new Date(coEl.value + 'T00:00:00');
        if (!isNaN(d1) && !isNaN(d2)) {
            if (d2 <= d1) {
                var nextIso = (window.BookingOneDateUtils && typeof window.BookingOneDateUtils.addDays === 'function')
                    ? window.BookingOneDateUtils.addDays(ciEl.value, 1)
                    : (function(dt){
                        var pad = function(v){ return String(v).padStart(2, '0'); };
                        return dt.getFullYear() + '-' + pad(dt.getMonth() + 1) + '-' + pad(dt.getDate());
                    })(new Date(d1.getFullYear(), d1.getMonth(), d1.getDate() + 1));
                coEl.value = nextIso;
                d2 = new Date(nextIso + 'T00:00:00');
            }
            var n = Math.max(1, Math.round((d2 - d1) / 86400000));
            nightsEl.textContent = n + ' đêm';
        }
    }
    if (ciEl && coEl) {
        ciEl.addEventListener('change', syncNights);
        coEl.addEventListener('change', syncNights);
    }

    var tabs = document.querySelectorAll('.tv-city-tab');
    var panels = document.querySelectorAll('[data-city-panel]');
    tabs.forEach(function(btn){
        btn.addEventListener('click', function(){
            var target = btn.getAttribute('data-city-tab');
            tabs.forEach(function(t){
                var act = t === btn;
                t.classList.toggle('is-active', act);
                t.setAttribute('aria-selected', act ? 'true' : 'false');
            });
            panels.forEach(function(p){
                p.style.display = (p.getAttribute('data-city-panel') === target) ? '' : 'none';
            });
        });
    });

    document.querySelectorAll('.tv-carousel-btn').forEach(function(btn){
        btn.addEventListener('click', function(){
            var wrap = btn.closest('.tv-carousel-wrap');
            var track = wrap ? wrap.querySelector('.tv-hotels-carousel') : null;
            if (!track) return;
            var dir = parseInt(btn.getAttribute('data-carousel-dir') || '1', 10);
            var step = Math.max(280, track.clientWidth * 0.78);
            track.scrollBy({ left: dir * step, behavior: 'smooth' });
        });
    });

    document.querySelectorAll('[data-copy-code]').forEach(function(btn){
        btn.addEventListener('click', function(){
            var code = btn.getAttribute('data-copy-code') || '';
            if (!code) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).catch(function(){});
            }
            btn.classList.add('is-copied');
            btn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i> Đã sao chép';
            setTimeout(function(){
                btn.classList.remove('is-copied');
                btn.innerHTML = '<i class="fa-regular fa-copy" aria-hidden="true"></i> Sao chép';
            }, 2000);
        });
    });
})();
</script>

<?php include 'includes/footer.php'; ?>
