<?php
/**
 * includes/inventory-functions.php
 * Nghiệp vụ KHO PHÒNG THEO NGÀY (PHONG_TON)
 *
 * Quy tắc ngày:
 *   Booking checkin=01/06, checkout=03/06 → tính tồn ngày 01/06 và 02/06
 *   (không tính ngày checkout)
 *
 * Bảng: PHONG_TON
 *   Ma_Phong_Ton, Ma_Loai_Phong, Ngay_Luu_Tru,
 *   Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Con_Trong, Dung_Ban
 */

if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}
if (!function_exists('boClassifyRoomCapacityFit') && is_file(__DIR__ . '/capacity-fit-functions.php')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}

// ── Helper: sinh danh sách ngày [checkin, checkout) ──────────────────────────
/**
 * Kiểm tra chuỗi ngày YYYY-MM-DD có phải ngày lịch hợp lệ thực sự (chặn 2026-02-31...).
 */
function validateStrictYmdDate(string $d): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

/**
 * Trả về mảng ngày từ $checkin đến $checkout - 1 ngày (không gồm checkout).
 * Ví dụ: checkin=2026-06-01, checkout=2026-06-03 → ['2026-06-01','2026-06-02']
 */
function getStayDates(string $checkin, string $checkout): array
{
    if (!validateStrictYmdDate($checkin) || !validateStrictYmdDate($checkout)) {
        return [];
    }
    $cur = DateTimeImmutable::createFromFormat('!Y-m-d', $checkin);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $checkout);
    if (!$cur || !$end || $end <= $cur) {
        return [];
    }
    $dates = [];
    while ($cur < $end) {
        $dates[] = $cur->format('Y-m-d');
        $cur = $cur->modify('+1 day');
    }
    return $dates;
}

// ── 1. ensureInventoryExists ──────────────────────────────────────────────────
/**
 * Kiểm tra bản ghi PHONG_TON có tồn tại cho loại phòng + ngày hay không.
 * Lưu ý: KHÔNG tự động tạo hay gán số phòng trống mặc định khi thiếu dữ liệu.
 *
 * @param PDO    $db
 * @param int    $roomTypeId  Ma_Loai_Phong
 * @param string $date        Y-m-d
 * @return bool  true nếu bản ghi đã tồn tại trong PHONG_TON
 */
