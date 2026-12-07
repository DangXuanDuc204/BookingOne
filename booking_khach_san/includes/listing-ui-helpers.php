<?php
/**
 * [BC86.2 / BC175] Helper lọc danh mục chuẩn hóa, active filter chips,
 * sanitize copy khách hàng và điều kiện SQL "Đặt ngay trực tuyến".
 */

if (!function_exists('boGetCanonicalPropertyTypes')) {
    function boGetCanonicalPropertyTypes(): array
    {
        return ['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ', 'Hostel'];
    }
}

if (!function_exists('boGetBedFilterCatalog')) {
    /**
     * [BC176] Danh mục 4 tùy chọn giường/phòng chính + 4 tùy chọn nâng cao thu gọn.
     */
    function boGetBedFilterCatalog(): array
    {
        return [
            'double'      => ['token' => 'double',      'label_vi' => 'Giường đôi',        'placement' => 'primary',  'icon' => 'fa-solid fa-bed'],
            'twin'        => ['token' => 'twin',        'label_vi' => 'Hai giường đơn',    'placement' => 'primary',  'icon' => 'fa-solid fa-bed'],
            'king'        => ['token' => 'king',        'label_vi' => 'Giường King',       'placement' => 'primary',  'icon' => 'fa-solid fa-crown'],
            'family'      => ['token' => 'family',      'label_vi' => 'Phòng gia đình',    'placement' => 'primary',  'icon' => 'fa-solid fa-people-roof'],
            'multi_bed'   => ['token' => 'multi_bed',   'label_vi' => 'Phòng nhiều giường','placement' => 'advanced', 'icon' => 'fa-solid fa-layer-group'],
            'connecting'  => ['token' => 'connecting',  'label_vi' => 'Phòng thông nhau',  'placement' => 'advanced', 'icon' => 'fa-solid fa-door-open'],
            'extra_bed'   => ['token' => 'extra_bed',   'label_vi' => 'Có giường phụ',     'placement' => 'advanced', 'icon' => 'fa-solid fa-circle-plus'],
            'large_group' => ['token' => 'large_group', 'label_vi' => 'Phù hợp nhóm đông', 'placement' => 'advanced', 'icon' => 'fa-solid fa-users'],
        ];
    }
}

if (!function_exists('boNormalizeBedTypes')) {
    /**
     * [BC176] Chuẩn hóa tham số bed_types[] / bed_type về danh sách token chuẩn.
     */
    function boNormalizeBedTypes($raw): array
    {
        $allowed = ['double', 'twin', 'king', 'family', 'multi_bed', 'connecting', 'extra_bed', 'large_group', 'single', 'queen', 'bunk', 'sofa_bed'];
        $aliases = [
            'giuong_doi'       => 'double',
            '2_giuong_don'     => 'twin',
            'hai_giuong_don'   => 'twin',
            'giuong_king'      => 'king',
            'giuong_queen'     => 'queen',
            'giuong_don'       => 'single',
            'giuong_tang'      => 'bunk',
            'sofa'             => 'sofa_bed',
            'phong_gia_dinh'   => 'family',
            'nhieu_giuong'     => 'multi_bed',
            'phong_thong_nhau' => 'connecting',
            'giuong_phu'       => 'extra_bed',
            'nhom_dong'        => 'large_group',
        ];
        if (is_string($raw)) {
            $raw = $raw !== '' ? explode(',', $raw) : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if (!is_scalar($v)) continue;
            $tok = strtolower(trim((string)$v));
            $tok = str_replace(['-', ' '], '_', $tok);
            if (isset($aliases[$tok])) {
                $tok = $aliases[$tok];
            }
            if (in_array($tok, $allowed, true) && !in_array($tok, $out, true)) {
                $out[] = $tok;
            }
        }
        return $out;
    }
}

