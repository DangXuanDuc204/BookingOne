<?php
// [BC172 SEC-P1-07 / SEC-P2-01] Không hiển thị lỗi/stack trace ra HTTP response, luôn ghi log nội bộ.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
$boRuntimeLogDir = dirname(__DIR__, 2) . '/runtime_logs';
if (!is_dir($boRuntimeLogDir)) {
    @mkdir($boRuntimeLogDir, 0755, true);
}
ini_set('error_log', $boRuntimeLogDir . '/php_errors.log');

// Múi giờ nghiệp vụ chuẩn (+07:00)
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Nạp cấu hình bảo mật ngoài webroot & CSDL TRƯỚC khi cấu hình Proxy/HTTPS/Session/BASE_URL
require_once __DIR__ . '/env-loader.php';
require_once __DIR__ . '/database.php';

$boEnv = static function (string $key, string $default = ''): string {
    return boEnv($key, $default);
};

// [BC172 SEC-P2-03] Chỉ tin cậy X-Forwarded-Proto: https khi BOOKINGONE_TRUST_PROXY=1 (triển khai sau Reverse Proxy/TLS)
$boTrustProxyRaw = strtolower($boEnv('BOOKINGONE_TRUST_PROXY', '0'));
$boTrustProxy    = in_array($boTrustProxyRaw, ['1', 'true', 'yes', 'on'], true);
if (!defined('BOOKINGONE_TRUST_PROXY')) {
    define('BOOKINGONE_TRUST_PROXY', $boTrustProxy);
}

$boForwardedProto = '';
if ($boTrustProxy && !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $boForwardedProto = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
}

$boIsHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443)
    || ($boTrustProxy && $boForwardedProto === 'https');
if (!defined('BOOKINGONE_IS_HTTPS')) {
    define('BOOKINGONE_IS_HTTPS', $boIsHttps);
}

// [BC174 WR-NFR-002] Helper kiểm tra HTTPS và sinh per-request cryptographic CSP nonce (128-bit CSPRNG)
if (!function_exists('boIsHttpsRequest')) {
    function boIsHttpsRequest(): bool
    {
        if (defined('BOOKINGONE_IS_HTTPS')) {
            return (bool)BOOKINGONE_IS_HTTPS;
        }
        $trustProxy = defined('BOOKINGONE_TRUST_PROXY') && BOOKINGONE_TRUST_PROXY === true;
        $forwardedProto = '';
        if ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $forwardedProto = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
        }
        return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443)
            || ($trustProxy && $forwardedProto === 'https');
    }
}

if (!function_exists('boCspNonce')) {
    function boCspNonce(): string
    {
        static $nonce = null;
        if ($nonce === null) {
            if (defined('BOOKINGONE_CSP_NONCE') && is_string(BOOKINGONE_CSP_NONCE) && BOOKINGONE_CSP_NONCE !== '') {
                $nonce = BOOKINGONE_CSP_NONCE;
            } else {
                try {
                    $nonce = base64_encode(random_bytes(16));
                } catch (Throwable $e) {
                    $nonce = base64_encode(substr(hash('sha256', uniqid('bo_csp_', true) . '|' . (string)microtime(true), true), 0, 16));
                }
                if (!defined('BOOKINGONE_CSP_NONCE')) {
                    define('BOOKINGONE_CSP_NONCE', $nonce);
                }
            }
        }
        return $nonce;
    }
}

if (!function_exists('boCspNonceAttr')) {
    function boCspNonceAttr(): string
    {
        return ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"';
    }
}

if (!function_exists('boCspResolveScriptRelPath')) {
    function boCspResolveScriptRelPath(): string
    {
        $webRoot = str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
        $scriptFile = str_replace('\\', '/', realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: (string)($_SERVER['SCRIPT_FILENAME'] ?? ''));

        if (
            $scriptFile !== ''
            && stripos($scriptFile, $webRoot . '/') === 0
            && strtolower(basename($scriptFile)) !== 'router.php'
        ) {
            return strtolower(ltrim(substr($scriptFile, strlen($webRoot) + 1), '/'));
        }

        $uriPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? '')), PHP_URL_PATH) ?: '');
        $uriPath = str_replace('\\', '/', $uriPath);
        foreach (['/BookingOne/', '/PTPMMNM/booking_khach_san/'] as $prefix) {
            if (stripos($uriPath, $prefix) === 0) {
                $uriPath = substr($uriPath, strlen($prefix));
                break;
            }
        }
        $uriPath = ltrim($uriPath, '/');
        if ($uriPath === '' || substr($uriPath, -1) === '/') {
            $uriPath .= 'index.php';
        }
        return strtolower($uriPath);
    }
}

