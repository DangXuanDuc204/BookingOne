<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-oauth.php';

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
}

$auditDb = null;
$getAuditDb = static function () use (&$auditDb): ?PDO {
    if ($auditDb instanceof PDO) {
        return $auditDb;
    }
    try {
        $auditDb = (new Database())->getConnection();
    } catch (Throwable $e) {
        $auditDb = null;
    }
    return $auditDb;
};

if (!isGoogleOAuthConfigured()) {
    clearGoogleOAuthFlowSession();
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($getAuditDb(), 'google_oauth_login_failed', 'warning', null, null, 'Callback Google OAuth gọi khi hệ thống chưa cấu hình OAuth.');
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=not_configured');
    exit;
}

// 1. Nhánh người dùng hủy hoặc Google trả về lỗi (OAUTH-GAP-04: xóa sạch state/nonce/pkce ngay lập tức)
if (!empty($_GET['error'])) {
    clearGoogleOAuthFlowSession();
    $rawErrCode = substr(preg_replace('/[^a-zA-Z0-9_.\-]/', '_', (string)$_GET['error']) ?: 'unknown', 0, 40);
    if (function_exists('boLogSecurityAudit')) {
        if ($rawErrCode === 'access_denied') {
            boLogSecurityAudit($getAuditDb(), 'google_oauth_cancelled', 'info', null, null, 'Người dùng hủy đăng nhập bằng Google (error=access_denied).');
        } else {
            boLogSecurityAudit($getAuditDb(), 'google_oauth_login_failed', 'warning', null, null, 'Google OAuth trả về lỗi callback: ' . $rawErrCode);
        }
    }
    $_SESSION['oauth_flash_error'] = 'Bạn đã hủy đăng nhập bằng Google hoặc Google từ chối cấp quyền.';
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=cancelled');
    exit;
}

// 2. Xác minh CSRF state (single-use + TTL 10 phút — OAUTH-GAP-02)
$state    = isset($_GET['state']) ? (string)$_GET['state'] : null;
$code     = trim((string)($_GET['code'] ?? ''));
$stateRes = verifyGoogleOAuthStateDetailed($state);

if (empty($stateRes['ok']) || $code === '') {
    clearGoogleOAuthFlowSession();
    $failReason = empty($stateRes['ok']) ? (string)($stateRes['reason'] ?? 'invalid_state') : 'missing_auth_code';
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($getAuditDb(), 'google_oauth_login_failed', 'warning', null, null, 'Từ chối callback Google OAuth do lỗi xác thực state/code: ' . $failReason);
    }
    if ($failReason === 'state_expired') {
        $_SESSION['oauth_flash_error'] = 'Phiên xác thực Google đã hết hạn (quá 10 phút). Vui lòng nhấn Đăng nhập bằng Google lại.';
        header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=state_expired');
    } else {
        $_SESSION['oauth_flash_error'] = 'Phiên xác thực Google không hợp lệ hoặc đã hết hạn (CSRF state mismatch). Vui lòng thử lại.';
        header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=invalid_state');
    }
    exit;
}

// 3. Tiêu hủy single-use PKCE code_verifier, OIDC nonce và redirect đích
$codeVerifier  = consumeGoogleOAuthCodeVerifier();
$expectedNonce = consumeGoogleOAuthNonce();
$savedRedirect = (string)($_SESSION['google_oauth_redirect'] ?? '');
unset($_SESSION['google_oauth_redirect']);

if ($codeVerifier === '' || $expectedNonce === '') {
    clearGoogleOAuthFlowSession();
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($getAuditDb(), 'google_oauth_login_failed', 'warning', null, null, 'Thiếu PKCE code_verifier hoặc OIDC nonce trong phiên callback.');
    }
    $_SESSION['oauth_flash_error'] = 'Phiên bảo mật Google OAuth (PKCE/nonce) không đầy đủ. Vui lòng thử lại.';
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=invalid_state');
    exit;
}

// 4. Trao đổi Authorization Code lấy tokens kèm PKCE code_verifier (OAUTH-GAP-01)
$config   = getGoogleOAuthConfig();
$tokenRes = exchangeGoogleCodeForTokens($code, $config, null, $codeVerifier);
if (empty($tokenRes['ok'])) {
    clearGoogleOAuthFlowSession();
    $tokenReason = (string)($tokenRes['reason'] ?? 'token_exchange_failed');
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($getAuditDb(), 'google_oauth_login_failed', 'warning', null, null, 'Trao đổi token Google OAuth thất bại: ' . $tokenReason);
    }
    $_SESSION['oauth_flash_error'] = (string)($tokenRes['message'] ?? 'Không thể trao đổi mã xác thực với Google.');
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=token_exchange');
    exit;
}

