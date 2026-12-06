<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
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

// Ngày tối thiểu: hôm nay (không cho chọn ngày quá khứ)
$today       = date('Y-m-d');
$minCheckin  = $today;
$minCheckout = date('Y-m-d', strtotime($today . ' +1 day'));

// Kiểm tra tồn phòng cho ngày hiện tại (để hiển thị cảnh báo nếu cần)
$availWarning = '';

$errorMsg = '';
if (isset($_GET['error'])) {
    $errorMsg = match($_GET['error']) {
        'invalid'                             => 'Ngày không hợp lệ. Vui lòng chọn lại.',
        'same_dates'                          => 'Khoảng ngày mới trùng với ngày lưu trú hiện tại.',
        'no_room'                             => 'Không đủ phòng trống (hoặc chưa mở lịch giá) cho tất cả hạng phòng trong khoảng ngày mới. Booking cũ được giữ nguyên.',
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

    <?php if ($errorMsg): ?>
    <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:14px 18px;margin-bottom:20px;color:#dc2626;display:flex;align-items:center;gap:10px">
        <i class="fa-solid fa-circle-exclamation"></i> <?= e($errorMsg) ?>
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

    <!-- Form đổi ngày -->
    <div class="user-card">
        <h3 class="user-card-title"><i class="fa-solid fa-calendar-days"></i> Chọn ngày mới</h3>

        <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px 16px;margin-bottom:20px;font-size:13px;color:#92400e;display:flex;align-items:flex-start;gap:8px">
            <i class="fa-solid fa-triangle-exclamation" style="margin-top:1px;flex-shrink:0"></i>
            <span>
                Hệ thống sẽ hoàn tồn kho ngày cũ và kiểm tra tồn kho ngày mới.
                Nếu không đủ phòng cho ngày mới, booking cũ sẽ được <strong>giữ nguyên</strong>.
            </span>
        </div>

        <form method="POST" action="<?= BASE_URL ?>xu-ly-doi-ngay-dat-phong.php" id="changeDateForm" data-bo-double-submit-guard="1">
            <input type="hidden" name="csrf_token"    value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id"    value="<?= $id ?>">
            <input type="hidden" name="old_checkin"   value="<?= e($dp['Ngay_Nhan_Phong']) ?>">
            <input type="hidden" name="old_checkout"  value="<?= e($dp['Ngay_Tra_Phong']) ?>">

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px">
                <!-- Ngày nhận phòng mới -->
                <div>
                    <label style="display:block;font-weight:600;color:#374151;margin-bottom:6px;font-size:14px">
                        Ngày nhận phòng mới <span style="color:#ef4444">*</span>
                    </label>
                    <input type="date" name="new_checkin" id="newCheckin"
                           min="<?= $minCheckin ?>"
                           value="<?= $dp['Ngay_Nhan_Phong'] >= $today ? e($dp['Ngay_Nhan_Phong']) : $today ?>"
                           required
                           style="width:100%;height:46px;padding:0 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;outline:none;cursor:pointer">
                </div>
                <!-- Ngày trả phòng mới -->
                <div>
                    <label style="display:block;font-weight:600;color:#374151;margin-bottom:6px;font-size:14px">
                        Ngày trả phòng mới <span style="color:#ef4444">*</span>
                    </label>
                    <input type="date" name="new_checkout" id="newCheckout"
                           min="<?= $minCheckout ?>"
                           value="<?= e($dp['Ngay_Tra_Phong']) ?>"
                           required
                           style="width:100%;height:46px;padding:0 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;outline:none;cursor:pointer">
                </div>
            </div>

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
                        Sau khi đổi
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
                    <i class="fa-solid fa-calendar-days"></i> Xác nhận đổi ngày
                </button>
            </div>
        </form>
    </div>

</main>
</div>
</div>
</div>

<script>
(function () {
    var nightlyAllRooms = <?= json_encode(round($nightlyRateAllRooms, 2)) ?>;
    var tienDichVu      = <?= json_encode($tienDichVu) ?>;
    var soTienGiam      = <?= json_encode($soTienGiam) ?>;
    var tongCu          = <?= json_encode(round((float)$dp['Tong_Tien'], 2)) ?>;
    var taxFeePct       = <?= json_encode($taxFeePct) ?>;

    var checkinEl   = document.getElementById('newCheckin');
    var checkoutEl  = document.getElementById('newCheckout');
    var rangeEl     = document.getElementById('newDateRange');
    var nightsEl    = document.getElementById('newNights');
    var totalEl     = document.getElementById('newTotal');
    var diffEl      = document.getElementById('diffRow');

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
            diffEl.textContent      = 'Tổng tiền dự kiến không thay đổi (giá thực tế tính theo lịch giá từng đêm khi xác nhận)';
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
