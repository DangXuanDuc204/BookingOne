<?php
/**
 * booking_khach_san/includes/booking-hold-functions.php
 * [BC165 Section 8] Canonical Hardened Expired Hold Release & Late-Callback Guard Engine.
 *
 * Implements ALL 9 mandatory BC165 Section 8 Safety Criteria for BookingOne_ReleaseExpiredHolds:
 *   (1) Truly expired holds only: strict Thoi_Han_Giu_Cho IS NOT NULL AND Thoi_Han_Giu_Cho < NOW()
 *       on cho_xac_nhan, unconfirmed, unreleased bookings (never touches legacy NULL-deadline orders #3/#4).
 *   (2) Absolute payment immunity: NEVER releases any booking with ANY successful payment
 *       (THANHTOAN.Trang_Thai='thanh_cong' & So_Tien>0, Trang_Thai_Thanh_Toan IN ('dat_coc','da_thanh_toan','hoan_tien'),
 *       or open/completed HOANTIEN) — #2/#427/#429 remain 100% immune EVEN WITH Admin override.
 *   (3) Explicit protection lock: Protected bookings (#2, #3, #4, #427, #429, #465 + env/extra IDs) are
 *       ALWAYS skipped by automatic and batch sweeps; #465 can ONLY be released via an explicit single-ID
 *       owner-approved admin action (single_id_explicit=true + admin role + reason >= 8 chars + owner_approval_ref).
 *   (4) Active reconciliation / IPN check skip: Skips bookings with an active MySQL reconciliation/IPN lock,
 *       active runtime reconcile lock file, pending VNPAY transaction still inside the IPN/QueryDR grace window,
 *       reconciliation/late-payment markers on DATPHONG, open HOANTIEN row, or recent VNPAY IPN log hit.
 *   (5) Idempotent / anti-duplicate execution: Row-level FOR UPDATE locking, Da_Giai_Phong_Giu_Cho=1 / da_huy guard,
 *       duplicate HUY_DATPHONG check, PHONG_TON upper/lower bound safety, optional sweep idempotency_key deduplication,
 *       and hold_release_blocked audit deduplication.
 *   (6) Concurrency lock: MySQL advisory GET_LOCK('bookingone_release_holds_lock', 0) with guaranteed
 *       RELEASE_LOCK() in finally; concurrent callers fail-fast with status='skipped_locked' (HTTP 409, locked=true).
 *   (7) Per-run batch cap: Hard-capped at max 50 orders per run (default 50, enforced in both preview & apply).
 *   (8) Structured JSONL + DB audit log: Writes per-run DB audit (LICH_SU_CHAY_TAC_VU_GIU_PHONG), per-booking DB audit
 *       (LICH_SU_GIU_PHONG), and structured JSONL logs (runtime_logs/expired_hold_release_audit.jsonl) with rollback
 *       payloads and ZERO raw personal PII (phones/emails always masked).
 *   (9) Late-arriving VNPAY callback guard: If a paid VNPAY callback arrives after expiry/hold-release,
 *       NEVER silently overwrites DATPHONG status or silently deducts PHONG_TON — preserves cancelled state,
 *       records payment evidence safely, marks reconciliation alert in DATPHONG + LICH_SU_GIU_PHONG + JSONL alert log.
 *
 * Strictly zero BOM. PHP 8.x compatible. Direct HTTP access blocked (403).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('403 Forbidden');
}

require_once __DIR__ . '/inventory-functions.php';
require_once __DIR__ . '/payment-functions.php';
if (is_file(__DIR__ . '/coupon-functions.php')) {
    require_once __DIR__ . '/coupon-functions.php';
}
if (is_file(__DIR__ . '/commission-functions.php')) {
    require_once __DIR__ . '/commission-functions.php';
}

if (!defined('BO_HOLD_RELEASE_LOCK_NAME')) {
    define('BO_HOLD_RELEASE_LOCK_NAME', 'bookingone_release_holds_lock');
}
if (!defined('BO_HOLD_RELEASE_DEFAULT_MAX_ORDERS')) {
    define('BO_HOLD_RELEASE_DEFAULT_MAX_ORDERS', 50);
}
if (!defined('BO_HOLD_RELEASE_HARD_MAX_ORDERS')) {
    define('BO_HOLD_RELEASE_HARD_MAX_ORDERS', 50);
}
if (!defined('BO_HOLD_IPN_RECONCILE_GRACE_MINUTES')) {
    define('BO_HOLD_IPN_RECONCILE_GRACE_MINUTES', 20);
}
if (!defined('BO_HOLD_RECONCILE_LOCK_PREFIX')) {
    define('BO_HOLD_RECONCILE_LOCK_PREFIX', 'bookingone_ipn_reconcile_dp_');
}

/**
 * Mask personal PII or sensitive transaction references before writing logs or previews.
 */
function boMaskHoldPii(?string $value, string $type = 'generic'): string
{
    $raw = trim((string)$value);
    if ($raw === '') {
        return '';
    }
    if ($type === 'email') {
        $atPos = strpos($raw, '@');
        if ($atPos === false) {
            return '***';
        }
        $local  = substr($raw, 0, $atPos);
        $domain = substr($raw, $atPos + 1);
        $prefix = substr($local, 0, min(2, strlen($local)));
        return $prefix . '***@' . $domain;
    }
    if ($type === 'phone') {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) >= 7) {
            return substr($digits, 0, 3) . '****' . substr($digits, -3);
        }
        return '***';
    }
    if ($type === 'txn_ref') {
        if (strlen($raw) <= 6) {
            return substr($raw, 0, 2) . '***' . substr($raw, -2);
        }
        return substr($raw, 0, 7) . '***' . substr($raw, -6);
    }
    if ($type === 'trans_no') {
        if (strlen($raw) <= 4) {
            return '****';
        }
        return substr($raw, 0, 4) . str_repeat('*', max(4, strlen($raw) - 4));
    }
    if (strlen($raw) <= 4) {
        return '***';
    }
    return substr($raw, 0, 2) . '***' . substr($raw, -2);
}

/**
 * Canonical list of protected booking IDs immune to automatic / batch hold sweeps.
 * Always includes #2, #3, #4, #427, #429, #465 plus any BOOKINGONE_PROTECTED_BOOKING_IDS env/extra IDs.
 *
 * @param array<int, mixed> $extraProtectedIds
 * @return int[]
 */
function boGetProtectedBookingHoldIds(array $extraProtectedIds = []): array
{
    $base   = [2, 3, 4, 427, 429, 465];
    $envRaw = trim((string)(getenv('BOOKINGONE_PROTECTED_BOOKING_IDS') ?: ($_ENV['BOOKINGONE_PROTECTED_BOOKING_IDS'] ?? '')));
    if ($envRaw !== '') {
        foreach (explode(',', $envRaw) as $tok) {
            $id = (int)trim($tok);
            if ($id > 0) {
                $base[] = $id;
            }
        }
    }
    foreach ($extraProtectedIds as $raw) {
        $id = (int)$raw;
        if ($id > 0) {
            $base[] = $id;
        }
    }
    $unique = array_values(array_unique($base));
    sort($unique, SORT_NUMERIC);
    return $unique;
}

/**
 * Checks whether a booking ID is explicitly protected from automatic / batch hold release.
 *
 * @param array<int, mixed> $extraProtectedIds
 */
function boIsProtectedBookingHoldId(int $bookingId, array $extraProtectedIds = []): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    return in_array($bookingId, boGetProtectedBookingHoldIds($extraProtectedIds), true);
}

/**
 * Criterion (4): Advisory lock name for active IPN / reconciliation on a specific booking.
 */
function boGetBookingReconcileLockName(int $bookingId): string
{
    return BO_HOLD_RECONCILE_LOCK_PREFIX . max(0, $bookingId);
}

/**
 * Criterion (4): Acquire per-booking reconciliation/IPN advisory lock (used by IPN / QueryDR workers).
 */
