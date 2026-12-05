<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/deposit-policy-functions.php';
$db = (new Database())->getConnection();

// ── Nhận & validate GET ───────────────────────────────────────────────────────
$hotelId     = (int)($_GET['hotel_id']  ?? 0);
$roomId      = (int)($_GET['room_id']   ?? 0);
$hasCiParam  = array_key_exists('checkin', $_GET);
$hasCoParam  = array_key_exists('checkout', $_GET);
$checkin     = trim((string)($_GET['checkin']  ?? ''));
$checkout    = trim((string)($_GET['checkout'] ?? ''));
// Mặc định động hôm nay -> ngày mai khi truy cập trực tiếp với hotel_id & room_id mà không truyền tham số ngày
if (!$hasCiParam && !$hasCoParam && $hotelId > 0 && $roomId > 0) {
    $defaultStay = boDefaultStayDates();
    $checkin     = $defaultStay['checkin'];
    $checkout    = $defaultStay['checkout'];
}
$rawGuests   = isset($_GET['adults']) ? (int)$_GET['adults'] : (isset($_GET['guests']) ? (int)$_GET['guests'] : 2);
$rawChildren = isset($_GET['children']) ? (int)$_GET['children'] : 0;
$rawRooms    = isset($_GET['rooms']) ? (int)$_GET['rooms'] : 1;
$guests      = max(1, $rawGuests);
$children    = max(0, $rawChildren);
$rooms       = max(1, $rawRooms);

$errors = [];
if ($hotelId  <= 0) $errors[] = 'Thiếu thông tin khách sạn.';
if ($roomId   <= 0) $errors[] = 'Thiếu thông tin loại phòng.';
if ($rawGuests < 1) $errors[] = 'Số lượng người lớn phải từ 1 trở lên.';
if ($rawChildren < 0) $errors[] = 'Số lượng trẻ em không hợp lệ.';
if ($rawRooms < 1)  $errors[] = 'Số lượng phòng phải từ 1 trở lên.';
$stayDateCheck = boValidateStayDateRange($checkin, $checkout, false);
if (!$stayDateCheck['valid']) {
    foreach ($stayDateCheck['errors'] as $dateErr) {
        $errors[] = $dateErr;
    }
}

// ── Lấy dữ liệu nếu validate OK ──────────────────────────────────────────────
$ks = $phong = $anhKS = $anhPhong = null;
$giaHienTai = 0;
$soNgay = 0;
$tienPhong = $thuePhi = $tongTien = 0;
$phongConTrong = null;
$warningPhong = '';

