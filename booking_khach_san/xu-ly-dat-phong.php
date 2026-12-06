<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/coupon-functions.php';
require_once __DIR__ . '/includes/mail-functions.php';
require_once __DIR__ . '/includes/data-classification-functions.php';
require_once __DIR__ . '/includes/data-scope-functions.php';
require_once __DIR__ . '/includes/hotel-management-functions.php';
require_once __DIR__ . '/includes/booking-ops-functions.php';
require_once __DIR__ . '/includes/deposit-policy-functions.php';
$db = (new Database())->getConnection();

// Chỉ chấp nhận POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'khach-san.php');
    exit;
}

if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    exit;
}

// ── Nhận & validate POST ─────────────────────────────────────────────────────
$hotelId       = (int)($_POST['hotel_id']       ?? 0);
$roomId        = (int)($_POST['room_id']        ?? 0);
$checkin       = trim($_POST['checkin']         ?? '');
$checkout      = trim($_POST['checkout']        ?? '');
$rawGuests     = isset($_POST['adults']) ? (int)$_POST['adults'] : (isset($_POST['guests']) ? (int)$_POST['guests'] : 0);
$rawChildren   = isset($_POST['children']) ? (int)$_POST['children'] : 0;
$rawRooms      = isset($_POST['rooms']) ? (int)$_POST['rooms'] : 0;
$guests        = max(1, $rawGuests);
$children      = max(0, $rawChildren);
$rooms         = max(1, $rawRooms);
$contactName   = trim($_POST['contact_name']    ?? '');
$contactEmail  = trim($_POST['contact_email']   ?? '');
$contactPhone  = trim($_POST['contact_phone']   ?? '');
$guestIdNumber = trim((string)($_POST['so_giay_to'] ?? ($_POST['guest_id_number'] ?? '')));
$guestNation   = trim((string)($_POST['quoc_tich'] ?? ($_POST['guest_nationality'] ?? 'Việt Nam')));
if ($guestNation === '') {
    $guestNation = 'Việt Nam';
}
$guestDobRaw   = trim((string)($_POST['ngay_sinh'] ?? ($_POST['guest_dob'] ?? '')));
$guestDob      = null;
if ($guestDobRaw !== '') {
    $dobObj = DateTime::createFromFormat('Y-m-d', $guestDobRaw);
    if ($dobObj && $dobObj->format('Y-m-d') === $guestDobRaw && $guestDobRaw <= boToday() && $guestDobRaw >= '1900-01-01') {
        $guestDob = $guestDobRaw;
    }
}
$specialReq       = trim((string)($_POST['special_request'] ?? ''));
// Chặn khách tự chèn thẻ hệ thống [LOYALTY_REDEEM:...] từ phía client
$specialReq       = trim((string)preg_replace('/\s*\|\s*\[LOYALTY_REDEEM:[^\]]*\]|\[LOYALTY_REDEEM:[^\]]*\]/i', '', $specialReq));
$useLoyaltyPoints = isset($_POST['use_loyalty_points']) && (string)$_POST['use_loyalty_points'] === '1';
$agreeTerms       = isset($_POST['agree_terms']);
$paymentMethod  = trim($_POST['payment_method']  ?? 'pay_at_hotel');
$couponCode     = trim((string)($_POST['coupon_code'] ?? ''));
$rawIdempKey    = trim((string)($_POST['idempotency_key'] ?? ''));
$idempotencyKey = ($rawIdempKey !== '' && preg_match('/^[A-Za-z0-9_\-\.]{8,64}$/', $rawIdempKey)) ? $rawIdempKey : null;

// Validate payment_method — Đặt cọc / thanh toán trực tuyến chỉ dùng VNPAY Sandbox 2.1.0, không hỗ trợ chuyển khoản thủ công
$validPayments = ['pay_at_hotel', 'vnpay_deposit', 'vnpay_full'];
if (!in_array($paymentMethod, $validPayments, true)) {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id'  => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => 'Đặt cọc và thanh toán trực tuyến chỉ sử dụng cổng VNPAY Sandbox 2.1.0, không hỗ trợ chuyển khoản ngân hàng thủ công.',
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}

