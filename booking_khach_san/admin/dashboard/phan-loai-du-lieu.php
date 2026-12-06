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
                        <td><?= e((string)($lg['Ten_Nguoi_Thuc_Hien'] ?? ($lg['Nguoi_Thuc_Hien'] !== null ? ('#' . (int)$lg['Nguoi_Thuc_Hien']) : 'Hệ thống (Migration)'))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
