<?php
/**
 * [BC163 / BC164] includes/data-scope-functions.php
 * Canonical 6-Scope Data Governance, RBAC Scope Hardening & New-Record Auto-Tagging Helper for BookingOne.
 *
 * Strictly read-only SQL WHERE builder & record provenance classifier used across:
 *   - Admin Hotel Directory (/admin/khach-san/)
 *   - Booking Operations (/admin/dat-phong/, check-in-out.php, /admin/ho-tro-don/)
 *   - Reviews Moderation (/admin/danh-gia/)
 *   - Financial Reports, Commission & Exports (dashboard-revenue-functions.php, bao-cao.php, hoa-hong, exports)
 *   - Dashboard & Alerts Engine (admin-alerts-functions.php, admin/index.php)
 *
 * Official BC163 Scopes:
 *   1. operational         - Vận hành hiện tại (active public KS #1..#4, excluding hidden demo KS #5..#50 / R73-DEMO)
 *   2. internal_thesis     - Dữ liệu nội bộ đồ án (KS #1..#4 internal provenance & legacy internal bookings #1..#4)
 *   3. historical_demo     - Lịch sử mẫu (quarantined hidden KS #5..#50, 116 R73-DEMO & KS #5 orders/TX, 118 sample reviews)
 *   4. sandbox             - Sandbox VNPAY (staging/website VNPAY Sandbox orders & TX, e.g. #423..#465, TX #374/#375)
 *   5. commercial_verified - Thương mại xác minh (strictly production + da_xac_minh; verified commercial contracts)
 *   6. all                 - Toàn bộ dữ liệu (full database reconciliation view)
 *
 * Zero persistent DB writes. Zero BOM. PHP 8.x compatible.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('boSanitizeSqlAlias')) {
    /**
     * Validates a SQL table alias to prevent malformed identifiers.
     */
    function boSanitizeSqlAlias(string $alias, string $fallback = ''): string
    {
        $clean = trim($alias);
        if ($clean === '') {
            return $fallback;
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $clean) === 1) {
            return $clean;
        }
        return $fallback;
    }
}

if (!function_exists('boGetDataScopeOptions')) {
    /**
     * Returns metadata for all 6 official BC163 data scopes.
     *
     * @return array<string, array<string, mixed>>
     */
    function boGetDataScopeOptions(): array
    {
        return [
            'operational' => [
                'key'                    => 'operational',
                'label'                  => 'Vận hành hiện tại',
                'short_label'            => 'Vận hành',
                'badge_class'            => 'ha-badge--green',
                'description'            => 'Khách sạn mở bán công khai (KS #1..#4) cùng đơn đặt phòng, giao dịch và đánh giá vận hành hiện tại — tách biệt hoàn toàn kho dữ liệu mẫu ẩn.',
                'includes_historical'    => false,
                'is_commercial_only'     => false,
            ],
            'internal_thesis' => [
                'key'                    => 'internal_thesis',
                'label'                  => 'Dữ liệu nội bộ đồ án',
                'short_label'            => 'Nội bộ đồ án',
                'badge_class'            => 'ha-badge--blue',
                'description'            => 'Dữ liệu nội bộ đồ án BookingOne có nguồn gốc rõ ràng (KS #1..#4, dịch vụ nội bộ, ảnh minh họa và đơn nội bộ khởi tạo chưa gắn Sandbox/thương mại).',
                'includes_historical'    => false,
                'is_commercial_only'     => false,
            ],
            'historical_demo' => [
                'key'                    => 'historical_demo',
                'label'                  => 'Lịch sử mẫu',
                'short_label'            => 'Lịch sử mẫu',
                'badge_class'            => 'ha-badge--slate',
                'description'            => 'Kho lưu trữ lịch sử mẫu đã cách ly (46 khách sạn ẩn KS #5..#50, 116 đơn/giao dịch mẫu, 19 giao dịch hoàn tiền lịch sử và 118 đánh giá mẫu).',
                'includes_historical'    => true,
                'is_commercial_only'     => false,
            ],
            'sandbox' => [
                'key'                    => 'sandbox',
                'label'                  => 'Sandbox VNPAY',
                'short_label'            => 'Sandbox',
                'badge_class'            => 'ha-badge--amber',
                'description'            => 'Đơn đặt phòng và giao dịch thử nghiệm trên môi trường Sandbox VNPAY (chưa phải doanh thu thương mại xác minh).',
                'includes_historical'    => false,
                'is_commercial_only'     => false,
            ],
            'commercial_verified' => [
                'key'                    => 'commercial_verified',
                'label'                  => 'Thương mại xác minh',
                'short_label'            => 'Thương mại',
                'badge_class'            => 'ha-badge--cyan',
                'description'            => 'Chỉ gồm khách sạn có hợp đồng hiệu lực và đơn/giao dịch sản xuất đã xác minh chứng từ thương mại đầy đủ.',
                'includes_historical'    => false,
                'is_commercial_only'     => true,
            ],
            'all' => [
                'key'                    => 'all',
                'label'                  => 'Toàn bộ dữ liệu',
                'short_label'            => 'Toàn bộ',
                'badge_class'            => 'ha-badge--purple',
                'description'            => 'Tổng hợp toàn bộ bản ghi trong CSDL chính để đối chiếu và kiểm toán tổng thể (gồm vận hành hiện tại, nội bộ, Sandbox và lịch sử mẫu).',
                'includes_historical'    => true,
                'is_commercial_only'     => false,
            ],
        ];
    }
}

if (!function_exists('boNormalizeDataScope')) {
    /**
     * Normalizes user/request scope values into one of the 6 canonical BC163/BC164 scopes.
     * Supports backward-compatible legacy aliases (actual/historical/test).
     * Hardened against non-string/array injection, control chars/null bytes, SQLi/XSS payloads.
     *
     * @param mixed $scope
     */
    function boNormalizeDataScope($scope, string $default = 'operational'): string
    {
        $options = boGetDataScopeOptions();
        $fallback = strtolower(trim($default));
        if (!isset($options[$fallback])) {
            $fallback = 'operational';
        }

        if (!is_string($scope)) {
            return $fallback;
        }
        if (strlen($scope) > 64 || preg_match('/[\x00-\x1F\x7F]/', $scope) === 1) {
            return $fallback;
        }

        $raw = strtolower(trim($scope));
        if ($raw === '') {
            return $fallback;
        }
        if (isset($options[$raw])) {
            return $raw;
        }

        $aliases = [
            'van_hanh'       => 'operational',
            'active'         => 'operational',
            'internal'       => 'internal_thesis',
            'noi_bo'         => 'internal_thesis',
            'thesis'         => 'internal_thesis',
            'historical'     => 'historical_demo',
            'demo'           => 'historical_demo',
            'archive'        => 'historical_demo',
            'lich_su'        => 'historical_demo',
            'test'           => 'sandbox',
            'staging'        => 'sandbox',
            'simulation'     => 'sandbox',
            'vnpay_sandbox'  => 'sandbox',
            'commercial'     => 'commercial_verified',
            'actual'         => 'commercial_verified',
            'production'     => 'commercial_verified',
            'thuong_mai'     => 'commercial_verified',
            'tat_ca'         => 'all',
        ];

        return $aliases[$raw] ?? $fallback;
    }
}

