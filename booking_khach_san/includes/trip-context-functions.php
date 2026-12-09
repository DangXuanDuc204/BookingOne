<?php
/**
 * booking_khach_san/includes/trip-context-functions.php
 * [BC179 Wave 2 — Session-Only Non-PII Unified TripContext]
 *
 * Quản lý ngữ cảnh chuyến đi thống nhất xuyên suốt 7 điểm chạm:
 *   Trang chủ -> Tìm kiếm -> Danh sách khách sạn -> Chi tiết khách sạn -> Dịch vụ đi kèm -> Đặt phòng -> Hỗ trợ vận hành
 *
 * Nguyên tắc bảo mật & quyền riêng tư bất biến (Owner Mandates):
 *   1. CHỈ lưu lựa chọn chuyến đi trong phiên hoạt động `$_SESSION['bo_trip_context']` với TTL = 7200 giây (2 giờ).
 *   2. TUYỆT ĐỐI KHÔNG lưu PII (họ tên, email, SĐT, CCCD, địa chỉ, user_id, IP, token thanh toán).
 *   3. TUYỆT ĐỐI KHÔNG theo dõi hành vi ngầm (0 clickstream) và KHÔNG kích hoạt cá nhân hóa lịch sử dài hạn
 *      (`KHACHSAN_DA_XEM` / `YEUTHICH_KHACHSAN` / `DATPHONG` history ranking giữ nguyên trạng thái TẮT).
 *   4. Khách hàng luôn có nút 1 chạm "Đặt lại gợi ý" (`?reset_trip_context=1`) để xóa sạch ngữ cảnh phiên bất kỳ lúc nào.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!defined('BO_TRIP_CONTEXT_SESSION_KEY')) {
    define('BO_TRIP_CONTEXT_SESSION_KEY', 'bo_trip_context');
}
if (!defined('BO_TRIP_CONTEXT_TTL_SECONDS')) {
    define('BO_TRIP_CONTEXT_TTL_SECONDS', 7200);
}

if (!function_exists('boGetTripPurposeCatalog')) {
    /**
     * Danh mục chuẩn mục đích chuyến đi hiển thị bằng tiếng Việt tự nhiên (0 thuật ngữ kỹ thuật).
     *
     * @return array<string, array{label: string, short_label: string, icon: string, hint_vi: string}>
     */
    function boGetTripPurposeCatalog(): array
    {
        return [
            'cong_tac' => [
                'label'       => 'Công tác',
                'short_label' => 'Công tác',
                'icon'        => 'fa-solid fa-briefcase',
                'hint_vi'     => 'Ưu tiên Wi-Fi ổn định, bàn làm việc, vị trí thuận tiện di chuyển',
            ],
            'gia_dinh' => [
                'label'       => 'Gia đình có trẻ nhỏ',
                'short_label' => 'Gia đình',
                'icon'        => 'fa-solid fa-children',
                'hint_vi'     => 'Ưu tiên phòng rộng hoặc ghép phòng có người lớn đi kèm, tiện ích gia đình',
            ],
            'nghi_duong' => [
                'label'       => 'Nghỉ dưỡng',
                'short_label' => 'Nghỉ dưỡng',
                'icon'        => 'fa-solid fa-umbrella-beach',
                'hint_vi'     => 'Ưu tiên không gian thư giãn, cảnh quan thoáng đãng, hồ bơi / spa',
            ],
            'cap_doi' => [
                'label'       => 'Cặp đôi',
                'short_label' => 'Cặp đôi',
                'icon'        => 'fa-solid fa-heart',
                'hint_vi'     => 'Ưu tiên phòng giường đôi riêng tư, không gian yên tĩnh, lãng mạn',
            ],
            'nhom_ban' => [
                'label'       => 'Nhóm đông',
                'short_label' => 'Nhóm đông',
                'icon'        => 'fa-solid fa-people-group',
                'hint_vi'     => 'Ưu tiên tổ hợp nhiều phòng tối ưu chi phí và sức chứa cho cả đoàn',
            ],
            'tiet_kiem' => [
                'label'       => 'Tiết kiệm chi phí',
                'short_label' => 'Tiết kiệm',
                'icon'        => 'fa-solid fa-piggy-bank',
                'hint_vi'     => 'Ưu tiên phương án phòng có mức giá hợp lý nhất trong ngân sách',
            ],
            'luu_tru_dai_ngay' => [
                'label'       => 'Lưu trú dài ngày',
                'short_label' => 'Dài ngày',
                'icon'        => 'fa-solid fa-calendar-check',
                'hint_vi'     => 'Ưu tiên tiện nghi sinh hoạt dài ngày, giặt ủi và chi phí ổn định',
            ],
        ];
    }
}

if (!function_exists('boGetBudgetScopeCatalog')) {
    /**
     * Danh mục chuẩn 3 phạm vi ngân sách (đồng bộ toán học giữa PHP và Python :5000).
     *
     * @return array<string, array{label: string, unit_vi: string}>
     */
    function boGetBudgetScopeCatalog(): array
    {
        return [
            'per_room_night' => [
                'label'   => 'Tối đa mỗi phòng / mỗi đêm',
                'unit_vi' => '/phòng/đêm',
            ],
            'per_night_total' => [
                'label'   => 'Tổng mỗi đêm (tất cả phòng)',
                'unit_vi' => '/đêm (tổng các phòng)',
            ],
            'total_stay' => [
                'label'   => 'Cả kỳ nghỉ',
                'unit_vi' => ' cho cả kỳ nghỉ',
            ],
        ];
    }
}

if (!function_exists('boNormalizeTripType')) {
    /**
     * Chuẩn hóa mã mục đích chuyến đi về tập hợp lệ hoặc ''.
     */
    function boNormalizeTripType(?string $raw): string
    {
        $val = strtolower(trim((string)$raw));
        if ($val === '') {
            return '';
        }
        $aliases = [
            'cong_tac'             => 'cong_tac',
            'p2_cong_tac'          => 'cong_tac',
            'p3_weekday_short'     => 'cong_tac',
            'business'             => 'cong_tac',
            'business_solo'        => 'cong_tac',
            'mot_minh'             => 'cong_tac',
            'solo'                 => 'cong_tac',
            'nghi_duong'           => 'nghi_duong',
            'p5_leisure_couple'    => 'nghi_duong',
            'p6_uu_tien_tien_nghi' => 'nghi_duong',
            'leisure'              => 'nghi_duong',
            'resort'               => 'nghi_duong',
            'gia_dinh'             => 'gia_dinh',
            'p1_gia_dinh'          => 'gia_dinh',
            'p1_family_kids'       => 'gia_dinh',
            'family'               => 'gia_dinh',
            'family_kids'          => 'gia_dinh',
            'cap_doi'              => 'cap_doi',
            'p3_cap_doi'           => 'cap_doi',
            'couple'               => 'cap_doi',
            'couple_leisure'       => 'cap_doi',
            'honeymoon'            => 'cap_doi',
            'nhom_ban'             => 'nhom_ban',
            'p4_di_theo_nhom'      => 'nhom_ban',
            'p4_group_multiroom'   => 'nhom_ban',
            'doan_nhom'            => 'nhom_ban',
            'nhom_dong'            => 'nhom_ban',
            'group'                => 'nhom_ban',
            'group_friends'        => 'nhom_ban',
            'tiet_kiem'            => 'tiet_kiem',
            'p5_uu_tien_tiet_kiem' => 'tiet_kiem',
            'budget'               => 'tiet_kiem',
            'luu_tru_dai_ngay'     => 'luu_tru_dai_ngay',
            'p7_luu_tru_dai_ngay'  => 'luu_tru_dai_ngay',
            'p2_long_stay'         => 'luu_tru_dai_ngay',
            'dai_ngay'             => 'luu_tru_dai_ngay',
            'long_stay'            => 'luu_tru_dai_ngay',
        ];
        return $aliases[$val] ?? '';
    }
}

