<?php
/**
 * includes/google-oauth.php
 * Xác thực Google OAuth 2.0 (Authorization Code Flow + PKCE S256 + OIDC Nonce + Local RS256 JWKS) cho BookingOne.
 *
 * Bảo mật (BC174 WR-AUTH-006 — đóng đủ OAUTH-GAP-01..10):
 * - Nạp cấu hình từ ngoài webroot qua `config/env-loader.php` & `config/google-oauth.php` (không hardcode/log secret).
 * - PKCE S256 (`code_verifier` 64-byte random trong session, `code_challenge = base64url(sha256(verifier))`).
 * - OIDC `nonce` (32-byte random trong session, đối chiếu nghiêm ngặt với claim `nonce` của `id_token`).
 * - Kiểm tra `state` chống CSRF bằng `hash_equals`, TTL 10 phút (`google_oauth_state_created_at`), single-use,
 *   và xóa sạch state/nonce/pkce trên mọi nhánh lỗi hoặc người dùng hủy (`access_denied`).
 * - Xác minh chữ ký `id_token` RS256 cục bộ bằng Google JWKS có cache (`openssl_verify`), fail-closed khi thiếu `id_token`
 *   hoặc sai chữ ký; fallback POST body tới `tokeninfo` (tuyệt đối không gửi `id_token` trên GET query string).
 * - Không tự chiếm quyền tài khoản trùng email; khóa hàng `FOR UPDATE` khi liên kết, từ chối ghi đè `Google_Sub` khác,
 *   chặn trùng `Google_Sub` chéo tài khoản và bắt sạch `SQLSTATE 23000`.
 * - Tài khoản mới qua Google luôn có `Vai_Tro = 'customer'`, chống session fixation qua `loginUser()`.
 */

if (!defined('GOOGLE_AUTH_ENDPOINT')) {
    define('GOOGLE_AUTH_ENDPOINT', 'https://accounts.google.com/o/oauth2/v2/auth');
}
if (!defined('GOOGLE_TOKEN_ENDPOINT')) {
    define('GOOGLE_TOKEN_ENDPOINT', 'https://oauth2.googleapis.com/token');
}
if (!defined('GOOGLE_TOKENINFO_URL')) {
    define('GOOGLE_TOKENINFO_URL', 'https://oauth2.googleapis.com/tokeninfo');
}
if (!defined('GOOGLE_USERINFO_ENDPOINT')) {
    define('GOOGLE_USERINFO_ENDPOINT', 'https://openidconnect.googleapis.com/v1/userinfo');
}
if (!defined('GOOGLE_JWKS_ENDPOINT')) {
    define('GOOGLE_JWKS_ENDPOINT', 'https://www.googleapis.com/oauth2/v3/certs');
}
if (!defined('GOOGLE_OAUTH_STATE_TTL_SECONDS')) {
    define('GOOGLE_OAUTH_STATE_TTL_SECONDS', 600);
}

/**
 * Mã hóa Base64URL chuẩn RFC 4648 (không padding).
 */
function boBase64UrlEncode(string $binary): string
{
    return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
}

/**
 * Giải mã Base64URL chuẩn RFC 4648.
 *
 * @return string|false
 */
function boBase64UrlDecode(string $encoded)
{
    $norm = strtr($encoded, '-_', '+/');
    $pad  = strlen($norm) % 4;
    if ($pad !== 0) {
        $norm .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($norm, true);
}

/**
 * Nạp biến môi trường ngoài webroot qua config/env-loader.php & config/google-oauth.php (OAUTH-GAP-03).
 * Giữ fallback an toàn tới file .env nếu chạy độc lập mà thiếu loader.
 */
function loadGoogleOAuthEnvFiles(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $envLoaderPath  = dirname(__DIR__) . '/config/env-loader.php';
    $oauthBridgePath = dirname(__DIR__) . '/config/google-oauth.php';

    if (is_file($envLoaderPath)) {
        require_once $envLoaderPath;
        if (function_exists('boLoadOutsideWebrootEnv')) {
            try {
                boLoadOutsideWebrootEnv();
            } catch (Throwable $e) {
                error_log('[BookingOne][GoogleOAuth] env-loader warning: ' . substr($e->getMessage(), 0, 180));
            }
        }
    }
    if (is_file($oauthBridgePath)) {
        require_once $oauthBridgePath;
    }

    // Fallback an toàn chỉ chạy nếu env-loader không tồn tại
    if (!function_exists('boLoadOutsideWebrootEnv')) {
        $candidates = [
            dirname(__DIR__, 2) . '/config_secrets/app_secrets.local.env',
            dirname(__DIR__, 2) . '/storage_secure_config/app_secrets.local.env',
            dirname(__DIR__) . '/.env',
        ];
        foreach ($candidates as $envPath) {
            if (!is_file($envPath) || !is_readable($envPath)) {
                continue;
            }
            $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $line = trim(ltrim((string)$line, "\xEF\xBB\xBF"));
                if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k !== '' && getenv($k) === false && !isset($_ENV[$k])) {
                    $_ENV[$k] = $v;
                    @putenv($k . '=' . $v);
                }
            }
        }
    }
}

/**
 * Lấy cấu hình Google OAuth 2.0 từ ngoài webroot (config_secrets/app_secrets.local.env) / biến môi trường.
 *
 * @return array<string, string>
 */
function getGoogleOAuthConfig(): array
{
    loadGoogleOAuthEnvFiles();

    if (function_exists('boGetGoogleOAuthEnvConfig')) {
        $cfg = boGetGoogleOAuthEnvConfig();
        $cfg['jwks_url'] = boEnv('GOOGLE_OAUTH_JWKS_URL', GOOGLE_JWKS_ENDPOINT);
        return $cfg;
    }

    $readEnv = static function (string $key, string $default = ''): string {
        $v = getenv($key);
        if ($v !== false && trim((string)$v) !== '') {
            return trim((string)$v);
        }
        if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
            return trim((string)$_ENV[$key]);
        }
        return $default;
    };

    $clientId     = $readEnv('GOOGLE_OAUTH_CLIENT_ID', $readEnv('GOOGLE_CLIENT_ID', ''));
    $clientSecret = $readEnv('GOOGLE_OAUTH_CLIENT_SECRET', $readEnv('GOOGLE_CLIENT_SECRET', ''));
    $redirectUri  = $readEnv('GOOGLE_OAUTH_REDIRECT_URI', $readEnv('GOOGLE_REDIRECT_URI', ''));
    if ($redirectUri === '' && defined('BASE_URL')) {
        $redirectUri = BASE_URL . 'google-callback.php';
    }

    return [
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => $redirectUri,
        'auth_url'      => $readEnv('GOOGLE_OAUTH_AUTH_URL', GOOGLE_AUTH_ENDPOINT),
        'token_url'     => $readEnv('GOOGLE_OAUTH_TOKEN_URL', GOOGLE_TOKEN_ENDPOINT),
        'tokeninfo_url' => $readEnv('GOOGLE_OAUTH_TOKENINFO_URL', GOOGLE_TOKENINFO_URL),
        'userinfo_url'  => $readEnv('GOOGLE_OAUTH_USERINFO_URL', GOOGLE_USERINFO_ENDPOINT),
        'jwks_url'      => $readEnv('GOOGLE_OAUTH_JWKS_URL', GOOGLE_JWKS_ENDPOINT),
    ];
}

