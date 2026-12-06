<?php
/**
 * [BC173 GATE 35/37] Deprecated duplicate stub — DO NOT USE.
 *
 * The active, canonical expired-hold release scheduler script is located OUTSIDE webroot at:
 *   D:\Do_An_Tot_Nghiep\BookingOne\database\cron_release_expired_holds.php
 * invoked by:
 *   D:\Do_An_Tot_Nghiep\BookingOne\database\run_release_expired_holds.bat
 * via Windows Task Scheduler task `\BookingOne_ReleaseExpiredHolds`.
 *
 * Direct HTTP access is blocked both by `.htaccess` (`^cron_.*\.php$`) and fail-closed below.
 */
if (!headers_sent()) {
    @header_remove('X-Powered-By');
}

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo "403 Forbidden\n";
    exit(1);
}

fwrite(STDERR, json_encode([
    'ok'               => false,
    'deprecated'       => true,
    'reason'           => 'obsolete_webroot_duplicate',
    'canonical_script' => 'D:/Do_An_Tot_Nghiep/BookingOne/database/cron_release_expired_holds.php',
    'canonical_runner' => 'D:/Do_An_Tot_Nghiep/BookingOne/database/run_release_expired_holds.bat',
    'message'          => 'Script này là bản sao cũ trong webroot đã ngừng sử dụng. Vui lòng chạy database/cron_release_expired_holds.php.',
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
exit(2);
