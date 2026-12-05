<?php
/**
 * includes/auth.php
 * Session keys: UserId, UserName, UserEmail, UserRole
 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }

function computeAuthPasswordFingerprint(string $passwordHash): string {
    if ($passwordHash === '') {
        return '';
    }
    return hash('sha256', 'bo_auth_pwd_v1|' . $passwordHash);
}

function isTestLocalEmail(string $email): bool {
    $normalized = strtolower(trim($email));
    return $normalized !== '' && str_ends_with($normalized, '@test.local');
}

/**
 * [BC166 SEC-02] Reads non-secret runtime environment flags (APP_ENV, VNPAY_ALLOW_PRODUCTION)
 * from outside-webroot storage_secure_config/vnpay_merchant.local.env and process env.
 * Fail-closed: missing or unrecognized APP_ENV defaults to 'production'.
 *
 * @param array<string, mixed>|null $override Optional override for deterministic testing.
 * @return array{app_env: string, vnpay_allow_production: bool}
 */
function getAuthSecurityRuntimeFlags(?array $override = null): array {
    $fileAppEnv = '';
    $fileAllowProd = false;

    $secPath = dirname(__DIR__, 2) . '/storage_secure_config/vnpay_merchant.local.env';
    if (is_file($secPath) && is_readable($secPath)) {
        $lines = @file($secPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k === 'APP_ENV' && $v !== '') {
                    $fileAppEnv = strtolower($v);
                } elseif ($k === 'VNPAY_ALLOW_PRODUCTION') {
                    $fileAllowProd = ($v === '1' || strtolower($v) === 'true');
                }
            }
        }
    }

    $envAppEnvRaw = getenv('APP_ENV');
    $envAppEnv = ($envAppEnvRaw !== false && trim((string)$envAppEnvRaw) !== '')
        ? strtolower(trim((string)$envAppEnvRaw))
        : (isset($_ENV['APP_ENV']) && trim((string)$_ENV['APP_ENV']) !== '' ? strtolower(trim((string)$_ENV['APP_ENV'])) : '');

    $envAllowProdRaw = getenv('VNPAY_ALLOW_PRODUCTION');
    if ($envAllowProdRaw === false && isset($_ENV['VNPAY_ALLOW_PRODUCTION'])) {
        $envAllowProdRaw = (string)$_ENV['VNPAY_ALLOW_PRODUCTION'];
    }
    $envAllowProd = ($envAllowProdRaw !== false && (trim((string)$envAllowProdRaw) === '1' || strtolower(trim((string)$envAllowProdRaw)) === 'true'));

    if ($override !== null) {
        if (array_key_exists('APP_ENV', $override)) {
            $appEnv = strtolower(trim((string)$override['APP_ENV']));
        } elseif (array_key_exists('app_env', $override)) {
            $appEnv = strtolower(trim((string)$override['app_env']));
        } else {
            $appEnv = $envAppEnv !== '' ? $envAppEnv : ($fileAppEnv !== '' ? $fileAppEnv : 'production');
        }

        if (array_key_exists('VNPAY_ALLOW_PRODUCTION', $override)) {
            $raw = $override['VNPAY_ALLOW_PRODUCTION'];
            $allowProd = ($raw === true || $raw === 1 || $raw === '1' || strtolower(trim((string)$raw)) === 'true');
        } elseif (array_key_exists('vnpay_allow_production', $override)) {
            $raw = $override['vnpay_allow_production'];
            $allowProd = ($raw === true || $raw === 1 || $raw === '1' || strtolower(trim((string)$raw)) === 'true');
        } else {
            $allowProd = ($fileAllowProd || $envAllowProd);
        }
    } else {
        // Fail-closed precedence: if either source explicitly sets production or VNPAY_ALLOW_PRODUCTION=1, enforce production guard
        if ($envAppEnv === 'production' || $envAppEnv === 'prod' || $fileAppEnv === 'production' || $fileAppEnv === 'prod') {
            $appEnv = 'production';
        } elseif ($envAppEnv !== '') {
            $appEnv = $envAppEnv;
        } elseif ($fileAppEnv !== '') {
            $appEnv = $fileAppEnv;
        } else {
            $appEnv = 'production';
        }
        $allowProd = ($fileAllowProd || $envAllowProd);
    }

    if ($appEnv === '') {
        $appEnv = 'production';
    }

    return [
        'app_env'                => $appEnv,
        'vnpay_allow_production' => $allowProd,
    ];
}

