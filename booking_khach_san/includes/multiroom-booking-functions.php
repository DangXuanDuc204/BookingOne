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
if (!function_exists('boClassifyRoomCapacityFit') && is_file(__DIR__ . '/capacity-fit-functions.php')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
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
 * [BC179 AUD-BC179-05] Single authoritative system-wide tax/fee & budget policy configuration reader.
 * Precedence:
 *   1. Runtime / OS / Outside-webroot env (`BOOKINGONE_DEFAULT_VAT_PCT`, `BOOKINGONE_DEFAULT_SERVICE_FEE_PCT`,
 *      `BOOKINGONE_TAX_BASE_POLICY`, `BOOKINGONE_BUDGET_DEFAULT_SCOPE`, `BOOKINGONE_BUDGET_INCLUDES_TAX_DEFAULT`)
 *   2. Optional outside-webroot policy file `storage_secure_config/financial_policy.json`
 *   3. Canonical schema defaults (centralized in this single function — ZERO scattered literals in SQL/PHP/JS)
 *
 * @return array{
 *   default_vat_pct: float,
 *   default_service_fee_pct: float,
 *   default_total_pct: float,
 *   default_label: string,
 *   tax_base_policy: string,
 *   budget_default_scope: string,
 *   budget_strict_includes_tax_default: bool
 * }
 */
function boGetSystemTaxConfig(): array
{
    static $jsonPolicyCache = null;
    if ($jsonPolicyCache === null) {
        $jsonPolicyCache = [];
        $policyPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage_secure_config' . DIRECTORY_SEPARATOR . 'financial_policy.json';
        if (is_file($policyPath) && is_readable($policyPath)) {
            $decoded = json_decode((string)@file_get_contents($policyPath), true);
            if (is_array($decoded)) {
                $jsonPolicyCache = $decoded;
            }
        }
    }

    $readKey = static function (string $envKey, string $jsonKey, string $fallback) use ($jsonPolicyCache): string {
        if (isset($_ENV[$envKey]) && is_scalar($_ENV[$envKey]) && trim((string)$_ENV[$envKey]) !== '') {
            return trim((string)$_ENV[$envKey]);
        }
        if (isset($_SERVER[$envKey]) && is_scalar($_SERVER[$envKey]) && trim((string)$_SERVER[$envKey]) !== '') {
            return trim((string)$_SERVER[$envKey]);
        }
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            $cliVal = getenv($envKey);
            if ($cliVal !== false && trim((string)$cliVal) !== '') {
                return trim((string)$cliVal);
            }
        }
        if (function_exists('boEnv')) {
            $envVal = boEnv($envKey, '');
            if ($envVal !== '') {
                return $envVal;
            }
        }
        if (isset($jsonPolicyCache[$jsonKey]) && is_scalar($jsonPolicyCache[$jsonKey]) && trim((string)$jsonPolicyCache[$jsonKey]) !== '') {
            return trim((string)$jsonPolicyCache[$jsonKey]);
        }
        return $fallback;
    };

    $rawVat  = $readKey('BOOKINGONE_DEFAULT_VAT_PCT', 'tax.default_vat_pct', '10.0');
    $rawFee  = $readKey('BOOKINGONE_DEFAULT_SERVICE_FEE_PCT', 'tax.default_service_fee_pct', '0.0');
    $rawBase = strtolower($readKey('BOOKINGONE_TAX_BASE_POLICY', 'tax.taxable_base_policy', 'room_only'));
    $rawScp  = strtolower($readKey('BOOKINGONE_BUDGET_DEFAULT_SCOPE', 'budget.default_scope', 'per_night_total'));
    $rawInc  = strtolower($readKey('BOOKINGONE_BUDGET_INCLUDES_TAX_DEFAULT', 'budget.strict_includes_tax_default', '0'));

    $vatPct = is_numeric($rawVat) ? max(0.0, min(50.0, round((float)$rawVat, 2))) : 10.0;
    $feePct = is_numeric($rawFee) ? max(0.0, min(50.0, round((float)$rawFee, 2))) : 0.0;
    $totPct = max(0.0, min(50.0, round($vatPct + $feePct, 2)));
    $label  = rtrim(rtrim(number_format($totPct, 2, '.', ''), '0'), '.');

    $taxBasePolicy = in_array($rawBase, ['room_only', 'room_plus_extra_bed', 'full_pre_discount_subtotal'], true)
        ? $rawBase
        : 'room_only';
    $budgetScope = in_array($rawScp, ['per_room_night', 'per_night_total', 'total_stay'], true)
        ? $rawScp
        : 'per_night_total';
    $incTaxDefault = in_array($rawInc, ['1', 'true', 'yes', 'on'], true);

    return [
        'default_vat_pct'                    => $vatPct,
        'default_service_fee_pct'            => $feePct,
        'default_total_pct'                  => $totPct,
        'default_label'                      => $label,
        'tax_base_policy'                    => $taxBasePolicy,
        'budget_default_scope'               => $budgetScope,
        'budget_strict_includes_tax_default' => $incTaxDefault,
    ];
}

/**
 * [BC179 AUD-BC179-05] Compute mandatory VAT + service fee VND amount consistently under configured tax_base_policy.
 *
 * @param array<string, mixed> $taxInfo Result from boGetHotelTaxFeeRate() or boGetSystemTaxConfig()
 */
function boComputeConfigurableTaxAmount(
    float $roomSubtotal,
    float $extraBedSubtotal,
    float $servicesSubtotal,
    array $taxInfo
): float {
    $totalPct = max(0.0, min(50.0, (float)($taxInfo['total_pct'] ?? $taxInfo['default_total_pct'] ?? 0.0)));
    if ($totalPct <= 0.0) {
        return 0.0;
    }
    $policy = (string)($taxInfo['tax_base_policy'] ?? 'room_only');
    if ($policy === 'full_pre_discount_subtotal') {
        $taxableBase = max(0.0, $roomSubtotal) + max(0.0, $extraBedSubtotal) + max(0.0, $servicesSubtotal);
    } elseif ($policy === 'room_plus_extra_bed') {
        $taxableBase = max(0.0, $roomSubtotal) + max(0.0, $extraBedSubtotal);
    } else {
        $taxableBase = max(0.0, $roomSubtotal);
    }
    return round($taxableBase * ($totalPct / 100.0));
}

/**
 * Resolve hotel's real VAT & Service Fee rate via 2-tier authoritative hierarchy:
 *   Tier 1: Partner contractual rate `DOITAC.(Ty_Le_Thue_VAT, Ty_Le_Phi_Dich_Vu)` when `ks.Ma_Doi_Tac IS NOT NULL`
 *   Tier 2: Centralized system config `boGetSystemTaxConfig()` (ZERO hardcoded SQL COALESCE 10.00 literals!)
 *
 * @return array{vat_pct: float, service_fee_pct: float, total_pct: float, label: string, tax_base_policy: string, source: string}
 */
