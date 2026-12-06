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

if (!function_exists('boEnvIsCliSapi')) {
    function boEnvIsCliSapi(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }
}

if (!function_exists('boEnvCacheStore')) {
    /**
     * Thread-local in-memory env store for the current PHP request.
     * Prevents process-global putenv()/getenv() RSHUTDOWN races under PHP ZTS (Apache mpm_winnt).
     *
     * @return array<string, string>
     */
    function &boEnvCacheStore(bool $reset = false): array
    {
        static $loadedMap = [];
        if ($reset) {
            $loadedMap = [];
        }
        return $loadedMap;
    }
}

if (!function_exists('boEnvManagedKeys')) {
    /**
     * Tracks keys populated by env-loader in the current request (supports clean $forceReload).
     *
     * @return array<string, bool>
     */
    function &boEnvManagedKeys(bool $reset = false): array
    {
        static $managedKeys = [];
        if ($reset) {
            $managedKeys = [];
        }
        return $managedKeys;
    }
}

if (!function_exists('boReadPreExistingOverride')) {
    /**
     * Read a genuine pre-existing override for $key without tripping on ZTS cross-thread putenv().
     * - Under non-CLI web SAPIs (Apache mpm_winnt / PHP ZTS): inspect thread-local $_SERVER / $_ENV only.
     * - Under CLI: inspect OS/CLI getenv(), $_ENV, and $_SERVER.
     */
    function boReadPreExistingOverride(string $key): ?string
    {
        $managedKeys = &boEnvManagedKeys();
        if (isset($managedKeys[$key])) {
            return null;
        }
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && trim($_SERVER[$key]) !== '') {
            return trim($_SERVER[$key]);
        }
        if (isset($_ENV[$key]) && is_string($_ENV[$key]) && trim($_ENV[$key]) !== '') {
            return trim($_ENV[$key]);
        }
        if (boEnvIsCliSapi()) {
            $procVal = getenv($key);
            if ($procVal !== false && trim((string)$procVal) !== '') {
                return trim((string)$procVal);
            }
        }
        return null;
    }
}