if (!function_exists('boNormalizeBudgetScope')) {
    /**
     * Chuẩn hóa phạm vi ngân sách: per_room_night | per_night_total | total_stay.
     */
    function boNormalizeBudgetScope(?string $raw, ?string $default = null): string
    {
        $fallback = $default;
        if ($fallback === null || !in_array($fallback, ['per_room_night', 'per_night_total', 'total_stay'], true)) {
            if (function_exists('boGetSystemTaxConfig')) {
                $cfg = boGetSystemTaxConfig();
                $fallback = (string)($cfg['budget_default_scope'] ?? 'per_night_total');
            } else {
                $fallback = 'per_night_total';
            }
        }
        $val = strtolower(trim((string)$raw));
        if (in_array($val, ['per_room_night', 'per_night_total', 'total_stay'], true)) {
            return $val;
        }
        if (in_array($val, ['room_night', 'moi_phong_dem'], true)) {
            return 'per_room_night';
        }
        if (in_array($val, ['night_total', 'tong_moi_dem', 'per_night'], true)) {
            return 'per_night_total';
        }
        if (in_array($val, ['stay', 'ca_ky_nghi', 'full_stay'], true)) {
            return 'total_stay';
        }
        return $fallback;
    }
}

if (!function_exists('boSanitizeFreeTextIntent')) {
    /**
     * Làm sạch ghi chú nhu cầu mềm tự nhiên của khách hàng và loại bỏ mọi mẫu giống PII (email/SĐT).
     */
    function boSanitizeFreeTextIntent(?string $raw): string
    {
        $txt = trim(strip_tags((string)$raw));
        if ($txt === '') {
            return '';
        }
        // Xóa chuỗi có dạng email hoặc số điện thoại >= 8 chữ số để đảm bảo 100% 0-PII trong session
        $txt = (string)preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $txt);
        $txt = (string)preg_replace('/(?:\+?\d[\d\s.\-()]{6,}\d)/u', '', $txt);
        $txt = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $txt);
        $txt = trim((string)preg_replace('/\s{2,}/u', ' ', $txt));
        return mb_substr($txt, 0, 240, 'UTF-8');
    }
}

if (!function_exists('boInferSituationalTripPersona')) {
    /**
     * Tự động suy luận tình huống lưu trú từ cấu trúc khách/phòng/số đêm khi khách không chọn trip_type thủ công.
     * Tuyệt đối trung thực, không bao giờ tự động tích chọn dịch vụ trả phí.
     *
     * @return array{trip_type: string, service_persona: string, label_vi: string, inferred: bool}
     */
    function boInferSituationalTripPersona(
        int $adults,
        int $children,
        int $nights,
        int $rooms = 1,
        ?string $checkin = null,
        string $explicitTripType = ''
    ): array {
        $normExplicit = boNormalizeTripType($explicitTripType);
        $catalog = boGetTripPurposeCatalog();
        $personaIdMap = [
            'gia_dinh'         => 'P1_FAMILY_KIDS',
            'luu_tru_dai_ngay' => 'P2_LONG_STAY',
            'cong_tac'         => 'P3_WEEKDAY_SHORT',
            'tiet_kiem'        => 'P3_WEEKDAY_SHORT',
            'nhom_ban'         => 'P4_GROUP_MULTIROOM',
            'cap_doi'          => 'P5_LEISURE_COUPLE',
            'nghi_duong'       => 'P5_LEISURE_COUPLE',
        ];
        if ($normExplicit !== '' && isset($catalog[$normExplicit])) {
            return [
                'persona_id'      => $personaIdMap[$normExplicit] ?? 'P5_LEISURE_COUPLE',
                'trip_type'       => $normExplicit,
                'service_persona' => $normExplicit === 'nhom_ban' ? 'doan_nhom' : $normExplicit,
                'label_vi'        => $catalog[$normExplicit]['label'],
                'inferred'        => false,
            ];
        }

        if ($children > 0) {
            return [
                'persona_id'      => 'P1_FAMILY_KIDS',
                'trip_type'       => 'gia_dinh',
                'service_persona' => 'gia_dinh',
                'label_vi'        => 'Gia đình có trẻ nhỏ',
                'inferred'        => true,
            ];
        }
        if ($nights >= 3) {
            return [
                'persona_id'      => 'P2_LONG_STAY',
                'trip_type'       => 'luu_tru_dai_ngay',
                'service_persona' => 'luu_tru_dai_ngay',
                'label_vi'        => 'Kỳ nghỉ từ ' . $nights . ' đêm',
                'inferred'        => true,
            ];
        }
        if ($rooms >= 2 || $adults >= 3) {
            return [
                'persona_id'      => 'P4_GROUP_MULTIROOM',
                'trip_type'       => 'nhom_ban',
                'service_persona' => 'doan_nhom',
                'label_vi'        => 'Đoàn / Nhóm nhiều khách',
                'inferred'        => true,
            ];
        }

        $isShortStay = ($nights >= 1 && $nights <= 2 && $adults <= 2 && $children === 0);
        if ($isShortStay && $adults === 1 && $rooms <= 1) {
            return [
                'persona_id'      => 'P3_WEEKDAY_SHORT',
                'trip_type'       => 'cong_tac',
                'service_persona' => 'cong_tac',
                'label_vi'        => 'Khách đi công tác / cá nhân',
                'inferred'        => true,
            ];
        }
        if ($isShortStay && $checkin !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkin)) {
            $ts = strtotime($checkin);
            if ($ts !== false) {
                $dow = (int)date('N', $ts); // 1=Mon .. 7=Sun
                if ($dow >= 1 && $dow <= 4) {
                    return [
                        'persona_id'      => 'P3_WEEKDAY_SHORT',
                        'trip_type'       => 'cong_tac',
                        'service_persona' => 'cong_tac',
                        'label_vi'        => 'Lưu trú ngắn ngày trong tuần',
                        'inferred'        => true,
                    ];
                }
            }
        }

        return [
            'persona_id'      => 'P5_LEISURE_COUPLE',
            'trip_type'       => 'nghi_duong',
            'service_persona' => 'nghi_duong',
            'label_vi'        => 'Kỳ nghỉ tiêu chuẩn',
            'inferred'        => true,
        ];
    }
}