function isGoogleOAuthConfigured(): bool
{
    $cfg = getGoogleOAuthConfig();
    return $cfg['client_id'] !== '' && $cfg['client_secret'] !== '' && $cfg['redirect_uri'] !== '';
}

/**
 * Chuẩn hóa URL chuyển hướng nội bộ sau đăng nhập Google, chống Open Redirect, vòng lặp login/logout
 * và chặn tài khoản khách hàng (customer) chuyển hướng vào vùng admin/* (OAUTH-GAP-10).
 */
function sanitizeGoogleOAuthRedirect(string $redirect, string $role = ''): string
{
    $redirect = trim(str_replace(["\r", "\n", "\0", "\\"], '', $redirect));
    if ($redirect === '') {
        return '';
    }
    if (defined('BASE_URL') && BASE_URL !== '' && str_starts_with($redirect, BASE_URL)) {
        $redirect = substr($redirect, strlen(BASE_URL));
    }
    if ($redirect === ''
        || str_contains($redirect, '://')
        || str_starts_with($redirect, '//')
        || preg_match('/^(?:javascript|data|vbscript):/i', $redirect)
        || str_contains($redirect, '..')
    ) {
        return '';
    }

    $clean = ltrim($redirect, '/');
    if ($clean === '') {
        return '';
    }

    // Chặn vòng lặp chuyển hướng về các trang auth/logout/callback
    $pathOnly = strtolower((string)preg_replace('/[?#].*$/', '', $clean));
    $blockedPaths = [
        'dang-nhap.php',
        'dang-xuat.php',
        'google-login.php',
        'google-callback.php',
        'admin/dang-nhap.php',
        'admin/dang-xuat.php',
    ];
    if (in_array($pathOnly, $blockedPaths, true)) {
        return '';
    }

    // Chặn khách hàng (customer) chuyển hướng vào khu vực admin/* (tránh rơi vào HTTP 403 sau khi login)
    if ($role !== '') {
        $isStaff = in_array(strtolower(trim($role)), ['admin', 'super_admin', 'hotel_admin', 'operator'], true);
        if (!$isStaff && ($pathOnly === 'admin' || str_starts_with($pathOnly, 'admin/'))) {
            return '';
        }
    }

    return $clean;
}

/**
 * Tính đường dẫn đích an toàn sau khi đăng nhập Google thành công (tôn trọng ForcePasswordChange & RBAC).
 */
function resolveGoogleOAuthPostLoginRedirect(string $rawRedirect, string $role): string
{
    if (function_exists('isForcePasswordChangeRequired') && isForcePasswordChangeRequired()) {
        return 'ho-so.php?force_pw=1';
    }
    $clean = sanitizeGoogleOAuthRedirect($rawRedirect, $role);
    if ($clean !== '') {
        return $clean;
    }
    $isStaff = in_array(strtolower(trim($role)), ['admin', 'super_admin', 'hotel_admin', 'operator'], true);
    return $isStaff ? 'admin/index.php' : 'index.php';
}

/**
 * Xóa sạch toàn bộ trạng thái OAuth tạm thời trong session (state, TTL, PKCE code_verifier, OIDC nonce, redirect).
 * Được gọi bắt buộc trên mọi nhánh lỗi / hủy (`access_denied`) / hết hạn (OAUTH-GAP-04).
 */
function clearGoogleOAuthFlowSession(): void
{
    unset(
        $_SESSION['google_oauth_state'],
        $_SESSION['google_oauth_state_created_at'],
        $_SESSION['google_oauth_code_verifier'],
        $_SESSION['google_oauth_nonce'],
        $_SESSION['google_oauth_redirect']
    );
}

/**
 * Sinh `state` CSRF (32B), PKCE S256 (`code_verifier` 64B -> `code_challenge`), OIDC `nonce` (32B),
 * lưu timestamp TTL và trả về URL chuyển hướng sang Google OAuth 2.0 (OAUTH-GAP-01 & OAUTH-GAP-02).
 */
function buildGoogleAuthorizationUrl(string $redirectAfterLogin = ''): string
{
    $cfg = getGoogleOAuthConfig();

    $state         = bin2hex(random_bytes(32));
    $codeVerifier  = boBase64UrlEncode(random_bytes(64));
    $codeChallenge = boBase64UrlEncode(hash('sha256', $codeVerifier, true));
    $nonce         = bin2hex(random_bytes(32));

    $_SESSION['google_oauth_state']            = $state;
    $_SESSION['google_oauth_state_created_at'] = time();
    $_SESSION['google_oauth_code_verifier']    = $codeVerifier;
    $_SESSION['google_oauth_nonce']            = $nonce;
    $_SESSION['google_oauth_redirect']         = sanitizeGoogleOAuthRedirect($redirectAfterLogin);

    $params = [
        'client_id'             => $cfg['client_id'],
        'redirect_uri'          => $cfg['redirect_uri'],
        'response_type'         => 'code',
        'scope'                 => 'openid email profile',
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => $codeChallenge,
        'code_challenge_method' => 'S256',
        'access_type'           => 'online',
        'prompt'                => 'select_account',
    ];
    return $cfg['auth_url'] . '?' . http_build_query($params);
}

/**
 * Xác minh `state` chống CSRF (single-use + kiểm tra TTL 10 phút, xóa sạch PKCE/nonce khi sai/hết hạn).
 *
 * @return array{ok: bool, reason: string}
 */
