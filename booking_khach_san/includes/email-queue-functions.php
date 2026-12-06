<?php
/**
 * booking_khach_san/includes/email-queue-functions.php
 * [BC174 / WR-BOOK-016] Async Email Retry Queue, Exponential Backoff, Crash Recovery & Admin Retry API.
 *
 * Key guarantees:
 * - MariaDB 10.4.32 safe (NO SELECT ... FOR UPDATE SKIP LOCKED):
 *   Uses MySQL GET_LOCK('bookingone_email_queue_lock', 0) + atomic single-statement
 *   UPDATE ... ORDER BY Uu_Tien ASC, Ma_Email_Log ASC LIMIT N with unique worker token (Locked_By).
 * - ZERO SMTP I/O inside any open DB transaction.
 * - Interactive/secret auth emails (login_otp, password_reset, token-bearing setup links) are
 *   explicitly rejected from async Payload_Json persistence (zero plaintext tokens/secrets in DB).
 * - Exponential backoff on transient SMTP failure: 60s -> 300s -> 900s -> 3600s, up to
 *   So_Lan_Thu_Toi_Da (default 5), then failed_permanent.
 * - Crash/restart stale-lock recovery for processing rows older than 5 minutes.
 * - Payload_Json pruned to NULL upon terminal 'sent' to minimize PII retention and DB footprint.
 *
 * Zero UTF-8 BOM. PHP 8.0+ compatible. Direct HTTP access blocked (403).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('403 Forbidden');
}

if (!defined('BO_EMAIL_QUEUE_LOCK_NAME')) {
    define('BO_EMAIL_QUEUE_LOCK_NAME', 'bookingone_email_queue_lock');
}
if (!defined('BO_EMAIL_QUEUE_DEFAULT_BATCH_SIZE')) {
    define('BO_EMAIL_QUEUE_DEFAULT_BATCH_SIZE', 20);
}
if (!defined('BO_EMAIL_QUEUE_HARD_MAX_BATCH_SIZE')) {
    define('BO_EMAIL_QUEUE_HARD_MAX_BATCH_SIZE', 50);
}
if (!defined('BO_EMAIL_QUEUE_DEFAULT_MAX_ATTEMPTS')) {
    define('BO_EMAIL_QUEUE_DEFAULT_MAX_ATTEMPTS', 5);
}
if (!defined('BO_EMAIL_QUEUE_STALE_LOCK_MINUTES')) {
    define('BO_EMAIL_QUEUE_STALE_LOCK_MINUTES', 5);
}

/**
 * Danh sách loại email bí mật / xác thực tức thì TUYỆT ĐỐI KHÔNG được lưu Payload_Json vào hàng đợi async.
 */
function boGetForbiddenQueueEmailTypes(): array
{
    return [
        'login_otp',
        'otp',
        'email_otp',
        'password_reset',
        'reset_password',
        'forgot_password',
        'partner_onboarding_token',
    ];
}

/**
 * Danh sách các loại email nghiệp vụ được hỗ trợ bởi hàng đợi async (bao gồm tên chuẩn & alias hợp đồng BC174).
 */
function boGetSupportedQueueEmailCategories(): array
{
    return [
        // 1. Booking Confirmation
        'booking_created'             => ['category' => 'booking_confirm', 'priority' => 20],
        'booking_confirm'             => ['category' => 'booking_confirm', 'priority' => 20],
        // 2. Payment / Invoice / Refund
        'payment_deposit'             => ['category' => 'payment_confirm', 'priority' => 10],
        'payment_full'                => ['category' => 'payment_confirm', 'priority' => 10],
        'payment_confirm'             => ['category' => 'payment_confirm', 'priority' => 10],
        'invoice'                     => ['category' => 'invoice',         'priority' => 10],
        'refund_updated'              => ['category' => 'payment_confirm', 'priority' => 25],
        // 3. Hotel Confirmation / Rejection
        'hotel_confirmed'             => ['category' => 'hotel_confirm',   'priority' => 15],
        'hotel_rejected'              => ['category' => 'hotel_confirm',   'priority' => 15],
        'hotel_confirm'               => ['category' => 'hotel_confirm',   'priority' => 15],
        // 4. Booking Cancellation
        'booking_cancelled'           => ['category' => 'cancel',          'priority' => 20],
        'cancel'                      => ['category' => 'cancel',          'priority' => 20],
        // 5. Date-Change / Reschedule (Mode A & Mode B)
        'booking_rescheduled'         => ['category' => 'reschedule_approved', 'priority' => 20],
        'reschedule_requested'        => ['category' => 'reschedule_request',  'priority' => 20],
        'reschedule_request'          => ['category' => 'reschedule_request',  'priority' => 20],
        'reschedule_approved'         => ['category' => 'reschedule_approved', 'priority' => 20],
        'reschedule_rejected'         => ['category' => 'reschedule_rejected', 'priority' => 20],
        'reschedule_expired'          => ['category' => 'reschedule_rejected', 'priority' => 20],
        // 6. Stay Extension
        'booking_extended'            => ['category' => 'extension',       'priority' => 20],
        'extension'                   => ['category' => 'extension',       'priority' => 20],
        // 7. Partner Notifications & Account Welcome
        'partner_booking_created'     => ['category' => 'partner_notify',  'priority' => 25],
        'partner_booking_cancelled'   => ['category' => 'partner_notify',  'priority' => 25],
        'partner_booking_rescheduled' => ['category' => 'partner_notify',  'priority' => 25],
        'partner_booking_extended'    => ['category' => 'partner_notify',  'priority' => 25],
        'partner_reschedule_requested'=> ['category' => 'partner_notify',  'priority' => 25],
        'partner_onboarding_approved' => ['category' => 'partner_notify',  'priority' => 25],
        'partner_notify'              => ['category' => 'partner_notify',  'priority' => 25],
        'registration_welcome'        => ['category' => 'welcome',         'priority' => 50],
        'welcome'                     => ['category' => 'welcome',         'priority' => 50],
        // Controlled QA self-test
        'queue_self_test'             => ['category' => 'queue_self_test', 'priority' => 90],
    ];
}

/**
 * Chuẩn hóa tên loại email (lowercase, [a-z0-9_-], tối đa 60 ký tự).
 */
function boNormalizeQueueEmailType(string $rawType): string
{
    $clean = strtolower(trim($rawType));
    $clean = preg_replace('/[^a-z0-9_\-]/', '_', $clean) ?? '';
    $clean = trim($clean, '_-');
    if ($clean === '') {
        return 'booking_created';
    }
    return substr($clean, 0, 60);
}

/**
 * Xác định độ ưu tiên xử lý (số nhỏ xử lý trước).
 */
function boResolveEmailQueuePriority(string $emailType, ?int $explicitPriority = null): int
{
    if ($explicitPriority !== null && $explicitPriority >= 1 && $explicitPriority <= 255) {
        return $explicitPriority;
    }
    $map = boGetSupportedQueueEmailCategories();
    if (isset($map[$emailType]['priority'])) {
        return (int)$map[$emailType]['priority'];
    }
    return 50;
}

/**
 * Kiểm tra địa chỉ email có thuộc miền local/QA sink hay không (tuyệt đối không gửi ra SMTP thực).
 */
function boIsLocalQaSinkEmail(string $email): bool
{
    $lower = strtolower(trim($email));
    if ($lower === '') {
        return false;
    }
    return str_ends_with($lower, '@bookingone.local') || str_ends_with($lower, '@test.local');
}

