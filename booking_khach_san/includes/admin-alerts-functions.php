<?php
/**
 * [BC159 / BC163] includes/admin-alerts-functions.php
 * Unified 4-Tier Management Alert Engine for Operator Operations Center & Super Admin Dashboard.
 *
 * [BC163] Scoped Alerts & Actionable Work Queues Architecture:
 * - Tags EVERY alert deterministically with `alert_scope`:
 *     1) `operational`         : Cảnh báo vận hành hiện tại (active public hotels, operational bookings,
 *                                calendar health, pending moderation, open consultation requests, UTF-8 issues)
 *     2) `historical_archive`  : Lưu trữ & đối soát lịch sử mẫu (hidden KS #5..#50 / R73-DEMO overdue orders,
 *                                hidden expired pending TX, 19 historical refunds, hidden-hotel coupons)
 *     3) `governance_external` : Quản trị thương mại & đối tác (HOP_DONG_DOI_TAC=0, CAU_HINH_HOA_HONG=0,
 *                                0đ verified commercial revenue)
 * - ZERO alerts are hidden or suppressed! Mixed public+hidden buckets are cleanly separated so
 *   operational work queues never suffer R73-DEMO noise while every archive record remains auditable.
 * - Every alert carries: Vietnamese title/description, exact root cause, linked record IDs/summary,
 *   role permission, direct actionable URL (0 dead links, 0 /PTPMMNM/, 0 forbidden links for Operator),
 *   and expected remediation outcome.
 * - Strictly READ-ONLY (0 persistent DB writes). Zero BOM.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

$_admAlertIncDir = __DIR__;
foreach ([
    'data-scope-functions.php',
    'ha-ui-helpers.php',
    'inventory-functions.php',
    'price-functions.php',
    'payment-functions.php',
    'booking-management-functions.php',
] as $_admAlertDep) {
    $_admAlertDepPath = $_admAlertIncDir . '/' . $_admAlertDep;
    if (is_file($_admAlertDepPath)) {
        require_once $_admAlertDepPath;
    }
}
unset($_admAlertIncDir, $_admAlertDep, $_admAlertDepPath);

if (!function_exists('getAdminAlertCategoryOptions')) {
    /**
     * Localized Vietnamese category filter labels for Operator or Super Admin alerts.
     *
     * @param string $scope 'admin' | 'operator'
     * @return array<string, string>
     */
    function getAdminAlertCategoryOptions(string $scope = 'admin'): array
    {
        if (strtolower(trim($scope)) === 'operator') {
            return [
                'consultation' => 'Yêu cầu tư vấn',
                'booking_ops'  => 'Đơn quá hạn & hỗ trợ',
                'moderation'   => 'Kiểm duyệt đối tác & KS',
                'refund'       => 'Hoàn tiền & đối soát',
                'contract'     => 'Hợp đồng đối tác',
                'media_review' => 'Kiểm duyệt ảnh',
            ];
        }

        return [
            'booking_ops'  => 'Đơn quá hạn & vận hành',
            'pricing'      => 'Giá phòng',
            'inventory'    => 'Tồn phòng',
            'finance'      => 'Thanh toán & hoàn tiền',
            'commission'   => 'Hoa hồng',
            'contract'     => 'Hợp đồng đối tác',
            'moderation'   => 'Kiểm duyệt & tư vấn',
            'catalog_data' => 'Dữ liệu danh mục & ảnh',
            'promotion'    => 'Khuyến mãi & mã giảm giá',
        ];
    }
}

if (!function_exists('getAdminAlertScopeOptions')) {
    /**
     * [BC163] Localized Vietnamese labels for the 3 canonical alert scopes.
     *
     * @return array<string, string>
     */
    function getAdminAlertScopeOptions(): array
    {
        return [
            'operational'         => 'Vận hành hiện tại',
            'historical_archive'  => 'Lưu trữ lịch sử mẫu',
            'governance_external' => 'Quản trị thương mại',
        ];
    }
}

if (!function_exists('summarizeAdminAlertsBySeverity')) {
    /**
     * Summarizes alert list counts by 4-tier severity.
     *
     * @return array{total:int, critical:int, action:int, missing_data:int, info:int}
     */
    function summarizeAdminAlertsBySeverity(array $alerts): array
    {
        $summary = [
            'total'        => 0,
            'critical'     => 0,
            'action'       => 0,
            'missing_data' => 0,
            'info'         => 0,
        ];
        foreach ($alerts as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sev = strtolower(trim((string)($item['severity'] ?? 'info')));
            if (!isset($summary[$sev])) {
                $sev = 'info';
            }
            $summary[$sev]++;
            $summary['total']++;
        }
        return $summary;
    }
}

if (!function_exists('summarizeAdminAlertsByScope')) {
    /**
     * [BC163] Summarizes alert list counts by alert_scope.
     *
     * @return array{total:int, operational:int, historical_archive:int, governance_external:int, archive_and_governance:int}
     */
    function summarizeAdminAlertsByScope(array $alerts): array
    {
        $summary = [
            'total'                  => 0,
            'operational'            => 0,
            'historical_archive'     => 0,
            'governance_external'    => 0,
            'archive_and_governance' => 0,
        ];
        foreach ($alerts as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sc = strtolower(trim((string)($item['alert_scope'] ?? 'operational')));
            if (!in_array($sc, ['operational', 'historical_archive', 'governance_external'], true)) {
                $sc = 'operational';
            }
            $summary[$sc]++;
            $summary['total']++;
        }
        $summary['archive_and_governance'] = $summary['historical_archive'] + $summary['governance_external'];
        return $summary;
    }
}

if (!function_exists('_admAlertsFormatIdPreview')) {
    /**
     * Concise Vietnamese preview of linked record IDs (e.g. "Đơn #429", "YC #62, #63, #64").
     */
    function _admAlertsFormatIdPreview(string $prefix, array $ids, int $maxShow = 6): string
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $v): bool => $v > 0)));
        if (empty($clean)) {
            return '';
        }
        sort($clean);
        $shown = array_slice($clean, 0, $maxShow);
        $txt   = $prefix . ' #' . implode(', #', $shown);
        if (count($clean) > $maxShow) {
            $txt .= ' (+' . (count($clean) - $maxShow) . ' khác)';
        }
        return $txt;
    }
}

if (!function_exists('_admAlertsNormalizeAndSort')) {
    /**
     * Deduplicates by `key` (retaining higher severity) and sorts strictly:
     * critical (1) -> action (2) -> missing_data (3) -> info (4).
     */
    function _admAlertsNormalizeAndSort(array $alerts, string $scope = 'admin'): array
    {
        $catLabels   = getAdminAlertCategoryOptions($scope);
        $scopeLabels = getAdminAlertScopeOptions();
        $prioMap     = [
            'critical'     => 1,
            'action'       => 2,
            'missing_data' => 3,
            'info'         => 4,
        ];

        $byKey = [];
        $order = 0;
        foreach ($alerts as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string)($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $sev = strtolower(trim((string)($item['severity'] ?? 'info')));
            if (!isset($prioMap[$sev])) {
                $sev = 'info';
            }
            $cat        = strtolower(trim((string)($item['category'] ?? 'booking_ops')));
            $catLbl     = trim((string)($item['category_label'] ?? ($catLabels[$cat] ?? 'Vận hành hệ thống')));
            $alertScope = strtolower(trim((string)($item['alert_scope'] ?? 'operational')));
            if (!isset($scopeLabels[$alertScope])) {
                $alertScope = 'operational';
            }
            $alertScopeLbl = trim((string)($item['alert_scope_label'] ?? $scopeLabels[$alertScope]));
            $key           = trim((string)($item['key'] ?? ('auto_' . md5($sev . '|' . $title))));

            $norm = [
                'key'               => $key,
                'severity'          => $sev,
                'alert_scope'       => $alertScope,
                'alert_scope_label' => $alertScopeLbl,
                'category'          => $cat,
                'category_label'    => $catLbl,
                'title'             => $title,
                'cause'             => trim((string)($item['cause'] ?? '')),
                'record_summary'    => trim((string)($item['record_summary'] ?? '')),
                'record_ids'        => array_values(array_unique(array_filter(array_map('intval', (array)($item['record_ids'] ?? [])), static fn(int $v): bool => $v > 0))),
                'role_permission'   => trim((string)($item['role_permission'] ?? ($scope === 'operator' ? 'Vận hành · Admin Tổng' : 'Admin Tổng'))),
                'expected_outcome'  => trim((string)($item['expected_outcome'] ?? '')),
                'count'             => max(0, (int)($item['count'] ?? 0)),
                'action_label'      => trim((string)($item['action_label'] ?? '')),
                'action_url'        => trim((string)($item['action_url'] ?? '')),
                'secondary_label'   => trim((string)($item['secondary_label'] ?? '')),
                'secondary_url'     => trim((string)($item['secondary_url'] ?? '')),
                'hotel_ids'         => array_values(array_unique(array_filter(array_map('intval', (array)($item['hotel_ids'] ?? [])), static fn(int $v): bool => $v > 0))),
                'partner_ids'       => array_values(array_unique(array_filter(array_map('intval', (array)($item['partner_ids'] ?? [])), static fn(int $v): bool => $v > 0))),
                '_prio'             => $prioMap[$sev],
                '_order'            => $order++,
            ];

            if (!isset($byKey[$key]) || $norm['_prio'] < $byKey[$key]['_prio']) {
                $byKey[$key] = $norm;
            }
        }

        $list = array_values($byKey);
        usort($list, static function (array $a, array $b): int {
            if ($a['_prio'] !== $b['_prio']) {
                return $a['_prio'] <=> $b['_prio'];
            }
            return $a['_order'] <=> $b['_order'];
        });

        foreach ($list as &$it) {
            unset($it['_prio'], $it['_order']);
        }
        unset($it);

        return $list;
    }
}

