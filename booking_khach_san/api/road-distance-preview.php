<?php
/**
 * booking_khach_san/api/road-distance-preview.php
 * [BC181 Wave 2 — Opt-In Privacy-Safe Dual-Layer Road-Distance Preview API]
 *
 * Nguyên tắc bảo mật, minh bạch & chống sai lệch khoảng cách:
 * 1. PDPL Privacy Gate: CHỈ chấp nhận origin_type IN ('landmark', 'db_landmark', 'map_pin').
 *    Nếu origin_type === 'geolocation' mà KHÔNG có consent_external_routing === '1':
 *    trả HTTP 403 {error_code: "privacy_blocked"} và TUYỆT ĐỐI 0 outbound HTTP call!
 * 2. Geo Honesty Gate: Xác minh hotel_id tồn tại trong KHACHSAN với Toa_Do_Uoc_Luong === 0
 *    (từ chối mọi khách sạn chỉ có tọa độ ước lượng theo tâm tỉnh).
 * 3. Non-Blocking & Offline-Resilient:
 *    - Dùng BO_OSRM_BASE_URL (mặc định https://router.project-osrm.org, đổi 1 dòng .env sang self-hosted Docker OSRM).
 *    - File cache 24 giờ trong booking_khach_san/cache/road_routes/ (gitignored).
 *    - Timeout 2.5s (connect + total) + Circuit Breaker (mở mạch 180s sau 2 lỗi liên tiếp).
 *    - Fallback tức thì về Haversine khi offline/timeout mà không gây lỗi PHP.
 * 4. Zero Conflation: LUÔN trả về ĐỒNG THỜI haversine_km và road_km + road_duration_min
 *    với nhãn nguồn riêng biệt ("Đường chim bay (Haversine)" vs "Đường bộ ước tính (OSRM/OSM)").
 */
require_once __DIR__ . '/../config/config.php';

if (!function_exists('boRoadPreviewEnv')) {
    function boRoadPreviewEnv(string $name, string $default = ''): string
    {
        $v = getenv($name);
        if ($v !== false && trim((string)$v) !== '') {
            return trim((string)$v);
        }
        if (isset($_ENV[$name]) && is_scalar($_ENV[$name]) && trim((string)$_ENV[$name]) !== '') {
            return trim((string)$_ENV[$name]);
        }
        return $default;
    }
}

if (!function_exists('boRoadPreviewHaversineKm')) {
    function boRoadPreviewHaversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        if (function_exists('boGeoHaversineKm')) {
            return round((float)boGeoHaversineKm($lat1, $lng1, $lat2, $lng2), 2);
        }
        $earthR = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
        return round($earthR * $c, 2);
    }
}

if (!function_exists('boRoadPreviewEnsureCacheDir')) {
    function boRoadPreviewEnsureCacheDir(): string
    {
        $dir = dirname(__DIR__) . '/cache/road_routes';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }
}

if (!function_exists('boRoadPreviewCircuitState')) {
    /**
     * @return array{open: bool, consecutive_failures: int, open_until: int}
     */
    function boRoadPreviewCircuitState(string $cacheDir, string $baseUrlKey, int $now): array
    {
        $cbFile = $cacheDir . '/_cb_' . $baseUrlKey . '.json';
        if (!is_file($cbFile)) {
            return ['open' => false, 'consecutive_failures' => 0, 'open_until' => 0];
        }
        $raw = @file_get_contents($cbFile);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return ['open' => false, 'consecutive_failures' => 0, 'open_until' => 0];
        }
        $openUntil = (int)($data['open_until'] ?? 0);
        $fails = (int)($data['consecutive_failures'] ?? 0);
        return [
            'open'                 => ($openUntil > $now),
            'consecutive_failures' => $fails,
            'open_until'           => $openUntil,
        ];
    }
}

