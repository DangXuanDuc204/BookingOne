<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/capacity-fit-functions.php';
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
require_once __DIR__ . '/includes/multiroom-booking-functions.php';
if (is_file(__DIR__ . '/includes/loyalty-functions.php')) {
    require_once __DIR__ . '/includes/loyalty-functions.php';
}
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

// [BC174 WR-NFR-002] Chống spam giữ chỗ tồn kho / tạo đơn hàng loạt (20 đơn / 10 phút theo user|IP)
if (function_exists('boRateLimitCheck')) {
    $rlUid = function_exists('currentUserId') ? (int)currentUserId() : 0;
    $rlIp  = function_exists('boGetClientIp') ? boGetClientIp() : '0.0.0.0';
    $rlKey = ($rlUid > 0 ? ('u:' . $rlUid) : ('ip:' . $rlIp)) . '|' . $rlIp;
    $rlRes = boRateLimitCheck('booking_submit', $rlKey, 20, 600, true);
    if (empty($rlRes['allowed'])) {
        $retryAfter = max(1, (int)($rlRes['retry_after'] ?? 60));
        if (function_exists('boLogSecurityAudit')) {
            $rlRole = function_exists('currentUserRole') ? (string)currentUserRole() : null;
            boLogSecurityAudit(
                $db,
                'booking_submit_rate_limited',
                'warning',
                $rlUid > 0 ? $rlUid : null,
                $rlRole,
                'Rate limit exceeded on POST xu-ly-dat-phong.php (retry_after=' . $retryAfter . 's)'
            );
        }
        if (!headers_sent()) {
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
        }
        $acceptHdr = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (strpos($acceptHdr, 'application/json') !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'          => false,
                'code'        => 'rate_limited',
                'retry_after' => $retryAfter,
                'message'     => 'Bạn thao tác đặt phòng quá nhanh. Vui lòng thử lại sau ' . $retryAfter . ' giây.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $pageTitle = 'Quá nhiều yêu cầu đặt phòng';
        include 'includes/header.php';
        include 'includes/navbar.php';
        echo '<div style="min-height:60vh;display:flex;align-items:center;justify-content:center;background:#f6f8fb;padding:24px">';
        echo '<div style="background:#fff;padding:36px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:480px;text-align:center">';
        echo '<i class="fa-solid fa-gauge-high" style="font-size:40px;color:#f59e0b;margin-bottom:16px;display:block"></i>';
        echo '<h2 style="margin-bottom:8px">Thao tác quá nhanh (429)</h2>';
        echo '<p style="color:#64748b;margin-bottom:20px">Bạn đã gửi quá nhiều yêu cầu đặt phòng trong thời gian ngắn. Vui lòng đợi ' . (int)$retryAfter . ' giây rồi thử lại.</p>';
        echo '<button type="button" class="btn btn-primary" data-action="history-back" data-fallback-url="' . e(BASE_URL . 'khach-san.php') . '"><i class="fa-solid fa-arrow-left"></i> Quay lại</button>';
        echo '</div></div>';
        include 'includes/footer.php';
        exit;
    }
}

// ── Nhận & validate POST (hỗ trợ cả đơn 1 loại phòng cũ room_id+rooms VÀ nhiều loại phòng items[rt]=qty / cartJson) ──
$hotelId       = (int)($_POST['hotel_id']       ?? 0);
$roomItems     = boParseBookingRoomItems($_POST);
$roomId        = !empty($roomItems) ? (int)array_key_first($roomItems) : (int)($_POST['room_id'] ?? 0);
$checkin       = trim((string)($_POST['checkin']  ?? ''));
$checkout      = trim((string)($_POST['checkout'] ?? ''));
$rawGuests     = isset($_POST['adults']) ? (int)$_POST['adults'] : (isset($_POST['guests']) ? (int)$_POST['guests'] : 0);
$rawChildren   = isset($_POST['children']) ? (int)$_POST['children'] : 0;
$rawRooms      = !empty($roomItems) ? array_sum($roomItems) : (isset($_POST['rooms']) ? (int)$_POST['rooms'] : 0);
$guests        = max(1, $rawGuests);
$children      = max(0, $rawChildren);
$rooms         = max(1, $rawRooms);
$contactName   = trim((string)($_POST['contact_name']  ?? ''));
$contactEmail  = trim((string)($_POST['contact_email'] ?? ''));
$contactPhone  = trim((string)($_POST['contact_phone'] ?? ''));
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

// [WR-BOOK-010] Parse danh sách khách lưu trú (guests_list[]) để ghi đầy đủ vào KHACH_O
$stayGuestsPayload = [];
if (isset($_POST['guests_list']) && is_array($_POST['guests_list'])) {
    foreach ($_POST['guests_list'] as $gRow) {
        if (!is_array($gRow)) continue;
        $gName = trim((string)($gRow['ho_ten'] ?? ''));
        if ($gName === '') continue;
        $gIdNo = trim((string)($gRow['so_giay_to'] ?? ''));
        $gNat  = trim((string)($gRow['quoc_tich'] ?? 'Việt Nam'));
        if ($gNat === '') $gNat = 'Việt Nam';
        $gDobRaw = trim((string)($gRow['ngay_sinh'] ?? ''));
        $gDob = null;
        if ($gDobRaw !== '') {
            $dObj = DateTime::createFromFormat('Y-m-d', $gDobRaw);
            if ($dObj && $dObj->format('Y-m-d') === $gDobRaw && $gDobRaw <= boToday() && $gDobRaw >= '1900-01-01') {
                $gDob = $gDobRaw;
            }
        }
        $stayGuestsPayload[] = [
            'ho_ten'     => mb_substr($gName, 0, 100, 'UTF-8'),
            'so_giay_to' => $gIdNo !== '' ? mb_substr($gIdNo, 0, 50, 'UTF-8') : null,
            'quoc_tich'  => mb_substr($gNat, 0, 100, 'UTF-8'),
            'ngay_sinh'  => $gDob,
        ];
        if (count($stayGuestsPayload) >= 20) break;
    }
}
if (empty($stayGuestsPayload) && $contactName !== '') {
    $stayGuestsPayload[] = [
        'ho_ten'     => mb_substr($contactName, 0, 100, 'UTF-8'),
        'so_giay_to' => $guestIdNumber !== '' ? mb_substr($guestIdNumber, 0, 50, 'UTF-8') : null,
        'quoc_tich'  => mb_substr($guestNation, 0, 100, 'UTF-8'),
        'ngay_sinh'  => $guestDob,
    ];
}

$specialReq       = trim((string)($_POST['special_request'] ?? ''));
// Chặn khách tự chèn thẻ hệ thống [LOYALTY_REDEEM:...], [GIƯỜNG PHỤ], [CẤU HÌNH GIƯỜNG] từ phía client
$specialReq       = trim((string)preg_replace('/\s*\|\s*\[(?:LOYALTY_REDEEM:[^\]]*|GIƯỜNG PHỤ|CẤU HÌNH GIƯỜNG)\]|\[(?:LOYALTY_REDEEM:[^\]]*|GIƯỜNG PHỤ|CẤU HÌNH GIƯỜNG)\]/iu', '', $specialReq));
$rawExtraBed      = isset($_POST['extra_bed']) && is_array($_POST['extra_bed']) ? $_POST['extra_bed'] : [];
$rawExtraBedQty   = isset($_POST['extra_bed_qty']) && is_array($_POST['extra_bed_qty']) ? $_POST['extra_bed_qty'] : [];
$rawBedPrefs      = isset($_POST['bed_pref']) && is_array($_POST['bed_pref']) ? $_POST['bed_pref'] : [];
$useLoyaltyPoints = isset($_POST['use_loyalty_points']) && (string)$_POST['use_loyalty_points'] === '1';
$agreeTerms       = isset($_POST['agree_terms']);
$paymentMethod  = trim((string)($_POST['payment_method']  ?? 'pay_at_hotel'));
$couponCode     = trim((string)($_POST['coupon_code'] ?? ''));
$rawIdempKey    = trim((string)($_POST['idempotency_key'] ?? ''));
$idempotencyKey = ($rawIdempKey !== '' && preg_match('/^[A-Za-z0-9_\-\.]{8,64}$/', $rawIdempKey)) ? $rawIdempKey : null;

$redirectWithError = static function (string $errMsg) use ($hotelId, $roomItems, $checkin, $checkout, $guests, $children): void {
    $q = http_build_query(boBuildBookingQueryParams(
        $hotelId,
        $roomItems,
        $checkin,
        $checkout,
        $guests,
        $children,
        ['error' => $errMsg]
    ));
    header('Location: ' . BASE_URL . 'dat-phong.php?' . $q);
    exit;
};

// Validate payment_method — Đặt cọc / thanh toán trực tuyến chỉ dùng VNPAY Sandbox 2.1.0, không hỗ trợ chuyển khoản thủ công
$validPayments = ['pay_at_hotel', 'vnpay_deposit', 'vnpay_full'];
if (!in_array($paymentMethod, $validPayments, true)) {
    $redirectWithError('Đặt cọc và thanh toán trực tuyến hiện hỗ trợ qua cổng VNPAY, không hỗ trợ chuyển khoản thủ công.');
}

$errors = [];
if ($hotelId <= 0) $errors[] = 'Thiếu thông tin khách sạn.';
if (empty($roomItems)) $errors[] = 'Thiếu thông tin loại phòng.';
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
    $redirectWithError(implode('|', $errors));
}