function boGetHotelTaxFeeRate(PDO $db, int $hotelId): array
{
    $sysCfg = boGetSystemTaxConfig();
    $vatPct = $sysCfg['default_vat_pct'];
    $feePct = $sysCfg['default_service_fee_pct'];
    $source = 'system_config';

    if ($hotelId > 0) {
        try {
            $st = $db->prepare("
                SELECT ks.Ma_Doi_Tac,
                       dt.Ty_Le_Thue_VAT     AS dt_vat_pct,
                       dt.Ty_Le_Phi_Dich_Vu  AS dt_fee_pct
                FROM   KHACHSAN ks
                LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
                WHERE  ks.Ma_Khach_San = :hid
                LIMIT  1
            ");
            $st->execute([':hid' => $hotelId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['Ma_Doi_Tac']) && ($row['dt_vat_pct'] !== null || $row['dt_fee_pct'] !== null)) {
                $vatPct = ($row['dt_vat_pct'] !== null && is_numeric($row['dt_vat_pct']))
                    ? max(0.0, min(50.0, round((float)$row['dt_vat_pct'], 2)))
                    : $sysCfg['default_vat_pct'];
                $feePct = ($row['dt_fee_pct'] !== null && is_numeric($row['dt_fee_pct']))
                    ? max(0.0, min(50.0, round((float)$row['dt_fee_pct'], 2)))
                    : $sysCfg['default_service_fee_pct'];
                $source = 'partner_doitac';
            }
        } catch (Throwable $e) {
            $vatPct = $sysCfg['default_vat_pct'];
            $feePct = $sysCfg['default_service_fee_pct'];
            $source = 'system_config_fallback';
        }
    }

    $totalPct = max(0.0, min(50.0, round($vatPct + $feePct, 2)));
    $label = rtrim(rtrim(number_format($totalPct, 2, '.', ''), '0'), '.');
    return [
        'vat_pct'         => $vatPct,
        'service_fee_pct' => $feePct,
        'total_pct'       => $totalPct,
        'label'           => $label,
        'tax_base_policy' => $sysCfg['tax_base_policy'],
        'source'          => $source,
    ];
}

/**
 * [BC176] Display priority rank for canonical bed types so Vietnamese summaries read naturally
 * (e.g. "1 Giường King + 2 Giường đơn", "1 Giường đôi + 1 Giường đơn").
 */
function boBedDisplayOrderRank(string $code): int
{
    static $ranks = [
        'king'      => 1,
        'queen'     => 2,
        'double'    => 3,
        'bunk'      => 4,
        'single'    => 5,
        'sofa_bed'  => 6,
        'extra_bed' => 7,
    ];
    $k = strtolower(trim($code));
    return $ranks[$k] ?? 99;
}

/**
 * [BC176] Bulk-fetch structured bed configurations from `loai_phong_giuong` + `loai_giuong_chuan`
 * for 1 or N room types in a single query (0 N+1).
 *
 * Returns map `[Ma_Loai_Phong => [
 *   'groups' => [Nhom_Cau_Hinh => ['nhom', 'label', 'zones_label', 'total_beds', 'items' => [...]]],
 *   'is_flexible' => bool,
 *   'summary_vi' => string,
 *   'zones_vi' => string,
 *   'total_beds_primary' => int,
 *   'bed_codes' => string[],
 * ]]`.
 *
 * @param array<int, int|string> $roomTypeIds
 * @return array<int, array<string, mixed>>
 */
function boFetchStructuredBedsForRoomTypes(PDO $db, array $roomTypeIds): array
{
    $cleanIds = [];
    foreach ($roomTypeIds as $rawId) {
        $id = (int)$rawId;
        if ($id > 0) {
            $cleanIds[$id] = $id;
        }
    }
    if (empty($cleanIds)) {
        return [];
    }
    ksort($cleanIds, SORT_NUMERIC);
    $idList = array_values($cleanIds);
    $ph     = implode(',', array_fill(0, count($idList), '?'));

    $rows = [];
    try {
        $st = $db->prepare("
            SELECT lpg.Ma_Cau_Hinh_Giuong,
                   lpg.Ma_Loai_Phong,
                   lpg.Nhom_Cau_Hinh,
                   lpg.So_Luong_Giuong,
                   lpg.Vi_Tri_Phong_Ngu,
                   lpg.Ghi_Chu,
                   lgc.Ma_Loai_Giuong,
                   lgc.Ma_Code,
                   lgc.Ten_Tieng_Viet,
                   lgc.Ten_Tieng_Anh,
                   lgc.Kich_Thuoc_Tham_Khao,
                   lgc.Goi_Y_Suc_Chua_Nguoi,
                   lgc.La_Giuong_Phu,
                   lgc.Thu_Tu_Hien_Thi
            FROM   loai_phong_giuong lpg
            JOIN   loai_giuong_chuan lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
            WHERE  lpg.Ma_Loai_Phong IN ({$ph})
              AND  lpg.So_Luong_Giuong > 0
            ORDER  BY lpg.Ma_Loai_Phong ASC, lpg.Nhom_Cau_Hinh ASC, lgc.Thu_Tu_Hien_Thi ASC, lpg.Ma_Cau_Hinh_Giuong ASC
        ");
        $st->execute($idList);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $grouped = [];
    foreach ($rows as $row) {
        $rid  = (int)$row['Ma_Loai_Phong'];
        $nhom = max(1, (int)($row['Nhom_Cau_Hinh'] ?? 1));
        $qty  = max(1, (int)($row['So_Luong_Giuong'] ?? 1));
        $code = strtolower(trim((string)($row['Ma_Code'] ?? '')));
        $tenVi = trim((string)($row['Ten_Tieng_Viet'] ?? 'Giường'));
        $zone  = trim((string)($row['Vi_Tri_Phong_Ngu'] ?? ''));

        $grouped[$rid][$nhom][] = [
            'ma_cau_hinh_giuong' => (int)$row['Ma_Cau_Hinh_Giuong'],
            'ma_loai_giuong'     => (int)$row['Ma_Loai_Giuong'],
            'code'               => $code,
            'ten_tieng_viet'     => $tenVi,
            'ten_tieng_anh'      => trim((string)($row['Ten_Tieng_Anh'] ?? '')),
            'kich_thuoc'         => trim((string)($row['Kich_Thuoc_Tham_Khao'] ?? '')),
            'goi_y_suc_chua'     => (int)($row['Goi_Y_Suc_Chua_Nguoi'] ?? 1),
            'la_giuong_phu'      => ((int)($row['La_Giuong_Phu'] ?? 0) === 1),
            'so_luong'           => $qty,
            'vi_tri_phong_ngu'   => $zone,
            'ghi_chu'            => trim((string)($row['Ghi_Chu'] ?? '')),
            'rank'               => boBedDisplayOrderRank($code),
        ];
    }

    $result = [];
    foreach ($grouped as $rid => $nhomMap) {
        ksort($nhomMap, SORT_NUMERIC);
        $groupsOut      = [];
        $groupLabels    = [];
        $primaryZones   = '';
        $primaryBedSum  = 0;
        $maxBedsAny     = 0;
        $hasTwinGroup   = false;
        $bedCodes       = [];

        foreach ($nhomMap as $nhom => $items) {
            usort($items, static function (array $a, array $b): int {
                if ($a['rank'] !== $b['rank']) {
                    return $a['rank'] <=> $b['rank'];
                }
                return $a['ma_cau_hinh_giuong'] <=> $b['ma_cau_hinh_giuong'];
            });

            // Aggregate same bed code across zones for concise summary, while keeping zone breakdown
            $aggByCode = [];
            $zoneParts = [];
            $distinctZones = [];
            $totalBeds = 0;
            $singleQtyInGroup = 0;

            foreach ($items as $it) {
                $qty = (int)$it['so_luong'];
                $totalBeds += $qty;
                $normCode = strtolower(trim((string)($it['code'] ?? '')));
                if ($normCode !== '') {
                    $bedCodes[$normCode] = $normCode;
                    if ($normCode === 'single') {
                        $singleQtyInGroup += $qty;
                    } elseif ($normCode === 'twin') {
                        $hasTwinGroup = true;
                    }
                }
                $aggKey = $normCode !== '' ? $normCode : $it['ten_tieng_viet'];
                if (!isset($aggByCode[$aggKey])) {
                    $aggByCode[$aggKey] = [
                        'qty'   => 0,
                        'label' => $it['ten_tieng_viet'],
                        'rank'  => $it['rank'],
                    ];
                }
                $aggByCode[$aggKey]['qty'] += $qty;

                if ($it['vi_tri_phong_ngu'] !== '') {
                    $distinctZones[$it['vi_tri_phong_ngu']] = true;
                    $zoneParts[] = $it['vi_tri_phong_ngu'] . ': ' . $it['so_luong'] . ' ' . $it['ten_tieng_viet'];
                }
            }

            if ($singleQtyInGroup >= 2) {
                $hasTwinGroup = true;
            }
            if ($totalBeds > $maxBedsAny) {
                $maxBedsAny = $totalBeds;
            }

            uasort($aggByCode, static fn(array $a, array $b): int => $a['rank'] <=> $b['rank']);
            $labelParts = [];
            foreach ($aggByCode as $agg) {
                $labelParts[] = $agg['qty'] . ' ' . $agg['label'];
            }
            $groupLabel = implode(' + ', $labelParts);
            $zonesLabel = (count($distinctZones) >= 2) ? implode(' · ', $zoneParts) : '';

            $groupsOut[$nhom] = [
                'nhom'        => $nhom,
                'label'       => $groupLabel,
                'zones_label' => $zonesLabel,
                'total_beds'  => $totalBeds,
                'items'       => $items,
            ];
            $groupLabels[] = $groupLabel;

            if ($primaryBedSum === 0) {
                $primaryBedSum = $totalBeds;
                $primaryZones  = $zonesLabel;
            }
        }

        if ($hasTwinGroup) {
            $bedCodes['twin'] = 'twin';
        }
        $normalizedBedCodes = array_values($bedCodes);
        $hasDoubleLike = !empty(array_intersect(['double', 'queen', 'king'], $normalizedBedCodes));
        $primaryBedCodes = array_values(array_intersect(
            ['single', 'double', 'queen', 'king', 'twin', 'bunk'],
            $normalizedBedCodes
        ));

        $result[$rid] = [
            'groups'             => $groupsOut,
            'is_flexible'        => (count($groupsOut) >= 2),
            'summary_vi'         => implode(' hoặc ', $groupLabels),
            'zones_vi'           => $primaryZones,
            'total_beds_primary' => $primaryBedSum,
            'max_beds_any_group' => $maxBedsAny,
            'bed_codes'          => $normalizedBedCodes,
            'primary_bed_codes'  => $primaryBedCodes,
            'has_double_like'    => $hasDoubleLike,
            'has_twin_group'     => $hasTwinGroup,
        ];
    }

    return $result;
}

/**
 * [BC177] Bulk-fetch forensic photo classification (`QUAN_TRI_BAN_QUYEN_ANH.Phan_Loai_Phap_Y`)
 * and customer-safe disclosure label for room/hotel image paths in 1 query (0 N+1).
 *
 * When `Phan_Loai_Phap_Y === 'REAL_GENERIC_ROOM_PHOTO'`, emits discreet disclosure
 * `"Ảnh chụp minh họa loại phòng"`. When `Phan_Loai_Phap_Y === 'REAL_GENERIC_HOTEL_PHOTO'`,
 * emits `"Ảnh chụp minh họa khách sạn"`.
 *
 * @param array<int, string|null> $paths
 * @return array<string, array{phan_loai_phap_y: string, vai_tro_anh: string, disclosure_label: string, is_generic_room_photo: bool, is_generic_hotel_photo: bool}>
 */
function boFetchPhotoForensicMetaBatch(PDO $db, array $paths): array
{
    $cleanPaths = [];
    foreach ($paths as $raw) {
        $norm = ltrim(str_replace('\\', '/', trim((string)$raw)), '/');
        if ($norm !== '') {
            $cleanPaths[$norm] = $norm;
        }
    }
    if (empty($cleanPaths)) {
        return [];
    }

    $idList = array_values($cleanPaths);
    $ph     = implode(',', array_fill(0, count($idList), '?'));
    $out    = [];
    try {
        $st = $db->prepare("
            SELECT Duong_Dan_Anh, Phan_Loai_Phap_Y, Vai_Tro_Anh
            FROM   QUAN_TRI_BAN_QUYEN_ANH
            WHERE  Duong_Dan_Anh IN ({$ph})
        ");
        $st->execute($idList);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $k = ltrim(str_replace('\\', '/', trim((string)($row['Duong_Dan_Anh'] ?? ''))), '/');
            if ($k === '') {
                continue;
            }
            $plpy = strtoupper(trim((string)($row['Phan_Loai_Phap_Y'] ?? '')));
            $role = strtolower(trim((string)($row['Vai_Tro_Anh'] ?? '')));
            $isGenericRoom  = ($plpy === 'REAL_GENERIC_ROOM_PHOTO');
            $isGenericHotel = ($plpy === 'REAL_GENERIC_HOTEL_PHOTO');
            $disclosure     = $isGenericRoom
                ? 'Ảnh chụp minh họa loại phòng'
                : ($isGenericHotel ? 'Ảnh chụp minh họa khách sạn' : '');
            $out[$k] = [
                'phan_loai_phap_y'       => $plpy,
                'vai_tro_anh'            => $role,
                'disclosure_label'       => $disclosure,
                'is_generic_room_photo'  => $isGenericRoom,
                'is_generic_hotel_photo' => $isGenericHotel,
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/**
 * [BC177] Resolve forensic classification & disclosure metadata for a single image path.
 *
 * @param array<string, array<string, mixed>> $forensicMap
 * @return array{phan_loai_phap_y: string, vai_tro_anh: string, disclosure_label: string, is_generic_room_photo: bool, is_generic_hotel_photo: bool}
 */
function boResolvePhotoForensicMeta(?string $rawPath, array $forensicMap): array
{
    $norm = ltrim(str_replace('\\', '/', trim((string)$rawPath)), '/');
    if ($norm !== '' && isset($forensicMap[$norm])) {
        return $forensicMap[$norm];
    }
    return [
        'phan_loai_phap_y'       => '',
        'vai_tro_anh'            => '',
        'disclosure_label'       => '',
        'is_generic_room_photo'  => false,
        'is_generic_hotel_photo' => false,
    ];
}

/**
 * [BC176 + BC177] Unified single-room-type occupancy capacity computation.
 * Eliminates the Wave 1 Q11/Q12 divergence (NEVER defaults NULL So_Tre_Em_Toi_Da to 2):
 *  - Strict mode (`$allowReferenceNullCap = false`, default for instant checkout dat-phong.php & xu-ly-dat-phong.php):
 *      - max_adults_per_room   = So_Nguoi_Lon_Toi_Da (must be > 0; NULL rejected!)
 *      - max_children_per_room = COALESCE(So_Tre_Em_Toi_Da, 0)
 *      - max_total_per_room    = COALESCE(Tong_Suc_Chua_Toi_Da, So_Nguoi_Lon_Toi_Da + COALESCE(So_Tre_Em_Toi_Da, 0))
 *  - Reference request mode (`$allowReferenceNullCap = true`, strictly for tham_khao/cho_xac_minh rooms on yeu-cau-dat-phong.php):
 *      - Honestly handles `So_Nguoi_Lon_Toi_Da IS NULL` without fabricating adult/child splits:
 *        * If `Tong_Suc_Chua_Toi_Da > 0`, enforces total capacity (`adults + children <= Tong_Suc_Chua_Toi_Da * qty`).
 *        * If both `So_Nguoi_Lon_Toi_Da` and `Tong_Suc_Chua_Toi_Da` are NULL, marks `total_cap_unverified = true`
 *          so the request form allows submitting for hotel confirmation instead of displaying "0 người lớn".
 *
 * @param array<string, mixed> $roomRow
 * @return array<string, mixed>
 */
function boComputeRoomOccupancyCaps(array $roomRow, int $qty = 1, bool $allowReferenceNullCap = false): array
{
    $qtyNorm = max(1, $qty);
    $ten     = trim((string)($roomRow['Ten_Loai_Phong'] ?? $roomRow['ten_loai_phong'] ?? 'Loại phòng'));
    $meta    = boExtractRoomCapacityMeta($roomRow);

    // Chặn dữ liệu trẻ em âm không hợp lệ
    $rawMaxC = $roomRow['So_Tre_Em_Toi_Da'] ?? $roomRow['max_children_per_room'] ?? null;
    if ($rawMaxC !== null && $rawMaxC !== '' && (!is_numeric($rawMaxC) || (int)$rawMaxC < 0)) {
        return [
            'ok'                      => false,
            'reason'                  => 'missing_capacity_data',
            'capacity_fit_state'      => BO_CAP_UNKNOWN_CAPACITY,
            'intrinsic_tier'          => $meta['intrinsic_tier'],
            'message'                 => 'Loại phòng "' . $ten . '" có dữ liệu sức chứa trẻ em không hợp lệ.',
            'max_adults_per_room'     => $meta['max_adults'],
            'max_children_per_room'   => null,
            'max_total_per_room'      => $meta['effective_total'],
            'adults_cap_unverified'   => ($meta['max_adults'] === null),
            'child_policy_unverified' => true,
            'total_cap_unverified'    => ($meta['effective_total'] === null),
            'line_max_adults'         => $meta['max_adults'] !== null ? ($meta['max_adults'] * $qtyNorm) : null,
            'line_max_children'       => 0,
            'line_max_total'          => $meta['effective_total'] !== null ? ($meta['effective_total'] * $qtyNorm) : null,
            'qty'                     => $qtyNorm,
        ];
    }

    $maxA            = $meta['max_adults'];
    $maxC            = $meta['max_children'];
    $effC            = (int)$meta['effective_children'];
    $effT            = $meta['effective_total'];
    $childUnverified = ($maxC === null);

    if ($maxA === null) {
        if ($allowReferenceNullCap) {
            $hasRefTotal = ($effT !== null && $effT > 0);
            return [
                'ok'                      => true,
                'reason'                  => $hasRefTotal ? 'reference_total_cap_only' : 'reference_capacity_unverified',
                'capacity_fit_state'      => $hasRefTotal ? BO_CAP_CONDITIONAL_FIT : BO_CAP_UNKNOWN_CAPACITY,
                'intrinsic_tier'          => $meta['intrinsic_tier'],
                'message'                 => $hasRefTotal
                    ? ('Tối đa ' . $effT . ' khách/phòng (chưa tách giới hạn người lớn — cần khách sạn xác nhận).')
                    : 'Chưa công bố sức chứa (sẽ được khách sạn xác nhận khi liên hệ).',
                'max_adults_per_room'     => null,
                'max_children_per_room'   => $maxC,
                'max_total_per_room'      => $effT,
                'adults_cap_unverified'   => true,
                'child_policy_unverified' => $childUnverified,
                'total_cap_unverified'    => !$hasRefTotal,
                'line_max_adults'         => null,
                'line_max_children'       => $maxC !== null ? ($maxC * $qtyNorm) : null,
                'line_max_total'          => $hasRefTotal ? ($effT * $qtyNorm) : null,
                'qty'                     => $qtyNorm,
            ];
        }
        $isTotalOnly = ($effT !== null && $effT > 0);
        return [
            'ok'                      => false,
            'reason'                  => $isTotalOnly ? 'conditional_fit_requires_confirmation' : 'missing_capacity_data',
            'capacity_fit_state'      => $isTotalOnly ? BO_CAP_CONDITIONAL_FIT : BO_CAP_UNKNOWN_CAPACITY,
            'intrinsic_tier'          => $meta['intrinsic_tier'],
            'message'                 => $isTotalOnly
                ? ('Loại phòng "' . $ten . '" chỉ công bố tổng sức chứa (' . $effT . ' khách/phòng), chưa tách giới hạn người lớn nên không hỗ trợ đặt tức thì. Vui lòng gửi yêu cầu đặt phòng để khách sạn xác nhận.')
                : ('Loại phòng "' . $ten . '" chưa công bố sức chứa người lớn, không thể đặt tức thì.'),
            'max_adults_per_room'     => null,
            'max_children_per_room'   => $maxC,
            'max_total_per_room'      => $effT,
            'adults_cap_unverified'   => true,
            'child_policy_unverified' => $childUnverified,
            'total_cap_unverified'    => !$isTotalOnly,
            'line_max_adults'         => 0,
            'line_max_children'       => 0,
            'line_max_total'          => $isTotalOnly ? ($effT * $qtyNorm) : 0,
            'qty'                     => $qtyNorm,
        ];
    }

    // [BC178 Layer 6] Tôn trọng chặt chẽ Tong_Suc_Chua_Toi_Da (KHÔNG nâng max($maxA, $rawTotal)!)
    $maxTotal    = (int)$effT;
    $effAdultCap = min($maxA, $maxTotal);
    $effChildCap = min($effC, $maxTotal);

    return [
        'ok'                      => true,
        'reason'                  => 'ok',
        'capacity_fit_state'      => BO_CAP_VERIFIED_FIT,
        'intrinsic_tier'          => 'explicit_adult',
        'message'                 => 'Hợp lệ.',
        'max_adults_per_room'     => $effAdultCap,
        'max_children_per_room'   => $effChildCap,
        'max_total_per_room'      => $maxTotal,
        'adults_cap_unverified'   => false,
        'child_policy_unverified' => $childUnverified,
        'total_cap_unverified'    => false,
        'line_max_adults'         => $effAdultCap * $qtyNorm,
        'line_max_children'       => $effChildCap * $qtyNorm,
        'line_max_total'          => $maxTotal * $qtyNorm,
        'qty'                     => $qtyNorm,
    ];
}

/**
 * [BC178 Layer 6] Unified 4-State aggregate occupancy validation across 1 or N room lines,
 * delegating directly to boClassifyComboCapacityFit().
 *
 * - Instant booking (`$allowReferenceNullCap = false`): strictly requires `state === BO_CAP_VERIFIED_FIT` (`allow_instant_booking === true`).
 * - Consultation request (`$allowReferenceNullCap = true`): strictly blocks `BO_CAP_NOT_FIT`; allows `BO_CAP_VERIFIED_FIT`,
 *   `BO_CAP_CONDITIONAL_FIT`, and `BO_CAP_UNKNOWN_CAPACITY` while returning `capacity_fit_state` & `requires_adult_limit_confirmation`.
 *
 * @param array<int, array{room_row: array<string, mixed>, qty: int}> $roomEntries
 * @return array<string, mixed>
 */
function boValidateAggregateOccupancy(array $roomEntries, int $adults, int $children, bool $allowReferenceNullCap = false): array
{
    $makeFail = static function (string $reason, string $message, string $state = BO_CAP_NOT_FIT, array $extra = []): array {
        return array_merge([
            'ok'                                => false,
            'reason'                            => $reason,
            'message'                           => $message,
            'capacity_fit_state'                => $state,
            'allow_instant_booking'             => false,
            'requires_adult_limit_confirmation' => in_array($state, [BO_CAP_CONDITIONAL_FIT, BO_CAP_UNKNOWN_CAPACITY], true),
            'badge_vi'                          => boCapStateMeta($state)['badge_vi'],
            'badge_detail_vi'                   => $message,
            'badge_tone'                        => boCapStateMeta($state)['badge_tone'],
            'total_rooms'                       => 0,
            'total_max_adults'                  => 0,
            'total_max_children'                => 0,
            'total_max_capacity'                => 0,
            'has_unverified_adult_cap'          => false,
            'has_unverified_child_policy'       => false,
            'has_unverified_total_cap'          => false,
            'per_line_caps'                     => [],
            'combo_fit'                         => null,
        ], $extra);
    };

    if ($adults < 1) {
        return $makeFail('invalid_input', 'Số lượng người lớn phải từ 1 trở lên.');
    }
    if ($children < 0) {
        return $makeFail('invalid_input', 'Số lượng trẻ em không hợp lệ.');
    }
    if (empty($roomEntries)) {
        return $makeFail('invalid_input', 'Thiếu thông tin loại phòng cần kiểm tra sức chứa.');
    }

    $comboItems            = [];
    $perLineCaps           = [];
    $totalRooms            = 0;
    $hasUnverifiedAdultCap = false;
    $hasUnverifiedChildPol = false;
    $hasUnverifiedTotalCap = false;

    foreach ($roomEntries as $idx => $entry) {
        $row  = is_array($entry['room_row'] ?? null) ? $entry['room_row'] : $entry;
        $qty  = max(1, (int)($entry['qty'] ?? $entry['so_luong_phong'] ?? 1));
        $caps = boComputeRoomOccupancyCaps($row, $qty, $allowReferenceNullCap);

        if (empty($caps['ok']) && ($caps['reason'] ?? '') === 'missing_capacity_data' && !$allowReferenceNullCap && ($caps['intrinsic_tier'] ?? '') === 'explicit_adult') {
            return $makeFail('missing_capacity_data', (string)$caps['message'], BO_CAP_UNKNOWN_CAPACITY, ['per_line_caps' => $perLineCaps]);
        }

        $totalRooms += $qty;
        if (!empty($caps['adults_cap_unverified'])) {
            $hasUnverifiedAdultCap = true;
        }
        if (!empty($caps['child_policy_unverified'])) {
            $hasUnverifiedChildPol = true;
        }
        if (!empty($caps['total_cap_unverified'])) {
            $hasUnverifiedTotalCap = true;
        }
        $perLineCaps[$idx] = $caps;
        $comboItems[]      = ['room' => $row, 'qty' => $qty];
    }

    $comboFit  = boClassifyComboCapacityFit($comboItems, $adults, $children);
    $badge     = boFormatRoomCapacityBadgeVi($comboFit, true);
    $fitState  = (string)$comboFit['state'];
    $reasonCod = (string)($comboFit['reason_code'] ?? '');
    $sumAdults = $comboFit['max_adults'];
    $sumChild  = (int)$comboFit['effective_children'];
    $sumTotal  = $comboFit['effective_total'];
    $totalGuests = $adults + $children;

    $base = [
        'capacity_fit_state'                => $fitState,
        'allow_instant_booking'             => !empty($comboFit['allow_instant_booking']),
        'requires_adult_limit_confirmation' => !empty($comboFit['requires_adult_limit_confirmation']),
        'badge_vi'                          => $badge['label_vi'],
        'badge_detail_vi'                   => $badge['detail_vi'],
        'badge_tone'                        => $badge['tone'],
        'total_rooms'                       => $totalRooms,
        'total_max_adults'                  => $sumAdults,
        'total_max_children'                => $hasUnverifiedAdultCap ? null : $sumChild,
        'total_max_capacity'                => $sumTotal,
        'has_unverified_adult_cap'          => $hasUnverifiedAdultCap,
        'has_unverified_child_policy'       => $hasUnverifiedChildPol,
        'has_unverified_total_cap'          => $hasUnverifiedTotalCap,
        'per_line_caps'                     => $perLineCaps,
        'combo_fit'                         => $comboFit,
    ];

    if ($fitState === BO_CAP_NOT_FIT) {
        if ($reasonCod === 'excess_rooms_exceed_adults') {
            $msg = 'Mỗi phòng lưu trú cần có ít nhất 1 người lớn đi kèm: không thể đặt ' . $totalRooms . ' phòng cho ' . $adults . ' người lớn. Vui lòng giảm số phòng xuống tối đa ' . $adults . ' phòng.';
            return array_merge($base, ['ok' => false, 'reason' => 'excess_rooms_exceed_adults', 'message' => $msg]);
        }
        if ($reasonCod === 'unsupervised_child_room') {
            $msg = 'Mỗi phòng có trẻ em lưu trú bắt buộc phải có ít nhất 1 người lớn đi kèm trong cùng phòng. Tổ hợp ' . $totalRooms . ' phòng đã chọn không đủ chỗ bố trí ' . $children . ' trẻ em đi kèm ' . $adults . ' người lớn — vui lòng chọn hạng phòng gia đình hoặc hạng phòng có sức chứa lớn hơn.';
            return array_merge($base, ['ok' => false, 'reason' => 'unsupervised_child_room', 'message' => $msg]);
        }
        if ($reasonCod === 'adult_limit_exceeded') {
            $msg = 'Tổng sức chứa các phòng đã chọn chỉ tối đa ' . (int)$sumAdults . ' người lớn (' . $totalRooms . ' phòng), không đủ cho ' . $adults . ' người lớn. Vui lòng chọn thêm phòng hoặc đổi sang hạng phòng có sức chứa lớn hơn.';
            return array_merge($base, ['ok' => false, 'reason' => 'exceed_adults', 'message' => $msg]);
        }
        if ($reasonCod === 'child_limit_exceeded') {
            $reason = $hasUnverifiedChildPol ? 'unverified_child_policy' : 'exceed_children';
            $msg    = $hasUnverifiedChildPol
                ? 'Một số loại phòng đã chọn chưa xác minh chính sách trẻ em (sức chứa trẻ em đã xác minh: tối đa ' . $sumChild . ' trẻ em cho ' . $totalRooms . ' phòng), không đủ cho ' . $children . ' trẻ em. Vui lòng chọn thêm phòng hoặc đổi sang hạng phòng gia đình / có sức chứa lớn hơn.'
                : 'Tổng sức chứa trẻ em của các phòng đã chọn chỉ tối đa ' . $sumChild . ' trẻ em (' . $totalRooms . ' phòng), không đủ cho ' . $children . ' trẻ em. Vui lòng chọn thêm phòng hoặc đổi sang hạng phòng có sức chứa lớn hơn.';
            return array_merge($base, ['ok' => false, 'reason' => $reason, 'message' => $msg]);
        }
        $msg = 'Tổng số khách (' . $totalGuests . ' khách: ' . $adults . ' người lớn' . ($children > 0 ? ', ' . $children . ' trẻ em' : '') . ') vượt tổng sức chứa tối đa của các phòng đã chọn (' . (int)$sumTotal . ' khách cho ' . $totalRooms . ' phòng). Vui lòng chọn thêm phòng hoặc đổi sang hạng phòng có sức chứa lớn hơn.';
        return array_merge($base, ['ok' => false, 'reason' => 'exceed_total_capacity', 'message' => $msg]);
    }

    if ($fitState === BO_CAP_VERIFIED_FIT) {
        return array_merge($base, [
            'ok'      => true,
            'reason'  => 'ok',
            'message' => 'Hợp lệ.',
        ]);
    }

    // CONDITIONAL_FIT hoặc UNKNOWN_CAPACITY: TUYỆT ĐỐI CHẶN đặt tức thì ($allowReferenceNullCap === false)
    if (!$allowReferenceNullCap) {
        $reason = ($fitState === BO_CAP_CONDITIONAL_FIT)
            ? 'conditional_fit_requires_confirmation'
            : 'unknown_capacity_requires_confirmation';
        $msg = ($fitState === BO_CAP_CONDITIONAL_FIT)
            ? 'Một số hạng phòng đã chọn chỉ công bố tổng sức chứa (' . (int)$sumTotal . ' khách cho ' . $totalRooms . ' phòng) và chưa tách giới hạn người lớn nên không đủ điều kiện đặt phòng tức thì. Vui lòng chọn hạng phòng đã xác thực hoặc gửi yêu cầu đặt phòng để khách sạn xác nhận.'
            : 'Một số hạng phòng đã chọn chưa công bố sức chứa nên không hỗ trợ đặt phòng tức thì. Vui lòng sử dụng chức năng Gửi yêu cầu đặt phòng để khách sạn xác nhận.';
        return array_merge($base, [
            'ok'      => false,
            'reason'  => $reason,
            'message' => $msg,
        ]);
    }

    // Chế độ yêu cầu tư vấn ($allowReferenceNullCap === true): kiểm tra hàng rào chống lạm dụng biểu mẫu khi UNKNOWN_CAPACITY
    if ($fitState === BO_CAP_UNKNOWN_CAPACITY && ($adults > 200 || $children > 100)) {
        return array_merge($base, [
            'ok'      => false,
            'reason'  => 'exceed_form_bounds',
            'message' => 'Số lượng khách vượt giới hạn gửi yêu cầu trực tuyến (tối đa 200 người lớn, 100 trẻ em). Vui lòng liên hệ trực tiếp bộ phận hỗ trợ.',
        ]);
    }

    return array_merge($base, [
        'ok'      => true,
        'reason'  => ($fitState === BO_CAP_CONDITIONAL_FIT) ? 'reference_total_cap_only' : 'reference_capacity_unverified',
        'message' => 'Hợp lệ (cần khách sạn xác nhận giới hạn người lớn / sức chứa).',
    ]);
}

/**
 * [BC176 + BC177] Enrich a room row (e.g. from brFetchRoom() on yeu-cau-dat-phong.php) with live
 * BC176/BC177 occupancy columns (`Tong_Suc_Chua_Toi_Da`, `Hang_Phong_Chuan`, `Chinh_Sach_Tuoi_Tre_Em`,
 * `Cho_Phep_Giuong_Phu`, `Phi_Giuong_Phu`, `Cau_Hinh_Giuong_Linh_Hoat`, `Trang_Thai_Mo_Ban`) and structured bed details.
 *
 * @param array<string, mixed> $roomRow
 * @return array<string, mixed>
 */
function boEnrichRoomRowWithOccupancyAndBeds(PDO $db, array $roomRow, bool $allowReferenceNullCap = false): array
{
    $rid = (int)($roomRow['Ma_Loai_Phong'] ?? 0);
    if ($rid <= 0) {
        return $roomRow;
    }

    try {
        $st = $db->prepare("
            SELECT Hang_Phong_Chuan,
                   So_Nguoi_Lon_Toi_Da,
                   So_Tre_Em_Toi_Da,
                   Tong_Suc_Chua_Toi_Da,
                   Chinh_Sach_Tuoi_Tre_Em,
                   Loai_Giuong,
                   Cho_Phep_Giuong_Phu,
                   Phi_Giuong_Phu,
                   Cau_Hinh_Giuong_Linh_Hoat,
                   Trang_Thai_Mo_Ban
            FROM   LOAI_PHONG
            WHERE  Ma_Loai_Phong = :rid
            LIMIT  1
        ");
        $st->execute([':rid' => $rid]);
        $extra = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($extra)) {
            $roomRow = array_merge($roomRow, $extra);
        }
    } catch (Throwable $e) {
        // Giữ nguyên dữ liệu hiện có nếu schema cũ thiếu cột mới
    }

    $bedsMap = boFetchStructuredBedsForRoomTypes($db, [$rid]);
    $bedInfo = $bedsMap[$rid] ?? null;
    $fallbackBed = trim((string)($roomRow['Loai_Giuong'] ?? ''));

    $roomRow['bed_groups']                = is_array($bedInfo) ? (array)$bedInfo['groups'] : [];
    $roomRow['bed_summary_vi']            = (is_array($bedInfo) && ($bedInfo['summary_vi'] ?? '') !== '')
        ? (string)$bedInfo['summary_vi']
        : $fallbackBed;
    $roomRow['bed_zones_vi']              = is_array($bedInfo) ? (string)($bedInfo['zones_vi'] ?? '') : '';
    $roomRow['bed_total_count']           = is_array($bedInfo) ? (int)($bedInfo['total_beds_primary'] ?? 0) : 0;
    $roomRow['cau_hinh_giuong_linh_hoat'] = (is_array($bedInfo) && !empty($bedInfo['is_flexible']))
        || ((int)($roomRow['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0) === 1);
    $roomRow['occupancy_caps']            = boComputeRoomOccupancyCaps($roomRow, 1, $allowReferenceNullCap);

    return $roomRow;
}

/**
 * [BC176] Server-authoritative validation & pricing for optional Extra Beds (opt-in only).
 * Client NEVER supplies price — fee is read strictly from LIVE MariaDB `LOAI_PHONG.Phi_Giuong_Phu`
 * and verified against `LOAI_PHONG.Cho_Phep_Giuong_Phu = 1`.
 *
 * @param array<int, array<string, mixed>> $roomLines
 * @param array<int|string, mixed> $rawExtraBedChecked e.g. $_POST['extra_bed'] ([rt_id => '1'])
 * @param array<int|string, mixed> $rawExtraBedQty     e.g. $_POST['extra_bed_qty'] ([rt_id => '2'])
 * @return array<string, mixed>
 */
function boValidateAndPriceExtraBeds(
    array $roomLines,
    array $rawExtraBedChecked,
    int $nights,
    array $rawExtraBedQty = []
): array {
    $nightsNorm = max(1, $nights);
    $lineByRid  = [];
    foreach ($roomLines as $line) {
        $rid = (int)($line['ma_loai_phong'] ?? 0);
        if ($rid > 0) {
            $lineByRid[$rid] = $line;
        }
    }

    $items      = [];
    $subtotal   = 0.0;
    $totalCount = 0;
    $noteParts  = [];

    foreach ($rawExtraBedChecked as $rawRid => $rawVal) {
        $rid = (int)$rawRid;
        $valInt = is_numeric($rawVal) ? (int)$rawVal : (($rawVal === 'on' || $rawVal === 'true') ? 1 : 0);
        if ($rid <= 0 || $valInt <= 0) {
            continue;
        }
        if (!isset($lineByRid[$rid])) {
            return [
                'ok'               => false,
                'reason'           => 'invalid_extra_bed_room',
                'message'          => 'Yêu cầu giường phụ không khớp với hạng phòng đã chọn.',
                'total_extra_beds' => 0,
                'subtotal'         => 0.0,
                'items'            => [],
                'by_room_id'       => [],
                'note_summary'     => '',
            ];
        }
        $line       = $lineByRid[$rid];
        $ten        = (string)($line['ten_loai_phong'] ?? ('Loại phòng #' . $rid));
        $lineQty    = max(1, (int)($line['so_luong_phong'] ?? 1));
        $allowExtra = !empty($line['cho_phep_giuong_phu']);
        if (!$allowExtra) {
            return [
                'ok'               => false,
                'reason'           => 'extra_bed_not_allowed',
                'message'          => 'Loại phòng "' . $ten . '" không hỗ trợ kê thêm giường phụ.',
                'total_extra_beds' => 0,
                'subtotal'         => 0.0,
                'items'            => [],
                'by_room_id'       => [],
                'note_summary'     => '',
            ];
        }

        $requestedQty = isset($rawExtraBedQty[$rid]) && is_numeric($rawExtraBedQty[$rid])
            ? (int)$rawExtraBedQty[$rid]
            : $valInt;
        $ebQty = max(1, min($lineQty, $requestedQty));

        $rawFee      = $line['phi_giuong_phu'] ?? null;
        $feePerNight = ($rawFee !== null && is_numeric($rawFee) && (float)$rawFee > 0.0)
            ? round((float)$rawFee, 2)
            : 0.0;
        $lineTotal   = round($feePerNight * $ebQty * $nightsNorm, 2);

        $item = [
            'ma_loai_phong'   => $rid,
            'ten_loai_phong'  => $ten,
            'so_luong'        => $ebQty,
            'so_dem'          => $nightsNorm,
            'phi_moi_dem'     => $feePerNight,
            'thanh_tien'      => $lineTotal,
            'phi_xac_nhan_ks' => ($feePerNight <= 0.0),
        ];
        $items[]      = $item;
        $subtotal     = round($subtotal + $lineTotal, 2);
        $totalCount  += $ebQty;
        $noteParts[]  = $ten . ' ×' . $ebQty . ' giường phụ ('
            . ($feePerNight > 0.0
                ? ('+' . number_format($feePerNight, 0, ',', '.') . ' ₫/đêm × ' . $nightsNorm . ' đêm = ' . number_format($lineTotal, 0, ',', '.') . ' ₫')
                : 'phí xác nhận tại khách sạn')
            . ')';
    }

    $byRoomId = [];
    foreach ($items as $it) {
        $byRoomId[(int)$it['ma_loai_phong']] = $it;
    }

    return [
        'ok'               => true,
        'reason'           => 'ok',
        'message'          => 'Hợp lệ.',
        'total_extra_beds' => $totalCount,
        'subtotal'         => $subtotal,
        'items'            => $items,
        'by_room_id'       => $byRoomId,
        'note_summary'     => !empty($noteParts) ? ('[GIƯỜNG PHỤ] ' . implode('; ', $noteParts)) : '',
    ];
}

/**
 * [BC176] Validate optional flexible bed preference selections (for rooms with `Cau_Hinh_Giuong_Linh_Hoat = 1`)
 * strictly against DB `loai_phong_giuong.Nhom_Cau_Hinh`.
 *
 * @param array<int, array<string, mixed>> $roomLines
 * @param array<int|string, mixed> $rawBedPrefs e.g. $_POST['bed_pref'] ([rt_id => nhom_cau_hinh])
 * @return array{selections: array<int, array<string, mixed>>, note_summary: string}
 */
function boParseAndValidateBedPreferences(array $roomLines, array $rawBedPrefs): array
{
    $selections = [];
    $noteParts  = [];
    foreach ($roomLines as $line) {
        $rid = (int)($line['ma_loai_phong'] ?? 0);
        if ($rid <= 0 || empty($line['cau_hinh_giuong_linh_hoat'])) {
            continue;
        }
        $groups = is_array($line['bed_groups'] ?? null) ? $line['bed_groups'] : [];
        if (count($groups) < 2) {
            continue;
        }
        $chosenNhom = isset($rawBedPrefs[$rid]) && is_numeric($rawBedPrefs[$rid]) ? (int)$rawBedPrefs[$rid] : 0;
        if ($chosenNhom > 0 && isset($groups[$chosenNhom])) {
            $lbl = (string)($groups[$chosenNhom]['label'] ?? '');
            $ten = (string)($line['ten_loai_phong'] ?? ('Loại phòng #' . $rid));
            $selections[$rid] = [
                'ma_loai_phong' => $rid,
                'nhom_cau_hinh' => $chosenNhom,
                'label'         => $lbl,
            ];
            if ($lbl !== '') {
                $noteParts[] = $ten . ': ' . $lbl;
            }
        }
    }
    return [
        'selections'   => $selections,
        'note_summary' => !empty($noteParts) ? ('[CẤU HÌNH GIƯỜNG] ' . implode('; ', $noteParts)) : '',
    ];
}

/**
 * Deterministic greedy guest allocation across booked room lines (sorted by Ma_Loai_Phong ASC).
 * Guarantees SUM(so_nguoi_lon) === $totalAdults, SUM(so_tre_em) === $totalChildren,
 * and respects per-line adult, child, and aggregate total (`Tong_Suc_Chua_Toi_Da`) capacities
 * whenever combined room capacity suffices.
 *
 * @param array<int, array<string, mixed>> $roomLines
 * @return array<int, array<string, mixed>>
 */
/**
 * [BC179 AUD-BC179-07 VULN-GC-03/04 FIX]
 * Allocate guests deterministically at the PHYSICAL ROOM-SLOT level ($totalRooms = sum(qty), NOT $lineCount!)
 * enforcing Theorem-1 adult supervision & strict guest conservation:
 *   - 1 <= adult_s <= max_adults_s for EVERY physical room slot s in 1..K (0 unsupervised child rooms, 0 empty ghost rooms)
 *   - 0 <= child_s <= max_children_s and adult_s + child_s <= max_total_s for EVERY slot s
 *   - sum(adult_s) === $totalAdults AND sum(child_s) === $totalChildren (0 silent child drop!)
 * Aggregates verified physical slots back to room-type lines with `slot_allocations` & `_allocation_valid`.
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

    $reqAdults   = max(0, $totalAdults);
    $reqChildren = max(0, $totalChildren);
    $reqTotal    = $reqAdults + $reqChildren;

    // 1. Expand room-type lines into K = sum(qty) individual physical room slots
    $slots = [];
    $lineQtys = [];
    $sumCapA = 0;
    $sumSupC = 0;
    $sumSupT = 0;
    $anyZeroAdult = false;

    foreach ($lines as $idx => $line) {
        $qty  = max(1, (int)($line['so_luong_phong'] ?? $line['So_Luong_Phong'] ?? $line['qty'] ?? 1));
        $maxA = max(0, (int)($line['max_adults_per_room'] ?? $line['So_Nguoi_Lon_Toi_Da'] ?? 2));
        $rawC = $line['max_children_per_room'] ?? $line['So_Tre_Em_Toi_Da'] ?? 0;
        $maxC = ($rawC === null || $rawC === '') ? 0 : max(0, (int)$rawC);
        $rawT = $line['max_total_per_room'] ?? $line['Tong_Suc_Chua_Toi_Da'] ?? null;
        $maxT = ($rawT !== null && $rawT !== '' && is_numeric($rawT) && (int)$rawT > 0)
            ? (int)$rawT
            : ($maxA + $maxC);
        $maxA = min($maxA, $maxT);
        $maxC = min($maxC, $maxT);

        $lineQtys[$idx] = $qty;
        if ($maxA < 1 || $maxT < 1) {
            $anyZeroAdult = true;
        }
        $cTilde       = max(0, min($maxC, $maxT - 1));
        $tHat         = min($maxA + $cTilde, $maxT);
        $remACap      = max(0, $maxA - 1);
        $remTCap      = max(0, $tHat - 1);
        $freeExtraA   = max(0, min($remACap, $remTCap - $cTilde));
        $sharedExtraA = max(0, $remACap - $freeExtraA);

        for ($q = 0; $q < $qty; $q++) {
            $slots[] = [
                'line_idx'       => $idx,
                'slot_in_line'   => $q + 1,
                'max_a'          => $maxA,
                'max_c'          => $maxC,
                'max_t'          => $maxT,
                'c_tilde'        => $cTilde,
                't_hat'          => $tHat,
                'free_extra_a'   => $freeExtraA,
                'shared_extra_a' => $sharedExtraA,
                'alloc_a'        => 0,
                'alloc_c'        => 0,
            ];
            $sumCapA += $maxA;
            $sumSupC += $cTilde;
            $sumSupT += $tHat;
        }
    }

    $totalRooms = count($slots);
    $feasible = (
        $totalRooms >= 1
        && !$anyZeroAdult
        && $reqAdults >= $totalRooms
        && $sumCapA >= $reqAdults
        && $sumSupC >= $reqChildren
        && $sumSupT >= $reqTotal
    );

    $remAdults   = $reqAdults;
    $remChildren = $reqChildren;

    if ($feasible) {
        // Pass 0: Reserve 1 mandatory supervising adult in EVERY physical room slot (fixes VULN-GC-04 when qty >= 2)
        foreach ($slots as &$s) {
            $s['alloc_a'] = 1;
        }
        unset($s);
        $remAdults = $reqAdults - $totalRooms;

        // Pass 1: Place extra adults into zero-child-cost capacity (free_extra_a)
        foreach ($slots as &$s) {
            if ($remAdults <= 0) {
                break;
            }
            $take = min((int)$s['free_extra_a'], $remAdults);
            if ($take > 0) {
                $s['alloc_a'] += $take;
                $remAdults -= $take;
            }
        }
        unset($s);

        // Pass 2: Place remaining extra adults into shared capacity (shared_extra_a)
        foreach ($slots as &$s) {
            if ($remAdults <= 0) {
                break;
            }
            $take = min((int)$s['shared_extra_a'], $remAdults);
            if ($take > 0) {
                $s['alloc_a'] += $take;
                $remAdults -= $take;
            }
        }
        unset($s);

        // Pass 3: Place children up to min(max_c, max_t - alloc_a)
        foreach ($slots as &$s) {
            if ($remChildren <= 0) {
                break;
            }
            $capCLeft = max(0, min((int)$s['max_c'], (int)$s['max_t'] - (int)$s['alloc_a']));
            $take = min($capCLeft, $remChildren);
            if ($take > 0) {
                $s['alloc_c'] += $take;
                $remChildren -= $take;
            }
        }
        unset($s);

        if ($remAdults !== 0 || $remChildren !== 0) {
            $feasible = false;
        }
    }

    // 2. Aggregate verified physical slots back to room-type lines
    $lineCount     = count($lines);
    $allocAdults   = array_fill(0, $lineCount, 0);
    $allocChildren = array_fill(0, $lineCount, 0);
    $lineSlotsMap  = array_fill(0, $lineCount, []);

    foreach ($slots as $s) {
        $lIdx = (int)$s['line_idx'];
        $allocAdults[$lIdx]   += (int)$s['alloc_a'];
        $allocChildren[$lIdx] += (int)$s['alloc_c'];
        $lineSlotsMap[$lIdx][] = [
            'slot'       => (int)$s['slot_in_line'],
            'adults'     => (int)$s['alloc_a'],
            'children'   => (int)$s['alloc_c'],
            'max_adults' => (int)$s['max_a'],
            'max_children' => (int)$s['max_c'],
            'max_total'  => (int)$s['max_t'],
        ];
    }

    foreach ($lines as $idx => &$line) {
        $line['so_nguoi_lon']       = $allocAdults[$idx];
        $line['so_tre_em']          = $allocChildren[$idx];
        $line['So_Nguoi_Lon']       = $allocAdults[$idx];
        $line['So_Tre_Em']          = $allocChildren[$idx];
        $line['slot_allocations']   = $lineSlotsMap[$idx];
        $line['_allocation_valid']  = $feasible;
        $line['_unplaced_adults']   = $feasible ? 0 : $remAdults;
        $line['_unplaced_children'] = $feasible ? 0 : $remChildren;
    }
    unset($line);

    return $lines;
}

/**
 * [BC179 AUD-BC179-07] Hard server-side conservation verifier (Invariants I1..I5):
 * Verifies every physical room slot has 1 <= adult_s <= max_a_s, 0 <= child_s <= max_c_s,
 * adult_s + child_s <= max_t_s, sum(adult_s) === totalAdults, and sum(child_s) === totalChildren.
 *
 * @param array<int, array<string, mixed>> $allocatedLines
 * @return array{ok: bool, reason: string, message: string, total_adults: int, total_children: int, total_slots: int}
 */
function boVerifyAllocatedLinesConservation(array $allocatedLines, int $totalAdults, int $totalChildren): array
{
    if (empty($allocatedLines)) {
        return [
            'ok'             => false,
            'reason'         => 'empty_allocated_lines',
            'message'        => 'Không có dòng phòng nào để phân bổ khách.',
            'total_adults'   => 0,
            'total_children' => 0,
            'total_slots'    => 0,
        ];
    }

    $sumAdults   = 0;
    $sumChildren = 0;
    $sumSlots    = 0;

    foreach ($allocatedLines as $line) {
        if (array_key_exists('_allocation_valid', $line) && empty($line['_allocation_valid'])) {
            return [
                'ok'             => false,
                'reason'         => 'guest_conservation_failed',
                'message'        => 'Không thể phân bổ đủ số người lớn và trẻ em theo yêu cầu (mỗi phòng bắt buộc có ít nhất 1 người lớn đi kèm).',
                'total_adults'   => $sumAdults,
                'total_children' => $sumChildren,
                'total_slots'    => $sumSlots,
            ];
        }

        $qty     = max(1, (int)($line['so_luong_phong'] ?? $line['So_Luong_Phong'] ?? $line['qty'] ?? 1));
        $lineA   = (int)($line['so_nguoi_lon'] ?? $line['So_Nguoi_Lon'] ?? 0);
        $lineC   = (int)($line['so_tre_em'] ?? $line['So_Tre_Em'] ?? 0);
        $slots   = is_array($line['slot_allocations'] ?? null) ? $line['slot_allocations'] : [];

        if ($lineA < $qty) {
            return [
                'ok'             => false,
                'reason'         => 'unsupervised_room_slot',
                'message'        => 'Mỗi phòng lưu trú bắt buộc phải có ít nhất 1 người lớn đi kèm.',
                'total_adults'   => $sumAdults,
                'total_children' => $sumChildren,
                'total_slots'    => $sumSlots,
            ];
        }

        if (!empty($slots)) {
            if (count($slots) !== $qty) {
                return [
                    'ok'             => false,
                    'reason'         => 'slot_count_mismatch',
                    'message'        => 'Số phòng phân bổ chi tiết không khớp số lượng phòng đã chọn.',
                    'total_adults'   => $sumAdults,
                    'total_children' => $sumChildren,
                    'total_slots'    => $sumSlots,
                ];
            }
            $slotSumA = 0;
            $slotSumC = 0;
            foreach ($slots as $s) {
                $sa   = (int)($s['adults'] ?? 0);
                $sc   = (int)($s['children'] ?? 0);
                $maxA = (int)($s['max_adults'] ?? ($line['max_adults_per_room'] ?? 2));
                $maxC = (int)($s['max_children'] ?? ($line['max_children_per_room'] ?? 0));
                $maxT = (int)($s['max_total'] ?? ($line['max_total_per_room'] ?? ($maxA + $maxC)));
                if ($sa < 1 || $sa > $maxA || $sc < 0 || $sc > $maxC || ($sa + $sc) > $maxT) {
                    return [
                        'ok'             => false,
                        'reason'         => 'slot_bounds_violated',
                        'message'        => 'Phân bổ khách theo từng phòng vượt sức chứa hoặc thiếu người lớn đi kèm trong phòng.',
                        'total_adults'   => $sumAdults,
                        'total_children' => $sumChildren,
                        'total_slots'    => $sumSlots,
                    ];
                }
                $slotSumA += $sa;
                $slotSumC += $sc;
                $sumSlots++;
            }
            if ($slotSumA !== $lineA || $slotSumC !== $lineC) {
                return [
                    'ok'             => false,
                    'reason'         => 'slot_to_line_sum_mismatch',
                    'message'        => 'Tổng phân bổ khách theo từng phòng không khớp dòng đặt phòng.',
                    'total_adults'   => $sumAdults,
                    'total_children' => $sumChildren,
                    'total_slots'    => $sumSlots,
                ];
            }
        } else {
            $sumSlots += $qty;
        }

        $sumAdults   += $lineA;
        $sumChildren += $lineC;
    }

    if ($sumAdults !== $totalAdults || $sumChildren !== $totalChildren) {
        return [
            'ok'             => false,
            'reason'         => 'guest_conservation_mismatch',
            'message'        => 'Tổng số khách phân bổ (' . $sumAdults . ' người lớn, ' . $sumChildren . ' trẻ em) không bảo toàn đúng số khách yêu cầu (' . $totalAdults . ' người lớn, ' . $totalChildren . ' trẻ em).',
            'total_adults'   => $sumAdults,
            'total_children' => $sumChildren,
            'total_slots'    => $sumSlots,
        ];
    }

    return [
        'ok'             => true,
        'reason'         => 'ok',
        'message'        => 'Bảo toàn 100% số khách ở cấp độ từng phòng vật lý.',
        'total_adults'   => $sumAdults,
        'total_children' => $sumChildren,
        'total_slots'    => $sumSlots,
    ];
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
    int $children,
    array $extraBedSelection = [],
    array $extraBedQty = []
): array {
    $emptyResult = static function (string $reason, string $message, array $extra = []) use ($hotelId, $checkin, $checkout, $guests, $children): array {
        return array_merge([
            'ok'                                => false,
            'capacity_ok'                       => false,
            'capacity_fit_state'                => BO_CAP_NOT_FIT,
            'allow_instant_booking'             => false,
            'requires_adult_limit_confirmation' => false,
            'capacity_badge_vi'                 => 'Không đủ sức chứa',
            'capacity_badge_tone'               => 'rose',
            'pricing_ok'                        => false,
            'availability_ok'                   => false,
            'extra_bed_ok'                      => true,
            'reason'                      => $reason,
            'message'                     => $message,
            'warnings'                    => [],
            'hotel_id'                    => $hotelId,
            'checkin'                     => $checkin,
            'checkout'                    => $checkout,
            'nights'                      => 0,
            'guests'                      => $guests,
            'children'                    => $children,
            'total_rooms'                 => 0,
            'distinct_room_types'         => 0,
            'is_multi_room_type'          => false,
            'total_max_adults'            => 0,
            'total_max_children'          => 0,
            'total_max_capacity'          => 0,
            'has_unverified_child_policy' => false,
            'room_subtotal'               => 0.0,
            'extra_bed_subtotal'          => 0.0,
            'extra_bed_count'             => 0,
            'extra_bed_items'             => [],
            'extra_bed_note'              => '',
            'room_plus_extra_bed'         => 0.0,
            'vat_pct'                     => boGetSystemTaxConfig()['default_vat_pct'],
            'service_fee_pct'             => boGetSystemTaxConfig()['default_service_fee_pct'],
            'tax_fee_pct'                 => boGetSystemTaxConfig()['default_total_pct'],
            'tax_fee_label'               => boGetSystemTaxConfig()['default_label'],
            'tax_base_policy'             => boGetSystemTaxConfig()['tax_base_policy'],
            'tax_fee_amount'              => 0.0,
            'room_plus_tax'               => 0.0,
            'grand_room_plus_tax'         => 0.0,
            'lines'                       => [],
            'room_items'                  => [],
            'summary_text'                => '',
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
        $lpCheck = $fetchedRows[$rid];
        if (array_key_exists('Trang_Thai_Mo_Ban', $lpCheck)) {
            $ttmb = strtolower(trim((string)($lpCheck['Trang_Thai_Mo_Ban'] ?? '')));
            if ($ttmb !== 'mo_ban') {
                $tenLp = trim((string)($lpCheck['Ten_Loai_Phong'] ?? ('#' . $rid)));
                $msgMb = in_array($ttmb, ['tham_khao', 'cho_xac_minh', ''], true)
                    ? 'Loại phòng "' . $tenLp . '" hiện đang ở trạng thái tham khảo hoặc chờ xác minh, chưa mở đặt phòng trực tuyến.'
                    : 'Loại phòng "' . $tenLp . '" hiện đang tạm ngưng mở bán trực tuyến.';
                return $emptyResult('room_not_bookable', $msgMb, [
                    'nights'              => $nights,
                    'total_rooms'         => $totalRooms,
                    'distinct_room_types' => count($normalized),
                    'is_multi_room_type'  => (count($normalized) > 1),
                    'room_items'          => $normalized,
                ]);
            }
        }
    }

    // [BC176] Bulk-fetch structured bed configurations from loai_phong_giuong + loai_giuong_chuan (1 query, 0 N+1)
    $structuredBedsByRoom = boFetchStructuredBedsForRoomTypes($db, $roomIds);

    // [BC177] Bulk-fetch forensic photo classification (Phan_Loai_Phap_Y) for room photos (1 query, 0 N+1)
    $roomPhotoPaths = [];
    foreach ($fetchedRows as $rPhotoRow) {
        if (!empty($rPhotoRow['Anh_Phong'])) {
            $roomPhotoPaths[] = (string)$rPhotoRow['Anh_Phong'];
        }
    }
    $photoForensicByPath = boFetchPhotoForensicMetaBatch($db, $roomPhotoPaths);

    // [BC176] Unified aggregate capacity validation (adults, children, AND Tong_Suc_Chua_Toi_Da total capacity)
    $occupancyEntries = [];
    foreach ($normalized as $rid => $qty) {
        $occupancyEntries[$rid] = [
            'room_row' => $fetchedRows[$rid],
            'qty'      => $qty,
        ];
    }
    $occCheck = boValidateAggregateOccupancy($occupancyEntries, $guests, $children, false);
    if (empty($occCheck['ok']) || ($occCheck['capacity_fit_state'] ?? '') !== BO_CAP_VERIFIED_FIT || empty($occCheck['allow_instant_booking'])) {
        return $emptyResult(
            (string)($occCheck['reason'] ?? 'exceed_capacity'),
            (string)($occCheck['message'] ?? 'Số khách vượt quá sức chứa tối đa của các phòng đã chọn.'),
            [
                'capacity_fit_state'                => (string)($occCheck['capacity_fit_state'] ?? BO_CAP_NOT_FIT),
                'allow_instant_booking'             => false,
                'requires_adult_limit_confirmation' => !empty($occCheck['requires_adult_limit_confirmation']),
                'capacity_badge_vi'                 => (string)($occCheck['badge_vi'] ?? 'Không đủ sức chứa'),
                'capacity_badge_tone'               => (string)($occCheck['badge_tone'] ?? 'rose'),
                'nights'                            => $nights,
                'total_rooms'                       => $totalRooms,
                'distinct_room_types'               => count($normalized),
                'is_multi_room_type'                => (count($normalized) > 1),
                'total_max_adults'                  => (int)($occCheck['total_max_adults'] ?? 0),
                'total_max_children'                => (int)($occCheck['total_max_children'] ?? 0),
                'total_max_capacity'                => (int)($occCheck['total_max_capacity'] ?? 0),
                'has_unverified_child_policy'       => !empty($occCheck['has_unverified_child_policy']),
                'room_items'                        => $normalized,
            ]
        );
    }

    $totalMaxAdults        = (int)$occCheck['total_max_adults'];
    $totalMaxChildren      = (int)$occCheck['total_max_children'];
    $totalMaxCapacity      = (int)$occCheck['total_max_capacity'];
    $hasUnverifiedChildPol = !empty($occCheck['has_unverified_child_policy']);
    $perLineCaps           = (array)$occCheck['per_line_caps'];
    $preLines              = [];

    foreach ($normalized as $rid => $qty) {
        $lp      = $fetchedRows[$rid];
        $caps    = (array)$perLineCaps[$rid];
        $bedInfo = $structuredBedsByRoom[$rid] ?? null;
        $rawBedTxt = trim((string)($lp['Loai_Giuong'] ?? ''));
        $bedSummaryVi = (is_array($bedInfo) && ($bedInfo['summary_vi'] ?? '') !== '')
            ? (string)$bedInfo['summary_vi']
            : $rawBedTxt;
        $bedGroups  = is_array($bedInfo) ? (array)$bedInfo['groups'] : [];
        $isFlexBed  = (is_array($bedInfo) && !empty($bedInfo['is_flexible']))
            || ((int)($lp['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0) === 1 && count($bedGroups) >= 2);
        $allowExtra = ((int)($lp['Cho_Phep_Giuong_Phu'] ?? 0) === 1);
        $phiExtra   = (isset($lp['Phi_Giuong_Phu']) && $lp['Phi_Giuong_Phu'] !== '' && is_numeric($lp['Phi_Giuong_Phu']) && (float)$lp['Phi_Giuong_Phu'] > 0.0)
            ? round((float)$lp['Phi_Giuong_Phu'], 2)
            : null;

        $photoMeta = boResolvePhotoForensicMeta($lp['Anh_Phong'] ?? null, $photoForensicByPath);

        $preLines[] = [
            'ma_loai_phong'             => $rid,
            'ten_loai_phong'            => (string)$lp['Ten_Loai_Phong'],
            'hang_phong_chuan'          => isset($lp['Hang_Phong_Chuan']) && trim((string)$lp['Hang_Phong_Chuan']) !== '' ? trim((string)$lp['Hang_Phong_Chuan']) : null,
            'so_luong_phong'            => $qty,
            'max_adults_per_room'       => (int)$caps['max_adults_per_room'],
            'max_children_per_room'     => (int)$caps['max_children_per_room'],
            'max_total_per_room'        => (int)$caps['max_total_per_room'],
            'child_policy_unverified'   => !empty($caps['child_policy_unverified']),
            'chinh_sach_tuoi_tre_em'    => trim((string)($lp['Chinh_Sach_Tuoi_Tre_Em'] ?? '')),
            'trang_thai_mo_ban'         => trim((string)($lp['Trang_Thai_Mo_Ban'] ?? 'mo_ban')),
            'dien_tich_m2'              => isset($lp['Dien_Tich_M2']) ? (float)$lp['Dien_Tich_M2'] : null,
            'loai_giuong'               => $bedSummaryVi,
            'bed_summary_vi'            => $bedSummaryVi,
            'bed_zones_vi'              => is_array($bedInfo) ? (string)($bedInfo['zones_vi'] ?? '') : '',
            'bed_groups'                => $bedGroups,
            'bed_total_count'           => is_array($bedInfo) ? (int)($bedInfo['total_beds_primary'] ?? 0) : 0,
            'cau_hinh_giuong_linh_hoat' => $isFlexBed,
            'cho_phep_giuong_phu'       => $allowExtra,
            'phi_giuong_phu'            => $phiExtra,
            'extra_bed_selected_qty'    => 0,
            'extra_bed_subtotal'        => 0.0,
            'anh_phong'                 => $lp['Anh_Phong'] ?? null,
            'anh_phan_loai_phap_y'      => $photoMeta['phan_loai_phap_y'],
            'anh_disclosure_label'      => $photoMeta['disclosure_label'],
            'anh_is_generic_room'       => $photoMeta['is_generic_room_photo'],
            'room_row'                  => $lp,
        ];
    }

    // Allocate guests deterministically at the physical room-slot level (Theorem-1 supervised conservation)
    $allocatedLines = boAllocateGuestsAcrossRooms($preLines, $guests, $children);
    $conservationCheck = boVerifyAllocatedLinesConservation($allocatedLines, $guests, $children);
    if (empty($conservationCheck['ok'])) {
        return $emptyResult(
            (string)($conservationCheck['reason'] ?? 'guest_conservation_failed'),
            (string)($conservationCheck['message'] ?? 'Không thể phân bổ hợp lệ toàn bộ người lớn và trẻ em vào các phòng đã chọn.'),
            [
                'capacity_ok'                 => false,
                'capacity_fit_state'          => BO_CAP_NOT_FIT,
                'allow_instant_booking'       => false,
                'nights'                      => $nights,
                'total_rooms'                 => $totalRooms,
                'distinct_room_types'         => count($normalized),
                'is_multi_room_type'          => (count($normalized) > 1),
                'total_max_adults'            => $totalMaxAdults,
                'total_max_children'          => $totalMaxChildren,
                'total_max_capacity'          => $totalMaxCapacity,
                'has_unverified_child_policy' => $hasUnverifiedChildPol,
                'room_items'                  => $normalized,
            ]
        );
    }

    // [BC176] Validate optional extra beds (opt-in only; server-authoritative fee from LOAI_PHONG.Phi_Giuong_Phu)
    $extraBedEval = !empty($extraBedSelection)
        ? boValidateAndPriceExtraBeds($allocatedLines, $extraBedSelection, $nights, $extraBedQty)
        : [
            'ok'               => true,
            'reason'           => 'ok',
            'message'          => 'Hợp lệ.',
            'total_extra_beds' => 0,
            'subtotal'         => 0.0,
            'items'            => [],
            'by_room_id'       => [],
            'note_summary'     => '',
        ];
    if (empty($extraBedEval['ok'])) {
        return $emptyResult(
            (string)($extraBedEval['reason'] ?? 'extra_bed_not_allowed'),
            (string)($extraBedEval['message'] ?? 'Tùy chọn giường phụ không hợp lệ.'),
            [
                'capacity_ok'                 => true,
                'extra_bed_ok'                => false,
                'nights'                      => $nights,
                'total_rooms'                 => $totalRooms,
                'distinct_room_types'         => count($normalized),
                'is_multi_room_type'          => (count($normalized) > 1),
                'total_max_adults'            => $totalMaxAdults,
                'total_max_children'          => $totalMaxChildren,
                'total_max_capacity'          => $totalMaxCapacity,
                'has_unverified_child_policy' => $hasUnverifiedChildPol,
                'lines'                       => $allocatedLines,
                'room_items'                  => $normalized,
            ]
        );
    }
    $extraBedByRid    = (array)($extraBedEval['by_room_id'] ?? []);
    $extraBedSubtotal = round((float)($extraBedEval['subtotal'] ?? 0.0), 2);
    $extraBedCount    = (int)($extraBedEval['total_extra_beds'] ?? 0);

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

        if (isset($extraBedByRid[$rid])) {
            $line['extra_bed_selected_qty'] = (int)$extraBedByRid[$rid]['so_luong'];
            $line['extra_bed_subtotal']     = (float)$extraBedByRid[$rid]['thanh_tien'];
        }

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

    $taxInfo          = boGetHotelTaxFeeRate($db, $hotelId);
    $taxFeeAmt        = $pricingOk ? boComputeConfigurableTaxAmount($roomSubtotal, $extraBedSubtotal, 0.0, $taxInfo) : 0.0;
    $roomPlusTax      = round($roomSubtotal + $taxFeeAmt, 2);
    $roomPlusExtraBed = round($roomSubtotal + $extraBedSubtotal, 2);
    $grandRoomPlusTax = round($roomPlusExtraBed + $taxFeeAmt, 2);

    return [
        'ok'                                => ($pricingOk && $availabilityOk),
        'capacity_ok'                       => true,
        'capacity_fit_state'                => BO_CAP_VERIFIED_FIT,
        'allow_instant_booking'             => true,
        'requires_adult_limit_confirmation' => false,
        'capacity_badge_vi'                 => (string)($occCheck['badge_vi'] ?? 'Đáp ứng xác thực sức chứa'),
        'capacity_badge_tone'               => (string)($occCheck['badge_tone'] ?? 'emerald'),
        'pricing_ok'                        => $pricingOk,
        'availability_ok'                   => $availabilityOk,
        'extra_bed_ok'                      => true,
        'reason'                      => ($pricingOk && $availabilityOk) ? 'ok' : $firstReason,
        'message'                     => ($pricingOk && $availabilityOk) ? 'Hợp lệ.' : $firstMessage,
        'warnings'                    => $warnings,
        'blocking_avail_info'         => $blockingAvail,
        'hotel_id'                    => $hotelId,
        'checkin'                     => $checkin,
        'checkout'                    => $checkout,
        'nights'                      => $nights,
        'guests'                      => $guests,
        'children'                    => $children,
        'total_rooms'                 => $totalRooms,
        'distinct_room_types'         => count($normalized),
        'is_multi_room_type'          => (count($normalized) > 1),
        'total_max_adults'            => $totalMaxAdults,
        'total_max_children'          => $totalMaxChildren,
        'total_max_capacity'          => $totalMaxCapacity,
        'has_unverified_child_policy' => $hasUnverifiedChildPol,
        'room_subtotal'               => $roomSubtotal,
        'extra_bed_subtotal'          => $extraBedSubtotal,
        'extra_bed_count'             => $extraBedCount,
        'extra_bed_items'             => (array)($extraBedEval['items'] ?? []),
        'extra_bed_note'              => (string)($extraBedEval['note_summary'] ?? ''),
        'room_plus_extra_bed'         => $roomPlusExtraBed,
        'vat_pct'                     => $taxInfo['vat_pct'],
        'service_fee_pct'             => $taxInfo['service_fee_pct'],
        'tax_fee_pct'                 => $taxInfo['total_pct'],
        'tax_fee_label'               => $taxInfo['label'],
        'tax_base_policy'             => $taxInfo['tax_base_policy'],
        'tax_source'                  => $taxInfo['source'],
        'tax_fee_amount'              => $taxFeeAmt,
        'room_plus_tax'               => $roomPlusTax,
        'grand_room_plus_tax'         => $grandRoomPlusTax,
        'lines'                       => $allocatedLines,
        'room_items'                  => $normalized,
        'summary_text'                => boFormatBookingRoomsSummary($allocatedLines),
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
        'adults'   => max(1, $guests),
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
