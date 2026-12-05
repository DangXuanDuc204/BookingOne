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
$hotels       = [];

if ($q !== '') {
    $needle = $fold(mb_substr($q, 0, 80, 'UTF-8'));
    $aliases = [
        'hcm' => 'ho chi minh', 'tphcm' => 'ho chi minh', 'sai gon' => 'ho chi minh', 'saigon' => 'ho chi minh',
        'hn'  => 'ha noi', 'dn' => 'da nang', 'pq' => 'phu quoc', 'vt' => 'vung tau', 'dl' => 'da lat',
    ];
    $needleAlt = $aliases[$needle] ?? $needle;

    // 2a. Tìm thành phố / tỉnh có khách sạn công khai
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
    foreach ($db->query($sqlCities)->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cNorm = $fold((string)$c['name']);
        if (str_contains($cNorm, $needle) || str_contains($cNorm, $needleAlt)) {
            [$lat, $lng] = $resolveCityCoords((int)$c['id'], $c['avg_lat'], $c['avg_lng']);
            $destinations[] = [
                'id'          => (int)$c['id'],
                'name'        => (string)$c['name'],
                'subtitle'    => 'Việt Nam',
                'type'        => 'city',
                'badge'       => 'Thành phố',
                'hotel_count' => (int)$c['hotel_count'],
                'lat'         => $lat,
                'lng'         => $lng,
                'source'      => 'db_province',
            ];
            if (count($destinations) >= 6) {
                break;
            }
        }
    }

    // 2b. Tìm khách sạn công khai khớp tên, địa chỉ hoặc tỉnh/thành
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
    foreach ($db->query($sqlHotels)->fetchAll(PDO::FETCH_ASSOC) as $h) {
        $hay = $fold($h['name'] . ' ' . $h['address'] . ' ' . $h['city_name']);
        if (str_contains($hay, $needle) || str_contains($hay, $needleAlt)) {
            $lat = ($h['lat'] !== null && (float)$h['lat'] >= 8.0 && (float)$h['lat'] <= 24.0) ? (float)$h['lat'] : null;
            $lng = ($h['lng'] !== null && (float)$h['lng'] >= 102.0 && (float)$h['lng'] <= 110.0) ? (float)$h['lng'] : null;
            $sub = trim((string)$h['city_name'] . ', Việt Nam', ', ');
            if ($h['address'] !== '') {
                $sub = mb_strimwidth((string)$h['address'], 0, 52, '…', 'UTF-8') . ' · ' . $h['city_name'];
            }
            $hotels[] = [
                'id'          => (int)$h['id'],
                'name'        => (string)$h['name'],
                'subtitle'    => $sub,
                'type'        => 'hotel',
                'badge'       => 'Khách sạn',
                'hotel_count' => null,
                'lat'         => $lat,
                'lng'         => $lng,
                'source'      => 'db_hotel',
            ];
            if (count($hotels) >= 8) {
                break;
            }
        }
    }
}

echo json_encode([
    'popular'      => $popular,
    'destinations' => $destinations,
    'hotels'       => $hotels,
    'query'        => $q,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
