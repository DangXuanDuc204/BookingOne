<?php
/**
 * ajax/geocode-cache.php — [BC178 W2-MAP-03] Polite 30-Day Cached Geocode Proxy
 *
 * Security & Compliance:
 * - GET-only JSON endpoint (mode=search|reverse).
 * - Strict 30-day local file TTL cache stored OUTSIDE webroot (BookingOne/storage/cache/geocode/).
 * - Normalized query / 4-decimal rounded coordinate SHA-256 cache keys.
 * - Strict file-locked global throttle (>= 1.1s between upstream Nominatim requests, <= 0.9 req/s).
 * - Identifying User-Agent header: 'BookingOne/1.0 (+academic-thesis-local)'.
 * - SSRF-safe: ONLY hardcoded https://nominatim.openstreetmap.org endpoint (zero user-controlled hosts).
 * - Offline-safe: cache-first + local DB (DIA_DANH_DU_LICH, TINH_THANH, KHACHSAN) fallback so it
 *   NEVER crashes when external network is disabled or rate-limited.
 */

require_once dirname(__DIR__) . '/config/config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!defined('BO_GEOCODE_TTL_SEC')) {
    define('BO_GEOCODE_TTL_SEC', 30 * 86400); // 30 days
}
if (!defined('BO_GEOCODE_MIN_INTERVAL_SEC')) {
    define('BO_GEOCODE_MIN_INTERVAL_SEC', 1.1); // <= 0.9 req/sec Nominatim politeness
}
if (!defined('BO_GEOCODE_USER_AGENT')) {
    define('BO_GEOCODE_USER_AGENT', 'BookingOne/1.0 (+academic-thesis-local)');
}

/**
 * Resolve & ensure outside-webroot cache directory BookingOne/storage/cache/geocode/.
 */
function boGeocodeCacheDir(): string
{
    $projectRoot = dirname(dirname(__DIR__)); // D:\Do_An_Tot_Nghiep\BookingOne
    $dir = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'geocode';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $htPath = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_dir($dir) && !is_file($htPath)) {
        @file_put_contents($htPath, "Require all denied\nDeny from all\n", LOCK_EX);
    }
    return $dir;
}

function boGeocodeNormalizeQuery(string $raw): string
{
    $s = trim(mb_substr($raw, 0, 160, 'UTF-8'));
    $s = (string)preg_replace('/\s+/u', ' ', $s);
    return mb_strtolower($s, 'UTF-8');
}

function boGeocodeReadCache(string $cacheFile): ?array
{
    if (!is_file($cacheFile)) {
        return null;
    }
    $mtime = @filemtime($cacheFile);
    if ($mtime === false || (time() - $mtime) > BO_GEOCODE_TTL_SEC) {
        return null;
    }
    $raw = @file_get_contents($cacheFile);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || empty($decoded['results_ready'])) {
        return null;
    }
    $decoded['_cache_age_sec'] = max(0, time() - $mtime);
    return $decoded;
}

function boGeocodeWriteCache(string $cacheDir, string $cacheFile, array $payload): bool
{
    if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
        return false;
    }
    $payload['results_ready'] = true;
    $payload['cached_at']     = gmdate('c');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || strlen($json) > 65536) {
        return false;
    }
    $tmp = $cacheFile . '.' . getmypid() . '.' . substr(md5((string)microtime(true)), 0, 6) . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $cacheFile)) {
        @copy($tmp, $cacheFile);
        @unlink($tmp);
    }
    return true;
}

/**
 * Search local BookingOne DB (DIA_DANH_DU_LICH, TINH_THANH, KHACHSAN exact coords) as fast offline-safe source.
 */