function verifyGoogleOAuthStateDetailed(?string $receivedState, int $ttlSeconds = GOOGLE_OAUTH_STATE_TTL_SECONDS): array
{
    $expected  = $_SESSION['google_oauth_state'] ?? '';
    $createdAt = (int)($_SESSION['google_oauth_state_created_at'] ?? 0);
    unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_state_created_at']);

    if (!is_string($expected) || $expected === '' || !is_string($receivedState) || $receivedState === '') {
        clearGoogleOAuthFlowSession();
        return ['ok' => false, 'reason' => 'invalid_state'];
    }

    $now = time();
    if ($createdAt <= 0 || ($now - $createdAt) > max(30, $ttlSeconds) || $createdAt > ($now + 60)) {
        clearGoogleOAuthFlowSession();
        return ['ok' => false, 'reason' => 'state_expired'];
    }

    if (!hash_equals($expected, $receivedState)) {
        clearGoogleOAuthFlowSession();
        return ['ok' => false, 'reason' => 'invalid_state'];
    }

    return ['ok' => true, 'reason' => 'ok'];
}

/**
 * Xác minh `state` chống CSRF (wrapper tương thích ngược trả về bool).
 */
function verifyGoogleOAuthState(?string $receivedState, int $ttlSeconds = GOOGLE_OAUTH_STATE_TTL_SECONDS): bool
{
    $res = verifyGoogleOAuthStateDetailed($receivedState, $ttlSeconds);
    return !empty($res['ok']);
}

/**
 * Đọc và tiêu hủy (single-use) PKCE `code_verifier` từ session.
 */
function consumeGoogleOAuthCodeVerifier(): string
{
    $val = $_SESSION['google_oauth_code_verifier'] ?? '';
    unset($_SESSION['google_oauth_code_verifier']);
    return is_string($val) ? trim($val) : '';
}

/**
 * Đọc và tiêu hủy (single-use) OIDC `nonce` từ session.
 */
function consumeGoogleOAuthNonce(): string
{
    $val = $_SESSION['google_oauth_nonce'] ?? '';
    unset($_SESSION['google_oauth_nonce']);
    return is_string($val) ? trim($val) : '';
}

/**
 * Tự động dò tìm tệp CA bundle tin cậy cho TLS verification (OAUTH-GAP-05).
 */
function boResolveGoogleOAuthCaBundlePath(): ?string
{
    $candidates = [
        dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage_secure_config' . DIRECTORY_SEPARATOR . 'cacert.pem',
        trim((string)ini_get('curl.cainfo')),
        trim((string)ini_get('openssl.cafile')),
        'C:/xampp/apache/bin/curl-ca-bundle.crt',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
    ];
    foreach ($candidates as $path) {
        if ($path !== '' && is_file($path) && is_readable($path)) {
            return $path;
        }
    }
    return null;
}

/**
 * Ghi log lỗi OAuth nội bộ đã che mật/token/PII (OAUTH-GAP-07).
 */
function boLogGoogleOAuthDiagnostic(string $stage, int $httpStatus, string $rawBody = '', string $transportErr = ''): void
{
    $errCode = '';
    $errDesc = '';
    if ($rawBody !== '') {
        $parsed = json_decode($rawBody, true);
        if (is_array($parsed)) {
            $errCode = preg_replace('/[^a-zA-Z0-9_.\-]/', '_', (string)($parsed['error'] ?? ''));
            $errDesc = preg_replace('/[\r\n\t]+/', ' ', (string)($parsed['error_description'] ?? ''));
            $errDesc = substr(trim($errDesc), 0, 140);
        }
    }
    $cleanTransport = substr(preg_replace('/[\r\n\t]+/', ' ', trim($transportErr)), 0, 120);
    error_log(sprintf(
        '[BookingOne][GoogleOAuth] stage=%s http=%d error=%s desc=%s curl_err=%s',
        preg_replace('/[^a-zA-Z0-9_.\-]/', '_', $stage),
        $httpStatus,
        $errCode !== '' ? $errCode : 'none',
        $errDesc !== '' ? $errDesc : 'none',
        $cleanTransport !== '' ? $cleanTransport : 'none'
    ));
}

/**
 * HTTP helper nội bộ cho OAuth token exchange, JWKS & verification (TLS strict + CA bundle fallback).
 *
 * @return array{status: int, body: string, error: string, headers: array<string, string>}
 */
function defaultGoogleOAuthHttpRequest(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $hasUa = false;
    foreach ($headers as $h) {
        if (stripos((string)$h, 'User-Agent:') === 0) {
            $hasUa = true;
            break;
        }
    }
    if (!$hasUa) {
        $headers[] = 'User-Agent: BookingOne-OAuth-Client/2.0';
    }

    $caBundle = boResolveGoogleOAuthCaBundlePath();

    if (function_exists('curl_init')) {
        $respHeaders = [];
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                $pos = strpos($headerLine, ':');
                if ($pos !== false) {
                    $k = strtolower(trim(substr($headerLine, 0, $pos)));
                    $v = trim(substr($headerLine, $pos + 1));
                    $respHeaders[$k] = $v;
                }
                return $len;
            },
        ];
        if ($caBundle !== null) {
            $opts[CURLOPT_CAINFO] = $caBundle;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $respBody = curl_exec($ch);
        $status   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        curl_close($ch);
        if ($respBody === false) {
            return ['status' => 0, 'body' => '', 'error' => $err, 'headers' => $respHeaders];
        }
        return ['status' => $status, 'body' => (string)$respBody, 'error' => '', 'headers' => $respHeaders];
    }

    $sslOpts = [
        'verify_peer'      => true,
        'verify_peer_name' => true,
    ];
    if ($caBundle !== null) {
        $sslOpts['cafile'] = $caBundle;
    }
    $opts = [
        'http' => [
            'method'        => strtoupper($method),
            'header'        => implode("\r\n", $headers),
            'content'       => $body ?? '',
            'timeout'       => 12,
            'ignore_errors' => true,
        ],
        'ssl' => $sslOpts,
    ];
    $ctx = stream_context_create($opts);
    $respBody = @file_get_contents($url, false, $ctx);
    $status = 0;
    $respHeaders = [];
    if (!empty($http_response_header) && is_array($http_response_header)) {
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int)$m[1];
        }
        foreach ($http_response_header as $line) {
            $pos = strpos((string)$line, ':');
            if ($pos !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
    }
    return ['status' => $status, 'body' => $respBody === false ? '' : (string)$respBody, 'error' => '', 'headers' => $respHeaders];
}

