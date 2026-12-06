<?php
/**
 * includes/mail-functions.php
 * Gửi email xác nhận đặt phòng & xác nhận thanh toán qua SMTP cho BookingOne.
 *
 * Nguyên tắc:
 * - Đọc SMTP_HOST, SMTP_PORT, SMTP_ENCRYPTION, SMTP_USERNAME, SMTP_PASSWORD, SMTP_FROM_EMAIL từ .env / môi trường.
 * - Không hardcode mật khẩu SMTP; không lưu mật khẩu vào CSDL hay log.
 * - Gửi sau khi transaction đặt phòng đã commit; lỗi SMTP không làm rollback đơn.
 * - Phân biệt rõ "Đã ghi nhận đặt phòng" với "Đã thanh toán thành công".
 * - Chống gửi trùng bằng bảng EMAIL_LOG (UNIQUE KEY Khoa_Chong_Trung).
 */

require_once __DIR__ . '/payment-functions.php';
require_once __DIR__ . '/service-functions.php';
if (is_file(__DIR__ . '/email-queue-functions.php')) {
    require_once __DIR__ . '/email-queue-functions.php';
}

/**
 * Nạp biến môi trường SMTP từ outside-webroot env-loader (config/env-loader.php) nếu tồn tại,
 * và dự phòng an toàn về các tệp cấu hình ngoài webroot / .env cũ mà không ghi đè biến đã có.
 */
function loadSmtpEnvFiles(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    // 1. Ưu tiên nạp qua shared outside-webroot env-loader của BookingOne (BC173 GATE 30/37)
    $envLoaderPath = dirname(__DIR__) . '/config/env-loader.php';
    if (is_file($envLoaderPath) && is_readable($envLoaderPath)) {
        try {
            require_once $envLoaderPath;
            if (function_exists('boLoadOutsideWebrootEnv')) {
                boLoadOutsideWebrootEnv();
            }
        } catch (Throwable $e) {
            error_log('[BookingOne][Mail] env-loader note: ' . $e->getMessage());
        }
    }

    // 2. Dự phòng an toàn cho trường hợp chạy độc lập chưa có env-loader hoặc biến SMTP chưa được nạp
    $hasSmtpHost = (getenv('SMTP_HOST') !== false && trim((string)getenv('SMTP_HOST')) !== '')
        || (isset($_ENV['SMTP_HOST']) && trim((string)$_ENV['SMTP_HOST']) !== '');
    if ($hasSmtpHost) {
        return;
    }

    $projectRoot = dirname(__DIR__, 2);
    $candidates = [
        $projectRoot . '/config_secrets/app_secrets.local.env',
        $projectRoot . '/storage_secure_config/app_secrets.local.env',
        dirname(__DIR__) . '/.env',
        $projectRoot . '/.env',
    ];
    foreach ($candidates as $envPath) {
        if (!is_file($envPath) || !is_readable($envPath)) {
            continue;
        }
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $line = trim(ltrim((string)$line, "\xEF\xBB\xBF"));
            if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k !== '' && getenv($k) === false && !isset($_ENV[$k])) {
                $_ENV[$k] = $v;
                @putenv($k . '=' . $v);
            }
        }
    }
}

/**
 * Đọc biến môi trường SMTP an toàn (hỗ trợ boEnv() nếu có, fallback $_ENV / getenv).
 */
function boReadMailEnv(string $key, string $default = ''): string
{
    loadSmtpEnvFiles();
    if (function_exists('boEnv')) {
        return boEnv($key, $default);
    }
    $val = getenv($key);
    if ($val !== false && trim((string)$val) !== '') {
        return trim((string)$val);
    }
    if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
        return trim((string)$_ENV[$key]);
    }
    return $default;
}

/**
 * Lấy cấu hình SMTP từ biến môi trường / config/env-loader.php / .env.
 */
function getSmtpConfig(): array
{
    loadSmtpEnvFiles();

    $host       = trim(boReadMailEnv('SMTP_HOST', ''));
    $port       = (int)boReadMailEnv('SMTP_PORT', '587');
    $encryption = strtolower(trim(boReadMailEnv('SMTP_ENCRYPTION', '')));
    $username   = trim(boReadMailEnv('SMTP_USERNAME', ''));
    $password   = (string)(getenv('SMTP_PASSWORD') !== false ? getenv('SMTP_PASSWORD') : ($_ENV['SMTP_PASSWORD'] ?? ''));
    if ($password === '' && function_exists('boEnv')) {
        $password = boEnv('SMTP_PASSWORD', '');
    }
    $fromEmail  = trim(boReadMailEnv('SMTP_FROM_EMAIL', $username));
    $fromName   = trim(boReadMailEnv('SMTP_FROM_NAME', 'BookingOne'));
    $timeout    = max(2, min(20, (int)boReadMailEnv('SMTP_TIMEOUT', '8')));

    if ($encryption === '') {
        if ($port === 465) {
            $encryption = 'ssl';
        } elseif ($port === 587) {
            $encryption = 'tls';
        } else {
            $encryption = 'none';
        }
    }

    return [
        'host'       => $host,
        'port'       => $port,
        'encryption' => $encryption,
        'username'   => $username,
        'password'   => $password,
        'from_email' => $fromEmail,
        'from_name'  => $fromName !== '' ? $fromName : 'BookingOne',
        'timeout'    => $timeout,
    ];
}

function isSmtpConfigured(?array $config = null): bool
{
    $cfg = $config ?? getSmtpConfig();
    return $cfg['host'] !== ''
        && $cfg['port'] > 0
        && filter_var($cfg['from_email'], FILTER_VALIDATE_EMAIL) !== false;
}

if (!function_exists('boGetSafeEmailBaseUrl')) {
    /**
     * [BC172] Lấy BASE_URL an toàn cho liên kết CTA trong email (ưu tiên BOOKINGONE_BASE_URL cấu hình máy chủ).
     */
    function boGetSafeEmailBaseUrl(): string
    {
        loadSmtpEnvFiles();
        $envBase = trim((string)(getenv('BOOKINGONE_BASE_URL') ?: ($_ENV['BOOKINGONE_BASE_URL'] ?? '')));
        $candidate = $envBase !== ''
            ? $envBase
            : (defined('BASE_URL') ? (string)BASE_URL : 'http://localhost/BookingOne/');
        $candidate = preg_replace('/[\r\n\s]+/', '', $candidate) ?? '';
        if (!preg_match('#^https?://[A-Za-z0-9.\-:]+(/.*)?$#i', $candidate)) {
            $candidate = 'http://localhost/BookingOne/';
        }
        return rtrim($candidate, '/') . '/';
    }
}

function encodeMimeHeaderUtf8(string $text): string
{
    $clean = str_replace(["\r", "\n"], ' ', trim($text));
    return '=?UTF-8?B?' . base64_encode($clean) . '?=';
}

function smtpReadResponse($fp): array
{
    $lines = [];
    $code  = 0;
    while (!feof($fp)) {
        $line = fgets($fp, 1024);
        if ($line === false) {
            break;
        }
        $lines[] = rtrim($line, "\r\n");
        if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
            $code = (int)$m[1];
            if ($m[2] === ' ') {
                break;
            }
        } else {
            break;
        }
    }
    return ['code' => $code, 'text' => implode(' | ', $lines)];
}

function smtpExpect($fp, string $command, array $expectedCodes): array
{
    if ($command !== '') {
        $written = @fwrite($fp, $command . "\r\n");
        if ($written === false) {
            return ['ok' => false, 'reason' => 'socket_write_failed', 'smtp_code' => 0, 'error' => 'Lỗi ghi dữ liệu lên kết nối SMTP.'];
        }
    }
    $resp = smtpReadResponse($fp);
    if (!in_array($resp['code'], $expectedCodes, true)) {
        return [
            'ok'        => false,
            'reason'    => ($resp['code'] === 0 || ($resp['code'] >= 400 && $resp['code'] < 500)) ? 'transient_smtp_error' : 'smtp_rejected',
            'smtp_code' => (int)$resp['code'],
            'error'     => sprintf('SMTP error (%d): %s', $resp['code'], $resp['text']),
        ];
    }
    return ['ok' => true, 'resp' => $resp];
}

/**
 * Thực hiện một lần kết nối & gửi MIME UTF-8 qua SMTP.
 */
function smtpSendRawEmailAttempt(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody, array $cfg): array
{
    $scheme = ($cfg['encryption'] === 'ssl') ? 'ssl://' : 'tcp://';
    $errno  = 0;
    $errstr = '';
    $fp = @stream_socket_client(
        $scheme . $cfg['host'] . ':' . $cfg['port'],
        $errno,
        $errstr,
        $cfg['timeout'],
        STREAM_CLIENT_CONNECT
    );
    if (!$fp) {
        return ['ok' => false, 'reason' => 'connect_failed', 'transient' => true, 'error' => 'Không thể kết nối SMTP server: ' . ($errstr !== '' ? $errstr : ('errno ' . $errno))];
    }

    stream_set_timeout($fp, $cfg['timeout']);

    try {
        $r = smtpExpect($fp, '', [220]);
        if (!$r['ok']) { fclose($fp); return $r; }

        $heloHost = gethostname() ?: 'localhost';
        $r = smtpExpect($fp, 'EHLO ' . $heloHost, [250]);
        if (!$r['ok']) { fclose($fp); return $r; }

        if ($cfg['encryption'] === 'tls') {
            $r = smtpExpect($fp, 'STARTTLS', [220]);
            if (!$r['ok']) { fclose($fp); return $r; }

            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            if (!@stream_socket_enable_crypto($fp, true, $cryptoMethod)) {
                fclose($fp);
                return ['ok' => false, 'reason' => 'tls_failed', 'transient' => true, 'error' => 'Không thể thiết lập kết nối STARTTLS với SMTP server.'];
            }
            $r = smtpExpect($fp, 'EHLO ' . $heloHost, [250]);
            if (!$r['ok']) { fclose($fp); return $r; }
        }

        if ($cfg['username'] !== '') {
            $r = smtpExpect($fp, 'AUTH LOGIN', [334]);
            if (!$r['ok']) { fclose($fp); return $r; }
            $r = smtpExpect($fp, base64_encode($cfg['username']), [334]);
            if (!$r['ok']) { fclose($fp); return $r; }
            $r = smtpExpect($fp, base64_encode($cfg['password']), [235]);
            if (!$r['ok']) {
                fclose($fp);
                return ['ok' => false, 'reason' => 'auth_failed', 'transient' => false, 'error' => 'Xác thực SMTP thất bại (kiểm tra SMTP_USERNAME / SMTP_PASSWORD).'];
            }
        }

        $r = smtpExpect($fp, 'MAIL FROM:<' . $cfg['from_email'] . '>', [250]);
        if (!$r['ok']) { fclose($fp); return $r; }

        $r = smtpExpect($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
        if (!$r['ok']) { fclose($fp); return $r; }

        $r = smtpExpect($fp, 'DATA', [354]);
        if (!$r['ok']) { fclose($fp); return $r; }

        $boundary = 'b1_' . bin2hex(random_bytes(12));
        $safeToName = str_replace(["\r", "\n"], ' ', trim($toName));
        $msgId = '<' . bin2hex(random_bytes(12)) . '@' . preg_replace('/[^a-zA-Z0-9.-]/', '', $heloHost) . '>';

        $headers = [
            'Date: ' . date('r'),
            'Message-ID: ' . $msgId,
            'From: ' . encodeMimeHeaderUtf8($cfg['from_name']) . ' <' . $cfg['from_email'] . '>',
            'To: ' . ($safeToName !== '' ? encodeMimeHeaderUtf8($safeToName) . ' <' . $toEmail . '>' : '<' . $toEmail . '>'),
            'Subject: ' . encodeMimeHeaderUtf8($subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $bodyLines = [
            implode("\r\n", $headers),
            '',
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($textBody), 76, "\r\n")),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n")),
            '--' . $boundary . '--',
            '',
        ];

        $rawMessage = implode("\r\n", $bodyLines);
        $rawMessage = str_replace("\r\n.", "\r\n..", $rawMessage);
        if (@fwrite($fp, $rawMessage . "\r\n.\r\n") === false) {
            fclose($fp);
            return ['ok' => false, 'reason' => 'socket_write_failed', 'transient' => true, 'error' => 'Mất kết nối socket khi gửi nội dung email SMTP.'];
        }

        $r = smtpExpect($fp, '', [250]);
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);

        return $r['ok'] ? ['ok' => true] : $r;
    } catch (Throwable $e) {
        if (is_resource($fp)) {
            fclose($fp);
        }
        return ['ok' => false, 'reason' => 'smtp_exception', 'transient' => true, 'error' => substr($e->getMessage(), 0, 400)];
    }
}

