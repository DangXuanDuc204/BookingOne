<?php
/**
 * includes/service-functions.php
 * Nghiệp vụ QUẢN LÝ DỊCH VỤ ĐI KÈM (DICHVU, KHACHSAN_DICHVU, LOAI_PHONG_DICHVU, DATPHONG_DICHVU)
 * dành cho Quản trị viên (admin / super_admin) và Chủ khách sạn / Đối tác (hotel_admin).
 *
 * Quy tắc phân quyền & nghiệp vụ:
 *  1. Chỉ Admin (admin, super_admin) được quản lý danh mục dịch vụ dùng chung (DICHVU).
 *  2. Đối tác (hotel_admin) chỉ được cấu hình dịch vụ cho khách sạn & loại phòng thuộc quyền sở hữu (DOITAC.Ma_Nguoi_Dung = UserId, Trang_Thai = 'active').
 *  3. Phân biệt rõ 3 chế độ giá:
 *     - 'paid'     : Thu phí (Mien_Phi = 0, Bao_Gom_Trong_Gia_Phong = 0, Gia_Dich_Vu > 0)
 *     - 'free'     : Miễn phí (Mien_Phi = 1, Bao_Gom_Trong_Gia_Phong = 0, Gia_Dich_Vu = 0)
 *     - 'included' : Đã bao gồm trong giá phòng (Mien_Phi = 0, Bao_Gom_Trong_Gia_Phong = 1, Gia_Dich_Vu = 0)
 *     Ngăn bán trùng hoặc thu phí sai (không cho phép vừa miễn phí/đã bao gồm vừa có giá > 0).
 *  4. Không xóa dữ liệu dịch vụ đã phát sinh trong đơn đặt phòng (DATPHONG_DICHVU).
 */

const VALID_SERVICE_TYPES             = ['an_uong', 'di_chuyen', 'thu_gian', 'tien_ich', 'khac'];
const VALID_SERVICE_STATUS            = ['active', 'inactive'];
const VALID_PRICING_MODES             = ['paid', 'free', 'included'];
const VALID_SERVICE_VERIFY_STATUS     = ['chua_xac_minh', 'cho_xac_nhan', 'da_xac_minh'];
const INTERNAL_SERVICE_PROVENANCE_URL = 'internal://bookingone-operational-catalog';
const MAX_SERVICE_PRICE_VND           = 100000000.0;
const LATE_CHECKOUT_SERVICE_ID             = 96;
const LATE_CHECKOUT_TARGET_TIME            = '15:00';

if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}
const LATE_CHECKOUT_POLICY_DISCLOSURE      = 'Tùy thuộc tình trạng phòng trống ngày trả phòng; có thể trùng khung giờ nhận phòng 14:00 nếu hết phòng dự phòng';
const LATE_CHECKOUT_CLEANING_BUFFER_NOTE   = 'Khung dọn phòng tiêu chuẩn 12:00–14:00; trả phòng muộn đến 15:00 vượt khung giờ nhận phòng 14:00 (+60 phút) nên mỗi phòng yêu cầu 01 suất phòng dự phòng quay vòng độc lập vào ngày trả phòng';

/**
 * Nhận diện dịch vụ Trả phòng muộn (mặc định #96 Trả phòng muộn đến 15:00 hoặc tên dịch vụ tương ứng).
 */
function boIsLateCheckoutService(int $serviceId, string $serviceName = ''): bool
{
    if ($serviceId === LATE_CHECKOUT_SERVICE_ID) {
        return true;
    }
    $norm = mb_strtolower(trim($serviceName), 'UTF-8');
    if ($norm === '') {
        return false;
    }
    return mb_strpos($norm, 'trả phòng muộn') !== false
        || mb_strpos($norm, 'tra phong muon') !== false
        || mb_strpos($norm, 'late check-out') !== false
        || mb_strpos($norm, 'late checkout') !== false;
}

/**
 * [BC164] Kiểm tra loại phòng có tích hợp sẵn dịch vụ Trả phòng muộn (#96) trong giá phòng
 * (LOAI_PHONG_DICHVU.Bao_Gom_Trong_Gia_Phong = 1, Trang_Thai = 'active', ví dụ LP #3 Luxury Suite / LP #6 Beach Suite).
 */