if (!function_exists('buildBedFilterSqlClause')) {
    /**
     * [BC176] Điều kiện SQL pre-filter giường/hạng phòng theo LOAI_PHONG_GIUONG + LOAI_GIUONG_CHUAN + LOAI_PHONG.
     * Chỉ lọc cứng trong SQL khi bed_mode = 'required' và có >= 1 token giường.
     */
    function buildBedFilterSqlClause(array $bedTypes, string $bedMode, ?int $rooms, string $roomMode): string
    {
        if (empty($bedTypes) || $bedMode !== 'required') {
            return '';
        }

        $tokenPredicate = static function (string $tok): string {
            return match ($tok) {
                'double' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code IN ('double','queen','king')
                      AND lpg_b.So_Luong_Giuong >= 1
                )",
                'twin' => "(EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'single'
                      AND lpg_b.So_Luong_Giuong >= 2
                ) OR lp_bf.Hang_Phong_Chuan = 'Twin')",
                'king' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'king'
                      AND lpg_b.So_Luong_Giuong >= 1
                )",
                'queen' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'queen'
                      AND lpg_b.So_Luong_Giuong >= 1
                )",
                'single' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'single'
                      AND lpg_b.So_Luong_Giuong >= 1
                )",
                'bunk' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'bunk'
                      AND lpg_b.So_Luong_Giuong >= 1
                )",
                'sofa_bed' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'sofa_bed'
                      AND lpg_b.So_Luong_Giuong >= 1
                )",
                'family' => "(lp_bf.Hang_Phong_Chuan IN ('Family Room','Family Suite','Quadruple','Villa','Apartment')
                    OR COALESCE(lp_bf.So_Nguoi_Lon_Toi_Da, 0) >= 4
                    OR (COALESCE(lp_bf.So_Nguoi_Lon_Toi_Da, 0) >= 2 AND COALESCE(lp_bf.So_Tre_Em_Toi_Da, 0) >= 2))",
                'multi_bed' => "EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                    GROUP BY lpg_b.Ma_Loai_Phong, lpg_b.Nhom_Cau_Hinh
                    HAVING SUM(lpg_b.So_Luong_Giuong) >= 2
                )",
                'connecting' => "(lp_bf.Hang_Phong_Chuan = 'Connecting Room' OR lp_bf.Ten_Loai_Phong LIKE '%Connecting%' OR lp_bf.Ten_Loai_Phong LIKE '%thông nhau%')",
                'extra_bed' => "(COALESCE(lp_bf.Cho_Phep_Giuong_Phu, 0) = 1 OR EXISTS (
                    SELECT 1 FROM loai_phong_giuong lpg_b
                    JOIN loai_giuong_chuan lgc_b ON lgc_b.Ma_Loai_Giuong = lpg_b.Ma_Loai_Giuong
                    WHERE lpg_b.Ma_Loai_Phong = lp_bf.Ma_Loai_Phong
                      AND lgc_b.Ma_Code = 'extra_bed'
                ))",
                'large_group' => "(COALESCE(lp_bf.Tong_Suc_Chua_Toi_Da, lp_bf.So_Nguoi_Lon_Toi_Da + COALESCE(lp_bf.So_Tre_Em_Toi_Da, 0)) >= 5)",
                default => '',
            };
        };

        $isSingleRoomReq = ($roomMode === 'manual' && $rooms === 1);
        if ($isSingleRoomReq) {
            $conds = [];
            foreach ($bedTypes as $tok) {
                $p = $tokenPredicate($tok);
                if ($p !== '') {
                    $conds[] = $p;
                }
            }
            if (empty($conds)) {
                return '';
            }
            return "EXISTS (
                SELECT 1 FROM LOAI_PHONG lp_bf
                WHERE lp_bf.Ma_Khach_San = k.Ma_Khach_San
                  AND lp_bf.Trang_Thai = 'active'
                  AND " . implode(' AND ', $conds) . "
            )";
        }

        // Nhiều phòng hoặc chế độ auto: mỗi token (trừ large_group có thể thỏa bằng tổ hợp phòng trong PHP) phải có ít nhất 1 phòng khớp
        $clauses = ["EXISTS (SELECT 1 FROM LOAI_PHONG lp_bf0 WHERE lp_bf0.Ma_Khach_San = k.Ma_Khach_San AND lp_bf0.Trang_Thai = 'active')"];
        foreach ($bedTypes as $tok) {
            if ($tok === 'large_group') {
                continue;
            }
            $p = $tokenPredicate($tok);
            if ($p !== '') {
                $clauses[] = "EXISTS (
                    SELECT 1 FROM LOAI_PHONG lp_bf
                    WHERE lp_bf.Ma_Khach_San = k.Ma_Khach_San
                      AND lp_bf.Trang_Thai = 'active'
                      AND {$p}
                )";
            }
        }
        return '(' . implode(' AND ', $clauses) . ')';
    }
}

