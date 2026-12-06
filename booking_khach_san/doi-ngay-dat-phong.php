<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/booking-ops-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

// ── Lấy đơn + cấu hình thuế/phí đối tác ───────────────────────────────────────
$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, tt.Ten_Tinh_Thanh,
           COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00) AS Tax_Fee_Pct
    FROM DATPHONG dp
    JOIN KHACHSAN k    ON k.Ma_Khach_San    = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh  = k.Ma_Tinh_Thanh
    LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac    = k.Ma_Doi_Tac
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
    LIMIT 1
");
$stmt->execute([':id' => $id, ':uid' => $uid]);
$dp = $stmt->fetch(PDO::FETCH_ASSOC);

// ── Kiểm tra quyền & trạng thái ──────────────────────────────────────────────
// Chỉ cho đổi ngày khi pending (cho_xac_nhan) hoặc confirmed (da_xac_nhan)
$allowChange = ['cho_xac_nhan', 'da_xac_nhan'];
if (!$dp || !in_array($dp['Trang_Thai_Dat_Phong'], $allowChange, true)) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $id . '&error=cannot_change_date');
    exit;
}

// ── Lấy TOÀN BỘ các dòng loại phòng của đơn (đa phòng, không LIMIT 1) ────────
$stRooms = $db->prepare("
    SELECT dpp.Ma_Dat_Phong_Phong, dpp.Ma_Loai_Phong, dpp.So_Luong_Phong,
           dpp.So_Nguoi_Lon, dpp.So_Tre_Em, dpp.Gia_Moi_Dem, dpp.Thanh_Tien,
           lp.Ten_Loai_Phong
    FROM DATPHONG_PHONG dpp
    JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
    WHERE dpp.Ma_Dat_Phong = :id
    ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
");
$stRooms->execute([':id' => $id]);
$roomLines = $stRooms->fetchAll(PDO::FETCH_ASSOC);

$totalRoomsCount     = 0;
$nightlyRateAllRooms = 0.0;
$roomSummaryParts    = [];
foreach ($roomLines as $rl) {
    $q = max(1, (int)($rl['So_Luong_Phong'] ?? 1));
    $p = max(0.0, (float)($rl['Gia_Moi_Dem'] ?? 0));
    $totalRoomsCount     += $q;
    $nightlyRateAllRooms += ($p * $q);
    $roomSummaryParts[]   = (string)($rl['Ten_Loai_Phong'] ?? 'Hạng phòng') . ' ×' . $q;
}
$totalRoomsCount = max(1, $totalRoomsCount);
$roomSummaryStr  = !empty($roomSummaryParts) ? implode(', ', $roomSummaryParts) : '—';

$taxFeePct = is_numeric($dp['Tax_Fee_Pct'] ?? null)
    ? max(0.0, min(50.0, (float)$dp['Tax_Fee_Pct']))
    : 10.0;

$stSvc = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :id');
$stSvc->execute([':id' => $id]);
$tienDichVu = round(max(0.0, (float)$stSvc->fetchColumn()), 2);
$soTienGiam = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);

// Chính sách đổi ngày của khách sạn (Mode B: require_approval vs Mode A: instant) & lịch sử yêu cầu đổi ngày
$reschedulePolicy    = boGetHotelDateChangePolicy($db, (int)$dp['Ma_Khach_San']);
$isApprovalMode      = (($reschedulePolicy['mode'] ?? 'require_approval') === 'require_approval');
$dateChangeRequests  = boGetDateChangeRequestsForBooking($db, $id);
$activePendingReq    = null;
foreach ($dateChangeRequests as $_dcReq) {
    if ((string)($_dcReq['Trang_Thai'] ?? '') === 'cho_duyet') {
        $activePendingReq = $_dcReq;
        break;
    }
}
$csrfToken = generateCsrfToken();

// Ngày tối thiểu: hôm nay (không cho chọn ngày quá khứ)
$today       = date('Y-m-d');
$minCheckin  = $today;
$minCheckout = date('Y-m-d', strtotime($today . ' +1 day'));

// Kiểm tra tồn phòng cho ngày hiện tại (để hiển thị cảnh báo nếu cần)
$availWarning = '';

$successMsg = '';
if (isset($_GET['req_cancelled'])) {
    $successMsg = 'Đã hủy yêu cầu đổi ngày đang chờ duyệt. Lịch lưu trú hiện tại của đơn vẫn được giữ nguyên.';
}

