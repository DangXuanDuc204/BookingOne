<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-oauth.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . ((isAdmin() || isOperator() || isHotelAdmin()) ? 'admin/index.php' : 'index.php'));
    exit;
}

$redirect = trim($_GET['redirect'] ?? '');
$error    = '';
$success  = isset($_GET['registered']) ? 'Đăng ký thành công! Vui lòng đăng nhập.' : '';

if (!empty($_SESSION['oauth_flash_error'])) {
    $error = (string)$_SESSION['oauth_flash_error'];
    unset($_SESSION['oauth_flash_error']);
} elseif (!empty($_GET['oauth_error'])) {
    $oauthErrMap = [
        'not_configured' => 'Đăng nhập Google OAuth 2.0 chưa được cấu hình Client ID / Client Secret trong file .env.',
        'cancelled'      => 'Bạn đã hủy đăng nhập bằng Google.',
        'invalid_state'  => 'Phiên xác thực Google không hợp lệ (CSRF state mismatch). Vui lòng thử lại.',
        'token_exchange' => 'Không thể trao đổi mã xác thực với Google.',
        'verify_failed'  => 'Không thể xác minh tài khoản Google.',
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_google_link') {
    if (verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        unset($_SESSION['pending_google_link']);
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_google_link') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng thử lại.';
    } else {
        $linkPassword = (string)($_POST['link_password'] ?? '');
        if ($linkPassword === '') {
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
                if (isAdmin() || isOperator() || isHotelAdmin()) {
                    $dest = (!empty($redirect) && strpos($redirect, BASE_URL . 'admin/') === 0) ? $redirect : (BASE_URL . 'admin/index.php');
                    header('Location: ' . $dest);
                } elseif (!empty($redirect) && strpos($redirect, BASE_URL) === 0 && strpos($redirect, BASE_URL . 'admin/') !== 0) {
                    header('Location: ' . $redirect);
                } else {
                    header('Location: ' . BASE_URL . 'index.php');
                }
                exit;
            }
            $error = (string)($linkRes['message'] ?? 'Không thể liên kết tài khoản Google.');
            $pendingGoogleLink = $_SESSION['pending_google_link'] ?? null;
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email']    ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } elseif (empty($email) || empty($password)) {
        $error = 'Vui lòng nhập đầy đủ email và mật khẩu.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Email không hợp lệ.';
    } else {
        $db   = (new Database())->getConnection();
        $stmt = $db->prepare("SELECT Ma_Nguoi_Dung,Ho_Ten,Email,Mat_Khau_Hash,Vai_Tro,Trang_Thai FROM NGUOIDUNG WHERE Email=:e LIMIT 1");
        $stmt->execute([':e' => $email]);
        $user = $stmt->fetch();

        if (!$user) {
            $error = 'Email hoặc mật khẩu không đúng.';
        } elseif ($user['Trang_Thai'] !== 'active') {
            $error = 'Tài khoản đã bị khóa. Vui lòng liên hệ hỗ trợ.';
        } elseif (isTestLocalLoginBlocked((string)$user['Email'])) {
            http_response_code(403);
            $error = 'Tài khoản thử nghiệm (@test.local) bị chặn trong chế độ Production.';
        } elseif (!verifyPassword($password, $user['Mat_Khau_Hash'])) {
            $error = 'Email hoặc mật khẩu không đúng.';
        } else {
            loginUser($user);
            if (!isLoggedIn()) {
                http_response_code(403);
                $error = 'Không thể khởi tạo phiên đăng nhập theo chính sách bảo mật hiện hành.';
            } elseif (isAdmin() || isOperator() || isHotelAdmin()) {
                $dest = (!empty($redirect) && strpos($redirect, BASE_URL . 'admin/') === 0) ? $redirect : (BASE_URL . 'admin/index.php');
                header('Location: ' . $dest);
                exit;
            } elseif (!empty($redirect) && strpos($redirect, BASE_URL) === 0 && strpos($redirect, BASE_URL . 'admin/') !== 0) {
                header('Location: ' . $redirect);
                exit;
            } else {
                header('Location: ' . BASE_URL . 'index.php');
                exit;
            }
        }
    }
}

$pageTitle = 'Đăng nhập – ' . SITE_NAME;
include 'includes/header.php';
?>
<div class="auth-page">
<div class="auth-card">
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

  <?php if (!empty($pendingGoogleLink) && (($_GET['google_link'] ?? '') === '1' || ($_POST['action'] ?? '') === 'confirm_google_link')): ?>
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
        <button type="button" class="auth-toggle-pw" onclick="togglePw('link_password',this)">
          <i class="fa-regular fa-eye"></i>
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
  <form method="POST" action="<?= BASE_URL ?>dang-nhap.php<?= $redirect ? '?redirect='.urlencode($redirect) : '' ?>" class="auth-form">
    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
    <div class="auth-field">
      <label for="email">Email</label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-envelope"></i>
        <input type="email" id="email" name="email" placeholder="email@example.com"
               value="<?= e($_POST['email'] ?? '') ?>" required autocomplete="email">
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
        <button type="button" class="auth-toggle-pw" onclick="togglePw('password',this)">
          <i class="fa-regular fa-eye"></i>
        </button>
      </div>
    </div>
    <label class="auth-remember">
      <input type="checkbox" name="remember"> Ghi nhớ đăng nhập
    </label>
    <button type="submit" class="auth-submit">
      <i class="fa-solid fa-right-to-bracket"></i> Đăng nhập
    </button>
  </form>

  <div style="display:flex;align-items:center;gap:12px;margin:16px 0;color:#94a3b8;font-size:.82rem;">
    <span style="flex:1;height:1px;background:#e2e8f0;"></span>
    <span>hoặc</span>
    <span style="flex:1;height:1px;background:#e2e8f0;"></span>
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
</div>
<script>
function togglePw(id,btn){var i=document.getElementById(id),ic=btn.querySelector('i');
i.type=i.type==='password'?'text':'password';ic.className=i.type==='text'?'fa-regular fa-eye-slash':'fa-regular fa-eye';}
</script>
<?php include 'includes/footer.php'; ?>