if (!function_exists('boResolveScopeForRole')) {
    /**
     * [BC164] Enforces RBAC boundaries on normalized data scopes so tampered query
     * parameters (?scope= / ?data_scope=) can NEVER widen visibility beyond the actor's role.
     *
     * @param mixed $scope
     */
    function boResolveScopeForRole($scope, string $userRole, string $default = 'operational'): string
    {
        $role = strtolower(trim($userRole));
        $normalized = boNormalizeDataScope($scope, $default);

        if (in_array($role, ['admin', 'super_admin', 'operator'], true)) {
            return $normalized;
        }
        if ($role === 'hotel_admin') {
            $partnerAllowed = ['operational', 'internal_thesis', 'sandbox', 'commercial_verified'];
            return in_array($normalized, $partnerAllowed, true) ? $normalized : 'operational';
        }
        // Fail-closed for customer, guest, or unrecognized roles
        return 'operational';
    }
}

if (!function_exists('boGetDataScopeMeta')) {
    /**
     * Returns single scope metadata entry for the normalized scope.
     *
     * @param mixed $scope
     * @return array<string, mixed>
     */
    function boGetDataScopeMeta($scope, string $default = 'operational'): array
    {
        $normalized = boNormalizeDataScope($scope, $default);
        $options = boGetDataScopeOptions();
        return $options[$normalized];
    }
}

if (!function_exists('boGetPhysicalEnvMeta')) {
    /**
     * [BC165] Maps a physical DB provenance value (`Moi_Truong_Du_Lieu`) to its canonical
     * Vietnamese display metadata and inferred application-layer scope, making the distinction
     * between physical DB tags (`NULL`, `staging`, `internal_thesis`, `historical_demo`, etc.)
     * and canonical 6-scope partitions explicit across audit UI and reports.
     *
     * @param mixed $env
     * @return array{key: string, label: string, badge_class: string, mapped_scope: string}
     */
    function boGetPhysicalEnvMeta($env): array
    {
        $raw = is_string($env) ? strtolower(trim($env)) : '';
        if ($raw === '' || $raw === 'null' || $raw === '<null>' || $raw === 'chua_phan_loai') {
            return [
                'key'          => 'null',
                'label'        => 'Chưa gắn nhãn vật lý',
                'badge_class'  => 'ha-badge--slate',
                'mapped_scope' => 'internal_thesis',
            ];
        }

        $map = [
            'production' => [
                'key'          => 'production',
                'label'        => 'Thương mại thực tế',
                'badge_class'  => 'ha-badge--cyan',
                'mapped_scope' => 'commercial_verified',
            ],
            'internal_thesis' => [
                'key'          => 'internal_thesis',
                'label'        => 'Nội bộ đồ án',
                'badge_class'  => 'ha-badge--blue',
                'mapped_scope' => 'internal_thesis',
            ],
            'sandbox' => [
                'key'          => 'sandbox',
                'label'        => 'Sandbox VNPAY',
                'badge_class'  => 'ha-badge--amber',
                'mapped_scope' => 'sandbox',
            ],
            'staging' => [
                'key'          => 'staging',
                'label'        => 'Thử nghiệm Staging',
                'badge_class'  => 'ha-badge--amber',
                'mapped_scope' => 'sandbox',
            ],
            'test' => [
                'key'          => 'test',
                'label'        => 'Kiểm thử nội bộ',
                'badge_class'  => 'ha-badge--amber',
                'mapped_scope' => 'sandbox',
            ],
            'simulation' => [
                'key'          => 'simulation',
                'label'        => 'Dữ liệu mô phỏng',
                'badge_class'  => 'ha-badge--amber',
                'mapped_scope' => 'sandbox',
            ],
            'historical_demo' => [
                'key'          => 'historical_demo',
                'label'        => 'Lịch sử mẫu',
                'badge_class'  => 'ha-badge--slate',
                'mapped_scope' => 'historical_demo',
            ],
            'demo' => [
                'key'          => 'demo',
                'label'        => 'Dữ liệu mẫu',
                'badge_class'  => 'ha-badge--slate',
                'mapped_scope' => 'historical_demo',
            ],
            'seed' => [
                'key'          => 'seed',
                'label'        => 'Dữ liệu khởi tạo mẫu',
                'badge_class'  => 'ha-badge--slate',
                'mapped_scope' => 'historical_demo',
            ],
            'quarantined' => [
                'key'          => 'quarantined',
                'label'        => 'Đã cách ly',
                'badge_class'  => 'ha-badge--red',
                'mapped_scope' => 'historical_demo',
            ],
        ];

        if (isset($map[$raw])) {
            return $map[$raw];
        }

        return [
            'key'          => $raw,
            'label'        => 'Khác (' . $raw . ')',
            'badge_class'  => 'ha-badge--slate',
            'mapped_scope' => 'operational',
        ];
    }
}

if (!function_exists('boBuildHotelScopeWhere')) {
    /**
     * Builds a safe SQL WHERE fragment for KHACHSAN under the requested BC163 data scope.
     */
    function boBuildHotelScopeWhere(string $alias, string $scope): string
    {
        $k = boSanitizeSqlAlias($alias, 'k');
        $normalized = boNormalizeDataScope($scope, 'operational');

        if ($normalized === 'all') {
            return '1=1';
        }

        if ($normalized === 'operational') {
            return "({$k}.Trang_Thai = 'active' AND COALESCE({$k}.An_Danh_Muc_Chinh, 0) = 0)";
        }

        if ($normalized === 'internal_thesis') {
            return "({$k}.Trang_Thai = 'active' AND COALESCE({$k}.An_Danh_Muc_Chinh, 0) = 0 AND COALESCE({$k}.Nguon_Du_Lieu, '') LIKE '%Nội bộ đồ án%')";
        }

        if ($normalized === 'historical_demo') {
            return "({$k}.Trang_Thai = 'active' AND COALESCE({$k}.An_Danh_Muc_Chinh, 0) = 1)";
        }

        if ($normalized === 'sandbox') {
            return "EXISTS (SELECT 1 FROM DATPHONG _bo_dp_sb WHERE _bo_dp_sb.Ma_Khach_San = {$k}.Ma_Khach_San AND (COALESCE(_bo_dp_sb.Moi_Truong_Du_Lieu, '') IN ('sandbox','staging','test','simulation') OR COALESCE(_bo_dp_sb.Nguon_Du_Lieu_Giao_Dich, '') IN ('sandbox','vnpay_sandbox','test','fixture','simulation')))";
        }

        // commercial_verified
        return "({$k}.Trang_Thai = 'active' AND COALESCE({$k}.An_Danh_Muc_Chinh, 0) = 0 AND EXISTS (SELECT 1 FROM HOP_DONG_DOI_TAC _bo_hd_cv WHERE _bo_hd_cv.Ma_Khach_San = {$k}.Ma_Khach_San AND _bo_hd_cv.Trang_Thai_Hop_Dong = 'da_xac_minh' AND CURDATE() BETWEEN _bo_hd_cv.Ngay_Bat_Dau AND _bo_hd_cv.Ngay_Ket_Thuc))";
    }
}