// ── [WR-BOOK-002 + BC178 Layer 6] Bắt buộc VERIFIED_FIT (chặn CONDITIONAL_FIT / UNKNOWN_CAPACITY / NOT_FIT) & tính lại giá từ live MariaDB ──
$soNgay    = (int)$stayDateValidation['nights'];
$multiEval = boValidateAndPriceMultiRoomItems($db, $hotelId, $roomItems, $checkin, $checkout, $guests, $children, $rawExtraBed, $rawExtraBedQty);
if (
    empty($multiEval['capacity_ok'])
    || ($multiEval['capacity_fit_state'] ?? '') !== BO_CAP_VERIFIED_FIT
    || empty($multiEval['allow_instant_booking'])
    || empty($multiEval['extra_bed_ok'])
    || empty($multiEval['pricing_ok'])
) {
    $redirectWithError((string)($multiEval['message'] ?? 'Thông tin phòng, sức chứa chưa xác thực hoặc bảng giá không hợp lệ.'));
}
$roomLines     = (array)$multiEval['lines'];
$rooms         = (int)$multiEval['total_rooms'];
if (function_exists('boVerifyAllocatedLinesConservation')) {
    $conservationServerCheck = boVerifyAllocatedLinesConservation($roomLines, $guests, $children);
    if (empty($conservationServerCheck['ok'])) {
        $redirectWithError((string)($conservationServerCheck['message'] ?? 'Phân bổ khách theo từng phòng không hợp lệ (mỗi phòng cần ít nhất 1 người lớn đi kèm và bảo toàn đủ số trẻ em).'));
    }
}
$roomId        = (int)($roomLines[0]['ma_loai_phong'] ?? $roomId);
$tienPhong     = (float)$multiEval['room_subtotal'];
$tienGiuongPhu = round(max(0.0, (float)($multiEval['extra_bed_subtotal'] ?? 0.0)), 2);
$tamTinhLuuTru = round($tienPhong + $tienGiuongPhu, 2);
$taxFeePct     = (float)$multiEval['tax_fee_pct'];
$thuePhi       = (float)$multiEval['tax_fee_amount'];

