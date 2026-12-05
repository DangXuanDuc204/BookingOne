<?php
/**
 * includes/room-card-8215.php
 * Card loại phòng cho khách sạn active (Báo cáo 91 chuẩn hóa):
 * - Không bịa giá gạch ngang (+15%), không bịa gói giá thứ 2 (+8%), không gắn cứng "Phòng phổ biến" / "Không thu tiền trước".
 * - Chỉ mở "Đặt phòng" trực tiếp khi có đủ: hợp đồng đối tác thương mại xác minh + giá xác minh + tồn phòng xác minh.
 * - Nếu loại phòng có sức chứa hợp lệ nhưng chưa xác minh giá hoặc tồn phòng: hiển thị "Giá cần xác nhận" + "Gửi yêu cầu đặt phòng".
 */
if (!isset($phong)) return;

$giaHienTai        = (float)($phong['Gia_Hien_Tai'] ?? 0);
$anhPhong          = imageUrlPhong($phong['Anh_Phong'] ?? null, $phong['Ten_Loai_Phong'] ?? '', '');
$phongConTrong     = isset($phong['Phong_Con_Trong']) ? max(0, (int)$phong['Phong_Con_Trong']) : 0;
$availInfo         = $phong['Avail_Info'] ?? null;
$requestedGuests   = isset($guests) ? max(1, (int)$guests) : 2;
$requestedChild    = isset($children) ? max(0, (int)$children) : 0;
$requestedRooms    = isset($phong['Effective_Rooms_Needed'])
    ? max(1, (int)$phong['Effective_Rooms_Needed'])
    : (isset($rooms) ? max(1, (int)$rooms) : 1);

if (!function_exists('checkRoomCapacity')) {
    require_once __DIR__ . '/inventory-functions.php';
}
$capInfo = $phong['Cap_Info'] ?? checkRoomCapacity($phong, $requestedGuests, $requestedRooms, $requestedChild);
if (!$capInfo['available']) {
    return;
}
$soNguoi           = (int)$capInfo['max_adults_per_room'];
$minRoomsSelect    = max(1, (int)$capInfo['min_rooms_needed']);
$effectiveReqRooms = max($requestedRooms, $minRoomsSelect);

$verifiedContract  = !empty($phong['Verified_Contract']);
$verifiedPayPolicy = trim((string)($phong['Verified_Pay_Policy_Txt'] ?? ''));
$priceCalc         = $phong['Price_Calc'] ?? null;
$hasValidPrice     = ($verifiedContract && $giaHienTai > 0 && ($priceCalc === null || !empty($priceCalc['ok'])));
$tongTienPhongRC   = (float)($phong['Tong_Tien_Phong'] ?? 0);
$soDemRC           = (int)($phong['So_Dem_Luu_Tru'] ?? 1);
$isRoomAvailable   = ($verifiedContract && $phongConTrong > 0 && $phongConTrong >= $effectiveReqRooms && $minRoomsSelect <= 20 && $hasValidPrice);
$maxRoomsSelect    = $isRoomAvailable ? min(20, $phongConTrong) : 0;
$selectedRooms     = $isRoomAvailable ? min(max($requestedRooms, $minRoomsSelect), $maxRoomsSelect) : $effectiveReqRooms;
$roomCardId        = 'rc_' . (int)$phong['Ma_Loai_Phong'];

$baseBookingParams = [
    'hotel_id' => $id,
    'room_id'  => (int)$phong['Ma_Loai_Phong'],
    'checkin'  => $checkinDisplay,
    'checkout' => $checkoutDisplay,
    'guests'   => $requestedGuests,
];
if ($requestedChild > 0) {
    $baseBookingParams['children'] = $requestedChild;
}
if (function_exists('appendDestinationParamsToArray')) {
    $baseBookingParams = appendDestinationParamsToArray($baseBookingParams, $destState ?? null);
}
$baseBookingUrl = BASE_URL . 'dat-phong.php?' . http_build_query($baseBookingParams);

