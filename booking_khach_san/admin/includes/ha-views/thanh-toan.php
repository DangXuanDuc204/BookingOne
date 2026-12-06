<?php
/**
 * [BC158] Hotel Admin Payment Ledger View (Read-only, aligned with Hinh 5.23 & Admin v2)
 * Uses full-scope SQL reconciliation (no LIMIT 100 truncation), separates active/expired/cancelled
 * pending transactions, superseded retry attempts, real receivables, and data classification.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('haFormatDateTime') && is_file(__DIR__ . '/../../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
}

$payAlerts = [];
if ((int)$summary['pending_expired_cnt'] > 0 || (int)$summary['pending_cancelled_cnt'] > 0) {
    $parts = [];
    if ((int)$summary['pending_expired_cnt'] > 0) {
        $parts[] = (int)$summary['pending_expired_cnt'] . ' giao dịch quá hạn thanh toán/lưu trú (' . formatPrice($summary['pending_expired_sum']) . ')';
    }
    if ((int)$summary['pending_cancelled_cnt'] > 0) {
        $parts[] = (int)$summary['pending_cancelled_cnt'] . ' giao dịch chờ treo trên đơn đã hủy (' . formatPrice($summary['pending_cancelled_sum']) . ')';
    }
    $payAlerts[] = [
        'key'          => 'payments.pending_breakdown',
        'severity'     => (int)$summary['pending_expired_cnt'] > 0 ? 'action' : 'info',
        'category'     => 'Thanh toán',
        'title'        => 'Bóc tách khoản Chờ thanh toán (' . formatPrice($summary['cho_thanh_toan']) . '): ' . formatPrice($summary['pending_active_dedup_sum']) . ' đang trong hạn',
        'cause'        => 'Bao gồm ' . implode(' và ', $parts) . '. Các giao dịch này chưa được ghi nhận vào doanh thu thực thu.',
        'count'        => (int)$summary['pending_expired_cnt'] + (int)$summary['pending_cancelled_cnt'],
        'action_label' => 'Kiểm tra đơn đặt phòng',
        'action_url'   => BASE_URL . 'admin/dat-phong/?status=cho_xac_nhan' . ($filterHotel > 0 ? '&hotel_id=' . $filterHotel : ''),
    ];
}
if ((int)$summary['failed_superseded_cnt'] > 0) {
    $payAlerts[] = [
        'key'      => 'payments.failed_superseded',
        'severity' => 'info',
        'category' => 'Thanh toán',
        'title'    => 'Có ' . (int)$summary['failed_superseded_cnt'] . ' giao dịch thất bại/hủy link (' . formatPrice($summary['failed_superseded_sum']) . ') thuộc đơn đã thu thành công ở lượt thử lại',
        'cause'    => 'Đây là link thanh toán cũ bị hủy khi khách tạo lại giao dịch mới; giá trị thực sự chưa thu được từ các giao dịch thất bại là ' . formatPrice($summary['failed_unrecovered_sum']) . ' (' . (int)$summary['failed_unrecovered_cnt'] . ' giao dịch).',
        'count'    => (int)$summary['failed_superseded_cnt'],
    ];
}
if ((int)$summary['pending_duplicate_retry_cnt'] > 0) {
    $payAlerts[] = [
        'key'      => 'payments.pending_duplicate_retry',
        'severity' => 'info',
        'category' => 'Thanh toán',
        'title'    => 'Phát hiện ' . (int)$summary['pending_duplicate_retry_cnt'] . ' lượt thử thanh toán chờ trùng trên cùng đơn đặt phòng',
        'cause'    => 'Hệ thống đã tự động chống cộng trùng khi tính số tiền chờ hiệu lực theo từng đơn (' . formatPrice($summary['pending_active_dedup_sum']) . ').',
        'count'    => (int)$summary['pending_duplicate_retry_cnt'],
    ];
}
if ((int)$summary['unverified_hoan_count'] > 0) {
    $payAlerts[] = [
        'key'      => 'payments.unverified_refunds',
        'severity' => 'action',
        'category' => 'Hoàn tiền',
        'title'    => (int)$summary['unverified_hoan_count'] . ' giao dịch hoàn tiền lịch sử (' . formatPrice($summary['unverified_hoan_sum']) . ') chưa có chứng từ chi hoàn',
        'cause'    => 'Hệ thống giữ nguyên bản ghi lịch sử gốc, không tự tạo chứng từ giả và không trừ khoản chưa xác minh vào thực thu thuần.',
        'count'    => (int)$summary['unverified_hoan_count'],
    ];
}
if ($summary['thanh_cong'] > 0 && $summary['by_class']['actual']['collected'] <= 0) {
    $payAlerts[] = [
        'key'      => 'payments.non_prod_notice',
        'severity' => 'info',
        'category' => 'Phân loại dữ liệu',
        'title'    => 'Toàn bộ tiền thực thu hiện tại (' . formatPrice($summary['thanh_cong']) . ') là dữ liệu lịch sử hoặc kiểm thử Sandbox',
        'cause'    => 'Gồm dữ liệu lịch sử chưa xác minh: ' . formatPrice($summary['by_class']['historical']['collected']) . ' (' . (int)$summary['by_class']['historical']['cnt'] . ' GD) và VNPay Sandbox kiểm thử: ' . formatPrice($summary['by_class']['test']['collected']) . ' (' . (int)$summary['by_class']['test']['cnt'] . ' GD). Doanh thu thương mại xác minh: 0 ₫.',
    ];
}
?>
<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-credit-card"></i> ĐỐI SOÁT THANH TOÁN</span>
            <h1>Nhật ký giao dịch thanh toán</h1>
            <p>Tra cứu đối soát dòng tiền thực thu theo phạm vi khách sạn được giao (chỉ đọc — phân tách rõ thực thu, giao dịch chờ, lượt thử thất bại và công nợ còn phải thu).</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-btn ha-btn--outline ha-btn--sm"><i class="fa-solid fa-file-invoice-dollar"></i> Đối soát hoa hồng</a>
            <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-chart-line"></i> Báo cáo doanh thu</a>
        </div>
    </section>

    <section class="ha-grad-grid-4">
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Tiền thực thu thuần</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['net_collected']) ?></div>
            <div class="ha-grad-sub"><?= (int)$summary['thanh_cong_cnt'] ?> GD thành công · Hoàn xác nhận: <?= formatPrice($summary['verified_refund_sum']) ?></div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Chờ thanh toán (theo dòng GD)</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['cho_thanh_toan']) ?></div>
            <div class="ha-grad-sub">Trong hạn: <?= formatPrice($summary['pending_active_dedup_sum']) ?> · Quá hạn/Hủy: <?= formatPrice($summary['pending_expired_sum'] + $summary['pending_cancelled_sum']) ?></div>
        </div>
        <div class="ha-grad-kpi<?= (float)($summary['receivables']['overdue'] ?? 0) > 0 ? ' ha-grad-kpi--warn' : '' ?>">
            <div class="ha-grad-lbl">Công nợ còn phải thu (đơn hợp lệ)</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['receivables']['total']) ?></div>
            <div class="ha-grad-sub">Sắp tới: <?= formatPrice($summary['receivables']['upcoming']) ?> · Quá hạn: <?= formatPrice($summary['receivables']['overdue']) ?></div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Tổng số giao dịch (<?= (int)$summary['count'] ?>)</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['that_bai']) ?></div>
            <div class="ha-grad-sub">Thất bại: <?= (int)$summary['that_bai_cnt'] ?> GD (Link cũ đã thu: <?= formatPrice($summary['failed_superseded_sum']) ?>)</div>
        </div>
    </section>

    <?php if (!empty($payAlerts) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($payAlerts, ['max_visible' => 3, 'heading' => 'Lưu ý đối soát dòng tiền']) ?>
    <?php endif; ?>

    <!-- Filter Bar -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/thanh-toan/" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end">
            <div>
                <label class="ha-label" for="haPayHotel">Khách sạn</label>
                <select id="haPayHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả KS được giao</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= $filterHotel === (int)$h['Ma_Khach_San'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haPayGateway">Cổng thanh toán</label>
                <select id="haPayGateway" name="gateway" class="ha-select">
                    <option value="">Tất cả cổng</option>
                    <option value="vnpay" <?= $filterGateway === 'vnpay' ? 'selected' : '' ?>>VNPay</option>
                    <option value="bank_transfer" <?= $filterGateway === 'bank_transfer' ? 'selected' : '' ?>>Chuyển khoản</option>
                    <option value="momo" <?= $filterGateway === 'momo' ? 'selected' : '' ?>>MoMo</option>
                    <option value="cash" <?= $filterGateway === 'cash' ? 'selected' : '' ?>>Tiền mặt</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haPayStatus">Trạng thái GD</label>
                <select id="haPayStatus" name="status" class="ha-select">
                    <option value="">Tất cả</option>
                    <?php foreach ($statusBadges as $k => $meta): ?>
                    <option value="<?= e($k) ?>" <?= $filterStatus === $k ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haPaySearch">Mã đơn / Mã GD</label>
                <input id="haPaySearch" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Tìm mã đơn, mã GD...">
            </div>
            <div style="display:flex;gap:8px">
                <button type="submit" class="ha-btn ha-btn--primary" style="flex:1"><i class="fa-solid fa-filter"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/thanh-toan/" class="ha-btn ha-btn--soft">Làm mới</a>
            </div>
        </form>
    </section>

    <!-- Ledger Table -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách giao dịch thanh toán (<?= count($rows) ?><?= (int)$summary['count'] > count($rows) ? (' / ' . (int)$summary['count']) : '' ?>)</h2>
                <p class="ha-card-sub">Số liệu KPI phía trên tổng hợp toàn bộ <?= (int)$summary['count'] ?> giao dịch khớp bộ lọc; bảng hiển thị tối đa 100 giao dịch gần nhất.</p>
            </div>
            <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Chỉ đọc đối soát</span>
        </div>
        <?php if (empty($rows)): ?>
        <div class="ha-empty">
            <i class="fa-regular fa-credit-card"></i>
            <div>Không có giao dịch thanh toán nào phù hợp bộ lọc.</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr>
                        <th>Mã GD / Thời gian</th>
                        <th>Đơn đặt phòng &amp; Khách sạn</th>
                        <th>Cổng / Nguồn</th>
                        <th class="adm-money">Giá trị đơn</th>
                        <th class="adm-money">Số tiền GD</th>
                        <th>Trạng thái &amp; Đối soát</th>
                        <th>Nội dung</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $bm = $statusBadges[(string)$row['Trang_Thai']] ?? ['label' => (string)$row['Trang_Thai'], 'bg' => '#f1f5f9', 'fg' => '#334155'];
                        $donMeta = getBookingPaymentStatusMeta((string)($row['Don_Trang_Thai_TT'] ?? 'chua_thanh_toan'), $row);
                        $gwLabel = function_exists('haGetPaymentGatewayLabel')
                            ? haGetPaymentGatewayLabel((string)$row['Cong_Thanh_Toan'])
                            : getPaymentGatewayLabel((string)$row['Cong_Thanh_Toan']);
                        $txDateFmt = function_exists('haFormatDateTime')
                            ? haFormatDateTime((string)($row['Ngay_Thanh_Toan'] ?? ''))
                            : (string)($row['Ngay_Thanh_Toan'] ?? '');
                        $stateMeta = $row['_state_meta'] ?? ['note' => '', 'severity' => 'info'];
                        $classMeta = $row['_class_meta'] ?? ['label' => 'Lịch sử', 'bg' => '#f1f5f9', 'fg' => '#475569'];
                    ?>
                    <tr>
                        <td>
                            <strong>#<?= (int)$row['Ma_Thanh_Toan'] ?></strong>
                            <?php if (!empty($row['Ma_Giao_Dich'])): ?>
                                <div style="font-size:11.5px;color:#2563eb;font-weight:700"><?= e($row['Ma_Giao_Dich']) ?></div>
                            <?php endif; ?>
                            <div style="font-size:11.2px;color:#64748b"><?= e($txDateFmt) ?></div>
                        </td>
                        <td style="white-space:nowrap">
                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$row['Ma_Dat_Phong'] ?>" style="font-weight:800;color:#0064d2;text-decoration:none;white-space:nowrap"><?= e($row['Ma_Don_Dat_Phong']) ?></a>
                            <div style="font-size:12px;color:#475569;white-space:normal"><?= e($row['Ten_Nguoi_Lien_He']) ?> · <?= e($row['Ten_Khach_San']) ?></div>
                            <div style="font-size:11px;color:#334155;font-weight:600">TT Đơn: <?= e($donMeta['label']) ?></div>
                        </td>
                        <td>
                            <div><span class="ha-badge ha-badge--slate"><?= e($gwLabel) ?></span></div>
                            <div style="margin-top:4px"><span class="ha-badge" style="background:<?= $classMeta['bg'] ?>;color:<?= $classMeta['fg'] ?>;font-size:10.5px"><?= e($classMeta['label']) ?></span></div>
                        </td>
                        <td class="adm-money" style="font-weight:500;color:#475569"><?= formatPrice((float)$row['Tong_Tien_Don']) ?></td>
                        <td class="adm-money" style="color:<?= (string)$row['Trang_Thai'] === 'thanh_cong' ? '#047857' : '#0f172a' ?>"><?= formatPrice((float)$row['So_Tien']) ?></td>
                        <td>
                            <span class="ha-badge" style="background:<?= $bm['bg'] ?>;color:<?= $bm['fg'] ?>"><?= e($bm['label']) ?></span>
                            <?php if (!empty($stateMeta['note'])): ?>
                                <div style="margin-top:4px;font-size:11px;font-weight:600;color:<?= $stateMeta['severity'] === 'danger' ? '#b91c1c' : ($stateMeta['severity'] === 'warn' ? '#b45309' : '#0369a1') ?>">
                                    <?= e($stateMeta['note']) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:12px;color:#475569;max-width:260px"><?= e((string)($row['Noi_Dung'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
