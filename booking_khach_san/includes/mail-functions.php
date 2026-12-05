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
        fwrite($fp, $command . "\r\n");
    }
    $resp = smtpReadResponse($fp);
    if (!in_array($resp['code'], $expectedCodes, true)) {
        return ['ok' => false, 'error' => sprintf('SMTP error (%d): %s', $resp['code'], $resp['text'])];
    }
    return ['ok' => true, 'resp' => $resp];
}

/**
 * Gửi email MIME UTF-8 qua giao thức SMTP (hỗ trợ TLS/STARTTLS, SSL, hoặc plain local test SMTP).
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
        return ['ok' => false, 'reason' => 'connect_failed', 'error' => 'Không thể kết nối SMTP server: ' . ($errstr !== '' ? $errstr : ('errno ' . $errno))];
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
                return ['ok' => false, 'reason' => 'tls_failed', 'error' => 'Không thể thiết lập kết nối STARTTLS với SMTP server.'];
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
                return ['ok' => false, 'reason' => 'auth_failed', 'error' => 'Xác thực SMTP thất bại (kiểm tra SMTP_USERNAME / SMTP_PASSWORD).'];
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
        fwrite($fp, $rawMessage . "\r\n.\r\n");

        $r = smtpExpect($fp, '', [250]);
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);

        return $r['ok'] ? ['ok' => true] : $r;
    } catch (Throwable $e) {
        if (is_resource($fp)) {
            fclose($fp);
        }
        return ['ok' => false, 'reason' => 'smtp_exception', 'error' => substr($e->getMessage(), 0, 400)];
    }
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
    $soPhong   = max(1, (int)($phong['So_Phong'] ?? 1));
    $checkin   = date('d/m/Y', strtotime((string)$dp['Ngay_Nhan_Phong']));
    $checkout  = date('d/m/Y', strtotime((string)$dp['Ngay_Tra_Phong']));
    $soDem     = max(1, (int)$dp['So_Dem']);

    $fmtMoney = static fn(float $v): string => number_format($v, 0, ',', '.') . ' ₫';

    if ($emailType === 'payment_full') {
        $subject  = "[BookingOne] Đã thanh toán thành công đơn {$maDon}";
        $headline = 'Đã thanh toán thành công!';
        $leadText = 'Khoản thanh toán cho đơn đặt phòng của bạn đã được xác nhận đầy đủ trên hệ thống.';
        $badgeBg  = '#dcfce7';
        $badgeFg  = '#166534';
    } elseif ($emailType === 'payment_deposit') {
        $subject  = "[BookingOne] Đã xác nhận đặt cọc 30% đơn {$maDon}";
        $headline = 'Đã xác nhận đặt cọc 30%!';
        $leadText = 'Khoản đặt cọc 30% của bạn đã được xác nhận. Phần còn lại sẽ thanh toán theo hướng dẫn của đơn đặt phòng.';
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

    $tamTinh  = (float)($dp['Tam_Tinh'] ?? 0);
    $giamGia  = (float)($dp['So_Tien_Giam'] ?? 0);
    $maGdPay  = ($thanhToan && ($thanhToan['Trang_Thai'] ?? '') === 'thanh_cong') ? trim((string)($thanhToan['Ma_Giao_Dich'] ?? '')) : '';

    $invoiceExtraHtml = '';
    $invoiceExtraText = [];
    if ($tamTinh > 0) {
        $invoiceExtraHtml .= '<tr><td style="padding:10px 14px;font-size:13px;color:#64748b;border-bottom:1px solid #e2e8f0;">Tạm tính phòng &amp; dịch vụ</td><td style="padding:10px 14px;font-size:13px;color:#0f172a;text-align:right;border-bottom:1px solid #e2e8f0;">' . $esc($fmtMoney($tamTinh)) . '</td></tr>';
        $invoiceExtraText[] = 'Tạm tính: ' . $fmtMoney($tamTinh);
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
 * Gửi email xác nhận đặt phòng hoặc cập nhật thanh toán (chống gửi trùng, an toàn khi SMTP lỗi).
 */
