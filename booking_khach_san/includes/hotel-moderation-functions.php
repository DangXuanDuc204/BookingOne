<?php
/**
 * includes/hotel-moderation-functions.php
 * Nghiệp vụ Kiểm duyệt & Xác minh Khách sạn đối tác (KHACHSAN, DOITAC, PHANCONG_ADMIN_KHACHSAN, LICH_SU_KIEM_DUYET_KHACHSAN)
 * dành cho Nhân viên vận hành (operator) và Quản trị viên (admin).
 *
 * Nguyên tắc:
 * - Không tự đánh dấu khách sạn có thật chỉ vì có tên, địa chỉ hoặc tọa độ.
 * - Chỉ chuyển KHACHSAN.Trang_Thai sang 'active' khi đủ thông tin (địa chỉ, tọa độ hợp lệ, đối tác hợp lệ)
 *   VÀ người kiểm duyệt xác nhận đã xác minh thực tế kèm ghi chú/hồ sơ xác minh.
 * - Không cho đối tác (hotel_admin) tự duyệt hồ sơ của mình; customer bị chặn HTTP 403.
 */

if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}

function evaluateHotelVerificationReadiness(array $hotel): array
{
    $missing = [];
    if (trim((string)($hotel['Ten_Khach_San'] ?? '')) === '') {
        $missing[] = 'Thiếu tên khách sạn';
    }
    if (trim((string)($hotel['Dia_Chi'] ?? '')) === '') {
        $missing[] = 'Thiếu địa chỉ cụ thể';
    }
    $lat = $hotel['Vi_Do'] ?? null;
    $lng = $hotel['Kinh_Do'] ?? null;
    if ($lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) {
        $missing[] = 'Chưa có tọa độ hợp lệ';
    } else {
        $fLat = (float)$lat;
        $fLng = (float)$lng;
        if ($fLat < -90.0 || $fLat > 90.0 || $fLng < -180.0 || $fLng > 180.0) {
            $missing[] = 'Tọa độ ngoài phạm vi hợp lệ';
        }
    }
    $missingRef = $missing;
    if (empty($hotel['Ma_Doi_Tac']) || empty($hotel['Partner_User_Id'])) {
        $missing[] = 'Chưa có hồ sơ đối tác / tài khoản chủ khách sạn';
    }

    return [
        'ready'           => empty($missing),
        'ready_reference' => empty($missingRef),
        'missing'         => $missing,
        'missing_ref'     => $missingRef,
        'label'           => empty($missing)
            ? 'Đủ điều kiện xét duyệt (Chờ xác minh thực tế)'
            : (empty($missingRef) ? 'Đủ điều kiện tham khảo (Chưa có đối tác)' : 'Chưa xác minh – Thiếu hồ sơ'),
    ];
}

