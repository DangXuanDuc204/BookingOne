<?php
/**
 * includes/search-demand-functions.php
 * Bộ phân tích nhu cầu tìm kiếm (số người lớn, trẻ em + tuổi, chế độ tự đề xuất / tự chọn phòng)
 * và bộ giải phân bổ phòng dùng chung cho Trang chủ, Tìm kiếm, Danh sách, Chi tiết & Yêu cầu đặt phòng.
 */

if (!function_exists('parseSearchDemand')) {
    /**
     * Chuẩn hóa và kiểm tra toàn bộ tham số tìm kiếm khách & phòng + ngày lưu trú.
     */
    function parseSearchDemand(array $src): array
    {
        $errors   = [];
        $warnings = [];
        $today    = date('Y-m-d');

        // 1. Ngày lưu trú (G05, G06, G07)
        $rawCheckin  = trim((string)($src['checkin'] ?? ''));
        $rawCheckout = trim((string)($src['checkout'] ?? ''));
        $usingDefaultDates = false;
        $dateValid = true;

        $isValidDateStr = static function (string $d): bool {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                return false;
            }
            $dt = DateTime::createFromFormat('Y-m-d', $d);
            return $dt !== false && $dt->format('Y-m-d') === $d;
        };

        if ($rawCheckin === '' && $rawCheckout === '') {
            $checkin  = date('Y-m-d', strtotime('+1 day'));
            $checkout = date('Y-m-d', strtotime('+2 days'));
            $usingDefaultDates = true;
        } else {
            if ($rawCheckin === '' || !$isValidDateStr($rawCheckin)) {
                $errors[] = 'Ngày nhận phòng không hợp lệ. Vui lòng chọn lại theo định dạng YYYY-MM-DD.';
                $checkin  = date('Y-m-d', strtotime('+1 day'));
                $dateValid = false;
            } else {
                $checkin = $rawCheckin;
                if ($checkin < $today) {
                    $errors[] = 'Ngày nhận phòng (' . $checkin . ') không thể ở trong quá khứ. Vui lòng chọn lại.';
                    $dateValid = false;
                }
            }

            if ($rawCheckout === '' || !$isValidDateStr($rawCheckout)) {
                $errors[] = 'Ngày trả phòng không hợp lệ. Vui lòng chọn lại.';
                $checkout = date('Y-m-d', strtotime($checkin . ' +1 day'));
                $dateValid = false;
            } else {
                $checkout = $rawCheckout;
                if ($checkout <= $checkin) {
                    $errors[] = 'Ngày trả phòng phải sau ngày nhận phòng ít nhất 1 đêm.';
                    $dateValid = false;
                }
            }
        }

        $nights = 1;
        if ($isValidDateStr($checkin) && $isValidDateStr($checkout) && $checkout > $checkin) {
            $nights = max(1, (int)((strtotime($checkout) - strtotime($checkin)) / 86400));
        }

        // 2. Người lớn (adults / guests)
        $hasAdultsParam = array_key_exists('adults', $src) && $src['adults'] !== '';
        $hasGuestsParam = array_key_exists('guests', $src) && $src['guests'] !== '';
        $rawAdultsInput = $hasAdultsParam ? $src['adults'] : ($hasGuestsParam ? $src['guests'] : 2);
        $rawAdults = is_numeric($rawAdultsInput) ? (int)$rawAdultsInput : -1;
        if (($hasAdultsParam || $hasGuestsParam) && ($rawAdults < 1 || $rawAdults > 200)) {
            $errors[] = 'Số người lớn phải từ 1 đến 200.';
        }
        $adults = max(1, min(200, $rawAdults > 0 ? $rawAdults : 2));

        // 3. Trẻ em & tuổi từng trẻ (F01, F02, F05)
        $hasChildrenParam = array_key_exists('children', $src) && $src['children'] !== '';
        $rawChildren = $hasChildrenParam ? (is_numeric($src['children']) ? (int)$src['children'] : -1) : 0;
        if ($hasChildrenParam && ($rawChildren < 0 || $rawChildren > 50)) {
            $errors[] = 'Số trẻ em không hợp lệ (từ 0 đến 50).';
        }
        $children = max(0, min(50, $rawChildren >= 0 ? $rawChildren : 0));

        $rawAges = $src['child_ages'] ?? [];
        if (is_string($rawAges)) {
            $rawAges = $rawAges !== '' ? explode(',', $rawAges) : [];
        }
        $childAges = [];
        $invalidChildAge = false;
        if (is_array($rawAges)) {
            foreach ($rawAges as $ageVal) {
                $ageStr = trim((string)$ageVal);
                if ($ageStr === '') {
                    continue;
                }
                if (!is_numeric($ageStr) || (int)$ageStr < 0 || (int)$ageStr > 17) {
                    $invalidChildAge = true;
                } else {
                    $childAges[] = (int)$ageStr;
                }
            }
        }
        if ($invalidChildAge) {
            $errors[] = 'Tuổi trẻ em phải từ 0 đến 17.';
        }
        if ($children > 0 && count($childAges) > $children) {
            $childAges = array_slice($childAges, 0, $children);
        }
        $missingChildAges = ($children > 0 && count($childAges) < $children);
        if ($missingChildAgeWarn = $missingChildAges) {
            $warnings[] = 'Vui lòng nhập đầy đủ tuổi của từng trẻ em để hệ thống đánh giá chính xác sức chứa và chính sách.';
        }
        $hasInfant = false;
        foreach ($childAges as $ca) {
            if ($ca <= 2) {
                $hasInfant = true;
                break;
            }
        }
        if ($hasInfant) {
            $warnings[] = 'Đoàn có trẻ sơ sinh (0–2 tuổi): hệ thống vẫn tính vào chính sách sức chứa/giường phụ của khách sạn, không tự mặc định miễn phí.';
        }

        $totalGuests = $adults + $children;

        // 4. Chế độ phòng (G09, G10): auto (mặc định) vs manual
        $rawMode = strtolower(trim((string)($src['room_mode'] ?? '')));
        $hasRoomsParam = array_key_exists('rooms', $src) && $src['rooms'] !== '';
        $rawRooms = $hasRoomsParam ? (is_numeric($src['rooms']) ? (int)$src['rooms'] : -1) : null;

        if ($rawMode === 'auto') {
            $roomMode = 'auto';
            $rooms = null;
        } elseif ($rawMode === 'manual') {
            $roomMode = 'manual';
            if ($hasRoomsParam && ($rawRooms < 1 || $rawRooms > 50)) {
                $errors[] = 'Số phòng tự chọn phải từ 1 đến 50.';
            }
            $rooms = max(1, min(50, ($rawRooms !== null && $rawRooms >= 1) ? $rawRooms : 1));
        } else {
            // URL cũ có rooms=N thì tôn trọng manual (G09), không có rooms thì mặc định auto (G02/G03/G10)
            if ($hasRoomsParam) {
                $roomMode = 'manual';
                if ($rawRooms < 1 || $rawRooms > 50) {
                    $errors[] = 'Số phòng phải từ 1 đến 50.';
                }
                $rooms = max(1, min(50, $rawRooms >= 1 ? $rawRooms : 1));
            } else {
                $roomMode = 'auto';
                $rooms = null;
            }
        }

        // Cảnh báo số phòng > tổng số khách (A03, B04) — KHÔNG tự sửa lựa chọn của khách
        if ($roomMode === 'manual' && $rooms !== null && $rooms > $totalGuests) {
            $warnings[] = "Bạn đang chọn {$rooms} phòng cho {$totalGuests} khách (số phòng nhiều hơn số khách). Vui lòng xác nhận lại hoặc điều chỉnh số phòng.";
        }

        // 5. Phân bổ thủ công từng phòng (room_alloc)
        $rawAlloc = $src['room_alloc'] ?? '';
        $roomAlloc = [];
        $childOnlyRoom = false;
        if (is_string($rawAlloc) && trim($rawAlloc) !== '') {
            $decoded = json_decode($rawAlloc, true);
            if (is_array($decoded)) {
                $rawAlloc = $decoded;
            }
        }
        if (is_array($rawAlloc) && !empty($rawAlloc)) {
            $sumA = 0;
            $sumC = 0;
            foreach ($rawAlloc as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $ra = max(0, (int)($item['adults'] ?? 0));
                $rc = max(0, (int)($item['children'] ?? 0));
                $rAges = is_array($item['child_ages'] ?? null) ? array_map('intval', $item['child_ages']) : [];
                if ($ra === 0 && $rc > 0) {
                    $childOnlyRoom = true;
                }
                $sumA += $ra;
                $sumC += $rc;
                $roomAlloc[] = [
                    'room_index' => $idx + 1,
                    'adults'     => $ra,
                    'children'   => $rc,
                    'child_ages' => $rAges,
                ];
            }
            if ($childOnlyRoom) {
                $warnings[] = 'Phát hiện phòng chỉ có trẻ em và không có người lớn đi kèm. Cần xác nhận chính sách lưu trú của khách sạn.';
            }
            if (!empty($roomAlloc) && ($sumA !== $adults || $sumC !== $children)) {
                $warnings[] = "Tổng khách trong phân bổ từng phòng ({$sumA} người lớn, {$sumC} trẻ em) chưa khớp tổng đoàn ({$adults} người lớn, {$children} trẻ em).";
            }
        }

        // Nhãn hiển thị chuẩn (II.3)
        if ($children > 0) {
            $guestLabel = "{$adults} người lớn, {$children} trẻ em";
        } elseif ($adults === 1) {
            $guestLabel = '1 người';
        } else {
            $guestLabel = "{$adults} người";
        }
        $roomLabel = ($roomMode === 'auto') ? 'Tự đề xuất phòng' : "{$rooms} phòng";
        $summaryLabel = $guestLabel . ' · ' . $roomLabel;

        $isGroupRequest = ($totalGuests >= 10 || ($rooms !== null && $rooms >= 5));

        // URL params đồng bộ toàn website (G10: room_mode=auto không gửi rooms=1)
        $urlParams = [
            'checkin'   => $checkin,
            'checkout'  => $checkout,
            'adults'    => $adults,
            'guests'    => $adults,
            'children'  => $children,
            'room_mode' => $roomMode,
        ];
        if (!empty($childAges)) {
            $urlParams['child_ages'] = implode(',', $childAges);
        }
        if ($roomMode === 'manual' && $rooms !== null) {
            $urlParams['rooms'] = $rooms;
        }
        if (!empty($roomAlloc)) {
            $urlParams['room_alloc'] = json_encode($roomAlloc, JSON_UNESCAPED_UNICODE);
        }

        return [
            'checkin'             => $checkin,
            'checkout'            => $checkout,
            'nights'              => $nights,
            'using_default_dates' => $usingDefaultDates,
            'date_valid'          => $dateValid,
            'adults'              => $adults,
            'children'            => $children,
            'total_guests'        => $totalGuests,
            'child_ages'          => $childAges,
            'missing_child_ages'  => $missingChildAges,
            'has_infant'          => $hasInfant,
            'room_mode'           => $roomMode,
            'rooms'               => $rooms,
            'room_alloc'          => $roomAlloc,
            'child_only_room'     => $childOnlyRoom,
            'is_group_request'    => $isGroupRequest,
            'summary_label'       => $summaryLabel,
            'errors'              => $errors,
            'warnings'            => $warnings,
            'url_params'          => $urlParams,
        ];
    }
}