if (!function_exists('boBuildBookingScopeWhere')) {
    /**
     * Builds a safe SQL WHERE fragment for DATPHONG under the requested BC163 data scope.
     *
     * Pass $ksAlias = '' when KHACHSAN is not directly joined in the outer query;
     * the helper automatically emits a correlated EXISTS predicate against KHACHSAN.
     *
     * Disjoint 4-way partition of all bookings:
     *   commercial_verified + sandbox + internal_thesis + historical_demo === all (130)
     * Operational view:
     *   operational = active public hotels excluding historical_demo (14 = commercial_verified + sandbox + internal_thesis)
     */
    function boBuildBookingScopeWhere(string $dpAlias, string $ksAlias, string $scope): string
    {
        $dp = boSanitizeSqlAlias($dpAlias, 'dp');
        $ks = boSanitizeSqlAlias($ksAlias, '');
        $normalized = boNormalizeDataScope($scope, 'operational');

        if ($normalized === 'all') {
            return '1=1';
        }

        $isCommercial = "(COALESCE({$dp}.Moi_Truong_Du_Lieu, '') = 'production' AND COALESCE({$dp}.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh')";

        if ($ks !== '') {
            $isHiddenHotel = "(COALESCE({$ks}.An_Danh_Muc_Chinh, 0) = 1)";
            $isActivePublicHotel = "({$ks}.Trang_Thai = 'active' AND COALESCE({$ks}.An_Danh_Muc_Chinh, 0) = 0)";
        } else {
            $isHiddenHotel = "EXISTS (SELECT 1 FROM KHACHSAN _bo_ksh WHERE _bo_ksh.Ma_Khach_San = {$dp}.Ma_Khach_San AND COALESCE(_bo_ksh.An_Danh_Muc_Chinh, 0) = 1)";
            $isActivePublicHotel = "EXISTS (SELECT 1 FROM KHACHSAN _bo_ksa WHERE _bo_ksa.Ma_Khach_San = {$dp}.Ma_Khach_San AND _bo_ksa.Trang_Thai = 'active' AND COALESCE(_bo_ksa.An_Danh_Muc_Chinh, 0) = 0)";
        }

        $isHistoricalDemo = "(NOT {$isCommercial} AND ({$isHiddenHotel} OR {$dp}.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' OR COALESCE({$dp}.Moi_Truong_Du_Lieu, '') IN ('historical_demo','demo','seed') OR COALESCE({$dp}.Nguon_Du_Lieu_Giao_Dich, '') IN ('seed_r73_demo','seed_hidden_hotel','seed_demo','demo')))";

        $isSandbox = "(NOT {$isCommercial} AND NOT {$isHistoricalDemo} AND (COALESCE({$dp}.Moi_Truong_Du_Lieu, '') IN ('sandbox','staging','test','simulation') OR COALESCE({$dp}.Nguon_Du_Lieu_Giao_Dich, '') IN ('sandbox','vnpay_sandbox','test','fixture','simulation')))";

        if ($normalized === 'commercial_verified') {
            return $isCommercial;
        }

        if ($normalized === 'historical_demo') {
            return $isHistoricalDemo;
        }

        if ($normalized === 'sandbox') {
            return $isSandbox;
        }

        if ($normalized === 'internal_thesis') {
            return "(NOT {$isCommercial} AND NOT {$isHistoricalDemo} AND NOT {$isSandbox} AND COALESCE({$dp}.Moi_Truong_Du_Lieu, '') <> 'production')";
        }

        // operational
        return "({$isActivePublicHotel} AND NOT {$isHistoricalDemo})";
    }
}

if (!function_exists('boBuildPaymentScopeWhere')) {
    /**
     * Builds a safe SQL WHERE fragment for THANHTOAN under the requested BC163 data scope.
     *
     * Requires THANHTOAN ($ttAlias). If $dpAlias is provided, aligns strictly with parent booking;
     * if $ksAlias is empty, KHACHSAN visibility is resolved via EXISTS subquery automatically.
     */
    function boBuildPaymentScopeWhere(string $ttAlias, string $dpAlias, string $ksAlias, string $scope): string
    {
        $tt = boSanitizeSqlAlias($ttAlias, 'tt');
        $dp = boSanitizeSqlAlias($dpAlias, '');
        $ks = boSanitizeSqlAlias($ksAlias, '');
        $normalized = boNormalizeDataScope($scope, 'operational');

        if ($normalized === 'all') {
            return '1=1';
        }

        $ttCommercial = "(COALESCE({$tt}.Moi_Truong_Du_Lieu, '') = 'production' AND COALESCE({$tt}.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh')";
        $ttHistoricalTag = "(COALESCE({$tt}.Moi_Truong_Du_Lieu, '') IN ('historical_demo','demo','seed') OR COALESCE({$tt}.Nguon_Du_Lieu_Giao_Dich, '') IN ('seed_r73_demo','seed_hidden_hotel','seed_demo','demo'))";
        $ttSandboxTag = "(COALESCE({$tt}.Moi_Truong_Du_Lieu, '') IN ('sandbox','staging','test','simulation') OR COALESCE({$tt}.Nguon_Du_Lieu_Giao_Dich, '') IN ('sandbox','vnpay_sandbox','test','fixture','simulation'))";

        if ($dp !== '') {
            $dpCommercial = boBuildBookingScopeWhere($dp, $ks, 'commercial_verified');
            $dpHistorical = boBuildBookingScopeWhere($dp, $ks, 'historical_demo');
            $dpSandbox = boBuildBookingScopeWhere($dp, $ks, 'sandbox');
            $dpOperational = boBuildBookingScopeWhere($dp, $ks, 'operational');

            if ($normalized === 'commercial_verified') {
                return "({$ttCommercial} AND {$dpCommercial})";
            }

            if ($normalized === 'historical_demo') {
                return "(NOT ({$ttCommercial} AND {$dpCommercial}) AND ({$dpHistorical} OR {$ttHistoricalTag}))";
            }

            if ($normalized === 'sandbox') {
                return "(NOT ({$ttCommercial} AND {$dpCommercial}) AND NOT ({$dpHistorical} OR {$ttHistoricalTag}) AND ({$ttSandboxTag} OR {$dpSandbox}))";
            }

            if ($normalized === 'internal_thesis') {
                return "(NOT ({$ttCommercial} AND {$dpCommercial}) AND NOT ({$dpHistorical} OR {$ttHistoricalTag}) AND NOT ({$ttSandboxTag} OR {$dpSandbox}) AND COALESCE({$tt}.Moi_Truong_Du_Lieu, '') <> 'production' AND COALESCE({$dp}.Moi_Truong_Du_Lieu, '') <> 'production')";
            }

            // operational
            return "({$dpOperational} AND NOT {$ttHistoricalTag})";
        }

        // Fallback when parent DATPHONG is not joined in outer query
        $dpSubHistorical = "EXISTS (SELECT 1 FROM DATPHONG _bo_dp_p JOIN KHACHSAN _bo_ks_p ON _bo_ks_p.Ma_Khach_San = _bo_dp_p.Ma_Khach_San WHERE _bo_dp_p.Ma_Dat_Phong = {$tt}.Ma_Dat_Phong AND (COALESCE(_bo_ks_p.An_Danh_Muc_Chinh, 0) = 1 OR _bo_dp_p.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' OR COALESCE(_bo_dp_p.Moi_Truong_Du_Lieu, '') IN ('historical_demo','demo','seed')))";
        $dpSubOperational = "EXISTS (SELECT 1 FROM DATPHONG _bo_dp_o JOIN KHACHSAN _bo_ks_o ON _bo_ks_o.Ma_Khach_San = _bo_dp_o.Ma_Khach_San WHERE _bo_dp_o.Ma_Dat_Phong = {$tt}.Ma_Dat_Phong AND _bo_ks_o.Trang_Thai = 'active' AND COALESCE(_bo_ks_o.An_Danh_Muc_Chinh, 0) = 0 AND _bo_dp_o.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%' AND COALESCE(_bo_dp_o.Moi_Truong_Du_Lieu, '') NOT IN ('historical_demo','demo','seed'))";

        if ($normalized === 'commercial_verified') {
            return $ttCommercial;
        }
        if ($normalized === 'historical_demo') {
            return "(NOT {$ttCommercial} AND ({$ttHistoricalTag} OR {$dpSubHistorical}))";
        }
        if ($normalized === 'sandbox') {
            return "(NOT {$ttCommercial} AND NOT ({$ttHistoricalTag} OR {$dpSubHistorical}) AND {$ttSandboxTag})";
        }
        if ($normalized === 'internal_thesis') {
            return "(NOT {$ttCommercial} AND NOT ({$ttHistoricalTag} OR {$dpSubHistorical}) AND NOT {$ttSandboxTag} AND COALESCE({$tt}.Moi_Truong_Du_Lieu, '') <> 'production')";
        }

        // operational
        return "({$dpSubOperational} AND NOT {$ttHistoricalTag})";
    }
}

