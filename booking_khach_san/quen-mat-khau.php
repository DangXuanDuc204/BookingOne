<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mail-functions.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . ((isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php'));
    exit;
}

$error   = '';
$success = '';
$emailIn = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng tải lại trang và thử lại.';
    } else {
        $emailIn  = trim((string)($_POST['email'] ?? ''));
        $clientIp = boGetClientIp();

        // [BC172 SEC-P1-04] Rate limit forgot-password: 5 attempts / 15 minutes per IP
        $rlForgot = boRateLimitCheck('forgot_password', $clientIp, 5, 900);

        // Giới hạn tần suất gửi yêu cầu theo phiên làm việc (tối đa 5 lần / 10 phút)
        $now = time();
        $rlList = array_values(array_filter($_SESSION['pw_reset_rl'] ?? [], static fn($ts) => ($now - (int)$ts) < 600));

        $db = (new Database())->getConnection();
        $ipHash = hash('sha256', $clientIp);
        $ipRecentCount = 0;
        try {
            $ipStmt = $db->prepare("
                SELECT COUNT(*)
                FROM PASSWORD_RESET_RATE_LIMIT
                WHERE Ip_Hash = :iph
                  AND Created_At >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            ");
            $ipStmt->execute([':iph' => $ipHash]);
            $ipRecentCount = (int)$ipStmt->fetchColumn();
        } catch (Throwable $e) {
            $ipRecentCount = 0;
        }

        if (!$rlForgot['allowed'] || count($rlList) >= 5 || $ipRecentCount >= 8) {
            $retrySec = max((int)($rlForgot['retry_after'] ?? 0), 60);
            http_response_code(429);
            header('Retry-After: ' . $retrySec);
            boLogSecurityAudit($db, 'forgot_password_rate_limited', 'warning', null, null, 'Chặn yêu cầu quên mật khẩu vượt ngưỡng 5 lần/15 phút.');
            $error = 'Bạn đã gửi quá nhiều yêu cầu trong thời gian ngắn. Vui lòng thử lại sau ít phút.';
        } elseif ($emailIn === '' || !filter_var($emailIn, FILTER_VALIDATE_EMAIL)) {
            $error = 'Vui lòng nhập địa chỉ email hợp lệ.';
        } else {
            $rlList[] = $now;
            $_SESSION['pw_reset_rl'] = $rlList;
            try {
                $db->prepare("INSERT INTO PASSWORD_RESET_RATE_LIMIT (Ip_Hash, Created_At) VALUES (:iph, NOW())")
                   ->execute([':iph' => $ipHash]);
            } catch (Throwable $e) {
                // Không chặn luồng nếu lỗi ghi log IP rate limit
            }

            boLogSecurityAudit($db, 'forgot_password_requested', 'info', null, null, 'Yêu cầu đặt lại mật khẩu cho ' . boMaskEmailForAudit($emailIn));

            $stmt = $db->prepare("
                SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Auth_Provider, Trang_Thai
                FROM NGUOIDUNG
                WHERE Email = :email
                LIMIT 1
            ");
            $stmt->execute([':email' => $emailIn]);
            $user = $stmt->fetch();

            // Không tiết lộ email có tồn tại hay không; chỉ tạo token cho tài khoản mật khẩu đang active (không cho Google OAuth thuần)
            $canResetLocal = $user
                && ($user['Trang_Thai'] ?? '') === 'active'
                && in_array((string)($user['Auth_Provider'] ?? 'local'), ['local', 'both'], true);

            if ($canResetLocal) {
                $uid = (int)$user['Ma_Nguoi_Dung'];

                // Giới hạn tần suất theo tài khoản: tối đa 3 yêu cầu trong 15 phút
                $cntStmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM PASSWORD_RESET_TOKENS
                    WHERE Ma_Nguoi_Dung = :uid
                      AND Created_At >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                ");
                $cntStmt->execute([':uid' => $uid]);
                $recentCount = (int)$cntStmt->fetchColumn();

                if ($recentCount < 3) {
                    // Vô hiệu hóa token cũ chưa dùng của tài khoản này
                    $db->prepare("UPDATE PASSWORD_RESET_TOKENS SET Used_At = NOW() WHERE Ma_Nguoi_Dung = :uid AND Used_At IS NULL")
                       ->execute([':uid' => $uid]);

                    $rawToken  = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $rawToken);
                    $ipAddr    = substr($clientIp, 0, 45);

                    $ins = $db->prepare("
                        INSERT INTO PASSWORD_RESET_TOKENS (Ma_Nguoi_Dung, Token_Hash, Expires_At, Request_IP, Created_At)
                        VALUES (:uid, :hash, DATE_ADD(NOW(), INTERVAL 30 MINUTE), :ip, NOW())
                    ");
                    $ins->execute([
                        ':uid'  => $uid,
                        ':hash' => $tokenHash,
                        ':ip'   => $ipAddr,
                    ]);

                    // [BC172 SEC-P2-02] Sử dụng BOOKINGONE_BASE_URL / BASE_URL đã xác thực (không lấy raw HTTP_HOST)
                    $configuredBase = trim((string)(getenv('BOOKINGONE_BASE_URL') ?: ($_ENV['BOOKINGONE_BASE_URL'] ?? '')));
                    $safeResetBase  = ($configuredBase !== '' && preg_match('#^https?://[a-z0-9.\-:\[\]]+(/.*)?$#i', $configuredBase))
                        ? (rtrim($configuredBase, '/') . '/')
                        : BASE_URL;
                    $resetUrl = rtrim($safeResetBase, '/') . '/dat-lai-mat-khau.php?token=' . urlencode($rawToken);
                    $safeName = htmlspecialchars((string)$user['Ho_Ten'], ENT_QUOTES, 'UTF-8');
                    $safeUrl  = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

                    $subject  = '[BookingOne] Đặt lại mật khẩu tài khoản';
                    $htmlBody = "<div style=\"font-family:Arial,sans-serif;max-width:560px;margin:0 auto;color:#1e293b;\">"
                              . "<h2 style=\"color:#0284c7;\">Yêu cầu đặt lại mật khẩu BookingOne</h2>"
                              . "<p>Xin chào <strong>{$safeName}</strong>,</p>"
                              . "<p>Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản của bạn. Vui lòng nhấn vào liên kết dưới đây trong vòng <strong>30 phút</strong> (chỉ sử dụng được 1 lần):</p>"
                              . "<p style=\"margin:20px 0;\"><a href=\"{$safeUrl}\" style=\"display:inline-block;padding:12px 20px;background:#0284c7;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;\">Đặt lại mật khẩu</a></p>"
                              . "<p style=\"font-size:13px;color:#64748b;\">Hoặc sao chép liên kết: {$safeUrl}</p>"
                              . "<p style=\"font-size:13px;color:#64748b;\">Nếu bạn không thực hiện yêu cầu này, vui lòng bỏ qua email này.</p>"
                              . "</div>";
                    $textBody = "Xin chào {$user['Ho_Ten']},\n\n"
                              . "Mở liên kết sau trong vòng 30 phút (dùng 1 lần) để đặt lại mật khẩu BookingOne:\n"
                              . $resetUrl . "\n\n"
                              . "Nếu bạn không yêu cầu, hãy bỏ qua email này.";

                    if (isSmtpConfigured()) {
                        smtpSendRawEmail((string)$user['Email'], (string)$user['Ho_Ten'], $subject, $htmlBody, $textBody);
                    }
                }
            }

            // Luôn trả về thông báo trung tính bất kể email có tồn tại hay dùng Google OAuth
            $success = 'Nếu email hợp lệ và được đăng ký bằng mật khẩu trên hệ thống, liên kết đặt lại mật khẩu (hiệu lực 30 phút) đã được gửi tới hộp thư của bạn.';
            $emailIn = '';
        }
    }
}

$pageTitle = 'Quên mật khẩu – ' . SITE_NAME;
include 'includes/header.php';
?>
<div class="auth-page">
<div class="auth-card">
  <a href="<?= BASE_URL ?>" class="auth-logo">
    <i class="fa-solid fa-hotel"></i><span>Booking<strong>One</strong></span>
  </a>
  <h1 class="auth-title">Quên mật khẩu</h1>
  <p class="auth-desc">Nhập email tài khoản mật khẩu để nhận liên kết đặt lại mật khẩu (hiệu lực 30 phút).</p>

  <?php if ($error): ?>
  <div class="auth-alert auth-alert--error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($error) ?></div>
  <?php endif; ?>
  <?php if ($success): ?>
  <div class="auth-alert auth-alert--success"><i class="fa-solid fa-circle-check"></i> <?= e($success) ?></div>
  <?php endif; ?>

  <form method="POST" action="<?= BASE_URL ?>quen-mat-khau.php" class="auth-form">
    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
    <div class="auth-field">
      <label for="email">Email tài khoản <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-envelope"></i>
        <input type="email" id="email" name="email" placeholder="email@example.com"
               value="<?= e($emailIn) ?>" required autocomplete="email">
      </div>
    </div>
    <button type="submit" class="auth-submit">
      <i class="fa-solid fa-paper-plane"></i> Gửi liên kết đặt lại mật khẩu
    </button>
  </form>

  <div class="auth-links">
    Đã nhớ mật khẩu? <a href="<?= BASE_URL ?>dang-nhap.php">Quay lại đăng nhập</a>
  </div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
