<?php
/**
 * includes/multiroom-booking-functions.php
 * [BC173 Stage 2B — WR-BOOK-002 & WR-BOOK-007]
 * Shared Multi-Room-Type Booking, Pricing, Guest Allocation, Deadlock-Free Sorted Lock,
 * Hotel Tax Resolution, and Auto-Apply Promotion Helpers.
 *
 * Frozen Contracts Exported:
 *  - boParseBookingRoomItems(array $source): array
 *  - boValidateAndPriceMultiRoomItems(PDO $db, int $hotelId, array $roomItems, string $checkin, string $checkout, int $guests, int $children): array
 *  - boAllocateGuestsAcrossRooms(array $roomLines, int $totalAdults, int $totalChildren): array
 *  - boLockPhongTonRowsSorted(PDO $db, array $roomItemsSortedAsc, string $checkin, string $checkout, bool $includeCheckoutDay = false): array
 *  - boFormatBookingRoomsSummary(array $roomLines): string
 *
 * Strictly zero BOM. PHP 8.x compatible. Direct HTTP access blocked (403).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('403 Forbidden');
}

if (!function_exists('boValidateStayDateRange') && is_file(__DIR__ . '/datetime-functions.php')) {
    require_once __DIR__ . '/datetime-functions.php';
}
if (!function_exists('checkRoomAvailability') && is_file(__DIR__ . '/inventory-functions.php')) {
    require_once __DIR__ . '/inventory-functions.php';
}
if (!function_exists('calculateMultiNightRoomPrice') && is_file(__DIR__ . '/price-functions.php')) {
    require_once __DIR__ . '/price-functions.php';
}
if (!function_exists('validateAndCalculateCoupon') && is_file(__DIR__ . '/coupon-functions.php')) {
    require_once __DIR__ . '/coupon-functions.php';
}

/**
 * Parse room selection from GET/POST supporting BOTH:
 *  1) Multi-room array: `items[room_type_id] = qty`
 *  2) JSON cart string: `cartJson` / `cart_json` / `items_json`
 *     (object map `{"1":1,"2":2}` or list `[{"room_type_id":1,"qty":1}, ...]`)
 *  3) Legacy single-room fallback: `room_id` + `rooms` (100% backward compatible)
 *
 * ALWAYS returns `[int $roomTypeId => int $qty]` sorted by `Ma_Loai_Phong ASC`.
 * Limits: max 10 distinct room types per order, max 20 total rooms per order.
 *
 * @param array<string, mixed> $source
 * @return array<int, int>
 */
function boParseBookingRoomItems(array $source): array
{
    $items = [];
    $parsedFromMulti = false;

    // 1) Multi-room array items[room_type_id] => qty
    if (isset($source['items']) && is_array($source['items']) && !empty($source['items'])) {
        foreach ($source['items'] as $rawRid => $rawQty) {
            if (is_array($rawQty)) {
                $rid = (int)($rawQty['room_type_id'] ?? $rawQty['ma_loai_phong'] ?? $rawRid);
                $qty = (int)($rawQty['qty'] ?? $rawQty['so_luong'] ?? $rawQty['rooms'] ?? 0);
            } else {
                $rid = (int)$rawRid;
                $qty = is_numeric($rawQty) ? (int)$rawQty : 0;
            }
            if ($rid > 0 && $qty > 0) {
                $items[$rid] = ($items[$rid] ?? 0) + $qty;
                $parsedFromMulti = true;
            }
        }
    }

    // 2) JSON cart (cartJson / cart_json / items_json)
    if (!$parsedFromMulti) {
        $rawJson = '';
        foreach (['cartJson', 'cart_json', 'items_json'] as $jKey) {
            if (isset($source[$jKey]) && is_string($source[$jKey]) && trim($source[$jKey]) !== '') {
                $rawJson = trim($source[$jKey]);
                break;
            }
        }
        if ($rawJson !== '') {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                $entries = isset($decoded['items']) && is_array($decoded['items']) ? $decoded['items'] : $decoded;
                foreach ($entries as $k => $v) {
                    if (is_array($v)) {
                        $rid = (int)($v['room_type_id'] ?? $v['ma_loai_phong'] ?? $v['room_id'] ?? $v['id'] ?? 0);
                        $qty = (int)($v['qty'] ?? $v['quantity'] ?? $v['so_luong'] ?? $v['rooms'] ?? 0);
                    } else {
                        $rid = is_numeric($k) ? (int)$k : 0;
                        $qty = is_numeric($v) ? (int)$v : 0;
                    }
                    if ($rid > 0 && $qty > 0) {
                        $items[$rid] = ($items[$rid] ?? 0) + $qty;
                        $parsedFromMulti = true;
                    }
                }
            }
        }
    }

    // 3) Legacy single-room fallback: room_id + rooms
    if (!$parsedFromMulti && empty($items)) {
        $legacyRoomId = isset($source['room_id']) && is_numeric($source['room_id']) ? (int)$source['room_id'] : 0;
        if ($legacyRoomId > 0) {
            $legacyRooms = isset($source['rooms']) && is_numeric($source['rooms']) ? (int)$source['rooms'] : 1;
            $items[$legacyRoomId] = max(1, min(20, $legacyRooms));
        }
    }

    if (empty($items)) {
        return [];
    }

    // ALWAYS sort ascending by Ma_Loai_Phong for deterministic locking & display
    ksort($items, SORT_NUMERIC);

    $isMultiType = (count($items) > 1);
    $maxPerType  = $isMultiType ? 10 : 20;
    $maxTypes    = 10;
    $maxTotal    = 20;

    $normalized = [];
    $runningTotal = 0;
    foreach ($items as $rid => $qty) {
        if (count($normalized) >= $maxTypes) {
            break;
        }
        $ridInt = (int)$rid;
        $clamped = max(1, min($maxPerType, (int)$qty));
        $remainingBudget = $maxTotal - $runningTotal;
        if ($remainingBudget <= 0) {
            break;
        }
        if ($clamped > $remainingBudget) {
            $clamped = $remainingBudget;
        }
        $normalized[$ridInt] = $clamped;
        $runningTotal += $clamped;
    }

    ksort($normalized, SORT_NUMERIC);
    return $normalized;
}

