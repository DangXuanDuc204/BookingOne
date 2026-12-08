<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'index.php');
    exit;
}

$csrfError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (verifyCsrfToken($token)) {
        if (function_exists('boResetTripContext')) {
            boResetTripContext();
        }
        unset($_SESSION['ha_pin_verified'], $_SESSION['bo_hotel_pin_unlocked']);
        logoutUser();
        header('Location: ' . BASE_URL . 'index.php');
        exit;
    }
    http_response_code(403);
    $csrfError = 'Mã xác thực bảo mật (CSRF) không hợp lệ hoặc đã hết hạn. Vui lòng nhấn xác nhận lại để đăng xuất an toàn.';
}

$logoutCsrf = generateCsrfToken();
$pageTitle  = 'Xác nhận đăng xuất – ' . SITE_NAME;
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/navbar.php';
?>
<main class="container" style="padding:48px 16px;min-height:55vh;display:flex;align-items:center;justify-content:center">
    <section style="max-width:460px;width:100%;background:#fff;border:1.5px solid #e2e8f0;border-radius:16px;padding:28px 24px;box-shadow:0 12px 30px rgba(15,23,42,0.06);text-align:center">
        <div style="width:52px;height:52px;margin:0 auto 14px;border-radius:14px;background:#fef2f2;color:#dc2626;display:flex;align-items:center;justify-content:center;font-size:22px">
            <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
        </div>
        <h1 style="margin:0 0 8px;font-size:20px;color:#0f172a">Xác nhận đăng xuất</h1>
        <p style="margin:0 0 18px;font-size:14px;color:#475569;line-height:1.55">
            Bạn đang đăng nhập với tài khoản <strong><?= e(currentUserName()) ?></strong>. Nhấn nút bên dưới để kết thúc phiên làm việc an toàn.
        </p>
        <?php if ($csrfError !== ''): ?>
        <div role="alert" style="margin-bottom:16px;padding:10px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;text-align:left">
            <i class="fa-solid fa-circle-exclamation"></i> <?= e($csrfError) ?>
        </div>
        <?php endif; ?>
        <form method="POST" action="<?= BASE_URL ?>dang-xuat.php" style="display:flex;flex-direction:column;gap:10px">
            <input type="hidden" name="csrf_token" value="<?= e($logoutCsrf) ?>">
            <button type="submit" class="btn btn-primary" style="background:#dc2626;border-color:#dc2626;color:#fff;padding:10px 18px;font-weight:700">
                <i class="fa-solid fa-right-from-bracket"></i> Xác nhận đăng xuất
            </button>
            <a href="<?= BASE_URL ?>index.php" class="btn btn-outline-primary" style="padding:9px 18px;font-weight:600;text-decoration:none">
                Quay lại trang chủ
            </a>
        </form>
    </section>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