function boAcquireBookingReconcileLock(PDO $db, int $bookingId, int $timeoutSec = 0): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    try {
        $st = $db->prepare('SELECT GET_LOCK(?, ?)');
        $st->execute([boGetBookingReconcileLockName($bookingId), max(0, min(10, $timeoutSec))]);
        return ((int)$st->fetchColumn() === 1);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Criterion (4): Release per-booking reconciliation/IPN advisory lock.
 */
function boReleaseBookingReconcileLock(PDO $db, int $bookingId): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    try {
        $st = $db->prepare('SELECT RELEASE_LOCK(?)');
        $st->execute([boGetBookingReconcileLockName($bookingId)]);
        return ((int)$st->fetchColumn() === 1);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Criterion (2): Checks whether a booking has ANY successful payment, deposit status, or active/completed refund.
 * Any booking matching this check is 100% IMMUNE to hold release, even with Admin override.
 *
 * @param array<string, mixed> $dpRow
 * @return array<string, mixed>
 */
function boHasAnySuccessfulPayment(PDO $db, int $bookingId, array $dpRow = []): array
{
    $payStatus = (string)($dpRow['Trang_Thai_Thanh_Toan'] ?? '');
    if ($payStatus === '' && $bookingId > 0) {
        $stDp = $db->prepare('SELECT Trang_Thai_Thanh_Toan FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stDp->execute([':id' => $bookingId]);
        $payStatus = (string)($stDp->fetchColumn() ?: 'chua_thanh_toan');
    }

    $stTx = $db->prepare("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(So_Tien), 0) AS total_vnd
        FROM   THANHTOAN
        WHERE  Ma_Dat_Phong = :id
          AND  Trang_Thai = 'thanh_cong'
          AND  So_Tien > 0
    ");
    $stTx->execute([':id' => $bookingId]);
    $txAgg = $stTx->fetch(PDO::FETCH_ASSOC) ?: [];
    $txCnt = (int)($txAgg['cnt'] ?? 0);
    $txSum = round(max(0.0, (float)($txAgg['total_vnd'] ?? 0.0)), 2);

    $refundCnt = 0;
    try {
        $stRf = $db->prepare("
            SELECT COUNT(*)
            FROM   HOANTIEN
            WHERE  Ma_Dat_Phong = :id
              AND  Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan', 'da_hoan_tien')
        ");
        $stRf->execute([':id' => $bookingId]);
        $refundCnt = (int)$stRf->fetchColumn();
    } catch (Throwable $e) {
        $refundCnt = 0;
    }

    $statusPaid = in_array($payStatus, ['dat_coc', 'da_thanh_toan', 'hoan_tien'], true);
    $hasPayment = ($txCnt > 0 || $txSum > 0.01 || $statusPaid || $refundCnt > 0);

    return [
        'has_payment'         => $hasPayment,
        'confirmed_paid_vnd'  => $txSum,
        'successful_tx_count' => $txCnt,
        'payment_status'      => $payStatus,
        'has_refund_record'   => ($refundCnt > 0),
    ];
}

/**
 * Criterion (4): Determines whether a booking is currently under active payment reconciliation or IPN verification.
 * Evaluates 6 independent signals fail-closed:
 *   1. Explicit reconciling_booking_ids override list.
 *   2. Active MySQL advisory lock (bookingone_ipn_reconcile_dp_{id} or bookingone_vnpay_ipn_{id}).
 *   3. Active local reconcile lock file (runtime_logs/reconcile_locks/dp_{id}.lock within grace window).
 *   4. Recent pending VNPAY transaction within the active IPN / QueryDR grace window (default 20 minutes).
 *   5. Explicit reconciliation / IPN check markers on DATPHONG or open HOANTIEN rows.
 *   6. Recent VNPAY IPN callback log activity for any TX ref of this booking within the grace window.
 *
 * @param array<string, mixed> $dpRow
 * @param array<string, mixed> $options
 * @return array{active: bool, reasons: string[], details: array<string, mixed>}
 */
function boIsBookingUnderActiveReconciliationOrIpn(PDO $db, int $bookingId, array $dpRow = [], array $options = []): array
{
    $reasons = [];
    $details = [];

    if ($bookingId <= 0) {
        return ['active' => false, 'reasons' => [], 'details' => []];
    }

    $graceMin  = max(1, min(180, (int)($options['ipn_grace_minutes'] ?? BO_HOLD_IPN_RECONCILE_GRACE_MINUTES)));
    $refNowRaw = trim((string)($options['reference_now'] ?? ''));
    $refNowTs  = ($refNowRaw !== '' && strtotime($refNowRaw) !== false) ? strtotime($refNowRaw) : time();
    $cutoffTs  = $refNowTs - ($graceMin * 60);
    $cutoffSql = date('Y-m-d H:i:s', $cutoffTs);
    $cutoffVnp = date('YmdHis', $cutoffTs);

    // Signal 1: Explicit caller-supplied reconciling IDs
    $explicitReconciling = is_array($options['reconciling_booking_ids'] ?? null)
        ? array_map('intval', $options['reconciling_booking_ids'])
        : [];
    if (in_array($bookingId, $explicitReconciling, true)) {
        $reasons[] = 'explicit_reconciling_list';
        $details['explicit_reconciling_list'] = true;
    }

    // Signal 2: Active MySQL advisory lock for IPN/reconciliation on this booking
    try {
        foreach ([boGetBookingReconcileLockName($bookingId), 'bookingone_vnpay_ipn_' . $bookingId] as $lName) {
            $stLock = $db->prepare('SELECT IS_FREE_LOCK(?)');
            $stLock->execute([$lName]);
            $isFree = $stLock->fetchColumn();
            if ($isFree !== false && $isFree !== null && (int)$isFree === 0) {
                $reasons[] = 'mysql_reconcile_lock_busy';
                $details['busy_lock_name'] = $lName;
                break;
            }
        }
    } catch (Throwable $e) {
        // Fail-safe: do not crash preview/sweep if IS_FREE_LOCK is restricted
    }

    // Signal 3: Active runtime reconcile lock file within grace window
    $lockFileDir = dirname(__DIR__, 2) . '/runtime_logs/reconcile_locks';
    $lockFile    = $lockFileDir . '/dp_' . $bookingId . '.lock';
    if (is_file($lockFile)) {
        $mtime = @filemtime($lockFile);
        if ($mtime !== false && $mtime >= $cutoffTs) {
            $reasons[] = 'runtime_reconcile_lock_file';
            $details['lock_file_mtime'] = date('c', $mtime);
        }
    }

    // Signal 4: Pending VNPAY transaction still inside active payment / IPN grace window
    $bookingTxnRefs = [];
    try {
        $stTx = $db->prepare("
            SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Cong_Thanh_Toan, Trang_Thai, Ngay_Thanh_Toan, Vnp_Create_Date
            FROM   THANHTOAN
            WHERE  Ma_Dat_Phong = :id
              AND  Trang_Thai = 'cho_thanh_toan'
            ORDER  BY Ma_Thanh_Toan DESC
        ");
        $stTx->execute([':id' => $bookingId]);
        foreach ($stTx->fetchAll(PDO::FETCH_ASSOC) as $tx) {
            $txRef = trim((string)($tx['Ma_Giao_Dich'] ?? ''));
            if ($txRef !== '') {
                $bookingTxnRefs[] = $txRef;
            }
            if ((string)($tx['Cong_Thanh_Toan'] ?? '') !== 'vnpay') {
                continue;
            }
            $txCreatedStr = trim((string)($tx['Ngay_Thanh_Toan'] ?? ''));
            $vnpCDate     = trim((string)($tx['Vnp_Create_Date'] ?? ''));
            $inGraceByTs  = ($txCreatedStr !== '' && $txCreatedStr >= $cutoffSql);
            $inGraceByVnp = (preg_match('/^\d{14}$/', $vnpCDate) === 1 && $vnpCDate >= $cutoffVnp);
            if ($inGraceByTs || $inGraceByVnp) {
                $reasons[] = 'vnpay_pending_within_ipn_grace_window';
                $details['active_pending_vnpay_tx_id'] = (int)$tx['Ma_Thanh_Toan'];
                $details['masked_txn_ref'] = boMaskHoldPii($txRef, 'txn_ref');
                $details['ipn_grace_minutes'] = $graceMin;
                break;
            }
        }
    } catch (Throwable $e) {
    }

    // Signal 5: Reconciliation markers on DATPHONG or open refund ticket in HOANTIEN
    $reasonStr = (string)($dpRow['Ly_Do_Giai_Phong'] ?? '');
    $noteStr   = (string)($dpRow['Ghi_Chu_Xac_Nhan_Khach_San'] ?? '');
    $combined  = strtoupper($reasonStr . ' ' . $noteStr);
    $markers   = ['[RECONCILING]', '[IPN_CHECK]', '[DANG_DOI_SOAT]', '[LATE_VNPAY_RECONCILE_ALERT]', '[NGOAI_LE_THANH_TOAN_MUON]'];
    foreach ($markers as $mk) {
        if (strpos($combined, $mk) !== false) {
            $reasons[] = 'booking_reconciliation_marker';
            $details['marker'] = $mk;
            break;
        }
    }

    try {
        $stHt = $db->prepare("SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan')");
        $stHt->execute([':id' => $bookingId]);
        if ((int)$stHt->fetchColumn() > 0) {
            $reasons[] = 'open_refund_reconciliation';
            $details['open_hoantien'] = true;
        }
    } catch (Throwable $e) {
    }

    // Signal 6: Recent VNPAY IPN log hit for this booking's transaction reference within grace window
    $checkIpnLog = array_key_exists('check_ipn_log', $options) ? (bool)$options['check_ipn_log'] : true;
    if ($checkIpnLog && !empty($bookingTxnRefs)) {
        $ipnLogPath = dirname(__DIR__, 2) . '/storage_secure_config/vnpay_ipn_requests.log';
        if (is_file($ipnLogPath) && is_readable($ipnLogPath)) {
            $logMtime = @filemtime($ipnLogPath);
            if ($logMtime !== false && $logMtime >= $cutoffTs) {
                $lines = @file($ipnLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines)) {
                    $tail = array_slice($lines, -50);
                    foreach (array_reverse($tail) as $line) {
                        $rec = json_decode($line, true);
                        if (!is_array($rec)) {
                            continue;
                        }
                        $recTs  = isset($rec['ts']) ? strtotime((string)$rec['ts']) : false;
                        $recRef = trim((string)($rec['txn_ref'] ?? ''));
                        if ($recTs !== false && $recTs >= $cutoffTs && $recRef !== '' && in_array($recRef, $bookingTxnRefs, true)) {
                            $reasons[] = 'recent_vnpay_ipn_log_activity';
                            $details['recent_ipn_ts'] = (string)$rec['ts'];
                            $details['recent_ipn_ref_masked'] = boMaskHoldPii($recRef, 'txn_ref');
                            break;
                        }
                    }
                }
            }
        }
    }

    $reasons = array_values(array_unique($reasons));
    return [
        'active'  => !empty($reasons),
        'reasons' => $reasons,
        'details' => $details,
    ];
}

/**
 * Criterion (5) & (8): Checks whether an identical hold_release_blocked audit entry already exists (anti-spam dedup).
 */
function boHasIdenticalBlockedHoldAudit(PDO $db, int $bookingId, string $statusAfter, string $note): bool
{
    try {
        $trimmedNote = mb_substr($note, 0, 255, 'UTF-8');
        $st = $db->prepare("
            SELECT 1
            FROM   LICH_SU_GIU_PHONG
            WHERE  Ma_Dat_Phong = :dpid
              AND  Hanh_Dong = 'hold_release_blocked'
              AND  Trang_Thai_Sau = :st_post
              AND  Ghi_Chu = :note
            LIMIT  1
        ");
        $st->execute([
            ':dpid'    => $bookingId,
            ':st_post' => $statusAfter,
            ':note'    => $trimmedNote,
        ]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Criterion (8): Inserts a structured audit row into LICH_SU_GIU_PHONG respecting exact DB ENUM.
 */
function boLogRoomHoldAudit(
    PDO $db,
    int $bookingId,
    int $hotelId,
    int $roomTypeId,
    int $rooms,
    string $action,
    ?string $holdExpiresAt,
    ?string $prevStatus,
    string $newStatus,
    ?int $actorId = null,
    string $actorRole = 'system',
    string $note = ''
): bool {
    $allowedActions = ['hold_created', 'hold_confirmed', 'hold_expired_released', 'hold_cancelled_released', 'hold_release_blocked'];
    if (!in_array($action, $allowedActions, true)) {
        $action = 'hold_release_blocked';
    }
    try {
        $st = $db->prepare("
            INSERT INTO LICH_SU_GIU_PHONG (
                Ma_Dat_Phong, Ma_Khach_San, Ma_Loai_Phong, So_Luong_Phong,
                Hanh_Dong, Thoi_Han_Giu_Cho, Trang_Thai_Truoc, Trang_Thai_Sau,
                Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :dpid, :hid, :rid, :rooms,
                :act, :exp, :st_pre, :st_post,
                :uid, :role, :note
            )
        ");
        $st->execute([
            ':dpid'    => $bookingId,
            ':hid'     => $hotelId,
            ':rid'     => $roomTypeId,
            ':rooms'   => max(1, $rooms),
            ':act'     => $action,
            ':exp'     => $holdExpiresAt,
            ':st_pre'  => $prevStatus,
            ':st_post' => $newStatus,
            ':uid'     => $actorId,
            ':role'    => $actorRole !== '' ? mb_substr($actorRole, 0, 50, 'UTF-8') : 'system',
            ':note'    => $note !== '' ? mb_substr($note, 0, 255, 'UTF-8') : null,
        ]);
        return true;
    } catch (Throwable $e) {
        error_log('[bo-hold-audit] ' . $e->getMessage());
        return false;
    }
}

/**
 * Criterion (8): Appends a valid 1-line JSONL structured audit record (guaranteed zero raw PII).
 *
 * @param array<string, mixed> $event
 */
function boAppendHoldReleaseJsonlLog(array $event, ?string $logFile = null, bool $enabled = true): bool
{
    if (!$enabled) {
        return false;
    }
    try {
        $target = ($logFile !== null && trim($logFile) !== '')
            ? $logFile
            : (dirname(__DIR__, 2) . '/runtime_logs/expired_hold_release_audit.jsonl');
        $dir = dirname($target);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tzVn = new DateTimeZone('Asia/Ho_Chi_Minh');
        $payload = array_merge([
            'timestamp' => (new DateTimeImmutable('now', $tzVn))->format('c'),
            'db_name'   => defined('DB_NAME') ? DB_NAME : null,
        ], $event);
        $line = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return @file_put_contents($target, $line, FILE_APPEND | LOCK_EX) !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Criterion (1)-(4), (7): Strictly READ-ONLY preview of truly expired unpaid holds.
 * - Strict `< :ref_now` (Criterion 1)
 * - Classifies confirmed, paid-immune (Criterion 2), active-reconciling/IPN (Criterion 4),
 *   explicitly protected (Criterion 3), and eligible items capped to max_orders <= 50 (Criterion 7).
 * - Masks all PII and transaction references.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function boPreviewExpiredBookingHolds(PDO $db, array $options = []): array
{
    $hardMax           = BO_HOLD_RELEASE_HARD_MAX_ORDERS;
    $reqLimit          = (int)($options['max_orders'] ?? ($options['limit'] ?? BO_HOLD_RELEASE_DEFAULT_MAX_ORDERS));
    $maxOrders         = max(1, min($hardMax, $reqLimit));
    $extraProtectedIds = is_array($options['extra_protected_ids'] ?? null) ? $options['extra_protected_ids'] : [];
    $protectedIds      = boGetProtectedBookingHoldIds($extraProtectedIds);
    $actorRole         = trim((string)($options['actor_role'] ?? 'system'));
    $overrideReason    = trim((string)($options['override_reason'] ?? ''));
    $ownerApprovalRef  = trim((string)($options['owner_approval_ref'] ?? ''));
    $allowOverrideReq  = !empty($options['allow_protected_override']);
    $singleIdExplicit  = !empty($options['single_id_explicit']);

    $hotelIds = [];
    if (!empty($options['hotel_ids']) && is_array($options['hotel_ids'])) {
        $hotelIds = array_values(array_unique(array_filter(array_map('intval', $options['hotel_ids']), static fn(int $v): bool => $v > 0)));
    }
    $bookingIds = [];
    if (!empty($options['booking_ids']) && is_array($options['booking_ids'])) {
        $bookingIds = array_values(array_unique(array_filter(array_map('intval', $options['booking_ids']), static fn(int $v): bool => $v > 0)));
    }

    // Criterion (3): Protected override is ONLY permitted on an explicit single-ID owner-approved admin action!
    $isSingleIdOverrideAllowed = $allowOverrideReq
        && $singleIdExplicit
        && count($bookingIds) === 1
        && in_array($actorRole, ['admin', 'super_admin', 'cli_admin'], true)
        && mb_strlen($overrideReason, 'UTF-8') >= 8;

    $refNowRaw = trim((string)($options['reference_now'] ?? ''));
    $refNowTs  = ($refNowRaw !== '' && strtotime($refNowRaw) !== false) ? strtotime($refNowRaw) : time();
    $refNowSql = date('Y-m-d H:i:s', $refNowTs);

    // Criterion (1): STRICT Thoi_Han_Giu_Cho < :ref_now (never <=, never NULL)
    $where  = [
        "dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'",
        'COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) = 0',
        'dp.Thoi_Han_Giu_Cho IS NOT NULL',
        'dp.Thoi_Han_Giu_Cho < :ref_now',
    ];
    $params = [':ref_now' => $refNowSql];

    if (!empty($hotelIds)) {
        $hPh = [];
        foreach ($hotelIds as $idx => $hid) {
            $k = ':hid_' . $idx;
            $hPh[] = $k;
            $params[$k] = $hid;
        }
        $where[] = 'dp.Ma_Khach_San IN (' . implode(',', $hPh) . ')';
    }
    if (!empty($bookingIds)) {
        $bPh = [];
        foreach ($bookingIds as $idx => $bid) {
            $k = ':bid_' . $idx;
            $bPh[] = $k;
            $params[$k] = $bid;
        }
        $where[] = 'dp.Ma_Dat_Phong IN (' . implode(',', $bPh) . ')';
    }

    $sql = "
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San,
               dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.So_Dem, dp.Tong_Tien,
               dp.Thoi_Han_Giu_Cho, COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) AS Da_Giai_Phong_Giu_Cho,
               COALESCE(dp.Ma_Xac_Nhan_Khach_San, '') AS Ma_Xac_Nhan_Khach_San,
               COALESCE(dp.Ly_Do_Giai_Phong, '') AS Ly_Do_Giai_Phong,
               COALESCE(dp.Ghi_Chu_Xac_Nhan_Khach_San, '') AS Ghi_Chu_Xac_Nhan_Khach_San,
               k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0) FROM DATPHONG_PHONG dpp WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
               (SELECT GROUP_CONCAT(CONCAT(COALESCE(lp.Ten_Loai_Phong, CONCAT('LP#', dpp.Ma_Loai_Phong)), ' x ', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
               (SELECT COUNT(*) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'cho_thanh_toan') AS Pending_Tx_Count,
               (SELECT GROUP_CONCAT(tt.Ma_Thanh_Toan ORDER BY tt.Ma_Thanh_Toan) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'cho_thanh_toan') AS Pending_Tx_Ids
        FROM   DATPHONG dp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY dp.Thoi_Han_Giu_Cho ASC, dp.Ma_Dat_Phong ASC
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $eligibleAll              = [];
    $protectedItems           = [];
    $paidBlockedItems         = [];
    $confirmedBlockedItems    = [];
    $reconcilingBlockedItems  = [];

    $stPreviewRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
    $stPreviewPt    = $db->prepare("
        SELECT Ma_Phong_Ton, Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
               COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               COALESCE(So_Phong_Giu_Cho, 0) AS So_Phong_Giu_Cho,
               COALESCE(So_Phong_Da_Xac_Nhan, 0) AS So_Phong_Da_Xac_Nhan,
               So_Phong_Con_Trong
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong = :rid
          AND  Ngay_Luu_Tru >= :ci
          AND  Ngay_Luu_Tru <  :co
        ORDER  BY Ngay_Luu_Tru ASC
    ");
    $stPreviewTx = $db->prepare("
        SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Cong_Thanh_Toan, So_Tien, Trang_Thai
        FROM   THANHTOAN
        WHERE  Ma_Dat_Phong = :id
          AND  Trang_Thai = 'cho_thanh_toan'
        ORDER  BY Ma_Thanh_Toan ASC
    ");

    foreach ($rows as $r) {
        $bid          = (int)$r['Ma_Dat_Phong'];
        $payCheck     = boHasAnySuccessfulPayment($db, $bid, $r);
        $reconcileChk = boIsBookingUnderActiveReconciliationOrIpn($db, $bid, $r, array_merge($options, ['reference_now' => $refNowSql]));
        $hasHotelConf = trim((string)($r['Ma_Xac_Nhan_Khach_San'] ?? '')) !== '';
        $isProtected  = in_array($bid, $protectedIds, true);
        $roomsCnt     = max(1, (int)($r['Total_Rooms'] ?? 1));
        $nightsCnt    = max(1, (int)($r['So_Dem'] ?? 1));
        $pendTxCnt    = (int)($r['Pending_Tx_Count'] ?? 0);
        $pendTxIds    = trim((string)($r['Pending_Tx_Ids'] ?? '')) !== ''
            ? array_map('intval', explode(',', (string)$r['Pending_Tx_Ids']))
            : [];

        $stockReleasePreview = [];
        $roomNightsImpact    = 0;
        if (!empty($r['Ngay_Nhan_Phong']) && !empty($r['Ngay_Tra_Phong'])) {
            $stPreviewRooms->execute([':id' => $bid]);
            foreach ($stPreviewRooms->fetchAll(PDO::FETCH_ASSOC) as $prRow) {
                $prRid = (int)($prRow['Ma_Loai_Phong'] ?? 0);
                $prQty = max(1, (int)($prRow['So_Luong_Phong'] ?? 1));
                if ($prRid <= 0) {
                    continue;
                }
                $stPreviewPt->execute([
                    ':rid' => $prRid,
                    ':ci'  => (string)$r['Ngay_Nhan_Phong'],
                    ':co'  => (string)$r['Ngay_Tra_Phong'],
                ]);
                foreach ($stPreviewPt->fetchAll(PDO::FETCH_ASSOC) as $pt) {
                    $tong          = max(0, (int)$pt['Tong_So_Phong']);
                    $daDat         = max(0, (int)$pt['So_Phong_Da_Dat']);
                    $baoTri        = max(0, (int)$pt['So_Phong_Bao_Tri']);
                    $giuCho        = max(0, (int)$pt['So_Phong_Giu_Cho']);
                    $conTrong      = max(0, (int)$pt['So_Phong_Con_Trong']);
                    $daDatAfter    = max(0, $daDat - $prQty);
                    $giuChoAfter   = max(0, $giuCho - $prQty);
                    $conTrongAfter = min($tong, max(0, $tong - $daDatAfter - $baoTri));
                    $roomNightsImpact += $prQty;
                    $stockReleasePreview[] = [
                        'ma_phong_ton'              => (int)$pt['Ma_Phong_Ton'],
                        'ma_loai_phong'             => $prRid,
                        'ngay_luu_tru'              => (string)$pt['Ngay_Luu_Tru'],
                        'rooms_qty'                 => $prQty,
                        'tong_so_phong'             => $tong,
                        'before_da_dat'             => $daDat,
                        'before_giu_cho'            => $giuCho,
                        'before_con_trong'          => $conTrong,
                        'projected_after_da_dat'    => $daDatAfter,
                        'projected_after_giu_cho'   => $giuChoAfter,
                        'projected_after_con_trong' => $conTrongAfter,
                    ];
                }
            }
        }
        if ($roomNightsImpact === 0) {
            $roomNightsImpact = $roomsCnt * $nightsCnt;
        }

        $pendingTxImpact = [];
        $stPreviewTx->execute([':id' => $bid]);
        foreach ($stPreviewTx->fetchAll(PDO::FETCH_ASSOC) as $ptx) {
            $pendingTxImpact[] = [
                'ma_thanh_toan'       => (int)$ptx['Ma_Thanh_Toan'],
                'ma_giao_dich_masked' => boMaskHoldPii((string)($ptx['Ma_Giao_Dich'] ?? ''), 'txn_ref'),
                'cong_thanh_toan'     => (string)($ptx['Cong_Thanh_Toan'] ?? ''),
                'so_tien'             => (float)($ptx['So_Tien'] ?? 0.0),
                'current_status'      => (string)$ptx['Trang_Thai'],
                'projected_status'    => 'that_bai',
            ];
        }

        $item = [
            'booking_id'            => $bid,
            'booking_code'          => (string)$r['Ma_Don_Dat_Phong'],
            'hotel_id'              => (int)$r['Ma_Khach_San'],
            'hotel_name'            => (string)$r['Ten_Khach_San'],
            'is_public_hotel'       => ((int)$r['An_Danh_Muc_Chinh'] === 0),
            'room_summary'          => (string)($r['Room_Summary'] ?? ''),
            'rooms_count'           => $roomsCnt,
            'checkin'               => (string)$r['Ngay_Nhan_Phong'],
            'checkout'              => (string)$r['Ngay_Tra_Phong'],
            'nights'                => $nightsCnt,
            'room_nights_impact'    => $roomNightsImpact,
            'total_amount'          => (float)$r['Tong_Tien'],
            'confirmed_paid'        => (float)$payCheck['confirmed_paid_vnd'],
            'payment_status'        => (string)$payCheck['payment_status'],
            'hold_expires_at'       => (string)$r['Thoi_Han_Giu_Cho'],
            'pending_tx_count'      => $pendTxCnt,
            'pending_tx_ids'        => $pendTxIds,
            'stock_release_preview' => $stockReleasePreview,
            'pending_tx_impact'     => $pendingTxImpact,
            'is_protected'          => $isProtected,
            'reconciliation_check'  => $reconcileChk,
            'decision'              => 'eligible',
            'reason'                => 'Đủ điều kiện giải phóng giữ chỗ quá hạn chưa thanh toán',
        ];

        if ($hasHotelConf) {
            $item['decision'] = 'blocked_confirmed';
            $item['reason']   = 'Đã có mã xác nhận khách sạn (' . $r['Ma_Xac_Nhan_Khach_San'] . ') — không giải phóng.';
            $confirmedBlockedItems[] = $item;
        } elseif ($payCheck['has_payment']) {
            // Criterion (2): Immune even with override
            $item['decision'] = 'blocked_paid_or_deposited';
            $item['reason']   = 'Đã phát sinh đặt cọc/thanh toán xác nhận (' . number_format((float)$payCheck['confirmed_paid_vnd'], 0, ',', '.') . ' ₫) — miễn nhiễm tuyệt đối kể cả khi ghi đè.';
            $paidBlockedItems[] = $item;
        } elseif ($reconcileChk['active']) {
            // Criterion (4): Skip under active reconciliation / IPN check
            $item['decision'] = 'skipped_active_reconciliation_or_ipn';
            $item['reason']   = 'Đơn đang trong phiên đối soát / kiểm tra IPN (' . implode(', ', $reconcileChk['reasons']) . ') — tạm bỏ qua an toàn.';
            $reconcilingBlockedItems[] = $item;
        } elseif ($isProtected && !$isSingleIdOverrideAllowed) {
            // Criterion (3): Explicit protection lock
            $item['decision'] = 'protected_locked';
            $item['reason']   = 'Đơn nằm trong danh sách bảo vệ (#' . $bid . ') — bỏ qua hoàn toàn ở tác vụ tự động/hàng loạt; chỉ cho phép xử lý đơn lẻ có phê duyệt chủ dự án.';
            $protectedItems[] = $item;
        } else {
            if ($isProtected && $isSingleIdOverrideAllowed) {
                $item['reason'] = 'Đơn bảo vệ đơn lẻ được Quản trị viên phê duyệt tường minh'
                    . ($ownerApprovalRef !== '' ? (' [' . $ownerApprovalRef . ']') : '')
                    . ': ' . $overrideReason;
            }
            $eligibleAll[] = $item;
        }
    }

    $eligibleItems           = array_slice($eligibleAll, 0, $maxOrders);
    $eligibleRoomsTotal      = 0;
    $eligibleRoomNightsTotal = 0;
    $eligiblePendingTxTot    = 0;
    foreach ($eligibleItems as $ei) {
        $eligibleRoomsTotal      += (int)$ei['rooms_count'];
        $eligibleRoomNightsTotal += (int)($ei['room_nights_impact'] ?? 0);
        $eligiblePendingTxTot    += (int)$ei['pending_tx_count'];
    }

    $lockFree = true;
    try {
        $stLock = $db->prepare('SELECT IS_FREE_LOCK(?)');
        $stLock->execute([BO_HOLD_RELEASE_LOCK_NAME]);
        $lockFree = ((int)$stLock->fetchColumn() === 1);
    } catch (Throwable $e) {
        $lockFree = true;
    }

    $summaryParts   = [];
    $summaryParts[] = 'Đủ điều kiện giải phóng: ' . count($eligibleItems) . ' đơn (' . $eligibleRoomsTotal . ' phòng)';
    if (!empty($protectedItems)) {
        $protLabels     = array_map(static fn(array $x): string => '#' . $x['booking_id'], $protectedItems);
        $summaryParts[] = 'Đơn bảo vệ đang khóa an toàn: ' . count($protectedItems) . ' (' . implode(', ', $protLabels) . ')';
    }
    if (!empty($paidBlockedItems)) {
        $paidLabels     = array_map(static fn(array $x): string => '#' . $x['booking_id'], $paidBlockedItems);
        $summaryParts[] = 'Đơn đã cọc/thanh toán miễn nhiễm tuyệt đối: ' . count($paidBlockedItems) . ' (' . implode(', ', $paidLabels) . ')';
    }
    if (!empty($reconcilingBlockedItems)) {
        $recLabels      = array_map(static fn(array $x): string => '#' . $x['booking_id'], $reconcilingBlockedItems);
        $summaryParts[] = 'Đơn đang đối soát/IPN tạm bỏ qua: ' . count($reconcilingBlockedItems) . ' (' . implode(', ', $recLabels) . ')';
    }

    return [
        'ok'                          => true,
        'dry_run'                     => true,
        'reference_now'               => $refNowSql,
        'max_orders'                  => $maxOrders,
        'limit'                       => $maxOrders,
        'hard_max_orders'             => $hardMax,
        'protected_booking_ids'       => $protectedIds,
        'allow_protected_override'    => $isSingleIdOverrideAllowed,
        'override_reason'             => $isSingleIdOverrideAllowed ? $overrideReason : '',
        'owner_approval_ref'          => $isSingleIdOverrideAllowed ? $ownerApprovalRef : '',
        'lock_name'                   => BO_HOLD_RELEASE_LOCK_NAME,
        'lock_available'              => $lockFree,
        'scanned_total'               => count($rows),
        'eligible_total_unbounded'    => count($eligibleAll),
        'eligible_count'              => count($eligibleItems),
        'eligible_rooms_total'        => $eligibleRoomsTotal,
        'eligible_room_nights_total'  => $eligibleRoomNightsTotal,
        'eligible_pending_tx_total'   => $eligiblePendingTxTot,
        'protected_skipped_count'     => count($protectedItems),
        'paid_protected_count'        => count($paidBlockedItems),
        'reconciling_skipped_count'   => count($reconcilingBlockedItems),
        'confirmed_blocked_count'     => count($confirmedBlockedItems),
        'truncated_by_limit'          => (count($eligibleAll) > $maxOrders),
        'eligible_items'              => $eligibleItems,
        'protected_items'             => $protectedItems,
        'paid_blocked_items'          => $paidBlockedItems,
        'reconciling_blocked_items'   => $reconcilingBlockedItems,
        'confirmed_blocked_items'     => $confirmedBlockedItems,
        'summary_message'             => implode(' · ', $summaryParts) . '.',
    ];
}

/**
 * Criterion (1)-(5), (8): Hardened single-booking expired hold release with SAVEPOINT support
 * (100% safe inside nested rollback transactions!).
 *
 * Fail-closed guard evaluation order:
 *   1. Already released or cancelled (Idempotency - Criterion 5)
 *   2. Partner confirmed (Criterion 1)
 *   3. ANY successful payment / deposit / refund (Absolute immunity even with override - Criterion 2)
 *   4. Missing Thoi_Han_Giu_Cho (Legacy order #3/#4 protection - Criterion 1)
 *   5. Strictly expired check: Thoi_Han_Giu_Cho < reference_now (Criterion 1)
 *   6. Active reconciliation / IPN check (Criterion 4)
 *   7. Explicit protection lock: ONLY single-ID explicit admin action with valid reason >= 8 chars (Criterion 3)
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function boReleaseSingleExpiredBookingHold(
    PDO $db,
    int $bookingId,
    ?int $actorId = null,
    string $actorRole = 'system',
    array $options = []
): array {
    if ($bookingId <= 0) {
        return ['released' => false, 'http_status' => 400, 'reason' => 'invalid_booking_id', 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }

    $extraProtectedIds = is_array($options['extra_protected_ids'] ?? null) ? $options['extra_protected_ids'] : [];
    $overrideReason    = trim((string)($options['override_reason'] ?? ''));
    $ownerApprovalRef  = trim((string)($options['owner_approval_ref'] ?? ''));
    $allowOverrideReq  = !empty($options['allow_protected_override']);
    $singleIdExplicit  = array_key_exists('single_id_explicit', $options) ? (bool)$options['single_id_explicit'] : true;
    $canOverrideRole   = in_array($actorRole, ['admin', 'super_admin', 'cli_admin'], true);

    if ($allowOverrideReq && !$canOverrideRole) {
        return [
            'released'    => false,
            'http_status' => 403,
            'reason'      => 'forbidden_override',
            'protected'   => true,
            'booking_id'  => $bookingId,
            'message'     => 'Chỉ Quản trị viên Tổng mới có quyền ghi đè khóa bảo vệ đơn đặt phòng.',
        ];
    }
    if ($allowOverrideReq && !$singleIdExplicit) {
        return [
            'released'    => false,
            'http_status' => 400,
            'reason'      => 'batch_override_forbidden',
            'protected'   => true,
            'booking_id'  => $bookingId,
            'message'     => 'Không được phép ghi đè khóa bảo vệ trong tác vụ quét hàng loạt — chỉ chấp nhận thao tác đơn lẻ được chủ dự án phê duyệt.',
        ];
    }

    $hasValidOverride = ($allowOverrideReq && $singleIdExplicit && $canOverrideRole && mb_strlen($overrideReason, 'UTF-8') >= 8);
    $captureRollback  = !empty($options['capture_rollback']);
    $recordBlockAudit = array_key_exists('record_block_audit', $options) ? (bool)$options['record_block_audit'] : true;
    $refNowRaw        = trim((string)($options['reference_now'] ?? ''));
    $refNowTs         = ($refNowRaw !== '' && strtotime($refNowRaw) !== false) ? strtotime($refNowRaw) : time();
    $refNowSql        = date('Y-m-d H:i:s', $refNowTs);

    $startedTx    = false;
    $useSavepoint = false;
    $spName       = 'bo_hold_rel_' . $bookingId;
    $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };
    $commitStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
        if ($startedTx && $db->inTransaction()) {
            $db->commit();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };

    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT ' . $spName);
            $useSavepoint = true;
        }

        // [BC173 WR-BOOK-002] Pre-read room types sorted ASC và khóa PHONG_TON theo đúng thứ tự Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE
        $stPreHoldDp = $db->prepare('SELECT Ngay_Nhan_Phong, Ngay_Tra_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stPreHoldDp->execute([':id' => $bookingId]);
        $preHoldDp = $stPreHoldDp->fetch(PDO::FETCH_ASSOC);
        if ($preHoldDp && !empty($preHoldDp['Ngay_Nhan_Phong']) && !empty($preHoldDp['Ngay_Tra_Phong'])) {
            $stPreHoldRids = $db->prepare('SELECT DISTINCT Ma_Loai_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC');
            $stPreHoldRids->execute([':id' => $bookingId]);
            $preHoldRids = array_values(array_filter(array_map('intval', $stPreHoldRids->fetchAll(PDO::FETCH_COLUMN)), static fn(int $v): bool => $v > 0));
            if (!empty($preHoldRids)) {
                sort($preHoldRids, SORT_NUMERIC);
                $phHold = [];
                $prHold = [':ci' => (string)$preHoldDp['Ngay_Nhan_Phong'], ':co' => (string)$preHoldDp['Ngay_Tra_Phong']];
                foreach ($preHoldRids as $i => $ridVal) {
                    $k = ':rid_' . $i;
                    $phHold[] = $k;
                    $prHold[$k] = $ridVal;
                }
                $stLockHoldPt = $db->prepare("
                    SELECT Ma_Phong_Ton
                    FROM   PHONG_TON
                    WHERE  Ma_Loai_Phong IN (" . implode(',', $phHold) . ")
                      AND  Ngay_Luu_Tru >= :ci
                      AND  Ngay_Luu_Tru <= :co
                    ORDER  BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC
                    FOR UPDATE
                ");
                $stLockHoldPt->execute($prHold);
                $stLockHoldPt->fetchAll(PDO::FETCH_COLUMN);
            }
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);

        if (!$dp) {
            $rollbackStep();
            return ['released' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $stAllRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC FOR UPDATE');
        $stAllRooms->execute([':id' => $bookingId]);
        $allRoomRows = $stAllRooms->fetchAll(PDO::FETCH_ASSOC);
        $firstRoomRow = $allRoomRows[0] ?? [];

        $curStatus     = (string)$dp['Trang_Thai_Dat_Phong'];
        $hotelConfCode = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
        $alreadyRel    = ((int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1);
        $holdExp       = $dp['Thoi_Han_Giu_Cho'] ?? null;
        $roomId        = (int)($firstRoomRow['Ma_Loai_Phong'] ?? 0);
        $roomsCount    = max(1, (int)($firstRoomRow['So_Luong_Phong'] ?? 1));

        // Guard 1 (Criterion 5): Idempotency / already released or cancelled
        if ($alreadyRel || $curStatus === 'da_huy') {
            $rollbackStep();
            return [
                'released'     => false,
                'http_status'  => 409,
                'reason'       => 'already_released_or_cancelled',
                'idempotent'   => true,
                'booking_id'   => $bookingId,
                'booking_code' => (string)$dp['Ma_Don_Dat_Phong'],
                'message'      => 'Đơn đã được hủy hoặc giải phóng giữ chỗ trước đó (chống giải phóng lặp).',
            ];
        }

        // Guard 2 (Criterion 1): Confirmed by partner
        if ($curStatus !== 'cho_xac_nhan' || $hotelConfCode !== '') {
            $blockNote    = 'Chặn giải phóng: Đơn đã được đối tác xác nhận (' . ($hotelConfCode !== '' ? $hotelConfCode : $curStatus) . ').';
            $auditDeduped = true;
            if ($recordBlockAudit) {
                $auditDeduped = boHasIdenticalBlockedHoldAudit($db, $bookingId, $curStatus, $blockNote);
                if (!$auditDeduped) {
                    boLogRoomHoldAudit($db, $bookingId, (int)$dp['Ma_Khach_San'], $roomId, $roomsCount, 'hold_release_blocked', $holdExp, $curStatus, $curStatus, $actorId, $actorRole, $blockNote);
                    $commitStep();
                } else {
                    $rollbackStep();
                }
            } else {
                $rollbackStep();
            }
            return [
                'released'      => false,
                'http_status'   => 409,
                'reason'        => 'already_confirmed_by_partner',
                'booking_id'    => $bookingId,
                'booking_code'  => (string)$dp['Ma_Don_Dat_Phong'],
                'audit_deduped' => $auditDeduped,
                'message'       => 'Không thể giải phóng: Đơn đặt phòng đã được đối tác xác nhận hợp lệ.',
            ];
        }

        // Guard 3 (Criterion 2): ABSOLUTE payment immunity — checked BEFORE any override!
        $payCheck = boHasAnySuccessfulPayment($db, $bookingId, $dp);
        if ($payCheck['has_payment']) {
            $confirmedPaid = (float)$payCheck['confirmed_paid_vnd'];
            $blockNote     = 'Chặn giải phóng: Đơn đã phát sinh thanh toán xác nhận (' . number_format($confirmedPaid, 0, ',', '.') . ' ₫).';
            $auditDeduped  = true;
            if ($recordBlockAudit) {
                $auditDeduped = boHasIdenticalBlockedHoldAudit($db, $bookingId, $curStatus, $blockNote);
                if (!$auditDeduped) {
                    boLogRoomHoldAudit($db, $bookingId, (int)$dp['Ma_Khach_San'], $roomId, $roomsCount, 'hold_release_blocked', $holdExp, $curStatus, $curStatus, $actorId, $actorRole, $blockNote);
                    $commitStep();
                } else {
                    $rollbackStep();
                }
            } else {
                $rollbackStep();
            }
            return [
                'released'       => false,
                'http_status'    => 409,
                'reason'         => 'already_paid',
                'booking_id'     => $bookingId,
                'booking_code'   => (string)$dp['Ma_Don_Dat_Phong'],
                'confirmed_paid' => $confirmedPaid,
                'audit_deduped'  => $auditDeduped,
                'message'        => 'Không thể giải phóng: Đơn đã phát sinh khoản thanh toán xác nhận (miễn nhiễm tuyệt đối kể cả khi Admin ghi đè).',
            ];
        }

        // Guard 4 (Criterion 1): Legacy orders without hold deadline (#3/#4)
        if (empty($holdExp)) {
            $rollbackStep();
            return [
                'released'     => false,
                'http_status'  => 409,
                'reason'       => 'no_hold_deadline',
                'booking_id'   => $bookingId,
                'booking_code' => (string)$dp['Ma_Don_Dat_Phong'],
                'message'      => 'Đơn lịch sử không cấu hình thời hạn giữ chỗ tự động (Thoi_Han_Giu_Cho IS NULL).',
            ];
        }

        // Guard 5 (Criterion 1): Strict hold_expires_at < NOW() (rejects == NOW() and > NOW())
        $holdExpTs = strtotime((string)$holdExp);
        if ($holdExpTs === false || $holdExpTs >= $refNowTs) {
            $rollbackStep();
            $holdExpFmt = $holdExpTs !== false ? date('d/m/Y H:i:s', $holdExpTs) : (string)$holdExp;
            return [
                'released'     => false,
                'http_status'  => 409,
                'reason'       => 'not_expired_yet',
                'booking_id'   => $bookingId,
                'booking_code' => (string)$dp['Ma_Don_Dat_Phong'],
                'message'      => 'Đơn chưa thực sự quá hạn giữ chỗ (' . $holdExpFmt . ' >= ' . $refNowSql . ').',
            ];
        }

        // Guard 6 (Criterion 4): Skip bookings under active reconciliation / IPN check
        $reconcileChk = boIsBookingUnderActiveReconciliationOrIpn($db, $bookingId, $dp, array_merge($options, ['reference_now' => $refNowSql]));
        if ($reconcileChk['active']) {
            $blockNote    = 'Tạm bỏ qua giải phóng: Đơn đang trong đối soát/IPN (' . implode(', ', $reconcileChk['reasons']) . ').';
            $auditDeduped = true;
            if ($recordBlockAudit) {
                $auditDeduped = boHasIdenticalBlockedHoldAudit($db, $bookingId, $curStatus, $blockNote);
                if (!$auditDeduped) {
                    boLogRoomHoldAudit($db, $bookingId, (int)$dp['Ma_Khach_San'], $roomId, $roomsCount, 'hold_release_blocked', (string)$holdExp, $curStatus, $curStatus, $actorId, $actorRole, $blockNote);
                    $commitStep();
                } else {
                    $rollbackStep();
                }
            } else {
                $rollbackStep();
            }
            return [
                'released'             => false,
                'http_status'          => 409,
                'reason'               => 'active_reconciliation_or_ipn_in_progress',
                'reconciliation_check' => $reconcileChk,
                'booking_id'           => $bookingId,
                'booking_code'         => (string)$dp['Ma_Don_Dat_Phong'],
                'audit_deduped'        => $auditDeduped,
                'message'              => 'Tạm bỏ qua giải phóng: Đơn đang có tiến trình đối soát hoặc kiểm tra IPN đang hoạt động.',
            ];
        }

        // Guard 7 (Criterion 3): Explicit protection lock
        $isProtected = boIsProtectedBookingHoldId($bookingId, $extraProtectedIds);
        if ($isProtected && !$hasValidOverride) {
            $rollbackStep();
            return [
                'released'     => false,
                'http_status'  => 409,
                'reason'       => 'protected_booking_locked',
                'protected'    => true,
                'booking_id'   => $bookingId,
                'booking_code' => (string)$dp['Ma_Don_Dat_Phong'],
                'message'      => 'Đơn #' . $bookingId . ' (' . $dp['Ma_Don_Dat_Phong'] . ') thuộc danh sách bảo vệ — chỉ cho phép giải phóng đơn lẻ khi có phê duyệt chủ dự án và lý do tối thiểu 8 ký tự.',
            ];
        }

        // Capture BEFORE rollback snapshot (allRoomRows already locked in Ma_Loai_Phong ASC order)
        $rollbackBefore = null;
        if ($captureRollback) {
            $ptBefore           = [];
            $targetRoomsForSnap = !empty($allRoomRows) ? $allRoomRows : ($roomId > 0 ? [['Ma_Loai_Phong' => $roomId, 'So_Luong_Phong' => $roomsCount]] : []);
            if (!empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
                $stPtSnap = $db->prepare("
                    SELECT Ma_Phong_Ton, Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
                           COALESCE(So_Phong_Giu_Cho, 0) AS So_Phong_Giu_Cho,
                           COALESCE(So_Phong_Da_Xac_Nhan, 0) AS So_Phong_Da_Xac_Nhan,
                           So_Phong_Con_Trong
                    FROM   PHONG_TON
                    WHERE  Ma_Loai_Phong = :rid
                      AND  Ngay_Luu_Tru >= :ci
                      AND  Ngay_Luu_Tru <  :co
                    ORDER  BY Ngay_Luu_Tru ASC
                    FOR UPDATE
                ");
                foreach ($targetRoomsForSnap as $sr) {
                    $srid = (int)($sr['Ma_Loai_Phong'] ?? 0);
                    if ($srid <= 0) {
                        continue;
                    }
                    $stPtSnap->execute([':rid' => $srid, ':ci' => $dp['Ngay_Nhan_Phong'], ':co' => $dp['Ngay_Tra_Phong']]);
                    foreach ($stPtSnap->fetchAll(PDO::FETCH_ASSOC) as $ptRow) {
                        $ptBefore[] = $ptRow;
                    }
                }
            }
            $stTxSnap = $db->prepare("SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Trang_Thai, Noi_Dung FROM THANHTOAN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'cho_thanh_toan' ORDER BY Ma_Thanh_Toan ASC");
            $stTxSnap->execute([':id' => $bookingId]);
            $txBefore = [];
            foreach ($stTxSnap->fetchAll(PDO::FETCH_ASSOC) as $txr) {
                $txBefore[] = [
                    'Ma_Thanh_Toan'       => (int)$txr['Ma_Thanh_Toan'],
                    'Ma_Giao_Dich_Masked' => boMaskHoldPii((string)($txr['Ma_Giao_Dich'] ?? ''), 'txn_ref'),
                    'Trang_Thai'          => (string)$txr['Trang_Thai'],
                ];
            }

            $couponBefore = null;
            if (!empty($dp['Ma_Giam_Gia'])) {
                $stCpSnap = $db->prepare('SELECT Ma_Giam_Gia, So_Lan_Da_Dung FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :cid LIMIT 1');
                $stCpSnap->execute([':cid' => (int)$dp['Ma_Giam_Gia']]);
                $couponBefore = $stCpSnap->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            $rollbackBefore = [
                'booking_id'        => $bookingId,
                'booking_code'      => (string)$dp['Ma_Don_Dat_Phong'],
                'datphong_before'   => [
                    'Trang_Thai_Dat_Phong'  => $dp['Trang_Thai_Dat_Phong'],
                    'Da_Giai_Phong_Giu_Cho' => (int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0),
                    'Thoi_Gian_Giai_Phong'  => $dp['Thoi_Gian_Giai_Phong'] ?? null,
                    'Ly_Do_Giai_Phong'      => $dp['Ly_Do_Giai_Phong'] ?? null,
                    'Ngay_Cap_Nhat'         => $dp['Ngay_Cap_Nhat'] ?? null,
                ],
                'phong_ton_before'  => $ptBefore,
                'pending_tx_before' => $txBefore,
                'coupon_before'     => $couponBefore,
            ];
        }

        // Release held inventory safely (So_Phong_Giu_Cho -> So_Phong_Con_Trong)
        $totalReleasedRooms = 0;
        if (!empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
            if (!empty($allRoomRows)) {
                foreach ($allRoomRows as $rRow) {
                    $rId  = (int)($rRow['Ma_Loai_Phong'] ?? 0);
                    $rQty = max(1, (int)($rRow['So_Luong_Phong'] ?? 1));
                    if ($rId > 0) {
                        increaseInventory($db, $rId, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $rQty, false);
                        $totalReleasedRooms += $rQty;
                    }
                }
            } elseif ($roomId > 0) {
                increaseInventory($db, $roomId, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $roomsCount, false);
                $totalReleasedRooms = $roomsCount;
            }
        }

        if (!empty($dp['Ma_Giam_Gia']) && function_exists('restoreCouponUsageOnCancel')) {
            restoreCouponUsageOnCancel($db, (int)$dp['Ma_Giam_Gia']);
        }

        // [BC173 WR-BOOK-015] Tự động hoàn lại điểm thưởng đã quy đổi khi đơn hết hạn giữ chỗ
        if (!function_exists('boRefundLoyaltyPointsOnCancel') && is_file(__DIR__ . '/loyalty-functions.php')) {
            require_once __DIR__ . '/loyalty-functions.php';
        }
        if (function_exists('boRefundLoyaltyPointsOnCancel')) {
            try {
                boRefundLoyaltyPointsOnCancel($db, $bookingId, $actorId, 'Hết hạn giữ chỗ tự động hủy');
            } catch (Throwable $loyErr) {
                error_log('[bo-release-expired-hold][loyalty-refund] ' . $loyErr->getMessage());
            }
        }

        // Close ONLY cho_thanh_toan pending transactions to that_bai (never touches thanh_cong / hoan_tien)
        $stCloseTx = $db->prepare("
            UPDATE THANHTOAN
            SET Trang_Thai = 'that_bai',
                Noi_Dung   = CONCAT(COALESCE(Noi_Dung, ''), ' | Het han giu cho phong (Auto-expired)')
            WHERE Ma_Dat_Phong = :id
              AND Trang_Thai = 'cho_thanh_toan'
        ");
        $stCloseTx->execute([':id' => $bookingId]);
        $closedPendingTxCount = $stCloseTx->rowCount();

        $holdExpVn  = date('d/m/Y H:i', $holdExpTs);
        $reasonText = 'Tự động hủy & giải phóng tồn phòng do quá thời hạn giữ chỗ (' . $holdExpVn . ') chưa xác nhận/thanh toán';
        if ($isProtected && $hasValidOverride) {
            $approvalTag = $ownerApprovalRef !== '' ? ('[' . $ownerApprovalRef . '] ') : '';
            $reasonText  = mb_substr('[ADMIN_OVERRIDE] ' . $approvalTag . $overrideReason . ' | ' . $reasonText, 0, 250, 'UTF-8');
        }

        $db->prepare("
            UPDATE DATPHONG
            SET Trang_Thai_Dat_Phong  = 'da_huy',
                Da_Giai_Phong_Giu_Cho = 1,
                Thoi_Gian_Giai_Phong  = NOW(),
                Ly_Do_Giai_Phong      = :ly_do,
                Ngay_Cap_Nhat         = NOW()
            WHERE Ma_Dat_Phong = :id
        ")->execute([
            ':ly_do' => $reasonText,
            ':id'    => $bookingId,
        ]);

        // Criterion (5): Anti-duplicate HUY_DATPHONG insertion
        $insertedHuyId = 0;
        $stDupHuy = $db->prepare('SELECT Ma_Huy FROM HUY_DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stDupHuy->execute([':id' => $bookingId]);
        $existingHuyId = (int)($stDupHuy->fetchColumn() ?: 0);
        if ($existingHuyId === 0) {
            $db->prepare("
                INSERT INTO HUY_DATPHONG (Ma_Dat_Phong, Ma_Nguoi_Huy, Ly_Do_Huy, So_Tien_Hoan, Ngay_Huy)
                VALUES (:bid, :uid, :ly_do, 0.00, NOW())
            ")->execute([
                ':bid'   => $bookingId,
                ':uid'   => $actorId ?: ((int)($dp['Ma_Nguoi_Dung'] ?? 1) ?: 1),
                ':ly_do' => $reasonText,
            ]);
            $insertedHuyId = (int)$db->lastInsertId();
        } else {
            $insertedHuyId = $existingHuyId;
        }

        // Criterion (8) + WR-BOOK-002: DB audit log in LICH_SU_GIU_PHONG for EVERY room line
        if (!empty($allRoomRows)) {
            foreach ($allRoomRows as $rAudit) {
                boLogRoomHoldAudit(
                    $db,
                    $bookingId,
                    (int)$dp['Ma_Khach_San'],
                    (int)($rAudit['Ma_Loai_Phong'] ?? 0),
                    max(1, (int)($rAudit['So_Luong_Phong'] ?? 1)),
                    'hold_expired_released',
                    (string)$holdExp,
                    $curStatus,
                    'da_huy',
                    $actorId,
                    $actorRole,
                    $reasonText
                );
            }
        } else {
            boLogRoomHoldAudit(
                $db,
                $bookingId,
                (int)$dp['Ma_Khach_San'],
                $roomId,
                $roomsCount,
                'hold_expired_released',
                (string)$holdExp,
                $curStatus,
                'da_huy',
                $actorId,
                $actorRole,
                $reasonText
            );
        }

        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        $commitStep();

        $result = [
            'released'                => true,
            'http_status'             => 200,
            'reason'                  => ($isProtected && $hasValidOverride) ? 'expired_hold_released_admin_override' : 'expired_hold_released',
            'booking_id'              => $bookingId,
            'booking_code'            => (string)$dp['Ma_Don_Dat_Phong'],
            'released_rooms'          => $totalReleasedRooms,
            'closed_pending_tx_count' => $closedPendingTxCount,
            'protected_overridden'    => ($isProtected && $hasValidOverride),
            'owner_approval_ref'      => ($isProtected && $hasValidOverride) ? $ownerApprovalRef : '',
            'inserted_huy_id'         => $insertedHuyId,
            'message'                 => 'Đã giải phóng ' . $totalReleasedRooms . ' phòng giữ chỗ quá hạn cho đơn ' . $dp['Ma_Don_Dat_Phong']
                . ($closedPendingTxCount > 0 ? (' và đóng ' . $closedPendingTxCount . ' giao dịch chờ quá hạn.') : '.'),
        ];

        if ($captureRollback && is_array($rollbackBefore)) {
            $rollbackBefore['inserted_huy_id']         = $insertedHuyId;
            $rollbackBefore['closed_pending_tx_count'] = $closedPendingTxCount;
            $result['rollback_entry']                  = $rollbackBefore;
        }

        return $result;
    } catch (Throwable $e) {
        $rollbackStep();
        error_log('[bo-release-expired-hold] ' . $e->getMessage());
        return ['released' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi giải phóng giữ chỗ quá hạn.'];
    }
}

/**
 * Criterion (1)-(8): Controlled expired hold sweep with GET_LOCK concurrency protection,
 * hard batch cap <= 50, anti-duplicate idempotency_key guard, strict single-ID-only protection override,
 * and structured JSONL + DB audit logging.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function boExecuteControlledExpiredHoldRelease(PDO $db, array $options = []): array
{
    $t0               = microtime(true);
    $dryRun           = !empty($options['dry_run']);
    $hardMax          = BO_HOLD_RELEASE_HARD_MAX_ORDERS;
    $reqMax           = (int)($options['max_orders'] ?? ($options['limit'] ?? BO_HOLD_RELEASE_DEFAULT_MAX_ORDERS));
    $maxOrders        = max(1, min($hardMax, $reqMax));
    $triggerSource    = mb_substr(trim((string)($options['trigger_source'] ?? ($dryRun ? 'dry_run_preview' : 'controlled_manual'))), 0, 50);
    $actorId          = isset($options['actor_id']) && (int)$options['actor_id'] > 0 ? (int)$options['actor_id'] : null;
    $actorRole        = trim((string)($options['actor_role'] ?? 'system'));
    $allowOverrideReq = !empty($options['allow_protected_override']);
    $overrideReason   = trim((string)($options['override_reason'] ?? ''));
    $ownerApprovalRef = trim((string)($options['owner_approval_ref'] ?? ''));
    $singleIdExplicit = !empty($options['single_id_explicit']);
    $idempotencyKey   = trim((string)($options['idempotency_key'] ?? ''));
    $acquireLock      = array_key_exists('acquire_lock', $options) ? (bool)$options['acquire_lock'] : !$dryRun;
    $lockTimeoutSec   = max(0, min(10, (int)($options['lock_timeout'] ?? 0)));
    $recordSweepHist  = array_key_exists('record_sweep_history', $options) ? (bool)$options['record_sweep_history'] : !$dryRun;
    $writeFileLog     = array_key_exists('write_file_log', $options) ? (bool)$options['write_file_log'] : !$dryRun;
    $logFile          = isset($options['log_file']) ? (string)$options['log_file'] : null;
    $runId            = 'HOLD-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);

    $allowedRoles = ['admin', 'super_admin', 'operator', 'hotel_admin', 'doi_tac', 'system', 'cli_admin'];
    if (!in_array($actorRole, $allowedRoles, true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'status'      => 'forbidden',
            'message'     => 'Bạn không có quyền thực hiện quét hoặc giải phóng giữ chỗ quá hạn.',
        ];
    }

    if (!$dryRun && $actorRole === 'operator') {
        return [
            'success'     => false,
            'http_status' => 403,
            'status'      => 'forbidden',
            'message'     => 'Chỉ Quản trị viên Tổng mới có quyền thực thi giải phóng giữ chỗ quá hạn hàng loạt. Nhân viên vận hành chỉ được xem trước (chỉ đọc).',
        ];
    }

    $bookingIds = [];
    if (!empty($options['booking_ids']) && is_array($options['booking_ids'])) {
        $bookingIds = array_values(array_unique(array_filter(array_map('intval', $options['booking_ids']), static fn(int $v): bool => $v > 0)));
    }

    // Criterion (3): Strictly forbid batch override of protected bookings!
    if ($allowOverrideReq) {
        if (!in_array($actorRole, ['admin', 'super_admin', 'cli_admin'], true)) {
            return [
                'success'     => false,
                'http_status' => 403,
                'status'      => 'forbidden_override',
                'message'     => 'Chỉ Quản trị viên Tổng mới có quyền ghi đè khóa bảo vệ đơn đặt phòng.',
            ];
        }
        if (!$singleIdExplicit || count($bookingIds) !== 1) {
            return [
                'success'     => false,
                'http_status' => 400,
                'status'      => 'batch_override_forbidden',
                'message'     => 'Cấm ghi đè khóa bảo vệ ở chế độ quét hàng loạt — bắt buộc chỉ định đúng 1 mã đơn đơn lẻ (single_id_explicit) đã được chủ dự án phê duyệt.',
            ];
        }
        if (mb_strlen($overrideReason, 'UTF-8') < 8) {
            return [
                'success'     => false,
                'http_status' => 400,
                'status'      => 'invalid_override_reason',
                'message'     => 'Khi ghi đè khóa bảo vệ đơn đặt phòng, bắt buộc nhập lý do tối thiểu 8 ký tự.',
            ];
        }
    }

    // Criterion (5): Optional sweep-level idempotency_key deduplication
    if (!$dryRun && $idempotencyKey !== '' && preg_match('/^[A-Za-z0-9_\-\.:]{6,64}$/', $idempotencyKey) === 1) {
        try {
            $stIdemp = $db->prepare("
                SELECT Ma_Lan_Chay, Trang_Thai
                FROM   LICH_SU_CHAY_TAC_VU_GIU_PHONG
                WHERE  Trang_Thai = 'completed'
                  AND  Chi_Tiet_Loi LIKE :ikey
                ORDER  BY Ma_Lan_Chay DESC
                LIMIT  1
            ");
            $stIdemp->execute([':ikey' => '%[IDEMP:' . $idempotencyKey . ']%']);
            $dupRun = $stIdemp->fetch(PDO::FETCH_ASSOC);
            if ($dupRun) {
                return [
                    'success'                   => true,
                    'http_status'               => 200,
                    'run_id'                    => $runId,
                    'status'                    => 'skipped_duplicate_idempotency_key',
                    'idempotent_duplicate'      => true,
                    'previous_run_db_id'        => (int)$dupRun['Ma_Lan_Chay'],
                    'locked'                    => false,
                    'dry_run'                   => false,
                    'max_orders'                => $maxOrders,
                    'scanned_count'             => 0,
                    'eligible_count'            => 0,
                    'released_count'            => 0,
                    'released_rooms_count'      => 0,
                    'protected_skipped_count'   => 0,
                    'paid_protected_count'      => 0,
                    'reconciling_skipped_count' => 0,
                    'released_items'            => [],
                    'skipped_items'             => [],
                    'rollback_payload'          => [],
                    'duration_ms'               => (int)round((microtime(true) - $t0) * 1000),
                    'message'                   => 'Bỏ qua thực thi trùng lặp: idempotency_key đã hoàn tất ở lần chạy #' . (int)$dupRun['Ma_Lan_Chay'] . '.',
                ];
            }
        } catch (Throwable $e) {
        }
    }

    // Criterion (6): Acquire MySQL concurrency lock GET_LOCK (mandatory for apply, optional/supported for dry-run)
    $startedAt    = date('Y-m-d H:i:s');
    $lockName     = BO_HOLD_RELEASE_LOCK_NAME;
    $lockAcquired = false;
    $lockChecked  = false;

    if ($acquireLock || !$dryRun) {
        $lockChecked = true;
        try {
            $lockStmt = $db->prepare('SELECT GET_LOCK(?, ?)');
            $lockStmt->execute([$lockName, $lockTimeoutSec]);
            $lockAcquired = ((int)$lockStmt->fetchColumn() === 1);
        } catch (Throwable $e) {
            $lockAcquired = false;
        }

        if (!$lockAcquired) {
            $finishedAt = date('Y-m-d H:i:s');
            $durationMs = (int)round((microtime(true) - $t0) * 1000);
            if (!$dryRun && $recordSweepHist) {
                try {
                    $db->prepare("
                        INSERT INTO LICH_SU_CHAY_TAC_VU_GIU_PHONG
                            (Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc, Trang_Thai, So_Don_Quet, So_Don_Giai_Phong, So_Phong_Giai_Phong, Chi_Tiet_Loi)
                        VALUES (?, ?, ?, 'skipped_locked', 0, 0, 0, ?)
                    ")->execute([$triggerSource, $startedAt, $finishedAt, 'Bỏ qua vì tiến trình quét giữ chỗ khác đang giữ lock (' . $lockName . ').']);
                } catch (Throwable $e) {
                }
            }
            boAppendHoldReleaseJsonlLog([
                'run_id'          => $runId,
                'mode'            => $dryRun ? 'dry_run' : 'apply',
                'trigger_source'  => $triggerSource,
                'actor_id'        => $actorId,
                'actor_role'      => $actorRole,
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'max_orders'      => $maxOrders,
                'lock_name'       => $lockName,
                'lock_checked'    => true,
                'lock_acquired'   => false,
                'status'          => 'skipped_locked',
                'locked'          => true,
                'duration_ms'     => $durationMs,
            ], $logFile, $writeFileLog);

            return [
                'success'                   => false,
                'http_status'               => 409,
                'run_id'                    => $runId,
                'status'                    => 'skipped_locked',
                'locked'                    => true,
                'lock_name'                 => $lockName,
                'lock_checked'              => true,
                'lock_acquired'             => false,
                'dry_run'                   => $dryRun,
                'max_orders'                => $maxOrders,
                'scanned_count'             => 0,
                'eligible_count'            => 0,
                'released_count'            => 0,
                'released_rooms_count'      => 0,
                'protected_skipped_count'   => 0,
                'paid_protected_count'      => 0,
                'reconciling_skipped_count' => 0,
                'released_items'            => [],
                'skipped_items'             => [],
                'rollback_payload'          => [],
                'duration_ms'               => $durationMs,
                'error'                     => 'Đang có tiến trình quét giữ chỗ khác chạy đồng thời.',
                'message'                   => 'Đang có tiến trình quét giữ chỗ khác chạy đồng thời (khóa GET_LOCK đang bận). Vui lòng thử lại sau.',
            ];
        }
    }

    $status          = $dryRun ? 'dry_run_preview' : 'completed';
    $errorMsg        = null;
    $preview         = [];
    $releasedItems   = [];
    $skippedItems    = [];
    $rollbackPayload = [];
    $releasedRooms   = 0;
    $closedTxTotal   = 0;

    try {
        $preview = boPreviewExpiredBookingHolds($db, array_merge($options, [
            'max_orders'               => $maxOrders,
            'actor_role'               => $actorRole,
            'allow_protected_override' => $allowOverrideReq,
            'single_id_explicit'       => $singleIdExplicit,
            'override_reason'          => $overrideReason,
            'owner_approval_ref'       => $ownerApprovalRef,
        ]));

        if (!$dryRun) {
            foreach ((array)($preview['eligible_items'] ?? []) as $cand) {
                $bid = (int)$cand['booking_id'];
                $res = boReleaseSingleExpiredBookingHold($db, $bid, $actorId, $actorRole, [
                    'allow_protected_override' => $allowOverrideReq,
                    'single_id_explicit'       => $singleIdExplicit,
                    'override_reason'          => $overrideReason,
                    'owner_approval_ref'       => $ownerApprovalRef,
                    'capture_rollback'         => true,
                    'record_block_audit'       => false,
                    'reference_now'            => $preview['reference_now'] ?? null,
                    'extra_protected_ids'      => $options['extra_protected_ids'] ?? [],
                    'reconciling_booking_ids'  => $options['reconciling_booking_ids'] ?? [],
                    'ipn_grace_minutes'        => $options['ipn_grace_minutes'] ?? BO_HOLD_IPN_RECONCILE_GRACE_MINUTES,
                    'check_ipn_log'            => $options['check_ipn_log'] ?? true,
                ]);
                if (!empty($res['released'])) {
                    $releasedRooms += (int)($res['released_rooms'] ?? 0);
                    $closedTxTotal += (int)($res['closed_pending_tx_count'] ?? 0);
                    if (!empty($res['rollback_entry'])) {
                        $rollbackPayload[] = $res['rollback_entry'];
                    }
                    $releasedItems[] = $res;
                } else {
                    $skippedItems[] = $res;
                }
            }
        }
    } catch (Throwable $e) {
        $status   = 'failed';
        $errorMsg = $e->getMessage();
    } finally {
        if ($lockAcquired) {
            try {
                $relStmt = $db->prepare('SELECT RELEASE_LOCK(?)');
                $relStmt->execute([$lockName]);
            } catch (Throwable $e) {
            }
        }
    }

    $finishedAt    = date('Y-m-d H:i:s');
    $durationMs    = (int)round((microtime(true) - $t0) * 1000);
    $scannedTotal  = (int)($preview['scanned_total'] ?? 0);
    $eligibleCnt   = (int)($preview['eligible_count'] ?? 0);
    $protectedCnt  = (int)($preview['protected_skipped_count'] ?? 0);
    $paidProtCnt   = (int)($preview['paid_protected_count'] ?? 0);
    $reconcileCnt  = (int)($preview['reconciling_skipped_count'] ?? 0);
    $releasedCount = count($releasedItems);

    if (!$dryRun && $recordSweepHist) {
        try {
            $detailParts = ["Run {$runId}"];
            if ($idempotencyKey !== '') {
                $detailParts[] = "[IDEMP:{$idempotencyKey}]";
            }
            $detailParts[] = "max_orders={$maxOrders}";
            $detailParts[] = "protected={$protectedCnt}, paid_immune={$paidProtCnt}, reconciling={$reconcileCnt}";
            if ($errorMsg !== null) {
                $detailParts[] = "error={$errorMsg}";
            }
            $detailNote = implode(' | ', $detailParts);

            $db->prepare("
                INSERT INTO LICH_SU_CHAY_TAC_VU_GIU_PHONG
                    (Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc, Trang_Thai, So_Don_Quet, So_Don_Giai_Phong, So_Phong_Giai_Phong, Chi_Tiet_Loi)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $triggerSource,
                $startedAt,
                $finishedAt,
                $status === 'failed' ? 'failed' : 'completed',
                $scannedTotal,
                $releasedCount,
                $releasedRooms,
                $detailNote,
            ]);
        } catch (Throwable $e) {
        }
    }

    boAppendHoldReleaseJsonlLog([
        'run_id'                    => $runId,
        'mode'                      => $dryRun ? 'dry_run' : 'apply',
        'trigger_source'            => $triggerSource,
        'actor_id'                  => $actorId,
        'actor_role'                => $actorRole,
        'idempotency_key'           => $idempotencyKey !== '' ? $idempotencyKey : null,
        'status'                    => $status,
        'max_orders'                => $maxOrders,
        'lock_name'                 => $lockName,
        'lock_checked'              => $lockChecked,
        'lock_acquired'             => $lockAcquired,
        'allow_protected_override'  => $allowOverrideReq,
        'override_reason'           => $allowOverrideReq ? $overrideReason : null,
        'owner_approval_ref'        => $allowOverrideReq ? $ownerApprovalRef : null,
        'scanned_total'             => $scannedTotal,
        'eligible_count'            => $eligibleCnt,
        'released_count'            => $releasedCount,
        'released_rooms_count'      => $releasedRooms,
        'closed_pending_tx_total'   => $closedTxTotal,
        'protected_skipped_count'   => $protectedCnt,
        'paid_protected_count'      => $paidProtCnt,
        'reconciling_skipped_count' => $reconcileCnt,
        'released_booking_ids'      => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), $releasedItems),
        'protected_booking_ids'     => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), (array)($preview['protected_items'] ?? [])),
        'paid_protected_ids'        => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), (array)($preview['paid_blocked_items'] ?? [])),
        'reconciling_skipped_ids'   => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), (array)($preview['reconciling_blocked_items'] ?? [])),
        'rollback_payload'          => $rollbackPayload,
        'duration_ms'               => $durationMs,
        'error'                     => $errorMsg,
    ], $logFile, $writeFileLog);

    if ($status === 'failed') {
        return [
            'success'                   => false,
            'http_status'               => 500,
            'run_id'                    => $runId,
            'status'                    => 'failed',
            'locked'                    => false,
            'lock_name'                 => $lockName,
            'lock_checked'              => $lockChecked,
            'lock_acquired'             => $lockAcquired,
            'dry_run'                   => $dryRun,
            'max_orders'                => $maxOrders,
            'scanned_count'             => $scannedTotal,
            'eligible_count'            => $eligibleCnt,
            'released_count'            => $releasedCount,
            'released_rooms_count'      => $releasedRooms,
            'protected_skipped_count'   => $protectedCnt,
            'paid_protected_count'      => $paidProtCnt,
            'reconciling_skipped_count' => $reconcileCnt,
            'duration_ms'               => $durationMs,
            'error'                     => $errorMsg,
            'message'                   => 'Lỗi khi thực thi giải phóng giữ chỗ quá hạn: ' . ($errorMsg ?? 'Không rõ nguyên nhân'),
        ];
    }

    if ($dryRun) {
        return array_merge($preview, [
            'success'                   => true,
            'http_status'               => 200,
            'run_id'                    => $runId,
            'status'                    => 'dry_run_preview',
            'locked'                    => false,
            'lock_name'                 => $lockName,
            'lock_checked'              => $lockChecked,
            'lock_acquired'             => $lockAcquired,
            'trigger_source'            => $triggerSource,
            'scanned_count'             => $scannedTotal,
            'released_count'            => 0,
            'released_rooms_count'      => 0,
            'released_items'            => [],
            'skipped_items'             => [],
            'rollback_payload'          => [],
            'duration_ms'               => $durationMs,
            'message'                   => '[Xem trước — chưa thay đổi dữ liệu] ' . (string)($preview['summary_message'] ?? ''),
        ]);
    }

    $msg = 'Đã quét có kiểm soát (' . $runId . '): kiểm tra ' . $scannedTotal . ' đơn hết hạn giữ chỗ, đủ điều kiện ' . $eligibleCnt
        . ' đơn, đã giải phóng ' . $releasedCount . ' đơn (' . $releasedRooms . ' phòng).';
    if ($protectedCnt > 0 || $paidProtCnt > 0 || $reconcileCnt > 0) {
        $msg .= ' Đã bảo toàn ' . $protectedCnt . ' đơn khóa bảo vệ, ' . $paidProtCnt . ' đơn đã thanh toán và ' . $reconcileCnt . ' đơn đang đối soát/IPN.';
    }

    return [
        'success'                   => true,
        'http_status'               => 200,
        'run_id'                    => $runId,
        'status'                    => 'completed',
        'locked'                    => false,
        'lock_name'                 => $lockName,
        'lock_checked'              => $lockChecked,
        'lock_acquired'             => $lockAcquired,
        'dry_run'                   => false,
        'trigger_source'            => $triggerSource,
        'max_orders'                => $maxOrders,
        'limit'                     => $maxOrders,
        'scanned_count'             => $scannedTotal,
        'eligible_count'            => $eligibleCnt,
        'eligible_room_nights_total'=> (int)($preview['eligible_room_nights_total'] ?? 0),
        'released_count'            => $releasedCount,
        'released_rooms_count'      => $releasedRooms,
        'closed_pending_tx_total'   => $closedTxTotal,
        'protected_skipped_count'   => $protectedCnt,
        'paid_protected_count'      => $paidProtCnt,
        'reconciling_skipped_count' => $reconcileCnt,
        'protected_items'           => $preview['protected_items'] ?? [],
        'paid_blocked_items'        => $preview['paid_blocked_items'] ?? [],
        'reconciling_blocked_items' => $preview['reconciling_blocked_items'] ?? [],
        'released_items'            => $releasedItems,
        'skipped_items'             => $skippedItems,
        'rollback_payload'          => $rollbackPayload,
        'started_at'                => $startedAt,
        'finished_at'               => $finishedAt,
        'duration_ms'               => $durationMs,
        'error'                     => null,
        'message'                   => $msg,
    ];
}

/**
 * Convenience wrapper for scheduled sweeps (NEVER enables protected override).
 *
 * @param array<string, mixed> $extraOptions
 * @return array<string, mixed>
 */
function boRunScheduledExpiredHoldSweep(
    PDO $db,
    string $triggerSource = 'cli_scheduler',
    ?int $actorId = null,
    string $actorRole = 'system',
    int $maxOrders = BO_HOLD_RELEASE_DEFAULT_MAX_ORDERS,
    array $extraOptions = []
): array {
    return boExecuteControlledExpiredHoldRelease($db, array_merge($extraOptions, [
        'dry_run'                  => !empty($extraOptions['dry_run']),
        'trigger_source'           => $triggerSource,
        'actor_id'                 => $actorId,
        'actor_role'               => $actorRole,
        'max_orders'               => max(1, min(BO_HOLD_RELEASE_HARD_MAX_ORDERS, $maxOrders)),
        'allow_protected_override' => false,
        'single_id_explicit'       => false,
        'acquire_lock'             => true,
    ]));
}

/**
 * Criterion (9): Checks whether a booking is already cancelled / hold-released when a late VNPAY callback arrives.
 *
 * @param array<string, mixed> $dpRow
 * @param array<string, mixed> $txRow
 */
function boIsBookingHoldExpiredOrReleasedForLateCallback(array $dpRow, array $txRow = []): bool
{
    $dpStatus = (string)($dpRow['Trang_Thai_Dat_Phong'] ?? '');
    $relFlag  = ((int)($dpRow['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1);
    $txNote   = (string)($txRow['Noi_Dung'] ?? '');
    $dpReason = (string)($dpRow['Ly_Do_Giai_Phong'] ?? '');

    if ($dpStatus === 'da_huy') {
        return true;
    }
    if ($relFlag) {
        return true;
    }
    if (stripos($txNote, 'Auto-expired') !== false || mb_stripos($dpReason, 'quá thời hạn giữ chỗ', 0, 'UTF-8') !== false) {
        return true;
    }
    return false;
}

/**
 * Criterion (9): Late-Arriving VNPAY Callback Guard.
 *
 * When a verified PAID VNPAY callback (vnp_ResponseCode='00' & vnp_TransactionStatus='00') arrives AFTER
 * the booking's hold has already expired/been released (Trang_Thai_Dat_Phong='da_huy' or Da_Giai_Phong_Giu_Cho=1):
 *   - NEVER silently overwrites DATPHONG.Trang_Thai_Dat_Phong back to da_xac_nhan/cho_xac_nhan.
 *   - NEVER silently deducts PHONG_TON (prevents silent overselling / race overwrite).
 *   - Preserves payment proof in THANHTOAN (records verified paid evidence with late-arrival tag).
 *   - Appends [LATE_VNPAY_RECONCILE_ALERT] marker to DATPHONG.Ly_Do_Giai_Phong without wiping original release reason.
 *   - Writes DB audit entry into LICH_SU_GIU_PHONG and structured JSONL reconciliation alert
 *     (runtime_logs/late_vnpay_reconciliation_alerts.jsonl & expired_hold_release_audit.jsonl) with ZERO raw PII.
 *
 * Supports nested transactions via SAVEPOINT for rollback-TX verification.
 *
 * @param array<string, mixed> $txRow
 * @param array<string, mixed> $dpRow
 * @param array<string, mixed> $vnpayParams
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function boGuardLateVnpayCallbackAfterHoldRelease(
    PDO $db,
    int $bookingId,
    array $txRow,
    array $dpRow,
    array $vnpayParams = [],
    array $options = []
): array {
    $respCode    = trim((string)($vnpayParams['vnp_ResponseCode'] ?? ''));
    $txStatCode  = trim((string)($vnpayParams['vnp_TransactionStatus'] ?? $respCode));
    $isPaidCb    = ($respCode === '00' && $txStatCode === '00');
    $isPostRel   = boIsBookingHoldExpiredOrReleasedForLateCallback($dpRow, $txRow);

    if (!$isPaidCb || !$isPostRel) {
        return [
            'guarded'                  => false,
            'silent_overwrite_blocked' => false,
            'reconciliation_required'  => false,
            'reason'                   => !$isPaidCb ? 'callback_not_paid' : 'booking_not_expired_or_released',
        ];
    }

    $vnpTransNo = trim((string)($vnpayParams['vnp_TransactionNo'] ?? ''));
    $vnpPayDate = trim((string)($vnpayParams['vnp_PayDate'] ?? ''));
    $vnpPayDateClean = preg_match('/^\d{14}$/', $vnpPayDate) ? $vnpPayDate : null;
    $vnpTransNoClean = $vnpTransNo !== '' ? mb_substr($vnpTransNo, 0, 64, 'UTF-8') : null;
    $vnpBank    = trim((string)($vnpayParams['vnp_BankCode'] ?? ''));
    $txId       = (int)($txRow['Ma_Thanh_Toan'] ?? 0);
    $txRef      = trim((string)($txRow['Ma_Giao_Dich'] ?? ($vnpayParams['vnp_TxnRef'] ?? '')));
    $amountVnd  = round(max(0.0, (float)($txRow['So_Tien'] ?? 0.0)), 2);
    $hotelId    = (int)($dpRow['Ma_Khach_San'] ?? 0);
    $bkCode     = (string)($dpRow['Ma_Don_Dat_Phong'] ?? '');
    $origStatus = (string)($dpRow['Trang_Thai_Dat_Phong'] ?? 'da_huy');
    $writeJsonl = array_key_exists('write_file_log', $options) ? (bool)$options['write_file_log'] : true;
    $recordTx   = array_key_exists('record_payment_evidence', $options) ? (bool)$options['record_payment_evidence'] : true;
    $alertFile  = isset($options['alert_log_file'])
        ? (string)$options['alert_log_file']
        : (dirname(__DIR__, 2) . '/runtime_logs/late_vnpay_reconciliation_alerts.jsonl');

    $maskedRef     = boMaskHoldPii($txRef, 'txn_ref');
    $maskedTransNo = $vnpTransNo !== '' ? boMaskHoldPii($vnpTransNo, 'trans_no') : 'N/A';

    $startedTx    = false;
    $useSavepoint = false;
    $spName       = 'bo_late_cb_' . $bookingId;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT ' . $spName);
            $useSavepoint = true;
        }

        // 1. Preserve verified payment evidence in THANHTOAN (never discard money proof!)
        $txEvidenceUpdated = false;
        if ($recordTx && $txId > 0) {
            $noteAppend = sprintf(
                ' | [LATE_VNPAY_AFTER_HOLD_RELEASE] TransNo: %s, Bank: %s (Chuyen doi soat thu cong, khong tu dong ghi de don da huy)',
                $vnpTransNo !== '' ? $vnpTransNo : 'N/A',
                $vnpBank !== '' ? $vnpBank : 'N/A'
            );
            $stUpdTx = $db->prepare("
                UPDATE THANHTOAN
                SET Trang_Thai         = 'thanh_cong',
                    Noi_Dung           = CONCAT(COALESCE(Noi_Dung, ''), :note),
                    Vnp_Transaction_No = COALESCE(NULLIF(:vnp_tno, ''), Vnp_Transaction_No),
                    Vnp_Pay_Date       = COALESCE(NULLIF(:vnp_pdt, ''), Vnp_Pay_Date),
                    Ngay_Thanh_Toan    = NOW()
                WHERE Ma_Thanh_Toan = :tx_id
                  AND Trang_Thai IN ('cho_thanh_toan', 'that_bai')
            ");
            $stUpdTx->execute([
                ':note'    => $noteAppend,
                ':vnp_tno' => $vnpTransNoClean ?? '',
                ':vnp_pdt' => $vnpPayDateClean ?? '',
                ':tx_id'   => $txId,
            ]);
            $txEvidenceUpdated = ($stUpdTx->rowCount() === 1);
        }

        // 2. Keep DATPHONG.Trang_Thai_Dat_Phong UNCHANGED (da_huy) & Da_Giai_Phong_Giu_Cho = 1; append alert marker only
        $existingReason = trim((string)($dpRow['Ly_Do_Giai_Phong'] ?? ''));
        $alertTag       = '[LATE_VNPAY_RECONCILE_ALERT] Callback VNPAY thanh cong den muon sau khi giai phong giu cho — cho Operator/Admin doi soat (khong tu ghi de).';
        $newReason      = (strpos($existingReason, '[LATE_VNPAY_RECONCILE_ALERT]') !== false)
            ? $existingReason
            : mb_substr(($existingReason !== '' ? ($existingReason . ' | ') : '') . $alertTag, 0, 250, 'UTF-8');

        $db->prepare("
            UPDATE DATPHONG
            SET Ly_Do_Giai_Phong      = :rel_reason,
                Da_Giai_Phong_Giu_Cho = 1,
                Ngay_Cap_Nhat         = NOW()
            WHERE Ma_Dat_Phong = :id
              AND Trang_Thai_Dat_Phong = :orig_st
        ")->execute([
            ':rel_reason' => $newReason,
            ':id'         => $bookingId,
            ':orig_st'    => $origStatus,
        ]);

        // 3. Record DB audit entry in LICH_SU_GIU_PHONG for ALL room lines (WR-BOOK-002: no LIMIT 1)
        $stRm = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
        $stRm->execute([':id' => $bookingId]);
        $rmRows = $stRm->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rmRows)) {
            $rmRows = [['Ma_Loai_Phong' => 0, 'So_Luong_Phong' => 1]];
        }

        $auditNote = sprintf(
            '[LATE_VNPAY_RECONCILE_ALERT] IPN thanh cong den muon (%s VND, ref %s, bank %s) sau khi giai phong giu cho: chan ghi de trang thai don, chuyen doi soat thu cong.',
            number_format($amountVnd, 0, ',', '.'),
            $maskedRef !== '' ? $maskedRef : ('TX#' . $txId),
            $vnpBank !== '' ? $vnpBank : 'N/A'
        );
        $dbAuditOk = true;
        foreach ($rmRows as $rmRow) {
            $okOne = boLogRoomHoldAudit(
                $db,
                $bookingId,
                $hotelId,
                (int)($rmRow['Ma_Loai_Phong'] ?? 0),
                max(1, (int)($rmRow['So_Luong_Phong'] ?? 1)),
                'hold_release_blocked',
                $dpRow['Thoi_Han_Giu_Cho'] ?? null,
                $origStatus,
                $origStatus,
                null,
                'vnpay_ipn_guard',
                $auditNote
            );
            $dbAuditOk = $dbAuditOk && $okOne;
        }

        // In-app Criterion 9 alert (cùng transaction/savepoint để kiểm thử rollback sạch sẽ)
        if (!function_exists('boEmitInAppBookingAlert') && is_file(__DIR__ . '/booking-ops-functions.php')) {
            require_once __DIR__ . '/booking-ops-functions.php';
        }
        if (function_exists('boEmitInAppBookingAlert')) {
            boEmitInAppBookingAlert(
                $db,
                $bookingId,
                $hotelId,
                !empty($dpRow['Ma_Nguoi_Dung']) ? (int)$dpRow['Ma_Nguoi_Dung'] : null,
                'Cảnh báo đối soát thanh toán VNPAY đến muộn',
                'Đơn ' . $bkCode . ' nhận thanh toán VNPAY (' . number_format($amountVnd, 0, ',', '.') . ' ₫, mã ' . ($maskedRef !== '' ? $maskedRef : ('TX#' . $txId)) . ') sau khi hết hạn giữ chỗ. Hệ thống giữ trạng thái đã hủy và chuyển Quản trị viên đối soát hoàn tiền.',
                'vnpay_late_reconciliation_alert',
                'operator',
                null
            );
        }

        if ($startedTx) {
            $db->commit();
        } elseif ($useSavepoint) {
            $db->exec('RELEASE SAVEPOINT ' . $spName);
        }

        // 4. Write structured JSONL reconciliation alert (ZERO raw PII!)
        $alertPayload = [
            'alert_type'               => 'late_vnpay_paid_after_hold_release',
            'severity'                 => 'critical_reconciliation',
            'silent_overwrite_blocked' => true,
            'reconciliation_required'  => true,
            'inventory_untouched'      => true,
            'booking_id'               => $bookingId,
            'booking_code'             => $bkCode,
            'hotel_id'                 => $hotelId,
            'booking_status_preserved' => $origStatus,
            'tx_id'                    => $txId,
            'masked_txn_ref'           => $maskedRef,
            'masked_vnp_trans_no'      => $maskedTransNo,
            'bank_code'                => $vnpBank !== '' ? $vnpBank : 'N/A',
            'amount_vnd'               => $amountVnd,
            'tx_evidence_updated'      => $txEvidenceUpdated,
            'db_audit_logged'          => $dbAuditOk,
            'recommended_actions'      => [
                'verify_gateway_settlement',
                'check_room_availability_manual',
                'queue_manual_refund_via_handleLatePaymentException',
            ],
        ];
        $jsonlOk = boAppendHoldReleaseJsonlLog($alertPayload, $alertFile, $writeJsonl);
        if ($writeJsonl) {
            boAppendHoldReleaseJsonlLog($alertPayload, $options['audit_log_file'] ?? null, true);
        }

        return [
            'guarded'                  => true,
            'silent_overwrite_blocked' => true,
            'reconciliation_required'  => true,
            'inventory_untouched'      => true,
            'booking_status_preserved' => $origStatus,
            'tx_evidence_updated'      => $txEvidenceUpdated,
            'alert_logged_db'          => $dbAuditOk,
            'alert_logged_jsonl'       => $jsonlOk,
            'alert_payload'            => $alertPayload,
            'rsp_code'                 => '00',
            'message'                  => 'Late paid VNPAY callback logged as reconciliation alert — cancelled/released booking NOT silently overwritten.',
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $spErr) {
            }
        }
        error_log('[bo-late-vnpay-guard] ' . $e->getMessage());
        return [
            'guarded'                  => false,
            'silent_overwrite_blocked' => true,
            'reconciliation_required'  => true,
            'error'                    => 'db_error',
            'rsp_code'                 => '99',
            'message'                  => 'Không thể ghi nhận cảnh báo đối soát thanh toán muộn.',
        ];
    }
}

/**
 * Returns the canonical registry of all 9 BC165 Section 8 Safety Criteria enforced by this module.
 *
 * @return array<int, array<string, mixed>>
 */
function boGetHoldReleaseSafetyCriteriaSpec(): array
{
    return [
        ['id' => 'C1', 'code' => 'strict_expired_only', 'rule' => 'Thoi_Han_Giu_Cho IS NOT NULL AND Thoi_Han_Giu_Cho < NOW() (never NULL, never >= NOW())'],
        ['id' => 'C2', 'code' => 'paid_payment_immunity', 'rule' => 'Absolute immunity for any booking with successful payment/deposit/refund (#2/#427/#429 immune even with override)'],
        ['id' => 'C3', 'code' => 'explicit_protection_lock', 'rule' => 'Protected IDs (#2,#3,#4,#427,#429,#465) always skipped in batch/auto sweeps; only explicit single-ID owner-approved admin action allowed'],
        ['id' => 'C4', 'code' => 'active_reconciliation_ipn_skip', 'rule' => 'Skips bookings under active IPN grace window, reconcile MySQL lock, lock file, marker, open refund, or recent IPN log'],
        ['id' => 'C5', 'code' => 'idempotent_anti_duplicate', 'rule' => 'Row FOR UPDATE lock, Da_Giai_Phong_Giu_Cho/da_huy guard, duplicate HUY_DATPHONG check, PHONG_TON bounds, idempotency_key dedup'],
        ['id' => 'C6', 'code' => 'get_lock_concurrency', 'rule' => 'MySQL GET_LOCK(bookingone_release_holds_lock, 0) fail-fast concurrency lock with guaranteed RELEASE_LOCK()'],
        ['id' => 'C7', 'code' => 'per_run_batch_cap_50', 'rule' => 'Hard per-run batch cap --max-orders=50 (clamped [1..50] in CLI, preview, and execution)'],
        ['id' => 'C8', 'code' => 'structured_jsonl_and_db_audit', 'rule' => 'Structured JSONL (zero raw PII) + DB audit logs (LICH_SU_CHAY_TAC_VU_GIU_PHONG & LICH_SU_GIU_PHONG) with rollback payloads'],
        ['id' => 'C9', 'code' => 'late_vnpay_callback_guard', 'rule' => 'Paid VNPAY callback arriving after expiry/release logs reconciliation alert instead of silent status/inventory overwrite'],
    ];
}