if (empty($errors)) {
    // Khách sạn
    $stmt = $db->prepare("
        SELECT k.*, tt.Ten_Tinh_Thanh
        FROM   KHACHSAN k
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE  k.Ma_Khach_San = :hid AND k.Trang_Thai = 'active'
        LIMIT  1
    ");
    $stmt->execute([':hid' => $hotelId]);
    $ks = $stmt->fetch();
    if (!$ks) $errors[] = 'Không tìm thấy khách sạn.';

    // Loại phòng
    $stmt2 = $db->prepare("
        SELECT * FROM LOAI_PHONG
        WHERE  Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid AND Trang_Thai = 'active'
        LIMIT  1
    ");
    $stmt2->execute([':rid' => $roomId, ':hid' => $hotelId]);
    $phong = $stmt2->fetch();
    if (!$phong) {
        $errors[] = 'Không tìm thấy loại phòng.';
    } else {
        // Kiểm tra sức chứa phòng theo số khách (người lớn, trẻ em) và số phòng yêu cầu
        $capCheck = checkRoomCapacity($phong, $guests, $rooms, $children);
        if (!$capCheck['available']) {
            $errors[] = $capCheck['message'];
        }
    }
}

if (empty($errors)) {
    // Ảnh khách sạn
    $stmtA = $db->prepare("
        SELECT Duong_Dan_Anh FROM ANH_KHACHSAN
        WHERE  Ma_Khach_San = :hid AND La_Anh_Chinh = 1
        ORDER  BY Thu_Tu_Hien_Thi LIMIT 1
    ");
    $stmtA->execute([':hid' => $hotelId]);
    $anhKS = $stmtA->fetchColumn();

    // Ảnh phòng
    $stmtAP = $db->prepare("
        SELECT Duong_Dan_Anh FROM ANH_LOAI_PHONG
        WHERE  Ma_Loai_Phong = :rid AND La_Anh_Chinh = 1
        ORDER  BY Thu_Tu_Hien_Thi LIMIT 1
    ");
    $stmtAP->execute([':rid' => $roomId]);
    $anhPhong = $stmtAP->fetchColumn();

    // Tính giá nhiều đêm theo lịch giá thực tế từng ngày (GIA_PHONG)
    $soNgay    = $stayDateCheck['nights'];
    $priceCalc = calculateMultiNightRoomPrice($db, $roomId, $checkin, $checkout, $rooms);
    $nightlyBreakdown = $priceCalc['nightly_breakdown'] ?? [];

    if ($priceCalc['ok']) {
        $giaHienTai = (float)$priceCalc['avg_nightly_price'];
        $tienPhong  = (float)$priceCalc['room_total'];
        // [BC83.5] Đọc tỷ lệ thuế VAT và phí dịch vụ từ hồ sơ đối tác DOITAC (mặc định 10% VAT + 0% phí dịch vụ)
        $taxFeePct  = 10.0;
        if (!empty($ks['Ma_Doi_Tac'])) {
            $stTax = $db->prepare('SELECT COALESCE(Ty_Le_Thue_VAT, 10.00) + COALESCE(Ty_Le_Phi_Dich_Vu, 0.00) FROM DOITAC WHERE Ma_Doi_Tac = :pid LIMIT 1');
            $stTax->execute([':pid' => (int)$ks['Ma_Doi_Tac']]);
            $rawPct = $stTax->fetchColumn();
            if ($rawPct !== false && is_numeric($rawPct)) {
                $taxFeePct = max(0.0, min(50.0, (float)$rawPct));
            }
        }
        $thuePhi    = round($tienPhong * ($taxFeePct / 100.0));
        $tongTien   = $tienPhong + $thuePhi;
    } else {
        $giaHienTai = 0;
        $tienPhong  = 0;
        $thuePhi    = 0;
        $tongTien   = 0;
        $warningPhong = $priceCalc['message'];
    }

    // Kiểm tra tồn phòng trên TẤT CẢ các đêm dùng inventory-functions (BC165: đã trừ quỹ Trả phòng muộn 15:00 #96)
    $availCheck = checkRoomAvailability($db, $roomId, $checkin, $checkout, $rooms);
    $hotelDepositPolicy = getHotelDepositPolicy($db, $hotelId);

    if (!$availCheck['available'] && $warningPhong === '') {
        if (($availCheck['reason'] ?? '') === 'missing_data') {
            $warningPhong = 'Loại phòng này chưa có dữ liệu tồn phòng (hoặc chưa mở bán) cho toàn bộ các đêm bạn chọn.';
        } elseif (($availCheck['reason'] ?? '') === 'late_checkout_turnover_reserved') {
            $warningPhong = (string)($availCheck['message']
                ?? ('Loại phòng này chỉ còn ' . (int)$availCheck['min_available'] . ' phòng khả dụng cho lượt nhận phòng 14:00 sau khi bảo vệ các suất Trả phòng muộn 15:00 (#96).'));
        } elseif ($availCheck['min_available'] === 0) {
            $warningPhong = 'Loại phòng này đã hết phòng trong khoảng ngày bạn chọn.';
        } else {
            $warningPhong = 'Loại phòng này chỉ còn ' . $availCheck['min_available']
                . ' phòng trống xuyên suốt các đêm, không đủ cho yêu cầu ' . $rooms . ' phòng của bạn.';
        }
    } elseif (empty($hotelDepositPolicy['verified']) && (int)($ks['An_Danh_Muc_Chinh'] ?? 0) === 0 && $warningPhong === '') {
        $warningPhong = 'Khách sạn này chưa xác minh chính sách đặt cọc & thanh toán thương mại — hệ thống chưa mở đặt và thanh toán trực tiếp.';
    } elseif (!empty($_GET['error'])) {
        $warningPhong = str_replace('|', ' ', trim($_GET['error']));
    }
} else {
    $hotelDepositPolicy = getHotelDepositPolicy($db, 0);
}

$bookableServices = empty($errors)
    ? getBookableServicesForRoom($db, $hotelId, $roomId, $guests + $children, $checkout, $rooms)
    : ['selectable' => [], 'included' => [], 'unavailable_for_dates' => []];
$aiSvcIds = [];
if (!empty($_GET['ai_svc'])) {
    foreach (explode(',', (string)$_GET['ai_svc']) as $rawAiSid) {
        $sid = (int)trim($rawAiSid);
        if ($sid > 0) $aiSvcIds[$sid] = true;
    }
}

// Thông tin user nếu đã đăng nhập (BC170 DEF-BC170-02: đồng bộ UserId/UserEmail/UserName + fallback NGUOIDUNG + tôn trọng $_POST)
$isLoggedIn   = isLoggedIn();
$defaultName  = $isLoggedIn ? trim((string)(currentUserName() ?: ($_SESSION['ho_ten'] ?? ''))) : '';
$defaultEmail = $isLoggedIn ? trim((string)(currentUserEmail() ?: ($_SESSION['email'] ?? ''))) : '';
$defaultPhone = $isLoggedIn ? trim((string)($_SESSION['so_dien_thoai'] ?? $_SESSION['UserPhone'] ?? '')) : '';

if ($isLoggedIn && ($defaultName === '' || $defaultEmail === '' || $defaultPhone === '')) {
    $uid = currentUserId();
    if ($uid > 0) {
        try {
            $stUser = $db->prepare('SELECT Ho_Ten, Email, So_Dien_Thoai FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
            $stUser->execute([':uid' => $uid]);
            $uRow = $stUser->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                if ($defaultName === '' && !empty($uRow['Ho_Ten'])) {
                    $defaultName = trim((string)$uRow['Ho_Ten']);
                }
                if ($defaultEmail === '' && !empty($uRow['Email'])) {
                    $defaultEmail = trim((string)$uRow['Email']);
                }
                if ($defaultPhone === '' && !empty($uRow['So_Dien_Thoai'])) {
                    $defaultPhone = trim((string)$uRow['So_Dien_Thoai']);
                }
            }
        } catch (Throwable $e) {
            // Không gián đoạn form nếu truy vấn hồ sơ phụ gặp lỗi
        }
    }
}

if (isset($_POST['contact_name']) && is_string($_POST['contact_name'])) {
    $defaultName = trim($_POST['contact_name']);
}
if (isset($_POST['contact_email']) && is_string($_POST['contact_email'])) {
    $defaultEmail = trim($_POST['contact_email']);
}
if (isset($_POST['contact_phone']) && is_string($_POST['contact_phone'])) {
    $defaultPhone = trim($_POST['contact_phone']);
}

$pageTitle = 'Đặt phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/css/booking-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/booking-tvlk.css') ?>">

<div class="booking-page">
<div class="booking-container">

<?php if (!empty($errors)): ?>
<!-- Lỗi validate -->
<div class="booking-error-card">
    <i class="fa-solid fa-circle-exclamation"></i>
    <div>
        <h3>Thông tin đặt phòng không hợp lệ</h3>
        <ul><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
    </div>
    <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">
        <i class="fa-solid fa-arrow-left"></i> Quay lại danh sách
    </a>
</div>
<?php else: ?>

<!-- Breadcrumb -->
<nav class="booking-breadcrumb">
    <a href="<?= BASE_URL ?>">Trang chủ</a>
    <i class="fa-solid fa-chevron-right fa-xs"></i>
    <a href="<?= BASE_URL ?>khach-san.php">Khách sạn</a>
    <i class="fa-solid fa-chevron-right fa-xs"></i>
    <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hotelId ?>"><?= e($ks['Ten_Khach_San']) ?></a>
    <i class="fa-solid fa-chevron-right fa-xs"></i>
    <span>Đặt phòng</span>
</nav>

<div class="tvb-stepper" aria-label="Tiến trình đặt phòng">
    <span class="tvb-step is-done"><span class="tvb-step__num"><i class="fa-solid fa-check fa-xs"></i></span> 1. Chọn phòng</span>
    <span class="tvb-step-sep"></span>
    <span class="tvb-step is-active"><span class="tvb-step__num">2</span> 2. Chi tiết &amp; Thanh toán</span>
    <span class="tvb-step-sep"></span>
    <span class="tvb-step"><span class="tvb-step__num">3</span> 3. Xác nhận</span>
</div>

<div class="booking-heading">
    <h1><i class="fa-solid fa-calendar-check"></i> Xác nhận đặt phòng</h1>
    <p>Vui lòng kiểm tra thông tin lưu trú, chính sách thanh toán và nhập thông tin liên hệ của bạn.</p>
</div>

<?php if ($warningPhong): ?>
<div class="booking-warning"<?= (!empty($availCheck['late_checkout_blocked'])) ? ' data-late-checkout-arrival-blocked="1" data-effective-available="' . (int)($availCheck['min_available'] ?? 0) . '" data-raw-available="' . (int)($availCheck['raw_min_available'] ?? 0) . '" data-late-checkout-reserved="' . (int)($availCheck['late_checkout_reserved_on_blocking_date'] ?? 0) . '"' : '' ?>>
    <i class="fa-solid fa-triangle-exclamation"></i> <?= e($warningPhong) ?>
</div>
<?php endif; ?>

<form method="POST" action="<?= BASE_URL ?>xu-ly-dat-phong.php" id="bookingForm" data-bo-booking-date-guard="1" data-bo-double-submit-guard="1">
<input type="hidden" name="csrf_token"      value="<?= e(generateCsrfToken()) ?>">
<input type="hidden" name="idempotency_key" value="<?= e('IDEMP_' . bin2hex(random_bytes(16))) ?>">
<!-- Hidden fields (không truyền tổng tiền / tiền cọc từ frontend; 100% tính tại backend) -->
<input type="hidden" name="hotel_id"       value="<?= $hotelId ?>">
<input type="hidden" name="room_id"        value="<?= $roomId ?>">
<input type="hidden" name="checkin"        value="<?= e($checkin) ?>">
<input type="hidden" name="checkout"       value="<?= e($checkout) ?>">
<input type="hidden" name="guests"         value="<?= $guests ?>">
<input type="hidden" name="children"       value="<?= $children ?>">
<input type="hidden" name="rooms"          value="<?= $rooms ?>">
<input type="hidden" name="nights"         value="<?= $soNgay ?>">

<div class="booking-layout">

    <!-- ── CỘT TRÁI ─────────────────────────────────────────────────────── -->
    <div class="booking-main">

        <!-- Card 1: Thông tin khách sạn -->
        <div class="booking-card">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-hotel"></i> Thông tin khách sạn
            </h2>
            <div class="booking-hotel-info">
                <img src="<?= imageUrlKhachSan($anhKS, $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'] ?? '') ?>"
                     alt="<?= e($ks['Ten_Khach_San']) ?>" class="booking-hotel-img">
                <div class="booking-hotel-detail">
                    <h3><?= e($ks['Ten_Khach_San']) ?></h3>
                    <div class="booking-stars">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                        <i class="fa-solid fa-star <?= $i <= (int)($ks['So_Sao'] ?? 0) ? 'star--on' : 'star--off' ?>"></i>
                        <?php endfor; ?>
                    </div>
                    <p class="booking-addr">
                        <i class="fa-solid fa-location-dot"></i>
                        <?= e($ks['Dia_Chi'] ?? '') ?>
                        <?php if (!empty($ks['Ten_Tinh_Thanh'])): ?>
                        · <?= e($ks['Ten_Tinh_Thanh']) ?>
                        <?php endif; ?>
                    </p>
                    <?php if (!empty($ks['Diem_Danh_Gia']) && $ks['Diem_Danh_Gia'] > 0): ?>
                    <span class="booking-rating-badge"><?= number_format((float)$ks['Diem_Danh_Gia'], 1) ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Card 2: Thông tin phòng -->
        <div class="booking-card">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-door-open"></i> Phòng đã chọn
            </h2>
            <div class="booking-room-info">
                <img src="<?= imageUrlPhong($anhPhong, $phong['Ten_Loai_Phong'] ?? '', '') ?>"
                     alt="<?= e($phong['Ten_Loai_Phong']) ?>" class="booking-room-img">
                <div class="booking-room-detail">
                    <h3><?= e($phong['Ten_Loai_Phong']) ?></h3>
                    <div class="booking-room-features">
                        <?php if (!empty($phong['Loai_Giuong'])): ?>
                        <span><i class="fa-solid fa-bed"></i> <?= e($phong['Loai_Giuong']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($phong['Dien_Tich_M2'])): ?>
                        <span><i class="fa-solid fa-expand"></i> <?= (int)$phong['Dien_Tich_M2'] ?>m²</span>
                        <?php endif; ?>
                        <?php if (!empty($phong['So_Nguoi_Lon_Toi_Da'])): ?>
                        <span><i class="fa-solid fa-user"></i> Tối đa <?= (int)$phong['So_Nguoi_Lon_Toi_Da'] ?> người</span>
                        <?php endif; ?>
                    </div>
                    <div class="booking-policies">
                        <span class="policy-tag policy-tag--blue"><?= e($hotelDepositPolicy['mode_label'] ?? 'Chính sách thanh toán theo KS') ?></span>
                        <span class="policy-tag policy-tag--green"><?= e($hotelDepositPolicy['cancel_summary'] ?? 'Chính sách hủy theo KS') ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Card 3: Thông tin liên hệ -->
        <div class="booking-card">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-user-pen"></i> Thông tin người liên hệ
            </h2>
            <?php if (!$isLoggedIn): ?>
            <div class="booking-login-hint">
                <i class="fa-solid fa-circle-info"></i>
                <span>
                    <a href="<?= BASE_URL ?>dang-nhap.php?redirect=<?= urlencode($_SERVER['REQUEST_URI']) ?>">Đăng nhập</a>
                    để quản lý đặt phòng dễ dàng hơn.
                </span>
            </div>
            <?php endif; ?>
            <div class="booking-form-grid">
                <div class="bf-field bf-field--full">
                    <label for="contact_name">Họ và tên <span class="req">*</span></label>
                    <input type="text" id="contact_name" name="contact_name"
                           value="<?= e($defaultName) ?>"
                           placeholder="Nguyễn Văn A" required>
                </div>
                <div class="bf-field">
                    <label for="contact_email">Email <span class="req">*</span></label>
                    <input type="email" id="contact_email" name="contact_email"
                           value="<?= e($defaultEmail) ?>"
                           placeholder="email@example.com" required>
                </div>
                <div class="bf-field">
                    <label for="contact_phone">Số điện thoại <span class="req">*</span></label>
                    <input type="tel" id="contact_phone" name="contact_phone"
                           value="<?= e($defaultPhone) ?>"
                           placeholder="0901234567" required>
                </div>
                <div class="bf-field bf-field--full">
                    <label for="special_request">Yêu cầu đặc biệt</label>
                    <textarea id="special_request" name="special_request"
                              rows="3"
                              placeholder="Ví dụ: phòng tầng cao, giường đôi, đến muộn..."></textarea>
                </div>
            </div>
        </div>

        <!-- Card 3b: Dịch vụ đi kèm -->
        <div class="booking-card" id="servicesCard">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm (tùy chọn)
            </h2>

            <?php if (!empty($bookableServices['included'])): ?>
            <div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:10px 12px;margin-bottom:12px">
                <div style="font-size:12.5px;font-weight:700;color:#5b21b6;margin-bottom:6px">
                    <i class="fa-solid fa-gift"></i> Đã bao gồm trong giá phòng (0 ₫)
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px">
                    <?php foreach ($bookableServices['included'] as $inc): ?>
                    <span style="background:#fff;border:1px solid #ddd6fe;color:#5b21b6;font-size:12px;padding:4px 10px;border-radius:16px;font-weight:600"<?= !empty($inc['policy_disclosure']) ? (' title="' . e((string)$inc['policy_disclosure']) . '"') : '' ?>>
                        <i class="fa-solid fa-check"></i> <?= e($inc['ten_dich_vu']) ?> (<?= e($inc['don_vi_tinh']) ?>)<?php if (!empty($inc['provenance_label'])): ?> · <small style="font-weight:500;color:#475569"><?= e((string)$inc['provenance_label']) ?></small><?php endif; ?>
                        <?php if (!empty($inc['is_late_checkout']) && ($inc['availability_status'] ?? '') === 'unavailable_for_dates'): ?>
                        · <small style="font-weight:700;color:#b45309">Hết phòng dự phòng ngày trả phòng</small>
                        <?php endif; ?>
                    </span>
                    <?php endforeach; ?>
                </div>
                <?php foreach ($bookableServices['included'] as $inc): if (!empty($inc['policy_disclosure'])):
                    $incLc = is_array($inc['late_checkout_availability'] ?? null) ? $inc['late_checkout_availability'] : null;
                    $incRem = $incLc !== null ? (int)($incLc['remaining_turnover_slots'] ?? 0) : null;
                    $incRaw = $incLc !== null ? (int)($incLc['available_turnover_rooms'] ?? 0) : null;
                    $incUsed = $incLc !== null ? (int)($incLc['existing_late_checkout_rooms'] ?? 0) : 0;
                    $incClean = $incLc !== null ? (string)($incLc['cleaning_buffer_disclosure'] ?? '') : '';
                ?>
                <div style="margin-top:6px;font-size:11.8px;color:#6d28d9;line-height:1.45" data-late-checkout-disclosure="1"<?= $incRem !== null ? (' data-remaining-turnover-slots="' . $incRem . '" data-existing-late-checkout-rooms="' . $incUsed . '"') : '' ?>>
                    <i class="fa-regular fa-clock"></i> <strong><?= e($inc['ten_dich_vu']) ?>:</strong> <?= e((string)$inc['policy_disclosure']) ?>
                    <?php if ($incLc !== null && !empty($incLc['available'])): ?>
                    <span style="display:block;color:#166534;font-weight:600;margin-top:2px">
                        Ngày trả phòng còn <?= $incRem ?>/<?= $incRaw ?> suất phòng dự phòng quay vòng<?= $incUsed > 0 ? (' (đã có ' . $incUsed . ' phòng giữ trả muộn 15:00)') : '' ?>.
                    </span>
                    <?php elseif (!empty($incLc['message']) && ($inc['availability_status'] ?? '') === 'unavailable_for_dates'): ?>
                    <span style="display:block;color:#b45309;font-weight:600;margin-top:2px"><?= e((string)$incLc['message']) ?></span>
                    <?php endif; ?>
                    <?php if ($incClean !== ''): ?>
                    <span style="display:block;color:#475569;font-size:11.2px;margin-top:2px"><?= e($incClean) ?>.</span>
                    <?php endif; ?>
                </div>
                <?php endif; endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($bookableServices['unavailable_for_dates'])): ?>
            <div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:10px;padding:10px 12px;margin-bottom:12px" data-late-checkout-unavailable="1">
                <div style="font-size:12.5px;font-weight:700;color:#9a3412;margin-bottom:4px">
                    <i class="fa-solid fa-clock-rotate-left"></i> Dịch vụ tạm không khả dụng cho ngày trả phòng đã chọn
                </div>
                <?php foreach ($bookableServices['unavailable_for_dates'] as $unavail):
                    $unLc = is_array($unavail['late_checkout_availability'] ?? null) ? $unavail['late_checkout_availability'] : [];
                    $unRem = (int)($unLc['remaining_turnover_slots'] ?? 0);
                    $unUsed = (int)($unLc['existing_late_checkout_rooms'] ?? 0);
                    $unClean = (string)($unLc['cleaning_buffer_disclosure'] ?? '');
                ?>
                <div style="font-size:12.2px;color:#7c2d12;line-height:1.5;margin-top:4px" data-remaining-turnover-slots="<?= $unRem ?>" data-existing-late-checkout-rooms="<?= $unUsed ?>">
                    <strong><?= e($unavail['ten_dich_vu']) ?></strong>
                    <span style="background:#ffedd5;border:1px solid #fdba74;color:#9a3412;font-size:10.5px;padding:1px 6px;border-radius:10px;margin-left:4px;font-weight:700">Hết suất phòng dự phòng (còn <?= $unRem ?> suất)</span>
                    <div><?= e((string)($unLc['message'] ?? 'Không đủ suất phòng dự phòng quay vòng ngày trả phòng.')) ?></div>
                    <?php if (!empty($unavail['policy_disclosure'])): ?>
                    <div style="color:#9a3412;font-size:11.5px;margin-top:2px"><i class="fa-solid fa-circle-info"></i> <?= e((string)$unavail['policy_disclosure']) ?></div>
                    <?php endif; ?>
                    <?php if ($unClean !== ''): ?>
                    <div style="color:#78350f;font-size:11.2px;margin-top:2px"><?= e($unClean) ?>.</div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (empty($bookableServices['selectable'])): ?>
            <p style="margin:0;color:#64748b;font-size:13.5px">
                <i class="fa-solid fa-circle-info"></i> Khách sạn hiện chưa cấu hình dịch vụ đi kèm chọn thêm cho loại phòng này.
            </p>
            <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:10px" id="bookableServicesList">
                <?php foreach ($bookableServices['selectable'] as $svc):
                    $sid = (int)$svc['ma_dich_vu'];
                    $isFree = !empty($svc['mien_phi']);
                    $unitPrice = (float)$svc['gia_thuc_te'];
                    $isAiSuggested = isset($aiSvcIds[$sid]);
                ?>
                <div class="booking-service-row" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;border:1.5px solid #e2e8f0;border-radius:10px;padding:10px 12px;background:#fff">
                    <label style="display:flex;align-items:flex-start;gap:10px;flex:1;min-width:220px;cursor:pointer;margin:0">
                        <input type="checkbox"
                               class="svc-checkbox"
                               name="selected_services[]"
                               value="<?= $sid ?>"
                               data-sid="<?= $sid ?>"
                               data-price="<?= $isFree ? 0 : $unitPrice ?>"
                               onchange="recalculateBookingTotal()"
                               style="margin-top:3px;width:16px;height:16px">
                        <div>
                            <div style="font-weight:700;color:#0f172a;font-size:13.5px">
                                <?= e($svc['ten_dich_vu']) ?>
                                <?php if ($isAiSuggested): ?>
                                <span style="background:#e0f2fe;color:#0369a1;font-size:11px;padding:2px 7px;border-radius:12px;margin-left:4px">Đề xuất phù hợp</span>
                                <?php endif; ?>
                                <?php if ($isFree): ?>
                                <span style="background:#dbeafe;color:#1e40af;font-size:11px;padding:2px 7px;border-radius:12px;margin-left:4px">Miễn phí</span>
                                <?php else: ?>
                                <span style="background:#fef3c7;color:#92400e;font-size:11px;padding:2px 7px;border-radius:12px;margin-left:4px">Thu phí</span>
                                <?php endif; ?>
                                <?php if (!empty($svc['provenance_label'])): ?>
                                <span style="background:<?= !empty($svc['is_internal_service']) ? '#f1f5f9' : '#dcfce7' ?>;color:<?= !empty($svc['is_internal_service']) ? '#334155' : '#166534' ?>;font-size:11px;padding:2px 7px;border-radius:12px;margin-left:4px"><?= e((string)$svc['provenance_label']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:12px;color:#64748b;margin-top:2px">
                                <?= $isFree ? '0 ₫' : formatPrice($unitPrice) ?> / <?= e($svc['don_vi_tinh']) ?>
                                <?php if (!empty($svc['mo_ta'])): ?> · <?= e($svc['mo_ta']) ?><?php endif; ?>
                            </div>
                            <?php if (!empty($svc['policy_disclosure'])):
                                $svcLc    = is_array($svc['late_checkout_availability'] ?? null) ? $svc['late_checkout_availability'] : null;
                                $svcRem   = $svcLc !== null ? (int)($svcLc['remaining_turnover_slots'] ?? ($svcLc['available_turnover_rooms'] ?? 0)) : null;
                                $svcRaw   = $svcLc !== null ? (int)($svcLc['available_turnover_rooms'] ?? 0) : null;
                                $svcUsed  = $svcLc !== null ? (int)($svcLc['existing_late_checkout_rooms'] ?? 0) : 0;
                                $svcClean = $svcLc !== null ? (string)($svcLc['cleaning_buffer_disclosure'] ?? '') : '';
                            ?>
                            <div style="font-size:11.5px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:4px 8px;margin-top:5px;line-height:1.45" data-late-checkout-disclosure="1"<?= $svcRem !== null ? (' data-remaining-turnover-slots="' . $svcRem . '" data-existing-late-checkout-rooms="' . $svcUsed . '"') : '' ?>>
                                <i class="fa-regular fa-clock"></i> <?= e((string)$svc['policy_disclosure']) ?>
                                <?php if ($svcLc !== null && !empty($svcLc['available'])): ?>
                                <span style="color:#166534;font-weight:600"> (Ngày trả phòng hiện còn <?= $svcRem ?>/<?= $svcRaw ?> suất phòng dự phòng quay vòng<?= $svcUsed > 0 ? ('; đã có ' . $svcUsed . ' phòng giữ trả muộn') : '' ?>)</span>
                                <?php endif; ?>
                                <?php if ($svcClean !== ''): ?>
                                <div style="color:#78350f;font-size:11px;margin-top:2px"><?= e($svcClean) ?>.</div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </label>
                    <div style="display:flex;align-items:center;gap:10px">
                        <div style="display:flex;align-items:center;gap:4px">
                            <span style="font-size:12px;color:#475569">SL:</span>
                            <input type="number"
                                   class="svc-qty-input"
                                   id="svc_qty_<?= $sid ?>"
                                   name="service_qty[<?= $sid ?>]"
                                   value="1" min="1" max="50"
                                   data-sid="<?= $sid ?>"
                                   onchange="recalculateBookingTotal()"
                                   oninput="recalculateBookingTotal()"
                                   style="width:58px;padding:4px 6px;border:1.5px solid #cbd5e1;border-radius:6px;font-size:13px;text-align:center">
                        </div>
                        <div style="min-width:95px;text-align:right;font-size:13px;font-weight:700;color:#0f172a" id="svc_sub_<?= $sid ?>">
                            <?= $isFree ? '0 ₫' : formatPrice($unitPrice) ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- Card 4: Phương thức thanh toán theo Chính sách Khách sạn đã xác minh (BC92) -->
        <?php
        $depCalc   = calculateDepositAmountsForTotal((float)$tongTien, $hotelDepositPolicy);
        $polMode   = (string)($hotelDepositPolicy['mode'] ?? 'unverified');
        $tienCoc   = (float)$depCalc['deposit_required'];
        $conLai    = (float)$depCalc['remaining_balance'];
        $depShort  = ($polMode === 'deposit_percent')
            ? ('Đặt cọc ' . rtrim(rtrim(number_format((float)$hotelDepositPolicy['deposit_percent'], 2, '.', ''), '0'), '.') . '%')
            : (($polMode === 'deposit_fixed') ? 'Đặt cọc cố định' : 'Đặt cọc');
        $allowPayAtHotel = ($polMode === 'no_deposit');
        $allowDeposit    = in_array($polMode, ['deposit_percent', 'deposit_fixed'], true);
        $allowFullPay    = in_array($polMode, ['prepay_100', 'deposit_percent', 'deposit_fixed', 'no_deposit'], true) && ($hotelDepositPolicy['collect_timing'] !== 'at_checkin' || $polMode !== 'no_deposit');
        $defaultPm       = $allowPayAtHotel ? 'pay_at_hotel' : ($allowDeposit ? 'vnpay_deposit' : 'vnpay_full');
        ?>
        <div class="booking-card" id="paymentCard">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-credit-card"></i> Chính sách Đặt cọc &amp; Phương thức Thanh toán
            </h2>

            <div class="tvb-policy-banner">
                <div class="tvb-policy-row"><i class="fa-solid fa-shield-halved" style="color:#0284c7"></i><span><strong>Chính sách khách sạn áp dụng:</strong> <?= e($hotelDepositPolicy['mode_label']) ?> · <?= e($hotelDepositPolicy['collect_timing_label']) ?></span></div>
                <?php if ($allowDeposit || $polMode === 'prepay_100'): ?>
                <div class="tvb-policy-row"><i class="fa-regular fa-clock" style="color:#d97706"></i><span><strong>Thời hạn thanh toán cọc/trả trước:</strong> trong vòng <strong><?= (int)$hotelDepositPolicy['payment_deadline_minutes'] ?> phút</strong> · <strong>Phần còn lại:</strong> <?= e($hotelDepositPolicy['balance_timing_label']) ?></span></div>
                <?php endif; ?>
                <div class="tvb-policy-row"><i class="fa-solid fa-rotate-left" style="color:#16a34a"></i><span><strong>Chính sách hoàn / hủy:</strong> <?= e($hotelDepositPolicy['cancel_summary']) ?></span></div>
            </div>

            <div class="payment-options">

                <?php if ($allowPayAtHotel): ?>
                <!-- Option 1: Không yêu cầu đặt cọc — Thanh toán tại khách sạn -->
                <label class="payment-option" id="opt_pay_hotel">
                    <input type="radio" name="payment_method" value="pay_at_hotel" <?= $defaultPm === 'pay_at_hotel' ? 'checked' : '' ?>
                           onchange="updatePaymentUI(this.value)">
                    <div class="po-icon" style="background:#f0fdf4;color:#16a34a">
                        <i class="fa-solid fa-hotel"></i>
                    </div>
                    <div class="po-body">
                        <div class="po-title">Không yêu cầu đặt cọc — Thanh toán tại khách sạn</div>
                        <div class="po-desc">Giữ phòng với mức cọc 0 ₫. Thanh toán toàn bộ khi nhận phòng tại khách sạn.</div>
                    </div>
                    <div class="po-amount">
                        <span class="po-now">Cần cọc ngay: <strong>0 ₫</strong></span>
                        <span class="po-later">Còn lại tại KS: <strong><?= formatPrice($tongTien) ?></strong></span>
                    </div>
                </label>
                <?php endif; ?>

                <?php if ($allowDeposit): ?>
                <!-- Option 2: Đặt cọc trực tuyến duy nhất qua VNPAY Sandbox 2.1.0 -->
                <label class="payment-option" id="opt_vnpay_deposit">
                    <input type="radio" name="payment_method" value="vnpay_deposit" <?= $defaultPm === 'vnpay_deposit' ? 'checked' : '' ?>
                           onchange="updatePaymentUI(this.value)">
                    <div class="po-icon" style="background:#eef2ff;color:#1d4ed8">
                        <i class="fa-solid fa-building-columns"></i>
                    </div>
                    <div class="po-body">
                        <div class="po-title">Đặt cọc <?= formatPrice($tienCoc) ?> qua VNPAY <span class="po-badge po-badge--blue">VNPAY Sandbox 2.1.0</span></div>
                        <div class="po-desc"><?= e($depShort) ?> · <?= e($hotelDepositPolicy['collect_timing_label']) ?> · Phần còn lại: <?= e($hotelDepositPolicy['balance_timing_label']) ?>.</div>
                    </div>
                    <div class="po-amount">
                        <span class="po-now">Cần chuyển VNPAY: <strong style="color:#1d4ed8"><?= formatPrice($tienCoc) ?></strong></span>
                        <span class="po-later">Còn lại: <strong><?= formatPrice($conLai) ?></strong></span>
                    </div>
                </label>
                <?php endif; ?>

                <?php if ($allowFullPay): ?>
                <!-- Option 3: Thanh toán đủ 100% qua VNPAY Sandbox 2.1.0 -->
                <label class="payment-option" id="opt_vnpay_full">
                    <input type="radio" name="payment_method" value="vnpay_full" <?= $defaultPm === 'vnpay_full' ? 'checked' : '' ?>
                           onchange="updatePaymentUI(this.value)">
                    <div class="po-icon" style="background:#ecfeff;color:#0e7490">
                        <i class="fa-solid fa-credit-card"></i>
                    </div>
                    <div class="po-body">
                        <div class="po-title">Thanh toán <?= formatPrice($tongTien) ?> qua VNPAY <span class="po-badge po-badge--blue">VNPAY Sandbox 2.1.0</span></div>
                        <div class="po-desc"><?= e($hotelDepositPolicy['collect_timing_label']) ?> · Số tiền còn lại sau thanh toán: 0 ₫.</div>
                    </div>
                    <div class="po-amount">
                        <span class="po-now">Cần chuyển VNPAY: <strong style="color:#0e7490"><?= formatPrice($tongTien) ?></strong></span>
                        <span class="po-later" style="color:#16a34a"><i class="fa-solid fa-shield-halved fa-xs"></i> Xác thực IPN</span>
                    </div>
                </label>
                <?php endif; ?>

            </div><!-- /.payment-options -->

            <!-- Tóm tắt 4 chỉ tiêu bắt buộc: Tổng tiền, Tỷ lệ/Số tiền cọc, Tiền cần chuyển VNPAY, Số tiền còn lại & Thời hạn -->
            <div class="payment-summary-box" id="paymentSummaryBox">
                <div class="psb-row">
                    <span>Tổng tiền đặt phòng</span>
                    <span id="psbGrandTotal" style="font-weight:700"><?= formatPrice($tongTien) ?></span>
                </div>
                <div class="psb-row">
                    <span>Chính sách / Tỷ lệ cọc áp dụng</span>
                    <span id="psbDepositPolicyInfo" style="font-weight:600;color:#334155">
                        <?php if ($polMode === 'deposit_percent'): ?>
                            <?= e($depShort) ?> (<?= formatPrice($tienCoc) ?>)
                        <?php elseif ($polMode === 'deposit_fixed'): ?>
                            <?= e($depShort) ?> (<?= formatPrice($tienCoc) ?>)
                        <?php elseif ($polMode === 'prepay_100'): ?>
                            Thanh toán trước 100%
                        <?php else: ?>
                            Không yêu cầu đặt cọc (0 ₫)
                        <?php endif; ?>
                    </span>
                </div>
                <div class="psb-row psb-highlight" id="psbPayRow" style="display:flex">
                    <span id="psbPayLabel"><?= $defaultPm === 'pay_at_hotel' ? 'Số tiền cần chuyển qua VNPAY' : 'Tiền cần chuyển qua VNPAY' ?></span>
                    <span id="psbPayAmt" style="color:#1d4ed8;font-weight:700"><?= formatPrice($defaultPm === 'pay_at_hotel' ? 0 : ($defaultPm === 'vnpay_deposit' ? $tienCoc : $tongTien)) ?></span>
                </div>
                <div class="psb-row" id="psbNowRow">
                    <span id="psbNowLabel">Số tiền còn lại (<?= e($hotelDepositPolicy['balance_timing_label']) ?>)</span>
                    <span id="psbNowAmt" style="font-weight:700;color:#ea580c"><?= formatPrice($defaultPm === 'pay_at_hotel' ? $tongTien : ($defaultPm === 'vnpay_deposit' ? $conLai : 0)) ?></span>
                </div>
                <div class="psb-row" style="font-size:12px;color:#475569">
                    <span>Thời hạn thanh toán</span>
                    <span>
                        <?php if ($allowDeposit || $polMode === 'prepay_100'): ?>
                            Hạn chuyển VNPAY trong vòng <?= (int)$hotelDepositPolicy['payment_deadline_minutes'] ?> phút · Phần còn lại: <?= e($hotelDepositPolicy['balance_timing_label']) ?>
                        <?php else: ?>
                            <?= e($hotelDepositPolicy['collect_timing_label']) ?>
                        <?php endif; ?>
                    </span>
                </div>
            </div>

        </div><!-- /#paymentCard -->

        <!-- Card 5: Điều khoản -->
        <div class="booking-card booking-card--terms">
            <label class="booking-terms-label">
                <input type="checkbox" name="agree_terms" value="1" required>
                <span>Tôi đồng ý với <a href="<?= BASE_URL ?>chinh-sach-huy.php" target="_blank">chính sách đặt phòng</a> và <a href="<?= BASE_URL ?>chinh-sach-huy.php" target="_blank">chính sách hủy</a> của khách sạn.</span>
            </label>
        </div>

    </div><!-- /.booking-main -->

    <!-- ── CỘT PHẢI: Tóm tắt ─────────────────────────────────────────────── -->
    <aside class="booking-sidebar">
        <div class="booking-summary-card" id="bookingSummary">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-receipt"></i> Tóm tắt đặt phòng
            </h2>

            <div class="bs-hotel-name"><?= e($ks['Ten_Khach_San']) ?></div>
            <div class="bs-room-name"><?= e($phong['Ten_Loai_Phong']) ?></div>

            <div class="bs-dates">
                <div class="bs-date-item">
                    <span class="bs-date-label">Nhận phòng</span>
                    <span class="bs-date-val"><?= e(boFormatVnDate($checkin)) ?></span>
                </div>
                <div class="bs-date-arrow"><i class="fa-solid fa-arrow-right"></i></div>
                <div class="bs-date-item">
                    <span class="bs-date-label">Trả phòng</span>
                    <span class="bs-date-val"><?= e(boFormatVnDate($checkout)) ?></span>
                </div>
            </div>

            <div class="bs-meta">
                <span><i class="fa-solid fa-moon"></i> <?= $soNgay ?> đêm</span>
                <span><i class="fa-solid fa-user"></i> <?= $guests ?> khách</span>
                <span><i class="fa-solid fa-door-closed"></i> <?= $rooms ?> phòng</span>
            </div>

            <div class="bs-price-rows">
                <?php if (!empty($nightlyBreakdown)): ?>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:8px 10px;margin-bottom:8px;font-size:12px">
                    <div style="font-weight:700;color:#334155;margin-bottom:4px">Chi tiết giá từng đêm (<?= $rooms ?> phòng):</div>
                    <?php foreach ($nightlyBreakdown as $nb): ?>
                    <div style="display:flex;justify-content:space-between;gap:6px;padding:2px 0;color:#475569">
                        <span>
                            <?= e(boFormatVnDate((string)$nb['ngay'])) ?>
                            (<?= $nb['loai_ngay'] === 'cuoi_tuan' ? 'Cuối tuần' : 'Ngày thường' ?><?= $nb['co_khuyen_mai'] ? ' · KM' : '' ?>)
                        </span>
                        <strong><?= formatPrice($nb['gia_thuc_te'] * $rooms) ?></strong>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <div class="bs-price-row">
                    <span>Tiền phòng (<?= $soNgay ?> đêm × <?= $rooms ?> phòng)</span>
                    <span><?= formatPrice($tienPhong) ?></span>
                </div>
                <div class="bs-price-row" id="bsServiceRow">
                    <span>Dịch vụ đi kèm</span>
                    <span id="bsServiceAmt">0 ₫</span>
                </div>
                <div class="bs-price-row">
                    <span>Thuế &amp; phí (10%)</span>
                    <span><?= formatPrice($thuePhi) ?></span>
                </div>
                <div class="bs-price-row" id="bsDiscountRow" style="display:none;color:#16a34a;font-weight:600">
                    <span>Giảm giá (<span id="bsCouponLabel"></span>)</span>
                    <span id="bsDiscountAmt">-0 ₫</span>
                </div>
            </div>

            <!-- Ô nhập mã giảm giá -->
            <div style="margin:12px 0;padding:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px">
                <label for="couponCodeInput" style="display:block;font-size:12.5px;font-weight:600;color:#334155;margin-bottom:6px">
                    <i class="fa-solid fa-ticket" style="color:#0284c7"></i> Mã giảm giá (nếu có)
                </label>
                <div style="display:flex;gap:6px">
                    <input type="text" name="coupon_code" id="couponCodeInput" placeholder="Nhập mã giảm giá"
                           style="flex:1;min-width:0;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;text-transform:uppercase">
                    <button type="button" id="btnCheckCoupon"
                            style="padding:8px 12px;border:none;border-radius:8px;background:#0284c7;color:#fff;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap">
                        Áp dụng
                    </button>
                </div>
                <div id="couponMsg" style="margin-top:6px;font-size:12px;display:none"></div>
            </div>

            <div class="bs-total-row">
                <span>Tổng cộng</span>
                <span class="bs-total-amount" id="bsTotalAmt"><?= formatPrice($tongTien) ?></span>
            </div>

            <div class="tvb-pay-split" id="bsPaySplitBox">
                <div class="tvb-pay-split__row">
                    <span id="bsPayNowLabel"><?= $defaultPm === 'pay_at_hotel' ? 'Thanh toán ngay (cọc)' : 'Cần thanh toán ngay' ?></span>
                    <strong id="bsPayNowAmt" style="color:#1d4ed8"><?= formatPrice($defaultPm === 'pay_at_hotel' ? 0 : ($defaultPm === 'vnpay_deposit' ? $tienCoc : $tongTien)) ?></strong>
                </div>
                <div class="tvb-pay-split__row">
                    <span id="bsPayLaterLabel">Còn lại (<?= e($hotelDepositPolicy['balance_timing_label']) ?>)</span>
                    <strong id="bsPayLaterAmt" style="color:#ea580c"><?= formatPrice($defaultPm === 'pay_at_hotel' ? $tongTien : ($defaultPm === 'vnpay_deposit' ? $conLai : 0)) ?></strong>
                </div>
            </div>

            <button type="submit" class="booking-submit-btn" id="mainBookingSubmitBtn"
                    <?= $warningPhong ? 'disabled' : '' ?>>
                <?php if ($defaultPm === 'vnpay_deposit'): ?>
                <i class="fa-solid fa-building-columns"></i> Đặt cọc <?= formatPrice($tienCoc) ?> qua VNPAY
                <?php elseif ($defaultPm === 'vnpay_full'): ?>
                <i class="fa-solid fa-credit-card"></i> Thanh toán <?= formatPrice($tongTien) ?> qua VNPAY
                <?php else: ?>
                <i class="fa-solid fa-check-circle"></i> Xác nhận đặt phòng
                <?php endif; ?>
            </button>

            <div class="bs-secure">
                <i class="fa-solid fa-shield-halved"></i>
                Thông tin của bạn được bảo mật
            </div>
        </div>
    </aside>

</div><!-- /.booking-layout -->
</form>

<?php endif; ?>
</div><!-- /.booking-container -->
</div><!-- /.booking-page -->

<script>
var BASE_ROOM_PLUS_TAX = <?= ($tienPhong + $thuePhi) ?? 0 ?>;
var CURRENT_DISCOUNT = 0;
var TONG_TIEN = <?= $tongTien ?? 0 ?>;
var TIEN_COC  = <?= $tienCoc  ?? 0 ?>;
var CON_LAI   = <?= $conLai   ?? 0 ?>;
var DEP_POLICY_MODE  = <?= json_encode($polMode ?? 'unverified') ?>;
var DEP_POLICY_PCT   = <?= json_encode((float)($hotelDepositPolicy['deposit_percent'] ?? 0)) ?>;
var DEP_POLICY_FIXED = <?= json_encode((float)($hotelDepositPolicy['deposit_fixed'] ?? 0)) ?>;
var DEP_SHORT_LABEL  = <?= json_encode($depShort ?? 'Đặt cọc', JSON_UNESCAPED_UNICODE) ?>;
var BAL_TIMING_LABEL = <?= json_encode((string)($hotelDepositPolicy['balance_timing_label'] ?? 'Tại khách sạn'), JSON_UNESCAPED_UNICODE) ?>;

function fmtVND(n) { return Math.round(n).toLocaleString('vi-VN') + ' ₫'; }

function computePreviewDeposit(total) {
    if (total <= 0 || DEP_POLICY_MODE === 'no_deposit' || DEP_POLICY_MODE === 'unverified') return 0;
    if (DEP_POLICY_MODE === 'deposit_percent') return Math.min(total, Math.round(total * (DEP_POLICY_PCT / 100.0)));
    if (DEP_POLICY_MODE === 'deposit_fixed') return Math.min(total, Math.round(DEP_POLICY_FIXED));
    return Math.round(total);
}

function recalculateBookingTotal() {
    var svcSubtotal = 0;
    document.querySelectorAll('.svc-checkbox').forEach(function(cb) {
        var sid = cb.getAttribute('data-sid');
        var unitPrice = parseFloat(cb.getAttribute('data-price') || '0');
        var qtyInput = document.getElementById('svc_qty_' + sid);
        var qty = qtyInput ? Math.max(1, Math.min(50, parseInt(qtyInput.value || '1', 10) || 1)) : 1;
        if (qtyInput) qtyInput.value = qty;
        var line = unitPrice * qty;
        var subEl = document.getElementById('svc_sub_' + sid);
        if (subEl) subEl.textContent = fmtVND(line);
        if (cb.checked) {
            svcSubtotal += line;
        }
    });

    TONG_TIEN = Math.max(0, BASE_ROOM_PLUS_TAX + svcSubtotal - CURRENT_DISCOUNT);
    TIEN_COC  = computePreviewDeposit(TONG_TIEN);
    CON_LAI   = Math.max(0, TONG_TIEN - TIEN_COC);

    var bsSvcAmt = document.getElementById('bsServiceAmt');
    if (bsSvcAmt) bsSvcAmt.textContent = fmtVND(svcSubtotal);
    var bsDiscRow = document.getElementById('bsDiscountRow');
    var bsDiscAmt = document.getElementById('bsDiscountAmt');
    if (bsDiscRow && bsDiscAmt) {
        if (CURRENT_DISCOUNT > 0) {
            bsDiscRow.style.display = 'flex';
            bsDiscAmt.textContent = '-' + fmtVND(CURRENT_DISCOUNT);
        } else {
            bsDiscRow.style.display = 'none';
        }
    }
    var bsTotalAmt = document.getElementById('bsTotalAmt');
    if (bsTotalAmt) bsTotalAmt.textContent = fmtVND(TONG_TIEN);

    var paySummaryTotal = document.getElementById('psbGrandTotal');
    if (paySummaryTotal) paySummaryTotal.textContent = fmtVND(TONG_TIEN);
    var psbDepInfo = document.getElementById('psbDepositPolicyInfo');
    if (psbDepInfo && (DEP_POLICY_MODE === 'deposit_percent' || DEP_POLICY_MODE === 'deposit_fixed')) {
        psbDepInfo.textContent = DEP_SHORT_LABEL + ' (' + fmtVND(TIEN_COC) + ')';
    }

    var optPayHotelLater = document.querySelector('#opt_pay_hotel .po-later strong');
    if (optPayHotelLater) optPayHotelLater.textContent = fmtVND(TONG_TIEN);
    var optVnpDepNow = document.querySelector('#opt_vnpay_deposit .po-now strong');
    if (optVnpDepNow) optVnpDepNow.textContent = fmtVND(TIEN_COC);
    var optVnpDepLater = document.querySelector('#opt_vnpay_deposit .po-later strong');
    if (optVnpDepLater) optVnpDepLater.textContent = fmtVND(CON_LAI);
    var optVnpFullNow = document.querySelector('#opt_vnpay_full .po-now strong');
    if (optVnpFullNow) optVnpFullNow.textContent = fmtVND(TONG_TIEN);

    var checkedMethod = document.querySelector('input[name="payment_method"]:checked');
    updatePaymentUI(checkedMethod ? checkedMethod.value : 'pay_at_hotel');
}

function updatePaymentUI(method) {
    var nowLabel = document.getElementById('psbNowLabel');
    var nowAmt   = document.getElementById('psbNowAmt');
    var payRow   = document.getElementById('psbPayRow');
    var payLabel = document.getElementById('psbPayLabel');
    var payAmt   = document.getElementById('psbPayAmt');
    var submitBtn = document.querySelector('.booking-submit-btn');
    if (!nowLabel || !nowAmt || !payRow) return;

    // Highlight option được chọn
    document.querySelectorAll('.payment-option').forEach(function(el) {
        el.classList.remove('payment-option--active');
    });
    var checked = document.querySelector('input[name="payment_method"]:checked');
    if (checked) checked.closest('.payment-option').classList.add('payment-option--active');

    function fmt(n) { return n.toLocaleString('vi-VN') + ' ₫'; }

    var bsNowAmt   = document.getElementById('bsPayNowAmt');
    var bsLaterAmt = document.getElementById('bsPayLaterAmt');

    if (method === 'pay_at_hotel') {
        nowLabel.textContent = 'Số tiền còn lại (' + BAL_TIMING_LABEL + ')';
        nowAmt.textContent   = fmt(TONG_TIEN);
        payRow.style.display = 'flex';
        payLabel.textContent = 'Số tiền cần chuyển qua VNPAY';
        payAmt.textContent   = '0 ₫';
        payAmt.style.color   = '#16a34a';
        if (bsNowAmt)   bsNowAmt.textContent   = '0 ₫';
        if (bsLaterAmt) bsLaterAmt.textContent = fmt(TONG_TIEN);
        if (submitBtn) submitBtn.innerHTML = '<i class="fa-solid fa-check-circle"></i> Xác nhận đặt phòng (0 ₫ cọc)';
    } else if (method === 'vnpay_deposit') {
        nowLabel.textContent = 'Số tiền còn lại (' + BAL_TIMING_LABEL + ')';
        nowAmt.textContent   = fmt(CON_LAI);
        payRow.style.display = 'flex';
        payLabel.textContent = 'Tiền cần chuyển qua VNPAY (' + DEP_SHORT_LABEL + ')';
        payAmt.textContent   = fmt(TIEN_COC);
        payAmt.style.color   = '#1d4ed8';
        if (bsNowAmt)   bsNowAmt.textContent   = fmt(TIEN_COC);
        if (bsLaterAmt) bsLaterAmt.textContent = fmt(CON_LAI);
        if (submitBtn) submitBtn.innerHTML = '<i class="fa-solid fa-building-columns"></i> Đặt cọc ' + fmt(TIEN_COC) + ' qua VNPAY';
    } else if (method === 'vnpay_full') {
        nowLabel.textContent = 'Số tiền còn lại sau thanh toán';
        nowAmt.textContent   = '0 ₫';
        payRow.style.display = 'flex';
        payLabel.textContent = 'Tiền cần chuyển qua VNPAY (100%)';
        payAmt.textContent   = fmt(TONG_TIEN);
        payAmt.style.color   = '#0e7490';
        if (bsNowAmt)   bsNowAmt.textContent   = fmt(TONG_TIEN);
        if (bsLaterAmt) bsLaterAmt.textContent = '0 ₫';
        if (submitBtn) submitBtn.innerHTML = '<i class="fa-solid fa-credit-card"></i> Thanh toán ' + fmt(TONG_TIEN) + ' qua VNPAY';
    }
}

// Khởi tạo khi load
function applyCouponCheck() {
    var codeInput = document.getElementById('couponCodeInput');
    var msgEl     = document.getElementById('couponMsg');
    var lblEl     = document.getElementById('bsCouponLabel');
    if (!codeInput || !msgEl) return;
    var code = codeInput.value.trim();
    if (!code) {
        CURRENT_DISCOUNT = 0;
        if (lblEl) lblEl.textContent = '';
        msgEl.style.display = 'none';
        recalculateBookingTotal();
        return;
    }

    var form = document.getElementById('bookingForm');
    var fd   = new FormData(form);
    fd.set('code', code);

    fetch('<?= BASE_URL ?>api-kiem-tra-ma-giam-gia.php', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            msgEl.style.display = 'block';
            if (data && data.ok && data.applied) {
                CURRENT_DISCOUNT = parseFloat(data.discount || 0) || 0;
                if (lblEl) lblEl.textContent = data.code || code.toUpperCase();
                msgEl.style.color = '#16a34a';
                msgEl.textContent = data.message || 'Áp dụng mã thành công.';
            } else {
                CURRENT_DISCOUNT = 0;
                if (lblEl) lblEl.textContent = '';
                msgEl.style.color = '#dc2626';
                msgEl.textContent = (data && data.message) ? data.message : 'Mã giảm giá không hợp lệ.';
            }
            recalculateBookingTotal();
        })
        .catch(function() {
            CURRENT_DISCOUNT = 0;
            msgEl.style.display = 'block';
            msgEl.style.color = '#dc2626';
            msgEl.textContent = 'Không thể kiểm tra mã giảm giá lúc này.';
            recalculateBookingTotal();
        });
}

document.addEventListener('DOMContentLoaded', function() {
    recalculateBookingTotal();
    // Highlight mặc định
    var first = document.querySelector('.payment-option input[type="radio"]:checked');
    if (first) first.closest('.payment-option').classList.add('payment-option--active');

    var btnCheck = document.getElementById('btnCheckCoupon');
    if (btnCheck) btnCheck.addEventListener('click', applyCouponCheck);
    document.querySelectorAll('.svc-checkbox, .svc-qty-input').forEach(function(el) {
        el.addEventListener('change', function() {
            var codeInput = document.getElementById('couponCodeInput');
            if (codeInput && codeInput.value.trim() !== '') {
                applyCouponCheck();
            }
        });
    });
});
</script>

<script src="<?= asset('assets/js/booking.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/booking.js') ?>"></script>
<?php include 'includes/footer.php'; ?>
