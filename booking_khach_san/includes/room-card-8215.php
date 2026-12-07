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
$multiRoomEligible = !empty($phong['Multi_Room_Eligible']);
if (!$capInfo['available'] && !$multiRoomEligible) {
    return;
}
$singleCapOk       = !empty($capInfo['available']);
$soNguoi           = max(1, (int)($capInfo['max_adults_per_room'] ?? ($phong['Max_Adults_Per_Room'] ?? ($phong['So_Nguoi_Lon_Toi_Da'] ?? 2))));
$maxChildPerRoom   = (int)($phong['Max_Children_Per_Room'] ?? (($phong['So_Tre_Em_Toi_Da'] !== null && $phong['So_Tre_Em_Toi_Da'] !== '') ? (int)$phong['So_Tre_Em_Toi_Da'] : 0));
$maxTotalPerRoom   = (!empty($phong['Tong_Suc_Chua_Toi_Da']) && (int)$phong['Tong_Suc_Chua_Toi_Da'] > 0)
    ? max($soNguoi, (int)$phong['Tong_Suc_Chua_Toi_Da'])
    : ($soNguoi + $maxChildPerRoom);
$roomBedCfg        = is_array($phong['_bed_config'] ?? null) ? $phong['_bed_config'] : null;
$roomBedIconsHtml  = function_exists('boRenderRoomBedIconsHtml')
    ? boRenderRoomBedIconsHtml($phong, $roomBedCfg)
    : (!empty($phong['Loai_Giuong']) ? '<i class="fa-solid fa-bed" aria-hidden="true"></i> ' . e((string)$phong['Loai_Giuong']) : '');
$roomImgIllusNote  = trim((string)($phong['_img_role_note'] ?? ''));
$roomMatchesBed    = !empty($phong['_matches_bed_filter']);
$extraBedAllowed   = ((int)($phong['Cho_Phep_Giuong_Phu'] ?? 0) === 1);
$extraBedFee       = isset($phong['Phi_Giuong_Phu']) && is_numeric($phong['Phi_Giuong_Phu']) ? (float)$phong['Phi_Giuong_Phu'] : 0.0;
$minRoomsSelect    = max(1, (int)($capInfo['min_rooms_needed'] ?? 1));
$effectiveReqRooms = max($requestedRooms, $minRoomsSelect);

$verifiedContract  = !empty($phong['Verified_Contract']);
$verifiedPayPolicy = trim((string)($phong['Verified_Pay_Policy_Txt'] ?? ''));
$priceCalc         = $phong['Price_Calc'] ?? null;
$hasValidPrice     = ($verifiedContract && $giaHienTai > 0 && ($priceCalc === null || !empty($priceCalc['ok'])));
$tongTienPhongRC   = (float)($phong['Tong_Tien_Phong'] ?? 0);
$oneRoomTotalRC    = (float)($phong['One_Room_Total'] ?? ($priceCalc['one_room_total'] ?? ($giaHienTai * max(1, (int)($phong['So_Dem_Luu_Tru'] ?? 1)))));
$soDemRC           = (int)($phong['So_Dem_Luu_Tru'] ?? 1);
$isRoomAvailable   = ($singleCapOk && $verifiedContract && $phongConTrong > 0 && $phongConTrong >= $effectiveReqRooms && $minRoomsSelect <= 20 && $hasValidPrice);
$isCartBookable    = (!empty($enableMultiRoomCart) && $verifiedContract && $hasValidPrice && $phongConTrong > 0 && $oneRoomTotalRC > 0);
$maxRoomsSelect    = $isRoomAvailable ? min(20, $phongConTrong) : 0;
$maxCartSelect     = $isCartBookable ? min(10, $phongConTrong) : 0;
$selectedRooms     = $isRoomAvailable ? min(max($requestedRooms, $minRoomsSelect), $maxRoomsSelect) : $effectiveReqRooms;
$roomCardId        = 'rc_' . (int)$phong['Ma_Loai_Phong'];

