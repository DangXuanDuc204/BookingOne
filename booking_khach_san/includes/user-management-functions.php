<?php
/**
 * includes/user-management-functions.php
 * Quản lý Tài khoản & Phân quyền dành riêng cho Quản trị viên (admin).
 */

function getValidUserRoles(): array
{
    return [
        'customer'    => 'Khách hàng (customer)',
        'hotel_admin' => 'Chủ khách sạn / Đối tác (hotel_admin)',
        'operator'    => 'Nhân viên vận hành (operator)',
        'admin'       => 'Quản trị viên (admin)',
    ];
}

function getUsersForAdmin(PDO $db, array $filters = []): array
{
    $where  = ['1=1'];
    $params = [];

    $kw = trim((string)($filters['keyword'] ?? ''));
    if ($kw !== '') {
        $where[]        = '(u.Ho_Ten LIKE :kw1 OR u.Email LIKE :kw2 OR u.So_Dien_Thoai LIKE :kw3)';
        $params[':kw1'] = '%' . $kw . '%';
        $params[':kw2'] = '%' . $kw . '%';
        $params[':kw3'] = '%' . $kw . '%';
    }
    $role = trim((string)($filters['role'] ?? ''));
    if (in_array($role, ['customer', 'hotel_admin', 'operator', 'admin'], true)) {
        $where[]         = 'u.Vai_Tro = :role';
        $params[':role'] = $role;
    }
    $status = trim((string)($filters['status'] ?? ''));
    if (in_array($status, ['active', 'locked', 'inactive'], true)) {
        $where[]       = 'u.Trang_Thai = :st';
        $params[':st'] = $status;
    }

    $stmt = $db->prepare("
        SELECT u.*,
               (SELECT COUNT(*) FROM PHANCONG_ADMIN_KHACHSAN pak WHERE pak.Ma_Nguoi_Dung = u.Ma_Nguoi_Dung) AS So_KS_Phan_Cong,
               (SELECT COUNT(*) FROM DATPHONG dp WHERE dp.Ma_Nguoi_Dung = u.Ma_Nguoi_Dung) AS So_Don_Dat
        FROM   NGUOIDUNG u
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY u.Ma_Nguoi_Dung DESC
        LIMIT  100
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getUserDetailForAdmin(PDO $db, int $userId): ?array
{
    $st = $db->prepare('SELECT * FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
    $st->execute([':uid' => $userId]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return null;
    }

    $stAssign = $db->prepare("
        SELECT pak.Ma_Khach_San, k.Ten_Khach_San
        FROM   PHANCONG_ADMIN_KHACHSAN pak
        JOIN   KHACHSAN k ON k.Ma_Khach_San = pak.Ma_Khach_San
        WHERE  pak.Ma_Nguoi_Dung = :uid
        ORDER  BY pak.Ma_Khach_San ASC
    ");
    $stAssign->execute([':uid' => $userId]);
    $assignedHotels = $stAssign->fetchAll(PDO::FETCH_ASSOC);

    return [
        'user'            => $user,
        'assigned_hotels' => $assignedHotels,
        'assigned_ids'    => array_map(static fn(array $r): int => (int)$r['Ma_Khach_San'], $assignedHotels),
    ];
}

function updateUserAccountByAdmin(PDO $db, int $actorId, string $actorRole, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên mới được phân quyền và chỉnh sửa tài khoản.'];
    }

    $targetUid = (int)($input['target_user_id'] ?? 0);
    $hoTen     = trim((string)($input['ho_ten'] ?? ''));
    $sdt       = trim((string)($input['so_dien_thoai'] ?? ''));
    $newRole   = trim((string)($input['vai_tro'] ?? ''));
    $newStatus = trim((string)($input['trang_thai'] ?? ''));
    $lyDo      = trim((string)($input['ly_do'] ?? ''));
    $rawHotels = isset($input['assigned_hotels']) && is_array($input['assigned_hotels']) ? $input['assigned_hotels'] : [];
    $hotelIds  = array_values(array_unique(array_filter(array_map('intval', $rawHotels), static fn(int $x): bool => $x > 0)));

    if ($targetUid <= 0 || $hoTen === '' || mb_strlen($hoTen, 'UTF-8') > 100) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin tài khoản hoặc họ tên không hợp lệ.'];
    }
    if (!in_array($newRole, ['customer', 'hotel_admin', 'operator', 'admin'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vai trò phân quyền không hợp lệ.'];
    }
    if (!in_array($newStatus, ['active', 'locked', 'inactive'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái tài khoản không hợp lệ.'];
    }
    if ($lyDo === '' || mb_strlen($lyDo, 'UTF-8') < 5) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do thay đổi phân quyền/trạng thái (tối thiểu 5 ký tự).'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $stTarget = $db->prepare('SELECT * FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
        $stTarget->execute([':uid' => $targetUid]);
        $target = $stTarget->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy tài khoản người dùng.'];
        }

        $oldRole   = (string)$target['Vai_Tro'];
        $oldStatus = (string)$target['Trang_Thai'];

        // Chặn Admin tự khóa hoặc tự hạ quyền chính mình
        if ($targetUid === $actorId && $newStatus !== 'active') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Không được phép tự khóa tài khoản Quản trị viên đang đăng nhập.'];
        }
        if ($targetUid === $actorId && $newRole !== 'admin') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Không được phép tự hạ quyền Quản trị viên của chính mình.'];
        }

        // Bảo vệ Quản trị viên hoạt động cuối cùng
        if ($oldRole === 'admin' && $oldStatus === 'active' && ($newRole !== 'admin' || $newStatus !== 'active')) {
            $activeAdmins = (int)$db->query("SELECT COUNT(*) FROM NGUOIDUNG WHERE Vai_Tro = 'admin' AND Trang_Thai = 'active'")->fetchColumn();
            if ($activeAdmins <= 1) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Không thể khóa hoặc hạ quyền Quản trị viên hoạt động cuối cùng của hệ thống.'];
            }
        }

        // Kiểm tra phân công khách sạn khi cấp hotel_admin
        if ($newRole === 'hotel_admin') {
            $stDt = $db->prepare("SELECT COUNT(*) FROM DOITAC d JOIN KHACHSAN k ON k.Ma_Doi_Tac = d.Ma_Doi_Tac WHERE d.Ma_Nguoi_Dung = :uid AND d.Trang_Thai = 'active'");
            $stDt->execute([':uid' => $targetUid]);
            $hasActivePartnerHotel = (int)$stDt->fetchColumn() > 0;

            if (empty($hotelIds) && !$hasActivePartnerHotel) {
                if ($startedTx) $db->rollBack();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Khi cấp vai trò hotel_admin, phải chọn ít nhất 1 khách sạn để phân công trong PHANCONG_ADMIN_KHACHSAN.',
                ];
            }

            if (!empty($hotelIds)) {
                $inPh = implode(',', array_fill(0, count($hotelIds), '?'));
                $stChkKs = $db->prepare("SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San IN ({$inPh})");
                $stChkKs->execute($hotelIds);
                if ((int)$stChkKs->fetchColumn() !== count($hotelIds)) {
                    if ($startedTx) $db->rollBack();
                    return ['success' => false, 'http_status' => 400, 'message' => 'Danh sách khách sạn phân công chứa mã không tồn tại.'];
                }

                $db->prepare('DELETE FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid')->execute([':uid' => $targetUid]);
                $insAssign = $db->prepare('INSERT INTO PHANCONG_ADMIN_KHACHSAN (Ma_Nguoi_Dung, Ma_Khach_San) VALUES (:uid, :hid)');
                foreach ($hotelIds as $hid) {
                    $insAssign->execute([':uid' => $targetUid, ':hid' => $hid]);
                }
            }
        } elseif ($oldRole === 'hotel_admin' && $newRole !== 'hotel_admin') {
            // Thu hồi phân công khách sạn nếu hạ khỏi hotel_admin
            $db->prepare('DELETE FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid')->execute([':uid' => $targetUid]);
        }

        $db->prepare("
            UPDATE NGUOIDUNG
            SET Ho_Ten = :ht,
                So_Dien_Thoai = :sdt,
                Vai_Tro = :role,
                Trang_Thai = :st,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Nguoi_Dung = :uid
        ")->execute([
            ':ht'   => $hoTen,
            ':sdt'  => $sdt !== '' ? mb_substr($sdt, 0, 20, 'UTF-8') : null,
            ':role' => $newRole,
            ':st'   => $newStatus,
            ':uid'  => $targetUid,
        ]);

        $db->prepare("
            INSERT INTO LICH_SU_QUAN_TRI_TAI_KHOAN (
                Ma_Nguoi_Thuc_Hien, Ma_Nguoi_Dung_Bi_Tac_Dong, Hanh_Dong,
                Vai_Tro_Truoc, Vai_Tro_Sau, Trang_Thai_Truoc, Trang_Thai_Sau, Ly_Do, Ngay_Thuc_Hien
            ) VALUES (
                :actor, :target, 'update_user_role_status',
                :r_old, :r_new, :s_old, :s_new, :ly_do, NOW()
            )
        ")->execute([
            ':actor'  => $actorId,
            ':target' => $targetUid,
            ':r_old'  => $oldRole,
            ':r_new'  => $newRole,
            ':s_old'  => $oldStatus,
            ':s_new'  => $newStatus,
            ':ly_do'  => $lyDo,
        ]);

        if ($startedTx) {
            $db->commit();
        }
        return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật tài khoản #{$targetUid} ({$newRole} / {$newStatus})."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi cập nhật tài khoản.'];
    }
}