if (!function_exists('_admAlertsScanOverdueBookings')) {
    /**
     * Classifies overdue / attention-requiring bookings dynamically from DATPHONG + THANHTOAN,
     * keeping an exact split between active public hotels (operational) and hidden/historical sample hotels.
     */
    function _admAlertsScanOverdueBookings(PDO $db, array $scopedHotelIds = []): array
    {
        $makeBucket = static fn(): array => [
            'total'              => 0,
            'public'             => 0,
            'hidden'             => 0,
            'hotel_ids'          => [],
            'public_hotel_ids'   => [],
            'hidden_hotel_ids'   => [],
            'booking_ids'        => [],
            'public_booking_ids' => [],
            'hidden_booking_ids' => [],
        ];
        $res = [
            'expired_unpaid_holds'     => $makeBucket(),
            'past_stay_paid_pending'   => $makeBucket(),
            'past_stay_unpaid_pending' => $makeBucket(),
            'past_stay_confirmed'      => $makeBucket(),
            'overdue_inhouse'          => $makeBucket(),
        ];

        $whereHotel = '';
        $params     = [];
        if (!empty($scopedHotelIds)) {
            $clean = array_values(array_unique(array_filter(array_map('intval', $scopedHotelIds), static fn(int $v): bool => $v > 0)));
            if (empty($clean)) {
                return $res;
            }
            $ph = [];
            foreach ($clean as $i => $hid) {
                $k = ':hid_' . $i;
                $ph[] = $k;
                $params[$k] = $hid;
            }
            $whereHotel = ' AND dp.Ma_Khach_San IN (' . implode(',', $ph) . ')';
        }

        try {
            $st = $db->prepare("
                SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San,
                       dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                       dp.Ngay_Tra_Phong, dp.Thoi_Han_Giu_Cho,
                       COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) AS Da_Giai_Phong_Giu_Cho,
                       COALESCE(dp.Ma_Xac_Nhan_Khach_San, '') AS Ma_Xac_Nhan_Khach_San,
                       COALESCE(dp.Moi_Truong_Du_Lieu, '') AS Moi_Truong_Du_Lieu,
                       k.Trang_Thai AS KS_Trang_Thai,
                       COALESCE(k.An_Danh_Muc_Chinh, 0) AS KS_Hidden,
                       COALESCE((SELECT SUM(tt.So_Tien) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'thanh_cong'), 0) AS Paid_Sum
                FROM   DATPHONG dp
                JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                WHERE  dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong')
                {$whereHotel}
                ORDER  BY dp.Ma_Dat_Phong ASC
            ");
            $st->execute($params);

            $todayYmd = date('Y-m-d');
            $nowSql   = date('Y-m-d H:i:s');

            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $stCode    = (string)$r['Trang_Thai_Dat_Phong'];
                $payCode   = (string)($r['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan');
                $paidSum   = (float)($r['Paid_Sum'] ?? 0);
                $isPaid    = ($paidSum > 0.01 || in_array($payCode, ['dat_coc', 'da_thanh_toan'], true));
                $coYmd     = substr((string)($r['Ngay_Tra_Phong'] ?? ''), 0, 10);
                $holdRaw   = trim((string)($r['Thoi_Han_Giu_Cho'] ?? ''));
                $released  = ((int)($r['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1);
                $hasConf   = trim((string)($r['Ma_Xac_Nhan_Khach_San'] ?? '')) !== '';
                $isHoldExp = ($holdRaw !== '' && $holdRaw <= $nowSql);
                $stayEnded = ($coYmd !== '' && $coYmd < $todayYmd);
                $ordCode   = (string)($r['Ma_Don_Dat_Phong'] ?? '');
                $envTag    = strtolower(trim((string)($r['Moi_Truong_Du_Lieu'] ?? '')));
                $isHistTag = (str_starts_with($ordCode, 'R73-DEMO-') || in_array($envTag, ['historical_demo', 'demo', 'seed'], true));
                $isPublic  = ((string)$r['KS_Trang_Thai'] === 'active' && (int)$r['KS_Hidden'] === 0 && !$isHistTag);
                $hid       = (int)$r['Ma_Khach_San'];
                $bid       = (int)$r['Ma_Dat_Phong'];

                $bucket = null;
                if ($stCode === 'cho_xac_nhan') {
                    if (!$isPaid && !$released && !$hasConf && $isHoldExp) {
                        $bucket = 'expired_unpaid_holds';
                    } elseif ($stayEnded && $isPaid) {
                        $bucket = 'past_stay_paid_pending';
                    } elseif ($stayEnded && !$isPaid) {
                        $bucket = 'past_stay_unpaid_pending';
                    }
                } elseif ($stCode === 'da_xac_nhan' && $stayEnded) {
                    $bucket = 'past_stay_confirmed';
                } elseif ($stCode === 'da_nhan_phong' && $stayEnded) {
                    $bucket = 'overdue_inhouse';
                }

                if ($bucket !== null) {
                    $res[$bucket]['total']++;
                    $res[$bucket]['hotel_ids'][]   = $hid;
                    $res[$bucket]['booking_ids'][] = $bid;
                    if ($isPublic) {
                        $res[$bucket]['public']++;
                        $res[$bucket]['public_hotel_ids'][]   = $hid;
                        $res[$bucket]['public_booking_ids'][] = $bid;
                    } else {
                        $res[$bucket]['hidden']++;
                        $res[$bucket]['hidden_hotel_ids'][]   = $hid;
                        $res[$bucket]['hidden_booking_ids'][] = $bid;
                    }
                }
            }
        } catch (Throwable $e) {
            // Keep resilient
        }

        return $res;
    }
}

if (!function_exists('_admAlertsScanConsultationRequests')) {
    /**
     * [BC163] Audits open YEU_CAU_DAT_PHONG consultation requests with exact IDs & past-stay counts.
     */
    function _admAlertsScanConsultationRequests(PDO $db, array $scopedHotelIds = [], bool $isScoped = false): array
    {
        $out = [
            'total'           => 0,
            'past_stay_count' => 0,
            'request_ids'     => [],
            'hotel_ids'       => [],
            'lookup_codes'    => [],
        ];
        try {
            $where = "yc.Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')";
            if ($isScoped) {
                $clean = array_values(array_unique(array_filter(array_map('intval', $scopedHotelIds), static fn(int $v): bool => $v > 0)));
                if (empty($clean)) {
                    return $out;
                }
                $where .= ' AND yc.Ma_Khach_San IN (' . implode(',', $clean) . ')';
            }
            $rows = $db->query("
                SELECT yc.Ma_Yeu_Cau, yc.Ma_Tra_Cuu, yc.Ma_Khach_San, yc.Ngay_Tra
                FROM   YEU_CAU_DAT_PHONG yc
                WHERE  {$where}
                ORDER  BY yc.Ma_Yeu_Cau ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            $today = date('Y-m-d');
            foreach ($rows as $r) {
                $out['total']++;
                $out['request_ids'][] = (int)$r['Ma_Yeu_Cau'];
                if ((int)$r['Ma_Khach_San'] > 0) {
                    $out['hotel_ids'][] = (int)$r['Ma_Khach_San'];
                }
                if (!empty($r['Ma_Tra_Cuu'])) {
                    $out['lookup_codes'][] = (string)$r['Ma_Tra_Cuu'];
                }
                $co = substr((string)($r['Ngay_Tra'] ?? ''), 0, 10);
                if ($co !== '' && $co < $today) {
                    $out['past_stay_count']++;
                }
            }
            $out['hotel_ids'] = array_values(array_unique($out['hotel_ids']));
        } catch (Throwable $e) {
            // Keep resilient
        }
        return $out;
    }
}

if (!function_exists('_admAlertsScanAbnormalPendingTxIds')) {
    /**
     * [BC163] Lists exact Ma_Thanh_Toan & Ma_Dat_Phong IDs for expired / cancelled-order cho_thanh_toan TXs.
     */
    function _admAlertsScanAbnormalPendingTxIds(PDO $db, array $hotelIds): array
    {
        $out = [
            'expired_tx_ids'        => [],
            'cancelled_tx_ids'      => [],
            'expired_booking_ids'   => [],
            'cancelled_booking_ids' => [],
            'hotel_ids'             => [],
        ];
        $clean = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn(int $v): bool => $v > 0)));
        if (empty($clean)) {
            return $out;
        }
        try {
            $inH = implode(',', $clean);
            $rows = $db->query("
                SELECT tt.Ma_Thanh_Toan, dp.Ma_Dat_Phong, dp.Ma_Khach_San, dp.Trang_Thai_Dat_Phong,
                       dp.Ngay_Tra_Phong, dp.Thoi_Han_Giu_Cho
                FROM   THANHTOAN tt
                JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
                WHERE  dp.Ma_Khach_San IN ({$inH})
                  AND  tt.Trang_Thai = 'cho_thanh_toan'
                ORDER  BY tt.Ma_Thanh_Toan ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            $today = date('Y-m-d');
            $now   = date('Y-m-d H:i:s');
            foreach ($rows as $r) {
                $st = (string)$r['Trang_Thai_Dat_Phong'];
                $co = substr((string)($r['Ngay_Tra_Phong'] ?? ''), 0, 10);
                $hl = trim((string)($r['Thoi_Han_Giu_Cho'] ?? ''));
                if ($st === 'da_huy') {
                    $out['cancelled_tx_ids'][]      = (int)$r['Ma_Thanh_Toan'];
                    $out['cancelled_booking_ids'][] = (int)$r['Ma_Dat_Phong'];
                    $out['hotel_ids'][]             = (int)$r['Ma_Khach_San'];
                } elseif (($co !== '' && $co < $today) || ($hl !== '' && $hl <= $now)) {
                    $out['expired_tx_ids'][]      = (int)$r['Ma_Thanh_Toan'];
                    $out['expired_booking_ids'][] = (int)$r['Ma_Dat_Phong'];
                    $out['hotel_ids'][]           = (int)$r['Ma_Khach_San'];
                }
            }
            $out['hotel_ids'] = array_values(array_unique($out['hotel_ids']));
        } catch (Throwable $e) {
            // Keep resilient
        }
        return $out;
    }
}

if (!function_exists('_admAlertsScanHistoricalRefunds')) {
    /**
     * [BC163] Splits THANHTOAN.Trang_Thai='hoan_tien' rows by public operational vs hidden historical archive.
     */
    function _admAlertsScanHistoricalRefunds(PDO $db, array $scopedHotelIds = []): array
    {
        $out = [
            'public_cnt'       => 0,
            'public_sum'       => 0.0,
            'public_tx_ids'    => [],
            'public_hotel_ids' => [],
            'hidden_cnt'       => 0,
            'hidden_sum'       => 0.0,
            'hidden_tx_ids'    => [],
            'hidden_hotel_ids' => [],
            'ht_done_cnt'      => 0,
        ];
        try {
            $where = '';
            if (!empty($scopedHotelIds)) {
                $clean = array_values(array_unique(array_filter(array_map('intval', $scopedHotelIds), static fn(int $v): bool => $v > 0)));
                if (empty($clean)) {
                    return $out;
                }
                $where = ' AND dp.Ma_Khach_San IN (' . implode(',', $clean) . ')';
            }
            $rows = $db->query("
                SELECT tt.Ma_Thanh_Toan, tt.So_Tien, dp.Ma_Khach_San, dp.Ma_Don_Dat_Phong,
                       k.Trang_Thai AS ks_st, COALESCE(k.An_Danh_Muc_Chinh, 0) AS ks_hid
                FROM   THANHTOAN tt
                JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
                JOIN   KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
                WHERE  tt.Trang_Thai = 'hoan_tien' {$where}
                ORDER  BY tt.Ma_Thanh_Toan ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $r) {
                $isPub = ((string)$r['ks_st'] === 'active' && (int)$r['ks_hid'] === 0 && !str_starts_with((string)$r['Ma_Don_Dat_Phong'], 'R73-DEMO-'));
                if ($isPub) {
                    $out['public_cnt']++;
                    $out['public_sum']        += (float)$r['So_Tien'];
                    $out['public_tx_ids'][]    = (int)$r['Ma_Thanh_Toan'];
                    $out['public_hotel_ids'][] = (int)$r['Ma_Khach_San'];
                } else {
                    $out['hidden_cnt']++;
                    $out['hidden_sum']        += (float)$r['So_Tien'];
                    $out['hidden_tx_ids'][]    = (int)$r['Ma_Thanh_Toan'];
                    $out['hidden_hotel_ids'][] = (int)$r['Ma_Khach_San'];
                }
            }
            $out['public_hotel_ids'] = array_values(array_unique($out['public_hotel_ids']));
            $out['hidden_hotel_ids'] = array_values(array_unique($out['hidden_hotel_ids']));

            $htSql = "SELECT COUNT(*) FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE ht.Trang_Thai = 'da_hoan_tien' {$where}";
            $out['ht_done_cnt'] = (int)$db->query($htSql)->fetchColumn();
        } catch (Throwable $e) {
            // Keep resilient
        }
        return $out;
    }
}

if (!function_exists('_admAlertsDetectDuplicateRoomPhotos')) {
    /**
     * Detects duplicate-MD5 main room photos among active public room types.
     * Read-only file hash inspection; never modifies files or DB.
     */
    function _admAlertsDetectDuplicateRoomPhotos(PDO $db, array $activePublicHotelIds): array
    {
        $out = ['affected_room_types' => 0, 'duplicate_groups' => 0, 'hotel_ids' => [], 'room_type_ids' => []];
        $clean = array_values(array_unique(array_filter(array_map('intval', $activePublicHotelIds), static fn(int $v): bool => $v > 0)));
        if (empty($clean)) {
            return $out;
        }

        try {
            $ph = [];
            $params = [];
            foreach ($clean as $i => $hid) {
                $k = ':h_' . $i;
                $ph[] = $k;
                $params[$k] = $hid;
            }
            $st = $db->prepare("
                SELECT alp.Ma_Anh, alp.Ma_Loai_Phong, alp.Duong_Dan_Anh, lp.Ma_Khach_San
                FROM   ANH_LOAI_PHONG alp
                JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = alp.Ma_Loai_Phong
                LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                       ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(alp.Duong_Dan_Anh, '\\\\', '/'))
                WHERE  lp.Ma_Khach_San IN (" . implode(',', $ph) . ")
                  AND  lp.Trang_Thai = 'active'
                  AND  alp.La_Anh_Chinh = 1
                  AND  COALESCE(q.Trang_Thai_Trung_Lap, '') <> 'thu_vien_dung_chung_hop_le'
                  AND  COALESCE(q.Cho_Phep_Tai_Su_Dung_Lien_KS, 0) = 0
                  AND  COALESCE(q.Vai_Tro_Anh, 'real_room_photo') NOT IN ('shared_room_illustration', 'shared_bed_illustration')
                  AND  TRIM(LEADING '/' FROM REPLACE(alp.Duong_Dan_Anh, '\\\\', '/')) NOT LIKE 'assets/images/room_library/%'
                ORDER  BY lp.Ma_Khach_San ASC, alp.Ma_Loai_Phong ASC, alp.Ma_Anh ASC
            ");
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            $appRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR;
            $byMd5 = [];
            foreach ($rows as $r) {
                $rel = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, (string)($r['Duong_Dan_Anh'] ?? '')), DIRECTORY_SEPARATOR);
                if ($rel === '') {
                    continue;
                }
                $abs = $appRoot . $rel;
                if (!is_file($abs)) {
                    continue;
                }
                $hash = @md5_file($abs);
                if (!is_string($hash) || $hash === '') {
                    continue;
                }
                $byMd5[$hash][] = [
                    'room_id'  => (int)$r['Ma_Loai_Phong'],
                    'hotel_id' => (int)$r['Ma_Khach_San'],
                ];
            }

            $dupRoomIds = [];
            $dupHotelIds = [];
            $dupGroups = 0;
            foreach ($byMd5 as $grp) {
                $distinctRooms = array_values(array_unique(array_column($grp, 'room_id')));
                if (count($distinctRooms) > 1) {
                    $dupGroups++;
                    foreach ($grp as $g) {
                        $dupRoomIds[]  = $g['room_id'];
                        $dupHotelIds[] = $g['hotel_id'];
                    }
                }
            }
            $dupRoomIds  = array_values(array_unique($dupRoomIds));
            $dupHotelIds = array_values(array_unique($dupHotelIds));

            $out['affected_room_types'] = count($dupRoomIds);
            $out['duplicate_groups']    = $dupGroups;
            $out['room_type_ids']       = $dupRoomIds;
            $out['hotel_ids']           = $dupHotelIds;
        } catch (Throwable $e) {
            // Keep resilient
        }

        return $out;
    }
}

if (!function_exists('_admAlertsDetectDuplicateHotelCovers')) {
    /**
     * [BC176 Governance v2.2] Detects invalid duplicate hotel cover images across hotels
     * (exact SHA-256 duplicate covers or covers flagged as duplicate/pHash collision in QUAN_TRI_BAN_QUYEN_ANH).
     * Hotel covers are NEVER exempt as shared room library assets. Read-only.
     */
    function _admAlertsDetectDuplicateHotelCovers(PDO $db, ?array $scopedHotelIds = null): array
    {
        $out = ['affected_hotels' => 0, 'duplicate_groups' => 0, 'hotel_ids' => []];
        try {
            $scopeWhere = '';
            $params     = [];
            if (is_array($scopedHotelIds)) {
                $clean = array_values(array_unique(array_filter(array_map('intval', $scopedHotelIds), static fn(int $v): bool => $v > 0)));
                if (empty($clean)) {
                    return $out;
                }
                $ph = [];
                foreach ($clean as $i => $hid) {
                    $k = ':ch_' . $i;
                    $ph[] = $k;
                    $params[$k] = $hid;
                }
                $scopeWhere = 'WHERE k.Ma_Khach_San IN (' . implode(',', $ph) . ')';
            }

            $st = $db->prepare("
                SELECT k.Ma_Khach_San,
                       q.Sha256_Hash,
                       q.Trang_Thai_Trung_Lap,
                       q.Nhom_Trung_Phash
                FROM   KHACHSAN k
                JOIN   ANH_KHACHSAN ak
                       ON ak.Ma_Anh = (
                           SELECT ak2.Ma_Anh
                           FROM   ANH_KHACHSAN ak2
                           WHERE  ak2.Ma_Khach_San = k.Ma_Khach_San
                           ORDER  BY COALESCE(ak2.La_Anh_Chinh, 0) DESC, ak2.Thu_Tu_Hien_Thi ASC, ak2.Ma_Anh ASC
                           LIMIT  1
                       )
                JOIN   QUAN_TRI_BAN_QUYEN_ANH q
                       ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(ak.Duong_Dan_Anh, '\\\\', '/'))
                {$scopeWhere}
            ");
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            $bySha   = [];
            $flagged = [];
            foreach ($rows as $r) {
                $hid = (int)$r['Ma_Khach_San'];
                $sha = strtolower(trim((string)($r['Sha256_Hash'] ?? '')));
                if ($sha !== '') {
                    $bySha[$sha][] = $hid;
                }
                if (($r['Trang_Thai_Trung_Lap'] ?? '') === 'trung_lap_can_thay' || trim((string)($r['Nhom_Trung_Phash'] ?? '')) !== '') {
                    $flagged[] = $hid;
                }
            }

            $dupHotelIds = $flagged;
            $dupGroups   = 0;
            foreach ($bySha as $hids) {
                $uniq = array_values(array_unique($hids));
                if (count($uniq) > 1) {
                    $dupGroups++;
                    foreach ($uniq as $uh) {
                        $dupHotelIds[] = $uh;
                    }
                }
            }
            $dupHotelIds = array_values(array_unique($dupHotelIds));
            if ($dupGroups === 0 && !empty($dupHotelIds)) {
                $dupGroups = 1;
            }
            $out['affected_hotels']  = count($dupHotelIds);
            $out['duplicate_groups'] = $dupGroups;
            $out['hotel_ids']        = $dupHotelIds;
        } catch (Throwable $e) {
            // Keep resilient
        }

        return $out;
    }
}

