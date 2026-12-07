<?php
require_once __DIR__ . '/data-classification-functions.php';
/**
 * includes/booking-ops-functions.php
 * Nghiệp vụ dùng chung cho Hủy đặt phòng & Đổi ngày đặt phòng:
 * - Khách hàng tự thao tác (customer, chỉ đơn thuộc tài khoản của mình)
 * - Nhân viên vận hành (operator) & Quản trị viên (admin) hỗ trợ xử lý sự cố
 *
 * Nguyên tắc:
 * - Transaction + khóa dòng SELECT ... FOR UPDATE chống thao tác lặp & đồng thời.
 * - Đổi ngày kiểm tra tồn phòng (PHONG_TON) và giá từng đêm (GIA_PHONG) qua calculateMultiNightRoomPrice(),
 *   cập nhật snapshot DATPHONG_GIA_PHONG.
 * - Không tự sửa THANHTOAN hay Trang_Thai_Thanh_Toan; ghi rõ chênh lệch tiền vào LICH_SU_HO_TRO_DON.
 */

require_once __DIR__ . '/inventory-functions.php';
require_once __DIR__ . '/price-functions.php';
require_once __DIR__ . '/payment-functions.php';
require_once __DIR__ . '/coupon-functions.php';
if (is_file(__DIR__ . '/data-scope-functions.php')) {
    require_once __DIR__ . '/data-scope-functions.php';
}
if (is_file(__DIR__ . '/loyalty-functions.php')) {
    require_once __DIR__ . '/loyalty-functions.php';
}
if (is_file(__DIR__ . '/physical-room-functions.php')) {
    require_once __DIR__ . '/physical-room-functions.php';
}

/**
 * [BC173 WR-BOOK-002] Khóa các dòng PHONG_TON theo đúng thứ tự chuẩn
 * ORDER BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE trong 1 lượt duy nhất
 * để loại bỏ hoàn toàn nguy cơ deadlock AB-BA cho đơn đặt nhiều loại phòng.
 *
 * @param int[] $roomTypeIds
 */
function boOpsLockPhongTonSorted(PDO $db, array $roomTypeIds, string $minDate, string $maxDateInclusive): void
{
    if (!$db->inTransaction() || $minDate === '' || $maxDateInclusive === '') {
        return;
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $roomTypeIds), static fn(int $v): bool => $v > 0)));
    if (empty($ids)) {
        return;
    }
    sort($ids, SORT_NUMERIC);
    $ph = [];
    $params = [
        ':d_min' => $minDate,
        ':d_max' => $maxDateInclusive,
    ];
    foreach ($ids as $idx => $rid) {
        $k = ':rid_' . $idx;
        $ph[] = $k;
        $params[$k] = $rid;
    }
    $stLock = $db->prepare("
        SELECT Ma_Phong_Ton
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong IN (" . implode(',', $ph) . ")
          AND  Ngay_Luu_Tru >= :d_min
          AND  Ngay_Luu_Tru <= :d_max
        ORDER  BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC
        FOR UPDATE
    ");
    $stLock->execute($params);
    $stLock->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * [BC173 WR-BOOK-002] Lấy toàn bộ dòng loại phòng của một đơn theo thứ tự Ma_Loai_Phong ASC.
 *
 * @return array<int, array<string, mixed>>
 */
function boOpsGetBookingRoomLines(PDO $db, int $bookingId, bool $forUpdate = false): array
{
    if ($bookingId <= 0) {
        return [];
    }
    $sql = "
        SELECT dpp.Ma_Dat_Phong_Phong, dpp.Ma_Dat_Phong, dpp.Ma_Loai_Phong,
               dpp.So_Luong_Phong, dpp.So_Nguoi_Lon, dpp.So_Tre_Em,
               dpp.Gia_Moi_Dem, dpp.Thanh_Tien,
               lp.Ten_Loai_Phong, lp.Loai_Giuong
        FROM   DATPHONG_PHONG dpp
        LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
        WHERE  dpp.Ma_Dat_Phong = :id
        ORDER  BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
    ";
    if ($forUpdate && $db->inTransaction()) {
        $sql .= ' FOR UPDATE';
    }
    $st = $db->prepare($sql);
    $st->execute([':id' => $bookingId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * [BC173] Phát thông báo trong ứng dụng an toàn (hỗ trợ cả bảng THONGBAO nếu tồn tại,
 * đồng thời ghi nhận tin nhắn thông báo hệ thống vào TINNHAN_KHACHSAN và audit log khi cần).
 * Tuyệt đối không ném ngoại lệ làm gián đoạn giao dịch đặt phòng/thanh toán.
 */
function boEmitInAppBookingAlert(
    PDO $db,
    int $bookingId,
    int $hotelId,
    ?int $userId,
    string $title,
    string $message,
    string $alertType = 'booking_update',
    string $senderRole = 'operator',
    ?int $actorId = null
): array {
    $result = ['thongbao_inserted' => false, 'message_inserted' => false, 'audit_logged' => false];
    static $hasThongBaoTable = null;
    static $thongBaoCols     = null;

    if ($hasThongBaoTable === null) {
        try {
            $hasThongBaoTable = (bool)$db->query("SHOW TABLES LIKE 'THONGBAO'")->fetchColumn();
            if ($hasThongBaoTable) {
                $thongBaoCols = $db->query('SHOW COLUMNS FROM THONGBAO')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            }
        } catch (Throwable $e) {
            $hasThongBaoTable = false;
            $thongBaoCols     = [];
        }
    }

    if ($hasThongBaoTable && is_array($thongBaoCols) && $userId !== null && $userId > 0) {
        try {
            $colLowerMap = [];
            foreach ($thongBaoCols as $col) {
                $colLowerMap[strtolower((string)$col)] = (string)$col;
            }
            $fields = [];
            $vals   = [];
            $params = [];
            $mapData = [
                'ma_nguoi_dung' => $userId,
                'ma_dat_phong'  => $bookingId > 0 ? $bookingId : null,
                'tieu_de'       => mb_substr($title, 0, 200, 'UTF-8'),
                'noi_dung'      => mb_substr($message, 0, 1000, 'UTF-8'),
                'loai'          => mb_substr($alertType, 0, 50, 'UTF-8'),
                'loai_thong_bao'=> mb_substr($alertType, 0, 50, 'UTF-8'),
                'da_doc'        => 0,
            ];
            foreach ($mapData as $k => $v) {
                if (isset($colLowerMap[$k])) {
                    $colName = $colLowerMap[$k];
                    $ph = ':' . $k;
                    $fields[] = "`{$colName}`";
                    $vals[]   = $ph;
                    $params[$ph] = $v;
                }
            }
            if (!empty($fields)) {
                $db->prepare('INSERT INTO THONGBAO (' . implode(', ', $fields) . ') VALUES (' . implode(', ', $vals) . ')')
                   ->execute($params);
                $result['thongbao_inserted'] = true;
            }
        } catch (Throwable $e) {
            error_log('[boEmitInAppBookingAlert][THONGBAO] ' . $e->getMessage());
        }
    }

    // Ghi thông báo hệ thống vào TINNHAN_KHACHSAN (bảng thực tế trong ql_datphongkhachsan) để khách & đối tác thấy ngay
    if ($userId !== null && $userId > 0 && $hotelId > 0) {
        try {
            $validRoles = ['hotel_admin', 'operator', 'admin'];
            $roleToUse  = in_array($senderRole, $validRoles, true) ? $senderRole : 'operator';
            $senderUid  = ($actorId !== null && $actorId > 0) ? $actorId : $userId;
            $fullText   = '[' . mb_substr(trim($title), 0, 120, 'UTF-8') . '] ' . mb_substr(trim($message), 0, 800, 'UTF-8');

            // Chống chèn trùng cùng nội dung trong vòng 5 phút cho cùng đơn
            $stDup = $db->prepare("
                SELECT 1
                FROM   TINNHAN_KHACHSAN
                WHERE  Ma_Nguoi_Dung = :uid
                  AND  Ma_Khach_San  = :hid
                  AND  Ma_Dat_Phong  = :bid
                  AND  Noi_Dung      = :body
                  AND  Ngay_Gui     >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                LIMIT  1
            ");
            $stDup->execute([
                ':uid'  => $userId,
                ':hid'  => $hotelId,
                ':bid'  => $bookingId > 0 ? $bookingId : null,
                ':body' => $fullText,
            ]);
            if (!$stDup->fetchColumn()) {
                $db->prepare("
                    INSERT INTO TINNHAN_KHACHSAN (
                        Ma_Nguoi_Dung, Ma_Khach_San, Ma_Dat_Phong,
                        Vai_Tro_Gui, Ma_Nguoi_Gui, Noi_Dung, Da_Doc, Ngay_Gui
                    ) VALUES (
                        :uid, :hid, :bid,
                        :role, :sender_uid, :body, 0, NOW()
                    )
                ")->execute([
                    ':uid'        => $userId,
                    ':hid'        => $hotelId,
                    ':bid'        => $bookingId > 0 ? $bookingId : null,
                    ':role'       => $roleToUse,
                    ':sender_uid' => $senderUid,
                    ':body'       => $fullText,
                ]);
                $result['message_inserted'] = true;
            }
        } catch (Throwable $e) {
            error_log('[boEmitInAppBookingAlert][TINNHAN] ' . $e->getMessage());
        }
    }

    if (str_contains($alertType, 'late') || str_contains($alertType, 'alert') || str_contains($alertType, 'exception')) {
        try {
            if (!function_exists('boLogSecurityAudit') && is_file(__DIR__ . '/rate-limit-functions.php')) {
                require_once __DIR__ . '/rate-limit-functions.php';
            }
            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit(
                    $db,
                    'inapp_' . preg_replace('/[^a-z0-9_]/i', '_', $alertType),
                    'warning',
                    $actorId ?: $userId,
                    $senderRole,
                    mb_substr("Booking #{$bookingId} (Hotel #{$hotelId}) | {$title}: {$message}", 0, 500, 'UTF-8')
                );
                $result['audit_logged'] = true;
            }
        } catch (Throwable $e) {
        }
    }

    return $result;
}

/**
 * [BC173 WR-HA-019] Lấy danh sách và tổng hợp chi phí phát sinh trong kỳ lưu trú (CHI_PHI_PHAT_SINH_LUUTRU).
 * Nguyên tắc kế toán: giữ TÁCH BIỆT khỏi DATPHONG.Tong_Tien và cơ sở tính HOA_HONG_DON.
 *
 * @return array{items: array<int, array<string, mixed>>, count: int, total: float, gross_total: float, paid_at_desk: float, unpaid: float, waived: float}
 */
function boGetBookingIncidentalCharges(PDO $db, int $bookingId): array
{
    $empty = [
        'items'        => [],
        'count'        => 0,
        'total'        => 0.0,
        'gross_total'  => 0.0,
        'paid_at_desk' => 0.0,
        'unpaid'       => 0.0,
        'waived'       => 0.0,
    ];
    if ($bookingId <= 0) {
        return $empty;
    }

    try {
        $st = $db->prepare("
            SELECT cp.Ma_Chi_Phi, cp.Ma_Dat_Phong, cp.Ma_Khach_San, cp.Mo_Ta,
                   cp.So_Tien, cp.Trang_Thai, cp.Ma_Nguoi_Tao, cp.Ngay_Tao,
                   u.Ho_Ten AS Ten_Nguoi_Tao
            FROM   CHI_PHI_PHAT_SINH_LUUTRU cp
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = cp.Ma_Nguoi_Tao
            WHERE  cp.Ma_Dat_Phong = :bid
            ORDER  BY cp.Ngay_Tao ASC, cp.Ma_Chi_Phi ASC
        ");
        $st->execute([':bid' => $bookingId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $empty;
    }

    $items      = [];
    $paidAtDesk = 0.0;
    $unpaid     = 0.0;
    $waived     = 0.0;
    $grossTotal = 0.0;

    foreach ($rows as $r) {
        $amt   = round(max(0.0, (float)($r['So_Tien'] ?? 0)), 2);
        $stVal = strtolower(trim((string)($r['Trang_Thai'] ?? 'chua_thanh_toan')));
        $moTa  = trim((string)($r['Mo_Ta'] ?? ''));
        $isVoided = str_starts_with($moTa, '[ĐÃ HỦY]') || ($stVal === 'mien_phi' && $amt <= 0.001 && str_contains($moTa, '[ĐÃ HỦY]'));
        $grossTotal = round($grossTotal + $amt, 2);

        if ($isVoided) {
            $stLabel = 'Đã hủy khoản';
            $stKey   = 'voided';
        } elseif (in_array($stVal, ['da_thanh_toan', 'da_thu_tai_quay'], true)) {
            $paidAtDesk = round($paidAtDesk + $amt, 2);
            $stLabel    = 'Đã thu tại quầy';
            $stKey      = 'paid';
        } elseif ($stVal === 'mien_phi') {
            $waived  = round($waived + $amt, 2);
            $stLabel = 'Miễn phí';
            $stKey   = 'waived';
        } else {
            $unpaid  = round($unpaid + $amt, 2);
            $stLabel = 'Chưa thu tại quầy';
            $stKey   = 'unpaid';
        }

        $r['So_Tien']          = $amt;
        $r['Trang_Thai_Key']   = $stKey;
        $r['Trang_Thai_Label'] = $stLabel;
        $items[] = $r;
    }

    return [
        'items'        => $items,
        'count'        => count($items),
        'total'        => round($paidAtDesk + $unpaid, 2),
        'gross_total'  => $grossTotal,
        'paid_at_desk' => $paidAtDesk,
        'unpaid'       => $unpaid,
        'waived'       => $waived,
    ];
}

/**
 * [BC173 WR-ADM-014 / WR-BOOK-002] Hàm dùng chung duyệt & áp dụng nguyên tử yêu cầu gia hạn lưu trú (YEU_CAU_GIA_HAN)
 * cho cả Nhân viên vận hành (Operator), Quản trị viên Tổng (Admin) và Quản lý khách sạn (Hotel Admin).
 *
 * - Kiểm tra RBAC + phạm vi khách sạn ($allowedHotelIds hoặc userCanManageHotel).
 * - Khóa PHONG_TON theo thứ tự chuẩn ORDER BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE cho TẤT CẢ loại phòng.
 * - Kiểm tra giá & tồn kho & Trả phòng muộn #96 cho toàn bộ hạng phòng trước khi trừ tồn kho.
 * - Cập nhật đồng bộ DATPHONG, So_Tien_Can_Coc (nếu chưa thanh toán), DATPHONG_PHONG, DATPHONG_GIA_PHONG,
 *   LICH_SU_HO_TRO_DON, YEU_CAU_GIA_HAN, HOA_HONG_DON, thông báo in-app & email.
 * - Hỗ trợ SAVEPOINT khi chạy trong transaction kiểm thử rollback.
 *
 * @param int[]|null $allowedHotelIds
 */
function boApproveStayExtensionRequest(
    PDO $db,
    int $reqId,
    int $actorId,
    string $actorRole,
    string $note = '',
    ?array $allowedHotelIds = null
): array {
    if ($reqId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Mã yêu cầu gia hạn không hợp lệ.'];
    }
    if (!in_array($actorRole, ['operator', 'admin', 'super_admin', 'hotel_admin', 'doi_tac'], true)) {
        return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền xét duyệt yêu cầu gia hạn lưu trú.'];
    }

    if (!function_exists('boAssertLateCheckoutCapacityWithLock') && is_file(__DIR__ . '/service-functions.php')) {
        require_once __DIR__ . '/service-functions.php';
    }
    if (!function_exists('boValidateStayDateRange') && is_file(__DIR__ . '/datetime-functions.php')) {
        require_once __DIR__ . '/datetime-functions.php';
    }

    $note         = trim($note);
    $startedTx    = false;
    $useSavepoint = false;
    $spName       = 'bo_approve_ext_' . $reqId;
    $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };

    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT ' . $spName);
            $useSavepoint = true;
        }

        // Pre-read không khóa để khóa PHONG_TON theo đúng thứ tự Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC trước khi khóa DATPHONG
        $stPre = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Dat_Phong, Ma_Khach_San, Ngay_Tra_Moi, Trang_Thai FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1');
        $stPre->execute([':rid' => $reqId]);
        $preReq = $stPre->fetch(PDO::FETCH_ASSOC);
        if (!$preReq) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu gia hạn #' . $reqId . '.'];
        }

        $preBid = (int)$preReq['Ma_Dat_Phong'];
        $preHid = (int)$preReq['Ma_Khach_San'];

        // Kiểm tra phạm vi khách sạn với hotel_admin / doi_tac (hoặc khi truyền $allowedHotelIds tường minh)
        if ($allowedHotelIds !== null) {
            $cleanAllowed = array_map('intval', $allowedHotelIds);
            if (!in_array($preHid, $cleanAllowed, true)) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden_hotel_scope', 'message' => 'Bạn không có quyền duyệt yêu cầu gia hạn thuộc khách sạn này.'];
            }
        } elseif (in_array($actorRole, ['hotel_admin', 'doi_tac'], true)) {
            if (!function_exists('userCanManageHotel') && is_file(__DIR__ . '/hotel-management-functions.php')) {
                require_once __DIR__ . '/hotel-management-functions.php';
            }
            if (!function_exists('userCanManageHotel')) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden_hotel_scope', 'message' => 'Không thể xác minh phạm vi khách sạn của đối tác.'];
            }
            $perm = userCanManageHotel($db, $actorId, $actorRole, $preHid);
            if (empty($perm['allowed'])) {
                $rollbackStep();
                return ['success' => false, 'http_status' => (int)($perm['http_status'] ?? 403), 'reason' => 'forbidden_hotel_scope', 'message' => (string)($perm['message'] ?? 'Không có quyền quản lý khách sạn này.')];
            }
        }

        $stPreDp = $db->prepare('SELECT Ngay_Tra_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1');
        $stPreDp->execute([':bid' => $preBid]);
        $preOldCo = substr(trim((string)($stPreDp->fetchColumn() ?: '')), 0, 10);
        $preNewCo = substr(trim((string)($preReq['Ngay_Tra_Moi'] ?? '')), 0, 10);

        $stPreRids = $db->prepare('SELECT DISTINCT Ma_Loai_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :bid ORDER BY Ma_Loai_Phong ASC');
        $stPreRids->execute([':bid' => $preBid]);
        $preRoomTypeIds = array_map('intval', $stPreRids->fetchAll(PDO::FETCH_COLUMN));
        if (!empty($preRoomTypeIds) && $preOldCo !== '' && $preNewCo !== '' && $preNewCo >= $preOldCo) {
            boOpsLockPhongTonSorted($db, $preRoomTypeIds, $preOldCo, $preNewCo);
        }

        // Khóa tuần tự YEU_CAU_GIA_HAN -> DATPHONG -> DATPHONG_PHONG (ORDER BY Ma_Loai_Phong ASC)
        $stReq = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1 FOR UPDATE');
        $stReq->execute([':rid' => $reqId]);
        $reqRow = $stReq->fetch(PDO::FETCH_ASSOC);
        if (!$reqRow) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu gia hạn #' . $reqId . '.'];
        }
        if (!in_array((string)$reqRow['Trang_Thai'], ['cho_duyet', 'da_duyet'], true)) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 409, 'reason' => 'already_finalized', 'message' => 'Yêu cầu gia hạn #' . $reqId . ' đã được hoàn tất hoặc từ chối trước đó.'];
        }

        $reqBid      = (int)$reqRow['Ma_Dat_Phong'];
        $newCheckout = substr(trim((string)$reqRow['Ngay_Tra_Moi']), 0, 10);

        $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stDp->execute([':bid' => $reqBid]);
        $dpExt = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dpExt || !in_array((string)$dpExt['Trang_Thai_Dat_Phong'], ['da_xac_nhan', 'da_nhan_phong'], true)) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 409, 'reason' => 'invalid_booking_status', 'message' => 'Đơn #' . $reqBid . ' không còn ở trạng thái Đã xác nhận hoặc Đang lưu trú để áp dụng gia hạn.'];
        }

        $oldCheckinDb  = substr((string)$dpExt['Ngay_Nhan_Phong'], 0, 10);
        $oldCheckoutDb = substr((string)$dpExt['Ngay_Tra_Phong'], 0, 10);
        $validRange    = ($newCheckout > $oldCheckoutDb);
        if ($validRange && function_exists('boValidateStayDateRange')) {
            $rv = boValidateStayDateRange($oldCheckinDb, $newCheckout, true);
            $validRange = !empty($rv['valid']);
        }
        if (!$validRange) {
            $rollbackStep();
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => 'invalid_date_range',
                'message'     => 'Ngày trả phòng đề xuất (' . date('d/m/Y', strtotime($newCheckout)) . ') không còn hợp lệ so với ngày trả hiện tại (' . date('d/m/Y', strtotime($oldCheckoutDb)) . ').',
            ];
        }

        $rmRows = boOpsGetBookingRoomLines($db, $reqBid, true);
        if (empty($rmRows)) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 409, 'reason' => 'missing_room_lines', 'message' => 'Đơn #' . $reqBid . ' thiếu chi tiết hạng phòng, không thể áp dụng gia hạn.'];
        }

        // [BC178 PMS-BUG-04] Lock any actively assigned physical room (dang_gan / dang_o) and block extension if PHONG_BAO_TRI_LICH or PHAN_PHONG_LUUTRU conflicts
        if (function_exists('boAssertAssignedPhysicalRoomsConflictFreeForDates')) {
            $physExtChk = boAssertAssignedPhysicalRoomsConflictFreeForDates($db, $reqBid, $oldCheckinDb, $newCheckout);
            if (empty($physExtChk['ok'])) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => (int)($physExtChk['http_status'] ?? 409),
                    'reason'      => (string)($physExtChk['reason'] ?? 'physical_room_conflict'),
                    'message'     => (string)($physExtChk['message'] ?? 'Phòng vật lý đang gán cho đơn bị xung đột lịch trong khoảng ngày gia hạn.'),
                ];
            }
        }

        $soDemThem     = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckoutDb)) / 86400));
        $soDemMoi      = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckinDb)) / 86400));
        $hasExplicitLc = function_exists('boBookingHasExplicitLateCheckout') && boBookingHasExplicitLateCheckout($db, $reqBid);

        // Pass 1: Kiểm tra giá + tồn phòng + Trả phòng muộn #96 cho TẤT CẢ loại phòng TRƯỚC khi trừ tồn kho
        $stagedPlans = [];
        $tienGiaHan  = 0.0;
        foreach ($rmRows as $rRow) {
            $rtId    = (int)($rRow['Ma_Loai_Phong'] ?? 0);
            $soPhong = max(1, (int)($rRow['So_Luong_Phong'] ?? 1));
            $rtLabel = (string)($rRow['Ten_Loai_Phong'] ?? ('Loại phòng #' . $rtId));
            if ($rtId <= 0) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'invalid_room_type', 'message' => 'Đơn #' . $reqBid . ' chứa hạng phòng không hợp lệ.'];
            }
            $pCalc = calculateMultiNightRoomPrice($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
            if (empty($pCalc['ok'])) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'missing_price',
                    'message'     => 'Không thể áp dụng gia hạn #' . $reqId . ': ' . $rtLabel . ' chưa có lịch giá hợp lệ (' . (string)($pCalc['message'] ?? 'thiếu giá phòng') . ').',
                ];
            }
            $avChk = checkRoomAvailability($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, true, $reqBid);
            if (empty($avChk['available'])) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'no_room',
                    'message'     => 'Không thể áp dụng gia hạn #' . $reqId . ': ' . $rtLabel . ' không đủ tồn phòng trống cho khoảng ngày ' . date('d/m/Y', strtotime($oldCheckoutDb)) . ' → ' . date('d/m/Y', strtotime($newCheckout)) . '.',
                ];
            }
            $rmExt = round((float)($pCalc['room_total'] ?? 0), 2);
            $tienGiaHan = round($tienGiaHan + $rmExt, 2);
            $stagedPlans[] = [
                'dpp_id'            => (int)$rRow['Ma_Dat_Phong_Phong'],
                'rt_id'             => $rtId,
                'rt_label'          => $rtLabel,
                'so_phong'          => $soPhong,
                'thanh_tien_moi'    => round((float)$rRow['Thanh_Tien'] + $rmExt, 2),
                'nightly_breakdown' => (array)($pCalc['nightly_breakdown'] ?? []),
            ];
        }

        // Pass 2: Trừ tồn kho nguyên tử + confirmHeldInventory + kiểm định #96 theo đúng thứ tự Ma_Loai_Phong ASC
        foreach ($stagedPlans as $sp) {
            if (!decreaseInventory($db, $sp['rt_id'], $oldCheckoutDb, $newCheckout, $sp['so_phong'], $reqBid)) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'no_room',
                    'message'     => 'Không thể trừ tồn phòng cho ' . $sp['rt_label'] . ' trong khoảng ngày gia hạn.',
                ];
            }
            confirmHeldInventory($db, $sp['rt_id'], $oldCheckoutDb, $newCheckout, $sp['so_phong']);
            if ($hasExplicitLc && function_exists('boAssertLateCheckoutCapacityWithLock')) {
                $isSuiteInc = function_exists('boRoomTypeIncludesLateCheckout') && boRoomTypeIncludesLateCheckout($db, $sp['rt_id']);
                if (!$isSuiteInc) {
                    $lcEval = boAssertLateCheckoutCapacityWithLock($db, $sp['rt_id'], $newCheckout, $sp['so_phong'], $reqBid);
                    if (empty($lcEval['ok'])) {
                        $rollbackStep();
                        return [
                            'success'     => false,
                            'http_status' => 409,
                            'reason'      => 'late_checkout_unavailable',
                            'message'     => 'Không đủ quỹ phòng quay vòng cho dịch vụ Trả phòng muộn 15:00 (' . $sp['rt_label'] . ') vào ngày ' . date('d/m/Y', strtotime($newCheckout)) . '.',
                        ];
                    }
                }
            }
        }

        // Tính thuế VAT & phí động từ DOITAC
        $taxFeePct = 10.0;
        try {
            $stTxPct = $db->prepare("
                SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00)
                FROM   KHACHSAN ks
                LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
                WHERE  ks.Ma_Khach_San = :hid
                LIMIT  1
            ");
            $stTxPct->execute([':hid' => (int)$dpExt['Ma_Khach_San']]);
            $rawPct = $stTxPct->fetchColumn();
            if ($rawPct !== false && is_numeric($rawPct)) {
                $taxFeePct = max(0.0, min(50.0, (float)$rawPct));
            }
        } catch (Throwable $txErr) {
            $taxFeePct = 10.0;
        }

        $hasThuePhiCol    = array_key_exists('Thue_Phi', $dpExt);
        $stSvcExt         = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :id');
        $stSvcExt->execute([':id' => $reqBid]);
        $tienDichVuExt    = round((float)$stSvcExt->fetchColumn(), 2);
        $soTienGiamExt    = round(max(0.0, (float)($dpExt['So_Tien_Giam'] ?? 0)), 2);
        $oldTongExt       = round((float)$dpExt['Tong_Tien'], 2);
        $oldTamExt        = round((float)$dpExt['Tam_Tinh'], 2);
        $thueCuExt        = ($hasThuePhiCol && (float)$dpExt['Thue_Phi'] > 0.01)
            ? round((float)$dpExt['Thue_Phi'], 2)
            : round(max(0.0, $oldTongExt - ($oldTamExt + $tienDichVuExt - $soTienGiamExt)), 2);
        $thueGiaHanExt    = round($tienGiaHan * ($taxFeePct / 100.0));
        $thuePhiMoiExt    = round($thueCuExt + $thueGiaHanExt, 2);
        $tamTinhMoiExt    = round($oldTamExt + $tienGiaHan, 2);
        $tongMoiExt       = round(max(0.0, $oldTongExt + $tienGiaHan + $thueGiaHanExt), 2);
        $priceDiffExt     = round($tongMoiExt - $oldTongExt, 2);
        $confirmedPaidExt = getConfirmedPaidAmount($db, $reqBid);
        $newPayStatusExt  = syncBookingPaymentStatusAfterAmountChange(
            $db,
            $reqBid,
            $tongMoiExt,
            (string)$dpExt['Trang_Thai_Thanh_Toan'],
            (string)$dpExt['Trang_Thai_Dat_Phong']
        );

        $ghiChuDp = trim(((string)($dpExt['Yeu_Cau_Dac_Biet'] ?? '') !== '' ? $dpExt['Yeu_Cau_Dac_Biet'] . ' | ' : '')
            . 'Duyệt gia hạn #' . $reqId . ' đến ' . date('d/m/Y', strtotime($newCheckout)) . ' (+' . $soDemThem . ' đêm)');

        $setExt = [
            'Ngay_Tra_Phong        = :co',
            'So_Dem                = :nd',
            'Tam_Tinh              = :tam',
            'Tong_Tien             = :tong',
            'Trang_Thai_Thanh_Toan = :pay_st',
            'Yeu_Cau_Dac_Biet      = :gc',
            'Ngay_Cap_Nhat         = NOW()',
        ];
        $parExt = [
            ':co'     => $newCheckout,
            ':nd'     => $soDemMoi,
            ':tam'    => $tamTinhMoiExt,
            ':tong'   => $tongMoiExt,
            ':pay_st' => $newPayStatusExt,
            ':gc'     => $ghiChuDp,
            ':id'     => $reqBid,
        ];
        if ($hasThuePhiCol) {
            $setExt[]            = 'Thue_Phi = :thue_phi';
            $parExt[':thue_phi'] = $thuePhiMoiExt;
        }
        // Đồng bộ lại So_Tien_Can_Coc nếu đơn chưa thanh toán cọc
        if ($confirmedPaidExt <= 0.01) {
            $depModeDp = (string)($dpExt['Chinh_Sach_Coc_Ap_Dung'] ?? '');
            $depPctDp  = isset($dpExt['Ty_Le_Coc_Ap_Dung']) && $dpExt['Ty_Le_Coc_Ap_Dung'] !== null ? (float)$dpExt['Ty_Le_Coc_Ap_Dung'] : null;
            if ($depModeDp === 'deposit_percent' && $depPctDp !== null && $depPctDp > 0) {
                $setExt[]           = 'So_Tien_Can_Coc = :can_coc';
                $parExt[':can_coc'] = round($tongMoiExt * ($depPctDp / 100.0));
            } elseif ($depModeDp === 'prepay_100') {
                $setExt[]           = 'So_Tien_Can_Coc = :can_coc';
                $parExt[':can_coc'] = $tongMoiExt;
            } elseif ($depModeDp === 'deposit_fixed' && isset($dpExt['So_Tien_Can_Coc']) && $dpExt['So_Tien_Can_Coc'] !== null) {
                $setExt[]           = 'So_Tien_Can_Coc = :can_coc';
                $parExt[':can_coc'] = min($tongMoiExt, max(0.0, (float)$dpExt['So_Tien_Can_Coc']));
            }
        }
        $db->prepare('UPDATE DATPHONG SET ' . implode(', ', $setExt) . ' WHERE Ma_Dat_Phong = :id')->execute($parExt);

        // Cập nhật toàn bộ DATPHONG_PHONG và snapshot giá từng đêm DATPHONG_GIA_PHONG
        $stUpdDppExt = $db->prepare('UPDATE DATPHONG_PHONG SET Gia_Moi_Dem = :avg_p, Thanh_Tien = :tt WHERE Ma_Dat_Phong_Phong = :pid');
        $stDelSnExt  = $db->prepare('DELETE FROM DATPHONG_GIA_PHONG WHERE Ma_Dat_Phong_Phong = :pid AND Ngay_Luu_Tru >= :co_old');
        $stInsSnExt  = $db->prepare('INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem) VALUES (:pid, :ngay, :gia)');
        foreach ($stagedPlans as $sp) {
            $avgP = round($sp['thanh_tien_moi'] / max(1, $soDemMoi * $sp['so_phong']), 2);
            $stUpdDppExt->execute([':avg_p' => $avgP, ':tt' => $sp['thanh_tien_moi'], ':pid' => $sp['dpp_id']]);
            $stDelSnExt->execute([':pid' => $sp['dpp_id'], ':co_old' => $oldCheckoutDb]);
            foreach ($sp['nightly_breakdown'] as $nr) {
                $stInsSnExt->execute([':pid' => $sp['dpp_id'], ':ngay' => (string)$nr['ngay'], ':gia' => (float)$nr['gia_thuc_te']]);
            }
        }

        $staffApproveNote = $note !== '' ? mb_substr($note, 0, 240, 'UTF-8') : 'Duyệt & áp dụng gia hạn lưu trú theo yêu cầu khách hàng';
        try {
            $db->prepare("
                INSERT INTO LICH_SU_HO_TRO_DON (
                    Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                    Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                    Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
                ) VALUES (
                    :dp_id, :uid, :role, 'change_date',
                    :ci_old, :co_old, :ci_new, :co_new,
                    :t_old, :t_new, :diff, :paid, :ly_do, NOW()
                )
            ")->execute([
                ':dp_id'  => $reqBid,
                ':uid'    => $actorId,
                ':role'   => $actorRole,
                ':ci_old' => $oldCheckinDb,
                ':co_old' => $oldCheckoutDb,
                ':ci_new' => $oldCheckinDb,
                ':co_new' => $newCheckout,
                ':t_old'  => $oldTongExt,
                ':t_new'  => $tongMoiExt,
                ':diff'   => $priceDiffExt,
                ':paid'   => $confirmedPaidExt,
                ':ly_do'  => sprintf(
                    'Duyệt yêu cầu gia hạn #%d (+%d đêm: %s → %s, thuế/phí %.2f%%, +%s ₫) · %s',
                    $reqId,
                    $soDemThem,
                    date('d/m/Y', strtotime($oldCheckoutDb)),
                    date('d/m/Y', strtotime($newCheckout)),
                    $taxFeePct,
                    number_format($priceDiffExt, 0, ',', '.'),
                    $staffApproveNote
                ),
            ]);
        } catch (Throwable $audErr) {
            error_log('[WR-ADM-014] LICH_SU_HO_TRO_DON insert skipped: ' . $audErr->getMessage());
        }

        $prevNote = trim((string)($reqRow['Ghi_Chu'] ?? ''));
        $newNote  = ($prevNote !== '' ? ($prevNote . ' | ') : '')
            . 'Hoàn tất duyệt (' . date('d/m/Y H:i') . '): ' . $staffApproveNote
            . ' (chênh lệch +' . number_format($priceDiffExt, 0, ',', '.') . ' ₫)';
        $db->prepare("
            UPDATE YEU_CAU_GIA_HAN
            SET Ngay_Tra_Cu     = :co_old,
                So_Dem_Them     = :nights,
                Chi_Phi_Du_Kien = :diff,
                Trang_Thai      = 'da_hoan_tat',
                Ma_Nguoi_Xu_Ly  = :uid,
                Ghi_Chu         = :note,
                Ngay_Cap_Nhat   = NOW()
            WHERE Ma_Yeu_Cau = :rid
        ")->execute([
            ':co_old' => $oldCheckoutDb,
            ':nights' => $soDemThem,
            ':diff'   => $priceDiffExt,
            ':uid'    => $actorId,
            ':note'   => $newNote,
            ':rid'    => $reqId,
        ]);

        if (!function_exists('syncBookingCommissionSnapshot') && is_file(__DIR__ . '/commission-functions.php')) {
            require_once __DIR__ . '/commission-functions.php';
        }
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $reqBid);
        }

        // Thông báo trong ứng dụng (cùng transaction/savepoint để kiểm thử rollback không để lại rác)
        $conLaiAfter = max(0.0, round($tongMoiExt - $confirmedPaidExt, 2));
        $coNewVn     = date('d/m/Y', strtotime($newCheckout));
        boEmitInAppBookingAlert(
            $db,
            $reqBid,
            (int)$dpExt['Ma_Khach_San'],
            !empty($dpExt['Ma_Nguoi_Dung']) ? (int)$dpExt['Ma_Nguoi_Dung'] : null,
            'Gia hạn lưu trú đã được duyệt',
            'Đơn ' . (string)$dpExt['Ma_Don_Dat_Phong'] . ' đã được gia hạn thêm ' . $soDemThem . ' đêm đến ' . $coNewVn
                . ' (phát sinh +' . number_format($priceDiffExt, 0, ',', '.') . ' ₫'
                . ($conLaiAfter > 0.01 ? (', còn phải thanh toán ' . number_format($conLaiAfter, 0, ',', '.') . ' ₫') : '')
                . ').',
            'stay_extension_approved',
            in_array($actorRole, ['hotel_admin', 'doi_tac'], true) ? 'hotel_admin' : ($actorRole === 'operator' ? 'operator' : 'admin'),
            $actorId
        );

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        } elseif ($useSavepoint) {
            $db->exec('RELEASE SAVEPOINT ' . $spName);
            $useSavepoint = false;
        }

        // Chỉ gửi email khi thực sự đã commit ra ngoài (không gửi email trong transaction test đang mở)
        if (!$db->inTransaction()) {
            try {
                if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                    require_once __DIR__ . '/mail-functions.php';
                }
                if (function_exists('sendBookingConfirmationEmail')) {
                    sendBookingConfirmationEmail($db, $reqBid, 'booking_extended', 'ext_' . $reqId);
                }
                if (function_exists('sendPartnerBookingNotificationEmail')) {
                    sendPartnerBookingNotificationEmail($db, $reqBid, 'booking_extended', 'ext_' . $reqId);
                }
            } catch (Throwable $mailErr) {
                // Không làm hỏng luồng duyệt gia hạn nếu SMTP lỗi
            }
        }

        return [
            'success'           => true,
            'http_status'       => 200,
            'request_id'        => $reqId,
            'booking_id'        => $reqBid,
            'booking_code'      => (string)$dpExt['Ma_Don_Dat_Phong'],
            'old_checkout'      => $oldCheckoutDb,
            'new_checkout'      => $newCheckout,
            'added_nights'      => $soDemThem,
            'new_total'         => $tongMoiExt,
            'price_diff'        => $priceDiffExt,
            'remaining_balance' => $conLaiAfter,
            'room_lines_synced' => count($stagedPlans),
            'message'           => 'Đã duyệt & hoàn tất gia hạn yêu cầu #' . $reqId
                . ' cho đơn ' . (string)$dpExt['Ma_Don_Dat_Phong']
                . ' (trả phòng mới ' . $coNewVn . ', đồng bộ ' . count($stagedPlans) . ' hạng phòng, chênh lệch +' . number_format($priceDiffExt, 0, ',', '.') . ' ₫'
                . ($conLaiAfter > 0.01 ? (', khách còn thanh toán ' . number_format($conLaiAfter, 0, ',', '.') . ' ₫ qua VNPAY / tại quầy') : '')
                . ').',
        ];
    } catch (Throwable $e) {
        $rollbackStep();
        error_log('[WR-ADM-014] boApproveStayExtensionRequest error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Không thể áp dụng yêu cầu gia hạn lưu trú. Vui lòng thử lại.'];
    }
}

