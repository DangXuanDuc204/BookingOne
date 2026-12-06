<?php
// Cấu hình kết nối database theo nguyên tắc Least Privilege (BC166 SEC-06 / BC173 GATE 30):
// Nạp thông tin kết nối từ các tệp bảo mật ngoài webroot thông qua `config/env-loader.php`
// (`storage_secure_config/db_runtime.local.env` + `config_secrets/app_secrets.local.env`);
// tuyệt đối không hardcode mật khẩu và không in/rò rỉ thông tin đăng nhập ra lỗi hay phản hồi HTTP.
require_once __DIR__ . '/env-loader.php';

$boEnvDiag   = boLoadOutsideWebrootEnv();
$dbEnvSource = (string)($boEnvDiag['db_env_source'] ?? 'process_env');

$resolvedHost    = boEnv('DB_HOST', '127.0.0.1');
$resolvedName    = boEnv('DB_NAME', 'ql_datphongkhachsan');
$resolvedUser    = boEnv('DB_USER', 'bookingone_app');
$resolvedPass    = boEnv('DB_PASS', '');
$resolvedCharset = boEnv('DB_CHARSET', 'utf8mb4');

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