/**
 * Đổi Authorization Code lấy id_token / access_token tại endpoint của Google (bắt buộc kèm PKCE `code_verifier`).
 */
function exchangeGoogleCodeForTokens(
    string $code,
    array $config,
    ?callable $httpFn = null,
    ?string $codeVerifier = null
): array {
    $verifier = $codeVerifier !== null ? trim($codeVerifier) : consumeGoogleOAuthCodeVerifier();
    if ($verifier === '' || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
        boLogGoogleOAuthDiagnostic('pkce_missing_verifier', 0);
        return [
            'ok'      => false,
            'reason'  => 'missing_pkce_verifier',
            'message' => 'Phiên xác thực PKCE không hợp lệ hoặc đã hết hạn. Vui lòng thử lại.',
        ];
    }

    $http = $httpFn ?? 'defaultGoogleOAuthHttpRequest';
    $postBody = http_build_query([
        'code'          => $code,
        'client_id'     => $config['client_id'],
        'client_secret' => $config['client_secret'],
        'redirect_uri'  => $config['redirect_uri'],
        'grant_type'    => 'authorization_code',
        'code_verifier' => $verifier,
    ]);

    $resp = $http(
        'POST',
        $config['token_url'],
        ['Content-Type: application/x-www-form-urlencoded'],
        $postBody
    );

    $status = (int)($resp['status'] ?? 0);
    $body   = (string)($resp['body'] ?? '');
    if ($status !== 200) {
        boLogGoogleOAuthDiagnostic('token_exchange', $status, $body, (string)($resp['error'] ?? ''));
        return [
            'ok'      => false,
            'reason'  => 'token_exchange_failed',
            'message' => 'Không thể trao đổi mã xác thực với Google.',
        ];
    }

    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['id_token']) || !is_string($data['id_token'])) {
        boLogGoogleOAuthDiagnostic('missing_id_token_in_exchange', $status);
        return [
            'ok'      => false,
            'reason'  => 'missing_id_token',
            'message' => 'Google không trả về ID Token hợp lệ cho phiên OpenID Connect.',
        ];
    }
    return ['ok' => true, 'tokens' => $data];
}

/**
 * Mã hóa chiều dài ASN.1 DER.
 */
function boAsn1EncodeLength(int $length): string
{
    if ($length < 0x80) {
        return chr($length);
    }
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xFF) . $bytes;
        $length >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

/**
 * Mã hóa số nguyên dương không dấu dạng ASN.1 DER INTEGER.
 */
function boAsn1EncodeUnsignedInt(string $bytes): string
{
    $bytes = ltrim($bytes, "\x00");
    if ($bytes === '') {
        $bytes = "\x00";
    }
    if ((ord($bytes[0]) & 0x80) !== 0) {
        $bytes = "\x00" . $bytes;
    }
    return "\x02" . boAsn1EncodeLength(strlen($bytes)) . $bytes;
}

/**
 * Chuyển đổi Google RSA JWK (kty=RSA, n, e) thành khóa công khai PEM SubjectPublicKeyInfo (không cần thư viện ngoài).
 */
function boGoogleJwkRsaToPem(array $jwk): ?string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
        return null;
    }
    $nBin = boBase64UrlDecode((string)$jwk['n']);
    $eBin = boBase64UrlDecode((string)$jwk['e']);
    if ($nBin === false || $eBin === false || strlen($nBin) < 128 || strlen($eBin) < 1) {
        return null;
    }

    $rsaPubSeq = "\x30" . boAsn1EncodeLength(strlen(boAsn1EncodeUnsignedInt($nBin) . boAsn1EncodeUnsignedInt($eBin)))
        . boAsn1EncodeUnsignedInt($nBin)
        . boAsn1EncodeUnsignedInt($eBin);

    $bitString = "\x03" . boAsn1EncodeLength(1 + strlen($rsaPubSeq)) . "\x00" . $rsaPubSeq;
    // OID 1.2.840.113549.1.1.1 (rsaEncryption) + NULL
    $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $spki  = "\x30" . boAsn1EncodeLength(strlen($algId . $bitString)) . $algId . $bitString;

    $pem = "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($spki), 64, "\n")
        . "-----END PUBLIC KEY-----\n";

    if (function_exists('openssl_pkey_get_public')) {
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }
    }
    return $pem;
}

/**
 * Lấy danh sách khóa công khai Google JWKS (có cache tệp tạm cục bộ tôn trọng Cache-Control max-age).
 *
 * @return array<int, array<string, mixed>>|null
 */
function boFetchGoogleJwks(array $config, ?callable $httpFn = null, bool $forceRefresh = false): ?array
{
    $jwksUrl   = trim((string)($config['jwks_url'] ?? GOOGLE_JWKS_ENDPOINT));
    $useCache  = ($httpFn === null);
    $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bookingone_google_jwks_cache.json';

    if ($useCache && !$forceRefresh && is_file($cacheFile) && is_readable($cacheFile)) {
        $rawCache = @file_get_contents($cacheFile);
        if (is_string($rawCache) && $rawCache !== '') {
            $parsedCache = json_decode($rawCache, true);
            if (is_array($parsedCache)
                && isset($parsedCache['expires_at'], $parsedCache['keys'])
                && is_array($parsedCache['keys'])
                && time() < (int)$parsedCache['expires_at']
                && !empty($parsedCache['keys'])
            ) {
                return $parsedCache['keys'];
            }
        }
    }

    $http = $httpFn ?? 'defaultGoogleOAuthHttpRequest';
    $resp = $http('GET', $jwksUrl, ['Accept: application/json'], null);
    if ((int)($resp['status'] ?? 0) !== 200) {
        boLogGoogleOAuthDiagnostic('jwks_fetch', (int)($resp['status'] ?? 0), '', (string)($resp['error'] ?? ''));
        return null;
    }

    $decoded = json_decode((string)($resp['body'] ?? ''), true);
    if (!is_array($decoded) || empty($decoded['keys']) || !is_array($decoded['keys'])) {
        return null;
    }

    if ($useCache) {
        $ttl = 1800;
        $cc  = (string)($resp['headers']['cache-control'] ?? '');
        if ($cc !== '' && preg_match('/max-age=(\d+)/i', $cc, $m)) {
            $ttl = max(300, min(3600, (int)$m[1]));
        }
        $payload = json_encode([
            'fetched_at' => time(),
            'expires_at' => time() + $ttl,
            'keys'       => $decoded['keys'],
        ], JSON_UNESCAPED_SLASHES);
        if (is_string($payload)) {
            @file_put_contents($cacheFile, $payload, LOCK_EX);
        }
    }

    return $decoded['keys'];
}