$errorMsg = '';
if (isset($_GET['error'])) {
    $errorMsg = match($_GET['error']) {
        'invalid'                             => 'Ngày không hợp lệ. Vui lòng chọn lại.',
        'same_dates'                          => 'Khoảng ngày mới trùng với ngày lưu trú hiện tại.',
        'no_room'                             => 'Không đủ phòng trống (hoặc chưa mở lịch giá) cho tất cả hạng phòng trong khoảng ngày mới. Booking cũ được giữ nguyên.',
        'duplicate_pending_request'           => 'Đơn đặt phòng này đã có một yêu cầu đổi ngày đang chờ khách sạn xét duyệt. Vui lòng hủy yêu cầu cũ trước khi gửi yêu cầu mới.',
        'cancel_req_failed'                   => 'Không thể hủy yêu cầu đổi ngày (yêu cầu có thể đã được khách sạn xử lý trước đó).',
        'late_checkout_turnover_reserved'     => 'Ngày trả phòng mới không đủ quỹ phòng quay vòng cho dịch vụ Trả phòng muộn 15:00 của đơn.',
        'late_checkout_unavailable_for_dates' => 'Dịch vụ Trả phòng muộn 15:00 không khả dụng cho khoảng ngày mới bạn chọn.',
        'failed'                              => 'Đổi ngày thất bại. Vui lòng thử lại.',
        'cannot_change_date'                  => 'Đơn đặt phòng này không thể đổi ngày.',
        default                               => 'Có lỗi xảy ra.',
    };
}