/**
 * Resolve hotel's real VAT & Service Fee rate from LIVE MariaDB DOITAC (never hardcode 10%).
 *
 * @return array{vat_pct: float, service_fee_pct: float, total_pct: float, label: string}
 */
function boGetHotelTaxFeeRate(PDO $db, int $hotelId): array
{
    $vatPct = 10.0;
    $feePct = 0.0;
    if ($hotelId > 0) {
        try {
            $st = $db->prepare("
                SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) AS vat_pct,
                       COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00) AS fee_pct
                FROM   KHACHSAN ks
                LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
                WHERE  ks.Ma_Khach_San = :hid
                LIMIT  1
            ");
            $st->execute([':hid' => $hotelId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $vatPct = max(0.0, min(50.0, (float)($row['vat_pct'] ?? 10.0)));
                $feePct = max(0.0, min(50.0, (float)($row['fee_pct'] ?? 0.0)));
            }
        } catch (Throwable $e) {
            $vatPct = 10.0;
            $feePct = 0.0;
        }
    }
    $totalPct = max(0.0, min(50.0, round($vatPct + $feePct, 2)));
    $label = rtrim(rtrim(number_format($totalPct, 2, '.', ''), '0'), '.');
    return [
        'vat_pct'         => $vatPct,
        'service_fee_pct' => $feePct,
        'total_pct'       => $totalPct,
        'label'           => $label,
    ];
}

/**
 * Deterministic greedy guest allocation across booked room lines (sorted by Ma_Loai_Phong ASC).
 * Guarantees SUM(so_nguoi_lon) === $totalAdults and SUM(so_tre_em) === $totalChildren
 * whenever combined room capacity suffices.
 *
 * @param array<int, array<string, mixed>> $roomLines
 * @return array<int, array<string, mixed>>
 */
function boAllocateGuestsAcrossRooms(array $roomLines, int $totalAdults, int $totalChildren): array
{
    if (empty($roomLines)) {
        return [];
    }

    $lines = array_values($roomLines);
    usort($lines, static function (array $a, array $b): int {
        $ra = (int)($a['ma_loai_phong'] ?? $a['Ma_Loai_Phong'] ?? 0);
        $rb = (int)($b['ma_loai_phong'] ?? $b['Ma_Loai_Phong'] ?? 0);
        return $ra <=> $rb;
    });

    $remAdults   = max(0, $totalAdults);
    $remChildren = max(0, $totalChildren);
    $lineCount   = count($lines);

    $allocAdults   = array_fill(0, $lineCount, 0);
    $allocChildren = array_fill(0, $lineCount, 0);
    $lineMaxAdults = [];
    $lineMaxChild  = [];

    foreach ($lines as $idx => $line) {
        $qty   = max(1, (int)($line['so_luong_phong'] ?? $line['So_Luong_Phong'] ?? $line['qty'] ?? 1));
        $maxA  = max(1, (int)($line['max_adults_per_room'] ?? $line['So_Nguoi_Lon_Toi_Da'] ?? 2));
        $rawC  = $line['max_children_per_room'] ?? $line['So_Tre_Em_Toi_Da'] ?? 0;
        $maxC  = ($rawC === null || $rawC === '') ? 0 : max(0, (int)$rawC);
        $lineMaxAdults[$idx] = $maxA * $qty;
        $lineMaxChild[$idx]  = $maxC * $qty;
    }

    // Pass 1: Guarantee at least 1 adult per room line if totalAdults >= count(roomLines)
    if ($remAdults >= $lineCount) {
        for ($i = 0; $i < $lineCount && $remAdults > 0; $i++) {
            if ($lineMaxAdults[$i] >= 1) {
                $allocAdults[$i] = 1;
                $remAdults--;
            }
        }
    }

    // Pass 2: Fill remaining adults up to lineMaxAdults in Ma_Loai_Phong ASC order
    for ($i = 0; $i < $lineCount && $remAdults > 0; $i++) {
        $capLeft = max(0, $lineMaxAdults[$i] - $allocAdults[$i]);
        if ($capLeft > 0) {
            $take = min($remAdults, $capLeft);
            $allocAdults[$i] += $take;
            $remAdults -= $take;
        }
    }

    // Children: Fill up to lineMaxChildren in Ma_Loai_Phong ASC order
    for ($i = 0; $i < $lineCount && $remChildren > 0; $i++) {
        $capLeft = max(0, $lineMaxChild[$i] - $allocChildren[$i]);
        if ($capLeft > 0) {
            $take = min($remChildren, $capLeft);
            $allocChildren[$i] += $take;
            $remChildren -= $take;
        }
    }

    foreach ($lines as $idx => &$line) {
        $line['so_nguoi_lon'] = $allocAdults[$idx];
        $line['so_tre_em']    = $allocChildren[$idx];
        $line['So_Nguoi_Lon'] = $allocAdults[$idx];
        $line['So_Tre_Em']    = $allocChildren[$idx];
    }
    unset($line);

    return $lines;
}

/**
 * Format human-readable multi-room summary (e.g. "Phòng Superior Twin ×1, Phòng Deluxe Double ×2").
 *
 * @param array<int, array<string, mixed>> $roomLines
 */
function boFormatBookingRoomsSummary(array $roomLines): string
{
    if (empty($roomLines)) {
        return '';
    }
    $parts = [];
    foreach ($roomLines as $line) {
        $name = trim((string)($line['ten_loai_phong'] ?? $line['Ten_Loai_Phong'] ?? 'Loại phòng'));
        $qty  = max(1, (int)($line['so_luong_phong'] ?? $line['So_Luong_Phong'] ?? $line['qty'] ?? 1));
        $parts[] = $name . ' ×' . $qty;
    }
    return implode(', ', $parts);
}

/**
 * Deadlock-free single-pass sorted row lock on PHONG_TON across ALL room types & stay nights
 * (+ optional checkout day for Late Checkout #96 turnover check) in strict ascending order:
 *   ORDER BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE.
 *
 * @param array<int, int> $roomItemsSortedAsc [Ma_Loai_Phong => qty]
 * @return array<string, mixed>
 */
