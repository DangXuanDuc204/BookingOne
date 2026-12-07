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

function boWriteUserGovernanceAuditLog(
    PDO $db,
    string $eventType,
    string $severity,
    int $actorId,
    string $actorRole,
    string $detail
): void {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($db, $eventType, $severity, $actorId, $actorRole, $detail);
        return;
    }
    try {
        $stmt = $db->prepare("
            INSERT INTO SECURITY_AUDIT_LOG (
                Thoi_Gian, Loai_Su_Kien, Muc_Do, Ma_Nguoi_Dung, Vai_Tro, IP_Address, Duong_Dan, Chi_Tiet
            ) VALUES (
                NOW(), :ev, :sev, :uid, :role, :ip, :path, :detail
            )
        ");
        $stmt->execute([
            ':ev'     => mb_substr($eventType, 0, 60, 'UTF-8'),
            ':sev'    => mb_substr($severity, 0, 20, 'UTF-8'),
            ':uid'    => $actorId > 0 ? $actorId : null,
            ':role'   => mb_substr($actorRole, 0, 30, 'UTF-8'),
            ':ip'     => isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 64) : 'cli',
            ':path'   => isset($_SERVER['REQUEST_URI']) ? substr((string)$_SERVER['REQUEST_URI'], 0, 255) : 'cli',
            ':detail' => mb_substr($detail, 0, 1000, 'UTF-8'),
        ]);
    } catch (Throwable $e) {
        error_log('[BookingOne][PDPL-Audit] Failed writing SECURITY_AUDIT_LOG: ' . $e->getMessage());
    }
}

function boIsUserPseudonymizedRow(array $userRow): bool
{
    $email = strtolower(trim((string)($userRow['Email'] ?? '')));
    $name  = trim((string)($userRow['Ho_Ten'] ?? ''));
    return str_ends_with($email, '@pseudonymized.bookingone.local')
        || str_starts_with($name, 'Người dùng đã ẩn danh #');
}

/**
 * [BC178 / PDPL-GAP-01 & PDPL-GAP-02]
 * Live PDPL 91/2025/QH15 & Law on Accounting 88/2015/QH13 retention & dispute check
 * for a target user account (used by PRV-* ticket panel and Admin User Governance).
 */
