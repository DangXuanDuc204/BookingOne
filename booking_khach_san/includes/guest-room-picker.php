<?php
/**
 * includes/guest-room-picker.php — Bộ chọn Khách & Phòng thông minh dùng chung (Trang chủ, Danh sách, Tìm kiếm).
 * Biến đầu vào tùy chọn: $pickerDemand (mảng từ parseSearchDemand), $pickerIdSuffix (chuỗi phân biệt ID).
 */
$pd = $pickerDemand ?? parseSearchDemand($_GET);
$sfx = $pickerIdSuffix ?? '';
$dispId = 'guestsDisplay' . $sfx;
$lblId  = 'guestsLabel' . $sfx;
$dropId = 'guestsDropdown' . $sfx;
$inAdultsVal = (int)$pd['adults'];
$inChildVal  = (int)$pd['children'];
$inAgesStr   = implode(',', $pd['child_ages']);
$inModeVal   = (string)$pd['room_mode'];
$inRoomsVal  = $pd['rooms'] !== null ? (int)$pd['rooms'] : 1;
$inAllocStr  = !empty($pd['room_alloc']) ? json_encode($pd['room_alloc'], JSON_UNESCAPED_UNICODE) : '';
?>
<link rel="stylesheet" href="<?= asset('assets/css/guest-room-picker.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/guest-room-picker.css') ?>">
<div class="search-field search-field--guests bo-grp-field" id="boGrpField<?= e($sfx) ?>">
    <label><i class="fa-solid fa-user-group"></i> Khách &amp; Phòng</label>
    <div class="guests-display bo-grp-display" id="<?= e($dispId) ?>">
        <span class="bo-grp-label-text" id="<?= e($lblId) ?>"><?= e($pd['summary_label']) ?></span>
        <i class="fa-solid fa-chevron-down fa-xs"></i>
    </div>
    <input type="hidden" name="adults" value="<?= $inAdultsVal ?>">
    <input type="hidden" name="guests" id="guestsInput<?= e($sfx) ?>" value="<?= $inAdultsVal ?>">
    <input type="hidden" name="children" value="<?= $inChildVal ?>">
    <input type="hidden" name="child_ages" value="<?= e($inAgesStr) ?>">
    <input type="hidden" name="room_mode" value="<?= e($inModeVal) ?>">
    <input type="hidden" name="rooms" id="roomsInput<?= e($sfx) ?>" value="<?= $inModeVal === 'manual' ? $inRoomsVal : '' ?>" <?= $inModeVal === 'auto' ? 'disabled' : '' ?>>
    <input type="hidden" name="room_alloc" value="<?= e($inAllocStr) ?>">

    <div class="bo-grp-dropdown" id="<?= e($dropId) ?>">
        <div class="bo-grp-modes" role="tablist" aria-label="Chế độ chọn phòng">
            <button type="button" class="bo-grp-mode-btn <?= $inModeVal === 'auto' ? 'is-active' : '' ?>" data-mode="auto">
                Tự đề xuất phòng
            </button>
            <button type="button" class="bo-grp-mode-btn <?= $inModeVal === 'manual' ? 'is-active' : '' ?>" data-mode="manual">
                Tôi tự chọn phòng
            </button>
        </div>

        <div class="bo-grp-row">
            <div class="bo-grp-info">
                <span class="bo-grp-title">Người lớn</span>
                <span class="bo-grp-sub">Từ 12 tuổi trở lên</span>
            </div>
            <div class="bo-grp-counter">
                <button type="button" class="bo-grp-cbtn" data-key="adults" data-action="minus" aria-label="Giảm người lớn">−</button>
                <span class="bo-grp-cval" data-val="adults"><?= $inAdultsVal ?></span>
                <button type="button" class="bo-grp-cbtn" data-key="adults" data-action="plus" aria-label="Tăng người lớn">+</button>
            </div>
        </div>

        <div class="bo-grp-row">
            <div class="bo-grp-info">
                <span class="bo-grp-title">Trẻ em</span>
                <span class="bo-grp-sub">Từ 0 đến 11 tuổi</span>
            </div>
            <div class="bo-grp-counter">
                <button type="button" class="bo-grp-cbtn" data-key="children" data-action="minus" aria-label="Giảm trẻ em">−</button>
                <span class="bo-grp-cval" data-val="children"><?= $inChildVal ?></span>
                <button type="button" class="bo-grp-cbtn" data-key="children" data-action="plus" aria-label="Tăng trẻ em">+</button>
            </div>
        </div>

        <div class="bo-grp-ages" <?= $inChildVal > 0 ? '' : 'hidden' ?>>
            <div style="font-size:12px;font-weight:700;color:#0f172a">Độ tuổi từng trẻ em</div>
            <div class="bo-grp-ages-grid"></div>
        </div>

        <div class="bo-grp-row bo-grp-rooms-row" style="display:<?= $inModeVal === 'manual' ? 'flex' : 'none' ?>">
            <div class="bo-grp-info">
                <span class="bo-grp-title">Số phòng</span>
                <span class="bo-grp-sub">Số phòng bạn muốn đặt</span>
            </div>
            <div class="bo-grp-counter">
                <button type="button" class="bo-grp-cbtn" data-key="rooms" data-action="minus" aria-label="Giảm phòng">−</button>
                <span class="bo-grp-cval" data-val="rooms"><?= $inRoomsVal ?></span>
                <button type="button" class="bo-grp-cbtn" data-key="rooms" data-action="plus" aria-label="Tăng phòng">+</button>
            </div>
        </div>

        <div class="bo-grp-alloc" style="display:<?= ($inModeVal === 'manual' && $inRoomsVal >= 2) ? 'block' : 'none' ?>">
            <button type="button" class="bo-grp-alloc-toggle">
                <i class="fa-solid fa-sliders"></i> Phân bổ khách từng phòng (tùy chọn)
            </button>
            <div class="bo-grp-alloc-list" hidden></div>
        </div>

        <div class="bo-grp-warn" role="alert"></div>

        <button type="button" class="bo-grp-apply" id="applyGuests<?= e($sfx) ?>">Áp dụng</button>
    </div>
</div>
<script src="<?= asset('assets/js/guest-room-picker.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/guest-room-picker.js') ?>" defer></script>