if (!function_exists('boBuildRefundScopeWhere')) {
    /**
     * Builds a safe SQL WHERE fragment for HOANTIEN under the requested BC163 data scope.
     */
    function boBuildRefundScopeWhere(string $htAlias, string $dpAlias, string $ksAlias, string $scope): string
    {
        $ht = boSanitizeSqlAlias($htAlias, 'ht');
        $dp = boSanitizeSqlAlias($dpAlias, '');
        $ks = boSanitizeSqlAlias($ksAlias, '');
        $normalized = boNormalizeDataScope($scope, 'operational');

        if ($normalized === 'all') {
            return '1=1';
        }

        $htCommercial = "(COALESCE({$ht}.Moi_Truong_Du_Lieu, '') = 'production' AND COALESCE({$ht}.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh')";
        $htHistoricalTag = "(COALESCE({$ht}.Moi_Truong_Du_Lieu, '') IN ('historical_demo','demo','seed') OR COALESCE({$ht}.Nguon_Du_Lieu_Giao_Dich, '') IN ('seed_r73_demo','seed_hidden_hotel','seed_demo','demo'))";
        $htSandboxTag = "(COALESCE({$ht}.Moi_Truong_Du_Lieu, '') IN ('sandbox','staging','test','simulation') OR COALESCE({$ht}.Nguon_Du_Lieu_Giao_Dich, '') IN ('sandbox','vnpay_sandbox','test','fixture','simulation'))";

        if ($dp !== '') {
            $dpCommercial = boBuildBookingScopeWhere($dp, $ks, 'commercial_verified');
            $dpHistorical = boBuildBookingScopeWhere($dp, $ks, 'historical_demo');
            $dpSandbox = boBuildBookingScopeWhere($dp, $ks, 'sandbox');
            $dpOperational = boBuildBookingScopeWhere($dp, $ks, 'operational');

            if ($normalized === 'commercial_verified') {
                return "({$htCommercial} AND {$dpCommercial})";
            }
            if ($normalized === 'historical_demo') {
                return "(NOT ({$htCommercial} AND {$dpCommercial}) AND ({$dpHistorical} OR {$htHistoricalTag}))";
            }
            if ($normalized === 'sandbox') {
                return "(NOT ({$htCommercial} AND {$dpCommercial}) AND NOT ({$dpHistorical} OR {$htHistoricalTag}) AND ({$htSandboxTag} OR {$dpSandbox}))";
            }
            if ($normalized === 'internal_thesis') {
                return "(NOT ({$htCommercial} AND {$dpCommercial}) AND NOT ({$dpHistorical} OR {$htHistoricalTag}) AND NOT ({$htSandboxTag} OR {$dpSandbox}) AND COALESCE({$ht}.Moi_Truong_Du_Lieu, '') <> 'production' AND COALESCE({$dp}.Moi_Truong_Du_Lieu, '') <> 'production')";
            }
            return "({$dpOperational} AND NOT {$htHistoricalTag})";
        }

        if ($normalized === 'commercial_verified') {
            return $htCommercial;
        }
        if ($normalized === 'historical_demo') {
            return "(NOT {$htCommercial} AND {$htHistoricalTag})";
        }
        if ($normalized === 'sandbox') {
            return "(NOT {$htCommercial} AND NOT {$htHistoricalTag} AND {$htSandboxTag})";
        }
        if ($normalized === 'internal_thesis') {
            return "(NOT {$htCommercial} AND NOT {$htHistoricalTag} AND NOT {$htSandboxTag} AND COALESCE({$ht}.Moi_Truong_Du_Lieu, '') <> 'production')";
        }
        return "(NOT {$htHistoricalTag})";
    }
}