/**
 * Thực hiện hủy đơn đặt phòng an toàn trong transaction.
 */
function executeBookingCancellation(PDO $db, int $actorId, string $actorRole, int $bookingId, string $lyDo, bool $isSupportMode = false): array
{
    if ($actorId <= 0 || $bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Thông tin đơn đặt phòng không hợp lệ.'];
    }
    if ($isSupportMode && !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền hỗ trợ hủy đơn đặt phòng.'];
    }
    $lyDo = trim($lyDo);
    if ($lyDo === '') {
        $lyDo = $isSupportMode ? 'Hỗ trợ hủy đơn theo yêu cầu khách hàng' : 'Khách hủy';
    }

    $startedTx    = false;
    $useSavepoint = false;
    $rollbackCancel = static function () use ($db, &$startedTx, &$useSavepoint): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_cancel_booking_sp');
                $db->exec('RELEASE SAVEPOINT bo_cancel_booking_sp');
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT bo_cancel_booking_sp');
            $useSavepoint = true;
        }

        // [BC165 + BC173 WR-BOOK-002] Pre-read không khóa toàn bộ hạng phòng để khóa Level 1
        // (PHONG_TON theo Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE) trước Level 2 (DATPHONG) chống deadlock.
        $stPreCancelDp = $db->prepare('SELECT Ngay_Nhan_Phong, Ngay_Tra_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stPreCancelDp->execute([':id' => $bookingId]);
        $preCancelDp = $stPreCancelDp->fetch(PDO::FETCH_ASSOC);
        if ($preCancelDp && !empty($preCancelDp['Ngay_Nhan_Phong']) && !empty($preCancelDp['Ngay_Tra_Phong'])) {
            $stPreRids = $db->prepare('SELECT DISTINCT Ma_Loai_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC');
            $stPreRids->execute([':id' => $bookingId]);
            $preRoomTypeIds = array_map('intval', $stPreRids->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($preRoomTypeIds)) {
                boOpsLockPhongTonSorted(
                    $db,
                    $preRoomTypeIds,
                    (string)$preCancelDp['Ngay_Nhan_Phong'],
                    (string)$preCancelDp['Ngay_Tra_Phong']
                );
            }
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);

        if (!$dp) {
            $rollbackCancel();
            return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $allRoomRows = boOpsGetBookingRoomLines($db, $bookingId, true);

        if (!$isSupportMode && (int)($dp['Ma_Nguoi_Dung'] ?? 0) !== $actorId) {
            $rollbackCancel();
            return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền hủy đơn đặt phòng này.'];
        }

        $curStatus = (string)$dp['Trang_Thai_Dat_Phong'];
        if ($curStatus === 'da_huy') {
            $rollbackCancel();
            return ['success' => false, 'http_status' => 409, 'reason' => 'already_cancelled', 'message' => 'Đơn đặt phòng đã được hủy trước đó (chống hoàn kho 2 lần).'];
        }
        if (!in_array($curStatus, ['cho_xac_nhan', 'da_xac_nhan'], true)) {
            $rollbackCancel();
            return ['success' => false, 'http_status' => 409, 'reason' => 'cannot_cancel', 'message' => "Không thể hủy đơn ở trạng thái '{$curStatus}' (ví dụ đã nhận/trả phòng)."];
        }

        require_once __DIR__ . '/deposit-policy-functions.php';
        $confirmedPaid   = getConfirmedPaidAmount($db, $bookingId);
        $alreadyRefunded = getCompletedRefundedSum($db, $bookingId);
        $netPaid         = round(max(0.0, $confirmedPaid - $alreadyRefunded), 2);
        $refundInfo      = ($netPaid > 0)
            ? calculateBookingCancelRefundByPolicy($dp, $netPaid)
            : ['refund_amount' => 0.0, 'refund_pct' => 0.0];

        // [BC173 WR-POST-004] Áp dụng ưu đãi chính sách hủy theo hạng thành viên từ CAU_HINH_HANG_THANH_VIEN (chỉ khi Admin bật Kich_Hoat=1 & Kich_Hoat_Chinh_Sach_Huy=1)
        $tierCancelInfo = null;
        if ($netPaid > 0 && !empty($dp['Ma_Nguoi_Dung'])) {
            if (!function_exists('boEvaluateTierCancelPolicy') && is_file(__DIR__ . '/loyalty-functions.php')) {
                require_once __DIR__ . '/loyalty-functions.php';
            }
            if (function_exists('boEvaluateTierCancelPolicy')) {
                try {
                    $tierCancelInfo = boEvaluateTierCancelPolicy($db, (int)$dp['Ma_Nguoi_Dung']);
                    $tierActive = !empty($tierCancelInfo['active'])
                        || !empty($tierCancelInfo['enabled'])
                        || !empty($tierCancelInfo['kich_hoat_chinh_sach_huy']);
                    if ($tierActive) {
                        $extraFreeH = max(0, (int)($tierCancelInfo['extra_free_cancel_hours'] ?? ($tierCancelInfo['gio_huy_mien_phi_them'] ?? 0)));
                        $prefPctRaw = $tierCancelInfo['preferred_refund_percent'] ?? ($tierCancelInfo['ty_le_hoan_tien_uu_dai'] ?? null);
                        $prefPct    = ($prefPctRaw !== null && is_numeric($prefPctRaw)) ? max(0.0, min(100.0, (float)$prefPctRaw)) : null;
                        $baseSnap   = !empty($dp['Snapshot_Chinh_Sach_Huy']) ? json_decode((string)$dp['Snapshot_Chinh_Sach_Huy'], true) : null;
                        $baseFreeOk = is_array($baseSnap) ? !empty($baseSnap['free_cancel_allowed']) : true;
                        $baseFreeH  = is_array($baseSnap) ? max(0, (int)($baseSnap['free_cancel_hours'] ?? 72)) : 72;
                        $effFreeH   = max(0, $baseFreeH - $extraFreeH);
                        $hoursLeft  = isset($refundInfo['hours_before']) ? (float)$refundInfo['hours_before'] : ((strtotime(((string)$dp['Ngay_Nhan_Phong']) . ' 14:00:00') - time()) / 3600.0);
                        $tierPct    = (float)($refundInfo['refund_pct'] ?? 0.0);
                        if ($baseFreeOk && $extraFreeH > 0 && $hoursLeft >= $effFreeH) {
                            $tierPct = max($tierPct, 100.0);
                        }
                        if ($prefPct !== null) {
                            $tierPct = max($tierPct, $prefPct);
                        }
                        $tierRefundAmt = min($netPaid, round($netPaid * ($tierPct / 100.0)));
                        if ($tierRefundAmt > (float)($refundInfo['refund_amount'] ?? 0.0)) {
                            $refundInfo['refund_pct']    = $tierPct;
                            $refundInfo['refund_amount'] = $tierRefundAmt;
                            $refundInfo['fee_amount']    = round(max(0.0, $netPaid - $tierRefundAmt), 2);
                        }
                    }
                } catch (Throwable $tierErr) {
                    error_log('[cancel][tier-policy] ' . $tierErr->getMessage());
                }
            }
        }
        $soTienHoan      = $netPaid > 0 ? min($netPaid, (float)($refundInfo['refund_amount'] ?? 0.0)) : 0.0;

        $db->prepare("UPDATE DATPHONG SET Trang_Thai_Dat_Phong = 'da_huy', Da_Giai_Phong_Giu_Cho = 1, Ly_Do_Giai_Phong = COALESCE(Ly_Do_Giai_Phong, :ly_do_rel), Thoi_Gian_Giai_Phong = COALESCE(Thoi_Gian_Giai_Phong, NOW()), Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id")
           ->execute([':ly_do_rel' => 'Hủy đơn: ' . mb_substr($lyDo, 0, 200, 'UTF-8'), ':id' => $bookingId]);

        // [BC178 PMS-BUG-05] Giải phóng phân phòng dự kiến (dang_gan -> da_huy) khi hủy đơn
        if (function_exists('boReleasePreAssignedPhysicalRoomsOnCancel')) {
            boReleasePreAssignedPhysicalRoomsOnCancel($db, $bookingId, $actorId, $actorRole, 'Hủy đơn đặt phòng: ' . $lyDo);
        }

        // [BC160 / BUG-BK-01] Đóng các giao dịch cho_thanh_toan còn treo về that_bai khi hủy đơn (bảo toàn 100% giao dịch thanh_cong / hoan_tien).
        $db->prepare("
            UPDATE THANHTOAN
            SET Trang_Thai = 'that_bai',
                Noi_Dung   = CONCAT(COALESCE(Noi_Dung, ''), ' | Don dat phong da bi huy')
            WHERE Ma_Dat_Phong = :id
              AND Trang_Thai = 'cho_thanh_toan'
        ")->execute([':id' => $bookingId]);

        // Thu hồi yêu cầu hoàn chênh lệch đổi ngày chưa chi (cho_xu_ly hoặc da_chap_thuan) để tránh xung đột/hoàn trùng khi hủy đơn;
        // không đụng các khoản đã hoàn tất (da_hoan_tien).
        $stCancelPendingDiff = $db->prepare("
            UPDATE HOANTIEN
            SET Trang_Thai     = 'tu_choi',
                Ma_Nguoi_Xu_Ly = :uid,
                Ly_Do_Xu_Ly    = 'Tự động thu hồi yêu cầu/phê duyệt hoàn chênh lệch đổi ngày chưa chi do đơn đặt phòng đã bị hủy',
                Ngay_Xu_Ly     = NOW()
            WHERE Ma_Dat_Phong = :id
              AND Loai_Hoan_Tien = 'giam_gia_doi_ngay'
              AND Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan')
        ");
        $stCancelPendingDiff->execute([':uid' => $actorId, ':id' => $bookingId]);
        $cancelledPendingDiff = $stCancelPendingDiff->rowCount() > 0;

        // [BC174 WR-POST-006 / INV-07] Đóng mọi yêu cầu đổi ngày đang chờ duyệt khi đơn đặt phòng bị hủy
        $cancelledPendingDateChange = false;
        try {
            $stCancelPendingYcdn = $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai     = 'tu_choi',
                    Ma_Nguoi_Xu_Ly = :uid,
                    Vai_Tro_Xu_Ly  = :role,
                    Ly_Do_Xu_Ly    = 'Tự động đóng yêu cầu đổi ngày do đơn đặt phòng đã bị hủy',
                    Ngay_Xu_Ly     = NOW(),
                    Ngay_Cap_Nhat  = NOW()
                WHERE Ma_Dat_Phong = :id
                  AND Trang_Thai   = 'cho_duyet'
            ");
            $stCancelPendingYcdn->execute([':uid' => $actorId, ':role' => $actorRole, ':id' => $bookingId]);
            $cancelledPendingDateChange = $stCancelPendingYcdn->rowCount() > 0;
        } catch (Throwable $ycdnCancelErr) {
            // Phòng thủ an toàn nếu bảng chưa khởi tạo
        }

        $db->prepare("
            INSERT INTO HUY_DATPHONG (Ma_Dat_Phong, Ma_Nguoi_Huy, Ly_Do_Huy, So_Tien_Hoan, Ngay_Huy)
            VALUES (:bid, :uid, :ly_do, :hoan, NOW())
        ")->execute([
            ':bid'   => $bookingId,
            ':uid'   => $actorId,
            ':ly_do' => $lyDo,
            ':hoan'  => $soTienHoan,
        ]);

        // [BC173 WR-BOOK-002] Hoàn trả tồn phòng cho TẤT CẢ các dòng loại phòng trong cùng transaction (theo Ma_Loai_Phong ASC)
        $restoredRoomLines = 0;
        $restoredRoomsQty  = 0;
        if (!empty($allRoomRows) && !empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
            $wasConfirmedByHotel = ($curStatus !== 'cho_xac_nhan') || !empty($dp['Ma_Xac_Nhan_Khach_San']);
            foreach ($allRoomRows as $rLine) {
                $rLineId  = (int)($rLine['Ma_Loai_Phong'] ?? 0);
                $rLineQty = max(1, (int)($rLine['So_Luong_Phong'] ?? 1));
                if ($rLineId <= 0) {
                    continue;
                }
                increaseInventory(
                    $db,
                    $rLineId,
                    (string)$dp['Ngay_Nhan_Phong'],
                    (string)$dp['Ngay_Tra_Phong'],
                    $rLineQty,
                    $wasConfirmedByHotel
                );
                logRoomHoldAudit(
                    $db,
                    $bookingId,
                    (int)$dp['Ma_Khach_San'],
                    $rLineId,
                    $rLineQty,
                    'hold_cancelled_released',
                    $dp['Thoi_Han_Giu_Cho'] ?? null,
                    $curStatus,
                    'da_huy',
                    $actorId,
                    $actorRole,
                    'Hủy đơn & hoàn trả tồn phòng: ' . $lyDo
                );
                $restoredRoomLines++;
                $restoredRoomsQty += $rLineQty;
            }
        }

        // Hoàn trả 1 lượt sử dụng mã giảm giá (nếu đơn có áp dụng mã), giữ nguyên snapshot trên DATPHONG
        $couponRestored = false;
        if (!empty($dp['Ma_Giam_Gia'])) {
            $couponRestored = restoreCouponUsageOnCancel($db, (int)$dp['Ma_Giam_Gia']);
        }

        // [BC173 WR-BOOK-015] Tự động hoàn lại điểm thưởng đã quy đổi (nếu có) theo cơ chế idempotent
        $loyaltyRefundRes = null;
        if (!function_exists('boRefundLoyaltyPointsOnCancel') && is_file(__DIR__ . '/loyalty-functions.php')) {
            require_once __DIR__ . '/loyalty-functions.php';
        }
        if (function_exists('boRefundLoyaltyPointsOnCancel')) {
            try {
                $loyaltyRefundRes = boRefundLoyaltyPointsOnCancel($db, $bookingId, $actorId, $lyDo);
            } catch (Throwable $loyErr) {
                error_log('[cancel][loyalty-refund] ' . $loyErr->getMessage());
            }
        }

        // Ghi lịch sử hỗ trợ / hủy đơn
        $db->prepare("
            INSERT INTO LICH_SU_HO_TRO_DON (
                Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
            ) VALUES (
                :dp_id, :uid, :role, 'cancel',
                :ci, :co, NULL, NULL,
                :t_old, :t_old2, :diff, :paid, :ly_do, NOW()
            )
        ")->execute([
            ':dp_id' => $bookingId,
            ':uid'   => $actorId,
            ':role'  => $actorRole,
            ':ci'    => $dp['Ngay_Nhan_Phong'],
            ':co'    => $dp['Ngay_Tra_Phong'],
            ':t_old' => (float)$dp['Tong_Tien'],
            ':t_old2'=> (float)$dp['Tong_Tien'],
            ':diff'  => $confirmedPaid > 0 ? -$confirmedPaid : 0.0,
            ':paid'  => $confirmedPaid,
            ':ly_do' => $lyDo,
        ]);

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        } elseif ($useSavepoint) {
            $db->exec('RELEASE SAVEPOINT bo_cancel_booking_sp');
            $useSavepoint = false;
        }

        // [BC83.3] Đồng bộ snapshot hoa hồng nền tảng HOA_HONG_DON sau khi hủy đơn
        require_once __DIR__ . '/commission-functions.php';
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        if (!$db->inTransaction()) {
            try {
                if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                    require_once __DIR__ . '/mail-functions.php';
                }
                if (function_exists('sendBookingConfirmationEmail')) {
                    sendBookingConfirmationEmail($db, $bookingId, 'booking_cancelled', 'cancelled_' . $bookingId);
                }
                if (function_exists('sendPartnerBookingNotificationEmail')) {
                    sendPartnerBookingNotificationEmail($db, $bookingId, 'booking_cancelled', 'cancelled_' . $bookingId);
                }
            } catch (Throwable $mailErr) {
                // Không làm gián đoạn luồng hủy đơn nếu SMTP lỗi
            }
        }

        $notePaid = $netPaid > 0
            ? ' Đơn đã thực thu ròng ' . number_format($netPaid, 0, ',', '.') . ' ₫' . ($alreadyRefunded > 0 ? ' (đã hoàn trước đó ' . number_format($alreadyRefunded, 0, ',', '.') . ' ₫)' : '') . ' — cần xử lý qua quy trình Hoàn tiền nếu đủ điều kiện.'
            : '';

        return [
            'success'                      => true,
            'http_status'                  => 200,
            'refund_amount'                => $soTienHoan,
            'confirmed_paid'               => $confirmedPaid,
            'already_refunded'             => $alreadyRefunded,
            'net_paid'                     => $netPaid,
            'coupon_restored'              => $couponRestored,
            'restored_room_lines'          => $restoredRoomLines,
            'restored_rooms_qty'           => $restoredRoomsQty,
            'loyalty_refund'               => $loyaltyRefundRes,
            'tier_cancel_policy'           => $tierCancelInfo,
            'cancelled_pending_diff_refund'=> $cancelledPendingDiff,
            'cancelled_pending_date_change'=> $cancelledPendingDateChange,
            'message'                      => 'Đã hủy đơn ' . $dp['Ma_Don_Dat_Phong'] . ' và hoàn trả tồn phòng từng đêm (' . $restoredRoomsQty . ' phòng / ' . $restoredRoomLines . ' hạng phòng).' . ($couponRestored ? ' Đã hoàn lại 1 lượt sử dụng mã giảm giá.' : '') . ($cancelledPendingDiff ? ' Đã hủy yêu cầu hoàn chênh lệch đổi ngày đang chờ.' : '') . ($cancelledPendingDateChange ? ' Đã tự động đóng yêu cầu đổi ngày đang chờ duyệt.' : '') . $notePaid,
        ];
    } catch (Throwable $e) {
        $rollbackCancel();
        return ['success' => false, 'http_status' => 500, 'reason' => 'cancel_failed', 'message' => 'Không thể hủy đơn đặt phòng.'];
    }
}

/**
 * Thực hiện đổi ngày đặt phòng an toàn trong transaction:
 * kiểm tra tồn phòng & giá từng đêm mới, cập nhật snapshot DATPHONG_GIA_PHONG, giữ nguyên THANHTOAN.
 */
function executeBookingDateChange(PDO $db, int $actorId, string $actorRole, int $bookingId, string $newCheckin, string $newCheckout, string $lyDo = '', bool $isSupportMode = false): array
{
    if ($actorId <= 0 || $bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Thông tin đơn đặt phòng không hợp lệ.'];
    }
    if ($isSupportMode && !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền hỗ trợ đổi ngày đơn đặt phòng.'];
    }

    $dateRx = '/^\d{4}-\d{2}-\d{2}$/';
    $validDate = static function (string $d) use ($dateRx): bool {
        if (!preg_match($dateRx, $d)) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    };
    if (!$validDate($newCheckin) || !$validDate($newCheckout) || $newCheckout <= $newCheckin || $newCheckin < date('Y-m-d')) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Khoảng ngày nhận/trả phòng mới không hợp lệ.'];
    }
    if (function_exists('boValidateStayDateRange')) {
        $stayRangeCheck = boValidateStayDateRange($newCheckin, $newCheckout, false);
        if (empty($stayRangeCheck['valid'])) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => implode(' ', (array)($stayRangeCheck['errors'] ?? ['Khoảng ngày nhận/trả phòng mới vượt giới hạn cho phép.']))];
        }
    }

    $lyDo = trim($lyDo);
    if ($lyDo === '') {
        $lyDo = $isSupportMode ? 'Hỗ trợ đổi ngày lưu trú theo yêu cầu khách hàng' : 'Khách tự đổi ngày';
    }

    $startedTx    = false;
    $useSavepoint = false;
    $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_date_change_sp');
                $db->exec('RELEASE SAVEPOINT bo_date_change_sp');
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT bo_date_change_sp');
            $useSavepoint = true;
        }

        // [BC165 + BC173 WR-BOOK-002] Pre-read không khóa để khóa Level 1
        // (PHONG_TON hợp nhất cũ+mới+newCheckout cho TẤT CẢ hạng phòng theo Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE)
        // trước Level 2 (DATPHONG FOR UPDATE), loại bỏ hoàn toàn nguy cơ deadlock khi đặt/đổi ngày đồng thời.
        $stPreDcDp = $db->prepare('SELECT Ngay_Nhan_Phong, Ngay_Tra_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stPreDcDp->execute([':id' => $bookingId]);
        $preDcDp = $stPreDcDp->fetch(PDO::FETCH_ASSOC);
        if ($preDcDp) {
            $stPreDcRids = $db->prepare('SELECT DISTINCT Ma_Loai_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC');
            $stPreDcRids->execute([':id' => $bookingId]);
            $preDcRoomTypeIds = array_map('intval', $stPreDcRids->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($preDcRoomTypeIds)) {
                $minLockDate = min((string)($preDcDp['Ngay_Nhan_Phong'] ?: $newCheckin), $newCheckin);
                $maxLockDate = max((string)($preDcDp['Ngay_Tra_Phong'] ?: $newCheckout), $newCheckout);
                boOpsLockPhongTonSorted($db, $preDcRoomTypeIds, $minLockDate, $maxLockDate);
            }
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);

        if (!$dp) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }
        if (!$isSupportMode && (int)($dp['Ma_Nguoi_Dung'] ?? 0) !== $actorId) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền đổi ngày đơn đặt phòng này.'];
        }

        $curStatus = (string)$dp['Trang_Thai_Dat_Phong'];
        if (!in_array($curStatus, ['cho_xac_nhan', 'da_xac_nhan'], true)) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 409, 'reason' => 'cannot_change_date', 'message' => "Không thể đổi ngày cho đơn ở trạng thái '{$curStatus}'."];
        }

        $oldCheckin  = (string)$dp['Ngay_Nhan_Phong'];
        $oldCheckout = (string)$dp['Ngay_Tra_Phong'];
        if ($oldCheckin === $newCheckin && $oldCheckout === $newCheckout) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 409, 'reason' => 'same_dates', 'message' => 'Ngày mới trùng với ngày lưu trú hiện tại (chống thao tác lặp).'];
        }

        $roomLines = boOpsGetBookingRoomLines($db, $bookingId, true);
        if (empty($roomLines)) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 400, 'reason' => 'missing_room', 'message' => 'Đơn thiếu thông tin loại phòng.'];
        }

        // [BC178 PMS-BUG-04] Lock any assigned physical rooms (dang_gan / dang_o) and verify zero maintenance or overlap conflicts on new dates
        if (function_exists('boAssertAssignedPhysicalRoomsConflictFreeForDates')) {
            $physDcChk = boAssertAssignedPhysicalRoomsConflictFreeForDates($db, $bookingId, $newCheckin, $newCheckout);
            if (empty($physDcChk['ok'])) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => (int)($physDcChk['http_status'] ?? 409),
                    'reason'      => (string)($physDcChk['reason'] ?? 'physical_room_conflict'),
                    'message'     => (string)($physDcChk['message'] ?? 'Phòng vật lý đang gán cho đơn bị xung đột lịch trong khoảng ngày mới.'),
                ];
            }
        }

        // 1. Tính giá nhiều đêm mới từ GIA_PHONG cho TẤT CẢ các dòng phòng (chặn nếu thiếu giá ở bất kỳ hạng phòng/đêm nào)
        $linePlans    = [];
        $tienPhongMoi = 0.0;
        $soDemMoi     = 0;
        foreach ($roomLines as $rLine) {
            $rtId      = (int)($rLine['Ma_Loai_Phong'] ?? 0);
            $soPhongDb = max(1, (int)($rLine['So_Luong_Phong'] ?? 1));
            $rtName    = (string)($rLine['Ten_Loai_Phong'] ?? ('Loại phòng #' . $rtId));
            if ($rtId <= 0) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 400, 'reason' => 'missing_room', 'message' => 'Đơn thiếu thông tin loại phòng.'];
            }
            $priceCalc = calculateMultiNightRoomPrice($db, $rtId, $newCheckin, $newCheckout, $soPhongDb);
            if (empty($priceCalc['ok'])) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 400, 'reason' => 'missing_price', 'message' => $rtName . ': ' . (string)($priceCalc['message'] ?? 'Ngày mới chưa đủ lịch giá phòng hợp lệ.')];
            }
            $soDemMoi     = (int)$priceCalc['nights'];
            $lineSub      = round((float)$priceCalc['room_total'], 2);
            $tienPhongMoi = round($tienPhongMoi + $lineSub, 2);
            $linePlans[]  = [
                'dpp_id'            => (int)$rLine['Ma_Dat_Phong_Phong'],
                'rt_id'             => $rtId,
                'rt_name'           => $rtName,
                'so_phong'          => $soPhongDb,
                'avg_nightly_price' => (float)$priceCalc['avg_nightly_price'],
                'line_total'        => $lineSub,
                'nightly_breakdown' => (array)($priceCalc['nightly_breakdown'] ?? []),
            ];
        }

        // 2. Hoàn trả tạm tồn ngày cũ cho TẤT CẢ dòng phòng (Ma_Loai_Phong ASC), kiểm tra tồn ngày mới cho TẤT CẢ dòng phòng trước khi trừ kho
        // [BC160 / BUG-BK-03] Giữ đồng bộ đúng cột So_Phong_Da_Xac_Nhan / So_Phong_Giu_Cho khi đổi ngày đơn đã xác nhận
        $wasConfirmedByHotel = ($curStatus !== 'cho_xac_nhan') || !empty($dp['Ma_Xac_Nhan_Khach_San']);
        foreach ($linePlans as $lp) {
            increaseInventory($db, $lp['rt_id'], $oldCheckin, $oldCheckout, $lp['so_phong'], $wasConfirmedByHotel);
        }
        foreach ($linePlans as $lp) {
            $availNew = checkRoomAvailability($db, $lp['rt_id'], $newCheckin, $newCheckout, $lp['so_phong'], true, $bookingId);
            if (empty($availNew['available'])) {
                $rollbackStep();
                if (($availNew['reason'] ?? '') === 'late_checkout_turnover_reserved') {
                    return [
                        'success'      => false,
                        'http_status'  => 409,
                        'reason'       => 'late_checkout_turnover_reserved',
                        'availability' => $availNew,
                        'message'      => 'Không thể đổi sang khoảng ngày mới do ' . $lp['rt_name'] . ' trùng quỹ phòng Trả phòng muộn 15:00 (#96): '
                            . (string)($availNew['message'] ?? 'Không đủ phòng khả dụng cho lượt nhận phòng 14:00.'),
                    ];
                }
                return ['success' => false, 'http_status' => 409, 'reason' => 'no_room', 'availability' => $availNew, 'message' => $lp['rt_name'] . ': Khoảng ngày mới không đủ phòng trống.'];
            }
        }
        foreach ($linePlans as $lp) {
            if (!decreaseInventory($db, $lp['rt_id'], $newCheckin, $newCheckout, $lp['so_phong'], $bookingId)) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'no_room', 'message' => $lp['rt_name'] . ': Khoảng ngày mới không đủ phòng trống.'];
            }
            if ($wasConfirmedByHotel) {
                confirmHeldInventory($db, $lp['rt_id'], $newCheckin, $newCheckout, $lp['so_phong']);
            }
        }

        // [BC164 + BC173 WR-BOOK-002] Kiểm định nguyên tử quỹ phòng dự phòng quay vòng cho dịch vụ Trả phòng muộn đến 15:00 (#96) trên ngày trả phòng mới cho TẤT CẢ loại phòng
        if (!function_exists('boAssertLateCheckoutCapacityWithLock') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }
        $hasExplicitLateCheckout = function_exists('boBookingHasExplicitLateCheckout') && boBookingHasExplicitLateCheckout($db, $bookingId);
        $hasSuiteLateCheckout    = false;
        $lateCheckoutEval        = null;
        foreach ($linePlans as $lp) {
            $rtIncludesLc = function_exists('boRoomTypeIncludesLateCheckout') && boRoomTypeIncludesLateCheckout($db, $lp['rt_id']);
            if ($hasExplicitLateCheckout && !$rtIncludesLc && function_exists('boAssertLateCheckoutCapacityWithLock')) {
                $lineLcEval = boAssertLateCheckoutCapacityWithLock($db, $lp['rt_id'], $newCheckout, $lp['so_phong'], $bookingId);
                $lateCheckoutEval = $lineLcEval;
                if (empty($lineLcEval['ok'])) {
                    $rollbackStep();
                    return [
                        'success'                    => false,
                        'http_status'                => 409,
                        'reason'                     => 'late_checkout_unavailable_for_dates',
                        'late_checkout_availability' => $lineLcEval,
                        'message'                    => 'Không thể đổi sang ngày trả phòng mới do ' . $lp['rt_name'] . ' có dịch vụ Trả phòng muộn đến 15:00 (#96): '
                            . (string)($lineLcEval['message'] ?? 'Không đủ suất phòng dự phòng quay vòng.')
                            . ' Vui lòng chọn ngày trả phòng khác hoặc hủy dịch vụ trả phòng muộn trước khi đổi ngày.',
                    ];
                }
            } elseif (!$hasExplicitLateCheckout && $rtIncludesLc && function_exists('boEvaluateLateCheckoutAvailability')) {
                $hasSuiteLateCheckout = true;
                $suiteEval = boEvaluateLateCheckoutAvailability($db, $lp['rt_id'], $newCheckout, $lp['so_phong'], $bookingId, true);
                if ($lateCheckoutEval === null || empty($suiteEval['available'])) {
                    $lateCheckoutEval = $suiteEval;
                }
            }
        }

        // 3. [BC174 WR-POST-006] Tính tổng tiền mới qua bộ định giá dùng chung (phòng + dịch vụ + thuế DOITAC động - tách bạch mã giảm giá & điểm thưởng)
        $pricingEval = boCalculateBookingDateChangePricing($db, $dp, $roomLines, $newCheckin, $newCheckout, $linePlans);
        if (empty($pricingEval['ok'])) {
            $rollbackStep();
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => (string)($pricingEval['reason'] ?? 'missing_price'),
                'message'     => (string)($pricingEval['message'] ?? 'Không thể tính lại giá cho khoảng ngày mới.'),
            ];
        }
        $tienPhongMoi      = (float)$pricingEval['tien_phong_moi'];
        $tienDichVu        = (float)$pricingEval['tien_dich_vu'];
        $taxFeePct         = (float)$pricingEval['ty_le_thue_phi'];
        $thuePhiMoi        = (float)$pricingEval['thue_phi_moi'];
        $soTienGiamMaMoi   = (float)$pricingEval['giam_gia_ma_moi'];
        $soTienGiamDiemMoi = (float)$pricingEval['giam_gia_diem_moi'];
        $soTienGiam        = (float)$pricingEval['so_tien_giam_moi'];
        $couponAdjNote     = (string)$pricingEval['coupon_adj_note'];
        $oldTongTien       = (float)$pricingEval['tong_tien_cu'];
        $newTongTien       = (float)$pricingEval['tong_tien_moi'];
        $priceDiff         = (float)$pricingEval['chenh_lech_tien'];
        $confirmedPaid     = (float)$pricingEval['confirmed_paid'];
        $completedRefunded = (float)$pricingEval['completed_refunded'];
        $giamNghiaVu       = (float)$pricingEval['giam_nghia_vu'];
        $netPaid           = (float)$pricingEval['net_paid'];
        $nghiaVuMoi        = (float)$pricingEval['nghia_vu_moi'];
        $conThieu          = (float)$pricingEval['con_thieu'];
        $traDu             = (float)$pricingEval['tra_du'];

        // 4. Cập nhật DATPHONG (bao gồm So_Tien_Giam & Thue_Phi nếu cột tồn tại), DATPHONG_PHONG và snapshot DATPHONG_GIA_PHONG
        $hasThuePhiCol = array_key_exists('Thue_Phi', $dp);
        $updDpFields = [
            'Ngay_Nhan_Phong = :ci',
            'Ngay_Tra_Phong  = :co',
            'So_Dem          = :nd',
            'Tam_Tinh        = :tam',
            'So_Tien_Giam    = :giam',
            'Tong_Tien       = :tong',
            'Ngay_Cap_Nhat   = NOW()',
        ];
        $updDpParams = [
            ':ci'   => $newCheckin,
            ':co'   => $newCheckout,
            ':nd'   => $soDemMoi,
            ':tam'  => $tienPhongMoi,
            ':giam' => $soTienGiam,
            ':tong' => $newTongTien,
            ':id'   => $bookingId,
        ];
        if ($hasThuePhiCol) {
            $updDpFields[]           = 'Thue_Phi        = :thue_phi';
            $updDpParams[':thue_phi'] = $thuePhiMoi;
        }
        // Đồng bộ lại So_Tien_Can_Coc nếu đơn chưa thanh toán cọc và dùng tỷ lệ % hoặc trả trước 100%
        if ($confirmedPaid <= 0.01) {
            $depModeDp = (string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? '');
            $depPctDp  = isset($dp['Ty_Le_Coc_Ap_Dung']) && $dp['Ty_Le_Coc_Ap_Dung'] !== null ? (float)$dp['Ty_Le_Coc_Ap_Dung'] : null;
            if ($depModeDp === 'deposit_percent' && $depPctDp !== null && $depPctDp > 0) {
                $updDpFields[]          = 'So_Tien_Can_Coc = :can_coc';
                $updDpParams[':can_coc'] = round($newTongTien * ($depPctDp / 100.0));
            } elseif ($depModeDp === 'prepay_100') {
                $updDpFields[]          = 'So_Tien_Can_Coc = :can_coc';
                $updDpParams[':can_coc'] = $newTongTien;
            } elseif ($depModeDp === 'deposit_fixed' && isset($dp['So_Tien_Can_Coc']) && $dp['So_Tien_Can_Coc'] !== null) {
                $updDpFields[]          = 'So_Tien_Can_Coc = :can_coc';
                $updDpParams[':can_coc'] = min($newTongTien, max(0.0, (float)$dp['So_Tien_Can_Coc']));
            }
        }
        $db->prepare('UPDATE DATPHONG SET ' . implode(', ', $updDpFields) . ' WHERE Ma_Dat_Phong = :id')
           ->execute($updDpParams);

        // Đồng bộ trạng thái thanh toán theo công nợ thực tế (không giữ da_thanh_toan nếu còn thiếu tiền)
        $paymentStatusAfter = syncBookingPaymentStatusAfterAmountChange(
            $db,
            $bookingId,
            $newTongTien,
            (string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'),
            (string)($dp['Trang_Thai_Dat_Phong'] ?? '')
        );

        // Nếu tổng mới < đã trả ròng -> tạo hoặc cập nhật yêu cầu hoàn tiền trả dư đổi ngày (không tự đánh dấu đã hoàn).
        // Nếu đổi ngày tiếp theo làm hết trả dư -> hủy yêu cầu giam_gia_doi_ngay đang cho_xu_ly (nếu có).
        $autoRefundId = 0;
        $hasOpenRefund = false;
        if ($traDu <= 0.01) {
            $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai  = 'tu_choi',
                    Ly_Do_Xu_Ly = 'Tự động hủy do đổi ngày tiếp theo làm hết khoản trả dư',
                    Ngay_Xu_Ly  = NOW()
                WHERE Ma_Dat_Phong = :id
                  AND Loai_Hoan_Tien = 'giam_gia_doi_ngay'
                  AND Trang_Thai = 'cho_xu_ly'
            ")->execute([':id' => $bookingId]);
        } else {
            $stOpenHt = $db->prepare("SELECT Ma_Hoan_Tien, Loai_Hoan_Tien, Trang_Thai FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan') LIMIT 1 FOR UPDATE");
            $stOpenHt->execute([':id' => $bookingId]);
            $existingHt = $stOpenHt->fetch(PDO::FETCH_ASSOC);
            if ($existingHt) {
                $hasOpenRefund = true;
                $autoRefundId  = (int)$existingHt['Ma_Hoan_Tien'];
                if (($existingHt['Loai_Hoan_Tien'] ?? '') === 'giam_gia_doi_ngay' && ($existingHt['Trang_Thai'] ?? '') === 'cho_xu_ly') {
                    $db->prepare("UPDATE HOANTIEN SET So_Tien_De_Nghi = :amt, So_Tien_Da_Thanh_Toan = :paid WHERE Ma_Hoan_Tien = :rid")
                       ->execute([':amt' => $traDu, ':paid' => $netPaid, ':rid' => $autoRefundId]);
                }
            } else {
                $reqUserId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
                if ($reqUserId <= 0) {
                    $reqUserId = $actorId;
                }
                $noteDiff = sprintf(
                    'Tự động tạo từ đổi ngày %s→%s sang %s→%s; tổng cũ %s đ → tổng mới %s đ; đã trả ròng %s đ; trả dư %s đ.',
                    $oldCheckin,
                    $oldCheckout,
                    $newCheckin,
                    $newCheckout,
                    number_format($oldTongTien, 0, ',', '.'),
                    number_format($newTongTien, 0, ',', '.'),
                    number_format($netPaid, 0, ',', '.'),
                    number_format($traDu, 0, ',', '.')
                );
                $insHt = $db->prepare("
                    INSERT INTO HOANTIEN (
                        Ma_Dat_Phong, Ma_Nguoi_Yeu_Cau, So_Tien_Da_Thanh_Toan, So_Tien_De_Nghi,
                        So_Tien_Hoan_Thuc_Te, Ly_Do, Loai_Hoan_Tien, Phuong_Thuc, Ghi_Chu, Trang_Thai, Ngay_Yeu_Cau,
                        Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
                    ) VALUES (
                        :dp_id, :uid, :paid, :req_amt,
                        0.00, :ly_do, 'giam_gia_doi_ngay', 'chuyen_khoan', :ghi_chu, 'cho_xu_ly', NOW(), :data_source, :data_env, :data_verify
                    )
                ");
                $insHt->execute([
                    ':dp_id'   => $bookingId,
                    ':uid'     => $reqUserId,
                    ':paid'    => $netPaid,
                    ':req_amt' => $traDu,
                    ':ly_do'   => 'Hoàn tiền chênh lệch do đổi ngày đặt phòng',
                    ':ghi_chu' => $noteDiff,
                    ':data_source' => currentTransactionSource(), ':data_env' => currentDataEnvironment(), ':data_verify' => currentVerificationStatus(),
                ]);
                $autoRefundId = (int)$db->lastInsertId();
            }
        }

        // [BC173 WR-BOOK-002] Cập nhật TẤT CẢ các dòng DATPHONG_PHONG và snapshot giá từng đêm DATPHONG_GIA_PHONG
        $stUpdDppLine = $db->prepare('UPDATE DATPHONG_PHONG SET Gia_Moi_Dem = :g, Thanh_Tien = :tt WHERE Ma_Dat_Phong_Phong = :pid');
        $stDelSnap    = $db->prepare('DELETE FROM DATPHONG_GIA_PHONG WHERE Ma_Dat_Phong_Phong = :pid');
        $insSnap      = $db->prepare("
            INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem)
            VALUES (:pid, :ngay, :gia)
        ");
        foreach ($linePlans as $lp) {
            $dppId = (int)$lp['dpp_id'];
            if ($dppId <= 0) {
                continue;
            }
            $stUpdDppLine->execute([':g' => $lp['avg_nightly_price'], ':tt' => $lp['line_total'], ':pid' => $dppId]);
            $stDelSnap->execute([':pid' => $dppId]);
            foreach ($lp['nightly_breakdown'] as $nightRow) {
                $insSnap->execute([
                    ':pid'  => $dppId,
                    ':ngay' => $nightRow['ngay'],
                    ':gia'  => (float)$nightRow['gia_thuc_te'],
                ]);
            }
        }

        // Lưu ý: KHÔNG tự sửa hay xóa lịch sử THANHTOAN gốc; ghi nhận chênh lệch và số đã trả ròng vào LICH_SU_HO_TRO_DON.
        $db->prepare("
            INSERT INTO LICH_SU_HO_TRO_DON (
                Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
            ) VALUES (
                :dp_id, :uid, :role, 'change_date',
                :ci_old, :co_old, :ci_new, :co_new,
                :t_old, :t_new, :diff, :paid, :ly_do, NOW()
            )
        ")->execute([
            ':dp_id'  => $bookingId,
            ':uid'    => $actorId,
            ':role'   => $actorRole,
            ':ci_old' => $oldCheckin,
            ':co_old' => $oldCheckout,
            ':ci_new' => $newCheckin,
            ':co_new' => $newCheckout,
            ':t_old'  => $oldTongTien,
            ':t_new'  => $newTongTien,
            ':diff'   => $priceDiff,
            ':paid'   => $netPaid,
            ':ly_do'  => $lyDo . $couponAdjNote,
        ]);

        // [BC174 WR-POST-006] Đóng mọi yêu cầu đổi ngày đang cho_duyet nếu đơn vừa được đổi ngày trực tiếp (Mode A / support override)
        try {
            $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai     = 'tu_choi',
                    Ma_Nguoi_Xu_Ly = :uid,
                    Vai_Tro_Xu_Ly  = :role,
                    Ly_Do_Xu_Ly    = 'Tự động đóng vì đơn đặt phòng đã được đổi ngày trực tiếp',
                    Ngay_Xu_Ly     = NOW(),
                    Ngay_Cap_Nhat  = NOW()
                WHERE Ma_Dat_Phong = :bid
                  AND Trang_Thai   = 'cho_duyet'
            ")->execute([':uid' => $actorId, ':role' => $actorRole, ':bid' => $bookingId]);
        } catch (Throwable $ycdnCloseDirectErr) {
        }

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        } elseif ($useSavepoint) {
            $db->exec('RELEASE SAVEPOINT bo_date_change_sp');
            $useSavepoint = false;
        }

        // [BC83.3 + BC173 WR-BOOK-016 / WR-POST-006] Đồng bộ snapshot hoa hồng nền tảng HOA_HONG_DON và gửi thông báo đổi ngày
        require_once __DIR__ . '/commission-functions.php';
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        if (!$db->inTransaction()) {
            try {
                if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                    require_once __DIR__ . '/mail-functions.php';
                }
                $reschedDedup = 'resched_' . $bookingId . '_' . str_replace('-', '', $newCheckin) . '_' . str_replace('-', '', $newCheckout);
                if (function_exists('sendBookingConfirmationEmail')) {
                    sendBookingConfirmationEmail($db, $bookingId, 'booking_rescheduled', $reschedDedup);
                }
                if (function_exists('sendPartnerBookingNotificationEmail')) {
                    sendPartnerBookingNotificationEmail($db, $bookingId, 'booking_rescheduled', $reschedDedup);
                }
            } catch (Throwable $mailErr) {
                // Không làm gián đoạn luồng đổi ngày nếu SMTP lỗi
            }
        }

        $diffMsg = '';
        if ($traDu > 0.01) {
            $diffMsg = ' Giảm tổng tiền còn ' . number_format($newTongTien, 0, ',', '.') . ' ₫; đã trả ròng '
                . number_format($netPaid, 0, ',', '.') . ' ₫ → trả dư ' . number_format($traDu, 0, ',', '.') . ' ₫'
                . ($hasOpenRefund
                    ? " (đã có yêu cầu hoàn tiền #{$autoRefundId} đang chờ xử lý)."
                    : " (đã tạo yêu cầu hoàn tiền #{$autoRefundId} chờ xét duyệt).");
        } elseif ($priceDiff > 0) {
            $diffMsg = ' Phát sinh tăng thêm ' . number_format($priceDiff, 0, ',', '.') . ' ₫; còn phải thanh toán '
                . number_format($conThieu, 0, ',', '.') . ' ₫ (thanh toán bổ sung qua VNPay).';
        } elseif ($priceDiff < 0) {
            $diffMsg = ' Giảm ' . number_format(abs($priceDiff), 0, ',', '.') . ' ₫; còn phải thanh toán '
                . number_format($conThieu, 0, ',', '.') . ' ₫.';
        }
        if ($hasSuiteLateCheckout && is_array($lateCheckoutEval) && empty($lateCheckoutEval['available'])) {
            $diffMsg .= ' Lưu ý quyền lợi Trả phòng muộn 15:00 đi kèm hạng Suite tạm không khả dụng vào ngày trả phòng mới do hết suất phòng dự phòng quay vòng.';
        }

        $fmtVnDate = static function (string $d): string {
            $ts = strtotime($d);
            return $ts !== false ? date('d/m/Y', $ts) : $d;
        };

        return [
            'success'                    => true,
            'http_status'                => 200,
            'old_total'                  => $oldTongTien,
            'new_total'                  => $newTongTien,
            'tong_moi'                   => $newTongTien,
            'new_tax_fee'                => $thuePhiMoi,
            'tax_fee_pct'                => $taxFeePct,
            'new_discount'               => $soTienGiam,
            'new_promo_discount'         => $soTienGiamMaMoi,
            'new_loyalty_discount'       => $soTienGiamDiemMoi,
            'price_diff'                 => $priceDiff,
            'chenh_lech'                 => $priceDiff,
            'confirmed_paid'             => $confirmedPaid,
            'completed_refunded'         => $completedRefunded,
            'net_paid'                   => $netPaid,
            'con_thieu'                  => $conThieu,
            'tra_du'                     => $traDu,
            'room_lines_updated'         => count($linePlans),
            'payment_status_after'       => $paymentStatusAfter,
            'auto_refund_id'             => $autoRefundId,
            'late_checkout_availability' => $lateCheckoutEval,
            'message'                    => 'Đã đổi ngày đơn ' . $dp['Ma_Don_Dat_Phong'] . ' từ ' . $fmtVnDate($oldCheckin) . '→' . $fmtVnDate($oldCheckout) . ' sang ' . $fmtVnDate($newCheckin) . '→' . $fmtVnDate($newCheckout) . ".{$diffMsg}{$couponAdjNote}",
        ];
    } catch (Throwable $e) {
        $rollbackStep();
        return ['success' => false, 'http_status' => 500, 'reason' => 'failed', 'message' => 'Không thể đổi ngày đặt phòng.'];
    }
}

