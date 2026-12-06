<?php
/**
 * [BC157 & BC158] Hotel Admin Operational Stock Planner Grid View (Inspired by Nhom 9 — Hinh 5.21)
 * Room types × dates visual grid backed by real PHONG_TON & LICH_SU_TON_PHONG data.
 * Features: unified Fri–Sat weekend rule, localized badges, dd/mm/yyyy dates,
 * dynamic inventory & pricing-sync alerts, inline validation, atomic multi-cell rollback,
 * and recent inventory change audit log.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

// Phạm vi khách sạn đã được kiểm tra 403 & đồng bộ với Hotel Switcher ở controller admin/ton-phong/index.php
$filterHotelId = $activeScopeHid;
$scopeHotelIds = $filterHotelId > 0
    ? [$filterHotelId]
    : array_map(static fn($h) => (int)$h['Ma_Khach_San'], $manageableHotels);

$daysSpan = (int)($_GET['days'] ?? 7);
if (!in_array($daysSpan, [7, 14], true)) {
    $daysSpan = 7;
}
if (!isset($_GET['view_end']) || isset($_GET['days'])) {
    $viewEnd = date('Y-m-d', strtotime($viewStart . ' +' . ($daysSpan - 1) . ' days'));
}
$planDates = getInclusiveDateRange($viewStart, $viewEnd, 14);
if (empty($planDates)) {
    $viewStart = date('Y-m-d');
    $viewEnd   = date('Y-m-d', strtotime('+6 days'));
    $planDates = getInclusiveDateRange($viewStart, $viewEnd, 14);
}
$effectiveDaysSpan = count($planDates) <= 7 ? 7 : 14;

$planRooms = [];
foreach ($manageableRooms as $rm) {
    if ($filterHotelId > 0 && (int)$rm['Ma_Khach_San'] !== $filterHotelId) {
        continue;
    }
    $planRooms[] = $rm;
}

// Fetch bed/status meta for left column display
$roomMetaById = [];
$planRoomIds  = [];
if (!empty($planRooms)) {
    $planRoomIds = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $planRooms);
    $ridsSql = implode(',', $planRoomIds);
    $stMeta  = $db->query("SELECT Ma_Loai_Phong, Loai_Giuong, Trang_Thai FROM LOAI_PHONG WHERE Ma_Loai_Phong IN ($ridsSql)");
    foreach ($stMeta->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $roomMetaById[(int)$m['Ma_Loai_Phong']] = $m;
    }
}

$gridMatrix = [];
$statOpen = 0; $statLow = 0; $statFull = 0; $statStop = 0; $statEmpty = 0;
foreach ($planRooms as $rm) {
    $rid = (int)$rm['Ma_Loai_Phong'];
    $cal = getRoomInventoryCalendar($db, $rid, $viewStart, $viewEnd);
    $map = [];
    foreach ($cal as $row) {
        $map[$row['ngay']] = $row;
        if (empty($row['has_record'])) {
            $statEmpty++;
        } elseif ((int)$row['dung_ban'] === 1) {
            $statStop++;
        } elseif ((int)$row['so_phong_con_trong'] <= 0) {
            $statFull++;
        } elseif ((int)$row['so_phong_con_trong'] <= 2) {
            $statLow++;
        } else {
            $statOpen++;
        }
    }
    $gridMatrix[$rid] = $map;
}

// Dynamic Inventory Alerts (14-day or visible span) + Pricing-sync check
$invAlertSummary = getHotelInventoryAlertsSummary($db, $scopeHotelIds, max(14, count($planDates)), $viewStart);
$pageAlerts      = $invAlertSummary['alerts'] ?? [];
if (!empty($scopeHotelIds) && function_exists('getHotelPricingCoverageSummary')) {
    try {
        $priceCov = getHotelPricingCoverageSummary($db, $scopeHotelIds, count($planDates), $viewStart);
        $hardMissPrice = (int)($priceCov['hard_missing_slots'] ?? 0);
        if ($hardMissPrice > 0) {
            $pageAlerts[] = [
                'key'          => 'inventory.price_missing_sync',
                'severity'     => 'critical',
                'category'     => 'Đồng bộ giá & tồn',
                'title'        => 'Có ' . $hardMissPrice . ' ô ngày đang có tồn phòng nhưng hoàn toàn thiếu giá bán',
                'cause'        => 'Khách hàng sẽ không thể đặt trực tuyến các đêm thiếu giá kể cả khi còn phòng trống.',
                'count'        => $hardMissPrice,
                'action_label' => 'Thiết lập giá phòng',
                'action_url'   => BASE_URL . 'admin/gia-phong/' . ($filterHotelId > 0 ? '?hotel_id=' . $filterHotelId : ''),
            ];
        }
    } catch (Throwable $e) {
        // Keep resilient if pricing module is in transition
    }
}

$invHistory = !empty($planRoomIds) ? getRecentInventoryHistory($db, $planRoomIds, 20) : [];

$dowFullVn = [1 => 'THỨ 2', 2 => 'THỨ 3', 3 => 'THỨ 4', 4 => 'THỨ 5', 5 => 'THỨ 6', 6 => 'THỨ 7', 7 => 'CN'];
$prevStart = date('Y-m-d', strtotime($viewStart . ' -' . count($planDates) . ' days'));
$nextStart = date('Y-m-d', strtotime($viewStart . ' +' . count($planDates) . ' days'));
$wkRuleLbl = function_exists('haGetWeekendRuleLabel') ? haGetWeekendRuleLabel() : 'Đêm cuối tuần (Thứ 6 – Thứ 7)';
$fmtDate   = static fn(?string $v): string => function_exists('haFormatDate') ? haFormatDate($v) : ($v ? date('d/m/Y', strtotime($v)) : '—');
$fmtDt     = static fn(?string $v): string => function_exists('haFormatDateTime') ? haFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');
$fmtRange  = static fn(?string $s, ?string $e): string => function_exists('haFormatDateRange') ? haFormatDateRange($s, $e) : ($fmtDate($s) . ' → ' . $fmtDate($e));
$isWkNight = static function (string $d): bool {
    if (function_exists('haIsWeekendNight')) {
        return haIsWeekendNight($d);
    }
    if (function_exists('isWeekendStayDate')) {
        return isWeekendStayDate($d);
    }
    $dow = (int)date('N', strtotime($d));
    return $dow === 5 || $dow === 6;
};
?>
<div class="ha-page">
    <?php if (empty($manageableHotels)): ?>
    <div class="ha-alert ha-alert--warn">
        <i class="fa-solid fa-triangle-exclamation" style="margin-top:2px;font-size:16px"></i>
        <div>
            <div style="font-size:14.5px;font-weight:800;margin-bottom:2px">Tài khoản chưa được phân công khách sạn quản lý</div>
            <div style="font-weight:500">Vui lòng liên hệ Quản trị viên BookingOne để được phân công cơ sở lưu trú trước khi vận hành lịch tồn phòng.</div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Top Legend + Date Navigation Bar (Hinh 5.21) -->
    <section class="ha-card ha-card--tight" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div class="ha-inv-legend">
            <span class="ha-legend-pill ha-legend--open"><i class="fa-solid fa-circle"></i> Còn phòng (<?= $statOpen ?>)</span>
            <span class="ha-legend-pill ha-legend--low"><i class="fa-solid fa-circle"></i> Sắp hết (<?= $statLow ?>)</span>
            <span class="ha-legend-pill ha-legend--full"><i class="fa-solid fa-circle"></i> Hết phòng (<?= $statFull ?>)</span>
            <span class="ha-legend-pill ha-legend--stopped"><i class="fa-solid fa-circle"></i> Dừng bán (<?= $statStop ?>)</span>
            <span class="ha-legend-pill ha-legend--empty"><i class="fa-solid fa-circle"></i> Chưa khởi tạo (<?= $statEmpty ?>)</span>
            <span class="ha-legend-pill" style="background:#fff7ed;color:#c2410c;border:1px solid #fed7aa" title="Quy chuẩn đồng bộ với Lịch giá phòng"><i class="fa-solid fa-moon"></i> <?= e($wkRuleLbl) ?></span>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <form method="GET" action="<?= BASE_URL ?>admin/ton-phong/" style="display:inline-flex;flex-wrap:wrap;gap:6px;align-items:center">
                <label for="haInvHotelSel" class="sr-only">Chọn khách sạn xem tồn phòng</label>
                <select id="haInvHotelSel" name="hotel_id" class="ha-select" style="width:auto;padding:6px 10px;font-size:12.5px" data-auto-submit="1">
                    <option value="0">Tất cả KS (<?= count($manageableHotels) ?>)</option>
                    <?php foreach ($manageableHotels as $mh): ?>
                    <option value="<?= (int)$mh['Ma_Khach_San'] ?>" <?= (int)$mh['Ma_Khach_San'] === $filterHotelId ? 'selected' : '' ?>>
                        #<?= (int)$mh['Ma_Khach_San'] ?> · <?= e($mh['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <label for="haInvViewStart" class="sr-only">Ngày bắt đầu lịch tồn phòng</label>
                <input id="haInvViewStart" type="date" name="view_start" class="ha-input" style="width:auto;padding:6px 9px;font-size:12.5px" value="<?= e($viewStart) ?>">
                <label for="haInvDaysSel" class="sr-only">Số ngày hiển thị</label>
                <select id="haInvDaysSel" name="days" class="ha-select" style="width:auto;padding:6px 9px;font-size:12.5px">
                    <option value="7" <?= $effectiveDaysSpan === 7 ? 'selected' : '' ?>>7 ngày</option>
                    <option value="14" <?= $effectiveDaysSpan === 14 ? 'selected' : '' ?>>14 ngày</option>
                </select>
                <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">Xem</button>
            </form>
            <a href="<?= BASE_URL ?>admin/ton-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($prevStart) ?>&days=<?= $effectiveDaysSpan ?>" class="ha-btn ha-btn--sm ha-btn--soft" title="Khoảng ngày trước"><i class="fa-solid fa-chevron-left"></i></a>
            <a href="<?= BASE_URL ?>admin/ton-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($nextStart) ?>&days=<?= $effectiveDaysSpan ?>" class="ha-btn ha-btn--sm ha-btn--soft" title="Khoảng ngày tiếp theo"><i class="fa-solid fa-chevron-right"></i></a>
            <?php if (!empty($planRooms)): ?>
            <button type="button" class="ha-btn ha-btn--sm ha-btn--outline" data-ha-modal-open="haBulkInvModal">
                <i class="fa-solid fa-sliders"></i> Cập nhật khoảng ngày
            </button>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div id="invSuccessAlert" class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div id="invErrorAlert" class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <!-- Dynamic Standardized Inventory Coverage & Sync Alerts -->
    <?php if (!empty($planRooms) && function_exists('haRenderAlertStack')): ?>
        <?= haRenderAlertStack($pageAlerts, [
            'max_visible'     => 3,
            'all_clear_title' => 'Tồn phòng sẵn sàng mở bán trong giai đoạn ' . $fmtRange($viewStart, $viewEnd),
            'all_clear_cause' => 'Tất cả ' . (int)$invAlertSummary['active_room_types'] . ' hạng phòng đang hoạt động đều có lịch tồn xác thực'
                . (!empty($invAlertSummary['max_stock_date']) ? (' (mở đến ngày ' . $fmtDate((string)$invAlertSummary['max_stock_date']) . ').') : '.'),
        ]) ?>
    <?php endif; ?>

    <?php if (empty($planRooms)): ?>
    <section class="ha-card ha-empty">
        <i class="fa-solid fa-calendar-days"></i>
        <div style="font-weight:700;color:#334155">Chưa có loại phòng nào trong phạm vi khách sạn đang chọn.</div>
    </section>
    <?php else: ?>

    <!-- ═══ PLANNER GRID CARD (Hinh 5.21) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow" style="margin-bottom:4px">VẬN HÀNH TỒN PHÒNG · <?= e($fmtRange($viewStart, $viewEnd)) ?></span>
                <h1 class="ha-card-title" style="font-size:20px">Lịch vận hành tồn phòng</h1>
            </div>
            <div style="font-size:12.4px;color:#64748b;text-align:right">
                Chỉnh trực tiếp tổng phòng, số bảo trì/chặn và trạng thái dừng bán theo từng ngày.<br>
                <span style="color:#0369a1;font-weight:600">Bảo vệ: Tổng phòng ≥ Đã đặt + Bảo trì/Chặn và ≤ Tổng phòng vật lý (Số đã đặt chỉ đọc).</span>
            </div>
        </div>

        <form method="POST" action="<?= BASE_URL ?>admin/ton-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($viewStart) ?>&days=<?= $effectiveDaysSpan ?>" id="haPlannerGridForm">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_planner_grid">
            <input type="hidden" name="view_start" value="<?= e($viewStart) ?>">
            <input type="hidden" name="view_end" value="<?= e($viewEnd) ?>">

            <div class="ha-planner-scroll">
                <table class="ha-planner-table">
                    <thead>
                        <tr>
                            <th style="text-align:left;padding:8px 12px;font-size:12px;color:#475569;min-width:185px">Loại phòng</th>
                            <?php foreach ($planDates as $d):
                                $ts   = strtotime($d);
                                $dowN = (int)date('N', $ts);
                                $isWk = $isWkNight($d);
                            ?>
                            <th class="ha-plan-day-th <?= $isWk ? 'is-weekend' : '' ?>" title="<?= e($fmtDate($d)) ?><?= $isWk ? ' · ' . e($wkRuleLbl) : '' ?>">
                                <div class="ha-plan-dow"><?= e($dowFullVn[$dowN] ?? '') ?></div>
                                <div class="ha-plan-date"><?= date('d/m', $ts) ?></div>
                            </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($planRooms as $rm):
                            $rid     = (int)$rm['Ma_Loai_Phong'];
                            $physMax = max(1, (int)($rm['So_Luong_Phong'] ?? 1));
                            $rmMeta  = $roomMetaById[$rid] ?? [];
                            $rmSt    = (string)($rmMeta['Trang_Thai'] ?? ($rm['LP_Trang_Thai'] ?? 'active'));
                            $rmBadge = function_exists('haRenderEntityStatusBadge')
                                ? haRenderEntityStatusBadge($rmSt, 'room')
                                : '<span class="ha-badge ha-badge--slate">' . e($rmSt === 'active' ? 'Đang hoạt động' : ($rmSt === 'pending' ? 'Chờ kiểm duyệt' : 'Ngừng bán')) . '</span>';
                        ?>
                        <tr>
                            <td class="ha-plan-room-td">
                                <div style="font-size:14px;font-weight:800;color:#0f172a;margin-bottom:4px"><?= e($rm['Ten_Loai_Phong']) ?></div>
                                <div style="font-size:11.5px;color:#64748b;margin-bottom:3px">
                                    <i class="fa-solid fa-hotel" style="color:#0284c7"></i> <?= e($rm['Ten_Khach_San']) ?>
                                </div>
                                <?php if (!empty($rmMeta['Loai_Giuong'])): ?>
                                <div style="font-size:11.5px;color:#475569;margin-bottom:4px">
                                    <i class="fa-solid fa-bed" style="color:#64748b"></i> <?= e($rmMeta['Loai_Giuong']) ?>
                                </div>
                                <?php endif; ?>
                                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:5px;margin-top:4px">
                                    <?= $rmBadge ?>
                                    <span style="font-size:11px;font-weight:700;color:#475569">Tối đa <?= $physMax ?> phòng</span>
                                </div>
                            </td>

                            <?php foreach ($planDates as $d):
                                $row = $gridMatrix[$rid][$d] ?? null;
                                $has = $row && !empty($row['has_record']);
                                $tong   = $has ? (int)$row['tong_so_phong'] : '';
                                $booked = $has ? (int)$row['so_phong_da_dat'] : 0;
                                $hold   = $has ? (int)($row['so_phong_giu_cho'] ?? 0) : 0;
                                $conf   = $has ? (int)($row['so_phong_da_xac_nhan'] ?? 0) : 0;
                                $block  = $has ? (int)($row['so_phong_bao_tri'] ?? 0) : 0;
                                $avail  = $has ? (int)$row['so_phong_con_trong'] : 0;
                                $stop   = $has ? ((int)$row['dung_ban'] === 1) : false;

                                if (!$has) {
                                    $cellCls = 'ha-inv-cell--empty';
                                    $stText  = 'Chưa khởi tạo';
                                } elseif ($stop) {
                                    $cellCls = 'ha-inv-cell--stopped';
                                    $stText  = 'Dừng bán';
                                } elseif ($avail <= 0) {
                                    $cellCls = 'ha-inv-cell--full';
                                    $stText  = 'Hết phòng';
                                } elseif ($avail <= 2) {
                                    $cellCls = 'ha-inv-cell--low';
                                    $stText  = 'Sắp hết';
                                } else {
                                    $cellCls = 'ha-inv-cell--open';
                                    $stText  = 'Còn phòng';
                                }
                            ?>
                            <td class="ha-inv-cell <?= $cellCls ?>" data-inv-cell data-booked="<?= $booked ?>" data-max="<?= $physMax ?>" data-has-record="<?= $has ? '1' : '0' ?>">
                                <div class="ha-inv-status-hdr" data-inv-status><?= e($stText) ?></div>
                                <div class="ha-inv-mini-grid">
                                    <?php $invCellKey = $rid . '_' . str_replace('-', '', $d); ?>
                                    <div class="ha-inv-mini-box">
                                        <label for="invTong_<?= e($invCellKey) ?>">TỔNG</label>
                                        <input id="invTong_<?= e($invCellKey) ?>" type="number" name="cells[<?= $rid ?>][<?= e($d) ?>][tong]"
                                               min="<?= max(1, $booked) ?>" max="<?= $physMax ?>"
                                               value="<?= $tong !== '' ? (int)$tong : '' ?>" placeholder="<?= $physMax ?>"
                                               data-inv-tong>
                                    </div>
                                    <div class="ha-inv-mini-box" title="Đang giữ chỗ: <?= $hold ?> · Đã xác nhận: <?= $conf ?> (Chỉ đọc, tự động đồng bộ từ đơn đặt phòng)">
                                        <span>ĐÃ ĐẶT</span>
                                        <div class="ha-inv-mini-val" style="color:#0064d2"><?= $booked ?></div>
                                    </div>
                                    <div class="ha-inv-mini-box" title="Số phòng đang bảo trì hoặc chủ động chặn bán">
                                        <label for="invChan_<?= e($invCellKey) ?>">CHẶN</label>
                                        <input id="invChan_<?= e($invCellKey) ?>" type="number" name="cells[<?= $rid ?>][<?= e($d) ?>][chan]"
                                               min="0" max="<?= $physMax ?>"
                                               value="<?= $block ?>"
                                               data-inv-chan>
                                    </div>
                                    <div class="ha-inv-mini-box">
                                        <span>CÒN</span>
                                        <div class="ha-inv-mini-val" data-inv-avail style="color:<?= (!$has || $stop || $avail <= 0) ? '#64748b' : '#15803d' ?>">
                                            <?= $has ? $avail : '—' ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="ha-inv-stop-row">
                                    <span>Dừng bán</span>
                                    <label class="ha-switch" aria-label="Dừng bán loại phòng #<?= $rid ?> ngày <?= e($d) ?>">
                                        <input type="checkbox" name="cells[<?= $rid ?>][<?= e($d) ?>][dung_ban]" value="1" <?= $stop ? 'checked' : '' ?> data-inv-stop>
                                        <span class="ha-switch-slider"></span>
                                    </label>
                                </div>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="ha-planner-footer">
                <div style="font-size:12.8px;color:#475569">
                    <i class="fa-solid fa-shield-halved" style="color:#0284c7"></i>
                    Mọi thay đổi trên lưới được lưu nguyên tử trong 1 giao dịch (hoàn tác toàn bộ nếu có bất kỳ ô không hợp lệ) và tự động ghi nhật ký kiểm toán.
                </div>
                <button type="submit" class="ha-btn ha-btn--primary" id="btnSavePlannerGrid">
                    <i class="fa-solid fa-floppy-disk"></i> Lưu tồn phòng
                </button>
            </div>
        </form>
    </section>

    <!-- ═══ RECENT INVENTORY AUDIT HISTORY ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i>Nhật ký thay đổi tồn phòng gần nhất</h2>
                <p class="ha-card-sub">Theo dõi mọi lần cập nhật số phòng mở bán, chặn bảo trì hoặc dừng bán theo từng ngày lưu trú.</p>
            </div>
            <span class="ha-badge ha-badge--slate"><?= count($invHistory) ?> bản ghi</span>
        </div>
        <?php if (empty($invHistory)): ?>
        <p style="margin:0;color:#64748b;font-size:13px">Chưa có biến động tồn phòng thủ công nào được ghi nhận trong phạm vi đang chọn.</p>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Loại phòng &amp; Khách sạn</th>
                        <th>Ngày lưu trú</th>
                        <th style="text-align:center">Tổng phòng</th>
                        <th style="text-align:center">Còn trống</th>
                        <th>Trạng thái</th>
                        <th>Người thực hiện</th>
                        <th>Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($invHistory as $hRow):
                        $isStoppedPost = ((int)($hRow['Dung_Ban_Sau'] ?? 0) === 1);
                    ?>
                    <tr>
                        <td style="white-space:nowrap;font-size:12px"><?= e($fmtDt((string)$hRow['Thoi_Diem_Thay_Doi'])) ?></td>
                        <td>
                            <strong><?= e((string)$hRow['Ten_Loai_Phong']) ?></strong>
                            <div style="font-size:11px;color:#64748b"><?= e((string)$hRow['Ten_Khach_San']) ?></div>
                        </td>
                        <td style="white-space:nowrap"><strong><?= e($fmtDate((string)$hRow['Ngay_Luu_Tru'])) ?></strong></td>
                        <td style="text-align:center;white-space:nowrap">
                            <?= $hRow['Tong_So_Phong_Truoc'] !== null ? (int)$hRow['Tong_So_Phong_Truoc'] : '<em>Mới</em>' ?>
                            → <strong><?= (int)$hRow['Tong_So_Phong_Sau'] ?></strong>
                        </td>
                        <td style="text-align:center;white-space:nowrap">
                            <?= $hRow['So_Phong_Trong_Truoc'] !== null ? (int)$hRow['So_Phong_Trong_Truoc'] : '—' ?>
                            → <strong style="color:<?= $isStoppedPost ? '#b91c1c' : '#15803d' ?>"><?= (int)$hRow['So_Phong_Trong_Sau'] ?></strong>
                        </td>
                        <td>
                            <?php if ($isStoppedPost): ?>
                                <span class="ha-badge ha-badge--red">Dừng bán</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--green">Đang mở bán</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:12px">
                            <?= e((string)$hRow['Ten_Nguoi_Thuc_Hien']) ?>
                            <div style="font-size:11px;color:#64748b"><?= e(function_exists('haGetRoleLabel') ? haGetRoleLabel((string)$hRow['Vai_Tro_Thuc_Hien']) : (string)$hRow['Vai_Tro_Thuc_Hien']) ?></div>
                        </td>
                        <td style="font-size:12px;color:#475569"><?= e(function_exists('admFormatAuditNote') ? admFormatAuditNote($hRow['Ghi_Chu'] ?? null) : (string)($hRow['Ghi_Chu'] ?? '—')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Modal: Bulk Date Range Update (reuses manageRoomInventoryRange) -->
    <div class="ha-modal-backdrop" id="haBulkInvModal" role="dialog" aria-modal="true" aria-label="Cập nhật tồn phòng hàng loạt">
        <div class="ha-modal">
            <div class="ha-modal-head">
                <h3>Cập nhật tồn phòng hàng loạt theo khoảng ngày</h3>
                <button type="button" class="ha-modal-close" data-ha-modal-close="haBulkInvModal">&times;</button>
            </div>
            <form method="POST" action="<?= BASE_URL ?>admin/ton-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($viewStart) ?>&days=<?= $effectiveDaysSpan ?>">
                <div class="ha-modal-body" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="view_start" value="<?= e($viewStart) ?>">
                    <input type="hidden" name="view_end" value="<?= e($viewEnd) ?>">
                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="haBulkRoomSel">Loại phòng *</label>
                        <select name="room_type_id" id="haBulkRoomSel" class="ha-select" required>
                            <?php foreach ($planRooms as $rm): ?>
                            <option value="<?= (int)$rm['Ma_Loai_Phong'] ?>" data-max="<?= max(1, (int)$rm['So_Luong_Phong']) ?>">
                                [KS #<?= (int)$rm['Ma_Khach_San'] ?>] <?= e($rm['Ten_Khach_San']) ?> — <?= e($rm['Ten_Loai_Phong']) ?> (Tối đa <?= (int)$rm['So_Luong_Phong'] ?> phòng)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="haBulkStartDate">Từ ngày *</label>
                        <input id="haBulkStartDate" type="date" name="start_date" class="ha-input" required value="<?= e($viewStart) ?>">
                    </div>
                    <div>
                        <label class="ha-label" for="haBulkEndDate">Đến ngày *</label>
                        <input id="haBulkEndDate" type="date" name="end_date" class="ha-input" required value="<?= e($viewEnd) ?>">
                    </div>
                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="haBulkActionSel">Thao tác</label>
                        <select name="action" id="haBulkActionSel" class="ha-select">
                            <option value="open_sell">Mở bán / Cập nhật số phòng bán</option>
                            <option value="stop_sell">Dừng bán (tạm khóa đặt trực tuyến)</option>
                            <option value="reopen_sell">Mở bán lại các ngày đã dừng</option>
                        </select>
                    </div>
                    <div id="haBulkTotalWrap">
                        <label class="ha-label" for="haBulkTongInput">Tổng số phòng mở bán <span id="haBulkMaxHint" style="color:#64748b;font-weight:500">(tối đa <?= max(1, (int)($planRooms[0]['So_Luong_Phong'] ?? 1)) ?>)</span></label>
                        <input type="number" name="tong_so_phong" id="haBulkTongInput" class="ha-input" min="1" max="<?= max(1, (int)($planRooms[0]['So_Luong_Phong'] ?? 1)) ?>" value="<?= max(1, (int)($planRooms[0]['So_Luong_Phong'] ?? 1)) ?>">
                    </div>
                    <div id="haBulkMaintWrap">
                        <label class="ha-label" for="haBulkMaintInput">Phòng bảo trì / chặn bán</label>
                        <input type="number" name="so_phong_bao_tri" id="haBulkMaintInput" class="ha-input" min="0" max="<?= max(1, (int)($planRooms[0]['So_Luong_Phong'] ?? 1)) ?>" value="0">
                    </div>
                </div>
                <div class="ha-modal-foot">
                    <button type="button" class="ha-btn ha-btn--soft" data-ha-modal-close="haBulkInvModal">Hủy</button>
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-check"></i> Áp dụng hàng loạt</button>
                </div>
            </form>
        </div>
    </div>

    <script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
    function recalcInvCell(el) {
        var td = el.closest('[data-inv-cell]');
        if (!td) return;
        var booked  = parseInt(td.getAttribute('data-booked') || '0', 10);
        var physMax = parseInt(td.getAttribute('data-max') || '1', 10);
        var hasRec  = td.getAttribute('data-has-record') === '1';
        var tongInp = td.querySelector('[data-inv-tong]');
        var chanInp = td.querySelector('[data-inv-chan]');
        var stopInp = td.querySelector('[data-inv-stop]');
        var availEl = td.querySelector('[data-inv-avail]');
        var stEl    = td.querySelector('[data-inv-status]');

        var rawTong = tongInp ? tongInp.value.trim() : '';
        var rawChan = chanInp ? chanInp.value.trim() : '0';
        var stop    = stopInp ? stopInp.checked : false;

        td.classList.remove('ha-inv-cell--open', 'ha-inv-cell--low', 'ha-inv-cell--full', 'ha-inv-cell--stopped', 'ha-inv-cell--empty');
        td.style.outline = '';

        if (rawTong === '') {
            if (hasRec || stop || (rawChan !== '' && rawChan !== '0')) {
                td.classList.add('ha-inv-cell--stopped');
                td.style.outline = '2px solid #dc2626';
                if (stEl) stEl.textContent = 'Thiếu tổng phòng';
                if (availEl) availEl.textContent = '!';
                return;
            }
            td.classList.add('ha-inv-cell--empty');
            if (stEl) stEl.textContent = 'Chưa khởi tạo';
            if (availEl) availEl.textContent = '—';
            return;
        }

        var tong = parseInt(rawTong, 10);
        var chan = rawChan === '' ? 0 : parseInt(rawChan, 10);
        var isInvalid = isNaN(tong) || isNaN(chan) || tong < 1 || tong > physMax || chan < 0 || tong < booked || (booked + chan > tong);
        if (isInvalid) {
            td.classList.add('ha-inv-cell--stopped');
            td.style.outline = '2px solid #dc2626';
            if (stEl) {
                if (tong > physMax) stEl.textContent = 'Vượt tối đa (' + physMax + ')';
                else if (tong < booked) stEl.textContent = 'Nhỏ hơn đã đặt (' + booked + ')';
                else if (booked + chan > tong) stEl.textContent = 'Chặn vượt tổng';
                else stEl.textContent = 'Giá trị không hợp lệ';
            }
            if (availEl) {
                availEl.textContent = '!';
                availEl.style.color = '#dc2626';
            }
            return;
        }

        var avail = tong - booked - chan;
        if (availEl) {
            availEl.textContent = String(avail);
            availEl.style.color = (stop || avail <= 0) ? '#64748b' : '#15803d';
        }

        if (stop) {
            td.classList.add('ha-inv-cell--stopped');
            if (stEl) stEl.textContent = 'Dừng bán';
        } else if (avail <= 0) {
            td.classList.add('ha-inv-cell--full');
            if (stEl) stEl.textContent = 'Hết phòng';
        } else if (avail <= 2) {
            td.classList.add('ha-inv-cell--low');
            if (stEl) stEl.textContent = 'Sắp hết';
        } else {
            td.classList.add('ha-inv-cell--open');
            if (stEl) stEl.textContent = 'Còn phòng';
        }
    }

    function syncBulkInvRoomMax() {
        var sel = document.getElementById('haBulkRoomSel');
        var tongInp = document.getElementById('haBulkTongInput');
        var maintInp = document.getElementById('haBulkMaintInput');
        var hint = document.getElementById('haBulkMaxHint');
        if (!sel || !tongInp) return;
        var opt = sel.options[sel.selectedIndex];
        var maxRooms = parseInt((opt && opt.getAttribute('data-max')) || '1', 10) || 1;
        tongInp.max = String(maxRooms);
        tongInp.value = String(maxRooms);
        if (maintInp) {
            maintInp.max = String(maxRooms);
            if (parseInt(maintInp.value || '0', 10) > maxRooms) maintInp.value = '0';
        }
        if (hint) hint.textContent = '(tối đa ' + maxRooms + ')';
    }

    function syncBulkInvActionFields() {
        var actSel = document.getElementById('haBulkActionSel');
        var totalWrap = document.getElementById('haBulkTotalWrap');
        var maintWrap = document.getElementById('haBulkMaintWrap');
        var tongInp = document.getElementById('haBulkTongInput');
        var maintInp = document.getElementById('haBulkMaintInput');
        if (!actSel) return;
        var isOpen = (actSel.value === 'open_sell');
        if (totalWrap) totalWrap.style.opacity = isOpen ? '1' : '0.45';
        if (maintWrap) maintWrap.style.opacity = isOpen ? '1' : '0.45';
        if (tongInp) tongInp.disabled = !isOpen;
        if (maintInp) maintInp.disabled = !isOpen;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var gridForm = document.getElementById('haPlannerGridForm');
        if (gridForm) {
            gridForm.addEventListener('input', function (e) {
                if (e.target && e.target.matches('[data-inv-tong], [data-inv-chan]')) {
                    recalcInvCell(e.target);
                }
            });
            gridForm.addEventListener('change', function (e) {
                if (e.target && e.target.matches('[data-inv-stop]')) {
                    recalcInvCell(e.target);
                }
            });
        }
        var bulkRoomSel = document.getElementById('haBulkRoomSel');
        if (bulkRoomSel) {
            bulkRoomSel.addEventListener('change', syncBulkInvRoomMax);
        }
        var bulkActSel = document.getElementById('haBulkActionSel');
        if (bulkActSel) {
            bulkActSel.addEventListener('change', syncBulkInvActionFields);
            syncBulkInvActionFields();
        }
    });
    </script>
    <?php endif; ?>
</div>
