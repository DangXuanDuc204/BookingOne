<?php
/**
 * booking_khach_san/includes/ai-recommendation-functions.php
 * [BC173 GATE 30 / Priority 5 / WR-AI-007]
 * Bộ hàm dùng chung giao tiếp bảo mật server-to-server giữa PHP và BookingOne AI (Flask/Waitress :5000):
 * - Gắn header xác thực nội bộ `X-BookingOne-Internal-Token` từ `config_secrets/ai_internal_token.local.env`
 *   (thông qua `boGetAiInternalToken()` trong `config/env-loader.php`).
 * - Cung cấp `boInvalidateAiCache(string $scope = 'all'): bool` gọi `POST /api/cache/invalidate`
 *   với timeout ngắn, fail-safe không bao giờ làm lỗi luồng giao dịch PHP.
 * - Ghi nhận telemetry sự cố Flask AI có cấu trúc (`boLogAiOutageEvent` / `logAiRuntimeEvent`) phục vụ WR-AI-007.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('boGetAiInternalToken')) {
    $boEnvLoaderPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'env-loader.php';
    if (is_file($boEnvLoaderPath)) {
        require_once $boEnvLoaderPath;
    }
}

if (!function_exists('boGetAiApiBaseUrl')) {
    /**
     * Trả về URL gốc của dịch vụ Flask AI (mặc định http://127.0.0.1:5000).
     */
    function boGetAiApiBaseUrl(?string $override = null): string
    {
        if ($override !== null && trim($override) !== '') {
            return rtrim(trim($override), '/');
        }
        if (defined('FLASK_RECOMMENDATION_API_URL') && trim((string)FLASK_RECOMMENDATION_API_URL) !== '') {
            return rtrim(trim((string)FLASK_RECOMMENDATION_API_URL), '/');
        }
        if (defined('AI_API_BASE_URL') && trim((string)AI_API_BASE_URL) !== '') {
            return rtrim(trim((string)AI_API_BASE_URL), '/');
        }
        return 'http://127.0.0.1:5000';
    }
}

if (!function_exists('boBuildAiInternalHeaders')) {
    /**
     * Trả về danh sách HTTP headers kèm `X-BookingOne-Internal-Token` (nếu đã cấu hình).
     *
     * @param string[] $extraHeaders
     * @return string[]
     */
    function boBuildAiInternalHeaders(array $extraHeaders = []): array
    {
        $headers = array_values($extraHeaders);
        $token = function_exists('boGetAiInternalToken') ? trim((string)boGetAiInternalToken()) : '';
        if ($token !== '') {
            $hasTokenHdr = false;
            foreach ($headers as $h) {
                if (stripos((string)$h, 'X-BookingOne-Internal-Token:') === 0) {
                    $hasTokenHdr = true;
                    break;
                }
            }
            if (!$hasTokenHdr) {
                $headers[] = 'X-BookingOne-Internal-Token: ' . $token;
            }
        }
        return $headers;
    }
}

if (!function_exists('boBuildAiInternalHeaderString')) {
    /**
     * Chuỗi HTTP header dùng cho `stream_context_create` (kết thúc bằng CRLF).
     *
     * @param string[] $extraHeaders
     */
    function boBuildAiInternalHeaderString(array $extraHeaders = []): string
    {
        $headers = boBuildAiInternalHeaders($extraHeaders);
        return implode("\r\n", $headers) . "\r\n";
    }
}

