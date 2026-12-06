<?php
/**
 * booking_khach_san/config/env-loader.php
 * [BC173 GATE 30/37] Shared Outside-Webroot Environment & Secrets Loader for BookingOne.
 *
 * Load precedence (existing OS/process environment variables are NEVER overwritten):
 *   1. OS / Process environment variables (Docker, systemd, Vault, web server SetEnv).
 *   2. Outside-webroot DB runtime file: storage_secure_config/db_runtime.local.env
 *      (or BOOKINGONE_DB_ENV_FILE override) — DB_* keys only (least-privilege bookingone_app).
 *   3. Outside-webroot App secrets file: config_secrets/app_secrets.local.env
 *      (or BOOKINGONE_APP_ENV_FILE / BOOKINGONE_SECRETS_DIR override) — SMTP_*, GOOGLE_OAUTH_*,
 *      BOOKINGONE_AI_INTERNAL_TOKEN, BOOKINGONE_INTERNAL_API_TOKEN, BOOKINGONE_*, and DB_* fallback.
 *   4. Outside-webroot AI token file: config_secrets/ai_internal_token.local.env
 *      (or BOOKINGONE_AI_TOKEN_ENV_FILE override) — AI internal auth token keys only.
 *   5. Secondary outside-webroot storage_secure_config/{app_secrets,ai_internal_token}.local.env (if present).
 *   6. Legacy webroot fallback (booking_khach_san/.env) ONLY if keys remain unset; empty once migrated.
 *
 * Security guarantee: Never prints, logs, or returns raw secret values in diagnostics.
 */

if (!function_exists('boParseEnvFileLines')) {
    /**
     * Parse a dotenv file into an associative array.
     *
     * @param string        $path        Absolute path to env file.
     * @param string[]|null $allowedKeys Optional allowlist of variable names.
     * @return array<string, string>
     */
    function boParseEnvFileLines(string $path, ?array $allowedKeys = null): array
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return [];
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }

        $parsed = [];
        foreach ($lines as $line) {
            $trimmed = ltrim((string)$line, "\xEF\xBB\xBF");
            $trimmed = trim($trimmed);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($trimmed, '=') === false) {
                continue;
            }

            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");

            if ($k === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $k)) {
                continue;
            }
            if ($allowedKeys !== null && !in_array($k, $allowedKeys, true)) {
                continue;
            }

            $parsed[$k] = $v;
        }

        return $parsed;
    }
}

if (!function_exists('boApplyEnvVars')) {
    /**
     * Populate process env & $_ENV without clobbering already-defined variables.
     *
     * @param array<string, string> $vars
     * @return string[] List of newly populated key names (never values).
     */
    function boApplyEnvVars(array $vars): array
    {
        $loadedKeys = [];
        foreach ($vars as $k => $v) {
            $existingGetEnv = getenv($k);
            $hasProcessEnv  = ($existingGetEnv !== false && trim((string)$existingGetEnv) !== '');
            $hasSuperGlobal = (isset($_ENV[$k]) && trim((string)$_ENV[$k]) !== '');

            if (!$hasProcessEnv && !$hasSuperGlobal) {
                $_ENV[$k] = $v;
                @putenv($k . '=' . $v);
                $loadedKeys[] = $k;
            }
        }
        return $loadedKeys;
    }
}

if (!function_exists('boResolveProjectRootDir')) {
    function boResolveProjectRootDir(): string
    {
        return dirname(__DIR__, 2);
    }
}

if (!function_exists('boResolveSecretsDir')) {
    function boResolveSecretsDir(): string
    {
        $overrideDir = getenv('BOOKINGONE_SECRETS_DIR');
        if (is_string($overrideDir) && trim($overrideDir) !== '') {
            return rtrim(trim($overrideDir), "/\\");
        }
        return boResolveProjectRootDir() . DIRECTORY_SEPARATOR . 'config_secrets';
    }
}