// [BC176] Xác thực lựa chọn cấu hình giường linh hoạt & ghi chú giường phụ hoàn toàn từ dữ liệu server
$bedPrefEval = boParseAndValidateBedPreferences($roomLines, $rawBedPrefs);
$bedPrefNote = trim((string)($bedPrefEval['note_summary'] ?? ''));
if ($bedPrefNote !== '') {
    $specialReq = ($specialReq !== '') ? ($specialReq . ' | ' . $bedPrefNote) : $bedPrefNote;
}
$extraBedNote = trim((string)($multiEval['extra_bed_note'] ?? ''));
if ($extraBedNote !== '') {
    $specialReq = ($specialReq !== '') ? ($specialReq . ' | ' . $extraBedNote) : $extraBedNote;
}

// ── Kiểm tra dịch vụ đi kèm tại backend cho 1 hoặc nhiều loại phòng (không tin giá client) ──
$selectedServiceIds = isset($_POST['selected_services']) && is_array($_POST['selected_services'])
    ? $_POST['selected_services']
    : [];
$serviceQuantities  = isset($_POST['service_qty']) && is_array($_POST['service_qty'])
    ? $_POST['service_qty']
    : [];

$svcValidation = validateAndCalculateBookingServicesMulti(
    $db,
    $hotelId,
    $roomItems,
    $soNgay,
    $guests + $children,
    $selectedServiceIds,
    $serviceQuantities,
    $checkout
);
if (empty($svcValidation['ok'])) {
    $redirectWithError((string)($svcValidation['message'] ?? 'Dịch vụ đi kèm không hợp lệ.'));
}
$validatedServices       = (array)$svcValidation['items'];
$tienDichVu              = (float)$svcValidation['services_subtotal'];
$hasExplicitLateCheckout = !empty($svcValidation['has_late_checkout']);
$lateCheckoutTargetRooms = (array)($svcValidation['late_checkout_target_rooms'] ?? []);
if (!$hasExplicitLateCheckout && !empty($validatedServices) && function_exists('boIsLateCheckoutService')) {
    foreach ($validatedServices as $svcItemCheck) {
        if (!empty($svcItemCheck['is_late_checkout']) || boIsLateCheckoutService((int)($svcItemCheck['ma_dich_vu'] ?? 0), (string)($svcItemCheck['ten_dich_vu'] ?? ''))) {
            $hasExplicitLateCheckout = true;
            break;
        }
    }
}

