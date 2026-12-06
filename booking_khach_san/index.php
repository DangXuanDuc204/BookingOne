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
$destState = resolveCustomerDestination($_GET);
$pageTitle = 'Trang chủ - Khám phá & đặt phòng khách sạn tại Việt Nam';
$pageDesc  = 'Tìm kiếm khách sạn tại Việt Nam, xem hạng phòng xác minh, gợi ý AI và cẩm nang du lịch trên BookingOne.';

$rawCheckin      = is_scalar($_GET['checkin'] ?? null) ? trim((string)$_GET['checkin']) : '';
$rawCheckout     = is_scalar($_GET['checkout'] ?? null) ? trim((string)$_GET['checkout']) : '';
$defaultCheckin  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawCheckin) ? $rawCheckin : date('Y-m-d', strtotime('+1 day'));
$defaultCheckout = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawCheckout) && $rawCheckout > $defaultCheckin)
    ? $rawCheckout
    : date('Y-m-d', strtotime($defaultCheckin . ' +1 day'));
$defaultGuests   = max(1, (int)($_GET['guests'] ?? 2));
$defaultRooms    = max(1, (int)($_GET['rooms']  ?? 1));
$cardQuerySuffix = http_build_query([
    'checkin'  => $defaultCheckin,
    'checkout' => $defaultCheckout,
    'guests'   => $defaultGuests,
    'rooms'    => $defaultRooms,
]);

// C. Ưu đãi / Mã giảm giá thật đang có hiệu lực (tự ẩn nếu không có)
$activePromos = getActivePublicPromotionsForHome($db, 6);

// D. Điểm đến phổ biến (chỉ lấy tên điểm đến & ảnh nhận diện, không hiển thị số lượng trên card)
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

// E. Khách sạn nổi bật dạng carousel + Tab thành phố (không gắn số đếm trên tab)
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

// [BC172] Bulk-aggregated hotel catalog loader (eliminates 6 correlated subqueries x 7 query loops)
$baseHotels = $db->query("
    SELECT k.Ma_Khach_San, k.Ma_Tinh_Thanh, k.Ten_Khach_San, k.Slug, tt.Ten_Tinh_Thanh,
           k.So_Sao, k.Trang_Thai, k.Dia_Chi, k.Loai_Hinh, k.Noi_Bat
    FROM KHACHSAN k
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE k.An_Danh_Muc_Chinh = 0
      AND k.Trang_Thai IN ('active', 'reference')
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

    $reviewAggMap = [];
    foreach ($db->query("
        SELECT dg.Ma_Khach_San,
               COUNT(*) AS So_Danh_Gia,
               ROUND(AVG(dg.So_Diem), 1) AS Diem_Danh_Gia
        FROM DANHGIA dg
        LEFT JOIN DATPHONG dp_rv ON dp_rv.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE dg.Trang_Thai = 'active'
          AND (dg.Ma_Dat_Phong IS NULL OR dp_rv.Trang_Thai_Dat_Phong = 'da_tra_phong')
        GROUP BY dg.Ma_Khach_San
    ")->fetchAll() as $rvRow) {
        $reviewAggMap[(int)$rvRow['Ma_Khach_San']] = [
            'So_Danh_Gia'   => (string)$rvRow['So_Danh_Gia'],
            'Diem_Danh_Gia' => $rvRow['Diem_Danh_Gia'],
        ];
    }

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
        SELECT Ma_Khach_San, Duong_Dan_Anh, Mo_Ta
        FROM ANH_KHACHSAN
        WHERE La_Anh_Chinh = 1
        ORDER BY Ma_Khach_San ASC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC
    ")->fetchAll() as $covRow) {
        $covHid = (int)$covRow['Ma_Khach_San'];
        if (!isset($coverAggMap[$covHid])) {
            $coverAggMap[$covHid] = [
                'Anh_Chinh'       => $covRow['Duong_Dan_Anh'],
                'Anh_Chinh_Mo_Ta' => $covRow['Mo_Ta'],
            ];
        }
    }

    $sortableHotels = [];
    foreach ($baseHotels as $bh) {
        $hid  = (int)$bh['Ma_Khach_San'];
        $soLp = $roomCountMap[$hid] ?? '0';
        $rv   = $reviewAggMap[$hid] ?? ['So_Danh_Gia' => '0', 'Diem_Danh_Gia' => null];
        $cov  = $coverAggMap[$hid] ?? ['Anh_Chinh' => null, 'Anh_Chinh_Mo_Ta' => null];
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
            'So_Danh_Gia'     => $rv['So_Danh_Gia'],
            'Diem_Danh_Gia'   => $rv['Diem_Danh_Gia'],
            'Gia_Tu'          => $gia,
            'Anh_Chinh'       => $cov['Anh_Chinh'],
            'Anh_Chinh_Mo_Ta' => $cov['Anh_Chinh_Mo_Ta'],
        ];
        $allPublicHotelsById[$hid] = $row;
        $sortableHotels[] = [
            'has_rooms' => ((int)$soLp > 0) ? 1 : 0,
            'noi_bat'   => (int)($bh['Noi_Bat'] ?? 0),
            'so_sao'    => (int)($bh['So_Sao'] ?? 0),
            'id'        => $hid,
            'row'       => $row,
        ];
    }

    usort($sortableHotels, static function (array $a, array $b): int {
        if ($a['has_rooms'] !== $b['has_rooms']) {
            return $b['has_rooms'] <=> $a['has_rooms'];
        }
        if ($a['noi_bat'] !== $b['noi_bat']) {
            return $b['noi_bat'] <=> $a['noi_bat'];
        }
        if ($a['so_sao'] !== $b['so_sao']) {
            return $b['so_sao'] <=> $a['so_sao'];
        }
        return $a['id'] <=> $b['id'];
    });
    $allPublicHotels = array_column($sortableHotels, 'row');
}

