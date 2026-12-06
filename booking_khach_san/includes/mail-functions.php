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

/**
 * Nạp biến môi trường từ .env (nếu tồn tại) mà không ghi đè biến đã có.
 */
function loadSmtpEnvFiles(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $candidates = [
        dirname(__DIR__) . '/.env',
        dirname(__DIR__, 2) . '/.env',
    ];
    foreach ($candidates as $envPath) {
        if (!is_file($envPath) || !is_readable($envPath)) {
            continue;
        }
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k !== '' && getenv($k) === false && !isset($_ENV[$k])) {
                $_ENV[$k] = $v;
                putenv($k . '=' . $v);
            }
        }
    }
}

/**
 * Lấy cấu hình SMTP từ biến môi trường / .env.
 */
function getSmtpConfig(): array
{
    loadSmtpEnvFiles();

    $host       = trim((string)(getenv('SMTP_HOST') ?: ($_ENV['SMTP_HOST'] ?? '')));
    $port       = (int)(getenv('SMTP_PORT') ?: ($_ENV['SMTP_PORT'] ?? 587));
    $encryption = strtolower(trim((string)(getenv('SMTP_ENCRYPTION') ?: ($_ENV['SMTP_ENCRYPTION'] ?? ''))));
    $username   = trim((string)(getenv('SMTP_USERNAME') ?: ($_ENV['SMTP_USERNAME'] ?? '')));
    $password   = (string)(getenv('SMTP_PASSWORD') ?: ($_ENV['SMTP_PASSWORD'] ?? ''));
    $fromEmail  = trim((string)(getenv('SMTP_FROM_EMAIL') ?: ($_ENV['SMTP_FROM_EMAIL'] ?? $username)));
    $fromName   = trim((string)(getenv('SMTP_FROM_NAME') ?: ($_ENV['SMTP_FROM_NAME'] ?? 'BookingOne')));
    $timeout    = max(2, min(20, (int)(getenv('SMTP_TIMEOUT') ?: ($_ENV['SMTP_TIMEOUT'] ?? 8))));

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
 * [BC172] Tự động thử lại tối đa 1 lần khi gặp lỗi kết nối socket / 4xx tạm thời.
 */
function smtpSendRawEmail(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody, ?array $config = null): array
{
    $cfg = $config ?? getSmtpConfig();
    $toEmail = trim($toEmail);

    if (preg_match('/[\r\n]/', $toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_recipient', 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }
    if (!isSmtpConfigured($cfg)) {
        return ['ok' => false, 'reason' => 'not_configured', 'error' => 'SMTP chưa được cấu hình đầy đủ trong .env.'];
    }

    $maxAttempts = 2;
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
 * Tạo nội dung HTML (tương thích Gmail/Mobile) & Text cho email xác nhận đặt phòng / thanh toán.
 */
function buildBookingEmailContent(PDO $db, int $bookingId, string $emailType = 'booking_created'): ?array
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

    $stmtP = $db->prepare("
        SELECT dpp.*, lp.Ten_Loai_Phong
        FROM   DATPHONG_PHONG dpp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
        WHERE  dpp.Ma_Dat_Phong = :id
        LIMIT  1
    ");
    $stmtP->execute([':id' => $bookingId]);
    $phong = $stmtP->fetch(PDO::FETCH_ASSOC) ?: [];

    $dichVuList = getBookingServicesByBookingId($db, $bookingId);

    $stmtTT = $db->prepare("SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC LIMIT 1");
    $stmtTT->execute([':id' => $bookingId]);
    $thanhToan     = $stmtTT->fetch(PDO::FETCH_ASSOC) ?: null;
    $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
    $refundSummary     = getRefundObligationSummary($db, $bookingId);
    $completedRefunded = $refundSummary['total_refunded'];
    $payInfo           = calculateBookingPaymentBreakdown($dp, $thanhToan, $confirmedPaid, $completedRefunded, $refundSummary);

    $maDon     = (string)$dp['Ma_Don_Dat_Phong'];
    $tenKhach  = (string)$dp['Ten_Nguoi_Lien_He'];
    $emailNhan = trim((string)($dp['Email_Lien_He'] ?? ''));
    $tenKS     = (string)$dp['Ten_Khach_San'];
    $diaChiKS  = trim((string)$dp['Dia_Chi'] . ', ' . (string)$dp['Ten_Tinh_Thanh'], ', ');
    $tenPhong  = (string)($phong['Ten_Loai_Phong'] ?? 'Phòng khách sạn');
    $soPhong   = max(1, (int)($phong['So_Luong_Phong'] ?? ($phong['So_Phong'] ?? 1)));
    $checkin   = date('d/m/Y', strtotime((string)$dp['Ngay_Nhan_Phong']));
    $checkout  = date('d/m/Y', strtotime((string)$dp['Ngay_Tra_Phong']));
    $soDem     = max(1, (int)$dp['So_Dem']);

    $fmtMoney = static fn(float $v): string => number_format($v, 0, ',', '.') . ' ₫';

    // [BC172] Lấy chính xác nhãn/tỷ lệ đặt cọc thực tế từ calculateBookingPaymentBreakdown() (không hardcode 30%)
    $depLabelShort = trim((string)($payInfo['deposit_vn_short'] ?? 'Đặt cọc'));
    if ($depLabelShort === '') {
        $depLabelShort = 'Đặt cọc';
    }
    $depLabelLower = mb_strtolower(mb_substr($depLabelShort, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($depLabelShort, 1, null, 'UTF-8');

    if ($emailType === 'payment_full') {
        $subject  = "[BookingOne] Đã thanh toán thành công đơn {$maDon}";
        $headline = 'Đã thanh toán thành công!';
        $leadText = 'Khoản thanh toán cho đơn đặt phòng của bạn đã được xác nhận đầy đủ trên hệ thống.';
        $badgeBg  = '#dcfce7';
        $badgeFg  = '#166534';
    } elseif ($emailType === 'payment_deposit') {
        $subject  = "[BookingOne] Đã xác nhận {$depLabelLower} đơn {$maDon}";
        $headline = "Đã xác nhận {$depLabelLower}!";
        $leadText = "Khoản {$depLabelLower} của bạn đã được xác nhận. Phần còn lại sẽ thanh toán theo hướng dẫn của đơn đặt phòng.";
        $badgeBg  = '#ffedd5';
        $badgeFg  = '#9a3412';
    } elseif ($emailType === 'hotel_confirmed') {
        $maXacNhanKS = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
        $subject  = "[BookingOne] Khách sạn đã xác nhận đơn {$maDon}";
        $headline = 'Khách sạn đã xác nhận đặt phòng!';
        $leadText = 'Đơn đặt phòng của bạn đã được khách sạn xác nhận giữ phòng thành công' . ($maXacNhanKS !== '' ? " (Mã xác nhận khách sạn: {$maXacNhanKS})" : '') . '.';
        $badgeBg  = '#dcfce7';
        $badgeFg  = '#166534';
    } elseif ($emailType === 'hotel_rejected') {
        $lyDoTuChoi = trim((string)($dp['Ghi_Chu_Xac_Nhan_Khach_San'] ?? ''));
        $subject  = "[BookingOne] Đơn đặt phòng {$maDon} đã bị từ chối";
        $headline = 'Đơn đặt phòng đã bị từ chối';
        $leadText = 'Rất tiếc, khách sạn không thể đáp ứng đơn đặt phòng này' . ($lyDoTuChoi !== '' ? " ({$lyDoTuChoi})" : '') . '. Nếu bạn đã thanh toán tiền cọc, khoản tiền được bảo toàn và chuyển sang quy trình xử lý hoàn tiền.';
        $badgeBg  = '#fee2e2';
        $badgeFg  = '#991b1b';
    } elseif ($emailType === 'booking_cancelled') {
        $subject  = "[BookingOne] Xác nhận hủy đơn đặt phòng {$maDon}";
        $headline = 'Đơn đặt phòng đã được hủy';
        $leadText = 'Đơn đặt phòng của bạn đã được cập nhật sang trạng thái Đã hủy trên hệ thống.';
        $badgeBg  = '#fee2e2';
        $badgeFg  = '#991b1b';
    } elseif ($emailType === 'booking_rescheduled') {
        $subject  = "[BookingOne] Xác nhận đổi ngày lưu trú đơn {$maDon}";
        $headline = 'Đơn đặt phòng đã được đổi ngày!';
        $leadText = "Lịch lưu trú mới của đơn đặt phòng là {$checkin} → {$checkout} ({$soDem} đêm).";
        $badgeBg  = '#e0f2fe';
        $badgeFg  = '#0369a1';
    } elseif ($emailType === 'booking_extended') {
        $subject  = "[BookingOne] Xác nhận gia hạn lưu trú đơn {$maDon}";
        $headline = 'Đơn đặt phòng đã được gia hạn!';
        $leadText = "Ngày trả phòng mới của đơn đặt phòng là {$checkout} (tổng cộng {$soDem} đêm).";
        $badgeBg  = '#e0f2fe';
        $badgeFg  = '#0369a1';
    } elseif ($emailType === 'refund_updated') {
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
            $svcTextLines[] = "- {$dvName} x {$dvQty} {$dvUnit}: {$dvAmtLabel}";
        }
    } else {
        $svcRowsHtml = '<tr><td colspan="2" style="padding:8px 10px;font-size:13px;color:#64748b;">Không có dịch vụ đi kèm</td></tr>';
        $svcTextLines[] = '- Không có dịch vụ đi kèm';
    }

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $tamTinh     = round((float)($dp['Tam_Tinh'] ?? 0), 2);
    $tongDichVu  = 0.0;
    foreach ($dichVuList as $dvRow) {
        $tongDichVu += (float)($dvRow['Thanh_Tien'] ?? 0);
    }
    $tongDichVu  = round($tongDichVu, 2);
    $giamGia     = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);
    $tongDonHang = round((float)$payInfo['tong_phai_thanh_toan'], 2);
    $reconciledTax = round($tongDonHang - ($tamTinh + $tongDichVu - $giamGia), 2);
    $storedTax     = isset($dp['Thue_Phi']) ? round((float)$dp['Thue_Phi'], 2) : 0.0;
    $thuePhi       = ($storedTax > 0.01 && abs($storedTax - $reconciledTax) <= 1.0) ? $storedTax : max(0.0, $reconciledTax);
    $maGdPay       = ($thanhToan && ($thanhToan['Trang_Thai'] ?? '') === 'thanh_cong') ? trim((string)($thanhToan['Ma_Giao_Dich'] ?? '')) : '';
    $bookingDetailUrl = boGetSafeEmailBaseUrl() . 'chi-tiet-don-dat-phong.php?id=' . $bookingId;

    $invoiceExtraHtml = '';
    $invoiceExtraText = [];
    if ($tamTinh > 0) {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Tạm tính tiền phòng</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($tamTinh)) . '</td></tr>';
        $invoiceExtraText[] = 'Tạm tính tiền phòng: ' . $fmtMoney($tamTinh);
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
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#16a34a;border-bottom:1px solid #e2e8f0;">Giảm giá khuyến mãi</td><td style="padding:10px 14px;font-size:13px;color:#16a34a;font-weight:600;text-align:right;border-bottom:1px solid #e2e8f0;">-' . $esc($fmtMoney($giamGia)) . '</td></tr>';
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
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Loại phòng</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($tenPhong) . ' × ' . $soPhong . ' phòng</td></tr>'
        . '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Nhận phòng – Trả phòng</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($checkin) . ' → ' . $esc($checkout) . ' (' . $soDem . ' đêm)</td></tr>'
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
        "Loại phòng: {$tenPhong} x {$soPhong} phòng",
        "Thời gian: {$checkin} -> {$checkout} ({$soDem} đêm)",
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
        'to_email'  => $emailNhan,
        'to_name'   => $tenKhach,
        'subject'   => $subject,
        'html_body' => $htmlBody,
        'text_body' => $textBody,
    ];
}

/**
 * Ghi nhận kết quả gửi email vào EMAIL_LOG (tối thiểu, không lưu mật khẩu/thông tin nhạy cảm).
 */
function recordEmailLog(PDO $db, int $bookingId, string $emailType, string $dedupKey, string $toEmail, string $subject, string $status, ?string $errorMsg = null): void
{
    try {
        $stmt = $db->prepare("
            INSERT INTO EMAIL_LOG (Ma_Dat_Phong, Loai_Email, Khoa_Chong_Trung, Email_Nhan, Tieu_De, Trang_Thai, Thong_Bao_Loi, Ngay_Gui)
            VALUES (:dp_id, :loai, :dedup, :email, :tieu_de, :st, :err, NOW())
            ON DUPLICATE KEY UPDATE
                Email_Nhan = VALUES(Email_Nhan),
                Tieu_De = VALUES(Tieu_De),
                Trang_Thai = VALUES(Trang_Thai),
                Thong_Bao_Loi = VALUES(Thong_Bao_Loi),
                Ngay_Gui = NOW()
        ");
        $stmt->execute([
            ':dp_id'   => $bookingId,
            ':loai'    => $emailType,
            ':dedup'   => mb_substr($dedupKey, 0, 120, 'UTF-8'),
            ':email'   => mb_substr($toEmail, 0, 150, 'UTF-8'),
            ':tieu_de' => mb_substr($subject, 0, 255, 'UTF-8'),
            ':st'      => $status,
            ':err'     => $errorMsg !== null ? mb_substr($errorMsg, 0, 500, 'UTF-8') : null,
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
 * Gửi email xác nhận đặt phòng hoặc cập nhật thanh toán (chống gửi trùng nguyên tử, an toàn khi SMTP lỗi).
 */
function sendBookingConfirmationEmail(PDO $db, int $bookingId, string $emailType = 'booking_created', string $dedupSuffix = '', ?callable $transportFn = null): array
{
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking_id', 'error' => 'Mã đặt phòng không hợp lệ.'];
    }
    if (!in_array($emailType, ['booking_created', 'payment_deposit', 'payment_full', 'hotel_confirmed', 'hotel_rejected', 'booking_cancelled', 'booking_rescheduled', 'booking_extended', 'refund_updated'], true)) {
        $emailType = 'booking_created';
    }

    $dedupKey = $emailType . ':' . $bookingId . ($dedupSuffix !== '' ? ':' . $dedupSuffix : '');

    $content = buildBookingEmailContent($db, $bookingId, $emailType);
    if (!$content) {
        return ['ok' => false, 'reason' => 'booking_not_found', 'error' => 'Không tìm thấy đơn đặt phòng.'];
    }

    $toEmail = (string)$content['to_email'];
    $subject = (string)$content['subject'];

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        $err = 'Email người nhận không hợp lệ.';
        recordEmailLog($db, $bookingId, $emailType, $dedupKey, $toEmail, $subject, 'failed', $err);
        return ['ok' => false, 'reason' => 'invalid_recipient', 'error' => $err];
    }

    // Atomic INSERT IGNORE claim TRƯỚC khi gửi SMTP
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
 * Gửi email thông báo cho đối tác khách sạn (chủ khách sạn) khi có đơn mới hoặc hủy đơn.
 */
function sendPartnerBookingNotificationEmail(PDO $db, int $bookingId, string $eventType = 'booking_created', string $dedupSuffix = '', ?callable $transportFn = null): array
{
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking_id'];
    }
    $loaiEmail = ($eventType === 'booking_cancelled') ? 'partner_booking_cancelled' : 'partner_booking_created';
    $dedupKey  = $loaiEmail . ':' . $bookingId . ($dedupSuffix !== '' ? ':' . $dedupSuffix : '');

    $st = $db->prepare("
        SELECT dp.Ma_Don_Dat_Phong, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.Tong_Tien,
               k.Ten_Khach_San, dt.Ten_Doi_Tac, nd.Email AS Email_Doi_Tac, nd.Ho_Ten AS Ten_Nguoi_Dai_Dien
        FROM DATPHONG dp
        JOIN KHACHSAN k  ON k.Ma_Khach_San = dp.Ma_Khach_San
        JOIN DOITAC dt   ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dt.Ma_Nguoi_Dung AND nd.Trang_Thai = 'active'
        WHERE dp.Ma_Dat_Phong = :id
        LIMIT 1
    ");
    $st->execute([':id' => $bookingId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || !filter_var(trim((string)$row['Email_Doi_Tac']), FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'partner_email_unavailable'];
    }

    $toEmail     = trim((string)$row['Email_Doi_Tac']);
    $toName      = trim((string)($row['Ten_Nguoi_Dai_Dien'] ?: $row['Ten_Doi_Tac']));
    $maDon       = (string)$row['Ma_Don_Dat_Phong'];
    $tenKS       = (string)$row['Ten_Khach_San'];
    $checkinVn   = !empty($row['Ngay_Nhan_Phong']) ? date('d/m/Y', strtotime((string)$row['Ngay_Nhan_Phong'])) : '';
    $checkoutVn  = !empty($row['Ngay_Tra_Phong']) ? date('d/m/Y', strtotime((string)$row['Ngay_Tra_Phong'])) : '';
    $tongTienFmt = number_format((float)$row['Tong_Tien'], 0, ',', '.') . ' ₫';
    $portalUrl   = boGetSafeEmailBaseUrl() . 'admin/dat-phong/index.php';

    $subject = ($eventType === 'booking_cancelled')
        ? "[BookingOne Đối tác] Đơn {$maDon} tại {$tenKS} đã bị hủy"
        : "[BookingOne Đối tác] Có đơn đặt phòng mới {$maDon} tại {$tenKS}";
    $lead = ($eventType === 'booking_cancelled')
        ? "Đơn đặt phòng {$maDon} tại {$tenKS} vừa được hủy trên hệ thống."
        : "Khách sạn {$tenKS} vừa nhận được đơn đặt phòng mới {$maDon}. Vui lòng kiểm tra và xác nhận trong trang quản lý đối tác.";
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:580px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:10px;color:#1e293b;">'
        . '<h2 style="color:#0194f3;margin-top:0;">BookingOne – Thông báo đối tác</h2>'
        . '<p>Xin chào <strong>' . $esc($toName) . '</strong>,</p>'
        . '<p>' . $esc($lead) . '</p>'
        . '<p><strong>Mã đơn:</strong> ' . $esc($maDon) . '<br>'
        . '<strong>Nhận phòng:</strong> ' . $esc($checkinVn) . ' &rarr; <strong>Trả phòng:</strong> ' . $esc($checkoutVn) . '<br>'
        . '<strong>Tổng tiền:</strong> ' . $esc($tongTienFmt) . '</p>'
        . '<p style="margin-top:18px;"><a href="' . $esc($portalUrl) . '" style="display:inline-block;padding:10px 18px;background:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Mở trang quản lý đơn đặt phòng</a></p>'
        . '</div>';
    $textBody = "BookingOne – Thông báo đối tác\n"
        . "Xin chào {$toName},\n"
        . "{$lead}\n"
        . "Mã đơn: {$maDon}\n"
        . "Nhận phòng: {$checkinVn} -> Trả phòng: {$checkoutVn}\n"
        . "Tổng tiền: {$tongTienFmt}\n"
        . "Quản lý đơn tại: {$portalUrl}";

    // Atomic INSERT IGNORE claim TRƯỚC khi gửi SMTP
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
 * Gửi email chào mừng khi khách hàng đăng ký tài khoản mới.
 */
function sendRegistrationWelcomeEmail(string $toEmail, string $toName, ?callable $transportFn = null): array
{
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_recipient'];
    }
    if ($transportFn === null && !isSmtpConfigured()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_configured'];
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
    $sender   = $transportFn ?? 'smtpSendRawEmail';
    return $sender($toEmail, $toName, $subject, $htmlBody, $textBody);
}

/**
 * [BC172] Gửi email hướng dẫn thiết lập mật khẩu & kích hoạt cổng Đối tác khi Admin phê duyệt hồ sơ hợp tác.
 * Tuyệt đối không chứa hay ghi log mật khẩu dạng văn bản thuần.
 */
function sendPartnerOnboardingApprovedEmail(
    string $toEmail,
    string $toName,
    string $hotelName,
    string $maHoSo,
    ?string $setupPasswordUrl = null,
    ?callable $transportFn = null
): array {
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'invalid_recipient'];
    }
    if ($transportFn === null && !isSmtpConfigured()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'not_configured'];
    }

    $esc       = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $baseUrl   = boGetSafeEmailBaseUrl();
    $portalUrl = $baseUrl . 'admin/index.php';
    $loginUrl  = $baseUrl . 'dang-nhap.php';

    $subject = "[BookingOne Đối tác] Hồ sơ {$maHoSo} đã được phê duyệt – {$hotelName}";
    if ($setupPasswordUrl !== null && $setupPasswordUrl !== '') {
        $ctaBlockHtml = '<p>Tài khoản Quản trị Khách sạn (<code>hotel_admin</code>) của bạn đã được khởi tạo và phân công quản lý <strong>' . $esc($hotelName) . '</strong>. Vui lòng nhấn vào liên kết bảo mật dưới đây (hiệu lực <strong>24 giờ</strong>, dùng 1 lần) để tự thiết lập mật khẩu đăng nhập:</p>'
            . '<p style="margin:20px 0;"><a href="' . $esc($setupPasswordUrl) . '" style="display:inline-block;padding:12px 22px;background:#0194f3;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Thiết lập mật khẩu đối tác</a></p>'
            . '<p style="font-size:12.5px;color:#64748b;">Nếu nút trên không hoạt động, hãy sao chép liên kết sau vào trình duyệt: ' . $esc($setupPasswordUrl) . '</p>';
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

    $sender = $transportFn ?? 'smtpSendRawEmail';
    return $sender($toEmail, $toName, $subject, $htmlBody, $textBody);
}