if (!function_exists('getOperatorOperationalAlerts')) {
    /**
     * Operator Operations Center 4-tier alerts, cleanly separated into:
     *   - operational         : Public overdue orders, open consultations, pending hotels/partners, open refunds, image reviews
     *   - historical_archive  : Quarantined R73-DEMO / hidden KS #5..#50 overdue archive & 19 historical refunds
     *   - governance_external : Missing signed commercial partner contracts
     *
     * STRICTLY Operator-permitted queues & URLs ONLY:
     * ZERO pricing, inventory, catalog-admin, user-admin, or Admin-only URLs!
     */
    function getOperatorOperationalAlerts(PDO $db): array
    {
        $baseUrl = defined('BASE_URL') ? BASE_URL : '/';
        $alerts  = [];
        $catLbls = getAdminAlertCategoryOptions('operator');

        // 1. Overdue bookings & hold lifecycle (strictly linking to Operator's admin/ho-tro-don/)
        $ov = _admAlertsScanOverdueBookings($db);

        // 1a. Paid past-stay pending (public -> operational; hidden -> historical_archive)
        if ($ov['past_stay_paid_pending']['public'] > 0) {
            $pub = $ov['past_stay_paid_pending']['public'];
            $alerts[] = [
                'key'              => 'ops.overdue_paid_pending',
                'severity'         => 'critical',
                'alert_scope'      => 'operational',
                'category'         => 'booking_ops',
                'category_label'   => $catLbls['booking_ops'],
                'title'            => 'Có ' . $pub . ' đơn khách sạn công khai đã đặt cọc/thanh toán nhưng quá ngày trả phòng chưa xác nhận',
                'cause'            => 'Đơn đã phát sinh thanh toán cọc nên được bảo vệ tuyệt đối khỏi tự động hủy; cần đối soát hỗ trợ hủy hoặc hoàn cọc theo quy trình.',
                'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['past_stay_paid_pending']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['past_stay_paid_pending']['public_hotel_ids']) . ')',
                'record_ids'       => $ov['past_stay_paid_pending']['public_booking_ids'],
                'role_permission'  => 'Vận hành · Admin Tổng (đơn bảo vệ có đặt cọc)',
                'expected_outcome' => 'Đối soát hủy/hoàn cọc đúng quy trình sẽ đóng vòng đời đơn và gỡ cảnh báo khẩn cấp.',
                'count'            => $pub,
                'action_label'     => 'Xử lý tại Hỗ trợ đơn',
                'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=operational&overdue=1',
                'hotel_ids'        => $ov['past_stay_paid_pending']['public_hotel_ids'],
            ];
        }

        // 1b. Overdue in-house (public -> operational critical; hidden R73-DEMO -> historical_archive)
        if ($ov['overdue_inhouse']['public'] > 0) {
            $pub = $ov['overdue_inhouse']['public'];
            $alerts[] = [
                'key'              => 'ops.overdue_inhouse_public',
                'severity'         => 'critical',
                'alert_scope'      => 'operational',
                'category'         => 'booking_ops',
                'category_label'   => $catLbls['booking_ops'],
                'title'            => 'Có ' . $pub . ' đơn đang lưu trú trên khách sạn công khai đã quá ngày trả phòng chưa Check-out',
                'cause'            => 'Khách đang ở trạng thái Đang lưu trú quá ngày trả phòng dự kiến trên khách sạn mở bán công khai; cần liên hệ lễ tân xác nhận Check-out.',
                'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['overdue_inhouse']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['overdue_inhouse']['public_hotel_ids']) . ')',
                'record_ids'       => $ov['overdue_inhouse']['public_booking_ids'],
                'role_permission'  => 'Vận hành · Quản trị KS · Admin Tổng',
                'expected_outcome' => 'Hoàn tất Check-out đóng vòng đời lưu trú và giải phóng trạng thái quá hạn.',
                'count'            => $pub,
                'action_label'     => 'Xử lý đơn quá hạn',
                'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=operational&overdue=1',
                'hotel_ids'        => $ov['overdue_inhouse']['public_hotel_ids'],
            ];
        }
        if ($ov['overdue_inhouse']['hidden'] > 0) {
            $hid = $ov['overdue_inhouse']['hidden'];
            $alerts[] = [
                'key'              => 'ops.overdue_inhouse',
                'severity'         => 'action',
                'alert_scope'      => 'historical_archive',
                'category'         => 'booking_ops',
                'category_label'   => $catLbls['booking_ops'],
                'title'            => 'Lưu trữ mẫu: ' . $hid . ' đơn đang lưu trú quá hạn thuộc nhóm R73-DEMO ẩn danh mục',
                'cause'            => 'Toàn bộ ' . $hid . ' đơn thuộc các khách sạn mẫu đã ẩn khỏi danh mục công khai (không ảnh hưởng vận hành hiện tại); giữ nguyên để bảo toàn lịch sử đối soát.',
                'record_summary'   => _admAlertsFormatIdPreview('Đơn mẫu', $ov['overdue_inhouse']['hidden_booking_ids']) . ' (' . count(array_unique($ov['overdue_inhouse']['hidden_hotel_ids'])) . ' KS ẩn)',
                'record_ids'       => $ov['overdue_inhouse']['hidden_booking_ids'],
                'role_permission'  => 'Vận hành · Admin Tổng (chỉ đối soát lưu trữ)',
                'expected_outcome' => 'Đã cách ly khỏi hàng đợi vận hành hằng ngày; tra cứu riêng tại phạm vi Lịch sử mẫu.',
                'count'            => $hid,
                'action_label'     => 'Xem kho lịch sử mẫu',
                'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=historical_demo&overdue=1',
                'hotel_ids'        => $ov['overdue_inhouse']['hidden_hotel_ids'],
            ];
        }

        // 2. Open refund requests (HOANTIEN)
        try {
            $openRefunds = (int)$db->query("
                SELECT COUNT(*) FROM HOANTIEN
                WHERE Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan')
            ")->fetchColumn();
            if ($openRefunds > 0) {
                $alerts[] = [
                    'key'              => 'ops.refunds_open',
                    'severity'         => 'critical',
                    'alert_scope'      => 'operational',
                    'category'         => 'refund',
                    'category_label'   => $catLbls['refund'],
                    'title'            => 'Có ' . $openRefunds . ' yêu cầu hoàn tiền đang chờ xử lý / chờ chi hoàn',
                    'cause'            => 'Hàng đợi hoàn tiền có yêu cầu từ khách hàng cần Nhân viên vận hành kiểm tra chứng từ và cập nhật quyết định.',
                    'record_summary'   => $openRefunds . ' yêu cầu mở tại hàng đợi hoàn tiền',
                    'role_permission'  => 'Vận hành · Admin Tổng',
                    'expected_outcome' => 'Phê duyệt/từ chối và ghi nhận chứng từ hoàn tiền sẽ đóng yêu cầu và gỡ cảnh báo.',
                    'count'            => $openRefunds,
                    'action_label'     => 'Mở hàng đợi hoàn tiền',
                    'action_url'       => $baseUrl . 'admin/hoan-tien/?status=cho_xu_ly',
                ];
            }
        } catch (Throwable $e) {
        }

        // 3. Open consultation / booking requests (YEU_CAU_DAT_PHONG — exact row audit)
        $ycInfo = _admAlertsScanConsultationRequests($db);
        if ($ycInfo['total'] > 0) {
            $pastTxt = $ycInfo['past_stay_count'] > 0
                ? (' Trong đó ' . $ycInfo['past_stay_count'] . '/' . $ycInfo['total'] . ' yêu cầu có ngày lưu trú dự kiến đã qua, cần liên hệ khách chốt đổi ngày hoặc đóng yêu cầu.')
                : '';
            $alerts[] = [
                'key'              => 'ops.consultation_open',
                'severity'         => 'action',
                'alert_scope'      => 'operational',
                'category'         => 'consultation',
                'category_label'   => $catLbls['consultation'],
                'title'            => 'Có ' . $ycInfo['total'] . ' yêu cầu đặt phòng / tư vấn đang mở cần liên hệ khách',
                'cause'            => 'Các yêu cầu tư vấn trên khách sạn tham khảo công khai đang ở trạng thái Chờ xử lý / Đang liên hệ.' . $pastTxt,
                'record_summary'   => _admAlertsFormatIdPreview('YC', $ycInfo['request_ids']) . ' (' . _admAlertsFormatIdPreview('KS tham khảo', $ycInfo['hotel_ids']) . ')',
                'record_ids'       => $ycInfo['request_ids'],
                'role_permission'  => 'Vận hành · Admin Tổng',
                'expected_outcome' => 'Liên hệ khách và chuyển trạng thái Đã xác nhận (kèm bằng chứng) hoặc Từ chối sẽ tự động gỡ cảnh báo.',
                'count'            => $ycInfo['total'],
                'action_label'     => 'Xử lý yêu cầu tư vấn',
                'action_url'       => $baseUrl . 'admin/yeu-cau-dat-phong/?status=cho_xu_ly',
                'hotel_ids'        => $ycInfo['hotel_ids'],
            ];
        }

        // 4. Expired unpaid holds (operational public, e.g. #465)
        if ($ov['expired_unpaid_holds']['public'] > 0) {
            $pub = $ov['expired_unpaid_holds']['public'];
            $alerts[] = [
                'key'              => 'ops.expired_unpaid_holds',
                'severity'         => 'action',
                'alert_scope'      => 'operational',
                'category'         => 'booking_ops',
                'category_label'   => $catLbls['booking_ops'],
                'title'            => 'Có ' . $pub . ' đơn giữ chỗ chưa thanh toán đã hết hạn giữ phòng trên khách sạn công khai',
                'cause'            => 'Đơn chưa phát sinh thanh toán đã quá thời hạn giữ chỗ (tác vụ quét tự động đang tạm tắt để bảo toàn mẫu kiểm thử); cần rà soát hủy hoặc giải phóng giữ chỗ khi được phê duyệt.',
                'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['expired_unpaid_holds']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['expired_unpaid_holds']['public_hotel_ids']) . ')',
                'record_ids'       => $ov['expired_unpaid_holds']['public_booking_ids'],
                'role_permission'  => 'Vận hành · Admin Tổng (giải phóng có kiểm soát)',
                'expected_outcome' => 'Giải phóng giữ chỗ hết hạn trả lại phòng trống vào lịch tồn phòng và gỡ cảnh báo.',
                'count'            => $pub,
                'action_label'     => 'Xem đơn quá hạn',
                'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=operational&overdue=1',
                'hotel_ids'        => $ov['expired_unpaid_holds']['public_hotel_ids'],
            ];
        }

        // 5. Past-stay confirmed & unpaid pending — cleanly split into Operational (public) vs Historical Archive (hidden)
        $pastPubCount = $ov['past_stay_confirmed']['public'] + $ov['past_stay_unpaid_pending']['public'];
        if ($pastPubCount > 0) {
            $pubIds   = array_merge($ov['past_stay_confirmed']['public_booking_ids'], $ov['past_stay_unpaid_pending']['public_booking_ids']);
            $pubHids  = array_merge($ov['past_stay_confirmed']['public_hotel_ids'], $ov['past_stay_unpaid_pending']['public_hotel_ids']);
            $alerts[] = [
                'key'              => 'ops.overdue_past_stay_public',
                'severity'         => 'action',
                'alert_scope'      => 'operational',
                'category'         => 'booking_ops',
                'category_label'   => $catLbls['booking_ops'],
                'title'            => 'Có ' . $pastPubCount . ' đơn trên khách sạn công khai đã qua ngày lưu trú cần đối soát',
                'cause'            => 'Gồm ' . $ov['past_stay_confirmed']['public'] . ' đơn Đã xác nhận chưa nhận phòng và ' . $ov['past_stay_unpaid_pending']['public'] . ' đơn Chờ xác nhận chưa thanh toán đã qua ngày trả phòng trên khách sạn công khai.',
                'record_summary'   => _admAlertsFormatIdPreview('Đơn', $pubIds) . ' (' . _admAlertsFormatIdPreview('KS', $pubHids) . ')',
                'record_ids'       => $pubIds,
                'role_permission'  => 'Vận hành · Quản trị KS · Admin Tổng',
                'expected_outcome' => 'Đóng trạng thái Khách không đến hoặc từ chối đơn quá hạn chưa thanh toán để làm sạch hàng đợi vận hành.',
                'count'            => $pastPubCount,
                'action_label'     => 'Hỗ trợ đơn công khai',
                'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=operational&overdue=1',
                'hotel_ids'        => $pubHids,
            ];
        }

        $pastHidCount = $ov['past_stay_confirmed']['hidden'] + $ov['past_stay_unpaid_pending']['hidden'] + $ov['past_stay_paid_pending']['hidden'] + $ov['expired_unpaid_holds']['hidden'];
        if ($pastHidCount > 0) {
            $hidIds = array_merge(
                $ov['past_stay_confirmed']['hidden_booking_ids'],
                $ov['past_stay_unpaid_pending']['hidden_booking_ids'],
                $ov['past_stay_paid_pending']['hidden_booking_ids'],
                $ov['expired_unpaid_holds']['hidden_booking_ids']
            );
            $hidHids = array_merge(
                $ov['past_stay_confirmed']['hidden_hotel_ids'],
                $ov['past_stay_unpaid_pending']['hidden_hotel_ids'],
                $ov['past_stay_paid_pending']['hidden_hotel_ids'],
                $ov['expired_unpaid_holds']['hidden_hotel_ids']
            );
            $alerts[] = [
                'key'              => 'ops.overdue_past_stay_historical',
                'severity'         => 'action',
                'alert_scope'      => 'historical_archive',
                'category'         => 'booking_ops',
                'category_label'   => $catLbls['booking_ops'],
                'title'            => 'Lưu trữ mẫu: ' . $pastHidCount . ' đơn lịch sử mẫu đã qua ngày lưu trú (R73-DEMO / KS ẩn)',
                'cause'            => 'Bao gồm ' . $ov['past_stay_confirmed']['hidden'] . ' đơn Đã xác nhận và ' . $ov['past_stay_unpaid_pending']['hidden'] . ' đơn Chờ xác nhận thuộc kho lịch sử mẫu ẩn danh mục; bảo toàn nguyên trạng cho đối soát tài chính lịch sử.',
                'record_summary'   => _admAlertsFormatIdPreview('Đơn mẫu', $hidIds) . ' (' . count(array_unique($hidHids)) . ' KS ẩn)',
                'record_ids'       => $hidIds,
                'role_permission'  => 'Vận hành · Admin Tổng (chỉ tra cứu đối soát)',
                'expected_outcome' => 'Đã tách biệt khỏi hàng đợi vận hành hằng ngày; tra cứu riêng tại phạm vi Lịch sử mẫu.',
                'count'            => $pastHidCount,
                'action_label'     => 'Đối soát lịch sử mẫu',
                'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=historical_demo&overdue=1',
                'hotel_ids'        => $hidHids,
            ];
        }

        // 6. Pending hotels awaiting moderation (KHACHSAN.Trang_Thai = 'pending')
        try {
            $pendingHotels = array_map('intval', $db->query("SELECT Ma_Khach_San FROM KHACHSAN WHERE Trang_Thai = 'pending' ORDER BY Ma_Khach_San ASC")->fetchAll(PDO::FETCH_COLUMN));
            $cntPendingKs  = count($pendingHotels);
            if ($cntPendingKs > 0) {
                $alerts[] = [
                    'key'              => 'ops.hotels_pending_moderation',
                    'severity'         => 'action',
                    'alert_scope'      => 'operational',
                    'category'         => 'moderation',
                    'category_label'   => $catLbls['moderation'],
                    'title'            => 'Có ' . $cntPendingKs . ' cơ sở lưu trú đang chờ kiểm duyệt hồ sơ',
                    'cause'            => 'Các cơ sở này chưa gắn hồ sơ đối tác pháp lý hoặc chưa xác minh đầy đủ nên không tự động kích hoạt mở bán.',
                    'record_summary'   => _admAlertsFormatIdPreview('KS chờ duyệt', $pendingHotels),
                    'record_ids'       => $pendingHotels,
                    'role_permission'  => 'Vận hành · Admin Tổng',
                    'expected_outcome' => 'Yêu cầu bổ sung hồ sơ, chuyển Tham khảo hoặc từ chối sau khi thẩm định để làm sạch hàng đợi.',
                    'count'            => $cntPendingKs,
                    'action_label'     => 'Kiểm duyệt khách sạn',
                    'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/?tab=hotels&status=pending',
                    'hotel_ids'        => $pendingHotels,
                ];
            }
        } catch (Throwable $e) {
        }

        // 7. Pending partner onboarding applications (YEU_CAU_HOP_TAC)
        try {
            $pendingPartnerApps = (int)$db->query("
                SELECT COUNT(*) FROM YEU_CAU_HOP_TAC
                WHERE Trang_Thai IN ('pending', 'moi_tiep_nhan', 'dang_xac_minh', 'can_bo_sung')
            ")->fetchColumn();
            if ($pendingPartnerApps > 0) {
                $alerts[] = [
                    'key'              => 'ops.partners_pending_applications',
                    'severity'         => 'action',
                    'alert_scope'      => 'operational',
                    'category'         => 'moderation',
                    'category_label'   => $catLbls['moderation'],
                    'title'            => 'Có ' . $pendingPartnerApps . ' hồ sơ đăng ký hợp tác đối tác đang chờ duyệt',
                    'cause'            => 'Đối tác mới gửi hồ sơ đăng ký mở bán trên BookingOne; cần thẩm định thông tin pháp lý và phản hồi.',
                    'record_summary'   => $pendingPartnerApps . ' hồ sơ đăng ký hợp tác',
                    'role_permission'  => 'Vận hành · Admin Tổng',
                    'expected_outcome' => 'Phê duyệt cấp quyền hoặc yêu cầu bổ sung hồ sơ sẽ gỡ cảnh báo.',
                    'count'            => $pendingPartnerApps,
                    'action_label'     => 'Xem hồ sơ đăng ký',
                    'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/?tab=applications',
                ];
            }
        } catch (Throwable $e) {
        }

        // 8. Contracts awaiting review / partner signing (HOP_DONG_DOI_TAC)
        try {
            $hdStats = $db->query("
                SELECT
                    SUM(CASE WHEN Trang_Thai_Hop_Dong = 'doi_tac_da_chap_thuan' THEN 1 ELSE 0 END) AS wait_verify,
                    SUM(CASE WHEN Trang_Thai_Hop_Dong IN ('ban_thao', 'cho_doi_tac_ky') THEN 1 ELSE 0 END) AS wait_sign,
                    SUM(CASE WHEN Trang_Thai_Hop_Dong = 'da_xac_minh' AND Ngay_Ket_Thuc >= CURDATE() THEN 1 ELSE 0 END) AS active_verified
                FROM HOP_DONG_DOI_TAC
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
            $waitVerify = (int)($hdStats['wait_verify'] ?? 0);
            $waitSign   = (int)($hdStats['wait_sign'] ?? 0);
            $actVer     = (int)($hdStats['active_verified'] ?? 0);

            if ($waitVerify > 0) {
                $alerts[] = [
                    'key'              => 'ops.contracts_awaiting_verify',
                    'severity'         => 'action',
                    'alert_scope'      => 'operational',
                    'category'         => 'contract',
                    'category_label'   => $catLbls['contract'],
                    'title'            => 'Có ' . $waitVerify . ' hợp đồng đối tác đã ký chờ rà soát & trình Admin xác minh',
                    'cause'            => 'Đối tác đã chấp thuận điều khoản hợp đồng điện tử; cần kiểm tra tính toàn vẹn hồ sơ để chuyển Admin Tổng xác minh hiệu lực.',
                    'record_summary'   => $waitVerify . ' hợp đồng chờ xác minh',
                    'role_permission'  => 'Vận hành (rà soát) · Admin Tổng (xác minh)',
                    'expected_outcome' => 'Admin Tổng xác minh hợp đồng sẽ kích hoạt trạng thái hiệu lực thương mại.',
                    'count'            => $waitVerify,
                    'action_label'     => 'Mở quản lý hợp đồng',
                    'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php?status=doi_tac_da_chap_thuan',
                ];
            }
            if ($waitSign > 0) {
                $alerts[] = [
                    'key'              => 'ops.contracts_pending_sign',
                    'severity'         => 'info',
                    'alert_scope'      => 'operational',
                    'category'         => 'contract',
                    'category_label'   => $catLbls['contract'],
                    'title'            => 'Có ' . $waitSign . ' bản thảo / hợp đồng đang chờ đối tác ký kết',
                    'cause'            => 'Theo dõi tiến độ phản hồi của đối tác trên quy trình ký kết hợp đồng điện tử.',
                    'record_summary'   => $waitSign . ' bản thảo / hợp đồng chờ ký',
                    'role_permission'  => 'Vận hành · Đại diện khách sạn',
                    'expected_outcome' => 'Đối tác xác nhận ký sẽ chuyển sang hàng đợi xác minh hiệu lực.',
                    'count'            => $waitSign,
                    'action_label'     => 'Theo dõi hợp đồng',
                    'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php',
                ];
            }
            if ($actVer === 0 && $waitVerify === 0 && $waitSign === 0) {
                $pubHotels = array_map('intval', $db->query("SELECT Ma_Khach_San FROM KHACHSAN WHERE Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh,0) = 0 ORDER BY Ma_Khach_San ASC")->fetchAll(PDO::FETCH_COLUMN));
                $pubHotelsCnt = count($pubHotels);
                if ($pubHotelsCnt > 0) {
                    $alerts[] = [
                        'key'              => 'ops.contracts_none_active',
                        'severity'         => 'info',
                        'alert_scope'      => 'governance_external',
                        'category'         => 'contract',
                        'category_label'   => $catLbls['contract'],
                        'title'            => 'Chưa có hợp đồng hợp tác điện tử hiệu lực cho ' . $pubHotelsCnt . ' khách sạn đang mở bán',
                        'cause'            => 'Các cơ sở hiện vận hành theo hồ sơ nội bộ đồ án (0 hợp đồng thương mại đã ký); cần quy trình ký kết chính thức khi triển khai thương mại.',
                        'record_summary'   => _admAlertsFormatIdPreview('KS công khai', $pubHotels) . ' (0 hợp đồng hiệu lực)',
                        'record_ids'       => $pubHotels,
                        'role_permission'  => 'Vận hành (soạn thảo) · Admin Tổng (xác minh) · Đối tác ký',
                        'expected_outcome' => 'Soạn bản thảo, gửi ký và xác minh hợp đồng thương mại sẽ gỡ thông báo này.',
                        'count'            => $pubHotelsCnt,
                        'action_label'     => 'Xem mục hợp đồng',
                        'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php',
                        'hotel_ids'        => $pubHotels,
                    ];
                }
            }
        } catch (Throwable $e) {
        }

        // 9. Image moderation proposals pending review / apply (IMAGE_MANIFEST_R78_1.json)
        try {
            $envManifest = trim((string)(getenv('BOOKINGONE_IMAGE_MANIFEST_PATH') ?: ''));
            $manifestPath = $envManifest !== '' ? $envManifest : (dirname(__DIR__) . '/assets/images/IMAGE_MANIFEST_R78_1.json');
            if (is_file($manifestPath)) {
                $decoded = json_decode((string)@file_get_contents($manifestPath), true);
                $props = is_array($decoded['proposals'] ?? null) ? $decoded['proposals'] : [];
                $pendingImg = 0;
                $unappliedApproved = 0;
                foreach ($props as $p) {
                    $st = (string)($p['review_status'] ?? 'pending');
                    if ($st === 'pending') {
                        $pendingImg++;
                    } elseif ($st === 'approved' && empty($p['applied'])) {
                        $unappliedApproved++;
                    }
                }
                if ($pendingImg + $unappliedApproved > 0) {
                    $alerts[] = [
                        'key'              => 'ops.images_pending_review',
                        'severity'         => 'action',
                        'alert_scope'      => 'operational',
                        'category'         => 'media_review',
                        'category_label'   => $catLbls['media_review'],
                        'title'            => 'Có ' . ($pendingImg + $unappliedApproved) . ' đề xuất ảnh khách sạn chờ duyệt hoặc chưa áp dụng',
                        'cause'            => 'Gồm ' . $pendingImg . ' đề xuất chờ duyệt và ' . $unappliedApproved . ' ảnh đã duyệt chưa áp dụng cập nhật vào hệ thống.',
                        'record_summary'   => ($pendingImg + $unappliedApproved) . ' đề xuất kiểm duyệt ảnh',
                        'role_permission'  => 'Vận hành · Admin Tổng',
                        'expected_outcome' => 'Phê duyệt và áp dụng đề xuất ảnh hợp lệ sẽ cập nhật thư viện ảnh và gỡ cảnh báo.',
                        'count'            => $pendingImg + $unappliedApproved,
                        'action_label'     => 'Kiểm duyệt ảnh',
                        'action_url'       => $baseUrl . 'admin/kiem-duyet-anh/',
                    ];
                }
            }
        } catch (Throwable $e) {
        }

        // 10. Unverified historical refund TXs vs HOANTIEN (historical_archive transparency)
        $refScan = _admAlertsScanHistoricalRefunds($db);
        $histRefTotalCnt = $refScan['public_cnt'] + $refScan['hidden_cnt'];
        $histRefTotalSum = $refScan['public_sum'] + $refScan['hidden_sum'];
        if ($histRefTotalCnt > $refScan['ht_done_cnt']) {
            $diffCnt   = $histRefTotalCnt - $refScan['ht_done_cnt'];
            $isPureHid = ($refScan['public_cnt'] === 0 && $refScan['hidden_cnt'] > 0);
            $refTxIds  = array_merge($refScan['public_tx_ids'], $refScan['hidden_tx_ids']);
            $refHids   = array_merge($refScan['public_hotel_ids'], $refScan['hidden_hotel_ids']);
            $alerts[]  = [
                'key'              => 'ops.unverified_historical_refunds',
                'severity'         => 'missing_data',
                'alert_scope'      => $isPureHid ? 'historical_archive' : 'operational',
                'category'         => 'refund',
                'category_label'   => $catLbls['refund'],
                'title'            => $diffCnt . ' giao dịch hoàn tiền lịch sử (' . number_format($histRefTotalSum, 0, ',', '.') . ' ₫) chưa có hồ sơ chứng từ hoàn tiền',
                'cause'            => 'Nhật ký thanh toán ghi nhận trạng thái hoàn tiền từ dữ liệu lịch sử mẫu nhưng mục Quản lý hoàn tiền hiện có ' . $refScan['ht_done_cnt'] . ' chứng từ đã hoàn. Chỉ dùng để đối soát tham chiếu, tuyệt đối không tạo chứng từ giả.',
                'record_summary'   => _admAlertsFormatIdPreview('GD hoàn', $refTxIds) . ' (' . count($refHids) . ' KS mẫu ẩn)',
                'record_ids'       => $refTxIds,
                'role_permission'  => 'Vận hành · Admin Tổng (đối soát tham chiếu lịch sử)',
                'expected_outcome' => 'Giữ tách biệt khỏi chứng từ hoàn tiền thương mại thực; chỉ ghi nhận chứng từ khi có giao dịch hoàn thực tế.',
                'count'            => $diffCnt,
                'action_label'     => 'Đối soát thanh toán',
                'action_url'       => $baseUrl . 'admin/thanh-toan/?status=hoan_tien',
                'hotel_ids'        => $refHids,
            ];
        }

        return _admAlertsNormalizeAndSort($alerts, 'operator');
    }
}

