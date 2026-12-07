<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/capacity-fit-functions.php';
require_once __DIR__ . '/includes/booking-request-functions.php';
require_once __DIR__ . '/includes/multiroom-booking-functions.php';

$reqParsedItems = boParseBookingRoomItems($_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET);
$roomId  = (int)($_GET['room'] ?? $_POST['room'] ?? $_GET['room_id'] ?? $_POST['room_id'] ?? (!empty($reqParsedItems) ? (int)array_key_first($reqParsedItems) : 0));
$hotelId = (int)($_GET['hotel'] ?? $_POST['hotel'] ?? $_GET['hotel_id'] ?? $_POST['hotel_id'] ?? 0);
if (!isLoggedIn()) {
    $backParams = array_filter([
        'room' => $roomId, 'hotel' => $hotelId, 'checkin' => $_GET['checkin'] ?? '', 'checkout' => $_GET['checkout'] ?? '',
        'adults' => $_GET['adults'] ?? ($_GET['guests'] ?? ''), 'children' => $_GET['children'] ?? '', 'child_ages' => $_GET['child_ages'] ?? '',
        'room_mode' => $_GET['room_mode'] ?? '', 'rooms' => $_GET['rooms'] ?? '',
    ], static fn($v) => $v !== '' && $v !== 0);
    if (count($reqParsedItems) > 1) {
        $backParams['items'] = $reqParsedItems;
    }
    $back = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query($backParams);
    header('Location: ' . BASE_URL . 'dang-nhap.php?redirect=' . urlencode($back));
    exit;
}

$db   = (new Database())->getConnection();
$room = $roomId > 0 ? brFetchRoom($db, $roomId) : ($hotelId > 0 ? brFetchHotelForConsult($db, $hotelId) : null);
$isConsultMode = $room && empty($room['Ma_Loai_Phong']);
if ($room && !$isConsultMode) {
    $room = boEnrichRoomRowWithOccupancyAndBeds($db, $room, true);
}
$reqMultiRooms = [];
if ($room && !$isConsultMode && count($reqParsedItems) > 1) {
    foreach ($reqParsedItems as $mRid => $mQty) {
        $mRow = ($mRid === (int)$room['Ma_Loai_Phong']) ? $room : brFetchRoom($db, $mRid);
        if ($mRow && (int)$mRow['Ma_Khach_San'] === (int)$room['Ma_Khach_San']) {
            if ($mRid !== (int)$room['Ma_Loai_Phong']) {
                $mRow = boEnrichRoomRowWithOccupancyAndBeds($db, $mRow, true);
            }
            $reqMultiRooms[] = ['room_row' => $mRow, 'qty' => max(1, (int)$mQty)];
        }
    }
}
$roomCaps = ($room && !$isConsultMode)
    ? (is_array($room['occupancy_caps'] ?? null) ? $room['occupancy_caps'] : boComputeRoomOccupancyCaps($room, 1, true))
    : ['ok' => true, 'max_adults_per_room' => 200, 'max_children_per_room' => 100, 'max_total_per_room' => 200, 'adults_cap_unverified' => false, 'child_policy_unverified' => false, 'total_cap_unverified' => false];
$verifiedServices = [];
if ($room) {
    $svc = $db->prepare("SELECT dv.Ma_Dich_Vu,dv.Ten_Dich_Vu,dv.Mo_Ta,ksd.Gia_Dich_Vu,ksd.Mien_Phi,ksd.Nguon_Xac_Minh_URL
        FROM KHACHSAN_DICHVU ksd JOIN DICHVU dv ON dv.Ma_Dich_Vu=ksd.Ma_Dich_Vu
        WHERE ksd.Ma_Khach_San=:h AND ksd.Trang_Thai='active' AND ksd.Trang_Thai_Xac_Minh='da_xac_minh' AND dv.Trang_Thai='active'
        ORDER BY dv.Ten_Dich_Vu");
    $svc->execute([':h'=>(int)$room['Ma_Khach_San']]); $verifiedServices=$svc->fetchAll();
}
$errors = [];
$doneCode = '';
$defaultRoomsCount = !empty($reqParsedItems) ? max(1, array_sum($reqParsedItems)) : max(1, (int)($_GET['rooms'] ?? 1));
$form = [
    'checkin'  => (string)($_GET['checkin'] ?? date('Y-m-d', strtotime('+7 days'))),
    'checkout' => (string)($_GET['checkout'] ?? date('Y-m-d', strtotime('+8 days'))),
    'adults'   => max(1, (int)($_GET['adults'] ?? ($_GET['guests'] ?? 2))),
    'children' => max(0, (int)($_GET['children'] ?? 0)),
    'rooms'    => $defaultRoomsCount,
    'name'     => currentUserName(),
    'email'    => currentUserEmail(),
    'phone'    => '',
    'note'     => '',
];
$tripTypeInit = trim((string)($_GET['trip_type'] ?? $_POST['trip_type'] ?? ''));
$rawSvcBudgetInit = trim((string)($_GET['service_budget'] ?? $_POST['service_budget'] ?? ''));
$serviceBudgetInit = ($rawSvcBudgetInit !== '' && is_numeric($rawSvcBudgetInit) && (float)$rawSvcBudgetInit >= 0) ? (float)$rawSvcBudgetInit : null;
$needsInitRaw = $_GET['service_needs'] ?? $_POST['service_needs'] ?? [];
$needsInit = is_array($needsInitRaw) ? array_values(array_filter(array_map('trim', $needsInitRaw))) : array_values(array_filter(array_map('trim', explode(',', (string)$needsInitRaw))));
// [BC176] Không bao giờ tự tích sẵn dịch vụ trả phí từ GET ai_svc / services[]; chỉ gắn nhãn gợi ý để khách chủ động tích chọn
$suggestedSvcIds = [];
foreach (['ai_svc', 'ai_suggested', 'services'] as $sKey) {
    if (isset($_GET[$sKey])) {
        $rawAi = is_array($_GET[$sKey]) ? $_GET[$sKey] : explode(',', (string)$_GET[$sKey]);
        foreach ($rawAi as $sidRaw) {
            if (is_array($sidRaw)) continue;
            foreach (explode(',', (string)$sidRaw) as $piece) {
                $sidInt = (int)trim($piece);
                if ($sidInt > 0) $suggestedSvcIds[$sidInt] = true;
            }
        }
    }
}
$requestExtraBedOptIn = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_extra_bed']) && (string)$_POST['request_extra_bed'] === '1');

if ($room && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $errors[] = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng tải lại trang và thử lại.';
    } else {
        $v = brValidateInput($_POST, $room);
        $form = $v['data'];
        $errors = $v['errors'];

        // [BC178 Layer 5] Kiểm định 4 trạng thái chuẩn (KHÔNG regex xóa lỗi!): chặn NOT_FIT, cho phép VERIFIED_FIT & lưu metadata trên CONDITIONAL_FIT / UNKNOWN_CAPACITY
        $reqCapState        = (string)($v['capacity_fit_state'] ?? BO_CAP_UNKNOWN_CAPACITY);
        $reqNeedsAdultConf  = !empty($v['requires_adult_limit_confirmation']);
        if (!$isConsultMode && count($reqMultiRooms) > 1) {
            // Tổ hợp nhiều loại phòng: kiểm định trực tiếp bằng boValidateAggregateOccupancy (ủy quyền boClassifyComboCapacityFit)
            $vBaseOnly = brValidateInput($_POST, ['Ma_Loai_Phong' => null, 'Ma_Khach_San' => $room['Ma_Khach_San']]);
            $errors    = $vBaseOnly['errors'];
            $occRes    = boValidateAggregateOccupancy($reqMultiRooms, (int)$form['adults'], (int)$form['children'], true);
            $reqCapState       = (string)($occRes['capacity_fit_state'] ?? BO_CAP_NOT_FIT);
            $reqNeedsAdultConf = !empty($occRes['requires_adult_limit_confirmation']);
            if (empty($occRes['ok'])) {
                $errors[] = (string)($occRes['message'] ?? 'Số lượng khách vượt sức chứa tối đa của tổ hợp phòng đã chọn.');
            }
        }
        $form['capacity_fit_state']                = $reqCapState;
        $form['requires_adult_limit_confirmation'] = $reqNeedsAdultConf;

        if ($requestExtraBedOptIn && !$isConsultMode && (int)($room['Cho_Phep_Giuong_Phu'] ?? 0) !== 1) {
            $errors[] = 'Hạng phòng này không hỗ trợ kê thêm giường phụ.';
        }

        if (!$errors) {
            $saveForm = $form;
            $extraNotes = [];
            if (count($reqMultiRooms) > 1) {
                $comboParts = [];
                foreach ($reqMultiRooms as $rmEntry) {
                    $comboParts[] = (string)$rmEntry['room_row']['Ten_Loai_Phong'] . ' ×' . (int)$rmEntry['qty'];
                }
                $extraNotes[] = 'Tổ hợp phòng: ' . implode(' + ', $comboParts);
            }
            if ($requestExtraBedOptIn && !$isConsultMode && (int)($room['Cho_Phep_Giuong_Phu'] ?? 0) === 1) {
                $ebFee = isset($room['Phi_Giuong_Phu']) && is_numeric($room['Phi_Giuong_Phu']) && (float)$room['Phi_Giuong_Phu'] > 0
                    ? ('+' . number_format((float)$room['Phi_Giuong_Phu'], 0, ',', '.') . ' ₫/đêm')
                    : 'phí xác nhận tại khách sạn';
                $extraNotes[] = 'Yêu cầu thêm giường phụ (' . $ebFee . ')';
            }
            if (!empty($extraNotes)) {
                $joinedExtra = implode('; ', $extraNotes);
                $saveForm['note'] = mb_substr(trim(($saveForm['note'] !== '' ? ($saveForm['note'] . '; ') : '') . $joinedExtra), 0, 500, 'UTF-8');
            }
            try {
                $res = brCreateRequest($db, currentUserId(), $room, $saveForm, $_POST['services'] ?? []);
                if ($res['ok']) {
                    $doneCode = $res['code'];
                } else {
                    $errors[] = $res['error'];
                }
            } catch (Throwable $e) {
                $errors[] = 'Không thể gửi yêu cầu lúc này. Vui lòng thử lại sau.';
            }
        }
    }
}