$baseBookingParams = [
    'hotel_id' => $id,
    'room_id'  => (int)$phong['Ma_Loai_Phong'],
    'checkin'  => $checkinDisplay,
    'checkout' => $checkoutDisplay,
    'adults'   => $requestedGuests,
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
<div class="tvd-rcard"<?= $roomMatchesBed ? ' style="border-color:var(--bo-primary,#0064D2)"' : '' ?>>
    <div class="tvd-rcard__left">
        <div class="tvd-rcard__img-wrap bo-media-4x3">
            <img src="<?= e($anhPhong) ?>" alt="<?= e($phong['Ten_Loai_Phong']) ?>" loading="lazy">
        </div>
        <?php if ($roomImgIllusNote !== ''): ?>
        <span class="bo-media-illus-note"><?= e($roomImgIllusNote) ?></span>
        <?php endif; ?>
        <h3 class="tvd-rcard__name">
            <?= e($phong['Ten_Loai_Phong']) ?>
            <?php if ($roomMatchesBed): ?>
            <span style="display:inline-block;margin-left:5px;padding:1px 7px;border-radius:999px;background:#EFF6FF;border:1px solid #BFDBFE;color:#0064D2;font-size:11px;font-weight:700;vertical-align:middle">Khớp bộ lọc giường</span>
            <?php endif; ?>
        </h3>
        <div class="tvd-rcard__specs">
            <?php if (!empty($phong['Dien_Tich_M2'])): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-expand" aria-hidden="true"></i> <?= (int)$phong['Dien_Tich_M2'] ?> m²</span>
            <?php endif; ?>
            <?php if ($roomBedIconsHtml !== ''): ?>
            <span class="tvd-rcard__spec"><?= $roomBedIconsHtml ?></span>
            <?php endif; ?>
            <?php if ($soNguoi > 0): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-user-group" aria-hidden="true"></i> Tối đa <?= $soNguoi ?> người lớn<?= $maxChildPerRoom > 0 ? (', ' . $maxChildPerRoom . ' trẻ em') : '' ?><?= $maxTotalPerRoom > 0 ? (' · Tổng ' . $maxTotalPerRoom . ' khách') : '' ?></span>
            <?php endif; ?>
            <?php if ($extraBedAllowed): ?>
            <span class="tvd-rcard__spec"><i class="fa-solid fa-circle-plus" aria-hidden="true"></i> Có hỗ trợ giường phụ<?= $extraBedFee > 0 ? (' (+' . formatPrice($extraBedFee) . '/đêm)') : '' ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="tvd-rcard__mid">
        <?php if (array_key_exists('_hybrid_score', $phong) && $phong['_hybrid_score'] !== null):
            $rcRawReason = formatPublicHybridReason((string)($phong['_hybrid_reason'] ?? ''));
            $rcRawReason = (string)preg_replace('/\s*\(tồn thô[^)]*\)/iu', '', $rcRawReason);
            $rcRawReason = (string)preg_replace('/\b#96\b/u', '', $rcRawReason);
            $rcReasonParts = array_values(array_filter(array_map('trim', preg_split('/\s*[·•]\s*/u', $rcRawReason) ?: []), static function (string $seg): bool {
                if ($seg === '') return false;
                if (preg_match('/^(Giá thực tế|Điểm Hybrid|Hybrid Score|Content=|Price=|Amenity=|Distance=|Toa_Do_Uoc_Luong)/iu', $seg)) return false;
                return true;
            }));
            $rcCleanReason = implode(' · ', $rcReasonParts);
        ?>
        <div class="tvd-ai-pill"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Đề xuất phù hợp</div>
        <?php if ($rcCleanReason !== ''): ?>
        <p class="tvd-ai-reason"><?= e($rcCleanReason) ?></p>
        <?php endif; ?>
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
        <?php elseif ($isCartBookable && !$singleCapOk): ?>
        <span class="tvd-rcard__avail" style="background:#eff6ff;color:#0369a1;border:1px solid #bae6fd"><i class="fa-solid fa-layer-group"></i> Còn <?= $phongConTrong ?> phòng · Kết hợp nhiều loại phòng</span>
        <?php elseif ($verifiedContract && $hasValidPrice && ($availInfo['reason'] ?? '') !== 'missing_dates' && empty($availInfo['missing_dates']) && $phongConTrong === 0): ?>
        <span class="tvd-rcard__avail tvd-rcard__avail--out"><i class="fa-solid fa-ban"></i> Hết phòng</span>
        <?php else: ?>
        <span class="tvd-rcard__avail tvd-rcard__avail--wait"><i class="fa-regular fa-clock"></i> Chờ xác nhận (cần <?= $effectiveReqRooms ?> phòng)</span>
        <?php endif; ?>

        <div>
            <?php if ($hasValidPrice): ?>
                <?php if (!$singleCapOk && $oneRoomTotalRC > 0): ?>
                <div class="tvd-rcard__price bo-tabular"><?= formatPrice($oneRoomTotalRC) ?></div>
                <div class="tvd-rcard__price-sub">Giá 1 phòng × <?= $soDemRC ?> đêm</div>
                <div class="tvd-rcard__price-sub bo-tabular">TB: <?= formatPrice($giaHienTai) ?> / đêm</div>
                <?php elseif ($tongTienPhongRC > 0): ?>
                <div class="tvd-rcard__price bo-tabular"><?= formatPrice($tongTienPhongRC) ?></div>
                <div class="tvd-rcard__price-sub">Tổng <?= $soDemRC ?> đêm × <?= $effectiveReqRooms ?> phòng</div>
                <div class="tvd-rcard__price-sub bo-tabular">TB: <?= formatPrice($giaHienTai) ?> / đêm</div>
                <?php else: ?>
                <div class="tvd-rcard__price bo-tabular"><?= formatPrice($giaHienTai) ?></div>
                <div class="tvd-rcard__price-sub">/ phòng / đêm</div>
                <?php endif; ?>
            <?php else: ?>
            <div class="tvd-room__confirm-lbl">Chưa có giá cho ngày đã chọn</div>
            <div class="tvd-rcard__price-sub">Liên hệ hoặc gửi yêu cầu đặt phòng</div>
            <?php endif; ?>
        </div>

        <div class="tvd-rcard__actions">
            <?php if ($isRoomAvailable): ?>
            <label for="<?= $roomCardId ?>_qty1" class="sr-only">Số lượng <?= e($phong['Ten_Loai_Phong']) ?></label>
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
               data-choose-room-qty="1">
                <span>Đặt phòng</span>
                <i class="fa-solid fa-arrow-right fa-xs"></i>
            </a>
            <?php elseif (!$isCartBookable): ?>
            <a href="<?= e($requestFallbackUrl) ?>"
               class="tvd-rcard__cta">
                <i class="fa-solid fa-paper-plane fa-xs"></i>
                <span>Gửi yêu cầu đặt phòng</span>
            </a>
            <?php endif; ?>
        </div>

        <?php if ($isCartBookable): ?>
        <div class="bo-mrcart-picker" style="margin-top:10px;padding:8px 10px;border-radius:10px;background:#f8fafc;border:1px dashed #93c5fd;display:flex;flex-direction:column;gap:6px">
            <div style="font-size:11.5px;font-weight:700;color:var(--bo-primary,#0064D2);display:flex;align-items:center;gap:5px">
                <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                <span>Chọn ghép nhiều loại phòng</span>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:6px">
                <label for="boCartQty_<?= (int)$phong['Ma_Loai_Phong'] ?>" style="font-size:11.5px;color:#475569;margin:0">Số lượng:</label>
                <div style="display:inline-flex;align-items:center;gap:4px">
                    <button type="button"
                            class="bo-mrcart-step-btn"
                            data-cart-step="-1"
                            data-cart-target="<?= (int)$phong['Ma_Loai_Phong'] ?>"
                            aria-label="Giảm số lượng <?= e($phong['Ten_Loai_Phong']) ?>"
                            style="width:26px;height:26px;border-radius:6px;border:1px solid #cbd5e1;background:#fff;color:#0f172a;font-weight:700;cursor:pointer">−</button>
                    <input type="number"
                           class="bo-mrcart-qty-input"
                           id="boCartQty_<?= (int)$phong['Ma_Loai_Phong'] ?>"
                           value="0" min="0" max="<?= (int)$maxCartSelect ?>"
                           data-cart-room-id="<?= (int)$phong['Ma_Loai_Phong'] ?>"
                           data-cart-room-name="<?= e($phong['Ten_Loai_Phong']) ?>"
                           data-cart-one-room-total="<?= htmlspecialchars((string)$oneRoomTotalRC, ENT_QUOTES, 'UTF-8') ?>"
                           data-cart-max-avail="<?= (int)$maxCartSelect ?>"
                           data-cart-max-adults="<?= (int)$soNguoi ?>"
                           data-cart-max-children="<?= (int)$maxChildPerRoom ?>"
                           data-cart-max-total="<?= (int)$maxTotalPerRoom ?>"
                           aria-label="Số lượng ghép phòng <?= e($phong['Ten_Loai_Phong']) ?>"
                           style="width:44px;height:26px;text-align:center;border:1px solid #cbd5e1;border-radius:6px;font-size:12.5px;font-weight:700;background:#fff">
                    <button type="button"
                            class="bo-mrcart-step-btn"
                            data-cart-step="1"
                            data-cart-target="<?= (int)$phong['Ma_Loai_Phong'] ?>"
                            aria-label="Tăng số lượng <?= e($phong['Ten_Loai_Phong']) ?>"
                            style="width:26px;height:26px;border-radius:6px;border:1px solid #0064D2;background:#0064D2;color:#fff;font-weight:700;cursor:pointer">+</button>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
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
if (!window.__boChooseRoomQtyBound) {
    window.__boChooseRoomQtyBound = true;
    document.addEventListener('click', function (ev) {
        var btn = ev.target && ev.target.closest ? ev.target.closest('[data-choose-room-qty="1"]') : null;
        if (!btn) return;
        ev.preventDefault();
        chooseRoomWithQty(btn);
    });
}
</script>
