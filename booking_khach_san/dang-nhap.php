<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-oauth.php';

if (isLoggedIn()) {
    if (function_exists('isForcePasswordChangeRequired') && isForcePasswordChangeRequired()) {
        header('Location: ' . BASE_URL . 'ho-so.php?force_pw=1');
        exit;
    }
    header('Location: ' . BASE_URL . ((isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php'));
    exit;
}

$redirect  = trim($_GET['redirect'] ?? '');
$error     = '';
$success   = isset($_GET['registered']) ? 'Đăng ký thành công! Vui lòng đăng nhập.' : '';
$activeTab = (($_GET['tab'] ?? '') === 'otp') ? 'otp' : 'password';
$otpEmail  = trim((string)($_POST['otp_email'] ?? ($_SESSION['bo_otp_login_email'] ?? '')));

if (isset($_GET['expired']) && $_GET['expired'] === '1') {
    $error = 'Phiên đăng nhập đã hết hạn do không hoạt động. Vui lòng đăng nhập lại.';
}

if (!empty($_SESSION['oauth_flash_error'])) {
    $error = (string)$_SESSION['oauth_flash_error'];
    unset($_SESSION['oauth_flash_error']);
} elseif (!empty($_GET['oauth_error'])) {
    $oauthErrMap = [
        'not_configured' => 'Tính năng đăng nhập bằng Google hiện tạm bảo trì. Vui lòng đăng nhập bằng Email hoặc mã OTP.',
        'cancelled'      => 'Bạn đã hủy đăng nhập bằng Google.',
        'invalid_state'  => 'Phiên xác thực Google đã hết hạn hoặc không hợp lệ. Vui lòng thử lại.',
        'token_exchange' => 'Không thể kết nối xác thực với Google. Vui lòng thử lại.',
        'verify_failed'  => 'Không thể xác minh tài khoản Google. Vui lòng thử lại.',
        'account_locked' => 'Tài khoản đã bị khóa hoặc tạm ngưng.',
    ];
    $code = (string)$_GET['oauth_error'];
    $error = $oauthErrMap[$code] ?? 'Đăng nhập bằng Google thất bại. Vui lòng thử lại.';
}

$pendingGoogleLink = $_SESSION['pending_google_link'] ?? null;
if (is_array($pendingGoogleLink) && time() > (int)($pendingGoogleLink['expires'] ?? 0)) {
    unset($_SESSION['pending_google_link']);
    $pendingGoogleLink = null;
}

$hasForcePwColumn = static function (PDO $db): bool {
    try {
        $st = $db->query("SHOW COLUMNS FROM NGUOIDUNG LIKE 'Bat_Buoc_Doi_Mat_Khau'");
        return (bool)$st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
};

$hasEmailOtpTable = static function (PDO $db): bool {
    try {
        $st = $db->query("SHOW TABLES LIKE 'EMAIL_OTP_CODES'");
        return (bool)$st->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        return false;
    }
};

$redirectAfterAuthSuccess = static function (array $user, string $redirect): void {
    // [BC172W4 / WR-AUTH-004] Forced temporary password change on first login
    if ((int)($user['Bat_Buoc_Doi_Mat_Khau'] ?? 0) === 1) {
        header('Location: ' . BASE_URL . 'ho-so.php?force_pw=1');
        exit;
    }
    if (isAdmin() || isOperator() || isHotelAdmin()) {
        $dest = (!empty($redirect) && boIsSafeLocalRedirect($redirect, true)) ? $redirect : (BASE_URL . 'admin/index.php');
        header('Location: ' . $dest);
        exit;
    } elseif (!empty($redirect) && boIsSafeLocalRedirect($redirect, false) && !boIsSafeLocalRedirect($redirect, true)) {
        header('Location: ' . $redirect);
        exit;
    }
    header('Location: ' . BASE_URL . 'index.php');
    exit;
};

$postAction = (string)($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction === 'cancel_google_link') {
    if (verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        unset($_SESSION['pending_google_link']);
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction === 'confirm_google_link') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng thử lại.';
    } else {
        $clientIp    = boGetClientIp();
        $targetEmail = strtolower(trim((string)($pendingGoogleLink['email'] ?? '')));
        $rlLink      = boRateLimitCheck('login_google_link', $clientIp . '|' . $targetEmail, 10, 300);

        $linkPassword = (string)($_POST['link_password'] ?? '');
        if (!$rlLink['allowed']) {
            http_response_code(429);
            header('Retry-After: ' . (int)$rlLink['retry_after']);
            $waitMin = max(1, (int)ceil(((int)$rlLink['retry_after']) / 60));
            $dbAudit = null;
            try {
                $dbAudit = (new Database())->getConnection(true);
            } catch (Throwable $e) {
                $dbAudit = null;
            }
            boLogSecurityAudit($dbAudit, 'login_rate_limited', 'warning', null, null, 'Khóa tạm liên kết Google do quá 10 lần/5 phút cho ' . boMaskEmailForAudit($targetEmail));
            $error = "Bạn đã thử quá nhiều lần. Vui lòng thử lại sau khoảng {$waitMin} phút.";
        } elseif ($linkPassword === '') {
            $error = 'Vui lòng nhập mật khẩu tài khoản hiện tại để xác nhận liên kết.';
        } elseif (isTestLocalLoginBlocked((string)($pendingGoogleLink['email'] ?? ''))) {
            unset($_SESSION['pending_google_link']);
            $pendingGoogleLink = null;
            http_response_code(403);
            $error = 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.';
        } else {
            $db = (new Database())->getConnection();
            $linkRes = confirmGoogleAccountLinkWithPassword($db, $linkPassword);
            if (!empty($linkRes['ok'])) {
                boRateLimitReset('login_google_link', $clientIp . '|' . $targetEmail);
                $_SESSION['bo_last_activity'] = time();
                $loggedUid  = currentUserId();
                $loggedRole = currentUserRole();
                $forcePwFlag = 0;
                if ($loggedUid > 0) {
                    try {
                        $db->prepare("UPDATE NGUOIDUNG SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = :uid")
                           ->execute([':uid' => $loggedUid]);
                    } catch (Throwable $e) {
                        // Safe if Lan_Dang_Nhap_Cuoi column is not yet present
                    }
                    if ($hasForcePwColumn($db)) {
                        try {
                            $stFp = $db->prepare("SELECT Bat_Buoc_Doi_Mat_Khau FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1");
                            $stFp->execute([':uid' => $loggedUid]);
                            $forcePwFlag = (int)$stFp->fetchColumn();
                        } catch (Throwable $e) {
                            $forcePwFlag = 0;
                        }
                    }
                }
                boLogSecurityAudit($db, 'login_google_link_success', 'info', $loggedUid > 0 ? $loggedUid : null, $loggedRole !== '' ? $loggedRole : null, 'Liên kết & đăng nhập Google thành công cho ' . boMaskEmailForAudit($targetEmail));
                $redirectAfterAuthSuccess(['Bat_Buoc_Doi_Mat_Khau' => $forcePwFlag], $redirect);
            }
            boLogSecurityAudit($db, 'login_google_link_failed', 'warning', null, null, 'Xác nhận mật khẩu liên kết Google thất bại cho ' . boMaskEmailForAudit($targetEmail));
            $error = (string)($linkRes['message'] ?? 'Không thể liên kết tài khoản Google.');
            $pendingGoogleLink = $_SESSION['pending_google_link'] ?? null;
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction === 'send_email_otp') {
    // [BC172W4 / WR-AUTH-003] Send 6-digit Email OTP login code
    $activeTab = 'otp';
    $otpEmail  = strtolower(trim((string)($_POST['otp_email'] ?? '')));

    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } elseif ($otpEmail === '' || !filter_var($otpEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Vui lòng nhập địa chỉ email hợp lệ để nhận mã OTP.';
    } else {
        $clientIp = boGetClientIp();
        $rlSend   = boRateLimitCheck('login_otp_send', $clientIp . '|' . $otpEmail, 5, 600);
        $rlSendIp = $rlSend['allowed'] ? boRateLimitCheck('login_otp_send_ip', $clientIp, 15, 600) : $rlSend;

        if (!$rlSend['allowed'] || !$rlSendIp['allowed']) {
            $retrySec = max((int)$rlSend['retry_after'], (int)$rlSendIp['retry_after'], 1);
            $waitMin  = max(1, (int)ceil($retrySec / 60));
            http_response_code(429);
            header('Retry-After: ' . $retrySec);
            $dbAudit = null;
            try {
                $dbAudit = (new Database())->getConnection(true);
            } catch (Throwable $e) {
                $dbAudit = null;
            }
            boLogSecurityAudit(
                $dbAudit,
                'login_otp_rate_limited',
                'warning',
                null,
                null,
                'Tạm khóa gửi mã OTP đăng nhập do vượt quá giới hạn cho ' . boMaskEmailForAudit($otpEmail) . " (retry_after={$retrySec}s)"
            );
            $error = "Bạn đã yêu cầu mã OTP quá nhiều lần. Vui lòng thử lại sau khoảng {$waitMin} phút.";
        } else {
            $_SESSION['bo_otp_login_email'] = $otpEmail;
            $db = (new Database())->getConnection();
            if (!$hasEmailOtpTable($db)) {
                $error = 'Tính năng đăng nhập bằng mã OTP Email tạm thời chưa sẵn sàng. Vui lòng đăng nhập bằng mật khẩu.';
            } else {
                // Generic anti-enumeration message regardless of whether email exists or is active
                $genericMsg = 'Nếu địa chỉ email đã đăng ký và đang hoạt động trên hệ thống, mã OTP 6 chữ số (hiệu lực 5 phút) đã được gửi tới hộp thư của bạn.';

                $stUser = $db->prepare("SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Trang_Thai FROM NGUOIDUNG WHERE LOWER(Email) = :e LIMIT 1");
                $stUser->execute([':e' => $otpEmail]);
                $otpUser = $stUser->fetch(PDO::FETCH_ASSOC);

                if ($otpUser && ($otpUser['Trang_Thai'] ?? '') === 'active' && !isTestLocalLoginBlocked((string)$otpUser['Email'])) {
                    try {
                        // Invalidate prior unused OTPs for this email
                        $db->prepare("UPDATE EMAIL_OTP_CODES SET Da_Su_Dung = 1 WHERE LOWER(Email) = :e AND Da_Su_Dung = 0")
                           ->execute([':e' => $otpEmail]);

                        $otpCode = (string)random_int(100000, 999999);
                        $otpHash = password_hash($otpCode, PASSWORD_DEFAULT);

                        $db->prepare("
                            INSERT INTO EMAIL_OTP_CODES (Ma_Nguoi_Dung, Email, Ma_Hash, Het_Han, Da_Su_Dung, So_Lan_Thu, Ngay_Tao)
                            VALUES (:uid, :em, :hash, DATE_ADD(NOW(), INTERVAL 5 MINUTE), 0, 0, NOW())
                        ")->execute([
                            ':uid'  => (int)$otpUser['Ma_Nguoi_Dung'],
                            ':em'   => $otpEmail,
                            ':hash' => $otpHash,
                        ]);

                        require_once __DIR__ . '/includes/mail-functions.php';
                        $safeName  = htmlspecialchars((string)$otpUser['Ho_Ten'], ENT_QUOTES, 'UTF-8');
                        $safeCode  = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
                        $subject   = '[BookingOne] Mã xác thực OTP đăng nhập (hiệu lực 5 phút)';
                        $htmlBody  = '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"></head>'
                            . '<body style="margin:0;padding:20px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#1e293b;">'
                            . '<div style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:12px;border:1px solid #e2e8f0;overflow:hidden;">'
                            . '<div style="background:#0064D2;padding:18px 22px;color:#ffffff;font-size:18px;font-weight:700;">BookingOne – Xác thực đăng nhập OTP</div>'
                            . '<div style="padding:22px;">'
                            . '<p style="margin:0 0 12px;font-size:14px;">Xin chào <strong>' . $safeName . '</strong>,</p>'
                            . '<p style="margin:0 0 16px;font-size:14px;color:#475569;">Bạn vừa yêu cầu mã đăng nhập một lần (OTP) qua Email cho tài khoản BookingOne. Vui lòng nhập mã 6 chữ số bên dưới:</p>'
                            . '<div style="text-align:center;margin:18px 0;padding:14px;background:#f0f9ff;border:1.5px dashed #0284c7;border-radius:10px;font-size:30px;font-weight:800;letter-spacing:8px;color:#0369a1;font-family:monospace;">' . $safeCode . '</div>'
                            . '<p style="margin:0 0 8px;font-size:13px;color:#64748b;">• Mã có hiệu lực trong <strong>5 phút</strong>, chỉ sử dụng <strong>1 lần</strong> và tối đa 5 lần nhập sai.</p>'
                            . '<p style="margin:0;font-size:13px;color:#64748b;">• Nếu bạn không thực hiện yêu cầu này, hãy bỏ qua email và không chia sẻ mã cho bất kỳ ai.</p>'
                            . '</div></div></body></html>';
                        $textBody  = "BookingOne - Ma xac thuc OTP dang nhap\n"
                            . "Xin chao {$otpUser['Ho_Ten']},\n"
                            . "Ma OTP 6 chu so cua ban la: {$otpCode}\n"
                            . "Ma co hieu luc trong 5 phut va chi su dung 1 lan. Khong chia se ma nay cho bat ky ai.";

                        $mailRes = smtpSendRawEmail((string)$otpUser['Email'], (string)$otpUser['Ho_Ten'], $subject, $htmlBody, $textBody);
                        if (!empty($mailRes['ok'])) {
                            boLogSecurityAudit(
                                $db,
                                'login_otp_sent',
                                'info',
                                (int)$otpUser['Ma_Nguoi_Dung'],
                                (string)$otpUser['Vai_Tro'],
                                'Đã phát hành và gửi mã OTP Email cho ' . boMaskEmailForAudit($otpEmail)
                            );
                        } else {
                            boLogSecurityAudit(
                                $db,
                                'login_otp_send_failed',
                                'warning',
                                (int)$otpUser['Ma_Nguoi_Dung'],
                                (string)$otpUser['Vai_Tro'],
                                'Phát hành OTP nhưng gửi SMTP thất bại (' . (string)($mailRes['reason'] ?? 'smtp_error') . ') cho ' . boMaskEmailForAudit($otpEmail)
                            );
                        }
                    } catch (Throwable $otpEx) {
                        boLogSecurityAudit($db, 'login_otp_error', 'warning', null, null, 'Lỗi tạo mã OTP cho ' . boMaskEmailForAudit($otpEmail));
                    }
                } else {
                    boLogSecurityAudit(
                        $db,
                        'login_otp_send_ignored',
                        'info',
                        $otpUser ? (int)$otpUser['Ma_Nguoi_Dung'] : null,
                        $otpUser ? (string)$otpUser['Vai_Tro'] : null,
                        'Yêu cầu OTP bị bỏ qua (không tồn tại/bị khóa/chặn policy) cho ' . boMaskEmailForAudit($otpEmail)
                    );
                }

                $success = $genericMsg;
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $postAction === 'verify_email_otp') {
    // [BC172W4 / WR-AUTH-003] Verify 6-digit Email OTP & log in safely
    $activeTab = 'otp';
    $otpEmail  = strtolower(trim((string)($_POST['otp_email'] ?? ($_SESSION['bo_otp_login_email'] ?? ''))));
    $otpInput  = preg_replace('/\s+/', '', trim((string)($_POST['otp_code'] ?? '')));

    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } elseif ($otpEmail === '' || !filter_var($otpEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Vui lòng nhập địa chỉ email hợp lệ.';
    } elseif (!preg_match('/^\d{6}$/', (string)$otpInput)) {
        $error = 'Mã OTP phải gồm đúng 6 chữ số.';
    } else {
        $_SESSION['bo_otp_login_email'] = $otpEmail;
        $clientIp = boGetClientIp();
        $rlVerify = boRateLimitCheck('login_otp_verify', $clientIp . '|' . $otpEmail, 10, 600);

        if (!$rlVerify['allowed']) {
            $retrySec = max((int)$rlVerify['retry_after'], 1);
            $waitMin  = max(1, (int)ceil($retrySec / 60));
            http_response_code(429);
            header('Retry-After: ' . $retrySec);
            $dbAudit = null;
            try {
                $dbAudit = (new Database())->getConnection(true);
            } catch (Throwable $e) {
                $dbAudit = null;
            }
            boLogSecurityAudit(
                $dbAudit,
                'login_otp_verify_rate_limited',
                'warning',
                null,
                null,
                'Tạm khóa xác thực OTP do vượt quá 10 lần/10 phút cho ' . boMaskEmailForAudit($otpEmail) . " (retry_after={$retrySec}s)"
            );
            $error = "Bạn đã xác thực OTP sai quá nhiều lần. Vui lòng thử lại sau khoảng {$waitMin} phút.";
        } else {
            $db = (new Database())->getConnection();
            if (!$hasEmailOtpTable($db)) {
                $error = 'Tính năng đăng nhập bằng mã OTP Email tạm thời chưa sẵn sàng.';
            } else {
                $stOtp = $db->prepare("
                    SELECT Ma_OTP, Ma_Nguoi_Dung, Email, Ma_Hash, Het_Han, Da_Su_Dung, So_Lan_Thu,
                           (Het_Han >= NOW()) AS is_not_expired
                    FROM EMAIL_OTP_CODES
                    WHERE LOWER(Email) = :e AND Da_Su_Dung = 0
                    ORDER BY Ma_OTP DESC
                    LIMIT 1
                ");
                $stOtp->execute([':e' => $otpEmail]);
                $otpRow = $stOtp->fetch(PDO::FETCH_ASSOC);

                if (!$otpRow) {
                    boLogSecurityAudit($db, 'login_otp_failed', 'warning', null, null, 'Không có mã OTP khả dụng cho ' . boMaskEmailForAudit($otpEmail));
                    $error = 'Mã OTP không hợp lệ hoặc đã hết hạn. Vui lòng kiểm tra lại hoặc yêu cầu gửi mã mới.';
                } elseif ((int)$otpRow['is_not_expired'] !== 1) {
                    $db->prepare("UPDATE EMAIL_OTP_CODES SET Da_Su_Dung = 1 WHERE Ma_OTP = :id")->execute([':id' => (int)$otpRow['Ma_OTP']]);
                    boLogSecurityAudit($db, 'login_otp_expired', 'warning', (int)$otpRow['Ma_Nguoi_Dung'], null, 'Mã OTP đã hết hạn cho ' . boMaskEmailForAudit($otpEmail));
                    $error = 'Mã OTP đã hết hạn (quá 5 phút). Vui lòng yêu cầu gửi mã mới.';
                } elseif ((int)$otpRow['So_Lan_Thu'] >= 5) {
                    $db->prepare("UPDATE EMAIL_OTP_CODES SET Da_Su_Dung = 1 WHERE Ma_OTP = :id")->execute([':id' => (int)$otpRow['Ma_OTP']]);
                    boLogSecurityAudit($db, 'login_otp_max_attempts', 'warning', (int)$otpRow['Ma_Nguoi_Dung'], null, 'Mã OTP vượt quá 5 lần nhập sai cho ' . boMaskEmailForAudit($otpEmail));
                    $error = 'Mã OTP đã bị vô hiệu hóa do nhập sai quá 5 lần. Vui lòng yêu cầu gửi mã mới.';
                } elseif (!password_verify((string)$otpInput, (string)$otpRow['Ma_Hash'])) {
                    $db->prepare("
                        UPDATE EMAIL_OTP_CODES
                        SET Da_Su_Dung = IF(So_Lan_Thu + 1 >= 5, 1, 0),
                            So_Lan_Thu = So_Lan_Thu + 1
                        WHERE Ma_OTP = :id AND Da_Su_Dung = 0
                    ")->execute([':id' => (int)$otpRow['Ma_OTP']]);
                    $newAttempts = (int)$otpRow['So_Lan_Thu'] + 1;
                    boLogSecurityAudit($db, 'login_otp_failed', 'warning', (int)$otpRow['Ma_Nguoi_Dung'], null, 'Nhập sai mã OTP lần ' . $newAttempts . '/5 cho ' . boMaskEmailForAudit($otpEmail));
                    $error = ($newAttempts >= 5)
                        ? 'Bạn đã nhập sai mã OTP 5 lần. Mã này đã bị vô hiệu hóa, vui lòng yêu cầu gửi mã mới.'
                        : 'Mã OTP không đúng (còn ' . (5 - $newAttempts) . ' lần thử).';
                } else {
                    // Atomic single-use consumption prevents concurrent replay
                    $stConsume = $db->prepare("
                        UPDATE EMAIL_OTP_CODES
                        SET Da_Su_Dung = 1
                        WHERE Ma_OTP = :id AND Da_Su_Dung = 0 AND Het_Han >= NOW() AND So_Lan_Thu < 5
                    ");
                    $stConsume->execute([':id' => (int)$otpRow['Ma_OTP']]);

                    if ($stConsume->rowCount() !== 1) {
                        $error = 'Mã OTP đã được sử dụng hoặc hết hạn. Vui lòng yêu cầu gửi mã mới.';
                    } else {
                        $forceColSql = $hasForcePwColumn($db) ? ', Bat_Buoc_Doi_Mat_Khau' : '';
                        $stUser = $db->prepare("SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Mat_Khau_Hash, Vai_Tro, Trang_Thai{$forceColSql} FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1");
                        $stUser->execute([':uid' => (int)$otpRow['Ma_Nguoi_Dung']]);
                        $user = $stUser->fetch(PDO::FETCH_ASSOC);

                        if (!$user || ($user['Trang_Thai'] ?? '') !== 'active') {
                            boLogSecurityAudit($db, 'login_blocked_inactive', 'warning', $user ? (int)$user['Ma_Nguoi_Dung'] : null, $user ? (string)$user['Vai_Tro'] : null, 'Tài khoản bị khóa khi đăng nhập OTP: ' . boMaskEmailForAudit($otpEmail));
                            $error = 'Tài khoản đã bị khóa hoặc không còn hoạt động. Vui lòng liên hệ hỗ trợ.';
                        } elseif (isTestLocalLoginBlocked((string)$user['Email'])) {
                            http_response_code(403);
                            boLogSecurityAudit($db, 'login_blocked_test_local', 'warning', (int)$user['Ma_Nguoi_Dung'], (string)$user['Vai_Tro'], 'Chặn đăng nhập OTP tài khoản @test.local ở chế độ Production.');
                            $error = 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.';
                        } else {
                            // loginUser() enforces session_regenerate_id(true), AuthPwdFp, and CSRF rotation
                            loginUser($user);
                            if (!isLoggedIn()) {
                                http_response_code(403);
                                boLogSecurityAudit($db, 'login_policy_denied', 'warning', (int)$user['Ma_Nguoi_Dung'], (string)$user['Vai_Tro'], 'Từ chối khởi tạo phiên đăng nhập OTP theo chính sách bảo mật.');
                                $error = 'Không thể khởi tạo phiên đăng nhập theo chính sách bảo mật hiện hành.';
                            } else {
                                boRateLimitReset('login_otp_verify', $clientIp . '|' . $otpEmail);
                                boRateLimitReset('login_otp_send', $clientIp . '|' . $otpEmail);
                                unset($_SESSION['bo_otp_login_email']);
                                $_SESSION['bo_last_activity'] = time();

                                try {
                                    $db->prepare("UPDATE NGUOIDUNG SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = :uid")
                                       ->execute([':uid' => (int)$user['Ma_Nguoi_Dung']]);
                                } catch (Throwable $lastLoginErr) {
                                    // Safe if Lan_Dang_Nhap_Cuoi column has not yet been migrated
                                }

                                boLogSecurityAudit(
                                    $db,
                                    'login_otp_success',
                                    'info',
                                    (int)$user['Ma_Nguoi_Dung'],
                                    (string)$user['Vai_Tro'],
                                    'Đăng nhập thành công bằng mã OTP Email: ' . boMaskEmailForAudit((string)$user['Email'])
                                );

                                $redirectAfterAuthSuccess($user, $redirect);
                            }
                        }
                    }
                }
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginInput  = trim((string)($_POST['email'] ?? ($_POST['username'] ?? ($_POST['login_identifier'] ?? ''))));
    $rawPassword = (string)($_POST['password'] ?? '');
    $password    = $rawPassword;
    $ident       = boNormalizeLoginIdentifier($loginInput);

    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } elseif ($loginInput === '' || $password === '') {
        $error = 'Vui lòng nhập đầy đủ email / tên đăng nhập và mật khẩu.';
    } elseif (empty($ident['valid'])) {
        $error = 'Email hoặc tên đăng nhập không hợp lệ (tên đăng nhập gồm 3–60 ký tự: chữ, số, ., _, -).';
    } else {
        $clientIp   = boGetClientIp();
        $identKey   = (string)$ident['key'];
        $maskedId   = boMaskLoginIdentifierForAudit($identKey);
        $rlPerAcct  = boRateLimitCheck('login', $clientIp . '|' . $identKey, 10, 300);
        $rlPerIp    = $rlPerAcct['allowed'] ? boRateLimitCheck('login_ip', $clientIp, 30, 300) : $rlPerAcct;

        if (!$rlPerAcct['allowed'] || !$rlPerIp['allowed']) {
            $retrySec = max((int)$rlPerAcct['retry_after'], (int)$rlPerIp['retry_after'], 1);
            $waitMin  = max(1, (int)ceil($retrySec / 60));
            http_response_code(429);
            header('Retry-After: ' . $retrySec);
            $dbAudit = null;
            try {
                $dbAudit = (new Database())->getConnection(true);
            } catch (Throwable $e) {
                $dbAudit = null;
            }
            boLogSecurityAudit(
                $dbAudit,
                'login_rate_limited',
                'warning',
                null,
                null,
                'Tạm khóa đăng nhập do vượt quá số lần thử cho ' . $maskedId . " (retry_after={$retrySec}s)"
            );
            $error = "Bạn đã đăng nhập sai quá nhiều lần. Vui lòng thử lại sau khoảng {$waitMin} phút.";
        } else {
            $db   = (new Database())->getConnection();
            $user = boFindUserByEmailOrUsername($db, (string)$ident['value'], true);

            $passwordMatches = false;
            if ($user) {
                $storedHash = (string)($user['Mat_Khau_Hash'] ?? '');
                $passwordMatches = verifyPassword($password, $storedHash)
                    || (trim($password) !== $password && trim($password) !== '' && verifyPassword(trim($password), $storedHash));
            }

            if (!$user || !$passwordMatches) {
                boLogSecurityAudit(
                    $db,
                    'login_failed',
                    'warning',
                    $user ? (int)$user['Ma_Nguoi_Dung'] : null,
                    $user ? (string)$user['Vai_Tro'] : null,
                    'Đăng nhập thất bại (' . (string)$ident['type'] . ') cho ' . $maskedId
                );
                $error = 'Email / tên đăng nhập hoặc mật khẩu không đúng.';
            } elseif (($user['Trang_Thai'] ?? '') !== 'active') {
                boLogSecurityAudit(
                    $db,
                    'login_blocked_inactive',
                    'warning',
                    (int)$user['Ma_Nguoi_Dung'],
                    (string)$user['Vai_Tro'],
                    'Tài khoản đã bị khóa thử đăng nhập: ' . $maskedId
                );
                $error = 'Tài khoản đã bị khóa. Vui lòng liên hệ hỗ trợ.';
            } elseif (isTestLocalLoginBlocked((string)$user['Email'])) {
                http_response_code(403);
                boLogSecurityAudit(
                    $db,
                    'login_blocked_test_local',
                    'warning',
                    (int)$user['Ma_Nguoi_Dung'],
                    (string)$user['Vai_Tro'],
                    'Chặn đăng nhập tài khoản @test.local ở chế độ Production.'
                );
                $error = 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.';
            } else {
                loginUser($user);
                if (!isLoggedIn()) {
                    http_response_code(403);
                    boLogSecurityAudit(
                        $db,
                        'login_policy_denied',
                        'warning',
                        (int)$user['Ma_Nguoi_Dung'],
                        (string)$user['Vai_Tro'],
                        'Từ chối khởi tạo phiên đăng nhập theo chính sách bảo mật.'
                    );
                    $error = 'Không thể khởi tạo phiên đăng nhập theo chính sách bảo mật hiện hành.';
                } else {
                    boRateLimitReset('login', $clientIp . '|' . $identKey);
                    $_SESSION['bo_last_activity'] = time();

                    try {
                        $db->prepare("UPDATE NGUOIDUNG SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = :uid")
                           ->execute([':uid' => (int)$user['Ma_Nguoi_Dung']]);
                    } catch (Throwable $lastLoginErr) {
                        // Safe if Lan_Dang_Nhap_Cuoi column has not yet been migrated
                    }

                    boLogSecurityAudit(
                        $db,
                        'login_success',
                        'info',
                        (int)$user['Ma_Nguoi_Dung'],
                        (string)$user['Vai_Tro'],
                        'Đăng nhập thành công (' . (string)$ident['type'] . '): ' . boMaskEmailForAudit((string)$user['Email'])
                    );

                    $redirectAfterAuthSuccess($user, $redirect);
                }
            }
        }
    }
}

$pageTitle = 'Đăng nhập – ' . SITE_NAME;
include 'includes/header.php';
?>
<main id="mainContent" class="auth-page">
<div class="auth-card">
  <div style="margin-bottom:12px">
    <a href="<?= BASE_URL ?>" class="bo-btn bo-btn--ghost bo-btn--sm" style="padding-left:0">
      <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Quay lại trang chủ
    </a>
  </div>
  <a href="<?= BASE_URL ?>" class="auth-logo">
    <i class="fa-solid fa-hotel"></i><span>Booking<strong>One</strong></span>
  </a>
  <h1 class="auth-title">Đăng nhập</h1>
  <p class="auth-desc">Đăng nhập để quản lý đặt phòng và khách sạn yêu thích của bạn</p>

  <?php if ($error): ?>
  <div class="auth-alert auth-alert--error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($error) ?></div>
  <?php endif; ?>
  <?php if ($success): ?>
  <div class="auth-alert auth-alert--success"><i class="fa-solid fa-circle-check"></i> <?= e($success) ?></div>
  <?php endif; ?>

  <?php if (!empty($pendingGoogleLink) && (($_GET['google_link'] ?? '') === '1' || $postAction === 'confirm_google_link')): ?>
  <div class="auth-alert auth-alert--info" style="background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;padding:12px 14px;border-radius:10px;margin-bottom:16px;font-size:.9rem;line-height:1.45;">
    <i class="fa-solid fa-link"></i>
    Email <strong><?= e($pendingGoogleLink['email']) ?></strong> đã tồn tại trên hệ thống. Vui lòng nhập mật khẩu hiện tại để liên kết an toàn với Google.
  </div>
  <form method="POST" action="<?= BASE_URL ?>dang-nhap.php?google_link=1<?= $redirect ? '&redirect='.urlencode($redirect) : '' ?>" class="auth-form">
    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
    <input type="hidden" name="action" value="confirm_google_link">
    <div class="auth-field">
      <label for="link_password">Mật khẩu tài khoản hiện tại</label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-lock"></i>
        <input type="password" id="link_password" name="link_password" placeholder="Nhập mật khẩu để xác nhận liên kết" required autocomplete="current-password">
        <button type="button" class="auth-toggle-pw" data-toggle-pw="link_password" aria-label="Hiện hoặc ẩn mật khẩu">
          <i class="fa-regular fa-eye" aria-hidden="true"></i>
        </button>
      </div>
    </div>
    <button type="submit" class="auth-submit">
      <i class="fa-solid fa-shield-halved"></i> Xác nhận liên kết &amp; Đăng nhập
    </button>
  </form>
  <form method="POST" action="<?= BASE_URL ?>dang-nhap.php" style="margin-top:10px;">
    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
    <input type="hidden" name="action" value="cancel_google_link">
    <button type="submit" style="width:100%;padding:10px;border-radius:10px;border:1px solid #cbd5e1;background:#fff;color:#475569;font-weight:600;cursor:pointer;">
      Hủy liên kết, quay lại đăng nhập
    </button>
  </form>
  <?php else: ?>
  <div role="tablist" aria-label="Phương thức đăng nhập" style="display:grid;grid-template-columns:1fr 1fr;gap:6px;background:var(--bo-surface-subtle,#f1f5f9);padding:4px;border-radius:10px;margin-bottom:16px">
    <button type="button" id="tabBtnPassword" role="tab" aria-selected="<?= $activeTab === 'password' ? 'true' : 'false' ?>"
            data-login-tab="password"
            style="border:none;border-radius:8px;padding:10px 10px;font-size:.875rem;font-weight:700;cursor:pointer;white-space:nowrap;transition:all .15s;<?= $activeTab === 'password' ? 'background:#ffffff;color:#0064D2;box-shadow:0 1px 4px rgba(15,23,42,.08);' : 'background:transparent;color:#475569;' ?>">
      <i class="fa-solid fa-key" aria-hidden="true"></i> Mật khẩu
    </button>
    <button type="button" id="tabBtnOtp" role="tab" aria-selected="<?= $activeTab === 'otp' ? 'true' : 'false' ?>"
            data-login-tab="otp"
            style="border:none;border-radius:8px;padding:10px 10px;font-size:.875rem;font-weight:700;cursor:pointer;white-space:nowrap;transition:all .15s;<?= $activeTab === 'otp' ? 'background:#ffffff;color:#0064D2;box-shadow:0 1px 4px rgba(15,23,42,.08);' : 'background:transparent;color:#475569;' ?>">
      <i class="fa-solid fa-envelope-open-text" aria-hidden="true"></i> Mã OTP Email
    </button>
  </div>

  <!-- Tab 1: Password Login -->
  <div id="loginPanelPassword" style="<?= $activeTab === 'password' ? '' : 'display:none;' ?>">
    <form method="POST" action="<?= BASE_URL ?>dang-nhap.php<?= $redirect ? '?redirect='.urlencode($redirect) : '' ?>" class="auth-form">
      <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
      <div class="auth-field">
        <label for="email">Email hoặc tên đăng nhập</label>
        <div class="auth-input-wrap">
          <i class="fa-solid fa-user"></i>
          <input type="text" id="email" name="email" placeholder="email@example.com hoặc tên đăng nhập"
                 value="<?= e($_POST['email'] ?? '') ?>" required autocomplete="username">
        </div>
      </div>
      <div class="auth-field">
        <div class="auth-field-head" style="display:flex;align-items:center;justify-content:space-between;gap:8px">
          <label for="password" style="margin:0">Mật khẩu</label>
          <a href="<?= BASE_URL ?>quen-mat-khau.php" class="auth-forgot">Quên mật khẩu?</a>
        </div>
        <div class="auth-input-wrap">
          <i class="fa-solid fa-lock"></i>
          <input type="password" id="password" name="password" placeholder="Nhập mật khẩu"
                 required autocomplete="current-password">
          <button type="button" class="auth-toggle-pw" data-toggle-pw="password" aria-label="Hiện hoặc ẩn mật khẩu">
            <i class="fa-regular fa-eye" aria-hidden="true"></i>
          </button>
        </div>
      </div>
      <label class="auth-remember" for="rememberLogin">
        <input type="checkbox" id="rememberLogin" name="remember"> Ghi nhớ đăng nhập
      </label>
      <button type="submit" class="auth-submit">
        <i class="fa-solid fa-right-to-bracket"></i> Đăng nhập
      </button>
    </form>
  </div>

  <!-- Tab 2: Email OTP 6-Digit Login (WR-AUTH-003) -->
  <div id="loginPanelOtp" style="<?= $activeTab === 'otp' ? '' : 'display:none;' ?>">
    <form method="POST" action="<?= BASE_URL ?>dang-nhap.php?tab=otp<?= $redirect ? '&redirect='.urlencode($redirect) : '' ?>" class="auth-form" style="margin-bottom:14px">
      <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
      <input type="hidden" name="action" value="send_email_otp">
      <div class="auth-field">
        <label for="otp_email_send">Email nhận mã OTP</label>
        <div class="auth-input-wrap">
          <i class="fa-solid fa-envelope"></i>
          <input type="email" id="otp_email_send" name="otp_email" placeholder="email@example.com"
                 value="<?= e($otpEmail) ?>" required autocomplete="email"
                 data-sync-otp-email="1">
        </div>
      </div>
      <button type="submit" class="auth-submit" style="background:var(--bo-primary,#0064D2)">
        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Gửi mã OTP 6 chữ số
      </button>
    </form>

    <div style="border-top:1px solid #e2e8f0;padding-top:14px">
      <form method="POST" action="<?= BASE_URL ?>dang-nhap.php?tab=otp<?= $redirect ? '&redirect='.urlencode($redirect) : '' ?>" class="auth-form">
        <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
        <input type="hidden" name="action" value="verify_email_otp">
        <div class="auth-field">
          <label for="otp_email_verify">Email tài khoản</label>
          <div class="auth-input-wrap">
            <i class="fa-solid fa-at"></i>
            <input type="email" id="otp_email_verify" name="otp_email" placeholder="email@example.com"
                   value="<?= e($otpEmail) ?>" required autocomplete="email"
                   data-sync-otp-email="1">
          </div>
        </div>
        <div class="auth-field">
          <label for="otp_code">Mã OTP (6 chữ số)</label>
          <div class="auth-input-wrap">
            <i class="fa-solid fa-shield-halved"></i>
            <input type="text" id="otp_code" name="otp_code" inputmode="numeric" pattern="[0-9]{6}"
                   maxlength="6" placeholder="Nhập 6 chữ số OTP" required autocomplete="one-time-code"
                   style="letter-spacing:4px;font-weight:700;font-family:monospace">
          </div>
          <small style="display:block;margin-top:5px;color:#475569;font-size:.78rem">
            Mã OTP hiệu lực trong 5 phút, sử dụng 1 lần (tối đa 5 lần nhập sai).
          </small>
        </div>
        <button type="submit" class="auth-submit">
          <i class="fa-solid fa-right-to-bracket"></i> Xác thực OTP &amp; Đăng nhập
        </button>
      </form>
    </div>
  </div>

  <div style="display:flex;align-items:center;gap:12px;margin:16px 0;color:#475569;font-size:.82rem;">
    <span style="flex:1;height:1px;background:#cbd5e1;"></span>
    <span>hoặc</span>
    <span style="flex:1;height:1px;background:#cbd5e1;"></span>
  </div>

  <a href="<?= BASE_URL ?>google-login.php<?= $redirect ? '?redirect=' . urlencode($redirect) : '' ?>"
     class="auth-google-btn"
     style="display:flex;align-items:center;justify-content:center;gap:10px;width:100%;padding:11px 16px;border-radius:10px;border:1px solid #cbd5e1;background:#ffffff;color:#1e293b;font-weight:600;font-size:.94rem;text-decoration:none;transition:background .15s,border-color .15s;box-sizing:border-box;">
    <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true">
      <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
      <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
      <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
      <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
    </svg>
    <span>Đăng nhập bằng Google</span>
  </a>
  <?php endif; ?>
  <div class="auth-links">Chưa có tài khoản? <a href="<?= BASE_URL ?>dang-ky.php">Đăng ký ngay</a></div>
</div>
</main>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function togglePw(id,btn){var i=document.getElementById(id),ic=btn.querySelector('i');
if(!i||!ic)return;i.type=i.type==='password'?'text':'password';ic.className=i.type==='text'?'fa-regular fa-eye-slash':'fa-regular fa-eye';}
function switchLoginTab(tab){
  var pPw=document.getElementById('loginPanelPassword');
  var pOtp=document.getElementById('loginPanelOtp');
  var bPw=document.getElementById('tabBtnPassword');
  var bOtp=document.getElementById('tabBtnOtp');
  if(!pPw || !pOtp || !bPw || !bOtp) return;
  var isOtp = (tab === 'otp');
  pPw.style.display = isOtp ? 'none' : '';
  pOtp.style.display = isOtp ? '' : 'none';
  bPw.setAttribute('aria-selected', isOtp ? 'false' : 'true');
  bOtp.setAttribute('aria-selected', isOtp ? 'true' : 'false');
  bPw.style.background = isOtp ? 'transparent' : '#ffffff';
  bPw.style.color = isOtp ? '#475569' : '#0064D2';
  bPw.style.boxShadow = isOtp ? 'none' : '0 1px 4px rgba(15,23,42,.08)';
  bOtp.style.background = isOtp ? '#ffffff' : 'transparent';
  bOtp.style.color = isOtp ? '#0064D2' : '#475569';
  bOtp.style.boxShadow = isOtp ? '0 1px 4px rgba(15,23,42,.08)' : 'none';
}
function syncOtpEmail(val){
  var a=document.getElementById('otp_email_send');
  var b=document.getElementById('otp_email_verify');
  if(a && a.value !== val) a.value = val;
  if(b && b.value !== val) b.value = val;
}
document.querySelectorAll('[data-toggle-pw]').forEach(function(btn){
  btn.addEventListener('click', function(){ togglePw(btn.getAttribute('data-toggle-pw'), btn); });
});
document.querySelectorAll('[data-login-tab]').forEach(function(btn){
  btn.addEventListener('click', function(){ switchLoginTab(btn.getAttribute('data-login-tab')); });
});
document.querySelectorAll('[data-sync-otp-email="1"]').forEach(function(inp){
  inp.addEventListener('input', function(){ syncOtpEmail(inp.value); });
});
</script>
<?php include 'includes/footer.php'; ?>