function boRoomTypeIncludesLateCheckout(PDO $db, int $roomTypeId): bool
{
    if ($roomTypeId <= 0) {
        return false;
    }
    try {
        $st = $db->prepare("
            SELECT 1
            FROM   LOAI_PHONG_DICHVU lpdv
            LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = lpdv.Ma_Dich_Vu
            WHERE  lpdv.Ma_Loai_Phong = :rid
              AND  lpdv.Trang_Thai = 'active'
              AND  lpdv.Bao_Gom_Trong_Gia_Phong = 1
              AND  (
                   lpdv.Ma_Dich_Vu = :lc_sid
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check-out%'
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late checkout%'
              )
            LIMIT 1
        ");
        $st->execute([':rid' => $roomTypeId, ':lc_sid' => LATE_CHECKOUT_SERVICE_ID]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * [BC164] Kiểm tra đơn đặt phòng có gắn tường minh dịch vụ Trả phòng muộn (#96) trong DATPHONG_DICHVU hay không.
 */
function boBookingHasExplicitLateCheckout(PDO $db, int $bookingId): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    try {
        $st = $db->prepare("
            SELECT 1
            FROM   DATPHONG_DICHVU dpdv
            LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
            WHERE  dpdv.Ma_Dat_Phong = :bid
              AND  (
                   dpdv.Ma_Dich_Vu = :lc_sid
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check-out%'
                   OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late checkout%'
              )
            LIMIT 1
        ");
        $st->execute([':bid' => $bookingId, ':lc_sid' => LATE_CHECKOUT_SERVICE_ID]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * [BC164] Đếm tổng số phòng đang hoạt động ĐÃ GIỮ dịch vụ Trả phòng muộn (#96) trên cùng
 * (Ma_Loai_Phong = $roomTypeId, Ngay_Tra_Phong = $checkoutDate), tính trên cả 2 nguồn không đếm trùng:
 *  1) Đơn đặt tường minh trong DATPHONG_DICHVU (Ma_Dich_Vu = 96 hoặc tên Trả phòng muộn)
 *  2) Đơn thuộc hạng Suite có sẵn trong LOAI_PHONG_DICHVU (Bao_Gom_Trong_Gia_Phong = 1, Trang_Thai = 'active')
 * Chỉ tính đơn đang hiệu lực (Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')), loại trừ $excludeBookingId.
 * Khi $forUpdate = true, sử dụng LOCK IN SHARE MODE để buộc InnoDB đọc dữ liệu hiện tại (current read),
 * tránh đọc snapshot cũ dưới mức cô lập REPEATABLE READ sau khi đã khóa dòng PHONG_TON ... FOR UPDATE.
 */
function boCountActiveLateCheckoutRooms(
    PDO $db,
    int $roomTypeId,
    string $checkoutDate,
    int $excludeBookingId = 0,
    bool $forUpdate = false
): array {
    $result = [
        'existing_late_checkout_rooms'       => 0,
        'explicit_late_checkout_rooms'       => 0,
        'suite_included_late_checkout_rooms' => 0,
        'existing_late_checkout_bookings'    => 0,
        'booking_ids'                        => [],
    ];
    if ($roomTypeId <= 0 || trim($checkoutDate) === '') {
        return $result;
    }

    $params = [
        ':lc_sid1' => LATE_CHECKOUT_SERVICE_ID,
        ':lc_sid2' => LATE_CHECKOUT_SERVICE_ID,
        ':rid'     => $roomTypeId,
        ':co_date' => trim($checkoutDate),
    ];
    $excludeSql = '';
    if ($excludeBookingId > 0) {
        $excludeSql             = ' AND dp.Ma_Dat_Phong <> :exclude_bid';
        $params[':exclude_bid'] = $excludeBookingId;
    }
    $lockSql = $forUpdate ? ' LOCK IN SHARE MODE' : '';

    $st = $db->prepare("
        SELECT dp.Ma_Dat_Phong,
               GREATEST(1, COALESCE(dpp.So_Luong_Phong, 1)) AS So_Luong_Phong,
               EXISTS (
                   SELECT 1
                   FROM   DATPHONG_DICHVU dpdv
                   LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                   WHERE  dpdv.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  (
                          dpdv.Ma_Dich_Vu = :lc_sid1
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check-out%'
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late checkout%'
                     )
               ) AS has_explicit,
               EXISTS (
                   SELECT 1
                   FROM   LOAI_PHONG_DICHVU lpdv
                   LEFT JOIN DICHVU dv2 ON dv2.Ma_Dich_Vu = lpdv.Ma_Dich_Vu
                   WHERE  lpdv.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                     AND  lpdv.Trang_Thai = 'active'
                     AND  lpdv.Bao_Gom_Trong_Gia_Phong = 1
                     AND  (
                          lpdv.Ma_Dich_Vu = :lc_sid2
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%late check-out%'
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%late checkout%'
                     )
               ) AS has_suite_included
        FROM   DATPHONG dp
        JOIN   DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE  dpp.Ma_Loai_Phong = :rid
          AND  dp.Ngay_Tra_Phong = :co_date
          AND  dp.Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong'){$excludeSql}
        ORDER  BY dp.Ma_Dat_Phong ASC{$lockSql}
    ");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $seenBookings = [];
    foreach ($rows as $row) {
        $hasExplicit = ((int)($row['has_explicit'] ?? 0) === 1);
        $hasSuite    = ((int)($row['has_suite_included'] ?? 0) === 1);
        if (!$hasExplicit && !$hasSuite) {
            continue;
        }
        $roomsCnt = max(1, (int)($row['So_Luong_Phong'] ?? 1));
        $bid      = (int)($row['Ma_Dat_Phong'] ?? 0);

        $result['existing_late_checkout_rooms'] += $roomsCnt;
        if ($hasExplicit) {
            $result['explicit_late_checkout_rooms'] += $roomsCnt;
        } else {
            $result['suite_included_late_checkout_rooms'] += $roomsCnt;
        }
        if ($bid > 0 && !isset($seenBookings[$bid])) {
            $seenBookings[$bid] = true;
            $result['booking_ids'][] = $bid;
        }
    }
    $result['existing_late_checkout_bookings'] = count($result['booking_ids']);
    return $result;
}

/**
 * [BC163 + BC164] Kiểm tra quỹ suất phòng dự phòng quay vòng tổng hợp (aggregate turnover capacity)
 * cho dịch vụ Trả phòng muộn đến 15:00 (#96), hỗ trợ khóa dòng FOR UPDATE chống race condition.
 *
 * Quy tắc nghiệp vụ đồng bộ 100% giữa PHP Checkout, Đổi ngày & Flask AI (goi_y_dich_vu.py):
 * - Chính sách chuẩn KS #1..#4: Trả phòng 12:00 / Nhận phòng 14:00 (khung dọn phòng 12:00–14:00);
 *   trả phòng muộn 15:00 vượt giờ nhận phòng 14:00 (+60 phút).
 * - Khi $forUpdate === true: khóa độc quyền dòng PHONG_TON (Ma_Loai_Phong, Ngay_Luu_Tru = $checkoutDate) FOR UPDATE,
 *   rồi đọc current-read tổng số phòng đang giữ #96 (DATPHONG_DICHVU + Suite LOAI_PHONG_DICHVU).
 * - Tính remaining_turnover_slots = max(0, So_Phong_Con_Trong - existing_late_checkout_rooms).
 * - Chỉ khả dụng khi tồn tại bản ghi PHONG_TON, Dung_Ban == 0 và remaining_turnover_slots >= $roomsRequested.
 */
function boEvaluateLateCheckoutAvailability(
    PDO $db,
    int $roomTypeId,
    string $checkoutDate,
    int $roomsRequested = 1,
    int $excludeBookingId = 0,
    bool $forUpdate = false
): array {
    $roomsNeeded = max(1, $roomsRequested);
    $coDate      = trim($checkoutDate);
    $excludeId   = max(0, $excludeBookingId);

    $stdCheckin  = '14:00';
    $stdCheckout = '12:00';
    if ($roomTypeId > 0) {
        try {
            $stPol = $db->prepare("
                SELECT cs.Gio_Nhan_Phong, cs.Gio_Tra_Phong
                FROM   LOAI_PHONG lp
                LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = lp.Ma_Khach_San
                WHERE  lp.Ma_Loai_Phong = :rid
                LIMIT  1
            ");
            $stPol->execute([':rid' => $roomTypeId]);
            $polRow = $stPol->fetch(PDO::FETCH_ASSOC);
            if ($polRow) {
                if (!empty($polRow['Gio_Nhan_Phong'])) {
                    $stdCheckin = substr((string)$polRow['Gio_Nhan_Phong'], 0, 5);
                }
                if (!empty($polRow['Gio_Tra_Phong'])) {
                    $stdCheckout = substr((string)$polRow['Gio_Tra_Phong'], 0, 5);
                }
            }
        } catch (Throwable $e) {
            // Giữ khung giờ chuẩn mặc định 14:00 / 12:00
        }
    }

    $parseMin = static function (string $hhmm, int $fallback): int {
        if (!preg_match('/^(\d{2}):(\d{2})$/', $hhmm, $tm)) {
            return $fallback;
        }
        return ((int)$tm[1] * 60) + (int)$tm[2];
    };
    $stdCheckoutMin  = $parseMin($stdCheckout, 12 * 60);
    $stdCheckinMin   = $parseMin($stdCheckin, 14 * 60);
    $lateTargetMin   = $parseMin(LATE_CHECKOUT_TARGET_TIME, 15 * 60);
    $cleaningWinMin  = max(0, $stdCheckinMin - $stdCheckoutMin);
    $overlapMin      = max(0, $lateTargetMin - $stdCheckinMin);
    $overlapsCheckin = ($lateTargetMin > $stdCheckinMin);

    $cleaningNote = sprintf(
        'Khung dọn phòng tiêu chuẩn %s–%s (%d phút); trả phòng muộn đến %s%s nên mỗi phòng cần 01 suất phòng dự phòng quay vòng độc lập vào ngày trả phòng',
        $stdCheckout,
        $stdCheckin,
        $cleaningWinMin,
        LATE_CHECKOUT_TARGET_TIME,
        $overlapsCheckin ? (' trùng khung nhận phòng ' . $stdCheckin . ' (+' . $overlapMin . ' phút)') : ''
    );

    $base = [
        'available'                            => false,
        'ok'                                   => false,
        'status'                               => 'unavailable_for_dates',
        'reason'                               => 'invalid_checkout_date',
        'message'                              => '',
        'policy_disclosure'                    => LATE_CHECKOUT_POLICY_DISCLOSURE,
        'cleaning_buffer_disclosure'           => $cleaningNote,
        'room_type_id'                         => $roomTypeId,
        'checkout_date'                        => $coDate,
        'rooms_requested'                      => $roomsNeeded,
        'exclude_booking_id'                   => $excludeId,
        'for_update_locked'                    => false,
        'available_turnover_rooms'             => 0,
        'physical_total_rooms'                 => 0,
        'maintenance_rooms'                    => 0,
        'existing_late_checkout_rooms'         => 0,
        'explicit_late_checkout_rooms'         => 0,
        'suite_included_late_checkout_rooms'   => 0,
        'existing_late_checkout_bookings'      => 0,
        'existing_late_checkout_booking_ids'   => [],
        'remaining_turnover_slots'             => 0,
        'exhausted_by_existing_late_checkouts' => false,
        'stop_sell'                            => false,
        'inventory_row_found'                  => false,
        'standard_checkin_time'                => $stdCheckin,
        'standard_checkout_time'               => $stdCheckout,
        'late_checkout_time'                   => LATE_CHECKOUT_TARGET_TIME,
        'cleaning_window_minutes'              => $cleaningWinMin,
        'overlap_with_checkin_minutes'         => $overlapMin,
        'overlaps_standard_checkin'            => $overlapsCheckin,
    ];

    if ($roomTypeId <= 0 || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $coDate, $m)) {
        $base['message'] = 'Ngày trả phòng hoặc loại phòng không hợp lệ để kiểm tra tồn phòng dự phòng trả phòng muộn.';
        return $base;
    }
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        $base['message'] = 'Ngày trả phòng không tồn tại trên lịch Dương lịch nên không thể áp dụng trả phòng muộn.';
        return $base;
    }

    $lockSql = $forUpdate ? ' FOR UPDATE' : '';
    $stTon = $db->prepare("
        SELECT Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Giu_Cho, So_Phong_Da_Xac_Nhan,
               So_Phong_Bao_Tri, So_Phong_Con_Trong, Dung_Ban
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong = :rid
          AND  Ngay_Luu_Tru  = :co_date
        LIMIT  1{$lockSql}
    ");
    $stTon->execute([':rid' => $roomTypeId, ':co_date' => $coDate]);
    $tonRow = $stTon->fetch(PDO::FETCH_ASSOC);

    $coDisp = $m[3] . '/' . $m[2] . '/' . $m[1];

    if (!$tonRow) {
        $base['reason']  = 'missing_turnover_inventory';
        $base['message'] = 'Chưa có lịch tồn phòng ngày trả phòng (' . $coDisp . ') để đảm bảo phòng dự phòng cho khung giờ dọn phòng ' . $stdCheckout . '–' . $stdCheckin . ' và nhận phòng ' . $stdCheckin . '.';
        return $base;
    }

    $availRooms = max(0, (int)($tonRow['So_Phong_Con_Trong'] ?? 0));
    $totalRooms = max(0, (int)($tonRow['Tong_So_Phong'] ?? 0));
    $maintRooms = max(0, (int)($tonRow['So_Phong_Bao_Tri'] ?? 0));
    $stopSell   = ((int)($tonRow['Dung_Ban'] ?? 0) === 1);

    $existingAgg       = boCountActiveLateCheckoutRooms($db, $roomTypeId, $coDate, $excludeId, $forUpdate);
    $existingLateRooms = (int)$existingAgg['existing_late_checkout_rooms'];
    $remainingSlots    = max(0, $availRooms - $existingLateRooms);

    $base['inventory_row_found']                  = true;
    $base['for_update_locked']                    = $forUpdate;
    $base['available_turnover_rooms']             = $availRooms;
    $base['physical_total_rooms']                 = $totalRooms;
    $base['maintenance_rooms']                    = $maintRooms;
    $base['existing_late_checkout_rooms']         = $existingLateRooms;
    $base['explicit_late_checkout_rooms']         = (int)$existingAgg['explicit_late_checkout_rooms'];
    $base['suite_included_late_checkout_rooms']   = (int)$existingAgg['suite_included_late_checkout_rooms'];
    $base['existing_late_checkout_bookings']      = (int)$existingAgg['existing_late_checkout_bookings'];
    $base['existing_late_checkout_booking_ids']   = (array)$existingAgg['booking_ids'];
    $base['remaining_turnover_slots']             = $remainingSlots;
    $base['stop_sell']                            = $stopSell;
    $base['exhausted_by_existing_late_checkouts'] = (!$stopSell && $availRooms >= $roomsNeeded && $remainingSlots < $roomsNeeded);

    if ($stopSell) {
        $base['reason']  = 'checkout_date_stop_sell';
        $base['message'] = 'Hạng phòng đang tạm dừng bán (Dung_Ban = 1) vào ngày trả phòng (' . $coDisp . '), không hỗ trợ trả phòng muộn đến ' . LATE_CHECKOUT_TARGET_TIME . '.';
        return $base;
    }

    if ($remainingSlots < $roomsNeeded) {
        $base['reason'] = 'insufficient_turnover_buffer';
        if ($existingLateRooms > 0) {
            $base['message'] = 'Không đủ suất phòng dự phòng quay vòng ngày trả phòng (' . $coDisp . ': trống ' . $availRooms . ' phòng, đã có ' . $existingLateRooms . ' phòng giữ trả phòng muộn ' . LATE_CHECKOUT_TARGET_TIME . ' → còn ' . $remainingSlots . ' suất, cần tối thiểu ' . $roomsNeeded . ' suất để đảm bảo dọn phòng ' . $stdCheckout . '–' . $stdCheckin . ' và tránh trùng khung giờ nhận phòng ' . $stdCheckin . ').';
        } else {
            $base['message'] = 'Không đủ phòng dự phòng ngày trả phòng (' . $coDisp . ': còn ' . $availRooms . ' phòng trống' . ($maintRooms > 0 ? (', ' . $maintRooms . ' phòng bảo trì') : '') . ', cần tối thiểu ' . $roomsNeeded . ' phòng dự phòng để đảm bảo dọn phòng ' . $stdCheckout . '–' . $stdCheckin . ' và tránh trùng khung giờ nhận phòng ' . $stdCheckin . ').';
        }
        return $base;
    }

    $base['available'] = true;
    $base['ok']        = true;
    $base['status']    = 'available';
    $base['reason']    = 'ok';
    $base['message']   = 'Khả dụng ngày trả phòng ' . $coDisp . ' (còn ' . $remainingSlots . '/' . $availRooms . ' suất phòng dự phòng quay vòng'
        . ($existingLateRooms > 0 ? ('; đã giữ ' . $existingLateRooms . ' phòng trả muộn') : '')
        . '). ' . LATE_CHECKOUT_POLICY_DISCLOSURE . '.';
    return $base;
}

/**
 * [BC164] Khóa dòng PHONG_TON (Ma_Loai_Phong, Ngay_Luu_Tru = $checkoutDate) FOR UPDATE và kiểm định nguyên tử
 * quỹ suất phòng dự phòng quay vòng cho dịch vụ Trả phòng muộn đến 15:00 (#96).
 *
 * Bắt buộc gọi TRONG cùng transaction ($db->beginTransaction()) của luồng đặt phòng (xu-ly-dat-phong.php)
 * và luồng đổi ngày (executeBookingDateChange) SAU khi đã khóa/kiểm tra tồn phòng các đêm lưu trú [checkin, checkout)
 * để đảm bảo thứ tự khóa ngày tăng dần, chống deadlock và chống oversell đồng thời.
 */
function boAssertLateCheckoutCapacityWithLock(
    PDO $db,
    int $roomTypeId,
    string $checkoutDate,
    int $roomsRequested,
    int $excludeBookingId = 0
): array {
    $eval = boEvaluateLateCheckoutAvailability(
        $db,
        $roomTypeId,
        $checkoutDate,
        $roomsRequested,
        $excludeBookingId,
        true
    );
    $eval['locked']         = (bool)($eval['for_update_locked'] ?? false);
    $eval['in_transaction'] = $db->inTransaction();
    $eval['http_status']    = !empty($eval['available']) ? 200 : 409;
    return $eval;
}

/**
 * [BC165] Đếm hàng loạt số phòng đang hoạt động ĐÃ GIỮ dịch vụ Trả phòng muộn 15:00 (#96)
 * trên nhiều ngày cùng lúc cho 1 Ma_Loai_Phong trong 1 truy vấn duy nhất (0 N+1).
 * Bao gồm CẢ đơn đặt tường minh trong DATPHONG_DICHVU VÀ đơn hạng Suite có sẵn trong LOAI_PHONG_DICHVU
 * (Bao_Gom_Trong_Gia_Phong = 1, Trang_Thai = 'active'), chống đếm trùng trên cùng đơn.
 * Khi $forUpdate = true, sử dụng LOCK IN SHARE MODE để buộc InnoDB đọc hiện tại (current read).
 *
 * @param string[] $dates Danh sách ngày YYYY-MM-DD
 * @return array<string, array<string, mixed>>
 */
function boCountActiveLateCheckoutRoomsByDates(
    PDO $db,
    int $roomTypeId,
    array $dates,
    int $excludeBookingId = 0,
    bool $forUpdate = false
): array {
    $cleanDates = [];
    foreach ($dates as $rawDate) {
        $d = trim((string)$rawDate);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            $cleanDates[$d] = $d;
        }
    }
    ksort($cleanDates, SORT_STRING);

    $map = [];
    foreach ($cleanDates as $d) {
        $map[$d] = [
            'existing_late_checkout_rooms'       => 0,
            'explicit_late_checkout_rooms'       => 0,
            'suite_included_late_checkout_rooms' => 0,
            'existing_late_checkout_bookings'    => 0,
            'booking_ids'                        => [],
        ];
    }
    if ($roomTypeId <= 0 || empty($cleanDates)) {
        return $map;
    }

    $params = [
        ':lc_sid1' => LATE_CHECKOUT_SERVICE_ID,
        ':lc_sid2' => LATE_CHECKOUT_SERVICE_ID,
        ':rid'     => $roomTypeId,
    ];
    $ph = [];
    $idx = 0;
    foreach ($cleanDates as $d) {
        $k = ':d_' . $idx++;
        $ph[] = $k;
        $params[$k] = $d;
    }
    $excludeSql = '';
    if ($excludeBookingId > 0) {
        $excludeSql             = ' AND dp.Ma_Dat_Phong <> :exclude_bid';
        $params[':exclude_bid'] = $excludeBookingId;
    }
    $lockSql = $forUpdate ? ' LOCK IN SHARE MODE' : '';

    $st = $db->prepare("
        SELECT dp.Ma_Dat_Phong,
               DATE_FORMAT(dp.Ngay_Tra_Phong, '%Y-%m-%d') AS Checkout_Date,
               GREATEST(1, COALESCE(dpp.So_Luong_Phong, 1)) AS So_Luong_Phong,
               EXISTS (
                   SELECT 1
                   FROM   DATPHONG_DICHVU dpdv
                   LEFT JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                   WHERE  dpdv.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  (
                          dpdv.Ma_Dich_Vu = :lc_sid1
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late check-out%'
                          OR LOWER(COALESCE(dv.Ten_Dich_Vu, '')) LIKE '%late checkout%'
                     )
               ) AS has_explicit,
               EXISTS (
                   SELECT 1
                   FROM   LOAI_PHONG_DICHVU lpdv
                   LEFT JOIN DICHVU dv2 ON dv2.Ma_Dich_Vu = lpdv.Ma_Dich_Vu
                   WHERE  lpdv.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                     AND  lpdv.Trang_Thai = 'active'
                     AND  lpdv.Bao_Gom_Trong_Gia_Phong = 1
                     AND  (
                          lpdv.Ma_Dich_Vu = :lc_sid2
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%trả phòng muộn%'
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%tra phong muon%'
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%late check-out%'
                          OR LOWER(COALESCE(dv2.Ten_Dich_Vu, '')) LIKE '%late checkout%'
                     )
               ) AS has_suite_included
        FROM   DATPHONG dp
        JOIN   DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE  dpp.Ma_Loai_Phong = :rid
          AND  dp.Ngay_Tra_Phong IN (" . implode(',', $ph) . ")
          AND  dp.Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong'){$excludeSql}
        ORDER  BY dp.Ngay_Tra_Phong ASC, dp.Ma_Dat_Phong ASC{$lockSql}
    ");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $seenByDate = [];
    foreach ($rows as $row) {
        $d = (string)($row['Checkout_Date'] ?? '');
        if (!isset($map[$d])) {
            continue;
        }
        $hasExplicit = ((int)($row['has_explicit'] ?? 0) === 1);
        $hasSuite    = ((int)($row['has_suite_included'] ?? 0) === 1);
        if (!$hasExplicit && !$hasSuite) {
            continue;
        }
        $bid      = (int)($row['Ma_Dat_Phong'] ?? 0);
        $roomsCnt = max(1, (int)($row['So_Luong_Phong'] ?? 1));
        if ($bid > 0 && isset($seenByDate[$d][$bid])) {
            continue;
        }
        if ($bid > 0) {
            $seenByDate[$d][$bid] = true;
            $map[$d]['booking_ids'][] = $bid;
        }

        $map[$d]['existing_late_checkout_rooms'] += $roomsCnt;
        if ($hasExplicit) {
            $map[$d]['explicit_late_checkout_rooms'] += $roomsCnt;
        } else {
            $map[$d]['suite_included_late_checkout_rooms'] += $roomsCnt;
        }
    }

    foreach ($map as $d => &$entry) {
        $entry['existing_late_checkout_bookings'] = count($entry['booking_ids']);
    }
    unset($entry);

    return $map;
}

/**
 * [BC165 — CHIỀU NGƯỢC / DIRECTION 2A] Kiểm định sức chứa khả dụng thực tế cho khách NHẬN PHÒNG / LƯU TRÚ
 * vào ngày $date sau khi trừ các suất phòng đã cam kết Trả phòng muộn 15:00 (#96, gồm DATPHONG_DICHVU & Suite LOAI_PHONG_DICHVU):
 *   effective_available_rooms(D) = max(0, raw_available_rooms(D) - active_late_checkout_rooms_on_date(D, excludeBookingId)).
 * Yêu cầu effective_available_rooms(D) >= $roomsRequested (và Dung_Ban == 0).
 */
function boEvaluateArrivalCapacityWithLateCheckout(
    PDO $db,
    int $roomTypeId,
    string $date,
    int $roomsRequested = 1,
    int $excludeBookingId = 0,
    bool $forUpdate = false
): array {
    $roomsNeeded = max(1, $roomsRequested);
    $dClean      = trim($date);
    $excludeId   = max(0, $excludeBookingId);

    $base = [
        'ok'                                 => false,
        'available'                          => false,
        'http_status'                        => 409,
        'reason'                             => 'invalid_date',
        'room_type_id'                       => $roomTypeId,
        'date'                               => $dClean,
        'rooms_requested'                    => $roomsNeeded,
        'exclude_booking_id'                 => $excludeId,
        'raw_available_rooms'                => 0,
        'active_late_checkout_rooms'         => 0,
        'explicit_late_checkout_rooms'       => 0,
        'suite_included_late_checkout_rooms' => 0,
        'active_late_checkout_booking_ids'   => [],
        'effective_available_rooms'          => 0,
        'late_checkout_blocked'              => false,
        'stop_sell'                          => false,
        'for_update_locked'                  => false,
        'message'                            => '',
    ];

    if ($roomTypeId <= 0 || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dClean, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        $base['http_status'] = 400;
        $base['message']     = 'Ngày lưu trú hoặc loại phòng không hợp lệ để kiểm tra sức chứa quay vòng.';
        return $base;
    }

    $useLock = ($forUpdate && $db->inTransaction());
    $lockSql = $useLock ? ' FOR UPDATE' : '';
    $st = $db->prepare("
        SELECT Tong_So_Phong, So_Phong_Da_Dat, COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               So_Phong_Con_Trong, Dung_Ban
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong = :rid
          AND  Ngay_Luu_Tru  = :d
        LIMIT  1{$lockSql}
    ");
    $st->execute([':rid' => $roomTypeId, ':d' => $dClean]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $dLabel = $m[3] . '/' . $m[2] . '/' . $m[1];

    if (!$row) {
        $base['reason']  = 'missing_data';
        $base['message'] = 'Chưa có dữ liệu tồn phòng cho ngày ' . $dLabel . '.';
        return $base;
    }

    $tong     = max(0, (int)($row['Tong_So_Phong'] ?? 0));
    $booked   = max(0, (int)($row['So_Phong_Da_Dat'] ?? 0));
    $maint    = max(0, (int)($row['So_Phong_Bao_Tri'] ?? 0));
    $conTrong = max(0, (int)($row['So_Phong_Con_Trong'] ?? 0));
    $stopSell = ((int)($row['Dung_Ban'] ?? 0) === 1);
    $rawAvail = $stopSell ? 0 : max(0, min($conTrong, $tong - $booked - $maint));

    $lcAgg   = boCountActiveLateCheckoutRooms($db, $roomTypeId, $dClean, $excludeId, $useLock);
    $lcRooms = (int)$lcAgg['existing_late_checkout_rooms'];
    $effAvail = $stopSell ? 0 : max(0, $rawAvail - $lcRooms);

    $base['raw_available_rooms']                = $rawAvail;
    $base['active_late_checkout_rooms']         = $lcRooms;
    $base['explicit_late_checkout_rooms']       = (int)$lcAgg['explicit_late_checkout_rooms'];
    $base['suite_included_late_checkout_rooms'] = (int)$lcAgg['suite_included_late_checkout_rooms'];
    $base['active_late_checkout_booking_ids']   = (array)$lcAgg['booking_ids'];
    $base['effective_available_rooms']          = $effAvail;
    $base['stop_sell']                          = $stopSell;
    $base['for_update_locked']                  = $useLock;

    if ($stopSell) {
        $base['reason']  = 'stop_sell';
        $base['message'] = 'Loại phòng đang tạm dừng bán (Dung_Ban = 1) vào ngày ' . $dLabel . '.';
        return $base;
    }
    if ($rawAvail < $roomsNeeded) {
        $base['reason']  = ($rawAvail === 0) ? 'out_of_stock' : 'insufficient_rooms';
        $base['message'] = 'Ngày ' . $dLabel . ' chỉ còn ' . $rawAvail . ' phòng trống (cần ' . $roomsNeeded . ' phòng).';
        return $base;
    }
    if ($effAvail < $roomsNeeded) {
        $base['reason']                = 'late_checkout_turnover_reserved';
        $base['late_checkout_blocked'] = true;
        $base['message']               = 'Ngày ' . $dLabel . ' còn ' . $rawAvail . ' phòng trống nhưng đã cam kết '
            . $lcRooms . ' phòng giữ suất Trả phòng muộn ' . LATE_CHECKOUT_TARGET_TIME . ' (#96) → chỉ còn '
            . $effAvail . ' phòng khả dụng cho lượt nhận phòng 14:00 (không đủ ' . $roomsNeeded . ' phòng yêu cầu).';
        return $base;
    }

    $base['ok']          = true;
    $base['available']   = true;
    $base['http_status'] = 200;
    $base['reason']      = 'ok';
    $base['message']     = 'Đủ sức chứa nhận phòng ngày ' . $dLabel . ' (khả dụng ' . $effAvail . '/' . $rawAvail . ' phòng sau khi bảo vệ ' . $lcRooms . ' suất trả phòng muộn 15:00).';
    return $base;
}

/**
 * [BC165 — CHIỀU NGƯỢC / DIRECTION 2B] Bảo vệ quỹ phòng quay vòng Trả phòng muộn 15:00 (#96)
 * khi Hotel Admin / Admin cập nhật tồn phòng, tăng phòng bảo trì hoặc dừng bán trên ngày $date:
 * Tuyệt đối chặn (HTTP 409) mọi thao tác làm So_Phong_Con_Trong(D) giảm xuống thấp hơn
 * tổng số phòng đang giữ #96 (DATPHONG_DICHVU + Suite LOAI_PHONG_DICHVU) trả phòng vào ngày D.
 */
function boAssertInventoryUpdateRespectsLateCheckout(
    PDO $db,
    int $roomTypeId,
    string $date,
    int $proposedAvailableRooms,
    int $proposedStopSell = 0,
    int $excludeBookingId = 0,
    bool $forUpdate = true
): array {
    $dClean = trim($date);
    $useLock = ($forUpdate && $db->inTransaction());
    $lcAgg = boCountActiveLateCheckoutRooms($db, $roomTypeId, $dClean, max(0, $excludeBookingId), $useLock);
    $committed = (int)$lcAgg['existing_late_checkout_rooms'];
    $ids = (array)$lcAgg['booking_ids'];
    $dLabel = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dClean, $m)
        ? ($m[3] . '/' . $m[2] . '/' . $m[1])
        : $dClean;

    if ($committed > 0 && $proposedAvailableRooms < $committed) {
        $idText = !empty($ids) ? (' (đơn #' . implode(', #', $ids) . ')') : '';
        return [
            'ok'                                 => false,
            'http_status'                        => 409,
            'reason'                             => 'below_committed_late_checkout',
            'date'                               => $dClean,
            'proposed_available_rooms'           => $proposedAvailableRooms,
            'committed_late_checkout_rooms'      => $committed,
            'explicit_late_checkout_rooms'       => (int)$lcAgg['explicit_late_checkout_rooms'],
            'suite_included_late_checkout_rooms' => (int)$lcAgg['suite_included_late_checkout_rooms'],
            'committed_booking_ids'              => $ids,
            'stop_sell_protects_late_checkout'   => false,
            'message'                            => 'Ngày ' . $dLabel . ': Không thể giảm số phòng còn trống xuống '
                . $proposedAvailableRooms . ' vì đang có ' . $committed . ' phòng cam kết Trả phòng muộn '
                . LATE_CHECKOUT_TARGET_TIME . ' (#96)' . $idText
                . ' cần tối thiểu ' . $committed . ' phòng dự phòng quay vòng. Đã hoàn tác toàn bộ thay đổi.',
        ];
    }

    return [
        'ok'                                 => true,
        'http_status'                        => 200,
        'reason'                             => 'ok',
        'date'                               => $dClean,
        'proposed_available_rooms'           => $proposedAvailableRooms,
        'committed_late_checkout_rooms'      => $committed,
        'explicit_late_checkout_rooms'       => (int)$lcAgg['explicit_late_checkout_rooms'],
        'suite_included_late_checkout_rooms' => (int)$lcAgg['suite_included_late_checkout_rooms'],
        'committed_booking_ids'              => $ids,
        'stop_sell_protects_late_checkout'   => ($proposedStopSell === 1 && $committed > 0),
        'message'                            => ($proposedStopSell === 1 && $committed > 0)
            ? ('Dừng bán ngày ' . $dLabel . ' đã bảo toàn ' . $proposedAvailableRooms . ' phòng trống cho ' . $committed . ' suất Trả phòng muộn 15:00 (#96) hiện có.')
            : 'Hợp lệ.',
    ];
}

/**
 * [BC165] Bổ sung dịch vụ Trả phòng muộn 15:00 (#96) vào đơn đặt phòng đang hiệu lực với khóa nguyên tử FOR UPDATE
 * (Level 1 PHONG_TON -> Level 2 DATPHONG chống deadlock) và kiểm định đầy đủ quỹ quay vòng Chiều 1.
 */
function boAddLateCheckoutServiceToBooking(
    PDO $db,
    int $bookingId,
    int $serviceId = LATE_CHECKOUT_SERVICE_ID
): array {
    if ($bookingId <= 0 || $serviceId <= 0) {
        return ['ok' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Thông tin đơn đặt phòng hoặc dịch vụ không hợp lệ.'];
    }

    $ownTx = !$db->inTransaction();
    $useSp = false;
    $rollbackFn = static function () use ($db, &$ownTx, &$useSp): void {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
            $ownTx = false;
        } elseif ($useSp && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_add_lc96_sp');
                $db->exec('RELEASE SAVEPOINT bo_add_lc96_sp');
            } catch (Throwable $e) {
            }
            $useSp = false;
        }
    };

    try {
        if ($ownTx) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT bo_add_lc96_sp');
            $useSp = true;
        }

        // Pre-read không khóa để khóa Level 1 (PHONG_TON) theo thứ tự Ma_Loai_Phong ASC trước Level 2 (DATPHONG) chống deadlock (hỗ trợ đơn nhiều loại phòng WR-BOOK-002)
        $stPre = $db->prepare('
            SELECT dp.Ma_Khach_San, dp.Ngay_Tra_Phong, dpp.Ma_Loai_Phong
            FROM   DATPHONG dp
            JOIN   DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
            WHERE  dp.Ma_Dat_Phong = :bid
            ORDER  BY dpp.Ma_Loai_Phong ASC
        ');
        $stPre->execute([':bid' => $bookingId]);
        $preRows = $stPre->fetchAll(PDO::FETCH_ASSOC);
        if (empty($preRows)) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $preCo = (string)($preRows[0]['Ngay_Tra_Phong'] ?? '');
        $preRoomIds = [];
        foreach ($preRows as $pr) {
            $prRid = (int)($pr['Ma_Loai_Phong'] ?? 0);
            if ($prRid > 0) {
                $preRoomIds[$prRid] = $prRid;
            }
        }
        ksort($preRoomIds, SORT_NUMERIC);
        if (!empty($preRoomIds) && $preCo !== '') {
            $stLockTon = $db->prepare('SELECT Ma_Phong_Ton FROM PHONG_TON WHERE Ma_Loai_Phong = :rid AND Ngay_Luu_Tru = :d LIMIT 1 FOR UPDATE');
            foreach ($preRoomIds as $lockRid) {
                $stLockTon->execute([':rid' => $lockRid, ':d' => $preCo]);
                $stLockTon->fetchColumn();
            }
        }

        // Level 2: khóa dòng DATPHONG và đọc toàn bộ dòng DATPHONG_PHONG theo Ma_Loai_Phong ASC
        $stDp = $db->prepare('
            SELECT Ma_Dat_Phong, Ma_Khach_San, Ngay_Nhan_Phong, Ngay_Tra_Phong,
                   Trang_Thai_Dat_Phong, Tong_Tien
            FROM   DATPHONG
            WHERE  Ma_Dat_Phong = :bid
            LIMIT  1
            FOR UPDATE
        ');
        $stDp->execute([':bid' => $bookingId]);
        $dp = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $stLines = $db->prepare('
            SELECT Ma_Loai_Phong, SUM(GREATEST(1, COALESCE(So_Luong_Phong, 1))) AS So_Luong_Phong
            FROM   DATPHONG_PHONG
            WHERE  Ma_Dat_Phong = :bid
            GROUP  BY Ma_Loai_Phong
            ORDER  BY Ma_Loai_Phong ASC
        ');
        $stLines->execute([':bid' => $bookingId]);
        $dppLines = $stLines->fetchAll(PDO::FETCH_ASSOC);
        if (empty($dppLines)) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy chi tiết loại phòng của đơn đặt phòng.'];
        }

        if (!in_array((string)$dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong'], true)) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 409, 'reason' => 'booking_not_active', 'message' => 'Chỉ có thể bổ sung dịch vụ Trả phòng muộn cho đơn đặt phòng đang hiệu lực.'];
        }

        $hotelId  = (int)$dp['Ma_Khach_San'];
        $checkout = (string)$dp['Ngay_Tra_Phong'];

        if (boBookingHasExplicitLateCheckout($db, $bookingId)) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 409, 'reason' => 'already_has_late_checkout', 'message' => 'Đơn đặt phòng này đã có dịch vụ Trả phòng muộn (#96).'];
        }

        // Lọc các dòng loại phòng CHƯA bao gồm sẵn Trả phòng muộn 15:00 trong giá phòng
        $billableLines = [];
        $rooms = 0;
        foreach ($dppLines as $dl) {
            $lineRid = (int)$dl['Ma_Loai_Phong'];
            $lineQty = max(1, (int)$dl['So_Luong_Phong']);
            if ($lineRid > 0 && !boRoomTypeIncludesLateCheckout($db, $lineRid)) {
                $billableLines[$lineRid] = $lineQty;
                $rooms += $lineQty;
            }
        }
        if (empty($billableLines) || $rooms <= 0) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 409, 'reason' => 'included_service_cannot_be_billed', 'message' => 'Hạng phòng trong đơn đã bao gồm sẵn quyền lợi Trả phòng muộn 15:00 trong giá phòng, không thu phí trùng.'];
        }

        $stCfg = $db->prepare("
            SELECT ksdv.Gia_Dich_Vu, ksdv.Mien_Phi, ksdv.Bao_Gom_Trong_Gia_Phong,
                   dv.Ten_Dich_Vu, dv.Don_Vi_Tinh
            FROM   KHACHSAN_DICHVU ksdv
            JOIN   DICHVU dv ON dv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
            WHERE  ksdv.Ma_Khach_San = :hid
              AND  ksdv.Ma_Dich_Vu   = :sid
              AND  ksdv.Trang_Thai   = 'active'
              AND  ksdv.Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND  dv.Trang_Thai     = 'active'
              AND  dv.Trang_Thai_Xac_Minh = 'da_xac_minh'
            LIMIT  1
        ");
        $stCfg->execute([':hid' => $hotelId, ':sid' => $serviceId]);
        $cfg = $stCfg->fetch(PDO::FETCH_ASSOC);
        if (!$cfg) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'service_not_eligible', 'message' => 'Khách sạn chưa mở dịch vụ Trả phòng muộn (#96) đã xác minh.'];
        }

        // Kiểm định quỹ quay vòng nguyên tử cho TẤT CẢ loại phòng chưa bao gồm theo thứ tự Ma_Loai_Phong ASC
        $cap = null;
        $capByRoom = [];
        foreach ($billableLines as $lineRid => $lineQty) {
            $lineCap = boAssertLateCheckoutCapacityWithLock($db, $lineRid, $checkout, $lineQty, $bookingId);
            $capByRoom[$lineRid] = $lineCap;
            if (empty($lineCap['ok'])) {
                $rollbackFn();
                return [
                    'ok'                         => false,
                    'http_status'                => 409,
                    'reason'                     => (string)($lineCap['reason'] ?? 'insufficient_turnover_buffer'),
                    'late_checkout_availability' => $lineCap,
                    'message'                    => (string)($lineCap['message'] ?? 'Không đủ suất phòng dự phòng quay vòng cho dịch vụ Trả phòng muộn 15:00 (#96).'),
                ];
            }
            if ($cap === null) {
                $cap = $lineCap;
            }
        }

        $isFree    = ((int)$cfg['Mien_Phi'] === 1 || (int)$cfg['Bao_Gom_Trong_Gia_Phong'] === 1);
        $unitPrice = $isFree ? 0.0 : round(max(0.0, (float)$cfg['Gia_Dich_Vu']), 2);
        $lineTotal = round($unitPrice * $rooms, 2);

        $db->prepare("
            INSERT INTO DATPHONG_DICHVU (Ma_Dat_Phong, Ma_Dich_Vu, So_Luong, Don_Gia, Thanh_Tien, Ghi_Chu)
            VALUES (:bid, :sid, :qty, :price, :total, :note)
        ")->execute([
            ':bid'   => $bookingId,
            ':sid'   => $serviceId,
            ':qty'   => $rooms,
            ':price' => $unitPrice,
            ':total' => $lineTotal,
            ':note'  => $isFree ? 'Miễn phí' : ('Bổ sung trả phòng muộn 15:00 (' . (string)$cfg['Don_Vi_Tinh'] . ')'),
        ]);

        if ($lineTotal > 0.0) {
            $db->prepare('UPDATE DATPHONG SET Tong_Tien = Tong_Tien + :add_amt, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :bid')
               ->execute([':add_amt' => $lineTotal, ':bid' => $bookingId]);
        }

        if ($ownTx) {
            $db->commit();
            $ownTx = false;
        } elseif ($useSp) {
            $db->exec('RELEASE SAVEPOINT bo_add_lc96_sp');
            $useSp = false;
        }

        return [
            'ok'                         => true,
            'http_status'                => 200,
            'reason'                     => 'ok',
            'booking_id'                 => $bookingId,
            'service_id'                 => $serviceId,
            'rooms'                      => $rooms,
            'line_total'                 => $lineTotal,
            'late_checkout_availability' => $cap,
            'message'                    => 'Đã bổ sung dịch vụ Trả phòng muộn 15:00 (#96) cho đơn #' . $bookingId . '.',
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        return ['ok' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi bổ sung dịch vụ Trả phòng muộn.'];
    }
}

/**
 * [BC165] Hủy dịch vụ Trả phòng muộn 15:00 (#96) khỏi đơn đặt phòng đang hiệu lực (giải phóng ngay
 * suất quay vòng ngày trả phòng cho cả Chiều 1 lẫn Chiều 2).
 */
function boCancelLateCheckoutServiceFromBooking(
    PDO $db,
    int $bookingId,
    int $serviceId = LATE_CHECKOUT_SERVICE_ID
): array {
    if ($bookingId <= 0 || $serviceId <= 0) {
        return ['ok' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Thông tin đơn đặt phòng hoặc dịch vụ không hợp lệ.'];
    }

    $ownTx = !$db->inTransaction();
    $useSp = false;
    $rollbackFn = static function () use ($db, &$ownTx, &$useSp): void {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
            $ownTx = false;
        } elseif ($useSp && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_cancel_lc96_sp');
                $db->exec('RELEASE SAVEPOINT bo_cancel_lc96_sp');
            } catch (Throwable $e) {
            }
            $useSp = false;
        }
    };

    try {
        if ($ownTx) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT bo_cancel_lc96_sp');
            $useSp = true;
        }

        $stPre = $db->prepare('
            SELECT dp.Ngay_Tra_Phong, dpp.Ma_Loai_Phong
            FROM   DATPHONG dp
            LEFT JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
            WHERE  dp.Ma_Dat_Phong = :bid
            ORDER  BY dpp.Ma_Loai_Phong ASC
        ');
        $stPre->execute([':bid' => $bookingId]);
        $preRows = $stPre->fetchAll(PDO::FETCH_ASSOC);
        if (empty($preRows)) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }
        $preCo = (string)($preRows[0]['Ngay_Tra_Phong'] ?? '');
        $lockRids = [];
        foreach ($preRows as $pr) {
            $ridVal = (int)($pr['Ma_Loai_Phong'] ?? 0);
            if ($ridVal > 0) {
                $lockRids[$ridVal] = $ridVal;
            }
        }
        ksort($lockRids, SORT_NUMERIC);
        if (!empty($lockRids) && $preCo !== '') {
            $stLock = $db->prepare('SELECT Ma_Phong_Ton FROM PHONG_TON WHERE Ma_Loai_Phong = :rid AND Ngay_Luu_Tru = :d LIMIT 1 FOR UPDATE');
            foreach ($lockRids as $lRid) {
                $stLock->execute([':rid' => $lRid, ':d' => $preCo]);
                $stLock->fetchColumn();
            }
        }

        $stDp = $db->prepare('SELECT Ma_Dat_Phong, Trang_Thai_Dat_Phong, Tong_Tien FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stDp->execute([':bid' => $bookingId]);
        $dp = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }
        if (!in_array((string)$dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong'], true)) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 409, 'reason' => 'booking_not_active', 'message' => 'Không thể hủy dịch vụ trên đơn đã hủy hoặc đã trả phòng.'];
        }

        $stSum = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) AS amt, COUNT(*) AS cnt FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :bid AND Ma_Dich_Vu = :sid');
        $stSum->execute([':bid' => $bookingId, ':sid' => $serviceId]);
        $sumRow = $stSum->fetch(PDO::FETCH_ASSOC);
        if ((int)($sumRow['cnt'] ?? 0) === 0) {
            $rollbackFn();
            return ['ok' => false, 'http_status' => 404, 'reason' => 'service_not_attached', 'message' => 'Đơn đặt phòng không có dịch vụ Trả phòng muộn (#96) tường minh để hủy.'];
        }

        $removedAmt = round(max(0.0, (float)($sumRow['amt'] ?? 0.0)), 2);
        $db->prepare('DELETE FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :bid AND Ma_Dich_Vu = :sid')
           ->execute([':bid' => $bookingId, ':sid' => $serviceId]);

        if ($removedAmt > 0.0) {
            $db->prepare('UPDATE DATPHONG SET Tong_Tien = GREATEST(0, Tong_Tien - :sub_amt), Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :bid')
               ->execute([':sub_amt' => $removedAmt, ':bid' => $bookingId]);
        }

        if ($ownTx) {
            $db->commit();
            $ownTx = false;
        } elseif ($useSp) {
            $db->exec('RELEASE SAVEPOINT bo_cancel_lc96_sp');
            $useSp = false;
        }

        return [
            'ok'             => true,
            'http_status'    => 200,
            'reason'         => 'ok',
            'booking_id'     => $bookingId,
            'service_id'     => $serviceId,
            'removed_amount' => $removedAmt,
            'message'        => 'Đã hủy dịch vụ Trả phòng muộn 15:00 (#96) khỏi đơn #' . $bookingId . ' và giải phóng ngay suất phòng quay vòng.',
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        return ['ok' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi hủy dịch vụ Trả phòng muộn.'];
    }
}

/**
 * Kiểm tra dịch vụ có thuộc dữ liệu thử nghiệm/mẫu (Demo/Test) hoặc lỗi mất dấu '?' hay không.
 * Tuyệt đối không cho phép xác minh hoặc đổi tên gian lận các bản ghi này.
 */
function isLegacyDemoOrCorruptedServiceName(string $name, ?string $unit = null): bool
{
    $n = trim($name);
    if ($n === '' || strpos($n, '?') !== false) {
        return true;
    }
    if ($unit !== null && strpos((string)$unit, '?') !== false) {
        return true;
    }
    if (preg_match('/(\(|\[)\s*(demo|test)\s*(\)|\])/iu', $n)) {
        return true;
    }
    return false;
}

/**
 * Phân loại nguồn xác minh dịch vụ một cách trung thực:
 * - 'commercial_verified'  : Đã xác minh đối tác thương mại (có URL chính thức http/https)
 * - 'internal_operational' : Dịch vụ nội bộ đồ án (Admin xác nhận cho đơn vị vận hành nội bộ manual_admin)
 * - 'pending_verification' : Đối tác đã gửi cấu hình, đang chờ Admin Tổng xác nhận
 * - 'unverified'           : Chưa xác minh (gồm dịch vụ Demo/Test cũ — không hiển thị đặt công khai)
 */
function classifyServiceProvenance(?string $verifyStatus, ?string $sourceUrl): array
{
    $st  = trim((string)$verifyStatus);
    $url = trim((string)$sourceUrl);

    if ($st === 'da_xac_minh') {
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            return [
                'code'          => 'commercial_verified',
                'label'         => 'Xác minh đối tác',
                'badge_class'   => 'ha-badge--green',
                'is_verified'   => true,
                'is_internal'   => false,
                'is_commercial' => true,
                'source_url'    => $url,
            ];
        }
        return [
            'code'          => 'internal_operational',
            'label'         => 'Dịch vụ nội bộ đồ án',
            'badge_class'   => 'ha-badge--cyan',
            'is_verified'   => true,
            'is_internal'   => true,
            'is_commercial' => false,
            'source_url'    => $url !== '' ? $url : INTERNAL_SERVICE_PROVENANCE_URL,
        ];
    }

    if ($st === 'cho_xac_nhan') {
        return [
            'code'          => 'pending_verification',
            'label'         => 'Chờ Admin xác nhận',
            'badge_class'   => 'ha-badge--amber',
            'is_verified'   => false,
            'is_internal'   => false,
            'is_commercial' => false,
            'source_url'    => $url,
        ];
    }

    return [
        'code'          => 'unverified',
        'label'         => 'Chưa xác minh',
        'badge_class'   => 'ha-badge--slate',
        'is_verified'   => false,
        'is_internal'   => false,
        'is_commercial' => false,
        'source_url'    => $url,
    ];
}

/**
 * Chuẩn hóa thông tin chế độ giá và kiểm tra hợp lệ để ngăn thu phí sai / bán trùng.
 *
 * @return array ['ok' => bool, 'http_status' => int, 'reason' => string, 'message' => string, 'gia' => float, 'mien_phi' => int, 'bao_gom' => int, 'mode' => string]
 */
function parseAndValidateServicePricing(array $input): array
{
    $mode       = trim((string)($input['pricing_mode'] ?? ''));
    $rawFree    = isset($input['mien_phi']) ? (int)$input['mien_phi'] : 0;
    $rawIncl    = isset($input['bao_gom_trong_gia_phong']) ? (int)$input['bao_gom_trong_gia_phong'] : 0;
    $rawPrice   = $input['gia_dich_vu'] ?? null;

    if ($rawFree === 1 && $rawIncl === 1) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'conflicting_pricing_flags',
            'message'     => 'Một dịch vụ không thể đồng thời vừa là Miễn phí vừa là Đã bao gồm trong giá phòng.',
        ];
    }

    if ($mode === '') {
        if ($rawIncl === 1) {
            $mode = 'included';
        } elseif ($rawFree === 1) {
            $mode = 'free';
        } else {
            $mode = 'paid';
        }
    }

    if (!in_array($mode, VALID_PRICING_MODES, true)) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_pricing_mode',
            'message'     => 'Chế độ tính phí dịch vụ không hợp lệ (chỉ chấp nhận: paid, free, included).',
        ];
    }

    // Kiểm tra mâu thuẫn giữa mode và cờ truyền lên
    if ($mode === 'paid' && ($rawFree === 1 || $rawIncl === 1)) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'conflicting_pricing_flags',
            'message'     => 'Không thể chọn Thu phí đồng thời với Miễn phí hoặc Đã bao gồm trong giá phòng.',
        ];
    }

    $priceStr = is_string($rawPrice) ? str_replace([',', ' '], '', trim($rawPrice)) : (string)$rawPrice;
    $hasNumericPrice = ($priceStr !== '' && is_numeric($priceStr));
    $priceVal = $hasNumericPrice ? (float)$priceStr : 0.0;

    if ($hasNumericPrice && $priceVal < 0) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'negative_service_price',
            'message'     => 'Giá dịch vụ không được âm.',
        ];
    }

    if ($mode === 'free') {
        if ($hasNumericPrice && $priceVal > 0) {
            return [
                'ok'          => false,
                'http_status' => 400,
                'reason'      => 'invalid_free_price',
                'message'     => 'Dịch vụ miễn phí bắt buộc phải có giá bằng 0 VNĐ.',
            ];
        }
        return [
            'ok'          => true,
            'http_status' => 200,
            'reason'      => 'ok',
            'message'     => 'Hợp lệ',
            'gia'         => 0.0,
            'mien_phi'    => 1,
            'bao_gom'     => 0,
            'mode'        => 'free',
        ];
    }

    if ($mode === 'included') {
        if ($hasNumericPrice && $priceVal > 0) {
            return [
                'ok'          => false,
                'http_status' => 400,
                'reason'      => 'invalid_included_price',
                'message'     => 'Dịch vụ đã bao gồm trong giá phòng bắt buộc phải có giá thu thêm bằng 0 VNĐ.',
            ];
        }
        return [
            'ok'          => true,
            'http_status' => 200,
            'reason'      => 'ok',
            'message'     => 'Hợp lệ',
            'gia'         => 0.0,
            'mien_phi'    => 0,
            'bao_gom'     => 1,
            'mode'        => 'included',
        ];
    }

    // mode === 'paid'
    if (!$hasNumericPrice || $priceVal <= 0 || $priceVal > MAX_SERVICE_PRICE_VND) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_service_price',
            'message'     => 'Dịch vụ thu phí phải có giá lớn hơn 0 VNĐ và không vượt quá 100.000.000 VNĐ.',
        ];
    }

    return [
        'ok'          => true,
        'http_status' => 200,
        'reason'      => 'ok',
        'message'     => 'Hợp lệ',
        'gia'         => round($priceVal, 2),
        'mien_phi'    => 0,
        'bao_gom'     => 0,
        'mode'        => 'paid',
    ];
}

