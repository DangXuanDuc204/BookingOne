<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-oauth.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . ((isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php'));
    exit;
}

if (!isGoogleOAuthConfigured()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php?oauth_error=not_configured');
    exit;
}

$redirect = sanitizeGoogleOAuthRedirect((string)($_GET['redirect'] ?? ''));

$authUrl = buildGoogleAuthorizationUrl($redirect);
header('Location: ' . $authUrl);
exit;