if (!function_exists('boDefaultTripContext')) {
    /**
     * Cấu trúc mặc định sạch (0 PII) cho TripContext.
     *
     * @return array<string, mixed>
     */
    function boDefaultTripContext(): array
    {
        $defaultScope = 'per_night_total';
        $defaultIncTax = false;
        if (function_exists('boGetSystemTaxConfig')) {
            $sysTax = boGetSystemTaxConfig();
            $defaultScope  = (string)($sysTax['budget_default_scope'] ?? 'per_night_total');
            $defaultIncTax = !empty($sysTax['budget_strict_includes_tax_default']);
        }

        return [
            'checkin'              => '',
            'checkout'             => '',
            'adults'               => 2,
            'children'             => 0,
            'rooms'                => null,
            'room_mode'            => 'auto',
            'bed_types'            => [],
            'budget_min'           => null,
            'budget_max'           => null,
            'budget_scope'         => $defaultScope,
            'budget_includes_tax'  => $defaultIncTax,
            'trip_type'            => '',
            'required_amenities'   => [],
            'soft_preferences'     => [],
            'free_text_intent'     => '',
            'location_query'       => '',
            'landmark_id'          => 0,
            'selected_hotel_id'    => 0,
            'selected_room_ids'    => [],
            'selected_service_ids' => [],
            'updated_at'           => 0,
            'expires_at'           => 0,
            'ttl_seconds'          => BO_TRIP_CONTEXT_TTL_SECONDS,
            'has_active_context'   => false,
        ];
    }
}

if (!function_exists('boComputeTripContextActiveFlag')) {
    /**
     * Kiểm tra xem phiên hiện tại có lựa chọn ngữ cảnh đáng hiển thị trên thanh tóm tắt hay không.
     *
     * @param array<string, mixed> $ctx
     */
    function boComputeTripContextActiveFlag(array $ctx): bool
    {
        if (($ctx['trip_type'] ?? '') !== '') {
            return true;
        }
        if (($ctx['free_text_intent'] ?? '') !== '') {
            return true;
        }
        if (!empty($ctx['soft_preferences'])) {
            return true;
        }
        if (($ctx['budget_max'] ?? null) !== null && (float)$ctx['budget_max'] > 0) {
            return true;
        }
        if (($ctx['budget_min'] ?? null) !== null && (float)$ctx['budget_min'] > 0) {
            return true;
        }
        if (!empty($ctx['bed_types'])) {
            return true;
        }
        if ((int)($ctx['adults'] ?? 2) !== 2 || (int)($ctx['children'] ?? 0) > 0) {
            return true;
        }
        if (($ctx['room_mode'] ?? 'auto') === 'manual' && (int)($ctx['rooms'] ?? 1) > 1) {
            return true;
        }
        if (($ctx['checkin'] ?? '') !== '' && ($ctx['checkout'] ?? '') !== '') {
            return true;
        }
        if (($ctx['location_query'] ?? '') !== '' || (int)($ctx['landmark_id'] ?? 0) > 0) {
            return true;
        }
        return false;
    }
}

if (!function_exists('boSanitizeTabCtxKey')) {
    /**
     * [BC180 WP5] Chuẩn hóa mã định danh tab tùy chọn (`tab_ctx`) để nhiều tab trình duyệt không ghi đè ngữ cảnh của nhau.
     */
    function boSanitizeTabCtxKey(?string $raw): string
    {
        $val = trim((string)$raw);
        if ($val === '') {
            return '';
        }
        $clean = (string)preg_replace('/[^a-zA-Z0-9_-]/', '', $val);
        return substr($clean, 0, 32);
    }
}

if (!function_exists('boResetTripContext')) {
    /**
     * Xóa sạch TripContext khỏi phiên hiện tại (1-click reset / logout / ?new_trip=1).
     *
     * @param string|null $tabCtx Nếu truyền, chỉ xóa slot tab đó; nếu null/rỗng, xóa toàn bộ ngữ cảnh phiên.
     * @return array<string, mixed>
     */
    function boResetTripContext(?string $tabCtx = null): array
    {
        $tabKey = boSanitizeTabCtxKey($tabCtx);
        if (isset($_SESSION) && is_array($_SESSION)) {
            if ($tabKey !== '') {
                unset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey]);
            } else {
                unset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY]);
                unset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs']);
            }
        }
        return boDefaultTripContext();
    }
}