$danhSachKSAll = $allPublicHotels;
$homeHybrid = rankHotelsWithHybrid($danhSachKSAll, [
    'adults' => $defaultGuests, 'children' => 0, 'rooms' => $defaultRooms,
    'city' => '', 'required_amenities' => [],
]);
$aiRecommendedHotels = !empty($homeHybrid['active']) ? array_slice($homeHybrid['hotels'], 0, 4) : [];
$danhSachKSAll = !empty($homeHybrid['active']) ? array_slice($homeHybrid['hotels'], 0, 8) : array_slice($danhSachKSAll, 0, 8);

$hotelsByCity = ['all' => $danhSachKSAll];
$cityBuckets = [];
foreach ($cityTabs as $ct) {
    $cityBuckets[(string)$ct['Ma_Tinh_Thanh']] = [];
}
foreach ($allPublicHotels as $pubHotel) {
    $tidKey = (string)$pubHotel['Ma_Tinh_Thanh'];
    if (isset($cityBuckets[$tidKey]) && count($cityBuckets[$tidKey]) < 8) {
        $cityBuckets[$tidKey][] = $pubHotel;
    }
}
foreach ($cityTabs as $ct) {
    $tidKey = (string)$ct['Ma_Tinh_Thanh'];
    $hotelsByCity[$tidKey] = $cityBuckets[$tidKey];
}

// F. Khám phá loại hình lưu trú
$stmtTypes = $db->query("
    SELECT k.Loai_Hinh, COUNT(*) AS So_KS,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            JOIN KHACHSAN k2 ON k2.Ma_Khach_San = a.Ma_Khach_San
            WHERE k2.Loai_Hinh = k.Loai_Hinh AND k2.Trang_Thai IN ('active','reference') AND k2.An_Danh_Muc_Chinh = 0
            ORDER BY a.La_Anh_Chinh DESC, a.Thu_Tu_Hien_Thi ASC LIMIT 1) AS Anh_Dai_Dien
    FROM KHACHSAN k
    WHERE k.An_Danh_Muc_Chinh = 0 AND k.Trang_Thai IN ('active','reference')
      AND k.Loai_Hinh IN ('Khách sạn','Resort','Homestay','Biệt thự','Căn hộ')
    GROUP BY k.Loai_Hinh
    HAVING So_KS > 0
    ORDER BY So_KS DESC