$tongTien = round($tamTinhLuuTru + $tienDichVu + $thuePhi, 2);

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
        $noiDungTT            = 'Đặt cọc qua VNPAY';
        $soTienTT             = 0;
        break;
    case 'vnpay_full':
        $trangThaiDatPhong    = 'cho_xac_nhan';
        $trangThaiThanhToan   = 'chua_thanh_toan';
        $congThanhToan        = 'vnpay';
        $txTrangThai          = 'cho_thanh_toan';
        $noiDungTT            = 'Thanh toán 100% qua VNPAY';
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
        $redirectWithError('Khách sạn hiện chưa mở đặt phòng trực tuyến. Vui lòng sử dụng chức năng Gửi yêu cầu đặt phòng để được hỗ trợ.');
    }
}

$hotelDepositPolicy = getHotelDepositPolicy($db, $hotelId);
if ((int)$ksRow['An_Danh_Muc_Chinh'] === 0 && empty($hotelDepositPolicy['verified'])) {
    $redirectWithError('Khách sạn hiện chưa hỗ trợ đặt phòng trực tuyến. Vui lòng gửi yêu cầu đặt phòng để được hỗ trợ.');
}

$polMode = (string)($hotelDepositPolicy['mode'] ?? 'unverified');
$policyPmError = '';
if ($polMode === 'no_deposit' && in_array($paymentMethod, ['deposit', 'vnpay_deposit'], true)) {
    $policyPmError = 'Khách sạn áp dụng chính sách Không yêu cầu đặt cọc — không thu tiền cọc trước.';
} elseif ($polMode === 'prepay_100' && !in_array($paymentMethod, ['vnpay_full', 'full_payment'], true)) {
    $policyPmError = 'Khách sạn áp dụng chính sách Thanh toán trước 100% — không hỗ trợ đặt cọc một phần hoặc trả sau.';
} elseif (in_array($polMode, ['deposit_percent', 'deposit_fixed'], true) && $paymentMethod === 'pay_at_hotel') {
    $policyPmError = 'Khách sạn yêu cầu đặt cọc giữ phòng theo chính sách thanh toán hiện hành.';
}
if ($policyPmError !== '') {
    $redirectWithError($policyPmError);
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

// ── Lưu database với transaction + khóa dòng PHONG_TON theo thứ tự Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC (chống deadlock & race condition) ──
try {
    $db->beginTransaction();

    // [WR-BOOK-002] Bước 1: Khóa single-pass TOÀN BỘ dòng PHONG_TON của tất cả loại phòng (+ ngày checkout nếu đặt #96) theo thứ tự Ma_Loai_Phong ASC, Ngay_Luu_Tru ASC FOR UPDATE
    $sortedLockRes = boLockPhongTonRowsSorted($db, $roomItems, $checkin, $checkout, $hasExplicitLateCheckout);
    if (empty($sortedLockRes['ok'])) {
        $db->rollBack();
        $redirectWithError('Hệ thống đang kiểm tra phòng trống cho các đêm bạn chọn. Vui lòng thử lại sau giây lát.');
    }

    // Bước 2: Kiểm định ĐẦY ĐỦ tồn phòng & Trả phòng muộn #96 cho TẤT CẢ loại phòng TRƯỚC KHI trừ bất kỳ dòng nào
    foreach ($roomLines as $rLineCheck) {
        $lineRid = (int)$rLineCheck['ma_loai_phong'];
        $lineQty = (int)$rLineCheck['so_luong_phong'];
        $lineName = (string)$rLineCheck['ten_loai_phong'];

        $availCheck = checkRoomAvailability($db, $lineRid, $checkin, $checkout, $lineQty, true, 0);
        if (!$availCheck['available']) {
            $db->rollBack();
            $availErrMsg = (($availCheck['reason'] ?? '') === 'late_checkout_turnover_reserved' && !empty($availCheck['message']))
                ? ($lineName . ': ' . (string)$availCheck['message'])
                : ($lineName . ': không đủ phòng trống cho toàn bộ các đêm bạn chọn. Vui lòng thử lại.');
            $redirectWithError($availErrMsg);
        }

        if ($hasExplicitLateCheckout && isset($lateCheckoutTargetRooms[$lineRid]) && function_exists('boAssertLateCheckoutCapacityWithLock')) {
            $lateLockCheck = boAssertLateCheckoutCapacityWithLock($db, $lineRid, $checkout, $lineQty, 0);
            if (empty($lateLockCheck['ok'])) {
                $db->rollBack();
                $redirectWithError($lineName . ': ' . (string)($lateLockCheck['message'] ?? 'Không còn đủ phòng dự phòng cho dịch vụ Trả phòng muộn 15:00 vào ngày trả phòng đã chọn.'));
            }
        }
    }

    // Bước 3: Trừ tồn phòng nguyên tử theo đúng thứ tự Ma_Loai_Phong ASC
    foreach ($roomLines as $rLineDeduct) {
        $lineRid  = (int)$rLineDeduct['ma_loai_phong'];
        $lineQty  = (int)$rLineDeduct['so_luong_phong'];
        $lineName = (string)$rLineDeduct['ten_loai_phong'];
        if (!decreaseInventory($db, $lineRid, $checkin, $checkout, $lineQty, 0)) {
            $db->rollBack();
            $redirectWithError($lineName . ': không đủ phòng trống (đã có khách khác đặt trước hoặc quỹ phòng đã cam kết trả phòng muộn 15:00). Vui lòng thử lại.');
        }
    }

    // Bước 4: Kiểm tra & tiêu thụ mã giảm giá thủ công (hoặc khuyến mãi tự động WR-BOOK-007) trong transaction (FOR UPDATE chống race condition)
    $couponRes = boValidateCouponExtended($db, $couponCode, $hotelId, $tamTinhLuuTru, $tienDichVu, $thuePhi, $checkin, true);
    if (empty($couponRes['ok'])) {
        $db->rollBack();
        $redirectWithError((string)($couponRes['message'] ?? 'Mã giảm giá không hợp lệ.'));
    }

    $maGiamGiaId   = null;
    $maCodeGiamGia = null;
    $soTienGiam    = 0.0;
    $grossBeforeAllDiscounts = round(max(0.0, $tamTinhLuuTru + $tienDichVu + $thuePhi), 2);
    if (!empty($couponRes['applied'])) {
        $maGiamGiaId   = (int)$couponRes['coupon_id'];
        $maCodeGiamGia = (string)$couponRes['code'];
        $soTienGiam    = (float)$couponRes['discount'];
        if (!consumeCouponUsage($db, $maGiamGiaId)) {
            $db->rollBack();
            $redirectWithError('Mã giảm giá vừa hết lượt sử dụng. Vui lòng thử lại.');
        }
    } else {
        // [WR-BOOK-007] Tự động áp dụng khuyến mãi tốt nhất khi khách KHÔNG nhập mã thủ công (hỗ trợ cả MA_GIAM_GIA.Tu_Dong_Ap_Dung=1 & KHUYENMAI.Tu_Dong_Ap_Dung=1 theo check_in/booking_date)
        $autoPromoRes = boEvaluateAutoApplyPromotion($db, $hotelId, $grossBeforeAllDiscounts, $checkin, true);
        if ($autoPromoRes !== null && (float)($autoPromoRes['discount'] ?? 0) > 0.0) {
            if (($autoPromoRes['source'] ?? '') === 'ma_giam_gia_auto' && !empty($autoPromoRes['coupon_id'])) {
                $candAutoId = (int)$autoPromoRes['coupon_id'];
                if (consumeCouponUsage($db, $candAutoId)) {
                    $maGiamGiaId   = $candAutoId;
                    $maCodeGiamGia = (string)$autoPromoRes['code'];
                    $soTienGiam    = (float)$autoPromoRes['discount'];
                }
            } else {
                $maCodeGiamGia = (string)($autoPromoRes['code'] ?? 'KM_AUTO');
                $soTienGiam    = (float)$autoPromoRes['discount'];
            }
        }
    }

    // Bước 5: [WR-BOOK-008] Giảm giá theo hạng thành viên cấu hình trong CAU_HINH_HANG_THANH_VIEN (0 ₫ trừ khi Admin kích hoạt Kich_Hoat_Giam_Gia=1)
    $tierDiscountVnd = 0.0;
    if ($userId !== null && $userId > 0) {
        $baseAfterPromo = round(max(0.0, $grossBeforeAllDiscounts - $soTienGiam), 2);
        if (function_exists('boEvaluateTierDiscountForBooking')) {
            $tierEvalTx = boEvaluateTierDiscountForBooking($db, $userId, $baseAfterPromo);
            $tierDiscountVnd = round(min($baseAfterPromo, max(0.0, (float)($tierEvalTx['discount'] ?? $tierEvalTx['discount_amount'] ?? $tierEvalTx['discount_vnd'] ?? 0.0))), 2);
        } else {
            $tierEvalTx = boFallbackEvaluateTierDiscount($db, $userId, $baseAfterPromo);
            $tierDiscountVnd = round(min($baseAfterPromo, max(0.0, (float)($tierEvalTx['discount'] ?? 0.0))), 2);
        }
        if ($tierDiscountVnd > 0.0) {
            $soTienGiam = round($soTienGiam + $tierDiscountVnd, 2);
            if ($maCodeGiamGia === null || $maCodeGiamGia === '') {
                $maCodeGiamGia = 'TIER_' . strtoupper((string)($tierEvalTx['tier_code'] ?? 'MEMBER'));
            }
        }
    }

    // Bước 6: [WR-BOOK-015] Đổi Điểm thưởng BookingOne hoàn toàn tại server (khóa NGUOIDUNG FOR UPDATE, đồng bộ sổ cái LICH_SU_DIEM_THUONG sau khi tạo DATPHONG)
    $loyaltyPointsUsed   = 0;
    $loyaltyDiscountVnd  = 0.0;
    $loyaltyPointVndRate = defined('BO_LOYALTY_REDEEM_VND_PER_POINT') ? max(1, (int)BO_LOYALTY_REDEEM_VND_PER_POINT) : 100;
    $lockedUserPoints    = 0;
    if ($useLoyaltyPoints && $userId !== null && $userId > 0) {
        // Khóa hàng NGUOIDUNG trong transaction chống dùng trùng điểm khi gửi đồng thời
        $stLockUser = $db->prepare('SELECT Ma_Nguoi_Dung, Diem_Tich_Luy FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
        $stLockUser->execute([':uid' => $userId]);
        $lockedUserRow    = $stLockUser->fetch(PDO::FETCH_ASSOC);
        $lockedUserPoints = $lockedUserRow ? max(0, (int)($lockedUserRow['Diem_Tich_Luy'] ?? 0)) : 0;
        if (function_exists('boRedeemLoyaltyPointsForBooking')) {
            // Đồng bộ tuyệt đối với sổ cái LICH_SU_DIEM_THUONG mà boRedeemLoyaltyPointsForBooking() kiểm định
            $stLedgerPts = $db->prepare('SELECT COALESCE(SUM(So_Diem), 0) FROM LICH_SU_DIEM_THUONG WHERE Ma_Nguoi_Dung = :uid FOR UPDATE');
            $stLedgerPts->execute([':uid' => $userId]);
            $lockedUserPoints = max(0, (int)$stLedgerPts->fetchColumn());
        }

        $loyaltyRoomCapVnd     = (int)floor(max(0.0, $tienPhong) * 0.10);
        $remainingAfterPromo   = round(max(0.0, $grossBeforeAllDiscounts - $soTienGiam), 2);
        $rawLoyaltyDiscountCap = min($lockedUserPoints * $loyaltyPointVndRate, $loyaltyRoomCapVnd, (int)floor($remainingAfterPromo));
        $loyaltyPointsUsed     = max(0, (int)floor($rawLoyaltyDiscountCap / $loyaltyPointVndRate));
        $loyaltyDiscountVnd    = (float)($loyaltyPointsUsed * $loyaltyPointVndRate);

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
    $depCalc     = calculateDepositAmountsForTotal($tongTien, $hotelDepositPolicy, (int)$rooms, (int)$soNgay);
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
        $noiDungTT          = $depShortLbl . ' qua VNPAY – ' . formatPrice($tienCoc);
    } elseif ($paymentMethod === 'vnpay_full') {
        $tienCoc            = 0.0;
        $soTienTT           = $tongTien;
        $trangThaiThanhToan = 'chua_thanh_toan';
        $noiDungTT          = 'Thanh toán 100% qua VNPAY – ' . formatPrice($tongTien);
    } else {
        $tienCoc            = 0.0;
        $soTienTT           = $tongTien;
        $trangThaiThanhToan = 'chua_thanh_toan';
        $noiDungTT          = 'Không yêu cầu đặt cọc — Thanh toán tại khách sạn khi nhận phòng';
    }

    // 1. Insert DATPHONG (khóa snapshot giá, mã giảm giá, chính sách cọc, số tiền cần cọc & chính sách hoàn/hủy bất biến)
    $holdMinutes       = getBookingHoldMinutesForHotel($db, $hotelId);
    $collectTiming     = (string)($hotelDepositPolicy['collect_timing'] ?? 'immediate_hold');
    $policyHoldMinutes = isset($hotelDepositPolicy['hold_minutes']) ? max(0, (int)$hotelDepositPolicy['hold_minutes']) : 0;
    // Mọi đơn ở trạng thái cho_xac_nhan (kể cả no_deposit / pay_at_hotel) đều có thời hạn giữ chỗ chờ xác nhận/thanh toán, không giữ tồn vô thời hạn; sau khi khách sạn xác nhận (da_xac_nhan) cron sẽ không hủy.
    $nowBizDt          = new DateTimeImmutable('now', boBusinessTimezone());
    $depDeadlineMins   = ($soTienCanCoc > 0 && $collectTiming !== 'after_hotel_confirm')
        ? max(5, (int)($hotelDepositPolicy['payment_deadline_minutes'] ?? 60))
        : 0;
    // [BC178 DEF-QA-CUST-04] Đảm bảo DATPHONG.Thoi_Han_Giu_Cho KHÔNG BAO GIỜ sớm hơn Thoi_Han_Thanh_Toan_Coc hiển thị cho khách
    $effectiveHoldMins = max(1, (int)$holdMinutes, $policyHoldMinutes, $depDeadlineMins);
    $holdExpiresAt     = $nowBizDt->modify('+' . $effectiveHoldMins . ' minutes')->format('Y-m-d H:i:s');
    $depDeadlineAt     = $depDeadlineMins > 0
        ? $nowBizDt->modify('+' . $depDeadlineMins . ' minutes')->format('Y-m-d H:i:s')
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
        ':tam_tinh'       => $tamTinhLuuTru,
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

    // 1b. [WR-BOOK-015] Ghi sổ cái đổi điểm thưởng LICH_SU_DIEM_THUONG & trừ NGUOIDUNG.Diem_Tich_Luy nguyên tử trong transaction
    if ($loyaltyPointsUsed > 0 && $userId !== null && $userId > 0 && $maDatPhongId > 0) {
        if (function_exists('boRedeemLoyaltyPointsForBooking')) {
            $redeemRes = boRedeemLoyaltyPointsForBooking($db, $userId, $maDatPhongId, $loyaltyPointsUsed);
            if (empty($redeemRes['success']) && empty($redeemRes['ok'])) {
                $db->rollBack();
                $redirectWithError((string)($redeemRes['message'] ?? 'Không đủ điểm thưởng để đổi cho đơn này.'));
            }
        } else {
            $stSubPts = $db->prepare('UPDATE NGUOIDUNG SET Diem_Tich_Luy = Diem_Tich_Luy - :pts WHERE Ma_Nguoi_Dung = :uid AND Diem_Tich_Luy >= :pts_chk');
            $stSubPts->execute([':pts' => $loyaltyPointsUsed, ':uid' => $userId, ':pts_chk' => $loyaltyPointsUsed]);
            if ($stSubPts->rowCount() !== 1) {
                $db->rollBack();
                $redirectWithError('Số dư điểm thưởng đã thay đổi, không đủ điểm để đổi. Vui lòng thử lại.');
            }
            $newBalanceAfter = max(0, $lockedUserPoints - $loyaltyPointsUsed);
            $stLed = $db->prepare("
                INSERT INTO LICH_SU_DIEM_THUONG (
                    Ma_Nguoi_Dung, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Nguoi_Thuc_Hien
                ) VALUES (
                    :uid, :dp_id, 'redeem_booking', :so_diem, :so_du_sau, :mo_ta, :actor
                )
            ");
            $stLed->execute([
                ':uid'       => $userId,
                ':dp_id'     => $maDatPhongId,
                ':so_diem'   => -$loyaltyPointsUsed,
                ':so_du_sau' => $newBalanceAfter,
                ':mo_ta'     => 'Đổi ' . $loyaltyPointsUsed . ' điểm cho đơn ' . $maDatPhong . ' (-' . number_format($loyaltyDiscountVnd, 0, ',', '.') . ' ₫)',
                ':actor'     => $userId,
            ]);
        }
    }

    // 2. [WR-BOOK-002] Insert N dòng DATPHONG_PHONG, N*nights dòng DATPHONG_GIA_PHONG & N dòng LICH_SU_GIU_PHONG theo Ma_Loai_Phong ASC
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

    $sqlDPGP = "
        INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem)
        VALUES (:dpp_id, :ngay, :gia)
    ";
    $stmtDPGP = $db->prepare($sqlDPGP);

    foreach ($roomLines as $rLineSave) {
        $lineRid   = (int)$rLineSave['ma_loai_phong'];
        $lineQty   = (int)$rLineSave['so_luong_phong'];
        $lineA     = (int)$rLineSave['so_nguoi_lon'];
        $lineC     = (int)$rLineSave['so_tre_em'];
        $lineAvg   = (float)$rLineSave['gia_moi_dem'];
        $lineTotal = (float)$rLineSave['thanh_tien'];
        $lineNb    = (array)($rLineSave['nightly_breakdown'] ?? []);

        logRoomHoldAudit(
            $db,
            $maDatPhongId,
            $hotelId,
            $lineRid,
            $lineQty,
            'hold_created',
            $holdExpiresAt,
            null,
            $trangThaiDatPhong,
            $userId,
            $userId ? 'customer' : 'guest',
            'Giữ chỗ tạo đơn mới ' . $maDatPhong . ' (' . (string)$rLineSave['ten_loai_phong'] . ' ×' . $lineQty . ', Hết hạn: ' . $holdExpiresAt . ')'
        );

        $stmtDPP->execute([
            ':dp_id'      => $maDatPhongId,
            ':rid'        => $lineRid,
            ':so_phong'   => $lineQty,
            ':so_nguoi'   => $lineA,
            ':so_tre_em'  => $lineC,
            ':gia'        => $lineAvg,
            ':thanh_tien' => $lineTotal,
        ]);
        $maDatPhongPhongId = (int)$db->lastInsertId();

        // 2a. Lưu snapshot giá từng đêm vào DATPHONG_GIA_PHONG (bảo toàn giá đơn cũ cho từng loại phòng)
        if (!empty($lineNb) && $maDatPhongPhongId > 0) {
            foreach ($lineNb as $nb) {
                $stmtDPGP->execute([
                    ':dpp_id' => $maDatPhongPhongId,
                    ':ngay'   => $nb['ngay'],
                    ':gia'    => $nb['gia_thuc_te'],
                ]);
            }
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

    // 2c. [WR-BOOK-010] Lưu toàn bộ danh sách khách lưu trú vào KHACH_O (trong cùng transaction, đối chiếu cột phòng thủ)
    if ($maDatPhongId > 0 && !empty($stayGuestsPayload) && isset($khachOCols['ma_dat_phong'], $khachOCols['ho_ten'])) {
        $koCols = [$khachOCols['ma_dat_phong'], $khachOCols['ho_ten']];
        $koVals = [':dp_id', ':ho_ten'];
        $hasIdCol  = isset($khachOCols['so_giay_to']);
        $hasNatCol = isset($khachOCols['quoc_tich']);
        $hasDobCol = isset($khachOCols['ngay_sinh']);
        if ($hasIdCol)  { $koCols[] = $khachOCols['so_giay_to']; $koVals[] = ':so_giay_to'; }
        if ($hasNatCol) { $koCols[] = $khachOCols['quoc_tich'];  $koVals[] = ':quoc_tich'; }
        if ($hasDobCol) { $koCols[] = $khachOCols['ngay_sinh'];  $koVals[] = ':ngay_sinh'; }
        $sqlKO  = 'INSERT INTO KHACH_O (' . implode(', ', $koCols) . ') VALUES (' . implode(', ', $koVals) . ')';
        $stmtKO = $db->prepare($sqlKO);
        foreach ($stayGuestsPayload as $sgItem) {
            $koParams = [
                ':dp_id'  => $maDatPhongId,
                ':ho_ten' => $sgItem['ho_ten'],
            ];
            if ($hasIdCol)  $koParams[':so_giay_to'] = $sgItem['so_giay_to'];
            if ($hasNatCol) $koParams[':quoc_tich']  = $sgItem['quoc_tich'];
            if ($hasDobCol) $koParams[':ngay_sinh']  = $sgItem['ngay_sinh'];
            $stmtKO->execute($koParams);
        }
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

} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('[BookingOne][xu-ly-dat-phong] ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    // Hiển thị lỗi thân thiện
    $pageTitle = 'Lỗi đặt phòng';
    include 'includes/header.php';
    include 'includes/navbar.php';
    echo '<div style="min-height:60vh;display:flex;align-items:center;justify-content:center;background:#f6f8fb">';
    echo '<div style="background:#fff;padding:40px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:480px;text-align:center">';
    echo '<i class="fa-solid fa-circle-exclamation" style="font-size:40px;color:#B91C1C;margin-bottom:16px;display:block"></i>';
    echo '<h2 style="margin-bottom:8px">Đặt phòng thất bại</h2>';
    echo '<p style="color:#64748b;margin-bottom:20px">Đã xảy ra lỗi khi lưu đặt phòng. Vui lòng thử lại.</p>';
    echo '<button type="button" class="btn btn-primary" data-action="history-back" data-fallback-url="' . e(BASE_URL . 'khach-san.php') . '"><i class="fa-solid fa-arrow-left"></i> Quay lại</button>';
    echo '</div></div>';
    include 'includes/footer.php';
    exit;
}
