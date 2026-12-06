<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
require_once __DIR__ . '/includes/data-scope-functions.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['POST', 'GET'], true)) {
    http_response_code(405);
    header('Allow: POST, GET');
    exit('Method Not Allowed');
}

if (!isLoggedIn()) {
    if ($method === 'POST') {
        renderBookingOne403Page('Vui lòng đăng nhập để khởi tạo giao dịch thanh toán VNPAY.');
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if (!canExecuteVnpaySandboxPayment(currentUserId(), currentUserRole(), currentUserEmail())) {
    renderBookingOne403Page('Giai đoạn VNPay Sandbox (VNPAY LIVE = OFF): Tài khoản chưa được cấp quyền khởi tạo giao dịch Sandbox trên môi trường hiện tại.');
}

$db = (new Database())->getConnection();

// [BC172 SEC-P1-03] Require POST + valid CSRF token; allow GET redirect ONLY when matched to
// a valid one-time session checkout nonce (or single-use fresh handoff immediately after xu-ly-dat-phong.php).
$bookingId = 0;
$payType   = 'full';
$from      = '';

if ($method === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'vnpay_create_csrf_blocked', 'warning', currentUserId(), currentUserRole(), 'Invalid CSRF token on POST vnpay-create-payment.php');
        }
        renderBookingOne403Page('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng quay lại trang chi tiết đơn và thử lại.');
    }
    $bookingId = (int)($_POST['booking_id'] ?? 0);
    $payType   = trim((string)($_POST['pay_type'] ?? 'full'));
    $from      = trim((string)($_POST['from'] ?? ''));
} else {
    // Reject cross-site GET immediately
    $fetchSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($fetchSite === 'cross-site') {
        renderBookingOne403Page('Từ chối yêu cầu GET chéo nguồn tới điểm khởi tạo thanh toán VNPAY.');
    }

    $bookingId     = (int)($_GET['booking_id'] ?? 0);
    $payType       = trim((string)($_GET['pay_type'] ?? 'full'));
    $from          = trim((string)($_GET['from'] ?? ''));
    $checkoutNonce = trim((string)($_GET['checkout_nonce'] ?? ''));

    $validGetHandoff = false;

    // (1) Explicit one-time session checkout nonce
    if (
        $bookingId > 0
        && $checkoutNonce !== ''
        && !empty($_SESSION['bo_vnpay_checkout_nonce'][$bookingId])
        && is_array($_SESSION['bo_vnpay_checkout_nonce'][$bookingId])
    ) {
        $storedEntry = $_SESSION['bo_vnpay_checkout_nonce'][$bookingId];
        $storedTok   = (string)($storedEntry['token'] ?? '');
        $storedExp   = (int)($storedEntry['expires_at'] ?? 0);
        if ($storedTok !== '' && $storedExp >= time() && hash_equals($storedTok, $checkoutNonce)) {
            $validGetHandoff = true;
            unset($_SESSION['bo_vnpay_checkout_nonce'][$bookingId]);
        }
    }

    // (2) Single-use immediate redirect handoff from xu-ly-dat-phong.php ($_SESSION['last_booking_id'])
    // Only permitted ONCE for a freshly-created booking (<= 5 min) that has 0 prior VNPAY transactions.
    if (
        !$validGetHandoff
        && $bookingId > 0
        && isset($_SESSION['last_booking_id'])
        && (int)$_SESSION['last_booking_id'] === $bookingId
        && empty($_SESSION['bo_vnpay_checkout_handoff_used'][$bookingId])
    ) {
        $stFresh = $db->prepare("
            SELECT dp.Ma_Dat_Phong,
                   (dp.Ngay_Tao >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)) AS is_fresh,
                   (SELECT COUNT(*) FROM THANHTOAN t WHERE t.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t.Cong_Thanh_Toan = 'vnpay') AS vnp_tx_cnt
            FROM   DATPHONG dp
            WHERE  dp.Ma_Dat_Phong = :id
            LIMIT  1
        ");
        $stFresh->execute([':id' => $bookingId]);
        $freshRow = $stFresh->fetch(PDO::FETCH_ASSOC);
        if ($freshRow && (int)($freshRow['is_fresh'] ?? 0) === 1 && (int)($freshRow['vnp_tx_cnt'] ?? 0) === 0) {
            $validGetHandoff = true;
            if (!isset($_SESSION['bo_vnpay_checkout_handoff_used']) || !is_array($_SESSION['bo_vnpay_checkout_handoff_used'])) {
                $_SESSION['bo_vnpay_checkout_handoff_used'] = [];
            }
            $_SESSION['bo_vnpay_checkout_handoff_used'][$bookingId] = time();
        }
    }

    if (!$validGetHandoff) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'vnpay_create_get_csrf_blocked', 'warning', currentUserId(), currentUserRole(), 'Blocked unverified GET vnpay-create-payment.php for booking_id=' . $bookingId);
        }
        renderBookingOne403Page('Yêu cầu khởi tạo thanh toán VNPAY phải sử dụng phương thức POST có mã bảo mật CSRF hợp lệ (hoặc chuyển hướng một lần ngay sau bước đặt phòng).');
    }
}

if (!in_array($payType, ['deposit', 'full'], true)) {
    $payType = 'full';
}