/**
 * Lấy danh sách khách sạn thuộc quyền quản lý của người dùng hiện tại.
 */
function getManageableHotelsForServices(PDO $db, int $userId, string $role): array
{
    if ($userId <= 0) {
        return [];
    }
    if (in_array($role, ['admin', 'super_admin'], true)) {
        $stmt = $db->query("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Ma_Doi_Tac, k.Trang_Thai,
                   COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                   d.Ten_Doi_Tac, d.Phuong_Thuc_Xac_Nhan, d.Trang_Thai_Xac_Minh AS DT_Xac_Minh
            FROM   KHACHSAN k
            LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
            ORDER  BY (COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai = 'active') DESC, k.Ma_Khach_San ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($role === 'hotel_admin') {
        $stmt = $db->prepare("
            SELECT DISTINCT k.Ma_Khach_San, k.Ten_Khach_San, k.Ma_Doi_Tac, k.Trang_Thai,
                   COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                   d.Ten_Doi_Tac, d.Phuong_Thuc_Xac_Nhan, d.Trang_Thai_Xac_Minh AS DT_Xac_Minh
            FROM   KHACHSAN k
            LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
            WHERE  (d.Ma_Nguoi_Dung = :uid1 AND d.Trang_Thai = 'active')
                OR EXISTS (
                    SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN pak
                    WHERE  pak.Ma_Khach_San = k.Ma_Khach_San
                      AND  pak.Ma_Nguoi_Dung = :uid2
                )
            ORDER  BY k.Ma_Khach_San ASC
        ");
        $stmt->execute([':uid1' => $userId, ':uid2' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    return [];
}

/**
 * Kiểm tra quyền quản lý dịch vụ đối với một khách sạn cụ thể.
 */
function userCanManageHotelServices(PDO $db, int $userId, string $role, int $hotelId): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin'], true)) {
        return [
            'allowed'     => false,
            'http_status' => 403,
            'reason'      => 'forbidden_role',
            'message'     => 'Tài khoản không có quyền quản lý dịch vụ khách sạn.',
            'hotel'       => null,
        ];
    }

    if ($hotelId <= 0) {
        return [
            'allowed'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_hotel_id',
            'message'     => 'Mã khách sạn không hợp lệ.',
            'hotel'       => null,
        ];
    }

    $stmt = $db->prepare("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Ma_Doi_Tac, k.Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               d.Ma_Nguoi_Dung AS Owner_User_Id, d.Trang_Thai AS DT_Trang_Thai,
               d.Phuong_Thuc_Xac_Nhan AS DT_Phuong_Thuc_Xac_Nhan,
               d.Trang_Thai_Xac_Minh AS DT_Xac_Minh
        FROM   KHACHSAN k
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE  k.Ma_Khach_San = :hid
        LIMIT  1
    ");
    $stmt->execute([':hid' => $hotelId]);
    $hotel = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$hotel) {
        return [
            'allowed'     => false,
            'http_status' => 404,
            'reason'      => 'hotel_not_found',
            'message'     => 'Không tìm thấy khách sạn cần cấu hình dịch vụ.',
            'hotel'       => null,
        ];
    }

    if ($role === 'hotel_admin') {
        $ownerId = (int)($hotel['Owner_User_Id'] ?? 0);
        $isOwnerActive = ($ownerId === $userId && ($hotel['DT_Trang_Thai'] ?? '') === 'active');
        $isAssigned = false;
        if (!$isOwnerActive) {
            $stAs = $db->prepare('SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Khach_San = :hid AND Ma_Nguoi_Dung = :uid LIMIT 1');
            $stAs->execute([':hid' => $hotelId, ':uid' => $userId]);
            $isAssigned = (bool)$stAs->fetchColumn();
        }
        if (!$isOwnerActive && !$isAssigned) {
            return [
                'allowed'     => false,
                'http_status' => 403,
                'reason'      => 'not_hotel_owner',
                'message'     => 'Bạn không có quyền cấu hình dịch vụ cho khách sạn không thuộc quyền quản lý.',
                'hotel'       => null,
            ];
        }
    }

    return [
        'allowed'     => true,
        'http_status' => 200,
        'reason'      => 'ok',
        'message'     => 'Hợp lệ.',
        'hotel'       => $hotel,
    ];
}

/**
 * Lấy danh sách loại phòng thuộc một khách sạn.
 */
function getHotelRoomTypesForServices(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0) {
        return [];
    }
    $stmt = $db->prepare("
        SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, So_Luong_Phong, Trang_Thai
        FROM   LOAI_PHONG
        WHERE  Ma_Khach_San = :hid
        ORDER  BY Ma_Loai_Phong ASC
    ");
    $stmt->execute([':hid' => $hotelId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Lấy danh sách tiện nghi để Admin có thể liên kết (nếu có).
 */
function getAmenitiesForServiceLink(PDO $db): array
{
    return $db->query("
        SELECT Ma_Tien_Nghi, Ten_Tien_Nghi, Loai_Tien_Nghi
        FROM   TIENNGHI
        WHERE  Trang_Thai = 'active'
        ORDER  BY Ten_Tien_Nghi ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Lấy danh mục dịch vụ dùng chung (DICHVU).
 */
function getServiceCatalogList(PDO $db, bool $onlyActive = false): array
{
    $where = $onlyActive ? "WHERE dv.Trang_Thai = 'active'" : '';
    $sql = "
        SELECT dv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Mo_Ta, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh,
               dv.Ma_Tien_Nghi_Lien_Ket, dv.Trang_Thai, dv.Ngay_Tao,
               dv.Trang_Thai_Xac_Minh, dv.Nguon_Xac_Minh_URL, dv.Ngay_Xac_Minh,
               tn.Ten_Tien_Nghi,
               (SELECT COUNT(*) FROM DATPHONG_DICHVU dpdv WHERE dpdv.Ma_Dich_Vu = dv.Ma_Dich_Vu) AS So_Don_Da_Phat_Sinh
        FROM   DICHVU dv
        LEFT JOIN TIENNGHI tn ON tn.Ma_Tien_Nghi = dv.Ma_Tien_Nghi_Lien_Ket
        $where
        ORDER  BY dv.Ma_Dich_Vu ASC
    ";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['_provenance'] = classifyServiceProvenance(
            (string)($r['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'),
            $r['Nguon_Xac_Minh_URL'] ?? null
        );
    }
    unset($r);
    return $rows;
}

/**
 * Admin: Thêm mới hoặc cập nhật dịch vụ trong danh mục dùng chung (DICHVU).
 * Đối tác (hotel_admin) bị từ chối với HTTP 403.
 */
function saveSharedCatalogService(PDO $db, int $userId, string $role, array $input): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'reason'      => 'admin_only',
            'message'     => 'Chỉ Quản trị viên (Admin) mới được phép quản lý danh mục dịch vụ dùng chung.',
        ];
    }

    $serviceId   = (int)($input['ma_dich_vu'] ?? 0);
    $tenDichVu   = trim((string)($input['ten_dich_vu'] ?? ''));
    $moTa        = trim((string)($input['mo_ta'] ?? ''));
    $loaiDichVu  = trim((string)($input['loai_dich_vu'] ?? 'khac'));
    $donViTinh   = trim((string)($input['don_vi_tinh'] ?? ''));
    $trangThai   = trim((string)($input['trang_thai'] ?? 'active'));
    $rawTienNghi = trim((string)($input['ma_tien_nghi_lien_ket'] ?? ''));
    $maTienNghi  = ($rawTienNghi !== '' && (int)$rawTienNghi > 0) ? (int)$rawTienNghi : null;

    if ($tenDichVu === '' || mb_strlen($tenDichVu, 'UTF-8') > 150) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_service_name',
            'message'     => 'Tên dịch vụ không được để trống và tối đa 150 ký tự.',
        ];
    }

    if ($donViTinh === '' || mb_strlen($donViTinh, 'UTF-8') > 50) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_unit',
            'message'     => 'Đơn vị tính không được để trống và tối đa 50 ký tự.',
        ];
    }

    if (!in_array($loaiDichVu, VALID_SERVICE_TYPES, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_service_type',
            'message'     => 'Nhóm loại dịch vụ không hợp lệ.',
        ];
    }

    if (!in_array($trangThai, VALID_SERVICE_STATUS, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_status',
            'message'     => 'Trạng thái dịch vụ không hợp lệ.',
        ];
    }

    if ($maTienNghi !== null) {
        $chkTn = $db->prepare('SELECT Ma_Tien_Nghi FROM TIENNGHI WHERE Ma_Tien_Nghi = :id LIMIT 1');
        $chkTn->execute([':id' => $maTienNghi]);
        if (!$chkTn->fetchColumn()) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_amenity_link',
                'message'     => 'Tiện nghi liên kết không tồn tại.',
            ];
        }
    }

    $verifyMode = trim((string)($input['verification_mode'] ?? ''));
    $rawVerifyUrl = trim((string)($input['nguon_xac_minh_url'] ?? ''));
    $resolvedVerifyStatus = null;
    $resolvedVerifyUrl    = null;
    $resolvedVerifyDate   = null;

    if ($verifyMode !== '') {
        if (!in_array($verifyMode, ['unverified', 'internal', 'commercial'], true)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_verification_mode',
                'message'     => 'Chế độ xác minh dịch vụ không hợp lệ.',
            ];
        }
        if ($verifyMode !== 'unverified' && isLegacyDemoOrCorruptedServiceName($tenDichVu, $donViTinh)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'cannot_verify_demo_or_corrupted',
                'message'     => 'Không được xác minh dịch vụ mẫu (Demo/Test) hoặc chứa ký tự lỗi "?". Hãy tạo mục chuẩn mới.',
            ];
        }
        if ($verifyMode === 'internal') {
            $resolvedVerifyStatus = 'da_xac_minh';
            $resolvedVerifyUrl    = INTERNAL_SERVICE_PROVENANCE_URL;
            $resolvedVerifyDate   = date('Y-m-d');
        } elseif ($verifyMode === 'commercial') {
            if ($rawVerifyUrl === '' || !preg_match('#^https?://#i', $rawVerifyUrl) || mb_strlen($rawVerifyUrl, 'UTF-8') > 500) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'reason'      => 'invalid_commercial_proof_url',
                    'message'     => 'Xác minh dịch vụ đối tác thương mại bắt buộc có URL nguồn chính thức (http:// hoặc https://).',
                ];
            }
            $resolvedVerifyStatus = 'da_xac_minh';
            $resolvedVerifyUrl    = $rawVerifyUrl;
            $resolvedVerifyDate   = date('Y-m-d');
        } else {
            $resolvedVerifyStatus = 'chua_xac_minh';
            $resolvedVerifyUrl    = null;
            $resolvedVerifyDate   = null;
        }
    }

    if ($serviceId > 0) {
        $chk = $db->prepare('SELECT Ma_Dich_Vu, Ten_Dich_Vu, Trang_Thai_Xac_Minh FROM DICHVU WHERE Ma_Dich_Vu = :id LIMIT 1');
        $chk->execute([':id' => $serviceId]);
        $existingDv = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$existingDv) {
            return [
                'success'     => false,
                'http_status' => 404,
                'reason'      => 'service_not_found',
                'message'     => 'Không tìm thấy dịch vụ trong danh mục dùng chung.',
            ];
        }

        // Chặn đổi tên dịch vụ (Demo) hòng lách quy trình xác minh
        if (isLegacyDemoOrCorruptedServiceName((string)$existingDv['Ten_Dich_Vu']) && $resolvedVerifyStatus === 'da_xac_minh') {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'cannot_verify_legacy_demo_row',
                'message'     => 'Không được đổi tên hoặc xác minh bản ghi dịch vụ (Demo)/(Test) cũ. Hãy giữ nguyên dữ liệu mẫu và tạo mục mới chuẩn hóa.',
            ];
        }

        if ($resolvedVerifyStatus !== null) {
            $upd = $db->prepare("
                UPDATE DICHVU
                SET    Ten_Dich_Vu = :ten,
                       Mo_Ta = :mota,
                       Loai_Dich_Vu = :loai,
                       Don_Vi_Tinh = :dvt,
                       Ma_Tien_Nghi_Lien_Ket = :tn,
                       Trang_Thai = :tt,
                       Trang_Thai_Xac_Minh = :xm,
                       Nguon_Xac_Minh_URL = :xurl,
                       Ngay_Xac_Minh = :xdt
                WHERE  Ma_Dich_Vu = :id
            ");
            $upd->execute([
                ':ten'  => $tenDichVu,
                ':mota' => $moTa !== '' ? $moTa : null,
                ':loai' => $loaiDichVu,
                ':dvt'  => $donViTinh,
                ':tn'   => $maTienNghi,
                ':tt'   => $trangThai,
                ':xm'   => $resolvedVerifyStatus,
                ':xurl' => $resolvedVerifyUrl,
                ':xdt'  => $resolvedVerifyDate,
                ':id'   => $serviceId,
            ]);
        } else {
            $upd = $db->prepare("
                UPDATE DICHVU
                SET    Ten_Dich_Vu = :ten,
                       Mo_Ta = :mota,
                       Loai_Dich_Vu = :loai,
                       Don_Vi_Tinh = :dvt,
                       Ma_Tien_Nghi_Lien_Ket = :tn,
                       Trang_Thai = :tt
                WHERE  Ma_Dich_Vu = :id
            ");
            $upd->execute([
                ':ten'  => $tenDichVu,
                ':mota' => $moTa !== '' ? $moTa : null,
                ':loai' => $loaiDichVu,
                ':dvt'  => $donViTinh,
                ':tn'   => $maTienNghi,
                ':tt'   => $trangThai,
                ':id'   => $serviceId,
            ]);
        }

        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }

        return [
            'success'     => true,
            'http_status' => 200,
            'ma_dich_vu'  => $serviceId,
            'message'     => 'Đã cập nhật dịch vụ "' . $tenDichVu . '" trong danh mục dùng chung.',
        ];
    }

    $ins = $db->prepare("
        INSERT INTO DICHVU (
            Ten_Dich_Vu, Mo_Ta, Loai_Dich_Vu, Don_Vi_Tinh, Ma_Tien_Nghi_Lien_Ket, Trang_Thai,
            Trang_Thai_Xac_Minh, Nguon_Xac_Minh_URL, Ngay_Xac_Minh
        ) VALUES (:ten, :mota, :loai, :dvt, :tn, :tt, :xm, :xurl, :xdt)
    ");
    $ins->execute([
        ':ten'  => $tenDichVu,
        ':mota' => $moTa !== '' ? $moTa : null,
        ':loai' => $loaiDichVu,
        ':dvt'  => $donViTinh,
        ':tn'   => $maTienNghi,
        ':tt'   => $trangThai,
        ':xm'   => $resolvedVerifyStatus ?? 'chua_xac_minh',
        ':xurl' => $resolvedVerifyUrl,
        ':xdt'  => $resolvedVerifyDate,
    ]);
    $newId = (int)$db->lastInsertId();

    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'ma_dich_vu'  => $newId,
        'message'     => 'Đã thêm dịch vụ "' . $tenDichVu . '" vào danh mục dùng chung.',
    ];
}

