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

        // 6. Bộ lọc loại giường & hạng phòng (BC176)
        $rawBedSrc = $src['bed_types'] ?? ($src['bed_type'] ?? ($src['bed_preference'] ?? []));
        if (function_exists('boNormalizeBedTypes')) {
            $bedTypes = boNormalizeBedTypes($rawBedSrc);
        } else {
            $allowedBeds = ['double', 'twin', 'king', 'family', 'multi_bed', 'connecting', 'extra_bed', 'large_group', 'single', 'queen', 'bunk', 'sofa_bed'];
            $tmpBeds = is_array($rawBedSrc) ? $rawBedSrc : (trim((string)$rawBedSrc) !== '' ? explode(',', (string)$rawBedSrc) : []);
            $bedTypes = array_values(array_unique(array_filter(array_map(static fn($x) => strtolower(trim((string)$x)), $tmpBeds), static fn($x) => in_array($x, $allowedBeds, true))));
        }
        $rawBedMode = strtolower(trim((string)($src['bed_mode'] ?? '')));
        $bedMode = in_array($rawBedMode, ['required', 'preferred'], true)
            ? $rawBedMode
            : (!empty($bedTypes) ? 'required' : 'required');

        // Nhu cầu phòng/giường chặt: khi khách chọn rõ số phòng manual, hoặc >2 người lớn, hoặc có trẻ em, hoặc lọc giường bắt buộc
        $hasStrictRoomDemand = ($roomMode === 'manual')
            || ($adults > 2)
            || ($children > 0)
            || (!empty($bedTypes) && $bedMode === 'required');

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
        if (!empty($bedTypes)) {
            $urlParams['bed_types'] = $bedTypes;
            $urlParams['bed_mode']  = $bedMode;
        }

        return [
            'checkin'                => $checkin,
            'checkout'               => $checkout,
            'nights'                 => $nights,
            'using_default_dates'    => $usingDefaultDates,
            'date_valid'             => $dateValid,
            'adults'                 => $adults,
            'children'               => $children,
            'total_guests'           => $totalGuests,
            'child_ages'             => $childAges,
            'missing_child_ages'     => $missingChildAges,
            'has_infant'             => $hasInfant,
            'room_mode'              => $roomMode,
            'rooms'                  => $rooms,
            'room_alloc'             => $roomAlloc,
            'child_only_room'        => $childOnlyRoom,
            'is_group_request'       => $isGroupRequest,
            'bed_types'              => $bedTypes,
            'bed_mode'               => $bedMode,
            'has_strict_room_demand' => $hasStrictRoomDemand,
            'summary_label'          => $summaryLabel,
            'errors'                 => $errors,
            'warnings'               => $warnings,
            'url_params'             => $urlParams,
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
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $allRoomIds = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $rows);
        $bedConfigs = function_exists('boGetRoomBedConfigsBatch')
            ? boGetRoomBedConfigsBatch($db, $allRoomIds)
            : [];
        $grouped = [];
        foreach ($rows as $row) {
            $rid = (int)$row['Ma_Loai_Phong'];
            $bCfg = $bedConfigs[$rid] ?? null;
            $row['_bed_config']     = $bCfg;
            $row['_bed_tags']       = function_exists('boBuildRoomBedTags') ? boBuildRoomBedTags($row, $bCfg) : [];
            $row['_bed_summary_vi'] = function_exists('boFormatRoomBedSummaryVi')
                ? boFormatRoomBedSummaryVi($row, $bCfg, false)
                : trim((string)($row['Loai_Giuong'] ?? ''));
            $grouped[(int)$row['Ma_Khach_San']][] = $row;
        }
        return $grouped;
    }
}