/**
 * Xác minh chữ ký RS256 của Google ID Token cục bộ bằng Google JWKS + OpenSSL (OAUTH-GAP-05).
 *
 * @return array{ok: bool, claims?: array<string, mixed>, method?: string, reason?: string, retry_tokeninfo?: bool}
 */
function boVerifyGoogleIdTokenLocalJwks(string $idToken, array $config, ?callable $httpFn = null): array
{
    if (!function_exists('openssl_verify') || !defined('OPENSSL_ALGO_SHA256')) {
        return ['ok' => false, 'retry_tokeninfo' => true, 'reason' => 'openssl_unavailable'];
    }

    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'malformed_id_token'];
    }
    [$h64, $p64, $s64] = $parts;

    $headerJson  = boBase64UrlDecode($h64);
    $payloadJson = boBase64UrlDecode($p64);
    $sigBin      = boBase64UrlDecode($s64);
    if ($headerJson === false || $payloadJson === false || $sigBin === false || $sigBin === '') {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'malformed_id_token'];
    }

    $header  = json_decode($headerJson, true);
    $payload = json_decode($payloadJson, true);
    if (!is_array($header) || !is_array($payload)) {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'invalid_id_token_payload'];
    }

    // Chặn tuyệt đối alg=none hoặc HS256 confusion — chỉ chấp nhận RS256 từ Google OIDC
    if (($header['alg'] ?? '') !== 'RS256') {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'unsupported_jwt_alg'];
    }
    $kid = trim((string)($header['kid'] ?? ''));
    if ($kid === '') {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'missing_jwt_kid'];
    }

    $findKey = static function (array $keys, string $targetKid): ?array {
        foreach ($keys as $k) {
            if (is_array($k) && (string)($k['kid'] ?? '') === $targetKid && ($k['kty'] ?? '') === 'RSA') {
                return $k;
            }
        }
        return null;
    };

    $keys = boFetchGoogleJwks($config, $httpFn, false);
    if ($keys === null) {
        return ['ok' => false, 'retry_tokeninfo' => true, 'reason' => 'jwks_unavailable'];
    }

    $matchedJwk = $findKey($keys, $kid);
    if ($matchedJwk === null && $httpFn === null) {
        // Tự làm mới cache JWKS đúng 1 lần nếu Google vừa xoay vòng khóa (key rotation)
        $freshKeys = boFetchGoogleJwks($config, null, true);
        if (is_array($freshKeys)) {
            $matchedJwk = $findKey($freshKeys, $kid);
        }
    }

    if ($matchedJwk === null) {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'jwks_kid_not_found'];
    }

    $pem = boGoogleJwkRsaToPem($matchedJwk);
    if ($pem === null) {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'invalid_jwk_key'];
    }

    $verifyOk = @openssl_verify($h64 . '.' . $p64, $sigBin, $pem, OPENSSL_ALGO_SHA256);
    if ($verifyOk !== 1) {
        return ['ok' => false, 'retry_tokeninfo' => false, 'reason' => 'invalid_id_token_signature'];
    }

    return [
        'ok'     => true,
        'claims' => $payload,
        'method' => 'local_rs256_jwks',
    ];
}

/**
 * Xác minh Google ID Token (chữ ký RS256 qua JWKS cục bộ hoặc POST body tokeninfo,
 * kiểm tra aud, iss, exp, iat, nbf, OIDC nonce, sub, email, email_verified === true).
 * Fail-closed: từ chối nếu thiếu `id_token` (không rơi về GET userinfo không có id_token).
 */
