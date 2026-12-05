<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-oauth.php';

if (!isGoogleOAuthConfigured()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=not_configured');
    exit;
}

if (!empty($_GET['error'])) {
    $_SESSION['oauth_flash_error'] = 'Bạn đã hủy đăng nhập bằng Google hoặc Google từ chối cấp quyền.';
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=cancelled');
    exit;
}

$state = isset($_GET['state']) ? (string)$_GET['state'] : null;
$code  = trim((string)($_GET['code'] ?? ''));

if (!verifyGoogleOAuthState($state) || $code === '') {
    $_SESSION['oauth_flash_error'] = 'Phiên xác thực Google không hợp lệ hoặc đã hết hạn (CSRF state mismatch). Vui lòng thử lại.';
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=invalid_state');
    exit;
}

$config   = getGoogleOAuthConfig();
$tokenRes = exchangeGoogleCodeForTokens($code, $config);
if (empty($tokenRes['ok'])) {
    $_SESSION['oauth_flash_error'] = (string)($tokenRes['message'] ?? 'Không thể trao đổi mã xác thực với Google.');
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=token_exchange');
    exit;
}

$profileRes = verifyAndDecodeGoogleProfile($tokenRes['tokens'], $config);
if (empty($profileRes['ok'])) {
    $_SESSION['oauth_flash_error'] = (string)($profileRes['message'] ?? 'Không thể xác minh tài khoản Google.');
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=verify_failed');
    exit;
}

$db  = (new Database())->getConnection();
$res = processGoogleAuthenticatedProfile($db, $profileRes['profile']);

if (($res['status'] ?? '') === 'logged_in' && isLoggedIn()) {
    $redirectAfter = sanitizeGoogleOAuthRedirect((string)($_SESSION['google_oauth_redirect'] ?? ''));
    unset($_SESSION['google_oauth_redirect']);
    if ($redirectAfter === '') {
        $redirectAfter = (isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php';
    }
    header('Location: ' . BASE_URL . $redirectAfter);
    exit;
}

if (($res['status'] ?? '') === 'link_required') {
    header('Location: ' . BASE_URL . 'dang-nhap.php?google_link=1');
    exit;
}

$_SESSION['oauth_flash_error'] = (string)($res['message'] ?? 'Không thể đăng nhập bằng Google.');
header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=account_locked');
exit;