function boGetUserPdplRetentionSummary(PDO $db, int $userId): array
{
    $userId = max(0, $userId);
    if ($userId <= 0) {
        return ['found' => false, 'user_id' => 0];
    }

    $stUser = $db->prepare('SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Trang_Thai, Ngay_Tao FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
    $stUser->execute([':uid' => $userId]);
    $user = $stUser->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return ['found' => false, 'user_id' => $userId];
    }

    $safeCount = static function (PDO $pdo, string $sql, array $params): int {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    };

    $counts = [
        'datphong_total'              => $safeCount($db, 'SELECT COUNT(*) FROM DATPHONG WHERE Ma_Nguoi_Dung = :uid', [':uid' => $userId]),
        'datphong_active_or_instay'   => $safeCount($db, "SELECT COUNT(*) FROM DATPHONG WHERE Ma_Nguoi_Dung = :uid AND (Trang_Thai_Dat_Phong = 'da_nhan_phong' OR (Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan') AND Ngay_Tra_Phong >= CURDATE()))", [':uid' => $userId]),
        'thanhtoan_total'             => $safeCount($db, 'SELECT COUNT(*) FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Nguoi_Dung = :uid', [':uid' => $userId]),
        'hoantien_total'              => $safeCount($db, 'SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Nguoi_Yeu_Cau = :uid OR Ma_Nguoi_Xu_Ly = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'hoantien_open'               => $safeCount($db, "SELECT COUNT(*) FROM HOANTIEN WHERE (Ma_Nguoi_Yeu_Cau = :uid OR Ma_Nguoi_Xu_Ly = :uid2) AND Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan')", [':uid' => $userId, ':uid2' => $userId]),
        'huy_datphong_total'          => $safeCount($db, 'SELECT COUNT(*) FROM HUY_DATPHONG WHERE Ma_Nguoi_Huy = :uid', [':uid' => $userId]),
        'chi_phi_phat_sinh_total'     => $safeCount($db, 'SELECT COUNT(*) FROM CHI_PHI_PHAT_SINH_LUUTRU cp LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong WHERE cp.Ma_Nguoi_Tao = :uid OR dp.Ma_Nguoi_Dung = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'yeu_cau_dat_phong_total'     => $safeCount($db, 'SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Nguoi_Dung = :uid OR Nguoi_Xu_Ly = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'yeu_cau_dat_phong_open'      => $safeCount($db, "SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Nguoi_Dung = :uid AND Trang_Thai IN ('cho_xu_ly', 'dang_lien_he', 'cho_khach_san_xac_nhan')", [':uid' => $userId]),
        'yeu_cau_doi_ngay_total'      => $safeCount($db, 'SELECT COUNT(*) FROM YEU_CAU_DOI_NGAY WHERE Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Xu_Ly = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'tinnhan_khachsan_total'      => $safeCount($db, 'SELECT COUNT(*) FROM TINNHAN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Gui = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'danhgia_total'               => $safeCount($db, 'SELECT COUNT(*) FROM DANHGIA WHERE Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Phan_Hoi = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'lien_he_hotro_open_total'    => $safeCount($db, "SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE (Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Xu_Ly = :uid2) AND Trang_Thai <> 'dong'", [':uid' => $userId, ':uid2' => $userId]),
        'lien_he_hotro_open_disputes' => $safeCount($db, "SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Ma_Nguoi_Dung = :uid AND Trang_Thai <> 'dong' AND Ma_Ticket NOT LIKE 'PRV-%'", [':uid' => $userId]),
        'doitac_total'                => $safeCount($db, 'SELECT COUNT(*) FROM DOITAC WHERE Ma_Nguoi_Dung = :uid', [':uid' => $userId]),
        'lich_su_kiem_duyet_total'    => $safeCount($db, 'SELECT COUNT(*) FROM LICH_SU_KIEM_DUYET_KHACHSAN WHERE Ma_Nguoi_Duyet = :uid', [':uid' => $userId]),
        'lich_su_ho_tro_don_total'    => $safeCount($db, 'SELECT COUNT(*) FROM LICH_SU_HO_TRO_DON WHERE Ma_Nguoi_Thuc_Hien = :uid', [':uid' => $userId]),
        'lich_su_quan_tri_total'      => $safeCount($db, 'SELECT COUNT(*) FROM LICH_SU_QUAN_TRI_TAI_KHOAN WHERE Ma_Nguoi_Dung_Bi_Tac_Dong = :uid OR Ma_Nguoi_Thuc_Hien = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'lich_su_diem_thuong_total'   => $safeCount($db, 'SELECT COUNT(*) FROM LICH_SU_DIEM_THUONG WHERE Ma_Nguoi_Dung = :uid OR Nguoi_Thuc_Hien = :uid2', [':uid' => $userId, ':uid2' => $userId]),
        'hanh_khach_luu_total'        => $safeCount($db, 'SELECT COUNT(*) FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid', [':uid' => $userId]),
        'yeuthich_total'              => $safeCount($db, 'SELECT COUNT(*) FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung = :uid', [':uid' => $userId]),
        'khachsan_da_xem_total'       => $safeCount($db, 'SELECT COUNT(*) FROM KHACHSAN_DA_XEM WHERE Ma_Nguoi_Dung = :uid', [':uid' => $userId]),
    ];

    $hardDeleteBlockers = [];
    $hardDeleteMap = [
        'datphong_total'           => 'đơn đặt phòng (DATPHONG)',
        'thanhtoan_total'          => 'giao dịch thanh toán (THANHTOAN)',
        'hoantien_total'           => 'yêu cầu hoàn tiền (HOANTIEN)',
        'huy_datphong_total'       => 'lịch sử hủy đơn (HUY_DATPHONG)',
        'chi_phi_phat_sinh_total'  => 'chi phí phát sinh lưu trú (CHI_PHI_PHAT_SINH_LUUTRU)',
        'yeu_cau_dat_phong_total'  => 'yêu cầu đặt/tư vấn phòng (YEU_CAU_DAT_PHONG)',
        'yeu_cau_doi_ngay_total'   => 'yêu cầu đổi ngày (YEU_CAU_DOI_NGAY)',
        'tinnhan_khachsan_total'   => 'tin nhắn khách sạn (TINNHAN_KHACHSAN)',
        'danhgia_total'            => 'đánh giá khách sạn (DANHGIA)',
        'lien_he_hotro_open_total' => 'phiếu hỗ trợ đang mở (LIEN_HE_HOTRO)',
        'doitac_total'             => 'hồ sơ đối tác (DOITAC)',
        'lich_su_kiem_duyet_total' => 'lịch sử kiểm duyệt khách sạn',
        'lich_su_ho_tro_don_total' => 'lịch sử hỗ trợ đơn',
        'lich_su_quan_tri_total'   => 'nhật ký quản trị tài khoản (LICH_SU_QUAN_TRI_TAI_KHOAN)',
        'lich_su_diem_thuong_total'=> 'lịch sử điểm thưởng (LICH_SU_DIEM_THUONG)',
    ];
    foreach ($hardDeleteMap as $k => $lbl) {
        if ($counts[$k] > 0) {
            $hardDeleteBlockers[] = $counts[$k] . ' ' . $lbl;
        }
    }

    $isPseudonymized = boIsUserPseudonymizedRow($user);
    $pseudoBlockers  = [];
    if ($counts['datphong_active_or_instay'] > 0) {
        $pseudoBlockers[] = $counts['datphong_active_or_instay'] . ' đơn đặt phòng đang lưu trú hoặc sắp nhận phòng';
    }
    if ($counts['hoantien_open'] > 0) {
        $pseudoBlockers[] = $counts['hoantien_open'] . ' yêu cầu hoàn tiền / đối soát chưa hoàn tất';
    }
    if ($counts['lien_he_hotro_open_disputes'] > 0) {
        $pseudoBlockers[] = $counts['lien_he_hotro_open_disputes'] . ' phiếu hỗ trợ/khiếu nại chưa đóng';
    }
    if ($counts['yeu_cau_dat_phong_open'] > 0) {
        $pseudoBlockers[] = $counts['yeu_cau_dat_phong_open'] . ' yêu cầu tư vấn đặt phòng đang mở';
    }

    $hardDeleteAllowed = empty($hardDeleteBlockers);
    $pseudoAllowed     = !$isPseudonymized && empty($pseudoBlockers);

    if ($isPseudonymized) {
        $recommended = 'already_pseudonymized';
        $verdictVi   = 'Tài khoản đã được ẩn danh hóa PII và khóa đăng nhập (chứng từ kế toán được bảo toàn).';
    } elseif ($hardDeleteAllowed) {
        $recommended = 'hard_delete';
        $verdictVi   = 'Đủ điều kiện Xóa cứng an toàn (0 dữ liệu tài chính/lịch sử/khiếu nại ràng buộc).';
    } elseif ($pseudoAllowed) {
        $recommended = 'pseudonymize';
        $verdictVi   = 'Bắt buộc lưu trữ chứng từ theo Luật Kế toán 88/2015/QH13 — Chặn Xóa cứng; Đủ điều kiện Ẩn danh hóa PII (Pseudonymization) theo Luật 91/2025/QH15.';
    } else {
        $recommended = 'blocked_active_obligations';
        $verdictVi   = 'Đang có nghĩa vụ lưu trú/hoàn tiền/khiếu nại chưa hoàn tất — Tạm chặn cả Xóa cứng lẫn Ẩn danh hóa cho tới khi tất toán.';
    }

    return [
        'found'                       => true,
        'user_id'                     => $userId,
        'user'                        => $user,
        'is_pseudonymized'            => $isPseudonymized,
        'counts'                      => $counts,
        'hard_delete_allowed'         => $hardDeleteAllowed,
        'hard_delete_blockers'        => $hardDeleteBlockers,
        'pseudonymize_allowed'        => $pseudoAllowed,
        'pseudonymize_blockers'       => $pseudoBlockers,
        'recommended_action'          => $recommended,
        'verdict_vi'                  => $verdictVi,
        'legal_basis_vi'              => 'Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15 & Luật Kế toán 88/2015/QH13 (lưu trữ chứng từ tài chính 5–10 năm).',
    ];
}

/**
 * [BC178 / PDPL-GAP-01]
 * Controlled PII Pseudonymization for retention-bound accounts under Law 91/2025/QH15.
 * Scrubs optional profile PII + saved passengers/favorites/recently-viewed, locks account,
 * and STRICTLY PRESERVES DATPHONG / THANHTOAN / HOANTIEN / LICH_SU_QUAN_TRI_TAI_KHOAN / SECURITY_AUDIT_LOG.
 */
function boPseudonymizeRetentionBoundUser(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $targetUid,
    string $reason,
    ?string $ticketCode = null
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên Tổng mới được thực hiện ẩn danh hóa dữ liệu cá nhân (PDPL).'];
    }
    if ($targetUid <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã tài khoản mục tiêu không hợp lệ.'];
    }
    if ($targetUid === $actorId) {
        return ['success' => false, 'http_status' => 409, 'message' => 'Không được phép tự ẩn danh hóa tài khoản Quản trị viên đang đăng nhập.'];
    }
    $cleanReason = trim($reason);
    if (mb_strlen($cleanReason, 'UTF-8') < 5) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do ẩn danh hóa PII (tối thiểu 5 ký tự, ví dụ mã phiếu PRV-...).'];
    }
    $cleanTicket = $ticketCode !== null ? trim($ticketCode) : '';
    if ($cleanTicket !== '') {
        $cleanTicket = mb_substr(preg_replace('/[^A-Za-z0-9_\-]/', '', $cleanTicket) ?? '', 0, 32, 'UTF-8');
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $stTarget = $db->prepare('SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Trang_Thai FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
        $stTarget->execute([':uid' => $targetUid]);
        $target = $stTarget->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy tài khoản #' . $targetUid . '.'];
        }

        if (boIsUserPseudonymizedRow($target)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => "Tài khoản #{$targetUid} đã được ẩn danh hóa PII trước đó."];
        }

        $oldRole   = (string)($target['Vai_Tro'] ?? 'customer');
        $oldStatus = (string)($target['Trang_Thai'] ?? 'active');

        if ($oldRole === 'admin' && $oldStatus === 'active') {
            $activeAdmins = (int)$db->query("SELECT COUNT(*) FROM NGUOIDUNG WHERE Vai_Tro = 'admin' AND Trang_Thai = 'active'")->fetchColumn();
            if ($activeAdmins <= 1) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Không thể ẩn danh hóa Quản trị viên hoạt động cuối cùng của hệ thống.'];
            }
        }

        // Strict active-obligation blockers
        $retention = boGetUserPdplRetentionSummary($db, $targetUid);
        if (!empty($retention['pseudonymize_blockers'])) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => "Không thể ẩn danh hóa tài khoản #{$targetUid} vì đang tồn tại nghĩa vụ chưa tất toán: " . implode('; ', $retention['pseudonymize_blockers']) . '.',
                'blockers'    => $retention['pseudonymize_blockers'],
            ];
        }

        $anonName  = 'Người dùng đã ẩn danh #' . $targetUid;
        $anonEmail = 'anon_' . $targetUid . '@pseudonymized.bookingone.local';
        $lockedPwd = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT);

        // Scrub optional PII & lock login while keeping primary key & accounting FKs intact
        $stUpd = $db->prepare("
            UPDATE NGUOIDUNG
            SET Ho_Ten = :anon_name,
                Email = :anon_email,
                Ten_Dang_Nhap = NULL,
                Google_Sub = NULL,
                Auth_Provider = 'local',
                So_Dien_Thoai = NULL,
                Ngay_Sinh = NULL,
                Dia_Chi = NULL,
                Anh_Dai_Dien = NULL,
                Mat_Khau_Hash = :locked_pwd,
                Trang_Thai = 'locked',
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Nguoi_Dung = :uid
            LIMIT 1
        ");
        $stUpd->execute([
            ':anon_name'  => $anonName,
            ':anon_email' => $anonEmail,
            ':locked_pwd' => $lockedPwd,
            ':uid'        => $targetUid,
        ]);

        // Delete non-accounting optional PII / ephemeral preference tables
        $scrubbedCounts = [
            'hanh_khach_luu'          => 0,
            'yeuthich_khachsan'       => 0,
            'khachsan_da_xem'         => 0,
            'password_reset_tokens'   => 0,
            'phancong_admin_khachsan' => 0,
        ];
        $delMap = [
            'hanh_khach_luu'          => 'DELETE FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid',
            'yeuthich_khachsan'       => 'DELETE FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung = :uid',
            'khachsan_da_xem'         => 'DELETE FROM KHACHSAN_DA_XEM WHERE Ma_Nguoi_Dung = :uid',
            'password_reset_tokens'   => 'DELETE FROM PASSWORD_RESET_TOKENS WHERE Ma_Nguoi_Dung = :uid',
            'phancong_admin_khachsan' => 'DELETE FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid',
        ];
        foreach ($delMap as $key => $delSql) {
            try {
                $stDel = $db->prepare($delSql);
                $stDel->execute([':uid' => $targetUid]);
                $scrubbedCounts[$key] = $stDel->rowCount();
            } catch (Throwable $e) {
                $scrubbedCounts[$key] = 0;
            }
        }

        // Preserve immutable governance history in LICH_SU_QUAN_TRI_TAI_KHOAN
        $auditReason = ($cleanTicket !== '' ? ('[PDPL ' . $cleanTicket . '] ') : '[PDPL 91/2025] ') . $cleanReason;
        $db->prepare("
            INSERT INTO LICH_SU_QUAN_TRI_TAI_KHOAN (
                Ma_Nguoi_Thuc_Hien, Ma_Nguoi_Dung_Bi_Tac_Dong, Hanh_Dong,
                Vai_Tro_Truoc, Vai_Tro_Sau, Trang_Thai_Truoc, Trang_Thai_Sau, Ly_Do, Ngay_Thuc_Hien
            ) VALUES (
                :actor, :target, 'pseudonymize_user_pii',
                :r_old, :r_new, :s_old, 'locked', :ly_do, NOW()
            )
        ")->execute([
            ':actor'  => $actorId,
            ':target' => $targetUid,
            ':r_old'  => $oldRole,
            ':r_new'  => $oldRole,
            ':s_old'  => $oldStatus,
            ':ly_do'  => $auditReason,
        ]);

        // Zero-PII SECURITY_AUDIT_LOG entry (writes inside TX if caller owns TX, or commits cleanly)
        $preservedCounts = [
            'datphong'  => (int)($retention['counts']['datphong_total'] ?? 0),
            'thanhtoan' => (int)($retention['counts']['thanhtoan_total'] ?? 0),
            'hoantien'  => (int)($retention['counts']['hoantien_total'] ?? 0),
        ];
        boWriteUserGovernanceAuditLog(
            $db,
            'user_pii_pseudonymized',
            'warning',
            $actorId,
            $actorRole,
            sprintf(
                'PDPL pseudonymized target_uid=#%d (ticket=%s, scrubbed_hkl=%d, fav=%d, viewed=%d; preserved_dp=%d, tt=%d, ht=%d)',
                $targetUid,
                $cleanTicket !== '' ? $cleanTicket : 'none',
                $scrubbedCounts['hanh_khach_luu'],
                $scrubbedCounts['yeuthich_khachsan'],
                $scrubbedCounts['khachsan_da_xem'],
                $preservedCounts['datphong'],
                $preservedCounts['thanhtoan'],
                $preservedCounts['hoantien']
            )
        );

        if ($startedTx) {
            $db->commit();
        }

        return [
            'success'          => true,
            'http_status'      => 200,
            'message'          => "Đã ẩn danh hóa PII và khóa tài khoản #{$targetUid} ({$anonEmail}) theo Luật 91/2025/QH15; toàn bộ chứng từ DATPHONG/THANHTOAN/HOANTIEN & nhật ký kiểm toán được bảo toàn.",
            'anon_name'        => $anonName,
            'anon_email'       => $anonEmail,
            'scrubbed_counts'  => $scrubbedCounts,
            'preserved_counts' => $preservedCounts,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[BookingOne][PDPL] boPseudonymizeRetentionBoundUser failed: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi ẩn danh hóa dữ liệu cá nhân.'];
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

    // [BC178 / PDPL-GAP-02] Complete statutory/financial/dispute/audit retention guards
    $depQueries = [
        'đơn đặt phòng'               => 'SELECT COUNT(*) FROM DATPHONG WHERE Ma_Nguoi_Dung = :uid',
        'yêu cầu hoàn tiền'           => 'SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Nguoi_Yeu_Cau = :uid OR Ma_Nguoi_Xu_Ly = :uid2',
        'lịch sử hủy đơn'             => 'SELECT COUNT(*) FROM HUY_DATPHONG WHERE Ma_Nguoi_Huy = :uid',
        'lịch sử kiểm duyệt'          => 'SELECT COUNT(*) FROM LICH_SU_KIEM_DUYET_KHACHSAN WHERE Ma_Nguoi_Duyet = :uid',
        'lịch sử hỗ trợ đơn'          => 'SELECT COUNT(*) FROM LICH_SU_HO_TRO_DON WHERE Ma_Nguoi_Thuc_Hien = :uid',
        'hồ sơ đối tác'               => 'SELECT COUNT(*) FROM DOITAC WHERE Ma_Nguoi_Dung = :uid',
        'yêu cầu đặt/tư vấn phòng'    => 'SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Nguoi_Dung = :uid OR Nguoi_Xu_Ly = :uid2',
        'chi phí phát sinh lưu trú'   => 'SELECT COUNT(*) FROM CHI_PHI_PHAT_SINH_LUUTRU cp LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong WHERE cp.Ma_Nguoi_Tao = :uid OR dp.Ma_Nguoi_Dung = :uid2',
        'tin nhắn khách sạn'          => 'SELECT COUNT(*) FROM TINNHAN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Gui = :uid2',
        'đánh giá khách sạn'          => 'SELECT COUNT(*) FROM DANHGIA WHERE Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Phan_Hoi = :uid2',
        'phiếu hỗ trợ đang mở'        => "SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE (Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Xu_Ly = :uid2) AND Trang_Thai <> 'dong'",
        'lịch sử quản trị tài khoản'  => 'SELECT COUNT(*) FROM LICH_SU_QUAN_TRI_TAI_KHOAN WHERE Ma_Nguoi_Dung_Bi_Tac_Dong = :uid OR Ma_Nguoi_Thuc_Hien = :uid2',
        'yêu cầu đổi ngày'            => 'SELECT COUNT(*) FROM YEU_CAU_DOI_NGAY WHERE Ma_Nguoi_Dung = :uid OR Ma_Nguoi_Xu_Ly = :uid2',
        'lịch sử điểm thưởng'         => 'SELECT COUNT(*) FROM LICH_SU_DIEM_THUONG WHERE Ma_Nguoi_Dung = :uid OR Nguoi_Thuc_Hien = :uid2',
    ];
    foreach ($depQueries as $label => $sql) {
        try {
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
                    'message'     => "Không thể xóa cứng tài khoản #{$targetUid} vì đã phát sinh {$label}. Vui lòng sử dụng chức năng Ẩn danh hóa PII (PDPL 91/2025) hoặc Khóa tài khoản (locked).",
                    'blocker'     => $label,
                ];
            }
        } catch (Throwable $e) {
            // Defensive: if an optional table does not exist in an older snapshot, skip without crashing
            continue;
        }
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // Remove only ephemeral preference/auth rows; NEVER delete LICH_SU_QUAN_TRI_TAI_KHOAN or SECURITY_AUDIT_LOG!
        foreach ([
            'DELETE FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid',
            'DELETE FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid',
            'DELETE FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung = :uid',
            'DELETE FROM KHACHSAN_DA_XEM WHERE Ma_Nguoi_Dung = :uid',
            'DELETE FROM PASSWORD_RESET_TOKENS WHERE Ma_Nguoi_Dung = :uid',
        ] as $ephemeralSql) {
            try {
                $db->prepare($ephemeralSql)->execute([':uid' => $targetUid]);
            } catch (Throwable $e) {
                // Ignore if optional table missing
            }
        }
        // Detach any closed support tickets cleanly without deleting ticket record
        try {
            $db->prepare("UPDATE LIEN_HE_HOTRO SET Ma_Nguoi_Dung = NULL WHERE Ma_Nguoi_Dung = :uid AND Trang_Thai = 'dong'")->execute([':uid' => $targetUid]);
        } catch (Throwable $e) {
        }

        $db->prepare('DELETE FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1')->execute([':uid' => $targetUid]);

        // [BC178 / PDPL-GAP-02] Zero-PII SECURITY_AUDIT_LOG on hard deletion
        boWriteUserGovernanceAuditLog(
            $db,
            'user_hard_deleted',
            'warning',
            $actorId,
            $actorRole,
            sprintf('Hard deleted pristine user target_uid=#%d (prior_role=%s, prior_status=%s, zero_financial_history=true)', $targetUid, (string)($u['Vai_Tro'] ?? 'unknown'), (string)($u['Trang_Thai'] ?? 'unknown'))
        );

        if ($startedTx) {
            $db->commit();
        }
        return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa cứng tài khoản #{$targetUid} chưa phát sinh dữ liệu lịch sử và ghi nhận SECURITY_AUDIT_LOG."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[BookingOne][PDPL] deleteUserSafeByAdmin failed: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 409, 'message' => "Không thể xóa cứng tài khoản #{$targetUid} do còn ràng buộc dữ liệu lịch sử. Vui lòng dùng Ẩn danh hóa PII (PDPL)."];
    }
}

