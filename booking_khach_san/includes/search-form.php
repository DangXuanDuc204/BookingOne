<?php
/**
 * includes/search-form.php
 * Form tìm kiếm dùng chung cho index.php và tim-kiem.php
 *
 * Biến nhận vào (đặt trước khi include):
 *   $sf_keyword  (string)  – giá trị keyword
 *   $sf_checkin  (string)  – ngày nhận phòng Y-m-d
 *   $sf_checkout (string)  – ngày trả phòng Y-m-d
 *   $sf_guests   (int)     – số khách
 *   $sf_rooms    (int)     – số phòng
 *   $sf_compact  (bool)    – true = dạng compact (trang kết quả)
 */
$sf_keyword  = $sf_keyword  ?? '';
$sf_checkin  = $sf_checkin  ?? date('Y-m-d', strtotime('+1 day'));
$sf_checkout = $sf_checkout ?? date('Y-m-d', strtotime('+2 days'));
$sf_guests   = (int)($sf_guests ?? 2);
$sf_rooms    = (int)($sf_rooms  ?? 1);
$sf_compact  = $sf_compact  ?? false;
$sf_action   = $sf_action   ?? (BASE_URL . 'tim-kiem.php');  // action mặc định

$wrapClass = $sf_compact ? 'search-wrap search-wrap--compact' : 'search-wrap container';
$formId    = $sf_compact ? 'searchFormCompact' : 'searchForm';
$gDisplayId = $sf_compact ? 'guestsDisplayC' : 'guestsDisplay';
$gDropId    = $sf_compact ? 'guestsDropdownC' : 'guestsDropdown';
$gInputId   = $sf_compact ? 'guestsInputC'   : 'guestsInput';
$rInputId   = $sf_compact ? 'roomsInputC'    : 'roomsInput';
$gValId     = $sf_compact ? 'guestsValC'     : 'guestsVal';
$rValId     = $sf_compact ? 'roomsValC'      : 'roomsVal';
$gLabelId   = $sf_compact ? 'guestsLabelC'   : 'guestsLabel';
$applyId    = $sf_compact ? 'applyGuestsC'   : 'applyGuests';
?>
<div class="<?= $wrapClass ?>">
    <form class="search-box<?= $sf_compact ? ' search-box--compact' : '' ?>"
          method="GET"
          action="<?= $sf_action ?>"
          id="<?= $formId ?>">

        <!-- Điểm đến -->
        <div class="search-field">
            <label for="keyword_<?= $formId ?>">
                <i class="fa-solid fa-magnifying-glass"></i> Điểm đến / Khách sạn
            </label>
            <input type="text"
                   id="keyword_<?= $formId ?>"
                   name="keyword"
                   placeholder="Thành phố, khách sạn, điểm đến"
                   autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"
                   data-bo-dest-picker="1"
                   data-endpoint="<?= BASE_URL ?>ajax/search-destinations.php"
                   data-detail-base="<?= BASE_URL ?>chi-tiet-khach-san.php"
                   value="<?= e($sf_keyword) ?>">
            <?php include __DIR__ . '/destination-picker-assets.php'; ?>
        </div>

        <!-- Nhận phòng -->
        <div class="search-field">
            <label for="checkin_<?= $formId ?>">
                <i class="fa-regular fa-calendar"></i> Nhận phòng
            </label>
            <input type="date"
                   id="checkin_<?= $formId ?>"
                   name="checkin"
                   value="<?= e($sf_checkin) ?>"
                   min="<?= date('Y-m-d') ?>">
        </div>

        <!-- Trả phòng -->
        <div class="search-field">
            <label for="checkout_<?= $formId ?>">
                <i class="fa-regular fa-calendar-check"></i> Trả phòng
            </label>
            <input type="date"
                   id="checkout_<?= $formId ?>"
                   name="checkout"
                   value="<?= e($sf_checkout) ?>"
                   min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
        </div>

        <!-- Khách & Phòng -->
        <?php
        $pickerDemand = parseSearchDemand($_GET);
        $pickerIdSuffix = $sf_compact ? 'C' : 'SF';
        include __DIR__ . '/guest-room-picker.php';
        ?>

        <!-- Nút tìm -->
        <button type="submit" class="btn-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <span>Tìm kiếm</span>
        </button>
    </form>
    <?php include __DIR__ . '/near-me-bar.php'; ?>
</div>
