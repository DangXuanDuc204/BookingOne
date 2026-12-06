<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

// ── Lấy đơn đặt phòng (không dùng LEFT JOIN DATPHONG_PHONG LIMIT 1) ──────────
$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, tt.Ten_Tinh_Thanh
    FROM DATPHONG dp
    JOIN KHACHSAN k   ON k.Ma_Khach_San   = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
    LIMIT 1
");
$stmt->execute([':id' => $id, ':uid' => $uid]);
$dp = $stmt->fetch(PDO::FETCH_ASSOC);

// ── Kiểm tra quyền & trạng thái ──────────────────────────────────────────────
// Chỉ cho gia hạn khi đơn đang ở trạng thái Đã xác nhận (da_xac_nhan) hoặc Đang lưu trú (da_nhan_phong)
$allowExtend = ['da_xac_nhan', 'da_nhan_phong'];
if (!$dp || !in_array($dp['Trang_Thai_Dat_Phong'], $allowExtend, true)) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $id . '&error=cannot_extend');
    exit;
}

// ── Tải TOÀN BỘ các dòng loại phòng của đơn (hỗ trợ đa phòng) ────────────────
$stRooms = $db->prepare("
    SELECT dpp.Ma_Dat_Phong_Phong, dpp.Ma_Loai_Phong, dpp.So_Luong_Phong,
           dpp.Gia_Moi_Dem, dpp.Thanh_Tien, lp.Ten_Loai_Phong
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

$minCheckout = date('Y-m-d', strtotime($dp['Ngay_Tra_Phong'] . ' +1 day'));

$suggestedCheckout = trim((string)($_GET['suggested_checkout'] ?? ''));
if (
    $suggestedCheckout === ''
    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $suggestedCheckout)
    || $suggestedCheckout < $minCheckout
) {
    $suggestedCheckout = $minCheckout;
}

// ── Tỷ lệ thuế VAT & phí dịch vụ theo cấu hình đối tác khách sạn (fallback 10%) ──
$taxFeePct = 10.0;
try {
    $stTax = $db->prepare("
        SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00) AS total_tax_pct
        FROM KHACHSAN ks
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
        WHERE ks.Ma_Khach_San = :hid
        LIMIT 1
    ");
    $stTax->execute([':hid' => (int)$dp['Ma_Khach_San']]);
    $rawTax = $stTax->fetchColumn();
    if ($rawTax !== false && is_numeric($rawTax)) {
        $taxFeePct = max(0.0, min(50.0, (float)$rawTax));
    }
} catch (Throwable $taxErr) {
    $taxFeePct = 10.0;
}

// ── Công nợ thanh toán hiện tại (để hiển thị CTA VNPAY phần chênh lệch/còn lại) ──
$confirmedPaid     = getConfirmedPaidAmount($db, $id);
$refundSummary     = getRefundObligationSummary($db, $id);
$payInfo           = calculateBookingPaymentBreakdown($dp, null, $confirmedPaid, (float)$refundSummary['total_refunded'], $refundSummary);

