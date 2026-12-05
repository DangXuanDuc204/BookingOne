<?php
/**
 * router.php - Safe router for PHP built-in web server (php -S ... router.php).
 * Mirrors .htaccess protection by blocking sensitive dotfiles and SQL/backup/log files.
 */
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$baseName = basename($uriPath);

if (
    preg_match('/^\.(env|git|ht)/i', $baseName)
    || preg_match('/\.(sql|bak|log|ini|env)$/i', $uriPath)
    || strpos($uriPath, '/.git/') !== false
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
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