if (!function_exists('boGetTripContext')) {
    /**
     * Đọc TripContext từ `$_SESSION['bo_trip_context']` (hoặc slot riêng theo `tab_ctx`), tự động hết hạn sau 7200 giây (2 giờ)
     * và lọc bỏ nghiêm ngặt mọi khóa lạ không nằm trong schema 0-PII.
     *
     * @param int|null    $nowOverride Hỗ trợ kiểm thử đơn vị TTL trong CLI.
     * @param string|null $tabCtx      Mã tab tùy chọn để cô lập ngữ cảnh đa tab.
     * @return array<string, mixed>
     */
    function boGetTripContext(?int $nowOverride = null, ?string $tabCtx = null): array
    {
        $now = $nowOverride ?? time();
        $defaults = boDefaultTripContext();
        $tabKey = boSanitizeTabCtxKey($tabCtx ?? (is_scalar($_GET['tab_ctx'] ?? null) ? (string)$_GET['tab_ctx'] : ''));

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return $defaults;
        }

        $stored = null;
        if ($tabKey !== '' && !empty($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey]) && is_array($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey])) {
            $stored = $_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey];
        } elseif (!empty($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY]) && is_array($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY])) {
            $stored = $_SESSION[BO_TRIP_CONTEXT_SESSION_KEY];
        }

        if (!is_array($stored)) {
            return $defaults;
        }

        $updatedAt = (int)($stored['updated_at'] ?? 0);
        if ($updatedAt <= 0 || ($now - $updatedAt) > BO_TRIP_CONTEXT_TTL_SECONDS) {
            if ($tabKey !== '') {
                unset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey]);
            } else {
                unset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY]);
            }
            return $defaults;
        }

        // Chỉ giữ đúng các trường trong whitelist schema (chống lưu nhầm bất kỳ trường PII nào)
        $clean = $defaults;
        $todayIso = date('Y-m-d', $now);

        $ci = trim((string)($stored['checkin'] ?? ''));
        $co = trim((string)($stored['checkout'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ci) && $ci >= $todayIso) {
            $clean['checkin'] = $ci;
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $co) && $co > $ci) {
                $clean['checkout'] = $co;
            }
        }

        $clean['adults']    = max(1, min(50, (int)($stored['adults'] ?? 2)));
        $clean['children']  = max(0, min(20, (int)($stored['children'] ?? 0)));
        $rmMode = strtolower(trim((string)($stored['room_mode'] ?? 'auto')));
        $clean['room_mode'] = ($rmMode === 'manual') ? 'manual' : 'auto';
        $clean['rooms']     = ($clean['room_mode'] === 'manual' && isset($stored['rooms']) && (int)$stored['rooms'] >= 1)
            ? max(1, min(20, (int)$stored['rooms']))
            : null;

        $beds = is_array($stored['bed_types'] ?? null) ? $stored['bed_types'] : [];
        $clean['bed_types'] = array_values(array_unique(array_filter(array_map(
            static fn($v): string => strtolower(trim((string)$v)),
            $beds
        ))));

        $bMin = $stored['budget_min'] ?? null;
        $bMax = $stored['budget_max'] ?? null;
        $clean['budget_min'] = ($bMin !== null && is_numeric($bMin) && (float)$bMin > 0) ? round((float)$bMin, 0) : null;
        $clean['budget_max'] = ($bMax !== null && is_numeric($bMax) && (float)$bMax > 0) ? round((float)$bMax, 0) : null;
        $clean['budget_scope'] = boNormalizeBudgetScope((string)($stored['budget_scope'] ?? ''), $defaults['budget_scope']);
        $clean['budget_includes_tax'] = !empty($stored['budget_includes_tax']);
        $clean['trip_type'] = boNormalizeTripType((string)($stored['trip_type'] ?? ''));

        $reqAm = is_array($stored['required_amenities'] ?? null) ? $stored['required_amenities'] : [];
        $cleanReqAm = [];
        foreach ($reqAm as $am) {
            if (is_numeric($am) && (int)$am > 0) {
                $cleanReqAm[] = (int)$am;
            } elseif (is_string($am) && trim($am) !== '') {
                $cleanReqAm[] = mb_substr(trim($am), 0, 60, 'UTF-8');
            }
        }
        $clean['required_amenities'] = array_values(array_unique($cleanReqAm, SORT_REGULAR));

        $softPref = is_array($stored['soft_preferences'] ?? null) ? $stored['soft_preferences'] : [];
        $cleanSoft = [];
        foreach ($softPref as $sp) {
            $spStr = trim(strip_tags((string)$sp));
            if ($spStr !== '') {
                $cleanSoft[] = mb_substr($spStr, 0, 60, 'UTF-8');
            }
        }
        $clean['soft_preferences'] = array_slice(array_values(array_unique($cleanSoft)), 0, 12);

        $clean['free_text_intent'] = boSanitizeFreeTextIntent((string)($stored['free_text_intent'] ?? ''));
        $clean['location_query']   = mb_substr(trim(strip_tags((string)($stored['location_query'] ?? ''))), 0, 120, 'UTF-8');
        $clean['landmark_id']      = max(0, (int)($stored['landmark_id'] ?? 0));
        $clean['selected_hotel_id'] = max(0, (int)($stored['selected_hotel_id'] ?? 0));

        $selRooms = is_array($stored['selected_room_ids'] ?? null) ? $stored['selected_room_ids'] : [];
        $clean['selected_room_ids'] = array_values(array_unique(array_filter(array_map('intval', $selRooms), static fn(int $id): bool => $id > 0)));

        $selSvcs = is_array($stored['selected_service_ids'] ?? null) ? $stored['selected_service_ids'] : [];
        $clean['selected_service_ids'] = array_values(array_unique(array_filter(array_map('intval', $selSvcs), static fn(int $id): bool => $id > 0)));

        $clean['updated_at']         = $updatedAt;
        $clean['expires_at']         = $updatedAt + BO_TRIP_CONTEXT_TTL_SECONDS;
        $clean['ttl_seconds']        = BO_TRIP_CONTEXT_TTL_SECONDS;
        $clean['has_active_context'] = boComputeTripContextActiveFlag($clean);

        return $clean;
    }
}

