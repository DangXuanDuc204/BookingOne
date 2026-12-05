<?php
require_once __DIR__ . '/booking_khach_san/config/config.php';
require_once __DIR__ . '/booking_khach_san/includes/google-oauth.php';

$cfg = getGoogleOAuthConfig();
echo 'client_id=' . $cfg['client_id'] . PHP_EOL;
echo 'redirect_uri=' . $cfg['redirect_uri'] . PHP_EOL;
echo 'secret_set=' . ($cfg['client_secret'] !== '' ? 'true' : 'false') . PHP_EOL;
echo 'isGoogleOAuthConfigured=' . (isGoogleOAuthConfigured() ? 'true' : 'false') . PHP_EOL;