function searchBookingsForOperations(PDO $db, string $keyword = '', string $status = '', string $dataScope = 'operational'): array
{
    $where  = ['1=1'];
    $params = [];
    if (function_exists('boBuildBookingScopeWhere')) {
        $where[] = boBuildBookingScopeWhere('dp', 'k', $dataScope);
    }
    if ($keyword !== '') {
        $where[]        = '(dp.Ma_Don_Dat_Phong LIKE :kw1 OR dp.Ten_Nguoi_Lien_He LIKE :kw2 OR dp.So_Dien_Thoai_Lien_He LIKE :kw3)';
        $params[':kw1'] = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
        $params[':kw3'] = '%' . $keyword . '%';
    }
    if (in_array($status, ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'da_huy'], true)) {
        $where[]       = 'dp.Trang_Thai_Dat_Phong = :st';
        $params[':st'] = $status;
    }
    $stmt = $db->prepare("
        SELECT dp.*, k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               k.Trang_Thai AS Hotel_Trang_Thai, k.Nguon_Du_Lieu AS Hotel_Nguon_Du_Lieu,
               (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
               (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Ten_Loai_Phong,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS So_Luong_Phong,
               (SELECT COUNT(*)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Types_Count
        FROM   DATPHONG dp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY dp.Ma_Dat_Phong DESC
        LIMIT  50
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['_confirmed_paid'] = getConfirmedPaidAmount($db, (int)$r['Ma_Dat_Phong']);
        if (function_exists('boClassifyDataRecordSource')) {
            $r['_data_source'] = boClassifyDataRecordSource($r);
        }
    }
    unset($r);
    return $rows;
}

function getBookingSupportHistory(PDO $db, int $limit = 25): array
{
    $limit = max(1, min(100, $limit));
    $stmt = $db->query("
        SELECT ls.*, dp.Ma_Don_Dat_Phong, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM   LICH_SU_HO_TRO_DON ls
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ls.Ma_Dat_Phong
        JOIN   NGUOIDUNG u ON u.Ma_Nguoi_Dung = ls.Ma_Nguoi_Thuc_Hien
        ORDER  BY ls.Ma_Ho_Tro DESC
        LIMIT  {$limit}
    ");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * [BC83.5] Thời gian giữ chỗ mặc định (phút) cho đơn mới ở trạng thái cho_xac_nhan.
 */
function getDefaultBookingHoldMinutes(): int
{
    $envMin = (int)(getenv('BOOKINGONE_HOLD_MINUTES') ?: ($_ENV['BOOKINGONE_HOLD_MINUTES'] ?? 30));
    return max(5, min(1440, $envMin));
}

/**
 * [BC83.6] Lấy thời hạn giữ chỗ (phút) theo cấu hình đối tác của khách sạn (fallback về mặc định).
 */
function getBookingHoldMinutesForHotel(PDO $db, int $hotelId): int
{
    $default = getDefaultBookingHoldMinutes();
    if ($hotelId <= 0) {
        return $default;
    }
    try {
        $st = $db->prepare("
            SELECT dt.Thoi_Han_Giu_Cho_Phut
            FROM   KHACHSAN ks
            JOIN   DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
            WHERE  ks.Ma_Khach_San = ?
            LIMIT  1
        ");
        $st->execute([$hotelId]);
        $val = $st->fetchColumn();
        if ($val !== false && $val !== null && (int)$val > 0) {
            return max(5, min(1440, (int)$val));
        }
    } catch (Throwable $e) {
        // Fallback an toàn về mặc định hệ thống nếu chưa migrate hoặc lỗi đọc
    }
    return $default;
}

/**
 * [BC83.5] Ghi nhận Audit Log vòng đời giữ chỗ tồn phòng vào bảng LICH_SU_GIU_PHONG.
 */
function logRoomHoldAudit(
    PDO $db,
    int $bookingId,
    int $hotelId,
    int $roomTypeId,
    int $rooms,
    string $action,
    ?string $holdExpiresAt,
    ?string $prevStatus,
    string $newStatus,
    ?int $actorId = null,
    string $actorRole = 'system',
    string $note = ''
): void {
    try {
        $st = $db->prepare("
            INSERT INTO LICH_SU_GIU_PHONG (
                Ma_Dat_Phong, Ma_Khach_San, Ma_Loai_Phong, So_Luong_Phong,
                Hanh_Dong, Thoi_Han_Giu_Cho, Trang_Thai_Truoc, Trang_Thai_Sau,
                Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :dpid, :hid, :rid, :rooms,
                :act, :exp, :st_pre, :st_post,
                :uid, :role, :note
            )
        ");
        $st->execute([
            ':dpid'    => $bookingId,
            ':hid'     => $hotelId,
            ':rid'     => $roomTypeId,
            ':rooms'   => max(1, $rooms),
            ':act'     => $action,
            ':exp'     => $holdExpiresAt,
            ':st_pre'  => $prevStatus,
            ':st_post' => $newStatus,
            ':uid'     => $actorId,
            ':role'    => $actorRole !== '' ? $actorRole : 'system',
            ':note'    => $note !== '' ? mb_substr($note, 0, 255, 'UTF-8') : null,
        ]);
    } catch (Throwable $e) {
        error_log('[hold-audit] ' . $e->getMessage());
    }
}

/**
 * [BC159 / BL-04] Kiểm tra trùng lặp audit log `hold_release_blocked` để tránh ghi spam lặp lại
 * khi cùng một đơn đã thanh toán/đã xác nhận bị gọi kiểm tra giải phóng nhiều lần ở cùng trạng thái.
 */
function hasIdenticalBlockedHoldAudit(PDO $db, int $bookingId, string $statusAfter, string $note): bool
{
    try {
        $trimmedNote = mb_substr($note, 0, 255, 'UTF-8');
        $st = $db->prepare("
            SELECT 1
            FROM   LICH_SU_GIU_PHONG
            WHERE  Ma_Dat_Phong = :dpid
              AND  Hanh_Dong = 'hold_release_blocked'
              AND  Trang_Thai_Sau = :st_post
              AND  Ghi_Chu = :note
            LIMIT  1
        ");
        $st->execute([
            ':dpid'    => $bookingId,
            ':st_post' => $statusAfter,
            ':note'    => $trimmedNote,
        ]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * [BC162] Chuyển các mốc ngày/giờ ISO nhúng trong chuỗi mô tả lịch sử (YYYY-MM-DD HH:MM:SS hoặc YYYY-MM-DD)
 * sang định dạng tiếng Việt dd/mm/yyyy HH:MM hoặc dd/mm/yyyy để hiển thị đồng bộ trên giao diện.
 */
function formatEmbeddedIsoDatesToVn(string $text): string
{
    if ($text === '') {
        return '';
    }
    $text = (string)preg_replace_callback(
        '/\b(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::\d{2})?\b/',
        static fn(array $m): string => $m[3] . '/' . $m[2] . '/' . $m[1] . ' ' . $m[4] . ':' . $m[5],
        $text
    );
    $text = (string)preg_replace_callback(
        '/\b(\d{4})-(\d{2})-(\d{2})\b/',
        static fn(array $m): string => $m[3] . '/' . $m[2] . '/' . $m[1],
        $text
    );
    return $text;
}

/**
 * [BC162] Danh sách mã đơn đặt phòng được bảo vệ khỏi thao tác quét/giải phóng giữ chỗ tự động.
 * Luôn bảo vệ tối thiểu nhóm đơn kiểm chứng/lịch sử trọng yếu (#2, #3, #4, #427, #429, #465) trừ khi
 * Quản trị viên có thẩm quyền xác nhận ghi đè tường minh kèm lý do lưu vết.
 *
 * @return int[]
 */
function getProtectedBookingHoldIds(array $extraProtectedIds = []): array
{
    $base = [2, 3, 4, 427, 429, 465];
    $envRaw = trim((string)(getenv('BOOKINGONE_PROTECTED_BOOKING_IDS') ?: ($_ENV['BOOKINGONE_PROTECTED_BOOKING_IDS'] ?? '')));
    if ($envRaw !== '') {
        foreach (explode(',', $envRaw) as $tok) {
            $id = (int)trim($tok);
            if ($id > 0) {
                $base[] = $id;
            }
        }
    }
    foreach ($extraProtectedIds as $raw) {
        $id = (int)$raw;
        if ($id > 0) {
            $base[] = $id;
        }
    }
    $unique = array_values(array_unique($base));
    sort($unique);
    return $unique;
}

/**
 * [BC162] Kiểm tra đơn đặt phòng có nằm trong danh sách bảo vệ khỏi tự động giải phóng giữ chỗ hay không.
 */
function isProtectedBookingHoldId(int $bookingId, array $extraProtectedIds = []): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    return in_array($bookingId, getProtectedBookingHoldIds($extraProtectedIds), true);
}

/**
 * [BC162] Ghi nhật ký kiểm toán có cấu trúc (JSONL) kèm rollback payload cho các lượt xem trước / giải phóng giữ chỗ có kiểm soát.
 */
function logControlledHoldReleaseAudit(array $event, bool $enabled = true): void
{
    if (!$enabled) {
        return;
    }
    try {
        $logDir = dirname(__DIR__, 2) . '/runtime_logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $payload = array_merge([
            'timestamp' => date('c'),
            'db_name'   => defined('DB_NAME') ? DB_NAME : null,
        ], $event);
        @file_put_contents(
            $logDir . '/expired_hold_release_audit.jsonl',
            json_encode($payload, JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    } catch (Throwable $e) {
        // Không làm gián đoạn nghiệp vụ nếu không ghi được file log cục bộ
    }
}

/**
 * [BC83.5 + BC162] Xử lý giải phóng giữ chỗ cho một đơn đặt phòng cụ thể khi đã quá thời hạn Thoi_Han_Giu_Cho.
 * Quy tắc an toàn bắt buộc:
 * - Khóa dòng DATPHONG bằng SELECT ... FOR UPDATE (chống race condition với xác nhận của đối tác, thanh toán IPN hoặc khách tự hủy).
 * - TUYỆT ĐỐI KHÔNG giải phóng nếu:
 *   + Đơn đã được đối tác xác nhận hợp lệ (Trang_Thai_Dat_Phong != 'cho_xac_nhan' hoặc có Ma_Xac_Nhan_Khach_San != '').
 *   + Đơn đã có thanh toán thành công/đặt cọc hoặc tiền thực thu > 0 (KHÔNG BAO GIỜ ghi đè kể cả Admin).
 *   + Đơn chưa có Thoi_Han_Giu_Cho (đơn lịch sử không đặt hạn giữ chỗ tự động).
 *   + Thời hạn Thoi_Han_Giu_Cho vẫn còn ở tương lai (> reference_now).
 *   + Đơn đã được giải phóng giữ chỗ trước đó (Da_Giai_Phong_Giu_Cho = 1).
 *   + Đơn nằm trong danh sách bảo vệ (#2, #3, #4, #427, #429, #465) mà không có ghi đè tường minh từ Admin kèm lý do >= 8 ký tự.
 */
function releaseSingleExpiredBookingHold(PDO $db, int $bookingId, ?int $actorId = null, string $actorRole = 'system', array $options = []): array
{
    if ($bookingId <= 0) {
        return ['released' => false, 'reason' => 'invalid_booking_id', 'message' => 'Mã đơn không hợp lệ.'];
    }

    $extraProtectedIds = is_array($options['extra_protected_ids'] ?? null) ? $options['extra_protected_ids'] : [];
    $overrideReason    = trim((string)($options['override_reason'] ?? ''));
    $allowOverrideReq  = !empty($options['allow_protected_override']);
    $canOverrideRole   = in_array($actorRole, ['admin', 'super_admin', 'cli_admin'], true);
    if ($allowOverrideReq && !$canOverrideRole) {
        return [
            'released'    => false,
            'http_status' => 403,
            'reason'      => 'forbidden_override',
            'protected'   => true,
            'booking_id'  => $bookingId,
            'message'     => 'Chỉ Quản trị viên Tổng mới có quyền ghi đè khóa bảo vệ đơn đặt phòng.',
        ];
    }
    $hasValidOverride  = ($allowOverrideReq && $canOverrideRole && mb_strlen($overrideReason, 'UTF-8') >= 8);
    $captureRollback   = !empty($options['capture_rollback']);
    $recordBlockAudit  = array_key_exists('record_block_audit', $options) ? (bool)$options['record_block_audit'] : true;
    $refNowRaw         = trim((string)($options['reference_now'] ?? ''));
    $refNowTs          = ($refNowRaw !== '' && strtotime($refNowRaw) !== false) ? strtotime($refNowRaw) : time();

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // [BC173 WR-BOOK-002] Pre-read toàn bộ hạng phòng để khóa PHONG_TON theo thứ tự chuẩn Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE
        $stPreRelDp = $db->prepare('SELECT Ngay_Nhan_Phong, Ngay_Tra_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stPreRelDp->execute([':id' => $bookingId]);
        $preRelDp = $stPreRelDp->fetch(PDO::FETCH_ASSOC);
        if ($preRelDp && !empty($preRelDp['Ngay_Nhan_Phong']) && !empty($preRelDp['Ngay_Tra_Phong'])) {
            $stPreRelRids = $db->prepare('SELECT DISTINCT Ma_Loai_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC');
            $stPreRelRids->execute([':id' => $bookingId]);
            $preRelRids = array_map('intval', $stPreRelRids->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($preRelRids)) {
                boOpsLockPhongTonSorted($db, $preRelRids, (string)$preRelDp['Ngay_Nhan_Phong'], (string)$preRelDp['Ngay_Tra_Phong']);
            }
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);

        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['released' => false, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $allRoomRowsForHold = boOpsGetBookingRoomLines($db, $bookingId, true);
        $firstRoomRowHold   = $allRoomRowsForHold[0] ?? [];
        $curStatus     = (string)$dp['Trang_Thai_Dat_Phong'];
        $hotelConfCode = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
        $alreadyRel    = (int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1;
        $holdExp       = $dp['Thoi_Han_Giu_Cho'] ?? null;
        $roomId        = (int)($firstRoomRowHold['Ma_Loai_Phong'] ?? 0);
        $roomsCount    = max(1, (int)($firstRoomRowHold['So_Luong_Phong'] ?? 1));

        if ($alreadyRel || $curStatus === 'da_huy') {
            if ($startedTx) $db->rollBack();
            return ['released' => false, 'reason' => 'already_released_or_cancelled', 'booking_id' => $bookingId, 'booking_code' => $dp['Ma_Don_Dat_Phong'], 'message' => 'Đơn đã được hủy hoặc giải phóng giữ chỗ trước đó.'];
        }

        // Chặn tuyệt đối nếu đơn đã được đối tác xác nhận hợp lệ (chống ghi spam log lặp — BC159 BL-04)
        if ($curStatus !== 'cho_xac_nhan' || $hotelConfCode !== '') {
            $blockNote    = 'Chặn giải phóng: Đơn đã được đối tác xác nhận (' . ($hotelConfCode !== '' ? $hotelConfCode : $curStatus) . ').';
            $auditDeduped = true;
            if ($recordBlockAudit) {
                $auditDeduped = hasIdenticalBlockedHoldAudit($db, $bookingId, $curStatus, $blockNote);
                if (!$auditDeduped) {
                    logRoomHoldAudit(
                        $db,
                        $bookingId,
                        (int)$dp['Ma_Khach_San'],
                        $roomId,
                        $roomsCount,
                        'hold_release_blocked',
                        $holdExp,
                        $curStatus,
                        $curStatus,
                        $actorId,
                        $actorRole,
                        $blockNote
                    );
                    if ($startedTx) $db->commit();
                } else {
                    if ($startedTx) $db->rollBack();
                }
            } else {
                if ($startedTx) $db->rollBack();
            }
            return [
                'released'      => false,
                'reason'        => 'already_confirmed_by_partner',
                'booking_id'    => $bookingId,
                'booking_code'  => $dp['Ma_Don_Dat_Phong'],
                'audit_deduped' => $auditDeduped,
                'message'       => 'Không thể giải phóng: Đơn đặt phòng đã được đối tác xác nhận hợp lệ.',
            ];
        }

        // Chặn tuyệt đối nếu đơn đã có khoản thanh toán xác nhận hoặc trạng thái đặt cọc/đã thanh toán (KHÔNG BAO GIỜ ghi đè!)
        $confirmedPaid = getConfirmedPaidAmount($db, $bookingId);
        if ($confirmedPaid > 0.01 || in_array((string)($dp['Trang_Thai_Thanh_Toan'] ?? ''), ['dat_coc', 'da_thanh_toan'], true)) {
            $blockNote    = 'Chặn giải phóng: Đơn đã phát sinh thanh toán xác nhận (' . number_format($confirmedPaid, 0, ',', '.') . ' ₫).';
            $auditDeduped = true;
            if ($recordBlockAudit) {
                $auditDeduped = hasIdenticalBlockedHoldAudit($db, $bookingId, $curStatus, $blockNote);
                if (!$auditDeduped) {
                    logRoomHoldAudit(
                        $db,
                        $bookingId,
                        (int)$dp['Ma_Khach_San'],
                        $roomId,
                        $roomsCount,
                        'hold_release_blocked',
                        $holdExp,
                        $curStatus,
                        $curStatus,
                        $actorId,
                        $actorRole,
                        $blockNote
                    );
                    if ($startedTx) $db->commit();
                } else {
                    if ($startedTx) $db->rollBack();
                }
            } else {
                if ($startedTx) $db->rollBack();
            }
            return [
                'released'      => false,
                'reason'        => 'already_paid',
                'booking_id'    => $bookingId,
                'booking_code'  => $dp['Ma_Don_Dat_Phong'],
                'confirmed_paid'=> $confirmedPaid,
                'audit_deduped' => $auditDeduped,
                'message'       => 'Không thể giải phóng tự động: Đơn đã phát sinh khoản thanh toán được xác nhận.',
            ];
        }

        if (empty($holdExp)) {
            if ($startedTx) $db->rollBack();
            return ['released' => false, 'reason' => 'no_hold_deadline', 'booking_id' => $bookingId, 'booking_code' => $dp['Ma_Don_Dat_Phong'], 'message' => 'Đơn lịch sử không cấu hình thời hạn giữ chỗ tự động.'];
        }

        if (strtotime((string)$holdExp) > $refNowTs) {
            if ($startedTx) $db->rollBack();
            $holdExpFmt = date('d/m/Y H:i', strtotime((string)$holdExp));
            return ['released' => false, 'reason' => 'not_expired_yet', 'booking_id' => $bookingId, 'booking_code' => $dp['Ma_Don_Dat_Phong'], 'message' => 'Đơn vẫn còn trong thời hạn giữ chỗ (' . $holdExpFmt . ').'];
        }

        // [BC162] Chốt bảo vệ tường minh các đơn trọng yếu (#2, #3, #4, #427, #429, #465) khỏi giải phóng tự động
        $isProtected = isProtectedBookingHoldId($bookingId, $extraProtectedIds);
        if ($isProtected && !$hasValidOverride) {
            if ($startedTx) $db->rollBack();
            return [
                'released'     => false,
                'reason'       => 'protected_booking_locked',
                'protected'    => true,
                'booking_id'   => $bookingId,
                'booking_code' => $dp['Ma_Don_Dat_Phong'],
                'message'      => 'Đơn #' . $bookingId . ' (' . $dp['Ma_Don_Dat_Phong'] . ') thuộc danh sách đơn bảo vệ — không tự động giải phóng; cần Quản trị viên xác nhận ghi đè kèm lý do tối thiểu 8 ký tự.',
            ];
        }

        // Lấy toàn bộ dòng phòng (đã khóa theo Ma_Loai_Phong ASC) + chụp snapshot BEFORE cho rollback payload (nếu bật)
        $allRoomRows = $allRoomRowsForHold;

        $rollbackBefore = null;
        if ($captureRollback) {
            $ptBefore = [];
            $targetRoomsForSnap = !empty($allRoomRows) ? $allRoomRows : ($roomId > 0 ? [['Ma_Loai_Phong' => $roomId, 'So_Luong_Phong' => $roomsCount]] : []);
            if (!empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
                $stPtSnap = $db->prepare("
                    SELECT Ma_Phong_Ton, Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Giu_Cho, So_Phong_Da_Xac_Nhan, So_Phong_Con_Trong
                    FROM   PHONG_TON
                    WHERE  Ma_Loai_Phong = :rid
                      AND  Ngay_Luu_Tru >= :ci
                      AND  Ngay_Luu_Tru <  :co
                    ORDER  BY Ngay_Luu_Tru ASC
                ");
                foreach ($targetRoomsForSnap as $sr) {
                    $srid = (int)($sr['Ma_Loai_Phong'] ?? 0);
                    if ($srid <= 0) {
                        continue;
                    }
                    $stPtSnap->execute([':rid' => $srid, ':ci' => $dp['Ngay_Nhan_Phong'], ':co' => $dp['Ngay_Tra_Phong']]);
                    foreach ($stPtSnap->fetchAll(PDO::FETCH_ASSOC) as $ptRow) {
                        $ptBefore[] = $ptRow;
                    }
                }
            }
            $stTxSnap = $db->prepare("SELECT Ma_Thanh_Toan, Trang_Thai, Noi_Dung FROM THANHTOAN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'cho_thanh_toan' ORDER BY Ma_Thanh_Toan ASC");
            $stTxSnap->execute([':id' => $bookingId]);
            $txBefore = $stTxSnap->fetchAll(PDO::FETCH_ASSOC);

            $couponBefore = null;
            if (!empty($dp['Ma_Giam_Gia'])) {
                $stCpSnap = $db->prepare('SELECT Ma_Giam_Gia, So_Lan_Da_Dung FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :cid LIMIT 1');
                $stCpSnap->execute([':cid' => (int)$dp['Ma_Giam_Gia']]);
                $couponBefore = $stCpSnap->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            $rollbackBefore = [
                'booking_id'      => $bookingId,
                'booking_code'    => (string)$dp['Ma_Don_Dat_Phong'],
                'datphong_before' => [
                    'Trang_Thai_Dat_Phong'  => $dp['Trang_Thai_Dat_Phong'],
                    'Da_Giai_Phong_Giu_Cho' => (int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0),
                    'Thoi_Gian_Giai_Phong'  => $dp['Thoi_Gian_Giai_Phong'] ?? null,
                    'Ly_Do_Giai_Phong'      => $dp['Ly_Do_Giai_Phong'] ?? null,
                    'Ngay_Cap_Nhat'         => $dp['Ngay_Cap_Nhat'] ?? null,
                ],
                'phong_ton_before'  => $ptBefore,
                'pending_tx_before' => $txBefore,
                'coupon_before'     => $couponBefore,
            ];
        }

        // Giải phóng tồn kho đang giữ chỗ cho tất cả dòng phòng của đơn (So_Phong_Giu_Cho -> So_Phong_Con_Trong, không âm tồn kho)
        $totalReleasedRooms = 0;
        if (!empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
            if (!empty($allRoomRows)) {
                foreach ($allRoomRows as $rRow) {
                    $rId  = (int)($rRow['Ma_Loai_Phong'] ?? 0);
                    $rQty = max(1, (int)($rRow['So_Luong_Phong'] ?? 1));
                    if ($rId > 0) {
                        increaseInventory($db, $rId, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $rQty, false);
                        $totalReleasedRooms += $rQty;
                    }
                }
            } elseif ($roomId > 0) {
                increaseInventory($db, $roomId, (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], $roomsCount, false);
                $totalReleasedRooms = $roomsCount;
            }
        }

        if (!empty($dp['Ma_Giam_Gia'])) {
            restoreCouponUsageOnCancel($db, (int)$dp['Ma_Giam_Gia']);
        }

        // [BC173 WR-BOOK-015] Tự động hoàn điểm thưởng đã quy đổi khi đơn hết hạn giữ chỗ
        if (!function_exists('boRefundLoyaltyPointsOnCancel') && is_file(__DIR__ . '/loyalty-functions.php')) {
            require_once __DIR__ . '/loyalty-functions.php';
        }
        if (function_exists('boRefundLoyaltyPointsOnCancel')) {
            try {
                boRefundLoyaltyPointsOnCancel($db, $bookingId, $actorId, 'Hết hạn giữ chỗ tự động hủy');
            } catch (Throwable $loyErr) {
                error_log('[release-expired-hold][loyalty-refund] ' . $loyErr->getMessage());
            }
        }

        // Vô hiệu hóa các giao dịch cho_thanh_toan đang treo của đơn quá hạn (bảo toàn 100% thanh_cong / hoan_tien)
        $stCloseTx = $db->prepare("
            UPDATE THANHTOAN
            SET Trang_Thai = 'that_bai',
                Noi_Dung   = CONCAT(COALESCE(Noi_Dung, ''), ' | Het han giu cho phong (Auto-expired)')
            WHERE Ma_Dat_Phong = :id
              AND Trang_Thai = 'cho_thanh_toan'
        ");
        $stCloseTx->execute([':id' => $bookingId]);
        $closedPendingTxCount = $stCloseTx->rowCount();

        // [BC174 WR-POST-006 / INV-07] Đóng mọi yêu cầu đổi ngày đang chờ duyệt khi đơn hết hạn giữ chỗ
        try {
            $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai    = 'tu_choi',
                    Vai_Tro_Xu_Ly = :role,
                    Ly_Do_Xu_Ly   = 'Tự động đóng do đơn đặt phòng quá hạn giữ chỗ và đã bị hủy',
                    Ngay_Xu_Ly    = NOW(),
                    Ngay_Cap_Nhat = NOW()
                WHERE Ma_Dat_Phong = :id
                  AND Trang_Thai   = 'cho_duyet'
            ")->execute([':role' => $actorRole ?: 'system', ':id' => $bookingId]);
        } catch (Throwable $ycdnExpHoldErr) {
        }

        $holdExpVn  = (strtotime((string)$holdExp) !== false) ? date('d/m/Y H:i', strtotime((string)$holdExp)) : (string)$holdExp;
        $reasonText = 'Tự động hủy & giải phóng tồn phòng do quá thời hạn giữ chỗ (' . $holdExpVn . ') chưa xác nhận/thanh toán';
        if ($isProtected && $hasValidOverride) {
            $reasonText = mb_substr('[ADMIN_OVERRIDE] ' . $overrideReason . ' | ' . $reasonText, 0, 250, 'UTF-8');
        }
        $db->prepare("
            UPDATE DATPHONG
            SET Trang_Thai_Dat_Phong  = 'da_huy',
                Da_Giai_Phong_Giu_Cho = 1,
                Thoi_Gian_Giai_Phong  = NOW(),
                Ly_Do_Giai_Phong      = :ly_do,
                Ngay_Cap_Nhat         = NOW()
            WHERE Ma_Dat_Phong = :id
        ")->execute([
            ':ly_do' => $reasonText,
            ':id'    => $bookingId,
        ]);

        $db->prepare("
            INSERT INTO HUY_DATPHONG (Ma_Dat_Phong, Ma_Nguoi_Huy, Ly_Do_Huy, So_Tien_Hoan, Ngay_Huy)
            VALUES (:bid, :uid, :ly_do, 0.00, NOW())
        ")->execute([
            ':bid'   => $bookingId,
            ':uid'   => $actorId ?: ((int)($dp['Ma_Nguoi_Dung'] ?? 1) ?: 1),
            ':ly_do' => $reasonText,
        ]);
        $insertedHuyId = (int)$db->lastInsertId();

        if (!empty($allRoomRows)) {
            foreach ($allRoomRows as $rAudit) {
                logRoomHoldAudit(
                    $db,
                    $bookingId,
                    (int)$dp['Ma_Khach_San'],
                    (int)($rAudit['Ma_Loai_Phong'] ?? 0),
                    max(1, (int)($rAudit['So_Luong_Phong'] ?? 1)),
                    'hold_expired_released',
                    (string)$holdExp,
                    $curStatus,
                    'da_huy',
                    $actorId,
                    $actorRole,
                    $reasonText
                );
            }
        } else {
            logRoomHoldAudit(
                $db,
                $bookingId,
                (int)$dp['Ma_Khach_San'],
                $roomId,
                $roomsCount,
                'hold_expired_released',
                (string)$holdExp,
                $curStatus,
                'da_huy',
                $actorId,
                $actorRole,
                $reasonText
            );
        }

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        }

        require_once __DIR__ . '/commission-functions.php';
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        $result = [
            'released'                => true,
            'reason'                  => $isProtected && $hasValidOverride ? 'expired_hold_released_admin_override' : 'expired_hold_released',
            'booking_id'              => $bookingId,
            'booking_code'            => $dp['Ma_Don_Dat_Phong'],
            'released_rooms'          => $totalReleasedRooms,
            'closed_pending_tx_count' => $closedPendingTxCount,
            'protected_overridden'    => ($isProtected && $hasValidOverride),
            'inserted_huy_id'         => $insertedHuyId,
            'message'                 => 'Đã giải phóng ' . $totalReleasedRooms . ' phòng giữ chỗ quá hạn cho đơn ' . $dp['Ma_Don_Dat_Phong'] . ($closedPendingTxCount > 0 ? (' và đóng ' . $closedPendingTxCount . ' giao dịch chờ quá hạn.') : '.'),
        ];

        if ($captureRollback && is_array($rollbackBefore)) {
            $rollbackBefore['inserted_huy_id'] = $insertedHuyId;
            $rollbackBefore['closed_pending_tx_count'] = $closedPendingTxCount;
            $result['rollback_entry'] = $rollbackBefore;
        }

        return $result;
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[release-expired-hold] ' . $e->getMessage());
        return ['released' => false, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi giải phóng giữ chỗ quá hạn.'];
    }
}

/**
 * [BC162] Xem trước (CHỈ ĐỌC — 0 thay đổi CSDL) danh sách các đơn giữ chỗ quá hạn đủ điều kiện giải phóng,
 * tách bạch rõ: (1) Đơn đủ điều kiện giải phóng, (2) Đơn thuộc danh sách bảo vệ (#2/#3/#4/#427/#429/#465),
 * (3) Đơn đã đặt cọc / thanh toán (bảo vệ tuyệt đối), (4) Đơn đã có mã xác nhận khách sạn.
 */
function previewExpiredBookingHolds(PDO $db, array $options = []): array
{
    $maxLimit          = 50;
    $limit             = max(1, min($maxLimit, (int)($options['limit'] ?? $maxLimit)));
    $extraProtectedIds = is_array($options['extra_protected_ids'] ?? null) ? $options['extra_protected_ids'] : [];
    $protectedIds      = getProtectedBookingHoldIds($extraProtectedIds);
    $actorRole         = trim((string)($options['actor_role'] ?? 'system'));
    $overrideReason    = trim((string)($options['override_reason'] ?? ''));
    $allowOverrideReq  = !empty($options['allow_protected_override']);
    $validOverride     = ($allowOverrideReq && in_array($actorRole, ['admin', 'super_admin', 'cli_admin'], true) && mb_strlen($overrideReason, 'UTF-8') >= 8);

    $refNowRaw = trim((string)($options['reference_now'] ?? ''));
    $refNowTs  = ($refNowRaw !== '' && strtotime($refNowRaw) !== false) ? strtotime($refNowRaw) : time();
    $refNowSql = date('Y-m-d H:i:s', $refNowTs);

    $hotelIds = [];
    if (!empty($options['hotel_ids']) && is_array($options['hotel_ids'])) {
        $hotelIds = array_values(array_unique(array_filter(array_map('intval', $options['hotel_ids']), static fn(int $v): bool => $v > 0)));
    }
    $bookingIds = [];
    if (!empty($options['booking_ids']) && is_array($options['booking_ids'])) {
        $bookingIds = array_values(array_unique(array_filter(array_map('intval', $options['booking_ids']), static fn(int $v): bool => $v > 0)));
    }

    $where  = [
        "dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'",
        'COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) = 0',
        'dp.Thoi_Han_Giu_Cho IS NOT NULL',
        'dp.Thoi_Han_Giu_Cho <= :ref_now',
    ];
    $params = [':ref_now' => $refNowSql];

    if (!empty($hotelIds)) {
        $hPh = [];
        foreach ($hotelIds as $idx => $hid) {
            $k = ':hid_' . $idx;
            $hPh[] = $k;
            $params[$k] = $hid;
        }
        $where[] = 'dp.Ma_Khach_San IN (' . implode(',', $hPh) . ')';
    }
    if (!empty($bookingIds)) {
        $bPh = [];
        foreach ($bookingIds as $idx => $bid) {
            $k = ':bid_' . $idx;
            $bPh[] = $k;
            $params[$k] = $bid;
        }
        $where[] = 'dp.Ma_Dat_Phong IN (' . implode(',', $bPh) . ')';
    }

    $sql = "
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San,
               dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.So_Dem, dp.Tong_Tien,
               dp.Thoi_Han_Giu_Cho, COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) AS Da_Giai_Phong_Giu_Cho,
               COALESCE(dp.Ma_Xac_Nhan_Khach_San, '') AS Ma_Xac_Nhan_Khach_San,
               dp.Ten_Nguoi_Lien_He, dp.So_Dien_Thoai_Lien_He,
               k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0) FROM DATPHONG_PHONG dpp WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
               (SELECT GROUP_CONCAT(CONCAT(COALESCE(lp.Ten_Loai_Phong, CONCAT('LP#', dpp.Ma_Loai_Phong)), ' × ', dpp.So_Luong_Phong) SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
               (SELECT COALESCE(SUM(tt.So_Tien), 0) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'thanh_cong') AS Confirmed_Paid_Sum,
               (SELECT COUNT(*) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'cho_thanh_toan') AS Pending_Tx_Count,
               (SELECT GROUP_CONCAT(tt.Ma_Thanh_Toan ORDER BY tt.Ma_Thanh_Toan) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'cho_thanh_toan') AS Pending_Tx_Ids
        FROM   DATPHONG dp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY dp.Thoi_Han_Giu_Cho ASC, dp.Ma_Dat_Phong ASC
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $eligibleAll           = [];
    $protectedItems        = [];
    $paidBlockedItems      = [];
    $confirmedBlockedItems = [];

    $stPreviewRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Dat_Phong_Phong ASC');
    $stPreviewPt    = $db->prepare("
        SELECT Ma_Phong_Ton, Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
               COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               COALESCE(So_Phong_Giu_Cho, 0) AS So_Phong_Giu_Cho,
               COALESCE(So_Phong_Da_Xac_Nhan, 0) AS So_Phong_Da_Xac_Nhan,
               So_Phong_Con_Trong
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong = :rid
          AND  Ngay_Luu_Tru >= :ci
          AND  Ngay_Luu_Tru <  :co
        ORDER  BY Ngay_Luu_Tru ASC
    ");
    $stPreviewTx = $db->prepare("
        SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Cong_Thanh_Toan, So_Tien, Trang_Thai
        FROM   THANHTOAN
        WHERE  Ma_Dat_Phong = :id
          AND  Trang_Thai = 'cho_thanh_toan'
        ORDER  BY Ma_Thanh_Toan ASC
    ");

    foreach ($rows as $r) {
        $bid           = (int)$r['Ma_Dat_Phong'];
        $confirmedPaid = round(max(0.0, (float)($r['Confirmed_Paid_Sum'] ?? 0.0)), 2);
        $payStatus     = (string)($r['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan');
        $hasHotelConf  = trim((string)($r['Ma_Xac_Nhan_Khach_San'] ?? '')) !== '';
        $isPaid        = ($confirmedPaid > 0.01 || in_array($payStatus, ['dat_coc', 'da_thanh_toan'], true));
        $isProtected   = in_array($bid, $protectedIds, true);
        $roomsCnt      = max(1, (int)($r['Total_Rooms'] ?? 1));
        $nightsCnt     = max(1, (int)($r['So_Dem'] ?? 1));
        $pendTxCnt     = (int)($r['Pending_Tx_Count'] ?? 0);
        $pendTxIds     = trim((string)($r['Pending_Tx_Ids'] ?? '')) !== ''
            ? array_map('intval', explode(',', (string)$r['Pending_Tx_Ids']))
            : [];

        // [BC163] Read-only dry-run impact projection (PHONG_TON room-nights + pending TX closure)
        $stockReleasePreview = [];
        $roomNightsImpact    = 0;
        if (!empty($r['Ngay_Nhan_Phong']) && !empty($r['Ngay_Tra_Phong'])) {
            $stPreviewRooms->execute([':id' => $bid]);
            foreach ($stPreviewRooms->fetchAll(PDO::FETCH_ASSOC) as $prRow) {
                $prRid = (int)($prRow['Ma_Loai_Phong'] ?? 0);
                $prQty = max(1, (int)($prRow['So_Luong_Phong'] ?? 1));
                if ($prRid <= 0) {
                    continue;
                }
                $stPreviewPt->execute([
                    ':rid' => $prRid,
                    ':ci'  => (string)$r['Ngay_Nhan_Phong'],
                    ':co'  => (string)$r['Ngay_Tra_Phong'],
                ]);
                $ptMatched = $stPreviewPt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($ptMatched as $pt) {
                    $tong      = max(0, (int)$pt['Tong_So_Phong']);
                    $daDat     = max(0, (int)$pt['So_Phong_Da_Dat']);
                    $baoTri    = max(0, (int)$pt['So_Phong_Bao_Tri']);
                    $giuCho    = max(0, (int)$pt['So_Phong_Giu_Cho']);
                    $conTrong  = max(0, (int)$pt['So_Phong_Con_Trong']);
                    $daDatAfter    = max(0, $daDat - $prQty);
                    $giuChoAfter   = max(0, $giuCho - $prQty);
                    $conTrongAfter = max(0, $tong - $daDatAfter - $baoTri);
                    $roomNightsImpact += $prQty;
                    $stockReleasePreview[] = [
                        'ma_phong_ton'              => (int)$pt['Ma_Phong_Ton'],
                        'ma_loai_phong'             => $prRid,
                        'ngay_luu_tru'              => (string)$pt['Ngay_Luu_Tru'],
                        'rooms_qty'                 => $prQty,
                        'tong_so_phong'             => $tong,
                        'before_da_dat'             => $daDat,
                        'before_giu_cho'            => $giuCho,
                        'before_con_trong'          => $conTrong,
                        'projected_after_da_dat'    => $daDatAfter,
                        'projected_after_giu_cho'   => $giuChoAfter,
                        'projected_after_con_trong' => $conTrongAfter,
                    ];
                }
            }
        }
        if ($roomNightsImpact === 0) {
            $roomNightsImpact = $roomsCnt * $nightsCnt;
        }

        $pendingTxImpact = [];
        $stPreviewTx->execute([':id' => $bid]);
        foreach ($stPreviewTx->fetchAll(PDO::FETCH_ASSOC) as $ptx) {
            $pendingTxImpact[] = [
                'ma_thanh_toan'    => (int)$ptx['Ma_Thanh_Toan'],
                'ma_giao_dich'     => (string)($ptx['Ma_Giao_Dich'] ?? ''),
                'cong_thanh_toan'  => (string)($ptx['Cong_Thanh_Toan'] ?? ''),
                'so_tien'          => (float)($ptx['So_Tien'] ?? 0.0),
                'current_status'   => (string)$ptx['Trang_Thai'],
                'projected_status' => 'that_bai',
            ];
        }

        $item = [
            'booking_id'            => $bid,
            'booking_code'          => (string)$r['Ma_Don_Dat_Phong'],
            'hotel_id'              => (int)$r['Ma_Khach_San'],
            'hotel_name'            => (string)$r['Ten_Khach_San'],
            'is_public_hotel'       => ((int)$r['An_Danh_Muc_Chinh'] === 0),
            'guest_name'            => (string)($r['Ten_Nguoi_Lien_He'] ?? ''),
            'room_summary'          => (string)($r['Room_Summary'] ?? ''),
            'rooms_count'           => $roomsCnt,
            'checkin'               => (string)$r['Ngay_Nhan_Phong'],
            'checkout'              => (string)$r['Ngay_Tra_Phong'],
            'nights'                => (int)$r['So_Dem'],
            'room_nights_impact'    => $roomNightsImpact,
            'total_amount'          => (float)$r['Tong_Tien'],
            'confirmed_paid'        => $confirmedPaid,
            'payment_status'        => $payStatus,
            'hold_expires_at'       => (string)$r['Thoi_Han_Giu_Cho'],
            'pending_tx_count'      => $pendTxCnt,
            'pending_tx_ids'        => $pendTxIds,
            'stock_release_preview' => $stockReleasePreview,
            'pending_tx_impact'     => $pendingTxImpact,
            'is_protected'          => $isProtected,
            'decision'              => 'eligible',
            'reason'                => 'Đủ điều kiện giải phóng giữ chỗ quá hạn chưa thanh toán',
        ];

        if ($hasHotelConf) {
            $item['decision'] = 'blocked_confirmed';
            $item['reason']   = 'Đã có mã xác nhận khách sạn (' . $r['Ma_Xac_Nhan_Khach_San'] . ') — không giải phóng.';
            $confirmedBlockedItems[] = $item;
        } elseif ($isPaid) {
            $item['decision'] = 'blocked_paid_or_deposited';
            $item['reason']   = 'Đã phát sinh đặt cọc/thanh toán xác nhận (' . number_format($confirmedPaid, 0, ',', '.') . ' ₫) — bảo vệ tuyệt đối.';
            $paidBlockedItems[] = $item;
        } elseif ($isProtected && !$validOverride) {
            $item['decision'] = 'protected_locked';
            $item['reason']   = 'Đơn nằm trong danh sách bảo vệ (#' . $bid . ') — không quét tự động; chỉ Quản trị viên mới được ghi đè kèm lý do.';
            $protectedItems[] = $item;
        } else {
            if ($isProtected && $validOverride) {
                $item['reason'] = 'Đơn bảo vệ được Quản trị viên ghi đè tường minh: ' . $overrideReason;
            }
            $eligibleAll[] = $item;
        }
    }

    $eligibleItems            = array_slice($eligibleAll, 0, $limit);
    $eligibleRoomsTotal       = 0;
    $eligibleRoomNightsTotal  = 0;
    $eligiblePendingTxTot     = 0;
    foreach ($eligibleItems as $ei) {
        $eligibleRoomsTotal      += (int)$ei['rooms_count'];
        $eligibleRoomNightsTotal += (int)($ei['room_nights_impact'] ?? 0);
        $eligiblePendingTxTot    += (int)$ei['pending_tx_count'];
    }

    $lockFree = true;
    try {
        $stLock = $db->prepare("SELECT IS_FREE_LOCK(?)");
        $stLock->execute(['bookingone_release_holds_lock']);
        $lockFree = ((int)$stLock->fetchColumn() === 1);
    } catch (Throwable $e) {
        $lockFree = true;
    }

    $summaryParts = [];
    $summaryParts[] = 'Đủ điều kiện giải phóng: ' . count($eligibleItems) . ' đơn (' . $eligibleRoomsTotal . ' phòng)';
    if (!empty($protectedItems)) {
        $protIdLabels = array_map(static fn(array $x): string => '#' . $x['booking_id'], $protectedItems);
        $summaryParts[] = 'Đơn bảo vệ đang khóa an toàn: ' . count($protectedItems) . ' (' . implode(', ', $protIdLabels) . ')';
    }
    if (!empty($paidBlockedItems)) {
        $paidIdLabels = array_map(static fn(array $x): string => '#' . $x['booking_id'], $paidBlockedItems);
        $summaryParts[] = 'Đơn đã cọc/thanh toán bảo vệ tuyệt đối: ' . count($paidBlockedItems) . ' (' . implode(', ', $paidIdLabels) . ')';
    }

    return [
        'ok'                        => true,
        'dry_run'                   => true,
        'reference_now'             => $refNowSql,
        'limit'                     => $limit,
        'max_limit'                 => $maxLimit,
        'protected_booking_ids'     => $protectedIds,
        'allow_protected_override'  => $validOverride,
        'override_reason'           => $validOverride ? $overrideReason : '',
        'lock_available'            => $lockFree,
        'scanned_total'             => count($rows),
        'eligible_total_unbounded'  => count($eligibleAll),
        'eligible_count'             => count($eligibleItems),
        'eligible_rooms_total'       => $eligibleRoomsTotal,
        'eligible_room_nights_total' => $eligibleRoomNightsTotal,
        'eligible_pending_tx_total'  => $eligiblePendingTxTot,
        'protected_skipped_count'   => count($protectedItems),
        'paid_protected_count'      => count($paidBlockedItems),
        'confirmed_blocked_count'   => count($confirmedBlockedItems),
        'truncated_by_limit'        => (count($eligibleAll) > $limit),
        'eligible_items'            => $eligibleItems,
        'protected_items'           => $protectedItems,
        'paid_blocked_items'        => $paidBlockedItems,
        'confirmed_blocked_items'   => $confirmedBlockedItems,
        'summary_message'           => implode(' · ', $summaryParts) . '.',
    ];
}

/**
 * [BC162] Thực thi giải phóng giữ chỗ quá hạn có kiểm soát:
 * - Hỗ trợ chế độ dry-run (xem trước, 0 ghi CSDL).
 * - Bảo vệ tuyệt đối đơn đã đặt cọc/thanh toán và chốt khóa danh sách bảo vệ (#2, #3, #4, #427, #429, #465).
 * - Chống chạy đồng thời bằng MySQL GET_LOCK('bookingone_release_holds_lock', 0), giới hạn tối đa 50 đơn/lượt.
 * - Ghi nhật ký kiểm toán có cấu trúc kèm rollback_payload chi tiết cho mọi đơn đã giải phóng.
 */
function executeControlledExpiredHoldRelease(PDO $db, array $options = []): array
{
    $dryRun            = !empty($options['dry_run']);
    $maxLimit          = 50;
    $limit             = max(1, min($maxLimit, (int)($options['limit'] ?? $maxLimit)));
    $triggerSource     = mb_substr(trim((string)($options['trigger_source'] ?? ($dryRun ? 'dry_run_preview' : 'controlled_manual'))), 0, 50);
    $actorId           = isset($options['actor_id']) && (int)$options['actor_id'] > 0 ? (int)$options['actor_id'] : null;
    $actorRole         = trim((string)($options['actor_role'] ?? 'system'));
    $allowOverrideReq  = !empty($options['allow_protected_override']);
    $overrideReason    = trim((string)($options['override_reason'] ?? ''));
    $idempotencyKey    = trim((string)($options['idempotency_key'] ?? ''));
    $recordSweepHist   = array_key_exists('record_sweep_history', $options) ? (bool)$options['record_sweep_history'] : true;
    $writeFileLog      = array_key_exists('write_file_log', $options) ? (bool)$options['write_file_log'] : true;
    $runId             = 'HOLD-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);

    $allowedRoles = ['admin', 'super_admin', 'operator', 'hotel_admin', 'doi_tac', 'system', 'cli_admin'];
    if (!in_array($actorRole, $allowedRoles, true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'status'      => 'forbidden',
            'message'     => 'Bạn không có quyền thực hiện quét hoặc giải phóng giữ chỗ quá hạn.',
        ];
    }

    // [BC163] Chốt phân quyền: Nhân viên vận hành (operator) chỉ được xem trước (dry_run), KHÔNG được gọi giải phóng hàng loạt (Admin-only).
    if (!$dryRun && $actorRole === 'operator') {
        return [
            'success'     => false,
            'http_status' => 403,
            'status'      => 'forbidden',
            'message'     => 'Chỉ Quản trị viên Tổng mới có quyền thực thi giải phóng giữ chỗ quá hạn hàng loạt. Nhân viên vận hành chỉ được xem trước (chỉ đọc) hoặc xử lý từng đơn không thuộc danh sách bảo vệ.',
        ];
    }

    if ($allowOverrideReq) {
        if (!in_array($actorRole, ['admin', 'super_admin', 'cli_admin'], true)) {
            return [
                'success'     => false,
                'http_status' => 403,
                'status'      => 'forbidden_override',
                'message'     => 'Chỉ Quản trị viên Tổng mới có quyền ghi đè khóa bảo vệ đơn đặt phòng.',
            ];
        }
        if (mb_strlen($overrideReason, 'UTF-8') < 8) {
            return [
                'success'     => false,
                'http_status' => 400,
                'status'      => 'invalid_override_reason',
                'message'     => 'Khi ghi đè khóa bảo vệ đơn đặt phòng, bắt buộc nhập lý do tối thiểu 8 ký tự.',
            ];
        }
    }

    if ($dryRun) {
        $preview = previewExpiredBookingHolds($db, array_merge($options, [
            'limit'                    => $limit,
            'actor_role'               => $actorRole,
            'allow_protected_override' => $allowOverrideReq,
            'override_reason'          => $overrideReason,
        ]));
        return array_merge($preview, [
            'success'              => true,
            'http_status'          => 200,
            'run_id'               => $runId,
            'status'               => 'dry_run_preview',
            'locked'               => false,
            'trigger_source'       => $triggerSource,
            'scanned_count'        => (int)$preview['scanned_total'],
            'released_count'       => 0,
            'released_rooms_count' => 0,
            'released_items'       => [],
            'skipped_items'        => [],
            'rollback_payload'     => [],
            'message'              => '[Xem trước — chưa thay đổi dữ liệu] ' . (string)$preview['summary_message'],
        ]);
    }

    $startedAt    = date('Y-m-d H:i:s');
    $lockName     = 'bookingone_release_holds_lock';
    $lockAcquired = false;

    try {
        $lockStmt = $db->prepare('SELECT GET_LOCK(?, 0)');
        $lockStmt->execute([$lockName]);
        $lockAcquired = ((int)$lockStmt->fetchColumn() === 1);
    } catch (Throwable $e) {
        $lockAcquired = false;
    }

    if (!$lockAcquired) {
        $finishedAt = date('Y-m-d H:i:s');
        if ($recordSweepHist) {
            try {
                $db->prepare("
                    INSERT INTO LICH_SU_CHAY_TAC_VU_GIU_PHONG
                        (Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc, Trang_Thai, So_Don_Quet, So_Don_Giai_Phong, So_Phong_Giai_Phong, Chi_Tiet_Loi)
                    VALUES (?, ?, ?, 'skipped_locked', 0, 0, 0, ?)
                ")->execute([$triggerSource, $startedAt, $finishedAt, 'Bỏ qua vì tiến trình quét giữ chỗ khác đang giữ lock (' . $lockName . ').']);
            } catch (Throwable $e) {
            }
        }
        logControlledHoldReleaseAudit([
            'run_id'          => $runId,
            'trigger_source'  => $triggerSource,
            'actor_id'        => $actorId,
            'actor_role'      => $actorRole,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
            'status'          => 'skipped_locked',
            'locked'          => true,
        ], $writeFileLog);

        return [
            'success'              => false,
            'http_status'          => 409,
            'run_id'               => $runId,
            'status'               => 'skipped_locked',
            'locked'               => true,
            'scanned_count'        => 0,
            'eligible_count'       => 0,
            'released_count'       => 0,
            'released_rooms_count' => 0,
            'protected_skipped_count' => 0,
            'paid_protected_count' => 0,
            'released_items'       => [],
            'skipped_items'        => [],
            'rollback_payload'     => [],
            'error'                => 'Đang có tiến trình quét giữ chỗ khác chạy đồng thời.',
            'message'              => 'Đang có tiến trình quét giữ chỗ khác chạy đồng thời (khóa chống trùng đang bận). Vui lòng thử lại sau.',
        ];
    }

    $status          = 'completed';
    $errorMsg        = null;
    $preview         = [];
    $releasedItems   = [];
    $skippedItems    = [];
    $rollbackPayload = [];
    $releasedRooms   = 0;
    $closedTxTotal   = 0;

    try {
        $preview = previewExpiredBookingHolds($db, array_merge($options, [
            'limit'                    => $limit,
            'actor_role'               => $actorRole,
            'allow_protected_override' => $allowOverrideReq,
            'override_reason'          => $overrideReason,
        ]));

        foreach ((array)($preview['eligible_items'] ?? []) as $cand) {
            $bid = (int)$cand['booking_id'];
            $res = releaseSingleExpiredBookingHold($db, $bid, $actorId, $actorRole, [
                'allow_protected_override' => $allowOverrideReq,
                'override_reason'          => $overrideReason,
                'capture_rollback'         => true,
                'record_block_audit'       => false,
                'reference_now'            => $preview['reference_now'] ?? null,
                'extra_protected_ids'      => $options['extra_protected_ids'] ?? [],
            ]);
            if (!empty($res['released'])) {
                $releasedRooms += (int)($res['released_rooms'] ?? 0);
                $closedTxTotal += (int)($res['closed_pending_tx_count'] ?? 0);
                if (!empty($res['rollback_entry'])) {
                    $rollbackPayload[] = $res['rollback_entry'];
                }
                $releasedItems[] = $res;
            } else {
                $skippedItems[] = $res;
            }
        }
    } catch (Throwable $e) {
        $status   = 'failed';
        $errorMsg = $e->getMessage();
    } finally {
        try {
            $relStmt = $db->prepare('SELECT RELEASE_LOCK(?)');
            $relStmt->execute([$lockName]);
        } catch (Throwable $e) {
        }
    }

    $finishedAt      = date('Y-m-d H:i:s');
    $scannedTotal    = (int)($preview['scanned_total'] ?? 0);
    $eligibleCnt     = (int)($preview['eligible_count'] ?? 0);
    $protectedCnt    = (int)($preview['protected_skipped_count'] ?? 0);
    $paidProtCnt     = (int)($preview['paid_protected_count'] ?? 0);
    $releasedCount   = count($releasedItems);

    if ($recordSweepHist) {
        try {
            $detailNote = $errorMsg;
            if ($detailNote === null && ($protectedCnt > 0 || $paidProtCnt > 0)) {
                $detailNote = "Run {$runId}: bảo vệ {$protectedCnt} đơn khóa bảo vệ, {$paidProtCnt} đơn đã cọc/thanh toán.";
            }
            $db->prepare("
                INSERT INTO LICH_SU_CHAY_TAC_VU_GIU_PHONG
                    (Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc, Trang_Thai, So_Don_Quet, So_Don_Giai_Phong, So_Phong_Giai_Phong, Chi_Tiet_Loi)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $triggerSource,
                $startedAt,
                $finishedAt,
                $status,
                $scannedTotal,
                $releasedCount,
                $releasedRooms,
                $detailNote,
            ]);
        } catch (Throwable $e) {
        }
    }

    logControlledHoldReleaseAudit([
        'run_id'                  => $runId,
        'trigger_source'          => $triggerSource,
        'actor_id'                => $actorId,
        'actor_role'              => $actorRole,
        'idempotency_key'         => $idempotencyKey !== '' ? $idempotencyKey : null,
        'status'                  => $status,
        'limit'                   => $limit,
        'allow_protected_override'=> $allowOverrideReq,
        'override_reason'         => $allowOverrideReq ? $overrideReason : null,
        'scanned_total'           => $scannedTotal,
        'eligible_count'          => $eligibleCnt,
        'released_count'          => $releasedCount,
        'released_rooms_count'    => $releasedRooms,
        'closed_pending_tx_total' => $closedTxTotal,
        'protected_skipped_count' => $protectedCnt,
        'paid_protected_count'    => $paidProtCnt,
        'released_booking_ids'    => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), $releasedItems),
        'protected_booking_ids'   => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), (array)($preview['protected_items'] ?? [])),
        'paid_protected_ids'      => array_map(static fn(array $x): int => (int)($x['booking_id'] ?? 0), (array)($preview['paid_blocked_items'] ?? [])),
        'rollback_payload'        => $rollbackPayload,
        'error'                   => $errorMsg,
    ], $writeFileLog);

    if ($status === 'failed') {
        return [
            'success'              => false,
            'http_status'          => 500,
            'run_id'               => $runId,
            'status'               => 'failed',
            'locked'               => false,
            'scanned_count'        => $scannedTotal,
            'eligible_count'       => $eligibleCnt,
            'released_count'       => $releasedCount,
            'released_rooms_count' => $releasedRooms,
            'error'                => $errorMsg,
            'message'              => 'Lỗi khi thực thi giải phóng giữ chỗ quá hạn: ' . ($errorMsg ?? 'Không rõ nguyên nhân'),
        ];
    }

    $msg = 'Đã quét có kiểm soát (' . $runId . '): kiểm tra ' . $scannedTotal . ' đơn hết hạn giữ chỗ, đủ điều kiện ' . $eligibleCnt
        . ' đơn, đã giải phóng ' . $releasedCount . ' đơn (' . $releasedRooms . ' phòng).';
    if ($protectedCnt > 0 || $paidProtCnt > 0) {
        $msg .= ' Đã bảo toàn ' . $protectedCnt . ' đơn trong danh sách bảo vệ và ' . $paidProtCnt . ' đơn đã đặt cọc/thanh toán.';
    }

    return [
        'success'                 => true,
        'http_status'             => 200,
        'run_id'                  => $runId,
        'status'                  => $status,
        'locked'                  => false,
        'dry_run'                 => false,
        'trigger_source'          => $triggerSource,
        'limit'                   => $limit,
        'scanned_count'           => $scannedTotal,
        'eligible_count'          => $eligibleCnt,
        'released_count'          => $releasedCount,
        'released_rooms_count'    => $releasedRooms,
        'closed_pending_tx_total' => $closedTxTotal,
        'protected_skipped_count' => $protectedCnt,
        'paid_protected_count'    => $paidProtCnt,
        'protected_items'         => $preview['protected_items'] ?? [],
        'paid_blocked_items'      => $preview['paid_blocked_items'] ?? [],
        'released_items'          => $releasedItems,
        'skipped_items'           => $skippedItems,
        'rollback_payload'        => $rollbackPayload,
        'started_at'              => $startedAt,
        'finished_at'             => $finishedAt,
        'error'                   => null,
        'message'                 => $msg,
    ];
}

/**
 * [BC83.5 + BC162] Quét và giải phóng hàng loạt các đơn giữ chỗ đã quá hạn (Thoi_Han_Giu_Cho IS NOT NULL AND Thoi_Han_Giu_Cho <= NOW()).
 * Các đơn lịch sử (Thoi_Han_Giu_Cho IS NULL), đơn đã xác nhận/thanh toán và danh sách bảo vệ (#2/#3/#4/#427/#429/#465) được bảo vệ tuyệt đối.
 */
function releaseExpiredBookingHolds(PDO $db, ?int $actorId = null, string $actorRole = 'system', int $limit = 50): array
{
    $limit        = max(1, min(50, $limit));
    $protectedIds = getProtectedBookingHoldIds();
    $protClause   = !empty($protectedIds) ? (' AND dp.Ma_Dat_Phong NOT IN (' . implode(',', $protectedIds) . ') ') : '';

    // [BC159 / BL-04 + BC162] Loại trừ ngay tại truy vấn quét các đơn đã đặt cọc/thanh toán hoặc trong danh sách bảo vệ
    $st = $db->query("
        SELECT dp.Ma_Dat_Phong
        FROM   DATPHONG dp
        WHERE  dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'
          AND  COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) = 0
          AND  COALESCE(dp.Ma_Xac_Nhan_Khach_San, '') = ''
          AND  COALESCE(dp.Trang_Thai_Thanh_Toan, 'chua_thanh_toan') NOT IN ('dat_coc', 'da_thanh_toan')
          AND  NOT EXISTS (
               SELECT 1
               FROM   THANHTOAN tt
               WHERE  tt.Ma_Dat_Phong = dp.Ma_Dat_Phong
                 AND  tt.Trang_Thai   = 'thanh_cong'
                 AND  tt.So_Tien      > 0
          )
          {$protClause}
          AND  dp.Thoi_Han_Giu_Cho IS NOT NULL
          AND  dp.Thoi_Han_Giu_Cho <= NOW()
        ORDER  BY dp.Thoi_Han_Giu_Cho ASC
        LIMIT  {$limit}
    ");
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $releasedList = [];
    $skippedList  = [];

    foreach ($ids as $rawId) {
        $res = releaseSingleExpiredBookingHold($db, (int)$rawId, $actorId, $actorRole, ['record_block_audit' => false]);
        if (!empty($res['released'])) {
            $releasedList[] = $res;
        } else {
            $skippedList[] = $res;
        }
    }

    return [
        'scanned_count'  => count($ids),
        'released_count' => count($releasedList),
        'released_items' => $releasedList,
        'skipped_items'  => $skippedList,
    ];
}

/**
 * [BC83.6 + BC162] Chạy tác vụ quét giải phóng giữ chỗ có khóa chống chạy đồng thời (MySQL GET_LOCK),
 * bảo vệ tuyệt đối đơn bảo vệ & đơn đã thanh toán, giới hạn tối đa 50 đơn/lượt và ghi nhật ký kiểm toán.
 */
function runScheduledExpiredHoldSweep(
    PDO $db,
    string $triggerSource = 'cli_scheduler',
    ?int $actorId = null,
    string $actorRole = 'system',
    int $limit = 50
): array {
    return executeControlledExpiredHoldRelease($db, [
        'dry_run'                  => false,
        'trigger_source'           => $triggerSource,
        'actor_id'                 => $actorId,
        'actor_role'               => $actorRole,
        'limit'                    => max(1, min(50, $limit)),
        'allow_protected_override' => false,
        'record_sweep_history'     => true,
        'write_file_log'           => true,
    ]);
}

/**
 * [BC83.6] Lấy lịch sử các lần chạy tác vụ quét giữ chỗ quá hạn.
 */
function getHoldSweepRunHistory(PDO $db, int $limit = 15): array
{
    $limit = max(1, min(100, $limit));
    try {
        $st = $db->query("
            SELECT Ma_Lan_Chay, Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc,
                   Trang_Thai, So_Don_Quet, So_Don_Giai_Phong, So_Phong_Giai_Phong, Chi_Tiet_Loi
            FROM   LICH_SU_CHAY_TAC_VU_GIU_PHONG
            ORDER  BY Ma_Lan_Chay DESC
            LIMIT  {$limit}
        ");
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * [BC121 + BC173 WR-BOOK-002] Lấy danh sách các đơn đã hết hạn/hủy nhưng phát sinh thanh toán VNPAY thành công đến muộn
 * cần Operator/Admin xử lý (đã gom nhóm DATPHONG_PHONG, tuyệt đối không nhân bản dòng với đơn đa hạng phòng).
 */
function getLatePaymentExceptions(PDO $db, int $limit = 50): array
{
    $limit = max(1, min(100, $limit));
    $st = $db->query("
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
               dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Tong_Tien, dp.Ly_Do_Giai_Phong,
               k.Ten_Khach_San,
               tt.Ma_Thanh_Toan, tt.Ma_Giao_Dich, tt.So_Tien AS So_Tien_Da_Thu, tt.Ngay_Thanh_Toan,
               (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS So_Luong_Phong,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
               (SELECT COALESCE(MIN(
                    (SELECT COALESCE(MIN(pt.So_Phong_Con_Trong), 0)
                     FROM PHONG_TON pt
                     WHERE pt.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                       AND pt.Ngay_Luu_Tru >= dp.Ngay_Nhan_Phong
                       AND pt.Ngay_Luu_Tru < dp.Ngay_Tra_Phong)
                    - dpp.So_Luong_Phong
                ), -1)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Min_Excess_Avail,
               (SELECT COALESCE(MIN(
                    (SELECT COALESCE(MIN(pt.So_Phong_Con_Trong), 0)
                     FROM PHONG_TON pt
                     WHERE pt.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                       AND pt.Ngay_Luu_Tru >= dp.Ngay_Nhan_Phong
                       AND pt.Ngay_Luu_Tru < dp.Ngay_Tra_Phong)
                ), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Min_Phong_Con_Trong,
               (SELECT ht.Ma_Hoan_Tien FROM HOANTIEN ht WHERE ht.Ma_Dat_Phong = dp.Ma_Dat_Phong ORDER BY ht.Ma_Hoan_Tien DESC LIMIT 1) AS Ma_Hoan_Tien,
               (SELECT ht.Trang_Thai FROM HOANTIEN ht WHERE ht.Ma_Dat_Phong = dp.Ma_Dat_Phong ORDER BY ht.Ma_Hoan_Tien DESC LIMIT 1) AS Hoan_Tien_Trang_Thai,
               (SELECT ht.So_Tien_De_Nghi FROM HOANTIEN ht WHERE ht.Ma_Dat_Phong = dp.Ma_Dat_Phong ORDER BY ht.Ma_Hoan_Tien DESC LIMIT 1) AS Hoan_Tien_De_Nghi
        FROM   DATPHONG dp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        JOIN   THANHTOAN tt ON tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'thanh_cong'
        WHERE  dp.Trang_Thai_Dat_Phong = 'da_huy'
          AND  COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) = 1
        ORDER  BY tt.Ngay_Thanh_Toan DESC, dp.Ma_Dat_Phong DESC
        LIMIT  {$limit}
    ");
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $reason = (string)($r['Ly_Do_Giai_Phong'] ?? '');
        if (strpos($reason, '[EX:QUEUED]') !== false || strpos($reason, '[DA_XU_LY_NGOAI_LE:CHUYEN_HOAN_THU_CONG]') !== false) {
            $r['Trang_Thai_Xu_Ly'] = 'da_chuyen_hoan_tien';
            $r['Trang_Thai_Xu_Ly_Label'] = 'Đã chuyển đối soát hoàn tiền thủ công';
        } elseif (strpos($reason, '[EX:ACCEPTED]') !== false || strpos($reason, '[DA_TIEP_NHAN_NGOAI_LE:') !== false) {
            $r['Trang_Thai_Xu_Ly'] = 'dang_tiep_nhan';
            $r['Trang_Thai_Xu_Ly_Label'] = 'Đã tiếp nhận & kiểm tra bằng chứng';
        } else {
            $r['Trang_Thai_Xu_Ly'] = 'chua_xu_ly';
            $r['Trang_Thai_Xu_Ly_Label'] = 'Chờ tiếp nhận xử lý';
        }
        $minExcess = (int)($r['Min_Excess_Avail'] ?? -1);
        $minAvail  = (int)($r['Min_Phong_Con_Trong'] ?? 0);
        $r['Tinh_Trang_Phong'] = ($minExcess >= 0) ? ('Đủ phòng (tối thiểu còn ' . $minAvail . ' phòng)') : ('Thiếu / hết phòng (còn ' . $minAvail . ')');
    }
    unset($r);
    return $rows;
}

if (!function_exists('getLatePaymentExceptionBookings')) {
    function getLatePaymentExceptionBookings(PDO $db, int $limit = 50): array
    {
        return getLatePaymentExceptions($db, $limit);
    }
}

/**
 * [BC121] Operator/Admin tiếp nhận và chuyển xử lý ngoại lệ thanh toán muộn (không tự khôi phục phòng khi hết tồn, không tự hoàn tiền).
 */
function handleLatePaymentException(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $bookingId,
    string $decision,
    string $note
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Operator hoặc Admin mới có quyền xử lý ngoại lệ thanh toán muộn.'];
    }
    if ($bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã đơn không hợp lệ.'];
    }
    if (!in_array($decision, ['accept_evidence', 'queue_manual_refund'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Lựa chọn xử lý ngoại lệ không hợp lệ.'];
    }
    $note = trim($note);
    if ($note === '' || mb_strlen($note, 'UTF-8') < 5) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập ghi chú kiểm tra bằng chứng (tối thiểu 5 ký tự).'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dp || (string)($dp['Trang_Thai_Dat_Phong'] ?? '') !== 'da_huy' || (int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0) !== 1) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn ngoại lệ hết hạn/hủy cần xử lý.'];
        }

        $stTx = $db->prepare("SELECT Ma_Thanh_Toan, Ma_Giao_Dich, Cong_Thanh_Toan, So_Tien FROM THANHTOAN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'thanh_cong' ORDER BY Ma_Thanh_Toan DESC LIMIT 1");
        $stTx->execute([':id' => $bookingId]);
        $tx = $stTx->fetch(PDO::FETCH_ASSOC);
        if (!$tx || (float)$tx['So_Tien'] <= 0.0) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 400, 'message' => 'Đơn này chưa có chứng cứ giao dịch gốc hợp lệ (thanh_cong, số tiền > 0) để xử lý ngoại lệ.'];
        }

        $reason = (string)($dp['Ly_Do_Giai_Phong'] ?? '');
        if (strpos($reason, '[EX:QUEUED]') !== false || strpos($reason, '[DA_XU_LY_NGOAI_LE:CHUYEN_HOAN_THU_CONG]') !== false) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Ngoại lệ này đã được chuyển đối soát hoàn tiền trước đó (chống xử lý trùng).'];
        }
        if ($decision === 'accept_evidence' && (strpos($reason, '[EX:ACCEPTED]') !== false || strpos($reason, '[DA_TIEP_NHAN_NGOAI_LE:') !== false)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Ngoại lệ này đã được tiếp nhận trước đó (chống xử lý trùng).'];
        }

        $newRefundId = 0;
        if ($decision === 'queue_manual_refund') {
            $stPaidSum = $db->prepare("SELECT COALESCE(SUM(So_Tien), 0) FROM THANHTOAN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'thanh_cong'");
            $stPaidSum->execute([':id' => $bookingId]);
            $confirmedPaid = round((float)$stPaidSum->fetchColumn(), 2);

            $stRefundSum = $db->prepare("
                SELECT COALESCE(SUM(
                    CASE
                        WHEN Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan') THEN So_Tien_De_Nghi
                        WHEN Trang_Thai = 'da_hoan_tien' THEN So_Tien_Hoan_Thuc_Te
                        ELSE 0
                    END
                ), 0) AS committed_amt,
                SUM(CASE WHEN Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan') THEN 1 ELSE 0 END) AS active_cnt
                FROM HOANTIEN
                WHERE Ma_Dat_Phong = :id
                FOR UPDATE
            ");
            $stRefundSum->execute([':id' => $bookingId]);
            $rfAgg = $stRefundSum->fetch(PDO::FETCH_ASSOC);
            if ((int)($rfAgg['active_cnt'] ?? 0) > 0) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Đơn này đã có yêu cầu hoàn tiền đang chờ xét duyệt hoặc đã chấp thuận trong HOANTIEN (chống tạo trùng).'];
            }

            $committedAmt = round((float)($rfAgg['committed_amt'] ?? 0), 2);
            $remainingAmt = round($confirmedPaid - $committedAmt, 2);
            if ($confirmedPaid <= 0.0 || $remainingAmt <= 0.01) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Giao dịch đã được hoàn hết hoặc số tiền còn có thể hoàn không hợp lệ (không cho phép vượt tiền đã thu).'];
            }

            $reqUserId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
            if ($reqUserId <= 0) {
                $reqUserId = $actorId;
            }
            $payMethod = (($tx['Cong_Thanh_Toan'] ?? '') === 'vnpay') ? 'vnpay' : 'chuyen_khoan';
            $rfNote    = '[NGUON:THANH_TOAN_MUON] GD gốc: ' . (string)$tx['Ma_Giao_Dich'] . ' · ' . $actorRole . '#' . $actorId . ': ' . mb_substr($note, 0, 200, 'UTF-8');
            $rfSource  = function_exists('currentTransactionSource') ? currentTransactionSource() : 'system';
            $rfEnv     = !empty($dp['Moi_Truong_Du_Lieu']) ? (string)$dp['Moi_Truong_Du_Lieu'] : 'local';
            $rfVerify  = !empty($dp['Trang_Thai_Xac_Minh_Du_Lieu']) ? (string)$dp['Trang_Thai_Xac_Minh_Du_Lieu'] : 'chua_xac_minh';

            $insHt = $db->prepare("
                INSERT INTO HOANTIEN (
                    Ma_Dat_Phong, Ma_Nguoi_Yeu_Cau, So_Tien_Da_Thanh_Toan, So_Tien_De_Nghi,
                    So_Tien_Hoan_Thuc_Te, Ly_Do, Loai_Hoan_Tien, Phuong_Thuc, Kenh_Hoan_Tien, Ghi_Chu,
                    Trang_Thai, Ngay_Yeu_Cau, Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
                ) VALUES (
                    :dp_id, :uid, :paid, :req_amt,
                    0.00, 'thanh_toan_muon_het_han', 'huy_don', :pt, 'hoan_noi_bo', :ghi_chu,
                    'cho_xu_ly', NOW(), :data_source, :data_env, :data_verify
                )
            ");
            $insHt->execute([
                ':dp_id'       => $bookingId,
                ':uid'         => $reqUserId,
                ':paid'        => $confirmedPaid,
                ':req_amt'     => $remainingAmt,
                ':pt'          => $payMethod,
                ':ghi_chu'     => $rfNote,
                ':data_source' => $rfSource,
                ':data_env'    => $rfEnv,
                ':data_verify' => $rfVerify,
            ]);
            $newRefundId = (int)$db->lastInsertId();
        }

        $prefix = ($decision === 'accept_evidence') ? '[EX:ACCEPTED]' : '[EX:QUEUED]';
        $cleanReason = trim((string)preg_replace('/^\[(EX:ACCEPTED|EX:QUEUED)\]\s*/', '', $reason));
        $newReason = mb_substr($prefix . ' ' . $cleanReason, 0, 250, 'UTF-8');

        $tag = ($decision === 'accept_evidence')
            ? '[DA_TIEP_NHAN_NGOAI_LE:' . $actorRole . '#' . $actorId . '] ' . mb_substr($note, 0, 140, 'UTF-8')
            : '[DA_XU_LY_NGOAI_LE:CHUYEN_HOAN_THU_CONG] (' . $actorRole . '#' . $actorId . ') ' . mb_substr($note, 0, 140, 'UTF-8');

        $db->prepare('UPDATE DATPHONG SET Ly_Do_Giai_Phong = :r, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id')
           ->execute([':r' => $newReason, ':id' => $bookingId]);

        $stRm = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
        $stRm->execute([':id' => $bookingId]);
        $rmList = $stRm->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rmList)) {
            $rmList = [['Ma_Loai_Phong' => 0, 'So_Luong_Phong' => 1]];
        }
        foreach ($rmList as $rm) {
            logRoomHoldAudit(
                $db,
                $bookingId,
                (int)$dp['Ma_Khach_San'],
                (int)($rm['Ma_Loai_Phong'] ?? 0),
                max(1, (int)($rm['So_Luong_Phong'] ?? 1)),
                'hold_release_blocked',
                $dp['Thoi_Han_Giu_Cho'] ?? null,
                'da_huy',
                'da_huy',
                $actorId,
                $actorRole,
                'Xử lý thanh toán muộn (' . $tx['Ma_Giao_Dich'] . '): ' . $tag
            );
        }

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        }
        return [
            'success'   => true,
            'refund_id' => $newRefundId,
            'message'   => ($decision === 'accept_evidence')
                ? 'Đã tiếp nhận và ghi nhận bằng chứng thanh toán muộn cho đơn ' . $dp['Ma_Don_Dat_Phong'] . '.'
                : 'Đã tạo yêu cầu hoàn tiền chờ xét duyệt #' . $newRefundId . ' cho đơn ' . $dp['Ma_Don_Dat_Phong'] . ' (không tự hoàn tiền).',
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[late-payment-exception] ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi xử lý ngoại lệ thanh toán muộn.'];
    }
}

/**
 * [BC127] Xử lý No-Show (khách đã xác nhận nhưng không đến nhận phòng) theo chính sách hủy snapshot của đơn.
 * Giải phóng tồn phòng đã xác nhận, tính phí No-Show theo Snapshot_Chinh_Sach_Huy, không tự đánh dấu hoàn tiền.
 */
function executeNoShowHandling(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $bookingId,
    string $note = 'Khách không đến nhận phòng (No-Show)'
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['hotel_admin', 'doi_tac', 'operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền xử lý No-Show.'];
    }
    if ($bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }
    $note = trim($note);
    if (mb_strlen($note, 'UTF-8') < 4) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập ghi chú No-Show (tối thiểu 4 ký tự).'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        if (in_array($actorRole, ['hotel_admin', 'doi_tac'], true) && function_exists('userCanManageHotel')) {
            $perm = userCanManageHotel($db, $actorId, $actorRole, (int)$dp['Ma_Khach_San']);
            if (empty($perm['allowed'])) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 403, 'message' => $perm['message'] ?? 'Không có quyền quản lý khách sạn này.'];
            }
        }

        if ((string)($dp['Trang_Thai_Dat_Phong'] ?? '') !== 'da_xac_nhan') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ xử lý No-Show cho đơn đang ở trạng thái Đã xác nhận (da_xac_nhan).'];
        }

        // [BC128] Chỉ cho phép đánh dấu No-Show sau thời điểm nhận phòng + khoảng chờ theo chính sách khách sạn (mặc định 2 giờ)
        $checkinDate = trim((string)($dp['Ngay_Nhan_Phong'] ?? ''));
        if ($checkinDate === '') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 400, 'message' => 'Đơn thiếu ngày nhận phòng hợp lệ để kiểm tra No-Show.'];
        }
        $stPolicyTime = $db->prepare('SELECT Gio_Nhan_Phong FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
        $stPolicyTime->execute([':hid' => (int)$dp['Ma_Khach_San']]);
        $checkinTimeStr = trim((string)($stPolicyTime->fetchColumn() ?: '14:00:00'));
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $checkinTimeStr)) {
            $checkinTimeStr = '14:00:00';
        } elseif (strlen($checkinTimeStr) === 5) {
            $checkinTimeStr .= ':00';
        }
        $graceHours = 2;
        $checkinTs = strtotime($checkinDate . ' ' . $checkinTimeStr);
        $noShowAllowedAt = $checkinTs !== false ? ($checkinTs + ($graceHours * 3600)) : false;
        if ($noShowAllowedAt === false || time() < $noShowAllowedAt) {
            if ($startedTx) $db->rollBack();
            $allowedLabel = $noShowAllowedAt !== false ? date('d/m/Y H:i', $noShowAllowedAt) : ($checkinDate . ' ' . $checkinTimeStr);
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => "Chưa thể đánh dấu No-Show trước thời điểm nhận phòng và khoảng chờ {$graceHours} giờ theo chính sách (cho phép từ {$allowedLabel}).",
            ];
        }

        // [BC173 WR-BOOK-002] Giải phóng tồn phòng đã xác nhận cho TẤT CẢ hạng phòng theo Ma_Loai_Phong ASC
        $stRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
        $stRooms->execute([':id' => $bookingId]);
        $noShowRooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($noShowRooms) && !empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
            boOpsLockPhongTonSorted(
                $db,
                array_map(static fn(array $x): int => (int)$x['Ma_Loai_Phong'], $noShowRooms),
                (string)$dp['Ngay_Nhan_Phong'],
                (string)$dp['Ngay_Tra_Phong']
            );
        }
        foreach ($noShowRooms as $rm) {
            increaseInventory(
                $db,
                (int)$rm['Ma_Loai_Phong'],
                (string)$dp['Ngay_Nhan_Phong'],
                (string)$dp['Ngay_Tra_Phong'],
                max(1, (int)$rm['So_Luong_Phong']),
                true
            );
            logRoomHoldAudit(
                $db,
                $bookingId,
                (int)$dp['Ma_Khach_San'],
                (int)$rm['Ma_Loai_Phong'],
                max(1, (int)$rm['So_Luong_Phong']),
                'hold_cancelled_released',
                $dp['Thoi_Han_Giu_Cho'] ?? null,
                'da_xac_nhan',
                'da_huy',
                $actorId,
                $actorRole,
                '[NO_SHOW] ' . $note
            );
        }

        $confirmedPaid = function_exists('getConfirmedPaidAmount') ? getConfirmedPaidAmount($db, $bookingId) : 0.0;
        $snap = json_decode((string)($dp['Snapshot_Chinh_Sach_Huy'] ?? ''), true);
        $lateRefundPct = is_array($snap) && isset($snap['late_refund_percent'])
            ? max(0.0, min(100.0, (float)$snap['late_refund_percent']))
            : 0.0;
        $refundableAmt = round($confirmedPaid * ($lateRefundPct / 100.0), 2);
        $noShowPenalty = round(max(0.0, $confirmedPaid - $refundableAmt), 2);

        $reasonFull = '[NO_SHOW] ' . mb_substr($note, 0, 180, 'UTF-8') . ' (Phí No-Show: ' . number_format($noShowPenalty, 0, ',', '.') . ' đ)';
        $db->prepare("
            UPDATE DATPHONG
            SET Trang_Thai_Dat_Phong  = 'da_huy',
                Da_Giai_Phong_Giu_Cho = 1,
                Thoi_Gian_Giai_Phong  = NOW(),
                Ly_Do_Giai_Phong      = :r,
                Ngay_Cap_Nhat         = NOW()
            WHERE Ma_Dat_Phong = :id
        ")->execute([':r' => mb_substr($reasonFull, 0, 250, 'UTF-8'), ':id' => $bookingId]);

        // [BC178 PMS-BUG-05] Giải phóng phân phòng dự kiến (dang_gan -> da_huy) khi đánh dấu No-Show
        if (function_exists('boReleasePreAssignedPhysicalRoomsOnCancel')) {
            boReleasePreAssignedPhysicalRoomsOnCancel($db, $bookingId, $actorId, $actorRole, '[NO_SHOW] ' . $note);
        }

        // [BC162] Đóng mọi giao dịch cho_thanh_toan còn treo khi đánh dấu No-Show (bảo toàn 100% thanh_cong / hoan_tien)
        $db->prepare("
            UPDATE THANHTOAN
            SET Trang_Thai = 'that_bai',
                Noi_Dung   = CONCAT(COALESCE(Noi_Dung, ''), ' | Khach khong den nhan phong (No-Show)')
            WHERE Ma_Dat_Phong = :id
              AND Trang_Thai = 'cho_thanh_toan'
        ")->execute([':id' => $bookingId]);

        // [BC174 WR-POST-006 / INV-07] Đóng mọi yêu cầu đổi ngày đang chờ duyệt khi đơn bị No-Show
        try {
            $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai     = 'tu_choi',
                    Ma_Nguoi_Xu_Ly = :uid,
                    Vai_Tro_Xu_Ly  = :role,
                    Ly_Do_Xu_Ly    = 'Tự động đóng do đơn đặt phòng đã bị đánh dấu No-Show',
                    Ngay_Xu_Ly     = NOW(),
                    Ngay_Cap_Nhat  = NOW()
                WHERE Ma_Dat_Phong = :id
                  AND Trang_Thai   = 'cho_duyet'
            ")->execute([':uid' => $actorId, ':role' => $actorRole, ':id' => $bookingId]);
        } catch (Throwable $ycdnNoShowErr) {
        }

        if (!empty($dp['Ma_Giam_Gia'])) {
            restoreCouponUsageOnCancel($db, (int)$dp['Ma_Giam_Gia']);
        }

        if (!function_exists('boRefundLoyaltyPointsOnCancel') && is_file(__DIR__ . '/loyalty-functions.php')) {
            require_once __DIR__ . '/loyalty-functions.php';
        }
        if (function_exists('boRefundLoyaltyPointsOnCancel')) {
            try {
                boRefundLoyaltyPointsOnCancel($db, $bookingId, $actorId, '[NO_SHOW] ' . $note);
            } catch (Throwable $loyErr) {
                error_log('[no-show][loyalty-refund] ' . $loyErr->getMessage());
            }
        }

        $db->prepare("
            INSERT INTO HUY_DATPHONG (Ma_Dat_Phong, Ma_Nguoi_Huy, Ly_Do_Huy, So_Tien_Hoan, Ngay_Huy)
            VALUES (:bid, :uid, :ly_do, :hoan, NOW())
        ")->execute([
            ':bid'   => $bookingId,
            ':uid'   => $actorId,
            ':ly_do' => mb_substr($reasonFull, 0, 250, 'UTF-8'),
            ':hoan'  => $refundableAmt,
        ]);

        // Nếu chính sách cho phép hoàn một phần sau hạn (> 0) và đã có tiền thực thu, tạo HOANTIEN chờ xét duyệt (không tự hoàn tiền)
        $refundId = 0;
        if ($refundableAmt > 0.01) {
            $stDupHt = $db->prepare("SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')");
            $stDupHt->execute([':id' => $bookingId]);
            if ((int)$stDupHt->fetchColumn() === 0) {
                $reqUid = ((int)($dp['Ma_Nguoi_Dung'] ?? 0) > 0) ? (int)$dp['Ma_Nguoi_Dung'] : $actorId;
                $insHt = $db->prepare("
                    INSERT INTO HOANTIEN (
                        Ma_Dat_Phong, Ma_Nguoi_Yeu_Cau, So_Tien_Da_Thanh_Toan, So_Tien_De_Nghi,
                        So_Tien_Hoan_Thuc_Te, Ly_Do, Loai_Hoan_Tien, Phuong_Thuc, Kenh_Hoan_Tien, Ghi_Chu,
                        Trang_Thai, Ngay_Yeu_Cau, Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
                    ) VALUES (
                        :dp_id, :uid, :paid, :req_amt,
                        0.00, 'no_show', 'huy_don', 'vnpay', 'hoan_noi_bo', :ghi_chu,
                        'cho_xu_ly', NOW(), :src, :env, :ver
                    )
                ");
                $insHt->execute([
                    ':dp_id'   => $bookingId,
                    ':uid'     => $reqUid,
                    ':paid'    => $confirmedPaid,
                    ':req_amt' => $refundableAmt,
                    ':ghi_chu' => '[NO_SHOW] Hoàn phần còn lại theo tỷ lệ ' . $lateRefundPct . '%',
                    ':src'     => function_exists('currentTransactionSource') ? currentTransactionSource() : 'system',
                    ':env'     => !empty($dp['Moi_Truong_Du_Lieu']) ? (string)$dp['Moi_Truong_Du_Lieu'] : 'local',
                    ':ver'     => !empty($dp['Trang_Thai_Xac_Minh_Du_Lieu']) ? (string)$dp['Trang_Thai_Xac_Minh_Du_Lieu'] : 'chua_xac_minh',
                ]);
                $refundId = (int)$db->lastInsertId();
            }
        }

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        }
        require_once __DIR__ . '/commission-functions.php';
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        return [
            'success'        => true,
            'penalty_amount' => $noShowPenalty,
            'refund_amount'  => $refundableAmt,
            'refund_id'      => $refundId,
            'message'        => 'Đã xử lý No-Show cho đơn ' . $dp['Ma_Don_Dat_Phong'] . ' (Phí No-Show: ' . number_format($noShowPenalty, 0, ',', '.') . ' đ, Hoàn dự kiến: ' . number_format($refundableAmt, 0, ',', '.') . ' đ).',
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[no-show] ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi xử lý No-Show.'];
    }
}

/* ============================================================================
 * [BC174 WR-POST-006 / Nhom9 Section 5.12]
 * TWO-MODE DATE-CHANGE ENGINE (Mode A: Instant + Mode B: Hotel Approval Queue)
 * ============================================================================ */

if (!function_exists('boGetDateChangeRequestStatusMeta')) {
    /**
     * Metadata hiển thị thống nhất cho 5 trạng thái YEU_CAU_DOI_NGAY.
     *
     * @return array{code:string,label:string,short_label:string,badge_class:string,customer_class:string,icon:string,bg:string,border:string,color:string}
     */
    function boGetDateChangeRequestStatusMeta(string $status): array
    {
        $code = strtolower(trim($status));
        return match ($code) {
            'da_duyet' => [
                'code'           => 'da_duyet',
                'label'          => 'Đã duyệt đổi ngày',
                'short_label'    => 'Đã duyệt',
                'badge_class'    => 'ha-badge--green',
                'customer_class' => 'status--confirmed',
                'icon'           => 'fa-circle-check',
                'bg'             => '#f0fdf4',
                'border'         => '#bbf7d0',
                'color'          => '#15803d',
            ],
            'tu_choi' => [
                'code'           => 'tu_choi',
                'label'          => 'Bị từ chối',
                'short_label'    => 'Bị từ chối',
                'badge_class'    => 'ha-badge--red',
                'customer_class' => 'status--cancelled',
                'icon'           => 'fa-circle-xmark',
                'bg'             => '#fef2f2',
                'border'         => '#fecaca',
                'color'          => '#dc2626',
            ],
            'khach_huy' => [
                'code'           => 'khach_huy',
                'label'          => 'Khách đã hủy yêu cầu',
                'short_label'    => 'Khách đã hủy',
                'badge_class'    => 'ha-badge--slate',
                'customer_class' => 'status--cancelled',
                'icon'           => 'fa-ban',
                'bg'             => '#f8fafc',
                'border'         => '#cbd5e1',
                'color'          => '#475569',
            ],
            'het_han' => [
                'code'           => 'het_han',
                'label'          => 'Hết hạn xét duyệt',
                'short_label'    => 'Hết hạn',
                'badge_class'    => 'ha-badge--orange',
                'customer_class' => 'status--cancelled',
                'icon'           => 'fa-hourglass-end',
                'bg'             => '#fff7ed',
                'border'         => '#fed7aa',
                'color'          => '#c2410c',
            ],
            default => [
                'code'           => 'cho_duyet',
                'label'          => 'Chờ khách sạn xét duyệt',
                'short_label'    => 'Chờ KS duyệt',
                'badge_class'    => 'ha-badge--amber',
                'customer_class' => 'status--pending',
                'icon'           => 'fa-clock',
                'bg'             => '#fffbeb',
                'border'         => '#fde68a',
                'color'          => '#b45309',
            ],
        };
    }
}

if (!function_exists('boGetHotelDateChangePolicy')) {
    /**
     * Đọc chính sách đổi ngày của khách sạn từ CHINHSACH_KHACHSAN.{Che_Do_Doi_Ngay, Han_Xu_Ly_Doi_Ngay_Gio}.
     * Mặc định an toàn theo Nhom9 5.12: require_approval, SLA 24 giờ.
     *
     * @return array{hotel_id:int,mode:string,sla_hours:int,exists:bool,mode_label:string,mode_description:string}
     */
    function boGetHotelDateChangePolicy(PDO $db, int $hotelId): array
    {
        $mode     = 'require_approval';
        $slaHours = 24;
        $exists   = false;

        if ($hotelId > 0) {
            try {
                $st = $db->prepare("
                    SELECT Che_Do_Doi_Ngay, Han_Xu_Ly_Doi_Ngay_Gio
                    FROM   CHINHSACH_KHACHSAN
                    WHERE  Ma_Khach_San = :hid
                    LIMIT  1
                ");
                $st->execute([':hid' => $hotelId]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $exists = true;
                    $rawMode = strtolower(trim((string)($row['Che_Do_Doi_Ngay'] ?? 'require_approval')));
                    if (in_array($rawMode, ['require_approval', 'instant'], true)) {
                        $mode = $rawMode;
                    }
                    $rawSla = (int)($row['Han_Xu_Ly_Doi_Ngay_Gio'] ?? 24);
                    if ($rawSla > 0) {
                        $slaHours = max(1, min(168, $rawSla));
                    }
                }
            } catch (Throwable $e) {
                $mode     = 'require_approval';
                $slaHours = 24;
            }
        }

        $isApproval = ($mode === 'require_approval');
        return [
            'hotel_id'         => $hotelId,
            'mode'             => $mode,
            'sla_hours'        => $slaHours,
            'exists'           => $exists,
            'mode_label'       => $isApproval
                ? ('Cần khách sạn xét duyệt trong ' . $slaHours . ' giờ')
                : 'Đổi ngày tức thì',
            'mode_short'       => $isApproval ? 'Cần KS duyệt' : 'Đổi ngày tức thì',
            'mode_description' => $isApproval
                ? ('Yêu cầu đổi ngày sẽ gửi tới quản lý khách sạn xác nhận trong tối đa ' . $slaHours . ' giờ trước khi có hiệu lực. Đơn hiện tại và tồn phòng gốc được giữ nguyên trong thời gian chờ duyệt.')
                : 'Hệ thống kiểm tra tồn phòng & giá từng đêm và cập nhật ngày lưu trú ngay lập tức khi bạn xác nhận.',
        ];
    }
}

if (!function_exists('boUpdateHotelDateChangePolicy')) {
    /**
     * Cập nhật chế độ đổi ngày (Mode A instant / Mode B require_approval) & thời hạn duyệt SLA (1..168 giờ)
     * cho từng khách sạn (RBAC: hotel_admin trong phạm vi, admin, super_admin).
     */
    function boUpdateHotelDateChangePolicy(
        PDO $db,
        int $hotelId,
        string $mode,
        int $slaHours,
        int $actorId,
        string $actorRole
    ): array {
        if ($hotelId <= 0 || $actorId <= 0) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin khách sạn không hợp lệ.'];
        }
        if (!in_array($actorRole, ['hotel_admin', 'admin', 'super_admin'], true)) {
            return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền cấu hình chính sách đổi ngày của khách sạn.'];
        }
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['require_approval', 'instant'], true)) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Chế độ đổi ngày không hợp lệ (chỉ hỗ trợ require_approval hoặc instant).'];
        }
        $slaHours = max(1, min(168, $slaHours));

        if ($actorRole === 'hotel_admin') {
            if (!function_exists('userCanManageHotel') && is_file(__DIR__ . '/hotel-management-functions.php')) {
                require_once __DIR__ . '/hotel-management-functions.php';
            }
            if (!function_exists('userCanManageHotel')) {
                return ['success' => false, 'http_status' => 403, 'message' => 'Không thể xác minh phạm vi quản lý khách sạn.'];
            }
            $perm = userCanManageHotel($db, $actorId, $actorRole, $hotelId);
            if (empty($perm['allowed'])) {
                return ['success' => false, 'http_status' => (int)($perm['http_status'] ?? 403), 'message' => (string)($perm['message'] ?? 'Bạn không có quyền quản lý khách sạn này.')];
            }
        }

        try {
            $stChk = $db->prepare('SELECT Ma_Chinh_Sach FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
            $stChk->execute([':hid' => $hotelId]);
            $csId = (int)$stChk->fetchColumn();
            if ($csId > 0) {
                $db->prepare("
                    UPDATE CHINHSACH_KHACHSAN
                    SET Che_Do_Doi_Ngay        = :mode,
                        Han_Xu_Ly_Doi_Ngay_Gio = :sla,
                        Nguoi_Cap_Nhat_Chinh_Sach = :uid,
                        Ngay_Cap_Nhat_Chinh_Sach  = NOW()
                    WHERE Ma_Chinh_Sach = :csid
                ")->execute([
                    ':mode' => $mode,
                    ':sla'  => $slaHours,
                    ':uid'  => $actorId,
                    ':csid' => $csId,
                ]);
            } else {
                $db->prepare("
                    INSERT INTO CHINHSACH_KHACHSAN (
                        Ma_Khach_San, Che_Do_Doi_Ngay, Han_Xu_Ly_Doi_Ngay_Gio,
                        Nguoi_Cap_Nhat_Chinh_Sach, Ngay_Cap_Nhat_Chinh_Sach
                    ) VALUES (
                        :hid, :mode, :sla, :uid, NOW()
                    )
                ")->execute([
                    ':hid'  => $hotelId,
                    ':mode' => $mode,
                    ':sla'  => $slaHours,
                    ':uid'  => $actorId,
                ]);
            }

            $lbl = ($mode === 'require_approval')
                ? ('Cần khách sạn xét duyệt (SLA ' . $slaHours . ' giờ)')
                : ('Đổi ngày tức thì (SLA duyệt tùy chọn ' . $slaHours . ' giờ)');

            return [
                'success'     => true,
                'http_status' => 200,
                'hotel_id'    => $hotelId,
                'mode'        => $mode,
                'sla_hours'   => $slaHours,
                'message'     => 'Đã cập nhật chính sách đổi ngày cho khách sạn #' . $hotelId . ': ' . $lbl . '.',
            ];
        } catch (Throwable $e) {
            error_log('[WR-POST-006] boUpdateHotelDateChangePolicy error: ' . $e->getMessage());
            return ['success' => false, 'http_status' => 500, 'message' => 'Không thể cập nhật chính sách đổi ngày của khách sạn.'];
        }
    }
}