");
$loaiHinhList = $stmtTypes->fetchAll();

// H. Cẩm nang du lịch (chỉ bài viết Admin đã xuất bản)
$guideCategories = getTravelGuideCategories();
$travelGuides    = getPublishedTravelGuides($db, '', 4);

// Khách sạn đã xem gần đây (chỉ hiển thị khi có lịch sử thực — tái sử dụng tập public catalog, 0 truy vấn bổ sung)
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

<!-- B. HERO GỌN + THANH TÌM KIẾM BOOKINGONE -->
<?php
$heroNights = max(1, (int)round((strtotime($defaultCheckout) - strtotime($defaultCheckin)) / 86400));
?>
<section class="tv-hero-shell">
    <div class="container">
        <div class="tv-hero-banner" style="background-image:url('<?= asset('assets/images/banners/hero-banner.jpg') ?>')">
            <div class="tv-hero-banner__scrim"></div>
            <div class="tv-hero-banner__content">
                <span class="tv-hero-eyebrow"><i class="fa-solid fa-hotel"></i> Đặt phòng khách sạn khắp Việt Nam</span>
                <h1 class="tv-hero-title">Tìm &amp; đặt khách sạn phù hợp cho mọi chuyến đi</h1>
                <p class="tv-hero-sub">Khám phá điểm đến khắp Việt Nam, xem hạng phòng xác minh và chọn vị trí thuận tiện trên bản đồ.</p>
            </div>
        </div>

        <div class="tv-search-float">
            <form class="search-box tv-search-grid" method="GET" action="<?= BASE_URL ?>tim-kiem.php" id="searchForm">
                <div class="search-field search-field--dest">
                    <label for="keyword"><i class="fa-solid fa-magnifying-glass"></i> Điểm đến / Khách sạn</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Thành phố, khách sạn, điểm đến" value="<?= e($_GET['keyword'] ?? '') ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" data-bo-dest-picker="1" data-endpoint="<?= BASE_URL ?>ajax/search-destinations.php" data-detail-base="<?= BASE_URL ?>chi-tiet-khach-san.php">
                    <?php include __DIR__ . '/includes/destination-picker-assets.php'; ?>
                </div>
                <div class="search-field">
                    <label for="checkin"><i class="fa-regular fa-calendar"></i> <span style="white-space:nowrap">Nhận phòng</span></label>
                    <div class="bo-date-vi-wrap">
                        <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($defaultCheckin))) ?></span>
                        <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                        <input type="date" id="checkin" name="checkin" class="bo-date-vi-input" value="<?= e($defaultCheckin) ?>" min="<?= date('Y-m-d') ?>">
                    </div>
                </div>
                <div class="search-field">
                    <label for="checkout">
                        <i class="fa-regular fa-calendar-check"></i> <span style="white-space:nowrap">Trả phòng</span>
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
                <button type="submit" class="btn-search"><i class="fa-solid fa-magnifying-glass"></i> Tìm kiếm</button>
            </form>
            <div class="tv-search-utils">
                <?php include __DIR__ . '/includes/near-me-bar.php'; ?>
                <?php
                $keywordInputId = 'keyword';
                include __DIR__ . '/includes/destination-map-picker.php';
                ?>
            </div>
        </div>

        <div class="tv-trust-strip" aria-label="Lợi ích đặt phòng tại BookingOne">
            <div class="tv-trust-card">
                <span class="tv-trust-card__icon"><i class="fa-solid fa-shield-halved"></i></span>
                <div>
                    <strong>Thông tin khách sạn xác minh</strong>
                    <span>Dữ liệu cơ sở lưu trú kiểm duyệt minh bạch</span>
                </div>
            </div>
            <div class="tv-trust-card">
                <span class="tv-trust-card__icon"><i class="fa-solid fa-wand-magic-sparkles"></i></span>
                <div>
                    <strong>Gợi ý thông minh theo nhu cầu</strong>
                    <span>Phù hợp số khách, vị trí &amp; tiện nghi mong muốn</span>
                </div>
            </div>
            <div class="tv-trust-card">
                <span class="tv-trust-card__icon"><i class="fa-solid fa-headset"></i></span>
                <div>
                    <strong>Hỗ trợ đặt phòng 24/7</strong>
                    <span>Tư vấn &amp; xác nhận trực tiếp từ đội ngũ BookingOne</span>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- C. ƯU ĐÃI DÀNH CHO BẠN (CHỈ HIỂN THỊ KHI CÓ CHƯƠNG TRÌNH THỰC TẾ CÒN HIỆU LỰC) -->