function getHotelsForModeration(PDO $db, string $statusFilter = ''): array
{
    $where  = '1=1';
    $params = [];
    if (in_array($statusFilter, ['pending', 'reference', 'active', 'inactive'], true)) {
        $where         = 'k.Trang_Thai = :st';
        $params[':st'] = $statusFilter;
    }

    $stmt = $db->prepare("
        SELECT k.*,
               tt.Ten_Tinh_Thanh,
               d.Ten_Doi_Tac, d.Ten_Cong_Ty, d.Ghi_Chu AS Ghi_Chu_Doi_Tac, d.Trang_Thai AS Trang_Thai_Doi_Tac,
               d.Ma_Nguoi_Dung AS Partner_User_Id,
               u.Ho_Ten AS Ten_Chu_KS, u.Email AS Email_Chu_KS, u.So_Dien_Thoai AS SDT_Chu_KS, u.Vai_Tro AS Vai_Tro_Chu_KS,
               (SELECT ls.Hanh_Dong FROM LICH_SU_KIEM_DUYET_KHACHSAN ls WHERE ls.Ma_Khach_San = k.Ma_Khach_San ORDER BY ls.Ma_Kiem_Duyet DESC LIMIT 1) AS Lan_Duyet_Cuoi,
               (SELECT ls.Ly_Do FROM LICH_SU_KIEM_DUYET_KHACHSAN ls WHERE ls.Ma_Khach_San = k.Ma_Khach_San ORDER BY ls.Ma_Kiem_Duyet DESC LIMIT 1) AS Ly_Do_Cuoi
        FROM   KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC d      ON d.Ma_Doi_Tac    = k.Ma_Doi_Tac
        LEFT JOIN NGUOIDUNG u   ON u.Ma_Nguoi_Dung = d.Ma_Nguoi_Dung
        WHERE  {$where}
        ORDER  BY FIELD(k.Trang_Thai, 'pending', 'reference', 'inactive', 'active'), k.Ma_Khach_San DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($rows)) {
        $hIds = array_map(fn($x) => (int)$x['Ma_Khach_San'], $rows);
        $ph = implode(',', array_fill(0, count($hIds), '?'));

        $stImg = $db->prepare("SELECT Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh FROM ANH_KHACHSAN WHERE Ma_Khach_San IN ($ph) ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC");
        $stImg->execute($hIds);
        $imgsByHotel = [];
        foreach ($stImg->fetchAll(PDO::FETCH_ASSOC) as $im) {
            $imgsByHotel[(int)$im['Ma_Khach_San']][] = $im;
        }

        $stRooms = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.Dien_Tich_M2, lp.Loai_Giuong,
                   (SELECT alp.Duong_Dan_Anh FROM ANH_LOAI_PHONG alp WHERE alp.Ma_Loai_Phong = lp.Ma_Loai_Phong ORDER BY alp.La_Anh_Chinh DESC, alp.Thu_Tu_Hien_Thi ASC LIMIT 1) AS Anh_Phong
            FROM LOAI_PHONG lp
            WHERE lp.Ma_Khach_San IN ($ph) AND lp.Trang_Thai = 'active'
            ORDER BY lp.Ma_Loai_Phong ASC
        ");
        $stRooms->execute($hIds);
        $roomsByHotel = [];
        foreach ($stRooms->fetchAll(PDO::FETCH_ASSOC) as $rm) {
            $roomsByHotel[(int)$rm['Ma_Khach_San']][] = $rm;
        }

        foreach ($rows as &$r) {
            $hid = (int)$r['Ma_Khach_San'];
            $hImgs = $imgsByHotel[$hid] ?? [];
            $r['_cover'] = $hImgs[0]['Duong_Dan_Anh'] ?? '';
            $r['_gallery'] = array_column($hImgs, 'Duong_Dan_Anh');
            $r['_rooms'] = $roomsByHotel[$hid] ?? [];
            $r['_readiness'] = evaluateHotelVerificationReadiness($r);
        }
        unset($r);
    }

    return $rows;
}