/**
 * [BC178 / SUP-GAP-01] Canonical support ticket category & priority catalogs
 * matching database/bc178_02_support_and_pdpl_schema.sql + alias normalization.
 */
function boGetSupportTicketCategories(): array
{
    return [
        'chung'           => ['label' => 'Chung / Khác',              'badge' => 'ha-badge--slate',  'alias' => 'general'],
        'dat_phong'       => ['label' => 'Đặt phòng',                 'badge' => 'ha-badge--blue',   'alias' => 'booking'],
        'thanh_toan'      => ['label' => 'Thanh toán',                'badge' => 'ha-badge--cyan',   'alias' => 'payment'],
        'doi_ngay_huy'    => ['label' => 'Đổi ngày / Hủy / Hoàn tiền','badge' => 'ha-badge--amber',  'alias' => 'refund'],
        'du_lieu_ca_nhan' => ['label' => 'Dữ liệu cá nhân (PDPL)',    'badge' => 'ha-badge--purple', 'alias' => 'pdpl_privacy'],
        'ky_thuat'        => ['label' => 'Kỹ thuật',                  'badge' => 'ha-badge--slate',  'alias' => 'technical'],
        'khieu_nai'       => ['label' => 'Khiếu nại dịch vụ',         'badge' => 'ha-badge--red',    'alias' => 'complaint'],
        'doi_tac'         => ['label' => 'Đối tác khách sạn',         'badge' => 'ha-badge--green',  'alias' => 'partner'],
    ];
}

