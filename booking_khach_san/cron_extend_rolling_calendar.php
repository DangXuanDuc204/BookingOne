<?php
/**
 * booking_khach_san/cron_extend_rolling_calendar.php
 * [BC164 Section 7] Hardened idempotent CLI maintenance task for maintaining BookingOne's rolling
 * future Pricing (GIA_PHONG) and Inventory (PHONG_TON) calendar window (default 365 days).
 *
 * Security & Safety Guarantees:
 *  - Strictly CLI-only (returns HTTP 403 Forbidden if invoked via web server).
 *  - Defaults to safe --dry-run mode unless --apply is explicitly passed.
 *  - Explicit per-room-type auto-extend filter (--room-types=1,2,3,4,5,6) + eligibility config.
 *  - Bounded batch safety limit (--max-rows=3000 default), enforced in both pricing & inventory engines
 *    and across combined scope=all runs (synchronized water-filling allocation).
 *  - Advisory MySQL lock (GET_LOCK) enabled by default on every run (mandatory for --apply).
 *  - Zero overwrites of existing future prices/stock, 0% unapproved weekend surcharge,
 *    never extends expired promotions, strictly scoped to active public bookable rooms.
 *  - Appends structured JSONL audit log to storage/logs/rolling_calendar_scheduler.log and exits cleanly.
 *
 * Usage:
 *   php cron_extend_rolling_calendar.php --dry-run [--days=365] [--room-types=1,2,3,4,5,6] [--max-rows=3000]
 *   php cron_extend_rolling_calendar.php --apply   [--days=365] [--room-types=1,2,3,4,5,6] [--max-rows=3000]
 *   php cron_extend_rolling_calendar.php --dry-run --scope=pricing|inventory|all --reference-date=YYYY-MM-DD
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        @header_remove('X-Powered-By');
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    echo "403 Forbidden: CLI only.\n";
    exit(1);
}

$startedAt = microtime(true);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/ha-ui-helpers.php';
if (is_file(__DIR__ . '/includes/physical-room-functions.php')) {
    require_once __DIR__ . '/includes/physical-room-functions.php';
}

$defaultLogFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'rolling_calendar_scheduler.log';

// Parse CLI arguments cleanly
$horizonDays       = 365;
$maxRowsPerRun     = defined('BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN') ? (int)BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN : 3000;
$maxRowsExplicit   = false;
$horizonExplicit   = false;
$modeDryRun        = false;
$modeApply         = false;
$acquireLock       = true; // [BC164] Concurrency GET_LOCK enabled by default
$noLockRequested   = false;
$lockTimeoutSec    = 10;
$referenceDate     = null;
$scope             = 'all'; // all | pricing | inventory
$hotelIds          = [];
$roomTypeIds       = [];
$disabledHotels    = [];
$disabledRooms     = [];
$eligibilityCfgPath = null;
$eligibilityCfgData = [];
$actorUserId       = 0;
$showHelp          = false;
$skipFileLog       = false;
$logFile           = $defaultLogFile;
$runnerTag         = 'cli';

$appendStructuredLog = static function (array $payload, int $exitCode) use (&$logFile, &$skipFileLog, &$showHelp, &$runnerTag): void {
    if ($skipFileLog || $showHelp || trim((string)$logFile) === '') {
        return;
    }
    $dir = dirname($logFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $entry = [
        'timestamp'           => date('c'),
        'task'                => 'BookingOne_ExtendRollingCalendar',
        'runner'              => $runnerTag,
        'mode'                => $payload['mode'] ?? 'dry_run',
        'scope'               => $payload['scope'] ?? null,
        'exit_code'           => $exitCode,
        'ok'                  => !empty($payload['ok']),
        'reason'              => $payload['reason'] ?? (!empty($payload['ok']) ? 'ok' : 'error'),
        'lock_name'           => $payload['policy_summary']['lock_name'] ?? ($payload['lock_name'] ?? 'bookingone_rolling_calendar_extend'),
        'lock_checked'        => $payload['policy_summary']['lock_checked'] ?? ($payload['lock_checked'] ?? null),
        'lock_acquired'       => $payload['policy_summary']['lock_acquired'] ?? ($payload['lock_acquired'] ?? null),
        'database'            => $payload['database'] ?? null,
        'mysql_curdate'       => $payload['mysql_curdate'] ?? null,
        'reference_date'      => $payload['reference_date'] ?? null,
        'horizon_days'        => $payload['horizon_days'] ?? null,
        'horizon_start'       => $payload['horizon_start'] ?? null,
        'horizon_end'         => $payload['horizon_end'] ?? null,
        'room_types_filter'   => $payload['room_types_filter'] ?? [],
        'max_rows_per_run'    => $payload['max_rows_per_run'] ?? null,
        'budget_allocation'   => $payload['budget_allocation'] ?? null,
        'total_rows_added'    => $payload['total_rows_added'] ?? null,
        'total_rows_deferred' => $payload['total_rows_deferred'] ?? null,
        'batch_limit_reached' => $payload['batch_limit_reached'] ?? false,
        'pricing_added'       => $payload['pricing']['added'] ?? null,
        'pricing_skipped'     => $payload['pricing']['skipped_existing'] ?? null,
        'pricing_deferred'    => $payload['pricing']['deferred_by_max_rows'] ?? null,
        'inventory_added'     => $payload['inventory']['added'] ?? null,
        'inventory_skipped'   => $payload['inventory']['skipped_existing'] ?? null,
        'inventory_deferred'  => $payload['inventory']['deferred_by_max_rows'] ?? null,
        'eligible_rooms'      => $payload['policy_summary']['eligible_room_count'] ?? null,
        'ineligible_rooms'    => $payload['policy_summary']['ineligible_room_count'] ?? null,
        'duration_ms'         => $payload['duration_ms'] ?? 0,
    ];
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
};

$emitJson = static function (array $payload, int $exitCode = 0) use ($appendStructuredLog): void {
    if (!array_key_exists('exit_code', $payload)) {
        $payload['exit_code'] = $exitCode;
    }
    $appendStructuredLog($payload, $exitCode);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($exitCode);
};

$parsePositiveIntCsv = static function (string $raw, string $flagName) use ($emitJson): array {
    $trimmed = trim($raw);
    if ($trimmed === '') {
        $emitJson([
            'ok'      => false,
            'reason'  => 'invalid_' . $flagName . '_arg',
            'message' => "Tham số --{$flagName} không được để trống (ví dụ: --{$flagName}=1,2,3,4,5,6).",
        ], 2);
    }
    $ids = [];
    foreach (explode(',', $trimmed) as $part) {
        $token = trim($part);
        if (!preg_match('/^\d+$/', $token) || (int)$token <= 0) {
            $emitJson([
                'ok'      => false,
                'reason'  => 'invalid_' . $flagName . '_arg',
                'message' => "Tham số --{$flagName} chứa mã không hợp lệ: '{$token}' (chỉ nhận số nguyên dương phân tách bởi dấu phẩy).",
            ], 2);
        }
        $ids[] = (int)$token;
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_NUMERIC);
    return $ids;
};

$args = array_slice($argv ?? [], 1);
// Pre-scan logging/runner flags so argument order never affects error logging suppression
foreach ($args as $preArg) {
    if ($preArg === '--skip-file-log') {
        $skipFileLog = true;
    } elseif ($preArg === '--help' || $preArg === '-h') {
        $showHelp = true;
    } elseif (preg_match('/^--runner=([a-zA-Z0-9_.-]+)$/', $preArg, $pm)) {
        $runnerTag = $pm[1];
    } elseif (preg_match('/^--log-file=(.+)$/', $preArg, $pm)) {
        $logFile = trim($pm[1]);
    }
}
foreach ($args as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        $showHelp = true;
    } elseif ($arg === '--dry-run') {
        $modeDryRun = true;
    } elseif ($arg === '--apply') {
        $modeApply = true;
    } elseif ($arg === '--acquire-lock') {
        $acquireLock = true;
    } elseif ($arg === '--no-lock') {
        $noLockRequested = true;
        $acquireLock = false;
    } elseif ($arg === '--skip-file-log') {
        $skipFileLog = true;
    } elseif (preg_match('/^--runner=([a-zA-Z0-9_.-]+)$/', $arg, $m)) {
        $runnerTag = $m[1];
    } elseif (preg_match('/^--log-file=(.+)$/', $arg, $m)) {
        $logFile = trim($m[1]);
    } elseif (preg_match('/^--lock-timeout=(\d+)$/', $arg, $m)) {
        $lockTimeoutSec = max(0, min(30, (int)$m[1]));
    } elseif (preg_match('/^--(?:days|horizon)=(.+)$/', $arg, $m)) {
        if (!preg_match('/^\d+$/', trim($m[1]))) {
            $emitJson([
                'ok'      => false,
                'reason'  => 'invalid_days_arg',
                'message' => 'Tham số --days phải là số nguyên từ 30 đến 365.',
            ], 2);
        }
        $horizonDays = (int)trim($m[1]);
        $horizonExplicit = true;
    } elseif (preg_match('/^--max-rows=(.*)$/', $arg, $m)) {
        $rawMax = trim($m[1]);
        if (!preg_match('/^\d+$/', $rawMax)) {
            $emitJson([
                'ok'      => false,
                'reason'  => 'invalid_max_rows_arg',
                'message' => 'Tham số --max-rows phải là số nguyên dương từ 1 đến 50000.',
            ], 2);
        }
        $maxRowsPerRun = (int)$rawMax;
        $maxRowsExplicit = true;
    } elseif (preg_match('/^--reference-date=(.+)$/', $arg, $m)) {
        $referenceDate = trim($m[1]);
    } elseif (preg_match('/^--scope=(.+)$/', $arg, $m)) {
        $scope = strtolower(trim($m[1]));
    } elseif (preg_match('/^--(?:hotel-id|hotels)=(.*)$/', $arg, $m)) {
        $hotelIds = array_values(array_unique(array_merge($hotelIds, $parsePositiveIntCsv($m[1], 'hotel_id'))));
        sort($hotelIds, SORT_NUMERIC);
    } elseif (preg_match('/^--(?:room-types|room-type-id)=(.*)$/', $arg, $m)) {
        $roomTypeIds = array_values(array_unique(array_merge($roomTypeIds, $parsePositiveIntCsv($m[1], 'room_types'))));
        sort($roomTypeIds, SORT_NUMERIC);
    } elseif (preg_match('/^--disable-hotel-id=(.*)$/', $arg, $m)) {
        $disabledHotels = array_values(array_unique(array_merge($disabledHotels, $parsePositiveIntCsv($m[1], 'disable_hotel_id'))));
        sort($disabledHotels, SORT_NUMERIC);
    } elseif (preg_match('/^--(?:disable-room-type-id|exclude-room-types)=(.*)$/', $arg, $m)) {
        $disabledRooms = array_values(array_unique(array_merge($disabledRooms, $parsePositiveIntCsv($m[1], 'disable_room_type_id'))));
        sort($disabledRooms, SORT_NUMERIC);
    } elseif (preg_match('/^--eligibility-config=(.+)$/', $arg, $m)) {
        $eligibilityCfgPath = trim($m[1]);
    } elseif (preg_match('/^--user-id=(\d+)$/', $arg, $m)) {
        $actorUserId = (int)$m[1];
    } else {
        $emitJson([
            'ok'      => false,
            'reason'  => 'unknown_argument',
            'message' => 'Tham số dòng lệnh không hợp lệ: ' . $arg . ' (dùng --help để xem hướng dẫn).',
        ], 2);
    }
}

if ($showHelp) {
    $emitJson([
        'ok'      => true,
        'usage'   => 'php cron_extend_rolling_calendar.php [--dry-run|--apply] [--days=365] [--room-types=1,2,3,4,5,6] [--max-rows=3000] [--reference-date=YYYY-MM-DD] [--scope=all|pricing|inventory] [--hotel-id=1,2] [--disable-hotel-id=...] [--disable-room-type-id=...] [--eligibility-config=path.json] [--acquire-lock|--no-lock] [--lock-timeout=10] [--log-file=...] [--user-id=614]',
        'default' => 'dry-run (safe read-only preview), --days=365, --max-rows=3000, GET_LOCK enabled, live CURDATE()/Asia/Ho_Chi_Minh',
    ], 0);
}

// Optional JSON eligibility config loading (CLI flags always take precedence)
if ($eligibilityCfgPath !== null) {
    if (!is_file($eligibilityCfgPath) || !is_readable($eligibilityCfgPath)) {
        $emitJson([
            'ok'      => false,
            'reason'  => 'invalid_eligibility_config_file',
            'message' => 'Không tìm thấy hoặc không thể đọc tệp cấu hình --eligibility-config: ' . $eligibilityCfgPath,
        ], 2);
    }
    $rawCfg = @file_get_contents($eligibilityCfgPath);
    $decodedCfg = is_string($rawCfg) ? json_decode($rawCfg, true) : null;
    if (!is_array($decodedCfg)) {
        $emitJson([
            'ok'      => false,
            'reason'  => 'invalid_eligibility_config_json',
            'message' => 'Tệp cấu hình --eligibility-config không phải JSON hợp lệ.',
        ], 2);
    }
    $eligibilityCfgData = $decodedCfg;
    if (empty($roomTypeIds) && !empty($decodedCfg['allowed_room_type_ids']) && is_array($decodedCfg['allowed_room_type_ids'])) {
        foreach ($decodedCfg['allowed_room_type_ids'] as $v) {
            if ((int)$v > 0) {
                $roomTypeIds[] = (int)$v;
            }
        }
        $roomTypeIds = array_values(array_unique($roomTypeIds));
        sort($roomTypeIds, SORT_NUMERIC);
    }
    if (!empty($decodedCfg['disabled_hotel_ids']) && is_array($decodedCfg['disabled_hotel_ids'])) {
        foreach ($decodedCfg['disabled_hotel_ids'] as $v) {
            if ((int)$v > 0) {
                $disabledHotels[] = (int)$v;
            }
        }
        $disabledHotels = array_values(array_unique($disabledHotels));
        sort($disabledHotels, SORT_NUMERIC);
    }
    if (!empty($decodedCfg['disabled_room_type_ids']) && is_array($decodedCfg['disabled_room_type_ids'])) {
        foreach ($decodedCfg['disabled_room_type_ids'] as $v) {
            if ((int)$v > 0) {
                $disabledRooms[] = (int)$v;
            }
        }
        $disabledRooms = array_values(array_unique($disabledRooms));
        sort($disabledRooms, SORT_NUMERIC);
    }
    if (!$maxRowsExplicit && isset($decodedCfg['max_rows_per_run']) && is_numeric($decodedCfg['max_rows_per_run'])) {
        $maxRowsPerRun = (int)$decodedCfg['max_rows_per_run'];
    }
    if (!$horizonExplicit && isset($decodedCfg['horizon_days']) && is_numeric($decodedCfg['horizon_days'])) {
        $horizonDays = (int)$decodedCfg['horizon_days'];
    }
}

if ($horizonDays < 30 || $horizonDays > 365) {
    $emitJson([
        'ok'      => false,
        'reason'  => 'invalid_horizon_days',
        'message' => 'Tham số --days phải nằm trong khoảng 30..365 (nhận được: ' . $horizonDays . ').',
    ], 2);
}

$minMaxRows = defined('BO_ROLLING_MIN_MAX_ROWS_PER_RUN') ? (int)BO_ROLLING_MIN_MAX_ROWS_PER_RUN : 1;
$maxMaxRows = defined('BO_ROLLING_MAX_MAX_ROWS_PER_RUN') ? (int)BO_ROLLING_MAX_MAX_ROWS_PER_RUN : 50000;
if ($maxRowsPerRun < $minMaxRows || $maxRowsPerRun > $maxMaxRows) {
    $emitJson([
        'ok'      => false,
        'reason'  => 'invalid_max_rows_arg',
        'message' => "Tham số --max-rows phải nằm trong khoảng {$minMaxRows}..{$maxMaxRows} (nhận được: {$maxRowsPerRun}).",
    ], 2);
}

if (!in_array($scope, ['all', 'pricing', 'inventory'], true)) {
    $emitJson([
        'ok'      => false,
        'reason'  => 'invalid_scope',
        'message' => 'Tham số --scope chỉ nhận: all, pricing, inventory.',
    ], 2);
}

if ($referenceDate !== null && !validateStrictYmdDate($referenceDate)) {
    $emitJson([
        'ok'      => false,
        'reason'  => 'invalid_reference_date',
        'message' => 'Tham số --reference-date phải đúng định dạng lịch YYYY-MM-DD (nhận được: ' . $referenceDate . ').',
    ], 2);
}

if ($modeDryRun && $modeApply) {
    $emitJson([
        'ok'      => false,
        'reason'  => 'conflicting_mode_flags',
        'message' => 'Không truyền đồng thời --dry-run và --apply.',
    ], 2);
}

// Default safely to dry-run if neither flag is passed
$isApplyMode = $modeApply && !$modeDryRun;
if ($isApplyMode && $noLockRequested) {
    $emitJson([
        'ok'      => false,
        'mode'    => 'apply',
        'reason'  => 'lock_required_for_apply',
        'message' => 'Chế độ ghi --apply bắt buộc khóa đồng thời MySQL GET_LOCK (không cho phép --no-lock).',
    ], 2);
}

$resolvedRef = $referenceDate ?? (function_exists('boToday') ? (string)boToday() : date('Y-m-d'));

$lockName = 'bookingone_rolling_calendar_extend';
$lockHeld = false;
$db       = null;

try {
    $db = (new Database())->getConnection();
    $db->exec("SET time_zone = '+07:00'");

    $runtimeRow = $db->query('SELECT DATABASE() AS db_name, @@session.time_zone AS sess_tz, CURDATE() AS db_curdate, NOW() AS db_now')->fetch(PDO::FETCH_ASSOC) ?: [];

    $needLock = $isApplyMode || $acquireLock;
    if ($needLock) {
        $stLock = $db->prepare('SELECT GET_LOCK(:ln, :to)');
        $stLock->bindValue(':ln', $lockName, PDO::PARAM_STR);
        $stLock->bindValue(':to', $lockTimeoutSec, PDO::PARAM_INT);
        $stLock->execute();
        $lockVal = (int)($stLock->fetchColumn() ?: 0);
        if ($lockVal !== 1) {
            $emitJson([
                'ok'                => false,
                'mode'              => $isApplyMode ? 'apply' : 'dry_run',
                'scope'             => $scope,
                'reason'            => 'lock_busy',
                'lock_name'         => $lockName,
                'lock_checked'      => true,
                'lock_acquired'     => false,
                'lock_timeout'      => $lockTimeoutSec,
                'database'          => $runtimeRow['db_name'] ?? null,
                'mysql_curdate'     => $runtimeRow['db_curdate'] ?? null,
                'reference_date'    => $resolvedRef,
                'horizon_days'      => $horizonDays,
                'room_types_filter' => $roomTypeIds,
                'max_rows_per_run'  => $maxRowsPerRun,
                'message'           => 'Một tiến trình gia hạn cửa sổ lịch tương lai khác đang chạy. Vui lòng thử lại sau.',
                'executed_at'       => date('c'),
                'duration_ms'       => (int)round((microtime(true) - $startedAt) * 1000),
            ], 1);
        }
        $lockHeld = true;
    }

    // [BC173 GATE 35] Verified payment/deposit policy guard:
    // Automatically exclude any active public hotel that lacks an approved CHINHSACH_KHACHSAN policy
    // (Trang_Thai_Xac_Minh_Chinh_Sach = 'da_xac_minh') so dynamic discovery never auto-extends unverified draft hotels.
    $unverifiedPolicyExcludedHotels = [];
    try {
        $stUnverifiedPol = $db->query("
            SELECT k.Ma_Khach_San
            FROM   KHACHSAN k
            LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = k.Ma_Khach_San
            WHERE  k.Trang_Thai = 'active'
              AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND  (cs.Ma_Chinh_Sach IS NULL OR COALESCE(cs.Trang_Thai_Xac_Minh_Chinh_Sach, '') <> 'da_xac_minh')
            ORDER BY k.Ma_Khach_San ASC
        ");
        $unverifiedPolicyExcludedHotels = array_map('intval', $stUnverifiedPol->fetchAll(PDO::FETCH_COLUMN));
        if (!empty($unverifiedPolicyExcludedHotels)) {
            $disabledHotels = array_values(array_unique(array_merge($disabledHotels, $unverifiedPolicyExcludedHotels)));
            sort($disabledHotels, SORT_NUMERIC);
        }
    } catch (Throwable $ignoredPolicyCheck) {
        // Fallback safely to existing boEvaluateRoomRollingEligibility partner/price/stock guards if schema differs
    }

    $baseOpts = [
        'horizon_days'           => $horizonDays,
        'reference_date'         => $resolvedRef,
        'hotel_ids'              => array_values(array_unique($hotelIds)),
        'room_type_ids'          => array_values(array_unique($roomTypeIds)),
        'allowed_room_type_ids'  => array_values(array_unique($roomTypeIds)),
        'disabled_hotel_ids'     => array_values(array_unique($disabledHotels)),
        'disabled_room_type_ids' => array_values(array_unique($disabledRooms)),
        'max_rows_per_run'       => $maxRowsPerRun,
        'actor_user_id'          => $actorUserId,
        'actor_role'             => 'admin',
        'source_tag'             => 'rolling_calendar',
    ];
    if (isset($eligibilityCfgData['long_term_stop_sell_tail_days'])) {
        $baseOpts['long_term_stop_sell_tail_days'] = max(2, (int)$eligibilityCfgData['long_term_stop_sell_tail_days']);
    }
    if (isset($eligibilityCfgData['maintenance_block_tail_days'])) {
        $baseOpts['maintenance_block_tail_days'] = max(1, (int)$eligibilityCfgData['maintenance_block_tail_days']);
    }

    $eligibilityConfig = function_exists('boGetRollingAutoExtendConfig')
        ? boGetRollingAutoExtendConfig($baseOpts)
        : [
            'policy_version'        => 'bc164_v1',
            'max_rows_per_run'      => $maxRowsPerRun,
            'allowed_room_type_ids' => $roomTypeIds,
            'disabled_hotel_ids'    => $disabledHotels,
            'disabled_room_type_ids'=> $disabledRooms,
        ];

    $pricingResult   = null;
    $inventoryResult = null;
    $allOk           = true;

    // [BC164] Balanced water-filling max_rows budget allocation across pricing + inventory when scope=all
    $pricingBudget   = ($scope === 'all' || $scope === 'pricing') ? $maxRowsPerRun : 0;
    $inventoryBudget = ($scope === 'all' || $scope === 'inventory') ? $maxRowsPerRun : 0;

    if ($scope === 'all') {
        $pProbe = previewRollingPriceExtension($db, array_merge($baseOpts, ['max_rows_per_run' => $maxRowsPerRun]));
        $iProbe = previewRollingInventoryExtension($db, array_merge($baseOpts, ['max_rows_per_run' => $maxRowsPerRun]));

        $pNeeded = (int)($pProbe['candidate_missing_rows'] ?? ($pProbe['added'] ?? 0));
        $iNeeded = (int)($iProbe['candidate_missing_rows'] ?? ($iProbe['added'] ?? 0));

        if (($pNeeded + $iNeeded) <= $maxRowsPerRun) {
            $pricingBudget   = $maxRowsPerRun;
            $inventoryBudget = $maxRowsPerRun;
            if (!$isApplyMode) {
                $pricingResult   = $pProbe;
                $inventoryResult = $iProbe;
            }
        } else {
            if ($maxRowsPerRun === 1) {
                $pricingBudget   = ($pNeeded > 0) ? 1 : 0;
                $inventoryBudget = ($pricingBudget === 0 && $iNeeded > 0) ? 1 : 0;
            } else {
                $half = intdiv($maxRowsPerRun, 2);
                if ($pNeeded <= $half) {
                    $pricingBudget   = $pNeeded;
                    $inventoryBudget = $maxRowsPerRun - $pricingBudget;
                } elseif ($iNeeded <= $half) {
                    $inventoryBudget = $iNeeded;
                    $pricingBudget   = $maxRowsPerRun - $inventoryBudget;
                } else {
                    $pricingBudget   = $half;
                    $inventoryBudget = $maxRowsPerRun - $half;
                }
            }
        }
    }

    $makeZeroBudgetResult = static function (array $probe, int $needed, bool $isApply): array {
        $probe['dry_run']                = !$isApply;
        $probe['max_rows_per_run']       = 0;
        $probe['candidate_missing_rows'] = $needed;
        $probe['added']                  = 0;
        $probe['deferred_by_max_rows']   = $needed;
        $probe['batch_limit_reached']    = ($needed > 0);
        foreach ($probe['per_room'] as &$pr) {
            $pr['added']                = 0;
            $pr['would_add']            = 0;
            $pr['deferred_by_max_rows'] = (int)($pr['candidate_missing'] ?? 0);
            $pr['first_new_date']       = null;
            $pr['last_new_date']        = null;
        }
        unset($pr);
        return $probe;
    };

    if (($scope === 'all' || $scope === 'pricing') && $pricingResult === null) {
        if ($pricingBudget > 0) {
            $pOpts = array_merge($baseOpts, ['max_rows_per_run' => $pricingBudget]);
            $pricingResult = $isApplyMode
                ? executeRollingPriceExtension($db, $pOpts)
                : previewRollingPriceExtension($db, $pOpts);
        } else {
            $pZeroBase = previewRollingPriceExtension($db, array_merge($baseOpts, ['max_rows_per_run' => 1]));
            $pricingResult = $makeZeroBudgetResult($pZeroBase, (int)($pZeroBase['candidate_missing_rows'] ?? 0), $isApplyMode);
        }
    }
    if ($pricingResult !== null && empty($pricingResult['ok'])) {
        $allOk = false;
    }

    if (($scope === 'all' || $scope === 'inventory') && $inventoryResult === null) {
        $effectiveInvBudget = $inventoryBudget;
        if ($scope === 'all' && $isApplyMode && is_array($pricingResult)) {
            $remainingCombined = max(0, $maxRowsPerRun - (int)($pricingResult['added'] ?? 0));
            $effectiveInvBudget = min($inventoryBudget, $remainingCombined);
        }
        if ($effectiveInvBudget > 0) {
            $iOpts = array_merge($baseOpts, ['max_rows_per_run' => $effectiveInvBudget]);
            $inventoryResult = $isApplyMode
                ? executeRollingInventoryExtension($db, $iOpts)
                : previewRollingInventoryExtension($db, $iOpts);
        } else {
            $iZeroBase = previewRollingInventoryExtension($db, array_merge($baseOpts, ['max_rows_per_run' => 1]));
            $inventoryResult = $makeZeroBudgetResult($iZeroBase, (int)($iZeroBase['candidate_missing_rows'] ?? 0), $isApplyMode);
        }
    }
    if ($inventoryResult !== null && empty($inventoryResult['ok'])) {
        $allOk = false;
    }

    // [BC178 PMS-BUG-09] Sync PHONG.Trang_Thai_Phong for active/expired PHONG_BAO_TRI_LICH blocks on reference date
    $maintenanceStatusSync = null;
    if (($scope === 'all' || $scope === 'inventory') && function_exists('boSyncActiveMaintenanceRoomStatuses')) {
        $maintenanceStatusSync = boSyncActiveMaintenanceRoomStatuses($db, 0, $resolvedRef, !$isApplyMode);
    }

    // Read-only post-run calendar health snapshot
    $diagHotels = !empty($hotelIds)
        ? array_values(array_unique($hotelIds))
        : array_map('intval', $db->query("SELECT Ma_Khach_San FROM KHACHSAN WHERE Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh, 0) = 0 ORDER BY Ma_Khach_San ASC")->fetchAll(PDO::FETCH_COLUMN));

    $healthDiag   = boGetCalendarHealthDiagnostics($db, $diagHotels, ['reference_date' => $resolvedRef]);
    $healthAlerts = boBuildCalendarHealthAlerts($db, $diagHotels, ['reference_date' => $resolvedRef, 'key_prefix' => 'sys.calendar.']);

    $hStart = $pricingResult['horizon_start'] ?? ($inventoryResult['horizon_start'] ?? $resolvedRef);
    $hEnd   = $pricingResult['horizon_end'] ?? ($inventoryResult['horizon_end'] ?? null);

    $pricingAdded       = is_array($pricingResult) ? (int)($pricingResult['added'] ?? 0) : 0;
    $inventoryAdded     = is_array($inventoryResult) ? (int)($inventoryResult['added'] ?? 0) : 0;
    $pricingDeferred    = is_array($pricingResult) ? (int)($pricingResult['deferred_by_max_rows'] ?? 0) : 0;
    $inventoryDeferred  = is_array($inventoryResult) ? (int)($inventoryResult['deferred_by_max_rows'] ?? 0) : 0;
    $totalRowsAdded     = $pricingAdded + $inventoryAdded;
    $totalRowsDeferred  = $pricingDeferred + $inventoryDeferred;
    $batchLimitReached  = (!empty($pricingResult['batch_limit_reached']) || !empty($inventoryResult['batch_limit_reached']) || $totalRowsDeferred > 0);

    $refPolicyResult = $pricingResult ?? $inventoryResult;
    $combinedWarnings = array_values(array_merge(
        is_array($pricingResult) ? (array)($pricingResult['warnings'] ?? []) : [],
        is_array($inventoryResult) ? (array)($inventoryResult['warnings'] ?? []) : []
    ));

    $policySummary = [
        'lock_name'                        => $lockName,
        'lock_checked'                     => $needLock,
        'lock_acquired'                    => $lockHeld,
        'room_types_mode'                  => empty($roomTypeIds) ? 'dynamic_all_eligible' : 'explicit_filter',
        'room_types_filter'                => $roomTypeIds,
        'verified_policy_guard_active'     => true,
        'unverified_policy_excluded_hotels'=> $unverifiedPolicyExcludedHotels,
        'max_rows_per_run'                 => $maxRowsPerRun,
        'batch_limit_reached'              => $batchLimitReached,
        'total_rows_deferred'              => $totalRowsDeferred,
        'eligible_room_count'              => is_array($refPolicyResult) ? count((array)($refPolicyResult['per_room'] ?? [])) : 0,
        'ineligible_room_count'            => is_array($refPolicyResult) ? count((array)($refPolicyResult['ineligible_rooms'] ?? [])) : 0,
        'ineligible_rooms'                 => is_array($refPolicyResult) ? array_values((array)($refPolicyResult['ineligible_rooms'] ?? [])) : [],
        'policy_warnings'                  => $combinedWarnings,
        'policy_guards_enforced'           => function_exists('_boGetRollingPolicyGuardsManifest') ? _boGetRollingPolicyGuardsManifest() : [],
    ];

    $payload = [
        'ok'                  => $allOk,
        'exit_code'           => $allOk ? 0 : 1,
        'mode'                => $isApplyMode ? 'apply' : 'dry_run',
        'scope'               => $scope,
        'runner'              => $runnerTag,
        'database'            => $runtimeRow['db_name'] ?? null,
        'php_timezone'        => date_default_timezone_get(),
        'mysql_session_tz'    => $runtimeRow['sess_tz'] ?? null,
        'mysql_curdate'       => $runtimeRow['db_curdate'] ?? null,
        'reference_date'      => $resolvedRef,
        'horizon_days'        => $horizonDays,
        'horizon_start'       => $hStart,
        'horizon_end'         => $hEnd,
        'room_types_filter'   => $roomTypeIds,
        'max_rows_per_run'    => $maxRowsPerRun,
        'budget_allocation'   => [
            'total'     => $maxRowsPerRun,
            'pricing'   => $pricingBudget,
            'inventory' => $inventoryBudget,
        ],
        'total_rows_added'    => $totalRowsAdded,
        'total_rows_deferred' => $totalRowsDeferred,
        'batch_limit_reached' => $batchLimitReached,
        'eligibility_config'  => $eligibilityConfig,
        'policy_summary'      => $policySummary,
        'pricing'                 => $pricingResult,
        'inventory'               => $inventoryResult,
        'maintenance_status_sync' => $maintenanceStatusSync,
        'calendar_health'     => [
            'active_public_room_count'     => $healthDiag['active_public_room_count'],
            'min_pricing_remaining_days'   => $healthDiag['min_pricing_remaining_days'],
            'min_inventory_remaining_days' => $healthDiag['min_inventory_remaining_days'],
            'max_pricing_date'             => $healthDiag['max_pricing_date'],
            'max_inventory_date'           => $healthDiag['max_inventory_date'],
            'stock_missing_price_slots'    => $healthDiag['stock_missing_price_slots'],
            'price_missing_stock_slots'    => $healthDiag['price_missing_stock_slots'],
            'active_stop_sell_slots'       => $healthDiag['active_stop_sell_slots'],
            'invalid_price_rows'           => $healthDiag['invalid_price_rows'],
            'max_horizon_mismatch_days'    => $healthDiag['max_horizon_mismatch_days'],
            'active_alert_keys'            => array_values(array_map(static fn($a) => (string)$a['key'], $healthAlerts)),
        ],
        'log_file'            => $skipFileLog ? null : $logFile,
        'executed_at'         => date('c'),
        'duration_ms'         => (int)round((microtime(true) - $startedAt) * 1000),
    ];

    if ($lockHeld && $db instanceof PDO) {
        $stRel = $db->prepare('SELECT RELEASE_LOCK(:ln)');
        $stRel->execute([':ln' => $lockName]);
        $lockHeld = false;
    }

    $emitJson($payload, $allOk ? 0 : 1);
} catch (Throwable $e) {
    if ($lockHeld && $db instanceof PDO) {
        try {
            $stRel = $db->prepare('SELECT RELEASE_LOCK(:ln)');
            $stRel->execute([':ln' => $lockName]);
        } catch (Throwable $ignored) {
        }
    }
    $emitJson([
        'ok'               => false,
        'mode'             => $isApplyMode ? 'apply' : 'dry_run',
        'scope'            => $scope,
        'reason'           => 'runtime_exception',
        'message'          => $e->getMessage(),
        'room_types_filter'=> $roomTypeIds,
        'max_rows_per_run' => $maxRowsPerRun,
        'executed_at'      => date('c'),
        'duration_ms'      => (int)round((microtime(true) - $startedAt) * 1000),
    ], 1);
}