if (!function_exists('getSuperAdminSystemAlerts')) {
    /**
     * Super Admin Platform-Wide 4-Tier Scoped Management Alert Engine.
     * Supports dynamic filters:
     *   - hotel_id     (int, optional)
     *   - partner_id   (int, optional)
     *   - category     (string, optional: booking_ops|pricing|inventory|finance|commission|contract|moderation|catalog_data|promotion)
     *   - severity     (string, optional: critical|action|missing_data|info)
     *   - alert_scope  (string, optional: operational|historical_archive|governance_external)
     *   - horizon_days (int, optional, default 14, range 1..90)
     *   - reference_date (Y-m-d, optional)
     */
    function getSuperAdminSystemAlerts(PDO $db, array $filters = []): array
    {
        $baseUrl     = defined('BASE_URL') ? BASE_URL : '/';
        $hotelId     = max(0, (int)($filters['hotel_id'] ?? 0));
        $partnerId   = max(0, (int)($filters['partner_id'] ?? 0));
        $catFilter   = strtolower(trim((string)($filters['category'] ?? '')));
        $sevFilter   = strtolower(trim((string)($filters['severity'] ?? '')));
        $scopeFilter = strtolower(trim((string)($filters['alert_scope'] ?? '')));
        $horizonDays = max(1, min(90, (int)($filters['horizon_days'] ?? 14)));
        $rawRefDate  = isset($filters['reference_date']) ? trim((string)$filters['reference_date']) : '';
        $refDate     = ($rawRefDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawRefDate) && ($dtChk = DateTimeImmutable::createFromFormat('!Y-m-d', $rawRefDate)) && $dtChk->format('Y-m-d') === $rawRefDate)
            ? $rawRefDate
            : null;
        $isScoped    = ($hotelId > 0 || $partnerId > 0);
        $catLbls     = getAdminAlertCategoryOptions('admin');

        // Resolve scoped hotels once from KHACHSAN
        $allHotels = [];
        try {
            $allHotels = $db->query("
                SELECT Ma_Khach_San, Ma_Doi_Tac, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh
                FROM   KHACHSAN
                ORDER  BY Ma_Khach_San ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }

        $scopedHotelIds             = [];
        $scopedActivePublicHotelIds = [];
        $scopedNonPublicHotelIds    = [];
        $scopedPendingHotelIds      = [];
        foreach ($allHotels as $h) {
            $hid = (int)$h['Ma_Khach_San'];
            $pid = (int)($h['Ma_Doi_Tac'] ?? 0);
            if ($hotelId > 0 && $hid !== $hotelId) {
                continue;
            }
            if ($partnerId > 0 && $pid !== $partnerId) {
                continue;
            }
            $scopedHotelIds[] = $hid;
            if ((string)$h['Trang_Thai'] === 'active' && (int)$h['An_Danh_Muc_Chinh'] === 0) {
                $scopedActivePublicHotelIds[] = $hid;
            } else {
                $scopedNonPublicHotelIds[] = $hid;
            }
            if ((string)$h['Trang_Thai'] === 'pending') {
                $scopedPendingHotelIds[] = $hid;
            }
        }

        $hQuery  = $hotelId > 0 ? ('?hotel_id=' . $hotelId) : '';
        $hAmp    = $hotelId > 0 ? ('&hotel_id=' . $hotelId) : '';
        $alerts  = [];

        // ── 1. BOOKING LIFECYCLE & OVERDUE OPERATIONS (booking_ops) ─────────
        if ($catFilter === '' || $catFilter === 'booking_ops') {
            $ov = _admAlertsScanOverdueBookings($db, $isScoped ? $scopedHotelIds : []);

            // 1a. Operational public deposited/paid overdue pending (e.g. #429)
            if ($ov['past_stay_paid_pending']['public'] > 0) {
                $cnt = $ov['past_stay_paid_pending']['public'];
                $alerts[] = [
                    'key'              => 'sys.booking.past_stay_paid_pending',
                    'severity'         => 'critical',
                    'alert_scope'      => 'operational',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Có ' . $cnt . ' đơn công khai đã đặt cọc/thanh toán nhưng quá ngày lưu trú chưa xác nhận',
                    'cause'            => 'Đơn đã phát sinh thanh toán cọc trên khách sạn công khai nên được bảo vệ tuyệt đối khỏi tự động hủy; cần đối soát từ chối hoặc hoàn cọc.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['past_stay_paid_pending']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['past_stay_paid_pending']['public_hotel_ids']) . ')',
                    'record_ids'       => $ov['past_stay_paid_pending']['public_booking_ids'],
                    'role_permission'  => 'Admin Tổng · Vận hành · Quản trị KS',
                    'expected_outcome' => 'Đối soát hủy/hoàn cọc đúng quy trình sẽ đóng vòng đời đơn và gỡ cảnh báo khẩn cấp.',
                    'count'            => $cnt,
                    'action_label'     => 'Đối soát đơn chờ',
                    'action_url'       => $baseUrl . 'admin/dat-phong/?data_scope=operational&status=cho_xac_nhan' . $hAmp,
                    'secondary_label'  => 'Hỗ trợ đơn',
                    'secondary_url'    => $baseUrl . 'admin/ho-tro-don/?data_scope=operational&overdue=1',
                    'hotel_ids'        => $ov['past_stay_paid_pending']['public_hotel_ids'],
                ];
            }

            // 1b. Operational public overdue in-house (if any)
            if ($ov['overdue_inhouse']['public'] > 0) {
                $cnt = $ov['overdue_inhouse']['public'];
                $alerts[] = [
                    'key'              => 'sys.booking.overdue_inhouse_public',
                    'severity'         => 'critical',
                    'alert_scope'      => 'operational',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Có ' . $cnt . ' đơn đang lưu trú trên khách sạn công khai quá ngày trả phòng chưa Check-out',
                    'cause'            => 'Khách đang ở trạng thái lưu trú đã qua ngày trả phòng dự kiến trên khách sạn mở bán công khai.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['overdue_inhouse']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['overdue_inhouse']['public_hotel_ids']) . ')',
                    'record_ids'       => $ov['overdue_inhouse']['public_booking_ids'],
                    'role_permission'  => 'Admin Tổng · Quản trị KS',
                    'expected_outcome' => 'Hoàn tất Check-out tại màn hình lễ tân sẽ đóng đơn và gỡ cảnh báo.',
                    'count'            => $cnt,
                    'action_label'     => 'Xử lý Check-out',
                    'action_url'       => $baseUrl . 'admin/dat-phong/check-in-out.php?data_scope=operational&tab=tra-hom-nay' . $hAmp,
                    'hotel_ids'        => $ov['overdue_inhouse']['public_hotel_ids'],
                ];
            }

            // 1c. Operational public expired unpaid hold (e.g. #465)
            if ($ov['expired_unpaid_holds']['public'] > 0) {
                $cnt = $ov['expired_unpaid_holds']['public'];
                $alerts[] = [
                    'key'              => 'sys.booking.expired_unpaid_holds',
                    'severity'         => 'action',
                    'alert_scope'      => 'operational',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Có ' . $cnt . ' đơn giữ chỗ chưa thanh toán đã hết hạn (đang khóa tồn phòng)',
                    'cause'            => 'Tác vụ quét giữ chỗ tự động đang tạm tắt để bảo vệ dữ liệu kiểm thử. Không được xác nhận đơn quá hạn — cần giải phóng giữ chỗ có kiểm soát.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['expired_unpaid_holds']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['expired_unpaid_holds']['public_hotel_ids']) . ')',
                    'record_ids'       => $ov['expired_unpaid_holds']['public_booking_ids'],
                    'role_permission'  => 'Admin Tổng · Vận hành (giải phóng giữ chỗ)',
                    'expected_outcome' => 'Giải phóng giữ chỗ hết hạn trả lại tồn phòng trống và gỡ cảnh báo.',
                    'count'            => $cnt,
                    'action_label'     => 'Kiểm tra đơn giữ chỗ',
                    'action_url'       => $baseUrl . 'admin/dat-phong/?data_scope=operational&status=cho_xac_nhan' . $hAmp,
                    'hotel_ids'        => $ov['expired_unpaid_holds']['public_hotel_ids'],
                ];
            }

            // 1d. Operational public past-stay confirmed (e.g. #2)
            if ($ov['past_stay_confirmed']['public'] > 0) {
                $cnt = $ov['past_stay_confirmed']['public'];
                $alerts[] = [
                    'key'              => 'sys.booking.past_stay_confirmed_public',
                    'severity'         => 'action',
                    'alert_scope'      => 'operational',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Có ' . $cnt . ' đơn công khai đã xác nhận nhưng quá ngày trả phòng chưa Check-in',
                    'cause'            => 'Đơn trên khách sạn công khai đã quá kỳ lưu trú ở trạng thái Đã xác nhận; cần xem xét đánh dấu Khách không đến hoặc đối soát vận hành.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['past_stay_confirmed']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['past_stay_confirmed']['public_hotel_ids']) . ')',
                    'record_ids'       => $ov['past_stay_confirmed']['public_booking_ids'],
                    'role_permission'  => 'Admin Tổng · Vận hành · Quản trị KS',
                    'expected_outcome' => 'Xử lý Khách không đến hoặc hoàn tất đối soát đóng đơn quá hạn.',
                    'count'            => $cnt,
                    'action_label'     => 'Mở lễ tân quá hạn',
                    'action_url'       => $baseUrl . 'admin/dat-phong/check-in-out.php?data_scope=operational&tab=qua-han' . $hAmp,
                    'secondary_label'  => 'Hỗ trợ đơn',
                    'secondary_url'    => $baseUrl . 'admin/ho-tro-don/?data_scope=operational&overdue=1',
                    'hotel_ids'        => $ov['past_stay_confirmed']['public_hotel_ids'],
                ];
            }

            // 1e. Operational public past-stay unpaid pending (e.g. #3, #4)
            if ($ov['past_stay_unpaid_pending']['public'] > 0) {
                $cnt = $ov['past_stay_unpaid_pending']['public'];
                $alerts[] = [
                    'key'              => 'sys.booking.past_stay_unpaid_pending_public',
                    'severity'         => 'info',
                    'alert_scope'      => 'operational',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Có ' . $cnt . ' đơn công khai chưa thanh toán đã quá ngày lưu trú ở trạng thái Chờ xác nhận',
                    'cause'            => 'Đơn lịch sử nội bộ trên khách sạn công khai chưa có mốc giữ chỗ tự động nên không tự hủy; hệ thống đã chặn xác nhận muộn.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn', $ov['past_stay_unpaid_pending']['public_booking_ids']) . ' (' . _admAlertsFormatIdPreview('KS', $ov['past_stay_unpaid_pending']['public_hotel_ids']) . ')',
                    'record_ids'       => $ov['past_stay_unpaid_pending']['public_booking_ids'],
                    'role_permission'  => 'Admin Tổng · Quản trị KS',
                    'expected_outcome' => 'Từ chối hoặc đóng đơn quá hạn chưa thanh toán khi chủ hệ thống phê duyệt.',
                    'count'            => $cnt,
                    'action_label'     => 'Rà soát đơn chờ',
                    'action_url'       => $baseUrl . 'admin/dat-phong/?data_scope=operational&status=cho_xac_nhan' . $hAmp,
                    'hotel_ids'        => $ov['past_stay_unpaid_pending']['public_hotel_ids'],
                ];
            }

            // 1f. Historical Archive: 19 overdue in-house R73-DEMO orders on hidden KS #8..#44
            if ($ov['overdue_inhouse']['hidden'] > 0) {
                $cnt = $ov['overdue_inhouse']['hidden'];
                $alerts[] = [
                    'key'              => 'sys.booking.overdue_inhouse_historical',
                    'severity'         => 'action',
                    'alert_scope'      => 'historical_archive',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Lưu trữ mẫu: ' . $cnt . ' đơn R73-DEMO đang lưu trú quá ngày trả phòng chưa Check-out',
                    'cause'            => 'Toàn bộ ' . $cnt . ' đơn thuộc các khách sạn mẫu ẩn khỏi danh mục công khai (KS #5..#50); được giữ nguyên trạng để bảo toàn lịch sử đối soát, không trộn vào vận hành hằng ngày.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn mẫu', $ov['overdue_inhouse']['hidden_booking_ids']) . ' (' . count(array_unique($ov['overdue_inhouse']['hidden_hotel_ids'])) . ' KS ẩn)',
                    'record_ids'       => $ov['overdue_inhouse']['hidden_booking_ids'],
                    'role_permission'  => 'Admin Tổng · Vận hành (tra cứu lưu trữ)',
                    'expected_outcome' => 'Cách ly hoàn toàn khỏi hàng đợi lễ tân công khai; đối soát riêng tại phạm vi Lịch sử mẫu.',
                    'count'            => $cnt,
                    'action_label'     => 'Xem lễ tân lịch sử mẫu',
                    'action_url'       => $baseUrl . 'admin/dat-phong/check-in-out.php?data_scope=historical_demo&tab=tra-hom-nay' . $hAmp,
                    'secondary_label'  => 'Hỗ trợ lịch sử mẫu',
                    'secondary_url'    => $baseUrl . 'admin/ho-tro-don/?data_scope=historical_demo&overdue=1',
                    'hotel_ids'        => $ov['overdue_inhouse']['hidden_hotel_ids'],
                ];
            }

            // 1g. Historical Archive: 19 past-stay hidden sample orders (11 confirmed R73-DEMO + 8 unpaid pending #5 + R73-DEMO)
            $pastHidTotal = $ov['past_stay_confirmed']['hidden'] + $ov['past_stay_unpaid_pending']['hidden'] + $ov['past_stay_paid_pending']['hidden'] + $ov['expired_unpaid_holds']['hidden'];
            if ($pastHidTotal > 0) {
                $hidIds = array_merge(
                    $ov['past_stay_confirmed']['hidden_booking_ids'],
                    $ov['past_stay_unpaid_pending']['hidden_booking_ids'],
                    $ov['past_stay_paid_pending']['hidden_booking_ids'],
                    $ov['expired_unpaid_holds']['hidden_booking_ids']
                );
                $hidHids = array_merge(
                    $ov['past_stay_confirmed']['hidden_hotel_ids'],
                    $ov['past_stay_unpaid_pending']['hidden_hotel_ids'],
                    $ov['past_stay_paid_pending']['hidden_hotel_ids'],
                    $ov['expired_unpaid_holds']['hidden_hotel_ids']
                );
                $alerts[] = [
                    'key'              => 'sys.booking.past_stay_historical',
                    'severity'         => 'action',
                    'alert_scope'      => 'historical_archive',
                    'category'         => 'booking_ops',
                    'category_label'   => $catLbls['booking_ops'],
                    'title'            => 'Lưu trữ mẫu: ' . $pastHidTotal . ' đơn lịch sử mẫu đã qua ngày lưu trú (R73-DEMO / KS ẩn)',
                    'cause'            => 'Gồm ' . $ov['past_stay_confirmed']['hidden'] . ' đơn Đã xác nhận chưa Check-in và ' . $ov['past_stay_unpaid_pending']['hidden'] . ' đơn Chờ xác nhận chưa thanh toán trên nhóm khách sạn mẫu ẩn; bảo toàn không xóa để giữ trọn sổ liệu lịch sử.',
                    'record_summary'   => _admAlertsFormatIdPreview('Đơn mẫu', $hidIds) . ' (' . count(array_unique($hidHids)) . ' KS ẩn)',
                    'record_ids'       => $hidIds,
                    'role_permission'  => 'Admin Tổng · Vận hành (tra cứu lưu trữ)',
                    'expected_outcome' => 'Đã tách khỏi đơn vận hành hằng ngày; tra cứu đầy đủ khi chuyển phạm vi sang Lịch sử mẫu.',
                    'count'            => $pastHidTotal,
                    'action_label'     => 'Mở lịch sử mẫu quá hạn',
                    'action_url'       => $baseUrl . 'admin/ho-tro-don/?data_scope=historical_demo&overdue=1',
                    'secondary_label'  => 'DS đơn mẫu',
                    'secondary_url'    => $baseUrl . 'admin/dat-phong/?data_scope=historical_demo' . $hAmp,
                    'hotel_ids'        => $hidHids,
                ];
            }
        }

        // ── 2. PRICING 3-STATE COVERAGE ON ACTIVE PUBLIC HOTELS (pricing) ───
        if (($catFilter === '' || $catFilter === 'pricing') && !empty($scopedActivePublicHotelIds)) {
            try {
                if (function_exists('getHotelPricingCoverageSummary')) {
                    $pSum = getHotelPricingCoverageSummary($db, $scopedActivePublicHotelIds, $horizonDays, $refDate);
                    $hardMiss  = (int)($pSum['hard_missing_slots'] ?? 0);
                    $inherited = (int)($pSum['inherited_slots'] ?? 0);
                    $maxDate   = !empty($pSum['max_explicit_date'])
                        ? (function_exists('haFormatDate') ? haFormatDate((string)$pSum['max_explicit_date']) : date('d/m/Y', strtotime((string)$pSum['max_explicit_date'])))
                        : 'chưa thiết lập';

                    if ($hardMiss > 0) {
                        $alerts[] = [
                            'key'              => 'sys.pricing.hard_missing_14d',
                            'severity'         => 'critical',
                            'alert_scope'      => 'operational',
                            'category'         => 'pricing',
                            'category_label'   => $catLbls['pricing'],
                            'title'            => 'Có ' . $hardMiss . ' ô ngày phòng công khai hoàn toàn chưa có giá bán (' . $horizonDays . ' ngày tới)',
                            'cause'            => 'Các hạng phòng đang mở bán công khai không có cả giá riêng lẫn giá nền hiệu lực nên khách không thể đặt trực tuyến.',
                            'record_summary'   => _admAlertsFormatIdPreview('KS công khai', $scopedActivePublicHotelIds) . ' · ' . $hardMiss . ' ô thiếu giá',
                            'role_permission'  => 'Admin Tổng · Quản trị KS',
                            'expected_outcome' => 'Thiết lập lịch giá hiệu lực sẽ mở lại khả năng đặt phòng trực tuyến và gỡ cảnh báo.',
                            'count'            => $hardMiss,
                            'action_label'     => 'Thiết lập giá phòng',
                            'action_url'       => $baseUrl . 'admin/gia-phong/' . $hQuery,
                            'hotel_ids'        => $scopedActivePublicHotelIds,
                        ];
                    }
                    if ($inherited > 0) {
                        $alerts[] = [
                            'key'              => 'sys.pricing.inherited_14d',
                            'severity'         => 'missing_data',
                            'alert_scope'      => 'operational',
                            'category'         => 'pricing',
                            'category_label'   => $catLbls['pricing'],
                            'title'            => 'Có ' . $inherited . ' ô ngày (' . (int)($pSum['active_room_count'] ?? 0) . ' hạng phòng công khai × ' . $horizonDays . ' ngày) đang kế thừa giá nền cũ',
                            'cause'            => 'Lịch giá chính thức gần nhất kết thúc ngày ' . $maxDate . '. Khách vẫn đặt được theo giá kế thừa, nhưng cần duyệt bổ sung lịch giá cuốn chiếu.',
                            'record_summary'   => _admAlertsFormatIdPreview('KS công khai', $scopedActivePublicHotelIds) . ' · ' . $inherited . ' ô kế thừa',
                            'role_permission'  => 'Admin Tổng · Quản trị KS',
                            'expected_outcome' => 'Gia hạn lịch giá cuốn chiếu sẽ cung cấp biểu giá rõ ràng theo từng ngày và gỡ cảnh báo.',
                            'count'            => $inherited,
                            'action_label'     => 'Cập nhật lịch giá',
                            'action_url'       => $baseUrl . 'admin/gia-phong/' . $hQuery,
                            'hotel_ids'        => $scopedActivePublicHotelIds,
                        ];
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // ── 3. INVENTORY COVERAGE ON ACTIVE PUBLIC HOTELS (inventory) ───────
        if (($catFilter === '' || $catFilter === 'inventory') && !empty($scopedActivePublicHotelIds)) {
            try {
                if (function_exists('getHotelInventoryAlertsSummary')) {
                    $invSum = getHotelInventoryAlertsSummary($db, $scopedActivePublicHotelIds, $horizonDays, $refDate);
                    foreach ((array)($invSum['alerts'] ?? []) as $ia) {
                        $iaKey = 'sys.' . (string)($ia['key'] ?? 'inventory.alert');
                        $alerts[] = [
                            'key'              => $iaKey,
                            'severity'         => (string)($ia['severity'] ?? 'missing_data'),
                            'alert_scope'      => 'operational',
                            'category'         => 'inventory',
                            'category_label'   => $catLbls['inventory'],
                            'title'            => (string)($ia['title'] ?? ''),
                            'cause'            => (string)($ia['cause'] ?? ''),
                            'record_summary'   => _admAlertsFormatIdPreview('KS công khai', $scopedActivePublicHotelIds),
                            'role_permission'  => 'Admin Tổng · Quản trị KS',
                            'expected_outcome' => 'Cập nhật lịch tồn phòng / mở lại bán phòng sẽ đồng bộ tồn kho và gỡ cảnh báo.',
                            'count'            => (int)($ia['count'] ?? 0),
                            'action_label'     => (string)($ia['action_label'] ?? 'Mở lịch tồn phòng'),
                            'action_url'       => $baseUrl . 'admin/ton-phong/' . $hQuery,
                            'hotel_ids'        => $scopedActivePublicHotelIds,
                        ];
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // ── 3b. [BC162] 365-DAY CALENDAR-HEALTH & <30D EXPIRY ALERTS ────────
        if (($catFilter === '' || $catFilter === 'pricing' || $catFilter === 'inventory') && !empty($scopedActivePublicHotelIds)) {
            try {
                if (function_exists('boBuildCalendarHealthAlerts')) {
                    $calHealth = boBuildCalendarHealthAlerts($db, $scopedActivePublicHotelIds, [
                        'reference_date'    => $refDate,
                        'selected_hotel_id' => $hotelId,
                        'key_prefix'        => 'sys.calendar.',
                    ]);
                    foreach ($calHealth as $ca) {
                        $cCat = strtolower(trim((string)($ca['category'] ?? 'pricing')));
                        $ca['category_label'] = $catLbls[$cCat] ?? $catLbls['pricing'];
                        $ca['alert_scope']    = 'operational';
                        $alerts[] = $ca;
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // ── 4. FINANCE, REFUNDS & REVENUE RECONCILIATION (finance) ──────────
        if (($catFilter === '' || $catFilter === 'finance') && !empty($scopedHotelIds)) {
            try {
                // 4a. Open HOANTIEN requests in scope (operational)
                $inH = implode(',', $scopedHotelIds);
                $openHt = (int)$db->query("
                    SELECT COUNT(*) FROM HOANTIEN ht
                    JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
                    WHERE  dp.Ma_Khach_San IN ({$inH})
                      AND  ht.Trang_Thai IN ('cho_xu_ly', 'da_chap_thuan')
                ")->fetchColumn();
                if ($openHt > 0) {
                    $alerts[] = [
                        'key'              => 'sys.finance.refunds_open',
                        'severity'         => 'critical',
                        'alert_scope'      => 'operational',
                        'category'         => 'finance',
                        'category_label'   => $catLbls['finance'],
                        'title'            => 'Có ' . $openHt . ' yêu cầu hoàn tiền đang mở cần phê duyệt / đối soát chi hoàn',
                        'cause'            => 'Hàng đợi hoàn tiền đang có yêu cầu ở trạng thái Chờ xử lý hoặc Đã chấp thuận chờ chi hoàn.',
                        'record_summary'   => $openHt . ' hồ sơ hoàn tiền đang mở',
                        'role_permission'  => 'Admin Tổng · Vận hành',
                        'expected_outcome' => 'Phê duyệt hoặc đóng hồ sơ hoàn tiền sẽ cập nhật sổ thực thu thuần và gỡ cảnh báo.',
                        'count'            => $openHt,
                        'action_label'     => 'Xử lý hoàn tiền',
                        'action_url'       => $baseUrl . 'admin/hoan-tien/?status=cho_xu_ly',
                        'hotel_ids'        => $scopedHotelIds,
                    ];
                }

                if (function_exists('getPaymentLedgerReconciliationSummary')) {
                    // 4b. Split Pending TX anomalies cleanly: Public Operational vs Hidden Historical Archive!
                    if (!empty($scopedActivePublicHotelIds)) {
                        $pubPay = getPaymentLedgerReconciliationSummary($db, $scopedActivePublicHotelIds);
                        $pubExpCnt = (int)($pubPay['pending_expired_cnt'] ?? 0);
                        $pubCanCnt = (int)($pubPay['pending_cancelled_cnt'] ?? 0);
                        if ($pubExpCnt + $pubCanCnt > 0) {
                            $pubTxScan = _admAlertsScanAbnormalPendingTxIds($db, $scopedActivePublicHotelIds);
                            $allPubTxIds = array_merge($pubTxScan['expired_tx_ids'], $pubTxScan['cancelled_tx_ids']);
                            $parts = [];
                            if ($pubExpCnt > 0) {
                                $parts[] = $pubExpCnt . ' giao dịch quá hạn (' . number_format((float)$pubPay['pending_expired_sum'], 0, ',', '.') . ' ₫)';
                            }
                            if ($pubCanCnt > 0) {
                                $parts[] = $pubCanCnt . ' giao dịch chờ treo trên đơn đã hủy (' . number_format((float)$pubPay['pending_cancelled_sum'], 0, ',', '.') . ' ₫)';
                            }
                            $alerts[] = [
                                'key'              => 'sys.finance.pending_tx_operational',
                                'severity'         => $pubExpCnt > 0 ? 'action' : 'info',
                                'alert_scope'      => 'operational',
                                'category'         => 'finance',
                                'category_label'   => $catLbls['finance'],
                                'title'            => 'Phát hiện ' . ($pubExpCnt + $pubCanCnt) . ' giao dịch chờ thanh toán bất thường trên khách sạn công khai',
                                'cause'            => 'Gồm ' . implode(' và ', $parts) . '. Các khoản này được tách khỏi doanh thu thực thu thuần.',
                                'record_summary'   => _admAlertsFormatIdPreview('GD', $allPubTxIds) . ' (' . _admAlertsFormatIdPreview('KS', $pubTxScan['hotel_ids'] ?: $scopedActivePublicHotelIds) . ')',
                                'record_ids'       => $allPubTxIds,
                                'role_permission'  => 'Admin Tổng · Vận hành · Quản trị KS',
                                'expected_outcome' => 'Đóng giao dịch treo trên đơn đã hủy và đối soát giao dịch quá hạn giúp sổ thanh toán công khai sạch tuyệt đối.',
                                'count'            => $pubExpCnt + $pubCanCnt,
                                'action_label'     => 'Mở nhật ký thanh toán',
                                'action_url'       => $baseUrl . 'admin/thanh-toan/?status=cho_thanh_toan' . $hAmp,
                                'hotel_ids'        => $pubTxScan['hotel_ids'] ?: $scopedActivePublicHotelIds,
                            ];
                        }
                    }

                    if (!empty($scopedNonPublicHotelIds)) {
                        $hidPay = getPaymentLedgerReconciliationSummary($db, $scopedNonPublicHotelIds);
                        $hidExpCnt = (int)($hidPay['pending_expired_cnt'] ?? 0);
                        $hidCanCnt = (int)($hidPay['pending_cancelled_cnt'] ?? 0);
                        if ($hidExpCnt + $hidCanCnt > 0) {
                            $hidTxScan = _admAlertsScanAbnormalPendingTxIds($db, $scopedNonPublicHotelIds);
                            $allHidTxIds = array_merge($hidTxScan['expired_tx_ids'], $hidTxScan['cancelled_tx_ids']);
                            $parts = [];
                            if ($hidExpCnt > 0) {
                                $parts[] = $hidExpCnt . ' giao dịch quá hạn (' . number_format((float)$hidPay['pending_expired_sum'], 0, ',', '.') . ' ₫)';
                            }
                            if ($hidCanCnt > 0) {
                                $parts[] = $hidCanCnt . ' giao dịch treo trên đơn hủy (' . number_format((float)$hidPay['pending_cancelled_sum'], 0, ',', '.') . ' ₫)';
                            }
                            $alerts[] = [
                                'key'              => 'sys.finance.pending_tx_historical',
                                'severity'         => 'action',
                                'alert_scope'      => 'historical_archive',
                                'category'         => 'finance',
                                'category_label'   => $catLbls['finance'],
                                'title'            => 'Lưu trữ mẫu: ' . ($hidExpCnt + $hidCanCnt) . ' giao dịch chờ thanh toán quá hạn trên nhóm KS mẫu ẩn',
                                'cause'            => 'Gồm ' . implode(' và ', $parts) . ' thuộc đơn lịch sử mẫu (KS #5..#50 / R73-DEMO). Được cách ly hoàn toàn khỏi thực thu vận hành hiện tại.',
                                'record_summary'   => _admAlertsFormatIdPreview('GD mẫu', $allHidTxIds) . ' (' . count($hidTxScan['hotel_ids']) . ' KS ẩn)',
                                'record_ids'       => $allHidTxIds,
                                'role_permission'  => 'Admin Tổng (đối soát lịch sử mẫu)',
                                'expected_outcome' => 'Bảo toàn nguyên trạng lịch sử mẫu để đối chiếu tổng thể 129 giao dịch.',
                                'count'            => $hidExpCnt + $hidCanCnt,
                                'action_label'     => 'Tra cứu giao dịch chờ',
                                'action_url'       => $baseUrl . 'admin/thanh-toan/?status=cho_thanh_toan',
                                'hotel_ids'        => $hidTxScan['hotel_ids'],
                            ];
                        }
                    }

                    // 4c. Historical Refunds without HOANTIEN vouchers (19 = 89.660.000đ -> historical_archive)
                    $refScan = _admAlertsScanHistoricalRefunds($db, $isScoped ? $scopedHotelIds : []);
                    $refTotalCnt = $refScan['public_cnt'] + $refScan['hidden_cnt'];
                    $refTotalSum = $refScan['public_sum'] + $refScan['hidden_sum'];
                    if ($refTotalCnt > $refScan['ht_done_cnt']) {
                        $unvRefCnt = $refTotalCnt - $refScan['ht_done_cnt'];
                        $isPureHid = ($refScan['public_cnt'] === 0 && $refScan['hidden_cnt'] > 0);
                        $refTxIds  = array_merge($refScan['public_tx_ids'], $refScan['hidden_tx_ids']);
                        $refHids   = array_merge($refScan['public_hotel_ids'], $refScan['hidden_hotel_ids']);
                        $alerts[]  = [
                            'key'              => 'sys.finance.unverified_historical_refunds',
                            'severity'         => 'action',
                            'alert_scope'      => $isPureHid ? 'historical_archive' : 'operational',
                            'category'         => 'finance',
                            'category_label'   => $catLbls['finance'],
                            'title'            => $unvRefCnt . ' giao dịch hoàn tiền lịch sử (' . number_format($refTotalSum, 0, ',', '.') . ' ₫) chưa có chứng từ hoàn tiền',
                            'cause'            => 'Dữ liệu lịch sử thanh toán (nhóm R73-DEMO ẩn danh mục) đánh dấu hoàn tiền nhưng chưa có chứng từ đối soát tại mục Hoàn tiền; hệ thống không tự sinh chứng từ giả.',
                            'record_summary'   => _admAlertsFormatIdPreview('GD hoàn', $refTxIds) . ' (' . count($refHids) . ' KS mẫu ẩn)',
                            'record_ids'       => $refTxIds,
                            'role_permission'  => 'Admin Tổng · Vận hành (đối soát lịch sử)',
                            'expected_outcome' => 'Giữ tách biệt rõ ràng trong nhóm Lưu trữ lịch sử mẫu để đối chiếu minh bạch 89.660.000 ₫.',
                            'count'            => $unvRefCnt,
                            'action_label'     => 'Tra cứu hoàn tiền',
                            'action_url'       => $baseUrl . 'admin/thanh-toan/?status=hoan_tien',
                            'hotel_ids'        => $refHids,
                        ];
                    }

                    // 4d. Zero Verified Commercial Revenue (governance_external)
                    $paySumAll  = getPaymentLedgerReconciliationSummary($db, $scopedHotelIds);
                    $actualPaid = (float)($paySumAll['by_class']['actual']['collected'] ?? 0.0);
                    $totalPaid  = (float)($paySumAll['thanh_cong'] ?? 0.0);
                    if ($totalPaid > 0.0 && $actualPaid <= 0.0) {
                        $alerts[] = [
                            'key'              => 'sys.finance.zero_verified_commercial_revenue',
                            'severity'         => 'info',
                            'alert_scope'      => 'governance_external',
                            'category'         => 'finance',
                            'category_label'   => $catLbls['finance'],
                            'title'            => 'Doanh thu thương mại đã xác minh hiện là 0 ₫ (toàn bộ ' . number_format($totalPaid, 0, ',', '.') . ' ₫ thuộc Lịch sử mẫu / Nội bộ / Sandbox)',
                            'cause'            => 'Hệ thống đang khóa cổng thanh toán thực (chế độ thử nghiệm VNPay) và tách bạch nguồn dữ liệu để không đánh đồng doanh thu thử nghiệm/mẫu với doanh thu thương mại.',
                            'record_summary'   => 'Thương mại xác minh: 0 ₫ · Tổng đối chiếu: ' . number_format($totalPaid, 0, ',', '.') . ' ₫',
                            'role_permission'  => 'Admin Tổng (chờ mở cổng thanh toán thực & xác minh)',
                            'expected_outcome' => 'Hiển thị doanh thu thương mại thực khi kích hoạt cổng thanh toán chính thức và có giao dịch đã xác minh.',
                            'count'            => 0,
                            'action_label'     => 'Xem phạm vi thương mại',
                            'action_url'       => $baseUrl . 'admin/dashboard/?scope=commercial_verified',
                            'secondary_label'  => 'Phân loại dữ liệu',
                            'secondary_url'    => $baseUrl . 'admin/dashboard/phan-loai-du-lieu.php',
                        ];
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // ── 5. COMMISSION RATE CONFIGURATION (commission -> governance_external) ──
        if (($catFilter === '' || $catFilter === 'commission') && !empty($scopedActivePublicHotelIds)) {
            try {
                $inPub = implode(',', $scopedActivePublicHotelIds);
                $cfgCnt = (int)$db->query("
                    SELECT COUNT(DISTINCT Ma_Khach_San)
                    FROM   CAU_HINH_HOA_HONG
                    WHERE  Ma_Khach_San IN ({$inPub})
                      AND  Trang_Thai = 'active'
                      AND  Ngay_Hieu_Luc <= CURDATE()
                ")->fetchColumn();
                $missingComm = max(0, count($scopedActivePublicHotelIds) - $cfgCnt);
                if ($missingComm > 0) {
                    $alerts[] = [
                        'key'              => 'sys.commission.unconfigured_hotels',
                        'severity'         => 'missing_data',
                        'alert_scope'      => 'governance_external',
                        'category'         => 'commission',
                        'category_label'   => $catLbls['commission'],
                        'title'            => $missingComm . '/' . count($scopedActivePublicHotelIds) . ' khách sạn đang mở bán công khai chưa cấu hình tỷ lệ hoa hồng hiệu lực',
                        'cause'            => 'Chưa có quy tắc hoa hồng thương mại hiệu lực cho các cơ sở công khai; hệ thống không tự gán tỷ lệ giả định trước khi chủ hệ thống phê duyệt.',
                        'record_summary'   => _admAlertsFormatIdPreview('KS công khai', $scopedActivePublicHotelIds) . ' (0 quy tắc hoa hồng)',
                        'record_ids'       => $scopedActivePublicHotelIds,
                        'role_permission'  => 'Admin Tổng (chờ phê duyệt tỷ lệ thương mại)',
                        'expected_outcome' => 'Thiết lập tỷ lệ hoa hồng hiệu lực sẽ tự động tính hoa hồng dự kiến & thực nhận theo kỳ.',
                        'count'            => $missingComm,
                        'action_label'     => 'Cấu hình hoa hồng',
                        'action_url'       => $baseUrl . 'admin/hoa-hong/' . $hQuery,
                        'hotel_ids'        => $scopedActivePublicHotelIds,
                    ];
                }
            } catch (Throwable $e) {
            }
        }

        // ── 6. PARTNER CONTRACTS (contract) ─────────────────────────────────
        if (($catFilter === '' || $catFilter === 'contract') && !empty($scopedActivePublicHotelIds)) {
            try {
                $inPub = implode(',', $scopedActivePublicHotelIds);
                $hdRows = $db->query("
                    SELECT Ma_Khach_San, Trang_Thai_Hop_Dong, Ngay_Ket_Thuc
                    FROM   HOP_DONG_DOI_TAC
                    WHERE  Ma_Khach_San IN ({$inPub})
                ")->fetchAll(PDO::FETCH_ASSOC);

                $today = date('Y-m-d');
                $waitVerify = 0;
                $waitSign   = 0;
                $verifiedHotelSet = [];
                foreach ($hdRows as $hr) {
                    $st = (string)$hr['Trang_Thai_Hop_Dong'];
                    if ($st === 'doi_tac_da_chap_thuan') {
                        $waitVerify++;
                    } elseif ($st === 'cho_doi_tac_ky' || $st === 'ban_thao') {
                        $waitSign++;
                    } elseif ($st === 'da_xac_minh' && (string)$hr['Ngay_Ket_Thuc'] >= $today) {
                        $verifiedHotelSet[(int)$hr['Ma_Khach_San']] = true;
                    }
                }

                if ($waitVerify > 0) {
                    $alerts[] = [
                        'key'              => 'sys.contract.awaiting_verify',
                        'severity'         => 'action',
                        'alert_scope'      => 'operational',
                        'category'         => 'contract',
                        'category_label'   => $catLbls['contract'],
                        'title'            => 'Có ' . $waitVerify . ' hợp đồng đối tác đã ký đang chờ Admin Tổng xác minh hiệu lực',
                        'cause'            => 'Đối tác đã xác nhận ký kết điện tử; cần Admin Tổng đối chiếu hồ sơ pháp lý và xác minh hiệu lực.',
                        'record_summary'   => $waitVerify . ' hợp đồng chờ xác minh',
                        'role_permission'  => 'Admin Tổng',
                        'expected_outcome' => 'Xác minh hợp đồng sẽ kích hoạt trạng thái hiệu lực thương mại cho cơ sở.',
                        'count'            => $waitVerify,
                        'action_label'     => 'Xác minh hợp đồng',
                        'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php?status=doi_tac_da_chap_thuan',
                        'hotel_ids'        => $scopedActivePublicHotelIds,
                    ];
                }
                if ($waitSign > 0) {
                    $alerts[] = [
                        'key'              => 'sys.contract.pending_sign',
                        'severity'         => 'info',
                        'alert_scope'      => 'operational',
                        'category'         => 'contract',
                        'category_label'   => $catLbls['contract'],
                        'title'            => 'Có ' . $waitSign . ' hợp đồng đối tác ở trạng thái Bản thảo / Chờ đối tác ký',
                        'cause'            => 'Theo dõi hoàn tất quy trình gửi ký và chấp thuận hợp đồng hợp tác điện tử.',
                        'record_summary'   => $waitSign . ' hợp đồng chờ ký',
                        'role_permission'  => 'Vận hành · Admin Tổng · Đối tác',
                        'expected_outcome' => 'Đối tác xác nhận ký sẽ chuyển sang bước xác minh hiệu lực.',
                        'count'            => $waitSign,
                        'action_label'     => 'Xem hợp đồng',
                        'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php',
                        'hotel_ids'        => $scopedActivePublicHotelIds,
                    ];
                }
                $missingContracts = max(0, count($scopedActivePublicHotelIds) - count($verifiedHotelSet));
                if ($missingContracts > 0) {
                    $alerts[] = [
                        'key'              => 'sys.contract.missing_active',
                        'severity'         => 'missing_data',
                        'alert_scope'      => 'governance_external',
                        'category'         => 'contract',
                        'category_label'   => $catLbls['contract'],
                        'title'            => $missingContracts . '/' . count($scopedActivePublicHotelIds) . ' khách sạn đang mở bán công khai chưa có hợp đồng thương mại đã xác minh',
                        'cause'            => 'Hiện có 0 hợp đồng hợp tác điện tử hiệu lực đã xác minh; không tự tạo chữ ký đối tác giả trước khi ký kết thương mại thật.',
                        'record_summary'   => _admAlertsFormatIdPreview('KS công khai', $scopedActivePublicHotelIds) . ' (0 hợp đồng xác minh)',
                        'record_ids'       => $scopedActivePublicHotelIds,
                        'role_permission'  => 'Admin Tổng · Vận hành · Đối tác ký kết',
                        'expected_outcome' => 'Soạn, ký kết và xác minh hợp đồng thương mại cho từng cơ sở sẽ tự động gỡ cảnh báo.',
                        'count'            => $missingContracts,
                        'action_label'     => 'Quản lý hợp đồng',
                        'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php',
                        'hotel_ids'        => $scopedActivePublicHotelIds,
                    ];
                }
            } catch (Throwable $e) {
            }
        }

        // ── 7. MODERATION & CONSULTATION QUEUES (moderation -> operational) ─
        if ($catFilter === '' || $catFilter === 'moderation') {
            if (!empty($scopedPendingHotelIds)) {
                $alerts[] = [
                    'key'              => 'sys.moderation.hotels_pending',
                    'severity'         => 'action',
                    'alert_scope'      => 'operational',
                    'category'         => 'moderation',
                    'category_label'   => $catLbls['moderation'],
                    'title'            => 'Có ' . count($scopedPendingHotelIds) . ' khách sạn ở trạng thái Chờ kiểm duyệt',
                    'cause'            => 'Hồ sơ cơ sở lưu trú chưa gắn đầy đủ đối tác pháp lý hoặc chưa qua xác minh thực tế; không tự động kích hoạt mở bán.',
                    'record_summary'   => _admAlertsFormatIdPreview('KS chờ duyệt', $scopedPendingHotelIds),
                    'record_ids'       => $scopedPendingHotelIds,
                    'role_permission'  => 'Admin Tổng · Vận hành',
                    'expected_outcome' => 'Thẩm định chuyển Tham khảo, yêu cầu bổ sung hoặc từ chối sẽ xử lý xong hàng đợi.',
                    'count'            => count($scopedPendingHotelIds),
                    'action_label'     => 'Mở kiểm duyệt KS',
                    'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/?tab=hotels&status=pending',
                    'hotel_ids'        => $scopedPendingHotelIds,
                ];
            }

            if (!$isScoped) {
                try {
                    $pApps = (int)$db->query("
                        SELECT COUNT(*) FROM YEU_CAU_HOP_TAC
                        WHERE Trang_Thai IN ('pending', 'moi_tiep_nhan', 'dang_xac_minh', 'can_bo_sung')
                    ")->fetchColumn();
                    if ($pApps > 0) {
                        $alerts[] = [
                            'key'              => 'sys.moderation.partners_pending',
                            'severity'         => 'action',
                            'alert_scope'      => 'operational',
                            'category'         => 'moderation',
                            'category_label'   => $catLbls['moderation'],
                            'title'            => 'Có ' . $pApps . ' đơn đăng ký đối tác mới chờ thẩm định',
                            'cause'            => 'Cần kiểm tra giấy tờ pháp lý và xét duyệt tạo tài khoản đối tác.',
                            'record_summary'   => $pApps . ' đơn đăng ký đối tác',
                            'role_permission'  => 'Admin Tổng · Vận hành',
                            'expected_outcome' => 'Phê duyệt hoặc phản hồi bổ sung hồ sơ sẽ gỡ cảnh báo.',
                            'count'            => $pApps,
                            'action_label'     => 'Xem đơn đăng ký',
                            'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/?tab=applications',
                        ];
                    }
                } catch (Throwable $e) {
                }
            }

            if (!empty($scopedHotelIds)) {
                $ycInfo = _admAlertsScanConsultationRequests($db, $scopedHotelIds, $isScoped);
                if ($ycInfo['total'] > 0) {
                    $pastTxt = $ycInfo['past_stay_count'] > 0
                        ? (' (' . $ycInfo['past_stay_count'] . '/' . $ycInfo['total'] . ' yêu cầu đã qua ngày nhận/trả dự kiến, cần liên hệ chốt hoặc đóng yêu cầu).')
                        : '.';
                    $alerts[] = [
                        'key'              => 'sys.moderation.consultation_open',
                        'severity'         => 'action',
                        'alert_scope'      => 'operational',
                        'category'         => 'moderation',
                        'category_label'   => $catLbls['moderation'],
                        'title'            => 'Có ' . $ycInfo['total'] . ' yêu cầu tư vấn / đặt phòng đang chờ xử lý',
                        'cause'            => 'Cần bộ phận Vận hành hoặc Admin phản hồi khách hàng và xác nhận tình trạng phòng trên khách sạn tham khảo' . $pastTxt,
                        'record_summary'   => _admAlertsFormatIdPreview('YC', $ycInfo['request_ids']) . ' (' . _admAlertsFormatIdPreview('KS tham khảo', $ycInfo['hotel_ids']) . ')',
                        'record_ids'       => $ycInfo['request_ids'],
                        'role_permission'  => 'Admin Tổng · Vận hành',
                        'expected_outcome' => 'Cập nhật trạng thái Đã xác nhận (có bằng chứng) hoặc Từ chối (có lý do) sẽ tự động gỡ cảnh báo.',
                        'count'            => $ycInfo['total'],
                        'action_label'     => 'Mở yêu cầu đặt phòng',
                        'action_url'       => $baseUrl . 'admin/yeu-cau-dat-phong/?status=cho_xu_ly',
                        'hotel_ids'        => $ycInfo['hotel_ids'],
                    ];
                }
            }
        }

        // ── 8. CATALOG ENCODING & DUPLICATE ROOM PHOTOS (catalog_data) ──────
        if ($catFilter === '' || $catFilter === 'catalog_data') {
            // 8a. DICHVU encoding audit (auto-clears cleanly once Phase I mig_bc163_02 removes inactive orphan #24/#25!)
            try {
                if (function_exists('haAnalyzeServiceCatalogEncoding')) {
                    if ($isScoped && !empty($scopedHotelIds)) {
                        $inH = implode(',', $scopedHotelIds);
                        $dvRows = $db->query("
                            SELECT DISTINCT dv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Don_Vi_Tinh, dv.Mo_Ta
                            FROM   DICHVU dv
                            JOIN   KHACHSAN_DICHVU ksdv ON ksdv.Ma_Dich_Vu = dv.Ma_Dich_Vu
                            WHERE  ksdv.Ma_Khach_San IN ({$inH})
                        ")->fetchAll(PDO::FETCH_ASSOC);
                    } else {
                        $dvRows = $db->query("SELECT Ma_Dich_Vu, Ten_Dich_Vu, Don_Vi_Tinh, Mo_Ta FROM DICHVU ORDER BY Ma_Dich_Vu ASC")->fetchAll(PDO::FETCH_ASSOC);
                    }
                    $encInfo = haAnalyzeServiceCatalogEncoding($dvRows);
                    if ((int)$encInfo['total_issues'] > 0) {
                        $parts = [];
                        if (!empty($encInfo['mojibake_ids'])) {
                            $parts[] = count($encInfo['mojibake_ids']) . ' mục lỗi mã hóa đơn vị tính có thể chuẩn hóa xác định (#' . implode(', #', $encInfo['mojibake_ids']) . ')';
                        }
                        if (!empty($encInfo['qmark_ids'])) {
                            $parts[] = count($encInfo['qmark_ids']) . ' mục thử nghiệm mất dấu chứa "?" không có liên kết sử dụng (#' . implode(', #', $encInfo['qmark_ids']) . ')';
                        }
                        $alerts[] = [
                            'key'              => 'sys.catalog.dichvu_encoding_issues',
                            'severity'         => 'missing_data',
                            'alert_scope'      => 'operational',
                            'category'         => 'catalog_data',
                            'category_label'   => $catLbls['catalog_data'],
                            'title'            => 'Phát hiện ' . (int)$encInfo['total_issues'] . ' mục dịch vụ dùng chung bị lỗi mã hóa ký tự tiếng Việt',
                            'cause'            => 'Chi tiết: ' . implode('; ', $parts) . '. Hệ thống không tự suy đoán ký tự "?" đã mất.',
                            'record_summary'   => _admAlertsFormatIdPreview('Dịch vụ', $encInfo['affected_ids']),
                            'record_ids'       => $encInfo['affected_ids'],
                            'role_permission'  => 'Admin Tổng',
                            'expected_outcome' => 'Chuẩn hóa hoặc dọn bản ghi mồ côi không liên kết (kèm sao lưu hoàn tác) sẽ gỡ triệt để cảnh báo tại nguyên nhân.',
                            'count'            => (int)$encInfo['total_issues'],
                            'action_label'     => 'Rà soát danh mục dịch vụ',
                            'action_url'       => $baseUrl . 'admin/dich-vu/?enc=issues',
                        ];
                    }
                }
            } catch (Throwable $e) {
            }

            // 8b. DOITAC encoding audit (DOITAC #39 Can_Cu_Hop_Tac)
            try {
                if (function_exists('haDetectEncodingIssue')) {
                    $dtSql = 'SELECT Ma_Doi_Tac, Ten_Doi_Tac, Ten_Cong_Ty, Can_Cu_Hop_Tac FROM DOITAC';
                    $dtParams = [];
                    if ($partnerId > 0) {
                        $dtSql .= ' WHERE Ma_Doi_Tac = :pid';
                        $dtParams[':pid'] = $partnerId;
                    } elseif ($hotelId > 0) {
                        $dtSql .= ' WHERE Ma_Doi_Tac IN (SELECT Ma_Doi_Tac FROM KHACHSAN WHERE Ma_Khach_San = :hid AND Ma_Doi_Tac IS NOT NULL)';
                        $dtParams[':hid'] = $hotelId;
                    }
                    $stDt = $db->prepare($dtSql);
                    $stDt->execute($dtParams);
                    $badDtIds = [];
                    foreach ($stDt->fetchAll(PDO::FETCH_ASSOC) as $dt) {
                        $hasErr = haDetectEncodingIssue((string)($dt['Ten_Doi_Tac'] ?? '')) !== null
                            || haDetectEncodingIssue((string)($dt['Ten_Cong_Ty'] ?? '')) !== null
                            || haDetectEncodingIssue((string)($dt['Can_Cu_Hop_Tac'] ?? '')) !== null;
                        if ($hasErr) {
                            $badDtIds[] = (int)$dt['Ma_Doi_Tac'];
                        }
                    }
                    if (!empty($badDtIds)) {
                        $alerts[] = [
                            'key'              => 'sys.catalog.doitac_encoding_issues',
                            'severity'         => 'missing_data',
                            'alert_scope'      => 'operational',
                            'category'         => 'catalog_data',
                            'category_label'   => $catLbls['catalog_data'],
                            'title'            => 'Có ' . count($badDtIds) . ' hồ sơ đối tác (' . _admAlertsFormatIdPreview('Đối tác', $badDtIds) . ') chứa ký tự lỗi mã hóa trong căn cứ hợp tác',
                            'cause'            => 'Dữ liệu căn cứ hợp tác chứa ký tự mất dấu "?" nên cần Quản trị viên xác nhận và cập nhật trực tiếp qua biểu mẫu quản trị (không tự đoán ký tự đã mất).',
                            'record_summary'   => _admAlertsFormatIdPreview('Đối tác', $badDtIds),
                            'record_ids'       => $badDtIds,
                            'role_permission'  => 'Admin Tổng',
                            'expected_outcome' => 'Cập nhật lại căn cứ hợp tác đúng tiếng Việt có dấu trên giao diện đối tác sẽ gỡ cảnh báo.',
                            'count'            => count($badDtIds),
                            'action_label'     => 'Sửa hồ sơ đối tác',
                            'action_url'       => $baseUrl . 'admin/kiem-duyet-khach-san/?tab=partners',
                            'partner_ids'      => $badDtIds,
                        ];
                    }
                }
            } catch (Throwable $e) {
            }

            // 8c. ANH_LOAI_PHONG duplicate-MD5 main photos across active public room types (respecting Governance v2.2 shared room_library exemptions)
            if (!empty($scopedActivePublicHotelIds)) {
                $dupPhotos = _admAlertsDetectDuplicateRoomPhotos($db, $scopedActivePublicHotelIds);
                if ($dupPhotos['affected_room_types'] > 0) {
                    $alerts[] = [
                        'key'              => 'sys.catalog.duplicate_room_photos',
                        'severity'         => 'missing_data',
                        'alert_scope'      => 'operational',
                        'category'         => 'catalog_data',
                        'category_label'   => $catLbls['catalog_data'],
                        'title'            => 'Có ' . $dupPhotos['affected_room_types'] . ' hạng phòng đang mở bán dùng chung tệp ảnh đại diện trùng lặp (' . $dupPhotos['duplicate_groups'] . ' nhóm trùng)',
                        'cause'            => 'Các hạng phòng công khai (' . _admAlertsFormatIdPreview('LP', $dupPhotos['room_type_ids']) . ') có tệp ảnh chính giống nhau ngoài thư viện dùng chung hợp lệ; cần đối tác cung cấp ảnh phòng thực tế riêng biệt.',
                        'record_summary'   => _admAlertsFormatIdPreview('Hạng phòng', $dupPhotos['room_type_ids']),
                        'record_ids'       => $dupPhotos['room_type_ids'],
                        'role_permission'  => 'Admin Tổng · Quản trị KS',
                        'expected_outcome' => 'Cập nhật ảnh đại diện riêng biệt cho từng hạng phòng sẽ tự động gỡ cảnh báo.',
                        'count'            => $dupPhotos['affected_room_types'],
                        'action_label'     => 'Mở kiểm kê dữ liệu phòng',
                        'action_url'       => $baseUrl . 'admin/khach-san/kiem-ke-du-lieu.php',
                        'hotel_ids'        => $dupPhotos['hotel_ids'],
                    ];
                }
            }

            // 8c-2. [BC176 Governance v2.2] Invalid duplicate hotel cover photos (hotel covers are NEVER exempt)
            $dupCovers = _admAlertsDetectDuplicateHotelCovers($db, $isScoped ? $scopedHotelIds : null);
            if ($dupCovers['affected_hotels'] > 0) {
                $alerts[] = [
                    'key'              => 'sys.catalog.duplicate_hotel_covers',
                    'severity'         => 'missing_data',
                    'alert_scope'      => 'operational',
                    'category'         => 'catalog_data',
                    'category_label'   => $catLbls['catalog_data'],
                    'title'            => 'Có ' . $dupCovers['affected_hotels'] . ' khách sạn bị trùng ảnh bìa vi phạm chính sách độc nhất (' . $dupCovers['duplicate_groups'] . ' nhóm)',
                    'cause'            => 'Ảnh bìa đại diện khách sạn bắt buộc duy nhất tuyệt đối theo SHA-256 và perceptual hash (' . _admAlertsFormatIdPreview('KS', $dupCovers['hotel_ids']) . ').',
                    'record_summary'   => _admAlertsFormatIdPreview('Khách sạn', $dupCovers['hotel_ids']),
                    'record_ids'       => $dupCovers['hotel_ids'],
                    'role_permission'  => 'Admin Tổng · Quản trị KS',
                    'expected_outcome' => 'Thay thế ảnh bìa độc nhất cho từng khách sạn sẽ tự động gỡ cảnh báo.',
                    'count'            => $dupCovers['affected_hotels'],
                    'action_label'     => 'Mở kiểm duyệt bản quyền ảnh',
                    'action_url'       => $baseUrl . 'admin/kiem-duyet-anh/?tab=governance',
                    'hotel_ids'        => $dupCovers['hotel_ids'],
                ];
            }

            // 8d. [BC164] Unlinked active (Demo) DICHVU catalog entries (auto-clears cleanly once mig_bc164_01 archives the 12 orphan demo rows!)
            if (!$isScoped) {
                try {
                    $orphanDemoDv = array_map('intval', $db->query("
                        SELECT dv.Ma_Dich_Vu
                        FROM   DICHVU dv
                        WHERE  dv.Trang_Thai = 'active'
                          AND  (dv.Ten_Dich_Vu LIKE '%(Demo)%' OR dv.Ten_Dich_Vu LIKE '%[Demo]%')
                          AND  NOT EXISTS (SELECT 1 FROM KHACHSAN_DICHVU ksdv WHERE ksdv.Ma_Dich_Vu = dv.Ma_Dich_Vu)
                          AND  NOT EXISTS (SELECT 1 FROM LOAI_PHONG_DICHVU lpdv WHERE lpdv.Ma_Dich_Vu = dv.Ma_Dich_Vu)
                          AND  NOT EXISTS (SELECT 1 FROM DATPHONG_DICHVU dpdv WHERE dpdv.Ma_Dich_Vu = dv.Ma_Dich_Vu)
                          AND  NOT EXISTS (SELECT 1 FROM YEU_CAU_DAT_PHONG_DICHVU ycdv WHERE ycdv.Ma_Dich_Vu = dv.Ma_Dich_Vu)
                        ORDER  BY dv.Ma_Dich_Vu ASC
                    ")->fetchAll(PDO::FETCH_COLUMN));
                    if (!empty($orphanDemoDv)) {
                        $alerts[] = [
                            'key'              => 'sys.catalog.orphan_demo_dichvu',
                            'severity'         => 'missing_data',
                            'alert_scope'      => 'historical_archive',
                            'category'         => 'catalog_data',
                            'category_label'   => $catLbls['catalog_data'],
                            'title'            => 'Có ' . count($orphanDemoDv) . ' dịch vụ mẫu (Demo) chưa xác minh không có liên kết sử dụng trong danh mục DICHVU',
                            'cause'            => 'Các dịch vụ này không gắn với bất kỳ khách sạn, loại phòng, đơn đặt phòng hay yêu cầu nào (0 liên kết); nên lưu trữ / dọn sạch có sao lưu hoàn tác để chuẩn hóa danh mục dịch vụ.',
                            'record_summary'   => _admAlertsFormatIdPreview('Dịch vụ mẫu', $orphanDemoDv),
                            'record_ids'       => $orphanDemoDv,
                            'role_permission'  => 'Admin Tổng',
                            'expected_outcome' => 'Lưu trữ các dịch vụ mẫu không liên kết (kèm sao lưu hoàn tác) sẽ tự động gỡ cảnh báo tại nguyên nhân.',
                            'count'            => count($orphanDemoDv),
                            'action_label'     => 'Mở danh mục dịch vụ',
                            'action_url'       => $baseUrl . 'admin/dich-vu/',
                        ];
                    }
                } catch (Throwable $e) {
                }
            }

            // 8e. [BC164] Active DANHGIA linked to non-completed bookings (auto-clears cleanly once mig_bc164_02 quarantines DANHGIA #1/#2!)
            try {
                $dgScopeWhere = '';
                if ($isScoped) {
                    $dgScopeWhere = empty($scopedHotelIds)
                        ? ' AND 1=0'
                        : (' AND dg.Ma_Khach_San IN (' . implode(',', $scopedHotelIds) . ')');
                }
                $badReviews = $db->query("
                    SELECT dg.Ma_Danh_Gia, dg.Ma_Khach_San
                    FROM   DANHGIA dg
                    JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                    WHERE  dg.Trang_Thai = 'active'
                      AND  dp.Trang_Thai_Dat_Phong <> 'da_tra_phong'
                      {$dgScopeWhere}
                    ORDER  BY dg.Ma_Danh_Gia ASC
                ")->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($badReviews)) {
                    $badRevIds  = array_map(static fn($r) => (int)$r['Ma_Danh_Gia'], $badReviews);
                    $badRevHids = array_values(array_unique(array_map(static fn($r) => (int)$r['Ma_Khach_San'], $badReviews)));
                    $alerts[] = [
                        'key'              => 'sys.catalog.uncompleted_stay_reviews',
                        'severity'         => 'action',
                        'alert_scope'      => 'operational',
                        'category'         => 'catalog_data',
                        'category_label'   => $catLbls['catalog_data'],
                        'title'            => 'Phát hiện ' . count($badRevIds) . ' đánh giá đang hiển thị thuộc đơn chưa hoàn tất lưu trú (chưa Check-out)',
                        'cause'            => 'Theo quy tắc đánh giá trung thực sau lưu trú, chỉ đơn đã hoàn thành (Đã trả phòng) mới đủ điều kiện hiển thị điểm đánh giá công khai.',
                        'record_summary'   => _admAlertsFormatIdPreview('Đánh giá', $badRevIds) . ' (' . _admAlertsFormatIdPreview('KS', $badRevHids) . ')',
                        'record_ids'       => $badRevIds,
                        'role_permission'  => 'Admin Tổng · Vận hành',
                        'expected_outcome' => 'Ẩn cách ly các đánh giá không đủ điều kiện và đồng bộ lại điểm khách sạn về trạng thái trung thực sẽ tự động gỡ cảnh báo.',
                        'count'            => count($badRevIds),
                        'action_label'     => 'Kiểm duyệt đánh giá',
                        'action_url'       => $baseUrl . 'admin/danh-gia/',
                        'hotel_ids'        => $badRevHids,
                    ];
                }
            } catch (Throwable $e) {
            }
        }

        // ── 9. PROMOTIONS & COUPONS HEALTH (promotion) ──────────────────────
        if ($catFilter === '' || $catFilter === 'promotion') {
            try {
                if (!$isScoped) {
                    $expKm = (int)$db->query("
                        SELECT COUNT(*) FROM KHUYENMAI
                        WHERE Trang_Thai = 'active' AND Ngay_Ket_Thuc < CURDATE()
                    ")->fetchColumn();
                    if ($expKm > 0) {
                        $alerts[] = [
                            'key'              => 'sys.promotion.expired_active_campaigns',
                            'severity'         => 'action',
                            'alert_scope'      => 'operational',
                            'category'         => 'promotion',
                            'category_label'   => $catLbls['promotion'],
                            'title'            => 'Có ' . $expKm . ' chương trình khuyến mãi đã hết hạn nhưng vẫn bật trạng thái Hoạt động',
                            'cause'            => 'Nên chuyển sang Tạm ngưng hoặc gia hạn thời gian hiệu lực để danh sách khuyến mãi sạch và chính xác.',
                            'record_summary'   => $expKm . ' chương trình hết hạn',
                            'role_permission'  => 'Admin Tổng',
                            'expected_outcome' => 'Tạm ngưng hoặc gia hạn chương trình hết hạn sẽ gỡ cảnh báo.',
                            'count'            => $expKm,
                            'action_label'     => 'Quản lý khuyến mãi',
                            'action_url'       => $baseUrl . 'admin/danh-muc/?tab=khuyen_mai',
                        ];
                    }
                }

                $whereMggScope = '';
                if ($isScoped) {
                    if (empty($scopedHotelIds)) {
                        $whereMggScope = ' AND 1=0';
                    } else {
                        $inH = implode(',', $scopedHotelIds);
                        $whereMggScope = " AND (mg.Ma_Khach_San IS NULL OR mg.Ma_Khach_San IN ({$inH}))";
                    }
                }

                $badCoupons = (int)$db->query("
                    SELECT COUNT(*) FROM MA_GIAM_GIA mg
                    LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
                    WHERE mg.Trang_Thai = 'active'
                      {$whereMggScope}
                      AND (
                          (km.Ma_Khuyen_Mai IS NOT NULL AND (km.Ngay_Ket_Thuc < CURDATE() OR km.Trang_Thai <> 'active'))
                          OR (mg.So_Luong IS NOT NULL AND mg.So_Luong > 0 AND mg.So_Lan_Da_Dung >= mg.So_Luong)
                      )
                ")->fetchColumn();
                if ($badCoupons > 0) {
                    $alerts[] = [
                        'key'              => 'sys.promotion.expired_or_exhausted_coupons',
                        'severity'         => 'action',
                        'alert_scope'      => 'operational',
                        'category'         => 'promotion',
                        'category_label'   => $catLbls['promotion'],
                        'title'            => 'Có ' . $badCoupons . ' mã giảm giá đang bật nhưng đã hết hạn chương trình hoặc hết lượt sử dụng',
                        'cause'            => 'Cần rà soát tắt hoặc cập nhật hạn mức sử dụng tại mục Quản lý mã giảm giá.',
                        'record_summary'   => $badCoupons . ' mã giảm giá cần rà soát',
                        'role_permission'  => 'Admin Tổng',
                        'expected_outcome' => 'Tắt mã hết hạn/hết lượt sẽ làm sạch danh sách ưu đãi công khai.',
                        'count'            => $badCoupons,
                        'action_label'     => 'Kiểm tra mã giảm giá',
                        'action_url'       => $baseUrl . 'admin/danh-muc/?tab=ma_giam_gia',
                    ];
                }

                // Active coupons scoped to hidden/non-active hotels (e.g. #6..#11 on hidden [Demo] hotels — clears after mig_bc163_02!)
                $hiddenScopeCond = $isScoped && !empty($scopedHotelIds)
                    ? (' AND mg.Ma_Khach_San IN (' . implode(',', $scopedHotelIds) . ')')
                    : '';
                if (!$isScoped || !empty($scopedHotelIds)) {
                    $hiddenCoupons = $db->query("
                        SELECT mg.Ma_Giam_Gia, mg.Ma_Khach_San
                        FROM   MA_GIAM_GIA mg
                        JOIN   KHACHSAN ks ON ks.Ma_Khach_San = mg.Ma_Khach_San
                        WHERE  mg.Trang_Thai = 'active'
                          AND  (ks.Trang_Thai <> 'active' OR COALESCE(ks.An_Danh_Muc_Chinh, 0) = 1)
                          {$hiddenScopeCond}
                        ORDER  BY mg.Ma_Giam_Gia ASC
                    ")->fetchAll(PDO::FETCH_ASSOC);
                    if (!empty($hiddenCoupons)) {
                        $hcIds  = array_map(static fn($r) => (int)$r['Ma_Giam_Gia'], $hiddenCoupons);
                        $hcHids = array_map(static fn($r) => (int)$r['Ma_Khach_San'], $hiddenCoupons);
                        $alerts[] = [
                            'key'              => 'sys.promotion.hidden_hotel_coupons',
                            'severity'         => 'info',
                            'alert_scope'      => 'historical_archive',
                            'category'         => 'promotion',
                            'category_label'   => $catLbls['promotion'],
                            'title'            => 'Có ' . count($hiddenCoupons) . ' mã giảm giá đang bật nhưng gắn phạm vi khách sạn mẫu ẩn danh mục',
                            'cause'            => 'Các mã này chỉ áp dụng cho khách sạn mẫu ẩn khỏi danh mục công khai (0 lượt dùng) nên khách không thể áp dụng trên 4 khách sạn đang mở bán.',
                            'record_summary'   => _admAlertsFormatIdPreview('Mã giảm giá', $hcIds) . ' (' . _admAlertsFormatIdPreview('KS ẩn', $hcHids) . ')',
                            'record_ids'       => $hcIds,
                            'role_permission'  => 'Admin Tổng',
                            'expected_outcome' => 'Chuyển trạng thái Tạm ngưng cho các mã gắn KS mẫu ẩn (có thể hoàn tác) sẽ tự động gỡ cảnh báo tại nguyên nhân.',
                            'count'            => count($hiddenCoupons),
                            'action_label'     => 'Xem phạm vi mã giảm giá',
                            'action_url'       => $baseUrl . 'admin/danh-muc/?tab=ma_giam_gia&scope=hotel',
                            'hotel_ids'        => $hcHids,
                        ];
                    }
                }
            } catch (Throwable $e) {
            }
        }

        // Apply optional category, severity & alert_scope filters cleanly before dedup/sort
        $filtered = [];
        foreach ($alerts as $a) {
            if ($catFilter !== '' && strtolower((string)($a['category'] ?? '')) !== $catFilter) {
                continue;
            }
            if ($sevFilter !== '' && strtolower((string)($a['severity'] ?? '')) !== $sevFilter) {
                continue;
            }
            if ($scopeFilter !== '' && strtolower((string)($a['alert_scope'] ?? 'operational')) !== $scopeFilter) {
                continue;
            }
            $filtered[] = $a;
        }

        return _admAlertsNormalizeAndSort($filtered, 'admin');
    }
}
