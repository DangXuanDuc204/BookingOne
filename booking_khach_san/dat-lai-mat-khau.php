<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . ((isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php'));
    exit;
}

$rawToken = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$error    = '';
$success  = '';
$validRow = null;

$db = (new Database())->getConnection();

if ($rawToken !== '' && preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
    $tokenHash = hash('sha256', $rawToken);
    $stmt = $db->prepare("
        SELECT t.Ma_Token, t.Ma_Nguoi_Dung, t.Expires_At, t.Used_At,
               u.Auth_Provider, u.Trang_Thai,
               (t.Expires_At > NOW()) AS Is_Not_Expired
        FROM PASSWORD_RESET_TOKENS t
        JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = t.Ma_Nguoi_Dung
        WHERE t.Token_Hash = :hash
        LIMIT 1
    ");
    $stmt->execute([':hash' => $tokenHash]);
    $row = $stmt->fetch();

    if ($row
        && $row['Used_At'] === null
        && (int)$row['Is_Not_Expired'] === 1
        && ($row['Trang_Thai'] ?? '') === 'active'
        && in_array((string)($row['Auth_Provider'] ?? 'local'), ['local', 'both'], true)
    ) {
        $validRow = $row;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng tải lại trang.';
    } else {
        $rlReset = boRateLimitCheck('reset_password', boGetClientIp(), 10, 900);
        if (!$rlReset['allowed']) {
            $retrySec = max(1, (int)$rlReset['retry_after']);
            http_response_code(429);
            header('Retry-After: ' . $retrySec);
            boLogSecurityAudit($db, 'reset_password_rate_limited', 'warning', null, null, "Chặn đặt lại mật khẩu vượt ngưỡng 10 lần/15 phút.");
            $error = 'Bạn đã thử quá nhiều lần. Vui lòng thử lại sau ít phút.';
        } elseif (!$validRow) {
            boLogSecurityAudit($db, 'reset_password_invalid_token', 'warning', null, null, 'Thử đặt lại mật khẩu bằng token không hợp lệ hoặc đã hết hạn.');
            $error = 'Liên kết đặt lại mật khẩu không hợp lệ, đã hết hạn hoặc đã được sử dụng.';
        } else {
            $pw  = (string)($_POST['password'] ?? '');
            $pw2 = (string)($_POST['password2'] ?? '');

            if (strlen($pw) < 8 || trim($pw) === '') {
                $error = 'Mật khẩu mới tối thiểu 8 ký tự.';
            } elseif ($pw !== $pw2) {
                $error = 'Mật khẩu nhập lại không khớp.';
            } else {
                try {
                    $db->beginTransaction();
                    $lockStmt = $db->prepare("
                        SELECT t.Ma_Token, t.Ma_Nguoi_Dung, t.Used_At, (t.Expires_At > NOW()) AS Is_Not_Expired,
                               u.Auth_Provider, u.Trang_Thai, u.Vai_Tro
                        FROM PASSWORD_RESET_TOKENS t
                        JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = t.Ma_Nguoi_Dung
                        WHERE t.Ma_Token = :tid
                        FOR UPDATE
                    ");
                    $lockStmt->execute([':tid' => (int)$validRow['Ma_Token']]);
                    $locked = $lockStmt->fetch();

                    if (!$locked
                        || $locked['Used_At'] !== null
                        || (int)$locked['Is_Not_Expired'] !== 1
                        || ($locked['Trang_Thai'] ?? '') !== 'active'
                        || !in_array((string)($locked['Auth_Provider'] ?? 'local'), ['local', 'both'], true)
                    ) {
                        $db->rollBack();
                        $validRow = null;
                        $error = 'Liên kết đặt lại mật khẩu đã hết hạn hoặc đã được sử dụng.';
                    } else {
                        $newHash = password_hash($pw, PASSWORD_DEFAULT);
                        $uid     = (int)$locked['Ma_Nguoi_Dung'];

                        // [BC173 / WR-AUTH-004] Xóa cờ Bat_Buoc_Doi_Mat_Khau=0 và ghi nhận Ngay_Doi_Mat_Khau=NOW()
                        $resetSetCols = ['Mat_Khau_Hash = :hash', 'Ngay_Cap_Nhat = NOW()'];
                        if (function_exists('boUserTableHasColumn') && boUserTableHasColumn($db, 'Bat_Buoc_Doi_Mat_Khau')) {
                            $resetSetCols[] = 'Bat_Buoc_Doi_Mat_Khau = 0';
                        }
                        if (function_exists('boUserTableHasColumn') && boUserTableHasColumn($db, 'Ngay_Doi_Mat_Khau')) {
                            $resetSetCols[] = 'Ngay_Doi_Mat_Khau = NOW()';
                        }
                        $db->prepare('UPDATE NGUOIDUNG SET ' . implode(', ', $resetSetCols) . ' WHERE Ma_Nguoi_Dung = :uid')
                           ->execute([':hash' => $newHash, ':uid' => $uid]);

                        // Vô hiệu hóa token hiện tại và mọi token chưa dùng của tài khoản
                        $db->prepare("UPDATE PASSWORD_RESET_TOKENS SET Used_At = NOW() WHERE Ma_Nguoi_Dung = :uid AND Used_At IS NULL")
                           ->execute([':uid' => $uid]);

                        $db->commit();
                        boLogSecurityAudit($db, 'password_reset_success', 'info', $uid, (string)($locked['Vai_Tro'] ?? ''), 'Đặt lại mật khẩu thành công qua token.');
                        $validRow = null;
                        $success  = 'Đặt lại mật khẩu thành công! Bạn có thể đăng nhập bằng mật khẩu mới.';
                    }
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    error_log('[BookingOne][ResetPassword] Update error: ' . $e->getMessage());
                    $error = 'Có lỗi xảy ra khi cập nhật mật khẩu. Vui lòng thử lại.';
                }
            }
        }
    }
}

$pageTitle = 'Đặt lại mật khẩu – ' . SITE_NAME;
include 'includes/header.php';
?>
<div class="auth-page">
<div class="auth-card">
  <a href="<?= BASE_URL ?>" class="auth-logo">
    <i class="fa-solid fa-hotel"></i><span>Booking<strong>One</strong></span>
  </a>
  <h1 class="auth-title">Đặt lại mật khẩu</h1>

  <?php if ($success): ?>
  <div class="auth-alert auth-alert--success"><i class="fa-solid fa-circle-check"></i> <?= e($success) ?></div>
  <div class="auth-links" style="margin-top:16px;">
    <a href="<?= BASE_URL ?>dang-nhap.php" class="btn btn-primary" style="display:inline-block;padding:10px 20px;border-radius:10px;text-decoration:none;">
      <i class="fa-solid fa-right-to-bracket"></i> Đăng nhập ngay
    </a>
  </div>
  <?php elseif (!$validRow): ?>
  <div class="auth-alert auth-alert--error">
    <i class="fa-solid fa-circle-exclamation"></i>
    <?= e($error !== '' ? $error : 'Liên kết đặt lại mật khẩu không hợp lệ, đã hết hạn hoặc đã được sử dụng.') ?>
  </div>
  <div class="auth-links">
    <a href="<?= BASE_URL ?>quen-mat-khau.php">Gửi lại yêu cầu quên mật khẩu</a> ·
    <a href="<?= BASE_URL ?>dang-nhap.php">Đăng nhập</a>
  </div>
  <?php else: ?>
  <p class="auth-desc">Nhập mật khẩu mới cho tài khoản của bạn (tối thiểu 8 ký tự).</p>
  <?php if ($error): ?>
  <div class="auth-alert auth-alert--error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($error) ?></div>
  <?php endif; ?>
  <form method="POST" action="<?= BASE_URL ?>dat-lai-mat-khau.php" class="auth-form">
    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
    <input type="hidden" name="token" value="<?= e($rawToken) ?>">
    <div class="auth-field">
      <label for="password">Mật khẩu mới <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-lock"></i>
        <input type="password" id="password" name="password" placeholder="Tối thiểu 8 ký tự" minlength="8" required autocomplete="new-password">
        <button type="button" class="auth-toggle-pw" data-toggle-pw="password">
          <i class="fa-regular fa-eye"></i>
        </button>
      </div>
    </div>
    <div class="auth-field">
      <label for="password2">Nhập lại mật khẩu mới <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-lock"></i>
        <input type="password" id="password2" name="password2" placeholder="Nhập lại mật khẩu mới" minlength="8" required autocomplete="new-password">
        <button type="button" class="auth-toggle-pw" data-toggle-pw="password2">
          <i class="fa-regular fa-eye"></i>
        </button>
      </div>
    </div>
    <button type="submit" class="auth-submit">
      <i class="fa-solid fa-key"></i> Cập nhật mật khẩu
    </button>
  </form>
  <?php endif; ?>
</div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function togglePw(id,btn){var i=document.getElementById(id),ic=btn.querySelector('i');
if(!i||!ic)return;i.type=i.type==='password'?'text':'password';ic.className=i.type==='text'?'fa-regular fa-eye-slash':'fa-regular fa-eye';}
document.querySelectorAll('[data-toggle-pw]').forEach(function(btn){
  btn.addEventListener('click', function(){ togglePw(btn.getAttribute('data-toggle-pw'), btn); });
});
</script>
<?php include 'includes/footer.php'; ?>
