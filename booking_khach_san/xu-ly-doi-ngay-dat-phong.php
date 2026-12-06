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

$db     = (new Database())->getConnection();
$uid    = currentUserId();
$role   = currentUserRole();
$action = trim((string)($_POST['action'] ?? 'submit_date_change'));
$bid    = (int)($_POST['booking_id'] ?? 0);

// 1. Khách hàng tự hủy yêu cầu đổi ngày đang chờ duyệt (cho_duyet -> khach_huy)
if ($action === 'cancel_date_change_request') {
    $reqId        = (int)($_POST['request_id'] ?? 0);
    $cancelReason = trim((string)($_POST['ly_do_huy'] ?? ''));
    $fromPage     = trim((string)($_POST['from'] ?? 'change_date'));

    $cancelRes = boCancelDateChangeRequestByCustomer($db, $reqId, $uid, $cancelReason);
    $targetBid = $bid > 0 ? $bid : (int)($cancelRes['booking_id'] ?? 0);
    if ($targetBid <= 0) {
        header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
        exit;
    }
    if (!empty($cancelRes['success'])) {
        if ($fromPage === 'detail') {
            header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $targetBid . '&req_cancelled=1#rescheduleRequestsCard');
        } else {
            header('Location: ' . BASE_URL . 'doi-ngay-dat-phong.php?id=' . $targetBid . '&req_cancelled=1');
        }
        exit;
    }
    if ($fromPage === 'detail') {
        header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $targetBid . '&error=cancel_req_failed#rescheduleRequestsCard');
    } else {
        header('Location: ' . BASE_URL . 'doi-ngay-dat-phong.php?id=' . $targetBid . '&error=cancel_req_failed');
    }
    exit;
}

// 2. Xử lý đổi ngày 2 chế độ (server-enforced theo CHINHSACH_KHACHSAN.Che_Do_Doi_Ngay)
$newCheckin    = trim((string)($_POST['new_checkin'] ?? ''));
$newCheckout   = trim((string)($_POST['new_checkout'] ?? ''));
$lyDoKhach     = trim((string)($_POST['ly_do_khach'] ?? ''));
$requestedMode = trim((string)($_POST['request_mode'] ?? ''));

if ($bid <= 0) {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}

$stOwner = $db->prepare('SELECT Ma_Khach_San, Ma_Nguoi_Dung, Trang_Thai_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
$stOwner->execute([':id' => $bid]);
$dpOwner = $stOwner->fetch(PDO::FETCH_ASSOC);
if (!$dpOwner || (int)($dpOwner['Ma_Nguoi_Dung'] ?? 0) !== $uid) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&error=cannot_change_date');
    exit;
}

$resolved      = boResolveDateChangeMode($db, (int)$dpOwner['Ma_Khach_San'], $requestedMode);
$effectiveMode = (string)($resolved['effective_mode'] ?? 'require_approval');

if ($effectiveMode === 'require_approval') {
    $res = boSubmitDateChangeRequest($db, $bid, $uid, $newCheckin, $newCheckout, $lyDoKhach);
    if (!empty($res['success'])) {
        $reqId = (int)($res['request_id'] ?? 0);
        header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&reschedule_requested=1&req_id=' . $reqId . '#rescheduleRequestsCard');
        exit;
    }
} else {
    $res = executeBookingDateChange(
        $db,
        $uid,
        $role,
        $bid,
        $newCheckin,
        $newCheckout,
        $lyDoKhach !== '' ? $lyDoKhach : 'Khách tự đổi ngày',
        false
    );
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
    'duplicate_pending_request'           => 'duplicate_pending_request',
    'late_checkout_turnover_reserved'     => 'late_checkout_turnover_reserved',
    'late_checkout_unavailable_for_dates' => 'late_checkout_unavailable_for_dates',
];
header('Location: ' . BASE_URL . 'doi-ngay-dat-phong.php?id=' . $bid . '&error=' . ($errMap[$reason] ?? 'failed'));
exit;