/**
 * Admin: Xác nhận nguồn gốc (nội bộ đồ án / đối tác thương mại) hoặc gỡ xác minh mục DICHVU.
 */
function verifySharedCatalogService(PDO $db, int $userId, string $role, array $input): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'reason'      => 'admin_only',
            'message'     => 'Chỉ Quản trị viên Tổng mới được xác minh danh mục dịch vụ.',
        ];
    }

    $serviceId = (int)($input['ma_dich_vu'] ?? 0);
    $mode      = trim((string)($input['verification_mode'] ?? ''));
    $proofUrl  = trim((string)($input['nguon_xac_minh_url'] ?? ''));

    if ($serviceId <= 0 || !in_array($mode, ['internal', 'commercial', 'revoke'], true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_input',
            'message'     => 'Tham số xác minh dịch vụ danh mục không hợp lệ.',
        ];
    }

    $st = $db->prepare('SELECT Ma_Dich_Vu, Ten_Dich_Vu, Don_Vi_Tinh, Trang_Thai FROM DICHVU WHERE Ma_Dich_Vu = :id LIMIT 1');
    $st->execute([':id' => $serviceId]);
    $dv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dv) {
        return [
            'success'     => false,
            'http_status' => 404,
            'reason'      => 'service_not_found',
            'message'     => 'Không tìm thấy dịch vụ trong danh mục dùng chung.',
        ];
    }

    if ($mode !== 'revoke' && isLegacyDemoOrCorruptedServiceName((string)$dv['Ten_Dich_Vu'], (string)$dv['Don_Vi_Tinh'])) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'cannot_verify_demo_or_corrupted',
            'message'     => 'Không được xác minh mục dịch vụ (Demo)/(Test) hoặc mục mất dấu "?".',
        ];
    }

    if ($mode === 'internal') {
        $stUpd = $db->prepare("UPDATE DICHVU SET Trang_Thai_Xac_Minh = 'da_xac_minh', Nguon_Xac_Minh_URL = :u, Ngay_Xac_Minh = CURDATE() WHERE Ma_Dich_Vu = :id");
        $stUpd->execute([':u' => INTERNAL_SERVICE_PROVENANCE_URL, ':id' => $serviceId]);
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã xác nhận dịch vụ #' . $serviceId . ' ("' . $dv['Ten_Dich_Vu'] . '") là Dịch vụ nội bộ đồ án.',
        ];
    }

    if ($mode === 'commercial') {
        if ($proofUrl === '' || !preg_match('#^https?://#i', $proofUrl) || mb_strlen($proofUrl, 'UTF-8') > 500) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_commercial_proof_url',
                'message'     => 'Xác minh dịch vụ đối tác thương mại bắt buộc có URL chính thức hợp lệ (http/https).',
            ];
        }
        $stUpd = $db->prepare("UPDATE DICHVU SET Trang_Thai_Xac_Minh = 'da_xac_minh', Nguon_Xac_Minh_URL = :u, Ngay_Xac_Minh = CURDATE() WHERE Ma_Dich_Vu = :id");
        $stUpd->execute([':u' => $proofUrl, ':id' => $serviceId]);
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã xác minh thương mại dịch vụ #' . $serviceId . ' theo nguồn đối tác.',
        ];
    }

    $stUpd = $db->prepare("UPDATE DICHVU SET Trang_Thai_Xac_Minh = 'chua_xac_minh', Nguon_Xac_Minh_URL = NULL, Ngay_Xac_Minh = NULL WHERE Ma_Dich_Vu = :id");
    $stUpd->execute([':id' => $serviceId]);
    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }
    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã gỡ trạng thái xác minh của dịch vụ #' . $serviceId . '.',
    ];
}

/**
 * Admin: Bật / tắt trạng thái dịch vụ dùng chung (DICHVU).
 */