function sendBookingConfirmationEmail(PDO $db, int $bookingId, string $emailType = 'booking_created', string $dedupSuffix = '', ?callable $transportFn = null): array
{
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking_id', 'error' => 'Mã đặt phòng không hợp lệ.'];
    }
    if (!in_array($emailType, ['booking_created', 'payment_deposit', 'payment_full', 'hotel_confirmed', 'hotel_rejected', 'booking_cancelled', 'refund_updated'], true)) {
        $emailType = 'booking_created';
    }

    $dedupKey = $emailType . ':' . $bookingId . ($dedupSuffix !== '' ? ':' . $dedupSuffix : '');

    try {
        $stCheck = $db->prepare('SELECT Trang_Thai FROM EMAIL_LOG WHERE Khoa_Chong_Trung = :k LIMIT 1');
        $stCheck->execute([':k' => $dedupKey]);
        if ($stCheck->fetchColumn() === 'sent') {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_sent'];
        }
    } catch (Throwable $e) {
        // Tiếp tục nếu chưa có log
    }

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

    try {
        $stCheck = $db->prepare('SELECT Trang_Thai FROM EMAIL_LOG WHERE Khoa_Chong_Trung = :k LIMIT 1');
        $stCheck->execute([':k' => $dedupKey]);
        if ($stCheck->fetchColumn() === 'sent') {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_sent'];
        }
    } catch (Throwable $e) {}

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

    $toEmail = trim((string)$row['Email_Doi_Tac']);
    $toName  = trim((string)($row['Ten_Nguoi_Dai_Dien'] ?: $row['Ten_Doi_Tac']));
    $maDon   = (string)$row['Ma_Don_Dat_Phong'];
    $tenKS   = (string)$row['Ten_Khach_San'];
    $subject = ($eventType === 'booking_cancelled')
        ? "[BookingOne Đối tác] Đơn {$maDon} tại {$tenKS} đã bị hủy"
        : "[BookingOne Đối tác] Có đơn đặt phòng mới {$maDon} tại {$tenKS}";
    $lead = ($eventType === 'booking_cancelled')
        ? "Đơn đặt phòng {$maDon} tại {$tenKS} vừa được hủy trên hệ thống."
        : "Khách sạn {$tenKS} vừa nhận được đơn đặt phòng mới {$maDon}. Vui lòng kiểm tra và xác nhận trong trang quản lý đối tác.";
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:580px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:10px;">'
        . '<h2 style="color:#0194f3;margin-top:0;">BookingOne – Thông báo đối tác</h2>'
        . '<p>Xin chào <strong>' . $esc($toName) . '</strong>,</p>'
        . '<p>' . $esc($lead) . '</p>'
        . '<p><strong>Mã đơn:</strong> ' . $esc($maDon) . '<br>'
        . '<strong>Nhận phòng:</strong> ' . $esc((string)$row['Ngay_Nhan_Phong']) . ' &rarr; <strong>Trả phòng:</strong> ' . $esc((string)$row['Ngay_Tra_Phong']) . '<br>'
        . '<strong>Tổng tiền:</strong> ' . number_format((float)$row['Tong_Tien'], 0, ',', '.') . ' ₫</p>'
        . '</div>';
    $textBody = "BookingOne Doi tac\nXin chao {$toName},\n{$lead}\nMa don: {$maDon}";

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
    $subject  = '[BookingOne] Chào mừng bạn đăng ký tài khoản thành công';
    $htmlBody = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:10px;">'
        . '<h2 style="color:#0194f3;margin-top:0;">Chào mừng đến với BookingOne!</h2>'
        . '<p>Xin chào <strong>' . $esc($toName) . '</strong>,</p>'
        . '<p>Tài khoản của bạn đã được tạo thành công trên hệ thống BookingOne. Bạn có thể đăng nhập để đặt phòng khách sạn, quản lý đơn hàng và lưu điểm đến yêu thích.</p>'
        . '</div>';
    $textBody = "Chao mung {$toName} den voi BookingOne! Tai khoan cua ban da duoc tao thanh cong.";
    $sender   = $transportFn ?? 'smtpSendRawEmail';
    return $sender($toEmail, $toName, $subject, $htmlBody, $textBody);
}
