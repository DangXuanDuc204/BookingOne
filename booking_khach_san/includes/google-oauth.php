<?php
/**
 * includes/google-oauth.php
 * Xác thực Google OAuth 2.0 (Authorization Code Flow) cho BookingOne.
 *
 * Bảo mật:
 * - Không hardcode Client ID / Client Secret (đọc từ biến môi trường hoặc .env).
 * - Kiểm tra `state` chống CSRF bằng hash_equals và hủy ngay sau 1 lần dùng.
 * - Xác minh `id_token` (aud, iss, exp, sub, email, email_verified) hoặc endpoint OpenID UserInfo của Google.
 * - Không tự chiếm quyền tài khoản hiện có chỉ vì trùng email (bắt buộc xác nhận mật khẩu tài khoản gốc).
 * - Tài khoản mới qua Google luôn có Vai_Tro = 'customer', chống session fixation qua loginUser().
 */

const GOOGLE_AUTH_ENDPOINT     = 'https://accounts.google.com/o/oauth2/v2/auth';
const GOOGLE_TOKEN_ENDPOINT    = 'https://oauth2.googleapis.com/token';
const GOOGLE_TOKENINFO_URL     = 'https://oauth2.googleapis.com/tokeninfo';
const GOOGLE_USERINFO_ENDPOINT = 'https://openidconnect.googleapis.com/v1/userinfo';

/**
 * Nạp biến môi trường từ file .env (nếu tồn tại) mà không ghi đè biến đã có.
 */
function loadGoogleOAuthEnvFiles(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $candidates = [
        dirname(__DIR__) . '/.env',
        dirname(__DIR__, 2) . '/.env',
    ];
    foreach ($candidates as $envPath) {
        if (!is_file($envPath) || !is_readable($envPath)) {
            continue;
        }
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k !== '' && getenv($k) === false && !isset($_ENV[$k])) {
                $_ENV[$k] = $v;
                putenv($k . '=' . $v);
            }
        }
    }
}

/**
 * Lấy cấu hình Google OAuth 2.0 từ môi trường / .env.
 */
function getGoogleOAuthConfig(): array
{
    loadGoogleOAuthEnvFiles();

    $clientId     = trim((string)(getenv('GOOGLE_OAUTH_CLIENT_ID') ?: ($_ENV['GOOGLE_OAUTH_CLIENT_ID'] ?? (getenv('GOOGLE_CLIENT_ID') ?: ($_ENV['GOOGLE_CLIENT_ID'] ?? '')))));
    $clientSecret = trim((string)(getenv('GOOGLE_OAUTH_CLIENT_SECRET') ?: ($_ENV['GOOGLE_OAUTH_CLIENT_SECRET'] ?? (getenv('GOOGLE_CLIENT_SECRET') ?: ($_ENV['GOOGLE_CLIENT_SECRET'] ?? '')))));
    $redirectUri  = trim((string)(getenv('GOOGLE_OAUTH_REDIRECT_URI') ?: ($_ENV['GOOGLE_OAUTH_REDIRECT_URI'] ?? (getenv('GOOGLE_REDIRECT_URI') ?: ($_ENV['GOOGLE_REDIRECT_URI'] ?? '')))));
    if ($redirectUri === '' && defined('BASE_URL')) {
        $redirectUri = BASE_URL . 'google-callback.php';
    }

    return [
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => $redirectUri,
        'auth_url'      => trim((string)(getenv('GOOGLE_OAUTH_AUTH_URL') ?: GOOGLE_AUTH_ENDPOINT)),
        'token_url'     => trim((string)(getenv('GOOGLE_OAUTH_TOKEN_URL') ?: GOOGLE_TOKEN_ENDPOINT)),
        'tokeninfo_url' => trim((string)(getenv('GOOGLE_OAUTH_TOKENINFO_URL') ?: GOOGLE_TOKENINFO_URL)),
        'userinfo_url'  => trim((string)(getenv('GOOGLE_OAUTH_USERINFO_URL') ?: GOOGLE_USERINFO_ENDPOINT)),
    ];
}

function isGoogleOAuthConfigured(): bool
{
    $cfg = getGoogleOAuthConfig();
    return $cfg['client_id'] !== '' && $cfg['client_secret'] !== '' && $cfg['redirect_uri'] !== '';
}

/**
 * Chuẩn hóa URL chuyển hướng nội bộ sau đăng nhập Google, chống Open Redirect.
 */
