<?php
/**
 * includes/dashboard-functions.php
 * Tổng hợp KPI và dữ liệu biểu đồ Chart.js cho Dashboard Quản trị (admin).
 *
 * Nguyên tắc:
 * - Tách riêng các truy vấn tổng hợp trên DATPHONG, THANHTOAN, HOANTIEN, HOA_HONG_DON
 *   để tuyệt đối không bị nhân bản dòng khi JOIN nhiều bảng con (DATPHONG_PHONG, DATPHONG_DICHVU...).
 * - Chỉ tính doanh thu giao dịch từ THANHTOAN.Trang_Thai = 'thanh_cong'.
 * - Trừ các khoản hoàn tiền đã hoàn tất HOANTIEN.Trang_Thai = 'da_hoan_tien' để ra doanh thu thuần.
 * - Phân biệt rõ Hoa hồng dự kiến, Hoa hồng đủ điều kiện theo thực thu và Hoa hồng đã quyết toán (0 ₫).
 */

function buildDashboardBookingFilter(array $filters): array
{
    $where  = ['1=1'];
    $params = [];

    $hotelId = (int)($filters['hotel_id'] ?? 0);
    if ($hotelId > 0) {
        $where[]        = 'dp.Ma_Khach_San = :hid';
        $params[':hid'] = $hotelId;
    }

    $fromDate = trim((string)($filters['from_date'] ?? ''));
    if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $where[]       = 'DATE(dp.Ngay_Tao) >= :fd';
        $params[':fd'] = $fromDate;
    }

    $toDate = trim((string)($filters['to_date'] ?? ''));
    if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $where[]       = 'DATE(dp.Ngay_Tao) <= :td';
        $params[':td'] = $toDate;
    }

    return [implode(' AND ', $where), $params];
}

