<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if (!canManageInventory() && !canAccessOperations()) {
    http_response_code(403);
    echo 'Bạn không có quyền truy cập đường dẫn quản trị này.';
    exit;
}

$csrfError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (verifyCsrfToken($token)) {
        unset($_SESSION['ha_pin_verified'], $_SESSION['bo_hotel_pin_unlocked']);
        logoutUser();
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }
    http_response_code(403);
    $csrfError = 'Mã xác thực bảo mật (CSRF) không hợp lệ hoặc đã hết hạn. Vui lòng nhấn xác nhận lại.';
}

$adminLogoutCsrf = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Xác nhận đăng xuất quản trị – <?= e(SITE_NAME) ?></title>
    <link rel="stylesheet" href="<?= asset('assets/vendor/fonts/inter/inter.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/vendor/fonts/inter/inter.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/vendor/fontawesome/css/all.min.css') ?>">
    <style>
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f1f5f9;font-family:'Inter',system-ui,sans-serif;padding:16px}
        .bo-logout-card{max-width:440px;width:100%;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:28px 24px;box-shadow:0 12px 30px rgba(15,23,42,.08);text-align:center}
        .bo-logout-ico{width:52px;height:52px;margin:0 auto 14px;border-radius:14px;background:#fef2f2;color:#dc2626;display:flex;align-items:center;justify-content:center;font-size:22px}
        .bo-logout-btn{width:100%;padding:11px 16px;border-radius:10px;border:none;background:#dc2626;color:#fff;font-size:14px;font-weight:700;cursor:pointer}
        .bo-logout-back{display:block;margin-top:10px;padding:10px 16px;border-radius:10px;border:1px solid #cbd5e1;color:#334155;text-decoration:none;font-size:14px;font-weight:600}
    </style>
</head>
<body>
    <section class="bo-logout-card">
        <div class="bo-logout-ico"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i></div>
        <h1 style="margin:0 0 8px;font-size:20px;color:#0f172a">Đăng xuất khu vực quản trị</h1>
        <p style="margin:0 0 18px;font-size:14px;color:#475569;line-height:1.55">
            Xác nhận kết thúc phiên quản trị của <strong><?= e(currentUserName()) ?></strong> và xóa toàn bộ trạng thái xác thực PIN quản lý?
        </p>
        <?php if ($csrfError !== ''): ?>
        <div role="alert" style="margin-bottom:14px;padding:10px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;text-align:left">
            <i class="fa-solid fa-circle-exclamation"></i> <?= e($csrfError) ?>
        </div>
        <?php endif; ?>
        <form method="POST" action="<?= BASE_URL ?>admin/dang-xuat.php" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= e($adminLogoutCsrf) ?>">
            <button type="submit" class="bo-logout-btn">
                <i class="fa-solid fa-right-from-bracket"></i> Xác nhận đăng xuất
            </button>
        </form>
        <a href="<?= BASE_URL ?>admin/index.php" class="bo-logout-back">Quay lại trang quản trị</a>
    </section>
</body>
</html>