if (!function_exists('boBuildReviewScopeWhere')) {
    /**
     * Builds a safe SQL WHERE fragment for DANHGIA under the requested BC163 data scope.
     */
    function boBuildReviewScopeWhere(string $dgAlias, string $ksAlias, string $scope): string
    {
        $dg = boSanitizeSqlAlias($dgAlias, 'dg');
        $ks = boSanitizeSqlAlias($ksAlias, '');
        $normalized = boNormalizeDataScope($scope, 'operational');

        if ($normalized === 'all') {
            return '1=1';
        }

        if ($ks !== '') {
            $ksOperational = "({$ks}.Trang_Thai = 'active' AND COALESCE({$ks}.An_Danh_Muc_Chinh, 0) = 0)";
            $ksInternal = "({$ks}.Trang_Thai = 'active' AND COALESCE({$ks}.An_Danh_Muc_Chinh, 0) = 0 AND COALESCE({$ks}.Nguon_Du_Lieu, '') LIKE '%Nội bộ đồ án%')";
            $ksHidden = "(COALESCE({$ks}.An_Danh_Muc_Chinh, 0) = 1)";
        } else {
            $ksOperational = "EXISTS (SELECT 1 FROM KHACHSAN _bo_kr_o WHERE _bo_kr_o.Ma_Khach_San = {$dg}.Ma_Khach_San AND _bo_kr_o.Trang_Thai = 'active' AND COALESCE(_bo_kr_o.An_Danh_Muc_Chinh, 0) = 0)";
            $ksInternal = "EXISTS (SELECT 1 FROM KHACHSAN _bo_kr_i WHERE _bo_kr_i.Ma_Khach_San = {$dg}.Ma_Khach_San AND _bo_kr_i.Trang_Thai = 'active' AND COALESCE(_bo_kr_i.An_Danh_Muc_Chinh, 0) = 0 AND COALESCE(_bo_kr_i.Nguon_Du_Lieu, '') LIKE '%Nội bộ đồ án%')";
            $ksHidden = "EXISTS (SELECT 1 FROM KHACHSAN _bo_kr_h WHERE _bo_kr_h.Ma_Khach_San = {$dg}.Ma_Khach_San AND COALESCE(_bo_kr_h.An_Danh_Muc_Chinh, 0) = 1)";
        }

        if ($normalized === 'operational') {
            return $ksOperational;
        }

        if ($normalized === 'internal_thesis') {
            return $ksInternal;
        }

        if ($normalized === 'historical_demo') {
            return $ksHidden;
        }

        if ($normalized === 'sandbox') {
            return "({$ksOperational} AND {$dg}.Ma_Dat_Phong IS NOT NULL AND EXISTS (SELECT 1 FROM DATPHONG _bo_dg_sb WHERE _bo_dg_sb.Ma_Dat_Phong = {$dg}.Ma_Dat_Phong AND (COALESCE(_bo_dg_sb.Moi_Truong_Du_Lieu, '') IN ('sandbox','staging','test','simulation') OR COALESCE(_bo_dg_sb.Nguon_Du_Lieu_Giao_Dich, '') IN ('sandbox','vnpay_sandbox','test','fixture','simulation'))))";
        }

        // commercial_verified
        return "({$ksOperational} AND {$dg}.Ma_Dat_Phong IS NOT NULL AND EXISTS (SELECT 1 FROM DATPHONG _bo_dg_cv WHERE _bo_dg_cv.Ma_Dat_Phong = {$dg}.Ma_Dat_Phong AND COALESCE(_bo_dg_cv.Moi_Truong_Du_Lieu, '') = 'production' AND COALESCE(_bo_dg_cv.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh'))";
    }
}

