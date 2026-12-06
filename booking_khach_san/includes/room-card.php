
<?php
/**
 * includes/room-card.php
 * Card loại phòng – layout giống Traveloka, hỗ trợ chọn số phòng
 * Biến: $phong, $tnPhong, $id, $checkinDisplay, $checkoutDisplay, $guests, $rooms
 */
if (!isset($phong)) return;

$giaHienTai      = (float)($phong['Gia_Hien_Tai'] ?? 0);
$giaCu           = $giaHienTai > 0 ? round($giaHienTai * 1.15) : 0;
$anhPhong        = imageUrlPhong($phong['Anh_Phong'] ?? null, $phong['Ten_Loai_Phong'] ?? '', '');
$phongConTrong   = isset($phong['Phong_Con_Trong']) ? max(0, (int)$phong['Phong_Con_Trong']) : 0;
$availInfo       = $phong['Avail_Info'] ?? null;
$requestedGuests = isset($guests) ? max(1, (int)$guests) : 2;
$requestedChild  = isset($children) ? max(0, (int)$children) : 0;
$requestedRooms  = isset($rooms) ? max(1, (int)$rooms) : 1;

// Kiểm tra sức chứa phòng: KHÔNG tự giả định sức chứa khi thiếu dữ liệu và KHÔNG hiển thị phòng không đủ sức chứa
if (!function_exists('checkRoomCapacity')) {
    require_once __DIR__ . '/inventory-functions.php';
}
$capInfo = $phong['Cap_Info'] ?? checkRoomCapacity($phong, $requestedGuests, $requestedRooms, $requestedChild);
if (!$capInfo['available']) {
    return;
}
$soNguoi         = (int)$capInfo['max_adults_per_room'];
$minRoomsSelect  = max(1, (int)$capInfo['min_rooms_needed']);
$effectiveReqRooms = max($requestedRooms, $minRoomsSelect);