/**
 * [BC166 SEC-02] Fail-closed guard: @test.local accounts are strictly allowed ONLY in explicit
 * local/dev mode (APP_ENV in {local, development, dev}) AND VNPAY_ALLOW_PRODUCTION == 0.
 * Whenever VNPAY_ALLOW_PRODUCTION == 1 or APP_ENV == 'production' (or unknown/unset), returns true (BLOCKED).
 */
function shouldBlockTestLocalAccounts(?array $override = null): bool {
    $flags = getAuthSecurityRuntimeFlags($override);
    if (!empty($flags['vnpay_allow_production'])) {
        return true;
    }
    return !in_array($flags['app_env'], ['local', 'development', 'dev'], true);
}

function isTestLocalLoginBlocked(string $email, ?array $override = null): bool {
    if (!isTestLocalEmail($email)) {
        return false;
    }
    return shouldBlockTestLocalAccounts($override);
}

function invalidateCurrentSession(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

function resolveUserPasswordFingerprint(int $uid, ?string $knownHash = null): string {
    if ($knownHash !== null && $knownHash !== '') {
        return computeAuthPasswordFingerprint($knownHash);
    }
    if ($uid > 0 && class_exists('Database')) {
        try {
            $db = (new Database())->getConnection();
            $st = $db->prepare('SELECT Mat_Khau_Hash FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :id LIMIT 1');
            $st->execute([':id' => $uid]);
            $hashVal = (string)($st->fetchColumn() ?: '');
            if ($hashVal !== '') {
                return computeAuthPasswordFingerprint($hashVal);
            }
        } catch (Throwable $e) {
            // Không làm gián đoạn nếu DB tạm thời chưa sẵn sàng
        }
    }
    return '';
}

function syncCurrentSessionWithDatabase(bool $force = false): void {
    static $syncedForUid = null;
    $uid = (int)($_SESSION['UserId'] ?? 0);
    if ($uid <= 0 || (!$force && $syncedForUid === $uid) || !class_exists('Database')) {
        return;
    }
    $syncedForUid = $uid;
    try {
        $db = (new Database())->getConnection();
        $st = $db->prepare('SELECT Ho_Ten, Email, Vai_Tro, Trang_Thai, Mat_Khau_Hash FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :id LIMIT 1');
        $st->execute([':id' => $uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $syncedForUid = null;
            invalidateCurrentSession();
            return;
        }
        if (($row['Trang_Thai'] ?? '') !== 'active') {
            $syncedForUid = null;
            invalidateCurrentSession();
            return;
        }
        $dbEmail = (string)($row['Email'] ?? ($_SESSION['UserEmail'] ?? ''));
        if (isTestLocalLoginBlocked($dbEmail)) {
            $syncedForUid = null;
            invalidateCurrentSession();
            return;
        }
        $dbPwdFp = computeAuthPasswordFingerprint((string)($row['Mat_Khau_Hash'] ?? ''));
        $sessPwdFp = $_SESSION['AuthPwdFp'] ?? null;
        if (is_string($sessPwdFp) && $sessPwdFp !== '') {
            if ($dbPwdFp === '' || !hash_equals($sessPwdFp, $dbPwdFp)) {
                // [BC166 SEC-01] Password changed since session issuance -> invalidate prior session immediately
                $syncedForUid = null;
                invalidateCurrentSession();
                return;
            }
        } elseif (PHP_SAPI !== 'cli') {
            // Fail-closed in web runtime: sessions without valid AuthPwdFp must re-authenticate
            $syncedForUid = null;
            invalidateCurrentSession();
            return;
        }
        $_SESSION['UserRole']  = $row['Vai_Tro'];
        $_SESSION['vai_tro']   = $row['Vai_Tro'];
        $_SESSION['UserName']  = $row['Ho_Ten'];
        $_SESSION['ho_ten']    = $row['Ho_Ten'];
        $_SESSION['UserEmail'] = $dbEmail;
    } catch (Throwable $e) {
        // Không làm gián đoạn nếu DB tạm thời chưa sẵn sàng
    }
}

function isLoggedIn(): bool {
    if (empty($_SESSION['UserId'])) {
        return false;
    }
    syncCurrentSessionWithDatabase();
    return !empty($_SESSION['UserId']);
}
function currentUserId(): int { return (int)($_SESSION['UserId'] ?? 0); }
function currentUserName(): string { isLoggedIn(); return $_SESSION['UserName'] ?? ''; }
function currentUserEmail(): string { return $_SESSION['UserEmail'] ?? ''; }
function currentUserRole(): string { isLoggedIn(); return $_SESSION['UserRole'] ?? ''; }

function isAdmin(): bool {
    return in_array(currentUserRole(), ['admin', 'super_admin'], true);
}

function isHotelAdmin(): bool {
    return currentUserRole() === 'hotel_admin';
}

function isOperator(): bool {
    return currentUserRole() === 'operator';
}

function canManageInventory(): bool {
    return isAdmin() || isHotelAdmin();
}

function canAccessOperations(): bool {
    return isOperator() || isAdmin();
}

function isApiOrJsonRequest(): bool {
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    $xhr    = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    return strpos($accept, 'application/json') !== false
        || $xhr === 'xmlhttprequest'
        || strpos($script, '/api-') !== false
        || strpos($script, '/api/') !== false
        || strpos($script, '/ajax/') !== false;
}

/**
 * [BC155] Trang từ chối truy cập HTTP 403 thống nhất giao diện BookingOne (hoặc JSON 403 cho API).
 * Luôn thiết lập HTTP 403 trước khi xuất nội dung; không chuyển hướng 302 để giả lập 403.
 */
function renderBookingOne403Page(string $message = 'Bạn không có quyền truy cập chức năng hoặc dữ liệu này.', string $backUrl = '', string $backLabel = ''): void {
    if (!headers_sent()) {
        http_response_code(403);
    }
    if (isApiOrJsonRequest()) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'      => false,
            'success' => false,
            'status'  => 403,
            'error'   => 'Forbidden',
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $base = defined('BASE_URL') ? BASE_URL : '/';
    $site = defined('SITE_NAME') ? SITE_NAME : 'BookingOne';
    if ($backUrl === '') {
        if (isAdmin() || isHotelAdmin() || isOperator()) {
            $backUrl   = $base . 'admin/index.php';
            $backLabel = 'Quay về Bảng điều khiển Quản trị';
        } elseif (isLoggedIn()) {
            $backUrl   = $base . 'index.php';
            $backLabel = 'Quay về Trang chủ Khách hàng';
        } else {
            $backUrl   = $base . 'dang-nhap.php';
            $backLabel = 'Đến trang Đăng nhập';
        }
    } elseif ($backLabel === '') {
        $backLabel = 'Quay lại';
    }

    $safeMsg   = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeUrl   = htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8');
    $safeLbl   = htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8');
    $safeSite  = htmlspecialchars($site, ENT_QUOTES, 'UTF-8');
    $homeUrl   = htmlspecialchars($base . 'index.php', ENT_QUOTES, 'UTF-8');

    echo <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>403 – Không có quyền truy cập | {$safeSite}</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:linear-gradient(135deg,#f1f5f9 0%,#e0f2fe 100%);font-family:Inter,"Segoe UI",Arial,sans-serif;color:#0f172a}
  .bo-err-card{width:100%;max-width:520px;background:#fff;border:1px solid #cbd5e1;border-radius:18px;padding:34px 30px;box-shadow:0 18px 42px rgba(15,23,42,.08);text-align:center}
  .bo-err-brand{display:inline-flex;align-items:center;gap:10px;text-decoration:none;color:#0f172a;font-weight:800;font-size:20px;margin-bottom:18px}
  .bo-err-badge{display:inline-block;padding:5px 14px;border-radius:999px;background:#fee2e2;color:#b91c1c;font-size:12.5px;font-weight:800;letter-spacing:.04em;margin-bottom:12px}
  .bo-err-title{margin:0 0 10px;font-size:23px;font-weight:800;color:#0f172a}
  .bo-err-msg{margin:0 0 22px;font-size:14.2px;line-height:1.6;color:#475569;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px}
  .bo-err-actions{display:flex;gap:10px;justify-content:center;flex-wrap:wrap}
  .bo-btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 18px;border-radius:10px;font-size:13.5px;font-weight:700;text-decoration:none;transition:opacity .15s}
  .bo-btn-primary{background:#0194f3;color:#fff}
  .bo-btn-outline{background:#fff;color:#334155;border:1.5px solid #cbd5e1}
  .bo-btn:hover{opacity:.9}
</style>
</head>
<body>
  <main class="bo-err-card" role="main">
    <a class="bo-err-brand" href="{$homeUrl}">
      <svg width="34" height="34" viewBox="0 0 64 64" aria-hidden="true">
        <rect width="64" height="64" rx="14" fill="#0194f3"/>
        <text x="32" y="44" font-family="Arial" font-size="34" font-weight="bold" text-anchor="middle" fill="#ffffff">B</text>
      </svg>
      <span>{$safeSite}</span>
    </a>
    <div><span class="bo-err-badge">HTTP 403 FORBIDDEN</span></div>
    <h1 class="bo-err-title">Không có quyền truy cập</h1>
    <p class="bo-err-msg">{$safeMsg}</p>
    <div class="bo-err-actions">
      <a class="bo-btn bo-btn-primary" href="{$safeUrl}">{$safeLbl}</a>
      <a class="bo-btn bo-btn-outline" href="{$homeUrl}">Về Trang chủ</a>
    </div>
  </main>
</body>
</html>
HTML;
    exit;
}

function requireOperatorOrAdmin(): void {
    if (!isLoggedIn()) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' || isApiOrJsonRequest()) {
            http_response_code(401);
            echo 'Vui lòng đăng nhập để thực hiện thao tác vận hành.';
            exit;
        }
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }
    if (!canAccessOperations()) {
        renderBookingOne403Page('Bạn không có quyền truy cập chức năng vận hành (yêu cầu tài khoản Nhân viên vận hành hoặc Quản trị viên).');
    }
}

function requireInventoryManager(): void {
    if (!isLoggedIn()) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' || isApiOrJsonRequest()) {
            http_response_code(401);
            echo 'Vui lòng đăng nhập để thực hiện thao tác quản lý tồn phòng.';
            exit;
        }
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }
    if (!canManageInventory()) {
        renderBookingOne403Page('Bạn không có quyền truy cập chức năng quản lý khách sạn, giá và lịch tồn phòng (yêu cầu tài khoản Đối tác khách sạn hoặc Quản trị viên).');
    }
}

function generateCsrfToken(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(?string $token): bool {
    if (empty($_SESSION['csrf_token']) || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function requireLogin(string $redirect = ''): void {
    if (!isLoggedIn()) {
        if ($redirect === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $redirect = $scheme . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
        }
        header('Location: ' . BASE_URL . 'dang-nhap.php?redirect=' . urlencode($redirect));
        exit;
    }
}

function requireAdmin(): void {
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }
    if (!isAdmin()) {
        header('Location: ' . BASE_URL . 'index.php');
        exit;
    }
}

function requireAdminStrict(): void {
    if (!isLoggedIn()) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' || isApiOrJsonRequest()) {
            http_response_code(401);
            echo 'Vui lòng đăng nhập.';
            exit;
        }
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }
    if (!isAdmin()) {
        renderBookingOne403Page('Bạn không có quyền Quản trị viên Tổng (Admin) để truy cập chức năng này.');
    }
}

function loginUser(array $user): void {
    $email = (string)($user['Email'] ?? '');
    if (isTestLocalLoginBlocked($email)) {
        invalidateCurrentSession();
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    $uid = (int)($user['Ma_Nguoi_Dung'] ?? 0);
    $knownHash = (isset($user['Mat_Khau_Hash']) && is_string($user['Mat_Khau_Hash'])) ? $user['Mat_Khau_Hash'] : null;
    $pwdFp = resolveUserPasswordFingerprint($uid, $knownHash);

    $_SESSION['UserId']              = $user['Ma_Nguoi_Dung'];
    $_SESSION['UserName']            = $user['Ho_Ten'];
    $_SESSION['UserEmail']           = $email;
    $_SESSION['UserRole']            = $user['Vai_Tro'];
    // Alias cho navbar cũ
    $_SESSION['user_id']             = $user['Ma_Nguoi_Dung'];
    $_SESSION['ho_ten']              = $user['Ho_Ten'];
    $_SESSION['vai_tro']             = $user['Vai_Tro'];
    // [BC166 SEC-01] Non-secret password hash fingerprint to invalidate prior sessions on password change
    $_SESSION['AuthPwdFp']           = $pwdFp;
    $_SESSION['AuthSessionIssuedAt'] = time();
    // Rotate CSRF token on authentication boundary
    $_SESSION['csrf_token']          = bin2hex(random_bytes(32));
}

/**
 * [BC166 SEC-01] Refreshes the active session immediately after the logged-in user changes their password:
 * - Rotates session ID via session_regenerate_id(true)
 * - Updates AuthPwdFp to the new password hash fingerprint (all prior/other sessions holding old AuthPwdFp become invalid)
 * - Rotates CSRF token while preserving authenticated user identity & RBAC role.
 */
function refreshSessionAfterPasswordChange(string $newPasswordHash, bool $rotateCsrf = true): void {
    if (empty($_SESSION['UserId'])) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    $_SESSION['AuthPwdFp']           = computeAuthPasswordFingerprint($newPasswordHash);
    $_SESSION['AuthSessionIssuedAt'] = time();
    if ($rotateCsrf) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function logoutUser(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function verifyPassword(string $input, string $stored): bool {
    if ($input === '' || $stored === '') {
        return false;
    }
    return password_verify($input, $stored);
}
