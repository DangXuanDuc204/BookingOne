<?php
/**
 * ajax/search-destinations.php — Endpoint JSON gợi ý điểm đến & khách sạn kiểu Traveloka.
 * Chỉ truy vấn khách sạn công khai (Trang_Thai IN ('active','reference') AND COALESCE(An_Danh_Muc_Chinh,0)=0).
 */
require_once dirname(__DIR__) . '/config/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=30');

$db = (new Database())->getConnection();
$q  = trim((string)($_GET['q'] ?? ''));

$provPath = dirname(__DIR__) . '/assets/data/vietnam-provinces.json';
$provinceCenters = is_file($provPath) ? (json_decode((string)file_get_contents($provPath), true) ?: []) : [];

$fold = static function (string $text): string {
    if (function_exists('normalizeSearchAscii')) {
        return normalizeSearchAscii($text);
    }
    return mb_strtolower(trim($text), 'UTF-8');
};

$resolveCityCoords = static function (int $tid, $avgLat, $avgLng) use ($provinceCenters): array {
    $lat = is_numeric($avgLat) ? round((float)$avgLat, 6) : null;
    $lng = is_numeric($avgLng) ? round((float)$avgLng, 6) : null;
    if (($lat === null || $lng === null) && isset($provinceCenters[(string)$tid])) {
        $lat = (float)$provinceCenters[(string)$tid]['lat'];
        $lng = (float)$provinceCenters[(string)$tid]['lng'];
    }
    return [$lat, $lng];
};

// 1. Điểm đến phổ biến (xếp theo số lượng khách sạn công khai nhiều nhất tại Việt Nam)
$sqlPopular = "
    SELECT tt.Ma_Tinh_Thanh AS id,
           tt.Ten_Tinh_Thanh AS name,
           COUNT(k.Ma_Khach_San) AS hotel_count,
           AVG(CASE WHEN k.Vi_Do BETWEEN 8.0 AND 24.0 AND k.Kinh_Do BETWEEN 102.0 AND 110.0 THEN k.Vi_Do END) AS avg_lat,
           AVG(CASE WHEN k.Vi_Do BETWEEN 8.0 AND 24.0 AND k.Kinh_Do BETWEEN 102.0 AND 110.0 THEN k.Kinh_Do END) AS avg_lng
    FROM   TINH_THANH tt
    JOIN   KHACHSAN k ON k.Ma_Tinh_Thanh = tt.Ma_Tinh_Thanh
    WHERE  tt.Trang_Thai = 'active'
      AND  k.Trang_Thai IN ('active', 'reference')
      AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
    GROUP  BY tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh
    ORDER  BY hotel_count DESC, tt.Ten_Tinh_Thanh ASC
    LIMIT  8
";
$popularRows = $db->query($sqlPopular)->fetchAll(PDO::FETCH_ASSOC);
$popular = [];
foreach ($popularRows as $r) {
    [$lat, $lng] = $resolveCityCoords((int)$r['id'], $r['avg_lat'], $r['avg_lng']);
    $popular[] = [
        'id'          => (int)$r['id'],
        'name'        => (string)$r['name'],
        'subtitle'    => 'Việt Nam',
        'type'        => 'city',
        'badge'       => 'Thành phố',
        'hotel_count' => (int)$r['hotel_count'],
        'lat'         => $lat,
        'lng'         => $lng,
        'source'      => 'db_province',
    ];
}

$destinations = [];
$landmarks    = [];
$hotels       = [];
$popularLandmarks = [];

$allLandmarkRows = function_exists('boLoadActiveLandmarks') ? boLoadActiveLandmarks($db) : [];
$landmarkTypeLabels = [
    'bai_bien'            => 'Bãi biển',
    'cho_dem'             => 'Chợ & Ẩm thực',
    'trung_tam'           => 'Trung tâm',
    'khu_du_lich'         => 'Khu du lịch',
    'di_tich'             => 'Di tích',
    'san_bay'             => 'Sân bay',
    'khu_cong_nghiep'     => 'Khu công nghiệp',
    'trung_tam_thuong_mai'=> 'TTTM',
    'ho_cong_vien'        => 'Hồ & Công viên',
    'khac'                => 'Địa danh',
];
$featuredSlugs = ['khu-du-lich-dai-nam', 'cho-ben-thanh', 'bai-sau-thuy-van', 'cho-da-lat', 'bien-my-khe', 'ho-hoan-kiem'];
foreach ($allLandmarkRows as $lmRow) {
    if (in_array((string)$lmRow['Slug'], $featuredSlugs, true)) {
        $popularLandmarks[] = [
            'id'                => (int)$lmRow['Ma_Dia_Danh'],
            'slug'              => (string)$lmRow['Slug'],
            'name'              => (string)$lmRow['Ten_Dia_Danh'],
            'subtitle'          => (string)($lmRow['Khu_Vuc_Du_Lich'] ?: $lmRow['Ten_Tinh_Thanh']) . ' · ' . ($landmarkTypeLabels[$lmRow['Loai_Dia_Danh']] ?? 'Địa danh'),
            'type'              => 'landmark',
            'badge'             => 'Địa danh',
            'hotel_count'       => null,
            'lat'               => round((float)$lmRow['Vi_Do'], 7),
            'lng'               => round((float)$lmRow['Kinh_Do'], 7),
            'default_radius_km' => (float)$lmRow['Ban_Kinh_Mac_Dinh_Km'],
            'tinh_thanh_id'     => (int)$lmRow['Ma_Tinh_Thanh'],
            'source'            => 'db_landmark',
        ];
    }
}