if (!function_exists('boUpdateTripContextFromRequest')) {
    /**
     * Cập nhật TripContext từ các tham số người dùng chủ động chọn trong request hiện tại (`$_GET` / `$_POST`).
     * - Nếu có `reset_trip_context=1`: xóa sạch ngay lập tức.
     * - Tuyệt đối bỏ qua mọi trường PII (`name`, `email`, `phone`, `cccd`, ...).
     * - Tuyệt đối không lưu dịch vụ trả phí chưa được khách chủ động xác nhận (`ai_svc_confirmed === '1'`).
     *
     * @param array<string, mixed>|null $src
     * @param int|null                  $nowOverride
     * @return array<string, mixed>
     */
    function boUpdateTripContextFromRequest(?array $src = null, ?int $nowOverride = null): array
    {
        $input  = $src ?? $_GET;
        $now    = $nowOverride ?? time();
        $tabKey = boSanitizeTabCtxKey(is_scalar($input['tab_ctx'] ?? null) ? (string)$input['tab_ctx'] : '');

        $isExplicitReset = (!empty($input['reset_trip_context']) && (string)$input['reset_trip_context'] === '1')
            || (!empty($input['new_trip']) && (string)$input['new_trip'] === '1');

        // [BC181 #2] Nếu có new_trip=1 hoặc reset_trip_context=1:
        // BƯỚC 1: Luôn xóa sạch ngữ cảnh phiên cũ trước.
        // BƯỚC 2: Nếu request mang kèm tham số tìm kiếm mới (q, location, keyword, city, trip_type, adults, checkin, max_price, ...),
        //         KHÔNG return sớm — tiếp tục nạp ngay toàn bộ tham số mới vào $_SESSION['bo_trip_context'] để TripContext Bar hiển thị ngay lần tải đầu tiên!
        $freshParamKeys = [
            'q', 'keyword', 'location', 'location_query', 'city', 'tinh_thanh_id', 'city_id', 'landmark_id',
            'checkin', 'checkout', 'adults', 'guests', 'nguoi_lon', 'children', 'tre_em',
            'rooms', 'so_phong', 'room_mode', 'trip_type', 'min_price', 'max_price', 'budget',
            'budget_scope', 'budget_includes_tax', 'include_tax_in_budget',
            'soft_preferences', 'free_text_intent', 'soft_note', 'trip_description',
            'bed_types', 'required_amenities', 'amenities', 'loai_hinh', 'property_type',
        ];
        $hasPayloadWithReset = false;
        if ($isExplicitReset) {
            foreach ($freshParamKeys as $fk) {
                if (array_key_exists($fk, $input)) {
                    $fv = $input[$fk];
                    if ((is_scalar($fv) && trim((string)$fv) !== '') || (is_array($fv) && !empty($fv))) {
                        $hasPayloadWithReset = true;
                        break;
                    }
                }
            }
            $resetCtx = boResetTripContext($tabKey !== '' ? $tabKey : null);
            if (!$hasPayloadWithReset) {
                return $resetCtx;
            }
        }

        // [BC180 WP5 + BC181 #2] Tiêu chí mới từ URL/request LUÔN ghi đè sạch ngữ cảnh phiên cũ (chống ghi đè ngược từ phiên cũ hoặc tab khác).
        // Nếu người dùng mở một truy vấn tìm kiếm mới rõ ràng (có q/keyword/location/location_query/city/tinh_thanh_id/city_id hoặc đổi ngày),
        // khởi tạo từ nền sạch cho các trường tìm kiếm thay vì kế thừa ngầm tiêu chí cũ không còn nằm trên URL.
        $hasFreshSearchIntent = $isExplicitReset || (
            (array_key_exists('q', $input) && is_scalar($input['q']) && trim((string)$input['q']) !== '')
            || (array_key_exists('keyword', $input) && is_scalar($input['keyword']) && trim((string)$input['keyword']) !== '')
            || (array_key_exists('location', $input) && is_scalar($input['location']) && trim((string)$input['location']) !== '')
            || (array_key_exists('location_query', $input) && is_scalar($input['location_query']) && trim((string)$input['location_query']) !== '')
            || (array_key_exists('city', $input) && is_scalar($input['city']) && trim((string)$input['city']) !== '')
            || (array_key_exists('tinh_thanh_id', $input) && (int)$input['tinh_thanh_id'] > 0)
            || (array_key_exists('city_id', $input) && (int)$input['city_id'] > 0)
            || (array_key_exists('checkin', $input) && is_scalar($input['checkin']) && trim((string)$input['checkin']) !== '')
            || (array_key_exists('checkout', $input) && is_scalar($input['checkout']) && trim((string)$input['checkout']) !== '')
        );
        $isDetailOrCheckoutOnly = !$isExplicitReset
            && (isset($input['id']) || isset($input['hotel_id']) || isset($input['room_id']) || isset($input['items']))
            && !array_key_exists('q', $input)
            && !array_key_exists('keyword', $input)
            && !array_key_exists('location', $input)
            && !array_key_exists('location_query', $input)
            && !array_key_exists('city', $input)
            && !array_key_exists('tinh_thanh_id', $input)
            && !array_key_exists('city_id', $input);

        $prevCtx = $isExplicitReset ? boDefaultTripContext() : boGetTripContext($now, $tabKey !== '' ? $tabKey : null);
        $ctx     = ($hasFreshSearchIntent && !$isDetailOrCheckoutOnly) ? boDefaultTripContext() : $prevCtx;
        $changed = ($hasFreshSearchIntent && !$isDetailOrCheckoutOnly);
        $todayIso = date('Y-m-d', $now);

        // Nếu đang ở trang tìm kiếm mới và không truyền lại budget_includes_tax trên form checkbox, đặt rõ về false
        if ($hasFreshSearchIntent && !$isDetailOrCheckoutOnly && !array_key_exists('budget_includes_tax', $input) && !array_key_exists('include_tax_in_budget', $input)) {
            $ctx['budget_includes_tax'] = false;
        }

        // 1. Ngày nhận & trả phòng
        if (isset($input['checkin']) && is_scalar($input['checkin'])) {
            $ci = trim((string)$input['checkin']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ci) && $ci >= $todayIso) {
                $ctx['checkin'] = $ci;
                $changed = true;
            }
        }
        if (isset($input['checkout']) && is_scalar($input['checkout'])) {
            $co = trim((string)$input['checkout']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $co) && ($ctx['checkin'] === '' || $co > $ctx['checkin'])) {
                $ctx['checkout'] = $co;
                $changed = true;
            }
        }
        if ($ctx['checkin'] !== '' && $ctx['checkout'] !== '' && $ctx['checkout'] <= $ctx['checkin']) {
            $ctx['checkout'] = date('Y-m-d', strtotime($ctx['checkin'] . ' +1 day'));
        }

        // 2. Cơ cấu khách & chế độ phòng
        foreach (['adults', 'guests', 'nguoi_lon'] as $aKey) {
            if (isset($input[$aKey]) && is_scalar($input[$aKey]) && trim((string)$input[$aKey]) !== '' && is_numeric($input[$aKey])) {
                $ctx['adults'] = max(1, min(50, (int)$input[$aKey]));
                $changed = true;
                break;
            }
        }
        foreach (['children', 'tre_em'] as $cKey) {
            if (isset($input[$cKey]) && is_scalar($input[$cKey]) && trim((string)$input[$cKey]) !== '' && is_numeric($input[$cKey])) {
                $ctx['children'] = max(0, min(20, (int)$input[$cKey]));
                $changed = true;
                break;
            }
        }

        $hasExplicitRoomMode = isset($input['room_mode']) || isset($input['rooms_mode']);
        $rawRmMode = strtolower(trim((string)($input['room_mode'] ?? ($input['rooms_mode'] ?? ''))));
        $rawRooms  = $input['rooms'] ?? ($input['so_phong'] ?? null);

        if ($rawRmMode === 'auto' || (is_scalar($rawRooms) && strtolower(trim((string)$rawRooms)) === 'auto')) {
            $ctx['room_mode'] = 'auto';
            $ctx['rooms']     = null;
            $changed = true;
        } elseif ($rawRooms !== null && is_scalar($rawRooms) && trim((string)$rawRooms) !== '' && is_numeric($rawRooms)) {
            $rInt = max(1, min(20, (int)$rawRooms));
            if ($rawRmMode === 'manual' || !$hasExplicitRoomMode) {
                // Chỉ khóa sang manual nếu người dùng truyền room_mode=manual hoặc rooms > 1
                if ($rawRmMode === 'manual' || $rInt > 1) {
                    $ctx['room_mode'] = 'manual';
                    $ctx['rooms']     = $rInt;
                } else {
                    $ctx['room_mode'] = 'auto';
                    $ctx['rooms']     = null;
                }
                $changed = true;
            }
        }

        // 3. Cấu hình giường
        if (array_key_exists('bed_types', $input) || array_key_exists('bed_type', $input) || array_key_exists('bed_preference', $input)) {
            $rawBeds = $input['bed_types'] ?? ($input['bed_type'] ?? ($input['bed_preference'] ?? []));
            if (function_exists('boNormalizeBedTypes')) {
                $ctx['bed_types'] = boNormalizeBedTypes($rawBeds);
            } else {
                $arrBeds = is_array($rawBeds) ? $rawBeds : explode(',', (string)$rawBeds);
                $ctx['bed_types'] = array_values(array_unique(array_filter(array_map(
                    static fn($v): string => strtolower(trim((string)$v)),
                    $arrBeds
                ))));
            }
            $changed = true;
        }

        // 4. Ngân sách đa phạm vi & cờ bao gồm thuế/phí
        foreach (['budget_min', 'min_price'] as $minKey) {
            if (array_key_exists($minKey, $input) && is_scalar($input[$minKey])) {
                $v = trim((string)$input[$minKey]);
                $ctx['budget_min'] = ($v !== '' && is_numeric($v) && (float)$v > 0) ? round((float)$v, 0) : null;
                $changed = true;
                break;
            }
        }
        foreach (['budget_max', 'max_price', 'budget'] as $maxKey) {
            if (array_key_exists($maxKey, $input) && is_scalar($input[$maxKey])) {
                $v = trim((string)$input[$maxKey]);
                $ctx['budget_max'] = ($v !== '' && is_numeric($v) && (float)$v > 0) ? round((float)$v, 0) : null;
                $changed = true;
                break;
            }
        }
        if (array_key_exists('budget_scope', $input) && is_scalar($input['budget_scope'])) {
            $ctx['budget_scope'] = boNormalizeBudgetScope((string)$input['budget_scope'], $ctx['budget_scope']);
            $changed = true;
        }
        foreach (['budget_includes_tax', 'include_tax_in_budget'] as $taxFlagKey) {
            if (array_key_exists($taxFlagKey, $input)) {
                $rawTf = strtolower(trim((string)$input[$taxFlagKey]));
                $ctx['budget_includes_tax'] = in_array($rawTf, ['1', 'true', 'yes', 'on'], true);
                $changed = true;
                break;
            }
        }

        // 5. Mục đích chuyến đi (trip_type)
        if (array_key_exists('trip_type', $input) && is_scalar($input['trip_type'])) {
            $ctx['trip_type'] = boNormalizeTripType((string)$input['trip_type']);
            $changed = true;
        }

        // 6. Tiện nghi bắt buộc vs ưu tiên mềm & ghi chú tự nhiên
        if (array_key_exists('required_amenities', $input) || array_key_exists('amenities', $input)) {
            $rawReqAm = $input['required_amenities'] ?? ($input['amenities'] ?? []);
            $arrReqAm = is_array($rawReqAm) ? $rawReqAm : explode(',', (string)$rawReqAm);
            $normAm = [];
            foreach ($arrReqAm as $am) {
                if (is_numeric($am) && (int)$am > 0) {
                    $normAm[] = (int)$am;
                } elseif (is_string($am) && trim($am) !== '') {
                    $normAm[] = mb_substr(trim($am), 0, 60, 'UTF-8');
                }
            }
            $ctx['required_amenities'] = array_values(array_unique($normAm, SORT_REGULAR));
            $changed = true;
        }

        if (array_key_exists('soft_preferences', $input) || array_key_exists('preferred_amenities', $input)) {
            $rawSoft = $input['soft_preferences'] ?? ($input['preferred_amenities'] ?? []);
            $arrSoft = is_array($rawSoft) ? $rawSoft : explode(',', (string)$rawSoft);
            $normSoft = [];
            foreach ($arrSoft as $sp) {
                $spClean = trim(strip_tags((string)$sp));
                if ($spClean !== '') {
                    $normSoft[] = mb_substr($spClean, 0, 60, 'UTF-8');
                }
            }
            $ctx['soft_preferences'] = array_slice(array_values(array_unique($normSoft)), 0, 12);
            $changed = true;
        }

        foreach (['free_text_intent', 'soft_note', 'trip_description'] as $ftKey) {
            if (array_key_exists($ftKey, $input) && is_scalar($input[$ftKey])) {
                $ctx['free_text_intent'] = boSanitizeFreeTextIntent((string)$input[$ftKey]);
                $changed = true;
                break;
            }
        }

        // 7. Điểm đến & địa danh (BC181 #2: Thứ tự ưu tiên chuẩn q= > keyword= > location= / location_query= > city=)
        if (!empty($input['clear_dest'])) {
            $ctx['location_query'] = '';
            $ctx['landmark_id']    = 0;
            $changed = true;
        } else {
            $locMatchedNonEmpty = false;
            $locExplicitlyEmpty = false;
            foreach (['q', 'keyword', 'location', 'location_query', 'city'] as $locKey) {
                if (array_key_exists($locKey, $input) && is_scalar($input[$locKey])) {
                    $locVal = mb_substr(trim(strip_tags((string)$input[$locKey])), 0, 120, 'UTF-8');
                    if (in_array(mb_strtolower($locVal, 'UTF-8'), ['all', 'toan quoc', 'toàn quốc'], true)) {
                        $locVal = '';
                    }
                    if ($locVal !== '') {
                        $ctx['location_query'] = $locVal;
                        $changed = true;
                        $locMatchedNonEmpty = true;
                        break;
                    }
                    $locExplicitlyEmpty = true;
                }
            }
            if (!$locMatchedNonEmpty && $locExplicitlyEmpty) {
                $ctx['location_query'] = '';
                $changed = true;
            }
            if (array_key_exists('landmark_id', $input) && is_scalar($input['landmark_id'])) {
                $ctx['landmark_id'] = max(0, (int)$input['landmark_id']);
                $changed = true;
            }
        }

        // 8. Lựa chọn khách sạn / phòng / dịch vụ đã xác nhận trong phiên hiện hành (KHÔNG ghi lịch sử DB!)
        foreach (['selected_hotel_id', 'hotel_id'] as $hidKey) {
            if (isset($input[$hidKey]) && is_numeric($input[$hidKey]) && (int)$input[$hidKey] > 0) {
                $ctx['selected_hotel_id'] = (int)$input[$hidKey];
                $changed = true;
                break;
            }
        }

        $roomIdsSelected = [];
        if (isset($input['items']) && is_array($input['items'])) {
            foreach ($input['items'] as $rId => $rQty) {
                if ((int)$rId > 0 && (int)$rQty > 0) {
                    $roomIdsSelected[] = (int)$rId;
                }
            }
        } elseif (isset($input['room_type_ids'])) {
            $rawRids = is_array($input['room_type_ids']) ? $input['room_type_ids'] : explode(',', (string)$input['room_type_ids']);
            foreach ($rawRids as $rId) {
                if ((int)$rId > 0) {
                    $roomIdsSelected[] = (int)$rId;
                }
            }
        } elseif (isset($input['room_id']) && is_numeric($input['room_id']) && (int)$input['room_id'] > 0) {
            $roomIdsSelected[] = (int)$input['room_id'];
        }
        if (!empty($roomIdsSelected)) {
            $ctx['selected_room_ids'] = array_values(array_unique($roomIdsSelected));
            $changed = true;
        }

        // BẤT BIẾN AN TOÀN: CHỈ lưu selected_service_ids khi khách hàng đã chủ động xác nhận (ai_svc_confirmed === '1')
        // hoặc gửi POST selected_services[] tại bước đặt phòng — KHÔNG BAO GIỜ tự động đánh dấu dịch vụ gợi ý!
        if (!empty($input['ai_svc_confirmed']) && (string)$input['ai_svc_confirmed'] === '1' && isset($input['ai_svc'])) {
            $rawAiSvcs = is_array($input['ai_svc']) ? $input['ai_svc'] : explode(',', (string)$input['ai_svc']);
            $ctx['selected_service_ids'] = array_values(array_unique(array_filter(array_map('intval', $rawAiSvcs), static fn(int $s): bool => $s > 0)));
            $changed = true;
        } elseif (isset($input['selected_services']) && is_array($input['selected_services'])) {
            $ctx['selected_service_ids'] = array_values(array_unique(array_filter(array_map('intval', $input['selected_services']), static fn(int $s): bool => $s > 0)));
            $changed = true;
        }

        if ($changed) {
            $ctx['updated_at']         = $now;
            $ctx['expires_at']         = $now + BO_TRIP_CONTEXT_TTL_SECONDS;
            $ctx['ttl_seconds']        = BO_TRIP_CONTEXT_TTL_SECONDS;
            $ctx['has_active_context'] = boComputeTripContextActiveFlag($ctx);
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }
            if ($tabKey !== '') {
                if (!isset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs']) || !is_array($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'])) {
                    $_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'] = [];
                }
                // Giới hạn tối đa 8 tab đang hoạt động để tránh phình session
                if (count($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs']) >= 8 && !isset($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey])) {
                    array_shift($_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs']);
                }
                $_SESSION[BO_TRIP_CONTEXT_SESSION_KEY . '_tabs'][$tabKey] = $ctx;
            } else {
                $_SESSION[BO_TRIP_CONTEXT_SESSION_KEY] = $ctx;
            }
        }

        return $ctx;
    }
}

