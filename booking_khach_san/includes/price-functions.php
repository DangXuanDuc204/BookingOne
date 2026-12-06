<?php
/**
 * includes/price-functions.php
 * Nghiệp vụ QUẢN LÝ GIÁ PHÒNG THEO THỜI ĐIỂM (GIA_PHONG), LỊCH SỬ GIÁ (LICH_SU_GIA_PHONG),
 * ĐÁNH GIÁ ĐỘ PHỦ GIÁ 3 TRẠNG THÁI (explicit / inherited / missing) VÀ TÍNH GIÁ NHIỀU ĐÊM.
 *
 * Quy tắc chuẩn hóa (BC158):
 *  1. Tái sử dụng getManageableRoomTypes(), userCanManageRoomType(), getInclusiveDateRange() từ inventory-functions.php.
 *  2. Mỗi (Ma_Loai_Phong, Ngay_Ap_Dung) chỉ có duy nhất 1 bản ghi trong GIA_PHONG (UNIQUE KEY uk_giaphong_lp_ngay),
 *     đảm bảo không có quy tắc giá chồng chéo gây mâu thuẫn.
 *  3. Quy tắc đêm cuối tuần thống nhất toàn hệ thống Hotel Admin & Customer: Đêm Thứ 6 (ISO 5) & Đêm Thứ 7 (ISO 6).
 *  4. Đồng nhất hoàn toàn logic tính giá giữa Khách hàng và Hotel Admin:
 *     - Chỉ dùng bản ghi GIA_PHONG Trang_Thai = 'active', Gia_Moi_Dem > 0 và nguồn hợp lệ
 *       (khách sạn thương mại công khai An_Danh_Muc_Chinh = 0 loại trừ legacy_seed).
 *     - Giá thực tế mỗi đêm = Gia_Khuyen_Mai (nếu > 0 và < Gia_Moi_Dem) ngược lại Gia_Moi_Dem.
 *     - Phân tách minh bạch 3 trạng thái trên lịch:
 *         * explicit  : đã có cấu hình giá riêng hợp lệ cho đúng ngày đó;
 *         * inherited : chưa có giá riêng cho ngày đó, đang kế thừa giá nền hợp lệ gần nhất <= ngày đó (khách vẫn đặt được);
 *         * missing   : không có cả giá riêng lẫn giá nền (khách KHÔNG thể đặt phòng).
 *  5. Cảnh báo thiếu giá chỉ áp dụng cho hạng phòng đang mở bán thương mại
 *     (KHACHSAN.Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 0 AND LOAI_PHONG.Trang_Thai = 'active').
 *  6. Mọi thao tác thêm/sửa giá hợp lệ đều ghi nhận đầy đủ vào LICH_SU_GIA_PHONG trong 1 transaction nguyên tử
 *     và tuyệt đối KHÔNG sửa đơn đặt phòng đã chốt (DATPHONG, DATPHONG_PHONG, DATPHONG_GIA_PHONG).
 */

if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}

if (!defined('MAX_ROOM_PRICE_VND')) {
    define('MAX_ROOM_PRICE_VND', 100000000.0);
}

/**
 * Xác định đêm lưu trú có phải đêm cuối tuần theo chuẩn khách sạn (Thứ 6 = 5, Thứ 7 = 6 theo ISO-8601) hay ngày thường.
 */
function isWeekendStayDate(string $ymd): bool
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    if (!$dt || $dt->format('Y-m-d') !== $ymd) {
        $ts = strtotime($ymd);
        if ($ts === false) {
            return false;
        }
        $dow = (int)date('N', $ts);
        return $dow === 5 || $dow === 6;
    }
    $dow = (int)$dt->format('N'); // 1=Mon .. 5=Fri, 6=Sat, 7=Sun
    return $dow === 5 || $dow === 6;
}

/**
 * Chuẩn hóa cặp giá (niêm yết, khuyến mãi) từ 1 dòng GIA_PHONG thành [listed, promo|null, actual, has_promo].
 */
function normalizeRoomPriceRowValues(array $row): array
{
    $listed   = round((float)($row['Gia_Moi_Dem'] ?? 0), 2);
    $rawPromo = $row['Gia_Khuyen_Mai'] ?? null;
    $promo    = ($rawPromo !== null && $rawPromo !== '' && is_numeric($rawPromo))
        ? round((float)$rawPromo, 2)
        : null;
    $hasPromo = ($promo !== null && $promo > 0 && $listed > 0 && $promo < $listed);
    $actual   = $hasPromo ? $promo : $listed;

    return [
        'listed'    => $listed,
        'promo'     => $hasPromo ? $promo : null,
        'actual'    => $actual,
        'has_promo' => $hasPromo,
    ];
}

/**
 * Lấy danh sách chương trình khuyến mãi đang hoạt động trong bảng KHUYENMAI.
 */