if ($q !== '') {
    $hasWordMatch = static function (string $hay, string $term): bool {
        if ($hay === '' || $term === '') {
            return false;
        }
        return preg_match('/(?:^|\s)' . preg_quote($term, '/') . '(?:\s|$)/', $hay) === 1;
    };

    $needle = $fold(mb_substr($q, 0, 80, 'UTF-8'));
    // Tách tiền tố tự nhiên "Khách sạn gần ...", "gần ..." để khớp địa danh và tỉnh thành chính xác
    $strippedNeedle = (string)preg_replace('/^(?:khach san|resort|homestay|biet thu|villa|can ho|hostel|phong|cho nghi)?\s*(?:o\s+)?(?:gan khu vuc|gan khu|khu vuc|gan|quanh|near|close to)\s+/i', '', $needle);
    $strippedNeedle = trim($strippedNeedle);
    if ($strippedNeedle === '') {
        $strippedNeedle = $needle;
    }

    $aliases = [
        'hcm'                   => 'ho chi minh',
        'tp hcm'                => 'ho chi minh',
        'tphcm'                 => 'ho chi minh',
        'tp ho chi minh'        => 'ho chi minh',
        'thanh pho ho chi minh' => 'ho chi minh',
        'sai gon'               => 'ho chi minh',
        'saigon'                => 'ho chi minh',
        'sapa'                  => 'sa pa',
        'sa pa'                 => 'sa pa',
        'hn'                    => 'ha noi',
        'hanoi'                 => 'ha noi',
        'dn'                    => 'da nang',
        'danang'                => 'da nang',
        'pq'                    => 'phu quoc',
        'phuquoc'               => 'phu quoc',
        'vt'                    => 'vung tau',
        'vungtau'               => 'vung tau',
        'ho tram'               => 'vung tau',
        'hotram'                => 'vung tau',
        'ba ria vung tau'       => 'vung tau',
        'bd'                    => 'binh duong',
        'binh duong'            => 'binh duong',
        'binhduong'             => 'binh duong',
        'thu dau mot'           => 'binh duong',
        'thudaumot'             => 'binh duong',
        'thuan an'              => 'binh duong',
        'di an'                 => 'binh duong',
        'dl'                    => 'da lat',
        'dalat'                 => 'da lat',
        'hoian'                 => 'hoi an',
        'nhatrang'              => 'nha trang',
        'halong'                => 'ha long',
        'quynhon'               => 'quy nhon',
        'tp hue'                => 'hue',
        'thua thien hue'        => 'hue',
    ];
    $canonical = $aliases[$strippedNeedle] ?? ($aliases[$needle] ?? $strippedNeedle);
    $needles = array_values(array_unique(array_filter([$canonical, $strippedNeedle, $needle], static fn($v) => $v !== '')));
    $needleCompact = str_replace(' ', '', $canonical);

    // 2.0 Tìm địa danh du lịch (41 địa danh xác minh trong DIA_DANH_DU_LICH)
    $scoredLandmarks = [];
    foreach ($allLandmarkRows as $idx => $lm) {
        $lmNameNorm = $fold((string)($lm['Ten_Khong_Dau'] ?: $lm['Ten_Dia_Danh']));
        $lmKwNorm   = $fold((string)($lm['Tu_Khoa_Tim_Kiem'] ?? ''));
        $lmAreaNorm = $fold((string)($lm['Khu_Vuc_Du_Lich'] ?? $lm['Ten_Tinh_Thanh'] ?? ''));
        $lmSlugSp   = str_replace('-', ' ', strtolower((string)$lm['Slug']));
        $lmCompact  = str_replace(' ', '', $lmNameNorm);
        $sCompact   = str_replace(' ', '', $strippedNeedle);

        $tier = 0;
        if ($lmNameNorm === $strippedNeedle || $lmSlugSp === $strippedNeedle || ($sCompact !== '' && $lmCompact === $sCompact)) {
            $tier = 1;
        } elseif ($hasWordMatch($lmNameNorm, $strippedNeedle) || (strlen($strippedNeedle) >= 4 && str_contains($lmNameNorm, $strippedNeedle))) {
            $tier = 2;
        } elseif ($hasWordMatch($lmKwNorm, $strippedNeedle) || (strlen($strippedNeedle) >= 4 && str_contains($lmKwNorm, $strippedNeedle))) {
            $tier = 3;
        } elseif ($lmAreaNorm === $canonical || $hasWordMatch($lmAreaNorm, $canonical)) {
            $tier = 4;
        }
        if ($tier > 0) {
            $scoredLandmarks[] = [
                'tier' => $tier,
                'idx'  => $idx,
                'item' => [
                    'id'                => (int)$lm['Ma_Dia_Danh'],
                    'slug'              => (string)$lm['Slug'],
                    'name'              => (string)$lm['Ten_Dia_Danh'],
                    'subtitle'          => (string)($lm['Khu_Vuc_Du_Lich'] ?: $lm['Ten_Tinh_Thanh']) . ' · ' . ($landmarkTypeLabels[$lm['Loai_Dia_Danh']] ?? 'Địa danh'),
                    'type'              => 'landmark',
                    'badge'             => 'Địa danh',
                    'hotel_count'       => null,
                    'lat'               => round((float)$lm['Vi_Do'], 7),
                    'lng'               => round((float)$lm['Kinh_Do'], 7),
                    'default_radius_km' => (float)$lm['Ban_Kinh_Mac_Dinh_Km'],
                    'tinh_thanh_id'     => (int)$lm['Ma_Tinh_Thanh'],
                    'source'            => 'db_landmark',
                ],
            ];
        }
    }
    usort($scoredLandmarks, static function (array $a, array $b): int {
        if ($a['tier'] !== $b['tier']) return $a['tier'] <=> $b['tier'];
        return $a['idx'] <=> $b['idx'];
    });
    foreach (array_slice($scoredLandmarks, 0, 6) as $sl) {
        $landmarks[] = $sl['item'];
    }

    // 2a. Tìm thành phố / tỉnh có khách sạn công khai (ưu tiên khớp chính xác/từ khóa tỉnh-thành)
    $sqlCities = "
        SELECT tt.Ma_Tinh_Thanh AS id,
               tt.Ten_Tinh_Thanh AS name,
               COUNT(k.Ma_Khach_San) AS hotel_count,
               AVG(CASE WHEN k.Vi_Do BETWEEN 8.0 AND 24.0 AND k.Kinh_Do BETWEEN 102.0 AND 110.0 THEN k.Vi_Do END) AS avg_lat,
               AVG(CASE WHEN k.Vi_Do BETWEEN 8.0 AND 24.0 AND k.Kinh_Do BETWEEN 102.0 AND 110.0 THEN k.Kinh_Do END) AS avg_lng
        FROM   TINH_THANH tt
        JOIN   KHACHSAN k ON k.Ma_Tinh_Thanh = tt.Ma_Tinh_Thanh
        WHERE  tt.Trang_Thai = 'active'
          AND  k.Trang_Thai IN ('active', 'reference')
          AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        GROUP  BY tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh
        ORDER  BY hotel_count DESC, tt.Ten_Tinh_Thanh ASC
    ";
    $scoredCities = [];
    foreach ($db->query($sqlCities)->fetchAll(PDO::FETCH_ASSOC) as $idx => $c) {
        $cNorm = $fold((string)$c['name']);
        $cCompact = str_replace(' ', '', $cNorm);
        $tier = 0;
        if ($cNorm === $canonical || $cCompact === $needleCompact) {
            $tier = 1;
        } elseif ($hasWordMatch($cNorm, $canonical)) {
            $tier = 2;
        } else {
            foreach ($needles as $t) {
                if (strlen($t) >= 3 && (str_contains($cNorm, $t) || str_contains($cCompact, str_replace(' ', '', $t)))) {
                    $tier = 3;
                    break;
                }
            }
        }
        if ($tier > 0) {
            [$lat, $lng] = $resolveCityCoords((int)$c['id'], $c['avg_lat'], $c['avg_lng']);
            $scoredCities[] = [
                'tier' => $tier,
                'idx'  => $idx,
                'item' => [
                    'id'          => (int)$c['id'],
                    'name'        => (string)$c['name'],
                    'subtitle'    => 'Việt Nam',
                    'type'        => 'city',
                    'badge'       => 'Thành phố',
                    'hotel_count' => (int)$c['hotel_count'],
                    'lat'         => $lat,
                    'lng'         => $lng,
                    'source'      => 'db_province',
                ],
            ];
        }
    }
    usort($scoredCities, static function (array $a, array $b): int {
        if ($a['tier'] !== $b['tier']) {
            return $a['tier'] <=> $b['tier'];
        }
        return $a['idx'] <=> $b['idx'];
    });
    foreach (array_slice($scoredCities, 0, 6) as $sc) {
        $destinations[] = $sc['item'];
    }

    // 2b. Tìm khách sạn công khai: ưu tiên khớp tỉnh/thành phố (tier 1) > khớp tên KS (tier 2) > khớp địa chỉ (tier 3)
    $sqlHotels = "
        SELECT k.Ma_Khach_San AS id,
               k.Ten_Khach_San AS name,
               COALESCE(k.Dia_Chi, '') AS address,
               tt.Ten_Tinh_Thanh AS city_name,
               k.Vi_Do AS lat,
               k.Kinh_Do AS lng
        FROM   KHACHSAN k
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE  k.Trang_Thai IN ('active', 'reference')
          AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        ORDER  BY (k.Trang_Thai = 'active') DESC, k.Noi_Bat DESC, k.So_Sao DESC, k.Ma_Khach_San ASC
    ";
    $scoredHotels = [];
    foreach ($db->query($sqlHotels)->fetchAll(PDO::FETCH_ASSOC) as $idx => $h) {
        $cityNorm    = $fold((string)$h['city_name']);
        $cityCompact = str_replace(' ', '', $cityNorm);
        $nameNorm    = $fold((string)$h['name']);
        $nameCompact = str_replace(' ', '', $nameNorm);
        $addrNorm    = $fold((string)$h['address']);

        $tier = 0;
        if ($cityNorm === $canonical || $cityCompact === $needleCompact || $hasWordMatch($cityNorm, $canonical)) {
            $tier = 1;
        } elseif ($hasWordMatch($nameNorm, $canonical) || str_contains($nameCompact, $needleCompact)) {
            $tier = 2;
        } else {
            foreach ($needles as $t) {
                if ($hasWordMatch($nameNorm, $t) || (strlen($t) >= 4 && str_contains($nameNorm, $t))) {
                    $tier = 2;
                    break;
                }
            }
            if ($tier === 0) {
                foreach ($needles as $t) {
                    if ($hasWordMatch($addrNorm, $t) || (strlen($t) >= 5 && str_contains($addrNorm, $t))) {
                        $tier = 3;
                        break;
                    }
                }
            }
        }

        if ($tier > 0) {
            $lat = ($h['lat'] !== null && (float)$h['lat'] >= 8.0 && (float)$h['lat'] <= 24.0) ? (float)$h['lat'] : null;
            $lng = ($h['lng'] !== null && (float)$h['lng'] >= 102.0 && (float)$h['lng'] <= 110.0) ? (float)$h['lng'] : null;
            $sub = trim((string)$h['city_name'] . ', Việt Nam', ', ');
            if ($h['address'] !== '') {
                $sub = mb_strimwidth((string)$h['address'], 0, 52, '…', 'UTF-8') . ' · ' . $h['city_name'];
            }
            $scoredHotels[] = [
                'tier' => $tier,
                'idx'  => $idx,
                'item' => [
                    'id'          => (int)$h['id'],
                    'name'        => (string)$h['name'],
                    'subtitle'    => $sub,
                    'type'        => 'hotel',
                    'badge'       => 'Khách sạn',
                    'hotel_count' => null,
                    'lat'         => $lat,
                    'lng'         => $lng,
                    'source'      => 'db_hotel',
                ],
            ];
        }
    }
    usort($scoredHotels, static function (array $a, array $b): int {
        if ($a['tier'] !== $b['tier']) {
            return $a['tier'] <=> $b['tier'];
        }
        return $a['idx'] <=> $b['idx'];
    });
    foreach (array_slice($scoredHotels, 0, 8) as $sh) {
        $hotels[] = $sh['item'];
    }
}

echo json_encode([
    'popular'           => $popular,
    'popular_landmarks' => $popularLandmarks,
    'destinations'      => $destinations,
    'landmarks'         => $landmarks,
    'hotels'            => $hotels,
    'query'             => $q,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
