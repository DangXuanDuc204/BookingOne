<?php
/**
 * [BC154] admin/khach-san/bao-cao.php
 * Báo cáo Doanh thu, Thống kê Đơn đặt phòng, Hoa hồng & Lịch sử Thao tác
 * dành cho Đối tác Khách sạn (hotel_admin) và Quản trị viên (admin).
 * Kiểm tra phạm vi khách sạn chặt chẽ ở phía server (HTTP 403 nếu vượt phạm vi).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/payment-functions.php';
require_once __DIR__ . '/../../includes/data-scope-functions.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}
enforceForcePasswordChangeIfRequired();
if (!canManageInventory() && !canAccessOperations()) {
    renderBookingOne403Page('Bạn không có quyền truy cập báo cáo doanh thu đối tác.');
}

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();

$manageableHotels = canAccessOperations()
    ? getManageableHotelsForPartner($db, $userId, 'admin')
    : getManageableHotelsForPartner($db, $userId, $userRole);
$hotelsById = [];
foreach ($manageableHotels as $h) {
    $hotelsById[(int)$h['Ma_Khach_San']] = $h;
}

$activeScopeHid = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
$rawHotelId = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);

$scopeError = '';
if ($rawHotelId > 0 && !isset($hotelsById[$rawHotelId])) {
    if (($_GET['export'] ?? '') === 'csv') {
        http_response_code(403);
        exit('403 Forbidden - Khong co quyen truy cap bao cao khach san nay.');
    }
    renderBookingOne403Page('Bạn không có quyền truy cập báo cáo của khách sạn #' . $rawHotelId . ' (ngoài phạm vi khách sạn được phân công).', BASE_URL . 'admin/khach-san/bao-cao.php', 'Quay về Báo cáo được phân công');
}

$fromDate = trim((string)($_GET['from_date'] ?? date('Y-01-01')));
$toDate   = trim((string)($_GET['to_date']   ?? date('Y-12-31')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate) || $toDate < $fromDate) {
    $fromDate = date('Y-01-01');
    $toDate   = date('Y-12-31');
}

$scopeOptions = boGetDataScopeOptions();
$dataScope    = function_exists('boResolveScopeForRole')
    ? boResolveScopeForRole(is_string($_GET['scope'] ?? null) ? $_GET['scope'] : null, $userRole, 'operational')
    : boNormalizeDataScope(is_string($_GET['scope'] ?? null) ? $_GET['scope'] : null, 'operational');
$scopeMeta = $scopeOptions[$dataScope];

$targetIds = [];
if (!empty($manageableHotels)) {
    $targetIds = ($rawHotelId > 0 && isset($hotelsById[$rawHotelId]))
        ? [$rawHotelId]
        : array_keys($hotelsById);
}

$summary = [
    'orders_total'               => 0,
    'orders_valid'               => 0,
    'orders_cancelled'           => 0,
    'cancel_rate'                => 0.0,
    'gross_booking'              => 0.0,
    'valid_room_revenue'         => 0.0,
    'valid_service_revenue'      => 0.0,
    'service_bookings_count'     => 0,
    'incidental_total'           => 0.0,
    'incidental_paid'            => 0.0,
    'incidental_unpaid'          => 0.0,
    'incidental_waived'          => 0.0,
    'incidental_bookings_count'  => 0,
    'paid_total'                 => 0.0,
    'refunded_total'             => 0.0,
    'net_collected'              => 0.0,
    'pending_receivable'         => 0.0,
    'commission_est'             => 0.0,
    'commission_actual'          => 0.0,
    'unverified_refund_count'    => 0,
    'unverified_refund_sum'      => 0.0,
    'cancelled_unrefunded_count' => 0,
    'cancelled_unrefunded_cash'  => 0.0,
    'avg_rating'                 => 0.0,
    'review_count'               => 0,
];
$classBreakdown = [
    'actual'              => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
    'historical'          => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
    'test'                => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
    'commercial_verified' => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
    'sandbox'             => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
    'internal_thesis'     => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
    'historical_demo'     => ['orders' => 0, 'valid_gmv' => 0.0, 'collected' => 0.0, 'paid_tx' => 0],
];
$scopeCounts    = [];
$hotelBreakdown = [];
$monthlySeries  = [];
$dailySeries    = [];
$auditLogs      = [];
$coverMap       = [];
$exportMode     = trim((string)($_GET['export'] ?? ''));
$isCsvExport    = ($exportMode === 'csv' && $scopeError === '');
$isDailyCsv     = ($exportMode === 'csv_daily' && $scopeError === '');
$dailyMode      = trim((string)($_GET['daily_mode'] ?? 'activity'));
if (!in_array($dailyMode, ['activity', 'all_with_occ'], true)) {
    $dailyMode = 'activity';
}
$page           = max(1, (int)($_GET['page'] ?? 1));
$perPage        = 25;
$totalRows      = 0;
$totalPages     = 1;
$offset         = 0;

if (!empty($targetIds)) {
    $inSql = implode(',', array_map('intval', $targetIds));
    $coverMap = getHotelCoverImageMap($db, $targetIds);

    $dpScopeSql  = boBuildBookingScopeWhere('dp', 'k', $dataScope);
    $ttScopeSql  = boBuildPaymentScopeWhere('tt', 'dp', 'k', $dataScope);
    $htScopeSql  = boBuildRefundScopeWhere('ht', 'dp', 'k', $dataScope);
    $tpScopeSql  = boBuildPaymentScopeWhere('tp', 'dp', 'k', $dataScope);
    $htgScopeSql = boBuildRefundScopeWhere('htg', 'dp', 'k', $dataScope);
    $htrScopeSql = boBuildRefundScopeWhere('htr', 'dp', 'k', $dataScope);
    $ksScopeSql  = boBuildHotelScopeWhere('k', $dataScope);

    // [BC178 / PERF-N1-03] Live 6-scope order counts computed in 1 single conditional aggregate query (down from 6 loop queries)
    $scopeKeys = array_keys($scopeOptions);
    foreach ($scopeKeys as $scKey) {
        $scopeCounts[$scKey] = 0;
    }
    if (!empty($scopeKeys)) {
        try {
            $scopeSelects = [];
            foreach ($scopeKeys as $idx => $scKey) {
                $scW = boBuildBookingScopeWhere('dp', 'k', $scKey);
                $scopeSelects[] = "COALESCE(SUM(CASE WHEN ({$scW}) THEN 1 ELSE 0 END), 0) AS sc_{$idx}";
            }
            $stScCnt = $db->prepare("
                SELECT " . implode(', ', $scopeSelects) . "
                FROM DATPHONG dp
                JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                WHERE dp.Ma_Khach_San IN ({$inSql})
                  AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
            ");
            $stScCnt->execute([':f' => $fromDate, ':t' => $toDate]);
            $scRow = $stScCnt->fetch(PDO::FETCH_ASSOC) ?: [];
            foreach ($scopeKeys as $idx => $scKey) {
                $scopeCounts[$scKey] = (int)($scRow['sc_' . $idx] ?? 0);
            }
        } catch (Throwable $e) {
            foreach ($scopeKeys as $scKey) {
                $scopeCounts[$scKey] = 0;
            }
        }
    }

    $stOrd = $db->prepare("
        SELECT COUNT(*) AS total_cnt,
               SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS valid_cnt,
               SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END) AS cancel_cnt,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS gross_val
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
          AND {$dpScopeSql}
    ");
    $stOrd->execute([':f' => $fromDate, ':t' => $toDate]);
    if ($rOrd = $stOrd->fetch(PDO::FETCH_ASSOC)) {
        $summary['orders_total']     = (int)$rOrd['total_cnt'];
        $summary['orders_valid']     = (int)$rOrd['valid_cnt'];
        $summary['orders_cancelled'] = (int)$rOrd['cancel_cnt'];
        $summary['gross_booking']    = (float)$rOrd['gross_val'];
        if ($summary['orders_total'] > 0) {
            $summary['cancel_rate'] = round(($summary['orders_cancelled'] / $summary['orders_total']) * 100, 1);
        }
    }

    // [BC172 / AI-P1-02] Separate aggregated room vs service revenue split within exact same scope & dates
    $stSvcSum = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS valid_svc,
               COUNT(DISTINCT CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Ma_Dat_Phong END) AS svc_orders
        FROM DATPHONG_DICHVU dpdv
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
          AND {$dpScopeSql}
    ");
    $stSvcSum->execute([':f' => $fromDate, ':t' => $toDate]);
    if ($rSvcSum = $stSvcSum->fetch(PDO::FETCH_ASSOC)) {
        $summary['valid_service_revenue']  = round((float)$rSvcSum['valid_svc'], 2);
        $summary['service_bookings_count'] = (int)$rSvcSum['svc_orders'];
    }
    $summary['valid_room_revenue'] = round(max(0.0, $summary['gross_booking'] - $summary['valid_service_revenue']), 2);

    // [BC173 / WR-HA-019 / WR-HA-022] Separate incidental stay charges (CHI_PHI_PHAT_SINH_LUUTRU — strictly outside OTA GMV & Commission)
    try {
        $stIncSum = $db->prepare("
            SELECT COALESCE(SUM(CASE WHEN cp.Trang_Thai != 'mien_phi' THEN cp.So_Tien ELSE 0 END), 0) AS inc_total,
                   COALESCE(SUM(CASE WHEN cp.Trang_Thai = 'da_thanh_toan' THEN cp.So_Tien ELSE 0 END), 0) AS inc_paid,
                   COALESCE(SUM(CASE WHEN cp.Trang_Thai = 'chua_thanh_toan' THEN cp.So_Tien ELSE 0 END), 0) AS inc_unpaid,
                   COALESCE(SUM(CASE WHEN cp.Trang_Thai = 'mien_phi' THEN cp.So_Tien ELSE 0 END), 0) AS inc_waived,
                   COUNT(DISTINCT cp.Ma_Dat_Phong) AS inc_orders
            FROM CHI_PHI_PHAT_SINH_LUUTRU cp
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND DATE(cp.Ngay_Tao) BETWEEN :f AND :t
              AND {$dpScopeSql}
        ");
        $stIncSum->execute([':f' => $fromDate, ':t' => $toDate]);
        if ($rInc = $stIncSum->fetch(PDO::FETCH_ASSOC)) {
            $summary['incidental_total']          = round((float)$rInc['inc_total'], 2);
            $summary['incidental_paid']           = round((float)$rInc['inc_paid'], 2);
            $summary['incidental_unpaid']         = round((float)$rInc['inc_unpaid'], 2);
            $summary['incidental_waived']         = round((float)$rInc['inc_waived'], 2);
            $summary['incidental_bookings_count'] = (int)$rInc['inc_orders'];
        }
    } catch (Throwable $e) {
    }

    $stPaid = $db->prepare("
        SELECT COALESCE(SUM(tt.So_Tien), 0)
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND tt.Trang_Thai = 'thanh_cong'
          AND {$dpScopeSql}
          AND {$ttScopeSql}
          AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) BETWEEN :f AND :t
    ");
    $stPaid->execute([':f' => $fromDate, ':t' => $toDate]);
    $summary['paid_total'] = (float)$stPaid->fetchColumn();

    $stRef = $db->prepare("
        SELECT COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0)
        FROM HOANTIEN ht
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND ht.Trang_Thai = 'da_hoan_tien'
          AND {$dpScopeSql}
          AND {$htScopeSql}
          AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) BETWEEN :f AND :t
    ");
    $stRef->execute([':f' => $fromDate, ':t' => $toDate]);
    $summary['refunded_total'] = (float)$stRef->fetchColumn();
    $summary['net_collected']  = max(0.0, $summary['paid_total'] - $summary['refunded_total']);

    // Cảnh báo hoàn tiền lịch sử chưa có chứng từ HOANTIEN trong kỳ & phạm vi
    $stUnverRef = $db->prepare("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(tt.So_Tien), 0) AS total_amt
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND tt.Trang_Thai = 'hoan_tien'
          AND {$dpScopeSql}
          AND {$ttScopeSql}
          AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) BETWEEN :f AND :t
          AND NOT EXISTS (
              SELECT 1 FROM HOANTIEN ht
              WHERE ht.Ma_Dat_Phong = tt.Ma_Dat_Phong AND ht.Trang_Thai = 'da_hoan_tien'
          )
    ");
    $stUnverRef->execute([':f' => $fromDate, ':t' => $toDate]);
    if ($rUr = $stUnverRef->fetch(PDO::FETCH_ASSOC)) {
        $summary['unverified_refund_count'] = (int)$rUr['cnt'];
        $summary['unverified_refund_sum']   = (float)$rUr['total_amt'];
    }

    // Công nợ còn phải thu trên đơn hợp lệ trong kỳ & phạm vi
    $stRec = $db->prepare("
        SELECT COALESCE(SUM(GREATEST(0,
            dp.Tong_Tien
            - COALESCE((SELECT SUM(htg.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg WHERE htg.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htg.Trang_Thai = 'da_hoan_tien' AND htg.Loai_Hoan_Tien = 'boi_thuong_uu_dai' AND {$htgScopeSql}), 0)
            - GREATEST(0,
                COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong' AND {$tpScopeSql}), 0)
                - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien' AND {$htrScopeSql}), 0)
            )
        )), 0)
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND dp.Trang_Thai_Dat_Phong != 'da_huy'
          AND {$dpScopeSql}
          AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
    ");
    $stRec->execute([':f' => $fromDate, ':t' => $toDate]);
    $summary['pending_receivable'] = round((float)$stRec->fetchColumn(), 2);

    $stCom = $db->prepare("
        SELECT COALESCE(SUM(hh.Tien_Hoa_Hong_Du_Kien), 0) AS est_amt,
               COALESCE(SUM(hh.Tien_Hoa_Hong_Thuc_Nhan), 0) AS act_amt
        FROM HOA_HONG_DON hh
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hh.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE hh.Ma_Khach_San IN ({$inSql})
          AND dp.Trang_Thai_Dat_Phong != 'da_huy'
          AND hh.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan'
          AND {$dpScopeSql}
          AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
    ");
    $stCom->execute([':f' => $fromDate, ':t' => $toDate]);
    if ($rCom = $stCom->fetch(PDO::FETCH_ASSOC)) {
        $summary['commission_est']    = (float)$rCom['est_amt'];
        $summary['commission_actual'] = (float)$rCom['act_amt'];
    }

    // [BC161 / BUG-FIN-02] Tách rõ tiền đã thu trên đơn đã hủy chưa hoàn trả (nghĩa vụ hoàn tiền, không ghi nhận hoa hồng/quyết toán)
    $stCancelCash = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN t.held_cash > 0.01 THEN 1 ELSE 0 END), 0) AS cnt,
            COALESCE(SUM(CASE WHEN t.held_cash > 0.01 THEN t.held_cash ELSE 0 END), 0) AS total_held
        FROM (
            SELECT dp.Ma_Dat_Phong,
                   GREATEST(0,
                       COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong' AND {$tpScopeSql}), 0)
                       - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien' AND {$htrScopeSql}), 0)
                   ) AS held_cash
            FROM DATPHONG dp
            JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND dp.Trang_Thai_Dat_Phong = 'da_huy'
              AND {$dpScopeSql}
              AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
        ) t
    ");
    $stCancelCash->execute([':f' => $fromDate, ':t' => $toDate]);
    if ($rCc = $stCancelCash->fetch(PDO::FETCH_ASSOC)) {
        $summary['cancelled_unrefunded_count'] = (int)$rCc['cnt'];
        $summary['cancelled_unrefunded_cash']  = round((float)$rCc['total_held'], 2);
    }

    // [BC178 / PERF-N1-03] Phân loại nguồn dữ liệu theo 4 nguồn tách bạch (gộp thành 2 truy vấn tổng hợp thay vì 8 truy vấn trong vòng lặp, bảo toàn 100% 'Thương mại xác minh: 0 ₫')
    $subKeys4 = ['commercial_verified', 'sandbox', 'internal_thesis', 'historical_demo'];
    $subBookSelects = [];
    $subPaySelects  = [];
    foreach ($subKeys4 as $idx => $subKey) {
        $subDp = boBuildBookingScopeWhere('dp', 'k', $subKey);
        $subTt = boBuildPaymentScopeWhere('tt', 'dp', 'k', $subKey);
        $subBookSelects[] = "COALESCE(SUM(CASE WHEN ({$subDp}) THEN 1 ELSE 0 END), 0) AS cnt_{$idx}";
        $subBookSelects[] = "COALESCE(SUM(CASE WHEN ({$subDp}) AND dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS gmv_{$idx}";
        $subPaySelects[]  = "COALESCE(SUM(CASE WHEN ({$subDp}) AND ({$subTt}) THEN 1 ELSE 0 END), 0) AS tx_{$idx}";
        $subPaySelects[]  = "COALESCE(SUM(CASE WHEN ({$subDp}) AND ({$subTt}) THEN tt.So_Tien ELSE 0 END), 0) AS paid_{$idx}";
    }
    $stSubBAll = $db->prepare("
        SELECT " . implode(', ', $subBookSelects) . "
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
          AND {$dpScopeSql}
    ");
    $stSubBAll->execute([':f' => $fromDate, ':t' => $toDate]);
    $rSubBAll = $stSubBAll->fetch(PDO::FETCH_ASSOC) ?: [];

    $stSubPAll = $db->prepare("
        SELECT " . implode(', ', $subPaySelects) . "
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND tt.Trang_Thai = 'thanh_cong'
          AND {$dpScopeSql}
          AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) BETWEEN :f AND :t
    ");
    $stSubPAll->execute([':f' => $fromDate, ':t' => $toDate]);
    $rSubPAll = $stSubPAll->fetch(PDO::FETCH_ASSOC) ?: [];

    foreach ($subKeys4 as $idx => $subKey) {
        $classBreakdown[$subKey] = [
            'orders'    => (int)($rSubBAll['cnt_' . $idx] ?? 0),
            'valid_gmv' => (float)($rSubBAll['gmv_' . $idx] ?? 0),
            'paid_tx'   => (int)($rSubPAll['tx_' . $idx] ?? 0),
            'collected' => (float)($rSubPAll['paid_' . $idx] ?? 0),
        ];
    }
    $classBreakdown['actual'] = $classBreakdown['commercial_verified'];
    $classBreakdown['test']   = $classBreakdown['sandbox'];
    $classBreakdown['historical'] = [
        'orders'    => $classBreakdown['internal_thesis']['orders'] + $classBreakdown['historical_demo']['orders'],
        'valid_gmv' => $classBreakdown['internal_thesis']['valid_gmv'] + $classBreakdown['historical_demo']['valid_gmv'],
        'paid_tx'   => $classBreakdown['internal_thesis']['paid_tx'] + $classBreakdown['historical_demo']['paid_tx'],
        'collected' => $classBreakdown['internal_thesis']['collected'] + $classBreakdown['historical_demo']['collected'],
    ];

    $dgScopeSql = boBuildReviewScopeWhere('dg', 'k', $dataScope);
    $stRev = $db->query("
        SELECT COUNT(*) AS cnt, COALESCE(AVG(dg.So_Diem), 0) AS avg_sc
        FROM DANHGIA dg
        JOIN KHACHSAN k ON k.Ma_Khach_San = dg.Ma_Khach_San
        WHERE dg.Ma_Khach_San IN ({$inSql}) AND dg.Trang_Thai = 'active' AND {$dgScopeSql}
    ")->fetch(PDO::FETCH_ASSOC);
    if ($stRev) {
        $summary['review_count'] = (int)$stRev['cnt'];
        $summary['avg_rating']   = round((float)$stRev['avg_sc'], 1);
    }

    // Breakdown theo khách sạn (đồng bộ 6 phạm vi; xuất CSV không phân trang, bảng hiển thị phân trang chuẩn)
    $dp2Scope = boBuildBookingScopeWhere('dp2', 'k', $dataScope);
    $tt2Scope = boBuildPaymentScopeWhere('tt2', 'dp2', 'k', $dataScope);
    $dp3Scope = boBuildBookingScopeWhere('dp3', 'k', $dataScope);
    $ht2Scope = boBuildRefundScopeWhere('ht2', 'dp3', 'k', $dataScope);
    $dp4Scope = boBuildBookingScopeWhere('dp4', 'k', $dataScope);
    $dp5Scope = boBuildBookingScopeWhere('dp5', 'k', $dataScope);
    $dp6Scope = boBuildBookingScopeWhere('dp6', 'k', $dataScope);
    $tp3Scope = boBuildPaymentScopeWhere('tp3', 'dp6', 'k', $dataScope);
    $htg2Scope = boBuildRefundScopeWhere('htg2', 'dp6', 'k', $dataScope);
    $htr2Scope = boBuildRefundScopeWhere('htr2', 'dp6', 'k', $dataScope);
    $outerHotelFilter = ($rawHotelId > 0) ? "k.Ma_Khach_San IN ({$inSql})" : "k.Ma_Khach_San IN ({$inSql}) AND {$ksScopeSql}";

    $totalRows  = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN k WHERE {$outerHotelFilter}")->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;
    $bkLimitSql = $isCsvExport ? '' : "LIMIT {$perPage} OFFSET {$offset}";

    $stBk = $db->prepare("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai, k.So_Sao,
               COUNT(dp.Ma_Dat_Phong) AS so_don,
               SUM(CASE WHEN dp.Ma_Dat_Phong IS NOT NULL AND dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS don_hop_le,
               COALESCE(SUM(CASE WHEN dp.Ma_Dat_Phong IS NOT NULL AND dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS tong_gia_tri,
               (SELECT COALESCE(SUM(tt2.So_Tien), 0)
                FROM THANHTOAN tt2 JOIN DATPHONG dp2 ON dp2.Ma_Dat_Phong = tt2.Ma_Dat_Phong
                WHERE dp2.Ma_Khach_San = k.Ma_Khach_San AND tt2.Trang_Thai = 'thanh_cong'
                  AND {$dp2Scope} AND {$tt2Scope}
                  AND DATE(COALESCE(tt2.Ngay_Thanh_Toan, dp2.Ngay_Tao)) BETWEEN :f2 AND :t2) AS da_thu,
               (SELECT COALESCE(SUM(ht2.So_Tien_Hoan_Thuc_Te), 0)
                FROM HOANTIEN ht2 JOIN DATPHONG dp3 ON dp3.Ma_Dat_Phong = ht2.Ma_Dat_Phong
                WHERE dp3.Ma_Khach_San = k.Ma_Khach_San AND ht2.Trang_Thai = 'da_hoan_tien'
                  AND {$dp3Scope} AND {$ht2Scope}
                  AND DATE(COALESCE(ht2.Ngay_Hoan_Thanh, ht2.Ngay_Xu_Ly, ht2.Ngay_Yeu_Cau)) BETWEEN :f3 AND :t3) AS da_hoan,
               (SELECT COALESCE(SUM(hh2.Tien_Hoa_Hong_Du_Kien), 0)
                FROM HOA_HONG_DON hh2 JOIN DATPHONG dp4 ON dp4.Ma_Dat_Phong = hh2.Ma_Dat_Phong
                WHERE hh2.Ma_Khach_San = k.Ma_Khach_San AND dp4.Trang_Thai_Dat_Phong != 'da_huy' AND hh2.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan'
                  AND {$dp4Scope}
                  AND DATE(dp4.Ngay_Tao) BETWEEN :f4 AND :t4) AS hoa_hong,
               (SELECT COALESCE(SUM(hh3.Tien_Hoa_Hong_Thuc_Nhan), 0)
                FROM HOA_HONG_DON hh3 JOIN DATPHONG dp5 ON dp5.Ma_Dat_Phong = hh3.Ma_Dat_Phong
                WHERE hh3.Ma_Khach_San = k.Ma_Khach_San AND dp5.Trang_Thai_Dat_Phong != 'da_huy' AND hh3.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan'
                  AND {$dp5Scope}
                  AND DATE(dp5.Ngay_Tao) BETWEEN :f5 AND :t5) AS hoa_hong_thuc_nhan,
               (SELECT COALESCE(SUM(GREATEST(0,
                   dp6.Tong_Tien
                   - COALESCE((SELECT SUM(htg2.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg2 WHERE htg2.Ma_Dat_Phong = dp6.Ma_Dat_Phong AND htg2.Trang_Thai = 'da_hoan_tien' AND htg2.Loai_Hoan_Tien = 'boi_thuong_uu_dai' AND {$htg2Scope}), 0)
                   - GREATEST(0,
                       COALESCE((SELECT SUM(tp3.So_Tien) FROM THANHTOAN tp3 WHERE tp3.Ma_Dat_Phong = dp6.Ma_Dat_Phong AND tp3.Trang_Thai = 'thanh_cong' AND {$tp3Scope}), 0)
                       - COALESCE((SELECT SUM(htr2.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr2 WHERE htr2.Ma_Dat_Phong = dp6.Ma_Dat_Phong AND htr2.Trang_Thai = 'da_hoan_tien' AND {$htr2Scope}), 0)
                   )
               )), 0)
                FROM DATPHONG dp6
                WHERE dp6.Ma_Khach_San = k.Ma_Khach_San AND dp6.Trang_Thai_Dat_Phong != 'da_huy'
                  AND {$dp6Scope}
                  AND DATE(dp6.Ngay_Tao) BETWEEN :f6 AND :t6) AS con_phai_thu
        FROM KHACHSAN k
        LEFT JOIN DATPHONG dp ON dp.Ma_Khach_San = k.Ma_Khach_San
          AND DATE(dp.Ngay_Tao) BETWEEN :f1 AND :t1
          AND {$dpScopeSql}
        WHERE {$outerHotelFilter}
        GROUP BY k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai, k.So_Sao
        ORDER BY da_thu DESC, tong_gia_tri DESC, k.Ma_Khach_San ASC
        {$bkLimitSql}
    ");
    $stBk->execute([
        ':f1' => $fromDate, ':t1' => $toDate,
        ':f2' => $fromDate, ':t2' => $toDate,
        ':f3' => $fromDate, ':t3' => $toDate,
        ':f4' => $fromDate, ':t4' => $toDate,
        ':f5' => $fromDate, ':t5' => $toDate,
        ':f6' => $fromDate, ':t6' => $toDate,
    ]);
    $hotelBreakdown = $stBk->fetchAll(PDO::FETCH_ASSOC);

    // [BC172 / AI-P1-02] Per-hotel DATPHONG_DICHVU split within identical scope & date window
    $hotelSvcMap = [];
    if (!empty($hotelBreakdown)) {
        $stBkSvc = $db->prepare("
            SELECT dp.Ma_Khach_San,
                   COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS dich_vu_gia_tri
            FROM DATPHONG_DICHVU dpdv
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
              AND {$dpScopeSql}
            GROUP BY dp.Ma_Khach_San
        ");
        $stBkSvc->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stBkSvc->fetchAll(PDO::FETCH_ASSOC) as $_bsRow) {
            $hotelSvcMap[(int)$_bsRow['Ma_Khach_San']] = round((float)$_bsRow['dich_vu_gia_tri'], 2);
        }
        foreach ($hotelBreakdown as &$_hbRow) {
            $_hSvc = $hotelSvcMap[(int)$_hbRow['Ma_Khach_San']] ?? 0.0;
            $_hbRow['dich_vu_gia_tri'] = $_hSvc;
            $_hbRow['phong_gia_tri']   = round(max(0.0, (float)$_hbRow['tong_gia_tri'] - $_hSvc), 2);
        }
        unset($_hbRow);
    }

    // Biểu đồ theo tháng: hợp nhất tháng có đơn, tháng có thanh toán và tháng có hoàn tiền theo đúng 6 phạm vi
    $monthMap = [];
    $stMonBook = $db->prepare("
        SELECT DATE_FORMAT(dp.Ngay_Tao, '%Y-%m') AS thang,
               COUNT(*) AS so_don,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS gia_tri_don
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND {$dpScopeSql}
          AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
        GROUP BY DATE_FORMAT(dp.Ngay_Tao, '%Y-%m')
    ");
    $stMonBook->execute([':f' => $fromDate, ':t' => $toDate]);
    foreach ($stMonBook->fetchAll(PDO::FETCH_ASSOC) as $mb) {
        $m = (string)$mb['thang'];
        $monthMap[$m] = ['thang' => $m, 'so_don' => (int)$mb['so_don'], 'gia_tri_don' => (float)$mb['gia_tri_don'], 'thu_gop' => 0.0, 'da_hoan' => 0.0, 'thuc_thu' => 0.0];
    }

    $dpmScope = boBuildBookingScopeWhere('dpm', 'km', $dataScope);
    $ttmScope = boBuildPaymentScopeWhere('ttm', 'dpm', 'km', $dataScope);
    $stMonPay = $db->prepare("
        SELECT DATE_FORMAT(COALESCE(ttm.Ngay_Thanh_Toan, dpm.Ngay_Tao), '%Y-%m') AS thang,
               COALESCE(SUM(ttm.So_Tien), 0) AS thu_gop
        FROM THANHTOAN ttm
        JOIN DATPHONG dpm ON dpm.Ma_Dat_Phong = ttm.Ma_Dat_Phong
        JOIN KHACHSAN km  ON km.Ma_Khach_San  = dpm.Ma_Khach_San
        WHERE dpm.Ma_Khach_San IN ({$inSql})
          AND ttm.Trang_Thai = 'thanh_cong'
          AND {$dpmScope}
          AND {$ttmScope}
          AND DATE(COALESCE(ttm.Ngay_Thanh_Toan, dpm.Ngay_Tao)) BETWEEN :f AND :t
        GROUP BY thang
    ");
    $stMonPay->execute([':f' => $fromDate, ':t' => $toDate]);
    foreach ($stMonPay->fetchAll(PDO::FETCH_ASSOC) as $mp) {
        $m = (string)$mp['thang'];
        if (!isset($monthMap[$m])) {
            $monthMap[$m] = ['thang' => $m, 'so_don' => 0, 'gia_tri_don' => 0.0, 'thu_gop' => 0.0, 'da_hoan' => 0.0, 'thuc_thu' => 0.0];
        }
        $monthMap[$m]['thu_gop'] = (float)$mp['thu_gop'];
    }

    $dprScope = boBuildBookingScopeWhere('dpr', 'kr', $dataScope);
    $htmScope = boBuildRefundScopeWhere('htm', 'dpr', 'kr', $dataScope);
    $stMonRef = $db->prepare("
        SELECT DATE_FORMAT(COALESCE(htm.Ngay_Hoan_Thanh, htm.Ngay_Xu_Ly, htm.Ngay_Yeu_Cau), '%Y-%m') AS thang,
               COALESCE(SUM(htm.So_Tien_Hoan_Thuc_Te), 0) AS da_hoan
        FROM HOANTIEN htm
        JOIN DATPHONG dpr ON dpr.Ma_Dat_Phong = htm.Ma_Dat_Phong
        JOIN KHACHSAN kr  ON kr.Ma_Khach_San  = dpr.Ma_Khach_San
        WHERE dpr.Ma_Khach_San IN ({$inSql})
          AND htm.Trang_Thai = 'da_hoan_tien'
          AND {$dprScope}
          AND {$htmScope}
          AND DATE(COALESCE(htm.Ngay_Hoan_Thanh, htm.Ngay_Xu_Ly, htm.Ngay_Yeu_Cau)) BETWEEN :f AND :t
        GROUP BY thang
    ");
    $stMonRef->execute([':f' => $fromDate, ':t' => $toDate]);
    foreach ($stMonRef->fetchAll(PDO::FETCH_ASSOC) as $mr) {
        $m = (string)$mr['thang'];
        if (!isset($monthMap[$m])) {
            $monthMap[$m] = ['thang' => $m, 'so_don' => 0, 'gia_tri_don' => 0.0, 'thu_gop' => 0.0, 'da_hoan' => 0.0, 'thuc_thu' => 0.0];
        }
        $monthMap[$m]['da_hoan'] = (float)$mr['da_hoan'];
    }
    ksort($monthMap);
    foreach ($monthMap as &$mm) {
        $mm['thuc_thu'] = max(0.0, round($mm['thu_gop'] - $mm['da_hoan'], 2));
    }
    unset($mm);
    $monthlySeries = array_values($monthMap);

    // [BC173 / WR-HA-022] Daily breakdown (bookings, room vs service vs incidental, net collected, commission, occupancy)
    $dailyMap = [];
    $initDayRow = static function (string $d): array {
        return [
            'ngay'             => $d,
            'so_don'           => 0,
            'don_hop_le'       => 0,
            'don_huy'          => 0,
            'phong_gia_tri'    => 0.0,
            'dich_vu_gia_tri'  => 0.0,
            'phu_thu_phat_sinh'=> 0.0,
            'gia_tri_don'      => 0.0,
            'thu_gop'          => 0.0,
            'da_hoan'          => 0.0,
            'thuc_thu'         => 0.0,
            'hoa_hong_dk'      => 0.0,
            'hoa_hong_tn'      => 0.0,
            'tong_phong_mo'    => 0,
            'phong_da_dat'     => 0,
            'ty_le_lap_day'    => null,
        ];
    };

    try {
        $stDayBk = $db->prepare("
            SELECT DATE(dp.Ngay_Tao) AS d,
                   COUNT(*) AS so_don,
                   SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS don_hop_le,
                   SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END) AS don_huy,
                   COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS gia_tri_don
            FROM DATPHONG dp
            JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND {$dpScopeSql}
              AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
            GROUP BY DATE(dp.Ngay_Tao)
        ");
        $stDayBk->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDayBk->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $d = (string)$dr['d'];
            if (!isset($dailyMap[$d])) $dailyMap[$d] = $initDayRow($d);
            $dailyMap[$d]['so_don']      = (int)$dr['so_don'];
            $dailyMap[$d]['don_hop_le']  = (int)$dr['don_hop_le'];
            $dailyMap[$d]['don_huy']     = (int)$dr['don_huy'];
            $dailyMap[$d]['gia_tri_don'] = round((float)$dr['gia_tri_don'], 2);
        }

        $stDaySvc = $db->prepare("
            SELECT DATE(dp.Ngay_Tao) AS d,
                   COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dpdv.Thanh_Tien ELSE 0 END), 0) AS svc_amt
            FROM DATPHONG_DICHVU dpdv
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpdv.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND {$dpScopeSql}
              AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
            GROUP BY DATE(dp.Ngay_Tao)
        ");
        $stDaySvc->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDaySvc->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $d = (string)$dr['d'];
            if (!isset($dailyMap[$d])) $dailyMap[$d] = $initDayRow($d);
            $dailyMap[$d]['dich_vu_gia_tri'] = round((float)$dr['svc_amt'], 2);
        }

        $stDayInc = $db->prepare("
            SELECT DATE(cp.Ngay_Tao) AS d,
                   COALESCE(SUM(CASE WHEN cp.Trang_Thai != 'mien_phi' THEN cp.So_Tien ELSE 0 END), 0) AS inc_amt
            FROM CHI_PHI_PHAT_SINH_LUUTRU cp
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND {$dpScopeSql}
              AND DATE(cp.Ngay_Tao) BETWEEN :f AND :t
            GROUP BY DATE(cp.Ngay_Tao)
        ");
        $stDayInc->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDayInc->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $d = (string)$dr['d'];
            if (!isset($dailyMap[$d])) $dailyMap[$d] = $initDayRow($d);
            $dailyMap[$d]['phu_thu_phat_sinh'] = round((float)$dr['inc_amt'], 2);
        }

        $stDayPay = $db->prepare("
            SELECT DATE(COALESCE(ttm.Ngay_Thanh_Toan, dpm.Ngay_Tao)) AS d,
                   COALESCE(SUM(ttm.So_Tien), 0) AS thu_gop
            FROM THANHTOAN ttm
            JOIN DATPHONG dpm ON dpm.Ma_Dat_Phong = ttm.Ma_Dat_Phong
            JOIN KHACHSAN km  ON km.Ma_Khach_San  = dpm.Ma_Khach_San
            WHERE dpm.Ma_Khach_San IN ({$inSql})
              AND ttm.Trang_Thai = 'thanh_cong'
              AND {$dpmScope}
              AND {$ttmScope}
              AND DATE(COALESCE(ttm.Ngay_Thanh_Toan, dpm.Ngay_Tao)) BETWEEN :f AND :t
            GROUP BY d
        ");
        $stDayPay->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDayPay->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $d = (string)$dr['d'];
            if (!isset($dailyMap[$d])) $dailyMap[$d] = $initDayRow($d);
            $dailyMap[$d]['thu_gop'] = round((float)$dr['thu_gop'], 2);
        }

        $stDayRef = $db->prepare("
            SELECT DATE(COALESCE(htm.Ngay_Hoan_Thanh, htm.Ngay_Xu_Ly, htm.Ngay_Yeu_Cau)) AS d,
                   COALESCE(SUM(htm.So_Tien_Hoan_Thuc_Te), 0) AS da_hoan
            FROM HOANTIEN htm
            JOIN DATPHONG dpr ON dpr.Ma_Dat_Phong = htm.Ma_Dat_Phong
            JOIN KHACHSAN kr  ON kr.Ma_Khach_San  = dpr.Ma_Khach_San
            WHERE dpr.Ma_Khach_San IN ({$inSql})
              AND htm.Trang_Thai = 'da_hoan_tien'
              AND {$dprScope}
              AND {$htmScope}
              AND DATE(COALESCE(htm.Ngay_Hoan_Thanh, htm.Ngay_Xu_Ly, htm.Ngay_Yeu_Cau)) BETWEEN :f AND :t
            GROUP BY d
        ");
        $stDayRef->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDayRef->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $d = (string)$dr['d'];
            if (!isset($dailyMap[$d])) $dailyMap[$d] = $initDayRow($d);
            $dailyMap[$d]['da_hoan'] = round((float)$dr['da_hoan'], 2);
        }

        $stDayCom = $db->prepare("
            SELECT DATE(dp.Ngay_Tao) AS d,
                   COALESCE(SUM(hh.Tien_Hoa_Hong_Du_Kien), 0) AS dk,
                   COALESCE(SUM(hh.Tien_Hoa_Hong_Thuc_Nhan), 0) AS tn
            FROM HOA_HONG_DON hh
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hh.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE hh.Ma_Khach_San IN ({$inSql})
              AND dp.Trang_Thai_Dat_Phong != 'da_huy'
              AND hh.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan'
              AND {$dpScopeSql}
              AND DATE(dp.Ngay_Tao) BETWEEN :f AND :t
            GROUP BY DATE(dp.Ngay_Tao)
        ");
        $stDayCom->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDayCom->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $d = (string)$dr['d'];
            if (!isset($dailyMap[$d])) $dailyMap[$d] = $initDayRow($d);
            $dailyMap[$d]['hoa_hong_dk'] = round((float)$dr['dk'], 2);
            $dailyMap[$d]['hoa_hong_tn'] = round((float)$dr['tn'], 2);
        }

        // Daily occupancy from PHONG_TON (attached to activity days, or all days if daily_mode=all_with_occ)
        $stDayOcc = $db->prepare("
            SELECT pt.Ngay_Luu_Tru AS d,
                   COALESCE(SUM(GREATEST(0, pt.Tong_So_Phong - COALESCE(pt.So_Phong_Bao_Tri, 0))), 0) AS cap_rooms,
                   COALESCE(SUM(pt.So_Phong_Da_Dat), 0) AS booked_rooms
            FROM PHONG_TON pt
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San IN ({$inSql})
              AND lp.Trang_Thai = 'active'
              AND pt.Ngay_Luu_Tru BETWEEN :f AND :t
            GROUP BY pt.Ngay_Luu_Tru
        ");
        $stDayOcc->execute([':f' => $fromDate, ':t' => $toDate]);
        foreach ($stDayOcc->fetchAll(PDO::FETCH_ASSOC) as $or) {
            $d = (string)$or['d'];
            if (!isset($dailyMap[$d]) && $dailyMode !== 'all_with_occ') {
                continue;
            }
            if (!isset($dailyMap[$d])) {
                $dailyMap[$d] = $initDayRow($d);
            }
            $cap = (int)$or['cap_rooms'];
            $bkR = (int)$or['booked_rooms'];
            $dailyMap[$d]['tong_phong_mo'] = $cap;
            $dailyMap[$d]['phong_da_dat']  = $bkR;
            $dailyMap[$d]['ty_le_lap_day'] = $cap > 0 ? round(min(100.0, ($bkR / $cap) * 100.0), 1) : 0.0;
        }

        krsort($dailyMap);
        foreach ($dailyMap as &$dm) {
            $dm['phong_gia_tri'] = round(max(0.0, $dm['gia_tri_don'] - $dm['dich_vu_gia_tri']), 2);
            $dm['thuc_thu']      = round(max(0.0, $dm['thu_gop'] - $dm['da_hoan']), 2);
        }
        unset($dm);
        $dailySeries = array_values($dailyMap);
    } catch (Throwable $e) {
        $dailySeries = [];
    }

    // [BC178 / PMS-BUG-13b] Lịch sử thao tác của đối tác / quản trị trên phạm vi khách sạn (gộp thêm LICHSU_LUUTRU PMS)
    $auditLogs = $db->query("
        (SELECT g.Thoi_Diem_Thay_Doi AS Thoi_Gian, 'Cập nhật giá phòng' AS Loai,
                ks.Ma_Khach_San, ks.Ten_Khach_San,
                CONCAT(lp.Ten_Loai_Phong, ' (', DATE_FORMAT(g.Ngay_Ap_Dung, '%d/%m/%Y'), '): ',
                       COALESCE(FORMAT(g.Gia_Thuc_Te_Truoc, 0), 'Mới'), ' → ', FORMAT(g.Gia_Thuc_Te_Sau, 0), ' ₫') AS Chi_Tiet,
                COALESCE(u.Ho_Ten, CONCAT('#', g.Nguoi_Thuc_Hien)) AS Nguoi_Thuc_Hien,
                g.Vai_Tro_Thuc_Hien AS Vai_Tro
         FROM LICH_SU_GIA_PHONG g
         JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = g.Ma_Loai_Phong
         JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
         LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = g.Nguoi_Thuc_Hien
         WHERE ks.Ma_Khach_San IN ({$inSql})
         ORDER BY g.Thoi_Diem_Thay_Doi DESC LIMIT 12)
        UNION ALL
        (SELECT t.Thoi_Diem_Thay_Doi AS Thoi_Gian, 'Cập nhật lịch tồn' AS Loai,
                ks2.Ma_Khach_San, ks2.Ten_Khach_San,
                CONCAT(lp2.Ten_Loai_Phong, ' (', DATE_FORMAT(t.Ngay_Luu_Tru, '%d/%m/%Y'), '): trống ',
                       COALESCE(t.So_Phong_Trong_Truoc, 0), ' → ', t.So_Phong_Trong_Sau,
                       CASE WHEN t.Dung_Ban_Sau = 1 THEN ' [Dừng bán]' ELSE '' END) AS Chi_Tiet,
                COALESCE(u2.Ho_Ten, CONCAT('#', t.Nguoi_Thuc_Hien)) AS Nguoi_Thuc_Hien,
                t.Vai_Tro_Thuc_Hien AS Vai_Tro
         FROM LICH_SU_TON_PHONG t
         JOIN LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = t.Ma_Loai_Phong
         JOIN KHACHSAN ks2 ON ks2.Ma_Khach_San = lp2.Ma_Khach_San
         LEFT JOIN NGUOIDUNG u2 ON u2.Ma_Nguoi_Dung = t.Nguoi_Thuc_Hien
         WHERE ks2.Ma_Khach_San IN ({$inSql})
         ORDER BY t.Thoi_Diem_Thay_Doi DESC LIMIT 12)
        UNION ALL
        (SELECT p.Ngay_Thuc_Hien AS Thoi_Gian, 'Chính sách đặt cọc' AS Loai,
                ks3.Ma_Khach_San, ks3.Ten_Khach_San,
                CONCAT(p.Hanh_Dong, ': ', COALESCE(p.Ghi_Chu, '')) AS Chi_Tiet,
                COALESCE(u3.Ho_Ten, CONCAT('#', p.Ma_Nguoi_Thuc_Hien)) AS Nguoi_Thuc_Hien,
                p.Vai_Tro_Thuc_Hien AS Vai_Tro
         FROM LICH_SU_CHINH_SACH_THANH_TOAN p
         JOIN KHACHSAN ks3 ON ks3.Ma_Khach_San = p.Ma_Khach_San
         LEFT JOIN NGUOIDUNG u3 ON u3.Ma_Nguoi_Dung = p.Ma_Nguoi_Thuc_Hien
         WHERE ks3.Ma_Khach_San IN ({$inSql})
         ORDER BY p.Ngay_Thuc_Hien DESC LIMIT 10)
        UNION ALL
        (SELECT ls.Thoi_Gian AS Thoi_Gian, 'Vận hành lưu trú (PMS)' AS Loai,
                ks4.Ma_Khach_San, ks4.Ten_Khach_San,
                CONCAT(
                    CASE LOWER(TRIM(ls.Hanh_Dong))
                        WHEN 'pre_assign' THEN 'Phân phòng trước'
                        WHEN 'pre_assign_released' THEN 'Hủy phân phòng trước'
                        WHEN 'room_assign' THEN 'Phân phòng lưu trú'
                        WHEN 'check_in' THEN 'Nhận phòng'
                        WHEN 'room_change' THEN 'Chuyển phòng'
                        WHEN 'in_stay_service' THEN 'Thêm dịch vụ lưu trú'
                        WHEN 'incidental_add' THEN 'Ghi nhận phí phát sinh'
                        WHEN 'incidental_edit' THEN 'Điều chỉnh phí phát sinh'
                        WHEN 'incidental_void' THEN 'Hủy phí phát sinh'
                        WHEN 'incidental_status' THEN 'Cập nhật thanh toán phát sinh'
                        WHEN 'check_out' THEN 'Trả phòng'
                        WHEN 'no_show' THEN 'Khách không đến'
                        WHEN 'update' THEN 'Cập nhật lưu trú'
                        WHEN 'nhan_phong' THEN 'Nhận phòng'
                        WHEN 'tra_phong' THEN 'Trả phòng'
                        WHEN 'chuyen_phong' THEN 'Chuyển phòng'
                        WHEN 'gan_phong' THEN 'Phân phòng lưu trú'
                        WHEN 'phan_phong_truoc' THEN 'Phân phòng trước'
                        WHEN 'them_chi_phi' THEN 'Ghi nhận phí phát sinh'
                        WHEN 'cap_nhat_chi_phi' THEN 'Điều chỉnh phí phát sinh'
                        WHEN 'huy_chi_phi' THEN 'Hủy phí phát sinh'
                        WHEN 'them_dich_vu' THEN 'Thêm dịch vụ lưu trú'
                        ELSE 'Cập nhật lưu trú'
                    END,
                    CASE WHEN dp4.Ma_Don_Dat_Phong IS NOT NULL THEN CONCAT(' · Đơn ', dp4.Ma_Don_Dat_Phong) ELSE CONCAT(' · Đơn #', ls.Ma_Dat_Phong) END,
                    CASE WHEN ls.So_Phong_Thuc_Te IS NOT NULL AND ls.So_Phong_Thuc_Te <> '' THEN CONCAT(' · Phòng ', ls.So_Phong_Thuc_Te) ELSE '' END,
                    CASE WHEN ls.Ghi_Chu IS NOT NULL AND ls.Ghi_Chu <> '' THEN CONCAT(': ', ls.Ghi_Chu) ELSE '' END
                ) AS Chi_Tiet,
                COALESCE(u4.Ho_Ten, CONCAT('#', ls.Ma_Nguoi_Thuc_Hien)) AS Nguoi_Thuc_Hien,
                COALESCE(u4.Vai_Tro, 'hotel_admin') AS Vai_Tro
         FROM LICHSU_LUUTRU ls
         JOIN KHACHSAN ks4 ON ks4.Ma_Khach_San = ls.Ma_Khach_San
         LEFT JOIN DATPHONG dp4 ON dp4.Ma_Dat_Phong = ls.Ma_Dat_Phong
         LEFT JOIN NGUOIDUNG u4 ON u4.Ma_Nguoi_Dung = ls.Ma_Nguoi_Thuc_Hien
         WHERE ls.Ma_Khach_San IN ({$inSql})
         ORDER BY ls.Thoi_Gian DESC LIMIT 12)
        ORDER BY Thoi_Gian DESC LIMIT 30
    ")->fetchAll(PDO::FETCH_ASSOC);
}

if ($isCsvExport) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="Bao_Cao_Khach_San_' . $dataScope . '_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Pham_Vi_Du_Lieu', 'Ma_Khach_San', 'Ten_Khach_San', 'Trang_Thai', 'Tong_Don', 'Don_Hop_Le', 'Doanh_Thu_Phong_VND', 'Doanh_Thu_Dich_Vu_VND', 'Gia_Tri_Don_VND', 'Da_Thu_VND', 'Da_Hoan_VND', 'Thuc_Thu_Thuan_VND', 'Hoa_Hong_Du_Kien_VND', 'Hoa_Hong_Thuc_Nhan_VND', 'Con_Phai_Thu_VND'], ',', '"', '\\');
    foreach ($hotelBreakdown as $hb) {
        $net = max(0.0, (float)$hb['da_thu'] - (float)$hb['da_hoan']);
        fputcsv($out, [
            (string)$scopeMeta['label'],
            (int)$hb['Ma_Khach_San'],
            (string)$hb['Ten_Khach_San'],
            (string)$hb['Trang_Thai'],
            (int)$hb['so_don'],
            (int)$hb['don_hop_le'],
            (float)($hb['phong_gia_tri'] ?? $hb['tong_gia_tri']),
            (float)($hb['dich_vu_gia_tri'] ?? 0),
            (float)$hb['tong_gia_tri'],
            (float)$hb['da_thu'],
            (float)$hb['da_hoan'],
            $net,
            (float)$hb['hoa_hong'],
            (float)($hb['hoa_hong_thuc_nhan'] ?? 0),
            (float)($hb['con_phai_thu'] ?? 0),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

if ($isDailyCsv) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="Bao_Cao_Theo_Ngay_' . $dataScope . '_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Ngay', 'Tong_Don', 'Don_Hop_Le', 'Don_Huy', 'Ty_Le_Lap_Day_Pct',
        'Doanh_Thu_Phong_VND', 'Doanh_Thu_Dich_Vu_VND', 'Phu_Thu_Phat_Sinh_VND',
        'Gia_Tri_Don_Hop_Le_VND', 'Da_Thu_VND', 'Da_Hoan_VND', 'Thuc_Thu_Thuan_VND',
        'Hoa_Hong_Du_Kien_VND', 'Hoa_Hong_Thuc_Nhan_VND',
    ], ',', '"', '\\');
    foreach ($dailySeries as $dr) {
        fputcsv($out, [
            (string)$dr['ngay'],
            (int)$dr['so_don'],
            (int)$dr['don_hop_le'],
            (int)$dr['don_huy'],
            $dr['ty_le_lap_day'] !== null ? (float)$dr['ty_le_lap_day'] : '',
            (float)$dr['phong_gia_tri'],
            (float)$dr['dich_vu_gia_tri'],
            (float)$dr['phu_thu_phat_sinh'],
            (float)$dr['gia_tri_don'],
            (float)$dr['thu_gop'],
            (float)$dr['da_hoan'],
            (float)$dr['thuc_thu'],
            (float)$dr['hoa_hong_dk'],
            (float)$dr['hoa_hong_tn'],
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$pageTitle = (isHotelAdmin() ? 'Thống kê doanh thu' : 'Báo cáo Doanh thu & Lịch sử Thao tác') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/bao-cao.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// Thống kê phân loại cổng thanh toán cho biểu đồ Doughnut (chỉ đọc, đồng bộ 6 phạm vi)
$payTxCount  = 0;
$gatewayRows = [];
if (!empty($targetIds)) {
    $inSqlGw = implode(',', array_map('intval', $targetIds));
    $stGw = $db->prepare("
        SELECT tt.Cong_Thanh_Toan, COUNT(*) AS cnt, COALESCE(SUM(tt.So_Tien), 0) AS total_amt
        FROM   THANHTOAN tt
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE  dp.Ma_Khach_San IN ({$inSqlGw})
          AND  tt.Trang_Thai = 'thanh_cong'
          AND  {$dpScopeSql}
          AND  {$ttScopeSql}
          AND  DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) BETWEEN :f AND :t
        GROUP  BY tt.Cong_Thanh_Toan
        ORDER  BY total_amt DESC
    ");
    $stGw->execute([':f' => $fromDate, ':t' => $toDate]);
    $gatewayRows = $stGw->fetchAll(PDO::FETCH_ASSOC);
    foreach ($gatewayRows as &$gr) {
        $payTxCount += (int)$gr['cnt'];
        $gr['gw_label'] = function_exists('admGetPaymentGatewayLabel')
            ? admGetPaymentGatewayLabel((string)$gr['Cong_Thanh_Toan'])
            : getPaymentGatewayLabel((string)$gr['Cong_Thanh_Toan']);
    }
    unset($gr);
}

$roleLabelTxt = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : 'Admin Tổng';
$reportScopeTitle = ($rawHotelId > 0 && isset($hotelsById[$rawHotelId]))
    ? ('#' . $rawHotelId . ' · ' . (string)$hotelsById[$rawHotelId]['Ten_Khach_San'])
    : ('Toàn hệ thống (' . count($manageableHotels) . ' khách sạn)');

$revAlerts = [];
if ((int)$summary['unverified_refund_count'] > 0) {
    $revAlerts[] = [
        'key'            => 'report.unverified_refunds',
        'severity'       => 'action',
        'category'       => 'finance',
        'category_label' => 'Đối soát hoàn tiền',
        'title'          => (int)$summary['unverified_refund_count'] . ' giao dịch hoàn tiền lịch sử (' . formatPrice($summary['unverified_refund_sum']) . ') thiếu chứng từ xác nhận',
        'cause'          => 'Hệ thống giữ nguyên lịch sử gốc, không tự tạo chứng từ giả và không trừ khoản chưa xác minh này vào Thực thu thuần.',
        'count'          => (int)$summary['unverified_refund_count'],
        'action_label'   => 'Tra cứu giao dịch hoàn',
        'action_url'     => BASE_URL . 'admin/thanh-toan/?status=hoan_tien',
    ];
}
if ((int)$summary['cancelled_unrefunded_count'] > 0 && (float)$summary['cancelled_unrefunded_cash'] > 0.01) {
    $revAlerts[] = [
        'key'            => 'report.cancelled_unrefunded_cash',
        'severity'       => 'action',
        'category'       => 'finance',
        'category_label' => 'Nghĩa vụ hoàn tiền',
        'title'          => (int)$summary['cancelled_unrefunded_count'] . ' đơn đã hủy còn giữ ' . formatPrice($summary['cancelled_unrefunded_cash']) . ' chưa hoàn trả',
        'cause'          => 'Khoản tiền thu thành công trên đơn đã hủy được ghi nhận theo dòng tiền thực thu nhưng là nghĩa vụ chờ hoàn trả/đối soát, KHÔNG ghi nhận hoa hồng (0 ₫) và KHÔNG đưa vào kỳ quyết toán đối tác.',
        'count'          => (int)$summary['cancelled_unrefunded_count'],
        'action_label'   => 'Đối soát hoàn tiền',
        'action_url'     => BASE_URL . 'admin/hoan-tien/',
    ];
}
if ($summary['orders_total'] > 0) {
    $clsParts = [
        'Thương mại xác minh: ' . (int)$classBreakdown['commercial_verified']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['commercial_verified']['collected']),
    ];
    if ($classBreakdown['sandbox']['orders'] > 0 || $classBreakdown['sandbox']['collected'] > 0) {
        $clsParts[] = 'Sandbox VNPAY: ' . (int)$classBreakdown['sandbox']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['sandbox']['collected']);
    }
    if ($classBreakdown['internal_thesis']['orders'] > 0 || $classBreakdown['internal_thesis']['collected'] > 0) {
        $clsParts[] = 'Nội bộ đồ án: ' . (int)$classBreakdown['internal_thesis']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['internal_thesis']['collected']);
    }
    if ($classBreakdown['historical_demo']['orders'] > 0 || $classBreakdown['historical_demo']['collected'] > 0) {
        $clsParts[] = 'Lịch sử mẫu ẩn: ' . (int)$classBreakdown['historical_demo']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['historical_demo']['collected']);
    }
    if (!empty($clsParts)) {
        $revAlerts[] = [
            'key'            => 'report.data_classification',
            'severity'       => 'info',
            'category'       => 'finance',
            'category_label' => 'Phân loại dữ liệu',
            'title'          => 'Phân tách nguồn dữ liệu (' . (string)$scopeMeta['label'] . ') — Doanh thu thương mại xác minh: ' . formatPrice($classBreakdown['commercial_verified']['collected']),
            'cause'          => implode(' · ', $clsParts) . '. Không đánh đồng dữ liệu lịch sử mẫu, nội bộ đồ án hoặc Sandbox với doanh thu thương mại.',
            'action_label'   => 'Xem phân loại dữ liệu',
            'action_url'     => BASE_URL . 'admin/dashboard/phan-loai-du-lieu.php',
        ];
    }
}
$rangeBadgeTxt = function_exists('admFormatDateRange')
    ? admFormatDateRange($fromDate, $toDate, ' – ')
    : (date('d/m/Y', strtotime($fromDate)) . ' – ' . date('d/m/Y', strtotime($toDate)));
?>
<div class="ha-page">
    <!-- Hero Header (Ocean-blue modern theme) -->
    <section class="ha-page-hero" style="background:linear-gradient(135deg,#0c4a6e 0%,#0284c7 58%,#0ea5e9 100%);color:#fff;border:0;box-shadow:0 12px 30px -12px rgba(2,132,199,0.5)">
        <div>
            <span class="ha-eyebrow" style="color:#bae6fd"><i class="fa-solid fa-chart-pie"></i> BÁO CÁO DOANH THU THEO KHÁCH SẠN</span>
            <h1 style="color:#fff">Báo cáo doanh thu, hoa hồng &amp; vận hành đối tác</h1>
            <p style="color:#e0f2fe">
                Khách sạn: <strong style="color:#fff"><?= e($reportScopeTitle) ?></strong> · Kỳ lọc: <strong style="color:#fff"><?= e($rangeBadgeTxt) ?></strong>.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <?php if (!empty($targetIds)): ?>
            <a href="?scope=<?= urlencode($dataScope) ?>&amp;hotel_id=<?= (int)$rawHotelId ?>&amp;from_date=<?= urlencode($fromDate) ?>&amp;to_date=<?= urlencode($toDate) ?>&amp;export=csv"
               class="ha-btn ha-btn--sm" style="background:#fff;color:#0369a1;border-color:#fff;font-weight:700">
                <i class="fa-solid fa-file-csv"></i> Xuất CSV / Excel
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/dashboard/?scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--sm" style="background:rgba(255,255,255,0.16);color:#fff;border-color:rgba(255,255,255,0.32)">
                <i class="fa-solid fa-chart-line"></i> Thống kê toàn hệ thống
            </a>
            <a href="<?= BASE_URL ?>admin/hoa-hong/?scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--sm" style="background:rgba(255,255,255,0.16);color:#fff;border-color:rgba(255,255,255,0.32)">
                <i class="fa-solid fa-percent"></i> Hoa hồng
            </a>
        </div>
    </section>

    <?php if ($scopeError !== ''): ?>
    <div class="ha-alert ha-alert--error">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= e($scopeError) ?></span>
    </div>
    <?php endif; ?>

    <?php if (empty($manageableHotels)): ?>
        <?php if (function_exists('admRenderEmptyState')): ?>
            <?= admRenderEmptyState('Chưa có khách sạn trong phạm vi báo cáo', 'Hiện chưa có dữ liệu khách sạn nào để tổng hợp báo cáo.', 'fa-chart-simple') ?>
        <?php else: ?>
            <div class="ha-card ha-empty"><i class="fa-solid fa-chart-simple"></i><div>Chưa có khách sạn nào để lập báo cáo.</div></div>
        <?php endif; ?>
    <?php else: ?>

    <!-- 5 Calm Neutral White KPI Cards (0 gradients, 0 duplicate Room/Service subline) -->
    <section class="ha-grad-grid-5" aria-label="Chỉ số doanh thu theo khách sạn">
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Tổng giá trị đơn hợp lệ (GMV)</span><span class="adm-stat-ico"><i class="fa-solid fa-file-invoice-dollar"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($summary['gross_booking']) ?></div>
            <div class="adm-stat-sub">Còn phải thu: <?= formatPrice($summary['pending_receivable']) ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Thực thu thuần</span><span class="adm-stat-ico"><i class="fa-solid fa-sack-dollar"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($summary['net_collected']) ?></div>
            <div class="adm-stat-sub">Thu <?= formatPrice($summary['paid_total']) ?> − Hoàn XN <?= formatPrice($summary['refunded_total']) ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Hoa hồng dự kiến</span><span class="adm-stat-ico"><i class="fa-solid fa-percent"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= formatPrice($summary['commission_est']) ?></div>
            <div class="adm-stat-sub">Thực nhận: <?= formatPrice($summary['commission_actual']) ?></div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Đơn đặt phòng</span><span class="adm-stat-ico"><i class="fa-solid fa-calendar-check"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= number_format($summary['orders_valid']) ?> <span style="font-size:13.5px;font-weight:600;color:#64748b">/ <?= number_format($summary['orders_total']) ?></span></div>
            <div class="adm-stat-sub">Tỷ lệ hủy: <?= number_format($summary['cancel_rate'], 1) ?>% (<?= (int)$summary['orders_cancelled'] ?> hủy)</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Thanh toán thành công</span><span class="adm-stat-ico"><i class="fa-solid fa-credit-card"></i></span></div>
            <div class="adm-stat-val" style="font-size:19px"><?= number_format($payTxCount) ?></div>
            <div class="adm-stat-sub">Đánh giá: <?= $summary['review_count'] > 0 ? ($summary['avg_rating'] . '/5 ★ (' . $summary['review_count'] . ')') : 'Chưa có' ?></div>
        </div>
    </section>

    <!-- Phân tách Doanh thu Phòng vs Dịch vụ vs Phụ thu phát sinh (Neutral card strip) -->
    <section class="ha-card ha-card--tight">
        <div class="adm-stat-strip-4">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Doanh thu Phòng (đơn hợp lệ)</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a"><?= formatPrice($summary['valid_room_revenue']) ?></div>
                <div style="font-size:11.5px;color:#64748b">Từ tiền phòng các đơn hợp lệ</div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Doanh thu Dịch vụ đi kèm</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a"><?= formatPrice($summary['valid_service_revenue']) ?></div>
                <div style="font-size:11.5px;color:#64748b"><?= number_format($summary['service_bookings_count']) ?> đơn có dịch vụ</div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Phụ thu phát sinh tại quầy</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a"><?= formatPrice($summary['incidental_total']) ?></div>
                <div style="font-size:11.5px;color:#64748b">Đã thu: <?= formatPrice($summary['incidental_paid']) ?> · Chưa thu: <?= formatPrice($summary['incidental_unpaid']) ?> (ngoài HH OTA)</div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Số ngày có hoạt động trong kỳ</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a"><?= number_format(count($dailySeries)) ?> ngày</div>
                <div style="font-size:11.5px;color:#64748b">Thương mại XN: <?= formatPrice($classBreakdown['commercial_verified']['collected'] ?? 0) ?></div>
            </div>
        </div>
    </section>

    <!-- Alerts: Data Classification & Unverified Historical Refunds -->
    <?php if (!empty($revAlerts)): ?>
        <?php if (function_exists('admRenderAlertStack')): ?>
            <?= admRenderAlertStack($revAlerts, ['max_visible' => 3, 'heading' => 'Lưu ý phân loại nguồn dữ liệu & đối soát']) ?>
        <?php elseif (function_exists('haRenderAlertStack')): ?>
            <?= haRenderAlertStack($revAlerts, ['max_visible' => 3, 'heading' => 'Lưu ý phân loại nguồn dữ liệu & đối soát']) ?>
        <?php endif; ?>
    <?php endif; ?>

    <!-- Filter Bar -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="adm-filter-bar adm-filter-bar--auto">
            <input type="hidden" name="scope" value="<?= e($dataScope) ?>">
            <div class="adm-filter-field" style="flex:2;min-width:230px">
                <label class="ha-label" for="bcHotelId">Phạm vi khách sạn</label>
                <select id="bcHotelId" name="hotel_id" class="ha-select">
                    <option value="0" <?= $rawHotelId === 0 ? 'selected' : '' ?>>Tất cả khách sạn (<?= count($manageableHotels) ?>)</option>
                    <?php foreach ($manageableHotels as $mh): ?>
                    <option value="<?= (int)$mh['Ma_Khach_San'] ?>" <?= (int)$mh['Ma_Khach_San'] === $rawHotelId ? 'selected' : '' ?>>
                        #<?= (int)$mh['Ma_Khach_San'] ?> · <?= e($mh['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="bcFromDate">Từ ngày</label>
                <input id="bcFromDate" type="date" name="from_date" class="ha-input" value="<?= e($fromDate) ?>">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="bcToDate">Đến ngày</label>
                <input id="bcToDate" type="date" name="to_date" class="ha-input" value="<?= e($toDate) ?>">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="bcDailyMode">Bảng chi tiết ngày</label>
                <select id="bcDailyMode" name="daily_mode" class="ha-select">
                    <option value="activity" <?= $dailyMode === 'activity' ? 'selected' : '' ?>>Ngày có đơn / GD</option>
                    <option value="all_with_occ" <?= $dailyMode === 'all_with_occ' ? 'selected' : '' ?>>Gồm cả ngày có tồn kho</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-filter"></i> Lọc báo cáo</button>
                <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
        <?php
        $admPresetRanges = [
            'Hôm nay'   => [date('Y-m-d'), date('Y-m-d')],
            '7 ngày'    => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
            '30 ngày'   => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
            'Tháng này' => [date('Y-m-01'), date('Y-m-t')],
            'Năm nay'   => [date('Y-01-01'), date('Y-12-31')],
        ];
        ?>
        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:10px;padding-top:10px;border-top:1px solid #f1f5f9">
            <span style="font-size:11.8px;font-weight:700;color:#64748b">Chọn nhanh khoảng ngày:</span>
            <?php foreach ($admPresetRanges as $_pLbl => $_pDates):
                $_isCurPreset = ($fromDate === $_pDates[0] && $toDate === $_pDates[1]);
                $_pHref = BASE_URL . 'admin/khach-san/bao-cao.php?' . http_build_query([
                    'scope'      => $dataScope,
                    'hotel_id'   => $rawHotelId,
                    'from_date'  => $_pDates[0],
                    'to_date'    => $_pDates[1],
                    'daily_mode' => $dailyMode,
                ]);
            ?>
            <a href="<?= e($_pHref) ?>" class="ha-btn ha-btn--sm <?= $_isCurPreset ? 'ha-btn--primary' : 'ha-btn--soft' ?>" style="padding:4px 10px;font-size:11.5px"><?= e($_pLbl) ?></a>
            <?php endforeach; ?>
        </div>
    </section>

    <?php
    $bcDefaultSheet = 'charts';
    if (isset($_GET['page']) && (int)$_GET['page'] > 1) {
        $bcDefaultSheet = 'hotels';
    } elseif (!empty($_GET['daily_mode'])) {
        $bcDefaultSheet = 'daily';
    }
    ?>
    <!-- ═══ THANH SHEET PHÂN KHU BÁO CÁO ĐỐI TÁC ═══ -->
    <div class="bo-adm-tabs" role="tablist" aria-label="Phân khu báo cáo đối tác" style="margin-bottom:0">
        <button type="button" class="bo-adm-tab-btn <?= $bcDefaultSheet === 'charts' ? 'is-active' : '' ?>" data-bc-sheet="charts" role="tab" aria-selected="<?= $bcDefaultSheet === 'charts' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-chart-column" style="color:#0284c7"></i>
            <span>Biểu đồ &amp; Cổng thanh toán</span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $bcDefaultSheet === 'hotels' ? 'is-active' : '' ?>" data-bc-sheet="hotels" role="tab" aria-selected="<?= $bcDefaultSheet === 'hotels' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-hotel" style="color:#059669"></i>
            <span>Doanh thu theo khách sạn</span>
            <span class="bo-adm-tab-cnt"><?= number_format($totalRows) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $bcDefaultSheet === 'daily' ? 'is-active' : '' ?>" data-bc-sheet="daily" role="tab" aria-selected="<?= $bcDefaultSheet === 'daily' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-calendar-day" style="color:#d97706"></i>
            <span>Chi tiết theo ngày</span>
            <span class="bo-adm-tab-cnt"><?= number_format(count($dailySeries)) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn <?= $bcDefaultSheet === 'audit' ? 'is-active' : '' ?>" data-bc-sheet="audit" role="tab" aria-selected="<?= $bcDefaultSheet === 'audit' ? 'true' : 'false' ?>">
            <i class="fa-solid fa-clock-rotate-left" style="color:#7c3aed"></i>
            <span>Lịch sử thao tác PMS</span>
            <span class="bo-adm-tab-cnt"><?= count($auditLogs) ?></span>
        </button>
    </div>

    <!-- ═══ SHEET 1: BIỂU ĐỒ & CỔNG THANH TOÁN ═══ -->
    <div class="bo-adm-tab-pane <?= $bcDefaultSheet === 'charts' ? 'is-active' : '' ?>" data-bc-pane="charts" style="display:<?= $bcDefaultSheet === 'charts' ? 'block' : 'none' ?>">
    <!-- Dual Charts Row: Monthly Combo Revenue + Payment Gateway Doughnut -->
    <div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:18px" class="ha-rev-charts-grid">
        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Biểu đồ giá trị đơn &amp; thực thu thuần theo tháng</h2>
                    <p class="ha-card-sub">So sánh tổng giá trị đơn hợp lệ (cột xanh) với thực thu đã trừ hoàn tiền xác nhận (đường xanh lá).</p>
                </div>
            </div>
            <?php if (empty($monthlySeries)): ?>
                <div class="ha-empty" style="padding:36px 12px">
                    <i class="fa-solid fa-chart-column"></i>
                    <div>Không có giao dịch phát sinh trong khoảng thời gian đã chọn.</div>
                </div>
            <?php else: ?>
                <div style="height:270px;position:relative">
                    <canvas id="partnerRevChart"></canvas>
                </div>
            <?php endif; ?>
        </section>

        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Phân loại theo cổng thanh toán</h2>
                    <p class="ha-card-sub">Tỷ trọng giao dịch thành công trong kỳ.</p>
                </div>
            </div>
            <?php if (empty($gatewayRows)): ?>
                <div class="ha-empty" style="padding:36px 12px">
                    <i class="fa-solid fa-chart-pie"></i>
                    <div>Chưa có giao dịch thanh toán thành công trong kỳ.</div>
                </div>
            <?php else: ?>
                <div style="height:210px;position:relative">
                    <canvas id="admGatewayPieChart"></canvas>
                </div>
                <div style="margin-top:10px;display:flex;flex-direction:column;gap:5px;font-size:12px">
                    <?php foreach ($gatewayRows as $gr): ?>
                    <div style="display:flex;justify-content:space-between;color:#334155">
                        <strong><?= e((string)$gr['gw_label']) ?> (<?= (int)$gr['cnt'] ?> GD)</strong>
                        <span style="color:#059669;font-weight:800"><?= formatPrice((float)$gr['total_amt']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
    </div><!-- /SHEET 1 -->

    <!-- ═══ SHEET 2: DOANH THU THEO KHÁCH SẠN ═══ -->
    <div class="bo-adm-tab-pane <?= $bcDefaultSheet === 'hotels' ? 'is-active' : '' ?>" data-bc-pane="hotels" style="display:<?= $bcDefaultSheet === 'hotels' ? 'block' : 'none' ?>">
    <!-- Detailed Hotel Revenue Breakdown Table -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-table-list" style="color:#2563eb;margin-right:6px"></i>Thống kê chi tiết theo từng khách sạn (<?= number_format($totalRows) ?>)</h2>
                <p class="ha-card-sub">Xếp theo thực thu cao nhất, phân trang <?= $perPage ?> khách sạn mỗi trang (xuất CSV bao gồm đầy đủ toàn bộ khách sạn trong phạm vi).</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table">
                <thead>
                    <tr>
                        <th style="min-width:255px">Khách sạn</th>
                        <th style="text-align:center;min-width:95px">Đơn hợp lệ</th>
                        <th style="text-align:right;min-width:145px">Phòng &amp; Dịch vụ</th>
                        <th style="text-align:right;min-width:130px">Giá trị đơn</th>
                        <th style="text-align:right;min-width:155px">Thực thu / Còn thu</th>
                        <th style="text-align:right;min-width:150px">Hoa hồng (DK / TN)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hotelBreakdown as $hb):
                        $hid  = (int)$hb['Ma_Khach_San'];
                        $netH = max(0.0, (float)$hb['da_thu'] - (float)$hb['da_hoan']);
                        $recH = (float)($hb['con_phai_thu'] ?? 0);
                        $hhDk = (float)($hb['hoa_hong'] ?? 0);
                        $hhTn = (float)($hb['hoa_hong_thuc_nhan'] ?? 0);
                        $rmValH  = (float)($hb['phong_gia_tri'] ?? $hb['tong_gia_tri']);
                        $svcValH = (float)($hb['dich_vu_gia_tri'] ?? 0);
                    ?>
                    <tr>
                        <td>
                            <div style="display:flex;align-items:center;gap:11px;min-width:235px">
                                <?= str_replace('loading="lazy"', 'loading="eager"', renderAdminHotelThumbHtml($coverMap[$hid] ?? null, (string)$hb['Ten_Khach_San'], 50, 36)) ?>
                                <div style="min-width:0;flex:1">
                                    <strong style="display:block;font-size:13.2px;color:#0f172a;line-height:1.35;word-break:normal">#<?= $hid ?> · <?= e((string)$hb['Ten_Khach_San']) ?></strong>
                                    <div style="display:flex;align-items:center;gap:8px;margin-top:4px;flex-wrap:wrap">
                                        <span style="font-size:11.5px;color:#d97706;font-weight:700"><?= (int)$hb['So_Sao'] ?> ★</span>
                                        <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel', (string)$hb['Trang_Thai']) : e((string)$hb['Trang_Thai']) ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td style="text-align:center;white-space:nowrap">
                            <strong style="font-size:13.5px;color:#0f172a"><?= (int)$hb['don_hop_le'] ?></strong>
                            <span style="color:#64748b">/ <?= (int)$hb['so_don'] ?></span>
                        </td>
                        <td style="text-align:right;white-space:nowrap">
                            <div style="font-weight:700;color:#0f172a;font-size:13px"><?= formatPrice($rmValH) ?></div>
                            <div style="font-size:11.5px;color:<?= $svcValH > 0 ? '#0284c7' : '#94a3b8' ?>;font-weight:600;margin-top:3px">DV: <?= formatPrice($svcValH) ?></div>
                        </td>
                        <td style="text-align:right;white-space:nowrap">
                            <strong style="font-size:13.5px;color:#0f172a"><?= formatPrice((float)$hb['tong_gia_tri']) ?></strong>
                        </td>
                        <td style="text-align:right;white-space:nowrap">
                            <div style="font-weight:800;color:#059669;font-size:13.5px"><?= formatPrice($netH) ?></div>
                            <?php if ($recH > 0): ?>
                            <div style="font-size:11.5px;color:#d97706;font-weight:700;margin-top:3px">Còn thu: <?= formatPrice($recH) ?></div>
                            <?php else: ?>
                            <div style="font-size:11.2px;color:#94a3b8;margin-top:3px">Đã thu đủ</div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right;white-space:nowrap">
                            <div style="font-size:12.4px;font-weight:700;color:#ea580c">DK: <?= formatPrice($hhDk) ?></div>
                            <div style="font-size:12.4px;font-weight:700;color:#059669;margin-top:3px">TN: <?= formatPrice($hhTn) ?></div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $pgFrom = $totalRows > 0 ? ($offset + 1) : 0;
        $pgTo   = min($totalRows, $offset + count($hotelBreakdown));
        $pgParams = array_filter([
            'scope'     => $dataScope,
            'hotel_id'  => $rawHotelId > 0 ? $rawHotelId : '',
            'from_date' => $fromDate,
            'to_date'   => $toDate,
        ], static fn($v) => $v !== '' && $v !== 0);
        $pgBuildUrl = static function (int $p) use ($pgParams): string {
            $q = $pgParams;
            $q['page'] = $p;
            return BASE_URL . 'admin/khach-san/bao-cao.php?' . http_build_query($q);
        };
        ?>
        <div class="ha-pagination">
            <div>Hiển thị <strong><?= number_format($pgFrom) ?>–<?= number_format($pgTo) ?></strong> / <strong><?= number_format($totalRows) ?></strong> bản ghi &bull; Trang <strong><?= $page ?></strong> / <strong><?= $totalPages ?></strong></div>
            <?php if ($totalPages > 1): ?>
            <div class="ha-page-links">
                <?php if ($page > 1): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($page - 1)) ?>" aria-label="Trang trước"><i class="fa-solid fa-chevron-left"></i></a>
                <?php endif; ?>
                <?php
                $pgStart = max(1, $page - 2);
                $pgEnd   = min($totalPages, $page + 2);
                if ($pgStart > 1): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl(1)) ?>">1</a>
                <?php if ($pgStart > 2): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <?php endif;
                for ($i = $pgStart; $i <= $pgEnd; $i++): ?>
                <a class="ha-page-link<?= $i === $page ? ' is-active' : '' ?>" href="<?= e($pgBuildUrl($i)) ?>"><?= $i ?></a>
                <?php endfor;
                if ($pgEnd < $totalPages): ?>
                <?php if ($pgEnd < $totalPages - 1): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($totalPages)) ?>"><?= $totalPages ?></a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($page + 1)) ?>" aria-label="Trang sau"><i class="fa-solid fa-chevron-right"></i></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    </div><!-- /SHEET 2 -->

    <!-- ═══ SHEET 3: CHI TIẾT DOANH THU THEO NGÀY ═══ -->
    <div class="bo-adm-tab-pane <?= $bcDefaultSheet === 'daily' ? 'is-active' : '' ?>" data-bc-pane="daily" style="display:<?= $bcDefaultSheet === 'daily' ? 'block' : 'none' ?>">
    <!-- [BC173 / WR-HA-022] Bảng chi tiết doanh thu & công suất theo từng ngày -->
    <section class="ha-card" id="admDailyBreakdownCard">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-calendar-day" style="color:#0284c7;margin-right:6px"></i>Bảng chi tiết doanh thu &amp; công suất theo từng ngày (<?= number_format(count($dailySeries)) ?> ngày)</h2>
                <p class="ha-card-sub">Phân tách theo từng ngày trong khoảng lọc: số booking, tỷ lệ lấp đầy tồn phòng, doanh thu phòng, dịch vụ, phụ thu phát sinh tại quầy, thực thu thuần và hoa hồng.</p>
            </div>
            <?php if (!empty($dailySeries)): ?>
            <a href="?scope=<?= urlencode($dataScope) ?>&amp;hotel_id=<?= (int)$rawHotelId ?>&amp;from_date=<?= urlencode($fromDate) ?>&amp;to_date=<?= urlencode($toDate) ?>&amp;daily_mode=<?= urlencode($dailyMode) ?>&amp;export=csv_daily" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                <i class="fa-solid fa-file-csv"></i> Xuất CSV theo ngày
            </a>
            <?php endif; ?>
        </div>
        <?php if (empty($dailySeries)): ?>
            <div class="ha-empty" style="padding:24px 12px">
                <i class="fa-regular fa-calendar-xmark"></i>
                <div>Không phát sinh dữ liệu đặt phòng / thanh toán từng ngày trong khoảng lọc đã chọn.</div>
            </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Ngày</th>
                        <th style="text-align:center">Booking (HL/Tổng/Hủy)</th>
                        <th style="text-align:center">Công suất phòng</th>
                        <th style="text-align:right">Doanh thu phòng</th>
                        <th style="text-align:right">Dịch vụ đi kèm</th>
                        <th style="text-align:right">Phụ thu tại quầy</th>
                        <th style="text-align:right">Thực thu thuần</th>
                        <th style="text-align:right">Hoa hồng (DK/TN)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($dailySeries, 0, 60) as $dr):
                        $dayLabel = function_exists('admFormatDate') ? admFormatDate((string)$dr['ngay']) : date('d/m/Y', strtotime((string)$dr['ngay']));
                    ?>
                    <tr>
                        <td class="adm-nowrap"><strong><?= e($dayLabel) ?></strong></td>
                        <td style="text-align:center;white-space:nowrap">
                            <strong><?= (int)$dr['don_hop_le'] ?></strong> / <?= (int)$dr['so_don'] ?>
                            <?php if ((int)$dr['don_huy'] > 0): ?>
                                <span style="color:#dc2626;font-size:11px">(<?= (int)$dr['don_huy'] ?> hủy)</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;white-space:nowrap">
                            <?php if ($dr['ty_le_lap_day'] !== null): ?>
                                <span class="ha-badge <?= $dr['ty_le_lap_day'] >= 70 ? 'ha-badge--green' : ($dr['ty_le_lap_day'] > 0 ? 'ha-badge--blue' : 'ha-badge--slate') ?>" title="<?= (int)$dr['phong_da_dat'] ?> / <?= (int)$dr['tong_phong_mo'] ?> phòng">
                                    <?= number_format((float)$dr['ty_le_lap_day'], 1) ?>%
                                </span>
                            <?php else: ?>
                                <span style="color:#94a3b8">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right;white-space:nowrap"><?= formatPrice((float)$dr['phong_gia_tri']) ?></td>
                        <td style="text-align:right;white-space:nowrap;color:#0284c7;font-weight:700"><?= formatPrice((float)$dr['dich_vu_gia_tri']) ?></td>
                        <td style="text-align:right;white-space:nowrap;color:#b45309"><?= formatPrice((float)$dr['phu_thu_phat_sinh']) ?></td>
                        <td style="text-align:right;white-space:nowrap;font-weight:800;color:#059669"><?= formatPrice((float)$dr['thuc_thu']) ?></td>
                        <td style="text-align:right;white-space:nowrap;font-size:11.8px;color:#ea580c"><?= formatPrice((float)$dr['hoa_hong_dk']) ?> / <span style="color:#059669"><?= formatPrice((float)$dr['hoa_hong_tn']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($dailySeries) > 60): ?>
        <div style="font-size:11.8px;color:#64748b;margin-top:8px">Hiển thị 60 ngày gần nhất trong giao diện. Nhấn <strong>Xuất CSV theo ngày</strong> để tải đầy đủ <?= number_format(count($dailySeries)) ?> ngày.</div>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    </div><!-- /SHEET 3 -->

    <!-- ═══ SHEET 4: LỊCH SỬ THAO TÁC PMS ═══ -->
    <div class="bo-adm-tab-pane <?= $bcDefaultSheet === 'audit' ? 'is-active' : '' ?>" data-bc-pane="audit" style="display:<?= $bcDefaultSheet === 'audit' ? 'block' : 'none' ?>">
    <!-- Audit Logs Table -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i>Lịch sử thao tác giá, tồn phòng, chính sách &amp; lưu trú PMS (<?= count($auditLogs) ?> bản ghi gần nhất)</h2>
                <p class="ha-card-sub">Ghi nhận tự động các thao tác điều chỉnh giá phòng, lịch tồn kho, chính sách đặt cọc và vận hành lưu trú (check-in/chuyển phòng/check-out/phí phát sinh từ <code>LICHSU_LUUTRU</code>).</p>
            </div>
        </div>
        <?php if (empty($auditLogs)): ?>
            <div class="ha-empty" style="padding:24px 12px">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <div>Chưa có lịch sử thao tác giá, tồn phòng hoặc chính sách thanh toán trong phạm vi đang chọn.</div>
            </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Loại thao tác</th>
                        <th>Khách sạn</th>
                        <th>Nội dung thay đổi</th>
                        <th>Người thực hiện</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditLogs as $lg):
                        $logTime = function_exists('admFormatDateTime') ? admFormatDateTime((string)$lg['Thoi_Gian']) : (string)$lg['Thoi_Gian'];
                        $lgRole  = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)$lg['Vai_Tro']) : (string)$lg['Vai_Tro'];
                    ?>
                    <tr>
                        <td style="white-space:nowrap;font-size:12px"><?= e($logTime) ?></td>
                        <td><span class="ha-badge <?= (string)$lg['Loai'] === 'Vận hành lưu trú (PMS)' ? 'ha-badge--purple' : 'ha-badge--blue' ?>"><?= e((string)$lg['Loai']) ?></span></td>
                        <td style="font-weight:600">#<?= (int)$lg['Ma_Khach_San'] ?> · <?= e((string)$lg['Ten_Khach_San']) ?></td>
                        <td style="font-size:12.2px;word-break:break-word"><?= e((string)$lg['Chi_Tiet']) ?></td>
                        <td style="font-size:12px">
                            <strong><?= e((string)$lg['Nguoi_Thuc_Hien']) ?></strong>
                            <div style="font-size:11px;color:#64748b"><?= e($lgRole) ?></div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    </div><!-- /SHEET 4 -->

    <?php endif; ?>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var btns = document.querySelectorAll('[data-bc-sheet]');
    var panes = document.querySelectorAll('[data-bc-pane]');
    if (!btns.length || !panes.length) return;
    btns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = btn.getAttribute('data-bc-sheet');
            btns.forEach(function (b) {
                var act = (b === btn);
                b.classList.toggle('is-active', act);
                b.setAttribute('aria-selected', act ? 'true' : 'false');
            });
            panes.forEach(function (p) {
                var act = (p.getAttribute('data-bc-pane') === target);
                p.classList.toggle('is-active', act);
                p.style.display = act ? 'block' : 'none';
            });
            window.dispatchEvent(new Event('resize'));
        });
    });
})();
</script>

<style>
@media (max-width: 1024px) {
    .ha-rev-charts-grid { grid-template-columns: 1fr !important; }
}
</style>

<?php if (!empty($monthlySeries) || !empty($gatewayRows)): ?>
<script src="<?= BASE_URL ?>assets/js/vendor/chart.umd.min.js"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function() {
    if (typeof Chart === 'undefined') return;
    var rows = <?= json_encode($monthlySeries, JSON_UNESCAPED_UNICODE) ?>;
    var charts = [];
    var ctx = document.getElementById('partnerRevChart');
    if (ctx && rows.length) {
        var netVals = rows.map(function(r){ return Number(r.thuc_thu || 0); });
        var gmvVals = rows.map(function(r){ return Number(r.gia_tri_don || 0); });
        var maxVal  = Math.max.apply(null, netVals.concat(gmvVals, [0]));
        charts.push(new Chart(ctx, {
            type: 'bar',
            data: {
                labels: rows.map(function(r){
                    var p = String(r.thang || '').split('-');
                    return p.length === 2 ? (p[1] + '/' + p[0]) : r.thang;
                }),
                datasets: [
                    {
                        type: 'bar',
                        label: 'Tổng giá trị đơn hợp lệ (₫)',
                        data: gmvVals,
                        backgroundColor: 'rgba(0, 100, 210, 0.82)',
                        borderColor: '#0064D2',
                        borderWidth: 1,
                        borderRadius: 6,
                        maxBarThickness: 38
                    },
                    {
                        type: 'line',
                        label: 'Thực thu thuần (₫)',
                        data: netVals,
                        borderColor: '#0D9488',
                        backgroundColor: 'rgba(13, 148, 136, 0.10)',
                        fill: true,
                        tension: 0.25,
                        borderWidth: 2.5,
                        pointRadius: 3.5,
                        pointBackgroundColor: '#0D9488'
                    }
                ]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'bottom', labels: { usePointStyle: true, color: '#475569', font: { size: 12, weight: '600' } } },
                    tooltip: {
                        callbacks: {
                            label: function(c) {
                                return ' ' + c.dataset.label + ': ' + Math.round(Number(c.raw || 0)).toLocaleString('vi-VN') + ' ₫';
                            }
                        }
                    }
                },
                scales: {
                    x: { type: 'category', ticks: { color: '#475569' }, grid: { display: false } },
                    y: {
                        beginAtZero: true,
                        suggestedMax: maxVal > 0 ? undefined : 1000000,
                        ticks: {
                            precision: 0,
                            color: '#64748B',
                            callback: function(v) {
                                var n = Math.round(Number(v || 0));
                                if (n >= 1000000) return (n / 1000000).toLocaleString('vi-VN', { maximumFractionDigits: 1 }) + ' tr';
                                return n.toLocaleString('vi-VN') + ' ₫';
                            }
                        },
                        grid: { color: '#F1F5F9' }
                    }
                }
            }
        }));
    }

    var gw = <?= json_encode($gatewayRows, JSON_UNESCAPED_UNICODE) ?>;
    var c2 = document.getElementById('admGatewayPieChart');
    if (c2 && gw.length) {
        charts.push(new Chart(c2, {
            type: 'doughnut',
            data: {
                labels: gw.map(function(g){ return String(g.gw_label || g.Cong_Thanh_Toan || ''); }),
                datasets: [{
                    data: gw.map(function(g){ return Number(g.total_amt || 0); }),
                    backgroundColor: ['#0064D2', '#0D9488', '#64748B', '#D97706'],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, color: '#475569', font: { size: 12 } } } }
            }
        }));
    }
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () {
            charts.forEach(function (ch) { ch.resize(); });
        });
    }
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