if (!function_exists('boApplyEnvVars')) {
    /**
     * Populate thread-local static cache, $_ENV, and $_SERVER without clobbering higher-priority
     * sources or genuine pre-existing overrides.
     * [DEF-BC174-QA-02] Never calls putenv() under non-CLI web SAPIs to eliminate PHP ZTS
     * process-global env mutation & RSHUTDOWN races under Apache mpm_winnt.
     *
     * @param array<string, string> $vars
     * @return string[] List of newly populated key names (never values).
     */
    function boApplyEnvVars(array $vars): array
    {
        $loadedMap   = &boEnvCacheStore();
        $managedKeys = &boEnvManagedKeys();
        $isCli       = boEnvIsCliSapi();
        $loadedKeys  = [];

        foreach ($vars as $k => $v) {
            // Preserve higher-priority file already loaded in this request
            if (isset($loadedMap[$k]) && trim((string)$loadedMap[$k]) !== '') {
                continue;
            }

            // Respect genuine pre-existing OS/Apache SetEnv/CLI overrides (never cross-thread putenv under ZTS)
            $preExisting = boReadPreExistingOverride($k);
            if ($preExisting !== null) {
                $loadedMap[$k] = $preExisting;
                $_ENV[$k]      = $preExisting;
                if (!isset($_SERVER[$k]) || !is_string($_SERVER[$k]) || trim($_SERVER[$k]) === '') {
                    $_SERVER[$k] = $preExisting;
                }
                continue;
            }

            // Unconditionally populate thread-local request stores
            $loadedMap[$k]   = $v;
            $_ENV[$k]        = $v;
            $_SERVER[$k]     = $v;
            $managedKeys[$k] = true;
            if ($isCli) {
                @putenv($k . '=' . $v);
            }
            $loadedKeys[] = $k;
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
        $overrideDir = boReadPreExistingOverride('BOOKINGONE_SECRETS_DIR');
        if ($overrideDir !== null && $overrideDir !== '') {
            return rtrim($overrideDir, "/\\");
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
        if ($forceReload) {
            boEnvCacheStore(true);
            boEnvManagedKeys(true);
        }

        $projectRoot    = boResolveProjectRootDir();
        $secretsDir     = boResolveSecretsDir();
        $secureLegacy   = $projectRoot . DIRECTORY_SEPARATOR . 'storage_secure_config';
        $webrootEnvPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';

        $dbOnlyKeys = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET'];
        $aiOnlyKeys = ['BOOKINGONE_AI_INTERNAL_TOKEN', 'BOOKINGONE_INTERNAL_API_TOKEN'];

        $dbOverride = boReadPreExistingOverride('BOOKINGONE_DB_ENV_FILE');
        $dbFilePath = ($dbOverride !== null && $dbOverride !== '')
            ? $dbOverride
            : $secureLegacy . DIRECTORY_SEPARATOR . 'db_runtime.local.env';

        $appOverride = boReadPreExistingOverride('BOOKINGONE_APP_ENV_FILE');
        $appFilePath = ($appOverride !== null && $appOverride !== '')
            ? $appOverride
            : $secretsDir . DIRECTORY_SEPARATOR . 'app_secrets.local.env';

        $aiOverride = boReadPreExistingOverride('BOOKINGONE_AI_TOKEN_ENV_FILE');
        $aiFilePath = ($aiOverride !== null && $aiOverride !== '')
            ? $aiOverride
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

        // Synchronize AI internal token alias keys in-memory (thread-local under web SAPIs, never calling putenv under ZTS)
        $loadedMap   = &boEnvCacheStore();
        $managedKeys = &boEnvManagedKeys();
        $isCli       = boEnvIsCliSapi();

        $readAlias = static function (string $aliasKey) use (&$loadedMap, $isCli): string {
            if (isset($loadedMap[$aliasKey]) && trim((string)$loadedMap[$aliasKey]) !== '') {
                return trim((string)$loadedMap[$aliasKey]);
            }
            if (isset($_ENV[$aliasKey]) && is_string($_ENV[$aliasKey]) && trim($_ENV[$aliasKey]) !== '') {
                return trim($_ENV[$aliasKey]);
            }
            if (isset($_SERVER[$aliasKey]) && is_string($_SERVER[$aliasKey]) && trim($_SERVER[$aliasKey]) !== '') {
                return trim($_SERVER[$aliasKey]);
            }
            if ($isCli) {
                $raw = getenv($aliasKey);
                if ($raw !== false && trim((string)$raw) !== '') {
                    return trim((string)$raw);
                }
            }
            return '';
        };

        $tokAVal = $readAlias('BOOKINGONE_AI_INTERNAL_TOKEN');
        $tokBVal = $readAlias('BOOKINGONE_INTERNAL_API_TOKEN');

        if ($tokAVal !== '' && $tokBVal === '') {
            $loadedMap['BOOKINGONE_INTERNAL_API_TOKEN']   = $tokAVal;
            $_ENV['BOOKINGONE_INTERNAL_API_TOKEN']        = $tokAVal;
            $_SERVER['BOOKINGONE_INTERNAL_API_TOKEN']     = $tokAVal;
            $managedKeys['BOOKINGONE_INTERNAL_API_TOKEN'] = true;
            if ($isCli) {
                @putenv('BOOKINGONE_INTERNAL_API_TOKEN=' . $tokAVal);
            }
        } elseif ($tokBVal !== '' && $tokAVal === '') {
            $loadedMap['BOOKINGONE_AI_INTERNAL_TOKEN']   = $tokBVal;
            $_ENV['BOOKINGONE_AI_INTERNAL_TOKEN']        = $tokBVal;
            $_SERVER['BOOKINGONE_AI_INTERNAL_TOKEN']     = $tokBVal;
            $managedKeys['BOOKINGONE_AI_INTERNAL_TOKEN'] = true;
            if ($isCli) {
                @putenv('BOOKINGONE_AI_INTERNAL_TOKEN=' . $tokBVal);
            }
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
     * Lookup precedence: thread-local static cache -> $_ENV -> $_SERVER -> getenv() -> $default.
     */
    function boEnv(string $key, string $default = ''): string
    {
        boLoadOutsideWebrootEnv();
        $loadedMap = &boEnvCacheStore();
        if (isset($loadedMap[$key]) && trim((string)$loadedMap[$key]) !== '') {
            return trim((string)$loadedMap[$key]);
        }
        if (isset($_ENV[$key]) && is_string($_ENV[$key]) && trim($_ENV[$key]) !== '') {
            return trim($_ENV[$key]);
        }
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && trim($_SERVER[$key]) !== '') {
            return trim($_SERVER[$key]);
        }
        $val = getenv($key);
        if ($val !== false && trim((string)$val) !== '') {
            return trim((string)$val);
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