if (!function_exists('boCspUsesLegacyScriptAttr')) {
    function boCspUsesLegacyScriptAttr(): bool
    {
        // Danh sách giới hạn các route kế thừa còn thuộc tính on*= tạm thời (script-src-elem vẫn nghiêm ngặt 0 'unsafe-inline' toàn site).
        // Mọi route sạch còn lại (index, tim-kiem, khach-san, chi-tiet-khach-san, dang-nhap, dat-phong, goi-y-khach-san, admin/dashboard, admin/phong, ...) áp dụng script-src-attr 'none'.
        static $legacyRoutes = [
            'dang-ky.php'                                    => true,
            'admin/dich-vu/index.php'                        => true,
            'admin/gia-phong/index.php'                      => true,
            'admin/ton-phong/index.php'                      => true,
            'admin/danh-muc/index.php'                       => true,
            'admin/loai-phong/index.php'                     => true,
            'admin/nguoi-dung/index.php'                     => true,
            'admin/kiem-duyet-khach-san/export-hop-dong-pdf.php' => true,
        ];
        $rel = boCspResolveScriptRelPath();
        return isset($legacyRoutes[$rel]);
    }
}

// [BC172 SEC-P1-07 / BC173 GATE 30 / BC174 WR-NFR-002] Gửi HTTP Security Headers chuẩn thương mại trên mọi web request
// - Per-request 128-bit cryptographic CSP nonce trong script-src-elem (KHÔNG CÒN 'unsafe-inline' cho script element toàn hệ thống).
// - script-src-attr 'none' trên toàn bộ các route sạch; chỉ giữ transitional script-src-attr 'unsafe-inline' trên danh sách route legacy hữu hạn còn on*=.
// - Tương thích đầy đủ MapLibre GL 4.7.1 (blob: workers), Chart.js 4.4.4, FontAwesome 6.5.0, Google Fonts & VNPAY/Google OAuth.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    @header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
    $boCspNonce = boCspNonce();
    $boScriptAttrDirective = boCspUsesLegacyScriptAttr()
        ? "script-src-attr 'unsafe-inline'"
        : "script-src-attr 'none'";
    header(
        "Content-Security-Policy: default-src 'self' https: data: blob:; "
        . "script-src 'self' 'nonce-{$boCspNonce}' blob: https://unpkg.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://maps.googleapis.com; "
        . "script-src-elem 'self' 'nonce-{$boCspNonce}' blob: https://unpkg.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://maps.googleapis.com; "
        . "{$boScriptAttrDirective}; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://unpkg.com; "
        . "font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com; "
        . "img-src 'self' data: blob: https:; "
        . "worker-src 'self' blob:; "
        . "connect-src 'self' https:; "
        . "form-action 'self' https:; "
        . "object-src 'none'; base-uri 'self'; frame-ancestors 'self'"
    );
    if (boIsHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

// Session — cờ bảo mật strict mode, HttpOnly, SameSite=Lax và Secure tự động khi chạy qua HTTPS / Trusted Proxy HTTPS
if (session_status() === PHP_SESSION_NONE) {
    $boSessionHttps = boIsHttpsRequest();
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.cookie_samesite', 'Lax');
    if ($boSessionHttps) {
        @ini_set('session.cookie_secure', '1');
    }
    if (PHP_VERSION_ID >= 70300 && !headers_sent()) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $boSessionHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    if (!headers_sent()) {
        session_start();
    }
}

// [BC172 SEC-P0-02] Env-configurable External Host & Reverse-Proxy Whitelist
// - Mặc định BOOKINGONE_ALLOW_EXTERNAL_HOST=0 (an toàn trên localhost / ngrok / cloudflared sandbox: chỉ mở vnpay-ipn/return)
// - Khi triển khai tên miền thương mại / reverse proxy: đặt BOOKINGONE_ALLOW_EXTERNAL_HOST=1 và khai báo BOOKINGONE_ALLOWED_HOSTS
$boAllowExternalRaw = strtolower($boEnv('BOOKINGONE_ALLOW_EXTERNAL_HOST', '0'));
$boAllowExternal    = in_array($boAllowExternalRaw, ['1', 'true', 'yes', 'on'], true);
$boAllowedHostsCsv  = $boEnv('BOOKINGONE_ALLOWED_HOSTS', '');
$boAllowedHosts     = [];
if ($boAllowedHostsCsv !== '') {
    foreach (explode(',', $boAllowedHostsCsv) as $hostItem) {
        $h = strtolower(trim($hostItem));
        $h = (string)preg_replace('/^\[([^\]]+)\](?::\d+)?$/', '$1', $h);
        $h = (string)preg_replace('/:\d+$/', '', $h);
        if ($h !== '') {
            $boAllowedHosts[] = $h;
        }
    }
    $boAllowedHosts = array_values(array_unique($boAllowedHosts));
}

$boEnvBaseUrl = trim($boEnv('BOOKINGONE_BASE_URL', ''));
if (empty($boAllowedHosts) && $boEnvBaseUrl !== '') {
    $parsedEnvHost = parse_url($boEnvBaseUrl, PHP_URL_HOST);
    if (is_string($parsedEnvHost) && $parsedEnvHost !== '') {
        $boAllowedHosts[] = strtolower(trim($parsedEnvHost, '[]'));
    }
}

(function () use ($boAllowExternal, $boAllowedHosts): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $rawHost  = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $hostOnly = (string)preg_replace('/^\[([^\]]+)\](?::\d+)?$/', '$1', $rawHost);
    if ($hostOnly === $rawHost) {
        $hostOnly = (string)preg_replace('/:\d+$/', '', $rawHost);
    }
    $isLocalHost = in_array($hostOnly, ['localhost', '127.0.0.1', '::1', ''], true);

    if ($boAllowExternal) {
        // Chế độ triển khai domain / reverse proxy: kiểm tra whitelist chống Host Header Injection
        if (!empty($boAllowedHosts)) {
            if (!$isLocalHost && !in_array($hostOnly, $boAllowedHosts, true)) {
                http_response_code(400);
                header('Content-Type: text/plain; charset=utf-8');
                echo '400 Bad Request: Unrecognized Host header.';
                exit;
            }
        } elseif (!$isLocalHost && !preg_match('/^[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)*$/i', $hostOnly)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo '400 Bad Request: Invalid Host header.';
            exit;
        }
        return;
    }

    // Chế độ an toàn cục bộ (BOOKINGONE_ALLOW_EXTERNAL_HOST=0):
    // Nếu truy cập qua tên miền ngoài localhost hoặc qua proxy X-Forwarded-For, chỉ mở duy nhất
    // endpoint vnpay-ipn.php và vnpay-return.php; chặn tuyệt đối Admin và dữ liệu khách hàng.
    $firstForwarded = !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
        ? trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0])
        : '';
    $hasExternalForward = ($firstForwarded !== '' && !in_array($firstForwarded, ['127.0.0.1', '::1'], true));

    if (!$isLocalHost || $hasExternalForward) {
        $scriptName = strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
        $allowedTunnelScripts = ['vnpay-ipn.php', 'vnpay-return.php'];
        if (!in_array($scriptName, $allowedTunnelScripts, true)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo '403 Forbidden: External access is disabled (BOOKINGONE_ALLOW_EXTERNAL_HOST=0). Configure BOOKINGONE_ALLOW_EXTERNAL_HOST=1 and BOOKINGONE_ALLOWED_HOSTS for production deployment.';
            exit;
        }
    }
})();