if (!function_exists('boResolveDateChangeMode')) {
    /**
     * Xác định chế độ đổi ngày hiệu lực trên máy chủ (server-enforced):
     * - Khi CHINHSACH_KHACHSAN.Che_Do_Doi_Ngay === 'require_approval': BẮT BUỘC Mode B (khách không thể bypass qua POST).
     * - Khi Che_Do_Doi_Ngay === 'instant': chạy Mode A tức thì, trừ khi khách chủ động chọn 'require_approval'.
     */
    function boResolveDateChangeMode(PDO $db, int $hotelId, string $requestedMode = ''): array
    {
        $policy = boGetHotelDateChangePolicy($db, $hotelId);
        $req    = strtolower(trim($requestedMode));

        if ($policy['mode'] === 'require_approval') {
            $effectiveMode = 'require_approval';
        } elseif ($req === 'require_approval') {
            $effectiveMode = 'require_approval';
        } else {
            $effectiveMode = 'instant';
        }

        return [
            'effective_mode' => $effectiveMode,
            'hotel_policy'   => $policy,
        ];
    }
}

if (!function_exists('boCalculateBookingDateChangePricing')) {
    /**
     * [BC174 WR-POST-006] Bộ định giá dùng chung cho cả Mode A (Instant), Mode B Preview/Submit và Mode B Approve:
     * - Tính lại giá từng đêm cho TẤT CẢ dòng phòng (1 hạng hoặc N hạng phòng) từ GIA_PHONG.
     * - Bảo toàn dịch vụ đi kèm (DATPHONG_DICHVU).
     * - Đọc thuế VAT & phí dịch vụ động từ DOITAC.
     * - Tách bạch rõ chiết khấu mã giảm giá (MA_GIAM_GIA) với giảm giá từ quy đổi điểm thưởng (LICH_SU_DIEM_THUONG).
     * - Tính chênh lệch tiền, số tiền còn thiếu cần thanh toán qua VNPAY, hoặc số tiền trả dư cần hoàn.
     *
     * @param array<string, mixed>              $dp
     * @param array<int, array<string, mixed>>  $roomLines
     * @param array<int, array<string, mixed>>|null $precomputedLinePlans
     */
    function boCalculateBookingDateChangePricing(
        PDO $db,
        array $dp,
        array $roomLines,
        string $newCheckin,
        string $newCheckout,
        ?array $precomputedLinePlans = null
    ): array {
        $bookingId = (int)($dp['Ma_Dat_Phong'] ?? 0);
        if ($bookingId <= 0 || empty($roomLines)) {
            return ['ok' => false, 'reason' => 'missing_room', 'message' => 'Đơn đặt phòng thiếu thông tin loại phòng.'];
        }

        $linePlans    = [];
        $tienPhongMoi = 0.0;
        $soDemMoi     = 0;

        if (is_array($precomputedLinePlans) && count($precomputedLinePlans) === count($roomLines)) {
            $linePlans = $precomputedLinePlans;
            foreach ($linePlans as $lp) {
                $tienPhongMoi = round($tienPhongMoi + (float)($lp['line_total'] ?? 0), 2);
                if (!empty($lp['nightly_breakdown'])) {
                    $soDemMoi = count((array)$lp['nightly_breakdown']);
                }
            }
            if ($soDemMoi <= 0) {
                $soDemMoi = max(1, (int)((strtotime($newCheckout) - strtotime($newCheckin)) / 86400));
            }
        } else {
            foreach ($roomLines as $rLine) {
                $rtId      = (int)($rLine['Ma_Loai_Phong'] ?? 0);
                $soPhongDb = max(1, (int)($rLine['So_Luong_Phong'] ?? 1));
                $rtName    = (string)($rLine['Ten_Loai_Phong'] ?? ('Loại phòng #' . $rtId));
                if ($rtId <= 0) {
                    return ['ok' => false, 'reason' => 'missing_room', 'message' => 'Đơn đặt phòng chứa hạng phòng không hợp lệ.'];
                }
                $priceCalc = calculateMultiNightRoomPrice($db, $rtId, $newCheckin, $newCheckout, $soPhongDb);
                if (empty($priceCalc['ok'])) {
                    return [
                        'ok'      => false,
                        'reason'  => 'missing_price',
                        'message' => $rtName . ': ' . (string)($priceCalc['message'] ?? 'Ngày mới chưa đủ lịch giá phòng hợp lệ.'),
                    ];
                }
                $soDemMoi     = (int)$priceCalc['nights'];
                $lineSub      = round((float)$priceCalc['room_total'], 2);
                $tienPhongMoi = round($tienPhongMoi + $lineSub, 2);
                $linePlans[]  = [
                    'dpp_id'            => (int)($rLine['Ma_Dat_Phong_Phong'] ?? 0),
                    'rt_id'             => $rtId,
                    'rt_name'           => $rtName,
                    'so_phong'          => $soPhongDb,
                    'so_nguoi_lon'      => max(1, (int)($rLine['So_Nguoi_Lon'] ?? 1)),
                    'so_tre_em'         => max(0, (int)($rLine['So_Tre_Em'] ?? 0)),
                    'old_gia_moi_dem'   => round((float)($rLine['Gia_Moi_Dem'] ?? 0), 2),
                    'old_thanh_tien'    => round((float)($rLine['Thanh_Tien'] ?? 0), 2),
                    'avg_nightly_price' => (float)$priceCalc['avg_nightly_price'],
                    'line_total'        => $lineSub,
                    'nightly_breakdown' => (array)($priceCalc['nightly_breakdown'] ?? []),
                ];
            }
        }

        // Dịch vụ đi kèm (bảo toàn 100%)
        $stSvc = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :id');
        $stSvc->execute([':id' => $bookingId]);
        $tienDichVu = round(max(0.0, (float)$stSvc->fetchColumn()), 2);

        // Thuế VAT & phí dịch vụ động theo DOITAC của khách sạn
        $taxFeePct = 10.0;
        try {
            $stHotelTax = $db->prepare("
                SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00) AS total_tax_pct
                FROM   KHACHSAN ks
                LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
                WHERE  ks.Ma_Khach_San = :hid
                LIMIT  1
            ");
            $stHotelTax->execute([':hid' => (int)($dp['Ma_Khach_San'] ?? 0)]);
            $rawTaxPct = $stHotelTax->fetchColumn();
            if ($rawTaxPct !== false && is_numeric($rawTaxPct)) {
                $taxFeePct = max(0.0, min(50.0, (float)$rawTaxPct));
            }
        } catch (Throwable $taxErr) {
            $taxFeePct = 10.0;
        }

        $tienPhongCu = round(max(0.0, (float)($dp['Tam_Tinh'] ?? 0)), 2);
        $oldTongTien = round(max(0.0, (float)($dp['Tong_Tien'] ?? 0)), 2);
        $oldTotalDis = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);

        $hasThuePhiCol = array_key_exists('Thue_Phi', $dp);
        $thuePhiCu     = ($hasThuePhiCol && (float)$dp['Thue_Phi'] > 0.01)
            ? round((float)$dp['Thue_Phi'], 2)
            : round(max(0.0, $oldTongTien - ($tienPhongCu + $tienDichVu - $oldTotalDis)), 2);
        $thuePhiMoi       = round($tienPhongMoi * ($taxFeePct / 100.0));
        $tongTruocGiamMoi = round(max(0.0, $tienPhongMoi + $tienDichVu + $thuePhiMoi), 2);

        // Tách bạch giảm giá từ quy đổi điểm thưởng (LICH_SU_DIEM_THUONG) vs giảm giá mã/khuyến mãi
        $redeemedPts = 0;
        try {
            $stLoy = $db->prepare("
                SELECT COALESCE(SUM(ABS(So_Diem)), 0)
                FROM   LICH_SU_DIEM_THUONG
                WHERE  Ma_Dat_Phong   = :bid
                  AND  Loai_Giao_Dich = 'redeem_booking'
            ");
            $stLoy->execute([':bid' => $bookingId]);
            $redeemedPts = max(0, (int)$stLoy->fetchColumn());
        } catch (Throwable $loyErr) {
            $redeemedPts = 0;
        }

        $vndPerPt       = defined('BO_LOYALTY_REDEEM_VND_PER_POINT') ? (float)BO_LOYALTY_REDEEM_VND_PER_POINT : 100.0;
        $giamGiaDiemCu  = round(min($oldTotalDis, max(0.0, $redeemedPts * $vndPerPt)), 2);
        $giamGiaMaCu    = round(max(0.0, $oldTotalDis - $giamGiaDiemCu), 2);

        // Tái thẩm định mã giảm giá (MA_GIAM_GIA) hoặc bảo toàn khuyến mãi tự động (không bao giờ vượt tổng trước giảm)
        $giamGiaMaMoi  = $giamGiaMaCu;
        $couponAdjNote = '';
        $couponIdDp    = (int)($dp['Ma_Giam_Gia'] ?? 0);
        $couponCodeDp  = trim((string)($dp['Ma_Code_Giam_Gia'] ?? ''));
        $isOnlyLoyaltyCode = ($couponIdDp <= 0 && strtoupper($couponCodeDp) === 'DIEM_THUONG');

        if (!$isOnlyLoyaltyCode && ($couponIdDp > 0 || $couponCodeDp !== '')) {
            $couponRow = null;
            if ($couponIdDp > 0) {
                $stCp = $db->prepare('SELECT * FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :cid LIMIT 1');
                $stCp->execute([':cid' => $couponIdDp]);
                $couponRow = $stCp->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$couponRow && $couponCodeDp !== '') {
                $stCp = $db->prepare('SELECT * FROM MA_GIAM_GIA WHERE UPPER(Code) = :code LIMIT 1');
                $stCp->execute([':code' => strtoupper($couponCodeDp)]);
                $couponRow = $stCp->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($couponRow) {
                $donToiThieu = round(max(0.0, (float)($couponRow['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
                $loaiGiam    = strtolower(trim((string)($couponRow['Loai_Giam'] ?? 'phan_tram')));
                $giaTriGiam  = max(0.0, (float)($couponRow['Gia_Tri_Giam'] ?? 0));
                $maxCap      = isset($couponRow['Giam_Toi_Da']) && $couponRow['Giam_Toi_Da'] !== null
                    ? max(0.0, (float)$couponRow['Giam_Toi_Da'])
                    : 0.0;

                if ($donToiThieu > 0 && $tongTruocGiamMoi + 0.01 < $donToiThieu) {
                    $giamGiaMaMoi  = 0.0;
                    $cpLabel       = $couponCodeDp !== '' ? $couponCodeDp : (string)($couponRow['Code'] ?? '');
                    $couponAdjNote = ' (Mã giảm giá ' . $cpLabel . ' không còn đạt đơn tối thiểu ' . number_format($donToiThieu, 0, ',', '.') . ' ₫ nên mức giảm được đặt lại 0 ₫)';
                } else {
                    if (in_array($loaiGiam, ['phan_tram', 'percent'], true)) {
                        $pct         = min(100.0, $giaTriGiam);
                        $rawDiscount = round($tongTruocGiamMoi * ($pct / 100.0));
                        if ($maxCap > 0 && $rawDiscount > $maxCap) {
                            $rawDiscount = round($maxCap);
                        }
                    } else {
                        $rawDiscount = round($giaTriGiam);
                    }
                    $giamGiaMaMoi = round(min($tongTruocGiamMoi, max(0.0, $rawDiscount)), 2);
                }
            } else {
                $giamGiaMaMoi = round(min($tongTruocGiamMoi, $giamGiaMaCu), 2);
            }
        } else {
            $giamGiaMaMoi = round(min($tongTruocGiamMoi, $giamGiaMaCu), 2);
        }

        // Bảo toàn mức giảm điểm thưởng đã quy đổi (không thay đổi sổ cái điểm), chặn trần không âm tổng tiền
        $giamGiaDiemMoi  = round(min($giamGiaDiemCu, max(0.0, $tongTruocGiamMoi - $giamGiaMaMoi)), 2);
        $soTienGiamMoi   = round($giamGiaMaMoi + $giamGiaDiemMoi, 2);
        $newTongTien     = round(max(0.0, $tongTruocGiamMoi - $soTienGiamMoi), 2);
        $priceDiff       = round($newTongTien - $oldTongTien, 2);

        $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
        $refundSummary     = getRefundObligationSummary($db, $bookingId);
        $completedRefunded = round((float)($refundSummary['total_refunded'] ?? 0), 2);
        $giamNghiaVu       = round((float)($refundSummary['giam_nghia_vu'] ?? 0), 2);
        $netPaid           = round(max(0.0, $confirmedPaid - $completedRefunded), 2);
        $nghiaVuMoi        = round(max(0.0, $newTongTien - $giamNghiaVu), 2);
        $conThieu          = round(max(0.0, $nghiaVuMoi - $netPaid), 2);
        $traDu             = round(max(0.0, $netPaid - $nghiaVuMoi), 2);

        return [
            'ok'                   => true,
            'so_dem_moi'           => $soDemMoi,
            'line_plans'           => $linePlans,
            'tien_phong_cu'        => $tienPhongCu,
            'tien_phong_moi'       => $tienPhongMoi,
            'tien_dich_vu'         => $tienDichVu,
            'ty_le_thue_phi'       => $taxFeePct,
            'thue_phi_cu'          => $thuePhiCu,
            'thue_phi_moi'         => $thuePhiMoi,
            'tong_truoc_giam_moi'  => $tongTruocGiamMoi,
            'redeemed_points'      => $redeemedPts,
            'giam_gia_ma_cu'       => $giamGiaMaCu,
            'giam_gia_ma_moi'      => $giamGiaMaMoi,
            'giam_gia_diem_cu'     => $giamGiaDiemCu,
            'giam_gia_diem_moi'    => $giamGiaDiemMoi,
            'so_tien_giam_cu'      => $oldTotalDis,
            'so_tien_giam_moi'     => $soTienGiamMoi,
            'coupon_adj_note'      => $couponAdjNote,
            'tong_tien_cu'         => $oldTongTien,
            'tong_tien_moi'        => $newTongTien,
            'chenh_lech_tien'      => $priceDiff,
            'confirmed_paid'       => $confirmedPaid,
            'completed_refunded'   => $completedRefunded,
            'giam_nghia_vu'        => $giamNghiaVu,
            'net_paid'             => $netPaid,
            'nghia_vu_moi'         => $nghiaVuMoi,
            'con_thieu'            => $conThieu,
            'tra_du'               => $traDu,
        ];
    }
}

if (!function_exists('boPreviewDateChangeForBooking')) {
    /**
     * [BC174 WR-POST-006] Xem trước (CHỈ ĐỌC — 0 thay đổi CSDL) đổi ngày cho đơn 1 hạng phòng hoặc N hạng phòng:
     * - Kiểm tra tồn phòng thực tế PHONG_TON (tính đúng phần giao nhau giữa ngày cũ đang giữ và ngày mới).
     * - Bảo toàn danh sách khách lưu trú (KHACH_O) & dịch vụ đi kèm (DATPHONG_DICHVU).
     * - Tính lại giá từng đêm từ GIA_PHONG, thuế DOITAC động, mã giảm giá & điểm thưởng.
     * - Kiểm tra năng lực trả phòng muộn 15:00 (#96) trên ngày trả phòng mới.
     */
    function boPreviewDateChangeForBooking(PDO $db, int $bookingId, string $newCheckin, string $newCheckout): array
    {
        if ($bookingId <= 0) {
            return ['ok' => false, 'available' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
        }
        $newCheckin  = trim($newCheckin);
        $newCheckout = trim($newCheckout);
        if (!validateStrictYmdDate($newCheckin) || !validateStrictYmdDate($newCheckout) || $newCheckout <= $newCheckin || $newCheckin < date('Y-m-d')) {
            return ['ok' => false, 'available' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Khoảng ngày nhận/trả phòng mới không hợp lệ.'];
        }
        if (!function_exists('boValidateStayDateRange') && is_file(__DIR__ . '/datetime-functions.php')) {
            require_once __DIR__ . '/datetime-functions.php';
        }
        if (function_exists('boValidateStayDateRange')) {
            $rv = boValidateStayDateRange($newCheckin, $newCheckout, false);
            if (empty($rv['valid'])) {
                return ['ok' => false, 'available' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => implode(' ', (array)($rv['errors'] ?? ['Khoảng ngày vượt giới hạn cho phép.']))];
            }
        }

        $stDp = $db->prepare("
            SELECT dp.*, k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
            FROM   DATPHONG dp
            JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE  dp.Ma_Dat_Phong = :id
            LIMIT  1
        ");
        $stDp->execute([':id' => $bookingId]);
        $dp = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            return ['ok' => false, 'available' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $curStatus = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
        if (!in_array($curStatus, ['cho_xac_nhan', 'da_xac_nhan'], true)) {
            return ['ok' => false, 'available' => false, 'http_status' => 409, 'reason' => 'cannot_change_date', 'message' => "Không thể đổi ngày cho đơn ở trạng thái '{$curStatus}'."];
        }

        $oldCheckin  = substr((string)$dp['Ngay_Nhan_Phong'], 0, 10);
        $oldCheckout = substr((string)$dp['Ngay_Tra_Phong'], 0, 10);
        if ($oldCheckin === $newCheckin && $oldCheckout === $newCheckout) {
            return ['ok' => false, 'available' => false, 'http_status' => 409, 'reason' => 'same_dates', 'message' => 'Khoảng ngày mới trùng với ngày lưu trú hiện tại.'];
        }

        $roomLines = boOpsGetBookingRoomLines($db, $bookingId, false);
        if (empty($roomLines)) {
            return ['ok' => false, 'available' => false, 'http_status' => 400, 'reason' => 'missing_room', 'message' => 'Đơn đặt phòng thiếu thông tin hạng phòng.'];
        }

        // 1. Tính lại giá toàn bộ các dòng phòng & tổng thanh toán mới
        $pricing = boCalculateBookingDateChangePricing($db, $dp, $roomLines, $newCheckin, $newCheckout);
        if (empty($pricing['ok'])) {
            return [
                'ok'          => false,
                'available'   => false,
                'http_status' => 400,
                'reason'      => (string)($pricing['reason'] ?? 'missing_price'),
                'message'     => (string)($pricing['message'] ?? 'Khoảng ngày mới chưa đủ lịch giá hợp lệ.'),
            ];
        }

        // 2. Kiểm tra tồn phòng thực tế PHONG_TON (chỉ đọc, cộng hoàn giả lập các đêm cũ đang thuộc chính đơn này)
        $oldStayDatesMap = array_flip(getStayDates($oldCheckin, $oldCheckout));
        $newStayDates    = getStayDates($newCheckin, $newCheckout);
        if (!function_exists('boCountActiveLateCheckoutRoomsByDates') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }
        $hasExplicitLc = function_exists('boBookingHasExplicitLateCheckout') && boBookingHasExplicitLateCheckout($db, $bookingId);

        $allAvailable     = true;
        $blockingReason   = 'ok';
        $blockingMessage  = 'Đủ phòng trống cho toàn bộ các hạng phòng trong khoảng ngày mới.';
        $blockingDate     = null;
        $blockingRoomName = null;
        $availPerRoom     = [];
        $lateCheckoutEval = null;

        $stPtLine = $db->prepare("
            SELECT pt.Ngay_Luu_Tru, pt.Tong_So_Phong, pt.So_Phong_Da_Dat,
                   COALESCE(pt.So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
                   pt.So_Phong_Con_Trong, pt.Dung_Ban,
                   lp.Trang_Thai AS LP_Trang_Thai, k.Trang_Thai AS KS_Trang_Thai
            FROM   PHONG_TON pt
            JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
            JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
            WHERE  pt.Ma_Loai_Phong = :rid
              AND  pt.Ngay_Luu_Tru >= :ci
              AND  pt.Ngay_Luu_Tru  < :co
              AND  lp.Trang_Thai    = 'active'
              AND  k.Trang_Thai     = 'active'
              AND  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') != 'legacy_seed')
            ORDER  BY pt.Ngay_Luu_Tru ASC
        ");

        foreach ($pricing['line_plans'] as $lp) {
            $rtId    = (int)$lp['rt_id'];
            $soPhong = max(1, (int)$lp['so_phong']);
            $rtName  = (string)$lp['rt_name'];

            $stPtLine->execute([':rid' => $rtId, ':ci' => $newCheckin, ':co' => $newCheckout]);
            $ptRows = $stPtLine->fetchAll(PDO::FETCH_ASSOC);
            $ptMap  = [];
            foreach ($ptRows as $pr) {
                $dKey = (string)$pr['Ngay_Luu_Tru'];
                if (!isset($ptMap[$dKey])) {
                    $ptMap[$dKey] = $pr;
                } else {
                    $ptMap[$dKey]['Dung_Ban'] = max((int)$ptMap[$dKey]['Dung_Ban'], (int)$pr['Dung_Ban']);
                    $ptMap[$dKey]['So_Phong_Con_Trong'] = min((int)$ptMap[$dKey]['So_Phong_Con_Trong'], (int)$pr['So_Phong_Con_Trong']);
                }
            }

            $lcBatch = function_exists('boCountActiveLateCheckoutRoomsByDates')
                ? boCountActiveLateCheckoutRoomsByDates($db, $rtId, $newStayDates, $bookingId, false)
                : [];

            $lineAvail      = true;
            $lineMinAvail   = PHP_INT_MAX;
            $lineBlockDate  = null;
            $lineReason     = 'ok';
            $lineMsg        = 'Đủ phòng trống.';

            foreach ($newStayDates as $d) {
                $lcReserved = (int)($lcBatch[$d]['existing_late_checkout_rooms'] ?? 0);
                if (!isset($ptMap[$d])) {
                    $lineAvail    = false;
                    $lineMinAvail = 0;
                    if ($lineBlockDate === null) {
                        $lineBlockDate = $d;
                        $lineReason    = 'no_room';
                        $lineMsg       = $rtName . ': Chưa mở tồn phòng cho ngày ' . date('d/m/Y', strtotime($d)) . '.';
                    }
                    continue;
                }
                $row     = $ptMap[$d];
                $dungBan = (int)($row['Dung_Ban'] ?? 0);
                $tong    = max(0, (int)($row['Tong_So_Phong'] ?? 0));
                $daDat   = max(0, (int)($row['So_Phong_Da_Dat'] ?? 0));
                $baoTri  = max(0, (int)($row['So_Phong_Bao_Tri'] ?? 0));
                $conTrg  = max(0, (int)($row['So_Phong_Con_Trong'] ?? 0));
                $ownHeld = isset($oldStayDatesMap[$d]) ? $soPhong : 0;

                // Số phòng thực tế sau khi hoàn tạm phần đêm giao nhau của chính đơn này
                $adjDaDat   = max(0, $daDat - $ownHeld);
                $adjRaw     = ($dungBan === 1) ? 0 : max(0, min($tong - $adjDaDat - $baoTri, $conTrg + $ownHeld));
                $effAvail   = ($dungBan === 1) ? 0 : max(0, $adjRaw - $lcReserved);
                if ($effAvail < $lineMinAvail) {
                    $lineMinAvail = $effAvail;
                }
                if ($dungBan === 1) {
                    $lineAvail = false;
                    if ($lineBlockDate === null) {
                        $lineBlockDate = $d;
                        $lineReason    = 'no_room';
                        $lineMsg       = $rtName . ': Đang tạm dừng bán vào ngày ' . date('d/m/Y', strtotime($d)) . '.';
                    }
                } elseif ($adjRaw < $soPhong) {
                    $lineAvail = false;
                    if ($lineBlockDate === null) {
                        $lineBlockDate = $d;
                        $lineReason    = 'no_room';
                        $lineMsg       = $rtName . ': Ngày ' . date('d/m/Y', strtotime($d)) . ' chỉ còn ' . $adjRaw . ' phòng trống (cần ' . $soPhong . ' phòng).';
                    }
                } elseif ($effAvail < $soPhong) {
                    $lineAvail = false;
                    if ($lineBlockDate === null) {
                        $lineBlockDate = $d;
                        $lineReason    = 'late_checkout_turnover_reserved';
                        $lineMsg       = $rtName . ': Ngày ' . date('d/m/Y', strtotime($d)) . ' trùng quỹ phòng Trả phòng muộn 15:00 (#96).';
                    }
                }
            }

            if ($lineMinAvail === PHP_INT_MAX) {
                $lineMinAvail = 0;
            }

            // Kiểm tra năng lực Trả phòng muộn 15:00 (#96) trên ngày trả phòng mới nếu đơn có đăng ký dịch vụ này
            if ($lineAvail && $hasExplicitLc && function_exists('boEvaluateLateCheckoutAvailability')) {
                $rtIncLc = function_exists('boRoomTypeIncludesLateCheckout') && boRoomTypeIncludesLateCheckout($db, $rtId);
                if (!$rtIncLc) {
                    $lcEv = boEvaluateLateCheckoutAvailability($db, $rtId, $newCheckout, $soPhong, $bookingId, false);
                    $lateCheckoutEval = $lcEv;
                    if (empty($lcEv['available'])) {
                        $lineAvail     = false;
                        $lineBlockDate = $newCheckout;
                        $lineReason    = 'late_checkout_unavailable_for_dates';
                        $lineMsg       = $rtName . ': Không đủ quỹ phòng quay vòng cho dịch vụ Trả phòng muộn 15:00 (#96) vào ngày ' . date('d/m/Y', strtotime($newCheckout)) . '.';
                    }
                }
            }

            $availPerRoom[] = [
                'rt_id'         => $rtId,
                'rt_name'       => $rtName,
                'rooms_needed'  => $soPhong,
                'available'     => $lineAvail,
                'min_available' => $lineMinAvail,
                'blocking_date' => $lineBlockDate,
                'reason'        => $lineReason,
                'message'       => $lineMsg,
            ];

            if (!$lineAvail && $allAvailable) {
                $allAvailable     = false;
                $blockingReason   = $lineReason;
                $blockingMessage  = $lineMsg;
                $blockingDate     = $lineBlockDate;
                $blockingRoomName = $rtName;
            }
        }

        // 3. Tải khách lưu trú (KHACH_O) & dịch vụ đi kèm (DATPHONG_DICHVU) để bảo toàn snapshot minh bạch
        $guests = [];
        try {
            $stGu = $db->prepare('SELECT Ma_Khach_O, Ho_Ten, So_Giay_To, Quoc_Tich FROM KHACH_O WHERE Ma_Dat_Phong = :id ORDER BY Ma_Khach_O ASC');
            $stGu->execute([':id' => $bookingId]);
            $guests = $stGu->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $guErr) {
            $guests = [];
        }

        $services = [];
        try {
            $stDv = $db->prepare("
                SELECT dpdv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dpdv.So_Luong, dpdv.Don_Gia, dpdv.Thanh_Tien
                FROM   DATPHONG_DICHVU dpdv
                JOIN   DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                WHERE  dpdv.Ma_Dat_Phong = :id
                ORDER  BY dpdv.Ma_DP_Dich_Vu ASC
            ");
            $stDv->execute([':id' => $bookingId]);
            $services = $stDv->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $dvErr) {
            $services = [];
        }

        $policy = boGetHotelDateChangePolicy($db, (int)$dp['Ma_Khach_San']);
        $snapshotRooms = [];
        foreach ($pricing['line_plans'] as $lp) {
            $snapshotRooms[] = [
                'ma_dat_phong_phong' => (int)$lp['dpp_id'],
                'ma_loai_phong'      => (int)$lp['rt_id'],
                'ten_loai_phong'     => (string)$lp['rt_name'],
                'so_luong_phong'     => (int)$lp['so_phong'],
                'so_nguoi_lon'       => (int)($lp['so_nguoi_lon'] ?? 1),
                'so_tre_em'          => (int)($lp['so_tre_em'] ?? 0),
                'gia_moi_dem_cu'     => (float)($lp['old_gia_moi_dem'] ?? 0),
                'thanh_tien_cu'      => (float)($lp['old_thanh_tien'] ?? 0),
                'gia_moi_dem_moi'    => (float)$lp['avg_nightly_price'],
                'thanh_tien_moi'     => (float)$lp['line_total'],
                'nightly_breakdown'  => array_map(static fn(array $n): array => [
                    'ngay' => (string)($n['ngay'] ?? ''),
                    'gia'  => (float)($n['gia_thuc_te'] ?? 0),
                ], (array)($lp['nightly_breakdown'] ?? [])),
            ];
        }

        $snapshotPayload = [
            'room_lines'   => $snapshotRooms,
            'guests_count' => count($guests),
            'services'     => array_map(static fn(array $s): array => [
                'ma_dich_vu'  => (int)($s['Ma_Dich_Vu'] ?? 0),
                'ten_dich_vu' => (string)($s['Ten_Dich_Vu'] ?? ''),
                'so_luong'    => (int)($s['So_Luong'] ?? 1),
                'thanh_tien'  => (float)($s['Thanh_Tien'] ?? 0),
            ], $services),
        ];

        return [
            'ok'                 => $allAvailable,
            'available'          => $allAvailable,
            'http_status'        => $allAvailable ? 200 : 409,
            'reason'             => $allAvailable ? 'ok' : $blockingReason,
            'message'            => $blockingMessage,
            'policy'             => $policy,
            'booking'            => [
                'id'             => $bookingId,
                'code'           => (string)$dp['Ma_Don_Dat_Phong'],
                'hotel_id'       => (int)$dp['Ma_Khach_San'],
                'hotel_name'     => (string)$dp['Ten_Khach_San'],
                'status'         => $curStatus,
                'payment_status' => (string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'),
                'old_checkin'    => $oldCheckin,
                'old_checkout'   => $oldCheckout,
                'old_nights'     => max(1, (int)($dp['So_Dem'] ?? 1)),
            ],
            'new_checkin'        => $newCheckin,
            'new_checkout'       => $newCheckout,
            'new_nights'         => (int)$pricing['so_dem_moi'],
            'room_lines'         => $pricing['line_plans'],
            'guests'             => $guests,
            'services'           => $services,
            'pricing'            => $pricing,
            'availability'       => [
                'available'     => $allAvailable,
                'blocking_date' => $blockingDate,
                'blocking_room' => $blockingRoomName,
                'reason'        => $blockingReason,
                'message'       => $blockingMessage,
                'per_room'      => $availPerRoom,
            ],
            'late_checkout_eval' => $lateCheckoutEval,
            'snapshot_phong'     => $snapshotPayload,
        ];
    }
}

if (!function_exists('boDispatchDateChangeNotificationEmail')) {
    /**
     * [BC174 WR-POST-006] Đưa email thông báo luồng đổi ngày Mode B vào hàng đợi bất đồng bộ (hoặc facade mail-functions.php).
     * Bất biến: TUYỆT ĐỐI không chạy khi $db->inTransaction() đang mở; mọi lỗi email đều được bọc try/catch.
     *
     * @param array<string, mixed> $extraContext
     */
    function boDispatchDateChangeNotificationEmail(
        PDO $db,
        int $bookingId,
        string $eventType,
        int $requestId,
        array $extraContext = [],
        bool $notifyPartner = false
    ): void {
        if ($bookingId <= 0 || $requestId <= 0 || $db->inTransaction()) {
            return;
        }
        try {
            if (!function_exists('boEnqueueEmail') && is_file(__DIR__ . '/email-queue-functions.php')) {
                require_once __DIR__ . '/email-queue-functions.php';
            }
            if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                require_once __DIR__ . '/mail-functions.php';
            }

            $dedupSuffix = 'req_' . $requestId;

            // 1. Ưu tiên gọi facade chuẩn của Track 1 (w2-email-queue) nếu đã hỗ trợ đủ 6 tham số $extraContext
            $customerSentViaFacade = false;
            if (function_exists('sendBookingConfirmationEmail')) {
                $rfCust = new ReflectionFunction('sendBookingConfirmationEmail');
                if ($rfCust->getNumberOfParameters() >= 6) {
                    sendBookingConfirmationEmail($db, $bookingId, $eventType, $dedupSuffix, null, $extraContext);
                    $customerSentViaFacade = true;
                }
            }
            $partnerSentViaFacade = false;
            if ($notifyPartner && function_exists('sendPartnerBookingNotificationEmail')) {
                $rfPart = new ReflectionFunction('sendPartnerBookingNotificationEmail');
                if ($rfPart->getNumberOfParameters() >= 6) {
                    $partnerEvent = ($eventType === 'reschedule_approved') ? 'booking_rescheduled' : $eventType;
                    sendPartnerBookingNotificationEmail($db, $bookingId, $partnerEvent, $dedupSuffix, null, $extraContext);
                    $partnerSentViaFacade = true;
                }
            }

            // 2. Fallback trực tiếp vào boEnqueueEmail() khi boEnqueueEmail tồn tại nhưng facade chưa có 6 tham số
            if ((!$customerSentViaFacade || ($notifyPartner && !$partnerSentViaFacade)) && function_exists('boEnqueueEmail')) {
                $stInfo = $db->prepare("
                    SELECT dp.Ma_Don_Dat_Phong, dp.Ten_Nguoi_Lien_He, dp.Email_Lien_He,
                           k.Ten_Khach_San, dt.Ten_Doi_Tac, nd.Email AS Email_Doi_Tac, nd.Ho_Ten AS Ten_Dai_Dien
                    FROM   DATPHONG dp
                    JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                    LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
                    LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dt.Ma_Nguoi_Dung AND nd.Trang_Thai = 'active'
                    WHERE  dp.Ma_Dat_Phong = :bid
                    LIMIT  1
                ");
                $stInfo->execute([':bid' => $bookingId]);
                $info = $stInfo->fetch(PDO::FETCH_ASSOC);
                if ($info) {
                    $esc   = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
                    $maDon = (string)$info['Ma_Don_Dat_Phong'];
                    $tenKs = (string)$info['Ten_Khach_San'];
                    $oldCi = (string)($extraContext['old_checkin'] ?? '');
                    $oldCo = (string)($extraContext['old_checkout'] ?? '');
                    $newCi = (string)($extraContext['new_checkin'] ?? '');
                    $newCo = (string)($extraContext['new_checkout'] ?? '');
                    $diff  = (float)($extraContext['price_diff'] ?? 0);
                    $rsn   = trim((string)($extraContext['reason'] ?? ''));

                    if (!$customerSentViaFacade && !empty($info['Email_Lien_He'])) {
                        $subjMap = [
                            'reschedule_requested' => "[BookingOne] Đã tiếp nhận yêu cầu đổi ngày #{$requestId} – Đơn {$maDon}",
                            'reschedule_approved'  => "[BookingOne] Yêu cầu đổi ngày #{$requestId} đã được duyệt – Đơn {$maDon}",
                            'reschedule_rejected'  => "[BookingOne] Yêu cầu đổi ngày #{$requestId} chưa được chấp thuận – Đơn {$maDon}",
                            'reschedule_expired'   => "[BookingOne] Yêu cầu đổi ngày #{$requestId} đã hết hạn – Đơn {$maDon}",
                        ];
                        $subj = $subjMap[$eventType] ?? "[BookingOne] Cập nhật yêu cầu đổi ngày #{$requestId} – Đơn {$maDon}";
                        $text = "BookingOne – Cập nhật yêu cầu đổi ngày #{$requestId} cho đơn {$maDon} tại {$tenKs}.\n"
                            . "Lịch cũ: {$oldCi} -> {$oldCo}\nLịch đề xuất: {$newCi} -> {$newCo}\n"
                            . "Chênh lệch: " . number_format($diff, 0, ',', '.') . " VND"
                            . ($rsn !== '' ? ("\nGhi chú: {$rsn}") : '');
                        $html = '<div style="font-family:Arial,sans-serif;max-width:580px;padding:18px;border:1px solid #e2e8f0;border-radius:10px">'
                            . '<h3 style="color:#0194f3;margin-top:0">' . $esc($subj) . '</h3>'
                            . '<p>Đơn đặt phòng <strong>' . $esc($maDon) . '</strong> tại <strong>' . $esc($tenKs) . '</strong>.</p>'
                            . '<p>Lịch cũ: <strong>' . $esc($oldCi) . ' &rarr; ' . $esc($oldCo) . '</strong><br>'
                            . 'Lịch đề xuất: <strong>' . $esc($newCi) . ' &rarr; ' . $esc($newCo) . '</strong><br>'
                            . 'Chênh lệch tiền: <strong>' . $esc(number_format($diff, 0, ',', '.')) . ' ₫</strong></p>'
                            . ($rsn !== '' ? ('<p>Ghi chú: ' . $esc($rsn) . '</p>') : '')
                            . '</div>';

                        boEnqueueEmail($db, [
                            'ma_dat_phong'     => $bookingId,
                            'loai_email'       => $eventType,
                            'khoa_chong_trung' => $eventType . ':' . $bookingId . ':' . $dedupSuffix,
                            'email_nhan'       => (string)$info['Email_Lien_He'],
                            'to_name'          => (string)($info['Ten_Nguoi_Lien_He'] ?? 'Khách hàng'),
                            'tieu_de'          => $subj,
                            'html_body'        => $html,
                            'text_body'        => $text,
                            'uu_tien'          => 20,
                            'category'         => 'reschedule',
                            'meta'             => $extraContext,
                        ]);
                    }

                    if ($notifyPartner && !$partnerSentViaFacade && !empty($info['Email_Doi_Tac'])) {
                        $pType = ($eventType === 'reschedule_requested') ? 'partner_reschedule_requested' : 'partner_booking_rescheduled';
                        $pSubj = ($eventType === 'reschedule_requested')
                            ? "[BookingOne Đối tác] Yêu cầu đổi ngày mới #{$requestId} cần xét duyệt – Đơn {$maDon}"
                            : "[BookingOne Đối tác] Đã duyệt đổi ngày #{$requestId} – Đơn {$maDon}";
                        $pText = "Khách sạn {$tenKs} – Yêu cầu đổi ngày #{$requestId} cho đơn {$maDon}: {$oldCi} -> {$oldCo} sang {$newCi} -> {$newCo}.";
                        $pHtml = '<div style="font-family:Arial,sans-serif;max-width:580px;padding:18px;border:1px solid #e2e8f0;border-radius:10px">'
                            . '<h3 style="color:#0194f3;margin-top:0">' . $esc($pSubj) . '</h3>'
                            . '<p>' . $esc($pText) . '</p></div>';

                        boEnqueueEmail($db, [
                            'ma_dat_phong'     => $bookingId,
                            'loai_email'       => $pType,
                            'khoa_chong_trung' => $pType . ':' . $bookingId . ':' . $dedupSuffix,
                            'email_nhan'       => (string)$info['Email_Doi_Tac'],
                            'to_name'          => (string)($info['Ten_Dai_Dien'] ?: ($info['Ten_Doi_Tac'] ?? 'Đối tác')),
                            'tieu_de'          => $pSubj,
                            'html_body'        => $pHtml,
                            'text_body'        => $pText,
                            'uu_tien'          => 25,
                            'category'         => 'reschedule_partner',
                            'meta'             => $extraContext,
                        ]);
                    }
                }
            } elseif (!$customerSentViaFacade && $eventType === 'reschedule_approved' && function_exists('sendBookingConfirmationEmail')) {
                // Dự phòng khi Track 1 chưa bật boEnqueueEmail: gửi mail booking_rescheduled chuẩn
                sendBookingConfirmationEmail($db, $bookingId, 'booking_rescheduled', $dedupSuffix);
                if ($notifyPartner && function_exists('sendPartnerBookingNotificationEmail')) {
                    sendPartnerBookingNotificationEmail($db, $bookingId, 'booking_rescheduled', $dedupSuffix);
                }
            }
        } catch (Throwable $mailErr) {
            error_log('[WR-POST-006] boDispatchDateChangeNotificationEmail error: ' . $mailErr->getMessage());
        }
    }
}

if (!function_exists('boSubmitDateChangeRequest')) {
    /**
     * [BC174 WR-POST-006 / Mode B] Khách hàng gửi yêu cầu đổi ngày cần HotelAdmin xác nhận (Nhom9 Section 5.12).
     *
     * Bất biến:
     * - INV-01: TUYỆT ĐỐI KHÔNG sửa ngày/tổng tiền trên DATPHONG và KHÔNG trừ/tăng PHONG_TON trước khi được duyệt.
     * - INV-02: Chặn trùng yêu cầu cho_duyet trên cùng Ma_Dat_Phong (khóa DATPHONG FOR UPDATE).
     * - Hỗ trợ đơn 1 hạng phòng & đa hạng phòng, lưu Snapshot_Phong_Json + đầy đủ cột tài chính + Da_Ap_Dung_Chenh_Lech=0.
     * - Hỗ trợ nested transaction (SAVEPOINT) cho kiểm thử rollback 0 rác CSDL.
     */
    function boSubmitDateChangeRequest(
        PDO $db,
        int $bookingId,
        int $userId,
        string $newCheckin,
        string $newCheckout,
        string $reason = ''
    ): array {
        if ($bookingId <= 0 || $userId <= 0) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Thông tin đơn đặt phòng không hợp lệ.'];
        }
        $newCheckin  = trim($newCheckin);
        $newCheckout = trim($newCheckout);
        if (!validateStrictYmdDate($newCheckin) || !validateStrictYmdDate($newCheckout) || $newCheckout <= $newCheckin || $newCheckin < date('Y-m-d')) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Khoảng ngày nhận/trả phòng mới không hợp lệ.'];
        }
        if (!function_exists('boValidateStayDateRange') && is_file(__DIR__ . '/datetime-functions.php')) {
            require_once __DIR__ . '/datetime-functions.php';
        }
        if (function_exists('boValidateStayDateRange')) {
            $rv = boValidateStayDateRange($newCheckin, $newCheckout, false);
            if (empty($rv['valid'])) {
                return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => implode(' ', (array)($rv['errors'] ?? ['Khoảng ngày vượt giới hạn cho phép.']))];
            }
        }

        $reason = trim($reason);
        if ($reason === '') {
            $reason = 'Khách hàng gửi yêu cầu thay đổi ngày lưu trú';
        }
        $reason = mb_substr($reason, 0, 1000, 'UTF-8');

        $startedTx    = false;
        $useSavepoint = false;
        $spName       = 'bo_submit_ycdn_' . $bookingId;
        $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
                $startedTx = false;
            } elseif ($useSavepoint && $db->inTransaction()) {
                try {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                    $db->exec('RELEASE SAVEPOINT ' . $spName);
                } catch (Throwable $spErr) {
                }
                $useSavepoint = false;
            }
        };

        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $startedTx = true;
            } else {
                $db->exec('SAVEPOINT ' . $spName);
                $useSavepoint = true;
            }

            // Khóa DATPHONG FOR UPDATE để chống gửi 2 yêu cầu cho_duyet song song trên cùng 1 đơn (INV-02)
            $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
            $stDp->execute([':bid' => $bookingId]);
            $dp = $stDp->fetch(PDO::FETCH_ASSOC);
            if (!$dp) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
            }
            if ((int)($dp['Ma_Nguoi_Dung'] ?? 0) !== $userId) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền gửi yêu cầu đổi ngày cho đơn đặt phòng này.'];
            }

            $curStatus = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
            if (!in_array($curStatus, ['cho_xac_nhan', 'da_xac_nhan'], true)) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'cannot_change_date', 'message' => "Không thể gửi yêu cầu đổi ngày cho đơn ở trạng thái '{$curStatus}'."];
            }

            $oldCheckin  = substr((string)$dp['Ngay_Nhan_Phong'], 0, 10);
            $oldCheckout = substr((string)$dp['Ngay_Tra_Phong'], 0, 10);
            if ($oldCheckin === $newCheckin && $oldCheckout === $newCheckout) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'same_dates', 'message' => 'Khoảng ngày mới trùng với ngày lưu trú hiện tại.'];
            }

            // Tự động đánh dấu hết hạn những yêu cầu cho_duyet đã quá Han_Xu_Ly trên đơn này (lazy expiry)
            $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai    = 'het_han',
                    Vai_Tro_Xu_Ly = 'system',
                    Ly_Do_Xu_Ly   = 'Tự động hết hạn do quá thời hạn khách sạn xét duyệt',
                    Ngay_Xu_Ly    = NOW(),
                    Ngay_Cap_Nhat = NOW()
                WHERE Ma_Dat_Phong = :bid
                  AND Trang_Thai   = 'cho_duyet'
                  AND Han_Xu_Ly    < NOW()
            ")->execute([':bid' => $bookingId]);

            // Chặn tuyệt đối gửi trùng khi vẫn còn yêu cầu cho_duyet còn hạn
            $stDup = $db->prepare("
                SELECT Ma_Yeu_Cau_Doi_Ngay
                FROM   YEU_CAU_DOI_NGAY
                WHERE  Ma_Dat_Phong = :bid
                  AND  Trang_Thai   = 'cho_duyet'
                LIMIT  1
                FOR UPDATE
            ");
            $stDup->execute([':bid' => $bookingId]);
            $existingPendingId = (int)$stDup->fetchColumn();
            if ($existingPendingId > 0) {
                $rollbackStep();
                return [
                    'success'             => false,
                    'http_status'         => 409,
                    'reason'              => 'duplicate_pending_request',
                    'existing_request_id' => $existingPendingId,
                    'message'             => 'Đơn đặt phòng này đang có yêu cầu đổi ngày #' . $existingPendingId . ' chờ khách sạn xét duyệt. Vui lòng chờ phản hồi hoặc hủy yêu cầu cũ trước khi gửi yêu cầu mới.',
                ];
            }

            // Xem trước tồn phòng thực tế + định giá chi tiết cho TẤT CẢ các dòng phòng (0 thay đổi DATPHONG / PHONG_TON)
            $preview = boPreviewDateChangeForBooking($db, $bookingId, $newCheckin, $newCheckout);
            if (empty($preview['ok']) || empty($preview['available'])) {
                $rollbackStep();
                return [
                    'success'      => false,
                    'http_status'  => (int)($preview['http_status'] ?? 409),
                    'reason'       => (string)($preview['reason'] ?? 'no_room'),
                    'availability' => $preview['availability'] ?? null,
                    'message'      => (string)($preview['message'] ?? 'Không đủ phòng trống hoặc thiếu lịch giá cho khoảng ngày mới.'),
                ];
            }

            $hotelId  = (int)$dp['Ma_Khach_San'];
            $policy   = $preview['policy'] ?? boGetHotelDateChangePolicy($db, $hotelId);
            $slaHours = max(1, min(168, (int)($policy['sla_hours'] ?? 24)));
            $pr       = $preview['pricing'];
            $soDemCu  = max(1, (int)($dp['So_Dem'] ?? 1));
            $soDemMoi = max(1, (int)($pr['so_dem_moi'] ?? 1));

            $snapshotJson = json_encode($preview['snapshot_phong'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($snapshotJson) || $snapshotJson === '') {
                $snapshotJson = '{}';
            }

            $stIns = $db->prepare("
                INSERT INTO YEU_CAU_DOI_NGAY (
                    Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung,
                    Ngay_Nhan_Cu, Ngay_Tra_Cu, So_Dem_Cu,
                    Ngay_Nhan_Moi, Ngay_Tra_Moi, So_Dem_Moi,
                    Snapshot_Phong_Json,
                    Tien_Phong_Cu, Tien_Phong_Moi, Tien_Dich_Vu,
                    Thue_Phi_Cu, Thue_Phi_Moi, Ty_Le_Thue_Phi,
                    Giam_Gia_Ma_Cu, Giam_Gia_Ma_Moi,
                    Giam_Gia_Diem_Cu, Giam_Gia_Diem_Moi,
                    Tong_Tien_Cu, Tong_Tien_Moi, Chenh_Lech_Tien,
                    Da_Thanh_Toan_Luc_Gui, Con_Thieu_Sau_Doi, Tra_Du_Sau_Doi,
                    Trang_Thai, Han_Xu_Ly, Ly_Do_Khach,
                    Da_Ap_Dung_Chenh_Lech, Ngay_Tao, Ngay_Cap_Nhat
                ) VALUES (
                    :bid, :hid, :uid,
                    :ci_cu, :co_cu, :dem_cu,
                    :ci_moi, :co_moi, :dem_moi,
                    :snap_json,
                    :tp_cu, :tp_moi, :tdv,
                    :thue_cu, :thue_moi, :tax_pct,
                    :ggm_cu, :ggm_moi,
                    :ggd_cu, :ggd_moi,
                    :tong_cu, :tong_moi, :diff,
                    :paid_now, :con_thieu, :tra_du,
                    'cho_duyet', DATE_ADD(NOW(), INTERVAL {$slaHours} HOUR), :ly_do,
                    0, NOW(), NOW()
                )
            ");
            $stIns->execute([
                ':bid'       => $bookingId,
                ':hid'       => $hotelId,
                ':uid'       => $userId,
                ':ci_cu'     => $oldCheckin,
                ':co_cu'     => $oldCheckout,
                ':dem_cu'    => $soDemCu,
                ':ci_moi'    => $newCheckin,
                ':co_moi'    => $newCheckout,
                ':dem_moi'   => $soDemMoi,
                ':snap_json' => $snapshotJson,
                ':tp_cu'     => (float)$pr['tien_phong_cu'],
                ':tp_moi'    => (float)$pr['tien_phong_moi'],
                ':tdv'       => (float)$pr['tien_dich_vu'],
                ':thue_cu'   => (float)$pr['thue_phi_cu'],
                ':thue_moi'  => (float)$pr['thue_phi_moi'],
                ':tax_pct'   => (float)$pr['ty_le_thue_phi'],
                ':ggm_cu'    => (float)$pr['giam_gia_ma_cu'],
                ':ggm_moi'   => (float)$pr['giam_gia_ma_moi'],
                ':ggd_cu'    => (float)$pr['giam_gia_diem_cu'],
                ':ggd_moi'   => (float)$pr['giam_gia_diem_moi'],
                ':tong_cu'   => (float)$pr['tong_tien_cu'],
                ':tong_moi'  => (float)$pr['tong_tien_moi'],
                ':diff'      => (float)$pr['chenh_lech_tien'],
                ':paid_now'  => (float)$pr['net_paid'],
                ':con_thieu' => (float)$pr['con_thieu'],
                ':tra_du'    => (float)$pr['tra_du'],
                ':ly_do'     => $reason,
            ]);
            $requestId = (int)$db->lastInsertId();

            $stHan = $db->prepare('SELECT Han_Xu_Ly FROM YEU_CAU_DOI_NGAY WHERE Ma_Yeu_Cau_Doi_Ngay = :rid LIMIT 1');
            $stHan->execute([':rid' => $requestId]);
            $hanXuLy = (string)($stHan->fetchColumn() ?: date('Y-m-d H:i:s', time() + ($slaHours * 3600)));

            // Phát thông báo trong ứng dụng (nằm trong transaction/savepoint)
            $ciNewVn = date('d/m/Y', strtotime($newCheckin));
            $coNewVn = date('d/m/Y', strtotime($newCheckout));
            $diffVal = (float)$pr['chenh_lech_tien'];
            $diffTxt = $diffVal > 0.01
                ? ('+' . number_format($diffVal, 0, ',', '.') . ' ₫')
                : ($diffVal < -0.01 ? ('-' . number_format(abs($diffVal), 0, ',', '.') . ' ₫') : '0 ₫');

            boEmitInAppBookingAlert(
                $db,
                $bookingId,
                $hotelId,
                $userId,
                'Đã gửi yêu cầu đổi ngày #' . $requestId,
                'Đơn ' . (string)$dp['Ma_Don_Dat_Phong'] . ' đã gửi yêu cầu đổi ngày sang ' . $ciNewVn . ' → ' . $coNewVn
                    . ' (chênh lệch dự kiến ' . $diffTxt . '), đang chờ khách sạn xét duyệt trước ' . date('H:i d/m/Y', strtotime($hanXuLy)) . '.',
                'reschedule_requested',
                'operator',
                $userId
            );

            if ($startedTx) {
                $db->commit();
                $startedTx = false;
            } elseif ($useSavepoint) {
                $db->exec('RELEASE SAVEPOINT ' . $spName);
                $useSavepoint = false;
            }

            // Đưa email vào hàng đợi sau khi commit (bảo vệ !$db->inTransaction())
            boDispatchDateChangeNotificationEmail($db, $bookingId, 'reschedule_requested', $requestId, [
                'request_id'   => $requestId,
                'old_checkin'  => $oldCheckin,
                'old_checkout' => $oldCheckout,
                'new_checkin'  => $newCheckin,
                'new_checkout' => $newCheckout,
                'price_diff'   => $diffVal,
                'con_thieu'    => (float)$pr['con_thieu'],
                'reason'       => $reason,
                'han_xu_ly'    => $hanXuLy,
            ], true);

            return [
                'success'          => true,
                'http_status'      => 201,
                'mode'             => 'require_approval',
                'request_id'       => $requestId,
                'booking_id'       => $bookingId,
                'booking_code'     => (string)$dp['Ma_Don_Dat_Phong'],
                'status'           => 'cho_duyet',
                'sla_hours'        => $slaHours,
                'han_xu_ly'        => $hanXuLy,
                'old_checkin'      => $oldCheckin,
                'old_checkout'     => $oldCheckout,
                'new_checkin'      => $newCheckin,
                'new_checkout'     => $newCheckout,
                'old_total'        => (float)$pr['tong_tien_cu'],
                'new_total'        => (float)$pr['tong_tien_moi'],
                'price_diff'       => $diffVal,
                'con_thieu'        => (float)$pr['con_thieu'],
                'tra_du'           => (float)$pr['tra_du'],
                'pricing'          => $pr,
                'message'          => 'Đã gửi yêu cầu đổi ngày #' . $requestId . ' cho đơn ' . (string)$dp['Ma_Don_Dat_Phong']
                    . ' (' . $ciNewVn . ' → ' . $coNewVn . '). Khách sạn sẽ xét duyệt trong vòng ' . $slaHours . ' giờ; lịch lưu trú hiện tại vẫn được giữ nguyên cho đến khi được duyệt.',
            ];
        } catch (Throwable $e) {
            $rollbackStep();
            error_log('[WR-POST-006] boSubmitDateChangeRequest error: ' . $e->getMessage());
            return ['success' => false, 'http_status' => 500, 'reason' => 'failed', 'message' => 'Không thể gửi yêu cầu đổi ngày đặt phòng. Vui lòng thử lại.'];
        }
    }
}

if (!function_exists('boCancelDateChangeRequestByCustomer')) {
    /**
     * [BC174 WR-POST-006] Khách hàng tự hủy yêu cầu đổi ngày đang chờ duyệt (cho_duyet -> khach_huy).
     * Bất biến: kiểm tra chủ sở hữu, 0 thay đổi DATPHONG & PHONG_TON.
     */
    function boCancelDateChangeRequestByCustomer(PDO $db, int $requestId, int $userId, string $reason = ''): array
    {
        if ($requestId <= 0 || $userId <= 0) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid', 'message' => 'Mã yêu cầu đổi ngày không hợp lệ.'];
        }
        $reason = trim($reason);
        if ($reason === '') {
            $reason = 'Khách hàng chủ động hủy yêu cầu đổi ngày';
        }
        $reason = mb_substr($reason, 0, 500, 'UTF-8');

        $startedTx    = false;
        $useSavepoint = false;
        $spName       = 'bo_cancel_ycdn_' . $requestId;
        $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
                $startedTx = false;
            } elseif ($useSavepoint && $db->inTransaction()) {
                try {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                    $db->exec('RELEASE SAVEPOINT ' . $spName);
                } catch (Throwable $spErr) {
                }
                $useSavepoint = false;
            }
        };

        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $startedTx = true;
            } else {
                $db->exec('SAVEPOINT ' . $spName);
                $useSavepoint = true;
            }

            $stReq = $db->prepare('SELECT * FROM YEU_CAU_DOI_NGAY WHERE Ma_Yeu_Cau_Doi_Ngay = :rid LIMIT 1 FOR UPDATE');
            $stReq->execute([':rid' => $requestId]);
            $req = $stReq->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu đổi ngày #' . $requestId . '.'];
            }
            if ((int)($req['Ma_Nguoi_Dung'] ?? 0) !== $userId) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền hủy yêu cầu đổi ngày này.'];
            }
            if ((string)($req['Trang_Thai'] ?? '') !== 'cho_duyet') {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'not_pending', 'message' => 'Yêu cầu đổi ngày #' . $requestId . ' không còn ở trạng thái Chờ duyệt nên không thể hủy.'];
            }

            $stUpd = $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai     = 'khach_huy',
                    Ly_Do_Xu_Ly    = :reason,
                    Ma_Nguoi_Xu_Ly = :uid,
                    Vai_Tro_Xu_Ly  = 'customer',
                    Ngay_Xu_Ly     = NOW(),
                    Ngay_Cap_Nhat  = NOW()
                WHERE Ma_Yeu_Cau_Doi_Ngay = :rid
                  AND Trang_Thai          = 'cho_duyet'
            ");
            $stUpd->execute([
                ':reason' => $reason,
                ':uid'    => $userId,
                ':rid'    => $requestId,
            ]);
            if ($stUpd->rowCount() !== 1) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'not_pending', 'message' => 'Yêu cầu đổi ngày đã thay đổi trạng thái trước đó.'];
            }

            boEmitInAppBookingAlert(
                $db,
                (int)$req['Ma_Dat_Phong'],
                (int)$req['Ma_Khach_San'],
                $userId,
                'Đã hủy yêu cầu đổi ngày #' . $requestId,
                'Bạn đã hủy yêu cầu đổi ngày #' . $requestId . '. Lịch lưu trú ban đầu vẫn được giữ nguyên.',
                'reschedule_cancelled',
                'operator',
                $userId
            );

            if ($startedTx) {
                $db->commit();
                $startedTx = false;
            } elseif ($useSavepoint) {
                $db->exec('RELEASE SAVEPOINT ' . $spName);
                $useSavepoint = false;
            }

            return [
                'success'     => true,
                'http_status' => 200,
                'request_id'  => $requestId,
                'booking_id'  => (int)$req['Ma_Dat_Phong'],
                'status'      => 'khach_huy',
                'message'     => 'Đã hủy yêu cầu đổi ngày #' . $requestId . '. Lịch lưu trú hiện tại của đơn đặt phòng vẫn được giữ nguyên.',
            ];
        } catch (Throwable $e) {
            $rollbackStep();
            error_log('[WR-POST-006] boCancelDateChangeRequestByCustomer error: ' . $e->getMessage());
            return ['success' => false, 'http_status' => 500, 'reason' => 'failed', 'message' => 'Không thể hủy yêu cầu đổi ngày. Vui lòng thử lại.'];
        }
    }
}

