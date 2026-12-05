<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

$sent = false;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $errors[] = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } else {
        $name    = trim($_POST['name']    ?? '');
        $email   = trim($_POST['email']   ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $message = trim($_POST['message'] ?? '');

        if (empty($name))    $errors[] = 'Vui lòng nhập họ tên.';
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email không hợp lệ.';
        if (empty($subject)) $errors[] = 'Vui lòng nhập tiêu đề.';
        if (empty($message)) $errors[] = 'Vui lòng nhập nội dung.';

        if (empty($errors)) {
            $sent = true; // Demo: không gửi email thật
        }
    }
}

$pageTitle = 'Liên hệ – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="simple-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#0194f3,#0064d2);padding:48px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Liên hệ với chúng tôi</h1>
                <p>Chúng tôi luôn sẵn sàng hỗ trợ bạn 24/7</p>
            </div>
        </div>
    </div>
    <div class="page-container">
        <div style="display:grid;grid-template-columns:1fr 1.4fr;gap:24px;align-items:start">

            <!-- Thông tin liên hệ -->
            <div style="display:flex;flex-direction:column;gap:16px">
                <?php
                $contacts = [
                    ['icon'=>'fa-phone',   'color'=>'#0194f3','title'=>'Hotline',       'val'=>'1900 1234',           'sub'=>'Miễn phí · 24/7'],
                    ['icon'=>'fa-envelope','color'=>'#16a34a','title'=>'Email hỗ trợ',  'val'=>'support@bookingone.vn','sub'=>'Phản hồi trong 2 giờ'],
                    ['icon'=>'fa-location-dot','color'=>'#ef4444','title'=>'Địa chỉ',   'val'=>'123 Nguyễn Huệ, Q.1, TP.HCM','sub'=>'Thứ 2–6 · 8:00–17:00'],
                    ['icon'=>'fa-brands fa-facebook-f','color'=>'#1877f2','title'=>'Facebook','val'=>'BookingOne Official','sub'=>'Nhắn tin trực tiếp'],
                ];
                foreach ($contacts as $c): ?>
                <div class="user-card" style="display:flex;align-items:center;gap:14px;padding:18px">
                    <div style="width:44px;height:44px;border-radius:12px;background:<?= $c['color'] ?>22;color:<?= $c['color'] ?>;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0">
                        <i class="<?= strpos($c['icon'],'fa-brands')!==false ? $c['icon'] : 'fa-solid '.$c['icon'] ?>"></i>
                    </div>
                    <div>
                        <div style="font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:.4px"><?= $c['title'] ?></div>
                        <div style="font-size:15px;font-weight:700;color:#0f172a"><?= e($c['val']) ?></div>
                        <div style="font-size:12px;color:#94a3b8"><?= $c['sub'] ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Form liên hệ -->
            <div class="user-card">
                <h2 class="user-card-title"><i class="fa-solid fa-paper-plane"></i> Gửi tin nhắn</h2>

                <?php if ($sent): ?>
                <div class="alert-success"><i class="fa-solid fa-circle-check"></i> Cảm ơn bạn đã liên hệ! Chúng tôi sẽ phản hồi trong thời gian sớm nhất.</div>
                <?php endif; ?>
                <?php if (!empty($errors)): ?>
                <div class="alert-error" style="margin-bottom:16px"><i class="fa-solid fa-circle-exclamation"></i> <?= implode(' ', array_map('e', $errors)) ?></div>
                <?php endif; ?>

                <?php if (!$sent): ?>
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="auth-field">
                            <label>Họ và tên <span class="req">*</span></label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-user"></i>
                                <input type="text" name="name" placeholder="Nguyễn Văn A"
                                       value="<?= e($_POST['name'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Email <span class="req">*</span></label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-envelope"></i>
                                <input type="email" name="email" placeholder="email@example.com"
                                       value="<?= e($_POST['email'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field" style="grid-column:1/-1">
                            <label>Tiêu đề <span class="req">*</span></label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-pen"></i>
                                <input type="text" name="subject" placeholder="Tôi cần hỗ trợ về..."
                                       value="<?= e($_POST['subject'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field" style="grid-column:1/-1">
                            <label>Nội dung <span class="req">*</span></label>
                            <textarea name="message" rows="5" required
                                      style="width:100%;padding:12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;font-family:inherit;resize:vertical;outline:none;box-sizing:border-box"
                                      placeholder="Mô tả chi tiết vấn đề bạn cần hỗ trợ..."><?= e($_POST['message'] ?? '') ?></textarea>
                        </div>
                    </div>
                    <button type="submit" class="auth-submit" style="max-width:200px;margin-top:14px">
                        <i class="fa-solid fa-paper-plane"></i> Gửi tin nhắn
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php include 'includes/footer.php'; ?>