$st = $db->prepare('SELECT Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung, Moi_Truong_Du_Lieu, Nguon_Du_Lieu_Giao_Dich, Trang_Thai_Xac_Minh_Du_Lieu FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
$st->execute([':id' => $bookingId]);
$dp = $st->fetch(PDO::FETCH_ASSOC);

if (!$dp) {
    header('Location: ' . BASE_URL . 'index.php');
    exit;
}

$ownerId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
$isOwner = canAccessOperations() || ($ownerId > 0 && $ownerId === currentUserId());

if (!$isOwner) {
    renderBookingOne403Page('Bạn không có quyền khởi tạo thanh toán cho đơn đặt phòng này.');
}

// [BC174 WR-NFR-002] Chống spam khởi tạo bản ghi giao dịch VNPAY (15 lần / 10 phút theo đơn, 30 lần / 10 phút theo user|IP)
if (function_exists('boRateLimitCheck')) {
    $rlUid  = currentUserId();
    $rlIp   = function_exists('boGetClientIp') ? boGetClientIp() : '0.0.0.0';
    $rlBook = boRateLimitCheck('vnpay_create_booking', 'b:' . $bookingId . '|u:' . $rlUid, 15, 600, true);
    $rlUser = !empty($rlBook['allowed'])
        ? boRateLimitCheck('vnpay_create_payment', 'u:' . $rlUid . '|' . $rlIp, 30, 600, true)
        : ['allowed' => false, 'retry_after' => (int)($rlBook['retry_after'] ?? 60)];
    if (empty($rlBook['allowed']) || empty($rlUser['allowed'])) {
        $retryAfter = max(1, (int)($rlBook['retry_after'] ?? 0), (int)($rlUser['retry_after'] ?? 0));
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                $db,
                'vnpay_create_rate_limited',
                'warning',
                $rlUid,
                currentUserRole(),
                'Rate limit exceeded on vnpay-create-payment.php for booking_id=' . $bookingId . ' (retry_after=' . $retryAfter . 's)'
            );
        }
        if (!headers_sent()) {
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
        }
        $acceptHdr = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (strpos($acceptHdr, 'application/json') !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'          => false,
                'code'        => 'rate_limited',
                'retry_after' => $retryAfter,
                'message'     => 'Bạn khởi tạo giao dịch VNPAY quá nhiều lần. Vui lòng thử lại sau ' . $retryAfter . ' giây.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $pageTitle = 'Quá nhiều yêu cầu thanh toán VNPAY';
        include __DIR__ . '/includes/header.php';
        include __DIR__ . '/includes/navbar.php';
        echo '<div style="min-height:60vh;display:flex;align-items:center;justify-content:center;background:#f6f8fb;padding:24px">';
        echo '<div style="background:#fff;padding:36px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.1);max-width:480px;text-align:center">';
        echo '<i class="fa-solid fa-gauge-high" style="font-size:40px;color:#f59e0b;margin-bottom:16px;display:block"></i>';
        echo '<h2 style="margin-bottom:8px">Thao tác quá nhanh (429)</h2>';
        echo '<p style="color:#64748b;margin-bottom:20px">Bạn đã khởi tạo quá nhiều giao dịch VNPAY trong thời gian ngắn. Vui lòng đợi ' . (int)$retryAfter . ' giây rồi thử lại.</p>';
        echo '<a href="' . e(BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bookingId) . '" class="btn btn-primary"><i class="fa-solid fa-arrow-left"></i> Quay lại chi tiết đơn</a>';
        echo '</div></div>';
        include __DIR__ . '/includes/footer.php';
        exit;
    }
}

boGrantSessionBookingReceipt($bookingId);

$clientIp = boNormalizeVnpayIpv4((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
$res      = createVnpayTransactionAndUrl($db, $bookingId, $payType, $clientIp);

if (!empty($res['ok'])) {
    // [BC164] Enforce canonical non-NULL provenance on the newly created VNPAY THANHTOAN (and untagged parent DATPHONG)
    if (!empty($res['txn_ref']) && function_exists('boEnsureVnpayRecordProvenance')) {
        try {
            boEnsureVnpayRecordProvenance($db, $bookingId, (string)$res['txn_ref'], [
                'hotel_id'        => (int)($dp['Ma_Khach_San'] ?? 0),
                'payment_method'  => ($payType === 'deposit') ? 'vnpay_deposit' : 'vnpay_full',
                'payment_gateway' => 'vnpay',
                'channel'         => 'vnpay_create',
                'vnpay_config'    => getVnpayConfig(),
                'force_tx_tag'    => true,
            ]);
        } catch (Throwable $provErr) {
            error_log('[BC164] vnpay-create-payment provenance sync failed: ' . $provErr->getMessage());
        }
    }
    header('Location: ' . $res['payment_url']);
    exit;
}

$pmParam = ($payType === 'deposit') ? 'vnpay_deposit' : 'vnpay_full';
$errCode = urlencode((string)($res['reason'] ?? 'vnpay_error'));
if ($from === 'detail' && isLoggedIn()) {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bookingId . '&vnpay_error=' . $errCode);
} else {
    header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $bookingId . '&pm=' . urlencode($pmParam) . '&vnpay_error=' . $errCode);
}
exit;