$errors = [];
if ($hotelId  <= 0) $errors[] = 'Thiếu thông tin khách sạn.';
if ($roomId   <= 0) $errors[] = 'Thiếu thông tin loại phòng.';
if ($rawGuests < 1) $errors[] = 'Số lượng người lớn phải từ 1 trở lên.';
if ($rawChildren < 0) $errors[] = 'Số lượng trẻ em không hợp lệ.';
if ($rawRooms < 1)  $errors[] = 'Số lượng phòng phải từ 1 trở lên.';
$stayDateValidation = boValidateStayDateRange($checkin, $checkout, false);
if (!$stayDateValidation['valid']) {
    foreach ($stayDateValidation['errors'] as $dateErr) {
        $errors[] = $dateErr;
    }
}
if (empty($contactName))  $errors[] = 'Vui lòng nhập họ tên.';
if (empty($contactEmail) || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email không hợp lệ.';
if (empty($contactPhone)) $errors[] = 'Vui lòng nhập số điện thoại.';
if (!$agreeTerms)         $errors[] = 'Vui lòng đồng ý với điều khoản.';

if (!empty($errors)) {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id' => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => implode('|', $errors),
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}

// ── Kiểm tra dịch vụ đi kèm tại backend (không tin giá client) ─────────────────
$selectedServiceIds = isset($_POST['selected_services']) && is_array($_POST['selected_services'])
    ? $_POST['selected_services']
    : [];
$serviceQuantities  = isset($_POST['service_qty']) && is_array($_POST['service_qty'])
    ? $_POST['service_qty']
    : [];

$svcValidation = validateAndCalculateBookingServices(
    $db,
    $hotelId,
    $roomId,
    $guests + $children,
    $selectedServiceIds,
    $serviceQuantities,
    $checkout,
    $rooms
);
if (!$svcValidation['ok']) {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id'  => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => $svcValidation['message'],
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}
$validatedServices = $svcValidation['items'];
$tienDichVu        = (float)$svcValidation['services_subtotal'];
$hasExplicitLateCheckout = !empty($svcValidation['has_late_checkout']);
if (!$hasExplicitLateCheckout && !empty($validatedServices) && function_exists('boIsLateCheckoutService')) {
    foreach ($validatedServices as $svcItemCheck) {
        if (!empty($svcItemCheck['is_late_checkout']) || boIsLateCheckoutService((int)($svcItemCheck['ma_dich_vu'] ?? 0), (string)($svcItemCheck['ten_dich_vu'] ?? ''))) {
            $hasExplicitLateCheckout = true;
            break;
        }
    }
}

// ── Tính lại giá nhiều đêm từ MySQL GIA_PHONG ở server (không tin client) ───
$soNgay    = $stayDateValidation['nights'];
$priceCalc = calculateMultiNightRoomPrice($db, $roomId, $checkin, $checkout, $rooms);
if (!$priceCalc['ok']) {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id'  => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => $priceCalc['message'],
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}
$giaHienTai       = (float)$priceCalc['avg_nightly_price'];
$tienPhong        = (float)$priceCalc['room_total'];
$nightlyBreakdown = $priceCalc['nightly_breakdown'];
// [BC83.5] Tính thuế VAT & phí dịch vụ theo cấu hình của đối tác khách sạn (mặc định 10% nếu chưa cấu hình riêng)
$taxFeePct = 10.0;
$stHotelTax = $db->prepare("
    SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00) AS total_tax_pct
    FROM   KHACHSAN ks
    LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
    WHERE  ks.Ma_Khach_San = :hid
    LIMIT  1
");
$stHotelTax->execute([':hid' => $hotelId]);
$rawTaxPct = $stHotelTax->fetchColumn();
if ($rawTaxPct !== false && is_numeric($rawTaxPct)) {
    $taxFeePct = max(0.0, min(50.0, (float)$rawTaxPct));
}
$thuePhi          = round($tienPhong * ($taxFeePct / 100.0));
$tongTien         = $tienPhong + $tienDichVu + $thuePhi;

// ── Xác định trạng thái ban đầu (chỉ dùng VNPAY Sandbox 2.1.0 hoặc trả tại KS khi không yêu cầu cọc) ──
// Lưu ý: Không tự đánh dấu đã đặt cọc / đã thanh toán khi chưa có IPN VNPAY xác thực hợp lệ.
$tienCoc = 0;
$isVnpay = in_array($paymentMethod, ['vnpay_deposit', 'vnpay_full'], true);
switch ($paymentMethod) {
    case 'vnpay_deposit':
        $trangThaiDatPhong    = 'cho_xac_nhan';
        $trangThaiThanhToan   = 'chua_thanh_toan';
        $congThanhToan        = 'vnpay';
        $txTrangThai          = 'cho_thanh_toan';
        $noiDungTT            = 'Đặt cọc qua VNPAY Sandbox';
        $soTienTT             = 0;
        break;
    case 'vnpay_full':
        $trangThaiDatPhong    = 'cho_xac_nhan';
        $trangThaiThanhToan   = 'chua_thanh_toan';
        $congThanhToan        = 'vnpay';
        $txTrangThai          = 'cho_thanh_toan';
        $noiDungTT            = 'Thanh toán 100% qua VNPAY Sandbox';
        $soTienTT             = 0;
        break;
    default: // pay_at_hotel
        $trangThaiDatPhong    = 'cho_xac_nhan';
        $trangThaiThanhToan   = 'chua_thanh_toan';
        $congThanhToan        = 'cash';
        $txTrangThai          = 'cho_thanh_toan';
        $noiDungTT            = 'Thanh toán tại khách sạn khi nhận phòng';
        $soTienTT             = $tongTien;
        break;
}

// ── Kiểm tra khách sạn & phòng tồn tại + Chốt chặn đối tác xác minh (BC83.4) ──
$stmtKS = $db->prepare("SELECT Ma_Khach_San, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Khach_San = :hid AND Trang_Thai = 'active' LIMIT 1");
$stmtKS->execute([':hid' => $hotelId]);
$ksRow = $stmtKS->fetch(PDO::FETCH_ASSOC);
if (!$ksRow) {
    header('Location: ' . BASE_URL . 'khach-san.php');
    exit;
}

// [BC83.4] Nếu khách sạn không phải hồ sơ Demo ẩn (An_Danh_Muc_Chinh = 0), bắt buộc kiểm định đủ 5 tiêu chí READY_FOR_REAL_BOOKING
if ((int)$ksRow['An_Danh_Muc_Chinh'] === 0 && function_exists('assessHotelRealBookingReadiness')) {
    $readinessCheck = assessHotelRealBookingReadiness($db, $hotelId);
    if (empty($readinessCheck['ready'])) {
        $q = http_build_query([
            'hotel_id' => $hotelId, 'room_id'  => $roomId,
            'checkin'  => $checkin, 'checkout' => $checkout,
            'guests'   => $guests,  'children' => $children,
            'rooms'    => $rooms,
            'error'    => 'Khách sạn chưa hoàn tất xác minh hợp đồng đối tác hoặc chưa mở lịch giá/tồn phòng xác thực. Vui lòng sử dụng chức năng Gửi yêu cầu tư vấn.',
        ]);
        header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
        exit;
    }
}

$hotelDepositPolicy = getHotelDepositPolicy($db, $hotelId);
if ((int)$ksRow['An_Danh_Muc_Chinh'] === 0 && empty($hotelDepositPolicy['verified'])) {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id'  => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => 'Khách sạn chưa xác minh chính sách đặt cọc & thanh toán thương mại — hệ thống chưa mở đặt trực tiếp.',
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}

$polMode = (string)($hotelDepositPolicy['mode'] ?? 'unverified');
$policyPmError = '';
if ($polMode === 'no_deposit' && in_array($paymentMethod, ['deposit', 'vnpay_deposit'], true)) {
    $policyPmError = 'Khách sạn áp dụng chính sách Không yêu cầu đặt cọc — không thu tiền cọc trước.';
} elseif ($polMode === 'prepay_100' && !in_array($paymentMethod, ['vnpay_full', 'full_payment'], true)) {
    $policyPmError = 'Khách sạn áp dụng chính sách Thanh toán trước 100% — không hỗ trợ đặt cọc một phần hoặc trả sau.';
} elseif (in_array($polMode, ['deposit_percent', 'deposit_fixed'], true) && $paymentMethod === 'pay_at_hotel') {
    $policyPmError = 'Khách sạn yêu cầu đặt cọc giữ phòng theo chính sách đã xác minh.';
}
if ($policyPmError !== '') {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id'  => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => $policyPmError,
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}

$stmtLP = $db->prepare("SELECT * FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid AND Trang_Thai = 'active' LIMIT 1");
$stmtLP->execute([':rid' => $roomId, ':hid' => $hotelId]);
$roomRow = $stmtLP->fetch(PDO::FETCH_ASSOC);
if (!$roomRow) {
    header('Location: ' . BASE_URL . 'khach-san.php');
    exit;
}

// ── Kiểm tra lại sức chứa tại backend (ngăn người dùng sửa request vượt giới hạn) ──
$capCheck = checkRoomCapacity($roomRow, $guests, $rooms, $children);
if (!$capCheck['available']) {
    $q = http_build_query([
        'hotel_id' => $hotelId, 'room_id'  => $roomId,
        'checkin'  => $checkin, 'checkout' => $checkout,
        'guests'   => $guests,  'children' => $children,
        'rooms'    => $rooms,
        'error'    => $capCheck['message'],
    ]);
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
}

// ── Tạo mã đặt phòng ─────────────────────────────────────────────────────────
$maDatPhong = 'BK' . str_replace('-', '', boToday()) . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));