$pageTitle = 'Đổi ngày đặt phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-calendar-days"></i> Đổi ngày đặt phòng</h1>
    </div>

    <?php if ($successMsg): ?>
    <div class="alert-success" style="margin-bottom:20px">
        <i class="fa-solid fa-circle-check"></i> <?= e($successMsg) ?>
    </div>
    <?php endif; ?>

    <?php if ($errorMsg): ?>
    <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:14px 18px;margin-bottom:20px;color:#dc2626;display:flex;align-items:center;gap:10px">
        <i class="fa-solid fa-circle-exclamation"></i> <?= e($errorMsg) ?>
    </div>
    <?php endif; ?>

    <!-- Thông báo chế độ đổi ngày của khách sạn (Mode B vs Mode A) -->
    <div id="hotelDateChangePolicyBanner" style="background:<?= $isApprovalMode ? '#eff6ff' : '#f0fdf4' ?>;border:1.5px solid <?= $isApprovalMode ? '#93c5fd' : '#86efac' ?>;border-radius:12px;padding:14px 18px;margin-bottom:20px;color:<?= $isApprovalMode ? '#1e3a8a' : '#166534' ?>;display:flex;align-items:flex-start;gap:12px">
        <i class="fa-solid <?= $isApprovalMode ? 'fa-user-check' : 'fa-bolt' ?>" style="font-size:18px;margin-top:2px;flex-shrink:0"></i>
        <div style="font-size:13.5px;line-height:1.55">
            <div style="font-weight:800;font-size:14.5px;margin-bottom:3px">
                Chế độ đổi ngày của khách sạn: <?= e((string)$reschedulePolicy['mode_label']) ?>
            </div>
            <div><?= e((string)$reschedulePolicy['mode_description']) ?></div>
            <?php if ($isApprovalMode): ?>
            <div style="font-size:12.5px;color:#475569;margin-top:4px">
                Nếu tổng tiền tăng sau khi khách sạn duyệt, bạn sẽ được mở nút thanh toán phần chênh lệch trực tuyến qua VNPAY tại trang chi tiết đơn.
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Thông tin đặt phòng hiện tại -->
    <div class="user-card">
        <h3 class="user-card-title"><i class="fa-solid fa-hotel"></i> Thông tin đặt phòng hiện tại</h3>
        <div class="bd-info-grid">
            <div class="bd-info-item">
                <span>Khách sạn</span>
                <strong><?= e($dp['Ten_Khach_San']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Hạng phòng đã đặt</span>
                <strong><?= e($roomSummaryStr) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Ngày nhận phòng hiện tại</span>
                <strong style="color:#0194f3"><?= dateVN($dp['Ngay_Nhan_Phong']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Ngày trả phòng hiện tại</span>
                <strong style="color:#0194f3"><?= dateVN($dp['Ngay_Tra_Phong']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Số đêm hiện tại</span>
                <strong><?= (int)$dp['So_Dem'] ?> đêm</strong>
            </div>
            <div class="bd-info-item">
                <span>Tổng số phòng</span>
                <strong><?= $totalRoomsCount ?> phòng<?= count($roomLines) > 1 ? ' (' . count($roomLines) . ' hạng)' : '' ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Tổng giá tham chiếu/đêm</span>
                <strong><?= formatPrice($nightlyRateAllRooms) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Thuế VAT &amp; phí dịch vụ</span>
                <strong><?= rtrim(rtrim(number_format($taxFeePct, 2, ',', '.'), '0'), ',') ?>%</strong>
            </div>
            <div class="bd-info-item">
                <span>Tổng tiền hiện tại</span>
                <strong><?= formatPrice($dp['Tong_Tien']) ?></strong>
            </div>
        </div>
        <?php if (count($roomLines) > 1): ?>
        <div style="margin-top:12px;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;font-size:13px">
            <?php foreach ($roomLines as $idxRl => $rl): ?>
            <div style="display:flex;justify-content:space-between;gap:8px;padding:8px 12px;<?= $idxRl > 0 ? 'border-top:1px solid #f1f5f9;' : '' ?>background:<?= $idxRl % 2 === 0 ? '#f8fafc' : '#fff' ?>">
                <span><strong><?= e((string)$rl['Ten_Loai_Phong']) ?></strong> × <?= (int)$rl['So_Luong_Phong'] ?> phòng</span>
                <span style="color:#475569"><?= formatPrice((float)$rl['Gia_Moi_Dem']) ?>/phòng/đêm</span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Yêu cầu đổi ngày đang chờ khách sạn xét duyệt -->
    <?php if ($activePendingReq):
        $pendReqId = (int)$activePendingReq['Ma_Yeu_Cau_Doi_Ngay'];
        $pendDiff  = (float)($activePendingReq['Chenh_Lech_Tien'] ?? 0);
        $pendDue   = (float)($activePendingReq['Con_Thieu_Sau_Doi'] ?? 0);
        $pendOver  = (float)($activePendingReq['Tra_Du_Sau_Doi'] ?? 0);
        $pendHan   = !empty($activePendingReq['Han_Xu_Ly']) ? date('H:i d/m/Y', strtotime((string)$activePendingReq['Han_Xu_Ly'])) : '—';
    ?>
    <div class="user-card" id="pendingDateChangeCard" style="border:1.5px solid #f59e0b;background:#fffbeb">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:12px">
            <div>
                <h3 class="user-card-title" style="margin:0;color:#b45309">
                    <i class="fa-solid fa-clock"></i> Yêu cầu đổi ngày #<?= $pendReqId ?> đang chờ khách sạn xét duyệt
                </h3>
                <div style="font-size:12.8px;color:#78350f;margin-top:4px">
                    Hạn xét duyệt dự kiến: <strong><?= e($pendHan) ?></strong> · Lịch lưu trú hiện tại của đơn vẫn được giữ nguyên cho đến khi khách sạn xác nhận.
                </div>
            </div>
            <span class="booking-status-badge status--pending"><i class="fa-solid fa-clock"></i> Chờ KS duyệt</span>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:14px">
            <div style="background:#fff;border:1px solid #fde68a;border-radius:10px;padding:12px">
                <div style="font-size:11px;font-weight:700;color:#94a3b8;text-transform:uppercase;margin-bottom:4px">Lịch đề xuất mới</div>
                <div style="font-size:14px;font-weight:800;color:#0194f3">
                    <?= dateVN((string)$activePendingReq['Ngay_Nhan_Moi']) ?> → <?= dateVN((string)$activePendingReq['Ngay_Tra_Moi']) ?>
                </div>
                <div style="font-size:12.5px;color:#475569;margin-top:2px">
                    <?= (int)$activePendingReq['So_Dem_Cu'] ?> đêm → <strong><?= (int)$activePendingReq['So_Dem_Moi'] ?> đêm</strong>
                </div>
            </div>
            <div style="background:#fff;border:1px solid #fde68a;border-radius:10px;padding:12px">
                <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:4px">Tổng tiền dự kiến &amp; Chênh lệch</div>
                <?php $pendPaidSnap = max(0.0, (float)($activePendingReq['Da_Thanh_Toan_Luc_Gui'] ?? 0)); ?>
                <div class="bo-tabular" style="font-size:14px;font-weight:800;color:#0f172a">
                    <?= formatPrice((float)$activePendingReq['Tong_Tien_Cu']) ?> → <span style="color:var(--bo-primary,#0064D2)"><?= formatPrice((float)$activePendingReq['Tong_Tien_Moi']) ?></span>
                </div>
                <div class="bo-tabular" style="font-size:12.5px;margin-top:3px;font-weight:700;color:<?= $pendDiff > 0.01 ? '#b45309' : ($pendDiff < -0.01 ? '#15803d' : '#475569') ?>">
                    Chênh lệch đổi ngày: <?= $pendDiff > 0.01 ? '+' : '' ?><?= formatPrice($pendDiff) ?>
                </div>
                <?php if ($pendDue > 0.01): ?>
                <div class="bo-tabular" style="font-size:12px;margin-top:2px;color:#334155">
                    Tổng còn phải thanh toán sau khi duyệt: <strong style="color:var(--bo-cta-text,#C2410C)"><?= formatPrice($pendDue) ?></strong>
                    <span style="color:#64748b">(<?= $pendPaidSnap > 0.01 ? ('đã thanh toán ' . formatPrice($pendPaidSnap)) : 'đơn chưa thanh toán trước đó' ?>)</span>
                </div>
                <?php endif; ?>
                <?php if ($pendOver > 0.01): ?>
                <div class="bo-tabular" style="font-size:12px;margin-top:2px;color:#15803d">
                    Dự kiến trả dư (chuyển hoàn tiền): <strong><?= formatPrice($pendOver) ?></strong>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($activePendingReq['Ly_Do_Khach'])): ?>
        <div style="background:#fff;border:1px dashed #fcd34d;border-radius:8px;padding:10px 12px;font-size:13px;color:#334155;margin-bottom:14px">
            <strong>Lý do của bạn:</strong> <?= e((string)$activePendingReq['Ly_Do_Khach']) ?>
        </div>
        <?php endif; ?>

        <div class="booking-action-bar" style="justify-content:space-between">
            <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $id ?>" class="btn btn-outline-primary">
                <i class="fa-solid fa-arrow-left"></i> Quay lại chi tiết đơn
            </a>
            <form method="POST" action="<?= BASE_URL ?>xu-ly-doi-ngay-dat-phong.php" style="margin:0" data-bo-double-submit-guard="1">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="cancel_date_change_request">
                <input type="hidden" name="booking_id" value="<?= $id ?>">
                <input type="hidden" name="request_id" value="<?= $pendReqId ?>">
                <input type="hidden" name="from" value="change_date">
                <button type="submit" class="btn" style="background:#dc2626;color:#fff;border:none;font-weight:700">
                    <i class="fa-solid fa-ban"></i> Hủy yêu cầu đổi ngày
                </button>
            </form>
        </div>
    </div>
    <?php else: ?>
    <!-- Form đổi ngày -->
    <div class="user-card">
        <h3 class="user-card-title"><i class="fa-solid fa-calendar-days"></i> Chọn ngày mới</h3>

        <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px 16px;margin-bottom:20px;font-size:13px;color:#92400e;display:flex;align-items:flex-start;gap:8px">
            <i class="fa-solid fa-triangle-exclamation" style="margin-top:1px;flex-shrink:0"></i>
            <span>
                <?php if ($isApprovalMode): ?>
                    Hệ thống sẽ kiểm tra tồn phòng trống &amp; tính lại giá từng đêm cho tất cả hạng phòng trước khi gửi yêu cầu.
                    <strong>Đơn đặt phòng và tồn kho hiện tại không bị thay đổi</strong> cho đến khi Quản lý khách sạn duyệt yêu cầu.
                <?php else: ?>
                    Hệ thống sẽ hoàn tồn kho ngày cũ và kiểm tra tồn kho ngày mới cho tất cả hạng phòng.
                    Nếu không đủ phòng cho ngày mới, booking cũ sẽ được <strong>giữ nguyên</strong>.
                <?php endif; ?>
            </span>
        </div>

        <form method="POST" action="<?= BASE_URL ?>xu-ly-doi-ngay-dat-phong.php" id="changeDateForm" data-bo-double-submit-guard="1">
            <input type="hidden" name="csrf_token"    value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action"        value="submit_date_change">
            <input type="hidden" name="booking_id"    value="<?= $id ?>">
            <input type="hidden" name="old_checkin"   value="<?= e($dp['Ngay_Nhan_Phong']) ?>">
            <input type="hidden" name="old_checkout"  value="<?= e($dp['Ngay_Tra_Phong']) ?>">

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px">
                <!-- Ngày nhận phòng mới -->
                <div>
                    <label for="newCheckin" style="display:block;font-weight:600;color:#374151;margin-bottom:6px;font-size:14px">
                        Ngày nhận phòng mới <span style="color:#B91C1C">*</span>
                    </label>
                    <input type="date" name="new_checkin" id="newCheckin"
                           min="<?= $minCheckin ?>"
                           value="<?= $dp['Ngay_Nhan_Phong'] >= $today ? e($dp['Ngay_Nhan_Phong']) : $today ?>"
                           required
                           style="width:100%;height:46px;padding:0 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;cursor:pointer">
                </div>
                <!-- Ngày trả phòng mới -->
                <div>
                    <label for="newCheckout" style="display:block;font-weight:600;color:#374151;margin-bottom:6px;font-size:14px">
                        Ngày trả phòng mới <span style="color:#B91C1C">*</span>
                    </label>
                    <input type="date" name="new_checkout" id="newCheckout"
                           min="<?= $minCheckout ?>"
                           value="<?= e($dp['Ngay_Tra_Phong']) ?>"
                           required
                           style="width:100%;height:46px;padding:0 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;cursor:pointer">
                </div>
            </div>

            <!-- Lý do đổi ngày -->
            <div style="margin-bottom:20px">
                <label for="lyDoKhach" style="display:block;font-weight:600;color:#374151;margin-bottom:6px;font-size:14px">
                    Lý do đổi ngày lưu trú <span style="color:#64748b;font-weight:400">(giúp khách sạn hỗ trợ nhanh hơn)</span>
                </label>
                <textarea name="ly_do_khach" id="lyDoKhach" rows="2" maxlength="500"
                          placeholder="Ví dụ: Thay đổi lịch trình công tác, chuyến bay dời ngày..."
                          style="width:100%;padding:10px 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;resize:vertical;outline:none"></textarea>
            </div>

            <?php if (!$isApprovalMode): ?>
            <!-- Tùy chọn gửi yêu cầu duyệt ngay cả khi KS hỗ trợ đổi tức thì -->
            <div style="margin-bottom:20px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;font-size:13.5px">
                <div style="font-weight:700;color:#334155;margin-bottom:8px">Phương thức thực hiện</div>
                <label for="reqModeInstant" style="display:flex;align-items:center;gap:8px;margin-bottom:6px;cursor:pointer">
                    <input type="radio" id="reqModeInstant" name="request_mode" value="instant" checked>
                    <span><strong>Đổi ngày tức thì</strong> — áp dụng ngày mới và tính lại công nợ ngay lập tức</span>
                </label>
                <label for="reqModeApproval" style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="radio" id="reqModeApproval" name="request_mode" value="require_approval">
                    <span><strong>Gửi yêu cầu để khách sạn xét duyệt</strong> (trong tối đa <?= (int)$reschedulePolicy['sla_hours'] ?> giờ) — giữ nguyên lịch cũ cho đến khi KS xác nhận</span>
                </label>
            </div>
            <?php else: ?>
            <input type="hidden" name="request_mode" value="require_approval">
            <?php endif; ?>

            <!-- Bảng so sánh & tính tiền -->
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">

                <!-- Cũ -->
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px">
                    <div style="font-size:11px;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px">
                        Hiện tại
                    </div>
                    <div style="font-size:13px;color:#64748b;margin-bottom:4px">
                        <?= dateVN($dp['Ngay_Nhan_Phong']) ?> → <?= dateVN($dp['Ngay_Tra_Phong']) ?>
                    </div>
                    <div style="font-size:13px;color:#64748b;margin-bottom:8px">
                        <?= (int)$dp['So_Dem'] ?> đêm
                    </div>
                    <div style="font-size:16px;font-weight:700;color:#1e293b">
                        <?= formatPrice($dp['Tong_Tien']) ?>
                    </div>
                </div>

                <!-- Mới -->
                <div style="background:#e6f3fe;border:1.5px solid #93c5fd;border-radius:12px;padding:16px">
                    <div style="font-size:11px;font-weight:700;color:#0194f3;text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px">
                        Sau khi đổi (dự kiến)
                    </div>
                    <div style="font-size:13px;color:#1e40af;margin-bottom:4px" id="newDateRange">
                        Chọn ngày mới
                    </div>
                    <div style="font-size:13px;color:#1e40af;margin-bottom:8px" id="newNights">—</div>
                    <div style="font-size:16px;font-weight:700;color:#0194f3" id="newTotal">—</div>
                </div>
            </div>

            <!-- Chênh lệch tiền -->
            <div id="diffRow" style="display:none;padding:12px 16px;border-radius:10px;margin-bottom:20px;font-size:14px;font-weight:600;text-align:center"></div>

            <div class="booking-action-bar">
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $id ?>"
                   class="btn btn-outline-primary">
                    <i class="fa-solid fa-arrow-left"></i> Quay lại
                </a>
                <button type="submit" class="btn btn-primary" id="submitChange">
                    <i class="fa-solid <?= $isApprovalMode ? 'fa-paper-plane' : 'fa-calendar-days' ?>"></i>
                    <span id="submitChangeLabel"><?= $isApprovalMode ? 'Gửi yêu cầu đổi ngày (Chờ KS duyệt)' : 'Xác nhận đổi ngày tức thì' ?></span>
                </button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <!-- Lịch sử yêu cầu đổi ngày của đơn -->
    <?php if (!empty($dateChangeRequests)): ?>
    <div class="user-card" id="dateChangeHistoryCard">
        <h3 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Lịch sử yêu cầu đổi ngày (<?= count($dateChangeRequests) ?>)</h3>
        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:13px">
                <thead>
                    <tr style="background:#f8fafc;border-bottom:1.5px solid #e2e8f0;text-align:left">
                        <th style="padding:9px 10px">Mã YC</th>
                        <th style="padding:9px 10px">Ngày cũ → Ngày mới</th>
                        <th style="padding:9px 10px;text-align:right">Chênh lệch</th>
                        <th style="padding:9px 10px">Trạng thái</th>
                        <th style="padding:9px 10px">Ghi chú / Phản hồi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dateChangeRequests as $dcr):
                        $dcrMeta = boGetDateChangeRequestStatusMeta((string)($dcr['Trang_Thai'] ?? 'cho_duyet'));
                        $dcrDiff = (float)($dcr['Chenh_Lech_Tien'] ?? 0);
                    ?>
                    <tr style="border-bottom:1px solid #f1f5f9">
                        <td style="padding:9px 10px;white-space:nowrap">
                            <strong>#<?= (int)$dcr['Ma_Yeu_Cau_Doi_Ngay'] ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= date('d/m/Y H:i', strtotime((string)$dcr['Ngay_Tao'])) ?></div>
                        </td>
                        <td style="padding:9px 10px">
                            <div style="color:#64748b;font-size:12px"><?= dateVN((string)$dcr['Ngay_Nhan_Cu']) ?> → <?= dateVN((string)$dcr['Ngay_Tra_Cu']) ?> (<?= (int)$dcr['So_Dem_Cu'] ?>đ)</div>
                            <div style="color:#0194f3;font-weight:700"><?= dateVN((string)$dcr['Ngay_Nhan_Moi']) ?> → <?= dateVN((string)$dcr['Ngay_Tra_Moi']) ?> (<?= (int)$dcr['So_Dem_Moi'] ?>đ)</div>
                        </td>
                        <td style="padding:9px 10px;text-align:right;white-space:nowrap;font-weight:700;color:<?= $dcrDiff > 0.01 ? '#b45309' : ($dcrDiff < -0.01 ? '#15803d' : '#475569') ?>">
                            <?= $dcrDiff > 0.01 ? '+' : '' ?><?= formatPrice($dcrDiff) ?>
                        </td>
                        <td style="padding:9px 10px;white-space:nowrap">
                            <span style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:<?= e($dcrMeta['bg']) ?>;color:<?= e($dcrMeta['color']) ?>;border:1px solid <?= e($dcrMeta['border']) ?>">
                                <i class="fa-solid <?= e($dcrMeta['icon']) ?>"></i> <?= e($dcrMeta['short_label']) ?>
                            </span>
                        </td>
                        <td style="padding:9px 10px;color:#334155">
                            <?php if (!empty($dcr['Ly_Do_Khach'])): ?>
                            <div><span style="color:#64748b">Khách:</span> <?= e((string)$dcr['Ly_Do_Khach']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($dcr['Ly_Do_Xu_Ly'])): ?>
                            <div style="color:#0f172a;margin-top:2px"><strong>Phản hồi:</strong> <?= e((string)$dcr['Ly_Do_Xu_Ly']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>

<script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
(function () {
    var checkinEl   = document.getElementById('newCheckin');
    var checkoutEl  = document.getElementById('newCheckout');
    if (!checkinEl || !checkoutEl) return;

    var nightlyAllRooms = <?= json_encode(round($nightlyRateAllRooms, 2)) ?>;
    var tienDichVu      = <?= json_encode($tienDichVu) ?>;
    var soTienGiam      = <?= json_encode($soTienGiam) ?>;
    var tongCu          = <?= json_encode(round((float)$dp['Tong_Tien'], 2)) ?>;
    var taxFeePct       = <?= json_encode($taxFeePct) ?>;

    var rangeEl     = document.getElementById('newDateRange');
    var nightsEl    = document.getElementById('newNights');
    var totalEl     = document.getElementById('newTotal');
    var diffEl      = document.getElementById('diffRow');
    var submitLblEl = document.getElementById('submitChangeLabel');

    document.querySelectorAll('input[name="request_mode"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (!submitLblEl) return;
            submitLblEl.textContent = (radio.value === 'require_approval')
                ? 'Gửi yêu cầu đổi ngày (Chờ KS duyệt)'
                : 'Xác nhận đổi ngày tức thì';
        });
    });

    function formatVND(n) {
        return n.toLocaleString('vi-VN') + ' ₫';
    }

    function formatDateVN(str) {
        if (!str) return '';
        var p = str.split('-');
        return p[2] + '/' + p[1] + '/' + p[0];
    }

    function update() {
        var ci = checkinEl.value;
        var co = checkoutEl.value;
        if (!ci || !co || co <= ci) {
            rangeEl.textContent = 'Ngày không hợp lệ';
            nightsEl.textContent = '—';
            totalEl.textContent  = '—';
            diffEl.style.display = 'none';
            return;
        }

        var d1 = new Date(ci), d2 = new Date(co);
        var nights = Math.round((d2 - d1) / (1000 * 60 * 60 * 24));
        if (nights < 1) nights = 1;

        var tienPhong = nightlyAllRooms * nights;
        var thue      = Math.round(tienPhong * (taxFeePct / 100));
        var tongMoi   = Math.max(0, Math.round(tienPhong + tienDichVu + thue - soTienGiam));
        var diff      = tongMoi - tongCu;

        rangeEl.textContent  = formatDateVN(ci) + ' → ' + formatDateVN(co);
        nightsEl.textContent = nights + ' đêm (ước tính theo giá gốc + thuế ' + taxFeePct + '%)';
        totalEl.textContent  = formatVND(tongMoi);

        diffEl.style.display = 'block';
        if (diff > 0) {
            diffEl.style.background = '#fef3c7';
            diffEl.style.color      = '#92400e';
            diffEl.style.border     = '1px solid #fde68a';
            diffEl.textContent      = 'Chênh lệch dự kiến tăng: +' + formatVND(diff) + ' (có thể thanh toán trực tuyến qua VNPAY sau khi xác nhận đổi ngày)';
        } else if (diff < 0) {
            diffEl.style.background = '#f0fdf4';
            diffEl.style.color      = '#15803d';
            diffEl.style.border     = '1px solid #bbf7d0';
            diffEl.textContent      = 'Chênh lệch dự kiến giảm: ' + formatVND(diff);
        } else {
            diffEl.style.background = '#f8fafc';
            diffEl.style.color      = '#64748b';
            diffEl.style.border     = '1px solid #e2e8f0';
            diffEl.textContent      = 'Tổng tiền dự kiến không thay đổi (áp dụng theo giá phòng từng đêm khi xác nhận)';
        }
    }

    // Khi đổi checkin → tự điều chỉnh min checkout
    checkinEl.addEventListener('change', function () {
        var d = new Date(checkinEl.value);
        d.setDate(d.getDate() + 1);
        var minCo = d.toISOString().split('T')[0];
        checkoutEl.min = minCo;
        if (checkoutEl.value <= checkinEl.value) {
            checkoutEl.value = minCo;
        }
        update();
    });

    checkoutEl.addEventListener('change', update);
    update();
})();
</script>

<script src="<?= asset('assets/js/booking.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/booking.js') ?>"></script>
<?php include 'includes/footer.php'; ?>