// [BC172 SEC-P2-02] Hằng số BASE_URL an toàn — ưu tiên BOOKINGONE_BASE_URL (chống Host Header Injection)
if ($boEnvBaseUrl !== '' && preg_match('#^https?://[a-z0-9.\-:\[\]]+(/.*)?$#i', $boEnvBaseUrl)) {
    $resolvedBaseUrl = rtrim($boEnvBaseUrl, '/') . '/';
} elseif (!empty($_SERVER['HTTP_HOST'])) {
    $rawHost  = trim((string)$_SERVER['HTTP_HOST']);
    $safeHost = preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)*|\[::1\]|127\.0\.0\.1)(?::\d{1,5})?$/i', $rawHost)
        ? $rawHost
        : 'localhost';
    if (!empty($boAllowedHosts)) {
        $safeHostOnly = strtolower((string)preg_replace('/:\d+$/', '', (string)preg_replace('/^\[([^\]]+)\](?::\d+)?$/', '$1', $safeHost)));
        if (!in_array($safeHostOnly, $boAllowedHosts, true) && !in_array($safeHostOnly, ['localhost', '127.0.0.1', '::1'], true)) {
            $safeHost = $boAllowedHosts[0];
        }
    }
    $scheme = $boIsHttps ? 'https' : 'http';
    $reqUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if (strpos($reqUri, '/BookingOne/') === 0 || $reqUri === '/BookingOne') {
        $resolvedBaseUrl = $scheme . '://' . $safeHost . '/BookingOne/';
    } elseif (strpos($reqUri, '/PTPMMNM/booking_khach_san/') === 0) {
        $resolvedBaseUrl = $scheme . '://' . $safeHost . '/PTPMMNM/booking_khach_san/';
    } else {
        $resolvedBaseUrl = $scheme . '://' . $safeHost . '/';
    }
} else {
    $resolvedBaseUrl = 'http://localhost/BookingOne/';
}
define('BASE_URL', $resolvedBaseUrl);
define('SITE_NAME', 'BookingOne');

