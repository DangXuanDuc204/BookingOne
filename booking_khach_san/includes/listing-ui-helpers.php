<?php
/**
 * [BC86.2] Helper render chip tiêu chí đang lọc có nút xóa từng tiêu chí & xóa tất cả.
 */
function buildActiveFilterChips(string $baseFile, array $currentGet, array $opts): array
{
    $chips = [];
    $baseUrl = BASE_URL . $baseFile;

    $makeRemoveUrl = static function (array $keysToUnset, ?int $removeAmenityId = null) use ($baseUrl, $currentGet): string {
        $q = $currentGet;
        $q['page'] = 1;
        foreach ($keysToUnset as $k) {
            unset($q[$k]);
        }
        if ($removeAmenityId !== null && isset($q['amenities'])) {
            $arr = is_array($q['amenities']) ? $q['amenities'] : explode(',', (string)$q['amenities']);
            $arr = array_values(array_filter(array_map('intval', $arr), static fn($v) => $v > 0 && $v !== $removeAmenityId));
            if (empty($arr)) {
                unset($q['amenities']);
            } else {
                $q['amenities'] = $arr;
            }
        }
        return $baseUrl . (!empty($q) ? '?' . http_build_query($q) : '');
    };

    if (!empty($opts['keyword'])) {
        $chips[] = ['label' => 'Từ khóa: ' . $opts['keyword'], 'remove_url' => $makeRemoveUrl(['keyword'])];
    }
    if (!empty($opts['tinh_thanh_id']) && !empty($opts['tinh_name'])) {
        $chips[] = ['label' => $opts['tinh_name'], 'remove_url' => $makeRemoveUrl(['tinh_thanh_id'])];
    }
    if (!empty($opts['stars'])) {
        $chips[] = ['label' => (int)$opts['stars'] . ' sao', 'remove_url' => $makeRemoveUrl(['stars', 'so_sao'])];
    }
    if (!empty($opts['loai_hinh'])) {
        $chips[] = ['label' => $opts['loai_hinh'], 'remove_url' => $makeRemoveUrl(['loai_hinh'])];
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
