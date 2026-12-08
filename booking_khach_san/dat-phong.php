<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/capacity-fit-functions.php';
require_once __DIR__ . '/includes/service-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/deposit-policy-functions.php';
require_once __DIR__ . '/includes/booking-request-functions.php';
require_once __DIR__ . '/includes/multiroom-booking-functions.php';
if (is_file(__DIR__ . '/includes/loyalty-functions.php')) {
    require_once __DIR__ . '/includes/loyalty-functions.php';
}
$db = (new Database())->getConnection();

// [BC179 Wave 2] Đồng bộ TripContext theo phiên (0 PII; KHÔNG bao giờ tự tích dịch vụ trả phí chưa xác nhận)
$tripCtx = function_exists('boUpdateTripContextFromRequest') ? boUpdateTripContextFromRequest($_GET) : [];

// ── Nhận & validate GET (hỗ trợ cả đơn 1 loại phòng cũ ?room_id=&rooms= VÀ nhiều loại phòng ?items[rt]=qty / cartJson) ──
$hotelId     = (int)($_GET['hotel_id']  ?? 0);
$roomItems   = boParseBookingRoomItems($_GET);
$isMultiRoomType = (count($roomItems) > 1);
$roomId      = !empty($roomItems) ? (int)array_key_first($roomItems) : (int)($_GET['room_id'] ?? 0);
$hasCiParam  = array_key_exists('checkin', $_GET);
$hasCoParam  = array_key_exists('checkout', $_GET);
$checkin     = trim((string)($_GET['checkin']  ?? ''));
$checkout    = trim((string)($_GET['checkout'] ?? ''));
// Mặc định động hôm nay -> ngày mai khi truy cập trực tiếp với hotel_id & phòng mà không truyền tham số ngày
if (!$hasCiParam && !$hasCoParam && $hotelId > 0 && !empty($roomItems)) {
    $defaultStay = boDefaultStayDates();
    $checkin     = $defaultStay['checkin'];
    $checkout    = $defaultStay['checkout'];
}
$rawGuests   = isset($_GET['adults']) ? (int)$_GET['adults'] : (isset($_GET['guests']) ? (int)$_GET['guests'] : 2);
$rawChildren = isset($_GET['children']) ? (int)$_GET['children'] : 0;
$rawRooms    = !empty($roomItems) ? array_sum($roomItems) : (isset($_GET['rooms']) ? (int)$_GET['rooms'] : 1);
$guests      = max(1, $rawGuests);
$children    = max(0, $rawChildren);
$rooms       = max(1, $rawRooms);

$errors = [];
if ($hotelId <= 0) $errors[] = 'Thiếu thông tin khách sạn.';
if (empty($roomItems)) $errors[] = 'Thiếu thông tin loại phòng.';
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
$anhKSForensicMeta = ['phan_loai_phap_y' => '', 'vai_tro_anh' => '', 'disclosure_label' => '', 'is_generic_room_photo' => false, 'is_generic_hotel_photo' => false];
$roomLines = [];
$multiEval = null;
$availCheck = ['available' => false, 'min_available' => 0];
$nightlyBreakdown = [];
$giaHienTai = 0;
$soNgay = 0;
$sysTaxInitCfg = boGetSystemTaxConfig();
$taxFeePct     = (float)$sysTaxInitCfg['default_total_pct'];
$taxBasePolicy = (string)$sysTaxInitCfg['tax_base_policy'];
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
    if (!$ks) {
        $errors[] = 'Không tìm thấy khách sạn.';
    } else {
        // [WR-BOOK-002 + BC178 Layer 5/6] Bắt buộc trạng thái VERIFIED_FIT cho đặt phòng tức thì
        $multiEval = boValidateAndPriceMultiRoomItems($db, $hotelId, $roomItems, $checkin, $checkout, $guests, $children);
        if (
            empty($multiEval['capacity_ok'])
            || ($multiEval['capacity_fit_state'] ?? '') !== BO_CAP_VERIFIED_FIT
            || empty($multiEval['allow_instant_booking'])
        ) {
            $errors[] = (string)($multiEval['message'] ?? 'Thông tin loại phòng hoặc sức chứa chưa đạt chuẩn xác thực để đặt phòng tức thì.');
        } else {
            $roomLines = (array)$multiEval['lines'];
            $phong     = $roomLines[0]['room_row'] ?? null;
            $anhPhong  = $roomLines[0]['anh_phong'] ?? null;
            $rooms     = (int)$multiEval['total_rooms'];
            $soNgay    = (int)$multiEval['nights'];
            if (!$phong) {
                $errors[] = 'Không tìm thấy loại phòng.';
            }
        }
    }
}