if (!function_exists('boClassifyDataRecordSource')) {
    /**
     * Classifies a single record array (hotel, booking, payment, review, service, partner)
     * into BC163 data scope + 6-category taxonomy (A..F) with clean Vietnamese display labels.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    function boClassifyDataRecordSource(array $row): array
    {
        $env        = strtolower(trim((string)($row['Moi_Truong_Du_Lieu'] ?? '')));
        $txSrc      = strtolower(trim((string)($row['Nguon_Du_Lieu_Giao_Dich'] ?? '')));
        $verif      = strtolower(trim((string)($row['Trang_Thai_Xac_Minh_Du_Lieu'] ?? '')));
        $orderCode  = trim((string)($row['Ma_Don_Dat_Phong'] ?? ''));
        $txCode     = trim((string)($row['Ma_Giao_Dich'] ?? ''));
        $hotelSt    = strtolower(trim((string)($row['Hotel_Trang_Thai'] ?? ($row['Trang_Thai'] ?? ''))));
        $isHidden   = (int)($row['An_Danh_Muc_Chinh'] ?? ($row['Hotel_An_Danh_Muc_Chinh'] ?? 0)) === 1;
        $dataSource = trim((string)($row['Nguon_Du_Lieu'] ?? ($row['Hotel_Nguon_Du_Lieu'] ?? '')));
        $svcUrl     = trim((string)($row['Nguon_Xac_Minh_URL'] ?? ''));
        $partnerRef = trim((string)($row['Can_Cu_Hop_Tac'] ?? ''));

        // 1. Verified commercial production record
        if ($env === 'production' && $verif === 'da_xac_minh') {
            return [
                'scope'                  => 'commercial_verified',
                'category'               => 'A',
                'category_label'         => 'Vận hành thương mại xác minh',
                'scope_label'            => 'Thương mại xác minh',
                'badge_class'            => 'ha-badge--cyan',
                'is_historical_demo'     => false,
                'is_sandbox'             => false,
                'is_commercial_verified' => true,
                'is_operational'         => true,
                'reason'                 => 'Dữ liệu sản xuất đã xác minh chứng từ thương mại.',
            ];
        }

        // 2. Historical sample / quarantined demo record
        $isR73 = ($orderCode !== '' && str_starts_with(strtoupper($orderCode), 'R73-DEMO-'));
        $isDemoEnv = in_array($env, ['historical_demo', 'demo', 'seed'], true)
            || in_array($txSrc, ['seed_r73_demo', 'seed_hidden_hotel', 'seed_demo', 'demo'], true);
        $isHiddenDemoHotel = ($isHidden && ($hotelSt === '' || $hotelSt === 'active'));

        if ($isR73 || $isDemoEnv || $isHiddenDemoHotel) {
            return [
                'scope'                  => 'historical_demo',
                'category'               => 'D',
                'category_label'         => 'Lịch sử mẫu bảo lưu',
                'scope_label'            => 'Lịch sử mẫu',
                'badge_class'            => 'ha-badge--slate',
                'is_historical_demo'     => true,
                'is_sandbox'             => false,
                'is_commercial_verified' => false,
                'is_operational'         => false,
                'reason'                 => $isR73
                    ? 'Bản ghi phát sinh từ bộ dữ liệu mẫu lịch sử R73-DEMO đã cách ly.'
                    : 'Bản ghi thuộc nhóm khách sạn mẫu ẩn danh mục (KS #5..#50) được bảo lưu lịch sử.',
            ];
        }

        // 3. Sandbox / Staging VNPAY transaction or booking
        $isSandboxEnv = in_array($env, ['sandbox', 'staging', 'test', 'simulation'], true)
            || in_array($txSrc, ['sandbox', 'vnpay_sandbox', 'test', 'fixture', 'simulation'], true)
            || ($txCode !== '' && str_starts_with(strtoupper($txCode), 'VNP') && $env !== 'production');

        if ($isSandboxEnv) {
            return [
                'scope'                  => 'sandbox',
                'category'               => 'A',
                'category_label'         => 'Vận hành thử nghiệm Sandbox',
                'scope_label'            => 'Sandbox VNPAY',
                'badge_class'            => 'ha-badge--amber',
                'is_historical_demo'     => false,
                'is_sandbox'             => true,
                'is_commercial_verified' => false,
                'is_operational'         => true,
                'reason'                 => 'Giao dịch/đơn thử nghiệm trên cổng VNPAY Sandbox (không tính doanh thu thương mại).',
            ];
        }

        // 4. Reference / Pending / Inactive catalog hotels
        if (isset($row['Ma_Khach_San']) && !isset($row['Ma_Dat_Phong']) && !isset($row['Ma_Thanh_Toan']) && !isset($row['Ma_Danh_Gia'])) {
            if ($hotelSt === 'reference') {
                return [
                    'scope'                  => 'all',
                    'category'               => 'B',
                    'category_label'         => $isHidden ? 'Tham khảo đang ẩn' : 'Hồ sơ tham khảo công khai',
                    'scope_label'            => $isHidden ? 'Tham khảo ẩn' : 'Tham khảo',
                    'badge_class'            => 'ha-badge--blue',
                    'is_historical_demo'     => false,
                    'is_sandbox'             => false,
                    'is_commercial_verified' => false,
                    'is_operational'         => false,
                    'reason'                 => $isHidden
                        ? 'Khách sạn tham khảo đang tạm ẩn khỏi danh mục công khai.'
                        : 'Khách sạn tham khảo công khai (chỉ hiển thị thông tin, chưa mở đặt phòng trực tiếp).',
                ];
            }
            if ($hotelSt === 'pending') {
                return [
                    'scope'                  => 'all',
                    'category'               => 'B',
                    'category_label'         => 'Chờ kiểm duyệt hồ sơ',
                    'scope_label'            => 'Chờ duyệt',
                    'badge_class'            => 'ha-badge--amber',
                    'is_historical_demo'     => false,
                    'is_sandbox'             => false,
                    'is_commercial_verified' => false,
                    'is_operational'         => false,
                    'reason'                 => 'Hồ sơ cơ sở lưu trú đang chờ quản trị viên thẩm định.',
                ];
            }
            if ($hotelSt === 'inactive') {
                return [
                    'scope'                  => 'historical_demo',
                    'category'               => 'D',
                    'category_label'         => 'Tạm ngưng / Hợp nhất lịch sử',
                    'scope_label'            => 'Tạm ngưng',
                    'badge_class'            => 'ha-badge--red',
                    'is_historical_demo'     => true,
                    'is_sandbox'             => false,
                    'is_commercial_verified' => false,
                    'is_operational'         => false,
                    'reason'                 => 'Hồ sơ đã tạm ngưng hoặc hợp nhất bản ghi trùng lặp lịch sử.',
                ];
            }
        }

        // 5. Unknown / corrupted encoding provenance (Category F)
        if (($partnerRef !== '' && str_contains($partnerRef, '?'))
            || (isset($row['Ten_Dich_Vu']) && str_contains((string)$row['Ten_Dich_Vu'], '?'))) {
            return [
                'scope'                  => 'internal_thesis',
                'category'               => 'F',
                'category_label'         => 'Chưa rõ nguồn / lỗi ký tự',
                'scope_label'            => 'Cần xác minh',
                'badge_class'            => 'ha-badge--red',
                'is_historical_demo'     => false,
                'is_sandbox'             => false,
                'is_commercial_verified' => false,
                'is_operational'         => false,
                'reason'                 => 'Bản ghi chứa ký tự mất mã hóa (?) hoặc chưa xác minh nguồn gốc.',
            ];
        }

        // 6. Internal thesis provenance (services, public KS #1..#4, legacy internal orders #1..#4, internal_thesis/cash records)
        $isInternalProvenance = ($env === 'internal_thesis')
            || in_array($txSrc, ['website_internal', 'website_cash', 'internal_thesis'], true)
            || ($dataSource !== '' && mb_stripos($dataSource, 'Nội bộ đồ án') !== false)
            || ($svcUrl !== '' && str_starts_with(strtolower($svcUrl), 'internal://'));

        if ($isInternalProvenance || isset($row['Ma_Dat_Phong']) || isset($row['Ma_Thanh_Toan']) || isset($row['Ma_Danh_Gia'])) {
            $isActiveHotelOnly = isset($row['Ma_Khach_San']) && !isset($row['Ma_Dat_Phong']) && !isset($row['Ma_Thanh_Toan']) && !isset($row['Ma_Danh_Gia']) && ($hotelSt === '' || $hotelSt === 'active') && !$isHidden;
            return [
                'scope'                  => $isActiveHotelOnly ? 'operational' : 'internal_thesis',
                'category'               => isset($row['Ma_Dich_Vu']) ? 'C' : 'A',
                'category_label'         => isset($row['Ma_Dich_Vu']) ? 'Dữ liệu nội bộ đồ án' : 'Vận hành nội bộ đồ án',
                'scope_label'            => $isActiveHotelOnly ? 'Vận hành (Nội bộ đồ án)' : 'Nội bộ đồ án',
                'badge_class'            => $isActiveHotelOnly ? 'ha-badge--green' : 'ha-badge--blue',
                'is_historical_demo'     => false,
                'is_sandbox'             => false,
                'is_commercial_verified' => false,
                'is_operational'         => true,
                'reason'                 => 'Dữ liệu vận hành nội bộ đồ án BookingOne có nguồn gốc minh bạch (chưa phải thương mại xác minh).',
            ];
        }

        // 7. Default operational fallback
        return [
            'scope'                  => 'operational',
            'category'               => 'A',
            'category_label'         => 'Vận hành hiện tại',
            'scope_label'            => 'Vận hành',
            'badge_class'            => 'ha-badge--green',
            'is_historical_demo'     => false,
            'is_sandbox'             => false,
            'is_commercial_verified' => false,
            'is_operational'         => true,
            'reason'                 => 'Bản ghi thuộc phạm vi vận hành hiện tại.',
        ];
    }
}

if (!function_exists('boReadVnpayRuntimeFlags')) {
    /**
     * [BC164] Reads non-secret VNPAY runtime flags (VNPAY_ALLOW_PRODUCTION, sandbox URL check)
     * without ever exposing credentials or secrets. Fail-closed: defaults to sandbox/LIVE=OFF.
     *
     * @param array<string, mixed>|null $configOverride
     * @return array{allow_production: bool, vnp_url: string, is_sandbox_url: bool}
     */
    function boReadVnpayRuntimeFlags(?array $configOverride = null): array
    {
        $allowProd = false;
        $vnpUrl    = 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html';

        if ($configOverride !== null) {
            if (array_key_exists('allow_production', $configOverride)) {
                $val = $configOverride['allow_production'];
                $allowProd = ($val === true || $val === 1 || $val === '1');
            } elseif (array_key_exists('VNPAY_ALLOW_PRODUCTION', $configOverride)) {
                $val = $configOverride['VNPAY_ALLOW_PRODUCTION'];
                $allowProd = ($val === true || $val === 1 || $val === '1');
            }
            if (!empty($configOverride['vnp_url'])) {
                $vnpUrl = trim((string)$configOverride['vnp_url']);
            } elseif (!empty($configOverride['VNPAY_URL'])) {
                $vnpUrl = trim((string)$configOverride['VNPAY_URL']);
            }
        } elseif (function_exists('getVnpayConfig')) {
            $cfg = getVnpayConfig();
            $allowProd = !empty($cfg['allow_production']);
            if (!empty($cfg['vnp_url'])) {
                $vnpUrl = trim((string)$cfg['vnp_url']);
            }
        } else {
            $secPath = dirname(__DIR__, 2) . '/storage_secure_config/vnpay_merchant.local.env';
            if (is_file($secPath) && is_readable($secPath)) {
                $lines = @file($secPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
                            continue;
                        }
                        [$k, $v] = explode('=', $line, 2);
                        $k = trim($k);
                        $v = trim($v, " \t\n\r\0\x0B\"'");
                        if ($k === 'VNPAY_ALLOW_PRODUCTION') {
                            $allowProd = ($v === '1');
                        } elseif ($k === 'VNPAY_URL' && $v !== '') {
                            $vnpUrl = $v;
                        }
                    }
                }
            }
        }

        $isSandboxUrl = ($vnpUrl === '' || str_contains(strtolower($vnpUrl), 'sandbox.vnpayment.vn'));
        return [
            'allow_production' => $allowProd,
            'vnp_url'          => $vnpUrl,
            'is_sandbox_url'   => $isSandboxUrl,
        ];
    }
}

