<?php
/**
 * [BC159] includes/admin-v2-helpers.php
 * Shared Role-Agnostic Admin v2 UI/UX, Localization, Date Formatting (dd/mm/yyyy),
 * 22-Domain Status Badges, 4-Tier Severity Alert Renderer, and Reusable State/Component Helpers
 * for Hotel Admin, Operator, and Admin Tổng on BookingOne.
 *
 * Strictly read-only / presentation-layer helpers (never mutates database state).
 * Zero raw English labels or raw DB status codes in rendered output.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

// ============================================================================
// 1. ESCAPING, MONEY, NUMBERS & dd/mm/yyyy DATE/TIME FORMATTING
// ============================================================================

if (!function_exists('admEscape')) {
    function admEscape(?string $str): string
    {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('admFormatMoney')) {
    function admFormatMoney(float|int|string|null $amount, string $suffix = ' ₫'): string
    {
        $val = is_numeric($amount) ? (float)$amount : 0.0;
        return number_format($val, 0, ',', '.') . $suffix;
    }
}

if (!function_exists('admFormatNumber')) {
    function admFormatNumber(float|int|null $num, int $decimals = 0): string
    {
        $val = $num !== null ? (float)$num : 0.0;
        return number_format($val, max(0, $decimals), ',', '.');
    }
}

if (!function_exists('admFormatPercent')) {
    function admFormatPercent(float|int|null $pct, int $decimals = 1): string
    {
        $val = $pct !== null ? (float)$pct : 0.0;
        $formatted = number_format($val, max(0, $decimals), ',', '.');
        if ($decimals > 0) {
            $formatted = rtrim(rtrim($formatted, '0'), ',');
        }
        return $formatted . '%';
    }
}

if (!function_exists('admFormatDate')) {
    function admFormatDate(?string $value, string $fallback = '—'): string
    {
        $raw = trim((string)$value);
        if ($raw === '' || $raw === '0000-00-00' || str_starts_with($raw, '0000-00-00')) {
            return $fallback;
        }
        $ts = strtotime($raw);
        if ($ts === false) {
            return $raw;
        }
        return date('d/m/Y', $ts);
    }
}

if (!function_exists('admFormatDateTime')) {
    function admFormatDateTime(?string $value, string $fallback = '—'): string
    {
        $raw = trim((string)$value);
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return $fallback;
        }
        $ts = strtotime($raw);
        if ($ts === false) {
            return $raw;
        }
        return date('d/m/Y H:i', $ts);
    }
}

if (!function_exists('admFormatDateShort')) {
    function admFormatDateShort(?string $value, string $fallback = '—'): string
    {
        $raw = trim((string)$value);
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return $fallback;
        }
        $ts = strtotime($raw);
        if ($ts === false) {
            return $raw;
        }
        return date('d/m', $ts);
    }
}

if (!function_exists('admFormatDateRange')) {
    function admFormatDateRange(?string $start, ?string $end, string $sep = ' → '): string
    {
        $s = admFormatDate($start, '—');
        $e = admFormatDate($end, '—');
        if ($s === '—' && $e === '—') {
            return '—';
        }
        return $s . $sep . $e;
    }
}

if (!function_exists('admFormatEmbeddedIsoDates')) {
    /**
     * [BC162] Formats any embedded ISO timestamps (YYYY-MM-DD HH:MM[:SS]) or dates (YYYY-MM-DD)
     * inside descriptive audit logs / reason notes into Vietnamese dd/mm/yyyy [HH:MM] display format.
     */
    function admFormatEmbeddedIsoDates(?string $text): string
    {
        $str = (string)$text;
        if ($str === '' || !str_contains($str, '-')) {
            return $str;
        }
        $str = (string)preg_replace_callback(
            '/\b(20\d{2})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])(?:\s+(\d{2}:\d{2})(?::\d{2})?)?\b/',
            static function (array $m): string {
                $dmy = $m[3] . '/' . $m[2] . '/' . $m[1];
                return isset($m[4]) && $m[4] !== '' ? ($dmy . ' ' . $m[4]) : $dmy;
            },
            $str
        );
        return $str;
    }
}

if (!function_exists('admFormatAuditNote')) {
    /**
     * [BC162] Presentation-layer sanitizer for audit log notes:
     * localizes standalone legacy action codes, replaces raw schema identifiers
     * (e.g. LOAI_PHONG.So_Luong_Phong), and formats embedded ISO dates to dd/mm/yyyy.
     */
    function admFormatAuditNote(?string $note, string $fallback = '—'): string
    {
        $raw = trim((string)$note);
        if ($raw === '') {
            return $fallback;
        }
        $exactMap = [
            'open_sell'   => 'Mở bán theo lịch',
            'stop_sell'   => 'Dừng bán theo lịch',
            'reopen_sell' => 'Mở lại bán phòng',
            'bulk_update' => 'Cập nhật hàng loạt',
        ];
        $lower = strtolower($raw);
        if (isset($exactMap[$lower])) {
            return $exactMap[$lower];
        }
        $clean = str_ireplace(
            ['LOAI_PHONG.So_Luong_Phong', 'GIA_PHONG', 'PHONG_TON'],
            ['số phòng vật lý của hạng phòng', 'lịch giá phòng', 'lịch tồn phòng'],
            $raw
        );
        return admFormatEmbeddedIsoDates($clean);
    }
}

// ============================================================================
// 2. ROLE METADATA & LOCALIZED LABELS
// ============================================================================

if (!function_exists('admGetRoleMeta')) {
    function admGetRoleMeta(string $role): array
    {
        $key = strtolower(trim($role));
        return match ($key) {
            'admin', 'super_admin' => [
                'key'         => $key,
                'label'       => 'Admin Tổng',
                'short_label' => 'Admin Tổng',
                'brand_sub'   => 'QUẢN TRỊ TOÀN HỆ THỐNG',
                'portal_name' => 'Hệ thống quản trị BookingOne',
                'badge_class' => 'ha-badge--purple',
                'body_class'  => 'adm-role-admin',
                'tag_class'   => 'adm-role-tag--admin',
                'avatar_icon' => 'fa-shield-halved',
            ],
            'operator' => [
                'key'         => 'operator',
                'label'       => 'Vận hành',
                'short_label' => 'Vận hành',
                'brand_sub'   => 'VẬN HÀNH NỀN TẢNG',
                'portal_name' => 'Trung tâm vận hành BookingOne',
                'badge_class' => 'ha-badge--cyan',
                'body_class'  => 'adm-role-operator',
                'tag_class'   => 'adm-role-tag--operator',
                'avatar_icon' => 'fa-headset',
            ],
            'hotel_admin' => [
                'key'         => 'hotel_admin',
                'label'       => 'Quản trị KS',
                'short_label' => 'Quản trị KS',
                'brand_sub'   => 'QUẢN TRỊ KHÁCH SẠN',
                'portal_name' => 'Hệ thống quản trị khách sạn',
                'badge_class' => 'ha-badge--blue',
                'body_class'  => 'adm-role-hotel',
                'tag_class'   => 'adm-role-tag--hotel',
                'avatar_icon' => 'fa-hotel',
            ],
            'customer' => [
                'key'         => 'customer',
                'label'       => 'Khách hàng',
                'short_label' => 'Khách hàng',
                'brand_sub'   => 'KHÁCH HÀNG',
                'portal_name' => 'BookingOne',
                'badge_class' => 'ha-badge--slate',
                'body_class'  => '',
                'tag_class'   => '',
                'avatar_icon' => 'fa-user',
            ],
            default => [
                'key'         => $key,
                'label'       => 'Thành viên',
                'short_label' => 'Thành viên',
                'brand_sub'   => 'BOOKINGONE',
                'portal_name' => 'Quản trị BookingOne',
                'badge_class' => 'ha-badge--slate',
                'body_class'  => '',
                'tag_class'   => '',
                'avatar_icon' => 'fa-user-gear',
            ],
        };
    }
}

if (!function_exists('admGetRoleLabel')) {
    function admGetRoleLabel(string $role): string
    {
        return admGetRoleMeta($role)['label'];
    }
}

if (!function_exists('admRenderRoleBadge')) {
    function admRenderRoleBadge(string $role): string
    {
        $m = admGetRoleMeta($role);
        return '<span class="ha-badge ' . admEscape($m['badge_class']) . '">' . admEscape($m['label']) . '</span>';
    }
}

// ============================================================================
// 3. GATEWAY, POLICY & 22-DOMAIN LOCALIZED STATUS BADGES (ZERO RAW ENUMS)
// ============================================================================