/**
 * Kiểm tra payload có rò rỉ bí mật (SMTP_PASSWORD, raw password-reset/setup token URL) hay không.
 */
function boEmailPayloadContainsSensitiveSecret(string $htmlBody, string $textBody, array $meta = []): ?string
{
    $combined = $htmlBody . "\n" . $textBody . "\n" . (json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');

    // Kiểm tra liên kết chứa token đặt lại / thiết lập mật khẩu 1 lần
    if (preg_match('/(?:dat-lai-mat-khau\.php\?[^"\'\s]*token=|reset_token=|setup_token=)[A-Za-z0-9._\-]{12,}/i', $combined)) {
        return 'password_setup_or_reset_token_detected';
    }

    // Kiểm tra không bao giờ chứa SMTP_PASSWORD đang cấu hình
    $smtpPass = (string)(getenv('SMTP_PASSWORD') !== false ? getenv('SMTP_PASSWORD') : ($_ENV['SMTP_PASSWORD'] ?? ''));
    if ($smtpPass === '' && function_exists('boEnv')) {
        $smtpPass = (string)boEnv('SMTP_PASSWORD', '');
    }
    if (strlen($smtpPass) >= 6 && strpos($combined, $smtpPass) !== false) {
        return 'smtp_password_leak_detected';
    }

    return null;
}

/**
 * Làm sạch chuỗi thông báo lỗi trước khi lưu vào EMAIL_LOG (không rò rỉ SMTP_PASSWORD hay ký tự xuống dòng).
 */
function boSanitizeEmailQueueError(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $clean = trim(str_replace(["\r", "\n", "\t"], ' ', $raw));
    if ($clean === '') {
        return null;
    }
    $smtpPass = (string)(getenv('SMTP_PASSWORD') !== false ? getenv('SMTP_PASSWORD') : ($_ENV['SMTP_PASSWORD'] ?? ''));
    if ($smtpPass === '' && function_exists('boEnv')) {
        $smtpPass = (string)boEnv('SMTP_PASSWORD', '');
    }
    if (strlen($smtpPass) >= 4) {
        $clean = str_replace($smtpPass, '[REDACTED]', $clean);
    }
    return mb_substr($clean, 0, 500, 'UTF-8');
}

/**
 * [BC174 / WR-BOOK-016] Lịch backoff hàm mũ (giây) cho lỗi SMTP tạm thời:
 * Attempt 1 thất bại -> 60s
 * Attempt 2 thất bại -> 300s (5 phút)
 * Attempt 3 thất bại -> 900s (15 phút)
 * Attempt 4+ thất bại -> 3600s (60 phút)
 */
function boComputeEmailBackoffSeconds(int $completedAttempt): int
{
    return match (true) {
        $completedAttempt <= 1 => 60,
        $completedAttempt === 2 => 300,
        $completedAttempt === 3 => 900,
        default => 3600,
    };
}

/**
 * [BC174 / WR-BOOK-016] Phân loại lỗi gửi SMTP là 'permanent' (dừng thử lại) hay 'transient' (thử lại với backoff).
 */
function boClassifySmtpFailure(array $sendRes): string
{
    if (!empty($sendRes['permanent'])) {
        return 'permanent';
    }
    if (!empty($sendRes['transient'])) {
        return 'transient';
    }

    $reason   = strtolower(trim((string)($sendRes['reason'] ?? '')));
    $smtpCode = (int)($sendRes['smtp_code'] ?? 0);

    $permanentReasons = [
        'invalid_recipient',
        'missing_payload',
        'permanent_smtp_error',
        'recipient_rejected',
        'secret_email_forbidden_in_queue',
    ];
    if (in_array($reason, $permanentReasons, true)) {
        return 'permanent';
    }

    $transientReasons = [
        'connect_failed',
        'tls_failed',
        'socket_write_failed',
        'transient_smtp_error',
        'smtp_exception',
        'not_configured',
        'auth_failed',
    ];
    if (in_array($reason, $transientReasons, true)) {
        return 'transient';
    }

    if (in_array($smtpCode, [550, 551, 552, 553, 554], true)) {
        return 'permanent';
    }
    if ($smtpCode === 0 || ($smtpCode >= 400 && $smtpCode < 500)) {
        return 'transient';
    }

    // Các mã 5xx còn lại (như 535 auth/config tạm sai) vẫn cho phép retry có kiểm soát cho tới So_Lan_Thu_Toi_Da
    return 'transient';
}

/**
 * [BC174 / WR-BOOK-016] Đưa một email nghiệp vụ vào hàng đợi EMAIL_LOG (nguyên tử, chống trùng qua Khoa_Chong_Trung).
 * TUYỆT ĐỐI KHÔNG mở kết nối SMTP trong hàm này và mặc định từ chối chạy bên trong transaction DB đang mở.
 *
 * @param PDO   $db
 * @param array $job
 * @return array
 */
function boEnqueueEmail(PDO $db, array $job): array
{
    $allowInTx = !empty($job['allow_in_transaction']);
    if ($db->inTransaction() && !$allowInTx) {
        error_log('[BookingOne][EmailQueue] Active DB transaction guard blocked boEnqueueEmail() to prevent leaking uncommitted/rolled-back email.');
        return [
            'ok'      => false,
            'queued'  => false,
            'skipped' => true,
            'reason'  => 'active_transaction_guard',
            'error'   => 'Không được đưa email vào hàng đợi bên trong DB transaction đang mở.',
        ];
    }

    $rawType   = (string)($job['loai_email'] ?? ($job['email_type'] ?? ($job['category'] ?? 'booking_created')));
    $loaiEmail = boNormalizeQueueEmailType($rawType);

    if (in_array($loaiEmail, boGetForbiddenQueueEmailTypes(), true)) {
        return [
            'ok'      => false,
            'queued'  => false,
            'skipped' => true,
            'reason'  => 'secret_email_forbidden_in_queue',
            'error'   => 'Email xác thực/bảo mật (' . $loaiEmail . ') phải gửi đồng bộ và không được lưu vào hàng đợi async.',
        ];
    }

    $rawBookingId = $job['ma_dat_phong'] ?? ($job['booking_id'] ?? null);
    $bookingId    = ($rawBookingId !== null && (int)$rawBookingId > 0) ? (int)$rawBookingId : null;

    $toEmail  = trim((string)($job['email_nhan'] ?? ($job['to_email'] ?? '')));
    $toName   = trim((string)($job['ten_nguoi_nhan'] ?? ($job['to_name'] ?? '')));
    $subject  = trim((string)($job['tieu_de'] ?? ($job['subject'] ?? '')));
    $htmlBody = (string)($job['html_body'] ?? '');
    $textBody = (string)($job['text_body'] ?? '');
    if ($textBody === '' && $htmlBody !== '') {
        $textBody = trim(html_entity_decode(strip_tags($htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    $meta = isset($job['meta']) && is_array($job['meta']) ? $job['meta'] : [];

    // Đảm bảo không bao giờ lưu token bí mật hoặc SMTP_PASSWORD vào Payload_Json
    $secretViolation = boEmailPayloadContainsSensitiveSecret($htmlBody, $textBody, $meta);
    if ($secretViolation !== null) {
        error_log('[BookingOne][EmailQueue] Blocked enqueue due to sensitive secret policy: ' . $secretViolation);
        return [
            'ok'      => false,
            'queued'  => false,
            'skipped' => true,
            'reason'  => 'secret_email_forbidden_in_queue',
            'error'   => 'Nội dung email chứa token/bí mật bảo mật không được phép lưu vào hàng đợi CSDL.',
        ];
    }

    $supportedMap = boGetSupportedQueueEmailCategories();
    $category     = (string)($job['category'] ?? ($supportedMap[$loaiEmail]['category'] ?? $loaiEmail));
    $priorityRaw  = isset($job['uu_tien']) ? (int)$job['uu_tien'] : (isset($job['priority']) ? (int)$job['priority'] : null);
    $priority     = boResolveEmailQueuePriority($loaiEmail, $priorityRaw);

    $maxAttemptsRaw = $job['so_lan_thu_toi_da'] ?? ($job['max_attempts'] ?? BO_EMAIL_QUEUE_DEFAULT_MAX_ATTEMPTS);
    $maxAttempts    = max(1, min(10, (int)$maxAttemptsRaw));

    $delaySeconds = isset($job['delay_seconds']) ? max(0, min(86400, (int)$job['delay_seconds'])) : 0;

    $rawDedup = trim((string)($job['khoa_chong_trung'] ?? ($job['dedup_key'] ?? '')));
    if ($rawDedup === '') {
        $rawDedup = $loaiEmail . ':' . ($bookingId ?? 0) . ':' . substr(hash('sha256', strtolower($toEmail) . '|' . $subject), 0, 24);
    }
    $cleanDedup = mb_substr($rawDedup, 0, 120, 'UTF-8');
    $cleanEmail = mb_substr($toEmail, 0, 150, 'UTF-8');
    $cleanSubj  = mb_substr($subject !== '' ? $subject : '[BookingOne] Thông báo hệ thống', 0, 255, 'UTF-8');

    // Kiểm tra email người nhận hợp lệ; nếu không hợp lệ ghi nhận failed_permanent (So_Lan_Thu=0, không thử lại)
    if ($toEmail === '' || preg_match('/[\r\n]/', $toEmail) || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
        $errMsg = 'Địa chỉ email người nhận không hợp lệ.';
        try {
            $stInv = $db->prepare("
                INSERT IGNORE INTO EMAIL_LOG (
                    Ma_Dat_Phong, Loai_Email, Khoa_Chong_Trung, Email_Nhan, Tieu_De,
                    Trang_Thai, So_Lan_Thu, So_Lan_Thu_Toi_Da, Thoi_Diem_Thu_Lai_Tiep,
                    Thong_Bao_Loi, Loi_Cuoi, Payload_Json, Uu_Tien,
                    Locked_By, Locked_At, Ngay_Gui, Ngay_Tao, Ngay_Cap_Nhat
                ) VALUES (
                    :dp_id, :loai, :dedup, :email, :tieu_de,
                    'failed_permanent', 0, :max_att, NULL,
                    :err1, :err2, NULL, :prio,
                    NULL, NULL, NOW(), NOW(), NOW()
                )
            ");
            $stInv->execute([
                ':dp_id'   => $bookingId,
                ':loai'    => $loaiEmail,
                ':dedup'   => $cleanDedup,
                ':email'   => $cleanEmail !== '' ? $cleanEmail : '(invalid)',
                ':tieu_de' => $cleanSubj,
                ':max_att' => $maxAttempts,
                ':err1'    => $errMsg,
                ':err2'    => $errMsg,
                ':prio'    => $priority,
            ]);
        } catch (Throwable $e) {
            error_log('[BookingOne][EmailQueue] Failed recording invalid_recipient: ' . $e->getMessage());
        }
        return [
            'ok'        => false,
            'queued'    => false,
            'duplicate' => false,
            'status'    => 'failed_permanent',
            'reason'    => 'invalid_recipient',
            'dedup_key' => $cleanDedup,
            'error'     => $errMsg,
        ];
    }

    if ($htmlBody === '' && $textBody === '') {
        return [
            'ok'      => false,
            'queued'  => false,
            'reason'  => 'missing_payload',
            'error'   => 'Nội dung email (html_body/text_body) không được để trống.',
        ];
    }

    $payloadArr = [
        'version'   => 1,
        'to_name'   => mb_substr($toName, 0, 150, 'UTF-8'),
        'html_body' => $htmlBody,
        'text_body' => $textBody,
        'category'  => $category,
        'meta'      => $meta,
    ];
    $payloadJson = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payloadJson) || $payloadJson === '') {
        return [
            'ok'     => false,
            'queued' => false,
            'reason' => 'payload_encode_failed',
            'error'  => 'Không thể mã hóa Payload_Json cho hàng đợi email.',
        ];
    }

    $nextRetrySql = $delaySeconds > 0
        ? ('DATE_ADD(NOW(), INTERVAL ' . $delaySeconds . ' SECOND)')
        : 'NULL';

    try {
        $stmt = $db->prepare("
            INSERT IGNORE INTO EMAIL_LOG (
                Ma_Dat_Phong, Loai_Email, Khoa_Chong_Trung, Email_Nhan, Tieu_De,
                Trang_Thai, So_Lan_Thu, So_Lan_Thu_Toi_Da, Thoi_Diem_Thu_Lai_Tiep,
                Thong_Bao_Loi, Loi_Cuoi, Payload_Json, Uu_Tien,
                Locked_By, Locked_At, Ngay_Gui, Ngay_Tao, Ngay_Cap_Nhat
            ) VALUES (
                :dp_id, :loai, :dedup, :email, :tieu_de,
                'queued', 0, :max_att, {$nextRetrySql},
                NULL, NULL, :payload, :prio,
                NULL, NULL, NOW(), NOW(), NOW()
            )
        ");
        $stmt->execute([
            ':dp_id'   => $bookingId,
            ':loai'    => $loaiEmail,
            ':dedup'   => $cleanDedup,
            ':email'   => $cleanEmail,
            ':tieu_de' => $cleanSubj,
            ':max_att' => $maxAttempts,
            ':payload' => $payloadJson,
            ':prio'    => $priority,
        ]);

        if ($stmt->rowCount() === 1) {
            $newId = (int)$db->lastInsertId();
            return [
                'ok'           => true,
                'queued'       => true,
                'duplicate'    => false,
                'status'       => 'queued',
                'email_log_id' => $newId,
                'loai_email'   => $loaiEmail,
                'priority'     => $priority,
                'max_attempts' => $maxAttempts,
                'dedup_key'    => $cleanDedup,
            ];
        }

        // Trùng Khoa_Chong_Trung (UNIQUE KEY uk_email_log_dedup) — idempotent no-op
        $stExist = $db->prepare('SELECT Ma_Email_Log, Trang_Thai, So_Lan_Thu FROM EMAIL_LOG WHERE Khoa_Chong_Trung = :k LIMIT 1');
        $stExist->execute([':k' => $cleanDedup]);
        $existing = $stExist->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'ok'              => true,
            'queued'          => false,
            'duplicate'       => true,
            'reason'          => 'duplicate_dedup_key',
            'email_log_id'    => (int)($existing['Ma_Email_Log'] ?? 0),
            'existing_status' => (string)($existing['Trang_Thai'] ?? ''),
            'status'          => (string)($existing['Trang_Thai'] ?? ''),
            'so_lan_thu'      => (int)($existing['So_Lan_Thu'] ?? 0),
            'dedup_key'       => $cleanDedup,
        ];
    } catch (Throwable $e) {
        error_log('[BookingOne][EmailQueue] boEnqueueEmail failed: ' . $e->getMessage());
        return [
            'ok'        => false,
            'queued'    => false,
            'duplicate' => false,
            'reason'    => 'db_enqueue_error',
            'dedup_key' => $cleanDedup,
            'error'     => 'Lỗi CSDL khi đưa email vào hàng đợi.',
        ];
    }
}

/**
 * Helper nội bộ: xây dựng mệnh đề lọc SQL an toàn cho claim/recovery/dry-run.
 *
 * @return array{sql: string, params: array}
 */
function boBuildEmailQueueFilterClause(array $filters, string $alias = ''): array
{
    $p       = $alias !== '' ? ($alias . '.') : '';
    $clauses = [];
    $params  = [];

    if (!empty($filters['only_self_test'])) {
        $clauses[] = "{$p}Loai_Email = 'queue_self_test'";
        $clauses[] = "LOWER({$p}Email_Nhan) = 'qa-sink@bookingone.local'";
    } else {
        if (!empty($filters['exclude_self_test'])) {
            $clauses[] = "{$p}Loai_Email <> 'queue_self_test'";
        }
        if (!empty($filters['loai_email']) && is_string($filters['loai_email'])) {
            $clauses[]           = "{$p}Loai_Email = :flt_loai";
            $params[':flt_loai'] = boNormalizeQueueEmailType($filters['loai_email']);
        }
    }

    if (!empty($filters['dedup_prefix']) && is_string($filters['dedup_prefix'])) {
        $clauses[]                 = "{$p}Khoa_Chong_Trung LIKE :flt_dedup_pfx";
        $params[':flt_dedup_pfx']  = $filters['dedup_prefix'] . '%';
    }

    if (!empty($filters['email_log_ids']) && is_array($filters['email_log_ids'])) {
        $cleanIds = [];
        foreach ($filters['email_log_ids'] as $rawId) {
            $idInt = (int)$rawId;
            if ($idInt > 0) {
                $cleanIds[] = $idInt;
            }
        }
        $cleanIds = array_values(array_unique($cleanIds));
        if (!empty($cleanIds)) {
            $inParts = [];
            foreach ($cleanIds as $idx => $idInt) {
                $k = ':flt_id_' . $idx;
                $inParts[]   = $k;
                $params[$k]  = $idInt;
            }
            $clauses[] = "{$p}Ma_Email_Log IN (" . implode(',', $inParts) . ')';
        }
    }

    return [
        'sql'    => empty($clauses) ? '' : (' AND ' . implode(' AND ', $clauses)),
        'params' => $params,
    ];
}

/**
 * [BC174 / WR-BOOK-016] Phục hồi các bản ghi bị treo ở trạng thái 'processing' sau sự cố crash/restart
 * (Locked_At < DATE_SUB(NOW(), INTERVAL :staleMinutes MINUTE)).
 * - Nếu So_Lan_Thu >= So_Lan_Thu_Toi_Da -> chuyển sang 'failed_permanent'.
 * - Ngược lại -> trả về 'retrying' (Thoi_Diem_Thu_Lai_Tiep = NOW()) và xóa Locked_By / Locked_At để xử lý ngay.
 *
 * @return int Tổng số bản ghi đã phục hồi.
 */
function boRecoverStaleEmailLocks(PDO $db, int $staleMinutes = BO_EMAIL_QUEUE_STALE_LOCK_MINUTES, array $filters = []): int
{
    $safeStale = max(1, min(1440, $staleMinutes));
    $flt       = boBuildEmailQueueFilterClause($filters);
    $recovered = 0;

    // 1. Bản ghi bị treo đã chạm ngưỡng thử tối đa -> failed_permanent
    $sqlExhausted = "
        UPDATE EMAIL_LOG
        SET Trang_Thai = 'failed_permanent',
            Locked_By = NULL,
            Locked_At = NULL,
            Thoi_Diem_Thu_Lai_Tiep = NULL,
            Loi_Cuoi = COALESCE(NULLIF(Loi_Cuoi, ''), 'Recovered stale worker lock after reaching max attempts'),
            Thong_Bao_Loi = COALESCE(NULLIF(Thong_Bao_Loi, ''), 'Recovered stale worker lock after reaching max attempts'),
            Ngay_Cap_Nhat = NOW()
        WHERE Trang_Thai = 'processing'
          AND Locked_At IS NOT NULL
          AND Locked_At < DATE_SUB(NOW(), INTERVAL {$safeStale} MINUTE)
          AND So_Lan_Thu >= So_Lan_Thu_Toi_Da
          {$flt['sql']}
    ";
    $st1 = $db->prepare($sqlExhausted);
    $st1->execute($flt['params']);
    $recovered += $st1->rowCount();

    // 2. Bản ghi bị treo còn lượt thử -> trả về 'retrying' sẵn sàng chạy lại ngay
    $notePrefix = 'Recovered stale processing lock (> ' . $safeStale . 'm)';
    $sqlRetry   = "
        UPDATE EMAIL_LOG
        SET Trang_Thai = 'retrying',
            Locked_By = NULL,
            Locked_At = NULL,
            Thoi_Diem_Thu_Lai_Tiep = NOW(),
            Loi_Cuoi = LEFT(IF(Loi_Cuoi IS NOT NULL AND Loi_Cuoi <> '', CONCAT(:note1, ' | ', Loi_Cuoi), :note2), 500),
            Thong_Bao_Loi = LEFT(IF(Thong_Bao_Loi IS NOT NULL AND Thong_Bao_Loi <> '', CONCAT(:note3, ' | ', Thong_Bao_Loi), :note4), 500),
            Ngay_Cap_Nhat = NOW()
        WHERE Trang_Thai = 'processing'
          AND Locked_At IS NOT NULL
          AND Locked_At < DATE_SUB(NOW(), INTERVAL {$safeStale} MINUTE)
          AND So_Lan_Thu < So_Lan_Thu_Toi_Da
          {$flt['sql']}
    ";
    $st2 = $db->prepare($sqlRetry);
    $st2->execute(array_merge($flt['params'], [
        ':note1' => $notePrefix,
        ':note2' => $notePrefix,
        ':note3' => $notePrefix,
        ':note4' => $notePrefix,
    ]));
    $recovered += $st2->rowCount();

    return $recovered;
}

/**
 * [BC174 / WR-BOOK-016] MariaDB 10.4.32-safe two-step atomic batch claim (KHÔNG dùng SKIP LOCKED).
 * Bước 1: UPDATE nguyên tử gán Trang_Thai='processing', Locked_By=:worker, Locked_At=NOW() với ORDER BY Uu_Tien ASC, Ma_Email_Log ASC LIMIT N.
 * Bước 2: SELECT toàn bộ bản ghi thuộc về :worker để gửi ngoài transaction.
 *
 * @return array<int, array<string, mixed>>
 */
function boClaimEmailQueueBatch(PDO $db, string $workerToken, int $batchSize = BO_EMAIL_QUEUE_DEFAULT_BATCH_SIZE, array $filters = []): array
{
    $safeBatch = max(1, min(BO_EMAIL_QUEUE_HARD_MAX_BATCH_SIZE, $batchSize));
    $cleanTok  = mb_substr(trim($workerToken), 0, 80, 'UTF-8');
    if ($cleanTok === '') {
        $cleanTok = 'w_' . getmypid() . '_' . bin2hex(random_bytes(4));
    }

    $flt = boBuildEmailQueueFilterClause($filters);

    // Bước 1: Atomic single-statement claim an toàn trên MariaDB 10.4.32
    $sqlClaim = "
        UPDATE EMAIL_LOG
        SET Trang_Thai = 'processing',
            Locked_By = :worker,
            Locked_At = NOW(),
            Ngay_Cap_Nhat = NOW()
        WHERE Trang_Thai IN ('queued', 'retrying')
          AND (Thoi_Diem_Thu_Lai_Tiep IS NULL OR Thoi_Diem_Thu_Lai_Tiep <= NOW())
          AND Locked_At IS NULL
          {$flt['sql']}
        ORDER BY Uu_Tien ASC, Ma_Email_Log ASC
        LIMIT {$safeBatch}
    ";
    $stClaim = $db->prepare($sqlClaim);
    $stClaim->execute(array_merge($flt['params'], [':worker' => $cleanTok]));

    if ($stClaim->rowCount() <= 0) {
        return [];
    }

    // Bước 2: Đọc danh sách bản ghi đã được worker hiện tại sở hữu
    $stFetch = $db->prepare("
        SELECT *
        FROM   EMAIL_LOG
        WHERE  Locked_By = :worker
          AND  Trang_Thai = 'processing'
        ORDER  BY Uu_Tien ASC, Ma_Email_Log ASC
    ");
    $stFetch->execute([':worker' => $cleanTok]);
    return $stFetch->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * [BC174 / WR-BOOK-016] Thống kê trực tiếp trạng thái hàng đợi EMAIL_LOG cho Admin Monitor & CLI.
 */
function boGetEmailQueueStats(PDO $db): array
{
    $byStatus = [
        'queued'           => 0,
        'processing'       => 0,
        'retrying'         => 0,
        'sent'             => 0,
        'failed'           => 0,
        'failed_permanent' => 0,
        'skipped'          => 0,
    ];
    $total = 0;

    try {
        $rows = $db->query('SELECT Trang_Thai, COUNT(*) AS cnt FROM EMAIL_LOG GROUP BY Trang_Thai')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = (string)($r['Trang_Thai'] ?? '');
            $c = (int)($r['cnt'] ?? 0);
            $total += $c;
            if (array_key_exists($k, $byStatus)) {
                $byStatus[$k] = $c;
            }
        }

        $dueNow = (int)$db->query("
            SELECT COUNT(*)
            FROM   EMAIL_LOG
            WHERE  Trang_Thai IN ('queued', 'retrying')
              AND  Locked_At IS NULL
              AND  (Thoi_Diem_Thu_Lai_Tiep IS NULL OR Thoi_Diem_Thu_Lai_Tiep <= NOW())
        ")->fetchColumn();

        $staleMin   = BO_EMAIL_QUEUE_STALE_LOCK_MINUTES;
        $staleLocks = (int)$db->query("
            SELECT COUNT(*)
            FROM   EMAIL_LOG
            WHERE  Trang_Thai = 'processing'
              AND  Locked_At IS NOT NULL
              AND  Locked_At < DATE_SUB(NOW(), INTERVAL {$staleMin} MINUTE)
        ")->fetchColumn();

        $lastSentAt    = $db->query("SELECT MAX(Ngay_Gui) FROM EMAIL_LOG WHERE Trang_Thai = 'sent'")->fetchColumn() ?: null;
        $lastUpdatedAt = $db->query('SELECT MAX(Ngay_Cap_Nhat) FROM EMAIL_LOG')->fetchColumn() ?: null;

        return array_merge([
            'ok'              => true,
            'total'           => $total,
            'by_status'       => $byStatus,
            'due_now'         => $dueNow,
            'stale_locks'     => $staleLocks,
            'last_sent_at'    => is_string($lastSentAt) ? $lastSentAt : null,
            'last_updated_at' => is_string($lastUpdatedAt) ? $lastUpdatedAt : null,
        ], $byStatus);
    } catch (Throwable $e) {
        return array_merge([
            'ok'              => false,
            'error'           => $e->getMessage(),
            'total'           => 0,
            'by_status'       => $byStatus,
            'due_now'         => 0,
            'stale_locks'     => 0,
            'last_sent_at'    => null,
            'last_updated_at' => null,
        ], $byStatus);
    }
}

/**
 * [BC174 / WR-BOOK-016] Bộ xử lý hàng loạt hàng đợi email bất đồng bộ (MariaDB 10.4.32 safe).
 *
 * Options:
 * - batch_size|batch|limit (int, default 20, hard cap 50)
 * - dry_run (bool, default false -> 0 DB writes, 0 SMTP calls)
 * - acquire_lock (bool, default true -> MySQL GET_LOCK('bookingone_email_queue_lock', 0))
 * - lock_timeout (int, default 0)
 * - stale_minutes (int, default 5)
 * - transport ('smtp'|'qa_sink', default 'smtp')
 * - transport_fn (?callable)
 * - worker_token (string)
 * - only_self_test (bool, default false)
 * - include_self_test (bool, default false)
 * - loai_email (?string)
 * - dedup_prefix (?string)
 * - email_log_ids (array<int>)
 */
function boProcessEmailQueueBatch(PDO $db, array $opts = []): array
{
    $startedAt    = microtime(true);
    $dryRun       = !empty($opts['dry_run']);
    $rawBatch     = $opts['batch_size'] ?? ($opts['batch'] ?? ($opts['limit'] ?? BO_EMAIL_QUEUE_DEFAULT_BATCH_SIZE));
    $batchSize    = max(1, min(BO_EMAIL_QUEUE_HARD_MAX_BATCH_SIZE, (int)$rawBatch));
    $acquireLock  = array_key_exists('acquire_lock', $opts) ? (bool)$opts['acquire_lock'] : true;
    $lockTimeout  = max(0, min(10, (int)($opts['lock_timeout'] ?? 0)));
    $staleMinutes = max(1, min(1440, (int)($opts['stale_minutes'] ?? BO_EMAIL_QUEUE_STALE_LOCK_MINUTES)));
    $transport    = strtolower(trim((string)($opts['transport'] ?? 'smtp')));
    if (!in_array($transport, ['smtp', 'qa_sink'], true)) {
        $transport = 'smtp';
    }
    $transportFn = (isset($opts['transport_fn']) && is_callable($opts['transport_fn'])) ? $opts['transport_fn'] : null;

    if ($db->inTransaction()) {
        return [
            'ok'          => false,
            'status'      => 'active_transaction_forbidden',
            'error'       => 'Không được chạy boProcessEmailQueueBatch() bên trong DB transaction đang mở.',
            'duration_ms' => (int)round((microtime(true) - $startedAt) * 1000),
        ];
    }

    $hostPart    = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)(gethostname() ?: 'local')) ?: 'local';
    $workerToken = !empty($opts['worker_token'])
        ? mb_substr(trim((string)$opts['worker_token']), 0, 80, 'UTF-8')
        : ('w_' . substr($hostPart, 0, 20) . '_' . getmypid() . '_' . bin2hex(random_bytes(4)));

    $filters = [
        'only_self_test'    => !empty($opts['only_self_test']),
        'exclude_self_test' => ($transport === 'smtp' && $transportFn === null && empty($opts['include_self_test']) && empty($opts['only_self_test'])),
        'loai_email'        => $opts['loai_email'] ?? null,
        'dedup_prefix'      => $opts['dedup_prefix'] ?? null,
        'email_log_ids'     => $opts['email_log_ids'] ?? null,
    ];

    $lockChecked  = false;
    $lockAcquired = false;

    try {
        if ($acquireLock) {
            $lockChecked = true;
            $stLock = $db->prepare('SELECT GET_LOCK(:lname, :ltimeout)');
            $stLock->execute([
                ':lname'    => BO_EMAIL_QUEUE_LOCK_NAME,
                ':ltimeout' => $lockTimeout,
            ]);
            $got = $stLock->fetchColumn();
            $lockAcquired = ((string)$got === '1' || $got === 1);
            if (!$lockAcquired) {
                return [
                    'ok'                => true,
                    'status'            => 'locked_by_another_worker',
                    'locked'            => true,
                    'lock_name'         => BO_EMAIL_QUEUE_LOCK_NAME,
                    'lock_checked'      => true,
                    'lock_acquired'     => false,
                    'mode'              => $dryRun ? 'dry_run' : 'execute',
                    'transport'         => $transport,
                    'worker_token'      => $workerToken,
                    'batch_size'        => $batchSize,
                    'recovered_stale'   => 0,
                    'claimed_count'     => 0,
                    'processed_count'   => 0,
                    'sent_count'        => 0,
                    'retrying_count'    => 0,
                    'failed_perm_count' => 0,
                    'skipped_count'     => 0,
                    'duration_ms'       => (int)round((microtime(true) - $startedAt) * 1000),
                ];
            }
        }

        // Chế độ --dry-run: chỉ kiểm đếm, TUYỆT ĐỐI 0 ghi DB và 0 SMTP
        if ($dryRun) {
            $flt = boBuildEmailQueueFilterClause($filters);
            $stDue = $db->prepare("
                SELECT COUNT(*)
                FROM   EMAIL_LOG
                WHERE  Trang_Thai IN ('queued', 'retrying')
                  AND  Locked_At IS NULL
                  AND  (Thoi_Diem_Thu_Lai_Tiep IS NULL OR Thoi_Diem_Thu_Lai_Tiep <= NOW())
                  {$flt['sql']}
            ");
            $stDue->execute($flt['params']);
            $dueCount = (int)$stDue->fetchColumn();

            $stStale = $db->prepare("
                SELECT COUNT(*)
                FROM   EMAIL_LOG
                WHERE  Trang_Thai = 'processing'
                  AND  Locked_At IS NOT NULL
                  AND  Locked_At < DATE_SUB(NOW(), INTERVAL {$staleMinutes} MINUTE)
                  {$flt['sql']}
            ");
            $stStale->execute($flt['params']);
            $staleCount = (int)$stStale->fetchColumn();

            return [
                'ok'                => true,
                'status'            => 'dry_run_ok',
                'locked'            => false,
                'lock_name'         => BO_EMAIL_QUEUE_LOCK_NAME,
                'lock_checked'      => $lockChecked,
                'lock_acquired'     => $lockAcquired,
                'mode'              => 'dry_run',
                'transport'         => $transport,
                'worker_token'      => $workerToken,
                'batch_size'        => $batchSize,
                'due_count'         => $dueCount,
                'would_claim_count' => min($dueCount, $batchSize),
                'stale_locks_found' => $staleCount,
                'recovered_stale'   => 0,
                'claimed_count'     => 0,
                'processed_count'   => 0,
                'sent_count'        => 0,
                'retrying_count'    => 0,
                'failed_perm_count' => 0,
                'skipped_count'     => 0,
                'duration_ms'       => (int)round((microtime(true) - $startedAt) * 1000),
            ];
        }

        // 1. Phục hồi các khóa processing bị treo (> staleMinutes phút)
        $recoveredStale = boRecoverStaleEmailLocks($db, $staleMinutes, $filters);

        // 2. Atomic batch claim (MariaDB 10.4 safe)
        $claimedRows = boClaimEmailQueueBatch($db, $workerToken, $batchSize, $filters);
        $claimedCnt  = count($claimedRows);

        // Đảm bảo mail-functions.php được nạp khi cần SMTP thực hoặc rebuild payload cũ
        if ($claimedCnt > 0 && !function_exists('smtpSendRawEmail') && is_file(__DIR__ . '/mail-functions.php')) {
            require_once __DIR__ . '/mail-functions.php';
        }

        $sentCount       = 0;
        $retryingCount   = 0;
        $failedPermCount = 0;
        $skippedCount    = 0;
        $itemResults     = [];

        $stMarkSent = $db->prepare("
            UPDATE EMAIL_LOG
            SET Trang_Thai = 'sent',
                So_Lan_Thu = LEAST(255, So_Lan_Thu + 1),
                Thoi_Diem_Thu_Lai_Tiep = NULL,
                Thong_Bao_Loi = NULL,
                Loi_Cuoi = NULL,
                Payload_Json = NULL,
                Locked_By = NULL,
                Locked_At = NULL,
                Ngay_Gui = NOW(),
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Email_Log = :id
              AND Locked_By = :worker
        ");

        $stMarkPerm = $db->prepare("
            UPDATE EMAIL_LOG
            SET Trang_Thai = 'failed_permanent',
                So_Lan_Thu = :attempt,
                Thoi_Diem_Thu_Lai_Tiep = NULL,
                Thong_Bao_Loi = :err1,
                Loi_Cuoi = :err2,
                Locked_By = NULL,
                Locked_At = NULL,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Email_Log = :id
              AND Locked_By = :worker
        ");

        $stReleaseSkipped = $db->prepare("
            UPDATE EMAIL_LOG
            SET Trang_Thai = :st,
                Thong_Bao_Loi = :err1,
                Loi_Cuoi = :err2,
                Locked_By = NULL,
                Locked_At = NULL,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Email_Log = :id
              AND Locked_By = :worker
        ");

        foreach ($claimedRows as $row) {
            $id          = (int)$row['Ma_Email_Log'];
            $loaiEmail   = (string)($row['Loai_Email'] ?? '');
            $toEmail     = trim((string)($row['Email_Nhan'] ?? ''));
            $subject     = (string)($row['Tieu_De'] ?? '');
            $curAttempt  = (int)($row['So_Lan_Thu'] ?? 0);
            $maxAttempts = max(1, (int)($row['So_Lan_Thu_Toi_Da'] ?? BO_EMAIL_QUEUE_DEFAULT_MAX_ATTEMPTS));
            $bookingId   = !empty($row['Ma_Dat_Phong']) ? (int)$row['Ma_Dat_Phong'] : null;

            // Giải mã Payload_Json hoặc dựng lại nội dung từ Ma_Dat_Phong cho bản ghi failed cũ
            $toName   = '';
            $htmlBody = '';
            $textBody = '';
            if (!empty($row['Payload_Json'])) {
                $decoded = json_decode((string)$row['Payload_Json'], true);
                if (is_array($decoded)) {
                    $toName   = trim((string)($decoded['to_name'] ?? ''));
                    $htmlBody = (string)($decoded['html_body'] ?? '');
                    $textBody = (string)($decoded['text_body'] ?? '');
                }
            } elseif ($bookingId !== null && $bookingId > 0) {
                $rebuilt = null;
                if (str_starts_with($loaiEmail, 'partner_') && function_exists('buildPartnerBookingEmailContent')) {
                    $evType = match ($loaiEmail) {
                        'partner_booking_cancelled'    => 'booking_cancelled',
                        'partner_booking_rescheduled'  => 'booking_rescheduled',
                        'partner_booking_extended'     => 'booking_extended',
                        'partner_reschedule_requested' => 'reschedule_requested',
                        default                        => 'booking_created',
                    };
                    $rebuilt = buildPartnerBookingEmailContent($db, $bookingId, $evType);
                } elseif (function_exists('buildBookingEmailContent')) {
                    $rebuilt = buildBookingEmailContent($db, $bookingId, $loaiEmail);
                }
                if (is_array($rebuilt)) {
                    $toName   = (string)($rebuilt['to_name'] ?? '');
                    $htmlBody = (string)($rebuilt['html_body'] ?? '');
                    $textBody = (string)($rebuilt['text_body'] ?? '');
                    if ($subject === '' && !empty($rebuilt['subject'])) {
                        $subject = (string)$rebuilt['subject'];
                    }
                }
            }

            if ($textBody === '' && $htmlBody !== '') {
                $textBody = trim(html_entity_decode(strip_tags($htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }

            // Bảo vệ chốt chặn qa_sink / local domain:
            // - qa_sink TUYỆT ĐỐI không được đánh dấu 'sent' email khách hàng thật
            // - smtp thực TUYỆT ĐỐI không được gửi email tới miền @bookingone.local / @test.local
            if ($transportFn === null && $transport === 'qa_sink' && !boIsLocalQaSinkEmail($toEmail) && $loaiEmail !== 'queue_self_test') {
                $stReleaseSkipped->execute([
                    ':st'     => ($curAttempt > 0 ? 'retrying' : 'queued'),
                    ':err1'   => $row['Thong_Bao_Loi'] ?? null,
                    ':err2'   => $row['Loi_Cuoi'] ?? null,
                    ':id'     => $id,
                    ':worker' => $workerToken,
                ]);
                $skippedCount++;
                $itemResults[] = ['email_log_id' => $id, 'loai_email' => $loaiEmail, 'outcome' => 'skipped_non_qa_on_qa_sink'];
                continue;
            }

            if ($transportFn === null && $transport === 'smtp' && boIsLocalQaSinkEmail($toEmail)) {
                $skipErr = 'Bỏ qua gửi SMTP thực cho miền kiểm thử cục bộ (.local).';
                $stReleaseSkipped->execute([
                    ':st'     => 'skipped',
                    ':err1'   => $skipErr,
                    ':err2'   => $skipErr,
                    ':id'     => $id,
                    ':worker' => $workerToken,
                ]);
                $skippedCount++;
                $itemResults[] = ['email_log_id' => $id, 'loai_email' => $loaiEmail, 'outcome' => 'skipped_local_domain'];
                continue;
            }

            // Kiểm tra điều kiện hợp lệ trước khi gửi
            $sendRes = null;
            if ($toEmail === '' || preg_match('/[\r\n]/', $toEmail) || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
                $sendRes = ['ok' => false, 'permanent' => true, 'reason' => 'invalid_recipient', 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
            } elseif ($htmlBody === '' && $textBody === '') {
                $sendRes = ['ok' => false, 'permanent' => true, 'reason' => 'missing_payload', 'error' => 'Thiếu nội dung Payload_Json để gửi email.'];
            } elseif ($transportFn !== null) {
                try {
                    $sendRes = $transportFn($toEmail, $toName, $subject, $htmlBody, $textBody, $row);
                    if (!is_array($sendRes)) {
                        $sendRes = ['ok' => (bool)$sendRes];
                    }
                } catch (Throwable $te) {
                    $sendRes = [
                        'ok'        => false,
                        'transient' => true,
                        'reason'    => 'smtp_exception',
                        'error'     => $te->getMessage(),
                    ];
                }
            } elseif ($transport === 'qa_sink') {
                $sendRes = ['ok' => true, 'transport' => 'qa_sink'];
            } else {
                // Single-attempt SMTP gửi NGOÀI DB transaction; retry/backoff do hàng đợi điều phối
                if (function_exists('smtpSendRawEmail')) {
                    $sendRes = smtpSendRawEmail($toEmail, $toName, $subject, $htmlBody, $textBody, null, 1);
                } else {
                    $sendRes = ['ok' => false, 'transient' => true, 'reason' => 'not_configured', 'error' => 'Không tìm thấy hàm smtpSendRawEmail.'];
                }
            }

            if (!empty($sendRes['ok'])) {
                $stMarkSent->execute([
                    ':id'     => $id,
                    ':worker' => $workerToken,
                ]);
                $sentCount++;
                $itemResults[] = [
                    'email_log_id' => $id,
                    'loai_email'   => $loaiEmail,
                    'outcome'      => 'sent',
                    'attempt'      => $curAttempt + 1,
                ];
                continue;
            }

            // Xử lý thất bại: phân loại permanent vs transient + backoff hàm mũ
            $nextAttempt    = min(255, $curAttempt + 1);
            $classification = boClassifySmtpFailure($sendRes);
            $sanitizedErr   = boSanitizeEmailQueueError((string)($sendRes['error'] ?? ($sendRes['reason'] ?? 'Lỗi gửi email SMTP.')));

            if ($classification === 'permanent' || $nextAttempt >= $maxAttempts) {
                $stMarkPerm->execute([
                    ':attempt' => $nextAttempt,
                    ':err1'    => $sanitizedErr,
                    ':err2'    => $sanitizedErr,
                    ':id'      => $id,
                    ':worker'  => $workerToken,
                ]);
                $failedPermCount++;
                $itemResults[] = [
                    'email_log_id'   => $id,
                    'loai_email'     => $loaiEmail,
                    'outcome'        => 'failed_permanent',
                    'classification' => $classification,
                    'attempt'        => $nextAttempt,
                    'max_attempts'   => $maxAttempts,
                ];
            } else {
                $backoffSec = boComputeEmailBackoffSeconds($nextAttempt);
                $stRetry = $db->prepare("
                    UPDATE EMAIL_LOG
                    SET Trang_Thai = 'retrying',
                        So_Lan_Thu = :attempt,
                        Thoi_Diem_Thu_Lai_Tiep = DATE_ADD(NOW(), INTERVAL {$backoffSec} SECOND),
                        Thong_Bao_Loi = :err1,
                        Loi_Cuoi = :err2,
                        Locked_By = NULL,
                        Locked_At = NULL,
                        Ngay_Cap_Nhat = NOW()
                    WHERE Ma_Email_Log = :id
                      AND Locked_By = :worker
                ");
                $stRetry->execute([
                    ':attempt' => $nextAttempt,
                    ':err1'    => $sanitizedErr,
                    ':err2'    => $sanitizedErr,
                    ':id'      => $id,
                    ':worker'  => $workerToken,
                ]);
                $retryingCount++;
                $itemResults[] = [
                    'email_log_id'    => $id,
                    'loai_email'      => $loaiEmail,
                    'outcome'         => 'retrying',
                    'classification'  => $classification,
                    'attempt'         => $nextAttempt,
                    'max_attempts'    => $maxAttempts,
                    'backoff_seconds' => $backoffSec,
                ];
            }
        }

        return [
            'ok'                => true,
            'status'            => 'completed',
            'locked'            => false,
            'lock_name'         => BO_EMAIL_QUEUE_LOCK_NAME,
            'lock_checked'      => $lockChecked,
            'lock_acquired'     => $lockAcquired,
            'mode'              => 'execute',
            'transport'         => $transport,
            'worker_token'      => $workerToken,
            'batch_size'        => $batchSize,
            'recovered_stale'   => $recoveredStale,
            'claimed_count'     => $claimedCnt,
            'processed_count'   => $sentCount + $retryingCount + $failedPermCount,
            'sent_count'        => $sentCount,
            'retrying_count'    => $retryingCount,
            'failed_perm_count' => $failedPermCount,
            'skipped_count'     => $skippedCount,
            'items'             => $itemResults,
            'duration_ms'       => (int)round((microtime(true) - $startedAt) * 1000),
        ];
    } catch (Throwable $e) {
        error_log('[BookingOne][EmailQueue] boProcessEmailQueueBatch error: ' . $e->getMessage());
        return [
            'ok'                => false,
            'status'            => 'failed',
            'locked'            => false,
            'lock_name'         => BO_EMAIL_QUEUE_LOCK_NAME,
            'lock_checked'      => $lockChecked,
            'lock_acquired'     => $lockAcquired,
            'mode'              => $dryRun ? 'dry_run' : 'execute',
            'transport'         => $transport,
            'worker_token'      => $workerToken,
            'batch_size'        => $batchSize,
            'error'             => boSanitizeEmailQueueError($e->getMessage()),
            'duration_ms'       => (int)round((microtime(true) - $startedAt) * 1000),
        ];
    } finally {
        if ($lockAcquired) {
            try {
                $stRel = $db->prepare('SELECT RELEASE_LOCK(:lname)');
                $stRel->execute([':lname' => BO_EMAIL_QUEUE_LOCK_NAME]);
            } catch (Throwable $relErr) {
                // Non-fatal
            }
        }
    }
}

/**
 * [BC174 / WR-BOOK-016] Cho phép Quản trị viên Tổng đưa thủ công bản ghi lỗi (failed_permanent / failed / retrying / skipped)
 * trở lại hàng đợi 'queued' để thử gửi ngay, giữ nguyên lịch sử So_Lan_Thu và ghi nhật ký bảo mật SECURITY_AUDIT_LOG (0 PII).
 */
function boRetryFailedEmail(PDO $db, int $emailLogId, int $actorId, string $actorRole = 'admin'): array
{
    if ($emailLogId <= 0) {
        return ['ok' => false, 'http_status' => 400, 'reason' => 'invalid_id', 'error' => 'Mã bản ghi EMAIL_LOG không hợp lệ.'];
    }

    $roleNorm = strtolower(trim($actorRole));
    if (!in_array($roleNorm, ['admin', 'super_admin'], true)) {
        return [
            'ok'          => false,
            'http_status' => 403,
            'reason'      => 'forbidden',
            'error'       => 'Chỉ Quản trị viên Tổng (admin/super_admin) mới được phép thử gửi lại email.',
        ];
    }

    try {
        $st = $db->prepare("
            SELECT Ma_Email_Log, Ma_Dat_Phong, Loai_Email, Trang_Thai,
                   So_Lan_Thu, So_Lan_Thu_Toi_Da,
                   (Payload_Json IS NOT NULL AND Payload_Json <> '') AS has_payload
            FROM   EMAIL_LOG
            WHERE  Ma_Email_Log = :id
            LIMIT  1
        ");
        $st->execute([':id' => $emailLogId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'http_status' => 404, 'reason' => 'not_found', 'error' => "Không tìm thấy bản ghi EMAIL_LOG #{$emailLogId}."];
        }

        $prevStatus = (string)($row['Trang_Thai'] ?? '');
        if (!in_array($prevStatus, ['failed_permanent', 'failed', 'retrying', 'skipped'], true)) {
            return [
                'ok'          => false,
                'http_status' => 409,
                'reason'      => 'invalid_status',
                'error'       => "Bản ghi #{$emailLogId} đang ở trạng thái '{$prevStatus}', không thuộc diện gửi lại thủ công.",
            ];
        }

        $hasPayload = ((int)($row['has_payload'] ?? 0) === 1);
        $hasBooking = !empty($row['Ma_Dat_Phong']) && (int)$row['Ma_Dat_Phong'] > 0;
        if (!$hasPayload && !$hasBooking) {
            return [
                'ok'          => false,
                'http_status' => 422,
                'reason'      => 'no_retryable_payload',
                'error'       => "Bản ghi #{$emailLogId} không lưu payload (do chính sách bảo mật token) và không gắn đơn đặt phòng nên không thể tự động gửi lại.",
            ];
        }

        $curAttempts = (int)($row['So_Lan_Thu'] ?? 0);
        $curMax      = max(1, (int)($row['So_Lan_Thu_Toi_Da'] ?? BO_EMAIL_QUEUE_DEFAULT_MAX_ATTEMPTS));
        $newMax      = min(20, max($curMax, $curAttempts + 3));

        $stUpd = $db->prepare("
            UPDATE EMAIL_LOG
            SET Trang_Thai = 'queued',
                So_Lan_Thu_Toi_Da = :new_max,
                Thoi_Diem_Thu_Lai_Tiep = NOW(),
                Locked_By = NULL,
                Locked_At = NULL,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Email_Log = :id
              AND Trang_Thai IN ('failed_permanent', 'failed', 'retrying', 'skipped')
        ");
        $stUpd->execute([
            ':new_max' => $newMax,
            ':id'      => $emailLogId,
        ]);

        if ($stUpd->rowCount() !== 1) {
            return [
                'ok'          => false,
                'http_status' => 409,
                'reason'      => 'concurrent_state_change',
                'error'       => "Trạng thái bản ghi #{$emailLogId} vừa thay đổi đồng thời; vui lòng tải lại trang.",
            ];
        }

        // Ghi nhật ký bảo mật (tuyệt đối 0 PII người nhận)
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                $db,
                'email_queue_manual_retry',
                'info',
                $actorId > 0 ? $actorId : null,
                $roleNorm,
                sprintf(
                    'Đưa EMAIL_LOG #%d (loai=%s, prev_status=%s, attempts=%d->max=%d) trở lại hàng đợi queued.',
                    $emailLogId,
                    (string)($row['Loai_Email'] ?? 'unknown'),
                    $prevStatus,
                    $curAttempts,
                    $newMax
                )
            );
        }

        return [
            'ok'               => true,
            'http_status'      => 200,
            'email_log_id'     => $emailLogId,
            'loai_email'       => (string)($row['Loai_Email'] ?? ''),
            'previous_status'  => $prevStatus,
            'new_status'       => 'queued',
            'so_lan_thu'       => $curAttempts,
            'new_max_attempts' => $newMax,
            'message'          => "Đã đưa email #{$emailLogId} trở lại hàng đợi gửi (hạn mức thử tối đa: {$newMax}).",
        ];
    } catch (Throwable $e) {
        error_log('[BookingOne][EmailQueue] boRetryFailedEmail error: ' . $e->getMessage());
        return [
            'ok'          => false,
            'http_status' => 500,
            'reason'      => 'db_error',
            'error'       => 'Lỗi hệ thống khi đưa email trở lại hàng đợi.',
        ];
    }
}

/**
 * Alias tương thích bản thiết kế BC174_EMAIL_AND_RESCHEDULE_BLUEPRINT.json.
 */
function boRequeueEmailLogItem(PDO $db, int $emailLogId, int $actorId, string $actorRole = 'admin'): array
{
    return boRetryFailedEmail($db, $emailLogId, $actorId, $actorRole);
}
