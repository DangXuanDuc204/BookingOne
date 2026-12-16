<?php
/**
 * admin/nguoi-dung/index.php
 * [BC159] Admin v2 upgrade — Quản lý Tài khoản & Phân quyền (Nhóm 9 Hình 5.29).
 * Dành riêng cho Quản trị viên Tổng (requireAdminStrict).
 * Bảo toàn 100% logic updateUserAccountByAdmin / deleteUserSafeByAdmin, tự chặn tự khóa / khóa Admin cuối cùng, và audit log.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/user-management-functions.php';

requireAdminStrict();

$db        = (new Database())->getConnection();
$actorId   = currentUserId();
$actorRole = currentUserRole();
$csrf      = generateCsrfToken();

$actionSuccess = '';
$actionError   = '';

// [BC172 / WR-ADM-006] Defensive check for NGUOIDUNG.Lan_Dang_Nhap_Cuoi column
$hasLastLoginCol = false;
try {
    $stLlCol = $db->query("SHOW COLUMNS FROM NGUOIDUNG LIKE 'Lan_Dang_Nhap_Cuoi'");
    $hasLastLoginCol = (bool)$stLlCol->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $hasLastLoginCol = false;
}

// [BC172W4 / WR-AUTH-004] Defensive check for NGUOIDUNG.Bat_Buoc_Doi_Mat_Khau column
$hasForcePwCol = false;
try {
    $stFpCol = $db->query("SHOW COLUMNS FROM NGUOIDUNG LIKE 'Bat_Buoc_Doi_Mat_Khau'");
    $hasForcePwCol = (bool)$stFpCol->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $hasForcePwCol = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $action = trim((string)($_POST['action'] ?? 'update_user'));
        if ($action === 'create_user') {
            $newHoTen  = trim((string)($_POST['ho_ten'] ?? ''));
            $newEmail  = strtolower(trim((string)($_POST['email'] ?? '')));
            $newPhone  = trim((string)($_POST['so_dien_thoai'] ?? ''));
            $newPwd    = (string)($_POST['mat_khau'] ?? '');
            $newPwd2   = (string)($_POST['mat_khau_xac_nhan'] ?? '');
            $newRole   = trim((string)($_POST['vai_tro'] ?? 'customer'));
            $forcePwChange = !empty($_POST['bat_buoc_doi_mat_khau']) ? 1 : 0;
            $rawHotels = isset($_POST['assigned_hotels']) && is_array($_POST['assigned_hotels']) ? $_POST['assigned_hotels'] : [];
            $hotelIds  = array_values(array_unique(array_filter(array_map('intval', $rawHotels), static fn(int $x): bool => $x > 0)));

            if ($newHoTen === '' || mb_strlen($newHoTen, 'UTF-8') > 100) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Họ tên không được để trống và tối đa 100 ký tự.'];
            } elseif ($newEmail === '' || mb_strlen($newEmail, 'UTF-8') > 100 || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Địa chỉ email không hợp lệ.'];
            } elseif (mb_strlen($newPwd, 'UTF-8') < 8 || mb_strlen($newPwd, 'UTF-8') > 128) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Mật khẩu tài khoản mới bắt buộc tối thiểu 8 ký tự.'];
            } elseif ($newPwd2 !== '' && $newPwd !== $newPwd2) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Mật khẩu xác nhận không khớp.'];
            } elseif (!in_array($newRole, ['customer', 'hotel_admin', 'operator', 'admin'], true)) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Vai trò tài khoản không hợp lệ.'];
            } elseif ($newRole === 'hotel_admin' && empty($hotelIds)) {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Khi tạo tài khoản Quản trị Khách sạn (hotel_admin), vui lòng chọn ít nhất 1 khách sạn phân công.'];
            } else {
                $stDup = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE LOWER(Email) = LOWER(:em) LIMIT 1');
                $stDup->execute([':em' => $newEmail]);
                if ($stDup->fetchColumn()) {
                    $res = ['success' => false, 'http_status' => 409, 'message' => 'Email "' . $newEmail . '" đã tồn tại trong hệ thống.'];
                } else {
                    try {
                        $db->beginTransaction();
                        if ($newRole === 'hotel_admin' && !empty($hotelIds)) {
                            $inPh = implode(',', array_fill(0, count($hotelIds), '?'));
                            $stValidH = $db->prepare("SELECT Ma_Khach_San FROM KHACHSAN WHERE Ma_Khach_San IN ({$inPh})");
                            $stValidH->execute($hotelIds);
                            $validHids = array_map('intval', $stValidH->fetchAll(PDO::FETCH_COLUMN));
                            if (empty($validHids)) {
                                $db->rollBack();
                                $res = ['success' => false, 'http_status' => 400, 'message' => 'Danh sách khách sạn phân công không hợp lệ.'];
                                goto after_user_post;
                            }
                            $hotelIds = $validHids;
                        }
                        $pwdHash = password_hash($newPwd, PASSWORD_BCRYPT);
                        if ($hasForcePwCol) {
                            $stIns = $db->prepare("
                                INSERT INTO NGUOIDUNG (Ho_Ten, Email, So_Dien_Thoai, Mat_Khau_Hash, Vai_Tro, Trang_Thai, Auth_Provider, Bat_Buoc_Doi_Mat_Khau, Ngay_Tao, Ngay_Cap_Nhat)
                                VALUES (:ht, :em, :sdt, :pw, :role, 'active', 'local', :fpw, NOW(), NOW())
                            ");
                            $stIns->execute([
                                ':ht'   => $newHoTen,
                                ':em'   => $newEmail,
                                ':sdt'  => $newPhone !== '' ? mb_substr($newPhone, 0, 20, 'UTF-8') : null,
                                ':pw'   => $pwdHash,
                                ':role' => $newRole,
                                ':fpw'  => $forcePwChange,
                            ]);
                        } else {
                            $stIns = $db->prepare("
                                INSERT INTO NGUOIDUNG (Ho_Ten, Email, So_Dien_Thoai, Mat_Khau_Hash, Vai_Tro, Trang_Thai, Auth_Provider, Ngay_Tao, Ngay_Cap_Nhat)
                                VALUES (:ht, :em, :sdt, :pw, :role, 'active', 'local', NOW(), NOW())
                            ");
                            $stIns->execute([
                                ':ht'   => $newHoTen,
                                ':em'   => $newEmail,
                                ':sdt'  => $newPhone !== '' ? mb_substr($newPhone, 0, 20, 'UTF-8') : null,
                                ':pw'   => $pwdHash,
                                ':role' => $newRole,
                            ]);
                        }
                        $createdUid = (int)$db->lastInsertId();
                        if ($newRole === 'hotel_admin' && !empty($hotelIds)) {
                            $stAssign = $db->prepare('INSERT IGNORE INTO PHANCONG_ADMIN_KHACHSAN (Ma_Nguoi_Dung, Ma_Khach_San) VALUES (:uid, :hid)');
                            foreach ($hotelIds as $_hid) {
                                $stAssign->execute([':uid' => $createdUid, ':hid' => $_hid]);
                            }
                        }
                        try {
                            $db->prepare("
                                INSERT INTO LICH_SU_QUAN_TRI_TAI_KHOAN (
                                    Ma_Nguoi_Thuc_Hien, Ma_Nguoi_Dung_Bi_Tac_Dong, Hanh_Dong,
                                    Vai_Tro_Truoc, Vai_Tro_Sau, Trang_Thai_Truoc, Trang_Thai_Sau, Ly_Do, Ngay_Thuc_Hien
                                ) VALUES (
                                    :actor, :target, 'create_user',
                                    :r_old, :r_new, 'active', 'active', :ly_do, NOW()
                                )
                            ")->execute([
                                ':actor'  => $actorId,
                                ':target' => $createdUid,
                                ':r_old'  => $newRole,
                                ':r_new'  => $newRole,
                                ':ly_do'  => 'Tạo tài khoản mới bởi Quản trị viên Tổng' . (($hasForcePwCol && $forcePwChange === 1) ? ' (bắt buộc đổi mật khẩu lần đầu)' : ''),
                            ]);
                        } catch (Throwable $auditEx) {
                        }
                        $db->commit();
                        if (function_exists('boLogSecurityAudit')) {
                            boLogSecurityAudit($db, 'admin_create_user', 'info', $actorId, $actorRole, 'Tạo tài khoản #' . $createdUid . ' vai trò ' . $newRole . (($hasForcePwCol && $forcePwChange === 1) ? ' [force_pw=1]' : ''));
                        }
                        $res = ['success' => true, 'http_status' => 200, 'message' => 'Đã tạo tài khoản mới #' . $createdUid . ' (' . $newEmail . ') với vai trò ' . $newRole . ' (trạng thái hoạt động' . (($hasForcePwCol && $forcePwChange === 1) ? ', bắt buộc đổi mật khẩu khi đăng nhập lần đầu' : '') . ').'];
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        $res = ['success' => false, 'http_status' => 500, 'message' => 'Không thể tạo tài khoản mới lúc này. Vui lòng thử lại.'];
                    }
                }
            }
            after_user_post:
        } elseif ($action === 'delete_user') {
            $res = deleteUserSafeByAdmin($db, $actorId, $actorRole, (int)($_POST['target_user_id'] ?? 0));
        } elseif ($action === 'pseudonymize_user') {
            $pUid    = (int)($_POST['target_user_id'] ?? 0);
            $pReason = trim((string)($_POST['ly_do'] ?? ''));
            $pTicket = trim((string)($_POST['ticket_code'] ?? ''));
            $pConf   = trim((string)($_POST['confirm_pseudonymize'] ?? ''));
            if ($pConf !== '1') {
                $res = ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng đánh dấu xác nhận hiểu rõ thao tác ẩn danh hóa PII không thể hoàn tác.'];
            } else {
                $res = boPseudonymizeRetentionBoundUser($db, $actorId, $actorRole, $pUid, $pReason, $pTicket !== '' ? $pTicket : null);
            }
        } elseif ($action === 'quick_toggle_status') {
            $tid    = (int)($_POST['target_user_id'] ?? 0);
            $newSt  = trim((string)($_POST['trang_thai'] ?? ''));
            $lyDo   = trim((string)($_POST['ly_do'] ?? ''));
            $detail = $tid > 0 ? getUserDetailForAdmin($db, $tid) : null;
            if (!$detail) {
                $res = ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy tài khoản người dùng.'];
            } else {
                $uRec = $detail['user'];
                $res = updateUserAccountByAdmin($db, $actorId, $actorRole, [
                    'target_user_id'  => $tid,
                    'ho_ten'          => (string)$uRec['Ho_Ten'],
                    'so_dien_thoai'   => (string)($uRec['So_Dien_Thoai'] ?? ''),
                    'vai_tro'         => (string)$uRec['Vai_Tro'],
                    'trang_thai'      => $newSt,
                    'assigned_hotels' => $detail['assigned_ids'],
                    'ly_do'           => $lyDo,
                ]);
            }
        } else {
            $res = updateUserAccountByAdmin($db, $actorId, $actorRole, $_POST);
        }
        if (!empty($res['success'])) {
            $actionSuccess = $res['message'];
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = $res['message'] ?? 'Không thể cập nhật tài khoản.';
        }
    }
}

$filters = [
    'keyword' => is_string($_GET['keyword'] ?? null) ? trim((string)$_GET['keyword']) : '',
    'role'    => is_string($_GET['role'] ?? null) ? trim((string)$_GET['role']) : '',
    'status'  => is_string($_GET['status'] ?? null) ? trim((string)$_GET['status']) : '',
];
$users     = getUsersForAdmin($db, $filters);
$allHotels = $db->query('SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai FROM KHACHSAN ORDER BY Ma_Khach_San ASC')->fetchAll(PDO::FETCH_ASSOC);

// Real-time 4-role & status KPI counts across entire NGUOIDUNG table (Hình 5.29)
$kpiUsers = [
    'total'       => 0,
    'admin'       => 0,
    'operator'    => 0,
    'hotel_admin' => 0,
    'customer'    => 0,
    'active'      => 0,
    'locked'      => 0,
    'inactive'    => 0,
];
foreach ($db->query('SELECT Vai_Tro, Trang_Thai, COUNT(*) AS cnt FROM NGUOIDUNG GROUP BY Vai_Tro, Trang_Thai')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $c = (int)$row['cnt'];
    $kpiUsers['total'] += $c;
    $rk = (string)$row['Vai_Tro'];
    $sk = (string)$row['Trang_Thai'];
    if (isset($kpiUsers[$rk])) $kpiUsers[$rk] += $c;
    if (isset($kpiUsers[$sk])) $kpiUsers[$sk] += $c;
}
$activePct = $kpiUsers['total'] > 0 ? round(($kpiUsers['active'] / $kpiUsers['total']) * 100, 1) : 0.0;

$editUid    = is_scalar($_REQUEST['edit_user_id'] ?? null) ? (int)$_REQUEST['edit_user_id'] : (is_scalar($_POST['target_user_id'] ?? null) ? (int)$_POST['target_user_id'] : 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array(trim((string)($_POST['action'] ?? '')), ['update_user', 'pseudonymize_user'], true)) {
    $editUid = is_scalar($_GET['edit_user_id'] ?? null) ? (int)$_GET['edit_user_id'] : 0;
}
$editDetail      = $editUid > 0 ? getUserDetailForAdmin($db, $editUid) : null;
$editPdplSummary = ($editDetail && $editUid > 0) ? boGetUserPdplRetentionSummary($db, $editUid) : null;
$prefillPrvCode  = is_string($_GET['prv_ticket'] ?? null) ? trim((string)$_GET['prv_ticket']) : '';
$auditLogs       = getUserAdminAuditHistory($db, 25);

// Localized role options (zero raw enum codes in display labels)
$roleLabelsVi = [
    'customer'    => 'Khách hàng',
    'hotel_admin' => 'Quản trị Khách sạn (Đối tác)',
    'operator'    => 'Nhân viên Vận hành',
    'admin'       => 'Quản trị viên Tổng',
];
$hotelStLabelsVi = [
    'active'    => 'Mở bán',
    'reference' => 'Tham khảo',
    'pending'   => 'Chờ duyệt',
    'inactive'  => 'Tạm ngưng',
];

$pageTitle = 'Quản lý tài khoản & phân quyền – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';

$fmtNum = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT  = static fn(?string $v): string => function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');
?>

<div class="ha-page">
    <!-- ═══ HEADER QUẢN LÝ TÀI KHOẢN (Nhóm 9 Hình 5.29) ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-users-gear"></i> QUẢN TRỊ TÀI KHOẢN &amp; PHÂN QUYỀN · TOÀN HỆ THỐNG</span>
            <h1>Quản lý Tài khoản Người dùng</h1>
            <p>
                Theo dõi toàn bộ tài khoản theo 4 nhóm vai trò, kiểm soát trạng thái hoạt động, khóa/mở tài khoản an toàn và phân công đa khách sạn cho Quản trị Khách sạn.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <button type="button" class="ha-btn ha-btn--primary ha-btn--sm" data-open-create-user="1">
                <i class="fa-solid fa-user-plus"></i> Tạo tài khoản mới
            </button>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><div><?= e($actionSuccess) ?></div></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><div><?= e($actionError) ?></div></div><?php endif; ?>
    <?php endif; ?>

    <!-- ═══ BENTO KPI 3 KHỐI (Nhóm 9 Hình 5.29: Tổng TK | 4 Vai trò | Tình trạng hệ thống) ═══ -->
    <section class="adm-bento-users">
        <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="ha-card ha-card--tight" style="text-decoration:none;display:flex;flex-direction:column;justify-content:space-between">
            <div style="display:flex;justify-content:space-between;align-items:center">
                <span style="font-size:12.5px;font-weight:700;color:#64748b">Tổng tài khoản</span>
                <span style="width:34px;height:34px;border-radius:10px;background:#eff6ff;color:#2563eb;display:inline-flex;align-items:center;justify-content:center">
                    <i class="fa-solid fa-users"></i>
                </span>
            </div>
            <div style="font-size:32px;font-weight:900;color:#0f172a;line-height:1.15;margin:10px 0 4px"><?= $fmtNum($kpiUsers['total']) ?></div>
            <div style="font-size:12px;color:#64748b">Toàn bộ người dùng trong hệ thống</div>
        </a>

        <div class="adm-bento-roles">
            <a href="<?= BASE_URL ?>admin/nguoi-dung/?role=admin" class="ha-card ha-card--tight" style="text-decoration:none;<?= $filters['role'] === 'admin' ? 'border-color:#0064D2;box-shadow:0 0 0 2px rgba(0,100,210,0.14)' : '' ?>">
                <div style="font-size:11.8px;font-weight:700;color:#475569">Admin Tổng</div>
                <div style="font-size:22px;font-weight:900;color:#0f172a;margin-top:4px"><?= $fmtNum($kpiUsers['admin']) ?></div>
                <div style="font-size:11px;color:#64748b">Quản trị toàn sàn</div>
            </a>
            <a href="<?= BASE_URL ?>admin/nguoi-dung/?role=operator" class="ha-card ha-card--tight" style="text-decoration:none;<?= $filters['role'] === 'operator' ? 'border-color:#0064D2;box-shadow:0 0 0 2px rgba(0,100,210,0.14)' : '' ?>">
                <div style="font-size:11.8px;font-weight:700;color:#475569">Vận hành</div>
                <div style="font-size:22px;font-weight:900;color:#0f172a;margin-top:4px"><?= $fmtNum($kpiUsers['operator']) ?></div>
                <div style="font-size:11px;color:#64748b">Điều phối &amp; kiểm duyệt</div>
            </a>
            <a href="<?= BASE_URL ?>admin/nguoi-dung/?role=hotel_admin" class="ha-card ha-card--tight" style="text-decoration:none;<?= $filters['role'] === 'hotel_admin' ? 'border-color:#0064D2;box-shadow:0 0 0 2px rgba(0,100,210,0.14)' : '' ?>">
                <div style="font-size:11.8px;font-weight:700;color:#475569">Quản trị KS</div>
                <div style="font-size:22px;font-weight:900;color:#0f172a;margin-top:4px"><?= $fmtNum($kpiUsers['hotel_admin']) ?></div>
                <div style="font-size:11px;color:#64748b">Đối tác khách sạn</div>
            </a>
            <a href="<?= BASE_URL ?>admin/nguoi-dung/?role=customer" class="ha-card ha-card--tight" style="text-decoration:none;<?= $filters['role'] === 'customer' ? 'border-color:#0064D2;box-shadow:0 0 0 2px rgba(0,100,210,0.14)' : '' ?>">
                <div style="font-size:11.8px;font-weight:700;color:#475569">Khách hàng</div>
                <div style="font-size:22px;font-weight:900;color:#0f172a;margin-top:4px"><?= $fmtNum($kpiUsers['customer']) ?></div>
                <div style="font-size:11px;color:#64748b">Đặt phòng trên sàn</div>
            </a>
        </div>

        <div class="ha-card ha-card--tight adm-bento-health">
            <div style="font-size:13px;font-weight:800;color:#0f172a;margin-bottom:10px">Tình trạng hoạt động</div>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:6px">
                <span style="color:#15803d;font-weight:700"><i class="fa-solid fa-circle" style="font-size:8px"></i> Đang hoạt động</span>
                <strong><?= $fmtNum($kpiUsers['active']) ?></strong>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:6px">
                <span style="color:#dc2626;font-weight:700"><i class="fa-solid fa-circle" style="font-size:8px"></i> Đang khóa</span>
                <strong><?= $fmtNum($kpiUsers['locked']) ?></strong>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:10px">
                <span style="color:#64748b;font-weight:700"><i class="fa-solid fa-circle" style="font-size:8px"></i> Tạm ngưng</span>
                <strong><?= $fmtNum($kpiUsers['inactive']) ?></strong>
            </div>
            <div class="adm-progress-track">
                <div class="adm-progress-fill" style="width:<?= $activePct ?>%"></div>
            </div>
            <div style="font-size:11.5px;color:#64748b;margin-top:6px"><?= $activePct ?>% tài khoản đang ở trạng thái hoạt động</div>
        </div>
    </section>

    <!-- ═══ BỘ LỌC TRUY VẤN TÀI KHOẢN (Nhóm 9 Hình 5.29) ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/nguoi-dung/" class="adm-filter-bar adm-filter-bar--4">
            <div class="adm-filter-field">
                <label class="ha-label" for="usrKeyword">Tìm kiếm họ tên, email hoặc SĐT</label>
                <input id="usrKeyword" type="text" name="keyword" value="<?= e($filters['keyword']) ?>" placeholder="Nhập họ tên, email hoặc số điện thoại..." class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="usrRole">Lọc theo vai trò</label>
                <select id="usrRole" name="role" class="ha-select">
                    <option value="">Tất cả vai trò</option>
                    <?php foreach ($roleLabelsVi as $rk => $rl): ?>
                    <option value="<?= e($rk) ?>" <?= $filters['role'] === $rk ? 'selected' : '' ?>><?= e($rl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="usrStatus">Trạng thái tài khoản</label>
                <select id="usrStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>Đang hoạt động</option>
                    <option value="locked" <?= $filters['status'] === 'locked' ? 'selected' : '' ?>>Đã khóa</option>
                    <option value="inactive" <?= $filters['status'] === 'inactive' ? 'selected' : '' ?>>Tạm ngưng</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-filter"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
            </div>
        </form>
    </section>

    <!-- ═══ MODAL POPUP PHÂN QUYỀN & PHÂN CÔNG ĐA KHÁCH SẠN ═══ -->
    <?php if ($editDetail):
        $eu            = $editDetail['user'];
        $assignedIds   = $editDetail['assigned_ids'];
        $euProv        = strtolower((string)($eu['Auth_Provider'] ?? 'local'));
        $userCloseUrl  = BASE_URL . 'admin/nguoi-dung/';
    ?>
    <div class="ha-bk-modal-backdrop" id="admEditUserModal" role="dialog" aria-modal="true" aria-label="Cập nhật phân quyền tài khoản #<?= (int)$eu['Ma_Nguoi_Dung'] ?>" data-close-url="<?= e($userCloseUrl) ?>">
    <div class="ha-bk-modal-dialog" style="display:flex;flex-direction:column;gap:18px">
    <section id="editUserCard">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-user-pen"></i> CẬP NHẬT PHÂN QUYỀN &amp; PHẠM VI KHÁCH SẠN</span>
                <h2 class="ha-card-title">
                    Tài khoản #<?= (int)$eu['Ma_Nguoi_Dung'] ?> · <?= e($eu['Ho_Ten']) ?> (<?= e($eu['Email']) ?>)
                </h2>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <span class="ha-badge <?= $euProv === 'google' ? 'ha-badge--red' : 'ha-badge--slate' ?>">
                    <i class="fa-<?= $euProv === 'google' ? 'brands fa-google' : 'solid fa-envelope' ?>"></i>
                    <?= $euProv === 'google' ? 'Đăng nhập Google' : 'Đăng nhập Email' ?>
                </span>
                <a href="<?= e($userCloseUrl) ?>" class="ha-btn ha-btn--soft ha-btn--sm" title="Đóng (Esc)"><i class="fa-solid fa-xmark"></i> Đóng</a>
            </div>
        </div>

        <form method="POST" action="<?= BASE_URL ?>admin/nguoi-dung/?edit_user_id=<?= (int)$eu['Ma_Nguoi_Dung'] ?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="update_user">
            <input type="hidden" name="target_user_id" value="<?= (int)$eu['Ma_Nguoi_Dung'] ?>">

            <div>
                <label class="ha-label">Họ tên *</label>
                <input type="text" name="ho_ten" required value="<?= e($eu['Ho_Ten']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label">Số điện thoại</label>
                <input type="text" name="so_dien_thoai" value="<?= e((string)($eu['So_Dien_Thoai'] ?? '')) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label">Vai trò hệ thống *</label>
                <select name="vai_tro" class="ha-select">
                    <?php foreach ($roleLabelsVi as $rk => $rl): ?>
                    <option value="<?= e($rk) ?>" <?= $eu['Vai_Tro'] === $rk ? 'selected' : '' ?>><?= e($rl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Trạng thái tài khoản *</label>
                <select name="trang_thai" class="ha-select">
                    <option value="active" <?= $eu['Trang_Thai'] === 'active' ? 'selected' : '' ?>>Đang hoạt động</option>
                    <option value="locked" <?= $eu['Trang_Thai'] === 'locked' ? 'selected' : '' ?>>Khóa tài khoản</option>
                    <option value="inactive" <?= $eu['Trang_Thai'] === 'inactive' ? 'selected' : '' ?>>Tạm ngưng</option>
                </select>
            </div>

            <div style="grid-column:1 / -1">
                <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px">
                    <label class="ha-label" style="margin:0">
                        Phân công khách sạn quản lý (<span id="assignedHotelCountBadge" style="color:#2563eb"><?= count($assignedIds) ?></span> khách sạn đang chọn — áp dụng cho vai trò Quản trị Khách sạn)
                    </label>
                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                        <label class="sr-only" for="hotelAssignFilterInput">Tìm nhanh mã hoặc tên khách sạn</label>
                        <input type="text" id="hotelAssignFilterInput" placeholder="Tìm nhanh mã hoặc tên khách sạn..."
                               class="ha-input" style="padding:6px 10px;font-size:12.2px;width:220px">
                        <label style="display:inline-flex;align-items:center;gap:5px;font-size:12px;color:#475569;cursor:pointer">
                            <input type="checkbox" id="chkOnlySelectedHotels">
                            <span>Chỉ hiện KS đã chọn</span>
                        </label>
                    </div>
                </div>
                <div class="adm-assign-scroll" id="hotelAssignScrollBox">
                    <?php foreach ($allHotels as $h):
                        $isChk   = in_array((int)$h['Ma_Khach_San'], $assignedIds, true);
                        $hStVi   = $hotelStLabelsVi[(string)$h['Trang_Thai']] ?? 'Khác';
                    ?>
                    <label class="adm-assign-item <?= $isChk ? 'is-checked' : '' ?>"
                           data-search="<?= e(mb_strtolower('#' . (int)$h['Ma_Khach_San'] . ' ' . $h['Ten_Khach_San'] . ' ' . $hStVi, 'UTF-8')) ?>">
                        <input type="checkbox" name="assigned_hotels[]" value="<?= (int)$h['Ma_Khach_San'] ?>"
                               <?= $isChk ? 'checked' : '' ?>>
                        <span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                            <strong>#<?= (int)$h['Ma_Khach_San'] ?></strong> · <?= e($h['Ten_Khach_San']) ?>
                            <small style="color:#64748b">(<?= e($hStVi) ?>)</small>
                        </span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                function updateHotelAssignBadge(cb) {
                    if (cb && cb.closest('.adm-assign-item')) {
                        cb.closest('.adm-assign-item').classList.toggle('is-checked', cb.checked);
                    }
                    var cnt = document.querySelectorAll('#hotelAssignScrollBox input[type="checkbox"]:checked').length;
                    var b = document.getElementById('assignedHotelCountBadge');
                    if (b) b.textContent = String(cnt);
                }
                function filterHotelAssignList() {
                    var q = (document.getElementById('hotelAssignFilterInput') ? document.getElementById('hotelAssignFilterInput').value : '').trim().toLowerCase();
                    var onlySel = !!(document.getElementById('chkOnlySelectedHotels') && document.getElementById('chkOnlySelectedHotels').checked);
                    document.querySelectorAll('#hotelAssignScrollBox .adm-assign-item').forEach(function(lbl) {
                        var cb = lbl.querySelector('input[type="checkbox"]');
                        var text = lbl.getAttribute('data-search') || '';
                        var matchQ = !q || text.indexOf(q) !== -1;
                        var matchSel = !onlySel || (cb && cb.checked);
                        lbl.style.display = (matchQ && matchSel) ? 'flex' : 'none';
                    });
                }
                document.addEventListener('DOMContentLoaded', function () {
                    var fInp = document.getElementById('hotelAssignFilterInput');
                    if (fInp) fInp.addEventListener('input', filterHotelAssignList);
                    var chkOnly = document.getElementById('chkOnlySelectedHotels');
                    if (chkOnly) chkOnly.addEventListener('change', filterHotelAssignList);
                    var scrollBox = document.getElementById('hotelAssignScrollBox');
                    if (scrollBox) {
                        scrollBox.addEventListener('change', function (ev) {
                            if (ev.target && ev.target.type === 'checkbox') {
                                updateHotelAssignBadge(ev.target);
                            }
                        });
                    }
                });
                </script>
            </div>

            <div style="grid-column:1 / -1">
                <label class="ha-label">Lý do thay đổi phân quyền / trạng thái * (Tối thiểu 5 ký tự)</label>
                <input type="text" name="ly_do" required minlength="5" placeholder="VD: Cập nhật phạm vi quản lý khách sạn hoặc khóa tài khoản theo yêu cầu kiểm duyệt..." class="ha-input">
            </div>

            <div style="grid-column:1 / -1;display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/nguoi-dung/" class="ha-btn ha-btn--soft ha-btn--sm">Đóng</a>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu thay đổi phân quyền</button>
            </div>
        </form>
    </section>

    <?php if ($editPdplSummary && !empty($editPdplSummary['found'])):
        $epc      = $editPdplSummary['counts'];
        $epIsSelf = ((int)$eu['Ma_Nguoi_Dung'] === $actorId);
        $epRec    = (string)$editPdplSummary['recommended_action'];
        $epBg     = $epRec === 'hard_delete' ? '#ecfdf5' : ($epRec === 'pseudonymize' ? '#eff6ff' : ($epRec === 'already_pseudonymized' ? '#f1f5f9' : '#fff1f2'));
        $epFg     = $epRec === 'hard_delete' ? '#065f46' : ($epRec === 'pseudonymize' ? '#1e40af' : ($epRec === 'already_pseudonymized' ? '#475569' : '#9f1239'));
        $epBd     = $epRec === 'hard_delete' ? '#a7f3d0' : ($epRec === 'pseudonymize' ? '#bfdbfe' : ($epRec === 'already_pseudonymized' ? '#cbd5e1' : '#fecdd3'));
    ?>
    <section class="ha-card" id="pdplActionCard" style="border:1.5px solid #c4b5fd;background:#fdfcff">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow" style="color:#6d28d9"><i class="fa-solid fa-user-shield"></i> QUẢN TRỊ DỮ LIỆU CÁ NHÂN · PDPL 91/2025/QH15 &amp; LUẬT KẾ TOÁN 88/2015/QH13</span>
                <h2 class="ha-card-title">Kiểm tra Lưu trữ Chứng từ &amp; Ẩn danh hóa PII — TK #<?= (int)$eu['Ma_Nguoi_Dung'] ?></h2>
            </div>
            <?php if (!$epIsSelf && !empty($editPdplSummary['pseudonymize_allowed'])): ?>
            <button type="button"
                    class="ha-btn ha-btn--sm ha-btn--primary"
                    data-pseudonymize-uid="<?= (int)$eu['Ma_Nguoi_Dung'] ?>"
                    data-pseudonymize-name="<?= e((string)$eu['Ho_Ten']) ?>"
                    data-pseudonymize-ticket="<?= e($prefillPrvCode) ?>">
                <i class="fa-solid fa-user-secret"></i> Ẩn danh hóa PII (PDPL)
            </button>
            <?php endif; ?>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-bottom:12px;font-size:12.4px">
            <div style="background:#fff;border:1px solid #e9d5ff;border-radius:10px;padding:10px">
                <div style="color:#64748b">Đơn đặt phòng</div>
                <strong style="font-size:17px;color:#0f172a"><?= (int)$epc['datphong_total'] ?></strong>
                <div style="font-size:11.5px;color:<?= (int)$epc['datphong_active_or_instay'] > 0 ? '#dc2626' : '#15803d' ?>;font-weight:700"><?= (int)$epc['datphong_active_or_instay'] ?> đang ở / sắp nhận</div>
            </div>
            <div style="background:#fff;border:1px solid #e9d5ff;border-radius:10px;padding:10px">
                <div style="color:#64748b">Thanh toán / Hoàn tiền</div>
                <strong style="font-size:17px;color:#0f172a"><?= (int)$epc['thanhtoan_total'] ?> TT · <?= (int)$epc['hoantien_total'] ?> HT</strong>
                <div style="font-size:11.5px;color:<?= (int)$epc['hoantien_open'] > 0 ? '#dc2626' : '#15803d' ?>;font-weight:700"><?= (int)$epc['hoantien_open'] ?> hoàn tiền đang mở</div>
            </div>
            <div style="background:#fff;border:1px solid #e9d5ff;border-radius:10px;padding:10px">
                <div style="color:#64748b">Hỗ trợ / Tranh chấp</div>
                <strong style="font-size:17px;color:#0f172a"><?= (int)$epc['lien_he_hotro_open_disputes'] ?> khiếu nại mở</strong>
                <div style="font-size:11.5px;color:#64748b"><?= (int)$epc['yeu_cau_dat_phong_open'] ?> yêu cầu tư vấn mở</div>
            </div>
            <div style="background:#fff;border:1px solid #e9d5ff;border-radius:10px;padding:10px">
                <div style="color:#64748b">Lịch sử tương tác</div>
                <strong style="font-size:16px;color:#0f172a"><?= (int)$epc['danhgia_total'] ?> ĐG · <?= (int)$epc['tinnhan_khachsan_total'] ?> TN</strong>
                <div style="font-size:11.5px;color:#64748b"><?= (int)$epc['lich_su_quan_tri_total'] ?> nhật ký quản trị</div>
            </div>
            <div style="background:#fff;border:1px solid #e9d5ff;border-radius:10px;padding:10px">
                <div style="color:#64748b">PII tùy chọn sẽ xóa</div>
                <strong style="font-size:16px;color:#0f172a"><?= (int)$epc['hanh_khach_luu_total'] ?> HK · <?= (int)$epc['yeuthich_total'] ?> YT</strong>
                <div style="font-size:11.5px;color:#64748b"><?= (int)$epc['khachsan_da_xem_total'] ?> lịch sử đã xem</div>
            </div>
        </div>

        <div style="background:<?= e($epBg) ?>;color:<?= e($epFg) ?>;border:1px solid <?= e($epBd) ?>;border-radius:10px;padding:10px 12px;font-size:12.8px">
            <strong>Kết luận thẩm định:</strong> <?= e((string)$editPdplSummary['verdict_vi']) ?>
            <?php if (!empty($editPdplSummary['pseudonymize_blockers'])): ?>
            <div style="margin-top:4px;font-size:12px"><strong>Đang chặn ẩn danh hóa:</strong> <?= e(implode('; ', $editPdplSummary['pseudonymize_blockers'])) ?>.</div>
            <?php endif; ?>
            <div style="margin-top:4px;font-size:11.8px;opacity:.9">
                Ẩn danh hóa sẽ thay <code>Ho_Ten</code>, <code>Email</code> sang định danh ẩn danh, xóa <code>So_Dien_Thoai</code>/<code>Ngay_Sinh</code>/<code>Dia_Chi</code>/<code>Anh_Dai_Dien</code>/<code>HANH_KHACH_LUU</code>/<code>YEUTHICH_KHACHSAN</code>/<code>KHACHSAN_DA_XEM</code>, khóa đăng nhập vĩnh viễn và <strong>bảo toàn 100%</strong> <code>DATPHONG</code>, <code>THANHTOAN</code>, <code>HOANTIEN</code>, <code>LICH_SU_QUAN_TRI_TAI_KHOAN</code>, <code>SECURITY_AUDIT_LOG</code>.
            </div>
        </div>
    </section>
    <?php endif; ?>
    </div>
    </div>
    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
    (function () {
        var modal = document.getElementById('admEditUserModal');
        if (!modal) return;
        var closeUrl = modal.getAttribute('data-close-url') || '';
        document.body.style.overflow = 'hidden';
        modal.addEventListener('click', function (e) {
            if (e.target === modal && closeUrl) window.location.href = closeUrl;
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || !closeUrl) return;
            var subOpen = document.querySelector('.ha-modal-backdrop.is-open, .ha-modal-backdrop[aria-hidden="false"]');
            if (!subOpen) window.location.href = closeUrl;
        });
    })();
    </script>
    <?php endif; ?>

    <!-- ═══ DANH SÁCH TÀI KHOẢN (Nhóm 9 Hình 5.29) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách Tài khoản (<?= count($users) ?>)</h2>
                <p class="ha-card-sub">Quản lý thông tin liên hệ, phương thức đăng nhập, vai trò, trạng thái và phạm vi khách sạn được giao.</p>
            </div>
            <span class="ha-badge ha-badge--blue">Tổng hiển thị: <?= count($users) ?></span>
        </div>

        <?php if (empty($users)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Không tìm thấy tài khoản phù hợp', 'Thử thay đổi từ khóa tìm kiếm hoặc đặt lại bộ lọc vai trò, trạng thái.', 'fa-users-slash', 'Xem tất cả tài khoản', BASE_URL . 'admin/nguoi-dung/')
                : '<div class="ha-empty"><p>Không có tài khoản nào phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:62px">Mã</th>
                        <th>Người dùng &amp; Liên hệ</th>
                        <th style="width:110px">Đăng nhập</th>
                        <th style="width:125px">Vai trò</th>
                        <th style="width:120px">Trạng thái</th>
                        <th style="width:130px">Đăng nhập cuối</th>
                        <th style="width:125px">KS / Đơn</th>
                        <th class="adm-col-actions" style="width:185px">Điều khiển</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u):
                        $uid       = (int)$u['Ma_Nguoi_Dung'];
                        $prov      = strtolower((string)($u['Auth_Provider'] ?? 'local'));
                        $roleKey   = (string)$u['Vai_Tro'];
                        $statusKey = (string)$u['Trang_Thai'];
                        $isSelf    = ($uid === $actorId);
                        $initial   = mb_strtoupper(mb_substr(trim((string)$u['Ho_Ten']), 0, 1, 'UTF-8'), 'UTF-8') ?: 'U';
                    ?>
                    <tr>
                        <td><strong>#<?= $uid ?></strong></td>
                        <td>
                            <div style="display:flex;align-items:center;gap:10px;min-width:0">
                                <span class="adm-avatar-circle"><?= e($initial) ?></span>
                                <div style="min-width:0">
                                    <div style="font-weight:800;color:#0f172a">
                                        <?= e($u['Ho_Ten']) ?>
                                        <?php if ($isSelf): ?><span class="ha-badge ha-badge--blue" style="margin-left:4px;font-size:10px;padding:1px 6px">Bạn</span><?php endif; ?>
                                    </div>
                                    <div style="font-size:11.8px;color:#64748b;word-break:break-word">
                                        <?= e($u['Email']) ?><?= !empty($u['So_Dien_Thoai']) ? (' · ' . e((string)$u['So_Dien_Thoai'])) : '' ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?php if ($prov === 'google'): ?>
                                <span class="ha-badge ha-badge--red"><i class="fa-brands fa-google"></i> Google</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-envelope"></i> Email</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderRoleBadge')
                                ? admRenderRoleBadge($roleKey)
                                : '<span class="ha-badge ha-badge--blue">' . e($roleLabelsVi[$roleKey] ?? $roleKey) . '</span>' ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('user', $statusKey)
                                : '<span class="ha-badge ha-badge--green">' . e($statusKey) . '</span>' ?>
                        </td>
                        <td class="adm-nowrap" style="font-size:11.8px;color:#475569">
                            <?php
                            $lastLoginVal = $hasLastLoginCol ? trim((string)($u['Lan_Dang_Nhap_Cuoi'] ?? '')) : '';
                            ?>
                            <?= $lastLoginVal !== '' ? e($fmtDT($lastLoginVal)) : '<span style="color:#94a3b8">Chưa ghi nhận</span>' ?>
                        </td>
                        <td class="adm-nowrap">
                            <strong><?= (int)$u['So_KS_Phan_Cong'] ?></strong> KS · <?= (int)$u['So_Don_Dat'] ?> đơn
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <a href="<?= BASE_URL ?>admin/nguoi-dung/?edit_user_id=<?= $uid ?>#editUserCard" class="ha-btn ha-btn--outline ha-btn--sm">
                                    <i class="fa-solid fa-pen"></i> Sửa
                                </a>
                                <?php if (!$isSelf): ?>
                                    <?php $nextToggleSt = $statusKey === 'active' ? 'locked' : 'active'; ?>
                                    <div class="adm-action-menu">
                                        <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                            Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                        </button>
                                        <div class="adm-action-menu-list" role="menu">
                                            <button type="button"
                                                    class="adm-action-menu-item"
                                                    role="menuitem"
                                                    data-quick-lock-uid="<?= $uid ?>"
                                                    data-quick-lock-name="<?= e((string)$u['Ho_Ten']) ?>"
                                                    data-quick-lock-status="<?= e($nextToggleSt) ?>">
                                                <i class="fa-solid <?= $statusKey === 'active' ? 'fa-lock' : 'fa-lock-open' ?>"></i>
                                                <?= $statusKey === 'active' ? 'Khóa tài khoản' : 'Mở khóa tài khoản' ?>
                                            </button>
                                            <?php if (!boIsUserPseudonymizedRow($u)): ?>
                                            <button type="button"
                                                    class="adm-action-menu-item"
                                                    role="menuitem"
                                                    data-pseudonymize-uid="<?= $uid ?>"
                                                    data-pseudonymize-name="<?= e((string)$u['Ho_Ten']) ?>"
                                                    data-pseudonymize-ticket="">
                                                <i class="fa-solid fa-user-secret"></i>
                                                Ẩn danh hóa PII (PDPL)
                                            </button>
                                            <?php endif; ?>
                                            <form method="POST" action="<?= BASE_URL ?>admin/nguoi-dung/" style="margin:0"
                                                  data-adm-confirm="Xác nhận xóa tài khoản #<?= $uid ?> (<?= e($u['Ho_Ten']) ?>)? Hệ thống sẽ tự động chặn nếu tài khoản đã có dữ liệu phát sinh."
                                                  data-adm-confirm-title="Xóa tài khoản an toàn"
                                                  data-adm-confirm-tone="danger">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                <input type="hidden" name="action" value="delete_user">
                                                <input type="hidden" name="target_user_id" value="<?= $uid ?>">
                                                <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem">
                                                    <i class="fa-solid fa-trash"></i> Xóa tài khoản
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ LỊCH SỬ THAY ĐỔI TÀI KHOẢN & PHÂN QUYỀN ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i> Lịch sử Thay đổi Tài khoản &amp; Phân quyền (<?= count($auditLogs) ?>)</h2>
                <p class="ha-card-sub">Lưu vết đầy đủ mọi thao tác đổi vai trò, khóa/mở tài khoản và phân công khách sạn.</p>
            </div>
        </div>
        <?php if (empty($auditLogs)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có lịch sử quản trị tài khoản', 'Các thay đổi vai trò, trạng thái hoặc phân công khách sạn sẽ được ghi nhận tại đây.', 'fa-clock-rotate-left')
                : '<div class="ha-empty"><p>Chưa có lịch sử quản trị tài khoản nào.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:135px">Thời điểm</th>
                        <th style="width:155px">Người thực hiện</th>
                        <th>Tài khoản bị tác động</th>
                        <th style="width:210px">Vai trò trước → sau</th>
                        <th style="width:190px">Trạng thái trước → sau</th>
                        <th>Lý do</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditLogs as $lg): ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)$lg['Ngay_Thuc_Hien'])) ?></td>
                        <td><strong><?= e($lg['Ten_Nguoi_Thuc_Hien']) ?></strong></td>
                        <td>
                            <strong><?= e($lg['Ten_Tai_Khoan']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= e($lg['Email_Tai_Khoan']) ?></div>
                        </td>
                        <td>
                            <?= function_exists('admRenderRoleBadge') ? admRenderRoleBadge((string)$lg['Vai_Tro_Truoc']) : e((string)$lg['Vai_Tro_Truoc']) ?>
                            →
                            <?= function_exists('admRenderRoleBadge') ? admRenderRoleBadge((string)$lg['Vai_Tro_Sau']) : e((string)$lg['Vai_Tro_Sau']) ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('user', (string)$lg['Trang_Thai_Truoc']) : e((string)$lg['Trang_Thai_Truoc']) ?>
                            →
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('user', (string)$lg['Trang_Thai_Sau']) : e((string)$lg['Trang_Thai_Sau']) ?>
                        </td>
                        <td style="white-space:normal;word-break:break-word"><?= e((string)$lg['Ly_Do']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Modal Tạo tài khoản mới (WR-ADM-006) -->
<div class="ha-modal-backdrop" id="admCreateUserModal" aria-hidden="true">
    <div class="ha-modal ha-modal--lg" role="dialog" aria-modal="true" aria-labelledby="admCreateUserTitle">
        <div class="ha-modal-head">
            <h3 id="admCreateUserTitle" style="margin:0;font-size:16px;font-weight:800"><i class="fa-solid fa-user-plus" style="color:#2563eb;margin-right:6px"></i>Tạo tài khoản mới</h3>
            <button type="button" class="adm-icon-btn adm-icon-btn--slate" data-adm-modal-close="admCreateUserModal" data-ha-modal-close="admCreateUserModal" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/nguoi-dung/">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="create_user">
            <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                <div>
                    <label class="ha-label" for="cuHoTen">Họ tên *</label>
                    <input id="cuHoTen" type="text" name="ho_ten" required maxlength="100" placeholder="VD: Nguyễn Văn A" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="cuEmail">Email đăng nhập *</label>
                    <input id="cuEmail" type="email" name="email" required maxlength="100" placeholder="vd@bookingone.vn" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="cuPhone">Số điện thoại</label>
                    <input id="cuPhone" type="text" name="so_dien_thoai" maxlength="20" placeholder="09xxxxxxxx" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="cuRole">Vai trò hệ thống *</label>
                    <select id="cuRole" name="vai_tro" class="ha-select">
                        <?php foreach ($roleLabelsVi as $rk => $rl): ?>
                        <option value="<?= e($rk) ?>" <?= $rk === 'operator' ? 'selected' : '' ?>><?= e($rl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="cuPassword">Mật khẩu * (tối thiểu 8 ký tự)</label>
                    <input id="cuPassword" type="password" name="mat_khau" required minlength="8" maxlength="128" autocomplete="new-password" placeholder="Tối thiểu 8 ký tự" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="cuPassword2">Xác nhận mật khẩu *</label>
                    <input id="cuPassword2" type="password" name="mat_khau_xac_nhan" required minlength="8" maxlength="128" autocomplete="new-password" placeholder="Nhập lại mật khẩu" class="ha-input">
                </div>
                <div style="grid-column:1 / -1;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:10px 12px">
                    <label for="cuForcePw" style="display:flex;align-items:flex-start;gap:9px;cursor:pointer;font-size:13px;color:#92400e;margin:0">
                        <input type="checkbox" id="cuForcePw" name="bat_buoc_doi_mat_khau" value="1" checked style="margin-top:3px;flex-shrink:0">
                        <span>
                            <strong>Bắt buộc đổi mật khẩu ở lần đăng nhập đầu tiên</strong>
                            <small style="display:block;color:#b45309;margin-top:2px">
                                Tài khoản cấp mật khẩu tạm thời sẽ tự động chuyển tới trang Hồ sơ cá nhân để đặt mật khẩu mới (≥ 8 ký tự).
                            </small>
                        </span>
                    </label>
                </div>
                <div id="cuHotelsWrap" style="grid-column:1 / -1;display:none">
                    <label class="ha-label">Phân công khách sạn quản lý * (bắt buộc cho Quản trị Khách sạn)</label>
                    <div class="adm-assign-scroll" style="max-height:170px">
                        <?php foreach ($allHotels as $h):
                            $hStVi = $hotelStLabelsVi[(string)$h['Trang_Thai']] ?? 'Khác';
                        ?>
                        <label class="adm-assign-item">
                            <input type="checkbox" name="assigned_hotels[]" value="<?= (int)$h['Ma_Khach_San'] ?>">
                            <span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                                <strong>#<?= (int)$h['Ma_Khach_San'] ?></strong> · <?= e($h['Ten_Khach_San']) ?>
                                <small style="color:#64748b">(<?= e($hStVi) ?>)</small>
                            </span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" data-adm-modal-close="admCreateUserModal" data-ha-modal-close="admCreateUserModal">Hủy</button>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-user-check"></i> Tạo tài khoản</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Khóa / Mở khóa nhanh có ghi lý do kiểm toán -->
<div class="ha-modal-backdrop" id="admQuickLockModal" aria-hidden="true">
    <div class="ha-modal" role="dialog" aria-modal="true" aria-labelledby="admQuickLockTitle">
        <div class="ha-modal-head">
            <h3 id="admQuickLockTitle" style="margin:0;font-size:16px;font-weight:800">Khóa / Mở khóa tài khoản</h3>
            <button type="button" class="adm-icon-btn adm-icon-btn--slate" data-adm-modal-close="admQuickLockModal" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/nguoi-dung/">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="quick_toggle_status">
            <input type="hidden" name="target_user_id" id="qlTargetUserId" value="0">
            <input type="hidden" name="trang_thai" id="qlTargetStatus" value="locked">
            <div class="ha-modal-body">
                <p id="qlSummaryText" style="margin:0 0 12px;font-size:13.4px;color:#334155"></p>
                <label class="ha-label" for="qlReasonInput">Lý do thực hiện * (Tối thiểu 5 ký tự, lưu nhật ký kiểm toán)</label>
                <input id="qlReasonInput" type="text" name="ly_do" required minlength="5" placeholder="Nhập lý do khóa hoặc mở khóa tài khoản..." class="ha-input">
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" data-adm-modal-close="admQuickLockModal">Hủy</button>
                <button type="submit" id="qlSubmitBtn" class="ha-btn ha-btn--primary ha-btn--sm">Xác nhận</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Ẩn danh hóa PII (PDPL 91/2025/QH15) cho tài khoản có chứng từ lưu trữ -->
<div class="ha-modal-backdrop" id="admPseudonymizeModal" aria-hidden="true">
    <div class="ha-modal" role="dialog" aria-modal="true" aria-labelledby="admPseudoTitle">
        <div class="ha-modal-head">
            <h3 id="admPseudoTitle" style="margin:0;font-size:16px;font-weight:800;color:#4c1d95">
                <i class="fa-solid fa-user-secret" style="color:#6d28d9;margin-right:6px"></i>Ẩn danh hóa PII theo PDPL 91/2025/QH15
            </h3>
            <button type="button" class="adm-icon-btn adm-icon-btn--slate" data-adm-modal-close="admPseudonymizeModal" data-ha-modal-close="admPseudonymizeModal" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/nguoi-dung/">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="pseudonymize_user">
            <input type="hidden" name="target_user_id" id="psTargetUserId" value="0">
            <div class="ha-modal-body" style="display:flex;flex-direction:column;gap:10px">
                <p id="psSummaryText" style="margin:0;font-size:13.2px;color:#334155"></p>
                <div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:10px 12px;font-size:12.2px;color:#4c1d95;line-height:1.5">
                    <strong>Phạm vi xử lý kỹ thuật:</strong>
                    <ul style="margin:4px 0 0 18px;padding:0">
                        <li>Xóa sạch PII hồ sơ tùy chọn (SĐT, ngày sinh, địa chỉ, ảnh đại diện, Google Sub) và dữ liệu <code>HANH_KHACH_LUU</code>, <code>YEUTHICH_KHACHSAN</code>, <code>KHACHSAN_DA_XEM</code>.</li>
                        <li>Đổi họ tên → <code>Người dùng đã ẩn danh #ID</code>, email → <code>anon_ID@pseudonymized.bookingone.local</code>, khóa tài khoản vĩnh viễn.</li>
                        <li><strong>Bảo toàn 100%</strong> <code>DATPHONG</code>, <code>THANHTOAN</code>, <code>HOANTIEN</code>, <code>LICH_SU_QUAN_TRI_TAI_KHOAN</code>, <code>SECURITY_AUDIT_LOG</code> theo Luật Kế toán 88/2015/QH13.</li>
                        <li>Hệ thống tự động chặn (HTTP 409) nếu tài khoản còn đơn đang/sắp lưu trú, hoàn tiền đang mở hoặc khiếu nại chưa đóng.</li>
                    </ul>
                </div>
                <div>
                    <label class="ha-label" for="psTicketCodeInput">Mã phiếu yêu cầu PDPL (tùy chọn, VD: PRV-20261207-XXXX)</label>
                    <input id="psTicketCodeInput" type="text" name="ticket_code" maxlength="32" placeholder="PRV-..." class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="psReasonInput">Lý do &amp; căn cứ xử lý * (Tối thiểu 5 ký tự)</label>
                    <input id="psReasonInput" type="text" name="ly_do" required minlength="5" placeholder="VD: Xử lý yêu cầu xóa dữ liệu cá nhân theo phiếu PRV-..." class="ha-input">
                </div>
                <label style="display:flex;align-items:flex-start;gap:8px;font-size:12.6px;color:#991b1b;font-weight:700;cursor:pointer;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:8px 10px">
                    <input type="checkbox" name="confirm_pseudonymize" value="1" required style="margin-top:3px;flex-shrink:0">
                    <span>Tôi xác nhận thao tác ẩn danh hóa PII này không thể khôi phục thông tin liên hệ cũ và đã kiểm tra quyền xử lý PDPL.</span>
                </label>
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" data-adm-modal-close="admPseudonymizeModal" data-ha-modal-close="admPseudonymizeModal">Hủy</button>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-user-secret"></i> Xác nhận ẩn danh hóa PII</button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function openCreateUserModal() {
    var roleSel = document.getElementById('cuRole');
    if (roleSel) toggleCreateUserHotels(roleSel.value);
    if (typeof window.admOpenModal === 'function') {
        window.admOpenModal('admCreateUserModal');
    } else if (typeof window.haOpenModal === 'function') {
        window.haOpenModal('admCreateUserModal');
    } else {
        var m = document.getElementById('admCreateUserModal');
        if (m) m.classList.add('is-open');
    }
}
function toggleCreateUserHotels(roleVal) {
    var w = document.getElementById('cuHotelsWrap');
    if (w) w.style.display = (roleVal === 'hotel_admin') ? 'block' : 'none';
}
function openQuickLockModal(uid, name, nextStatus) {
    var titleEl  = document.getElementById('admQuickLockTitle');
    var sumEl    = document.getElementById('qlSummaryText');
    var uidEl    = document.getElementById('qlTargetUserId');
    var stEl     = document.getElementById('qlTargetStatus');
    var btnEl    = document.getElementById('qlSubmitBtn');
    var reasonEl = document.getElementById('qlReasonInput');
    if (!uidEl || !stEl) return;
    uidEl.value = String(uid);
    stEl.value  = nextStatus;
    if (reasonEl) reasonEl.value = '';
    if (nextStatus === 'locked') {
        if (titleEl) titleEl.textContent = 'Khóa tài khoản #' + uid;
        if (sumEl)   sumEl.textContent   = 'Tài khoản "' + name + '" sẽ bị khóa đăng nhập ngay lập tức và ghi vào nhật ký kiểm toán.';
        if (btnEl)   btnEl.textContent   = 'Xác nhận khóa tài khoản';
    } else {
        if (titleEl) titleEl.textContent = 'Mở khóa tài khoản #' + uid;
        if (sumEl)   sumEl.textContent   = 'Khôi phục trạng thái Đang hoạt động cho tài khoản "' + name + '".';
        if (btnEl)   btnEl.textContent   = 'Xác nhận mở khóa';
    }
    if (typeof window.admOpenModal === 'function') {
        window.admOpenModal('admQuickLockModal');
    } else {
        var m = document.getElementById('admQuickLockModal');
        if (m) m.classList.add('is-open');
    }
}
function openPseudonymizeModal(uid, name, ticketCode) {
    var uidEl    = document.getElementById('psTargetUserId');
    var sumEl    = document.getElementById('psSummaryText');
    var tkEl     = document.getElementById('psTicketCodeInput');
    var reasonEl = document.getElementById('psReasonInput');
    if (!uidEl) return;
    uidEl.value = String(uid);
    if (sumEl) {
        sumEl.textContent = 'Thực hiện ẩn danh hóa dữ liệu cá nhân (PII) và khóa tài khoản #' + uid + ' (' + name + ') theo Luật 91/2025/QH15.';
    }
    if (tkEl) tkEl.value = ticketCode || '';
    if (reasonEl) {
        reasonEl.value = ticketCode ? ('Xử lý yêu cầu xóa/ẩn danh dữ liệu cá nhân theo phiếu ' + ticketCode) : '';
    }
    if (typeof window.admOpenModal === 'function') {
        window.admOpenModal('admPseudonymizeModal');
    } else if (typeof window.haOpenModal === 'function') {
        window.haOpenModal('admPseudonymizeModal');
    } else {
        var m = document.getElementById('admPseudonymizeModal');
        if (m) m.classList.add('is-open');
    }
}
document.addEventListener('DOMContentLoaded', function () {
    var cuRole = document.getElementById('cuRole');
    if (cuRole) {
        cuRole.addEventListener('change', function () {
            toggleCreateUserHotels(cuRole.value);
        });
        toggleCreateUserHotels(cuRole.value);
    }
    document.addEventListener('click', function (ev) {
        var createBtn = ev.target && ev.target.closest ? ev.target.closest('[data-open-create-user]') : null;
        if (createBtn) {
            openCreateUserModal();
            return;
        }
        var pseudoBtn = ev.target && ev.target.closest ? ev.target.closest('[data-pseudonymize-uid]') : null;
        if (pseudoBtn) {
            var pUid = parseInt(pseudoBtn.getAttribute('data-pseudonymize-uid') || '0', 10);
            var pNm  = pseudoBtn.getAttribute('data-pseudonymize-name') || '';
            var pTk  = pseudoBtn.getAttribute('data-pseudonymize-ticket') || '';
            if (pUid > 0) openPseudonymizeModal(pUid, pNm, pTk);
            return;
        }
        var lockBtn = ev.target && ev.target.closest ? ev.target.closest('[data-quick-lock-uid]') : null;
        if (lockBtn) {
            var uid = parseInt(lockBtn.getAttribute('data-quick-lock-uid') || '0', 10);
            var nm = lockBtn.getAttribute('data-quick-lock-name') || '';
            var st = lockBtn.getAttribute('data-quick-lock-status') || 'locked';
            if (uid > 0) openQuickLockModal(uid, nm, st);
        }
    });
});
</script>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