// User ID nếu đã đăng nhập (hỗ trợ cả khóa chuẩn UserId của auth.php và user_id cũ)
$userId = currentUserId() > 0 ? currentUserId() : (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

// [BC83.5] 1. Giải phóng tự động các đơn giữ chỗ đã quá hạn (nếu có) trước khi kiểm tra tồn phòng mới
releaseExpiredBookingHolds($db, $userId, 'checkout_sweep', 20);

// [BC83.5] 2. Chống gửi trùng bằng Idempotency Key lưu bền vững trên DATPHONG (UNIQUE INDEX uniq_datphong_idempotency)
// Cho phép 2 lần đặt phòng hợp lệ khác nhau (vì mỗi form sinh 1 idempotency_key khác nhau), nhưng chặn tuyệt đối việc gửi lại cùng 1 request
if ($idempotencyKey !== null) {
    $stIdemp = $db->prepare('SELECT Ma_Dat_Phong FROM DATPHONG WHERE Idempotency_Key = :ikey LIMIT 1');
    $stIdemp->execute([':ikey' => $idempotencyKey]);
    $existingByKey = (int)$stIdemp->fetchColumn();
    if ($existingByKey > 0) {
        header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $existingByKey . '&pm=' . urlencode($paymentMethod) . '&dup_prevented=1');
        exit;
    }
} elseif ($rawIdempKey === '') {
    // Fallback an toàn trong 15 giây nếu request không gửi kèm idempotency_key
    $stDupGuard = $db->prepare("
        SELECT dp.Ma_Dat_Phong
        FROM DATPHONG dp
        JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE dp.Ma_Khach_San = :hid
          AND dpp.Ma_Loai_Phong = :rid
          AND dp.Ngay_Nhan_Phong = :ci
          AND dp.Ngay_Tra_Phong = :co
          AND dp.So_Dien_Thoai_Lien_He = :phone
          AND dp.Trang_Thai_Dat_Phong <> 'da_huy'
          AND dp.Ngay_Tao >= (NOW() - INTERVAL 15 SECOND)
        ORDER BY dp.Ma_Dat_Phong DESC
        LIMIT 1
    ");
    $stDupGuard->execute([
        ':hid'   => $hotelId,
        ':rid'   => $roomId,
        ':ci'    => $checkin,
        ':co'    => $checkout,
        ':phone' => $contactPhone,
    ]);
    $existingRecentBookingId = (int)$stDupGuard->fetchColumn();
    if ($existingRecentBookingId > 0) {
        header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $existingRecentBookingId . '&pm=' . urlencode($paymentMethod) . '&dup_prevented=1');
        exit;
    }
}