if (!function_exists('buildDemandQueryString')) {
    function buildDemandQueryString(array $demand, array $extra = []): string
    {
        $p = array_merge($demand['url_params'] ?? [], $extra);
        return http_build_query($p);
    }
}

if (!function_exists('bulkFetchHotelRoomTypes')) {
    /**
     * Tải toàn bộ LOAI_PHONG active của danh sách khách sạn trong 1 truy vấn (tránh N+1).
     */
    function bulkFetchHotelRoomTypes(PDO $db, array $hotelIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "
            SELECT lp.*,
                   COALESCE((
                       SELECT MIN(COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem))
                       FROM   GIA_PHONG gp
                       WHERE  gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Trang_Thai = 'active'
                   ), 0) AS Gia_Tham_Khao
            FROM   LOAI_PHONG lp
            WHERE  lp.Ma_Khach_San IN ($placeholders)
              AND  lp.Trang_Thai = 'active'
            ORDER  BY lp.So_Nguoi_Lon_Toi_Da ASC, lp.Ma_Loai_Phong ASC
        ";
        $st = $db->prepare($sql);
        $st->execute($ids);
        $grouped = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int)$row['Ma_Khach_San']][] = $row;
        }
        return $grouped;
    }
}

if (!function_exists('boDistributeGuestsAcrossRooms')) {
    /**
     * Chia đều người lớn & trẻ em vào K phòng có sức chứa đã biết (VD: 7 người, 3 phòng -> 3-2-2).
     */
    function boDistributeGuestsAcrossRooms(int $adults, int $children, array $roomSlots): ?array
    {
        $k = count($roomSlots);
        if ($k < 1) {
            return null;
        }
        $totalMaxA = 0;
        $totalMaxC = 0;
        foreach ($roomSlots as $s) {
            $totalMaxA += $s['max_a'];
            $totalMaxC += $s['max_c'];
        }
        if ($adults > $totalMaxA) {
            return null;
        }

        // Phân bổ người lớn đều trước (mỗi phòng ít nhất 1 nếu adults >= k)
        $alloc = [];
        for ($i = 0; $i < $k; $i++) {
            $alloc[$i] = [
                'room_index'     => $i + 1,
                'room_type_id'   => $roomSlots[$i]['id'],
                'room_type_name' => $roomSlots[$i]['name'],
                'adults'         => 0,
                'children'       => 0,
                'max_a'          => $roomSlots[$i]['max_a'],
                'max_c'          => $roomSlots[$i]['max_c'],
            ];
        }

        $remA = $adults;
        // Pass 1: 1 người lớn mỗi phòng nếu còn
        for ($i = 0; $i < $k && $remA > 0; $i++) {
            if ($alloc[$i]['max_a'] >= 1) {
                $alloc[$i]['adults'] = 1;
                $remA--;
            }
        }
        // Pass 2: rải đều phần còn lại
        while ($remA > 0) {
            $placed = false;
            for ($i = 0; $i < $k && $remA > 0; $i++) {
                if ($alloc[$i]['adults'] < $alloc[$i]['max_a']) {
                    $alloc[$i]['adults']++;
                    $remA--;
                    $placed = true;
                }
            }
            if (!$placed) {
                return null;
            }
        }

        // Phân bổ trẻ em vào So_Tre_Em_Toi_Da, phần dư (nếu có) vào giường người lớn còn trống hoặc cần xác nhận nếu chính sách TE chưa xác minh
        $remC = $children;
        $usedAdultOverflow  = false;
        $usedUnverifiedChild = false;
        while ($remC > 0) {
            $placed = false;
            for ($i = 0; $i < $k && $remC > 0; $i++) {
                if ($alloc[$i]['children'] < $alloc[$i]['max_c']) {
                    $alloc[$i]['children']++;
                    $remC--;
                    $placed = true;
                }
            }
            if (!$placed) {
                // Nếu phòng hết slot trẻ em riêng, thử kiểm tra giường người lớn còn trống
                for ($i = 0; $i < $k && $remC > 0; $i++) {
                    if (($alloc[$i]['adults'] + $alloc[$i]['children']) < ($alloc[$i]['max_a'] + $alloc[$i]['max_c'])) {
                        $alloc[$i]['children']++;
                        $remC--;
                        $placed = true;
                        $usedAdultOverflow = true;
                    }
                }
            }
            if (!$placed) {
                // Chỉ với phòng CHƯA XÁC MINH chính sách trẻ em (child_unverified=true): cho phép giữ ở chế độ cần khách sạn xác nhận (tối đa 2 TE/phòng tham vấn), KHÔNG áp dụng cho phòng cấm trẻ em (max_c=0 đã xác minh)
                for ($i = 0; $i < $k && $remC > 0; $i++) {
                    if (!empty($roomSlots[$i]['child_unverified']) && $alloc[$i]['children'] < 2) {
                        $alloc[$i]['children']++;
                        $remC--;
                        $placed = true;
                        $usedUnverifiedChild = true;
                    }
                }
            }
            if (!$placed) {
                return null;
            }
        }

        $notice = '';
        if ($usedUnverifiedChild) {
            $notice = 'Chính sách trẻ em chưa xác minh từ nguồn công bố — cần khách sạn xác nhận khi đặt phòng.';
        } elseif ($usedAdultOverflow) {
            $notice = 'Một số trẻ em dùng chung tiêu chuẩn giường, cần xác nhận chính sách trẻ em với khách sạn.';
        }

        return [
            'allocation'             => $alloc,
            'child_policy_notice'    => $notice,
            'requires_child_confirm' => $usedUnverifiedChild,
        ];
    }
}

