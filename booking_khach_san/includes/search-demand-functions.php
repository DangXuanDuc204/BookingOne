<?php
/**
 * includes/search-demand-functions.php
 * Bộ phân tích nhu cầu tìm kiếm (số người lớn, trẻ em + tuổi, chế độ tự đề xuất / tự chọn phòng)
 * và bộ giải phân bổ phòng dùng chung theo mô hình sức chứa 4 trạng thái (BC178)
 * cho Trang chủ, Tìm kiếm, Danh sách, Chi tiết & Yêu cầu đặt phòng.
 */

if (is_file(__DIR__ . '/capacity-fit-functions.php')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}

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
     * [BC178] Phân bổ người lớn & trẻ em vào K phòng theo hợp đồng sức chứa 4 trạng thái thống nhất:
     * - Ủy quyền kiểm tra tính khả thi 100% cho boClassifyComboCapacityFit() (KHÔNG bịa child=2 khi NULL!).
     * - Khi $strictBookable === true: CHỈ chấp nhận VERIFIED_FIT.
     * - Khi $strictBookable === false: chấp nhận VERIFIED_FIT hoặc CONDITIONAL_FIT (ghi rõ requires_adult_limit_confirmation).
     */
    function boDistributeGuestsAcrossRooms(int $adults, int $children, array $roomSlots, bool $strictBookable = false): ?array
    {
        $k = count($roomSlots);
        if ($k < 1) {
            return null;
        }
        $reqAdults   = max(1, $adults);
        $reqChildren = max(0, $children);

        $comboItems = [];
        foreach ($roomSlots as $s) {
            if (isset($s['raw']) && is_array($s['raw'])) {
                $roomRow = $s['raw'];
            } else {
                $roomRow = [
                    'Ma_Loai_Phong'        => $s['id'] ?? null,
                    'Ten_Loai_Phong'       => $s['name'] ?? '',
                    'So_Nguoi_Lon_Toi_Da'  => array_key_exists('max_a', $s) ? $s['max_a'] : ($s['So_Nguoi_Lon_Toi_Da'] ?? null),
                    'So_Tre_Em_Toi_Da'     => array_key_exists('raw_max_c', $s) ? $s['raw_max_c'] : (
                        !empty($s['child_unverified']) ? null : ($s['max_c'] ?? ($s['So_Tre_Em_Toi_Da'] ?? null))
                    ),
                    'Tong_Suc_Chua_Toi_Da' => array_key_exists('raw_max_total', $s) ? $s['raw_max_total'] : ($s['max_total'] ?? ($s['Tong_Suc_Chua_Toi_Da'] ?? null)),
                ];
            }
            $comboItems[] = ['room' => $roomRow, 'qty' => 1];
        }

        $comboFit = boClassifyComboCapacityFit($comboItems, $reqAdults, $reqChildren);
        $fitState = (string)$comboFit['state'];
        if ($strictBookable && $fitState !== BO_CAP_VERIFIED_FIT) {
            return null;
        }
        if (!$strictBookable && !in_array($fitState, [BO_CAP_VERIFIED_FIT, BO_CAP_CONDITIONAL_FIT], true)) {
            return null;
        }

        $allocPlan = is_array($comboFit['allocation_plan'] ?? null) ? $comboFit['allocation_plan'] : [];
        if (count($allocPlan) !== $k) {
            return null;
        }

        $alloc = [];
        for ($i = 0; $i < $k; $i++) {
            $slotMeta = boExtractRoomCapacityMeta($comboItems[$i]['room']);
            $planLine = $allocPlan[$i];
            $alloc[$i] = [
                'room_index'       => $i + 1,
                'room_type_id'     => $roomSlots[$i]['id'] ?? ($planLine['room_id'] ?? null),
                'room_type_name'   => (string)($roomSlots[$i]['name'] ?? ($planLine['room_name'] ?? '')),
                'adults'           => (int)$planLine['adults'],
                'children'         => (int)$planLine['children'],
                'max_a'            => $slotMeta['max_adults'],
                'max_c'            => $slotMeta['max_children'],
                'max_total'        => $slotMeta['effective_total'],
                'intrinsic_tier'   => $slotMeta['intrinsic_tier'],
                'child_unverified' => ($slotMeta['max_children'] === null),
            ];
        }

        $notice = ($fitState === BO_CAP_CONDITIONAL_FIT)
            ? 'Phù hợp có điều kiện — cần xác nhận giới hạn người lớn với khách sạn.'
            : '';

        return [
            'allocation'                        => $alloc,
            'capacity_fit_state'                => $fitState,
            'requires_adult_limit_confirmation' => !empty($comboFit['requires_adult_limit_confirmation']),
            'child_policy_notice'               => $notice,
            'requires_child_confirm'            => false,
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
     * [BC178] Đánh giá 1 khách sạn theo $demand (adults, children, room_mode auto/manual, rooms, bed_types, bed_mode)
     * với bộ giải tổ hợp phòng xác định tuân thủ hợp đồng sức chứa 4 trạng thái:
     * - Tier A (VERIFIED_FIT, rank 1): Phù hợp sức chứa xác thực, tồn phòng & giá xác minh (mo_ban) -> Đặt ngay trực tuyến
     * - Tier B / VERIFIED_FIT (rank 1): Phù hợp sức chứa xác thực, cơ sở tham khảo / chờ xác nhận tồn phòng
     * - Tier B / CONDITIONAL_FIT (rank 2): Phù hợp có điều kiện (tổng sức chứa đủ, giới hạn người lớn chưa tách) -> chỉ tham khảo
     * - Tier C / UNKNOWN_CAPACITY (rank 3): Chưa công bố sức chứa (giữ độ phủ danh mục tham khảo, xếp dưới VERIFIED/CONDITIONAL)
     * - Tier D / NOT_FIT (rank 4): Không đủ sức chứa / không đáp ứng lọc bắt buộc (loại khỏi danh sách chính)
     */
    function evaluateHotelForDemand(PDO $db, array $hotelRow, array $roomTypes, array $demand, ?array $availCache = null, ?array $priceCache = null): array
    {
        $adults       = max(1, (int)$demand['adults']);
        $children     = max(0, (int)$demand['children']);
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

        // 1. Phân tách phòng trung thực theo 3 nhóm năng lực gốc (KHÔNG loại bỏ mù các phòng NULL người lớn!)
        $verifiedRooms    = [];
        $conditionalRooms = [];
        $unknownRooms     = [];

        foreach ($roomTypes as $rt) {
            $rid  = (int)$rt['Ma_Loai_Phong'];
            $meta = boExtractRoomCapacityMeta($rt);
            $tier = (string)$meta['intrinsic_tier'];

            $bedCfg = $rt['_bed_config'] ?? null;
            $bedTags = is_array($rt['_bed_tags'] ?? null)
                ? $rt['_bed_tags']
                : (function_exists('boBuildRoomBedTags') ? boBuildRoomBedTags($rt, $bedCfg) : []);
            $bedSummaryVi = (string)($rt['_bed_summary_vi'] ?? (
                function_exists('boFormatRoomBedSummaryVi')
                    ? boFormatRoomBedSummaryVi($rt, $bedCfg, false)
                    : trim((string)($rt['Loai_Giuong'] ?? ''))
            ));

            if ($tier === 'unknown') {
                $unknownRooms[] = [
                    'id'             => $rid,
                    'name'           => (string)$rt['Ten_Loai_Phong'],
                    'bed_tags'       => $bedTags,
                    'bed_summary_vi' => $bedSummaryVi,
                    'raw'            => $rt,
                ];
                continue;
            }

            $saleStatus = (string)($rt['Trang_Thai_Mo_Ban'] ?? ($isActiveCommercial ? 'mo_ban' : 'tham_khao'));
            $isRoomMoBan = ($isActiveCommercial && $saleStatus === 'mo_ban' && $tier === 'explicit_adult');

            $liveAvail    = 0;
            $oneNightAvg  = 0.0;
            $oneStayTotal = 0.0;
            $liveVerified = false;
            if ($isRoomMoBan) {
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

            $entry = [
                'id'               => $rid,
                'name'             => (string)$rt['Ten_Loai_Phong'],
                'intrinsic_tier'   => $tier,
                'max_a'            => $meta['max_adults'],
                'cap_a_upper'      => $meta['max_adults'] !== null ? (int)$meta['max_adults'] : (int)$meta['effective_total'],
                'max_c'            => $meta['effective_children'],
                'raw_max_c'        => $meta['max_children'],
                'max_total'        => (int)$meta['effective_total'],
                'raw_max_total'    => $meta['max_total'],
                'child_unverified' => ($meta['max_children'] === null),
                'sale_status'      => $saleStatus,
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

            if ($tier === 'explicit_adult') {
                $verifiedRooms[] = $entry;
            } else {
                $conditionalRooms[] = $entry;
            }
        }

        // 2. Khách sạn không có loại phòng nào trong DB
        if (empty($verifiedRooms) && empty($conditionalRooms) && empty($unknownRooms)) {
            if ($strictDemand || $isActiveCommercial) {
                return [
                    'tier'                              => 'D',
                    'capacity_fit_state'                => BO_CAP_NOT_FIT,
                    'capacity_rank_priority'            => 4,
                    'requires_adult_limit_confirmation' => false,
                    'tier_label'                        => 'Chưa có danh mục phòng đáp ứng bộ lọc hiện tại',
                    'is_match'                          => false,
                    'can_book_now'                      => false,
                    'needs_confirm'                     => false,
                    'plans'                             => [],
                    'best_plan'                         => null,
                    'max_cap_room'                      => 0,
                    'suggested_rooms'                   => max(1, (int)ceil($adults / 2)),
                    'suggestions'                       => [
                        'Cơ sở này chưa mở bán phòng trực tuyến theo bộ lọc phòng/giường chặt hiện tại.',
                    ],
                    'display_price'                     => 0,
                ];
            }
            return [
                'tier'                              => 'C',
                'capacity_fit_state'                => BO_CAP_UNKNOWN_CAPACITY,
                'capacity_rank_priority'            => 3,
                'requires_adult_limit_confirmation' => true,
                'tier_label'                        => 'Chưa công bố sức chứa · Liên hệ đối tác',
                'is_match'                          => true,
                'can_book_now'                      => false,
                'needs_confirm'                     => true,
                'plans'                             => [],
                'best_plan'                         => null,
                'suggestions'                       => [
                    'Chưa công bố sức chứa phòng · Liên hệ đối tác để kiểm tra phòng trống.',
                ],
                'display_price'                     => 0,
            ];
        }

        // Helper đóng gói 1 phương án tổ hợp phòng (tuân thủ chặt boClassifyComboCapacityFit)
        $buildPlan = static function (array $countsByIdx, array $pool, bool $strictVerifiedOnly) use ($adults, $children, $isActiveCommercial, $bedTypes, $bedMode): ?array {
            $items       = [];
            $slots       = [];
            $countsById  = [];
            $totalRooms  = 0;
            $partsLabel  = [];
            $bedParts    = [];
            $allVerified = $isActiveCommercial && $strictVerifiedOnly;
            $sumNightly  = 0.0;
            $sumTotal    = 0.0;
            $totalMaxA   = 0;
            $allHaveMaxA = true;
            $totalMaxC   = 0;
            $totalCap    = 0;

            foreach ($countsByIdx as $idx => $qty) {
                if ($qty <= 0) continue;
                $vr = $pool[$idx];
                if ($strictVerifiedOnly && $vr['intrinsic_tier'] !== 'explicit_adult') {
                    return null;
                }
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
                if ($vr['max_a'] !== null) {
                    $totalMaxA += (int)$vr['max_a'] * $qty;
                } else {
                    $allHaveMaxA = false;
                }
                $totalMaxC += (int)$vr['max_c'] * $qty;
                $totalCap  += (int)$vr['max_total'] * $qty;
                if ($allVerified) {
                    $sumNightly += $vr['one_night_avg'] * $qty;
                    $sumTotal   += $vr['one_stay_total'] * $qty;
                }
            }
            if ($totalRooms < 1) {
                return null;
            }
            if ($isActiveCommercial && !$allVerified) {
                return null;
            }

            $bedCheck = boEvaluateComboBedMatch($items, $bedTypes, $bedMode);
            if (!$bedCheck['ok']) {
                return null;
            }

            $dist = boDistributeGuestsAcrossRooms($adults, $children, $slots, $strictVerifiedOnly || $isActiveCommercial);
            if ($dist === null) {
                return null;
            }
            $planCapState = (string)($dist['capacity_fit_state'] ?? BO_CAP_NOT_FIT);
            if ($strictVerifiedOnly && $planCapState !== BO_CAP_VERIFIED_FIT) {
                return null;
            }
            if ($planCapState !== BO_CAP_VERIFIED_FIT) {
                $allVerified = false;
                $sumNightly  = 0.0;
                $sumTotal    = 0.0;
            }

            $allocMode = ($totalRooms === 1)
                ? 'single_room'
                : (count($items) === 1 ? 'multi_room_homogeneous' : 'multi_room_heterogeneous');

            return [
                'type'                              => $allocMode,
                'allocation_mode'                   => $allocMode,
                'capacity_fit_state'                => $planCapState,
                'requires_adult_limit_confirmation' => !empty($dist['requires_adult_limit_confirmation']),
                'total_rooms'                       => $totalRooms,
                'label'                             => implode(' + ', $partsLabel),
                'bed_summary_vi'                    => implode(' + ', $bedParts),
                'bed_match_ratio'                   => $bedCheck['ratio'],
                'items'                             => $items,
                'counts_by_id'                      => $countsById,
                'checkout_items'                    => $countsById,
                'total_max_adults'                  => $allHaveMaxA ? $totalMaxA : null,
                'total_max_children'                => $totalMaxC,
                'total_max_capacity'                => $totalCap,
                'allocation'                        => $dist['allocation'],
                'child_policy_notice'               => $dist['child_policy_notice'],
                'verified_inventory'                => $allVerified,
                'avg_nightly'                       => $allVerified ? $sumNightly : 0.0,
                'total_price'                       => $allVerified ? $sumTotal : 0.0,
                'status_note'                       => $allVerified
                    ? 'Còn phòng xác minh'
                    : ($planCapState === BO_CAP_CONDITIONAL_FIT ? 'Phù hợp có điều kiện — cần xác nhận giới hạn người lớn' : 'Chờ khách sạn xác nhận'),
                'primary_room_id'                   => $items[0]['room']['id'],
            ];
        };

        // Helper giải tổ hợp K phòng trên 1 pool cụ thể
        $solveOnPool = static function (array $rawPool, bool $strictVerifiedOnly) use (
            $isActiveCommercial, $adults, $children, $totalGuests, $roomMode, $reqRooms, $buildPlan
        ): array {
            $candidatePool = array_values(array_filter($rawPool, static fn($vr) => $vr['max_qty_cap'] >= 1));
            if (empty($candidatePool)) {
                $candidatePool = $isActiveCommercial ? [] : $rawPool;
            }
            if (empty($candidatePool)) {
                return [];
            }

            usort($candidatePool, static function ($a, $b) {
                if ($a['cap_a_upper'] !== $b['cap_a_upper']) return $b['cap_a_upper'] <=> $a['cap_a_upper'];
                if ($a['max_total'] !== $b['max_total']) return $b['max_total'] <=> $a['max_total'];
                return ($a['price_hint'] <=> $b['price_hint']);
            });

            $maxSingleCapUpper = max(array_column($candidatePool, 'cap_a_upper'));

            $solveExactK = static function (int $K) use ($candidatePool, $adults, $totalGuests, $buildPlan, $strictVerifiedOnly): array {
                $m = count($candidatePool);
                if ($m === 0 || $K < 1 || $K > 50) {
                    return [];
                }
                $found = [];

                if ($K === 1) {
                    foreach ($candidatePool as $idx => $vr) {
                        if ($vr['cap_a_upper'] < $adults || $vr['max_total'] < $totalGuests) continue;
                        $p = $buildPlan([$idx => 1], $candidatePool, $strictVerifiedOnly);
                        if ($p !== null) {
                            $found[] = $p;
                        }
                    }
                    return $found;
                }

                $sufMaxA = array_fill(0, $m + 1, 0);
                $sufMaxT = array_fill(0, $m + 1, 0);
                $sufCapSlots = array_fill(0, $m + 1, 0);
                for ($i = $m - 1; $i >= 0; $i--) {
                    $sufMaxA[$i] = max($candidatePool[$i]['cap_a_upper'], $sufMaxA[$i + 1]);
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
                        $sufMaxA, $sufMaxT, $sufCapSlots, $adults, $totalGuests, &$current, &$found, $buildPlan, $strictVerifiedOnly
                    ): void {
                        if ($statesVisited >= $maxStates || count($found) >= 24) {
                            return;
                        }
                        $statesVisited++;

                        if ($remK === 0) {
                            if ($curA >= $adults && $curT >= $totalGuests) {
                                $p = $buildPlan($current, $candidatePool, $strictVerifiedOnly);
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
                        for ($q = $maxTake; $q >= 0; $q--) {
                            if ($q > 0) {
                                $current[$idx] = $q;
                            } else {
                                unset($current[$idx]);
                            }
                            $dfs(
                                $idx + 1,
                                $remK - $q,
                                $curA + $q * $vr['cap_a_upper'],
                                $curT + $q * $vr['max_total']
                            );
                        }
                        unset($current[$idx]);
                    };
                    $dfs(0, $K, 0, 0);
                    return $found;
                }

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
                    $p = $buildPlan($counts, $candidatePool, $strictVerifiedOnly);
                    if ($p !== null) {
                        $found[] = $p;
                    }
                }
                return $found;
            };

            $plans = [];
            if ($roomMode === 'auto') {
                $plans = array_merge($plans, $solveExactK(1));
                $minNeedK = max(2, (int)ceil($totalGuests / max(1, $maxSingleCapUpper)));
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
                $plans = $solveExactK((int)$reqRooms);
            }
            return $plans;
        };

        // Pass 1: Tìm phương án VERIFIED_FIT trước (ưu tiên tuyệt đối!)
        $plans = !empty($verifiedRooms) ? $solveOnPool($verifiedRooms, true) : [];
        $resolvedFitState = !empty($plans) ? BO_CAP_VERIFIED_FIT : BO_CAP_NOT_FIT;

        // Pass 2: Nếu không có VERIFIED_FIT và không phải khách sạn active thương mại, thử CONDITIONAL_FIT (VD: KS #355)
        if (empty($plans) && !$isActiveCommercial && !empty($conditionalRooms)) {
            $plans = $solveOnPool(array_merge($verifiedRooms, $conditionalRooms), false);
            if (!empty($plans)) {
                $resolvedFitState = BO_CAP_CONDITIONAL_FIT;
            }
        }

        // Pass 3: Nếu không có VERIFIED_FIT hoặc CONDITIONAL_FIT:
        // - Nếu có phòng UNKNOWN_CAPACITY trên khách sạn tham khảo (VD: KS #385): bảo toàn độ phủ danh mục ở Tier C (UNKNOWN_CAPACITY)
        // - Ngược lại: NOT_FIT (Tier D, loại khỏi danh sách chính)
        if (empty($plans)) {
            if (!$isActiveCommercial && !empty($unknownRooms)) {
                $unknownBedOk = true;
                if (!empty($bedTypes) && $bedMode === 'required') {
                    $unknownBedOk = false;
                    foreach ($unknownRooms as $ur) {
                        $uTags = is_array($ur['bed_tags'] ?? null) ? $ur['bed_tags'] : [];
                        $allHit = true;
                        foreach ($bedTypes as $btTok) {
                            if ($btTok !== 'large_group' && !in_array($btTok, $uTags, true)) {
                                $allHit = false;
                                break;
                            }
                        }
                        if ($allHit) {
                            $unknownBedOk = true;
                            break;
                        }
                    }
                }
                if ($unknownBedOk) {
                    return [
                        'tier'                              => 'C',
                        'capacity_fit_state'                => BO_CAP_UNKNOWN_CAPACITY,
                        'capacity_rank_priority'            => 3,
                        'requires_adult_limit_confirmation' => true,
                        'tier_label'                        => 'Chưa công bố sức chứa',
                        'is_match'                          => true,
                        'can_book_now'                      => false,
                        'needs_confirm'                     => true,
                        'plans'                             => [],
                        'best_plan'                         => null,
                        'suggestions'                       => [
                            'Chưa công bố sức chứa phòng — liên hệ khách sạn để xác nhận trước khi đặt.',
                        ],
                        'display_price'                     => 0,
                    ];
                }
            }

            $allKnownUpper = array_merge(
                array_column($verifiedRooms, 'cap_a_upper'),
                array_column($conditionalRooms, 'cap_a_upper')
            );
            $maxSingleCapA = !empty($allKnownUpper) ? max($allKnownUpper) : 2;
            $suggestedRooms = max(1, (int)ceil($totalGuests / max(1, $maxSingleCapA)));
            $suggestions = [];
            if ($roomMode === 'manual' && $reqRooms !== null && $suggestedRooms > $reqRooms) {
                $suggestions[] = "Hạng phòng lớn nhất tại đây chứa tối đa {$maxSingleCapA} khách/phòng. Thử đổi sang {$suggestedRooms} phòng hoặc chuyển sang Tự đề xuất phòng.";
            } elseif (!empty($bedTypes) && $bedMode === 'required') {
                $suggestions[] = 'Không có hạng phòng khớp cấu hình giường bắt buộc — hãy thử đổi sang chế độ "Ưu tiên" hoặc bỏ bớt tiêu chí giường.';
            } else {
                $suggestions[] = 'Không đủ sức chứa cho số khách/số phòng đã chọn — thử điều chỉnh số phòng hoặc chuyển sang Tự đề xuất phòng.';
            }
            return [
                'tier'                              => 'D',
                'capacity_fit_state'                => BO_CAP_NOT_FIT,
                'capacity_rank_priority'            => 4,
                'requires_adult_limit_confirmation' => false,
                'tier_label'                        => 'Không đủ sức chứa',
                'is_match'                          => false,
                'can_book_now'                      => false,
                'needs_confirm'                     => false,
                'plans'                             => [],
                'best_plan'                         => null,
                'max_cap_room'                      => $maxSingleCapA,
                'suggested_rooms'                   => $suggestedRooms,
                'suggestions'                       => $suggestions,
                'display_price'                     => 0,
            ];
        }

        // Xếp hạng phương án tốt nhất
        usort($plans, static function ($a, $b) use ($adults, $children): int {
            $stateRankA = (($a['capacity_fit_state'] ?? '') === BO_CAP_VERIFIED_FIT) ? 1 : 2;
            $stateRankB = (($b['capacity_fit_state'] ?? '') === BO_CAP_VERIFIED_FIT) ? 1 : 2;
            if ($stateRankA !== $stateRankB) {
                return $stateRankA <=> $stateRankB;
            }
            if ($a['verified_inventory'] !== $b['verified_inventory']) {
                return $b['verified_inventory'] <=> $a['verified_inventory'];
            }
            if (abs((float)$a['bed_match_ratio'] - (float)$b['bed_match_ratio']) > 0.001) {
                return $b['bed_match_ratio'] <=> $a['bed_match_ratio'];
            }
            if ($a['total_rooms'] !== $b['total_rooms']) {
                return $a['total_rooms'] <=> $b['total_rooms'];
            }
            $wasteA = max(0, (int)($a['total_max_adults'] ?? $a['total_max_capacity']) - $adults)
                + max(0, (int)$a['total_max_capacity'] - ($adults + $children));
            $wasteB = max(0, (int)($b['total_max_adults'] ?? $b['total_max_capacity']) - $adults)
                + max(0, (int)$b['total_max_capacity'] - ($adults + $children));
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
        $resolvedFitState = (string)($best['capacity_fit_state'] ?? $resolvedFitState);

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

        if ($resolvedFitState === BO_CAP_VERIFIED_FIT && $best['verified_inventory']) {
            return [
                'tier'                              => 'A',
                'capacity_fit_state'                => BO_CAP_VERIFIED_FIT,
                'capacity_rank_priority'            => 1,
                'requires_adult_limit_confirmation' => false,
                'tier_label'                        => 'Đáp ứng xác thực sức chứa · Có phòng xác minh',
                'is_match'                          => true,
                'can_book_now'                      => true,
                'needs_confirm'                     => false,
                'plans'                             => $diversePlans,
                'best_plan'                         => $best,
                'plan_prices_by_sig'                => $planPricesBySig,
                'suggestions'                       => [],
                'display_price'                     => $best['avg_nightly'],
            ];
        }

        if ($resolvedFitState === BO_CAP_CONDITIONAL_FIT) {
            return [
                'tier'                              => 'B',
                'capacity_fit_state'                => BO_CAP_CONDITIONAL_FIT,
                'capacity_rank_priority'            => 2,
                'requires_adult_limit_confirmation' => true,
                'tier_label'                        => 'Phù hợp có điều kiện — cần xác nhận giới hạn người lớn',
                'is_match'                          => true,
                'can_book_now'                      => false,
                'needs_confirm'                     => true,
                'plans'                             => $diversePlans,
                'best_plan'                         => $best,
                'plan_prices_by_sig'                => $planPricesBySig,
                'suggestions'                       => [],
                'display_price'                     => 0,
            ];
        }

        return [
            'tier'                              => 'B',
            'capacity_fit_state'                => BO_CAP_VERIFIED_FIT,
            'capacity_rank_priority'            => 1,
            'requires_adult_limit_confirmation' => false,
            'tier_label'                        => 'Đáp ứng xác thực sức chứa · Cần xác nhận phòng',
            'is_match'                          => true,
            'can_book_now'                      => false,
            'needs_confirm'                     => true,
            'plans'                             => $diversePlans,
            'best_plan'                         => $best,
            'plan_prices_by_sig'                => $planPricesBySig,
            'suggestions'                       => [],
            'display_price'                     => 0,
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

if (!function_exists('boBatchLoadAlternativeHotelRates')) {
    /**
     * [BC178 PERF-N1-01 & PERF-N1-02] Tải theo lô tồn phòng (PHONG_TON) & đơn giá TB/đêm (GIA_PHONG)
     * cho tối đa N khách sạn thay thế trong 3 truy vấn IN(...) thay vì vòng lặp N+1 (~120-240 truy vấn).
     *
     * Chỉ trả về các khách sạn có ít nhất 1 loại phòng mo_ban (sức chứa người lớn xác thực)
     * còn đủ phòng trống toàn bộ các đêm [checkin, checkout) và có giá hợp lệ phi-AI/phi-legacy_seed.
     *
     * @param PDO    $db
     * @param array  $hotelIds
     * @param string $checkin  Y-m-d
     * @param string $checkout Y-m-d
     * @return array<int, array{min_price: float, min_avail: int, room_id: int, room_name: string}>
     */
    function boBatchLoadAlternativeHotelRates(PDO $db, array $hotelIds, string $checkin, string $checkout): array
    {
        $hIds = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
        if (empty($hIds)) {
            return [];
        }
        $stayDates = function_exists('getStayDates') ? getStayDates($checkin, $checkout) : [];
        if (empty($stayDates)) {
            $tsIn = strtotime($checkin);
            $tsOut = strtotime($checkout);
            if ($tsIn === false || $tsOut === false || $tsOut <= $tsIn) {
                return [];
            }
            for ($t = $tsIn; $t < $tsOut; $t += 86400) {
                $stayDates[] = date('Y-m-d', $t);
            }
        }
        $nights = count($stayDates);
        if ($nights < 1) {
            return [];
        }

        // Query 1: Tất cả LOAI_PHONG active + mo_ban (sức chứa xác thực) của các KS ứng viên
        $hPh = implode(',', array_fill(0, count($hIds), '?'));
        $stLp = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong
            FROM   LOAI_PHONG lp
            WHERE  lp.Ma_Khach_San IN ({$hPh})
              AND  lp.Trang_Thai = 'active'
              AND  lp.Trang_Thai_Mo_Ban = 'mo_ban'
              AND  lp.So_Nguoi_Lon_Toi_Da IS NOT NULL
              AND  lp.So_Nguoi_Lon_Toi_Da > 0
            ORDER  BY lp.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
        ");
        $stLp->execute($hIds);
        $roomRows = $stLp->fetchAll(PDO::FETCH_ASSOC);
        if (empty($roomRows)) {
            return [];
        }

        $roomToHotel = [];
        $roomNames   = [];
        $roomIds     = [];
        foreach ($roomRows as $rr) {
            $rid = (int)$rr['Ma_Loai_Phong'];
            $roomIds[]         = $rid;
            $roomToHotel[$rid] = (int)$rr['Ma_Khach_San'];
            $roomNames[$rid]   = (string)$rr['Ten_Loai_Phong'];
        }

        // Query 2: Batch PHONG_TON (số đêm phủ & min tồn trống) cho toàn bộ $roomIds
        $rPh = implode(',', array_fill(0, count($roomIds), '?'));
        $stInv = $db->prepare("
            SELECT pt.Ma_Loai_Phong,
                   COUNT(DISTINCT pt.Ngay_Luu_Tru) AS nights_covered,
                   MIN(CASE WHEN COALESCE(pt.Dung_Ban, 0) = 1 THEN 0 ELSE pt.So_Phong_Con_Trong END) AS min_avail
            FROM   PHONG_TON pt
            WHERE  pt.Ma_Loai_Phong IN ({$rPh})
              AND  pt.Ngay_Luu_Tru >= ?
              AND  pt.Ngay_Luu_Tru < ?
              AND  COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
            GROUP  BY pt.Ma_Loai_Phong
        ");
        $stInv->execute(array_merge($roomIds, [$checkin, $checkout]));
        $availRoomMap = [];
        foreach ($stInv->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
            $rid = (int)$invRow['Ma_Loai_Phong'];
            if ((int)$invRow['nights_covered'] >= $nights && (int)$invRow['min_avail'] > 0) {
                $availRoomMap[$rid] = (int)$invRow['min_avail'];
            }
        }
        if (empty($availRoomMap)) {
            return [];
        }

        // Query 3: Batch GIA_PHONG cho toàn bộ các loại phòng còn trống
        $availRids = array_keys($availRoomMap);
        $aPh = implode(',', array_fill(0, count($availRids), '?'));
        $stPrice = $db->prepare("
            SELECT gp.Ma_Loai_Phong, gp.Ngay_Ap_Dung, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai
            FROM   GIA_PHONG gp
            WHERE  gp.Ma_Loai_Phong IN ({$aPh})
              AND  gp.Trang_Thai = 'active'
              AND  gp.Gia_Moi_Dem > 0
              AND  gp.Ngay_Ap_Dung >= ?
              AND  gp.Ngay_Ap_Dung < ?
              AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE 'ai_%'
              AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE 'ml_%'
              AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE '%predict%'
              AND  LOWER(COALESCE(gp.Nguon_Cap_Nhat, '')) NOT LIKE '%forecast%'
        ");
        $stPrice->execute(array_merge($availRids, [$checkin, $checkout]));
        $priceByRoomDate = [];
        foreach ($stPrice->fetchAll(PDO::FETCH_ASSOC) as $prRow) {
            $rid    = (int)$prRow['Ma_Loai_Phong'];
            $dStr   = (string)$prRow['Ngay_Ap_Dung'];
            $listed = (float)$prRow['Gia_Moi_Dem'];
            $promo  = ($prRow['Gia_Khuyen_Mai'] !== null && $prRow['Gia_Khuyen_Mai'] !== '' && is_numeric($prRow['Gia_Khuyen_Mai']))
                ? (float)$prRow['Gia_Khuyen_Mai']
                : 0.0;
            $effPrice = ($promo > 0 && $promo < $listed) ? $promo : $listed;
            if ($effPrice > 0) {
                $priceByRoomDate[$rid][$dStr] = $effPrice;
            }
        }

        // Fallback giá nền <= checkin (chỉ chạy 1 truy vấn lô nếu có phòng thiếu 1 vài đêm cụ thể)
        $needBaseRids = [];
        foreach ($availRids as $rid) {
            if (count($priceByRoomDate[$rid] ?? []) < $nights) {
                $needBaseRids[] = $rid;
            }
        }
        $baseRateByRoom = [];
        if (!empty($needBaseRids)) {
            $bPh = implode(',', array_fill(0, count($needBaseRids), '?'));
            $stBase = $db->prepare("
                SELECT gp.Ma_Loai_Phong, gp.Gia_Moi_Dem, gp.Gia_Khuyen_Mai
                FROM   GIA_PHONG gp
                JOIN (
                    SELECT Ma_Loai_Phong, MAX(Ngay_Ap_Dung) AS Max_Ngay
                    FROM   GIA_PHONG
                    WHERE  Ma_Loai_Phong IN ({$bPh})
                      AND  Trang_Thai = 'active'
                      AND  Gia_Moi_Dem > 0
                      AND  Ngay_Ap_Dung <= ?
                      AND  COALESCE(Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
                      AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE 'ai_%'
                      AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE 'ml_%'
                      AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE '%predict%'
                      AND  LOWER(COALESCE(Nguon_Cap_Nhat, '')) NOT LIKE '%forecast%'
                    GROUP  BY Ma_Loai_Phong
                ) latest ON latest.Ma_Loai_Phong = gp.Ma_Loai_Phong AND latest.Max_Ngay = gp.Ngay_Ap_Dung
                WHERE  gp.Trang_Thai = 'active'
                  AND  gp.Gia_Moi_Dem > 0
            ");
            $stBase->execute(array_merge($needBaseRids, [$checkin]));
            foreach ($stBase->fetchAll(PDO::FETCH_ASSOC) as $br) {
                $rid    = (int)$br['Ma_Loai_Phong'];
                $listed = (float)$br['Gia_Moi_Dem'];
                $promo  = ($br['Gia_Khuyen_Mai'] !== null && $br['Gia_Khuyen_Mai'] !== '' && is_numeric($br['Gia_Khuyen_Mai']))
                    ? (float)$br['Gia_Khuyen_Mai']
                    : 0.0;
                $effPrice = ($promo > 0 && $promo < $listed) ? $promo : $listed;
                if ($effPrice > 0) {
                    $baseRateByRoom[$rid] = $effPrice;
                }
            }
        }

        // Tổng hợp giá thấp nhất & tồn phòng cho từng khách sạn
        $bestByHotel = [];
        foreach ($availRoomMap as $rid => $minAv) {
            $hid = $roomToHotel[$rid] ?? 0;
            if ($hid <= 0) continue;
            $sumNightly = 0.0;
            $allDatesPriced = true;
            foreach ($stayDates as $dStr) {
                if (isset($priceByRoomDate[$rid][$dStr])) {
                    $sumNightly += $priceByRoomDate[$rid][$dStr];
                } elseif (isset($baseRateByRoom[$rid])) {
                    $sumNightly += $baseRateByRoom[$rid];
                } else {
                    $allDatesPriced = false;
                    break;
                }
            }
            if (!$allDatesPriced || $sumNightly <= 0) {
                continue;
            }
            $avgNightly = round($sumNightly / $nights, 2);
            if (!isset($bestByHotel[$hid]) || $avgNightly < $bestByHotel[$hid]['min_price']) {
                $bestByHotel[$hid] = [
                    'min_price' => $avgNightly,
                    'min_avail' => $minAv,
                    'room_id'   => $rid,
                    'room_name' => $roomNames[$rid] ?? '',
                ];
            }
        }

        return $bestByHotel;
    }
}