function boGeocodeLocalSearch(PDO $db, string $qNorm, int $limit = 6): array
{
    $results = [];
    $seenKey = [];
    $fold = static function (string $t): string {
        return function_exists('normalizeSearchAscii') ? normalizeSearchAscii($t) : mb_strtolower(trim($t), 'UTF-8');
    };
    $qFold = $fold($qNorm);
    $likeParam = '%' . $qNorm . '%';
    $likeFold  = '%' . $qFold . '%';

    // 1. Landmarks (41 verified POIs)
    try {
        $stLm = $db->prepare("
            SELECT dd.Ten_Dia_Danh, dd.Khu_Vuc_Du_Lich, tt.Ten_Tinh_Thanh, dd.Vi_Do, dd.Kinh_Do
            FROM   DIA_DANH_DU_LICH dd
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = dd.Ma_Tinh_Thanh
            WHERE  dd.Trang_Thai = 'active'
              AND  (LOWER(dd.Ten_Dia_Danh) LIKE :q1 OR LOWER(COALESCE(dd.Ten_Khong_Dau, '')) LIKE :q2 OR LOWER(COALESCE(dd.Tu_Khoa_Tim_Kiem, '')) LIKE :q3)
            ORDER  BY dd.Ma_Dia_Danh ASC
            LIMIT  4
        ");
        $stLm->execute([':q1' => $likeParam, ':q2' => $likeFold, ':q3' => $likeFold]);
        foreach ($stLm->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lat = round((float)$r['Vi_Do'], 6);
            $lng = round((float)$r['Kinh_Do'], 6);
            if ($lat < 8.0 || $lat > 24.0 || $lng < 102.0 || $lng > 110.0) continue;
            $city = (string)($r['Khu_Vuc_Du_Lich'] ?: $r['Ten_Tinh_Thanh'] ?: '');
            $disp = trim((string)$r['Ten_Dia_Danh'] . ($city !== '' ? ', ' . $city : '') . ', Việt Nam');
            $k = $lat . ',' . $lng;
            if (isset($seenKey[$k])) continue;
            $seenKey[$k] = true;
            $results[] = [
                'display_name' => $disp,
                'name'         => (string)$r['Ten_Dia_Danh'],
                'city'         => $city,
                'lat'          => $lat,
                'lng'          => $lng,
                'type'         => 'landmark',
                'source'       => 'local_db_landmark',
            ];
        }
    } catch (Throwable $e) {
        // Ignore and continue
    }

    // 2. Public exact-coordinate hotels matching street address or hotel name
    try {
        $stKs = $db->prepare("
            SELECT k.Ten_Khach_San, k.Dia_Chi, tt.Ten_Tinh_Thanh, k.Vi_Do, k.Kinh_Do
            FROM   KHACHSAN k
            JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            WHERE  k.Trang_Thai IN ('active', 'reference')
              AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND  COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0
              AND  k.Vi_Do BETWEEN 8.0 AND 24.0
              AND  k.Kinh_Do BETWEEN 102.0 AND 110.0
              AND  (LOWER(k.Ten_Khach_San) LIKE :q1 OR LOWER(COALESCE(k.Dia_Chi, '')) LIKE :q2)
            ORDER  BY (k.Trang_Thai = 'active') DESC, k.Ma_Khach_San ASC
            LIMIT  4
        ");
        $stKs->execute([':q1' => $likeParam, ':q2' => $likeParam]);
        foreach ($stKs->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (count($results) >= $limit) break;
            $lat = round((float)$r['Vi_Do'], 6);
            $lng = round((float)$r['Kinh_Do'], 6);
            $k = $lat . ',' . $lng;
            if (isset($seenKey[$k])) continue;
            $seenKey[$k] = true;
            $addr = trim((string)($r['Dia_Chi'] ?? ''));
            $city = trim((string)($r['Ten_Tinh_Thanh'] ?? ''));
            $results[] = [
                'display_name' => $addr !== '' ? $addr : ((string)$r['Ten_Khach_San'] . ', ' . $city),
                'name'         => (string)$r['Ten_Khach_San'],
                'city'         => $city,
                'lat'          => $lat,
                'lng'          => $lng,
                'type'         => 'hotel_address',
                'source'       => 'local_db_hotel',
            ];
        }
    } catch (Throwable $e) {
        // Ignore
    }

    // 3. Provinces / Tourist cities
    $provPath = dirname(__DIR__) . '/assets/data/vietnam-provinces.json';
    $provCenters = is_file($provPath) ? (json_decode((string)file_get_contents($provPath), true) ?: []) : [];
    try {
        $stTt = $db->prepare("
            SELECT tt.Ma_Tinh_Thanh, tt.Ten_Tinh_Thanh
            FROM   TINH_THANH tt
            WHERE  tt.Trang_Thai = 'active'
            ORDER  BY tt.Ma_Tinh_Thanh ASC
        ");
        $stTt->execute();
        foreach ($stTt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (count($results) >= $limit) break;
            $name = (string)$r['Ten_Tinh_Thanh'];
            $nFold = $fold($name);
            if ($nFold === '' || (strpos($nFold, $qFold) === false && strpos($qFold, $nFold) === false)) {
                continue;
            }
            $tid = (string)$r['Ma_Tinh_Thanh'];
            if (!isset($provCenters[$tid]['lat'], $provCenters[$tid]['lng'])) {
                continue;
            }
            $lat = round((float)$provCenters[$tid]['lat'], 6);
            $lng = round((float)$provCenters[$tid]['lng'], 6);
            $k = $lat . ',' . $lng;
            if (isset($seenKey[$k])) continue;
            $seenKey[$k] = true;
            $results[] = [
                'display_name' => $name . ', Việt Nam',
                'name'         => $name,
                'city'         => $name,
                'lat'          => $lat,
                'lng'          => $lng,
                'type'         => 'city',
                'source'       => 'local_db_province',
            ];
        }
    } catch (Throwable $e) {
        // Ignore
    }

    return array_slice($results, 0, $limit);
}

/**
 * Offline-safe reverse lookup using nearest local landmark / province center.
 */
function boGeocodeLocalReverse(PDO $db, float $lat, float $lng): ?array
{
    $best = null;
    $bestDist = 999999.0;
    $hav = static function (float $a1, float $o1, float $a2, float $o2): float {
        $r = 6371.0;
        $dp = deg2rad($a2 - $a1);
        $dl = deg2rad($o2 - $o1);
        $x = sin($dp / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * (sin($dl / 2) ** 2);
        return 2 * $r * asin(min(1.0, sqrt($x)));
    };

    try {
        $rows = $db->query("
            SELECT dd.Ten_Dia_Danh, dd.Khu_Vuc_Du_Lich, tt.Ten_Tinh_Thanh, dd.Vi_Do, dd.Kinh_Do
            FROM   DIA_DANH_DU_LICH dd
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = dd.Ma_Tinh_Thanh
            WHERE  dd.Trang_Thai = 'active'
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $d = $hav($lat, $lng, (float)$r['Vi_Do'], (float)$r['Kinh_Do']);
            if ($d < $bestDist && $d <= 15.0) {
                $bestDist = $d;
                $city = (string)($r['Khu_Vuc_Du_Lich'] ?: $r['Ten_Tinh_Thanh'] ?: '');
                $best = [
                    'display_name' => 'Gần ' . (string)$r['Ten_Dia_Danh'] . ($city !== '' ? ', ' . $city : '') . ', Việt Nam',
                    'name'         => (string)$r['Ten_Dia_Danh'],
                    'city'         => $city,
                    'lat'          => round($lat, 6),
                    'lng'          => round($lng, 6),
                    'distance_km'  => round($d, 2),
                    'source'       => 'local_db_nearest_landmark',
                ];
            }
        }
    } catch (Throwable $e) {
        // Ignore
    }

    if ($best !== null) {
        return $best;
    }

    $provPath = dirname(__DIR__) . '/assets/data/vietnam-provinces.json';
    $provCenters = is_file($provPath) ? (json_decode((string)file_get_contents($provPath), true) ?: []) : [];
    foreach ($provCenters as $p) {
        if (!isset($p['lat'], $p['lng'], $p['name'])) continue;
        $d = $hav($lat, $lng, (float)$p['lat'], (float)$p['lng']);
        if ($d < $bestDist) {
            $bestDist = $d;
            $best = [
                'display_name' => 'Khu vực ' . (string)$p['name'] . ', Việt Nam',
                'name'         => (string)$p['name'],
                'city'         => (string)$p['name'],
                'lat'          => round($lat, 6),
                'lng'          => round($lng, 6),
                'distance_km'  => round($d, 2),
                'source'       => 'local_db_nearest_province',
            ];
        }
    }
    return $best;
}

/**
 * SSRF-safe, rate-limited upstream Nominatim fetch (ONLY called when explicitly enabled & cache missed).
 * Strict allowlist: https://nominatim.openstreetmap.org/{search|reverse}
 */
function boGeocodeFetchNominatim(string $cacheDir, string $endpointPath, array $queryParams): ?array
{
    if (!in_array($endpointPath, ['search', 'reverse'], true)) {
        return null;
    }
    // Check explicit opt-in config (default OFF in isolated offline academic/test runs unless enabled)
    $allowUpstream = (defined('BO_GEOCODE_NOMINATIM_ENABLED') && BO_GEOCODE_NOMINATIM_ENABLED === true)
        || (strtolower((string)getenv('BO_GEOCODE_NOMINATIM_ENABLED')) === '1')
        || (strtolower((string)getenv('BO_GEOCODE_NOMINATIM_ENABLED')) === 'true');
    if (!$allowUpstream) {
        return null;
    }
    if (!function_exists('curl_init')) {
        return null;
    }

    // File-locked politeness throttle (>= 1.1 seconds between upstream calls)
    $lockFile = $cacheDir . DIRECTORY_SEPARATOR . '.throttle.lock';
    $fp = @fopen($lockFile, 'c+');
    if ($fp === false) {
        return null;
    }
    if (!@flock($fp, LOCK_EX)) {
        fclose($fp);
        return null;
    }
    $lastTsRaw = trim((string)stream_get_contents($fp));
    $lastTs    = is_numeric($lastTsRaw) ? (float)$lastTsRaw : 0.0;
    $now       = microtime(true);
    $elapsed   = $now - $lastTs;
    if ($lastTs > 0 && $elapsed < BO_GEOCODE_MIN_INTERVAL_SEC) {
        // Non-blocking polite rejection: fall back to local DB instead of hammering Nominatim
        flock($fp, LOCK_UN);
        fclose($fp);
        return null;
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, sprintf('%.6f', $now));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    $url = 'https://nominatim.openstreetmap.org/' . $endpointPath . '?' . http_build_query($queryParams);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT      => BO_GEOCODE_USER_AGENT,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Accept-Language: vi,en;q=0.7',
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || !is_string($body) || $body === '') {
        return null;
    }
    $json = json_decode($body, true);
    return is_array($json) ? $json : null;
}

// ── Main Request Handler ─────────────────────────────────────────────────────
$mode     = strtolower(trim((string)($_GET['mode'] ?? 'search')));
$cacheDir = boGeocodeCacheDir();
$db       = (new Database())->getConnection();

if ($mode === 'reverse') {
    $rawLat = $_GET['lat'] ?? '';
    $rawLng = $_GET['lng'] ?? '';
    if (!is_numeric($rawLat) || !is_numeric($rawLng)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'invalid_coordinates'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $lat = round((float)$rawLat, 4);
    $lng = round((float)$rawLng, 4);
    if ($lat < 8.0 || $lat > 24.0 || $lng < 102.0 || $lng > 110.0) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'outside_vietnam_bounds'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cacheKey  = 'reverse_' . hash('sha256', sprintf('%.4f,%.4f', $lat, $lng));
    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.json';
    $hit       = boGeocodeReadCache($cacheFile);
    if ($hit !== null) {
        echo json_encode([
            'ok'            => true,
            'mode'          => 'reverse',
            'cache_hit'     => true,
            'cache_ttl_sec' => BO_GEOCODE_TTL_SEC,
            'cache_age_sec' => (int)($hit['_cache_age_sec'] ?? 0),
            'provider'      => (string)($hit['provider'] ?? 'cache'),
            'attribution'   => (string)($hit['attribution'] ?? '© OpenStreetMap contributors'),
            'result'        => $hit['result'] ?? null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $result   = null;
    $provider = 'local_db';
    $attrib   = 'BookingOne local catalog (OpenStreetMap / Wikidata verified)';

    $nom = boGeocodeFetchNominatim($cacheDir, 'reverse', [
        'format'          => 'jsonv2',
        'lat'             => sprintf('%.4f', $lat),
        'lon'             => sprintf('%.4f', $lng),
        'zoom'            => 18,
        'addressdetails'  => 1,
        'accept-language' => 'vi',
    ]);
    if (is_array($nom) && !empty($nom['display_name'])) {
        $addrObj = is_array($nom['address'] ?? null) ? $nom['address'] : [];
        $cityVal = (string)($addrObj['city'] ?? $addrObj['town'] ?? $addrObj['state'] ?? $addrObj['province'] ?? '');
        $result = [
            'display_name' => (string)$nom['display_name'],
            'name'         => (string)($nom['name'] ?? ''),
            'city'         => $cityVal,
            'lat'          => round((float)$rawLat, 6),
            'lng'          => round((float)$rawLng, 6),
            'source'       => 'nominatim_cached',
        ];
        $provider = 'nominatim_cached';
        $attrib   = '© OpenStreetMap contributors';
    } else {
        $result = boGeocodeLocalReverse($db, (float)$rawLat, (float)$rawLng);
    }

    boGeocodeWriteCache($cacheDir, $cacheFile, [
        'mode'        => 'reverse',
        'provider'    => $provider,
        'attribution' => $attrib,
        'result'      => $result,
    ]);

    echo json_encode([
        'ok'            => true,
        'mode'          => 'reverse',
        'cache_hit'     => false,
        'cache_ttl_sec' => BO_GEOCODE_TTL_SEC,
        'provider'      => $provider,
        'attribution'   => $attrib,
        'result'        => $result,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Default: mode=search
$qRaw  = trim((string)($_GET['q'] ?? ''));
$qNorm = boGeocodeNormalizeQuery($qRaw);
if (mb_strlen($qNorm, 'UTF-8') < 2) {
    echo json_encode([
        'ok'            => true,
        'mode'          => 'search',
        'cache_hit'     => false,
        'cache_ttl_sec' => BO_GEOCODE_TTL_SEC,
        'provider'      => 'empty_query',
        'attribution'   => '© OpenStreetMap contributors',
        'results'       => [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$cacheKey  = 'search_' . hash('sha256', $qNorm);
$cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.json';
$hit       = boGeocodeReadCache($cacheFile);
if ($hit !== null) {
    echo json_encode([
        'ok'            => true,
        'mode'          => 'search',
        'cache_hit'     => true,
        'cache_ttl_sec' => BO_GEOCODE_TTL_SEC,
        'cache_age_sec' => (int)($hit['_cache_age_sec'] ?? 0),
        'provider'      => (string)($hit['provider'] ?? 'cache'),
        'attribution'   => (string)($hit['attribution'] ?? '© OpenStreetMap contributors'),
        'results'       => is_array($hit['results'] ?? null) ? $hit['results'] : [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$results  = boGeocodeLocalSearch($db, $qNorm, 6);
$provider = 'local_db';
$attrib   = 'BookingOne local catalog (OpenStreetMap / Wikidata verified)';

// If local DB has fewer than 3 matches, optionally enrich via polite rate-limited Nominatim proxy
if (count($results) < 3) {
    $nomRows = boGeocodeFetchNominatim($cacheDir, 'search', [
        'format'          => 'jsonv2',
        'q'               => $qRaw,
        'countrycodes'    => 'vn',
        'viewbox'         => '102.0,24.0,110.0,8.0',
        'bounded'         => 1,
        'addressdetails'  => 1,
        'limit'           => 5,
        'accept-language' => 'vi',
    ]);
    if (is_array($nomRows) && !empty($nomRows)) {
        $provider = empty($results) ? 'nominatim_cached' : 'local_db+nominatim_cached';
        $attrib   = '© OpenStreetMap contributors';
        foreach ($nomRows as $nr) {
            if (!isset($nr['lat'], $nr['lon'])) continue;
            $nLat = round((float)$nr['lat'], 6);
            $nLng = round((float)$nr['lon'], 6);
            if ($nLat < 8.0 || $nLat > 24.0 || $nLng < 102.0 || $nLng > 110.0) continue;
            $addrObj = is_array($nr['address'] ?? null) ? $nr['address'] : [];
            $nCity   = (string)($addrObj['city'] ?? $addrObj['town'] ?? $addrObj['state'] ?? $addrObj['province'] ?? '');
            $results[] = [
                'display_name' => (string)($nr['display_name'] ?? ''),
                'name'         => (string)($nr['name'] ?? ''),
                'city'         => $nCity,
                'lat'          => $nLat,
                'lng'          => $nLng,
                'type'         => (string)($nr['type'] ?? 'address'),
                'source'       => 'nominatim_cached',
            ];
            if (count($results) >= 6) break;
        }
    }
}

boGeocodeWriteCache($cacheDir, $cacheFile, [
    'mode'        => 'search',
    'query_norm'  => $qNorm,
    'provider'    => $provider,
    'attribution' => $attrib,
    'results'     => $results,
]);

echo json_encode([
    'ok'            => true,
    'mode'          => 'search',
    'cache_hit'     => false,
    'cache_ttl_sec' => BO_GEOCODE_TTL_SEC,
    'provider'      => $provider,
    'attribution'   => $attrib,
    'results'       => $results,
], JSON_UNESCAPED_UNICODE);