if (!function_exists('boNormalizePropertyTypeFilter')) {
    /**
     * Chuẩn hóa tham số loai_hinh giữa khach-san.php (mặc định 'Khách sạn' khi rỗng,
     * chỉ mở tất cả khi loai_hinh=all) và tim-kiem.php (mặc định tất cả chỗ nghỉ khi rỗng).
     *
     * @return array{mode:string,loai_hinh:string,is_all:bool,is_default_category:bool,label:string,plural_noun:string,url_param:string}
     */
    function boNormalizePropertyTypeFilter(string $raw, bool $defaultHotelWhenEmpty = false): array
    {
        $trimmed = trim($raw);
        $lower   = mb_strtolower($trimmed, 'UTF-8');

        if ($trimmed === '') {
            if ($defaultHotelWhenEmpty) {
                return [
                    'mode'                => 'category',
                    'loai_hinh'           => 'Khách sạn',
                    'is_all'              => false,
                    'is_default_category' => true,
                    'label'               => 'Khách sạn',
                    'plural_noun'         => 'khách sạn',
                    'url_param'           => 'Khách sạn',
                ];
            }
            return [
                'mode'                => 'all',
                'loai_hinh'           => '',
                'is_all'              => true,
                'is_default_category' => false,
                'label'               => 'Tất cả chỗ nghỉ',
                'plural_noun'         => 'chỗ nghỉ',
                'url_param'           => '',
            ];
        }

        if (in_array($lower, ['all', 'tat_ca', 'tat ca', 'tất cả', 'tất cả chỗ nghỉ'], true)) {
            return [
                'mode'                => 'all',
                'loai_hinh'           => '',
                'is_all'              => true,
                'is_default_category' => false,
                'label'               => 'Tất cả chỗ nghỉ',
                'plural_noun'         => 'chỗ nghỉ',
                'url_param'           => 'all',
            ];
        }

        $synonymMap = [
            'khách sạn'          => 'Khách sạn',
            'khach san'          => 'Khách sạn',
            'hotel'              => 'Khách sạn',
            'boutique hotel'     => 'Khách sạn',
            'khách sạn boutique' => 'Khách sạn',
            'resort'             => 'Resort',
            'khu nghỉ dưỡng'     => 'Resort',
            'homestay'           => 'Homestay',
            'biệt thự'           => 'Biệt thự',
            'biet thu'           => 'Biệt thự',
            'villa'              => 'Biệt thự',
            'căn hộ'             => 'Căn hộ',
            'can ho'             => 'Căn hộ',
            'căn hộ dịch vụ'     => 'Căn hộ',
            'apartment'          => 'Căn hộ',
            'hostel'             => 'Hostel',
            'nhà nghỉ tập thể'   => 'Hostel',
        ];

        $canonical = $synonymMap[$lower] ?? $trimmed;

        $nounMap = [
            'Khách sạn' => 'khách sạn',
            'Resort'    => 'resort',
            'Homestay'  => 'homestay',
            'Biệt thự'  => 'biệt thự',
            'Căn hộ'    => 'căn hộ',
            'Hostel'    => 'hostel',
        ];

        return [
            'mode'                => 'category',
            'loai_hinh'           => $canonical,
            'is_all'              => false,
            'is_default_category' => false,
            'label'               => $canonical,
            'plural_noun'         => $nounMap[$canonical] ?? mb_strtolower($canonical, 'UTF-8'),
            'url_param'           => $canonical,
        ];
    }
}