function sanitizeGoogleOAuthRedirect(string $redirect): string
{
    $redirect = trim(str_replace(["\r", "\n", "\0"], '', $redirect));
    if ($redirect === '') {
        return '';
    }
    if (defined('BASE_URL') && BASE_URL !== '' && str_starts_with($redirect, BASE_URL)) {
        $redirect = substr($redirect, strlen(BASE_URL));
    }
    if ($redirect === '' || str_contains($redirect, '://') || str_starts_with($redirect, '//')) {
        return '';
    }
    return ltrim($redirect, '/');
}

/**
 * Sinh `state` CSRF an toàn và trả về URL chuyển hướng sang Google OAuth 2.0.
 */
function buildGoogleAuthorizationUrl(string $redirectAfterLogin = ''): string
{
    $cfg = getGoogleOAuthConfig();
    $state = bin2hex(random_bytes(32));
    $_SESSION['google_oauth_state']    = $state;
    $_SESSION['google_oauth_redirect'] = $redirectAfterLogin;

    $params = [
        'client_id'     => $cfg['client_id'],
        'redirect_uri'  => $cfg['redirect_uri'],
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'state'         => $state,
        'access_type'   => 'online',
        'prompt'        => 'select_account',
    ];
    return $cfg['auth_url'] . '?' . http_build_query($params);
}

/**
 * Xác minh `state` chống CSRF (single-use).
 */
function verifyGoogleOAuthState(?string $receivedState): bool
{
    $expected = $_SESSION['google_oauth_state'] ?? '';
    unset($_SESSION['google_oauth_state']);
    if (!is_string($expected) || $expected === '' || !is_string($receivedState) || $receivedState === '') {
        return false;
    }
    return hash_equals($expected, $receivedState);
}

/**
 * HTTP helper nội bộ cho OAuth token exchange & verification.
 */
function defaultGoogleOAuthHttpRequest(string $method, string $url, array $headers = [], ?string $body = null): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $respBody = curl_exec($ch);
        $status   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        curl_close($ch);
        if ($respBody === false) {
            return ['status' => 0, 'body' => '', 'error' => $err];
        }
        return ['status' => $status, 'body' => (string)$respBody, 'error' => ''];
    }

    $opts = [
        'http' => [
            'method'        => strtoupper($method),
            'header'        => implode("\r\n", $headers),
            'content'       => $body ?? '',
            'timeout'       => 12,
            'ignore_errors' => true,
        ],
    ];
    $ctx = stream_context_create($opts);
    $respBody = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return ['status' => $status, 'body' => $respBody === false ? '' : (string)$respBody, 'error' => ''];
}

/**
 * Đổi Authorization Code lấy access_token / id_token tại endpoint của Google.
 */
function exchangeGoogleCodeForTokens(string $code, array $config, ?callable $httpFn = null): array
{
    $http = $httpFn ?? 'defaultGoogleOAuthHttpRequest';
    $postBody = http_build_query([
        'code'          => $code,
        'client_id'     => $config['client_id'],
        'client_secret' => $config['client_secret'],
        'redirect_uri'  => $config['redirect_uri'],
        'grant_type'    => 'authorization_code',
    ]);

    $resp = $http(
        'POST',
        $config['token_url'],
        ['Content-Type: application/x-www-form-urlencoded'],
        $postBody
    );

    if (($resp['status'] ?? 0) !== 200) {
        return ['ok' => false, 'reason' => 'token_exchange_failed', 'message' => 'Không thể trao đổi mã xác thực với Google.'];
    }
    $data = json_decode((string)($resp['body'] ?? ''), true);
    if (!is_array($data) || (empty($data['id_token']) && empty($data['access_token']))) {
        return ['ok' => false, 'reason' => 'invalid_token_response', 'message' => 'Phản hồi token từ Google không hợp lệ.'];
    }
    return ['ok' => true, 'tokens' => $data];
}

/**
 * Xác minh Google ID Token (aud, iss, exp, sub, email, email_verified) hoặc endpoint UserInfo.
 */