function boNormalizeSupportTicketCategory(string $raw, string $ticketCode = ''): string
{
    $norm = strtolower(trim($raw));
    $isPrvCode = str_starts_with(strtoupper(trim($ticketCode)), 'PRV-');
    if ($isPrvCode && ($norm === '' || $norm === 'chung' || $norm === 'general')) {
        return 'du_lieu_ca_nhan';
    }
    $aliasMap = [
        'general'         => 'chung',
        'chung'           => 'chung',
        'booking'         => 'dat_phong',
        'dat_phong'       => 'dat_phong',
        'payment'         => 'thanh_toan',
        'thanh_toan'      => 'thanh_toan',
        'refund'          => 'doi_ngay_huy',
        'hoan_tien'       => 'doi_ngay_huy',
        'doi_ngay_huy'    => 'doi_ngay_huy',
        'pdpl_privacy'    => 'du_lieu_ca_nhan',
        'pdpl'            => 'du_lieu_ca_nhan',
        'du_lieu_ca_nhan' => 'du_lieu_ca_nhan',
        'technical'       => 'ky_thuat',
        'ky_thuat'        => 'ky_thuat',
        'complaint'       => 'khieu_nai',
        'khieu_nai'       => 'khieu_nai',
        'partner'         => 'doi_tac',
        'doi_tac'         => 'doi_tac',
    ];
    if (isset($aliasMap[$norm])) {
        return $aliasMap[$norm];
    }
    if ($isPrvCode) {
        return 'du_lieu_ca_nhan';
    }
    return 'chung';
}

