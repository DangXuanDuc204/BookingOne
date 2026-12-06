<?php
/**
 * [BC158] includes/ha-ui-helpers.php
 * Shared UI/UX, Localization, Date Formatting, Unified Weekend Rule, Image Placeholders,
 * Encoding Diagnostics, and Severity-Tiered Alert Helpers for Hotel Admin (Admin v2).
 *
 * Designed for use across all 13 Hotel Admin views without duplicating presentation logic.
 * Strictly read-only / presentation-layer helpers (never mutates database state).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

// [BC159] Safe shared Admin v2 helper bridge (0 breaking changes to existing ha* functions)
if (is_file(__DIR__ . '/admin-v2-helpers.php')) {
    require_once __DIR__ . '/admin-v2-helpers.php';
}

// ============================================================================
// 1. DATE & TIME FORMATTING (dd/mm/yyyy STANDARD EVERYWHERE)
// ============================================================================

if (!function_exists('haFormatDate')) {
    function haFormatDate(?string $value, string $fallback = '—'): string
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

if (!function_exists('haFormatDateTime')) {
    function haFormatDateTime(?string $value, string $fallback = '—'): string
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

if (!function_exists('haFormatDateShort')) {
    function haFormatDateShort(?string $value, string $fallback = '—'): string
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

if (!function_exists('haFormatDateRange')) {
    function haFormatDateRange(?string $start, ?string $end, string $sep = ' → '): string
    {
        $s = haFormatDate($start, '—');
        $e = haFormatDate($end, '—');
        if ($s === '—' && $e === '—') {
            return '—';
        }
        return $s . $sep . $e;
    }
}

// ============================================================================
// 2. UNIFIED WEEKEND RULE & DAY-OF-WEEK (FRI–SAT STAY NIGHTS)
// ============================================================================

if (!function_exists('haIsWeekendNight')) {
    /**
     * Unified stay-night weekend standard across Pricing Matrix & Inventory Planner Grid:
     * Friday (ISO N=5) and Saturday (ISO N=6) nights.
     */
    function haIsWeekendNight(string $ymd): bool
    {
        if (function_exists('isWeekendStayDate')) {
            return (bool)isWeekendStayDate($ymd);
        }
        $ts = strtotime($ymd);
        if ($ts === false) {
            return false;
        }
        $dow = (int)date('N', $ts);
        return $dow === 5 || $dow === 6;
    }
}

if (!function_exists('haGetWeekendRuleLabel')) {
    function haGetWeekendRuleLabel(): string
    {
        return 'Đêm cuối tuần (Thứ 6 – Thứ 7)';
    }
}

