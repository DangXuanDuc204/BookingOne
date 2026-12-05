<?php
/**
 * includes/destination-picker-assets.php — Nạp CSS/JS bộ chọn Điểm đến kiểu Traveloka một lần duy nhất.
 */
if (empty($GLOBALS['_boDestPickerAssetsLoaded'])) {
    $GLOBALS['_boDestPickerAssetsLoaded'] = true;
?>
<link rel="stylesheet" href="<?= asset('assets/css/destination-picker.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/destination-picker.css') ?>">
<script src="<?= asset('assets/js/destination-picker.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/destination-picker.js') ?>" defer></script>
<?php
}