// ── Kiểm tra bảng YEU_CAU_GIA_HAN phòng thủ & tải lịch sử yêu cầu gia hạn của đơn ──
$hasExtReqTable = false;
$extReqHistory  = [];
try {
    $hasExtReqTable = (bool)$db->query("SHOW TABLES LIKE 'YEU_CAU_GIA_HAN'")->fetchColumn();
    if ($hasExtReqTable) {
        $stYc = $db->prepare("
            SELECT yc.*, u.Ho_Ten AS Ten_Nguoi_Xu_Ly
            FROM YEU_CAU_GIA_HAN yc
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = yc.Ma_Nguoi_Xu_Ly
            WHERE yc.Ma_Dat_Phong = :bid AND yc.Ma_Nguoi_Dung = :uid
            ORDER BY yc.Ma_Yeu_Cau DESC
            LIMIT 20
        ");
        $stYc->execute([':bid' => $id, ':uid' => $uid]);
        $extReqHistory = $stYc->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $ycErr) {
    $hasExtReqTable = false;
    $extReqHistory  = [];
}

// ── Kiểm tra tồn phòng cho TOÀN BỘ các loại phòng của đơn trong ngày gia hạn mặc định ──
$availWarningParts = [];
foreach ($roomLines as $rl) {
    $rtId  = (int)($rl['Ma_Loai_Phong'] ?? 0);
    $rtQty = max(1, (int)($rl['So_Luong_Phong'] ?? 1));
    $rtName = (string)($rl['Ten_Loai_Phong'] ?? ('Loại phòng #' . $rtId));
    if ($rtId <= 0) {
        continue;
    }
    $chk = checkRoomAvailabilityExtend($db, $rtId, $dp['Ngay_Tra_Phong'], $suggestedCheckout, $rtQty);
    if (empty($chk['available'])) {
        $availWarningParts[] = (int)($chk['min_available'] ?? 0) === 0
            ? ($rtName . ' hết phòng tự động (hoặc chưa mở bán)')
            : ($rtName . ' chỉ còn ' . (int)$chk['min_available'] . '/' . $rtQty . ' phòng');
    }
}
$availWarning = !empty($availWarningParts)
    ? ('Tồn phòng tự động chưa đủ cho ngày gia hạn (' . implode('; ', $availWarningParts) . '). Bạn vẫn có thể chọn gửi yêu cầu để nhân viên hỗ trợ kiểm tra thủ công.')
    : '';

$successMsg = '';
if (isset($_GET['requested']) && (string)$_GET['requested'] === '1') {
    $successMsg = 'Đã gửi yêu cầu gia hạn lưu trú thành công! Bộ phận vận hành BookingOne sẽ kiểm tra phòng và phản hồi sớm nhất.';
}

$errorCode = trim((string)($_GET['error'] ?? ''));
$errorMsg  = '';
if ($errorCode !== '') {
    $errorMsg = match($errorCode) {
        'invalid'           => 'Ngày gia hạn không hợp lệ. Vui lòng chọn ngày trả phòng mới sau ngày hiện tại.',
        'no_room'           => 'Không đủ phòng trống để gia hạn tự động cho khoảng ngày bạn chọn. Bạn có thể chọn "Gửi yêu cầu nhân viên duyệt" bên dưới.',
        'price_missing'     => 'Một số đêm gia hạn chưa có bảng giá mở bán tự động. Bạn có thể chọn "Gửi yêu cầu nhân viên duyệt" để nhân viên hỗ trợ báo giá.',
        'duplicate_pending' => 'Bạn đã có một yêu cầu gia hạn đang chờ duyệt cho cùng ngày trả phòng này.',
        'table_missing'     => 'Hệ thống lưu yêu cầu gia hạn đang được cập nhật. Vui lòng thử lại sau.',
        'failed'            => 'Đã xảy ra lỗi khi gia hạn. Vui lòng thử lại.',
        default             => 'Có lỗi xảy ra.',
    };
}
$defaultReviewMode = ($availWarning !== '' || in_array($errorCode, ['no_room', 'price_missing'], true));
$csrfToken = generateCsrfToken();

$pageTitle = 'Gia hạn phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-calendar-plus"></i> Gia hạn phòng</h1>
    </div>

    <?php if ($successMsg): ?>
    <div class="alert-success" style="background:#f0fdf4;border:1px solid #86efac;border-radius:10px;padding:14px 18px;margin-bottom:20px;color:#15803d;display:flex;align-items:center;gap:10px">
        <i class="fa-solid fa-circle-check"></i> <?= e($successMsg) ?>
    </div>
    <?php endif; ?>

    <?php if ($errorMsg): ?>
    <div class="alert-error" style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:14px 18px;margin-bottom:20px;color:#dc2626;display:flex;align-items:center;gap:10px">
        <i class="fa-solid fa-circle-exclamation"></i> <?= e($errorMsg) ?>
    </div>
    <?php endif; ?>

    <?php if ($availWarning): ?>
    <div class="booking-warning" style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:14px 18px;margin-bottom:20px;color:#92400e;display:flex;align-items:center;gap:10px">
        <i class="fa-solid fa-triangle-exclamation"></i> <?= e($availWarning) ?>
    </div>
    <?php endif; ?>

    <!-- Thông tin đặt phòng hiện tại -->
    <div class="user-card">
        <h3 class="user-card-title"><i class="fa-solid fa-hotel"></i> Thông tin đặt phòng hiện tại</h3>
        <div class="bd-info-grid">
            <div class="bd-info-item">
                <span>Khách sạn</span>
                <strong><?= e($dp['Ten_Khach_San']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Tỉnh/Thành</span>
                <strong><?= e($dp['Ten_Tinh_Thanh']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Ngày nhận phòng</span>
                <strong><?= dateVN($dp['Ngay_Nhan_Phong']) ?></strong>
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
                <span>Hạng phòng đã đặt</span>
                <strong><?= e($roomSummaryStr) ?></strong>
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
                <span>Tổng tiền hiện tại</span>
                <strong><?= formatPrice($dp['Tong_Tien']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Đã thanh toán / Còn lại</span>
                <strong>
                    <span style="color:#16a34a"><?= formatPrice($payInfo['da_thanh_toan']) ?></span>
                    / <span style="color:<?= $payInfo['con_lai'] > 0.01 ? '#ea580c' : '#334155' ?>"><?= formatPrice($payInfo['con_lai']) ?></span>
                </strong>
            </div>
        </div>
        <?php if ($payInfo['con_lai'] > 0.01 && (($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit' || $payInfo['da_thanh_toan'] > 0.01)): ?>
        <div style="margin-top:14px;padding:12px 16px;border-radius:10px;background:#f0f9ff;border:1px solid #bae6fd;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="font-size:13.5px;color:#0c4a6e">
                <i class="fa-solid fa-credit-card" style="color:#0284c7"></i>
                Đơn hiện còn số dư <strong><?= formatPrice($payInfo['con_lai']) ?></strong> (bao gồm chênh lệch gia hạn nếu có). Bạn có thể thanh toán trực tuyến qua VNPAY.
            </div>
            <form method="POST" action="<?= BASE_URL ?>vnpay-create-payment.php" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="booking_id" value="<?= $id ?>">
                <input type="hidden" name="pay_type" value="full">
                <input type="hidden" name="from" value="detail">
                <button type="submit" class="btn btn-primary btn-sm" style="background:#0284c7;border-color:#0284c7">
                    <i class="fa-solid fa-building-columns"></i> Thanh toán còn lại <?= formatPrice($payInfo['con_lai']) ?> qua VNPAY
                </button>
            </form>
        </div>
        <?php endif; ?>
    </div>

    <!-- Form gia hạn -->
    <div class="user-card">
        <h3 class="user-card-title"><i class="fa-solid fa-calendar-plus"></i> Chọn ngày trả phòng mới</h3>

        <form method="POST" action="<?= BASE_URL ?>xu-ly-gia-han-phong.php" id="extendForm">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="booking_id" value="<?= $id ?>">

            <div class="extend-form">
                <!-- Chọn ngày & chế độ xử lý -->
                <div style="display:flex;flex-direction:column;gap:14px;flex:1;min-width:260px">
                    <div class="auth-field" style="max-width:340px">
                        <label for="newCheckout" style="font-weight:600;color:#374151;margin-bottom:6px;display:block">
                            Ngày trả phòng mới <span style="color:#ef4444">*</span>
                        </label>
                        <input type="date" name="new_checkout" id="newCheckout"
                               min="<?= $minCheckout ?>"
                               value="<?= e($suggestedCheckout) ?>" required
                               style="height:46px;padding:0 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:15px;outline:none;width:100%;cursor:pointer">
                        <small style="color:#94a3b8;margin-top:4px;display:block">
                            Tối thiểu: <?= dateVN($minCheckout) ?>
                        </small>
                    </div>

                    <div style="display:flex;flex-direction:column;gap:8px">
                        <span style="font-weight:600;color:#374151;font-size:14px">Hình thức xử lý gia hạn</span>
                        <label for="extModeInstant" style="display:flex;align-items:flex-start;gap:9px;padding:10px 12px;border:1.5px solid #e2e8f0;border-radius:10px;cursor:pointer;background:#fff">
                            <input type="radio" id="extModeInstant" name="extend_mode" value="instant" <?= !$defaultReviewMode ? 'checked' : '' ?> style="margin-top:3px">
                            <span style="font-size:13.5px;line-height:1.45">
                                <strong style="color:#0f172a">Gia hạn ngay (tự động kiểm tra tồn phòng &amp; cập nhật đơn)</strong><br>
                                <span style="color:#64748b">Hệ thống tự động tính giá từng đêm + thuế/phí, giữ phòng ngay và chuyển bạn đến thanh toán phần chênh lệch qua VNPAY.</span>
                            </span>
                        </label>
                        <?php if ($hasExtReqTable): ?>
                        <label for="extModeReview" style="display:flex;align-items:flex-start;gap:9px;padding:10px 12px;border:1.5px solid #e2e8f0;border-radius:10px;cursor:pointer;background:#fff">
                            <input type="radio" id="extModeReview" name="extend_mode" value="request_review" <?= $defaultReviewMode ? 'checked' : '' ?> style="margin-top:3px">
                            <span style="font-size:13.5px;line-height:1.45">
                                <strong style="color:#0f172a">Gửi yêu cầu nhân viên duyệt thủ công</strong><br>
                                <span style="color:#64748b">Phù hợp khi ngày gia hạn cần khách sạn xác nhận tồn phòng, giữ nguyên phòng thực tế hoặc hỗ trợ báo giá riêng.</span>
                            </span>
                        </label>
                        <?php endif; ?>
                    </div>

                    <div class="auth-field">
                        <label for="extendNote" style="font-weight:600;color:#374151;margin-bottom:6px;display:block;font-size:14px">
                            Ghi chú yêu cầu <span style="color:#94a3b8;font-weight:400">(tùy chọn)</span>
                        </label>
                        <textarea name="ghi_chu" id="extendNote" rows="2" maxlength="400"
                                  placeholder="VD: Mong muốn ở lại cùng phòng hiện tại, dự kiến thanh toán thêm qua VNPAY..."
                                  style="width:100%;padding:10px 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;resize:vertical"></textarea>
                    </div>
                </div>

                <!-- Bảng tính tiền gia hạn (tính trên toàn bộ các hạng phòng của đơn) -->
                <?php
                $initDiffNights = max(1, (int)((strtotime($suggestedCheckout) - strtotime($dp['Ngay_Tra_Phong'])) / 86400));
                $initRoomCost   = round($nightlyRateAllRooms * $initDiffNights, 2);
                $initTaxCost    = round($initRoomCost * ($taxFeePct / 100.0));
                $initTotalAdd   = $initRoomCost + $initTaxCost;
                ?>
                <div class="extend-calc" id="extendCalc"
                     style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:18px 20px;min-width:270px">
                    <div style="font-size:12px;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px">
                        Chi phí gia hạn dự kiến
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Số đêm gia hạn</span>
                        <strong id="extNights" style="color:#1e293b"><?= $initDiffNights ?> đêm</strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Tổng giá tham chiếu/đêm</span>
                        <strong style="color:#1e293b"><?= formatPrice($nightlyRateAllRooms) ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Số phòng</span>
                        <strong style="color:#1e293b"><?= $totalRoomsCount ?> phòng<?= count($roomLines) > 1 ? ' (' . count($roomLines) . ' hạng)' : '' ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Tiền phòng thêm (tạm tính)</span>
                        <strong id="extRoomCost" style="color:#1e293b"><?= formatPrice($initRoomCost) ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Thuế VAT &amp; phí (<?= rtrim(rtrim(number_format($taxFeePct, 2, ',', '.'), '0'), ',') ?>%)</span>
                        <strong id="extTaxCost" style="color:#1e293b"><?= formatPrice($initTaxCost) ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #e2e8f0;font-size:14px">
                        <span style="color:#64748b">Chênh lệch gia hạn</span>
                        <strong id="extCost" class="bo-tabular" style="color:var(--bo-cta-text,#C2410C)">+<?= formatPrice($initTotalAdd) ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:10px 0 0;font-size:15px">
                        <span style="font-weight:700;color:#1e293b">Tổng tiền mới (ước tính)</span>
                        <strong id="extTotal" class="bo-tabular" style="color:var(--bo-primary,#0064D2);font-size:17px"><?= formatPrice((float)$dp['Tong_Tien'] + $initTotalAdd) ?></strong>
                    </div>
                    <div style="margin-top:10px;font-size:12px;color:#64748b;line-height:1.45">
                        <i class="fa-solid fa-circle-info" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Chi phí gia hạn được tính theo giá phòng từng đêm tại thời điểm xác nhận.
                    </div>
                </div>
            </div>

            <!-- Cảnh báo tồn phòng động -->
            <div id="availAlert" style="display:none;margin-top:14px;padding:12px 16px;border-radius:10px;font-size:14px;align-items:center;gap:8px"></div>

            <div class="booking-action-bar" style="margin-top:24px">
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $id ?>"
                   class="btn btn-outline-primary">
                    <i class="fa-solid fa-arrow-left"></i> Quay lại chi tiết đơn
                </a>
                <button type="submit" class="btn btn-primary" id="submitExtend">
                    <i class="fa-solid fa-calendar-plus"></i>
                    <span id="submitExtendLabel"><?= $defaultReviewMode ? 'Gửi yêu cầu nhân viên duyệt' : 'Xác nhận gia hạn ngay' ?></span>
                </button>
            </div>
        </form>
    </div>

    <?php if ($hasExtReqTable): ?>
    <!-- [BC172 Wave 4 / WR-ADM-014] Lịch sử yêu cầu gia hạn lưu trú của đơn (YEU_CAU_GIA_HAN) -->
    <div class="user-card" id="extensionHistoryCard">
        <h3 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Lịch sử yêu cầu gia hạn lưu trú (<?= count($extReqHistory) ?>)</h3>
        <?php if (empty($extReqHistory)): ?>
            <p style="margin:0;color:#64748b;font-size:14px">Đơn đặt phòng này chưa phát sinh yêu cầu gia hạn nào.</p>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:10px">
            <?php foreach ($extReqHistory as $yc):
                $ycSt = (string)($yc['Trang_Thai'] ?? 'cho_duyet');
                $ycMeta = match ($ycSt) {
                    'da_hoan_tat' => ['label' => 'Đã hoàn tất gia hạn', 'bg' => '#dcfce7', 'fg' => '#15803d', 'icon' => 'fa-circle-check'],
                    'da_duyet'    => ['label' => 'Đã duyệt',            'bg' => '#dbeafe', 'fg' => '#1d4ed8', 'icon' => 'fa-thumbs-up'],
                    'tu_choi'     => ['label' => 'Từ chối',             'bg' => '#fee2e2', 'fg' => '#b91c1c', 'icon' => 'fa-ban'],
                    default       => ['label' => 'Chờ nhân viên duyệt', 'bg' => '#fef3c7', 'fg' => '#b45309', 'icon' => 'fa-clock'],
                };
            ?>
            <div style="border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;background:#f8fafc">
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px">
                    <div style="font-size:14px;font-weight:700;color:#0f172a">
                        Yêu cầu #<?= (int)$yc['Ma_Yeu_Cau'] ?> ·
                        <span style="color:#0284c7"><?= dateVN($yc['Ngay_Tra_Cu']) ?> → <?= dateVN($yc['Ngay_Tra_Moi']) ?></span>
                        <span style="color:#475569;font-weight:600">(+<?= (int)$yc['So_Dem_Them'] ?> đêm)</span>
                    </div>
                    <span style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700;background:<?= $ycMeta['bg'] ?>;color:<?= $ycMeta['fg'] ?>">
                        <i class="fa-solid <?= $ycMeta['icon'] ?>"></i> <?= e($ycMeta['label']) ?>
                    </span>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:14px;font-size:13px;color:#475569">
                    <span>Chi phí dự kiến: <strong style="color:#ea580c"><?= formatPrice((float)$yc['Chi_Phi_Du_Kien']) ?></strong></span>
                    <span>Gửi lúc: <strong><?= e(date('d/m/Y H:i', strtotime((string)$yc['Ngay_Tao']))) ?></strong></span>
                    <?php if (!empty($yc['Ten_Nguoi_Xu_Ly'])): ?>
                    <span>Xử lý bởi: <strong><?= e((string)$yc['Ten_Nguoi_Xu_Ly']) ?></strong></span>
                    <?php elseif ($ycSt === 'da_hoan_tat'): ?>
                    <span>Xử lý bởi: <strong>Hệ thống tự động</strong></span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($yc['Ghi_Chu'])): ?>
                <div style="margin-top:6px;font-size:12.8px;color:#334155;background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:7px 10px">
                    <?= e((string)$yc['Ghi_Chu']) ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var oldCheckoutStr      = '<?= e($dp['Ngay_Tra_Phong']) ?>';
    var oldCheckout         = new Date(oldCheckoutStr + 'T00:00:00');
    var nightlyRateAllRooms = <?= json_encode(round($nightlyRateAllRooms, 2)) ?>;
    var taxPct              = <?= (float)$taxFeePct ?>;
    var tongHienTai         = <?= (float)$dp['Tong_Tien'] ?>;
    var input          = document.getElementById('newCheckout');
    var submitLabel    = document.getElementById('submitExtendLabel');
    var modeRadios     = document.querySelectorAll('input[name="extend_mode"]');

    function formatVND(n) {
        return Math.round(n).toLocaleString('vi-VN') + ' ₫';
    }

    function update() {
        var newDate = new Date(input.value + 'T00:00:00');
        if (isNaN(newDate.getTime())) return;

        // Số đêm gia hạn = new_checkout - old_checkout
        var diffMs     = newDate - oldCheckout;
        var diffNights = Math.max(1, Math.round(diffMs / (1000 * 60 * 60 * 24)));

        var roomCost = nightlyRateAllRooms * diffNights;
        var taxCost  = Math.round(roomCost * (taxPct / 100));
        var addCost  = roomCost + taxCost;
        var total    = tongHienTai + addCost;

        document.getElementById('extNights').textContent   = diffNights + ' đêm';
        document.getElementById('extRoomCost').textContent = formatVND(roomCost);
        document.getElementById('extTaxCost').textContent  = formatVND(taxCost);
        document.getElementById('extCost').textContent     = '+' + formatVND(addCost);
        document.getElementById('extTotal').textContent    = formatVND(total);
    }

    function updateModeLabel() {
        var selected = document.querySelector('input[name="extend_mode"]:checked');
        if (!selected || !submitLabel) return;
        submitLabel.textContent = selected.value === 'request_review'
            ? 'Gửi yêu cầu nhân viên duyệt'
            : 'Xác nhận gia hạn ngay';
    }

    input.addEventListener('change', update);
    modeRadios.forEach(function (r) { r.addEventListener('change', updateModeLabel); });
    update();
    updateModeLabel();
})();
</script>

<?php include 'includes/footer.php'; ?>
