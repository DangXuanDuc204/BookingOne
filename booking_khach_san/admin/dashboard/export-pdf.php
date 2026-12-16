<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/dashboard-revenue-functions.php';
require_once __DIR__ . '/../../includes/dashboard-export-functions.php';

requireOperatorOrAdmin();

$db = (new Database())->getConnection();

$rawScope  = is_scalar($_GET['scope'] ?? null)
    ? (string)$_GET['scope']
    : (is_scalar($_GET['mode'] ?? null) ? (string)$_GET['mode'] : 'operational');
$scope     = dashboardNormalizeMode($rawScope, 'operational');
$rawGrain  = is_scalar($_GET['grain'] ?? null) ? strtolower(trim((string)$_GET['grain'])) : 'month';
$grain     = in_array($rawGrain, ['day', 'month', 'year'], true) ? $rawGrain : 'month';
$hotelId   = is_scalar($_GET['hotel_id'] ?? null) ? max(0, (int)$_GET['hotel_id']) : 0;
$fromDate  = is_scalar($_GET['from_date'] ?? null) ? trim((string)$_GET['from_date']) : '';
$toDate    = is_scalar($_GET['to_date'] ?? null) ? trim((string)$_GET['to_date']) : '';
$rawFormat = is_scalar($_GET['format'] ?? null) ? strtolower(trim((string)$_GET['format'])) : '';

$filters = [
    'scope'     => $scope,
    'mode'      => $scope,
    'grain'     => $grain,
    'hotel_id'  => $hotelId,
    'from_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) ? $fromDate : '',
    'to_date'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate) ? $toDate : '',
];
$metrics = getDashboardRevenueMetrics($db, $filters);

if ($rawFormat === 'html') {
    ?><!doctype html><html lang="vi"><head><meta charset="utf-8"><title>Báo cáo doanh thu BookingOne</title></head><body><h1>Báo cáo doanh thu BookingOne</h1><p><?= e($metrics['scope_meta']['label']) ?></p></body></html><?php
    exit;
}

$file = dashboardExportPdf($metrics, $filters);
if (!is_file($file) || !is_readable($file)) {
    http_response_code(500);
    echo 'Không thể xuất tệp báo cáo PDF.';
    exit;
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="BookingOne_DoanhThu_' . $scope . '.pdf"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Length: ' . filesize($file));
readfile($file);
@unlink($file);
exit;