if (!function_exists('boDistributeGuestsAcrossRooms')) {
    /**
     * [BC176] Chia đều người lớn & trẻ em vào K phòng tuân thủ tuyệt đối:
     * - SUM(adults) == $adults, SUM(children) == $children
     * - Mỗi phòng: adults <= max_a, children <= max_c (không mặc định NULL->2 ở chế độ bookable!),
     *   và (adults + children) <= max_total (Tong_Suc_Chua_Toi_Da).
     * - Không phòng nào chỉ có trẻ em khi $adults >= K.
     */
    function boDistributeGuestsAcrossRooms(int $adults, int $children, array $roomSlots, bool $strictBookable = false): ?array
    {
        $k = count($roomSlots);
        if ($k < 1) {
            return null;
        }
        $totalMaxA = 0;
        $totalMaxC = 0;
        $totalCapAll = 0;
        foreach ($roomSlots as $s) {
            $ma = max(1, (int)$s['max_a']);
            $mc = max(0, (int)$s['max_c']);
            $mt = isset($s['max_total']) && (int)$s['max_total'] > 0
                ? (int)$s['max_total']
                : ($ma + $mc);
            $totalMaxA += $ma;
            $totalMaxC += $mc;
            $totalCapAll += $mt;
        }
        if ($adults > $totalMaxA || ($adults + $children) > $totalCapAll) {
            // Ngoại lệ chỉ cho chế độ tham khảo khi chính sách trẻ em chưa xác minh (không bao giờ cho bookable!)
            if ($strictBookable || $adults > $totalMaxA) {
                return null;
            }
        }
        if ($strictBookable && $children > $totalMaxC) {
            return null;
        }

        $alloc = [];
        for ($i = 0; $i < $k; $i++) {
            $ma = max(1, (int)$roomSlots[$i]['max_a']);
            $mc = max(0, (int)$roomSlots[$i]['max_c']);
            $mt = isset($roomSlots[$i]['max_total']) && (int)$roomSlots[$i]['max_total'] > 0
                ? (int)$roomSlots[$i]['max_total']
                : ($ma + $mc);
            $alloc[$i] = [
                'room_index'       => $i + 1,
                'room_type_id'     => $roomSlots[$i]['id'],
                'room_type_name'   => $roomSlots[$i]['name'],
                'adults'           => 0,
                'children'         => 0,
                'max_a'            => $ma,
                'max_c'            => $mc,
                'max_total'        => $mt,
                'child_unverified' => !empty($roomSlots[$i]['child_unverified']),
            ];
        }

        $remA = $adults;
        // Pass 1: 1 người lớn mỗi phòng nếu còn (tránh phòng chỉ có trẻ em)
        for ($i = 0; $i < $k && $remA > 0; $i++) {
            if ($alloc[$i]['max_a'] >= 1) {
                $alloc[$i]['adults'] = 1;
                $remA--;
            }
        }
        // Pass 2: rải đều phần người lớn còn lại ưu tiên phòng còn dư sức chứa lớn hơn
        while ($remA > 0) {
            $placed = false;
            for ($i = 0; $i < $k && $remA > 0; $i++) {
                if ($alloc[$i]['adults'] < $alloc[$i]['max_a'] && $alloc[$i]['adults'] < $alloc[$i]['max_total']) {
                    $alloc[$i]['adults']++;
                    $remA--;
                    $placed = true;
                }
            }
            if (!$placed) {
                return null;
            }
        }

        // Phân bổ trẻ em tuân thủ chặt max_c & max_total (đồng bộ 100% với Checkout & Flask AI)
        $remC = $children;
        $usedUnverifiedChild = false;
        while ($remC > 0) {
            $placed = false;
            // Ưu tiên đặt vào phòng có max_c > 0 và còn trống tổng sức chứa
            for ($i = 0; $i < $k && $remC > 0; $i++) {
                if ($alloc[$i]['child_unverified'] && $strictBookable) {
                    continue;
                }
                if ($alloc[$i]['children'] < $alloc[$i]['max_c']
                    && ($alloc[$i]['adults'] + $alloc[$i]['children']) < $alloc[$i]['max_total']
                ) {
                    $alloc[$i]['children']++;
                    $remC--;
                    $placed = true;
                }
            }
            // Chỉ khi KHÔNG phải bookable & phòng chưa xác minh chính sách trẻ em (NULL): cho giữ ở trạng thái cần khách sạn xác nhận
            if (!$placed && !$strictBookable) {
                for ($i = 0; $i < $k && $remC > 0; $i++) {
                    if ($alloc[$i]['child_unverified'] && $alloc[$i]['children'] < 2) {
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

        // Kiểm tra lại invariant không có phòng chỉ trẻ em nếu adults >= k
        if ($adults >= $k) {
            foreach ($alloc as $sl) {
                if ($sl['adults'] < 1 && $sl['children'] > 0) {
                    return null;
                }
            }
        }

        $notice = $usedUnverifiedChild
            ? 'Chính sách trẻ em chưa xác minh từ nguồn công bố — cần khách sạn xác nhận khi đặt phòng.'
            : '';

        return [
            'allocation'             => $alloc,
            'child_policy_notice'    => $notice,
            'requires_child_confirm' => $usedUnverifiedChild,
        ];
    }
}

if (!function_exists('boEvaluateComboBedMatch')) {
    /**
     * [BC176] Kiểm tra mức độ khớp cấu hình giường của tổ hợp phòng (1 phòng hoặc K phòng hỗn hợp).
     *
     * @return array{ok:bool,ratio:float}
     */
    function boEvaluateComboBedMatch(array $items, array $requestedBedTypes, string $bedMode): array
    {
        if (empty($requestedBedTypes)) {
            return ['ok' => true, 'ratio' => 1.0];
        }
        $totalRooms = 0;
        $totalCap = 0;
        $coveredTokens = [];
        $roomsMatchingAny = 0;

        foreach ($items as $it) {
            $r = $it['room'];
            $q = max(1, (int)$it['qty']);
            $tags = is_array($r['bed_tags'] ?? null) ? $r['bed_tags'] : [];
            $totalRooms += $q;
            $totalCap += (int)$r['max_total'] * $q;

            $matchedCount = 0;
            foreach ($requestedBedTypes as $tok) {
                if (in_array($tok, $tags, true)) {
                    $coveredTokens[$tok] = true;
                    $matchedCount++;
                }
            }
            if ($matchedCount > 0) {
                $roomsMatchingAny += $q;
            }
        }

        // large_group được xem là đạt khi 1 phòng >=5 hoặc tổng sức chứa tổ hợp >=6
        if (in_array('large_group', $requestedBedTypes, true) && $totalCap >= 6) {
            $coveredTokens['large_group'] = true;
        }

        $reqCount = count($requestedBedTypes);
        $covRatio = $reqCount > 0 ? (count($coveredTokens) / $reqCount) : 1.0;
        $roomRatio = $totalRooms > 0 ? ($roomsMatchingAny / $totalRooms) : 0.0;
        $scoreRatio = round(0.65 * $covRatio + 0.35 * $roomRatio, 4);

        if ($bedMode !== 'required') {
            return ['ok' => true, 'ratio' => $scoreRatio];
        }

        // Hard constraint (bed_mode === 'required'):
        // - 1 phòng: phòng đó phải khớp TẤT CẢ các token giường yêu cầu
        // - >=2 phòng: MỌI token yêu cầu phải được phủ bởi >=1 phòng trong tổ hợp,
        //   VÀ mọi phòng trong tổ hợp phải khớp >=1 token (nếu yêu cầu không chỉ gồm 'large_group')
        if (count($coveredTokens) < $reqCount) {
            return ['ok' => false, 'ratio' => $scoreRatio];
        }
        $nonGroupTokens = array_values(array_filter($requestedBedTypes, static fn($t) => $t !== 'large_group'));
        if ($totalRooms === 1) {
            $singleTags = is_array($items[0]['room']['bed_tags'] ?? null) ? $items[0]['room']['bed_tags'] : [];
            foreach ($nonGroupTokens as $tok) {
                if (!in_array($tok, $singleTags, true)) {
                    return ['ok' => false, 'ratio' => $scoreRatio];
                }
            }
            return ['ok' => true, 'ratio' => 1.0];
        }

        if (!empty($nonGroupTokens)) {
            foreach ($items as $it) {
                $rTags = is_array($it['room']['bed_tags'] ?? null) ? $it['room']['bed_tags'] : [];
                $hit = false;
                foreach ($nonGroupTokens as $tok) {
                    if (in_array($tok, $rTags, true)) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    return ['ok' => false, 'ratio' => $scoreRatio];
                }
            }
        }
        return ['ok' => true, 'ratio' => $scoreRatio];
    }
}

if (!function_exists('evaluateHotelForDemand')) {
    /**
     * [BC176] Đánh giá 1 khách sạn theo $demand (adults, children, room_mode auto/manual, rooms, bed_types, bed_mode)
     * với bộ giải tổ hợp phòng xác định (homogeneous & heterogeneous) dựa trên tồn kho PHONG_TON thực tế từng đêm.
     *
     * Nhóm kết quả:
     * - A: Phù hợp sức chứa & giường, tồn phòng & giá xác minh đủ toàn kỳ lưu trú
     * - B: Phù hợp sức chứa & giường, chờ xác nhận (khách sạn reference có hạng phòng hoặc thiếu PHONG_TON)
     * - C: Khách sạn reference chưa công bố phòng (chỉ giữ khi duyệt danh mục thường, KHÔNG giữ khi lọc chặt phòng/giường/đặt ngay)
     * - D: Không phù hợp nhu cầu hiện tại (bị loại khỏi danh sách chính, 0 silent fallback)
     */
    function evaluateHotelForDemand(PDO $db, array $hotelRow, array $roomTypes, array $demand, ?array $availCache = null, ?array $priceCache = null): array
    {
        $adults       = (int)$demand['adults'];
        $children     = (int)$demand['children'];
        $totalGuests  = $adults + $children;
        $roomMode     = (string)$demand['room_mode'];
        $reqRooms     = $demand['rooms'] !== null ? (int)$demand['rooms'] : null;
        $bedTypes     = is_array($demand['bed_types'] ?? null) ? $demand['bed_types'] : [];
        $bedMode      = (string)($demand['bed_mode'] ?? 'required');
        $strictDemand = !empty($demand['has_strict_room_demand'])
            || ($roomMode === 'manual')
            || ($adults > 2)
            || ($children > 0)
            || (!empty($bedTypes) && $bedMode === 'required');
        $status       = (string)($hotelRow['Trang_Thai'] ?? 'reference');
        $isActiveCommercial = ($status === 'active');

        // 1. Nạp sức chứa, giường cấu trúc, và kiểm tra tồn kho + giá thực tế 1 lần/loại phòng (tránh lặp query)
        $validRooms = [];
        foreach ($roomTypes as $rt) {
            $rid  = (int)$rt['Ma_Loai_Phong'];
            $maxA = isset($rt['So_Nguoi_Lon_Toi_Da']) ? (int)$rt['So_Nguoi_Lon_Toi_Da'] : 0;
            $rawC = $rt['So_Tre_Em_Toi_Da'] ?? null;
            $childUnverified = ($rawC === null || $rawC === '');
            $maxC = $childUnverified ? 0 : max(0, (int)$rawC);
            if ($maxA <= 0) {
                continue;
            }
            $rawTotal = $rt['Tong_Suc_Chua_Toi_Da'] ?? null;
            $maxTotal = ($rawTotal !== null && $rawTotal !== '' && (int)$rawTotal > 0)
                ? max($maxA, (int)$rawTotal)
                : ($maxA + $maxC);

            $bedCfg = $rt['_bed_config'] ?? null;
            $bedTags = is_array($rt['_bed_tags'] ?? null)
                ? $rt['_bed_tags']
                : (function_exists('boBuildRoomBedTags') ? boBuildRoomBedTags($rt, $bedCfg) : []);
            $bedSummaryVi = (string)($rt['_bed_summary_vi'] ?? (
                function_exists('boFormatRoomBedSummaryVi')
                    ? boFormatRoomBedSummaryVi($rt, $bedCfg, false)
                    : trim((string)($rt['Loai_Giuong'] ?? ''))
            ));

            $liveAvail = 0;
            $oneNightAvg = 0.0;
            $oneStayTotal = 0.0;
            $liveVerified = false;
            if ($isActiveCommercial) {
                $av = ($availCache && isset($availCache[$rid]))
                    ? $availCache[$rid]
                    : checkRoomAvailability($db, $rid, $demand['checkin'], $demand['checkout'], 1);
                $liveAvail = !empty($av['available']) ? max(0, (int)($av['min_available'] ?? 0)) : 0;
                if ($liveAvail > 0) {
                    $pr = ($priceCache && isset($priceCache[$rid]))
                        ? $priceCache[$rid]
                        : calculateMultiNightRoomPrice($db, $rid, $demand['checkin'], $demand['checkout'], 1);
                    if (!empty($pr['ok'])) {
                        $liveVerified = true;
                        $oneNightAvg  = (float)$pr['avg_nightly_price'];
                        $oneStayTotal = (float)$pr['room_total'];
                    }
                }
            }

            $declaredQty = max(0, (int)($rt['So_Luong_Phong'] ?? 0));
            $maxQtyCap = $isActiveCommercial
                ? ($liveVerified ? min(20, $liveAvail) : 0)
                : ($declaredQty > 0 ? min(20, $declaredQty) : 10);

            $validRooms[] = [
                'id'               => $rid,
                'name'             => (string)$rt['Ten_Loai_Phong'],
                'max_a'            => $maxA,
                'max_c'            => $maxC,
                'max_total'        => $maxTotal,
                'child_unverified' => $childUnverified,
                'declared_qty'     => $declaredQty,
                'live_avail'       => $liveAvail,
                'live_verified'    => $liveVerified,
                'max_qty_cap'      => $maxQtyCap,
                'one_night_avg'    => $oneNightAvg,
                'one_stay_total'   => $oneStayTotal,
                'price_hint'       => $oneNightAvg > 0 ? $oneNightAvg : (float)($rt['Gia_Tham_Khao'] ?? 0),
                'bed_config'       => $bedCfg,
                'bed_tags'         => $bedTags,
                'bed_summary_vi'   => $bedSummaryVi,
                'raw'              => $rt,
            ];
        }

        // 2. Khách sạn không có loại phòng nào (167 khách sạn reference mới đã xác minh, 0 phòng giả!)
        if (empty($validRooms)) {
            if ($strictDemand || $isActiveCommercial) {
                return [
                    'tier'            => 'D',
                    'tier_label'      => 'Chưa có danh mục phòng đáp ứng bộ lọc hiện tại',
                    'is_match'        => false,
                    'can_book_now'    => false,
                    'needs_confirm'   => false,
                    'plans'           => [],
                    'best_plan'       => null,
                    'max_cap_room'    => 0,
                    'suggested_rooms' => max(1, (int)ceil($adults / 2)),
                    'suggestions'     => [
                        'Cơ sở này chưa mở bán phòng trực tuyến theo bộ lọc phòng/giường chặt hiện tại.',
                    ],
                    'display_price'   => 0,
                ];
            }
            return [
                'tier'          => 'C',
                'tier_label'    => 'Chưa mở đặt trực tuyến · Liên hệ đối tác',
                'is_match'      => true,
                'can_book_now'  => false,
                'needs_confirm' => true,
                'plans'         => [],
                'best_plan'     => null,
                'suggestions'   => [
                    'Chưa mở đặt trực tuyến · Liên hệ đối tác để kiểm tra phòng trống.',
                ],
                'display_price' => 0,
            ];
        }

        $maxSingleCapA = max(array_column($validRooms, 'max_a'));

        // Helper đóng gói 1 phương án tổ hợp phòng
        $buildPlan = static function (array $countsByIdx, array $pool) use ($adults, $children, $isActiveCommercial, $bedTypes, $bedMode): ?array {
            $items = [];
            $slots = [];
            $countsById = [];
            $totalRooms = 0;
            $partsLabel = [];
            $bedParts   = [];
            $allVerified = $isActiveCommercial;
            $sumNightly = 0.0;
            $sumTotal   = 0.0;
            $totalMaxA  = 0;
            $totalMaxC  = 0;
            $totalCap   = 0;

            foreach ($countsByIdx as $idx => $qty) {
                if ($qty <= 0) continue;
                $vr = $pool[$idx];
                if ($isActiveCommercial && (!$vr['live_verified'] || $qty > $vr['live_avail'])) {
                    $allVerified = false;
                }
                $items[] = ['room' => $vr, 'qty' => $qty];
                $countsById[$vr['id']] = $qty;
                $totalRooms += $qty;
                $partsLabel[] = $qty . ' × ' . $vr['name'];
                if ($vr['bed_summary_vi'] !== '') {
                    $bedParts[] = ($qty > 1 ? ($qty . ' phòng × ') : '') . $vr['bed_summary_vi'];
                }
                for ($s = 0; $s < $qty; $s++) {
                    $slots[] = $vr;
                }
                $totalMaxA += $vr['max_a'] * $qty;
                $totalMaxC += $vr['max_c'] * $qty;
                $totalCap  += $vr['max_total'] * $qty;
                if ($allVerified) {
                    $sumNightly += $vr['one_night_avg'] * $qty;
                    $sumTotal   += $vr['one_stay_total'] * $qty;
                }
            }
            if ($totalRooms < 1) {
                return null;
            }
            // Với khách sạn thương mại active: KHÔNG trả phương án vượt tồn kho thực tế PHONG_TON
            if ($isActiveCommercial && !$allVerified) {
                return null;
            }

            $bedCheck = boEvaluateComboBedMatch($items, $bedTypes, $bedMode);
            if (!$bedCheck['ok']) {
                return null;
            }

            $dist = boDistributeGuestsAcrossRooms($adults, $children, $slots, $isActiveCommercial);
            if ($dist === null) {
                return null;
            }
            if (!empty($dist['requires_child_confirm'])) {
                $allVerified = false;
                $sumNightly  = 0.0;
                $sumTotal    = 0.0;
            }

            $allocMode = ($totalRooms === 1)
                ? 'single_room'
                : (count($items) === 1 ? 'multi_room_homogeneous' : 'multi_room_heterogeneous');

            return [
                'type'                => $allocMode,
                'allocation_mode'     => $allocMode,
                'total_rooms'         => $totalRooms,
                'label'               => implode(' + ', $partsLabel),
                'bed_summary_vi'      => implode(' + ', $bedParts),
                'bed_match_ratio'     => $bedCheck['ratio'],
                'items'               => $items,
                'counts_by_id'        => $countsById,
                'checkout_items'      => $countsById,
                'total_max_adults'    => $totalMaxA,
                'total_max_children'  => $totalMaxC,
                'total_max_capacity'  => $totalCap,
                'allocation'          => $dist['allocation'],
                'child_policy_notice' => $dist['child_policy_notice'],
                'verified_inventory'  => $allVerified,
                'avg_nightly'         => $allVerified ? $sumNightly : 0.0,
                'total_price'         => $allVerified ? $sumTotal : 0.0,
                'status_note'         => $allVerified ? 'Còn phòng xác minh' : 'Chờ khách sạn xác nhận',
                'primary_room_id'     => $items[0]['room']['id'],
            ];
        };

        // Pool các phòng có khả năng cấp ít nhất 1 phòng
        $candidatePool = array_values(array_filter($validRooms, static fn($vr) => $vr['max_qty_cap'] >= 1));
        if (empty($candidatePool)) {
            $candidatePool = $isActiveCommercial ? [] : $validRooms;
        }

        // Sắp xếp pool theo sức chứa giảm dần (để nhánh-cận pruning hiệu quả nhất)
        usort($candidatePool, static function ($a, $b) {
            if ($a['max_a'] !== $b['max_a']) return $b['max_a'] <=> $a['max_a'];
            if ($a['max_total'] !== $b['max_total']) return $b['max_total'] <=> $a['max_total'];
            return ($a['price_hint'] <=> $b['price_hint']);
        });

        // Bộ giải K phòng xác định (Branch-and-Bound cho K=2..6, Greedy-DP cho K=7..20)
        $solveExactK = static function (int $K) use ($candidatePool, $adults, $children, $totalGuests, $buildPlan): array {
            $m = count($candidatePool);
            if ($m === 0 || $K < 1 || $K > 50) {
                return [];
            }
            $found = [];

            if ($K === 1) {
                foreach ($candidatePool as $idx => $vr) {
                    if ($vr['max_a'] < $adults) continue;
                    $p = $buildPlan([$idx => 1], $candidatePool);
                    if ($p !== null) {
                        $found[] = $p;
                    }
                }
                return $found;
            }

            // Tiền tính suffix max để cắt nhánh O(1)
            $sufMaxA = array_fill(0, $m + 1, 0);
            $sufMaxT = array_fill(0, $m + 1, 0);
            $sufCapSlots = array_fill(0, $m + 1, 0);
            for ($i = $m - 1; $i >= 0; $i--) {
                $sufMaxA[$i] = max($candidatePool[$i]['max_a'], $sufMaxA[$i + 1]);
                $sufMaxT[$i] = max($candidatePool[$i]['max_total'], $sufMaxT[$i + 1]);
                $sufCapSlots[$i] = $candidatePool[$i]['max_qty_cap'] + $sufCapSlots[$i + 1];
            }
            if ($sufCapSlots[0] < $K) {
                return [];
            }

            if ($K <= 6) {
                $statesVisited = 0;
                $maxStates = 1500;
                $current = [];
                $dfs = static function (int $idx, int $remK, int $curA, int $curT) use (
                    &$dfs, &$statesVisited, $maxStates, $m, $candidatePool,
                    $sufMaxA, $sufMaxT, $sufCapSlots, $adults, $totalGuests, &$current, &$found, $buildPlan
                ): void {
                    if ($statesVisited >= $maxStates || count($found) >= 24) {
                        return;
                    }
                    $statesVisited++;

                    if ($remK === 0) {
                        if ($curA >= $adults && $curT >= $totalGuests) {
                            $p = $buildPlan($current, $candidatePool);
                            if ($p !== null) {
                                $found[] = $p;
                            }
                        }
                        return;
                    }
                    if ($idx >= $m) {
                        return;
                    }
                    if ($sufCapSlots[$idx] < $remK) {
                        return;
                    }
                    if ($curA + $remK * $sufMaxA[$idx] < $adults) {
                        return;
                    }
                    if ($curT + $remK * $sufMaxT[$idx] < $totalGuests) {
                        return;
                    }

                    $vr = $candidatePool[$idx];
                    $maxTake = min($remK, (int)$vr['max_qty_cap']);
                    // Thử lấy nhiều -> ít (hoặc ít -> nhiều) để tìm đủ cả đồng nhất & hỗn hợp
                    for ($q = $maxTake; $q >= 0; $q--) {
                        if ($q > 0) {
                            $current[$idx] = $q;
                        } else {
                            unset($current[$idx]);
                        }
                        $dfs(
                            $idx + 1,
                            $remK - $q,
                            $curA + $q * $vr['max_a'],
                            $curT + $q * $vr['max_total']
                        );
                    }
                    unset($current[$idx]);
                };
                $dfs(0, $K, 0, 0);
                return $found;
            }

            // K = 7..50: Greedy packing theo sức chứa/giá dưới giới hạn max_qty_cap
            $counts = [];
            $remK = $K;
            foreach ($candidatePool as $idx => $vr) {
                if ($remK <= 0) break;
                $take = min($remK, (int)$vr['max_qty_cap']);
                if ($take > 0) {
                    $counts[$idx] = $take;
                    $remK -= $take;
                }
            }
            if ($remK === 0) {
                $p = $buildPlan($counts, $candidatePool);
                if ($p !== null) {
                    $found[] = $p;
                }
            }
            return $found;
        };

        $plans = [];
        if ($roomMode === 'auto') {
            // 1) Thử 1 phòng đơn lẻ trước
            $plans = array_merge($plans, $solveExactK(1));
            // 2) Tính số phòng tối thiểu cần thiết nếu 1 phòng không đủ hoặc cần phương án ghép nhiều phòng
            $minNeedK = max(2, (int)ceil($adults / max(1, $maxSingleCapA)));
            if (empty($plans)) {
                $maxTryK = min(6, $minNeedK + 1);
                for ($kTry = $minNeedK; $kTry <= $maxTryK; $kTry++) {
                    $kPlans = $solveExactK($kTry);
                    if (!empty($kPlans)) {
                        $plans = array_merge($plans, $kPlans);
                        break;
                    }
                }
                if (empty($plans) && $minNeedK > 6 && $minNeedK <= 20) {
                    $plans = array_merge($plans, $solveExactK($minNeedK));
                }
            }
        } else {
            // CHẾ ĐỘ THỦ CÔNG: tôn trọng TUYỆT ĐỐI số phòng $reqRooms (không bao giờ tự đổi sang K khác!)
            $plans = $solveExactK((int)$reqRooms);
        }

        // Nhóm D: Không có phương án hợp lệ nào (ZERO silent fallback!)
        if (empty($plans)) {
            $suggestedRooms = max(1, (int)ceil($adults / max(1, $maxSingleCapA)));
            $suggestions = [];
            if ($roomMode === 'manual' && $reqRooms !== null && $suggestedRooms > $reqRooms) {
                $suggestions[] = "Hạng phòng lớn nhất tại đây chứa tối đa {$maxSingleCapA} người lớn/phòng. Thử đổi sang {$suggestedRooms} phòng hoặc chuyển sang Tự đề xuất phòng.";
            } elseif (!empty($bedTypes) && $bedMode === 'required') {
                $suggestions[] = 'Không có hạng phòng khớp cấu hình giường bắt buộc — hãy thử đổi sang chế độ "Ưu tiên" hoặc bỏ bớt tiêu chí giường.';
            } else {
                $suggestions[] = 'Thử thay đổi số phòng, ngày lưu trú hoặc chuyển sang chế độ Tự đề xuất phòng.';
            }
            return [
                'tier'            => 'D',
                'tier_label'      => 'Không phù hợp nhu cầu hiện tại',
                'is_match'        => false,
                'can_book_now'    => false,
                'needs_confirm'   => false,
                'plans'           => [],
                'best_plan'       => null,
                'max_cap_room'    => $maxSingleCapA,
                'suggested_rooms' => $suggestedRooms,
                'suggestions'     => $suggestions,
                'display_price'   => 0,
            ];
        }

        // Xếp hạng phương án tốt nhất:
        // 1. Có tồn phòng & giá xác minh (verified_inventory)
        // 2. Độ khớp giường (bed_match_ratio) cao hơn (đặc biệt hữu ích cho bed_mode='preferred')
        // 3. Ít phòng hơn (ở chế độ auto)
        // 4. Độ vừa vặn sức chứa (ít dư thừa quá mức) & giá tốt nhất
        usort($plans, static function ($a, $b) use ($adults, $children): int {
            if ($a['verified_inventory'] !== $b['verified_inventory']) {
                return $b['verified_inventory'] <=> $a['verified_inventory'];
            }
            if (abs((float)$a['bed_match_ratio'] - (float)$b['bed_match_ratio']) > 0.001) {
                return $b['bed_match_ratio'] <=> $a['bed_match_ratio'];
            }
            if ($a['total_rooms'] !== $b['total_rooms']) {
                return $a['total_rooms'] <=> $b['total_rooms'];
            }
            $wasteA = max(0, (int)$a['total_max_adults'] - $adults) + max(0, (int)$a['total_max_capacity'] - ($adults + $children));
            $wasteB = max(0, (int)$b['total_max_adults'] - $adults) + max(0, (int)$b['total_max_capacity'] - ($adults + $children));
            $priceA = (float)$a['total_price'];
            $priceB = (float)$b['total_price'];
            if ($priceA > 0 && $priceB > 0 && abs($priceA - $priceB) > 1.0) {
                return $priceA <=> $priceB;
            }
            if ($wasteA !== $wasteB) {
                return $wasteA <=> $wasteB;
            }
            return count($a['items']) <=> count($b['items']);
        });

        // Giữ tối đa 4 phương án đa dạng nhất (ưu tiên có cả đồng nhất & hỗn hợp nếu đều tồn tại)
        $diversePlans = [$plans[0]];
        $seenLabels = [$plans[0]['label'] => true];
        $hasMixed = ($plans[0]['allocation_mode'] === 'multi_room_heterogeneous');
        foreach ($plans as $cand) {
            if (count($diversePlans) >= 4) break;
            if (isset($seenLabels[$cand['label']])) continue;
            if (!$hasMixed && $cand['allocation_mode'] === 'multi_room_heterogeneous') {
                $diversePlans[] = $cand;
                $seenLabels[$cand['label']] = true;
                $hasMixed = true;
            }
        }
        foreach ($plans as $cand) {
            if (count($diversePlans) >= 4) break;
            if (isset($seenLabels[$cand['label']])) continue;
            $diversePlans[] = $cand;
            $seenLabels[$cand['label']] = true;
        }
        $best = $diversePlans[0];

        // [BC176 DEF-CUST-BC176-02] Bản đồ giá xác minh theo chữ ký tổ hợp phòng để hotel-card.php
        // đối chiếu chính xác với gợi ý AI (không mâu thuẫn giá & không truy vấn DB thêm).
        $planPricesBySig = [];
        foreach ($plans as $pLookup) {
            $pSig = boBuildComboSignatureFromPlan($pLookup);
            if (empty($pSig)) {
                continue;
            }
            $sigKey = json_encode($pSig, JSON_UNESCAPED_UNICODE);
            if (!is_string($sigKey) || isset($planPricesBySig[$sigKey])) {
                continue;
            }
            $planPricesBySig[$sigKey] = [
                'label'              => (string)($pLookup['label'] ?? ''),
                'total_rooms'        => (int)($pLookup['total_rooms'] ?? 1),
                'verified_inventory' => !empty($pLookup['verified_inventory']),
                'avg_nightly'        => (float)($pLookup['avg_nightly'] ?? 0.0),
                'total_price'        => (float)($pLookup['total_price'] ?? 0.0),
            ];
        }

        if ($best['verified_inventory']) {
            return [
                'tier'               => 'A',
                'tier_label'         => 'Phù hợp sức chứa · Có phòng xác minh',
                'is_match'           => true,
                'can_book_now'       => true,
                'needs_confirm'      => false,
                'plans'              => $diversePlans,
                'best_plan'          => $best,
                'plan_prices_by_sig' => $planPricesBySig,
                'suggestions'        => [],
                'display_price'      => $best['avg_nightly'],
            ];
        }

        return [
            'tier'               => 'B',
            'tier_label'         => 'Sức chứa phù hợp · Cần xác nhận phòng',
            'is_match'           => true,
            'can_book_now'       => false,
            'needs_confirm'      => true,
            'plans'              => $diversePlans,
            'best_plan'          => $best,
            'plan_prices_by_sig' => $planPricesBySig,
            'suggestions'        => [],
            'display_price'      => 0,
        ];
    }
}

if (!function_exists('resolveRadiusParam')) {
    /**
     * [BC176] Chuẩn hóa bộ lọc bán kính (hỗ trợ cả bán kính địa danh 1.5–10km và 5/10/20/50 km hoặc null = Toàn quốc).
     */
    function resolveRadiusParam(array $src, bool $isNearMe, ?float $landmarkDefaultKm = null): ?float
    {
        if (array_key_exists('radius', $src) && $src['radius'] !== '') {
            $raw = strtolower(trim((string)$src['radius']));
            if ($raw === 'all' || $raw === '0') {
                return null;
            }
            if (is_numeric($raw)) {
                $val = (float)$raw;
                if ($val >= 0.5 && $val <= 100.0) {
                    return round($val, 2);
                }
            }
        }
        if ($landmarkDefaultKm !== null && $landmarkDefaultKm >= 0.5 && $landmarkDefaultKm <= 100.0) {
            return round($landmarkDefaultKm, 2);
        }
        return $isNearMe ? 10.0 : null;
    }
}

if (!function_exists('boNormalizeComboLabelVi')) {
    /**
     * [BC176 DEF-CUST-BC176-06] Chuẩn hóa nhãn tổ hợp phòng tiếng Việt,
     * tránh lặp "1 phòng Phòng Superior Twin" -> "1 × Phòng Superior Twin".
     */
    function boNormalizeComboLabelVi(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = (string)preg_replace('/\b(\d+)\s+phòng\s+(Phòng\b)/u', '$1 × $2', $text);
        $text = (string)preg_replace('/\b(\d+)\s+phòng\s+phòng\b/iu', '$1 × Phòng', $text);
        $text = (string)preg_replace('/\bphòng\s+(Phòng\b)/u', '$1', $text);
        return trim($text);
    }
}

if (!function_exists('boBuildComboSignatureFromPlan')) {
    /**
     * [BC176 DEF-CUST-BC176-02] Tạo chữ ký không phân biệt thứ tự (tên phòng chuẩn hóa => số lượng) từ 1 phương án phòng.
     *
     * @return array<string,int>
     */
    function boBuildComboSignatureFromPlan(array $plan): array
    {
        $sig = [];
        foreach (($plan['items'] ?? []) as $it) {
            $rawName = html_entity_decode((string)($it['room']['name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $normName = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $rawName)), 'UTF-8');
            $qty = max(1, (int)($it['qty'] ?? 1));
            if ($normName !== '') {
                $sig[$normName] = ($sig[$normName] ?? 0) + $qty;
            }
        }
        ksort($sig);
        return $sig;
    }
}

if (!function_exists('boParseComboSignatureFromText')) {
    /**
     * [BC176 DEF-CUST-BC176-02] Trích xuất chữ ký (tên phòng chuẩn hóa => số lượng) từ chuỗi mô tả tổ hợp AI.
     *
     * @return array<string,int>
     */
    function boParseComboSignatureFromText(string $text): array
    {
        $clean = html_entity_decode(trim($text), ENT_QUOTES, 'UTF-8');
        if ($clean === '') {
            return [];
        }
        // Lấy đoạn đầu trước dấu phân cách '·' (ví dụ bỏ "· tổng sức chứa 6 khách")
        $parts = preg_split('/\s*·\s*/u', $clean) ?: [];
        $head  = trim((string)($parts[0] ?? ''));
        if ($head === '' || !preg_match('/\b\d+\s*(?:×|x|phòng)\s+/iu', $head)) {
            return [];
        }
        // Bỏ mô tả giường trong ngoặc đơn để tránh tách nhầm dấu '+' bên trong "(1 giường King + 1 sofa)"
        $noParen = (string)preg_replace('/\([^)]*\)/u', '', $head);
        $segments = preg_split('/\s*\+\s*/u', $noParen) ?: [];
        $sig = [];
        foreach ($segments as $seg) {
            $seg = trim($seg);
            if ($seg === '') {
                continue;
            }
            if (preg_match('/^(\d+)\s*(?:×|x|phòng)\s+(.+)$/iu', $seg, $m)) {
                $qty = max(1, (int)$m[1]);
                $name = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $m[2])), 'UTF-8');
                $name = trim($name, " \t\n\r\0\x0B.,;:-");
                if ($name !== '') {
                    $sig[$name] = ($sig[$name] ?? 0) + $qty;
                }
            } else {
                // Nếu có đoạn không phải định dạng "<qty> phòng/<×> <tên>", không coi là chữ ký đầy đủ
                return [];
            }
        }
        ksort($sig);
        return $sig;
    }
}

if (!function_exists('boReconcileCardHybridReason')) {
    /**
     * [BC176 DEF-CUST-BC176-02 & DEF-CUST-BC176-06] Đối chiếu nhãn gợi ý AI trên card khách sạn
     * với phương án chính ($dEval['best_plan']) đang được hiển thị giá:
     * - Luôn chuẩn hóa tránh lặp "phòng Phòng ...".
     * - Khi tổ hợp AI trùng khớp best_plan (không phân biệt thứ tự phòng): giữ nguyên gọn gàng.
     * - Khi tổ hợp AI khác best_plan: gắn nhãn rõ là "Gợi ý tổ hợp linh hoạt khác:" kèm giá thực tế
     *   tách bạch /đêm và tổng tiền của chính tổ hợp đó để card KHÔNG bao giờ tự mâu thuẫn.
     *
     * @return array{text:string,is_alternative:bool}
     */
    function boReconcileCardHybridReason(string $pubReason, ?array $dEval, int $nights = 1): array
    {
        $normalized = boNormalizeComboLabelVi($pubReason);
        if ($normalized === '' || !is_array($dEval) || empty($dEval['best_plan'])) {
            return ['text' => $normalized, 'is_alternative' => false];
        }

        $aiSig = boParseComboSignatureFromText($normalized);
        if (empty($aiSig)) {
            return ['text' => $normalized, 'is_alternative' => false];
        }

        $bestPlan = $dEval['best_plan'];
        $bestSig  = boBuildComboSignatureFromPlan($bestPlan);
        if (empty($bestSig) || $aiSig === $bestSig) {
            return ['text' => $normalized, 'is_alternative' => false];
        }

        // Tổ hợp AI khác với phương án đang niêm yết giá chính trên card -> đối chiếu giá xác minh của tổ hợp linh hoạt đó
        $matchedAlt = null;
        $sigKey = json_encode($aiSig, JSON_UNESCAPED_UNICODE);
        if (is_string($sigKey) && !empty($dEval['plan_prices_by_sig'][$sigKey])) {
            $matchedAlt = $dEval['plan_prices_by_sig'][$sigKey];
        } else {
            foreach (($dEval['plans'] ?? []) as $candPlan) {
                if (boBuildComboSignatureFromPlan($candPlan) === $aiSig) {
                    $matchedAlt = [
                        'total_rooms'        => (int)($candPlan['total_rooms'] ?? 1),
                        'verified_inventory' => !empty($candPlan['verified_inventory']),
                        'avg_nightly'        => (float)($candPlan['avg_nightly'] ?? 0.0),
                        'total_price'        => (float)($candPlan['total_price'] ?? 0.0),
                    ];
                    break;
                }
            }
        }

        $safeNights = max(1, $nights);
        $priceNote  = '';
        if (is_array($matchedAlt) && !empty($matchedAlt['verified_inventory']) && (float)$matchedAlt['total_price'] > 0) {
            $altTotal   = (float)$matchedAlt['total_price'];
            $altNightly = (float)$matchedAlt['avg_nightly'] > 0 ? (float)$matchedAlt['avg_nightly'] : ($altTotal / $safeNights);
            $altRooms   = max(1, (int)($matchedAlt['total_rooms'] ?? array_sum($aiSig)));
            $fmtNightly = function_exists('formatPrice') ? formatPrice($altNightly) : (number_format($altNightly, 0, ',', '.') . ' đ');
            $fmtTotal   = function_exists('formatPrice') ? formatPrice($altTotal) : (number_format($altTotal, 0, ',', '.') . ' đ');
            if ($safeNights > 1) {
                $priceNote = " · Giá tổ hợp này: {$fmtNightly}/đêm (tổng {$fmtTotal} / {$safeNights} đêm · {$altRooms} phòng)";
            } else {
                $priceNote = " · Giá tổ hợp này: {$fmtNightly}/đêm (tổng {$fmtTotal} / 1 đêm · {$altRooms} phòng)";
            }
        } else {
            $priceNote = ' (xem giá chi tiết từng hạng phòng)';
        }

        return [
            'text'           => 'Gợi ý tổ hợp linh hoạt khác: ' . $normalized . $priceNote,
            'is_alternative' => true,
        ];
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
