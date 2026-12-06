<?php
/**
 * database/cron_release_expired_holds.php
 * [BC165 Section 8] Hardened CLI runner for BookingOne_ReleaseExpiredHolds.
 *
 * Enforces ALL 9 BC165 Section 8 Safety Criteria via booking_khach_san/includes/booking-hold-functions.php:
 *   (1) Truly expired holds only: strict Thoi_Han_Giu_Cho IS NOT NULL AND Thoi_Han_Giu_Cho < NOW().
 *   (2) Paid bookings (#2/#427/#429) 100% immune even with explicit override.
 *   (3) Protected bookings (#2,#3,#4,#427,#429,#465) ALWAYS skipped in automatic/batch sweeps;
 *       only explicit single-ID owner-approved admin action (--apply --booking-id=N --allow-protected-override --owner-approval=... --reason=...) allowed.
 *   (4) Skips bookings under active reconciliation / IPN check.
 *   (5) Idempotent / anti-duplicate execution (FOR UPDATE + Da_Giai_Phong_Giu_Cho + duplicate HUY_DATPHONG + --idempotency-key).
 *   (6) MySQL GET_LOCK('bookingone_release_holds_lock', 0) concurrency lock enabled by default.
 *   (7) Per-run batch cap --max-orders=50 (hard-capped [1..50]; --limit= alias supported and clamped [1..50]).
 *   (8) Structured JSONL + DB audit log (zero raw personal PII).
 *   (9) Paired with late-arriving VNPAY callback guard (boGuardLateVnpayCallbackAfterHoldRelease).
 *
 * Security:
 *   - Strictly CLI-only (HTTP requests receive 403 Forbidden).
 *   - Defaults to SAFE --dry-run mode (0 DB writes) unless --apply is explicitly passed.
 *   - Windows Task Scheduler \BookingOne_ReleaseExpiredHolds executes safe --apply under Owner-approved OA-02 (after OA-03).
 *   - Uses least-privilege DB user (bookingone_app via secure config outside webroot; refuses root).
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit("403 Forbidden: CLI only.\n");
}

date_default_timezone_set('Asia/Ho_Chi_Minh');
$startedAtMicro = microtime(true);

require_once __DIR__ . '/../booking_khach_san/config/database.php';
require_once __DIR__ . '/../booking_khach_san/includes/booking-hold-functions.php';
if (is_file(__DIR__ . '/../booking_khach_san/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/../booking_khach_san/includes/booking-ops-functions.php';
}

$dryRun                 = true;
$explicitDryRun         = false;
$explicitApply          = false;
$maxOrders              = BO_HOLD_RELEASE_DEFAULT_MAX_ORDERS; // 50
$triggerSource          = '';
$acquireLock            = true;
$noLockRequested        = false;
$lockTimeoutSec         = 0;
$hotelIds               = [];
$bookingIds             = [];
$allowProtectedOverride = false;
$overrideReason         = '';
$ownerApprovalRef       = '';
$idempotencyKey         = '';
$referenceNow           = null;
$ipnGraceMinutes        = BO_HOLD_IPN_RECONCILE_GRACE_MINUTES;
$skipFileLog            = false;
$showHelp               = false;
$logFile                = __DIR__ . '/logs/release_expired_holds.log';

$emitError = static function (string $code, string $message, int $exitCode = 2): void {
    fwrite(STDERR, json_encode([
        'ok'        => false,
        'error'     => $code,
        'message'   => $message,
        'exit_code' => $exitCode,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL);
    exit($exitCode);
};

foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        $showHelp = true;
    } elseif ($arg === '--dry-run') {
        $explicitDryRun = true;
        $dryRun         = true;
    } elseif ($arg === '--apply') {
        $explicitApply = true;
        $dryRun        = false;
    } elseif ($arg === '--acquire-lock') {
        $acquireLock = true;
    } elseif ($arg === '--no-lock') {
        $noLockRequested = true;
        $acquireLock     = false;
    } elseif ($arg === '--skip-file-log' || $arg === '--no-file-log') {
        $skipFileLog = true;
    } elseif (preg_match('/^--(?:max-orders|limit)=(.*)$/', $arg, $m)) {
        $rawNum = trim($m[1]);
        if (!preg_match('/^\d+$/', $rawNum) || (int)$rawNum < 1) {
            $emitError('invalid_max_orders', 'Tham số --max-orders phải là số nguyên dương từ 1 đến ' . BO_HOLD_RELEASE_HARD_MAX_ORDERS . '.', 2);
        }
        $maxOrders = max(1, min(BO_HOLD_RELEASE_HARD_MAX_ORDERS, (int)$rawNum));
    } elseif (preg_match('/^--source=(.+)$/', $arg, $m)) {
        $src = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($m[1])) ?? '';
        if ($src !== '') {
            $triggerSource = $src;
        }
    } elseif (preg_match('/^--lock-timeout=(\d+)$/', $arg, $m)) {
        $lockTimeoutSec = max(0, min(10, (int)$m[1]));
    } elseif (preg_match('/^--hotel-id=(.+)$/', $arg, $m)) {
        foreach (explode(',', $m[1]) as $tok) {
            $hid = (int)trim($tok);
            if ($hid > 0) {
                $hotelIds[] = $hid;
            }
        }
    } elseif (preg_match('/^--booking-id=(.+)$/', $arg, $m)) {
        foreach (explode(',', $m[1]) as $tok) {
            $bid = (int)trim($tok);
            if ($bid > 0) {
                $bookingIds[] = $bid;
            }
        }
    } elseif ($arg === '--allow-protected-override') {
        $allowProtectedOverride = true;
    } elseif (preg_match('/^--reason=(.+)$/', $arg, $m)) {
        $overrideReason = trim($m[1]);
    } elseif (preg_match('/^--owner-approval=(.+)$/', $arg, $m)) {
        $ownerApprovalRef = trim($m[1]);
    } elseif (preg_match('/^--idempotency-key=(.+)$/', $arg, $m)) {
        $idempotencyKey = trim($m[1]);
    } elseif (preg_match('/^--reference-now=(.+)$/', $arg, $m)) {
        $ref = trim($m[1]);
        if ($ref === '' || strtotime($ref) === false) {
            $emitError('invalid_reference_now', 'Tham số --reference-now không hợp lệ (định dạng YYYY-MM-DD HH:MM:SS).', 2);
        }
        $referenceNow = date('Y-m-d H:i:s', strtotime($ref));
    } elseif (preg_match('/^--ipn-grace-minutes=(\d+)$/', $arg, $m)) {
        $ipnGraceMinutes = max(1, min(180, (int)$m[1]));
    } elseif (preg_match('/^--log-file=(.+)$/', $arg, $m)) {
        $logFile = trim($m[1]);
    } else {
        $emitError('unknown_argument', 'Tham số dòng lệnh không hợp lệ: ' . $arg . ' (dùng --help để xem hướng dẫn).', 2);
    }
}

if ($showHelp) {
    echo json_encode([
        'ok'               => true,
        'task'             => 'BookingOne_ReleaseExpiredHolds',
        'usage'            => 'php database/cron_release_expired_holds.php [--dry-run|--apply] [--max-orders=50] [--acquire-lock] [--source=windows_task_scheduler] [--hotel-id=2] [--booking-id=465] [--idempotency-key=KEY] [--reference-now="YYYY-MM-DD HH:MM:SS"] [--ipn-grace-minutes=20] [--skip-file-log]',
        'default'          => 'dry-run (safe read-only preview), --max-orders=50 (hard cap 50), GET_LOCK enabled, protected bookings skipped',
        'override_policy'  => 'Protected override strictly requires: --apply --booking-id=<SINGLE_ID> --allow-protected-override --owner-approval=<REF> --reason="<>=8 chars>" (NEVER allowed in batch mode)',
        'scheduler_policy' => '\\BookingOne_ReleaseExpiredHolds runs safe --apply --acquire-lock --max-orders=50 --source=windows_task_scheduler under Owner-approved OA-02 (after OA-03); manual invocations without flags default to --dry-run',
        'safety_criteria'  => boGetHoldReleaseSafetyCriteriaSpec(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

if ($explicitDryRun && $explicitApply) {
    $emitError('conflict_flags', 'Không được truyền đồng thời --dry-run và --apply.', 2);
}

if (!$dryRun && $noLockRequested) {
    $emitError('lock_required_for_apply', 'Chế độ --apply bắt buộc khóa đồng thời GET_LOCK (không cho phép --no-lock).', 2);
}

$bookingIds = array_values(array_unique($bookingIds));
$hotelIds   = array_values(array_unique($hotelIds));

// Criterion (3): Enforce explicit single-ID owner-approved override rule at CLI boundary
if ($allowProtectedOverride) {
    if ($dryRun) {
        $emitError('override_requires_apply', 'Tham số --allow-protected-override chỉ áp dụng cùng --apply và đúng 1 --booking-id.', 2);
    }
    if (count($bookingIds) !== 1) {
        $emitError('batch_override_forbidden', 'Cấm ghi đè khóa bảo vệ ở chế độ hàng loạt — bắt buộc chỉ định đúng 1 --booking-id=<ID>.', 2);
    }
    if ($ownerApprovalRef === '' || mb_strlen($ownerApprovalRef, 'UTF-8') < 4) {
        $emitError('missing_owner_approval', 'Khi dùng --allow-protected-override bắt buộc truyền --owner-approval="<mã phê duyệt chủ dự án>".', 2);
    }
    if (mb_strlen($overrideReason, 'UTF-8') < 8) {
        $emitError('invalid_override_reason', 'Khi dùng --allow-protected-override bắt buộc truyền --reason="<lý do tối thiểu 8 ký tự>".', 2);
    }
}

if ($triggerSource === '') {
    $triggerSource = $dryRun ? 'cli_dry_run' : ($allowProtectedOverride ? 'cli_single_owner_override' : 'cli_scheduler');
}

if (strtolower(trim((string)DB_USER)) === 'root') {
    $emitError('forbidden_db_user', 'Từ chối kết nối CSDL bằng tài khoản root — bắt buộc sử dụng tài khoản tối thiểu (bookingone_app).', 2);
}

$dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
$db  = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
$db->exec("SET time_zone = '+07:00'");

$actorRole = $allowProtectedOverride ? 'cli_admin' : 'system';
$res       = boExecuteControlledExpiredHoldRelease($db, [
    'dry_run'                  => $dryRun,
    'max_orders'               => $maxOrders,
    'trigger_source'           => $triggerSource,
    'actor_id'                 => null,
    'actor_role'               => $actorRole,
    'hotel_ids'                => $hotelIds,
    'booking_ids'              => $bookingIds,
    'allow_protected_override' => $allowProtectedOverride,
    'single_id_explicit'       => ($allowProtectedOverride && count($bookingIds) === 1),
    'override_reason'          => $overrideReason,
    'owner_approval_ref'       => $ownerApprovalRef,
    'idempotency_key'          => $idempotencyKey,
    'reference_now'            => $referenceNow,
    'ipn_grace_minutes'        => $ipnGraceMinutes,
    'acquire_lock'             => $acquireLock,
    'lock_timeout'             => $lockTimeoutSec,
    'record_sweep_history'     => !$dryRun,
    'write_file_log'           => !$dryRun && !$skipFileLog,
]);

$rescheduleExpiryRes = [
    'success'             => true,
    'dry_run'             => $dryRun,
    'scanned_count'       => 0,
    'expired_count'       => 0,
    'expired_request_ids' => [],
    'skipped'             => false,
    'error'               => null,
];
if (
    empty($res['locked'])
    && !$allowProtectedOverride
    && empty($bookingIds)
    && function_exists('boExpirePendingDateChangeRequests')
) {
    try {
        $rescheduleExpiryRes = boExpirePendingDateChangeRequests($db, $dryRun, 100);
    } catch (Throwable $reExpErr) {
        $rescheduleExpiryRes['success'] = false;
        $rescheduleExpiryRes['error']   = $reExpErr->getMessage();
    }
} else {
    $rescheduleExpiryRes['skipped'] = true;
}

$status     = (string)($res['status'] ?? 'unknown');
$exitCode   = in_array($status, ['failed', 'forbidden', 'forbidden_override', 'invalid_override_reason', 'batch_override_forbidden'], true) ? 1 : 0;
$durationMs = (int)round((microtime(true) - $startedAtMicro) * 1000);

$logPayload = [
    'timestamp'                 => date('c'),
    'task'                      => 'BookingOne_ReleaseExpiredHolds',
    'mode'                      => $dryRun ? 'dry_run' : 'apply',
    'db_name'                   => DB_NAME,
    'db_user'                   => DB_USER,
    'db_env_source'             => defined('BOOKINGONE_DB_ENV_SOURCE') ? BOOKINGONE_DB_ENV_SOURCE : 'unknown',
    'trigger_source'            => $triggerSource,
    'run_id'                    => $res['run_id'] ?? null,
    'status'                    => $status,
    'ok'                        => !empty($res['success']),
    'locked'                    => !empty($res['locked']),
    'lock_name'                 => $res['lock_name'] ?? BO_HOLD_RELEASE_LOCK_NAME,
    'lock_checked'              => (bool)($res['lock_checked'] ?? $acquireLock),
    'lock_acquired'             => (bool)($res['lock_acquired'] ?? false),
    'max_orders'                => $maxOrders,
    'hard_max_orders'           => BO_HOLD_RELEASE_HARD_MAX_ORDERS,
    'scanned_count'             => (int)($res['scanned_count'] ?? 0),
    'eligible_count'            => (int)($res['eligible_count'] ?? 0),
    'released_count'            => (int)($res['released_count'] ?? 0),
    'released_rooms_count'      => (int)($res['released_rooms_count'] ?? 0),
    'protected_skipped_count'   => (int)($res['protected_skipped_count'] ?? 0),
    'paid_protected_count'      => (int)($res['paid_protected_count'] ?? 0),
    'reconciling_skipped_count' => (int)($res['reconciling_skipped_count'] ?? 0),
    'protected_booking_ids'             => boGetProtectedBookingHoldIds(),
    'rollback_payload_count'            => count((array)($res['rollback_payload'] ?? [])),
    'expired_reschedule_requests_scanned' => (int)($rescheduleExpiryRes['scanned_count'] ?? 0),
    'expired_reschedule_requests_count'   => (int)($rescheduleExpiryRes['expired_count'] ?? 0),
    'expired_reschedule_request_ids'      => array_map('intval', (array)($rescheduleExpiryRes['expired_request_ids'] ?? [])),
    'scheduler_policy'                  => '\\BookingOne_ReleaseExpiredHolds runs safe --apply --acquire-lock --max-orders=50 --source=windows_task_scheduler under Owner-approved OA-02 (after OA-03); manual invocations without flags default to --dry-run',
    'duration_ms'               => $durationMs,
    'exit_code'                 => $exitCode,
    'message'                   => $res['message'] ?? '',
    'error'                     => $res['error'] ?? null,
];

if (!$skipFileLog && trim($logFile) !== '') {
    $logDir = dirname($logFile);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    @file_put_contents(
        $logFile,
        json_encode($logPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

echo json_encode($logPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;

exit($exitCode);
