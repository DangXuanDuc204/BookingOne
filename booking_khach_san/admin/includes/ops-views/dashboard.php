<?php
/**
 * [BC159] Operator Operations Center Dashboard View
 * Loaded strictly when isOperator() is active in admin/index.php.
 * Strictly Operator-permitted queues & read-only SQL counters (ZERO Hotel Admin price/inventory or Admin-only leakage).
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
if (is_file(__DIR__ . '/../../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../../includes/admin-v2-helpers.php';
}
if (is_file(__DIR__ . '/../../../includes/booking-management-functions.php')) {
    require_once __DIR__ . '/../../../includes/booking-management-functions.php';
}
if (is_file(__DIR__ . '/../../../includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/../../../includes/booking-ops-functions.php';
}
if (is_file(__DIR__ . '/../../../includes/hotel-moderation-functions.php')) {
    require_once __DIR__ . '/../../../includes/hotel-moderation-functions.php';
}
if (is_file(__DIR__ . '/../../../includes/admin-alerts-functions.php')) {
    require_once __DIR__ . '/../../../includes/admin-alerts-functions.php';
}

$opsPeriod = isset($opsPeriod) ? (string)$opsPeriod : trim((string)($_GET['period'] ?? 'month'));
if (!in_array($opsPeriod, ['day', 'week', 'month', 'all'], true)) {
    $opsPeriod = 'month';
}

$periodLabels = [
    'day'   => 'Hôm nay',
    'week'  => '7 ngày qua',
    'month' => '30 ngày qua',
    'all'   => 'Toàn thời gian',
];
$periodSqlFrom = match ($opsPeriod) {
    'day'   => date('Y-m-d 00:00:00'),
    'week'  => date('Y-m-d 00:00:00', strtotime('-6 days')),
    'month' => date('Y-m-d 00:00:00', strtotime('-29 days')),
    default => null,
};

// Live SQL Operational Counters (strictly Operator-permitted queues)
$opsStats = [
    'requests_open'         => (int)($kpi['requests_open'] ?? 0),
    'hotels_pending'        => (int)($kpi['hotels_pending'] ?? 0),
    'partners_pending'      => (int)($kpi['partners_pending'] ?? 0),
    'refunds_open'          => (int)($kpi['refunds_open'] ?? 0),
    'support_logs_total'    => (int)($kpi['support_logs_total'] ?? 0),
    'contracts_pending'     => (int)($kpi['contracts_pending'] ?? 0),
    'date_changes_pending'  => 0,
    'extensions_pending'    => 0,
    'messages_unread'       => 0,
    'tickets_open'          => 0,
    'late_payment_count'    => 0,
    'overdue_public_count'  => 0,
    'overdue_demo_count'    => 0,
    'overdue_total'         => 0,
    'reviews_total'         => 0,
    'guides_published'      => 0,
    'partners_active'       => 0,
    'period_requests'       => 0,
    'period_support_logs'   => 0,
    'period_mod_logs'       => 0,
    'period_cancellations'  => 0,
    'qc_rooms_need_verify'    => 0,
    'qc_rooms_missing_beds'   => 0,
    'qc_hotels_public_total'  => 0,
    'qc_hotels_with_rooms'    => 0,
    'qc_hotels_missing_rooms' => 0,
    'qc_rooms_bookable'       => 0,
    'qc_rooms_total'          => 0,
    'qc_bed_rows_total'       => 0,
    'qc_exact_coords'         => 0,
    'qc_estimated_coords'     => 0,
    'qc_tracked_images'       => 0,
];

$opsOverduePublic   = [];
$opsPendingHotels   = [];
$opsFilteredLogs    = [];
$opsOpenRequests    = is_array($opsQueueRequests ?? null) ? $opsQueueRequests : [];

try {
    $opsStats['requests_open']    = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')")->fetchColumn();
    $opsStats['hotels_pending']   = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'pending'")->fetchColumn();
    $opsStats['partners_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_HOP_TAC WHERE Trang_Thai IN ('moi_tiep_nhan','dang_xac_minh','can_bo_sung')")->fetchColumn();
    $opsStats['refunds_open']     = (int)$db->query("SELECT COUNT(*) FROM HOANTIEN WHERE Trang_Thai IN ('cho_xu_ly','da_chap_thuan','cho_doi_soat_vnpay')")->fetchColumn();
    $opsStats['support_logs_total'] = (int)$db->query("SELECT COUNT(*) FROM LICH_SU_HO_TRO_DON")->fetchColumn();
    $opsStats['contracts_pending']  = (int)$db->query("SELECT COUNT(*) FROM HOP_DONG_DOI_TAC WHERE Trang_Thai_Hop_Dong IN ('ban_thao','cho_doi_tac_ky','doi_tac_da_chap_thuan')")->fetchColumn();
    $opsStats['reviews_total']      = (int)$db->query("
        SELECT COUNT(*) FROM DANHGIA dg
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE dg.Trang_Thai = 'active'
          AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
    ")->fetchColumn();
    $opsStats['guides_published']   = (int)$db->query("SELECT COUNT(*) FROM CAM_NANG_DU_LICH WHERE Trang_Thai = 'xuat_ban'")->fetchColumn();
    $opsStats['partners_active']    = (int)$db->query("SELECT COUNT(*) FROM DOITAC WHERE Trang_Thai = 'active'")->fetchColumn();

    try {
        $opsStats['date_changes_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DOI_NGAY WHERE Trang_Thai = 'cho_duyet'")->fetchColumn();
    } catch (Throwable $e) {
        $opsStats['date_changes_pending'] = 0;
    }
    try {
        $opsStats['extensions_pending'] = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_GIA_HAN WHERE Trang_Thai IN ('cho_duyet', 'da_duyet')")->fetchColumn();
    } catch (Throwable $e) {
        $opsStats['extensions_pending'] = 0;
    }
    try {
        $opsStats['messages_unread'] = (int)$db->query("SELECT COUNT(*) FROM TINNHAN_KHACHSAN WHERE Vai_Tro_Gui = 'customer' AND Da_Doc = 0")->fetchColumn();
    } catch (Throwable $e) {
        $opsStats['messages_unread'] = 0;
    }
    try {
        $opsStats['tickets_open'] = (int)$db->query("SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Trang_Thai IN ('moi', 'dang_xu_ly')")->fetchColumn();
    } catch (Throwable $e) {
        $opsStats['tickets_open'] = 0;
    }

    if (function_exists('getLatePaymentExceptions')) {
        $opsStats['late_payment_count'] = count(getLatePaymentExceptions($db, 50));
    }

    // [BC176 Section XXII] Read-only Room/Bed Completeness QC counts on public catalog (excludes 46 hidden demos)
    try {
        $opsStats['qc_rooms_need_verify'] = (int)$db->query("
            SELECT COUNT(*)
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND lp.Trang_Thai_Mo_Ban = 'cho_xac_minh'
        ")->fetchColumn();
        $opsStats['qc_rooms_bookable'] = (int)$db->query("
            SELECT COUNT(*)
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND lp.Trang_Thai = 'active'
              AND lp.Trang_Thai_Mo_Ban = 'mo_ban'
        ")->fetchColumn();
        $opsStats['qc_rooms_missing_beds'] = (int)$db->query("
            SELECT COUNT(*)
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND lp.Trang_Thai = 'active'
              AND NOT EXISTS (SELECT 1 FROM loai_phong_giuong lpg WHERE lpg.Ma_Loai_Phong = lp.Ma_Loai_Phong)
        ")->fetchColumn();
        $opsStats['qc_hotels_missing_rooms'] = (int)$db->query("
            SELECT COUNT(*)
            FROM KHACHSAN k
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND NOT EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)
        ")->fetchColumn();
        $opsStats['qc_hotels_with_rooms'] = (int)$db->query("
            SELECT COUNT(*)
            FROM KHACHSAN k
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)
        ")->fetchColumn();
        $opsStats['qc_hotels_public_total'] = $opsStats['qc_hotels_with_rooms'] + $opsStats['qc_hotels_missing_rooms'];
        $opsStats['qc_rooms_total']         = (int)$db->query("SELECT COUNT(*) FROM LOAI_PHONG")->fetchColumn();
        $opsStats['qc_bed_rows_total']      = (int)$db->query("SELECT COUNT(*) FROM loai_phong_giuong")->fetchColumn();
        $opsStats['qc_estimated_coords']    = (int)$db->query("
            SELECT COUNT(*) FROM KHACHSAN k
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1
        ")->fetchColumn();
        $opsStats['qc_exact_coords']        = (int)$db->query("
            SELECT COUNT(*) FROM KHACHSAN k
            WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND k.Trang_Thai IN ('active', 'reference')
              AND COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0
              AND k.Vi_Do IS NOT NULL AND k.Kinh_Do IS NOT NULL
        ")->fetchColumn();
        $opsStats['qc_tracked_images']      = (int)$db->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchColumn();
    } catch (Throwable $e) {
    }

    // Period-scoped activity pulse metrics
    if ($periodSqlFrom !== null) {
        $stP1 = $db->prepare("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ngay_Tao >= :dt");
        $stP1->execute([':dt' => $periodSqlFrom]);
        $opsStats['period_requests'] = (int)$stP1->fetchColumn();

        $stP2 = $db->prepare("SELECT COUNT(*) FROM LICH_SU_HO_TRO_DON WHERE Ngay_Thuc_Hien >= :dt");
        $stP2->execute([':dt' => $periodSqlFrom]);
        $opsStats['period_support_logs'] = (int)$stP2->fetchColumn();

        $stP3 = $db->prepare("SELECT COUNT(*) FROM LICH_SU_KIEM_DUYET_KHACHSAN WHERE Ngay_Xu_Ly >= :dt");
        $stP3->execute([':dt' => $periodSqlFrom]);
        $opsStats['period_mod_logs'] = (int)$stP3->fetchColumn();

        $stP4 = $db->prepare("SELECT COUNT(*) FROM HUY_DATPHONG WHERE Ngay_Huy >= :dt");
        $stP4->execute([':dt' => $periodSqlFrom]);
        $opsStats['period_cancellations'] = (int)$stP4->fetchColumn();
    } else {
        $opsStats['period_requests']      = (int)$db->query("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG")->fetchColumn();
        $opsStats['period_support_logs']  = $opsStats['support_logs_total'];
        $opsStats['period_mod_logs']      = (int)$db->query("SELECT COUNT(*) FROM LICH_SU_KIEM_DUYET_KHACHSAN")->fetchColumn();
        $opsStats['period_cancellations'] = (int)$db->query("SELECT COUNT(*) FROM HUY_DATPHONG")->fetchColumn();
    }

    // Re-evaluate open bookings via BC158 evaluateBookingLifecycleState() (distinguishing public vs hidden demo)
    $stOpenBk = $db->query("
        SELECT dp.*, k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               cs.Gio_Nhan_Phong, cs.Gio_Tra_Phong
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong')
        ORDER BY COALESCE(k.An_Danh_Muc_Chinh, 0) ASC, dp.Ma_Dat_Phong DESC
    ");
    $policyCache = [];
    foreach ($stOpenBk->fetchAll(PDO::FETCH_ASSOC) as $dpRow) {
        $bid = (int)$dpRow['Ma_Dat_Phong'];
        $hid = (int)$dpRow['Ma_Khach_San'];
        if (!array_key_exists($hid, $policyCache)) {
            $policyCache[$hid] = function_exists('getHotelDepositPolicy') ? getHotelDepositPolicy($db, $hid) : null;
        }
        $paid = function_exists('getConfirmedPaidAmount') ? getConfirmedPaidAmount($db, $bid) : 0.0;
        $refSum = function_exists('getRefundObligationSummary') ? getRefundObligationSummary($db, $bid) : ['total_refunded' => 0.0, 'giam_nghia_vu' => 0.0];
        $payInfo = function_exists('calculateBookingPaymentBreakdown')
            ? calculateBookingPaymentBreakdown($dpRow, null, $paid, (float)($refSum['total_refunded'] ?? 0.0), $refSum)
            : ['da_thanh_toan_gop' => $paid, 'da_thanh_toan' => $paid, 'con_lai' => max(0.0, (float)$dpRow['Tong_Tien'] - $paid)];
        $lc = function_exists('evaluateBookingLifecycleState')
            ? evaluateBookingLifecycleState($db, $dpRow, $payInfo, $policyCache[$hid])
            : ['is_overdue' => false, 'schedule_badge_label' => 'Đang mở', 'schedule_badge_class' => 'ha-badge--slate'];

        if (!empty($lc['is_overdue'])) {
            $opsStats['overdue_total']++;
            if ((int)$dpRow['An_Danh_Muc_Chinh'] === 0) {
                $opsStats['overdue_public_count']++;
                $dpRow['_lifecycle'] = $lc;
                $dpRow['_paid']      = $paid;
                $opsOverduePublic[]  = $dpRow;
            } else {
                $opsStats['overdue_demo_count']++;
            }
        }
    }

    // Open consultation requests queue (always refreshed cleanly with Ma_Tra_Cuu)
    $opsOpenRequests = $db->query("
        SELECT yc.Ma_Yeu_Cau, yc.Ma_Tra_Cuu, yc.Ho_Ten_Lien_He, yc.SDT_Lien_He,
               yc.Ngay_Nhan, yc.Ngay_Tra, yc.Trang_Thai, yc.Ngay_Tao,
               ks.Ma_Khach_San, ks.Ten_Khach_San
        FROM YEU_CAU_DAT_PHONG yc
        LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = yc.Ma_Khach_San
        WHERE yc.Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')
        ORDER BY FIELD(yc.Trang_Thai,'cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan'), yc.Ma_Yeu_Cau DESC
        LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Pending hotels moderation preview
    $opsPendingHotels = $db->query("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.Vi_Do, k.Kinh_Do, k.Ma_Doi_Tac, k.Trang_Thai,
               tt.Ten_Tinh_Thanh,
               d.Ma_Nguoi_Dung AS Partner_User_Id
        FROM KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE k.Trang_Thai = 'pending'
        ORDER BY k.Ma_Khach_San DESC
        LIMIT 6
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Period-filtered recent operations log (localized, zero raw enum strings)
    $dtCond1 = $periodSqlFrom !== null ? "WHERE l1.Ngay_Tao >= " . $db->quote($periodSqlFrom) : "";
    $dtCond2 = $periodSqlFrom !== null ? "WHERE l2.Ngay_Thuc_Hien >= " . $db->quote($periodSqlFrom) : "";
    $dtCond3 = $periodSqlFrom !== null ? "WHERE l3.Ngay_Xu_Ly >= " . $db->quote($periodSqlFrom) : "";
    $dtCond4 = $periodSqlFrom !== null ? "WHERE l4.Thoi_Gian >= " . $db->quote($periodSqlFrom) : "";

    $opsFilteredLogs = $db->query("
        (SELECT l1.Ngay_Tao AS Thoi_Gian, 'Yêu cầu đặt phòng' AS Phan_He, 'request' AS Domain,
                l1.Trang_Thai_Moi AS Target_Status,
                CONCAT('Yêu cầu #', l1.Ma_Yeu_Cau, IF(COALESCE(l1.Ghi_Chu,'')<>'', CONCAT(' · ', l1.Ghi_Chu), '')) AS Chi_Tiet,
                COALESCE(u1.Ho_Ten, '') AS Nguoi_Thuc_Hien, l1.Vai_Tro_Thuc_Hien AS Vai_Tro
         FROM LICH_SU_YEU_CAU_DAT_PHONG l1
         LEFT JOIN NGUOIDUNG u1 ON u1.Ma_Nguoi_Dung = l1.Nguoi_Thuc_Hien
         {$dtCond1}
         ORDER BY l1.Ngay_Tao DESC LIMIT 5)
        UNION ALL
        (SELECT l2.Ngay_Thuc_Hien AS Thoi_Gian, 'Hỗ trợ đơn' AS Phan_He, 'support_op' AS Domain,
                l2.Thao_Tac AS Target_Status,
                CONCAT('Đơn #', l2.Ma_Dat_Phong, ' · ', COALESCE(l2.Ly_Do,'')) AS Chi_Tiet,
                COALESCE(u2.Ho_Ten, '') AS Nguoi_Thuc_Hien, l2.Vai_Tro_Thuc_Hien AS Vai_Tro
         FROM LICH_SU_HO_TRO_DON l2
         LEFT JOIN NGUOIDUNG u2 ON u2.Ma_Nguoi_Dung = l2.Ma_Nguoi_Thuc_Hien
         {$dtCond2}
         ORDER BY l2.Ngay_Thuc_Hien DESC LIMIT 5)
        UNION ALL
        (SELECT l3.Ngay_Xu_Ly AS Thoi_Gian, 'Kiểm duyệt KS' AS Phan_He, 'hotel' AS Domain,
                l3.Trang_Thai_Sau AS Target_Status,
                CONCAT('KS #', l3.Ma_Khach_San, ' (', COALESCE(ks3.Ten_Khach_San,''), ')', IF(COALESCE(l3.Ly_Do,'')<>'', CONCAT(' · ', l3.Ly_Do), '')) AS Chi_Tiet,
                COALESCE(u3.Ho_Ten, '') AS Nguoi_Thuc_Hien, COALESCE(u3.Vai_Tro, 'operator') AS Vai_Tro
         FROM LICH_SU_KIEM_DUYET_KHACHSAN l3
         LEFT JOIN KHACHSAN ks3 ON ks3.Ma_Khach_San = l3.Ma_Khach_San
         LEFT JOIN NGUOIDUNG u3 ON u3.Ma_Nguoi_Dung = l3.Ma_Nguoi_Duyet
         {$dtCond3}
         ORDER BY l3.Ngay_Xu_Ly DESC LIMIT 6)
        UNION ALL
        (SELECT l4.Thoi_Gian AS Thoi_Gian, 'Hồ sơ hợp tác' AS Phan_He, 'partner_app' AS Domain,
                l4.Trang_Thai_Sau AS Target_Status,
                COALESCE(l4.Noi_Dung, CONCAT('Hồ sơ #', l4.Ma_Yeu_Cau)) AS Chi_Tiet,
                COALESCE(u4.Ho_Ten, '') AS Nguoi_Thuc_Hien, l4.Vai_Tro_Thuc_Hien AS Vai_Tro
         FROM LICH_SU_YEU_CAU_HOP_TAC l4
         LEFT JOIN NGUOIDUNG u4 ON u4.Ma_Nguoi_Dung = l4.Nguoi_Thuc_Hien
         {$dtCond4}
         ORDER BY l4.Thoi_Gian DESC LIMIT 4)
        ORDER BY Thoi_Gian DESC LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Giữ số liệu an toàn nếu bảng phụ tạm thời không truy vấn được
}

// Operator-only 4-tier alerts from @catalog-alerts-lead
if (!isset($opsAlerts) || !is_array($opsAlerts)) {
    $opsAlerts = function_exists('getOperatorOperationalAlerts') ? getOperatorOperationalAlerts($db) : [];
}
$sanitizeOpsAlertText = static function (string $txt): string {
    $map = [
        'thuộc nhóm R73-DEMO ẩn danh mục' => 'thuộc đợt dữ liệu kiểm thử nội bộ ẩn danh mục',
        '(nhóm R73-DEMO ẩn danh mục)'      => '(đợt dữ liệu kiểm thử nội bộ ẩn danh mục)',
        '(R73-DEMO / KS ẩn)'               => '(Đợt dữ liệu kiểm thử nội bộ / KS ẩn)',
        '(KS #5..#50 / R73-DEMO)'          => '(KS ẩn danh mục / Đợt dữ liệu kiểm thử nội bộ)',
        'đơn R73-DEMO đang lưu trú'        => 'đơn thuộc đợt dữ liệu kiểm thử nội bộ đang lưu trú',
    ];
    $out = str_replace(array_keys($map), array_values($map), $txt);
    return str_ireplace('R73-DEMO', 'Đợt dữ liệu kiểm thử nội bộ', $out);
};
foreach ($opsAlerts as &$_oaItem) {
    if (!is_array($_oaItem)) {
        continue;
    }
    foreach (['title', 'cause', 'action_label', 'category_label'] as $_oaKey) {
        if (isset($_oaItem[$_oaKey]) && is_string($_oaItem[$_oaKey])) {
            $_oaItem[$_oaKey] = $sanitizeOpsAlertText($_oaItem[$_oaKey]);
        }
    }
}
unset($_oaItem);

$totalActionableQueue = $opsStats['requests_open']
    + $opsStats['overdue_public_count']
    + $opsStats['date_changes_pending']
    + $opsStats['extensions_pending']
    + $opsStats['messages_unread']
    + $opsStats['tickets_open']
    + $opsStats['hotels_pending']
    + $opsStats['partners_pending']
    + $opsStats['refunds_open']
    + $opsStats['contracts_pending']
    + $opsStats['late_payment_count'];
$opsChangesExtTotal = $opsStats['date_changes_pending'] + $opsStats['extensions_pending'];
$opsInboxOpenTotal  = $opsStats['messages_unread'] + $opsStats['tickets_open'];
$opsModOpenTotal    = $opsStats['hotels_pending'] + $opsStats['partners_pending'];
$opsFinOpenTotal    = $opsStats['refunds_open'] + $opsStats['contracts_pending'];
$opsUrgentSupportTotal = $opsStats['overdue_public_count'] + $opsChangesExtTotal + $opsStats['late_payment_count'];
$opsModAndRefundTotal  = $opsModOpenTotal + $opsStats['refunds_open'];
$opsAlertsSlim = array_values(array_filter($opsAlerts, static function ($al) {
    $sc = strtolower((string)($al['scope'] ?? $al['alert_scope'] ?? 'operational'));
    return $sc === 'operational';
}));
?>
<style>
.ops-hero-pro {
    background: linear-gradient(135deg, #0f766e 0%, #0284c7 62%, #0ea5e9 100%);
    border-radius: 16px;
    padding: 20px 24px;
    color: #fff;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    box-shadow: 0 10px 28px -10px rgba(2, 132, 199, 0.4);
    margin-bottom: 18px;
}
.ops-hero-left { display: flex; align-items: center; gap: 15px; min-width: 0; }
.ops-hero-ico {
    width: 58px; height: 58px; border-radius: 14px;
    background: rgba(255,255,255,0.18); border: 1.5px solid rgba(255,255,255,0.35);
    display: flex; align-items: center; justify-content: center; font-size: 24px; color: #fff; flex-shrink: 0;
}
.ops-hero-pro h1 { margin: 2px 0 4px; font-size: 20px; font-weight: 800; color: #fff; line-height: 1.25; }
.ops-hero-sub { font-size: 12.8px; color: rgba(255,255,255,0.92); display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.ops-hero-pill {
    display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px;
    border-radius: 999px; font-size: 11.5px; font-weight: 700; background: rgba(255,255,255,0.2); color: #fff;
}
.ops-hero-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.ops-btn-white {
    display: inline-flex; align-items: center; gap: 7px; padding: 9px 15px; border-radius: 10px;
    background: #fff; color: #0f766e; font-weight: 700; font-size: 13px; text-decoration: none;
    border: none; cursor: pointer; box-shadow: 0 4px 12px rgba(0,0,0,0.12); transition: transform .15s;
}
.ops-btn-white:hover { transform: translateY(-1px); color: #115e59; }
.ops-btn-glass {
    display: inline-flex; align-items: center; gap: 7px; padding: 9px 14px; border-radius: 10px;
    background: rgba(255,255,255,0.16); color: #fff; font-weight: 600; font-size: 13px; text-decoration: none;
    border: 1px solid rgba(255,255,255,0.32); cursor: pointer; transition: background .15s;
}
.ops-btn-glass:hover { background: rgba(255,255,255,0.26); color: #fff; }

.ops-kpi-grid {
    display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px;
}
@media (max-width: 1024px) { .ops-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px) { .ops-kpi-grid { grid-template-columns: 1fr; } }
.ops-kpi-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 16px 18px;
    text-decoration: none; color: inherit; display: flex; align-items: flex-start; justify-content: space-between; gap: 12px;
    transition: transform .15s, box-shadow .15s, border-color .15s;
}
.ops-kpi-card:hover { transform: translateY(-2px); box-shadow: 0 10px 22px -12px rgba(15,23,42,0.18); border-color: #cbd5e1; }
.ops-kpi-lbl { font-size: 12.2px; font-weight: 600; color: #64748b; margin-bottom: 6px; }
.ops-kpi-val { font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1.2; }
.ops-kpi-sub { font-size: 11.8px; color: #64748b; margin-top: 6px; }
.ops-kpi-ico {
    width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0;
}
.ops-ico-rose   { background: #fff1f2; color: #e11d48; }
.ops-ico-sky    { background: #eff6ff; color: #0284c7; }
.ops-ico-violet { background: #f5f3ff; color: #7c3aed; }
.ops-ico-teal   { background: #f0fdfa; color: #0f766e; }

.ops-alert-slim-list { display: flex; flex-direction: column; gap: 8px; margin-bottom: 16px; }
.ops-alert-slim {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px;
    padding: 11px 16px; border-radius: 12px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 13px;
}
.ops-alert-slim-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
.ops-alert-slim-left i { color: #d97706; font-size: 16px; flex-shrink: 0; }
</style>

<div class="ha-page">
    <?php if (!empty($opsAutoSyncMessage)): ?>
    <div class="ha-alert ha-alert--success" style="margin-bottom:14px">
        <i class="fa-solid fa-circle-check"></i>
        <span><?= e($opsAutoSyncMessage) ?></span>
    </div>
    <?php endif; ?>
    <?php if (!empty($opsAutoSyncError)): ?>
    <div class="ha-alert ha-alert--error" style="margin-bottom:14px">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= e($opsAutoSyncError) ?></span>
    </div>
    <?php endif; ?>

    <!-- ═══ HERO BANNER TRUNG TÂM VẬN HÀNH BOOKINGONE ═══ -->
    <section class="ops-hero-pro">
        <div class="ops-hero-left">
            <div class="ops-hero-ico"><i class="fa-solid fa-headset"></i></div>
            <div style="min-width:0">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:2px">
                    <span class="ops-hero-pill"><i class="fa-solid fa-bolt" style="color:#fde047"></i> <?= number_format($totalActionableQueue) ?> việc đang chờ</span>
                    <span style="font-size:12px;color:rgba(255,255,255,0.88)"><i class="fa-regular fa-calendar"></i> Hôm nay, <?= date('d/m/Y') ?></span>
                </div>
                <h1>Trung tâm Vận hành &amp; Hỗ trợ Khách hàng</h1>
                <div class="ops-hero-sub">
                    <span>Xin chào <strong><?= e(currentUserName()) ?></strong></span>
                    <span>·</span>
                    <span>Hỗ trợ đặt phòng, hủy/đổi ngày, hoàn tiền &amp; kiểm duyệt đối tác</span>
                </div>
            </div>
        </div>
        <div class="ops-hero-actions">
            <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ops-btn-white">
                <i class="fa-solid fa-paper-plane"></i> Yêu cầu đặt phòng<?= $opsStats['requests_open'] > 0 ? (' (' . $opsStats['requests_open'] . ')') : '' ?>
            </a>
            <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="ops-btn-glass">
                <i class="fa-solid fa-headset"></i> Hỗ trợ đơn
            </a>
            <form method="POST" action="<?= BASE_URL ?>admin/" style="display:inline;margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="ops_auto_sync">
                <button type="submit" class="ops-btn-glass" title="Tự động giải phóng giữ chỗ quá hạn chưa thanh toán và đóng yêu cầu đặt phòng quá ngày">
                    <i class="fa-solid fa-wand-magic-sparkles"></i> Đồng bộ tự động
                </button>
            </form>
        </div>
    </section>

    <!-- ═══ 4 THẺ KPI HIỆN ĐẠI (BẤM ĐỂ MỞ THẲNG HÀNG ĐỢI) ═══ -->
    <section class="ops-kpi-grid">
        <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational<?= $opsStats['overdue_public_count'] > 0 ? '&amp;overdue=1' : '' ?>" class="ops-kpi-card" style="<?= $opsUrgentSupportTotal > 0 ? 'border-color:#fda4af;background:#fffafb' : '' ?>">
            <div>
                <div class="ops-kpi-lbl">Hỗ trợ đơn &amp; Quá hạn</div>
                <div class="ops-kpi-val" style="<?= $opsUrgentSupportTotal > 0 ? 'color:#e11d48' : '' ?>"><?= number_format($opsUrgentSupportTotal) ?></div>
                <div class="ops-kpi-sub"><?= $opsStats['overdue_public_count'] ?> quá hạn · <?= $opsChangesExtTotal ?> đổi/gia hạn</div>
            </div>
            <div class="ops-kpi-ico ops-ico-rose"><i class="fa-solid fa-clock-rotate-left"></i></div>
        </a>

        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ops-kpi-card" style="<?= $opsStats['requests_open'] > 0 ? 'border-color:#93c5fd;background:#f8fbff' : '' ?>">
            <div>
                <div class="ops-kpi-lbl">Yêu cầu đặt phòng</div>
                <div class="ops-kpi-val" style="<?= $opsStats['requests_open'] > 0 ? 'color:#0284c7' : '' ?>"><?= number_format($opsStats['requests_open']) ?></div>
                <div class="ops-kpi-sub">Đang chờ liên hệ &amp; xác nhận</div>
            </div>
            <div class="ops-kpi-ico ops-ico-sky"><i class="fa-solid fa-paper-plane"></i></div>
        </a>

        <a href="<?= BASE_URL ?>admin/tin-nhan/" class="ops-kpi-card">
            <div>
                <div class="ops-kpi-lbl">Tin nhắn &amp; Hỗ trợ</div>
                <div class="ops-kpi-val"><?= number_format($opsInboxOpenTotal) ?></div>
                <div class="ops-kpi-sub"><?= $opsStats['messages_unread'] ?> tin chưa đọc · <?= $opsStats['tickets_open'] ?> phiếu mở</div>
            </div>
            <div class="ops-kpi-ico ops-ico-violet"><i class="fa-solid fa-comments"></i></div>
        </a>

        <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="ops-kpi-card">
            <div>
                <div class="ops-kpi-lbl">Kiểm duyệt &amp; Hoàn tiền</div>
                <div class="ops-kpi-val"><?= number_format($opsModAndRefundTotal) ?></div>
                <div class="ops-kpi-sub"><?= $opsModOpenTotal ?> duyệt đối tác · <?= $opsStats['refunds_open'] ?> hoàn tiền</div>
            </div>
            <div class="ops-kpi-ico ops-ico-teal"><i class="fa-solid fa-clipboard-check"></i></div>
        </a>
    </section>

    <!-- ═══ LƯU Ý VẬN HÀNH 1 DÒNG GỌN NHẸ ═══ -->
    <?php if (!empty($opsAlertsSlim)): ?>
    <div class="ops-alert-slim-list">
        <?php foreach (array_slice($opsAlertsSlim, 0, 3) as $_oa): ?>
        <div class="ops-alert-slim">
            <div class="ops-alert-slim-left">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <div><strong><?= e((string)($_oa['title'] ?? 'Lưu ý vận hành')) ?></strong></div>
            </div>
            <?php if (!empty($_oa['action_url'])): ?>
            <a href="<?= e((string)$_oa['action_url']) ?>" class="ha-btn ha-btn--sm ha-btn--primary" style="padding:5px 12px;font-size:12px">
                <?= e((string)($_oa['action_label'] ?? 'Xử lý ngay')) ?>
            </a>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ═══ KHU VỰC XỬ LÝ TÁCH BIỆT THEO TAB (MỖI LẦN CHỈ XEM 1 PHẦN — KHÔNG RỐI MẮT) ═══ -->
    <section class="ha-card" id="opsWorkspaceCard">
        <div class="bo-adm-tabs" role="tablist" aria-label="Phân khu công việc vận hành">
            <button type="button" class="bo-adm-tab-btn is-active" role="tab" aria-selected="true" data-ops-tab="requests">
                <i class="fa-solid fa-paper-plane" style="color:#0284c7"></i>
                <span>Yêu cầu đặt phòng</span>
                <span class="bo-adm-tab-cnt"><?= count($opsOpenRequests) ?></span>
            </button>
            <button type="button" class="bo-adm-tab-btn" role="tab" aria-selected="false" data-ops-tab="hotels">
                <i class="fa-solid fa-hotel" style="color:#0f766e"></i>
                <span>Khách sạn chờ duyệt</span>
                <span class="bo-adm-tab-cnt"><?= (int)$opsStats['hotels_pending'] ?></span>
            </button>
            <button type="button" class="bo-adm-tab-btn" role="tab" aria-selected="false" data-ops-tab="overdue">
                <i class="fa-solid fa-clock-rotate-left" style="color:#e11d48"></i>
                <span>Đơn quá hạn</span>
                <span class="bo-adm-tab-cnt"><?= count($opsOverduePublic) ?></span>
            </button>
            <button type="button" class="bo-adm-tab-btn" role="tab" aria-selected="false" data-ops-tab="logs">
                <i class="fa-solid fa-list-ul" style="color:#6366f1"></i>
                <span>Nhật ký gần đây</span>
            </button>
        </div>

        <!-- TAB 1: YÊU CẦU ĐẶT PHÒNG -->
        <div class="bo-adm-tab-pane is-active" data-ops-pane="requests">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Yêu cầu đặt phòng đang mở (<?= count($opsOpenRequests) ?>)</h2>
                    <p class="ha-card-sub">Bấm Nhận xử lý để tiếp nhận ngay trong 1 lần click mà không cần nhập tay.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ha-btn ha-btn--sm ha-btn--outline">Mở trang đầy đủ</a>
            </div>
            <?php if (empty($opsOpenRequests)): ?>
                <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có yêu cầu chờ xử lý', 'Tất cả yêu cầu đặt phòng đã được phản hồi.', 'fa-circle-check') : '<div class="ha-empty"><p>Không có yêu cầu chờ xử lý.</p></div>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Yêu cầu &amp; Khách sạn</th>
                            <th>Khách hàng</th>
                            <th>Trạng thái</th>
                            <th class="adm-col-actions">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($opsOpenRequests as $qr): ?>
                        <tr>
                            <td><strong>#<?= (int)$qr['Ma_Yeu_Cau'] ?> · <?= e((string)($qr['Ten_Khach_San'] ?? '—')) ?></strong></td>
                            <td>
                                <div><?= e((string)($qr['Ho_Ten_Lien_He'] ?? $qr['Ho_Ten_Khach'] ?? '—')) ?></div>
                                <div style="font-size:12px;color:#64748b"><?= e((string)($qr['SDT_Lien_He'] ?? $qr['So_Dien_Thoai'] ?? '—')) ?></div>
                            </td>
                            <td><?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$qr['Trang_Thai']) : '<span class="ha-badge ha-badge--amber">Chờ xử lý</span>' ?></td>
                            <td class="adm-col-actions" style="white-space:nowrap">
                                <?php if ((string)$qr['Trang_Thai'] === 'cho_xu_ly'): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" style="display:inline;margin-right:6px">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="request_action" value="quick_claim">
                                    <input type="hidden" name="request_id" value="<?= (int)$qr['Ma_Yeu_Cau'] ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">
                                        <i class="fa-solid fa-hand"></i> Nhận xử lý
                                    </button>
                                </form>
                                <?php endif; ?>
                                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?id=<?= (int)$qr['Ma_Yeu_Cau'] ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue">Xem chi tiết</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- TAB 2: KHÁCH SẠN CHỜ DUYỆT -->
        <div class="bo-adm-tab-pane" data-ops-pane="hotels">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Khách sạn chờ kiểm duyệt (<?= (int)$opsStats['hotels_pending'] ?>)</h2>
                    <p class="ha-card-sub">Kiểm tra hồ sơ cơ sở lưu trú trước khi mở bán trên sàn.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="ha-btn ha-btn--sm ha-btn--outline">Mở trang kiểm duyệt</a>
            </div>
            <?php if (empty($opsPendingHotels)): ?>
                <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có khách sạn chờ duyệt', 'Toàn bộ hồ sơ khách sạn đã được xử lý.', 'fa-building-circle-check') : '<div class="ha-empty"><p>Không có khách sạn chờ duyệt.</p></div>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Cơ sở lưu trú</th>
                            <th>Khu vực</th>
                            <th>Điều kiện hồ sơ</th>
                            <th class="adm-col-actions">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($opsPendingHotels as $ph):
                            $rd = function_exists('evaluateHotelVerificationReadiness') ? evaluateHotelVerificationReadiness($ph) : ['ready' => false, 'ready_reference' => false];
                        ?>
                        <tr>
                            <td><strong>#<?= (int)$ph['Ma_Khach_San'] ?> · <?= e((string)$ph['Ten_Khach_San']) ?></strong></td>
                            <td><?= e((string)($ph['Ten_Tinh_Thanh'] ?? '—')) ?></td>
                            <td>
                                <?php if (!empty($rd['ready'])): ?>
                                    <span class="ha-badge ha-badge--green"><i class="fa-solid fa-circle-check"></i> Đủ ĐK mở bán</span>
                                <?php elseif (!empty($rd['ready_reference'])): ?>
                                    <span class="ha-badge ha-badge--cyan"><i class="fa-solid fa-circle-info"></i> Đủ ĐK tham khảo</span>
                                <?php else: ?>
                                    <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-triangle-exclamation"></i> Thiếu hồ sơ</span>
                                <?php endif; ?>
                            </td>
                            <td class="adm-col-actions">
                                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending&amp;q=<?= urlencode((string)$ph['Ten_Khach_San']) ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue">Duyệt hồ sơ</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- TAB 3: ĐƠN QUÁ HẠN -->
        <div class="bo-adm-tab-pane" data-ops-pane="overdue">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Đơn quá hạn cần hỗ trợ (<?= count($opsOverduePublic) ?>)</h2>
                    <p class="ha-card-sub">Đơn chưa thanh toán quá hạn sẽ tự giải phóng khi bấm Đồng bộ tự động; đơn đã cọc cần hỗ trợ trực tiếp.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="ha-btn ha-btn--sm ha-btn--outline">Mở trang hỗ trợ đơn</a>
            </div>
            <?php if (empty($opsOverduePublic)): ?>
                <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có đơn quá hạn', 'Tất cả đơn đặt phòng đang hoạt động đúng tiến độ.', 'fa-circle-check') : '<div class="ha-empty"><p>Không có đơn quá hạn.</p></div>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Mã đơn &amp; Khách sạn</th>
                            <th>Khách hàng</th>
                            <th>Lưu trú</th>
                            <th class="adm-money">Thanh toán</th>
                            <th class="adm-col-actions">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($opsOverduePublic, 0, 8) as $od):
                            $odPaid = (float)$od['_paid'];
                        ?>
                        <tr>
                            <td>
                                <span class="adm-code-pill">#<?= (int)$od['Ma_Dat_Phong'] ?> · <?= e((string)$od['Ma_Don_Dat_Phong']) ?></span>
                                <div style="font-size:12px;color:#475569;margin-top:3px"><?= e((string)$od['Ten_Khach_San']) ?></div>
                            </td>
                            <td>
                                <strong><?= e((string)$od['Ten_Nguoi_Lien_He']) ?></strong>
                                <div style="font-size:12px;color:#64748b"><?= e((string)$od['So_Dien_Thoai_Lien_He']) ?></div>
                            </td>
                            <td class="adm-nowrap">
                                <?= function_exists('admFormatDateRange') ? e(admFormatDateRange((string)$od['Ngay_Nhan_Phong'], (string)$od['Ngay_Tra_Phong'])) : e(date('d/m/Y', strtotime((string)$od['Ngay_Nhan_Phong'])) . ' → ' . date('d/m/Y', strtotime((string)$od['Ngay_Tra_Phong']))) ?>
                            </td>
                            <td class="adm-money">
                                <strong style="color:<?= $odPaid > 0 ? '#059669' : '#64748b' ?>"><?= $odPaid > 0 ? formatPrice($odPaid) : 'Chưa thanh toán' ?></strong>
                            </td>
                            <td class="adm-col-actions">
                                <a href="<?= BASE_URL ?>admin/ho-tro-don/?keyword=<?= urlencode((string)$od['Ma_Don_Dat_Phong']) ?>&amp;data_scope=operational" class="ha-btn ha-btn--sm ha-btn--soft-blue">Hỗ trợ</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- TAB 4: NHẬT KÝ GẦN ĐÂY -->
        <div class="bo-adm-tab-pane" data-ops-pane="logs">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Nhật ký hoạt động gần đây</h2>
                    <p class="ha-card-sub">Theo dõi lịch sử xử lý yêu cầu đặt phòng, hỗ trợ đơn và kiểm duyệt.</p>
                </div>
                <?php if ($opsPeriod !== 'all'): ?>
                <a href="<?= BASE_URL ?>admin/?period=all" class="ha-btn ha-btn--sm ha-btn--soft">Xem toàn thời gian</a>
                <?php endif; ?>
            </div>
            <?php if (empty($opsFilteredLogs)): ?>
                <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Chưa có nhật ký gần đây', 'Các thao tác vận hành mới nhất sẽ hiển thị tại đây.', 'fa-clock-rotate-left') : '<div class="ha-empty"><p>Chưa có nhật ký.</p></div>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Thời điểm</th>
                            <th>Người thực hiện</th>
                            <th>Phân hệ</th>
                            <th>Nội dung xử lý</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($opsFilteredLogs as $lg):
                            $actorName = trim((string)($lg['Nguoi_Thuc_Hien'] ?? ''));
                            $actorRoleLbl = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)($lg['Vai_Tro'] ?? 'operator')) : 'Vận hành';
                        ?>
                        <tr>
                            <td class="adm-nowrap"><?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$lg['Thoi_Gian'])) : e(date('d/m/Y H:i', strtotime((string)$lg['Thoi_Gian']))) ?></td>
                            <td><strong><?= e($actorName !== '' ? $actorName : $actorRoleLbl) ?></strong></td>
                            <td><span class="ha-badge ha-badge--slate"><?= e((string)$lg['Phan_He']) ?></span></td>
                            <td style="font-size:12.8px;color:#334155"><?= e(mb_substr((string)$lg['Chi_Tiet'], 0, 110, 'UTF-8')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var root = document.getElementById('opsWorkspaceCard');
    if (!root) return;
    var btns = root.querySelectorAll('[data-ops-tab]');
    var panes = root.querySelectorAll('[data-ops-pane]');
    btns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = btn.getAttribute('data-ops-tab');
            btns.forEach(function (b) {
                var active = b === btn;
                b.classList.toggle('is-active', active);
                b.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panes.forEach(function (p) {
                p.classList.toggle('is-active', p.getAttribute('data-ops-pane') === target);
            });
        });
    });
})();
</script>