$requestFallbackUrl = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query(array_filter([
    'room'     => (int)$phong['Ma_Loai_Phong'],
    'checkin'  => $checkinDisplay,
    'checkout' => $checkoutDisplay,
    'adults'   => $requestedGuests,
    'children' => $requestedChild,
    'rooms'    => $effectiveReqRooms,
], static fn($v) => $v !== ''));
?>
<div class="tvd-rcard">
    <div class="tvd-rcard__left">
        <div class="tvd-rcard__img-wrap">
            <img src="<?= e($anhPhong) ?>" alt="<?= e($phong['Ten_Loai_Phong']) ?>" loading="lazy">
        </div>
        <h3 class="tvd-rcard__name"><?= e($phong['Ten_Loai_Phong']) ?></h3>
        <div class="tvd-rcard__specs">
            <?php if (!empty($phong['Dien_Tich_M2'])): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-expand"></i> <?= (int)$phong['Dien_Tich_M2'] ?> m²</span>
            <?php endif; ?>
            <?php if (!empty($phong['Loai_Giuong'])): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-bed"></i> <?= e($phong['Loai_Giuong']) ?></span>
            <?php endif; ?>
            <?php if ($soNguoi > 0): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-user-group"></i> <?= $soNguoi ?> người lớn</span>
            <?php endif; ?>
            <?php if (!empty($phong['So_Tre_Em_Toi_Da'])): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-child"></i> <?= (int)$phong['So_Tre_Em_Toi_Da'] ?> trẻ em</span>
            <?php endif; ?>
        </div>
    </div>

    <div class="tvd-rcard__mid">
        <?php if (array_key_exists('_hybrid_score', $phong) && $phong['_hybrid_score'] !== null): ?>
        <div class="tvd-ai-pill"><i class="fa-solid fa-wand-magic-sparkles"></i> Đề xuất phù hợp</div>
        <p class="tvd-ai-reason"><?= e(formatPublicHybridReason((string)($phong['_hybrid_reason'] ?? ''))) ?></p>
        <?php endif; ?>

        <?php if (!empty($phong['Mo_Ta_Ngan'])): ?>
        <p class="tvd-rcard__desc"><?= e(mb_substr($phong['Mo_Ta_Ngan'], 0, 140)) ?></p>
        <?php endif; ?>

        <?php if (!empty($tnPhong)): ?>
        <div class="tvd-rcard__ams">
            <?php foreach (array_slice($tnPhong ?? [], 0, 6) as $tn): ?>
            <span class="tvd-rcard__am">
                <i class="<?= !empty($tn['Icon']) ? e($tn['Icon']) : 'fa-solid fa-check' ?>"></i>
                <?= e($tn['Ten_Tien_Nghi']) ?>
            </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="tvd-rcard__policies">
            <?php if ($verifiedPayPolicy !== ''):
                $polParts = array_filter(array_map('trim', explode('·', $verifiedPayPolicy)));
                foreach ($polParts as $pp):
                    $isGreen = (stripos($pp, 'miễn phí hủy') !== false || stripos($pp, 'hoàn') !== false);
            ?>
            <div class="tvd-rcard__pol-item <?= $isGreen ? 'tvd-rcard__pol-item--green' : '' ?>">
                <i class="fa-solid <?= $isGreen ? 'fa-circle-check' : 'fa-credit-card' ?>" style="margin-top:2px"></i>
                <span><?= e($pp) ?></span>
            </div>
            <?php endforeach; else: ?>
            <div class="tvd-rcard__pol-item tvd-rcard__pol-item--muted">
                <i class="fa-solid fa-circle-info" style="margin-top:2px"></i>
                <span>Chính sách thanh toán xác nhận theo phản hồi khách sạn</span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="tvd-rcard__right">
        <?php if ($isRoomAvailable): ?>
        <span class="tvd-rcard__avail"><i class="fa-solid fa-door-open"></i> Còn <?= $phongConTrong ?> phòng</span>
        <?php elseif ($verifiedContract && $hasValidPrice && ($availInfo['reason'] ?? '') !== 'missing_dates' && empty($availInfo['missing_dates']) && $phongConTrong === 0): ?>
        <span class="tvd-rcard__avail tvd-rcard__avail--out"><i class="fa-solid fa-ban"></i> Hết phòng</span>
        <?php else: ?>
        <span class="tvd-rcard__avail tvd-rcard__avail--wait"><i class="fa-regular fa-clock"></i> Chờ xác nhận (cần <?= $effectiveReqRooms ?> phòng)</span>
        <?php endif; ?>

        <div>
            <?php if ($hasValidPrice): ?>
                <?php if ($tongTienPhongRC > 0): ?>
                <div class="tvd-rcard__price"><?= formatPrice($tongTienPhongRC) ?></div>
                <div class="tvd-rcard__price-sub">Tổng <?= $soDemRC ?> đêm × <?= $effectiveReqRooms ?> phòng</div>
                <div class="tvd-rcard__price-sub">TB: <?= formatPrice($giaHienTai) ?> / đêm</div>
                <?php else: ?>
                <div class="tvd-rcard__price"><?= formatPrice($giaHienTai) ?></div>
                <div class="tvd-rcard__price-sub">/ phòng / đêm</div>
                <?php endif; ?>
            <?php else: ?>
            <div class="tvd-room__confirm-lbl">Giá cần xác nhận</div>
            <div class="tvd-rcard__price-sub">Liên hệ hoặc gửi yêu cầu đặt phòng</div>
            <?php endif; ?>
        </div>

        <div class="tvd-rcard__actions">
            <?php if ($isRoomAvailable): ?>
            <select class="tvd-rcard__qty" id="<?= $roomCardId ?>_qty1" aria-label="Số phòng muốn đặt">
                <?php for ($q = $minRoomsSelect; $q <= $maxRoomsSelect; $q++): ?>
                <option value="<?= $q ?>" <?= $q === $selectedRooms ? 'selected' : '' ?>><?= $q ?> phòng</option>
                <?php endfor; ?>
            </select>
            <a href="<?= e($baseBookingUrl . '&rooms=' . $selectedRooms) ?>"
               class="tvd-rcard__cta"
               id="<?= $roomCardId ?>_btn1"
               data-base="<?= e($baseBookingUrl) ?>"
               data-qty="<?= $roomCardId ?>_qty1"
               data-max="<?= $phongConTrong ?>"
               onclick="chooseRoomWithQty(this);return false;">
                <span>Đặt phòng</span>
                <i class="fa-solid fa-arrow-right fa-xs"></i>
            </a>
            <?php else: ?>
            <a href="<?= e($requestFallbackUrl) ?>"
               class="tvd-rcard__cta">
                <i class="fa-solid fa-paper-plane fa-xs"></i>
                <span>Gửi yêu cầu đặt phòng</span>
            </a>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
if (typeof chooseRoomWithQty !== 'function') {
    function chooseRoomWithQty(btn) {
        var qtyId    = btn.getAttribute('data-qty');
        var base     = btn.getAttribute('data-base');
        var maxAvail = parseInt(btn.getAttribute('data-max') || '0', 10);
        var select   = document.getElementById(qtyId);
        var rooms    = select ? parseInt(select.value, 10) : 0;
        if (!rooms || rooms < 1 || maxAvail < 1 || rooms > maxAvail) {
            alert('Số lượng phòng chọn không hợp lệ hoặc vượt quá số phòng còn trống.');
            return false;
        }
        window.location.href = base + '&rooms=' + rooms;
    }
}
</script>
