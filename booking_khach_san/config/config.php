<?php
// Không hiển thị warning/stack trace ra HTML, kể cả khi chạy local qua Apache.
// Lỗi vẫn được ghi nội bộ để xử lý; tránh lộ đường dẫn, cấu trúc source hoặc dữ liệu phiên.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', dirname(__DIR__, 2) . '/runtime_logs/php_errors.log');

// Timezone
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Session — tăng cường cờ bảo mật HttpOnly, SameSite=Lax và Secure khi chạy qua HTTPS (BC83.5)
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.cookie_httponly', '1');
    if ($isHttps) {
        @ini_set('session.cookie_secure', '1');
    }
    if (PHP_VERSION_ID >= 70300 && !headers_sent()) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_start();
}

// Nạp cấu hình database & biến môi trường .env trước khi đọc GOOGLE_MAPS_API_KEY / BASE_URL / FLASK_*
require_once __DIR__ . '/database.php';

// Hằng số chung — ưu tiên Alias chính thức /BookingOne/, hỗ trợ docroot trực tiếp và fallback CLI
$envBaseUrl = trim((string)(getenv('BOOKINGONE_BASE_URL') ?: ($_ENV['BOOKINGONE_BASE_URL'] ?? '')));
if ($envBaseUrl !== '') {
    $resolvedBaseUrl = rtrim($envBaseUrl, '/') . '/';
} elseif (!empty($_SERVER['HTTP_HOST'])) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $reqUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if (strpos($reqUri, '/BookingOne/') === 0 || $reqUri === '/BookingOne') {
        $resolvedBaseUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . '/BookingOne/';
    } elseif (strpos($reqUri, '/PTPMMNM/booking_khach_san/') === 0) {
        $resolvedBaseUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . '/PTPMMNM/booking_khach_san/';
    } else {
        $resolvedBaseUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . '/';
    }
} else {
    $resolvedBaseUrl = 'http://localhost/BookingOne/';
}
define('BASE_URL', $resolvedBaseUrl);
define('SITE_NAME', 'BookingOne');
if (!defined('GOOGLE_MAPS_API_KEY')) {
    define('GOOGLE_MAPS_API_KEY', trim((string)(getenv('GOOGLE_MAPS_API_KEY') ?: ($_ENV['GOOGLE_MAPS_API_KEY'] ?? ''))));
}
if (!defined('FLASK_RECOMMENDATION_API_URL')) {
    $flaskUrl = trim((string)(getenv('FLASK_RECOMMENDATION_API_URL') ?: ($_ENV['FLASK_RECOMMENDATION_API_URL'] ?? '')));
    define('FLASK_RECOMMENDATION_API_URL', $flaskUrl !== '' ? rtrim($flaskUrl, '/') : 'http://127.0.0.1:5000');
}
if (!defined('FLASK_API_TIMEOUT_SECONDS')) {
    $flaskTimeout = (int)(getenv('FLASK_API_TIMEOUT_SECONDS') ?: ($_ENV['FLASK_API_TIMEOUT_SECONDS'] ?? 8));
    define('FLASK_API_TIMEOUT_SECONDS', max(1, $flaskTimeout));
}

// Require hàm tiện ích và lớp Database
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../classes/Database.php';

// [BC90] Bảo vệ môi trường thử nghiệm khi mở HTTPS Tunnel (ngrok / cloudflared):
// Nếu truy cập qua tên miền ngoài localhost hoặc qua proxy X-Forwarded-For, chỉ mở duy nhất
// endpoint vnpay-ipn.php và vnpay-return.php; chặn tuyệt đối Admin và dữ liệu khách hàng thật.
(function (): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $rawHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $hostOnly = preg_replace('/:\d+$/', '', $rawHost);
    $isLocalHost = in_array($hostOnly, ['localhost', '127.0.0.1', '[::1]', '::1', ''], true);
    $hasExternalForward = !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
        && !in_array(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]), ['127.0.0.1', '::1'], true);

    if (!$isLocalHost || $hasExternalForward) {
        $scriptName = strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
        $allowedTunnelScripts = ['vnpay-ipn.php', 'vnpay-return.php'];
        if (!in_array($scriptName, $allowedTunnelScripts, true)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo '403 Forbidden: Tunnel Protection Active — Only VNPay Sandbox callback endpoints (vnpay-ipn.php / vnpay-return.php) are accessible externally.';
            exit;
        }
    }
})();
