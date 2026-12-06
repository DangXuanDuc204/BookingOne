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