if (!function_exists('boBuildTripContextQueryParams')) {
    /**
     * Tạo mảng query params mang theo TripContext giữa các trang mà không làm mất lựa chọn của khách.
     *
     * @param array<string, mixed> $overrides
     * @param string[]             $onlyKeys
     * @return array<string, mixed>
     */
    function boBuildTripContextQueryParams(array $overrides = [], array $onlyKeys = []): array
    {
        $ctx = boGetTripContext();
        $params = [];

        if ($ctx['checkin'] !== '') {
            $params['checkin'] = $ctx['checkin'];
        }
        if ($ctx['checkout'] !== '') {
            $params['checkout'] = $ctx['checkout'];
        }
        if ((int)$ctx['adults'] > 0) {
            $params['adults'] = (int)$ctx['adults'];
        }
        if ((int)$ctx['children'] > 0) {
            $params['children'] = (int)$ctx['children'];
        }
        if ($ctx['room_mode'] === 'manual' && $ctx['rooms'] !== null && (int)$ctx['rooms'] >= 1) {
            $params['room_mode'] = 'manual';
            $params['rooms']     = (int)$ctx['rooms'];
        } elseif ($ctx['adults'] > 2 || $ctx['children'] > 0) {
            $params['room_mode'] = 'auto';
        }
        if ($ctx['trip_type'] !== '') {
            $params['trip_type'] = $ctx['trip_type'];
        }
        if ($ctx['budget_max'] !== null && (float)$ctx['budget_max'] > 0) {
            $params['max_price']    = (int)$ctx['budget_max'];
            $params['budget_scope'] = $ctx['budget_scope'];
            if (!empty($ctx['budget_includes_tax'])) {
                $params['budget_includes_tax'] = '1';
            }
        }
        if (!empty($ctx['soft_preferences'])) {
            $params['soft_preferences'] = implode(',', $ctx['soft_preferences']);
        }
        if ($ctx['free_text_intent'] !== '') {
            $params['free_text_intent'] = $ctx['free_text_intent'];
        }

        if (!empty($onlyKeys)) {
            $allowed = array_flip($onlyKeys);
            $params  = array_intersect_key($params, $allowed);
        }

        foreach ($overrides as $k => $v) {
            if ($v === null || $v === '') {
                unset($params[$k]);
            } else {
                $params[$k] = $v;
            }
        }

        return $params;
    }
}