if (!function_exists('boTruncateWords')) {
    /**
     * Cắt chuỗi gọn theo ranh giới từ (không bao giờ cắt đứt giữa từ tiếng Việt).
     */
    function boTruncateWords(string $text, int $maxChars = 85): string
    {
        $clean = trim((string)preg_replace('/\s+/u', ' ', $text));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') <= $maxChars) {
            return $clean;
        }
        $slice = mb_substr($clean, 0, $maxChars, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace >= (int)($maxChars * 0.55)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }
        return rtrim($slice, " ,.;:-") . '…';
    }
}

if (!function_exists('boSanitizeCustomerTierLabel')) {
    /**
     * Chuẩn hóa nhãn trạng thái đặt phòng sang ngôn ngữ OTA tiếng Việt tự nhiên.
     */
    function boSanitizeCustomerTierLabel(string $tier, string $rawLabel = ''): string
    {
        return match ($tier) {
            'A'     => 'Đặt ngay trực tuyến',
            'B'     => 'Đặt theo yêu cầu',
            'C'     => 'Liên hệ tư vấn',
            default => $rawLabel !== '' ? 'Chưa phù hợp số khách đã chọn' : '',
        };
    }
}

if (!function_exists('boSanitizeCustomerHybridReason')) {
    /**
     * Làm sạch lý do gợi ý hiển thị trên card khách hàng:
     * - Loại bỏ 100% thông tin giá lặp lại ("Giá thực tế ... đ/đêm", "đ/đêm", "₫/đêm")
     * - Loại bỏ thuật ngữ kỹ thuật (Hybrid, Cosine, Haversine, Toa_Do_Uoc_Luong, SQL, xác minh...)
     * - Loại bỏ câu lặp sức chứa khi card đã hiển thị kế hoạch phòng riêng
     */
    function boSanitizeCustomerHybridReason(string $rawReason, bool $hasRoomPlan = false): string
    {
        $text = function_exists('formatPublicHybridReason')
            ? formatPublicHybridReason($rawReason)
            : trim($rawReason);

        if ($text === '') {
            return '';
        }

        $segments = preg_split('/\s*[·;\|]\s*/u', $text) ?: [];
        $blockedPattern = '/(giá\s*thực\s*tế|đ\/đêm|₫\/đêm|vnđ|vnd|hybrid|cosine|haversine|toa_do_uoc_luong|trọng\s*số|price=|distance=|content=|amenity=|xác\s*minh|chưa\s*đủ\s*dữ\s*liệu|is_ml_prediction|model_ready|gia_phong|phong_ton|\bsql\b|flask|mariadb|mysql|r=6371)/iu';
        $capacityPattern = '/(đáp\s*ứng\s*sức\s*chứa|phù\s*hợp\s*với\s*nhu\s*cầu\s*tìm\s*kiếm\s*và\s*sức\s*chứa|sức\s*chứa\s*\d+\s*người)/iu';

        $clean = [];
        foreach ($segments as $seg) {
            $seg = trim($seg, " \t\n\r\0\x0B.");
            if ($seg === '') {
                continue;
            }
            if (preg_match($blockedPattern, $seg)) {
                continue;
            }
            if ($hasRoomPlan && preg_match($capacityPattern, $seg)) {
                continue;
            }
            $clean[] = $seg;
            if (count($clean) >= 2) {
                break;
            }
        }

        return implode(' · ', $clean);
    }
}