if (!function_exists('boLogAiOutageEvent')) {
    /**
     * Ghi log telemetry có cấu trúc khi dịch vụ Flask AI không phản hồi / timeout / lỗi HTTP (WR-AI-007).
     * Tuyệt đối không ghi token hoặc dữ liệu nhạy cảm.
     */
    function boLogAiOutageEvent(string $flow, string $errorCode, int $httpStatus = 0, array $meta = []): void
    {
        $payloadMeta = array_merge($meta, [
            'http_status' => $httpStatus,
            'error_code'  => $errorCode,
        ]);
        if (function_exists('logAiRuntimeEvent')) {
            logAiRuntimeEvent($flow, 'fallback', $errorCode, $payloadMeta);
            return;
        }
        $projectRoot = dirname(__DIR__, 2);
        $logDir = $projectRoot . DIRECTORY_SEPARATOR . 'storage_secure_config';
        if (!is_dir($logDir)) {
            return;
        }
        $entry = [
            'ts'     => date('c'),
            'flow'   => $flow,
            'source' => 'fallback',
            'detail' => $errorCode,
            'meta'   => $payloadMeta,
        ];
        @file_put_contents(
            $logDir . DIRECTORY_SEPARATOR . 'ai_recommendation_runtime.log',
            json_encode($entry, JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }
}

if (!function_exists('boPerfCacheDir')) {
    /**
     * Trả về thư mục cache hiệu năng cục bộ (đã chặn truy cập HTTP trực tiếp trong .htaccess).
     */
    function boPerfCacheDir(): string
    {
        $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'perf_ai';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }
}

if (!function_exists('boPerfCacheGet')) {
    /**
     * Đọc cache JSON ngắn hạn (TTL mặc định 120 giây). Trả về null nếu hết hạn hoặc không tồn tại.
     */
    function boPerfCacheGet(string $namespace, string $key, int $ttlSeconds = 120)
    {
        if ($ttlSeconds <= 0) {
            return null;
        }
        $safeNs = preg_replace('/[^a-z0-9_-]/i', '', $namespace) ?: 'gen';
        $file = boPerfCacheDir() . DIRECTORY_SEPARATOR . $safeNs . '_' . hash('sha256', $key) . '.json';
        if (!is_file($file)) {
            return null;
        }
        $mtime = @filemtime($file);
        if ($mtime === false || (time() - $mtime) > $ttlSeconds) {
            @unlink($file);
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}

if (!function_exists('boPerfCacheSet')) {
    /**
     * Ghi cache JSON ngắn hạn an toàn (fail-safe, tự dọn file hết hạn định kỳ).
     */
    function boPerfCacheSet(string $namespace, string $key, array $data): void
    {
        $dir = boPerfCacheDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $safeNs = preg_replace('/[^a-z0-9_-]/i', '', $namespace) ?: 'gen';
        $file = $dir . DIRECTORY_SEPARATOR . $safeNs . '_' . hash('sha256', $key) . '.json';
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return;
        }
        @file_put_contents($file, $encoded, LOCK_EX);

        // Xác suất 2% dọn file cache quá 10 phút để giữ thư mục gọn nhẹ
        if (mt_rand(1, 50) === 1) {
            $now = time();
            $files = @glob($dir . DIRECTORY_SEPARATOR . '*.json');
            if (is_array($files)) {
                foreach ($files as $f) {
                    $mt = @filemtime($f);
                    if ($mt !== false && ($now - $mt) > 600) {
                        @unlink($f);
                    }
                }
            }
        }
    }
}

if (!function_exists('boPerfCachePurge')) {
    /**
     * Xóa bộ nhớ đệm hiệu năng cục bộ (gọi tự động khi admin/đối tác cập nhật dữ liệu).
     */
    function boPerfCachePurge(string $namespacePrefix = ''): void
    {
        $dir = boPerfCacheDir();
        if (!is_dir($dir)) {
            return;
        }
        $pattern = $namespacePrefix !== ''
            ? ($dir . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9_-]/i', '', $namespacePrefix) . '_*.json')
            : ($dir . DIRECTORY_SEPARATOR . '*.json');
        $files = @glob($pattern);
        if (is_array($files)) {
            foreach ($files as $f) {
                @unlink($f);
            }
        }
    }
}

if (!function_exists('boInvalidateAiCache')) {
    /**
     * [BC173 Priority 5 & 8] Gửi yêu cầu xóa bộ đệm AI discovery (`POST /api/cache/invalidate`)
     * với timeout ngắn (<= 500ms) và xác thực `X-BookingOne-Internal-Token`.
     * Fail-safe: không bao giờ ném ngoại lệ hay làm gián đoạn giao dịch MariaDB (Checkout luôn đọc MariaDB trực tiếp).
     *
     * @param string      $scope      'all' | 'catalog' | 'service'
     * @param string|null $apiBaseUrl Ghi đè URL khi kiểm thử
     */
    function boInvalidateAiCache(string $scope = 'all', ?string $apiBaseUrl = null): bool
    {
        if (function_exists('boPerfCachePurge')) {
            boPerfCachePurge('');
        }
        $cleanScope = strtolower(trim($scope));
        if (!in_array($cleanScope, ['all', 'catalog', 'service'], true)) {
            $cleanScope = 'all';
        }

        $token = function_exists('boGetAiInternalToken') ? trim((string)boGetAiInternalToken()) : '';
        if ($token === '') {
            return false;
        }

        $endpoint = boGetAiApiBaseUrl($apiBaseUrl) . '/api/cache/invalidate';
        $jsonBody = json_encode(['scope' => $cleanScope], JSON_UNESCAPED_UNICODE);
        if ($jsonBody === false) {
            return false;
        }

        $headers = boBuildAiInternalHeaders([
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ]);

        $rawResponse = false;
        $httpStatus  = 0;

        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($endpoint);
                if ($ch === false) {
                    return false;
                }
                curl_setopt_array($ch, [
                    CURLOPT_POST              => true,
                    CURLOPT_POSTFIELDS        => $jsonBody,
                    CURLOPT_RETURNTRANSFER    => true,
                    CURLOPT_FOLLOWLOCATION    => false,
                    CURLOPT_HTTPHEADER        => $headers,
                    CURLOPT_CONNECTTIMEOUT_MS => 300,
                    CURLOPT_TIMEOUT_MS        => 500,
                ]);
                $rawResponse = curl_exec($ch);
                $httpStatus  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
            } else {
                $context = stream_context_create([
                    'http' => [
                        'method'        => 'POST',
                        'header'        => boBuildAiInternalHeaderString([
                            'Content-Type: application/json; charset=utf-8',
                            'Accept: application/json',
                        ]),
                        'content'       => $jsonBody,
                        'timeout'       => 1,
                        'ignore_errors' => true,
                    ],
                ]);
                $rawResponse = @file_get_contents($endpoint, false, $context);
                if (isset($http_response_header) && is_array($http_response_header)) {
                    foreach ($http_response_header as $hdr) {
                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$hdr, $m)) {
                            $httpStatus = (int)$m[1];
                            break;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            boLogAiOutageEvent('ai_cache_invalidate', 'exception', 0, ['scope' => $cleanScope]);
            return false;
        }

        if ($rawResponse === false || $httpStatus !== 200) {
            boLogAiOutageEvent(
                'ai_cache_invalidate',
                $httpStatus === 0 ? 'flask_connection_failed' : ('http_' . $httpStatus),
                $httpStatus,
                ['scope' => $cleanScope]
            );
            return false;
        }

        $decoded = json_decode((string)$rawResponse, true);
        return is_array($decoded) && !empty($decoded['success']);
    }
}

if (!function_exists('boNormalizeAiPropertyType')) {
    /**
     * [BC175] Chuẩn hóa loại hình lưu trú về danh mục chuẩn (đồng bộ 100% với Python normalize_property_type).
     * Trả về '' nếu người dùng chọn "Tất cả" hoặc bỏ trống.
     */
    function boNormalizeAiPropertyType(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        $lower = mb_strtolower($trimmed, 'UTF-8');
        $mapAccents = [
            'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
            'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
            'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
            'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
            'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
            'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d',
        ];
        $norm = strtr($lower, $mapAccents);
        $norm = preg_replace('/[_\-]+/', ' ', $norm);
        $norm = trim((string)preg_replace('/\s+/', ' ', (string)$norm));

        $aliases = [
            ''                    => '',
            'all'                 => '',
            'any'                 => '',
            'tat ca'              => '',
            'khach san'           => 'Khách sạn',
            'hotel'               => 'Khách sạn',
            'ks'                  => 'Khách sạn',
            'boutique'            => 'Khách sạn',
            'boutique hotel'      => 'Khách sạn',
            'khach san boutique'  => 'Khách sạn',
            'resort'              => 'Resort',
            'khu nghi duong'      => 'Resort',
            'nghi duong'          => 'Resort',
            'homestay'            => 'Homestay',
            'home stay'           => 'Homestay',
            'nha dan'             => 'Homestay',
            'biet thu'            => 'Biệt thự',
            'villa'               => 'Biệt thự',
            'pool villa'          => 'Biệt thự',
            'biet thu nghi duong' => 'Biệt thự',
            'can ho'              => 'Căn hộ',
            'apartment'           => 'Căn hộ',
            'can ho dich vu'      => 'Căn hộ',
            'serviced apartment'  => 'Căn hộ',
            'condotel'            => 'Căn hộ',
            'hostel'              => 'Hostel',
            'nha nghi tap the'    => 'Hostel',
        ];
        return $aliases[$norm] ?? $trimmed;
    }
}

if (!function_exists('boSanitizeAiPublicClause')) {
    /**
     * [BC175] Lọc lớp phòng vệ sâu cho mọi câu lý do hiển thị tới khách hàng:
     * loại bỏ hoàn toàn thuật ngữ kỹ thuật, tên bảng SQL, trọng số toán học và chuỗi lặp giá.
     */
    function boSanitizeAiPublicClause(string $clause): string
    {
        $text = trim($clause);
        if ($text === '') {
            return '';
        }
        $text = (string)preg_replace('/\s*Điểm\s+Hybrid\s*=.*$/iu', '', $text);
        $text = (string)preg_replace('/\([^)]*(?:tồn thô|#96|Toa_Do_Uoc_Luong|Haversine|R=6371|phân bổ lại trọng số|w=)[^)]*\)/iu', '', $text);
        $text = (string)preg_replace('/\bGiá\s+thực\s+tế\s+[0-9\.,]+\s*(?:đ|₫|vnđ)(?:\s*\/\s*[^\s;·,\.]+)?/iu', '', $text);

        $forbiddenPatterns = [
            '/\bHybrid\s*Score\b/iu',
            '/\bCosine\b/iu',
            '/\bHaversine\b/iu',
            '/R\s*=\s*6371/i',
            '/\bFlask\b/iu',
            '/\bMySQL\b/iu',
            '/\bMariaDB\b/iu',
            '/\bPHONG_TON\b/i',
            '/\bGIA_PHONG\b/i',
            '/bookingone_ai_ro/i',
            '/CHUA_DU_DU_LIEU/i',
            '/is_ml_prediction/i',
            '/model_ready/i',
            '/Toa_Do_Uoc_Luong/i',
            '/Content\s*=/i',
            '/Price\s*=/i',
            '/Amenity\s*=/i',
            '/Distance\s*=/i',
            '/phân bổ lại trọng số/iu',
            '/#96\b/',
            '/tồn thô/iu',
            '/AI\s+Service\s+Recommender/iu',
        ];
        foreach ($forbiddenPatterns as $pat) {
            if (preg_match($pat, $text)) {
                return '';
            }
        }
        $text = trim((string)preg_replace('/\s{2,}/', ' ', $text), " \t\n\r\0\x0B.;·");
        return $text;
    }
}

if (!function_exists('boFormatAiPublicReasons')) {
    /**
     * [BC175] Chuẩn hóa mảng 2–5 lý do tiếng Việt tự nhiên từ item phản hồi API AI.
     *
     * @param array<string,mixed> $item
     * @return string[]
     */
    function boFormatAiPublicReasons(array $item): array
    {
        $rawList = [];
        if (is_array($item['public_reasons'] ?? null) && !empty($item['public_reasons'])) {
            $rawList = $item['public_reasons'];
        } elseif (is_array($item['ly_do_de_xuat'] ?? null) && !empty($item['ly_do_de_xuat'])) {
            $rawList = $item['ly_do_de_xuat'];
        } elseif (!empty($item['explanation_vi'])) {
            $rawList = is_array($item['explanation_vi'])
                ? $item['explanation_vi']
                : (preg_split('/\s*(?:·|;)\s*/u', (string)$item['explanation_vi']) ?: []);
        } elseif (!empty($item['reason'])) {
            $rawStr = (string)preg_replace('/\s*Điểm\s+Hybrid\s*=.*$/iu', '', (string)$item['reason']);
            $rawList = preg_split('/\s*(?:·|;)\s*/u', $rawStr) ?: [];
        }

        $clean = [];
        foreach ($rawList as $r) {
            $s = boSanitizeAiPublicClause((string)$r);
            if ($s !== '' && !in_array($s, $clean, true)) {
                $clean[] = $s;
                if (count($clean) >= 5) {
                    break;
                }
            }
        }
        if (empty($clean)) {
            $clean[] = 'Phù hợp với tiêu chí lưu trú và số khách bạn đã chọn';
        }
        return $clean;
    }
}

if (!function_exists('boBuildAiRelaxationUrl')) {
    /**
     * [BC175] Dựng URL GET an toàn cho nút nới lỏng bộ lọc do người dùng chủ động bấm trên goi-y-khach-san.php.
     *
     * @param array<string,mixed> $currentParams
     * @param array<string,mixed> $adjustParams
     */
    function boBuildAiRelaxationUrl(string $baseUrl, array $currentParams, array $adjustParams): string
    {
        $params = $currentParams;
        // Khi người dùng chủ động nới lỏng, khóa chế độ manual để mô tả nhanh không ghi đè lại
        $params['manual_dates']  = '1';
        $params['manual_guests'] = '1';

        foreach ($adjustParams as $k => $v) {
            if ($k === 'property_type' || $k === 'loai_hinh') {
                if ($v === null || $v === '') {
                    unset($params['loai_hinh'], $params['property_type']);
                } else {
                    $params['loai_hinh'] = (string)$v;
                    unset($params['property_type']);
                }
            } elseif ($k === 'budget') {
                if ($v === null || $v === '' || (float)$v <= 0) {
                    unset($params['budget'], $params['budget_max']);
                } else {
                    $params['budget'] = (int)round((float)$v);
                    unset($params['budget_max']);
                }
            } elseif ($k === 'strict_budget') {
                $params['strict_budget'] = !empty($v) ? '1' : '0';
            } elseif ($k === 'rooms') {
                if ($v === null || $v === '' || strtolower((string)$v) === 'auto') {
                    unset($params['rooms']);
                    $params['room_mode'] = 'auto';
                } else {
                    $params['rooms'] = max(1, min(20, (int)$v));
                    $params['room_mode'] = 'manual';
                }
            } elseif ($k === 'room_mode' || $k === 'rooms_mode') {
                $rm = strtolower(trim((string)$v));
                if ($rm === 'auto') {
                    $params['room_mode'] = 'auto';
                    unset($params['rooms']);
                } else {
                    $params['room_mode'] = 'manual';
                }
            } elseif ($k === 'bed_types' || $k === 'bed_preference') {
                if (empty($v)) {
                    unset($params['bed_types'], $params['bed_type'], $params['bed_mode']);
                } else {
                    $params['bed_types'] = is_array($v) ? array_values($v) : [(string)$v];
                    unset($params['bed_type']);
                }
            } elseif ($k === 'bed_mode') {
                if ($v === null || $v === '') {
                    unset($params['bed_mode']);
                } else {
                    $bm = strtolower(trim((string)$v));
                    if (in_array($bm, ['required', 'preferred'], true)) {
                        $params['bed_mode'] = $bm;
                    }
                }
            } elseif ($k === 'landmark_id' || $k === 'landmark_slug') {
                if ($v === null || $v === '' || $v === 0) {
                    unset($params['landmark_id'], $params['landmark_slug'], $params['dest_lat'], $params['dest_lng'], $params['dest_place'], $params['dest_source']);
                } else {
                    $params[$k] = (string)$v;
                }
            } elseif ($k === 'radius_km') {
                if ($v === null || $v === '' || (float)$v <= 0) {
                    unset($params['radius_km'], $params['radius']);
                } else {
                    $params['radius_km'] = (string)$v;
                    unset($params['radius']);
                }
            } elseif ($k === 'required_amenities') {
                if (empty($v)) {
                    unset($params['required_amenities']);
                } else {
                    $params['required_amenities'] = is_array($v) ? array_values($v) : [(string)$v];
                }
            } elseif ($k === 'bookable_only') {
                $params['bookable_only'] = !empty($v) ? '1' : '0';
            } elseif ($k === 'mode') {
                $m = strtolower(trim((string)$v));
                if (in_array($m, ['bookable', 'reference', 'auto'], true)) {
                    $params['mode'] = $m;
                    if ($m === 'reference') {
                        $params['bookable_only'] = '0';
                    }
                }
            } elseif ($k === 'city') {
                if ($v === null || trim((string)$v) === '') {
                    unset($params['city']);
                } else {
                    $params['city'] = trim((string)$v);
                }
            }
        }
        return $baseUrl . '?' . http_build_query($params);
    }
}