function boLockPhongTonRowsSorted(
    PDO $db,
    array $roomItemsSortedAsc,
    string $checkin,
    string $checkout,
    bool $includeCheckoutDay = false
): array {
    $cleanIds = [];
    foreach ($roomItemsSortedAsc as $rid => $qty) {
        $ridInt = (int)$rid;
        $qtyInt = (int)$qty;
        if ($ridInt > 0 && $qtyInt > 0) {
            $cleanIds[$ridInt] = $ridInt;
        }
    }
    ksort($cleanIds, SORT_NUMERIC);
    $sortedRoomIds = array_values($cleanIds);

    $base = [
        'ok'                   => false,
        'locked'               => false,
        'room_type_ids'        => $sortedRoomIds,
        'checkin'              => $checkin,
        'checkout'             => $checkout,
        'co_bound'             => $checkout,
        'include_checkout_day' => $includeCheckoutDay,
        'locked_count'         => 0,
        'rows'                 => [],
        'by_room_and_date'     => [],
    ];

    if (
        empty($sortedRoomIds)
        || !validateStrictYmdDate($checkin)
        || !validateStrictYmdDate($checkout)
        || $checkout <= $checkin
    ) {
        return $base;
    }

    $coBound = $includeCheckoutDay
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $checkout)->modify('+1 day')->format('Y-m-d')
        : $checkout;

    $params = [
        ':ci'       => $checkin,
        ':co_bound' => $coBound,
    ];
    $ph = [];
    foreach ($sortedRoomIds as $idx => $rid) {
        $k = ':r' . $idx;
        $ph[] = $k;
        $params[$k] = $rid;
    }

    $inTx    = $db->inTransaction();
    $lockSql = $inTx ? ' FOR UPDATE' : '';

    $sql = "
        SELECT Ma_Phong_Ton,
               Ma_Loai_Phong,
               Ngay_Luu_Tru,
               Tong_So_Phong,
               So_Phong_Da_Dat,
               COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
               COALESCE(So_Phong_Giu_Cho, 0) AS So_Phong_Giu_Cho,
               COALESCE(So_Phong_Da_Xac_Nhan, 0) AS So_Phong_Da_Xac_Nhan,
               So_Phong_Con_Trong,
               Dung_Ban
        FROM   PHONG_TON
        WHERE  Ma_Loai_Phong IN (" . implode(', ', $ph) . ")
          AND  Ngay_Luu_Tru >= :ci
          AND  Ngay_Luu_Tru  < :co_bound
        ORDER  BY Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC{$lockSql}
    ";

    $st = $db->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $byRoomDate = [];
    foreach ($rows as $row) {
        $rid = (int)$row['Ma_Loai_Phong'];
        $d   = (string)$row['Ngay_Luu_Tru'];
        $byRoomDate[$rid][$d] = $row;
    }

    $base['ok']               = true;
    $base['locked']           = $inTx;
    $base['co_bound']         = $coBound;
    $base['locked_count']     = count($rows);
    $base['rows']             = $rows;
    $base['by_room_and_date'] = $byRoomDate;
    return $base;
}

/**
 * Validate and price 1 OR N room types against LIVE MariaDB (`LOAI_PHONG`, `GIA_PHONG`, `PHONG_TON`, `DOITAC`).
 * NEVER reads from Flask AI cache.
 *
 * @param array<int, int> $roomItems [Ma_Loai_Phong => qty]
 * @return array<string, mixed>
 */
