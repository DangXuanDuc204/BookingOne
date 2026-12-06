<?php
/**
 * booking_khach_san/config/google-oauth.php
 * [BC173 GATE 30/37] Outside-webroot Google OAuth 2.0 configuration bridge.
 *
 * Ensures GOOGLE_OAUTH_CLIENT_ID, GOOGLE_OAUTH_CLIENT_SECRET, and GOOGLE_OAUTH_REDIRECT_URI
 * are loaded from outside-webroot `config_secrets/app_secrets.local.env` via `config/env-loader.php`.
 * Works seamlessly alongside `includes/google-oauth.php` without duplicating business logic.
 */

require_once __DIR__ . '/env-loader.php';

if (!function_exists('boGetGoogleOAuthEnvConfig')) {
    /**
     * Return Google OAuth 2.0 runtime settings resolved from outside-webroot env.
     *
     * @return array<string, string>
     */
    function boGetGoogleOAuthEnvConfig(): array
    {
        $clientId     = boEnv('GOOGLE_OAUTH_CLIENT_ID', boEnv('GOOGLE_CLIENT_ID', ''));
        $clientSecret = boEnv('GOOGLE_OAUTH_CLIENT_SECRET', boEnv('GOOGLE_CLIENT_SECRET', ''));
        $redirectUri  = boEnv('GOOGLE_OAUTH_REDIRECT_URI', boEnv('GOOGLE_REDIRECT_URI', ''));

        if ($redirectUri === '' && defined('BASE_URL')) {
            $redirectUri = BASE_URL . 'google-callback.php';
        }

        return [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri'  => $redirectUri,
            'auth_url'      => boEnv('GOOGLE_OAUTH_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
            'token_url'     => boEnv('GOOGLE_OAUTH_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
            'tokeninfo_url' => boEnv('GOOGLE_OAUTH_TOKENINFO_URL', 'https://oauth2.googleapis.com/tokeninfo'),
            'userinfo_url'  => boEnv('GOOGLE_OAUTH_USERINFO_URL', 'https://openidconnect.googleapis.com/v1/userinfo'),
        ];
    }
}

if (!function_exists('boIsGoogleOAuthEnvConfigured')) {
    function boIsGoogleOAuthEnvConfigured(): bool
    {
        $cfg = boGetGoogleOAuthEnvConfig();
        return $cfg['client_id'] !== '' && $cfg['client_secret'] !== '' && $cfg['redirect_uri'] !== '';
    }
}
