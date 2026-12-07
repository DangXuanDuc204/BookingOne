<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/vnpay-functions.php';
if (is_file(__DIR__ . '/includes/rate-limit-functions.php')) {
    require_once __DIR__ . '/includes/rate-limit-functions.php';
}
if (is_file(__DIR__ . '/includes/data-scope-functions.php')) {
    require_once __DIR__ . '/includes/data-scope-functions.php';
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['POST', 'GET'], true)) {
    http_response_code(405);
    header('Allow: POST, GET');
    exit('Method Not Allowed');
}

// [BC172] Reject unauthenticated requests cleanly with HTTP 403
if (!isLoggedIn()) {
    renderBookingOne403Page('Vui lòng đăng nhập để kiểm tra trạng thái giao dịch VNPAY.');
}

$input     = ($method === 'POST') ? $_POST : $_GET;
$bookingId = (int)($input['booking_id'] ?? 0);
$txnRef    = trim((string)($input['txn_ref'] ?? ''));
$from      = trim((string)($input['from'] ?? 'detail'));
if (!in_array($from, ['success', 'detail'], true)) {
    $from = 'detail';
}

$db = (new Database())->getConnection();
$st = $db->prepare('SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Nguoi_Dung, Trang_Thai_Thanh_Toan, Chinh_Sach_Coc_Ap_Dung FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
$st->execute([':id' => $bookingId]);
$dp = $st->fetch(PDO::FETCH_ASSOC);

if (!$dp) {
    renderBookingOne403Page('Không tìm thấy đơn đặt phòng hoặc bạn không có quyền kiểm tra giao dịch này.');
}

$ownerId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
$isOwner = canAccessOperations() || ($ownerId > 0 && $ownerId === currentUserId());
if (!$isOwner) {
    renderBookingOne403Page('Bạn không có quyền kiểm tra giao dịch cho đơn đặt phòng này.');
}

// [BC172] Enforce POST + CSRF; on authenticated owner GET without valid CSRF token, render safe POST form (no state mutation/API call on GET)
if ($method === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        renderBookingOne403Page('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng thử lại.');
    }
} else {
    $fetchSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    $getCsrf   = (string)($_GET['csrf_token'] ?? '');
    if ($fetchSite === 'cross-site' || $getCsrf === '' || !verifyCsrfToken($getCsrf)) {
        $pageTitle = 'Xác nhận kiểm tra trạng thái VNPAY – ' . SITE_NAME;
        include __DIR__ . '/includes/header.php';
        include __DIR__ . '/includes/navbar.php';
        ?>
        <div style="min-height:60vh;display:flex;align-items:center;justify-content:center;background:#f6f8fb;padding:24px;">
          <div style="background:#fff;padding:32px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.08);max-width:500px;width:100%;text-align:center;">
            <i class="fa-solid fa-rotate" style="font-size:38px;color:#0194f3;margin-bottom:14px;display:block;"></i>
            <h2 style="margin:0 0 10px;color:#0f172a;font-size:20px;">Kiểm tra trạng thái giao dịch VNPAY (QueryDR)</h2>
            <p style="color:#475569;margin-bottom:20px;line-height:1.55;font-size:14px;">
              Đơn đặt phòng <strong><?= e((string)$dp['Ma_Don_Dat_Phong']) ?></strong><?= $txnRef !== '' ? (' · Mã GD: <code>' . e($txnRef) . '</code>') : '' ?>.
              Vui lòng nhấn nút xác nhận bên dưới để truy vấn trạng thái giao dịch trực tiếp từ máy chủ VNPAY.
            </p>
            <form method="POST" action="<?= BASE_URL ?>vnpay-query-status.php" style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
              <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
              <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
              <input type="hidden" name="txn_ref" value="<?= e($txnRef) ?>">
              <input type="hidden" name="from" value="<?= e($from) ?>">
              <button type="submit" class="btn btn-primary">
                <i class="fa-solid fa-shield-halved"></i> Xác nhận kiểm tra trạng thái
              </button>
              <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bookingId ?>" class="btn btn-outline">Quay lại đơn đặt phòng</a>
            </form>
          </div>
        </div>
        <?php
        include __DIR__ . '/includes/footer.php';
        exit;
    }
}

$actorUid  = currentUserId();
$actorRole = currentUserRole();
$clientIp  = boNormalizeVnpayIpv4((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));

// [BC173 VNP-BC173-06] Giới hạn tần suất gọi VNPAY QueryDR theo từng đơn (tối đa 3 lần / 60 giây) và từng user (12 lần / 5 phút)
$rlBlocked  = false;
$retryAfter = 0;
if (function_exists('boRateLimitCheck')) {
    $rlBooking = boRateLimitCheck('vnpay_querydr_booking', $actorUid . '|' . $bookingId, 3, 60, true);
    $rlUser    = !empty($rlBooking['allowed'])
        ? boRateLimitCheck('vnpay_querydr_user', (string)$actorUid, 12, 300, true)
        : ['allowed' => false, 'retry_after' => (int)($rlBooking['retry_after'] ?? 30)];
    if (empty($rlBooking['allowed']) || empty($rlUser['allowed'])) {
        $rlBlocked  = true;
        $retryAfter = max(1, (int)($rlBooking['retry_after'] ?? 0), (int)($rlUser['retry_after'] ?? 0));
    }
}

