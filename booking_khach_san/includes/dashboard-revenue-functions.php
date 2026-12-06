<?php
/**
 * [BC83.2 / BC163] Unified 6-Scope Financial Reporting & Revenue Metrics Engine.
 * Uses canonical includes/data-scope-functions.php predicates without altering any historical records.
 *
 * Official 6 BC163 Scopes:
 *   - operational         : Vận hành hiện tại (KS #1..#4 active public, excluding hidden demo archive)
 *   - internal_thesis     : Dữ liệu nội bộ đồ án (legacy internal bookings on public KS #1..#4)
 *   - historical_demo     : Lịch sử mẫu (hidden KS #5..#50, 116 orders/TX, 19 historical refunds)
 *   - sandbox             : Sandbox VNPAY (staging/test/simulation VNPAY Sandbox orders & TX)
 *   - commercial_verified : Thương mại xác minh (production + da_xac_minh only)
 *   - all                 : Toàn bộ dữ liệu (full reconciliation view)
 *
 * Backward-compatible with legacy mode aliases ('actual'->commercial_verified, 'historical'->historical_demo, 'test'->sandbox).
 */

require_once __DIR__ . '/data-scope-functions.php';

function dashboardDataModeMeta(): array
{
    $out = [];
    foreach (boGetDataScopeOptions() as $key => $opt) {
        $out[$key] = [
            'key'                 => $key,
            'label'               => (string)$opt['label'],
            'short'               => (string)$opt['short_label'],
            'short_label'         => (string)$opt['short_label'],
            'note'                => (string)$opt['description'],
            'description'         => (string)$opt['description'],
            'badge_class'         => (string)$opt['badge_class'],
            'includes_historical' => !empty($opt['includes_historical']),
            'is_commercial_only'  => !empty($opt['is_commercial_only']),
        ];
    }
    return $out;
}

function dashboardNormalizeMode($mode, string $default = 'operational'): string
{
    return boNormalizeDataScope($mode !== null ? (string)$mode : null, $default);
}

function dashboardBookingScopeSql(string $mode, string $alias = 'dp', string $ksAlias = ''): string
{
    $scope = dashboardNormalizeMode($mode, 'operational');
    return boBuildBookingScopeWhere($alias, $ksAlias, $scope);
}

function dashboardChildScopeSql(string $mode, string $alias, string $dpAlias = '', string $ksAlias = '', string $entity = 'payment'): string
{
    $scope = dashboardNormalizeMode($mode, 'operational');
    if ($entity === 'refund') {
        return boBuildRefundScopeWhere($alias, $dpAlias, $ksAlias, $scope);
    }
    return boBuildPaymentScopeWhere($alias, $dpAlias, $ksAlias, $scope);
}