function verifyAndDecodeGoogleProfile(array $tokens, array $config, ?callable $httpFn = null): array
{
    $http = $httpFn ?? 'defaultGoogleOAuthHttpRequest';
    $claims = null;

    if (!empty($tokens['id_token'])) {
        $url = $config['tokeninfo_url'] . '?id_token=' . urlencode((string)$tokens['id_token']);
        $resp = $http('GET', $url, [], null);
        if (($resp['status'] ?? 0) !== 200) {
            return ['ok' => false, 'reason' => 'invalid_id_token', 'message' => 'ID Token Google không hợp lệ hoặc đã hết hạn.'];
        }
        $decoded = json_decode((string)($resp['body'] ?? ''), true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'reason' => 'invalid_id_token_payload', 'message' => 'Dữ liệu ID Token không hợp lệ.'];
        }
        $aud = (string)($decoded['aud'] ?? '');
        $iss = (string)($decoded['iss'] ?? '');
        $exp = (int)($decoded['exp'] ?? 0);
        if ($aud !== $config['client_id']) {
            return ['ok' => false, 'reason' => 'token_audience_mismatch', 'message' => 'ID Token không khớp với ứng dụng BookingOne.'];
        }
        if (!in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true)) {
            return ['ok' => false, 'reason' => 'invalid_token_issuer', 'message' => 'Nguồn phát hành token không hợp lệ.'];
        }
        if ($exp <= time()) {
            return ['ok' => false, 'reason' => 'token_expired', 'message' => 'Phiên xác thực Google đã hết hạn.'];
        }
        $claims = $decoded;
    } elseif (!empty($tokens['access_token'])) {
        $resp = $http(
            'GET',
            $config['userinfo_url'],
            ['Authorization: Bearer ' . (string)$tokens['access_token']],
            null
        );
        if (($resp['status'] ?? 0) !== 200) {
            return ['ok' => false, 'reason' => 'userinfo_failed', 'message' => 'Không thể xác minh thông tin tài khoản từ Google.'];
        }
        $claims = json_decode((string)($resp['body'] ?? ''), true);
    }

    if (!is_array($claims)) {
        return ['ok' => false, 'reason' => 'missing_claims', 'message' => 'Không lấy được thông tin người dùng Google.'];
    }

    $sub   = trim((string)($claims['sub'] ?? ''));
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $name  = trim((string)($claims['name'] ?? ''));
    $pic   = trim((string)($claims['picture'] ?? ''));
    $rawVerified = $claims['email_verified'] ?? false;
    $emailVerified = ($rawVerified === true || $rawVerified === 'true' || $rawVerified === 1 || $rawVerified === '1');

    if ($sub === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_google_identity', 'message' => 'Thiếu Google User ID (sub) hoặc email hợp lệ.'];
    }
    if (!$emailVerified) {
        return ['ok' => false, 'reason' => 'email_not_verified', 'message' => 'Email Google của bạn chưa được xác minh. Không thể đăng nhập.'];
    }

    return [
        'ok'      => true,
        'profile' => [
            'sub'     => $sub,
            'email'   => $email,
            'name'    => $name !== '' ? $name : explode('@', $email)[0],
            'picture' => $pic,
        ],
    ];
}

/**
 * Xử lý đăng nhập / liên kết an toàn / tạo tài khoản mới (vai trò customer) sau khi Google đã xác thực.
 */