if (!function_exists('evaluateHotelForDemand')) {
    /**
     * Đánh giá 1 khách sạn theo $demand, tạo phương án bố trí phòng thực tế và phân nhóm A/B/C/D.
     *
     * Nhóm kết quả:
     * - A: Phù hợp sức chứa, tồn phòng xác minh đủ toàn kỳ
     * - B: Phù hợp sức chứa, tồn phòng cần xác nhận (reference hoặc thiếu PHONG_TON)
     * - C: Thiếu dữ liệu sức chứa, cần tư vấn/xác nhận
     * - D: Không phù hợp nhu cầu hiện tại (số phòng/sức chứa không đáp ứng)
     */
    function evaluateHotelForDemand(PDO $db, array $hotelRow, array $roomTypes, array $demand, ?array $availCache = null, ?array $priceCache = null): array
    {
        $adults   = (int)$demand['adults'];
        $children = (int)$demand['children'];
        $roomMode = (string)$demand['room_mode'];
        $reqRooms = $demand['rooms'] !== null ? (int)$demand['rooms'] : null;
        $status   = (string)($hotelRow['Trang_Thai'] ?? 'reference');
        $isActiveCommercial = ($status === 'active');

        // Lọc các loại phòng có dữ liệu sức chứa hợp lệ (phân biệt So_Tre_Em_Toi_Da = NULL 'chưa xác minh' với 0 'không cho phép TE')
        $validRooms = [];
        foreach ($roomTypes as $rt) {
            $maxA = isset($rt['So_Nguoi_Lon_Toi_Da']) ? (int)$rt['So_Nguoi_Lon_Toi_Da'] : 0;
            $rawC = $rt['So_Tre_Em_Toi_Da'] ?? null;
            $childUnverified = ($rawC === null || $rawC === '');
            $maxC = $childUnverified ? 0 : (int)$rawC;
            if ($maxA <= 0 || $maxC < 0) {
                continue;
            }
            $validRooms[] = [
                'id'               => (int)$rt['Ma_Loai_Phong'],
                'name'             => (string)$rt['Ten_Loai_Phong'],
                'max_a'            => $maxA,
                'max_c'            => $maxC,
                'child_unverified' => $childUnverified,
                'eff_max_c'        => $childUnverified ? 2 : $maxC,
                'declared_qty'     => max(0, (int)($rt['So_Luong_Phong'] ?? 0)),
                'price_hint'       => (float)($rt['Gia_Tham_Khao'] ?? 0),
                'raw'              => $rt,
            ];
        }

        // Nhóm C: Khách sạn thiếu dữ liệu loại phòng / sức chứa
        // Ngoại lệ E04/E08: nếu khách chọn thủ công 1 phòng cho >= 10 người, không gộp khách sạn thiếu dữ liệu vào kết quả phù hợp 1 phòng
        if (empty($validRooms)) {
            if ($roomMode === 'manual' && $reqRooms === 1 && ($adults + $children) >= 10) {
                return [
                    'tier'          => 'D',
                    'tier_label'    => 'Chưa xác minh sức chứa phòng lớn / nguyên căn',
                    'is_match'      => false,
                    'can_book_now'  => false,
                    'needs_confirm' => false,
                    'plans'         => [],
                    'best_plan'     => null,
                    'suggestions'   => [
                        'Nhu cầu sức chứa lớn trong 1 phòng chỉ xét cơ sở có dữ liệu nguyên căn/phòng tập thể xác minh. Hãy thử tăng số phòng hoặc chuyển sang Tự đề xuất phòng.',
                    ],
                    'display_price' => 0,
                ];
            }
            return [
                'tier'           => 'C',
                'tier_label'     => 'Chưa đủ dữ liệu · Cần tư vấn',
                'is_match'       => true,
                'can_book_now'   => false,
                'needs_confirm'  => true,
                'plans'          => [],
                'best_plan'      => null,
                'suggestions'    => [
                    'Gửi yêu cầu tư vấn để khách sạn kiểm tra hạng phòng & sức chứa thực tế.',
                ],
                'display_price'  => 0,
            ];
        }

        // Helper kiểm tra tồn phòng & giá thực tế (chỉ cho khách sạn active thương mại)
        $checkCommercialPlan = static function (array $roomCountsById) use ($db, $isActiveCommercial, $demand, $availCache, $priceCache): array {
            if (!$isActiveCommercial) {
                return ['verified' => false, 'total_price' => 0.0, 'avg_nightly' => 0.0, 'note' => 'Chờ khách sạn xác nhận'];
            }
            $sumNightly = 0.0;
            $sumTotal   = 0.0;
            foreach ($roomCountsById as $rid => $qty) {
                $av = ($availCache && isset($availCache[$rid]))
                    ? $availCache[$rid]
                    : checkRoomAvailability($db, $rid, $demand['checkin'], $demand['checkout'], $qty);
                if (empty($av['available'])) {
                    return ['verified' => false, 'total_price' => 0.0, 'avg_nightly' => 0.0, 'note' => 'Tồn phòng cần xác nhận'];
                }
                $pr = ($priceCache && isset($priceCache[$rid]))
                    ? $priceCache[$rid]
                    : calculateMultiNightRoomPrice($db, $rid, $demand['checkin'], $demand['checkout'], $qty);
                if (empty($pr['ok'])) {
                    return ['verified' => false, 'total_price' => 0.0, 'avg_nightly' => 0.0, 'note' => 'Giá cần xác nhận'];
                }
                $sumNightly += (float)$pr['avg_nightly_price'];
                $sumTotal   += (float)$pr['room_total'];
            }
            return ['verified' => true, 'total_price' => $sumTotal, 'avg_nightly' => $sumNightly, 'note' => 'Còn phòng xác minh'];
        };

        $plans = [];
        $maxSingleCapA = max(array_column($validRooms, 'max_a'));
        $maxSingleCapC = max(array_column($validRooms, 'max_c'));

        // Helper đóng gói 1 phương án
        $buildPlan = static function (string $planType, array $items, array $slots) use ($adults, $children, $checkCommercialPlan): ?array {
            $dist = boDistributeGuestsAcrossRooms($adults, $children, $slots);
            if ($dist === null) {
                return null;
            }
            $countsById = [];
            $totalRooms = 0;
            $partsLabel = [];
            foreach ($items as $it) {
                $countsById[$it['room']['id']] = ($countsById[$it['room']['id']] ?? 0) + $it['qty'];
                $totalRooms += $it['qty'];
                $partsLabel[] = $it['qty'] . ' × ' . $it['room']['name'];
            }
            $comm = $checkCommercialPlan($countsById);
            if (!empty($dist['requires_child_confirm'])) {
                $comm['verified']    = false;
                $comm['total_price'] = 0.0;
                $comm['avg_nightly'] = 0.0;
                $comm['note']        = 'Cần xác nhận chính sách trẻ em';
            }
            return [
                'type'                => $planType,
                'total_rooms'         => $totalRooms,
                'label'               => implode(' + ', $partsLabel),
                'items'               => $items,
                'counts_by_id'        => $countsById,
                'allocation'          => $dist['allocation'],
                'child_policy_notice' => $dist['child_policy_notice'],
                'verified_inventory'  => $comm['verified'],
                'avg_nightly'         => $comm['avg_nightly'],
                'total_price'         => $comm['total_price'],
                'status_note'         => $comm['note'],
                'primary_room_id'     => $items[0]['room']['id'],
            ];
        };

        if ($roomMode === 'auto') {
            // 1. Thử 1 phòng đơn / phòng gia đình / nguyên căn đủ sức chứa
            foreach ($validRooms as $vr) {
                $effC = $vr['eff_max_c'];
                if ($vr['max_a'] >= $adults && ($effC >= $children || ($vr['max_a'] + $effC) >= ($adults + $children))) {
                    $p = $buildPlan('single_room', [['room' => $vr, 'qty' => 1]], [$vr]);
                    if ($p !== null) {
                        $plans[] = $p;
                        break;
                    }
                }
            }

            // 2. Thử k phòng cùng 1 loại phòng (tối thiểu hóa k, không ép tách nhiều phòng thừa)
            $sortedDesc = $validRooms;
            usort($sortedDesc, static fn($a, $b) => ($b['max_a'] + $b['max_c']) <=> ($a['max_a'] + $a['max_c']));
            foreach ($sortedDesc as $vr) {
                $effC = $vr['eff_max_c'];
                $kNeedA = (int)ceil($adults / $vr['max_a']);
                $kNeedTotal = ($effC > 0)
                    ? max($kNeedA, (int)ceil($children / $effC))
                    : max($kNeedA, (int)ceil(($adults + $children) / max(1, $vr['max_a'])));
                $kNeed = max(1, $kNeedTotal);
                if ($kNeed > 50 || $kNeed === 1) {
                    continue;
                }
                if ($isActiveCommercial && $vr['declared_qty'] > 0 && $kNeed > $vr['declared_qty']) {
                    continue;
                }
                $slots = array_fill(0, $kNeed, $vr);
                $p = $buildPlan('multi_same_type', [['room' => $vr, 'qty' => $kNeed]], $slots);
                if ($p !== null) {
                    $plans[] = $p;
                    if (count($plans) >= 3) {
                        break;
                    }
                }
            }

            // 3. Thử tổ hợp nhiều loại phòng khác nhau (H04) nếu chưa có phương án hoặc cần thêm lựa chọn
            if (count($validRooms) >= 2 && count($plans) < 3) {
                $slots = [];
                $comboItems = [];
                $capA = 0;
                $capC = 0;
                foreach ($sortedDesc as $vr) {
                    if ($capA >= $adults && $capC >= $children) {
                        break;
                    }
                    $slots[] = $vr;
                    $comboItems[$vr['id']] = ['room' => $vr, 'qty' => ($comboItems[$vr['id']]['qty'] ?? 0) + 1];
                    $capA += $vr['max_a'];
                    $capC += $vr['eff_max_c'];
                }
                if ($capA >= $adults && ($capC >= $children || ($capA + $capC) >= ($adults + $children)) && count($comboItems) > 1) {
                    $p = $buildPlan('multi_mixed', array_values($comboItems), $slots);
                    if ($p !== null) {
                        $plans[] = $p;
                    }
                }
            }
        } else {
            // CHẾ ĐỘ THỦ CÔNG: Tôn trọng tuyệt đối $reqRooms
            $R = (int)$reqRooms;
            // 1. Thử R phòng của cùng 1 loại phòng
            foreach ($validRooms as $vr) {
                $effC = $vr['eff_max_c'];
                if ($vr['max_a'] * $R < $adults) {
                    continue;
                }
                if (($vr['max_a'] + $effC) * $R < ($adults + $children)) {
                    continue;
                }
                if ($isActiveCommercial && $vr['declared_qty'] > 0 && $R > $vr['declared_qty']) {
                    continue;
                }
                $slots = array_fill(0, $R, $vr);
                $p = $buildPlan('manual_same_type', [['room' => $vr, 'qty' => $R]], $slots);
                if ($p !== null) {
                    $plans[] = $p;
                    if (count($plans) >= 2) {
                        break;
                    }
                }
            }

            // 2. Nếu chưa đủ, thử tổ hợp R phòng từ nhiều loại phòng (VD: phòng lớn nhất trước)
            if (empty($plans) && $R <= 50) {
                $sortedDesc = $validRooms;
                usort($sortedDesc, static fn($a, $b) => ($b['max_a'] + $b['max_c']) <=> ($a['max_a'] + $a['max_c']));
                $biggest = $sortedDesc[0];
                $slots = array_fill(0, $R, $biggest);
                $p = $buildPlan('manual_fallback_cap', [['room' => $biggest, 'qty' => $R]], $slots);
                if ($p !== null) {
                    $plans[] = $p;
                }
            }
        }

        // Nhóm D: Không phù hợp nhu cầu hiện tại (VD: 20 người, 1 phòng khi max room cap là 6)
        if (empty($plans)) {
            $suggestedRooms = max(1, (int)ceil($adults / max(1, $maxSingleCapA)));
            $suggestions = [];
            if ($roomMode === 'manual' && $reqRooms !== null && $suggestedRooms > $reqRooms) {
                $suggestions[] = "Hạng phòng lớn nhất tại đây chứa tối đa {$maxSingleCapA} người lớn/phòng. Thử chia thành {$suggestedRooms} phòng hoặc chuyển sang Tự đề xuất phòng.";
            } else {
                $suggestions[] = 'Thử chuyển sang chế độ Tự đề xuất phòng hoặc gửi yêu cầu đặt phòng đoàn.';
            }
            return [
                'tier'          => 'D',
                'tier_label'    => 'Không phù hợp nhu cầu hiện tại',
                'is_match'      => false,
                'can_book_now'  => false,
                'needs_confirm' => false,
                'plans'         => [],
                'best_plan'     => null,
                'max_cap_room'  => $maxSingleCapA,
                'suggested_rooms' => $suggestedRooms,
                'suggestions'   => $suggestions,
                'display_price' => 0,
            ];
        }

        // Ưu tiên phương án có tồn phòng xác minh (Nhóm A) lên đầu, sau đó tới số phòng ít hơn
        usort($plans, static function ($a, $b) {
            if ($a['verified_inventory'] !== $b['verified_inventory']) {
                return $b['verified_inventory'] <=> $a['verified_inventory'];
            }
            return $a['total_rooms'] <=> $b['total_rooms'];
        });
        $best = $plans[0];

        if ($best['verified_inventory']) {
            return [
                'tier'          => 'A',
                'tier_label'    => 'Phù hợp sức chứa · Có phòng xác minh',
                'is_match'      => true,
                'can_book_now'  => true,
                'needs_confirm' => false,
                'plans'         => $plans,
                'best_plan'     => $best,
                'suggestions'   => [],
                'display_price' => $best['avg_nightly'],
            ];
        }

        return [
            'tier'          => 'B',
            'tier_label'    => 'Sức chứa phù hợp · Cần xác nhận phòng',
            'is_match'      => true,
            'can_book_now'  => false,
            'needs_confirm' => true,
            'plans'         => $plans,
            'best_plan'     => $best,
            'suggestions'   => [],
            'display_price' => 0,
        ];
    }
}

