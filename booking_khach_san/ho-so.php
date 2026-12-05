<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Lấy thông tin user
$stmt = $db->prepare("SELECT * FROM NGUOIDUNG WHERE Ma_Nguoi_Dung=:uid LIMIT 1");
$stmt->execute([':uid'=>$uid]);
$user = $stmt->fetch();

$msgOk = $msgErr = '';

// Xử lý cập nhật thông tin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $msgErr = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } elseif ($_POST['action'] === 'update_profile') {
        $hoTen = trim($_POST['ho_ten'] ?? '');
        $sdt   = trim($_POST['so_dien_thoai'] ?? '');

        if (empty($hoTen)) {
            $msgErr = 'Họ tên không được để trống.';
        } else {
            $db->prepare("UPDATE NGUOIDUNG SET Ho_Ten=:ht, So_Dien_Thoai=:sdt, Ngay_Cap_Nhat=NOW() WHERE Ma_Nguoi_Dung=:uid")
               ->execute([':ht'=>$hoTen, ':sdt'=>$sdt, ':uid'=>$uid]);
            // Cập nhật session
            $_SESSION['UserName'] = $hoTen;
            $_SESSION['ho_ten']   = $hoTen;
            $user['Ho_Ten']        = $hoTen;
            $user['So_Dien_Thoai'] = $sdt;
            $msgOk = 'Cập nhật thông tin thành công.';
        }

    } elseif ($_POST['action'] === 'change_password') {
        $pwCurrent = trim($_POST['pw_current'] ?? '');
        $pwNew     = trim($_POST['pw_new']     ?? '');
        $pwNew2    = trim($_POST['pw_new2']    ?? '');

        if (empty($pwCurrent) || empty($pwNew) || empty($pwNew2)) {
            $msgErr = 'Vui lòng điền đầy đủ thông tin mật khẩu.';
        } elseif (!verifyPassword($pwCurrent, $user['Mat_Khau_Hash'])) {
            $msgErr = 'Mật khẩu hiện tại không đúng.';
        } elseif (strlen($pwNew) < 6) {
            $msgErr = 'Mật khẩu mới phải có ít nhất 6 ký tự.';
        } elseif ($pwNew !== $pwNew2) {
            $msgErr = 'Mật khẩu nhập lại không khớp.';
        } else {
            $hash = password_hash($pwNew, PASSWORD_DEFAULT);
            $db->prepare("UPDATE NGUOIDUNG SET Mat_Khau_Hash=:pw, Ngay_Cap_Nhat=NOW() WHERE Ma_Nguoi_Dung=:uid")
               ->execute([':pw'=>$hash, ':uid'=>$uid]);
            refreshSessionAfterPasswordChange($hash);
            $msgOk = 'Đổi mật khẩu thành công.';
        }
    }
}

$pageTitle = 'Hồ sơ cá nhân – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-user-pen"></i> Hồ sơ cá nhân</h1>
    </div>

    <?php if ($msgOk): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($msgOk) ?></div>
    <?php endif; ?>
    <?php if ($msgErr): ?>
    <div class="alert-error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($msgErr) ?></div>
    <?php endif; ?>

    <!-- Thông tin cơ bản -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-id-card"></i> Thông tin tài khoản</h2>
        <div class="profile-info-grid">
            <div class="pi-item"><span>Họ tên</span><strong><?= e($user['Ho_Ten']) ?></strong></div>
            <div class="pi-item"><span>Email</span><strong><?= e($user['Email']) ?></strong></div>
            <div class="pi-item"><span>Số điện thoại</span><strong><?= e($user['So_Dien_Thoai'] ?: '—') ?></strong></div>
            <div class="pi-item"><span>Vai trò</span><strong><?= e($user['Vai_Tro']) ?></strong></div>
            <div class="pi-item"><span>Ngày tạo</span><strong><?= dateVN($user['Ngay_Tao']) ?></strong></div>
            <div class="pi-item"><span>Trạng thái</span>
                <span class="booking-status-badge <?= $user['Trang_Thai']==='active'?'status--done':'status--cancelled' ?>">
                    <?= $user['Trang_Thai']==='active'?'Hoạt động':'Bị khóa' ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Form cập nhật thông tin -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-pen-to-square"></i> Cập nhật thông tin</h2>
        <form method="POST" action="" class="profile-form">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="update_profile">
            <div class="pf-grid">
                <div class="auth-field">
                    <label for="ho_ten">Họ và tên <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-user"></i>
                        <input type="text" id="ho_ten" name="ho_ten"
                               value="<?= e($user['Ho_Ten']) ?>" required>
                    </div>
                </div>
                <div class="auth-field">
                    <label>Email <small style="color:#94a3b8">(không thể thay đổi)</small></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-envelope"></i>
                        <input type="email" value="<?= e($user['Email']) ?>" disabled
                               style="background:#f6f8fb;color:#94a3b8;cursor:not-allowed">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="so_dien_thoai">Số điện thoại</label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-phone"></i>
                        <input type="tel" id="so_dien_thoai" name="so_dien_thoai"
                               value="<?= e($user['So_Dien_Thoai'] ?? '') ?>"
                               placeholder="0901234567">
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:16px">
                <i class="fa-solid fa-floppy-disk"></i> Lưu thay đổi
            </button>
        </form>
    </div>

    <!-- Đổi mật khẩu -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-lock"></i> Đổi mật khẩu</h2>
        <form method="POST" action="" class="profile-form">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="change_password">
            <div class="pf-grid">
                <div class="auth-field">
                    <label for="pw_current">Mật khẩu hiện tại <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_current" name="pw_current"
                               placeholder="Nhập mật khẩu hiện tại" required>
                        <button type="button" class="auth-toggle-pw" onclick="togglePw('pw_current',this)">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="pw_new">Mật khẩu mới <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_new" name="pw_new"
                               placeholder="Tối thiểu 6 ký tự" required>
                        <button type="button" class="auth-toggle-pw" onclick="togglePw('pw_new',this)">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="pw_new2">Nhập lại mật khẩu mới <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_new2" name="pw_new2"
                               placeholder="Nhập lại mật khẩu mới" required>
                        <button type="button" class="auth-toggle-pw" onclick="togglePw('pw_new2',this)">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:16px">
                <i class="fa-solid fa-key"></i> Đổi mật khẩu
            </button>
        </form>
    </div>

</main>
</div>
</div>
</div>
<script>
function togglePw(id,btn){
    var i=document.getElementById(id),ic=btn.querySelector('i');
    i.type=i.type==='password'?'text':'password';
    ic.className=i.type==='text'?'fa-regular fa-eye-slash':'fa-regular fa-eye';
}
</script>
<?php include 'includes/footer.php'; ?>
