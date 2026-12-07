<?php
/**
 * admin/dashboard/phan-loai-du-lieu.php
 * [BC159 / BC165] Phân loại & Đối chiếu Nguồn Dữ liệu Giao dịch (Admin Tổng).
 *
 * BC165 Reconciliation Upgrade:
 *   - Uses canonical 6-scope SQL builders from includes/data-scope-functions.php
 *     so the 4-way disjoint partition (commercial_verified + sandbox + internal_thesis + historical_demo === all)
 *     and operational subset (internal_thesis + sandbox + commercial_verified) match Dashboard/Reports/API 100%.
 *   - Explicitly separates Application-Layer Canonical Scope vs Physical DB Provenance tags
 *     (Moi_Truong_Du_Lieu / Nguon_Du_Lieu_Giao_Dich / Trang_Thai_Xac_Minh_Du_Lieu).
 *   - Supports canonical environments in manual audited reclassification while blocking promotion of
 *     hidden/demo/R73-DEMO records to commercial_verified.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/data-scope-functions.php';
require_once __DIR__ . '/../../includes/capacity-fit-functions.php';
if (is_file(__DIR__ . '/../../includes/image-governance-functions.php')) {
    require_once __DIR__ . '/../../includes/image-governance-functions.php';
}

requireAdminStrict();

$db  = (new Database())->getConnection();
$ok  = '';
$err = '';

$allowedManualEnvs = ['production', 'internal_thesis', 'sandbox', 'staging', 'test', 'simulation', 'historical_demo'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $err = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $id     = (int)($_POST['booking_id'] ?? 0);
        $source = trim((string)($_POST['source'] ?? ''));
        $env    = strtolower(trim((string)($_POST['environment'] ?? '')));
        $status = strtolower(trim((string)($_POST['verify_status'] ?? '')));
        $ref    = trim((string)($_POST['reference'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));

        if ($id < 1 || !in_array($env, $allowedManualEnvs, true) || !in_array($status, ['chua_xac_minh', 'da_xac_minh', 'tu_choi'], true) || $source === '' || $reason === '') {
            http_response_code(400);
            $err = 'Thiếu hoặc sai dữ liệu phân loại.';
        } elseif ($env === 'production' && $status === 'da_xac_minh' && $ref === '') {
            http_response_code(400);
            $err = 'Dữ liệu thương mại đã xác minh bắt buộc phải có mã tham chiếu hoặc bằng chứng đối chiếu.';
        } else {
            try {
                $db->beginTransaction();
                $q = $db->prepare('
                    SELECT dp.*, COALESCE(k.An_Danh_Muc_Chinh, 0) AS Hotel_An_Danh_Muc_Chinh, k.Trang_Thai AS Hotel_Trang_Thai
                    FROM DATPHONG dp
                    LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                    WHERE dp.Ma_Dat_Phong = ?
                    FOR UPDATE
                ');
                $q->execute([$id]);
                $old = $q->fetch(PDO::FETCH_ASSOC);
                if (!$old) {
                    throw new RuntimeException('Không tìm thấy đơn đặt phòng #' . $id . '.');
                }

                $isHiddenOrDemoOrder = ((int)($old['Hotel_An_Danh_Muc_Chinh'] ?? 0) === 1)
                    || str_starts_with(strtoupper((string)($old['Ma_Don_Dat_Phong'] ?? '')), 'R73-DEMO-');
                if ($env === 'production' && $status === 'da_xac_minh' && $isHiddenOrDemoOrder) {
                    throw new RuntimeException('Không được phép nâng đơn thuộc khách sạn mẫu ẩn hoặc R73-DEMO thành dữ liệu thương mại xác minh.');
                }

                $up = $db->prepare("
                    UPDATE DATPHONG
                    SET Nguon_Du_Lieu_Giao_Dich = ?,
                        Moi_Truong_Du_Lieu = ?,
                        Trang_Thai_Xac_Minh_Du_Lieu = ?,
                        Ma_Tham_Chieu_Xac_Minh = ?,
                        Ngay_Xac_Minh_Du_Lieu = ?,
                        Nguoi_Xac_Minh_Du_Lieu = ?
                    WHERE Ma_Dat_Phong = ?
                ");
                $up->execute([
                    $source,
                    $env,
                    $status,
                    $ref !== '' ? $ref : null,
                    $status === 'da_xac_minh' ? date('Y-m-d H:i:s') : null,
                    currentUserId(),
                    $id,
                ]);
                foreach (['THANHTOAN' => 'Ma_Thanh_Toan', 'HOANTIEN' => 'Ma_Hoan_Tien'] as $table => $pk) {
                    $stChild = $db->prepare('SELECT ' . $pk . ' FROM ' . $table . ' WHERE Ma_Dat_Phong = ? FOR UPDATE');
                    $stChild->execute([$id]);
                    $rows = $stChild->fetchAll(PDO::FETCH_ASSOC);
                    $u = $db->prepare('UPDATE ' . $table . ' SET Nguon_Du_Lieu_Giao_Dich = ?, Moi_Truong_Du_Lieu = ?, Trang_Thai_Xac_Minh_Du_Lieu = ?, Ma_Tham_Chieu_Xac_Minh = ?, Ngay_Xac_Minh_Du_Lieu = ?, Nguoi_Xac_Minh_Du_Lieu = ? WHERE ' . $pk . ' = ?');
                    foreach ($rows as $r) {
                        $u->execute([$source, $env, $status, $ref !== '' ? $ref : null, $status === 'da_xac_minh' ? date('Y-m-d H:i:s') : null, currentUserId(), $r[$pk]]);
                    }
                }
                $log = $db->prepare('
                    INSERT INTO LICH_SU_PHAN_LOAI_DU_LIEU
                        (Loai_Doi_Tuong, Ma_Doi_Tuong, Nguon_Cu, Nguon_Moi, Moi_Truong_Cu, Moi_Truong_Moi, Trang_Thai_Cu, Trang_Thai_Moi, Ly_Do, Nguoi_Thuc_Hien)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ');
                $log->execute([
                    'datphong',
                    $id,
                    $old['Nguon_Du_Lieu_Giao_Dich'],
                    $source,
                    $old['Moi_Truong_Du_Lieu'],
                    $env,
                    $old['Trang_Thai_Xac_Minh_Du_Lieu'],
                    $status,
                    $reason,
                    currentUserId(),
                ]);
                $db->commit();
                $ok = 'Đã cập nhật phân loại nguồn dữ liệu cho đơn #' . $id . ' và các bản ghi thanh toán/hoàn tiền liên quan.';
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                http_response_code(400);
                $err = 'Không thể phân loại dữ liệu: ' . $e->getMessage();
            }
        }
    }
}

$totalBookingsAll = (int)$db->query('SELECT COUNT(*) FROM DATPHONG')->fetchColumn();
$scopeOptions     = boGetDataScopeOptions();

// [BC165] Table 1: Canonical 6-Scope Reconciliation (4-way disjoint partition + operational + all)
$canonicalScopeKeys = ['commercial_verified', 'sandbox', 'internal_thesis', 'historical_demo', 'operational', 'all'];
$canonicalRows      = [];
foreach ($canonicalScopeKeys as $scKey) {
    $dpWhere = boBuildBookingScopeWhere('dp', 'k', $scKey);
    $ttWhere = boBuildPaymentScopeWhere('tt', 'dp', 'k', $scKey);

    $bStat = $db->query("
        SELECT
            COUNT(*) AS so_don,
            COALESCE(SUM(dp.Trang_Thai_Dat_Phong != 'da_huy'), 0) AS so_don_hop_le,
            COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS so_don_huy,
            COALESCE(SUM(dp.Tong_Tien), 0) AS tong_gia_tri_don,
            COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS gmv_hop_le
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE {$dpWhere}
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $tStat = $db->query("
        SELECT
            COUNT(*) AS so_tx,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai = 'thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS thuc_thu
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE {$ttWhere}
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $canonicalRows[$scKey] = [
        'key'             => $scKey,
        'meta'            => $scopeOptions[$scKey],
        'so_don'          => (int)($bStat['so_don'] ?? 0),
        'so_don_hop_le'   => (int)($bStat['so_don_hop_le'] ?? 0),
        'so_don_huy'      => (int)($bStat['so_don_huy'] ?? 0),
        'tong_gia_tri'    => (float)($bStat['tong_gia_tri_don'] ?? 0.0),
        'gmv_hop_le'      => (float)($bStat['gmv_hop_le'] ?? 0.0),
        'so_tx'           => (int)($tStat['so_tx'] ?? 0),
        'thuc_thu'        => (float)($tStat['thuc_thu'] ?? 0.0),
        'is_summary_row'  => in_array($scKey, ['operational', 'all'], true),
    ];
}

$disjointSumOrders = $canonicalRows['commercial_verified']['so_don']
    + $canonicalRows['sandbox']['so_don']
    + $canonicalRows['internal_thesis']['so_don']
    + $canonicalRows['historical_demo']['so_don'];
$disjointExactMatch = ($disjointSumOrders === $canonicalRows['all']['so_don']);

// [BC165] Table 2: Physical DB Provenance Matrix (distinguishing physical DB tags vs inferred app scope)
$physicalBreakdown = $db->query("
    SELECT
        COALESCE(k.An_Danh_Muc_Chinh, 0) AS is_hidden_ks,
        CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN 'R73-DEMO' ELSE 'STANDARD' END AS code_group,
        dp.Moi_Truong_Du_Lieu AS raw_env,
        dp.Nguon_Du_Lieu_Giao_Dich AS raw_src,
        COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, 'chua_xac_minh') AS raw_verif,
        COUNT(*) AS so_don,
        COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS so_don_huy,
        COALESCE(SUM(dp.Tong_Tien), 0) AS tong_gia_tri_don,
        COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN dp.Tong_Tien ELSE 0 END), 0) AS gmv_hop_le,
        MIN(dp.Ma_Dat_Phong) AS min_id,
        MAX(dp.Ma_Dat_Phong) AS max_id
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    GROUP BY is_hidden_ks, code_group, raw_env, raw_src, raw_verif
    ORDER BY is_hidden_ks ASC, min_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$recentLogs = [];
try {
    $recentLogs = $db->query("
        SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM LICH_SU_PHAN_LOAI_DU_LIEU l
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Nguoi_Thuc_Hien
        ORDER BY l.Ngay_Thuc_Hien DESC, l.Ma_Lich_Su DESC
        LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $recentLogs = [];
}

// [BC176 Sections XVI–XVIII, XXVI] Live regional public catalog distribution, room/bed coverage & honest ML VNĐ readiness
$plRegionsOrder = ['TP. Hồ Chí Minh', 'Đà Nẵng', 'Hà Nội', 'Vũng Tàu', 'Đà Lạt', 'Bình Dương'];
$plRegionsMap   = array_fill_keys($plRegionsOrder, 0);
$plRegionsMap['Các khu vực khác'] = 0;
$plPublicTotal  = 0;
try {
    $rRows = $db->query("
        SELECT COALESCE(NULLIF(tt.Ten_Tinh_Thanh, ''), NULLIF(k.Khu_Vuc_Du_Lich, ''), 'Khác') AS Region_Name, COUNT(*) AS cnt
        FROM KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0 AND k.Trang_Thai IN ('active', 'reference')
        GROUP BY Region_Name
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rRows as $rr) {
        $rn = (string)$rr['Region_Name'];
        $rc = (int)$rr['cnt'];
        $plPublicTotal += $rc;
        if (isset($plRegionsMap[$rn])) {
            $plRegionsMap[$rn] += $rc;
        } else {
            $plRegionsMap['Các khu vực khác'] += $rc;
        }
    }
} catch (Throwable $e) {
}

$plRoomStats = [
    'total'                    => 0,
    'structured'               => 0,
    'bed_rows'                 => 0,
    'public_has_rooms'         => 0,
    'public_miss_rooms'        => 0,
    'public_exact_geo'         => 0,
    'public_est_geo'           => 0,
    'tracked_images'           => 0,
    'comm_images'              => 0,
    'active_non_real_images'   => 0,
    'room_lib_groups'          => 0,
    'room_lib_photos'          => 0,
    'pub_exact_covers'         => 0,
    'tinh_thanh_real_dest'     => 0,
    'tinh_thanh_non_null'      => 0,
    'tinh_thanh_ai_left'       => 0,
    'three_way_parity'         => false,
    'gov_version'              => defined('BO_IMG_GOV_POLICY_VERSION') ? BO_IMG_GOV_POLICY_VERSION : '2.4-bc178',
    'cap4_explicit_adult'      => 0,
    'cap4_conditional_pool'    => 0,
    'cap4_unknown_pool'        => 0,
    'cap4_anomalies'           => 0,
    'cap4_by_sale_status'      => [],
    'categories'               => [],
];
try {
    $plRoomStats['total']      = (int)$db->query('SELECT COUNT(*) FROM LOAI_PHONG')->fetchColumn();
    $plRoomStats['structured'] = (int)$db->query('SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong')->fetchColumn();
    $plRoomStats['bed_rows']   = (int)$db->query('SELECT COUNT(*) FROM loai_phong_giuong')->fetchColumn();
    $plComp = $db->query("
        SELECT
            COALESCE(SUM(EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)), 0) AS has_rooms,
            COALESCE(SUM(NOT EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)), 0) AS miss_rooms,
            COALESCE(SUM(COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1), 0) AS est_geo,
            COALESCE(SUM(COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0 AND k.Vi_Do IS NOT NULL AND k.Kinh_Do IS NOT NULL), 0) AS exact_geo
        FROM KHACHSAN k
        WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND k.Trang_Thai IN ('active', 'reference')
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $plRoomStats['public_has_rooms']  = (int)($plComp['has_rooms'] ?? 0);
    $plRoomStats['public_miss_rooms'] = (int)($plComp['miss_rooms'] ?? 0);
    $plRoomStats['public_exact_geo']  = (int)($plComp['exact_geo'] ?? 0);
    $plRoomStats['public_est_geo']    = (int)($plComp['est_geo'] ?? 0);

    // [BC178 Layer 8] Live 4-state capacity census across all LOAI_PHONG rows using unified boExtractRoomCapacityMeta()
    $allCapRows = $db->query('SELECT So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Trang_Thai_Mo_Ban FROM LOAI_PHONG')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($allCapRows as $cr) {
        $cm = boExtractRoomCapacityMeta($cr);
        $stMo = (string)($cr['Trang_Thai_Mo_Ban'] ?? 'tham_khao');
        if (!isset($plRoomStats['cap4_by_sale_status'][$stMo])) {
            $plRoomStats['cap4_by_sale_status'][$stMo] = ['explicit_adult' => 0, 'total_only' => 0, 'unknown' => 0, 'total' => 0];
        }
        $tier = (string)$cm['intrinsic_tier'];
        $plRoomStats['cap4_by_sale_status'][$stMo][$tier]++;
        $plRoomStats['cap4_by_sale_status'][$stMo]['total']++;
        if ($tier === 'explicit_adult') {
            $plRoomStats['cap4_explicit_adult']++;
            if ($cm['max_total'] !== null && $cm['max_total'] < $cm['max_adults']) {
                $plRoomStats['cap4_anomalies']++;
            }
        } elseif ($tier === 'total_only') {
            $plRoomStats['cap4_conditional_pool']++;
        } else {
            $plRoomStats['cap4_unknown_pool']++;
        }
    }

    if (function_exists('boGetImageGovernanceSummary')) {
        $plGov = boGetImageGovernanceSummary($db);
        $plRoomStats['gov_version']            = (string)($plGov['policy_version'] ?? $plRoomStats['gov_version']);
        $plRoomStats['tracked_images']         = (int)($plGov['total'] ?? 0);
        $plRoomStats['comm_images']            = (int)($plGov['commercial_verified'] ?? 0);
        $plRoomStats['active_non_real_images'] = (int)($plGov['forensic_active_prohibited_count'] ?? 0)
            + (int)($plGov['destination_audit']['ai_or_non_real_count'] ?? 0)
            + (int)($plGov['destination_audit']['cam_nang_non_real_count'] ?? 0);
        $plRoomStats['room_lib_groups']        = (int)($plGov['shared_room_library_groups_count'] ?? 0);
        $plRoomStats['room_lib_photos']        = (int)($plGov['shared_room_library_assets_count'] ?? 0);
        $plRoomStats['pub_exact_covers']       = (int)($plGov['public_exact_property_covers'] ?? 0);
        $plRoomStats['tinh_thanh_real_dest']   = (int)($plGov['destination_audit']['real_destination_count'] ?? 0);
        $plRoomStats['tinh_thanh_non_null']    = (int)($plGov['destination_audit']['non_null_provinces'] ?? 0);
        $plRoomStats['tinh_thanh_ai_left']     = (int)($plGov['destination_audit']['ai_or_non_real_count'] ?? 0);
        $plRoomStats['three_way_parity']       = !empty($plGov['three_way_parity']['exact_three_way_parity']);
    } else {
        $plImg = $db->query("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(Da_Xac_Minh_Thuong_Mai = 1), 0) AS comm_cnt
            FROM QUAN_TRI_BAN_QUYEN_ANH
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $plRoomStats['tracked_images'] = (int)($plImg['cnt'] ?? 0);
        $plRoomStats['comm_images']    = (int)($plImg['comm_cnt'] ?? 0);
    }
    $plRoomStats['categories'] = $db->query("
        SELECT COALESCE(NULLIF(Hang_Phong_Chuan, ''), 'Chưa gắn hạng') AS Cat_Name, COUNT(*) AS cnt
        FROM LOAI_PHONG GROUP BY Cat_Name ORDER BY cnt DESC LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

$plMl = [
    'status_code' => 'CHUA_DU_DU_LIEU',
    'model_ready' => false,
    'paid_rows'   => 0, 'paid_min'    => 200,
    'hotels_cnt'  => 0, 'hotels_min'  => 20,
    'months_cnt'  => 0, 'months_min'  => 12,
    'imports_cnt' => 0, 'imports_min' => 10,
];
try {
    $mRow = $db->query("
        SELECT COUNT(*) AS paid_rows,
               COUNT(DISTINCT dp.Ma_Khach_San) AS hotels_cnt,
               COUNT(DISTINCT DATE_FORMAT(dp.Ngay_Nhan_Phong, '%Y-%m')) AS months_cnt
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND COALESCE(dp.Moi_Truong_Du_Lieu, '') = 'production'
          AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh'
          AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan'
          AND dp.Trang_Thai_Dat_Phong <> 'da_huy'
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $plMl['paid_rows']  = (int)($mRow['paid_rows'] ?? 0);
    $plMl['hotels_cnt'] = (int)($mRow['hotels_cnt'] ?? 0);
    $plMl['months_cnt'] = (int)($mRow['months_cnt'] ?? 0);
} catch (Throwable $e) {
}
try {
    $plMl['imports_cnt'] = (int)$db->query("
        SELECT COUNT(DISTINCT Ma_Khach_San)
        FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC
        WHERE Trang_Thai_Xac_Minh = 'da_xac_minh' AND Ma_Ho_So_Dong_Y IS NOT NULL
    ")->fetchColumn();
} catch (Throwable $e) {
}
if ($plMl['paid_rows'] >= $plMl['paid_min'] && $plMl['hotels_cnt'] >= $plMl['hotels_min'] && $plMl['months_cnt'] >= $plMl['months_min'] && $plMl['imports_cnt'] >= $plMl['imports_min']) {
    $plMl['status_code'] = 'SAN_SANG_HUAN_LUYEN';
    $plMl['model_ready'] = true;
}

$pageTitle = 'Phân loại dữ liệu giao dịch – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';

$fmtMoney = static fn($v): string => function_exists('admFormatMoney') ? admFormatMoney($v) : formatPrice((float)$v);
$fmtNum   = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT    = static fn(?string $v): string => function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');
$renderPhysicalEnvBadge = static function (?string $env): string {
    $m = boGetPhysicalEnvMeta($env);
    return '<span class="ha-badge ' . e($m['badge_class']) . '">' . e($m['label']) . '</span>';
};
?>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-layer-group"></i> KIỂM TOÁN NGUỒN DỮ LIỆU · QUẢN TRỊ TỔNG</span>
            <h1>Phân loại &amp; Đối chiếu Nguồn Dữ liệu Giao dịch</h1>
            <p>
                Phân tách minh bạch 6 phạm vi ứng dụng chuẩn hóa và nhãn lưu trữ trong cơ sở dữ liệu · Không sửa số tiền/trạng thái nghiệp vụ gốc · Không tự động nâng dữ liệu nội bộ/thử nghiệm/lịch sử thành thương mại xác minh.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/dashboard/" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-chart-line"></i> Về Thống kê Doanh thu
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($ok, $err) ?>
    <?php else: ?>
        <?php if ($ok !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><div><?= e($ok) ?></div></div><?php endif; ?>
        <?php if ($err !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><div><?= e($err) ?></div></div><?php endif; ?>
    <?php endif; ?>

    <!-- Bảng 1: Đối chiếu 4 tập rời nhau & phạm vi vận hành chuẩn hóa -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-scale-balanced" style="color:#2563eb;margin-right:6px"></i> Đối chiếu 6 Phạm vi Dữ liệu Chuẩn hóa (<?= $fmtNum($totalBookingsAll) ?> Đơn · 0 trùng lặp)</h2>
                <p class="ha-card-sub">
                    Phân vùng 4 tập rời nhau: Thương mại xác minh (<?= $fmtNum($canonicalRows['commercial_verified']['so_don']) ?>) + Sandbox VNPAY (<?= $fmtNum($canonicalRows['sandbox']['so_don']) ?>) + Nội bộ đồ án (<?= $fmtNum($canonicalRows['internal_thesis']['so_don']) ?>) + Lịch sử mẫu (<?= $fmtNum($canonicalRows['historical_demo']['so_don']) ?>) = <strong><?= $fmtNum($disjointSumOrders) ?> / <?= $fmtNum($totalBookingsAll) ?></strong> đơn <?= $disjointExactMatch ? '· Khớp tuyệt đối' : '· Cần kiểm tra lệch phân vùng' ?>.
                </p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Phạm vi chuẩn hóa</th>
                        <th style="text-align:right">Số đơn</th>
                        <th style="text-align:right">Đơn hợp lệ / Hủy</th>
                        <th style="text-align:right">GMV đơn hợp lệ</th>
                        <th style="text-align:right">Tổng giá trị đơn</th>
                        <th style="text-align:right">Số GD thanh toán</th>
                        <th style="text-align:right">Thực thu thành công</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($canonicalRows as $row): ?>
                    <tr<?= $row['is_summary_row'] ? ' style="background:#f8fafc;font-weight:700"' : '' ?>>
                        <td>
                            <span class="ha-badge <?= e((string)$row['meta']['badge_class']) ?>"><?= e((string)$row['meta']['label']) ?></span>
                        </td>
                        <td style="text-align:right"><strong><?= $fmtNum($row['so_don']) ?></strong></td>
                        <td style="text-align:right">
                            <span style="color:#047857;font-weight:700"><?= $fmtNum($row['so_don_hop_le']) ?></span>
                            / <span style="color:#dc2626"><?= $fmtNum($row['so_don_huy']) ?></span>
                        </td>
                        <td style="text-align:right;font-weight:700"><?= $fmtMoney($row['gmv_hop_le']) ?></td>
                        <td style="text-align:right;color:#475569"><?= $fmtMoney($row['tong_gia_tri']) ?></td>
                        <td style="text-align:right"><?= $fmtNum($row['so_tx']) ?></td>
                        <td style="text-align:right;font-weight:700;color:#0f172a"><?= $fmtMoney($row['thuc_thu']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Bảng 2: Phân tách nhãn vật lý trong DB vs phạm vi suy luận ứng dụng -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-database" style="color:#0064D2;margin-right:6px"></i> Chi tiết Nhãn Lưu trữ &amp; Ánh xạ Phạm vi Ứng dụng</h2>
                <p class="ha-card-sub">Đối chiếu trực tiếp các thuộc tính phân loại lưu trữ (môi trường dữ liệu, nguồn giao dịch, trạng thái xác minh) và trạng thái hiển thị khách sạn.</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Nhóm vật lý &amp; Dải ID</th>
                        <th>Môi trường vật lý DB</th>
                        <th>Nguồn giao dịch DB</th>
                        <th>Phạm vi ứng dụng</th>
                        <th style="text-align:right">Số đơn (Hủy)</th>
                        <th style="text-align:right">GMV hợp lệ</th>
                        <th>Xác minh</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($physicalBreakdown as $pb):
                        $probeRow = [
                            'Ma_Dat_Phong'               => (int)$pb['min_id'],
                            'Ma_Don_Dat_Phong'           => ($pb['code_group'] === 'R73-DEMO') ? 'R73-DEMO-000' : 'BK000',
                            'Moi_Truong_Du_Lieu'         => $pb['raw_env'],
                            'Nguon_Du_Lieu_Giao_Dich'    => $pb['raw_src'],
                            'Trang_Thai_Xac_Minh_Du_Lieu'=> $pb['raw_verif'],
                            'An_Danh_Muc_Chinh'          => (int)$pb['is_hidden_ks'],
                            'Hotel_Trang_Thai'           => 'active',
                        ];
                        $appClass = boClassifyDataRecordSource($probeRow);
                        $srcHumanMap = [
                            'website_internal'  => 'Website nội bộ đồ án',
                            'website_cash'      => 'Đặt phòng trực tiếp (tiền mặt)',
                            'website'           => 'Website đặt phòng',
                            'vnpay_sandbox'     => 'Cổng VNPAY Sandbox',
                            'vnpay_production'  => 'Cổng VNPAY thực tế',
                            'seed_r73_demo'     => 'Dữ liệu mẫu lịch sử R73',
                            'seed_hidden_hotel' => 'Khách sạn mẫu ẩn',
                            'legacy_seed_review'=> 'Đánh giá khởi tạo cũ',
                        ];
                        $rawSrcKey = strtolower(trim((string)($pb['raw_src'] ?? '')));
                        $rawSrcLabel = ($rawSrcKey === '') ? 'Chưa gắn nguồn' : ($srcHumanMap[$rawSrcKey] ?? 'Nguồn hệ thống khác');
                    ?>
                    <tr>
                        <td>
                            <strong><?= (int)$pb['is_hidden_ks'] === 1 ? 'Khách sạn mẫu ẩn (KS #5..#50)' : 'Khách sạn công khai (KS #1..#4)' ?></strong>
                            <div style="font-size:11.5px;color:#64748b">
                                ID #<?= (int)$pb['min_id'] ?><?= (int)$pb['max_id'] !== (int)$pb['min_id'] ? (' .. #' . (int)$pb['max_id']) : '' ?>
                                <?= $pb['code_group'] === 'R73-DEMO' ? ' · Mã mẫu R73' : '' ?>
                            </div>
                        </td>
                        <td><?= $renderPhysicalEnvBadge($pb['raw_env'] !== null ? (string)$pb['raw_env'] : null) ?></td>
                        <td><?= e($rawSrcLabel) ?></td>
                        <td><span class="ha-badge <?= e((string)$appClass['badge_class']) ?>"><?= e((string)$appClass['scope_label']) ?></span></td>
                        <td style="text-align:right">
                            <strong><?= $fmtNum($pb['so_don']) ?></strong>
                            <span style="color:#dc2626">(<?= $fmtNum($pb['so_don_huy']) ?>)</span>
                        </td>
                        <td style="text-align:right;font-weight:700"><?= $fmtMoney($pb['gmv_hop_le']) ?></td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('data_verify', (string)$pb['raw_verif'])
                                : '<span class="ha-badge ha-badge--amber">' . e((string)$pb['raw_verif']) . '</span>' ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Biểu mẫu phân loại thủ công có kiểm toán -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-pen-to-square" style="color:#0284c7;margin-right:6px"></i> Cập nhật Phân loại Nguồn cho Đơn đặt phòng</h2>
                <p class="ha-card-sub">Áp dụng đồng bộ cho đơn đặt phòng và các bản ghi thanh toán, hoàn tiền liên quan trong cùng giao dịch cơ sở dữ liệu.</p>
            </div>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/dashboard/phan-loai-du-lieu.php">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <div class="ha-grid-3" style="margin-bottom:14px">
                <div>
                    <label class="ha-label" for="plBookingId">Mã đặt phòng (ID số) *</label>
                    <input id="plBookingId" name="booking_id" type="number" min="1" required placeholder="VD: 427" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="plSource">Nguồn dữ liệu *</label>
                    <input id="plSource" name="source" type="text" required placeholder="VD: nguồn đặt phòng nội bộ, cổng thử nghiệm, đối soát ngân hàng..." class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="plEnv">Môi trường dữ liệu *</label>
                    <select id="plEnv" name="environment" class="ha-select">
                        <option value="internal_thesis">Nội bộ đồ án</option>
                        <option value="sandbox" selected>Sandbox VNPAY</option>
                        <option value="staging">Môi trường thử nghiệm</option>
                        <option value="test">Dữ liệu kiểm thử</option>
                        <option value="simulation">Dữ liệu mô phỏng</option>
                        <option value="historical_demo">Lịch sử mẫu</option>
                        <option value="production">Thương mại thực tế</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="plVerify">Trạng thái xác minh *</label>
                    <select id="plVerify" name="verify_status" class="ha-select">
                        <option value="chua_xac_minh">Chưa xác minh</option>
                        <option value="da_xac_minh">Đã xác minh</option>
                        <option value="tu_choi">Từ chối xác minh</option>
                    </select>
                </div>
                <div style="grid-column:span 2">
                    <label class="ha-label" for="plRef">Mã tham chiếu / Bằng chứng đối chiếu (Bắt buộc nếu Thương mại đã xác minh)</label>
                    <input id="plRef" name="reference" type="text" placeholder="VD: Mã giao dịch ngân hàng, số hợp đồng, biên bản đối soát..." class="ha-input">
                </div>
            </div>
            <div style="margin-bottom:14px">
                <label class="ha-label" for="plReason">Lý do cập nhật phân loại *</label>
                <textarea id="plReason" name="reason" required rows="2" placeholder="Ghi rõ căn cứ đối chiếu và lý do phân loại..." class="ha-textarea"></textarea>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap">
                <a class="ha-btn ha-btn--soft ha-btn--sm" href="<?= BASE_URL ?>admin/dashboard/">Hủy</a>
                <button class="ha-btn ha-btn--primary ha-btn--sm" type="submit"><i class="fa-solid fa-floppy-disk"></i> Lưu phân loại &amp; Ghi nhật ký</button>
            </div>
        </form>
    </section>

    <!-- Nhật ký phân loại dữ liệu -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i> Nhật ký Thay đổi Phân loại Dữ liệu (<?= count($recentLogs) ?>)</h2>
        </div>
        <?php if (empty($recentLogs)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có lượt thay đổi phân loại dữ liệu nào', 'Mọi thao tác xác minh hoặc phân loại lại đơn đặt phòng sẽ được ghi nhận đầy đủ tại bảng này.', 'fa-clock-rotate-left')
                : '<div class="ha-empty"><p>Chưa có nhật ký thay đổi phân loại dữ liệu.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Đối tượng</th>
                        <th>Môi trường cũ → mới</th>
                        <th>Xác minh cũ → mới</th>
                        <th>Lý do</th>
                        <th>Người thực hiện</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentLogs as $lg): ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($lg['Ngay_Thuc_Hien'] ?? ''))) ?></td>
                        <td class="adm-nowrap">
                            <?php
                                $objTypeMap = [
                                    'datphong'  => 'Đơn đặt phòng',
                                    'thanhtoan' => 'Giao dịch thanh toán',
                                    'danhgia'   => 'Đánh giá',
                                    'khachsan'  => 'Khách sạn',
                                    'hoantien'  => 'Hoàn tiền',
                                ];
                                $objKey = strtolower(trim((string)($lg['Loai_Doi_Tuong'] ?? 'datphong')));
                                $objLabel = $objTypeMap[$objKey] ?? 'Bản ghi';
                            ?>
                            <span style="font-size:11px;color:#64748b"><?= e($objLabel) ?></span>
                            <strong>#<?= (int)$lg['Ma_Doi_Tuong'] ?></strong>
                        </td>
                        <td>
                            <?= $renderPhysicalEnvBadge(isset($lg['Moi_Truong_Cu']) ? (string)$lg['Moi_Truong_Cu'] : null) ?>
                            →
                            <?= $renderPhysicalEnvBadge(isset($lg['Moi_Truong_Moi']) ? (string)$lg['Moi_Truong_Moi'] : null) ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('data_verify', (string)($lg['Trang_Thai_Cu'] ?? 'chua_xac_minh')) : e((string)$lg['Trang_Thai_Cu']) ?>
                            →
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('data_verify', (string)($lg['Trang_Thai_Moi'] ?? 'chua_xac_minh')) : e((string)$lg['Trang_Thai_Moi']) ?>
                        </td>
                        <td style="white-space:normal;word-break:break-word"><?= e((string)($lg['Ly_Do'] ?? '')) ?></td>
                        <td><?= e((string)($lg['Ten_Nguoi_Thuc_Hien'] ?? ($lg['Nguoi_Thuc_Hien'] !== null ? ('#' . (int)$lg['Nguoi_Thuc_Hien']) : 'Hệ thống (Đồng bộ tự động)'))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- [BC176] Phân bố danh mục 6 vùng công khai & Sẵn sàng huấn luyện ML giá VNĐ -->
    <section id="ml-readiness-panel" class="ha-grid-2">
        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-map-location-dot" style="color:#0284c7;margin-right:6px"></i> Phân bố Danh mục Công khai (<?= $fmtNum($plPublicTotal) ?> KS) &amp; Phòng/Giường</h2>
                    <p class="ha-card-sub">Phân bố theo 6 vùng trọng điểm (gồm Bình Dương) trên danh mục công khai và độ phủ cấu trúc giường.</p>
                </div>
            </div>
            <div class="ha-table-wrap" style="margin-bottom:10px">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr><th>Khu vực trọng điểm</th><th style="text-align:right">Số khách sạn công khai</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($plRegionsMap as $rName => $rVal): ?>
                        <tr>
                            <td><strong><?= e($rName) ?></strong></td>
                            <td style="text-align:right"><strong><?= $fmtNum($rVal) ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="font-size:12px;color:#334155;line-height:1.55">
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px">
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;room_filter=has_rooms" class="ha-badge ha-badge--green" style="text-decoration:none">
                        Có hạng phòng: <strong><?= $fmtNum($plRoomStats['public_has_rooms']) ?></strong> / <?= $fmtNum($plPublicTotal) ?>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;room_filter=missing_rooms" class="ha-badge ha-badge--amber" style="text-decoration:none">
                        Chưa có hạng phòng: <strong><?= $fmtNum($plRoomStats['public_miss_rooms']) ?></strong>
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;coord_filter=estimated" class="ha-badge ha-badge--blue" style="text-decoration:none">
                        Tọa độ chính xác: <strong><?= $fmtNum($plRoomStats['public_exact_geo']) ?></strong> · Ước lượng: <strong><?= $fmtNum($plRoomStats['public_est_geo']) ?></strong>
                    </a>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/?tab=governance" class="ha-badge ha-badge--slate" style="text-decoration:none">
                        Quản trị ảnh (v<?= e((string)$plRoomStats['gov_version']) ?>): <strong><?= $fmtNum($plRoomStats['tracked_images']) ?></strong> tệp · <strong><?= $fmtNum($plRoomStats['active_non_real_images']) ?></strong> phi ảnh thật · TM: <?= $fmtNum($plRoomStats['comm_images']) ?>
                    </a>
                </div>
                <div style="font-size:11.8px;color:#475569;margin-bottom:6px">
                    Thư viện phòng: <strong><?= $fmtNum($plRoomStats['room_lib_groups']) ?> nhóm / <?= $fmtNum($plRoomStats['room_lib_photos']) ?> ảnh thật</strong> ·
                    Bìa KS công khai chính cơ sở: <strong><?= $fmtNum($plRoomStats['pub_exact_covers']) ?> / <?= $fmtNum($plPublicTotal) ?></strong> ·
                    <code>TINH_THANH</code>: <strong><?= $fmtNum($plRoomStats['tinh_thanh_real_dest']) ?>/<?= $fmtNum($plRoomStats['tinh_thanh_non_null']) ?></strong> ảnh thật (<strong><?= $fmtNum($plRoomStats['tinh_thanh_ai_left']) ?></strong> AI) ·
                    3-Way Parity: <strong><?= $plRoomStats['three_way_parity'] ? 'Khớp 100%' : 'Cần đối soát' ?></strong>.
                </div>
                Cấu trúc giường: <strong><?= $fmtNum($plRoomStats['structured']) ?>/<?= $fmtNum($plRoomStats['total']) ?></strong> hạng phòng (<strong><?= $fmtNum($plRoomStats['bed_rows']) ?></strong> dòng cấu hình giường chuẩn) · Doanh thu thương mại xác minh: <strong><?= $fmtMoney($canonicalRows['commercial_verified']['thuc_thu'] ?? 0) ?></strong>.
                <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:6px">
                    <?php foreach ($plRoomStats['categories'] as $cRow): ?>
                    <span class="ha-badge ha-badge--slate" style="font-size:10.8px"><?= e((string)$cRow['Cat_Name']) ?>: <?= $fmtNum($cRow['cnt']) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title"><i class="fa-solid fa-database" style="color:#0f766e;margin-right:6px"></i> Ngưỡng Sẵn sàng Dữ liệu Huấn luyện ML Giá VNĐ</h2>
                    <p class="ha-card-sub">Chỉ dữ liệu thương mại xác minh &amp; nguồn giá đối tác có đồng ý mới được tính vào tập huấn luyện.</p>
                </div>
                <span class="ha-badge <?= $plMl['model_ready'] ? 'ha-badge--green' : 'ha-badge--amber' ?>">
                    <?= e($plMl['status_code']) ?>
                </span>
            </div>
            <div class="ha-table-wrap" style="margin-bottom:10px">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr><th>Tiêu chí chất lượng dữ liệu</th><th style="text-align:right">Hiện có / Ngưỡng</th><th>Trạng thái</th></tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Đơn thương mại đã thanh toán (môi trường thực tế, đã xác minh)</td>
                            <td style="text-align:right"><strong><?= $fmtNum($plMl['paid_rows']) ?> / <?= (int)$plMl['paid_min'] ?></strong></td>
                            <td><span class="ha-badge <?= $plMl['paid_rows'] >= $plMl['paid_min'] ? 'ha-badge--green' : 'ha-badge--amber' ?>"><?= $plMl['paid_rows'] >= $plMl['paid_min'] ? 'Đạt' : 'Chưa đủ' ?></span></td>
                        </tr>
                        <tr>
                            <td>Khách sạn thương mại có giao dịch thực</td>
                            <td style="text-align:right"><strong><?= $fmtNum($plMl['hotels_cnt']) ?> / <?= (int)$plMl['hotels_min'] ?></strong></td>
                            <td><span class="ha-badge <?= $plMl['hotels_cnt'] >= $plMl['hotels_min'] ? 'ha-badge--green' : 'ha-badge--amber' ?>"><?= $plMl['hotels_cnt'] >= $plMl['hotels_min'] ? 'Đạt' : 'Chưa đủ' ?></span></td>
                        </tr>
                        <tr>
                            <td>Chuỗi thời gian mùa vụ (số tháng phủ)</td>
                            <td style="text-align:right"><strong><?= $fmtNum($plMl['months_cnt']) ?> / <?= (int)$plMl['months_min'] ?></strong></td>
                            <td><span class="ha-badge <?= $plMl['months_cnt'] >= $plMl['months_min'] ? 'ha-badge--green' : 'ha-badge--amber' ?>"><?= $plMl['months_cnt'] >= $plMl['months_min'] ? 'Đạt' : 'Chưa đủ' ?></span></td>
                        </tr>
                        <tr>
                            <td>Nguồn giá đối tác có hồ sơ đồng ý (lịch sử giá thị trường đối tác)</td>
                            <td style="text-align:right"><strong><?= $fmtNum($plMl['imports_cnt']) ?> / <?= (int)$plMl['imports_min'] ?></strong></td>
                            <td><span class="ha-badge <?= $plMl['imports_cnt'] >= $plMl['imports_min'] ? 'ha-badge--green' : 'ha-badge--amber' ?>"><?= $plMl['imports_cnt'] >= $plMl['imports_min'] ? 'Đạt' : 'Chưa đủ' ?></span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div style="background:#FFFBEB;border:1px solid #FDE68A;border-radius:10px;padding:9px 11px;font-size:12px;color:#92400E;line-height:1.5">
                <i class="fa-solid fa-shield-halved" style="color:#B45309"></i>
                Trạng thái hiện tại: <strong><?= $plMl['model_ready'] ? 'Sẵn sàng huấn luyện' : 'Chưa đủ dữ liệu huấn luyện' ?></strong> (<code><?= e($plMl['status_code']) ?></code> · <?= $plMl['model_ready'] ? 'mô hình đã sẵn sàng' : 'mô hình chưa sẵn sàng' ?>).
                Hệ thống tuyệt đối không sinh chỉ số dự báo/RMSE giả; giá bán và thanh toán luôn lấy trực tiếp từ bảng giá phòng hiệu lực.
            </div>
        </div>
    </section>

    <!-- [BC178 Layer 8] Kiểm kê Sức chứa 4 Trạng thái trên toàn bộ LOAI_PHONG -->
    <?php
        $cap4Sum = $plRoomStats['cap4_explicit_adult'] + $plRoomStats['cap4_conditional_pool'] + $plRoomStats['cap4_unknown_pool'];
        $cap4ExactMatch = ($cap4Sum === $plRoomStats['total']);
        $saleStatusLabelsVi = [
            'mo_ban'       => 'Đang mở bán (mo_ban)',
            'tham_khao'    => 'Tham khảo công khai (tham_khao)',
            'cho_xac_minh' => 'Chờ xác minh (cho_xac_minh)',
            'tam_dung'     => 'Tạm dừng / Demo ẩn (tam_dung)',
        ];
    ?>
    <section class="ha-card" id="capacity-4state-census">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-users-viewfinder"></i> KIỂM KÊ SỨC CHỨA 4 TRẠNG THÁI · GOVERNANCE v<?= e((string)$plRoomStats['gov_version']) ?></span>
                <h2 class="ha-card-title">Phân vùng Sức chứa Hạng phòng Toàn danh mục (<?= $fmtNum($plRoomStats['total']) ?> Hạng phòng)</h2>
                <p class="ha-card-sub">
                    Phân tách minh bạch 3 nhóm nguồn dữ liệu sức chứa (để phân loại động 4 trạng thái <code>VERIFIED_FIT</code> / <code>CONDITIONAL_FIT</code> / <code>UNKNOWN_CAPACITY</code> / <code>NOT_FIT</code>):
                    <strong><?= $fmtNum($plRoomStats['cap4_explicit_adult']) ?></strong> xác thực người lớn +
                    <strong><?= $fmtNum($plRoomStats['cap4_conditional_pool']) ?></strong> chỉ có tổng khách +
                    <strong><?= $fmtNum($plRoomStats['cap4_unknown_pool']) ?></strong> chưa công bố =
                    <strong><?= $fmtNum($cap4Sum) ?> / <?= $fmtNum($plRoomStats['total']) ?></strong>
                    <?= $cap4ExactMatch ? '· Khớp 100%' : '· Cần đối soát' ?> (Bất thường <code>Tong &lt; NL</code>: <strong><?= (int)$plRoomStats['cap4_anomalies'] ?></strong>).
                </p>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-bottom:12px">
            <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;font-weight:700;color:#065f46">Nhóm 1 · Xác thực giới hạn NL (VERIFIED_FIT / NOT_FIT)</div>
                <div style="font-size:24px;font-weight:900;color:#065f46;margin-top:2px"><?= $fmtNum($plRoomStats['cap4_explicit_adult']) ?></div>
                <div style="font-size:11.3px;color:#047857"><code>So_Nguoi_Lon_Toi_Da &gt; 0</code> · Đủ điều kiện kiểm tra đặt ngay</div>
            </div>
            <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;font-weight:700;color:#92400e">Nhóm 2 · Chỉ công bố tổng khách (CONDITIONAL_FIT pool)</div>
                <div style="font-size:24px;font-weight:900;color:#92400e;margin-top:2px"><?= $fmtNum($plRoomStats['cap4_conditional_pool']) ?></div>
                <div style="font-size:11.3px;color:#b45309"><code>NL IS NULL, Tong &gt; 0</code> · Tư vấn có điều kiện, chặn đặt tức thì</div>
            </div>
            <div style="background:#f1f5f9;border:1px solid #cbd5e1;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.6px;font-weight:700;color:#475569">Nhóm 3 · Chưa công bố sức chứa (UNKNOWN_CAPACITY pool)</div>
                <div style="font-size:24px;font-weight:900;color:#334155;margin-top:2px"><?= $fmtNum($plRoomStats['cap4_unknown_pool']) ?></div>
                <div style="font-size:11.3px;color:#64748b"><code>NL IS NULL &amp; Tong IS NULL</code> · Giữ danh mục tham khảo, không bịa số</div>
            </div>
        </div>
        <?php if (!empty($plRoomStats['cap4_by_sale_status'])): ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Trạng thái mở bán (<code>Trang_Thai_Mo_Ban</code>)</th>
                        <th style="text-align:right">Xác thực NL</th>
                        <th style="text-align:right">Chỉ tổng khách (Có điều kiện)</th>
                        <th style="text-align:right">Chưa công bố</th>
                        <th style="text-align:right">Tổng hạng phòng</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (['mo_ban', 'tham_khao', 'cho_xac_minh', 'tam_dung'] as $stKey):
                        if (!isset($plRoomStats['cap4_by_sale_status'][$stKey])) continue;
                        $sr = $plRoomStats['cap4_by_sale_status'][$stKey];
                    ?>
                    <tr>
                        <td><strong><?= e($saleStatusLabelsVi[$stKey] ?? $stKey) ?></strong></td>
                        <td style="text-align:right;color:#065f46;font-weight:700"><?= $fmtNum($sr['explicit_adult']) ?></td>
                        <td style="text-align:right;color:#92400e;font-weight:700"><?= $fmtNum($sr['total_only']) ?></td>
                        <td style="text-align:right;color:#475569;font-weight:700"><?= $fmtNum($sr['unknown']) ?></td>
                        <td style="text-align:right"><strong><?= $fmtNum($sr['total']) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
