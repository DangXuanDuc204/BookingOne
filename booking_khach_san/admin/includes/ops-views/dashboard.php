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
?>
<div class="ha-page">
    <!-- ═══ COMPACT SINGLE-ROW OPERATOR HEADER (No Dual Hero+KPI Duplication) ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-headset"></i> TRUNG TÂM VẬN HÀNH NỀN TẢNG</span>
            <h1>Điều phối hàng đợi &amp; Kiểm duyệt vận hành</h1>
            <p>
                Xin chào <strong><?= e(currentUserName()) ?></strong> (<?= function_exists('admGetRoleLabel') ? e(admGetRoleLabel($userRole)) : 'Vận hành' ?>) ·
                Hàng đợi ưu tiên đang mở: <strong><?= number_format($totalActionableQueue) ?> hạng mục</strong>.
            </p>
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:10px">
                <span style="font-size:12px;font-weight:700;color:#64748b"><i class="fa-regular fa-clock"></i> Kỳ nhật ký:</span>
                <div class="ha-seg-group">
                    <?php foreach ($periodLabels as $pKey => $pLbl): ?>
                    <a href="<?= BASE_URL ?>admin/?period=<?= urlencode($pKey) ?>"
                       class="ha-seg-btn <?= $opsPeriod === $pKey ? 'is-active' : '' ?>"
                       style="text-decoration:none"><?= e($pLbl) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="ha-btn ha-btn--sm <?= $opsStats['overdue_public_count'] > 0 ? 'ha-btn--soft-danger' : 'ha-btn--outline' ?>">
                <i class="fa-solid fa-clock-rotate-left"></i> Quá hạn (<?= $opsStats['overdue_public_count'] ?>)
            </a>
            <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ha-btn ha-btn--sm ha-btn--primary">
                <i class="fa-solid fa-paper-plane"></i> Yêu cầu đặt phòng (<?= $opsStats['requests_open'] ?>)
            </a>
            <a href="<?= BASE_URL ?>admin/tin-nhan/" class="ha-btn ha-btn--sm ha-btn--outline">
                <i class="fa-solid fa-comments"></i> Tin nhắn &amp; Ticket (<?= $opsInboxOpenTotal ?>)
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="ha-btn ha-btn--sm ha-btn--outline">
                <i class="fa-solid fa-clipboard-check"></i> Duyệt KS (<?= $opsStats['hotels_pending'] ?>)
            </a>
        </div>
    </section>

    <!-- ═══ 6 PRIORITY WORK QUEUE CARDS (Calm White Neutral — Semantic Left Accent Only When > 0) ═══ -->
    <section class="ha-kpi-strip-6">
        <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="ha-kpi-accent<?= $opsStats['overdue_public_count'] > 0 ? ' ha-kpi-accent--alert' : '' ?>" style="text-decoration:none;color:inherit">
            <div class="ha-kpi-accent-top">
                <span>Đơn quá hạn (KS công khai)</span>
                <i class="fa-solid fa-triangle-exclamation" style="color:<?= $opsStats['overdue_public_count'] > 0 ? '#b91c1c' : '#64748b' ?>"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($opsStats['overdue_public_count']) ?> <span style="font-size:13px;font-weight:700;color:#64748b">/ <?= number_format($opsStats['overdue_total']) ?></span></div>
            <div class="ha-kpi-accent-sub"><?= $opsStats['overdue_public_count'] ?> vận hành · <?= $opsStats['overdue_demo_count'] ?> lưu trữ mẫu</div>
        </a>

        <a href="<?= BASE_URL ?>admin/ho-tro-don/#reschedule-requests" class="ha-kpi-accent<?= ($opsChangesExtTotal + $opsStats['late_payment_count']) > 0 ? ' ha-kpi-accent--warn' : '' ?>" style="text-decoration:none;color:inherit">
            <div class="ha-kpi-accent-top">
                <span>Đổi ngày, Gia hạn &amp; TT muộn</span>
                <i class="fa-solid fa-calendar-days" style="color:#64748b"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($opsChangesExtTotal + $opsStats['late_payment_count']) ?></div>
            <div class="ha-kpi-accent-sub"><?= $opsStats['date_changes_pending'] ?> đổi ngày · <?= $opsStats['extensions_pending'] ?> gia hạn · <?= $opsStats['late_payment_count'] ?> TT muộn</div>
        </a>

        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ha-kpi-accent<?= $opsStats['requests_open'] > 0 ? ' ha-kpi-accent--warn' : '' ?>" style="text-decoration:none;color:inherit">
            <div class="ha-kpi-accent-top">
                <span>Yêu cầu đặt phòng mở</span>
                <i class="fa-solid fa-paper-plane" style="color:#64748b"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($opsStats['requests_open']) ?></div>
            <div class="ha-kpi-accent-sub">Chờ liên hệ &amp; xác nhận khách sạn</div>
        </a>

        <a href="<?= BASE_URL ?>admin/tin-nhan/" class="ha-kpi-accent<?= $opsInboxOpenTotal > 0 ? ' ha-kpi-accent--warn' : '' ?>" style="text-decoration:none;color:inherit">
            <div class="ha-kpi-accent-top">
                <span>Tin nhắn &amp; Phiếu hỗ trợ</span>
                <i class="fa-solid fa-comments" style="color:#64748b"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($opsInboxOpenTotal) ?></div>
            <div class="ha-kpi-accent-sub"><?= $opsStats['messages_unread'] ?> tin chưa đọc · <?= $opsStats['tickets_open'] ?> ticket đang mở</div>
        </a>

        <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="ha-kpi-accent<?= $opsModOpenTotal > 0 ? ' ha-kpi-accent--warn' : '' ?>" style="text-decoration:none;color:inherit">
            <div class="ha-kpi-accent-top">
                <span>KS &amp; Đối tác chờ duyệt</span>
                <i class="fa-solid fa-clipboard-check" style="color:#64748b"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($opsModOpenTotal) ?></div>
            <div class="ha-kpi-accent-sub"><?= $opsStats['hotels_pending'] ?> KS chờ duyệt · <?= $opsStats['partners_pending'] ?> hồ sơ hợp tác</div>
        </a>

        <a href="<?= BASE_URL ?>admin/hoan-tien/" class="ha-kpi-accent<?= $opsFinOpenTotal > 0 ? ' ha-kpi-accent--warn' : '' ?>" style="text-decoration:none;color:inherit">
            <div class="ha-kpi-accent-top">
                <span>Hoàn tiền &amp; Hợp đồng</span>
                <i class="fa-solid fa-rotate-left" style="color:#64748b"></i>
            </div>
            <div class="ha-kpi-accent-val"><?= number_format($opsFinOpenTotal) ?></div>
            <div class="ha-kpi-accent-sub"><?= $opsStats['refunds_open'] ?> hoàn tiền · <?= $opsStats['contracts_pending'] ?> hợp đồng chờ</div>
        </a>
    </section>

    <!-- ═══ [BC177 Section XVIII] QC ĐẦY ĐỦ DANH MỤC HẠNG PHÒNG, TỌA ĐỘ & ẢNH THẬT (DANH MỤC CÔNG KHAI) ═══ -->
    <section class="ha-card ha-card--tight" aria-label="Kiểm soát chất lượng phòng, tọa độ và kho ảnh thật">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-bed" style="color:#0284c7"></i> QC Danh mục Công khai (<?= number_format($opsStats['qc_hotels_public_total']) ?> KS), Hạng phòng &amp; Tọa độ</h2>
                <p class="ha-card-sub">Theo dõi trực tiếp độ đầy đủ hạng phòng, cấu trúc giường, độ chính xác tọa độ và kho ảnh thật Governance v2.3 (loại trừ 46 mẫu ẩn · doanh thu thương mại xác minh: <strong>0 ₫</strong> · ML: <code>CHUA_DU_DU_LIEU</code>).</p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/ho-tro-don/#multi-room-combo-helper" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                    <i class="fa-solid fa-layer-group"></i> Tra cứu tổ hợp đa phòng
                </a>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/?tab=governance" class="ha-btn ha-btn--sm ha-btn--outline">
                    <i class="fa-solid fa-images"></i> Kho ảnh (<?= number_format($opsStats['qc_tracked_images']) ?>)
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="ha-btn ha-btn--sm ha-btn--outline">
                    <i class="fa-solid fa-clipboard-list"></i> Kiểm kê danh mục
                </a>
            </div>
        </div>
        <div class="adm-pulse-grid">
            <div class="adm-pulse-tile">
                <span>KS công khai có / chưa có hạng phòng</span>
                <strong style="color:#0f172a"><?= number_format($opsStats['qc_hotels_with_rooms']) ?> <span style="font-size:12.5px;color:#b45309">/ <?= number_format($opsStats['qc_hotels_missing_rooms']) ?> chờ</span></strong>
            </div>
            <div class="adm-pulse-tile">
                <span>Tổng hạng phòng / dòng giường chuẩn</span>
                <strong style="color:#0f172a"><?= number_format($opsStats['qc_rooms_total']) ?> <span style="font-size:12.5px;color:#475569">/ <?= number_format($opsStats['qc_bed_rows_total']) ?> giường</span></strong>
            </div>
            <div class="adm-pulse-tile">
                <span>Tọa độ chính xác / ước lượng (công khai)</span>
                <strong style="color:#0f172a"><?= number_format($opsStats['qc_exact_coords']) ?> <span style="font-size:12.5px;color:<?= $opsStats['qc_estimated_coords'] > 0 ? '#b45309' : '#047857' ?>">/ <?= number_format($opsStats['qc_estimated_coords']) ?> ước lượng</span></strong>
            </div>
            <div class="adm-pulse-tile">
                <span>Phòng mở bán / chờ QC / ảnh theo dõi</span>
                <strong style="color:#047857"><?= number_format($opsStats['qc_rooms_bookable']) ?> <span style="font-size:12px;color:#475569">· <?= number_format($opsStats['qc_rooms_need_verify']) ?> QC · <?= number_format($opsStats['qc_tracked_images']) ?> ảnh</span></strong>
            </div>
        </div>
    </section>

    <!-- ═══ CẢNH BÁO VẬN HÀNH 4 CẤP ĐỘ PHÂN TÁCH PHẠM VI (CHỈ THUỘC QUYỀN OPERATOR) ═══ -->
    <?php
    if (function_exists('admRenderAlertStack')) {
        echo admRenderAlertStack($opsAlerts, [
            'heading'                 => 'Trung tâm cảnh báo vận hành',
            'group_by_scope'          => true,
            'max_visible_operational' => 10,
            'max_visible_archive'     => 10,
            'all_clear_title'         => 'Các hàng đợi vận hành đang ổn định',
            'all_clear_cause'         => 'Không phát hiện đơn quá hạn, yêu cầu tư vấn tồn đọng hoặc hồ sơ chờ kiểm duyệt khẩn cấp.',
        ]);
    } elseif (function_exists('haRenderAlertStack')) {
        echo haRenderAlertStack($opsAlerts, [
            'heading'                 => 'Trung tâm cảnh báo vận hành',
            'group_by_scope'          => true,
            'max_visible_operational' => 10,
            'max_visible_archive'     => 10,
            'all_clear_title'         => 'Các hàng đợi vận hành đang ổn định',
            'all_clear_cause'         => 'Không phát hiện đơn quá hạn, yêu cầu tư vấn tồn đọng hoặc hồ sơ chờ kiểm duyệt khẩn cấp.',
        ]);
    }
    ?>

    <!-- ═══ NHỊP HOẠT ĐỘNG THEO KỲ ĐÃ CHỌN ═══ -->
    <section class="ha-card ha-card--tight">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-chart-simple" style="color:#2563eb"></i> Nhịp hoạt động vận hành (<?= e($periodLabels[$opsPeriod]) ?>)</h2>
                <p class="ha-card-sub">Thống kê phát sinh theo bộ lọc thời gian — các hàng đợi tồn đọng bên dưới luôn hiển thị toàn bộ để tránh bỏ sót.</p>
            </div>
        </div>
        <div class="adm-pulse-grid">
            <div class="adm-pulse-tile">
                <span>Yêu cầu tư vấn phát sinh</span>
                <strong><?= number_format($opsStats['period_requests']) ?></strong>
            </div>
            <div class="adm-pulse-tile">
                <span>Lượt kiểm duyệt KS</span>
                <strong><?= number_format($opsStats['period_mod_logs']) ?></strong>
            </div>
            <div class="adm-pulse-tile">
                <span>Lượt hỗ trợ hủy / đổi ngày</span>
                <strong><?= number_format($opsStats['period_support_logs']) ?></strong>
            </div>
            <div class="adm-pulse-tile">
                <span>Đơn hủy ghi nhận</span>
                <strong><?= number_format($opsStats['period_cancellations']) ?></strong>
            </div>
        </div>
    </section>

    <!-- ═══ HÀNG ĐỢI ƯU TIÊN 1: ĐƠN QUÁ HẠN KS CÔNG KHAI (FULL WIDTH — 0 CLIPPING) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#dc2626"></i> Đơn quá hạn trên khách sạn công khai (<?= count($opsOverduePublic) ?>)</h2>
                <p class="ha-card-sub">Phân loại theo chuẩn vòng đời đơn BookingOne · Bảo vệ đơn đã đặt cọc khỏi tự động hủy.</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="ha-btn ha-btn--sm ha-btn--outline">Xử lý tất cả</a>
                <?php if ($opsStats['overdue_demo_count'] > 0): ?>
                <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=historical_demo&amp;overdue=1" class="ha-btn ha-btn--sm ha-btn--soft">Kho lịch sử mẫu (<?= (int)$opsStats['overdue_demo_count'] ?>)</a>
                <?php endif; ?>
            </div>
        </div>
        <?php if (empty($opsOverduePublic)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có đơn quá hạn trên KS công khai', 'Tất cả đơn đặt phòng thuộc các khách sạn đang công khai đều đúng tiến độ.', 'fa-circle-check') : '<div class="ha-empty"><p>Không có đơn quá hạn trên KS công khai.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Mã đơn &amp; Khách sạn</th>
                        <th>Khách hàng</th>
                        <th>Lưu trú</th>
                        <th class="adm-money">Thanh toán</th>
                        <th>Cảnh báo vòng đời</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($opsOverduePublic, 0, 6) as $od):
                        $odLc = $od['_lifecycle'];
                        $odPaid = (float)$od['_paid'];
                    ?>
                    <tr>
                        <td>
                            <span class="adm-code-pill">#<?= (int)$od['Ma_Dat_Phong'] ?> · <?= e((string)$od['Ma_Don_Dat_Phong']) ?></span>
                            <div style="font-size:12px;color:#334155;font-weight:600;margin-top:2px"><?= e((string)$od['Ten_Khach_San']) ?></div>
                        </td>
                        <td>
                            <strong><?= e((string)$od['Ten_Nguoi_Lien_He']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= e((string)$od['So_Dien_Thoai_Lien_He']) ?></div>
                        </td>
                        <td class="adm-nowrap">
                            <?= function_exists('admFormatDateRange') ? e(admFormatDateRange((string)$od['Ngay_Nhan_Phong'], (string)$od['Ngay_Tra_Phong'])) : e(date('d/m/Y', strtotime((string)$od['Ngay_Nhan_Phong'])) . ' → ' . date('d/m/Y', strtotime((string)$od['Ngay_Tra_Phong']))) ?>
                        </td>
                        <td class="adm-money">
                            <div style="font-weight:700;color:<?= $odPaid > 0 ? '#047857' : '#64748b' ?>">
                                <?= $odPaid > 0 ? formatPrice($odPaid) : 'Chưa thanh toán' ?>
                            </div>
                            <div style="font-size:11.3px;color:#64748b;font-weight:500">Tổng: <?= formatPrice((float)$od['Tong_Tien']) ?></div>
                        </td>
                        <td>
                            <span class="ha-badge <?= e((string)($odLc['schedule_badge_class'] ?? 'ha-badge--red')) ?>">
                                <i class="fa-solid fa-clock"></i>
                                <?= e((string)($odLc['schedule_badge_label'] ?? 'Quá hạn')) ?>
                            </span>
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
    </section>

    <!-- ═══ HÀNG ĐỢI ƯU TIÊN 2: YÊU CẦU ĐẶT PHÒNG + KS CHỜ KIỂM DUYỆT ═══ -->
    <div class="ha-grid-2">
        <!-- Cột trái: Hàng đợi Yêu cầu đặt phòng / Tư vấn đang mở -->
        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-paper-plane" style="color:#ea580c"></i> Yêu cầu đặt phòng mở (<?= count($opsOpenRequests) ?>)</h2>
                    <p class="ha-card-sub">Yêu cầu tư vấn khách sạn tham khảo cần liên hệ &amp; xác nhận.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ha-btn ha-btn--sm ha-btn--outline">Mở hàng đợi</a>
            </div>
            <?php if (empty($opsOpenRequests)): ?>
                <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có yêu cầu chờ xử lý', 'Tất cả yêu cầu tư vấn đặt phòng đã được phản hồi.', 'fa-inbox') : '<div class="ha-empty"><p>Không có yêu cầu chờ xử lý.</p></div>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Yêu cầu &amp; Khách sạn</th>
                            <th>Trạng thái</th>
                            <th class="adm-col-actions">Xử lý</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($opsOpenRequests as $qr): ?>
                        <tr>
                            <td>
                                <strong>#<?= (int)$qr['Ma_Yeu_Cau'] ?> · <?= e((string)($qr['Ten_Khach_San'] ?? '—')) ?></strong>
                                <div style="font-size:11.6px;color:#64748b">
                                    <?= e((string)($qr['Ho_Ten_Lien_He'] ?? '—')) ?> · <?= e((string)($qr['SDT_Lien_He'] ?? '—')) ?> ·
                                    <?= function_exists('admFormatDateRange') ? e(admFormatDateRange((string)($qr['Ngay_Nhan'] ?? ''), (string)($qr['Ngay_Tra'] ?? ''))) : '' ?>
                                </div>
                            </td>
                            <td>
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$qr['Trang_Thai']) : '<span class="ha-badge ha-badge--amber">Chờ xử lý</span>' ?>
                            </td>
                            <td class="adm-col-actions">
                                <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?id=<?= (int)$qr['Ma_Yeu_Cau'] ?>" class="ha-btn ha-btn--sm ha-btn--primary">Xử lý</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <!-- Cột phải: Khách sạn chờ kiểm duyệt -->
        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-hotel" style="color:#4f46e5"></i> Khách sạn chờ duyệt (<?= $opsStats['hotels_pending'] ?>)</h2>
                    <p class="ha-card-sub">Kiểm tra địa chỉ, tọa độ, hồ sơ đối tác trước khi phê duyệt.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="ha-btn ha-btn--sm ha-btn--outline">Mở kiểm duyệt</a>
            </div>
            <?php if (empty($opsPendingHotels)): ?>
                <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có khách sạn chờ duyệt', 'Toàn bộ hồ sơ khách sạn đã được xử lý.', 'fa-building-circle-check') : '<div class="ha-empty"><p>Không có khách sạn chờ duyệt.</p></div>' ?>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Cơ sở lưu trú</th>
                            <th>Điều kiện</th>
                            <th class="adm-col-actions">Xử lý</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($opsPendingHotels as $ph):
                            $rd = function_exists('evaluateHotelVerificationReadiness') ? evaluateHotelVerificationReadiness($ph) : ['ready' => false, 'ready_reference' => false, 'label' => 'Chờ kiểm tra'];
                        ?>
                        <tr>
                            <td>
                                <strong>#<?= (int)$ph['Ma_Khach_San'] ?> · <?= e((string)$ph['Ten_Khach_San']) ?></strong>
                                <div style="font-size:11.6px;color:#64748b"><?= e((string)($ph['Ten_Tinh_Thanh'] ?? '—')) ?></div>
                            </td>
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
                                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending&amp;q=<?= urlencode((string)$ph['Ten_Khach_San']) ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue">Duyệt</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- ═══ NHẬT KÝ HOẠT ĐỘNG VẬN HÀNH GẦN ĐÂY (FULL WIDTH — 0 CLIPPING) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7"></i> Nhật ký hoạt động vận hành gần đây</h2>
                <p class="ha-card-sub">Bộ lọc hiện tại: <strong><?= e($periodLabels[$opsPeriod]) ?></strong> · Tổng hợp tư vấn, hỗ trợ đơn, hồ sơ hợp tác và kiểm duyệt.</p>
            </div>
            <?php if ($opsPeriod !== 'all'): ?>
            <a href="<?= BASE_URL ?>admin/?period=all" class="ha-btn ha-btn--sm ha-btn--soft">Xem toàn thời gian</a>
            <?php endif; ?>
        </div>
        <?php if (empty($opsFilteredLogs)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có nhật ký trong khoảng "' . $periodLabels[$opsPeriod] . '"', 'Chọn "Toàn thời gian" để xem lịch sử kiểm duyệt và vận hành trước đó.', 'fa-clock-rotate-left', $opsPeriod !== 'all' ? 'Xem toàn thời gian' : '', $opsPeriod !== 'all' ? (BASE_URL . 'admin/?period=all') : '')
                : '<div class="ha-empty"><p>Chưa có nhật ký trong khoảng thời gian đã chọn.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Người thực hiện</th>
                        <th>Phân hệ</th>
                        <th>Nội dung xử lý</th>
                        <th>Kết quả</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($opsFilteredLogs as $lg):
                        $actorName = trim((string)($lg['Nguoi_Thuc_Hien'] ?? ''));
                        $actorRoleLbl = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)($lg['Vai_Tro'] ?? 'operator')) : 'Vận hành';
                    ?>
                    <tr>
                        <td class="adm-nowrap"><?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$lg['Thoi_Gian'])) : e(date('d/m/Y H:i', strtotime((string)$lg['Thoi_Gian']))) ?></td>
                        <td>
                            <strong><?= e($actorName !== '' ? $actorName : $actorRoleLbl) ?></strong>
                            <div style="font-size:11.3px;color:#64748b"><?= e($actorRoleLbl) ?></div>
                        </td>
                        <td><span class="ha-badge ha-badge--slate"><?= e((string)$lg['Phan_He']) ?></span></td>
                        <td style="font-size:12.5px;color:#334155"><?= e(mb_substr((string)$lg['Chi_Tiet'], 0, 110, 'UTF-8')) ?></td>
                        <td>
                            <?php if (!empty($lg['Target_Status']) && function_exists('admRenderStatusBadge')): ?>
                                <?= admRenderStatusBadge((string)$lg['Domain'], (string)$lg['Target_Status']) ?>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--slate">Đã ghi nhận</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ TRUY CẬP NHANH PHÂN HỆ VẬN HÀNH (CHỈ CÁC ROUTE ĐƯỢC PHÉP) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-table-cells-large" style="color:#2563eb"></i> Phân hệ nghiệp vụ vận hành</h2>
                <p class="ha-card-sub">Danh sách các chức năng thuộc thẩm quyền Nhân viên vận hành BookingOne.</p>
            </div>
        </div>
        <div class="ha-quick-tiles" style="grid-template-columns:repeat(auto-fill,minmax(240px,1fr))">
            <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="ha-qtile">
                <i class="fa-solid fa-paper-plane"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Yêu cầu đặt phòng</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= $opsStats['requests_open'] ?> yêu cầu đang mở</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="ha-qtile">
                <i class="fa-solid fa-headset"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Hỗ trợ hủy / đổi ngày</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= $opsStats['overdue_public_count'] ?> quá hạn · <?= $opsChangesExtTotal ?> đổi/gia hạn</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/tin-nhan/" class="ha-qtile">
                <i class="fa-solid fa-comments"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Tin nhắn &amp; Phiếu hỗ trợ</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= $opsStats['messages_unread'] ?> tin mới · <?= $opsStats['tickets_open'] ?> ticket mở</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="ha-qtile">
                <i class="fa-solid fa-clipboard-check"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Đối tác &amp; Kiểm duyệt KS</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= $opsStats['partners_active'] ?> đối tác · <?= $opsStats['hotels_pending'] ?> KS chờ</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="ha-qtile">
                <i class="fa-solid fa-file-contract"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Hợp đồng đối tác</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35">Soạn thảo &amp; theo dõi ký kết</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="ha-qtile">
                <i class="fa-solid fa-images"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Kiểm duyệt hình ảnh</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35">Đối chiếu ảnh &amp; nhật ký áp dụng</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="ha-qtile">
                <i class="fa-solid fa-clipboard-list"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Kiểm kê dữ liệu KS</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35">Rà soát chất lượng hồ sơ</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/danh-gia/" class="ha-qtile">
                <i class="fa-solid fa-star"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Đánh giá khách hàng</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= number_format($opsStats['reviews_total']) ?> đánh giá đang hiển thị</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/thanh-toan/" class="ha-qtile">
                <i class="fa-solid fa-credit-card"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Nhật ký thanh toán</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35">Tra soát giao dịch VNPay</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/hoan-tien/" class="ha-qtile">
                <i class="fa-solid fa-rotate-left"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Hoàn tiền</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= $opsStats['refunds_open'] ?> yêu cầu chờ xử lý</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-qtile">
                <i class="fa-solid fa-percent"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Chiết khấu hoa hồng</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35">Cấu hình &amp; đối soát đối tác</span></div>
            </a>
            <a href="<?= BASE_URL ?>admin/cam-nang/" class="ha-qtile">
                <i class="fa-solid fa-book-open"></i>
                <div style="display:flex;flex-direction:column;gap:2px;min-width:0"><strong style="display:block;font-size:13.5px;font-weight:800;line-height:1.3">Cẩm nang du lịch</strong><span style="display:block;font-size:11.8px;font-weight:500;color:#64748b;line-height:1.35"><?= $opsStats['guides_published'] ?> bài viết đã xuất bản</span></div>
            </a>
        </div>
    </section>
</div>