function deleteUserSafeByAdmin(PDO $db, int $actorId, string $actorRole, int $targetUid): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên mới được xóa tài khoản.'];
    }
    if ($targetUid <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã người dùng không hợp lệ.'];
    }
    if ($targetUid === $actorId) {
        return ['success' => false, 'http_status' => 409, 'message' => 'Không được phép tự xóa tài khoản của chính mình.'];
    }

    $st = $db->prepare('SELECT Vai_Tro, Trang_Thai FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
    $st->execute([':uid' => $targetUid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy tài khoản.'];
    }
    if (($u['Vai_Tro'] ?? '') === 'admin' && ($u['Trang_Thai'] ?? '') === 'active') {
        $activeAdmins = (int)$db->query("SELECT COUNT(*) FROM NGUOIDUNG WHERE Vai_Tro = 'admin' AND Trang_Thai = 'active'")->fetchColumn();
        if ($activeAdmins <= 1) {
            return ['success' => false, 'http_status' => 409, 'message' => 'Không thể xóa Quản trị viên hoạt động cuối cùng.'];
        }
    }

    $depQueries = [
        'đơn đặt phòng'      => 'SELECT COUNT(*) FROM DATPHONG WHERE Ma_Nguoi_Dung = :uid',
        'yêu cầu hoàn tiền'  => 'SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Nguoi_Yeu_Cau = :uid OR Ma_Nguoi_Xu_Ly = :uid2',
        'lịch sử hủy đơn'    => 'SELECT COUNT(*) FROM HUY_DATPHONG WHERE Ma_Nguoi_Huy = :uid',
        'lịch sử kiểm duyệt' => 'SELECT COUNT(*) FROM LICH_SU_KIEM_DUYET_KHACHSAN WHERE Ma_Nguoi_Duyet = :uid',
        'lịch sử hỗ trợ đơn' => 'SELECT COUNT(*) FROM LICH_SU_HO_TRO_DON WHERE Ma_Nguoi_Thuc_Hien = :uid',
        'hồ sơ đối tác'      => 'SELECT COUNT(*) FROM DOITAC WHERE Ma_Nguoi_Dung = :uid',
    ];
    foreach ($depQueries as $label => $sql) {
        $stDep = $db->prepare($sql);
        if (str_contains($sql, ':uid2')) {
            $stDep->execute([':uid' => $targetUid, ':uid2' => $targetUid]);
        } else {
            $stDep->execute([':uid' => $targetUid]);
        }
        if ((int)$stDep->fetchColumn() > 0) {
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => "Không thể xóa cứng tài khoản #{$targetUid} vì đã phát sinh {$label}. Vui lòng chuyển sang trạng thái Khóa (locked).",
            ];
        }
    }

    $db->prepare('DELETE FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid')->execute([':uid' => $targetUid]);
    $db->prepare('DELETE FROM LICH_SU_QUAN_TRI_TAI_KHOAN WHERE Ma_Nguoi_Dung_Bi_Tac_Dong = :uid')->execute([':uid' => $targetUid]);
    $db->prepare('DELETE FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1')->execute([':uid' => $targetUid]);

    return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa tài khoản #{$targetUid} chưa phát sinh dữ liệu lịch sử."];
}

function getUserAdminAuditHistory(PDO $db, int $limit = 30): array
{
    $limit = max(1, min(100, $limit));
    return $db->query("
        SELECT ls.*, u1.Ho_Ten AS Ten_Nguoi_Thuc_Hien, u2.Ho_Ten AS Ten_Tai_Khoan, u2.Email AS Email_Tai_Khoan
        FROM   LICH_SU_QUAN_TRI_TAI_KHOAN ls
        JOIN   NGUOIDUNG u1 ON u1.Ma_Nguoi_Dung = ls.Ma_Nguoi_Thuc_Hien
        JOIN   NGUOIDUNG u2 ON u2.Ma_Nguoi_Dung = ls.Ma_Nguoi_Dung_Bi_Tac_Dong
        ORDER  BY ls.Ma_Lich_Su_TK DESC
        LIMIT  {$limit}
    ")->fetchAll(PDO::FETCH_ASSOC);
}