<?php if (!empty($activePromos)): ?>
<section class="tv-section" id="uu-dai-danh-cho-ban">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Ưu đãi dành cho bạn</h2>
                <p class="tv-sec-sub">Mã giảm giá đang có hiệu lực áp dụng khi đặt phòng</p>
            </div>
            <a href="<?= BASE_URL ?>ma-giam-gia.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs"></i></a>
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
                        <i class="fa-regular fa-copy"></i> Sao chép
                    </button>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- D. ĐIỂM ĐẾN PHỔ BIẾN (CHỈ TÊN ĐỊA ĐIỂM, KHÔNG HIỆN SỐ LƯỢNG) -->
<section class="tv-section <?= !empty($activePromos) ? 'tv-section--muted' : '' ?>" id="diem-den-pho-bien">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Điểm đến phổ biến</h2>
                <p class="tv-sec-sub">Lựa chọn điểm đến được yêu thích khắp Việt Nam</p>
            </div>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs"></i></a>
        </div>
        <div class="tv-dest-grid">
            <?php foreach ($danhSachTinh as $tinh): ?>
            <a href="<?= BASE_URL ?>tim-kiem.php?tinh_thanh_id=<?= (int)$tinh['Ma_Tinh_Thanh'] ?>&amp;<?= e($cardQuerySuffix) ?>" class="tv-dest-card">
                <img src="<?= imageUrlKhachSan($tinh['Hinh_Anh'], $tinh['Ten_Tinh_Thanh'], $tinh['Ten_Tinh_Thanh']) ?>" alt="<?= e($tinh['Ten_Tinh_Thanh']) ?>" loading="lazy">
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