if (!function_exists('haGetDowLabel')) {
    function haGetDowLabel(string $ymd, bool $full = false): string
    {
        $ts = strtotime($ymd);
        if ($ts === false) {
            return '';
        }
        $dow = (int)date('N', $ts);
        if ($full) {
            $map = [1 => 'THỨ 2', 2 => 'THỨ 3', 3 => 'THỨ 4', 4 => 'THỨ 5', 5 => 'THỨ 6', 6 => 'THỨ 7', 7 => 'CHỦ NHẬT'];
            return $map[$dow] ?? '';
        }
        $map = [1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'];
        return $map[$dow] ?? '';
    }
}

// ============================================================================
// 3. LOCALIZED LABELS & BADGES (ZERO RAW ENUM / DB CODES)
// ============================================================================

if (!function_exists('haEscape')) {
    function haEscape(?string $str): string
    {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('haGetRoleLabel')) {
    function haGetRoleLabel(string $role): string
    {
        $key = strtolower(trim($role));
        return match ($key) {
            'hotel_admin' => 'Quản trị KS',
            'operator'    => 'Vận hành',
            'admin'       => 'Admin Tổng',
            'super_admin' => 'Quản trị tối cao',
            'customer'    => 'Khách hàng',
            default       => $role !== '' ? $role : 'Thành viên',
        };
    }
}

if (!function_exists('haGetBookingStatusMeta')) {
    function haGetBookingStatusMeta(string $status): array
    {
        $key = strtolower(trim($status));
        $map = [
            'cho_xac_nhan'  => ['label' => 'Chờ xác nhận',    'badge_class' => 'ha-badge--amber',  'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-clock'],
            'da_xac_nhan'   => ['label' => 'Đã xác nhận',     'badge_class' => 'ha-badge--blue',   'bg' => '#dbeafe', 'fg' => '#1d4ed8', 'icon' => 'fa-circle-check'],
            'da_nhan_phong' => ['label' => 'Đang lưu trú',    'badge_class' => 'ha-badge--purple', 'bg' => '#ede9fe', 'fg' => '#6d28d9', 'icon' => 'fa-bed'],
            'da_tra_phong'  => ['label' => 'Đã hoàn thành',   'badge_class' => 'ha-badge--green',  'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-flag-checkered'],
            'da_huy'        => ['label' => 'Đã hủy',          'badge_class' => 'ha-badge--red',    'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-ban'],
            'khong_den'     => ['label' => 'Khách không đến', 'badge_class' => 'ha-badge--red',    'bg' => '#fee2e2', 'fg' => '#991b1b', 'icon' => 'fa-user-slash'],
            'no_show'       => ['label' => 'Khách không đến', 'badge_class' => 'ha-badge--red',    'bg' => '#fee2e2', 'fg' => '#991b1b', 'icon' => 'fa-user-slash'],
        ];
        return $map[$key] ?? ['label' => 'Không xác định', 'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-circle-info'];
    }
}

if (!function_exists('haRenderBookingStatusBadge')) {
    function haRenderBookingStatusBadge(string $status): string
    {
        $m = haGetBookingStatusMeta($status);
        $ico = !empty($m['icon']) ? '<i class="fa-solid ' . haEscape((string)$m['icon']) . '" aria-hidden="true"></i> ' : '';
        return '<span class="ha-badge ' . haEscape($m['badge_class']) . '">' . $ico . haEscape($m['label']) . '</span>';
    }
}

if (!function_exists('haGetPaymentStatusMeta')) {
    function haGetPaymentStatusMeta(string $status): array
    {
        $key = strtolower(trim($status));
        $map = [
            // DATPHONG.Trang_Thai_Thanh_Toan
            'chua_thanh_toan'     => ['label' => 'Chưa thanh toán',     'badge_class' => 'ha-badge--amber',  'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-hourglass-half'],
            'cho_xac_nhan_coc'    => ['label' => 'Chờ xác nhận cọc',    'badge_class' => 'ha-badge--amber',  'bg' => '#fef3c7', 'fg' => '#92400e', 'icon' => 'fa-clock'],
            'dat_coc'             => ['label' => 'Đã đặt cọc',          'badge_class' => 'ha-badge--blue',   'bg' => '#dbeafe', 'fg' => '#1d4ed8', 'icon' => 'fa-coins'],
            'da_thanh_toan'       => ['label' => 'Đã thanh toán đủ',    'badge_class' => 'ha-badge--green',  'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-circle-check'],
            'hoan_tien_mot_phan'  => ['label' => 'Hoàn tiền một phần',  'badge_class' => 'ha-badge--purple', 'bg' => '#ede9fe', 'fg' => '#6d28d9', 'icon' => 'fa-rotate-left'],
            // THANHTOAN.Trang_Thai
            'thanh_cong'          => ['label' => 'Thành công',          'badge_class' => 'ha-badge--green',  'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-circle-check'],
            'cho_thanh_toan'      => ['label' => 'Chờ thanh toán',      'badge_class' => 'ha-badge--amber',  'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-clock'],
            'that_bai'            => ['label' => 'Thất bại',            'badge_class' => 'ha-badge--red',    'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-circle-xmark'],
            'hoan_tien'           => ['label' => 'Đã hoàn tiền',        'badge_class' => 'ha-badge--purple', 'bg' => '#ede9fe', 'fg' => '#6d28d9', 'icon' => 'fa-rotate-left'],
            'da_huy'              => ['label' => 'Đã hủy',              'badge_class' => 'ha-badge--red',    'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-ban'],
            'het_han'             => ['label' => 'Hết hạn',             'badge_class' => 'ha-badge--slate',  'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-hourglass-end'],
        ];
        return $map[$key] ?? ['label' => 'Chưa rõ trạng thái', 'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-circle-info'];
    }
}

if (!function_exists('haRenderPaymentStatusBadge')) {
    function haRenderPaymentStatusBadge(string $status): string
    {
        $m = haGetPaymentStatusMeta($status);
        $ico = !empty($m['icon']) ? '<i class="fa-solid ' . haEscape((string)$m['icon']) . '" aria-hidden="true"></i> ' : '';
        return '<span class="ha-badge ' . haEscape($m['badge_class']) . '">' . $ico . haEscape($m['label']) . '</span>';
    }
}

if (!function_exists('haGetEntityStatusMeta')) {
    /**
     * @param string $context 'hotel' | 'room' | 'service'
     */
    function haGetEntityStatusMeta(string $status, string $context = 'hotel'): array
    {
        $key = strtolower(trim($status));
        if ($context === 'room') {
            $map = [
                'active'   => ['label' => 'Đang hoạt động', 'badge_class' => 'ha-badge--green', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-circle-check'],
                'pending'  => ['label' => 'Chờ kiểm duyệt', 'badge_class' => 'ha-badge--amber', 'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-clock'],
                'inactive' => ['label' => 'Ngừng bán',      'badge_class' => 'ha-badge--red',   'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-pause-circle'],
            ];
            return $map[$key] ?? ['label' => 'Chưa xác định', 'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-circle-info'];
        }
        if ($context === 'service') {
            $map = [
                'active'   => ['label' => 'Đang hoạt động', 'badge_class' => 'ha-badge--green', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-circle-check'],
                'inactive' => ['label' => 'Tạm tắt',        'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-pause-circle'],
            ];
            return $map[$key] ?? ['label' => 'Tạm tắt', 'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-circle-info'];
        }
        // Default: hotel
        $map = [
            'active'    => ['label' => 'Đang mở bán', 'badge_class' => 'ha-badge--green', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-circle-check'],
            'reference' => ['label' => 'Tham khảo',   'badge_class' => 'ha-badge--cyan',  'bg' => '#cffafe', 'fg' => '#0e7490', 'icon' => 'fa-eye'],
            'pending'   => ['label' => 'Chờ duyệt',   'badge_class' => 'ha-badge--amber', 'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-clock'],
            'inactive'  => ['label' => 'Tạm ngưng',   'badge_class' => 'ha-badge--red',   'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-ban'],
        ];
        return $map[$key] ?? ['label' => 'Chưa xác định', 'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-circle-info'];
    }
}

if (!function_exists('haRenderEntityStatusBadge')) {
    function haRenderEntityStatusBadge(string $status, string $context = 'hotel'): string
    {
        $m = haGetEntityStatusMeta($status, $context);
        $ico = !empty($m['icon']) ? '<i class="fa-solid ' . haEscape((string)$m['icon']) . '" aria-hidden="true"></i> ' : '';
        return '<span class="ha-badge ' . haEscape($m['badge_class']) . '">' . $ico . haEscape($m['label']) . '</span>';
    }
}

if (!function_exists('haGetContractStatusMeta')) {
    function haGetContractStatusMeta(string $status): array
    {
        $key = strtolower(trim($status));
        $map = [
            'nhap'           => ['label' => 'Bản nháp',          'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-file-pen'],
            'draft'          => ['label' => 'Bản nháp',          'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-file-pen'],
            'cho_doi_tac_ky' => ['label' => 'Chờ đối tác ký',    'badge_class' => 'ha-badge--amber', 'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-file-signature'],
            'da_ky'          => ['label' => 'Đang hiệu lực',     'badge_class' => 'ha-badge--green', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-file-circle-check'],
            'hieu_luc'       => ['label' => 'Đang hiệu lực',     'badge_class' => 'ha-badge--green', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-file-circle-check'],
            'active'         => ['label' => 'Đang hiệu lực',     'badge_class' => 'ha-badge--green', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-file-circle-check'],
            'het_han'        => ['label' => 'Hết hiệu lực',      'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-calendar-xmark'],
            'expired'        => ['label' => 'Hết hiệu lực',      'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-calendar-xmark'],
            'da_huy'         => ['label' => 'Đã chấm dứt',       'badge_class' => 'ha-badge--red',   'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-ban'],
            'cancelled'      => ['label' => 'Đã chấm dứt',       'badge_class' => 'ha-badge--red',   'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-ban'],
        ];
        return $map[$key] ?? ['label' => 'Đang cập nhật', 'badge_class' => 'ha-badge--slate', 'bg' => '#f1f5f9', 'fg' => '#475569', 'icon' => 'fa-file-contract'];
    }
}

if (!function_exists('haRenderContractStatusBadge')) {
    function haRenderContractStatusBadge(string $status): string
    {
        $m = haGetContractStatusMeta($status);
        $ico = !empty($m['icon']) ? '<i class="fa-solid ' . haEscape((string)$m['icon']) . '" aria-hidden="true"></i> ' : '';
        return '<span class="ha-badge ' . haEscape($m['badge_class']) . '">' . $ico . haEscape($m['label']) . '</span>';
    }
}

if (!function_exists('haGetPaymentGatewayLabel')) {
    function haGetPaymentGatewayLabel(string $gateway): string
    {
        $key = strtolower(trim($gateway));
        return match ($key) {
            'vnpay'         => 'VNPay',
            'bank_transfer' => 'Chuyển khoản',
            'momo'          => 'MoMo',
            'cash'          => 'Tiền mặt',
            'zalopay'       => 'ZaloPay',
            'card'          => 'Thẻ thanh toán',
            default         => $gateway !== '' ? ucfirst(str_replace('_', ' ', $key)) : 'Khác',
        };
    }
}

if (!function_exists('haGetSweepTriggerLabel')) {
    function haGetSweepTriggerLabel(string $trigger): string
    {
        $key = strtolower(trim($trigger));
        return match ($key) {
            'cron', 'scheduler', 'task_scheduler' => 'Tự động theo lịch',
            'manual', 'admin_manual', 'hotel_admin_manual' => 'Thủ công bởi quản trị',
            'checkout', 'booking_create', 'on_demand' => 'Tự động khi đặt phòng',
            'cli' => 'Chạy lệnh hệ thống',
            default => 'Hệ thống tự động',
        };
    }
}

if (!function_exists('haGetSweepStatusMeta')) {
    function haGetSweepStatusMeta(string $status): array
    {
        $key = strtolower(trim($status));
        $map = [
            'success'    => ['label' => 'Hoàn tất',   'badge_class' => 'ha-badge--green'],
            'completed'  => ['label' => 'Hoàn tất',   'badge_class' => 'ha-badge--green'],
            'thanh_cong' => ['label' => 'Hoàn tất',   'badge_class' => 'ha-badge--green'],
            'running'    => ['label' => 'Đang chạy',  'badge_class' => 'ha-badge--blue'],
            'skipped'    => ['label' => 'Bỏ qua',     'badge_class' => 'ha-badge--slate'],
            'failed'     => ['label' => 'Lỗi thực thi', 'badge_class' => 'ha-badge--red'],
            'error'      => ['label' => 'Lỗi thực thi', 'badge_class' => 'ha-badge--red'],
        ];
        return $map[$key] ?? ['label' => 'Đã ghi nhận', 'badge_class' => 'ha-badge--slate'];
    }
}

if (!function_exists('haRenderSweepStatusBadge')) {
    function haRenderSweepStatusBadge(string $status): string
    {
        $m = haGetSweepStatusMeta($status);
        return '<span class="ha-badge ' . haEscape($m['badge_class']) . '">' . haEscape($m['label']) . '</span>';
    }
}

if (!function_exists('haGetDataEnvLabel')) {
    function haGetDataEnvLabel(string $env): string
    {
        $key = strtolower(trim($env));
        return match ($key) {
            'production', 'prod' => 'Thương mại thực tế',
            'internal_thesis'    => 'Dữ liệu nội bộ',
            'sandbox'            => 'Thử nghiệm Sandbox',
            'staging'            => 'Môi trường thử nghiệm',
            'historical_demo'    => 'Lịch sử mẫu',
            'demo', 'seed'       => 'Dữ liệu mẫu',
            'historical'         => 'Dữ liệu lịch sử',
            'test'               => 'Dữ liệu kiểm thử',
            'chua_phan_loai', '' => 'Chưa phân loại',
            default              => 'Nguồn khác',
        };
    }
}

if (!function_exists('haGetDataVerifyLabel')) {
    function haGetDataVerifyLabel(string $ver): string
    {
        $key = strtolower(trim($ver));
        return match ($key) {
            'da_xac_minh', 'verified'      => 'Đã xác minh',
            'chua_xac_minh', 'unverified'  => 'Chưa xác minh',
            'cho_xac_nhan', 'pending'      => 'Chờ xác nhận',
            'khong_hop_le', 'rejected'     => 'Không hợp lệ',
            default                        => 'Chưa xác minh',
        };
    }
}

// ============================================================================
// 4. STANDARDIZED SEVERITY-TIERED ALERT ARCHITECTURE
// ============================================================================

if (!function_exists('haGetAlertSeverityMeta')) {
    function haGetAlertSeverityMeta(string $severity): array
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

if (!function_exists('haDeduplicateAndSortAlerts')) {
    /**
     * Deduplicates alerts by `key` (keeping the higher severity entry) and sorts strictly:
     * critical (1) -> action (2) -> missing_data (3) -> info (4) -> success (5).
     */
    function haDeduplicateAndSortAlerts(array $alerts): array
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
            $meta = haGetAlertSeverityMeta($sev);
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

if (!function_exists('haRenderAlertBanner')) {
    function haRenderAlertBanner(array $alert): string
    {
        if (function_exists('admRenderAlertBanner')) {
            return admRenderAlertBanner($alert);
        }
        $sev   = strtolower(trim((string)($alert['severity'] ?? 'info')));
        $meta  = haGetAlertSeverityMeta($sev);
        $title = trim((string)($alert['title'] ?? ''));
        $cause = trim((string)($alert['cause'] ?? ''));
        $actLbl = trim((string)($alert['action_label'] ?? ''));
        $actUrl = trim((string)($alert['action_url'] ?? ''));
        $secLbl = trim((string)($alert['secondary_label'] ?? ''));
        $secUrl = trim((string)($alert['secondary_url'] ?? ''));
        $key    = trim((string)($alert['key'] ?? ''));

        if ($title === '') {
            return '';
        }

        $html  = '<div class="ha-alert-item ' . haEscape($meta['cls']) . '"' . ($key !== '' ? ' data-alert-key="' . haEscape($key) . '"' : '') . ' data-alert-severity="' . haEscape($sev) . '">';
        $html .= '<div class="ha-alert-item-ico"><i class="fa-solid ' . haEscape($meta['icon']) . '"></i></div>';
        $html .= '<div class="ha-alert-item-body">';
        $html .= '<div class="ha-alert-item-top">';
        $html .= '<span class="ha-alert-sev-tag">' . haEscape($meta['label']) . '</span>';
        $html .= '<strong class="ha-alert-item-title">' . haEscape($title) . '</strong>';
        $html .= '</div>';
        if ($cause !== '') {
            $html .= '<div class="ha-alert-item-cause">' . haEscape($cause) . '</div>';
        }
        $html .= '</div>';

        if (($actLbl !== '' && $actUrl !== '') || ($secLbl !== '' && $secUrl !== '')) {
            $html .= '<div class="ha-alert-item-actions">';
            if ($actLbl !== '' && $actUrl !== '') {
                $html .= '<a href="' . haEscape($actUrl) . '" class="ha-btn ha-btn--sm ' . haEscape($meta['btn_cls']) . '">' . haEscape($actLbl) . '</a>';
            }
            if ($secLbl !== '' && $secUrl !== '') {
                $html .= '<a href="' . haEscape($secUrl) . '" class="ha-btn ha-btn--sm ha-btn--soft">' . haEscape($secLbl) . '</a>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('haRenderAlertStack')) {
    /**
     * Renders a deduplicated, severity-sorted stack of alerts.
     * [BC163] Delegates to admRenderAlertStack() when available so Hotel Admin,
     * Operator, and Super Admin share unified scope-separated alert rendering.
     */
    function haRenderAlertStack(array $alerts, array $options = []): string
    {
        if (function_exists('admRenderAlertStack')) {
            return admRenderAlertStack($alerts, $options);
        }
        $sorted = haDeduplicateAndSortAlerts($alerts);
        if (empty($sorted)) {
            $okTitle = trim((string)($options['all_clear_title'] ?? ''));
            if ($okTitle === '') {
                return '';
            }
            return '<div class="ha-alert-stack">' . haRenderAlertBanner([
                'key'      => 'all_clear',
                'severity' => 'success',
                'title'    => $okTitle,
                'cause'    => trim((string)($options['all_clear_cause'] ?? '')),
            ]) . '</div>';
        }

        $maxVis  = max(1, (int)($options['max_visible'] ?? 4));
        $heading = trim((string)($options['heading'] ?? ''));
        $visible = array_slice($sorted, 0, $maxVis);
        $hidden  = array_slice($sorted, $maxVis);

        $html = '<div class="ha-alert-stack" role="region" aria-label="Cảnh báo vận hành">';
        if ($heading !== '') {
            $cntCrit = 0; $cntAct = 0; $cntMiss = 0;
            foreach ($sorted as $a) {
                if ($a['severity'] === 'critical') $cntCrit++;
                elseif ($a['severity'] === 'action') $cntAct++;
                elseif ($a['severity'] === 'missing_data') $cntMiss++;
            }
            $html .= '<div class="ha-alert-stack-head">';
            $html .= '<span class="ha-alert-stack-title"><i class="fa-solid fa-shield-halved"></i> ' . haEscape($heading) . ' (' . count($sorted) . ')</span>';
            $html .= '<div class="ha-alert-stack-pills">';
            if ($cntCrit > 0) $html .= '<span class="ha-badge ha-badge--red">' . $cntCrit . ' khẩn cấp</span>';
            if ($cntAct > 0)  $html .= '<span class="ha-badge ha-badge--amber">' . $cntAct . ' cần xử lý</span>';
            if ($cntMiss > 0) $html .= '<span class="ha-badge ha-badge--slate">' . $cntMiss . ' thiếu dữ liệu</span>';
            $html .= '</div></div>';
        }

        foreach ($visible as $a) {
            $html .= haRenderAlertBanner($a);
        }

        if (!empty($hidden)) {
            $html .= '<details class="ha-alert-more">';
            $html .= '<summary><i class="fa-solid fa-chevron-down"></i> Xem thêm ' . count($hidden) . ' cảnh báo / thông báo khác</summary>';
            $html .= '<div class="ha-alert-more-list">';
            foreach ($hidden as $a) {
                $html .= haRenderAlertBanner($a);
            }
            $html .= '</div></details>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('boGetCalendarHealthDiagnostics')) {
    /**
     * [BC162] Read-only Calendar-Health Diagnostic Engine for active public bookable rooms.
     * Evaluates all 7 operational calendar health signals cleanly with injectable reference_date:
     *   (a) Pricing horizon < 30 days remaining
     *   (b) Inventory horizon < 30 days remaining
     *   (c) Future dates with valid stock but missing explicit active price
     *   (d) Future dates with active price but missing valid stock
     *   (e) Active future stop-sell days (Dung_Ban = 1)
     *   (f) Invalid price rows (Gia_Moi_Dem <= 0 OR Gia_Khuyen_Mai <= 0 OR Gia_Khuyen_Mai >= Gia_Moi_Dem)
     *   (g) Pricing vs Inventory horizon mismatch
     */
    function boGetCalendarHealthDiagnostics(PDO $db, array $hotelIds, array $options = []): array
    {
        $cleanHids = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
        $rawRef    = isset($options['reference_date']) ? trim((string)$options['reference_date']) : '';
        $refDate   = ($rawRef !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawRef) && ($dtChk = DateTimeImmutable::createFromFormat('!Y-m-d', $rawRef)) && $dtChk->format('Y-m-d') === $rawRef)
            ? $rawRef
            : (function_exists('boToday') ? (string)boToday() : date('Y-m-d'));

        $expiryThreshold = max(1, min(90, (int)($options['expiry_threshold_days'] ?? 30)));
        $scanHorizonDays = max(30, min(365, (int)($options['scan_horizon_days'] ?? 365)));
        $dtRef           = DateTimeImmutable::createFromFormat('!Y-m-d', $refDate);
        $scanEnd         = $dtRef ? $dtRef->modify('+' . ($scanHorizonDays - 1) . ' days')->format('Y-m-d') : date('Y-m-d', strtotime($refDate . ' +364 days'));
        $nearEnd         = $dtRef ? $dtRef->modify('+13 days')->format('Y-m-d') : date('Y-m-d', strtotime($refDate . ' +13 days'));

        $diag = [
            'reference_date'              => $refDate,
            'scan_end_date'               => $scanEnd,
            'expiry_threshold_days'       => $expiryThreshold,
            'active_public_room_count'    => 0,
            'min_pricing_remaining_days'  => null,
            'min_inventory_remaining_days'=> null,
            'max_pricing_date'            => null,
            'max_inventory_date'          => null,
            'pricing_expiring_rooms'      => [],
            'inventory_expiring_rooms'    => [],
            'stock_missing_price_slots'   => 0,
            'stock_missing_any_price'     => 0,
            'stock_missing_price_range'   => [null, null],
            'price_missing_stock_slots'   => 0,
            'price_missing_stock_near14'  => 0,
            'price_missing_stock_range'   => [null, null],
            'active_stop_sell_slots'      => 0,
            'active_stop_sell_range'      => [null, null],
            'active_stop_sell_rooms'      => [],
            'invalid_price_rows'          => 0,
            'invalid_price_room_ids'      => [],
            'horizon_mismatch_rooms'      => [],
            'max_horizon_mismatch_days'   => 0,
            'shorter_side'                => null,
            'per_room'                    => [],
        ];

        if (empty($cleanHids)) {
            return $diag;
        }

        $phH = implode(',', array_fill(0, count($cleanHids), '?'));
        $stRooms = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.So_Luong_Phong,
                   k.Ten_Khach_San
            FROM   LOAI_PHONG lp
            JOIN   KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE  k.Ma_Khach_San IN ({$phH})
              AND  k.Trang_Thai = 'active'
              AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND  lp.Trang_Thai = 'active'
            ORDER  BY k.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
        ");
        $stRooms->execute($cleanHids);
        $rooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rooms)) {
            return $diag;
        }

        $diag['active_public_room_count'] = count($rooms);
        $roomIds = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $rooms);
        $roomMap = [];
        foreach ($rooms as $r) {
            $roomMap[(int)$r['Ma_Loai_Phong']] = $r;
        }
        $inR = implode(',', $roomIds);

        // 1. Max valid pricing date & whether room has any valid base rate <= refDate
        $priceMaxByRoom = [];
        $hasBaseByRoom  = [];
        $stPriceMeta = $db->prepare("
            SELECT gp.Ma_Loai_Phong,
                   MAX(gp.Ngay_Ap_Dung) AS max_d,
                   MAX(CASE WHEN gp.Ngay_Ap_Dung <= :ref_d THEN gp.Ngay_Ap_Dung ELSE NULL END) AS max_base_d
            FROM   GIA_PHONG gp
            WHERE  gp.Ma_Loai_Phong IN ({$inR})
              AND  gp.Trang_Thai = 'active'
              AND  gp.Gia_Moi_Dem > 0
              AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
            GROUP  BY gp.Ma_Loai_Phong
        ");
        $stPriceMeta->execute([':ref_d' => $refDate]);
        foreach ($stPriceMeta->fetchAll(PDO::FETCH_ASSOC) as $pm) {
            $rid = (int)$pm['Ma_Loai_Phong'];
            $priceMaxByRoom[$rid] = !empty($pm['max_d']) ? (string)$pm['max_d'] : null;
            $hasBaseByRoom[$rid]  = !empty($pm['max_base_d']);
        }

        // 2. Max valid inventory date per room
        $stockMaxByRoom = [];
        $stStockMeta = $db->query("
            SELECT pt.Ma_Loai_Phong, MAX(pt.Ngay_Luu_Tru) AS max_d
            FROM   PHONG_TON pt
            WHERE  pt.Ma_Loai_Phong IN ({$inR})
              AND  COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
            GROUP  BY pt.Ma_Loai_Phong
        ");
        foreach ($stStockMeta->fetchAll(PDO::FETCH_ASSOC) as $sm) {
            $stockMaxByRoom[(int)$sm['Ma_Loai_Phong']] = !empty($sm['max_d']) ? (string)$sm['max_d'] : null;
        }

        // 3. Per-room remaining horizon & mismatch calculation
        $calcRemDays = static function (?string $maxD) use ($refDate, $dtRef): int {
            if ($maxD === null || $maxD < $refDate || !$dtRef) {
                return 0;
            }
            $dtMax = DateTimeImmutable::createFromFormat('!Y-m-d', $maxD);
            if (!$dtMax) {
                return 0;
            }
            return (int)$dtRef->diff($dtMax)->days + 1;
        };

        $shorterPriceCnt = 0;
        $shorterStockCnt = 0;
        foreach ($rooms as $r) {
            $rid = (int)$r['Ma_Loai_Phong'];
            $pMax = $priceMaxByRoom[$rid] ?? null;
            $sMax = $stockMaxByRoom[$rid] ?? null;
            $pRem = $calcRemDays($pMax);
            $sRem = $calcRemDays($sMax);

            if ($diag['min_pricing_remaining_days'] === null || $pRem < $diag['min_pricing_remaining_days']) {
                $diag['min_pricing_remaining_days'] = $pRem;
            }
            if ($diag['min_inventory_remaining_days'] === null || $sRem < $diag['min_inventory_remaining_days']) {
                $diag['min_inventory_remaining_days'] = $sRem;
            }
            if ($pMax !== null && ($diag['max_pricing_date'] === null || $pMax > $diag['max_pricing_date'])) {
                $diag['max_pricing_date'] = $pMax;
            }
            if ($sMax !== null && ($diag['max_inventory_date'] === null || $sMax > $diag['max_inventory_date'])) {
                $diag['max_inventory_date'] = $sMax;
            }

            if ($pRem < $expiryThreshold) {
                $diag['pricing_expiring_rooms'][] = [
                    'room_type_id'   => $rid,
                    'hotel_id'       => (int)$r['Ma_Khach_San'],
                    'room_name'      => (string)$r['Ten_Loai_Phong'],
                    'hotel_name'     => (string)$r['Ten_Khach_San'],
                    'max_date'       => $pMax,
                    'remaining_days' => $pRem,
                ];
            }
            if ($sRem < $expiryThreshold) {
                $diag['inventory_expiring_rooms'][] = [
                    'room_type_id'   => $rid,
                    'hotel_id'       => (int)$r['Ma_Khach_San'],
                    'room_name'      => (string)$r['Ten_Loai_Phong'],
                    'hotel_name'     => (string)$r['Ten_Khach_San'],
                    'max_date'       => $sMax,
                    'remaining_days' => $sRem,
                ];
            }

            $mismatchDays = 0;
            $shorterSide  = null;
            if ($pMax !== $sMax) {
                if ($pMax === null || $sMax === null) {
                    $mismatchDays = max($pRem, $sRem, 1);
                    $shorterSide  = ($pMax === null) ? 'pricing' : 'inventory';
                } else {
                    $dtP = DateTimeImmutable::createFromFormat('!Y-m-d', $pMax);
                    $dtS = DateTimeImmutable::createFromFormat('!Y-m-d', $sMax);
                    if ($dtP && $dtS) {
                        $mismatchDays = (int)$dtP->diff($dtS)->days;
                        $shorterSide  = ($pMax < $sMax) ? 'pricing' : 'inventory';
                    }
                }
                if ($mismatchDays > 0) {
                    if ($shorterSide === 'pricing') {
                        $shorterPriceCnt++;
                    } else {
                        $shorterStockCnt++;
                    }
                    if ($mismatchDays > $diag['max_horizon_mismatch_days']) {
                        $diag['max_horizon_mismatch_days'] = $mismatchDays;
                    }
                    $diag['horizon_mismatch_rooms'][] = [
                        'room_type_id'       => $rid,
                        'hotel_id'           => (int)$r['Ma_Khach_San'],
                        'room_name'          => (string)$r['Ten_Loai_Phong'],
                        'max_pricing_date'   => $pMax,
                        'max_inventory_date' => $sMax,
                        'diff_days'          => $mismatchDays,
                        'shorter_side'       => $shorterSide,
                    ];
                }
            }

            $diag['per_room'][$rid] = [
                'room_type_id'             => $rid,
                'hotel_id'                 => (int)$r['Ma_Khach_San'],
                'room_name'                => (string)$r['Ten_Loai_Phong'],
                'hotel_name'               => (string)$r['Ten_Khach_San'],
                'max_pricing_date'         => $pMax,
                'pricing_remaining_days'   => $pRem,
                'max_inventory_date'       => $sMax,
                'inventory_remaining_days' => $sRem,
                'horizon_diff_days'        => $mismatchDays,
            ];
        }
        if ($shorterPriceCnt > 0 || $shorterStockCnt > 0) {
            $diag['shorter_side'] = ($shorterStockCnt > $shorterPriceCnt) ? 'inventory' : 'pricing';
        }

        // 4. (c) Dates with valid stock in [refDate, scanEnd] but missing explicit active non-legacy price
        $stStockNoPrice = $db->prepare("
            SELECT pt.Ma_Loai_Phong,
                   COUNT(*) AS cnt,
                   MIN(pt.Ngay_Luu_Tru) AS min_d,
                   MAX(pt.Ngay_Luu_Tru) AS max_d
            FROM   PHONG_TON pt
            WHERE  pt.Ma_Loai_Phong IN ({$inR})
              AND  pt.Ngay_Luu_Tru BETWEEN :sd AND :ed
              AND  COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              AND  NOT EXISTS (
                  SELECT 1
                  FROM   GIA_PHONG gp
                  WHERE  gp.Ma_Loai_Phong = pt.Ma_Loai_Phong
                    AND  gp.Ngay_Ap_Dung  = pt.Ngay_Luu_Tru
                    AND  gp.Trang_Thai    = 'active'
                    AND  gp.Gia_Moi_Dem   > 0
                    AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              )
            GROUP  BY pt.Ma_Loai_Phong
        ");
        $stStockNoPrice->execute([':sd' => $refDate, ':ed' => $scanEnd]);
        $snpMin = null;
        $snpMax = null;
        foreach ($stStockNoPrice->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rid = (int)$r['Ma_Loai_Phong'];
            $cnt = (int)$r['cnt'];
            $diag['stock_missing_price_slots'] += $cnt;
            if (empty($hasBaseByRoom[$rid])) {
                $diag['stock_missing_any_price'] += $cnt;
            }
            if (!empty($r['min_d']) && ($snpMin === null || $r['min_d'] < $snpMin)) {
                $snpMin = (string)$r['min_d'];
            }
            if (!empty($r['max_d']) && ($snpMax === null || $r['max_d'] > $snpMax)) {
                $snpMax = (string)$r['max_d'];
            }
        }
        $diag['stock_missing_price_range'] = [$snpMin, $snpMax];

        // 5. (d) Dates with valid active price in [refDate, scanEnd] but missing valid non-legacy stock
        $stPriceNoStock = $db->prepare("
            SELECT gp.Ma_Loai_Phong,
                   COUNT(*) AS cnt,
                   SUM(CASE WHEN gp.Ngay_Ap_Dung <= :near_ed THEN 1 ELSE 0 END) AS near_cnt,
                   MIN(gp.Ngay_Ap_Dung) AS min_d,
                   MAX(gp.Ngay_Ap_Dung) AS max_d
            FROM   GIA_PHONG gp
            WHERE  gp.Ma_Loai_Phong IN ({$inR})
              AND  gp.Ngay_Ap_Dung BETWEEN :sd AND :ed
              AND  gp.Trang_Thai  = 'active'
              AND  gp.Gia_Moi_Dem > 0
              AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              AND  NOT EXISTS (
                  SELECT 1
                  FROM   PHONG_TON pt
                  WHERE  pt.Ma_Loai_Phong = gp.Ma_Loai_Phong
                    AND  pt.Ngay_Luu_Tru  = gp.Ngay_Ap_Dung
                    AND  COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              )
            GROUP  BY gp.Ma_Loai_Phong
        ");
        $stPriceNoStock->execute([':sd' => $refDate, ':ed' => $scanEnd, ':near_ed' => $nearEnd]);
        $pnsMin = null;
        $pnsMax = null;
        foreach ($stPriceNoStock->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $diag['price_missing_stock_slots']  += (int)$r['cnt'];
            $diag['price_missing_stock_near14'] += (int)($r['near_cnt'] ?? 0);
            if (!empty($r['min_d']) && ($pnsMin === null || $r['min_d'] < $pnsMin)) {
                $pnsMin = (string)$r['min_d'];
            }
            if (!empty($r['max_d']) && ($pnsMax === null || $r['max_d'] > $pnsMax)) {
                $pnsMax = (string)$r['max_d'];
            }
        }
        $diag['price_missing_stock_range'] = [$pnsMin, $pnsMax];

        // 6. (e) Active future stop-sell days (Dung_Ban = 1 in [refDate, scanEnd])
        $stStop = $db->prepare("
            SELECT pt.Ma_Loai_Phong,
                   COUNT(*) AS cnt,
                   MIN(pt.Ngay_Luu_Tru) AS min_d,
                   MAX(pt.Ngay_Luu_Tru) AS max_d
            FROM   PHONG_TON pt
            WHERE  pt.Ma_Loai_Phong IN ({$inR})
              AND  pt.Ngay_Luu_Tru BETWEEN :sd AND :ed
              AND  COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              AND  pt.Dung_Ban = 1
            GROUP  BY pt.Ma_Loai_Phong
        ");
        $stStop->execute([':sd' => $refDate, ':ed' => $scanEnd]);
        $ssMin = null;
        $ssMax = null;
        foreach ($stStop->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rid = (int)$r['Ma_Loai_Phong'];
            $diag['active_stop_sell_slots'] += (int)$r['cnt'];
            $diag['active_stop_sell_rooms'][] = $roomMap[$rid]['Ten_Loai_Phong'] ?? ('LP #' . $rid);
            if (!empty($r['min_d']) && ($ssMin === null || $r['min_d'] < $ssMin)) {
                $ssMin = (string)$r['min_d'];
            }
            if (!empty($r['max_d']) && ($ssMax === null || $r['max_d'] > $ssMax)) {
                $ssMax = (string)$r['max_d'];
            }
        }
        $diag['active_stop_sell_range'] = [$ssMin, $ssMax];

        // 7. (f) Invalid active price rows (Gia_Moi_Dem <= 0 OR Gia_Khuyen_Mai <= 0 OR Gia_Khuyen_Mai >= Gia_Moi_Dem)
        $stInvPrice = $db->query("
            SELECT gp.Ma_Loai_Phong, COUNT(*) AS cnt
            FROM   GIA_PHONG gp
            WHERE  gp.Ma_Loai_Phong IN ({$inR})
              AND  gp.Trang_Thai = 'active'
              AND  COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
              AND  (
                  gp.Gia_Moi_Dem <= 0
                  OR (gp.Gia_Khuyen_Mai IS NOT NULL AND (gp.Gia_Khuyen_Mai <= 0 OR gp.Gia_Khuyen_Mai >= gp.Gia_Moi_Dem))
              )
            GROUP  BY gp.Ma_Loai_Phong
        ");
        foreach ($stInvPrice->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $diag['invalid_price_rows']     += (int)$r['cnt'];
            $diag['invalid_price_room_ids'][] = (int)$r['Ma_Loai_Phong'];
        }

        return $diag;
    }
}

if (!function_exists('boBuildCalendarHealthAlerts')) {
    /**
     * [BC162] Converts boGetCalendarHealthDiagnostics() output into standardized 4-tier alerts
     * linking directly to /admin/gia-phong/ & /admin/ton-phong/ (NEVER called for Operator!).
     *
     * @param string $keyPrefix 'calendar.' (Hotel Admin) | 'sys.calendar.' (Super Admin)
     */
    function boBuildCalendarHealthAlerts(PDO $db, array $hotelIds, array $options = []): array
    {
        $diag = boGetCalendarHealthDiagnostics($db, $hotelIds, $options);
        if ((int)$diag['active_public_room_count'] <= 0) {
            return [];
        }

        $baseUrl    = defined('BASE_URL') ? BASE_URL : '/';
        $keyPrefix  = (string)($options['key_prefix'] ?? 'calendar.');
        $selectedId = max(0, (int)($options['selected_hotel_id'] ?? 0));
        $hQuery     = $selectedId > 0 ? ('?hotel_id=' . $selectedId) : '';
        $priceUrl   = $baseUrl . 'admin/gia-phong/' . $hQuery;
        $stockUrl   = $baseUrl . 'admin/ton-phong/' . $hQuery;
        $priceRoll  = $priceUrl . '#rollingCalendarSection';
        $stockRoll  = $stockUrl . '#rollingCalendarSection';
        $fmtD       = static fn(?string $d): string => $d ? haFormatDate($d) : 'chưa thiết lập';
        $alerts     = [];

        // (f) Invalid price (Gia_Moi_Dem <= 0 or promo >= listed) -> CRITICAL
        if ((int)$diag['invalid_price_rows'] > 0) {
            $alerts[] = [
                'key'          => $keyPrefix . 'invalid_price',
                'severity'     => 'critical',
                'category'     => 'pricing',
                'title'        => 'Phát hiện ' . (int)$diag['invalid_price_rows'] . ' bản ghi giá phòng không hợp lệ (≤ 0 ₫ hoặc khuyến mãi ≥ niêm yết)',
                'cause'        => 'Các dòng giá sai quy tắc trên hạng phòng công khai (#' . implode(', #', $diag['invalid_price_room_ids']) . ') có thể gây sai lệch hiển thị hoặc chặn đặt phòng.',
                'count'        => (int)$diag['invalid_price_rows'],
                'action_label' => 'Sửa giá bất thường',
                'action_url'   => $priceUrl,
                'hotel_ids'    => $hotelIds,
            ];
        }

        // (a) Pricing horizon < 30 days remaining
        if (!empty($diag['pricing_expiring_rooms'])) {
            $cntR   = count($diag['pricing_expiring_rooms']);
            $minRem = (int)($diag['min_pricing_remaining_days'] ?? 0);
            $sev    = ($minRem <= 7) ? 'critical' : 'action';
            $alerts[] = [
                'key'          => $keyPrefix . 'pricing_horizon_expiring',
                'severity'     => $sev,
                'category'     => 'pricing',
                'title'        => 'Cửa sổ lịch giá tương lai còn dưới ' . (int)$diag['expiry_threshold_days'] . ' ngày (' . $cntR . '/' . (int)$diag['active_public_room_count'] . ' hạng phòng, tối thiểu còn ' . $minRem . ' ngày)',
                'cause'        => 'Lịch giá chi tiết xa nhất đến ' . $fmtD($diag['max_pricing_date']) . ' (tính từ ' . $fmtD($diag['reference_date']) . '). Cần chạy gia hạn cửa sổ lịch giá 90 / 180 / 365 ngày để duy trì đặt phòng liên tục.',
                'count'        => $cntR,
                'action_label' => 'Gia hạn lịch giá',
                'action_url'   => $priceRoll,
                'hotel_ids'    => $hotelIds,
            ];
        }

        // (b) Inventory horizon < 30 days remaining
        if (!empty($diag['inventory_expiring_rooms'])) {
            $cntR   = count($diag['inventory_expiring_rooms']);
            $minRem = (int)($diag['min_inventory_remaining_days'] ?? 0);
            $sev    = ($minRem <= 7) ? 'critical' : 'action';
            $alerts[] = [
                'key'          => $keyPrefix . 'inventory_horizon_expiring',
                'severity'     => $sev,
                'category'     => 'inventory',
                'title'        => 'Cửa sổ lịch tồn phòng tương lai còn dưới ' . (int)$diag['expiry_threshold_days'] . ' ngày (' . $cntR . '/' . (int)$diag['active_public_room_count'] . ' hạng phòng, tối thiểu còn ' . $minRem . ' ngày)',
                'cause'        => 'Lịch tồn phòng xa nhất đến ' . $fmtD($diag['max_inventory_date']) . ' (tính từ ' . $fmtD($diag['reference_date']) . '). Thiếu dữ liệu lịch tồn phòng sẽ tự động chặn đặt trực tuyến sau mốc hết hạn.',
                'count'        => $cntR,
                'action_label' => 'Gia hạn tồn phòng',
                'action_url'   => $stockRoll,
                'hotel_ids'    => $hotelIds,
            ];
        }

        // (c) Future dates with valid stock but missing explicit active price
        if ((int)$diag['stock_missing_price_slots'] > 0) {
            $hardCnt = (int)$diag['stock_missing_any_price'];
            $rng     = haFormatDateRange($diag['stock_missing_price_range'][0], $diag['stock_missing_price_range'][1]);
            $alerts[] = [
                'key'          => $keyPrefix . 'stock_missing_price',
                'severity'     => $hardCnt > 0 ? 'critical' : 'missing_data',
                'category'     => 'pricing',
                'title'        => 'Có ' . (int)$diag['stock_missing_price_slots'] . ' ngày tương lai đã có tồn phòng nhưng thiếu lịch giá riêng (' . $rng . ')',
                'cause'        => $hardCnt > 0
                    ? ('Trong đó ' . $hardCnt . ' ngày không có cả giá nền hợp lệ nên khách không thể đặt trực tuyến dù còn phòng trống.')
                    : 'Các ngày này đã mở tồn kho trên lịch tồn phòng nhưng chưa có biểu giá tương ứng trên lịch giá phòng (đang phải kế thừa giá cũ). Nên gia hạn cửa sổ giá cho đồng bộ.',
                'count'        => (int)$diag['stock_missing_price_slots'],
                'action_label' => 'Đồng bộ giá phòng',
                'action_url'   => $priceRoll,
                'secondary_label' => 'Xem tồn phòng',
                'secondary_url'   => $stockUrl,
                'hotel_ids'    => $hotelIds,
            ];
        }

        // (d) Future dates with active price but missing valid stock
        if ((int)$diag['price_missing_stock_slots'] > 0) {
            $near14 = (int)$diag['price_missing_stock_near14'];
            $rng    = haFormatDateRange($diag['price_missing_stock_range'][0], $diag['price_missing_stock_range'][1]);
            $alerts[] = [
                'key'          => $keyPrefix . 'price_missing_stock',
                'severity'     => $near14 > 0 ? 'critical' : 'missing_data',
                'category'     => 'inventory',
                'title'        => 'Có ' . (int)$diag['price_missing_stock_slots'] . ' ngày tương lai đã có giá bán nhưng thiếu lịch tồn phòng (' . $rng . ')',
                'cause'        => 'Khách hàng không thể đặt phòng trực tuyến cho các ngày thiếu dữ liệu trên lịch tồn phòng kể cả khi đã thiết lập giá bán.',
                'count'        => (int)$diag['price_missing_stock_slots'],
                'action_label' => 'Đồng bộ tồn phòng',
                'action_url'   => $stockRoll,
                'secondary_label' => 'Xem giá phòng',
                'secondary_url'   => $priceUrl,
                'hotel_ids'    => $hotelIds,
            ];
        }

        // (e) Active future stop-sell days (Dung_Ban = 1 across 365-day window)
        if ((int)$diag['active_stop_sell_slots'] > 0) {
            $rng = haFormatDateRange($diag['active_stop_sell_range'][0], $diag['active_stop_sell_range'][1]);
            $roomsPreview = implode(', ', array_slice(array_values(array_unique($diag['active_stop_sell_rooms'])), 0, 3));
            $alerts[] = [
                'key'          => $keyPrefix . 'active_stop_sell',
                'severity'     => 'action',
                'category'     => 'inventory',
                'title'        => 'Có ' . (int)$diag['active_stop_sell_slots'] . ' ngày tương lai đang bật chế độ Dừng bán',
                'cause'        => 'Phạm vi: ' . $roomsPreview . ' (' . $rng . '). Khách hàng bị khóa đặt trực tuyến ở các đêm dừng bán; rà soát mở lại nếu không còn bảo trì/đóng phòng.',
                'count'        => (int)$diag['active_stop_sell_slots'],
                'action_label' => 'Mở lịch tồn phòng',
                'action_url'   => $stockUrl,
                'hotel_ids'    => $hotelIds,
            ];
        }

        // (g) Horizon mismatch between GIA_PHONG and PHONG_TON
        if (!empty($diag['horizon_mismatch_rooms'])) {
            $cntM      = count($diag['horizon_mismatch_rooms']);
            $maxDiff   = (int)$diag['max_horizon_mismatch_days'];
            $shortSide = (string)($diag['shorter_side'] ?? 'pricing');
            $alerts[] = [
                'key'             => $keyPrefix . 'horizon_mismatch',
                'severity'        => $maxDiff >= 30 ? 'action' : 'missing_data',
                'category'        => $shortSide === 'inventory' ? 'inventory' : 'pricing',
                'title'           => 'Lệch chân trời lịch Giá phòng & Tồn phòng (' . $cntM . ' hạng phòng, chênh tối đa ' . $maxDiff . ' ngày)',
                'cause'           => 'Lịch giá xa nhất: ' . $fmtD($diag['max_pricing_date']) . ' · Lịch tồn xa nhất: ' . $fmtD($diag['max_inventory_date']) . '. Nên mở rộng đồng bộ cả 2 lịch về cùng cửa sổ 365 ngày.',
                'count'           => $cntM,
                'action_label'    => $shortSide === 'inventory' ? 'Gia hạn tồn phòng' : 'Gia hạn lịch giá',
                'action_url'      => $shortSide === 'inventory' ? $stockRoll : $priceRoll,
                'secondary_label' => $shortSide === 'inventory' ? 'Mở lịch giá' : 'Mở lịch tồn',
                'secondary_url'   => $shortSide === 'inventory' ? $priceUrl : $stockUrl,
                'hotel_ids'       => $hotelIds,
            ];
        }

        foreach ($alerts as &$ca) {
            $ca['alert_scope']       = 'operational';
            $ca['alert_scope_label'] = 'Vận hành hiện tại';
            $ca['role_permission']   = 'Quản trị KS · Admin Tổng';
            if (empty($ca['record_summary'])) {
                $ca['record_summary'] = count($hotelIds) . ' khách sạn công khai · ' . (int)$diag['active_public_room_count'] . ' hạng phòng';
            }
            if (empty($ca['expected_outcome'])) {
                $ca['expected_outcome'] = 'Cập nhật / gia hạn đồng bộ lịch giá và tồn phòng sẽ tự động gỡ cảnh báo.';
            }
        }
        unset($ca);

        return $alerts;
    }
}

if (!function_exists('haCollectDashboardAlerts')) {
    /**
     * Dynamically aggregates and deduplicates Hotel Admin Dashboard alerts across:
     *   1) Booking lifecycle (overdue holds / pending / arrivals) via Agent 03 hook or SQL fallback
     *   2) Pricing 14-day coverage (3-state explicit / inherited / hard-missing) via Agent 01 hook or SQL fallback
     *   3) Inventory 14-day coverage (missing / stopped / out-of-stock) via Agent 02 hook or SQL fallback
     *   4) [BC162] 365-day Calendar-Health & <30d Expiry Alerts (a..g)
     *   5) Finance / Commission / Contracts via Agent 04 hook or SQL fallback
     *
     * Never hardcodes or hides valid operational warnings.
     */
    function haCollectDashboardAlerts(PDO $db, array $scopeHotelIds, int $selectedHotelId = 0, ?string $referenceDate = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $scopeHotelIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $idsSql = implode(',', $ids);
        $hQuery = $selectedHotelId > 0 ? ('?hotel_id=' . $selectedHotelId) : '';
        $alerts = [];

        // Safely load peer helper modules if present (inventory-functions first for getInclusiveDateRange)
        $incDir = __DIR__;
        foreach (['inventory-functions.php', 'price-functions.php', 'booking-management-functions.php', 'payment-functions.php'] as $incFile) {
            $full = $incDir . '/' . $incFile;
            if (is_file($full)) {
                require_once $full;
            }
        }

        // ── 1. Booking Lifecycle Alerts (Agent 03 hook or SQL fallback) ──────
        try {
            if (function_exists('getHotelBookingAlertsSummary')) {
                $bkSum = getHotelBookingAlertsSummary($db, $ids);
                if (!empty($bkSum['alerts']) && is_array($bkSum['alerts'])) {
                    foreach ($bkSum['alerts'] as $a) {
                        $alerts[] = $a;
                    }
                }
            } else {
                $overdueUnpaid = (int)$db->query("
                    SELECT COUNT(*) FROM DATPHONG
                    WHERE Ma_Khach_San IN ($idsSql)
                      AND Trang_Thai_Dat_Phong = 'cho_xac_nhan'
                      AND Trang_Thai_Thanh_Toan = 'chua_thanh_toan'
                      AND (
                          (Thoi_Han_Giu_Cho IS NOT NULL AND Thoi_Han_Giu_Cho < NOW() AND COALESCE(Da_Giai_Phong_Giu_Cho,0) = 0)
                          OR Ngay_Tra_Phong < CURDATE()
                      )
                ")->fetchColumn();
                if ($overdueUnpaid > 0) {
                    $alerts[] = [
                        'key'          => 'booking.overdue_unpaid',
                        'severity'     => 'critical',
                        'category'     => 'booking',
                        'title'        => 'Có ' . $overdueUnpaid . ' đơn chưa thanh toán đã quá hạn giữ chỗ / quá ngày lưu trú',
                        'cause'        => 'Đơn chưa thanh toán đã hết hạn giữ chỗ nhưng vẫn ở trạng thái Chờ xác nhận. Cần rà soát giải phóng tồn phòng hoặc từ chối đơn.',
                        'count'        => $overdueUnpaid,
                        'action_label' => 'Xử lý đơn quá hạn',
                        'action_url'   => BASE_URL . 'admin/dat-phong/?status=cho_xac_nhan' . ($selectedHotelId > 0 ? '&hotel_id=' . $selectedHotelId : ''),
                    ];
                }
                $overduePaidPending = (int)$db->query("
                    SELECT COUNT(*) FROM DATPHONG
                    WHERE Ma_Khach_San IN ($idsSql)
                      AND Trang_Thai_Dat_Phong = 'cho_xac_nhan'
                      AND Trang_Thai_Thanh_Toan IN ('dat_coc','da_thanh_toan')
                      AND Ngay_Tra_Phong < CURDATE()
                ")->fetchColumn();
                if ($overduePaidPending > 0) {
                    $alerts[] = [
                        'key'          => 'booking.overdue_paid_pending',
                        'severity'     => 'action',
                        'category'     => 'booking',
                        'title'        => 'Có ' . $overduePaidPending . ' đơn đã cọc/thanh toán bị quá ngày trả phòng nhưng chưa xác nhận',
                        'cause'        => 'Đơn đã phát sinh thanh toán cần đối soát hủy/hoàn tiền với bộ phận Vận hành, không tự ý xác nhận muộn.',
                        'count'        => $overduePaidPending,
                        'action_label' => 'Kiểm tra đơn',
                        'action_url'   => BASE_URL . 'admin/dat-phong/?status=cho_xac_nhan' . ($selectedHotelId > 0 ? '&hotel_id=' . $selectedHotelId : ''),
                    ];
                }
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        // ── 2. Pricing 14-Day Coverage Alerts (Agent 01 hook or SQL fallback) ─
        try {
            if (function_exists('getHotelPricingCoverageSummary')) {
                $pSum = getHotelPricingCoverageSummary($db, $ids, 14, $referenceDate);
                if (!empty($pSum['alerts']) && is_array($pSum['alerts'])) {
                    foreach ($pSum['alerts'] as $a) {
                        $alerts[] = $a;
                    }
                } else {
                    $hardMiss = (int)($pSum['hard_missing_slots'] ?? 0);
                    $inherited = (int)($pSum['inherited_slots'] ?? 0);
                    $maxExp = !empty($pSum['max_explicit_date']) ? haFormatDate((string)$pSum['max_explicit_date']) : 'chưa thiết lập';
                    $actUrl = (string)($pSum['action_url'] ?? (BASE_URL . 'admin/gia-phong/' . $hQuery));
                    if ($hardMiss > 0) {
                        $alerts[] = [
                            'key'          => 'pricing.hard_missing_14d',
                            'severity'     => 'critical',
                            'category'     => 'pricing',
                            'title'        => 'Có ' . $hardMiss . ' ô ngày hoàn toàn chưa có giá bán (khách không thể đặt)',
                            'cause'        => 'Các hạng phòng đang mở bán chưa có bất kỳ mức giá hiệu lực nào trong 14 ngày tới.',
                            'count'        => $hardMiss,
                            'action_label' => 'Thiết lập giá ngay',
                            'action_url'   => $actUrl,
                        ];
                    }
                    if ($inherited > 0) {
                        $alerts[] = [
                            'key'          => 'pricing.inherited_14d',
                            'severity'     => 'missing_data',
                            'category'     => 'pricing',
                            'title'        => 'Có ' . $inherited . ' ô ngày trong 14 ngày tới chưa có giá riêng (đang kế thừa giá cũ)',
                            'cause'        => 'Lịch giá chính thức gần nhất kết thúc vào ' . $maxExp . '. Hệ thống tạm kế thừa giá gần nhất cho khách đặt; nên cập nhật lịch giá 30–90 ngày.',
                            'count'        => $inherited,
                            'action_label' => 'Cập nhật lịch giá',
                            'action_url'   => $actUrl,
                        ];
                    }
                }
            } else {
                $activeLpIds = $db->query("
                    SELECT lp.Ma_Loai_Phong
                    FROM LOAI_PHONG lp
                    JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
                    WHERE lp.Ma_Khach_San IN ($idsSql)
                      AND lp.Trang_Thai = 'active'
                      AND k.Trang_Thai = 'active'
                      AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                ")->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($activeLpIds)) {
                    $lpSql = implode(',', array_map('intval', $activeLpIds));
                    $totalSlots = count($activeLpIds) * 14;
                    $dStart = date('Y-m-d');
                    $dEnd   = date('Y-m-d', strtotime('+13 days'));
                    $pricedSlots = (int)$db->query("
                        SELECT COUNT(DISTINCT CONCAT(Ma_Loai_Phong, '_', Ngay_Ap_Dung))
                        FROM GIA_PHONG
                        WHERE Ma_Loai_Phong IN ($lpSql)
                          AND Ngay_Ap_Dung BETWEEN '$dStart' AND '$dEnd'
                          AND Trang_Thai = 'active'
                    ")->fetchColumn();
                    $missingPrice = max(0, $totalSlots - $pricedSlots);
                    if ($missingPrice > 0) {
                        $maxD = $db->query("SELECT MAX(Ngay_Ap_Dung) FROM GIA_PHONG WHERE Ma_Loai_Phong IN ($lpSql) AND Trang_Thai = 'active'")->fetchColumn();
                        $maxTxt = $maxD ? haFormatDate((string)$maxD) : 'chưa có';
                        $alerts[] = [
                            'key'          => 'pricing.missing_14d',
                            'severity'     => 'missing_data',
                            'category'     => 'pricing',
                            'title'        => 'Thiếu ' . $missingPrice . ' ô lịch giá riêng trong 14 ngày tới',
                            'cause'        => 'Dữ liệu lịch giá của ' . count($activeLpIds) . ' hạng phòng đang mở bán hiện chỉ mới thiết lập đến ngày ' . $maxTxt . '. Nên bổ sung lịch giá 30–90 ngày.',
                            'count'        => $missingPrice,
                            'action_label' => 'Cập nhật giá phòng',
                            'action_url'   => BASE_URL . 'admin/gia-phong/' . $hQuery,
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        // ── 3. Inventory 14-Day Alerts (Agent 02 hook or SQL fallback) ───────
        try {
            if (function_exists('getHotelInventoryAlertsSummary')) {
                $invSum = getHotelInventoryAlertsSummary($db, $ids, 14, $referenceDate);
                if (!empty($invSum['alerts']) && is_array($invSum['alerts'])) {
                    foreach ($invSum['alerts'] as $a) {
                        $alerts[] = $a;
                    }
                }
            } else {
                $activeLpIds = $db->query("
                    SELECT lp.Ma_Loai_Phong
                    FROM LOAI_PHONG lp
                    JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
                    WHERE lp.Ma_Khach_San IN ($idsSql)
                      AND lp.Trang_Thai = 'active'
                      AND k.Trang_Thai = 'active'
                      AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                ")->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($activeLpIds)) {
                    $lpSql = implode(',', array_map('intval', $activeLpIds));
                    $totalSlots = count($activeLpIds) * 14;
                    $dStart = date('Y-m-d');
                    $dEnd   = date('Y-m-d', strtotime('+13 days'));
                    $stockSlots = (int)$db->query("
                        SELECT COUNT(DISTINCT CONCAT(Ma_Loai_Phong, '_', Ngay_Luu_Tru))
                        FROM PHONG_TON
                        WHERE Ma_Loai_Phong IN ($lpSql)
                          AND Ngay_Luu_Tru BETWEEN '$dStart' AND '$dEnd'
                    ")->fetchColumn();
                    $missingStock = max(0, $totalSlots - $stockSlots);
                    if ($missingStock > 0) {
                        $alerts[] = [
                            'key'          => 'inventory.missing_14d',
                            'severity'     => 'critical',
                            'category'     => 'inventory',
                            'title'        => 'Thiếu ' . $missingStock . ' ô tồn phòng trong 14 ngày tới',
                            'cause'        => 'Các ngày chưa có dữ liệu tồn phòng sẽ không thể mở bán trực tuyến.',
                            'count'        => $missingStock,
                            'action_label' => 'Cập nhật tồn phòng',
                            'action_url'   => BASE_URL . 'admin/ton-phong/' . $hQuery,
                        ];
                    }
                    $stoppedStock = (int)$db->query("
                        SELECT COUNT(*) FROM PHONG_TON
                        WHERE Ma_Loai_Phong IN ($lpSql)
                          AND Ngay_Luu_Tru BETWEEN '$dStart' AND '$dEnd'
                          AND (Dung_Ban = 1 OR So_Phong_Con_Trong <= 0)
                    ")->fetchColumn();
                    if ($stoppedStock > 0) {
                        $alerts[] = [
                            'key'          => 'inventory.stopped_or_full_14d',
                            'severity'     => 'action',
                            'category'     => 'inventory',
                            'title'        => 'Có ' . $stoppedStock . ' ô ngày đang dừng bán hoặc hết phòng (14 ngày tới)',
                            'cause'        => 'Kiểm tra lịch vận hành tồn phòng để mở lại nếu còn phòng trống.',
                            'count'        => $stoppedStock,
                            'action_label' => 'Mở lịch tồn phòng',
                            'action_url'   => BASE_URL . 'admin/ton-phong/' . $hQuery,
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        // ── 3b. [BC162] 365-Day Calendar-Health & <30d Horizon Expiry Alerts ─
        try {
            if (function_exists('boBuildCalendarHealthAlerts')) {
                $calHealthAlerts = boBuildCalendarHealthAlerts($db, $ids, [
                    'reference_date'    => $referenceDate,
                    'selected_hotel_id' => $selectedHotelId,
                    'key_prefix'        => 'calendar.',
                ]);
                foreach ($calHealthAlerts as $ca) {
                    $alerts[] = $ca;
                }
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        // ── 4. Finance / Commission / Contracts Alerts (Agent 04 hook or fallback)
        try {
            if (function_exists('getHotelFinanceAlertsSummary')) {
                $finSum = getHotelFinanceAlertsSummary($db, $ids);
                if (!empty($finSum['alerts']) && is_array($finSum['alerts'])) {
                    foreach ($finSum['alerts'] as $a) {
                        $alerts[] = $a;
                    }
                }
            } else {
                $configuredComm = (int)$db->query("
                    SELECT COUNT(DISTINCT Ma_Khach_San) FROM CAU_HINH_HOA_HONG
                    WHERE Ma_Khach_San IN ($idsSql) AND Trang_Thai = 'active'
                ")->fetchColumn();
                if ($configuredComm < count($ids)) {
                    $missingCommHotels = count($ids) - $configuredComm;
                    $alerts[] = [
                        'key'          => 'finance.missing_commission_rate',
                        'severity'     => 'missing_data',
                        'category'     => 'finance',
                        'title'        => $missingCommHotels . '/' . count($ids) . ' khách sạn chưa cấu hình tỷ lệ hoa hồng',
                        'cause'        => 'Admin Tổng chưa thiết lập tỷ lệ hoa hồng hiệu lực cho các cơ sở này nên hoa hồng dự kiến/thực nhận hiện bằng 0 ₫.',
                        'count'        => $missingCommHotels,
                        'action_label' => 'Xem đối soát hoa hồng',
                        'action_url'   => BASE_URL . 'admin/hoa-hong/' . $hQuery,
                    ];
                }
                $activeContracts = (int)$db->query("
                    SELECT COUNT(*) FROM HOP_DONG_DOI_TAC
                    WHERE Ma_Khach_San IN ($idsSql)
                ")->fetchColumn();
                if ($activeContracts === 0) {
                    $alerts[] = [
                        'key'          => 'finance.missing_contracts',
                        'severity'     => 'info',
                        'category'     => 'finance',
                        'title'        => 'Chưa có hợp đồng hợp tác điện tử trong phạm vi đang chọn',
                        'cause'        => 'Hợp đồng điện tử sẽ hiển thị tại mục Hợp đồng đối tác sau khi Admin Tổng hoặc Vận hành khởi tạo và gửi ký.',
                        'count'        => 0,
                        'action_label' => 'Xem hợp đồng đối tác',
                        'action_url'   => BASE_URL . 'admin/kiem-duyet-khach-san/hop-dong.php',
                    ];
                }
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        // ── 5. [BC163] Enrich every Hotel Admin alert with scope, record IDs, RBAC & remediation outcome ─
        $haRecMap = [
            'booking.past_stay_paid_pending' => [],
            'booking.expired_unpaid_holds'   => [],
            'booking.past_stay_confirmed'    => [],
            'booking.past_stay_unpaid_pending' => [],
            'booking.overdue_inhouse'        => [],
            'finance.pending_tx_anomalies'   => [],
        ];
        try {
            $nowSql = date('Y-m-d H:i:s');
            $todayYmd = date('Y-m-d');
            $stBkIds = $db->query("
                SELECT dp.Ma_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                       dp.Ngay_Tra_Phong, dp.Thoi_Han_Giu_Cho,
                       COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) AS Da_Giai_Phong_Giu_Cho,
                       COALESCE(dp.Ma_Xac_Nhan_Khach_San, '') AS Ma_Xac_Nhan_Khach_San,
                       COALESCE((SELECT SUM(tt.So_Tien) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'thanh_cong'), 0) AS Paid_Sum
                FROM DATPHONG dp
                WHERE dp.Ma_Khach_San IN ($idsSql)
                  AND dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong')
                ORDER BY dp.Ma_Dat_Phong ASC
            ");
            foreach ($stBkIds->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $bid = (int)$r['Ma_Dat_Phong'];
                $stCode = (string)$r['Trang_Thai_Dat_Phong'];
                $payCode = (string)($r['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan');
                $isPaid = ((float)$r['Paid_Sum'] > 0.01 || in_array($payCode, ['dat_coc', 'da_thanh_toan'], true));
                $coYmd = substr((string)($r['Ngay_Tra_Phong'] ?? ''), 0, 10);
                $holdRaw = trim((string)($r['Thoi_Han_Giu_Cho'] ?? ''));
                $released = ((int)$r['Da_Giai_Phong_Giu_Cho'] === 1);
                $hasConf = trim((string)$r['Ma_Xac_Nhan_Khach_San']) !== '';
                $isHoldExp = ($holdRaw !== '' && $holdRaw <= $nowSql);
                $stayEnded = ($coYmd !== '' && $coYmd < $todayYmd);

                if ($stCode === 'cho_xac_nhan') {
                    if (!$isPaid && !$released && !$hasConf && $isHoldExp) {
                        $haRecMap['booking.expired_unpaid_holds'][] = $bid;
                    } elseif ($stayEnded && $isPaid) {
                        $haRecMap['booking.past_stay_paid_pending'][] = $bid;
                    } elseif ($stayEnded && !$isPaid) {
                        $haRecMap['booking.past_stay_unpaid_pending'][] = $bid;
                    }
                } elseif ($stCode === 'da_xac_nhan' && $stayEnded) {
                    $haRecMap['booking.past_stay_confirmed'][] = $bid;
                } elseif ($stCode === 'da_nhan_phong' && $stayEnded) {
                    $haRecMap['booking.overdue_inhouse'][] = $bid;
                }
            }

            $stTxIds = $db->query("
                SELECT tt.Ma_Thanh_Toan
                FROM THANHTOAN tt
                JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
                WHERE dp.Ma_Khach_San IN ($idsSql)
                  AND tt.Trang_Thai = 'cho_thanh_toan'
                  AND (dp.Trang_Thai_Dat_Phong = 'da_huy' OR dp.Ngay_Tra_Phong < CURDATE() OR (dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho <= NOW()))
                ORDER BY tt.Ma_Thanh_Toan ASC
            ");
            foreach ($stTxIds->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                $haRecMap['finance.pending_tx_anomalies'][] = (int)$tid;
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        $fmtIdList = static function (string $prefix, array $list, int $maxShow = 8): string {
            $clean = array_values(array_unique(array_filter(array_map('intval', $list), static fn(int $v): bool => $v > 0)));
            if (empty($clean)) {
                return '';
            }
            $shown = array_slice($clean, 0, $maxShow);
            $txt = $prefix . ' #' . implode(', #', $shown);
            if (count($clean) > $maxShow) {
                $txt .= ' (+' . (count($clean) - $maxShow) . ' khác)';
            }
            return $txt;
        };

        foreach ($alerts as &$al) {
            $k = (string)($al['key'] ?? '');
            $isGov = in_array($k, [
                'finance.commission_unconfigured',
                'finance.missing_commission_rate',
                'finance.contracts_missing',
                'finance.missing_contracts',
            ], true);

            if (empty($al['alert_scope'])) {
                $al['alert_scope'] = $isGov ? 'governance_external' : 'operational';
            }
            if (empty($al['alert_scope_label'])) {
                $al['alert_scope_label'] = $al['alert_scope'] === 'governance_external'
                    ? 'Quản trị thương mại'
                    : ($al['alert_scope'] === 'historical_archive' ? 'Lịch sử mẫu' : 'Vận hành hiện tại');
            }
            if (empty($al['category_label']) && !empty($al['category'])) {
                $catMap = [
                    'booking'   => 'Đơn đặt phòng',
                    'pricing'   => 'Giá phòng',
                    'inventory' => 'Tồn phòng',
                    'finance'   => 'Tài chính & đối soát',
                ];
                $catRaw = (string)$al['category'];
                $al['category_label'] = $catMap[strtolower(trim($catRaw))] ?? $catRaw;
            }

            if (isset($haRecMap[$k]) && !empty($haRecMap[$k])) {
                $al['record_ids'] = $haRecMap[$k];
                if (empty($al['record_summary'])) {
                    $pref = str_starts_with($k, 'finance.') ? 'GD' : 'Đơn';
                    $al['record_summary'] = $fmtIdList($pref, $haRecMap[$k]) . ' (KS #' . implode(', #', $ids) . ')';
                }
            } elseif (empty($al['record_summary'])) {
                $al['record_summary'] = count($ids) . ' khách sạn phạm vi (' . $fmtIdList('KS', $ids) . ')';
            }

            if (empty($al['role_permission'])) {
                if ($k === 'finance.commission_unconfigured' || $k === 'finance.missing_commission_rate') {
                    $al['role_permission'] = 'Admin Tổng (chờ phê duyệt tỷ lệ thương mại)';
                } elseif ($k === 'finance.contracts_missing' || $k === 'finance.missing_contracts') {
                    $al['role_permission'] = 'Vận hành · Admin Tổng · Đại diện khách sạn ký kết';
                } elseif (str_starts_with($k, 'pricing.') || str_starts_with($k, 'inventory.') || str_starts_with($k, 'calendar.')) {
                    $al['role_permission'] = 'Quản trị KS · Admin Tổng';
                } else {
                    $al['role_permission'] = 'Quản trị KS · Vận hành · Admin Tổng';
                }
            }

            if (empty($al['expected_outcome'])) {
                $al['expected_outcome'] = match ($k) {
                    'booking.past_stay_paid_pending'   => 'Đối soát hoàn cọc / hủy đơn bảo vệ sẽ đóng vòng đời đơn và gỡ cảnh báo.',
                    'booking.expired_unpaid_holds'     => 'Giải phóng giữ chỗ quá hạn trả lại tồn phòng trống và gỡ cảnh báo.',
                    'booking.past_stay_confirmed'      => 'Cập nhật Khách không đến hoặc hoàn tất đối soát lưu trú để gỡ cảnh báo.',
                    'booking.past_stay_unpaid_pending' => 'Từ chối / đóng đơn quá hạn chưa thanh toán để làm sạch danh sách chờ.',
                    'booking.overdue_inhouse'          => 'Hoàn tất Check-out để đóng lưu trú và gỡ cảnh báo.',
                    'finance.pending_tx_anomalies'     => 'Đối soát / đóng giao dịch treo trên đơn đã hủy hoặc quá hạn để sạch sổ thanh toán.',
                    'finance.commission_unconfigured', 'finance.missing_commission_rate' => 'Tự động tính hoa hồng dự kiến & thực nhận khi Admin Tổng thiết lập tỷ lệ hiệu lực.',
                    'finance.contracts_missing', 'finance.missing_contracts' => 'Hiển thị trạng thái thương mại xác minh sau khi soạn, ký và xác minh hợp đồng điện tử.',
                    default                            => 'Hoàn tất thao tác xử lý tại màn hình đích sẽ tự động cập nhật trạng thái cảnh báo.',
                };
            }

            // Ensure deep link into operational booking scope when linking to /admin/dat-phong/
            if (!empty($al['action_url']) && str_contains((string)$al['action_url'], 'admin/dat-phong/') && !str_contains((string)$al['action_url'], 'data_scope=')) {
                $sep = str_contains((string)$al['action_url'], '?') ? '&' : '?';
                $al['action_url'] = (string)$al['action_url'] . $sep . 'data_scope=operational';
            }
        }
        unset($al);

        return haDeduplicateAndSortAlerts($alerts);
    }
}

// ============================================================================
// 5. IMAGE PLACEHOLDERS, ENCODING DIAGNOSTICS & SINGLE-HOTEL SCOPE NOTICE
// ============================================================================

if (!function_exists('haGetTransparentImagePlaceholderUri')) {
    /**
     * Valid inline SVG data URI with non-zero natural dimensions (128x84) for hidden
     * upload preview <img> tags so browser DOM checks report 0 broken images.
     */
    function haGetTransparentImagePlaceholderUri(): string
    {
        return "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='128' height='84' viewBox='0 0 128 84'%3E%3Crect width='128' height='84' fill='%23f1f5f9'/%3E%3C/svg%3E";
    }
}

if (!function_exists('haRenderMissingImagePlaceholder')) {
    function haRenderMissingImagePlaceholder(string $label = 'Chưa có ảnh phòng', string $codeTag = '', string $size = 'md'): string
    {
        $cls = $size === 'sm' ? 'ha-no-img ha-no-img--sm' : ($size === 'lg' ? 'ha-no-img ha-no-img--lg' : 'ha-no-img');
        $html  = '<div class="' . haEscape($cls) . '" role="img" aria-label="' . haEscape($label) . '">';
        $html .= '<i class="fa-regular fa-image"></i>';
        $html .= '<span>' . haEscape($label) . '</span>';
        if ($codeTag !== '') {
            $html .= '<span class="ha-rt-code-tag">' . haEscape($codeTag) . '</span>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('haDetectEncodingIssue')) {
    /**
     * Detects known corrupted Vietnamese text patterns in DB rows:
     *   - 'cp437_mojibake': double-encoded CP437->UTF-8 sequences (e.g. 'lã░ß╗út')
     *   - 'replacement_qmark': literal '?' replacing Vietnamese letters inside words (e.g. 's?ng', 'b?a', '?ua')
     */
    function haDetectEncodingIssue(string $text): ?string
    {
        if ($text === '') {
            return null;
        }
        if (str_contains($text, "\xEF\xBF\xBD") || preg_match('/[░▒▓ß╗╔╗╚╝╠╣╦╩╬]|ã░|Ã¡|Ã |Ã©|Ã¨|Ã³|Ã²|Ãº|Ã¹|Æ°|Ä‘/u', $text)) {
            return 'cp437_mojibake';
        }
        if (preg_match('/(?:[A-Za-z]\?[A-Za-z]|^\?[a-z]{2,}|\s\?[a-z]{2,})/u', $text)) {
            return 'replacement_qmark';
        }
        return null;
    }
}

if (!function_exists('haFormatServiceUnitDisplay')) {
    /**
     * Formats Don_Vi_Tinh safely while flagging encoding anomalies transparently.
     * Only converts provable CP437->UTF-8 double-encoded 'lã░ß╗út' -> 'lượt' for readable display.
     */
    function haFormatServiceUnitDisplay(string $unit): array
    {
        $issue = haDetectEncodingIssue($unit);
        $display = $unit;
        if ($issue === 'cp437_mojibake') {
            $hex = strtoupper(bin2hex($unit));
            if ($hex === '6CC3A3E29691C39FE29597C3BA74') {
                $display = 'lượt';
            }
        }
        return [
            'display'    => $display,
            'has_issue'  => $issue !== null,
            'issue_type' => $issue,
            'raw'        => $unit,
        ];
    }
}

if (!function_exists('haAnalyzeServiceCatalogEncoding')) {
    function haAnalyzeServiceCatalogEncoding(array $catalogRows): array
    {
        $qmarkIds    = [];
        $mojibakeIds = [];
        foreach ($catalogRows as $row) {
            $id   = (int)($row['Ma_Dich_Vu'] ?? 0);
            $name = (string)($row['Ten_Dich_Vu'] ?? '');
            $unit = (string)($row['Don_Vi_Tinh'] ?? '');
            $desc = (string)($row['Mo_Ta'] ?? '');
            $i1 = haDetectEncodingIssue($name);
            $i2 = haDetectEncodingIssue($unit);
            $i3 = haDetectEncodingIssue($desc);
            $found = $i1 ?? $i2 ?? $i3;
            if ($found === 'replacement_qmark') {
                $qmarkIds[] = $id;
            } elseif ($found === 'cp437_mojibake') {
                $mojibakeIds[] = $id;
            }
        }
        $affected = array_values(array_unique(array_merge($qmarkIds, $mojibakeIds)));
        sort($affected);
        return [
            'total_issues' => count($affected),
            'qmark_ids'    => $qmarkIds,
            'mojibake_ids' => $mojibakeIds,
            'affected_ids' => $affected,
        ];
    }
}

if (!function_exists('haRenderSingleHotelModeNotice')) {
    /**
     * [SW-02] Clear info banner on single-hotel-required pages (Thông tin KS, Dịch vụ đi kèm)
     * when the global Hotel Switcher is in 'Tất cả KS được giao (0)' aggregate mode.
     */
    function haRenderSingleHotelModeNotice(string $pageLabel, ?array $selectedHotel, int $totalManaged, int $activeScopeHid): string
    {
        if ($activeScopeHid !== 0 || $totalManaged <= 1 || !$selectedHotel) {
            return '';
        }
        $hid  = (int)($selectedHotel['Ma_Khach_San'] ?? 0);
        $name = (string)($selectedHotel['Ten_Khach_San'] ?? ('KS #' . $hid));
        return haRenderAlertBanner([
            'key'      => 'switcher.single_hotel_mode',
            'severity' => 'info',
            'category' => 'switcher',
            'title'    => 'Màn hình ' . $pageLabel . ' thao tác theo từng khách sạn (đang hiển thị #' . $hid . ' · ' . $name . ')',
            'cause'    => 'Bộ lọc thanh bên đang ở chế độ Tổng hợp ' . $totalManaged . ' khách sạn. Bạn có thể chuyển khách sạn khác bằng danh sách chọn ngay phía dưới hoặc ở thanh bên.',
        ]);
    }
}

if (!function_exists('haFormatHotelRatingLabel')) {
    /**
     * [BC164] Honest Vietnamese rating formatter for Hotel Admin views.
     * Never displays broken "0 / 5.0" or "0.0 ★" when a hotel has 0 verified post-stay reviews.
     */
    function haFormatHotelRatingLabel(?float $avgRating, int $reviewCount, ?int $scale = null, string $emptyLabel = 'Chưa có đánh giá'): string
    {
        if ($reviewCount <= 0 || $avgRating === null || $avgRating <= 0.0) {
            return $emptyLabel;
        }
        $effScale = ($scale === 10 || $avgRating > 5.0) ? 10 : 5;
        return number_format($avgRating, 1) . ' / ' . $effScale . '.0';
    }
}

if (!function_exists('haGetCanonicalPropertyTypes')) {
    /**
     * [BC175] Canonical BookingOne property taxonomy for Hotel Admin profile & registration forms.
     */
    function haGetCanonicalPropertyTypes(): array
    {
        return ['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ', 'Hostel'];
    }
}