function buildActiveFilterChips(string $baseFile, array $currentGet, array $opts): array
{
    $chips = [];
    $baseUrl = BASE_URL . $baseFile;
    $isCategoryPage = ($baseFile === 'khach-san.php');

    $legacyAmenityMap = [
        'am_wifi'           => 1,
        'am_ho_boi'         => 2,
        'am_cho_de_xe'      => 3,
        'am_bai_do_xe'      => 3,
        'am_nha_hang'       => 4,
        'am_dieu_hoa'       => 5,
        'am_le_tan'         => 6,
        'am_gan_bien'       => 7,
        'am_bua_sang'       => 8,
        'am_phong_gia_dinh' => 9,
        'am_phong_4'        => 9,
        'am_spa'            => 10,
        'am_gym'            => 11,
        'am_tu_lanh'        => 12,
        'am_nuoc_nong'      => 13,
        'am_voi_tam'        => 14,
    ];

    $makeRemoveUrl = static function (array $keysToUnset, ?int $removeAmenityId = null, array $overrides = [], ?string $removeBedToken = null) use ($baseUrl, $currentGet, $legacyAmenityMap): string {
        $q = $currentGet;
        $q['page'] = 1;
        foreach ($keysToUnset as $k) {
            unset($q[$k]);
        }
        foreach ($overrides as $k => $v) {
            if ($v === null) {
                unset($q[$k]);
            } else {
                $q[$k] = $v;
            }
        }
        if ($removeAmenityId !== null) {
            if (isset($q['amenities'])) {
                $arr = is_array($q['amenities']) ? $q['amenities'] : explode(',', (string)$q['amenities']);
                $arr = array_values(array_filter(array_map('intval', $arr), static fn($v) => $v > 0 && $v !== $removeAmenityId));
                if (empty($arr)) {
                    unset($q['amenities']);
                } else {
                    $q['amenities'] = $arr;
                }
            }
            foreach ($legacyAmenityMap as $legacyKey => $legacyId) {
                if ($legacyId === $removeAmenityId) {
                    unset($q[$legacyKey]);
                }
            }
            unset($q['am_' . $removeAmenityId]);
        }
        if ($removeBedToken !== null) {
            $curBeds = boNormalizeBedTypes($q['bed_types'] ?? ($q['bed_type'] ?? []));
            $curBeds = array_values(array_filter($curBeds, static fn($b) => $b !== $removeBedToken));
            unset($q['bed_type']);
            if (empty($curBeds)) {
                unset($q['bed_types'], $q['bed_mode']);
            } else {
                $q['bed_types'] = $curBeds;
            }
        }
        return $baseUrl . (!empty($q) ? '?' . http_build_query($q) : '');
    };

    if (!empty($opts['keyword'])) {
        $chips[] = [
            'label'      => 'Từ khóa: ' . $opts['keyword'],
            'remove_url' => $makeRemoveUrl(['keyword', 'expand_dvhc']),
        ];
    }
    if (!empty($opts['tinh_thanh_id']) && !empty($opts['tinh_name'])) {
        $chips[] = [
            'label'      => $opts['tinh_name'],
            'remove_url' => $makeRemoveUrl(['tinh_thanh_id', 'city']),
        ];
    }
    if (!empty($opts['dat_ngay'])) {
        $chips[] = [
            'label'      => 'Đặt ngay trực tuyến',
            'remove_url' => $makeRemoveUrl(['dat_ngay', 'co_the_dat']),
        ];
    }
    $minP = (int)($opts['min_price'] ?? 0);
    $maxP = (int)($opts['max_price'] ?? 0);
    if ($minP > 0 && $maxP > 0) {
        $chips[] = [
            'label'      => 'Giá: ' . number_format($minP, 0, ',', '.') . 'đ – ' . number_format($maxP, 0, ',', '.') . 'đ/đêm',
            'remove_url' => $makeRemoveUrl(['min_price', 'max_price']),
        ];
    } elseif ($minP > 0) {
        $chips[] = [
            'label'      => 'Giá từ ' . number_format($minP, 0, ',', '.') . 'đ/đêm',
            'remove_url' => $makeRemoveUrl(['min_price']),
        ];
    } elseif ($maxP > 0) {
        $chips[] = [
            'label'      => 'Giá đến ' . number_format($maxP, 0, ',', '.') . 'đ/đêm',
            'remove_url' => $makeRemoveUrl(['max_price']),
        ];
    }
    if (!empty($opts['stars'])) {
        $chips[] = [
            'label'      => (int)$opts['stars'] . ' sao',
            'remove_url' => $makeRemoveUrl(['stars', 'so_sao']),
        ];
    }
    if (!empty($opts['min_rating']) && (float)$opts['min_rating'] > 0) {
        $chips[] = [
            'label'      => 'Đánh giá từ ' . number_format((float)$opts['min_rating'], 1, '.', '') . '+',
            'remove_url' => $makeRemoveUrl(['min_rating']),
        ];
    }
    $showLoaiChip = array_key_exists('show_loai_hinh_chip', $opts) ? (bool)$opts['show_loai_hinh_chip'] : true;
    if ($showLoaiChip && !empty($opts['loai_hinh'])) {
        $chips[] = [
            'label'      => 'Loại hình: ' . $opts['loai_hinh'],
            'remove_url' => $isCategoryPage
                ? $makeRemoveUrl([], null, ['loai_hinh' => 'all'])
                : $makeRemoveUrl(['loai_hinh']),
        ];
    }
    if (!empty($opts['landmark_name'])) {
        $chips[] = [
            'label'      => 'Địa danh: ' . $opts['landmark_name'],
            'remove_url' => $makeRemoveUrl(['landmark_id', 'landmark_slug', 'dest_lat', 'dest_lng', 'dest_place', 'dest_source', 'radius', 'keyword'], null, ['clear_dest' => '1']),
        ];
    }
    if (!empty($opts['radius_km']) && (float)$opts['radius_km'] > 0) {
        $rFmt = rtrim(rtrim(number_format((float)$opts['radius_km'], 1, '.', ''), '0'), '.');
        $chips[] = [
            'label'      => 'Trong ' . $rFmt . ' km',
            'remove_url' => $makeRemoveUrl([], null, ['radius' => 'all']),
        ];
    }
    if (!empty($opts['bed_types']) && is_array($opts['bed_types'])) {
        $bedCat = boGetBedFilterCatalog();
        $bedModeTxt = (($opts['bed_mode'] ?? 'required') === 'preferred') ? ' (Ưu tiên)' : '';
        foreach ($opts['bed_types'] as $bTok) {
            $bLbl = $bedCat[$bTok]['label_vi'] ?? $bTok;
            $chips[] = [
                'label'      => 'Giường: ' . $bLbl . $bedModeTxt,
                'remove_url' => $makeRemoveUrl([], null, [], (string)$bTok),
            ];
        }
    }
    if (!empty($opts['amenity_ids']) && !empty($opts['tien_nghi_by_id'])) {
        foreach ($opts['amenity_ids'] as $tnId) {
            if (isset($opts['tien_nghi_by_id'][$tnId])) {
                $chips[] = [
                    'label'      => $opts['tien_nghi_by_id'][$tnId]['Ten_Tien_Nghi'],
                    'remove_url' => $makeRemoveUrl([], (int)$tnId),
                ];
            }
        }
    }
    return $chips;
}

