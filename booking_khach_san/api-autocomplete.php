<?php
require_once __DIR__ . '/config/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=30');

$db = (new Database())->getConnection();
$q = trim((string)($_GET['q'] ?? ''));
$items = [];

if ($q === '') {
    $sql = "SELECT tt.Ma_Tinh_Thanh id, tt.Ten_Tinh_Thanh label, 'destination' type,
                   COUNT(k.Ma_Khach_San) hotel_count
            FROM TINH_THANH tt JOIN KHACHSAN k ON k.Ma_Tinh_Thanh=tt.Ma_Tinh_Thanh
            WHERE tt.Trang_Thai='active'
              AND k.Trang_Thai IN ('active', 'reference')
              AND COALESCE(k.An_Danh_Muc_Chinh,0)=0
            GROUP BY tt.Ma_Tinh_Thanh,tt.Ten_Tinh_Thanh
            ORDER BY hotel_count DESC, label ASC LIMIT 8";
    $items = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} else {
    $fold = static function (string $text): string {
        if (function_exists('normalizeSearchAscii')) {
            return normalizeSearchAscii($text);
        }
        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = strtr($text, [
            'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
            'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
            'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
            'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d'
        ]);
        $text = (string)preg_replace('/[^a-z0-9\s]+/', ' ', $text);
        return trim((string)preg_replace('/\s+/', ' ', $text));
    };

    $hasWordMatch = static function (string $hay, string $term): bool {
        if ($hay === '' || $term === '') {
            return false;
        }
        return preg_match('/(?:^|\s)' . preg_quote($term, '/') . '(?:\s|$)/', $hay) === 1;
    };

    $needle = $fold(mb_substr($q, 0, 80, 'UTF-8'));
    $aliases = [
        'hcm' => 'ho chi minh',
        'tp hcm' => 'ho chi minh',
        'tphcm' => 'ho chi minh',
        'tp ho chi minh' => 'ho chi minh',
        'thanh pho ho chi minh' => 'ho chi minh',
        'sai gon' => 'ho chi minh',
        'saigon' => 'ho chi minh',
        'sapa' => 'sa pa',
        'sa pa' => 'sa pa',
        'hn' => 'ha noi',
        'hanoi' => 'ha noi',
        'dn' => 'da nang',
        'danang' => 'da nang',
        'pq' => 'phu quoc',
        'phuquoc' => 'phu quoc',
        'vt' => 'vung tau',
        'vungtau' => 'vung tau',
        'dl' => 'da lat',
        'dalat' => 'da lat',
        'hoian' => 'hoi an',
        'nhatrang' => 'nha trang',
        'halong' => 'ha long',
        'quynhon' => 'quy nhon',
        'tp hue' => 'hue',
        'thua thien hue' => 'hue',
    ];
    $canonical = $aliases[$needle] ?? $needle;
    $needles = array_values(array_unique(array_filter([$canonical, $needle], static fn($v) => $v !== '')));
    $needleCompact = str_replace(' ', '', $canonical);

    // 1. Destinations (provinces/cities) ranked first
    $cityRows = $db->query("
        SELECT tt.Ma_Tinh_Thanh AS id,
               tt.Ten_Tinh_Thanh AS label,
               'destination' AS type,
               COUNT(k.Ma_Khach_San) AS hotel_count
        FROM TINH_THANH tt
        JOIN KHACHSAN k ON k.Ma_Tinh_Thanh = tt.Ma_Tinh_Thanh
        WHERE tt.Trang_Thai = 'active'
          AND k.Trang_Thai IN ('active', 'reference')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        GROUP BY tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh
        ORDER BY hotel_count DESC, label ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $matchedCities = [];
    foreach ($cityRows as $idx => $c) {
        $cNorm = $fold((string)$c['label']);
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
            $matchedCities[] = ['tier' => $tier, 'idx' => $idx, 'row' => $c];
        }
    }
    usort($matchedCities, static function (array $a, array $b): int {
        if ($a['tier'] !== $b['tier']) {
            return $a['tier'] <=> $b['tier'];
        }
        return $a['idx'] <=> $b['idx'];
    });
    foreach (array_slice($matchedCities, 0, 4) as $mc) {
        $items[] = $mc['row'];
    }

    // 2. Active & reference hotels ranked: city/province match > hotel name match > address match
    $hotelRows = $db->query("
        SELECT k.Ma_Khach_San AS id,
               k.Ten_Khach_San AS label,
               'hotel' AS type,
               1 AS hotel_count,
               COALESCE(k.Dia_Chi, '') AS address,
               tt.Ten_Tinh_Thanh AS city_name
        FROM KHACHSAN k
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE k.Trang_Thai IN ('active', 'reference')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        ORDER BY (k.Trang_Thai = 'active') DESC, k.Noi_Bat DESC, k.So_Sao DESC, k.Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $matchedHotels = [];
    foreach ($hotelRows as $idx => $h) {
        $cityNorm = $fold((string)$h['city_name']);
        $cityCompact = str_replace(' ', '', $cityNorm);
        $nameNorm = $fold((string)$h['label']);
        $nameCompact = str_replace(' ', '', $nameNorm);
        $addrNorm = $fold((string)$h['address']);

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
            $matchedHotels[] = [
                'tier' => $tier,
                'idx'  => $idx,
                'row'  => [
                    'id'          => $h['id'],
                    'label'       => $h['label'],
                    'type'        => $h['type'],
                    'hotel_count' => $h['hotel_count'],
                ],
            ];
        }
    }
    usort($matchedHotels, static function (array $a, array $b): int {
        if ($a['tier'] !== $b['tier']) {
            return $a['tier'] <=> $b['tier'];
        }
        return $a['idx'] <=> $b['idx'];
    });

    $remaining = max(0, 10 - count($items));
    foreach (array_slice($matchedHotels, 0, $remaining) as $mh) {
        $items[] = $mh['row'];
    }
}
echo json_encode(['items'=>$items, 'query'=>$q], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
