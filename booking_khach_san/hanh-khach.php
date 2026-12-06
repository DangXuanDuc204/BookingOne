<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

$msg    = '';
$msgErr = '';
$editRow = null;
$formData = [
    'id'            => 0,
    'ho_ten'        => '',
    'gioi_tinh'     => '',
    'ngay_sinh'     => '',
    'quoc_tich'     => 'Việt Nam',
    'so_giay_to'    => '',
    'so_dien_thoai' => '',
    'email'         => '',
    'ghi_chu'       => '',
];

$validGenders = ['', 'Nam', 'Nữ', 'Khác'];

function boValidatePassengerPayload(array $post, array $validGenders): array
{
    $hoTen       = trim((string)($post['ho_ten'] ?? ''));
    $gioiTinh    = trim((string)($post['gioi_tinh'] ?? ''));
    $ngaySinh    = trim((string)($post['ngay_sinh'] ?? ''));
    $quocTich    = trim((string)($post['quoc_tich'] ?? 'Việt Nam'));
    $soGiayTo    = trim((string)($post['so_giay_to'] ?? ''));
    $soDienThoai = trim((string)($post['so_dien_thoai'] ?? ($post['phone'] ?? '')));
    $email       = trim((string)($post['email'] ?? ''));
    $ghiChu      = trim((string)($post['ghi_chu'] ?? ($post['note'] ?? '')));

    if ($quocTich === '') {
        $quocTich = 'Việt Nam';
    }

    $errors = [];
    $nameLen = mb_strlen($hoTen, 'UTF-8');
    if ($nameLen < 2 || $nameLen > 120) {
        $errors[] = 'Họ tên hành khách phải từ 2 đến 120 ký tự.';
    }
    if (!in_array($gioiTinh, $validGenders, true)) {
        $errors[] = 'Giới tính không hợp lệ.';
    }
    $dobClean = null;
    if ($ngaySinh !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $ngaySinh);
        $dtErrors = DateTime::getLastErrors();
        $hasWarn = is_array($dtErrors) && (($dtErrors['warning_count'] ?? 0) > 0 || ($dtErrors['error_count'] ?? 0) > 0);
        if (!$dt || $hasWarn || $dt->format('Y-m-d') !== $ngaySinh) {
            $errors[] = 'Ngày sinh không đúng định dạng (YYYY-MM-DD).';
        } elseif ($ngaySinh > date('Y-m-d') || $ngaySinh < '1900-01-01') {
            $errors[] = 'Ngày sinh không hợp lệ.';
        } else {
            $dobClean = $ngaySinh;
        }
    }
    if (mb_strlen($quocTich, 'UTF-8') > 80) {
        $errors[] = 'Quốc tịch tối đa 80 ký tự.';
    }
    if ($soGiayTo !== '' && mb_strlen($soGiayTo, 'UTF-8') > 40) {
        $errors[] = 'Số CCCD/Hộ chiếu tối đa 40 ký tự.';
    }
    if ($soDienThoai !== '') {
        if (mb_strlen($soDienThoai, 'UTF-8') > 30 || !preg_match('/^[0-9+\-\s().]{6,30}$/', $soDienThoai)) {
            $errors[] = 'Số điện thoại không hợp lệ.';
        }
    }
    if ($email !== '') {
        if (mb_strlen($email, 'UTF-8') > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Địa chỉ email không hợp lệ.';
        }
    }
    if ($ghiChu !== '' && mb_strlen($ghiChu, 'UTF-8') > 255) {
        $errors[] = 'Ghi chú tối đa 255 ký tự.';
    }

    return [
        'ok'     => empty($errors),
        'errors' => $errors,
        'data'   => [
            'ho_ten'        => $hoTen,
            'gioi_tinh'     => $gioiTinh !== '' ? $gioiTinh : null,
            'ngay_sinh'     => $dobClean,
            'quoc_tich'     => $quocTich,
            'so_giay_to'    => $soGiayTo !== '' ? $soGiayTo : null,
            'so_dien_thoai' => $soDienThoai !== '' ? $soDienThoai : null,
            'email'         => $email !== '' ? $email : null,
            'ghi_chu'       => $ghiChu !== '' ? $ghiChu : null,
        ],
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $msgErr = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        if ($action === 'add') {
            $val = boValidatePassengerPayload($_POST, $validGenders);
            $formData = array_merge($formData, [
                'ho_ten'        => (string)($val['data']['ho_ten'] ?? ''),
                'gioi_tinh'     => (string)($val['data']['gioi_tinh'] ?? ''),
                'ngay_sinh'     => (string)($val['data']['ngay_sinh'] ?? ''),
                'quoc_tich'     => (string)($val['data']['quoc_tich'] ?? 'Việt Nam'),
                'so_giay_to'    => (string)($val['data']['so_giay_to'] ?? ''),
                'so_dien_thoai' => (string)($val['data']['so_dien_thoai'] ?? ''),
                'email'         => (string)($val['data']['email'] ?? ''),
                'ghi_chu'       => (string)($val['data']['ghi_chu'] ?? ''),
            ]);
            if (!$val['ok']) {
                $msgErr = implode(' ', $val['errors']);
            } else {
                try {
                    $stCount = $db->prepare('SELECT COUNT(*) FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid');
                    $stCount->execute([':uid' => $uid]);
                    if ((int)$stCount->fetchColumn() >= 50) {
                        $msgErr = 'Bạn đã đạt giới hạn tối đa 50 hành khách đã lưu. Vui lòng xóa bớt trước khi thêm mới.';
                    } else {
                        $stIns = $db->prepare("
                            INSERT INTO HANH_KHACH_LUU (
                                Ma_Nguoi_Dung, Ho_Ten, Gioi_Tinh, Ngay_Sinh, Quoc_Tich,
                                So_Giay_To, So_Dien_Thoai, Email, Ghi_Chu, Ngay_Tao
                            ) VALUES (
                                :uid, :ho_ten, :gioi_tinh, :ngay_sinh, :quoc_tich,
                                :so_giay_to, :sdt, :email, :ghi_chu, NOW()
                            )
                        ");
                        $d = $val['data'];
                        $stIns->execute([
                            ':uid'        => $uid,
                            ':ho_ten'     => $d['ho_ten'],
                            ':gioi_tinh'  => $d['gioi_tinh'],
                            ':ngay_sinh'  => $d['ngay_sinh'],
                            ':quoc_tich'  => $d['quoc_tich'],
                            ':so_giay_to' => $d['so_giay_to'],
                            ':sdt'        => $d['so_dien_thoai'],
                            ':email'      => $d['email'],
                            ':ghi_chu'    => $d['ghi_chu'],
                        ]);
                        $msg = 'Đã lưu thông tin hành khách mới.';
                        $formData = [
                            'id' => 0, 'ho_ten' => '', 'gioi_tinh' => '', 'ngay_sinh' => '',
                            'quoc_tich' => 'Việt Nam', 'so_giay_to' => '', 'so_dien_thoai' => '',
                            'email' => '', 'ghi_chu' => '',
                        ];
                    }
                } catch (Throwable $e) {
                    error_log('[BookingOne][hanh-khach] Insert failed: ' . $e->getMessage());
                    $msgErr = 'Không thể lưu hành khách lúc này. Vui lòng thử lại.';
                }
            }
        } elseif ($action === 'update') {
            $editId = (int)($_POST['passenger_id'] ?? 0);
            $val    = boValidatePassengerPayload($_POST, $validGenders);
            $formData = [
                'id'            => $editId,
                'ho_ten'        => (string)($val['data']['ho_ten'] ?? ''),
                'gioi_tinh'     => (string)($val['data']['gioi_tinh'] ?? ''),
                'ngay_sinh'     => (string)($val['data']['ngay_sinh'] ?? ''),
                'quoc_tich'     => (string)($val['data']['quoc_tich'] ?? 'Việt Nam'),
                'so_giay_to'    => (string)($val['data']['so_giay_to'] ?? ''),
                'so_dien_thoai' => (string)($val['data']['so_dien_thoai'] ?? ''),
                'email'         => (string)($val['data']['email'] ?? ''),
                'ghi_chu'       => (string)($val['data']['ghi_chu'] ?? ''),
            ];
            if ($editId <= 0) {
                $msgErr = 'Không xác định được hành khách cần cập nhật.';
            } elseif (!$val['ok']) {
                $msgErr = implode(' ', $val['errors']);
            } else {
                try {
                    // Xác thực chặt quyền sở hữu trước khi cập nhật
                    $stOwn = $db->prepare('SELECT Ma_Hanh_Khach FROM HANH_KHACH_LUU WHERE Ma_Hanh_Khach = :id AND Ma_Nguoi_Dung = :uid LIMIT 1');
                    $stOwn->execute([':id' => $editId, ':uid' => $uid]);
                    if (!$stOwn->fetchColumn()) {
                        http_response_code(403);
                        $msgErr = 'Bạn không có quyền chỉnh sửa hành khách này.';
                    } else {
                        $d = $val['data'];
                        $stUpd = $db->prepare("
                            UPDATE HANH_KHACH_LUU
                            SET Ho_Ten = :ho_ten,
                                Gioi_Tinh = :gioi_tinh,
                                Ngay_Sinh = :ngay_sinh,
                                Quoc_Tich = :quoc_tich,
                                So_Giay_To = :so_giay_to,
                                So_Dien_Thoai = :sdt,
                                Email = :email,
                                Ghi_Chu = :ghi_chu
                            WHERE Ma_Hanh_Khach = :id AND Ma_Nguoi_Dung = :uid
                        ");
                        $stUpd->execute([
                            ':ho_ten'     => $d['ho_ten'],
                            ':gioi_tinh'  => $d['gioi_tinh'],
                            ':ngay_sinh'  => $d['ngay_sinh'],
                            ':quoc_tich'  => $d['quoc_tich'],
                            ':so_giay_to' => $d['so_giay_to'],
                            ':sdt'        => $d['so_dien_thoai'],
                            ':email'      => $d['email'],
                            ':ghi_chu'    => $d['ghi_chu'],
                            ':id'         => $editId,
                            ':uid'        => $uid,
                        ]);
                        $msg = 'Đã cập nhật thông tin hành khách.';
                        $formData = [
                            'id' => 0, 'ho_ten' => '', 'gioi_tinh' => '', 'ngay_sinh' => '',
                            'quoc_tich' => 'Việt Nam', 'so_giay_to' => '', 'so_dien_thoai' => '',
                            'email' => '', 'ghi_chu' => '',
                        ];
                    }
                } catch (Throwable $e) {
                    error_log('[BookingOne][hanh-khach] Update failed: ' . $e->getMessage());
                    $msgErr = 'Không thể cập nhật hành khách lúc này. Vui lòng thử lại.';
                }
            }
        } elseif ($action === 'delete') {
            $delId = (int)($_POST['del_id'] ?? 0);
            if ($delId <= 0) {
                $msgErr = 'Hành khách cần xóa không hợp lệ.';
            } else {
                try {
                    $stDel = $db->prepare('DELETE FROM HANH_KHACH_LUU WHERE Ma_Hanh_Khach = :id AND Ma_Nguoi_Dung = :uid');
                    $stDel->execute([':id' => $delId, ':uid' => $uid]);
                    if ($stDel->rowCount() > 0) {
                        $msg = 'Đã xóa hành khách khỏi danh sách đã lưu.';
                    } else {
                        $msgErr = 'Không tìm thấy hành khách hoặc bạn không có quyền xóa.';
                    }
                } catch (Throwable $e) {
                    error_log('[BookingOne][hanh-khach] Delete failed: ' . $e->getMessage());
                    $msgErr = 'Không thể xóa hành khách lúc này.';
                }
            }
        }
    }
}

// Nếu đang chọn chỉnh sửa (?edit=ID), tải dữ liệu thuộc đúng currentUserId()
$reqEditId = (int)($_GET['edit'] ?? 0);
if ($reqEditId > 0 && $formData['id'] === 0 && $msg === '') {
    try {
        $stEdit = $db->prepare('SELECT * FROM HANH_KHACH_LUU WHERE Ma_Hanh_Khach = :id AND Ma_Nguoi_Dung = :uid LIMIT 1');
        $stEdit->execute([':id' => $reqEditId, ':uid' => $uid]);
        $editRow = $stEdit->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($editRow) {
            $formData = [
                'id'            => (int)$editRow['Ma_Hanh_Khach'],
                'ho_ten'        => (string)($editRow['Ho_Ten'] ?? ''),
                'gioi_tinh'     => (string)($editRow['Gioi_Tinh'] ?? ''),
                'ngay_sinh'     => (string)($editRow['Ngay_Sinh'] ?? ''),
                'quoc_tich'     => (string)($editRow['Quoc_Tich'] ?? 'Việt Nam'),
                'so_giay_to'    => (string)($editRow['So_Giay_To'] ?? ''),
                'so_dien_thoai' => (string)($editRow['So_Dien_Thoai'] ?? ''),
                'email'         => (string)($editRow['Email'] ?? ''),
                'ghi_chu'       => (string)($editRow['Ghi_Chu'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][hanh-khach] Load edit failed: ' . $e->getMessage());
    }
}

// Tải danh sách hành khách đã lưu từ DB
$passengers = [];
try {
    $stList = $db->prepare('SELECT * FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid ORDER BY Ma_Hanh_Khach DESC');
    $stList->execute([':uid' => $uid]);
    $passengers = $stList->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[BookingOne][hanh-khach] Load list failed: ' . $e->getMessage());
    $passengers = [];
}

$isEditing = ($formData['id'] > 0);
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
        <p>Lưu thông tin khách lưu trú vào tài khoản của bạn để đặt phòng nhanh hơn</p>
    </div>

    <?php if ($msg !== ''): ?>
    <div class="alert-success" style="margin-bottom:16px"><i class="fa-solid fa-circle-check"></i> <?= e($msg) ?></div>
    <?php endif; ?>
    <?php if ($msgErr !== ''): ?>
    <div class="alert-error" style="margin-bottom:16px"><i class="fa-solid fa-circle-exclamation"></i> <?= e($msgErr) ?></div>
    <?php endif; ?>

    <!-- Danh sách hành khách từ DB -->
    <?php if (!empty($passengers)): ?>
    <div class="passenger-grid">
        <?php foreach ($passengers as $hk):
            $hkId   = (int)$hk['Ma_Hanh_Khach'];
            $hkName = (string)$hk['Ho_Ten'];
            $metaParts = [];
            if (!empty($hk['Gioi_Tinh']))  $metaParts[] = $hk['Gioi_Tinh'];
            if (!empty($hk['Ngay_Sinh']))  $metaParts[] = 'Sinh: ' . dateVN($hk['Ngay_Sinh']);
            if (!empty($hk['Quoc_Tich']))  $metaParts[] = $hk['Quoc_Tich'];
        ?>
        <div class="passenger-card" style="flex-wrap:wrap">
            <div class="pc-avatar"><?= e(mb_strtoupper(mb_substr($hkName, 0, 1, 'UTF-8'), 'UTF-8')) ?></div>
            <div class="pc-info">
                <strong><?= e($hkName) ?></strong>
                <?php if (!empty($metaParts)): ?>
                <span><i class="fa-solid fa-id-badge"></i> <?= e(implode(' · ', $metaParts)) ?></span>
                <?php endif; ?>
                <?php if (!empty($hk['So_Giay_To'])): ?>
                <span><i class="fa-solid fa-id-card"></i> CCCD/Hộ chiếu: <?= e($hk['So_Giay_To']) ?></span>
                <?php endif; ?>
                <?php if (!empty($hk['Email'])): ?>
                <span><i class="fa-solid fa-envelope"></i> <?= e($hk['Email']) ?></span>
                <?php endif; ?>
                <?php if (!empty($hk['So_Dien_Thoai'])): ?>
                <span><i class="fa-solid fa-phone"></i> <?= e($hk['So_Dien_Thoai']) ?></span>
                <?php endif; ?>
                <?php if (!empty($hk['Ghi_Chu'])): ?>
                <span class="pc-note"><?= e($hk['Ghi_Chu']) ?></span>
                <?php endif; ?>
            </div>
            <div style="display:flex;align-items:center;gap:8px;margin-left:auto">
                <a href="<?= BASE_URL ?>hanh-khach.php?edit=<?= $hkId ?>#passengerFormCard" class="btn btn-sm btn-outline-primary" title="Chỉnh sửa">
                    <i class="fa-solid fa-pen"></i> Sửa
                </a>
                <form method="POST" style="margin:0">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="del_id" value="<?= $hkId ?>">
                    <button type="submit" class="btn btn-sm" style="border:1.5px solid #ef4444;color:#ef4444;background:none" data-confirm-click="Xóa hành khách này khỏi danh sách đã lưu?" title="Xóa" aria-label="Xóa hành khách <?= e($hkName) ?>">
                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                    </button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty" style="padding:24px 0">
        <i class="fa-solid fa-users"></i>
        <p>Bạn chưa lưu thông tin hành khách nào.</p>
    </div>
    <?php endif; ?>

    <!-- Form thêm / chỉnh sửa hành khách -->
    <div class="user-card" id="passengerFormCard" style="margin-top:20px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:8px">
            <h2 class="user-card-title" style="margin-bottom:0">
                <i class="fa-solid <?= $isEditing ? 'fa-user-pen' : 'fa-user-plus' ?>"></i>
                <?= $isEditing ? 'Chỉnh sửa hành khách' : 'Thêm hành khách mới' ?>
            </h2>
            <?php if ($isEditing): ?>
            <a href="<?= BASE_URL ?>hanh-khach.php" class="btn btn-sm btn-outline-primary">Hủy chỉnh sửa</a>
            <?php endif; ?>
        </div>
        <form method="POST" action="<?= BASE_URL ?>hanh-khach.php">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'add' ?>">
            <?php if ($isEditing): ?>
            <input type="hidden" name="passenger_id" value="<?= (int)$formData['id'] ?>">
            <?php endif; ?>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px">
                <div class="auth-field">
                    <label for="hk_ho_ten">Họ và tên <span class="req">*</span></label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-user"></i>
                        <input type="text" id="hk_ho_ten" name="ho_ten" placeholder="Nguyễn Văn A" maxlength="120"
                               value="<?= e($formData['ho_ten']) ?>" required>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="hk_gioi_tinh">Giới tính</label>
                    <select id="hk_gioi_tinh" name="gioi_tinh" style="width:100%;height:44px;padding:0 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;background:#fff;outline:none">
                        <option value="">-- Không chọn --</option>
                        <?php foreach (['Nam', 'Nữ', 'Khác'] as $gOpt): ?>
                        <option value="<?= e($gOpt) ?>" <?= $formData['gioi_tinh'] === $gOpt ? 'selected' : '' ?>><?= e($gOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="auth-field">
                    <label for="hk_ngay_sinh">Ngày sinh</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-cake-candles"></i>
                        <input type="date" id="hk_ngay_sinh" name="ngay_sinh" max="<?= e(date('Y-m-d')) ?>"
                               value="<?= e($formData['ngay_sinh']) ?>">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="hk_quoc_tich">Quốc tịch</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-globe"></i>
                        <input type="text" id="hk_quoc_tich" name="quoc_tich" placeholder="Việt Nam" maxlength="80"
                               value="<?= e($formData['quoc_tich']) ?>">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="hk_so_giay_to">Số CCCD / Hộ chiếu</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-id-card"></i>
                        <input type="text" id="hk_so_giay_to" name="so_giay_to" placeholder="07909xxxxxxx" maxlength="40"
                               value="<?= e($formData['so_giay_to']) ?>">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="hk_so_dien_thoai">Số điện thoại</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-phone"></i>
                        <input type="tel" id="hk_so_dien_thoai" name="so_dien_thoai" placeholder="0901234567" maxlength="30"
                               value="<?= e($formData['so_dien_thoai']) ?>">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="hk_email">Email</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-envelope"></i>
                        <input type="email" id="hk_email" name="email" placeholder="email@example.com" maxlength="150"
                               value="<?= e($formData['email']) ?>">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="hk_ghi_chu">Ghi chú</label>
                    <div class="auth-input-wrap"><i class="fa-solid fa-note-sticky"></i>
                        <input type="text" id="hk_ghi_chu" name="ghi_chu" placeholder="Ví dụ: Phòng không hút thuốc, trẻ em..." maxlength="255"
                               value="<?= e($formData['ghi_chu']) ?>">
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:14px">
                <i class="fa-solid <?= $isEditing ? 'fa-floppy-disk' : 'fa-plus' ?>"></i>
                <?= $isEditing ? 'Lưu thay đổi' : 'Thêm hành khách' ?>
            </button>
        </form>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
