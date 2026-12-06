<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking-ops-functions.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    exit;
}

$db          = (new Database())->getConnection();
$uid         = currentUserId();
$role        = currentUserRole();
$bid         = (int)($_POST['booking_id'] ?? 0);
$newCheckin  = trim($_POST['new_checkin'] ?? '');
$newCheckout = trim($_POST['new_checkout'] ?? '');

$res = executeBookingDateChange($db, $uid, $role, $bid, $newCheckin, $newCheckout, 'Khách tự đổi ngày', false);
if (!empty($res['success'])) {
    $balanceDue = round(max(0.0, (float)($res['con_thieu'] ?? 0)), 2);
    $priceDiff  = round((float)($res['price_diff'] ?? $res['chenh_lech'] ?? 0), 2);
    $redir = BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&date_changed=1';
    if ($balanceDue > 0.01 && $priceDiff > 0.01) {
        $redir .= '&pay_balance=1';
    }
    header('Location: ' . $redir);
    exit;
}

$reason = (string)($res['reason'] ?? 'failed');
if (in_array($reason, ['cannot_change_date', 'forbidden', 'not_found'], true)) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&error=cannot_change_date');
    exit;
}
$errMap = [
    'invalid'                             => 'invalid',
    'same_dates'                          => 'same_dates',
    'no_room'                             => 'no_room',
    'missing_price'                       => 'no_room',
    'late_checkout_turnover_reserved'     => 'late_checkout_turnover_reserved',
    'late_checkout_unavailable_for_dates' => 'late_checkout_unavailable_for_dates',
];
header('Location: ' . BASE_URL . 'doi-ngay-dat-phong.php?id=' . $bid . '&error=' . ($errMap[$reason] ?? 'failed'));
exit;