function boGetSupportTicketPriorities(): array
{
    return [
        'thap'       => ['label' => 'Thấp',       'badge' => 'ha-badge--slate'],
        'trung_binh' => ['label' => 'Trung bình', 'badge' => 'ha-badge--blue'],
        'cao'        => ['label' => 'Cao',        'badge' => 'ha-badge--amber'],
        'khan_cap'   => ['label' => 'Khẩn cấp',   'badge' => 'ha-badge--red'],
    ];
}

/**
 * [BC178 / SUP-GAP-01, SUP-GAP-02, SUP-GAP-03]
 * Safe Support Ticket update for Operator & Admin Tổng:
 * - Preserves existing non-empty Phan_Hoi_Nhan_Vien when closing/updating with empty textarea (fixes P1 SUP-GAP-02!).
 * - Updates structured Phan_Loai & Muc_Do_Uu_Tien when columns exist (SUP-GAP-01).
 * - Post-commit enqueues customer email notification via boEnqueueEmail() on reply/close (SUP-GAP-03, non-blocking).
 */
function boUpdateSupportTicketByStaff(
    PDO $db,
    int $staffId,
    string $staffRole,
    array $input,
    array $options = []
): array {
    if ($staffId <= 0 || !in_array($staffRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền xử lý phiếu hỗ trợ nền tảng.'];
    }

    $ticketId     = is_scalar($input['ma_lien_he'] ?? null) ? (int)$input['ma_lien_he'] : 0;
    $newStatus    = trim((string)($input['trang_thai'] ?? ''));
    $staffReply   = trim((string)($input['phan_hoi_nhan_vien'] ?? ''));
    $rawCategory  = trim((string)($input['phan_loai'] ?? ''));
    $rawPriority  = trim((string)($input['muc_do_uu_tien'] ?? ''));

    $allowedStatuses   = ['moi', 'dang_xu_ly', 'da_phan_hoi', 'dong'];
    $allowedPriorities = ['thap', 'trung_binh', 'cao', 'khan_cap'];

    if ($ticketId <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã phiếu hỗ trợ hoặc trạng thái cập nhật không hợp lệ.'];
    }
    if (mb_strlen($staffReply, 'UTF-8') > 3000) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Nội dung phản hồi nhân viên tối đa 3.000 ký tự.'];
    }
    if ($rawPriority !== '' && !in_array($rawPriority, $allowedPriorities, true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mức độ ưu tiên phiếu hỗ trợ không hợp lệ.'];
    }

    // Detect additive BC178 schema columns defensively
    $hasClassificationCols = false;
    try {
        $hasClassificationCols = (bool)$db->query("SHOW COLUMNS FROM LIEN_HE_HOTRO LIKE 'Phan_Loai'")->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $hasClassificationCols = false;
    }

    try {
        $selectCols = $hasClassificationCols
            ? 'Ma_Lien_He, Ma_Ticket, Ma_Nguoi_Dung, Ho_Ten, Email, Chu_De, Phan_Loai, Muc_Do_Uu_Tien, Trang_Thai, Phan_Hoi_Nhan_Vien'
            : 'Ma_Lien_He, Ma_Ticket, Ma_Nguoi_Dung, Ho_Ten, Email, Chu_De, Trang_Thai, Phan_Hoi_Nhan_Vien';
        $stChk = $db->prepare("SELECT {$selectCols} FROM LIEN_HE_HOTRO WHERE Ma_Lien_He = :id LIMIT 1");
        $stChk->execute([':id' => $ticketId]);
        $tkRow = $stChk->fetch(PDO::FETCH_ASSOC);
        if (!$tkRow) {
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phiếu hỗ trợ #' . $ticketId . '.'];
        }

        // [SUP-GAP-02 FIX] Preserve existing non-empty Phan_Hoi_Nhan_Vien when textarea is empty!
        $existingReply  = trim((string)($tkRow['Phan_Hoi_Nhan_Vien'] ?? ''));
        $effectiveReply = $staffReply !== '' ? $staffReply : $existingReply;

        if ($newStatus === 'da_phan_hoi' && $effectiveReply === '') {
            return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập nội dung phản hồi nhân viên trước khi chuyển trạng thái sang Đã phản hồi.'];
        }
        if ($newStatus === 'dong' && $effectiveReply === '') {
            return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập nội dung phản hồi hoặc ghi chú kết quả xử lý trước khi đóng phiếu chưa từng có phản hồi.'];
        }

        $ticketCode = (string)$tkRow['Ma_Ticket'];
        $finalCat   = $rawCategory !== ''
            ? boNormalizeSupportTicketCategory($rawCategory, $ticketCode)
            : boNormalizeSupportTicketCategory((string)($tkRow['Phan_Loai'] ?? ''), $ticketCode);
        $finalPrio  = $rawPriority !== ''
            ? $rawPriority
            : (in_array((string)($tkRow['Muc_Do_Uu_Tien'] ?? ''), $allowedPriorities, true)
                ? (string)$tkRow['Muc_Do_Uu_Tien']
                : (str_starts_with(strtoupper($ticketCode), 'PRV-') ? 'cao' : 'trung_binh'));

        if ($hasClassificationCols) {
            $db->prepare("
                UPDATE LIEN_HE_HOTRO
                SET Trang_Thai = :st,
                    Phan_Loai = :cat,
                    Muc_Do_Uu_Tien = :prio,
                    Phan_Hoi_Nhan_Vien = :rep,
                    Ma_Nguoi_Xu_Ly = :uid,
                    Ngay_Cap_Nhat = NOW()
                WHERE Ma_Lien_He = :id
            ")->execute([
                ':st'   => $newStatus,
                ':cat'  => $finalCat,
                ':prio' => $finalPrio,
                ':rep'  => $effectiveReply !== '' ? $effectiveReply : null,
                ':uid'  => $staffId,
                ':id'   => $ticketId,
            ]);
        } else {
            $db->prepare("
                UPDATE LIEN_HE_HOTRO
                SET Trang_Thai = :st,
                    Phan_Hoi_Nhan_Vien = :rep,
                    Ma_Nguoi_Xu_Ly = :uid,
                    Ngay_Cap_Nhat = NOW()
                WHERE Ma_Lien_He = :id
            ")->execute([
                ':st'  => $newStatus,
                ':rep' => $effectiveReply !== '' ? $effectiveReply : null,
                ':uid' => $staffId,
                ':id'  => $ticketId,
            ]);
        }

        boWriteUserGovernanceAuditLog(
            $db,
            'support_ticket_updated',
            'info',
            $staffId,
            $staffRole,
            sprintf(
                'Ticket %s (#%d): %s -> %s (cat=%s, prio=%s, reply_preserved=%s)',
                $ticketCode,
                $ticketId,
                (string)$tkRow['Trang_Thai'],
                $newStatus,
                $finalCat,
                $finalPrio,
                ($staffReply === '' && $existingReply !== '') ? 'yes' : 'no'
            )
        );

        // [SUP-GAP-03] Strictly post-commit, non-blocking async email notification on reply/close
        $emailResult = ['queued' => false, 'skipped' => true, 'reason' => 'status_no_notify'];
        $shouldNotify = in_array($newStatus, ['da_phan_hoi', 'dong'], true)
            && empty($options['skip_email']);
        if ($shouldNotify) {
            $custEmail = trim((string)($tkRow['Email'] ?? ''));
            if ($custEmail !== '' && filter_var($custEmail, FILTER_VALIDATE_EMAIL) !== false) {
                if (!function_exists('boEnqueueEmail')) {
                    $eqPath = __DIR__ . '/email-queue-functions.php';
                    if (is_file($eqPath)) {
                        require_once $eqPath;
                    }
                }
                if (function_exists('boEnqueueEmail')) {
                    try {
                        $statusVi  = $newStatus === 'dong' ? 'Đã đóng' : 'Đã phản hồi';
                        $emailType = $newStatus === 'dong' ? 'support_ticket_closed' : 'support_ticket_reply';
                        $safeName  = htmlspecialchars((string)($tkRow['Ho_Ten'] ?? 'Quý khách'), ENT_QUOTES, 'UTF-8');
                        $safeCode  = htmlspecialchars($ticketCode, ENT_QUOTES, 'UTF-8');
                        $safeSubj  = htmlspecialchars((string)($tkRow['Chu_De'] ?? ''), ENT_QUOTES, 'UTF-8');
                        $safeRep   = nl2br(htmlspecialchars($effectiveReply, ENT_QUOTES, 'UTF-8'));
                        $portalUrl = (defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/') . 'ho-tro.php#my-support-tickets';
                        $safeUrl   = htmlspecialchars($portalUrl, ENT_QUOTES, 'UTF-8');

                        $htmlBody = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:600px;margin:0 auto;color:#0f172a;line-height:1.6">'
                            . '<h2 style="color:#0064D2;margin-bottom:8px">BookingOne — Cập nhật phiếu hỗ trợ ' . $safeCode . '</h2>'
                            . '<p>Xin chào <strong>' . $safeName . '</strong>,</p>'
                            . '<p>Phiếu hỗ trợ <strong>' . $safeCode . '</strong> (' . $safeSubj . ') vừa được cập nhật sang trạng thái: <strong>' . $statusVi . '</strong>.</p>'
                            . '<div style="background:#f8fafc;border-left:4px solid #0064D2;padding:12px 14px;border-radius:6px;margin:14px 0">'
                            . '<div style="font-size:12px;font-weight:700;color:#475569;margin-bottom:4px">Nội dung phản hồi từ đội ngũ BookingOne:</div>'
                            . '<div>' . $safeRep . '</div>'
                            . '</div>'
                            . '<p style="font-size:13px;color:#475569">Bạn có thể theo dõi lịch sử phiếu hỗ trợ tại: <a href="' . $safeUrl . '">' . $safeUrl . '</a>.</p>'
                            . '</div>';

                        $textBody = "BookingOne - Cap nhat phieu ho tro {$ticketCode}\n"
                            . "Trang thai: {$statusVi}\n"
                            . "Chu de: " . (string)($tkRow['Chu_De'] ?? '') . "\n"
                            . "Phan hoi nhan vien:\n{$effectiveReply}\n"
                            . "Theo doi tai: {$portalUrl}";

                        $dedupKey = 'support_ticket:' . $ticketId . ':' . $newStatus . ':' . substr(hash('sha256', $effectiveReply), 0, 12);
                        $emailResult = boEnqueueEmail($db, [
                            'loai_email'           => $emailType,
                            'category'             => 'support_ticket',
                            'email_nhan'           => $custEmail,
                            'ten_nguoi_nhan'       => (string)($tkRow['Ho_Ten'] ?? ''),
                            'tieu_de'              => "[BookingOne] Phiếu hỗ trợ {$ticketCode} — {$statusVi}",
                            'html_body'            => $htmlBody,
                            'text_body'            => $textBody,
                            'khoa_chong_trung'     => $dedupKey,
                            'uu_tien'              => $finalPrio === 'khan_cap' ? 15 : 30,
                            'meta'                 => ['ticket_id' => $ticketId, 'ticket_code' => $ticketCode, 'status' => $newStatus],
                            'allow_in_transaction' => !empty($options['allow_enqueue_in_tx']),
                        ]);
                    } catch (Throwable $mailEx) {
                        error_log('[BookingOne][SUP-GAP-03] Non-blocking email enqueue error: ' . $mailEx->getMessage());
                        $emailResult = ['queued' => false, 'skipped' => true, 'reason' => 'enqueue_exception'];
                    }
                }
            }
        }

        $msg = 'Đã cập nhật phiếu hỗ trợ ' . $ticketCode . ' thành công';
        if ($staffReply === '' && $existingReply !== '') {
            $msg .= ' (giữ nguyên phản hồi nhân viên trước đó)';
        }
        if (!empty($emailResult['queued'])) {
            $msg .= ' và đưa email thông báo khách hàng vào hàng đợi gửi.';
        } else {
            $msg .= '.';
        }

        return [
            'success'         => true,
            'http_status'     => 200,
            'message'         => $msg,
            'ticket_code'     => $ticketCode,
            'effective_reply' => $effectiveReply,
            'phan_loai'       => $finalCat,
            'muc_do_uu_tien'  => $finalPrio,
            'email_enqueue'   => $emailResult,
        ];
    } catch (Throwable $e) {
        error_log('[BookingOne][SUP-GAP] boUpdateSupportTicketByStaff failed: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi cập nhật phiếu hỗ trợ. Vui lòng thử lại.'];
    }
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