// Không tự gán số phòng trống mặc định khi hết phòng, thiếu tồn kho hoặc thiếu giá ngày lưu trú
$priceCalc       = $phong['Price_Calc'] ?? null;
$hasValidPrice   = ($giaHienTai > 0 && ($priceCalc === null || !empty($priceCalc['ok'])));
$tongTienPhongRC = (float)($phong['Tong_Tien_Phong'] ?? 0);
$soDemRC         = (int)($phong['So_Dem_Luu_Tru'] ?? 1);
$isRoomAvailable = ($phongConTrong > 0 && $phongConTrong >= $effectiveReqRooms && $minRoomsSelect <= 5 && $hasValidPrice);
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
        <?php if (array_key_exists('_hybrid_score', $phong) && $phong['_hybrid_score'] !== null): ?>
        <div style="display:inline-flex;gap:6px;align-items:center;margin:4px 0 8px;padding:4px 9px;border-radius:999px;background:#ecfeff;color:#0e7490;font-size:12px;font-weight:700"><i class="fa-solid fa-wand-magic-sparkles"></i> Đề xuất phù hợp</div>
        <p style="margin:0 0 8px;color:#0e7490;font-size:12px"><?= e(formatPublicHybridReason((string)($phong['_hybrid_reason'] ?? ''))) ?></p>
        <?php endif; ?>

        <div class="room-image-wrap">
            <img src="<?= $anhPhong ?>" alt="<?= e($phong['Ten_Loai_Phong']) ?>" loading="lazy">
            <span class="room-popular-badge">
                <i class="fa-solid fa-fire-flame-curved"></i> Phòng phổ biến
            </span>
        </div>

        <div class="room-features">
            <?php if (!empty($phong['Dien_Tich_M2'])): ?>
            <span class="rf-item"><i class="fa-solid fa-expand"></i> <?= (int)$phong['Dien_Tich_M2'] ?>m²</span>
            <?php endif; ?>
            <?php if (!empty($phong['Loai_Giuong'])): ?>
            <span class="rf-item"><i class="fa-solid fa-bed"></i> <?= e($phong['Loai_Giuong']) ?></span>
            <?php endif; ?>
            <?php if ($soNguoi > 0): ?>
            <span class="rf-item"><i class="fa-solid fa-user"></i> <?= $soNguoi ?> người lớn</span>
            <?php endif; ?>
            <?php if (!empty($phong['So_Tre_Em_Toi_Da'])): ?>
            <span class="rf-item"><i class="fa-solid fa-child"></i> <?= (int)$phong['So_Tre_Em_Toi_Da'] ?> trẻ em</span>
            <?php endif; ?>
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
                <!-- Dòng 1: Room Only -->
                <tr class="room-option-row">
                    <td class="room-opt-info">
                        <strong><?= e($phong['Ten_Loai_Phong']) ?> – Room Only</strong>
                        <span class="opt-sub">Không gồm bữa sáng</span>
                        <?php if (!empty($phong['Loai_Giuong'])): ?>
                        <span class="opt-bed"><i class="fa-solid fa-bed"></i> <?= e($phong['Loai_Giuong']) ?></span>
                        <?php endif; ?>
                        <span class="opt-green"><i class="fa-solid fa-circle-check"></i> Miễn phí hủy trước 24h</span>
                        <span class="opt-blue"><i class="fa-solid fa-credit-card"></i> Thanh toán tại khách sạn</span>
                        <span class="opt-gray">Áp dụng chính sách hủy phòng</span>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <div class="room-opt-guests">
                            <?php for ($g = 0; $g < min($soNguoi, 3); $g++): ?>
                            <i class="fa-solid fa-user" style="font-size:11px;color:#64748b"></i>
                            <?php endfor; ?>
                            <span><?= $soNguoi ?></span>
                        </div>
                    </td>
                    <td class="room-opt-price">
                        <?php if ($hasValidPrice): ?>
                        <div class="room-price-box">
                            <?php if ($tongTienPhongRC > 0): ?>
                            <span class="current-price"><?= formatPrice($tongTienPhongRC) ?></span>
                            <span class="price-note">Tổng <?= $soDemRC ?> đêm × <?= $effectiveReqRooms ?> phòng</span>
                            <span class="price-note">TB: <?= formatPrice($giaHienTai) ?>/đêm (chưa gồm thuế &amp; phí)</span>
                            <?php else: ?>
                            <span class="price-special-badge">Đặc biệt!</span>
                            <span class="old-price"><?= formatPrice($giaCu) ?></span>
                            <span class="current-price"><?= formatPrice($giaHienTai) ?></span>
                            <span class="price-note">Chưa gồm thuế &amp; phí</span>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <span class="price-contact" style="color:#dc2626;font-size:12px">Chưa đủ bảng giá</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <!-- Selector số phòng -->
                        <div class="room-qty-wrap">
                            <?php if ($phongConTrong <= 0): ?>
                            <div class="remaining-room" style="margin-bottom:4px;color:#dc2626;font-weight:600">Hết phòng</div>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty1" disabled
                                    style="width:70px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;background:#f1f5f9;color:#94a3b8;cursor:not-allowed">
                                <option value="0">0 phòng</option>
                            </select>
                            <?php elseif (!$isRoomAvailable): ?>
                            <div class="remaining-room" style="margin-bottom:4px;color:#dc2626;font-weight:600">Chỉ còn <?= $phongConTrong ?></div>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty1" disabled
                                    style="width:70px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;background:#f1f5f9;color:#94a3b8;cursor:not-allowed">
                                <option value="0">Thiếu phòng</option>
                            </select>
                            <?php else: ?>
                            <?php if ($phongConTrong <= 5): ?>
                            <div class="remaining-room" style="margin-bottom:4px">Còn <?= $phongConTrong ?></div>
                            <?php else: ?>
                            <div class="avail-ok" style="margin-bottom:4px">Còn <?= $phongConTrong ?></div>
                            <?php endif; ?>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty1"
                                    style="width:70px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;cursor:pointer">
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
                            <?= !$hasValidPrice ? 'Thiếu bảng giá' : ($phongConTrong <= 0 ? 'Hết phòng' : 'Không đủ phòng') ?>
                        </button>
                        <?php endif; ?>
                    </td>
                </tr>

                <!-- Dòng 2: Thanh toán tại nơi ở (+8%) -->
                <?php if ($giaHienTai > 0):
                    $giaOpt2 = round($giaHienTai * 1.08); ?>
                <tr class="room-option-row room-option-row--alt">
                    <td class="room-opt-info">
                        <strong><?= e($phong['Ten_Loai_Phong']) ?> – Tại nơi ở</strong>
                        <span class="opt-sub">Không gồm bữa sáng</span>
                        <?php if (!empty($phong['Loai_Giuong'])): ?>
                        <span class="opt-bed"><i class="fa-solid fa-bed"></i> <?= e($phong['Loai_Giuong']) ?></span>
                        <?php endif; ?>
                        <span class="opt-blue"><i class="fa-solid fa-credit-card"></i> Thanh toán khi nhận phòng</span>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <div class="room-opt-guests">
                            <?php for ($g = 0; $g < min($soNguoi, 3); $g++): ?>
                            <i class="fa-solid fa-user" style="font-size:11px;color:#64748b"></i>
                            <?php endfor; ?>
                            <span><?= $soNguoi ?></span>
                        </div>
                    </td>
                    <td class="room-opt-price">
                        <div class="room-price-box">
                            <span class="current-price"><?= formatPrice($giaOpt2) ?></span>
                            <span class="price-note">Chưa gồm thuế &amp; phí</span>
                        </div>
                    </td>
                    <td style="text-align:center;vertical-align:middle">
                        <div class="room-qty-wrap">
                            <?php if ($phongConTrong <= 0): ?>
                            <div class="remaining-room" style="margin-bottom:4px;color:#dc2626;font-weight:600">Hết phòng</div>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty2" disabled
                                    style="width:70px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;background:#f1f5f9;color:#94a3b8;cursor:not-allowed">
                                <option value="0">0 phòng</option>
                            </select>
                            <?php elseif (!$isRoomAvailable): ?>
                            <div class="remaining-room" style="margin-bottom:4px;color:#dc2626;font-weight:600">Chỉ còn <?= $phongConTrong ?></div>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty2" disabled
                                    style="width:70px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;background:#f1f5f9;color:#94a3b8;cursor:not-allowed">
                                <option value="0">Thiếu phòng</option>
                            </select>
                            <?php else: ?>
                            <?php if ($phongConTrong <= 5): ?>
                            <div class="remaining-room" style="margin-bottom:4px">Còn <?= $phongConTrong ?></div>
                            <?php else: ?>
                            <div class="avail-ok" style="margin-bottom:4px">Còn <?= $phongConTrong ?></div>
                            <?php endif; ?>
                            <select class="room-qty-select" id="<?= $roomCardId ?>_qty2"
                                    style="width:70px;padding:4px 6px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;text-align:center;cursor:pointer">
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
                           id="<?= $roomCardId ?>_btn2"
                           data-base="<?= e($baseBookingUrl) ?>"
                           data-qty="<?= $roomCardId ?>_qty2"
                           data-max="<?= $phongConTrong ?>"
                           data-choose-room-qty="1">Chọn</a>
                        <?php else: ?>
                        <button type="button" class="choose-room-btn" disabled
                                style="background:#cbd5e1;color:#64748b;cursor:not-allowed;border:none;opacity:0.8">
                            <?= !$hasValidPrice ? 'Thiếu bảng giá' : ($phongConTrong <= 0 ? 'Hết phòng' : 'Không đủ phòng') ?>
                        </button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endif; ?>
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
