<?php
/**
 * includes/search-form.php
 * Form tìm kiếm dùng chung cho index.php, khach-san.php và tim-kiem.php
 */
$sf_keyword   = $sf_keyword   ?? '';
$sf_checkin   = $sf_checkin   ?? date('Y-m-d', strtotime('+1 day'));
$sf_checkout  = $sf_checkout  ?? date('Y-m-d', strtotime('+2 days'));
$sf_guests    = (int)($sf_guests ?? 2);
$sf_rooms     = (int)($sf_rooms  ?? 1);
$sf_compact   = $sf_compact   ?? false;
$sf_action    = $sf_action    ?? (BASE_URL . 'tim-kiem.php');
$sf_loai_hinh = $sf_loai_hinh ?? trim((string)($_GET['loai_hinh'] ?? ''));

$wrapClass = $sf_compact ? 'search-wrap search-wrap--compact' : 'search-wrap container';
$formId    = $sf_compact ? 'searchFormCompact' : 'searchForm';
?>
<div class="<?= $wrapClass ?>">
    <form class="search-box<?= $sf_compact ? ' search-box--compact' : '' ?>"
          method="GET"
          action="<?= e($sf_action) ?>"
          id="<?= e($formId) ?>">
        <?php if ($sf_loai_hinh !== ''): ?>
        <input type="hidden" name="loai_hinh" value="<?= e($sf_loai_hinh) ?>">
        <?php endif; ?>

        <!-- Điểm đến -->
        <div class="search-field">
            <label for="keyword_<?= e($formId) ?>">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Điểm đến / Chỗ nghỉ
            </label>
            <input type="text"
                   id="keyword_<?= e($formId) ?>"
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
            <label for="checkin_<?= e($formId) ?>">
                <i class="fa-regular fa-calendar" aria-hidden="true"></i> Nhận phòng
            </label>
            <div class="bo-date-vi-wrap">
                <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($sf_checkin))) ?></span>
                <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                <input type="date"
                       id="checkin_<?= e($formId) ?>"
                       name="checkin"
                       class="bo-date-vi-input"
                       value="<?= e($sf_checkin) ?>"
                       min="<?= date('Y-m-d') ?>">
            </div>
        </div>

        <!-- Trả phòng -->
        <div class="search-field">
            <label for="checkout_<?= e($formId) ?>">
                <i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Trả phòng
            </label>
            <div class="bo-date-vi-wrap">
                <span class="bo-date-vi-display" aria-hidden="true"><?= e(date('d/m/Y', strtotime($sf_checkout))) ?></span>
                <i class="fa-regular fa-calendar bo-date-vi-icon" aria-hidden="true"></i>
                <input type="date"
                       id="checkout_<?= e($formId) ?>"
                       name="checkout"
                       class="bo-date-vi-input"
                       value="<?= e($sf_checkout) ?>"
                       min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
            </div>
        </div>

        <!-- Khách & Phòng -->
        <?php
        $pickerDemand = parseSearchDemand($_GET);
        $pickerIdSuffix = $sf_compact ? 'C' : 'SF';
        include __DIR__ . '/guest-room-picker.php';
        ?>

        <!-- Nút tìm -->
        <button type="submit" class="btn-search">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            <span>Tìm kiếm</span>
        </button>
    </form>
    <?php include __DIR__ . '/near-me-bar.php'; ?>
</div>