function getActivePromotionsForPricing(PDO $db): array
{
    return $db->query("
        SELECT Ma_Khuyen_Mai, Ten_Khuyen_Mai, Ngay_Bat_Dau, Ngay_Ket_Thuc
        FROM   KHUYENMAI
        WHERE  Trang_Thai = 'active'
        ORDER  BY Ma_Khuyen_Mai ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Lấy lịch giá theo từng ngày trong khoảng [startDate, endDate] cho một loại phòng.
 * Đồng bộ 100% quy tắc nguồn xác thực & kế thừa giá nền với calculateMultiNightRoomPrice().
 *
 * Trả về mảng theo từng ngày với 3 trạng thái rõ ràng:
 *  - pricing_mode = 'explicit'  : có bản ghi active & nguồn hợp lệ cho đúng ngày đó (has_record = true).
 *  - pricing_mode = 'inherited' : chưa có bản ghi riêng cho ngày đó nhưng đang có giá nền hợp lệ <= ngày đó (has_record = false, is_bookable_price = true).
 *  - pricing_mode = 'missing'   : không có cả giá riêng lẫn giá nền (has_record = false, is_bookable_price = false).
 */
function getRoomPriceCalendar(PDO $db, int $roomTypeId, string $startDate, string $endDate): array
{
    $dates = getInclusiveDateRange($startDate, $endDate, 90);
    if ($roomTypeId <= 0 || empty($dates)) {
        return [];
    }

    $stMeta = $db->prepare("
        SELECT lp.Ma_Loai_Phong, lp.Trang_Thai AS LP_Trang_Thai,
               k.Ma_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        WHERE  lp.Ma_Loai_Phong = :rid
        LIMIT  1
    ");
    $stMeta->execute([':rid' => $roomTypeId]);
    $meta = $stMeta->fetch(PDO::FETCH_ASSOC);
    if (!$meta) {
        return [];
    }
    $isDemoHidden = ((int)$meta['An_Danh_Muc_Chinh'] === 1);

    // 1. Lấy các bản ghi đúng ngày trong khoảng [startDate, endDate] (bao gồm cả inactive/legacy để hiển thị minh bạch)
    $stmt = $db->prepare("
        SELECT gp.Ma_Gia_Phong, gp.Ma_Loai_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai, gp.Trang_Thai,
               COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat, gp.Nguoi_Cap_Nhat, gp.Thoi_Gian_Cap_Nhat,
               u.Ho_Ten AS Ten_Nguoi_Cap_Nhat, u.Email AS Email_Nguoi_Cap_Nhat
        FROM   GIA_PHONG gp
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = gp.Nguoi_Cap_Nhat
        WHERE  gp.Ma_Loai_Phong = :rid
          AND  gp.Ngay_Ap_Dung BETWEEN :s AND :e
        ORDER  BY gp.Ngay_Ap_Dung ASC
    ");
    $stmt->execute([':rid' => $roomTypeId, ':s' => $startDate, ':e' => $endDate]);
    $rawByDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rawByDate[$r['Ngay_Ap_Dung']] = $r;
    }

    // 2. Lấy toàn bộ bản ghi active & nguồn hợp lệ <= endDate để đồng bộ giá hiệu lực kế thừa với calculateMultiNightRoomPrice()
    $stValid = $db->prepare("
        SELECT gp.Ma_Gia_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai,
               COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat, gp.Nguoi_Cap_Nhat, gp.Thoi_Gian_Cap_Nhat,
               u.Ho_Ten AS Ten_Nguoi_Cap_Nhat, u.Email AS Email_Nguoi_Cap_Nhat
        FROM   GIA_PHONG gp
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = gp.Nguoi_Cap_Nhat
        WHERE  gp.Ma_Loai_Phong = :rid
          AND  gp.Trang_Thai    = 'active'
          AND  gp.Gia_Moi_Dem   > 0
          AND  gp.Ngay_Ap_Dung <= :e
          AND  (:is_demo = 1 OR COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
        ORDER  BY gp.Ngay_Ap_Dung ASC
    ");
    $stValid->execute([
        ':rid'     => $roomTypeId,
        ':e'       => $endDate,
        ':is_demo' => $isDemoHidden ? 1 : 0,
    ]);
    $validRates = $stValid->fetchAll(PDO::FETCH_ASSOC);

    $validIdx  = 0;
    $validCnt  = count($validRates);
    $lastValid = null;
    $calendar  = [];

    foreach ($dates as $d) {
        while ($validIdx < $validCnt && $validRates[$validIdx]['Ngay_Ap_Dung'] <= $d) {
            $lastValid = $validRates[$validIdx];
            $validIdx++;
        }

        $isWknd = isWeekendStayDate($d);
        $rawRow = $rawByDate[$d] ?? null;

        if ($lastValid !== null && $lastValid['Ngay_Ap_Dung'] === $d) {
            $norm = normalizeRoomPriceRowValues($lastValid);
            $calendar[] = [
                'ngay'                 => $d,
                'loai_ngay'            => $isWknd ? 'cuoi_tuan' : 'ngay_thuong',
                'pricing_mode'         => 'explicit',
                'has_record'           => true,
                'is_bookable_price'    => true,
                'is_verified_source'   => true,
                'raw_has_row'          => true,
                'raw_trang_thai'       => 'active',
                'effective_from_date'  => $d,
                'ma_gia_phong'         => (int)$lastValid['Ma_Gia_Phong'],
                'gia_niem_yet'         => $norm['listed'],
                'gia_khuyen_mai'       => $norm['promo'],
                'gia_thuc_te'          => $norm['actual'],
                'effective_listed'     => $norm['listed'],
                'effective_promo'      => $norm['promo'],
                'effective_actual'     => $norm['actual'],
                'trang_thai'           => 'active',
                'nguon_cap_nhat'       => (string)$lastValid['Nguon_Cap_Nhat'],
                'nguoi_cap_nhat_id'    => $lastValid['Nguoi_Cap_Nhat'] !== null ? (int)$lastValid['Nguoi_Cap_Nhat'] : null,
                'ten_nguoi_cap_nhat'   => $lastValid['Ten_Nguoi_Cap_Nhat'] ?? null,
                'email_nguoi_cap_nhat' => $lastValid['Email_Nguoi_Cap_Nhat'] ?? null,
                'thoi_gian_cap_nhat'   => $lastValid['Thoi_Gian_Cap_Nhat'],
            ];
        } elseif ($lastValid !== null) {
            $norm = normalizeRoomPriceRowValues($lastValid);
            $calendar[] = [
                'ngay'                 => $d,
                'loai_ngay'            => $isWknd ? 'cuoi_tuan' : 'ngay_thuong',
                'pricing_mode'         => 'inherited',
                'has_record'           => false,
                'is_bookable_price'    => true,
                'is_verified_source'   => true,
                'raw_has_row'          => $rawRow !== null,
                'raw_trang_thai'       => $rawRow ? (string)$rawRow['Trang_Thai'] : null,
                'effective_from_date'  => (string)$lastValid['Ngay_Ap_Dung'],
                'ma_gia_phong'         => $rawRow ? (int)$rawRow['Ma_Gia_Phong'] : null,
                'gia_niem_yet'         => null,
                'gia_khuyen_mai'       => null,
                'gia_thuc_te'          => null,
                'effective_listed'     => $norm['listed'],
                'effective_promo'      => $norm['promo'],
                'effective_actual'     => $norm['actual'],
                'trang_thai'           => $rawRow ? (string)$rawRow['Trang_Thai'] : 'inherited',
                'nguon_cap_nhat'       => (string)$lastValid['Nguon_Cap_Nhat'],
                'nguoi_cap_nhat_id'    => $lastValid['Nguoi_Cap_Nhat'] !== null ? (int)$lastValid['Nguoi_Cap_Nhat'] : null,
                'ten_nguoi_cap_nhat'   => $lastValid['Ten_Nguoi_Cap_Nhat'] ?? null,
                'email_nguoi_cap_nhat' => $lastValid['Email_Nguoi_Cap_Nhat'] ?? null,
                'thoi_gian_cap_nhat'   => $lastValid['Thoi_Gian_Cap_Nhat'],
            ];
        } else {
            $rawSrc = $rawRow ? (string)$rawRow['Nguon_Cap_Nhat'] : null;
            $calendar[] = [
                'ngay'                 => $d,
                'loai_ngay'            => $isWknd ? 'cuoi_tuan' : 'ngay_thuong',
                'pricing_mode'         => 'missing',
                'has_record'           => false,
                'is_bookable_price'    => false,
                'is_verified_source'   => false,
                'raw_has_row'          => $rawRow !== null,
                'raw_trang_thai'       => $rawRow ? (string)$rawRow['Trang_Thai'] : null,
                'effective_from_date'  => null,
                'ma_gia_phong'         => $rawRow ? (int)$rawRow['Ma_Gia_Phong'] : null,
                'gia_niem_yet'         => null,
                'gia_khuyen_mai'       => null,
                'gia_thuc_te'          => null,
                'effective_listed'     => null,
                'effective_promo'      => null,
                'effective_actual'     => null,
                'trang_thai'           => $rawRow ? (string)$rawRow['Trang_Thai'] : 'uninitialized',
                'nguon_cap_nhat'       => $rawSrc,
                'nguoi_cap_nhat_id'    => ($rawRow && $rawRow['Nguoi_Cap_Nhat'] !== null) ? (int)$rawRow['Nguoi_Cap_Nhat'] : null,
                'ten_nguoi_cap_nhat'   => $rawRow['Ten_Nguoi_Cap_Nhat'] ?? null,
                'email_nguoi_cap_nhat' => $rawRow['Email_Nguoi_Cap_Nhat'] ?? null,
                'thoi_gian_cap_nhat'   => $rawRow['Thoi_Gian_Cap_Nhat'] ?? null,
            ];
        }
    }

    return $calendar;
}

/**
 * Lấy snapshot giá hiệu lực hiện hành cho danh sách loại phòng (dùng chung cho Quản lý loại phòng & Ma trận giá).
 * Thống nhất 100% quy tắc nguồn xác thực & kế thừa giá nền với calculateMultiNightRoomPrice().
 */
function getRoomEffectivePriceSnapshot(PDO $db, array $roomTypeIds, ?string $forDate = null): array
{
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $roomTypeIds), static fn($v) => $v > 0)));
    if (empty($cleanIds)) {
        return [];
    }

    $targetDate = ($forDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $forDate))
        ? $forDate
        : date('Y-m-d');

    $ph = implode(',', array_fill(0, count($cleanIds), '?'));
    $stRooms = $db->prepare("
        SELECT lp.Ma_Loai_Phong, lp.Trang_Thai AS LP_Trang_Thai,
               k.Ma_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        WHERE  lp.Ma_Loai_Phong IN ($ph)
    ");
    $stRooms->execute($cleanIds);
    $roomMeta = [];
    foreach ($stRooms->fetchAll(PDO::FETCH_ASSOC) as $rm) {
        $roomMeta[(int)$rm['Ma_Loai_Phong']] = $rm;
    }

    $stRates = $db->prepare("
        SELECT gp.Ma_Loai_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai,
               COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat
        FROM   GIA_PHONG gp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        WHERE  gp.Ma_Loai_Phong IN ($ph)
          AND  gp.Trang_Thai    = 'active'
          AND  gp.Gia_Moi_Dem   > 0
          AND  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
        ORDER  BY gp.Ma_Loai_Phong ASC, gp.Ngay_Ap_Dung ASC
    ");
    $stRates->execute($cleanIds);

    $ratesByRoom = [];
    foreach ($stRates->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ratesByRoom[(int)$r['Ma_Loai_Phong']][] = $r;
    }

    $snapshots = [];
    foreach ($cleanIds as $rid) {
        $rows = $ratesByRoom[$rid] ?? [];
        $exactRow     = null;
        $latestPast   = null;
        $nearestFut   = null;
        $maxDate      = null;

        foreach ($rows as $r) {
            $d = (string)$r['Ngay_Ap_Dung'];
            if ($maxDate === null || $d > $maxDate) {
                $maxDate = $d;
            }
            if ($d === $targetDate) {
                $exactRow = $r;
            } elseif ($d < $targetDate) {
                $latestPast = $r;
            } elseif ($nearestFut === null) {
                $nearestFut = $r;
            }
        }

        if ($exactRow !== null) {
            $norm = normalizeRoomPriceRowValues($exactRow);
            $snapshots[$rid] = [
                'room_type_id'        => $rid,
                'for_date'            => $targetDate,
                'pricing_mode'        => 'explicit',
                'is_bookable_today'   => true,
                'gia_niem_yet'        => $norm['listed'],
                'gia_khuyen_mai'      => $norm['promo'],
                'gia_thuc_te'         => $norm['actual'],
                'effective_from_date' => $targetDate,
                'max_explicit_date'   => $maxDate,
                'source_tag'          => (string)$exactRow['Nguon_Cap_Nhat'],
                'Gia_Thuc_Te'         => $norm['actual'],
                'Gia_Moi_Dem'         => $norm['listed'],
                'Ngay_Ap_Dung'        => $targetDate,
            ];
        } elseif ($latestPast !== null) {
            $norm = normalizeRoomPriceRowValues($latestPast);
            $effD = (string)$latestPast['Ngay_Ap_Dung'];
            $snapshots[$rid] = [
                'room_type_id'        => $rid,
                'for_date'            => $targetDate,
                'pricing_mode'        => 'inherited',
                'is_bookable_today'   => true,
                'gia_niem_yet'        => $norm['listed'],
                'gia_khuyen_mai'      => $norm['promo'],
                'gia_thuc_te'         => $norm['actual'],
                'effective_from_date' => $effD,
                'max_explicit_date'   => $maxDate,
                'source_tag'          => (string)$latestPast['Nguon_Cap_Nhat'],
                'Gia_Thuc_Te'         => $norm['actual'],
                'Gia_Moi_Dem'         => $norm['listed'],
                'Ngay_Ap_Dung'        => $effD,
            ];
        } elseif ($nearestFut !== null) {
            $norm = normalizeRoomPriceRowValues($nearestFut);
            $effD = (string)$nearestFut['Ngay_Ap_Dung'];
            $snapshots[$rid] = [
                'room_type_id'        => $rid,
                'for_date'            => $targetDate,
                'pricing_mode'        => 'future_only',
                'is_bookable_today'   => false,
                'gia_niem_yet'        => $norm['listed'],
                'gia_khuyen_mai'      => $norm['promo'],
                'gia_thuc_te'         => $norm['actual'],
                'effective_from_date' => $effD,
                'max_explicit_date'   => $maxDate,
                'source_tag'          => (string)$nearestFut['Nguon_Cap_Nhat'],
                'Gia_Thuc_Te'         => $norm['actual'],
                'Gia_Moi_Dem'         => $norm['listed'],
                'Ngay_Ap_Dung'        => $effD,
            ];
        } else {
            $snapshots[$rid] = [
                'room_type_id'        => $rid,
                'for_date'            => $targetDate,
                'pricing_mode'        => 'missing',
                'is_bookable_today'   => false,
                'gia_niem_yet'        => null,
                'gia_khuyen_mai'      => null,
                'gia_thuc_te'         => null,
                'effective_from_date' => null,
                'max_explicit_date'   => null,
                'source_tag'          => null,
                'Gia_Thuc_Te'         => null,
                'Gia_Moi_Dem'         => null,
                'Ngay_Ap_Dung'        => null,
            ];
        }
    }

    return $snapshots;
}

/**
 * Tổng hợp độ phủ giá phòng & danh sách cảnh báo chuẩn hóa cho Dashboard / Quản lý giá phòng.
 * CHỈ đánh giá các hạng phòng đang mở bán thương mại:
 *   KHACHSAN.Trang_Thai = 'active' AND COALESCE(KHACHSAN.An_Danh_Muc_Chinh, 0) = 0 AND LOAI_PHONG.Trang_Thai = 'active'.
 * Tuyệt đối không tạo cảnh báo giả cho phòng ngừng bán, chờ duyệt hoặc khách sạn tham khảo.
 */
function getHotelPricingCoverageSummary(
    PDO $db,
    array $hotelIds,
    int $horizonDays = 14,
    ?string $startDate = null
): array {
    $cleanHids = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
    $days      = max(1, min(90, $horizonDays));
    $sDate     = ($startDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate))
        ? $startDate
        : date('Y-m-d');
    $eDate     = date('Y-m-d', strtotime($sDate . ' +' . ($days - 1) . ' days'));
    $dates     = getInclusiveDateRange($sDate, $eDate, 90);
    $baseUrl   = defined('BASE_URL') ? BASE_URL : '/';
    $scopeParam = (count($cleanHids) === 1) ? ('?hotel_id=' . $cleanHids[0]) : '';
    $actionUrl = $baseUrl . 'admin/gia-phong/' . $scopeParam;

    $empty = [
        'horizon_days'          => count($dates),
        'start_date'            => $sDate,
        'end_date'              => $eDate,
        'active_room_count'     => 0,
        'total_slots'           => 0,
        'explicit_slots'        => 0,
        'inherited_slots'       => 0,
        'hard_missing_slots'    => 0,
        'bookable_price_slots'  => 0,
        'max_explicit_date'     => null,
        'oldest_inherited_date' => null,
        'rooms_hard_missing'    => [],
        'rooms_inherited_only'  => [],
        'severity'              => 'ok',
        'action_url'            => $actionUrl,
        'alerts'                => [],
    ];

    if (empty($cleanHids) || empty($dates)) {
        return $empty;
    }

    $phH = implode(',', array_fill(0, count($cleanHids), '?'));
    $stRooms = $db->prepare("
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, k.Ten_Khach_San
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        WHERE  k.Ma_Khach_San IN ($phH)
          AND  k.Trang_Thai = 'active'
          AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND  lp.Trang_Thai = 'active'
        ORDER  BY k.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
    ");
    $stRooms->execute($cleanHids);
    $openRooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);

    if (empty($openRooms)) {
        return $empty;
    }

    $roomIds = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $openRooms);
    $phR     = implode(',', array_fill(0, count($roomIds), '?'));

    // Lấy toàn bộ bản ghi active & nguồn hợp lệ (loại trừ legacy_seed vì chỉ xét KS thương mại công khai)
    $stRates = $db->prepare("
        SELECT gp.Ma_Loai_Phong, gp.Ngay_Ap_Dung
        FROM   GIA_PHONG gp
        WHERE  gp.Ma_Loai_Phong IN ($phR)
          AND  gp.Trang_Thai  = 'active'
          AND  gp.Gia_Moi_Dem > 0
          AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
        ORDER  BY gp.Ma_Loai_Phong ASC, gp.Ngay_Ap_Dung ASC
    ");
    $stRates->execute($roomIds);

    $datesByRoom     = [];
    $maxExplicitDate = null;
    foreach ($stRates->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rid = (int)$row['Ma_Loai_Phong'];
        $d   = (string)$row['Ngay_Ap_Dung'];
        $datesByRoom[$rid][] = $d;
        if ($maxExplicitDate === null || $d > $maxExplicitDate) {
            $maxExplicitDate = $d;
        }
    }

    $explicitSlots       = 0;
    $inheritedSlots      = 0;
    $hardMissingSlots    = 0;
    $oldestInheritedDate = null;
    $roomsHardMissing    = [];
    $roomsInheritedOnly  = [];

    foreach ($openRooms as $rm) {
        $rid       = (int)$rm['Ma_Loai_Phong'];
        $rateDates = $datesByRoom[$rid] ?? [];
        $rIdx      = 0;
        $rCnt      = count($rateDates);
        $lastDate  = null;

        $rmExplicit    = 0;
        $rmInherited   = 0;
        $rmHardMissing = 0;
        $rmOldestBase  = null;

        foreach ($dates as $d) {
            while ($rIdx < $rCnt && $rateDates[$rIdx] <= $d) {
                $lastDate = $rateDates[$rIdx];
                $rIdx++;
            }
            if ($lastDate === $d) {
                $rmExplicit++;
                $explicitSlots++;
            } elseif ($lastDate !== null) {
                $rmInherited++;
                $inheritedSlots++;
                if ($rmOldestBase === null || $lastDate < $rmOldestBase) {
                    $rmOldestBase = $lastDate;
                }
                if ($oldestInheritedDate === null || $lastDate < $oldestInheritedDate) {
                    $oldestInheritedDate = $lastDate;
                }
            } else {
                $rmHardMissing++;
                $hardMissingSlots++;
            }
        }

        if ($rmHardMissing > 0) {
            $roomsHardMissing[] = [
                'room_type_id'        => $rid,
                'hotel_id'            => (int)$rm['Ma_Khach_San'],
                'room_name'           => (string)$rm['Ten_Loai_Phong'],
                'hotel_name'          => (string)$rm['Ten_Khach_San'],
                'hard_missing_days'   => $rmHardMissing,
                'inherited_days'      => $rmInherited,
                'explicit_days'       => $rmExplicit,
                'effective_from_date' => $rmOldestBase,
            ];
        } elseif ($rmInherited > 0) {
            $roomsInheritedOnly[] = [
                'room_type_id'        => $rid,
                'hotel_id'            => (int)$rm['Ma_Khach_San'],
                'room_name'           => (string)$rm['Ten_Loai_Phong'],
                'hotel_name'          => (string)$rm['Ten_Khach_San'],
                'hard_missing_days'   => 0,
                'inherited_days'      => $rmInherited,
                'explicit_days'       => $rmExplicit,
                'effective_from_date' => $rmOldestBase,
            ];
        }
    }

    $totalSlots         = count($openRooms) * count($dates);
    $bookablePriceSlots = $explicitSlots + $inheritedSlots;
    $severity           = 'ok';
    $alerts             = [];

    $fmtDate = static function (?string $ymd): string {
        if (!$ymd) return 'chưa có';
        $ts = strtotime($ymd);
        return $ts ? date('d/m/Y', $ts) : $ymd;
    };

    if ($hardMissingSlots > 0) {
        $severity  = 'critical';
        $roomNames = array_map(static fn($r) => $r['room_name'], array_slice($roomsHardMissing, 0, 3));
        $suffix    = count($roomsHardMissing) > 3 ? ' và ' . (count($roomsHardMissing) - 3) . ' loại phòng khác' : '';
        $alerts[]  = [
            'key'          => 'pricing.hard_missing',
            'severity'     => 'critical',
            'category'     => 'Giá phòng',
            'title'        => "Thiếu giá bán hoàn toàn ({$hardMissingSlots}/{$totalSlots} ô trong " . count($dates) . ' ngày tới)',
            'cause'        => 'Các hạng phòng đang mở bán (' . implode(', ', $roomNames) . $suffix . ') chưa có cả giá theo ngày lẫn giá nền xác thực — khách hàng không thể đặt phòng.',
            'count'        => $hardMissingSlots,
            'action_label' => 'Thiết lập giá ngay',
            'action_url'   => $actionUrl,
        ];
    }

    if ($inheritedSlots > 0) {
        if ($severity === 'ok') {
            $severity = 'missing_data';
        }
        $maxLabel  = $fmtDate($maxExplicitDate);
        $baseLabel = $fmtDate($oldestInheritedDate);
        $alerts[]  = [
            'key'          => 'pricing.inherited_daily_schedule',
            'severity'     => 'missing_data',
            'category'     => 'Giá phòng',
            'title'        => "Chưa thiết lập giá riêng theo ngày ({$inheritedSlots}/{$totalSlots} ô trong " . count($dates) . ' ngày tới)',
            'cause'        => "Lịch giá chi tiết xa nhất đến {$maxLabel}. Khách hàng vẫn đặt được bằng giá nền từ {$baseLabel}, nhưng chưa có biểu giá riêng ngày thường / đêm cuối tuần (Thứ 6 – Thứ 7) và ngày lễ.",
            'count'        => $inheritedSlots,
            'action_label' => 'Thiết lập giá 30/60/90 ngày',
            'action_url'   => $actionUrl,
        ];
    }

    return [
        'horizon_days'          => count($dates),
        'start_date'            => $sDate,
        'end_date'              => $eDate,
        'active_room_count'     => count($openRooms),
        'total_slots'           => $totalSlots,
        'explicit_slots'        => $explicitSlots,
        'inherited_slots'       => $inheritedSlots,
        'hard_missing_slots'    => $hardMissingSlots,
        'bookable_price_slots'  => $bookablePriceSlots,
        'max_explicit_date'     => $maxExplicitDate,
        'oldest_inherited_date' => $oldestInheritedDate,
        'rooms_hard_missing'    => $roomsHardMissing,
        'rooms_inherited_only'  => $roomsInheritedOnly,
        'severity'              => $severity,
        'action_url'            => $actionUrl,
        'alerts'                => $alerts,
    ];
}

/**
 * Lấy lịch sử thay đổi giá thực tế của một loại phòng từ LICH_SU_GIA_PHONG.
 */
function getRoomPriceHistory(PDO $db, int $roomTypeId, int $limit = 50): array
{
    if ($roomTypeId <= 0) {
        return [];
    }
    $limit = max(1, min(200, $limit));
    $stmt = $db->prepare("
        SELECT ls.*, nd.Ho_Ten AS Ten_Nguoi_Thuc_Hien, km.Ten_Khuyen_Mai
        FROM   LICH_SU_GIA_PHONG ls
        JOIN   NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = ls.Nguoi_Thuc_Hien
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = ls.Ma_Khuyen_Mai
        WHERE  ls.Ma_Loai_Phong = :rid
        ORDER  BY ls.Ma_Lich_Su DESC
        LIMIT  $limit
    ");
    $stmt->execute([':rid' => $roomTypeId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Kiểm tra cặp giá (niêm yết, khuyến mãi) hợp lệ.
 */
function validatePricePair(string $rawListed, ?string $rawPromo): array
{
    $listedStr = str_replace([',', ' '], '', trim($rawListed));
    if ($listedStr === '' || !is_numeric($listedStr)) {
        return ['ok' => false, 'reason' => 'invalid_listed_price', 'message' => 'Giá niêm yết mỗi đêm phải là số hợp lệ.'];
    }
    $listed = round((float)$listedStr, 2);
    if ($listed <= 0 || $listed > MAX_ROOM_PRICE_VND) {
        return ['ok' => false, 'reason' => 'listed_price_out_of_range', 'message' => 'Giá niêm yết phải lớn hơn 0 và không vượt quá 100.000.000 VNĐ.'];
    }

    $promo = null;
    if ($rawPromo !== null && trim($rawPromo) !== '') {
        $promoStr = str_replace([',', ' '], '', trim($rawPromo));
        if (!is_numeric($promoStr)) {
            return ['ok' => false, 'reason' => 'invalid_promo_price', 'message' => 'Giá khuyến mãi phải là số hợp lệ.'];
        }
        $promo = round((float)$promoStr, 2);
        if ($promo <= 0 || $promo >= $listed) {
            return [
                'ok'      => false,
                'reason'  => 'promo_must_be_lower_than_listed',
                'message' => 'Giá khuyến mãi phải lớn hơn 0 và nhỏ hơn giá niêm yết (' . number_format($listed, 0, ',', '.') . ' đ).',
            ];
        }
    }

    return [
        'ok'     => true,
        'listed' => $listed,
        'promo'  => $promo,
        'actual' => $promo !== null ? $promo : $listed,
    ];
}

/**
 * Cập nhật / thiết lập giá phòng theo khoảng ngày áp dụng (hỗ trợ 1 loại phòng hoặc hàng loạt nhiều loại phòng),
 * phân biệt ngày thường (CN–T5) & đêm cuối tuần (T6–T7), kiểm tra chồng chéo/khuyến mãi nguyên tử
 * và ghi nhận đầy đủ lịch sử thay đổi giá vào LICH_SU_GIA_PHONG.
 */
function manageRoomPriceRange(PDO $db, int $userId, string $role, array $input): array
{
    $applyScope = trim((string)($input['apply_scope'] ?? 'single')); // single | multi | hotel_active
    $roomTypeId = (int)($input['room_type_id'] ?? 0);
    $startDate  = trim((string)($input['start_date'] ?? ''));
    $endDate    = trim((string)($input['end_date'] ?? $startDate));
    $duration   = (int)($input['duration_days'] ?? 0);
    if ($duration > 0 && $duration <= 180 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        $dtCheck = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
        if ($dtCheck && $dtCheck->format('Y-m-d') === $startDate) {
            $endDate = $dtCheck->modify('+' . ($duration - 1) . ' days')->format('Y-m-d');
        }
    }

    $dayScope   = trim((string)($input['day_scope'] ?? 'all')); // all | weekday | weekend
    $overwrite  = !empty($input['overwrite_existing']);
    $status     = trim((string)($input['trang_thai'] ?? 'active'));
    $rawPromoId = trim((string)($input['ma_khuyen_mai'] ?? ''));
    $promoId    = ($rawPromoId !== '' && (int)$rawPromoId > 0) ? (int)$rawPromoId : null;
    $note       = trim((string)($input['ghi_chu'] ?? ''));

    // 1. Xác định danh sách loại phòng mục tiêu & kiểm tra phân quyền nghiêm ngặt cho TỪNG loại phòng
    $targetRoomIds = [];
    if ($applyScope === 'hotel_active') {
        $targetHotelId = (int)($input['bulk_hotel_id'] ?? ($input['hotel_id'] ?? 0));
        if ($targetHotelId <= 0) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_hotel_scope',
                'message'     => 'Vui lòng chọn một khách sạn cụ thể khi áp dụng hàng loạt theo khách sạn.',
            ];
        }
        $manageable = getManageableRoomTypes($db, $userId, $role);
        $hasHotelAccess = false;
        foreach ($manageable as $mr) {
            if ((int)$mr['Ma_Khach_San'] === $targetHotelId) {
                $hasHotelAccess = true;
                if ((string)($mr['LP_Trang_Thai'] ?? '') === 'active') {
                    $targetRoomIds[] = (int)$mr['Ma_Loai_Phong'];
                }
            }
        }
        if (!$hasHotelAccess) {
            return [
                'success'     => false,
                'http_status' => 403,
                'reason'      => 'not_hotel_owner',
                'message'     => 'Bạn không có quyền cập nhật giá cho khách sạn #' . $targetHotelId . '.',
            ];
        }
        if (empty($targetRoomIds)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'no_active_rooms_in_hotel',
                'message'     => 'Khách sạn đã chọn hiện không có loại phòng nào đang hoạt động.',
            ];
        }
    } elseif (!empty($input['room_type_ids']) && is_array($input['room_type_ids'])) {
        $targetRoomIds = array_values(array_unique(array_filter(array_map('intval', $input['room_type_ids']), static fn($v) => $v > 0)));
    } elseif ($roomTypeId > 0) {
        $targetRoomIds = [$roomTypeId];
    }

    if (empty($targetRoomIds)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'missing_room_type',
            'message'     => 'Vui lòng chọn ít nhất một loại phòng để cập nhật giá.',
        ];
    }

    sort($targetRoomIds, SORT_NUMERIC);
    foreach ($targetRoomIds as $ridCheck) {
        $perm = userCanManageRoomType($db, $userId, $role, $ridCheck);
        if (!$perm['allowed']) {
            $http = in_array($perm['reason'], ['forbidden_role', 'not_hotel_owner'], true) ? 403 : 404;
            return [
                'success'     => false,
                'http_status' => $http,
                'reason'      => $perm['reason'],
                'message'     => $perm['message'],
            ];
        }
    }

    if (!in_array($status, ['active', 'inactive'], true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_status',
            'message'     => 'Trạng thái giá phòng không hợp lệ.',
        ];
    }

    if (!in_array($dayScope, ['all', 'weekday', 'weekend'], true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_day_scope',
            'message'     => 'Phạm vi loại ngày không hợp lệ.',
        ];
    }

    $dates = getInclusiveDateRange($startDate, $endDate, 180);
    if (empty($dates)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_date_range',
            'message'     => 'Khoảng ngày áp dụng không hợp lệ (tối đa 180 ngày, ngày kết thúc >= ngày bắt đầu).',
        ];
    }

    // Lọc danh sách ngày theo dayScope (Cuối tuần = đêm Thứ 6 & Thứ 7)
    $targetDates = [];
    foreach ($dates as $d) {
        $isWknd = isWeekendStayDate($d);
        if ($dayScope === 'weekday' && $isWknd) continue;
        if ($dayScope === 'weekend' && !$isWknd) continue;
        $targetDates[] = $d;
    }
    if (empty($targetDates)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'no_matching_dates_in_scope',
            'message'     => 'Không có ngày nào thuộc phạm vi ngày thường/đêm cuối tuần (T6–T7) trong khoảng đã chọn.',
        ];
    }

    // Kiểm tra giá ngày thường / mặc định
    $weekdayVal = validatePricePair(
        (string)($input['gia_moi_dem'] ?? ''),
        isset($input['gia_khuyen_mai']) ? (string)$input['gia_khuyen_mai'] : null
    );
    if (!$weekdayVal['ok']) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => $weekdayVal['reason'],
            'message'     => $weekdayVal['message'],
        ];
    }

    // Tùy chọn giá riêng cho đêm cuối tuần (Thứ 6 & Thứ 7) khi dayScope === 'all'
    $useSeparateWeekend = !empty($input['use_weekend_price']);
    $weekendVal = $weekdayVal;
    if ($dayScope === 'all' && $useSeparateWeekend) {
        $weekendVal = validatePricePair(
            (string)($input['gia_cuoi_tuan'] ?? ''),
            isset($input['gia_khuyen_mai_cuoi_tuan']) ? (string)$input['gia_khuyen_mai_cuoi_tuan'] : null
        );
        if (!$weekendVal['ok']) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'weekend_' . $weekendVal['reason'],
                'message'     => 'Giá cuối tuần không hợp lệ: ' . $weekendVal['message'],
            ];
        }
    }

    if ($promoId !== null) {
        $chkKm = $db->prepare("
            SELECT Ma_Khuyen_Mai, Ten_Khuyen_Mai, Ngay_Bat_Dau, Ngay_Ket_Thuc
            FROM   KHUYENMAI
            WHERE  Ma_Khuyen_Mai = :id AND Trang_Thai = 'active'
            LIMIT  1
        ");
        $chkKm->execute([':id' => $promoId]);
        $kmRow = $chkKm->fetch(PDO::FETCH_ASSOC);
        if (!$kmRow) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_promotion',
                'message'     => 'Chương trình khuyến mãi không tồn tại hoặc đang ngừng áp dụng.',
            ];
        }
        $kmStart = (string)($kmRow['Ngay_Bat_Dau'] ?? '');
        $kmEnd   = (string)($kmRow['Ngay_Ket_Thuc'] ?? '');
        $firstTd = $targetDates[0];
        $lastTd  = $targetDates[count($targetDates) - 1];
        if (($kmEnd !== '' && $firstTd > $kmEnd) || ($kmStart !== '' && $lastTd < $kmStart)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'promotion_date_out_of_range',
                'message'     => 'Khoảng ngày áp dụng nằm ngoài thời hạn chương trình khuyến mãi "'
                    . $kmRow['Ten_Khuyen_Mai'] . '" (' . date('d/m/Y', strtotime($kmStart)) . ' – ' . date('d/m/Y', strtotime($kmEnd)) . ').',
            ];
        }
        $hasAnyPromoPrice = ($weekdayVal['promo'] !== null) || ($useSeparateWeekend && $weekendVal['promo'] !== null);
        if (!$hasAnyPromoPrice) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'promotion_requires_promo_price',
                'message'     => 'Khi gắn chương trình khuyến mãi, vui lòng nhập Giá khuyến mãi nhỏ hơn Giá niêm yết.',
            ];
        }
    }

    try {
        $db->beginTransaction();

        // Khóa dòng theo thứ tự xác định (Ma_Loai_Phong ASC, Ngay_Ap_Dung ASC) để tránh deadlock
        $placeholders = implode(',', array_fill(0, count($targetDates), '?'));
        $stExist = $db->prepare("
            SELECT Ma_Gia_Phong, Ngay_Ap_Dung, Gia_Moi_Dem, Gia_Khuyen_Mai
            FROM   GIA_PHONG
            WHERE  Ma_Loai_Phong = ?
              AND  Ngay_Ap_Dung IN ($placeholders)
            ORDER  BY Ngay_Ap_Dung ASC
            FOR UPDATE
        ");

        $existingByRoomDate = [];
        $conflictSamples    = [];
        foreach ($targetRoomIds as $rid) {
            $stExist->execute(array_merge([$rid], $targetDates));
            $existingByRoomDate[$rid] = [];
            foreach ($stExist->fetchAll(PDO::FETCH_ASSOC) as $er) {
                $existingByRoomDate[$rid][$er['Ngay_Ap_Dung']] = $er;
                if (!$overwrite && count($conflictSamples) < 5) {
                    $conflictSamples[] = date('d/m/Y', strtotime((string)$er['Ngay_Ap_Dung']));
                }
            }
        }

        if (!$overwrite && !empty($conflictSamples)) {
            $db->rollBack();
            $conflictSamples = array_values(array_unique($conflictSamples));
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => 'overlapping_price_dates',
                'message'     => 'Đã tồn tại quy tắc giá cho ngày: ' . implode(', ', $conflictSamples)
                    . '. Vui lòng tích chọn "Cho phép cập nhật ghi đè ngày đã có giá" nếu muốn thay đổi.',
            ];
        }

        $sourceTag = in_array($role, ['hotel_admin', 'doi_tac'], true) ? 'partner_portal' : 'admin_manual';
        $stUpsert = $db->prepare("
            INSERT INTO GIA_PHONG (Ma_Loai_Phong, Ngay_Ap_Dung, Gia_Moi_Dem, Gia_Khuyen_Mai, Trang_Thai, Nguon_Cap_Nhat, Nguoi_Cap_Nhat, Thoi_Gian_Cap_Nhat)
            VALUES (:rid, :d, :listed, :promo, :st, :src, :uid, NOW())
            ON DUPLICATE KEY UPDATE
                Gia_Moi_Dem        = VALUES(Gia_Moi_Dem),
                Gia_Khuyen_Mai     = VALUES(Gia_Khuyen_Mai),
                Trang_Thai         = VALUES(Trang_Thai),
                Nguon_Cap_Nhat     = VALUES(Nguon_Cap_Nhat),
                Nguoi_Cap_Nhat     = VALUES(Nguoi_Cap_Nhat),
                Thoi_Gian_Cap_Nhat = NOW()
        ");

        $stHistory = $db->prepare("
            INSERT INTO LICH_SU_GIA_PHONG (
                Ma_Loai_Phong, Ngay_Ap_Dung,
                Gia_Niem_Yet_Truoc, Gia_Khuyen_Mai_Truoc, Gia_Thuc_Te_Truoc,
                Gia_Niem_Yet_Sau, Gia_Khuyen_Mai_Sau, Gia_Thuc_Te_Sau,
                Loai_Ngay, Ma_Khuyen_Mai, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :d,
                :l_pre, :p_pre, :a_pre,
                :l_post, :p_post, :a_post,
                :loai_ngay, :km_id, :uid, :role, :note
            )
        ");

        $affectedCells = 0;
        foreach ($targetRoomIds as $rid) {
            foreach ($targetDates as $d) {
                $isWknd = isWeekendStayDate($d);
                $val    = ($isWknd && $dayScope === 'all' && $useSeparateWeekend) ? $weekendVal : $weekdayVal;

                $prev = $existingByRoomDate[$rid][$d] ?? null;
                $lPre = $prev ? (float)$prev['Gia_Moi_Dem'] : null;
                $pPre = ($prev && $prev['Gia_Khuyen_Mai'] !== null) ? (float)$prev['Gia_Khuyen_Mai'] : null;
                $aPre = $prev ? (($pPre !== null && $pPre > 0 && $pPre < $lPre) ? $pPre : $lPre) : null;

                $stUpsert->execute([
                    ':rid'    => $rid,
                    ':d'      => $d,
                    ':listed' => $val['listed'],
                    ':promo'  => $val['promo'],
                    ':st'     => $status,
                    ':src'    => $sourceTag,
                    ':uid'    => $userId,
                ]);

                $stHistory->execute([
                    ':rid'       => $rid,
                    ':d'         => $d,
                    ':l_pre'     => $lPre,
                    ':p_pre'     => $pPre,
                    ':a_pre'     => $aPre,
                    ':l_post'    => $val['listed'],
                    ':p_post'    => $val['promo'],
                    ':a_post'    => $val['actual'],
                    ':loai_ngay' => $isWknd ? 'cuoi_tuan' : 'ngay_thuong',
                    ':km_id'     => $promoId,
                    ':uid'       => $userId,
                    ':role'      => $role,
                    ':note'      => $note !== '' ? mb_substr($note, 0, 255, 'UTF-8') : null,
                ]);
                $affectedCells++;
            }
        }

        $db->commit();

        if (function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        $firstFmt = date('d/m/Y', strtotime($targetDates[0]));
        $lastFmt  = date('d/m/Y', strtotime($targetDates[count($targetDates) - 1]));
        $roomCnt  = count($targetRoomIds);
        $dayCnt   = count($targetDates);
        $scopeTxt = $roomCnt > 1
            ? "{$roomCnt} loại phòng × {$dayCnt} ngày ({$affectedCells} ô giá)"
            : "{$dayCnt} ngày";

        return [
            'success'        => true,
            'http_status'    => 200,
            'affected_days'  => $affectedCells,
            'affected_rooms' => $roomCnt,
            'days_per_room'  => $dayCnt,
            'message'        => "Đã cập nhật giá phòng và ghi nhận lịch sử cho {$scopeTxt} ({$firstFmt} → {$lastFmt}).",
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return [
            'success'     => false,
            'http_status' => 500,
            'reason'      => 'db_error',
            'message'     => 'Không thể cập nhật giá phòng vào cơ sở dữ liệu.',
        ];
    }
}

/**
 * Truy vấn lịch sử giá kết hợp thuộc tính khách sạn/loại phòng để kiểm chứng khả năng
 * trích xuất dữ liệu phục vụ nghiên cứu Random Forest VNĐ trong tương lai.
 */
function extractPriceHistoryForResearch(PDO $db): array
{
    return $db->query("
        SELECT ls.Ma_Lich_Su, ls.Ma_Loai_Phong, lp.Ma_Khach_San,
               k.Ma_Tinh_Thanh, k.So_Sao, k.Loai_Hinh,
               lp.Dien_Tich_M2, lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da,
               ls.Ngay_Ap_Dung, ls.Loai_Ngay,
               ls.Gia_Niem_Yet_Sau, ls.Gia_Khuyen_Mai_Sau, ls.Gia_Thuc_Te_Sau,
               ls.Ma_Khuyen_Mai, ls.Thoi_Diem_Thay_Doi
        FROM   LICH_SU_GIA_PHONG ls
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = ls.Ma_Loai_Phong
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        ORDER  BY ls.Ma_Lich_Su ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Tính giá phòng nhiều đêm theo đúng lịch giá thực tế từng ngày trong GIA_PHONG.
 *
 * Quy tắc ưu tiên giá thống nhất (BC158):
 *  1. Kiểm tra tính hợp lệ mở bán của loại phòng & khách sạn (khi $requireActiveBookable = true:
 *     bắt buộc LOAI_PHONG.Trang_Thai = 'active' và KHACHSAN.Trang_Thai = 'active').
 *  2. Chỉ sử dụng bản ghi GIA_PHONG có Trang_Thai = 'active', Gia_Moi_Dem > 0 và nguồn hợp lệ
 *     (với khách sạn công khai An_Danh_Muc_Chinh = 0: loại trừ legacy_seed).
 *  3. Với mỗi đêm trong [checkin, checkout):
 *     - Ưu tiên giá riêng cấu hình đúng ngày đó (pricing_mode = 'explicit').
 *     - Nếu chưa có giá riêng đúng ngày, kế thừa giá nền hiệu lực gần nhất có Ngay_Ap_Dung <= đêm đó (pricing_mode = 'inherited').
 *     - Nếu không có cả giá riêng lẫn giá nền hợp lệ -> chặn đặt (missing_price_dates).
 *  4. Đơn giá mỗi đêm = Gia_Khuyen_Mai (nếu > 0 và < Gia_Moi_Dem), ngược lại Gia_Moi_Dem.
 *  5. Tổng tiền phòng = (∑ đơn giá từng đêm) × số phòng.
 */
function calculateMultiNightRoomPrice(
    PDO $db,
    int $roomTypeId,
    string $checkin,
    string $checkout,
    int $rooms = 1,
    bool $requireActiveBookable = true
): array {
    $emptyFail = static function (string $reason, string $msg, int $nights = 0, array $missingDates = [], array $breakdown = []): array {
        return [
            'ok'                   => false,
            'reason'               => $reason,
            'message'              => $msg,
            'missing_dates'        => $missingDates,
            'nightly_breakdown'    => $breakdown,
            'one_room_total'       => 0.0,
            'room_total'           => 0.0,
            'avg_nightly_price'    => 0.0,
            'nights'               => $nights,
            'used_inherited_price' => false,
        ];
    };

    if ($roomTypeId <= 0 || $rooms < 1) {
        return $emptyFail('invalid_params', 'Tham số loại phòng hoặc số phòng không hợp lệ.');
    }

    $stayDates = getStayDates($checkin, $checkout);
    if (empty($stayDates)) {
        return $emptyFail('invalid_stay_dates', 'Khoảng ngày nhận/trả phòng không hợp lệ.');
    }

    // Kiểm tra trạng thái hoạt động của loại phòng & khách sạn (chặn Case 6 Inactive & Case 7 Reference)
    $stMeta = $db->prepare("
        SELECT lp.Ma_Loai_Phong, lp.Trang_Thai AS LP_Trang_Thai,
               k.Ma_Khach_San, k.Trang_Thai AS KS_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        WHERE  lp.Ma_Loai_Phong = ?
        LIMIT  1
    ");
    $stMeta->execute([$roomTypeId]);
    $meta = $stMeta->fetch(PDO::FETCH_ASSOC);
    if (!$meta) {
        return $emptyFail('room_not_found', 'Không tìm thấy loại phòng.', count($stayDates));
    }
    if ($requireActiveBookable) {
        if ((string)$meta['LP_Trang_Thai'] !== 'active') {
            return $emptyFail('inactive_room_type', 'Loại phòng hiện ngừng kinh doanh hoặc đang chờ duyệt, không thể đặt phòng.', count($stayDates));
        }
        $ksStatus = (string)$meta['KS_Trang_Thai'];
        if ($ksStatus !== 'active') {
            $reason = ($ksStatus === 'reference') ? 'reference_hotel_not_bookable' : 'hotel_not_active';
            $msg    = ($ksStatus === 'reference')
                ? 'Khách sạn đang ở chế độ tham khảo (chỉ hỗ trợ gửi yêu cầu tư vấn), chưa mở đặt phòng trực tuyến.'
                : 'Khách sạn hiện ngừng kinh doanh hoặc đang chờ duyệt, không thể đặt phòng.';
            return $emptyFail($reason, $msg, count($stayDates));
        }
    }

    $maxStayDate  = max($stayDates);
    $isDemoHidden = ((int)$meta['An_Danh_Muc_Chinh'] === 1);
    $stmt = $db->prepare("
        SELECT gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai
        FROM   GIA_PHONG gp
        WHERE  gp.Ma_Loai_Phong = ?
          AND  gp.Trang_Thai    = 'active'
          AND  gp.Gia_Moi_Dem   > 0
          AND  gp.Ngay_Ap_Dung <= ?
          AND  (? = 1 OR COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
          AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE 'ai_%'
          AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE 'ml_%'
          AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE '%predict%'
          AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE '%forecast%'
        ORDER  BY gp.Ngay_Ap_Dung ASC
    ");
    $stmt->execute([$roomTypeId, $maxStayDate, $isDemoHidden ? 1 : 0]);
    $allRates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $missingDates  = [];
    $breakdown     = [];
    $oneRoomTotal  = 0.0;
    $usedInherited = false;
    $rateIdx       = 0;
    $rateCnt       = count($allRates);
    $lastRate      = null;

    foreach ($stayDates as $d) {
        while ($rateIdx < $rateCnt && $allRates[$rateIdx]['Ngay_Ap_Dung'] <= $d) {
            $lastRate = $allRates[$rateIdx];
            $rateIdx++;
        }
        if ($lastRate === null) {
            $missingDates[] = $d;
            continue;
        }

        $norm = normalizeRoomPriceRowValues($lastRate);
        if ($norm['actual'] <= 0) {
            $missingDates[] = $d;
            continue;
        }

        $isExplicit = ($lastRate['Ngay_Ap_Dung'] === $d);
        if (!$isExplicit) {
            $usedInherited = true;
        }

        $oneRoomTotal = round($oneRoomTotal + $norm['actual'], 2);
        $breakdown[] = [
            'ngay'                => $d,
            'loai_ngay'           => isWeekendStayDate($d) ? 'cuoi_tuan' : 'ngay_thuong',
            'gia_niem_yet'        => $norm['listed'],
            'gia_khuyen_mai'      => $norm['promo'],
            'co_khuyen_mai'       => $norm['has_promo'],
            'gia_thuc_te'         => $norm['actual'],
            'pricing_mode'        => $isExplicit ? 'explicit' : 'inherited',
            'effective_from_date' => (string)$lastRate['Ngay_Ap_Dung'],
        ];
    }

    if (!empty($missingDates)) {
        return $emptyFail(
            'missing_price_dates',
            'Loại phòng chưa có bảng giá hợp lệ cho các đêm: ' . implode(', ', $missingDates) . '. Không thể xác nhận đặt phòng.',
            count($stayDates),
            $missingDates,
            $breakdown
        );
    }

    $roomTotal = round($oneRoomTotal * $rooms, 2);
    $avgPrice  = round($oneRoomTotal / count($stayDates), 2);

    return [
        'ok'                   => true,
        'reason'               => 'ok',
        'message'              => 'Hợp lệ.',
        'missing_dates'        => [],
        'nightly_breakdown'    => $breakdown,
        'one_room_total'       => $oneRoomTotal,
        'room_total'           => $roomTotal,
        'avg_nightly_price'    => $avgPrice,
        'nights'               => count($stayDates),
        'used_inherited_price' => $usedInherited,
    ];
}

// ============================================================================
// [BC162] ROLLING FUTURE PRICING ENGINE (CONFIGURABLE 30..365 DAYS, DEFAULT 365)
// ============================================================================

/**
 * Chuẩn hóa ngày tham chiếu YYYY-MM-DD (mặc định live CURDATE()/date('Y-m-d'),
 * hỗ trợ tiêm reference_date thuần phần mềm cho kiểm thử dài hạn).
 */
function _boNormalizeRollingRefDate(?string $rawDate): ?string
{
    if ($rawDate === null || trim($rawDate) === '') {
        return function_exists('boToday') ? (string)boToday() : date('Y-m-d');
    }
    $s = trim($rawDate);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    if (!$dt || $dt->format('Y-m-d') !== $s) {
        return null;
    }
    return $s;
}

/**
 * Sinh danh sách ngày liên tiếp dài $horizonDays bắt đầu từ $startYmd (tối đa 365 ngày).
 */
function _boBuildRollingDateWindow(string $startYmd, int $horizonDays): array
{
    $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startYmd);
    if (!$dtStart || $dtStart->format('Y-m-d') !== $startYmd || $horizonDays < 1 || $horizonDays > 365) {
        return [];
    }
    $dates = [];
    for ($i = 0; $i < $horizonDays; $i++) {
        $dates[] = $dtStart->modify('+' . $i . ' days')->format('Y-m-d');
    }
    return $dates;
}

/**
 * Xác định và kiểm tra quyền/tài khoản thực hiện thao tác gia hạn cửa sổ lịch tương lai.
 */
function _boResolveRollingPricingActor(PDO $db, array $options, bool $requirePersistedUser = false): array
{
    $rawRole = trim((string)($options['actor_role'] ?? ($options['role'] ?? 'admin')));
    $role    = $rawRole !== '' ? strtolower($rawRole) : 'admin';
    $userId  = (int)($options['actor_user_id'] ?? ($options['user_id'] ?? 0));

    if (!in_array($role, ['admin', 'super_admin', 'hotel_admin', 'system_cron', 'cli'], true)) {
        return [
            'ok'          => false,
            'http_status' => 403,
            'reason'      => 'forbidden_role',
            'message'     => 'Tài khoản không có quyền gia hạn cửa sổ lịch giá tương lai (chỉ Admin Tổng hoặc Hotel Admin được phân công).',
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
                    'message'     => 'Không tìm thấy tài khoản quản trị viên hợp lệ để ghi nhật ký kiểm toán.',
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
 * Lập kế hoạch gia hạn cửa sổ lịch giá tương lai (dùng chung cho Preview & Execute).
 * Đảm bảo:
 *  - Chỉ xử lý hạng phòng công khai đang mở bán (KHACHSAN.Trang_Thai='active', An_Danh_Muc_Chinh=0,
 *    LOAI_PHONG.Trang_Thai='active', đối tác đã xác minh & được phép nhận booking).
 *  - Nguồn giá nền: bản ghi GIA_PHONG hợp lệ mới nhất <= reference_date không thuộc legacy_seed.
 *  - 0% phụ thu cuối tuần chưa phê duyệt (ngày thường & đêm cuối tuần T6–T7 dùng cùng mức giá nền).
 *  - Tuyệt đối KHÔNG ghi đè ngày đã có bản ghi GIA_PHONG.
 *  - Tuyệt đối KHÔNG kéo dài khuyến mãi đã hết hạn hoặc không hợp lệ (promo <= 0 / promo >= listed / KHUYENMAI hết hạn).
 */
function _boBuildRollingPricePlan(PDO $db, array $options, bool $lockForUpdate = false): array
{
    if (!function_exists('boEvaluateRoomRollingEligibility') && is_file(__DIR__ . '/inventory-functions.php')) {
        require_once __DIR__ . '/inventory-functions.php';
    }

    $horizonDays   = array_key_exists('horizon_days', $options) ? (int)$options['horizon_days'] : 365;
    $refDate       = _boNormalizeRollingRefDate(isset($options['reference_date']) ? (string)$options['reference_date'] : null);
    $guardsManifest = function_exists('_boGetRollingPolicyGuardsManifest') ? _boGetRollingPolicyGuardsManifest() : [];
    $maxRowsCheck  = function_exists('_boNormalizeRollingMaxRows')
        ? _boNormalizeRollingMaxRows($options)
        : ['ok' => true, 'value' => 3000, 'reason' => 'ok', 'message' => 'OK'];
    $maxRowsPerRun = $maxRowsCheck['ok'] ? (int)$maxRowsCheck['value'] : 3000;

    $makeError = static function (int $http, string $reason, string $msg) use ($horizonDays, $refDate, $guardsManifest, $maxRowsPerRun): array {
        return [
            'ok'                          => false,
            'success'                     => false,
            'http_status'                 => $http,
            'reason'                      => $reason,
            'message'                     => $msg,
            'dry_run'                     => true,
            'horizon_days'                => $horizonDays,
            'reference_date'              => $refDate,
            'horizon_start'               => $refDate,
            'horizon_end'                 => null,
            'max_rows_per_run'            => $maxRowsPerRun,
            'candidate_missing_rows'      => 0,
            'added'                       => 0,
            'deferred_by_max_rows'        => 0,
            'batch_limit_reached'         => false,
            'skipped_existing'            => 0,
            'skipped_ineligible'          => 0,
            'room_type_filter'            => [],
            'missing_room_type_ids'       => [],
            'weekend_surcharge_pct'       => 0,
            'expired_promotions_stripped' => 0,
            'policy_guards_enforced'      => $guardsManifest,
            'warnings'                    => [],
            'per_room'                    => [],
            'ineligible_rooms'            => [],
            '_insert_plan'                => [],
        ];
    };

    if ($horizonDays < 30 || $horizonDays > 365) {
        return $makeError(400, 'invalid_horizon_days', 'Cửa sổ gia hạn lịch giá phải nằm trong khoảng từ 30 đến 365 ngày.');
    }
    if ($refDate === null) {
        return $makeError(400, 'invalid_reference_date', 'Ngày tham chiếu không hợp lệ (yêu cầu định dạng YYYY-MM-DD).');
    }
    if (!$maxRowsCheck['ok']) {
        return $makeError(400, (string)$maxRowsCheck['reason'], (string)$maxRowsCheck['message']);
    }

    // [BC163 Guard 10] Chặn tuyệt đối mọi nỗ lực tiêm giá dự báo AI/ML làm giá bán
    $rawSrcTag = isset($options['source_tag']) ? trim((string)$options['source_tag']) : '';
    if (
        !empty($options['use_ai_price'])
        || array_key_exists('ai_predicted_price', $options)
        || array_key_exists('ml_predicted_price', $options)
        || ($rawSrcTag !== '' && function_exists('_boIsForbiddenRollingSource') && _boIsForbiddenRollingSource($rawSrcTag))
    ) {
        return $makeError(400, 'ai_predicted_price_forbidden', 'Chính sách hệ thống cấm tuyệt đối việc tiêm giá dự báo AI/ML hoặc legacy_seed làm giá bán tự động.');
    }

    $actor = _boResolveRollingPricingActor($db, $options, $lockForUpdate);
    if (!$actor['ok']) {
        return $makeError((int)$actor['http_status'], (string)$actor['reason'], (string)$actor['message']);
    }

    $dates = array_values(array_unique(_boBuildRollingDateWindow($refDate, $horizonDays)));
    if (empty($dates)) {
        return $makeError(400, 'invalid_date_window', 'Không thể tạo dải ngày cửa sổ gia hạn hợp lệ.');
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

    // RBAC nghiêm ngặt cho hotel_admin: chỉ được phép thao tác trong khách sạn/loại phòng được phân công
    $allowedRoomIdSet = null;
    if ($actor['role'] === 'hotel_admin') {
        if (!function_exists('getManageableRoomTypes') && is_file(__DIR__ . '/inventory-functions.php')) {
            require_once __DIR__ . '/inventory-functions.php';
        }
        $manageable = function_exists('getManageableRoomTypes')
            ? getManageableRoomTypes($db, (int)$actor['user_id'], 'hotel_admin')
            : [];
        $allowedHotelSet  = [];
        $allowedRoomIdSet = [];
        foreach ($manageable as $mr) {
            $allowedHotelSet[(int)$mr['Ma_Khach_San']]   = true;
            $allowedRoomIdSet[(int)$mr['Ma_Loai_Phong']] = true;
        }
        foreach ($filterHotelIds as $reqHid) {
            if (!isset($allowedHotelSet[$reqHid])) {
                return $makeError(403, 'not_hotel_owner', 'Bạn không có quyền gia hạn lịch giá cho khách sạn #' . $reqHid . ' (ngoài phạm vi phân công).');
            }
        }
        foreach ($filterRoomIds as $reqRid) {
            if (!isset($allowedRoomIdSet[$reqRid])) {
                return $makeError(403, 'not_hotel_owner', 'Bạn không có quyền gia hạn lịch giá cho loại phòng #' . $reqRid . ' (ngoài phạm vi phân công).');
            }
        }
    }

    // Truy vấn danh sách loại phòng ứng viên theo phạm vi bộ lọc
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
        // Mặc định toàn hệ thống: chỉ xét khách sạn thương mại công khai đang hoạt động (tuyệt đối không đụng khách sạn demo ẩn / tham khảo)
        $whereParts[] = "k.Trang_Thai = 'active' AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0";
    }

    $whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';
    $stRooms = $db->prepare("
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
    ");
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

    $stBasePromoCampaign = $db->prepare("
        SELECT ls.Ma_Khuyen_Mai, km.Ten_Khuyen_Mai, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc, km.Trang_Thai AS KM_Trang_Thai
        FROM   LICH_SU_GIA_PHONG ls
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = ls.Ma_Khuyen_Mai
        WHERE  ls.Ma_Loai_Phong = :rid
          AND  ls.Ngay_Ap_Dung  = :base_d
        ORDER  BY ls.Ma_Lich_Su DESC
        LIMIT  1
    ");

    // [BC163 Guard 2] Fallback tìm chiến dịch KHUYENMAI gần nhất đã tạo ra đúng mức Gia_Khuyen_Mai đó <= base_date
    // để ngăn kéo dài khuyến mãi đã hết hạn qua nhiều chu kỳ rolling liên tiếp
    $stFallbackPromoCampaign = $db->prepare("
        SELECT ls.Ma_Khuyen_Mai, km.Ten_Khuyen_Mai, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc, km.Trang_Thai AS KM_Trang_Thai
        FROM   LICH_SU_GIA_PHONG ls
        JOIN   KHUYENMAI km ON km.Ma_Khuyen_Mai = ls.Ma_Khuyen_Mai
        WHERE  ls.Ma_Loai_Phong      = :rid
          AND  ls.Ngay_Ap_Dung      <= :base_d
          AND  ls.Ma_Khuyen_Mai     IS NOT NULL
          AND  ls.Gia_Khuyen_Mai_Sau = :promo_val
        ORDER  BY ls.Ngay_Ap_Dung DESC, ls.Ma_Lich_Su DESC
        LIMIT  1
    ");

    $existSql = "
        SELECT Ngay_Ap_Dung
        FROM   GIA_PHONG
        WHERE  Ma_Loai_Phong = :rid
          AND  Ngay_Ap_Dung BETWEEN :sd AND :ed
        ORDER  BY Ngay_Ap_Dung ASC
    ";
    if ($lockForUpdate && $db->inTransaction()) {
        $existSql .= ' FOR UPDATE';
    }
    $stExist = $db->prepare($existSql);

    $stMax = $db->prepare("
        SELECT MAX(Ngay_Ap_Dung)
        FROM   GIA_PHONG
        WHERE  Ma_Loai_Phong = :rid
          AND  Trang_Thai    = 'active'
          AND  Gia_Moi_Dem   > 0
          AND  COALESCE(Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
          AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE 'ai_%'
          AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE 'ml_%'
          AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE '%predict%'
          AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE '%forecast%'
    ");

    $stripAllPromos  = !empty($options['strip_all_promotions']);
    $promoValidUntil = isset($options['promo_valid_until']) ? _boNormalizeRollingRefDate((string)$options['promo_valid_until']) : null;

    $perRoom                  = [];
    $ineligibleRooms          = [];
    $allWarnings              = [];
    $insertPlan               = [];
    $totalAdded               = 0;
    $totalCandidateMissing    = 0;
    $totalDeferredByLimit     = 0;
    $remainingRowBudget       = $maxRowsPerRun;
    $batchLimitReached        = false;
    $totalSkippedExisting     = 0;
    $totalSkippedIneligible   = 0;
    $totalExpiredStripped     = 0;

    if (!empty($missingRoomTypeIds)) {
        $allWarnings[] = [
            'code'                  => 'requested_room_types_not_found',
            'engine'                => 'pricing',
            'missing_room_type_ids' => $missingRoomTypeIds,
            'message'               => 'Các mã loại phòng sau không tồn tại hoặc ngoài phạm vi: ' . implode(', ', $missingRoomTypeIds) . '.',
        ];
    }

    $dtRef = DateTimeImmutable::createFromFormat('!Y-m-d', $refDate);

    foreach ($candidateRooms as $rm) {
        $rid   = (int)$rm['Ma_Loai_Phong'];
        $hid   = (int)$rm['Ma_Khach_San'];
        $rName = (string)$rm['Ten_Loai_Phong'];
        $hName = (string)$rm['Ten_Khach_San'];

        $elig = boEvaluateRoomRollingEligibility($db, $rm, array_merge($options, [
            'reference_date'           => $refDate,
            'require_valid_base_price' => true,
        ]));

        if (!$elig['eligible'] || empty($elig['_base_price_row'])) {
            $totalSkippedIneligible++;
            $reasonCode = $elig['ineligible_reason'] ?? 'missing_valid_base_rate';
            $ineligibleRooms[] = [
                'room_type_id'      => $rid,
                'hotel_id'          => $hid,
                'hotel_name'        => $hName,
                'room_name'         => $rName,
                'physical_rooms'    => (int)($rm['So_Luong_Phong'] ?? 0),
                'eligible'          => false,
                'ineligible_reason' => $reasonCode,
                'ineligible_label'  => $elig['ineligible_label'] ?? (function_exists('_boGetRollingIneligibleLabel') ? _boGetRollingIneligibleLabel($reasonCode) : $reasonCode),
                'reason'            => $reasonCode,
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

        $baseRow  = $elig['_base_price_row'];
        $normBase = normalizeRoomPriceRowValues($baseRow);
        if ($normBase['listed'] <= 0) {
            $totalSkippedIneligible++;
            $ineligibleRooms[] = [
                'room_type_id'      => $rid,
                'hotel_id'          => $hid,
                'hotel_name'        => $hName,
                'room_name'         => $rName,
                'physical_rooms'    => (int)($rm['So_Luong_Phong'] ?? 0),
                'eligible'          => false,
                'ineligible_reason' => 'invalid_base_rate',
                'ineligible_label'  => function_exists('_boGetRollingIneligibleLabel') ? _boGetRollingIneligibleLabel('invalid_base_rate') : 'invalid_base_rate',
                'reason'            => 'invalid_base_rate',
                'policy_checks'     => $elig['checks'],
                'policy_metrics'    => $elig['metrics'],
            ];
            continue;
        }

        $baseDate   = (string)$baseRow['Ngay_Ap_Dung'];
        $baseListed = $normBase['listed'];
        $basePromo  = $stripAllPromos ? null : $normBase['promo'];

        // [BC163 Guard 2] Kiểm tra ràng buộc chương trình khuyến mãi của dòng giá nền (tuyệt đối không kéo dài KM hết hạn)
        $stBasePromoCampaign->execute([':rid' => $rid, ':base_d' => $baseDate]);
        $kmBind = $stBasePromoCampaign->fetch(PDO::FETCH_ASSOC) ?: null;
        if (($kmBind === null || empty($kmBind['Ma_Khuyen_Mai'])) && $basePromo !== null) {
            $stFallbackPromoCampaign->execute([
                ':rid'       => $rid,
                ':base_d'    => $baseDate,
                ':promo_val' => $basePromo,
            ]);
            $fallbackKm = $stFallbackPromoCampaign->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($fallbackKm) {
                $kmBind = $fallbackKm;
            }
        }
        $boundKmId     = ($kmBind && !empty($kmBind['Ma_Khuyen_Mai'])) ? (int)$kmBind['Ma_Khuyen_Mai'] : null;
        $boundKmStatus = ($kmBind && isset($kmBind['KM_Trang_Thai'])) ? (string)$kmBind['KM_Trang_Thai'] : null;
        $boundKmStart  = ($kmBind && !empty($kmBind['Ngay_Bat_Dau'])) ? (string)$kmBind['Ngay_Bat_Dau'] : null;
        $boundKmEnd    = ($kmBind && !empty($kmBind['Ngay_Ket_Thuc'])) ? (string)$kmBind['Ngay_Ket_Thuc'] : null;

        // Lấy các ngày đã có bản ghi trong cửa sổ [horizonStart, horizonEnd] (KHÔNG bao giờ ghi đè — Guard 1)
        $stExist->execute([':rid' => $rid, ':sd' => $horizonStart, ':ed' => $horizonEnd]);
        $existingDates = [];
        foreach ($stExist->fetchAll(PDO::FETCH_COLUMN) as $ed) {
            $existingDates[(string)$ed] = true;
        }

        $stMax->execute([':rid' => $rid]);
        $curMaxDate = $stMax->fetchColumn() ?: null;
        $remDaysBefore = 0;
        if ($curMaxDate !== null && $curMaxDate >= $refDate) {
            $dtMax = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$curMaxDate);
            if ($dtMax && $dtRef) {
                $remDaysBefore = (int)$dtRef->diff($dtMax)->days + 1;
            }
        }

        $roomToAdd        = [];
        $roomSkippedExist = 0;
        $roomExpiredStrip = 0;

        foreach ($dates as $d) {
            if (isset($existingDates[$d])) {
                $roomSkippedExist++;
                continue;
            }

            $rowPromo         = $basePromo;
            $rowBoundKmId     = ($rowPromo !== null) ? $boundKmId : null;
            $strippedThisDate = false;
            if ($rowPromo !== null && $boundKmId !== null) {
                $kmInvalidOnDate = ($boundKmStatus !== 'active')
                    || ($boundKmEnd !== null && $d > $boundKmEnd)
                    || ($boundKmStart !== null && $d < $boundKmStart);
                if ($kmInvalidOnDate) {
                    $rowPromo         = null;
                    $rowBoundKmId     = null;
                    $strippedThisDate = true;
                    $roomExpiredStrip++;
                }
            }
            if ($rowPromo !== null && $promoValidUntil !== null && $d > $promoValidUntil) {
                $rowPromo         = null;
                $rowBoundKmId     = null;
                $strippedThisDate = true;
                $roomExpiredStrip++;
            }

            $rowActual = ($rowPromo !== null && $rowPromo > 0 && $rowPromo < $baseListed)
                ? $rowPromo
                : $baseListed;

            $roomToAdd[] = [
                'date'                 => $d,
                'listed'               => $baseListed,
                'promo'                => $rowPromo,
                'actual'               => $rowActual,
                'bound_km_id'          => $rowBoundKmId,
                'loai_ngay'            => isWeekendStayDate($d) ? 'cuoi_tuan' : 'ngay_thuong',
                'expired_promo_strip'  => $strippedThisDate,
            ];
        }

        $roomCandidateMissing = count($roomToAdd);
        $totalCandidateMissing += $roomCandidateMissing;

        $allowedForRoom = min($roomCandidateMissing, $remainingRowBudget);
        $roomDeferred   = $roomCandidateMissing - $allowedForRoom;
        if ($roomDeferred > 0) {
            $roomToAdd         = array_slice($roomToAdd, 0, $allowedForRoom);
            $batchLimitReached = true;
            $totalDeferredByLimit += $roomDeferred;
            // Tính lại chính xác số dòng bỏ KM hết hạn trên tập dòng thực sự được lập kế hoạch
            $roomExpiredStrip = 0;
            foreach ($roomToAdd as $plannedRow) {
                if (!empty($plannedRow['expired_promo_strip'])) {
                    $roomExpiredStrip++;
                }
            }
        }

        $addCnt = count($roomToAdd);
        $remainingRowBudget   -= $addCnt;
        $totalAdded           += $addCnt;
        $totalSkippedExisting += $roomSkippedExist;
        $totalExpiredStripped += $roomExpiredStrip;

        $firstNew = $addCnt > 0 ? $roomToAdd[0]['date'] : null;
        $lastNew  = $addCnt > 0 ? $roomToAdd[$addCnt - 1]['date'] : null;
        $newMax   = $curMaxDate;
        if ($lastNew !== null && ($newMax === null || $lastNew > $newMax)) {
            $newMax = $lastNew;
        }

        $perRoom[] = [
            'room_type_id'                => $rid,
            'hotel_id'                    => $hid,
            'hotel_name'                  => $hName,
            'room_name'                   => $rName,
            'eligible'                    => true,
            'ineligible_reason'           => null,
            'ineligible_label'            => null,
            'policy_checks'               => $elig['checks'],
            'policy_warnings'             => $elig['warnings'],
            'physical_rooms'              => (int)($rm['So_Luong_Phong'] ?? 0),
            'base_rate_date'              => $baseDate,
            'base_rate_source'            => (string)($baseRow['Nguon_Cap_Nhat'] ?? ''),
            'base_listed_price'           => $baseListed,
            'base_promo_price'            => $basePromo,
            'base_effective_price'        => $basePromo !== null ? $basePromo : $baseListed,
            'base_promo_campaign_id'      => $boundKmId,
            'weekend_surcharge_pct'       => 0,
            'expired_promotions_stripped' => $roomExpiredStrip,
            'current_max_date'            => $curMaxDate,
            'remaining_days_before'       => $remDaysBefore,
            'candidate_missing'           => $roomCandidateMissing,
            'added'                       => $addCnt,
            'would_add'                   => $addCnt,
            'deferred_by_max_rows'        => $roomDeferred,
            'skipped_existing'            => $roomSkippedExist,
            'first_new_date'              => $firstNew,
            'last_new_date'               => $lastNew,
            'new_max_date'                => $newMax,
        ];

        if ($addCnt > 0) {
            $insertPlan[$rid] = [
                'base_date' => $baseDate,
                'rows'      => $roomToAdd,
            ];
        }
    }

    if ($batchLimitReached) {
        $allWarnings[] = [
            'code'             => 'max_rows_per_run_reached',
            'engine'           => 'pricing',
            'max_rows_per_run' => $maxRowsPerRun,
            'planned_rows'     => $totalAdded,
            'deferred_rows'    => $totalDeferredByLimit,
            'message'          => "Đạt giới hạn an toàn {$maxRowsPerRun} dòng giá/lượt: xử lý {$totalAdded} dòng và chuyển {$totalDeferredByLimit} dòng còn lại sang lượt chạy kế tiếp.",
        ];
    }

    $msg = sprintf(
        'Xem trước gia hạn lịch giá %d ngày (%s → %s): sẽ thêm %d dòng mới (giới hạn %d dòng/lượt, hoãn %d dòng), giữ nguyên %d dòng đã tồn tại, bỏ qua %d hạng phòng không đủ điều kiện (0%% phụ thu cuối tuần).',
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
        'ok'                          => true,
        'success'                     => true,
        'http_status'                 => 200,
        'reason'                      => 'ok',
        'message'                     => $msg,
        'dry_run'                     => true,
        'horizon_days'                => $horizonDays,
        'reference_date'              => $refDate,
        'horizon_start'               => $horizonStart,
        'horizon_end'                 => $horizonEnd,
        'max_rows_per_run'            => $maxRowsPerRun,
        'candidate_missing_rows'      => $totalCandidateMissing,
        'added'                       => $totalAdded,
        'deferred_by_max_rows'        => $totalDeferredByLimit,
        'batch_limit_reached'         => $batchLimitReached,
        'skipped_existing'            => $totalSkippedExisting,
        'skipped_ineligible'          => $totalSkippedIneligible,
        'room_type_filter'            => $filterRoomIds,
        'missing_room_type_ids'       => $missingRoomTypeIds,
        'weekend_surcharge_pct'       => 0,
        'expired_promotions_stripped' => $totalExpiredStripped,
        'policy_guards_enforced'      => $guardsManifest,
        'warnings'                    => $allWarnings,
        'per_room'                    => $perRoom,
        'ineligible_rooms'            => $ineligibleRooms,
        '_actor'                      => $actor,
        '_insert_plan'                => $insertPlan,
    ];
}

/**
 * [BC162] Xem trước (chỉ đọc, 0 ghi DB) kế hoạch gia hạn cửa sổ lịch giá tương lai (mặc định 365 ngày).
 */
function previewRollingPriceExtension(PDO $db, array $options = []): array
{
    $plan = _boBuildRollingPricePlan($db, $options, false);
    unset($plan['_actor'], $plan['_insert_plan']);
    $plan['dry_run'] = true;
    return $plan;
}

/**
 * [BC162] Thực thi gia hạn cửa sổ lịch giá tương lai nguyên tử (atomic TX + LICH_SU_GIA_PHONG [BC162-ROLLING]).
 * Bảo toàn 100% giá tương lai đã cấu hình (0 ghi đè, 0 trùng lặp, 0% phụ thu cuối tuần, không kéo dài KM hết hạn).
 */
function executeRollingPriceExtension(PDO $db, array $options = []): array
{
    $ownTx = !$db->inTransaction();
    try {
        if ($ownTx) {
            $db->beginTransaction();
        }

        $plan = _boBuildRollingPricePlan($db, $options, true);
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
        if (function_exists('_boIsForbiddenRollingSource') ? _boIsForbiddenRollingSource($sourceTag) : ($sourceTag === '' || $sourceTag === 'legacy_seed')) {
            $sourceTag = 'rolling_calendar';
        }
        $customNote = trim((string)($options['note'] ?? ''));

        $stInsertPrice = $db->prepare("
            INSERT INTO GIA_PHONG (
                Ma_Loai_Phong, Ngay_Ap_Dung, Gia_Moi_Dem, Gia_Khuyen_Mai,
                Trang_Thai, Nguon_Cap_Nhat, Nguoi_Cap_Nhat, Thoi_Gian_Cap_Nhat
            )
            SELECT :rid, :d, :listed, :promo, 'active', :src, :uid, NOW()
            FROM   DUAL
            WHERE  NOT EXISTS (
                SELECT 1
                FROM   GIA_PHONG ex
                WHERE  ex.Ma_Loai_Phong = :rid_chk
                  AND  ex.Ngay_Ap_Dung  = :d_chk
            )
        ");

        $stInsertHistory = $db->prepare("
            INSERT INTO LICH_SU_GIA_PHONG (
                Ma_Loai_Phong, Ngay_Ap_Dung,
                Gia_Niem_Yet_Truoc, Gia_Khuyen_Mai_Truoc, Gia_Thuc_Te_Truoc,
                Gia_Niem_Yet_Sau, Gia_Khuyen_Mai_Sau, Gia_Thuc_Te_Sau,
                Loai_Ngay, Ma_Khuyen_Mai, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :d,
                NULL, NULL, NULL,
                :l_post, :p_post, :a_post,
                :loai_ngay, :km_id, :uid, :role, :note
            )
        ");

        $actualAddedByRoom = [];
        $actualSkipExtra   = [];
        $totalInserted     = 0;
        $totalAuditLogged  = 0;
        $maxRowsPerRun     = (int)($plan['max_rows_per_run'] ?? 3000);

        foreach ($insertPlan as $rid => $bundle) {
            if ($totalInserted >= $maxRowsPerRun) {
                break;
            }
            $rid      = (int)$rid;
            $baseDate = (string)$bundle['base_date'];
            $actualAddedByRoom[$rid] = 0;
            $actualSkipExtra[$rid]   = 0;

            foreach ($bundle['rows'] as $row) {
                if ($totalInserted >= $maxRowsPerRun) {
                    break 2;
                }
                $stInsertPrice->execute([
                    ':rid'     => $rid,
                    ':d'       => $row['date'],
                    ':listed'  => $row['listed'],
                    ':promo'   => $row['promo'],
                    ':src'     => $sourceTag,
                    ':uid'     => $actorUserId,
                    ':rid_chk' => $rid,
                    ':d_chk'   => $row['date'],
                ]);

                if ($stInsertPrice->rowCount() > 0) {
                    $noteStr = '[BC164-ROLLING] Gia hạn cửa sổ lịch giá ' . (int)$plan['horizon_days']
                        . ' ngày (' . $plan['horizon_start'] . '..' . $plan['horizon_end'] . ') từ giá nền ' . $baseDate
                        . ' (0% phụ thu cuối tuần)';
                    if (!empty($row['expired_promo_strip'])) {
                        $noteStr .= ' [bỏ KM hết hạn]';
                    }
                    if ($customNote !== '') {
                        $noteStr .= ' | ' . $customNote;
                    }

                    $stInsertHistory->execute([
                        ':rid'       => $rid,
                        ':d'         => $row['date'],
                        ':l_post'    => $row['listed'],
                        ':p_post'    => $row['promo'],
                        ':a_post'    => $row['actual'],
                        ':loai_ngay' => $row['loai_ngay'],
                        ':km_id'     => $row['bound_km_id'] ?? null,
                        ':uid'       => $actorUserId,
                        ':role'      => $actorRole,
                        ':note'      => mb_substr($noteStr, 0, 255, 'UTF-8'),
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
            'Đã gia hạn cửa sổ lịch giá %d ngày (%s → %s): thêm mới %d dòng, giữ nguyên %d dòng đã có, ghi %d bản ghi nhật ký kiểm toán.',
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
        error_log('[rolling-price] executeRollingPriceExtension error: ' . $e->getMessage());
        return [
            'ok'                          => false,
            'success'                     => false,
            'http_status'                 => 500,
            'reason'                      => 'db_error',
            'message'                     => 'Không thể gia hạn cửa sổ lịch giá tương lai vào cơ sở dữ liệu.',
            'dry_run'                     => false,
            'horizon_days'                => (int)($options['horizon_days'] ?? 365),
            'reference_date'              => _boNormalizeRollingRefDate(isset($options['reference_date']) ? (string)$options['reference_date'] : null),
            'horizon_start'               => null,
            'horizon_end'                 => null,
            'added'                       => 0,
            'skipped_existing'            => 0,
            'skipped_ineligible'          => 0,
            'audit_rows_logged'           => 0,
            'weekend_surcharge_pct'       => 0,
            'expired_promotions_stripped' => 0,
            'per_room'                    => [],
            'ineligible_rooms'            => [],
        ];
    }
}