/**
 * Gửi email MIME UTF-8 qua giao thức SMTP (hỗ trợ TLS/STARTTLS, SSL, hoặc plain local test SMTP).
 * [BC172] Tự động thử lại tối đa 1 lần khi gặp lỗi kết nối socket / 4xx tạm thời (mặc định $maxAttempts = 2).
 * [BC174] Hỗ trợ $maxAttempts = 1 cho Async Queue Worker để lịch backoff hàm mũ được kiểm soát bởi hàng đợi.
 */
function smtpSendRawEmail(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody, ?array $config = null, int $maxAttempts = 2): array
{
    $cfg = $config ?? getSmtpConfig();
    $toEmail = trim($toEmail);

    if (preg_match('/[\r\n]/', $toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_recipient', 'permanent' => true, 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }
    if (!isSmtpConfigured($cfg)) {
        return ['ok' => false, 'reason' => 'not_configured', 'transient' => true, 'error' => 'SMTP chưa được cấu hình đầy đủ trong .env.'];
    }

    $maxAttempts = max(1, min(3, $maxAttempts));
    $lastRes = ['ok' => false, 'reason' => 'smtp_error', 'error' => 'Lỗi gửi email SMTP.'];
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $res = smtpSendRawEmailAttempt($toEmail, $toName, $subject, $htmlBody, $textBody, $cfg);
        if (!empty($res['ok'])) {
            return $res;
        }
        $lastRes = $res;
        $reason = (string)($res['reason'] ?? '');
        $smtpCode = (int)($res['smtp_code'] ?? 0);
        $isTransient = !empty($res['transient'])
            || in_array($reason, ['connect_failed', 'tls_failed', 'socket_write_failed', 'transient_smtp_error', 'smtp_exception'], true)
            || ($smtpCode >= 400 && $smtpCode < 500);
        if (!$isTransient || $attempt >= $maxAttempts) {
            break;
        }
        usleep(250000);
    }
    return $lastRes;
}

/**
 * [BC173 / WR-BOOK-016] Truy vấn & định dạng TOÀN BỘ các loại phòng trong đơn (1 hoặc N dòng DATPHONG_PHONG, không LIMIT 1).
 */
function boFetchBookingRoomLinesForEmail(PDO $db, int $bookingId, int $soDem, callable $fmtMoney): array
{
    $stmtP = $db->prepare("
        SELECT dpp.*, lp.Ten_Loai_Phong
        FROM   DATPHONG_PHONG dpp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
        WHERE  dpp.Ma_Dat_Phong = :id
        ORDER  BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
    ");
    $stmtP->execute([':id' => $bookingId]);
    $rows = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $totalRooms    = 0;
    $linesSubtotal = 0.0;
    $summaryParts  = [];
    $rowsHtml      = '';
    $textLines     = [];

    if (empty($rows)) {
        return [
            'lines'          => [],
            'total_rooms'    => 1,
            'distinct_types' => 0,
            'lines_subtotal' => 0.0,
            'summary_text'   => 'Phòng khách sạn × 1 phòng',
            'rows_html'      => '<tr><td colspan="2" style="padding:8px 10px;font-size:13px;color:#64748b;">Phòng khách sạn × 1 phòng</td></tr>',
            'text_lines'     => ['- Phòng khách sạn x 1 phòng'],
        ];
    }

    foreach ($rows as $row) {
        $name      = trim((string)($row['Ten_Loai_Phong'] ?? 'Phòng khách sạn'));
        $qty       = max(1, (int)($row['So_Luong_Phong'] ?? ($row['So_Phong'] ?? 1)));
        $adults    = isset($row['So_Nguoi_Lon']) ? max(0, (int)$row['So_Nguoi_Lon']) : 0;
        $children  = isset($row['So_Tre_Em']) ? max(0, (int)$row['So_Tre_Em']) : 0;
        $perNight  = round(max(0.0, (float)($row['Gia_Moi_Dem'] ?? 0)), 2);
        $lineTotal = round(max(0.0, (float)($row['Thanh_Tien'] ?? ($perNight * $qty * max(1, $soDem)))), 2);

        $totalRooms    += $qty;
        $linesSubtotal  = round($linesSubtotal + $lineTotal, 2);
        $summaryParts[] = "{$name} × {$qty}";

        $guestParts = [];
        if ($adults > 0) {
            $guestParts[] = "{$adults} người lớn";
        }
        if ($children > 0) {
            $guestParts[] = "{$children} trẻ em";
        }
        $guestTxt = !empty($guestParts) ? (' · ' . implode(', ', $guestParts)) : '';
        $subMeta  = "{$qty} phòng × {$soDem} đêm" . ($perNight > 0 ? (' (' . $fmtMoney($perNight) . '/đêm)') : '') . $guestTxt;

        $rowsHtml .= '<tr>'
            . '<td style="padding:8px 10px;border-bottom:1px solid #e2e8f0;font-size:13px;color:#0f172a;">'
            . '<strong>' . $esc($name) . '</strong>'
            . '<div style="font-size:12px;color:#64748b;margin-top:2px;">' . $esc($subMeta) . '</div>'
            . '</td>'
            . '<td style="padding:8px 10px;border-bottom:1px solid #e2e8f0;font-size:13px;color:#0f172a;text-align:right;font-weight:700;white-space:nowrap;">'
            . $esc($fmtMoney($lineTotal))
            . '</td></tr>';

        $textLines[] = "- {$name} x {$qty} phòng ({$soDem} đêm"
            . ($perNight > 0 ? (', ' . $fmtMoney($perNight) . '/đêm') : '')
            . $guestTxt . '): ' . $fmtMoney($lineTotal);
    }

    $distinctTypes = count($rows);
    $summaryText = ($distinctTypes === 1)
        ? ($summaryParts[0] . ' phòng')
        : (implode(', ', $summaryParts) . " (Tổng {$totalRooms} phòng / {$distinctTypes} loại phòng)");

    return [
        'lines'          => $rows,
        'total_rooms'    => $totalRooms,
        'distinct_types' => $distinctTypes,
        'lines_subtotal' => $linesSubtotal,
        'summary_text'   => $summaryText,
        'rows_html'      => $rowsHtml,
        'text_lines'     => $textLines,
    ];
}

/**
 * [BC173 / WR-BOOK-016 & VNP-BC173-08] Tính nhãn chính sách đặt cọc động theo DATPHONG thực tế (KHÔNG hardcode 30%).
 */
function boBuildEmailDepositPolicyMeta(array $dp, array $payInfo, callable $fmtMoney): array
{
    $mode       = strtolower(trim((string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? ($payInfo['chinh_sach_coc'] ?? ''))));
    $rawPct     = $dp['Ty_Le_Coc_Ap_Dung'] ?? ($payInfo['ty_le_coc'] ?? null);
    $pctVal     = ($rawPct !== null && $rawPct !== '') ? round((float)$rawPct, 2) : null;
    $pctStr     = ($pctVal !== null && $pctVal > 0) ? rtrim(rtrim(number_format($pctVal, 2, '.', ''), '0'), '.') : '';
    $tongDon    = round(max(0.0, (float)($payInfo['tong_phai_thanh_toan'] ?? ($dp['Tong_Tien'] ?? 0))), 2);
    $canCoc     = (isset($dp['So_Tien_Can_Coc']) && $dp['So_Tien_Can_Coc'] !== null)
        ? round(max(0.0, (float)$dp['So_Tien_Can_Coc']), 2)
        : round(max(0.0, (float)($payInfo['so_tien_can_coc'] ?? 0)), 2);

    if ($mode === 'deposit_percent' && $pctStr !== '') {
        $short  = "Đặt cọc {$pctStr}%";
        $detail = $canCoc > 0 ? "{$short} (" . $fmtMoney($canCoc) . ")" : $short;
        return ['short' => $short, 'detail' => $detail, 'rate_pct' => $pctVal, 'amount' => $canCoc];
    }
    if ($mode === 'prepay_100') {
        $short  = 'Thanh toán trước 100%';
        $detail = $tongDon > 0 ? "{$short} (" . $fmtMoney($tongDon) . ")" : $short;
        return ['short' => $short, 'detail' => $detail, 'rate_pct' => 100.0, 'amount' => $tongDon];
    }
    if ($mode === 'deposit_fixed') {
        $short  = 'Đặt cọc cố định';
        $detail = $canCoc > 0 ? "{$short} (" . $fmtMoney($canCoc) . ")" : $short;
        return ['short' => $short, 'detail' => $detail, 'rate_pct' => null, 'amount' => $canCoc];
    }
    if (in_array($mode, ['pay_at_hotel', 'no_deposit', 'pay_after_confirm'], true)) {
        return [
            'short'    => 'Thanh toán tại khách sạn',
            'detail'   => 'Thanh toán tại khách sạn (Không yêu cầu đặt cọc trước)',
            'rate_pct' => 0.0,
            'amount'   => 0.0,
        ];
    }
    if ($pctStr !== '') {
        $short  = "Đặt cọc {$pctStr}%";
        $detail = $canCoc > 0 ? "{$short} (" . $fmtMoney($canCoc) . ")" : $short;
        return ['short' => $short, 'detail' => $detail, 'rate_pct' => $pctVal, 'amount' => $canCoc];
    }
    if ($canCoc > 0.01) {
        return [
            'short'    => 'Đặt cọc theo chính sách đơn',
            'detail'   => 'Đặt cọc theo chính sách đơn (' . $fmtMoney($canCoc) . ')',
            'rate_pct' => null,
            'amount'   => $canCoc,
        ];
    }
    return [
        'short'    => 'Đặt cọc theo chính sách đơn',
        'detail'   => 'Theo chính sách thanh toán của đơn đặt phòng',
        'rate_pct' => null,
        'amount'   => 0.0,
    ];
}

/**
 * Tạo nội dung HTML (tương thích Gmail/Mobile) & Text cho email xác nhận đặt phòng / thanh toán / đổi ngày.
 * [BC173 / WR-BOOK-016] Hỗ trợ đầy đủ đơn đặt 1 hoặc N loại phòng (DATPHONG_PHONG), dịch vụ, thuế và tỷ lệ cọc động.
 * [BC174] Bổ sung template Mode B đổi ngày (reschedule_requested/approved/rejected/expired) với $extraContext.
 */
function buildBookingEmailContent(PDO $db, int $bookingId, string $emailType = 'booking_created', array $extraContext = []): ?array
{
    $stmt = $db->prepare("
        SELECT dp.*,
               k.Ten_Khach_San, k.Dia_Chi,
               tt.Ten_Tinh_Thanh
        FROM   DATPHONG dp
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = dp.Ma_Khach_San
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE  dp.Ma_Dat_Phong = :id
        LIMIT  1
    ");
    $stmt->execute([':id' => $bookingId]);
    $dp = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$dp) {
        return null;
    }

    $soDem    = max(1, (int)$dp['So_Dem']);
    $fmtMoney = static fn(float $v): string => number_format($v, 0, ',', '.') . ' ₫';

    // [BC173 / WR-BOOK-016] Lấy TOÀN BỘ dòng phòng của đơn (loại bỏ LIMIT 1)
    $roomBundle = boFetchBookingRoomLinesForEmail($db, $bookingId, $soDem, $fmtMoney);
    $dichVuList = getBookingServicesByBookingId($db, $bookingId);

    $stmtTT = $db->prepare("SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC LIMIT 1");
    $stmtTT->execute([':id' => $bookingId]);
    $thanhToan         = $stmtTT->fetch(PDO::FETCH_ASSOC) ?: null;
    $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
    $refundSummary     = getRefundObligationSummary($db, $bookingId);
    $completedRefunded = $refundSummary['total_refunded'];
    $payInfo           = calculateBookingPaymentBreakdown($dp, $thanhToan, $confirmedPaid, $completedRefunded, $refundSummary);

    $maDon     = (string)$dp['Ma_Don_Dat_Phong'];
    $tenKhach  = (string)$dp['Ten_Nguoi_Lien_He'];
    $emailNhan = trim((string)($dp['Email_Lien_He'] ?? ''));
    $tenKS     = (string)$dp['Ten_Khach_San'];
    $diaChiKS  = trim((string)$dp['Dia_Chi'] . ', ' . (string)$dp['Ten_Tinh_Thanh'], ', ');
    $checkin   = date('d/m/Y', strtotime((string)$dp['Ngay_Nhan_Phong']));
    $checkout  = date('d/m/Y', strtotime((string)$dp['Ngay_Tra_Phong']));
    $dpEnv     = strtolower(trim((string)($dp['Moi_Truong_Du_Lieu'] ?? '')));

    $fmtCtxDate = static function ($raw): string {
        $s = trim((string)$raw);
        if ($s === '') {
            return '';
        }
        $ts = strtotime($s);
        return $ts !== false ? date('d/m/Y', $ts) : $s;
    };
    $fmtCtxDateTime = static function ($raw): string {
        $s = trim((string)$raw);
        if ($s === '') {
            return '';
        }
        $ts = strtotime($s);
        return $ts !== false ? date('d/m/Y H:i', $ts) : $s;
    };

    $templateType = match ($emailType) {
        'booking_confirm'    => 'booking_created',
        'payment_confirm', 'invoice' => 'payment_full',
        'hotel_confirm'      => 'hotel_confirmed',
        'cancel'             => 'booking_cancelled',
        'reschedule_request' => 'reschedule_requested',
        'extension'          => 'booking_extended',
        default              => $emailType,
    };

    // [BC173 / VNP-BC173-08] Chính sách & tỷ lệ đặt cọc động theo đơn (không hardcode 30%)
    $depMeta       = boBuildEmailDepositPolicyMeta($dp, $payInfo, $fmtMoney);
    $depLabelShort = (string)$depMeta['short'];
    $depLabelLower = mb_strtolower(mb_substr($depLabelShort, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($depLabelShort, 1, null, 'UTF-8');

    if ($templateType === 'payment_full') {
        $subject  = "[BookingOne] Đã thanh toán thành công đơn {$maDon}";
        $headline = 'Đã thanh toán thành công!';
        $leadText = 'Khoản thanh toán cho đơn đặt phòng của bạn đã được xác nhận đầy đủ trên hệ thống.';
        $badgeBg  = '#dcfce7';
        $badgeFg  = '#166534';
    } elseif ($templateType === 'payment_deposit') {
        $subject  = "[BookingOne] Đã xác nhận {$depLabelLower} đơn {$maDon}";
        $headline = "Đã xác nhận {$depLabelLower}!";
        $leadText = "Khoản {$depLabelLower} của bạn đã được xác nhận. Phần còn lại sẽ thanh toán theo hướng dẫn của đơn đặt phòng.";
        $badgeBg  = '#ffedd5';
        $badgeFg  = '#9a3412';
    } elseif ($templateType === 'hotel_confirmed') {
        $maXacNhanKS = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
        $subject  = "[BookingOne] Khách sạn đã xác nhận đơn {$maDon}";
        $headline = 'Khách sạn đã xác nhận đặt phòng!';
        $leadText = 'Đơn đặt phòng của bạn đã được khách sạn xác nhận giữ phòng thành công' . ($maXacNhanKS !== '' ? " (Mã xác nhận khách sạn: {$maXacNhanKS})" : '') . '.';
        $badgeBg  = '#dcfce7';
        $badgeFg  = '#166534';
    } elseif ($templateType === 'hotel_rejected') {
        $lyDoTuChoi = trim((string)($dp['Ghi_Chu_Xac_Nhan_Khach_San'] ?? ''));
        $subject  = "[BookingOne] Đơn đặt phòng {$maDon} đã bị từ chối";
        $headline = 'Đơn đặt phòng đã bị từ chối';
        $leadText = 'Rất tiếc, khách sạn không thể đáp ứng đơn đặt phòng này' . ($lyDoTuChoi !== '' ? " ({$lyDoTuChoi})" : '') . '. Nếu bạn đã thanh toán tiền cọc, khoản tiền được bảo toàn và chuyển sang quy trình xử lý hoàn tiền.';
        $badgeBg  = '#fee2e2';
        $badgeFg  = '#991b1b';
    } elseif ($templateType === 'booking_cancelled') {
        $subject  = "[BookingOne] Xác nhận hủy đơn đặt phòng {$maDon}";
        $headline = 'Đơn đặt phòng đã được hủy';
        $leadText = 'Đơn đặt phòng của bạn đã được cập nhật sang trạng thái Đã hủy trên hệ thống.';
        $badgeBg  = '#fee2e2';
        $badgeFg  = '#991b1b';
    } elseif ($templateType === 'reschedule_requested') {
        $newCiStr = $fmtCtxDate($extraContext['new_checkin'] ?? '');
        $newCoStr = $fmtCtxDate($extraContext['new_checkout'] ?? '');
        $hanStr   = $fmtCtxDateTime($extraContext['han_xu_ly'] ?? '');
        $diffVal  = isset($extraContext['price_diff']) ? (float)$extraContext['price_diff'] : null;
        $rangeTxt = ($newCiStr !== '' && $newCoStr !== '') ? " sang lịch mới {$newCiStr} → {$newCoStr}" : '';
        $diffTxt  = ($diffVal !== null && abs($diffVal) >= 1.0)
            ? (' (chênh lệch dự kiến ' . ($diffVal > 0 ? '+' : '-') . $fmtMoney(abs($diffVal)) . ')')
            : '';
        $slaTxt   = $hanStr !== '' ? " Hạn khách sạn phản hồi: {$hanStr}." : '';
        $subject  = "[BookingOne] Đã tiếp nhận yêu cầu đổi ngày đơn {$maDon}";
        $headline = 'Yêu cầu đổi ngày đang chờ khách sạn xét duyệt';
        $leadText = "Hệ thống đã tiếp nhận yêu cầu đổi ngày lưu trú{$rangeTxt}{$diffTxt}. Lịch lưu trú hiện tại ({$checkin} → {$checkout}) vẫn được giữ nguyên cho tới khi khách sạn xác nhận.{$slaTxt}";
        $badgeBg  = '#fef3c7';
        $badgeFg  = '#92400e';
    } elseif ($templateType === 'reschedule_approved') {
        $newCiStr = $fmtCtxDate($extraContext['new_checkin'] ?? '') ?: $checkin;
        $newCoStr = $fmtCtxDate($extraContext['new_checkout'] ?? '') ?: $checkout;
        $conThieu = isset($extraContext['con_thieu']) ? max(0.0, (float)$extraContext['con_thieu']) : max(0.0, (float)$payInfo['con_lai']);
        $diffVal  = isset($extraContext['price_diff']) ? (float)$extraContext['price_diff'] : 0.0;
        $payNote  = ($diffVal > 0.01 && $conThieu > 0.01)
            ? (' Số tiền chênh lệch cần thanh toán bổ sung: ' . $fmtMoney($conThieu) . '. Vui lòng mở chi tiết đơn để thanh toán phần chênh lệch.')
            : '';
        $subject  = "[BookingOne] Khách sạn đã duyệt đổi ngày đơn {$maDon}";
        $headline = 'Yêu cầu đổi ngày đã được duyệt!';
        $leadText = "Khách sạn đã phê duyệt yêu cầu đổi ngày lưu trú của bạn. Lịch lưu trú chính thức mới là {$newCiStr} → {$newCoStr} ({$soDem} đêm).{$payNote}";
        $badgeBg  = '#dcfce7';
        $badgeFg  = '#166534';
    } elseif ($templateType === 'reschedule_rejected') {
        $reasonTxt = trim((string)($extraContext['reason'] ?? ''));
        $subject   = "[BookingOne] Yêu cầu đổi ngày đơn {$maDon} không được chấp thuận";
        $headline  = 'Yêu cầu đổi ngày không được chấp thuận';
        $leadText  = 'Rất tiếc, khách sạn không thể phê duyệt yêu cầu đổi ngày của bạn' . ($reasonTxt !== '' ? " (Lý do: {$reasonTxt})" : '') . ". Lịch lưu trú ban đầu ({$checkin} → {$checkout}) vẫn được giữ nguyên.";
        $badgeBg   = '#fee2e2';
        $badgeFg   = '#991b1b';
    } elseif ($templateType === 'reschedule_expired') {
        $subject  = "[BookingOne] Yêu cầu đổi ngày đơn {$maDon} đã hết hạn xử lý";
        $headline = 'Yêu cầu đổi ngày đã hết hạn';
        $leadText = "Yêu cầu đổi ngày của bạn đã quá thời hạn xử lý mà chưa được xác nhận. Lịch lưu trú ban đầu ({$checkin} → {$checkout}) vẫn được bảo toàn; bạn có thể gửi lại yêu cầu mới nếu cần.";
        $badgeBg  = '#f1f5f9';
        $badgeFg  = '#475569';
    } elseif ($templateType === 'booking_rescheduled') {
        $subject  = "[BookingOne] Xác nhận đổi ngày lưu trú đơn {$maDon}";
        $headline = 'Đơn đặt phòng đã được đổi ngày!';
        $leadText = "Lịch lưu trú mới của đơn đặt phòng là {$checkin} → {$checkout} ({$soDem} đêm).";
        $badgeBg  = '#e0f2fe';
        $badgeFg  = '#0369a1';
    } elseif ($templateType === 'booking_extended') {
        $subject  = "[BookingOne] Xác nhận gia hạn lưu trú đơn {$maDon}";
        $headline = 'Đơn đặt phòng đã được gia hạn!';
        $leadText = "Ngày trả phòng mới của đơn đặt phòng là {$checkout} (tổng cộng {$soDem} đêm).";
        $badgeBg  = '#e0f2fe';
        $badgeFg  = '#0369a1';
    } elseif ($templateType === 'refund_updated') {
        $subject  = "[BookingOne] Cập nhật yêu cầu hoàn tiền đơn {$maDon}";
        $headline = 'Cập nhật xử lý hoàn tiền';
        $leadText = 'Yêu cầu hoàn tiền cho đơn đặt phòng của bạn vừa được cập nhật trạng thái mới. Vui lòng kiểm tra chi tiết đơn trên BookingOne.';
        $badgeBg  = '#e0f2fe';
        $badgeFg  = '#0369a1';
    } else {
        $subject  = "[BookingOne] Đã ghi nhận đặt phòng {$maDon} – {$payInfo['label']}";
        $headline = 'Đã ghi nhận đặt phòng!';
        $leadText = ($payInfo['status'] === 'cho_xac_nhan_coc')
            ? 'Đơn đặt phòng của bạn đã được ghi nhận ở trạng thái Chờ xác nhận cọc. Hệ thống chưa ghi nhận thanh toán thành công cho tới khi có xác nhận giao dịch hợp lệ.'
            : 'Đơn đặt phòng của bạn đã được ghi nhận trên hệ thống (Chưa thanh toán thành công).';
        $badgeBg  = '#e0f2fe';
        $badgeFg  = '#075985';
    }

    // Bảng dịch vụ đã chọn (bao gồm cả miễn phí và có phí)
    $svcRowsHtml = '';
    $svcTextLines = [];
    if (!empty($dichVuList)) {
        foreach ($dichVuList as $dv) {
            $dvName = (string)$dv['Ten_Dich_Vu'];
            $dvQty  = (int)$dv['So_Luong'];
            $dvUnit = (string)($dv['Don_Vi_Tinh'] ?? '');
            $dvAmt  = (float)$dv['Thanh_Tien'];
            $dvAmtLabel = ($dvAmt == 0.0) ? 'Miễn phí (0 ₫)' : $fmtMoney($dvAmt);
            $svcRowsHtml .= '<tr>'
                . '<td style="padding:8px 10px;border-bottom:1px solid #e2e8f0;font-size:13px;color:#334155;">'
                . htmlspecialchars($dvName, ENT_QUOTES, 'UTF-8') . ' × ' . $dvQty . ($dvUnit !== '' ? ' ' . htmlspecialchars($dvUnit, ENT_QUOTES, 'UTF-8') : '')
                . '</td>'
                . '<td style="padding:8px 10px;border-bottom:1px solid #e2e8f0;font-size:13px;color:#0f172a;text-align:right;font-weight:600;">'
                . htmlspecialchars($dvAmtLabel, ENT_QUOTES, 'UTF-8')
                . '</td></tr>';
            $svcTextLines[] = "- {$dvName} x {$dvQty}" . ($dvUnit !== '' ? " {$dvUnit}" : '') . ": {$dvAmtLabel}";
        }
    } else {
        $svcRowsHtml = '<tr><td colspan="2" style="padding:8px 10px;font-size:13px;color:#64748b;">Không có dịch vụ đi kèm</td></tr>';
        $svcTextLines[] = '- Không có dịch vụ đi kèm';
    }

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $tamTinh     = round((float)($dp['Tam_Tinh'] ?? 0), 2);
    if ($tamTinh <= 0 && $roomBundle['lines_subtotal'] > 0) {
        $tamTinh = $roomBundle['lines_subtotal'];
    }
    $tongDichVu  = 0.0;
    foreach ($dichVuList as $dvRow) {
        $tongDichVu += (float)($dvRow['Thanh_Tien'] ?? 0);
    }
    $tongDichVu    = round($tongDichVu, 2);
    $giamGia       = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);
    $tongDonHang   = round((float)$payInfo['tong_phai_thanh_toan'], 2);
    $reconciledTax = round($tongDonHang - ($tamTinh + $tongDichVu - $giamGia), 2);
    $storedTax     = isset($dp['Thue_Phi']) ? round((float)$dp['Thue_Phi'], 2) : 0.0;
    $thuePhi       = ($storedTax > 0.01 && abs($storedTax - $reconciledTax) <= 1.0) ? $storedTax : max(0.0, $reconciledTax);
    $maGdPay       = ($thanhToan && ($thanhToan['Trang_Thai'] ?? '') === 'thanh_cong') ? trim((string)($thanhToan['Ma_Giao_Dich'] ?? '')) : '';
    $bookingDetailUrl = boGetSafeEmailBaseUrl() . 'chi-tiet-don-dat-phong.php?id=' . $bookingId;

    $invoiceExtraHtml = '';
    $invoiceExtraText = [];
    if ($depMeta['detail'] !== '') {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Chính sách đặt cọc / thanh toán</td><td style="padding:10px 14px;font-size:13px;font-weight:600;color:#0369a1;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($depMeta['detail']) . '</td></tr>';
        $invoiceExtraText[] = 'Chính sách đặt cọc / thanh toán: ' . $depMeta['detail'];
    }
    if ($tamTinh > 0) {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Tạm tính tiền phòng (' . (int)$roomBundle['total_rooms'] . ' phòng)</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($tamTinh)) . '</td></tr>';
        $invoiceExtraText[] = 'Tạm tính tiền phòng (' . (int)$roomBundle['total_rooms'] . ' phòng): ' . $fmtMoney($tamTinh);
    }
    if ($tongDichVu > 0.01) {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Tiền dịch vụ đi kèm</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($tongDichVu)) . '</td></tr>';
        $invoiceExtraText[] = 'Tiền dịch vụ đi kèm: ' . $fmtMoney($tongDichVu);
    }
    if ($thuePhi > 0.01) {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Thuế VAT &amp; phí dịch vụ</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($thuePhi)) . '</td></tr>';
        $invoiceExtraText[] = 'Thuế VAT & phí dịch vụ: ' . $fmtMoney($thuePhi);
    }
    if ($giamGia > 0) {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#16a34a;border-bottom:1px solid #e2e8f0;">Giảm giá khuyến mãi / ưu đãi</td><td style="padding:10px 14px;font-size:13px;color:#16a34a;font-weight:600;text-align:right;border-bottom:1px solid #e2e8f0;">-' . $esc($fmtMoney($giamGia)) . '</td></tr>';
        $invoiceExtraText[] = 'Giảm giá: -' . $fmtMoney($giamGia);
    }
    if ($maGdPay !== '') {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Mã giao dịch thanh toán</td><td style="padding:10px 14px;font-size:13px;font-weight:600;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($maGdPay) . '</td></tr>';
        $invoiceExtraText[] = 'Mã giao dịch: ' . $maGdPay;
    }

    $htmlBody = '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>'
        . '<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#1e293b;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f1f5f9;padding:20px 10px;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background-color:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">'
        . '<tr><td style="background-color:#0194f3;padding:22px 24px;color:#ffffff;">'
        . '<div style="font-size:20px;font-weight:700;letter-spacing:0.2px;">BookingOne</div>'
        . '<div style="font-size:13px;opacity:0.92;margin-top:4px;">Xác nhận thông tin đặt phòng &amp; hóa đơn khách sạn</div>'
        . '</td></tr>'
        . '<tr><td style="padding:24px;">'
        . '<div style="display:inline-block;padding:6px 12px;border-radius:999px;background-color:' . $badgeBg . ';color:' . $badgeFg . ';font-size:12px;font-weight:700;margin-bottom:12px;">' . $esc($payInfo['label']) . '</div>'
        . '<h1 style="margin:0 0 8px;font-size:20px;color:#0f172a;">' . $esc($headline) . '</h1>'
        . '<p style="margin:0 0 18px;font-size:14px;line-height:1.55;color:#475569;">Xin chào <strong>' . $esc($tenKhach) . '</strong>, ' . $esc($leadText) . '</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:18px;">'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Mã đơn đặt phòng</td><td style="padding:10px 14px;font-size:14px;font-weight:700;color:#0194f3;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($maDon) . '</td></tr>'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Khách sạn</td><td style="padding:10px 14px;font-size:13px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($tenKS) . '<br><span style="font-weight:400;color:#64748b;font-size:12px;">' . $esc($diaChiKS) . '</span></td></tr>'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Phòng đã đặt</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($roomBundle['summary_text']) . '</td></tr>'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Nhận phòng – Trả phòng</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($checkin) . ' → ' . $esc($checkout) . ' (' . $soDem . ' đêm)</td></tr>'
        . '</table>'
        . '<div style="font-size:14px;font-weight:700;color:#0f172a;margin:0 0 8px;">Chi tiết các loại phòng đã đặt (' . (int)$roomBundle['total_rooms'] . ' phòng)</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e2e8f0;border-radius:8px;margin-bottom:18px;">'
        . $roomBundle['rows_html']
        . '</table>'
        . '<div style="font-size:14px;font-weight:700;color:#0f172a;margin:0 0 8px;">Dịch vụ đã chọn</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e2e8f0;border-radius:8px;margin-bottom:18px;">'
        . $svcRowsHtml
        . '</table>'
        . '<div style="font-size:14px;font-weight:700;color:#0f172a;margin:0 0 8px;">Chi tiết thanh toán &amp; Hóa đơn</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Trạng thái thanh toán</td><td style="padding:10px 14px;font-size:13px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($payInfo['label']) . '</td></tr>'
        . $invoiceExtraHtml
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Tổng tiền đơn hàng</td><td style="padding:10px 14px;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($payInfo['tong_phai_thanh_toan'])) . '</td></tr>'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Số tiền đã thanh toán</td><td style="padding:10px 14px;font-size:14px;font-weight:700;color:#16a34a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($payInfo['da_thanh_toan'])) . '</td></tr>'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#0f172a;font-weight:700;">Số tiền còn lại</td><td style="padding:10px 14px;font-size:15px;font-weight:700;color:#ea580c;text-align:right;">' . $esc($fmtMoney($payInfo['con_lai'])) . '</td></tr>'
        . '</table>'
        . '<div style="margin-top:20px;text-align:center;">'
        . '<a href="' . $esc($bookingDetailUrl) . '" style="display:inline-block;padding:11px 22px;background-color:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:700;">Xem chi tiết đơn đặt phòng</a>'
        . '</div>'
        . '</td></tr>'
        . '<tr><td style="background-color:#f8fafc;padding:14px 24px;font-size:12px;color:#64748b;text-align:center;border-top:1px solid #e2e8f0;">Email tự động từ hệ thống BookingOne. Vui lòng giữ mã đơn <strong>' . $esc($maDon) . '</strong> khi nhận phòng.</td></tr>'
        . '</table></td></tr></table></body></html>';

    $textBody = implode("\n", array_merge([
        "BookingOne - {$headline}",
        "Xin chào {$tenKhach},",
        $leadText,
        "",
        "Mã đơn: {$maDon}",
        "Khách sạn: {$tenKS} ({$diaChiKS})",
        "Phòng đã đặt: {$roomBundle['summary_text']}",
        "Thời gian: {$checkin} -> {$checkout} ({$soDem} đêm)",
        "",
        "Chi tiết loại phòng đã đặt:",
        implode("\n", $roomBundle['text_lines']),
        "",
        "Dịch vụ đã chọn:",
        implode("\n", $svcTextLines),
        "",
        "Trạng thái thanh toán: {$payInfo['label']}",
    ], $invoiceExtraText, [
        "Tổng tiền: " . $fmtMoney($payInfo['tong_phai_thanh_toan']),
        "Đã thanh toán: " . $fmtMoney($payInfo['da_thanh_toan']),
        "Còn lại: " . $fmtMoney($payInfo['con_lai']),
        "",
        "Xem chi tiết đơn đặt phòng: {$bookingDetailUrl}",
    ]));

    return [
        'to_email'       => $emailNhan,
        'to_name'        => $tenKhach,
        'subject'        => $subject,
        'html_body'      => $htmlBody,
        'text_body'      => $textBody,
        'room_lines'     => $roomBundle['lines'],
        'total_rooms'    => $roomBundle['total_rooms'],
        'deposit_policy' => $depMeta,
        'dp_env'         => $dpEnv,
    ];
}