function verifyAndDecodeGoogleProfile(
    array $tokens,
    array $config,
    ?callable $httpFn = null,
    ?string $expectedNonce = null,
    bool $requireNonce = true
): array {
    $nonceExpected = $expectedNonce !== null ? trim($expectedNonce) : consumeGoogleOAuthNonce();

    if (empty($tokens['id_token']) || !is_string($tokens['id_token'])) {
        boLogGoogleOAuthDiagnostic('verify_missing_id_token', 0);
        return [
            'ok'      => false,
            'reason'  => 'missing_id_token',
            'message' => 'Thiếu Google ID Token hợp lệ. Không thể xác minh danh tính.',
        ];
    }

    $idToken = trim($tokens['id_token']);
    $claims  = null;
    $verifyMethod = '';

    // 1. Ưu tiên xác minh chữ ký RS256 cục bộ bằng Google JWKS có cache (OAUTH-GAP-05)
    $jwksRes = boVerifyGoogleIdTokenLocalJwks($idToken, $config, $httpFn);
    if (!empty($jwksRes['ok']) && is_array($jwksRes['claims'] ?? null)) {
        $claims       = $jwksRes['claims'];
        $verifyMethod = (string)($jwksRes['method'] ?? 'local_rs256_jwks');
    } elseif (empty($jwksRes['retry_tokeninfo'])) {
        $failReason = (string)($jwksRes['reason'] ?? 'invalid_id_token_signature');
        boLogGoogleOAuthDiagnostic('jwks_verify_' . $failReason, 0);
        return [
            'ok'      => false,
            'reason'  => $failReason,
            'message' => 'Chữ ký hoặc định dạng Google ID Token không hợp lệ.',
        ];
    } else {
        // 2. Fallback an toàn: gửi id_token qua POST form body tới Google tokeninfo (KHÔNG gửi qua GET query string — OAUTH-GAP-06)
        $http = $httpFn ?? 'defaultGoogleOAuthHttpRequest';
        $resp = $http(
            'POST',
            $config['tokeninfo_url'],
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['id_token' => $idToken])
        );
        $status = (int)($resp['status'] ?? 0);
        $body   = (string)($resp['body'] ?? '');
        if ($status !== 200) {
            boLogGoogleOAuthDiagnostic('tokeninfo_post_failed', $status, $body, (string)($resp['error'] ?? ''));
            return [
                'ok'      => false,
                'reason'  => 'invalid_id_token',
                'message' => 'ID Token Google không hợp lệ hoặc đã hết hạn.',
            ];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [
                'ok'      => false,
                'reason'  => 'invalid_id_token_payload',
                'message' => 'Dữ liệu ID Token không hợp lệ.',
            ];
        }
        $claims       = $decoded;
        $verifyMethod = 'tokeninfo_post';
    }

    // 3. Kiểm tra chặt chẽ các OIDC claims chuẩn
    $audRaw   = $claims['aud'] ?? '';
    $clientId = (string)($config['client_id'] ?? '');
    $audValid = false;
    if (is_string($audRaw) && $audRaw !== '' && hash_equals($clientId, $audRaw)) {
        $audValid = true;
    } elseif (is_array($audRaw) && in_array($clientId, $audRaw, true)) {
        $azp = (string)($claims['azp'] ?? '');
        $audValid = ($azp !== '' && hash_equals($clientId, $azp));
    }
    if (!$audValid) {
        boLogGoogleOAuthDiagnostic('token_audience_mismatch', 0);
        return ['ok' => false, 'reason' => 'token_audience_mismatch', 'message' => 'ID Token không khớp với ứng dụng BookingOne.'];
    }

    $iss = (string)($claims['iss'] ?? '');
    if (!in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true)) {
        boLogGoogleOAuthDiagnostic('invalid_token_issuer', 0);
        return ['ok' => false, 'reason' => 'invalid_token_issuer', 'message' => 'Nguồn phát hành token không hợp lệ.'];
    }

    $now = time();
    $exp = (int)($claims['exp'] ?? 0);
    if ($exp <= $now) {
        boLogGoogleOAuthDiagnostic('token_expired', 0);
        return ['ok' => false, 'reason' => 'token_expired', 'message' => 'Phiên xác thực Google đã hết hạn.'];
    }
    if (isset($claims['iat']) && (int)$claims['iat'] > ($now + 300)) {
        boLogGoogleOAuthDiagnostic('token_iat_future', 0);
        return ['ok' => false, 'reason' => 'invalid_token_iat', 'message' => 'Thời điểm phát hành ID Token không hợp lệ.'];
    }
    if (isset($claims['nbf']) && (int)$claims['nbf'] > ($now + 60)) {
        boLogGoogleOAuthDiagnostic('token_not_yet_valid', 0);
        return ['ok' => false, 'reason' => 'token_not_yet_valid', 'message' => 'ID Token chưa có hiệu lực.'];
    }

    // 4. Đối chiếu OIDC nonce chống replay/token injection (OAUTH-GAP-01 / OAUTH-GAP-07)
    if ($requireNonce) {
        $claimNonce = is_string($claims['nonce'] ?? null) ? trim((string)$claims['nonce']) : '';
        if ($nonceExpected === '' || $claimNonce === '' || !hash_equals($nonceExpected, $claimNonce)) {
            boLogGoogleOAuthDiagnostic('nonce_mismatch', 0);
            return [
                'ok'      => false,
                'reason'  => 'nonce_mismatch',
                'message' => 'Mã bảo mật OIDC (nonce) không khớp. Vui lòng đăng nhập lại bằng Google.',
            ];
        }
    }

    $sub   = trim((string)($claims['sub'] ?? ''));
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $name  = trim((string)($claims['name'] ?? ''));
    $rawPic = trim((string)($claims['picture'] ?? ''));
    // Chỉ chấp nhận ảnh đại diện ngoài qua HTTPS (OAUTH-GAP-09)
    $pic = (preg_match('#^https://[^\s"\'<>]+$#i', $rawPic) && filter_var($rawPic, FILTER_VALIDATE_URL) !== false)
        ? $rawPic
        : '';

    $rawVerified   = $claims['email_verified'] ?? false;
    $emailVerified = ($rawVerified === true || $rawVerified === 'true' || $rawVerified === 1 || $rawVerified === '1');

    if ($sub === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_google_identity', 'message' => 'Thiếu Google User ID (sub) hoặc email hợp lệ.'];
    }
    if (!$emailVerified) {
        return ['ok' => false, 'reason' => 'email_not_verified', 'message' => 'Email Google của bạn chưa được xác minh. Không thể đăng nhập.'];
    }

    return [
        'ok'            => true,
        'verify_method' => $verifyMethod,
        'profile'       => [
            'sub'     => $sub,
            'email'   => $email,
            'name'    => $name !== '' ? $name : explode('@', $email)[0],
            'picture' => $pic,
        ],
    ];
}

/**
 * Xây dựng danh sách cột cần SELECT từ NGUOIDUNG (bao gồm Mat_Khau_Hash, Ten_Dang_Nhap, Bat_Buoc_Doi_Mat_Khau — OAUTH-GAP-10).
 */
function boBuildGoogleUserSelectColumns(PDO $db): string
{
    $cols = 'Ma_Nguoi_Dung, Ho_Ten, Email, Mat_Khau_Hash, Vai_Tro, Trang_Thai, Google_Sub, Auth_Provider';
    if (function_exists('boUserTableHasColumn')) {
        if (boUserTableHasColumn($db, 'Ten_Dang_Nhap')) {
            $cols .= ', Ten_Dang_Nhap';
        }
        if (boUserTableHasColumn($db, 'Bat_Buoc_Doi_Mat_Khau')) {
            $cols .= ', Bat_Buoc_Doi_Mat_Khau';
        }
    }
    return $cols;
}

/**
 * Xử lý đăng nhập / liên kết an toàn / tạo tài khoản mới (vai trò customer) sau khi Google đã xác thực.
 */