if (!function_exists('boRoadPreviewRecordCircuit')) {
    function boRoadPreviewRecordCircuit(string $cacheDir, string $baseUrlKey, bool $success, int $now): void
    {
        $cbFile = $cacheDir . '/_cb_' . $baseUrlKey . '.json';
        if ($success) {
            @file_put_contents($cbFile, json_encode([
                'consecutive_failures' => 0,
                'open_until'           => 0,
                'updated_at'           => $now,
            ], JSON_UNESCAPED_UNICODE), LOCK_EX);
            return;
        }
        $state = boRoadPreviewCircuitState($cacheDir, $baseUrlKey, $now);
        $fails = $state['consecutive_failures'] + 1;
        $openUntil = ($fails >= 2) ? ($now + 180) : 0;
        @file_put_contents($cbFile, json_encode([
            'consecutive_failures' => $fails,
            'open_until'           => $openUntil,
            'updated_at'           => $now,
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}

if (!function_exists('boHandleRoadDistancePreview')) {
    /**
     * @param PDO                  $db
     * @param array<string, mixed> $input
     * @return array{http_status: int, payload: array<string, mixed>}
     */
    function boHandleRoadDistancePreview(PDO $db, array $input): array
    {
        $now = time();

        // 1. Parse origin_type (also supports dest_source alias)
        $rawOriginType = strtolower(trim((string)($input['origin_type'] ?? ($input['dest_source'] ?? ''))));
        $consentExternal = (string)($input['consent_external_routing'] ?? ($input['consent_external'] ?? '0'));
        $hasConsent = in_array(strtolower(trim($consentExternal)), ['1', 'true', 'yes'], true);

        // Parse coordinates (supports origin_lat/origin_lng and dest_lat/dest_lng aliases)
        $rawOriginLat = $input['origin_lat'] ?? ($input['dest_lat'] ?? null);
        $rawOriginLng = $input['origin_lng'] ?? ($input['dest_lng'] ?? null);
        $hotelId      = isset($input['hotel_id']) && is_numeric($input['hotel_id']) ? (int)$input['hotel_id'] : 0;

        $originLat = (is_scalar($rawOriginLat) && is_numeric($rawOriginLat)) ? (float)$rawOriginLat : null;
        $originLng = (is_scalar($rawOriginLng) && is_numeric($rawOriginLng)) ? (float)$rawOriginLng : null;

        // 2. Hard PDPL Privacy Gate — BEFORE any external HTTP call!
        if ($rawOriginType === 'geolocation' && !$hasConsent) {
            $fallbackHav = null;
            if ($hotelId > 0 && $originLat !== null && $originLng !== null) {
                $stmtH = $db->prepare("SELECT Vi_Do, Kinh_Do, COALESCE(Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong FROM KHACHSAN WHERE Ma_Khach_San = :id LIMIT 1");
                $stmtH->execute([':id' => $hotelId]);
                $hRow = $stmtH->fetch(PDO::FETCH_ASSOC);
                if ($hRow && (int)$hRow['Toa_Do_Uoc_Luong'] === 0 && is_numeric($hRow['Vi_Do']) && is_numeric($hRow['Kinh_Do'])) {
                    $fallbackHav = boRoadPreviewHaversineKm($originLat, $originLng, (float)$hRow['Vi_Do'], (float)$hRow['Kinh_Do']);
                }
            }
            return [
                'http_status' => 403,
                'payload'     => [
                    'ok'                => false,
                    'road_available'    => false,
                    'error_code'        => 'privacy_blocked',
                    'reason'            => 'privacy_blocked',
                    'source'            => 'haversine_fallback',
                    'haversine_km'      => $fallbackHav,
                    'road_km'           => null,
                    'road_duration_min' => null,
                    'detour_factor'     => null,
                    'label_vi'          => 'Khoảng cách đường chim bay (Haversine)',
                    'label_haversine'   => 'Đường chim bay (Haversine)',
                    'label_road'        => 'Đường bộ ước tính (OSRM/OSM)',
                    'message'           => 'Vị trí GPS cá nhân không được gửi ra máy chủ định tuyến bên ngoài nếu chưa có sự đồng ý rõ ràng.',
                ],
            ];
        }

        $allowedOriginTypes = ['landmark', 'db_landmark', 'map_pin', 'geolocation'];
        if (!in_array($rawOriginType, $allowedOriginTypes, true)) {
            return [
                'http_status' => 400,
                'payload'     => [
                    'ok'             => false,
                    'road_available' => false,
                    'error_code'     => 'invalid_origin_type',
                    'message'        => 'origin_type chỉ chấp nhận landmark hoặc map_pin.',
                ],
            ];
        }

        // 3. Validate origin coordinates (Vietnam bounds: lat 8..24, lng 102..110)
        if ($originLat === null || $originLng === null
            || !is_finite($originLat) || !is_finite($originLng)
            || $originLat < 8.0 || $originLat > 24.0
            || $originLng < 102.0 || $originLng > 110.0) {
            return [
                'http_status' => 400,
                'payload'     => [
                    'ok'             => false,
                    'road_available' => false,
                    'error_code'     => 'invalid_origin_coordinates',
                    'message'        => 'Tọa độ điểm xuất phát không hợp lệ.',
                ],
            ];
        }

        // 4. Validate hotel_id & exact coordinates (Toa_Do_Uoc_Luong === 0) in MariaDB
        if ($hotelId <= 0) {
            return [
                'http_status' => 400,
                'payload'     => [
                    'ok'             => false,
                    'road_available' => false,
                    'error_code'     => 'invalid_hotel_id',
                    'message'        => 'Thiếu mã khách sạn hợp lệ.',
                ],
            ];
        }

        $stmt = $db->prepare("
            SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do,
                   COALESCE(Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong
            FROM   KHACHSAN
            WHERE  Ma_Khach_San = :id
            LIMIT  1
        ");
        $stmt->execute([':id' => $hotelId]);
        $hotel = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$hotel) {
            return [
                'http_status' => 404,
                'payload'     => [
                    'ok'             => false,
                    'road_available' => false,
                    'error_code'     => 'hotel_not_found',
                    'message'        => 'Không tìm thấy khách sạn.',
                ],
            ];
        }

        if ((int)($hotel['Toa_Do_Uoc_Luong'] ?? 0) !== 0) {
            return [
                'http_status' => 422,
                'payload'     => [
                    'ok'                => false,
                    'road_available'    => false,
                    'error_code'        => 'estimated_centroid_excluded',
                    'haversine_km'      => null,
                    'road_km'           => null,
                    'road_duration_min' => null,
                    'label_vi'          => 'Vị trí ước lượng theo khu vực',
                    'message'           => 'Khách sạn chỉ có tọa độ ước lượng theo khu vực — không tính khoảng cách đường bộ giả.',
                ],
            ];
        }

        $hotelLat = is_numeric($hotel['Vi_Do'] ?? null) ? (float)$hotel['Vi_Do'] : null;
        $hotelLng = is_numeric($hotel['Kinh_Do'] ?? null) ? (float)$hotel['Kinh_Do'] : null;
        if ($hotelLat === null || $hotelLng === null
            || $hotelLat < 8.0 || $hotelLat > 24.0
            || $hotelLng < 102.0 || $hotelLng > 110.0) {
            return [
                'http_status' => 422,
                'payload'     => [
                    'ok'             => false,
                    'road_available' => false,
                    'error_code'     => 'invalid_hotel_coordinates',
                    'message'        => 'Khách sạn chưa có tọa độ chính xác hợp lệ.',
                ],
            ];
        }

        // 5. Always compute exact local Haversine first (never conflated!)
        $haversineKm = boRoadPreviewHaversineKm($originLat, $originLng, $hotelLat, $hotelLng);

        $buildFallback = static function (string $reason) use ($haversineKm, $hotelId): array {
            return [
                'http_status' => 200,
                'payload'     => [
                    'ok'                => true,
                    'road_available'    => false,
                    'source'            => 'haversine_fallback',
                    'fallback_reason'   => $reason,
                    'hotel_id'          => $hotelId,
                    'haversine_km'      => $haversineKm,
                    'road_km'           => null,
                    'road_duration_min' => null,
                    'detour_factor'     => null,
                    'label_vi'          => 'Khoảng cách đường chim bay (Haversine)',
                    'label_haversine'   => 'Đường chim bay (Haversine)',
                    'label_road'        => 'Đường bộ ước tính (OSRM/OSM)',
                    'attribution'       => 'Khoảng cách đường chim bay tính cục bộ (Haversine)',
                ],
            ];
        };

        // 6. Check feature flag
        $enabledRaw = strtolower(boRoadPreviewEnv('BO_OSRM_PREVIEW_ENABLED', '1'));
        if (in_array($enabledRaw, ['0', 'false', 'off', 'no'], true)) {
            return $buildFallback('preview_disabled');
        }

        $baseUrl = rtrim(boRoadPreviewEnv('BO_OSRM_BASE_URL', 'https://router.project-osrm.org'), '/');
        $cacheTtl = max(60, (int)boRoadPreviewEnv('BO_OSRM_CACHE_TTL_SECONDS', '86400'));
        $cacheDir = boRoadPreviewEnsureCacheDir();
        $baseUrlKey = substr(hash('sha256', $baseUrl), 0, 12);

        // 7. Check 24h file cache (keyed by rounded origin + hotel_id + baseUrlKey)
        $cacheKey = hash('sha256', sprintf(
            '%s|%.5f,%.5f->%d:%.5f,%.5f:driving',
            $baseUrlKey,
            $originLat,
            $originLng,
            $hotelId,
            $hotelLat,
            $hotelLng
        ));
        $cacheFile = $cacheDir . '/' . $cacheKey . '.json';

        if (is_file($cacheFile)) {
            $mtime = (int)@filemtime($cacheFile);
            if ($mtime > 0 && ($now - $mtime) <= $cacheTtl) {
                $cachedRaw = @file_get_contents($cacheFile);
                $cached = is_string($cachedRaw) ? json_decode($cachedRaw, true) : null;
                if (is_array($cached) && isset($cached['road_km']) && is_numeric($cached['road_km'])) {
                    $roadKm = round((float)$cached['road_km'], 2);
                    $durMin = isset($cached['road_duration_min']) && is_numeric($cached['road_duration_min'])
                        ? round((float)$cached['road_duration_min'], 1)
                        : null;
                    $detour = ($haversineKm > 0.01) ? round($roadKm / $haversineKm, 2) : null;
                    return [
                        'http_status' => 200,
                        'payload'     => [
                            'ok'                => true,
                            'road_available'    => true,
                            'source'            => 'osrm_cache',
                            'cached'            => true,
                            'hotel_id'          => $hotelId,
                            'haversine_km'      => $haversineKm,
                            'road_km'           => $roadKm,
                            'road_duration_min' => $durMin,
                            'detour_factor'     => $detour,
                            'label_vi'          => 'Đường bộ ước tính (OSRM/OSM)',
                            'label_haversine'   => 'Đường chim bay (Haversine)',
                            'label_road'        => 'Đường bộ ước tính (OSRM/OSM)',
                            'attribution'       => 'Dữ liệu đường bộ © OpenStreetMap contributors (OSRM)',
                        ],
                    ];
                }
            }
        }

        // 8. Check circuit breaker
        $cbState = boRoadPreviewCircuitState($cacheDir, $baseUrlKey, $now);
        if ($cbState['open']) {
            return $buildFallback('circuit_open');
        }

        // 9. Call OSRM /route/v1/driving with strict 2.5s connect/request timeout
        if (!function_exists('curl_init')) {
            return $buildFallback('curl_unavailable');
        }

        $osrmUrl = sprintf(
            '%s/route/v1/driving/%.6f,%.6f;%.6f,%.6f?overview=false&alternatives=false&steps=false',
            $baseUrl,
            $originLng,
            $originLat,
            $hotelLng,
            $hotelLat
        );

        $ch = curl_init($osrmUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_CONNECTTIMEOUT_MS => 2500,
            CURLOPT_TIMEOUT_MS        => 2500,
            CURLOPT_HTTPHEADER        => [
                'Accept: application/json',
                'User-Agent: BookingOne-RoadPreview/1.0 (Academic Thesis Localhost)',
            ],
            CURLOPT_SSL_VERIFYPEER    => true,
        ]);
        $respBody = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_errno($ch);
        curl_close($ch);

        if ($curlErr !== 0 || $httpCode !== 200 || !is_string($respBody) || $respBody === '') {
            boRoadPreviewRecordCircuit($cacheDir, $baseUrlKey, false, $now);
            return $buildFallback($curlErr !== 0 ? 'upstream_timeout_or_unreachable' : ('upstream_http_' . $httpCode));
        }

        $parsed = json_decode($respBody, true);
        if (!is_array($parsed)
            || (($parsed['code'] ?? '') !== 'Ok')
            || empty($parsed['routes'][0])
            || !isset($parsed['routes'][0]['distance'])
            || !is_numeric($parsed['routes'][0]['distance'])) {
            boRoadPreviewRecordCircuit($cacheDir, $baseUrlKey, false, $now);
            return $buildFallback('upstream_invalid_payload');
        }

        $route0 = $parsed['routes'][0];
        $roadKm = round(((float)$route0['distance']) / 1000.0, 2);
        $durMin = isset($route0['duration']) && is_numeric($route0['duration'])
            ? round(((float)$route0['duration']) / 60.0, 1)
            : null;
        $detour = ($haversineKm > 0.01) ? round($roadKm / $haversineKm, 2) : null;

        boRoadPreviewRecordCircuit($cacheDir, $baseUrlKey, true, $now);

        // Persist 24h file cache
        @file_put_contents($cacheFile, json_encode([
            'hotel_id'          => $hotelId,
            'origin_lat'        => round($originLat, 5),
            'origin_lng'        => round($originLng, 5),
            'haversine_km'      => $haversineKm,
            'road_km'           => $roadKm,
            'road_duration_min' => $durMin,
            'cached_at'         => $now,
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);

        return [
            'http_status' => 200,
            'payload'     => [
                'ok'                => true,
                'road_available'    => true,
                'source'            => 'osrm_live',
                'cached'            => false,
                'hotel_id'          => $hotelId,
                'haversine_km'      => $haversineKm,
                'road_km'           => $roadKm,
                'road_duration_min' => $durMin,
                'detour_factor'     => $detour,
                'label_vi'          => 'Đường bộ ước tính (OSRM/OSM)',
                'label_haversine'   => 'Đường chim bay (Haversine)',
                'label_road'        => 'Đường bộ ước tính (OSRM/OSM)',
                'attribution'       => 'Dữ liệu đường bộ © OpenStreetMap contributors (OSRM)',
            ],
        ];
    }
}

if (!defined('BO_ROAD_PREVIEW_LIBRARY_ONLY') && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, max-age=300');
    try {
        $db = (new Database())->getConnection();
        $result = boHandleRoadDistancePreview($db, $_GET);
        http_response_code((int)$result['http_status']);
        echo json_encode($result['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'ok'             => false,
            'road_available' => false,
            'error_code'     => 'internal_error',
            'label_vi'       => 'Khoảng cách đường chim bay (Haversine)',
            'message'        => 'Không thể ước tính quãng đường đường bộ lúc này.',
        ], JSON_UNESCAPED_UNICODE);
    }
}
