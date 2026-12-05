<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) { header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit; }

// ── Lấy đơn + chi tiết phòng ─────────────────────────────────────────────────
$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, tt.Ten_Tinh_Thanh,
           dpp.Gia_Moi_Dem, dpp.So_Luong_Phong, dpp.Ma_Loai_Phong,
           dpp.Ma_Dat_Phong_Phong
    FROM DATPHONG dp
    JOIN KHACHSAN k   ON k.Ma_Khach_San   = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    LEFT JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
    LIMIT 1
");
$stmt->execute([':id' => $id, ':uid' => $uid]);
$dp = $stmt->fetch();

// ── Kiểm tra quyền & trạng thái ──────────────────────────────────────────────
// Cho gia hạn: confirmed (da_xac_nhan), checked_in (da_nhan_phong), completed demo (da_tra_phong)
$allowExtend = ['da_xac_nhan', 'da_nhan_phong'];
if (!$dp || !in_array($dp['Trang_Thai_Dat_Phong'], $allowExtend)) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $id . '&error=cannot_extend');
    exit;
}

$minCheckout = date('Y-m-d', strtotime($dp['Ngay_Tra_Phong'] . ' +1 day'));

// ── Kiểm tra tồn phòng cho ngày gia hạn mặc định (1 đêm) ────────────────────
$soPhong     = max(1, (int)($dp['So_Luong_Phong'] ?? 1));
$roomTypeId  = (int)($dp['Ma_Loai_Phong'] ?? 0);
$availCheck  = null;
$availWarning = '';

if ($roomTypeId > 0) {
    $availCheck = checkRoomAvailabilityExtend($db, $roomTypeId, $dp['Ngay_Tra_Phong'], $minCheckout, $soPhong);
    if (!$availCheck['available']) {
        $availWarning = $availCheck['min_available'] === 0
            ? 'Loại phòng này đã hết phòng (hoặc chưa mở bán) cho ngày gia hạn.'
            : 'Chỉ còn ' . $availCheck['min_available'] . ' phòng, không đủ cho ' . $soPhong . ' phòng của bạn.';
    }
}

