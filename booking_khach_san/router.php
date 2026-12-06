<?php
/**
 * router.php - Safe router strictly for PHP built-in dev server (`php -S ... router.php`).
 * [BC173 GATE 30/37]
 * - Never executes under Apache/FPM/CGI (returns 403 Forbidden and strips X-Powered-By).
 * - Mirrors .htaccess protection by blocking sensitive dotfiles, internal directories,
 *   SQL/backup/log/secret files, cron scripts, and internal image manifests.
 */
if (!headers_sent()) {
    @header_remove('X-Powered-By');
}

if (PHP_SAPI !== 'cli-server') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo '403 Forbidden';
    exit;
}

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$baseName = basename($uriPath);

if (
    preg_match('/^\.(env|git|ht)/i', $baseName)
    || preg_match('/^router\.php$/i', $baseName)
    || preg_match('/^cron_.*\.php$/i', $baseName)
    || preg_match('/^IMAGE_(LICENSES|MANIFEST.*)\.json$/i', $baseName)
    || preg_match('/\.(sql|bak|log|ini|env|sh|bat|ps1|pem|key)$/i', $uriPath)
    || preg_match('#^/(includes|classes|config|admin/includes|config_secrets|storage_secure_config)(/|$)#i', $uriPath)
    || strpos($uriPath, '/.git/') !== false
    || strpos($uriPath, '..') !== false
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo '403 Forbidden';
    return true;
}

$fullPath = __DIR__ . $uriPath;
if ($uriPath !== '/' && is_file($fullPath)) {
    return false; // Let built-in server serve valid static/PHP files
}

if (is_dir($fullPath) && is_file(rtrim($fullPath, '/') . '/index.php')) {
    require rtrim($fullPath, '/') . '/index.php';
    return true;
}

return false;
