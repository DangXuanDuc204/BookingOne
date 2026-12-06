<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php
$resolvedPageTitle = SITE_NAME;
if (isset($pageTitle) && trim((string)$pageTitle) !== '') {
    $pt = trim((string)$pageTitle);
    $resolvedPageTitle = (stripos($pt, SITE_NAME) !== false) ? $pt : ($pt . ' – ' . SITE_NAME);
}
?>
    <title><?= e($resolvedPageTitle) ?></title>
    <meta name="description" content="<?= isset($pageDesc) ? e($pageDesc) : 'Đặt phòng khách sạn giá tốt – ' . SITE_NAME ?>">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%230064D2'/%3E%3Ctext x='32' y='44' font-family='Arial' font-size='34' font-weight='bold' text-anchor='middle' fill='white'%3EB%3C/text%3E%3C/svg%3E">

    <!-- Google Fonts (Inter - local) -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/fonts/inter/inter.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/vendor/fonts/inter/inter.css') ?>">

    <!-- Font Awesome 6.5.0 (local) -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/vendor/fontawesome/css/all.min.css') ?>">

    <!-- BookingOne Unified CSS (cache-busted via filemtime) -->
    <link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/responsive.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/responsive.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/design-system.css') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/design-system.css') ?>">
</head>
<body>
<a href="#mainContent" class="bo-skip-link">Chuyển đến nội dung chính</a>