function dashboardRevenueFilter(array $filters, string $dpAlias = 'dp', string $ksAlias = 'k'): array
{
    $rawScope = $filters['scope'] ?? ($filters['mode'] ?? 'operational');
    $scope    = dashboardNormalizeMode($rawScope, 'operational');
    $dp       = boSanitizeSqlAlias($dpAlias, 'dp');
    $ks       = boSanitizeSqlAlias($ksAlias, '');

    $where  = ['1=1', boBuildBookingScopeWhere($dp, $ks, $scope)];
    $params = [];

    if (!empty($filters['hotel_ids']) && is_array($filters['hotel_ids'])) {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $filters['hotel_ids']), static fn(int $v): bool => $v > 0)));
        if (!empty($cleanIds)) {
            $where[] = "{$dp}.Ma_Khach_San IN (" . implode(',', $cleanIds) . ')';
        } else {
            $where[] = '1=0';
        }
    }

    $hotelId = (int)($filters['hotel_id'] ?? 0);
    if ($hotelId > 0) {
        $where[]        = "{$dp}.Ma_Khach_San = :hid";
        $params[':hid'] = $hotelId;
    }

    $from = trim((string)($filters['from_date'] ?? ''));
    $to   = trim((string)($filters['to_date'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where[]       = "DATE({$dp}.Ngay_Tao) >= :fd";
        $params[':fd'] = $from;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where[]       = "DATE({$dp}.Ngay_Tao) <= :td";
        $params[':td'] = $to;
    }

    return [implode(' AND ', $where), $params];
}

function dashboardRunOne(PDO $db, string $sql, array $params = []): array
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

function dashboardPeriodSql(string $grain, string $expr): string
{
    if ($grain === 'day') {
        return "DATE_FORMAT({$expr},'%Y-%m-%d')";
    }
    if ($grain === 'year') {
        return "DATE_FORMAT({$expr},'%Y')";
    }
    return "DATE_FORMAT({$expr},'%Y-%m')";
}

/**
 * Returns exact SQL financial breakdown across all 6 official BC163 scopes
 * respecting optional hotel_id / hotel_ids / from_date / to_date filters.
 *
 * @return array<string, array<string, mixed>>
 */
function getDashboardSixScopeSummary(PDO $db, array $filters = []): array
{
    $meta     = dashboardDataModeMeta();
    $baseCond = ['1=1'];
    $params   = [];

    if (!empty($filters['hotel_ids']) && is_array($filters['hotel_ids'])) {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $filters['hotel_ids']), static fn(int $v): bool => $v > 0)));
        if (!empty($cleanIds)) {
            $baseCond[] = 'dp.Ma_Khach_San IN (' . implode(',', $cleanIds) . ')';
        } else {
            $baseCond[] = '1=0';
        }
    }
    $hotelId = (int)($filters['hotel_id'] ?? 0);
    if ($hotelId > 0) {
        $baseCond[]     = 'dp.Ma_Khach_San = :hid';
        $params[':hid'] = $hotelId;
    }
    $from = trim((string)($filters['from_date'] ?? ''));
    $to   = trim((string)($filters['to_date'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $baseCond[]    = 'DATE(dp.Ngay_Tao) >= :fd';
        $params[':fd'] = $from;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $baseCond[]    = 'DATE(dp.Ngay_Tao) <= :td';
        $params[':td'] = $to;
    }
    $baseWhere = implode(' AND ', $baseCond);

    $out = [];
    foreach ($meta as $scopeKey => $scopeMeta) {
        $dpScope = boBuildBookingScopeWhere('dp', 'k', $scopeKey);
        $ttScope = boBuildPaymentScopeWhere('tt', 'dp', 'k', $scopeKey);
        $htScope = boBuildRefundScopeWhere('ht', 'dp', 'k', $scopeKey);

        $bRow = dashboardRunOne(
            $db,
            "SELECT COUNT(*) AS bookings,
                    COALESCE(SUM(dp.Trang_Thai_Dat_Phong != 'da_huy'), 0) AS valid_bookings,
                    COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS cancelled_count,
                    COALESCE(SUM(dp.Tong_Tien), 0) AS booking_value,
                    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS valid_booking_value,
                    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS cancelled_value
             FROM DATPHONG dp
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$baseWhere} AND {$dpScope}",
            $params
        );

        $svcScopeRow = dashboardRunOne(
            $db,
            "SELECT COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS valid_service_revenue,
                    COUNT(DISTINCT CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Ma_Dat_Phong END) AS service_bookings_count
             FROM DATPHONG_DICHVU dpdv
             JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$baseWhere} AND {$dpScope}",
            $params
        );

        $pRow = dashboardRunOne(
            $db,
            "SELECT COUNT(*) AS payment_rows,
                    COALESCE(SUM(tt.Trang_Thai = 'thanh_cong'), 0) AS paid_count,
                    COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS collected,
                    COALESCE(SUM(tt.Trang_Thai = 'hoan_tien'), 0) AS payment_refund_count,
                    COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'hoan_tien' THEN tt.So_Tien ELSE 0 END), 0) AS payment_refund_value
             FROM THANHTOAN tt
             JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$baseWhere} AND {$dpScope} AND {$ttScope}",
            $params
        );

        $rRow = dashboardRunOne(
            $db,
            "SELECT COALESCE(SUM(ht.Trang_Thai = 'da_hoan_tien'), 0) AS refunded_count,
                    COALESCE(SUM(CASE WHEN ht.Trang_Thai = 'da_hoan_tien' THEN ht.So_Tien_Hoan_Thuc_Te ELSE 0 END), 0) AS refunded_value
             FROM HOANTIEN ht
             JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$baseWhere} AND {$dpScope} AND {$htScope}",
            $params
        );

        $recPayScope  = boBuildPaymentScopeWhere('t3', 'dp', 'k', $scopeKey);
        $recPayScope2 = boBuildPaymentScopeWhere('t3o', 'dp', 'k', $scopeKey);
        $recRefScopeG = boBuildRefundScopeWhere('htg', 'dp', 'k', $scopeKey);
        $recRefScopeR = boBuildRefundScopeWhere('htr', 'dp', 'k', $scopeKey);
        $recRow = dashboardRunOne(
            $db,
            "SELECT COALESCE(SUM(rec_t.rem_amt), 0) AS pending_receivable,
                    COALESCE(SUM(CASE WHEN rec_t.is_overdue = 0 THEN rec_t.rem_amt ELSE 0 END), 0) AS active_receivable,
                    COALESCE(SUM(CASE WHEN rec_t.is_overdue = 1 THEN rec_t.rem_amt ELSE 0 END), 0) AS overdue_receivable,
                    COALESCE(SUM(CASE WHEN rec_t.rem_amt > 0.01 AND rec_t.is_overdue = 0 THEN 1 ELSE 0 END), 0) AS active_receivable_count,
                    COALESCE(SUM(CASE WHEN rec_t.rem_amt > 0.01 AND rec_t.is_overdue = 1 THEN 1 ELSE 0 END), 0) AS overdue_receivable_count
             FROM (
                 SELECT dp.Ma_Dat_Phong,
                        GREATEST(0,
                            dp.Tong_Tien
                            - COALESCE((SELECT SUM(htg.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg WHERE htg.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htg.Trang_Thai = 'da_hoan_tien' AND htg.Loai_Hoan_Tien = 'boi_thuong_uu_dai' AND {$recRefScopeG}), 0)
                            - GREATEST(0,
                                COALESCE((SELECT SUM(t3.So_Tien) FROM THANHTOAN t3 WHERE t3.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t3.Trang_Thai = 'thanh_cong' AND {$recPayScope}), 0)
                                - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien' AND {$recRefScopeR}), 0)
                            )
                        ) AS rem_amt,
                        CASE WHEN dp.Ngay_Tra_Phong < CURDATE()
                               OR (dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(t3o.So_Tien) FROM THANHTOAN t3o WHERE t3o.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t3o.Trang_Thai = 'thanh_cong' AND {$recPayScope2}), 0) <= 0.01)
                             THEN 1 ELSE 0 END AS is_overdue
                 FROM DATPHONG dp
                 JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                 WHERE {$baseWhere} AND {$dpScope} AND dp.Trang_Thai_Dat_Phong != 'da_huy'
             ) rec_t",
            $params
        );

        $collected = round((float)($pRow['collected'] ?? 0), 2);
        $refunded  = round((float)($rRow['refunded_value'] ?? 0), 2);
        $payRefCnt = (int)($pRow['payment_refund_count'] ?? 0);
        $payRefVal = round((float)($pRow['payment_refund_value'] ?? 0), 2);
        $validGmvScope = round((float)($bRow['valid_booking_value'] ?? 0), 2);
        $validSvcScope = round((float)($svcScopeRow['valid_service_revenue'] ?? 0), 2);
        $validRoomScope = round(max(0.0, $validGmvScope - $validSvcScope), 2);

        $out[$scopeKey] = [
            'scope'                   => $scopeKey,
            'label'                   => $scopeMeta['label'],
            'short_label'             => $scopeMeta['short_label'],
            'badge_class'             => $scopeMeta['badge_class'],
            'bookings'                => (int)($bRow['bookings'] ?? 0),
            'valid_bookings'          => (int)($bRow['valid_bookings'] ?? 0),
            'cancelled_count'         => (int)($bRow['cancelled_count'] ?? 0),
            'booking_value'           => round((float)($bRow['booking_value'] ?? 0), 2),
            'valid_booking_value'     => $validGmvScope,
            'valid_room_revenue'      => $validRoomScope,
            'valid_service_revenue'   => $validSvcScope,
            'service_bookings_count'  => (int)($svcScopeRow['service_bookings_count'] ?? 0),
            'cancelled_value'         => round((float)($bRow['cancelled_value'] ?? 0), 2),
            'payment_rows'            => (int)($pRow['payment_rows'] ?? 0),
            'paid_count'              => (int)($pRow['paid_count'] ?? 0),
            'collected'               => $collected,
            'refunded_count'          => (int)($rRow['refunded_count'] ?? 0),
            'refunded'                => $refunded,
            'net_collected'            => round(max(0.0, $collected - $refunded), 2),
            'pending_receivable'       => round((float)($recRow['pending_receivable'] ?? 0), 2),
            'active_receivable'        => round((float)($recRow['active_receivable'] ?? 0), 2),
            'overdue_receivable'       => round((float)($recRow['overdue_receivable'] ?? 0), 2),
            'active_receivable_count'  => (int)($recRow['active_receivable_count'] ?? 0),
            'overdue_receivable_count' => (int)($recRow['overdue_receivable_count'] ?? 0),
            'payment_refund_count'     => $payRefCnt,
            'payment_refund_value'    => $payRefVal,
            'unverified_refund_count' => max(0, $payRefCnt - (int)($rRow['refunded_count'] ?? 0)),
            'unverified_refund_value' => round(max(0.0, $payRefVal - $refunded), 2),
        ];
    }

    return $out;
}