// 5. Xác minh ID Token (RS256 JWKS cục bộ / POST tokeninfo + aud/iss/exp/email_verified/nonce — OAUTH-GAP-05..07)
$profileRes = verifyAndDecodeGoogleProfile($tokenRes['tokens'], $config, null, $expectedNonce, true);
if (empty($profileRes['ok'])) {
    clearGoogleOAuthFlowSession();
    $verifyReason = (string)($profileRes['reason'] ?? 'verify_failed');
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($getAuditDb(), 'google_oauth_login_failed', 'warning', null, null, 'Xác minh Google ID Token thất bại: ' . $verifyReason);
    }
    $_SESSION['oauth_flash_error'] = (string)($profileRes['message'] ?? 'Không thể xác minh tài khoản Google.');
    $errSlug = ($verifyReason === 'nonce_mismatch') ? 'nonce_mismatch' : 'verify_failed';
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=' . $errSlug);
    exit;
}

// 6. Xử lý đăng nhập / liên kết an toàn / tạo mới customer (OAUTH-GAP-08 & OAUTH-GAP-10)
$db          = $getAuditDb() ?? (new Database())->getConnection();
$profile     = $profileRes['profile'];
$maskedEmail = function_exists('boMaskEmailForAudit')
    ? boMaskEmailForAudit((string)($profile['email'] ?? ''))
    : '(masked)';
$res = processGoogleAuthenticatedProfile($db, $profile);
$status = (string)($res['status'] ?? '');

if ($status === 'logged_in' && !empty($_SESSION['UserId'])) {
    $loggedUid  = currentUserId();
    $loggedRole = (string)($_SESSION['UserRole'] ?? 'customer');
    $_SESSION['bo_last_activity'] = time();

    // Cập nhật NGUOIDUNG.Lan_Dang_Nhap_Cuoi = NOW()
    if ($loggedUid > 0) {
        try {
            $db->prepare('UPDATE NGUOIDUNG SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = :uid')
               ->execute([':uid' => $loggedUid]);
        } catch (Throwable $e) {
            // An toàn nếu cột chưa có trên môi trường cũ
        }
    }

    if (function_exists('boLogSecurityAudit')) {
        $isNew  = !empty($res['is_new_user']);
        $method = (string)($profileRes['verify_method'] ?? 'oidc');
        $detail = ($isNew ? 'Đăng ký mới & đăng nhập Google thành công' : 'Đăng nhập Google thành công')
            . ' (' . $method . ') cho ' . $maskedEmail;
        boLogSecurityAudit($db, 'google_oauth_login_success', 'info', $loggedUid > 0 ? $loggedUid : null, $loggedRole !== '' ? $loggedRole : null, $detail);
    }

    // Kiểm tra bắt buộc đổi mật khẩu tạm & chặn customer chuyển hướng vào admin/*
    $redirectAfter = resolveGoogleOAuthPostLoginRedirect($savedRedirect, $loggedRole);
    header('Location: ' . BASE_URL . $redirectAfter);
    exit;
}

if ($status === 'link_required') {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'google_oauth_link_pending',
            'info',
            isset($res['user_id']) ? (int)$res['user_id'] : null,
            isset($res['role']) ? (string)$res['role'] : null,
            'Yêu cầu xác nhận mật khẩu nội bộ trước khi liên kết Google cho ' . $maskedEmail
        );
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php?google_link=1');
    exit;
}

if ($status === 'account_locked' || $status === 'test_account_blocked') {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'google_oauth_blocked_account',
            'warning',
            isset($res['user_id']) ? (int)$res['user_id'] : null,
            isset($res['role']) ? (string)$res['role'] : null,
            'Chặn đăng nhập Google (' . $status . ') cho ' . $maskedEmail
        );
    }
    $_SESSION['oauth_flash_error'] = (string)($res['message'] ?? 'Tài khoản đã bị khóa hoặc bị chặn đăng nhập.');
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=' . $status);
    exit;
}

if (function_exists('boLogSecurityAudit')) {
    boLogSecurityAudit(
        $db,
        'google_oauth_login_failed',
        'warning',
        isset($res['user_id']) ? (int)$res['user_id'] : null,
        isset($res['role']) ? (string)$res['role'] : null,
        'Đăng nhập Google thất bại (' . ($status !== '' ? $status : 'unknown') . ') cho ' . $maskedEmail
    );
}
$_SESSION['oauth_flash_error'] = (string)($res['message'] ?? 'Không thể đăng nhập bằng Google.');
$errSlug = in_array($status, ['already_linked_other_google', 'link_conflict'], true) ? $status : 'verify_failed';
header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=' . $errSlug);
exit;