function boValidateAndPriceMultiRoomItems(
    PDO $db,
    int $hotelId,
    array $roomItems,
    string $checkin,
    string $checkout,
    int $guests,
    int $children
): array {
    $emptyResult = static function (string $reason, string $message, array $extra = []) use ($hotelId, $checkin, $checkout, $guests, $children): array {
        return array_merge([
            'ok'                  => false,
            'capacity_ok'         => false,
            'pricing_ok'          => false,
            'availability_ok'     => false,
            'reason'              => $reason,
            'message'             => $message,
            'warnings'            => [],
            'hotel_id'            => $hotelId,
            'checkin'             => $checkin,
            'checkout'            => $checkout,
            'nights'              => 0,
            'guests'              => $guests,
            'children'            => $children,
            'total_rooms'         => 0,
            'distinct_room_types' => 0,
            'is_multi_room_type'  => false,
            'total_max_adults'    => 0,
            'total_max_children'  => 0,
            'room_subtotal'       => 0.0,
            'vat_pct'             => 10.0,
            'service_fee_pct'     => 0.0,
            'tax_fee_pct'         => 10.0,
            'tax_fee_label'       => '10',
            'tax_fee_amount'      => 0.0,
            'room_plus_tax'       => 0.0,
            'lines'               => [],
            'room_items'          => [],
            'summary_text'        => '',
        ], $extra);
    };

    if ($hotelId <= 0) {
        return $emptyResult('invalid_input', 'Thiếu thông tin khách sạn.');
    }
    if ($guests < 1) {
        return $emptyResult('invalid_input', 'Số lượng người lớn phải từ 1 trở lên.');
    }
    if ($children < 0) {
        return $emptyResult('invalid_input', 'Số lượng trẻ em không hợp lệ.');
    }

    // Normalize & sort ascending
    $normalized = [];
    foreach ($roomItems as $rawRid => $rawQty) {
        $rid = (int)$rawRid;
        $qty = (int)$rawQty;
        if ($rid > 0 && $qty > 0) {
            $normalized[$rid] = ($normalized[$rid] ?? 0) + $qty;
        }
    }
    ksort($normalized, SORT_NUMERIC);

    if (empty($normalized)) {
        return $emptyResult('invalid_input', 'Thiếu thông tin loại phòng cần đặt.');
    }
    if (count($normalized) > 10) {
        return $emptyResult('too_many_room_types', 'Mỗi đơn đặt phòng hỗ trợ tối đa 10 loại phòng khác nhau.');
    }
    $totalRooms = array_sum($normalized);
    if ($totalRooms < 1 || $totalRooms > 20) {
        return $emptyResult('rooms_out_of_range', 'Tổng số lượng phòng trong một đơn phải nằm trong khoảng từ 1 đến 20 phòng.');
    }

    $stayCheck = boValidateStayDateRange($checkin, $checkout, false);
    if (empty($stayCheck['valid'])) {
        return $emptyResult('invalid_stay_dates', implode(' ', (array)($stayCheck['errors'] ?? ['Khoảng ngày lưu trú không hợp lệ.'])));
    }
    $nights = (int)$stayCheck['nights'];

    // Fetch all requested active room types belonging to $hotelId
    $roomIds = array_keys($normalized);
    $ph = implode(',', array_fill(0, count($roomIds), '?'));
    $sqlLp = "
        SELECT lp.*,
               (SELECT alp.Duong_Dan_Anh
                FROM   ANH_LOAI_PHONG alp
                WHERE  alp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND alp.La_Anh_Chinh = 1
                ORDER  BY alp.Thu_Tu_Hien_Thi ASC
                LIMIT  1) AS Anh_Phong
        FROM   LOAI_PHONG lp
        WHERE  lp.Ma_Khach_San = ?
          AND  lp.Trang_Thai = 'active'
          AND  lp.Ma_Loai_Phong IN ({$ph})
        ORDER  BY lp.Ma_Loai_Phong ASC
    ";
    $stLp = $db->prepare($sqlLp);
    $stLp->execute(array_merge([$hotelId], $roomIds));
    $fetchedRows = [];
    foreach ($stLp->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $fetchedRows[(int)$r['Ma_Loai_Phong']] = $r;
    }

    foreach ($roomIds as $rid) {
        if (!isset($fetchedRows[$rid])) {
            return $emptyResult('invalid_room_type', 'Loại phòng #' . $rid . ' không tồn tại, không thuộc khách sạn đã chọn hoặc đang ngừng kinh doanh.');
        }
    }

    // Combined capacity validation across ALL selected room types
    $totalMaxAdults         = 0;
    $totalMaxChildren       = 0;
    $hasUnverifiedChildPol  = false;
    $preLines               = [];

    foreach ($normalized as $rid => $qty) {
        $lp = $fetchedRows[$rid];
        $rawMaxA = $lp['So_Nguoi_Lon_Toi_Da'] ?? null;
        if ($rawMaxA === null || $rawMaxA === '' || !is_numeric($rawMaxA) || (int)$rawMaxA <= 0) {
            return $emptyResult('missing_capacity_data', 'Loại phòng "' . (string)$lp['Ten_Loai_Phong'] . '" thiếu thông tin sức chứa người lớn, không thể đặt trực tuyến.');
        }
        $maxA = (int)$rawMaxA;
        $rawMaxC = $lp['So_Tre_Em_Toi_Da'] ?? null;
        $childUnverified = ($rawMaxC === null || $rawMaxC === '');
        if (!$childUnverified && (!is_numeric($rawMaxC) || (int)$rawMaxC < 0)) {
            return $emptyResult('missing_capacity_data', 'Loại phòng "' . (string)$lp['Ten_Loai_Phong'] . '" có dữ liệu sức chứa trẻ em không hợp lệ.');
        }
        $maxC = $childUnverified ? 0 : (int)$rawMaxC;
        if ($childUnverified) {
            $hasUnverifiedChildPol = true;
        }

        $totalMaxAdults   += ($maxA * $qty);
        $totalMaxChildren += ($maxC * $qty);

        $preLines[] = [
            'ma_loai_phong'          => $rid,
            'ten_loai_phong'         => (string)$lp['Ten_Loai_Phong'],
            'so_luong_phong'         => $qty,
            'max_adults_per_room'    => $maxA,
            'max_children_per_room'  => $maxC,
            'child_policy_unverified'=> $childUnverified,
            'dien_tich_m2'           => isset($lp['Dien_Tich_M2']) ? (float)$lp['Dien_Tich_M2'] : null,
            'loai_giuong'            => (string)($lp['Loai_Giuong'] ?? ''),
            'anh_phong'              => $lp['Anh_Phong'] ?? null,
            'room_row'               => $lp,
        ];
    }

    if ($guests > $totalMaxAdults) {
        return $emptyResult(
            'exceed_adults',
            'Tổng sức chứa các phòng đã chọn chỉ tối đa ' . $totalMaxAdults . ' người lớn (' . $totalRooms . ' phòng), không đủ cho ' . $guests . ' người lớn. Vui lòng chọn thêm phòng.',
            [
                'nights'              => $nights,
                'total_rooms'         => $totalRooms,
                'distinct_room_types' => count($normalized),
                'is_multi_room_type'  => (count($normalized) > 1),
                'total_max_adults'    => $totalMaxAdults,
                'total_max_children'  => $totalMaxChildren,
                'room_items'          => $normalized,
            ]
        );
    }

    if ($children > 0 && $children > $totalMaxChildren) {
        $childReason = $hasUnverifiedChildPol ? 'unverified_child_policy' : 'exceed_children';
        $childMsg    = $hasUnverifiedChildPol
            ? 'Một số loại phòng đã chọn chưa xác minh chính sách trẻ em, tổng sức chứa trẻ em xác minh (' . $totalMaxChildren . ') không đủ cho ' . $children . ' trẻ em.'
            : 'Tổng sức chứa trẻ em của các phòng đã chọn chỉ tối đa ' . $totalMaxChildren . ' trẻ em, không đủ cho ' . $children . ' trẻ em.';
        return $emptyResult(
            $childReason,
            $childMsg,
            [
                'nights'              => $nights,
                'total_rooms'         => $totalRooms,
                'distinct_room_types' => count($normalized),
                'is_multi_room_type'  => (count($normalized) > 1),
                'total_max_adults'    => $totalMaxAdults,
                'total_max_children'  => $totalMaxChildren,
                'room_items'          => $normalized,
            ]
        );
    }

    // Allocate guests deterministically across room lines
    $allocatedLines = boAllocateGuestsAcrossRooms($preLines, $guests, $children);

    // Price & check availability for EVERY room line against LIVE MariaDB
    $pricingOk      = true;
    $availabilityOk = true;
    $firstReason    = 'ok';
    $firstMessage   = 'Hợp lệ.';
    $warnings       = [];
    $roomSubtotal   = 0.0;
    $blockingAvail  = null;

    foreach ($allocatedLines as &$line) {
        $rid = (int)$line['ma_loai_phong'];
        $qty = (int)$line['so_luong_phong'];

        $priceCalc = calculateMultiNightRoomPrice($db, $rid, $checkin, $checkout, $qty);
        $availInfo = checkRoomAvailability($db, $rid, $checkin, $checkout, $qty);

        $linePriceOk = !empty($priceCalc['ok']);
        $lineAvailOk = !empty($availInfo['available']);
        $lineTotal   = $linePriceOk ? round((float)$priceCalc['room_total'], 2) : 0.0;
        $lineAvg     = $linePriceOk ? round((float)$priceCalc['avg_nightly_price'], 2) : 0.0;
        $oneRoomTot  = $linePriceOk ? round((float)$priceCalc['one_room_total'], 2) : 0.0;

        $line['price_ok']          = $linePriceOk;
        $line['price_message']     = (string)($priceCalc['message'] ?? '');
        $line['price_calc']        = $priceCalc;
        $line['nightly_breakdown'] = (array)($priceCalc['nightly_breakdown'] ?? []);
        $line['gia_moi_dem']       = $lineAvg;
        $line['one_room_total']    = $oneRoomTot;
        $line['thanh_tien']        = $lineTotal;
        $line['available']         = $lineAvailOk;
        $line['min_available']     = (int)($availInfo['min_available'] ?? 0);
        $line['avail_info']        = $availInfo;

        if ($linePriceOk) {
            $roomSubtotal = round($roomSubtotal + $lineTotal, 2);
        } else {
            $pricingOk = false;
            $pMsg = $line['ten_loai_phong'] . ': ' . (string)($priceCalc['message'] ?? 'Chưa có bảng giá hợp lệ.');
            $warnings[] = $pMsg;
            if ($firstReason === 'ok') {
                $firstReason  = 'missing_price';
                $firstMessage = $pMsg;
            }
        }

        if (!$lineAvailOk) {
            $availabilityOk = false;
            if ($blockingAvail === null) {
                $blockingAvail = $availInfo;
            }
            $aReason = (string)($availInfo['reason'] ?? '');
            if ($aReason === 'missing_data') {
                $aMsg = $line['ten_loai_phong'] . ': chưa có dữ liệu tồn phòng cho toàn bộ các đêm đã chọn.';
            } elseif ($aReason === 'late_checkout_turnover_reserved') {
                $aMsg = $line['ten_loai_phong'] . ': ' . (string)($availInfo['message'] ?? 'Không đủ phòng khả dụng do đã cam kết suất Trả phòng muộn 15:00 (#96).');
            } elseif ((int)($availInfo['min_available'] ?? 0) === 0) {
                $aMsg = $line['ten_loai_phong'] . ': đã hết phòng trong khoảng ngày bạn chọn.';
            } else {
                $aMsg = $line['ten_loai_phong'] . ': chỉ còn ' . (int)($availInfo['min_available'] ?? 0) . ' phòng trống xuyên suốt các đêm (yêu cầu ' . $qty . ' phòng).';
            }
            $warnings[] = $aMsg;
            if ($firstReason === 'ok') {
                $firstReason  = $aReason !== '' ? $aReason : 'unavailable';
                $firstMessage = $aMsg;
            }
        }
    }
    unset($line);

    $taxInfo     = boGetHotelTaxFeeRate($db, $hotelId);
    $taxFeeAmt   = $pricingOk ? round($roomSubtotal * ($taxInfo['total_pct'] / 100.0)) : 0.0;
    $roomPlusTax = round($roomSubtotal + $taxFeeAmt, 2);

    return [
        'ok'                  => ($pricingOk && $availabilityOk),
        'capacity_ok'         => true,
        'pricing_ok'          => $pricingOk,
        'availability_ok'     => $availabilityOk,
        'reason'              => ($pricingOk && $availabilityOk) ? 'ok' : $firstReason,
        'message'             => ($pricingOk && $availabilityOk) ? 'Hợp lệ.' : $firstMessage,
        'warnings'            => $warnings,
        'blocking_avail_info' => $blockingAvail,
        'hotel_id'            => $hotelId,
        'checkin'             => $checkin,
        'checkout'            => $checkout,
        'nights'              => $nights,
        'guests'              => $guests,
        'children'            => $children,
        'total_rooms'         => $totalRooms,
        'distinct_room_types' => count($normalized),
        'is_multi_room_type'  => (count($normalized) > 1),
        'total_max_adults'    => $totalMaxAdults,
        'total_max_children'  => $totalMaxChildren,
        'room_subtotal'       => $roomSubtotal,
        'vat_pct'             => $taxInfo['vat_pct'],
        'service_fee_pct'     => $taxInfo['service_fee_pct'],
        'tax_fee_pct'         => $taxInfo['total_pct'],
        'tax_fee_label'       => $taxInfo['label'],
        'tax_fee_amount'      => $taxFeeAmt,
        'room_plus_tax'       => $roomPlusTax,
        'lines'               => $allocatedLines,
        'room_items'          => $normalized,
        'summary_text'        => boFormatBookingRoomsSummary($allocatedLines),
    ];
}