$errorMsg = '';
if (isset($_GET['error'])) {
    $errorMsg = match($_GET['error']) {
        'invalid'       => 'Ngày gia hạn không hợp lệ. Vui lòng chọn lại.',
        'no_room'       => 'Không đủ phòng trống cho khoảng ngày gia hạn bạn chọn.',
        'failed'        => 'Đã xảy ra lỗi khi gia hạn. Vui lòng thử lại.',
        default         => 'Có lỗi xảy ra.',
    };
}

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
                <span>Số phòng</span>
                <strong><?= $soPhong ?> phòng</strong>
            </div>
            <div class="bd-info-item">
                <span>Giá/phòng/đêm</span>
                <strong><?= formatPrice($dp['Gia_Moi_Dem']) ?></strong>
            </div>
            <div class="bd-info-item">
                <span>Tổng tiền hiện tại</span>
                <strong><?= formatPrice($dp['Tong_Tien']) ?></strong>
            </div>
        </div>
    </div>

    <!-- Form gia hạn -->
    <div class="user-card">
        <h3 class="user-card-title"><i class="fa-solid fa-calendar-plus"></i> Chọn ngày trả phòng mới</h3>

        <form method="POST" action="<?= BASE_URL ?>xu-ly-gia-han-phong.php" id="extendForm">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id"   value="<?= $id ?>">
            <input type="hidden" name="old_checkout" value="<?= e($dp['Ngay_Tra_Phong']) ?>">
            <input type="hidden" name="gia_moi_dem"  value="<?= (float)$dp['Gia_Moi_Dem'] ?>">
            <input type="hidden" name="so_phong"     value="<?= $soPhong ?>">
            <input type="hidden" name="room_type_id" value="<?= $roomTypeId ?>">

            <div class="extend-form">
                <!-- Chọn ngày -->
                <div class="auth-field" style="max-width:320px">
                    <label style="font-weight:600;color:#374151;margin-bottom:6px;display:block">
                        Ngày trả phòng mới <span style="color:#ef4444">*</span>
                    </label>
                    <input type="date" name="new_checkout" id="newCheckout"
                           min="<?= $minCheckout ?>"
                           value="<?= $minCheckout ?>" required
                           style="height:46px;padding:0 14px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:15px;outline:none;width:100%;cursor:pointer">
                    <small style="color:#94a3b8;margin-top:4px;display:block">
                        Tối thiểu: <?= dateVN($minCheckout) ?>
                    </small>
                </div>

                <!-- Bảng tính tiền gia hạn -->
                <div class="extend-calc" id="extendCalc"
                     style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:18px 20px;min-width:260px">
                    <div style="font-size:12px;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px">
                        Chi phí gia hạn
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Số đêm gia hạn</span>
                        <strong id="extNights" style="color:#1e293b">1 đêm</strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Giá/phòng/đêm</span>
                        <strong style="color:#1e293b"><?= formatPrice($dp['Gia_Moi_Dem']) ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:14px">
                        <span style="color:#64748b">Số phòng</span>
                        <strong style="color:#1e293b"><?= $soPhong ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #e2e8f0;font-size:14px">
                        <span style="color:#64748b">Tiền gia hạn thêm</span>
                        <strong id="extCost" style="color:#ff5e1f"><?= formatPrice($dp['Gia_Moi_Dem'] * $soPhong) ?></strong>
                    </div>
                    <div class="ec-row" style="display:flex;justify-content:space-between;padding:10px 0 0;font-size:15px">
                        <span style="font-weight:700;color:#1e293b">Tổng tiền mới</span>
                        <strong id="extTotal" style="color:#0194f3;font-size:17px"><?= formatPrice($dp['Tong_Tien'] + $dp['Gia_Moi_Dem'] * $soPhong) ?></strong>
                    </div>
                </div>
            </div>

            <!-- Cảnh báo tồn phòng động -->
            <div id="availAlert" style="display:none;margin-top:14px;padding:12px 16px;border-radius:10px;font-size:14px;display:flex;align-items:center;gap:8px"></div>

            <div class="booking-action-bar" style="margin-top:24px">
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $id ?>"
                   class="btn btn-outline-primary">
                    <i class="fa-solid fa-arrow-left"></i> Quay lại
                </a>
                <button type="submit" class="btn btn-primary" id="submitExtend"
                        <?= $availWarning ? 'disabled' : '' ?>>
                    <i class="fa-solid fa-calendar-plus"></i> Xác nhận gia hạn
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
    var oldCheckoutStr = '<?= $dp['Ngay_Tra_Phong'] ?>';
    var oldCheckout    = new Date(oldCheckoutStr);
    var giaDem         = <?= (float)$dp['Gia_Moi_Dem'] ?>;
    var soPhong        = <?= $soPhong ?>;
    var tongHienTai    = <?= (float)$dp['Tong_Tien'] ?>;
    var input          = document.getElementById('newCheckout');
    var submitBtn      = document.getElementById('submitExtend');

    function formatVND(n) {
        return n.toLocaleString('vi-VN') + ' ₫';
    }

    function update() {
        var newDate = new Date(input.value);
        if (isNaN(newDate.getTime())) return;

        // Số đêm gia hạn = new_checkout - old_checkout
        var diffMs    = newDate - oldCheckout;
        var diffNights = Math.max(1, Math.round(diffMs / (1000 * 60 * 60 * 24)));

        var cost  = giaDem * soPhong * diffNights;
        var total = tongHienTai + cost;

        document.getElementById('extNights').textContent = diffNights + ' đêm';
        document.getElementById('extCost').textContent   = formatVND(cost);
        document.getElementById('extTotal').textContent  = formatVND(total);
    }

    input.addEventListener('change', update);
    update();
})();
</script>

<?php include 'includes/footer.php'; ?>
