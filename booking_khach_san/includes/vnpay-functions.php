<?php
/**
 * includes/vnpay-functions.php
 * Tích hợp cổng thanh toán VNPay Sandbox (API v2.1.0, HMAC-SHA512) cho BookingOne.
 *
 * Nguyên tắc bảo mật:
 * - Đọc VNPAY_TMN_CODE, VNPAY_HASH_SECRET, VNPAY_URL, VNPAY_RETURN_URL từ biến môi trường / .env.
 * - Không hardcode khóa bí mật trong mã nguồn.
 * - Return URL chỉ dùng để hiển thị kết quả từ CSDL; tuyệt đối không tự ghi nhận đã thanh toán từ tham số trình duyệt.
 * - Chỉ IPN (vnpay-ipn.php) đã xác minh HMAC-SHA512, mã giao dịch, số tiền và trạng thái mới được cập nhật thanh toán thành công.
 */

require_once __DIR__ . '/payment-functions.php';
require_once __DIR__ . '/data-classification-functions.php';
require_once __DIR__ . '/commission-functions.php';
require_once __DIR__ . '/deposit-policy-functions.php';

const VNPAY_DEFAULT_SANDBOX_URL = 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html';

if (!function_exists('boNormalizeVnpayIpv4')) {
    /**
     * [BC172] Chuẩn hóa địa chỉ IP cho tham số vnp_IpAddr theo yêu cầu IPv4 của VNPAY 2.1.0.
     * Chuyển ::1, ::ffff:x.x.x.x hoặc mọi địa chỉ IPv6/không hợp lệ về IPv4 an toàn (mặc định 127.0.0.1).
     */
    function boNormalizeVnpayIpv4(string $ip): string
    {
        $clean = trim($ip);
        if ($clean === '' || $clean === '::1') {
            return '127.0.0.1';
        }
        if (stripos($clean, '::ffff:') === 0) {
            $mapped = substr($clean, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $mapped;
            }
        }
        if (filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $clean;
        }
        return '127.0.0.1';
    }
}

if (!function_exists('boResolveVnpayCaBundlePath')) {
    /**
     * [BC172] Xác định đường dẫn CA bundle cấu hình được (VNPAY_CA_BUNDLE -> storage_secure_config/cacert.pem -> OS/PHP default).
     */
    function boResolveVnpayCaBundlePath(?array $cfg = null): ?string
    {
        $candidates = [];
        if (is_array($cfg) && !empty($cfg['ca_bundle'])) {
            $candidates[] = trim((string)$cfg['ca_bundle']);
        }
        $envCa = trim((string)(getenv('VNPAY_CA_BUNDLE') ?: ($_ENV['VNPAY_CA_BUNDLE'] ?? '')));
        if ($envCa !== '') {
            $candidates[] = $envCa;
        }
        $candidates[] = dirname(__DIR__, 2) . '/storage_secure_config/cacert.pem';
        $phpCurlCa = trim((string)ini_get('curl.cainfo'));
        if ($phpCurlCa !== '') {
            $candidates[] = $phpCurlCa;
        }
        $phpSslCa = trim((string)ini_get('openssl.cafile'));
        if ($phpSslCa !== '') {
            $candidates[] = $phpSslCa;
        }
        $candidates[] = 'C:/xampp/phpMyAdmin/vendor/composer/ca-bundle/res/cacert.pem';

        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }
}

if (!function_exists('boComputeBookingReceiptToken')) {
    /**
     * [BC172 SEC-P0-01] Tạo HMAC-SHA256 receipt token gắn chặt với (Ma_Dat_Phong, Ma_Don_Dat_Phong) cho trang xác nhận đặt phòng.
     */
    function boComputeBookingReceiptToken(int $bookingId, string $bookingCode): string
    {
        $bookingCode = trim($bookingCode);
        if ($bookingId <= 0 || $bookingCode === '') {
            return '';
        }
        $secretParts = [];
        $vCfg = function_exists('getVnpayConfig') ? getVnpayConfig() : [];
        if (!empty($vCfg['hash_secret'])) {
            $secretParts[] = (string)$vCfg['hash_secret'];
        }
        if (defined('DB_PASS') && DB_PASS !== '') {
            $secretParts[] = (string)DB_PASS;
        }
        $secretParts[] = __DIR__;
        $key = hash('sha256', 'bo_booking_receipt_v1|' . implode('|', $secretParts), true);
        return hash_hmac('sha256', $bookingId . '|' . $bookingCode, $key);
    }
}

if (!function_exists('boGrantSessionBookingReceipt')) {
    /**
     * [BC172 SEC-P0-01] Cấp quyền xem biên lai đặt phòng trong phiên hiện tại (cho Return URL / Checkout).
     */
    function boGrantSessionBookingReceipt(int $bookingId): void
    {
        if ($bookingId <= 0 || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (!isset($_SESSION['bo_recent_booking_ids']) || !is_array($_SESSION['bo_recent_booking_ids'])) {
            $_SESSION['bo_recent_booking_ids'] = [];
        }
        $_SESSION['bo_recent_booking_ids'][$bookingId] = time();
        if (count($_SESSION['bo_recent_booking_ids']) > 25) {
            asort($_SESSION['bo_recent_booking_ids']);
            $_SESSION['bo_recent_booking_ids'] = array_slice($_SESSION['bo_recent_booking_ids'], -25, null, true);
        }
    }
}

if (!function_exists('boHasValidSessionBookingReceipt')) {
    /**
     * [BC172 SEC-P0-01] Kiểm tra phiên hiện tại có bằng chứng biên lai hợp lệ cho $bookingId hay không.
     */
    function boHasValidSessionBookingReceipt(int $bookingId, int $ttlSeconds = 7200): bool
    {
        if ($bookingId <= 0 || session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        if (empty($_SESSION['bo_recent_booking_ids']) || !is_array($_SESSION['bo_recent_booking_ids'])) {
            return false;
        }
        if (!array_key_exists($bookingId, $_SESSION['bo_recent_booking_ids'])) {
            return false;
        }
        $val = $_SESSION['bo_recent_booking_ids'][$bookingId];
        if ($val === true) {
            return true;
        }
        $ts = (int)$val;
        if ($ts <= 0) {
            return false;
        }
        if ((time() - $ts) > max(60, $ttlSeconds)) {
            unset($_SESSION['bo_recent_booking_ids'][$bookingId]);
            return false;
        }
        return true;
    }
}

if (!function_exists('boMapQueryDrResultToVnpayStatus')) {
    /**
     * [BC172] Ánh xạ kết quả QueryDR sang vnpay_status hiển thị — bảo toàn tuyệt đối Criterion 9 (late_reconciliation_required).
     */
    function boMapQueryDrResultToVnpayStatus(array $res): string
    {
        $status = trim((string)($res['status'] ?? ''));
        $code   = trim((string)($res['code'] ?? ''));
        if (
            $status === 'late_reconciliation_required'
            || $code === 'late_reconciliation_required'
            || !empty($res['late_callback_guarded'])
            || !empty($res['reconciliation_required'])
        ) {
            return 'late_reconciliation_required';
        }
        if (!empty($res['ok']) && in_array($status, ['confirmed', 'already_confirmed', ''], true)) {
            return 'confirmed';
        }
        return 'pending_ipn';
    }
}

if (!function_exists('boReconcileLockState')) {
    /**
     * [BC172] Khóa đối soát per-booking có đếm độ sâu lồng nhau (tránh giải phóng sớm khi QueryDR gọi lồng processVnpayIpn).
     *
     * @return array{ok: bool, owned_here: bool}
     */
    function boReconcileLockState(PDO $db, int $bookingId, string $op, bool $ownedHere = false, int $timeoutSec = 3): array
    {
        static $heldDepth = [];
        if ($bookingId <= 0) {
            return ['ok' => true, 'owned_here' => false];
        }
        if (!function_exists('boAcquireBookingReconcileLock') && is_file(__DIR__ . '/booking-hold-functions.php')) {
            require_once __DIR__ . '/booking-hold-functions.php';
        }
        if (!function_exists('boAcquireBookingReconcileLock')) {
            return ['ok' => true, 'owned_here' => false];
        }
        $connKey = spl_object_id($db) . ':' . $bookingId;
        if ($op === 'enter') {
            if (!empty($heldDepth[$connKey])) {
                $heldDepth[$connKey]++;
                return ['ok' => true, 'owned_here' => false];
            }
            if (!boAcquireBookingReconcileLock($db, $bookingId, $timeoutSec)) {
                return ['ok' => false, 'owned_here' => false];
            }
            $heldDepth[$connKey] = 1;
            return ['ok' => true, 'owned_here' => true];
        }
        if (!empty($heldDepth[$connKey])) {
            $heldDepth[$connKey]--;
            if ($heldDepth[$connKey] <= 0) {
                unset($heldDepth[$connKey]);
                if ($ownedHere && function_exists('boReleaseBookingReconcileLock')) {
                    boReleaseBookingReconcileLock($db, $bookingId);
                }
            }
        } elseif ($ownedHere && function_exists('boReleaseBookingReconcileLock')) {
            boReleaseBookingReconcileLock($db, $bookingId);
        }
        return ['ok' => true, 'owned_here' => false];
    }
}

/**
 * Đường dẫn file cấu hình bảo mật VNPay nằm NGOÀI public web root.
 */
function getVnpaySecureConfigPath(): string
{
    return dirname(__DIR__, 2) . '/storage_secure_config/vnpay_merchant.local.env';
}

/**
 * Đọc biến cấu hình VNPay từ file cục bộ ngoài public web root (không nạp từ webroot .env, không in secret).
 */
function loadVnpayEnvFiles(): array
{
    static $vars = null;
    if ($vars !== null) {
        return $vars;
    }
    $vars = [];
    $secPath = getVnpaySecureConfigPath();
    if (is_file($secPath) && is_readable($secPath)) {
        $lines = file($secPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k !== '') {
                    $vars[$k] = $v;
                }
            }
        }
    }
    return $vars;
}

/**
 * Lấy cấu hình VNPay Sandbox API 2.1.0 từ file bảo mật ngoài public web root.
 * Giữ VNPAY LIVE = OFF tuyệt đối ở giai đoạn Sandbox (BC90).
 */
function getVnpayConfig(): array
{
    $vars = loadVnpayEnvFiles();
    $get  = static function (string $key, string $default = '') use ($vars): string {
        if (array_key_exists($key, $vars)) {
            return trim((string)$vars[$key]);
        }
        return $default;
    };

    $tmnCode           = $get('VNPAY_TMN_CODE', '');
    $hashSecret        = $get('VNPAY_HASH_SECRET', '');
    $vnpUrl            = $get('VNPAY_URL', VNPAY_DEFAULT_SANDBOX_URL);
    $returnUrl         = $get('VNPAY_RETURN_URL', '');
    $ipnPublicBase     = $get('VNPAY_IPN_PUBLIC_BASE_URL', '');
    $allowedEmails     = $get('VNPAY_SANDBOX_ALLOWED_EMAILS', '');
    $appEnv            = strtolower($get('APP_ENV', 'production'));
    $allowProduction   = ($get('VNPAY_ALLOW_PRODUCTION', '0') === '1');
    $allowCustomers    = ($get('VNPAY_SANDBOX_ALLOW_CUSTOMERS', '0') === '1');
    $caBundle          = $get('VNPAY_CA_BUNDLE', (string)(getenv('VNPAY_CA_BUNDLE') ?: ($_ENV['VNPAY_CA_BUNDLE'] ?? '')));

    if ($vnpUrl === '') {
        $vnpUrl = VNPAY_DEFAULT_SANDBOX_URL;
    }
    if ($returnUrl === '' && defined('BASE_URL')) {
        $returnUrl = BASE_URL . 'vnpay-return.php';
    }

    return [
        'tmn_code'                => $tmnCode,
        'hash_secret'             => $hashSecret,
        'vnp_url'                 => $vnpUrl,
        'return_url'              => $returnUrl,
        'ipn_public_base_url'     => $ipnPublicBase,
        'sandbox_allowed_emails'  => $allowedEmails,
        'app_env'                 => $appEnv,
        'allow_production'        => $allowProduction,
        'sandbox_allow_customers' => $allowCustomers,
        'ca_bundle'               => $caBundle,
    ];
}

/**
 * Kiểm tra tài khoản hiện tại có được phép thực hiện giao dịch VNPay Sandbox hay không.
 * - Admin / Operator luôn được phép thao tác trong phạm vi quản trị.
 * - Email trong VNPAY_SANDBOX_ALLOWED_EMAILS luôn được phép.
 * - Ở môi trường phát triển cục bộ phía server (APP_ENV=local/development, VNPAY_ALLOW_PRODUCTION=0,
 *   VNPAY_SANDBOX_ALLOW_CUSTOMERS=1, URL là sandbox.vnpayment.vn), mọi Customer đã đăng nhập hợp lệ
 *   được phép thanh toán cho chính đơn của mình mà không cần thêm email vào whitelist.
 * - Không xác định môi trường bằng HTTP_HOST do client gửi.
 */