if (!function_exists('boLoadOutsideWebrootEnv')) {
    /**
     * Load all BookingOne runtime credentials from outside-webroot ACL-locked files.
     * Returns non-secret metadata describing which sources were loaded.
     *
     * @return array<string, mixed>
     */
    function boLoadOutsideWebrootEnv(bool $forceReload = false): array
    {
        static $cachedDiag = null;
        if ($cachedDiag !== null && !$forceReload) {
            return $cachedDiag;
        }

        $projectRoot    = boResolveProjectRootDir();
        $secretsDir     = boResolveSecretsDir();
        $secureLegacy   = $projectRoot . DIRECTORY_SEPARATOR . 'storage_secure_config';
        $webrootEnvPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';

        $dbOnlyKeys = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET'];
        $aiOnlyKeys = ['BOOKINGONE_AI_INTERNAL_TOKEN', 'BOOKINGONE_INTERNAL_API_TOKEN'];

        $dbOverride = getenv('BOOKINGONE_DB_ENV_FILE');
        $dbFilePath = (is_string($dbOverride) && trim($dbOverride) !== '')
            ? trim($dbOverride)
            : $secureLegacy . DIRECTORY_SEPARATOR . 'db_runtime.local.env';

        $appOverride = getenv('BOOKINGONE_APP_ENV_FILE');
        $appFilePath = (is_string($appOverride) && trim($appOverride) !== '')
            ? trim($appOverride)
            : $secretsDir . DIRECTORY_SEPARATOR . 'app_secrets.local.env';

        $aiOverride = getenv('BOOKINGONE_AI_TOKEN_ENV_FILE');
        $aiFilePath = (is_string($aiOverride) && trim($aiOverride) !== '')
            ? trim($aiOverride)
            : $secretsDir . DIRECTORY_SEPARATOR . 'ai_internal_token.local.env';

        $sources = [
            [
                'label'        => 'storage_secure_config/db_runtime.local.env',
                'path'         => $dbFilePath,
                'allowed_keys' => $dbOnlyKeys,
                'outside'      => true,
                'strict_acl'   => true,
            ],
            [
                'label'        => 'config_secrets/app_secrets.local.env',
                'path'         => $appFilePath,
                'allowed_keys' => null,
                'outside'      => true,
                'strict_acl'   => true,
            ],
            [
                'label'        => 'config_secrets/ai_internal_token.local.env',
                'path'         => $aiFilePath,
                'allowed_keys' => $aiOnlyKeys,
                'outside'      => true,
                'strict_acl'   => false,
            ],
            [
                'label'        => 'storage_secure_config/app_secrets.local.env',
                'path'         => $secureLegacy . DIRECTORY_SEPARATOR . 'app_secrets.local.env',
                'allowed_keys' => null,
                'outside'      => true,
                'strict_acl'   => false,
            ],
            [
                'label'        => 'storage_secure_config/ai_internal_token.local.env',
                'path'         => $secureLegacy . DIRECTORY_SEPARATOR . 'ai_internal_token.local.env',
                'allowed_keys' => $aiOnlyKeys,
                'outside'      => true,
                'strict_acl'   => false,
            ],
            [
                'label'        => 'webroot_legacy_env',
                'path'         => $webrootEnvPath,
                'allowed_keys' => null,
                'outside'      => false,
                'strict_acl'   => false,
            ],
        ];

        $loadedSources  = [];
        $keyOriginMap   = [];
        $webrootKeysCnt = 0;

        foreach ($sources as $src) {
            $path = (string)$src['path'];
            if (is_file($path) && !is_readable($path)) {
                if (!empty($src['strict_acl'])) {
                    throw new RuntimeException(
                        'Không thể đọc tệp cấu hình bảo mật ngoài webroot (' . $src['label'] . '). Kiểm tra quyền NTFS/POSIX ACL.'
                    );
                }
                continue;
            }
            if (!is_file($path)) {
                continue;
            }

            $parsed = boParseEnvFileLines($path, $src['allowed_keys']);
            if (empty($parsed)) {
                continue;
            }

            $applied = boApplyEnvVars($parsed);
            if (!empty($applied)) {
                $loadedSources[] = $src['label'];
                foreach ($applied as $k) {
                    $keyOriginMap[$k] = $src['label'];
                }
                if (empty($src['outside'])) {
                    $webrootKeysCnt += count($applied);
                }
            }
        }

        // Synchronize AI internal token alias keys in-memory so both names resolve consistently
        $tokA = getenv('BOOKINGONE_AI_INTERNAL_TOKEN');
        $tokB = getenv('BOOKINGONE_INTERNAL_API_TOKEN');
        $tokAVal = ($tokA !== false && trim((string)$tokA) !== '') ? trim((string)$tokA) : (isset($_ENV['BOOKINGONE_AI_INTERNAL_TOKEN']) ? trim((string)$_ENV['BOOKINGONE_AI_INTERNAL_TOKEN']) : '');
        $tokBVal = ($tokB !== false && trim((string)$tokB) !== '') ? trim((string)$tokB) : (isset($_ENV['BOOKINGONE_INTERNAL_API_TOKEN']) ? trim((string)$_ENV['BOOKINGONE_INTERNAL_API_TOKEN']) : '');

        if ($tokAVal !== '' && $tokBVal === '') {
            $_ENV['BOOKINGONE_INTERNAL_API_TOKEN'] = $tokAVal;
            @putenv('BOOKINGONE_INTERNAL_API_TOKEN=' . $tokAVal);
        } elseif ($tokBVal !== '' && $tokAVal === '') {
            $_ENV['BOOKINGONE_AI_INTERNAL_TOKEN'] = $tokBVal;
            @putenv('BOOKINGONE_AI_INTERNAL_TOKEN=' . $tokBVal);
        }

        $dbSource = 'process_env';
        if (isset($keyOriginMap['DB_USER'])) {
            $dbSource = ($keyOriginMap['DB_USER'] === 'webroot_legacy_env')
                ? 'webroot_env_fallback'
                : 'secure_outside_webroot';
        } elseif (in_array('storage_secure_config/db_runtime.local.env', $loadedSources, true)
            || in_array('config_secrets/app_secrets.local.env', $loadedSources, true)
        ) {
            $dbSource = 'secure_outside_webroot';
        }

        $cachedDiag = [
            'loaded_sources'         => $loadedSources,
            'db_env_source'          => $dbSource,
            'webroot_keys_loaded'    => $webrootKeysCnt,
            'outside_webroot_active' => ($webrootKeysCnt === 0 && !empty($loadedSources)),
            'ai_token_configured'    => ($tokAVal !== '' || $tokBVal !== ''),
        ];

        return $cachedDiag;
    }
}

if (!function_exists('boEnv')) {
    /**
     * Read an environment variable safely (after ensuring outside-webroot env files are loaded).
     */
    function boEnv(string $key, string $default = ''): string
    {
        boLoadOutsideWebrootEnv();
        $val = getenv($key);
        if ($val !== false && trim((string)$val) !== '') {
            return trim((string)$val);
        }
        if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
            return trim((string)$_ENV[$key]);
        }
        return $default;
    }
}

if (!function_exists('boGetAiInternalToken')) {
    /**
     * Retrieve the shared PHP <-> Flask internal auth token loaded from config_secrets/ai_internal_token.local.env.
     */
    function boGetAiInternalToken(): string
    {
        $tok = boEnv('BOOKINGONE_AI_INTERNAL_TOKEN', '');
        if ($tok !== '') {
            return $tok;
        }
        return boEnv('BOOKINGONE_INTERNAL_API_TOKEN', '');
    }
}

// Auto-bootstrap once when required
boLoadOutsideWebrootEnv();
