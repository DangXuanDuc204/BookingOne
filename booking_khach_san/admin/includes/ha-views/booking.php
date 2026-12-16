<?php
/**
 * [BC157 + BC158] Hotel Admin Booking Management View (Inspired by Nhom 9 — Hinh 5.17)
 * Preserves 100% of CSRF/RBAC/booking transition logic in admin/dat-phong/index.php.
 * Adopts shared ha-ui-helpers.php for localized badges, dd/mm/yyyy dates, and severity-tiered alerts.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
if (!function_exists('haFormatDate') && is_file(__DIR__ . '/../../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
}

$filterPayStatus = trim((string)($_GET['payment_status'] ?? ''));
$filteredBookings = $bookings;
if ($filterPayStatus !== '') {
    $filteredBookings = array_values(array_filter($bookings, static function (array $b) use ($filterPayStatus): bool {
        $ps = (string)($b['_pay_info']['status'] ?? ($b['Trang_Thai_Thanh_Toan'] ?? ''));
        return $ps === $filterPayStatus;
    }));
}

// Compute real scope KPI counts (respecting hotel switcher scope, independent of status filter)
$bkKpi = ['total' => 0, 'pending' => 0, 'confirmed' => 0, 'cancelled' => 0];
if (!empty($allowedHotelMap)) {
    $kpiScopeIds = $rawHotelId > 0 ? [$rawHotelId] : array_keys($allowedHotelMap);
    $kpiIn = implode(',', array_map('intval', $kpiScopeIds));
    try {
        $rKpi = $db->query("
            SELECT COUNT(*) AS total,
                   SUM(CASE WHEN Trang_Thai_Dat_Phong = 'cho_xac_nhan' THEN 1 ELSE 0 END) AS pending,
                   SUM(CASE WHEN Trang_Thai_Dat_Phong IN ('da_xac_nhan','da_nhan_phong','da_tra_phong') THEN 1 ELSE 0 END) AS confirmed,
                   SUM(CASE WHEN Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END) AS cancelled
            FROM DATPHONG
            WHERE Ma_Khach_San IN ($kpiIn)
        ")->fetch(PDO::FETCH_ASSOC);
        if ($rKpi) {
            $bkKpi['total']     = (int)$rKpi['total'];
            $bkKpi['pending']   = (int)$rKpi['pending'];
            $bkKpi['confirmed'] = (int)$rKpi['confirmed'];
            $bkKpi['cancelled'] = (int)$rKpi['cancelled'];
        }
    } catch (Throwable $e) {
    }
}

$bkAlertCounts = $bookingAlertsSummary['counts'] ?? [];
$bkAlertList   = $bookingAlertsSummary['alerts'] ?? [];
$overduePendingCount = (int)($bkAlertCounts['expired_unpaid_holds'] ?? 0)
    + (int)($bkAlertCounts['past_stay_paid_pending'] ?? 0)
    + (int)($bkAlertCounts['past_stay_unpaid_pending'] ?? 0);

// Pagination
$perPage     = 12;
$totalRows   = count($filteredBookings);
$totalPages  = max(1, (int)ceil($totalRows / $perPage));
$curPage     = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedRows   = array_slice($filteredBookings, ($curPage - 1) * $perPage, $perPage);

$payFilterOptions = [
    'chua_thanh_toan'  => 'Chưa thanh toán',
    'cho_xac_nhan_coc' => 'Chờ xác nhận cọc',
    'dat_coc'          => 'Đã đặt cọc',
    'da_thanh_toan'    => 'Đã thanh toán đủ',
    'that_bai'         => 'Thất bại',
    'hoan_tien'        => 'Đã hoàn tiền',
];
$scopeQuerySuffix = $rawHotelId > 0 ? ('?hotel_id=' . $rawHotelId) : '';
?>
<div class="ha-page">
    <!-- Header -->
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div>
            <h1 style="margin:0 0 4px;font-size:22px;font-weight:800;color:#0f172a">Quản lý booking và thanh toán</h1>
            <p style="margin:0;font-size:13.2px;color:#64748b">Quản lý đơn đặt phòng, xác nhận giữ phòng, nhận/trả phòng và trạng thái thanh toán theo phạm vi khách sạn được giao.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php<?= e($scopeQuerySuffix) ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-bell-concierge"></i> Màn hình Check-in / Check-out
            </a>
        </div>
    </div>

    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <?php if (empty($manageableHotels)): ?>
    <div class="ha-card ha-empty">
        <i class="fa-solid fa-calendar-xmark"></i>
        <p style="margin:0">Tài khoản của bạn hiện chưa có khách sạn nào được phân công.</p>
    </div>
    <?php else: ?>

    <?php
    $bkAlertDisplay = ($filters['status'] ?? '') === 'cho_xac_nhan'
        ? array_values(array_filter($bkAlertList ?? [], static fn($a) => !str_contains((string)($a['key'] ?? ''), 'pending')))
        : ($bkAlertList ?? []);
    if (!empty($bkAlertDisplay) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($bkAlertDisplay, ['heading' => 'Cảnh báo vận hành đơn đặt phòng', 'max_visible' => 3]) ?>
    <?php endif; ?>

    <!-- [BC173 / WR-ADM-014] Hàng đợi duyệt yêu cầu gia hạn lưu trú của Hotel Admin -->
    <?php if (!empty($pendingExtensions)): ?>
    <section class="ha-card" id="haExtensionQueue" style="border:1px solid #bfdbfe;border-left:3px solid #0064d2;background:#f8fafc">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-calendar-plus"></i> YÊU CẦU GIA HẠN LƯU TRÚ</span>
                <h2 class="ha-card-title">Hàng đợi duyệt gia hạn phòng (<?= count($pendingExtensions) ?> yêu cầu)</h2>
                <p class="ha-card-sub">Duyệt yêu cầu sẽ tự động kiểm tra &amp; trừ tồn phòng cho tất cả hạng phòng trong đơn, cập nhật ngày trả phòng và gửi thông báo cho khách.</p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= count($pendingExtensions) ?> chờ xử lý</span>
        </div>
        <div class="ha-table-wrap">
            <table class="ha-table ha-table--compact" style="background:#fff">
                <thead>
                    <tr>
                        <th>Đơn &amp; Khách hàng</th>
                        <th>Phòng &amp; Gia hạn</th>
                        <th class="adm-money">Phụ thu dự kiến</th>
                        <th style="text-align:right">Xử lý yêu cầu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingExtensions as $pExt):
                        $extReqId = (int)$pExt['Ma_Yeu_Cau'];
                        $extBid   = (int)$pExt['Ma_Dat_Phong'];
                    ?>
                    <tr>
                        <td>
                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= $extBid ?><?= $rawHotelId > 0 ? ('&hotel_id=' . $rawHotelId) : '' ?>" class="adm-code-pill" style="font-weight:800;color:#0064d2;text-decoration:none">
                                <?= e((string)$pExt['Ma_Don_Dat_Phong']) ?> (#<?= $extBid ?>)
                            </a>
                            <div style="font-size:11.6px;color:#334155"><strong><?= e((string)$pExt['Ten_Nguoi_Lien_He']) ?></strong> · <?= e((string)$pExt['So_Dien_Thoai_Lien_He']) ?></div>
                            <div style="font-size:11px;color:#64748b"><?= e((string)$pExt['Ten_Khach_San']) ?></div>
                        </td>
                        <td>
                            <div style="font-size:11.8px;font-weight:700;color:#0f172a"><?= e((string)($pExt['Room_Summary'] ?: 'Hạng phòng đã đặt')) ?></div>
                            <div style="font-size:11.6px;color:#0369a1;margin-top:2px">
                                <?= e(haFormatDate((string)$pExt['Ngay_Tra_Cu'])) ?> → <strong><?= e(haFormatDate((string)$pExt['Ngay_Tra_Moi'])) ?></strong>
                                (+<?= (int)$pExt['So_Dem_Them'] ?> đêm)
                            </div>
                            <?php if (!empty($pExt['Ghi_Chu'])): ?>
                            <div style="font-size:11px;color:#64748b;margin-top:2px"><?= e((string)$pExt['Ghi_Chu']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-money" style="color:#047857">
                            <?= formatPrice((float)($pExt['Chi_Phi_Du_Kien'] ?? 0)) ?>
                        </td>
                        <td style="text-align:right">
                            <div style="display:flex;flex-direction:column;gap:5px;align-items:flex-end">
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>#haExtensionQueue" style="display:inline-flex;gap:5px;align-items:center;flex-wrap:wrap;justify-content:flex-end">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_extension_request">
                                    <input type="hidden" name="request_id" value="<?= $extReqId ?>">
                                    <label for="haExtAppNote_<?= $extReqId ?>" class="sr-only">Ghi chú duyệt gia hạn #<?= $extReqId ?></label>
                                    <input id="haExtAppNote_<?= $extReqId ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="width:140px;padding:4px 8px;font-size:11.5px" placeholder="Ghi chú duyệt...">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" data-ha-confirm-title="Duyệt &amp; áp dụng gia hạn" data-ha-confirm="Xác nhận duyệt gia hạn #<?= $extReqId ?> cho đơn <?= e((string)$pExt['Ma_Don_Dat_Phong']) ?> đến <?= e(haFormatDate((string)$pExt['Ngay_Tra_Moi'])) ?>? Hệ thống sẽ tự động khóa &amp; trừ tồn phòng cho tất cả hạng phòng trong đơn.">
                                        <i class="fa-solid fa-check"></i> Duyệt gia hạn
                                    </button>
                                </form>
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>#haExtensionQueue" style="display:inline-flex;gap:5px;align-items:center;flex-wrap:wrap;justify-content:flex-end">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="reject_extension_request">
                                    <input type="hidden" name="request_id" value="<?= $extReqId ?>">
                                    <label for="haExtRejNote_<?= $extReqId ?>" class="sr-only">Lý do từ chối gia hạn #<?= $extReqId ?></label>
                                    <input id="haExtRejNote_<?= $extReqId ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="width:140px;padding:4px 8px;font-size:11.5px;border-color:#fca5a5" placeholder="Lý do từ chối *">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">
                                        <i class="fa-solid fa-xmark"></i> Từ chối
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <!-- Hàng đợi duyệt yêu cầu đổi ngày lưu trú & cấu hình chế độ đổi ngày -->
    <?php if (empty($pendingDateChangeRequests)): ?>
    <details class="ha-card ha-card--tight" id="haRescheduleQueue">
        <summary style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:10px;list-style:none;font-size:13.2px;font-weight:700;color:#334155">
            <span><i class="fa-solid fa-sliders" style="color:#0284c7;margin-right:7px"></i>Cấu hình chế độ đổi ngày phòng</span>
            <span class="ha-badge ha-badge--green" style="font-size:11.5px"><i class="fa-solid fa-circle-check"></i> 0 yêu cầu chờ duyệt</span>
        </summary>
        <div style="margin-top:12px">
    <?php else: ?>
    <section class="ha-card" id="haRescheduleQueue" style="border:1px solid #fcd34d;border-left:4px solid #d97706;background:#ffffff">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-calendar-days"></i> YÊU CẦU ĐỔI NGÀY LƯU TRÚ</span>
                <h2 class="ha-card-title">Hàng đợi duyệt đổi ngày lưu trú (<?= count($pendingDateChangeRequests) ?> chờ duyệt)</h2>
                <p class="ha-card-sub">
                    Kiểm tra hạng phòng, chênh lệch tiền và xác nhận đổi ngày trước khi có hiệu lực.
                </p>
            </div>
            <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-clock"></i> <?= count($pendingDateChangeRequests) ?> chờ xét duyệt</span>
        </div>
    <?php endif; ?>

        <!-- Cấu hình nhanh chế độ đổi ngày cho khách sạn đang làm việc -->
        <?php if (!empty($manageableHotels)):
            $haPolHotelId = $policyTargetHotelId > 0 ? $policyTargetHotelId : (int)($manageableHotels[0]['Ma_Khach_San'] ?? 0);
            $haPolMode    = (string)($activeHotelDateChangePolicy['mode'] ?? 'require_approval');
            $haPolSla     = (int)($activeHotelDateChangePolicy['sla_hours'] ?? 24);
        ?>
        <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>#haRescheduleQueue"
              id="haReschedulePolicyForm"
              style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:9px 12px;margin-bottom:<?= !empty($pendingDateChangeRequests) ? '12px' : '0' ?>">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="update_hotel_reschedule_policy">
            <input type="hidden" name="policy_hotel_id" value="<?= $haPolHotelId ?>">
            <span style="font-size:12px;font-weight:800;color:#334155"><i class="fa-solid fa-sliders" style="color:#64748b;margin-right:4px"></i>Chế độ đổi ngày:</span>
            <label for="haReschPolMode" class="sr-only">Chế độ xử lý yêu cầu đổi ngày</label>
            <select id="haReschPolMode" name="che_do_doi_ngay" class="ha-select" style="width:auto;padding:5px 9px;font-size:12px">
                <option value="require_approval" <?= $haPolMode === 'require_approval' ? 'selected' : '' ?>>Cần khách sạn xét duyệt (Mặc định)</option>
                <option value="instant" <?= $haPolMode === 'instant' ? 'selected' : '' ?>>Đổi ngày tự động (không cần chờ duyệt)</option>
            </select>
            <label for="haReschPolSla" style="display:inline-flex;align-items:center;gap:5px;font-size:12px;color:#475569">
                Hạn xử lý:
                <input id="haReschPolSla" type="number" name="han_xu_ly_doi_ngay_gio" min="1" max="168" value="<?= $haPolSla ?>" class="ha-input" style="width:68px;padding:5px 7px;font-size:12px">
                giờ
            </label>
            <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">
                <i class="fa-solid fa-floppy-disk"></i> Lưu cấu hình
            </button>
        </form>
        <?php endif; ?>

        <?php if (empty($pendingDateChangeRequests)): ?>
        <div style="font-size:12.8px;color:#64748b;padding:6px 4px">
            <i class="fa-solid fa-circle-check" style="color:#047857"></i>
            Hiện không có yêu cầu đổi ngày lưu trú nào đang chờ khách sạn xét duyệt.
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table ha-table--compact" style="background:#fff">
                <thead>
                    <tr>
                        <th>Đơn &amp; Khách hàng</th>
                        <th>Hạng phòng &amp; Lịch đổi ngày</th>
                        <th class="adm-money">Tài chính &amp; Chênh lệch</th>
                        <th style="text-align:right">Xét duyệt yêu cầu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingDateChangeRequests as $pDc):
                        $dcReqId = (int)$pDc['Ma_Yeu_Cau_Doi_Ngay'];
                        $dcBid   = (int)$pDc['Ma_Dat_Phong'];
                        $dcDiff  = (float)($pDc['Chenh_Lech_Tien'] ?? 0);
                        $dcDue   = (float)($pDc['Con_Thieu_Sau_Doi'] ?? 0);
                        $dcOver  = (float)($pDc['Tra_Du_Sau_Doi'] ?? 0);
                    ?>
                    <tr>
                        <td>
                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= $dcBid ?><?= $rawHotelId > 0 ? ('&hotel_id=' . $rawHotelId) : '' ?>" class="adm-code-pill" style="font-weight:800;color:#0064d2;text-decoration:none">
                                #DN<?= $dcReqId ?> · <?= e((string)$pDc['Ma_Don_Dat_Phong']) ?> (#<?= $dcBid ?>)
                            </a>
                            <div style="font-size:11.6px;color:#334155"><strong><?= e((string)$pDc['Ten_Nguoi_Lien_He']) ?></strong> · <?= e((string)$pDc['So_Dien_Thoai_Lien_He']) ?></div>
                            <div style="font-size:11px;color:#64748b"><?= e((string)$pDc['Ten_Khach_San']) ?></div>
                            <div style="font-size:11px;color:#b45309;font-weight:700;margin-top:2px">Hạn duyệt: <?= e(haFormatDateTime((string)$pDc['Han_Xu_Ly'])) ?></div>
                        </td>
                        <td>
                            <div style="font-size:11.8px;font-weight:700;color:#0f172a">
                                <?= e((string)($pDc['Room_Summary'] ?: 'Hạng phòng đã đặt')) ?>
                                <?php if ((int)($pDc['Room_Types_Count'] ?? 1) > 1): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 5px">Đa phòng (<?= (int)$pDc['Room_Types_Count'] ?> hạng)</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:11.4px;color:#64748b;margin-top:2px">
                                Cũ: <?= e(haFormatDate((string)$pDc['Ngay_Nhan_Cu'])) ?> → <?= e(haFormatDate((string)$pDc['Ngay_Tra_Cu'])) ?> (<?= (int)$pDc['So_Dem_Cu'] ?>đ)
                            </div>
                            <div style="font-size:11.8px;color:#0064d2;font-weight:800;margin-top:1px">
                                Mới: <?= e(haFormatDate((string)$pDc['Ngay_Nhan_Moi'])) ?> → <?= e(haFormatDate((string)$pDc['Ngay_Tra_Moi'])) ?> (<?= (int)$pDc['So_Dem_Moi'] ?>đ)
                            </div>
                            <?php if (!empty($pDc['Ly_Do_Khach'])): ?>
                            <div style="font-size:11.2px;color:#475569;margin-top:3px"><strong>Lý do khách:</strong> <?= e((string)$pDc['Ly_Do_Khach']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-money">
                            <div style="font-size:11.2px;color:#64748b;font-weight:500">Cũ: <?= formatPrice((float)$pDc['Tong_Tien_Cu']) ?></div>
                            <div style="font-size:12px;font-weight:700;color:#0f172a">Mới: <?= formatPrice((float)$pDc['Tong_Tien_Moi']) ?></div>
                            <div style="font-size:12.5px;font-weight:800;color:<?= $dcDiff > 0.01 ? '#b45309' : ($dcDiff < -0.01 ? '#047857' : '#475569') ?>">
                                <?= $dcDiff > 0.01 ? '+' : '' ?><?= formatPrice($dcDiff) ?>
                            </div>
                            <?php if ($dcDue > 0.01): ?>
                            <div style="font-size:10.8px;color:#b91c1c">Khách bù VNPAY: <?= formatPrice($dcDue) ?></div>
                            <?php elseif ($dcOver > 0.01): ?>
                            <div style="font-size:10.8px;color:#0369a1">Trả dư chờ hoàn: <?= formatPrice($dcOver) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right">
                            <div style="display:flex;flex-direction:column;gap:5px;align-items:flex-end">
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>#haRescheduleQueue" style="display:inline-flex;gap:5px;align-items:center;flex-wrap:wrap;justify-content:flex-end">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_date_change_request">
                                    <input type="hidden" name="request_id" value="<?= $dcReqId ?>">
                                    <label for="haDcAppNote_<?= $dcReqId ?>" class="sr-only">Ghi chú duyệt đổi ngày #DN<?= $dcReqId ?></label>
                                    <input id="haDcAppNote_<?= $dcReqId ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="width:140px;padding:4px 8px;font-size:11.5px" placeholder="Ghi chú duyệt...">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary"
                                            data-ha-confirm-title="Duyệt yêu cầu đổi ngày #DN<?= $dcReqId ?>"
                                            data-ha-confirm="Xác nhận duyệt đổi ngày #DN<?= $dcReqId ?> cho đơn <?= e((string)$pDc['Ma_Don_Dat_Phong']) ?> sang <?= e(haFormatDate((string)$pDc['Ngay_Nhan_Moi'])) ?> → <?= e(haFormatDate((string)$pDc['Ngay_Tra_Moi'])) ?>? Hệ thống sẽ kiểm tra &amp; dịch chuyển tồn phòng nguyên tử cho tất cả hạng phòng.">
                                        <i class="fa-solid fa-check"></i> Duyệt đổi ngày
                                    </button>
                                </form>
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>#haRescheduleQueue" style="display:inline-flex;gap:5px;align-items:center;flex-wrap:wrap;justify-content:flex-end">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="reject_date_change_request">
                                    <input type="hidden" name="request_id" value="<?= $dcReqId ?>">
                                    <label for="haDcRejNote_<?= $dcReqId ?>" class="sr-only">Lý do từ chối đổi ngày #DN<?= $dcReqId ?></label>
                                    <input id="haDcRejNote_<?= $dcReqId ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="width:140px;padding:4px 8px;font-size:11.5px;border-color:#fca5a5" placeholder="Lý do từ chối *">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger"
                                            data-ha-confirm-title="Từ chối đổi ngày #DN<?= $dcReqId ?>"
                                            data-ha-confirm="Xác nhận TỪ CHỐI yêu cầu đổi ngày #DN<?= $dcReqId ?> của đơn <?= e((string)$pDc['Ma_Don_Dat_Phong']) ?>? Đơn và tồn phòng gốc sẽ giữ nguyên."
                                            data-ha-confirm-tone="danger">
                                        <i class="fa-solid fa-xmark"></i> Từ chối
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    <?php if (empty($pendingDateChangeRequests)): ?>
        </div>
    </details>
    <?php else: ?>
    </section>
    <?php endif; ?>

    <!-- 4 Calm Neutral KPI Cards -->
    <section class="ha-grad-grid-4">
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Tổng booking</div>
            <div class="ha-grad-val"><?= number_format($bkKpi['total']) ?></div>
            <div class="ha-grad-sub">Toàn bộ đơn trong phạm vi</div>
        </div>
        <div class="ha-grad-kpi<?= $overduePendingCount > 0 ? ' ha-grad-kpi--warn' : '' ?>">
            <div class="ha-grad-lbl">Chờ xác nhận</div>
            <div class="ha-grad-val"><?= number_format($bkKpi['pending']) ?></div>
            <div class="ha-grad-sub">
                <?php if ($overduePendingCount > 0): ?>
                    Gồm <?= number_format($overduePendingCount) ?> đơn quá hạn cần đối soát
                <?php else: ?>
                    Cần nhập mã xác nhận KS
                <?php endif; ?>
            </div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Đã xác nhận &amp; Hoàn thành</div>
            <div class="ha-grad-val"><?= number_format($bkKpi['confirmed']) ?></div>
            <div class="ha-grad-sub">Xác nhận / Lưu trú / Đã trả</div>
        </div>
        <div class="ha-grad-kpi">
            <div class="ha-grad-lbl">Đã hủy</div>
            <div class="ha-grad-val"><?= number_format($bkKpi['cancelled']) ?></div>
            <div class="ha-grad-sub">Đơn hủy, từ chối hoặc hết hạn</div>
        </div>
    </section>

    <!-- Unified Filter Bar -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/dat-phong/" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end">
            <div>
                <label class="ha-label" for="haBkFilterCode">Từ khóa</label>
                <input id="haBkFilterCode" type="text" name="booking_code" class="ha-input" placeholder="Mã đơn, tên khách..." value="<?= e($filters['booking_code']) ?>">
            </div>
            <input type="hidden" name="hotel_id" value="<?= (int)($filters['hotel_id'] ?: $activeScopeHid) ?>">
            <div>
                <label class="ha-label" for="haBkFilterDate">Ngày lưu trú</label>
                <input id="haBkFilterDate" type="date" name="stay_date" class="ha-input" value="<?= e($filters['stay_date']) ?>">
            </div>
            <div>
                <label class="ha-label" for="haBkFilterStatus">Trạng thái booking</label>
                <select id="haBkFilterStatus" name="status" class="ha-select">
                    <option value="">Tất cả</option>
                    <?php foreach (['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'da_huy'] as $stCode):
                        $stMeta = function_exists('haGetBookingStatusMeta') ? haGetBookingStatusMeta($stCode) : getPartnerBookingStatusMeta($stCode);
                    ?>
                    <option value="<?= $stCode ?>" <?= $filters['status'] === $stCode ? 'selected' : '' ?>><?= e($stMeta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="haBkFilterPay">Trạng thái thanh toán</label>
                <select id="haBkFilterPay" name="payment_status" class="ha-select">
                    <option value="">Tất cả</option>
                    <?php foreach ($payFilterOptions as $pk => $pl): ?>
                    <option value="<?= $pk ?>" <?= $filterPayStatus === $pk ? 'selected' : '' ?>><?= e($pl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex;gap:8px">
                <button type="submit" class="ha-btn ha-btn--primary" style="flex:1"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/dat-phong/" class="ha-btn ha-btn--soft">Làm mới</a>
            </div>
        </form>
    </section>

    <!-- Selected Booking Detail Workspace -->
    <?php if ($detailData):
        $dp       = $detailData['booking'];
        $payInfo  = $detailData['pay_info'];
        $lc       = $detailData['lifecycle'] ?? evaluateBookingLifecycleState($db, $dp, $payInfo);
        $nextOpts = $transitions[(string)$dp['Trang_Thai_Dat_Phong']] ?? [];
        $detailActionUrl = BASE_URL . 'admin/dat-phong/?view_id=' . (int)$dp['Ma_Dat_Phong'] . ($rawHotelId > 0 ? '&hotel_id=' . $rawHotelId : '');
        $detailCloseUrl  = BASE_URL . 'admin/dat-phong/' . $scopeQuerySuffix;
    ?>
    <style>
    .ha-bk-modal-backdrop {
        position: fixed; inset: 0; z-index: 1200;
        background: rgba(15, 23, 42, 0.56); backdrop-filter: blur(3px);
        display: flex; align-items: center; justify-content: center;
        padding: 20px; overflow-y: auto;
    }
    .ha-bk-modal-dialog {
        width: 100%; max-width: 980px; max-height: 90vh; overflow-y: auto;
        background: #ffffff; border: 1px solid #cbd5e1; border-radius: 18px;
        padding: 24px 26px; box-shadow: 0 24px 60px -12px rgba(15, 23, 42, 0.40);
        animation: haBkPopIn .18s ease-out;
    }
    @keyframes haBkPopIn {
        from { opacity: 0; transform: translateY(10px) scale(0.985); }
        to   { opacity: 1; transform: translateY(0) scale(1); }
    }
    </style>
    <div class="ha-bk-modal-backdrop" id="haBkDetailModal" data-close-url="<?= e($detailCloseUrl) ?>" role="dialog" aria-modal="true" aria-label="Chi tiết đơn đặt phòng <?= e($dp['Ma_Don_Dat_Phong']) ?>">
    <section class="ha-bk-modal-dialog">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-file-invoice"></i> CHI TIẾT ĐƠN ĐẶT PHÒNG</span>
                <h2 class="ha-card-title" style="font-size:19px"><?= e($dp['Ma_Don_Dat_Phong']) ?> <span style="color:#64748b;font-weight:600">(#<?= (int)$dp['Ma_Dat_Phong'] ?>)</span></h2>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <?= haRenderBookingStatusBadge((string)$dp['Trang_Thai_Dat_Phong']) ?>
                <?= haRenderPaymentStatusBadge((string)$payInfo['status']) ?>
                <span class="ha-badge <?= e($lc['schedule_badge_class']) ?>"><?= e($lc['schedule_badge_label']) ?></span>
                <?php if (!empty($lc['is_protected_booking'])): ?>
                <span class="ha-badge ha-badge--amber" title="<?= e((string)($lc['protected_hold_note'] ?? 'Đơn nằm trong danh sách bảo vệ lịch sử/đối soát')) ?>"><i class="fa-solid fa-shield-halved"></i> Bảo vệ</span>
                <?php endif; ?>
                <a href="<?= e($detailCloseUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft" style="font-weight:800"><i class="fa-solid fa-xmark"></i> Đóng</a>
            </div>
        </div>

        <div class="ha-grid-3" style="margin-bottom:14px">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin khách hàng</div>
                <div class="ha-field-val"><?= e($dp['Ten_Nguoi_Lien_He']) ?></div>
                <div style="font-size:12.4px;color:#475569;margin-top:4px">
                    <i class="fa-solid fa-phone" style="color:#0284c7;width:16px"></i> <?= e($dp['So_Dien_Thoai_Lien_He']) ?><br>
                    <i class="fa-solid fa-envelope" style="color:#0284c7;width:16px"></i> <?= e((string)($dp['Email_Lien_He'] ?? '—')) ?>
                </div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Lưu trú &amp; Phòng</div>
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:5px">
                    <?= renderAdminHotelThumbHtml($bkCoverMap[(int)($dp['Ma_Khach_San'] ?? 0)] ?? null, (string)$dp['Ten_Khach_San'], 48, 34) ?>
                    <strong><?= e($dp['Ten_Khach_San']) ?></strong>
                </div>
                <div style="font-size:12.4px;color:#334155">
                    <?php
                    $haDetRooms = !empty($detailData['rooms']) ? $detailData['rooms'] : ($dpRoomsMap[(int)$dp['Ma_Dat_Phong']] ?? []);
                    $haDetTotalRooms = 0;
                    foreach ($haDetRooms as $rm):
                        $rmQty = max(1, (int)($rm['So_Luong_Phong'] ?? 1));
                        $haDetTotalRooms += $rmQty;
                        $haRmBedStr = isset($dpFormatRoomBedSummary) && is_callable($dpFormatRoomBedSummary) ? $dpFormatRoomBedSummary($rm) : trim((string)($rm['Loai_Giuong'] ?? ''));
                    ?>
                        <div style="display:flex;justify-content:space-between;gap:8px;padding:3px 0;border-bottom:1px dashed #e2e8f0">
                            <div>
                                <span>• <?= e($rm['Ten_Loai_Phong']) ?> × <strong><?= $rmQty ?> phòng</strong>
                                    <?php if (isset($rm['So_Nguoi_Lon'])): ?>
                                        <span style="color:#64748b;font-size:11.2px">(<?= (int)$rm['So_Nguoi_Lon'] ?> NL<?= (int)($rm['So_Tre_Em'] ?? 0) > 0 ? (', ' . (int)$rm['So_Tre_Em'] . ' TE') : '' ?>)</span>
                                    <?php endif; ?>
                                </span>
                                <?php if ($haRmBedStr !== ''): ?>
                                    <div style="font-size:11px;color:#0369a1;margin-left:10px">
                                        <i class="fa-solid fa-bed" style="font-size:9.8px"></i> Giường/phòng: <?= e($haRmBedStr) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php if (isset($rm['Thanh_Tien'])): ?>
                            <strong style="white-space:nowrap"><?= formatPrice((float)$rm['Thanh_Tien']) ?></strong>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if (count($haDetRooms) > 1): ?>
                        <div style="margin:4px 0"><span class="ha-badge ha-badge--blue" style="font-size:10.5px"><i class="fa-solid fa-layer-group"></i> Đơn đa hạng phòng: <?= count($haDetRooms) ?> loại · <?= $haDetTotalRooms ?> phòng</span></div>
                    <?php endif; ?>
                    <?php if (!empty($detailAssignedRooms)): ?>
                        <div style="margin:4px 0;display:flex;flex-wrap:wrap;gap:4px;align-items:center">
                            <span style="font-size:11.5px;color:#475569">Phòng vật lý:</span>
                            <?php foreach ($detailAssignedRooms as $ar): ?>
                            <span class="ha-badge <?= ($ar['Trang_Thai'] ?? '') === 'dang_o' ? 'ha-badge--green' : 'ha-badge--slate' ?>" style="font-size:10.5px">
                                <i class="fa-solid fa-door-closed"></i> P.<?= e((string)$ar['So_Phong']) ?><?= !empty($ar['Tang']) ? (' (T.' . e((string)$ar['Tang']) . ')') : '' ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div style="margin-top:4px">Thời gian: <strong><?= e(haFormatDateRange($dp['Ngay_Nhan_Phong'], $dp['Ngay_Tra_Phong'])) ?></strong> (<?= (int)$dp['So_Dem'] ?> đêm)</div>
                    <div>Giờ chuẩn KS: Nhận từ <strong><?= e($lc['checkin_time']) ?></strong> · Trả trước <strong><?= e($lc['checkout_time']) ?></strong></div>
                    <div>Mã xác nhận KS (PMS):
                        <?php if (!empty($dp['Ma_Xac_Nhan_Khach_San'])): ?>
                            <span class="ha-badge ha-badge--blue"><?= e($dp['Ma_Xac_Nhan_Khach_San']) ?></span>
                        <?php else: ?>
                            <span style="color:#d97706;font-weight:700">Chưa cấp</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($dp['Ghi_Chu_Xac_Nhan_Khach_San'])): ?>
                    <div style="margin-top:4px;color:#475569">Ghi chú / Nhật ký lễ tân: <strong><?= e(function_exists('admFormatEmbeddedIsoDates') ? admFormatEmbeddedIsoDates((string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) : (string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) ?></strong></div>
                    <?php endif; ?>
                    <?php if (!empty($dp['Ly_Do_Giai_Phong'])): ?>
                    <div style="margin-top:4px;color:#b91c1c">Lý do giải phóng / hủy: <strong><?= e(function_exists('admFormatEmbeddedIsoDates') ? admFormatEmbeddedIsoDates((string)$dp['Ly_Do_Giai_Phong']) : (string)$dp['Ly_Do_Giai_Phong']) ?></strong></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php
                $haTongTien  = round((float)($payInfo['tong_phai_thanh_toan'] ?? ($dp['Tong_Tien'] ?? 0)), 2);
                $haTamTinh   = round((float)($dp['Tam_Tinh'] ?? 0), 2);
                $haSvcTotal  = 0.0;
                foreach ((array)($detailData['services'] ?? []) as $_svItem) {
                    $haSvcTotal += (float)($_svItem['Thanh_Tien'] ?? 0);
                }
                $haSvcTotal  = round($haSvcTotal, 2);
                $haDiscount  = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);
                $haStoredTax = isset($dp['Thue_Phi']) ? round(max(0.0, (float)$dp['Thue_Phi']), 2) : 0.0;
                $haResidTax  = ($haTamTinh > 0.01)
                    ? round($haTongTien - ($haTamTinh + $haSvcTotal - $haDiscount), 2)
                    : $haStoredTax;
                $haTaxShow   = ($haStoredTax > 0.01 && abs($haStoredTax - $haResidTax) <= 1.0)
                    ? $haStoredTax
                    : max(0.0, $haResidTax);
            ?>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thanh toán (Chỉ đọc)</div>
                <div style="font-size:12.6px;color:#334155;line-height:1.6">
                    <div style="display:flex;flex-direction:column;gap:2px;font-size:12.2px;margin-bottom:6px">
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Tiền phòng (Tạm tính):</span>
                            <strong><?= formatPrice($haTamTinh) ?></strong>
                        </div>
                        <?php if ($haSvcTotal > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Dịch vụ đi kèm:</span>
                            <strong><?= formatPrice($haSvcTotal) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php if ($haDiscount > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#15803d">Giảm giá<?= !empty($dp['Ma_Code_Giam_Gia']) ? ' (' . e((string)$dp['Ma_Code_Giam_Gia']) . ')' : '' ?>:</span>
                            <strong style="color:#15803d">-<?= formatPrice($haDiscount) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php if ($haTaxShow > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Thuế VAT &amp; phí:</span>
                            <strong><?= formatPrice($haTaxShow) ?></strong>
                        </div>
                        <?php endif; ?>
                        <div style="display:flex;justify-content:space-between;gap:8px;border-top:1px solid #e2e8f0;margin-top:3px;padding-top:4px;font-size:12.8px">
                            <span style="font-weight:700;color:#0f172a">Tổng thanh toán:</span>
                            <strong style="color:#0f172a"><?= formatPrice($haTongTien) ?></strong>
                        </div>
                    </div>
                    <?= $payInfo['status'] === 'dat_coc' ? 'Đã đặt cọc' : 'Đã thanh toán' ?>: <strong style="color:#15803d"><?= formatPrice($payInfo['da_thanh_toan']) ?></strong><br>
                    Còn lại: <strong style="color:<?= $payInfo['con_lai'] > 0 ? '#dc2626' : '#0f172a' ?>"><?= formatPrice($payInfo['con_lai']) ?></strong>
                    <?php if (!empty($dp['Thoi_Han_Giu_Cho'])): ?>
                    <br><span style="font-size:11.5px;color:<?= !empty($lc['is_hold_expired']) && empty($dp['Da_Giai_Phong_Giu_Cho']) && (string)$dp['Trang_Thai_Dat_Phong'] === 'cho_xac_nhan' ? '#dc2626;font-weight:700' : '#64748b' ?>">
                        Hạn giữ chỗ: <?= e(haFormatDateTime($dp['Thoi_Han_Giu_Cho'])) ?>
                        <?php if (!empty($dp['Da_Giai_Phong_Giu_Cho'])): ?>
                            (Đã giải phóng)
                        <?php elseif (!empty($lc['is_hold_expired']) && (string)$dp['Trang_Thai_Dat_Phong'] === 'cho_xac_nhan'): ?>
                            (Đã quá hạn)
                        <?php endif; ?>
                    </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($detailData['services'])): ?>
        <div style="margin-bottom:14px;font-size:12.8px">
            <strong>Dịch vụ đi kèm:</strong>
            <?php foreach ($detailData['services'] as $sv): ?>
                <span class="ha-spec-chip" style="margin-left:6px"><?= e($sv['Ten_Dich_Vu']) ?> × <?= (int)$sv['So_Luong'] ?> (<?= (float)$sv['Thanh_Tien'] == 0.0 ? 'Miễn phí' : formatPrice((float)$sv['Thanh_Tien']) ?>)</span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailGuests)): ?>
        <div style="margin-bottom:14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
            <div style="font-size:12.4px;font-weight:800;color:#0f172a;margin-bottom:6px">
                <i class="fa-solid fa-users" style="color:#0284c7;margin-right:5px"></i>Danh sách khách lưu trú (<?= count($detailGuests) ?> khách)
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px">
                <?php foreach ($detailGuests as $gItem): ?>
                <span class="ha-spec-chip">
                    <i class="fa-regular fa-id-card" style="color:#0284c7"></i>
                    <?= e((string)$gItem['Ho_Ten']) ?>
                    <?= !empty($gItem['So_Giay_To']) ? (' · GT: ' . e((string)$gItem['So_Giay_To'])) : '' ?>
                    <?= !empty($gItem['Quoc_Tich']) ? (' · ' . e((string)$gItem['Quoc_Tich'])) : '' ?>
                </span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailIncidentals['items'])):
            $haIncTotal  = (float)($detailIncidentals['total'] ?? 0);
            $haIncPaid   = (float)($detailIncidentals['paid_at_desk'] ?? 0);
            $haIncUnpaid = (float)($detailIncidentals['unpaid'] ?? 0);
            $haIncWaived = (float)($detailIncidentals['waived'] ?? 0);
        ?>
        <div style="margin-bottom:14px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                <div style="font-size:12.8px;font-weight:800;color:#92400e">
                    <i class="fa-solid fa-receipt" style="margin-right:5px"></i>Chi phí phát sinh tại khách sạn (<?= count($detailIncidentals['items']) ?> mục · Tách riêng ngoài hoa hồng OTA)
                </div>
                <div style="font-size:12px;color:#78350f">
                    Đã thu tại quầy: <strong style="color:#15803d"><?= formatPrice($haIncPaid) ?></strong> ·
                    Chưa thu: <strong style="color:#dc2626"><?= formatPrice($haIncUnpaid) ?></strong>
                    <?php if ($haIncWaived > 0): ?> · Miễn phí: <strong><?= formatPrice($haIncWaived) ?></strong><?php endif; ?>
                </div>
            </div>
            <div class="ha-table-wrap">
                <table class="ha-table ha-table--compact" style="background:#fff">
                    <thead>
                        <tr><th>Mô tả phụ thu</th><th style="text-align:right">Số tiền</th><th>Trạng thái</th><th>Thời điểm</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($detailIncidentals['items'] as $icRow):
                            $icSt = (string)($icRow['Trang_Thai'] ?? 'chua_thanh_toan');
                            $icBadge = ($icSt === 'da_thanh_toan' || $icSt === 'da_thu_tai_quay')
                                ? '<span class="ha-badge ha-badge--green">Đã thu tại quầy</span>'
                                : ($icSt === 'mien_phi' ? '<span class="ha-badge ha-badge--slate">Miễn phí</span>' : '<span class="ha-badge ha-badge--amber">Chưa thu</span>');
                        ?>
                        <tr>
                            <td><?= e((string)($icRow['Mo_Ta'] ?? 'Phụ thu lưu trú')) ?></td>
                            <td style="text-align:right;font-weight:700"><?= formatPrice((float)($icRow['So_Tien'] ?? 0)) ?></td>
                            <td><?= $icBadge ?></td>
                            <td style="white-space:nowrap;font-size:11.6px"><?= e(haFormatDateTime((string)($icRow['Ngay_Tao'] ?? ''))) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="margin-top:8px;padding-top:6px;border-top:1px dashed #fcd34d;display:flex;justify-content:space-between;font-size:12.6px;font-weight:800;color:#0f172a">
                <span>Tổng thanh toán bao gồm phụ thu tại quầy (Đơn OTA + Phụ thu):</span>
                <span><?= formatPrice($haTongTien + $haIncTotal) ?></span>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailExtensions)): ?>
        <div style="margin-bottom:14px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;padding:12px">
            <div style="font-size:12.8px;font-weight:800;color:#0369a1;margin-bottom:8px">
                <i class="fa-solid fa-calendar-plus" style="margin-right:5px"></i>Yêu cầu gia hạn lưu trú của đơn (<?= count($detailExtensions) ?>)
            </div>
            <?php foreach ($detailExtensions as $dExt):
                $dExtId = (int)$dExt['Ma_Yeu_Cau'];
                $dExtSt = (string)($dExt['Trang_Thai'] ?? '');
                $dExtCanAct = in_array($dExtSt, ['cho_duyet', 'da_duyet'], true);
                $dExtLblMap = ['cho_duyet' => 'Chờ duyệt', 'da_duyet' => 'Đã duyệt', 'da_hoan_tat' => 'Đã hoàn tất', 'tu_choi' => 'Từ chối', 'da_huy' => 'Đã hủy'];
                $dExtLbl = $dExtLblMap[$dExtSt] ?? $dExtSt;
            ?>
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:8px;background:#fff;border:1px solid #e0f2fe;border-radius:8px;margin-bottom:6px;font-size:12.2px">
                <div>
                    <strong>#<?= $dExtId ?></strong>:
                    <?= e(haFormatDate((string)$dExt['Ngay_Tra_Cu'])) ?> → <strong><?= e(haFormatDate((string)$dExt['Ngay_Tra_Moi'])) ?></strong>
                    (+<?= (int)$dExt['So_Dem_Them'] ?> đêm · Dự kiến <?= formatPrice((float)$dExt['Chi_Phi_Du_Kien']) ?>)
                    <span class="ha-badge <?= $dExtSt === 'da_hoan_tat' ? 'ha-badge--green' : ($dExtSt === 'tu_choi' ? 'ha-badge--red' : 'ha-badge--amber') ?>" style="margin-left:4px"><?= e($dExtLbl) ?></span>
                    <?php if (!empty($dExt['Ghi_Chu'])): ?><div style="font-size:11.4px;color:#475569;margin-top:2px"><?= e((string)$dExt['Ghi_Chu']) ?></div><?php endif; ?>
                </div>
                <?php if ($dExtCanAct): ?>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;gap:6px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="approve_extension_request">
                        <input type="hidden" name="request_id" value="<?= $dExtId ?>">
                        <label for="haDetExtApp_<?= $dExtId ?>" class="sr-only">Ghi chú duyệt gia hạn #<?= $dExtId ?></label>
                        <input id="haDetExtApp_<?= $dExtId ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="width:150px;padding:5px 8px" placeholder="Ghi chú duyệt...">
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Duyệt &amp; áp dụng</button>
                    </form>
                    <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;gap:6px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="reject_extension_request">
                        <input type="hidden" name="request_id" value="<?= $dExtId ?>">
                        <label for="haDetExtRej_<?= $dExtId ?>" class="sr-only">Lý do từ chối gia hạn #<?= $dExtId ?></label>
                        <input id="haDetExtRej_<?= $dExtId ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="width:140px;padding:5px 8px" placeholder="Lý do từ chối *">
                        <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-xmark"></i> Từ chối</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailDateChangeRequests)): ?>
        <div style="margin-bottom:14px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px">
            <div style="font-size:12.8px;font-weight:800;color:#b45309;margin-bottom:8px">
                <i class="fa-solid fa-calendar-days" style="margin-right:5px"></i>Yêu cầu đổi ngày lưu trú của đơn (<?= count($detailDateChangeRequests) ?>)
            </div>
            <?php foreach ($detailDateChangeRequests as $dDc):
                $dDcId   = (int)$dDc['Ma_Yeu_Cau_Doi_Ngay'];
                $dDcSt   = (string)($dDc['Trang_Thai'] ?? 'cho_duyet');
                $dDcMeta = function_exists('boGetDateChangeRequestStatusMeta') ? boGetDateChangeRequestStatusMeta($dDcSt) : ['short_label' => $dDcSt, 'badge_class' => 'ha-badge--slate'];
                $dDcDiff = (float)($dDc['Chenh_Lech_Tien'] ?? 0);
            ?>
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:8px;background:#fff;border:1px solid #fde68a;border-radius:8px;margin-bottom:6px;font-size:12.2px">
                <div>
                    <strong>#DN<?= $dDcId ?></strong>:
                    <?= e(haFormatDate((string)$dDc['Ngay_Nhan_Cu'])) ?>→<?= e(haFormatDate((string)$dDc['Ngay_Tra_Cu'])) ?>
                    ⇒ <strong style="color:#0369a1"><?= e(haFormatDate((string)$dDc['Ngay_Nhan_Moi'])) ?>→<?= e(haFormatDate((string)$dDc['Ngay_Tra_Moi'])) ?></strong>
                    (Chênh lệch <?= $dDcDiff > 0.01 ? '+' : '' ?><?= formatPrice($dDcDiff) ?>)
                    <span class="ha-badge <?= e($dDcMeta['badge_class']) ?>" style="margin-left:4px"><?= e($dDcMeta['short_label']) ?></span>
                    <?php if (!empty($dDc['Ly_Do_Khach'])): ?><div style="font-size:11.4px;color:#475569;margin-top:2px">Khách: <?= e((string)$dDc['Ly_Do_Khach']) ?></div><?php endif; ?>
                    <?php if (!empty($dDc['Ly_Do_Xu_Ly'])): ?><div style="font-size:11.4px;color:#0f172a;margin-top:2px">Xử lý: <?= e((string)$dDc['Ly_Do_Xu_Ly']) ?></div><?php endif; ?>
                </div>
                <?php if ($dDcSt === 'cho_duyet'): ?>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;gap:6px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="approve_date_change_request">
                        <input type="hidden" name="request_id" value="<?= $dDcId ?>">
                        <label for="haDetDcApp_<?= $dDcId ?>" class="sr-only">Ghi chú duyệt đổi ngày #DN<?= $dDcId ?></label>
                        <input id="haDetDcApp_<?= $dDcId ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="width:150px;padding:5px 8px" placeholder="Ghi chú duyệt...">
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Duyệt đổi ngày</button>
                    </form>
                    <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;gap:6px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="reject_date_change_request">
                        <input type="hidden" name="request_id" value="<?= $dDcId ?>">
                        <label for="haDetDcRej_<?= $dDcId ?>" class="sr-only">Lý do từ chối đổi ngày #DN<?= $dDcId ?></label>
                        <input id="haDetDcRej_<?= $dDcId ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="width:140px;padding:5px 8px" placeholder="Lý do từ chối *">
                        <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-xmark"></i> Từ chối</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($lc['reject_warning']) && (string)$dp['Trang_Thai_Dat_Phong'] === 'cho_xac_nhan'): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:12px">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span><?= e($lc['reject_warning']) ?></span>
        </div>
        <?php endif; ?>

        <?php if ((string)$dp['Trang_Thai_Dat_Phong'] === 'da_xac_nhan' && !empty($lc['can_checkin']) && $lc['checkin_warning'] !== ''): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:12px">
            <i class="fa-solid fa-wallet"></i>
            <span><?= e($lc['checkin_warning']) ?></span>
        </div>
        <?php endif; ?>

        <?php if ((string)$dp['Trang_Thai_Dat_Phong'] === 'da_nhan_phong' && !empty($lc['can_checkout']) && $lc['checkout_warning'] !== ''): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:12px">
            <i class="fa-solid fa-circle-info"></i>
            <span><?= e($lc['checkout_warning']) ?></span>
        </div>
        <?php endif; ?>

        <?php if (!empty($nextOpts)): ?>
        <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:12px;border-top:1px solid #e2e8f0;align-items:center">
            <?php
            $haDetPhysReady = function_exists('boInspectBookingPhysicalCheckInReadiness')
                ? boInspectBookingPhysicalCheckInReadiness($db, (int)$dp['Ma_Dat_Phong'])
                : ['has_physical_inventory' => false, 'is_fully_pre_assigned' => false];
            $haDetIncUnpaid = (float)($detailData['incidentals']['unpaid'] ?? 0.0);
            foreach ($nextOpts as $nextCode => $nextLabel):
                $canRunNext = match ($nextCode) {
                    'da_xac_nhan'   => !empty($lc['can_confirm']),
                    'da_nhan_phong' => !empty($lc['can_checkin']),
                    'da_tra_phong'  => !empty($lc['can_checkout']),
                    default         => true,
                };
                $blockWhy = match ($nextCode) {
                    'da_xac_nhan'   => (string)($lc['confirm_block_reason'] ?? ''),
                    'da_nhan_phong' => (string)($lc['checkin_block_reason'] ?? ''),
                    'da_tra_phong'  => (string)($lc['checkout_block_reason'] ?? ''),
                    default         => '',
                };
                $haNeedsPhysRedirect = ($nextCode === 'da_nhan_phong'
                    && !empty($haDetPhysReady['has_physical_inventory'])
                    && empty($haDetPhysReady['is_fully_pre_assigned']));
                $confirmPrompt = 'Xác nhận thực hiện: ' . $nextLabel . ' cho đơn ' . $dp['Ma_Don_Dat_Phong'] . '?';
                if ($nextCode === 'da_nhan_phong' && $lc['checkin_warning'] !== '') {
                    $confirmPrompt .= ' ' . $lc['checkin_warning'];
                } elseif ($nextCode === 'da_tra_phong' && $lc['checkout_warning'] !== '') {
                    $confirmPrompt .= ' ' . $lc['checkout_warning'];
                }
            ?>
            <?php if ($canRunNext && $haNeedsPhysRedirect): ?>
            <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?tab=sap-nhan&amp;q=<?= urlencode((string)$dp['Ma_Don_Dat_Phong']) ?>&amp;hotel_id=<?= (int)$dp['Ma_Khach_San'] ?>" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-door-open"></i> Phân phòng vật lý &amp; Check-in
            </a>
            <?php elseif ($canRunNext): ?>
            <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="transition_status">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <input type="hidden" name="target_status" value="<?= e($nextCode) ?>">
                <?php if ($nextCode === 'da_xac_nhan'):
                    $autoConfirmCode = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
                    if ($autoConfirmCode === '') {
                        $autoConfirmCode = 'BO-KS' . (int)$dp['Ma_Khach_San'] . '-' . (int)$dp['Ma_Dat_Phong'];
                    }
                ?>
                <label for="haDetPmsCode" class="sr-only">Mã xác nhận khách sạn</label>
                <input id="haDetPmsCode" type="text" name="ma_xac_nhan_khach_san" required minlength="4" maxlength="80" class="ha-input" style="width:220px"
                       placeholder="Mã xác nhận KS (tự động sinh)"
                       value="<?= e($autoConfirmCode) ?>">
                <label for="haDetConfNote" class="sr-only">Ghi chú xác nhận</label>
                <input id="haDetConfNote" type="text" name="ghi_chu_xac_nhan" maxlength="255" class="ha-input" style="width:200px"
                       placeholder="Ghi chú xác nhận (tùy chọn)">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">
                    <i class="fa-solid fa-check"></i> <?= e($nextLabel) ?>
                </button>
                <?php else: ?>
                <?php if ($nextCode === 'da_tra_phong' && $haDetIncUnpaid > 0.01): ?>
                <label style="display:inline-flex;align-items:center;gap:6px;font-size:12px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:5px 9px;cursor:pointer">
                    <input type="checkbox" name="confirm_unpaid_incidentals" value="1" required>
                    Xác nhận trả phòng còn <?= formatPrice($haDetIncUnpaid) ?> phụ thu chưa thu
                </label>
                <?php endif; ?>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" data-ha-confirm-title="<?= e($nextLabel) ?>" data-ha-confirm="<?= e($confirmPrompt) ?>">
                    <i class="fa-solid <?= $nextCode === 'da_tra_phong' ? 'fa-right-from-bracket' : 'fa-right-to-bracket' ?>"></i> <?= e($nextLabel) ?>
                </button>
                <?php endif; ?>
            </form>
            <?php else: ?>
            <div style="background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;padding:8px 12px;border-radius:10px;font-size:12.4px;max-width:100%">
                <i class="fa-solid fa-lock"></i> <strong><?= e($nextLabel) ?> tạm khóa:</strong> <?= e($blockWhy) ?>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>

            <?php if (!empty($lc['can_release_expired_hold'])): ?>
                <?php if (!empty($lc['is_protected_booking'])): ?>
                <span class="ha-badge ha-badge--amber" title="<?= e((string)($lc['protected_hold_note'] ?? 'Đơn được bảo vệ khỏi giải phóng tự động; liên hệ Admin Tổng để xử lý')) ?>">
                    <i class="fa-solid fa-shield-halved"></i> Đơn được bảo vệ (chỉ Admin Tổng được giải phóng)
                </span>
                <?php else: ?>
                <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;gap:8px;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="release_expired_hold">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" data-ha-confirm-title="Giải phóng giữ chỗ quá hạn" data-ha-confirm="Hủy đơn chưa thanh toán đã quá hạn giữ chỗ <?= e($dp['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng về kho?">
                        <i class="fa-solid fa-clock-rotate-left"></i> Giải phóng giữ chỗ quá hạn
                    </button>
                </form>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'cho_xac_nhan'): ?>
            <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="reject_booking">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <label for="haDetRejectReason" class="sr-only">Lý do từ chối đơn đặt phòng</label>
                <input id="haDetRejectReason" type="text" name="ly_do_tu_choi" required minlength="4" maxlength="200" class="ha-input" style="width:210px;border-color:#fca5a5"
                       placeholder="Lý do từ chối (>= 4 ký tự)">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" data-ha-confirm-title="Từ chối đơn đặt phòng" data-ha-confirm="<?= e($lc['reject_warning'] !== '' ? ('Xác nhận từ chối đơn ' . $dp['Ma_Don_Dat_Phong'] . '? ' . $lc['reject_warning']) : ('Xác nhận từ chối đơn ' . $dp['Ma_Don_Dat_Phong'] . ' và giải phóng tồn phòng?')) ?>">
                    <i class="fa-solid fa-ban"></i> Từ chối đơn
                </button>
            </form>
            <?php endif; ?>

            <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_xac_nhan'): ?>
            <?php if (!empty($lc['can_no_show'])): ?>
            <form method="POST" action="<?= e($detailActionUrl) ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="mark_no_show">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <label for="haDetNoShowReason" class="sr-only">Ghi chú khách không đến nhận phòng</label>
                <input id="haDetNoShowReason" type="text" name="ly_do_no_show" required minlength="4" maxlength="200" class="ha-input" style="width:220px;border-color:#fdba74"
                       placeholder="Ghi chú No-Show"
                       value="Khách không đến nhận phòng theo lịch hẹn">
                <button type="submit" class="ha-btn ha-btn--soft-amber ha-btn--sm" data-ha-confirm-title="Đánh dấu No-Show" data-ha-confirm="Xác nhận khách không đến nhận phòng (No-Show) và giải phóng tồn phòng cho đơn <?= e($dp['Ma_Don_Dat_Phong']) ?>?">
                    <i class="fa-solid fa-user-slash"></i> No-Show
                </button>
            </form>
            <?php else: ?>
            <span style="font-size:12px;color:#64748b"><i class="fa-regular fa-clock"></i> <?= e((string)($lc['no_show_block_reason'] ?? '')) ?></span>
            <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
    </div>
    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
    (function () {
        var modal = document.getElementById('haBkDetailModal');
        if (!modal) return;
        var closeUrl = modal.getAttribute('data-close-url') || '';
        modal.addEventListener('click', function (ev) {
            if (ev.target === modal && closeUrl) {
                window.location.href = closeUrl;
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && closeUrl) {
                window.location.href = closeUrl;
            }
        });
    })();
    </script>
    <?php endif; ?>

    <!-- Booking Table (Hinh 5.17) -->
    <section class="ha-card" id="bookingListCard" style="scroll-margin-top:84px">
        <div class="ha-card-head">
            <h2 class="ha-card-title">Danh sách booking</h2>
            <span class="ha-badge ha-badge--blue"><?= number_format($totalRows) ?> đơn</span>
        </div>

        <?php if (empty($pagedRows)): ?>
        <div class="ha-empty">
            <i class="fa-solid fa-inbox"></i>
            <div style="font-weight:700;color:#334155;margin-bottom:4px">Không tìm thấy đơn đặt phòng phù hợp</div>
            <div style="font-size:12.8px">Hãy thử điều chỉnh bộ lọc hoặc chuyển khách sạn trên Hotel Switcher.</div>
        </div>
        <?php else: ?>
        <style>
            .ha-bk-table { width: 100%; border-collapse: separate; border-spacing: 0; }
            .ha-bk-table th {
                padding: 12px 14px;
                white-space: nowrap;
                font-size: 11.4px;
                letter-spacing: 0.04em;
                color: #475569;
                background: #f8fafc;
                border-bottom: 1.5px solid #e2e8f0;
            }
            .ha-bk-table td {
                padding: 16px 14px;
                vertical-align: top;
                border-bottom: 1px solid #edf2f7;
                line-height: 1.45;
            }
            .ha-bk-table tbody tr:hover td { background: #f8fafc; }
            .ha-bk-date-chip {
                display: inline-flex;
                align-items: center;
                gap: 6px;
                margin-top: 7px;
                padding: 4px 9px;
                border-radius: 8px;
                background: #f1f5f9;
                color: #334155;
                font-size: 11.8px;
                font-weight: 600;
                white-space: nowrap;
            }
            .ha-bk-subbadge {
                white-space: normal !important;
                text-align: left;
                line-height: 1.3;
                max-width: 170px;
                padding: 3px 8px;
                font-size: 11px;
                border-radius: 8px;
            }
            .ha-bk-svcbadge {
                display: inline-flex;
                align-items: center;
                gap: 5px;
                white-space: normal !important;
                text-align: left;
                line-height: 1.35;
                padding: 4px 9px;
                font-size: 11.2px;
                border-radius: 8px;
            }
            .ha-bk-actions {
                display: flex;
                flex-direction: column;
                gap: 7px;
                align-items: flex-end;
            }
            .ha-bk-actions .ha-btn {
                padding: 6px 12px;
                font-size: 12px;
                white-space: nowrap;
            }
        </style>
        <div class="ha-table-wrap">
            <table class="ha-table ha-bk-table">
                <thead>
                    <tr>
                        <th style="min-width:195px">Mã đơn &amp; Khách sạn</th>
                        <th style="min-width:185px">Khách hàng</th>
                        <th style="min-width:260px">Phòng &amp; Lịch lưu trú</th>
                        <th class="adm-money" style="min-width:135px">Tổng tiền</th>
                        <th style="min-width:160px">Trạng thái</th>
                        <th style="text-align:right;min-width:135px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pagedRows as $bk):
                        $payInfo  = $bk['_pay_info'];
                        $lc       = $bk['_lifecycle'] ?? evaluateBookingLifecycleState($db, $bk, $payInfo);
                        $nextOpts = $transitions[(string)$bk['Trang_Thai_Dat_Phong']] ?? [];
                        $rowViewUrl = BASE_URL . 'admin/dat-phong/?view_id=' . (int)$bk['Ma_Dat_Phong'] . ($rawHotelId > 0 ? '&hotel_id=' . $rawHotelId : '');
                    ?>
                    <tr>
                        <td>
                            <div style="display:flex;align-items:flex-start;gap:10px">
                                <?= renderAdminHotelThumbHtml($bkCoverMap[(int)($bk['Ma_Khach_San'] ?? 0)] ?? null, (string)$bk['Ten_Khach_San'], 44, 34) ?>
                                <div style="min-width:0">
                                    <a href="<?= e($rowViewUrl) ?>" style="font-weight:800;color:#2563eb;text-decoration:none;font-size:13px;display:block;white-space:nowrap"><?= e($bk['Ma_Don_Dat_Phong']) ?></a>
                                    <div style="font-size:12px;color:#475569;font-weight:600;margin-top:3px"><?= e($bk['Ten_Khach_San']) ?> <span style="color:#94a3b8">· #<?= (int)$bk['Ma_Dat_Phong'] ?></span></div>
                                    <?php if (!empty($bk['Ma_Xac_Nhan_Khach_San'])): ?>
                                        <div style="margin-top:4px"><span style="font-size:11px;color:#0369a1;background:#e0f2fe;padding:2px 7px;border-radius:6px;font-weight:700">PMS: <?= e($bk['Ma_Xac_Nhan_Khach_San']) ?></span></div>
                                    <?php endif; ?>
                                    <?php if (!empty($lc['is_protected_booking'])): ?>
                                        <div style="margin-top:4px"><span class="ha-badge ha-badge--amber" style="font-size:10.5px;padding:2px 7px" title="<?= e((string)($lc['protected_hold_note'] ?? 'Đơn được bảo vệ')) ?>"><i class="fa-solid fa-shield-halved"></i> Bảo vệ</span></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <strong style="font-size:13.2px;color:#0f172a;display:block"><?= e($bk['Ten_Nguoi_Lien_He']) ?></strong>
                            <div style="font-size:12px;color:#334155;margin-top:5px;white-space:nowrap">
                                <i class="fa-solid fa-phone" style="font-size:10.5px;color:#0284c7;margin-right:4px"></i><?= e($bk['So_Dien_Thoai_Lien_He']) ?>
                            </div>
                            <?php if (!empty($bk['Email_Lien_He'])): ?>
                            <div style="font-size:11.6px;color:#64748b;margin-top:3px;word-break:break-word" title="<?= e((string)$bk['Email_Lien_He']) ?>">
                                <i class="fa-regular fa-envelope" style="font-size:10.5px;color:#94a3b8;margin-right:4px"></i><?= e((string)$bk['Email_Lien_He']) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                            $haRowRooms = $dpRoomsMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                            if (!empty($haRowRooms)):
                                $haRowTotalQty = 0;
                                foreach ($haRowRooms as $_hr) {
                                    $haRowTotalQty += max(1, (int)($_hr['So_Luong_Phong'] ?? 1));
                                }
                            ?>
                            <div style="display:flex;flex-direction:column;gap:4px">
                                <?php foreach ($haRowRooms as $_hrIdx => $_hr):
                                    $_hrBed = isset($dpFormatRoomBedSummary) && is_callable($dpFormatRoomBedSummary) ? $dpFormatRoomBedSummary($_hr) : trim((string)($_hr['Loai_Giuong'] ?? ''));
                                ?>
                                    <div>
                                        <span style="font-weight:700;color:#0f172a;font-size:13px"><?= e((string)$_hr['Ten_Loai_Phong']) ?> × <?= max(1, (int)($_hr['So_Luong_Phong'] ?? 1)) ?></span>
                                        <?php if ($_hrBed !== ''): ?>
                                            <span style="font-size:11.5px;font-weight:600;color:#0369a1;margin-left:6px;white-space:nowrap"><i class="fa-solid fa-bed" style="font-size:10px"></i> <?= e($_hrBed) ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <?php if (count($haRowRooms) > 1): ?>
                                    <div><span class="ha-badge ha-badge--blue" style="font-size:10.5px;padding:2px 7px">Đa phòng · <?= $haRowTotalQty ?> phòng</span></div>
                                <?php endif; ?>
                            </div>
                            <?php else: ?>
                            <div style="font-weight:700;color:#0f172a;font-size:13px"><?= e((string)($bk['Ten_Loai_Phong'] ?? 'Hạng phòng')) ?> × <?= (int)($bk['So_Luong_Phong'] ?? 1) ?></div>
                            <?php endif; ?>

                            <div class="ha-bk-date-chip">
                                <i class="fa-regular fa-calendar" style="color:#0284c7"></i>
                                <span><?= e(haFormatDate($bk['Ngay_Nhan_Phong'])) ?> → <?= e(haFormatDate($bk['Ngay_Tra_Phong'])) ?></span>
                                <span style="color:#64748b">· <?= (int)$bk['So_Dem'] ?> đêm</span>
                            </div>

                            <?php
                            $haRowAssigned = $dpAssignedRoomsMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                            $haRowInc      = $dpIncidentalsMap[(int)$bk['Ma_Dat_Phong']] ?? null;
                            if (!empty($haRowAssigned) || ($haRowInc && $haRowInc['count'] > 0)):
                            ?>
                            <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:7px">
                                <?php foreach ($haRowAssigned as $_hra): ?>
                                <span class="ha-badge ha-badge--green" style="font-size:11px;padding:2px 8px"><i class="fa-solid fa-door-closed"></i> P.<?= e((string)$_hra['So_Phong']) ?></span>
                                <?php endforeach; ?>
                                <?php if ($haRowInc && $haRowInc['count'] > 0): ?>
                                <span class="ha-badge ha-badge--amber" style="font-size:11px;padding:2px 8px" title="Phụ thu phát sinh tại khách sạn">
                                    <i class="fa-solid fa-receipt"></i> Phụ thu: <?= formatPrice((float)$haRowInc['total']) ?>
                                </span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                            <?php
                            $rowSvcs = $dpServicesMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                            if (!empty($rowSvcs)):
                            ?>
                            <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:7px">
                                <?php foreach ($rowSvcs as $rsv):
                                    $rsvName = (string)($rsv['Ten_Dich_Vu'] ?? 'Dịch vụ');
                                    $rsvQty  = max(1, (int)($rsv['So_Luong'] ?? 1));
                                    $rsvAmt  = (float)($rsv['Thanh_Tien'] ?? 0);
                                    $rsvLow  = mb_strtolower($rsvName, 'UTF-8');
                                    $rsvLate = ((int)($rsv['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($rsvLow, 'trả phòng muộn') || str_contains($rsvLow, 'late checkout'));
                                ?>
                                <span class="ha-badge ha-bk-svcbadge <?= $rsvLate ? 'ha-badge--amber' : 'ha-badge--blue' ?>" title="<?= e($rsvName . ' × ' . $rsvQty . ' (' . ($rsvAmt > 0 ? formatPrice($rsvAmt) : 'Miễn phí') . ')') ?>">
                                    <i class="fa-solid <?= $rsvLate ? 'fa-clock' : 'fa-concierge-bell' ?>"></i>
                                    <span><?= e($rsvName) ?> ×<?= $rsvQty ?> · <?= $rsvAmt > 0 ? formatPrice($rsvAmt) : 'Miễn phí' ?></span>
                                </span>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-money" style="white-space:nowrap">
                            <div style="font-weight:800;color:#0f172a;font-size:13.5px"><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></div>
                            <div style="font-size:11.8px;color:#047857;font-weight:600;margin-top:4px">Đã trả: <?= formatPrice($payInfo['da_thanh_toan']) ?></div>
                            <?php if ((float)$payInfo['con_lai'] > 0): ?>
                            <div style="font-size:11.8px;color:#b45309;font-weight:700;margin-top:2px">Còn lại: <?= formatPrice($payInfo['con_lai']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="display:flex;flex-direction:column;gap:6px;align-items:flex-start">
                                <?= haRenderBookingStatusBadge((string)$bk['Trang_Thai_Dat_Phong']) ?>
                                <?= haRenderPaymentStatusBadge((string)$payInfo['status']) ?>
                                <?php if (!empty($dpDateChangeMap[(int)$bk['Ma_Dat_Phong']]['pending_count'])): ?>
                                <span class="ha-badge ha-bk-subbadge ha-badge--amber"><i class="fa-solid fa-calendar-days"></i> YC đổi ngày chờ duyệt</span>
                                <?php endif; ?>
                                <?php if (!empty($lc['is_overdue']) || (!empty($lc['is_before_checkin']) && (string)$bk['Trang_Thai_Dat_Phong'] === 'da_xac_nhan')): ?>
                                <span class="ha-badge ha-bk-subbadge <?= e($lc['schedule_badge_class']) ?>"><?= e($lc['schedule_badge_label']) ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td style="text-align:right">
                            <div class="ha-bk-actions">
                                <a href="<?= e($rowViewUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                                    <i class="fa-regular fa-eye"></i> Xem
                                </a>
                                <?php foreach ($nextOpts as $nextCode => $nextLabel): ?>
                                    <?php if ($nextCode === 'da_xac_nhan'): ?>
                                        <?php if (!empty($lc['can_confirm'])): ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>" style="display:inline">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="transition_status">
                                            <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                            <input type="hidden" name="target_status" value="da_xac_nhan">
                                            <input type="hidden" name="ma_xac_nhan_khach_san" value="<?= e('BO-KS' . (int)$bk['Ma_Khach_San'] . '-' . (int)$bk['Ma_Dat_Phong']) ?>">
                                            <input type="hidden" name="ghi_chu_xac_nhan" value="Xác nhận nhanh">
                                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" title="Tự sinh mã xác nhận và duyệt đơn ngay" data-ha-confirm-title="Xác nhận nhanh đơn đặt phòng" data-ha-confirm="Xác nhận đơn <?= e($bk['Ma_Don_Dat_Phong']) ?> với mã tự sinh BO-KS<?= (int)$bk['Ma_Khach_San'] ?>-<?= (int)$bk['Ma_Dat_Phong'] ?>?">
                                                <i class="fa-solid fa-check"></i> Xác nhận nhanh
                                            </button>
                                        </form>
                                        <?php elseif (!empty($lc['can_release_expired_hold'])): ?>
                                            <?php if (!empty($lc['is_protected_booking'])): ?>
                                            <a href="<?= e($rowViewUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft-amber" title="<?= e((string)($lc['protected_hold_note'] ?? 'Đơn được bảo vệ')) ?>"><i class="fa-solid fa-shield-halved"></i> Bảo vệ</a>
                                            <?php else: ?>
                                            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>" style="display:inline">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                <input type="hidden" name="action" value="release_expired_hold">
                                                <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger" title="Giải phóng giữ chỗ quá hạn" data-ha-confirm-title="Giải phóng giữ chỗ quá hạn" data-ha-confirm="Hủy đơn chưa thanh toán đã quá hạn giữ chỗ <?= e($bk['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng?">
                                                    Giải phóng
                                                </button>
                                            </form>
                                            <?php endif; ?>
                                        <?php else: ?>
                                        <a href="<?= e($rowViewUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft-amber" title="<?= e((string)$lc['confirm_block_reason']) ?>">Đối soát</a>
                                        <?php endif; ?>
                                    <?php elseif ($nextCode === 'da_nhan_phong'): ?>
                                        <?php if (!empty($lc['can_checkin'])):
                                            $haRowPhysReady = function_exists('boInspectBookingPhysicalCheckInReadiness')
                                                ? boInspectBookingPhysicalCheckInReadiness($db, (int)$bk['Ma_Dat_Phong'])
                                                : ['has_physical_inventory' => false, 'is_fully_pre_assigned' => false];
                                            if (!empty($haRowPhysReady['has_physical_inventory']) && empty($haRowPhysReady['is_fully_pre_assigned'])):
                                        ?>
                                        <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?tab=sap-nhan&amp;q=<?= urlencode((string)$bk['Ma_Don_Dat_Phong']) ?>&amp;hotel_id=<?= (int)$bk['Ma_Khach_San'] ?>" class="ha-btn ha-btn--sm ha-btn--primary">
                                            <i class="fa-solid fa-door-open"></i> Phân phòng
                                        </a>
                                        <?php else:
                                            $ciPrompt = 'Xác nhận khách đã nhận phòng (Check-in) cho đơn ' . $bk['Ma_Don_Dat_Phong'] . '?' . ($lc['checkin_warning'] !== '' ? (' ' . $lc['checkin_warning']) : '');
                                        ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>" style="display:inline">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="transition_status">
                                            <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                            <input type="hidden" name="target_status" value="da_nhan_phong">
                                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" data-ha-confirm-title="Xác nhận Check-in" data-ha-confirm="<?= e($ciPrompt) ?>">Check-in</button>
                                        </form>
                                        <?php endif; ?>
                                        <?php else: ?>
                                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" disabled style="opacity:.65;cursor:not-allowed" title="<?= e((string)$lc['checkin_block_reason']) ?>">
                                            <i class="fa-solid fa-lock"></i> Check-in
                                        </button>
                                        <?php endif; ?>
                                    <?php elseif ($nextCode === 'da_tra_phong'): ?>
                                        <?php if (!empty($lc['can_checkout'])):
                                            $haRowUnpaid = (float)($haRowInc['unpaid'] ?? 0.0);
                                            if ($haRowUnpaid > 0.01):
                                        ?>
                                        <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?tab=dang-o&amp;q=<?= urlencode((string)$bk['Ma_Don_Dat_Phong']) ?>&amp;hotel_id=<?= (int)$bk['Ma_Khach_San'] ?>" class="ha-btn ha-btn--sm ha-btn--soft-amber" title="Còn phụ thu chưa thu tại quầy — đối soát trước khi Check-out">
                                            <i class="fa-solid fa-receipt"></i> Check-out
                                        </a>
                                        <?php else:
                                            $coPrompt = 'Xác nhận hoàn tất trả phòng (Check-out) cho đơn ' . $bk['Ma_Don_Dat_Phong'] . '?' . ($lc['checkout_warning'] !== '' ? (' ' . $lc['checkout_warning']) : '');
                                        ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/<?= e($scopeQuerySuffix) ?>" style="display:inline">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="transition_status">
                                            <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                            <input type="hidden" name="target_status" value="da_tra_phong">
                                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary" data-ha-confirm-title="Xác nhận Check-out" data-ha-confirm="<?= e($coPrompt) ?>">Check-out</button>
                                        </form>
                                        <?php endif; ?>
                                        <?php else: ?>
                                        <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" disabled style="opacity:.65;cursor:not-allowed" title="<?= e((string)$lc['checkout_block_reason']) ?>">
                                            <i class="fa-solid fa-lock"></i> Check-out
                                        </button>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="ha-pagination">
            <div>Hiển thị <?= count($pagedRows) ?> / <?= $totalRows ?> đơn (Trang <?= $curPage ?>/<?= $totalPages ?>)</div>
            <div class="ha-page-links">
                <?php for ($pg = 1; $pg <= $totalPages; $pg++):
                    $qs = $_GET;
                    $qs['page'] = $pg;
                ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/?<?= e(http_build_query($qs)) ?>" class="ha-page-link <?= $pg === $curPage ? 'is-active' : '' ?>"><?= $pg ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Collapsible Hold Sweep Log -->
    <section class="ha-card ha-card--tight">
        <details>
            <summary style="cursor:pointer;font-weight:800;font-size:14px;color:#334155">
                <i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i>
                Lịch sử chạy tác vụ giải phóng giữ chỗ quá hạn (<?= count($sweepHistory) ?> lượt gần nhất)
            </summary>
            <div class="ha-table-wrap" style="margin-top:12px">
                <table class="ha-table">
                    <thead>
                        <tr><th>ID</th><th>Nguồn kích hoạt</th><th>Thời điểm chạy</th><th>Trạng thái</th><th>Đơn quét / Giải phóng / Phòng</th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sweepHistory)): ?>
                        <tr><td colspan="5" style="text-align:center;color:#64748b">Chưa có lượt chạy nào.</td></tr>
                        <?php else: foreach ($sweepHistory as $run): ?>
                        <tr>
                            <td>#<?= (int)$run['Ma_Lan_Chay'] ?></td>
                            <td><?= e(haGetSweepTriggerLabel((string)$run['Nguon_Kich_Hoat'])) ?></td>
                            <td><?= e(haFormatDateTime((string)$run['Thoi_Gian_Bat_Dau'])) ?></td>
                            <td><?= haRenderSweepStatusBadge((string)$run['Trang_Thai']) ?></td>
                            <td><?= (int)$run['So_Don_Quet'] ?> / <strong><?= (int)$run['So_Don_Giai_Phong'] ?></strong> / <?= (int)$run['So_Phong_Giai_Phong'] ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
    <?php endif; ?>
</div>
