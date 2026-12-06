<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) { header('Location: ' . BASE_URL . 'index.php'); exit; }

$error = '';
$old   = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = [
        'ho_ten'        => trim((string)($_POST['ho_ten']        ?? '')),
        'email'         => trim((string)($_POST['email']         ?? '')),
        'ten_dang_nhap' => trim((string)($_POST['ten_dang_nhap'] ?? '')),
        'so_dien_thoai' => trim((string)($_POST['so_dien_thoai'] ?? '')),
    ];
    $pw  = (string)($_POST['password']  ?? '');
    $pw2 = (string)($_POST['password2'] ?? '');

    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } else {
        // [BC172 SEC-P1-04] Rate limit registration: max 5 attempts / 10 minutes per IP
        $rlReg = boRateLimitCheck('register', boGetClientIp(), 5, 600);
        if (!$rlReg['allowed']) {
            $retrySec = max(1, (int)$rlReg['retry_after']);
            $waitMin  = max(1, (int)ceil($retrySec / 60));
            http_response_code(429);
            header('Retry-After: ' . $retrySec);
            $dbAudit = null;
            try {
                $dbAudit = (new Database())->getConnection(true);
            } catch (Throwable $e) {
                $dbAudit = null;
            }
            boLogSecurityAudit($dbAudit, 'register_rate_limited', 'warning', null, null, "Chặn đăng ký vượt giới hạn 5 lần/10 phút (retry_after={$retrySec}s).");
            $error = "Bạn đã gửi quá nhiều yêu cầu đăng ký. Vui lòng thử lại sau khoảng {$waitMin} phút.";
        } elseif ($old['ho_ten'] === '') {
            $error = 'Vui lòng nhập họ tên.';
        } elseif ($old['email'] === '' || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Email không hợp lệ.';
        } elseif ($old['ten_dang_nhap'] !== '' && !boIsValidUsername($old['ten_dang_nhap'])) {
            $error = 'Tên đăng nhập không hợp lệ (3–60 ký tự gồm chữ không dấu, số, dấu chấm ".", gạch dưới "_" hoặc gạch ngang "-").';
        } elseif (strlen($pw) < 8 || trim($pw) === '') {
            $error = 'Mật khẩu tối thiểu 8 ký tự.';
        } elseif ($pw !== $pw2) {
            $error = 'Mật khẩu nhập lại không khớp.';
        } else {
            $db = (new Database())->getConnection();
            $hasUsernameCol = boUserTableHasColumn($db, 'Ten_Dang_Nhap');
            $chk = $db->prepare("SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE LOWER(Email)=LOWER(:e) LIMIT 1");
            $chk->execute([':e' => $old['email']]);
            if ($chk->fetchColumn()) {
                $error = 'Email này đã được sử dụng.';
            } else {
                $usernameTaken = false;
                if ($hasUsernameCol && $old['ten_dang_nhap'] !== '') {
                    $chkU = $db->prepare("SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE LOWER(Ten_Dang_Nhap)=LOWER(:u) LIMIT 1");
                    $chkU->execute([':u' => $old['ten_dang_nhap']]);
                    $usernameTaken = (bool)$chkU->fetchColumn();
                }

                if ($usernameTaken) {
                    $error = 'Tên đăng nhập này đã được sử dụng. Vui lòng chọn tên đăng nhập khác.';
                } else {
                    $hash        = password_hash($pw, PASSWORD_DEFAULT);
                    $usernameVal = ($old['ten_dang_nhap'] !== '') ? $old['ten_dang_nhap'] : null;

                    if ($hasUsernameCol) {
                        $ins = $db->prepare("INSERT INTO NGUOIDUNG(Ho_Ten,Email,Ten_Dang_Nhap,So_Dien_Thoai,Mat_Khau_Hash,Vai_Tro,Trang_Thai,Ngay_Tao,Ngay_Cap_Nhat) VALUES(:ht,:em,:tdn,:sdt,:pw,'customer','active',NOW(),NOW())");
                        $ins->execute([':ht'=>$old['ho_ten'],':em'=>$old['email'],':tdn'=>$usernameVal,':sdt'=>$old['so_dien_thoai'],':pw'=>$hash]);
                    } else {
                        $ins = $db->prepare("INSERT INTO NGUOIDUNG(Ho_Ten,Email,So_Dien_Thoai,Mat_Khau_Hash,Vai_Tro,Trang_Thai,Ngay_Tao,Ngay_Cap_Nhat) VALUES(:ht,:em,:sdt,:pw,'customer','active',NOW(),NOW())");
                        $ins->execute([':ht'=>$old['ho_ten'],':em'=>$old['email'],':sdt'=>$old['so_dien_thoai'],':pw'=>$hash]);
                    }
                    $newId = (int)$db->lastInsertId();
                    try {
                        $db->prepare("UPDATE NGUOIDUNG SET Lan_Dang_Nhap_Cuoi = NOW() WHERE Ma_Nguoi_Dung = :uid")
                           ->execute([':uid' => $newId]);
                    } catch (Throwable $e) {
                        // Safe if Lan_Dang_Nhap_Cuoi is not yet present
                    }
                    boLogSecurityAudit($db, 'register_success', 'info', $newId, 'customer', 'Đăng ký tài khoản mới: ' . boMaskEmailForAudit($old['email']));
                    try {
                        if (is_file(__DIR__ . '/includes/mail-functions.php')) {
                            require_once __DIR__ . '/includes/mail-functions.php';
                            if (function_exists('sendRegistrationWelcomeEmail')) {
                                sendRegistrationWelcomeEmail($old['email'], $old['ho_ten'], null, $db, $newId);
                            }
                        }
                    } catch (Throwable $mailErr) {}
                    loginUser(['Ma_Nguoi_Dung'=>$newId,'Ho_Ten'=>$old['ho_ten'],'Email'=>$old['email'],'Ten_Dang_Nhap'=>$usernameVal ?? '','Vai_Tro'=>'customer','Mat_Khau_Hash'=>$hash]);
                    $_SESSION['bo_last_activity'] = time();
                    header('Location: ' . BASE_URL . 'index.php');
                    exit;
                }
            }
        }
    }
}