function toggleSharedCatalogServiceStatus(PDO $db, int $userId, string $role, int $serviceId, string $targetStatus): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'reason'      => 'admin_only',
            'message'     => 'Chỉ Quản trị viên (Admin) mới được phép bật/tắt dịch vụ dùng chung.',
        ];
    }
    if ($serviceId <= 0 || !in_array($targetStatus, VALID_SERVICE_STATUS, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_input',
            'message'     => 'Tham số bật/tắt dịch vụ danh mục không hợp lệ.',
        ];
    }

    $stmt = $db->prepare('UPDATE DICHVU SET Trang_Thai = :tt WHERE Ma_Dich_Vu = :id');
    $stmt->execute([':tt' => $targetStatus, ':id' => $serviceId]);
    if ($stmt->rowCount() === 0) {
        $chk = $db->prepare('SELECT Ma_Dich_Vu FROM DICHVU WHERE Ma_Dich_Vu = :id LIMIT 1');
        $chk->execute([':id' => $serviceId]);
        if (!$chk->fetchColumn()) {
            return [
                'success'     => false,
                'http_status' => 404,
                'reason'      => 'service_not_found',
                'message'     => 'Không tìm thấy dịch vụ dùng chung.',
            ];
        }
    }

    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã chuyển trạng thái dịch vụ dùng chung #' . $serviceId . ' sang "' . $targetStatus . '".',
    ];
}

/**
 * Lấy danh sách dịch vụ đã cấu hình cho một khách sạn (KHACHSAN_DICHVU).
 */
function getHotelConfiguredServices(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0) {
        return [];
    }
    $stmt = $db->prepare("
        SELECT ksdv.Ma_KS_Dich_Vu, ksdv.Ma_Khach_San, ksdv.Ma_Dich_Vu,
               ksdv.Gia_Dich_Vu, ksdv.Mien_Phi, ksdv.Bao_Gom_Trong_Gia_Phong,
               ksdv.Ap_Dung_Tu_So_Nguoi, ksdv.Trang_Thai,
               ksdv.Trang_Thai_Xac_Minh, ksdv.Nguon_Xac_Minh_URL, ksdv.Ngay_Xac_Minh,
               dv.Ten_Dich_Vu, dv.Mo_Ta, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh,
               dv.Trang_Thai AS Danh_Muc_Trang_Thai,
               dv.Trang_Thai_Xac_Minh AS DV_Trang_Thai_Xac_Minh,
               dv.Nguon_Xac_Minh_URL AS DV_Nguon_Xac_Minh_URL,
               dt.Phuong_Thuc_Xac_Nhan AS DT_Phuong_Thuc_Xac_Nhan,
               (
                   SELECT COUNT(*)
                   FROM   DATPHONG_DICHVU dpdv
                   JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
                   WHERE  dp.Ma_Khach_San = ksdv.Ma_Khach_San
                     AND  dpdv.Ma_Dich_Vu  = ksdv.Ma_Dich_Vu
               ) AS So_Don_Da_Phat_Sinh
        FROM   KHACHSAN_DICHVU ksdv
        JOIN   DICHVU dv    ON dv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
        JOIN   KHACHSAN k   ON k.Ma_Khach_San = ksdv.Ma_Khach_San
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        WHERE  ksdv.Ma_Khach_San = :hid
        ORDER  BY (ksdv.Trang_Thai = 'active' AND ksdv.Trang_Thai_Xac_Minh = 'da_xac_minh') DESC,
                  (ksdv.Trang_Thai = 'active') DESC,
                  ksdv.Ma_Dich_Vu ASC
    ");
    $stmt->execute([':hid' => $hotelId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['_provenance'] = classifyServiceProvenance(
            (string)($r['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'),
            $r['Nguon_Xac_Minh_URL'] ?? null
        );
    }
    unset($r);
    return $rows;
}

/**
 * Admin hoặc Đối tác sở hữu khách sạn: Thêm/cập nhật cấu hình dịch vụ ở cấp khách sạn (KHACHSAN_DICHVU).
 */
function saveHotelServiceConfig(PDO $db, int $userId, string $role, array $input): array
{
    $hotelId   = (int)($input['ma_khach_san'] ?? 0);
    $serviceId = (int)($input['ma_dich_vu'] ?? 0);
    $trangThai = trim((string)($input['trang_thai'] ?? 'active'));
    $rawGuests = $input['ap_dung_tu_so_nguoi'] ?? '1';

    $perm = userCanManageHotelServices($db, $userId, $role, $hotelId);
    if (!$perm['allowed']) {
        return [
            'success'     => false,
            'http_status' => $perm['http_status'],
            'reason'      => $perm['reason'],
            'message'     => $perm['message'],
        ];
    }

    if ($serviceId <= 0) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_service_id',
            'message'     => 'Vui lòng chọn dịch vụ hợp lệ từ danh mục.',
        ];
    }

    $chkDv = $db->prepare('SELECT Ma_Dich_Vu, Ten_Dich_Vu, Don_Vi_Tinh, Trang_Thai, Trang_Thai_Xac_Minh FROM DICHVU WHERE Ma_Dich_Vu = :id LIMIT 1');
    $chkDv->execute([':id' => $serviceId]);
    $dvRow = $chkDv->fetch(PDO::FETCH_ASSOC);
    if (!$dvRow) {
        return [
            'success'     => false,
            'http_status' => 404,
            'reason'      => 'catalog_service_not_found',
            'message'     => 'Dịch vụ không tồn tại trong danh mục dùng chung.',
        ];
    }

    if (!in_array($trangThai, VALID_SERVICE_STATUS, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_status',
            'message'     => 'Trạng thái dịch vụ không hợp lệ.',
        ];
    }

    if (!preg_match('/^\d+$/', trim((string)$rawGuests)) || (int)$rawGuests < 1 || (int)$rawGuests > 50) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_min_guests',
            'message'     => 'Điều kiện số khách tối thiểu phải là số nguyên từ 1 đến 50.',
        ];
    }
    $minGuests = (int)$rawGuests;

    $pricing = parseAndValidateServicePricing($input);
    if (!$pricing['ok']) {
        return [
            'success'     => false,
            'http_status' => $pricing['http_status'],
            'reason'      => $pricing['reason'],
            'message'     => $pricing['message'],
        ];
    }

    $chkExist = $db->prepare('SELECT Ma_KS_Dich_Vu, Trang_Thai_Xac_Minh, Nguon_Xac_Minh_URL FROM KHACHSAN_DICHVU WHERE Ma_Khach_San = :hid AND Ma_Dich_Vu = :sid LIMIT 1');
    $chkExist->execute([':hid' => $hotelId, ':sid' => $serviceId]);
    $existRow = $chkExist->fetch(PDO::FETCH_ASSOC);
    $existId  = $existRow ? (int)$existRow['Ma_KS_Dich_Vu'] : 0;

    if (!$existId && ($dvRow['Trang_Thai'] ?? '') !== 'active') {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'catalog_service_inactive',
            'message'     => 'Dịch vụ trong danh mục dùng chung đang tạm ngừng, không thể thêm mới vào khách sạn.',
        ];
    }

    // Luồng phân quyền xác minh:
    // - hotel_admin: chỉ gửi cấu hình -> trạng thái chuyển 'cho_xac_nhan' (chờ Admin Tổng duyệt, KHÔNG tự xác minh thương mại).
    // - admin / super_admin: giữ trạng thái xác minh hiện tại hoặc cập nhật nếu có tham số verification_mode hợp lệ.
    $isAdminActor = in_array($role, ['admin', 'super_admin'], true);
    $hotelMeta    = $perm['hotel'] ?? [];
    $isInternalUnit = (($hotelMeta['DT_Phuong_Thuc_Xac_Nhan'] ?? '') === 'manual_admin');

    $targetXm  = $existRow ? (string)($existRow['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh') : ($isAdminActor ? 'chua_xac_minh' : 'cho_xac_nhan');
    $targetUrl = $existRow ? ($existRow['Nguon_Xac_Minh_URL'] ?? null) : null;
    $setXmDate = false;

    if (!$isAdminActor) {
        // Đối tác gửi mới hoặc thay đổi giá/chế độ: yêu cầu Admin Tổng xác nhận lại trước khi mở bán công khai
        $targetXm  = 'cho_xac_nhan';
        $targetUrl = null;
    } else {
        $reqVerMode = trim((string)($input['verification_mode'] ?? ''));
        $reqVerUrl  = trim((string)($input['nguon_xac_minh_url'] ?? ''));
        if ($reqVerMode !== '') {
            if ($reqVerMode === 'internal') {
                if (!$isInternalUnit) {
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'not_internal_operational_hotel',
                        'message'     => 'Chế độ "Dịch vụ nội bộ đồ án" chỉ áp dụng cho cơ sở vận hành nội bộ do Admin quản lý, không dùng cho đối tác thương mại ngoài.',
                    ];
                }
                if (isLegacyDemoOrCorruptedServiceName((string)$dvRow['Ten_Dich_Vu'], (string)$dvRow['Don_Vi_Tinh']) || ($dvRow['Trang_Thai_Xac_Minh'] ?? '') !== 'da_xac_minh') {
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'catalog_service_not_verified',
                        'message'     => 'Dịch vụ trong danh mục dùng chung phải sạch UTF-8, không phải dữ liệu mẫu và đã được xác minh trước khi kích hoạt tại khách sạn.',
                    ];
                }
                $targetXm  = 'da_xac_minh';
                $targetUrl = INTERNAL_SERVICE_PROVENANCE_URL;
                $setXmDate = true;
            } elseif ($reqVerMode === 'commercial') {
                if (isLegacyDemoOrCorruptedServiceName((string)$dvRow['Ten_Dich_Vu'], (string)$dvRow['Don_Vi_Tinh']) || ($dvRow['Trang_Thai_Xac_Minh'] ?? '') !== 'da_xac_minh') {
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'catalog_service_not_verified',
                        'message'     => 'Dịch vụ danh mục dùng chung chưa được xác minh hợp lệ.',
                    ];
                }
                if ($reqVerUrl === '' || !preg_match('#^https?://#i', $reqVerUrl) || mb_strlen($reqVerUrl, 'UTF-8') > 500) {
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'reason'      => 'invalid_commercial_proof_url',
                        'message'     => 'Xác minh đối tác thương mại yêu cầu đường dẫn nguồn chính thức (http:// hoặc https://).',
                    ];
                }
                $targetXm  = 'da_xac_minh';
                $targetUrl = $reqVerUrl;
                $setXmDate = true;
            } elseif ($reqVerMode === 'pending') {
                $targetXm  = 'cho_xac_nhan';
                $targetUrl = null;
            } elseif ($reqVerMode === 'unverified') {
                $targetXm  = 'chua_xac_minh';
                $targetUrl = null;
            }
        }
    }

    if ($existId) {
        $upd = $db->prepare("
            UPDATE KHACHSAN_DICHVU
            SET    Gia_Dich_Vu = :gia,
                   Mien_Phi = :mp,
                   Bao_Gom_Trong_Gia_Phong = :bg,
                   Ap_Dung_Tu_So_Nguoi = :guests,
                   Trang_Thai = :tt,
                   Trang_Thai_Xac_Minh = :xm,
                   Nguon_Xac_Minh_URL = :xurl"
            . ($setXmDate ? ", Ngay_Xac_Minh = CURDATE()" : ($targetXm !== 'da_xac_minh' ? ", Ngay_Xac_Minh = NULL" : ""))
            . "
            WHERE  Ma_KS_Dich_Vu = :id
        ");
        $upd->execute([
            ':gia'    => $pricing['gia'],
            ':mp'     => $pricing['mien_phi'],
            ':bg'     => $pricing['bao_gom'],
            ':guests' => $minGuests,
            ':tt'     => $trangThai,
            ':xm'     => $targetXm,
            ':xurl'   => $targetUrl,
            ':id'     => $existId,
        ]);
        $extraNote = !$isAdminActor ? ' Trạng thái đã chuyển sang "Chờ Admin xác nhận" để đảm bảo tính minh bạch.' : '';
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã cập nhật cấu hình dịch vụ "' . $dvRow['Ten_Dich_Vu'] . '" cho khách sạn #' . $hotelId . '.' . $extraNote,
        ];
    }

    $ins = $db->prepare("
        INSERT INTO KHACHSAN_DICHVU (
            Ma_Khach_San, Ma_Dich_Vu, Gia_Dich_Vu, Mien_Phi, Bao_Gom_Trong_Gia_Phong, Ap_Dung_Tu_So_Nguoi, Trang_Thai,
            Trang_Thai_Xac_Minh, Nguon_Xac_Minh_URL, Ngay_Xac_Minh
        ) VALUES (:hid, :sid, :gia, :mp, :bg, :guests, :tt, :xm, :xurl, " . ($setXmDate ? 'CURDATE()' : 'NULL') . ")
    ");
    $ins->execute([
        ':hid'    => $hotelId,
        ':sid'    => $serviceId,
        ':gia'    => $pricing['gia'],
        ':mp'     => $pricing['mien_phi'],
        ':bg'     => $pricing['bao_gom'],
        ':guests' => $minGuests,
        ':tt'     => $trangThai,
        ':xm'     => $targetXm,
        ':xurl'   => $targetUrl,
    ]);

    $extraNote = !$isAdminActor ? ' Cấu hình đang ở trạng thái "Chờ Admin xác nhận" trước khi hiển thị công khai.' : '';
    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }
    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã thêm cấu hình dịch vụ "' . $dvRow['Ten_Dich_Vu'] . '" cho khách sạn #' . $hotelId . '.' . $extraNote,
    ];
}

/**
 * Admin Tổng: Xác nhận dịch vụ cấp khách sạn (phân biệt rạch ròi Nội bộ đồ án vs Đối tác thương mại) hoặc gỡ xác minh.
 * Đối tác (hotel_admin) & Operator bị từ chối tuyệt đối với HTTP 403.
 */
function verifyHotelServiceConfig(PDO $db, int $userId, string $role, array $input): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'reason'      => 'admin_only',
            'message'     => 'Chỉ Quản trị viên Tổng (Admin) mới được xác nhận hiệu lực hiển thị dịch vụ cho khách sạn.',
        ];
    }

    $hotelId   = (int)($input['ma_khach_san'] ?? 0);
    $serviceId = (int)($input['ma_dich_vu'] ?? 0);
    $mode      = trim((string)($input['verification_mode'] ?? ''));
    $proofUrl  = trim((string)($input['nguon_xac_minh_url'] ?? ''));

    if ($hotelId <= 0 || $serviceId <= 0 || !in_array($mode, ['internal', 'commercial', 'pending', 'revoke'], true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_input',
            'message'     => 'Tham số xác nhận dịch vụ khách sạn không hợp lệ.',
        ];
    }

    $st = $db->prepare("
        SELECT ksdv.Ma_KS_Dich_Vu, ksdv.Trang_Thai AS KS_DV_Status,
               dv.Ten_Dich_Vu, dv.Don_Vi_Tinh, dv.Trang_Thai AS DV_Status, dv.Trang_Thai_Xac_Minh AS DV_Xac_Minh,
               k.Ten_Khach_San, dt.Phuong_Thuc_Xac_Nhan AS DT_Phuong_Thuc
        FROM   KHACHSAN_DICHVU ksdv
        JOIN   DICHVU dv    ON dv.Ma_Dich_Vu  = ksdv.Ma_Dich_Vu
        JOIN   KHACHSAN k   ON k.Ma_Khach_San = ksdv.Ma_Khach_San
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac  = k.Ma_Doi_Tac
        WHERE  ksdv.Ma_Khach_San = :hid AND ksdv.Ma_Dich_Vu = :sid
        LIMIT  1
    ");
    $st->execute([':hid' => $hotelId, ':sid' => $serviceId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'success'     => false,
            'http_status' => 404,
            'reason'      => 'hotel_service_not_found',
            'message'     => 'Không tìm thấy cấu hình dịch vụ này tại khách sạn.',
        ];
    }

    if (in_array($mode, ['internal', 'commercial'], true)) {
        if (isLegacyDemoOrCorruptedServiceName((string)$row['Ten_Dich_Vu'], (string)$row['Don_Vi_Tinh'])) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'cannot_verify_demo_or_corrupted',
                'message'     => 'Không được xác minh dịch vụ mẫu (Demo)/(Test) hoặc dữ liệu lỗi ký tự "?".',
            ];
        }
        if (($row['DV_Status'] ?? '') !== 'active' || ($row['DV_Xac_Minh'] ?? '') !== 'da_xac_minh') {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'catalog_service_not_verified',
                'message'     => 'Cần xác minh dịch vụ #' . $serviceId . ' ở danh mục dùng chung trước khi xác nhận tại khách sạn.',
            ];
        }
    }

    if ($mode === 'internal') {
        if (($row['DT_Phuong_Thuc'] ?? '') !== 'manual_admin') {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'not_internal_operational_hotel',
                'message'     => 'Khách sạn #' . $hotelId . ' không phải đơn vị vận hành nội bộ do Admin quản lý; không thể gán nhãn Dịch vụ nội bộ đồ án.',
            ];
        }
        $upd = $db->prepare("
            UPDATE KHACHSAN_DICHVU
            SET    Trang_Thai_Xac_Minh = 'da_xac_minh',
                   Nguon_Xac_Minh_URL  = :u,
                   Ngay_Xac_Minh       = CURDATE()
            WHERE  Ma_KS_Dich_Vu       = :id
        ");
        $upd->execute([':u' => INTERNAL_SERVICE_PROVENANCE_URL, ':id' => (int)$row['Ma_KS_Dich_Vu']]);
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã xác nhận dịch vụ "' . $row['Ten_Dich_Vu'] . '" tại KS #' . $hotelId . ' là Dịch vụ nội bộ đồ án (không gán nhãn hợp đồng thương mại ngoài).',
        ];
    }

    if ($mode === 'commercial') {
        if ($proofUrl === '' || !preg_match('#^https?://#i', $proofUrl) || mb_strlen($proofUrl, 'UTF-8') > 500) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_commercial_proof_url',
                'message'     => 'Xác minh đối tác thương mại bắt buộc cung cấp URL nguồn công bố hợp lệ (http:// hoặc https://).',
            ];
        }
        $upd = $db->prepare("
            UPDATE KHACHSAN_DICHVU
            SET    Trang_Thai_Xac_Minh = 'da_xac_minh',
                   Nguon_Xac_Minh_URL  = :u,
                   Ngay_Xac_Minh       = CURDATE()
            WHERE  Ma_KS_Dich_Vu       = :id
        ");
        $upd->execute([':u' => $proofUrl, ':id' => (int)$row['Ma_KS_Dich_Vu']]);
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('all');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã xác minh đối tác thương mại cho dịch vụ "' . $row['Ten_Dich_Vu'] . '" tại KS #' . $hotelId . '.',
        ];
    }

    $nextStatus = ($mode === 'pending') ? 'cho_xac_nhan' : 'chua_xac_minh';
    $upd = $db->prepare("
        UPDATE KHACHSAN_DICHVU
        SET    Trang_Thai_Xac_Minh = :st,
               Nguon_Xac_Minh_URL  = NULL,
               Ngay_Xac_Minh       = NULL
        WHERE  Ma_KS_Dich_Vu       = :id
    ");
    $upd->execute([':st' => $nextStatus, ':id' => (int)$row['Ma_KS_Dich_Vu']]);
    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }
    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã chuyển trạng thái xác minh dịch vụ "' . $row['Ten_Dich_Vu'] . '" tại KS #' . $hotelId . ' sang "' . ($nextStatus === 'cho_xac_nhan' ? 'Chờ xác nhận' : 'Chưa xác minh') . '".',
    ];
}