/**
 * Build canonical query parameters for dat-phong.php preserving backward compatibility
 * (single room type uses legacy room_id+rooms; multi-room uses items[rt]=qty).
 *
 * @param array<int, int> $roomItems
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function boBuildBookingQueryParams(
    int $hotelId,
    array $roomItems,
    string $checkin,
    string $checkout,
    int $guests,
    int $children,
    array $extra = []
): array {
    ksort($roomItems, SORT_NUMERIC);
    $params = [
        'hotel_id' => $hotelId,
        'checkin'  => $checkin,
        'checkout' => $checkout,
        'guests'   => max(1, $guests),
        'children' => max(0, $children),
    ];
    if (count($roomItems) === 1) {
        $onlyRid = (int)array_key_first($roomItems);
        $onlyQty = (int)$roomItems[$onlyRid];
        $params['room_id'] = $onlyRid;
        $params['rooms']   = max(1, $onlyQty);
    } elseif (count($roomItems) > 1) {
        $params['items'] = $roomItems;
    }
    foreach ($extra as $k => $v) {
        $params[$k] = $v;
    }
    return $params;
}

/**
 * [WR-BOOK-007 & WR-ADM-012] Extended coupon validation wrapper over validateAndCalculateCoupon()
 * that ALSO enforces:
 *  - MA_GIAM_GIA.Pham_Vi_Ap_Dung (`check_in` vs `booking_date`) & KHUYENMAI.Pham_Vi_Ngay
 *  - KHUYENMAI.Pham_Vi_Ap_Dung (`toan_he_thong` vs `khach_san`) & KHUYENMAI.Ma_Khach_San
 *  - KHUYENMAI.Gia_Tri_Don_Toi_Thieu
 */