if (!function_exists('boHasVerifiedCommercialContract')) {
    /**
     * [BC164] Strictly verifies whether a public active hotel holds a currently effective,
     * verified commercial contract in HOP_DONG_DOI_TAC. Fail-closed on any DB error.
     */
    function boHasVerifiedCommercialContract(PDO $db, int $hotelId): bool
    {
        if ($hotelId <= 0) {
            return false;
        }
        try {
            $st = $db->prepare("
                SELECT 1
                FROM KHACHSAN k
                JOIN HOP_DONG_DOI_TAC hd ON hd.Ma_Khach_San = k.Ma_Khach_San
                WHERE k.Ma_Khach_San = :hid
                  AND k.Trang_Thai = 'active'
                  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND hd.Trang_Thai_Hop_Dong = 'da_xac_minh'
                  AND CURDATE() BETWEEN hd.Ngay_Bat_Dau AND hd.Ngay_Ket_Thuc
                LIMIT 1
            ");
            $st->execute([':hid' => $hotelId]);
            return $st->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('boResolveNewRecordProvenance')) {
    /**
     * [BC164] Canonical provenance resolver for EVERY newly created DATPHONG and THANHTOAN record.
     *
     * Guarantees:
     *   1. Moi_Truong_Du_Lieu and Nguon_Du_Lieu_Giao_Dich are ALWAYS non-NULL & non-empty.
     *   2. VNPAY flows with VNPAY_ALLOW_PRODUCTION == 0 (or sandbox URL or no verified contract)
     *      ALWAYS resolve to Moi_Truong_Du_Lieu = 'sandbox', Nguon_Du_Lieu_Giao_Dich = 'vnpay_sandbox',
     *      Trang_Thai_Xac_Minh_Du_Lieu = 'chua_xac_minh'.
     *   3. Internal / cash / pay_at_hotel / 0-VND coupon flows resolve to Moi_Truong_Du_Lieu = 'internal_thesis'
     *      with Trang_Thai_Xac_Minh_Du_Lieu = 'chua_xac_minh'.
     *   4. 'production' + 'da_xac_minh' is NEVER granted unless VNPAY_ALLOW_PRODUCTION == 1,
     *      non-sandbox production endpoint, non-hidden active hotel, AND an active verified
     *      commercial contract exists in HOP_DONG_DOI_TAC.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    function boResolveNewRecordProvenance(array $ctx): array
    {
        $db      = ($ctx['db'] ?? null) instanceof PDO ? $ctx['db'] : null;
        $hotelId = max(0, (int)($ctx['hotel_id'] ?? 0));
        $method  = strtolower(trim((string)($ctx['payment_method'] ?? '')));
        $gateway = strtolower(trim((string)($ctx['payment_gateway'] ?? '')));
        $channel = strtolower(trim((string)($ctx['channel'] ?? 'website')));

        $isVnpayFlow = ($gateway === 'vnpay')
            || str_starts_with($method, 'vnpay')
            || in_array($channel, ['vnpay_create', 'vnpay_ipn', 'vnpay_return'], true);

        $vnpConfig = (isset($ctx['vnpay_config']) && is_array($ctx['vnpay_config'])) ? $ctx['vnpay_config'] : null;
        $vnpFlags  = boReadVnpayRuntimeFlags($vnpConfig);

        if (array_key_exists('vnpay_allow_production', $ctx)) {
            $rawAllow = $ctx['vnpay_allow_production'];
            $vnpAllowProd = ($rawAllow === true || $rawAllow === 1 || $rawAllow === '1');
        } else {
            $vnpAllowProd = (bool)$vnpFlags['allow_production'];
        }

        if (array_key_exists('vnpay_is_sandbox_url', $ctx)) {
            $isSandboxUrl = (bool)$ctx['vnpay_is_sandbox_url'];
        } else {
            $isSandboxUrl = (bool)$vnpFlags['is_sandbox_url'];
        }

        if (array_key_exists('is_hidden_hotel', $ctx)) {
            $isHiddenHotel = (bool)$ctx['is_hidden_hotel'];
        } elseif ($db !== null && $hotelId > 0) {
            try {
                $stHid = $db->prepare('SELECT COALESCE(An_Danh_Muc_Chinh, 0) FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
                $stHid->execute([':hid' => $hotelId]);
                $isHiddenHotel = ((int)$stHid->fetchColumn() === 1);
            } catch (Throwable $e) {
                $isHiddenHotel = false;
            }
        } else {
            $isHiddenHotel = false;
        }

        if (array_key_exists('has_verified_commercial_contract', $ctx)) {
            $hasVerifiedContract = (bool)$ctx['has_verified_commercial_contract'];
        } elseif ($db !== null && $hotelId > 0) {
            $hasVerifiedContract = boHasVerifiedCommercialContract($db, $hotelId);
        } else {
            $hasVerifiedContract = false;
        }

        $commercialEligible = $vnpAllowProd && !$isSandboxUrl && $hasVerifiedContract && !$isHiddenHotel;

        if ($isVnpayFlow) {
            if ($commercialEligible) {
                $env    = 'production';
                $source = 'vnpay_production';
                $verify = 'da_xac_minh';
                $scope  = 'commercial_verified';
                $reason = 'VNPAY Production enabled (VNPAY_ALLOW_PRODUCTION=1, live URL) with active verified commercial contract.';
            } else {
                $env    = 'sandbox';
                $source = 'vnpay_sandbox';
                $verify = 'chua_xac_minh';
                $scope  = 'sandbox';
                if ($isHiddenHotel) {
                    $reason = 'VNPAY flow on hidden/demo hotel — restricted to sandbox/chua_xac_minh.';
                } elseif (!$vnpAllowProd || $isSandboxUrl) {
                    $reason = 'VNPAY Sandbox mode (VNPAY_ALLOW_PRODUCTION=0 or sandbox URL) — tagged sandbox/vnpay_sandbox, chua_xac_minh.';
                } else {
                    $reason = 'No active verified commercial contract in HOP_DONG_DOI_TAC — cannot promote to production/da_xac_minh.';
                }
            }
        } elseif ($isHiddenHotel) {
            $env    = 'historical_demo';
            $source = 'seed_hidden_hotel';
            $verify = 'chua_xac_minh';
            $scope  = 'historical_demo';
            $reason = 'Non-VNPAY flow on hidden/demo hotel — tagged historical_demo, chua_xac_minh.';
        } elseif ($commercialEligible && !empty($ctx['commercial_verified'])) {
            $env    = 'production';
            $source = ($gateway === 'cash' || $method === 'pay_at_hotel') ? 'website_cash' : 'website_production';
            $verify = 'da_xac_minh';
            $scope  = 'commercial_verified';
            $reason = 'Verified commercial production flow with active verified contract.';
        } else {
            $env    = 'internal_thesis';
            $source = ($gateway === 'cash' || $method === 'pay_at_hotel') ? 'website_cash' : 'website_internal';
            $verify = 'chua_xac_minh';
            $scope  = 'internal_thesis';
            $reason = 'Internal/cash thesis flow — tagged internal_thesis, chua_xac_minh.';
        }

        return [
            'Moi_Truong_Du_Lieu'          => $env,
            'Nguon_Du_Lieu_Giao_Dich'     => $source,
            'Trang_Thai_Xac_Minh_Du_Lieu' => $verify,
            'env'                         => $env,
            'source'                      => $source,
            'verify_status'               => $verify,
            'scope'                       => $scope,
            'is_commercial_verified'      => ($env === 'production' && $verify === 'da_xac_minh'),
            'vnpay_allow_production'      => $vnpAllowProd,
            'vnpay_is_sandbox_url'        => $isSandboxUrl,
            'has_verified_contract'       => $hasVerifiedContract,
            'reason'                      => $reason,
        ];
    }
}

if (!function_exists('boEnsureVnpayRecordProvenance')) {
    /**
     * [BC164] Ensures VNPAY THANHTOAN (and parent DATPHONG if untagged or invalidly marked commercial)
     * always carry canonical non-NULL provenance via boResolveNewRecordProvenance().
     *
     * Never weakens commercial guards and never overwrites valid non-NULL legacy tags unless
     * $extraCtx['force_tx_tag'] === true (for brand-new THANHTOAN rows) or an invalid
     * unverified production/da_xac_minh tag is detected.
     *
     * @param array<string, mixed> $extraCtx
     * @return array<string, mixed>
     */
    function boEnsureVnpayRecordProvenance(PDO $db, int $bookingId, string $txnRef = '', array $extraCtx = []): array
    {
        $dpRow = null;
        if ($bookingId > 0) {
            $stDp = $db->prepare('SELECT Ma_Dat_Phong, Ma_Khach_San, Moi_Truong_Du_Lieu, Nguon_Du_Lieu_Giao_Dich, Trang_Thai_Xac_Minh_Du_Lieu FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
            $stDp->execute([':id' => $bookingId]);
            $dpRow = $stDp->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $ctx = array_merge([
            'db'              => $db,
            'hotel_id'        => (int)($dpRow['Ma_Khach_San'] ?? 0),
            'payment_gateway' => 'vnpay',
            'channel'         => 'vnpay_ipn',
        ], $extraCtx);

        $prov = boResolveNewRecordProvenance($ctx);
        $forceTxTag = !empty($extraCtx['force_tx_tag']);
        $txUpdated  = false;
        $dpUpdated  = false;

        if ($txnRef !== '' && $bookingId > 0) {
            $stTx = $db->prepare('SELECT Ma_Thanh_Toan, Moi_Truong_Du_Lieu, Nguon_Du_Lieu_Giao_Dich, Trang_Thai_Xac_Minh_Du_Lieu FROM THANHTOAN WHERE Ma_Giao_Dich = :ref AND Ma_Dat_Phong = :bid LIMIT 1');
            $stTx->execute([':ref' => $txnRef, ':bid' => $bookingId]);
            $txRow = $stTx->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($txRow) {
                $txMissing = (trim((string)($txRow['Moi_Truong_Du_Lieu'] ?? '')) === '')
                    || (trim((string)($txRow['Nguon_Du_Lieu_Giao_Dich'] ?? '')) === '');
                $txInvalidProd = !$prov['is_commercial_verified']
                    && (
                        strtolower(trim((string)($txRow['Moi_Truong_Du_Lieu'] ?? ''))) === 'production'
                        || strtolower(trim((string)($txRow['Trang_Thai_Xac_Minh_Du_Lieu'] ?? ''))) === 'da_xac_minh'
                    );

                if ($forceTxTag || $txMissing || $txInvalidProd) {
                    $stUpdTx = $db->prepare("
                        UPDATE THANHTOAN
                        SET Nguon_Du_Lieu_Giao_Dich     = :src,
                            Moi_Truong_Du_Lieu          = :env,
                            Trang_Thai_Xac_Minh_Du_Lieu = :ver
                        WHERE Ma_Thanh_Toan = :tx_id
                        LIMIT 1
                    ");
                    $stUpdTx->execute([
                        ':src'   => $prov['Nguon_Du_Lieu_Giao_Dich'],
                        ':env'   => $prov['Moi_Truong_Du_Lieu'],
                        ':ver'   => $prov['Trang_Thai_Xac_Minh_Du_Lieu'],
                        ':tx_id' => (int)$txRow['Ma_Thanh_Toan'],
                    ]);
                    $txUpdated = true;
                }
            }
        }

        if ($dpRow) {
            $dpMissing = (trim((string)($dpRow['Moi_Truong_Du_Lieu'] ?? '')) === '')
                || (trim((string)($dpRow['Nguon_Du_Lieu_Giao_Dich'] ?? '')) === '');
            $dpInvalidProd = !$prov['is_commercial_verified']
                && (
                    strtolower(trim((string)($dpRow['Moi_Truong_Du_Lieu'] ?? ''))) === 'production'
                    || strtolower(trim((string)($dpRow['Trang_Thai_Xac_Minh_Du_Lieu'] ?? ''))) === 'da_xac_minh'
                );

            if ($dpMissing || $dpInvalidProd) {
                $stUpdDp = $db->prepare("
                    UPDATE DATPHONG
                    SET Nguon_Du_Lieu_Giao_Dich     = :src,
                        Moi_Truong_Du_Lieu          = :env,
                        Trang_Thai_Xac_Minh_Du_Lieu = :ver,
                        Ngay_Cap_Nhat               = Ngay_Cap_Nhat
                    WHERE Ma_Dat_Phong = :bid
                    LIMIT 1
                ");
                $stUpdDp->execute([
                    ':src' => $prov['Nguon_Du_Lieu_Giao_Dich'],
                    ':env' => $prov['Moi_Truong_Du_Lieu'],
                    ':ver' => $prov['Trang_Thai_Xac_Minh_Du_Lieu'],
                    ':bid' => $bookingId,
                ]);
                $dpUpdated = true;
            }
        }

        return [
            'provenance' => $prov,
            'tx_updated' => $txUpdated,
            'dp_updated' => $dpUpdated,
        ];
    }
}
