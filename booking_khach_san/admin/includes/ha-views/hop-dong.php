<?php
/**
 * [BC158] Hotel Admin Partner Contracts View (BookingOne-specific module, aligned with Admin v2)
 * Strictly scoped to active Hotel Switcher selection, displays clean dd/mm/yyyy dates,
 * localized payment policies, transparent empty-state diagnostics (without fabricating contracts),
 * and safe partner e-sign & PDF export actions.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('haFormatDate') && is_file(__DIR__ . '/../../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
}

$contractAlerts = [];
$pendingSignCnt = 0;
foreach ($contracts as $_c) {
    if ((string)($_c['Trang_Thai_Hop_Dong'] ?? '') === 'cho_doi_tac_ky') {
        $pendingSignCnt++;
    }
}
if ($pendingSignCnt > 0) {
    $contractAlerts[] = [
        'key'      => 'contracts.pending_sign',
        'severity' => 'action',
        'category' => 'Hợp đồng',
        'title'    => "Có {$pendingSignCnt} hợp đồng hợp tác chờ người đại diện khách sạn xem xét và ký kết điện tử",
        'cause'    => 'Vui lòng mở bản PDF kiểm tra kỹ điều khoản, tỷ lệ hoa hồng và thời hạn hiệu lực trước khi xác nhận ký kết.',
        'count'    => $pendingSignCnt,
    ];
} elseif (empty($contracts)) {
    $contractAlerts[] = [
        'key'      => 'contracts.none_in_scope',
        'severity' => 'info',
        'category' => 'Hợp đồng',
        'title'    => 'Chưa phát sinh hợp đồng hợp tác điện tử chính thức trong phạm vi đang chọn',
        'cause'    => 'Các khách sạn hiện đang sử dụng hồ sơ vận hành nội bộ/kiểm thử (chưa có số hợp đồng thương mại điện tử). Hệ thống không tự tạo hợp đồng giả.',
        'count'    => 0,
    ];
}
?>
<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-file-contract"></i> HỢP ĐỒNG ĐỐI TÁC</span>
            <h1>Hợp đồng hợp tác đối tác BookingOne</h1>
            <p>Xem điều khoản hợp đồng, tỷ lệ hoa hồng, hiệu lực hợp tác, ký chấp thuận điện tử và tải bản PDF chính thức theo phạm vi khách sạn được phân công.</p>
        </div>
        <span class="ha-badge ha-badge--blue"><?= count($contracts) ?> hợp đồng trong phạm vi</span>
    </section>

    <?php if ($actionSuccess): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div><?php endif; ?>
    <?php if ($actionError): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div><?php endif; ?>

    <?php if (!empty($contractAlerts) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($contractAlerts, ['max_visible' => 2]) ?>
    <?php endif; ?>

    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title">Danh sách hợp đồng hợp tác điện tử</h2>
            <span class="ha-badge ha-badge--slate">Chỉ đối tác được ủy quyền mới có thể ký kết</span>
        </div>

        <?php if (empty($contracts)): ?>
        <div class="ha-empty">
            <i class="fa-solid fa-file-signature"></i>
            <div style="font-weight:700;color:#334155;margin-bottom:4px">Chưa có hợp đồng hợp tác điện tử nào cho phạm vi khách sạn đang chọn</div>
            <div style="font-size:12.8px">Khi Quản trị viên hoặc Nhân viên vận hành BookingOne soạn và gửi hợp đồng, bản hợp đồng sẽ xuất hiện tại đây để đối tác xem chi tiết, ký kết điện tử và xuất PDF chính thức.</div>
        </div>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:12px">
            <?php foreach ($contracts as $c):
                $cm = getPartnerContractStatusMeta((string)$c['Trang_Thai_Hop_Dong']);
                $effRange = function_exists('haFormatDateRange')
                    ? haFormatDateRange($c['Ngay_Bat_Dau'] ?? null, $c['Ngay_Ket_Thuc'] ?? null)
                    : (e($c['Ngay_Bat_Dau']) . ' → ' . e($c['Ngay_Ket_Thuc']));
                $payPolLabel = function_exists('getContractPaymentPolicyLabel')
                    ? getContractPaymentPolicyLabel((string)($c['Chinh_Sach_Thanh_Toan'] ?? ''))
                    : (string)($c['Chinh_Sach_Thanh_Toan'] ?? '');
                $signTime = !empty($c['Ngay_Doi_Tac_Ky'])
                    ? (function_exists('haFormatDateTime') ? haFormatDateTime((string)$c['Ngay_Doi_Tac_Ky']) : (string)$c['Ngay_Doi_Tac_Ky'])
                    : '';
                $dateLifecycle = function_exists('evaluateContractDateLifecycle')
                    ? evaluateContractDateLifecycle($c)
                    : null;
            ?>
            <div class="ha-recon-item">
                <div style="display:flex;align-items:center;gap:12px">
                    <?= renderAdminHotelThumbHtml($hdCoverMap[(int)($c['Ma_Khach_San'] ?? 0)] ?? null, (string)$c['Ten_Khach_San'], 56, 42) ?>
                    <div>
                        <div style="font-weight:800;color:#0064d2;font-size:14.5px;white-space:nowrap"><?= e($c['So_Hop_Dong']) ?></div>
                        <div style="font-weight:700;color:#0f172a"><?= e($c['Ten_Khach_San']) ?> · <?= e($c['Ten_Phap_Nhan']) ?></div>
                        <div style="font-size:12px;color:#64748b">
                            Hoa hồng: <strong><?= number_format((float)$c['Ty_Le_Hoa_Hong'], 1) ?>%</strong> ·
                            Thanh toán: <strong><?= e($payPolLabel) ?></strong> ·
                            Hiệu lực: <?= e($effRange) ?>
                            <?php if (!empty($c['Ngay_Doi_Tac_Ky'])): ?>
                                · <span style="color:#059669;font-weight:700">Đã ký: <?= e((string)$c['Ten_Nguoi_Ky_Doi_Tac']) ?> (<?= e($signTime) ?>)</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <span class="ha-badge" style="background:<?= $cm['bg'] ?>;color:<?= $cm['fg'] ?>"><?= e($cm['label']) ?></span>
                    <?php if ($dateLifecycle !== null && !empty($dateLifecycle['label'])): ?>
                    <span class="ha-badge <?= e((string)($dateLifecycle['badge_class'] ?? 'ha-badge--slate')) ?>" title="<?= e((string)($dateLifecycle['detail'] ?? '')) ?>"><?= e((string)$dateLifecycle['label']) ?></span>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/export-hop-dong-pdf.php?id=<?= (int)$c['Ma_Hop_Dong'] ?>" target="_blank" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                        <i class="fa-solid fa-file-pdf"></i> Xem / Xuất PDF
                    </a>
                    <?php if ((string)$c['Trang_Thai_Hop_Dong'] === 'cho_doi_tac_ky'): ?>
                    <form method="POST" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="contract_action" value="partner_sign">
                        <input type="hidden" name="contract_id" value="<?= (int)$c['Ma_Hop_Dong'] ?>">
                        <label for="haContractSigner_<?= (int)$c['Ma_Hop_Dong'] ?>" class="sr-only">Họ tên người ký hợp đồng</label>
                        <input id="haContractSigner_<?= (int)$c['Ma_Hop_Dong'] ?>" type="text" name="signer_name" class="ha-input" style="width:170px;padding:6px 9px" required minlength="3" placeholder="Họ tên người ký">
                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">Chấp thuận &amp; Ký</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if (!empty($partnerScopeProfiles)): ?>
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Trạng thái hồ sơ pháp lý &amp; số hợp đồng theo khách sạn (<?= count($partnerScopeProfiles) ?>)</h2>
                <p class="ha-card-sub">Đối chiếu trực tiếp hồ sơ đối tác gắn với từng khách sạn trong phạm vi quản lý.</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr>
                        <th>Khách sạn</th>
                        <th>Đơn vị đối tác</th>
                        <th>Số hợp đồng thương mại</th>
                        <th>Trạng thái xác minh hồ sơ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($partnerScopeProfiles as $pp):
                        $soHd = trim((string)($pp['So_Hop_Dong'] ?? ''));
                        $verSt = (string)($pp['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh');
                        $verLabel = function_exists('haGetDataVerifyLabel') ? haGetDataVerifyLabel($verSt) : $verSt;
                        $verCls = ($verSt === 'da_xac_minh') ? 'ha-badge--green' : 'ha-badge--amber';
                    ?>
                    <tr>
                        <td><strong>#<?= (int)$pp['Ma_Khach_San'] ?> · <?= e((string)$pp['Ten_Khach_San']) ?></strong></td>
                        <td><?= e((string)($pp['Ten_Doi_Tac'] ?? 'Chưa liên kết đối tác')) ?></td>
                        <td>
                            <?php if ($soHd !== ''): ?>
                                <strong style="color:#0369a1"><?= e($soHd) ?></strong>
                            <?php else: ?>
                                <span style="color:#64748b;font-style:italic">Chưa gắn số hợp đồng thương mại</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="ha-badge <?= $verCls ?>"><?= e($verLabel) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>
