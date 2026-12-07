<?php
/**
 * includes/room-card.php
 * Card loại phòng chuẩn hóa (khung ảnh 4:3, không bịa giá gạch ngang/gói giá ảo, hỗ trợ chọn số phòng)
 * Biến: $phong, $tnPhong, $id, $checkinDisplay, $checkoutDisplay, $guests, $rooms
 */
if (!isset($phong)) return;

$giaHienTai      = (float)($phong['Gia_Hien_Tai'] ?? 0);
$anhPhong        = imageUrlPhong($phong['Anh_Phong'] ?? null, $phong['Ten_Loai_Phong'] ?? '', '');
$phongConTrong   = isset($phong['Phong_Con_Trong']) ? max(0, (int)$phong['Phong_Con_Trong']) : 0;
$availInfo       = $phong['Avail_Info'] ?? null;
$requestedGuests = isset($guests) ? max(1, (int)$guests) : 2;
$requestedChild  = isset($children) ? max(0, (int)$children) : 0;
$requestedRooms  = isset($rooms) ? max(1, (int)$rooms) : 1;

// Kiểm tra sức chứa phòng theo mô hình 4 trạng thái thống nhất (BC178)
if (!function_exists('boClassifyRoomCapacityFit')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}
if (!function_exists('checkRoomCapacity')) {
    require_once __DIR__ . '/inventory-functions.php';
}
$capFit        = is_array($phong['Cap_Fit'] ?? null)
    ? $phong['Cap_Fit']
    : boClassifyRoomCapacityFit($phong, $requestedGuests, $requestedChild, $requestedRooms);
$capBadge      = is_array($phong['Cap_Badge'] ?? null)
    ? $phong['Cap_Badge']
    : boFormatRoomCapacityBadgeVi($capFit, true);
$capState      = (string)($capFit['state'] ?? BO_CAP_UNKNOWN_CAPACITY);
$capTone       = (string)($capBadge['tone'] ?? 'slate');
$capInfo       = $phong['Cap_Info'] ?? checkRoomCapacity($phong, $requestedGuests, $requestedRooms, $requestedChild);
$isRefRoomCard = (($phong['Trang_Thai_Mo_Ban'] ?? '') !== 'mo_ban');
if ($capState !== BO_CAP_VERIFIED_FIT && !$isRefRoomCard) {
    return;
}
$soNguoi         = $capFit['max_adults'] !== null ? (int)$capFit['max_adults'] : 0;
$roomCapLabelVi  = (string)$capBadge['detail_vi'];
$roomImgNoteRC   = trim((string)($phong['_img_role_note'] ?? ''));
$refPriceVndRC   = ($isRefRoomCard && isset($phong['Gia_Tham_Khao_VND']) && is_numeric($phong['Gia_Tham_Khao_VND']) && (float)$phong['Gia_Tham_Khao_VND'] > 0)
    ? (float)$phong['Gia_Tham_Khao_VND']
    : 0.0;
$minRoomsSelect  = max(1, (int)($capFit['min_rooms_verified'] ?? ($capFit['min_rooms_conditional'] ?? 1)));
$effectiveReqRooms = max($requestedRooms, $minRoomsSelect);

// Không tự gán số phòng trống mặc định khi hết phòng, thiếu tồn kho hoặc thiếu giá ngày lưu trú
$priceCalc       = $phong['Price_Calc'] ?? null;
$hasValidPrice   = (!$isRefRoomCard && $giaHienTai > 0 && ($priceCalc === null || !empty($priceCalc['ok'])));
$tongTienPhongRC = (float)($phong['Tong_Tien_Phong'] ?? 0);
$soDemRC         = (int)($phong['So_Dem_Luu_Tru'] ?? 1);
$isRoomAvailable = (!$isRefRoomCard && $capState === BO_CAP_VERIFIED_FIT && !empty($capFit['allow_instant_booking']) && $phongConTrong > 0 && $phongConTrong >= $effectiveReqRooms && $minRoomsSelect <= 5 && $hasValidPrice);
$maxRoomsSelect  = $isRoomAvailable ? min(5, $phongConTrong) : 0;
$selectedRooms   = $isRoomAvailable ? min(max($requestedRooms, $minRoomsSelect), $maxRoomsSelect) : 0;
$roomCardId      = 'rc_' . $phong['Ma_Loai_Phong'];