/**
 * Bật / tắt dịch vụ ở cấp khách sạn (KHACHSAN_DICHVU).
 */
function toggleHotelServiceStatus(PDO $db, int $userId, string $role, int $hotelId, int $serviceId, string $targetStatus): array
{
    $perm = userCanManageHotelServices($db, $userId, $role, $hotelId);
    if (!$perm['allowed']) {
        return [
            'success'     => false,
            'http_status' => $perm['http_status'],
            'reason'      => $perm['reason'],
            'message'     => $perm['message'],
        ];
    }
    if ($serviceId <= 0 || !in_array($targetStatus, VALID_SERVICE_STATUS, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_input',
            'message'     => 'Tham số bật/tắt dịch vụ khách sạn không hợp lệ.',
        ];
    }

    $chk = $db->prepare('SELECT Ma_KS_Dich_Vu FROM KHACHSAN_DICHVU WHERE Ma_Khach_San = :hid AND Ma_Dich_Vu = :sid LIMIT 1');
    $chk->execute([':hid' => $hotelId, ':sid' => $serviceId]);
    $ksDvId = $chk->fetchColumn();
    if (!$ksDvId) {
        return [
            'success'     => false,
            'http_status' => 404,
            'reason'      => 'hotel_service_not_found',
            'message'     => 'Không tìm thấy cấu hình dịch vụ này tại khách sạn.',
        ];
    }

    $upd = $db->prepare('UPDATE KHACHSAN_DICHVU SET Trang_Thai = :tt WHERE Ma_KS_Dich_Vu = :id');
    $upd->execute([':tt' => $targetStatus, ':id' => (int)$ksDvId]);
    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã chuyển trạng thái dịch vụ #' . $serviceId . ' tại khách sạn #' . $hotelId . ' sang "' . $targetStatus . '".',
    ];
}

/**
 * Xóa cấu hình dịch vụ ở cấp khách sạn — CHẶN TUYỆT ĐỐI nếu đã phát sinh trong DATPHONG_DICHVU.
 */
function deleteHotelServiceConfig(PDO $db, int $userId, string $role, int $hotelId, int $serviceId): array
{
    $perm = userCanManageHotelServices($db, $userId, $role, $hotelId);
    if (!$perm['allowed']) {
        return [
            'success'     => false,
            'http_status' => $perm['http_status'],
            'reason'      => $perm['reason'],
            'message'     => $perm['message'],
        ];
    }

    $chkBooking = $db->prepare("
        SELECT COUNT(*)
        FROM   DATPHONG_DICHVU dpdv
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
        WHERE  dp.Ma_Khach_San = :hid
          AND  dpdv.Ma_Dich_Vu = :sid
    ");
    $chkBooking->execute([':hid' => $hotelId, ':sid' => $serviceId]);
    $usedCount = (int)$chkBooking->fetchColumn();
    if ($usedCount > 0) {
        return [
            'success'     => false,
            'http_status' => 409,
            'reason'      => 'service_used_in_bookings',
            'message'     => 'Không được phép xóa dịch vụ đã phát sinh trong ' . $usedCount . ' đơn đặt phòng (DATPHONG_DICHVU). Vui lòng dùng chức năng Tắt (inactive).',
        ];
    }

    $del = $db->prepare('DELETE FROM KHACHSAN_DICHVU WHERE Ma_Khach_San = :hid AND Ma_Dich_Vu = :sid');
    $del->execute([':hid' => $hotelId, ':sid' => $serviceId]);
    if ($del->rowCount() === 0) {
        return [
            'success'     => false,
            'http_status' => 404,
            'reason'      => 'hotel_service_not_found',
            'message'     => 'Không tìm thấy cấu hình dịch vụ để xóa.',
        ];
    }

    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã gỡ cấu hình dịch vụ #' . $serviceId . ' khỏi khách sạn #' . $hotelId . ' (chưa phát sinh đơn đặt phòng).',
    ];
}

/**
 * Lấy danh sách cấu hình dịch vụ theo loại phòng của khách sạn (LOAI_PHONG_DICHVU).
 */
