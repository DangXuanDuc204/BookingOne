<?php
// Cấu hình kết nối database (đọc từ .env, không hardcode mật khẩu)
(function (): void {
    $envPath = dirname(__DIR__) . '/.env';
    if (!is_file($envPath) || !is_readable($envPath)) {
        return;
    }
    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($trimmed, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $trimmed, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if ($k !== '' && getenv($k) === false && !isset($_ENV[$k])) {
            $_ENV[$k] = $v;
            putenv($k . '=' . $v);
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

define('DB_HOST', $dbEnv('DB_HOST', '127.0.0.1'));
define('DB_NAME', $dbEnv('DB_NAME', 'ql_datphongkhachsan'));
define('DB_USER', $dbEnv('DB_USER', 'bookingone_app'));
define('DB_PASS', $dbEnv('DB_PASS', ''));
define('DB_CHARSET', $dbEnv('DB_CHARSET', 'utf8mb4'));