function boValidateCouponExtended(
    PDO $db,
    string $rawCode,
    int $hotelId,
    float $tienPhong,
    float $tienDichVu,
    float $thuePhi,
    string $checkin = '',
    bool $forUpdate = false
): array {
    $code = strtoupper(trim($rawCode));
    if ($code === '') {
        return validateAndCalculateCoupon($db, '', $hotelId, $tienPhong, $tienDichVu, $thuePhi, $forUpdate);
    }

    $today = function_exists('boToday') ? boToday() : date('Y-m-d');
    $tongTruocGiam = round(max(0.0, $tienPhong + $tienDichVu + $thuePhi), 2);

    $sql = "
        SELECT mg.*,
               km.Ten_Khuyen_Mai,
               km.Ngay_Bat_Dau,
               km.Ngay_Ket_Thuc,
               km.Trang_Thai AS KM_Trang_Thai,
               km.Pham_Vi_Ap_Dung AS KM_Pham_Vi_Ap_Dung,
               km.Pham_Vi_Ngay AS KM_Pham_Vi_Ngay,
               km.Ma_Khach_San AS KM_Ma_Khach_San,
               km.Gia_Tri_Don_Toi_Thieu AS KM_Gia_Tri_Don_Toi_Thieu
        FROM   MA_GIAM_GIA mg
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        WHERE  UPPER(mg.Code) = :code
        LIMIT  1
    " . ($forUpdate ? ' FOR UPDATE' : '');

    try {
        $st = $db->prepare($sql);
        $st->execute([':code' => $code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Fallback safely to legacy coupon validator if any extended column is unavailable
        return validateAndCalculateCoupon($db, $rawCode, $hotelId, $tienPhong, $tienDichVu, $thuePhi, $forUpdate);
    }

    $fail = static function (string $reason, string $msg) use ($code, $tongTruocGiam): array {
        return [
            'ok'           => false,
            'applied'      => false,
            'coupon_id'    => null,
            'code'         => $code,
            'discount'     => 0.0,
            'total_before' => $tongTruocGiam,
            'total_after'  => $tongTruocGiam,
            'reason'       => $reason,
            'message'      => $msg,
        ];
    };

    if (!$row) {
        return $fail('not_found', 'Mã giảm giá không tồn tại.');
    }
    if (($row['Trang_Thai'] ?? '') !== 'active') {
        return $fail('inactive', 'Mã giảm giá hiện đang tạm ngưng.');
    }

    if (!empty($row['Ma_Khuyen_Mai'])) {
        if (($row['KM_Trang_Thai'] ?? '') !== 'active') {
            return $fail('campaign_inactive', 'Chương trình khuyến mãi của mã này không hoạt động.');
        }
        $mgDateScope = strtolower(trim((string)($row['Pham_Vi_Ap_Dung'] ?? '')));
        $kmDateScope = strtolower(trim((string)($row['KM_Pham_Vi_Ngay'] ?? '')));
        $useCheckinDate = ($mgDateScope === 'check_in' || $kmDateScope === 'check_in');
        $compareDate = ($useCheckinDate && validateStrictYmdDate($checkin)) ? $checkin : $today;

        if (!empty($row['Ngay_Bat_Dau']) && $compareDate < (string)$row['Ngay_Bat_Dau']) {
            return $fail('not_started', $useCheckinDate
                ? 'Mã giảm giá chỉ áp dụng cho ngày nhận phòng từ ' . boFormatVnDate((string)$row['Ngay_Bat_Dau']) . '.'
                : 'Mã giảm giá chưa đến thời gian áp dụng.');
        }
        if (!empty($row['Ngay_Ket_Thuc']) && $compareDate > (string)$row['Ngay_Ket_Thuc']) {
            return $fail('expired', $useCheckinDate
                ? 'Mã giảm giá chỉ áp dụng cho ngày nhận phòng đến ' . boFormatVnDate((string)$row['Ngay_Ket_Thuc']) . '.'
                : 'Mã giảm giá đã hết hạn sử dụng.');
        }

        $kmScope = strtolower(trim((string)($row['KM_Pham_Vi_Ap_Dung'] ?? 'toan_he_thong')));
        $kmHotelId = (int)($row['KM_Ma_Khach_San'] ?? 0);
        if (($kmScope === 'khach_san' || $kmHotelId > 0) && $kmHotelId > 0 && $kmHotelId !== $hotelId) {
            return $fail('wrong_hotel', 'Chương trình khuyến mãi này chỉ áp dụng cho khách sạn được chỉ định.');
        }
    }

    $scopeHotelId = (int)($row['Ma_Khach_San'] ?? 0);
    if ($scopeHotelId > 0 && $scopeHotelId !== $hotelId) {
        return $fail('wrong_hotel', 'Mã giảm giá này không áp dụng cho khách sạn đang chọn.');
    }

    $soLuong     = $row['So_Luong'] !== null ? (int)$row['So_Luong'] : null;
    $soLanDaDung = (int)($row['So_Lan_Da_Dung'] ?? 0);
    if ($soLuong !== null && $soLuong > 0 && $soLanDaDung >= $soLuong) {
        return $fail('out_of_uses', 'Mã giảm giá đã hết lượt sử dụng.');
    }

    $mgMinOrd = round(max(0.0, (float)($row['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
    $kmMinOrd = round(max(0.0, (float)($row['KM_Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
    $donToiThieu = max($mgMinOrd, $kmMinOrd);
    if ($donToiThieu > 0 && $tongTruocGiam + 0.01 < $donToiThieu) {
        return $fail(
            'min_order',
            'Đơn đặt phòng cần đạt tối thiểu ' . number_format($donToiThieu, 0, ',', '.') . ' ₫ để áp dụng mã này.'
        );
    }

    $loaiGiam   = strtolower(trim((string)($row['Loai_Giam'] ?? 'phan_tram')));
    $giaTriGiam = max(0.0, (float)($row['Gia_Tri_Giam'] ?? 0));
    if (in_array($loaiGiam, ['phan_tram', 'percent'], true)) {
        $pct         = min(100.0, $giaTriGiam);
        $rawDiscount = round($tongTruocGiam * ($pct / 100.0));
    } else {
        $rawDiscount = round($giaTriGiam);
    }

    $discount   = round(min($tongTruocGiam, max(0.0, $rawDiscount)), 2);
    $totalAfter = round(max(0.0, $tongTruocGiam - $discount), 2);

    return [
        'ok'           => true,
        'applied'      => true,
        'coupon_id'    => (int)$row['Ma_Giam_Gia'],
        'code'         => (string)$row['Code'],
        'loai_giam'    => $loaiGiam,
        'gia_tri_giam' => $giaTriGiam,
        'discount'     => $discount,
        'total_before' => $tongTruocGiam,
        'total_after'  => $totalAfter,
        'reason'       => '',
        'message'      => 'Áp dụng mã ' . (string)$row['Code'] . ' thành công: giảm ' . number_format($discount, 0, ',', '.') . ' ₫.',
    ];
}

/**
 * [WR-BOOK-007] Evaluate best eligible AUTO-APPLY promotion across BOTH live:
 *  1) `MA_GIAM_GIA` where `Trang_Thai='active' AND Tu_Dong_Ap_Dung=1`
 *  2) `KHUYENMAI` where `Trang_Thai='active' AND Tu_Dong_Ap_Dung=1 AND Gia_Tri_Giam > 0`
 *
 * Enforces `Pham_Vi_Ngay` / `Pham_Vi_Ap_Dung` (`booking_date` vs `check_in`) and
 * hotel scope (`toan_he_thong` vs specific `Ma_Khach_San`). Never stacks auto promos.
 *
 * @return array<string, mixed>|null
 */
function boEvaluateAutoApplyPromotion(
    PDO $db,
    int $hotelId,
    float $grossTotal,
    string $checkin = '',
    bool $forUpdate = false
): ?array {
    if ($hotelId <= 0 || $grossTotal <= 0.0) {
        return null;
    }

    $today = function_exists('boToday') ? boToday() : date('Y-m-d');
    $validCheckin = validateStrictYmdDate($checkin) ? $checkin : $today;
    $best = null;
    $bestDiscount = 0.0;

    // 1) Auto-apply codes in MA_GIAM_GIA (Tu_Dong_Ap_Dung = 1)
    try {
        $lockSql = ($forUpdate && $db->inTransaction()) ? ' FOR UPDATE' : '';
        $stMg = $db->prepare("
            SELECT mg.Ma_Giam_Gia, mg.Code, mg.Loai_Giam, mg.Gia_Tri_Giam,
                   mg.Gia_Tri_Don_Toi_Thieu, mg.Pham_Vi_Ap_Dung AS MG_Pham_Vi_Ngay,
                   mg.Ma_Khach_San,
                   km.Ma_Khuyen_Mai, km.Ten_Khuyen_Mai, km.Trang_Thai AS KM_Trang_Thai,
                   km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc,
                   km.Pham_Vi_Ap_Dung AS KM_Pham_Vi_Ap_Dung,
                   km.Pham_Vi_Ngay AS KM_Pham_Vi_Ngay,
                   km.Ma_Khach_San AS KM_Ma_Khach_San
            FROM   MA_GIAM_GIA mg
            LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
            WHERE  mg.Trang_Thai = 'active'
              AND  mg.Tu_Dong_Ap_Dung = 1
              AND  (mg.Ma_Khach_San IS NULL OR mg.Ma_Khach_San = :hid)
              AND  (mg.So_Luong IS NULL OR mg.So_Luong <= 0 OR mg.So_Lan_Da_Dung < mg.So_Luong)
            ORDER  BY mg.Ma_Khach_San DESC, mg.Gia_Tri_Giam DESC, mg.Ma_Giam_Gia ASC{$lockSql}
        ");
        $stMg->execute([':hid' => $hotelId]);
        foreach ($stMg->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            if (!empty($ar['Ma_Khuyen_Mai'])) {
                if (($ar['KM_Trang_Thai'] ?? '') !== 'active') {
                    continue;
                }
                $kmHotelId = (int)($ar['KM_Ma_Khach_San'] ?? 0);
                if ($kmHotelId > 0 && $kmHotelId !== $hotelId) {
                    continue;
                }
                $mgDateScope = strtolower(trim((string)($ar['MG_Pham_Vi_Ngay'] ?? 'booking_date')));
                $kmDateScope = strtolower(trim((string)($ar['KM_Pham_Vi_Ngay'] ?? 'booking_date')));
                $cmpDate = ($mgDateScope === 'check_in' || $kmDateScope === 'check_in') ? $validCheckin : $today;
                if (!empty($ar['Ngay_Bat_Dau']) && $cmpDate < (string)$ar['Ngay_Bat_Dau']) {
                    continue;
                }
                if (!empty($ar['Ngay_Ket_Thuc']) && $cmpDate > (string)$ar['Ngay_Ket_Thuc']) {
                    continue;
                }
            }
            $minOrd = round(max(0.0, (float)($ar['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
            if ($grossTotal + 0.01 < $minOrd) {
                continue;
            }
            $loaiRaw = strtolower(trim((string)($ar['Loai_Giam'] ?? 'phan_tram')));
            $loai    = in_array($loaiRaw, ['phan_tram', 'percent'], true) ? 'phan_tram' : 'so_tien';
            $val     = max(0.0, (float)($ar['Gia_Tri_Giam'] ?? 0));
            $disc    = ($loai === 'phan_tram')
                ? round($grossTotal * (min(100.0, $val) / 100.0))
                : round($val);
            $disc    = round(min($grossTotal, max(0.0, $disc)), 2);
            if ($disc > $bestDiscount) {
                $bestDiscount = $disc;
                $best = [
                    'source'       => 'ma_giam_gia_auto',
                    'coupon_id'    => (int)$ar['Ma_Giam_Gia'],
                    'campaign_id'  => !empty($ar['Ma_Khuyen_Mai']) ? (int)$ar['Ma_Khuyen_Mai'] : null,
                    'code'         => (string)$ar['Code'],
                    'label'        => trim((string)($ar['Ten_Khuyen_Mai'] ?? '')) !== '' ? (string)$ar['Ten_Khuyen_Mai'] : (string)$ar['Code'],
                    'loai_giam'    => $loai,
                    'gia_tri_giam' => $val,
                    'min_order'    => $minOrd,
                    'discount'     => $disc,
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][multiroom][auto-mg] ' . $e->getMessage());
    }

    // 2) Auto-apply campaigns in KHUYENMAI (Tu_Dong_Ap_Dung = 1 AND Gia_Tri_Giam > 0)
    try {
        $stKm = $db->prepare("
            SELECT km.Ma_Khuyen_Mai, km.Ten_Khuyen_Mai, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc,
                   km.Pham_Vi_Ap_Dung, km.Pham_Vi_Ngay, km.Ma_Khach_San,
                   km.Loai_Giam_Gia, km.Gia_Tri_Giam, km.Gia_Tri_Don_Toi_Thieu
            FROM   KHUYENMAI km
            WHERE  km.Trang_Thai = 'active'
              AND  km.Tu_Dong_Ap_Dung = 1
              AND  km.Gia_Tri_Giam > 0
              AND  (km.Ma_Khach_San IS NULL OR km.Ma_Khach_San = :hid)
            ORDER  BY km.Ma_Khach_San DESC, km.Gia_Tri_Giam DESC, km.Ma_Khuyen_Mai ASC
        ");
        $stKm->execute([':hid' => $hotelId]);
        foreach ($stKm->fetchAll(PDO::FETCH_ASSOC) as $kr) {
            $scope = strtolower(trim((string)($kr['Pham_Vi_Ap_Dung'] ?? 'toan_he_thong')));
            $kmHid = (int)($kr['Ma_Khach_San'] ?? 0);
            if ($scope === 'khach_san' && $kmHid !== $hotelId) {
                continue;
            }
            if ($kmHid > 0 && $kmHid !== $hotelId) {
                continue;
            }
            $dateScope = strtolower(trim((string)($kr['Pham_Vi_Ngay'] ?? 'booking_date')));
            if ($scope === 'check_in') {
                $dateScope = 'check_in';
            }
            $cmpDate = ($dateScope === 'check_in') ? $validCheckin : $today;
            if (!empty($kr['Ngay_Bat_Dau']) && $cmpDate < (string)$kr['Ngay_Bat_Dau']) {
                continue;
            }
            if (!empty($kr['Ngay_Ket_Thuc']) && $cmpDate > (string)$kr['Ngay_Ket_Thuc']) {
                continue;
            }

            $minOrd = round(max(0.0, (float)($kr['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
            if ($grossTotal + 0.01 < $minOrd) {
                continue;
            }
            $loaiRaw = strtolower(trim((string)($kr['Loai_Giam_Gia'] ?? 'percent')));
            $loai    = in_array($loaiRaw, ['phan_tram', 'percent'], true) ? 'phan_tram' : 'so_tien';
            $val     = max(0.0, (float)($kr['Gia_Tri_Giam'] ?? 0));
            $disc    = ($loai === 'phan_tram')
                ? round($grossTotal * (min(100.0, $val) / 100.0))
                : round($val);
            $disc    = round(min($grossTotal, max(0.0, $disc)), 2);

            if ($disc > $bestDiscount) {
                $bestDiscount = $disc;
                $best = [
                    'source'       => 'khuyenmai_auto',
                    'coupon_id'    => null,
                    'campaign_id'  => (int)$kr['Ma_Khuyen_Mai'],
                    'code'         => 'KM' . (int)$kr['Ma_Khuyen_Mai'],
                    'label'        => (string)$kr['Ten_Khuyen_Mai'],
                    'loai_giam'    => $loai,
                    'gia_tri_giam' => $val,
                    'min_order'    => $minOrd,
                    'discount'     => $disc,
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][multiroom][auto-km] ' . $e->getMessage());
    }

    return ($best !== null && $bestDiscount > 0.0) ? $best : null;
}

/**
 * Fallback config-driven Member-Tier discount evaluator (used ONLY when includes/loyalty-functions.php
 * is not yet loaded). Strictly obeys commercial safety: returns 0 VND unless Super Admin explicitly
 * enabled Kich_Hoat = 1 AND Kich_Hoat_Giam_Gia = 1 in CAU_HINH_HANG_THANH_VIEN.
 *
 * @return array{applied: bool, tier_code: string, tier_name: string, discount_pct: float, max_discount: float, discount: float}
 */
function boFallbackEvaluateTierDiscount(PDO $db, int $userId, float $taxableBase): array
{
    $empty = [
        'applied'      => false,
        'tier_code'    => 'bronze',
        'tier_name'    => 'Thành viên Đồng',
        'discount_pct' => 0.0,
        'max_discount' => 0.0,
        'discount'     => 0.0,
    ];
    if ($userId <= 0 || $taxableBase <= 0.0) {
        return $empty;
    }
    try {
        $stU = $db->prepare('SELECT Cap_Thanh_Vien, Diem_Tich_Luy FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
        $stU->execute([':uid' => $userId]);
        $uRow = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$uRow) {
            return $empty;
        }
        $tierCode = strtolower(trim((string)($uRow['Cap_Thanh_Vien'] ?? 'bronze')));
        $stT = $db->prepare('SELECT * FROM CAU_HINH_HANG_THANH_VIEN WHERE LOWER(Ma_Hang) = :code LIMIT 1');
        $stT->execute([':code' => $tierCode]);
        $tRow = $stT->fetch(PDO::FETCH_ASSOC);
        if (!$tRow) {
            return $empty;
        }
        $empty['tier_code'] = (string)$tRow['Ma_Hang'];
        $empty['tier_name'] = (string)($tRow['Ten_Hien_Thi'] ?? $tRow['Ma_Hang']);

        $activeAll = (int)($tRow['Kich_Hoat'] ?? 0) === 1;
        $activeDis = (int)($tRow['Kich_Hoat_Giam_Gia'] ?? 0) === 1;
        $pct       = max(0.0, min(50.0, (float)($tRow['Ty_Le_Giam_Gia'] ?? 0.0)));
        $cap       = max(0.0, (float)($tRow['Giam_Toi_Da'] ?? 0.0));
        if (!$activeAll || !$activeDis || $pct <= 0.0) {
            return $empty;
        }
        $raw = round($taxableBase * ($pct / 100.0));
        if ($cap > 0.0) {
            $raw = min($raw, $cap);
        }
        $disc = round(min($taxableBase, max(0.0, $raw)), 2);
        return [
            'applied'      => ($disc > 0.0),
            'tier_code'    => (string)$tRow['Ma_Hang'],
            'tier_name'    => (string)($tRow['Ten_Hien_Thi'] ?? $tRow['Ma_Hang']),
            'discount_pct' => $pct,
            'max_discount' => $cap,
            'discount'     => $disc,
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}