function processGoogleAuthenticatedProfile(PDO $db, array $profile): array
{
    $sub   = trim((string)($profile['sub'] ?? ''));
    $email = strtolower(trim((string)($profile['email'] ?? '')));
    $name  = mb_substr(trim((string)($profile['name'] ?? '')), 0, 100, 'UTF-8');
    $rawPic = mb_substr(trim((string)($profile['picture'] ?? '')), 0, 255, 'UTF-8');
    $pic = (preg_match('#^https://[^\s"\'<>]+$#i', $rawPic) && filter_var($rawPic, FILTER_VALIDATE_URL) !== false)
        ? $rawPic
        : '';

    if ($sub === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['status' => 'invalid_profile', 'message' => 'Thông tin định danh Google không hợp lệ.'];
    }

    if (function_exists('isTestLocalLoginBlocked') && isTestLocalLoginBlocked($email)) {
        return [
            'status'  => 'test_account_blocked',
            'message' => 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.',
        ];
    }

    $selectCols = boBuildGoogleUserSelectColumns($db);

    // 1. Tìm theo Google_Sub trước (an toàn nhất, có UNIQUE index uk_nguoidung_google_sub)
    $stSub = $db->prepare("SELECT {$selectCols} FROM NGUOIDUNG WHERE Google_Sub = :sub LIMIT 1");
    $stSub->execute([':sub' => $sub]);
    $userBySub = $stSub->fetch(PDO::FETCH_ASSOC);

    if ($userBySub) {
        if (($userBySub['Trang_Thai'] ?? '') !== 'active') {
            return [
                'status'  => 'account_locked',
                'user_id' => (int)$userBySub['Ma_Nguoi_Dung'],
                'role'    => (string)($userBySub['Vai_Tro'] ?? ''),
                'message' => 'Tài khoản đã bị khóa hoặc tạm ngưng.',
            ];
        }
        if (function_exists('isTestLocalLoginBlocked') && isTestLocalLoginBlocked((string)$userBySub['Email'])) {
            return [
                'status'  => 'test_account_blocked',
                'user_id' => (int)$userBySub['Ma_Nguoi_Dung'],
                'role'    => (string)($userBySub['Vai_Tro'] ?? ''),
                'message' => 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.',
            ];
        }
        loginUser($userBySub);
        return ['status' => 'logged_in', 'user' => $userBySub, 'message' => 'Đăng nhập bằng Google thành công.'];
    }

    // 2. Nếu chưa liên kết Google_Sub, kiểm tra email có tồn tại ở tài khoản nội bộ không
    $stEmail = $db->prepare("SELECT {$selectCols} FROM NGUOIDUNG WHERE LOWER(Email) = :email LIMIT 1");
    $stEmail->execute([':email' => $email]);
    $userByEmail = $stEmail->fetch(PDO::FETCH_ASSOC);

    if ($userByEmail) {
        if (($userByEmail['Trang_Thai'] ?? '') !== 'active') {
            return [
                'status'  => 'account_locked',
                'user_id' => (int)$userByEmail['Ma_Nguoi_Dung'],
                'role'    => (string)($userByEmail['Vai_Tro'] ?? ''),
                'message' => 'Tài khoản hiện tại đang bị khóa hoặc tạm ngưng.',
            ];
        }
        if (function_exists('isTestLocalLoginBlocked') && isTestLocalLoginBlocked((string)$userByEmail['Email'])) {
            return [
                'status'  => 'test_account_blocked',
                'user_id' => (int)$userByEmail['Ma_Nguoi_Dung'],
                'role'    => (string)($userByEmail['Vai_Tro'] ?? ''),
                'message' => 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.',
            ];
        }

        // [OAUTH-GAP-08] Chặn ngay nếu email này đã liên kết với một Google_Sub KHÁC (không cho mở phiên ghi đè)
        $existingSub = trim((string)($userByEmail['Google_Sub'] ?? ''));
        if ($existingSub !== '' && !hash_equals($existingSub, $sub)) {
            unset($_SESSION['pending_google_link']);
            return [
                'status'  => 'already_linked_other_google',
                'user_id' => (int)$userByEmail['Ma_Nguoi_Dung'],
                'role'    => (string)($userByEmail['Vai_Tro'] ?? ''),
                'message' => 'Tài khoản với email này đã được liên kết với một tài khoản Google khác.',
            ];
        }

        // KHÔNG tự động chiếm quyền tài khoản trùng email (đặc biệt admin / hotel_admin / local)
        // Yêu cầu người dùng nhập mật khẩu tài khoản hiện có để xác nhận liên kết Google_Sub.
        $_SESSION['pending_google_link'] = [
            'user_id' => (int)$userByEmail['Ma_Nguoi_Dung'],
            'sub'     => $sub,
            'email'   => $email,
            'name'    => $name,
            'picture' => $pic,
            'expires' => time() + 300,
        ];
        return [
            'status'  => 'link_required',
            'user_id' => (int)$userByEmail['Ma_Nguoi_Dung'],
            'role'    => (string)($userByEmail['Vai_Tro'] ?? ''),
            'message' => 'Email này đã có tài khoản trên hệ thống. Vui lòng nhập mật khẩu hiện tại để liên kết an toàn với Google.',
        ];
    }

    // 3. Người dùng mới lần đầu: tạo tài khoản mới với Vai_Tro = 'customer' (tuyệt đối không tự nâng quyền)
    $randomPassHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    try {
        $ins = $db->prepare("
            INSERT INTO NGUOIDUNG (Ho_Ten, Email, Google_Sub, Auth_Provider, Mat_Khau_Hash, Vai_Tro, Anh_Dai_Dien, Trang_Thai)
            VALUES (:ten, :email, :sub, 'google', :pw, 'customer', :pic, 'active')
        ");
        $ins->execute([
            ':ten'   => $name !== '' ? $name : explode('@', $email)[0],
            ':email' => $email,
            ':sub'   => $sub,
            ':pw'    => $randomPassHash,
            ':pic'   => $pic !== '' ? $pic : null,
        ]);
        $newUid = (int)$db->lastInsertId();
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            boLogGoogleOAuthDiagnostic('new_user_duplicate_race', 0);
            return [
                'status'  => 'link_conflict',
                'message' => 'Tài khoản Google hoặc email này vừa được đăng ký song song. Vui lòng thử đăng nhập lại.',
            ];
        }
        throw $e;
    }

    $newUser = [
        'Ma_Nguoi_Dung'        => $newUid,
        'Ho_Ten'               => $name !== '' ? $name : explode('@', $email)[0],
        'Email'                => $email,
        'Ten_Dang_Nhap'        => '',
        'Mat_Khau_Hash'        => $randomPassHash,
        'Vai_Tro'              => 'customer',
        'Trang_Thai'           => 'active',
        'Google_Sub'           => $sub,
        'Auth_Provider'        => 'google',
        'Bat_Buoc_Doi_Mat_Khau' => 0,
    ];
    loginUser($newUser);
    return ['status' => 'logged_in', 'is_new_user' => true, 'user' => $newUser, 'message' => 'Đăng ký & đăng nhập bằng Google thành công.'];
}

/**
 * Hoàn tất liên kết tài khoản hiện có sau khi người dùng xác nhận đúng mật khẩu nội bộ.
 * Bảo vệ chống race condition & chiếm đoạt bằng khóa hàng `FOR UPDATE`, kiểm tra chéo `Google_Sub`,
 * chặn tài khoản khóa/chưa hợp lệ và bắt sạch `SQLSTATE 23000` (OAUTH-GAP-08).
 */