if (!function_exists('admGetPaymentGatewayLabel')) {
    function admGetPaymentGatewayLabel(string $gateway): string
    {
        $key = strtolower(trim($gateway));
        return match ($key) {
            'vnpay'                       => 'VNPay',
            'bank_transfer', 'chuyen_khoan' => 'Chuyển khoản',
            'momo'                        => 'MoMo',
            'cash', 'tien_mat'            => 'Tiền mặt',
            'zalopay'                     => 'ZaloPay',
            'card', 'the'                 => 'Thẻ thanh toán',
            'manual', 'thu_cong'          => 'Ghi nhận thủ công',
            default                       => 'Phương thức khác',
        };
    }
}

if (!function_exists('admGetPaymentPolicyLabel')) {
    function admGetPaymentPolicyLabel(?string $policy): string
    {
        $key = strtolower(trim((string)$policy));
        return match ($key) {
            'deposit_percent', 'dat_coc_phan_tram', 'deposit' => 'Đặt cọc theo tỷ lệ %',
            'full_prepay', 'tra_truoc_toan_bo', 'prepay_full' => 'Thanh toán trước 100%',
            'pay_at_hotel', 'tra_tai_khach_san'               => 'Thanh toán tại khách sạn',
            'flexible', 'linh_hoat'                           => 'Linh hoạt theo đơn đặt',
            'manual_confirm', 'xac_nhan_thu_cong'             => 'Xác nhận thủ công',
            ''                                                => 'Chưa thiết lập',
            default                                           => 'Theo thỏa thuận hợp tác',
        };
    }
}

if (!function_exists('admRenderBadge')) {
    /**
     * Generic styled pill badge.
     * @param string $tone green|blue|amber|red|purple|slate|cyan|orange
     */
    function admRenderBadge(string $label, string $tone = 'slate', string $icon = ''): string
    {
        $allowed = ['green', 'blue', 'amber', 'red', 'purple', 'slate', 'cyan', 'orange'];
        $t = in_array(strtolower(trim($tone)), $allowed, true) ? strtolower(trim($tone)) : 'slate';
        $icoHtml = $icon !== '' ? ('<i class="fa-solid ' . admEscape($icon) . '"></i> ') : '';
        return '<span class="ha-badge ha-badge--' . $t . '">' . $icoHtml . admEscape($label) . '</span>';
    }
}