function processGoogleAuthenticatedProfile(PDO $db, array $profile): array
{
    $sub   = (string)$profile['sub'];
    $email = strtolower(trim((string)$profile['email']));
    $name  = mb_substr((string)$profile['name'], 0, 100, 'UTF-8');
    $pic   = mb_substr((string)($profile['picture'] ?? ''), 0, 255, 'UTF-8');

    // 1. Tìm theo Google_Sub trước (an toàn nhất)
    $stSub = $db->prepare('SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Trang_Thai, Google_Sub, Auth_Provider FROM NGUOIDUNG WHERE Google_Sub = :sub LIMIT 1');
    $stSub->execute([':sub' => $sub]);
    $userBySub = $stSub->fetch(PDO::FETCH_ASSOC);

    if ($userBySub) {
        if (($userBySub['Trang_Thai'] ?? '') !== 'active') {
            return ['status' => 'account_locked', 'message' => 'Tài khoản đã bị khóa hoặc tạm ngưng.'];
        }
        loginUser($userBySub);
        return ['status' => 'logged_in', 'user' => $userBySub, 'message' => 'Đăng nhập bằng Google thành công.'];
    }

    // 2. Nếu chưa liên kết Google_Sub, kiểm tra email có tồn tại ở tài khoản nội bộ không
    $stEmail = $db->prepare('SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Trang_Thai, Google_Sub, Auth_Provider FROM NGUOIDUNG WHERE LOWER(Email) = :email LIMIT 1');
    $stEmail->execute([':email' => $email]);
    $userByEmail = $stEmail->fetch(PDO::FETCH_ASSOC);

    if ($userByEmail) {
        if (($userByEmail['Trang_Thai'] ?? '') !== 'active') {
            return ['status' => 'account_locked', 'message' => 'Tài khoản hiện tại đang bị khóa.'];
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
            'message' => 'Email này đã có tài khoản trên hệ thống. Vui lòng nhập mật khẩu hiện tại để liên kết an toàn với Google.',
        ];
    }

    // 3. Người dùng mới lần đầu: tạo tài khoản mới với Vai_Tro = 'customer' (tuyệt đối không tự nâng quyền)
    $randomPassHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    $ins = $db->prepare("
        INSERT INTO NGUOIDUNG (Ho_Ten, Email, Google_Sub, Auth_Provider, Mat_Khau_Hash, Vai_Tro, Anh_Dai_Dien, Trang_Thai)
        VALUES (:ten, :email, :sub, 'google', :pw, 'customer', :pic, 'active')
    ");
    $ins->execute([
        ':ten'   => $name,
        ':email' => $email,
        ':sub'   => $sub,
        ':pw'    => $randomPassHash,
        ':pic'   => $pic !== '' ? $pic : null,
    ]);
    $newUid = (int)$db->lastInsertId();

    $newUser = [
        'Ma_Nguoi_Dung' => $newUid,
        'Ho_Ten'        => $name,
        'Email'         => $email,
        'Vai_Tro'       => 'customer',
        'Trang_Thai'    => 'active',
        'Google_Sub'    => $sub,
        'Auth_Provider' => 'google',
    ];
    loginUser($newUser);
    return ['status' => 'logged_in', 'is_new_user' => true, 'user' => $newUser, 'message' => 'Đăng ký & đăng nhập bằng Google thành công.'];
}

/**
 * Hoàn tất liên kết tài khoản hiện có sau khi người dùng xác nhận đúng mật khẩu nội bộ.
 */
function confirmGoogleAccountLinkWithPassword(PDO $db, string $passwordInput): array
{
    $pending = $_SESSION['pending_google_link'] ?? null;
    if (!is_array($pending) || time() > (int)($pending['expires'] ?? 0)) {
        unset($_SESSION['pending_google_link']);
        return ['ok' => false, 'reason' => 'link_session_expired', 'message' => 'Phiên liên kết Google đã hết hạn. Vui lòng thử lại.'];
    }

    $uid = (int)$pending['user_id'];
    $st = $db->prepare('SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Mat_Khau_Hash, Vai_Tro, Trang_Thai, Google_Sub, Auth_Provider FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
    $st->execute([':uid' => $uid]);
    $user = $st->fetch(PDO::FETCH_ASSOC);

    if (!$user || ($user['Trang_Thai'] ?? '') !== 'active') {
        unset($_SESSION['pending_google_link']);
        return ['ok' => false, 'reason' => 'account_unavailable', 'message' => 'Tài khoản không khả dụng để liên kết.'];
    }
    if (!empty($user['Google_Sub']) && (string)$user['Google_Sub'] !== (string)$pending['sub']) {
        unset($_SESSION['pending_google_link']);
        return ['ok' => false, 'reason' => 'already_linked_other_google', 'message' => 'Tài khoản này đã liên kết với một tài khoản Google khác.'];
    }

    if (!verifyPassword($passwordInput, (string)$user['Mat_Khau_Hash'])) {
        return ['ok' => false, 'reason' => 'wrong_password', 'message' => 'Mật khẩu xác nhận không đúng. Không thể liên kết tài khoản Google.'];
    }

    $newProvider = ($user['Auth_Provider'] ?? 'local') === 'google' ? 'google' : 'both';
    $upd = $db->prepare('UPDATE NGUOIDUNG SET Google_Sub = :sub, Auth_Provider = :prov WHERE Ma_Nguoi_Dung = :uid');
    $upd->execute([
        ':sub'  => (string)$pending['sub'],
        ':prov' => $newProvider,
        ':uid'  => $uid,
    ]);

    unset($_SESSION['pending_google_link']);
    loginUser($user);
    return ['ok' => true, 'user' => $user, 'message' => 'Liên kết tài khoản Google và đăng nhập thành công.'];
}