$pageTitle = 'Gửi yêu cầu đặt phòng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="tvl-checkout-page">
<div class="container">
<style>
.br-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
.br-chip{border:1px solid #cbd5e1;background:#f8fafc;color:#334155;border-radius:999px;padding:5px 11px;font-size:12px;font-weight:600;cursor:pointer;transition:all .15s}
.br-chip:hover{border-color:#0194f3;color:#0264c8;background:#e8f5fe}
.bo-room-photo-disclosure{display:inline-flex;align-items:center;gap:4px;margin-top:5px;padding:3px 8px;border-radius:6px;background:#F1F5F9;color:#475569;font-size:11px;font-weight:500;line-height:1.35}
.br-consult-rooms{display:flex;flex-direction:column;gap:8px;margin-top:10px}
.br-consult-room-item{display:flex;gap:10px;align-items:flex-start;padding:8px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc;text-decoration:none;color:inherit;transition:border-color .15s,background .15s}
.br-consult-room-item:hover{border-color:#0064D2;background:#eff6ff}
.br-consult-room-thumb{width:76px;height:57px;border-radius:8px;object-fit:cover;flex-shrink:0}
</style>
<?php if (!$room): ?>
    <div class="user-empty">
        <i class="fa-solid fa-door-closed"></i>
        <p>Hạng phòng không tồn tại hoặc khách sạn chưa nhận yêu cầu đặt phòng.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn-tvl-orange">Xem danh sách khách sạn</a>
    </div>
<?php elseif ($doneCode !== ''): ?>
    <div class="tvl-stepper">
        <span class="tvl-step tvl-step--done"><i class="fa-solid fa-check"></i> 1. Chọn phòng</span>
        <i class="fa-solid fa-chevron-right fa-xs" style="color:#94a3b8"></i>
        <span class="tvl-step tvl-step--done"><i class="fa-solid fa-check"></i> 2. Gửi thông tin yêu cầu</span>
        <i class="fa-solid fa-chevron-right fa-xs" style="color:#94a3b8"></i>
        <span class="tvl-step tvl-step--active">3. Chờ khách sạn xác nhận</span>
    </div>
    <div class="tvl-checkout-card" style="border-color:#bae6fd;max-width:760px">
        <h1 style="margin:0 0 8px;font-size:23px;color:#0264c8;font-weight:800"><i class="fa-solid fa-paper-plane"></i> Đã gửi yêu cầu đặt phòng thành công</h1>
        <p style="color:#334155;line-height:1.65;margin-bottom:16px">
            Yêu cầu của bạn đã được ghi nhận với mã tra cứu <strong id="requestCode" style="background:#e8f5fe;color:#0264c8;padding:3px 9px;border-radius:6px"><?= e($doneCode) ?></strong>.
            Trạng thái hiện tại: <strong>Chờ khách sạn xác nhận</strong>.
            BookingOne <strong>không thu tiền</strong> ở bước này; nhân viên và khách sạn sẽ kiểm tra phòng trống và phản hồi trực tiếp cho bạn.
        </p>
        <div style="display:flex;gap:10px;flex-wrap:wrap">
            <a class="btn-tvl-orange" href="<?= BASE_URL ?>yeu-cau-cua-toi.php"><i class="fa-solid fa-list-check"></i> Theo dõi trạng thái yêu cầu</a>
            <a class="btn-tvl-outline" href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= (int)$room['Ma_Khach_San'] ?>">Quay lại khách sạn</a>
        </div>
    </div>
<?php else:
    $hotelThumbStmt = $db->prepare("SELECT Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San = :id AND La_Anh_Chinh = 1 ORDER BY Thu_Tu_Hien_Thi ASC LIMIT 1");
    $hotelThumbStmt->execute([':id' => (int)$room['Ma_Khach_San']]);
    $hotelThumbRaw = (string)($hotelThumbStmt->fetchColumn() ?: '');
    if ($hotelThumbRaw === '') {
        $hotelThumbFb = $db->prepare("SELECT Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San = :id ORDER BY Thu_Tu_Hien_Thi ASC LIMIT 1");
        $hotelThumbFb->execute([':id' => (int)$room['Ma_Khach_San']]);
        $hotelThumbRaw = (string)($hotelThumbFb->fetchColumn() ?: '');
    }
    $hotelThumbUrl = imageUrlKhachSan($hotelThumbRaw, (string)$room['Ten_Khach_San']);

    $roomThumbRaw = '';
    $roomThumbUrl = '';
    $consultRefRooms = [];
    if (!$isConsultMode) {
        $roomThumbStmt = $db->prepare("SELECT Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND La_Anh_Chinh = 1 ORDER BY Thu_Tu_Hien_Thi ASC LIMIT 1");
        $roomThumbStmt->execute([':rid' => (int)$room['Ma_Loai_Phong']]);
        $roomThumbRaw = (string)($roomThumbStmt->fetchColumn() ?: '');
        if ($roomThumbRaw === '') {
            $roomThumbFb = $db->prepare("SELECT Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND La_Anh_Chinh = 0 ORDER BY Thu_Tu_Hien_Thi ASC LIMIT 1");
            $roomThumbFb->execute([':rid' => (int)$room['Ma_Loai_Phong']]);
            $roomThumbRaw = (string)($roomThumbFb->fetchColumn() ?: '');
        }
        $roomThumbUrl = imageUrlPhong($roomThumbRaw, (string)$room['Ten_Loai_Phong']);
    } else {
        // [BC177] Hiển thị các hạng phòng tham khảo (kèm ảnh phòng thực từ room_library/) ngay trong chế độ tư vấn khách sạn
        try {
            $stRefRooms = $db->prepare("
                SELECT lp.Ma_Loai_Phong, lp.Ten_Loai_Phong, lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da,
                       lp.Tong_Suc_Chua_Toi_Da, lp.Dien_Tich_M2, lp.Loai_Giuong, lp.Trang_Thai_Mo_Ban,
                       (SELECT alp.Duong_Dan_Anh
                        FROM   ANH_LOAI_PHONG alp
                        WHERE  alp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND alp.La_Anh_Chinh = 1
                        ORDER  BY alp.Thu_Tu_Hien_Thi ASC
                        LIMIT  1) AS Anh_Phong
                FROM   LOAI_PHONG lp
                WHERE  lp.Ma_Khach_San = :hid
                  AND  lp.Trang_Thai = 'active'
                ORDER  BY lp.So_Nguoi_Lon_Toi_Da ASC, lp.Ma_Loai_Phong ASC
                LIMIT  6
            ");
            $stRefRooms->execute([':hid' => (int)$room['Ma_Khach_San']]);
            $consultRefRooms = $stRefRooms->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $consultRefRooms = [];
        }
    }

    $forensicLookupPaths = array_filter([$hotelThumbRaw, $roomThumbRaw]);
    foreach ($consultRefRooms as $crItem) {
        if (!empty($crItem['Anh_Phong'])) {
            $forensicLookupPaths[] = (string)$crItem['Anh_Phong'];
        }
    }
    $photoForensicMap = boFetchPhotoForensicMetaBatch($db, $forensicLookupPaths);
    $hotelThumbMeta   = boResolvePhotoForensicMeta($hotelThumbRaw, $photoForensicMap);
    $roomThumbMeta    = boResolvePhotoForensicMeta($roomThumbRaw, $photoForensicMap);
    $nightsInit = max(1, (int)round((strtotime($form['checkout']) - strtotime($form['checkin'])) / 86400));

    // [BC178 Layer 5] Đánh giá trạng thái sức chứa 4 trạng thái hiện hành để hiển thị badge trung thực
    $activeCapFit = null;
    if ($isConsultMode) {
        $activeCapState = BO_CAP_UNKNOWN_CAPACITY;
        $activeCapBadge = ['label_vi' => 'Chưa công bố sức chứa', 'detail_vi' => 'Tư vấn theo khách sạn — nhân viên sẽ xác nhận loại phòng phù hợp', 'tone' => 'slate'];
    } elseif (count($reqMultiRooms) > 1) {
        $comboItemsDisp = array_map(static fn(array $e): array => ['room' => $e['room_row'], 'qty' => (int)$e['qty']], $reqMultiRooms);
        $activeCapFit   = boClassifyComboCapacityFit($comboItemsDisp, (int)$form['adults'], (int)$form['children']);
        $activeCapState = (string)$activeCapFit['state'];
        $activeCapBadge = boFormatRoomCapacityBadgeVi($activeCapFit, true);
    } else {
        $activeCapFit   = boClassifyRoomCapacityFit($room, (int)$form['adults'], (int)$form['children'], max(1, (int)$form['rooms']));
        $activeCapState = (string)$activeCapFit['state'];
        $activeCapBadge = boFormatRoomCapacityBadgeVi($activeCapFit, true);
    }
?>
    <div class="tvl-stepper">
        <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= (int)$room['Ma_Khach_San'] ?>#rooms" class="tvl-step tvl-step--done"><i class="fa-solid fa-check"></i> 1. Chọn phòng</a>
        <i class="fa-solid fa-chevron-right fa-xs" style="color:#94a3b8"></i>
        <span class="tvl-step tvl-step--active">2. Thông tin đặt phòng</span>
        <i class="fa-solid fa-chevron-right fa-xs" style="color:#94a3b8"></i>
        <span class="tvl-step">3. Chờ khách sạn xác nhận</span>
    </div>

    <?php if ($errors): ?>
    <div class="auth-alert auth-alert--error" style="margin-bottom:14px"><i class="fa-solid fa-circle-exclamation"></i>
        <?= e(implode(' ', $errors)) ?></div>
    <?php endif; ?>

    <div class="tvl-checkout-grid">
        <form method="POST" action="<?= BASE_URL ?>yeu-cau-dat-phong.php" id="bookingRequestForm" class="tvl-checkout-card" style="display:flex;flex-direction:column;gap:22px" data-bo-double-submit-guard="1">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <?php if ($isConsultMode): ?>
            <input type="hidden" name="hotel" value="<?= (int)$room['Ma_Khach_San'] ?>">
            <?php else: ?>
            <input type="hidden" name="room" value="<?= (int)$room['Ma_Loai_Phong'] ?>">
            <?php foreach ($reqMultiRooms as $rmHidden): ?>
            <input type="hidden" name="items[<?= (int)$rmHidden['room_row']['Ma_Loai_Phong'] ?>]" value="<?= (int)$rmHidden['qty'] ?>">
            <?php endforeach; ?>
            <?php endif; ?>

            <div>
                <h1 style="margin:0 0 8px;font-size:22px;font-weight:800;color:#0f172a">
                    <?= $isConsultMode ? 'Liên hệ tư vấn đặt phòng' : 'Hoàn tất yêu cầu đặt phòng' ?>
                </h1>
                <div class="tvl-notice-strip">
                    <i class="fa-solid fa-circle-info" style="color:#0194f3;margin-right:4px"></i>
                    Chưa phát sinh giao dịch thanh toán ở bước này. Yêu cầu sau khi gửi sẽ ở trạng thái <strong>Chờ khách sạn xác nhận</strong> (giá và chính sách thanh toán áp dụng theo xác nhận của khách sạn).
                </div>
                <?php if ($activeCapState === BO_CAP_CONDITIONAL_FIT): ?>
                <div style="margin-top:10px;padding:10px 12px;border-radius:10px;background:#fffbeb;border:1px solid #fcd34d;color:#92400e;font-size:12.8px;line-height:1.5" data-capacity-fit-state="CONDITIONAL_FIT" data-requires-adult-limit-confirmation="1">
                    <i class="fa-solid fa-triangle-exclamation" style="color:#d97706"></i>
                    <strong><?= e($activeCapBadge['label_vi']) ?>:</strong> <?= e($activeCapBadge['detail_vi']) ?>.
                    Hạng phòng hiện chưa tách giới hạn người lớn — bạn vẫn có thể gửi yêu cầu tư vấn này và khách sạn sẽ xác nhận cụ thể số người lớn tối đa trước khi chốt phòng.
                </div>
                <?php elseif ($activeCapState === BO_CAP_UNKNOWN_CAPACITY && !$isConsultMode): ?>
                <div style="margin-top:10px;padding:10px 12px;border-radius:10px;background:#f8fafc;border:1px solid #cbd5e1;color:#334155;font-size:12.8px;line-height:1.5" data-capacity-fit-state="UNKNOWN_CAPACITY" data-requires-adult-limit-confirmation="1">
                    <i class="fa-solid fa-circle-question" style="color:#64748b"></i>
                    <strong><?= e($activeCapBadge['label_vi']) ?>:</strong> Hạng phòng tham khảo chưa công bố sức chứa chi tiết. Yêu cầu của bạn sẽ được gắn cờ xác nhận sức chứa để khách sạn phản hồi trực tiếp.
                </div>
                <?php endif; ?>
            </div>

            <div>
                <h2 class="tvl-section-title"><i class="fa-regular fa-calendar-days"></i> 1. Thời gian lưu trú &amp; số lượng</h2>
                <div class="tvl-field-grid">
                    <label class="tvl-field">Ngày nhận phòng<input type="date" name="checkin" id="brCheckin" value="<?= e($form['checkin']) ?>" min="<?= date('Y-m-d') ?>" required></label>
                    <label class="tvl-field">Ngày trả phòng<input type="date" name="checkout" id="brCheckout" value="<?= e($form['checkout']) ?>" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" required></label>
                    <label class="tvl-field">Người lớn<input type="number" name="adults" id="brAdults" value="<?= (int)$form['adults'] ?>" min="1" max="200" required></label>
                    <label class="tvl-field">Trẻ em<input type="number" name="children" id="brChildren" value="<?= (int)$form['children'] ?>" min="0" max="50"></label>
                    <label class="tvl-field">Số phòng<input type="number" name="rooms" id="brRooms" value="<?= (int)$form['rooms'] ?>" min="1" max="50" required></label>
                    <div class="tvl-field" style="justify-content:flex-end">
                        <span style="font-size:12px;color:#64748b">Tổng thời gian lưu trú</span>
                        <div id="brNightsBadge" style="padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;color:#0264c8;font-weight:800"><?= $nightsInit ?> đêm</div>
                    </div>
                <div id="brCapLiveWarn" style="display:none;margin-top:10px;padding:10px 12px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:13px"></div>
            </div>

            <div>
                <h2 class="tvl-section-title"><i class="fa-regular fa-address-card"></i> 2. Thông tin người liên hệ</h2>
                <div class="tvl-field-grid">
                    <label class="tvl-field" style="grid-column:1/-1">Họ tên người liên hệ<input type="text" name="name" value="<?= e($form['name']) ?>" maxlength="100" required placeholder="Nguyễn Văn A"></label>
                    <label class="tvl-field">Email nhận phản hồi<input type="email" name="email" value="<?= e($form['email']) ?>" maxlength="150" required></label>
                    <label class="tvl-field">Số điện thoại<input type="tel" name="phone" value="<?= e($form['phone']) ?>" maxlength="20" required placeholder="09xx xxx xxx"></label>
            </div>

            <div>
                <h2 class="tvl-section-title"><i class="fa-regular fa-comment-dots"></i> 3. Yêu cầu đặc biệt (không bắt buộc)</h2>
                <label class="tvl-field">
                    <textarea name="note" id="brNote" rows="3" maxlength="500" placeholder="Ví dụ: Nhận phòng sớm, phòng tầng cao, không hút thuốc..."><?= e($form['note']) ?></textarea>
                </label>
                <div class="br-chips">
                    <button type="button" class="br-chip" data-chip="Nhận phòng sớm">+ Nhận phòng sớm</button>
                    <button type="button" class="br-chip" data-chip="Phòng tầng cao">+ Phòng tầng cao</button>
                    <button type="button" class="br-chip" data-chip="Phòng không hút thuốc">+ Phòng không hút thuốc</button>
                    <button type="button" class="br-chip" data-chip="Giường phụ / Nôi em bé">+ Giường phụ / Nôi em bé</button>
                </div>
                <?php if (!$isConsultMode && (int)($room['Cho_Phep_Giuong_Phu'] ?? 0) === 1):
                    $brExtraFee = (isset($room['Phi_Giuong_Phu']) && is_numeric($room['Phi_Giuong_Phu']) && (float)$room['Phi_Giuong_Phu'] > 0)
                        ? (float)$room['Phi_Giuong_Phu'] : 0.0;
                ?>
                <div style="margin-top:12px;padding:10px 12px;border:1px dashed #93c5fd;border-radius:10px;background:#f8fbff">
                    <label for="brExtraBedOptIn" style="display:flex;align-items:flex-start;gap:9px;cursor:pointer;margin:0">
                        <input type="checkbox"
                               id="brExtraBedOptIn"
                               name="request_extra_bed"
                               value="1"
                               <?= $requestExtraBedOptIn ? 'checked' : '' ?>
                               style="margin-top:3px;width:16px;height:16px;accent-color:#0064D2;flex-shrink:0">
                        <span>
                            <strong style="font-size:13px;color:#0f172a">
                                Thêm giường phụ
                                <?php if ($brExtraFee > 0): ?>
                                <span style="color:#0064D2">(+<?= number_format($brExtraFee, 0, ',', '.') ?> ₫/đêm)</span>
                                <?php else: ?>
                                <span style="color:#475569;font-weight:600">(Phí xác nhận tại khách sạn)</span>
                                <?php endif; ?>
                            </strong>
                            <span style="display:block;font-size:12px;color:#475569;margin-top:2px">Tùy chọn không bắt buộc — đang bỏ chọn mặc định; khách sạn sẽ xác nhận tình trạng và phụ phí cụ thể.</span>
                        </span>
                    </label>
                </div>
                <?php endif; ?>
            </div>

            <?php if (!$isConsultMode && !empty($verifiedServices)):
                $svcRec = brRecommendServicesForCheckout($db, (int)$room['Ma_Khach_San'], (int)$room['Ma_Loai_Phong'], (int)$form['adults'], (int)$form['children'], $nightsInit, $tripTypeInit, $needsInit, 3, $serviceBudgetInit, $form['checkout'], (int)$form['rooms']);
                $postedServices = $_SERVER['REQUEST_METHOD'] === 'POST'
                    ? array_map('intval', (array)($_POST['services'] ?? []))
                    : [];
            ?>
            <div id="brServiceSection" data-hotel-id="<?= (int)$room['Ma_Khach_San'] ?>" data-room-id="<?= (int)$room['Ma_Loai_Phong'] ?>">
                <h2 class="tvl-section-title"><i class="fa-solid fa-concierge-bell"></i> 4. Dịch vụ đi kèm tại khách sạn (tùy chọn)</h2>
                <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:12px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px">
                    <label style="font-size:12.5px;font-weight:700;color:#334155;display:flex;align-items:center;gap:6px">
                        Chuyến đi:
                        <select name="trip_type" id="brTripType" style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;background:#fff">
                            <option value="" <?= $tripTypeInit === '' ? 'selected' : '' ?>>-- Chọn mục đích --</option>
                            <option value="cong_tac" <?= $tripTypeInit === 'cong_tac' ? 'selected' : '' ?>>Công tác</option>
                            <option value="nghi_duong" <?= $tripTypeInit === 'nghi_duong' ? 'selected' : '' ?>>Nghỉ dưỡng</option>
                            <option value="gia_dinh" <?= $tripTypeInit === 'gia_dinh' ? 'selected' : '' ?>>Gia đình</option>
                            <option value="cap_doi" <?= $tripTypeInit === 'cap_doi' ? 'selected' : '' ?>>Cặp đôi</option>
                            <option value="nhom_ban" <?= $tripTypeInit === 'nhom_ban' ? 'selected' : '' ?>>Nhóm bạn</option>
                            <option value="mot_minh" <?= $tripTypeInit === 'mot_minh' ? 'selected' : '' ?>>Đi một mình</option>
                        </select>
                    </label>
                    <label style="font-size:12.5px;font-weight:700;color:#334155;display:flex;align-items:center;gap:6px">
                        Ngân sách dịch vụ:
                        <input type="number" name="service_budget" id="brServiceBudget" min="0" step="50000"
                               value="<?= $serviceBudgetInit !== null ? e((string)(int)$serviceBudgetInit) : '' ?>"
                               placeholder="VD: 200000"
                               style="width:125px;padding:6px 9px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;background:#fff">
                    </label>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                        <span style="font-size:12px;font-weight:700;color:#475569">Ưu tiên:</span>
                        <?php foreach (['spa' => 'Spa / Thư giãn', 'dua don san bay' => 'Đưa đón sân bay', 'an_uong' => 'Ăn uống', 'giat ui' => 'Giặt ủi'] as $nk => $nl):
                            $isNeedActive = in_array($nk, $needsInit, true);
                        ?>
                        <button type="button" class="br-chip br-need-chip <?= $isNeedActive ? 'is-active' : '' ?>" data-need="<?= e($nk) ?>"
                                style="<?= $isNeedActive ? 'background:#0194f3;color:#fff;border-color:#0194f3' : '' ?>"><?= e($nl) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if (!empty($svcRec['included'])): ?>
                <div style="margin-bottom:12px;padding:9px 12px;background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px">
                    <div style="font-size:12.5px;font-weight:700;color:#5b21b6;margin-bottom:6px"><i class="fa-solid fa-gift"></i> Đã bao gồm trong giá phòng (không cần chọn thêm)</div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($svcRec['included'] as $inc): ?>
                        <span style="background:#fff;border:1px solid #ddd6fe;color:#5b21b6;font-size:12px;padding:3px 10px;border-radius:999px;font-weight:600">
                            <i class="fa-solid fa-check"></i> <?= e($inc['service_name']) ?> (0 đ)
                        </span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div id="brSvcListsWrap">
                    <?php if (!empty($svcRec['recommended'])): ?>
                    <div style="margin-bottom:12px">
                        <div style="font-size:13px;font-weight:800;color:#0264c8;margin-bottom:8px"><i class="fa-solid fa-wand-magic-sparkles"></i> Dịch vụ gợi ý phù hợp</div>
                        <div style="display:flex;flex-direction:column;gap:8px">
                            <?php foreach ($svcRec['recommended'] as $sv): $chk = in_array((int)$sv['service_id'], $postedServices, true); ?>
                            <label style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding:10px 12px;border:1.5px solid #bae6fd;background:#f0f9ff;border-radius:10px;cursor:pointer">
                                <span style="display:flex;gap:10px;align-items:flex-start">
                                    <input type="checkbox" name="services[]" value="<?= (int)$sv['service_id'] ?>" <?= $chk ? 'checked' : '' ?> style="margin-top:3px">
                                    <span>
                                        <strong style="font-size:13.5px;color:#0f172a"><?= e($sv['service_name']) ?></strong>
                                        <span style="display:inline-block;margin-left:6px;padding:2px 7px;border-radius:999px;background:#0194f3;color:#fff;font-size:11px;font-weight:700">Gợi ý phù hợp</span>
                                        <div style="font-size:12px;color:#0369a1;margin-top:2px"><?= e($sv['reason']) ?></div>
                                    </span>
                                </span>
                                <span style="font-size:12px;font-weight:700;color:#475569;white-space:nowrap"><?= e($sv['price_label']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($svcRec['others'])): ?>
                    <div>
                        <div style="font-size:13px;font-weight:700;color:#334155;margin-bottom:8px"><?= !empty($svcRec['recommended']) ? 'Các dịch vụ khác tại khách sạn' : 'Dịch vụ có tại khách sạn' ?></div>
                        <div style="display:flex;flex-direction:column;gap:8px">
                            <?php foreach ($svcRec['others'] as $sv): $chk = in_array((int)$sv['service_id'], $postedServices, true); ?>
                            <label style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding:10px 12px;border:1px solid #e2e8f0;background:#fff;border-radius:10px;cursor:pointer">
                                <span style="display:flex;gap:10px;align-items:flex-start">
                                    <input type="checkbox" name="services[]" value="<?= (int)$sv['service_id'] ?>" <?= $chk ? 'checked' : '' ?> style="margin-top:3px">
                                    <span>
                                        <strong style="font-size:13.5px;color:#0f172a"><?= e($sv['service_name']) ?></strong>
                                        <div style="font-size:12px;color:#64748b;margin-top:2px"><?= e($sv['reason']) ?></div>
                                    </span>
                                </span>
                                <span style="font-size:12px;font-weight:700;color:#475569;white-space:nowrap"><?= e($sv['price_label']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div style="margin-top:8px;font-size:12px;color:#64748b">
                    <i class="fa-solid fa-circle-info"></i> Các dịch vụ bạn chọn sẽ được gửi kèm yêu cầu để khách sạn xác nhận tình trạng và báo giá chi tiết.
            </div>
            <?php endif; ?>

            <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:6px">
                <button type="submit" class="btn-tvl-orange" id="btnSubmitRequest" style="padding:12px 24px;font-size:15px"><i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu đặt phòng</button>
                <a class="btn-tvl-outline" href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= (int)$room['Ma_Khach_San'] ?>#rooms">Quay lại chọn phòng</a>
            </div>
        </form>

        <aside class="tvl-summary-card" id="tvlSummaryCard">
            <div class="tvl-summary-compact-mobile">
                <div class="tvl-summary-compact-info">
                    <div class="tvl-summary-compact-hotel"><?= e($room['Ten_Khach_San']) ?></div>
                    <div class="tvl-summary-compact-meta">
                        <span><?= e($isConsultMode ? 'Tư vấn lưu trú' : ((int)$form['rooms'] . ' × ' . $room['Ten_Loai_Phong'])) ?></span>
                        <span>· <?= (int)$form['adults'] ?> người lớn<?= $form['children'] > 0 ? ', ' . (int)$form['children'] . ' trẻ em' : '' ?></span>
                        <span>· <?= date('d/m', strtotime($form['checkin'])) ?>–<?= date('d/m', strtotime($form['checkout'])) ?> (<?= $nightsInit ?> đêm)</span>
                        <span class="tvl-summary-compact-price">· Giá cần xác nhận</span>
                    </div>
                </div>
                <button type="button" class="tvl-summary-toggle-btn" id="tvlSummaryToggle" aria-expanded="false">
                    Xem chi tiết
                </button>
            </div>

            <div class="tvl-summary-full" id="tvlSummaryFull">
            <h2 class="tvl-section-title" style="margin-bottom:14px"><i class="fa-solid fa-receipt"></i> Tóm tắt đặt phòng</h2>
            <div style="display:flex;gap:12px;align-items:flex-start;padding-bottom:14px;border-bottom:1px solid #f1f5f9">
                <img src="<?= e($hotelThumbUrl) ?>" alt="<?= e($room['Ten_Khach_San']) ?>" style="width:68px;height:68px;border-radius:10px;object-fit:cover;flex-shrink:0">
                <div>
                    <div style="font-size:12px;color:#0194f3;font-weight:700"><?= e($room['Ten_Tinh_Thanh']) ?></div>
                    <div style="font-size:15.5px;font-weight:800;color:#0f172a;line-height:1.35"><?= e($room['Ten_Khach_San']) ?></div>
                    <?php if (($hotelThumbMeta['phan_loai_phap_y'] ?? '') === 'REAL_GENERIC_HOTEL_PHOTO' && !empty($hotelThumbMeta['disclosure_label'])): ?>
                    <span class="bo-room-photo-disclosure" data-photo-forensic="REAL_GENERIC_HOTEL_PHOTO">
                        <i class="fa-solid fa-camera" aria-hidden="true"></i> <?= e((string)$hotelThumbMeta['disclosure_label']) ?>
                    </span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isConsultMode): ?>
            <div style="padding:14px 0;border-bottom:1px solid #f1f5f9">
                <span style="display:inline-block;padding:4px 10px;border-radius:999px;background:#e8f5fe;color:#0264c8;font-size:12px;font-weight:700;margin-bottom:6px">Tư vấn lưu trú</span>
                <p style="margin:0;font-size:13px;color:#475569;line-height:1.5">Nhân viên sẽ hỗ trợ kiểm tra phòng trống và báo giá trực tiếp cho bạn.</p>
                <?php if (!empty($consultRefRooms)): ?>
                <div style="margin-top:12px;font-size:12px;font-weight:700;color:#334155">Các hạng phòng tham khảo (chọn để gửi yêu cầu cụ thể):</div>
                <div class="br-consult-rooms">
                    <?php foreach ($consultRefRooms as $cr):
                        $crId       = (int)$cr['Ma_Loai_Phong'];
                        $crPhotoUrl = imageUrlPhong($cr['Anh_Phong'] ?? null, (string)$cr['Ten_Loai_Phong']);
                        $crMeta     = boResolvePhotoForensicMeta($cr['Anh_Phong'] ?? null, $photoForensicMap);
                        $crCapTxt   = boFormatRoomCapacitySummaryText($cr);
                        $crSelectUrl = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query([
                            'room'     => $crId,
                            'checkin'  => $form['checkin'],
                            'checkout' => $form['checkout'],
                            'adults'   => (int)$form['adults'],
                            'children' => (int)$form['children'],
                            'rooms'    => (int)$form['rooms'],
                        ]);
                    ?>
                    <a href="<?= e($crSelectUrl) ?>" class="br-consult-room-item">
                        <img src="<?= e($crPhotoUrl) ?>" alt="<?= e((string)$cr['Ten_Loai_Phong']) ?>" class="br-consult-room-thumb">
                        <div style="flex:1;min-width:0">
                            <div style="font-size:12.5px;font-weight:700;color:#0f172a;line-height:1.3"><?= e((string)$cr['Ten_Loai_Phong']) ?></div>
                            <div style="font-size:11.5px;color:#475569;margin-top:2px"><?= e($crCapTxt) ?><?php if (!empty($cr['Dien_Tich_M2'])): ?> · <?= (int)$cr['Dien_Tich_M2'] ?> m²<?php endif; ?></div>
                            <?php if (($crMeta['phan_loai_phap_y'] ?? '') === 'REAL_GENERIC_ROOM_PHOTO' && !empty($crMeta['disclosure_label'])): ?>
                            <span class="bo-room-photo-disclosure" data-photo-forensic="REAL_GENERIC_ROOM_PHOTO">
                                <i class="fa-solid fa-camera" aria-hidden="true"></i> <?= e((string)$crMeta['disclosure_label']) ?>
                            </span>
                            <?php endif; ?>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php else:
                $sumBedText = trim((string)($room['bed_summary_vi'] ?? $room['Loai_Giuong'] ?? ''));
                $sumBedZones = trim((string)($room['bed_zones_vi'] ?? ''));
                $sumChildPolicy = trim((string)($room['Chinh_Sach_Tuoi_Tre_Em'] ?? ''));
                $sumCapSummary = boFormatRoomCapacitySummaryText($room);
                $sumBadgeColors = [
                    'emerald' => ['bg' => '#ecfdf5', 'fg' => '#047857', 'bd' => '#a7f3d0'],
                    'amber'   => ['bg' => '#fffbeb', 'fg' => '#92400e', 'bd' => '#fcd34d'],
                    'slate'   => ['bg' => '#f1f5f9', 'fg' => '#334155', 'bd' => '#cbd5e1'],
                    'rose'    => ['bg' => '#fff1f2', 'fg' => '#be123c', 'bd' => '#fecdd3'],
                ];
                $sumToneSty = $sumBadgeColors[$activeCapBadge['tone'] ?? 'slate'] ?? $sumBadgeColors['slate'];
            ?>
            <div style="padding:14px 0;border-bottom:1px solid #f1f5f9">
                <div style="margin-bottom:10px">
                    <img src="<?= e($roomThumbUrl) ?>" alt="<?= e($room['Ten_Loai_Phong']) ?>" style="width:100%;height:145px;border-radius:10px;object-fit:cover;display:block">
                    <?php if (($roomThumbMeta['phan_loai_phap_y'] ?? '') === 'REAL_GENERIC_ROOM_PHOTO' && !empty($roomThumbMeta['disclosure_label'])): ?>
                    <span class="bo-room-photo-disclosure" data-photo-forensic="REAL_GENERIC_ROOM_PHOTO">
                        <i class="fa-solid fa-camera" aria-hidden="true"></i> <?= e((string)$roomThumbMeta['disclosure_label']) ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div id="brSummaryRoomQtyTitle" style="font-size:15px;font-weight:800;color:#0f172a;margin-bottom:6px"><?= (int)$form['rooms'] ?> × <?= e($room['Ten_Loai_Phong']) ?></div>
                <div style="margin-bottom:6px">
                    <span style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:<?= $sumToneSty['bg'] ?>;color:<?= $sumToneSty['fg'] ?>;border:1px solid <?= $sumToneSty['bd'] ?>" data-capacity-fit-badge="<?= e($activeCapState) ?>">
                        <?= e($activeCapBadge['label_vi']) ?>
                    </span>
                </div>
                <div id="brSummaryGuestLine" style="font-size:12.5px;color:#0264c8;font-weight:700;margin-bottom:6px"><?= (int)$form['adults'] ?> người lớn<?= $form['children'] > 0 ? ', ' . (int)$form['children'] . ' trẻ em' : '' ?> · <?= (int)$form['rooms'] ?> phòng</div>
                <div style="display:flex;flex-wrap:wrap;gap:8px 12px;font-size:12.5px;color:#475569">
                    <?php if (!empty($room['Dien_Tich_M2'])): ?><span><i class="fa-solid fa-expand" style="color:#0194f3" aria-hidden="true"></i> <?= (int)$room['Dien_Tich_M2'] ?> m²</span><?php endif; ?>
                    <?php if ($sumBedText !== ''): ?><span><i class="fa-solid fa-bed" style="color:#0194f3" aria-hidden="true"></i> <?= e($sumBedText) ?></span><?php endif; ?>
                    <span><i class="fa-solid fa-users" style="color:#0194f3" aria-hidden="true"></i> <?= e($sumCapSummary) ?></span>
                </div>
                <?php if ($sumBedZones !== ''): ?>
                <div style="margin-top:6px;font-size:12px;color:#334155;line-height:1.45">
                    <i class="fa-solid fa-layer-group" style="color:#0194f3" aria-hidden="true"></i> <?= e($sumBedZones) ?>
                </div>
                <?php endif; ?>
                <?php if ($sumChildPolicy !== ''): ?>
                <div style="margin-top:6px;font-size:11.8px;color:#475569;line-height:1.45">
                    <i class="fa-solid fa-circle-info" style="color:#0284c7" aria-hidden="true"></i> <?= e($sumChildPolicy) ?>
                </div>
                <?php endif; ?>
                <?php if (count($reqMultiRooms) > 1): ?>
                <div style="margin-top:8px;padding:8px 10px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;font-size:12px;color:#334155">
                    <div style="font-weight:700;margin-bottom:4px">Tổ hợp phòng đã chọn:</div>
                    <?php foreach ($reqMultiRooms as $rmSum): ?>
                    <div style="padding:2px 0">
                        • <?= e((string)$rmSum['room_row']['Ten_Loai_Phong']) ?> ×<?= (int)$rmSum['qty'] ?>
                        <?php if (!empty($rmSum['room_row']['bed_summary_vi'])): ?>
                        (<?= e((string)$rmSum['room_row']['bed_summary_vi']) ?>)
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php
                $sumAmStmt = $db->prepare("SELECT t.Ten_Tien_Nghi FROM LOAI_PHONG_TIENNGHI lpt JOIN TIENNGHI t ON t.Ma_Tien_Nghi = lpt.Ma_Tien_Nghi WHERE lpt.Ma_Loai_Phong = :rid AND t.Trang_Thai = 'active' AND t.Loai_Tien_Nghi = 'room' ORDER BY t.Ma_Tien_Nghi ASC");
                $sumAmStmt->execute([':rid' => (int)$room['Ma_Loai_Phong']]);
                $sumAmList = $sumAmStmt->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($sumAmList)):
                ?>
                <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:10px">
                    <?php foreach ($sumAmList as $amName): ?>
                    <span style="font-size:11.5px;padding:3px 9px;border-radius:999px;background:#f1f5f9;color:#334155;font-weight:600"><i class="fa-solid fa-check" style="color:#059669"></i> <?= e($amName) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div style="padding-top:14px;display:flex;flex-direction:column;gap:9px;font-size:13px;color:#334155">
                <div style="display:flex;justify-content:space-between;align-items:center"><span>Báo giá phòng</span><strong style="color:#0264c8">Giá cần xác nhận</strong></div>
                <div style="display:flex;justify-content:space-between;align-items:center"><span>Trạng thái sau khi gửi</span><strong style="color:#0369a1">Chờ khách sạn xác nhận</strong></div>
                <div style="display:flex;justify-content:space-between;align-items:center"><span>Thanh toán</span><strong style="color:#059669">Chưa thu tiền trước</strong></div>
            </div>
            </div>
        </aside>
    </div>

    <script<?= boCspNonceAttr() ?>>
    (function(){
        const sumCard = document.getElementById('tvlSummaryCard');
        const sumBtn = document.getElementById('tvlSummaryToggle');
        if (sumCard && sumBtn) {
            sumBtn.addEventListener('click', function(){
                const open = sumCard.classList.toggle('is-expanded');
                sumBtn.textContent = open ? 'Thu gọn' : 'Xem chi tiết';
                sumBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }
    })();
    </script>

    <script<?= boCspNonceAttr() ?>>
    (function(){
        const ci = document.getElementById('brCheckin');
        const co = document.getElementById('brCheckout');
        const nb = document.getElementById('brNightsBadge');
        const note = document.getElementById('brNote');
        function updateNights(){
            if (!ci || !co || !nb) return;
            const d1 = new Date(ci.value), d2 = new Date(co.value);
            const diff = Math.round((d2 - d1) / 86400000);
            nb.textContent = (diff > 0 ? diff : 1) + ' đêm';
        }
        if (ci) ci.addEventListener('change', updateNights);
        if (co) co.addEventListener('change', updateNights);
        document.querySelectorAll('.br-chip[data-chip]').forEach(function(btn){
            btn.addEventListener('click', function(){
                if (!note) return;
                const val = btn.getAttribute('data-chip');
                if (note.value.indexOf(val) === -1) {
                    note.value = note.value.trim() ? (note.value.trim() + '; ' + val) : val;
                }
            });
        });

        // Live refresh Dịch vụ gợi ý phù hợp khi đổi chuyến đi / nhu cầu / ngày / số khách / ngân sách dịch vụ
        const svcSec = document.getElementById('brServiceSection');
        const tripSel = document.getElementById('brTripType');
        const svcBudgetEl = document.getElementById('brServiceBudget');
        const svcWrap = document.getElementById('brSvcListsWrap');
        const adultsEl = document.getElementById('brAdults');
        const childEl = document.getElementById('brChildren');
        const roomsElTop = document.getElementById('brRooms');
        function escHtml(s){ return String(s||'').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
        async function refreshServices(){
            if (!svcSec || !svcWrap) return;
            const checkedIds = new Set(Array.from(svcWrap.querySelectorAll('input[name="services[]"]:checked')).map(el => el.value));
            const needs = Array.from(document.querySelectorAll('.br-need-chip.is-active')).map(b => b.getAttribute('data-need'));
            const d1 = ci ? new Date(ci.value) : null, d2 = co ? new Date(co.value) : null;
            const nights = (d1 && d2 && d2 > d1) ? Math.round((d2 - d1) / 86400000) : 1;
            const budgetVal = svcBudgetEl && svcBudgetEl.value.trim() !== '' ? parseFloat(svcBudgetEl.value.trim()) : null;
            const res = await fetch('<?= BASE_URL ?>api/service-recommendations.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({
                    hotel_id: parseInt(svcSec.getAttribute('data-hotel-id'), 10),
                    room_type_id: parseInt(svcSec.getAttribute('data-room-id'), 10),
                    adults: adultsEl ? parseInt(adultsEl.value || '2', 10) : 2,
                    children: childEl ? parseInt(childEl.value || '0', 10) : 0,
                    rooms: roomsElTop ? parseInt(roomsElTop.value || '1', 10) : 1,
                    nights: nights,
                    checkout_date: co ? co.value : '',
                    trip_type: tripSel ? tripSel.value : '',
                    service_budget: (budgetVal !== null && !isNaN(budgetVal) && budgetVal >= 0) ? budgetVal : null,
                    service_needs: needs,
                    top_k: 3
                })
            });
            const data = await res.json();
            if (!data || !data.success) return;
            let html = '';
            if (data.recommended && data.recommended.length) {
                html += '<div style="margin-bottom:12px"><div style="font-size:13px;font-weight:800;color:#0369a1;margin-bottom:8px"><i class="fa-solid fa-wand-magic-sparkles"></i> Dịch vụ gợi ý phù hợp</div><div style="display:flex;flex-direction:column;gap:8px">';
                data.recommended.forEach(function(sv){
                    const chk = checkedIds.has(String(sv.service_id)) ? 'checked' : '';
                    html += '<label style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding:10px 12px;border:1.5px solid #bae6fd;background:#f0f9ff;border-radius:10px;cursor:pointer">'
                         + '<span style="display:flex;gap:10px;align-items:flex-start"><input type="checkbox" name="services[]" value="' + sv.service_id + '" ' + chk + ' style="margin-top:3px">'
                         + '<span><strong style="font-size:13.5px;color:#0f172a">' + escHtml(sv.service_name) + '</strong>'
                         + '<span style="display:inline-block;margin-left:6px;padding:2px 7px;border-radius:999px;background:#0284c7;color:#fff;font-size:11px;font-weight:700">Gợi ý phù hợp</span>'
                         + '<div style="font-size:12px;color:#0369a1;margin-top:2px">' + escHtml(sv.reason) + '</div></span></span>'
                         + '<span style="font-size:12px;font-weight:700;color:#475569;white-space:nowrap">' + escHtml(sv.price_label) + '</span></label>';
                });
                html += '</div></div>';
            }
            if (data.others && data.others.length) {
                html += '<div><div style="font-size:13px;font-weight:700;color:#334155;margin-bottom:8px">' + (data.recommended && data.recommended.length ? 'Các dịch vụ khác tại khách sạn' : 'Dịch vụ có tại khách sạn') + '</div><div style="display:flex;flex-direction:column;gap:8px">';
                data.others.forEach(function(sv){
                    const chk = checkedIds.has(String(sv.service_id)) ? 'checked' : '';
                    html += '<label style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding:10px 12px;border:1px solid #e2e8f0;background:#fff;border-radius:10px;cursor:pointer">'
                         + '<span style="display:flex;gap:10px;align-items:flex-start"><input type="checkbox" name="services[]" value="' + sv.service_id + '" ' + chk + ' style="margin-top:3px">'
                         + '<span><strong style="font-size:13.5px;color:#0f172a">' + escHtml(sv.service_name) + '</strong>'
                         + '<div style="font-size:12px;color:#64748b;margin-top:2px">' + escHtml(sv.reason) + '</div></span></span>'
                         + '<span style="font-size:12px;font-weight:700;color:#475569;white-space:nowrap">' + escHtml(sv.price_label) + '</span></label>';
                });
                html += '</div></div>';
            }
            svcWrap.innerHTML = html;
        }
        document.querySelectorAll('.br-need-chip').forEach(function(btn){
            btn.addEventListener('click', function(){
                const act = btn.classList.toggle('is-active');
                btn.style.background = act ? '#0284c7' : '#f8fafc';
                btn.style.color = act ? '#fff' : '#334155';
                btn.style.borderColor = act ? '#0284c7' : '#cbd5e1';
                refreshServices();
            });
        });
        [tripSel, svcBudgetEl, ci, co, adultsEl, childEl, roomsElTop].forEach(function(el){ if (el) el.addEventListener('change', refreshServices); });

        // Live đồng bộ sức chứa & tóm tắt phòng khi đổi số người/số phòng trên biểu mẫu (đồng nhất 100% với dat-phong.php)
        const roomsEl = document.getElementById('brRooms');
        const capWarnEl = document.getElementById('brCapLiveWarn');
        const sumTitleEl = document.getElementById('brSummaryRoomQtyTitle');
        const sumGuestEl = document.getElementById('brSummaryGuestLine');
        const isConsultMode = <?= $isConsultMode ? 'true' : 'false' ?>;
        const adultsCapUnverified = <?= (!$isConsultMode && !empty($roomCaps['adults_cap_unverified'])) ? 'true' : 'false' ?>;
        const totalCapUnverified = <?= (!$isConsultMode && !empty($roomCaps['total_cap_unverified'])) ? 'true' : 'false' ?>;
        const maxAPerRoom = <?= $isConsultMode ? 200 : (int)($roomCaps['max_adults_per_room'] ?? 0) ?>;
        const childUnverified = <?= (!$isConsultMode && !empty($roomCaps['child_policy_unverified'])) ? 'true' : 'false' ?>;
        const maxCPerRoom = <?= $isConsultMode ? 100 : (int)($roomCaps['max_children_per_room'] ?? 0) ?>;
        const maxTotalPerRoom = <?= $isConsultMode ? 200 : (int)($roomCaps['max_total_per_room'] ?? 0) ?>;
        const roomTypeName = <?= json_encode($isConsultMode ? 'Tư vấn lưu trú' : (string)$room['Ten_Loai_Phong'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        function syncCapacityLive() {
            if (!adultsEl || !roomsEl) return;
            const a = Math.max(1, parseInt(adultsEl.value || '1', 10) || 1);
            const c = childEl ? Math.max(0, parseInt(childEl.value || '0', 10) || 0) : 0;
            const r = Math.max(1, parseInt(roomsEl.value || '1', 10) || 1);
            if (sumTitleEl) sumTitleEl.textContent = r + ' × ' + roomTypeName;
            if (sumGuestEl) sumGuestEl.textContent = a + ' người lớn' + (c > 0 ? ', ' + c + ' trẻ em' : '') + ' · ' + r + ' phòng';
            if (!capWarnEl || isConsultMode || totalCapUnverified) {
                if (capWarnEl) {
                    capWarnEl.style.display = 'none';
                    capWarnEl.innerHTML = '';
                }
                return;
            }
            const totalGuests = a + c;
            if (adultsCapUnverified) {
                if (maxTotalPerRoom > 0 && totalGuests > maxTotalPerRoom * r) {
                    const needR = Math.max(1, Math.ceil(totalGuests / maxTotalPerRoom));
                    capWarnEl.style.display = 'block';
                    capWarnEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Tổng số khách (' + totalGuests + ' khách) vượt sức chứa tối đa của ' + r + ' phòng ' + escHtml(roomTypeName) + ' (tối đa ' + maxTotalPerRoom + ' khách/phòng). Vui lòng chọn thêm phòng hoặc đổi sang hạng phòng lớn hơn.'
                        + (needR <= 50 ? ' <button type="button" id="brBtnFixRooms" style="margin-left:6px;padding:3px 9px;border:none;border-radius:6px;background:#c2410c;color:#fff;font-weight:700;cursor:pointer">Đề xuất ' + needR + ' phòng</button>' : '');
                    const fixBtn = document.getElementById('brBtnFixRooms');
                    if (fixBtn) fixBtn.addEventListener('click', function(){ roomsEl.value = String(needR); syncCapacityLive(); });
                } else {
                    capWarnEl.style.display = 'none';
                    capWarnEl.innerHTML = '';
                }
                return;
            }
            const exceedA = (a > maxAPerRoom * r);
            const exceedC = (c > 0 && c > maxCPerRoom * r);
            const exceedT = (totalGuests > maxTotalPerRoom * r);
            if (exceedA || exceedC || exceedT) {
                const needA = Math.ceil(a / Math.max(1, maxAPerRoom));
                const needC = (c > 0 && maxCPerRoom > 0) ? Math.ceil(c / maxCPerRoom) : (c > 0 ? 999 : 1);
                const needT = Math.ceil(totalGuests / Math.max(1, maxTotalPerRoom));
                const needR = Math.max(1, needA, needC, needT);
                const childCapTxt = childUnverified ? 'chưa xác minh chính sách trẻ em (mức xác minh: 0 trẻ em)' : (maxCPerRoom + ' trẻ em');
                capWarnEl.style.display = 'block';
                capWarnEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Số khách hiện tại (' + a + ' người lớn' + (c > 0 ? ', ' + c + ' trẻ em' : '') + ') vượt sức chứa của ' + r + ' phòng ' + escHtml(roomTypeName) + ' (tối đa ' + maxAPerRoom + ' người lớn, ' + childCapTxt + ', tổng tối đa ' + maxTotalPerRoom + ' khách/phòng). Vui lòng chọn thêm phòng hoặc đổi sang hạng phòng có sức chứa lớn hơn.'
                    + (needC < 999 && needR <= 50 ? ' <button type="button" id="brBtnFixRooms" style="margin-left:6px;padding:3px 9px;border:none;border-radius:6px;background:#c2410c;color:#fff;font-weight:700;cursor:pointer">Đề xuất ' + needR + ' phòng</button>' : '');
                const fixBtn = document.getElementById('brBtnFixRooms');
                if (fixBtn) fixBtn.addEventListener('click', function(){ roomsEl.value = String(needR); syncCapacityLive(); });
            } else {
                capWarnEl.style.display = 'none';
                capWarnEl.innerHTML = '';
            }
        }
        [adultsEl, childEl, roomsEl].forEach(function(el){
            if (el) {
                el.addEventListener('change', syncCapacityLive);
                el.addEventListener('input', syncCapacityLive);
            }
        });
        syncCapacityLive();
    })();
    </script>
<?php endif; ?>
</div>
</div>
<script src="<?= asset('assets/js/booking.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/booking.js') ?>"<?= boCspNonceAttr() ?>></script>
<?php include 'includes/footer.php'; ?>