/**
 * Ghi nhận kết quả gửi email vào EMAIL_LOG (tối thiểu, không lưu mật khẩu/thông tin nhạy cảm).
 * [BC174] Hỗ trợ Ma_Dat_Phong NULLABLE và đồng bộ cột Loi_Cuoi + xóa Payload_Json khi 'sent'.
 */
function recordEmailLog(PDO $db, ?int $bookingId, string $emailType, string $dedupKey, string $toEmail, string $subject, string $status, ?string $errorMsg = null): void
{
    try {
        $safeErr = function_exists('boSanitizeEmailQueueError')
            ? boSanitizeEmailQueueError($errorMsg)
            : ($errorMsg !== null ? mb_substr($errorMsg, 0, 500, 'UTF-8') : null);
        $cleanBookingId = ($bookingId !== null && $bookingId > 0) ? $bookingId : null;
        $stmt = $db->prepare("
            INSERT INTO EMAIL_LOG (
                Ma_Dat_Phong, Loai_Email, Khoa_Chong_Trung, Email_Nhan, Tieu_De,
                Trang_Thai, So_Lan_Thu, Thong_Bao_Loi, Loi_Cuoi, Payload_Json,
                Locked_By, Locked_At, Ngay_Gui, Ngay_Tao, Ngay_Cap_Nhat
            ) VALUES (
                :dp_id, :loai, :dedup, :email, :tieu_de,
                :st, :att, :err1, :err2, NULL,
                NULL, NULL, NOW(), NOW(), NOW()
            )
            ON DUPLICATE KEY UPDATE
                Email_Nhan    = VALUES(Email_Nhan),
                Tieu_De       = VALUES(Tieu_De),
                Trang_Thai    = VALUES(Trang_Thai),
                So_Lan_Thu    = IF(VALUES(Trang_Thai) IN ('sent', 'failed', 'failed_permanent'), LEAST(255, So_Lan_Thu + 1), So_Lan_Thu),
                Thong_Bao_Loi = VALUES(Thong_Bao_Loi),
                Loi_Cuoi      = VALUES(Loi_Cuoi),
                Payload_Json  = IF(VALUES(Trang_Thai) = 'sent', NULL, Payload_Json),
                Locked_By     = NULL,
                Locked_At     = NULL,
                Ngay_Gui      = NOW(),
                Ngay_Cap_Nhat = NOW()
        ");
        $stmt->execute([
            ':dp_id'   => $cleanBookingId,
            ':loai'    => mb_substr($emailType, 0, 60, 'UTF-8'),
            ':dedup'   => mb_substr($dedupKey, 0, 120, 'UTF-8'),
            ':email'   => mb_substr($toEmail, 0, 150, 'UTF-8'),
            ':tieu_de' => mb_substr($subject, 0, 255, 'UTF-8'),
            ':st'      => $status,
            ':att'     => in_array($status, ['sent', 'failed', 'failed_permanent'], true) ? 1 : 0,
            ':err1'    => $safeErr,
            ':err2'    => $safeErr,
        ]);
    } catch (Throwable $e) {
        // Không làm gián đoạn luồng đặt phòng hoặc IPN nếu ghi log lỗi
    }
}

/**
 * [BC172 SMTP-P1-01] Giữ chỗ nguyên tử (INSERT IGNORE theo UNIQUE KEY Khoa_Chong_Trung) TRƯỚC khi mở kết nối SMTP
 * để loại bỏ hoàn toàn race condition check-then-send gây gửi trùng email khi IPN/Return/QueryDR chạy đồng thời.
 *
 * @return array{claimed: bool, reason: string}
 */
function claimEmailLogDedupeSlot(PDO $db, int $bookingId, string $emailType, string $dedupKey, string $toEmail, string $subject): array
{
    $cleanDedup = mb_substr($dedupKey, 0, 120, 'UTF-8');
    $cleanEmail = mb_substr($toEmail, 0, 150, 'UTF-8');
    $cleanSubj  = mb_substr($subject, 0, 255, 'UTF-8');

    try {
        // 1. Atomic INSERT IGNORE: chỉ duy nhất 1 luồng đồng thời thắng được UNIQUE KEY uk_email_log_dedup
        $stIns = $db->prepare("
            INSERT IGNORE INTO EMAIL_LOG (Ma_Dat_Phong, Loai_Email, Khoa_Chong_Trung, Email_Nhan, Tieu_De, Trang_Thai, Thong_Bao_Loi, Ngay_Gui)
            VALUES (:dp_id, :loai, :dedup, :email, :tieu_de, 'skipped', 'sending_in_progress', NOW())
        ");
        $stIns->execute([
            ':dp_id'   => $bookingId,
            ':loai'    => $emailType,
            ':dedup'   => $cleanDedup,
            ':email'   => $cleanEmail,
            ':tieu_de' => $cleanSubj,
        ]);
        if ($stIns->rowCount() === 1) {
            return ['claimed' => true, 'reason' => 'inserted'];
        }

        // 2. Bản ghi đã tồn tại: kiểm tra xem đã gửi thành công hay đang có luồng khác gửi
        $stCheck = $db->prepare("
            SELECT Trang_Thai, Thong_Bao_Loi, (Ngay_Gui >= DATE_SUB(NOW(), INTERVAL 60 SECOND)) AS is_recent
            FROM   EMAIL_LOG
            WHERE  Khoa_Chong_Trung = :k
            LIMIT  1
        ");
        $stCheck->execute([':k' => $cleanDedup]);
        $row = $stCheck->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['claimed' => true, 'reason' => 'fallback'];
        }
        $st = (string)($row['Trang_Thai'] ?? '');
        if ($st === 'sent') {
            return ['claimed' => false, 'reason' => 'already_sent'];
        }
        if ($st === 'skipped' && (string)($row['Thong_Bao_Loi'] ?? '') === 'sending_in_progress' && (int)($row['is_recent'] ?? 0) === 1) {
            return ['claimed' => false, 'reason' => 'already_in_progress'];
        }

        // 3. Cho phép thử lại nguyên tử nếu lần trước bị 'failed', bị 'skipped' (do chưa cấu hình) hoặc lock gửi bị treo > 60s
        $stReclaim = $db->prepare("
            UPDATE EMAIL_LOG
            SET Email_Nhan    = :email,
                Tieu_De       = :tieu_de,
                Trang_Thai    = 'skipped',
                Thong_Bao_Loi = 'sending_in_progress',
                Ngay_Gui      = NOW()
            WHERE Khoa_Chong_Trung = :dedup
              AND (
                  Trang_Thai = 'failed'
                  OR (
                      Trang_Thai = 'skipped'
                      AND (
                          Thong_Bao_Loi IS NULL
                          OR Thong_Bao_Loi <> 'sending_in_progress'
                          OR Ngay_Gui < DATE_SUB(NOW(), INTERVAL 60 SECOND)
                      )
                  )
              )
        ");
        $stReclaim->execute([
            ':email'   => $cleanEmail,
            ':tieu_de' => $cleanSubj,
            ':dedup'   => $cleanDedup,
        ]);
        if ($stReclaim->rowCount() === 1) {
            return ['claimed' => true, 'reason' => 'reclaimed'];
        }
        return ['claimed' => false, 'reason' => 'already_claimed'];
    } catch (Throwable $e) {
        // Không chặn luồng nghiệp vụ nếu bảng EMAIL_LOG gặp lỗi tạm thời
        return ['claimed' => true, 'reason' => 'log_unavailable'];
    }
}

/**
 * Gửi hoặc đưa vào hàng đợi async email xác nhận đặt phòng / thanh toán / đổi ngày / hoàn tiền
 * (chống gửi trùng nguyên tử qua Khoa_Chong_Trung, không chặn HTTP request, bảo toàn chốt chặn Sandbox).
 */
function sendBookingConfirmationEmail(
    PDO $db,
    int $bookingId,
    string $emailType = 'booking_created',
    string $dedupSuffix = '',
    ?callable $transportFn = null,
    array $extraContext = []
): array {
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking_id', 'error' => 'Mã đặt phòng không hợp lệ.'];
    }
    $allowedTypes = [
        'booking_created',
        'booking_confirm',
        'payment_deposit',
        'payment_full',
        'payment_confirm',
        'invoice',
        'hotel_confirmed',
        'hotel_confirm',
        'hotel_rejected',
        'booking_cancelled',
        'cancel',
        'booking_rescheduled',
        'reschedule_requested',
        'reschedule_request',
        'reschedule_approved',
        'reschedule_rejected',
        'reschedule_expired',
        'booking_extended',
        'extension',
        'refund_updated',
    ];
    if (!in_array($emailType, $allowedTypes, true)) {
        $emailType = 'booking_created';
    }

    $dedupKey = $emailType . ':' . $bookingId . ($dedupSuffix !== '' ? ':' . $dedupSuffix : '');

    $content = buildBookingEmailContent($db, $bookingId, $emailType, $extraContext);
    if (!$content) {
        return ['ok' => false, 'reason' => 'booking_not_found', 'error' => 'Không tìm thấy đơn đặt phòng.'];
    }

    $toEmail = (string)$content['to_email'];
    $subject = (string)$content['subject'];
    $dpEnv   = (string)($content['dp_env'] ?? '');

    // Bảo toàn chốt chặn thương mại Sandbox / non-live cho email xác nhận thanh toán / hóa đơn
    if (
        $transportFn === null
        && empty($extraContext['_allow_sandbox_email'])
        && in_array($emailType, ['payment_deposit', 'payment_full', 'payment_confirm', 'invoice'], true)
        && in_array($dpEnv, ['test', 'staging', 'simulation', 'sandbox', 'historical_demo', 'demo', 'seed'], true)
    ) {
        return [
            'ok'        => true,
            'skipped'   => true,
            'reason'    => 'sandbox_commercial_email_suppressed',
            'dedup_key' => $dedupKey,
        ];
    }

    // [BC174 / WR-BOOK-016] Mặc định đưa vào hàng đợi async (boEnqueueEmail) khi không truyền $transportFn tùy chỉnh
    $deliveryMode = strtolower(trim(boReadMailEnv('BOOKINGONE_EMAIL_DELIVERY_MODE', 'async')));
    $forceSync    = !empty($extraContext['_sync']) || ($transportFn !== null) || ($deliveryMode === 'sync');
    if (!$forceSync && function_exists('boEnqueueEmail')) {
        $safeMeta = [
            'booking_id' => $bookingId,
            'email_type' => $emailType,
        ];
        if (!empty($extraContext['request_id'])) {
            $safeMeta['request_id'] = (int)$extraContext['request_id'];
        }
        return boEnqueueEmail($db, [
            'ma_dat_phong'     => $bookingId,
            'loai_email'       => $emailType,
            'khoa_chong_trung' => $dedupKey,
            'email_nhan'       => $toEmail,
            'ten_nguoi_nhan'   => (string)$content['to_name'],
            'tieu_de'          => $subject,
            'html_body'        => (string)$content['html_body'],
            'text_body'        => (string)$content['text_body'],
            'meta'             => $safeMeta,
        ]);
    }

    if ($transportFn === null && $db->inTransaction()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'active_transaction_guard', 'error' => 'Không được gửi SMTP đồng bộ trong DB transaction đang mở.'];
    }

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        $err = 'Email người nhận không hợp lệ.';
        recordEmailLog($db, $bookingId, $emailType, $dedupKey, $toEmail, $subject, 'failed_permanent', $err);
        return ['ok' => false, 'reason' => 'invalid_recipient', 'error' => $err];
    }

    // Atomic INSERT IGNORE claim TRƯỚC khi gửi SMTP (chế độ sync / mock transport)
    $claim = claimEmailLogDedupeSlot($db, $bookingId, $emailType, $dedupKey, $toEmail, $subject);
    if (empty($claim['claimed'])) {
        return ['ok' => true, 'skipped' => true, 'reason' => (string)($claim['reason'] ?? 'already_sent')];
    }

    if ($transportFn === null && !isSmtpConfigured()) {
        $err = 'SMTP chưa được cấu hình trong .env.';
        recordEmailLog($db, $bookingId, $emailType, $dedupKey, $toEmail, $subject, 'skipped', $err);
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_configured', 'error' => $err];
    }

    $sender  = $transportFn ?? 'smtpSendRawEmail';
    $sendRes = $sender(
        $toEmail,
        (string)$content['to_name'],
        $subject,
        (string)$content['html_body'],
        (string)$content['text_body']
    );

    if (!empty($sendRes['ok'])) {
        recordEmailLog($db, $bookingId, $emailType, $dedupKey, $toEmail, $subject, 'sent', null);
        return ['ok' => true, 'status' => 'sent', 'dedup_key' => $dedupKey];
    }

    $errMsg = (string)($sendRes['error'] ?? 'Lỗi gửi email SMTP.');
    recordEmailLog($db, $bookingId, $emailType, $dedupKey, $toEmail, $subject, 'failed', $errMsg);
    return ['ok' => false, 'status' => 'failed', 'reason' => $sendRes['reason'] ?? 'smtp_error', 'error' => $errMsg];
}

