<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$uid = currentUserId();

// Dùng session demo vì chưa có bảng HANHKHACH
if (!isset($_SESSION['hanh_khach'])) $_SESSION['hanh_khach'] = [];

$msg = '';
$msgErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $msgErr = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'add') {
            $hk = [
                'id'    => uniqid(),
                'ho_ten'=> trim($_POST['ho_ten'] ?? ''),
                'email' => trim($_POST['email']  ?? ''),
                'phone' => trim($_POST['phone']  ?? ''),
                'note'  => trim($_POST['note']   ?? ''),
            ];
            if (!empty($hk['ho_ten'])) {
                $_SESSION['hanh_khach'][] = $hk;
                $msg = 'Đã thêm hành khách thành công.';
            } else {
                $msgErr = 'Vui lòng nhập họ tên hành khách.';
            }
        } elseif ($action === 'delete') {
            $delId = $_POST['del_id'] ?? '';
            $_SESSION['hanh_khach'] = array_values(array_filter($_SESSION['hanh_khach'], fn($h) => $h['id'] !== $delId));
            $msg = 'Đã xóa hành khách.';
        }
    }
}

$pageTitle = 'Hành khách đã lưu – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-users"></i> Thông tin hành khách đã lưu</h1>
        <p>Lưu thông tin hành khách để đặt phòng nhanh hơn</p>
    </div>

    <?php if ($msg): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($msg) ?></div>
    <?php endif; ?>

    <!-- Danh sách hành khách -->
    <?php if (!empty($_SESSION['hanh_khach'])): ?>
    <div class="passenger-grid">
        <?php foreach ($_SESSION['hanh_khach'] as $hk): ?>
        <div class="passenger-card">
            <div class="pc-avatar"><?= mb_strtoupper(mb_substr($hk['ho_ten'],0,1,'UTF-8'),'UTF-8') ?></div>
            <div class="pc-info">
                <strong><?= e($hk['ho_ten']) ?></strong>
                <?php if ($hk['email']): ?><span><i class="fa-solid fa-envelope"></i> <?= e($hk['email']) ?></span><?php endif; ?>
                <?php if ($hk['phone']): ?><span><i class="fa-solid fa-phone"></i> <?= e($hk['phone']) ?></span><?php endif; ?>
                <?php if ($hk['note']): ?><span class="pc-note"><?= e($hk['note']) ?></span><?php endif; ?>
            </div>
            <form method="POST" style="margin-left:auto">
                <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="del_id" value="<?= e($hk['id']) ?>">
                <button type="submit" class="btn btn-sm" style="border:1.5px solid #ef4444;color:#ef4444;background:none" onclick="return confirm('Xóa hành khách này?')">
                    <i class="fa-solid fa-trash"></i>
                </button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty" style="padding:24px 0">
        <i class="fa-solid fa-users"></i>
        <p>Chưa có hành khách nào được lưu.</p>
    </div>
    <?php endif; ?>

    <!-- Form thêm hành khách -->
    <div class="user-card" style="margin-top:20px">
        <h2 class="user-card-title"><i class="fa-solid fa-user-plus"></i> Thêm hành khách</h2>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="add">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                <div class="auth-field">
                    <label>Họ và tên <span class="req">*</span></label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-user"></i>
                        <input type="text" name="ho_ten" placeholder="Nguyễn Văn A" required>
                    </div>
                </div>
                <div class="auth-field">
                    <label>Email</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-envelope"></i>
                        <input type="email" name="email" placeholder="email@example.com">
                    </div>
                </div>
                <div class="auth-field">
                    <label>Số điện thoại</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-phone"></i>
                        <input type="tel" name="phone" placeholder="0901234567">
                    </div>
                </div>
                <div class="auth-field">
                    <label>Ghi chú</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-note-sticky"></i>
                        <input type="text" name="note" placeholder="Ví dụ: Trẻ em, người cao tuổi...">
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:14px">
                <i class="fa-solid fa-plus"></i> Thêm hành khách
            </button>
        </form>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
