<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-oauth.php';

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
}

if (isLoggedIn()) {
    if (function_exists('isForcePasswordChangeRequired') && isForcePasswordChangeRequired()) {
        header('Location: ' . BASE_URL . 'ho-so.php?force_pw=1');
        exit;
    }
    header('Location: ' . BASE_URL . ((isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php'));
    exit;
}

if (!isGoogleOAuthConfigured()) {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(null, 'google_oauth_login_failed', 'warning', null, null, 'Khởi tạo Google OAuth bị từ chối: chưa cấu hình Client ID / Client Secret ngoài webroot.');
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=not_configured');
    exit;
}

$redirect = sanitizeGoogleOAuthRedirect((string)($_GET['redirect'] ?? ''));

$authUrl = buildGoogleAuthorizationUrl($redirect);
header('Location: ' . $authUrl);
exit;