/**
 * [BC173 / WR-BOOK-016] Tạo nội dung email thông báo chi tiết cho Đối tác khách sạn
 * (hiển thị đầy đủ TẤT CẢ loại phòng, số lượng, dịch vụ, thuế, chính sách đặt cọc động).
 * [BC174] Hỗ trợ thêm reschedule_requested / reschedule_approved / reschedule_rejected / reschedule_expired.
 */
function buildPartnerBookingEmailContent(PDO $db, int $bookingId, string $eventType = 'booking_created', array $extraContext = []): ?array
{
    $st = $db->prepare("
        SELECT dp.*,
               k.Ten_Khach_San, dt.Ten_Doi_Tac, nd.Email AS Email_Doi_Tac, nd.Ho_Ten AS Ten_Nguoi_Dai_Dien
        FROM   DATPHONG dp
        JOIN   KHACHSAN k  ON k.Ma_Khach_San = dp.Ma_Khach_San
        JOIN   DOITAC dt   ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        JOIN   NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dt.Ma_Nguoi_Dung AND nd.Trang_Thai = 'active'
        WHERE  dp.Ma_Dat_Phong = :id
        LIMIT  1
    ");
    $st->execute([':id' => $bookingId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $toEmail = trim((string)($row['Email_Doi_Tac'] ?? ''));
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    $soDem    = max(1, (int)($row['So_Dem'] ?? 1));
    $fmtMoney = static fn(float $v): string => number_format($v, 0, ',', '.') . ' ₫';
    $esc      = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $roomBundle = boFetchBookingRoomLinesForEmail($db, $bookingId, $soDem, $fmtMoney);
    $dichVuList = getBookingServicesByBookingId($db, $bookingId);

    $stmtTT = $db->prepare("SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC LIMIT 1");
    $stmtTT->execute([':id' => $bookingId]);
    $thanhToan         = $stmtTT->fetch(PDO::FETCH_ASSOC) ?: null;
    $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
    $refundSummary     = getRefundObligationSummary($db, $bookingId);
    $payInfo           = calculateBookingPaymentBreakdown($row, $thanhToan, $confirmedPaid, $refundSummary['total_refunded'], $refundSummary);
    $depMeta           = boBuildEmailDepositPolicyMeta($row, $payInfo, $fmtMoney);

    $toName      = trim((string)($row['Ten_Nguoi_Dai_Dien'] ?: $row['Ten_Doi_Tac']));
    $maDon       = (string)$row['Ma_Don_Dat_Phong'];
    $tenKS       = (string)$row['Ten_Khach_San'];
    $guestName   = trim((string)($row['Ten_Nguoi_Lien_He'] ?? 'Khách hàng'));
    $checkinVn   = !empty($row['Ngay_Nhan_Phong']) ? date('d/m/Y', strtotime((string)$row['Ngay_Nhan_Phong'])) : '';
    $checkoutVn  = !empty($row['Ngay_Tra_Phong']) ? date('d/m/Y', strtotime((string)$row['Ngay_Tra_Phong'])) : '';
    $portalUrl   = boGetSafeEmailBaseUrl() . 'admin/dat-phong/index.php';

    $fmtCtxDate = static function ($raw): string {
        $s = trim((string)$raw);
        if ($s === '') {
            return '';
        }
        $ts = strtotime($s);
        return $ts !== false ? date('d/m/Y', $ts) : $s;
    };
    $fmtCtxDateTime = static function ($raw): string {
        $s = trim((string)$raw);
        if ($s === '') {
            return '';
        }
        $ts = strtotime($s);
        return $ts !== false ? date('d/m/Y H:i', $ts) : $s;
    };

    $loaiEmail = match ($eventType) {
        'booking_cancelled', 'cancel'                                 => 'partner_booking_cancelled',
        'booking_rescheduled', 'reschedule_approved'                  => 'partner_booking_rescheduled',
        'reschedule_requested', 'reschedule_request'                  => 'partner_reschedule_requested',
        'booking_extended', 'extension'                               => 'partner_booking_extended',
        default                                                       => 'partner_booking_created',
    };

    if (in_array($eventType, ['booking_cancelled', 'cancel'], true)) {
        $subject = "[BookingOne Đối tác] Đơn {$maDon} tại {$tenKS} đã bị hủy";
        $lead    = "Đơn đặt phòng {$maDon} tại {$tenKS} vừa được hủy trên hệ thống.";
    } elseif (in_array($eventType, ['reschedule_requested', 'reschedule_request'], true)) {
        $newCiStr = $fmtCtxDate($extraContext['new_checkin'] ?? '');
        $newCoStr = $fmtCtxDate($extraContext['new_checkout'] ?? '');
        $hanStr   = $fmtCtxDateTime($extraContext['han_xu_ly'] ?? '');
        $diffVal  = isset($extraContext['price_diff']) ? (float)$extraContext['price_diff'] : null;
        $rangeTxt = ($newCiStr !== '' && $newCoStr !== '') ? " ({$checkinVn} → {$checkoutVn} sang {$newCiStr} → {$newCoStr})" : '';
        $diffTxt  = ($diffVal !== null && abs($diffVal) >= 1.0)
            ? (' · Chênh lệch dự kiến: ' . ($diffVal > 0 ? '+' : '-') . $fmtMoney(abs($diffVal)))
            : '';
        $slaTxt   = $hanStr !== '' ? " Hạn xét duyệt: {$hanStr}." : '';
        $subject  = "[BookingOne Đối tác] Yêu cầu đổi ngày mới cho đơn {$maDon} tại {$tenKS}";
        $lead     = "Khách hàng vừa gửi yêu cầu đổi ngày lưu trú cho đơn {$maDon}{$rangeTxt}{$diffTxt}. Vui lòng mở trang quản lý đơn đặt phòng để phê duyệt hoặc từ chối.{$slaTxt}";
    } elseif (in_array($eventType, ['booking_rescheduled', 'reschedule_approved'], true)) {
        $subject = "[BookingOne Đối tác] Đơn {$maDon} tại {$tenKS} vừa đổi ngày lưu trú";
        $lead    = "Đơn đặt phòng {$maDon} tại {$tenKS} vừa được cập nhật lịch lưu trú mới ({$checkinVn} → {$checkoutVn}, {$soDem} đêm).";
    } elseif (in_array($eventType, ['booking_extended', 'extension'], true)) {
        $subject = "[BookingOne Đối tác] Đơn {$maDon} tại {$tenKS} đã được gia hạn lưu trú";
        $lead    = "Đơn đặt phòng {$maDon} tại {$tenKS} đã được gia hạn đến ngày {$checkoutVn} (tổng {$soDem} đêm).";
    } else {
        $subject = "[BookingOne Đối tác] Có đơn đặt phòng mới {$maDon} tại {$tenKS}";
        $lead    = "Khách sạn {$tenKS} vừa nhận được đơn đặt phòng mới {$maDon}. Vui lòng kiểm tra và xác nhận trong trang quản lý đối tác.";
    }

    $svcRowsHtml  = '';
    $svcTextLines = [];
    $tongDichVu   = 0.0;
    if (!empty($dichVuList)) {
        foreach ($dichVuList as $dv) {
            $dvName = (string)$dv['Ten_Dich_Vu'];
            $dvQty  = (int)$dv['So_Luong'];
            $dvUnit = (string)($dv['Don_Vi_Tinh'] ?? '');
            $dvAmt  = (float)$dv['Thanh_Tien'];
            $tongDichVu += $dvAmt;
            $dvAmtLabel = ($dvAmt == 0.0) ? 'Miễn phí (0 ₫)' : $fmtMoney($dvAmt);
            $svcRowsHtml .= '<tr>'
                . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;font-size:13px;color:#334155;">'
                . $esc($dvName) . ' × ' . $dvQty . ($dvUnit !== '' ? (' ' . $esc($dvUnit)) : '')
                . '</td>'
                . '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;font-size:13px;color:#0f172a;text-align:right;font-weight:600;">'
                . $esc($dvAmtLabel)
                . '</td></tr>';
            $svcTextLines[] = "- {$dvName} x {$dvQty}" . ($dvUnit !== '' ? " {$dvUnit}" : '') . ": {$dvAmtLabel}";
        }
    } else {
        $svcRowsHtml    = '<tr><td colspan="2" style="padding:7px 10px;font-size:13px;color:#64748b;">Không có dịch vụ đi kèm</td></tr>';
        $svcTextLines[] = '- Không có dịch vụ đi kèm';
    }
    $tongDichVu = round($tongDichVu, 2);

    $tamTinh = round((float)($row['Tam_Tinh'] ?? 0), 2);
    if ($tamTinh <= 0 && $roomBundle['lines_subtotal'] > 0) {
        $tamTinh = $roomBundle['lines_subtotal'];
    }
    $giamGia       = round(max(0.0, (float)($row['So_Tien_Giam'] ?? 0)), 2);
    $tongTien      = round((float)$payInfo['tong_phai_thanh_toan'], 2);
    $reconciledTax = round($tongTien - ($tamTinh + $tongDichVu - $giamGia), 2);
    $storedTax     = isset($row['Thue_Phi']) ? round((float)$row['Thue_Phi'], 2) : 0.0;
    $thuePhi       = ($storedTax > 0.01 && abs($storedTax - $reconciledTax) <= 1.0) ? $storedTax : max(0.0, $reconciledTax);

    $finRowsHtml = '<tr><td style="padding:8px 10px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Chính sách đặt cọc</td><td style="padding:8px 10px;font-size:13px;font-weight:600;color:#0369a1;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($depMeta['detail']) . '</td></tr>';
    $finTextLines = ['Chính sách đặt cọc: ' . $depMeta['detail']];
    if ($tamTinh > 0) {
        $finRowsHtml .= '<tr><td style="padding:8px 10px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Tiền phòng (' . (int)$roomBundle['total_rooms'] . ' phòng)</td><td style="padding:8px 10px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($tamTinh)) . '</td></tr>';
        $finTextLines[] = 'Tiền phòng: ' . $fmtMoney($tamTinh);
    }
    if ($tongDichVu > 0.01) {
        $finRowsHtml .= '<tr><td style="padding:8px 10px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Dịch vụ đi kèm</td><td style="padding:8px 10px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($tongDichVu)) . '</td></tr>';
        $finTextLines[] = 'Dịch vụ đi kèm: ' . $fmtMoney($tongDichVu);
    }
    if ($thuePhi > 0.01) {
        $finRowsHtml .= '<tr><td style="padding:8px 10px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Thuế VAT &amp; phí dịch vụ</td><td style="padding:8px 10px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($thuePhi)) . '</td></tr>';
        $finTextLines[] = 'Thuế VAT & phí dịch vụ: ' . $fmtMoney($thuePhi);
    }
    if ($giamGia > 0) {
        $finRowsHtml .= '<tr><td style="padding:8px 10px;font-size:13px;color:#16a34a;border-bottom:1px solid #e2e8f0;">Giảm giá</td><td style="padding:8px 10px;font-size:13px;color:#16a34a;font-weight:600;text-align:right;border-bottom:1px solid #e2e8f0;">-' . $esc($fmtMoney($giamGia)) . '</td></tr>';
        $finTextLines[] = 'Giảm giá: -' . $fmtMoney($giamGia);
    }

    $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:10px;color:#1e293b;background:#ffffff;">'
        . '<h2 style="color:#0194f3;margin-top:0;">BookingOne – Thông báo đối tác</h2>'
        . '<p>Xin chào <strong>' . $esc($toName) . '</strong>,</p>'
        . '<p>' . $esc($lead) . '</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin:14px 0;">'
        . '<tr><td style="padding:8px 12px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Mã đơn</td><td style="padding:8px 12px;font-size:13px;font-weight:700;color:#0194f3;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($maDon) . '</td></tr>'
        . '<tr><td style="padding:8px 12px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Khách đặt</td><td style="padding:8px 12px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($guestName) . '</td></tr>'
        . '<tr><td style="padding:8px 12px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Thời gian lưu trú</td><td style="padding:8px 12px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($checkinVn) . ' &rarr; ' . $esc($checkoutVn) . ' (' . $soDem . ' đêm)</td></tr>'
        . '<tr><td style="padding:8px 12px;font-size:13px;color:#64748b;">Tóm tắt phòng</td><td style="padding:8px 12px;font-size:13px;font-weight:600;color:#0f172a;text-align:right;">' . $esc($roomBundle['summary_text']) . '</td></tr>'
        . '</table>'
        . '<div style="font-size:13.5px;font-weight:700;margin:14px 0 6px;">Chi tiết các loại phòng (' . (int)$roomBundle['total_rooms'] . ' phòng)</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e2e8f0;border-radius:8px;margin-bottom:14px;">'
        . $roomBundle['rows_html']
        . '</table>'
        . '<div style="font-size:13.5px;font-weight:700;margin:14px 0 6px;">Dịch vụ đi kèm</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e2e8f0;border-radius:8px;margin-bottom:14px;">'
        . $svcRowsHtml
        . '</table>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">'
        . $finRowsHtml
        . '<tr><td style="padding:9px 10px;font-size:14px;font-weight:700;color:#0f172a;">Tổng giá trị đơn</td><td style="padding:9px 10px;font-size:14px;font-weight:700;color:#0f172a;text-align:right;">' . $esc($fmtMoney($tongTien)) . '</td></tr>'
        . '</table>'
        . '<p style="margin-top:18px;"><a href="' . $esc($portalUrl) . '" style="display:inline-block;padding:10px 18px;background:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Mở trang quản lý đơn đặt phòng</a></p>'
        . '</div>';

    $textBody = implode("\n", array_merge([
        "BookingOne – Thông báo đối tác",
        "Xin chào {$toName},",
        $lead,
        "Mã đơn: {$maDon}",
        "Khách đặt: {$guestName}",
        "Nhận phòng: {$checkinVn} -> Trả phòng: {$checkoutVn} ({$soDem} đêm)",
        "Tóm tắt phòng: {$roomBundle['summary_text']}",
        "",
        "Chi tiết loại phòng:",
        implode("\n", $roomBundle['text_lines']),
        "",
        "Dịch vụ đi kèm:",
        implode("\n", $svcTextLines),
        "",
    ], $finTextLines, [
        "Tổng tiền: " . $fmtMoney($tongTien),
        "Quản lý đơn tại: {$portalUrl}",
    ]));

    return [
        'loai_email'     => $loaiEmail,
        'to_email'       => $toEmail,
        'to_name'        => $toName,
        'subject'        => $subject,
        'html_body'      => $htmlBody,
        'text_body'      => $textBody,
        'room_lines'     => $roomBundle['lines'],
        'total_rooms'    => $roomBundle['total_rooms'],
        'deposit_policy' => $depMeta,
    ];
}

/**
 * Gửi hoặc đưa vào hàng đợi async email thông báo cho đối tác khách sạn (chủ khách sạn)
 * khi có đơn mới, hủy đơn, yêu cầu đổi ngày, đổi ngày hoặc gia hạn.
 */
function sendPartnerBookingNotificationEmail(
    PDO $db,
    int $bookingId,
    string $eventType = 'booking_created',
    string $dedupSuffix = '',
    ?callable $transportFn = null,
    array $extraContext = []
): array {
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking_id'];
    }
    $content = buildPartnerBookingEmailContent($db, $bookingId, $eventType, $extraContext);
    if (!$content) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'partner_email_unavailable'];
    }

    $loaiEmail = (string)$content['loai_email'];
    $dedupKey  = $loaiEmail . ':' . $bookingId . ($dedupSuffix !== '' ? ':' . $dedupSuffix : '');
    $toEmail   = (string)$content['to_email'];
    $toName    = (string)$content['to_name'];
    $subject   = (string)$content['subject'];
    $htmlBody  = (string)$content['html_body'];
    $textBody  = (string)$content['text_body'];

    // [BC174 / WR-BOOK-016] Mặc định đưa vào hàng đợi async khi không truyền $transportFn tùy chỉnh
    $deliveryMode = strtolower(trim(boReadMailEnv('BOOKINGONE_EMAIL_DELIVERY_MODE', 'async')));
    $forceSync    = !empty($extraContext['_sync']) || ($transportFn !== null) || ($deliveryMode === 'sync');
    if (!$forceSync && function_exists('boEnqueueEmail')) {
        $safeMeta = [
            'booking_id' => $bookingId,
            'event_type' => $eventType,
        ];
        if (!empty($extraContext['request_id'])) {
            $safeMeta['request_id'] = (int)$extraContext['request_id'];
        }
        return boEnqueueEmail($db, [
            'ma_dat_phong'     => $bookingId,
            'loai_email'       => $loaiEmail,
            'khoa_chong_trung' => $dedupKey,
            'email_nhan'       => $toEmail,
            'ten_nguoi_nhan'   => $toName,
            'tieu_de'          => $subject,
            'html_body'        => $htmlBody,
            'text_body'        => $textBody,
            'meta'             => $safeMeta,
        ]);
    }

    if ($transportFn === null && $db->inTransaction()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'active_transaction_guard'];
    }

    // Atomic INSERT IGNORE claim TRƯỚC khi gửi SMTP (sync / mock transport)
    $claim = claimEmailLogDedupeSlot($db, $bookingId, $loaiEmail, $dedupKey, $toEmail, $subject);
    if (empty($claim['claimed'])) {
        return ['ok' => true, 'skipped' => true, 'reason' => (string)($claim['reason'] ?? 'already_sent')];
    }

    if ($transportFn === null && !isSmtpConfigured()) {
        recordEmailLog($db, $bookingId, $loaiEmail, $dedupKey, $toEmail, $subject, 'skipped', 'SMTP chưa cấu hình.');
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_configured'];
    }
    $sender  = $transportFn ?? 'smtpSendRawEmail';
    $sendRes = $sender($toEmail, $toName, $subject, $htmlBody, $textBody);
    if (!empty($sendRes['ok'])) {
        recordEmailLog($db, $bookingId, $loaiEmail, $dedupKey, $toEmail, $subject, 'sent', null);
        return ['ok' => true, 'status' => 'sent', 'dedup_key' => $dedupKey];
    }
    $errMsg = (string)($sendRes['error'] ?? 'Lỗi gửi email đối tác.');
    recordEmailLog($db, $bookingId, $loaiEmail, $dedupKey, $toEmail, $subject, 'failed', $errMsg);
    return ['ok' => false, 'status' => 'failed', 'error' => $errMsg];
}

