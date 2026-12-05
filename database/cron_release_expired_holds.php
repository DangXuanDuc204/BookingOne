<?php
/**
 * [BC83.6] Tác vụ CLI chạy định kỳ (Windows Task Scheduler / Cron) để quét & giải phóng giữ chỗ quá hạn.
 * Không phụ thuộc HTTP request, không cần Admin nhấn nút thủ công.
 * Có khóa GET_LOCK('bookingone_release_holds_lock', 0) chống chạy đồng thời và ghi log vào LICH_SU_CHAY_TAC_VU_GIU_PHONG.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once __DIR__ . '/../booking_khach_san/config/database.php';
require_once __DIR__ . '/../booking_khach_san/includes/booking-ops-functions.php';

$limit = 100;
$triggerSource = 'cli_scheduler';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(200, (int)substr($arg, 8)));
    } elseif (str_starts_with($arg, '--source=')) {
        $src = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr($arg, 9));
        if ($src !== '') {
            $triggerSource = $src;
        }
    }
}

$dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
$db = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
$res = runScheduledExpiredHoldSweep($db, $triggerSource, null, 'system', $limit);

$logPayload = json_encode([
    'timestamp'            => date('c'),
    'db_name'              => DB_NAME,
    'trigger_source'       => $triggerSource,
    'status'               => $res['status'] ?? 'unknown',
    'locked'               => !empty($res['locked']),
    'scanned_count'        => (int)($res['scanned_count'] ?? 0),
    'released_count'       => (int)($res['released_count'] ?? 0),
    'released_rooms_count' => (int)($res['released_rooms_count'] ?? 0),
    'error'                => $res['error'] ?? null,
], JSON_UNESCAPED_UNICODE);

$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
@file_put_contents($logDir . '/release_expired_holds.log', $logPayload . PHP_EOL, FILE_APPEND | LOCK_EX);

echo json_encode(json_decode($logPayload, true), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

exit(($res['status'] ?? '') === 'failed' ? 1 : 0);