function canExecuteVnpaySandboxPayment(int $userId, string $userRole, string $userEmail = '', ?array $configOverride = null): bool
{
    if ($userId <= 0) {
        return false;
    }
    $role = strtolower(trim($userRole));
    if (in_array($role, ['admin', 'super_admin', 'operator'], true)) {
        return true;
    }

    $cfg = $configOverride ?? getVnpayConfig();
    $isSandboxUrl = strpos(strtolower((string)($cfg['vnp_url'] ?? '')), 'sandbox.vnpayment.vn') !== false;
    $isServerLocalDev = in_array(strtolower((string)($cfg['app_env'] ?? 'production')), ['local', 'development', 'dev'], true);
    $allowProduction = !empty($cfg['allow_production']);
    $allowCustomers = !empty($cfg['sandbox_allow_customers']);

    if ($role === 'customer' && $isServerLocalDev && !$allowProduction && $isSandboxUrl && $allowCustomers) {
        return true;
    }

    $email = strtolower(trim($userEmail));
    if ($email === '') {
        return false;
    }
    $rawList = array_filter(array_map(
        static fn(string $s): string => strtolower(trim($s)),
        explode(',', (string)($cfg['sandbox_allowed_emails'] ?? ''))
    ));
    return in_array($email, $rawList, true);
}

/**
 * [BC83.3 / BC90 / BC173 VNP-BC173-01] Kiểm tra trạng thái môi trường cổng thanh toán VNPay.
 * Mặc định an toàn tuyệt đối là SANDBOX (VNPAY_ALLOW_PRODUCTION=0 -> mọi URL non-sandbox bị PRODUCTION_BLOCKED).
 * Chỉ mở chế độ PRODUCTION khi file cấu hình ngoài webroot tường minh bật VNPAY_ALLOW_PRODUCTION=1
 * kèm URL cổng production và đủ bộ VNPAY_TMN_CODE + VNPAY_HASH_SECRET.
 */
function getVnpayEnvironmentStatus(?array $configOverride = null): array
{
    $cfg             = $configOverride ?? getVnpayConfig();
    $url             = strtolower((string)($cfg['vnp_url'] ?? ''));
    $isSandboxUrl    = strpos($url, 'sandbox.vnpayment.vn') !== false;
    $hasTmn          = !empty($cfg['tmn_code']);
    $hasSecret       = !empty($cfg['hash_secret']);
    $hasCreds        = $hasTmn && $hasSecret;
    $allowProduction = !empty($cfg['allow_production']);
    $liveEnabled     = (!$isSandboxUrl && $allowProduction && $hasCreds);
    $mode            = $isSandboxUrl
        ? 'SANDBOX'
        : ($liveEnabled ? 'PRODUCTION' : 'PRODUCTION_BLOCKED');
    $ipnPublic = !empty($cfg['ipn_public_base_url'])
        ? rtrim((string)$cfg['ipn_public_base_url'], '/') . '/vnpay-ipn.php'
        : '';

    if ($mode === 'PRODUCTION') {
        $secNote = 'Đang vận hành ở chế độ VNPay Production API 2.1.0 (VNPAY_ALLOW_PRODUCTION=1, HMAC-SHA512 + IPN Server-to-Server).';
    } elseif ($mode === 'PRODUCTION_BLOCKED') {
        $secNote = !$allowProduction
            ? 'BỊ CHẶN: VNPAY_ALLOW_PRODUCTION=0 — hệ thống chỉ cho phép kết nối VNPay Sandbox (VNPAY LIVE = OFF).'
            : 'BỊ CHẶN: Đã bật VNPAY_ALLOW_PRODUCTION=1 nhưng thiếu VNPAY_TMN_CODE hoặc VNPAY_HASH_SECRET ngoài webroot.';
    } else {
        $secNote = $hasCreds
            ? 'Đang vận hành ở chế độ VNPay Sandbox API 2.1.0 an toàn (HMAC-SHA512 + IPN Server-to-Server, LIVE = OFF).'
            : 'BLOCKED KẾT NỐI SANDBOX THẬT: Đã cấu hình vnp_TmnCode=' . ($cfg['tmn_code'] ?: 'N/A') . ' ngoài webroot nhưng đang chờ người dùng nhập VNPAY_HASH_SECRET mới vào storage_secure_config/vnpay_merchant.local.env.';
    }

    return [
        'mode'                  => $mode,
        'is_sandbox'            => $isSandboxUrl,
        'live_enabled'          => $liveEnabled,
        'config_outside_webroot'=> is_file(getVnpaySecureConfigPath()),
        'has_tmn_code'          => $hasTmn,
        'has_secret_key'        => $hasSecret,
        'has_credentials'       => $hasCreds,
        'allow_production_flag' => $allowProduction,
        'production_ready'      => $liveEnabled,
        'vnp_url'               => $cfg['vnp_url'],
        'return_url'            => $cfg['return_url'],
        'ipn_url_local'         => (defined('BASE_URL') ? BASE_URL : 'http://localhost/BookingOne/') . 'vnpay-ipn.php',
        'ipn_url_public'        => $ipnPublic,
        'tmn_code'              => $cfg['tmn_code'],
        'tmn_code_masked'       => $hasTmn ? (substr($cfg['tmn_code'], 0, 3) . '***') : 'MISSING',
        'security_note'         => $secNote,
    ];
}

function isVnpayConfigured(?array $configOverride = null): bool
{
    $cfg = $configOverride ?? getVnpayConfig();
    return $cfg['tmn_code'] !== '' && $cfg['hash_secret'] !== '' && $cfg['vnp_url'] !== '' && $cfg['return_url'] !== '';
}

/**
 * Tạo chuỗi hashData và query string có chữ ký HMAC-SHA512 chuẩn VNPay v2.1.0.
 */
function buildVnpaySignedQuery(array $params, string $hashSecret): string
{
    $filtered = [];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $filtered[(string)$key] = (string)$value;
    }
    ksort($filtered);

    $pairs = [];
    foreach ($filtered as $key => $value) {
        $pairs[] = urlencode($key) . '=' . urlencode($value);
    }
    $hashData   = implode('&', $pairs);
    $secureHash = hash_hmac('sha512', $hashData, $hashSecret);

    return $hashData . '&vnp_SecureHash=' . $secureHash;
}

/**
 * Ký chữ ký HMAC-SHA512 cho mảng tham số vnp_* chuẩn VNPay v2.1.0 (dùng cho đồng bộ nội bộ QueryDR -> IPN).
 */
function signVnpayParams(array $params, string $hashSecret): string
{
    $data = [];
    foreach ($params as $key => $value) {
        $keyStr = (string)$key;
        if (!str_starts_with($keyStr, 'vnp_')) {
            continue;
        }
        if ($keyStr === 'vnp_SecureHash' || $keyStr === 'vnp_SecureHashType') {
            continue;
        }
        if (is_array($value) || $value === null || (string)$value === '') {
            continue;
        }
        $data[$keyStr] = (string)$value;
    }
    ksort($data);

    $pairs = [];
    foreach ($data as $key => $value) {
        $pairs[] = urlencode($key) . '=' . urlencode($value);
    }
    return hash_hmac('sha512', implode('&', $pairs), $hashSecret);
}

/**
 * Xác minh chữ ký HMAC-SHA512 từ VNPay Return URL hoặc IPN.
 */
function verifyVnpaySignature(array $inputParams, string $hashSecret): bool
{
    $receivedHash = (string)($inputParams['vnp_SecureHash'] ?? '');
    if ($receivedHash === '' || $hashSecret === '') {
        return false;
    }

    $data = [];
    foreach ($inputParams as $key => $value) {
        $keyStr = (string)$key;
        if (!str_starts_with($keyStr, 'vnp_')) {
            continue;
        }
        if ($keyStr === 'vnp_SecureHash' || $keyStr === 'vnp_SecureHashType') {
            continue;
        }
        if (is_array($value) || (string)$value === '') {
            continue;
        }
        $data[$keyStr] = (string)$value;
    }
    ksort($data);

    $pairs = [];
    foreach ($data as $key => $value) {
        $pairs[] = urlencode($key) . '=' . urlencode($value);
    }
    $hashData     = implode('&', $pairs);
    $expectedHash = hash_hmac('sha512', $hashData, $hashSecret);

    return hash_equals(strtolower($expectedHash), strtolower($receivedHash));
}

/**
 * Tạo bản ghi THANHTOAN (cho_thanh_toan) và sinh URL thanh toán VNPay (mặc định Sandbox).
 *
 * @param string $payType 'deposit' (đặt cọc theo chính sách xác minh của khách sạn) hoặc 'full' (toàn bộ / phần còn lại)
 */