// Base URL không có rooms= (sẽ append từ JS)
$baseBookingParams = [
    'hotel_id' => $id,
    'room_id'  => $phong['Ma_Loai_Phong'],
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
?>
<div class="room-selection-card">

    <!-- ── CỘT TRÁI ──────────────────────────────────────────────────────── -->
    <div class="room-info-panel">
        <h3 class="room-name"><?= e($phong['Ten_Loai_Phong']) ?></h3>
        <?php if (array_key_exists('_hybrid_score', $phong) && $phong['_hybrid_score'] !== null):
            $rcRawRsn = formatPublicHybridReason((string)($phong['_hybrid_reason'] ?? ''));
            $rcRawRsn = (string)preg_replace('/\s*\(tồn thô[^)]*\)/iu', '', $rcRawRsn);
            $rcRawRsn = (string)preg_replace('/\b#96\b/u', '', $rcRawRsn);
            $rcParts = array_values(array_filter(array_map('trim', preg_split('/\s*[·•]\s*/u', $rcRawRsn) ?: []), static function (string $seg): bool {
                return $seg !== '' && !preg_match('/^(Giá thực tế|Điểm Hybrid|Hybrid Score|Content=|Price=|Amenity=|Distance=|Toa_Do_Uoc_Luong)/iu', $seg);
            }));
            $rcCleanRsn = implode(' · ', $rcParts);
        ?>
        <div class="bo-badge bo-badge--info" style="margin:4px 0 8px"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Đề xuất phù hợp</div>
        <?php if ($rcCleanRsn !== ''): ?>
        <p style="margin:0 0 8px;color:var(--bo-text-secondary,#475569);font-size:12px"><?= e($rcCleanRsn) ?></p>
        <?php endif; ?>
        <?php endif; ?>

        <div class="room-image-wrap bo-media-4x3">
            <img src="<?= e($anhPhong) ?>" alt="<?= e($phong['Ten_Loai_Phong']) ?>" loading="lazy" decoding="async" width="1200" height="900">
        </div>
        <?php if ($roomImgNoteRC !== ''): ?>
        <span class="bo-media-illus-note"><?= e($roomImgNoteRC) ?></span>
        <?php endif; ?>

        <div class="room-features">
            <?php if (!empty($phong['Dien_Tich_M2'])): ?>
            <span class="rf-item"><i class="fa-solid fa-expand" aria-hidden="true"></i> <?= (int)$phong['Dien_Tich_M2'] ?>m²</span>
            <?php endif; ?>
            <?php if (!empty($phong['Loai_Giuong'])): ?>
            <span class="rf-item"><i class="fa-solid fa-bed" aria-hidden="true"></i> <?= e($phong['Loai_Giuong']) ?></span>
            <?php endif; ?>
            <span class="rf-item"><i class="fa-solid fa-user-group" aria-hidden="true"></i> <?= e($roomCapLabelVi) ?></span>
            <span class="bo-cap-badge bo-cap-badge--<?= e($capTone) ?>" data-capacity-fit-state="<?= e($capState) ?>"><?= e($capBadge['label_vi']) ?></span>
            <?php foreach (array_slice($tnPhong ?? [], 0, 3) as $tn): ?>
            <span class="rf-item">
                <i class="<?= !empty($tn['Icon']) ? e($tn['Icon']) : 'fa-solid fa-check' ?>"></i>
                <?= e($tn['Ten_Tien_Nghi']) ?>
            </span>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($phong['Mo_Ta_Ngan'])): ?>
        <p class="room-short-desc"><?= e(mb_substr($phong['Mo_Ta_Ngan'], 0, 90)) ?>...</p>
        <?php endif; ?>
    </div>

    <!-- ── CỘT PHẢI: Bảng chọn phòng ────────────────────────────────────── -->
    <div class="room-options-panel">
        <table class="room-options-table">
            <colgroup>
                <col style="width:36%">
                <col style="width:10%">
                <col style="width:22%">
                <col style="width:16%">
                <col style="width:16%">
            </colgroup>
            <thead>
                <tr>
                    <th>Lựa chọn phòng</th>
                    <th style="text-align:center">Khách</th>
                    <th>Giá/phòng/đêm</th>
                    <th style="text-align:center">Số phòng</th>
                    <th style="text-align:center">Chọn</th>
                </tr>
            </thead>
            <tbody>
                <!-- Hạng phòng theo bảng giá khách sạn -->
                <tr class="room-option-row">
                    <td class="room-opt-info">
                        <strong><?= e($phong['Ten_Loai_Phong']) ?></strong>
                        <?php if (!empty($phong['Loai_Giuong'])): ?>
                        <span class="opt-bed"><i class="fa-solid fa-bed" aria-hidden="true"></i> <?= e($phong['Loai_Giuong']) ?></span>
                        <?php endif; ?>
                        <span class="opt-gray">Chính sách hủy và thanh toán áp dụng theo quy định khách sạn</span>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <div class="room-opt-guests">
                            <?php if ($soNguoi > 0): ?>
                            <?php for ($g = 0; $g < min($soNguoi, 3); $g++): ?>
                            <i class="fa-solid fa-user" style="font-size:11px;color:#475569" aria-hidden="true"></i>
                            <?php endfor; ?>
                            <span><?= $soNguoi ?></span>
                            <?php else: ?>
                            <span style="font-size:11.5px;color:#475569"><?= e($roomCapLabelVi) ?></span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td class="room-opt-price">
                        <?php if ($hasValidPrice): ?>
                        <div class="room-price-box">
                            <?php if ($tongTienPhongRC > 0): ?>
                            <span class="current-price bo-tabular"><?= formatPrice($tongTienPhongRC) ?></span>
                            <span class="price-note">Tổng <?= $soDemRC ?> đêm × <?= $effectiveReqRooms ?> phòng</span>
                            <span class="price-note bo-tabular">TB: <?= formatPrice($giaHienTai) ?>/đêm (chưa gồm thuế &amp; phí)</span>
                            <?php else: ?>
                            <span class="current-price bo-tabular"><?= formatPrice($giaHienTai) ?></span>
                            <span class="price-note">/ phòng / đêm (chưa gồm thuế &amp; phí)</span>
                            <?php endif; ?>
                        </div>
                        <?php elseif ($refPriceVndRC > 0): ?>
                        <div class="room-price-box">
                            <span class="current-price bo-tabular" style="font-size:13.5px">Giá tham khảo: <?= formatPrice($refPriceVndRC) ?>/đêm (website chính thức)</span>
                            <span class="price-note">Chưa mở đặt trực tuyến</span>
                        </div>
                        <?php else: ?>
                        <span class="price-contact" style="color:var(--bo-text-secondary,#475569);font-size:12px"><?= $isRefRoomCard ? 'Chưa mở đặt trực tuyến' : 'Chưa có giá cho ngày đã chọn' ?></span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <!-- Selector số phòng -->
                        <div class="room-qty-wrap">
                            <label for="<?= $roomCardId ?>_qty1" class="sr-only">Số lượng <?= e($phong['Ten_Loai_Phong']) ?></label>
                            <?php if ($phongConTrong <= 0): ?>
                            <div class="remaining-room" style="margin-bottom:4px;color:#b91c1c;font-weight:600">Hết phòng</div>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty1" disabled
                                    style="width:76px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;background:#f1f5f9;color:#94a3b8;cursor:not-allowed">
                                <option value="0">0 phòng</option>
                            </select>
                            <?php elseif (!$isRoomAvailable): ?>
                            <div class="remaining-room" style="margin-bottom:4px;color:#b91c1c;font-weight:600">Chỉ còn <?= $phongConTrong ?></div>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty1" disabled
                                    style="width:76px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;background:#f1f5f9;color:#94a3b8;cursor:not-allowed">
                                <option value="0">Thiếu phòng</option>
                            </select>
                            <?php else: ?>
                            <?php if ($phongConTrong <= 5): ?>
                            <div class="remaining-room" style="margin-bottom:4px">Còn <?= $phongConTrong ?></div>
                            <?php else: ?>
                            <div class="avail-ok" style="margin-bottom:4px">Còn <?= $phongConTrong ?></div>
                            <?php endif; ?>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty1"
                                    style="width:76px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;cursor:pointer">
                                <?php for ($q = $minRoomsSelect; $q <= $maxRoomsSelect; $q++): ?>
                                <option value="<?= $q ?>" <?= $q === $selectedRooms ? 'selected' : '' ?>><?= $q ?> phòng</option>
                                <?php endfor; ?>
                            </select>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <?php if ($isRoomAvailable): ?>
                        <a href="<?= e($baseBookingUrl . '&rooms=' . $selectedRooms) ?>"
                           class="choose-room-btn"
                           id="<?= $roomCardId ?>_btn1"
                           data-base="<?= e($baseBookingUrl) ?>"
                           data-qty="<?= $roomCardId ?>_qty1"
                           data-max="<?= $phongConTrong ?>"
                           data-choose-room-qty="1">Chọn</a>
                        <?php else: ?>
                        <button type="button" class="choose-room-btn" disabled
                                style="background:#cbd5e1;color:#64748b;cursor:not-allowed;border:none;opacity:0.8">
                            <?= !$hasValidPrice ? 'Chưa có giá' : ($phongConTrong <= 0 ? 'Hết phòng' : 'Không đủ phòng') ?>
                        </button>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

</div><!-- /.room-selection-card -->

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
// Hàm xử lý chọn phòng với số lượng từ dropdown (có kiểm tra tồn kho)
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
