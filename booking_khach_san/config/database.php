<?php
// Cấu hình kết nối database theo nguyên tắc Least Privilege (BC166 SEC-06):
// Ưu tiên đọc từ file bảo mật ngoài webroot `storage_secure_config/db_runtime.local.env`,
// fallback an toàn sang `booking_khach_san/.env`; tuyệt đối không hardcode mật khẩu
// và không in/rò rỉ thông tin đăng nhập ra lỗi hay phản hồi HTTP.
$dbEnvSource = 'process_env';

(function () use (&$dbEnvSource): void {
    $parseEnvFile = static function (string $path, ?array $allowedKeys = null): array {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $parsed = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line, "\xEF\xBB\xBF");
            $trimmed = trim($trimmed);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($trimmed, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k === '') {
                continue;
            }
            if ($allowedKeys !== null && !in_array($k, $allowedKeys, true)) {
                continue;
            }
            $parsed[$k] = $v;
        }
        return $parsed;
    };

    $applyEnv = static function (array $vars): bool {
        $loadedAny = false;
        foreach ($vars as $k => $v) {
            if (getenv($k) === false && !isset($_ENV[$k])) {
                $_ENV[$k] = $v;
                putenv($k . '=' . $v);
                $loadedAny = true;
            }
        }
        return $loadedAny;
    };

    $dbOnlyKeys = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET'];

    // 1. File bảo mật ngoài webroot (ACL-protected, gitignored) — chỉ nạp khóa DB của PHP app
    $overridePath = getenv('BOOKINGONE_DB_ENV_FILE');
    $securePath = (is_string($overridePath) && trim($overridePath) !== '')
        ? trim($overridePath)
        : dirname(__DIR__, 2) . '/storage_secure_config/db_runtime.local.env';

    if (is_file($securePath) && !is_readable($securePath)) {
        throw new RuntimeException('Không thể đọc cấu hình kết nối CSDL ngoài webroot (kiểm tra quyền ACL file cấu hình bảo mật).');
    }

    $secureVars = $parseEnvFile($securePath, $dbOnlyKeys);
    if (!empty($secureVars)) {
        $loadedSecure = $applyEnv($secureVars);
        if ($loadedSecure) {
            $dbEnvSource = 'secure_outside_webroot';
        }
    }

    // 2. Fallback an toàn sang booking_khach_san/.env (nạp thêm SMTP/OAuth và dự phòng DB nếu chưa có file ngoài webroot)
    $webrootEnvPath = dirname(__DIR__) . '/.env';
    $fallbackVars = $parseEnvFile($webrootEnvPath, null);
    if (!empty($fallbackVars)) {
        $hadDbUserBefore = (getenv('DB_USER') !== false || isset($_ENV['DB_USER']));
        $applyEnv($fallbackVars);
        if (!$hadDbUserBefore && isset($fallbackVars['DB_USER'])) {
            $dbEnvSource = 'webroot_env_fallback';
        }
    }
})();

$dbEnv = static function (string $key, string $default = ''): string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return trim((string)$val);
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return trim((string)$_ENV[$key]);
    }
    return $default;
};

$resolvedHost = $dbEnv('DB_HOST', '127.0.0.1');
$resolvedName = $dbEnv('DB_NAME', 'ql_datphongkhachsan');
$resolvedUser = $dbEnv('DB_USER', 'bookingone_app');
$resolvedPass = $dbEnv('DB_PASS', '');
$resolvedCharset = $dbEnv('DB_CHARSET', 'utf8mb4');

if ($resolvedHost === '' || $resolvedName === '' || $resolvedUser === '') {
    throw new RuntimeException('Cấu hình kết nối CSDL không đầy đủ (thiếu DB_HOST, DB_NAME hoặc DB_USER).');
}

if (!defined('BOOKINGONE_DB_ENV_SOURCE')) {
    define('BOOKINGONE_DB_ENV_SOURCE', $dbEnvSource);
}
if (!defined('DB_HOST')) {
    define('DB_HOST', $resolvedHost);
}
if (!defined('DB_NAME')) {
    define('DB_NAME', $resolvedName);
}
if (!defined('DB_USER')) {
    define('DB_USER', $resolvedUser);
}
if (!defined('DB_PASS')) {
    define('DB_PASS', $resolvedPass);
}
if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', $resolvedCharset);
}