if (!function_exists('boCancelDateChangeRequest')) {
    function boCancelDateChangeRequest(PDO $db, int $requestId, int $userId, string $reason = ''): array
    {
        return boCancelDateChangeRequestByCustomer($db, $requestId, $userId, $reason);
    }
}

if (!function_exists('boApproveDateChangeRequest')) {
    /**
     * [BC174 WR-POST-006 / Mode B] Duyệt & áp dụng nguyên tử yêu cầu đổi ngày (cho_duyet -> da_duyet).
     *
     * Bất biến bắt buộc:
     * - RBAC: HotelAdmin (đúng phạm vi khách sạn), Operator, Admin Tổng / Super Admin.
     * - INV-03: Khóa PHONG_TON tất cả hạng phòng trên miền hợp nhất [min(old,new)..max(old,new)]
     *           theo ORDER BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE TRƯỚC khi khóa YEU_CAU_DOI_NGAY & DATPHONG.
     * - INV-04: Tái kiểm định live tồn phòng, Trả phòng muộn #96, giá GIA_PHONG từng đêm, thuế DOITAC, mã giảm giá & điểm thưởng.
     * - INV-05: Conditional UPDATE (Trang_Thai='cho_duyet' AND Da_Ap_Dung_Chenh_Lech=0) + rowCount()===1 ->
     *           TUYỆT ĐỐI không bao giờ áp dụng chênh lệch hay dịch chuyển kho 2 lần!
     * - INV-06: TUYỆT ĐỐI không tự đánh dấu đã thanh toán khi Chenh_Lech_Tien > 0; mở lại CTA VNPAY Sandbox thanh toán phần thiếu,
     *           hoặc tạo/cập nhật HOANTIEN (giam_gia_doi_ngay, cho_xu_ly) nếu khách trả dư.
     * - INV-09: Ghi LICH_SU_HO_TRO_DON, đồng bộ HOA_HONG_DON, phát in-app alert & đưa email vào hàng đợi sau commit.
     *
     * @param int[]|null $allowedHotelIds
     */
    function boApproveDateChangeRequest(
        PDO $db,
        int $requestId,
        int $actorId,
        string $actorRole,
        string $note = '',
        ?array $allowedHotelIds = null
    ): array {
        if ($requestId <= 0 || $actorId <= 0) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Mã yêu cầu đổi ngày không hợp lệ.'];
        }
        if (!in_array($actorRole, ['hotel_admin', 'doi_tac', 'operator', 'admin', 'super_admin'], true)) {
            return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền xét duyệt yêu cầu đổi ngày lưu trú.'];
        }

        if (!function_exists('boAssertLateCheckoutCapacityWithLock') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }
        if (!function_exists('boValidateStayDateRange') && is_file(__DIR__ . '/datetime-functions.php')) {
            require_once __DIR__ . '/datetime-functions.php';
        }

        $note         = trim($note);
        $startedTx    = false;
        $useSavepoint = false;
        $spName       = 'bo_approve_ycdn_' . $requestId;
        $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
                $startedTx = false;
            } elseif ($useSavepoint && $db->inTransaction()) {
                try {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                    $db->exec('RELEASE SAVEPOINT ' . $spName);
                } catch (Throwable $spErr) {
                }
                $useSavepoint = false;
            }
        };

        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $startedTx = true;
            } else {
                $db->exec('SAVEPOINT ' . $spName);
                $useSavepoint = true;
            }

            // Pre-read không khóa để kiểm tra tồn tại, phạm vi KS và khóa Level 1 (PHONG_TON sắp xếp chuẩn)
            $stPre = $db->prepare('SELECT Ma_Yeu_Cau_Doi_Ngay, Ma_Dat_Phong, Ma_Khach_San, Ngay_Nhan_Moi, Ngay_Tra_Moi, Trang_Thai, Da_Ap_Dung_Chenh_Lech FROM YEU_CAU_DOI_NGAY WHERE Ma_Yeu_Cau_Doi_Ngay = :rid LIMIT 1');
            $stPre->execute([':rid' => $requestId]);
            $preReq = $stPre->fetch(PDO::FETCH_ASSOC);
            if (!$preReq) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu đổi ngày #' . $requestId . '.'];
            }

            $preBid = (int)$preReq['Ma_Dat_Phong'];
            $preHid = (int)$preReq['Ma_Khach_San'];

            if ($allowedHotelIds !== null) {
                $cleanAllowed = array_map('intval', $allowedHotelIds);
                if (!in_array($preHid, $cleanAllowed, true)) {
                    $rollbackStep();
                    return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden_hotel_scope', 'message' => 'Bạn không có quyền duyệt yêu cầu đổi ngày của khách sạn này.'];
                }
            } elseif (in_array($actorRole, ['hotel_admin', 'doi_tac'], true)) {
                if (!function_exists('userCanManageHotel') && is_file(__DIR__ . '/hotel-management-functions.php')) {
                    require_once __DIR__ . '/hotel-management-functions.php';
                }
                if (!function_exists('userCanManageHotel')) {
                    $rollbackStep();
                    return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden_hotel_scope', 'message' => 'Không thể xác minh phạm vi khách sạn của đối tác.'];
                }
                $perm = userCanManageHotel($db, $actorId, $actorRole, $preHid);
                if (empty($perm['allowed'])) {
                    $rollbackStep();
                    return ['success' => false, 'http_status' => (int)($perm['http_status'] ?? 403), 'reason' => 'forbidden_hotel_scope', 'message' => (string)($perm['message'] ?? 'Không có quyền quản lý khách sạn này.')];
                }
            }

            // INV-03: Khóa Level 1 (PHONG_TON hợp nhất cũ+mới cho TẤT CẢ loại phòng theo Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE)
            $stPreDp = $db->prepare('SELECT Ngay_Nhan_Phong, Ngay_Tra_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1');
            $stPreDp->execute([':bid' => $preBid]);
            $preDp = $stPreDp->fetch(PDO::FETCH_ASSOC);
            if ($preDp) {
                $stPreRids = $db->prepare('SELECT DISTINCT Ma_Loai_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :bid ORDER BY Ma_Loai_Phong ASC');
                $stPreRids->execute([':bid' => $preBid]);
                $preRoomTypeIds = array_map('intval', $stPreRids->fetchAll(PDO::FETCH_COLUMN));
                if (!empty($preRoomTypeIds)) {
                    $preOldCi = substr(trim((string)($preDp['Ngay_Nhan_Phong'] ?? '')), 0, 10);
                    $preOldCo = substr(trim((string)($preDp['Ngay_Tra_Phong'] ?? '')), 0, 10);
                    $preNewCi = substr(trim((string)($preReq['Ngay_Nhan_Moi'] ?? '')), 0, 10);
                    $preNewCo = substr(trim((string)($preReq['Ngay_Tra_Moi'] ?? '')), 0, 10);
                    $minLockD = min($preOldCi !== '' ? $preOldCi : $preNewCi, $preNewCi !== '' ? $preNewCi : $preOldCi);
                    $maxLockD = max($preOldCo !== '' ? $preOldCo : $preNewCo, $preNewCo !== '' ? $preNewCo : $preOldCo);
                    if ($minLockD !== '' && $maxLockD !== '') {
                        boOpsLockPhongTonSorted($db, $preRoomTypeIds, $minLockD, $maxLockD);
                    }
                }
            }

            // Level 2: Khóa YEU_CAU_DOI_NGAY FOR UPDATE + kiểm tra trạng thái & Da_Ap_Dung_Chenh_Lech=0
            $stReq = $db->prepare("
                SELECT *, (Han_Xu_Ly < NOW()) AS Is_Expired
                FROM   YEU_CAU_DOI_NGAY
                WHERE  Ma_Yeu_Cau_Doi_Ngay = :rid
                LIMIT  1
                FOR UPDATE
            ");
            $stReq->execute([':rid' => $requestId]);
            $reqRow = $stReq->fetch(PDO::FETCH_ASSOC);
            if (!$reqRow) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu đổi ngày #' . $requestId . '.'];
            }
            if ((string)$reqRow['Trang_Thai'] !== 'cho_duyet' || (int)($reqRow['Da_Ap_Dung_Chenh_Lech'] ?? 0) !== 0) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'already_processed',
                    'message'     => 'Yêu cầu đổi ngày #' . $requestId . ' đã được xử lý hoặc áp dụng chênh lệch trước đó (chống áp dụng trùng).',
                ];
            }

            // Lazy expiry check: nếu đã quá Han_Xu_Ly -> đóng về het_han (0 tác động DATPHONG/PHONG_TON)
            if ((int)($reqRow['Is_Expired'] ?? 0) === 1) {
                $db->prepare("
                    UPDATE YEU_CAU_DOI_NGAY
                    SET Trang_Thai    = 'het_han',
                        Vai_Tro_Xu_Ly = 'system',
                        Ly_Do_Xu_Ly   = 'Yêu cầu tự động hết hạn do quá thời hạn xét duyệt',
                        Ngay_Xu_Ly    = NOW(),
                        Ngay_Cap_Nhat = NOW()
                    WHERE Ma_Yeu_Cau_Doi_Ngay = :rid
                      AND Trang_Thai          = 'cho_duyet'
                ")->execute([':rid' => $requestId]);
                if ($startedTx) {
                    $db->commit();
                    $startedTx = false;
                } elseif ($useSavepoint) {
                    $db->exec('RELEASE SAVEPOINT ' . $spName);
                    $useSavepoint = false;
                }
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'request_expired',
                    'expired'     => true,
                    'message'     => 'Yêu cầu đổi ngày #' . $requestId . ' đã quá hạn xét duyệt và tự động chuyển sang trạng thái Hết hạn.',
                ];
            }

            // Level 3: Khóa DATPHONG & toàn bộ DATPHONG_PHONG (ORDER BY Ma_Loai_Phong ASC)
            $bookingId   = (int)$reqRow['Ma_Dat_Phong'];
            $newCheckin  = substr(trim((string)$reqRow['Ngay_Nhan_Moi']), 0, 10);
            $newCheckout = substr(trim((string)$reqRow['Ngay_Tra_Moi']), 0, 10);

            $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
            $stDp->execute([':bid' => $bookingId]);
            $dp = $stDp->fetch(PDO::FETCH_ASSOC);
            if (!$dp) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy đơn đặt phòng #' . $bookingId . '.'];
            }

            $curStatus = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
            if (!in_array($curStatus, ['cho_xac_nhan', 'da_xac_nhan'], true)) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'invalid_booking_status', 'message' => 'Đơn #' . $bookingId . ' không còn ở trạng thái Chờ xác nhận / Đã xác nhận để duyệt đổi ngày.'];
            }

            if (!validateStrictYmdDate($newCheckin) || !validateStrictYmdDate($newCheckout) || $newCheckout <= $newCheckin || $newCheckin < date('Y-m-d')) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'invalid_date_range', 'message' => 'Khoảng ngày đề xuất không còn hợp lệ (hoặc đã qua ngày nhận phòng).'];
            }

            $oldCheckin  = substr((string)$dp['Ngay_Nhan_Phong'], 0, 10);
            $oldCheckout = substr((string)$dp['Ngay_Tra_Phong'], 0, 10);
            if ($oldCheckin === $newCheckin && $oldCheckout === $newCheckout) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'same_dates', 'message' => 'Đơn đặt phòng hiện đã mang đúng khoảng ngày đề xuất.'];
            }

            $roomLines = boOpsGetBookingRoomLines($db, $bookingId, true);
            if (empty($roomLines)) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'missing_room', 'message' => 'Đơn #' . $bookingId . ' thiếu chi tiết hạng phòng.'];
            }

            // [BC178 PMS-BUG-04] Lock any assigned physical rooms (dang_gan / dang_o) and verify zero maintenance or overlap conflicts on new dates
            if (function_exists('boAssertAssignedPhysicalRoomsConflictFreeForDates')) {
                $physYcdnChk = boAssertAssignedPhysicalRoomsConflictFreeForDates($db, $bookingId, $newCheckin, $newCheckout);
                if (empty($physYcdnChk['ok'])) {
                    $rollbackStep();
                    return [
                        'success'     => false,
                        'http_status' => (int)($physYcdnChk['http_status'] ?? 409),
                        'reason'      => (string)($physYcdnChk['reason'] ?? 'physical_room_conflict'),
                        'message'     => (string)($physYcdnChk['message'] ?? 'Phòng vật lý đang gán cho đơn bị xung đột lịch trong khoảng ngày đề xuất.'),
                    ];
                }
            }

            // INV-04: Tái định giá live từ GIA_PHONG + thuế DOITAC + dịch vụ + mã giảm giá + điểm thưởng
            $pricing = boCalculateBookingDateChangePricing($db, $dp, $roomLines, $newCheckin, $newCheckout);
            if (empty($pricing['ok'])) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => (string)($pricing['reason'] ?? 'missing_price'),
                    'message'     => 'Không thể duyệt yêu cầu #' . $requestId . ': ' . (string)($pricing['message'] ?? 'Thiếu lịch giá phòng hợp lệ.'),
                ];
            }
            $linePlans = $pricing['line_plans'];

            // Dịch chuyển tồn kho nguyên tử PHONG_TON cho TẤT CẢ các dòng loại phòng (hoàn ngày cũ -> kiểm tra ngày mới -> trừ ngày mới)
            $wasConfirmedByHotel = ($curStatus !== 'cho_xac_nhan') || !empty($dp['Ma_Xac_Nhan_Khach_San']);
            foreach ($linePlans as $lp) {
                increaseInventory($db, (int)$lp['rt_id'], $oldCheckin, $oldCheckout, (int)$lp['so_phong'], $wasConfirmedByHotel);
            }
            foreach ($linePlans as $lp) {
                $availNew = checkRoomAvailability($db, (int)$lp['rt_id'], $newCheckin, $newCheckout, (int)$lp['so_phong'], true, $bookingId);
                if (empty($availNew['available'])) {
                    $rollbackStep();
                    $errCode = (($availNew['reason'] ?? '') === 'late_checkout_turnover_reserved')
                        ? 'late_checkout_turnover_reserved'
                        : 'no_room';
                    return [
                        'success'      => false,
                        'http_status'  => 409,
                        'reason'       => $errCode,
                        'availability' => $availNew,
                        'message'      => 'Không thể duyệt yêu cầu #' . $requestId . ': ' . (string)$lp['rt_name'] . ' không còn đủ tồn phòng trống cho khoảng ngày mới (' . (string)($availNew['message'] ?? 'hết phòng') . ').',
                    ];
                }
            }
            foreach ($linePlans as $lp) {
                if (!decreaseInventory($db, (int)$lp['rt_id'], $newCheckin, $newCheckout, (int)$lp['so_phong'], $bookingId)) {
                    $rollbackStep();
                    return [
                        'success'     => false,
                        'http_status' => 409,
                        'reason'      => 'no_room',
                        'message'     => 'Không thể trừ tồn phòng cho ' . (string)$lp['rt_name'] . ' trong khoảng ngày mới.',
                    ];
                }
                if ($wasConfirmedByHotel) {
                    confirmHeldInventory($db, (int)$lp['rt_id'], $newCheckin, $newCheckout, (int)$lp['so_phong']);
                }
            }

            // Kiểm định quỹ phòng Trả phòng muộn 15:00 (#96) trên ngày trả phòng mới cho TẤT CẢ loại phòng
            $hasExplicitLc = function_exists('boBookingHasExplicitLateCheckout') && boBookingHasExplicitLateCheckout($db, $bookingId);
            foreach ($linePlans as $lp) {
                $rtIncLc = function_exists('boRoomTypeIncludesLateCheckout') && boRoomTypeIncludesLateCheckout($db, (int)$lp['rt_id']);
                if ($hasExplicitLc && !$rtIncLc && function_exists('boAssertLateCheckoutCapacityWithLock')) {
                    $lcEval = boAssertLateCheckoutCapacityWithLock($db, (int)$lp['rt_id'], $newCheckout, (int)$lp['so_phong'], $bookingId);
                    if (empty($lcEval['ok'])) {
                        $rollbackStep();
                        return [
                            'success'     => false,
                            'http_status' => 409,
                            'reason'      => 'late_checkout_unavailable_for_dates',
                            'message'     => 'Không thể duyệt yêu cầu #' . $requestId . ': ' . (string)$lp['rt_name'] . ' không đủ quỹ phòng quay vòng cho dịch vụ Trả phòng muộn 15:00 (#96) vào ngày ' . date('d/m/Y', strtotime($newCheckout)) . '.',
                        ];
                    }
                }
            }

            $tienPhongMoi      = (float)$pricing['tien_phong_moi'];
            $thuePhiMoi        = (float)$pricing['thue_phi_moi'];
            $taxFeePct         = (float)$pricing['ty_le_thue_phi'];
            $soTienGiamMoi     = (float)$pricing['so_tien_giam_moi'];
            $couponAdjNote     = (string)$pricing['coupon_adj_note'];
            $oldTongTien       = (float)$pricing['tong_tien_cu'];
            $newTongTien       = (float)$pricing['tong_tien_moi'];
            $priceDiff         = (float)$pricing['chenh_lech_tien'];
            $confirmedPaid     = (float)$pricing['confirmed_paid'];
            $netPaid           = (float)$pricing['net_paid'];
            $conThieu          = (float)$pricing['con_thieu'];
            $traDu             = (float)$pricing['tra_du'];
            $soDemMoi          = (int)$pricing['so_dem_moi'];

            // Chốt snapshot phòng mới tại thời điểm duyệt
            $approvedSnapRooms = [];
            foreach ($linePlans as $lp) {
                $approvedSnapRooms[] = [
                    'ma_dat_phong_phong' => (int)$lp['dpp_id'],
                    'ma_loai_phong'      => (int)$lp['rt_id'],
                    'ten_loai_phong'     => (string)$lp['rt_name'],
                    'so_luong_phong'     => (int)$lp['so_phong'],
                    'so_nguoi_lon'       => (int)($lp['so_nguoi_lon'] ?? 1),
                    'so_tre_em'          => (int)($lp['so_tre_em'] ?? 0),
                    'gia_moi_dem_cu'     => (float)($lp['old_gia_moi_dem'] ?? 0),
                    'thanh_tien_cu'      => (float)($lp['old_thanh_tien'] ?? 0),
                    'gia_moi_dem_moi'    => (float)$lp['avg_nightly_price'],
                    'thanh_tien_moi'     => (float)$lp['line_total'],
                ];
            }
            $prevSnap = json_decode((string)($reqRow['Snapshot_Phong_Json'] ?? ''), true);
            $mergedSnap = is_array($prevSnap) ? $prevSnap : [];
            $mergedSnap['room_lines'] = $approvedSnapRooms;
            $mergedSnapJson = json_encode($mergedSnap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

            $approveNote = $note !== '' ? mb_substr($note, 0, 500, 'UTF-8') : 'Đã duyệt yêu cầu đổi ngày lưu trú';

            // INV-05: Chốt áp dụng duy nhất 1 lần (Da_Ap_Dung_Chenh_Lech = 0 -> 1 & Trang_Thai = 'cho_duyet' -> 'da_duyet')
            $stClaim = $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai            = 'da_duyet',
                    Da_Ap_Dung_Chenh_Lech = 1,
                    Ma_Nguoi_Xu_Ly        = :uid,
                    Vai_Tro_Xu_Ly         = :role,
                    Ly_Do_Xu_Ly           = :note,
                    Ngay_Xu_Ly            = NOW(),
                    Tien_Phong_Cu         = :tp_cu,
                    Tien_Phong_Moi        = :tp_moi,
                    Tien_Dich_Vu          = :tdv,
                    Thue_Phi_Cu           = :thue_cu,
                    Thue_Phi_Moi          = :thue_moi,
                    Ty_Le_Thue_Phi        = :tax_pct,
                    Giam_Gia_Ma_Cu        = :ggm_cu,
                    Giam_Gia_Ma_Moi       = :ggm_moi,
                    Giam_Gia_Diem_Cu      = :ggd_cu,
                    Giam_Gia_Diem_Moi     = :ggd_moi,
                    Tong_Tien_Cu          = :tong_cu,
                    Tong_Tien_Moi         = :tong_moi,
                    Chenh_Lech_Tien       = :diff,
                    Con_Thieu_Sau_Doi     = :con_thieu,
                    Tra_Du_Sau_Doi        = :tra_du,
                    Snapshot_Phong_Json   = :snap_json,
                    Ngay_Cap_Nhat         = NOW()
                WHERE Ma_Yeu_Cau_Doi_Ngay  = :rid
                  AND Trang_Thai           = 'cho_duyet'
                  AND Da_Ap_Dung_Chenh_Lech = 0
            ");
            $stClaim->execute([
                ':uid'       => $actorId,
                ':role'      => $actorRole,
                ':note'      => $approveNote,
                ':tp_cu'     => (float)$pricing['tien_phong_cu'],
                ':tp_moi'    => $tienPhongMoi,
                ':tdv'       => (float)$pricing['tien_dich_vu'],
                ':thue_cu'   => (float)$pricing['thue_phi_cu'],
                ':thue_moi'  => $thuePhiMoi,
                ':tax_pct'   => $taxFeePct,
                ':ggm_cu'    => (float)$pricing['giam_gia_ma_cu'],
                ':ggm_moi'   => (float)$pricing['giam_gia_ma_moi'],
                ':ggd_cu'    => (float)$pricing['giam_gia_diem_cu'],
                ':ggd_moi'   => (float)$pricing['giam_gia_diem_moi'],
                ':tong_cu'   => $oldTongTien,
                ':tong_moi'  => $newTongTien,
                ':diff'      => $priceDiff,
                ':con_thieu' => $conThieu,
                ':tra_du'    => $traDu,
                ':snap_json' => $mergedSnapJson,
                ':rid'       => $requestId,
            ]);
            if ($stClaim->rowCount() !== 1) {
                $rollbackStep();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'already_applied',
                    'message'     => 'Yêu cầu đổi ngày #' . $requestId . ' đã được áp dụng chênh lệch trước đó (chống áp dụng trùng).',
                ];
            }

            // Cập nhật DATPHONG (ngày, số đêm, tạm tính, giảm giá, thuế, tổng tiền, mức cọc nếu chưa cọc)
            $hasThuePhiCol = array_key_exists('Thue_Phi', $dp);
            $updFields = [
                'Ngay_Nhan_Phong = :ci',
                'Ngay_Tra_Phong  = :co',
                'So_Dem          = :nd',
                'Tam_Tinh        = :tam',
                'So_Tien_Giam    = :giam',
                'Tong_Tien       = :tong',
                'Ngay_Cap_Nhat   = NOW()',
            ];
            $updParams = [
                ':ci'   => $newCheckin,
                ':co'   => $newCheckout,
                ':nd'   => $soDemMoi,
                ':tam'  => $tienPhongMoi,
                ':giam' => $soTienGiamMoi,
                ':tong' => $newTongTien,
                ':id'   => $bookingId,
            ];
            if ($hasThuePhiCol) {
                $updFields[]            = 'Thue_Phi = :thue_phi';
                $updParams[':thue_phi'] = $thuePhiMoi;
            }
            if ($confirmedPaid <= 0.01) {
                $depModeDp = (string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? '');
                $depPctDp  = isset($dp['Ty_Le_Coc_Ap_Dung']) && $dp['Ty_Le_Coc_Ap_Dung'] !== null ? (float)$dp['Ty_Le_Coc_Ap_Dung'] : null;
                if ($depModeDp === 'deposit_percent' && $depPctDp !== null && $depPctDp > 0) {
                    $updFields[]           = 'So_Tien_Can_Coc = :can_coc';
                    $updParams[':can_coc'] = round($newTongTien * ($depPctDp / 100.0));
                } elseif ($depModeDp === 'prepay_100') {
                    $updFields[]           = 'So_Tien_Can_Coc = :can_coc';
                    $updParams[':can_coc'] = $newTongTien;
                } elseif ($depModeDp === 'deposit_fixed' && isset($dp['So_Tien_Can_Coc']) && $dp['So_Tien_Can_Coc'] !== null) {
                    $updFields[]           = 'So_Tien_Can_Coc = :can_coc';
                    $updParams[':can_coc'] = min($newTongTien, max(0.0, (float)$dp['So_Tien_Can_Coc']));
                }
            }
            $db->prepare('UPDATE DATPHONG SET ' . implode(', ', $updFields) . ' WHERE Ma_Dat_Phong = :id')->execute($updParams);

            // INV-06: Đồng bộ trạng thái công nợ thực tế — TUYỆT ĐỐI KHÔNG tự đánh dấu đã thanh toán khi phát sinh tăng!
            $paymentStatusAfter = syncBookingPaymentStatusAfterAmountChange(
                $db,
                $bookingId,
                $newTongTien,
                (string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'),
                $curStatus
            );

            // Xử lý khoản trả dư (HOANTIEN giam_gia_doi_ngay, cho_xu_ly — không tự chi hoàn)
            $autoRefundId  = 0;
            $hasOpenRefund = false;
            if ($traDu <= 0.01) {
                $db->prepare("
                    UPDATE HOANTIEN
                    SET Trang_Thai  = 'tu_choi',
                        Ly_Do_Xu_Ly = 'Tự động hủy do duyệt đổi ngày mới làm hết khoản trả dư',
                        Ngay_Xu_Ly  = NOW()
                    WHERE Ma_Dat_Phong   = :id
                      AND Loai_Hoan_Tien = 'giam_gia_doi_ngay'
                      AND Trang_Thai     = 'cho_xu_ly'
                ")->execute([':id' => $bookingId]);
            } else {
                $stOpenHt = $db->prepare("SELECT Ma_Hoan_Tien, Loai_Hoan_Tien, Trang_Thai FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan') LIMIT 1 FOR UPDATE");
                $stOpenHt->execute([':id' => $bookingId]);
                $existingHt = $stOpenHt->fetch(PDO::FETCH_ASSOC);
                if ($existingHt) {
                    $hasOpenRefund = true;
                    $autoRefundId  = (int)$existingHt['Ma_Hoan_Tien'];
                    if (($existingHt['Loai_Hoan_Tien'] ?? '') === 'giam_gia_doi_ngay' && ($existingHt['Trang_Thai'] ?? '') === 'cho_xu_ly') {
                        $db->prepare('UPDATE HOANTIEN SET So_Tien_De_Nghi = :amt, So_Tien_Da_Thanh_Toan = :paid WHERE Ma_Hoan_Tien = :rid')
                           ->execute([':amt' => $traDu, ':paid' => $netPaid, ':rid' => $autoRefundId]);
                    }
                } else {
                    $reqUid = (int)($dp['Ma_Nguoi_Dung'] ?? 0) ?: $actorId;
                    $noteDiff = sprintf(
                        'Tự động tạo khi duyệt yêu cầu đổi ngày #%d (%s→%s sang %s→%s); tổng cũ %s đ → tổng mới %s đ; đã trả ròng %s đ; trả dư %s đ.',
                        $requestId,
                        $oldCheckin,
                        $oldCheckout,
                        $newCheckin,
                        $newCheckout,
                        number_format($oldTongTien, 0, ',', '.'),
                        number_format($newTongTien, 0, ',', '.'),
                        number_format($netPaid, 0, ',', '.'),
                        number_format($traDu, 0, ',', '.')
                    );
                    $db->prepare("
                        INSERT INTO HOANTIEN (
                            Ma_Dat_Phong, Ma_Nguoi_Yeu_Cau, So_Tien_Da_Thanh_Toan, So_Tien_De_Nghi,
                            So_Tien_Hoan_Thuc_Te, Ly_Do, Loai_Hoan_Tien, Phuong_Thuc, Ghi_Chu, Trang_Thai, Ngay_Yeu_Cau,
                            Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
                        ) VALUES (
                            :dp_id, :uid, :paid, :req_amt,
                            0.00, :ly_do, 'giam_gia_doi_ngay', 'chuyen_khoan', :ghi_chu, 'cho_xu_ly', NOW(),
                            :data_source, :data_env, :data_verify
                        )
                    ")->execute([
                        ':dp_id'       => $bookingId,
                        ':uid'         => $reqUid,
                        ':paid'        => $netPaid,
                        ':req_amt'     => $traDu,
                        ':ly_do'       => 'Hoàn tiền chênh lệch do đổi ngày đặt phòng',
                        ':ghi_chu'     => $noteDiff,
                        ':data_source' => currentTransactionSource(),
                        ':data_env'    => currentDataEnvironment(),
                        ':data_verify' => currentVerificationStatus(),
                    ]);
                    $autoRefundId = (int)$db->lastInsertId();
                }
            }

            // Cập nhật toàn bộ DATPHONG_PHONG và snapshot giá từng đêm DATPHONG_GIA_PHONG
            $stUpdDpp = $db->prepare('UPDATE DATPHONG_PHONG SET Gia_Moi_Dem = :g, Thanh_Tien = :tt WHERE Ma_Dat_Phong_Phong = :pid');
            $stDelSn  = $db->prepare('DELETE FROM DATPHONG_GIA_PHONG WHERE Ma_Dat_Phong_Phong = :pid');
            $stInsSn  = $db->prepare('INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem) VALUES (:pid, :ngay, :gia)');
            foreach ($linePlans as $lp) {
                $dppId = (int)$lp['dpp_id'];
                if ($dppId <= 0) {
                    continue;
                }
                $stUpdDpp->execute([':g' => (float)$lp['avg_nightly_price'], ':tt' => (float)$lp['line_total'], ':pid' => $dppId]);
                $stDelSn->execute([':pid' => $dppId]);
                foreach ((array)($lp['nightly_breakdown'] ?? []) as $nr) {
                    $stInsSn->execute([
                        ':pid'  => $dppId,
                        ':ngay' => (string)$nr['ngay'],
                        ':gia'  => (float)$nr['gia_thuc_te'],
                    ]);
                }
            }

            // Ghi nhật ký LICH_SU_HO_TRO_DON (Thao_Tac='change_date')
            $auditReason = sprintf(
                'Duyệt yêu cầu đổi ngày #%d (%s→%s sang %s→%s) · %s%s',
                $requestId,
                date('d/m/Y', strtotime($oldCheckin)),
                date('d/m/Y', strtotime($oldCheckout)),
                date('d/m/Y', strtotime($newCheckin)),
                date('d/m/Y', strtotime($newCheckout)),
                $approveNote,
                $couponAdjNote
            );
            $db->prepare("
                INSERT INTO LICH_SU_HO_TRO_DON (
                    Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                    Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                    Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
                ) VALUES (
                    :dp_id, :uid, :role, 'change_date',
                    :ci_old, :co_old, :ci_new, :co_new,
                    :t_old, :t_new, :diff, :paid, :ly_do, NOW()
                )
            ")->execute([
                ':dp_id'  => $bookingId,
                ':uid'    => $actorId,
                ':role'   => $actorRole,
                ':ci_old' => $oldCheckin,
                ':co_old' => $oldCheckout,
                ':ci_new' => $newCheckin,
                ':co_new' => $newCheckout,
                ':t_old'  => $oldTongTien,
                ':t_new'  => $newTongTien,
                ':diff'   => $priceDiff,
                ':paid'   => $netPaid,
                ':ly_do'  => $auditReason,
            ]);

            // Đồng bộ snapshot hoa hồng nền tảng HOA_HONG_DON trong cùng giao dịch
            if (!function_exists('syncBookingCommissionSnapshot') && is_file(__DIR__ . '/commission-functions.php')) {
                require_once __DIR__ . '/commission-functions.php';
            }
            if (function_exists('syncBookingCommissionSnapshot')) {
                syncBookingCommissionSnapshot($db, $bookingId);
            }

            // Phát thông báo trong ứng dụng cho khách hàng
            $ciNewVn = date('d/m/Y', strtotime($newCheckin));
            $coNewVn = date('d/m/Y', strtotime($newCheckout));
            $alertBody = 'Yêu cầu đổi ngày #' . $requestId . ' cho đơn ' . (string)$dp['Ma_Don_Dat_Phong']
                . ' đã được duyệt sang lịch mới ' . $ciNewVn . ' → ' . $coNewVn . ' (' . $soDemMoi . ' đêm).';
            if ($priceDiff > 0.01 && $conThieu > 0.01) {
                $alertBody .= ' Phát sinh tăng +' . number_format($priceDiff, 0, ',', '.') . ' ₫; vui lòng thanh toán phần còn lại '
                    . number_format($conThieu, 0, ',', '.') . ' ₫ qua VNPAY trong trang chi tiết đơn.';
            } elseif ($traDu > 0.01) {
                $alertBody .= ' Có khoản trả dư ' . number_format($traDu, 0, ',', '.') . ' ₫ đang chờ xử lý hoàn tiền.';
            }
            boEmitInAppBookingAlert(
                $db,
                $bookingId,
                (int)$dp['Ma_Khach_San'],
                !empty($dp['Ma_Nguoi_Dung']) ? (int)$dp['Ma_Nguoi_Dung'] : null,
                'Yêu cầu đổi ngày #' . $requestId . ' đã được duyệt',
                $alertBody,
                'reschedule_approved',
                in_array($actorRole, ['hotel_admin', 'doi_tac'], true) ? 'hotel_admin' : ($actorRole === 'operator' ? 'operator' : 'admin'),
                $actorId
            );

            if ($startedTx) {
                $db->commit();
                $startedTx = false;
            } elseif ($useSavepoint) {
                $db->exec('RELEASE SAVEPOINT ' . $spName);
                $useSavepoint = false;
            }

            // Đưa email vào hàng đợi sau khi commit (bảo vệ !$db->inTransaction())
            boDispatchDateChangeNotificationEmail($db, $bookingId, 'reschedule_approved', $requestId, [
                'request_id'   => $requestId,
                'old_checkin'  => $oldCheckin,
                'old_checkout' => $oldCheckout,
                'new_checkin'  => $newCheckin,
                'new_checkout' => $newCheckout,
                'price_diff'   => $priceDiff,
                'con_thieu'    => $conThieu,
                'reason'       => $approveNote,
                'han_xu_ly'    => (string)($reqRow['Han_Xu_Ly'] ?? ''),
            ], true);

            $diffSummary = '';
            if ($traDu > 0.01) {
                $diffSummary = ' Tổng mới ' . number_format($newTongTien, 0, ',', '.') . ' ₫ · trả dư '
                    . number_format($traDu, 0, ',', '.') . ' ₫'
                    . ($hasOpenRefund ? " (cập nhật phiếu hoàn #{$autoRefundId})." : " (tạo phiếu hoàn #{$autoRefundId} chờ duyệt).");
            } elseif ($priceDiff > 0.01) {
                $diffSummary = ' Tăng thêm +' . number_format($priceDiff, 0, ',', '.') . ' ₫ · khách còn cần thanh toán '
                    . number_format($conThieu, 0, ',', '.') . ' ₫ qua VNPAY (không tự đánh dấu đã thanh toán).';
            } elseif ($priceDiff < -0.01) {
                $diffSummary = ' Giảm ' . number_format(abs($priceDiff), 0, ',', '.') . ' ₫ · còn phải thanh toán '
                    . number_format($conThieu, 0, ',', '.') . ' ₫.';
            }

            return [
                'success'               => true,
                'http_status'           => 200,
                'request_id'            => $requestId,
                'booking_id'            => $bookingId,
                'booking_code'          => (string)$dp['Ma_Don_Dat_Phong'],
                'status'                => 'da_duyet',
                'da_ap_dung_chenh_lech' => 1,
                'old_checkin'           => $oldCheckin,
                'old_checkout'          => $oldCheckout,
                'new_checkin'           => $newCheckin,
                'new_checkout'          => $newCheckout,
                'old_total'             => $oldTongTien,
                'new_total'             => $newTongTien,
                'price_diff'            => $priceDiff,
                'confirmed_paid'        => $confirmedPaid,
                'net_paid'              => $netPaid,
                'con_thieu'             => $conThieu,
                'tra_du'                => $traDu,
                'payment_status_after'  => $paymentStatusAfter,
                'auto_refund_id'        => $autoRefundId,
                'room_lines_updated'    => count($linePlans),
                'message'               => 'Đã duyệt & áp dụng yêu cầu đổi ngày #' . $requestId . ' cho đơn ' . (string)$dp['Ma_Don_Dat_Phong']
                    . ' (' . date('d/m/Y', strtotime($oldCheckin)) . '→' . date('d/m/Y', strtotime($oldCheckout))
                    . ' sang ' . $ciNewVn . '→' . $coNewVn . ', đồng bộ ' . count($linePlans) . ' hạng phòng).' . $diffSummary . $couponAdjNote,
            ];
        } catch (Throwable $e) {
            $rollbackStep();
            error_log('[WR-POST-006] boApproveDateChangeRequest error: ' . $e->getMessage());
            return ['success' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi duyệt yêu cầu đổi ngày. Vui lòng thử lại.'];
        }
    }
}