if (empty($errors) && $multiEval !== null) {
    // Ảnh khách sạn & phân loại pháp y ảnh (BC177 Governance v2.3)
    $stmtA = $db->prepare("
        SELECT Duong_Dan_Anh FROM ANH_KHACHSAN
        WHERE  Ma_Khach_San = :hid AND La_Anh_Chinh = 1
        ORDER  BY Thu_Tu_Hien_Thi LIMIT 1
    ");
    $stmtA->execute([':hid' => $hotelId]);
    $anhKS = $stmtA->fetchColumn();
    if ($anhKS) {
        $ksPhotoMap        = boFetchPhotoForensicMetaBatch($db, [(string)$anhKS]);
        $anhKSForensicMeta = boResolvePhotoForensicMeta((string)$anhKS, $ksPhotoMap);
    }

    $nightlyBreakdown = (count($roomLines) === 1) ? (array)($roomLines[0]['nightly_breakdown'] ?? []) : [];
    $taxFeePct        = (float)$multiEval['tax_fee_pct'];
    $taxBasePolicy    = (string)($multiEval['tax_base_policy'] ?? $taxBasePolicy);

    if (!empty($multiEval['pricing_ok'])) {
        $giaHienTai = (count($roomLines) === 1) ? (float)($roomLines[0]['gia_moi_dem'] ?? 0) : 0.0;
        $tienPhong  = (float)$multiEval['room_subtotal'];
        $thuePhi    = (float)$multiEval['tax_fee_amount'];
        $tongTien   = (float)$multiEval['room_plus_tax'];
    } else {
        $giaHienTai = 0;
        $tienPhong  = 0;
        $thuePhi    = 0;
        $tongTien   = 0;
        $warningPhong = (string)($multiEval['message'] ?? 'Chưa có bảng giá hợp lệ.');
    }

    $availCheck = is_array($multiEval['blocking_avail_info'] ?? null)
        ? $multiEval['blocking_avail_info']
        : (is_array($roomLines[0]['avail_info'] ?? null) ? $roomLines[0]['avail_info'] : ['available' => false, 'min_available' => 0]);
    $hotelDepositPolicy = getHotelDepositPolicy($db, $hotelId);

    if (empty($multiEval['availability_ok']) && $warningPhong === '') {
        $warningPhong = implode(' ', (array)($multiEval['warnings'] ?? [])) ?: (string)($multiEval['message'] ?? 'Không đủ phòng trống trong khoảng ngày đã chọn.');
    } elseif (empty($hotelDepositPolicy['verified']) && (int)($ks['An_Danh_Muc_Chinh'] ?? 0) === 0 && $warningPhong === '') {
        $warningPhong = 'Khách sạn này hiện chưa mở đặt phòng và thanh toán trực tuyến. Vui lòng chọn khách sạn khác hoặc liên hệ hỗ trợ để được tư vấn.';
    } elseif (!empty($_GET['error'])) {
        $warningPhong = str_replace('|', ' ', trim((string)$_GET['error']));
    }
} else {
    $hotelDepositPolicy = getHotelDepositPolicy($db, 0);
}

$bookableServices = empty($errors)
    ? getBookableServicesForRooms($db, $hotelId, $roomItems, $guests + $children, $checkout)
    : ['selectable' => [], 'included' => [], 'unavailable_for_dates' => []];

// [AI-OPTIN-P1-01] Tách bạch dịch vụ gợi ý thụ động (ai_svc[] / ai_suggested[] / services[]) khỏi dịch vụ khách CHỦ ĐỘNG XÁC NHẬN CHỌN (ai_svc_confirmed=1 / svc_optin=1 / user_svc[]).
// TUYỆT ĐỐI KHÔNG tự tick sẵn dịch vụ trả phí hoặc giường phụ nếu khách hàng chưa chủ động tích chọn!
$aiSuggestedIds = [];
foreach (['ai_svc', 'ai_suggested', 'services'] as $sugKey) {
    if (isset($_GET[$sugKey])) {
        $rawList = is_array($_GET[$sugKey]) ? $_GET[$sugKey] : explode(',', (string)$_GET[$sugKey]);
        foreach ($rawList as $rawSid) {
            if (is_array($rawSid)) continue;
            foreach (explode(',', (string)$rawSid) as $piece) {
                $sid = (int)trim($piece);
                if ($sid > 0) $aiSuggestedIds[$sid] = true;
            }
        }
    }
}
$hasExplicitSvcOptIn = (!empty($_GET['ai_svc_confirmed']) && (string)$_GET['ai_svc_confirmed'] === '1')
    || (!empty($_GET['svc_optin']) && (string)$_GET['svc_optin'] === '1');
$aiSvcIds = [];
if (isset($_GET['user_svc'])) {
    $rawUserSvc = is_array($_GET['user_svc']) ? $_GET['user_svc'] : explode(',', (string)$_GET['user_svc']);
    foreach ($rawUserSvc as $rawUsid) {
        if (is_array($rawUsid)) continue;
        foreach (explode(',', (string)$rawUsid) as $piece) {
            $sid = (int)trim($piece);
            if ($sid > 0) {
                $aiSvcIds[$sid] = true;
                $aiSuggestedIds[$sid] = true;
            }
        }
    }
} elseif ($hasExplicitSvcOptIn && !empty($aiSuggestedIds)) {
    $aiSvcIds = $aiSuggestedIds;
}
$rawCheckoutTripParam = array_key_exists('trip_type', $_GET)
    ? trim((string)$_GET['trip_type'])
    : (string)($tripCtx['trip_type'] ?? '');
$checkoutTripType = function_exists('boNormalizeTripType')
    ? boNormalizeTripType($rawCheckoutTripParam)
    : $rawCheckoutTripParam;
if (!in_array($checkoutTripType, ['cong_tac', 'nghi_duong', 'gia_dinh', 'cap_doi', 'nhom_ban', 'tiet_kiem', 'luu_tru_dai_ngay'], true)) {
    $checkoutTripType = '';
}
$rawCheckoutSvcBudget = trim((string)($_GET['service_budget'] ?? ''));
$checkoutSvcBudget = ($rawCheckoutSvcBudget !== '' && is_numeric($rawCheckoutSvcBudget) && (float)$rawCheckoutSvcBudget >= 0)
    ? (float)$rawCheckoutSvcBudget
    : null;

// [BC179 DEF-178A-07] Gọi gợi ý dịch vụ đi kèm theo toàn bộ giỏ phòng (chống tính phí trùng đa phòng & suy luận tình huống, default_selected=false)
$aiSvcMetaById = [];
$aiTopRecById  = [];
if (empty($errors) && !empty($bookableServices['selectable'])) {
    try {
        $checkoutRoomIdsList = array_keys($roomItems);
        $aiCheckoutSvcRes = brRecommendServicesForCheckout(
            $db,
            $hotelId,
            $roomId,
            $guests,
            $children,
            max(1, $soNgay),
            $checkoutTripType,
            [],
            3,
            $checkoutSvcBudget,
            $checkout,
            $rooms,
            $checkoutRoomIdsList,
            $checkin,
            $roomItems
        );
        foreach ((array)($aiCheckoutSvcRes['recommended'] ?? []) as $rIt) {
            if (!empty($rIt['service_id'])) $aiTopRecById[(int)$rIt['service_id']] = true;
        }
        foreach ((array)($aiCheckoutSvcRes['all_ranked'] ?? []) as $aIt) {
            $aSid = (int)($aIt['service_id'] ?? 0);
            if ($aSid > 0) $aiSvcMetaById[$aSid] = $aIt;
        }
    } catch (Throwable $e) {
        $aiSvcMetaById = [];
    }
}

// Tính sẵn tạm tính dịch vụ cho các dịch vụ được tự động chọn từ ai_svc[] (đồng bộ với JS recalculateBookingTotal())
$precheckedSvcCount = 0;
$initialSvcSubtotal = 0.0;
foreach ((array)($bookableServices['selectable'] ?? []) as $selSvcRow) {
    $selSid = (int)($selSvcRow['ma_dich_vu'] ?? 0);
    if ($selSid > 0 && isset($aiSvcIds[$selSid])) {
        $precheckedSvcCount++;
        if (empty($selSvcRow['mien_phi'])) {
            $initialSvcSubtotal += max(0.0, (float)($selSvcRow['gia_thuc_te'] ?? 0));
        }
    }
}
$initialDisplayTotal = max(0.0, (float)$tongTien + $initialSvcSubtotal);
$taxFeePctLabel = rtrim(rtrim(number_format((float)$taxFeePct, 2, '.', ''), '0'), '.');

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

// ── [WR-AUTH-012] Tải danh sách hành khách đã lưu (HANH_KHACH_LUU) của tài khoản đang đăng nhập để điền nhanh ──
$savedPassengers = [];
if (empty($errors) && $isLoggedIn && currentUserId() > 0) {
    try {
        $stPax = $db->prepare('SELECT Ma_Hanh_Khach, Ho_Ten, Gioi_Tinh, Ngay_Sinh, Quoc_Tich, So_Giay_To, So_Dien_Thoai, Email FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid ORDER BY Ma_Hanh_Khach DESC LIMIT 30');
        $stPax->execute([':uid' => (int)currentUserId()]);
        $savedPassengers = $stPax->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $savedPassengers = [];
    }
}

// ── [BC173 — WR-BOOK-008/015] Điểm thưởng BookingOne & Ưu đãi hạng thành viên theo cấu hình Admin (CAU_HINH_HANG_THANH_VIEN) ──
$loyaltyUid              = $isLoggedIn ? (int)currentUserId() : 0;
$loyaltyEarnedPoints     = 0;
$loyaltyRedeemedPoints   = 0;
$loyaltyAvailablePoints  = 0;
$loyaltyTierCode         = 'bronze';
$loyaltyTierName         = 'Đồng';
$loyaltyTierColor        = '#cd7f32';
$loyaltyTierIcon         = 'fa-medal';
$loyaltyPointVndRate     = defined('BO_LOYALTY_REDEEM_VND_PER_POINT') ? max(1, (int)BO_LOYALTY_REDEEM_VND_PER_POINT) : 100;
$loyaltyMaxCapVnd        = (int)floor(max(0.0, (float)$tienPhong) * 0.10);
$loyaltyMaxRedeemablePts = 0;
$loyaltyPreviewDiscount  = 0;
$defaultUseLoyalty       = isset($_POST['use_loyalty_points']) && (string)$_POST['use_loyalty_points'] === '1';

$tierDiscountInfo        = ['applied' => false, 'tier_code' => 'bronze', 'tier_name' => 'Thành viên Đồng', 'discount_pct' => 0.0, 'max_discount' => 0.0, 'discount' => 0.0];
$initialTierDiscount     = 0.0;

if (empty($errors) && $loyaltyUid > 0) {
    try {
        if (function_exists('boGetUserLoyaltySummary')) {
            $lSum = boGetUserLoyaltySummary($db, $loyaltyUid);
            $loyaltyAvailablePoints = max(0, (int)($lSum['available_points'] ?? $lSum['diem_tich_luy'] ?? $lSum['points'] ?? 0));
            $loyaltyEarnedPoints    = max($loyaltyAvailablePoints, (int)($lSum['earned_points'] ?? $lSum['total_earned'] ?? $loyaltyAvailablePoints));
            $loyaltyRedeemedPoints  = max(0, (int)($lSum['redeemed_points'] ?? $lSum['total_redeemed'] ?? 0));
            $loyaltyTierCode        = strtolower(trim((string)($lSum['tier_code'] ?? $lSum['cap_thanh_vien'] ?? 'bronze')));
        } else {
            // Đọc trực tiếp cột NGUOIDUNG.Diem_Tich_Luy & Cap_Thanh_Vien đã chuẩn hóa từ Stage 2A
            $stLoyUser = $db->prepare('SELECT Diem_Tich_Luy, Cap_Thanh_Vien FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
            $stLoyUser->execute([':uid' => $loyaltyUid]);
            $luRow = $stLoyUser->fetch(PDO::FETCH_ASSOC);
            if ($luRow) {
                $loyaltyAvailablePoints = max(0, (int)($luRow['Diem_Tich_Luy'] ?? 0));
                $loyaltyEarnedPoints    = $loyaltyAvailablePoints;
                $loyaltyTierCode        = strtolower(trim((string)($luRow['Cap_Thanh_Vien'] ?? 'bronze')));
            }
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][dat-phong][loyalty] ' . $e->getMessage());
        $loyaltyAvailablePoints = 0;
    }

    if (in_array($loyaltyTierCode, ['platinum', 'kim_cuong'], true) || $loyaltyAvailablePoints >= 5000) {
        $loyaltyTierName  = 'Bạch Kim';
        $loyaltyTierColor = '#0064D2';
        $loyaltyTierIcon  = 'fa-gem';
    } elseif (in_array($loyaltyTierCode, ['gold', 'vang'], true) || $loyaltyAvailablePoints >= 2000) {
        $loyaltyTierName  = 'Vàng';
        $loyaltyTierColor = '#b45309';
        $loyaltyTierIcon  = 'fa-crown';
    } elseif (in_array($loyaltyTierCode, ['silver', 'bac'], true) || $loyaltyAvailablePoints >= 500) {
        $loyaltyTierName  = 'Bạc';
        $loyaltyTierColor = '#475569';
        $loyaltyTierIcon  = 'fa-award';
    }

    // Đánh giá giảm giá hạng thành viên cấu hình bởi Admin (mặc định 0 ₫ khi Kich_Hoat_Giam_Gia = 0)
    $tierBase = round(max(0.0, (float)$tongTien + $initialSvcSubtotal), 2);
    if (function_exists('boEvaluateTierDiscountForBooking')) {
        $rawTierRes = boEvaluateTierDiscountForBooking($db, $loyaltyUid, $tierBase);
        $tierDiscVal = round(max(0.0, (float)($rawTierRes['discount'] ?? $rawTierRes['discount_amount'] ?? $rawTierRes['discount_vnd'] ?? 0.0)), 2);
        $tierDiscountInfo = [
            'applied'      => ($tierDiscVal > 0.0),
            'tier_code'    => (string)($rawTierRes['tier_code'] ?? $loyaltyTierCode),
            'tier_name'    => (string)($rawTierRes['tier_name'] ?? $rawTierRes['label'] ?? $loyaltyTierName),
            'discount_pct' => (float)($rawTierRes['discount_percent'] ?? $rawTierRes['discount_pct'] ?? $rawTierRes['ty_le_giam_gia'] ?? 0.0),
            'max_discount' => (float)($rawTierRes['max_discount_cap'] ?? $rawTierRes['max_discount'] ?? $rawTierRes['giam_toi_da'] ?? 0.0),
            'discount'     => $tierDiscVal,
        ];
    } else {
        $tierDiscountInfo = boFallbackEvaluateTierDiscount($db, $loyaltyUid, $tierBase);
    }
    $initialTierDiscount = (float)($tierDiscountInfo['discount'] ?? 0.0);

    $loyaltyMaxRedeemablePts = min($loyaltyAvailablePoints, (int)floor($loyaltyMaxCapVnd / $loyaltyPointVndRate));
    $loyaltyPreviewDiscount  = $loyaltyMaxRedeemablePts * $loyaltyPointVndRate;
}

// ── [BC173 — WR-BOOK-007] Khuyến mãi tự động áp dụng (MA_GIAM_GIA.Tu_Dong_Ap_Dung=1 & KHUYENMAI.Tu_Dong_Ap_Dung=1, check_in vs booking_date) & ưu đãi công khai ──
$autoCampaignPromo           = null;
$initialAutoCampaignDiscount = 0.0;
$publicCampaignOffers        = [];

if (empty($errors) && $hotelId > 0) {
    try {
        $todayPromo = function_exists('boToday') ? boToday() : date('Y-m-d');
        $grossForPromo = round(max(0.0, (float)$tongTien + $initialSvcSubtotal), 2);
        $autoCampaignPromo = boEvaluateAutoApplyPromotion($db, $hotelId, $grossForPromo, $checkin, false);

        if ($autoCampaignPromo !== null && (float)($autoCampaignPromo['discount'] ?? 0) > 0) {
            $initialAutoCampaignDiscount = (float)$autoCampaignPromo['discount'];
            $initialDisplayTotal = round(max(0.0, $grossForPromo - $initialAutoCampaignDiscount), 2);
        } else {
            $initialDisplayTotal = $grossForPromo;
        }
        if ($initialTierDiscount > 0.0) {
            // Tính lại giảm giá hạng thành viên trên phần sau auto-promo
            $tierAfterPromoBase = $initialDisplayTotal;
            if (function_exists('boEvaluateTierDiscountForBooking')) {
                $r2 = boEvaluateTierDiscountForBooking($db, $loyaltyUid, $tierAfterPromoBase);
                $initialTierDiscount = round(min($tierAfterPromoBase, max(0.0, (float)($r2['discount'] ?? $r2['discount_amount'] ?? $r2['discount_vnd'] ?? 0.0))), 2);
            } else {
                $r2 = boFallbackEvaluateTierDiscount($db, $loyaltyUid, $tierAfterPromoBase);
                $initialTierDiscount = round(min($tierAfterPromoBase, (float)($r2['discount'] ?? 0.0)), 2);
            }
            $initialDisplayTotal = round(max(0.0, $initialDisplayTotal - $initialTierDiscount), 2);
        }

        // Gợi ý minh bạch tối đa 3 ưu đãi KHUYENMAI công khai đang hoạt động để khách chọn 1-click (không cộng dồn, loại mã DEMO)
        $stPubPromo = $db->prepare("
            SELECT mg.Ma_Giam_Gia, mg.Code, mg.Loai_Giam, mg.Gia_Tri_Giam, mg.Gia_Tri_Don_Toi_Thieu,
                   mg.Pham_Vi_Ap_Dung AS MG_Pham_Vi_Ngay,
                   km.Ten_Khuyen_Mai, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc,
                   km.Pham_Vi_Ngay AS KM_Pham_Vi_Ngay, km.Ma_Khach_San AS KM_Ma_Khach_San
            FROM MA_GIAM_GIA mg
            JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
            WHERE mg.Trang_Thai = 'active'
              AND km.Trang_Thai = 'active'
              AND UPPER(mg.Code) NOT LIKE 'DEMO%'
              AND COALESCE(km.Mo_Ta, '') NOT LIKE '%Demo%'
              AND COALESCE(km.Ten_Khuyen_Mai, '') NOT LIKE '%Demo%'
              AND (mg.Ma_Khach_San IS NULL OR mg.Ma_Khach_San = :hid)
              AND (km.Ma_Khach_San IS NULL OR km.Ma_Khach_San = :hid2)
              AND (mg.So_Luong IS NULL OR mg.So_Luong <= 0 OR mg.So_Lan_Da_Dung < mg.So_Luong)
            ORDER BY mg.Gia_Tri_Don_Toi_Thieu ASC, mg.Gia_Tri_Giam DESC
            LIMIT 12
        ");
        $stPubPromo->execute([':hid' => $hotelId, ':hid2' => $hotelId]);
        $allPubOffers = [];
        foreach ($stPubPromo->fetchAll(PDO::FETCH_ASSOC) as $po) {
            $useCi = (strtolower((string)($po['MG_Pham_Vi_Ngay'] ?? '')) === 'check_in' || strtolower((string)($po['KM_Pham_Vi_Ngay'] ?? '')) === 'check_in');
            $cmpD = ($useCi && validateStrictYmdDate($checkin)) ? $checkin : $todayPromo;
            if (!empty($po['Ngay_Bat_Dau']) && $cmpD < (string)$po['Ngay_Bat_Dau']) continue;
            if (!empty($po['Ngay_Ket_Thuc']) && $cmpD > (string)$po['Ngay_Ket_Thuc']) continue;
            $allPubOffers[] = $po;
        }
        usort($allPubOffers, static function (array $a, array $b) use ($grossForPromo): int {
            $aElig = ($grossForPromo + 0.01 >= (float)$a['Gia_Tri_Don_Toi_Thieu']) ? 0 : 1;
            $bElig = ($grossForPromo + 0.01 >= (float)$b['Gia_Tri_Don_Toi_Thieu']) ? 0 : 1;
            if ($aElig !== $bElig) return $aElig <=> $bElig;
            return ((float)$a['Gia_Tri_Don_Toi_Thieu']) <=> ((float)$b['Gia_Tri_Don_Toi_Thieu']);
        });
        $publicCampaignOffers = array_slice($allPubOffers, 0, 3);
    } catch (Throwable $e) {
        error_log('[BookingOne][dat-phong][promo] ' . $e->getMessage());
        $autoCampaignPromo           = null;
        $initialAutoCampaignDiscount = 0.0;
        $publicCampaignOffers        = [];
    }
}

$pageTitle = 'Đặt phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/css/booking-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/booking-tvlk.css') ?>">
<style>
/* [BC172 Wave 4] Checkout sticky summary / Chat FAB clearance & Loyalty/Promo polish */
.booking-page {
    padding-bottom: 96px;
}
.booking-container {
    padding-bottom: 84px;
}
.booking-sidebar,
.booking-summary-sidebar {
    padding-bottom: 84px;
}
.booking-summary-card {
    margin-bottom: 24px;
}
@media (max-width: 1559px) {
    .quick-chat-widget {
        bottom: 14px !important;
        right: 14px !important;
    }
    .quick-chat-button {
        width: 46px !important;
        height: 46px !important;
        padding: 0 !important;
        justify-content: center !important;
        border-radius: 50% !important;
    }
    .quick-chat-button .qcb-text {
        display: none !important;
    }
}
.bo-loyalty-box {
    margin: 10px 0 12px;
    padding: 10px 12px;
    background: linear-gradient(180deg, #fffbeb 0%, #fefce8 100%);
    border: 1px solid #fde68a;
    border-radius: 10px;
}
.bo-loyalty-box--empty {
    background: #f8fafc;
    border-color: #e2e8f0;
}
.bo-promo-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 8px;
    border-radius: 8px;
    border: 1px solid var(--bo-primary-border, #BFDBFE);
    background: var(--bo-primary-soft, #EFF6FF);
    color: var(--bo-primary, #0064D2);
    font-size: 11.5px;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.15s, border-color 0.15s;
    text-align: left;
}
.bo-promo-chip:hover:not(:disabled) {
    background: #DBEAFE;
    border-color: var(--bo-primary, #0064D2);
}
.bo-promo-chip.is-selected {
    background: var(--bo-primary, #0064D2);
    border-color: var(--bo-primary, #0064D2);
    color: #ffffff;
}
.booking-hotel-img, .booking-room-img {
    aspect-ratio: 4 / 3;
    object-fit: cover;
    object-position: center;
}
.booking-hotel-media,
.booking-room-media {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    flex-shrink: 0;
}
.booking-hotel-media {
    width: 120px;
}
.booking-room-media {
    width: 140px;
}
.booking-hotel-media .booking-hotel-img,
.booking-room-media .booking-room-img {
    width: 100%;
    height: auto;
}
.bo-room-photo-disclosure {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-top: 5px;
    padding: 3px 7px;
    border-radius: 6px;
    background: #F1F5F9;
    color: #475569;
    font-size: 11px;
    font-weight: 500;
    line-height: 1.3;
    width: 100%;
    box-sizing: border-box;
}
@media (max-width: 600px) {
    .booking-hotel-media,
    .booking-room-media {
        width: 100%;
    }
}
.bs-price-row span:last-child, .bs-total-amount, .tvb-pay-split__row strong, .po-amount strong {
    font-variant-numeric: tabular-nums;
}
.payment-summary-box--compact {
    padding: 10px 14px;
    background: var(--bo-bg, #F8FAFC);
    border: 1px solid var(--bo-border, #E2E8F0);
    border-radius: var(--bo-radius-md, 8px);
    font-size: 12.5px;
}
.payment-summary-box--compact .psb-row {
    padding: 4px 0;
}
.bo-promo-chip:disabled {
    cursor: not-allowed;
    background: #f1f5f9;
    border-color: #cbd5e1;
    color: #475569;
}
</style>

<main id="mainContent" class="booking-page">
<div class="booking-container">

<?php if (!empty($errors)): ?>
<!-- Lỗi validate -->
<div class="booking-error-card">
    <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
    <div>
        <h3>Thông tin đặt phòng không hợp lệ</h3>
        <ul><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <?php if ($hotelId > 0):
            $errBackHotelUrl = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query(array_filter([
                'id'       => $hotelId,
                'checkin'  => $checkin,
                'checkout' => $checkout,
                'adults'   => $guests,
                'guests'   => $guests,
                'children' => $children > 0 ? $children : '',
            ], static fn($v) => $v !== '')) . '#rooms';
        ?>
        <a href="<?= e($errBackHotelUrl) ?>" class="btn btn-primary">
            <i class="fa-solid fa-door-open" aria-hidden="true"></i> Chọn lại phòng tại khách sạn
        </a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn <?= $hotelId > 0 ? 'btn-outline' : 'btn-primary' ?>">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Quay lại danh sách
        </a>
    </div>
</div>
<?php else: ?>

<!-- Breadcrumb -->
<?php
$ckLoaiHinh = trim((string)($ks['Loai_Hinh'] ?? 'Khách sạn'));
$ckBackDetailUrl = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query(array_filter([
    'id'       => $hotelId,
    'checkin'  => $checkin,
    'checkout' => $checkout,
    'adults'   => $guests,
    'guests'   => $guests,
    'children' => $children > 0 ? $children : '',
    'rooms'    => $rooms,
], static fn($v) => $v !== '')) . '#rooms';
?>
<nav class="booking-breadcrumb" aria-label="Breadcrumb">
    <a href="<?= BASE_URL ?>">Trang chủ</a>
    <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i>
    <a href="<?= BASE_URL ?>khach-san.php?loai_hinh=<?= urlencode($ckLoaiHinh) ?>"><?= e($ckLoaiHinh) ?></a>
    <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i>
    <a href="<?= e($ckBackDetailUrl) ?>"><?= e($ks['Ten_Khach_San']) ?></a>
    <i class="fa-solid fa-chevron-right fa-xs" aria-hidden="true"></i>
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
<?php foreach ($roomLines as $rlHidden): ?>
<input type="hidden" name="items[<?= (int)$rlHidden['ma_loai_phong'] ?>]" value="<?= (int)$rlHidden['so_luong_phong'] ?>">
<?php endforeach; ?>
<input type="hidden" name="checkin"        value="<?= e($checkin) ?>">
<input type="hidden" name="checkout"       value="<?= e($checkout) ?>">
<input type="hidden" name="adults"         value="<?= $guests ?>">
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
                <div class="booking-hotel-media">
                    <img src="<?= e(imageUrlKhachSan($anhKS, $ks['Ten_Khach_San'], $ks['Ten_Tinh_Thanh'] ?? '')) ?>"
                         alt="<?= e($ks['Ten_Khach_San']) ?>" class="booking-hotel-img">
                    <?php if (($anhKSForensicMeta['phan_loai_phap_y'] ?? '') === 'REAL_GENERIC_HOTEL_PHOTO' && !empty($anhKSForensicMeta['disclosure_label'])): ?>
                    <span class="bo-room-photo-disclosure" data-photo-forensic="REAL_GENERIC_HOTEL_PHOTO">
                        <i class="fa-solid fa-camera" aria-hidden="true"></i> <?= e((string)$anhKSForensicMeta['disclosure_label']) ?>
                    </span>
                    <?php endif; ?>
                </div>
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

        <!-- Card 2: Thông tin phòng (hỗ trợ 1 hoặc nhiều loại phòng trong cùng 1 đơn WR-BOOK-002) -->
        <div class="booking-card">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
                <h2 class="booking-card-title" style="margin:0">
                    <i class="fa-solid fa-door-open" aria-hidden="true"></i>
                    <?= $isMultiRoomType ? ('Các phòng đã chọn (' . count($roomLines) . ' loại · ' . $rooms . ' phòng)') : 'Phòng đã chọn' ?>
                </h2>
                <a href="<?= e($ckBackDetailUrl) ?>" class="bo-btn bo-btn--ghost bo-btn--sm" style="color:var(--bo-primary,#0064D2)">
                    <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> Thay đổi hạng phòng
                </a>
            </div>
            <div style="display:flex;flex-direction:column;gap:12px">
                <?php foreach ($roomLines as $rLine):
                    $rlRoomRow      = $rLine['room_row'] ?? [];
                    $rlRid          = (int)$rLine['ma_loai_phong'];
                    $rlQty          = (int)$rLine['so_luong_phong'];
                    $rlBedSummary   = trim((string)($rLine['bed_summary_vi'] ?? $rLine['loai_giuong'] ?? ''));
                    $rlBedZones     = trim((string)($rLine['bed_zones_vi'] ?? ''));
                    $rlBedGroups    = is_array($rLine['bed_groups'] ?? null) ? $rLine['bed_groups'] : [];
                    $rlIsFlexBed    = !empty($rLine['cau_hinh_giuong_linh_hoat']) && count($rlBedGroups) >= 2;
                    $rlAllowExtra   = !empty($rLine['cho_phep_giuong_phu']);
                    $rlExtraFee     = ($rLine['phi_giuong_phu'] !== null && (float)$rLine['phi_giuong_phu'] > 0) ? (float)$rLine['phi_giuong_phu'] : 0.0;
                    $rlMaxA         = (int)$rLine['max_adults_per_room'];
                    $rlMaxC         = (int)$rLine['max_children_per_room'];
                    $rlMaxTotal     = (int)($rLine['max_total_per_room'] ?? ($rlMaxA + $rlMaxC));
                    $rlChildPolicy  = trim((string)($rLine['chinh_sach_tuoi_tre_em'] ?? ''));
                    $rlHangChuan    = trim((string)($rLine['hang_phong_chuan'] ?? ''));
                    $rlCapLabel     = function_exists('boFormatRoomCapacitySummaryText') && !empty($rlRoomRow)
                        ? boFormatRoomCapacitySummaryText($rlRoomRow)
                        : ('Tối đa ' . $rlMaxA . ' người lớn'
                            . ($rlMaxC > 0 ? (', ' . $rlMaxC . ' trẻ em') : '')
                            . ($rlMaxTotal > 0 ? (' · tổng tối đa ' . $rlMaxTotal . ' khách/phòng') : '/phòng'));
                    $rlPhotoUrl        = imageUrlPhong($rLine['anh_phong'] ?? null, (string)$rLine['ten_loai_phong'], '');
                    $rlPhotoForensic   = (string)($rLine['anh_phan_loai_phap_y'] ?? '');
                    $rlPhotoDisclosure = (string)($rLine['anh_disclosure_label'] ?? '');
                ?>
                <div class="booking-room-info" style="<?= $isMultiRoomType ? 'padding:12px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc' : '' ?>">
                    <div class="booking-room-media">
                        <img src="<?= e($rlPhotoUrl) ?>"
                             alt="<?= e((string)$rLine['ten_loai_phong']) ?>" class="booking-room-img">
                        <?php if ($rlPhotoForensic === 'REAL_GENERIC_ROOM_PHOTO' && $rlPhotoDisclosure !== ''): ?>
                        <span class="bo-room-photo-disclosure" data-photo-forensic="REAL_GENERIC_ROOM_PHOTO">
                            <i class="fa-solid fa-camera" aria-hidden="true"></i> <?= e($rlPhotoDisclosure) ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    <div class="booking-room-detail" style="flex:1;min-width:0">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap">
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                                <h3 style="margin:0"><?= e((string)$rLine['ten_loai_phong']) ?></h3>
                                <?php if ($rlHangChuan !== ''): ?>
                                <span style="display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;background:#f1f5f9;border:1px solid #cbd5e1;color:#334155;font-size:11px;font-weight:700"><?= e($rlHangChuan) ?></span>
                                <?php endif; ?>
                            </div>
                            <span style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;background:#e0f2fe;color:#0369a1;font-size:12px;font-weight:800">
                                ×<?= $rlQty ?> phòng
                            </span>
                        </div>
                        <div class="booking-room-features" style="margin-top:6px">
                            <?php if ($rlBedSummary !== ''): ?>
                            <span class="bo-bed-pill"><i class="fa-solid fa-bed" aria-hidden="true"></i> <?= e($rlBedSummary) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($rLine['dien_tich_m2'])): ?>
                            <span><i class="fa-solid fa-expand" aria-hidden="true"></i> <?= (int)$rLine['dien_tich_m2'] ?>m²</span>
                            <?php endif; ?>
                            <span><i class="fa-solid fa-user" aria-hidden="true"></i> <?= e($rlCapLabel) ?></span>
                            <span><i class="fa-solid fa-users" aria-hidden="true"></i> Phân bổ: <?= (int)$rLine['so_nguoi_lon'] ?> người lớn<?= (int)$rLine['so_tre_em'] > 0 ? (', ' . (int)$rLine['so_tre_em'] . ' trẻ em') : '' ?></span>
                        </div>
                        <?php
                        $rlSlots = is_array($rLine['slot_allocations'] ?? null) ? $rLine['slot_allocations'] : [];
                        if (count($rlSlots) > 1):
                            $slotPartsVi = [];
                            foreach ($rlSlots as $slIdx => $slInfo) {
                                $slA = (int)($slInfo['adults'] ?? 1);
                                $slC = (int)($slInfo['children'] ?? 0);
                                $slotPartsVi[] = 'Phòng ' . ($slIdx + 1) . ': ' . $slA . ' người lớn' . ($slC > 0 ? (', ' . $slC . ' trẻ em') : '');
                            }
                        ?>
                        <div style="margin-top:5px;font-size:11.8px;color:#0369a1;background:#f0f9ff;border:1px solid #bae6fd;border-radius:7px;padding:4px 8px;line-height:1.45" data-slot-conservation="1">
                            <i class="fa-solid fa-shield-check" aria-hidden="true"></i>
                            <strong>Chi tiết từng phòng (mỗi phòng ≥ 1 người lớn):</strong> <?= e(implode(' · ', $slotPartsVi)) ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($rlBedZones !== ''): ?>
                        <div style="margin-top:4px;font-size:12px;color:#334155;line-height:1.45">
                            <i class="fa-solid fa-layer-group" style="color:var(--bo-primary,#0064D2);font-size:11px" aria-hidden="true"></i>
                            <strong>Bố trí phòng ngủ:</strong> <?= e($rlBedZones) ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($rlChildPolicy !== ''): ?>
                        <div style="margin-top:4px;font-size:11.8px;color:#475569;line-height:1.45">
                            <i class="fa-solid fa-circle-info" style="color:#0284c7;font-size:11px" aria-hidden="true"></i> <?= e($rlChildPolicy) ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($rlIsFlexBed): ?>
                        <div class="bo-bed-pref-box" style="margin-top:8px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;background:#ffffff;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
                            <label for="bed_pref_<?= $rlRid ?>" style="font-size:12.5px;font-weight:700;color:#0f172a;margin:0;display:inline-flex;align-items:center;gap:6px">
                                <i class="fa-solid fa-sliders" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Chọn cấu hình giường ưu tiên (miễn phí):
                            </label>
                            <select id="bed_pref_<?= $rlRid ?>" name="bed_pref[<?= $rlRid ?>]" style="padding:5px 10px;border:1.5px solid #cbd5e1;border-radius:7px;font-size:12.5px;color:#0f172a;background:#fff">
                                <?php foreach ($rlBedGroups as $gIdx => $gInfo): ?>
                                <option value="<?= (int)$gIdx ?>"><?= e((string)($gInfo['label'] ?? ('Lựa chọn ' . $gIdx))) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <?php if ($rlAllowExtra): ?>
                        <div class="bo-extra-bed-box" style="margin-top:8px;padding:9px 11px;border:1px dashed #93c5fd;border-radius:9px;background:#f8fbff;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
                            <label for="extra_bed_cb_<?= $rlRid ?>" style="display:flex;align-items:flex-start;gap:9px;flex:1;min-width:200px;cursor:pointer;margin:0">
                                <input type="checkbox"
                                       id="extra_bed_cb_<?= $rlRid ?>"
                                       class="bo-extra-bed-cb"
                                       name="extra_bed[<?= $rlRid ?>]"
                                       value="1"
                                       data-rid="<?= $rlRid ?>"
                                       data-fee-night="<?= $rlExtraFee ?>"
                                       data-nights="<?= $soNgay ?>"
                                       data-max-qty="<?= $rlQty ?>"
                                       style="margin-top:3px;width:16px;height:16px;accent-color:#0064D2;flex-shrink:0">
                                <span>
                                    <strong style="font-size:13px;color:#0f172a">
                                        Thêm giường phụ
                                        <?php if ($rlExtraFee > 0): ?>
                                        <span class="bo-tabular" style="color:var(--bo-primary,#0064D2)">(+<?= formatPrice($rlExtraFee) ?>/đêm)</span>
                                        <?php else: ?>
                                        <span style="color:#475569;font-weight:600">(Phí xác nhận tại khách sạn)</span>
                                        <?php endif; ?>
                                    </strong>
                                    <span style="display:block;font-size:11.8px;color:#475569;margin-top:2px">
                                        <?php if ($rlExtraFee > 0): ?>
                                        Tùy chọn không bắt buộc · Chỉ cộng vào tổng tiền khi bạn tích chọn (tối đa <?= $rlQty ?> giường phụ cho <?= $rlQty ?> phòng).
                                        <?php else: ?>
                                        Tùy chọn gửi yêu cầu kê thêm giường phụ khi nhận phòng (0 ₫ thanh toán trực tuyến).
                                        <?php endif; ?>
                                    </span>
                                </span>
                            </label>
                            <div style="display:flex;align-items:center;gap:8px">
                                <?php if ($rlQty > 1): ?>
                                <div style="display:flex;align-items:center;gap:4px">
                                    <label for="extra_bed_qty_<?= $rlRid ?>" style="font-size:12px;color:#475569;margin:0">SL:</label>
                                    <input type="number"
                                           id="extra_bed_qty_<?= $rlRid ?>"
                                           class="bo-extra-bed-qty"
                                           name="extra_bed_qty[<?= $rlRid ?>]"
                                           value="1" min="1" max="<?= $rlQty ?>"
                                           data-rid="<?= $rlRid ?>"
                                           disabled
                                           aria-label="Số giường phụ cho <?= e((string)$rLine['ten_loai_phong']) ?>"
                                           style="width:54px;padding:4px 6px;border:1.5px solid #cbd5e1;border-radius:6px;font-size:12.5px;text-align:center">
                                </div>
                                <?php endif; ?>
                                <div class="bo-tabular" id="extra_bed_sub_<?= $rlRid ?>" style="min-width:86px;text-align:right;font-size:12.5px;font-weight:700;color:#475569">
                                    0 ₫
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($isMultiRoomType && !empty($rLine['price_ok'])): ?>
                        <div style="margin-top:7px;font-size:12.5px;color:#0f172a;font-weight:700">
                            Tạm tính hạng phòng này (<?= $soNgay ?> đêm × <?= $rlQty ?> phòng): <span class="bo-tabular" style="color:var(--bo-cta-text,#C2410C)"><?= formatPrice((float)$rLine['thanh_tien']) ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="booking-policies" style="margin-top:10px">
                <span class="policy-tag policy-tag--blue"><?= e($hotelDepositPolicy['mode_label'] ?? 'Chính sách thanh toán theo KS') ?></span>
                <span class="policy-tag policy-tag--green"><?= e($hotelDepositPolicy['cancel_summary'] ?? 'Chính sách hủy theo KS') ?></span>
            </div>
        </div>

        <!-- Card 3: Thông tin liên hệ & Khách lưu trú (WR-AUTH-012 + WR-BOOK-010) -->
        <div class="booking-card">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-user-pen"></i> Thông tin người liên hệ &amp; Khách lưu trú
            </h2>
            <?php if (!$isLoggedIn): ?>
            <div class="booking-login-hint">
                <i class="fa-solid fa-circle-info"></i>
                <span>
                    <a href="<?= BASE_URL ?>dang-nhap.php?redirect=<?= urlencode($_SERVER['REQUEST_URI']) ?>">Đăng nhập</a>
                    để quản lý đặt phòng và điền nhanh từ danh sách hành khách đã lưu.
                </span>
            </div>
            <?php elseif (!empty($savedPassengers)): ?>
            <div id="boSavedPassengersBar" style="margin-bottom:14px;padding:10px 12px;border-radius:10px;background:#f0f9ff;border:1px solid #bae6fd">
                <div style="font-size:12.5px;font-weight:700;color:#0369a1;margin-bottom:6px;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap">
                    <span><i class="fa-solid fa-address-book"></i> Chọn nhanh từ hành khách đã lưu (<?= count($savedPassengers) ?>)</span>
                    <a href="<?= BASE_URL ?>hanh-khach.php" target="_blank" style="font-size:11.5px;color:var(--bo-primary,#0064D2);text-decoration:underline">Quản lý danh sách</a>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px">
                    <?php foreach ($savedPassengers as $spIdx => $sp): ?>
                    <button type="button"
                            class="bo-saved-pax-chip"
                            data-pax-index="<?= (int)$spIdx ?>"
                            style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:999px;border:1px solid #7dd3fc;background:#fff;color:#0c4a6e;font-size:12px;font-weight:600;cursor:pointer">
                        <i class="fa-solid fa-user-check fa-xs" style="color:var(--bo-primary,#0064D2)"></i>
                        <span><?= e((string)$sp['Ho_Ten']) ?></span>
                        <?php if (!empty($sp['So_Giay_To'])): ?><small style="color:#475569">· <?= e((string)$sp['So_Giay_To']) ?></small><?php endif; ?>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <div class="booking-form-grid">
                <div class="bf-field bf-field--full">
                    <label for="contact_name">Họ và tên người liên hệ <span class="req">*</span></label>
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

            <!-- Danh sách khách lưu trú thực tế (lưu vào KHACH_O) -->
            <div style="margin-top:16px;padding-top:14px;border-top:1px dashed #cbd5e1" id="boStayGuestsSection">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px">
                    <div>
                        <strong style="font-size:13.5px;color:#0f172a"><i class="fa-solid fa-passport" style="color:var(--bo-primary,#0064D2)"></i> Danh sách khách lưu trú (tùy chọn bổ sung)</strong>
                        <div style="font-size:11.8px;color:#475569">Nếu bỏ trống, hệ thống mặc định lưu người liên hệ làm khách lưu trú chính vào hồ sơ nhận phòng.</div>
                    </div>
                    <button type="button" id="btnAddStayGuestRow" style="padding:6px 11px;border-radius:8px;border:1px solid var(--bo-primary,#0064D2);background:#eff6ff;color:var(--bo-primary,#0064D2);font-size:12px;font-weight:700;cursor:pointer">
                        <i class="fa-solid fa-user-plus"></i> Thêm khách lưu trú
                    </button>
                </div>
                <div id="boStayGuestsContainer" style="display:flex;flex-direction:column;gap:8px">
                    <div class="bo-stay-guest-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;padding:10px;border:1px solid #e2e8f0;border-radius:9px;background:#f8fafc">
                        <div>
                            <label for="guest_0_name" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">Họ tên khách #1</label>
                            <input type="text" id="guest_0_name" name="guests_list[0][ho_ten]" class="bo-g-name" value="<?= e($defaultName) ?>" placeholder="Họ tên khách lưu trú" maxlength="100" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px">
                        </div>
                        <div>
                            <label for="guest_0_id" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">CCCD / Hộ chiếu</label>
                            <input type="text" id="guest_0_id" name="guests_list[0][so_giay_to]" class="bo-g-id" placeholder="Tùy chọn" maxlength="50" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px">
                        </div>
                        <div>
                            <label for="guest_0_nation" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">Quốc tịch</label>
                            <input type="text" id="guest_0_nation" name="guests_list[0][quoc_tich]" class="bo-g-nation" value="Việt Nam" maxlength="100" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px">
                        </div>
                        <div>
                            <label for="guest_0_dob" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">Ngày sinh</label>
                            <input type="date" id="guest_0_dob" name="guests_list[0][ngay_sinh]" class="bo-g-dob" max="<?= e(date('Y-m-d')) ?>" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px">
                        </div>
                    </div>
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
                        <i class="fa-solid fa-check" aria-hidden="true"></i> <?= e($inc['ten_dich_vu']) ?> (<?= e($inc['don_vi_tinh']) ?>)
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
            <p style="margin:0;color:#475569;font-size:13.5px">
                <i class="fa-solid fa-circle-info"></i> Khách sạn hiện chưa cấu hình dịch vụ đi kèm chọn thêm cho loại phòng này.
            </p>
            <?php else: ?>
            <?php if ($precheckedSvcCount > 0): ?>
            <div id="aiPreselectedServicesBanner" style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;padding:9px 12px;margin-bottom:12px;font-size:12.5px;color:#0369a1;display:flex;align-items:center;gap:8px">
                <i class="fa-solid fa-wand-magic-sparkles"></i>
                <span>Đã giữ <strong><?= (int)$precheckedSvcCount ?> dịch vụ bạn đã chủ động chọn</strong> ở bước trước. Tổng tiền bên phải đã được cập nhật — bạn có thể bỏ chọn hoặc đổi số lượng tùy ý.</span>
            </div>
            <?php elseif (!empty($aiSuggestedIds) || !empty($aiTopRecById)): ?>
            <div id="aiSuggestedOptInHint" style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:9px 12px;margin-bottom:12px;font-size:12.5px;color:#334155;display:flex;align-items:center;gap:8px">
                <i class="fa-solid fa-circle-info" style="color:#0284c7"></i>
                <span>Các dịch vụ mang nhãn <strong>Gợi ý phù hợp cho kỳ nghỉ</strong> bên dưới đang <strong>bỏ chọn mặc định</strong> — hãy chủ động tích chọn nếu bạn muốn bổ sung vào đơn đặt phòng.</span>
            </div>
            <?php endif; ?>
            <div style="display:flex;flex-direction:column;gap:10px" id="bookableServicesList">
                <?php foreach ($bookableServices['selectable'] as $svc):
                    $sid = (int)$svc['ma_dich_vu'];
                    $isFree = !empty($svc['mien_phi']);
                    $unitPrice = (float)$svc['gia_thuc_te'];
                    $isPrecheckedAi = isset($aiSvcIds[$sid]);
                    $aiMeta = $aiSvcMetaById[$sid] ?? null;
                    $isAiSuggested = $isPrecheckedAi || isset($aiSuggestedIds[$sid]) || isset($aiTopRecById[$sid]);
                    $aiReasonText = trim((string)($aiMeta['reason'] ?? ''));
                    if ($aiReasonText !== '') {
                        $aiReasonText = (string)preg_replace('/\s*\(tồn thô[^)]*\)/iu', '', $aiReasonText);
                        $aiReasonText = (string)preg_replace('/\b#96\b/u', '', $aiReasonText);
                        $aiRParts = array_values(array_filter(array_map('trim', preg_split('/\s*[·•]\s*/u', $aiReasonText) ?: []), static function (string $seg): bool {
                            return $seg !== '' && !preg_match('/^(Giá thực tế|Điểm Hybrid|Hybrid Score)/iu', $seg);
                        }));
                        $aiReasonText = implode(' · ', $aiRParts);
                    }
                    if ($isAiSuggested && $aiReasonText === '') {
                        $aiReasonText = $isPrecheckedAi
                            ? 'Dịch vụ bạn đã chủ động chọn kèm chuyến đi'
                            : 'Gợi ý phù hợp với chuyến đi — tích chọn nếu có nhu cầu';
                    }
                    $cleanSvcDesc = trim((string)($svc['mo_ta'] ?? ''));
                    $cleanSvcDesc = trim((string)preg_replace('/\s*\([^)]*nội bộ đồ án[^)]*\)/iu', '', $cleanSvcDesc));
                ?>
                <div class="booking-service-row" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;border:1.5px solid <?= $isPrecheckedAi ? '#0064D2' : ($isAiSuggested ? '#BFDBFE' : '#e2e8f0') ?>;border-radius:10px;padding:10px 12px;background:<?= $isPrecheckedAi ? '#EFF6FF' : '#fff' ?>">
                    <label for="svc_cb_<?= $sid ?>" style="display:flex;align-items:flex-start;gap:10px;flex:1;min-width:220px;cursor:pointer;margin:0">
                        <input type="checkbox"
                               id="svc_cb_<?= $sid ?>"
                               class="svc-checkbox"
                               name="selected_services[]"
                               value="<?= $sid ?>"
                               data-sid="<?= $sid ?>"
                               data-price="<?= $isFree ? 0 : $unitPrice ?>"
                               <?= $isPrecheckedAi ? 'checked' : '' ?>
                               style="margin-top:3px;width:16px;height:16px;accent-color:#0064D2">
                        <div>
                            <div style="font-weight:700;color:#0f172a;font-size:13.5px">
                                <?= e($svc['ten_dich_vu']) ?>
                                <?php if ($isAiSuggested): ?>
                                <span class="ai-svc-badge" style="background:<?= $isPrecheckedAi ? '#0064D2' : '#EFF6FF' ?>;color:<?= $isPrecheckedAi ? '#fff' : '#0064D2' ?>;font-size:11px;font-weight:700;padding:2px 8px;border-radius:12px;margin-left:4px"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> <?= $isPrecheckedAi ? 'Gợi ý · Đã chọn' : 'Gợi ý phù hợp' ?></span>
                                <?php endif; ?>
                                <?php if ($isFree): ?>
                                <span class="bo-badge bo-badge--success" style="margin-left:4px;font-size:11px;padding:2px 7px">Miễn phí</span>
                                <?php else: ?>
                                <span class="bo-badge bo-badge--neutral" style="margin-left:4px;font-size:11px;padding:2px 7px">Tùy chọn</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($isAiSuggested && $aiReasonText !== ''): ?>
                            <div class="ai-svc-rationale" style="font-size:11.8px;color:var(--bo-primary,#0064D2);margin-top:3px;font-weight:500">
                                <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> <?= e($aiReasonText) ?>
                            </div>
                            <?php endif; ?>
                            <div style="font-size:12px;color:#475569;margin-top:2px">
                                <span class="bo-tabular"><?= $isFree ? '0 ₫' : formatPrice($unitPrice) ?> / <?= e($svc['don_vi_tinh']) ?></span>
                                <?php if ($cleanSvcDesc !== ''): ?> · <?= e($cleanSvcDesc) ?><?php endif; ?>
                            </div>
                            <?php if (!empty($svc['policy_disclosure'])):
                                $svcLc    = is_array($svc['late_checkout_availability'] ?? null) ? $svc['late_checkout_availability'] : null;
                                $svcRem   = $svcLc !== null ? (int)($svcLc['remaining_turnover_slots'] ?? ($svcLc['available_turnover_rooms'] ?? 0)) : null;
                                $svcRaw   = $svcLc !== null ? (int)($svcLc['available_turnover_rooms'] ?? 0) : null;
                                $svcUsed  = $svcLc !== null ? (int)($svcLc['existing_late_checkout_rooms'] ?? 0) : 0;
                                $svcClean = $svcLc !== null ? (string)($svcLc['cleaning_buffer_disclosure'] ?? '') : '';
                            ?>
                            <div style="font-size:11.5px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:4px 8px;margin-top:5px;line-height:1.45" data-late-checkout-disclosure="1"<?= $svcRem !== null ? (' data-remaining-turnover-slots="' . $svcRem . '" data-existing-late-checkout-rooms="' . $svcUsed . '"') : '' ?>>
                                <i class="fa-regular fa-clock" aria-hidden="true"></i> <?= e((string)$svc['policy_disclosure']) ?>
                                <?php if ($svcLc !== null && !empty($svcLc['available'])): ?>
                                <span style="color:#15803D;font-weight:600"> (Ngày trả phòng hiện còn <?= $svcRem ?>/<?= $svcRaw ?> suất phòng dự phòng quay vòng<?= $svcUsed > 0 ? ('; đã có ' . $svcUsed . ' phòng giữ trả muộn') : '' ?>)</span>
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
                            <label for="svc_qty_<?= $sid ?>" style="font-size:12px;color:#475569;margin:0">SL:</label>
                            <input type="number"
                                   class="svc-qty-input"
                                   id="svc_qty_<?= $sid ?>"
                                   name="service_qty[<?= $sid ?>]"
                                   value="1" min="1" max="50"
                                   data-sid="<?= $sid ?>"
                                   aria-label="Số lượng dịch vụ <?= e($svc['ten_dich_vu']) ?>"
                                   style="width:58px;padding:4px 6px;border:1.5px solid #cbd5e1;border-radius:6px;font-size:13px;text-align:center">
                        </div>
                        <div class="bo-tabular" style="min-width:95px;text-align:right;font-size:13px;font-weight:700;color:#0f172a" id="svc_sub_<?= $sid ?>">
                            <?= $isFree ? '0 ₫' : formatPrice($unitPrice) ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- Card 4: Phương thức thanh toán theo chính sách của khách sạn -->
        <?php
        $depCalc   = calculateDepositAmountsForTotal((float)$initialDisplayTotal, $hotelDepositPolicy, (int)$rooms, (int)$soNgay);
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
                <div class="tvb-policy-row"><i class="fa-solid fa-shield-halved" style="color:var(--bo-primary,#0064D2)"></i><span><strong>Chính sách khách sạn áp dụng:</strong> <?= e($hotelDepositPolicy['mode_label']) ?> · <?= e($hotelDepositPolicy['collect_timing_label']) ?></span></div>
                <?php if ($allowDeposit || $polMode === 'prepay_100'): ?>
                <div class="tvb-policy-row"><i class="fa-regular fa-clock" style="color:#b45309"></i><span><strong>Thời hạn thanh toán cọc/trả trước:</strong> trong vòng <strong><?= (int)$hotelDepositPolicy['payment_deadline_minutes'] ?> phút</strong> · <strong>Phần còn lại:</strong> <?= e($hotelDepositPolicy['balance_timing_label']) ?></span></div>
                <?php endif; ?>
                <div class="tvb-policy-row"><i class="fa-solid fa-rotate-left" style="color:#15803D"></i><span><strong>Chính sách hoàn / hủy:</strong> <?= e($hotelDepositPolicy['cancel_summary']) ?></span></div>
            </div>

            <div class="payment-options">

                <?php if ($allowPayAtHotel): ?>
                <!-- Option 1: Không yêu cầu đặt cọc — Thanh toán tại khách sạn -->
                <label class="payment-option" id="opt_pay_hotel" for="pm_pay_at_hotel">
                    <input type="radio" id="pm_pay_at_hotel" name="payment_method" value="pay_at_hotel" <?= $defaultPm === 'pay_at_hotel' ? 'checked' : '' ?>>
                    <div class="po-icon" style="background:#f0fdf4;color:#15803D">
                        <i class="fa-solid fa-hotel" aria-hidden="true"></i>
                    </div>
                    <div class="po-body">
                        <div class="po-title">Không yêu cầu đặt cọc — Thanh toán tại khách sạn</div>
                        <div class="po-desc">Giữ phòng với mức cọc 0 ₫. Thanh toán toàn bộ khi nhận phòng tại khách sạn.</div>
                    </div>
                    <div class="po-amount">
                        <span class="po-now">Cần cọc ngay: <strong>0 ₫</strong></span>
                        <span class="po-later">Còn lại tại KS: <strong><?= formatPrice($initialDisplayTotal) ?></strong></span>
                    </div>
                </label>
                <?php endif; ?>

                <?php if ($allowDeposit): ?>
                <!-- Option 2: Đặt cọc trực tuyến qua VNPAY -->
                <label class="payment-option" id="opt_vnpay_deposit" for="pm_vnpay_deposit">
                    <input type="radio" id="pm_vnpay_deposit" name="payment_method" value="vnpay_deposit" <?= $defaultPm === 'vnpay_deposit' ? 'checked' : '' ?>>
                    <div class="po-icon" style="background:#EFF6FF;color:#0064D2">
                        <i class="fa-solid fa-building-columns" aria-hidden="true"></i>
                    </div>
                    <div class="po-body">
                        <div class="po-title">Đặt cọc <span id="optVnpayDepositTitleAmt"><?= formatPrice($tienCoc) ?></span> qua VNPAY <span class="po-badge po-badge--blue">Cổng VNPAY</span></div>
                        <div class="po-desc"><?= e($depShort) ?> · <?= e($hotelDepositPolicy['collect_timing_label']) ?> · Phần còn lại: <?= e($hotelDepositPolicy['balance_timing_label']) ?>.</div>
                    </div>
                    <div class="po-amount">
                        <span class="po-now">Thanh toán ngay: <strong style="color:#0064D2"><?= formatPrice($tienCoc) ?></strong></span>
                        <span class="po-later">Còn lại: <strong><?= formatPrice($conLai) ?></strong></span>
                    </div>
                </label>
                <?php endif; ?>

                <?php if ($allowFullPay): ?>
                <!-- Option 3: Thanh toán đủ 100% qua VNPAY -->
                <label class="payment-option" id="opt_vnpay_full" for="pm_vnpay_full">
                    <input type="radio" id="pm_vnpay_full" name="payment_method" value="vnpay_full" <?= $defaultPm === 'vnpay_full' ? 'checked' : '' ?>>
                    <div class="po-icon" style="background:#EFF6FF;color:#0064D2">
                        <i class="fa-solid fa-credit-card" aria-hidden="true"></i>
                    </div>
                    <div class="po-body">
                        <div class="po-title">Thanh toán <span id="optVnpayFullTitleAmt"><?= formatPrice($initialDisplayTotal) ?></span> qua VNPAY <span class="po-badge po-badge--blue">Cổng VNPAY</span></div>
                        <div class="po-desc"><?= e($hotelDepositPolicy['collect_timing_label']) ?> · Số tiền còn lại sau thanh toán: 0 ₫.</div>
                    </div>
                    <div class="po-amount">
                        <span class="po-now">Thanh toán ngay: <strong style="color:#0064D2"><?= formatPrice($initialDisplayTotal) ?></strong></span>
                        <span class="po-later" style="color:#15803D"><i class="fa-solid fa-shield-halved fa-xs" aria-hidden="true"></i> Xác nhận tự động</span>
                    </div>
                </label>
                <?php endif; ?>

            </div><!-- /.payment-options -->

            <!-- Lịch trình thanh toán gọn (tổng chi tiết hiển thị nhất quán tại cột Tóm tắt bên phải) -->
            <div class="payment-summary-box payment-summary-box--compact" id="paymentSummaryBox">
                <span id="psbGrandTotal" class="sr-only"><?= formatPrice($initialDisplayTotal) ?></span>
                <div class="psb-row">
                    <span>Chính sách đặt cọc áp dụng</span>
                    <span id="psbDepositPolicyInfo" style="font-weight:600;color:#334155">
                        <?php if ($polMode === 'deposit_percent' || $polMode === 'deposit_fixed'): ?>
                            <?= e($depShort) ?> (<?= formatPrice($tienCoc) ?>)
                        <?php elseif ($polMode === 'prepay_100'): ?>
                            Thanh toán trước 100%
                        <?php else: ?>
                            Không yêu cầu đặt cọc (0 ₫)
                        <?php endif; ?>
                    </span>
                </div>
                <div class="psb-row psb-highlight" id="psbPayRow" style="display:flex">
                    <span id="psbPayLabel"><?= $defaultPm === 'pay_at_hotel' ? 'Thanh toán trực tuyến ngay' : 'Cần thanh toán qua VNPAY ngay' ?></span>
                    <span id="psbPayAmt" class="bo-tabular" style="color:var(--bo-primary,#0064D2);font-weight:700"><?= formatPrice($defaultPm === 'pay_at_hotel' ? 0 : ($defaultPm === 'vnpay_deposit' ? $tienCoc : $initialDisplayTotal)) ?></span>
                </div>
                <div class="psb-row" id="psbNowRow">
                    <span id="psbNowLabel">Phần còn lại (<?= e($hotelDepositPolicy['balance_timing_label']) ?>)</span>
                    <span id="psbNowAmt" class="bo-tabular" style="font-weight:700;color:var(--bo-cta-text,#C2410C)"><?= formatPrice($defaultPm === 'pay_at_hotel' ? $initialDisplayTotal : ($defaultPm === 'vnpay_deposit' ? $conLai : 0)) ?></span>
                </div>
                <div class="psb-row" style="font-size:12px;color:#475569">
                    <span>Thời hạn thanh toán</span>
                    <span>
                        <?php if ($allowDeposit || $polMode === 'prepay_100'): ?>
                            Trong vòng <?= (int)$hotelDepositPolicy['payment_deadline_minutes'] ?> phút · Phần còn lại: <?= e($hotelDepositPolicy['balance_timing_label']) ?>
                        <?php else: ?>
                            <?= e($hotelDepositPolicy['collect_timing_label']) ?>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <?php if ($allowDeposit || $allowFullPay): ?>
            <p style="margin:8px 0 0;font-size:12px;color:var(--bo-text-muted,#475569)">
                <i class="fa-solid fa-lock fa-xs" aria-hidden="true"></i> Giao dịch trực tuyến được xử lý an toàn qua cổng VNPAY (môi trường kiểm thử) và chỉ xác nhận hoàn tất sau khi cổng thanh toán phản hồi thành công.
            </p>
            <?php endif; ?>

        </div><!-- /#paymentCard -->

        <!-- Card 5: Điều khoản -->
        <div class="booking-card booking-card--terms">
            <label class="booking-terms-label" for="agree_terms">
                <input type="checkbox" id="agree_terms" name="agree_terms" value="1" required>
                <span>Tôi đồng ý với <a href="<?= BASE_URL ?>chinh-sach-huy.php" target="_blank">chính sách đặt phòng</a> và <a href="<?= BASE_URL ?>chinh-sach-huy.php" target="_blank">chính sách hủy</a> của khách sạn.</span>
            </label>
        </div>

    </div><!-- /.booking-main -->

    <!-- ── CỘT PHẢI: Tóm tắt ─────────────────────────────────────────────── -->
    <aside class="booking-sidebar booking-summary-sidebar">
        <div class="booking-summary-card" id="bookingSummary">
            <h2 class="booking-card-title">
                <i class="fa-solid fa-receipt"></i> Tóm tắt đặt phòng
            </h2>

            <div class="bs-hotel-name"><?= e($ks['Ten_Khach_San']) ?></div>
            <div class="bs-room-name"><?= e($isMultiRoomType ? boFormatBookingRoomsSummary($roomLines) : (string)($phong['Ten_Loai_Phong'] ?? '')) ?></div>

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
                <span><i class="fa-solid fa-user"></i> <?= $guests ?> người lớn<?= $children > 0 ? ', ' . $children . ' trẻ em' : '' ?></span>
                <span><i class="fa-solid fa-door-closed"></i> <?= $rooms ?> phòng<?= $isMultiRoomType ? (' (' . count($roomLines) . ' loại)') : '' ?></span>
            </div>

            <div class="bs-price-rows">
                <?php if ($isMultiRoomType): ?>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:8px 10px;margin-bottom:8px;font-size:12px">
                    <div style="font-weight:700;color:#334155;margin-bottom:4px">Chi tiết từng loại phòng (<?= $soNgay ?> đêm):</div>
                    <?php foreach ($roomLines as $rSumLine): ?>
                    <div style="display:flex;justify-content:space-between;gap:6px;padding:3px 0;color:#334155;border-bottom:1px dashed #e2e8f0">
                        <span><?= e((string)$rSumLine['ten_loai_phong']) ?> ×<?= (int)$rSumLine['so_luong_phong'] ?></span>
                        <strong><?= formatPrice((float)$rSumLine['thanh_tien']) ?></strong>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php elseif (!empty($nightlyBreakdown)): ?>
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
                <div class="bs-price-row" id="bsExtraBedRow" style="display:none">
                    <span>Giường phụ (<span id="bsExtraBedCount">0</span> giường × <?= $soNgay ?> đêm)</span>
                    <span id="bsExtraBedAmt">0 ₫</span>
                </div>
                <div class="bs-price-row" id="bsServiceRow">
                    <span>Dịch vụ đi kèm</span>
                    <span id="bsServiceAmt"><?= formatPrice($initialSvcSubtotal) ?></span>
                </div>
                <div class="bs-price-row">
                    <span>Thuế &amp; phí (<?= e($taxFeePctLabel) ?>%)</span>
                    <span><?= formatPrice($thuePhi) ?></span>
                </div>
                <div class="bs-price-row" id="bsDiscountRow" style="display:<?= $initialAutoCampaignDiscount > 0 ? 'flex' : 'none' ?>;color:#15803D;font-weight:600">
                    <span>Giảm giá (<span id="bsCouponLabel"><?= $initialAutoCampaignDiscount > 0 ? e((string)($autoCampaignPromo['label'] ?? '')) : '' ?></span>)</span>
                    <span id="bsDiscountAmt">-<?= formatPrice($initialAutoCampaignDiscount) ?></span>
                </div>
                <div class="bs-price-row" id="bsTierDiscountRow" style="display:<?= $initialTierDiscount > 0 ? 'flex' : 'none' ?>;color:var(--bo-primary,#0064D2);font-weight:600">
                    <span>Ưu đãi hạng (<span id="bsTierLabel"><?= e((string)($tierDiscountInfo['tier_name'] ?? '')) ?></span>)</span>
                    <span id="bsTierDiscountAmt">-<?= formatPrice($initialTierDiscount) ?></span>
                </div>
                <div class="bs-price-row" id="bsLoyaltyRow" style="display:none;color:#15803D;font-weight:600">
                    <span>Điểm thưởng (<span id="bsLoyaltyPtsLabel">0</span> điểm)</span>
                    <span id="bsLoyaltyAmt">-0 ₫</span>
                </div>
            </div>

            <!-- Ô nhập mã giảm giá & chương trình khuyến mãi KHUYENMAI đang mở -->
            <div style="margin:12px 0 10px;padding:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px">
                <label for="couponCodeInput" style="display:block;font-size:12.5px;font-weight:600;color:#334155;margin-bottom:6px">
                    <i class="fa-solid fa-ticket" style="color:#0284c7"></i> Mã giảm giá / Khuyến mãi
                </label>
                <?php if ($autoCampaignPromo !== null): ?>
                <div id="autoCampaignBanner" style="margin-bottom:7px;padding:6px 8px;border-radius:8px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:11.5px;color:#065f46;line-height:1.4">
                    <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                    <strong>Tự động áp dụng:</strong> <?= e((string)$autoCampaignPromo['label']) ?> (-<?= formatPrice($initialAutoCampaignDiscount) ?>).
                    <span style="display:block;color:#047857;font-size:11px">Nếu bạn nhập mã thủ công, hệ thống sẽ ưu tiên mã thủ công (không cộng dồn).</span>
                </div>
                <?php endif; ?>
                <div style="display:flex;gap:6px">
                    <input type="text" name="coupon_code" id="couponCodeInput" placeholder="Nhập mã giảm giá"
                           style="flex:1;min-width:0;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;text-transform:uppercase">
                    <button type="button" id="btnCheckCoupon"
                            style="padding:8px 12px;border:none;border-radius:8px;background:var(--bo-primary,#0064D2);color:#fff;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap">
                        Áp dụng
                    </button>
                </div>
                <div id="couponMsg" style="margin-top:6px;font-size:12px;display:none"></div>
                <?php if (!empty($publicCampaignOffers)): ?>
                <div id="publicCampaignsWrap" style="margin-top:8px;padding-top:7px;border-top:1px dashed #cbd5e1">
                    <div style="font-size:11.2px;font-weight:600;color:#475569;margin-bottom:5px">
                        <i class="fa-solid fa-tags" style="color:#0284c7"></i> Chương trình khuyến mãi đang mở (chọn 1 mã, không cộng dồn):
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:5px">
                        <?php foreach ($publicCampaignOffers as $offer):
                            $ofCode   = (string)$offer['Code'];
                            $ofMin    = (float)($offer['Gia_Tri_Don_Toi_Thieu'] ?? 0);
                            $ofLabel  = ($offer['Loai_Giam'] === 'phan_tram')
                                ? ('-' . rtrim(rtrim(number_format((float)$offer['Gia_Tri_Giam'], 2, '.', ''), '0'), '.') . '%')
                                : ('-' . number_format((float)$offer['Gia_Tri_Giam'], 0, ',', '.') . ' ₫');
                            $ofElig   = (($tienPhong + $thuePhi + $initialSvcSubtotal) + 0.01 >= $ofMin);
                            $ofTitle  = trim((string)($offer['Ten_Khuyen_Mai'] ?? '')) . ($ofMin > 0 ? (' · Đơn tối thiểu ' . formatPrice($ofMin)) : '');
                        ?>
                        <button type="button"
                                class="bo-promo-chip"
                                data-code="<?= e($ofCode) ?>"
                                data-min-order="<?= (float)$ofMin ?>"
                                title="<?= e($ofTitle) ?>"
                                <?= $ofElig ? '' : 'disabled' ?>>
                            <span><?= e($ofCode) ?></span>
                            <strong><?= e($ofLabel) ?></strong>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- [BC172 Wave 4 — WR-BOOK-008/015] Điểm thưởng BookingOne -->
            <div class="bo-loyalty-box <?= (!$isLoggedIn || $loyaltyAvailablePoints <= 0) ? 'bo-loyalty-box--empty' : '' ?>" id="loyaltyRedemptionBox"
                 data-available-points="<?= (int)$loyaltyAvailablePoints ?>"
                 data-max-cap-vnd="<?= (int)$loyaltyMaxCapVnd ?>">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:6px">
                    <span style="font-size:12.5px;font-weight:700;color:#0f172a">
                        <i class="fa-solid fa-star" style="color:#d97706"></i> Điểm thưởng BookingOne
                    </span>
                    <?php if ($isLoggedIn): ?>
                    <span style="font-size:11px;font-weight:700;padding:2px 7px;border-radius:999px;background:#fff;border:1px solid #e2e8f0;color:<?= e($loyaltyTierColor) ?>">
                        <i class="fa-solid <?= e($loyaltyTierIcon) ?>"></i> <?= e($loyaltyTierName) ?> · <?= number_format($loyaltyAvailablePoints) ?> điểm
                    </span>
                    <?php else: ?>
                    <span style="font-size:11px;font-weight:600;color:#475569">Thành viên</span>
                    <?php endif; ?>
                </div>
                <?php if (!$isLoggedIn): ?>
                <div style="font-size:11.8px;color:#475569;line-height:1.45">
                    <a href="<?= BASE_URL ?>dang-nhap.php?redirect=<?= urlencode($_SERVER['REQUEST_URI']) ?>" style="color:var(--bo-primary,#0064D2);font-weight:600">Đăng nhập</a>
                    để đổi điểm thưởng (<strong>1 điểm = 100 ₫</strong>, tối đa <strong>10% tiền phòng</strong>).
                </div>
                <?php elseif ($loyaltyAvailablePoints > 0 && $loyaltyMaxRedeemablePts > 0): ?>
                <label for="useLoyaltyPointsInput" style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;margin:0;font-size:12.5px;color:#0f172a;line-height:1.4">
                    <input type="checkbox"
                           name="use_loyalty_points"
                           id="useLoyaltyPointsInput"
                           value="1"
                           <?= $defaultUseLoyalty ? 'checked' : '' ?>
                           style="margin-top:2px;width:15px;height:15px;accent-color:#d97706">
                    <span>
                        Dùng <strong id="loyaltyUsePtsText"><?= number_format($loyaltyMaxRedeemablePts) ?> điểm</strong>
                        (giảm <strong id="loyaltyUseAmtText" style="color:#15803D"><?= formatPrice($loyaltyPreviewDiscount) ?></strong>)
                    </span>
                </label>
                <div style="margin-top:5px;font-size:11.2px;color:#78350f;line-height:1.4">
                    Tỷ lệ <strong>1 điểm = 100 ₫</strong> · Trần tối đa 10% tiền phòng (<?= formatPrice($loyaltyMaxCapVnd) ?>).<?php if ($loyaltyRedeemedPoints > 0): ?> Đã tích <?= number_format($loyaltyEarnedPoints) ?> · Đã đổi <?= number_format($loyaltyRedeemedPoints) ?> điểm.<?php endif; ?>
                </div>
                <?php else: ?>
                <label for="useLoyaltyPointsInput" style="display:flex;align-items:flex-start;gap:8px;cursor:not-allowed;margin:0;font-size:12.2px;color:#475569;line-height:1.4">
                    <input type="checkbox"
                           name="use_loyalty_points"
                           id="useLoyaltyPointsInput"
                           value="1"
                           disabled
                           style="margin-top:2px;width:15px;height:15px">
                    <span>
                        <?php if ($loyaltyAvailablePoints <= 0): ?>
                        Hiện có <strong>0 điểm</strong> khả dụng để quy đổi.
                        <?php else: ?>
                        Tiền phòng chưa đạt mức quy đổi tối thiểu 1 điểm (100 ₫).
                        <?php endif; ?>
                    </span>
                </label>
                <div style="margin-top:4px;font-size:11.2px;color:#475569;line-height:1.4">
                    Tích 1 điểm / 10.000 ₫ cho mỗi đơn đã trả phòng &amp; thanh toán đủ (1 điểm = 100 ₫, tối đa 10% tiền phòng).
                </div>
                <?php endif; ?>
            </div>

            <div class="bs-total-row">
                <div>
                    <span>Tổng thanh toán</span>
                    <div style="font-size:11px;font-weight:500;color:#64748b">Đã gồm thuế &amp; phí bắt buộc</div>
                </div>
                <span class="bs-total-amount" id="bsTotalAmt"><?= formatPrice($initialDisplayTotal) ?></span>
            </div>

            <div class="tvb-pay-split" id="bsPaySplitBox">
                <div class="tvb-pay-split__row">
                    <span id="bsPayNowLabel"><?= $defaultPm === 'pay_at_hotel' ? 'Thanh toán ngay (cọc)' : 'Cần thanh toán ngay' ?></span>
                    <strong id="bsPayNowAmt" style="color:#1d4ed8"><?= formatPrice($defaultPm === 'pay_at_hotel' ? 0 : ($defaultPm === 'vnpay_deposit' ? $tienCoc : $initialDisplayTotal)) ?></strong>
                </div>
                <div class="tvb-pay-split__row">
                    <span id="bsPayLaterLabel">Còn lại (<?= e($hotelDepositPolicy['balance_timing_label']) ?>)</span>
                    <strong id="bsPayLaterAmt" style="color:var(--bo-cta-text,#C2410C)"><?= formatPrice($defaultPm === 'pay_at_hotel' ? $initialDisplayTotal : ($defaultPm === 'vnpay_deposit' ? $conLai : 0)) ?></strong>
                </div>
            </div>

            <button type="submit" class="booking-submit-btn" id="mainBookingSubmitBtn"
                    <?= $warningPhong ? 'disabled' : '' ?>>
                <?php if ($defaultPm === 'vnpay_deposit'): ?>
                <i class="fa-solid fa-building-columns"></i> Đặt cọc <?= formatPrice($tienCoc) ?> qua VNPAY
                <?php elseif ($defaultPm === 'vnpay_full'): ?>
                <i class="fa-solid fa-credit-card"></i> Thanh toán <?= formatPrice($initialDisplayTotal) ?> qua VNPAY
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
</main><!-- /.booking-page -->

<script<?= boCspNonceAttr() ?>>
var BASE_ROOM_TOTAL = <?= json_encode((float)($tienPhong ?? 0)) ?>;
var BASE_ROOM_PLUS_TAX = <?= json_encode((float)(($tienPhong + $thuePhi) ?? 0)) ?>;
var TAX_FEE_PCT = <?= json_encode((float)($taxFeePct ?? 0.0)) ?>;
var TAX_BASE_POLICY = <?= json_encode((string)($taxBasePolicy ?? 'room_only'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var AUTO_CAMPAIGN_ACTIVE = <?= $autoCampaignPromo !== null ? 'true' : 'false' ?>;
var AUTO_CAMPAIGN_LABEL  = <?= json_encode((string)($autoCampaignPromo['label'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
var AUTO_CAMPAIGN_TYPE   = <?= json_encode((string)($autoCampaignPromo['loai_giam'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var AUTO_CAMPAIGN_VALUE  = <?= json_encode((float)($autoCampaignPromo['gia_tri_giam'] ?? 0)) ?>;
var AUTO_CAMPAIGN_MIN    = <?= json_encode((float)($autoCampaignPromo['min_order'] ?? 0)) ?>;
var MANUAL_COUPON_APPLIED = false;
var MANUAL_COUPON_LABEL   = '';
var MANUAL_COUPON_TYPE    = '';
var MANUAL_COUPON_VALUE   = 0;
var CURRENT_DISCOUNT = <?= json_encode((float)$initialAutoCampaignDiscount) ?>;
var TIER_DISCOUNT_ACTIVE = <?= !empty($tierDiscountInfo['applied']) ? 'true' : 'false' ?>;
var TIER_DISCOUNT_PCT    = <?= json_encode((float)($tierDiscountInfo['discount_pct'] ?? 0.0)) ?>;
var TIER_DISCOUNT_CAP    = <?= json_encode((float)($tierDiscountInfo['max_discount'] ?? 0.0)) ?>;
var TIER_DISCOUNT_LABEL  = <?= json_encode((string)($tierDiscountInfo['tier_name'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
var LOYALTY_POINT_VND_RATE   = <?= (int)$loyaltyPointVndRate ?>;
var LOYALTY_AVAILABLE_POINTS = <?= (int)$loyaltyAvailablePoints ?>;
var LOYALTY_MAX_CAP_VND      = <?= (int)$loyaltyMaxCapVnd ?>;
var SAVED_PASSENGERS_DATA    = <?= json_encode($savedPassengers ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
var TONG_TIEN = <?= json_encode((float)($initialDisplayTotal ?? 0)) ?>;
var TIEN_COC  = <?= json_encode((float)($tienCoc ?? 0)) ?>;
var CON_LAI   = <?= json_encode((float)($conLai ?? 0)) ?>;
var DEP_POLICY_MODE  = <?= json_encode($polMode ?? 'unverified', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var DEP_POLICY_PCT   = <?= json_encode((float)($hotelDepositPolicy['deposit_percent'] ?? 0), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var DEP_POLICY_FIXED = <?= json_encode((float)($hotelDepositPolicy['deposit_fixed'] ?? 0), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var DEP_SHORT_LABEL  = <?= json_encode($depShort ?? 'Đặt cọc', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
var BAL_TIMING_LABEL = <?= json_encode((string)($hotelDepositPolicy['balance_timing_label'] ?? 'Tại khách sạn'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

function fmtVND(n) { return Math.round(n).toLocaleString('vi-VN') + ' ₫'; }

function computePreviewDeposit(total) {
    if (total <= 0 || DEP_POLICY_MODE === 'no_deposit' || DEP_POLICY_MODE === 'unverified') return 0;
    if (DEP_POLICY_MODE === 'deposit_percent') return Math.min(total, Math.round(total * (DEP_POLICY_PCT / 100.0)));
    if (DEP_POLICY_MODE === 'deposit_fixed') return Math.min(total, Math.round(DEP_POLICY_FIXED));
    return Math.round(total);
}

function recalculateBookingTotal() {
    var extraBedSubtotal = 0;
    var extraBedCount = 0;
    document.querySelectorAll('.bo-extra-bed-cb').forEach(function(cb) {
        var rid = cb.getAttribute('data-rid');
        var feeNight = parseFloat(cb.getAttribute('data-fee-night') || '0') || 0;
        var nights = Math.max(1, parseInt(cb.getAttribute('data-nights') || '1', 10) || 1);
        var maxQty = Math.max(1, parseInt(cb.getAttribute('data-max-qty') || '1', 10) || 1);
        var qtyInput = document.getElementById('extra_bed_qty_' + rid);
        var qty = 1;
        if (qtyInput) {
            qtyInput.disabled = !cb.checked;
            qty = Math.max(1, Math.min(maxQty, parseInt(qtyInput.value || '1', 10) || 1));
            qtyInput.value = qty;
        }
        var lineAmt = cb.checked ? (feeNight * qty * nights) : 0;
        var subEl = document.getElementById('extra_bed_sub_' + rid);
        if (subEl) {
            subEl.textContent = cb.checked ? (feeNight > 0 ? ('+' + fmtVND(lineAmt)) : 'Xác nhận tại KS') : '0 ₫';
            subEl.style.color = cb.checked ? 'var(--bo-primary, #0064D2)' : '#475569';
        }
        if (cb.checked) {
            extraBedCount += qty;
            extraBedSubtotal += lineAmt;
        }
    });

    var bsExtraBedRow = document.getElementById('bsExtraBedRow');
    var bsExtraBedCnt = document.getElementById('bsExtraBedCount');
    var bsExtraBedAmt = document.getElementById('bsExtraBedAmt');
    if (bsExtraBedRow && bsExtraBedAmt) {
        if (extraBedCount > 0) {
            bsExtraBedRow.style.display = 'flex';
            if (bsExtraBedCnt) bsExtraBedCnt.textContent = String(extraBedCount);
            bsExtraBedAmt.textContent = extraBedSubtotal > 0 ? fmtVND(extraBedSubtotal) : 'Xác nhận tại KS';
        } else {
            bsExtraBedRow.style.display = 'none';
            if (bsExtraBedCnt) bsExtraBedCnt.textContent = '0';
            bsExtraBedAmt.textContent = '0 ₫';
        }
    }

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

    var dynamicTaxableBase = BASE_ROOM_TOTAL;
    if (TAX_BASE_POLICY === 'full_pre_discount_subtotal') {
        dynamicTaxableBase = BASE_ROOM_TOTAL + extraBedSubtotal + svcSubtotal;
    } else if (TAX_BASE_POLICY === 'room_plus_extra_bed') {
        dynamicTaxableBase = BASE_ROOM_TOTAL + extraBedSubtotal;
    }
    var dynamicTaxAmt = (TAX_FEE_PCT > 0) ? Math.round(dynamicTaxableBase * (TAX_FEE_PCT / 100.0)) : 0;
    var grossTotal = (TAX_BASE_POLICY === 'room_only')
        ? Math.max(0, BASE_ROOM_PLUS_TAX + extraBedSubtotal + svcSubtotal)
        : Math.max(0, BASE_ROOM_TOTAL + extraBedSubtotal + svcSubtotal + dynamicTaxAmt);

    // Cập nhật trạng thái đủ điều kiện tối thiểu cho các chip khuyến mãi công khai
    var curCodeVal = ((document.getElementById('couponCodeInput') || {}).value || '').trim().toUpperCase();
    document.querySelectorAll('.bo-promo-chip').forEach(function(chip) {
        var minOrd = parseFloat(chip.getAttribute('data-min-order') || '0') || 0;
        var chipCode = (chip.getAttribute('data-code') || '').trim().toUpperCase();
        chip.disabled = (grossTotal + 0.01 < minOrd);
        if (MANUAL_COUPON_APPLIED && curCodeVal !== '' && chipCode === curCodeVal) {
            chip.classList.add('is-selected');
        } else {
            chip.classList.remove('is-selected');
        }
    });

    // Tính giảm giá khuyến mãi / mã giảm giá (không cộng dồn auto-campaign với mã thủ công)
    var effectivePromoDiscount = 0;
    var promoLabel = '';
    if (MANUAL_COUPON_APPLIED) {
        if ((MANUAL_COUPON_TYPE === 'phan_tram' || MANUAL_COUPON_TYPE === 'percent') && MANUAL_COUPON_VALUE > 0) {
            effectivePromoDiscount = Math.min(grossTotal, Math.max(0, Math.round(grossTotal * (Math.min(100, MANUAL_COUPON_VALUE) / 100.0))));
        } else {
            effectivePromoDiscount = Math.min(grossTotal, Math.max(0, CURRENT_DISCOUNT));
        }
        promoLabel = MANUAL_COUPON_LABEL;
    } else if (AUTO_CAMPAIGN_ACTIVE && grossTotal + 0.01 >= AUTO_CAMPAIGN_MIN) {
        var rawAuto = (AUTO_CAMPAIGN_TYPE === 'phan_tram')
            ? Math.round(grossTotal * (Math.min(100, Math.max(0, AUTO_CAMPAIGN_VALUE)) / 100.0))
            : Math.round(Math.max(0, AUTO_CAMPAIGN_VALUE));
        effectivePromoDiscount = Math.min(grossTotal, Math.max(0, rawAuto));
        promoLabel = AUTO_CAMPAIGN_LABEL;
    }

    var autoBanner = document.getElementById('autoCampaignBanner');
    if (autoBanner) {
        autoBanner.style.opacity = MANUAL_COUPON_APPLIED ? '0.55' : '1';
    }

    var afterPromo = Math.max(0, grossTotal - effectivePromoDiscount);

    // Tính ưu đãi hạng thành viên theo cấu hình Admin (0 ₫ nếu chưa kích hoạt)
    var tierDiscount = 0;
    if (TIER_DISCOUNT_ACTIVE && TIER_DISCOUNT_PCT > 0 && afterPromo > 0) {
        var rawTier = Math.round(afterPromo * (Math.min(50, TIER_DISCOUNT_PCT) / 100.0));
        if (TIER_DISCOUNT_CAP > 0) rawTier = Math.min(rawTier, TIER_DISCOUNT_CAP);
        tierDiscount = Math.min(afterPromo, Math.max(0, rawTier));
    }
    var afterTier = Math.max(0, afterPromo - tierDiscount);

    var bsTierRow = document.getElementById('bsTierDiscountRow');
    var bsTierAmt = document.getElementById('bsTierDiscountAmt');
    var bsTierLbl = document.getElementById('bsTierLabel');
    if (bsTierRow && bsTierAmt) {
        if (tierDiscount > 0) {
            bsTierRow.style.display = 'flex';
            if (bsTierLbl) bsTierLbl.textContent = TIER_DISCOUNT_LABEL;
            bsTierAmt.textContent = '-' + fmtVND(tierDiscount);
        } else {
            bsTierRow.style.display = 'none';
        }
    }

    // Tính đổi Điểm thưởng BookingOne (1 điểm = LOYALTY_POINT_VND_RATE VNĐ, trần <= 10% tiền phòng, không vượt số tiền còn lại)
    var maxLoyaltyVnd = Math.min(LOYALTY_AVAILABLE_POINTS * LOYALTY_POINT_VND_RATE, LOYALTY_MAX_CAP_VND, Math.floor(afterTier));
    var eligiblePts = Math.max(0, Math.floor(maxLoyaltyVnd / LOYALTY_POINT_VND_RATE));
    var eligibleLoyaltyVnd = eligiblePts * LOYALTY_POINT_VND_RATE;

    var loyaltyUsePtsText = document.getElementById('loyaltyUsePtsText');
    var loyaltyUseAmtText = document.getElementById('loyaltyUseAmtText');
    if (loyaltyUsePtsText) loyaltyUsePtsText.textContent = eligiblePts.toLocaleString('vi-VN') + ' điểm';
    if (loyaltyUseAmtText) loyaltyUseAmtText.textContent = fmtVND(eligibleLoyaltyVnd);

    var loyaltyCb = document.getElementById('useLoyaltyPointsInput');
    var loyaltyDiscount = 0;
    var loyaltyPtsUsed = 0;
    if (loyaltyCb && loyaltyCb.checked && !loyaltyCb.disabled && eligiblePts > 0) {
        loyaltyPtsUsed = eligiblePts;
        loyaltyDiscount = eligibleLoyaltyVnd;
    }

    TONG_TIEN = Math.max(0, afterTier - loyaltyDiscount);
    TIEN_COC  = computePreviewDeposit(TONG_TIEN);
    CON_LAI   = Math.max(0, TONG_TIEN - TIEN_COC);

    var bsSvcAmt = document.getElementById('bsServiceAmt');
    if (bsSvcAmt) bsSvcAmt.textContent = fmtVND(svcSubtotal);
    var bsDiscRow = document.getElementById('bsDiscountRow');
    var bsDiscAmt = document.getElementById('bsDiscountAmt');
    var bsCouponLabel = document.getElementById('bsCouponLabel');
    if (bsDiscRow && bsDiscAmt) {
        if (effectivePromoDiscount > 0) {
            bsDiscRow.style.display = 'flex';
            if (bsCouponLabel) bsCouponLabel.textContent = promoLabel;
            bsDiscAmt.textContent = '-' + fmtVND(effectivePromoDiscount);
        } else {
            bsDiscRow.style.display = 'none';
            if (bsCouponLabel) bsCouponLabel.textContent = '';
        }
    }

    var bsLoyaltyRow = document.getElementById('bsLoyaltyRow');
    var bsLoyaltyPtsLabel = document.getElementById('bsLoyaltyPtsLabel');
    var bsLoyaltyAmt = document.getElementById('bsLoyaltyAmt');
    if (bsLoyaltyRow && bsLoyaltyAmt) {
        if (loyaltyDiscount > 0 && loyaltyPtsUsed > 0) {
            bsLoyaltyRow.style.display = 'flex';
            if (bsLoyaltyPtsLabel) bsLoyaltyPtsLabel.textContent = loyaltyPtsUsed.toLocaleString('vi-VN');
            bsLoyaltyAmt.textContent = '-' + fmtVND(loyaltyDiscount);
        } else {
            bsLoyaltyRow.style.display = 'none';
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
    var optVnpDepTitleAmt = document.getElementById('optVnpayDepositTitleAmt');
    if (optVnpDepTitleAmt) optVnpDepTitleAmt.textContent = fmtVND(TIEN_COC);
    var optVnpDepNow = document.querySelector('#opt_vnpay_deposit .po-now strong');
    if (optVnpDepNow) optVnpDepNow.textContent = fmtVND(TIEN_COC);
    var optVnpDepLater = document.querySelector('#opt_vnpay_deposit .po-later strong');
    if (optVnpDepLater) optVnpDepLater.textContent = fmtVND(CON_LAI);
    var optVnpFullTitleAmt = document.getElementById('optVnpayFullTitleAmt');
    if (optVnpFullTitleAmt) optVnpFullTitleAmt.textContent = fmtVND(TONG_TIEN);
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

    function fmt(n) { return Math.round(n).toLocaleString('vi-VN') + ' ₫'; }

    var bsNowAmt   = document.getElementById('bsPayNowAmt');
    var bsLaterAmt = document.getElementById('bsPayLaterAmt');

    if (method === 'pay_at_hotel') {
        nowLabel.textContent = 'Số tiền còn lại (' + BAL_TIMING_LABEL + ')';
        nowAmt.textContent   = fmt(TONG_TIEN);
        payRow.style.display = 'flex';
        payLabel.textContent = 'Số tiền cần chuyển qua VNPAY';
        payAmt.textContent   = '0 ₫';
        payAmt.style.color   = '#15803D';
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
    if (!codeInput || !msgEl) return;
    var code = codeInput.value.trim();
    if (!code) {
        MANUAL_COUPON_APPLIED = false;
        MANUAL_COUPON_LABEL = '';
        MANUAL_COUPON_TYPE = '';
        MANUAL_COUPON_VALUE = 0;
        CURRENT_DISCOUNT = 0;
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
                MANUAL_COUPON_APPLIED = true;
                MANUAL_COUPON_LABEL = data.code || code.toUpperCase();
                MANUAL_COUPON_TYPE = String(data.loai_giam || '');
                MANUAL_COUPON_VALUE = parseFloat(data.gia_tri_giam || 0) || 0;
                CURRENT_DISCOUNT = parseFloat(data.discount || 0) || 0;
                msgEl.style.color = '#15803D';
                msgEl.textContent = data.message || 'Áp dụng mã thành công.';
            } else {
                MANUAL_COUPON_APPLIED = false;
                MANUAL_COUPON_LABEL = '';
                MANUAL_COUPON_TYPE = '';
                MANUAL_COUPON_VALUE = 0;
                CURRENT_DISCOUNT = 0;
                msgEl.style.color = '#dc2626';
                msgEl.textContent = (data && data.message) ? data.message : 'Mã giảm giá không hợp lệ.';
            }
            recalculateBookingTotal();
        })
        .catch(function() {
            MANUAL_COUPON_APPLIED = false;
            MANUAL_COUPON_LABEL = '';
            MANUAL_COUPON_TYPE = '';
            MANUAL_COUPON_VALUE = 0;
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
    var loyaltyCb = document.getElementById('useLoyaltyPointsInput');
    if (loyaltyCb) {
        loyaltyCb.addEventListener('change', recalculateBookingTotal);
    }
    document.querySelectorAll('.bo-promo-chip').forEach(function(chip) {
        chip.addEventListener('click', function() {
            var codeInput = document.getElementById('couponCodeInput');
            if (!codeInput || chip.disabled) return;
            var targetCode = (chip.getAttribute('data-code') || '').trim();
            if (MANUAL_COUPON_APPLIED && codeInput.value.trim().toUpperCase() === targetCode.toUpperCase()) {
                codeInput.value = '';
            } else {
                codeInput.value = targetCode;
            }
            applyCouponCheck();
        });
    });
    document.querySelectorAll('.svc-checkbox, .svc-qty-input').forEach(function(el) {
        el.addEventListener('change', function() {
            var codeInput = document.getElementById('couponCodeInput');
            if (codeInput && codeInput.value.trim() !== '') {
                applyCouponCheck();
            }
        });
    });

    // [WR-AUTH-012 + WR-BOOK-010] Điền nhanh từ hành khách đã lưu & thêm dòng khách lưu trú KHACH_O
    var guestsContainer = document.getElementById('boStayGuestsContainer');
    var btnAddGuest = document.getElementById('btnAddStayGuestRow');
    function addStayGuestRow(prefill) {
        if (!guestsContainer) return null;
        var idx = guestsContainer.querySelectorAll('.bo-stay-guest-row').length;
        if (idx >= 20) return null;
        var row = document.createElement('div');
        row.className = 'bo-stay-guest-row';
        row.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;padding:10px;border:1px solid #e2e8f0;border-radius:9px;background:#f8fafc;position:relative';
        row.innerHTML = ''
            + '<div><label for="guest_' + idx + '_name" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">Họ tên khách #' + (idx + 1) + '</label>'
            + '<input type="text" id="guest_' + idx + '_name" name="guests_list[' + idx + '][ho_ten]" class="bo-g-name" placeholder="Họ tên khách lưu trú" maxlength="100" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px"></div>'
            + '<div><label for="guest_' + idx + '_id" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">CCCD / Hộ chiếu</label>'
            + '<input type="text" id="guest_' + idx + '_id" name="guests_list[' + idx + '][so_giay_to]" class="bo-g-id" placeholder="Tùy chọn" maxlength="50" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px"></div>'
            + '<div><label for="guest_' + idx + '_nation" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">Quốc tịch</label>'
            + '<input type="text" id="guest_' + idx + '_nation" name="guests_list[' + idx + '][quoc_tich]" class="bo-g-nation" value="Việt Nam" maxlength="100" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px"></div>'
            + '<div style="display:flex;gap:6px;align-items:flex-end"><div style="flex:1"><label for="guest_' + idx + '_dob" style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:3px">Ngày sinh</label>'
            + '<input type="date" id="guest_' + idx + '_dob" name="guests_list[' + idx + '][ngay_sinh]" class="bo-g-dob" max="<?= e(date('Y-m-d')) ?>" style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12.5px"></div>'
            + '<button type="button" class="bo-rm-guest-btn" aria-label="Xóa dòng khách #' + (idx + 1) + '" title="Xóa dòng" style="height:33px;padding:0 9px;border-radius:7px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;cursor:pointer"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>';
        guestsContainer.appendChild(row);
        var rmBtn = row.querySelector('.bo-rm-guest-btn');
        if (rmBtn) rmBtn.addEventListener('click', function(){ row.remove(); });
        if (prefill) {
            if (prefill.Ho_Ten) row.querySelector('.bo-g-name').value = prefill.Ho_Ten;
            if (prefill.So_Giay_To) row.querySelector('.bo-g-id').value = prefill.So_Giay_To;
            if (prefill.Quoc_Tich) row.querySelector('.bo-g-nation').value = prefill.Quoc_Tich;
            if (prefill.Ngay_Sinh) row.querySelector('.bo-g-dob').value = prefill.Ngay_Sinh;
        }
        return row;
    }
    if (btnAddGuest) {
        btnAddGuest.addEventListener('click', function(){ addStayGuestRow(null); });
    }
    document.querySelectorAll('.bo-saved-pax-chip').forEach(function(chip) {
        chip.addEventListener('click', function() {
            var pIdx = parseInt(chip.getAttribute('data-pax-index') || '-1', 10);
            var pax = (Array.isArray(SAVED_PASSENGERS_DATA) && pIdx >= 0) ? SAVED_PASSENGERS_DATA[pIdx] : null;
            if (!pax) return;
            var cName = document.getElementById('contact_name');
            var cEmail = document.getElementById('contact_email');
            var cPhone = document.getElementById('contact_phone');
            if (cName && !cName.value.trim() && pax.Ho_Ten) cName.value = pax.Ho_Ten;
            if (cEmail && !cEmail.value.trim() && pax.Email) cEmail.value = pax.Email;
            if (cPhone && !cPhone.value.trim() && pax.So_Dien_Thoai) cPhone.value = pax.So_Dien_Thoai;
            if (guestsContainer) {
                var targetRow = null;
                var rows = guestsContainer.querySelectorAll('.bo-stay-guest-row');
                for (var i = 0; i < rows.length; i++) {
                    var nm = rows[i].querySelector('.bo-g-name');
                    var idf = rows[i].querySelector('.bo-g-id');
                    if (nm && (!nm.value.trim() || (i === 0 && idf && !idf.value.trim()))) {
                        targetRow = rows[i];
                        break;
                    }
                }
                if (!targetRow) {
                    targetRow = addStayGuestRow(pax);
                } else {
                    if (pax.Ho_Ten) targetRow.querySelector('.bo-g-name').value = pax.Ho_Ten;
                    if (pax.So_Giay_To) targetRow.querySelector('.bo-g-id').value = pax.So_Giay_To;
                    if (pax.Quoc_Tich) targetRow.querySelector('.bo-g-nation').value = pax.Quoc_Tich;
                    if (pax.Ngay_Sinh) targetRow.querySelector('.bo-g-dob').value = pax.Ngay_Sinh;
                }
            }
        });
    });

    // [BC174 WR-NFR-002 + BC176] CSP-safe extra-bed, service & payment method listeners (0 inline on*=)
    document.querySelectorAll('.bo-extra-bed-cb').forEach(function(cb) {
        cb.addEventListener('change', function() {
            recalculateBookingTotal();
            var codeInput = document.getElementById('couponCodeInput');
            if (codeInput && codeInput.value.trim() !== '') {
                applyCouponCheck();
            }
        });
    });
    document.querySelectorAll('.bo-extra-bed-qty').forEach(function(inp) {
        inp.addEventListener('change', function() {
            recalculateBookingTotal();
            var codeInput = document.getElementById('couponCodeInput');
            if (codeInput && codeInput.value.trim() !== '') {
                applyCouponCheck();
            }
        });
        inp.addEventListener('input', recalculateBookingTotal);
    });
    document.querySelectorAll('.svc-checkbox').forEach(function(cb) {
        cb.addEventListener('change', recalculateBookingTotal);
    });
    document.querySelectorAll('.svc-qty-input').forEach(function(inp) {
        inp.addEventListener('change', recalculateBookingTotal);
        inp.addEventListener('input', recalculateBookingTotal);
    });
    document.querySelectorAll('input[name="payment_method"]').forEach(function(rad) {
        rad.addEventListener('change', function() { updatePaymentUI(rad.value); });
    });
});
</script>

<script src="<?= asset('assets/js/booking.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/booking.js') ?>"<?= boCspNonceAttr() ?>></script>
<?php include 'includes/footer.php'; ?>