if ($rlBlocked) {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'vnpay_querydr_rate_limited',
            'warning',
            $actorUid,
            $actorRole,
            'Rate-limited VNPAY QueryDR for booking_id=' . $bookingId . ' (retry_after=' . $retryAfter . 's)'
        );
    }
    $rlMsg = 'Bạn thao tác kiểm tra trạng thái VNPAY quá nhanh. Vui lòng đợi ' . $retryAfter . ' giây rồi thử lại.';
    $acceptHdr = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (str_contains($acceptHdr, 'application/json')) {
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'reason' => 'rate_limited', 'retry_after' => $retryAfter, 'message' => $rlMsg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (!isset($_SESSION['bo_qdr_flash']) || !is_array($_SESSION['bo_qdr_flash'])) {
            $_SESSION['bo_qdr_flash'] = [];
        }
        $_SESSION['bo_qdr_flash'][$bookingId] = $rlMsg;
    }
    boGrantSessionBookingReceipt($bookingId);
    if ($from === 'success') {
        $paySt = (string)($dp['Trang_Thai_Thanh_Toan'] ?? '');
        $csCoc = (string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? '');
        $pm    = (in_array($paySt, ['cho_xac_nhan_coc', 'dat_coc'], true) || in_array($csCoc, ['deposit_percent', 'deposit_fixed'], true))
            ? 'vnpay_deposit'
            : 'vnpay_full';
        header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $bookingId
            . '&pm=' . urlencode($pm)
            . '&vnpay_status=rate_limited'
            . '&txn_ref=' . urlencode($txnRef));
    } else {
        header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bookingId
            . '&vnpay_status=rate_limited'
            . '&qdr_msg=' . urlencode($rlMsg));
    }
    exit;
}

$vnpCfg   = getVnpayConfig();
$res      = queryVnpayTransactionDr($db, $bookingId, $txnRef, $clientIp, $vnpCfg);
$msgText  = (string)($res['message'] ?? '');

// Preserve Criterion 9 late_reconciliation_required cleanly — NEVER map it to 'confirmed'
$stCode = boMapQueryDrResultToVnpayStatus($res);

if ($stCode === 'confirmed' && function_exists('boEnsureVnpayRecordProvenance')) {
    try {
        boEnsureVnpayRecordProvenance($db, $bookingId, (string)($res['txn_ref'] ?? $txnRef), [
            'payment_gateway' => 'vnpay',
            'channel'         => 'vnpay_querydr_manual',
            'vnpay_config'    => $vnpCfg,
        ]);
    } catch (Throwable $provErr) {
        error_log('[BC173] vnpay-query-status provenance sync failed: ' . $provErr->getMessage());
    }
}

// [BC173 VNP-BC173-06] Nhật ký kiểm toán có cấu trúc cho mỗi lượt gọi QueryDR (ngoài webroot, 0 PII/secret)
try {
    $qdrLogDir = dirname(__DIR__) . '/storage_secure_config';
    if (is_dir($qdrLogDir)) {
        $rawLogRef = (string)($res['txn_ref'] ?? $txnRef);
        $maskedLogRef = function_exists('boMaskHoldPii') ? boMaskHoldPii($rawLogRef, 'txn_ref') : ($rawLogRef !== '' ? ('***' . substr($rawLogRef, -4)) : '');
        $qdrLine = json_encode([
            'ts'            => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('c'),
            'actor_id'      => $actorUid,
            'actor_role'    => $actorRole,
            'booking_id'    => $bookingId,
            'txn_ref'       => $maskedLogRef,
            'mapped_status' => $stCode,
            'vnp_resp_code' => (string)($res['vnp_resp_code'] ?? ''),
            'vnp_tx_status' => (string)($res['vnp_tx_status'] ?? ''),
            'reason'        => (string)($res['reason'] ?? ''),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        @file_put_contents($qdrLogDir . '/vnpay_querydr_requests.log', $qdrLine, FILE_APPEND | LOCK_EX);
    }
} catch (Throwable $qdrLogErr) {
}

if (session_status() === PHP_SESSION_ACTIVE) {
    if (!isset($_SESSION['bo_qdr_flash']) || !is_array($_SESSION['bo_qdr_flash'])) {
        $_SESSION['bo_qdr_flash'] = [];
    }
    $_SESSION['bo_qdr_flash'][$bookingId] = $msgText;
}
boGrantSessionBookingReceipt($bookingId);

if ($from === 'success') {
    $paySt = (string)($dp['Trang_Thai_Thanh_Toan'] ?? '');
    $csCoc = (string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? '');
    $pm    = (in_array($paySt, ['cho_xac_nhan_coc', 'dat_coc'], true) || in_array($csCoc, ['deposit_percent', 'deposit_fixed'], true))
        ? 'vnpay_deposit'
        : 'vnpay_full';
    header('Location: ' . BASE_URL . 'dat-phong-thanh-cong.php?booking_id=' . $bookingId
        . '&pm=' . urlencode($pm)
        . '&vnpay_status=' . urlencode($stCode)
        . '&txn_ref=' . urlencode((string)($res['txn_ref'] ?? $txnRef)));
} else {
    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bookingId
        . '&vnpay_status=' . urlencode($stCode)
        . '&qdr_msg=' . urlencode($msgText));
}
exit;
