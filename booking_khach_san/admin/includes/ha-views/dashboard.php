<?php
/**
 * [BC157] Hotel Admin Operations Dashboard View (Inspired by Nhom 9 — Hinh 5.16)
 * Loaded strictly when isHotelAdmin() is active in admin/index.php.
 * All KPIs, alerts, and chart buckets are computed from real MySQL data.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
if (is_file(__DIR__ . '/../../../includes/rating-functions.php')) {
    require_once __DIR__ . '/../../../includes/rating-functions.php';
}

$haPeriod = trim((string)($_GET['period'] ?? 'month'));
if (!in_array($haPeriod, ['day', 'week', 'month', 'year'], true)) {
    $haPeriod = 'month';
}

$haDash = [
    'room_types_total'   => 0,
    'avail_rooms_today'  => 0,
    'checkout_today'     => 0,
    'in_house_now'       => 0,
    'avg_rating'         => null,
    'rating_scale'       => null,
    'review_count'       => 0,
    'missing_price_days'   => 0,
    'missing_stock_days'   => 0,
    'stopped_stock_days'   => 0,
    'date_changes_pending' => 0,
    'extensions_pending'   => 0,
    'messages_unread'      => 0,
    'upcoming_frontdesk'   => [],
    'chart_labels'         => [],
    'chart_revenue'        => [],
    'chart_bookings'       => [],
];

$haScopeIds = [];
if (!empty($haManaged)) {
    $allManagedIds = array_map(static fn($h) => (int)$h['Ma_Khach_San'], $haManaged);
    $haScopeIds    = $haSelectedHotelId > 0 ? [$haSelectedHotelId] : $allManagedIds;
    $idsSql        = implode(',', $haScopeIds);

    try {
        $haDash['room_types_total'] = (int)$db->query("
            SELECT COUNT(*) FROM LOAI_PHONG
            WHERE Ma_Khach_San IN ($idsSql) AND Trang_Thai != 'inactive'
        ")->fetchColumn();

        $haDash['avail_rooms_today'] = (int)$db->query("
            SELECT COALESCE(SUM(CASE WHEN pt.Dung_Ban = 0 THEN GREATEST(0, pt.So_Phong_Con_Trong) ELSE 0 END), 0)
            FROM PHONG_TON pt
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San IN ($idsSql)
              AND pt.Ngay_Luu_Tru = CURDATE()
        ")->fetchColumn();

        $haDash['checkout_today'] = (int)$db->query("
            SELECT COUNT(*) FROM DATPHONG
            WHERE Ma_Khach_San IN ($idsSql)
              AND DATE(Ngay_Tra_Phong) = CURDATE()
              AND Trang_Thai_Dat_Phong = 'da_nhan_phong'
        ")->fetchColumn();

        $haDash['in_house_now'] = (int)$db->query("
            SELECT COUNT(*) FROM DATPHONG
            WHERE Ma_Khach_San IN ($idsSql)
              AND Trang_Thai_Dat_Phong = 'da_nhan_phong'
        ")->fetchColumn();

        $scaleColSql = (function_exists('boDanhGiaHasScaleColumn') && boDanhGiaHasScaleColumn($db)) ? ', dg.Thang_Diem' : '';
        $rvRows = $db->query("
            SELECT dg.So_Diem{$scaleColSql}
            FROM DANHGIA dg
            LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
            WHERE dg.Ma_Khach_San IN ($idsSql)
              AND dg.Trang_Thai = 'active'
              AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
        ")->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rvRows)) {
            if (function_exists('boSummarizeHotelReviews')) {
                $rvSum = boSummarizeHotelReviews($rvRows);
                if (!empty($rvSum['has_reviews']) && (int)($rvSum['total_count'] ?? 0) > 0 && $rvSum['primary_score'] !== null) {
                    $haDash['review_count'] = (int)$rvSum['total_count'];
                    $haDash['avg_rating']   = round((float)$rvSum['primary_score'], 1);
                    $haDash['rating_scale'] = (int)($rvSum['primary_scale'] ?? 5);
                }
            } else {
                $scores = array_values(array_filter(array_map(static fn($r) => (float)($r['So_Diem'] ?? 0), $rvRows), static fn($v) => $v > 0.0));
                if (!empty($scores)) {
                    $haDash['review_count'] = count($scores);
                    $haDash['avg_rating']   = round(array_sum($scores) / count($scores), 1);
                    $haDash['rating_scale'] = (max($scores) > 5.0) ? 10 : 5;
                }
            }
        }

        // Unified, deduplicated, severity-tiered operational alerts across all domains (BC158)
        $haDashboardAlerts = haCollectDashboardAlerts($db, $haScopeIds, $haSelectedHotelId);

        // Urgent work queue counts (date-change requests, stay extensions, unread customer messages)
        try {
            $haDash['date_changes_pending'] = (int)$db->query("
                SELECT COUNT(*) FROM YEU_CAU_DOI_NGAY yc
                JOIN DATPHONG dp ON dp.Ma_Dat_Phong = yc.Ma_Dat_Phong
                WHERE dp.Ma_Khach_San IN ($idsSql) AND yc.Trang_Thai = 'cho_duyet'
            ")->fetchColumn();
        } catch (Throwable $e) {
            $haDash['date_changes_pending'] = 0;
        }
        try {
            $haDash['extensions_pending'] = (int)$db->query("
                SELECT COUNT(*) FROM YEU_CAU_GIA_HAN yc
                JOIN DATPHONG dp ON dp.Ma_Dat_Phong = yc.Ma_Dat_Phong
                WHERE dp.Ma_Khach_San IN ($idsSql) AND yc.Trang_Thai IN ('cho_duyet', 'da_duyet')
            ")->fetchColumn();
        } catch (Throwable $e) {
            $haDash['extensions_pending'] = 0;
        }
        try {
            $haDash['messages_unread'] = (int)$db->query("
                SELECT COUNT(*) FROM TINNHAN_KHACHSAN
                WHERE Ma_Khach_San IN ($idsSql) AND Vai_Tro_Gui = 'customer' AND Da_Doc = 0
            ")->fetchColumn();
        } catch (Throwable $e) {
            $haDash['messages_unread'] = 0;
        }

        // Front desk upcoming arrivals / in-house preview (matches CICO: excludes past-stay confirmed bookings; aggregated for multi-room)
        $haDash['upcoming_frontdesk'] = $db->query("
            SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San, dp.Ten_Nguoi_Lien_He,
                   dp.So_Dien_Thoai_Lien_He, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
                   dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Tong_Tien,
                   ks.Ten_Khach_San,
                   (SELECT GROUP_CONCAT(CONCAT(lp2.Ten_Loai_Phong, ' ×', dpp2.So_Luong_Phong) ORDER BY dpp2.Ma_Loai_Phong ASC SEPARATOR ', ')
                    FROM DATPHONG_PHONG dpp2
                    JOIN LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = dpp2.Ma_Loai_Phong
                    WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
                   (SELECT COALESCE(SUM(dpp3.So_Luong_Phong), 0)
                    FROM DATPHONG_PHONG dpp3
                    WHERE dpp3.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
                   (SELECT COUNT(*)
                    FROM DATPHONG_PHONG dpp4
                    WHERE dpp4.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Type_Count
            FROM DATPHONG dp
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ($idsSql)
              AND (
                  dp.Trang_Thai_Dat_Phong = 'da_nhan_phong'
                  OR (dp.Trang_Thai_Dat_Phong = 'da_xac_nhan' AND DATE(dp.Ngay_Tra_Phong) >= CURDATE())
              )
            ORDER BY FIELD(dp.Trang_Thai_Dat_Phong, 'da_nhan_phong', 'da_xac_nhan'), dp.Ngay_Nhan_Phong ASC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Real time-series buckets for Chart.js (day | week | month | year), refund-netted
        $buckets = [];
        if ($haPeriod === 'day') {
            for ($i = 13; $i >= 0; $i--) {
                $k = date('Y-m-d', strtotime("-$i days"));
                $buckets[$k] = ['label' => date('d/m', strtotime($k)), 'rev' => 0.0, 'bk' => 0];
            }
            $sFrom = date('Y-m-d', strtotime('-13 days'));
            $stB = $db->query("SELECT DATE(Ngay_Tao) AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) AND DATE(Ngay_Tao) >= '$sFrom' GROUP BY DATE(Ngay_Tao)");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '$sFrom' GROUP BY DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao))");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '$sFrom' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
            }
        } elseif ($haPeriod === 'week') {
            for ($i = 7; $i >= 0; $i--) {
                $ts = strtotime("-$i weeks");
                $k  = date('o-W', $ts);
                $buckets[$k] = ['label' => 'Tuần ' . date('W', $ts), 'rev' => 0.0, 'bk' => 0];
            }
            $sFrom = date('Y-m-d', strtotime('-56 days'));
            $stB = $db->query("SELECT DATE_FORMAT(Ngay_Tao, '%x-%v') AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) AND DATE(Ngay_Tao) >= '$sFrom' GROUP BY k");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT DATE_FORMAT(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao), '%x-%v') AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '$sFrom' GROUP BY k");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau), '%x-%v') AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '$sFrom' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
            }
        } elseif ($haPeriod === 'year') {
            $curY = (int)date('Y');
            for ($y = $curY - 3; $y <= $curY; $y++) {
                $buckets[(string)$y] = ['label' => 'Năm ' . $y, 'rev' => 0.0, 'bk' => 0];
            }
            $stB = $db->query("SELECT YEAR(Ngay_Tao) AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) GROUP BY k");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ky = (string)$r['k'];
                if (isset($buckets[$ky])) $buckets[$ky]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT YEAR(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' GROUP BY k");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ky = (string)$r['k'];
                if (isset($buckets[$ky])) $buckets[$ky]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT YEAR(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ky = (string)$r['k'];
                if (isset($buckets[$ky])) $buckets[$ky]['rev'] = max(0.0, $buckets[$ky]['rev'] - (float)$r['s']);
            }
        } else {
            for ($i = 11; $i >= 0; $i--) {
                $ts = strtotime(date('Y-m-01') . " -$i months");
                $k  = date('Y-m', $ts);
                $buckets[$k] = ['label' => date('m/Y', $ts), 'rev' => 0.0, 'bk' => 0];
            }
            $sFrom = date('Y-m-01', strtotime('-11 months'));
            $stB = $db->query("SELECT DATE_FORMAT(Ngay_Tao, '%Y-%m') AS k, COUNT(*) AS c FROM DATPHONG WHERE Ma_Khach_San IN ($idsSql) AND DATE(Ngay_Tao) >= '$sFrom' GROUP BY k");
            foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['bk'] = (int)$r['c'];
            }
            $stR = $db->query("SELECT DATE_FORMAT(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao), '%Y-%m') AS k, COALESCE(SUM(tt.So_Tien),0) AS s FROM THANHTOAN tt JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND tt.Trang_Thai = 'thanh_cong' AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= '$sFrom' GROUP BY k");
            foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = (float)$r['s'];
            }
            $stRef = $db->query("SELECT DATE_FORMAT(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau), '%Y-%m') AS k, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te),0) AS s FROM HOANTIEN ht JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong WHERE dp.Ma_Khach_San IN ($idsSql) AND ht.Trang_Thai = 'da_hoan_tien' AND DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= '$sFrom' GROUP BY k");
            foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($buckets[$r['k']])) $buckets[$r['k']]['rev'] = max(0.0, $buckets[$r['k']]['rev'] - (float)$r['s']);
            }
        }

        foreach ($buckets as $b) {
            $haDash['chart_labels'][]   = $b['label'];
            $haDash['chart_revenue'][]  = $b['rev'];
            $haDash['chart_bookings'][] = $b['bk'];
        }
    } catch (Throwable $e) {
        // Keep safe empty defaults
    }
}

$haDashboardAlerts = $haDashboardAlerts ?? [];
$haHeroTitle = $haSelectedHotel
    ? (string)$haSelectedHotel['Ten_Khach_San']
    : (!empty($haManaged) ? (string)$haManaged[0]['Ten_Khach_San'] : 'Bảng điều khiển khách sạn');
$haHeroCover = $haSelectedHotel ? ($haCoverMap[(int)$haSelectedHotel['Ma_Khach_San']] ?? null) : null;
$haOpsAlertsClean = array_values(array_filter($haDashboardAlerts, static function ($al) {
    $sc = strtolower((string)($al['scope'] ?? $al['alert_scope'] ?? 'operational'));
    $cat = strtolower((string)($al['category'] ?? ''));
    $key = strtolower((string)($al['key'] ?? ''));
    if ($sc !== 'operational') {
        return false;
    }
    if (in_array($cat, ['commission', 'contract', 'commercial', 'hoa hồng', 'hợp đồng'], true)) {
        return false;
    }
    if (str_contains($key, 'commission') || str_contains($key, 'contract') || str_contains($key, 'hoa_hong') || str_contains($key, 'hop_dong')) {
        return false;
    }
    return true;
}));
?>
<style>
.ha-hero-pro {
    background: linear-gradient(135deg, #0057b8 0%, #0284c7 58%, #0ea5e9 100%);
    border-radius: 16px;
    padding: 20px 24px;
    color: #fff;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    box-shadow: 0 10px 28px -10px rgba(0, 87, 184, 0.42);
    margin-bottom: 18px;
}
.ha-hero-pro-left {
    display: flex;
    align-items: center;
    gap: 16px;
    min-width: 0;
}
.ha-hero-thumb {
    width: 66px;
    height: 66px;
    border-radius: 14px;
    overflow: hidden;
    flex-shrink: 0;
    background: rgba(255, 255, 255, 0.16);
    border: 2px solid rgba(255, 255, 255, 0.35);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 26px;
    color: #fff;
}
.ha-hero-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.ha-hero-pro h1 {
    margin: 2px 0 4px;
    font-size: 21px;
    font-weight: 800;
    color: #fff;
    line-height: 1.25;
}
.ha-hero-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    font-size: 12.6px;
    color: rgba(255, 255, 255, 0.9);
}
.ha-hero-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    background: rgba(255, 255, 255, 0.18);
    color: #fff;
}
.ha-hero-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}
.ha-btn-hero-white {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 9px 15px;
    border-radius: 10px;
    background: #fff;
    color: #0057b8;
    font-weight: 700;
    font-size: 13px;
    text-decoration: none;
    border: none;
    cursor: pointer;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12);
    transition: transform .15s, box-shadow .15s;
}
.ha-btn-hero-white:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(0,0,0,0.16); color: #004494; }
.ha-btn-hero-glass {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 9px 14px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.16);
    color: #fff;
    font-weight: 600;
    font-size: 13px;
    text-decoration: none;
    border: 1px solid rgba(255, 255, 255, 0.32);
    cursor: pointer;
    transition: background .15s;
}
.ha-btn-hero-glass:hover { background: rgba(255, 255, 255, 0.26); color: #fff; }

.ha-kpi-pro-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 16px;
}
@media (max-width: 1024px) { .ha-kpi-pro-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px) { .ha-kpi-pro-grid { grid-template-columns: 1fr; } }
.ha-kpi-pro {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 16px 18px;
    text-decoration: none;
    color: inherit;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    transition: transform .15s, box-shadow .15s, border-color .15s;
}
.ha-kpi-pro:hover {
    transform: translateY(-2px);
    box-shadow: 0 10px 22px -12px rgba(15, 23, 42, 0.18);
    border-color: #cbd5e1;
}
.ha-kpi-pro-lbl { font-size: 12.2px; font-weight: 600; color: #64748b; margin-bottom: 6px; }
.ha-kpi-pro-val { font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1.2; }
.ha-kpi-pro-sub { font-size: 11.8px; color: #64748b; margin-top: 6px; }
.ha-kpi-pro-ico {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    flex-shrink: 0;
}
.ha-ico-emerald { background: #ecfdf5; color: #059669; }
.ha-ico-amber   { background: #fffbeb; color: #d97706; }
.ha-ico-sky     { background: #eff6ff; color: #0284c7; }
.ha-ico-violet  { background: #f5f3ff; color: #7c3aed; }

.ha-alert-slim-list { display: flex; flex-direction: column; gap: 8px; margin-bottom: 16px; }
.ha-alert-slim {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 11px 16px;
    border-radius: 12px;
    background: #fffbeb;
    border: 1px solid #fde68a;
    color: #92400e;
    font-size: 13px;
}
.ha-alert-slim-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
.ha-alert-slim-left i { color: #d97706; font-size: 16px; flex-shrink: 0; }
</style>

<div class="ha-page">
    <?php if (!empty($haAutoSyncMessage)): ?>
    <div class="ha-alert ha-alert--success" style="margin-bottom:14px">
        <i class="fa-solid fa-circle-check"></i>
        <span><?= e($haAutoSyncMessage) ?></span>
    </div>
    <?php endif; ?>
    <?php if (!empty($haAutoSyncError)): ?>
    <div class="ha-alert ha-alert--error" style="margin-bottom:14px">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= e($haAutoSyncError) ?></span>
    </div>
    <?php endif; ?>
    <?php if (empty($haManaged)): ?>
    <?= haRenderAlertBanner([
        'key'      => 'scope.no_assigned_hotels',
        'severity' => 'action',
        'category' => 'scope',
        'title'    => 'Tài khoản chưa được phân công khách sạn quản lý',
        'cause'    => 'Tài khoản Quản trị khách sạn của bạn hiện chưa có cơ sở lưu trú nào được Admin Tổng phân công. Vui lòng liên hệ Quản trị viên BookingOne để được cấp phạm vi quản lý.',
    ]) ?>
    <?php endif; ?>

    <!-- ═══ HERO BANNER HIỆN ĐẠI THEO 1 KHÁCH SẠN CỤ THỂ ═══ -->
    <section class="ha-hero-pro">
        <div class="ha-hero-pro-left">
            <div class="ha-hero-thumb">
                <?php if (!empty($haHeroCover['has_real_image'])): ?>
                    <img src="<?= e($haHeroCover['url']) ?>" alt="<?= e($haHeroTitle) ?>">
                <?php else: ?>
                    <i class="fa-solid fa-hotel"></i>
                <?php endif; ?>
            </div>
            <div style="min-width:0">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:2px">
                    <span class="ha-hero-pill"><i class="fa-solid fa-circle-check" style="color:#86efac"></i> Đang hoạt động</span>
                    <span style="font-size:12px;color:rgba(255,255,255,0.85)"><i class="fa-regular fa-calendar"></i> Hôm nay, <?= date('d/m/Y') ?></span>
                </div>
                <h1><?= e($haHeroTitle) ?></h1>
                <div class="ha-hero-meta">
                    <?php if ($haSelectedHotel): ?>
                        <span><i class="fa-solid fa-location-dot"></i> <?= e((string)($haSelectedHotel['Ten_Tinh_Thanh'] ?? 'Việt Nam')) ?></span>
                        <span>·</span>
                        <span><i class="fa-solid fa-bed"></i> <?= (int)$haDash['room_types_total'] ?> loại phòng</span>
                        <span>·</span>
                        <span><i class="fa-solid fa-door-open"></i> Còn <?= number_format($haDash['avail_rooms_today']) ?> phòng trống hôm nay</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="ha-hero-actions">
            <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-btn-hero-white">
                <i class="fa-solid fa-bell-concierge"></i> Check-in / Check-out
            </a>
            <a href="<?= BASE_URL ?>admin/dat-phong/<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-btn-hero-glass">
                <i class="fa-solid fa-calendar-check"></i> Quản lý booking
            </a>
            <?php if (!empty($haManaged)): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" style="display:inline;margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="ha_auto_ops_sync">
                <button type="submit" class="ha-btn-hero-glass" title="Tự động giải phóng giữ chỗ quá hạn, đồng bộ phòng bảo trì và bổ sung tồn phòng 30 ngày tới">
                    <i class="fa-solid fa-wand-magic-sparkles"></i> Đồng bộ tự động
                </button>
            </form>
            <?php endif; ?>
        </div>
    </section>

    <!-- ═══ 4 THẺ KPI HIỆN ĐẠI (BẤM ĐỂ MỞ NHANH TỪNG NGHIỆP VỤ) ═══ -->
    <section class="ha-kpi-pro-grid">
        <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-kpi-pro">
            <div>
                <div class="ha-kpi-pro-lbl">Thực thu tháng <?= date('m/Y') ?></div>
                <div class="ha-kpi-pro-val"><?= formatPrice($kpi['month_revenue_net']) ?></div>
                <div class="ha-kpi-pro-sub">Lũy kế: <?= formatPrice($kpi['all_time_revenue_net']) ?></div>
            </div>
            <div class="ha-kpi-pro-ico ha-ico-emerald"><i class="fa-solid fa-wallet"></i></div>
        </a>

        <a href="<?= BASE_URL ?>admin/dat-phong/?status=cho_xac_nhan<?= $haSelectedHotelId > 0 ? '&hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-kpi-pro" style="<?= (int)$kpi['bookings_pending'] > 0 ? 'border-color:#fcd34d;background:#fffdf5' : '' ?>">
            <div>
                <div class="ha-kpi-pro-lbl">Booking chờ xác nhận</div>
                <div class="ha-kpi-pro-val" style="<?= (int)$kpi['bookings_pending'] > 0 ? 'color:#d97706' : '' ?>"><?= number_format($kpi['bookings_pending']) ?></div>
                <div class="ha-kpi-pro-sub">Tổng đơn: <?= number_format($kpi['bookings_total']) ?> đơn</div>
            </div>
            <div class="ha-kpi-pro-ico ha-ico-amber"><i class="fa-solid fa-clock"></i></div>
        </a>

        <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-kpi-pro">
            <div>
                <div class="ha-kpi-pro-lbl">Nhận / Trả hôm nay</div>
                <div class="ha-kpi-pro-val"><?= number_format($kpi['checkin_today']) ?> / <?= number_format($haDash['checkout_today']) ?></div>
                <div class="ha-kpi-pro-sub">Đang lưu trú: <?= number_format($haDash['in_house_now']) ?> phòng</div>
            </div>
            <div class="ha-kpi-pro-ico ha-ico-sky"><i class="fa-solid fa-bell-concierge"></i></div>
        </a>

        <a href="<?= BASE_URL ?>admin/ton-phong/<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-kpi-pro">
            <div>
                <div class="ha-kpi-pro-lbl">Phòng trống &amp; Đánh giá</div>
                <div class="ha-kpi-pro-val"><?= number_format($haDash['avail_rooms_today']) ?> phòng</div>
                <div class="ha-kpi-pro-sub">
                    <?= ($haDash['review_count'] > 0 && $haDash['avg_rating'] !== null) ? ('★ ' . number_format((float)$haDash['avg_rating'], 1) . '/10 (' . $haDash['review_count'] . ' đánh giá)') : ($haDash['room_types_total'] . ' loại phòng') ?>
                </div>
            </div>
            <div class="ha-kpi-pro-ico ha-ico-violet"><i class="fa-solid fa-bed"></i></div>
        </a>
    </section>

    <!-- ═══ VIỆC CẦN XỬ LÝ GỌN NHẸ (CHỈ HIỆN KHI CÓ VIỆC THỰC SỰ) ═══ -->
    <?php
    $haScopeQs = $haSelectedHotelId > 0 ? ('&hotel_id=' . $haSelectedHotelId) : '';
    $haActionItems = [
        ['label' => 'Đơn chờ xác nhận', 'count' => (int)$kpi['bookings_pending'], 'icon' => 'fa-clock', 'url' => BASE_URL . 'admin/dat-phong/?status=cho_xac_nhan' . $haScopeQs],
        ['label' => 'Check-in hôm nay', 'count' => (int)$kpi['checkin_today'], 'icon' => 'fa-bell-concierge', 'url' => BASE_URL . 'admin/dat-phong/check-in-out.php' . ($haSelectedHotelId > 0 ? ('?hotel_id=' . $haSelectedHotelId) : '')],
        ['label' => 'Yêu cầu đổi ngày', 'count' => (int)$haDash['date_changes_pending'], 'icon' => 'fa-calendar-days', 'url' => BASE_URL . 'admin/dat-phong/' . ($haSelectedHotelId > 0 ? ('?hotel_id=' . $haSelectedHotelId) : '') . '#haRescheduleQueue'],
        ['label' => 'Yêu cầu gia hạn', 'count' => (int)$haDash['extensions_pending'], 'icon' => 'fa-calendar-plus', 'url' => BASE_URL . 'admin/dat-phong/' . ($haSelectedHotelId > 0 ? ('?hotel_id=' . $haSelectedHotelId) : '') . '#haExtensionQueue'],
        ['label' => 'Tin nhắn chưa đọc', 'count' => (int)$haDash['messages_unread'], 'icon' => 'fa-comments', 'url' => BASE_URL . 'admin/tin-nhan/'],
    ];
    $haUrgentOnly = array_values(array_filter($haActionItems, static fn($it) => (int)$it['count'] > 0));
    ?>
    <?php if (!empty($haUrgentOnly)): ?>
    <section class="ha-card ha-card--tight" style="margin-bottom:14px">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="font-size:12.5px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:.04em">
                <i class="fa-solid fa-bolt" style="color:#f59e0b;margin-right:6px"></i>Cần xử lý ngay
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <?php foreach ($haUrgentOnly as $_ai): ?>
                <a href="<?= e($_ai['url']) ?>" style="display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border-radius:8px;text-decoration:none;font-size:12.5px;font-weight:600;border:1px solid #fde68a;background:#fffbeb;color:#92400e">
                    <i class="fa-solid <?= e($_ai['icon']) ?>" style="font-size:12px;color:#d97706"></i>
                    <span><?= e($_ai['label']) ?></span>
                    <span class="ha-badge ha-badge--amber" style="padding:1px 7px;font-size:11px"><?= number_format($_ai['count']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ═══ LƯU Ý VẬN HÀNH 1 DÒNG GỌN GÀNG (BỎ HẲN CẢNH BÁO KỸ THUẬT DÀI DÒNG) ═══ -->
    <?php if (!empty($haOpsAlertsClean)): ?>
    <div class="ha-alert-slim-list">
        <?php foreach (array_slice($haOpsAlertsClean, 0, 3) as $_oa): ?>
        <div class="ha-alert-slim">
            <div class="ha-alert-slim-left">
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

    <!-- ═══ KHU VỰC LỄ TÂN ƯU TIÊN HÀNG ĐẦU: ĐƠN CHỜ DUYỆT & KHÁCH LƯU TRÚ ═══ -->
    <div class="ha-grid-2" style="margin-bottom:16px">
        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-bell" style="color:#f59e0b;margin-right:6px"></i>Đơn đặt phòng cần xác nhận (<?= (int)$kpi['bookings_pending'] ?>)</h2>
                    <p class="ha-card-sub">Bấm Duyệt nhanh để tự sinh mã xác nhận ngay.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/dat-phong/?status=cho_xac_nhan<?= $haSelectedHotelId > 0 ? '&hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue">Xem tất cả</a>
            </div>
            <?php if (empty($haPendingRows)): ?>
            <div class="ha-empty" style="padding:20px 12px">
                <i class="fa-solid fa-circle-check" style="color:#10b981;font-size:26px"></i>
                <div style="font-size:13px;color:#475569">Tất cả đơn đặt phòng đã được xác nhận.</div>
            </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table ha-table--compact">
                    <thead>
                        <tr>
                            <th>Đơn đặt phòng</th>
                            <th>Lưu trú</th>
                            <th class="adm-money">Tổng tiền</th>
                            <th style="text-align:right">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($haPendingRows as $pr): ?>
                        <tr>
                            <td style="min-width:0">
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$pr['Ma_Dat_Phong'] ?>" style="font-weight:800;color:#0284c7;text-decoration:none;font-size:12.5px;display:block;white-space:nowrap"><?= e((string)$pr['Ma_Don_Dat_Phong']) ?></a>
                                <?php if (!empty($pr['Trang_Thai_Thanh_Toan'])): ?>
                                <div style="margin-top:3px"><?= haRenderPaymentStatusBadge((string)$pr['Trang_Thai_Thanh_Toan']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;font-size:12px;line-height:1.35">
                                <div><?= e(haFormatDate((string)$pr['Ngay_Nhan_Phong'])) ?></div>
                                <div style="color:#64748b">→ <?= e(haFormatDate((string)$pr['Ngay_Tra_Phong'])) ?></div>
                            </td>
                            <td class="adm-money" style="font-size:12.2px;font-weight:700"><?= formatPrice((float)$pr['Tong_Tien']) ?></td>
                            <td style="text-align:right;white-space:nowrap">
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" style="display:inline;margin-right:4px">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="transition_status">
                                    <input type="hidden" name="booking_id" value="<?= (int)$pr['Ma_Dat_Phong'] ?>">
                                    <input type="hidden" name="target_status" value="da_xac_nhan">
                                    <input type="hidden" name="ma_xac_nhan_khach_san" value="<?= e('BO-KS' . (int)$pr['Ma_Khach_San'] . '-' . (int)$pr['Ma_Dat_Phong']) ?>">
                                    <input type="hidden" name="ghi_chu_xac_nhan" value="Xác nhận nhanh từ Bảng điều khiển">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" style="padding:5px 10px;font-size:11.6px">
                                        <i class="fa-solid fa-check"></i> Duyệt nhanh
                                    </button>
                                </form>
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$pr['Ma_Dat_Phong'] ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue" style="padding:5px 9px;font-size:11.6px">Xem</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-bell-concierge" style="color:#0284c7;margin-right:6px"></i>Khách sắp nhận / đang lưu trú</h2>
                    <p class="ha-card-sub">Theo dõi khách lưu trú và thực hiện Check-in / Check-out nhanh.</p>
                </div>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php<?= $haSelectedHotelId > 0 ? '?hotel_id=' . $haSelectedHotelId : '' ?>" class="ha-btn ha-btn--sm ha-btn--outline">Mở Lễ tân</a>
            </div>
            <?php if (empty($haDash['upcoming_frontdesk'])): ?>
            <div class="ha-empty" style="padding:20px 12px">
                <i class="fa-solid fa-bed" style="font-size:26px;color:#94a3b8"></i>
                <div style="font-size:13px;color:#475569">Hiện chưa có khách đang lưu trú hoặc sắp nhận phòng.</div>
            </div>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table ha-table--compact">
                    <thead>
                        <tr>
                            <th>Khách / Mã đơn</th>
                            <th>Hạng phòng</th>
                            <th>Ngày ở</th>
                            <th>Trạng thái</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($haDash['upcoming_frontdesk'] as $uf): ?>
                        <tr>
                            <td>
                                <strong style="font-size:12.4px"><?= e((string)$uf['Ten_Nguoi_Lien_He']) ?></strong>
                                <div style="font-size:11px;color:#0284c7;font-weight:700;white-space:nowrap"><?= e((string)$uf['Ma_Don_Dat_Phong']) ?></div>
                            </td>
                            <td>
                                <?php
                                $ufRoomSum = trim((string)($uf['Room_Summary'] ?? ''));
                                $ufTotalRm = max(1, (int)($uf['Total_Rooms'] ?? 1));
                                ?>
                                <div style="font-size:12px;font-weight:600;color:#334155">
                                    <?= $ufRoomSum !== '' ? e($ufRoomSum) : ('Hạng phòng ×' . $ufTotalRm) ?>
                                </div>
                            </td>
                            <td style="white-space:nowrap;font-size:11.8px;line-height:1.35">
                                <div><?= e(haFormatDate((string)$uf['Ngay_Nhan_Phong'])) ?></div>
                                <div style="color:#64748b">→ <?= e(haFormatDate((string)$uf['Ngay_Tra_Phong'])) ?></div>
                            </td>
                            <td style="white-space:nowrap">
                                <?= haRenderBookingStatusBadge((string)$uf['Trang_Thai_Dat_Phong']) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- ═══ BIỂU ĐỒ DOANH THU & LƯỢT ĐẶT PHÒNG ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-chart-line" style="color:#0284c7;margin-right:6px"></i>Doanh thu thực thu &amp; số booking</h2>
                <p class="ha-card-sub">Thống kê riêng cho <?= e($haHeroTitle) ?> (đã trừ hoàn tiền).</p>
            </div>
            <div class="ha-seg-group" role="tablist" aria-label="Chọn chu kỳ biểu đồ">
                <?php foreach (['day' => 'Ngày', 'week' => 'Tuần', 'month' => 'Tháng', 'year' => 'Năm'] as $pk => $pl): ?>
                <a href="<?= BASE_URL ?>admin/?period=<?= $pk ?>" class="ha-seg-btn <?= $haPeriod === $pk ? 'is-active' : '' ?>"><?= e($pl) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <div style="height:245px;position:relative">
            <canvas id="haDashComboChart"></canvas>
        </div>
        <?php
        $haChartRevMax = !empty($haDash['chart_revenue']) ? max($haDash['chart_revenue']) : 0.0;
        $haChartBkMax  = !empty($haDash['chart_bookings']) ? max($haDash['chart_bookings']) : 0;
        if ((float)$haChartRevMax <= 0.0 && (int)$haChartBkMax <= 0):
        ?>
        <div style="margin-top:8px;font-size:12px;color:#64748b;text-align:center">
            <i class="fa-solid fa-circle-info" style="color:#64748b;margin-right:4px"></i>Chưa có doanh thu phát sinh trong chu kỳ đã chọn.
        </div>
        <?php endif; ?>
    </section>
</div>

<script src="<?= BASE_URL ?>assets/js/vendor/chart.umd.min.js"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    if (typeof Chart === 'undefined') return;
    var el = document.getElementById('haDashComboChart');
    if (!el) return;
    var labels   = <?= json_encode($haDash['chart_labels'], JSON_UNESCAPED_UNICODE) ?>;
    var revData  = <?= json_encode(array_map('round', $haDash['chart_revenue'])) ?>;
    var bkData   = <?= json_encode(array_map('intval', $haDash['chart_bookings'])) ?>;
    var maxRev   = Math.max.apply(null, revData.map(function (v) { return Number(v) || 0; }).concat([0]));
    var maxBk    = Math.max.apply(null, bkData.map(function (v) { return Number(v) || 0; }).concat([0]));

    var yRevScale = {
        type: 'linear',
        position: 'left',
        beginAtZero: true,
        ticks: {
            precision: 0,
            callback: function (v) { return Math.round(Number(v) || 0).toLocaleString('vi-VN') + ' đ'; }
        },
        grid: { color: '#f1f5f9' }
    };
    if (maxRev <= 0) {
        yRevScale.suggestedMax = 1000000;
        yRevScale.ticks.stepSize = 250000;
    }

    var yBkScale = {
        type: 'linear',
        position: 'right',
        beginAtZero: true,
        ticks: { precision: 0 },
        grid: { drawOnChartArea: false }
    };
    if (maxBk <= 0) {
        yBkScale.suggestedMax = 5;
        yBkScale.ticks.stepSize = 1;
    }

    var dashChart = new Chart(el, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    type: 'line',
                    label: 'Doanh thu thực thu (₫)',
                    data: revData,
                    yAxisID: 'yRev',
                    borderColor: '#0064D2',
                    backgroundColor: 'rgba(0, 100, 210, 0.10)',
                    fill: true,
                    tension: 0.35,
                    borderWidth: 2.5,
                    pointRadius: 3.5,
                    pointBackgroundColor: '#0064D2'
                },
                {
                    type: 'bar',
                    label: 'Số booking',
                    data: bkData,
                    yAxisID: 'yBk',
                    backgroundColor: 'rgba(100, 116, 139, 0.45)',
                    hoverBackgroundColor: 'rgba(100, 116, 139, 0.65)',
                    borderRadius: 6,
                    maxBarThickness: 36
                }
            ]
        },
        options: {
            animation: false,
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'bottom' },
                tooltip: {
                    callbacks: {
                        label: function (ctx) {
                            if (ctx.dataset.yAxisID === 'yRev') {
                                return ctx.dataset.label + ': ' + Math.round(Number(ctx.parsed.y) || 0).toLocaleString('vi-VN') + ' ₫';
                            }
                            return ctx.dataset.label + ': ' + Math.round(Number(ctx.parsed.y) || 0) + ' đơn';
                        }
                    }
                }
            },
            scales: {
                yRev: yRevScale,
                yBk: yBkScale
            }
        }
    });
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () { dashChart.resize(); });
    }
})();
</script>