function confirmGoogleAccountLinkWithPassword(PDO $db, string $passwordInput): array
{
    $pending = $_SESSION['pending_google_link'] ?? null;
    if (!is_array($pending) || time() > (int)($pending['expires'] ?? 0)) {
        unset($_SESSION['pending_google_link']);
        return ['ok' => false, 'reason' => 'link_session_expired', 'message' => 'Phiên liên kết Google đã hết hạn. Vui lòng thử lại.'];
    }

    $uid        = (int)($pending['user_id'] ?? 0);
    $pendingSub = trim((string)($pending['sub'] ?? ''));
    if ($uid <= 0 || $pendingSub === '') {
        unset($_SESSION['pending_google_link']);
        return ['ok' => false, 'reason' => 'invalid_link_session', 'message' => 'Phiên liên kết Google không hợp lệ. Vui lòng thử lại.'];
    }

    $selectCols = boBuildGoogleUserSelectColumns($db);
    $startedTx  = !$db->inTransaction();

    try {
        if ($startedTx) {
            $db->beginTransaction();
        }

        // Khóa hàng người dùng đích FOR UPDATE để chống race condition liên kết song song
        $st = $db->prepare("SELECT {$selectCols} FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE");
        $st->execute([':uid' => $uid]);
        $user = $st->fetch(PDO::FETCH_ASSOC);

        if (!$user || ($user['Trang_Thai'] ?? '') !== 'active') {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($_SESSION['pending_google_link']);
            return ['ok' => false, 'reason' => 'account_unavailable', 'message' => 'Tài khoản không khả dụng hoặc đang bị khóa, không thể liên kết.'];
        }

        if (function_exists('isTestLocalLoginBlocked') && isTestLocalLoginBlocked((string)$user['Email'])) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($_SESSION['pending_google_link']);
            return ['ok' => false, 'reason' => 'test_account_blocked', 'message' => 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.'];
        }

        // Từ chối nếu tài khoản đích ĐÃ có Google_Sub KHÁC
        $existingSub = trim((string)($user['Google_Sub'] ?? ''));
        if ($existingSub !== '' && !hash_equals($existingSub, $pendingSub)) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($_SESSION['pending_google_link']);
            return ['ok' => false, 'reason' => 'already_linked_other_google', 'message' => 'Tài khoản này đã liên kết với một tài khoản Google khác.'];
        }

        // Kiểm tra Google_Sub có đang thuộc về một người dùng KHÁC không (khóa FOR UPDATE chống race)
        $stOther = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE Google_Sub = :sub AND Ma_Nguoi_Dung <> :uid LIMIT 1 FOR UPDATE');
        $stOther->execute([':sub' => $pendingSub, ':uid' => $uid]);
        if ($stOther->fetchColumn()) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($_SESSION['pending_google_link']);
            return ['ok' => false, 'reason' => 'google_sub_already_used', 'message' => 'Tài khoản Google này đã được liên kết với một tài khoản khác.'];
        }

        // Chặn liên kết qua mật khẩu nếu tài khoản chưa có mật khẩu nội bộ hợp lệ (ví dụ tài khoản google-only chưa đặt mật khẩu)
        $storedHash = (string)($user['Mat_Khau_Hash'] ?? '');
        if ($storedHash === '' || ($user['Auth_Provider'] ?? 'local') === 'google') {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($_SESSION['pending_google_link']);
            return ['ok' => false, 'reason' => 'account_unverified_local_password', 'message' => 'Tài khoản đích chưa có mật khẩu nội bộ hợp lệ để xác nhận liên kết.'];
        }

        if (!verifyPassword($passwordInput, $storedHash)) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'reason' => 'wrong_password', 'message' => 'Mật khẩu xác nhận không đúng. Không thể liên kết tài khoản Google.'];
        }

        $newProvider = 'both';
        $upd = $db->prepare("
            UPDATE NGUOIDUNG
            SET Google_Sub    = :sub,
                Auth_Provider = :prov,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Nguoi_Dung = :uid
              AND Trang_Thai = 'active'
              AND (Google_Sub IS NULL OR Google_Sub = '' OR Google_Sub = :sub_chk)
        ");
        $upd->execute([
            ':sub'     => $pendingSub,
            ':prov'    => $newProvider,
            ':uid'     => $uid,
            ':sub_chk' => $pendingSub,
        ]);

        if ($upd->rowCount() !== 1 && $existingSub !== $pendingSub) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($_SESSION['pending_google_link']);
            return ['ok' => false, 'reason' => 'google_sub_conflict', 'message' => 'Không thể hoàn tất liên kết do xung đột trạng thái tài khoản. Vui lòng thử lại.'];
        }

        if ($startedTx && $db->inTransaction()) {
            $db->commit();
        }
    } catch (PDOException $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        unset($_SESSION['pending_google_link']);
        if ((string)$e->getCode() === '23000') {
            boLogGoogleOAuthDiagnostic('link_duplicate_google_sub_23000', 0);
            return [
                'ok'      => false,
                'reason'  => 'google_sub_conflict',
                'message' => 'Tài khoản Google này đã được liên kết với một tài khoản khác (trùng định danh Google).',
            ];
        }
        throw $e;
    }

    $user['Google_Sub']    = $pendingSub;
    $user['Auth_Provider'] = $newProvider;

    unset($_SESSION['pending_google_link']);
    loginUser($user);
    $_SESSION['bo_last_activity'] = time();

    try {
        $db->prepare('UPDATE NGUOIDUNG SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = :uid')
           ->execute([':uid' => $uid]);
    } catch (Throwable $e) {
        // An toàn nếu cột chưa tồn tại trên môi trường cũ
    }

    if (function_exists('boLogSecurityAudit')) {
        $masked = function_exists('boMaskEmailForAudit')
            ? boMaskEmailForAudit((string)$user['Email'])
            : '(masked)';
        boLogSecurityAudit(
            $db,
            'google_oauth_link_confirmed',
            'info',
            $uid,
            (string)($user['Vai_Tro'] ?? ''),
            'Xác nhận mật khẩu và liên kết tài khoản Google thành công cho ' . $masked
        );
    }

    return ['ok' => true, 'user' => $user, 'message' => 'Liên kết tài khoản Google và đăng nhập thành công.'];
}