if (!function_exists('boRejectDateChangeRequest')) {
    /**
     * [BC174 WR-POST-006 / Mode B] Từ chối yêu cầu đổi ngày (cho_duyet -> tu_choi).
     * Bất biến: 0 thay đổi DATPHONG & PHONG_TON, ghi lý do từ chối, phát in-app alert & email sau commit.
     *
     * @param int[]|null $allowedHotelIds
     */
    function boRejectDateChangeRequest(
        PDO $db,
        int $requestId,
        int $actorId,
        string $actorRole,
        string $reason,
        ?array $allowedHotelIds = null
    ): array {
        if ($requestId <= 0 || $actorId <= 0) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Mã yêu cầu đổi ngày không hợp lệ.'];
        }
        if (!in_array($actorRole, ['hotel_admin', 'doi_tac', 'operator', 'admin', 'super_admin'], true)) {
            return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền từ chối yêu cầu đổi ngày lưu trú.'];
        }
        $reason = trim($reason);
        if (mb_strlen($reason, 'UTF-8') < 4) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_reason', 'message' => 'Vui lòng nhập lý do từ chối yêu cầu đổi ngày (tối thiểu 4 ký tự).'];
        }
        $reason = mb_substr($reason, 0, 1000, 'UTF-8');

        $startedTx    = false;
        $useSavepoint = false;
        $spName       = 'bo_reject_ycdn_' . $requestId;
        $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
                $startedTx = false;
            } elseif ($useSavepoint && $db->inTransaction()) {
                try {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                    $db->exec('RELEASE SAVEPOINT ' . $spName);
                } catch (Throwable $spErr) {
                }
                $useSavepoint = false;
            }
        };

        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $startedTx = true;
            } else {
                $db->exec('SAVEPOINT ' . $spName);
                $useSavepoint = true;
            }

            $stReq = $db->prepare('SELECT * FROM YEU_CAU_DOI_NGAY WHERE Ma_Yeu_Cau_Doi_Ngay = :rid LIMIT 1 FOR UPDATE');
            $stReq->execute([':rid' => $requestId]);
            $req = $stReq->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu đổi ngày #' . $requestId . '.'];
            }

            $hotelId = (int)$req['Ma_Khach_San'];
            if ($allowedHotelIds !== null) {
                if (!in_array($hotelId, array_map('intval', $allowedHotelIds), true)) {
                    $rollbackStep();
                    return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden_hotel_scope', 'message' => 'Bạn không có quyền xử lý yêu cầu đổi ngày của khách sạn này.'];
                }
            } elseif (in_array($actorRole, ['hotel_admin', 'doi_tac'], true)) {
                if (!function_exists('userCanManageHotel') && is_file(__DIR__ . '/hotel-management-functions.php')) {
                    require_once __DIR__ . '/hotel-management-functions.php';
                }
                if (!function_exists('userCanManageHotel')) {
                    $rollbackStep();
                    return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden_hotel_scope', 'message' => 'Không thể xác minh phạm vi khách sạn.'];
                }
                $perm = userCanManageHotel($db, $actorId, $actorRole, $hotelId);
                if (empty($perm['allowed'])) {
                    $rollbackStep();
                    return ['success' => false, 'http_status' => (int)($perm['http_status'] ?? 403), 'reason' => 'forbidden_hotel_scope', 'message' => (string)($perm['message'] ?? 'Không có quyền quản lý khách sạn này.')];
                }
            }

            if ((string)($req['Trang_Thai'] ?? '') !== 'cho_duyet') {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'not_pending', 'message' => 'Yêu cầu đổi ngày #' . $requestId . ' không còn ở trạng thái Chờ duyệt.'];
            }

            $stUpd = $db->prepare("
                UPDATE YEU_CAU_DOI_NGAY
                SET Trang_Thai     = 'tu_choi',
                    Ly_Do_Xu_Ly    = :reason,
                    Ma_Nguoi_Xu_Ly = :uid,
                    Vai_Tro_Xu_Ly  = :role,
                    Ngay_Xu_Ly     = NOW(),
                    Ngay_Cap_Nhat  = NOW()
                WHERE Ma_Yeu_Cau_Doi_Ngay = :rid
                  AND Trang_Thai          = 'cho_duyet'
            ");
            $stUpd->execute([
                ':reason' => $reason,
                ':uid'    => $actorId,
                ':role'   => $actorRole,
                ':rid'    => $requestId,
            ]);
            if ($stUpd->rowCount() !== 1) {
                $rollbackStep();
                return ['success' => false, 'http_status' => 409, 'reason' => 'not_pending', 'message' => 'Yêu cầu đổi ngày đã được xử lý bởi luồng khác.'];
            }

            $bookingId   = (int)$req['Ma_Dat_Phong'];
            $oldCheckin  = (string)($req['Ngay_Nhan_Cu'] ?? '');
            $oldCheckout = (string)($req['Ngay_Tra_Cu'] ?? '');
            $newCheckin  = (string)($req['Ngay_Nhan_Moi'] ?? '');
            $newCheckout = (string)($req['Ngay_Tra_Moi'] ?? '');
            $oldTongTien = round((float)($req['Tong_Tien_Cu'] ?? 0), 2);
            $paidAtReq   = round((float)($req['Da_Thanh_Toan_Luc_Gui'] ?? 0), 2);

            // [OBS-BC174-OPS-01] Ghi nhận audit đầy đủ vào LICH_SU_HO_TRO_DON (Thao_Tac='change_date', Chenh_Lech_Tien=0)
            // đồng nhất 100% với luồng duyệt (boApproveDateChangeRequest) mà KHÔNG sửa đổi DATPHONG/PHONG_TON.
            $rejectAuditReason = sprintf(
                '[TU_CHOI_DOI_NGAY #%d] %s (Đề nghị đổi %s→%s sang %s→%s không được chấp thuận; giữ nguyên đơn và tồn kho ban đầu)',
                $requestId,
                $reason,
                $oldCheckin !== '' ? date('d/m/Y', strtotime($oldCheckin)) : 'N/A',
                $oldCheckout !== '' ? date('d/m/Y', strtotime($oldCheckout)) : 'N/A',
                $newCheckin !== '' ? date('d/m/Y', strtotime($newCheckin)) : 'N/A',
                $newCheckout !== '' ? date('d/m/Y', strtotime($newCheckout)) : 'N/A'
            );
            $db->prepare("
                INSERT INTO LICH_SU_HO_TRO_DON (
                    Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                    Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                    Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
                ) VALUES (
                    :dp_id, :uid, :role, 'change_date',
                    :ci_old, :co_old, :ci_new, :co_new,
                    :t_old, :t_new, 0, :paid, :ly_do, NOW()
                )
            ")->execute([
                ':dp_id'  => $bookingId,
                ':uid'    => $actorId,
                ':role'   => $actorRole,
                ':ci_old' => $oldCheckin !== '' ? $oldCheckin : null,
                ':co_old' => $oldCheckout !== '' ? $oldCheckout : null,
                ':ci_new' => $oldCheckin !== '' ? $oldCheckin : null,
                ':co_new' => $oldCheckout !== '' ? $oldCheckout : null,
                ':t_old'  => $oldTongTien,
                ':t_new'  => $oldTongTien,
                ':paid'   => $paidAtReq,
                ':ly_do'  => $rejectAuditReason,
            ]);

            boEmitInAppBookingAlert(
                $db,
                $bookingId,
                $hotelId,
                (int)$req['Ma_Nguoi_Dung'],
                'Yêu cầu đổi ngày #' . $requestId . ' chưa được chấp thuận',
                'Yêu cầu đổi ngày sang ' . date('d/m/Y', strtotime($newCheckin)) . ' → ' . date('d/m/Y', strtotime($newCheckout))
                    . ' đã bị từ chối. Lý do: ' . $reason . '. Đơn đặt phòng ban đầu vẫn giữ nguyên hiệu lực.',
                'reschedule_rejected',
                in_array($actorRole, ['hotel_admin', 'doi_tac'], true) ? 'hotel_admin' : ($actorRole === 'operator' ? 'operator' : 'admin'),
                $actorId
            );

            if ($startedTx) {
                $db->commit();
                $startedTx = false;
            } elseif ($useSavepoint) {
                $db->exec('RELEASE SAVEPOINT ' . $spName);
                $useSavepoint = false;
            }

            // [OBS-BC174-OPS-01] Ghi nhật ký SECURITY_AUDIT_LOG sau khi commit thành công
            if (!$db->inTransaction()) {
                try {
                    if (!function_exists('boLogSecurityAudit') && is_file(__DIR__ . '/rate-limit-functions.php')) {
                        require_once __DIR__ . '/rate-limit-functions.php';
                    }
                    if (function_exists('boLogSecurityAudit')) {
                        boLogSecurityAudit(
                            $db,
                            'date_change_request_rejected',
                            'info',
                            $actorId,
                            $actorRole,
                            sprintf(
                                '[TU_CHOI_DOI_NGAY #%d] Đơn #%d (KS #%d): Từ chối yêu cầu đổi ngày sang %s→%s. Lý do: %s',
                                $requestId,
                                $bookingId,
                                $hotelId,
                                $newCheckin !== '' ? date('d/m/Y', strtotime($newCheckin)) : 'N/A',
                                $newCheckout !== '' ? date('d/m/Y', strtotime($newCheckout)) : 'N/A',
                                $reason
                            )
                        );
                    }
                } catch (Throwable $audErr) {
                    error_log('[WR-POST-006] boLogSecurityAudit reject note: ' . $audErr->getMessage());
                }
            }

            boDispatchDateChangeNotificationEmail($db, $bookingId, 'reschedule_rejected', $requestId, [
                'request_id'   => $requestId,
                'old_checkin'  => (string)$req['Ngay_Nhan_Cu'],
                'old_checkout' => (string)$req['Ngay_Tra_Cu'],
                'new_checkin'  => (string)$req['Ngay_Nhan_Moi'],
                'new_checkout' => (string)$req['Ngay_Tra_Moi'],
                'price_diff'   => (float)$req['Chenh_Lech_Tien'],
                'con_thieu'    => (float)$req['Con_Thieu_Sau_Doi'],
                'reason'       => $reason,
                'han_xu_ly'    => (string)$req['Han_Xu_Ly'],
            ], false);

            return [
                'success'     => true,
                'http_status' => 200,
                'request_id'  => $requestId,
                'booking_id'  => $bookingId,
                'status'      => 'tu_choi',
                'message'     => 'Đã từ chối yêu cầu đổi ngày #' . $requestId . '. Đơn đặt phòng và tồn kho ban đầu được giữ nguyên.',
            ];
        } catch (Throwable $e) {
            $rollbackStep();
            error_log('[WR-POST-006] boRejectDateChangeRequest error: ' . $e->getMessage());
            return ['success' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi từ chối yêu cầu đổi ngày.'];
        }
    }
}