$pageTitle = 'Đăng ký – ' . SITE_NAME;
include 'includes/header.php';
?>
<div class="auth-page">
<div class="auth-card auth-card--wide">
  <div style="margin-bottom:12px">
    <a href="<?= BASE_URL ?>" class="bo-btn bo-btn--ghost bo-btn--sm" style="padding-left:0">
      <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Quay lại trang chủ
    </a>
  </div>
  <a href="<?= BASE_URL ?>" class="auth-logo">
    <i class="fa-solid fa-hotel"></i><span>Booking<strong>One</strong></span>
  </a>
  <h1 class="auth-title">Tạo tài khoản</h1>
  <p class="auth-desc">Đăng ký để lưu khách sạn yêu thích và quản lý chuyến đi dễ dàng hơn</p>

  <?php if ($error): ?>
  <div class="auth-alert auth-alert--error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($error) ?></div>
  <?php endif; ?>

  <form method="POST" action="<?= BASE_URL ?>dang-ky.php" class="auth-form">
    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
    <div class="auth-field">
      <label for="ho_ten">Họ và tên <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-user"></i>
        <input type="text" id="ho_ten" name="ho_ten" placeholder="Nguyễn Văn A"
               value="<?= e($old['ho_ten'] ?? '') ?>" required aria-required="true" autocomplete="name">
      </div>
    </div>
    <div class="auth-field">
      <label for="email">Email <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-envelope"></i>
        <input type="email" id="email" name="email" placeholder="email@example.com"
               value="<?= e($old['email'] ?? '') ?>" required aria-required="true" autocomplete="email">
      </div>
    </div>
    <div class="auth-field">
      <label for="ten_dang_nhap">Tên đăng nhập <span style="color:#64748b;font-weight:400;font-size:.82rem">(tùy chọn – dùng để đăng nhập thay Email)</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-at"></i>
        <input type="text" id="ten_dang_nhap" name="ten_dang_nhap" placeholder="VD: nguyenvana (3–60 ký tự)"
               value="<?= e($old['ten_dang_nhap'] ?? '') ?>" minlength="3" maxlength="60" pattern="[a-zA-Z0-9._\-]{3,60}" autocomplete="username">
      </div>
    </div>
    <div class="auth-field">
      <label for="so_dien_thoai">Số điện thoại</label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-phone"></i>
        <input type="tel" id="so_dien_thoai" name="so_dien_thoai" placeholder="0901234567"
               value="<?= e($old['so_dien_thoai'] ?? '') ?>" autocomplete="tel">
      </div>
    </div>
    <div class="auth-field">
      <label for="password">Mật khẩu <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-lock"></i>
        <input type="password" id="password" name="password" placeholder="Tối thiểu 8 ký tự"
               minlength="8" required aria-required="true" autocomplete="new-password">
        <button type="button" class="auth-toggle-pw" data-toggle-pw="password" aria-label="Hiện hoặc ẩn mật khẩu">
          <i class="fa-regular fa-eye" aria-hidden="true"></i>
        </button>
      </div>
    </div>
    <div class="auth-field">
      <label for="password2">Nhập lại mật khẩu <span class="req">*</span></label>
      <div class="auth-input-wrap">
        <i class="fa-solid fa-lock"></i>
        <input type="password" id="password2" name="password2" placeholder="Nhập lại mật khẩu"
               minlength="8" required aria-required="true" autocomplete="new-password">
        <button type="button" class="auth-toggle-pw" data-toggle-pw="password2" aria-label="Hiện hoặc ẩn mật khẩu nhập lại">
          <i class="fa-regular fa-eye" aria-hidden="true"></i>
        </button>
      </div>
    </div>
    <button type="submit" class="auth-submit">
      <i class="fa-solid fa-user-plus"></i> Tạo tài khoản
    </button>
  </form>
  <div class="auth-links">Đã có tài khoản? <a href="<?= BASE_URL ?>dang-nhap.php">Đăng nhập</a></div>
</div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function togglePw(id, btn) {
    var i = document.getElementById(id);
    var ic = btn ? btn.querySelector('i') : null;
    if (!i || !ic) return;
    i.type = i.type === 'password' ? 'text' : 'password';
    ic.className = i.type === 'text' ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
}
document.querySelectorAll('.auth-toggle-pw[data-toggle-pw]').forEach(function(btn) {
    btn.addEventListener('click', function() {
        togglePw(btn.getAttribute('data-toggle-pw'), btn);
    });
});
</script>
<?php include 'includes/footer.php'; ?>
