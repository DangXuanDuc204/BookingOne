<?php
/**
 * admin/dashboard/phan-loai-du-lieu.php
 * [BC159] Admin v2 upgrade — Phân loại & Đối chiếu Nguồn Dữ liệu Giao dịch.
 * Fixes 10-staging misgrouping bug: splits cleanly into Production xác minh / R73-DEMO / Lịch sử 05/2026 / Kiểm thử Staging.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';

requireAdminStrict();

$db  = (new Database())->getConnection();
$ok  = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $err = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $id     = (int)($_POST['booking_id'] ?? 0);
        $source = trim((string)($_POST['source'] ?? ''));
        $env    = trim((string)($_POST['environment'] ?? ''));
        $status = trim((string)($_POST['verify_status'] ?? ''));
        $ref    = trim((string)($_POST['reference'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));

        if ($id < 1 || !in_array($env, ['production', 'staging', 'test', 'simulation'], true) || !in_array($status, ['chua_xac_minh', 'da_xac_minh', 'tu_choi'], true) || $source === '' || $reason === '') {
            http_response_code(400);
            $err = 'Thiếu hoặc sai dữ liệu phân loại.';
        } elseif ($env === 'production' && $status === 'da_xac_minh' && $ref === '') {
            http_response_code(400);
            $err = 'Dữ liệu thương mại đã xác minh bắt buộc phải có mã tham chiếu hoặc bằng chứng đối chiếu.';
        } else {
            try {
                $db->beginTransaction();
                $q = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = ? FOR UPDATE');
                $q->execute([$id]);
                $old = $q->fetch(PDO::FETCH_ASSOC);
                if (!$old) {
                    throw new RuntimeException('Không tìm thấy đơn đặt phòng #' . $id . '.');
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
                    'DATPHONG',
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
                $err = 'Không thể phân loại dữ liệu: ' . $e->getMessage();
            }
        }
    }
}

$totalBookingsAll = (int)$db->query('SELECT COUNT(*) FROM DATPHONG')->fetchColumn();

// Accurate 4-way classification SQL (fixes prior 10-staging misgrouping)
$auditBreakdown = $db->query("
    SELECT
        CASE
            WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'') = 'production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'') = 'da_xac_minh'
                THEN 'Đơn thương mại Production đã xác minh'
            WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'') IN ('staging','test','simulation') OR COALESCE(dp.Nguon_Du_Lieu_Giao_Dich,'') IN ('test','fixture','simulation')
                THEN 'Đơn kiểm thử / Thử nghiệm (Staging & Sandbox)'
            WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%'
                THEN 'Đơn dữ liệu mẫu R73-DEMO (Khởi tạo 19/11/2026)'
            ELSE 'Đơn lịch sử khởi tạo ban đầu (Tháng 05/2026)'
        END AS Nhom_Du_Lieu,
        COALESCE(dp.Moi_Truong_Du_Lieu, 'historical') AS Moi_Truong_Key,
        COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu, 'chua_xac_minh') AS Trang_Thai_Xac_Minh,
        COUNT(*) AS So_Don,
        COALESCE(SUM(dp.Tong_Tien), 0) AS Tong_Gia_Tri_Don,
        COALESCE(SUM(dp.Trang_Thai_Dat_Phong = 'da_huy'), 0) AS So_Don_Huy
    FROM DATPHONG dp
    GROUP BY Nhom_Du_Lieu, Moi_Truong_Key, Trang_Thai_Xac_Minh
    ORDER BY So_Don DESC
")->fetchAll(PDO::FETCH_ASSOC);

$recentLogs = [];
try {
    $recentLogs = $db->query("
        SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM LICH_SU_PHAN_LOAI_DU_LIEU l
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Nguoi_Thuc_Hien
        ORDER BY l.Ngay_Thuc_Hien DESC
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
?>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-layer-group"></i> KIỂM TOÁN NGUỒN DỮ LIỆU · QUẢN TRỊ TỔNG</span>
            <h1>Phân loại &amp; Đối chiếu Nguồn Dữ liệu Giao dịch</h1>
            <p>
                Không sửa đổi số tiền hoặc trạng thái nghiệp vụ gốc · Không tự động nâng dữ liệu lịch sử/thử nghiệm thành thương mại xác minh · Mọi thay đổi được lưu vết kiểm toán.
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

    <!-- Bảng đối chiếu tổng hợp -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-database" style="color:#2563eb;margin-right:6px"></i> Bảng Đối chiếu Toàn bộ <?= $fmtNum($totalBookingsAll) ?> Đơn Đặt phòng Hiện có</h2>
                <p class="ha-card-sub">Phân nhóm trung thực theo môi trường nguồn dữ liệu và trạng thái xác minh hiện tại trong MySQL.</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Nhóm căn cứ dữ liệu</th>
                        <th>Môi trường</th>
                        <th style="text-align:right">Số đơn</th>
                        <th style="text-align:right">Tổng giá trị đơn</th>
                        <th style="text-align:right">Đơn đã hủy</th>
                        <th>Trạng thái xác minh</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditBreakdown as $ab): ?>
                    <tr>
                        <td><strong><?= e((string)$ab['Nhom_Du_Lieu']) ?></strong></td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('data_env', (string)$ab['Moi_Truong_Key'])
                                : '<span class="ha-badge ha-badge--slate">' . e((string)$ab['Moi_Truong_Key']) . '</span>' ?>
                        </td>
                        <td style="text-align:right"><strong><?= $fmtNum($ab['So_Don']) ?></strong></td>
                        <td style="text-align:right;font-weight:700"><?= $fmtMoney($ab['Tong_Gia_Tri_Don']) ?></td>
                        <td style="text-align:right;color:#dc2626"><?= $fmtNum($ab['So_Don_Huy']) ?></td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('data_verify', (string)$ab['Trang_Thai_Xac_Minh'])
                                : '<span class="ha-badge ha-badge--amber">' . e((string)$ab['Trang_Thai_Xac_Minh']) . '</span>' ?>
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
                    <input id="plSource" name="source" type="text" required placeholder="VD: website, partner_api, legacy_import..." class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="plEnv">Môi trường dữ liệu *</label>
                    <select id="plEnv" name="environment" class="ha-select">
                        <option value="production">Thương mại thực tế (Production)</option>
                        <option value="staging" selected>Môi trường thử nghiệm (Staging)</option>
                        <option value="test">Dữ liệu kiểm thử (Test)</option>
                        <option value="simulation">Dữ liệu mô phỏng (Simulation)</option>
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
                        <td class="adm-nowrap"><strong>#<?= (int)$lg['Ma_Doi_Tuong'] ?></strong></td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('data_env', (string)($lg['Moi_Truong_Cu'] ?? 'chua_phan_loai')) : e((string)$lg['Moi_Truong_Cu']) ?>
                            →
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('data_env', (string)($lg['Moi_Truong_Moi'] ?? 'chua_phan_loai')) : e((string)$lg['Moi_Truong_Moi']) ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('data_verify', (string)($lg['Trang_Thai_Cu'] ?? 'chua_xac_minh')) : e((string)$lg['Trang_Thai_Cu']) ?>
                            →
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('data_verify', (string)($lg['Trang_Thai_Moi'] ?? 'chua_xac_minh')) : e((string)$lg['Trang_Thai_Moi']) ?>
                        </td>
                        <td style="white-space:normal;word-break:break-word"><?= e((string)($lg['Ly_Do'] ?? '')) ?></td>
                        <td><?= e((string)($lg['Ten_Nguoi_Thuc_Hien'] ?? ('#' . (int)$lg['Nguoi_Thuc_Hien']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