// Kiểm tra siêu dữ liệu cột trước khi mở transaction (tránh truy vấn metadata giữa transaction)
$hasThuePhiCol = false;
$khachOCols    = [];
$khuyenMaiCols = [];
$maGiamGiaCols = [];
try {
    $stMeta = $db->query("
        SELECT TABLE_NAME, COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND LOWER(TABLE_NAME) IN ('datphong', 'khach_o', 'khuyenmai', 'ma_giam_gia')
    ");
    foreach ($stMeta->fetchAll(PDO::FETCH_ASSOC) as $mc) {
        $tbl = strtolower((string)($mc['TABLE_NAME'] ?? ''));
        $col = (string)($mc['COLUMN_NAME'] ?? '');
        if ($tbl === 'datphong' && strtolower($col) === 'thue_phi') {
            $hasThuePhiCol = true;
        } elseif ($tbl === 'khach_o' && $col !== '') {
            $khachOCols[strtolower($col)] = $col;
        } elseif ($tbl === 'khuyenmai' && $col !== '') {
            $khuyenMaiCols[strtolower($col)] = $col;
        } elseif ($tbl === 'ma_giam_gia' && $col !== '') {
            $maGiamGiaCols[strtolower($col)] = $col;
        }
    }
} catch (Throwable $metaErr) {
    $hasThuePhiCol = true;
    $khachOCols    = [
        'ma_dat_phong' => 'Ma_Dat_Phong',
        'ho_ten'       => 'Ho_Ten',
        'so_giay_to'   => 'So_Giay_To',
        'quoc_tich'    => 'Quoc_Tich',
        'ngay_sinh'    => 'Ngay_Sinh',
    ];
}

// ── Lưu database với transaction + khóa dòng PHONG_TON (chống race condition) ──
try {
    $db->beginTransaction();

    // Khóa bản ghi PHONG_TON (SELECT ... FOR UPDATE) và kiểm tra đủ phòng trên TẤT CẢ các đêm (BC165: bảo vệ 2 chiều #96)
    $availCheck = checkRoomAvailability($db, $roomId, $checkin, $checkout, $rooms, true, 0);
    if (!$availCheck['available']) {
        $db->rollBack();
        $availErrMsg = (($availCheck['reason'] ?? '') === 'late_checkout_turnover_reserved' && !empty($availCheck['message']))
            ? (string)$availCheck['message']
            : 'Không đủ phòng trống cho toàn bộ các đêm bạn chọn. Vui lòng thử lại.';
        $q = http_build_query([
            'hotel_id' => $hotelId, 'room_id'  => $roomId,
            'checkin'  => $checkin, 'checkout' => $checkout,
            'guests'   => $guests,  'children' => $children,
            'rooms'    => $rooms,
            'error'    => $availErrMsg,
        ]);
        header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
        exit;
    }

    // Trừ tồn phòng ngay trong transaction (atomic guard bảo vệ cả quỹ Trả phòng muộn #96)
    if (!decreaseInventory($db, $roomId, $checkin, $checkout, $rooms, 0)) {
        $db->rollBack();
        $q = http_build_query([
            'hotel_id' => $hotelId, 'room_id'  => $roomId,
            'checkin'  => $checkin, 'checkout' => $checkout,
            'guests'   => $guests,  'children' => $children,
            'rooms'    => $rooms,
            'error'    => 'Không đủ phòng trống (đã có khách khác đặt trước hoặc quỹ phòng đã cam kết trả phòng muộn 15:00). Vui lòng thử lại.',
        ]);
        header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
        exit;
    }

    // [BC164] Khóa hàng PHONG_TON ngày trả phòng (FOR UPDATE) & kiểm tra tổng suất quay vòng Trả phòng muộn #96 trong cùng transaction
    if ($hasExplicitLateCheckout && function_exists('boAssertLateCheckoutCapacityWithLock')) {
        $lateLockCheck = boAssertLateCheckoutCapacityWithLock($db, $roomId, $checkout, $rooms, 0);
        if (empty($lateLockCheck['ok'])) {
            $db->rollBack();
            $q = http_build_query([
                'hotel_id' => $hotelId, 'room_id'  => $roomId,
                'checkin'  => $checkin, 'checkout' => $checkout,
                'guests'   => $guests,  'children' => $children,
                'rooms'    => $rooms,
                'error'    => (string)($lateLockCheck['message'] ?? 'Không còn đủ phòng dự phòng cho dịch vụ Trả phòng muộn 15:00 vào ngày trả phòng đã chọn.'),
            ]);
            header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
            exit;
        }
    }

    // Kiểm tra & tiêu thụ mã giảm giá trong transaction (FOR UPDATE chống race condition)
    $couponRes = validateAndCalculateCoupon($db, $couponCode, $hotelId, $tienPhong, $tienDichVu, $thuePhi, true);
    if (empty($couponRes['ok'])) {
        $db->rollBack();
        $q = http_build_query([
            'hotel_id' => $hotelId, 'room_id'  => $roomId,
            'checkin'  => $checkin, 'checkout' => $checkout,
            'guests'   => $guests,  'children' => $children,
            'rooms'    => $rooms,
            'error'    => (string)($couponRes['message'] ?? 'Mã giảm giá không hợp lệ.'),
        ]);
        header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
        exit;
    }

    $maGiamGiaId   = null;
    $maCodeGiamGia = null;
    $soTienGiam    = 0.0;
    $grossBeforeAllDiscounts = round(max(0.0, $tienPhong + $tienDichVu + $thuePhi), 2);
    if (!empty($couponRes['applied'])) {
        $maGiamGiaId   = (int)$couponRes['coupon_id'];
        $maCodeGiamGia = (string)$couponRes['code'];
        $soTienGiam    = (float)$couponRes['discount'];
        if (!consumeCouponUsage($db, $maGiamGiaId)) {
            $db->rollBack();
            $q = http_build_query([
                'hotel_id' => $hotelId, 'room_id'  => $roomId,
                'checkin'  => $checkin, 'checkout' => $checkout,
                'guests'   => $guests,  'children' => $children,
                'rooms'    => $rooms,
                'error'    => 'Mã giảm giá vừa hết lượt sử dụng. Vui lòng thử lại.',
            ]);
            header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
            exit;
        }
    } else {
        // [BC172 Wave 4 — GATE 22] Chỉ tự động áp dụng chiến dịch công khai có cờ auto-apply khi khách KHÔNG nhập mã thủ công (không cộng dồn)
        $todayPromoTx = function_exists('boToday') ? boToday() : date('Y-m-d');
        $mgAutoColTx  = $maGiamGiaCols['tu_dong_ap_dung'] ?? ($maGiamGiaCols['auto_apply'] ?? null);
        if ($mgAutoColTx !== null) {
            $stAutoMgTx = $db->prepare("
                SELECT mg.Ma_Giam_Gia, mg.Code, mg.Loai_Giam, mg.Gia_Tri_Giam, mg.Gia_Tri_Don_Toi_Thieu
                FROM MA_GIAM_GIA mg
                LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
                WHERE mg.Trang_Thai = 'active'
                  AND mg.`{$mgAutoColTx}` = 1
                  AND (mg.Ma_Khach_San IS NULL OR mg.Ma_Khach_San = :hid)
                  AND (mg.So_Luong IS NULL OR mg.So_Luong <= 0 OR mg.So_Lan_Da_Dung < mg.So_Luong)
                  AND (mg.Ma_Khuyen_Mai IS NULL OR (km.Trang_Thai = 'active' AND km.Ngay_Bat_Dau <= :d1 AND km.Ngay_Ket_Thuc >= :d2))
                ORDER BY mg.Ma_Khach_San DESC, mg.Gia_Tri_Giam DESC
                FOR UPDATE
            ");
            $stAutoMgTx->execute([':hid' => $hotelId, ':d1' => $todayPromoTx, ':d2' => $todayPromoTx]);
            $bestAutoRow  = null;
            $bestAutoDisc = 0.0;
            foreach ($stAutoMgTx->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $minOrd = round(max(0.0, (float)($ar['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
                if ($grossBeforeAllDiscounts + 0.01 < $minOrd) continue;
                $loai = (string)($ar['Loai_Giam'] ?? 'phan_tram');
                $val  = max(0.0, (float)($ar['Gia_Tri_Giam'] ?? 0));
                $disc = ($loai === 'phan_tram')
                    ? round($grossBeforeAllDiscounts * (min(100.0, $val) / 100.0))
                    : round($val);
                $disc = round(min($grossBeforeAllDiscounts, max(0.0, $disc)), 2);
                if ($disc > $bestAutoDisc) {
                    $bestAutoDisc = $disc;
                    $bestAutoRow  = $ar;
                }
            }
            if ($bestAutoRow !== null && $bestAutoDisc > 0.0) {
                $candAutoId = (int)$bestAutoRow['Ma_Giam_Gia'];
                if (consumeCouponUsage($db, $candAutoId)) {
                    $maGiamGiaId   = $candAutoId;
                    $maCodeGiamGia = (string)$bestAutoRow['Code'];
                    $soTienGiam    = $bestAutoDisc;
                }
            }
        } elseif (isset($khuyenMaiCols['gia_tri_giam']) && (isset($khuyenMaiCols['loai_giam_gia']) || isset($khuyenMaiCols['loai_giam']))) {
            $kmTypeCol  = $khuyenMaiCols['loai_giam_gia'] ?? $khuyenMaiCols['loai_giam'];
            $kmValCol   = $khuyenMaiCols['gia_tri_giam'];
            $kmHotelCol = $khuyenMaiCols['ma_khach_san'] ?? null;
            $kmMinCol   = $khuyenMaiCols['gia_tri_don_toi_thieu'] ?? null;
            $whereHotel = $kmHotelCol !== null ? " AND (km.`{$kmHotelCol}` IS NULL OR km.`{$kmHotelCol}` = :hid)" : '';
            $selMin     = $kmMinCol !== null ? "COALESCE(km.`{$kmMinCol}`, 0) AS Gia_Tri_Don_Toi_Thieu" : "0 AS Gia_Tri_Don_Toi_Thieu";
            $stAutoKmTx = $db->prepare("
                SELECT km.Ma_Khuyen_Mai, km.`{$kmTypeCol}` AS Loai_Giam, km.`{$kmValCol}` AS Gia_Tri_Giam, {$selMin}
                FROM KHUYENMAI km
                WHERE km.Trang_Thai = 'active'
                  AND km.Ngay_Bat_Dau <= :d1
                  AND km.Ngay_Ket_Thuc >= :d2
                  AND km.`{$kmValCol}` > 0
                  {$whereHotel}
            ");
            $kmTxParams = [':d1' => $todayPromoTx, ':d2' => $todayPromoTx];
            if ($kmHotelCol !== null) $kmTxParams[':hid'] = $hotelId;
            $stAutoKmTx->execute($kmTxParams);
            $bestKmId   = 0;
            $bestKmDisc = 0.0;
            foreach ($stAutoKmTx->fetchAll(PDO::FETCH_ASSOC) as $kr) {
                $minOrd = round(max(0.0, (float)($kr['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
                if ($grossBeforeAllDiscounts + 0.01 < $minOrd) continue;
                $loai = strtolower((string)($kr['Loai_Giam'] ?? 'phan_tram'));
                $val  = max(0.0, (float)($kr['Gia_Tri_Giam'] ?? 0));
                $disc = in_array($loai, ['phan_tram', 'percent'], true)
                    ? round($grossBeforeAllDiscounts * (min(100.0, $val) / 100.0))
                    : round($val);
                $disc = round(min($grossBeforeAllDiscounts, max(0.0, $disc)), 2);
                if ($disc > $bestKmDisc) {
                    $bestKmDisc = $disc;
                    $bestKmId   = (int)$kr['Ma_Khuyen_Mai'];
                }
            }
            if ($bestKmId > 0 && $bestKmDisc > 0.0) {
                $maCodeGiamGia = 'KM' . $bestKmId;
                $soTienGiam    = $bestKmDisc;
            }
        }
    }

    // [BC172 Wave 4 — WR-BOOK-008/015] Đổi Điểm thưởng BookingOne hoàn toàn tại server (không tin bất kỳ mức giảm nào từ client)
    $loyaltyPointsUsed  = 0;
    $loyaltyDiscountVnd = 0.0;
    if ($useLoyaltyPoints && $userId !== null && $userId > 0) {
        // Khóa hàng NGUOIDUNG trong transaction chống dùng trùng điểm khi gửi đồng thời
        $stLockUser = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
        $stLockUser->execute([':uid' => $userId]);

        $earnedLoyaltyPts = 0;
        $stEarnTx = $db->prepare("
            SELECT dp.Ma_Dat_Phong, dp.Tong_Tien,
                   COALESCE(
                       (SELECT SUM(t.So_Tien) FROM THANHTOAN t
                        WHERE t.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t.Trang_Thai = 'thanh_cong'),
                       0
                   ) AS Tong_Thanh_Toan_TT,
                   COALESCE(
                       (SELECT SUM(h.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN h
                        WHERE h.Ma_Dat_Phong = dp.Ma_Dat_Phong AND h.Trang_Thai = 'da_hoan_tien'),
                       0
                   ) AS Tong_Da_Hoan
            FROM DATPHONG dp
            WHERE dp.Ma_Nguoi_Dung = :uid
              AND dp.Trang_Thai_Dat_Phong = 'da_tra_phong'
              AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan'
        ");
        $stEarnTx->execute([':uid' => $userId]);
        foreach ($stEarnTx->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $bookingTotal  = max(0.0, (float)($lr['Tong_Tien'] ?? 0));
            $ttPaid        = max(0.0, (float)($lr['Tong_Thanh_Toan_TT'] ?? 0));
            $refunded      = max(0.0, (float)($lr['Tong_Da_Hoan'] ?? 0));
            $effectivePaid = ($ttPaid > 0.0) ? min($bookingTotal, $ttPaid) : $bookingTotal;
            $netPaid       = max(0.0, $effectivePaid - $refunded);
            $earnedLoyaltyPts += (int)floor($netPaid / 10000.0);
        }

        $redeemedLoyaltyPts = 0;
        $stRedeemTx = $db->prepare("
            SELECT Yeu_Cau_Dac_Biet
            FROM DATPHONG
            WHERE Ma_Nguoi_Dung = :uid
              AND Trang_Thai_Dat_Phong <> 'da_huy'
              AND Yeu_Cau_Dac_Biet LIKE '%[LOYALTY_REDEEM:%'
        ");
        $stRedeemTx->execute([':uid' => $userId]);
        foreach ($stRedeemTx->fetchAll(PDO::FETCH_COLUMN) as $noteText) {
            if (is_string($noteText) && preg_match_all('/\[LOYALTY_REDEEM:(\d+)_PTS=\d+_VND\]/', $noteText, $mPts)) {
                foreach ($mPts[1] as $pVal) {
                    $redeemedLoyaltyPts += (int)$pVal;
                }
            }
        }

        $availLoyaltyPts       = max(0, $earnedLoyaltyPts - $redeemedLoyaltyPts);
        $loyaltyRoomCapVnd     = (int)floor(max(0.0, $tienPhong) * 0.10);
        $remainingAfterPromo   = round(max(0.0, $grossBeforeAllDiscounts - $soTienGiam), 2);
        $rawLoyaltyDiscountCap = min($availLoyaltyPts * 100, $loyaltyRoomCapVnd, (int)floor($remainingAfterPromo));
        $loyaltyPointsUsed     = max(0, (int)floor($rawLoyaltyDiscountCap / 100));
        $loyaltyDiscountVnd    = (float)($loyaltyPointsUsed * 100);

        if ($loyaltyPointsUsed > 0 && $loyaltyDiscountVnd > 0.0) {
            $soTienGiam = round($soTienGiam + $loyaltyDiscountVnd, 2);
            if ($maCodeGiamGia === null || $maCodeGiamGia === '') {
                $maCodeGiamGia = 'DIEM_THUONG';
            }
            $loyaltyNoteTag = '[LOYALTY_REDEEM:' . $loyaltyPointsUsed . '_PTS=' . (int)$loyaltyDiscountVnd . '_VND]';
            $specialReq     = ($specialReq !== '') ? ($specialReq . ' | ' . $loyaltyNoteTag) : $loyaltyNoteTag;
        }
    }

    // Tính toán tổng tiền, tiền cọc & số dư HOÀN TOÀN TẠI BACKEND (bỏ qua mọi tham số giá/cọc client gửi lên)
    $tongTien    = round(max(0.0, $grossBeforeAllDiscounts - $soTienGiam), 2);
    $depCalc     = calculateDepositAmountsForTotal($tongTien, $hotelDepositPolicy);
    $soTienCanCoc = (float)$depCalc['deposit_required'];
    $depShortLbl = $hotelDepositPolicy['mode_label'] ?? 'Đặt cọc';

    if ($tongTien <= 0.0) {
        // Đơn giảm giá 100% (0 đ): không chuyển sang VNPay, không ghi nhận giả khoản tiền đã thu vào THANHTOAN
        $isVnpay            = false;
        $tienCoc            = 0.0;
        $soTienCanCoc       = 0.0;
        $soTienTT           = 0.0;
        $trangThaiThanhToan = 'da_thanh_toan';
    } elseif ($paymentMethod === 'vnpay_deposit') {
        $tienCoc            = $soTienCanCoc;
        $soTienTT           = $tienCoc;
        $trangThaiThanhToan = 'chua_thanh_toan';
        $noiDungTT          = $depShortLbl . ' qua VNPAY Sandbox – ' . formatPrice($tienCoc);
    } elseif ($paymentMethod === 'vnpay_full') {
        $tienCoc            = 0.0;
        $soTienTT           = $tongTien;
        $trangThaiThanhToan = 'chua_thanh_toan';
        $noiDungTT          = 'Thanh toán 100% qua VNPAY Sandbox – ' . formatPrice($tongTien);
    } else {
        $tienCoc            = 0.0;
        $soTienTT           = $tongTien;
        $trangThaiThanhToan = 'chua_thanh_toan';
        $noiDungTT          = 'Không yêu cầu đặt cọc — Thanh toán tại khách sạn khi nhận phòng';
    }

    // 1. Insert DATPHONG (khóa snapshot giá, mã giảm giá, chính sách cọc, số tiền cần cọc & chính sách hoàn/hủy bất biến)
    $holdMinutes     = getBookingHoldMinutesForHotel($db, $hotelId);
    $collectTiming   = (string)($hotelDepositPolicy['collect_timing'] ?? 'immediate_hold');
    // Mọi đơn ở trạng thái cho_xac_nhan (kể cả no_deposit / pay_at_hotel) đều có thời hạn giữ chỗ chờ xác nhận/thanh toán, không giữ tồn vô thời hạn; sau khi khách sạn xác nhận (da_xac_nhan) cron sẽ không hủy.
    $nowBizDt        = new DateTimeImmutable('now', boBusinessTimezone());
    $holdExpiresAt   = $nowBizDt->modify('+' . max(1, (int)$holdMinutes) . ' minutes')->format('Y-m-d H:i:s');
    $depDeadlineAt   = ($soTienCanCoc > 0 && $collectTiming !== 'after_hotel_confirm')
        ? $nowBizDt->modify('+' . max(5, (int)$hotelDepositPolicy['payment_deadline_minutes']) . ' minutes')->format('Y-m-d H:i:s')
        : null;
    $cancelSnapJson  = json_encode([
        'free_cancel_allowed' => (bool)$hotelDepositPolicy['free_cancel_allowed'],
        'free_cancel_hours'   => (int)$hotelDepositPolicy['free_cancel_hours'],
        'late_refund_percent' => (float)$hotelDepositPolicy['late_refund_percent'],
        'summary'             => (string)$hotelDepositPolicy['cancel_summary'],
    ], JSON_UNESCAPED_UNICODE);

    // [BC164] Tự động gắn nhãn nguồn gốc dữ liệu chuẩn hóa (không bao giờ NULL; không tự gắn da_xac_minh thương mại)
    $effectiveGateway = $isVnpay ? 'vnpay' : 'cash';
    $effectiveMethod  = $isVnpay ? $paymentMethod : ($tongTien <= 0.0 ? 'free_coupon' : 'pay_at_hotel');
    $recordProvenance = boResolveNewRecordProvenance([
        'db'              => $db,
        'hotel_id'        => $hotelId,
        'payment_method'  => $effectiveMethod,
        'payment_gateway' => $effectiveGateway,
        'channel'         => 'checkout',
        'is_hidden_hotel' => ((int)($ksRow['An_Danh_Muc_Chinh'] ?? 0) === 1),
    ]);

    $dpCols = [
        'Ma_Don_Dat_Phong', 'Ma_Nguoi_Dung', 'Ma_Khach_San',
        'Ngay_Nhan_Phong', 'Ngay_Tra_Phong', 'So_Dem',
        'Tam_Tinh', 'Ma_Giam_Gia', 'Ma_Code_Giam_Gia', 'So_Tien_Giam',
    ];
    $dpVals = [
        ':ma_don', ':uid', ':hid',
        ':checkin', ':checkout', ':so_dem',
        ':tam_tinh', ':mgg_id', ':mgg_code', ':so_tien_giam',
    ];
    $dpParams = [
        ':ma_don'         => $maDatPhong,
        ':uid'            => $userId,
        ':hid'            => $hotelId,
        ':checkin'        => $checkin,
        ':checkout'       => $checkout,
        ':so_dem'         => $soNgay,
        ':tam_tinh'       => $tienPhong,
        ':mgg_id'         => $maGiamGiaId,
        ':mgg_code'       => $maCodeGiamGia,
        ':so_tien_giam'   => $soTienGiam,
    ];
    if ($hasThuePhiCol) {
        $dpCols[]               = 'Thue_Phi';
        $dpVals[]               = ':thue_phi';
        $dpParams[':thue_phi']  = $thuePhi;
    }
    $dpCols = array_merge($dpCols, [
        'Tong_Tien',
        'Chinh_Sach_Coc_Ap_Dung', 'Ty_Le_Coc_Ap_Dung', 'So_Tien_Can_Coc',
        'Thoi_Han_Thanh_Toan_Coc', 'Thoi_Diem_Thanh_Toan_Con_Lai', 'Snapshot_Chinh_Sach_Huy',
        'Trang_Thai_Dat_Phong', 'Trang_Thai_Thanh_Toan',
        'Ten_Nguoi_Lien_He', 'Email_Lien_He', 'So_Dien_Thoai_Lien_He',
        'Yeu_Cau_Dac_Biet', 'Ngay_Tao', 'Ngay_Cap_Nhat',
        'Thoi_Han_Giu_Cho', 'Idempotency_Key',
        'Nguon_Du_Lieu_Giao_Dich', 'Moi_Truong_Du_Lieu', 'Trang_Thai_Xac_Minh_Du_Lieu',
    ]);
    $dpVals = array_merge($dpVals, [
        ':tong_tien',
        ':cs_coc', ':ty_le_coc', ':tien_can_coc',
        ':han_tt_coc', ':td_tt_con_lai', ':snap_huy',
        ':tt_dp', ':tt_thanh_toan',
        ':ten', ':email', ':phone',
        ':special', 'NOW()', 'NOW()',
        ':hold_exp', ':idemp_key',
        ':data_source', ':data_env', ':data_verify',
    ]);
    $dpParams = array_merge($dpParams, [
        ':tong_tien'      => $tongTien,
        ':cs_coc'         => $polMode,
        ':ty_le_coc'      => $depCalc['deposit_percent_used'],
        ':tien_can_coc'   => $soTienCanCoc,
        ':han_tt_coc'     => $depDeadlineAt,
        ':td_tt_con_lai'  => (string)$hotelDepositPolicy['balance_timing'],
        ':snap_huy'       => $cancelSnapJson,
        ':tt_dp'          => $trangThaiDatPhong,
        ':tt_thanh_toan'  => $trangThaiThanhToan,
        ':ten'            => $contactName,
        ':email'          => $contactEmail,
        ':phone'          => $contactPhone,
        ':special'        => $specialReq,
        ':hold_exp'       => $holdExpiresAt,
        ':idemp_key'      => $idempotencyKey,
        ':data_source'    => $recordProvenance['Nguon_Du_Lieu_Giao_Dich'],
        ':data_env'       => $recordProvenance['Moi_Truong_Du_Lieu'],
        ':data_verify'    => $recordProvenance['Trang_Thai_Xac_Minh_Du_Lieu'],
    ]);

    $sqlDP = 'INSERT INTO DATPHONG (' . implode(', ', $dpCols) . ') VALUES (' . implode(', ', $dpVals) . ')';
    $stmtDP = $db->prepare($sqlDP);
    $stmtDP->execute($dpParams);
    $maDatPhongId = (int)$db->lastInsertId();

    logRoomHoldAudit(
        $db,
        $maDatPhongId,
        $hotelId,
        $roomId,
        $rooms,
        'hold_created',
        $holdExpiresAt,
        null,
        $trangThaiDatPhong,
        $userId,
        $userId ? 'customer' : 'guest',
        'Giữ chỗ tạo đơn mới ' . $maDatPhong . ' (Hết hạn: ' . $holdExpiresAt . ')'
    );

    // 2. Insert DATPHONG_PHONG
    $sqlDPP = "
        INSERT INTO DATPHONG_PHONG (
            Ma_Dat_Phong, Ma_Loai_Phong,
            So_Luong_Phong, So_Nguoi_Lon, So_Tre_Em,
            Gia_Moi_Dem, Thanh_Tien
        ) VALUES (
            :dp_id, :rid,
            :so_phong, :so_nguoi, :so_tre_em,
            :gia, :thanh_tien
        )
    ";
    $stmtDPP = $db->prepare($sqlDPP);
    $stmtDPP->execute([
        ':dp_id'      => $maDatPhongId,
        ':rid'        => $roomId,
        ':so_phong'   => $rooms,
        ':so_nguoi'   => $guests,
        ':so_tre_em'  => $children,
        ':gia'        => $giaHienTai,
        ':thanh_tien' => $tienPhong,
    ]);
    $maDatPhongPhongId = (int)$db->lastInsertId();

    // 2a. Lưu snapshot giá từng đêm vào DATPHONG_GIA_PHONG (bảo toàn giá đơn cũ)
    if (!empty($nightlyBreakdown) && $maDatPhongPhongId > 0) {
        $sqlDPGP = "
            INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem)
            VALUES (:dpp_id, :ngay, :gia)
        ";
        $stmtDPGP = $db->prepare($sqlDPGP);
        foreach ($nightlyBreakdown as $nb) {
            $stmtDPGP->execute([
                ':dpp_id' => $maDatPhongPhongId,
                ':ngay'   => $nb['ngay'],
                ':gia'    => $nb['gia_thuc_te'],
            ]);
        }
    }

    // 2b. Insert DATPHONG_DICHVU (trong cùng transaction)
    if (!empty($validatedServices)) {
        $sqlDPDV = "
            INSERT INTO DATPHONG_DICHVU (
                Ma_Dat_Phong, Ma_Dich_Vu, So_Luong, Don_Gia, Thanh_Tien, Ghi_Chu
            ) VALUES (
                :dp_id, :dv_id, :so_luong, :don_gia, :thanh_tien, :ghi_chu
            )
        ";
        $stmtDPDV = $db->prepare($sqlDPDV);
        foreach ($validatedServices as $svcItem) {
            $stmtDPDV->execute([
                ':dp_id'      => $maDatPhongId,
                ':dv_id'      => $svcItem['ma_dich_vu'],
                ':so_luong'   => $svcItem['so_luong'],
                ':don_gia'    => $svcItem['don_gia'],
                ':thanh_tien' => $svcItem['thanh_tien'],
                ':ghi_chu'    => $svcItem['ghi_chu'],
            ]);
        }
    }

    // 2c. [WR-BOOK-010] Lưu thông tin khách lưu trú chính vào KHACH_O (trong cùng transaction, đối chiếu cột phòng thủ)
    if ($maDatPhongId > 0 && isset($khachOCols['ma_dat_phong'], $khachOCols['ho_ten'])) {
        $koCols   = [$khachOCols['ma_dat_phong'], $khachOCols['ho_ten']];
        $koVals   = [':dp_id', ':ho_ten'];
        $koParams = [
            ':dp_id'  => $maDatPhongId,
            ':ho_ten' => mb_substr($contactName, 0, 100, 'UTF-8'),
        ];
        if (isset($khachOCols['so_giay_to'])) {
            $koCols[]                = $khachOCols['so_giay_to'];
            $koVals[]                = ':so_giay_to';
            $koParams[':so_giay_to'] = $guestIdNumber !== '' ? mb_substr($guestIdNumber, 0, 50, 'UTF-8') : null;
        }
        if (isset($khachOCols['quoc_tich'])) {
            $koCols[]               = $khachOCols['quoc_tich'];
            $koVals[]               = ':quoc_tich';
            $koParams[':quoc_tich'] = mb_substr($guestNation, 0, 100, 'UTF-8');
        }
        if (isset($khachOCols['ngay_sinh'])) {
            $koCols[]               = $khachOCols['ngay_sinh'];
            $koVals[]               = ':ngay_sinh';
            $koParams[':ngay_sinh'] = $guestDob;
        }
        $sqlKO = 'INSERT INTO KHACH_O (' . implode(', ', $koCols) . ') VALUES (' . implode(', ', $koVals) . ')';
        $stmtKO = $db->prepare($sqlKO);
        $stmtKO->execute($koParams);
    }

    // 3. Insert THANHTOAN (với VNPay, vnpay-create-payment.php sẽ tạo bản ghi kèm Ma_Giao_Dich vnp_TxnRef;
    //    đơn giảm 100% có Tong_Tien = 0 không tạo giao dịch 0 đồng)
    if (!$isVnpay && $soTienTT > 0.0) {
        $sqlTT = "
            INSERT INTO THANHTOAN (
                Ma_Dat_Phong, Cong_Thanh_Toan, So_Tien,
                Trang_Thai, Noi_Dung, Ngay_Thanh_Toan,
                Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
            ) VALUES (
                :dp_id, :cong, :so_tien,
                :tt, :noi_dung, NOW(), :data_source, :data_env, :data_verify
            )
        ";
        $stmtTT = $db->prepare($sqlTT);
        $stmtTT->execute([
            ':dp_id'       => $maDatPhongId,
            ':cong'        => $congThanhToan,
            ':so_tien'     => $soTienTT,
            ':tt'          => $txTrangThai,
            ':noi_dung'    => $noiDungTT,
            ':data_source' => $recordProvenance['Nguon_Du_Lieu_Giao_Dich'],
            ':data_env'    => $recordProvenance['Moi_Truong_Du_Lieu'],
            ':data_verify' => $recordProvenance['Trang_Thai_Xac_Minh_Du_Lieu'],
        ]);
    }

    $db->commit();
    $_SESSION['last_booking_id'] = $maDatPhongId;

    // [BC172B WR-BOOK-010 / SEC-P0-01] Cấp bằng chứng biên lai phiên (cho cả khách đăng nhập lẫn guest checkout)
    if (!isset($_SESSION['bo_recent_booking_ids']) || !is_array($_SESSION['bo_recent_booking_ids'])) {
        $_SESSION['bo_recent_booking_ids'] = [];
    }
    $_SESSION['bo_recent_booking_ids'][$maDatPhongId] = time();
    if (count($_SESSION['bo_recent_booking_ids']) > 25) {
        asort($_SESSION['bo_recent_booking_ids']);
        $_SESSION['bo_recent_booking_ids'] = array_slice($_SESSION['bo_recent_booking_ids'], -25, null, true);
    }

    // [BC172B SEC-P1-03] Sinh one-time checkout nonce phục vụ chuyển hướng tức thì sang vnpay-create-payment.php
    $vnpayCheckoutNonce = bin2hex(random_bytes(16));
    if (!isset($_SESSION['bo_vnpay_checkout_nonce']) || !is_array($_SESSION['bo_vnpay_checkout_nonce'])) {
        $_SESSION['bo_vnpay_checkout_nonce'] = [];
    }
    $_SESSION['bo_vnpay_checkout_nonce'][$maDatPhongId] = [
        'token'      => $vnpayCheckoutNonce,
        'expires_at' => time() + 600,
    ];
    if (count($_SESSION['bo_vnpay_checkout_nonce']) > 15) {
        $_SESSION['bo_vnpay_checkout_nonce'] = array_slice($_SESSION['bo_vnpay_checkout_nonce'], -15, null, true);
    }

    // [BC83.3] Khởi tạo / đồng bộ snapshot hoa hồng nền tảng HOA_HONG_DON cho đơn đặt phòng mới
    try {
        require_once __DIR__ . '/includes/commission-functions.php';
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $maDatPhongId);
        }
    } catch (Throwable $commErr) {
        // Không làm gián đoạn luồng đặt phòng
    }

    // Gửi email xác nhận ghi nhận đặt phòng SAU KHI transaction đã commit (lỗi SMTP không làm rollback đơn)
    try {
        sendBookingConfirmationEmail($db, $maDatPhongId, 'booking_created');
        if (function_exists('sendPartnerBookingNotificationEmail')) {
            sendPartnerBookingNotificationEmail($db, $maDatPhongId, 'booking_created');
        }
    } catch (Throwable $mailErr) {
        // Đã được ghi log trong EMAIL_LOG nếu cần
    }

    if ($isVnpay && (($hotelDepositPolicy['collect_timing'] ?? '') === 'immediate_hold' || (int)$ksRow['An_Danh_Muc_Chinh'] === 1)) {
        $vnpPayType = ($paymentMethod === 'vnpay_deposit') ? 'deposit' : 'full';
        header('Location: ' . BASE_URL . 'vnpay-create-payment.php?booking_id=' . $maDatPhongId . '&pay_type=' . $vnpPayType . '&checkout_nonce=' . urlencode($vnpayCheckoutNonce));
        exit;
    }

    // Redirect thành công
    header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $maDatPhongId
        . '&pm=' . urlencode($paymentMethod));
    exit;

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    // Hiển thị lỗi thân thiện
    $pageTitle = 'Lỗi đặt phòng';
    include 'includes/header.php';
    include 'includes/navbar.php';
    echo '<div style="min-height:60vh;display:flex;align-items:center;justify-content:center;background:#f6f8fb">';
    echo '<div style="background:#fff;padding:40px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:480px;text-align:center">';
    echo '<i class="fa-solid fa-circle-exclamation" style="font-size:40px;color:#ef4444;margin-bottom:16px;display:block"></i>';
    echo '<h2 style="margin-bottom:8px">Đặt phòng thất bại</h2>';
    echo '<p style="color:#64748b;margin-bottom:20px">Đã xảy ra lỗi khi lưu đặt phòng. Vui lòng thử lại.</p>';
    echo '<a href="javascript:history.back()" class="btn btn-primary"><i class="fa-solid fa-arrow-left"></i> Quay lại</a>';
    echo '</div></div>';
    include 'includes/footer.php';
    exit;
}
