<?php
/**
 * [BC158] Hotel Admin Revenue & Statistics View (Inspired by Nhom 9 — Hinh 5.25)
 * All KPIs, refund-netted combo revenue chart, localized gateway breakdown,
 * data-classification VND breakdown & CSV export come directly from real SQL.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('haFormatDate') && is_file(__DIR__ . '/../../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
}

$payTxCount  = 0;
$gatewayRows = [];

if (!empty($targetIds)) {
    $inSql = implode(',', array_map('intval', $targetIds));
    $gwScopeFilter = '';
    if (isset($dpScopeSql, $ttScopeSql) && $dpScopeSql !== '' && $ttScopeSql !== '') {
        $gwScopeFilter = " AND {$dpScopeSql} AND {$ttScopeSql}";
    }
    $stGw = $db->prepare("
        SELECT tt.Cong_Thanh_Toan, COUNT(*) AS cnt, COALESCE(SUM(tt.So_Tien), 0) AS total_amt
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE dp.Ma_Khach_San IN ({$inSql})
          AND tt.Trang_Thai = 'thanh_cong'
          {$gwScopeFilter}
          AND DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) BETWEEN :f AND :t
        GROUP BY tt.Cong_Thanh_Toan
    ");
    $stGw->execute([':f' => $fromDate, ':t' => $toDate]);
    $gatewayRows = $stGw->fetchAll(PDO::FETCH_ASSOC);
    foreach ($gatewayRows as &$gr) {
        $payTxCount += (int)$gr['cnt'];
        $gr['gw_label'] = function_exists('haGetPaymentGatewayLabel')
            ? haGetPaymentGatewayLabel((string)$gr['Cong_Thanh_Toan'])
            : getPaymentGatewayLabel((string)$gr['Cong_Thanh_Toan']);
    }
    unset($gr);
}

$reportTitleScope = ($rawHotelId > 0 && isset($hotelsById[$rawHotelId]))
    ? (string)$hotelsById[$rawHotelId]['Ten_Khach_San']
    : ('Tổng hợp ' . count($manageableHotels) . ' khách sạn');

$revAlerts = [];
if ((int)$summary['unverified_refund_count'] > 0) {
    $revAlerts[] = [
        'key'          => 'revenue.unverified_refunds',
        'severity'     => 'action',
        'category'     => 'Hoàn tiền',
        'title'        => (int)$summary['unverified_refund_count'] . ' giao dịch hoàn tiền lịch sử (' . formatPrice($summary['unverified_refund_sum']) . ') thiếu chứng từ xác nhận',
        'cause'        => 'Hệ thống giữ nguyên bản ghi lịch sử, không tự tạo chứng từ giả và không trừ khoản chưa xác minh khỏi Thực thu thuần.',
        'count'        => (int)$summary['unverified_refund_count'],
        'action_label' => 'Tra cứu thanh toán',
        'action_url'   => BASE_URL . 'admin/thanh-toan/?status=hoan_tien',
    ];
}
if ($summary['orders_total'] > 0) {
    $clsParts = [];
    if ($classBreakdown['actual']['orders'] > 0 || $classBreakdown['actual']['collected'] > 0) {
        $clsParts[] = 'Thương mại xác minh: ' . (int)$classBreakdown['actual']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['actual']['collected']);
    }
    if ($classBreakdown['historical']['orders'] > 0 || $classBreakdown['historical']['collected'] > 0) {
        $clsParts[] = 'Dữ liệu lịch sử chưa xác minh: ' . (int)$classBreakdown['historical']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['historical']['collected']);
    }
    if ($classBreakdown['test']['orders'] > 0 || $classBreakdown['test']['collected'] > 0) {
        $clsParts[] = 'Kiểm thử / VNPay Sandbox: ' . (int)$classBreakdown['test']['orders'] . ' đơn / thực thu ' . formatPrice($classBreakdown['test']['collected']);
    }
    if (!empty($clsParts)) {
        $revAlerts[] = [
            'key'      => 'revenue.data_classification',
            'severity' => 'info',
            'category' => 'Phân loại dữ liệu',
            'title'    => 'Phân tách nguồn dữ liệu trong kỳ (không đánh đồng lịch sử / kiểm thử với thương mại)',
            'cause'    => implode(' · ', $clsParts) . ($classBreakdown['actual']['collected'] <= 0 ? ' · Thương mại xác minh: 0 ₫.' : '.'),
        ];
    }
}
?>
<div class="ha-page">
    <!-- Header + Emerald Export CSV (Hinh 5.25) -->
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div>
            <h1 style="margin:0 0 4px;font-size:22px;font-weight:800;color:#0f172a">Doanh thu – <?= e($reportTitleScope) ?></h1>
            <p style="margin:0;font-size:13.2px;color:#64748b">Theo dõi giá trị đơn hợp lệ, thực thu thuần (đã trừ hoàn tiền), công nợ còn phải thu, hoa hồng và nhật ký vận hành.</p>
        </div>
        <?php if (!empty($targetIds)): ?>
        <a href="?hotel_id=<?= (int)$rawHotelId ?>&amp;from_date=<?= urlencode($fromDate) ?>&amp;to_date=<?= urlencode($toDate) ?><?= isset($dataScope) ? ('&amp;scope=' . urlencode((string)$dataScope)) : '' ?>&amp;export=csv" class="ha-btn ha-btn--outline">
            <i class="fa-solid fa-file-csv"></i> Xuất CSV
        </a>
        <?php endif; ?>
    </div>

    <?php if (empty($manageableHotels)): ?>
    <div class="ha-card ha-empty">
        <i class="fa-solid fa-chart-simple"></i>
        <p style="margin:0">Tài khoản chưa được phân công khách sạn nào để lập báo cáo.</p>
    </div>
    <?php else: ?>

    <?php if (isset($dataScope, $scopeOptions) && is_array($scopeOptions)):
        $partnerAllowedScopes = ['operational', 'sandbox', 'internal_thesis', 'commercial_verified'];
    ?>
    <div class="ha-pill-tabs" role="tablist" aria-label="Phạm vi dữ liệu báo cáo khách sạn">
        <?php foreach ($partnerAllowedScopes as $_pSc):
            if (!isset($scopeOptions[$_pSc])) continue;
            $_pMeta = $scopeOptions[$_pSc];
            $_pUrl  = BASE_URL . 'admin/khach-san/bao-cao.php?' . http_build_query([
                'scope'     => $_pSc,
                'hotel_id'  => (int)$rawHotelId,
                'from_date' => $fromDate,
                'to_date'   => $toDate,
            ]);
            $_pAct = ((string)$dataScope === $_pSc);
        ?>
        <a href="<?= e($_pUrl) ?>" class="ha-pill-tab <?= $_pAct ? 'is-active' : '' ?>" title="<?= e((string)$_pMeta['description']) ?>">
            <span><?= e((string)$_pMeta['short_label']) ?></span>
            <?php if (isset($scopeCounts[$_pSc])): ?>
            <span class="ha-badge <?= $_pAct ? 'ha-badge--blue' : 'ha-badge--slate' ?>"><?= number_format((int)$scopeCounts[$_pSc]) ?> đơn</span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- 5 Calm Neutral KPI Cards -->
    <?php
    $haValidRoomRev = (float)($summary['valid_room_revenue'] ?? $summary['gross_booking']);
    $haValidSvcRev  = (float)($summary['valid_service_revenue'] ?? 0.0);
    $haSvcOrderCnt  = (int)($summary['service_bookings_count'] ?? 0);
    ?>
    <section class="ha-grad-grid-5">
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Tổng giá trị đơn hợp lệ</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['gross_booking']) ?></div>
            <div class="ha-grad-sub">Chưa tính đơn đã hủy / từ chối</div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Hoa hồng dự kiến</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['commission_est']) ?></div>
            <div class="ha-grad-sub">Thực nhận: <?= formatPrice($summary['commission_actual']) ?></div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Thực thu thuần</div>
            <div class="ha-grad-val" style="font-size:21px"><?= formatPrice($summary['net_collected']) ?></div>
            <div class="ha-grad-sub">Thu <?= formatPrice($summary['paid_total']) ?> − Hoàn <?= formatPrice($summary['refunded_total']) ?></div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Booking hợp lệ</div>
            <div class="ha-grad-val"><?= number_format($summary['orders_valid']) ?> <span style="font-size:15px;color:#64748b">/ <?= number_format($summary['orders_total']) ?></span></div>
            <div class="ha-grad-sub">Tỷ lệ hủy: <?= $summary['cancel_rate'] ?>%</div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Thanh toán thành công</div>
            <div class="ha-grad-val"><?= number_format($payTxCount) ?></div>
            <div class="ha-grad-sub"><?= (int)($summary['review_count'] ?? 0) > 0 ? ('Đánh giá: ' . number_format((float)$summary['avg_rating'], 1) . '/' . ((float)$summary['avg_rating'] > 5.0 ? '10' : '5') . ' ★') : 'Chưa có đánh giá' ?></div>
        </div>
    </section>

    <!-- [BC172 + BC173 / WR-HA-022] Room vs Service vs Incidental Revenue Breakdown Strip -->
    <?php
    $haIncTotal = (float)($summary['incidental_total'] ?? 0.0);
    $haIncPaid  = (float)($summary['incidental_paid'] ?? 0.0);
    $haIncUnp   = (float)($summary['incidental_unpaid'] ?? 0.0);
    ?>
    <section class="ha-card ha-card--tight">
        <div class="adm-stat-strip-4" style="gap:10px">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Doanh thu Phòng (đơn hợp lệ)</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a;font-variant-numeric:tabular-nums"><?= formatPrice($haValidRoomRev) ?></div>
                <div style="font-size:11.5px;color:#64748b">Còn phải thu: <?= formatPrice($summary['pending_receivable']) ?></div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Doanh thu Dịch vụ đi kèm</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a;font-variant-numeric:tabular-nums"><?= formatPrice($haValidSvcRev) ?></div>
                <div style="font-size:11.5px;color:#64748b"><?= number_format($haSvcOrderCnt) ?> đơn có dịch vụ (<?= $summary['gross_booking'] > 0 ? number_format(($haValidSvcRev / $summary['gross_booking']) * 100, 1) : '0.0' ?>% GMV)</div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Phụ thu phát sinh tại quầy</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a;font-variant-numeric:tabular-nums"><?= formatPrice($haIncTotal) ?></div>
                <div style="font-size:11.5px;color:#64748b">Đã thu: <?= formatPrice($haIncPaid) ?> · Chưa thu: <?= formatPrice($haIncUnp) ?> (tách ngoài HH OTA)</div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Kỳ hoạt động &amp; Thương mại XN</div>
                <div class="ha-field-val" style="font-size:17px;color:#0f172a;font-variant-numeric:tabular-nums"><?= number_format(count($dailySeries ?? [])) ?> ngày</div>
                <div style="font-size:11.5px;color:#64748b">Thương mại XN: <?= formatPrice($classBreakdown['actual']['collected'] ?? 0) ?></div>
            </div>
        </div>
    </section>

    <!-- Data Classification & Refund Reconciliation Notices -->
    <?php if (!empty($revAlerts) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($revAlerts, ['max_visible' => 3]) ?>
    <?php endif; ?>

    <!-- Filter Bar (Hinh 5.25) -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/khach-san/bao-cao.php" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;justify-content:space-between">
            <?php if (isset($dataScope)): ?>
            <input type="hidden" name="scope" value="<?= e((string)$dataScope) ?>">
            <?php endif; ?>
            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:end;flex:1">
                <div style="min-width:210px">
                    <label class="ha-label" for="haRptHotelId">Phạm vi khách sạn</label>
                    <select id="haRptHotelId" name="hotel_id" class="ha-select">
                        <option value="0" <?= $rawHotelId === 0 ? 'selected' : '' ?>>Tất cả KS được giao (<?= count($manageableHotels) ?>)</option>
                        <?php foreach ($manageableHotels as $mh): ?>
                        <option value="<?= (int)$mh['Ma_Khach_San'] ?>" <?= (int)$mh['Ma_Khach_San'] === $rawHotelId ? 'selected' : '' ?>>
                            #<?= (int)$mh['Ma_Khach_San'] ?> · <?= e($mh['Ten_Khach_San']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haRptFromDate">Từ ngày</label>
                    <input id="haRptFromDate" type="date" name="from_date" class="ha-input" value="<?= e($fromDate) ?>">
                </div>
                <div>
                    <label class="ha-label" for="haRptToDate">Đến ngày</label>
                    <input id="haRptToDate" type="date" name="to_date" class="ha-input" value="<?= e($toDate) ?>">
                </div>
                <div>
                    <label class="ha-label" for="haRptDailyMode">Bảng chi tiết ngày</label>
                    <select id="haRptDailyMode" name="daily_mode" class="ha-select">
                        <option value="activity" <?= ($dailyMode ?? 'activity') === 'activity' ? 'selected' : '' ?>>Ngày có đơn / GD</option>
                        <option value="all_with_occ" <?= ($dailyMode ?? 'activity') === 'all_with_occ' ? 'selected' : '' ?>>Gồm ngày có tồn phòng</option>
                    </select>
                </div>
                <div style="display:flex;gap:8px">
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-filter"></i> Lọc</button>
                    <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php" class="ha-btn ha-btn--soft">Xóa lọc</a>
                </div>
            </div>
            <div class="ha-badge ha-badge--slate" style="padding:7px 12px">
                <i class="fa-regular fa-calendar"></i>
                <?= function_exists('haFormatDateRange') ? haFormatDateRange($fromDate, $toDate, ' – ') : (dateVN($fromDate) . ' – ' . dateVN($toDate)) ?>
            </div>
        </form>
        <?php
        $haPresetRanges = [
            'Hôm nay'   => [date('Y-m-d'), date('Y-m-d')],
            '7 ngày'    => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
            '30 ngày'   => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
            'Tháng này' => [date('Y-m-01'), date('Y-m-t')],
            'Năm nay'   => [date('Y-01-01'), date('Y-12-31')],
        ];
        ?>
        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:10px;padding-top:10px;border-top:1px solid #f1f5f9">
            <span style="font-size:11.8px;font-weight:700;color:#64748b">Lọc nhanh theo kỳ:</span>
            <?php foreach ($haPresetRanges as $_hpLbl => $_hpDates):
                $_hpAct  = ($fromDate === $_hpDates[0] && $toDate === $_hpDates[1]);
                $_hpHref = BASE_URL . 'admin/khach-san/bao-cao.php?' . http_build_query([
                    'scope'      => $dataScope ?? 'operational',
                    'hotel_id'   => (int)$rawHotelId,
                    'from_date'  => $_hpDates[0],
                    'to_date'    => $_hpDates[1],
                    'daily_mode' => $dailyMode ?? 'activity',
                ]);
            ?>
            <a href="<?= e($_hpHref) ?>" class="ha-btn ha-btn--sm <?= $_hpAct ? 'ha-btn--primary' : 'ha-btn--soft' ?>" style="padding:4px 10px;font-size:11.5px"><?= e($_hpLbl) ?></a>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Dual Charts Row (Hinh 5.25: Combo Revenue Chart + Payment Gateway Breakdown) -->
    <div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:18px" class="ha-rev-charts-grid">
        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Biểu đồ doanh thu &amp; thực thu thuần theo tháng</h2>
                    <p class="ha-card-sub">So sánh tổng giá trị đơn hợp lệ (cột xanh dương) với thực thu thanh toán đã trừ hoàn tiền (đường xanh ngọc).</p>
                </div>
            </div>
            <?php if (empty($monthlySeries)): ?>
            <div class="ha-empty" style="padding:36px 12px">
                <i class="fa-solid fa-chart-column"></i>
                <div>Không có dữ liệu giao dịch trong khoảng thời gian đã chọn.</div>
            </div>
            <?php else: ?>
            <div style="height:280px;position:relative">
                <canvas id="haRevComboChart"></canvas>
            </div>
            <?php
            $haMonthlyMax = 0.0;
            foreach ($monthlySeries as $_msRow) {
                $haMonthlyMax = max($haMonthlyMax, (float)($_msRow['thuc_thu'] ?? 0), (float)($_msRow['gia_tri_don'] ?? 0));
            }
            if ($haMonthlyMax <= 0.0):
            ?>
            <div style="margin-top:8px;font-size:12px;color:#64748b;text-align:center">
                <i class="fa-solid fa-circle-info" style="color:#64748b;margin-right:4px"></i>Chưa phát sinh doanh thu quy đổi trong khoảng thời gian đã chọn (thang đo mặc định tính theo VNĐ nguyên).
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="ha-card">
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">Phân loại theo cổng thanh toán</h2>
                    <p class="ha-card-sub">Các giao dịch thanh toán thành công trong kỳ.</p>
                </div>
            </div>
            <?php if (empty($gatewayRows)): ?>
            <div class="ha-empty" style="padding:36px 12px">
                <i class="fa-solid fa-chart-pie"></i>
                <div>Chưa có giao dịch thanh toán thành công trong kỳ.</div>
            </div>
            <?php else: ?>
            <div style="height:220px;position:relative">
                <canvas id="haGatewayPieChart"></canvas>
            </div>
            <div style="margin-top:10px;display:flex;flex-direction:column;gap:5px;font-size:12px">
                <?php foreach ($gatewayRows as $gr): ?>
                <div style="display:flex;justify-content:space-between;color:#334155">
                    <strong><?= e((string)$gr['gw_label']) ?> (<?= (int)$gr['cnt'] ?> GD)</strong>
                    <span style="color:#059669;font-weight:800"><?= formatPrice((float)$gr['total_amt']) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- Detailed Hotel Revenue Breakdown Table -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title">Chi tiết doanh thu theo khách sạn (<?= count($hotelBreakdown) ?>)</h2>
        </div>
        <div class="ha-table-wrap">
            <table class="ha-table ha-table--compact ha-table--hotel-rev">
                <thead>
                    <tr>
                        <th style="min-width:155px">Khách sạn</th>
                        <th style="width:94px">Trạng thái</th>
                        <th style="text-align:center;width:74px">Đơn<br>(HL/Tổng)</th>
                        <th class="adm-money">Tiền phòng</th>
                        <th class="adm-money">Dịch vụ</th>
                        <th class="adm-money">Giá trị đơn</th>
                        <th class="adm-money">Thực thu thuần</th>
                        <th class="adm-money">Còn phải thu</th>
                        <th class="adm-money">Hoa hồng<br>(DK / TN)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hotelBreakdown as $hb):
                        $hid  = (int)$hb['Ma_Khach_San'];
                        $netH = max(0.0, (float)$hb['da_thu'] - (float)$hb['da_hoan']);
                        $recH = (float)($hb['con_phai_thu'] ?? 0);
                        $hhDk = (float)($hb['hoa_hong'] ?? 0);
                        $hhTn = (float)($hb['hoa_hong_thuc_nhan'] ?? 0);
                        $rmValH  = (float)($hb['phong_gia_tri'] ?? $hb['tong_gia_tri']);
                        $svcValH = (float)($hb['dich_vu_gia_tri'] ?? 0);
                    ?>
                    <tr>
                        <td>
                            <div style="display:flex;align-items:center;gap:7px">
                                <?= renderAdminHotelThumbHtml($coverMap[$hid] ?? null, (string)$hb['Ten_Khach_San'], 36, 28) ?>
                                <div style="min-width:0;line-height:1.3">
                                    <strong style="font-size:11.8px">#<?= $hid ?> · <?= e($hb['Ten_Khach_San']) ?></strong>
                                    <div style="font-size:10.8px;color:#d97706"><?= (int)$hb['So_Sao'] ?> ★</div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?= function_exists('haRenderEntityStatusBadge') ? haRenderEntityStatusBadge((string)$hb['Trang_Thai'], 'hotel') : '<span class="ha-badge ha-badge--green">' . e($hb['Trang_Thai']) . '</span>' ?>
                        </td>
                        <td class="ha-num-cell" style="text-align:center"><strong><?= (int)$hb['don_hop_le'] ?></strong> / <?= (int)$hb['so_don'] ?></td>
                        <td class="ha-num-cell adm-money" style="font-weight:500"><?= formatPrice($rmValH) ?></td>
                        <td class="ha-num-cell adm-money" style="font-weight:600;color:#334155"><?= formatPrice($svcValH) ?></td>
                        <td class="ha-num-cell adm-money"><?= formatPrice((float)$hb['tong_gia_tri']) ?></td>
                        <td class="ha-num-cell adm-money" style="color:#047857"><?= formatPrice($netH) ?></td>
                        <td class="ha-num-cell adm-money" style="color:<?= $recH > 0 ? '#b45309' : '#64748b' ?>"><?= formatPrice($recH) ?></td>
                        <td class="ha-num-cell adm-money" style="color:#334155">
                            <div><?= formatPrice($hhDk) ?></div>
                            <div style="font-size:10.8px;color:#64748b;font-weight:600">/ <?= formatPrice($hhTn) ?></div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- [BC173 / WR-HA-022] Daily Revenue, Occupancy & Room/Service/Incidental Breakdown Table -->
    <section class="ha-card" id="haDailyBreakdownCard">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-calendar-day" style="color:#0284c7;margin-right:6px"></i>Bảng chi tiết doanh thu &amp; công suất từng ngày (<?= number_format(count($dailySeries ?? [])) ?> ngày)</h2>
                <p class="ha-card-sub">Chi tiết từng ngày trong khoảng lọc: số đơn, tỷ lệ lấp đầy phòng, tiền phòng, dịch vụ, phụ thu tại quầy, thực thu thuần và hoa hồng.</p>
            </div>
            <?php if (!empty($dailySeries)): ?>
            <a href="?hotel_id=<?= (int)$rawHotelId ?>&amp;from_date=<?= urlencode($fromDate) ?>&amp;to_date=<?= urlencode($toDate) ?><?= isset($dataScope) ? ('&amp;scope=' . urlencode((string)$dataScope)) : '' ?>&amp;daily_mode=<?= urlencode($dailyMode ?? 'activity') ?>&amp;export=csv_daily" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                <i class="fa-solid fa-file-csv"></i> Xuất CSV theo ngày
            </a>
            <?php endif; ?>
        </div>
        <?php if (empty($dailySeries)): ?>
        <div class="ha-empty" style="padding:24px 12px">
            <i class="fa-regular fa-calendar-xmark"></i>
            <div>Không phát sinh giao dịch hoặc đặt phòng từng ngày trong khoảng lọc đã chọn.</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table ha-table--compact">
                <thead>
                    <tr>
                        <th>Ngày</th>
                        <th style="text-align:center">Booking (HL / Tổng)</th>
                        <th style="text-align:center">Công suất</th>
                        <th class="adm-money">Tiền phòng</th>
                        <th class="adm-money">Dịch vụ</th>
                        <th class="adm-money">Phụ thu quầy</th>
                        <th class="adm-money">Thực thu thuần</th>
                        <th class="adm-money">Hoa hồng (DK / TN)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($dailySeries, 0, 60) as $dr):
                        $haDayLbl = function_exists('haFormatDate') ? haFormatDate((string)$dr['ngay']) : date('d/m/Y', strtotime((string)$dr['ngay']));
                    ?>
                    <tr>
                        <td style="white-space:nowrap;font-weight:700"><?= e($haDayLbl) ?></td>
                        <td style="text-align:center;white-space:nowrap">
                            <strong><?= (int)$dr['don_hop_le'] ?></strong> / <?= (int)$dr['so_don'] ?>
                            <?php if ((int)$dr['don_huy'] > 0): ?>
                                <span style="color:#dc2626;font-size:11px">(<?= (int)$dr['don_huy'] ?> hủy)</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;white-space:nowrap">
                            <?php if ($dr['ty_le_lap_day'] !== null): ?>
                                <span class="ha-badge <?= $dr['ty_le_lap_day'] >= 70 ? 'ha-badge--green' : ($dr['ty_le_lap_day'] > 0 ? 'ha-badge--blue' : 'ha-badge--slate') ?>" title="<?= (int)$dr['phong_da_dat'] ?> / <?= (int)$dr['tong_phong_mo'] ?> phòng">
                                    <?= number_format((float)$dr['ty_le_lap_day'], 1) ?>%
                                </span>
                            <?php else: ?>
                                <span style="color:#94a3b8">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="adm-money" style="font-weight:500"><?= formatPrice((float)$dr['phong_gia_tri']) ?></td>
                        <td class="adm-money" style="font-weight:600;color:#334155"><?= formatPrice((float)$dr['dich_vu_gia_tri']) ?></td>
                        <td class="adm-money" style="font-weight:500;color:#475569"><?= formatPrice((float)$dr['phu_thu_phat_sinh']) ?></td>
                        <td class="adm-money" style="color:#047857"><?= formatPrice((float)$dr['thuc_thu']) ?></td>
                        <td class="adm-money" style="font-size:11.6px;color:#334155"><?= formatPrice((float)$dr['hoa_hong_dk']) ?> / <span style="color:#64748b"><?= formatPrice((float)$dr['hoa_hong_tn']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($dailySeries) > 60): ?>
        <div style="font-size:11.8px;color:#64748b;margin-top:8px">Hiển thị 60 ngày gần nhất. Nhấn <strong>Xuất CSV theo ngày</strong> để tải đầy đủ <?= number_format(count($dailySeries)) ?> ngày.</div>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Audit Logs Table -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i>Lịch sử thao tác Giá, Tồn phòng, Chính sách &amp; vận hành lưu trú (PMS) (<?= count($auditLogs) ?>)</h2>
        </div>
        <?php if (empty($auditLogs)): ?>
        <p style="margin:0;color:#64748b;font-size:13px">Chưa có lịch sử thao tác nào trong phạm vi khách sạn này.</p>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr><th>Thời điểm</th><th>Loại thao tác</th><th>Khách sạn</th><th>Nội dung thay đổi</th><th>Người thực hiện</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($auditLogs as $lg):
                        $logTime = function_exists('haFormatDateTime') ? haFormatDateTime((string)$lg['Thoi_Gian']) : (string)$lg['Thoi_Gian'];
                    ?>
                    <tr>
                        <td style="white-space:nowrap;font-size:12px"><?= e($logTime) ?></td>
                        <td><span class="ha-badge <?= (string)$lg['Loai'] === 'Vận hành lưu trú (PMS)' ? 'ha-badge--purple' : 'ha-badge--blue' ?>"><?= e((string)$lg['Loai']) ?></span></td>
                        <td style="font-weight:600">#<?= (int)$lg['Ma_Khach_San'] ?> · <?= e((string)$lg['Ten_Khach_San']) ?></td>
                        <td style="font-size:12.5px"><?= e(function_exists('admFormatEmbeddedIsoDates') ? admFormatEmbeddedIsoDates((string)$lg['Chi_Tiet']) : (string)$lg['Chi_Tiet']) ?></td>
                        <td style="font-size:12px"><?= e((string)$lg['Nguoi_Thuc_Hien']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<style>
@media (max-width: 1024px) {
    .ha-rev-charts-grid { grid-template-columns: 1fr !important; }
}
</style>

<?php if (!empty($monthlySeries) || !empty($gatewayRows)): ?>
<script src="<?= BASE_URL ?>assets/js/vendor/chart.umd.min.js"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    if (typeof Chart === 'undefined') return;
    var charts = [];
    var rows = <?= json_encode($monthlySeries, JSON_UNESCAPED_UNICODE) ?>;
    var c1 = document.getElementById('haRevComboChart');
    if (c1 && rows.length) {
        var netVals = rows.map(function (r) { return Math.round(Number(r.thuc_thu) || 0); });
        var gmvVals = rows.map(function (r) { return Math.round(Number(r.gia_tri_don) || 0); });
        var maxVnd  = Math.max.apply(null, netVals.concat(gmvVals, [0]));
        var yScale  = {
            beginAtZero: true,
            grid: { color: '#f1f5f9' },
            ticks: {
                precision: 0,
                callback: function (v) { return Math.round(Number(v) || 0).toLocaleString('vi-VN') + ' đ'; }
            }
        };
        if (maxVnd <= 0) {
            yScale.suggestedMax = 1000000;
            yScale.ticks.stepSize = 250000;
        }
        charts.push(new Chart(c1, {
            type: 'bar',
            data: {
                labels: rows.map(function (r) {
                    var p = String(r.thang || '').split('-');
                    return p.length === 2 ? (p[1] + '/' + p[0]) : r.thang;
                }),
                datasets: [
                    {
                        type: 'line',
                        label: 'Thực thu thuần (₫)',
                        data: netVals,
                        borderColor: '#0D9488',
                        backgroundColor: 'rgba(13, 148, 136, 0.10)',
                        pointBackgroundColor: '#0D9488',
                        pointRadius: 3.5,
                        fill: true,
                        tension: 0.35,
                        borderWidth: 2.5
                    },
                    {
                        type: 'bar',
                        label: 'Tổng giá trị đơn hợp lệ (₫)',
                        data: gmvVals,
                        backgroundColor: 'rgba(0, 100, 210, 0.84)',
                        borderRadius: 6,
                        maxBarThickness: 42
                    }
                ]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return ctx.dataset.label + ': ' + Math.round(Number(ctx.parsed.y) || 0).toLocaleString('vi-VN') + ' ₫';
                            }
                        }
                    }
                },
                scales: { y: yScale }
            }
        }));
    }

    var gw = <?= json_encode($gatewayRows, JSON_UNESCAPED_UNICODE) ?>;
    var c2 = document.getElementById('haGatewayPieChart');
    if (c2 && gw.length) {
        var pieChart = new Chart(c2, {
            type: 'doughnut',
            data: {
                labels: gw.map(function (g) { return String(g.gw_label || g.Cong_Thanh_Toan || ''); }),
                datasets: [{
                    data: gw.map(function (g) { return Math.round(Number(g.total_amt) || 0); }),
                    backgroundColor: ['#0064D2', '#0D9488', '#64748B', '#D97706'],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return (ctx.label || '') + ': ' + Math.round(Number(ctx.parsed) || 0).toLocaleString('vi-VN') + ' ₫';
                            }
                        }
                    }
                }
            }
        });
        if (typeof charts !== 'undefined') charts.push(pieChart);
    }
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () {
            if (typeof charts !== 'undefined') {
                charts.forEach(function (ch) { ch.resize(); });
            }
        });
    }
})();
</script>
<?php endif; ?>
