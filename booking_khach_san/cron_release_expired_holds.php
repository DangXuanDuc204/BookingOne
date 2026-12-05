<?php
/**
 * [BC162] booking_khach_san/cron_release_expired_holds.php
 * Tác vụ CLI kiểm soát & giải phóng giữ chỗ quá hạn an toàn cho BookingOne.
 *
 * Nguyên tắc vận hành an toàn:
 * - Chỉ chạy qua CLI (HTTP request nhận 403 Forbidden).
 * - Mặc định chạy ở chế độ xem trước (--dry-run, 0 thay đổi CSDL) nếu KHÔNG truyền --apply.
 * - Bảo vệ tuyệt đối đơn đã đặt cọc/thanh toán và danh sách đơn bảo vệ (#2, #3, #4, #427, #429, #465).
 * - Chỉ cho phép ghi đè khóa bảo vệ khi có đủ: --apply --allow-protected-override --reason="... (>= 8 ký tự)".
 * - Giới hạn an toàn tối đa 50 đơn/lượt (--limit=1..50), khóa chống chạy đồng thời GET_LOCK,
 *   lưu nhật ký kiểm toán có cấu trúc kèm rollback_payload.
 * - Lịch chạy tự động Windows Task Scheduler (\BookingOne_ReleaseExpiredHolds) được giữ Disabled theo chính sách.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/booking-ops-functions.php';

$dryRun                 = true;
$explicitDryRun         = false;
$explicitApply          = false;
$limit                  = 50;
$triggerSource          = '';
$hotelIds               = [];
$bookingIds             = [];
$allowProtectedOverride = false;
$overrideReason         = '';
$referenceNow           = null;
$noFileLog              = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--dry-run') {
        $explicitDryRun = true;
        $dryRun = true;
    } elseif ($arg === '--apply') {
        $explicitApply = true;
        $dryRun = false;
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(50, (int)substr($arg, 8)));
    } elseif (str_starts_with($arg, '--source=')) {
        $src = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr($arg, 9));
        if ($src !== '') {
            $triggerSource = $src;
        }
    } elseif (str_starts_with($arg, '--hotel-id=')) {
        foreach (explode(',', substr($arg, 11)) as $tok) {
            $hid = (int)trim($tok);
            if ($hid > 0) {
                $hotelIds[] = $hid;
            }
        }
    } elseif (str_starts_with($arg, '--booking-id=')) {
        foreach (explode(',', substr($arg, 13)) as $tok) {
            $bid = (int)trim($tok);
            if ($bid > 0) {
                $bookingIds[] = $bid;
            }
        }
    } elseif ($arg === '--allow-protected-override') {
        $allowProtectedOverride = true;
    } elseif (str_starts_with($arg, '--reason=')) {
        $overrideReason = trim(substr($arg, 9));
    } elseif (str_starts_with($arg, '--reference-now=')) {
        $ref = trim(substr($arg, 16));
        if ($ref !== '' && strtotime($ref) !== false) {
            $referenceNow = date('Y-m-d H:i:s', strtotime($ref));
        }
    } elseif ($arg === '--no-file-log') {
        $noFileLog = true;
    }
}

if ($explicitDryRun && $explicitApply) {
    fwrite(STDERR, json_encode([
        'ok'      => false,
        'error'   => 'conflict_flags',
        'message' => 'Không được truyền đồng thời --dry-run và --apply.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
    exit(2);
}

if ($allowProtectedOverride && mb_strlen($overrideReason, 'UTF-8') < 8) {
    fwrite(STDERR, json_encode([
        'ok'      => false,
        'error'   => 'invalid_override_reason',
        'message' => 'Khi dùng --allow-protected-override bắt buộc cung cấp --reason="..." tối thiểu 8 ký tự.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
    exit(2);
}

if ($triggerSource === '') {
    $triggerSource = $dryRun ? 'cli_dry_run' : ($allowProtectedOverride ? 'cli_admin_override' : 'cli_controlled');
}

$dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
$db = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
$db->exec("SET time_zone = '+07:00'");

$actorRole = $allowProtectedOverride ? 'cli_admin' : 'system';

$res = executeControlledExpiredHoldRelease($db, [
    'dry_run'                  => $dryRun,
    'limit'                    => $limit,
    'trigger_source'           => $triggerSource,
    'actor_id'                 => null,
    'actor_role'               => $actorRole,
    'hotel_ids'                => $hotelIds,
    'booking_ids'              => $bookingIds,
    'allow_protected_override' => $allowProtectedOverride,
    'override_reason'          => $overrideReason,
    'reference_now'            => $referenceNow,
    'record_sweep_history'     => !$dryRun,
    'write_file_log'           => !$dryRun && !$noFileLog,
]);

$output = [
    'timestamp'               => date('c'),
    'mode'                    => $dryRun ? 'dry_run' : 'apply',
    'db_name'                 => DB_NAME,
    'trigger_source'          => $triggerSource,
    'limit'                   => $limit,
    'scheduler_policy'        => '\\BookingOne_ReleaseExpiredHolds remains Disabled until explicit commercial go-live approval',
    'status'                  => $res['status'] ?? 'unknown',
    'locked'                  => !empty($res['locked']),
    'run_id'                  => $res['run_id'] ?? null,
    'scanned_count'              => (int)($res['scanned_count'] ?? 0),
    'eligible_count'             => (int)($res['eligible_count'] ?? 0),
    'eligible_room_nights_total' => (int)($res['eligible_room_nights_total'] ?? 0),
    'released_count'             => (int)($res['released_count'] ?? 0),
    'released_rooms_count'    => (int)($res['released_rooms_count'] ?? 0),
    'protected_skipped_count' => (int)($res['protected_skipped_count'] ?? 0),
    'paid_protected_count'    => (int)($res['paid_protected_count'] ?? 0),
    'protected_booking_ids'   => getProtectedBookingHoldIds(),
    'eligible_items'          => $dryRun ? ($res['eligible_items'] ?? []) : [],
    'protected_items'         => $res['protected_items'] ?? [],
    'paid_blocked_items'      => $res['paid_blocked_items'] ?? [],
    'rollback_payload_count'  => count((array)($res['rollback_payload'] ?? [])),
    'message'                 => $res['message'] ?? '',
    'error'                   => $res['error'] ?? null,
];

echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

exit(in_array((string)($res['status'] ?? ''), ['failed', 'forbidden', 'forbidden_override', 'invalid_override_reason'], true) ? 1 : 0);