function getDashboardMetrics(PDO $db, array $filters = []): array
{
    [$dpWhere, $params] = buildDashboardBookingFilter($filters);

    // 1. Tổng quan hệ thống (KHACHSAN, NGUOIDUNG)
    $ksStats = $db->query("
        SELECT COUNT(*) AS total,
               COALESCE(SUM(Trang_Thai = 'active'), 0) AS active_cnt,
               COALESCE(SUM(Trang_Thai = 'pending'), 0) AS pending_cnt
        FROM KHACHSAN
    ")->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'active_cnt' => 0, 'pending_cnt' => 0];

    $userTotal = (int)$db->query('SELECT COUNT(*) FROM NGUOIDUNG')->fetchColumn();

    // 2. Thống kê đơn đặt phòng (trực tiếp trên DATPHONG, không JOIN bảng con)
    $stDp = $db->prepare("
        SELECT COUNT(*) AS total_bookings,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan'), 0) AS cho_xac_nhan,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_xac_nhan'), 0) AS da_xac_nhan,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_nhan_phong'), 0) AS da_nhan_phong,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_tra_phong'), 0) AS da_tra_phong,
               COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS da_huy
        FROM   DATPHONG dp
        WHERE  {$dpWhere}
    ");
    $stDp->execute($params);
    $dpStats = $stDp->fetch(PDO::FETCH_ASSOC) ?: [];

    $totalBookings  = (int)($dpStats['total_bookings'] ?? 0);
    $choXacNhan     = (int)($dpStats['cho_xac_nhan'] ?? 0);
    $daXacNhan      = (int)($dpStats['da_xac_nhan'] ?? 0);
    $daNhanPhong    = (int)($dpStats['da_nhan_phong'] ?? 0);
    $daTraPhong     = (int)($dpStats['da_tra_phong'] ?? 0);
    $daHuy          = (int)($dpStats['da_huy'] ?? 0);
    $confirmedGroup = $daXacNhan + $daNhanPhong + $daTraPhong;

    // 3. Doanh thu giao dịch (chỉ tính THANHTOAN.Trang_Thai = 'thanh_cong')
    $stPay = $db->prepare("
        SELECT COALESCE(SUM(tt.So_Tien), 0)
        FROM   THANHTOAN tt
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        WHERE  tt.Trang_Thai = 'thanh_cong'
          AND  {$dpWhere}
    ");
    $stPay->execute($params);
    $doanhThuGiaoDich = round((float)$stPay->fetchColumn(), 2);

    // 4. Số tiền đã hoàn thực tế (chỉ tính HOANTIEN.Trang_Thai = 'da_hoan_tien')
    $stRef = $db->prepare("
        SELECT COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0)
        FROM   HOANTIEN ht
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        WHERE  ht.Trang_Thai = 'da_hoan_tien'
          AND  {$dpWhere}
    ");
    $stRef->execute($params);
    $tienDaHoan = round((float)$stRef->fetchColumn(), 2);

    $doanhThuThuan = round(max(0.0, $doanhThuGiaoDich - $tienDaHoan), 2);

    // 5. Hoa hồng nền tảng (trên HOA_HONG_DON 1:1 qua UNIQUE Ma_Dat_Phong)
    $stHh = $db->prepare("
        SELECT COALESCE(SUM(hhd.Tien_Hoa_Hong_Du_Kien), 0) AS du_kien,
               COALESCE(SUM(hhd.Tien_Hoa_Hong_Thuc_Nhan), 0) AS du_dieu_kien
        FROM   HOA_HONG_DON hhd
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
        WHERE  {$dpWhere}
    ");
    $stHh->execute($params);
    $hhRow = $stHh->fetch(PDO::FETCH_ASSOC) ?: ['du_kien' => 0, 'du_dieu_kien' => 0];

    // 6. Chuỗi dữ liệu biểu đồ đơn đặt phòng theo ngày
    $stChartDp = $db->prepare("
        SELECT DATE(dp.Ngay_Tao) AS ngay, COUNT(*) AS so_don
        FROM   DATPHONG dp
        WHERE  {$dpWhere}
        GROUP  BY DATE(dp.Ngay_Tao)
        ORDER  BY ngay ASC
    ");
    $stChartDp->execute($params);
    $bookingsByDate = $stChartDp->fetchAll(PDO::FETCH_ASSOC);

    // 7. Chuỗi dữ liệu doanh thu & hoàn tiền theo tháng
    $stMonthPay = $db->prepare("
        SELECT DATE_FORMAT(tt.Ngay_Thanh_Toan, '%Y-%m') AS thang, COALESCE(SUM(tt.So_Tien), 0) AS tong
        FROM   THANHTOAN tt
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        WHERE  tt.Trang_Thai = 'thanh_cong'
          AND  {$dpWhere}
        GROUP  BY DATE_FORMAT(tt.Ngay_Thanh_Toan, '%Y-%m')
        ORDER  BY thang ASC
    ");
    $stMonthPay->execute($params);
    $payByMonth = [];
    foreach ($stMonthPay->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $payByMonth[(string)$r['thang']] = (float)$r['tong'];
    }

    $stMonthRef = $db->prepare("
        SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Yeu_Cau), '%Y-%m') AS thang,
               COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0) AS tong
        FROM   HOANTIEN ht
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        WHERE  ht.Trang_Thai = 'da_hoan_tien'
          AND  {$dpWhere}
        GROUP  BY DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Yeu_Cau), '%Y-%m')
        ORDER  BY thang ASC
    ");
    $stMonthRef->execute($params);
    $refByMonth = [];
    foreach ($stMonthRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $refByMonth[(string)$r['thang']] = (float)$r['tong'];
    }

    $allMonths = array_values(array_unique(array_merge(array_keys($payByMonth), array_keys($refByMonth))));
    sort($allMonths);
    $revenueByMonth = [];
    foreach ($allMonths as $ym) {
        $gross = round($payByMonth[$ym] ?? 0.0, 2);
        $ref   = round($refByMonth[$ym] ?? 0.0, 2);
        $revenueByMonth[] = [
            'thang' => $ym,
            'gross' => $gross,
            'ref'   => $ref,
            'net'   => round(max(0.0, $gross - $ref), 2),
        ];
    }

    $hotelId = (int)($filters['hotel_id'] ?? 0);
    $hoaHongSettled = 0.0;
    try {
        $setWhere  = ["kqt.Trang_Thai = 'da_quyet_toan'"];
        $setParams = [];
        if ($hotelId > 0) {
            $setWhere[]        = 'kqt.Ma_Khach_San = :s_hid';
            $setParams[':s_hid'] = $hotelId;
        }
        $stSettled = $db->prepare('SELECT COALESCE(SUM(kqt.Tong_Hoa_Hong_Phai_Quyet_Toan), 0) FROM KY_QUYET_TOAN_HOA_HONG kqt WHERE ' . implode(' AND ', $setWhere));
        $stSettled->execute($setParams);
        $hoaHongSettled = round((float)$stSettled->fetchColumn(), 2);
    } catch (Throwable $e) {
        $hoaHongSettled = 0.0;
    }

    return [
        'kpis' => [
            'hotels_total'           => (int)$ksStats['total'],
            'hotels_active'          => (int)$ksStats['active_cnt'],
            'hotels_pending'         => (int)$ksStats['pending_cnt'],
            'users_total'            => $userTotal,
            'bookings_total'         => $totalBookings,
            'bookings_pending'       => $choXacNhan,
            'bookings_confirmed_grp' => $confirmedGroup,
            'bookings_cancelled'     => $daHuy,
            'doanh_thu_giao_dich'    => $doanhThuGiaoDich,
            'tien_da_hoan'           => $tienDaHoan,
            'doanh_thu_thuan'        => $doanhThuThuan,
            'hoa_hong_du_kien'       => round((float)$hhRow['du_kien'], 2),
            'hoa_hong_du_dieu_kien'  => round((float)$hhRow['du_dieu_kien'], 2),
            'hoa_hong_da_quyet_toan' => $hoaHongSettled,
        ],
        'status_distribution' => [
            'cho_xac_nhan'  => $choXacNhan,
            'da_xac_nhan'   => $daXacNhan,
            'da_nhan_phong' => $daNhanPhong,
            'da_tra_phong'  => $daTraPhong,
            'da_huy'        => $daHuy,
        ],
        'bookings_by_date' => $bookingsByDate,
        'revenue_by_month' => $revenueByMonth,
    ];
}