/**
 * Gửi hoặc đưa vào hàng đợi async email chào mừng khi khách hàng đăng ký tài khoản mới.
 * [BC174] Khi truyền $db (và không dùng $transportFn tùy chỉnh), đưa vào hàng đợi EMAIL_LOG (Ma_Dat_Phong = NULL).
 */
function sendRegistrationWelcomeEmail(
    string $toEmail,
    string $toName,
    ?callable $transportFn = null,
    ?PDO $db = null,
    ?int $userId = null
): array {
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_recipient'];
    }

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $loginUrl = boGetSafeEmailBaseUrl() . 'dang-nhap.php';
    $subject  = '[BookingOne] Chào mừng bạn đăng ký tài khoản thành công';
    $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:10px;color:#1e293b;">'
        . '<h2 style="color:#0194f3;margin-top:0;">Chào mừng đến với BookingOne!</h2>'
        . '<p>Xin chào <strong>' . $esc($toName) . '</strong>,</p>'
        . '<p>Tài khoản của bạn đã được tạo thành công trên hệ thống BookingOne. Bạn có thể đăng nhập để đặt phòng khách sạn, quản lý đơn hàng và lưu điểm đến yêu thích.</p>'
        . '<p style="margin-top:16px;"><a href="' . $esc($loginUrl) . '" style="display:inline-block;padding:10px 18px;background:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Đăng nhập BookingOne</a></p>'
        . '</div>';
    $textBody = "Chào mừng {$toName} đến với BookingOne! Tài khoản của bạn đã được tạo thành công.\nĐăng nhập tại: {$loginUrl}";

    $deliveryMode = strtolower(trim(boReadMailEnv('BOOKINGONE_EMAIL_DELIVERY_MODE', 'async')));
    if ($db instanceof PDO && $transportFn === null && $deliveryMode !== 'sync' && function_exists('boEnqueueEmail')) {
        $dedupKey = ($userId !== null && $userId > 0)
            ? ('registration_welcome:' . $userId)
            : ('registration_welcome:' . substr(hash('sha256', strtolower($toEmail)), 0, 24));
        return boEnqueueEmail($db, [
            'ma_dat_phong'     => null,
            'loai_email'       => 'registration_welcome',
            'khoa_chong_trung' => $dedupKey,
            'email_nhan'       => $toEmail,
            'ten_nguoi_nhan'   => $toName,
            'tieu_de'          => $subject,
            'html_body'        => $htmlBody,
            'text_body'        => $textBody,
            'priority'         => 50,
            'meta'             => ['user_id' => $userId],
        ]);
    }

    if ($transportFn === null && !isSmtpConfigured()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_configured'];
    }
    $sender = $transportFn ?? 'smtpSendRawEmail';
    return $sender($toEmail, $toName, $subject, $htmlBody, $textBody);
}