function getHotelModerationHistory(PDO $db, int $hotelId = 0, int $limit = 30): array
{
    $limit = max(1, min(100, $limit));
    $where = $hotelId > 0 ? 'WHERE ls.Ma_Khach_San = :hid' : '';
    $sql = "
        SELECT ls.*, k.Ten_Khach_San, u.Ho_Ten AS Ten_Nguoi_Duyet, u.Vai_Tro AS Vai_Tro_Nguoi_Duyet
        FROM   LICH_SU_KIEM_DUYET_KHACHSAN ls
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = ls.Ma_Khach_San
        JOIN   NGUOIDUNG u ON u.Ma_Nguoi_Dung = ls.Ma_Nguoi_Duyet
        {$where}
        ORDER  BY ls.Ma_Kiem_Duyet DESC
        LIMIT  {$limit}
    ";
    $stmt = $db->prepare($sql);
    if ($hotelId > 0) {
        $stmt->execute([':hid' => $hotelId]);
    } else {
        $stmt->execute();
    }
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Xử lý xét duyệt khách sạn đối tác trong Transaction (có khóa dòng FOR UPDATE).
 *
 * @param string $action 'approve' | 'reject' | 'request_info'
 */
function moderatePartnerHotel(PDO $db, int $reviewerId, string $reviewerRole, array $input): array
{
    if ($reviewerId <= 0 || !in_array($reviewerRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền kiểm duyệt khách sạn đối tác.'];
    }

    $hotelId         = (int)($input['ma_khach_san'] ?? 0);
    $action          = trim((string)($input['action'] ?? ''));
    $lyDo            = trim((string)($input['ly_do'] ?? ''));
    $confirmVerified = !empty($input['confirm_verified']);

    if ($hotelId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã khách sạn không hợp lệ.'];
    }
    if (!in_array($action, ['approve', 'approve_reference', 'reject', 'request_info'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thao tác kiểm duyệt không hợp lệ.'];
    }
    if ($lyDo === '' || mb_strlen($lyDo, 'UTF-8') < 5) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do / ghi chú hồ sơ xác minh (tối thiểu 5 ký tự).'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare("
            SELECT k.*, d.Ma_Nguoi_Dung AS Partner_User_Id, d.Trang_Thai AS Trang_Thai_Doi_Tac
            FROM   KHACHSAN k
            LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
            WHERE  k.Ma_Khach_San = :hid
            LIMIT  1
            FOR UPDATE
        ");
        $st->execute([':hid' => $hotelId]);
        $hotel = $st->fetch(PDO::FETCH_ASSOC);
        if (!$hotel) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hồ sơ khách sạn.'];
        }

        $oldStatus = (string)$hotel['Trang_Thai'];
        $partnerUid = (int)($hotel['Partner_User_Id'] ?? 0);

        // Chặn tự duyệt nếu tài khoản kiểm duyệt trùng với chủ sở hữu khách sạn
        if ($partnerUid > 0 && $partnerUid === $reviewerId) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 403, 'message' => 'Không được phép tự kiểm duyệt hồ sơ khách sạn của chính mình.'];
        }

        if ($action === 'approve') {
            if ($oldStatus === 'active') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Khách sạn này đã được duyệt hoạt động trước đó (chống thao tác lặp).'];
            }
            if (!$confirmVerified) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Chưa xác nhận đã kiểm tra thực tế cơ sở lưu trú. Không thể chuyển sang active.'];
            }
            $readiness = evaluateHotelVerificationReadiness($hotel);
            if (empty($readiness['ready'])) {
                if ($startedTx) $db->rollBack();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Hồ sơ chưa đủ điều kiện xác minh: ' . implode(', ', $readiness['missing']) . '. Vui lòng chọn Yêu cầu bổ sung.',
                ];
            }

            // Bắt buộc có ít nhất 1 loại phòng active kèm giá active mới được duyệt hoạt động đặt phòng
            $stHasRoom = $db->prepare("
                SELECT COUNT(*)
                FROM   LOAI_PHONG lp
                JOIN   GIA_PHONG gp ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Trang_Thai = 'active'
                WHERE  lp.Ma_Khach_San = :hid AND lp.Trang_Thai = 'active'
            ");
            $stHasRoom->execute([':hid' => $hotelId]);
            if ((int)$stHasRoom->fetchColumn() <= 0) {
                if ($startedTx) $db->rollBack();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Khách sạn chưa có loại phòng và bảng giá VNĐ xác minh. Không thể duyệt hoạt động (chỉ có thể Duyệt tham khảo).',
                ];
            }

            // Kiểm tra tài khoản chủ khách sạn trong NGUOIDUNG
            $stUser = $db->prepare('SELECT Ma_Nguoi_Dung, Vai_Tro, Trang_Thai FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
            $stUser->execute([':uid' => $partnerUid]);
            $partnerUser = $stUser->fetch(PDO::FETCH_ASSOC);
            if (!$partnerUser || ($partnerUser['Trang_Thai'] ?? '') !== 'active') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Tài khoản chủ khách sạn không tồn tại hoặc đang bị khóa.'];
            }

            // Chỉ nâng từ customer -> hotel_admin khi đã xác minh & duyệt hợp lệ
            if (($partnerUser['Vai_Tro'] ?? '') === 'customer') {
                $db->prepare("UPDATE NGUOIDUNG SET Vai_Tro = 'hotel_admin', Ngay_Cap_Nhat = NOW() WHERE Ma_Nguoi_Dung = :uid")
                   ->execute([':uid' => $partnerUid]);
            }

            // Kích hoạt DOITAC & KHACHSAN
            $db->prepare("UPDATE DOITAC SET Trang_Thai = 'active' WHERE Ma_Doi_Tac = :dt")
               ->execute([':dt' => (int)$hotel['Ma_Doi_Tac']]);
            $db->prepare("UPDATE KHACHSAN SET Trang_Thai = 'active', Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San = :hid")
               ->execute([':hid' => $hotelId]);

            // Đảm bảo có bản ghi phân công PHANCONG_ADMIN_KHACHSAN
            $stChkAssign = $db->prepare('SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid LIMIT 1');
            $stChkAssign->execute([':uid' => $partnerUid, ':hid' => $hotelId]);
            if (!$stChkAssign->fetchColumn()) {
                $db->prepare('INSERT INTO PHANCONG_ADMIN_KHACHSAN (Ma_Nguoi_Dung, Ma_Khach_San) VALUES (:uid, :hid)')
                   ->execute([':uid' => $partnerUid, ':hid' => $hotelId]);
            }

            $newStatus  = 'active';
            $histAction = 'approved';
            $msg        = "Đã xác minh và phê duyệt khách sạn #{$hotelId} ({$hotel['Ten_Khach_San']}) hoạt động.";
        } elseif ($action === 'approve_reference') {
            if ($oldStatus === 'reference') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Khách sạn này đã ở trạng thái tham khảo trước đó.'];
            }
            if (!$confirmVerified) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Chưa xác nhận đã kiểm tra thông tin cơ sở lưu trú. Không thể chuyển sang tham khảo.'];
            }
            $readiness = evaluateHotelVerificationReadiness($hotel);
            if (empty($readiness['ready_reference'])) {
                if ($startedTx) $db->rollBack();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Hồ sơ chưa đủ điều kiện hiển thị tham khảo: ' . implode(', ', $readiness['missing_ref']) . '.',
                ];
            }
            $db->prepare("UPDATE KHACHSAN SET Trang_Thai = 'reference', Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San = :hid")
               ->execute([':hid' => $hotelId]);
            $newStatus  = 'reference';
            $histAction = 'approved';
            $msg        = "Đã duyệt hiển thị tham khảo (chưa hỗ trợ đặt phòng) cho khách sạn #{$hotelId} ({$hotel['Ten_Khach_San']}).";
        } elseif ($action === 'reject') {
            if ($oldStatus === 'inactive') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Hồ sơ khách sạn đã ở trạng thái từ chối/ngưng hoạt động trước đó.'];
            }
            $db->prepare("UPDATE KHACHSAN SET Trang_Thai = 'inactive', Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San = :hid")
               ->execute([':hid' => $hotelId]);
            if (!empty($hotel['Ma_Doi_Tac'])) {
                $db->prepare("UPDATE DOITAC SET Trang_Thai = 'inactive' WHERE Ma_Doi_Tac = :dt")
                   ->execute([':dt' => (int)$hotel['Ma_Doi_Tac']]);
            }
            $newStatus  = 'inactive';
            $histAction = 'rejected';
            $msg        = "Đã từ chối hồ sơ khách sạn #{$hotelId} ({$hotel['Ten_Khach_San']}).";
        } else { // request_info
            $db->prepare("UPDATE KHACHSAN SET Trang_Thai = 'pending', Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San = :hid")
               ->execute([':hid' => $hotelId]);
            $newStatus  = 'pending';
            $histAction = 'need_info';
            $msg        = "Đã gửi yêu cầu bổ sung thông tin xác minh cho khách sạn #{$hotelId} ({$hotel['Ten_Khach_San']}).";
        }

        // Ghi lịch sử xét duyệt
        $insHist = $db->prepare("
            INSERT INTO LICH_SU_KIEM_DUYET_KHACHSAN (
                Ma_Khach_San, Ma_Nguoi_Duyet, Hanh_Dong, Trang_Thai_Truoc, Trang_Thai_Sau, Da_Xac_Minh_Thuc_Te, Ly_Do, Ngay_Xu_Ly
            ) VALUES (
                :hid, :uid, :act, :old_st, :new_st, :ver, :ly_do, NOW()
            )
        ");
        $insHist->execute([
            ':hid'    => $hotelId,
            ':uid'    => $reviewerId,
            ':act'    => $histAction,
            ':old_st' => $oldStatus,
            ':new_st' => $newStatus,
            ':ver'    => (in_array($action, ['approve', 'approve_reference'], true) && $confirmVerified) ? 1 : 0,
            ':ly_do'  => $lyDo,
        ]);

        if ($startedTx) {
            $db->commit();
        }
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }
        return ['success' => true, 'http_status' => 200, 'message' => $msg];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi xử lý kiểm duyệt khách sạn.'];
    }
}