/**
 * [BC93] Ưu tiên tuyệt đối khách sạn có tên khớp chính xác hoặc bắt đầu bằng từ khóa tìm kiếm.
 */
function prioritizeExactHotelNameMatches(array $rows, string $keyword): array
{
    $kw = trim($keyword);
    if ($kw === '' || count($rows) <= 1) {
        return $rows;
    }
    $kwLower = mb_strtolower($kw, 'UTF-8');
    $exact   = [];
    $prefix  = [];
    $contain = [];
    $others  = [];
    foreach ($rows as $r) {
        $nameLower = mb_strtolower(trim((string)($r['Ten_Khach_San'] ?? '')), 'UTF-8');
        if ($nameLower === $kwLower) {
            $exact[] = $r;
        } elseif (str_starts_with($nameLower, $kwLower)) {
            $prefix[] = $r;
        } elseif (mb_strpos($nameLower, $kwLower, 0, 'UTF-8') !== false) {
            $contain[] = $r;
        } else {
            $others[] = $r;
        }
    }
    return array_merge($exact, $prefix, $contain, $others);
}

/**
 * [BC94.3 / BC176] Điều kiện SQL chuẩn cho bộ lọc "Có thể đặt ngay":
 * - Kiểm tra quyền kinh doanh (k.Trang_Thai='active'), DOITAC xác minh, CHINHSACH_KHACHSAN xác minh,
 *   và tồn tại ít nhất 1 loại phòng active có GIA_PHONG active + PHONG_TON còn trống toàn bộ các đêm lưu trú.
 * - KHÔNG ép 1 dòng LOAI_PHONG đơn lẻ phải gánh toàn bộ K phòng khi rooms >= 2 hoặc room_mode = 'auto',
 *   để KHÔNG loại nhầm tổ hợp nhiều hạng phòng khác nhau (VD: 1×Double + 1×Twin cho 4 người lớn / 2 phòng).
 * - Khi room_mode = 'manual' và rooms = 1: lọc chặt sức chứa 1 phòng đơn lẻ (So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da).
 */