function getDashboardRevenueMetrics(PDO $db, array $filters = []): array
{
    $rawScope = $filters['scope'] ?? ($filters['mode'] ?? 'operational');
    $scope    = dashboardNormalizeMode($rawScope, 'operational');
    $allMeta  = dashboardDataModeMeta();
    $scopeMeta = $allMeta[$scope];

    $rawGrain = (string)($filters['grain'] ?? 'month');
    $grain    = in_array($rawGrain, ['day', 'month', 'year'], true) ? $rawGrain : 'month';

    $normFilters          = $filters;
    $normFilters['scope'] = $scope;
    $normFilters['mode']  = $scope;

    [$where, $params] = dashboardRevenueFilter($normFilters, 'dp', 'k');

    $book = dashboardRunOne(
        $db,
        "SELECT COUNT(*) AS bookings,
                COALESCE(SUM(dp.Tong_Tien), 0) AS booking_value,
                COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS cancelled_count,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS cancelled_value,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS valid_booking_value,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tam_Tinh ELSE 0 END), 0) AS valid_room_subtotal,
                COALESCE(SUM(dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%'), 0) AS r73_demo_count,
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN dp.Tong_Tien ELSE 0 END), 0) AS r73_demo_value,
                COALESCE(SUM(dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%'), 0) AS legacy_may_count,
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%' THEN dp.Tong_Tien ELSE 0 END), 0) AS legacy_may_value
         FROM DATPHONG dp
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where}",
        $params
    );

    // [BC172 / AI-P1-02] Separate aggregated DATPHONG_DICHVU query (zero row multiplication, identical scope)
    $serviceAgg = dashboardRunOne(
        $db,
        "SELECT COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS valid_service_revenue,
                COALESCE(SUM(dpdv.Thanh_Tien), 0) AS all_service_revenue,
                COUNT(DISTINCT CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Ma_Dat_Phong END) AS service_bookings_count,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.So_Luong ELSE 0 END), 0) AS service_items_count
         FROM DATPHONG_DICHVU dpdv
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where}",
        $params
    );

    $childPay = boBuildPaymentScopeWhere('tt', 'dp', 'k', $scope);
    $pay = dashboardRunOne(
        $db,
        "SELECT COUNT(*) AS payment_rows,
                COALESCE(SUM(tt.Trang_Thai = 'thanh_cong'), 0) AS paid_count,
                COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS collected,
                COALESCE(SUM(tt.Trang_Thai = 'hoan_tien'), 0) AS payment_refund_count,
                COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'hoan_tien' THEN tt.So_Tien ELSE 0 END), 0) AS payment_refund_value
         FROM THANHTOAN tt
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where} AND {$childPay}",
        $params
    );

    // Sub-source transparent breakdown inside current filter window (commercial vs sandbox vs internal_thesis vs historical_demo)
    $scopeBreakdown = [];
    foreach (['commercial_verified', 'sandbox', 'internal_thesis', 'historical_demo'] as $subKey) {
        $subDp = boBuildBookingScopeWhere('dp', 'k', $subKey);
        $subTt = boBuildPaymentScopeWhere('tt', 'dp', 'k', $subKey);
        $sbB = dashboardRunOne(
            $db,
            "SELECT COUNT(*) AS bookings,
                    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS valid_gmv
             FROM DATPHONG dp
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$where} AND {$subDp}",
            $params
        );
        $sbP = dashboardRunOne(
            $db,
            "SELECT COALESCE(SUM(tt.Trang_Thai = 'thanh_cong'), 0) AS paid_count,
                    COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS collected
             FROM THANHTOAN tt
             JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$where} AND {$subDp} AND {$subTt}",
            $params
        );
        $scopeBreakdown[$subKey] = [
            'label'      => $allMeta[$subKey]['label'],
            'short'      => $allMeta[$subKey]['short'],
            'bookings'   => (int)($sbB['bookings'] ?? 0),
            'valid_gmv'  => round((float)($sbB['valid_gmv'] ?? 0), 2),
            'paid_count' => (int)($sbP['paid_count'] ?? 0),
            'collected'  => round((float)($sbP['collected'] ?? 0), 2),
        ];
    }

    $refundChild = boBuildRefundScopeWhere('ht', 'dp', 'k', $scope);
    $refund = dashboardRunOne(
        $db,
        "SELECT COUNT(*) AS refund_rows,
                COALESCE(SUM(ht.Trang_Thai = 'da_hoan_tien'), 0) AS refunded_count,
                COALESCE(SUM(CASE WHEN ht.Trang_Thai = 'da_hoan_tien' THEN ht.So_Tien_Hoan_Thuc_Te ELSE 0 END), 0) AS refunded_value
         FROM HOANTIEN ht
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where} AND {$refundChild}",
        $params
    );

    $commissionExtra = $scope === 'commercial_verified'
        ? " AND EXISTS (SELECT 1 FROM THANHTOAN t2 WHERE t2.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t2.Trang_Thai = 'thanh_cong' AND " . boBuildPaymentScopeWhere('t2', 'dp', 'k', 'commercial_verified') . ')'
        : '';
    $commission = dashboardRunOne(
        $db,
        "SELECT COALESCE(SUM(h.Tien_Hoa_Hong_Du_Kien), 0) AS expected_commission,
                COALESCE(SUM(h.Tien_Hoa_Hong_Thuc_Nhan), 0) AS recognized_commission
         FROM HOA_HONG_DON h
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = h.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where} AND dp.Trang_Thai_Dat_Phong != 'da_huy' AND h.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan'{$commissionExtra}",
        $params
    );

    $top = $db->prepare(
        "SELECT dp.Ma_Khach_San, k.Ten_Khach_San,
                COUNT(*) AS bookings,
                COALESCE(SUM(dp.Tong_Tien), 0) AS booking_value,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS valid_booking_value
         FROM DATPHONG dp
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where}
         GROUP BY dp.Ma_Khach_San, k.Ten_Khach_San
         ORDER BY bookings DESC, booking_value DESC
         LIMIT 10"
    );
    $top->execute($params);
    $topHotels = $top->fetchAll(PDO::FETCH_ASSOC);

    $periodBook = dashboardPeriodSql($grain, 'dp.Ngay_Tao');
    $st = $db->prepare(
        "SELECT {$periodBook} AS period,
                COUNT(*) AS bookings,
                COALESCE(SUM(dp.Tong_Tien), 0) AS booking_value,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS valid_booking_value
         FROM DATPHONG dp
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where}
         GROUP BY period
         ORDER BY period"
    );
    $st->execute($params);
    $series = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $series[$r['period']] = [
            'period'              => $r['period'],
            'bookings'            => (int)$r['bookings'],
            'booking_value'       => round((float)$r['booking_value'], 2),
            'valid_booking_value' => round((float)$r['valid_booking_value'], 2),
            'service_revenue'     => 0.0,
            'room_revenue'        => round((float)$r['valid_booking_value'], 2),
            'collected'           => 0.0,
            'refunded'            => 0.0,
            'net_collected'       => 0.0,
        ];
    }

    $stSvcPeriod = $db->prepare(
        "SELECT {$periodBook} AS period,
                COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS service_revenue
         FROM DATPHONG_DICHVU dpdv
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE {$where}
         GROUP BY period
         ORDER BY period"
    );
    $stSvcPeriod->execute($params);
    foreach ($stSvcPeriod->fetchAll(PDO::FETCH_ASSOC) as $srSvc) {
        $p = $srSvc['period'];
        if (isset($series[$p])) {
            $svcAmt = round((float)$srSvc['service_revenue'], 2);
            $series[$p]['service_revenue'] = $svcAmt;
            $series[$p]['room_revenue']    = round(max(0.0, (float)$series[$p]['valid_booking_value'] - $svcAmt), 2);
        }
    }

    $periodPay = dashboardPeriodSql($grain, 'COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)');
    $st = $db->prepare(
        "SELECT {$periodPay} AS period,
                COALESCE(SUM(tt.So_Tien), 0) AS collected
         FROM THANHTOAN tt
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE tt.Trang_Thai = 'thanh_cong' AND {$where} AND {$childPay}
         GROUP BY period
         ORDER BY period"
    );
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $p = $r['period'];
        if (!isset($series[$p])) {
            $series[$p] = ['period' => $p, 'bookings' => 0, 'booking_value' => 0.0, 'valid_booking_value' => 0.0, 'collected' => 0.0, 'refunded' => 0.0, 'net_collected' => 0.0];
        }
        $series[$p]['collected'] = round((float)$r['collected'], 2);
    }

    $periodRef = dashboardPeriodSql($grain, 'COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Yeu_Cau)');
    $st = $db->prepare(
        "SELECT {$periodRef} AS period,
                COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0) AS refunded
         FROM HOANTIEN ht
         JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
         JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
         WHERE ht.Trang_Thai = 'da_hoan_tien' AND {$where} AND {$refundChild}
         GROUP BY period
         ORDER BY period"
    );
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $p = $r['period'];
        if (!isset($series[$p])) {
            $series[$p] = ['period' => $p, 'bookings' => 0, 'booking_value' => 0.0, 'valid_booking_value' => 0.0, 'collected' => 0.0, 'refunded' => 0.0, 'net_collected' => 0.0];
        }
        $series[$p]['refunded'] = round((float)$r['refunded'], 2);
    }
    ksort($series);
    foreach ($series as &$r) {
        $r['net_collected'] = round(max(0.0, $r['collected'] - $r['refunded']), 2);
    }
    unset($r);

    $recPayScope  = boBuildPaymentScopeWhere('t3', 'dp', 'k', $scope);
    $recPayScope2 = boBuildPaymentScopeWhere('t3o', 'dp', 'k', $scope);
    $recRefScopeG = boBuildRefundScopeWhere('htg', 'dp', 'k', $scope);
    $recRefScopeR = boBuildRefundScopeWhere('htr', 'dp', 'k', $scope);
    $recRow = dashboardRunOne(
        $db,
        "SELECT COALESCE(SUM(rec_t.rem_amt), 0) AS pending_receivable,
                COALESCE(SUM(CASE WHEN rec_t.is_overdue = 0 THEN rec_t.rem_amt ELSE 0 END), 0) AS active_receivable,
                COALESCE(SUM(CASE WHEN rec_t.is_overdue = 1 THEN rec_t.rem_amt ELSE 0 END), 0) AS overdue_receivable,
                COALESCE(SUM(CASE WHEN rec_t.rem_amt > 0.01 AND rec_t.is_overdue = 0 THEN 1 ELSE 0 END), 0) AS active_receivable_count,
                COALESCE(SUM(CASE WHEN rec_t.rem_amt > 0.01 AND rec_t.is_overdue = 1 THEN 1 ELSE 0 END), 0) AS overdue_receivable_count
         FROM (
             SELECT dp.Ma_Dat_Phong,
                    GREATEST(0,
                        dp.Tong_Tien
                        - COALESCE((SELECT SUM(htg.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg WHERE htg.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htg.Trang_Thai = 'da_hoan_tien' AND htg.Loai_Hoan_Tien = 'boi_thuong_uu_dai' AND {$recRefScopeG}), 0)
                        - GREATEST(0,
                            COALESCE((SELECT SUM(t3.So_Tien) FROM THANHTOAN t3 WHERE t3.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t3.Trang_Thai = 'thanh_cong' AND {$recPayScope}), 0)
                            - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien' AND {$recRefScopeR}), 0)
                        )
                    ) AS rem_amt,
                    CASE WHEN dp.Ngay_Tra_Phong < CURDATE()
                           OR (dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(t3o.So_Tien) FROM THANHTOAN t3o WHERE t3o.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t3o.Trang_Thai = 'thanh_cong' AND {$recPayScope2}), 0) <= 0.01)
                         THEN 1 ELSE 0 END AS is_overdue
             FROM DATPHONG dp
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$where} AND dp.Trang_Thai_Dat_Phong != 'da_huy'
         ) rec_t",
        $params
    );

    $canPayScope = boBuildPaymentScopeWhere('t4', 'dp', 'k', $scope);
    $canRefScope = boBuildRefundScopeWhere('ht4', 'dp', 'k', $scope);
    $cancelHeldRow = dashboardRunOne(
        $db,
        "SELECT COALESCE(SUM(CASE WHEN t.held_cash > 0.01 THEN 1 ELSE 0 END), 0) AS cancelled_unrefunded_count,
                COALESCE(SUM(CASE WHEN t.held_cash > 0.01 THEN t.held_cash ELSE 0 END), 0) AS cancelled_unrefunded_cash
         FROM (
             SELECT dp.Ma_Dat_Phong,
                    GREATEST(0,
                        COALESCE((SELECT SUM(t4.So_Tien) FROM THANHTOAN t4 WHERE t4.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t4.Trang_Thai = 'thanh_cong' AND {$canPayScope}), 0)
                        - COALESCE((SELECT SUM(ht4.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN ht4 WHERE ht4.Ma_Dat_Phong = dp.Ma_Dat_Phong AND ht4.Trang_Thai = 'da_hoan_tien' AND {$canRefScope}), 0)
                    ) AS held_cash
             FROM DATPHONG dp
             JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
             WHERE {$where} AND dp.Trang_Thai_Dat_Phong = 'da_huy'
         ) t",
        $params
    );

    $collected             = round((float)($pay['collected'] ?? 0), 2);
    $refunded              = round((float)($refund['refunded_value'] ?? 0), 2);
    $paymentRefundCount    = (int)($pay['payment_refund_count'] ?? 0);
    $paymentRefundValue    = round((float)($pay['payment_refund_value'] ?? 0), 2);
    $unverifiedRefundCount = max(0, $paymentRefundCount - (int)($refund['refunded_count'] ?? 0));
    $unverifiedRefundValue = round(max(0.0, $paymentRefundValue - $refunded), 2);
    $bookingsTotal         = (int)($book['bookings'] ?? 0);
    $cancelledCnt          = (int)($book['cancelled_count'] ?? 0);
    $bookingValue          = round((float)($book['booking_value'] ?? 0), 2);
    $validBookingValue     = round((float)($book['valid_booking_value'] ?? 0), 2);
    $validRoomSubtotal     = round((float)($book['valid_room_subtotal'] ?? 0), 2);
    $validServiceRevenue   = round((float)($serviceAgg['valid_service_revenue'] ?? 0), 2);
    $allServiceRevenue     = round((float)($serviceAgg['all_service_revenue'] ?? 0), 2);
    $validRoomRevenue      = round(max(0.0, $validBookingValue - $validServiceRevenue), 2);
    $cancelledVal          = round((float)($book['cancelled_value'] ?? 0), 2);

    return [
        'scope'           => $scope,
        'scope_meta'      => $scopeMeta,
        'mode'            => $scope,
        'mode_meta'       => $scopeMeta,
        'grain'           => $grain,
        'scope_breakdown' => $scopeBreakdown,
        'kpis'            => [
            'bookings'                   => $bookingsTotal,
            'valid_bookings'             => max(0, $bookingsTotal - $cancelledCnt),
            'booking_value'              => $bookingValue,
            'valid_booking_value'        => $validBookingValue,
            'valid_room_revenue'         => $validRoomRevenue,
            'valid_room_subtotal'        => $validRoomSubtotal,
            'valid_service_revenue'      => $validServiceRevenue,
            'all_service_revenue'        => $allServiceRevenue,
            'service_bookings_count'     => (int)($serviceAgg['service_bookings_count'] ?? 0),
            'service_items_count'        => (int)($serviceAgg['service_items_count'] ?? 0),
            'cancelled_count'            => $cancelledCnt,
            'cancelled_value'            => $cancelledVal,
            'pending_receivable'         => round((float)($recRow['pending_receivable'] ?? 0), 2),
            'active_receivable'          => round((float)($recRow['active_receivable'] ?? 0), 2),
            'overdue_receivable'         => round((float)($recRow['overdue_receivable'] ?? 0), 2),
            'active_receivable_count'    => (int)($recRow['active_receivable_count'] ?? 0),
            'overdue_receivable_count'   => (int)($recRow['overdue_receivable_count'] ?? 0),
            'payment_rows'               => (int)($pay['payment_rows'] ?? 0),
            'paid_count'                 => (int)($pay['paid_count'] ?? 0),
            'collected'                  => $collected,
            'refunded_count'             => (int)($refund['refunded_count'] ?? 0),
            'refunded'                   => $refunded,
            'net_collected'              => round(max(0.0, $collected - $refunded), 2),
            'payment_refund_count'       => $paymentRefundCount,
            'payment_refund_value'       => $paymentRefundValue,
            'unverified_refund_count'    => $unverifiedRefundCount,
            'unverified_refund_value'    => $unverifiedRefundValue,
            'r73_demo_count'             => (int)($book['r73_demo_count'] ?? 0),
            'r73_demo_value'             => round((float)($book['r73_demo_value'] ?? 0), 2),
            'legacy_may_count'           => (int)($book['legacy_may_count'] ?? 0),
            'legacy_may_value'           => round((float)($book['legacy_may_value'] ?? 0), 2),
            'expected_commission'        => round((float)($commission['expected_commission'] ?? 0), 2),
            'recognized_commission'      => round((float)($commission['recognized_commission'] ?? 0), 2),
            'cancelled_unrefunded_count' => (int)($cancelHeldRow['cancelled_unrefunded_count'] ?? 0),
            'cancelled_unrefunded_cash'  => round((float)($cancelHeldRow['cancelled_unrefunded_cash'] ?? 0), 2),
            'commercial_paid_count'      => $scopeBreakdown['commercial_verified']['paid_count'],
            'commercial_paid_value'      => $scopeBreakdown['commercial_verified']['collected'],
            'sandbox_paid_count'         => $scopeBreakdown['sandbox']['paid_count'],
            'sandbox_paid_value'         => $scopeBreakdown['sandbox']['collected'],
            'internal_paid_count'        => $scopeBreakdown['internal_thesis']['paid_count'],
            'internal_paid_value'        => $scopeBreakdown['internal_thesis']['collected'],
            'historical_demo_paid_count' => $scopeBreakdown['historical_demo']['paid_count'],
            'historical_demo_paid_value' => $scopeBreakdown['historical_demo']['collected'],
        ],
        'series'          => array_values($series),
        'top_hotels'      => $topHotels,
    ];
}