<!-- E. KHÁCH SẠN NỔI BẬT DẠNG CAROUSEL (TOÀN BỘ CARD CLICK ĐƯỢC, BỎ NÚT ĐẶT LẶP) -->
<section class="tv-section <?= empty($activePromos) ? 'tv-section--muted' : '' ?>" id="khach-san-noi-bat">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Khách sạn nổi bật theo điểm đến</h2>
                <p class="tv-sec-sub">Chạm vào thẻ khách sạn để xem hạng phòng và chi tiết</p>
            </div>
            <a href="<?= BASE_URL ?>khach-san.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs"></i></a>
        </div>

        <div class="tv-city-tabs" role="tablist" aria-label="Lọc khách sạn theo thành phố">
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
                <i class="fa-solid fa-chevron-left"></i>
            </button>
            <div class="tv-hotels-carousel">
                <?php foreach ($tabHotels as $ks):
                    $anhKS = imageUrlKhachSan($ks['Anh_Chinh'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '');
                    $detailHref = BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$ks['Ma_Khach_San'] . '&' . $cardQuerySuffix . '#rooms';
                    $soPhong = (int)($ks['So_Loai_Phong'] ?? 0);
                    $homeRating = boResolveHotelCardRating($ks, $db);
                    $homeIllusMoTa = boGetHotelIllustrativeCaption($ks, $db);
                    $giaTu = isset($ks['Gia_Tu']) && $ks['Gia_Tu'] !== null ? (float)$ks['Gia_Tu'] : 0;
                ?>
                <a href="<?= e($detailHref) ?>" class="tv-hotel-card">
                    <div class="tv-hotel-card__media">
                        <img src="<?= $anhKS ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy">
                        <?php if (!empty($ks['Loai_Hinh'])): ?>
                        <span class="tv-hotel-card__type"><?= e($ks['Loai_Hinh']) ?></span>
                        <?php endif; ?>
                        <?= boRenderIllustrativeMediaBadge($homeIllusMoTa, 'hcard') ?>
                        <?php if ($soPhong > 0): ?>
                        <span class="tv-hotel-card__rooms"><i class="fa-solid fa-bed"></i> <?= $soPhong ?> hạng phòng</span>
                        <?php endif; ?>
                    </div>
                    <div class="tv-hotel-card__body">
                        <div class="tv-hotel-card__meta-row">
                            <span class="tv-hotel-card__loc"><i class="fa-solid fa-location-dot"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></span>
                            <?php if ((int)$ks['So_Sao'] > 0): ?>
                            <span class="tv-hotel-card__stars" aria-label="<?= (int)$ks['So_Sao'] ?> sao">
                                <?php for ($i = 1; $i <= (int)$ks['So_Sao']; $i++): ?><i class="fa-solid fa-star"></i><?php endfor; ?>
                            </span>
                            <?php endif; ?>
                        </div>
                        <h3 class="tv-hotel-card__title"><?= e($ks['Ten_Khach_San']) ?></h3>
                        <div class="tv-hotel-card__rating" <?= !empty($homeRating['scale_note']) ? 'title="' . e($homeRating['scale_note']) . '"' : '' ?>>
                            <?php if (!empty($homeRating['has_reviews'])): ?>
                            <span class="tv-hotel-score"><?= e($homeRating['formatted_score']) ?></span>
                            <span class="tv-hotel-reviews"><?= (int)$homeRating['total_count'] ?> đánh giá</span>
                            <?php else: ?>
                            <span class="tv-hotel-verified" style="color:#64748b"><i class="fa-regular fa-star"></i> Chưa có đánh giá sau lưu trú</span>
                            <?php endif; ?>
                        </div>
                        <div class="tv-hotel-card__foot">
                            <?php if ($giaTu > 0): ?>
                            <div class="tv-hotel-price">
                                <small>Giá mỗi đêm từ</small>
                                <strong><?= number_format($giaTu, 0, ',', '.') ?>đ</strong>
                            </div>
                            <?php else: ?>
                            <span class="tv-hotel-price-note"><?= $soPhong > 0 ? 'Xem bảng giá phòng' : 'Xem thông tin chi tiết' ?></span>
                            <?php endif; ?>
                            <span class="tv-hotel-card__cta">Xem phòng <i class="fa-solid fa-arrow-right"></i></span>
                        </div>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
            <button type="button" class="tv-carousel-btn tv-carousel-btn--next" data-carousel-dir="1" aria-label="Xem tiếp">
                <i class="fa-solid fa-chevron-right"></i>
            </button>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<!-- F. KHÁM PHÁ THEO LOẠI HÌNH LƯU TRÚ -->
<?php if (!empty($loaiHinhList)): ?>
<section class="tv-section tv-section--muted" id="loai-hinh-luu-tru">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Khám phá theo loại hình lưu trú</h2>
                <p class="tv-sec-sub">Từ khách sạn trung tâm đến resort nghỉ dưỡng và homestay</p>
            </div>
        </div>
        <div class="tv-types-grid">
            <?php foreach (array_slice($loaiHinhList, 0, 3) as $lh):
                $typeImg = imageUrlKhachSan($lh['Anh_Dai_Dien'] ?? null, $lh['Loai_Hinh'], '', $lh['Loai_Hinh']);
            ?>
            <a href="<?= BASE_URL ?>khach-san.php?loai_hinh=<?= urlencode($lh['Loai_Hinh']) ?>" class="tv-type-card">
                <img src="<?= $typeImg ?>" alt="<?= e($lh['Loai_Hinh']) ?>" loading="lazy">
                <div class="tv-type-card__overlay">
                    <h3><?= e($lh['Loai_Hinh']) ?></h3>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- G. GỢI Ý PHÙ HỢP VỚI BẠN (KHI CÓ DỮ LIỆU AI) -->
<?php if (!empty($aiRecommendedHotels)): ?>
<section class="tv-section" id="khach-san-danh-cho-ban">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Gợi ý phù hợp với bạn</h2>
                <p class="tv-sec-sub">Lựa chọn nổi bật theo nhu cầu lưu trú hiện tại</p>
            </div>
            <a href="<?= BASE_URL ?>tim-kiem.php" class="tv-sec-link">Tìm nâng cao <i class="fa-solid fa-chevron-right fa-xs"></i></a>
        </div>
        <div class="tv-hotels-grid">
            <?php foreach ($aiRecommendedHotels as $ks):
                $anhAI = imageUrlKhachSan($ks['Anh_Chinh'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '');
                $aiHref = BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$ks['Ma_Khach_San'] . '&' . $cardQuerySuffix . '#rooms';
                $soPhongAI = (int)($ks['So_Loai_Phong'] ?? 0);
                $aiRating = boResolveHotelCardRating($ks, $db);
                $aiIllusMoTa = boGetHotelIllustrativeCaption($ks, $db);
                $giaTuAI = isset($ks['Gia_Tu']) && $ks['Gia_Tu'] !== null ? (float)$ks['Gia_Tu'] : 0;
            ?>
            <a href="<?= e($aiHref) ?>" class="tv-hotel-card">
                <div class="tv-hotel-card__media">
                    <img src="<?= $anhAI ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy">
                    <span class="tv-hotel-card__badge-fit"><i class="fa-solid fa-wand-magic-sparkles"></i> Phù hợp với bạn</span>
                    <?= boRenderIllustrativeMediaBadge($aiIllusMoTa, 'home') ?>
                </div>
                <div class="tv-hotel-card__body">
                    <div class="tv-hotel-card__meta-row">
                        <span class="tv-hotel-card__loc"><i class="fa-solid fa-location-dot"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></span>
                        <?php if ((int)$ks['So_Sao'] > 0): ?>
                        <span class="tv-hotel-card__stars" aria-label="<?= (int)$ks['So_Sao'] ?> sao">
                            <?php for ($i = 1; $i <= (int)$ks['So_Sao']; $i++): ?><i class="fa-solid fa-star"></i><?php endfor; ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    <h3 class="tv-hotel-card__title"><?= e($ks['Ten_Khach_San']) ?></h3>
                    <div class="tv-hotel-card__rating" <?= !empty($aiRating['scale_note']) ? 'title="' . e($aiRating['scale_note']) . '"' : '' ?>>
                        <?php if (!empty($aiRating['has_reviews'])): ?>
                        <span class="tv-hotel-score"><?= e($aiRating['formatted_score']) ?></span>
                        <span class="tv-hotel-reviews"><?= (int)$aiRating['total_count'] ?> đánh giá</span>
                        <?php else: ?>
                        <span class="tv-hotel-verified" style="color:#64748b"><i class="fa-regular fa-star"></i> Chưa có đánh giá sau lưu trú</span>
                        <?php endif; ?>
                    </div>
                    <div class="tv-hotel-card__foot">
                        <?php if ($giaTuAI > 0): ?>
                        <div class="tv-hotel-price">
                            <small>Giá mỗi đêm từ</small>
                            <strong><?= number_format($giaTuAI, 0, ',', '.') ?>đ</strong>
                        </div>
                        <?php else: ?>
                        <span class="tv-hotel-price-note"><?= $soPhongAI > 0 ? 'Xem bảng giá phòng' : 'Xem thông tin chi tiết' ?></span>
                        <?php endif; ?>
                        <span class="tv-hotel-card__cta">Xem phòng <i class="fa-solid fa-arrow-right"></i></span>
                    </div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- KHÁCH SẠN ĐÃ XEM GẦN ĐÂY (CHỈ HIỂN THỊ KHI CÓ LỊCH SỬ THỰC) -->
<?php if (!empty($recentHotels)): ?>
<section class="tv-section tv-section--muted" id="khach-san-da-xem">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Khách sạn bạn đã xem gần đây</h2>
                <p class="tv-sec-sub">Quay lại các lựa chọn bạn đã tham khảo trước đó</p>
            </div>
            <a href="<?= BASE_URL ?>khach-san-da-xem.php" class="tv-sec-link">Xem lịch sử <i class="fa-solid fa-chevron-right fa-xs"></i></a>
        </div>
        <div class="tv-hotels-grid">
            <?php foreach ($recentHotels as $ks):
                $recentImg = imageUrlKhachSan($ks['Anh_Chinh'], $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'], $ks['Loai_Hinh'] ?? '');
                $recentHref = BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$ks['Ma_Khach_San'] . '&' . $cardQuerySuffix . '#rooms';
                $recentIllusMoTa = boGetHotelIllustrativeCaption($ks, $db);
            ?>
            <a href="<?= e($recentHref) ?>" class="tv-hotel-card">
                <div class="tv-hotel-card__media">
                    <img src="<?= $recentImg ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy">
                    <span class="tv-hotel-card__recent"><i class="fa-solid fa-clock"></i> Đã xem</span>
                    <?= boRenderIllustrativeMediaBadge($recentIllusMoTa, 'home') ?>
                </div>
                <div class="tv-hotel-card__body">
                    <div class="tv-hotel-card__loc"><i class="fa-solid fa-location-dot"></i> <?= e($ks['Ten_Tinh_Thanh']) ?></div>
                    <h3 class="tv-hotel-card__title"><?= e($ks['Ten_Khach_San']) ?></h3>
                    <?php if ((int)$ks['So_Sao'] > 0): ?>
                    <div class="tv-hotel-card__stars" aria-label="<?= (int)$ks['So_Sao'] ?> sao">
                        <?php for ($i = 1; $i <= (int)$ks['So_Sao']; $i++): ?><i class="fa-solid fa-star"></i><?php endfor; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- H. CẨM NANG VÀ BÀI VIẾT DU LỊCH (TỪ CAM_NANG_DU_LICH ĐÃ XUẤT BẢN) -->
<?php if (!empty($travelGuides)): ?>
<section class="tv-section" id="cam-nang-du-lich">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Cẩm nang du lịch</h2>
                <p class="tv-sec-sub">Kinh nghiệm chọn điểm đến, hạng phòng và mẹo đặt phòng hữu ích</p>
            </div>
            <a href="<?= BASE_URL ?>cam-nang.php" class="tv-sec-link">Xem tất cả <i class="fa-solid fa-chevron-right fa-xs"></i></a>
        </div>
        <div class="tv-guides-grid">
            <?php foreach ($travelGuides as $g):
                $gCat = $guideCategories[$g['Chuyen_Muc']]['label'] ?? 'Cẩm nang';
                $gImg = imageUrlKhachSan($g['Anh_Dai_Dien'], $g['Tieu_De'], '', 'Khách sạn');
            ?>
            <a href="<?= BASE_URL ?>cam-nang.php?slug=<?= urlencode($g['Slug']) ?>" class="tv-guide-article-card">
                <img src="<?= $gImg ?>" alt="<?= e($g['Tieu_De']) ?>" loading="lazy">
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

<!-- I. HƯỚNG DẪN ĐẶT PHÒNG & HỖ TRỢ -->
<section class="tv-section tv-section--muted" id="huong-dan-dat-phong">
    <div class="container">
        <div class="tv-sec-head">
            <div>
                <h2 class="tv-sec-title">Đặt phòng trên <?= SITE_NAME ?> như thế nào?</h2>
                <p class="tv-sec-sub">Ba bước đơn giản từ tìm kiếm đến nhận phòng</p>
            </div>
            <a href="<?= BASE_URL ?>ho-tro.php" class="tv-sec-link">Trung tâm hỗ trợ <i class="fa-solid fa-chevron-right fa-xs"></i></a>
        </div>
        <div class="tv-guide-grid">
            <div class="tv-guide-card">
                <span class="tv-guide-step">1</span>
                <h3>Tìm kiếm &amp; ghim điểm đến</h3>
                <p>Nhập điểm đến, chọn ngày nhận/trả phòng hoặc ghim trực tiếp vị trí điểm đến trên bản đồ trực tuyến.</p>
            </div>
            <div class="tv-guide-card">
                <span class="tv-guide-step">2</span>
                <h3>Xem phòng &amp; tiện nghi</h3>
                <p>Mở chi tiết khách sạn để xem ảnh, thông tin hạng phòng và các gợi ý phù hợp với số khách.</p>
            </div>
            <div class="tv-guide-card">
                <span class="tv-guide-step">3</span>
                <h3>Gửi yêu cầu hoặc giữ chỗ</h3>
                <p>Gửi yêu cầu tư vấn đặt phòng nhanh chóng và theo dõi phản hồi trực tiếp trong tài khoản.</p>
            </div>
        </div>
    </div>
</section>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    // Dynamic Nights Badge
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

    // City Tabs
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

    // Hotel Carousel Prev/Next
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

    // Copy Promo Code
    document.querySelectorAll('[data-copy-code]').forEach(function(btn){
        btn.addEventListener('click', function(){
            var code = btn.getAttribute('data-copy-code') || '';
            if (!code) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).catch(function(){});
            }
            btn.classList.add('is-copied');
            btn.innerHTML = '<i class="fa-solid fa-check"></i> Đã sao chép';
            setTimeout(function(){
                btn.classList.remove('is-copied');
                btn.innerHTML = '<i class="fa-regular fa-copy"></i> Sao chép';
            }, 2000);
        });
    });
})();
</script>
<style>
.search-field{position:relative}.bo-autocomplete{position:absolute;z-index:40;left:0;right:0;top:calc(100% + 8px);background:#fff;border:1px solid #dbe4ee;border-radius:12px;box-shadow:0 14px 35px rgba(15,23,42,.18);max-height:320px;overflow:auto;padding:6px}.bo-autocomplete__item{width:100%;border:0;background:#fff;display:flex;justify-content:space-between;align-items:center;gap:10px;text-align:left;padding:10px 12px;border-radius:8px;color:#0f172a;cursor:pointer}.bo-autocomplete__item:hover,.bo-autocomplete__item.is-active{background:#eff8ff;color:#0369a1}.bo-autocomplete__item small{color:#64748b;white-space:nowrap}@media(max-width:600px){.bo-autocomplete{position:fixed;left:12px;right:12px;top:150px;max-height:55vh}}
#customerDestPickerWrap #selectedDestBadge{display:inline-block;white-space:nowrap;max-width:100%;overflow:hidden;text-overflow:ellipsis;vertical-align:middle}
#customerDestPickerWrap [style*="min-width:220px"]{min-width:0!important}
</style>

<?php include 'includes/footer.php'; ?>