if (!function_exists('boExpirePendingDateChangeRequests')) {
    /**
     * [BC174 WR-POST-006 / INV-08] Quét & hết hạn các yêu cầu đổi ngày quá hạn SLA (cho_duyet & Han_Xu_Ly < NOW() -> het_han).
     * Tích hợp an toàn vào database/cron_release_expired_holds.php (0 ghi CSDL khi $dryRun=true, SAVEPOINT-safe cho test rollback).
     */
    function boExpirePendingDateChangeRequests(PDO $db, bool $dryRun = false, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $result = [
            'success'             => true,
            'dry_run'             => $dryRun,
            'scanned_count'       => 0,
            'expired_count'       => 0,
            'expired_request_ids' => [],
            'error'               => null,
        ];

        try {
            $stList = $db->prepare("
                SELECT Ma_Yeu_Cau_Doi_Ngay, Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung,
                       Ngay_Nhan_Cu, Ngay_Tra_Cu, Ngay_Nhan_Moi, Ngay_Tra_Moi,
                       Chenh_Lech_Tien, Con_Thieu_Sau_Doi, Han_Xu_Ly
                FROM   YEU_CAU_DOI_NGAY
                WHERE  Trang_Thai = 'cho_duyet'
                  AND  Han_Xu_Ly  < NOW()
                ORDER  BY Han_Xu_Ly ASC, Ma_Yeu_Cau_Doi_Ngay ASC
                LIMIT  {$limit}
            ");
            $stList->execute();
            $candidates = $stList->fetchAll(PDO::FETCH_ASSOC);
            $result['scanned_count'] = count($candidates);

            if ($dryRun || empty($candidates)) {
                $result['expired_request_ids'] = array_map(static fn(array $r): int => (int)$r['Ma_Yeu_Cau_Doi_Ngay'], $candidates);
                return $result;
            }

            foreach ($candidates as $cand) {
                $rid          = (int)$cand['Ma_Yeu_Cau_Doi_Ngay'];
                $startedTx    = false;
                $useSavepoint = false;
                $spName       = 'bo_exp_ycdn_' . $rid;

                try {
                    if (!$db->inTransaction()) {
                        $db->beginTransaction();
                        $startedTx = true;
                    } else {
                        $db->exec('SAVEPOINT ' . $spName);
                        $useSavepoint = true;
                    }

                    $stLk = $db->prepare("
                        SELECT Ma_Yeu_Cau_Doi_Ngay
                        FROM   YEU_CAU_DOI_NGAY
                        WHERE  Ma_Yeu_Cau_Doi_Ngay = :rid
                          AND  Trang_Thai          = 'cho_duyet'
                          AND  Han_Xu_Ly           < NOW()
                        LIMIT  1
                        FOR UPDATE
                    ");
                    $stLk->execute([':rid' => $rid]);
                    if (!$stLk->fetchColumn()) {
                        if ($startedTx) {
                            $db->rollBack();
                        } elseif ($useSavepoint) {
                            $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                            $db->exec('RELEASE SAVEPOINT ' . $spName);
                        }
                        continue;
                    }

                    $stUpd = $db->prepare("
                        UPDATE YEU_CAU_DOI_NGAY
                        SET Trang_Thai    = 'het_han',
                            Vai_Tro_Xu_Ly = 'system',
                            Ly_Do_Xu_Ly   = 'Tự động hết hạn do quá thời hạn khách sạn xét duyệt',
                            Ngay_Xu_Ly    = NOW(),
                            Ngay_Cap_Nhat = NOW()
                        WHERE Ma_Yeu_Cau_Doi_Ngay = :rid
                          AND Trang_Thai          = 'cho_duyet'
                    ");
                    $stUpd->execute([':rid' => $rid]);

                    if ($stUpd->rowCount() === 1) {
                        boEmitInAppBookingAlert(
                            $db,
                            (int)$cand['Ma_Dat_Phong'],
                            (int)$cand['Ma_Khach_San'],
                            (int)$cand['Ma_Nguoi_Dung'],
                            'Yêu cầu đổi ngày #' . $rid . ' đã hết hạn xét duyệt',
                            'Yêu cầu đổi ngày sang ' . date('d/m/Y', strtotime((string)$cand['Ngay_Nhan_Moi'])) . ' → ' . date('d/m/Y', strtotime((string)$cand['Ngay_Tra_Moi']))
                                . ' đã tự động hết hạn do quá thời hạn xét duyệt. Đơn đặt phòng ban đầu vẫn giữ nguyên.',
                            'reschedule_expired',
                            'operator',
                            null
                        );

                        if ($startedTx) {
                            $db->commit();
                            $startedTx = false;
                        } elseif ($useSavepoint) {
                            $db->exec('RELEASE SAVEPOINT ' . $spName);
                            $useSavepoint = false;
                        }

                        $result['expired_count']++;
                        $result['expired_request_ids'][] = $rid;

                        if (!$db->inTransaction()) {
                            boDispatchDateChangeNotificationEmail($db, (int)$cand['Ma_Dat_Phong'], 'reschedule_expired', $rid, [
                                'request_id'   => $rid,
                                'old_checkin'  => (string)$cand['Ngay_Nhan_Cu'],
                                'old_checkout' => (string)$cand['Ngay_Tra_Cu'],
                                'new_checkin'  => (string)$cand['Ngay_Nhan_Moi'],
                                'new_checkout' => (string)$cand['Ngay_Tra_Moi'],
                                'price_diff'   => (float)$cand['Chenh_Lech_Tien'],
                                'con_thieu'    => (float)$cand['Con_Thieu_Sau_Doi'],
                                'reason'       => 'Quá thời hạn xét duyệt tự động hết hạn',
                                'han_xu_ly'    => (string)$cand['Han_Xu_Ly'],
                            ], false);
                        }
                    } else {
                        if ($startedTx) {
                            $db->rollBack();
                        } elseif ($useSavepoint) {
                            $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                            $db->exec('RELEASE SAVEPOINT ' . $spName);
                        }
                    }
                } catch (Throwable $rowErr) {
                    if ($startedTx && $db->inTransaction()) {
                        $db->rollBack();
                    } elseif ($useSavepoint && $db->inTransaction()) {
                        try {
                            $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                            $db->exec('RELEASE SAVEPOINT ' . $spName);
                        } catch (Throwable $spErr) {
                        }
                    }
                    error_log('[WR-POST-006] expire request #' . $rid . ' error: ' . $rowErr->getMessage());
                }
            }

            if ($result['expired_count'] > 0 && !$db->inTransaction()) {
                try {
                    if (!function_exists('boLogSecurityAudit') && is_file(__DIR__ . '/rate-limit-functions.php')) {
                        require_once __DIR__ . '/rate-limit-functions.php';
                    }
                    if (function_exists('boLogSecurityAudit')) {
                        boLogSecurityAudit(
                            $db,
                            'reschedule_requests_expired',
                            'info',
                            null,
                            'system',
                            'Expired ' . $result['expired_count'] . ' pending date-change requests: #' . implode(', #', $result['expired_request_ids'])
                        );
                    }
                } catch (Throwable $audErr) {
                }
            }
        } catch (Throwable $e) {
            $result['success'] = false;
            $result['error']   = $e->getMessage();
            error_log('[WR-POST-006] boExpirePendingDateChangeRequests error: ' . $e->getMessage());
        }

        return $result;
    }
}

if (!function_exists('boExpireStaleDateChangeRequests')) {
    function boExpireStaleDateChangeRequests(PDO $db, bool $dryRun = false, int $limit = 100): array
    {
        return boExpirePendingDateChangeRequests($db, $dryRun, $limit);
    }
}

if (!function_exists('boGetDateChangeRequestsForBooking')) {
    /**
     * Tải toàn bộ yêu cầu đổi ngày (YEU_CAU_DOI_NGAY) của một đơn đặt phòng (mới nhất trước).
     *
     * @return array<int, array<string, mixed>>
     */
    function boGetDateChangeRequestsForBooking(PDO $db, int $bookingId): array
    {
        if ($bookingId <= 0) {
            return [];
        }
        try {
            $st = $db->prepare("
                SELECT yc.*,
                       u_proc.Ho_Ten AS Ten_Nguoi_Xu_Ly
                FROM   YEU_CAU_DOI_NGAY yc
                LEFT JOIN NGUOIDUNG u_proc ON u_proc.Ma_Nguoi_Dung = yc.Ma_Nguoi_Xu_Ly
                WHERE  yc.Ma_Dat_Phong = :bid
                ORDER  BY yc.Ma_Yeu_Cau_Doi_Ngay DESC
            ");
            $st->execute([':bid' => $bookingId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('boGetPendingDateChangeCountsByBookingIds')) {
    /**
     * Batch-query trạng thái yêu cầu đổi ngày theo danh sách Ma_Dat_Phong (tránh N+1 trên dat-phong-cua-toi.php & admin).
     *
     * @param int[] $bookingIds
     * @return array<int, array{pending_count:int,total_count:int,latest_status:string,latest_request_id:int,latest_new_checkin:string,latest_new_checkout:string,latest_diff:float,latest_han_xu_ly:string}>
     */
    function boGetPendingDateChangeCountsByBookingIds(PDO $db, array $bookingIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn(int $v): bool => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $map = [];
        try {
            $inSql = implode(',', $ids);
            $st = $db->query("
                SELECT Ma_Yeu_Cau_Doi_Ngay, Ma_Dat_Phong, Trang_Thai,
                       Ngay_Nhan_Moi, Ngay_Tra_Moi, Chenh_Lech_Tien, Han_Xu_Ly
                FROM   YEU_CAU_DOI_NGAY
                WHERE  Ma_Dat_Phong IN ({$inSql})
                ORDER  BY Ma_Dat_Phong ASC, Ma_Yeu_Cau_Doi_Ngay DESC
            ");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $bid = (int)$r['Ma_Dat_Phong'];
                if (!isset($map[$bid])) {
                    $map[$bid] = [
                        'pending_count'       => 0,
                        'total_count'         => 0,
                        'latest_status'       => (string)$r['Trang_Thai'],
                        'latest_request_id'   => (int)$r['Ma_Yeu_Cau_Doi_Ngay'],
                        'latest_new_checkin'  => (string)$r['Ngay_Nhan_Moi'],
                        'latest_new_checkout' => (string)$r['Ngay_Tra_Moi'],
                        'latest_diff'         => (float)$r['Chenh_Lech_Tien'],
                        'latest_han_xu_ly'    => (string)($r['Han_Xu_Ly'] ?? ''),
                    ];
                }
                $map[$bid]['total_count']++;
                if ((string)$r['Trang_Thai'] === 'cho_duyet') {
                    $map[$bid]['pending_count']++;
                }
            }
        } catch (Throwable $e) {
            return [];
        }
        return $map;
    }
}

if (!function_exists('boGetDateChangeRequestsForQueue')) {
    /**
     * Tải danh sách hàng đợi yêu cầu đổi ngày (YEU_CAU_DOI_NGAY) kèm chi tiết đa phòng cho HotelAdmin / Operator / Admin Tổng.
     *
     * @param array{hotel_ids?:int[],statuses?:string[],limit?:int} $options
     * @return array<int, array<string, mixed>>
     */
    function boGetDateChangeRequestsForQueue(PDO $db, array $options = []): array
    {
        $limit = max(1, min(100, (int)($options['limit'] ?? 30)));
        $where = ['1=1'];
        $params = [];

        if (!empty($options['hotel_ids']) && is_array($options['hotel_ids'])) {
            $hids = array_values(array_unique(array_filter(array_map('intval', $options['hotel_ids']), static fn(int $v): bool => $v > 0)));
            if (empty($hids)) {
                return [];
            }
            $where[] = 'yc.Ma_Khach_San IN (' . implode(',', $hids) . ')';
        }
        if (!empty($options['statuses']) && is_array($options['statuses'])) {
            $allowedSt = ['cho_duyet', 'da_duyet', 'tu_choi', 'khach_huy', 'het_han'];
            $sts = array_values(array_intersect($allowedSt, array_map('strval', $options['statuses'])));
            if (!empty($sts)) {
                $ph = [];
                foreach ($sts as $idx => $sv) {
                    $k = ':st_' . $idx;
                    $ph[] = $k;
                    $params[$k] = $sv;
                }
                $where[] = 'yc.Trang_Thai IN (' . implode(',', $ph) . ')';
            }
        }

        try {
            $st = $db->prepare("
                SELECT yc.*,
                       dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                       dp.Ten_Nguoi_Lien_He, dp.So_Dien_Thoai_Lien_He, dp.Tong_Tien AS Tong_Tien_Hien_Tai,
                       ks.Ten_Khach_San,
                       u_req.Ho_Ten  AS Ten_Khach_Yeu_Cau,
                       u_proc.Ho_Ten AS Ten_Nguoi_Xu_Ly,
                       (SELECT GROUP_CONCAT(CONCAT(lp2.Ten_Loai_Phong, ' ×', dpp2.So_Luong_Phong) ORDER BY dpp2.Ma_Loai_Phong ASC SEPARATOR ', ')
                        FROM   DATPHONG_PHONG dpp2
                        JOIN   LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = dpp2.Ma_Loai_Phong
                        WHERE  dpp2.Ma_Dat_Phong = yc.Ma_Dat_Phong) AS Room_Summary,
                       (SELECT COUNT(*) FROM DATPHONG_PHONG dpp3 WHERE dpp3.Ma_Dat_Phong = yc.Ma_Dat_Phong) AS Room_Types_Count
                FROM   YEU_CAU_DOI_NGAY yc
                JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = yc.Ma_Dat_Phong
                JOIN   KHACHSAN ks ON ks.Ma_Khach_San = yc.Ma_Khach_San
                LEFT JOIN NGUOIDUNG u_req  ON u_req.Ma_Nguoi_Dung  = yc.Ma_Nguoi_Dung
                LEFT JOIN NGUOIDUNG u_proc ON u_proc.Ma_Nguoi_Dung = yc.Ma_Nguoi_Xu_Ly
                WHERE  " . implode(' AND ', $where) . "
                ORDER  BY FIELD(yc.Trang_Thai, 'cho_duyet', 'da_duyet', 'tu_choi', 'khach_huy', 'het_han') ASC,
                          yc.Ma_Yeu_Cau_Doi_Ngay DESC
                LIMIT  {$limit}
            ");
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[WR-POST-006] boGetDateChangeRequestsForQueue error: ' . $e->getMessage());
            return [];
        }
    }
}