function buildBookableNowSqlFilter(array $demand, ?int $rooms, int $adults, int $children, array &$params): string
{
    $roomMode = (string)($demand['room_mode'] ?? ($rooms === null ? 'auto' : 'manual'));
    $isSingleManual = ($roomMode === 'manual' && $rooms === 1);

    $capClauses = " AND lp_bk.Trang_Thai_Mo_Ban = 'mo_ban'"
        . " AND lp_bk.So_Nguoi_Lon_Toi_Da IS NOT NULL"
        . " AND lp_bk.So_Nguoi_Lon_Toi_Da > 0";
    if ($isSingleManual) {
        $reqAdults   = max(1, $adults);
        $reqChildren = max(0, $children);
        $params[':bn_adults']   = $reqAdults;
        $params[':bn_children'] = $reqChildren;
        $params[':bn_total']    = $reqAdults + $reqChildren;
        $capClauses .= ' AND lp_bk.So_Nguoi_Lon_Toi_Da >= :bn_adults'
            . ' AND COALESCE(lp_bk.So_Tre_Em_Toi_Da, 0) >= :bn_children'
            . ' AND COALESCE(lp_bk.Tong_Suc_Chua_Toi_Da, lp_bk.So_Nguoi_Lon_Toi_Da + COALESCE(lp_bk.So_Tre_Em_Toi_Da, 0)) >= :bn_total';
    }

    $stockDateClause = "pt_bk.Ngay_Luu_Tru >= CURDATE() AND pt_bk.So_Phong_Con_Trong >= 1 AND COALESCE(pt_bk.Dung_Ban, 0) = 0";
    $havingNights    = "";
    if (!empty($demand['date_valid']) && !empty($demand['checkin']) && !empty($demand['checkout']) && (int)($demand['nights'] ?? 0) > 0) {
        $params[':bn_ci']     = (string)$demand['checkin'];
        $params[':bn_co']     = (string)$demand['checkout'];
        $params[':bn_nights'] = (int)$demand['nights'];
        $stockDateClause = "pt_bk.Ngay_Luu_Tru >= :bn_ci AND pt_bk.Ngay_Luu_Tru < :bn_co AND pt_bk.So_Phong_Con_Trong >= 1 AND COALESCE(pt_bk.Dung_Ban, 0) = 0";
        $havingNights    = " GROUP BY lp_bk.Ma_Loai_Phong HAVING COUNT(DISTINCT pt_bk.Ngay_Luu_Tru) >= :bn_nights";
    }

    return "(
        k.Trang_Thai = 'active'
        AND EXISTS (
            SELECT 1
            FROM   DOITAC dt_bk
            WHERE  dt_bk.Ma_Doi_Tac = k.Ma_Doi_Tac
              AND  dt_bk.Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND  dt_bk.Duoc_Phep_Nhan_Booking = 1
        )
        AND EXISTS (
            SELECT 1
            FROM   CHINHSACH_KHACHSAN cs_bk
            WHERE  cs_bk.Ma_Khach_San = k.Ma_Khach_San
              AND  cs_bk.Trang_Thai_Xac_Minh_Chinh_Sach = 'da_xac_minh'
        )
        AND EXISTS (
            SELECT 1
            FROM   LOAI_PHONG lp_bk
            JOIN   GIA_PHONG  gp_bk ON gp_bk.Ma_Loai_Phong = lp_bk.Ma_Loai_Phong
            JOIN   PHONG_TON  pt_bk ON pt_bk.Ma_Loai_Phong = lp_bk.Ma_Loai_Phong
            WHERE  lp_bk.Ma_Khach_San = k.Ma_Khach_San
              AND  lp_bk.Trang_Thai   = 'active'
              AND  gp_bk.Trang_Thai   = 'active'
              AND  (COALESCE(k.An_Danh_Muc_Chinh, 0) = 1 OR COALESCE(pt_bk.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed')
              {$capClauses}
              AND  {$stockDateClause}
            {$havingNights}
        )
    )";
}