function getRoomTypeConfiguredServices(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0) {
        return [];
    }
    $stmt = $db->prepare("
        SELECT lpdv.Ma_LP_Dich_Vu, lpdv.Ma_Loai_Phong, lpdv.Ma_Dich_Vu,
               lpdv.Gia_Dich_Vu, lpdv.Mien_Phi, lpdv.Bao_Gom_Trong_Gia_Phong, lpdv.Trang_Thai,
               lp.Ten_Loai_Phong, lp.Ma_Khach_San,
               dv.Ten_Dich_Vu, dv.Don_Vi_Tinh
        FROM   LOAI_PHONG_DICHVU lpdv
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpdv.Ma_Loai_Phong
        JOIN   DICHVU dv     ON dv.Ma_Dich_Vu    = lpdv.Ma_Dich_Vu
        WHERE  lp.Ma_Khach_San = :hid
        ORDER  BY lpdv.Ma_Loai_Phong ASC, lpdv.Ma_Dich_Vu ASC
    ");
    $stmt->execute([':hid' => $hotelId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Thêm / cập nhật cấu hình dịch vụ theo loại phòng (LOAI_PHONG_DICHVU).
 */
function saveRoomTypeServiceConfig(PDO $db, int $userId, string $role, array $input): array
{
    $hotelId    = (int)($input['ma_khach_san'] ?? 0);
    $roomTypeId = (int)($input['ma_loai_phong'] ?? 0);
    $serviceId  = (int)($input['ma_dich_vu'] ?? 0);
    $trangThai  = trim((string)($input['trang_thai'] ?? 'active'));

    $perm = userCanManageHotelServices($db, $userId, $role, $hotelId);
    if (!$perm['allowed']) {
        return [
            'success'     => false,
            'http_status' => $perm['http_status'],
            'reason'      => $perm['reason'],
            'message'     => $perm['message'],
        ];
    }

    if ($roomTypeId <= 0 || $serviceId <= 0) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_room_or_service',
            'message'     => 'Vui lòng chọn loại phòng và dịch vụ hợp lệ.',
        ];
    }

    $chkLp = $db->prepare('SELECT Ma_Loai_Phong, Ten_Loai_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
    $chkLp->execute([':rid' => $roomTypeId, ':hid' => $hotelId]);
    $lpRow = $chkLp->fetch(PDO::FETCH_ASSOC);
    if (!$lpRow) {
        return [
            'success'     => false,
            'http_status' => 403,
            'reason'      => 'room_not_in_hotel',
            'message'     => 'Loại phòng không thuộc khách sạn đang chọn.',
        ];
    }

    $chkDv = $db->prepare('SELECT Ma_Dich_Vu, Ten_Dich_Vu FROM DICHVU WHERE Ma_Dich_Vu = :id LIMIT 1');
    $chkDv->execute([':id' => $serviceId]);
    $dvRow = $chkDv->fetch(PDO::FETCH_ASSOC);
    if (!$dvRow) {
        return [
            'success'     => false,
            'http_status' => 404,
            'reason'      => 'catalog_service_not_found',
            'message'     => 'Dịch vụ không tồn tại trong danh mục dùng chung.',
        ];
    }

    if (!in_array($trangThai, VALID_SERVICE_STATUS, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_status',
            'message'     => 'Trạng thái không hợp lệ.',
        ];
    }

    $pricing = parseAndValidateServicePricing($input);
    if (!$pricing['ok']) {
        return [
            'success'     => false,
            'http_status' => $pricing['http_status'],
            'reason'      => $pricing['reason'],
            'message'     => $pricing['message'],
        ];
    }

    // Ngăn bán trùng thu phí nếu khách sạn đang bật sẵn dịch vụ này là Miễn phí hoặc Bao gồm trong giá phòng
    if ($pricing['mode'] === 'paid' && $trangThai === 'active') {
        $chkKsDv = $db->prepare("
            SELECT Mien_Phi, Bao_Gom_Trong_Gia_Phong, Trang_Thai
            FROM   KHACHSAN_DICHVU
            WHERE  Ma_Khach_San = :hid AND Ma_Dich_Vu = :sid
            LIMIT  1
        ");
        $chkKsDv->execute([':hid' => $hotelId, ':sid' => $serviceId]);
        $ksDv = $chkKsDv->fetch(PDO::FETCH_ASSOC);
        if ($ksDv && ($ksDv['Trang_Thai'] ?? '') === 'active' && ((int)$ksDv['Mien_Phi'] === 1 || (int)$ksDv['Bao_Gom_Trong_Gia_Phong'] === 1)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'duplicate_paid_over_included',
                'message'     => 'Dịch vụ này đang được cấu hình Miễn phí hoặc Đã bao gồm trong giá phòng ở cấp khách sạn; không thể thu phí bán trùng ở loại phòng.',
            ];
        }
    }

    $chkExist = $db->prepare('SELECT Ma_LP_Dich_Vu FROM LOAI_PHONG_DICHVU WHERE Ma_Loai_Phong = :rid AND Ma_Dich_Vu = :sid LIMIT 1');
    $chkExist->execute([':rid' => $roomTypeId, ':sid' => $serviceId]);
    $existId = $chkExist->fetchColumn();

    if ($existId) {
        $upd = $db->prepare("
            UPDATE LOAI_PHONG_DICHVU
            SET    Gia_Dich_Vu = :gia,
                   Mien_Phi = :mp,
                   Bao_Gom_Trong_Gia_Phong = :bg,
                   Trang_Thai = :tt
            WHERE  Ma_LP_Dich_Vu = :id
        ");
        $upd->execute([
            ':gia' => $pricing['gia'],
            ':mp'  => $pricing['mien_phi'],
            ':bg'  => $pricing['bao_gom'],
            ':tt'  => $trangThai,
            ':id'  => (int)$existId,
        ]);
    } else {
        $ins = $db->prepare("
            INSERT INTO LOAI_PHONG_DICHVU (
                Ma_Loai_Phong, Ma_Dich_Vu, Gia_Dich_Vu, Mien_Phi, Bao_Gom_Trong_Gia_Phong, Trang_Thai
            ) VALUES (:rid, :sid, :gia, :mp, :bg, :tt)
        ");
        $ins->execute([
            ':rid' => $roomTypeId,
            ':sid' => $serviceId,
            ':gia' => $pricing['gia'],
            ':mp'  => $pricing['mien_phi'],
            ':bg'  => $pricing['bao_gom'],
            ':tt'  => $trangThai,
        ]);
    }

    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã lưu cấu hình dịch vụ "' . $dvRow['Ten_Dich_Vu'] . '" cho loại phòng "' . $lpRow['Ten_Loai_Phong'] . '".',
    ];
}

/**
 * Bật / tắt dịch vụ ở cấp loại phòng (LOAI_PHONG_DICHVU).
 */
function toggleRoomTypeServiceStatus(PDO $db, int $userId, string $role, int $hotelId, int $roomTypeId, int $serviceId, string $targetStatus): array
{
    $perm = userCanManageHotelServices($db, $userId, $role, $hotelId);
    if (!$perm['allowed']) {
        return [
            'success'     => false,
            'http_status' => $perm['http_status'],
            'reason'      => $perm['reason'],
            'message'     => $perm['message'],
        ];
    }

    if ($roomTypeId <= 0 || $serviceId <= 0 || !in_array($targetStatus, VALID_SERVICE_STATUS, true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_input',
            'message'     => 'Tham số bật/tắt dịch vụ loại phòng không hợp lệ.',
        ];
    }

    $stmt = $db->prepare("
        UPDATE LOAI_PHONG_DICHVU lpdv
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpdv.Ma_Loai_Phong
        SET    lpdv.Trang_Thai = :tt
        WHERE  lpdv.Ma_Loai_Phong = :rid
          AND  lp.Ma_Khach_San   = :hid
          AND  lpdv.Ma_Dich_Vu   = :sid
    ");
    $stmt->execute([
        ':tt'  => $targetStatus,
        ':rid' => $roomTypeId,
        ':hid' => $hotelId,
        ':sid' => $serviceId,
    ]);

    if ($stmt->rowCount() === 0) {
        $chk = $db->prepare("
            SELECT lpdv.Ma_LP_Dich_Vu
            FROM   LOAI_PHONG_DICHVU lpdv
            JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpdv.Ma_Loai_Phong
            WHERE  lpdv.Ma_Loai_Phong = :rid AND lp.Ma_Khach_San = :hid AND lpdv.Ma_Dich_Vu = :sid
            LIMIT  1
        ");
        $chk->execute([':rid' => $roomTypeId, ':hid' => $hotelId, ':sid' => $serviceId]);
        if (!$chk->fetchColumn()) {
            return [
                'success'     => false,
                'http_status' => 404,
                'reason'      => 'room_service_not_found',
                'message'     => 'Không tìm thấy cấu hình dịch vụ cho loại phòng này.',
            ];
        }
    }

    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã chuyển trạng thái dịch vụ #' . $serviceId . ' của loại phòng #' . $roomTypeId . ' sang "' . $targetStatus . '".',
    ];
}

/**
 * Điều phối xử lý POST cho trang admin/dich-vu/index.php.
 */
function handleServiceManagementAction(PDO $db, int $userId, string $role, array $post): array
{
    $action = trim((string)($post['action'] ?? ''));

    switch ($action) {
        case 'save_catalog':
            return saveSharedCatalogService($db, $userId, $role, $post);

        case 'verify_catalog_service':
            return verifySharedCatalogService($db, $userId, $role, $post);

        case 'toggle_catalog':
            return toggleSharedCatalogServiceStatus(
                $db,
                $userId,
                $role,
                (int)($post['ma_dich_vu'] ?? 0),
                trim((string)($post['target_status'] ?? ''))
            );

        case 'save_hotel_service':
            return saveHotelServiceConfig($db, $userId, $role, $post);

        case 'verify_hotel_service':
            return verifyHotelServiceConfig($db, $userId, $role, $post);

        case 'toggle_hotel_service':
            return toggleHotelServiceStatus(
                $db,
                $userId,
                $role,
                (int)($post['ma_khach_san'] ?? 0),
                (int)($post['ma_dich_vu'] ?? 0),
                trim((string)($post['target_status'] ?? ''))
            );

        case 'delete_hotel_service':
            return deleteHotelServiceConfig(
                $db,
                $userId,
                $role,
                (int)($post['ma_khach_san'] ?? 0),
                (int)($post['ma_dich_vu'] ?? 0)
            );

        case 'save_room_service':
            return saveRoomTypeServiceConfig($db, $userId, $role, $post);

        case 'toggle_room_service':
            return toggleRoomTypeServiceStatus(
                $db,
                $userId,
                $role,
                (int)($post['ma_khach_san'] ?? 0),
                (int)($post['ma_loai_phong'] ?? 0),
                (int)($post['ma_dich_vu'] ?? 0),
                trim((string)($post['target_status'] ?? ''))
            );

        default:
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_action',
                'message'     => 'Thao tác quản lý dịch vụ không hợp lệ.',
            ];
    }
}

/**
 * Lấy danh sách dịch vụ hợp lệ có thể chọn khi đặt phòng (selectable: paid/free),
 * dịch vụ đã bao gồm trong giá phòng (included: chỉ hiển thị thông tin, không bán trùng),
 * và dịch vụ không khả dụng cho ngày đã chọn (unavailable_for_dates: ví dụ #96 Trả phòng muộn khi hết phòng dự phòng ngày checkout).
 */
function getBookableServicesForRoom(
    PDO $db,
    int $hotelId,
    int $roomTypeId,
    int $totalGuests,
    ?string $checkoutDate = null,
    int $roomsRequested = 1,
    int $excludeBookingId = 0
): array {
    if ($hotelId <= 0 || $roomTypeId <= 0) {
        return ['selectable' => [], 'included' => [], 'unavailable_for_dates' => []];
    }

    $stHotel = $db->prepare('SELECT Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stHotel->execute([':hid' => $hotelId]);
    $hotelRow = $stHotel->fetch(PDO::FETCH_ASSOC);
    if (!$hotelRow) {
        return ['selectable' => [], 'included' => [], 'unavailable_for_dates' => []];
    }
    $isDemoHiddenHotel = ((int)($hotelRow['An_Danh_Muc_Chinh'] ?? 0) === 1);
    $hotelStatus       = (string)($hotelRow['Trang_Thai'] ?? '');
    if (!$isDemoHiddenHotel && !in_array($hotelStatus, ['active', 'reference'], true)) {
        return ['selectable' => [], 'included' => [], 'unavailable_for_dates' => []];
    }

    // Lấy tiện nghi hiện có của khách sạn & loại phòng để tránh bán trùng dịch vụ đã miễn phí sẵn
    $existingAmenities = [];
    $stAmKS = $db->prepare('SELECT Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :hid');
    $stAmKS->execute([':hid' => $hotelId]);
    foreach ($stAmKS->fetchAll(PDO::FETCH_COLUMN) as $amId) {
        $existingAmenities[(int)$amId] = true;
    }
    $stAmLP = $db->prepare('SELECT Ma_Tien_Nghi FROM LOAI_PHONG_TIENNGHI WHERE Ma_Loai_Phong = :rid');
    $stAmLP->execute([':rid' => $roomTypeId]);
    foreach ($stAmLP->fetchAll(PDO::FETCH_COLUMN) as $amId) {
        $existingAmenities[(int)$amId] = true;
    }

    // Quy tắc lọc chuẩn hóa theo trường schema (Trang_Thai + Trang_Thai_Xac_Minh):
    // Khách sạn công khai (An_Danh_Muc_Chinh = 0) chỉ mở dịch vụ đã xác minh ('da_xac_minh')
    // ở cả danh mục DICHVU lẫn liên kết KHACHSAN_DICHVU — không lọc dựa trên regex tên dịch vụ,
    // đồng bộ 100% với yeu-cau-dat-phong.php và BookingOne_AI/src/goi_y_dich_vu.py.
    $verificationWhere = $isDemoHiddenHotel
        ? ''
        : "\n          AND  ksdv.Trang_Thai_Xac_Minh = 'da_xac_minh'\n          AND  dv.Trang_Thai_Xac_Minh   = 'da_xac_minh'";

    $stmt = $db->prepare("
        SELECT ksdv.Ma_Dich_Vu, ksdv.Gia_Dich_Vu AS KS_Gia, ksdv.Mien_Phi AS KS_Mien_Phi,
               ksdv.Bao_Gom_Trong_Gia_Phong AS KS_Bao_Gom, ksdv.Ap_Dung_Tu_So_Nguoi,
               ksdv.Trang_Thai_Xac_Minh AS KS_Xac_Minh, ksdv.Nguon_Xac_Minh_URL AS KS_Nguon_Xac_Minh,
               dv.Ten_Dich_Vu, dv.Mo_Ta, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh, dv.Ma_Tien_Nghi_Lien_Ket,
               dv.Trang_Thai_Xac_Minh AS DV_Xac_Minh,
               lpdv.Gia_Dich_Vu AS LP_Gia, lpdv.Mien_Phi AS LP_Mien_Phi,
               lpdv.Bao_Gom_Trong_Gia_Phong AS LP_Bao_Gom, lpdv.Trang_Thai AS LP_Trang_Thai
        FROM   KHACHSAN_DICHVU ksdv
        JOIN   DICHVU dv ON dv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
        LEFT JOIN LOAI_PHONG_DICHVU lpdv
               ON lpdv.Ma_Loai_Phong = :rid AND lpdv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
        WHERE  ksdv.Ma_Khach_San = :hid
          AND  ksdv.Trang_Thai   = 'active'
          AND  dv.Trang_Thai     = 'active'{$verificationWhere}
        ORDER  BY ksdv.Ma_Dich_Vu ASC
    ");
    $stmt->execute([':hid' => $hotelId, ':rid' => $roomTypeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $selectable          = [];
    $included            = [];
    $unavailableForDates = [];
    $hasCheckoutDate     = ($checkoutDate !== null && trim($checkoutDate) !== '');
    $roomsNeeded         = max(1, $roomsRequested);

    foreach ($rows as $r) {
        if (!$isDemoHiddenHotel && ((string)($r['KS_Xac_Minh'] ?? '') !== 'da_xac_minh' || (string)($r['DV_Xac_Minh'] ?? '') !== 'da_xac_minh')) {
            continue;
        }
        if ($r['LP_Trang_Thai'] !== null && $r['LP_Trang_Thai'] !== 'active') {
            continue;
        }
        $minGuests = max(1, (int)$r['Ap_Dung_Tu_So_Nguoi']);
        if ($totalGuests < $minGuests) {
            continue;
        }

        $hasLpOverride = ($r['LP_Trang_Thai'] !== null);
        $isIncluded = $hasLpOverride ? ((int)$r['LP_Bao_Gom'] === 1) : ((int)$r['KS_Bao_Gom'] === 1);
        $isFree     = $hasLpOverride ? ((int)$r['LP_Mien_Phi'] === 1) : ((int)$r['KS_Mien_Phi'] === 1);
        $rawPrice   = ($hasLpOverride && $r['LP_Gia'] !== null) ? (float)$r['LP_Gia'] : (float)$r['KS_Gia'];

        $linkedAmenityId = $r['Ma_Tien_Nghi_Lien_Ket'] !== null ? (int)$r['Ma_Tien_Nghi_Lien_Ket'] : 0;
        if ($linkedAmenityId > 0 && isset($existingAmenities[$linkedAmenityId])) {
            $isIncluded = true;
        }

        $prov = classifyServiceProvenance(
            (string)($r['KS_Xac_Minh'] ?? 'chua_xac_minh'),
            $r['KS_Nguon_Xac_Minh'] ?? null
        );

        $sid            = (int)$r['Ma_Dich_Vu'];
        $svcName        = (string)$r['Ten_Dich_Vu'];
        $isLateCheckout = boIsLateCheckoutService($sid, $svcName);
        $lateEval       = null;
        $availStatus    = 'available';
        $policyNote     = '';

        if ($isLateCheckout) {
            $policyNote = LATE_CHECKOUT_POLICY_DISCLOSURE;
            if ($hasCheckoutDate) {
                $lateEval    = boEvaluateLateCheckoutAvailability($db, $roomTypeId, (string)$checkoutDate, $roomsNeeded, $excludeBookingId, false);
                $availStatus = (string)$lateEval['status'];
            } else {
                $availStatus = 'date_unverified';
            }
        }

        $item = [
            'ma_dich_vu'                 => $sid,
            'ten_dich_vu'                => $svcName,
            'mo_ta'                      => (string)($r['Mo_Ta'] ?? ''),
            'loai_dich_vu'               => (string)$r['Loai_Dich_Vu'],
            'don_vi_tinh'                => (string)$r['Don_Vi_Tinh'],
            'min_guests'                 => $minGuests,
            'bao_gom'                    => $isIncluded,
            'mien_phi'                   => ($isIncluded || $isFree),
            'gia_thuc_te'                => ($isIncluded || $isFree) ? 0.0 : round(max(0.0, $rawPrice), 2),
            'trang_thai_xac_minh'        => (string)($r['KS_Xac_Minh'] ?? 'chua_xac_minh'),
            'nguon_xac_minh_url'         => (string)($r['KS_Nguon_Xac_Minh'] ?? ''),
            'service_provenance'         => $prov['code'],
            'provenance_label'           => $prov['label'],
            'is_internal_service'        => $prov['is_internal'],
            'is_late_checkout'           => $isLateCheckout,
            'availability_status'        => $availStatus,
            'policy_disclosure'          => $policyNote,
            'late_checkout_availability' => $lateEval,
        ];

        if ($isIncluded) {
            $included[] = $item;
        } elseif ($isLateCheckout && $availStatus === 'unavailable_for_dates') {
            $unavailableForDates[] = $item;
        } else {
            $selectable[] = $item;
        }
    }

    return [
        'selectable'            => $selectable,
        'included'              => $included,
        'unavailable_for_dates' => $unavailableForDates,
    ];
}

/**
 * Backend kiểm tra lại toàn bộ dịch vụ được chọn từ POST bằng dữ liệu thật trong MySQL.
 * Tuyệt đối không tin đơn giá hay tổng tiền do client gửi lên.
 *
 * @param array $selectedIds Danh sách Ma_Dich_Vu được tích chọn
 * @param array $quantities  Mảng [Ma_Dich_Vu => So_Luong]
 */
function validateAndCalculateBookingServices(
    PDO $db,
    int $hotelId,
    int $roomTypeId,
    int $totalGuests,
    array $selectedIds,
    array $quantities,
    ?string $checkoutDate = null,
    int $roomsRequested = 1,
    int $excludeBookingId = 0
): array {
    $cleanIds = [];
    foreach ($selectedIds as $rawId) {
        $sid = (int)$rawId;
        if ($sid > 0) {
            $cleanIds[$sid] = $sid;
        }
    }

    if (empty($cleanIds)) {
        return [
            'ok'                => true,
            'items'             => [],
            'services_subtotal' => 0.0,
            'has_late_checkout' => false,
            'message'           => 'Không chọn dịch vụ đi kèm.',
        ];
    }

    $bookable = getBookableServicesForRoom($db, $hotelId, $roomTypeId, $totalGuests, $checkoutDate, $roomsRequested, $excludeBookingId);
    $selectableById = [];
    foreach ($bookable['selectable'] as $s) {
        $selectableById[(int)$s['ma_dich_vu']] = $s;
    }
    $includedById = [];
    foreach ($bookable['included'] as $s) {
        $includedById[(int)$s['ma_dich_vu']] = true;
    }
    $unavailableById = [];
    foreach ($bookable['unavailable_for_dates'] as $s) {
        $unavailableById[(int)$s['ma_dich_vu']] = $s;
    }

    $validatedItems  = [];
    $subtotal        = 0.0;
    $hasLateCheckout = false;

    foreach ($cleanIds as $sid) {
        if (isset($includedById[$sid])) {
            return [
                'ok'      => false,
                'reason'  => 'included_service_cannot_be_billed',
                'message' => 'Dịch vụ #' . $sid . ' đã bao gồm trong giá phòng, không thể đặt mua thêm.',
            ];
        }
        if (isset($unavailableById[$sid])) {
            $unavailItem = $unavailableById[$sid];
            $unavailMsg  = (string)($unavailItem['late_checkout_availability']['message']
                ?? ('Dịch vụ "' . ($unavailItem['ten_dich_vu'] ?? ('#' . $sid)) . '" hiện không khả dụng cho ngày trả phòng đã chọn do hết phòng dự phòng.'));
            return [
                'ok'      => false,
                'reason'  => 'late_checkout_unavailable_for_dates',
                'message' => $unavailMsg,
            ];
        }
        if (!isset($selectableById[$sid])) {
            return [
                'ok'      => false,
                'reason'  => 'service_not_eligible',
                'message' => 'Dịch vụ #' . $sid . ' không tồn tại, đang tạm ngừng hoặc không áp dụng cho khách sạn/loại phòng này.',
            ];
        }

        $rawQty = $quantities[$sid] ?? ($quantities[(string)$sid] ?? 1);
        if (!preg_match('/^\d+$/', trim((string)$rawQty))) {
            return [
                'ok'      => false,
                'reason'  => 'invalid_service_quantity',
                'message' => 'Số lượng của dịch vụ #' . $sid . ' phải là số nguyên dương.',
            ];
        }
        $qty = (int)$rawQty;
        if ($qty < 1 || $qty > 50) {
            return [
                'ok'      => false,
                'reason'  => 'service_quantity_out_of_range',
                'message' => 'Số lượng của dịch vụ #' . $sid . ' phải nằm trong khoảng [1, 50].',
            ];
        }

        $svc      = $selectableById[$sid];
        if (!empty($svc['is_late_checkout'])) {
            $hasLateCheckout = true;
        }
        $unitPrice = $svc['mien_phi'] ? 0.0 : (float)$svc['gia_thuc_te'];
        $lineTotal = round($unitPrice * $qty, 2);
        $subtotal  = round($subtotal + $lineTotal, 2);

        $validatedItems[] = [
            'ma_dich_vu'       => $sid,
            'ten_dich_vu'      => $svc['ten_dich_vu'],
            'don_vi_tinh'      => $svc['don_vi_tinh'],
            'mien_phi'         => $svc['mien_phi'],
            'is_late_checkout' => !empty($svc['is_late_checkout']),
            'so_luong'         => $qty,
            'don_gia'          => $unitPrice,
            'thanh_tien'       => $lineTotal,
            'ghi_chu'          => $svc['mien_phi'] ? 'Miễn phí' : ('Thu phí (' . $svc['don_vi_tinh'] . ')'),
        ];
    }

    return [
        'ok'                => true,
        'items'             => $validatedItems,
        'services_subtotal' => $subtotal,
        'has_late_checkout' => $hasLateCheckout,
        'message'           => 'Hợp lệ.',
    ];
}

/**
 * [BC173 — WR-BOOK-002] Lấy danh sách dịch vụ hợp lệ cho đơn đặt 1 HOẶC NHIỀU loại phòng.
 * Quy tắc:
 *  - Nếu chỉ có 1 loại phòng: ủy quyền 100% cho getBookableServicesForRoom() (giữ tương thích ngược tuyệt đối).
 *  - Nếu có 2+ loại phòng:
 *      + Chỉ gắn nhãn 'included' (0 ₫) khi dịch vụ được bao gồm cho TẤT CẢ các loại phòng đã chọn.
 *      + Nếu chỉ bao gồm ở một số loại phòng (VD: Suite bao gồm #96 nhưng Deluxe không): hiển thị ở 'selectable'
 *        với ghi chú minh bạch về số phòng chưa bao gồm (và vẫn kiểm định quỹ quay vòng cho các phòng chưa bao gồm).
 *      + Trả phòng muộn #96 chỉ khả dụng khi boEvaluateLateCheckoutAvailability() đạt trên TẤT CẢ loại phòng chưa bao gồm.
 *
 * @param array<int, int> $roomItems [Ma_Loai_Phong => qty]
 * @return array{selectable: array, included: array, unavailable_for_dates: array, late_checkout_target_rooms: array<int, int>}
 */
function getBookableServicesForRooms(
    PDO $db,
    int $hotelId,
    array $roomItems,
    int $totalGuests,
    ?string $checkoutDate = null,
    int $excludeBookingId = 0
): array {
    $cleanItems = [];
    foreach ($roomItems as $rawRid => $rawQty) {
        $rid = (int)$rawRid;
        $qty = (int)$rawQty;
        if ($rid > 0 && $qty > 0) {
            $cleanItems[$rid] = ($cleanItems[$rid] ?? 0) + $qty;
        }
    }
    ksort($cleanItems, SORT_NUMERIC);

    if ($hotelId <= 0 || empty($cleanItems)) {
        return [
            'selectable'                 => [],
            'included'                   => [],
            'unavailable_for_dates'      => [],
            'late_checkout_target_rooms' => [],
        ];
    }

    if (count($cleanItems) === 1) {
        $onlyRid = (int)array_key_first($cleanItems);
        $onlyQty = (int)$cleanItems[$onlyRid];
        $single  = getBookableServicesForRoom($db, $hotelId, $onlyRid, $totalGuests, $checkoutDate, $onlyQty, $excludeBookingId);
        $lcTargets = [];
        if (!boRoomTypeIncludesLateCheckout($db, $onlyRid)) {
            $lcTargets[$onlyRid] = $onlyQty;
        }
        $single['late_checkout_target_rooms'] = $lcTargets;
        return $single;
    }

    $perRoomBookable = [];
    $allServiceIds   = [];
    $lcTargetRooms   = [];

    foreach ($cleanItems as $rid => $qty) {
        $res = getBookableServicesForRoom($db, $hotelId, $rid, $totalGuests, $checkoutDate, $qty, $excludeBookingId);
        $byId = [];
        foreach (['selectable', 'included', 'unavailable_for_dates'] as $bucket) {
            foreach ((array)($res[$bucket] ?? []) as $item) {
                $sid = (int)($item['ma_dich_vu'] ?? 0);
                if ($sid > 0) {
                    $byId[$sid] = ['bucket' => $bucket, 'item' => $item];
                    $allServiceIds[$sid] = $sid;
                }
            }
        }
        $perRoomBookable[$rid] = $byId;
        if (!boRoomTypeIncludesLateCheckout($db, $rid)) {
            $lcTargetRooms[$rid] = $qty;
        }
    }
    ksort($allServiceIds, SORT_NUMERIC);

    $selectable          = [];
    $included            = [];
    $unavailableForDates = [];
    $roomTypeCount       = count($cleanItems);

    foreach ($allServiceIds as $sid) {
        $includedRids      = [];
        $selectableRids    = [];
        $unavailableRids   = [];
        $missingOnAny      = false;
        $sampleItem        = null;
        $nonIncludedItem   = null;
        $blockingUnavail   = null;
        $minRemainingSlots = null;
        $billableRoomQty   = 0;

        foreach ($cleanItems as $rid => $qty) {
            if (!isset($perRoomBookable[$rid][$sid])) {
                $missingOnAny = true;
                continue;
            }
            $entry  = $perRoomBookable[$rid][$sid];
            $bucket = (string)$entry['bucket'];
            $item   = (array)$entry['item'];
            if ($sampleItem === null) {
                $sampleItem = $item;
            }
            if ($bucket === 'included') {
                $includedRids[] = $rid;
            } elseif ($bucket === 'unavailable_for_dates') {
                $unavailableRids[] = $rid;
                $billableRoomQty += $qty;
                if ($blockingUnavail === null) {
                    $blockingUnavail = $item;
                }
                if ($nonIncludedItem === null) {
                    $nonIncludedItem = $item;
                }
            } else {
                $selectableRids[] = $rid;
                $billableRoomQty += $qty;
                if ($nonIncludedItem === null || (float)($item['gia_thuc_te'] ?? 0) > (float)($nonIncludedItem['gia_thuc_te'] ?? 0)) {
                    $nonIncludedItem = $item;
                }
                if (!empty($item['is_late_checkout']) && is_array($item['late_checkout_availability'] ?? null)) {
                    $rem = (int)($item['late_checkout_availability']['remaining_turnover_slots'] ?? 0);
                    if ($minRemainingSlots === null || $rem < $minRemainingSlots) {
                        $minRemainingSlots = $rem;
                    }
                }
            }
        }

        if ($sampleItem === null) {
            continue;
        }

        // Chỉ coi là "Đã bao gồm" nếu TẤT CẢ loại phòng trong đơn đều bao gồm dịch vụ này
        if (count($includedRids) === $roomTypeCount) {
            $included[] = $sampleItem;
            continue;
        }

        // Nếu không khả dụng ở bất kỳ loại phòng chưa bao gồm nào (ví dụ #96 hết suất quay vòng) -> unavailable_for_dates
        if (!empty($unavailableRids)) {
            $unItem = $blockingUnavail ?? $sampleItem;
            $unItem['bao_gom'] = false;
            $unItem['partially_included'] = !empty($includedRids);
            $unItem['included_room_type_ids'] = $includedRids;
            $unItem['billable_room_count'] = $billableRoomQty;
            $unavailableForDates[] = $unItem;
            continue;
        }

        // Nếu chỉ khả dụng trên 1 phần loại phòng do loại phòng khác bị tắt riêng ở LOAI_PHONG_DICHVU và không có loại phòng nào selectable -> bỏ qua
        if (empty($selectableRids)) {
            continue;
        }

        $merged = $nonIncludedItem ?? $sampleItem;
        $merged['bao_gom'] = false;
        $merged['partially_included'] = !empty($includedRids);
        $merged['included_room_type_ids'] = $includedRids;
        $merged['billable_room_count'] = $billableRoomQty;
        if (!empty($includedRids)) {
            $partNote = 'Đã bao gồm cho một số hạng phòng; áp dụng chọn thêm cho ' . $billableRoomQty . ' phòng chưa bao gồm.';
            $merged['partial_inclusion_note'] = $partNote;
            $merged['mo_ta'] = trim((string)($merged['mo_ta'] ?? '')) !== ''
                ? ((string)$merged['mo_ta'] . ' · ' . $partNote)
                : $partNote;
        }
        if ($minRemainingSlots !== null && is_array($merged['late_checkout_availability'] ?? null)) {
            $merged['late_checkout_availability']['remaining_turnover_slots'] = $minRemainingSlots;
        }
        $selectable[] = $merged;
    }

    return [
        'selectable'                 => $selectable,
        'included'                   => $included,
        'unavailable_for_dates'      => $unavailableForDates,
        'late_checkout_target_rooms' => $lcTargetRooms,
    ];
}

/**
 * [BC173 — WR-BOOK-002] Backend kiểm tra & tính tiền dịch vụ đi kèm cho đơn đặt 1 HOẶC NHIỀU loại phòng
 * hoàn toàn từ MariaDB thực tế (không tin đơn giá từ client).
 *
 * @param array<int, int> $roomItems [Ma_Loai_Phong => qty]
 */
function validateAndCalculateBookingServicesMulti(
    PDO $db,
    int $hotelId,
    array $roomItems,
    int $soDem,
    int $totalGuests,
    array $selectedServiceIds,
    array $selectedQuantities,
    ?string $checkoutDate = null,
    int $excludeBookingId = 0
): array {
    $cleanItems = [];
    foreach ($roomItems as $rawRid => $rawQty) {
        $rid = (int)$rawRid;
        $qty = (int)$rawQty;
        if ($rid > 0 && $qty > 0) {
            $cleanItems[$rid] = ($cleanItems[$rid] ?? 0) + $qty;
        }
    }
    ksort($cleanItems, SORT_NUMERIC);

    $cleanIds = [];
    foreach ($selectedServiceIds as $rawId) {
        $sid = (int)$rawId;
        if ($sid > 0) {
            $cleanIds[$sid] = $sid;
        }
    }

    $lcTargetRooms = [];
    foreach ($cleanItems as $rid => $qty) {
        if (!boRoomTypeIncludesLateCheckout($db, $rid)) {
            $lcTargetRooms[$rid] = $qty;
        }
    }

    if (empty($cleanIds)) {
        return [
            'ok'                         => true,
            'items'                      => [],
            'services_subtotal'          => 0.0,
            'has_late_checkout'          => false,
            'late_checkout_target_rooms' => $lcTargetRooms,
            'message'                    => 'Không chọn dịch vụ đi kèm.',
        ];
    }

    if (count($cleanItems) === 1) {
        $onlyRid = (int)array_key_first($cleanItems);
        $onlyQty = (int)$cleanItems[$onlyRid];
        $res = validateAndCalculateBookingServices(
            $db,
            $hotelId,
            $onlyRid,
            $totalGuests,
            $selectedServiceIds,
            $selectedQuantities,
            $checkoutDate,
            $onlyQty,
            $excludeBookingId
        );
        $res['late_checkout_target_rooms'] = $lcTargetRooms;
        return $res;
    }

    $bookable = getBookableServicesForRooms($db, $hotelId, $cleanItems, $totalGuests, $checkoutDate, $excludeBookingId);
    $selectableById = [];
    foreach ($bookable['selectable'] as $s) {
        $selectableById[(int)$s['ma_dich_vu']] = $s;
    }
    $includedById = [];
    foreach ($bookable['included'] as $s) {
        $includedById[(int)$s['ma_dich_vu']] = true;
    }
    $unavailableById = [];
    foreach ($bookable['unavailable_for_dates'] as $s) {
        $unavailableById[(int)$s['ma_dich_vu']] = $s;
    }

    $validatedItems  = [];
    $subtotal        = 0.0;
    $hasLateCheckout = false;

    foreach ($cleanIds as $sid) {
        if (isset($includedById[$sid])) {
            return [
                'ok'      => false,
                'reason'  => 'included_service_cannot_be_billed',
                'message' => 'Dịch vụ #' . $sid . ' đã bao gồm trong giá tất cả các phòng đã chọn, không thể đặt mua thêm.',
            ];
        }
        if (isset($unavailableById[$sid])) {
            $unavailItem = $unavailableById[$sid];
            $unavailMsg  = (string)($unavailItem['late_checkout_availability']['message']
                ?? ('Dịch vụ "' . ($unavailItem['ten_dich_vu'] ?? ('#' . $sid)) . '" hiện không khả dụng cho ngày trả phòng đã chọn do hết phòng dự phòng.'));
            return [
                'ok'      => false,
                'reason'  => 'late_checkout_unavailable_for_dates',
                'message' => $unavailMsg,
            ];
        }
        if (!isset($selectableById[$sid])) {
            return [
                'ok'      => false,
                'reason'  => 'service_not_eligible',
                'message' => 'Dịch vụ #' . $sid . ' không tồn tại, đang tạm ngừng hoặc không áp dụng cho khách sạn/các loại phòng đã chọn.',
            ];
        }

        $rawQty = $selectedQuantities[$sid] ?? ($selectedQuantities[(string)$sid] ?? 1);
        if (!preg_match('/^\d+$/', trim((string)$rawQty))) {
            return [
                'ok'      => false,
                'reason'  => 'invalid_service_quantity',
                'message' => 'Số lượng của dịch vụ #' . $sid . ' phải là số nguyên dương.',
            ];
        }
        $qty = (int)$rawQty;
        if ($qty < 1 || $qty > 50) {
            return [
                'ok'      => false,
                'reason'  => 'service_quantity_out_of_range',
                'message' => 'Số lượng của dịch vụ #' . $sid . ' phải nằm trong khoảng [1, 50].',
            ];
        }

        $svc = $selectableById[$sid];
        if (!empty($svc['is_late_checkout'])) {
            $hasLateCheckout = true;
        }
        $unitPrice = !empty($svc['mien_phi']) ? 0.0 : (float)$svc['gia_thuc_te'];
        $lineTotal = round($unitPrice * $qty, 2);
        $subtotal  = round($subtotal + $lineTotal, 2);

        $note = !empty($svc['mien_phi']) ? 'Miễn phí' : ('Thu phí (' . $svc['don_vi_tinh'] . ')');
        if (!empty($svc['partially_included'])) {
            $note .= ' · Áp dụng cho phòng chưa bao gồm';
        }

        $validatedItems[] = [
            'ma_dich_vu'       => $sid,
            'ten_dich_vu'      => $svc['ten_dich_vu'],
            'don_vi_tinh'      => $svc['don_vi_tinh'],
            'mien_phi'         => !empty($svc['mien_phi']),
            'is_late_checkout' => !empty($svc['is_late_checkout']),
            'so_luong'         => $qty,
            'don_gia'          => $unitPrice,
            'thanh_tien'       => $lineTotal,
            'ghi_chu'          => $note,
        ];
    }

    return [
        'ok'                         => true,
        'items'                      => $validatedItems,
        'services_subtotal'          => $subtotal,
        'has_late_checkout'          => $hasLateCheckout,
        'late_checkout_target_rooms' => $lcTargetRooms,
        'message'                    => 'Hợp lệ.',
    ];
}

/**
 * Lấy chi tiết dịch vụ đi kèm của một đơn đặt phòng (DATPHONG_DICHVU).
 */
function getBookingServicesByBookingId(PDO $db, int $bookingId): array
{
    if ($bookingId <= 0) {
        return [];
    }
    $stmt = $db->prepare("
        SELECT dpdv.Ma_DP_Dich_Vu, dpdv.Ma_Dat_Phong, dpdv.Ma_Dich_Vu,
               dpdv.So_Luong, dpdv.Don_Gia, dpdv.Thanh_Tien, dpdv.Ghi_Chu,
               dv.Ten_Dich_Vu, dv.Don_Vi_Tinh, dv.Loai_Dich_Vu
        FROM   DATPHONG_DICHVU dpdv
        JOIN   DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
        WHERE  dpdv.Ma_Dat_Phong = :dp_id
        ORDER  BY dpdv.Ma_DP_Dich_Vu ASC
    ");
    $stmt->execute([':dp_id' => $bookingId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * [BC178 PMS-BUG-10] Lấy danh mục dịch vụ khách sạn đã xác minh (KHACHSAN_DICHVU + DICHVU)
 * để lễ tân gắn phát sinh trong kỳ lưu trú kèm đơn giá và đơn vị tính chuẩn hóa từ CSDL.
 */
function boGetHotelVerifiedInStayCatalogServices(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0) {
        return [];
    }
    try {
        $st = $db->prepare("
            SELECT ksdv.Ma_KS_Dich_Vu, ksdv.Ma_Khach_San, ksdv.Ma_Dich_Vu,
                   ksdv.Gia_Dich_Vu, ksdv.Mien_Phi, ksdv.Bao_Gom_Trong_Gia_Phong,
                   dv.Ten_Dich_Vu, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh
            FROM   KHACHSAN_DICHVU ksdv
            JOIN   DICHVU dv ON dv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
            WHERE  ksdv.Ma_Khach_San       = :hid
              AND  ksdv.Trang_Thai         = 'active'
              AND  ksdv.Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND  dv.Trang_Thai           = 'active'
              AND  dv.Trang_Thai_Xac_Minh  = 'da_xac_minh'
            ORDER  BY dv.Loai_Dich_Vu ASC, dv.Ten_Dich_Vu ASC, ksdv.Ma_Dich_Vu ASC
        ");
        $st->execute([':hid' => $hotelId]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (function_exists('isLegacyDemoOrCorruptedServiceName')
                && isLegacyDemoOrCorruptedServiceName((string)($r['Ten_Dich_Vu'] ?? ''), (string)($r['Don_Vi_Tinh'] ?? ''))) {
                continue;
            }
            $isFree    = ((int)($r['Mien_Phi'] ?? 0) === 1 || (int)($r['Bao_Gom_Trong_Gia_Phong'] ?? 0) === 1);
            $unitPrice = $isFree ? 0.0 : round(max(0.0, (float)($r['Gia_Dich_Vu'] ?? 0.0)), 2);
            $r['Is_Free']        = $isFree;
            $r['Effective_Price'] = $unitPrice;
            $rows[] = $r;
        }
        return $rows;
    } catch (Throwable $e) {
        error_log('[BC178][PMS-BUG-10] boGetHotelVerifiedInStayCatalogServices error: ' . $e->getMessage());
        return [];
    }
}

/**
 * [BC178 PMS-BUG-10] Gắn dịch vụ từ danh mục KHACHSAN_DICHVU đã xác minh của khách sạn vào sổ phụ thu lưu trú
 * (CHI_PHI_PHAT_SINH_LUUTRU) trong kỳ lưu trú.
 *
 * Bảo toàn tuyệt đối nguyên tắc tách bạch kế toán OTA:
 * - Tự động điền đơn giá & đơn vị tính chuẩn từ KHACHSAN_DICHVU + DICHVU (chống sửa giá tùy tiện).
 * - KHÔNG làm biến đổi DATPHONG.Tong_Tien hay cơ sở tính hoa hồng HOA_HONG_DON.
 * - Ghi đồng thời cả LICHSU_LUUTRU ('in_stay_service') và SECURITY_AUDIT_LOG ('incidental_catalog_service_added').
 */
function boAddInStayCatalogService(
    PDO $db,
    int $bookingId,
    int $serviceId,
    int $quantity,
    int $actorId,
    string $actorRole = '',
    string $paymentStatus = 'chua_thanh_toan',
    string $note = ''
): array {
    if ($bookingId <= 0 || $serviceId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_input', 'message' => 'Thông tin đơn đặt phòng, dịch vụ hoặc tài khoản lễ tân không hợp lệ.'];
    }
    if ($quantity < 1 || $quantity > 50) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_quantity', 'message' => 'Số lượng dịch vụ phải từ 1 đến 50.'];
    }

    if (!function_exists('userCanManageHotel') && is_file(__DIR__ . '/hotel-management-functions.php')) {
        require_once __DIR__ . '/hotel-management-functions.php';
    }
    if (!function_exists('boLogSecurityAudit') && is_file(__DIR__ . '/rate-limit-functions.php')) {
        require_once __DIR__ . '/rate-limit-functions.php';
    }

    $resolvedRole = trim($actorRole);
    if ($resolvedRole === '' && function_exists('currentUserRole')) {
        $resolvedRole = trim((string)currentUserRole());
    }
    if ($resolvedRole === '') {
        try {
            $stRole = $db->prepare('SELECT Vai_Tro FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
            $stRole->execute([':uid' => $actorId]);
            $resolvedRole = trim((string)($stRole->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $resolvedRole = '';
        }
    }
    if (!in_array($resolvedRole, ['admin', 'super_admin', 'hotel_admin', 'doi_tac'], true)) {
        return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền thêm dịch vụ phát sinh tại lễ tân.'];
    }

    $ownTx = !$db->inTransaction();
    $useSp = false;
    $spName = 'bo_instay_svc_sp';
    $rollbackFn = static function () use ($db, &$ownTx, &$useSp, $spName): void {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
            $ownTx = false;
        } elseif ($useSp && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $e) {
            }
            $useSp = false;
        }
    };

    try {
        if ($ownTx) {
            $db->beginTransaction();
        } else {
            $db->exec('SAVEPOINT ' . $spName);
            $useSp = true;
        }

        $stBk = $db->prepare('SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Khach_San, Trang_Thai_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stBk->execute([':bid' => $bookingId]);
        $bk = $stBk->fetch(PDO::FETCH_ASSOC);
        if (!$bk) {
            $rollbackFn();
            return ['success' => false, 'http_status' => 404, 'reason' => 'booking_not_found', 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $hotelId = (int)$bk['Ma_Khach_San'];
        if (function_exists('userCanManageHotel')) {
            $perm = userCanManageHotel($db, $actorId, $resolvedRole, $hotelId);
            if (empty($perm['allowed'])) {
                $rollbackFn();
                return ['success' => false, 'http_status' => (int)($perm['http_status'] ?? 403), 'reason' => 'forbidden_hotel', 'message' => (string)($perm['message'] ?? 'Bạn không có quyền quản lý khách sạn này.')];
            }
        }

        if (!in_array((string)$bk['Trang_Thai_Dat_Phong'], ['da_xac_nhan', 'da_nhan_phong'], true)) {
            $rollbackFn();
            return ['success' => false, 'http_status' => 409, 'reason' => 'invalid_booking_status', 'message' => 'Chỉ có thể gắn dịch vụ danh mục khách sạn cho đơn Đã xác nhận hoặc Đang lưu trú.'];
        }

        $stSvc = $db->prepare("
            SELECT ksdv.Ma_KS_Dich_Vu, ksdv.Ma_Dich_Vu, ksdv.Gia_Dich_Vu, ksdv.Mien_Phi, ksdv.Bao_Gom_Trong_Gia_Phong,
                   dv.Ten_Dich_Vu, dv.Don_Vi_Tinh, dv.Loai_Dich_Vu
            FROM   KHACHSAN_DICHVU ksdv
            JOIN   DICHVU dv ON dv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
            WHERE  ksdv.Ma_Khach_San        = :hid
              AND  ksdv.Ma_Dich_Vu          = :sid
              AND  ksdv.Trang_Thai          = 'active'
              AND  ksdv.Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND  dv.Trang_Thai            = 'active'
              AND  dv.Trang_Thai_Xac_Minh   = 'da_xac_minh'
            LIMIT  1
        ");
        $stSvc->execute([':hid' => $hotelId, ':sid' => $serviceId]);
        $svc = $stSvc->fetch(PDO::FETCH_ASSOC);
        if (!$svc || (function_exists('isLegacyDemoOrCorruptedServiceName') && isLegacyDemoOrCorruptedServiceName((string)$svc['Ten_Dich_Vu'], (string)$svc['Don_Vi_Tinh']))) {
            $rollbackFn();
            return ['success' => false, 'http_status' => 404, 'reason' => 'service_not_verified', 'message' => 'Dịch vụ #' . $serviceId . ' không tồn tại trong danh mục dịch vụ đã xác minh của khách sạn này.'];
        }

        $isFree    = ((int)$svc['Mien_Phi'] === 1 || (int)$svc['Bao_Gom_Trong_Gia_Phong'] === 1);
        $unitPrice = $isFree ? 0.0 : round(max(0.0, (float)$svc['Gia_Dich_Vu']), 2);
        $lineTotal = round($unitPrice * $quantity, 2);

        $effStatus = trim($paymentStatus);
        if ($isFree || $lineTotal <= 0.0) {
            $effStatus = 'mien_phi';
        } elseif (!in_array($effStatus, ['chua_thanh_toan', 'da_thanh_toan', 'mien_phi'], true)) {
            $effStatus = 'chua_thanh_toan';
        }

        $unitLabel = trim((string)($svc['Don_Vi_Tinh'] ?? ''));
        $noteClean = mb_substr(trim($note), 0, 100, 'UTF-8');
        $desc = '[DV KS #' . $serviceId . '] ' . trim((string)$svc['Ten_Dich_Vu'])
            . ' × ' . $quantity . ($unitLabel !== '' ? (' ' . $unitLabel) : '')
            . ($isFree ? ' (Miễn phí)' : (' (' . number_format($unitPrice, 0, ',', '.') . ' ₫' . ($unitLabel !== '' ? ('/' . $unitLabel) : '') . ')'));
        if ($noteClean !== '') {
            $desc .= ' — ' . $noteClean;
        }
        $desc = mb_substr($desc, 0, 255, 'UTF-8');

        $stIns = $db->prepare("
            INSERT INTO CHI_PHI_PHAT_SINH_LUUTRU (
                Ma_Dat_Phong, Ma_Khach_San, Mo_Ta, So_Tien, Trang_Thai, Ma_Nguoi_Tao, Ngay_Tao
            ) VALUES (
                :bid, :hid, :mo_ta, :so_tien, :st, :uid, NOW()
            )
        ");
        $stIns->execute([
            ':bid'     => $bookingId,
            ':hid'     => $hotelId,
            ':mo_ta'   => $desc,
            ':so_tien' => $lineTotal,
            ':st'      => $effStatus,
            ':uid'     => $actorId,
        ]);
        $chargeId = (int)$db->lastInsertId();

        // Resolve active physical room label (if any) for LICHSU_LUUTRU context
        $roomNosText = '';
        try {
            if ((bool)$db->query("SHOW TABLES LIKE 'PHAN_PHONG_LUUTRU'")->fetchColumn()) {
                $stRm = $db->prepare("
                    SELECT GROUP_CONCAT(p.So_Phong ORDER BY p.So_Phong ASC SEPARATOR ', ')
                    FROM   PHAN_PHONG_LUUTRU ppl
                    JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
                    WHERE  ppl.Ma_Dat_Phong = :bid AND ppl.Trang_Thai = 'dang_o'
                ");
                $stRm->execute([':bid' => $bookingId]);
                $roomNosText = trim((string)($stRm->fetchColumn() ?: ''));
            }
        } catch (Throwable $e) {
            $roomNosText = '';
        }

        // Write LICHSU_LUUTRU ('in_stay_service')
        try {
            if ((bool)$db->query("SHOW TABLES LIKE 'LICHSU_LUUTRU'")->fetchColumn()) {
                $db->prepare("
                    INSERT INTO LICHSU_LUUTRU (
                        Ma_Dat_Phong, Ma_Khach_San, Hanh_Dong, So_Phong_Thuc_Te, Ghi_Chu, Ma_Nguoi_Thuc_Hien, Thoi_Gian
                    ) VALUES (
                        :bid, :hid, 'in_stay_service', :room_no, :note, :uid, NOW()
                    )
                ")->execute([
                    ':bid'     => $bookingId,
                    ':hid'     => $hotelId,
                    ':room_no' => $roomNosText !== '' ? mb_substr($roomNosText, 0, 40, 'UTF-8') : null,
                    ':note'    => mb_substr($desc . ' | Tổng: ' . number_format($lineTotal, 0, ',', '.') . ' ₫ | Trạng thái: ' . $effStatus . ' (tách biệt GMV/hoa hồng OTA)', 0, 1000, 'UTF-8'),
                    ':uid'     => $actorId,
                ]);
            }
        } catch (Throwable $logErr) {
            error_log('[BC178][PMS-BUG-10] LICHSU_LUUTRU insert skipped: ' . $logErr->getMessage());
        }

        // Write SECURITY_AUDIT_LOG ('incidental_catalog_service_added')
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                $db,
                'incidental_catalog_service_added',
                'info',
                $actorId,
                $resolvedRole,
                mb_substr('Booking #' . $bookingId . ' (Hotel #' . $hotelId . ') added catalog service #' . $serviceId . ' x' . $quantity . ' = ' . number_format($lineTotal, 0, ',', '.') . ' VND (charge #' . $chargeId . ', status=' . $effStatus . ', ota_gmv_isolated=1)', 0, 500, 'UTF-8')
            );
        }

        if ($ownTx) {
            $db->commit();
            $ownTx = false;
        } elseif ($useSp) {
            $db->exec('RELEASE SAVEPOINT ' . $spName);
            $useSp = false;
        }

        return [
            'success'           => true,
            'http_status'       => 200,
            'charge_id'         => $chargeId,
            'booking_id'        => $bookingId,
            'service_id'        => $serviceId,
            'service_name'      => (string)$svc['Ten_Dich_Vu'],
            'unit'              => $unitLabel,
            'quantity'          => $quantity,
            'unit_price'        => $unitPrice,
            'line_total'        => $lineTotal,
            'payment_status'    => $effStatus,
            'ota_gmv_isolated'  => true,
            'message'           => 'Đã ghi nhận dịch vụ lưu trú "' . (string)$svc['Ten_Dich_Vu'] . '" × ' . $quantity
                . ' (' . number_format($lineTotal, 0, ',', '.') . ' ₫) vào sổ phụ thu tại quầy cho đơn ' . (string)$bk['Ma_Don_Dat_Phong'] . '.',
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        error_log('[BC178][PMS-BUG-10] boAddInStayCatalogService error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi ghi nhận dịch vụ phát sinh trong kỳ lưu trú.'];
    }
}