if (!defined('GOOGLE_MAPS_API_KEY')) {
    define('GOOGLE_MAPS_API_KEY', $boEnv('GOOGLE_MAPS_API_KEY', ''));
}
if (!defined('FLASK_RECOMMENDATION_API_URL')) {
    $flaskUrl = $boEnv('FLASK_RECOMMENDATION_API_URL', '');
    define('FLASK_RECOMMENDATION_API_URL', $flaskUrl !== '' ? rtrim($flaskUrl, '/') : 'http://127.0.0.1:5000');
}
if (!defined('FLASK_API_TIMEOUT_SECONDS')) {
    $flaskTimeout = (int)$boEnv('FLASK_API_TIMEOUT_SECONDS', '8');
    define('FLASK_API_TIMEOUT_SECONDS', max(1, $flaskTimeout));
}

// Require hàm tiện ích, bộ giới hạn tần suất / audit bảo mật, và lớp Database
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/rate-limit-functions.php';
require_once __DIR__ . '/../classes/Database.php';

// [BC172 SEC-P2-07] Session Idle Timeout (mặc định 120 phút không hoạt động -> tự động đăng xuất & chuyển hướng sạch)
(function () use ($boEnv): void {
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $uid = (int)($_SESSION['UserId'] ?? 0);
    if ($uid <= 0) {
        return;
    }
    $idleMinutes = (int)$boEnv('BOOKINGONE_SESSION_IDLE_MINUTES', '120');
    if ($idleMinutes < 5) {
        $idleMinutes = 120;
    }
    $idleSeconds = $idleMinutes * 60;
    $now         = time();
    $lastActive  = (int)($_SESSION['bo_last_activity'] ?? 0);

    if ($lastActive > 0 && ($now - $lastActive) > $idleSeconds) {
        $expiredRole = (string)($_SESSION['UserRole'] ?? '');
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                null,
                'session_idle_expired',
                'info',
                $uid,
                $expiredRole !== '' ? $expiredRole : null,
                "Phiên đăng nhập hết hạn do không hoạt động quá {$idleMinutes} phút."
            );
        }

        $_SESSION = [];
        if (!headers_sent()) {
            session_regenerate_id(true);
        }

        $scriptName = strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
        $skipRedirectScripts = ['dang-nhap.php', 'dang-ky.php', 'quen-mat-khau.php', 'dat-lai-mat-khau.php', 'health.php', 'vnpay-ipn.php', 'vnpay-return.php'];
        if (in_array($scriptName, $skipRedirectScripts, true)) {
            return;
        }

        $accept     = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        $xhr        = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $isApiCall  = strpos($accept, 'application/json') !== false
            || $xhr === 'xmlhttprequest'
            || strpos($scriptPath, '/api-') !== false
            || strpos($scriptPath, '/api/') !== false
            || strpos($scriptPath, '/ajax/') !== false;

        if ($isApiCall) {
            if (!headers_sent()) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'ok'      => false,
                'error'   => 'session_expired',
                'message' => 'Phiên đăng nhập đã hết hạn do không hoạt động. Vui lòng đăng nhập lại.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (!headers_sent()) {
            header('Location: ' . BASE_URL . 'dang-nhap.php?expired=1');
            exit;
        }
        return;
    }

    $_SESSION['bo_last_activity'] = $now;
})();