function ensureInventoryExists(PDO $db, int $roomTypeId, string $date): bool
{
    try {
        $stmt = $db->prepare("
            SELECT Ma_Phong_Ton FROM PHONG_TON
            WHERE Ma_Loai_Phong = :rid AND Ngay_Luu_Tru = :date
            LIMIT 1
        ");
        $stmt->execute([':rid' => $roomTypeId, ':date' => $date]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        error_log('[inventory] ensureInventoryExists error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Kiểm tra sự tồn tại dữ liệu PHONG_TON cho khoảng ngày lưu trú (không tự sinh dữ liệu mặc định).
 *
 * @param PDO    $db
 * @param int    $roomTypeId
 * @param string $checkin    Y-m-d
 * @param string $checkout   Y-m-d (không tính ngày này)
 */
function ensureInventoryForStay(PDO $db, int $roomTypeId, string $checkin, string $checkout): void
{
    // Không tự động INSERT dữ liệu mặc định khi PHONG_TON thiếu dữ liệu
}

// ── 2. checkRoomAvailability ──────────────────────────────────────────────────
/**
 * Kiểm tra còn đủ phòng cho TOÀN BỘ các đêm trong khoảng lưu trú [checkin, checkout) không.
 *
 * Logic:
 *  - Kiểm tra bảng PHONG_TON trên tất cả các đêm từ checkin đến trước checkout.
 *  - Nếu bất kỳ đêm nào thiếu bản ghi trong PHONG_TON → KHÔNG tự gán mặc định, coi là không khả dụng (min_available = 0).
 *  - Nếu bất kỳ đêm nào có Dung_Ban = 1 → hết phòng (min_available = 0).
 *  - Chỉ trả về available = true khi TẤT CẢ các đêm đều có dữ liệu hợp lệ và So_Phong_Con_Trong >= $rooms.
 *  - Hỗ trợ khóa dòng (SELECT ... FOR UPDATE) khi gọi trong transaction để chống race condition / đặt trùng.
 *
 * @param PDO    $db
 * @param int    $roomTypeId
 * @param string $checkin
 * @param string $checkout
 * @param int    $rooms          Số phòng cần đặt
 * @param bool   $lockForUpdate  Khóa bản ghi PHONG_TON bằng FOR UPDATE nếu đang trong transaction
 * @return array [
 *   'available' => bool,
 *   'min_available' => int,
 *   'blocking_date' => string|null,
 *   'dates_checked' => int,
 *   'missing_dates' => array,
 *   'reason' => string,
 * ]
 */
function checkRoomAvailability(
    PDO $db,
    int $roomTypeId,
    string $checkin,
    string $checkout,
    int $rooms = 1,
    bool $lockForUpdate = false,
    int $excludeBookingId = 0
): array {
    $dates = getStayDates($checkin, $checkout);

    if ($roomTypeId <= 0 || $rooms <= 0 || empty($dates)) {
        return [
            'available'                               => false,
            'min_available'                           => 0,
            'raw_min_available'                       => 0,
            'blocking_date'                           => $checkin,
            'dates_checked'                           => 0,
            'missing_dates'                           => [],
            'late_checkout_by_date'                   => [],
            'late_checkout_reserved_on_blocking_date' => 0,
            'late_checkout_blocked'                   => false,
            'reason'                                  => 'invalid_input',
            'message'                                 => 'Thông tin kiểm tra tồn phòng không hợp lệ.',
        ];
    }

    try {
        // [BC158] Chốt chặn bắt buộc: kiểm tra trạng thái hoạt động của khách sạn & loại phòng trước khi xét tồn kho
        $stMeta = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Trang_Thai AS LP_Trang_Thai, lp.So_Luong_Phong,
                   k.Ma_Khach_San, k.Trang_Thai AS KS_Trang_Thai, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
            FROM   LOAI_PHONG lp
            JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE  lp.Ma_Loai_Phong = :rid
            LIMIT  1
        ");
        $stMeta->execute([':rid' => $roomTypeId]);
        $meta = $stMeta->fetch(PDO::FETCH_ASSOC);
        if (!$meta) {
            return [
                'available'                               => false,
                'min_available'                           => 0,
                'raw_min_available'                       => 0,
                'blocking_date'                           => $checkin,
                'dates_checked'                           => count($dates),
                'missing_dates'                           => [],
                'late_checkout_by_date'                   => [],
                'late_checkout_reserved_on_blocking_date' => 0,
                'late_checkout_blocked'                   => false,
                'reason'                                  => 'room_not_found',
                'message'                                 => 'Không tìm thấy loại phòng.',
            ];
        }
        $ksStatus = (string)($meta['KS_Trang_Thai'] ?? '');
        if ($ksStatus !== 'active') {
            return [
                'available'                               => false,
                'min_available'                           => 0,
                'raw_min_available'                       => 0,
                'blocking_date'                           => $checkin,
                'dates_checked'                           => count($dates),
                'missing_dates'                           => [],
                'late_checkout_by_date'                   => [],
                'late_checkout_reserved_on_blocking_date' => 0,
                'late_checkout_blocked'                   => false,
                'reason'                                  => $ksStatus === 'reference' ? 'reference_hotel' : 'hotel_inactive',
                'message'                                 => $ksStatus === 'reference' ? 'Khách sạn ở chế độ tham khảo.' : 'Khách sạn hiện không hoạt động.',
            ];
        }
        if ((string)($meta['LP_Trang_Thai'] ?? '') !== 'active') {
            return [
                'available'                               => false,
                'min_available'                           => 0,
                'raw_min_available'                       => 0,
                'blocking_date'                           => $checkin,
                'dates_checked'                           => count($dates),
                'missing_dates'                           => [],
                'late_checkout_by_date'                   => [],
                'late_checkout_reserved_on_blocking_date' => 0,
                'late_checkout_blocked'                   => false,
                'reason'                                  => 'room_inactive',
                'message'                                 => 'Loại phòng hiện ngừng hoạt động.',
            ];
        }

        $sql = "
            SELECT pt.Ma_Phong_Ton, pt.Ngay_Luu_Tru, pt.Tong_So_Phong, pt.So_Phong_Da_Dat,
                   COALESCE(pt.So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
                   pt.So_Phong_Con_Trong, pt.Dung_Ban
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
        ";
        $useLock = ($lockForUpdate && $db->inTransaction());
        if ($useLock) {
            $sql .= " FOR UPDATE";
        }

        $stmt = $db->prepare($sql);
        $stmt->execute([
            ':rid' => $roomTypeId,
            ':ci'  => $checkin,
            ':co'  => $checkout,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rowMap = [];
        foreach ($rows as $r) {
            $d = $r['Ngay_Luu_Tru'];
            if (!isset($rowMap[$d])) {
                $rowMap[$d] = $r;
            } else {
                $rowMap[$d]['Dung_Ban'] = max((int)$rowMap[$d]['Dung_Ban'], (int)$r['Dung_Ban']);
                $rowMap[$d]['So_Phong_Con_Trong'] = min((int)$rowMap[$d]['So_Phong_Con_Trong'], (int)$r['So_Phong_Con_Trong']);
                $rowMap[$d]['So_Phong_Bao_Tri'] = max((int)($rowMap[$d]['So_Phong_Bao_Tri'] ?? 0), (int)($r['So_Phong_Bao_Tri'] ?? 0));
            }
        }

        // [BC165 — CHIỀU NGƯỢC / DIRECTION 2A] Đếm suất phòng đang giữ Trả phòng muộn 15:00 (#96)
        // (gồm DATPHONG_DICHVU + Suite LOAI_PHONG_DICHVU) trả phòng trùng các đêm lưu trú [checkin, checkout).
        // Sử dụng LOCK IN SHARE MODE khi đang trong transaction FOR UPDATE để tránh stale MVCC snapshot.
        if (!function_exists('boCountActiveLateCheckoutRoomsByDates') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }
        $lcBatch = function_exists('boCountActiveLateCheckoutRoomsByDates')
            ? boCountActiveLateCheckoutRoomsByDates($db, $roomTypeId, $dates, max(0, $excludeBookingId), $useLock)
            : [];

        $minAvailable         = PHP_INT_MAX;
        $rawMinAvailable      = PHP_INT_MAX;
        $blockingDate         = null;
        $available            = true;
        $missingDates         = [];
        $reason               = 'ok';
        $blockingMessage      = '';
        $blockingLcReserved   = 0;
        $lateCheckoutByDate   = [];

        foreach ($dates as $date) {
            $lcReserved = (int)($lcBatch[$date]['existing_late_checkout_rooms'] ?? 0);
            if ($lcReserved > 0) {
                $lateCheckoutByDate[$date] = $lcReserved;
            }

            if (!isset($rowMap[$date])) {
                // Thiếu dữ liệu tồn phòng cho đêm này -> không tự gán mặc định, không cho đặt
                $available       = false;
                $minAvailable    = 0;
                $rawMinAvailable = 0;
                $missingDates[]  = $date;
                if ($blockingDate === null) {
                    $blockingDate       = $date;
                    $reason             = 'missing_data';
                    $blockingLcReserved = $lcReserved;
                    $blockingMessage    = 'Thiếu dữ liệu tồn phòng cho ngày ' . date('d/m/Y', strtotime($date)) . '.';
                }
                continue;
            }

            $row      = $rowMap[$date];
            $dungBan  = (int)$row['Dung_Ban'];
            $tong     = max(0, (int)$row['Tong_So_Phong']);
            $daDat    = max(0, (int)$row['So_Phong_Da_Dat']);
            $baoTri   = max(0, (int)($row['So_Phong_Bao_Tri'] ?? 0));
            $conTrong = max(0, (int)$row['So_Phong_Con_Trong']);

            // Đảm bảo tồn phòng thực tế không vượt quá (Tong_So_Phong - So_Phong_Da_Dat - So_Phong_Bao_Tri)
            $rawAvail       = ($dungBan === 1) ? 0 : max(0, min($conTrong, $tong - $daDat - $baoTri));
            // [BC165] Bảo vệ 2 chiều #96: trừ suất phòng đã cam kết trả phòng muộn 15:00 vào ngày $date
            $effectiveAvail = ($dungBan === 1) ? 0 : max(0, $rawAvail - $lcReserved);

            if ($rawAvail < $rawMinAvailable) {
                $rawMinAvailable = $rawAvail;
            }
            if ($effectiveAvail < $minAvailable) {
                $minAvailable = $effectiveAvail;
            }

            $dLabel = date('d/m/Y', strtotime($date));
            if ($dungBan === 1) {
                $available = false;
                if ($blockingDate === null) {
                    $blockingDate       = $date;
                    $reason             = 'stop_sell';
                    $blockingLcReserved = $lcReserved;
                    $blockingMessage    = 'Loại phòng đang tạm dừng bán vào ngày ' . $dLabel . '.';
                }
            } elseif ($rawAvail < $rooms) {
                $available = false;
                if ($blockingDate === null) {
                    $blockingDate       = $date;
                    $reason             = ($rawAvail === 0) ? 'out_of_stock' : 'insufficient_rooms';
                    $blockingLcReserved = $lcReserved;
                    $blockingMessage    = 'Ngày ' . $dLabel . ' chỉ còn ' . $rawAvail . ' phòng trống (cần ' . $rooms . ' phòng).';
                }
            } elseif ($effectiveAvail < $rooms) {
                $available = false;
                if ($blockingDate === null) {
                    $blockingDate       = $date;
                    $reason             = 'late_checkout_turnover_reserved';
                    $blockingLcReserved = $lcReserved;
                    $blockingMessage    = 'Ngày ' . $dLabel . ' còn ' . $rawAvail . ' phòng trống nhưng đã cam kết '
                        . $lcReserved . ' phòng giữ dịch vụ Trả phòng muộn 15:00 (#96) → chỉ còn '
                        . $effectiveAvail . ' phòng khả dụng cho lượt nhận phòng 14:00 (không đủ ' . $rooms . ' phòng yêu cầu).';
                }
            }
        }

        if ($minAvailable === PHP_INT_MAX) {
            $minAvailable = 0;
        }
        if ($rawMinAvailable === PHP_INT_MAX) {
            $rawMinAvailable = 0;
        }

        return [
            'available'                               => $available,
            'min_available'                           => $minAvailable,
            'raw_min_available'                       => $rawMinAvailable,
            'blocking_date'                           => $blockingDate,
            'dates_checked'                           => count($dates),
            'missing_dates'                           => $missingDates,
            'late_checkout_by_date'                   => $lateCheckoutByDate,
            'late_checkout_reserved_on_blocking_date' => $blockingLcReserved,
            'late_checkout_blocked'                   => (!$available && $reason === 'late_checkout_turnover_reserved'),
            'reason'                                  => $available ? 'ok' : $reason,
            'message'                                 => $available ? 'Đủ phòng trống cho toàn bộ các đêm đã chọn.' : $blockingMessage,
        ];

    } catch (Exception $e) {
        error_log('[inventory] checkRoomAvailability error: ' . $e->getMessage());
        return [
            'available'                               => false,
            'min_available'                           => 0,
            'raw_min_available'                       => 0,
            'blocking_date'                           => $checkin,
            'dates_checked'                           => count($dates),
            'missing_dates'                           => [],
            'late_checkout_by_date'                   => [],
            'late_checkout_reserved_on_blocking_date' => 0,
            'late_checkout_blocked'                   => false,
            'reason'                                  => 'db_error',
            'message'                                 => 'Lỗi hệ thống khi kiểm tra tồn phòng.',
        ];
    }
}

// ── 3. decreaseInventory ──────────────────────────────────────────────────────
/**
 * Giảm tồn phòng khi đặt phòng thành công.
 * Khóa bản ghi bằng FOR UPDATE, kiểm tra đủ phòng trên TẤT CẢ các đêm và cập nhật nguyên tử (atomic).
 * Ngăn chặn đặt vượt tồn kho hoặc race condition khi có nhiều yêu cầu đồng thời.
 *
 * @param PDO    $db
 * @param int    $roomTypeId
 * @param string $checkin
 * @param string $checkout
 * @param int    $rooms       Số phòng đặt
 * @return bool  true nếu tất cả các đêm đều cập nhật thành công
 */
function decreaseInventory(
    PDO $db,
    int $roomTypeId,
    string $checkin,
    string $checkout,
    int $rooms = 1,
    int $excludeBookingId = 0
): bool {
    $dates = getStayDates($checkin, $checkout);
    if ($roomTypeId <= 0 || $rooms <= 0 || empty($dates)) {
        return false;
    }

    $ownTransaction = !$db->inTransaction();
    try {
        if ($ownTransaction) {
            $db->beginTransaction();
        }

        // Khóa dòng (FOR UPDATE) và kiểm tra đủ phòng trên TẤT CẢ các đêm (đã trừ quỹ Trả phòng muộn #96)
        $availCheck = checkRoomAvailability($db, $roomTypeId, $checkin, $checkout, $rooms, true, $excludeBookingId);
        if (!$availCheck['available']) {
            if ($ownTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            return false;
        }

        $lcByDate = (array)($availCheck['late_checkout_by_date'] ?? []);

        $stmt = $db->prepare("
            UPDATE PHONG_TON
            SET So_Phong_Con_Trong = GREATEST(0, Tong_So_Phong - (So_Phong_Da_Dat + :rooms2) - COALESCE(So_Phong_Bao_Tri, 0)),
                So_Phong_Da_Dat    = So_Phong_Da_Dat + :rooms1,
                So_Phong_Giu_Cho   = COALESCE(So_Phong_Giu_Cho, 0) + :rooms_hold
            WHERE Ma_Loai_Phong      = :rid
              AND Ngay_Luu_Tru       = :date
              AND Dung_Ban           = 0
              AND So_Phong_Con_Trong >= :min_avail
              AND (So_Phong_Da_Dat + COALESCE(So_Phong_Bao_Tri, 0) + :min_used) <= Tong_So_Phong
        ");

        foreach ($dates as $date) {
            $lcReserved       = max(0, (int)($lcByDate[$date] ?? 0));
            $requiredMinAvail = $rooms + $lcReserved;
            $stmt->execute([
                ':rooms1'     => $rooms,
                ':rooms_hold' => $rooms,
                ':rooms2'     => $rooms,
                ':rid'        => $roomTypeId,
                ':date'       => $date,
                ':min_avail'  => $requiredMinAvail,
                ':min_used'   => $requiredMinAvail,
            ]);
            if ($stmt->rowCount() === 0) {
                error_log('[inventory] decreaseInventory guard failed for room=' . $roomTypeId . ' date=' . $date . ' lc_reserved=' . $lcReserved);
                if ($ownTransaction && $db->inTransaction()) {
                    $db->rollBack();
                }
                return false;
            }
        }

        if ($ownTransaction) {
            $db->commit();
        }
        return true;

    } catch (Exception $e) {
        error_log('[inventory] decreaseInventory error: ' . $e->getMessage());
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        return false;
    }
}

// ── 4. increaseInventory ──────────────────────────────────────────────────────
/**
 * Hoàn trả tồn phòng khi hủy đặt phòng.
 * Giảm So_Phong_Da_Dat, tăng So_Phong_Con_Trong cho mỗi ngày trong khoảng.
 *
 * @param PDO    $db
 * @param int    $roomTypeId
 * @param string $checkin
 * @param string $checkout
 * @param int    $rooms
 * @return bool
 */
function increaseInventory(PDO $db, int $roomTypeId, string $checkin, string $checkout, int $rooms = 1, bool $wasConfirmedByHotel = false): bool
{
    $dates   = getStayDates($checkin, $checkout);
    if ($roomTypeId <= 0 || $rooms <= 0 || empty($dates)) {
        return false;
    }
    $success = true;

    try {
        if ($db->inTransaction()) {
            $stLock = $db->prepare("
                SELECT Ma_Phong_Ton
                FROM   PHONG_TON
                WHERE  Ma_Loai_Phong = :rid
                  AND  Ngay_Luu_Tru >= :ci
                  AND  Ngay_Luu_Tru  < :co
                ORDER  BY Ngay_Luu_Tru ASC
                FOR UPDATE
            ");
            $stLock->execute([':rid' => $roomTypeId, ':ci' => $checkin, ':co' => $checkout]);
        }
    } catch (Exception $e) {
        error_log('[inventory] increaseInventory lock error: ' . $e->getMessage());
    }

    foreach ($dates as $date) {
        try {
            if ($wasConfirmedByHotel) {
                $stmt = $db->prepare("
                    UPDATE PHONG_TON
                    SET So_Phong_Con_Trong   = GREATEST(0, Tong_So_Phong - GREATEST(0, So_Phong_Da_Dat - :rooms2) - COALESCE(So_Phong_Bao_Tri, 0)),
                        So_Phong_Da_Dat      = GREATEST(0, So_Phong_Da_Dat - :rooms),
                        So_Phong_Da_Xac_Nhan = GREATEST(0, COALESCE(So_Phong_Da_Xac_Nhan, 0) - :rooms_conf)
                    WHERE Ma_Loai_Phong = :rid
                      AND Ngay_Luu_Tru  = :date
                ");
                $stmt->execute([
                    ':rooms2'     => $rooms,
                    ':rooms'      => $rooms,
                    ':rooms_conf' => $rooms,
                    ':rid'        => $roomTypeId,
                    ':date'       => $date,
                ]);
            } else {
                $stmt = $db->prepare("
                    UPDATE PHONG_TON
                    SET So_Phong_Con_Trong = GREATEST(0, Tong_So_Phong - GREATEST(0, So_Phong_Da_Dat - :rooms2) - COALESCE(So_Phong_Bao_Tri, 0)),
                        So_Phong_Da_Dat    = GREATEST(0, So_Phong_Da_Dat - :rooms),
                        So_Phong_Giu_Cho   = GREATEST(0, COALESCE(So_Phong_Giu_Cho, 0) - :rooms_hold)
                    WHERE Ma_Loai_Phong = :rid
                      AND Ngay_Luu_Tru  = :date
                ");
                $stmt->execute([
                    ':rooms2'     => $rooms,
                    ':rooms'      => $rooms,
                    ':rooms_hold' => $rooms,
                    ':rid'        => $roomTypeId,
                    ':date'       => $date,
                ]);
            }
        } catch (Exception $e) {
            error_log('[inventory] increaseInventory error on ' . $date . ': ' . $e->getMessage());
            $success = false;
        }
    }

    return $success;
}

/**
 * [BC83.3] Chuyển số phòng từ trạng thái Giữ chỗ (So_Phong_Giu_Cho) sang Đã xác nhận (So_Phong_Da_Xac_Nhan)
 * khi Đối tác/Khách sạn xác nhận đơn đặt phòng (cho_xac_nhan -> da_xac_nhan).
 */
function confirmHeldInventory(PDO $db, int $roomTypeId, string $checkin, string $checkout, int $rooms = 1): bool
{
    $dates = getStayDates($checkin, $checkout);
    if ($roomTypeId <= 0 || $rooms <= 0 || empty($dates)) {
        return false;
    }

    $stmt = $db->prepare("
        UPDATE PHONG_TON
        SET So_Phong_Giu_Cho     = GREATEST(0, COALESCE(So_Phong_Giu_Cho, 0) - :rooms_hold),
            So_Phong_Da_Xac_Nhan = LEAST(So_Phong_Da_Dat, COALESCE(So_Phong_Da_Xac_Nhan, 0) + :rooms_conf)
        WHERE Ma_Loai_Phong = :rid
          AND Ngay_Luu_Tru  = :date
    ");

    foreach ($dates as $date) {
        $stmt->execute([
            ':rooms_hold' => $rooms,
            ':rooms_conf' => $rooms,
            ':rid'        => $roomTypeId,
            ':date'       => $date,
        ]);
    }
    return true;
}

// ── 6. calculateCancelRefund ──────────────────────────────────────────────────
/**
 * Tính phí hủy và số tiền hoàn dựa trên chính sách demo.
 *
 * Chính sách:
 *   - Hủy trước ngày nhận phòng >= 3 ngày : hoàn 100%
 *   - Hủy trước 1-2 ngày                  : hoàn 50%
 *   - Hủy trong ngày nhận phòng hoặc sau  : hoàn 0%
 *
 * @param string $checkinDate   Y-m-d  ngày nhận phòng
 * @param float  $tongTien      Tổng tiền đơn đặt phòng
 * @return array [
 *   'refund_pct'    => int,    // % hoàn (100 / 50 / 0)
 *   'refund_amount' => float,  // số tiền hoàn
 *   'fee_amount'    => float,  // phí hủy (= tongTien - refund_amount)
 *   'days_before'   => int,    // số ngày trước checkin tính từ hôm nay
 *   'policy_label'  => string, // mô tả chính sách
 * ]
 */
function calculateCancelRefund(string $checkinDate, float $tongTien): array
{
    $today      = strtotime(date('Y-m-d'));
    $checkin    = strtotime($checkinDate);
    $daysBefore = (int)(($checkin - $today) / 86400);

    if ($daysBefore >= 3) {
        $pct   = 100;
        $label = 'Hủy trước ' . $daysBefore . ' ngày – hoàn 100%';
    } elseif ($daysBefore >= 1) {
        $pct   = 50;
        $label = 'Hủy trước ' . $daysBefore . ' ngày – hoàn 50%';
    } else {
        $pct   = 0;
        $label = $daysBefore === 0 ? 'Hủy trong ngày nhận phòng – không hoàn' : 'Đã qua ngày nhận phòng – không hoàn';
    }

    $refundAmount = round($tongTien * $pct / 100);
    $feeAmount    = $tongTien - $refundAmount;

    return [
        'refund_pct'    => $pct,
        'refund_amount' => $refundAmount,
        'fee_amount'    => $feeAmount,
        'days_before'   => $daysBefore,
        'policy_label'  => $label,
    ];
}

/**
 * Lấy tóm tắt tồn phòng cho khoảng ngày (dùng để hiển thị UI).
 *
 * @return array [
 *   'dates' => [ ['date'=>'...','available'=>int,'total'=>int], ... ],
 *   'min_available' => int,
 *   'has_data' => bool,
 * ]
 */
function getInventorySummary(PDO $db, int $roomTypeId, string $checkin, string $checkout, int $excludeBookingId = 0): array
{
    $dates  = getStayDates($checkin, $checkout);
    $result = ['dates' => [], 'min_available' => PHP_INT_MAX, 'raw_min_available' => PHP_INT_MAX, 'has_data' => false];

    if (empty($dates)) return $result;

    try {
        $ph   = implode(',', array_fill(0, count($dates), '?'));
        $args = array_merge([$roomTypeId], $dates);
        $stmt = $db->prepare("
            SELECT pt.Ngay_Luu_Tru, pt.So_Phong_Con_Trong, pt.Tong_So_Phong, pt.So_Phong_Da_Dat,
                   COALESCE(pt.So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri, pt.Dung_Ban
            FROM PHONG_TON pt
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
            JOIN KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
            WHERE pt.Ma_Loai_Phong = ?
              AND pt.Ngay_Luu_Tru IN ($ph)
              AND lp.Trang_Thai = 'active'
              AND k.Trang_Thai  = 'active'
              AND (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') != 'legacy_seed')
            ORDER BY pt.Ngay_Luu_Tru
        ");
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rowMap = [];
        foreach ($rows as $r) {
            $rowMap[$r['Ngay_Luu_Tru']] = $r;
        }

        if (!function_exists('boCountActiveLateCheckoutRoomsByDates') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }
        $lcBatch = function_exists('boCountActiveLateCheckoutRoomsByDates')
            ? boCountActiveLateCheckoutRoomsByDates($db, $roomTypeId, $dates, max(0, $excludeBookingId), false)
            : [];

        foreach ($dates as $date) {
            $lcReserved = (int)($lcBatch[$date]['existing_late_checkout_rooms'] ?? 0);
            if (isset($rowMap[$date])) {
                $r = $rowMap[$date];
                $tong = max(0, (int)$r['Tong_So_Phong']);
                $booked = max(0, (int)$r['So_Phong_Da_Dat']);
                $maint = max(0, (int)($r['So_Phong_Bao_Tri'] ?? 0));
                $rawAvail = (int)$r['Dung_Ban'] ? 0 : max(0, min((int)$r['So_Phong_Con_Trong'], $tong - $booked - $maint));
                $avail = (int)$r['Dung_Ban'] ? 0 : max(0, $rawAvail - $lcReserved);
                $result['dates'][] = [
                    'date'                   => $date,
                    'available'              => $avail,
                    'raw_available'          => $rawAvail,
                    'late_checkout_reserved' => $lcReserved,
                    'total'                  => $tong,
                    'missing'                => false,
                    'stopped'                => (int)$r['Dung_Ban'] === 1,
                ];
                if ($avail < $result['min_available']) $result['min_available'] = $avail;
                if ($rawAvail < $result['raw_min_available']) $result['raw_min_available'] = $rawAvail;
                $result['has_data'] = true;
            } else {
                // Thiếu dữ liệu tồn phòng cho đêm này → không tự gán mặc định, coi available = 0
                $result['dates'][] = [
                    'date'                   => $date,
                    'available'              => 0,
                    'raw_available'          => 0,
                    'late_checkout_reserved' => $lcReserved,
                    'total'                  => 0,
                    'missing'                => true,
                    'stopped'                => false,
                ];
                $result['min_available'] = 0;
                $result['raw_min_available'] = 0;
            }
        }

    } catch (Exception $e) {
        error_log('[inventory] getInventorySummary error: ' . $e->getMessage());
    }

    if ($result['min_available'] === PHP_INT_MAX) $result['min_available'] = 0;
    if ($result['raw_min_available'] === PHP_INT_MAX) $result['raw_min_available'] = 0;
    return $result;
}

// ── 7. checkRoomAvailabilityExtend ───────────────────────────────────────────
/**
 * Kiểm tra tồn phòng CHỈ cho phần ngày gia hạn (old_checkout → new_checkout).
 * Dùng riêng cho nghiệp vụ gia hạn phòng.
 *
 * @param PDO    $db
 * @param int    $roomTypeId
 * @param string $oldCheckout  Y-m-d  ngày trả phòng cũ (= ngày bắt đầu kiểm tra)
 * @param string $newCheckout  Y-m-d  ngày trả phòng mới (= ngày kết thúc, không tính)
 * @param int    $rooms        Số phòng cần gia hạn
 * @return array same shape as checkRoomAvailability()
 */
function checkRoomAvailabilityExtend(
    PDO    $db,
    int    $roomTypeId,
    string $oldCheckout,
    string $newCheckout,
    int    $rooms = 1,
    int    $excludeBookingId = 0
): array {
    // Chỉ kiểm tra từ old_checkout đến new_checkout (không tính new_checkout)
    return checkRoomAvailability($db, $roomTypeId, $oldCheckout, $newCheckout, $rooms, false, $excludeBookingId);
}

// ── 8. checkRoomCapacity & checkRoomCapacityById ─────────────────────────────
/**
 * Kiểm tra sức chứa của loại phòng theo số lượng người lớn, trẻ em và số phòng yêu cầu.
 *
 * Quy tắc:
 *  - Phân biệt rõ So_Nguoi_Lon_Toi_Da và So_Tre_Em_Toi_Da trong bảng LOAI_PHONG.
 *  - KHÔNG tự giả định sức chứa mặc định khi thiếu dữ liệu (NULL, rỗng, <= 0 cho người lớn hoặc < 0 cho trẻ em).
 *  - Tổng sức chứa tối đa của $rooms phòng:
 *      + Người lớn tối đa = So_Nguoi_Lon_Toi_Da * $rooms
 *      + Trẻ em tối đa    = So_Tre_Em_Toi_Da * $rooms
 *  - Chỉ hợp lệ khi $adults <= (So_Nguoi_Lon_Toi_Da * $rooms) VÀ $children <= (So_Tre_Em_Toi_Da * $rooms).
 *
 * @param array|false|null $roomRow   Bản ghi từ bảng LOAI_PHONG
 * @param int              $adults    Số người lớn yêu cầu (>= 1)
 * @param int              $rooms     Số phòng yêu cầu (>= 1)
 * @param int              $children  Số trẻ em yêu cầu (>= 0)
 * @return array [
 *   'available'                         => bool, // TRUE strictly iff state === BO_CAP_VERIFIED_FIT
 *   'reason'                            => string,
 *   'capacity_fit_state'                => string, // VERIFIED_FIT|CONDITIONAL_FIT|UNKNOWN_CAPACITY|NOT_FIT
 *   'allow_instant_booking'             => bool,
 *   'requires_adult_limit_confirmation' => bool,
 *   'badge_vi'                          => string,
 *   'badge_detail_vi'                   => string,
 *   'badge_tone'                        => string,
 *   'max_adults_per_room'               => int|null,
 *   'max_children_per_room'             => int|null,
 *   'max_total_per_room'                => int|null,
 *   'total_max_adults'                  => int,
 *   'total_max_children'                => int,
 *   'total_max_capacity'                => int,
 *   'min_rooms_needed'                  => int,
 *   'message'                           => string,
 *   'fit_result'                        => array|null,
 * ]
 */
function checkRoomCapacity($roomRow, int $adults, int $rooms = 1, int $children = 0): array
{
    if ($adults < 1 || $rooms < 1 || $children < 0 || !is_array($roomRow) || empty($roomRow)) {
        return [
            'available'                         => false,
            'reason'                            => 'invalid_input',
            'capacity_fit_state'                => defined('BO_CAP_NOT_FIT') ? BO_CAP_NOT_FIT : 'NOT_FIT',
            'allow_instant_booking'             => false,
            'requires_adult_limit_confirmation' => false,
            'badge_vi'                          => 'Không đủ sức chứa',
            'badge_detail_vi'                   => 'Thông tin số lượng khách hoặc số phòng không hợp lệ.',
            'badge_tone'                        => 'rose',
            'max_adults_per_room'               => null,
            'max_children_per_room'             => null,
            'max_total_per_room'                => null,
            'total_max_adults'                  => 0,
            'total_max_children'                => 0,
            'total_max_capacity'                => 0,
            'min_rooms_needed'                  => 0,
            'message'                           => 'Thông tin số lượng khách hoặc số phòng không hợp lệ.',
            'fit_result'                        => null,
        ];
    }

    // Bảo vệ dữ liệu trẻ em âm không hợp lệ (nếu cột tồn tại nhưng có giá trị âm)
    $rawMaxChildren = $roomRow['So_Tre_Em_Toi_Da'] ?? null;
    if ($rawMaxChildren !== null && $rawMaxChildren !== '' && (!is_numeric($rawMaxChildren) || (int)$rawMaxChildren < 0)) {
        $rawAInt = (isset($roomRow['So_Nguoi_Lon_Toi_Da']) && is_numeric($roomRow['So_Nguoi_Lon_Toi_Da']) && (int)$roomRow['So_Nguoi_Lon_Toi_Da'] > 0)
            ? (int)$roomRow['So_Nguoi_Lon_Toi_Da'] : null;
        return [
            'available'                         => false,
            'reason'                            => 'missing_capacity_data',
            'capacity_fit_state'                => defined('BO_CAP_UNKNOWN_CAPACITY') ? BO_CAP_UNKNOWN_CAPACITY : 'UNKNOWN_CAPACITY',
            'allow_instant_booking'             => false,
            'requires_adult_limit_confirmation' => true,
            'badge_vi'                          => 'Chưa công bố sức chứa',
            'badge_detail_vi'                   => 'Dữ liệu sức chứa trẻ em không hợp lệ.',
            'badge_tone'                        => 'slate',
            'max_adults_per_room'               => $rawAInt,
            'max_children_per_room'             => null,
            'max_total_per_room'                => null,
            'total_max_adults'                  => $rawAInt !== null ? ($rawAInt * $rooms) : 0,
            'total_max_children'                => 0,
            'total_max_capacity'                => 0,
            'min_rooms_needed'                  => $rawAInt !== null ? (int)ceil($adults / $rawAInt) : 0,
            'message'                           => 'Dữ liệu sức chứa trẻ em không hợp lệ.',
            'fit_result'                        => null,
        ];
    }

    // [BC178 Layer 6] Ủy quyền 100% cho bộ phân loại 4 trạng thái chuẩn (enforce cả Tong_Suc_Chua_Toi_Da!)
    $fit = boClassifyRoomCapacityFit($roomRow, $adults, $children, $rooms);
    $badge = boFormatRoomCapacityBadgeVi($fit, true);

    $state      = (string)$fit['state'];
    $reasonCode = (string)($fit['reason_code'] ?? '');
    $maxA       = $fit['max_adults'];
    $maxC       = $fit['max_children'];
    $effT       = $fit['effective_total'];
    $totalMaxA  = ($maxA !== null) ? ((int)$maxA * $rooms) : 0;
    $totalMaxC  = ($maxC !== null) ? ((int)$maxC * $rooms) : 0;
    $totalMaxT  = ($effT !== null) ? ((int)$effT * $rooms) : 0;
    $minRooms   = (int)($fit['min_rooms_verified'] ?? $fit['min_rooms_conditional'] ?? 0);
    $totalGuest = $adults + $children;

    if ($state === BO_CAP_VERIFIED_FIT) {
        return [
            'available'                         => true,
            'reason'                            => 'ok',
            'capacity_fit_state'                => BO_CAP_VERIFIED_FIT,
            'allow_instant_booking'             => true,
            'requires_adult_limit_confirmation' => false,
            'badge_vi'                          => $badge['label_vi'],
            'badge_detail_vi'                   => $badge['detail_vi'],
            'badge_tone'                        => $badge['tone'],
            'max_adults_per_room'               => $maxA,
            'max_children_per_room'             => $maxC,
            'max_total_per_room'                => $effT,
            'total_max_adults'                  => $totalMaxA,
            'total_max_children'                => $totalMaxC,
            'total_max_capacity'                => $totalMaxT,
            'min_rooms_needed'                  => max(1, $minRooms),
            'message'                           => 'Đủ sức chứa.',
            'fit_result'                        => $fit,
        ];
    }

    if ($state === BO_CAP_CONDITIONAL_FIT) {
        return [
            'available'                         => false,
            'reason'                            => 'conditional_fit_requires_confirmation',
            'capacity_fit_state'                => BO_CAP_CONDITIONAL_FIT,
            'allow_instant_booking'             => false,
            'requires_adult_limit_confirmation' => true,
            'badge_vi'                          => $badge['label_vi'],
            'badge_detail_vi'                   => $badge['detail_vi'],
            'badge_tone'                        => $badge['tone'],
            'max_adults_per_room'               => null,
            'max_children_per_room'             => $maxC,
            'max_total_per_room'                => $effT,
            'total_max_adults'                  => 0,
            'total_max_children'                => $totalMaxC,
            'total_max_capacity'                => $totalMaxT,
            'min_rooms_needed'                  => $minRooms,
            'message'                           => 'Loại phòng chỉ công bố tổng sức chứa (' . $totalMaxT . ' khách cho ' . $rooms . ' phòng) và chưa tách giới hạn người lớn — không hỗ trợ đặt tức thì, vui lòng gửi yêu cầu đặt phòng để khách sạn xác nhận.',
            'fit_result'                        => $fit,
        ];
    }

    if ($state === BO_CAP_UNKNOWN_CAPACITY) {
        return [
            'available'                         => false,
            'reason'                            => 'missing_capacity_data',
            'capacity_fit_state'                => BO_CAP_UNKNOWN_CAPACITY,
            'allow_instant_booking'             => false,
            'requires_adult_limit_confirmation' => true,
            'badge_vi'                          => $badge['label_vi'],
            'badge_detail_vi'                   => $badge['detail_vi'],
            'badge_tone'                        => $badge['tone'],
            'max_adults_per_room'               => null,
            'max_children_per_room'             => $maxC,
            'max_total_per_room'                => null,
            'total_max_adults'                  => 0,
            'total_max_children'                => $totalMaxC,
            'total_max_capacity'                => 0,
            'min_rooms_needed'                  => 0,
            'message'                           => 'Loại phòng này chưa công bố sức chứa người lớn và tổng số khách — không thể đặt trực tiếp, vui lòng gửi yêu cầu tư vấn để khách sạn xác nhận.',
            'fit_result'                        => $fit,
        ];
    }

    // BO_CAP_NOT_FIT
    if ($reasonCode === 'adult_limit_exceeded') {
        $reason = 'exceed_adults';
        $msg    = 'Số lượng khách (' . $adults . ' người lớn) vượt quá sức chứa tối đa của '
            . $rooms . ' phòng (tối đa ' . $totalMaxA . ' người lớn, ' . (int)$maxA . ' người lớn/phòng).';
    } elseif ($reasonCode === 'child_limit_exceeded') {
        if ($maxA !== null && $maxC === null) {
            $reason = 'unverified_child_policy';
            $msg    = 'Chính sách trẻ em của loại phòng này chưa được xác minh — vui lòng gửi yêu cầu để khách sạn xác nhận.';
        } elseif ($maxC !== null && (int)$maxC <= 0) {
            $reason = 'exceed_children';
            $msg    = 'Loại phòng này không hỗ trợ thêm trẻ em.';
        } else {
            $reason = 'exceed_children';
            $msg    = 'Số lượng trẻ em (' . $children . ' trẻ em) vượt quá sức chứa tối đa của '
                . $rooms . ' phòng (tối đa ' . $totalMaxC . ' trẻ em, ' . (int)$maxC . ' trẻ em/phòng).';
        }
    } else {
        $reason = 'exceed_total';
        $msg    = 'Tổng số khách (' . $totalGuest . ' khách: ' . $adults . ' người lớn'
            . ($children > 0 ? ', ' . $children . ' trẻ em' : '')
            . ') vượt tổng sức chứa tối đa của ' . $rooms . ' phòng (tối đa ' . $totalMaxT . ' khách, ' . (int)$effT . ' khách/phòng).';
    }

    return [
        'available'                         => false,
        'reason'                            => $reason,
        'capacity_fit_state'                => BO_CAP_NOT_FIT,
        'allow_instant_booking'             => false,
        'requires_adult_limit_confirmation' => false,
        'badge_vi'                          => $badge['label_vi'],
        'badge_detail_vi'                   => $badge['detail_vi'],
        'badge_tone'                        => $badge['tone'],
        'max_adults_per_room'               => $maxA,
        'max_children_per_room'             => $maxC,
        'max_total_per_room'                => $effT,
        'total_max_adults'                  => $totalMaxA,
        'total_max_children'                => $totalMaxC,
        'total_max_capacity'                => $totalMaxT,
        'min_rooms_needed'                  => $minRooms,
        'message'                           => $msg,
        'fit_result'                        => $fit,
    ];
}

/**
 * Truy vấn LOAI_PHONG theo Ma_Loai_Phong và kiểm tra sức chứa (kèm Tong_Suc_Chua_Toi_Da).
 */
function checkRoomCapacityById(PDO $db, int $roomTypeId, int $adults, int $rooms = 1, int $children = 0): array
{
    if ($roomTypeId <= 0) {
        return checkRoomCapacity(false, $adults, $rooms, $children);
    }
    try {
        $stmt = $db->prepare("
            SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong,
                   So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da,
                   So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban
            FROM   LOAI_PHONG
            WHERE  Ma_Loai_Phong = :rid AND Trang_Thai = 'active'
            LIMIT  1
        ");
        $stmt->execute([':rid' => $roomTypeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return checkRoomCapacity($row, $adults, $rooms, $children);
    } catch (Exception $e) {
        error_log('[capacity] checkRoomCapacityById error: ' . $e->getMessage());
        return checkRoomCapacity(false, $adults, $rooms, $children);
    }
}

// ── 5. QUẢN LÝ LỊCH TỒN PHÒNG THEO NGÀY (ADMIN / HOTEL_ADMIN) ─────────────────

/**
 * Sinh danh sách các ngày từ $startDate đến $endDate (bao gồm cả $endDate).
 * Trả về mảng rỗng nếu định dạng sai, $endDate < $startDate hoặc vượt quá $maxDays.
 */
function getInclusiveDateRange(string $startDate, string $endDate, int $maxDays = 365): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        return [];
    }
    $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    $dtEnd   = DateTimeImmutable::createFromFormat('!Y-m-d', $endDate);
    if (!$dtStart || !$dtEnd || $dtStart->format('Y-m-d') !== $startDate || $dtEnd->format('Y-m-d') !== $endDate) {
        return [];
    }
    if ($dtEnd < $dtStart) {
        return [];
    }
    $diffDays = (int)$dtStart->diff($dtEnd)->days + 1;
    if ($diffDays > $maxDays) {
        return [];
    }

    $dates = [];
    $cur   = $dtStart;
    while ($cur <= $dtEnd) {
        $dates[] = $cur->format('Y-m-d');
        $cur     = $cur->modify('+1 day');
    }
    return $dates;
}

/**
 * Lấy danh sách loại phòng thuộc quyền quản lý của tài khoản hiện tại.
 * - admin / super_admin: quản lý tất cả khách sạn & loại phòng.
 * - hotel_admin: chỉ quản lý khách sạn thuộc DOITAC liên kết với Ma_Nguoi_Dung của mình.
 */
function getManageableRoomTypes(PDO $db, int $userId, string $role): array
{
    if ($userId <= 0) {
        return [];
    }

    if (in_array($role, ['admin', 'super_admin'], true)) {
        $stmt = $db->query("
            SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.So_Luong_Phong, lp.Trang_Thai AS LP_Trang_Thai,
                   k.Ten_Khach_San, k.Ma_Doi_Tac, k.Trang_Thai AS KS_Trang_Thai
            FROM   LOAI_PHONG lp
            JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            ORDER  BY k.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($role === 'hotel_admin') {
        $stmt = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.So_Luong_Phong, lp.Trang_Thai AS LP_Trang_Thai,
                   k.Ten_Khach_San, k.Ma_Doi_Tac, k.Trang_Thai AS KS_Trang_Thai
            FROM   LOAI_PHONG lp
            JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            LEFT JOIN DOITAC d ON d.Ma_Doi_Tac   = k.Ma_Doi_Tac
            WHERE  (d.Ma_Nguoi_Dung = :uid1 AND d.Trang_Thai = 'active')
               OR  EXISTS (
                       SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN pc
                       WHERE pc.Ma_Nguoi_Dung = :uid2 AND pc.Ma_Khach_San = k.Ma_Khach_San
                   )
            ORDER  BY k.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
        ");
        $stmt->execute([':uid1' => $userId, ':uid2' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    return [];
}

/**
 * Kiểm tra quyền quản lý tồn kho đối với một loại phòng cụ thể.
 */
function userCanManageRoomType(PDO $db, int $userId, string $role, int $roomTypeId): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin'], true)) {
        return [
            'allowed' => false,
            'reason'  => 'forbidden_role',
            'message' => 'Tài khoản không có quyền quản lý lịch tồn phòng.',
            'room'    => null,
        ];
    }

    if ($roomTypeId <= 0) {
        return [
            'allowed' => false,
            'reason'  => 'invalid_room_type',
            'message' => 'Mã loại phòng không hợp lệ.',
            'room'    => null,
        ];
    }

    $stmt = $db->prepare("
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.So_Luong_Phong, lp.Trang_Thai AS LP_Trang_Thai,
               k.Ten_Khach_San, k.Ma_Doi_Tac, d.Ma_Nguoi_Dung AS Owner_User_Id, d.Trang_Thai AS DT_Trang_Thai
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k  ON k.Ma_Khach_San = lp.Ma_Khach_San
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac   = k.Ma_Doi_Tac
        WHERE  lp.Ma_Loai_Phong = :rid
        LIMIT  1
    ");
    $stmt->execute([':rid' => $roomTypeId]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$room) {
        return [
            'allowed' => false,
            'reason'  => 'room_not_found',
            'message' => 'Không tìm thấy loại phòng cần quản lý.',
            'room'    => null,
        ];
    }

    if ($role === 'hotel_admin') {
        $ownerId = (int)($room['Owner_User_Id'] ?? 0);
        $isOwner = ($ownerId === $userId && ($room['DT_Trang_Thai'] ?? '') === 'active');
        if (!$isOwner) {
            $stPc = $db->prepare('SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid LIMIT 1');
            $stPc->execute([':uid' => $userId, ':hid' => (int)$room['Ma_Khach_San']]);
            $isOwner = (bool)$stPc->fetchColumn();
        }
        if (!$isOwner) {
            return [
                'allowed' => false,
                'reason'  => 'not_hotel_owner',
                'message' => 'Bạn không có quyền sửa tồn kho của khách sạn không thuộc quyền quản lý.',
                'room'    => null,
            ];
        }
    }

    return [
        'allowed' => true,
        'reason'  => 'ok',
        'message' => 'Hợp lệ.',
        'room'    => $room,
    ];
}

/**
 * Lấy lịch tồn phòng theo từng ngày trong khoảng [startDate, endDate].
 * KHÔNG tự sinh bản ghi PHONG_TON giả cho các ngày chưa mở bán.
 */
function getRoomInventoryCalendar(PDO $db, int $roomTypeId, string $startDate, string $endDate): array
{
    $dates = getInclusiveDateRange($startDate, $endDate, 90);
    if ($roomTypeId <= 0 || empty($dates)) {
        return [];
    }

    $stmt = $db->prepare("
        SELECT pt.Ma_Phong_Ton, pt.Ma_Loai_Phong, pt.Ngay_Luu_Tru,
               pt.Tong_So_Phong, pt.So_Phong_Da_Dat,
               COALESCE(pt.So_Phong_Giu_Cho, 0) AS So_Phong_Giu_Cho,
               COALESCE(pt.So_Phong_Da_Xac_Nhan, 0) AS So_Phong_Da_Xac_Nhan,
               COALESCE(pt.So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               pt.So_Phong_Con_Trong, pt.Dung_Ban,
               COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat,
               pt.Nguoi_Cap_Nhat, pt.Thoi_Gian_Cap_Nhat,
               u.Ho_Ten AS Ten_Nguoi_Cap_Nhat, u.Email AS Email_Nguoi_Cap_Nhat
        FROM   PHONG_TON pt
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = pt.Nguoi_Cap_Nhat
        WHERE  pt.Ma_Loai_Phong = :rid
          AND  pt.Ngay_Luu_Tru >= :sd
          AND  pt.Ngay_Luu_Tru <= :ed
        ORDER  BY pt.Ngay_Luu_Tru ASC
    ");
    $stmt->execute([
        ':rid' => $roomTypeId,
        ':sd'  => $startDate,
        ':ed'  => $endDate,
    ]);
    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $existing[$row['Ngay_Luu_Tru']] = $row;
    }

    if (!function_exists('boCountActiveLateCheckoutRoomsByDates') && is_file(__DIR__ . '/service-functions.php')) {
        require_once __DIR__ . '/service-functions.php';
    }
    $lcBatch = function_exists('boCountActiveLateCheckoutRoomsByDates')
        ? boCountActiveLateCheckoutRoomsByDates($db, $roomTypeId, $dates, 0, false)
        : [];

    $calendar = [];
    foreach ($dates as $d) {
        $lcReserved = (int)($lcBatch[$d]['existing_late_checkout_rooms'] ?? 0);
        $lcIds      = (array)($lcBatch[$d]['booking_ids'] ?? []);
        if (isset($existing[$d])) {
            $r = $existing[$d];
            $rawAvail = ((int)$r['Dung_Ban'] === 1) ? 0 : max(0, (int)$r['So_Phong_Con_Trong']);
            $calendar[] = [
                'ngay'                           => $d,
                'has_record'                     => true,
                'ma_phong_ton'                   => (int)$r['Ma_Phong_Ton'],
                'tong_so_phong'                  => (int)$r['Tong_So_Phong'],
                'so_phong_da_dat'                => (int)$r['So_Phong_Da_Dat'],
                'so_phong_giu_cho'               => (int)$r['So_Phong_Giu_Cho'],
                'so_phong_da_xac_nhan'           => (int)$r['So_Phong_Da_Xac_Nhan'],
                'so_phong_bao_tri'               => (int)$r['So_Phong_Bao_Tri'],
                'so_phong_con_trong'             => (int)$r['So_Phong_Con_Trong'],
                'late_checkout_reserved_rooms'   => $lcReserved,
                'late_checkout_booking_ids'      => $lcIds,
                'effective_available_for_arrival'=> ((int)$r['Dung_Ban'] === 1) ? 0 : max(0, $rawAvail - $lcReserved),
                'dung_ban'                       => (int)$r['Dung_Ban'],
                'nguon_cap_nhat'                 => (string)$r['Nguon_Cap_Nhat'],
                'nguoi_cap_nhat_id'              => $r['Nguoi_Cap_Nhat'] !== null ? (int)$r['Nguoi_Cap_Nhat'] : null,
                'ten_nguoi_cap_nhat'             => $r['Ten_Nguoi_Cap_Nhat'] ?? null,
                'email_nguoi_cap_nhat'           => $r['Email_Nguoi_Cap_Nhat'] ?? null,
                'thoi_gian_cap_nhat'             => $r['Thoi_Gian_Cap_Nhat'],
                'trang_thai_ban'                 => ((int)$r['Dung_Ban'] === 1) ? 'stopped' : 'open',
            ];
        } else {
            $calendar[] = [
                'ngay'                           => $d,
                'has_record'                     => false,
                'ma_phong_ton'                   => null,
                'tong_so_phong'                  => null,
                'so_phong_da_dat'                => null,
                'so_phong_giu_cho'               => 0,
                'so_phong_da_xac_nhan'           => 0,
                'so_phong_con_trong'             => null,
                'late_checkout_reserved_rooms'   => $lcReserved,
                'late_checkout_booking_ids'      => $lcIds,
                'effective_available_for_arrival'=> 0,
                'dung_ban'                       => null,
                'nguon_cap_nhat'                 => null,
                'thoi_gian_cap_nhat'             => null,
                'trang_thai_ban'                 => 'uninitialized',
            ];
        }
    }
    return $calendar;
}

/**
 * Thực hiện thao tác quản lý tồn phòng theo ngày hoặc khoảng ngày:
 *  - open_sell   : Mở bán / cập nhật số phòng có thể bán (Tong_So_Phong) cho khoảng ngày [start_date, end_date].
 *  - stop_sell   : Dừng bán (Dung_Ban = 1) cho khoảng ngày.
 *  - reopen_sell : Mở bán lại (Dung_Ban = 0) cho các ngày đã mở bán trước đó.
 *
 * Quy tắc an toàn bắt buộc:
 *  1. Kiểm tra phân quyền & quyền sở hữu khách sạn (userCanManageRoomType).
 *  2. Không cho phép chỉnh sửa trực tiếp So_Phong_Da_Dat (luôn giữ nguyên từ DB hoặc 0 nếu tạo mới).
 *  3. Không cho phép Tong_So_Phong > LOAI_PHONG.So_Luong_Phong (số phòng thực tế).
 *  4. Không cho phép giảm Tong_So_Phong < So_Phong_Da_Dat.
 *  5. Không tự sinh bản ghi giả cho ngày khác ngoài phạm vi thao tác rõ ràng của người có quyền.
 */
function manageRoomInventoryRange(PDO $db, int $userId, string $role, array $input): array
{
    $roomTypeId = (int)($input['room_type_id'] ?? 0);
    $action     = trim((string)($input['action'] ?? ''));
    $startDate  = trim((string)($input['start_date'] ?? ''));
    $endDate    = trim((string)($input['end_date'] ?? $startDate));

    // Chặn tuyệt đối nếu cố tình gửi tham số chỉnh sửa So_Phong_Da_Dat / giữ chỗ / đã xác nhận
    foreach (['so_phong_da_dat', 'da_dat', 'booked', 'so_phong_giu_cho', 'so_phong_da_xac_nhan'] as $roKey) {
        if (array_key_exists($roKey, $input) && trim((string)$input[$roKey]) !== '') {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'booked_count_readonly',
                'message'     => 'Không được phép chỉnh sửa trực tiếp số phòng đã đặt / giữ chỗ / đã xác nhận (dữ liệu chỉ đọc từ đơn đặt phòng).',
            ];
        }
    }

    $perm = userCanManageRoomType($db, $userId, $role, $roomTypeId);
    if (!$perm['allowed']) {
        $status = in_array($perm['reason'], ['forbidden_role', 'not_hotel_owner'], true) ? 403 : 404;
        return [
            'success'     => false,
            'http_status' => $status,
            'reason'      => $perm['reason'],
            'message'     => $perm['message'],
        ];
    }

    $room         = $perm['room'];
    $physicalMax  = (int)($room['So_Luong_Phong'] ?? 0);
    if ($physicalMax <= 0) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_physical_rooms',
            'message'     => 'Loại phòng chưa cấu hình số lượng phòng thực tế hợp lệ (LOAI_PHONG.So_Luong_Phong).',
        ];
    }

    if (!in_array($action, ['open_sell', 'stop_sell', 'reopen_sell'], true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_action',
            'message'     => 'Thao tác quản lý tồn phòng không hợp lệ.',
        ];
    }

    $dates = getInclusiveDateRange($startDate, $endDate, 365);
    if (empty($dates)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_date_range',
            'message'     => 'Khoảng ngày không hợp lệ (định dạng YYYY-MM-DD, ngày kết thúc >= ngày bắt đầu, tối đa 365 ngày).',
        ];
    }

    $requestedTotal = null;
    $requestedMaint = 0;
    if ($action === 'open_sell') {
        $rawTotal = $input['tong_so_phong'] ?? null;
        if ($rawTotal === null || !preg_match('/^\d+$/', trim((string)$rawTotal))) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_total_rooms',
                'message'     => 'Số phòng có thể bán phải là số nguyên dương.',
            ];
        }
        $requestedTotal = (int)$rawTotal;
        if ($requestedTotal < 1) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'total_rooms_below_one',
                'message'     => 'Số phòng mở bán phải lớn hơn hoặc bằng 1 (nếu muốn ngừng nhận khách, hãy chọn Dừng bán).',
            ];
        }
        if ($requestedTotal > $physicalMax) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'exceeds_physical_rooms',
                'message'     => 'Số phòng mở bán (' . $requestedTotal . ') không được vượt quá tổng số phòng thực tế của loại phòng (' . $physicalMax . ' phòng).',
            ];
        }

        $rawMaint = array_key_exists('so_phong_bao_tri', $input) ? trim((string)$input['so_phong_bao_tri']) : '0';
        if ($rawMaint === '') {
            $rawMaint = '0';
        }
        if (!preg_match('/^\d+$/', $rawMaint)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_maint_rooms',
                'message'     => 'Số phòng bảo trì / chặn bán phải là số nguyên không âm (>= 0).',
            ];
        }
        $requestedMaint = (int)$rawMaint;
        if ($requestedMaint > $requestedTotal) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'maint_exceeds_total',
                'message'     => 'Số phòng bảo trì / chặn (' . $requestedMaint . ') không được vượt quá tổng phòng mở bán (' . $requestedTotal . ').',
            ];
        }
    }

    $ownTx = !$db->inTransaction();
    $useSp = false;
    $rollbackRange = static function () use ($db, &$ownTx, &$useSp): void {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
            $ownTx = false;
        } elseif ($useSp && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_inv_range_sp');
                $db->exec('RELEASE SAVEPOINT bo_inv_range_sp');
            } catch (Throwable $spErr) {
            }
            $useSp = false;
        }
    };

    try {
        if ($ownTx) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT bo_inv_range_sp');
            $useSp = true;
        }

        if (!function_exists('boAssertInventoryUpdateRespectsLateCheckout') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }

        $stmtLock = $db->prepare("
            SELECT Ma_Phong_Ton, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat, COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri, So_Phong_Con_Trong, Dung_Ban
            FROM   PHONG_TON
            WHERE  Ma_Loai_Phong = :rid
              AND  Ngay_Luu_Tru >= :sd
              AND  Ngay_Luu_Tru <= :ed
            ORDER  BY Ngay_Luu_Tru ASC
            FOR UPDATE
        ");
        $stmtLock->execute([
            ':rid' => $roomTypeId,
            ':sd'  => $startDate,
            ':ed'  => $endDate,
        ]);

        $existingByDate = [];
        foreach ($stmtLock->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existingByDate[$row['Ngay_Luu_Tru']] = $row;
        }

        $sourceTag = in_array($role, ['hotel_admin', 'doi_tac'], true) ? 'partner_portal' : 'admin_manual';
        $stmtInsert = $db->prepare("
            INSERT INTO PHONG_TON (Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Bao_Tri, So_Phong_Con_Trong, Dung_Ban, Nguon_Cap_Nhat, Nguoi_Cap_Nhat, Thoi_Gian_Cap_Nhat)
            VALUES (:rid, :ngay, :tong, 0, :bao_tri, :trong, :dung_ban, :src, :uid, NOW())
        ");
        $stmtUpdate = $db->prepare("
            UPDATE PHONG_TON
            SET Tong_So_Phong      = :tong,
                So_Phong_Bao_Tri   = :bao_tri,
                So_Phong_Con_Trong = :trong,
                Dung_Ban           = :dung_ban,
                Nguon_Cap_Nhat     = :src,
                Nguoi_Cap_Nhat     = :uid,
                Thoi_Gian_Cap_Nhat = NOW()
            WHERE Ma_Phong_Ton     = :id
        ");
        $stmtLogInv = $db->prepare("
            INSERT INTO LICH_SU_TON_PHONG (
                Ma_Loai_Phong, Ngay_Luu_Tru,
                Tong_So_Phong_Truoc, Tong_So_Phong_Sau,
                So_Phong_Trong_Truoc, So_Phong_Trong_Sau,
                Dung_Ban_Sau, Nguon_Cap_Nhat, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :ngay, :t_pre, :t_post, :a_pre, :a_post, :db_post, :src, :uid, :role, :note
            )
        ");

        $createdCount           = 0;
        $updatedCount           = 0;
        $protectedLcStopDates   = [];

        foreach ($dates as $d) {
            $cur = $existingByDate[$d] ?? null;
            $tPre = $cur ? (int)$cur['Tong_So_Phong'] : null;
            $aPre = $cur ? (int)$cur['So_Phong_Con_Trong'] : null;
            $mPre = $cur ? (int)($cur['So_Phong_Bao_Tri'] ?? 0) : 0;
            $dLabel = date('d/m/Y', strtotime($d));

            if ($action === 'open_sell') {
                $booked = $cur ? (int)$cur['So_Phong_Da_Dat'] : 0;
                $maint  = $requestedMaint;
                if ($requestedTotal < $booked) {
                    $rollbackRange();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'below_booked_count',
                        'message'     => 'Không thể giảm tổng phòng ngày ' . $dLabel . ' xuống ' . $requestedTotal
                            . ' vì đã có ' . $booked . ' phòng được đặt. Đã hoàn tác toàn bộ thay đổi.',
                    ];
                }
                if ($booked + $maint > $requestedTotal) {
                    $rollbackRange();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'below_booked_plus_maint',
                        'message'     => 'Ngày ' . $dLabel . ': Đã đặt (' . $booked . ') + Bảo trì/Chặn (' . $maint
                            . ') không được vượt quá Tổng phòng mở bán (' . $requestedTotal . '). Đã hoàn tác toàn bộ thay đổi.',
                    ];
                }
                $avail = $requestedTotal - $booked - $maint;

                // [BC165 — DIRECTION 2B] Chặn giảm phòng còn trống thấp hơn số phòng đã cam kết Trả phòng muộn 15:00 (#96)
                if (function_exists('boAssertInventoryUpdateRespectsLateCheckout')) {
                    $lcGuard = boAssertInventoryUpdateRespectsLateCheckout($db, $roomTypeId, $d, $avail, 0, 0, true);
                    if (empty($lcGuard['ok'])) {
                        $rollbackRange();
                        return [
                            'success'                       => false,
                            'http_status'                   => 409,
                            'reason'                        => 'below_committed_late_checkout',
                            'blocking_date'                 => $d,
                            'committed_late_checkout_rooms' => (int)($lcGuard['committed_late_checkout_rooms'] ?? 0),
                            'committed_booking_ids'         => (array)($lcGuard['committed_booking_ids'] ?? []),
                            'message'                       => (string)$lcGuard['message'],
                        ];
                    }
                }

                if ($cur) {
                    $stmtUpdate->execute([
                        ':tong'     => $requestedTotal,
                        ':bao_tri'  => $maint,
                        ':trong'    => $avail,
                        ':dung_ban' => 0,
                        ':src'      => $sourceTag,
                        ':uid'      => $userId,
                        ':id'       => (int)$cur['Ma_Phong_Ton'],
                    ]);
                    $updatedCount++;
                } else {
                    $stmtInsert->execute([
                        ':rid'      => $roomTypeId,
                        ':ngay'     => $d,
                        ':tong'     => $requestedTotal,
                        ':bao_tri'  => $maint,
                        ':trong'    => $avail,
                        ':dung_ban' => 0,
                        ':src'      => $sourceTag,
                        ':uid'      => $userId,
                    ]);
                    $createdCount++;
                }
                $noteParts = ['open_sell'];
                if ($maint !== $mPre || $maint > 0) {
                    $noteParts[] = "bao_tri:{$mPre}->{$maint}";
                }
                $stmtLogInv->execute([
                    ':rid' => $roomTypeId, ':ngay' => $d,
                    ':t_pre' => $tPre, ':t_post' => $requestedTotal,
                    ':a_pre' => $aPre, ':a_post' => $avail,
                    ':db_post' => 0, ':src' => $sourceTag, ':uid' => $userId, ':role' => $role,
                    ':note' => mb_substr(implode(' | ', $noteParts), 0, 255, 'UTF-8'),
                ]);
            } elseif ($action === 'stop_sell') {
                $stopNoteParts = ['stop_sell'];
                if ($cur) {
                    $tong   = (int)$cur['Tong_So_Phong'];
                    $booked = (int)$cur['So_Phong_Da_Dat'];
                    $maint  = (int)($cur['So_Phong_Bao_Tri'] ?? 0);
                    $avail  = max(0, $tong - $booked - $maint);
                } else {
                    $tong  = $physicalMax;
                    $booked = 0;
                    $maint = 0;
                    $avail = $physicalMax;
                }

                // [BC165 — DIRECTION 2B] Bảo vệ quỹ phòng quay vòng #96 khi dừng bán
                if (function_exists('boAssertInventoryUpdateRespectsLateCheckout')) {
                    $lcGuard = boAssertInventoryUpdateRespectsLateCheckout($db, $roomTypeId, $d, $avail, 1, 0, true);
                    if (empty($lcGuard['ok'])) {
                        $rollbackRange();
                        return [
                            'success'                       => false,
                            'http_status'                   => 409,
                            'reason'                        => 'below_committed_late_checkout',
                            'blocking_date'                 => $d,
                            'committed_late_checkout_rooms' => (int)($lcGuard['committed_late_checkout_rooms'] ?? 0),
                            'committed_booking_ids'         => (array)($lcGuard['committed_booking_ids'] ?? []),
                            'message'                       => (string)$lcGuard['message'],
                        ];
                    }
                    if (!empty($lcGuard['stop_sell_protects_late_checkout'])) {
                        $cLc = (int)$lcGuard['committed_late_checkout_rooms'];
                        $stopNoteParts[] = "bao_ve_tra_muon_96:{$cLc}";
                        $protectedLcStopDates[$d] = $cLc;
                    }
                }

                if ($cur) {
                    $stmtUpdate->execute([
                        ':tong'     => $tong,
                        ':bao_tri'  => $maint,
                        ':trong'    => $avail,
                        ':dung_ban' => 1,
                        ':src'      => $sourceTag,
                        ':uid'      => $userId,
                        ':id'       => (int)$cur['Ma_Phong_Ton'],
                    ]);
                    $updatedCount++;
                } else {
                    $stmtInsert->execute([
                        ':rid'      => $roomTypeId,
                        ':ngay'     => $d,
                        ':tong'     => $tong,
                        ':bao_tri'  => 0,
                        ':trong'    => $avail,
                        ':dung_ban' => 1,
                        ':src'      => $sourceTag,
                        ':uid'      => $userId,
                    ]);
                    $createdCount++;
                }
                $stmtLogInv->execute([
                    ':rid' => $roomTypeId, ':ngay' => $d,
                    ':t_pre' => $tPre, ':t_post' => $tong,
                    ':a_pre' => $aPre, ':a_post' => $avail,
                    ':db_post' => 1, ':src' => $sourceTag, ':uid' => $userId, ':role' => $role,
                    ':note' => mb_substr(implode(' | ', $stopNoteParts), 0, 255, 'UTF-8'),
                ]);
            } elseif ($action === 'reopen_sell') {
                if (!$cur) {
                    $rollbackRange();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'uninitialized_date_reopen',
                        'message'     => 'Ngày ' . $dLabel . ' chưa được mở bán trong lịch tồn phòng. Vui lòng dùng thao tác "Mở bán" để thiết lập số phòng bán.',
                    ];
                }
                $tong   = min($physicalMax, (int)$cur['Tong_So_Phong']);
                $booked = (int)$cur['So_Phong_Da_Dat'];
                $maint  = (int)($cur['So_Phong_Bao_Tri'] ?? 0);
                if ($booked + $maint > $tong) {
                    $rollbackRange();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'below_booked_plus_maint',
                        'message'     => 'Ngày ' . $dLabel . ': Không thể mở bán lại vì Đã đặt (' . $booked . ') + Bảo trì (' . $maint . ') vượt quá Tổng phòng (' . $tong . ').',
                    ];
                }
                $avail  = $tong - $booked - $maint;

                if (function_exists('boAssertInventoryUpdateRespectsLateCheckout')) {
                    $lcGuard = boAssertInventoryUpdateRespectsLateCheckout($db, $roomTypeId, $d, $avail, 0, 0, true);
                    if (empty($lcGuard['ok'])) {
                        $rollbackRange();
                        return [
                            'success'                       => false,
                            'http_status'                   => 409,
                            'reason'                        => 'below_committed_late_checkout',
                            'blocking_date'                 => $d,
                            'committed_late_checkout_rooms' => (int)($lcGuard['committed_late_checkout_rooms'] ?? 0),
                            'committed_booking_ids'         => (array)($lcGuard['committed_booking_ids'] ?? []),
                            'message'                       => (string)$lcGuard['message'],
                        ];
                    }
                }

                $stmtUpdate->execute([
                    ':tong'     => $tong,
                    ':bao_tri'  => $maint,
                    ':trong'    => $avail,
                    ':dung_ban' => 0,
                    ':src'      => $sourceTag,
                    ':uid'      => $userId,
                    ':id'       => (int)$cur['Ma_Phong_Ton'],
                ]);
                $updatedCount++;
                $stmtLogInv->execute([
                    ':rid' => $roomTypeId, ':ngay' => $d,
                    ':t_pre' => $tPre, ':t_post' => $tong,
                    ':a_pre' => $aPre, ':a_post' => $avail,
                    ':db_post' => 0, ':src' => $sourceTag, ':uid' => $userId, ':role' => $role, ':note' => 'reopen_sell',
                ]);
            }
        }

        if ($ownTx) {
            $db->commit();
            $ownTx = false;
        } elseif ($useSp) {
            $db->exec('RELEASE SAVEPOINT bo_inv_range_sp');
            $useSp = false;
        }
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        $actionLabel = match ($action) {
            'open_sell'   => 'Mở bán / Cập nhật số phòng (' . $requestedTotal . ' phòng)',
            'stop_sell'   => 'Dừng bán',
            'reopen_sell' => 'Mở bán lại',
        };
        $lcNoteMsg = '';
        if (!empty($protectedLcStopDates)) {
            $lcNoteMsg = ' (Đã bảo toàn quỹ phòng dự phòng cho các suất Trả phòng muộn 15:00 #96 đang có trên ' . count($protectedLcStopDates) . ' ngày.)';
        }

        return [
            'success'                      => true,
            'http_status'                  => 200,
            'reason'                       => 'ok',
            'affected_dates'               => count($dates),
            'created_count'                => $createdCount,
            'updated_count'                => $updatedCount,
            'late_checkout_protected_dates'=> $protectedLcStopDates,
            'message'                      => sprintf(
                '%s thành công cho %d ngày (%s đến %s): thêm mới %d ngày, cập nhật %d ngày.%s',
                $actionLabel,
                count($dates),
                date('d/m/Y', strtotime($startDate)),
                date('d/m/Y', strtotime($endDate)),
                $createdCount,
                $updatedCount,
                $lcNoteMsg
            ),
        ];
    } catch (Exception $e) {
        $rollbackRange();
        error_log('[inventory-manage] error: ' . $e->getMessage());
        return [
            'success'     => false,
            'http_status' => 500,
            'reason'      => 'db_error',
            'message'     => 'Lỗi hệ thống khi cập nhật lịch tồn phòng.',
        ];
    }
}

/**
 * [BC157 & BC158] Lưu lưới vận hành tồn phòng (Planner Grid — Hình 5.21) theo từng ô (Ma_Loai_Phong, Ngay_Luu_Tru).
 * Bảo toàn 100% quy tắc an toàn:
 *  - Kiểm tra quyền từng loại phòng (403/404).
 *  - Chặn tuyệt đối tham số giả mạo So_Phong_Da_Dat / giữ chỗ / đã xác nhận (400 + rollback).
 *  - Khóa dòng FOR UPDATE theo thứ tự xác định (Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC) chống deadlock khi khách đặt đồng thời.
 *  - Một giao dịch duy nhất: sai bất kỳ ô nào -> FULL ROLLBACK toàn bộ lưới & nhật ký LICH_SU_TON_PHONG.
 */
function saveRoomInventoryPlannerGrid(PDO $db, int $userId, string $role, array $gridCells): array
{
    if (empty($gridCells) || !is_array($gridCells)) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'empty_grid', 'message' => 'Không có dữ liệu lịch tồn phòng để lưu.'];
    }

    // Chuẩn hóa & sắp xếp (rid ASC, date ASC) trước khi khóa dòng để loại bỏ nguy cơ deadlock với luồng đặt phòng
    $orderedGrid = [];
    foreach ($gridCells as $rawRid => $dateMap) {
        $rid = (int)$rawRid;
        if (!is_array($dateMap)) {
            continue;
        }
        $orderedDates = $dateMap;
        ksort($orderedDates, SORT_STRING);
        $orderedGrid[$rid] = $orderedDates;
    }
    ksort($orderedGrid, SORT_NUMERIC);

    if (empty($orderedGrid)) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'empty_grid', 'message' => 'Không có dữ liệu lịch tồn phòng hợp lệ để lưu.'];
    }

    $permCache = [];
    foreach ($orderedGrid as $rid => $dateMap) {
        $perm = userCanManageRoomType($db, $userId, $role, (int)$rid);
        if (empty($perm['allowed'])) {
            $http = in_array($perm['reason'], ['forbidden_role', 'not_hotel_owner'], true) ? 403 : 404;
            return ['success' => false, 'http_status' => $http, 'reason' => $perm['reason'], 'message' => $perm['message']];
        }
        $permCache[(int)$rid] = $perm['room'];
    }

    $ownTx = !$db->inTransaction();
    $useSp = false;
    $rollbackGrid = static function () use ($db, &$ownTx, &$useSp): void {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
            $ownTx = false;
        } elseif ($useSp && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_inv_grid_sp');
                $db->exec('RELEASE SAVEPOINT bo_inv_grid_sp');
            } catch (Throwable $spErr) {
            }
            $useSp = false;
        }
    };

    try {
        if ($ownTx) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT bo_inv_grid_sp');
            $useSp = true;
        }

        if (!function_exists('boAssertInventoryUpdateRespectsLateCheckout') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }

        $sourceTag = in_array($role, ['hotel_admin', 'doi_tac'], true) ? 'partner_portal' : 'admin_manual';
        $stLock = $db->prepare("
            SELECT Ma_Phong_Ton, Tong_So_Phong, So_Phong_Da_Dat, COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri, So_Phong_Con_Trong, Dung_Ban
            FROM PHONG_TON
            WHERE Ma_Loai_Phong = :rid AND Ngay_Luu_Tru = :d
            LIMIT 1 FOR UPDATE
        ");
        $stInsert = $db->prepare("
            INSERT INTO PHONG_TON (Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Bao_Tri, So_Phong_Con_Trong, Dung_Ban, Nguon_Cap_Nhat, Nguoi_Cap_Nhat, Thoi_Gian_Cap_Nhat)
            VALUES (:rid, :ngay, :tong, 0, :bao_tri, :trong, :dung_ban, :src, :uid, NOW())
        ");
        $stUpdate = $db->prepare("
            UPDATE PHONG_TON
            SET Tong_So_Phong      = :tong,
                So_Phong_Bao_Tri   = :bao_tri,
                So_Phong_Con_Trong = :trong,
                Dung_Ban           = :dung_ban,
                Nguon_Cap_Nhat     = :src,
                Nguoi_Cap_Nhat     = :uid,
                Thoi_Gian_Cap_Nhat = NOW()
            WHERE Ma_Phong_Ton     = :id
        ");
        $stLog = $db->prepare("
            INSERT INTO LICH_SU_TON_PHONG (
                Ma_Loai_Phong, Ngay_Luu_Tru,
                Tong_So_Phong_Truoc, Tong_So_Phong_Sau,
                So_Phong_Trong_Truoc, So_Phong_Trong_Sau,
                Dung_Ban_Sau, Nguon_Cap_Nhat, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :ngay, :t_pre, :t_post, :a_pre, :a_post, :db_post, :src, :uid, :role, :note
            )
        ");

        $changedCount = 0;

        foreach ($orderedGrid as $rid => $dateMap) {
            if (!isset($permCache[$rid]) || !is_array($dateMap)) {
                continue;
            }
            $room        = $permCache[$rid];
            $physicalMax = (int)($room['So_Luong_Phong'] ?? 0);
            $roomName    = (string)($room['Ten_Loai_Phong'] ?? ('#' . $rid));

            foreach ($dateMap as $rawDate => $cell) {
                $d = trim((string)$rawDate);
                if (!validateStrictYmdDate($d) || !is_array($cell)) {
                    $rollbackGrid();
                    return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_date', 'message' => "Ngày lưu trú không hợp lệ ({$d}) tại {$roomName}. Đã hoàn tác toàn bộ thay đổi."];
                }
                $dLabel = date('d/m/Y', strtotime($d));

                // Chặn tuyệt đối mọi trường chỉ đọc do client tự chèn vào request POST
                foreach (['so_phong_da_dat', 'da_dat', 'booked', 'so_phong_giu_cho', 'so_phong_da_xac_nhan'] as $roKey) {
                    if (array_key_exists($roKey, $cell) && trim((string)$cell[$roKey]) !== '') {
                        $rollbackGrid();
                        return [
                            'success'     => false,
                            'http_status' => 400,
                            'reason'      => 'booked_count_readonly',
                            'message'     => "Không được phép chỉnh sửa trực tiếp số phòng đã đặt tại {$roomName} ngày {$dLabel}. Đã hoàn tác toàn bộ thay đổi.",
                        ];
                    }
                }

                $rawTong  = trim((string)($cell['tong'] ?? ''));
                $rawBlock = array_key_exists('chan', $cell) ? trim((string)$cell['chan']) : '0';
                $dungBan  = !empty($cell['dung_ban']) ? 1 : 0;

                // Khóa dòng hiện tại bằng FOR UPDATE trước khi validate & cập nhật
                $stLock->execute([':rid' => $rid, ':d' => $d]);
                $cur    = $stLock->fetch(PDO::FETCH_ASSOC) ?: null;
                $booked = $cur ? (int)$cur['So_Phong_Da_Dat'] : 0;

                if ($rawTong === '') {
                    if ($cur) {
                        $rollbackGrid();
                        return [
                            'success'     => false,
                            'http_status' => 400,
                            'reason'      => 'empty_existing_total',
                            'message'     => "Tổng số phòng ngày {$dLabel} ({$roomName}) không được để trống vì ngày này đã khởi tạo tồn kho. Đã hoàn tác toàn bộ thay đổi.",
                        ];
                    }
                    if ($dungBan === 1 || ($rawBlock !== '' && $rawBlock !== '0')) {
                        $rollbackGrid();
                        return [
                            'success'     => false,
                            'http_status' => 400,
                            'reason'      => 'missing_total_for_action',
                            'message'     => "Vui lòng nhập Tổng số phòng cho {$roomName} ngày {$dLabel} trước khi đặt Chặn/Bảo trì hoặc Dừng bán. Đã hoàn tác toàn bộ thay đổi.",
                        ];
                    }
                    continue; // Ô chưa khởi tạo và người dùng không thao tác
                }

                if ($rawBlock === '') {
                    $rawBlock = '0';
                }

                if (!preg_match('/^\d+$/', $rawTong) || !preg_match('/^\d+$/', $rawBlock)) {
                    $rollbackGrid();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'invalid_room_number',
                        'message'     => "Giá trị số phòng không hợp lệ (không nhận số âm hoặc ký tự chữ) tại {$roomName} ngày {$dLabel}. Đã hoàn tác toàn bộ thay đổi.",
                    ];
                }
                $tong  = (int)$rawTong;
                $block = (int)$rawBlock;

                if ($physicalMax <= 0) {
                    $rollbackGrid();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'invalid_physical_rooms',
                        'message'     => "Loại phòng {$roomName} chưa cấu hình tổng số phòng vật lý hợp lệ. Đã hoàn tác toàn bộ thay đổi.",
                    ];
                }
                if ($tong < 1 || $tong > $physicalMax) {
                    $rollbackGrid();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => ($tong < 1 ? 'total_rooms_below_one' : 'exceeds_physical_rooms'),
                        'message'     => "Tổng phòng ngày {$dLabel} ({$roomName}) phải từ 1 đến {$physicalMax} phòng (nếu muốn ngừng nhận khách, hãy bật Dừng bán). Đã hoàn tác toàn bộ thay đổi.",
                    ];
                }
                if ($tong < $booked) {
                    $rollbackGrid();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'below_booked_count',
                        'message'     => "Không thể đặt tổng phòng ngày {$dLabel} ({$roomName}) là {$tong} vì đã có {$booked} phòng được đặt. Đã hoàn tác toàn bộ thay đổi.",
                    ];
                }
                if ($booked + $block > $tong) {
                    $rollbackGrid();
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'below_booked_plus_maint',
                        'message'     => "Ngày {$dLabel} ({$roomName}): Đã đặt ({$booked}) + Chặn/Bảo trì ({$block}) không được vượt quá Tổng phòng ({$tong}). Đã hoàn tác toàn bộ thay đổi.",
                    ];
                }

                $avail = $tong - $booked - $block;

                // [BC165 — DIRECTION 2B] Chặn giảm phòng còn trống thấp hơn số phòng đã cam kết Trả phòng muộn 15:00 (#96)
                $lcStopNote = '';
                if (function_exists('boAssertInventoryUpdateRespectsLateCheckout')) {
                    $lcGuard = boAssertInventoryUpdateRespectsLateCheckout($db, (int)$rid, $d, $avail, $dungBan, 0, true);
                    if (empty($lcGuard['ok'])) {
                        $rollbackGrid();
                        return [
                            'success'                       => false,
                            'http_status'                   => 409,
                            'reason'                        => 'below_committed_late_checkout',
                            'room_type_id'                  => (int)$rid,
                            'blocking_date'                 => $d,
                            'committed_late_checkout_rooms' => (int)($lcGuard['committed_late_checkout_rooms'] ?? 0),
                            'committed_booking_ids'         => (array)($lcGuard['committed_booking_ids'] ?? []),
                            'message'                       => "{$roomName} — " . (string)$lcGuard['message'],
                        ];
                    }
                    if (!empty($lcGuard['stop_sell_protects_late_checkout'])) {
                        $lcStopNote = 'bao_ve_tra_muon_96:' . (int)$lcGuard['committed_late_checkout_rooms'];
                    }
                }

                // Bỏ qua các ô đã tồn tại và không có thay đổi để giữ lịch sử gọn sạch
                if (
                    $cur
                    && (int)$cur['Tong_So_Phong'] === $tong
                    && (int)$cur['So_Phong_Bao_Tri'] === $block
                    && (int)$cur['Dung_Ban'] === $dungBan
                    && (int)$cur['So_Phong_Con_Trong'] === $avail
                ) {
                    continue;
                }

                $tPre  = $cur ? (int)$cur['Tong_So_Phong'] : null;
                $aPre  = $cur ? (int)$cur['So_Phong_Con_Trong'] : null;
                $mPre  = $cur ? (int)$cur['So_Phong_Bao_Tri'] : 0;
                $dbPre = $cur ? (int)$cur['Dung_Ban'] : 0;

                if ($cur) {
                    $stUpdate->execute([
                        ':tong' => $tong, ':bao_tri' => $block, ':trong' => $avail, ':dung_ban' => $dungBan,
                        ':src' => $sourceTag, ':uid' => $userId, ':id' => (int)$cur['Ma_Phong_Ton'],
                    ]);
                } else {
                    $stInsert->execute([
                        ':rid' => $rid, ':ngay' => $d, ':tong' => $tong, ':bao_tri' => $block, ':trong' => $avail, ':dung_ban' => $dungBan,
                        ':src' => $sourceTag, ':uid' => $userId,
                    ]);
                }

                $noteParts = ['planner_grid'];
                if ($block !== $mPre || $block > 0) {
                    $noteParts[] = "bao_tri:{$mPre}->{$block}";
                }
                if ($dungBan !== $dbPre || $dungBan === 1) {
                    $noteParts[] = $dungBan === 1 ? 'dung_ban:1' : 'mo_lai:0';
                }
                if ($lcStopNote !== '') {
                    $noteParts[] = $lcStopNote;
                }

                $stLog->execute([
                    ':rid' => $rid, ':ngay' => $d, ':t_pre' => $tPre, ':t_post' => $tong,
                    ':a_pre' => $aPre, ':a_post' => $avail, ':db_post' => $dungBan,
                    ':src' => $sourceTag, ':uid' => $userId, ':role' => $role,
                    ':note' => mb_substr(implode(' | ', $noteParts), 0, 255, 'UTF-8'),
                ]);
                $changedCount++;
            }
        }

        if ($ownTx) {
            $db->commit();
            $ownTx = false;
        } elseif ($useSp) {
            $db->exec('RELEASE SAVEPOINT bo_inv_grid_sp');
            $useSp = false;
        }
        if ($changedCount === 0) {
            return ['success' => true, 'http_status' => 200, 'changed_count' => 0, 'message' => 'Không có thay đổi nào cần lưu trên lịch tồn phòng.'];
        }
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }
        return ['success' => true, 'http_status' => 200, 'changed_count' => $changedCount, 'message' => "Đã lưu thành công {$changedCount} ô lịch tồn phòng và ghi nhật ký thay đổi."];
    } catch (Exception $e) {
        $rollbackGrid();
        error_log('[inventory-planner-grid] error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi lưu lịch tồn phòng.'];
    }
}