if (!function_exists('admGetStatusMeta')) {
    /**
     * Unified localized status metadata across all 22 BookingOne backoffice domains.
     * Always returns ['label' => string, 'badge_class' => string, 'icon' => string].
     * Never exposes raw snake_case or English enum keys to the UI.
     */
    function admGetStatusMeta(string $domain, string $status): array
    {
        $d = strtolower(trim($domain));
        $s = strtolower(trim($status));

        $maps = [
            'booking' => [
                'cho_xac_nhan'  => ['label' => 'Chờ xác nhận',    'badge_class' => 'ha-badge--amber',  'icon' => 'fa-clock'],
                'da_xac_nhan'   => ['label' => 'Đã xác nhận',     'badge_class' => 'ha-badge--blue',   'icon' => 'fa-circle-check'],
                'da_nhan_phong' => ['label' => 'Đang lưu trú',    'badge_class' => 'ha-badge--purple', 'icon' => 'fa-bed'],
                'da_tra_phong'  => ['label' => 'Đã hoàn thành',   'badge_class' => 'ha-badge--green',  'icon' => 'fa-flag-checkered'],
                'da_huy'        => ['label' => 'Đã hủy',          'badge_class' => 'ha-badge--red',    'icon' => 'fa-ban'],
                'khong_den'     => ['label' => 'Khách không đến', 'badge_class' => 'ha-badge--red',    'icon' => 'fa-user-slash'],
                'no_show'       => ['label' => 'Khách không đến', 'badge_class' => 'ha-badge--red',    'icon' => 'fa-user-slash'],
            ],
            'payment' => [
                'chua_thanh_toan'    => ['label' => 'Chưa thanh toán',     'badge_class' => 'ha-badge--amber',  'icon' => 'fa-hourglass-half'],
                'cho_xac_nhan_coc'   => ['label' => 'Chờ xác nhận cọc',    'badge_class' => 'ha-badge--amber',  'icon' => 'fa-clock'],
                'dat_coc'            => ['label' => 'Đã đặt cọc',          'badge_class' => 'ha-badge--blue',   'icon' => 'fa-coins'],
                'da_coc'             => ['label' => 'Đã đặt cọc',          'badge_class' => 'ha-badge--blue',   'icon' => 'fa-coins'],
                'da_thanh_toan'      => ['label' => 'Đã thanh toán đủ',    'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'hoan_tien_mot_phan' => ['label' => 'Hoàn tiền một phần',  'badge_class' => 'ha-badge--purple', 'icon' => 'fa-rotate-left'],
                'thanh_cong'         => ['label' => 'Thành công',          'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'cho_thanh_toan'     => ['label' => 'Chờ thanh toán',      'badge_class' => 'ha-badge--amber',  'icon' => 'fa-clock'],
                'that_bai'           => ['label' => 'Thất bại',            'badge_class' => 'ha-badge--red',    'icon' => 'fa-circle-xmark'],
                'hoan_tien'          => ['label' => 'Đã hoàn tiền',        'badge_class' => 'ha-badge--purple', 'icon' => 'fa-rotate-left'],
                'da_huy'             => ['label' => 'Đã hủy',              'badge_class' => 'ha-badge--red',    'icon' => 'fa-ban'],
                'het_han'            => ['label' => 'Hết hạn',             'badge_class' => 'ha-badge--slate',  'icon' => 'fa-hourglass-end'],
                'da_thay_the'        => ['label' => 'Đã thay thế',         'badge_class' => 'ha-badge--slate',  'icon' => 'fa-arrows-rotate'],
                'superseded'         => ['label' => 'Đã thay thế',         'badge_class' => 'ha-badge--slate',  'icon' => 'fa-arrows-rotate'],
            ],
            'hotel' => [
                'active'    => ['label' => 'Đang mở bán', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'reference' => ['label' => 'Tham khảo',   'badge_class' => 'ha-badge--cyan',  'icon' => 'fa-eye'],
                'pending'   => ['label' => 'Chờ duyệt',   'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'inactive'  => ['label' => 'Tạm ngưng',   'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
            ],
            'room' => [
                'active'   => ['label' => 'Đang hoạt động', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'pending'  => ['label' => 'Chờ kiểm duyệt', 'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'inactive' => ['label' => 'Ngừng bán',      'badge_class' => 'ha-badge--red',   'icon' => 'fa-pause-circle'],
            ],
            'service' => [
                'active'   => ['label' => 'Đang hoạt động', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'inactive' => ['label' => 'Tạm tắt',        'badge_class' => 'ha-badge--slate', 'icon' => 'fa-pause-circle'],
            ],
            'user' => [
                'active'   => ['label' => 'Đang hoạt động', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'locked'   => ['label' => 'Đã khóa',        'badge_class' => 'ha-badge--red',   'icon' => 'fa-lock'],
                'inactive' => ['label' => 'Ngưng hoạt động','badge_class' => 'ha-badge--slate', 'icon' => 'fa-user-slash'],
                'pending'  => ['label' => 'Chờ kích hoạt',  'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
            ],
            'request' => [
                'cho_xu_ly'              => ['label' => 'Chờ xử lý',                'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'dang_lien_he'           => ['label' => 'Đang liên hệ khách',       'badge_class' => 'ha-badge--blue',  'icon' => 'fa-phone-volume'],
                'cho_khach_san_xac_nhan' => ['label' => 'Chờ KS xác nhận',          'badge_class' => 'ha-badge--cyan',  'icon' => 'fa-hotel'],
                'da_xac_nhan'            => ['label' => 'KS đã xác nhận',           'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'tu_choi'                => ['label' => 'Không thể đáp ứng',        'badge_class' => 'ha-badge--red',   'icon' => 'fa-circle-xmark'],
                'da_huy'                 => ['label' => 'Đã hủy',                   'badge_class' => 'ha-badge--slate', 'icon' => 'fa-ban'],
            ],
            'partner_app' => [
                'pending'       => ['label' => 'Mới tiếp nhận',      'badge_class' => 'ha-badge--cyan',   'icon' => 'fa-inbox'],
                'moi_tiep_nhan' => ['label' => 'Mới tiếp nhận',      'badge_class' => 'ha-badge--cyan',   'icon' => 'fa-inbox'],
                'dang_xac_minh' => ['label' => 'Đang xác minh',      'badge_class' => 'ha-badge--amber',  'icon' => 'fa-magnifying-glass'],
                'can_bo_sung'   => ['label' => 'Cần bổ sung hồ sơ',  'badge_class' => 'ha-badge--orange', 'icon' => 'fa-file-circle-exclamation'],
                'da_duyet'      => ['label' => 'Đã duyệt cấp quyền', 'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'approved'      => ['label' => 'Đã duyệt cấp quyền', 'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'tu_choi'       => ['label' => 'Từ chối',            'badge_class' => 'ha-badge--red',    'icon' => 'fa-circle-xmark'],
                'rejected'      => ['label' => 'Từ chối',            'badge_class' => 'ha-badge--red',    'icon' => 'fa-circle-xmark'],
            ],
            'partner_verify' => [
                'verified'       => ['label' => 'Đã xác minh',   'badge_class' => 'ha-badge--green', 'icon' => 'fa-shield-check'],
                'da_xac_minh'    => ['label' => 'Đã xác minh',   'badge_class' => 'ha-badge--green', 'icon' => 'fa-shield-check'],
                'pending'        => ['label' => 'Chờ xác minh',  'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'cho_xac_minh'   => ['label' => 'Chờ xác minh',  'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'unverified'     => ['label' => 'Chưa xác minh', 'badge_class' => 'ha-badge--slate', 'icon' => 'fa-circle-question'],
                'chua_xac_minh'  => ['label' => 'Chưa xác minh', 'badge_class' => 'ha-badge--slate', 'icon' => 'fa-circle-question'],
                'rejected'       => ['label' => 'Từ chối',       'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
                'tu_choi'        => ['label' => 'Từ chối',       'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
            ],
            'refund' => [
                'cho_xu_ly'          => ['label' => 'Chờ xử lý',                'badge_class' => 'ha-badge--amber',  'icon' => 'fa-clock'],
                'da_chap_thuan'      => ['label' => 'Đã chấp thuận (Chờ chi)',  'badge_class' => 'ha-badge--blue',   'icon' => 'fa-check-double'],
                'cho_doi_soat_vnpay' => ['label' => 'Chờ đối soát VNPay',       'badge_class' => 'ha-badge--orange', 'icon' => 'fa-arrows-rotate'],
                'da_hoan_tien'       => ['label' => 'Đã hoàn tiền',             'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'tu_choi'            => ['label' => 'Từ chối',                  'badge_class' => 'ha-badge--red',    'icon' => 'fa-circle-xmark'],
            ],
            'refund_channel' => [
                'vnpay_da_xac_nhan'   => ['label' => 'VNPay đã xác nhận',      'badge_class' => 'ha-badge--green', 'icon' => 'fa-shield-check'],
                'vnpay_chua_xac_nhan' => ['label' => 'VNPay chưa xác nhận',    'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'hoan_noi_bo'         => ['label' => 'Hoàn nội bộ (Thủ công)', 'badge_class' => 'ha-badge--cyan',  'icon' => 'fa-hand-holding-dollar'],
            ],
            'commission' => [
                'chua_cau_hinh'     => ['label' => 'Chưa cấu hình tỷ lệ',         'badge_class' => 'ha-badge--slate', 'icon' => 'fa-sliders'],
                'chua_du_dieu_kien' => ['label' => 'Chưa đủ điều kiện',           'badge_class' => 'ha-badge--amber', 'icon' => 'fa-hourglass-half'],
                'du_kien_dat_coc'   => ['label' => 'Dự kiến (Đã cọc)',            'badge_class' => 'ha-badge--blue',  'icon' => 'fa-coins'],
                'du_dieu_kien'      => ['label' => 'Đủ điều kiện ghi nhận',       'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'da_huy_hoac_hoan'  => ['label' => 'Đã hủy / Hoàn toàn bộ',       'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
                'cho_quyet_toan'    => ['label' => 'Chờ quyết toán',              'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'da_chi_tra'        => ['label' => 'Đã quyết toán',               'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'da_thanh_toan'     => ['label' => 'Đã quyết toán',               'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'da_huy'            => ['label' => 'Đã hủy',                      'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
                'active'            => ['label' => 'Đang hiệu lực',               'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'inactive'          => ['label' => 'Ngừng hiệu lực',              'badge_class' => 'ha-badge--slate', 'icon' => 'fa-pause-circle'],
            ],
            'settlement' => [
                'nhap'              => ['label' => 'Bản nháp',          'badge_class' => 'ha-badge--slate', 'icon' => 'fa-file-pen'],
                'cho_xac_nhan_chi'  => ['label' => 'Chờ xác nhận chi',  'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'cho_quyet_toan'    => ['label' => 'Chờ quyết toán',    'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'da_quyet_toan'     => ['label' => 'Đã quyết toán',     'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'da_chi_tra'        => ['label' => 'Đã quyết toán',     'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'da_thanh_toan'     => ['label' => 'Đã quyết toán',     'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'da_huy'            => ['label' => 'Đã hủy',            'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
            ],
            'contract' => [
                'ban_thao'              => ['label' => 'Bản thảo',             'badge_class' => 'ha-badge--slate', 'icon' => 'fa-file-pen'],
                'nhap'                  => ['label' => 'Bản thảo',             'badge_class' => 'ha-badge--slate', 'icon' => 'fa-file-pen'],
                'draft'                 => ['label' => 'Bản thảo',             'badge_class' => 'ha-badge--slate', 'icon' => 'fa-file-pen'],
                'cho_doi_tac_ky'        => ['label' => 'Chờ đối tác ký',       'badge_class' => 'ha-badge--amber', 'icon' => 'fa-file-signature'],
                'doi_tac_da_chap_thuan' => ['label' => 'Đối tác đã ký (Chờ XM)', 'badge_class' => 'ha-badge--blue', 'icon' => 'fa-file-circle-check'],
                'da_ky'                 => ['label' => 'Đối tác đã ký',        'badge_class' => 'ha-badge--blue',  'icon' => 'fa-file-circle-check'],
                'da_xac_minh'           => ['label' => 'Đã xác minh hiệu lực', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-shield-check'],
                'hieu_luc'              => ['label' => 'Đang hiệu lực',        'badge_class' => 'ha-badge--green', 'icon' => 'fa-shield-check'],
                'active'                => ['label' => 'Đang hiệu lực',        'badge_class' => 'ha-badge--green', 'icon' => 'fa-shield-check'],
                'tu_choi'               => ['label' => 'Từ chối',              'badge_class' => 'ha-badge--red',   'icon' => 'fa-circle-xmark'],
                'het_hieu_luc'          => ['label' => 'Hết hiệu lực',         'badge_class' => 'ha-badge--slate', 'icon' => 'fa-calendar-xmark'],
                'het_han'               => ['label' => 'Hết hiệu lực',         'badge_class' => 'ha-badge--slate', 'icon' => 'fa-calendar-xmark'],
                'expired'               => ['label' => 'Hết hiệu lực',         'badge_class' => 'ha-badge--slate', 'icon' => 'fa-calendar-xmark'],
                'da_huy'                => ['label' => 'Đã chấm dứt',          'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
                'cancelled'             => ['label' => 'Đã chấm dứt',          'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
            ],
            'hotel_mod_action' => [
                'approved'  => ['label' => 'Đã phê duyệt',     'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'rejected'  => ['label' => 'Đã từ chối',       'badge_class' => 'ha-badge--red',    'icon' => 'fa-circle-xmark'],
                'need_info' => ['label' => 'Yêu cầu bổ sung',  'badge_class' => 'ha-badge--orange', 'icon' => 'fa-file-circle-exclamation'],
            ],
            'image_review' => [
                'pending'  => ['label' => 'Chờ kiểm duyệt', 'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'approved' => ['label' => 'Đã duyệt',       'badge_class' => 'ha-badge--blue',  'icon' => 'fa-check'],
                'applied'  => ['label' => 'Đã áp dụng',     'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'rejected' => ['label' => 'Đã từ chối',     'badge_class' => 'ha-badge--red',   'icon' => 'fa-circle-xmark'],
                'replace'  => ['label' => 'Thay thế ảnh',   'badge_class' => 'ha-badge--cyan',  'icon' => 'fa-images'],
                'delete'   => ['label' => 'Gỡ ảnh cũ',      'badge_class' => 'ha-badge--red',   'icon' => 'fa-trash'],
            ],
            'review' => [
                'active'  => ['label' => 'Đang hiển thị', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-eye'],
                'hidden'  => ['label' => 'Đã ẩn',         'badge_class' => 'ha-badge--slate', 'icon' => 'fa-eye-slash'],
                'pending' => ['label' => 'Chờ duyệt',     'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
            ],
            'guide' => [
                'published' => ['label' => 'Đã xuất bản', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-globe'],
                'xuat_ban'  => ['label' => 'Đã xuất bản', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-globe'],
                'active'    => ['label' => 'Đã xuất bản', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-globe'],
                'draft'     => ['label' => 'Bản nháp',    'badge_class' => 'ha-badge--amber', 'icon' => 'fa-file-pen'],
                'nhap'      => ['label' => 'Bản nháp',    'badge_class' => 'ha-badge--amber', 'icon' => 'fa-file-pen'],
                'hidden'    => ['label' => 'Đang ẩn',     'badge_class' => 'ha-badge--slate', 'icon' => 'fa-eye-slash'],
                'an'        => ['label' => 'Đang ẩn',     'badge_class' => 'ha-badge--slate', 'icon' => 'fa-eye-slash'],
            ],
            'promo' => [
                'active'    => ['label' => 'Đang áp dụng', 'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'inactive'  => ['label' => 'Tạm ngưng',    'badge_class' => 'ha-badge--slate',  'icon' => 'fa-pause-circle'],
                'expired'   => ['label' => 'Hết hạn',      'badge_class' => 'ha-badge--red',    'icon' => 'fa-calendar-xmark'],
                'upcoming'  => ['label' => 'Sắp diễn ra',  'badge_class' => 'ha-badge--blue',   'icon' => 'fa-calendar-plus'],
                'exhausted' => ['label' => 'Đã hết lượt',  'badge_class' => 'ha-badge--orange', 'icon' => 'fa-ticket'],
            ],
            'data_env' => [
                'production'     => ['label' => 'Thương mại thực tế',    'badge_class' => 'ha-badge--green',  'icon' => 'fa-shield-check'],
                'prod'           => ['label' => 'Thương mại thực tế',    'badge_class' => 'ha-badge--green',  'icon' => 'fa-shield-check'],
                'staging'        => ['label' => 'Môi trường thử nghiệm', 'badge_class' => 'ha-badge--purple', 'icon' => 'fa-flask'],
                'demo'           => ['label' => 'Dữ liệu mẫu',           'badge_class' => 'ha-badge--slate',  'icon' => 'fa-cube'],
                'seed'           => ['label' => 'Dữ liệu mẫu',           'badge_class' => 'ha-badge--slate',  'icon' => 'fa-cube'],
                'historical'     => ['label' => 'Dữ liệu lịch sử',       'badge_class' => 'ha-badge--cyan',   'icon' => 'fa-clock-rotate-left'],
                'test'           => ['label' => 'Dữ liệu kiểm thử',      'badge_class' => 'ha-badge--amber',  'icon' => 'fa-vial'],
                'chua_phan_loai' => ['label' => 'Chưa phân loại',        'badge_class' => 'ha-badge--slate',  'icon' => 'fa-circle-question'],
            ],
            'data_verify' => [
                'da_xac_minh'   => ['label' => 'Đã xác minh',    'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'verified'      => ['label' => 'Đã xác minh',    'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
                'chua_xac_minh' => ['label' => 'Chưa xác minh',  'badge_class' => 'ha-badge--slate', 'icon' => 'fa-circle-minus'],
                'unverified'    => ['label' => 'Chưa xác minh',  'badge_class' => 'ha-badge--slate', 'icon' => 'fa-circle-minus'],
                'cho_xac_nhan'  => ['label' => 'Chờ xác nhận',   'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'pending'       => ['label' => 'Chờ xác nhận',   'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
                'khong_hop_le'  => ['label' => 'Không hợp lệ',   'badge_class' => 'ha-badge--red',   'icon' => 'fa-circle-xmark'],
                'rejected'      => ['label' => 'Không hợp lệ',   'badge_class' => 'ha-badge--red',   'icon' => 'fa-circle-xmark'],
            ],
            'support_op' => [
                'cancel'                    => ['label' => 'Hỗ trợ hủy đơn',                'badge_class' => 'ha-badge--red',    'icon' => 'fa-ban'],
                'huy_don'                   => ['label' => 'Hỗ trợ hủy đơn',                'badge_class' => 'ha-badge--red',    'icon' => 'fa-ban'],
                'support_cancel'            => ['label' => 'Hỗ trợ hủy đơn',                'badge_class' => 'ha-badge--red',    'icon' => 'fa-ban'],
                'change_date'               => ['label' => 'Hỗ trợ đổi ngày',               'badge_class' => 'ha-badge--blue',   'icon' => 'fa-calendar-day'],
                'doi_ngay'                  => ['label' => 'Hỗ trợ đổi ngày',               'badge_class' => 'ha-badge--blue',   'icon' => 'fa-calendar-day'],
                'support_change_date'       => ['label' => 'Hỗ trợ đổi ngày',               'badge_class' => 'ha-badge--blue',   'icon' => 'fa-calendar-day'],
                'no_show'                   => ['label' => 'Ghi nhận khách không đến',      'badge_class' => 'ha-badge--orange', 'icon' => 'fa-user-slash'],
                'mark_no_show'              => ['label' => 'Ghi nhận khách không đến',      'badge_class' => 'ha-badge--orange', 'icon' => 'fa-user-slash'],
                'late_payment'              => ['label' => 'Xử lý thanh toán trễ',          'badge_class' => 'ha-badge--purple', 'icon' => 'fa-clock'],
                'late_payment_accept'       => ['label' => 'Chấp nhận thanh toán trễ',      'badge_class' => 'ha-badge--green',  'icon' => 'fa-circle-check'],
                'late_payment_queue_refund' => ['label' => 'Chuyển hoàn tiền thanh toán trễ','badge_class' => 'ha-badge--purple', 'icon' => 'fa-rotate-left'],
                'hold_release'              => ['label' => 'Giải phóng giữ chỗ',            'badge_class' => 'ha-badge--slate',  'icon' => 'fa-unlock'],
            ],
        ];

        if (isset($maps[$d][$s])) {
            return $maps[$d][$s];
        }
        return ['label' => 'Chưa xác định', 'badge_class' => 'ha-badge--slate', 'icon' => 'fa-circle-info'];
    }
}

if (!function_exists('admRenderStatusBadge')) {
    function admRenderStatusBadge(string $domain, string $status, bool $withIcon = false): string
    {
        $m = admGetStatusMeta($domain, $status);
        $ico = ($withIcon && !empty($m['icon'])) ? ('<i class="fa-solid ' . admEscape($m['icon']) . '"></i> ') : '';
        return '<span class="ha-badge ' . admEscape($m['badge_class']) . '">' . $ico . admEscape($m['label']) . '</span>';
    }
}

// ============================================================================
// 4. STANDARDIZED 4-TIER SEVERITY ALERT ARCHITECTURE (BC158 + BC159 UNIFIED)
// ============================================================================

if (!function_exists('admGetAlertSeverityMeta')) {
    function admGetAlertSeverityMeta(string $severity): array
    {
        $sev = strtolower(trim($severity));
        return match ($sev) {
            'critical' => [
                'priority' => 1,
                'label'    => 'Khẩn cấp',
                'cls'      => 'ha-alert-item--critical',
                'icon'     => 'fa-circle-exclamation',
                'btn_cls'  => 'ha-btn--soft-danger',
            ],
            'action' => [
                'priority' => 2,
                'label'    => 'Cần xử lý',
                'cls'      => 'ha-alert-item--action',
                'icon'     => 'fa-bell',
                'btn_cls'  => 'ha-btn--primary',
            ],
            'missing_data' => [
                'priority' => 3,
                'label'    => 'Thiếu dữ liệu',
                'cls'      => 'ha-alert-item--missing_data',
                'icon'     => 'fa-database',
                'btn_cls'  => 'ha-btn--outline',
            ],
            'success' => [
                'priority' => 5,
                'label'    => 'Ổn định',
                'cls'      => 'ha-alert-item--success',
                'icon'     => 'fa-circle-check',
                'btn_cls'  => 'ha-btn--soft',
            ],
            default => [
                'priority' => 4,
                'label'    => 'Thông tin',
                'cls'      => 'ha-alert-item--info',
                'icon'     => 'fa-circle-info',
                'btn_cls'  => 'ha-btn--soft-blue',
            ],
        };
    }
}

if (!function_exists('admDeduplicateAndSortAlerts')) {
    function admDeduplicateAndSortAlerts(array $alerts): array
    {
        $byKey = [];
        $idx = 0;
        foreach ($alerts as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string)($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $sev  = strtolower(trim((string)($item['severity'] ?? 'info')));
            $meta = admGetAlertSeverityMeta($sev);
            $key  = trim((string)($item['key'] ?? ('auto_' . md5($sev . '|' . $title))));
            $item['key']       = $key;
            $item['severity']  = in_array($sev, ['critical', 'action', 'missing_data', 'info', 'success'], true) ? $sev : 'info';
            $item['_priority'] = $meta['priority'];
            $item['_order']    = $idx++;

            if (!isset($byKey[$key]) || $item['_priority'] < $byKey[$key]['_priority']) {
                $byKey[$key] = $item;
            }
        }
        $list = array_values($byKey);
        usort($list, static function (array $a, array $b): int {
            if ($a['_priority'] !== $b['_priority']) {
                return $a['_priority'] <=> $b['_priority'];
            }
            return $a['_order'] <=> $b['_order'];
        });
        foreach ($list as &$it) {
            unset($it['_priority'], $it['_order']);
        }
        unset($it);
        return $list;
    }
}

if (!function_exists('admGetAlertScopeMeta')) {
    /**
     * [BC163] Canonical Vietnamese metadata for 3 alert scopes:
     *   - operational         : Cảnh báo vận hành hiện tại
     *   - historical_archive  : Lưu trữ & đối soát lịch sử mẫu
     *   - governance_external : Quản trị thương mại & cấu hình đối tác
     */
    function admGetAlertScopeMeta(string $scope): array
    {
        $key = strtolower(trim($scope));
        return match ($key) {
            'historical_archive' => [
                'key'         => 'historical_archive',
                'label'       => 'Lịch sử mẫu',
                'section'     => 'archive_governance',
                'badge_class' => 'ha-badge--slate',
                'icon'        => 'fa-box-archive',
            ],
            'governance_external' => [
                'key'         => 'governance_external',
                'label'       => 'Quản trị thương mại',
                'section'     => 'archive_governance',
                'badge_class' => 'ha-badge--blue',
                'icon'        => 'fa-file-contract',
            ],
            default => [
                'key'         => 'operational',
                'label'       => 'Vận hành hiện tại',
                'section'     => 'operational',
                'badge_class' => 'ha-badge--orange',
                'icon'        => 'fa-bolt',
            ],
        };
    }
}

if (!function_exists('admRenderAlertBanner')) {
    /**
     * Renders a single 4-tier severity alert banner.
     * [BC163] Adds alert_scope tagging, linked record IDs/summary, role permission,
     * and expected remediation outcome while preserving 100% Admin v2 styling.
     * NEVER renders raw `category` or `alert_scope` machine codes.
     */
    function admRenderAlertBanner(array $alert): string
    {
        $sev       = strtolower(trim((string)($alert['severity'] ?? 'info')));
        $meta      = admGetAlertSeverityMeta($sev);
        $rawScope  = strtolower(trim((string)($alert['alert_scope'] ?? '')));
        $scopeMeta = $rawScope !== '' ? admGetAlertScopeMeta($rawScope) : null;
        $title     = trim((string)($alert['title'] ?? ''));
        $cause     = trim((string)($alert['cause'] ?? ''));
        $catLabel  = trim((string)($alert['category_label'] ?? ''));
        $recSum    = trim((string)($alert['record_summary'] ?? ''));
        $rolePerm  = trim((string)($alert['role_permission'] ?? ''));
        $outcome   = trim((string)($alert['expected_outcome'] ?? ''));
        $actLbl    = trim((string)($alert['action_label'] ?? ''));
        $actUrl    = trim((string)($alert['action_url'] ?? ''));
        $secLbl    = trim((string)($alert['secondary_label'] ?? ''));
        $secUrl    = trim((string)($alert['secondary_url'] ?? ''));
        $key       = trim((string)($alert['key'] ?? ''));

        if ($title === '') {
            return '';
        }

        $scopeAttr = $scopeMeta !== null ? (' data-alert-scope="' . admEscape($scopeMeta['key']) . '"') : '';
        $html  = '<div class="ha-alert-item ' . admEscape($meta['cls']) . '"' . ($key !== '' ? ' data-alert-key="' . admEscape($key) . '"' : '') . ' data-alert-severity="' . admEscape($sev) . '"' . $scopeAttr . '>';
        $html .= '<div class="ha-alert-item-ico"><i class="fa-solid ' . admEscape($meta['icon']) . '"></i></div>';
        $html .= '<div class="ha-alert-item-body">';
        $html .= '<div class="ha-alert-item-top">';
        $html .= '<span class="ha-alert-sev-tag">' . admEscape($meta['label']) . '</span>';
        if ($catLabel !== '') {
            $html .= '<span class="adm-alert-cat-chip">' . admEscape($catLabel) . '</span>';
        }
        if ($scopeMeta !== null) {
            $scopeLbl = trim((string)($alert['alert_scope_label'] ?? '')) ?: $scopeMeta['label'];
            $html .= '<span class="ha-badge ' . admEscape($scopeMeta['badge_class']) . '" style="font-size:10.5px;padding:2px 7px"><i class="fa-solid ' . admEscape($scopeMeta['icon']) . '"></i> ' . admEscape($scopeLbl) . '</span>';
        }
        $html .= '<strong class="ha-alert-item-title">' . admEscape($title) . '</strong>';
        $html .= '</div>';
        if ($cause !== '') {
            $html .= '<div class="ha-alert-item-cause">' . admEscape($cause) . '</div>';
        }
        if ($recSum !== '' || $rolePerm !== '' || $outcome !== '') {
            $html .= '<div class="adm-alert-meta-row" style="display:flex;flex-wrap:wrap;gap:6px 14px;margin-top:6px;padding-top:6px;border-top:1px dashed rgba(15,23,42,0.12);font-size:11.6px;line-height:1.4;color:#475569">';
            if ($recSum !== '') {
                $html .= '<span style="min-width:0;word-break:break-word"><strong style="color:#334155">Bản ghi:</strong> ' . admEscape($recSum) . '</span>';
            }
            if ($rolePerm !== '') {
                $html .= '<span style="min-width:0;word-break:break-word"><strong style="color:#334155">Quyền xử lý:</strong> ' . admEscape($rolePerm) . '</span>';
            }
            if ($outcome !== '') {
                $html .= '<span style="min-width:0;word-break:break-word"><strong style="color:#334155">Kết quả dự kiến:</strong> ' . admEscape($outcome) . '</span>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';

        if (($actLbl !== '' && $actUrl !== '') || ($secLbl !== '' && $secUrl !== '')) {
            $html .= '<div class="ha-alert-item-actions">';
            if ($actLbl !== '' && $actUrl !== '') {
                $html .= '<a href="' . admEscape($actUrl) . '" class="ha-btn ha-btn--sm ' . admEscape($meta['btn_cls']) . '">' . admEscape($actLbl) . '</a>';
            }
            if ($secLbl !== '' && $secUrl !== '') {
                $html .= '<a href="' . admEscape($secUrl) . '" class="ha-btn ha-btn--sm ha-btn--soft">' . admEscape($secLbl) . '</a>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('admRenderAlertStack')) {
    /**
     * [BC163] Renders a deduplicated, severity-sorted stack of alerts.
     * When alerts carry `alert_scope` (operational vs historical_archive / governance_external)
     * and `group_by_scope` is enabled (default true), renders TWO clearly separated sections:
     *   1) Cảnh báo vận hành hiện tại (`operational`)
     *   2) Lưu trữ & đối soát lịch sử mẫu · Quản trị thương mại (`historical_archive` + `governance_external`)
     * NEVER suppresses or drops any valid alert (100% API === DOM parity).
     */
    function admRenderAlertStack(array $alerts, array $options = []): string
    {
        $sorted = admDeduplicateAndSortAlerts($alerts);
        if (empty($sorted)) {
            $okTitle = trim((string)($options['all_clear_title'] ?? ''));
            if ($okTitle === '') {
                return '';
            }
            return '<div class="ha-alert-stack">' . admRenderAlertBanner([
                'key'      => 'all_clear',
                'severity' => 'success',
                'title'    => $okTitle,
                'cause'    => trim((string)($options['all_clear_cause'] ?? '')),
            ]) . '</div>';
        }

        $heading       = trim((string)($options['heading'] ?? ''));
        $ariaLabel     = trim((string)($options['aria_label'] ?? 'Cảnh báo vận hành và hệ thống'));
        $groupByScope  = array_key_exists('group_by_scope', $options) ? (bool)$options['group_by_scope'] : true;
        $hasScopedTags = false;
        foreach ($sorted as $it) {
            if (!empty($it['alert_scope'])) {
                $hasScopedTags = true;
                break;
            }
        }

        $renderSummaryPills = static function (array $items): string {
            $cntCrit = 0; $cntAct = 0; $cntMiss = 0; $cntInfo = 0;
            foreach ($items as $a) {
                if ($a['severity'] === 'critical') $cntCrit++;
                elseif ($a['severity'] === 'action') $cntAct++;
                elseif ($a['severity'] === 'missing_data') $cntMiss++;
                elseif ($a['severity'] === 'info') $cntInfo++;
            }
            $out = '';
            if ($cntCrit > 0) $out .= '<span class="ha-badge ha-badge--red">' . $cntCrit . ' khẩn cấp</span>';
            if ($cntAct > 0)  $out .= '<span class="ha-badge ha-badge--orange">' . $cntAct . ' cần xử lý</span>';
            if ($cntMiss > 0) $out .= '<span class="ha-badge ha-badge--amber">' . $cntMiss . ' thiếu dữ liệu</span>';
            if ($cntInfo > 0) $out .= '<span class="ha-badge ha-badge--blue">' . $cntInfo . ' thông tin</span>';
            return $out;
        };

        $html = '<div class="ha-alert-stack" role="region" aria-label="' . admEscape($ariaLabel) . '">';
        if ($heading !== '') {
            $html .= '<div class="ha-alert-stack-head">';
            $html .= '<span class="ha-alert-stack-title"><i class="fa-solid fa-shield-halved"></i> ' . admEscape($heading) . ' (' . count($sorted) . ')</span>';
            $html .= '<div class="ha-alert-stack-pills">' . $renderSummaryPills($sorted) . '</div>';
            $html .= '</div>';
        }

        if ($groupByScope && $hasScopedTags) {
            $opAlerts = [];
            $histAlerts = [];
            $govAlerts = [];
            foreach ($sorted as $a) {
                $sc = strtolower(trim((string)($a['alert_scope'] ?? 'operational')));
                if ($sc === 'historical_archive') {
                    $histAlerts[] = $a;
                } elseif ($sc === 'governance_external') {
                    $govAlerts[] = $a;
                } else {
                    $opAlerts[] = $a;
                }
            }
            $archiveGovAlerts = array_merge($histAlerts, $govAlerts);
            $maxOp  = max(1, (int)($options['max_visible_operational'] ?? 10));
            $maxArc = max(1, (int)($options['max_visible_archive'] ?? 10));

            // ── SECTION 1: OPERATIONAL ALERTS ────────────────────────────────
            if (!empty($opAlerts)) {
                $html .= '<div class="adm-alert-section adm-alert-section--operational" data-alert-section="operational" style="display:flex;flex-direction:column;gap:9px;padding:14px 16px;border-radius:14px;border:1px solid #fed7aa;background:#fffbf7">';
                $html .= '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">';
                $html .= '<div style="min-width:0">';
                $html .= '<div style="font-size:13.2px;font-weight:800;color:#9a3412;display:inline-flex;align-items:center;gap:7px"><i class="fa-solid fa-bolt"></i> Cảnh báo vận hành hiện tại (' . count($opAlerts) . ')</div>';
                $html .= '<div style="font-size:11.8px;color:#7c2d12;margin-top:2px">Ưu tiên xử lý hằng ngày trên khách sạn công khai, đơn vận hành hiện tại, kiểm duyệt hồ sơ, yêu cầu tư vấn và chất lượng danh mục.</div>';
                $html .= '</div>';
                $html .= '<div class="ha-alert-stack-pills">' . $renderSummaryPills($opAlerts) . '</div>';
                $html .= '</div>';

                foreach (array_slice($opAlerts, 0, $maxOp) as $a) {
                    $html .= admRenderAlertBanner($a);
                }
                $opMore = array_slice($opAlerts, $maxOp);
                if (!empty($opMore)) {
                    $html .= '<details class="ha-alert-more">';
                    $html .= '<summary><i class="fa-solid fa-chevron-down"></i> Xem thêm ' . count($opMore) . ' cảnh báo vận hành hiện tại</summary>';
                    $html .= '<div class="ha-alert-more-list">';
                    foreach ($opMore as $a) {
                        $html .= admRenderAlertBanner($a);
                    }
                    $html .= '</div></details>';
                }
                $html .= '</div>';
            }

            // ── SECTION 2: HISTORICAL ARCHIVE & COMMERCIAL GOVERNANCE ────────
            if (!empty($archiveGovAlerts)) {
                $html .= '<div class="adm-alert-section adm-alert-section--archive" data-alert-section="archive_governance" style="display:flex;flex-direction:column;gap:9px;padding:14px 16px;border-radius:14px;border:1px solid #cbd5e1;background:#f8fafc">';
                $html .= '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">';
                $html .= '<div style="min-width:0">';
                $html .= '<div style="font-size:13.2px;font-weight:800;color:#334155;display:inline-flex;align-items:center;gap:7px"><i class="fa-solid fa-box-archive"></i> Lưu trữ &amp; đối soát lịch sử mẫu · Quản trị thương mại (' . count($archiveGovAlerts) . ')</div>';
                $html .= '<div style="font-size:11.8px;color:#64748b;margin-top:2px">Tách biệt khỏi vận hành hằng ngày: gồm hồ sơ lịch sử mẫu đã cách ly để đối soát và các hạng mục chờ phê duyệt thương mại (hợp đồng, hoa hồng, cổng thanh toán thực).</div>';
                $html .= '</div>';
                $html .= '<div class="ha-alert-stack-pills">';
                if (!empty($histAlerts)) {
                    $html .= '<span class="ha-badge ha-badge--slate"><i class="fa-solid fa-box-archive"></i> ' . count($histAlerts) . ' lịch sử mẫu</span>';
                }
                if (!empty($govAlerts)) {
                    $html .= '<span class="ha-badge ha-badge--blue"><i class="fa-solid fa-file-contract"></i> ' . count($govAlerts) . ' quản trị thương mại</span>';
                }
                $html .= '</div></div>';

                foreach (array_slice($archiveGovAlerts, 0, $maxArc) as $a) {
                    $html .= admRenderAlertBanner($a);
                }
                $arcMore = array_slice($archiveGovAlerts, $maxArc);
                if (!empty($arcMore)) {
                    $html .= '<details class="ha-alert-more">';
                    $html .= '<summary><i class="fa-solid fa-chevron-down"></i> Xem thêm ' . count($arcMore) . ' mục lưu trữ lịch sử / quản trị thương mại</summary>';
                    $html .= '<div class="ha-alert-more-list">';
                    foreach ($arcMore as $a) {
                        $html .= admRenderAlertBanner($a);
                    }
                    $html .= '</div></details>';
                }
                $html .= '</div>';
            }

            $html .= '</div>';
            return $html;
        }

        // Legacy fallback when alerts have no alert_scope or group_by_scope=false
        $maxVis  = max(1, (int)($options['max_visible'] ?? 5));
        $visible = array_slice($sorted, 0, $maxVis);
        $hidden  = array_slice($sorted, $maxVis);

        foreach ($visible as $a) {
            $html .= admRenderAlertBanner($a);
        }

        if (!empty($hidden)) {
            $html .= '<details class="ha-alert-more">';
            $html .= '<summary><i class="fa-solid fa-chevron-down"></i> Xem thêm ' . count($hidden) . ' cảnh báo / thông báo khác</summary>';
            $html .= '<div class="ha-alert-more-list">';
            foreach ($hidden as $a) {
                $html .= admRenderAlertBanner($a);
            }
            $html .= '</div></details>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('admRenderDataScopeSwitcher')) {
    /**
     * [BC163] Renders the canonical 6-scope BC163 data governance switcher bar.
     * Scopes: operational | all | historical_demo | sandbox | commercial_verified | internal_thesis.
     */
    function admRenderDataScopeSwitcher(
        string $activeScope,
        string $baseUrl,
        array $extraParams = [],
        array $countsByScope = [],
        string $paramName = 'data_scope'
    ): string {
        if (!function_exists('boGetDataScopeOptions') && is_file(__DIR__ . '/data-scope-functions.php')) {
            require_once __DIR__ . '/data-scope-functions.php';
        }
        $options = function_exists('boGetDataScopeOptions') ? boGetDataScopeOptions() : [
            'operational'         => ['label' => 'Vận hành hiện tại', 'short_label' => 'Vận hành', 'badge_class' => 'ha-badge--green', 'description' => 'Khách sạn công khai và đơn vận hành hiện tại.'],
            'all'                 => ['label' => 'Toàn bộ dữ liệu', 'short_label' => 'Toàn bộ', 'badge_class' => 'ha-badge--indigo', 'description' => 'Tổng hợp toàn bộ bản ghi để đối chiếu.'],
            'historical_demo'     => ['label' => 'Lịch sử mẫu', 'short_label' => 'Lịch sử mẫu', 'badge_class' => 'ha-badge--slate', 'description' => 'Kho lưu trữ lịch sử mẫu đã cách ly.'],
            'sandbox'             => ['label' => 'Sandbox VNPAY', 'short_label' => 'Sandbox', 'badge_class' => 'ha-badge--amber', 'description' => 'Đơn và giao dịch thử nghiệm VNPay Sandbox.'],
            'commercial_verified' => ['label' => 'Thương mại xác minh', 'short_label' => 'Thương mại', 'badge_class' => 'ha-badge--teal', 'description' => 'Dữ liệu thương mại thực đã xác minh.'],
            'internal_thesis'     => ['label' => 'Dữ liệu nội bộ đồ án', 'short_label' => 'Nội bộ đồ án', 'badge_class' => 'ha-badge--blue', 'description' => 'Dữ liệu nội bộ đồ án có nguồn gốc rõ ràng.'],
        ];

        $orderedKeys = ['operational', 'all', 'historical_demo', 'sandbox', 'commercial_verified', 'internal_thesis'];
        $activeKey   = function_exists('boNormalizeDataScope') ? boNormalizeDataScope($activeScope, 'operational') : $activeScope;
        if (!isset($options[$activeKey])) {
            $activeKey = 'operational';
        }
        $activeMeta = $options[$activeKey];

        $html  = '<div class="adm-scope-switcher" data-active-scope="' . admEscape($activeKey) . '" style="display:flex;flex-direction:column;gap:8px;padding:12px 15px;border-radius:14px;border:1px solid #dbeafe;background:linear-gradient(135deg,#f8fbff 0%,#f1f5f9 100%)">';
        $html .= '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">';
        $html .= '<div style="display:inline-flex;align-items:center;gap:7px;font-size:12.2px;font-weight:800;color:#1e3a8a"><i class="fa-solid fa-layer-group"></i> Phạm vi dữ liệu thống kê (6 nguồn BC163): <span class="ha-badge ' . admEscape((string)($activeMeta['badge_class'] ?? 'ha-badge--blue')) . '">' . admEscape((string)$activeMeta['label']) . '</span></div>';
        $html .= '</div>';

        $html .= '<div style="display:flex;flex-wrap:wrap;gap:6px" role="tablist" aria-label="Chọn phạm vi dữ liệu">';
        foreach ($orderedKeys as $sk) {
            if (!isset($options[$sk])) {
                continue;
            }
            $sm = $options[$sk];
            $q  = $extraParams;
            $q[$paramName] = $sk;
            $qs = http_build_query($q);
            $href = $baseUrl . ($qs !== '' ? ((str_contains($baseUrl, '?') ? '&' : '?') . $qs) : '');
            $isAct = ($sk === $activeKey);
            $btnCls = $isAct ? 'ha-btn ha-btn--sm ha-btn--primary' : 'ha-btn ha-btn--sm ha-btn--outline';
            $cntHtml = '';
            if (array_key_exists($sk, $countsByScope)) {
                $cntVal = (int)$countsByScope[$sk];
                $cntStyle = $isAct
                    ? 'background:rgba(255,255,255,0.22);color:#fff'
                    : 'background:#e2e8f0;color:#334155';
                $cntHtml = ' <span style="display:inline-flex;align-items:center;justify-content:center;padding:1px 6px;border-radius:999px;font-size:10.8px;font-weight:800;' . $cntStyle . '">' . number_format($cntVal, 0, ',', '.') . '</span>';
            }
            $html .= '<a href="' . admEscape($href) . '" class="' . $btnCls . '" role="tab" aria-selected="' . ($isAct ? 'true' : 'false') . '" data-scope-option="' . admEscape($sk) . '" style="text-decoration:none">' . admEscape((string)$sm['label']) . $cntHtml . '</a>';
        }
        $html .= '</div>';

        if (!empty($activeMeta['description'])) {
            $html .= '<div style="font-size:11.8px;color:#475569;line-height:1.45"><i class="fa-solid fa-circle-info" style="color:#2563eb;margin-right:4px"></i>' . admEscape((string)$activeMeta['description']) . '</div>';
        }
        $html .= '</div>';
        return $html;
    }
}

// ============================================================================
// 5. REUSABLE UI STATES & COMPONENT HELPERS (FLASH, EMPTY, HERO, KPI, PAGER)
// ============================================================================

if (!function_exists('admRenderFlashBanner')) {
    function admRenderFlashBanner(string $success = '', string $error = '', string $warn = '', string $info = ''): string
    {
        $html = '';
        if (trim($success) !== '') {
            $html .= '<div class="ha-alert ha-alert--success" role="status"><i class="fa-solid fa-circle-check" style="margin-top:2px;flex-shrink:0"></i><div>' . admEscape($success) . '</div></div>';
        }
        if (trim($error) !== '') {
            $html .= '<div class="ha-alert ha-alert--error" role="alert"><i class="fa-solid fa-circle-exclamation" style="margin-top:2px;flex-shrink:0"></i><div>' . admEscape($error) . '</div></div>';
        }
        if (trim($warn) !== '') {
            $html .= '<div class="ha-alert ha-alert--warn" role="status"><i class="fa-solid fa-triangle-exclamation" style="margin-top:2px;flex-shrink:0"></i><div>' . admEscape($warn) . '</div></div>';
        }
        if (trim($info) !== '') {
            $html .= '<div class="ha-alert ha-alert--info" role="status"><i class="fa-solid fa-circle-info" style="margin-top:2px;flex-shrink:0"></i><div>' . admEscape($info) . '</div></div>';
        }
        return $html;
    }
}

if (!function_exists('admRenderEmptyState')) {
    function admRenderEmptyState(string $title, string $description = '', string $icon = 'fa-inbox', string $actionLabel = '', string $actionUrl = ''): string
    {
        $html  = '<div class="ha-empty">';
        $html .= '<i class="fa-solid ' . admEscape($icon) . '"></i>';
        $html .= '<div class="adm-empty-title">' . admEscape($title) . '</div>';
        if (trim($description) !== '') {
            $html .= '<p class="adm-empty-desc">' . admEscape($description) . '</p>';
        }
        if (trim($actionLabel) !== '' && trim($actionUrl) !== '') {
            $html .= '<div style="margin-top:12px"><a href="' . admEscape($actionUrl) . '" class="ha-btn ha-btn--sm ha-btn--primary">' . admEscape($actionLabel) . '</a></div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('admRenderLoadingState')) {
    function admRenderLoadingState(string $label = 'Đang tải dữ liệu...'): string
    {
        return '<div class="adm-loading" role="status" aria-live="polite"><span class="adm-spinner" aria-hidden="true"></span><span>' . admEscape($label) . '</span></div>';
    }
}

if (!function_exists('admRenderPageHero')) {
    /**
     * Renders an Admin v2 Page Hero card (.ha-page-hero).
     * $cfg keys: eyebrow, eyebrow_tone ('blue'|'green'|'amber'|'purple'|'cyan'|'red'),
     *            title, subtitle, icon, actions_html, right_html.
     */
    function admRenderPageHero(array $cfg): string
    {
        $eyebrow     = trim((string)($cfg['eyebrow'] ?? ''));
        $eyebrowTone = strtolower(trim((string)($cfg['eyebrow_tone'] ?? 'blue')));
        $title       = trim((string)($cfg['title'] ?? ''));
        $subtitle    = trim((string)($cfg['subtitle'] ?? ''));
        $icon        = trim((string)($cfg['icon'] ?? ''));
        $actionsHtml = (string)($cfg['actions_html'] ?? '');
        $rightHtml   = (string)($cfg['right_html'] ?? '');

        $ebCls = 'ha-eyebrow';
        if (in_array($eyebrowTone, ['green', 'amber', 'purple', 'cyan', 'red'], true)) {
            $ebCls .= ' ha-eyebrow--' . $eyebrowTone;
        }

        $html  = '<section class="ha-page-hero">';
        $html .= '<div style="min-width:0;flex:1 1 320px">';
        if ($eyebrow !== '') {
            $html .= '<div class="' . $ebCls . '">';
            if ($icon !== '') {
                $html .= '<i class="fa-solid ' . admEscape($icon) . '"></i> ';
            }
            $html .= admEscape($eyebrow) . '</div>';
        }
        if ($title !== '') {
            $html .= '<h1>' . admEscape($title) . '</h1>';
        }
        if ($subtitle !== '') {
            $html .= '<p>' . admEscape($subtitle) . '</p>';
        }
        $html .= '</div>';

        if ($rightHtml !== '' || $actionsHtml !== '') {
            $html .= '<div class="adm-hero-right">';
            if ($rightHtml !== '') {
                $html .= $rightHtml;
            }
            if ($actionsHtml !== '') {
                $html .= '<div class="adm-hero-actions">' . $actionsHtml . '</div>';
            }
            $html .= '</div>';
        }
        $html .= '</section>';
        return $html;
    }
}

if (!function_exists('admRenderKpiCard')) {
    /**
     * Renders a KPI card in one of 3 Admin v2 styles:
     *   - variant: 'grad' (Hình 5.26 vibrant card) | 'accent' (top-border card) | 'stat' (Hình 5.28 neutral card)
     *   - tone: 'blue'|'orange'|'amber'|'cyan'|'emerald'|'teal'|'coral'|'violet'|'green'|'indigo'|'purple'
     */
    function admRenderKpiCard(array $cfg): string
    {
        $variant   = strtolower(trim((string)($cfg['variant'] ?? 'stat')));
        $tone      = strtolower(trim((string)($cfg['tone'] ?? 'blue')));
        $label     = (string)($cfg['label'] ?? '');
        $value     = (string)($cfg['value'] ?? '0');
        $sub       = (string)($cfg['sub'] ?? '');
        $icon      = trim((string)($cfg['icon'] ?? ''));
        $href      = trim((string)($cfg['href'] ?? ''));
        $hrefLabel = trim((string)($cfg['href_label'] ?? 'Xem chi tiết'));

        if ($variant === 'grad') {
            $allowedGrad = ['blue', 'amber', 'orange', 'cyan', 'emerald', 'teal', 'coral', 'violet'];
            $gTone = in_array($tone, $allowedGrad, true) ? $tone : 'blue';
            $html  = '<div class="ha-grad-kpi ha-grad--' . $gTone . '">';
            $html .= '<div class="adm-grad-top"><span class="ha-grad-lbl">' . admEscape($label) . '</span>';
            if ($icon !== '') {
                $html .= '<span class="adm-grad-ico"><i class="fa-solid ' . admEscape($icon) . '"></i></span>';
            }
            $html .= '</div>';
            $html .= '<div class="ha-grad-val">' . admEscape($value) . '</div>';
            if ($sub !== '') {
                $html .= '<div class="ha-grad-sub">' . admEscape($sub) . '</div>';
            }
            if ($href !== '') {
                $html .= '<a href="' . admEscape($href) . '" class="adm-grad-link">' . admEscape($hrefLabel) . ' <i class="fa-solid fa-arrow-right"></i></a>';
            }
            $html .= '</div>';
            return $html;
        }

        if ($variant === 'accent') {
            $allowedAcc = ['cyan', 'orange', 'green', 'indigo', 'purple'];
            $accMod = in_array($tone, $allowedAcc, true) ? (' ha-kpi-accent--' . $tone) : '';
            $html  = '<div class="ha-kpi-accent' . $accMod . '">';
            $html .= '<div class="ha-kpi-accent-top"><span>' . admEscape($label) . '</span>';
            if ($icon !== '') {
                $html .= '<i class="fa-solid ' . admEscape($icon) . '"></i>';
            }
            $html .= '</div>';
            $html .= '<div class="ha-kpi-accent-val">' . admEscape($value) . '</div>';
            if ($sub !== '') {
                $html .= '<div class="ha-kpi-accent-sub">' . admEscape($sub) . '</div>';
            }
            $html .= '</div>';
            return $html;
        }

        // Default: neutral stat card (Hình 5.28 / 5.29)
        $html  = '<div class="adm-stat-card">';
        $html .= '<div class="adm-stat-top"><span class="adm-stat-lbl">' . admEscape($label) . '</span>';
        if ($icon !== '') {
            $html .= '<span class="adm-stat-ico adm-stat-ico--' . admEscape($tone) . '"><i class="fa-solid ' . admEscape($icon) . '"></i></span>';
        }
        $html .= '</div>';
        $html .= '<div class="adm-stat-val">' . admEscape($value) . '</div>';
        if ($sub !== '') {
            $html .= '<div class="adm-stat-sub">' . admEscape($sub) . '</div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('admRenderPagination')) {
    function admRenderPagination(int $page, int $totalPages, int $totalRows, string $baseUrl, array $queryParams = [], string $pageParam = 'page'): string
    {
        $page       = max(1, $page);
        $totalPages = max(1, $totalPages);
        $totalRows  = max(0, $totalRows);

        $buildUrl = static function (int $p) use ($baseUrl, $queryParams, $pageParam): string {
            $params = $queryParams;
            $params[$pageParam] = $p;
            $qs = http_build_query($params);
            return $baseUrl . ($qs !== '' ? ((str_contains($baseUrl, '?') ? '&' : '?') . $qs) : '');
        };

        $html  = '<div class="ha-pagination">';
        $html .= '<div>Trang <strong>' . $page . '</strong> / <strong>' . $totalPages . '</strong> · Tổng <strong>' . number_format($totalRows, 0, ',', '.') . '</strong> bản ghi</div>';
        if ($totalPages > 1) {
            $html .= '<div class="ha-page-links">';
            if ($page > 1) {
                $html .= '<a class="ha-page-link" href="' . admEscape($buildUrl($page - 1)) . '" aria-label="Trang trước"><i class="fa-solid fa-chevron-left"></i></a>';
            }
            $start = max(1, $page - 2);
            $end   = min($totalPages, $page + 2);
            if ($start > 1) {
                $html .= '<a class="ha-page-link" href="' . admEscape($buildUrl(1)) . '">1</a>';
                if ($start > 2) {
                    $html .= '<span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span>';
                }
            }
            for ($i = $start; $i <= $end; $i++) {
                $act = ($i === $page) ? ' is-active' : '';
                $html .= '<a class="ha-page-link' . $act . '" href="' . admEscape($buildUrl($i)) . '">' . $i . '</a>';
            }
            if ($end < $totalPages) {
                if ($end < $totalPages - 1) {
                    $html .= '<span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span>';
                }
                $html .= '<a class="ha-page-link" href="' . admEscape($buildUrl($totalPages)) . '">' . $totalPages . '</a>';
            }
            if ($page < $totalPages) {
                $html .= '<a class="ha-page-link" href="' . admEscape($buildUrl($page + 1)) . '" aria-label="Trang sau"><i class="fa-solid fa-chevron-right"></i></a>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('admRenderThumbnail')) {
    /**
     * Renders a hotel/entity thumbnail with zero broken images.
     * @param array|null $coverInfo Expects ['has_real_image' => bool, 'url' => string] (from getHotelCoverImageMap)
     * @param string $size 'sm' (48x36) | 'md' (64x48) | 'lg' (84x62)
     */
    function admRenderThumbnail(?array $coverInfo, string $alt = '', string $size = 'md', string $fallbackLabel = 'Chưa có ảnh'): string
    {
        $sz = in_array($size, ['sm', 'md', 'lg'], true) ? $size : 'md';
        if (!empty($coverInfo['has_real_image']) && !empty($coverInfo['url'])) {
            return '<span class="adm-thumb adm-thumb--' . $sz . '"><img src="' . admEscape((string)$coverInfo['url']) . '" alt="' . admEscape($alt) . '" loading="lazy"></span>';
        }
        return '<span class="adm-thumb-empty adm-thumb--' . $sz . '" role="img" aria-label="' . admEscape($fallbackLabel) . '" title="' . admEscape($fallbackLabel) . '"><i class="fa-regular fa-image"></i></span>';
    }
}
