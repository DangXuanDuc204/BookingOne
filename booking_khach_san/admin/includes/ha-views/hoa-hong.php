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

// [BC172 / WR-HA-021] Flash message & uploaded commission payment proofs list (scoped strictly to allowed/filtered hotels)
$commProofFlash = null;
if (!empty($_SESSION['ha_comm_proof_flash']) && is_array($_SESSION['ha_comm_proof_flash'])) {
    $commProofFlash = $_SESSION['ha_comm_proof_flash'];
    unset($_SESSION['ha_comm_proof_flash']);
}
$commProofItems = [];
$commProofDir   = function_exists('getSecurePartnerDocsDirectory')
    ? (getSecurePartnerDocsDirectory() . '/commission_proofs')
    : (dirname(__DIR__, 4) . '/storage_secure_partner_docs/commission_proofs');
$commProofHotelMap = [];
foreach ($hotels as $_hp) {
    $commProofHotelMap[(int)$_hp['Ma_Khach_San']] = (string)$_hp['Ten_Khach_San'];
}
$commProofScanIds = ($filters['hotel_id'] > 0 && isset($commProofHotelMap[(int)$filters['hotel_id']]))
    ? [(int)$filters['hotel_id']]
    : array_keys($commProofHotelMap);
foreach ($commProofScanIds as $_scanHid) {
    $mfPath = $commProofDir . '/manifest_ks' . (int)$_scanHid . '.jsonl';
    if (!is_file($mfPath) || !is_readable($mfPath)) {
        continue;
    }
    $lines = @file($mfPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        continue;
    }
    foreach ($lines as $ln) {
        $rec = json_decode($ln, true);
        if (!is_array($rec) || empty($rec['file'])) {
            continue;
        }
        $safeFn = basename((string)$rec['file']);
        if (!is_file($commProofDir . '/' . $safeFn)) {
            continue;
        }
        $rec['file']       = $safeFn;
        $rec['hotel_name'] = $commProofHotelMap[(int)$_scanHid] ?? ('KS #' . (int)$_scanHid);
        $commProofItems[]  = $rec;
    }
}
usort($commProofItems, static fn(array $a, array $b): int => strcmp((string)($b['uploaded_at'] ?? ''), (string)($a['uploaded_at'] ?? '')));
$commProofItems = array_slice($commProofItems, 0, 20);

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
    <!-- Top Header Card -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-file-invoice-dollar"></i> ĐỐI SOÁT HOA HỒNG</span>
            <h1>Đối soát hoa hồng nền tảng</h1>
            <p>Theo dõi tỷ lệ hoa hồng, hoa hồng dự kiến/thực nhận và kỳ đối soát theo phạm vi khách sạn được giao. Không tự sinh tỷ lệ hoa hồng giả.</p>
        </div>
        <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Chỉ đọc đối soát · <?= $cfgHotels ?>/<?= $totScopeHotels ?> KS đã cấu hình</span>
    </section>

    <?php if (!empty($commProofFlash)): ?>
    <div class="ha-alert <?= ($commProofFlash['type'] ?? '') === 'success' ? 'ha-alert--success' : 'ha-alert--error' ?>">
        <i class="fa-solid <?= ($commProofFlash['type'] ?? '') === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
        <span><?= e((string)($commProofFlash['message'] ?? '')) ?></span>
    </div>
    <?php endif; ?>

    <!-- 5-Metric Calm Neutral Financial Strip -->
    <section class="ha-grad-grid-5">
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Cơ sở tính hoa hồng (đơn hợp lệ)</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($scopeValidBase) ?></div>
            <div class="ha-grad-sub"><?= (int)$sum['valid_count'] ?> đơn hợp lệ / <?= (int)$sum['count'] ?> tổng đơn</div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Tiền thực thu (theo bộ lọc)</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($scopePaidAmt) ?></div>
            <div class="ha-grad-sub">Chỉ tính giao dịch thành công</div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Tiền đã hoàn (đã xác nhận)</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($scopeRefAmt) ?></div>
            <div class="ha-grad-sub">Theo chứng từ hoàn tiền hợp lệ</div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Hoa hồng thực nhận</div>
            <div class="ha-grad-val" style="font-size:19px"><?= formatPrice($commActual) ?></div>
            <div class="ha-grad-sub">Dự kiến: <?= formatPrice($commEst) ?> · Cấu hình: <?= $cfgHotels ?>/<?= $totScopeHotels ?> KS</div>
        </div>
        <div class="ha-grad-kpi">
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
                <label class="ha-label" for="haCommHotel">Khách sạn</label>
                <select id="haCommHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả KS được giao</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haCommFrom">Từ ngày</label>
                <input id="haCommFrom" type="date" name="from_date" class="ha-input" value="<?= e($filters['from_date']) ?>">
            </div>
            <div>
                <label class="ha-label" for="haCommTo">Đến ngày</label>
                <input id="haCommTo" type="date" name="to_date" class="ha-input" value="<?= e($filters['to_date']) ?>">
            </div>
            <div>
                <label class="ha-label" for="haCommStatus">Trạng thái ghi nhận</label>
                <select id="haCommStatus" name="status" class="ha-select">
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
                    <thead><tr><th>Kỳ / KS</th><th class="adm-money">Thuần</th><th class="adm-money">Hoa hồng</th><th>Trạng thái</th></tr></thead>
                    <tbody>
                        <?php foreach ($settlementData['periods'] as $per):
                            $sm = getSettlementStatusMeta((string)$per['Trang_Thai']);
                            $pRange = function_exists('haFormatDateRange')
                                ? haFormatDateRange($per['Tu_Ngay'] ?? null, $per['Den_Ngay'] ?? null)
                                : (e($per['Tu_Ngay']) . ' → ' . e($per['Den_Ngay']));
                        ?>
                        <tr>
                            <td><strong>Kỳ #<?= (int)$per['Ma_Ky_Quyet_Toan'] ?></strong><div style="font-size:11px;color:#64748b"><?= e($per['Ten_Khach_San']) ?> (<?= e($pRange) ?>)</div></td>
                            <td class="adm-money" style="font-weight:500"><?= formatPrice((float)$per['Doanh_Thu_Thuan']) ?></td>
                            <td class="adm-money"><?= formatPrice((float)$per['Tong_Hoa_Hong_Phai_Quyet_Toan']) ?></td>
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

    <!-- [BC172 / WR-HA-021] Upload chứng từ thanh toán / đối soát hoa hồng -->
    <section id="commissionProofCard" class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-file-arrow-up" style="color:#2563eb;margin-right:6px"></i> Tải lên chứng từ chuyển khoản hoa hồng</h2>
                <p class="ha-card-sub">Nộp ảnh biên lai / ủy nhiệm chi chuyển khoản đối soát hoa hồng (JPG, PNG, WEBP ≤ 5MB). Tệp được kiểm tra định dạng thực tế, mã hóa lại an toàn (xóa EXIF) và lưu ngoài webroot.</p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= count($commProofItems) ?> chứng từ đã nộp</span>
        </div>

        <?php if (empty($hotels)): ?>
            <p style="margin:0;color:#64748b;font-size:13px">Tài khoản của bạn chưa có khách sạn được phân công để nộp chứng từ đối soát.</p>
        <?php else:
            $defaultProofHid = $filters['hotel_id'] > 0 ? (int)$filters['hotel_id'] : (int)$hotels[0]['Ma_Khach_San'];
        ?>
        <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/hoa-hong/upload-chung-tu.php"
              style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:16px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

            <div>
                <label class="ha-label" for="haCommProofHotel">Khách sạn *</label>
                <select id="haCommProofHotel" name="ma_khach_san" required class="ha-select">
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $defaultProofHid ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haCommProofPeriod">Kỳ quyết toán (nếu đã có)</label>
                <select id="haCommProofPeriod" name="ma_ky_quyet_toan" class="ha-select">
                    <option value="0">Chứng từ đối soát chung theo khách sạn</option>
                    <?php foreach ($settlementData['periods'] as $per): ?>
                    <option value="<?= (int)$per['Ma_Ky_Quyet_Toan'] ?>">
                        Kỳ #<?= (int)$per['Ma_Ky_Quyet_Toan'] ?> · #<?= (int)$per['Ma_Khach_San'] ?> (<?= formatPrice((float)$per['Tong_Hoa_Hong_Phai_Quyet_Toan']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haCommProofCode">Mã chứng từ / Mã giao dịch *</label>
                <input id="haCommProofCode" type="text" name="ma_chung_tu" required minlength="3" maxlength="80" class="ha-input" placeholder="VD: UNC-202612-001">
            </div>
            <div>
                <label class="ha-label" for="haCommProofAmount">Số tiền chuyển khoản (VNĐ)</label>
                <input id="haCommProofAmount" type="number" name="so_tien_chuyen" min="0" step="1000" class="ha-input" placeholder="VD: 1500000">
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="inpCommProofFile">Ảnh biên lai / Ủy nhiệm chi (JPG, PNG, WEBP ≤ 5MB) *</label>
                <input type="file" id="inpCommProofFile" name="proof_file" accept=".jpg,.jpeg,.png,.webp" required style="font-size:13px">
                <div id="commProofPreviewBox" style="display:none;margin-top:8px;padding:10px;background:#fff;border:1.5px dashed #0064d2;border-radius:10px;align-items:center;gap:12px">
                    <img id="commProofPreviewImg" src="<?= e(haGetTransparentImagePlaceholderUri()) ?>" alt="Xem trước chứng từ" style="width:110px;height:76px;object-fit:cover;border-radius:8px;border:1px solid #cbd5e1">
                    <div style="font-size:12.2px;color:#334155">
                        <div style="font-weight:800;color:#0064d2"><i class="fa-solid fa-eye"></i> Xem trước chứng từ trước khi nộp</div>
                        <div id="commProofPreviewMeta" style="color:#475569;margin-top:2px"></div>
                    </div>
                </div>
            </div>
            <div style="grid-column:1 / -1;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                <label for="haCommProofNote" class="sr-only">Ghi chú đối soát chứng từ</label>
                <input id="haCommProofNote" type="text" name="ghi_chu" maxlength="200" class="ha-input" style="flex:1;min-width:220px" placeholder="Ghi chú đối soát (VD: Chuyển khoản hoa hồng đợt 1 tháng 12/2026)...">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-cloud-arrow-up"></i> Nộp chứng từ đối soát</button>
            </div>
        </form>
        <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
        function previewCommProofImg(inp) {
            var box = document.getElementById('commProofPreviewBox');
            var img = document.getElementById('commProofPreviewImg');
            var meta = document.getElementById('commProofPreviewMeta');
            if (!box || !img || !inp.files || !inp.files[0]) { if (box) box.style.display = 'none'; return; }
            var f = inp.files[0];
            var reader = new FileReader();
            reader.onload = function (ev) {
                img.src = ev.target.result;
                if (meta) meta.textContent = f.name + ' (' + Math.round(f.size / 1024) + ' KB · ' + (f.type || 'image') + ')';
                box.style.display = 'flex';
            };
            reader.readAsDataURL(f);
        }
        (function () {
            var fInp = document.getElementById('inpCommProofFile');
            if (fInp) fInp.addEventListener('change', function () { previewCommProofImg(fInp); });
        })();
        </script>
        <?php endif; ?>

        <?php if (empty($commProofItems)): ?>
        <div class="ha-empty" style="padding:18px">
            <i class="fa-regular fa-file-image"></i>
            <div>Chưa có chứng từ chuyển khoản hoa hồng nào được tải lên trong phạm vi khách sạn này.</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr>
                        <th>Thời điểm nộp</th>
                        <th>Khách sạn / Kỳ</th>
                        <th>Mã chứng từ</th>
                        <th class="adm-money">Số tiền</th>
                        <th>Ghi chú &amp; Tệp chứng từ</th>
                        <th style="text-align:right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($commProofItems as $cp):
                        $cpTime = function_exists('haFormatDateTime') ? haFormatDateTime((string)($cp['uploaded_at'] ?? '')) : (string)($cp['uploaded_at'] ?? '');
                        $cpHash = (string)($cp['sha256'] ?? '');
                    ?>
                    <tr>
                        <td style="white-space:nowrap"><?= e($cpTime) ?></td>
                        <td>
                            <strong>#<?= (int)($cp['hotel_id'] ?? 0) ?> · <?= e((string)($cp['hotel_name'] ?? '')) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= !empty($cp['period_id']) ? ('Kỳ quyết toán #' . (int)$cp['period_id']) : 'Đối soát chung' ?></div>
                        </td>
                        <td><span class="ha-badge ha-badge--blue"><?= e((string)($cp['ref_code'] ?? '')) ?></span></td>
                        <td class="adm-money"><?= isset($cp['amount_vnd']) && $cp['amount_vnd'] !== null ? formatPrice((float)$cp['amount_vnd']) : '—' ?></td>
                        <td>
                            <?php if (!empty($cp['note'])): ?>
                            <div style="font-size:12px;color:#0f172a;font-weight:600"><?= e((string)$cp['note']) ?></div>
                            <?php endif; ?>
                            <div style="font-size:11.2px;color:#64748b;margin-top:2px" <?= $cpHash !== '' ? ('title="Mã kiểm toàn tệp: ' . e(substr($cpHash, 0, 16)) . '…"') : '' ?>>
                                <i class="fa-solid fa-shield-halved" style="color:#047857;margin-right:3px"></i>Tệp ảnh xác thực · <?= round(((int)($cp['size_bytes'] ?? 0)) / 1024, 1) ?> KB
                            </div>
                        </td>
                        <td style="text-align:right;white-space:nowrap">
                            <a href="<?= BASE_URL ?>admin/hoa-hong/upload-chung-tu.php?view=<?= urlencode((string)$cp['file']) ?>" target="_blank" rel="noopener" class="ha-btn ha-btn--sm ha-btn--outline">
                                <i class="fa-solid fa-eye"></i> Xem ảnh
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
