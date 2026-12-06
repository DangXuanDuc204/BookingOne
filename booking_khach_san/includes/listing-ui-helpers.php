<?php
/**
 * [BC86.2 / BC175] Helper lọc danh mục chuẩn hóa, active filter chips,
 * sanitize copy khách hàng và điều kiện SQL "Đặt ngay trực tuyến".
 */

if (!function_exists('boGetCanonicalPropertyTypes')) {
    function boGetCanonicalPropertyTypes(): array
    {
        return ['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ'];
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
        ];

        $canonical = $synonymMap[$lower] ?? $trimmed;

        $nounMap = [
            'Khách sạn' => 'khách sạn',
            'Resort'    => 'resort',
            'Homestay'  => 'homestay',
            'Biệt thự'  => 'biệt thự',
            'Căn hộ'    => 'căn hộ',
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

    $makeRemoveUrl = static function (array $keysToUnset, ?int $removeAmenityId = null, array $overrides = []) use ($baseUrl, $currentGet, $legacyAmenityMap): string {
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
    if (!empty($opts['radius_km']) && (float)$opts['radius_km'] > 0) {
        $chips[] = [
            'label'      => 'Trong ' . (int)$opts['radius_km'] . ' km',
            'remove_url' => $makeRemoveUrl([], null, ['radius' => 'all']),
        ];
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
 * [BC94.3] Điều kiện SQL chuẩn cho bộ lọc "Có thể đặt ngay":
 * kiểm tra đồng thời quyền kinh doanh (k.Trang_Thai='active'), chính sách xác minh,
 * loại phòng active, sức chứa khách/phòng, giá active và tồn phòng đủ cho TOÀN BỘ số đêm.
 */
function buildBookableNowSqlFilter(array $demand, int $rooms, int $adults, int $children, array &$params): string
{
    $reqRooms = max(1, $rooms);
    $minAdultsPerRoom = max(1, (int)ceil(max(1, $adults) / $reqRooms));
    $minChildrenPerRoom = $children > 0 ? (int)ceil($children / $reqRooms) : 0;

    $params[':bn_rooms']  = $reqRooms;
    $params[':bn_adults'] = $minAdultsPerRoom;

    $childClause = $minChildrenPerRoom > 0
        ? " AND COALESCE(lp_bk.So_Tre_Em_Toi_Da, 0) >= :bn_children"
        : "";
    if ($minChildrenPerRoom > 0) {
        $params[':bn_children'] = $minChildrenPerRoom;
    }

    $stockDateClause = "pt_bk.Ngay_Luu_Tru >= CURDATE() AND pt_bk.So_Phong_Con_Trong >= :bn_rooms AND COALESCE(pt_bk.Dung_Ban, 0) = 0";
    $havingNights    = "";
    if (!empty($demand['date_valid']) && !empty($demand['checkin']) && !empty($demand['checkout']) && (int)($demand['nights'] ?? 0) > 0) {
        $params[':bn_ci']     = (string)$demand['checkin'];
        $params[':bn_co']     = (string)$demand['checkout'];
        $params[':bn_nights'] = (int)$demand['nights'];
        $stockDateClause = "pt_bk.Ngay_Luu_Tru >= :bn_ci AND pt_bk.Ngay_Luu_Tru < :bn_co AND pt_bk.So_Phong_Con_Trong >= :bn_rooms AND COALESCE(pt_bk.Dung_Ban, 0) = 0";
        $havingNights    = " GROUP BY lp_bk.Ma_Loai_Phong HAVING COUNT(DISTINCT pt_bk.Ngay_Luu_Tru) >= :bn_nights";
    }

    return "(
        k.Trang_Thai = 'active'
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
              AND  COALESCE(lp_bk.So_Nguoi_Lon_Toi_Da, 0) >= :bn_adults
              {$childClause}
              AND  {$stockDateClause}
            {$havingNights}
        )
    )";
}