/**
 * [BC158] Hàm đánh giá khả năng đặt phòng hợp nhất cho 8 trường hợp chuẩn:
 *  (1) Có giá & có tồn -> bookable_now=true
 *  (2) Có tồn & KHÔNG có giá -> bookable_now=false (missing_price_dates)
 *  (3) Có giá & tồn = 0 -> bookable_now=false (out_of_stock / insufficient_rooms)
 *  (4) Thiếu bản ghi PHONG_TON -> bookable_now=false (missing_data)
 *  (5) Đang dừng bán (Dung_Ban=1) -> bookable_now=false (stop_sell)
 *  (6) Loại phòng ngừng hoạt động / chờ duyệt -> bookable_now=false (room_inactive)
 *  (7) Khách sạn tham khảo (reference) -> bookable_now=false, mode='consultation_only'
 *  (8) Giá kế thừa hợp lệ (effective-from carry-forward) -> phản ánh rõ pricing_mode từ calculateMultiNightRoomPrice().
 * Tuyệt đối KHÔNG nhân bản công thức tính giá: luôn ủy quyền cho calculateMultiNightRoomPrice().
 */
function evaluateRoomTypeBookability(
    PDO $db,
    int $roomTypeId,
    string $checkin,
    string $checkout,
    int $rooms = 1,
    int $adults = 1,
    int $children = 0
): array {
    $base = [
        'bookable_now'  => false,
        'mode'          => 'unavailable',
        'reason'        => 'invalid_input',
        'message'       => 'Tham số kiểm tra khả năng đặt phòng không hợp lệ.',
        'has_stock'     => false,
        'has_price'     => false,
        'pricing_mode'  => 'missing',
        'min_available' => 0,
        'room_total'    => 0.0,
        'avg_nightly'   => 0.0,
        'avail_info'    => [],
        'price_calc'    => [],
        'cap_info'      => [],
    ];

    if ($roomTypeId <= 0 || $rooms < 1 || $adults < 1 || $children < 0 || empty(getStayDates($checkin, $checkout))) {
        return $base;
    }

    $st = $db->prepare("
        SELECT lp.*, k.Trang_Thai AS KS_Trang_Thai, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               k.Ma_Doi_Tac, dt.Trang_Thai_Xac_Minh AS DT_Xac_Minh,
               COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) AS DT_Allow_Book
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k   ON k.Ma_Khach_San = lp.Ma_Khach_San
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        WHERE  lp.Ma_Loai_Phong = :rid
        LIMIT  1
    ");
    $st->execute([':rid' => $roomTypeId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $base['reason']  = 'room_not_found';
        $base['message'] = 'Không tìm thấy loại phòng.';
        return $base;
    }

    // Case 7: Reference hotel (chỉ tư vấn, không đặt trực tiếp)
    $ksStatus = (string)($row['KS_Trang_Thai'] ?? 'reference');
    if ($ksStatus === 'reference') {
        $base['mode']    = 'consultation_only';
        $base['reason']  = 'reference_hotel';
        $base['message'] = 'Khách sạn ở chế độ tham khảo — chỉ hỗ trợ gửi yêu cầu tư vấn.';
        return $base;
    }
    if ($ksStatus !== 'active') {
        $base['reason']  = 'hotel_inactive';
        $base['message'] = 'Khách sạn hiện không ở trạng thái mở bán.';
        return $base;
    }

    // Case 6: Inactive / pending room type
    if ((string)($row['Trang_Thai'] ?? '') !== 'active') {
        $base['reason']  = 'room_inactive';
        $base['message'] = 'Loại phòng hiện ngừng hoạt động hoặc đang chờ duyệt.';
        return $base;
    }

    // Kiểm tra sức chứa
    $capInfo = checkRoomCapacity($row, $adults, $rooms, $children);
    $base['cap_info'] = $capInfo;
    if (empty($capInfo['available'])) {
        $base['reason']  = (string)($capInfo['reason'] ?? 'capacity_exceeded');
        $base['message'] = (string)($capInfo['message'] ?? 'Không đáp ứng sức chứa yêu cầu.');
        return $base;
    }

    // Kiểm tra đối tác & chính sách đặt cọc xác minh đối với khách sạn công khai
    $isHiddenDemo = ((int)($row['An_Danh_Muc_Chinh'] ?? 0) === 1);
    if (!$isHiddenDemo) {
        $partnerOk = ((string)($row['DT_Xac_Minh'] ?? '') === 'da_xac_minh' && (int)($row['DT_Allow_Book'] ?? 0) === 1);
        if (!function_exists('getHotelDepositPolicy') && is_file(__DIR__ . '/deposit-policy-functions.php')) {
            require_once __DIR__ . '/deposit-policy-functions.php';
        }
        $depPol = function_exists('getHotelDepositPolicy')
            ? getHotelDepositPolicy($db, (int)$row['Ma_Khach_San'])
            : ['verified' => false];
        if (!$partnerOk || empty($depPol['verified'])) {
            $base['mode']    = 'consultation_only';
            $base['reason']  = 'unverified_contract';
            $base['message'] = 'Khách sạn chưa hoàn tất xác minh đối tác hoặc chính sách thanh toán thương mại.';
            return $base;
        }
    }

    // Kiểm tra tồn phòng (Cases 3, 4, 5)
    $availInfo = checkRoomAvailability($db, $roomTypeId, $checkin, $checkout, $rooms, false);
    $base['avail_info']    = $availInfo;
    $base['min_available'] = (int)($availInfo['min_available'] ?? 0);
    $base['has_stock']     = !empty($availInfo['available']);

    // Kiểm tra giá phòng qua nguồn duy nhất calculateMultiNightRoomPrice() (Cases 1, 2, 8)
    if (!function_exists('calculateMultiNightRoomPrice') && is_file(__DIR__ . '/price-functions.php')) {
        require_once __DIR__ . '/price-functions.php';
    }
    $priceCalc = function_exists('calculateMultiNightRoomPrice')
        ? calculateMultiNightRoomPrice($db, $roomTypeId, $checkin, $checkout, $rooms)
        : ['ok' => false, 'reason' => 'price_module_missing', 'message' => 'Thiếu module tính giá phòng.'];
    $base['price_calc']  = $priceCalc;
    $base['has_price']   = !empty($priceCalc['ok']);
    $base['room_total']  = !empty($priceCalc['ok']) ? (float)($priceCalc['room_total'] ?? 0) : 0.0;
    $base['avg_nightly'] = !empty($priceCalc['ok']) ? (float)($priceCalc['avg_nightly_price'] ?? 0) : 0.0;

    // Xác định chế độ giá (explicit | inherited | mixed | missing) từ kết quả calculateMultiNightRoomPrice()
    if (!empty($priceCalc['ok'])) {
        $breakdown = (array)($priceCalc['nightly_breakdown'] ?? []);
        $cntExplicit = 0;
        $cntInherited = 0;
        foreach ($breakdown as $nb) {
            $pm = (string)($nb['pricing_mode'] ?? '');
            if ($pm === 'inherited') {
                $cntInherited++;
            } elseif ($pm === 'explicit') {
                $cntExplicit++;
            } elseif (!empty($nb['effective_from_date']) && $nb['effective_from_date'] !== ($nb['ngay'] ?? '')) {
                $cntInherited++;
            } else {
                $cntExplicit++;
            }
        }
        if ($cntInherited > 0 && $cntExplicit > 0) {
            $base['pricing_mode'] = 'mixed';
        } elseif ($cntInherited > 0) {
            $base['pricing_mode'] = 'inherited';
        } else {
            $base['pricing_mode'] = 'explicit';
        }
    } else {
        $base['pricing_mode'] = 'missing';
    }

    if (!$base['has_stock']) {
        $r = (string)($availInfo['reason'] ?? 'out_of_stock');
        $base['reason'] = $r;
        $base['mode']   = ($r === 'missing_data') ? 'consultation_only' : 'unavailable';
        $base['message'] = match ($r) {
            'stop_sell'                       => 'Loại phòng đang tạm dừng bán trong khoảng ngày đã chọn.',
            'missing_data'                    => 'Loại phòng chưa có dữ liệu tồn kho cho toàn bộ các đêm đã chọn.',
            'late_checkout_turnover_reserved' => (string)($availInfo['message'] ?? 'Phòng trống đã được cam kết giữ suất Trả phòng muộn 15:00 (#96) cho đơn trả phòng cùng ngày.'),
            'insufficient_rooms'              => 'Số phòng trống (' . $base['min_available'] . ') không đủ cho yêu cầu ' . $rooms . ' phòng.',
            default                           => 'Loại phòng đã hết phòng trống trong khoảng ngày đã chọn.',
        };
        return $base;
    }

    if (!$base['has_price']) {
        $base['mode']    = 'consultation_only';
        $base['reason']  = (string)($priceCalc['reason'] ?? 'missing_price_dates');
        $base['message'] = (string)($priceCalc['message'] ?? 'Loại phòng chưa có giá bán hợp lệ cho khoảng ngày đã chọn.');
        return $base;
    }

    $base['bookable_now'] = true;
    $base['mode']         = 'direct_booking';
    $base['reason']       = 'ok';
    $base['message']      = ($base['pricing_mode'] === 'inherited' || $base['pricing_mode'] === 'mixed')
        ? 'Có thể đặt trực tiếp (áp dụng giá kế thừa gần nhất hợp lệ).'
        : 'Có thể đặt trực tiếp (đủ giá bán và tồn phòng xác thực).';
    return $base;
}

/**
 * [BC158] Tổng hợp chỉ số & cảnh báo tồn kho chuẩn hóa cho Dashboard & Planner Grid.
 * Chỉ quét các loại phòng đang mở bán công khai (KHACHSAN.Trang_Thai='active', An_Danh_Muc_Chinh=0, LOAI_PHONG.Trang_Thai='active')
 * để tuyệt đối không sinh cảnh báo giả cho phòng inactive/pending hoặc khách sạn tham khảo (reference).
 * Định dạng mảng 'alerts' tương thích trực tiếp với haRenderAlertStack() trong includes/ha-ui-helpers.php.
 */
function getHotelInventoryAlertsSummary(PDO $db, array $hotelIds, int $horizonDays = 14, ?string $startDate = null): array
{
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
    $horizonDays = max(1, min(90, $horizonDays));
    $dStart = ($startDate !== null && validateStrictYmdDate($startDate)) ? $startDate : date('Y-m-d');
    $dEnd   = date('Y-m-d', strtotime($dStart . ' +' . ($horizonDays - 1) . ' days'));
    $dates  = getInclusiveDateRange($dStart, $dEnd, 90);
    $singleHotelId = (count($cleanIds) === 1) ? $cleanIds[0] : 0;
    $actionBase = (defined('BASE_URL') ? BASE_URL : '/') . 'admin/ton-phong/' . ($singleHotelId > 0 ? ('?hotel_id=' . $singleHotelId) : '');

    $summary = [
        'horizon_start'       => $dStart,
        'horizon_end'         => $dEnd,
        'horizon_days'        => count($dates),
        'active_room_types'   => 0,
        'total_slots'         => 0,
        'open_slots'          => 0,
        'low_stock_slots'     => 0,
        'missing_stock_slots' => 0,
        'stopped_slots'       => 0,
        'out_of_stock_slots'  => 0,
        'legacy_seed_slots'   => 0,
        'max_stock_date'      => null,
        'severity'            => 'ok',
        'action_url'          => $actionBase,
        'alerts'              => [],
    ];

    if (empty($cleanIds) || empty($dates)) {
        return $summary;
    }

    $inHotels = implode(',', $cleanIds);
    $lpIds = $db->query("
        SELECT lp.Ma_Loai_Phong
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        WHERE  lp.Ma_Khach_San IN ({$inHotels})
          AND  k.Trang_Thai = 'active'
          AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND  lp.Trang_Thai = 'active'
        ORDER  BY lp.Ma_Loai_Phong ASC
    ")->fetchAll(PDO::FETCH_COLUMN);

    $lpIds = array_values(array_map('intval', $lpIds));
    if (empty($lpIds)) {
        return $summary;
    }

    $summary['active_room_types'] = count($lpIds);
    $summary['total_slots']       = count($lpIds) * count($dates);
    $inLps = implode(',', $lpIds);

    $stMax = $db->query("
        SELECT MAX(Ngay_Luu_Tru)
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong IN ({$inLps})
          AND  COALESCE(Nguon_Cap_Nhat, 'legacy_seed') != 'legacy_seed'
    ");
    $summary['max_stock_date'] = $stMax->fetchColumn() ?: null;

    $stRows = $db->prepare("
        SELECT Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
               COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               So_Phong_Con_Trong, Dung_Ban,
               COALESCE(Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong IN ({$inLps})
          AND  Ngay_Luu_Tru BETWEEN :sd AND :ed
    ");
    $stRows->execute([':sd' => $dStart, ':ed' => $dEnd]);
    $rowMap = [];
    foreach ($stRows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rowMap[(int)$r['Ma_Loai_Phong']][$r['Ngay_Luu_Tru']] = $r;
    }

    foreach ($lpIds as $rid) {
        foreach ($dates as $d) {
            $r = $rowMap[$rid][$d] ?? null;
            if (!$r) {
                $summary['missing_stock_slots']++;
                continue;
            }
            if ((string)$r['Nguon_Cap_Nhat'] === 'legacy_seed') {
                $summary['legacy_seed_slots']++;
            }
            $stop = ((int)$r['Dung_Ban'] === 1);
            $effAvail = max(0, min((int)$r['So_Phong_Con_Trong'], (int)$r['Tong_So_Phong'] - (int)$r['So_Phong_Da_Dat'] - (int)$r['So_Phong_Bao_Tri']));
            if ($stop) {
                $summary['stopped_slots']++;
            } elseif ($effAvail <= 0) {
                $summary['out_of_stock_slots']++;
            } else {
                $summary['open_slots']++;
                if ($effAvail <= 2) {
                    $summary['low_stock_slots']++;
                }
            }
        }
    }

    $rangeLabel = date('d/m/Y', strtotime($dStart)) . ' – ' . date('d/m/Y', strtotime($dEnd));
    if ($summary['missing_stock_slots'] > 0) {
        $summary['alerts'][] = [
            'key'          => 'inventory.missing_stock',
            'severity'     => 'missing_data',
            'category'     => 'Tồn phòng',
            'title'        => 'Thiếu ' . $summary['missing_stock_slots'] . ' ô tồn phòng trong ' . count($dates) . ' ngày tới',
            'cause'        => 'Các đêm chưa khởi tạo tồn phòng (' . $rangeLabel . ') sẽ tự động chặn đặt trực tuyến để tránh bán vượt tồn.',
            'count'        => $summary['missing_stock_slots'],
            'action_label' => 'Mở lịch tồn phòng',
            'action_url'   => $actionBase,
        ];
    }
    if ($summary['legacy_seed_slots'] > 0) {
        $summary['alerts'][] = [
            'key'          => 'inventory.legacy_seed',
            'severity'     => 'missing_data',
            'category'     => 'Tồn phòng',
            'title'        => 'Có ' . $summary['legacy_seed_slots'] . ' ô tồn kho nguồn khởi tạo cũ chưa xác thực',
            'cause'        => 'Dữ liệu khởi tạo mẫu không được mở đặt trực tuyến trên danh mục công khai; cần lưu lại trên lịch tồn phòng để xác thực.',
            'count'        => $summary['legacy_seed_slots'],
            'action_label' => 'Xác thực tồn phòng',
            'action_url'   => $actionBase,
        ];
    }
    if ($summary['stopped_slots'] > 0 || $summary['out_of_stock_slots'] > 0) {
        $parts = [];
        if ($summary['stopped_slots'] > 0) {
            $parts[] = $summary['stopped_slots'] . ' ô đang dừng bán';
        }
        if ($summary['out_of_stock_slots'] > 0) {
            $parts[] = $summary['out_of_stock_slots'] . ' ô hết phòng (0 trống)';
        }
        $summary['alerts'][] = [
            'key'          => 'inventory.stopped_or_full',
            'severity'     => 'action',
            'category'     => 'Tồn phòng',
            'title'        => 'Tồn phòng bị đóng bán / hết chỗ (' . implode(', ', $parts) . ')',
            'cause'        => 'Trong giai đoạn ' . $rangeLabel . ', khách không thể đặt trực tuyến ở các đêm đang dừng bán hoặc còn 0 phòng trống.',
            'count'        => $summary['stopped_slots'] + $summary['out_of_stock_slots'],
            'action_label' => 'Kiểm tra lịch tồn',
            'action_url'   => $actionBase,
        ];
    }

    if ($summary['missing_stock_slots'] > 0 || $summary['legacy_seed_slots'] > 0) {
        $summary['severity'] = 'missing_data';
    } elseif ($summary['stopped_slots'] > 0 || $summary['out_of_stock_slots'] > 0) {
        $summary['severity'] = 'action';
    } elseif ($summary['low_stock_slots'] > 0) {
        $summary['severity'] = 'info';
    }

    return $summary;
}

/**
 * Alias tương thích cho tên hàm số ít getHotelInventoryAlertSummary().
 */
function getHotelInventoryAlertSummary(PDO $db, array $hotelIds, int $horizonDays = 14, ?string $startDate = null): array
{
    return getHotelInventoryAlertsSummary($db, $hotelIds, $horizonDays, $startDate);
}

/**
 * [BC158] Lấy nhật ký thay đổi tồn phòng gần nhất từ LICH_SU_TON_PHONG theo phạm vi loại phòng được quản lý.
 */
function getRecentInventoryHistory(PDO $db, array $roomTypeIds, int $limit = 20): array
{
    $cleanRids = array_values(array_unique(array_filter(array_map('intval', $roomTypeIds), static fn($v) => $v > 0)));
    if (empty($cleanRids)) {
        return [];
    }
    $limit = max(1, min(100, $limit));
    $inSql = implode(',', $cleanRids);
    try {
        $stmt = $db->query("
            SELECT ls.Ma_Lich_Su_Ton, ls.Ma_Loai_Phong, ls.Ngay_Luu_Tru,
                   ls.Tong_So_Phong_Truoc, ls.Tong_So_Phong_Sau,
                   ls.So_Phong_Trong_Truoc, ls.So_Phong_Trong_Sau,
                   ls.Dung_Ban_Sau, ls.Nguon_Cap_Nhat,
                   ls.Nguoi_Thuc_Hien, ls.Vai_Tro_Thuc_Hien,
                   ls.Ghi_Chu, ls.Thoi_Diem_Thay_Doi,
                   lp.Ten_Loai_Phong, lp.Ma_Khach_San, k.Ten_Khach_San,
                   COALESCE(u.Ho_Ten, CONCAT('Tài khoản #', ls.Nguoi_Thuc_Hien)) AS Ten_Nguoi_Thuc_Hien
            FROM   LICH_SU_TON_PHONG ls
            JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = ls.Ma_Loai_Phong
            JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = ls.Nguoi_Thuc_Hien
            WHERE  ls.Ma_Loai_Phong IN ({$inSql})
            ORDER  BY ls.Ma_Lich_Su_Ton DESC
            LIMIT  {$limit}
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log('[inventory-history] error: ' . $e->getMessage());
        return [];
    }
}

// ============================================================================
// [BC162 / BC163] ROLLING FUTURE CALENDAR POLICY & INVENTORY ENGINE (30..365 DAYS)
// ============================================================================

if (!function_exists('_boIsForbiddenRollingSource')) {
    /**
     * [BC163 Guard 10] Xác định nguồn cập nhật bị cấm dùng làm giá bán / nguồn gia hạn tự động
     * (chặn tuyệt đối legacy_seed và mọi nhãn dự báo AI/ML).
     */
    function _boIsForbiddenRollingSource(?string $source): bool
    {
        $s = strtolower(trim((string)$source));
        if ($s === '' || $s === 'legacy_seed' || $s === 'seed') {
            return true;
        }
        if (
            strpos($s, 'ai_') === 0
            || strpos($s, 'ml_') === 0
            || strpos($s, 'predict') !== false
            || strpos($s, 'forecast') !== false
            || strpos($s, 'xgboost') !== false
            || $s === 'ai'
            || $s === 'ml'
        ) {
            return true;
        }
        return false;
    }
}

if (!defined('BO_ROLLING_DEFAULT_HORIZON_DAYS')) {
    define('BO_ROLLING_DEFAULT_HORIZON_DAYS', 365);
}
if (!defined('BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN')) {
    define('BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN', 3000);
}
if (!defined('BO_ROLLING_MIN_MAX_ROWS_PER_RUN')) {
    define('BO_ROLLING_MIN_MAX_ROWS_PER_RUN', 1);
}
if (!defined('BO_ROLLING_MAX_MAX_ROWS_PER_RUN')) {
    define('BO_ROLLING_MAX_MAX_ROWS_PER_RUN', 50000);
}

if (!function_exists('_boNormalizeRollingMaxRows')) {
    /**
     * [BC164] Chuẩn hóa và kiểm tra giới hạn số dòng tối đa mỗi lượt chạy (max_rows_per_run, mặc định 3000).
     * Trả về ['ok' => bool, 'value' => int, 'reason' => string, 'message' => string].
     */
    function _boNormalizeRollingMaxRows(array $options): array
    {
        $hasKey = array_key_exists('max_rows_per_run', $options) || array_key_exists('max_rows', $options);
        if (!$hasKey) {
            return [
                'ok'      => true,
                'value'   => BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN,
                'reason'  => 'ok',
                'message' => 'OK',
            ];
        }
        $raw = array_key_exists('max_rows_per_run', $options) ? $options['max_rows_per_run'] : $options['max_rows'];
        if ($raw === null || $raw === '') {
            return [
                'ok'      => true,
                'value'   => BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN,
                'reason'  => 'ok',
                'message' => 'OK',
            ];
        }
        if (is_bool($raw) || (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', trim($raw))))) {
            return [
                'ok'      => false,
                'value'   => 0,
                'reason'  => 'invalid_max_rows',
                'message' => 'Tham số max_rows_per_run phải là số nguyên dương từ ' . BO_ROLLING_MIN_MAX_ROWS_PER_RUN . ' đến ' . BO_ROLLING_MAX_MAX_ROWS_PER_RUN . '.',
            ];
        }
        $val = (int)$raw;
        if ($val < BO_ROLLING_MIN_MAX_ROWS_PER_RUN || $val > BO_ROLLING_MAX_MAX_ROWS_PER_RUN) {
            return [
                'ok'      => false,
                'value'   => 0,
                'reason'  => 'invalid_max_rows',
                'message' => 'Tham số max_rows_per_run phải nằm trong khoảng ' . BO_ROLLING_MIN_MAX_ROWS_PER_RUN . '..' . BO_ROLLING_MAX_MAX_ROWS_PER_RUN . ' (nhận được: ' . $val . ').',
            ];
        }
        return [
            'ok'      => true,
            'value'   => $val,
            'reason'  => 'ok',
            'message' => 'OK',
        ];
    }
}

if (!function_exists('boGetRollingAutoExtendConfig')) {
    /**
     * [BC164 Section 7] Cấu hình chính sách đủ điều kiện & giới hạn an toàn cho gia hạn lịch tương lai.
     */
    function boGetRollingAutoExtendConfig(array $overrides = []): array
    {
        $cleanIntList = static function ($raw): array {
            $vals = [];
            foreach ((array)$raw as $v) {
                $i = (int)$v;
                if ($i > 0) {
                    $vals[] = $i;
                }
            }
            $vals = array_values(array_unique($vals));
            sort($vals, SORT_NUMERIC);
            return $vals;
        };

        $allowedRooms = $cleanIntList(array_merge(
            (array)($overrides['allowed_room_type_ids'] ?? []),
            (array)($overrides['room_type_ids'] ?? [])
        ));
        if (!empty($overrides['allowed_room_type_ids']) && !empty($overrides['room_type_ids'])) {
            $a = $cleanIntList($overrides['allowed_room_type_ids']);
            $b = $cleanIntList($overrides['room_type_ids']);
            $allowedRooms = array_values(array_intersect($a, $b));
            sort($allowedRooms, SORT_NUMERIC);
        }

        $maxRowsCheck = _boNormalizeRollingMaxRows($overrides);
        $maxRows = $maxRowsCheck['ok'] ? (int)$maxRowsCheck['value'] : BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN;
        $horizon = array_key_exists('horizon_days', $overrides)
            ? max(30, min(365, (int)$overrides['horizon_days']))
            : BO_ROLLING_DEFAULT_HORIZON_DAYS;

        return [
            'policy_version'                    => 'bc164_v1',
            'default_horizon_days'              => BO_ROLLING_DEFAULT_HORIZON_DAYS,
            'effective_horizon_days'            => $horizon,
            'min_horizon_days'                  => 30,
            'max_horizon_days'                  => 365,
            'max_rows_per_run'                  => $maxRows,
            'min_max_rows_per_run'              => BO_ROLLING_MIN_MAX_ROWS_PER_RUN,
            'max_max_rows_per_run'              => BO_ROLLING_MAX_MAX_ROWS_PER_RUN,
            'allowed_room_type_ids'             => $allowedRooms,
            'disabled_hotel_ids'                => $cleanIntList(array_merge(
                (array)($overrides['disabled_hotel_ids'] ?? []),
                (array)($overrides['auto_extend_disabled_hotels'] ?? [])
            )),
            'disabled_room_type_ids'            => $cleanIntList(array_merge(
                (array)($overrides['disabled_room_type_ids'] ?? []),
                (array)($overrides['auto_extend_disabled_rooms'] ?? [])
            )),
            'long_term_stop_sell_tail_days'     => max(2, (int)($overrides['long_term_stop_sell_tail_days'] ?? 7)),
            'maintenance_block_tail_days'       => max(1, (int)($overrides['maintenance_block_tail_days'] ?? 3)),
            'require_public_active_hotel'       => true,
            'require_active_room_type'          => true,
            'require_verified_bookable_partner' => true,
            'require_valid_physical_rooms'      => true,
            'require_valid_non_legacy_base_rate'=> true,
            'forbid_ai_predicted_prices'        => true,
            'weekend_surcharge_pct'             => 0,
        ];
    }
}

if (!function_exists('_boGetRollingPolicyGuardsManifest')) {
    /**
     * [BC163] Danh mục chuẩn 12 chốt chặn chính sách gia hạn cửa sổ lịch tương lai.
     */
    function _boGetRollingPolicyGuardsManifest(): array
    {
        return [
            '1_never_overwrite_special_prices'       => true,
            '2_never_extend_expired_promos'          => true,
            '3_never_overwrite_booked_stock'         => true,
            '4_never_lose_holds'                     => true,
            '5_never_reopen_stop_sell_days'          => true,
            '6_respect_long_term_stop_sell_policy'   => true,
            '7_respect_future_maintenance_plans'     => true,
            '8_never_fabricate_physical_room_counts' => true,
            '9_never_auto_open_ref_hidden_unverified'=> true,
            '10_never_inject_ai_predicted_prices'    => true,
            '11_zero_duplicate_rows'                 => true,
            '12_zero_duplicate_audit_logs'           => true,
        ];
    }
}

if (!function_exists('_boGetRollingIneligibleLabel')) {
    /**
     * [BC163] Nhãn tiếng Việt tường minh cho mọi lý do không đủ điều kiện gia hạn tự động.
     */
    function _boGetRollingIneligibleLabel(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }
        return match ($reason) {
            'auto_extend_policy_disabled'    => 'Đã tắt chính sách tự động gia hạn cho khách sạn / hạng phòng này',
            'not_in_room_type_allowlist'     => 'Không nằm trong danh sách loại phòng được phép tự động gia hạn (--room-types / allowlist)',
            'hidden_demo_hotel'              => 'Khách sạn mẫu ẩn khỏi danh mục công khai (An_Danh_Muc_Chinh = 1)',
            'reference_hotel'                => 'Khách sạn tham khảo (Trang_Thai = reference) — không tự mở bán',
            'hotel_inactive'                 => 'Khách sạn không ở trạng thái đang hoạt động (Trang_Thai != active)',
            'room_inactive'                  => 'Loại phòng đang ngừng bán hoặc chờ duyệt (Trang_Thai != active)',
            'unverified_partner'             => 'Đối tác chưa xác minh / chưa được phép nhận đặt phòng trực tuyến',
            'invalid_physical_rooms'         => 'Số phòng vật lý So_Luong_Phong <= 0 (tuyệt đối không tự bịa số phòng)',
            'missing_valid_base_rate'        => 'Thiếu mức giá nền hợp lệ không thuộc legacy_seed (<= ngày tham chiếu)',
            'invalid_base_rate'              => 'Mức giá nền không hợp lệ (Gia_Moi_Dem <= 0)',
            'ai_predicted_rate_only_blocked' => 'Chỉ có giá dự báo AI/ML — bị chặn tuyệt đối, không được dùng làm giá bán',
            'long_term_stop_sell'            => 'Đang áp dụng chính sách dừng bán dài hạn (Dung_Ban = 1 liên tục ở cửa sổ hiện hành)',
            'active_maintenance_block'       => 'Đang trong khối bảo trì toàn bộ phòng (So_Phong_Bao_Tri >= Tong_So_Phong)',
            default                          => 'Không đủ điều kiện tự động gia hạn (' . $reason . ')',
        };
    }
}

if (!function_exists('boEvaluateRoomRollingEligibility')) {
    /**
     * [BC163 Section 7.2] Đánh giá chính sách tự động gia hạn cửa sổ lịch tương lai theo từng khách sạn / loại phòng.
     *
     * Bắt buộc đồng thời:
     *  - Không nằm trong danh sách tắt tự động gia hạn theo chính sách (per-hotel / per-room opt-out);
     *  - Khách sạn công khai đang hoạt động (Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 0);
     *  - Loại phòng đang hoạt động (Trang_Thai = 'active');
     *  - Đối tác xác minh đầy đủ, đang hoạt động và được phép nhận booking;
     *  - Số phòng vật lý thực tế So_Luong_Phong > 0 (không tự bịa tồn kho);
     *  - Có giá nền hợp lệ <= reference_date, không thuộc legacy_seed và không thuộc nguồn dự báo AI/ML;
     *  - KHÔNG đang bị dừng bán dài hạn (toàn bộ ngày tương lai Dung_Ban = 1 hoặc chuỗi cuối cửa sổ >= 7 đêm liên tiếp Dung_Ban = 1);
     *  - KHÔNG đang nằm trong khối bảo trì toàn bộ phòng ở cuối cửa sổ lịch (active maintenance block).
     * Đồng thời phát hiện và gắn cảnh báo bảo toàn cho kế hoạch bảo trì một phần (So_Phong_Bao_Tri > 0) và đêm dừng bán ngắn hạn.
     */
    function boEvaluateRoomRollingEligibility(PDO $db, array|int $roomRow, array $options = []): array
    {
        if (is_int($roomRow)) {
            $roomRow = ['Ma_Loai_Phong' => $roomRow];
        }
        $rid = (int)($roomRow['Ma_Loai_Phong'] ?? ($roomRow['room_type_id'] ?? 0));
        $refDate = _boNormalizeRollingInvRefDate(isset($options['reference_date']) ? (string)$options['reference_date'] : null)
            ?? (function_exists('boToday') ? (string)boToday() : date('Y-m-d'));

        // Tự nạp metadata từ DB nếu caller chỉ truyền ['Ma_Loai_Phong' => $rid]
        if (
            $rid > 0
            && (
                !array_key_exists('KS_Trang_Thai', $roomRow)
                || !array_key_exists('LP_Trang_Thai', $roomRow)
                || !array_key_exists('So_Luong_Phong', $roomRow)
                || !array_key_exists('An_Danh_Muc_Chinh', $roomRow)
            )
        ) {
            $stMeta = $db->prepare("
                SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.So_Luong_Phong,
                       lp.Trang_Thai AS LP_Trang_Thai,
                       k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
                       COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                       dt.Trang_Thai AS DT_Trang_Thai,
                       dt.Trang_Thai_Xac_Minh AS DT_Xac_Minh,
                       COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) AS DT_Allow_Book
                FROM   LOAI_PHONG lp
                JOIN   KHACHSAN k   ON k.Ma_Khach_San = lp.Ma_Khach_San
                LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
                WHERE  lp.Ma_Loai_Phong = :rid
                LIMIT  1
            ");
            $stMeta->execute([':rid' => $rid]);
            $fetched = $stMeta->fetch(PDO::FETCH_ASSOC);
            if ($fetched) {
                $roomRow = array_merge($fetched, $roomRow);
            }
        }

        $hid         = (int)($roomRow['Ma_Khach_San'] ?? 0);
        $physicalCnt = (int)($roomRow['So_Luong_Phong'] ?? 0);
        $lpStatus    = trim((string)($roomRow['LP_Trang_Thai'] ?? ''));
        $ksStatus    = trim((string)($roomRow['KS_Trang_Thai'] ?? ''));
        $isHidden    = ((int)($roomRow['An_Danh_Muc_Chinh'] ?? 0) === 1);
        $dtVerify    = trim((string)($roomRow['DT_Xac_Minh'] ?? ''));
        $dtAllowBook = (int)($roomRow['DT_Allow_Book'] ?? 0);
        $dtStatus    = isset($roomRow['DT_Trang_Thai']) ? trim((string)$roomRow['DT_Trang_Thai']) : '';

        $requireValidBasePrice = array_key_exists('require_valid_base_price', $options)
            ? (bool)$options['require_valid_base_price']
            : true;
        $stopSellTailThreshold = max(2, (int)($options['long_term_stop_sell_tail_days'] ?? 7));
        $maintTailThreshold    = max(1, (int)($options['maintenance_block_tail_days'] ?? 3));

        $allowedRooms = array_values(array_unique(array_filter(
            array_map('intval', (array)($options['allowed_room_type_ids'] ?? [])),
            static fn(int $v): bool => $v > 0
        )));
        $disabledHotels = array_map('intval', array_merge(
            (array)($options['disabled_hotel_ids'] ?? []),
            (array)($options['auto_extend_disabled_hotels'] ?? [])
        ));
        $disabledRooms = array_map('intval', array_merge(
            (array)($options['disabled_room_type_ids'] ?? []),
            (array)($options['auto_extend_disabled_rooms'] ?? [])
        ));
        $explicitLongTermStopSellRooms = array_map('intval', (array)($options['long_term_stop_sell_room_ids'] ?? []));

        $checks = [
            'policy_opt_in'               => true,
            'public_active_hotel'         => true,
            'active_room_type'            => true,
            'verified_bookable_partner'   => true,
            'valid_physical_rooms'        => true,
            'valid_non_legacy_base_price' => true,
            'not_ai_predicted_rate'       => true,
            'not_long_term_stop_sell'     => true,
            'not_active_maintenance_block'=> true,
        ];

        $metrics = [
            'physical_rooms'                   => $physicalCnt,
            'base_rate_date'                   => null,
            'base_listed_price'                => null,
            'base_promo_price'                 => null,
            'base_source_tag'                  => null,
            'future_scheduled_days'            => 0,
            'future_stop_sell_days'            => 0,
            'tail_stop_sell_consecutive'       => 0,
            'future_maintenance_days'          => 0,
            'future_full_maintenance_days'     => 0,
            'tail_full_maintenance_consecutive'=> 0,
            'tail_partial_maintenance_consecutive' => 0,
            'future_maintenance_max_rooms'     => 0,
            'maintenance_date_range'           => [null, null],
            'future_booked_days'               => 0,
            'future_hold_days'                 => 0,
        ];

        $warnings        = [];
        $ineligReason    = null;
        $baseRowSelected = null;

        // 1. Explicit per-hotel / per-room auto-extend policy opt-out & allowlist
        if (!empty($allowedRooms) && !in_array($rid, $allowedRooms, true)) {
            $checks['policy_opt_in'] = false;
            $ineligReason = 'not_in_room_type_allowlist';
        } elseif (in_array($hid, $disabledHotels, true) || in_array($rid, $disabledRooms, true)) {
            $checks['policy_opt_in'] = false;
            $ineligReason = 'auto_extend_policy_disabled';
        }

        // 2. Active public hotel (Guard 9)
        if ($isHidden) {
            $checks['public_active_hotel'] = false;
            if ($ineligReason === null) {
                $ineligReason = 'hidden_demo_hotel';
            }
        } elseif ($ksStatus !== 'active') {
            $checks['public_active_hotel'] = false;
            if ($ineligReason === null) {
                $ineligReason = ($ksStatus === 'reference') ? 'reference_hotel' : 'hotel_inactive';
            }
        }

        // 3. Active room type (Guard 9)
        if ($lpStatus !== 'active') {
            $checks['active_room_type'] = false;
            if ($ineligReason === null) {
                $ineligReason = 'room_inactive';
            }
        }

        // 4. Verified active bookable partner (Guard 9)
        if ($dtVerify !== 'da_xac_minh' || $dtAllowBook !== 1 || ($dtStatus !== '' && $dtStatus !== 'active')) {
            $checks['verified_bookable_partner'] = false;
            if ($ineligReason === null) {
                $ineligReason = 'unverified_partner';
            }
        }

        // 5. Physical room count > 0 (Guard 8)
        if ($physicalCnt <= 0) {
            $checks['valid_physical_rooms'] = false;
            if ($ineligReason === null) {
                $ineligReason = 'invalid_physical_rooms';
            }
        }

        // 6. Valid non-legacy, non-AI base price <= reference_date (Guard 10 & Section 7.2)
        if ($rid > 0) {
            $stBase = $db->prepare("
                SELECT gp.Ma_Gia_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai,
                       COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat
                FROM   GIA_PHONG gp
                WHERE  gp.Ma_Loai_Phong = :rid
                  AND  gp.Trang_Thai    = 'active'
                  AND  gp.Gia_Moi_Dem   > 0
                  AND  gp.Ngay_Ap_Dung <= :ref_date
                  AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') NOT IN ('legacy_seed', 'seed', 'ai_prediction', 'ai_suggested', 'ai_forecast', 'ml_prediction', 'xgboost', 'xgboost_forecast')
                  AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE 'ai_%'
                  AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE 'ml_%'
                  AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE '%predict%'
                  AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE '%forecast%'
                ORDER  BY gp.Ngay_Ap_Dung DESC
                LIMIT  1
            ");
            $stBase->execute([':rid' => $rid, ':ref_date' => $refDate]);
            $baseRow = $stBase->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($baseRow && !_boIsForbiddenRollingSource((string)$baseRow['Nguon_Cap_Nhat'])) {
                $listed = round((float)$baseRow['Gia_Moi_Dem'], 2);
                $rawPromo = $baseRow['Gia_Khuyen_Mai'];
                $promo = ($rawPromo !== null && $rawPromo !== '' && is_numeric($rawPromo))
                    ? round((float)$rawPromo, 2)
                    : null;
                if ($promo !== null && ($promo <= 0 || $promo >= $listed)) {
                    $promo = null;
                }
                if ($listed > 0) {
                    $baseRowSelected = $baseRow;
                    $metrics['base_rate_date']    = (string)$baseRow['Ngay_Ap_Dung'];
                    $metrics['base_listed_price'] = $listed;
                    $metrics['base_promo_price']  = $promo;
                    $metrics['base_source_tag']   = (string)$baseRow['Nguon_Cap_Nhat'];
                } else {
                    $checks['valid_non_legacy_base_price'] = false;
                    if ($requireValidBasePrice && $ineligReason === null) {
                        $ineligReason = 'invalid_base_rate';
                    }
                }
            } else {
                // Kiểm tra xem có phải chỉ tồn tại bản ghi nguồn AI/ML bị cấm không (Guard 10)
                $stAiChk = $db->prepare("
                    SELECT gp.Nguon_Cap_Nhat
                    FROM   GIA_PHONG gp
                    WHERE  gp.Ma_Loai_Phong = :rid
                      AND  gp.Trang_Thai    = 'active'
                      AND  gp.Gia_Moi_Dem   > 0
                      AND  gp.Ngay_Ap_Dung <= :ref_date
                      AND  (
                           LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) LIKE 'ai_%'
                        OR LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) LIKE 'ml_%'
                        OR LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) LIKE '%predict%'
                        OR LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) LIKE '%forecast%'
                        OR LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) LIKE '%xgboost%'
                      )
                    ORDER  BY gp.Ngay_Ap_Dung DESC
                    LIMIT  1
                ");
                $stAiChk->execute([':rid' => $rid, ':ref_date' => $refDate]);
                $aiOnlyRow = $stAiChk->fetch(PDO::FETCH_ASSOC) ?: null;

                $checks['valid_non_legacy_base_price'] = false;
                if ($aiOnlyRow) {
                    $checks['not_ai_predicted_rate'] = false;
                    if ($requireValidBasePrice && $ineligReason === null) {
                        $ineligReason = 'ai_predicted_rate_only_blocked';
                    }
                } elseif ($requireValidBasePrice && $ineligReason === null) {
                    $ineligReason = 'missing_valid_base_rate';
                }
            }

            // 7 & 8. Long-term stop-sell policy (Guard 6) & Future maintenance plans (Guard 7)
            $stFutInv = $db->prepare("
                SELECT Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
                       COALESCE(So_Phong_Giu_Cho, 0) AS So_Phong_Giu_Cho,
                       COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
                       COALESCE(Dung_Ban, 0) AS Dung_Ban
                FROM   PHONG_TON
                WHERE  Ma_Loai_Phong = :rid
                  AND  Ngay_Luu_Tru >= :ref_date
                  AND  COALESCE(Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
                ORDER  BY Ngay_Luu_Tru ASC
            ");
            $stFutInv->execute([':rid' => $rid, ':ref_date' => $refDate]);
            $futRows = $stFutInv->fetchAll(PDO::FETCH_ASSOC);

            $futCount     = count($futRows);
            $stopDays     = 0;
            $maintDays    = 0;
            $fullMaintDays= 0;
            $maintMaxRooms= 0;
            $maintMinDate = null;
            $maintMaxDate = null;
            $bookedDays   = 0;
            $holdDays     = 0;

            foreach ($futRows as $fr) {
                $d     = (string)$fr['Ngay_Luu_Tru'];
                $tong  = max(1, (int)$fr['Tong_So_Phong']);
                $maint = max(0, (int)$fr['So_Phong_Bao_Tri']);
                $stop  = ((int)$fr['Dung_Ban'] === 1);
                $bkd   = max(0, (int)$fr['So_Phong_Da_Dat']);
                $hld   = max(0, (int)$fr['So_Phong_Giu_Cho']);

                if ($stop) {
                    $stopDays++;
                }
                if ($maint > 0) {
                    $maintDays++;
                    if ($maint > $maintMaxRooms) {
                        $maintMaxRooms = $maint;
                    }
                    if ($maintMinDate === null || $d < $maintMinDate) {
                        $maintMinDate = $d;
                    }
                    if ($maintMaxDate === null || $d > $maintMaxDate) {
                        $maintMaxDate = $d;
                    }
                    if ($maint >= $tong) {
                        $fullMaintDays++;
                    }
                }
                if ($bkd > 0) {
                    $bookedDays++;
                }
                if ($hld > 0) {
                    $holdDays++;
                }
            }

            // Đếm chuỗi liên tiếp ở đuôi lịch hiện tại (trailing window)
            $tailStopConsec      = 0;
            $tailFullMaintConsec = 0;
            $tailPartMaintConsec = 0;

            if ($futCount > 0) {
                for ($i = $futCount - 1; $i >= 0; $i--) {
                    if ((int)$futRows[$i]['Dung_Ban'] === 1) {
                        $tailStopConsec++;
                    } else {
                        break;
                    }
                }
                for ($i = $futCount - 1; $i >= 0; $i--) {
                    $tongI  = max(1, (int)$futRows[$i]['Tong_So_Phong']);
                    $maintI = max(0, (int)$futRows[$i]['So_Phong_Bao_Tri']);
                    if ($maintI >= $tongI) {
                        $tailFullMaintConsec++;
                    } else {
                        break;
                    }
                }
                for ($i = $futCount - 1; $i >= 0; $i--) {
                    if ((int)$futRows[$i]['So_Phong_Bao_Tri'] > 0) {
                        $tailPartMaintConsec++;
                    } else {
                        break;
                    }
                }
            } else {
                // Nếu chưa có dòng tương lai nào, kiểm tra đuôi lịch ngay trước reference_date để tránh tự mở bán lại phòng vừa dừng bán dài hạn
                $histLimit = max($stopSellTailThreshold, $maintTailThreshold);
                $stHistTail = $db->prepare("
                    SELECT Ngay_Luu_Tru, Tong_So_Phong,
                           COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
                           COALESCE(Dung_Ban, 0) AS Dung_Ban
                    FROM   PHONG_TON
                    WHERE  Ma_Loai_Phong = :rid
                      AND  Ngay_Luu_Tru  < :ref_date
                      AND  COALESCE(Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
                    ORDER  BY Ngay_Luu_Tru DESC
                    LIMIT  {$histLimit}
                ");
                $stHistTail->execute([':rid' => $rid, ':ref_date' => $refDate]);
                $histRows = $stHistTail->fetchAll(PDO::FETCH_ASSOC);
                foreach ($histRows as $hr) {
                    if ((int)$hr['Dung_Ban'] === 1) {
                        $tailStopConsec++;
                    } else {
                        break;
                    }
                }
                foreach ($histRows as $hr) {
                    $tongH  = max(1, (int)$hr['Tong_So_Phong']);
                    $maintH = max(0, (int)$hr['So_Phong_Bao_Tri']);
                    if ($maintH >= $tongH) {
                        $tailFullMaintConsec++;
                    } else {
                        break;
                    }
                }
            }

            $metrics['future_scheduled_days']                = $futCount;
            $metrics['future_stop_sell_days']                = $stopDays;
            $metrics['tail_stop_sell_consecutive']           = $tailStopConsec;
            $metrics['future_maintenance_days']              = $maintDays;
            $metrics['future_full_maintenance_days']         = $fullMaintDays;
            $metrics['tail_full_maintenance_consecutive']    = $tailFullMaintConsec;
            $metrics['tail_partial_maintenance_consecutive'] = $tailPartMaintConsec;
            $metrics['future_maintenance_max_rooms']         = $maintMaxRooms;
            $metrics['maintenance_date_range']               = [$maintMinDate, $maintMaxDate];
            $metrics['future_booked_days']                   = $bookedDays;
            $metrics['future_hold_days']                     = $holdDays;

            // Guard 6: Long-term stop-sell policy
            $isLongTermStopSell = in_array($rid, $explicitLongTermStopSellRooms, true)
                || ($futCount > 0 && $stopDays === $futCount)
                || ($tailStopConsec >= $stopSellTailThreshold);

            if ($isLongTermStopSell) {
                $checks['not_long_term_stop_sell'] = false;
                if ($ineligReason === null) {
                    $ineligReason = 'long_term_stop_sell';
                }
            } elseif ($stopDays > 0) {
                $warnings[] = [
                    'code'    => 'isolated_stop_sell_preserved',
                    'room_type_id' => $rid,
                    'days'    => $stopDays,
                    'message' => "Có {$stopDays} đêm dừng bán ngắn hạn (Dung_Ban=1) trong cửa sổ hiện tại: sẽ giữ nguyên 100%, tuyệt đối không tự mở bán lại.",
                ];
            }

            // Guard 7: Future maintenance plans (skip full active maintenance block, warn + preserve partial maintenance)
            $isFullMaintenanceBlock = ($futCount > 0 && $fullMaintDays === $futCount)
                || ($tailFullMaintConsec >= $maintTailThreshold);

            if ($isFullMaintenanceBlock) {
                $checks['not_active_maintenance_block'] = false;
                if ($ineligReason === null) {
                    $ineligReason = 'active_maintenance_block';
                }
            } elseif ($maintDays > 0) {
                $rangeText = ($maintMinDate && $maintMaxDate)
                    ? (($maintMinDate === $maintMaxDate) ? $maintMinDate : ($maintMinDate . ' → ' . $maintMaxDate))
                    : '';
                $warnings[] = [
                    'code'      => 'future_maintenance_plan_preserved',
                    'room_type_id' => $rid,
                    'days'      => $maintDays,
                    'max_rooms' => $maintMaxRooms,
                    'min_date'  => $maintMinDate,
                    'max_date'  => $maintMaxDate,
                    'message'   => "Có {$maintDays} đêm bảo trì tương lai (tối đa {$maintMaxRooms} phòng, {$rangeText}): bảo toàn nguyên vẹn So_Phong_Bao_Tri, không ghi đè.",
                ];
                if ($tailPartMaintConsec >= $maintTailThreshold) {
                    $warnings[] = [
                        'code'         => 'ongoing_tail_maintenance_notice',
                        'room_type_id' => $rid,
                        'tail_days'    => $tailPartMaintConsec,
                        'message'      => "Kế hoạch bảo trì đang kéo dài liên tiếp {$tailPartMaintConsec} đêm đến cuối cửa sổ lịch hiện tại: vui lòng rà soát lại số phòng bảo trì trên các ngày gia hạn mới.",
                    ];
                }
            }
        }

        $eligible = ($ineligReason === null);
        return [
            'eligible'           => $eligible,
            'ineligible_reason'  => $ineligReason,
            'ineligible_label'   => _boGetRollingIneligibleLabel($ineligReason),
            'policy_mode'        => $eligible ? 'auto_extend_allowed' : 'blocked_by_policy',
            'checks'             => $checks,
            'metrics'            => $metrics,
            'warnings'           => $warnings,
            '_base_price_row'    => $baseRowSelected,
        ];
    }
}

/**
 * Chuẩn hóa ngày tham chiếu YYYY-MM-DD cho bộ gia hạn tồn phòng (mặc định live today).
 */
function _boNormalizeRollingInvRefDate(?string $rawDate): ?string
{
    if ($rawDate === null || trim($rawDate) === '') {
        return function_exists('boToday') ? (string)boToday() : date('Y-m-d');
    }
    $s = trim($rawDate);
    if (!validateStrictYmdDate($s)) {
        return null;
    }
    return $s;
}

/**
 * Xác thực quyền và tài khoản thực hiện gia hạn cửa sổ lịch tồn phòng.
 */
function _boResolveRollingInventoryActor(PDO $db, array $options, bool $requirePersistedUser = false): array
{
    $rawRole = trim((string)($options['actor_role'] ?? ($options['role'] ?? 'admin')));
    $role    = $rawRole !== '' ? strtolower($rawRole) : 'admin';
    $userId  = (int)($options['actor_user_id'] ?? ($options['user_id'] ?? 0));

    if (!in_array($role, ['admin', 'super_admin', 'hotel_admin', 'system_cron', 'cli'], true)) {
        return [
            'ok'          => false,
            'http_status' => 403,
            'reason'      => 'forbidden_role',
            'message'     => 'Tài khoản không có quyền gia hạn cửa sổ lịch tồn phòng (chỉ Admin Tổng hoặc Hotel Admin được phân công).',
            'user_id'     => 0,
            'role'        => $role,
        ];
    }

    if ($role === 'hotel_admin' && $userId <= 0) {
        return [
            'ok'          => false,
            'http_status' => 403,
            'reason'      => 'missing_hotel_admin_id',
            'message'     => 'Thiếu mã tài khoản Hotel Admin hợp lệ để xác định phạm vi khách sạn được phân công.',
            'user_id'     => 0,
            'role'        => $role,
        ];
    }

    if ($requirePersistedUser) {
        if ($userId > 0) {
            $stChk = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :id LIMIT 1');
            $stChk->execute([':id' => $userId]);
            if (!$stChk->fetchColumn()) {
                return [
                    'ok'          => false,
                    'http_status' => 400,
                    'reason'      => 'invalid_actor_user',
                    'message'     => 'Tài khoản thực hiện #' . $userId . ' không tồn tại trong hệ thống.',
                    'user_id'     => 0,
                    'role'        => $role,
                ];
            }
        } else {
            $stAdm = $db->query("
                SELECT Ma_Nguoi_Dung
                FROM   NGUOIDUNG
                WHERE  Vai_Tro IN ('admin', 'super_admin')
                  AND  Trang_Thai = 'active'
                ORDER  BY Ma_Nguoi_Dung ASC
                LIMIT  1
            ");
            $resolvedId = (int)($stAdm->fetchColumn() ?: 0);
            if ($resolvedId <= 0) {
                return [
                    'ok'          => false,
                    'http_status' => 500,
                    'reason'      => 'missing_system_admin_user',
                    'message'     => 'Không tìm thấy tài khoản quản trị viên hợp lệ để ghi nhật ký tồn phòng.',
                    'user_id'     => 0,
                    'role'        => $role,
                ];
            }
            $userId = $resolvedId;
        }
    }

    return [
        'ok'          => true,
        'http_status' => 200,
        'reason'      => 'ok',
        'message'     => 'Hợp lệ.',
        'user_id'     => $userId,
        'role'        => $role,
    ];
}

/**
 * Lập kế hoạch gia hạn cửa sổ lịch tồn phòng tương lai (dùng chung cho Preview & Execute).
 * Đảm bảo:
 *  - Chỉ áp dụng cho hạng phòng công khai đang mở bán (KHACHSAN.Trang_Thai='active', An_Danh_Muc_Chinh=0,
 *    LOAI_PHONG.Trang_Thai='active', đối tác xác minh & được phép nhận booking) với So_Luong_Phong > 0.
 *  - Tuyệt đối KHÔNG ghi đè bất kỳ ngày nào đã có bản ghi PHONG_TON (bảo toàn 100% phòng đã đặt, giữ chỗ,
 *    đã xác nhận, bảo trì, dừng bán, cấu hình tùy chỉnh).
 *  - Khi $lockForUpdate = true trong transaction, khóa dòng InnoDB FOR UPDATE theo thứ tự xác định
 *    (Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC) chống deadlock với luồng đặt phòng đồng thời.
 */
function _boBuildRollingInventoryPlan(PDO $db, array $options, bool $lockForUpdate = false): array
{
    $horizonDays   = array_key_exists('horizon_days', $options) ? (int)$options['horizon_days'] : 365;
    $refDate       = _boNormalizeRollingInvRefDate(isset($options['reference_date']) ? (string)$options['reference_date'] : null);
    $maxRowsCheck  = _boNormalizeRollingMaxRows($options);
    $maxRowsPerRun = $maxRowsCheck['ok'] ? (int)$maxRowsCheck['value'] : BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN;

    $makeError = static function (int $http, string $reason, string $msg) use ($horizonDays, $refDate, $maxRowsPerRun): array {
        return [
            'ok'                    => false,
            'success'               => false,
            'http_status'           => $http,
            'reason'                => $reason,
            'message'               => $msg,
            'dry_run'               => true,
            'horizon_days'          => $horizonDays,
            'reference_date'        => $refDate,
            'horizon_start'         => $refDate,
            'horizon_end'           => null,
            'max_rows_per_run'      => $maxRowsPerRun,
            'candidate_missing_rows'=> 0,
            'added'                 => 0,
            'deferred_by_max_rows'  => 0,
            'batch_limit_reached'   => false,
            'skipped_existing'      => 0,
            'skipped_ineligible'    => 0,
            'room_type_filter'      => [],
            'missing_room_type_ids' => [],
            'policy_guards_enforced'=> _boGetRollingPolicyGuardsManifest(),
            'warnings'              => [],
            'per_room'              => [],
            'ineligible_rooms'      => [],
            '_insert_plan'          => [],
        ];
    };

    if ($horizonDays < 30 || $horizonDays > 365) {
        return $makeError(400, 'invalid_horizon_days', 'Cửa sổ gia hạn lịch tồn phòng phải nằm trong khoảng từ 30 đến 365 ngày.');
    }
    if ($refDate === null) {
        return $makeError(400, 'invalid_reference_date', 'Ngày tham chiếu không hợp lệ (yêu cầu định dạng YYYY-MM-DD).');
    }
    if (!$maxRowsCheck['ok']) {
        return $makeError(400, (string)$maxRowsCheck['reason'], (string)$maxRowsCheck['message']);
    }
    if (isset($options['source_tag']) && _boIsForbiddenRollingSource((string)$options['source_tag'])) {
        return $makeError(400, 'forbidden_source_tag', 'Nguồn cập nhật tồn phòng không hợp lệ (cấm legacy_seed và nguồn dự báo AI/ML).');
    }

    $actor = _boResolveRollingInventoryActor($db, $options, $lockForUpdate);
    if (!$actor['ok']) {
        return $makeError((int)$actor['http_status'], (string)$actor['reason'], (string)$actor['message']);
    }

    $dtStart    = DateTimeImmutable::createFromFormat('!Y-m-d', $refDate);
    $horizonEnd = $dtStart ? $dtStart->modify('+' . ($horizonDays - 1) . ' days')->format('Y-m-d') : '';
    $dates      = array_values(array_unique(getInclusiveDateRange($refDate, $horizonEnd, 365)));
    if (empty($dates)) {
        return $makeError(400, 'invalid_date_window', 'Không thể tạo dải ngày cửa sổ tồn phòng hợp lệ.');
    }
    $horizonStart = $dates[0];
    $horizonEnd   = $dates[count($dates) - 1];

    $filterHotelIds = array_values(array_unique(array_filter(
        array_map('intval', (array)($options['hotel_ids'] ?? [])),
        static fn(int $v): bool => $v > 0
    )));
    $optRoomIds = array_values(array_unique(array_filter(
        array_map('intval', (array)($options['room_type_ids'] ?? [])),
        static fn(int $v): bool => $v > 0
    )));
    $optAllowedRooms = array_values(array_unique(array_filter(
        array_map('intval', (array)($options['allowed_room_type_ids'] ?? [])),
        static fn(int $v): bool => $v > 0
    )));
    $roomFilterForcedEmpty = false;
    if (!empty($optRoomIds) && !empty($optAllowedRooms)) {
        $filterRoomIds = array_values(array_intersect($optRoomIds, $optAllowedRooms));
        if (empty($filterRoomIds)) {
            $roomFilterForcedEmpty = true;
        }
    } elseif (!empty($optRoomIds)) {
        $filterRoomIds = $optRoomIds;
    } else {
        $filterRoomIds = $optAllowedRooms;
    }
    sort($filterRoomIds, SORT_NUMERIC);

    // Kiểm tra RBAC chặt cho hotel_admin
    $allowedRoomIdSet = null;
    if ($actor['role'] === 'hotel_admin') {
        $manageable       = getManageableRoomTypes($db, (int)$actor['user_id'], 'hotel_admin');
        $allowedHotelSet  = [];
        $allowedRoomIdSet = [];
        foreach ($manageable as $mr) {
            $allowedHotelSet[(int)$mr['Ma_Khach_San']]   = true;
            $allowedRoomIdSet[(int)$mr['Ma_Loai_Phong']] = true;
        }
        foreach ($filterHotelIds as $reqHid) {
            if (!isset($allowedHotelSet[$reqHid])) {
                return $makeError(403, 'not_hotel_owner', 'Bạn không có quyền gia hạn lịch tồn phòng cho khách sạn #' . $reqHid . ' (ngoài phạm vi phân công).');
            }
        }
        foreach ($filterRoomIds as $reqRid) {
            if (!isset($allowedRoomIdSet[$reqRid])) {
                return $makeError(403, 'not_hotel_owner', 'Bạn không có quyền gia hạn lịch tồn phòng cho loại phòng #' . $reqRid . ' (ngoài phạm vi phân công).');
            }
        }
    }

    $whereParts = [];
    $params     = [];
    if ($roomFilterForcedEmpty) {
        $whereParts[] = '1 = 0';
    } elseif (!empty($filterRoomIds)) {
        $ph = [];
        foreach ($filterRoomIds as $i => $rid) {
            $k = ':rid_' . $i;
            $ph[] = $k;
            $params[$k] = $rid;
        }
        $whereParts[] = 'lp.Ma_Loai_Phong IN (' . implode(',', $ph) . ')';
    }
    if (!empty($filterHotelIds)) {
        $ph = [];
        foreach ($filterHotelIds as $i => $hid) {
            $k = ':hid_' . $i;
            $ph[] = $k;
            $params[$k] = $hid;
        }
        $whereParts[] = 'lp.Ma_Khach_San IN (' . implode(',', $ph) . ')';
    }
    if ($allowedRoomIdSet !== null) {
        if (empty($allowedRoomIdSet)) {
            $whereParts[] = '1 = 0';
        } else {
            $ph = [];
            foreach (array_keys($allowedRoomIdSet) as $i => $rid) {
                $k = ':alr_' . $i;
                $ph[] = $k;
                $params[$k] = (int)$rid;
            }
            $whereParts[] = 'lp.Ma_Loai_Phong IN (' . implode(',', $ph) . ')';
        }
    } elseif (empty($filterHotelIds) && empty($filterRoomIds)) {
        $whereParts[] = "k.Trang_Thai = 'active' AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0";
    }

    $whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';
    $roomSql = "
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.So_Luong_Phong,
               lp.Trang_Thai AS LP_Trang_Thai,
               k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               dt.Trang_Thai AS DT_Trang_Thai,
               dt.Trang_Thai_Xac_Minh AS DT_Xac_Minh,
               COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) AS DT_Allow_Book
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k   ON k.Ma_Khach_San = lp.Ma_Khach_San
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        {$whereSql}
        ORDER  BY lp.Ma_Loai_Phong ASC
    ";
    $stRooms = $db->prepare($roomSql);
    $stRooms->execute($params);
    $candidateRooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);

    $foundRoomIdMap = [];
    foreach ($candidateRooms as $cr) {
        $foundRoomIdMap[(int)$cr['Ma_Loai_Phong']] = true;
    }
    $missingRoomTypeIds = [];
    foreach ($filterRoomIds as $reqRid) {
        if (!isset($foundRoomIdMap[$reqRid])) {
            $missingRoomTypeIds[] = $reqRid;
        }
    }

    $stLockRoom = ($lockForUpdate && $db->inTransaction())
        ? $db->prepare('SELECT So_Luong_Phong, Trang_Thai FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid LIMIT 1 FOR UPDATE')
        : null;

    $existSql = "
        SELECT Ngay_Luu_Tru
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong = :rid
          AND  Ngay_Luu_Tru BETWEEN :sd AND :ed
        ORDER  BY Ngay_Luu_Tru ASC
    ";
    if ($lockForUpdate && $db->inTransaction()) {
        $existSql .= ' FOR UPDATE';
    }
    $stExist = $db->prepare($existSql);

    $stMax = $db->prepare("
        SELECT MAX(Ngay_Luu_Tru)
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong = :rid
          AND  COALESCE(Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
    ");

    $perRoom                = [];
    $ineligibleRooms        = [];
    $allWarnings            = [];
    $insertPlan             = [];
    $totalAdded             = 0;
    $totalCandidateMissing  = 0;
    $totalDeferredByLimit   = 0;
    $remainingRowBudget     = $maxRowsPerRun;
    $batchLimitReached      = false;
    $totalSkippedExisting   = 0;
    $totalSkippedIneligible = 0;

    if (!empty($missingRoomTypeIds)) {
        $allWarnings[] = [
            'code'                  => 'requested_room_types_not_found',
            'engine'                => 'inventory',
            'missing_room_type_ids' => $missingRoomTypeIds,
            'message'               => 'Các mã loại phòng sau không tồn tại hoặc ngoài phạm vi: ' . implode(', ', $missingRoomTypeIds) . '.',
        ];
    }

    foreach ($candidateRooms as $rm) {
        $rid          = (int)$rm['Ma_Loai_Phong'];
        $hid          = (int)$rm['Ma_Khach_San'];
        $rName        = (string)$rm['Ten_Loai_Phong'];
        $hName        = (string)$rm['Ten_Khach_San'];
        $physicalCnt  = (int)($rm['So_Luong_Phong'] ?? 0);
        $lpStatus     = (string)($rm['LP_Trang_Thai'] ?? '');

        if ($stLockRoom !== null) {
            $stLockRoom->execute([':rid' => $rid]);
            $lockedLp = $stLockRoom->fetch(PDO::FETCH_ASSOC);
            if ($lockedLp) {
                $physicalCnt = (int)($lockedLp['So_Luong_Phong'] ?? 0);
                $lpStatus    = (string)($lockedLp['Trang_Thai'] ?? '');
                $rm['So_Luong_Phong'] = $physicalCnt;
                $rm['LP_Trang_Thai']  = $lpStatus;
            }
        }

        $elig = boEvaluateRoomRollingEligibility($db, $rm, array_merge($options, [
            'reference_date'           => $refDate,
            'require_valid_base_price' => array_key_exists('require_valid_base_price', $options) ? (bool)$options['require_valid_base_price'] : true,
        ]));

        if (!$elig['eligible']) {
            $totalSkippedIneligible++;
            $ineligibleRooms[] = [
                'room_type_id'      => $rid,
                'hotel_id'          => $hid,
                'hotel_name'        => $hName,
                'room_name'         => $rName,
                'physical_rooms'    => $physicalCnt,
                'eligible'          => false,
                'ineligible_reason' => $elig['ineligible_reason'],
                'ineligible_label'  => $elig['ineligible_label'],
                'reason'            => $elig['ineligible_reason'],
                'policy_checks'     => $elig['checks'],
                'policy_metrics'    => $elig['metrics'],
            ];
            continue;
        }

        foreach ($elig['warnings'] as $w) {
            $allWarnings[] = array_merge($w, [
                'hotel_id'   => $hid,
                'hotel_name' => $hName,
                'room_name'  => $rName,
            ]);
        }

        $stExist->execute([':rid' => $rid, ':sd' => $horizonStart, ':ed' => $horizonEnd]);
        $existingDates = [];
        foreach ($stExist->fetchAll(PDO::FETCH_COLUMN) as $ed) {
            $existingDates[(string)$ed] = true;
        }

        $stMax->execute([':rid' => $rid]);
        $curMaxDate    = $stMax->fetchColumn() ?: null;
        $remDaysBefore = 0;
        if ($curMaxDate !== null && $curMaxDate >= $refDate && $dtStart) {
            $dtMax = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$curMaxDate);
            if ($dtMax) {
                $remDaysBefore = (int)$dtStart->diff($dtMax)->days + 1;
            }
        }

        $missingDates     = [];
        $roomSkippedExist = 0;
        foreach ($dates as $d) {
            if (isset($existingDates[$d])) {
                $roomSkippedExist++;
                continue;
            }
            $missingDates[] = $d;
        }

        $roomCandidateMissing = count($missingDates);
        $totalCandidateMissing += $roomCandidateMissing;

        $allowedForRoom = min($roomCandidateMissing, $remainingRowBudget);
        $roomDeferred   = $roomCandidateMissing - $allowedForRoom;
        if ($roomDeferred > 0) {
            $missingDates      = array_slice($missingDates, 0, $allowedForRoom);
            $batchLimitReached = true;
            $totalDeferredByLimit += $roomDeferred;
        }

        $addCnt = count($missingDates);
        $remainingRowBudget   -= $addCnt;
        $totalAdded           += $addCnt;
        $totalSkippedExisting += $roomSkippedExist;

        $firstNew = $addCnt > 0 ? $missingDates[0] : null;
        $lastNew  = $addCnt > 0 ? $missingDates[$addCnt - 1] : null;
        $newMax   = $curMaxDate;
        if ($lastNew !== null && ($newMax === null || $lastNew > $newMax)) {
            $newMax = $lastNew;
        }

        $perRoom[] = [
            'room_type_id'            => $rid,
            'hotel_id'                => $hid,
            'hotel_name'              => $hName,
            'room_name'               => $rName,
            'eligible'                => true,
            'ineligible_reason'       => null,
            'ineligible_label'        => null,
            'policy_checks'           => $elig['checks'],
            'policy_warnings'         => $elig['warnings'],
            'physical_rooms'          => $physicalCnt,
            'future_booked_days'      => (int)$elig['metrics']['future_booked_days'],
            'future_hold_days'        => (int)$elig['metrics']['future_hold_days'],
            'future_stop_sell_days'   => (int)$elig['metrics']['future_stop_sell_days'],
            'future_maintenance_days' => (int)$elig['metrics']['future_maintenance_days'],
            'current_max_date'        => $curMaxDate,
            'remaining_days_before'   => $remDaysBefore,
            'candidate_missing'       => $roomCandidateMissing,
            'added'                   => $addCnt,
            'would_add'               => $addCnt,
            'deferred_by_max_rows'    => $roomDeferred,
            'skipped_existing'        => $roomSkippedExist,
            'first_new_date'          => $firstNew,
            'last_new_date'           => $lastNew,
            'new_max_date'            => $newMax,
        ];

        if ($addCnt > 0) {
            $insertPlan[$rid] = [
                'physical_rooms' => $physicalCnt,
                'dates'          => $missingDates,
            ];
        }
    }

    if ($batchLimitReached) {
        $allWarnings[] = [
            'code'             => 'max_rows_per_run_reached',
            'engine'           => 'inventory',
            'max_rows_per_run' => $maxRowsPerRun,
            'planned_rows'     => $totalAdded,
            'deferred_rows'    => $totalDeferredByLimit,
            'message'          => "Đạt giới hạn an toàn {$maxRowsPerRun} dòng tồn phòng/lượt: xử lý {$totalAdded} dòng và chuyển {$totalDeferredByLimit} dòng còn lại sang lượt chạy kế tiếp.",
        ];
    }

    $msg = sprintf(
        'Xem trước gia hạn lịch tồn phòng %d ngày (%s → %s): sẽ thêm %d dòng mới (giới hạn %d dòng/lượt, hoãn %d dòng), giữ nguyên %d dòng đã có (bảo toàn 100%% đơn đã đặt/giữ chỗ/bảo trì/dừng bán), bỏ qua %d hạng phòng không đủ điều kiện.',
        $horizonDays,
        date('d/m/Y', strtotime($horizonStart)),
        date('d/m/Y', strtotime($horizonEnd)),
        $totalAdded,
        $maxRowsPerRun,
        $totalDeferredByLimit,
        $totalSkippedExisting,
        $totalSkippedIneligible
    );

    return [
        'ok'                    => true,
        'success'               => true,
        'http_status'           => 200,
        'reason'                => 'ok',
        'message'               => $msg,
        'dry_run'               => true,
        'horizon_days'          => $horizonDays,
        'reference_date'        => $refDate,
        'horizon_start'         => $horizonStart,
        'horizon_end'           => $horizonEnd,
        'max_rows_per_run'      => $maxRowsPerRun,
        'candidate_missing_rows'=> $totalCandidateMissing,
        'added'                 => $totalAdded,
        'deferred_by_max_rows'  => $totalDeferredByLimit,
        'batch_limit_reached'   => $batchLimitReached,
        'skipped_existing'      => $totalSkippedExisting,
        'skipped_ineligible'    => $totalSkippedIneligible,
        'room_type_filter'      => $filterRoomIds,
        'missing_room_type_ids' => $missingRoomTypeIds,
        'policy_guards_enforced'=> _boGetRollingPolicyGuardsManifest(),
        'warnings'              => $allWarnings,
        'per_room'              => $perRoom,
        'ineligible_rooms'      => $ineligibleRooms,
        '_actor'                => $actor,
        '_insert_plan'          => $insertPlan,
    ];
}

/**
 * [BC162] Xem trước (chỉ đọc, 0 ghi DB) kế hoạch gia hạn cửa sổ lịch tồn phòng tương lai (mặc định 365 ngày).
 */
function previewRollingInventoryExtension(PDO $db, array $options = []): array
{
    $plan = _boBuildRollingInventoryPlan($db, $options, false);
    unset($plan['_actor'], $plan['_insert_plan']);
    $plan['dry_run'] = true;
    return $plan;
}

/**
 * [BC162] Thực thi gia hạn cửa sổ lịch tồn phòng tương lai nguyên tử (InnoDB FOR UPDATE + WHERE NOT EXISTS + LICH_SU_TON_PHONG).
 * Tuyệt đối KHÔNG ghi đè bất kỳ ngày nào đã có bản ghi PHONG_TON.
 */
function executeRollingInventoryExtension(PDO $db, array $options = []): array
{
    $ownTx = !$db->inTransaction();
    try {
        if ($ownTx) {
            $db->beginTransaction();
        }

        $plan = _boBuildRollingInventoryPlan($db, $options, true);
        if (empty($plan['ok'])) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            unset($plan['_actor'], $plan['_insert_plan']);
            $plan['dry_run'] = false;
            return $plan;
        }

        $actor       = $plan['_actor'];
        $insertPlan  = $plan['_insert_plan'];
        $actorUserId = (int)$actor['user_id'];
        $actorRole   = (string)$actor['role'];
        $sourceTag   = trim((string)($options['source_tag'] ?? 'rolling_calendar'));
        if (_boIsForbiddenRollingSource($sourceTag)) {
            $sourceTag = 'rolling_calendar';
        }
        $customNote = trim((string)($options['note'] ?? ''));

        $stInsertStock = $db->prepare("
            INSERT INTO PHONG_TON (
                Ma_Loai_Phong, Ngay_Luu_Tru,
                Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Giu_Cho, So_Phong_Da_Xac_Nhan, So_Phong_Bao_Tri,
                So_Phong_Con_Trong, Dung_Ban, Nguon_Cap_Nhat, Nguoi_Cap_Nhat, Thoi_Gian_Cap_Nhat
            )
            SELECT :rid, :d,
                   :tong, 0, 0, 0, :bao_tri,
                   :avail, 0, :src, :uid, NOW()
            FROM   DUAL
            WHERE  NOT EXISTS (
                SELECT 1
                FROM   PHONG_TON ex
                WHERE  ex.Ma_Loai_Phong = :rid_chk
                  AND  ex.Ngay_Luu_Tru  = :d_chk
            )
        ");

        // [BC178 PMS-BUG-09] Pre-load active PHONG_BAO_TRI_LICH blocks for planned room types across the horizon
        // so future maintenance scheduled beyond existing PHONG_TON horizon carries So_Phong_Bao_Tri forward accurately.
        $activeMaintBlocksByRt = [];
        try {
            $hasMaintTbl = (bool)$db->query("SHOW TABLES LIKE 'PHONG_BAO_TRI_LICH'")->fetchColumn();
            $planRids = array_values(array_unique(array_filter(array_map('intval', array_keys($insertPlan)), static fn($v) => $v > 0)));
            if ($hasMaintTbl && !empty($planRids)) {
                $inRids = implode(',', $planRids);
                $stMb = $db->prepare("
                    SELECT Ma_Loai_Phong, Tu_Ngay, Den_Ngay
                    FROM   PHONG_BAO_TRI_LICH
                    WHERE  Ma_Loai_Phong IN ({$inRids})
                      AND  Trang_Thai = 'active'
                      AND  Tu_Ngay <= :h_end
                      AND  Den_Ngay >= :h_start
                ");
                $stMb->execute([
                    ':h_end'   => (string)$plan['horizon_end'],
                    ':h_start' => (string)$plan['horizon_start'],
                ]);
                foreach ($stMb->fetchAll(PDO::FETCH_ASSOC) as $mbRow) {
                    $activeMaintBlocksByRt[(int)$mbRow['Ma_Loai_Phong']][] = [
                        'from' => substr((string)$mbRow['Tu_Ngay'], 0, 10),
                        'to'   => substr((string)$mbRow['Den_Ngay'], 0, 10),
                    ];
                }
            }
        } catch (Throwable $mbErr) {
            $activeMaintBlocksByRt = [];
        }

        $stInsertLog = $db->prepare("
            INSERT INTO LICH_SU_TON_PHONG (
                Ma_Loai_Phong, Ngay_Luu_Tru,
                Tong_So_Phong_Truoc, Tong_So_Phong_Sau,
                So_Phong_Trong_Truoc, So_Phong_Trong_Sau,
                Dung_Ban_Sau, Nguon_Cap_Nhat, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :d,
                NULL, :t_post,
                NULL, :a_post,
                0, :src, :uid, :role, :note
            )
        ");

        $actualAddedByRoom = [];
        $actualSkipExtra   = [];
        $totalInserted     = 0;
        $totalAuditLogged  = 0;
        $maxRowsPerRun     = (int)($plan['max_rows_per_run'] ?? BO_ROLLING_DEFAULT_MAX_ROWS_PER_RUN);

        foreach ($insertPlan as $rid => $bundle) {
            if ($totalInserted >= $maxRowsPerRun) {
                break;
            }
            $rid      = (int)$rid;
            $physCnt  = (int)$bundle['physical_rooms'];
            $actualAddedByRoom[$rid] = 0;
            $actualSkipExtra[$rid]   = 0;

            $noteBase = '[BC164-ROLLING] Gia hạn lịch tồn phòng ' . (int)$plan['horizon_days']
                . ' ngày (' . $plan['horizon_start'] . '..' . $plan['horizon_end'] . ') từ So_Luong_Phong=' . $physCnt;
            if ($customNote !== '') {
                $noteBase .= ' | ' . $customNote;
            }
            $noteFinal = mb_substr($noteBase, 0, 255, 'UTF-8');

            foreach ($bundle['dates'] as $d) {
                if ($totalInserted >= $maxRowsPerRun) {
                    break 2;
                }
                $maintForDay = 0;
                if (!empty($activeMaintBlocksByRt[$rid])) {
                    foreach ($activeMaintBlocksByRt[$rid] as $mb) {
                        if ($mb['from'] <= $d && $mb['to'] >= $d) {
                            $maintForDay++;
                        }
                    }
                    $maintForDay = min($physCnt, $maintForDay);
                }
                $availForDay = max(0, $physCnt - $maintForDay);
                $noteDay     = $maintForDay > 0
                    ? mb_substr($noteBase . ' | bao_tri=' . $maintForDay, 0, 255, 'UTF-8')
                    : $noteFinal;

                $stInsertStock->execute([
                    ':rid'     => $rid,
                    ':d'       => $d,
                    ':tong'    => $physCnt,
                    ':bao_tri' => $maintForDay,
                    ':avail'   => $availForDay,
                    ':src'     => $sourceTag,
                    ':uid'     => $actorUserId,
                    ':rid_chk' => $rid,
                    ':d_chk'   => $d,
                ]);

                if ($stInsertStock->rowCount() > 0) {
                    $stInsertLog->execute([
                        ':rid'    => $rid,
                        ':d'      => $d,
                        ':t_post' => $physCnt,
                        ':a_post' => $availForDay,
                        ':src'    => $sourceTag,
                        ':uid'    => $actorUserId,
                        ':role'   => $actorRole,
                        ':note'   => $noteDay,
                    ]);
                    $actualAddedByRoom[$rid]++;
                    $totalInserted++;
                    $totalAuditLogged++;
                } else {
                    $actualSkipExtra[$rid]++;
                }
            }
        }

        if ($ownTx) {
            $db->commit();
        }
        if ($totalInserted > 0 && !$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        $totalSkippedExisting = 0;
        foreach ($plan['per_room'] as &$pr) {
            $rid = (int)$pr['room_type_id'];
            if (isset($actualAddedByRoom[$rid])) {
                $pr['added']            = $actualAddedByRoom[$rid];
                $pr['skipped_existing'] = (int)$pr['skipped_existing'] + (int)$actualSkipExtra[$rid];
            } else {
                $pr['added'] = 0;
            }
            $totalSkippedExisting += (int)$pr['skipped_existing'];
        }
        unset($pr);

        unset($plan['_actor'], $plan['_insert_plan']);
        $plan['dry_run']           = false;
        $plan['added']             = $totalInserted;
        $plan['skipped_existing']  = $totalSkippedExisting;
        $plan['audit_rows_logged'] = $totalAuditLogged;
        $plan['message']           = sprintf(
            'Đã gia hạn cửa sổ lịch tồn phòng %d ngày (%s → %s): thêm mới %d dòng, giữ nguyên %d dòng đã tồn tại, ghi %d bản ghi nhật ký kiểm toán.',
            (int)$plan['horizon_days'],
            date('d/m/Y', strtotime((string)$plan['horizon_start'])),
            date('d/m/Y', strtotime((string)$plan['horizon_end'])),
            $totalInserted,
            $totalSkippedExisting,
            $totalAuditLogged
        );

        return $plan;
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[rolling-inventory] executeRollingInventoryExtension error: ' . $e->getMessage());
        return [
            'ok'                 => false,
            'success'            => false,
            'http_status'        => 500,
            'reason'             => 'db_error',
            'message'            => 'Không thể gia hạn cửa sổ lịch tồn phòng tương lai vào cơ sở dữ liệu.',
            'dry_run'            => false,
            'horizon_days'       => (int)($options['horizon_days'] ?? 365),
            'reference_date'     => _boNormalizeRollingInvRefDate(isset($options['reference_date']) ? (string)$options['reference_date'] : null),
            'horizon_start'      => null,
            'horizon_end'        => null,
            'added'              => 0,
            'skipped_existing'   => 0,
            'skipped_ineligible' => 0,
            'audit_rows_logged'  => 0,
            'per_room'           => [],
            'ineligible_rooms'   => [],
        ];
    }
}
