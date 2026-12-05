<?php
/**
 * [BC158] Hotel Admin Commission Reconciliation View (Inspired by Nhom 9 — Hinh 5.23)
 * Strictly read-only for Hotel Admin. Uses full SQL aggregates synced to active filters,
 * excludes cancelled bookings from valid commission base, fixes Projected/Realized label order,
 * and surfaces transparent missing-rate alerts without fabricating rates.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('haFormatDate') && is_file(__DIR__ . '/../../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
}

$sum             = $reportData['summary'];
$scopePaidAmt    = (float)($sum['scope_paid_amt'] ?? 0);
$scopeRefAmt     = (float)($sum['scope_refunded_amt'] ?? 0);
$scopeValidBase  = (float)($sum['co_so_tinh_valid'] ?? 0);
$scopeCancelBase = (float)($sum['co_so_tinh_cancelled'] ?? 0);
$commActual      = (float)($sum['thuc_nhan'] ?? 0);
$commEst         = (float)($sum['du_kien'] ?? 0);
$partnerNetEst   = max(0.0, ($scopePaidAmt - $scopeRefAmt) - $commActual);
$cfgHotels       = (int)($sum['configured_hotels_count'] ?? 0);
$totScopeHotels  = (int)($sum['total_scope_hotels_count'] ?? 0);
$unconfHotels    = max(0, $totScopeHotels - $cfgHotels);
$missValidCnt    = (int)($sum['missing_rate_valid_count'] ?? 0);

$commAlerts = [];
if ($unconfHotels > 0) {
    $commAlerts[] = [
        'key'      => 'commission.unconfigured_hotels',
        'severity' => 'missing_data',
        'category' => 'Hoa hồng',
        'title'    => $unconfHotels . '/' . $totScopeHotels . ' khách sạn trong phạm vi chưa được cấu hình tỷ lệ hoa hồng',
        'cause'    => ($missValidCnt > 0 ? "Có {$missValidCnt} đơn hợp lệ chưa có tỷ lệ chiết khấu hiệu lực nên Hoa hồng dự kiến và Hoa hồng thực nhận đang ghi nhận 0 ₫. " : '')
            . 'Tỷ lệ hoa hồng do Quản trị viên hoặc Vận hành BookingOne thiết lập theo hợp đồng hợp tác; đối tác chỉ xem đối soát và hệ thống không tự gán tỷ lệ giả định.',
        'count'    => $missValidCnt > 0 ? $missValidCnt : $unconfHotels,
    ];
}
if ((int)($sum['cancelled_count'] ?? 0) > 0) {
    $commAlerts[] = [
        'key'      => 'commission.cancelled_excluded',
        'severity' => 'info',
        'category' => 'Đối soát',
        'title'    => 'Đã loại trừ ' . (int)$sum['cancelled_count'] . ' đơn đã hủy (' . formatPrice($scopeCancelBase) . ') khỏi Cơ sở tính hoa hồng hợp lệ',
        'cause'    => 'Đơn đã hủy không phát sinh doanh thu ròng nên không tính vào cơ sở chia sẻ hoa hồng (' . formatPrice($scopeValidBase) . ' trên ' . (int)$sum['valid_count'] . ' đơn hợp lệ).',
        'count'    => (int)$sum['cancelled_count'],
    ];
}
?>
<div class="ha-page">
    <!-- Top Header Card (Hinh 5.23) -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-file-invoice-dollar"></i> ĐỐI SOÁT HOA HỒNG</span>
            <h1>Đối soát hoa hồng nền tảng</h1>
            <p>Theo dõi tỷ lệ hoa hồng, hoa hồng dự kiến/thực nhận và kỳ đối soát theo phạm vi khách sạn được giao. Không tự sinh tỷ lệ hoa hồng giả.</p>
        </div>
        <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:14px;padding:12px 18px;text-align:right;min-width:210px">
            <div style="font-size:11.5px;font-weight:700;color:#047857">Hoa hồng thực nhận (đủ điều kiện)</div>
            <div style="font-size:23px;font-weight:900;color:#059669"><?= formatPrice($commActual) ?></div>
            <div style="font-size:11px;color:#065f46">Dự kiến theo giá trị đơn: <?= formatPrice($commEst) ?></div>
        </div>
    </section>

    <!-- 5-Metric Financial Separation Strip -->
    <section class="ha-grad-grid-5">
        <div class="ha-grad-kpi ha-grad--blue">
            <div class="ha-grad-lbl">Cơ sở tính hoa hồng (đơn hợp lệ)</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($scopeValidBase) ?></div>
            <div class="ha-grad-sub"><?= (int)$sum['valid_count'] ?> đơn hợp lệ / <?= (int)$sum['count'] ?> tổng đơn</div>
        </div>
        <div class="ha-grad-kpi ha-grad--emerald">
            <div class="ha-grad-lbl">Tiền thực thu (theo bộ lọc)</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($scopePaidAmt) ?></div>
            <div class="ha-grad-sub">Chỉ tính giao dịch thành công</div>
        </div>
        <div class="ha-grad-kpi ha-grad--coral">
            <div class="ha-grad-lbl">Tiền đã hoàn (đã xác nhận)</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($scopeRefAmt) ?></div>
            <div class="ha-grad-sub">Theo chứng từ hoàn tiền hợp lệ</div>
        </div>
        <div class="ha-grad-kpi ha-grad--orange">
            <div class="ha-grad-lbl">Hoa hồng thực nhận</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($commActual) ?></div>
            <div class="ha-grad-sub">Dự kiến: <?= formatPrice($commEst) ?> · Cấu hình: <?= $cfgHotels ?>/<?= $totScopeHotels ?> KS</div>
        </div>
        <div class="ha-grad-kpi ha-grad--teal">
            <div class="ha-grad-lbl">Thực thu sau hoa hồng</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($partnerNetEst) ?></div>
            <div class="ha-grad-sub">Chờ chi kỳ: <?= formatPrice($settlementData['pending_payout_total']) ?></div>
        </div>
    </section>

    <?php if (!empty($commAlerts) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($commAlerts, ['max_visible' => 3, 'heading' => 'Trạng thái cấu hình & đối soát hoa hồng']) ?>
    <?php endif; ?>

    <!-- Filter Bar (Hinh 5.23) -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/hoa-hong/" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end">
            <div>
                <label class="ha-label">Khách sạn</label>
                <select name="hotel_id" class="ha-select">
                    <option value="0">Tất cả KS được giao</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Từ ngày</label>
                <input type="date" name="from_date" class="ha-input" value="<?= e($filters['from_date']) ?>">
            </div>
            <div>
                <label class="ha-label">Đến ngày</label>
                <input type="date" name="to_date" class="ha-input" value="<?= e($filters['to_date']) ?>">
            </div>
            <div>
                <label class="ha-label">Trạng thái ghi nhận</label>
                <select name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach (['chua_cau_hinh', 'chua_du_dieu_kien', 'du_kien_dat_coc', 'du_dieu_kien', 'da_huy_hoac_hoan'] as $sc):
                        $sm = getCommissionStatusMeta($sc);
                    ?>
                    <option value="<?= $sc ?>" <?= $filters['status'] === $sc ? 'selected' : '' ?>><?= e($sm['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex;gap:8px">
                <button type="submit" class="ha-btn ha-btn--primary" style="flex:1"><i class="fa-solid fa-filter"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-btn ha-btn--soft">Làm mới</a>
            </div>
        </form>
    </section>

    <!-- Commission Cards / Ledger (Hinh 5.23 style) -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Chi tiết hoa hồng theo đơn đặt phòng (<?= count($reportData['rows']) ?><?= (int)$sum['count'] > count($reportData['rows']) ? (' / ' . (int)$sum['count']) : '' ?>)</h2>
                <p class="ha-card-sub">Cơ sở tính: Tiền phòng trước thuế + Dịch vụ − Giảm giá (không cộng thêm vào giá khách trả; ghi nhận theo tiền thực thu ròng khi có tỷ lệ hiệu lực).</p>
            </div>
            <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Quyền xem đối soát</span>
        </div>

        <?php if (empty($reportData['rows'])): ?>
        <div class="ha-empty">
            <i class="fa-solid fa-percent"></i>
            <div>Không có bản ghi hoa hồng nào phù hợp bộ lọc.</div>
        </div>
        <?php else: ?>
            <?php foreach ($reportData['rows'] as $row):
                $cm = getCommissionStatusMeta((string)$row['Trang_Thai_Ghi_Nhan']);
                $baseVal = (float)$row['Co_So_Tinh'];
                $hhEst   = (float)$row['Tien_Hoa_Hong_Du_Kien'];
                $hhAct   = (float)$row['Tien_Hoa_Hong_Thuc_Nhan'];
                $rateStr = $row['Ty_Le_Hoa_Hong'] !== null ? number_format((float)$row['Ty_Le_Hoa_Hong'], 1) . '%' : 'Chưa cấu hình';
                $isCancelled = ((string)($row['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
                $stayRange = function_exists('haFormatDateRange')
                    ? haFormatDateRange($row['Ngay_Nhan_Phong'] ?? null, $row['Ngay_Tra_Phong'] ?? null)
                    : '';
            ?>
            <div class="ha-recon-item" <?= $isCancelled ? 'style="opacity:0.78"' : '' ?>>
                <div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$row['Ma_Dat_Phong'] ?>" style="font-weight:800;color:#2563eb;text-decoration:none;font-size:14px"><?= e($row['Ma_Don_Dat_Phong']) ?></a>
                        <?php if (function_exists('haRenderBookingStatusBadge')): ?>
                            <?= haRenderBookingStatusBadge((string)($row['Trang_Thai_Dat_Phong'] ?? '')) ?>
                        <?php endif; ?>
                    </div>
                    <div style="font-weight:700;color:#0f172a;margin:3px 0"><?= e($row['Ten_Khach_San']) ?><?= $stayRange !== '' && $stayRange !== '—' ? (' · ' . e($stayRange)) : '' ?></div>
                    <div style="font-size:12px;color:#64748b">
                        Cơ sở tính: <strong><?= formatPrice($baseVal) ?></strong><?= $isCancelled ? ' <em>(đơn đã hủy — không tính vào tổng hợp lệ)</em>' : '' ?> · Tỷ lệ hoa hồng: <strong><?= e($rateStr) ?></strong>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
                    <div style="text-align:right">
                        <div style="font-size:11px;color:#64748b;font-weight:700">Dự kiến / Thực nhận</div>
                        <div style="font-size:14.5px;font-weight:900;color:#0284c7">
                            <?= formatPrice($hhEst) ?>
                            <span style="font-size:12.5px;color:#059669;font-weight:800"> / <?= formatPrice($hhAct) ?></span>
                        </div>
                    </div>
                    <span class="ha-badge" style="background:<?= $cm['bg'] ?>;color:<?= $cm['fg'] ?>"><?= e($cm['label']) ?></span>
                    <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$row['Ma_Dat_Phong'] ?>" class="ha-btn ha-btn--sm ha-btn--primary">Chi tiết</a>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <!-- Settlement Periods & Rate History -->
    <div class="ha-grid-2">
        <section class="ha-card">
            <div class="ha-card-head">
                <h2 class="ha-card-title">Kỳ quyết toán hoa hồng</h2>
                <span style="font-size:12px;color:#059669;font-weight:700">Đã quyết toán: <?= formatPrice($settlementData['settled_total']) ?></span>
            </div>
            <?php if (empty($settlementData['periods'])): ?>
            <p style="margin:0;color:#64748b;font-size:13px">Chưa có kỳ quyết toán hoa hồng nào được tạo cho phạm vi khách sạn này.</p>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table">
                    <thead><tr><th>Kỳ / KS</th><th>Thuần</th><th>Hoa hồng</th><th>Trạng thái</th></tr></thead>
                    <tbody>
                        <?php foreach ($settlementData['periods'] as $per):
                            $sm = getSettlementStatusMeta((string)$per['Trang_Thai']);
                            $pRange = function_exists('haFormatDateRange')
                                ? haFormatDateRange($per['Tu_Ngay'] ?? null, $per['Den_Ngay'] ?? null)
                                : (e($per['Tu_Ngay']) . ' → ' . e($per['Den_Ngay']));
                        ?>
                        <tr>
                            <td><strong>Kỳ #<?= (int)$per['Ma_Ky_Quyet_Toan'] ?></strong><div style="font-size:11px;color:#64748b"><?= e($per['Ten_Khach_San']) ?> (<?= e($pRange) ?>)</div></td>
                            <td><?= formatPrice((float)$per['Doanh_Thu_Thuan']) ?></td>
                            <td><strong><?= formatPrice((float)$per['Tong_Hoa_Hong_Phai_Quyet_Toan']) ?></strong></td>
                            <td><span class="ha-badge" style="background:<?= $sm['bg'] ?>;color:<?= $sm['fg'] ?>"><?= e($sm['label']) ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>

        <section class="ha-card">
            <div class="ha-card-head">
                <h2 class="ha-card-title">Lịch sử tỷ lệ hoa hồng áp dụng</h2>
            </div>
            <?php if (empty($rateHistory)): ?>
            <p style="margin:0;color:#64748b;font-size:13px">Chưa có lịch sử thay đổi tỷ lệ hoa hồng trong phạm vi đang chọn.</p>
            <?php else: ?>
            <div class="ha-table-wrap">
                <table class="ha-table">
                    <thead><tr><th>Khách sạn</th><th>Tỷ lệ</th><th>Hiệu lực</th></tr></thead>
                    <tbody>
                        <?php foreach ($rateHistory as $rh):
                            $chgDt = function_exists('haFormatDateTime') ? haFormatDateTime($rh['Ngay_Thay_Doi'] ?? null) : (string)$rh['Ngay_Thay_Doi'];
                            $effDt = function_exists('haFormatDate') ? haFormatDate($rh['Ngay_Hieu_Luc'] ?? null) : (string)$rh['Ngay_Hieu_Luc'];
                        ?>
                        <tr>
                            <td><strong><?= e($rh['Ten_Khach_San']) ?></strong><div style="font-size:11px;color:#64748b"><?= e($chgDt) ?></div></td>
                            <td><?= $rh['Ty_Le_Cu'] !== null ? $rh['Ty_Le_Cu'] . '%' : 'Mới' ?> → <strong><?= e($rh['Ty_Le_Moi']) ?>%</strong></td>
                            <td><?= e($effDt) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>
</div>