function createVnpayTransactionAndUrl(PDO $db, int $bookingId, string $payType = 'full', string $clientIp = '127.0.0.1', ?string $idempotencyKey = null, ?array $configOverride = null): array
{
    $envSt = getVnpayEnvironmentStatus($configOverride);
    if ($envSt['mode'] === 'PRODUCTION_BLOCKED' || (empty($envSt['is_sandbox']) && empty($envSt['live_enabled']))) {
        return ['ok' => false, 'reason' => 'production_blocked', 'message' => 'Chốt chặn an toàn: VNPAY_ALLOW_PRODUCTION=0, chỉ cho phép URL Sandbox.'];
    }
    if (!isVnpayConfigured($configOverride)) {
        return ['ok' => false, 'reason' => 'not_configured', 'message' => 'BLOCKED: VNPay Sandbox chưa có VNPAY_HASH_SECRET mới trong file bảo mật storage_secure_config/vnpay_merchant.local.env.'];
    }
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking', 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }
    $cleanIdempKey = ($idempotencyKey !== null && preg_match('/^[A-Za-z0-9_\-\.]{8,64}$/', trim($idempotencyKey)))
        ? trim($idempotencyKey)
        : null;

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }
        if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy') {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'reason' => 'booking_cancelled', 'message' => 'Đơn đặt phòng đã bị hủy, không thể thanh toán.'];
        }

        // [BC83.5] Nếu đơn đang ở trạng thái cho_xac_nhan nhưng đã quá thời hạn giữ chỗ (Thoi_Han_Giu_Cho <= NOW()),
        // tự động giải phóng tồn kho và từ chối khởi tạo thanh toán cho đơn quá hạn.
        if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'cho_xac_nhan'
            && empty($dp['Ma_Xac_Nhan_Khach_San'])
            && !empty($dp['Thoi_Han_Giu_Cho'])
            && strtotime((string)$dp['Thoi_Han_Giu_Cho']) <= time()
            && in_array((string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), ['chua_thanh_toan', 'cho_xac_nhan_coc', 'that_bai'], true)
            && getNetPaidAmount($db, $bookingId) <= 0.01
        ) {
            if ($startedTx) $db->rollBack();
            require_once __DIR__ . '/booking-ops-functions.php';
            if (function_exists('releaseSingleExpiredBookingHold')) {
                releaseSingleExpiredBookingHold($db, $bookingId, null, 'vnpay_expired_guard');
            }
            return [
                'ok'      => false,
                'reason'  => 'booking_hold_expired',
                'message' => 'Đơn đặt phòng đã quá thời hạn giữ chỗ (' . $dp['Thoi_Han_Giu_Cho'] . '). Hệ thống đã tự động giải phóng phòng.',
            ];
        }

        // [BC83.3 / BC90] Chặn thanh toán với 144 khách sạn reference và kiểm tra chính sách đối tác
        $stPolicy = $db->prepare("
            SELECT ks.Trang_Thai AS KS_Trang_Thai,
                   COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                   ks.Ma_Doi_Tac,
                   COALESCE(dt.Chinh_Sach_Thanh_Toan, 'pay_after_confirm') AS Chinh_Sach_Thanh_Toan
            FROM KHACHSAN ks
            LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
            WHERE ks.Ma_Khach_San = :hid
            LIMIT 1
        ");
        $stPolicy->execute([':hid' => (int)$dp['Ma_Khach_San']]);
        $policyRow = $stPolicy->fetch(PDO::FETCH_ASSOC);
        if (!$policyRow || (string)($policyRow['KS_Trang_Thai'] ?? '') === 'reference') {
            if ($startedTx) $db->rollBack();
            return [
                'ok'      => false,
                'reason'  => 'reference_hotel_blocked',
                'message' => 'Khách sạn ở chế độ tham khảo (reference) chưa có hợp đồng, giá và tồn phòng thương mại xác minh — hệ thống không bật thanh toán trực tuyến.',
            ];
        }
        if ((int)$policyRow['An_Danh_Muc_Chinh'] === 0) {
            $depPol     = getHotelDepositPolicy($db, (int)$dp['Ma_Khach_San']);
            $lockedMode = trim((string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? ''));
            if ($lockedMode === '' && empty($depPol['verified'])) {
                if ($startedTx) $db->rollBack();
                return [
                    'ok'      => false,
                    'reason'  => 'unverified_payment_policy',
                    'message' => 'Khách sạn chưa xác minh chính sách đặt cọc & thanh toán — hệ thống không mở thu tiền trực tuyến.',
                ];
            }
            $effMode    = $lockedMode !== '' ? $lockedMode : (string)$depPol['mode'];
            $collectTim = (string)($depPol['collect_timing'] ?? 'after_hotel_confirm');

            if ($effMode === 'no_deposit' && $payType === 'deposit') {
                if ($startedTx) $db->rollBack();
                return [
                    'ok'      => false,
                    'reason'  => 'no_deposit_required',
                    'message' => 'Đơn đặt phòng áp dụng chính sách Không yêu cầu đặt cọc — không thu tiền cọc trực tuyến.',
                ];
            }
            if ($effMode === 'no_deposit' && $collectTim === 'at_checkin') {
                if ($startedTx) $db->rollBack();
                return [
                    'ok'      => false,
                    'reason'  => 'pay_at_hotel_only',
                    'message' => 'Khách sạn áp dụng chính sách Không yêu cầu đặt cọc (thanh toán trực tiếp tại khách sạn khi nhận phòng).',
                ];
            }
            if ($collectTim === 'after_hotel_confirm') {
                $curBookingSt  = (string)($dp['Trang_Thai_Dat_Phong'] ?? 'cho_xac_nhan');
                $hotelConfCode = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
                if ($curBookingSt === 'cho_xac_nhan' || $hotelConfCode === '') {
                    if ($startedTx) $db->rollBack();
                    return [
                        'ok'      => false,
                        'reason'  => 'awaiting_hotel_confirmation',
                        'message' => 'Theo chính sách của đối tác, hệ thống chỉ thu tiền trực tuyến sau khi khách sạn xác nhận giữ phòng và cấp Mã xác nhận khách sạn (Ma_Xac_Nhan_Khach_San).',
                    ];
                }
            }
        }

        $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
        $refundSummary     = getRefundObligationSummary($db, $bookingId);
        $completedRefunded = $refundSummary['total_refunded'];
        $payInfo           = calculateBookingPaymentBreakdown($dp, null, $confirmedPaid, $completedRefunded, $refundSummary);
        if ($payInfo['con_lai'] <= 0.01) {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'reason' => 'already_paid', 'message' => 'Đơn đặt phòng này đã được thanh toán đủ.'];
        }

        if ($payType === 'deposit') {
            if ($payInfo['da_thanh_toan'] > 0.01 || in_array($payInfo['status'], ['dat_coc', 'da_thanh_toan'], true)) {
                if ($startedTx) $db->rollBack();
                return ['ok' => false, 'reason' => 'deposit_already_paid', 'message' => 'Đơn đã thu tiền cọc trước đó (chống thu cọc nhiều lần), vui lòng thanh toán phần còn lại nếu cần.'];
            }
            $amount  = $payInfo['so_tien_can_coc'];
            if ($amount <= 0.01) {
                if ($startedTx) $db->rollBack();
                return ['ok' => false, 'reason' => 'no_deposit_required', 'message' => 'Đơn đặt phòng này không yêu cầu đặt cọc trước (0 ₫).'];
            }
            $descTag = $payInfo['deposit_ascii_tag'];
            // [BC173 WR-BOOK-015] Nếu đơn đã hoàn tất trả phòng và vừa thanh toán đủ 100%, tích điểm thưởng idempotent
            if ($newPayStatus === 'da_thanh_toan' && $newBookingStatus === 'da_tra_phong') {
                if (!function_exists('boAwardLoyaltyPointsForCompletedBooking') && is_file(__DIR__ . '/loyalty-functions.php')) {
                    require_once __DIR__ . '/loyalty-functions.php';
                }
                if (function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
                    try {
                        boAwardLoyaltyPointsForCompletedBooking($db, $bookingId, null);
                    } catch (Throwable $loyErr) {
                        error_log('[vnpay-ipn][loyalty-award] ' . $loyErr->getMessage());
                    }
                }
            }
        } else {
            $payType = 'full';
            $amount  = $payInfo['con_lai'];
            $descTag = ($payInfo['da_thanh_toan'] > 0.01) ? 'Thanh toan bo sung phan con lai' : 'Thanh toan toan bo';
        }

        if ($amount <= 0) {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'reason' => 'invalid_amount', 'message' => 'Số tiền thanh toán không hợp lệ.'];
        }

        // [BC90] Đảm bảo vnp_TxnRef duy nhất tuyệt đối cho từng lần khởi tạo thanh toán (không tái sử dụng vnp_TxnRef)
        if ($cleanIdempKey !== null) {
            $stIdempTx = $db->prepare("
                SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Trang_Thai
                FROM   THANHTOAN
                WHERE  Ma_Dat_Phong = :dp_id
                  AND  Idempotency_Key = :ikey
                LIMIT  1
            ");
            $stIdempTx->execute([':dp_id' => $bookingId, ':ikey' => $cleanIdempKey]);
            $idempRow = $stIdempTx->fetch(PDO::FETCH_ASSOC);
            if ($idempRow) {
                if ($startedTx) $db->rollBack();
                return [
                    'ok'      => false,
                    'reason'  => 'duplicate_idempotency',
                    'message' => 'Yêu cầu thanh toán này đã được gửi trước đó (mã giao dịch ' . $idempRow['Ma_Giao_Dich'] . '). Không tái sử dụng vnp_TxnRef.',
                ];
            }
        }

        // Chống double-click gửi trùng trong 3 giây cùng số tiền (trả lỗi thay vì tái sử dụng vnp_TxnRef)
        $stRecent = $db->prepare("
            SELECT Ma_Thanh_Toan, Ma_Giao_Dich
            FROM   THANHTOAN
            WHERE  Ma_Dat_Phong = :dp_id
              AND  Cong_Thanh_Toan = 'vnpay'
              AND  Trang_Thai = 'cho_thanh_toan'
              AND  ABS(So_Tien - :amt) < 0.01
              AND  Ngay_Thanh_Toan >= (NOW() - INTERVAL 3 SECOND)
            ORDER BY Ma_Thanh_Toan DESC
            LIMIT 1
        ");
        $stRecent->execute([':dp_id' => $bookingId, ':amt' => $amount]);
        $recentPending = $stRecent->fetch(PDO::FETCH_ASSOC);
        if ($recentPending && !empty($recentPending['Ma_Giao_Dich'])) {
            if ($startedTx) $db->rollBack();
            return [
                'ok'      => false,
                'reason'  => 'duplicate_submit',
                'message' => 'Đang có phiên thanh toán vừa tạo (' . $recentPending['Ma_Giao_Dich'] . '). Vui lòng đợi vài giây trước khi tạo mã giao dịch mới.',
            ];
        }

        $db->prepare("
            UPDATE THANHTOAN
            SET Trang_Thai = 'that_bai',
                Noi_Dung   = CONCAT(COALESCE(Noi_Dung, ''), ' | Huy link cu do tao giao dich moi')
            WHERE Ma_Dat_Phong = :dp_id
              AND Cong_Thanh_Toan = 'vnpay'
              AND Trang_Thai = 'cho_thanh_toan'
        ")->execute([':dp_id' => $bookingId]);

        $tzPay         = new DateTimeZone('Asia/Ho_Chi_Minh');
        $vnpCreateTs   = time();
        $vnpCreateDate = (new DateTimeImmutable('@' . $vnpCreateTs))->setTimezone($tzPay)->format('YmdHis');
        $vnpExpireDate = (new DateTimeImmutable('@' . ($vnpCreateTs + 900)))->setTimezone($tzPay)->format('YmdHis');

        $txnRef  = 'VNP' . $bookingId . '_' . $vnpCreateDate . '_' . strtoupper(bin2hex(random_bytes(3)));
        $noiDung = sprintf('%s don %s qua VNPay Sandbox (%s VND)', $descTag, (string)$dp['Ma_Don_Dat_Phong'], number_format($amount, 0, ',', '.'));

        $ins = $db->prepare("
            INSERT INTO THANHTOAN (Ma_Dat_Phong, Ma_Giao_Dich, Idempotency_Key, Cong_Thanh_Toan, So_Tien, Trang_Thai, Noi_Dung, Ngay_Thanh_Toan, Vnp_Create_Date, Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu)
            VALUES (:dp_id, :txn_ref, :ikey, 'vnpay', :so_tien, 'cho_thanh_toan', :noi_dung, NOW(), :vnp_cdate, :data_source, :data_env, :data_verify)
        ");
        $txSource = !empty($dp['Nguon_Du_Lieu_Giao_Dich']) ? (string)$dp['Nguon_Du_Lieu_Giao_Dich'] : currentTransactionSource();
        $txEnv    = !empty($dp['Moi_Truong_Du_Lieu']) ? (string)$dp['Moi_Truong_Du_Lieu'] : currentDataEnvironment();
        $txVerify = !empty($dp['Trang_Thai_Xac_Minh_Du_Lieu']) ? (string)$dp['Trang_Thai_Xac_Minh_Du_Lieu'] : currentVerificationStatus();
        $ins->execute([
            ':dp_id'       => $bookingId,
            ':txn_ref'     => $txnRef,
            ':ikey'        => $cleanIdempKey,
            ':so_tien'     => $amount,
            ':noi_dung'    => $noiDung,
            ':vnp_cdate'   => $vnpCreateDate,
            ':data_source' => $txSource,
            ':data_env'    => $txEnv,
            ':data_verify' => $txVerify,
        ]);

        if ($confirmedPaid <= 0.01 && in_array((string)($dp['Trang_Thai_Thanh_Toan'] ?? ''), ['cho_xac_nhan_coc', 'that_bai'], true)) {
            $db->prepare("UPDATE DATPHONG SET Trang_Thai_Thanh_Toan = 'chua_thanh_toan', Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id")
               ->execute([':id' => $bookingId]);
        }

        if ($startedTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'reason' => 'db_error', 'message' => 'Không thể khởi tạo giao dịch VNPay.'];
    }

    $cfg = $configOverride ?? getVnpayConfig();

    $safeIp = boNormalizeVnpayIpv4($clientIp);
    $vnpParams = [
        'vnp_Version'    => '2.1.0',
        'vnp_Command'    => 'pay',
        'vnp_TmnCode'    => $cfg['tmn_code'],
        'vnp_Amount'     => (int)round($amount * 100),
        'vnp_CurrCode'   => 'VND',
        'vnp_TxnRef'     => $txnRef,
        'vnp_OrderInfo'  => $descTag . ' don dat phong ' . $dp['Ma_Don_Dat_Phong'],
        'vnp_OrderType'  => 'other',
        'vnp_Locale'     => 'vn',
        'vnp_ReturnUrl'  => $cfg['return_url'],
        'vnp_IpAddr'     => $safeIp,
        'vnp_CreateDate' => $vnpCreateDate,
        'vnp_ExpireDate' => $vnpExpireDate,
    ];

    $paymentUrl = $cfg['vnp_url'] . '?' . buildVnpaySignedQuery($vnpParams, $cfg['hash_secret']);
    boGrantSessionBookingReceipt($bookingId);

    return [
        'ok'          => true,
        'payment_url' => $paymentUrl,
        'txn_ref'     => $txnRef,
        'amount'      => $amount,
        'pay_type'    => $payType,
    ];
}

/**
 * Xử lý VNPay IPN (Server-to-Server). Đây là nguồn DUY NHẤT được phép ghi nhận thanh toán thành công.
 */
function processVnpayIpn(PDO $db, array $inputParams, ?array $config = null): array
{
    $cfg = $config ?? getVnpayConfig();
    if ($cfg['tmn_code'] === '' || $cfg['hash_secret'] === '') {
        return ['RspCode' => '99', 'Message' => 'VNPay not configured'];
    }

    if (!verifyVnpaySignature($inputParams, $cfg['hash_secret'])) {
        return ['RspCode' => '97', 'Message' => 'Invalid signature'];
    }

    $tmnCode = trim((string)($inputParams['vnp_TmnCode'] ?? ''));
    if ($tmnCode === '' || !hash_equals($cfg['tmn_code'], $tmnCode)) {
        return ['RspCode' => '97', 'Message' => 'Invalid TmnCode'];
    }

    $txnRef = trim((string)($inputParams['vnp_TxnRef'] ?? ''));
    if ($txnRef === '') {
        return ['RspCode' => '01', 'Message' => 'Order not found'];
    }

    if (is_file(__DIR__ . '/booking-hold-functions.php')) {
        require_once __DIR__ . '/booking-hold-functions.php';
    }

    // [BC172] Pre-read không khóa để lấy Ma_Dat_Phong -> giữ advisory lock per-booking
    // và khóa InnoDB theo thứ tự nhất quán DATPHONG -> THANHTOAN (loại bỏ nguy cơ AB-BA deadlock).
    $stPre = $db->prepare('SELECT Ma_Dat_Phong, Cong_Thanh_Toan FROM THANHTOAN WHERE Ma_Giao_Dich = :ref LIMIT 1');
    $stPre->execute([':ref' => $txnRef]);
    $preTx = $stPre->fetch(PDO::FETCH_ASSOC);
    if (!$preTx || ($preTx['Cong_Thanh_Toan'] ?? '') !== 'vnpay') {
        return ['RspCode' => '01', 'Message' => 'Order not found'];
    }
    $bookingId = (int)$preTx['Ma_Dat_Phong'];
    if ($bookingId <= 0) {
        return ['RspCode' => '01', 'Message' => 'Order not found'];
    }

    $reconcileLock = boReconcileLockState($db, $bookingId, 'enter', false, 5);
    if (empty($reconcileLock['ok'])) {
        return ['RspCode' => '99', 'Message' => 'Booking reconciliation lock busy'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // Canonical lock order: DATPHONG -> THANHTOAN
        $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $stDp->execute([':id' => $bookingId]);
        $dp = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['RspCode' => '01', 'Message' => 'Order not found'];
        }

        $stTx = $db->prepare('SELECT * FROM THANHTOAN WHERE Ma_Giao_Dich = :ref AND Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $stTx->execute([':ref' => $txnRef, ':id' => $bookingId]);
        $tx = $stTx->fetch(PDO::FETCH_ASSOC);
        if (!$tx || ($tx['Cong_Thanh_Toan'] ?? '') !== 'vnpay') {
            if ($startedTx) $db->rollBack();
            return ['RspCode' => '01', 'Message' => 'Order not found'];
        }

        $expectedVnpAmount = (int)round((float)$tx['So_Tien'] * 100);
        $receivedAmountRaw = $inputParams['vnp_Amount'] ?? '';
        if (!ctype_digit((string)$receivedAmountRaw) || (int)$receivedAmountRaw !== $expectedVnpAmount) {
            if ($startedTx) $db->rollBack();
            return ['RspCode' => '04', 'Message' => 'Invalid amount'];
        }

        $respCode     = (string)($inputParams['vnp_ResponseCode'] ?? '');
        $txStatusCode = (string)($inputParams['vnp_TransactionStatus'] ?? $respCode);
        $vnpTransNo   = trim((string)($inputParams['vnp_TransactionNo'] ?? ''));
        $vnpPayDate   = trim((string)($inputParams['vnp_PayDate'] ?? ''));
        $vnpPayDateDb = preg_match('/^\d{14}$/', $vnpPayDate) ? $vnpPayDate : '';
        $vnpTransNoDb = $vnpTransNo !== '' ? mb_substr($vnpTransNo, 0, 64, 'UTF-8') : '';
        $vnpBankCode  = trim((string)($inputParams['vnp_BankCode'] ?? ''));

        if (is_file(__DIR__ . '/booking-hold-functions.php')) {
            require_once __DIR__ . '/booking-hold-functions.php';
        }

        $isLateAfterHoldRelease = ($respCode === '00' && $txStatusCode === '00')
            && function_exists('boIsBookingHoldExpiredOrReleasedForLateCallback')
            && boIsBookingHoldExpiredOrReleasedForLateCallback($dp, $tx);

        $isLateAfterAutoExpire = (($tx['Trang_Thai'] ?? '') === 'that_bai')
            && $respCode === '00' && $txStatusCode === '00'
            && (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy')
            && (int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1
            && (
                strpos((string)($tx['Noi_Dung'] ?? ''), 'Auto-expired') !== false
                || $isLateAfterHoldRelease
            );

        if (($tx['Trang_Thai'] ?? '') !== 'cho_thanh_toan' && !$isLateAfterAutoExpire) {
            if ($startedTx) $db->rollBack();
            return ['RspCode' => '02', 'Message' => 'Order already confirmed'];
        }

        // [BC165 Section 8 Criterion 9] Paid callback arriving after hold expiry/release:
        // preserve da_huy & PHONG_TON (NEVER silently overwrite), record verified payment proof + DB & JSONL reconciliation alerts.
        if ($isLateAfterHoldRelease && function_exists('boGuardLateVnpayCallbackAfterHoldRelease')) {
            $guardOpts = [];
            if (array_key_exists('suppress_file_log', $cfg) && !empty($cfg['suppress_file_log'])) {
                $guardOpts['write_file_log'] = false;
            }
            $guardRes = boGuardLateVnpayCallbackAfterHoldRelease($db, $bookingId, $tx, $dp, $inputParams, $guardOpts);
            if (function_exists('syncBookingCommissionSnapshot')) {
                syncBookingCommissionSnapshot($db, $bookingId);
            }
            if ($startedTx) {
                $db->commit();
            }
            return [
                'RspCode'                  => (string)($guardRes['rsp_code'] ?? '00'),
                'Message'                  => 'Confirm Success (Late callback logged for reconciliation)',
                'booking_id'               => $bookingId,
                'booking_code'             => (string)($dp['Ma_Don_Dat_Phong'] ?? ''),
                'hotel_id'                 => (int)($dp['Ma_Khach_San'] ?? 0),
                'user_id'                  => (int)($dp['Ma_Nguoi_Dung'] ?? 0),
                'amount'                   => (float)($tx['So_Tien'] ?? 0),
                'txn_ref'                  => $txnRef,
                'late_callback_guarded'    => !empty($guardRes['guarded']),
                'silent_overwrite_blocked' => !empty($guardRes['silent_overwrite_blocked']),
                'reconciliation_required'  => !empty($guardRes['reconciliation_required']),
            ];
        }

        if ($respCode === '00' && $txStatusCode === '00') {
            $noteAppend = sprintf(
                $isLateAfterAutoExpire ? ' | Late VNPay IPN after hold-expired (TransNo: %s, Bank: %s)' : ' | VNPay OK (TransNo: %s, Bank: %s)',
                $vnpTransNo !== '' ? $vnpTransNo : 'N/A',
                $vnpBankCode !== '' ? $vnpBankCode : 'N/A'
            );
            $updTx = $db->prepare("
                UPDATE THANHTOAN
                SET Trang_Thai         = 'thanh_cong',
                    Noi_Dung           = CONCAT(COALESCE(Noi_Dung, ''), :note),
                    Vnp_Transaction_No = COALESCE(NULLIF(:vnp_tno, ''), Vnp_Transaction_No),
                    Vnp_Pay_Date       = COALESCE(NULLIF(:vnp_pdt, ''), Vnp_Pay_Date),
                    Ngay_Thanh_Toan    = NOW()
                WHERE Ma_Thanh_Toan = :tx_id AND Trang_Thai IN ('cho_thanh_toan', 'that_bai')
            ");
            $updTx->execute([
                ':note'    => $noteAppend,
                ':vnp_tno' => $vnpTransNoDb,
                ':vnp_pdt' => $vnpPayDateDb,
                ':tx_id'   => (int)$tx['Ma_Thanh_Toan'],
            ]);
            if ($updTx->rowCount() !== 1) {
                if ($startedTx) $db->rollBack();
                return ['RspCode' => '02', 'Message' => 'Order already confirmed'];
            }

            $refundSummary = getRefundObligationSummary($db, $bookingId);
            $totalPaid     = getNetPaidAmount($db, $bookingId);
            $tongTien      = round((float)$dp['Tong_Tien'], 2);
            $nghiaVu       = round(max(0.0, $tongTien - $refundSummary['giam_nghia_vu']), 2);

            $oldBookingStatus  = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
            $existingHotelConf = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));

            if ($totalPaid + 0.01 >= $nghiaVu) {
                $newPayStatus     = 'da_thanh_toan';
                $newBookingStatus = ($oldBookingStatus === 'cho_xac_nhan')
                    ? 'da_xac_nhan'
                    : $oldBookingStatus;
                // [BC173 WR-BOOK-015] Nếu đơn đã hoàn tất trả phòng và vừa thanh toán đủ 100%, tích điểm thưởng idempotent
            if ($newPayStatus === 'da_thanh_toan' && $newBookingStatus === 'da_tra_phong') {
                if (!function_exists('boAwardLoyaltyPointsForCompletedBooking') && is_file(__DIR__ . '/loyalty-functions.php')) {
                    require_once __DIR__ . '/loyalty-functions.php';
                }
                if (function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
                    try {
                        boAwardLoyaltyPointsForCompletedBooking($db, $bookingId, null);
                    } catch (Throwable $loyErr) {
                        error_log('[vnpay-ipn][loyalty-award] ' . $loyErr->getMessage());
                    }
                }
            }
        } else {
                $newPayStatus     = 'dat_coc';
                $newBookingStatus = $oldBookingStatus;
            }

            // [BC160 BUG-FIN-01 / BUG-BK-04] Nạp sẵn inventory & booking-ops helpers cho cả nhánh IPN muộn và nhánh tự động xác nhận đủ 100%
            if ($isLateAfterAutoExpire || ($oldBookingStatus === 'cho_xac_nhan' && $newBookingStatus === 'da_xac_nhan')) {
                require_once __DIR__ . '/inventory-functions.php';
                require_once __DIR__ . '/booking-ops-functions.php';
            }

            $buildAutoConfCode = static function () use ($bookingId, $vnpTransNo, $dp): string {
                $suffix = ($vnpTransNo !== '' && ctype_digit($vnpTransNo)) ? $vnpTransNo : date('YmdHis');
                $code   = 'VNP-AUTO-' . $bookingId . '-' . $suffix;
                if (strcasecmp($code, (string)($dp['Ma_Don_Dat_Phong'] ?? '')) === 0) {
                    $code .= '-CF';
                }
                return mb_substr($code, 0, 80, 'UTF-8');
            };

            $autoConfCode       = null;
            $extraReleaseReason = null;
            if ($isLateAfterAutoExpire) {
                // [BC173 WR-BOOK-002] Kiểm tra lại tồn kho cho TẤT CẢ các dòng DATPHONG_PHONG theo thứ tự Ma_Loai_Phong ASC,
                // khóa PHONG_TON sorted FOR UPDATE và chỉ trừ kho khi MỌI loại phòng đều đủ (chống trừ tồn một phần!).
                $stRoom = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
                $stRoom->execute([':id' => $bookingId]);
                $allLateRooms = $stRoom->fetchAll(PDO::FETCH_ASSOC);
                $reacquired = false;
                if (!empty($allLateRooms) && function_exists('checkRoomAvailability') && function_exists('decreaseInventory')) {
                    if (function_exists('boOpsLockPhongTonSorted') && !empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
                        boOpsLockPhongTonSorted(
                            $db,
                            array_map(static fn(array $x): int => (int)$x['Ma_Loai_Phong'], $allLateRooms),
                            (string)$dp['Ngay_Nhan_Phong'],
                            (string)$dp['Ngay_Tra_Phong']
                        );
                    }
                    $allAvail = true;
                    foreach ($allLateRooms as $rm) {
                        $rid  = (int)$rm['Ma_Loai_Phong'];
                        $rqty = max(1, (int)$rm['So_Luong_Phong']);
                        $avail = checkRoomAvailability($db, $rid, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $rqty, true, $bookingId);
                        if (empty($avail['available'])) {
                            $allAvail = false;
                            break;
                        }
                    }
                    if ($allAvail) {
                        $db->exec('SAVEPOINT bo_late_reacq_sp');
                        $allDeducted = true;
                        foreach ($allLateRooms as $rm) {
                            $rid  = (int)$rm['Ma_Loai_Phong'];
                            $rqty = max(1, (int)$rm['So_Luong_Phong']);
                            if (!decreaseInventory($db, $rid, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $rqty, $bookingId)) {
                                $allDeducted = false;
                                break;
                            }
                        }
                        if ($allDeducted) {
                            $reacquired = true;
                            $newBookingStatus = ($newPayStatus === 'da_thanh_toan') ? 'da_xac_nhan' : 'cho_xac_nhan';
                            if ($newBookingStatus === 'da_xac_nhan') {
                                if (function_exists('confirmHeldInventory')) {
                                    foreach ($allLateRooms as $rm) {
                                        confirmHeldInventory($db, (int)$rm['Ma_Loai_Phong'], (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], max(1, (int)$rm['So_Luong_Phong']));
                                    }
                                }
                                if ($existingHotelConf === '') {
                                    $autoConfCode = $buildAutoConfCode();
                                }
                            }
                            if (function_exists('logRoomHoldAudit')) {
                                foreach ($allLateRooms as $rm) {
                                    logRoomHoldAudit($db, $bookingId, (int)$dp['Ma_Khach_San'], (int)$rm['Ma_Loai_Phong'], max(1, (int)$rm['So_Luong_Phong']), 'hold_created', $dp['Thoi_Han_Giu_Cho'] ?? null, 'da_huy', $newBookingStatus, null, 'vnpay_ipn', 'IPN đến muộn nhưng còn phòng: đã giữ lại tồn kho và khôi phục đơn.' . ($autoConfCode !== null ? (' (Mã XN: ' . $autoConfCode . ')') : ''));
                                }
                            }
                            $db->exec('RELEASE SAVEPOINT bo_late_reacq_sp');
                        } else {
                            $db->exec('ROLLBACK TO SAVEPOINT bo_late_reacq_sp');
                            $db->exec('RELEASE SAVEPOINT bo_late_reacq_sp');
                        }
                    }
                }
                if (!$reacquired) {
                    $newBookingStatus = 'da_huy';
                    $extraReleaseReason = trim((string)($dp['Ly_Do_Giai_Phong'] ?? '') . ' | [NGOAI_LE_THANH_TOAN_MUON] Đã thu tiền VNPAY sau khi hết hạn và hết phòng - Chờ Operator/Admin đối soát.');
                    if (function_exists('logRoomHoldAudit')) {
                        foreach ($allLateRooms as $rm) {
                            logRoomHoldAudit($db, $bookingId, (int)$dp['Ma_Khach_San'], (int)$rm['Ma_Loai_Phong'], max(1, (int)$rm['So_Luong_Phong']), 'hold_release_blocked', $dp['Thoi_Han_Giu_Cho'] ?? null, 'da_huy', 'da_huy', null, 'vnpay_ipn', 'IPN đến muộn nhưng hết phòng: giữ bằng chứng thanh toán, chuyển ngoại lệ đối soát.');
                        }
                    }
                }

                $updDp = $db->prepare("
                    UPDATE DATPHONG
                    SET Trang_Thai_Thanh_Toan      = :pay_st,
                        Trang_Thai_Dat_Phong       = :dp_st,
                        Da_Giai_Phong_Giu_Cho      = :rel_flag,
                        Ly_Do_Giai_Phong           = COALESCE(:rel_reason, Ly_Do_Giai_Phong),
                        Ma_Xac_Nhan_Khach_San      = COALESCE(NULLIF(TRIM(Ma_Xac_Nhan_Khach_San), ''), :macks1),
                        Ngay_Xac_Nhan_Khach_San    = CASE WHEN :macks2 IS NOT NULL AND Ngay_Xac_Nhan_Khach_San IS NULL THEN NOW() ELSE Ngay_Xac_Nhan_Khach_San END,
                        Ghi_Chu_Xac_Nhan_Khach_San = CASE WHEN :macks3 IS NOT NULL AND (Ghi_Chu_Xac_Nhan_Khach_San IS NULL OR Ghi_Chu_Xac_Nhan_Khach_San = '') THEN 'Tự động xác nhận sau thanh toán đủ 100% qua VNPay IPN' ELSE Ghi_Chu_Xac_Nhan_Khach_San END,
                        Ngay_Cap_Nhat              = NOW()
                    WHERE Ma_Dat_Phong = :id
                ");
                $updDp->execute([
                    ':pay_st'     => $newPayStatus,
                    ':dp_st'      => $newBookingStatus,
                    ':rel_flag'   => $reacquired ? 0 : 1,
                    ':rel_reason' => $extraReleaseReason,
                    ':macks1'     => $autoConfCode,
                    ':macks2'     => $autoConfCode,
                    ':macks3'     => $autoConfCode,
                    ':id'         => $bookingId,
                ]);
                // [BC173 WR-BOOK-015] Nếu đơn đã hoàn tất trả phòng và vừa thanh toán đủ 100%, tích điểm thưởng idempotent
            if ($newPayStatus === 'da_thanh_toan' && $newBookingStatus === 'da_tra_phong') {
                if (!function_exists('boAwardLoyaltyPointsForCompletedBooking') && is_file(__DIR__ . '/loyalty-functions.php')) {
                    require_once __DIR__ . '/loyalty-functions.php';
                }
                if (function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
                    try {
                        boAwardLoyaltyPointsForCompletedBooking($db, $bookingId, null);
                    } catch (Throwable $loyErr) {
                        error_log('[vnpay-ipn][loyalty-award] ' . $loyErr->getMessage());
                    }
                }
            }
        } else {
                if ($oldBookingStatus === 'cho_xac_nhan' && $newBookingStatus === 'da_xac_nhan') {
                    if ($existingHotelConf === '') {
                        $autoConfCode = $buildAutoConfCode();
                    }
                    $stRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
                    $stRooms->execute([':id' => $bookingId]);
                    $ipnConfirmRooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);
                    if (!empty($ipnConfirmRooms) && function_exists('boOpsLockPhongTonSorted') && !empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
                        boOpsLockPhongTonSorted(
                            $db,
                            array_map(static fn(array $x): int => (int)$x['Ma_Loai_Phong'], $ipnConfirmRooms),
                            (string)$dp['Ngay_Nhan_Phong'],
                            (string)$dp['Ngay_Tra_Phong']
                        );
                    }
                    foreach ($ipnConfirmRooms as $rm) {
                        $rid  = (int)$rm['Ma_Loai_Phong'];
                        $rqty = max(1, (int)$rm['So_Luong_Phong']);
                        if (function_exists('confirmHeldInventory')) {
                            confirmHeldInventory($db, $rid, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $rqty);
                        }
                        if (function_exists('logRoomHoldAudit')) {
                            logRoomHoldAudit(
                                $db,
                                $bookingId,
                                (int)$dp['Ma_Khach_San'],
                                $rid,
                                $rqty,
                                'hold_confirmed',
                                $dp['Thoi_Han_Giu_Cho'] ?? null,
                                $oldBookingStatus,
                                'da_xac_nhan',
                                null,
                                'vnpay_ipn',
                                'Tự động xác nhận phòng sau thanh toán đủ 100% qua VNPay IPN' . ($autoConfCode !== null ? (' (Mã XN: ' . $autoConfCode . ')') : '')
                            );
                        }
                    }
                }

                $updDp = $db->prepare("
                    UPDATE DATPHONG
                    SET Trang_Thai_Thanh_Toan      = :pay_st,
                        Trang_Thai_Dat_Phong       = :dp_st,
                        Ma_Xac_Nhan_Khach_San      = COALESCE(NULLIF(TRIM(Ma_Xac_Nhan_Khach_San), ''), :macks1),
                        Ngay_Xac_Nhan_Khach_San    = CASE WHEN :macks2 IS NOT NULL AND Ngay_Xac_Nhan_Khach_San IS NULL THEN NOW() ELSE Ngay_Xac_Nhan_Khach_San END,
                        Ghi_Chu_Xac_Nhan_Khach_San = CASE WHEN :macks3 IS NOT NULL AND (Ghi_Chu_Xac_Nhan_Khach_San IS NULL OR Ghi_Chu_Xac_Nhan_Khach_San = '') THEN 'Tự động xác nhận sau thanh toán đủ 100% qua VNPay IPN' ELSE Ghi_Chu_Xac_Nhan_Khach_San END,
                        Ngay_Cap_Nhat              = NOW()
                    WHERE Ma_Dat_Phong = :id
                ");
                $updDp->execute([
                    ':pay_st' => $newPayStatus,
                    ':dp_st'  => $newBookingStatus,
                    ':macks1' => $autoConfCode,
                    ':macks2' => $autoConfCode,
                    ':macks3' => $autoConfCode,
                    ':id'     => $bookingId,
                ]);
            }
            // [BC173 WR-BOOK-015] Nếu đơn đã hoàn tất trả phòng và vừa thanh toán đủ 100%, tích điểm thưởng idempotent
            if ($newPayStatus === 'da_thanh_toan' && $newBookingStatus === 'da_tra_phong') {
                if (!function_exists('boAwardLoyaltyPointsForCompletedBooking') && is_file(__DIR__ . '/loyalty-functions.php')) {
                    require_once __DIR__ . '/loyalty-functions.php';
                }
                if (function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
                    try {
                        boAwardLoyaltyPointsForCompletedBooking($db, $bookingId, null);
                    } catch (Throwable $loyErr) {
                        error_log('[vnpay-ipn][loyalty-award] ' . $loyErr->getMessage());
                    }
                }
            }
        } else {
            $noteAppend = sprintf(' | VNPay FAIL/CANCEL (RespCode: %s, TransStatus: %s)', $respCode, $txStatusCode);
            $updTx = $db->prepare("
                UPDATE THANHTOAN
                SET Trang_Thai = 'that_bai',
                    Noi_Dung = CONCAT(COALESCE(Noi_Dung, ''), :note),
                    Ngay_Thanh_Toan = NOW()
                WHERE Ma_Thanh_Toan = :tx_id AND Trang_Thai = 'cho_thanh_toan'
            ");
            $updTx->execute([
                ':note'  => $noteAppend,
                ':tx_id' => (int)$tx['Ma_Thanh_Toan'],
            ]);
            if ($updTx->rowCount() !== 1) {
                if ($startedTx) $db->rollBack();
                return ['RspCode' => '02', 'Message' => 'Order already confirmed'];
            }

            $netPaidNow = getNetPaidAmount($db, $bookingId);
            if ($netPaidNow <= 0.01 && in_array((string)($dp['Trang_Thai_Thanh_Toan'] ?? ''), ['chua_thanh_toan', 'cho_xac_nhan_coc', 'that_bai'], true)) {
                $db->prepare("UPDATE DATPHONG SET Trang_Thai_Thanh_Toan = 'chua_thanh_toan', Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id")
                   ->execute([':id' => $bookingId]);
            }
        }

        // [BC83.3] Đồng bộ snapshot hoa hồng nền tảng HOA_HONG_DON sau khi xử lý IPN
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        if ($startedTx) {
            $db->commit();
        }
        return [
            'RspCode'        => '00',
            'Message'        => 'Confirm Success',
            'booking_id'     => $bookingId,
            'booking_code'   => (string)($dp['Ma_Don_Dat_Phong'] ?? ''),
            'hotel_id'       => (int)($dp['Ma_Khach_San'] ?? 0),
            'user_id'        => (int)($dp['Ma_Nguoi_Dung'] ?? 0),
            'amount'         => (float)($tx['So_Tien'] ?? 0),
            'pay_status'     => isset($newPayStatus) ? (string)$newPayStatus : (string)($dp['Trang_Thai_Thanh_Toan'] ?? ''),
            'booking_status' => isset($newBookingStatus) ? (string)$newBookingStatus : (string)($dp['Trang_Thai_Dat_Phong'] ?? ''),
            'txn_ref'        => $txnRef,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['RspCode' => '99', 'Message' => 'Unknown error'];
    } finally {
        boReconcileLockState($db, $bookingId, 'leave', !empty($reconcileLock['owned_here']));
    }
}

/**
 * Kiểm tra tham số Return URL từ trình duyệt để hiển thị kết quả ĐỌC TỪ CSDL.
 * TUYỆT ĐỐI KHÔNG tự cập nhật trạng thái thành công tại Return URL.
 * Nếu chữ ký HMAC-SHA512 hợp lệ và cổng VNPAY phản hồi hủy/thất bại (vnp_ResponseCode != '00'),
 * ghi nhận giao dịch lần đó là 'that_bai' để giải phóng khóa thử lại, đồng thời giữ đơn ở trạng thái 'chua_thanh_toan' (Chưa đặt cọc).
 */
function inspectVnpayReturn(PDO $db, array $inputParams, ?array $config = null): array
{
    $cfg = $config ?? getVnpayConfig();
    if ($cfg['hash_secret'] === '' || !verifyVnpaySignature($inputParams, $cfg['hash_secret'])) {
        return ['status' => 'invalid_signature', 'booking_id' => 0, 'txn_ref' => (string)($inputParams['vnp_TxnRef'] ?? ''), 'code' => '97'];
    }
    $tmnCode = trim((string)($inputParams['vnp_TmnCode'] ?? ''));
    if ($cfg['tmn_code'] !== '' && ($tmnCode === '' || !hash_equals($cfg['tmn_code'], $tmnCode))) {
        return ['status' => 'invalid_signature', 'booking_id' => 0, 'txn_ref' => (string)($inputParams['vnp_TxnRef'] ?? ''), 'code' => '97'];
    }

    $txnRef = trim((string)($inputParams['vnp_TxnRef'] ?? ''));
    $stTx = $db->prepare('SELECT * FROM THANHTOAN WHERE Ma_Giao_Dich = :ref LIMIT 1');
    $stTx->execute([':ref' => $txnRef]);
    $tx = $stTx->fetch(PDO::FETCH_ASSOC);
    if (!$tx) {
        return ['status' => 'not_found', 'booking_id' => 0, 'txn_ref' => $txnRef, 'code' => '01'];
    }

    $bookingId         = (int)$tx['Ma_Dat_Phong'];
    $expectedVnpAmount = (int)round((float)$tx['So_Tien'] * 100);
    $receivedAmountRaw = (string)($inputParams['vnp_Amount'] ?? '');
    if (!ctype_digit($receivedAmountRaw) || (int)$receivedAmountRaw !== $expectedVnpAmount) {
        return ['status' => 'amount_mismatch', 'booking_id' => $bookingId, 'txn_ref' => $txnRef, 'code' => '04'];
    }

    $respCode = (string)($inputParams['vnp_ResponseCode'] ?? '');
    $dbTxSt   = (string)($tx['Trang_Thai'] ?? 'cho_thanh_toan');

    if ($dbTxSt === 'thanh_cong') {
        $status = 'confirmed';
        // [BC173 VNP-BC173-05] Backfill siêu dữ liệu Vnp_Transaction_No & Vnp_Pay_Date nếu chữ ký Return hợp lệ và DB còn trống (KHÔNG đổi Trang_Thai)
        $retTransNo = trim((string)($inputParams['vnp_TransactionNo'] ?? ''));
        $retPayDate = trim((string)($inputParams['vnp_PayDate'] ?? ''));
        $retPayDateOk = preg_match('/^\d{14}$/', $retPayDate) ? $retPayDate : '';
        $retTransNoOk = $retTransNo !== '' ? mb_substr($retTransNo, 0, 64, 'UTF-8') : '';
        if (($retTransNoOk !== '' && empty($tx['Vnp_Transaction_No'])) || ($retPayDateOk !== '' && empty($tx['Vnp_Pay_Date']))) {
            try {
                $db->prepare("
                    UPDATE THANHTOAN
                    SET Vnp_Transaction_No = COALESCE(NULLIF(Vnp_Transaction_No, ''), NULLIF(:vnp_tno, '')),
                        Vnp_Pay_Date       = COALESCE(NULLIF(Vnp_Pay_Date, ''), NULLIF(:vnp_pdt, ''))
                    WHERE Ma_Thanh_Toan = :tx_id AND Trang_Thai = 'thanh_cong'
                ")->execute([
                    ':vnp_tno' => $retTransNoOk,
                    ':vnp_pdt' => $retPayDateOk,
                    ':tx_id'   => (int)$tx['Ma_Thanh_Toan'],
                ]);
            } catch (Throwable $metaErr) {
            }
        }
    } elseif ($respCode !== '' && $respCode !== '00') {
        if ($dbTxSt === 'cho_thanh_toan') {
            $noteRet = sprintf(' | VNPay Return %s (RespCode: %s)', $respCode === '24' ? 'CANCEL' : 'FAIL', $respCode);
            $db->prepare("
                UPDATE THANHTOAN
                SET Trang_Thai = 'that_bai',
                    Noi_Dung = CONCAT(COALESCE(Noi_Dung, ''), :note)
                WHERE Ma_Thanh_Toan = :tx_id AND Trang_Thai = 'cho_thanh_toan'
            ")->execute([':note' => $noteRet, ':tx_id' => (int)$tx['Ma_Thanh_Toan']]);
            if (getNetPaidAmount($db, $bookingId) <= 0.01) {
                $db->prepare("UPDATE DATPHONG SET Trang_Thai_Thanh_Toan = 'chua_thanh_toan', Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id AND Trang_Thai_Thanh_Toan IN ('chua_thanh_toan','cho_xac_nhan_coc','that_bai')")
                   ->execute([':id' => $bookingId]);
            }
        }
        $status = ($respCode === '24') ? 'cancelled' : 'failed';
    } elseif ($dbTxSt === 'that_bai') {
        $status = 'failed';
    } else {
        // Return URL báo 00 nhưng IPN chưa xác nhận ở CSDL -> chỉ báo chờ xác nhận IPN, không đánh dấu đã trả
        $status = 'pending_ipn';
    }

    if ($bookingId > 0) {
        boGrantSessionBookingReceipt($bookingId);
    }

    return [
        'status'     => $status,
        'booking_id' => $bookingId,
        'txn_ref'    => $txnRef,
        'code'       => $respCode,
    ];
}

/**
 * Lấy vnp_TransactionDate (YmdHis GMT+7) từ Vnp_Create_Date gốc bất biến.
 * Giao dịch cũ thiếu Vnp_Create_Date chỉ fallback khi xác minh được timestamp tạo pay trong Ma_Giao_Dich;
 * nếu không xác minh được thì trả null để chặn gửi và yêu cầu đối soát.
 */
function resolveVnpayOriginalCreateDate(array $tx): ?string
{
    $stored = trim((string)($tx['Vnp_Create_Date'] ?? ''));
    if ($stored !== '' && preg_match('/^\d{14}$/', $stored)) {
        return $stored;
    }
    $txnRef = trim((string)($tx['Ma_Giao_Dich'] ?? ''));
    if ($txnRef !== '' && preg_match('/^VNP\d+_(\d{14})_[A-F0-9]+$/i', $txnRef, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * [BC95.3.2] Tra cứu trạng thái giao dịch thật qua API QueryDR chính thức của VNPAY 2.1.0.
 * Chỉ đồng bộ THANHTOAN/DATPHONG khi máy chủ VNPAY trả về vnp_ResponseCode=00 & vnp_TransactionStatus=00
 * kèm chữ ký/tham số hợp lệ. Không tự suy ra thành công.
 */
function queryVnpayTransactionDr(PDO $db, int $bookingId, string $txnRef = '', string $clientIp = '127.0.0.1', ?array $config = null, ?callable $httpTransport = null): array
{
    $cfg = $config ?? getVnpayConfig();
    if ($cfg['tmn_code'] === '' || $cfg['hash_secret'] === '') {
        return ['ok' => false, 'reason' => 'not_configured', 'message' => 'VNPay Sandbox chưa được cấu hình.'];
    }
    if ($httpTransport === null && !function_exists('curl_init')) {
        return ['ok' => false, 'reason' => 'curl_missing', 'message' => 'Máy chủ PHP chưa bật cURL để gọi QueryDR VNPAY.'];
    }

    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking', 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }

    $reconcileLock = boReconcileLockState($db, $bookingId, 'enter', false, 3);
    if (empty($reconcileLock['ok'])) {
        return [
            'ok'      => false,
            'reason'  => 'reconcile_lock_busy',
            'txn_ref' => $txnRef,
            'message' => 'Đơn đặt phòng đang được đối soát thanh toán đồng thời. Vui lòng thử lại sau vài giây.',
        ];
    }

    try {
    if ($txnRef !== '') {
        $stTx = $db->prepare("SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :bid AND Ma_Giao_Dich = :ref AND Cong_Thanh_Toan = 'vnpay' LIMIT 1");
        $stTx->execute([':bid' => $bookingId, ':ref' => $txnRef]);
    } else {
        $stTx = $db->prepare("SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :bid AND Cong_Thanh_Toan = 'vnpay' ORDER BY Ma_Thanh_Toan DESC LIMIT 1");
        $stTx->execute([':bid' => $bookingId]);
    }
    $tx = $stTx->fetch(PDO::FETCH_ASSOC);
    if (!$tx) {
        return ['ok' => false, 'reason' => 'tx_not_found', 'message' => 'Không tìm thấy giao dịch VNPAY của đơn này.'];
    }
    $txnRef = (string)$tx['Ma_Giao_Dich'];
    if (($tx['Trang_Thai'] ?? '') === 'thanh_cong') {
        return ['ok' => true, 'status' => 'already_confirmed', 'txn_ref' => $txnRef, 'message' => 'Giao dịch đã được xác nhận thành công trước đó.'];
    }

    $queryUrl = (strpos(strtolower((string)$cfg['vnp_url']), 'sandbox.vnpayment.vn') !== false)
        ? 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'
        : 'https://pay.vnpay.vn/merchant_webapi/api/transaction';

    $transDate = resolveVnpayOriginalCreateDate($tx);
    if ($transDate === null) {
        return [
            'ok'      => false,
            'reason'  => 'missing_vnp_create_date',
            'txn_ref' => $txnRef,
            'message' => 'Thiếu Vnp_Create_Date gốc và không xác minh được thời điểm tạo pay — chặn gửi QueryDR, yêu cầu đối soát.',
        ];
    }

    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $now = new DateTime('now', $tz);

    $requestId  = 'QDR' . $now->format('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
    $version    = '2.1.0';
    $command    = 'querydr';
    $tmnCode    = (string)$cfg['tmn_code'];
    $createDate = $now->format('YmdHis');
    $ipAddr     = boNormalizeVnpayIpv4($clientIp);
    $orderInfo  = trim((string)preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ]+/', ' ', 'Tra cuu giao dich ' . $txnRef) ?? ''));

    $hashData   = implode('|', [$requestId, $version, $command, $tmnCode, $txnRef, $transDate, $createDate, $ipAddr, $orderInfo]);
    $secureHash = hash_hmac('sha512', $hashData, (string)$cfg['hash_secret']);

    $payload = json_encode([
        'vnp_RequestId'       => $requestId,
        'vnp_Version'         => $version,
        'vnp_Command'         => $command,
        'vnp_TmnCode'         => $tmnCode,
        'vnp_TxnRef'          => $txnRef,
        'vnp_OrderInfo'       => $orderInfo,
        'vnp_TransactionDate' => $transDate,
        'vnp_CreateDate'      => $createDate,
        'vnp_IpAddr'          => $ipAddr,
        'vnp_SecureHash'      => $secureHash,
    ], JSON_UNESCAPED_UNICODE);

    $rawResp  = false;
    $curlErr  = '';
    $httpCode = 0;

    if ($httpTransport !== null) {
        $trRes    = $httpTransport($queryUrl, $payload);
        $rawResp  = $trRes['raw'] ?? false;
        $curlErr  = (string)($trRes['error'] ?? '');
        $httpCode = (int)($trRes['http_code'] ?? 0);
    } else {
        $caBundle = boResolveVnpayCaBundlePath($cfg);
        $maxAttempts = 2;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($queryUrl);
            $curlOpts = [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: BookingOne-VNPAY-Client/2.1.0'],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => true,
            ];
            if ($caBundle !== null) {
                $curlOpts[CURLOPT_CAINFO] = $caBundle;
            }
            curl_setopt_array($ch, $curlOpts);
            $rawResp  = curl_exec($ch);
            $curlErr  = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $isTransient = ($rawResp === false || $httpCode === 0 || $httpCode >= 500);
            if (!$isTransient || $attempt >= $maxAttempts) {
                break;
            }
            usleep(300000);
        }
    }

    if ($rawResp === false || $httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'reason' => 'querydr_http_error', 'http_code' => $httpCode, 'message' => 'Không kết nối được QueryDR VNPAY: ' . ($curlErr ?: ('HTTP ' . $httpCode))];
    }

    $data = json_decode((string)$rawResp, true);
    if (!is_array($data)) {
        return ['ok' => false, 'reason' => 'querydr_invalid_json', 'message' => 'Phản hồi QueryDR không hợp lệ.'];
    }

    $respCode   = (string)($data['vnp_ResponseCode'] ?? '');
    $txStatus   = (string)($data['vnp_TransactionStatus'] ?? '');
    $vnpMsg     = (string)($data['vnp_Message'] ?? '');
    $vnpTransNo = (string)($data['vnp_TransactionNo'] ?? '');
    $vnpAmt     = (string)($data['vnp_Amount'] ?? '');

    if ($respCode !== '00') {
        return [
            'ok'            => false,
            'reason'        => 'querydr_not_found_or_error',
            'vnp_resp_code' => $respCode,
            'vnp_tx_status' => $txStatus,
            'txn_ref'       => $txnRef,
            'message'       => 'VNPAY QueryDR trả mã ' . $respCode . ($vnpMsg !== '' ? (' (' . $vnpMsg . ')') : '') . ' — giao dịch chưa hoàn tất trên VNPAY.',
        ];
    }

    // [BC172 VNP-P0-03] FAIL-CLOSED HMAC: Khi vnp_ResponseCode === '00', BẮT BUỘC phải có vnp_SecureHash khác rỗng và khớp HMAC-SHA512.
    $respSecureHash = trim((string)($data['vnp_SecureHash'] ?? ''));
    if ($respSecureHash === '') {
        return [
            'ok'            => false,
            'reason'        => 'querydr_missing_signature',
            'vnp_resp_code' => $respCode,
            'txn_ref'       => $txnRef,
            'message'       => 'Phản hồi QueryDR (mã 00) thiếu chữ ký bảo mật vnp_SecureHash — từ chối xác nhận giao dịch.',
        ];
    }
    $respSignFields = [
        (string)($data['vnp_ResponseId'] ?? ''),
        (string)($data['vnp_Command'] ?? ''),
        $respCode,
        $vnpMsg,
        (string)($data['vnp_TmnCode'] ?? ''),
        (string)($data['vnp_TxnRef'] ?? ''),
        $vnpAmt,
        (string)($data['vnp_BankCode'] ?? ''),
        (string)($data['vnp_PayDate'] ?? ''),
        $vnpTransNo,
        (string)($data['vnp_TransactionType'] ?? ''),
        $txStatus,
        (string)($data['vnp_OrderInfo'] ?? ''),
        (string)($data['vnp_PromotionCode'] ?? ''),
        (string)($data['vnp_PromotionAmount'] ?? ''),
    ];
    $expectedRespHash = hash_hmac('sha512', implode('|', $respSignFields), (string)$cfg['hash_secret']);
    if (!hash_equals(strtolower($expectedRespHash), strtolower($respSecureHash))) {
        return ['ok' => false, 'reason' => 'querydr_invalid_signature', 'txn_ref' => $txnRef, 'message' => 'Chữ ký phản hồi QueryDR không hợp lệ.'];
    }
    $respTmn = trim((string)($data['vnp_TmnCode'] ?? ''));
    if ($respTmn !== '' && !hash_equals($tmnCode, $respTmn)) {
        return ['ok' => false, 'reason' => 'querydr_invalid_tmn', 'txn_ref' => $txnRef, 'message' => 'Mã TmnCode phản hồi QueryDR không khớp.'];
    }
    $respTxnRef = trim((string)($data['vnp_TxnRef'] ?? ''));
    if ($respTxnRef !== '' && !hash_equals($txnRef, $respTxnRef)) {
        return ['ok' => false, 'reason' => 'querydr_txn_mismatch', 'txn_ref' => $txnRef, 'message' => 'Mã giao dịch phản hồi QueryDR không khớp.'];
    }

    $expectedVnpAmount = (int)round((float)$tx['So_Tien'] * 100);
    if ($vnpAmt === '' || !ctype_digit($vnpAmt) || (int)$vnpAmt !== $expectedVnpAmount) {
        return ['ok' => false, 'reason' => 'querydr_amount_mismatch', 'message' => 'Số tiền QueryDR không khớp giao dịch.'];
    }

    if ($txStatus === '00') {
        // Tạo gói tham số nội bộ để dùng lại đúng transaction-safe processVnpayIpn()
        $ipnLike = [
            'vnp_TmnCode'           => $tmnCode,
            'vnp_TxnRef'            => $txnRef,
            'vnp_Amount'            => $vnpAmt,
            'vnp_ResponseCode'      => '00',
            'vnp_TransactionStatus' => '00',
            'vnp_TransactionNo'     => $vnpTransNo,
            'vnp_PayDate'           => (string)($data['vnp_PayDate'] ?? ''),
            'vnp_BankCode'          => (string)($data['vnp_BankCode'] ?? ''),
        ];
        $ipnLike['vnp_SecureHash'] = signVnpayParams($ipnLike, (string)$cfg['hash_secret']);
        $sync = processVnpayIpn($db, $ipnLike, $cfg);
        if (!empty($sync['late_callback_guarded']) || !empty($sync['reconciliation_required'])) {
            return [
                'ok'                      => true,
                'status'                  => 'late_reconciliation_required',
                'late_callback_guarded'   => true,
                'reconciliation_required' => true,
                'reconcile_source'        => 'vnpay_querydr_api',
                'vnp_resp_code'           => $respCode,
                'vnp_tx_status'           => $txStatus,
                'vnp_trans_no'            => $vnpTransNo,
                'txn_ref'                 => $txnRef,
                'message'                 => 'VNPAY QueryDR xác nhận giao dịch thành công nhưng đơn đã quá hạn/hủy — đã ghi nhận cảnh báo đối soát & hoàn tiền (Criterion 9), không hồi sinh đơn.',
            ];
        }
        $isConfirmed = (($sync['RspCode'] ?? '') === '00' || ($sync['RspCode'] ?? '') === '02');
        return [
            'ok'               => $isConfirmed,
            'status'           => $isConfirmed ? 'confirmed' : 'sync_failed',
            'reconcile_source' => 'vnpay_querydr_api',
            'vnp_resp_code'    => $respCode,
            'vnp_tx_status'    => $txStatus,
            'vnp_trans_no'     => $vnpTransNo,
            'txn_ref'          => $txnRef,
            'message'          => $isConfirmed
                ? ('VNPAY QueryDR xác nhận giao dịch thành công (TransNo: ' . ($vnpTransNo ?: 'N/A') . ').')
                : ('VNPAY QueryDR trả 00 nhưng đồng bộ nội bộ trả mã ' . (string)($sync['RspCode'] ?? '99') . '.'),
        ];
    }

    return [
        'ok'            => false,
        'status'        => 'pending_or_incomplete',
        'vnp_resp_code' => $respCode,
        'vnp_tx_status' => $txStatus,
        'txn_ref'       => $txnRef,
        'message'       => 'Giao dịch trên VNPAY chưa thành công (TransactionStatus=' . $txStatus . ').',
    ];
    } finally {
        boReconcileLockState($db, $bookingId, 'leave', !empty($reconcileLock['owned_here']));
    }
}

/**
 * [BC95.4] Gửi yêu cầu hoàn tiền qua VNPAY Refund API 2.1.0 (vnp_Command=refund).
 * - Xác minh giao dịch gốc đã thanh toán thành công (THANHTOAN), chống hoàn vượt & chống gửi trùng.
 * - Ký và xác thực HMAC-SHA512 đúng đặc tả VNPAY Refund API 2.1.0.
 * - Chỉ cập nhật da_hoan_tien + vnpay_da_xac_nhan khi máy chủ VNPAY trả vnp_ResponseCode=00 hợp lệ.
 */
function refundVnpayTransaction(PDO $db, int $refundId, int $actorId, string $actorRole, string $clientIp = '127.0.0.1', ?array $config = null, ?callable $httpTransport = null): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['ok' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền gửi yêu cầu hoàn tiền qua VNPAY API.'];
    }
    $cfg = $config ?? getVnpayConfig();
    $isSandboxUrl = strpos(strtolower((string)($cfg['vnp_url'] ?? '')), 'sandbox.vnpayment.vn') !== false;
    if (!$isSandboxUrl && empty($cfg['allow_production'])) {
        return ['ok' => false, 'http_status' => 403, 'reason' => 'production_blocked', 'message' => 'Chốt chặn an toàn: VNPAY_ALLOW_PRODUCTION=0 — chỉ cho phép gọi VNPAY Sandbox Refund API.'];
    }
    if ($cfg['tmn_code'] === '' || $cfg['hash_secret'] === '') {
        return ['ok' => false, 'http_status' => 400, 'reason' => 'not_configured', 'message' => 'VNPay Sandbox chưa được cấu hình.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'http_status' => 500, 'reason' => 'curl_missing', 'message' => 'Máy chủ PHP chưa bật cURL.'];
    }

    $stPre = $db->prepare('SELECT Ma_Hoan_Tien, Ma_Dat_Phong FROM HOANTIEN WHERE Ma_Hoan_Tien = :id LIMIT 1');
    $stPre->execute([':id' => $refundId]);
    $preRf = $stPre->fetch(PDO::FETCH_ASSOC);
    if (!$preRf) {
        return ['ok' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
    }
    $bookingId = (int)$preRf['Ma_Dat_Phong'];

    $stPreTx = $db->prepare("
        SELECT Ma_Thanh_Toan FROM THANHTOAN
        WHERE Ma_Dat_Phong = :bid AND Cong_Thanh_Toan = 'vnpay' AND Trang_Thai = 'thanh_cong'
        ORDER BY Ma_Thanh_Toan DESC LIMIT 1
    ");
    $stPreTx->execute([':bid' => $bookingId]);
    $origTxId = (int)$stPreTx->fetchColumn();
    if ($origTxId <= 0) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Không tìm thấy giao dịch VNPAY gốc đã thanh toán thành công cho đơn này.'];
    }

    // Khóa đồng thời theo Ma_Thanh_Toan gốc để chặn 2 Admin gửi nhiều refundId cùng lúc trên 1 giao dịch
    $lockName = 'vnpay_refund_tx_' . $origTxId;
    $stLock = $db->prepare('SELECT GET_LOCK(:lname, 0)');
    $stLock->execute([':lname' => $lockName]);
    if ((int)$stLock->fetchColumn() !== 1) {
        return ['ok' => false, 'http_status' => 409, 'reason' => 'refund_in_progress', 'message' => 'Giao dịch thanh toán gốc #' . $origTxId . ' đang có yêu cầu hoàn tiền khác được xử lý đồng thời. Vui lòng đợi kiểm tra kết quả.'];
    }

    try {
    // Đọc lại dữ liệu mới nhất sau khi đã giữ khóa
    $stRf = $db->prepare('SELECT * FROM HOANTIEN WHERE Ma_Hoan_Tien = :id LIMIT 1');
    $stRf->execute([':id' => $refundId]);
    $rf = $stRf->fetch(PDO::FETCH_ASSOC);
    if (!$rf) {
        return ['ok' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
    }
    if (($rf['Trang_Thai'] ?? '') === 'da_hoan_tien') {
        return ['ok' => false, 'http_status' => 409, 'message' => 'Yêu cầu hoàn tiền này đã hoàn tất trước đó (chống hoàn trùng).'];
    }
    if (!in_array((string)($rf['Trang_Thai'] ?? ''), ['cho_xu_ly', 'da_chap_thuan'], true)) {
        return ['ok' => false, 'http_status' => 409, 'message' => 'Yêu cầu hoàn tiền không ở trạng thái hợp lệ để gửi VNPAY API.'];
    }
    if (trim((string)($rf['Vnp_Request_Id'] ?? '')) !== '' || trim((string)($rf['Ma_Tham_Chieu_Hoan_Tien'] ?? '')) !== '') {
        $existingRef = trim((string)($rf['Ma_Tham_Chieu_Hoan_Tien'] ?? '')) ?: trim((string)$rf['Vnp_Request_Id']);
        return ['ok' => false, 'http_status' => 409, 'reason' => 'duplicate_refund_request', 'message' => 'Yêu cầu này đã có mã tham chiếu/RequestId (' . $existingRef . ') — chống gửi trùng.'];
    }

    $stTx = $db->prepare("
        SELECT * FROM THANHTOAN
        WHERE Ma_Thanh_Toan = :tx_id AND Ma_Dat_Phong = :bid AND Cong_Thanh_Toan = 'vnpay' AND Trang_Thai = 'thanh_cong'
        LIMIT 1
    ");
    $stTx->execute([':tx_id' => $origTxId, ':bid' => $bookingId]);
    $origTx = $stTx->fetch(PDO::FETCH_ASSOC);
    if (!$origTx) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Không tìm thấy giao dịch VNPAY gốc đã thanh toán thành công cho đơn này.'];
    }

    $origPaid = round((float)$origTx['So_Tien'], 2);
    $stSumRf = $db->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN Trang_Thai = 'da_hoan_tien' THEN So_Tien_Hoan_Thuc_Te
                WHEN Ma_Hoan_Tien <> :rf_id
                     AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')
                     AND (Ma_Tham_Chieu_Hoan_Tien LIKE 'PENDING_API:%' OR Ma_Tham_Chieu_Hoan_Tien LIKE 'INIT_API:%')
                THEN So_Tien_De_Nghi
                ELSE 0
            END
        ), 0)
        FROM HOANTIEN
        WHERE Ma_Dat_Phong = :bid
    ");
    $stSumRf->execute([':rf_id' => $refundId, ':bid' => $bookingId]);
    $alreadyCommitted = round((float)$stSumRf->fetchColumn(), 2);
    $maxRefundable = round(max(0.0, $origPaid - $alreadyCommitted), 2);

    $refundAmt = round((float)$rf['So_Tien_De_Nghi'], 2);
    if ($refundAmt <= 0 || $refundAmt > $maxRefundable + 0.01) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Số tiền hoàn (' . $refundAmt . ') vượt quá số tiền còn có thể hoàn (' . $maxRefundable . ' = đã thu ' . $origPaid . ' - đã hoàn/đang chờ ' . $alreadyCommitted . ').'];
    }

    $transType = (abs($refundAmt - $origPaid) <= 0.01) ? '02' : '03';
    $txnRef    = (string)$origTx['Ma_Giao_Dich'];
    // [BC173 VNP-BC173-05] Ưu tiên cột THANHTOAN.Vnp_Transaction_No chuyên dụng, fallback regex Noi_Dung -> '0' theo chuẩn VNPAY 2.1.0
    $vnpTransNo = trim((string)($origTx['Vnp_Transaction_No'] ?? ''));
    if ($vnpTransNo === '' && preg_match('/TransNo:\s*([0-9]+)/i', (string)($origTx['Noi_Dung'] ?? ''), $m)) {
        $vnpTransNo = $m[1];
    }
    if ($vnpTransNo === '' || !ctype_digit($vnpTransNo)) {
        $vnpTransNo = '0';
    }

    $apiUrl = (strpos(strtolower((string)$cfg['vnp_url']), 'sandbox.vnpayment.vn') !== false)
        ? 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'
        : 'https://pay.vnpay.vn/merchant_webapi/api/transaction';

    $transDate = resolveVnpayOriginalCreateDate($origTx);
    if ($transDate === null) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'missing_vnp_create_date',
            'message'     => 'Thiếu Vnp_Create_Date gốc và không xác minh được thời điểm tạo pay — chặn gửi Refund API, yêu cầu đối soát.',
        ];
    }

    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $now = new DateTime('now', $tz);

    $requestId  = 'RF' . $now->format('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
    $version    = '2.1.0';
    $command    = 'refund';
    $tmnCode    = (string)$cfg['tmn_code'];
    $vnpAmount  = (string)((int)round($refundAmt * 100));
    $createBy   = 'admin_' . $actorId;
    $createDate = $now->format('YmdHis');
    $ipAddr     = boNormalizeVnpayIpv4($clientIp);
    // [BC173 VNP-BC173-05] Loại bỏ ký tự đặc biệt (#, -, _) khỏi vnp_OrderInfo theo đặc tả VNPAY Refund API 2.1.0
    $orderInfo  = trim((string)preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ]+/', ' ', 'Hoan tien don ' . $bookingId . ' ' . $txnRef) ?? ''));

    $hashData = implode('|', [
        $requestId, $version, $command, $tmnCode, $transType, $txnRef,
        $vnpAmount, $vnpTransNo, $transDate, $createBy, $createDate, $ipAddr, $orderInfo
    ]);
    $secureHash = hash_hmac('sha512', $hashData, (string)$cfg['hash_secret']);

    $payload = json_encode([
        'vnp_RequestId'       => $requestId,
        'vnp_Version'         => $version,
        'vnp_Command'         => $command,
        'vnp_TmnCode'         => $tmnCode,
        'vnp_TransactionType' => $transType,
        'vnp_TxnRef'          => $txnRef,
        'vnp_Amount'          => (int)$vnpAmount,
        'vnp_OrderInfo'       => $orderInfo,
        'vnp_TransactionNo'   => $vnpTransNo,
        'vnp_TransactionDate' => $transDate,
        'vnp_CreateBy'        => $createBy,
        'vnp_CreateDate'      => $createDate,
        'vnp_IpAddr'          => $ipAddr,
        'vnp_SecureHash'      => $secureHash,
    ], JSON_UNESCAPED_UNICODE);

    // Pre-commit Vnp_Request_Id và INIT_API:<RequestId> bền vững TRƯỚC khi gọi API
    $initRef = 'INIT_API:' . $requestId;
    $preTxStarted = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $preTxStarted = true;
        }
        $stPreCommit = $db->prepare("
            UPDATE HOANTIEN
            SET Vnp_Request_Id = :req_id,
                Ma_Tham_Chieu_Hoan_Tien = :init_ref,
                Kenh_Hoan_Tien = 'vnpay_chua_xac_nhan',
                Ma_Nguoi_Xu_Ly = :uid,
                Ly_Do_Xu_Ly = :init_note,
                Ngay_Xu_Ly = NOW()
            WHERE Ma_Hoan_Tien = :id
              AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')
              AND (Vnp_Request_Id IS NULL OR Vnp_Request_Id = '')
              AND (Ma_Tham_Chieu_Hoan_Tien IS NULL OR Ma_Tham_Chieu_Hoan_Tien = '')
        ");
        $stPreCommit->execute([
            ':req_id'    => $requestId,
            ':init_ref'  => $initRef,
            ':uid'       => $actorId,
            ':init_note' => 'Đã khởi tạo Vnp_RequestId=' . $requestId . ' trước khi gọi VNPAY Refund API.',
            ':id'        => $refundId,
        ]);
        if ($stPreCommit->rowCount() !== 1) {
            if ($preTxStarted && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'http_status' => 409, 'reason' => 'precommit_conflict', 'message' => 'Không thể khóa bản ghi hoàn tiền để cấp Vnp_RequestId (có thể đã được cấp trước đó). Không gọi VNPAY API.'];
        }
        if ($preTxStarted) {
            $db->commit();
        }
    } catch (Throwable $dbEx) {
        if ($preTxStarted && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'http_status' => 500, 'reason' => 'precommit_db_error', 'message' => 'Lỗi lưu Vnp_RequestId vào DB trước khi gọi API — đã hủy gọi VNPAY API.'];
    }

    $rawResp = false;
    $curlErr = '';
    $httpCode = 0;
    try {
        if ($httpTransport !== null) {
            $trRes = $httpTransport($apiUrl, $payload);
            $rawResp  = $trRes['raw'] ?? false;
            $curlErr  = (string)($trRes['error'] ?? '');
            $httpCode = (int)($trRes['http_code'] ?? 0);
            // [BC173 WR-BOOK-015] Nếu đơn đã hoàn tất trả phòng và vừa thanh toán đủ 100%, tích điểm thưởng idempotent
            if ($newPayStatus === 'da_thanh_toan' && $newBookingStatus === 'da_tra_phong') {
                if (!function_exists('boAwardLoyaltyPointsForCompletedBooking') && is_file(__DIR__ . '/loyalty-functions.php')) {
                    require_once __DIR__ . '/loyalty-functions.php';
                }
                if (function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
                    try {
                        boAwardLoyaltyPointsForCompletedBooking($db, $bookingId, null);
                    } catch (Throwable $loyErr) {
                        error_log('[vnpay-ipn][loyalty-award] ' . $loyErr->getMessage());
                    }
                }
            }
        } else {
            $ch = curl_init($apiUrl);
            $curlOpts = [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: BookingOne-VNPAY-Client/2.1.0'],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_SSL_VERIFYPEER => true,
            ];
            $caBundle = boResolveVnpayCaBundlePath($cfg);
            if ($caBundle !== null) {
                $curlOpts[CURLOPT_CAINFO] = $caBundle;
            }
            curl_setopt_array($ch, $curlOpts);
            $rawResp  = curl_exec($ch);
            $curlErr  = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
    } catch (Throwable $transportEx) {
        $rawResp  = false;
        $curlErr  = $transportEx->getMessage();
        $httpCode = 0;
    }

    $markPendingUnknown = static function (string $reasonTag, string $note) use ($db, $refundId, $requestId, $actorId, $bookingId, $txnRef, $httpCode, $curlErr, $rawResp): void {
        $diagSnippet = is_string($rawResp) ? mb_substr(trim(strip_tags($rawResp)), 0, 180, 'UTF-8') : '';
        $logDir = dirname(__DIR__, 2) . '/storage_secure_config';
        if (is_dir($logDir)) {
            @file_put_contents($logDir . '/vnpay_refund_api.log', json_encode([
                'ts' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('c'), 'refund_id' => $refundId, 'booking_id' => $bookingId,
                'request_id' => $requestId, 'txn_ref' => $txnRef, 'http_code' => $httpCode,
                'curl_err' => $curlErr, 'status' => $reasonTag, 'body_preview' => $diagSnippet,
            ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        $db->prepare("
            UPDATE HOANTIEN
            SET Kenh_Hoan_Tien = 'vnpay_chua_xac_nhan',
                Ma_Tham_Chieu_Hoan_Tien = :pending_ref,
                Ma_Nguoi_Xu_Ly = :uid,
                Ly_Do_Xu_Ly = :note,
                Ngay_Xu_Ly = NOW()
            WHERE Ma_Hoan_Tien = :id AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')
        ")->execute([':pending_ref' => 'PENDING_API:' . $requestId, ':uid' => $actorId, ':note' => $note, ':id' => $refundId]);
    };

    if ($rawResp === false || $httpCode < 200 || $httpCode >= 300) {
        $unknownNote = sprintf('VNPAY Refund API (%s) kết quả chưa xác định (HTTP %d%s) — chờ kiểm tra, không tự retry.', $requestId, $httpCode, $curlErr !== '' ? (': ' . $curlErr) : '');
        $markPendingUnknown('unknown_pending', $unknownNote);
        return ['ok' => false, 'http_status' => 502, 'reason' => 'refund_http_error', 'request_id' => $requestId, 'message' => $unknownNote];
    }

    $data = json_decode((string)$rawResp, true);
    if (!is_array($data)) {
        $invalidNote = sprintf('VNPAY Refund API (%s) phản hồi không phải JSON hợp lệ — giữ trạng thái chưa rõ kết quả.', $requestId);
        $markPendingUnknown('invalid_json', $invalidNote);
        return ['ok' => false, 'http_status' => 502, 'reason' => 'refund_invalid_json', 'request_id' => $requestId, 'message' => $invalidNote];
    }

    $respCode  = (string)($data['vnp_ResponseCode'] ?? '');
    $vnpMsg    = (string)($data['vnp_Message'] ?? '');
    $respTxNo  = (string)($data['vnp_TransactionNo'] ?? '');
    $txStatus  = (string)($data['vnp_TransactionStatus'] ?? '');

    // [BC172 VNP-P0-03] FAIL-CLOSED HMAC: Khi vnp_ResponseCode === '00', BẮT BUỘC phải có vnp_SecureHash khác rỗng và hợp lệ.
    $respSecureHash = trim((string)($data['vnp_SecureHash'] ?? ''));
    if ($respCode === '00' && $respSecureHash === '') {
        $sigNote = sprintf('VNPAY Refund API (%s) trả mã 00 nhưng thiếu chữ ký vnp_SecureHash — từ chối xác nhận (fail-closed).', $requestId);
        $markPendingUnknown('missing_signature', $sigNote);
        return ['ok' => false, 'http_status' => 502, 'reason' => 'refund_missing_signature', 'request_id' => $requestId, 'message' => $sigNote];
    }
    if ($respSecureHash !== '') {
        $respSignFields = [
            (string)($data['vnp_ResponseId'] ?? ''),
            (string)($data['vnp_Command'] ?? ''),
            $respCode,
            $vnpMsg,
            (string)($data['vnp_TmnCode'] ?? ''),
            (string)($data['vnp_TxnRef'] ?? ''),
            (string)($data['vnp_Amount'] ?? ''),
            (string)($data['vnp_BankCode'] ?? ''),
            (string)($data['vnp_PayDate'] ?? ''),
            $respTxNo,
            (string)($data['vnp_TransactionType'] ?? ''),
            $txStatus,
            (string)($data['vnp_OrderInfo'] ?? ''),
        ];
        $expectedRespHash = hash_hmac('sha512', implode('|', $respSignFields), (string)$cfg['hash_secret']);
        if (!hash_equals(strtolower($expectedRespHash), strtolower($respSecureHash))) {
            $sigNote = sprintf('VNPAY Refund API (%s) chữ ký phản hồi không hợp lệ — giữ trạng thái chưa rõ kết quả.', $requestId);
            $markPendingUnknown('invalid_signature', $sigNote);
            return ['ok' => false, 'http_status' => 502, 'reason' => 'refund_invalid_signature', 'request_id' => $requestId, 'message' => $sigNote];
        }
    }

    $auditText = sprintf('VNPAY Refund API (%s): RespCode=%s (%s), TransStatus=%s, TransNo=%s', $requestId, $respCode, $vnpMsg, $txStatus, $respTxNo ?: 'N/A');

    if ($respCode === '00') {
        $refCode          = $respTxNo !== '' ? $respTxNo : $requestId;
        $syncTxStarted    = false;
        $syncedPayStatus  = null;
        $syncedCommission = null;
        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $syncTxStarted = true;
            }

            // [BC161 / BUG-FIN-04] Khóa theo thứ tự chuẩn hệ thống (DATPHONG -> HOANTIEN)
            // rồi đồng bộ trạng thái thanh toán DATPHONG & snapshot hoa hồng HOA_HONG_DON
            // nhất quán với luồng hoàn tiền thủ công và đối soát VNPAY.
            $stDpSync = $db->prepare('SELECT Ma_Dat_Phong, Tong_Tien, Trang_Thai_Thanh_Toan, Trang_Thai_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
            $stDpSync->execute([':id' => $bookingId]);
            $dpSync = $stDpSync->fetch(PDO::FETCH_ASSOC);

            $upd = $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai = 'da_hoan_tien',
                    So_Tien_Hoan_Thuc_Te = :amt,
                    Kenh_Hoan_Tien = 'vnpay_da_xac_nhan',
                    Ma_Tham_Chieu_Hoan_Tien = :ref,
                    Ma_Nguoi_Xu_Ly = :uid,
                    Ly_Do_Xu_Ly = :note,
                    Ngay_Xu_Ly = NOW(),
                    Ngay_Hoan_Thanh = NOW()
                WHERE Ma_Hoan_Tien = :id AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')
            ");
            $upd->execute([':amt' => $refundAmt, ':ref' => $refCode, ':uid' => $actorId, ':note' => $auditText, ':id' => $refundId]);

            if ($upd->rowCount() === 1 && $dpSync) {
                $syncedPayStatus = syncBookingPaymentStatusAfterAmountChange(
                    $db,
                    $bookingId,
                    (float)$dpSync['Tong_Tien'],
                    (string)($dpSync['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'),
                    (string)($dpSync['Trang_Thai_Dat_Phong'] ?? '')
                );
                if (function_exists('syncBookingCommissionSnapshot')) {
                    $syncedCommission = syncBookingCommissionSnapshot($db, $bookingId);
                }
            }

            if ($syncTxStarted) {
                $db->commit();
            }
        } catch (Throwable $syncEx) {
            if ($syncTxStarted && $db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'ok'            => false,
                'http_status'   => 500,
                'reason'        => 'refund_sync_db_error',
                'vnp_resp_code' => $respCode,
                'request_id'    => $requestId,
                'message'       => 'VNPAY Refund API trả 00 nhưng lỗi đồng bộ nội bộ CSDL — vui lòng đối soát ngay.',
            ];
        }
        return [
            'ok'                  => true,
            'http_status'         => 200,
            'vnp_resp_code'       => $respCode,
            'vnp_message'         => $vnpMsg,
            'refund_ref'          => $refCode,
            'request_id'          => $requestId,
            'booking_pay_status'  => $syncedPayStatus,
            'commission_snapshot' => $syncedCommission,
            'message'             => 'VNPAY Refund API xác nhận hoàn tiền thành công (' . $refCode . ').',
        ];
    }

    // Chưa thành công / lỗi nghiệp vụ xác định -> giữ nguyên trạng thái chờ, lưu RequestId & RespCode đối soát
    $respRef = 'RESP_' . ($respCode !== '' ? preg_replace('/[^A-Za-z0-9]/', '', $respCode) : 'ERR') . ':' . $requestId;
    $db->prepare("
        UPDATE HOANTIEN
        SET Kenh_Hoan_Tien = 'vnpay_chua_xac_nhan',
            Ma_Tham_Chieu_Hoan_Tien = :resp_ref,
            Ma_Nguoi_Xu_Ly = :uid,
            Ly_Do_Xu_Ly = :note,
            Ngay_Xu_Ly = NOW()
        WHERE Ma_Hoan_Tien = :id AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')
    ")->execute([':resp_ref' => $respRef, ':uid' => $actorId, ':note' => $auditText, ':id' => $refundId]);

    return [
        'ok'            => false,
        'http_status'   => 400,
        'reason'        => 'vnpay_refund_rejected',
        'request_id'    => $requestId,
        'vnp_resp_code' => $respCode,
        'vnp_message'   => $vnpMsg,
        'raw'           => $data,
        'message'       => 'VNPAY Refund API từ chối/chưa cấp quyền (RespCode=' . $respCode . ($vnpMsg !== '' ? (': ' . $vnpMsg) : '') . '). Yêu cầu vẫn giữ ở trạng thái chờ xử lý.',
    ];
    } finally {
        try {
            $stRel = $db->prepare('SELECT RELEASE_LOCK(:lname)');
            $stRel->execute([':lname' => $lockName]);
        } catch (Throwable $e) {
            // ignore unlock failure
        }
    }
}
