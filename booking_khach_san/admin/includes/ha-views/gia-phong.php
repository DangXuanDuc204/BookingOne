<?php
/**
 * [BC157/BC158] Hotel Admin Matrix Room Price Calendar View (Nhóm 9 — Hình 5.20)
 * Reuses manageRoomPriceRange(), getRoomPriceCalendar(), getHotelPricingCoverageSummary()
 * and shared UI/Alert helpers from includes/ha-ui-helpers.php.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';

// $filterHotelId đã được kiểm tra phạm vi RBAC 403 trong admin/gia-phong/index.php
$filterHotelId = isset($filterHotelId) ? (int)$filterHotelId : $activeScopeHid;
$filterRoomId  = isset($_GET['switch_hotel_id']) ? 0 : (int)($_GET['room_type_id'] ?? 0);
$filterKeyword = trim((string)($_GET['q'] ?? ''));

$presetDays = (int)($_GET['days'] ?? 0);
if (in_array($presetDays, [7, 14, 30], true)) {
    $viewEnd = date('Y-m-d', strtotime($viewStart . ' +' . ($presetDays - 1) . ' days'));
}

$matrixDates = getInclusiveDateRange($viewStart, $viewEnd, 31);
if (empty($matrixDates)) {
    $viewStart   = date('Y-m-d');
    $viewEnd     = date('Y-m-d', strtotime('+13 days'));
    $matrixDates = getInclusiveDateRange($viewStart, $viewEnd, 31);
}

$matrixRooms = [];
foreach ($manageableRooms as $rm) {
    if ($filterHotelId > 0 && (int)$rm['Ma_Khach_San'] !== $filterHotelId) continue;
    if ($filterRoomId > 0 && (int)$rm['Ma_Loai_Phong'] !== $filterRoomId) continue;
    if ($filterKeyword !== '' && mb_stripos((string)$rm['Ten_Loai_Phong'], $filterKeyword, 0, 'UTF-8') === false) continue;
    $matrixRooms[] = $rm;
}

// Đánh giá 3 trạng thái trên toàn bộ ô đang hiển thị (chỉ tính cảnh báo trên hạng phòng đang mở bán)
$matrixCells        = [];
$cellsExplicit      = 0;
$cellsInherited     = 0;
$cellsHardMissing   = 0;
$openMatrixRooms    = 0;
$nonOpenMatrixRooms = 0;
$overallMaxDate     = null;

foreach ($matrixRooms as $rm) {
    $rid      = (int)$rm['Ma_Loai_Phong'];
    $lpSt     = (string)($rm['LP_Trang_Thai'] ?? 'active');
    $ksSt     = (string)($rm['KS_Trang_Thai'] ?? 'active');
    $isOpen   = ($lpSt === 'active' && $ksSt === 'active');
    if ($isOpen) {
        $openMatrixRooms++;
    } else {
        $nonOpenMatrixRooms++;
    }

    $cal = getRoomPriceCalendar($db, $rid, $viewStart, $viewEnd);
    $byD = [];
    foreach ($cal as $row) {
        $byD[$row['ngay']] = $row;
        if ($isOpen) {
            $mode = (string)($row['pricing_mode'] ?? 'missing');
            if ($mode === 'explicit') {
                $cellsExplicit++;
            } elseif ($mode === 'inherited') {
                $cellsInherited++;
            } else {
                $cellsHardMissing++;
            }
        }
    }
    $matrixCells[$rid] = $byD;
}

// Tổng hợp cảnh báo chuẩn hóa theo phạm vi đang chọn (chỉ trên KS/phòng đang mở bán — 0 cảnh báo giả)
$scopeHotelIds = $filterHotelId > 0
    ? [$filterHotelId]
    : array_map(static fn($h) => (int)$h['Ma_Khach_San'], $manageableHotels);
$pricingCoverage = getHotelPricingCoverageSummary($db, $scopeHotelIds, count($matrixDates), $viewStart);
$overallMaxDate  = $pricingCoverage['max_explicit_date'] ?? null;

$matrixAlerts = [];
if ($openMatrixRooms > 0) {
    $rangeFmt = haFormatDateRange($viewStart, $viewEnd);
    $maxFmt   = $overallMaxDate ? haFormatDate((string)$overallMaxDate) : 'chưa thiết lập';
    $totalOpenSlots = $openMatrixRooms * count($matrixDates);

    if ($cellsHardMissing > 0) {
        $matrixAlerts[] = [
            'key'          => 'pricing.matrix.hard_missing',
            'severity'     => 'critical',
            'category'     => 'pricing',
            'title'        => "Có {$cellsHardMissing}/{$totalOpenSlots} ô ngày thiếu giá bán hoàn toàn ({$rangeFmt})",
            'cause'        => 'Các ô này không có cả giá theo ngày lẫn giá nền xác thực — khách hàng không thể đặt phòng trong các đêm này.',
            'count'        => $cellsHardMissing,
        ];
    }
    if ($cellsInherited > 0) {
        $oldestBase = !empty($pricingCoverage['oldest_inherited_date'])
            ? haFormatDate((string)$pricingCoverage['oldest_inherited_date'])
            : $maxFmt;
        $matrixAlerts[] = [
            'key'          => 'pricing.matrix.inherited',
            'severity'     => 'missing_data',
            'category'     => 'pricing',
            'title'        => "Có {$cellsInherited}/{$totalOpenSlots} ô ngày chưa có lịch giá riêng ({$rangeFmt})",
            'cause'        => "Lịch giá chi tiết xa nhất đến {$maxFmt}. Khách hàng vẫn đặt được bằng giá nền kế thừa từ {$oldestBase}; khuyến nghị dùng Cập nhật hàng loạt 30 / 60 / 90 ngày để cấu hình riêng ngày thường & " . haGetWeekendRuleLabel() . '.',
            'count'        => $cellsInherited,
        ];
    }
} elseif (!empty($matrixRooms) && $nonOpenMatrixRooms > 0) {
    $matrixAlerts[] = [
        'key'      => 'pricing.matrix.non_open_info',
        'severity' => 'info',
        'category' => 'pricing',
        'title'    => 'Các loại phòng đang lọc hiện ở trạng thái chờ duyệt, ngừng bán hoặc khách sạn tham khảo',
        'cause'    => 'Hệ thống không tạo cảnh báo thiếu giá cho hạng phòng chưa mở bán để tránh cảnh báo giả.',
    ];
}

if (!empty($matrixRooms)) {
    $mRids = implode(',', array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $matrixRooms));
    $matrixHistory = $db->query("
        SELECT ls.*, lp.Ten_Loai_Phong, k.Ten_Khach_San, nd.Ho_Ten AS Ten_Nguoi_Thuc_Hien,
               km.Ten_Khuyen_Mai
        FROM LICH_SU_GIA_PHONG ls
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = ls.Ma_Loai_Phong
        JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = ls.Nguoi_Thuc_Hien
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = ls.Ma_Khuyen_Mai
        WHERE ls.Ma_Loai_Phong IN ($mRids)
        ORDER BY ls.Ma_Lich_Su DESC
        LIMIT 25
    ")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $matrixHistory = [];
}

// Danh sách loại phòng cho modal (ưu tiên lọc theo khách sạn đang chọn nếu có)
$modalRooms = [];
foreach ($manageableRooms as $rm) {
    if ($filterHotelId > 0 && (int)$rm['Ma_Khach_San'] !== $filterHotelId) continue;
    $modalRooms[] = $rm;
}
if (empty($modalRooms)) {
    $modalRooms = $manageableRooms;
}
$defaultModalRoomId = !empty($modalRooms) ? (int)$modalRooms[0]['Ma_Loai_Phong'] : (int)$selectedRoomId;
if ($filterRoomId > 0) {
    foreach ($modalRooms as $_mr) {
        if ((int)$_mr['Ma_Loai_Phong'] === $filterRoomId) {
            $defaultModalRoomId = $filterRoomId;
            break;
        }
    }
}
$defaultBulkHotelId = $filterHotelId > 0
    ? $filterHotelId
    : (!empty($manageableHotels) ? (int)$manageableHotels[0]['Ma_Khach_San'] : 0);

$formActionQuery = http_build_query(array_filter([
    'hotel_id'     => $filterHotelId,
    'room_type_id' => $filterRoomId > 0 ? $filterRoomId : null,
    'q'            => $filterKeyword !== '' ? $filterKeyword : null,
    'view_start'   => $viewStart,
    'view_end'     => $viewEnd,
    'days'         => in_array($presetDays, [7, 14, 30], true) ? $presetDays : null,
], static fn($v) => $v !== null));
?>
<div class="ha-page">
    <!-- Hero Header (Hình 5.20) -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-tags"></i> QUẢN LÝ GIÁ PHÒNG</span>
            <h1>Quản lý giá phòng</h1>
            <p>Lịch giá dạng ma trận theo từng loại phòng và từng đêm lưu trú, phân biệt ngày thường &amp; <?= e(haGetWeekendRuleLabel()) ?>, tự động ghi lịch sử thay đổi.</p>
        </div>
        <?php if (!empty($manageableRooms)): ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="ha-btn ha-btn--primary" id="btnOpenBulkPriceModal"
                    data-open-price-modal="1"
                    data-rid="<?= $defaultModalRoomId ?>"
                    data-sdate="<?= e($viewStart) ?>"
                    data-edate="<?= e(date('Y-m-d', strtotime($viewStart . ' +29 days'))) ?>"
                    data-listed=""
                    data-promo=""
                    data-bulk="1">
                <i class="fa-solid fa-wand-magic-sparkles"></i> Cập nhật hàng loạt (30/60/90 ngày)
            </button>
            <button type="button" class="ha-btn ha-btn--outline" id="btnOpenQuickPriceModal"
                    data-open-price-modal="1"
                    data-rid="<?= $defaultModalRoomId ?>"
                    data-sdate="<?= e($viewStart) ?>"
                    data-edate="<?= e($viewStart) ?>"
                    data-listed=""
                    data-promo=""
                    data-bulk="0">
                <i class="fa-solid fa-plus"></i> Thêm / Sửa thủ công
            </button>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div id="priceSuccessAlert" class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div id="priceErrorAlert" class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <!-- Standardized Coverage Alert Stack -->
    <?php if (!empty($matrixRooms)): ?>
        <?= haRenderAlertStack($matrixAlerts, [
            'max_visible'     => 3,
            'all_clear_title' => 'Lịch giá phòng riêng đã phủ đủ 100% trong khoảng ' . haFormatDateRange($viewStart, $viewEnd),
            'all_clear_cause' => 'Dữ liệu lịch giá chi tiết xa nhất đến ' . ($overallMaxDate ? haFormatDate((string)$overallMaxDate) : 'Chưa thiết lập') . '. Mọi hạng phòng mở bán đều sẵn sàng đặt trực tuyến.',
        ]) ?>
    <?php endif; ?>

    <?php if (empty($manageableRooms)): ?>
    <div class="ha-card ha-empty">
        <i class="fa-solid fa-tags"></i>
        <p style="margin:0">Chưa có loại phòng nào thuộc quyền quản lý để cấu hình giá.</p>
    </div>
    <?php else: ?>

    <!-- 2-Column Workspace (Hình 5.20) -->
    <div class="ha-split-2col">
        <!-- Left Filter + Legend -->
        <aside style="display:flex;flex-direction:column;gap:14px">
            <div class="ha-card ha-card--tight">
                <span class="ha-eyebrow" style="margin-bottom:6px">BỘ LỌC</span>
                <h2 class="ha-card-title" style="margin-bottom:12px">Tìm kiếm</h2>
                <form method="GET" action="<?= BASE_URL ?>admin/gia-phong/" style="display:flex;flex-direction:column;gap:10px">
                    <div>
                        <label class="ha-label" for="haGpFilterHotel">Khách sạn</label>
                        <select id="haGpFilterHotel" name="hotel_id" class="ha-select">
                            <option value="0">Tất cả KS được giao (<?= count($manageableHotels) ?>)</option>
                            <?php foreach ($manageableHotels as $mh): ?>
                            <option value="<?= (int)$mh['Ma_Khach_San'] ?>" <?= (int)$mh['Ma_Khach_San'] === $filterHotelId ? 'selected' : '' ?>>
                                #<?= (int)$mh['Ma_Khach_San'] ?> · <?= e($mh['Ten_Khach_San']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="haGpFilterStart">Từ ngày</label>
                        <input id="haGpFilterStart" type="date" name="view_start" class="ha-input" value="<?= e($viewStart) ?>">
                    </div>
                    <div>
                        <label class="ha-label" for="haGpFilterEnd">Đến ngày (tối đa 31 ngày)</label>
                        <input id="haGpFilterEnd" type="date" name="view_end" class="ha-input" value="<?= e($viewEnd) ?>">
                    </div>
                    <div style="display:flex;gap:6px">
                        <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($viewStart) ?>&days=7" class="ha-btn ha-btn--sm <?= count($matrixDates) === 7 ? 'ha-btn--primary' : 'ha-btn--soft' ?>" style="flex:1">7 ngày</a>
                        <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($viewStart) ?>&days=14" class="ha-btn ha-btn--sm <?= count($matrixDates) === 14 ? 'ha-btn--primary' : 'ha-btn--soft' ?>" style="flex:1">14 ngày</a>
                        <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= $filterHotelId ?>&view_start=<?= e($viewStart) ?>&days=30" class="ha-btn ha-btn--sm <?= count($matrixDates) === 30 ? 'ha-btn--primary' : 'ha-btn--soft' ?>" style="flex:1">30 ngày</a>
                    </div>
                    <div>
                        <label class="ha-label" for="haGpFilterRoom">Loại phòng</label>
                        <select id="haGpFilterRoom" name="room_type_id" class="ha-select">
                            <option value="0">— Tất cả —</option>
                            <?php foreach ($manageableRooms as $rm):
                                if ($filterHotelId > 0 && (int)$rm['Ma_Khach_San'] !== $filterHotelId) continue;
                            ?>
                            <option value="<?= (int)$rm['Ma_Loai_Phong'] ?>" <?= (int)$rm['Ma_Loai_Phong'] === $filterRoomId ? 'selected' : '' ?>>
                                <?= e($rm['Ten_Loai_Phong']) ?> (#<?= (int)$rm['Ma_Khach_San'] ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="haGpFilterQ">Tên loại phòng</label>
                        <input id="haGpFilterQ" type="text" name="q" class="ha-input" placeholder="Tìm tên phòng..." value="<?= e($filterKeyword) ?>">
                    </div>
                    <button type="submit" class="ha-btn ha-btn--primary" style="width:100%">
                        <i class="fa-solid fa-magnifying-glass"></i> Lọc dữ liệu
                    </button>
                </form>
            </div>

            <div class="ha-card ha-card--tight">
                <span class="ha-eyebrow" style="margin-bottom:6px">CHÚ THÍCH TRẠNG THÁI</span>
                <div style="display:flex;flex-direction:column;gap:8px;font-size:12.2px;color:#334155">
                    <div style="display:flex;align-items:center;gap:8px"><span style="width:14px;height:14px;border-radius:4px;background:#ffffff;border:1.5px solid #0284c7;display:inline-block;flex-shrink:0"></span> Giá riêng ngày thường (CN – T5)</div>
                    <div style="display:flex;align-items:center;gap:8px"><span style="width:14px;height:14px;border-radius:4px;background:#fff7ed;border:1.5px solid #ea580c;display:inline-block;flex-shrink:0"></span> Giá riêng <?= e(haGetWeekendRuleLabel()) ?></div>
                    <div style="display:flex;align-items:center;gap:8px"><span style="width:14px;height:14px;border-radius:4px;background:#fffbeb;border:1.5px dashed #d97706;display:inline-block;flex-shrink:0"></span> Kế thừa giá nền gần nhất (vẫn đặt được)</div>
                    <div style="display:flex;align-items:center;gap:8px"><span style="width:14px;height:14px;border-radius:4px;background:#fef2f2;border:1.5px solid #dc2626;display:inline-block;flex-shrink:0"></span> Thiếu giá hoàn toàn (chặn đặt)</div>
                    <div style="font-size:11.4px;color:#64748b;margin-top:4px;line-height:1.45">
                        <i class="fa-solid fa-hand-pointer"></i> Nhấp vào bất kỳ ô ngày nào để cập nhật nhanh; giá nền sẽ được điền sẵn để xác nhận hoặc điều chỉnh.
                    </div>
                </div>
            </div>
        </aside>

        <!-- Right Summary KPIs + Matrix Calendar + Change History -->
        <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
            <!-- 3 Summary KPIs (Hình 5.20, phân tách rõ 3 trạng thái) -->
            <div class="ha-grid-3">
                <div class="ha-card ha-card--tight">
                    <div class="ha-field-lbl">Loại phòng hiển thị</div>
                    <div style="font-size:24px;font-weight:900;color:#0f172a"><?= count($matrixRooms) ?></div>
                    <div style="font-size:11.5px;color:#64748b;margin-top:2px">
                        <?= $openMatrixRooms ?> đang mở bán · Xa nhất: <strong><?= $overallMaxDate ? haFormatDate((string)$overallMaxDate) : 'Chưa có' ?></strong>
                    </div>
                </div>
                <div class="ha-card ha-card--tight">
                    <div class="ha-field-lbl">Ô đã có lịch giá riêng</div>
                    <div style="font-size:24px;font-weight:900;color:#0284c7"><?= number_format($cellsExplicit) ?></div>
                    <div style="font-size:11.5px;color:#64748b;margin-top:2px">
                        Tổng ô mở bán: <?= number_format($openMatrixRooms * count($matrixDates)) ?> ô
                    </div>
                </div>
                <div class="ha-card ha-card--tight">
                    <div class="ha-field-lbl"><?= $cellsHardMissing > 0 ? 'Ô thiếu giá (chặn đặt)' : 'Ô đang dùng giá nền' ?></div>
                    <div style="font-size:24px;font-weight:900;color:<?= $cellsHardMissing > 0 ? '#dc2626' : ($cellsInherited > 0 ? '#d97706' : '#10b981') ?>">
                        <?= number_format($cellsHardMissing > 0 ? $cellsHardMissing : $cellsInherited) ?>
                    </div>
                    <div style="font-size:11.5px;color:#64748b;margin-top:2px">
                        <?php if ($cellsHardMissing > 0): ?>
                            Thiếu hoàn toàn: <?= number_format($cellsHardMissing) ?> · Giá nền: <?= number_format($cellsInherited) ?>
                        <?php elseif ($cellsInherited > 0): ?>
                            0 ô chặn đặt · Nên phủ lịch 30/60/90 ngày
                        <?php else: ?>
                            0 ô chặn đặt · Đủ 100% lịch giá riêng
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Matrix Price Calendar (Hình 5.20) -->
            <section class="ha-card">
                <div class="ha-card-head">
                    <div>
                        <span class="ha-eyebrow" style="margin-bottom:4px">LỊCH GIÁ PHÒNG</span>
                        <h2 class="ha-card-title"><?= haFormatDateRange($viewStart, $viewEnd) ?></h2>
                    </div>
                    <span class="ha-badge ha-badge--slate"><?= count($matrixDates) ?> đêm × <?= count($matrixRooms) ?> loại phòng</span>
                </div>

                <?php if (empty($matrixRooms)): ?>
                <div class="ha-empty">
                    <i class="fa-solid fa-calendar-xmark"></i>
                    <div>Không tìm thấy loại phòng phù hợp bộ lọc hiện tại.</div>
                </div>
                <?php else: ?>
                <div class="ha-table-wrap ha-planner-scroll">
                    <table class="ha-price-matrix" id="haPriceMatrixTable">
                        <thead>
                            <tr>
                                <th>Loại phòng</th>
                                <?php foreach ($matrixDates as $d):
                                    $isWk = haIsWeekendNight($d);
                                    $dow  = haGetDowLabel($d, false);
                                ?>
                                <th class="<?= $isWk ? 'is-weekend' : '' ?>" title="<?= $isWk ? e(haGetWeekendRuleLabel()) : 'Đêm ngày thường (CN – T5)' ?>">
                                    <div style="font-size:11px;font-weight:800"><?= e($dow) ?></div>
                                    <div style="font-size:11.5px;font-weight:600;opacity:.85"><?= haFormatDateShort($d) ?></div>
                                </th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($matrixRooms as $rm):
                                $rid    = (int)$rm['Ma_Loai_Phong'];
                                $lpSt   = (string)($rm['LP_Trang_Thai'] ?? 'active');
                                $ksSt   = (string)($rm['KS_Trang_Thai'] ?? 'active');
                                $isOpen = ($lpSt === 'active' && $ksSt === 'active');
                            ?>
                            <tr data-room-id="<?= $rid ?>" data-room-open="<?= $isOpen ? '1' : '0' ?>">
                                <td>
                                    <strong style="color:#0f172a;display:block"><?= e($rm['Ten_Loai_Phong']) ?></strong>
                                    <span style="font-size:11px;color:#64748b;display:block">#<?= (int)$rm['Ma_Khach_San'] ?> · <?= e($rm['Ten_Khach_San']) ?></span>
                                    <?php if (!$isOpen): ?>
                                    <div style="margin-top:4px;display:flex;flex-wrap:wrap;gap:4px">
                                        <?php if ($lpSt !== 'active') echo haRenderEntityStatusBadge($lpSt, 'room'); ?>
                                        <?php if ($ksSt !== 'active') echo haRenderEntityStatusBadge($ksSt, 'hotel'); ?>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <?php foreach ($matrixDates as $d):
                                    $cell   = $matrixCells[$rid][$d] ?? null;
                                    $isWk   = haIsWeekendNight($d);
                                    $mode   = (string)($cell['pricing_mode'] ?? 'missing');
                                    $effListed = ($cell && $cell['effective_listed'] !== null) ? (float)$cell['effective_listed'] : 0.0;
                                    $effPromo  = ($cell && $cell['effective_promo'] !== null) ? (float)$cell['effective_promo'] : '';
                                    $effActual = ($cell && $cell['effective_actual'] !== null) ? (float)$cell['effective_actual'] : 0.0;
                                    $effFrom   = ($cell && !empty($cell['effective_from_date'])) ? haFormatDateShort((string)$cell['effective_from_date']) : '';
                                    $prefillL  = $effListed > 0 ? (string)(int)round($effListed) : '';
                                    $prefillP  = $effPromo !== '' ? (string)(int)round((float)$effPromo) : '';
                                    $cellTitle = $mode === 'explicit'
                                        ? ('Giá riêng ngày ' . haFormatDate($d) . ' — Nhấp để chỉnh sửa')
                                        : ($mode === 'inherited'
                                            ? ('Đang kế thừa giá nền từ ' . haFormatDate((string)($cell['effective_from_date'] ?? '')) . ' — Nhấp để đặt giá riêng ngày ' . haFormatDate($d))
                                            : ('Thiếu giá bán ngày ' . haFormatDate($d) . ' — Nhấp để thiết lập ngay'));
                                ?>
                                <td class="<?= $isWk ? 'is-weekend' : '' ?>" data-pricing-mode="<?= e($mode) ?>">
                                    <button type="button" class="ha-price-cell-btn"
                                            style="<?= $mode === 'inherited' ? 'border:1px dashed #d97706;background:#fffdf5;' : ($mode === 'missing' && $isOpen ? 'border:1px solid #fecaca;background:#fef2f2;' : '') ?>"
                                            data-open-price-modal="1"
                                            data-rid="<?= $rid ?>"
                                            data-sdate="<?= e($d) ?>"
                                            data-edate="<?= e($d) ?>"
                                            data-listed="<?= e($prefillL) ?>"
                                            data-promo="<?= e($prefillP) ?>"
                                            data-bulk="0"
                                            title="<?= e($cellTitle) ?>">
                                        <?php if ($mode === 'explicit'): ?>
                                            <span class="ha-price-val"><?= number_format($effActual, 0, ',', '.') ?> đ</span>
                                            <?php if ($effPromo !== ''): ?>
                                                <span style="font-size:10px;color:#94a3b8;text-decoration:line-through"><?= number_format($effListed, 0, ',', '.') ?></span>
                                            <?php endif; ?>
                                        <?php elseif ($mode === 'inherited'): ?>
                                            <span style="font-weight:800;font-size:12.2px;color:#92400e"><?= number_format($effActual, 0, ',', '.') ?> đ</span>
                                            <span style="font-size:9.8px;font-weight:700;color:#b45309;background:#fef3c7;padding:1px 5px;border-radius:4px">Giá nền <?= e($effFrom) ?></span>
                                        <?php else: ?>
                                            <span class="ha-price-missing" style="<?= $isOpen ? 'background:#fee2e2;color:#b91c1c;' : '' ?>">
                                                <?= $isOpen ? 'Thiếu giá' : 'Chưa đặt' ?>
                                            </span>
                                        <?php endif; ?>
                                    </button>
                                </td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>

            <!-- Price Audit History -->
            <section class="ha-card">
                <div class="ha-card-head">
                    <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#2563eb;margin-right:6px"></i>Lịch sử thay đổi giá gần nhất</h2>
                    <span class="ha-badge ha-badge--slate"><?= count($matrixHistory) ?> bản ghi</span>
                </div>
                <?php if (empty($matrixHistory)): ?>
                <p style="margin:0;color:#64748b;font-size:13px">Chưa có biến động thay đổi giá nào được ghi nhận trong phạm vi đang chọn.</p>
                <?php else: ?>
                <style>
                    .ha-price-hist-table { min-width: 860px; }
                    .ha-price-hist-table th,
                    .ha-price-hist-table td { padding: 8px 8px; font-size: 11.8px; vertical-align: middle; }
                    .ha-price-hist-table th { font-size: 10.8px; white-space: nowrap; }
                    .ha-price-hist-table .ha-badge { font-size: 10.5px; padding: 2px 7px; white-space: nowrap; }
                    .ha-price-hist-note { min-width: 220px; white-space: normal; word-break: break-word; line-height: 1.45; }
                </style>
                <div class="ha-table-wrap">
                    <table class="ha-table ha-price-hist-table">
                        <thead>
                            <tr>
                                <th>Thời điểm</th>
                                <th>Loại phòng</th>
                                <th>Ngày áp dụng</th>
                                <th>Loại đêm</th>
                                <th class="adm-money" style="white-space:nowrap;text-align:right">Giá trước → Sau</th>
                                <th>Người thực hiện</th>
                                <th class="ha-price-hist-note">Ghi chú</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($matrixHistory as $ls):
                                $histNoteRaw = (string)($ls['Ghi_Chu'] ?? '—');
                                $histNoteFmt = function_exists('admFormatEmbeddedIsoDates') ? admFormatEmbeddedIsoDates($histNoteRaw) : $histNoteRaw;
                            ?>
                            <tr>
                                <td style="white-space:nowrap;font-size:11.5px"><?= haFormatDateTime((string)$ls['Thoi_Diem_Thay_Doi']) ?></td>
                                <td style="min-width:140px"><strong><?= e((string)$ls['Ten_Loai_Phong']) ?></strong><div style="font-size:10.8px;color:#64748b"><?= e((string)$ls['Ten_Khach_San']) ?></div></td>
                                <td style="white-space:nowrap"><strong><?= haFormatDate((string)$ls['Ngay_Ap_Dung']) ?></strong></td>
                                <td style="white-space:nowrap">
                                    <?php if ((string)$ls['Loai_Ngay'] === 'cuoi_tuan'): ?>
                                        <span class="ha-badge ha-badge--amber">Cuối tuần</span>
                                    <?php else: ?>
                                        <span class="ha-badge ha-badge--slate">Ngày thường</span>
                                    <?php endif; ?>
                                </td>
                                <td class="adm-money" style="white-space:nowrap;text-align:right;font-variant-numeric:tabular-nums">
                                    <?= $ls['Gia_Thuc_Te_Truoc'] !== null ? formatPrice((float)$ls['Gia_Thuc_Te_Truoc']) : '<em>Mới tạo</em>' ?>
                                    → <strong style="color:#0284c7"><?= formatPrice((float)$ls['Gia_Thuc_Te_Sau']) ?></strong>
                                </td>
                                <td style="font-size:11.5px;white-space:nowrap"><?= e((string)$ls['Ten_Nguoi_Thuc_Hien']) ?></td>
                                <td class="ha-price-hist-note" style="font-size:11.5px;color:#475569">
                                    <?= e($histNoteFmt) ?>
                                    <?php if (!empty($ls['Ten_Khuyen_Mai'])): ?>
                                        <div style="font-size:10.8px;color:#7c3aed;font-weight:600"><i class="fa-solid fa-tag"></i> <?= e((string)$ls['Ten_Khuyen_Mai']) ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        </div>
    </div>

    <!-- Modal: Update / Bulk Create Price Range (30/60/90 ngày + 1 loại phòng hoặc toàn KS) -->
    <div class="ha-modal-backdrop" id="haPriceModal" role="dialog" aria-modal="true" aria-labelledby="haPriceModalTitle">
        <div class="ha-modal ha-modal--lg">
            <div class="ha-modal-head">
                <h3 id="haPriceModalTitle">Thiết lập / Cập nhật giá phòng</h3>
                <button type="button" class="ha-modal-close" data-ha-modal-close="haPriceModal" aria-label="Đóng">&times;</button>
            </div>
            <form method="POST" id="haPriceForm" action="<?= BASE_URL ?>admin/gia-phong/<?= $formActionQuery !== '' ? ('?' . e($formActionQuery)) : '' ?>">
                <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="view_start" value="<?= e($viewStart) ?>">
                    <input type="hidden" name="view_end" value="<?= e($viewEnd) ?>">

                    <!-- Phạm vi loại phòng (chế độ hàng loạt hỗ trợ 1 phòng hoặc tất cả phòng đang mở bán của KS) -->
                    <div id="pmScopeWrap" style="grid-column:1/-1;display:none;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                        <div class="ha-label" style="margin-bottom:6px">Phạm vi áp dụng hàng loạt</div>
                        <div style="display:flex;flex-wrap:wrap;gap:14px;font-size:12.8px;font-weight:700;color:#334155">
                            <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                                <input type="radio" name="apply_scope" value="single" id="pmScopeSingle" checked>
                                Một loại phòng cụ thể
                            </label>
                            <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                                <input type="radio" name="apply_scope" value="hotel_active" id="pmScopeHotel">
                                Tất cả hạng phòng đang mở bán của khách sạn
                            </label>
                        </div>
                    </div>

                    <div id="pmRoomWrap" style="grid-column:1/-1">
                        <label class="ha-label" for="pmRoomId">Loại phòng áp dụng *</label>
                        <select name="room_type_id" id="pmRoomId" class="ha-select" required>
                            <?php foreach ($manageableRooms as $rm): ?>
                            <option value="<?= (int)$rm['Ma_Loai_Phong'] ?>">[KS #<?= (int)$rm['Ma_Khach_San'] ?>] <?= e($rm['Ten_Khach_San']) ?> — <?= e($rm['Ten_Loai_Phong']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="pmHotelWrap" style="grid-column:1/-1;display:none">
                        <label class="ha-label" for="pmBulkHotelId">Khách sạn áp dụng hàng loạt *</label>
                        <select name="bulk_hotel_id" id="pmBulkHotelId" class="ha-select">
                            <?php foreach ($manageableHotels as $mh): ?>
                            <option value="<?= (int)$mh['Ma_Khach_San'] ?>" <?= (int)$mh['Ma_Khach_San'] === $defaultBulkHotelId ? 'selected' : '' ?>>
                                #<?= (int)$mh['Ma_Khach_San'] ?> · <?= e($mh['Ten_Khach_San']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="ha-label" for="pmStart">Từ ngày *</label>
                        <input type="date" name="start_date" id="pmStart" class="ha-input" required value="<?= e($viewStart) ?>">
                    </div>
                    <div>
                        <label class="ha-label" for="pmEnd">Đến ngày (tối đa 180 ngày) *</label>
                        <input type="date" name="end_date" id="pmEnd" class="ha-input" required value="<?= e($viewEnd) ?>">
                    </div>

                    <div id="pmPresetBar" style="grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:6px">
                        <span style="font-size:11.8px;font-weight:700;color:#475569;margin-right:4px">Chọn nhanh chu kỳ:</span>
                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-price-preset="7">7 ngày</button>
                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-price-preset="14">14 ngày</button>
                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-blue" data-price-preset="30">30 ngày</button>
                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-blue" data-price-preset="60">60 ngày</button>
                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-blue" data-price-preset="90">90 ngày</button>
                    </div>

                    <div>
                        <label class="ha-label" for="pmDayScope">Phạm vi đêm áp dụng</label>
                        <select name="day_scope" id="pmDayScope" class="ha-select">
                            <option value="all">Tất cả các đêm trong khoảng</option>
                            <option value="weekday">Chỉ đêm ngày thường (CN – T5)</option>
                            <option value="weekend">Chỉ đêm cuối tuần (T6 – T7)</option>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="pmListed">Giá niêm yết (VNĐ/đêm) *</label>
                        <input type="number" name="gia_moi_dem" id="pmListed" class="ha-input" min="1000" max="100000000" step="1000" required placeholder="VD: 1200000">
                    </div>
                    <div>
                        <label class="ha-label" for="pmPromo">Giá khuyến mãi (tùy chọn)</label>
                        <input type="number" name="gia_khuyen_mai" id="pmPromo" class="ha-input" min="1000" max="100000000" step="1000" placeholder="Nhỏ hơn giá niêm yết">
                    </div>
                    <div>
                        <label class="ha-label" for="pmPromoCampaign">Chương trình khuyến mãi</label>
                        <select name="ma_khuyen_mai" id="pmPromoCampaign" class="ha-select">
                            <option value="">— Không gắn chương trình —</option>
                            <?php foreach ($promotions as $km): ?>
                            <option value="<?= (int)$km['Ma_Khuyen_Mai'] ?>">
                                <?= e($km['Ten_Khuyen_Mai']) ?> (<?= haFormatDate((string)$km['Ngay_Bat_Dau']) ?> – <?= haFormatDate((string)$km['Ngay_Ket_Thuc']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="grid-column:1/-1;background:#fff7ed;border:1px solid #fed7aa;border-radius:10px;padding:10px 12px">
                        <label style="display:inline-flex;align-items:center;gap:6px;font-size:12.8px;font-weight:700;color:#9a3412;cursor:pointer">
                            <input type="checkbox" name="use_weekend_price" value="1" id="pmUseWk">
                            Áp dụng giá riêng cho <?= e(haGetWeekendRuleLabel()) ?>
                        </label>
                        <div id="pmWkBox" style="display:none;grid-template-columns:1fr 1fr;gap:10px;margin-top:8px">
                            <div>
                                <label class="ha-label" for="pmWkListed">Giá niêm yết cuối tuần (T6–T7)</label>
                                <input type="number" name="gia_cuoi_tuan" id="pmWkListed" class="ha-input" min="1000" max="100000000" step="1000" placeholder="VD: 1450000">
                            </div>
                            <div>
                                <label class="ha-label" for="pmWkPromo">Giá khuyến mãi cuối tuần (tùy chọn)</label>
                                <input type="number" name="gia_khuyen_mai_cuoi_tuan" id="pmWkPromo" class="ha-input" min="1000" max="100000000" step="1000" placeholder="Nhỏ hơn giá cuối tuần">
                            </div>
                        </div>
                    </div>
                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="pmNote">Ghi chú lý do điều chỉnh</label>
                        <input type="text" name="ghi_chu" id="pmNote" class="ha-input" maxlength="255" placeholder="VD: Phủ giá 90 ngày mùa cao điểm / dịp lễ">
                    </div>
                    <div style="grid-column:1/-1">
                        <label style="display:inline-flex;align-items:center;gap:7px;font-size:12.8px;font-weight:700;color:#334155;cursor:pointer">
                            <input type="checkbox" name="overwrite_existing" id="pmOverwrite" value="1" checked>
                            Cho phép ghi đè các ngày đã có giá (tự động ghi nhận vào lịch sử thay đổi giá)
                        </label>
                    </div>
                </div>
                <div class="ha-modal-foot">
                    <button type="button" class="ha-btn ha-btn--soft" data-ha-modal-close="haPriceModal">Hủy</button>
                    <button type="submit" class="ha-btn ha-btn--primary" id="btnSubmitPriceModal"><i class="fa-solid fa-floppy-disk"></i> Lưu giá phòng</button>
                </div>
            </form>
        </div>
    </div>
    <script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
    function fmtIsoDateVN(iso) {
        if (!iso || !/^\d{4}-\d{2}-\d{2}$/.test(iso)) return iso || '';
        var p = iso.split('-');
        return p[2] + '/' + p[1] + '/' + p[0];
    }
    function togglePriceBulkScope() {
        var isHotel = document.getElementById('pmScopeHotel') && document.getElementById('pmScopeHotel').checked;
        var rw = document.getElementById('pmRoomWrap');
        var hw = document.getElementById('pmHotelWrap');
        var rSel = document.getElementById('pmRoomId');
        if (rw) rw.style.display = isHotel ? 'none' : '';
        if (hw) hw.style.display = isHotel ? '' : 'none';
        if (rSel) rSel.required = !isHotel;
    }
    function applyPriceDurationPreset(days) {
        var sInp = document.getElementById('pmStart');
        var eInp = document.getElementById('pmEnd');
        if (!sInp || !eInp) return;
        var base = sInp.value || '<?= e(date('Y-m-d')) ?>';
        var parts = base.split('-');
        if (parts.length !== 3) return;
        var dt = new Date(Date.UTC(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10)));
        dt.setUTCDate(dt.getUTCDate() + Math.max(1, days) - 1);
        var y = dt.getUTCFullYear();
        var m = String(dt.getUTCMonth() + 1).padStart(2, '0');
        var d = String(dt.getUTCDate()).padStart(2, '0');
        eInp.value = y + '-' + m + '-' + d;
    }
    function openPriceModal(rid, sDate, eDate, listed, promo, isBulk) {
        document.getElementById('haPriceModalTitle').textContent = isBulk
            ? 'Cập nhật giá hàng loạt theo khoảng ngày'
            : ('Cập nhật giá phòng (' + fmtIsoDateVN(sDate) + ')');

        var scopeWrap = document.getElementById('pmScopeWrap');
        var scopeSingle = document.getElementById('pmScopeSingle');
        if (scopeWrap) scopeWrap.style.display = isBulk ? '' : 'none';
        if (scopeSingle) scopeSingle.checked = true;
        togglePriceBulkScope();

        var sel = document.getElementById('pmRoomId');
        if (sel && rid) sel.value = String(rid);
        document.getElementById('pmStart').value = sDate || '';
        document.getElementById('pmEnd').value = eDate || sDate || '';
        document.getElementById('pmListed').value = listed || '';
        document.getElementById('pmPromo').value = promo || '';

        // Reset hoàn toàn các trường phụ để không rò rỉ trạng thái giữa các lần mở modal
        var ds = document.getElementById('pmDayScope');
        if (ds) ds.value = 'all';
        var km = document.getElementById('pmPromoCampaign');
        if (km) km.value = '';
        var wkChk = document.getElementById('pmUseWk');
        var wkBox = document.getElementById('pmWkBox');
        if (wkChk) wkChk.checked = false;
        if (wkBox) wkBox.style.display = 'none';
        var wkL = document.getElementById('pmWkListed');
        var wkP = document.getElementById('pmWkPromo');
        if (wkL) wkL.value = '';
        if (wkP) wkP.value = '';
        var note = document.getElementById('pmNote');
        if (note) note.value = '';
        var ov = document.getElementById('pmOverwrite');
        if (ov) ov.checked = true;

        window.haOpenModal('haPriceModal');
    }

    document.addEventListener('DOMContentLoaded', function () {
        var scopeSingle = document.getElementById('pmScopeSingle');
        var scopeHotel = document.getElementById('pmScopeHotel');
        if (scopeSingle) scopeSingle.addEventListener('change', togglePriceBulkScope);
        if (scopeHotel) scopeHotel.addEventListener('change', togglePriceBulkScope);

        var useWk = document.getElementById('pmUseWk');
        if (useWk) {
            useWk.addEventListener('change', function () {
                var box = document.getElementById('pmWkBox');
                if (box) box.style.display = useWk.checked ? 'grid' : 'none';
            });
        }
    });

    document.addEventListener('click', function (e) {
        var openBtn = e.target.closest('[data-open-price-modal]');
        if (openBtn) {
            openPriceModal(
                parseInt(openBtn.getAttribute('data-rid') || '0', 10),
                openBtn.getAttribute('data-sdate') || '',
                openBtn.getAttribute('data-edate') || '',
                openBtn.getAttribute('data-listed') || '',
                openBtn.getAttribute('data-promo') || '',
                openBtn.getAttribute('data-bulk') === '1'
            );
            return;
        }
        var presetBtn = e.target.closest('[data-price-preset]');
        if (presetBtn) {
            var d = parseInt(presetBtn.getAttribute('data-price-preset') || '0', 10);
            if (d > 0) applyPriceDurationPreset(d);
        }
    });
    </script>
    <?php endif; ?>
</div>