if (!function_exists('resolveRadiusParam')) {
    /**
     * Chuẩn hóa bộ lọc bán kính (5, 10, 20, 50 km hoặc null = Toàn quốc).
     * Mặc định 10 km khi đang tìm "Khách sạn gần tôi" (near_me=1).
     */
    function resolveRadiusParam(array $src, bool $isNearMe): ?float
    {
        if (array_key_exists('radius', $src) && $src['radius'] !== '') {
            $raw = strtolower(trim((string)$src['radius']));
            if ($raw === 'all' || $raw === '0') {
                return null;
            }
            if (is_numeric($raw)) {
                $val = (float)$raw;
                if (in_array((int)$val, [5, 10, 20, 50], true)) {
                    return $val;
                }
            }
        }
        return $isNearMe ? 10.0 : null;
    }
}

if (!function_exists('filterHotelsByRadius')) {
    /**
     * Lọc danh sách khách sạn theo bán kính đường chim bay (km) tính từ tọa độ đã chọn.
     */
    function filterHotelsByRadius(array $hotels, array $destState, ?float $radiusKm): array
    {
        if ($radiusKm === null || empty($destState['has_destination']) || empty($destState['valid'])) {
            return $hotels;
        }
        $out = [];
        foreach ($hotels as $h) {
            if (($h['Trang_Thai_Khoang_Cach'] ?? '') !== 'valid' || !isset($h['Khoang_Cach_Km']) || $h['Khoang_Cach_Km'] === null) {
                continue;
            }
            if ((float)$h['Khoang_Cach_Km'] <= $radiusKm) {
                $out[] = $h;
            }
        }
        return $out;
    }
}