if (!function_exists('boBuildTripContextResetUrl')) {
    /**
     * Sinh URL 1 chạm "Đặt lại gợi ý" an toàn cho trang hiện tại, giữ nguyên các khóa định danh trang
     * (như `id` trên chi-tiet-khach-san.php hoặc `hotel_id`/`room_id`/`items` trên dat-phong.php).
     *
     * @param string[] $preserveKeys
     */
    function boBuildTripContextResetUrl(?string $currentScriptUrl = null, array $preserveKeys = ['id', 'slug', 'hotel_id', 'room_id', 'items', 'loai_hinh', 'tinh_thanh_id']): string
    {
        $base = $currentScriptUrl;
        if ($base === null || trim($base) === '') {
            $uriPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
            $base = $uriPath !== '' ? $uriPath : 'tim-kiem.php';
        }
        $keep = [];
        foreach ($preserveKeys as $pk) {
            if (isset($_GET[$pk]) && $_GET[$pk] !== '' && $_GET[$pk] !== []) {
                $keep[$pk] = $_GET[$pk];
            }
        }
        $keep['reset_trip_context'] = '1';
        return $base . '?' . http_build_query($keep);
    }
}

if (!function_exists('boRenderTripContextSummaryBar')) {
    /**
     * Hiển thị thanh ngữ cảnh chuyến đi gọn gàng bằng tiếng Việt tự nhiên + nút 1 chạm "Đặt lại gợi ý".
     * Tuân thủ 100% CSP `script-src-attr 'none'` (0 inline onclick/onchange) và 0 thuật ngữ ML/kỹ thuật.
     *
     * @param array<string, mixed> $options
     */
    function boRenderTripContextSummaryBar(array $options = []): string
    {
        $ctx = isset($options['context']) && is_array($options['context'])
            ? $options['context']
            : boGetTripContext();

        $alwaysShow = !empty($options['always_show']);
        if (empty($ctx['has_active_context']) && !$alwaysShow) {
            return '';
        }

        $purposeCatalog = boGetTripPurposeCatalog();
        $scopeCatalog   = boGetBudgetScopeCatalog();
        $chips          = [];

        $locQuery = trim((string)($ctx['location_query'] ?? ''));
        if ($locQuery !== '') {
            $chips[] = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#F0F9FF;border:1px solid #BAE6FD;color:#0369A1;font-size:12px;font-weight:700">'
                . '<i class="fa-solid fa-location-dot" aria-hidden="true"></i> '
                . htmlspecialchars($locQuery, ENT_QUOTES, 'UTF-8')
                . '</span>';
        }

        $tripType = (string)($ctx['trip_type'] ?? '');
        if ($tripType !== '' && isset($purposeCatalog[$tripType])) {
            $pMeta   = $purposeCatalog[$tripType];
            $chips[] = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#EFF6FF;border:1px solid #BFDBFE;color:#1D4ED8;font-size:12px;font-weight:700">'
                . '<i class="' . htmlspecialchars($pMeta['icon'], ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"></i> '
                . htmlspecialchars($pMeta['label'], ENT_QUOTES, 'UTF-8')
                . '</span>';
        }

        $adults   = (int)($ctx['adults'] ?? 2);
        $children = (int)($ctx['children'] ?? 0);
        $roomMode = (string)($ctx['room_mode'] ?? 'auto');
        $rooms    = $ctx['rooms'] ?? null;
        $guestTxt = $adults . ' người lớn' . ($children > 0 ? (', ' . $children . ' trẻ em') : '');
        if ($roomMode === 'manual' && $rooms !== null && (int)$rooms >= 1) {
            $guestTxt .= ' · ' . (int)$rooms . ' phòng';
        } elseif ($adults > 2 || $children > 0) {
            $guestTxt .= ' · Tự ghép phòng tối ưu';
        }
        $chips[] = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#F8FAFC;border:1px solid #CBD5E1;color:#334155;font-size:12px;font-weight:600">'
            . '<i class="fa-solid fa-user-group" aria-hidden="true" style="color:#0284C7"></i> '
            . htmlspecialchars($guestTxt, ENT_QUOTES, 'UTF-8')
            . '</span>';

        if (($ctx['checkin'] ?? '') !== '' && ($ctx['checkout'] ?? '') !== '') {
            $ciFmt = date('d/m', strtotime((string)$ctx['checkin']));
            $coFmt = date('d/m', strtotime((string)$ctx['checkout']));
            $nDem  = max(1, (int)round((strtotime((string)$ctx['checkout']) - strtotime((string)$ctx['checkin'])) / 86400));
            $chips[] = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#F8FAFC;border:1px solid #CBD5E1;color:#334155;font-size:12px;font-weight:600">'
                . '<i class="fa-regular fa-calendar" aria-hidden="true" style="color:#0284C7"></i> '
                . htmlspecialchars($ciFmt . ' – ' . $coFmt . ' (' . $nDem . ' đêm)', ENT_QUOTES, 'UTF-8')
                . '</span>';
        }

        if (($ctx['budget_max'] ?? null) !== null && (float)$ctx['budget_max'] > 0) {
            $scopeKey  = boNormalizeBudgetScope((string)($ctx['budget_scope'] ?? 'per_night_total'));
            $scopeUnit = $scopeCatalog[$scopeKey]['unit_vi'] ?? '/đêm';
            $taxSuffix = !empty($ctx['budget_includes_tax']) ? ' (đã gồm thuế & phí bắt buộc)' : ' (chưa gồm thuế/phí)';
            $bdgStr    = 'Tối đa ' . number_format((float)$ctx['budget_max'], 0, ',', '.') . ' ₫' . $scopeUnit . $taxSuffix;
            $chips[]   = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#ECFDF5;border:1px solid #A7F3D0;color:#065F46;font-size:12px;font-weight:600">'
                . '<i class="fa-solid fa-wallet" aria-hidden="true"></i> '
                . htmlspecialchars($bdgStr, ENT_QUOTES, 'UTF-8')
                . '</span>';
        }

        if (!empty($ctx['soft_preferences']) && is_array($ctx['soft_preferences'])) {
            $softPreview = implode(', ', array_slice($ctx['soft_preferences'], 0, 3));
            $chips[] = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#F0F9FF;border:1px solid #BAE6FD;color:#0369A1;font-size:12px;font-weight:600">'
                . '<i class="fa-solid fa-sliders" aria-hidden="true"></i> Ưu tiên: '
                . htmlspecialchars($softPreview, ENT_QUOTES, 'UTF-8')
                . '</span>';
        }

        $freeText = trim((string)($ctx['free_text_intent'] ?? ''));
        if ($freeText !== '') {
            $shortNote = mb_strlen($freeText, 'UTF-8') > 48
                ? (mb_substr($freeText, 0, 45, 'UTF-8') . '...')
                : $freeText;
            $chips[] = '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;background:#FEFCE8;border:1px solid #FDE68A;color:#854D0E;font-size:12px;font-weight:600">'
                . '<i class="fa-regular fa-comment-dots" aria-hidden="true"></i> &ldquo;'
                . htmlspecialchars($shortNote, ENT_QUOTES, 'UTF-8')
                . '&rdquo;</span>';
        }

        $preserveKeys = isset($options['preserve_keys']) && is_array($options['preserve_keys'])
            ? $options['preserve_keys']
            : ['id', 'slug', 'hotel_id', 'room_id', 'items', 'loai_hinh', 'tinh_thanh_id'];
        $resetUrl = isset($options['reset_url']) && is_string($options['reset_url']) && $options['reset_url'] !== ''
            ? $options['reset_url']
            : boBuildTripContextResetUrl($options['base_url'] ?? null, $preserveKeys);

        $marginStyle = isset($options['margin']) ? (string)$options['margin'] : '0 0 14px';
        $editHref    = isset($options['edit_url']) && is_string($options['edit_url']) && $options['edit_url'] !== ''
            ? $options['edit_url']
            : '#filterSidebar';
        $compactCount = count($chips);

        return '<details class="bo-trip-context-bar" open role="region" aria-label="Ngữ cảnh gợi ý chuyến đi hiện tại" '
            . 'style="margin:' . htmlspecialchars($marginStyle, ENT_QUOTES, 'UTF-8') . ';padding:9px 13px;border-radius:12px;background:linear-gradient(135deg,#F8FAFC 0%,#F0F9FF 100%);border:1px solid #BAE6FD">'
            . '<summary style="list-style:none;cursor:pointer;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">'
            . '<span style="font-size:12.5px;font-weight:800;color:#0C4A6E;display:inline-flex;align-items:center;gap:6px">'
            . '<i class="fa-solid fa-compass" style="color:#0284C7" aria-hidden="true"></i> Đang gợi ý cho chuyến đi'
            . '<span style="font-size:11px;font-weight:700;padding:1px 7px;border-radius:999px;background:#E0F2FE;color:#0369A1">' . $compactCount . ' tiêu chí</span>'
            . '<span style="font-size:11px;font-weight:500;color:#64748B">(Nhấn để thu gọn/mở rộng)</span>'
            . '</span>'
            . '<span style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap">'
            . '<a href="' . htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') . '" class="bo-trip-context-edit-btn" '
            . 'style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:8px;border:1px solid #BAE6FD;background:#FFFFFF;color:#0369A1;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap">'
            . '<i class="fa-solid fa-sliders" aria-hidden="true"></i> Điều chỉnh'
            . '</a>'
            . '<a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '" class="bo-trip-context-reset-btn" '
            . 'style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:8px;border:1px solid #CBD5E1;background:#FFFFFF;color:#334155;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap">'
            . '<i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Đặt lại gợi ý'
            . '</a>'
            . '</span>'
            . '</summary>'
            . '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:7px;margin-top:8px;padding-top:8px;border-top:1px dashed #BAE6FD">'
            . implode('', $chips)
            . '<span style="font-size:11.3px;color:#64748B" title="Chỉ lưu tạm trong phiên duyệt web hiện tại (tối đa 2 giờ), không lưu thông tin cá nhân">(Lưu tạm trong phiên · không lưu dữ liệu cá nhân)</span>'
            . '</div>'
            . '</details>';
    }
}