/**
 * [BC172 / BC174] Gửi email hướng dẫn thiết lập mật khẩu & kích hoạt cổng Đối tác khi Admin phê duyệt hồ sơ hợp tác.
 * Chính sách bảo mật:
 * - Khi $setupPasswordUrl khác null (chứa token 1 lần): BẮT BUỘC gửi đồng bộ trực tiếp, TUYỆT ĐỐI KHÔNG lưu token vào EMAIL_LOG.Payload_Json.
 * - Khi $setupPasswordUrl là null (nâng quyền tài khoản sẵn có) và có $db: đưa vào hàng đợi async EMAIL_LOG (Ma_Dat_Phong = NULL).
 */
function sendPartnerOnboardingApprovedEmail(
    string $toEmail,
    string $toName,
    string $hotelName,
    string $maHoSo,
    ?string $setupPasswordUrl = null,
    ?callable $transportFn = null,
    ?PDO $db = null
): array {
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_recipient'];
    }

    $esc       = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $baseUrl   = boGetSafeEmailBaseUrl();
    $portalUrl = $baseUrl . 'admin/index.php';
    $loginUrl  = $baseUrl . 'dang-nhap.php';
    $hasToken  = ($setupPasswordUrl !== null && $setupPasswordUrl !== '');

    $subject = "[BookingOne Đối tác] Hồ sơ {$maHoSo} đã được phê duyệt – {$hotelName}";
    if ($hasToken) {
        $ctaBlockHtml = '<p>Tài khoản Quản trị Khách sạn (<code>hotel_admin</code>) của bạn đã được khởi tạo và phân công quản lý <strong>' . $esc($hotelName) . '</strong>. Vui lòng nhấn vào liên kết bảo mật dưới đây (hiệu lực <strong>24 giờ</strong>, dùng 1 lần) để tự thiết lập mật khẩu đăng nhập:</p>'
            . '<p style="margin:20px 0;"><a href="' . $esc((string)$setupPasswordUrl) . '" style="display:inline-block;padding:12px 22px;background:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Thiết lập mật khẩu đối tác</a></p>'
            . '<p style="font-size:12.5px;color:#64748b;">Nếu nút trên không hoạt động, hãy sao chép liên kết sau vào trình duyệt: ' . $esc((string)$setupPasswordUrl) . '</p>';
        $ctaBlockText = "Tài khoản Quản trị Khách sạn (hotel_admin) của bạn đã được khởi tạo và phân công quản lý {$hotelName}.\n"
            . "Vui lòng mở liên kết bảo mật sau (hiệu lực 24 giờ, dùng 1 lần) để tự thiết lập mật khẩu:\n{$setupPasswordUrl}\n\n"
            . "Sau khi thiết lập mật khẩu, đăng nhập Cổng Đối tác tại: {$portalUrl}";
    } else {
        $ctaBlockHtml = '<p>Tài khoản của bạn đã được cấp quyền <strong>Quản trị Khách sạn (hotel_admin)</strong> và phân công quản lý <strong>' . $esc($hotelName) . '</strong>. Bạn có thể đăng nhập bằng tài khoản hiện có để hoàn thiện thông tin phòng, lịch giá và hợp đồng.</p>'
            . '<p style="margin:20px 0;"><a href="' . $esc($loginUrl) . '" style="display:inline-block;padding:12px 22px;background:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Đăng nhập Cổng Đối tác</a></p>';
        $ctaBlockText = "Tài khoản của bạn đã được cấp quyền Quản trị Khách sạn (hotel_admin) và phân công quản lý {$hotelName}.\n"
            . "Đăng nhập tại: {$loginUrl}\n"
            . "Cổng Đối tác: {$portalUrl}";
    }

    $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:580px;margin:0 auto;padding:22px;border:1px solid #e2e8f0;border-radius:12px;color:#1e293b;">'
        . '<h2 style="color:#0194f3;margin-top:0;">BookingOne – Chào mừng Đối tác mới</h2>'
        . '<p>Xin chào <strong>' . $esc($toName) . '</strong>,</p>'
        . '<p>Hồ sơ đăng ký hợp tác <strong>' . $esc($maHoSo) . '</strong> cho cơ sở lưu trú <strong>' . $esc($hotelName) . '</strong> đã được Quản trị viên BookingOne phê duyệt cấp quyền.</p>'
        . $ctaBlockHtml
        . '<p style="font-size:12.5px;color:#64748b;margin-top:18px;border-top:1px solid #e2e8f0;padding-top:12px;">Email tự động từ hệ thống BookingOne. Vì lý do bảo mật, BookingOne không bao giờ gửi mật khẩu qua email.</p>'
        . '</div>';

    $textBody = "BookingOne – Chào mừng Đối tác mới\n"
        . "Xin chào {$toName},\n\n"
        . "Hồ sơ đăng ký hợp tác {$maHoSo} cho cơ sở lưu trú {$hotelName} đã được phê duyệt cấp quyền.\n\n"
        . $ctaBlockText;

    $deliveryMode = strtolower(trim(boReadMailEnv('BOOKINGONE_EMAIL_DELIVERY_MODE', 'async')));
    if (!$hasToken && $db instanceof PDO && $transportFn === null && $deliveryMode !== 'sync' && function_exists('boEnqueueEmail')) {
        $dedupKey = 'partner_onboarding_approved:' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $maHoSo);
        return boEnqueueEmail($db, [
            'ma_dat_phong'     => null,
            'loai_email'       => 'partner_onboarding_approved',
            'khoa_chong_trung' => $dedupKey,
            'email_nhan'       => $toEmail,
            'ten_nguoi_nhan'   => $toName,
            'tieu_de'          => $subject,
            'html_body'        => $htmlBody,
            'text_body'        => $textBody,
            'priority'         => 25,
            'meta'             => ['ma_ho_so' => $maHoSo],
        ]);
    }

    if ($transportFn === null && !isSmtpConfigured()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_configured'];
    }

    $sender = $transportFn ?? 'smtpSendRawEmail';
    $res    = $sender($toEmail, $toName, $subject, $htmlBody, $textBody);

    // Nếu email có token thiết lập mật khẩu gửi đồng bộ thất bại, chỉ ghi dấu vết không chứa Payload_Json/token
    if ($hasToken && $db instanceof PDO && $transportFn === null && !$db->inTransaction() && empty($res['ok'])) {
        $dedupKey = 'partner_onboarding_token:' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $maHoSo);
        recordEmailLog(
            $db,
            null,
            'partner_onboarding_approved',
            $dedupKey,
            $toEmail,
            $subject,
            'failed_permanent',
            (string)($res['error'] ?? 'Lỗi gửi đồng bộ email thiết lập mật khẩu đối tác (không lưu token).')
        );
    }

    return $res;
}
