<?php
/**
 * database/cron_process_email_queue.php
 * [BC174 / WR-BOOK-016] Hardened CLI runner for \BookingOne_ProcessEmailQueue.
 *
 * Security & operational guarantees:
 * - Strictly CLI-only (HTTP access receives 403 Forbidden).
 * - Uses least-privilege DB user (bookingone_app via config/database.php; explicitly refuses root).
 * - Manual invocation without flags defaults to safe --dry-run (0 DB writes, 0 SMTP calls).
 * - Supports --dry-run, --execute (and --apply alias), --batch=20 (and --batch-size=20, hard cap 50),
 *   --transport=smtp|qa_sink, --acquire-lock, --stale-minutes=5, --source=..., --only-self-test, --dedup-prefix=...
 * - Enforces MySQL GET_LOCK('bookingone_email_queue_lock', 0) on execute/apply mode.
 * - Appends sanitized JSONL metrics to database/logs/process_email_queue.log (ZERO recipient PII or SMTP secrets).
 *
 * Zero UTF-8 BOM. PHP 8.0+ compatible.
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
require_once __DIR__ . '/../booking_khach_san/includes/email-queue-functions.php';
require_once __DIR__ . '/../booking_khach_san/includes/mail-functions.php';

$dryRun         = true;
$explicitDryRun = false;
$explicitExec   = false;
$batchSize      = BO_EMAIL_QUEUE_DEFAULT_BATCH_SIZE; // 20
$transport      = 'smtp';
$acquireLock    = true;
$noLockReq      = false;
$lockTimeoutSec = 0;
$staleMinutes   = BO_EMAIL_QUEUE_STALE_LOCK_MINUTES; // 5
$triggerSource  = '';
$onlySelfTest   = false;
$loaiEmail      = null;
$dedupPrefix    = null;
$skipFileLog    = false;
$showHelp       = false;
$logFile        = __DIR__ . '/logs/process_email_queue.log';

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
    } elseif ($arg === '--execute' || $arg === '--apply') {
        $explicitExec = true;
        $dryRun       = false;
    } elseif ($arg === '--acquire-lock') {
        $acquireLock = true;
    } elseif ($arg === '--no-lock') {
        $noLockReq   = true;
        $acquireLock = false;
    } elseif ($arg === '--only-self-test') {
        $onlySelfTest = true;
    } elseif ($arg === '--skip-file-log' || $arg === '--no-file-log') {
        $skipFileLog = true;
    } elseif (preg_match('/^--(?:batch|batch-size|limit)=(.*)$/', $arg, $m)) {
        $rawNum = trim($m[1]);
        if (!preg_match('/^\d+$/', $rawNum) || (int)$rawNum < 1) {
            $emitError('invalid_batch_size', 'Tham số --batch phải là số nguyên dương từ 1 đến ' . BO_EMAIL_QUEUE_HARD_MAX_BATCH_SIZE . '.', 2);
        }
        $batchSize = max(1, min(BO_EMAIL_QUEUE_HARD_MAX_BATCH_SIZE, (int)$rawNum));
    } elseif (preg_match('/^--transport=(.+)$/', $arg, $m)) {
        $tr = strtolower(trim($m[1]));
        if (!in_array($tr, ['smtp', 'qa_sink'], true)) {
            $emitError('invalid_transport', 'Tham số --transport chỉ chấp nhận smtp hoặc qa_sink.', 2);
        }
        $transport = $tr;
    } elseif (preg_match('/^--stale-minutes=(\d+)$/', $arg, $m)) {
        $staleMinutes = max(1, min(1440, (int)$m[1]));
    } elseif (preg_match('/^--lock-timeout=(\d+)$/', $arg, $m)) {
        $lockTimeoutSec = max(0, min(10, (int)$m[1]));
    } elseif (preg_match('/^--source=(.+)$/', $arg, $m)) {
        $src = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($m[1])) ?? '';
        if ($src !== '') {
            $triggerSource = $src;
        }
    } elseif (preg_match('/^--loai-email=(.+)$/', $arg, $m)) {
        $loaiEmail = boNormalizeQueueEmailType($m[1]);
    } elseif (preg_match('/^--dedup-prefix=(.+)$/', $arg, $m)) {
        $pfx = trim($m[1]);
        if ($pfx !== '') {
            $dedupPrefix = substr($pfx, 0, 80);
        }
    } elseif (preg_match('/^--log-file=(.+)$/', $arg, $m)) {
        $logFile = trim($m[1]);
    } else {
        $emitError('unknown_argument', 'Tham số dòng lệnh không hợp lệ: ' . $arg . ' (dùng --help để xem hướng dẫn).', 2);
    }
}

if ($showHelp) {
    echo json_encode([
        'ok'               => true,
        'task'             => 'BookingOne_ProcessEmailQueue',
        'usage'            => 'php database/cron_process_email_queue.php [--dry-run|--execute|--apply] [--batch=20] [--transport=smtp|qa_sink] [--acquire-lock] [--stale-minutes=5] [--source=windows_task_scheduler] [--only-self-test] [--dedup-prefix=PREFIX] [--skip-file-log]',
        'default'          => '--dry-run --batch=20 --transport=smtp --acquire-lock (0 DB writes, 0 SMTP calls)',
        'scheduler_policy' => '\\BookingOne_ProcessEmailQueue runs every 5 minutes via silent wscript.exe/run_hidden.vbs -> run_email_queue.bat --execute --acquire-lock --batch=20 --transport=smtp --source=windows_task_scheduler',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

if ($explicitDryRun && $explicitExec) {
    $emitError('conflict_flags', 'Không được truyền đồng thời --dry-run và --execute/--apply.', 2);
}

if (!$dryRun && $noLockReq) {
    $emitError('lock_required_for_execute', 'Chế độ --execute/--apply bắt buộc bật khóa đồng thời GET_LOCK (không cho phép --no-lock).', 2);
}

if ($triggerSource === '') {
    $triggerSource = $dryRun ? 'cli_dry_run' : 'cli_execute';
}

if (strtolower(trim((string)DB_USER)) === 'root') {
    $emitError('forbidden_db_user', 'Từ chối kết nối CSDL bằng tài khoản root — bắt buộc sử dụng tài khoản tối thiểu (bookingone_app).', 2);
}

try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
    $db  = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $db->exec("SET time_zone = '+07:00'");
} catch (Throwable $connErr) {
    $emitError('db_connect_failed', 'Không thể kết nối CSDL: ' . $connErr->getMessage(), 1);
}

$res = boProcessEmailQueueBatch($db, [
    'dry_run'        => $dryRun,
    'batch_size'     => $batchSize,
    'transport'      => $transport,
    'acquire_lock'   => $acquireLock,
    'lock_timeout'   => $lockTimeoutSec,
    'stale_minutes'  => $staleMinutes,
    'only_self_test' => $onlySelfTest,
    'loai_email'     => $loaiEmail,
    'dedup_prefix'   => $dedupPrefix,
]);

$queueStats = boGetEmailQueueStats($db);
$exitCode   = !empty($res['ok']) ? 0 : 1;
$durationMs = (int)round((microtime(true) - $startedAtMicro) * 1000);

// Structured JSONL log payload: ZERO recipient emails, ZERO subjects, ZERO SMTP secrets!
$logPayload = [
    'timestamp'         => date('c'),
    'task'              => 'BookingOne_ProcessEmailQueue',
    'mode'              => $dryRun ? 'dry_run' : 'execute',
    'transport'         => $transport,
    'trigger_source'    => $triggerSource,
    'db_name'           => DB_NAME,
    'db_user'           => DB_USER,
    'db_env_source'     => defined('BOOKINGONE_DB_ENV_SOURCE') ? BOOKINGONE_DB_ENV_SOURCE : 'unknown',
    'ok'                => !empty($res['ok']),
    'status'            => (string)($res['status'] ?? 'unknown'),
    'worker_token'      => (string)($res['worker_token'] ?? ''),
    'lock_name'         => (string)($res['lock_name'] ?? BO_EMAIL_QUEUE_LOCK_NAME),
    'lock_checked'      => (bool)($res['lock_checked'] ?? $acquireLock),
    'lock_acquired'     => (bool)($res['lock_acquired'] ?? false),
    'locked'            => !empty($res['locked']),
    'batch_size'        => $batchSize,
    'stale_minutes'     => $staleMinutes,
    'due_count'         => isset($res['due_count']) ? (int)$res['due_count'] : null,
    'stale_locks_found' => isset($res['stale_locks_found']) ? (int)$res['stale_locks_found'] : null,
    'recovered_stale'   => (int)($res['recovered_stale'] ?? 0),
    'claimed_count'     => (int)($res['claimed_count'] ?? 0),
    'processed_count'   => (int)($res['processed_count'] ?? 0),
    'sent_count'        => (int)($res['sent_count'] ?? 0),
    'retrying_count'    => (int)($res['retrying_count'] ?? 0),
    'failed_perm_count' => (int)($res['failed_perm_count'] ?? 0),
    'skipped_count'     => (int)($res['skipped_count'] ?? 0),
    'queue_snapshot'    => [
        'total'            => (int)($queueStats['total'] ?? 0),
        'queued'           => (int)($queueStats['queued'] ?? 0),
        'processing'       => (int)($queueStats['processing'] ?? 0),
        'retrying'         => (int)($queueStats['retrying'] ?? 0),
        'sent'             => (int)($queueStats['sent'] ?? 0),
        'failed_permanent' => (int)($queueStats['failed_permanent'] ?? 0),
        'due_now'          => (int)($queueStats['due_now'] ?? 0),
        'stale_locks'      => (int)($queueStats['stale_locks'] ?? 0),
    ],
    'duration_ms'       => $durationMs,
    'exit_code'         => $exitCode,
    'error'             => $res['error'] ?? null,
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
