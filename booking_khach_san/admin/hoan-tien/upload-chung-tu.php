<?php
/**
 * admin/hoan-tien/upload-chung-tu.php
 * [BC173 / WR-ADM-009] Upload & RBAC-protected viewer for Refund Proof Vouchers (HOANTIEN.Anh_Chung_Tu).
 *
 * Security controls:
 * - GET ?action=view&id=<Ma_Hoan_Tien> (or ?action=view&refund_id=<id>):
 *   Verifies authenticated user is EITHER Admin Tổng / Operator OR the owning Customer of that refund's booking;
 *   returns real HTTP 403 to everyone else (other customers, hotel_admin, etc.).
 *   Verifies filename regex, outside-webroot storage path, and SHA-256 integrity checksum before streaming.
 * - POST upload:
 *   requireOperatorOrAdmin() + CSRF + boRateLimitCheck() + finfo MIME whitelist (JPG/PNG/WEBP)
 *   + getimagesize dimension cap (<= 4096x4096) + GD pixel re-encoding (strips EXIF & polyglot payloads)
 *   + outside-webroot storage in storage_private/refund_proofs/ (.htaccess denied)
 *   + saves Anh_Chung_Tu, Anh_Chung_Tu_Sha256 & Ma_Giao_Dich_Hoan into HOANTIEN + security audit log.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/refund-functions.php';

$respondRefundProof = static function (bool $ok, int $httpStatus, string $message, string $statusFilter = '', array $extra = []): void {
    if (isApiOrJsonRequest()) {
        if (!headers_sent()) {
            http_response_code($httpStatus);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(array_merge([
            'ok'      => $ok,
            'success' => $ok,
            'status'  => $httpStatus,
            'message' => $message,
        ], $extra), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($httpStatus === 403) {
        renderBookingOne403Page($message, BASE_URL . 'admin/hoan-tien/', 'Quay về Quản lý hoàn tiền');
    }

    $_SESSION['admin_refund_flash'] = [
        'type'    => $ok ? 'success' : 'error',
        'message' => $message,
    ];
    $redir = BASE_URL . 'admin/hoan-tien/' . ($statusFilter !== '' ? ('?status=' . urlencode($statusFilter)) : '');
    header('Location: ' . $redir);
    exit;
};

// ── GET ?action=view&id=<Ma_Hoan_Tien> : Strict RBAC-gated refund proof viewer ──
$reqAction = strtolower(trim((string)($_GET['action'] ?? '')));
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($reqAction === 'view' || isset($_GET['id']) || isset($_GET['refund_id']))) {
    if (!isLoggedIn()) {
        if (isApiOrJsonRequest()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'status' => 401, 'message' => 'Vui lòng đăng nhập để xem chứng từ hoàn tiền.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }

    $refundId = (int)($_GET['id'] ?? $_GET['refund_id'] ?? 0);
    if ($refundId <= 0) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo '400 Bad Request: Mã yêu cầu hoàn tiền không hợp lệ.';
        exit;
    }

    $db   = (new Database())->getConnection();
    $perm = boCanUserViewRefundProof($db, $refundId, currentUserId(), currentUserRole());
    if (empty($perm['allowed'])) {
        $code = (int)($perm['http_status'] ?? 403);
        $msg  = (string)($perm['message'] ?? 'Bạn không có quyền xem chứng từ hoàn tiền này.');
        if ($code === 403) {
            $backUrl   = (isAdmin() || isOperator()) ? (BASE_URL . 'admin/hoan-tien/') : (BASE_URL . 'hoan-tien.php');
            $backLabel = (isAdmin() || isOperator()) ? 'Quay về Quản lý hoàn tiền' : 'Quay về Hoàn tiền của tôi';
            renderBookingOne403Page($msg, $backUrl, $backLabel);
        }
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $code . ': ' . $msg;
        exit;
    }

    $refundRow  = $perm['refund'];
    $storedFile = trim((string)($refundRow['Anh_Chung_Tu'] ?? ''));
    $storedSha  = strtolower(trim((string)($refundRow['Anh_Chung_Tu_Sha256'] ?? '')));
    if ($storedFile === '') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '404 Not Found: Yêu cầu hoàn tiền #' . $refundId . ' chưa có ảnh chứng từ đính kèm.';
        exit;
    }

    $fullPath = boResolveRefundProofFilePath($storedFile);
    if ($fullPath === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '404 Not Found: Không tìm thấy tệp chứng từ hoàn tiền trong kho lưu trữ bảo mật.';
        exit;
    }

    if ($storedSha !== '' && preg_match('/^[a-f0-9]{64}$/', $storedSha)) {
        $actualSha = strtolower((string)(@hash_file('sha256', $fullPath) ?: ''));
        if ($actualSha === '' || !hash_equals($storedSha, $actualSha)) {
            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit(
                    $db,
                    'refund_proof_integrity_mismatch',
                    'warning',
                    currentUserId(),
                    currentUserRole(),
                    "SHA-256 mismatch when viewing refund proof for HOANTIEN #{$refundId}."
                );
            }
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo '500 Integrity Error: Tệp chứng từ không khớp chữ ký toàn vẹn SHA-256.';
            exit;
        }
    }

    $mime = 'application/octet-stream';
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if ($fi !== false) {
            $det = (string)@finfo_file($fi, $fullPath);
            @finfo_close($fi);
            if (in_array($det, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $mime = $det;
            }
        }
    }

    $safeFile = basename($storedFile);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($fullPath));
    header('Content-Disposition: inline; filename="' . $safeFile . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    readfile($fullPath);
    exit;
}

// ── POST upload : Restricted strictly to Admin Tổng & Operator ──────────────
requireOperatorOrAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'admin/hoan-tien/');
    exit;
}

$statusFilter = trim((string)($_POST['status_filter'] ?? ''));
if (!in_array($statusFilter, ['', 'cho_xu_ly', 'da_chap_thuan', 'cho_doi_soat_vnpay', 'da_hoan_tien', 'tu_choi'], true)) {
    $statusFilter = '';
}

$userId   = currentUserId();
$userRole = currentUserRole();
$db       = (new Database())->getConnection();

// 1. CSRF verification
if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
    $respondRefundProof(false, 403, 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác tải chứng từ bị từ chối.', $statusFilter);
}

// 2. Rate limiting (20 uploads / 15 minutes per user+IP)
if (function_exists('boRateLimitCheck')) {
    $rlKey = $userId . '|' . (function_exists('boGetClientIp') ? boGetClientIp() : '0.0.0.0');
    $rlRes = boRateLimitCheck('refund_proof_upload', $rlKey, 20, 900);
    if (empty($rlRes['allowed'])) {
        $respondRefundProof(
            false,
            429,
            'Bạn đã gửi quá nhiều yêu cầu tải chứng từ hoàn tiền. Vui lòng thử lại sau ' . max(1, (int)$rlRes['retry_after']) . ' giây.',
            $statusFilter
        );
    }
}

// 3. Validate refund ID & optional refund transaction code
$refundId       = (int)($_POST['ma_hoan_tien'] ?? $_POST['id'] ?? $_POST['refund_id'] ?? 0);
$maGiaoDichHoan = mb_substr(trim((string)($_POST['ma_giao_dich_hoan'] ?? '')), 0, 100, 'UTF-8');
if ($refundId <= 0) {
    $respondRefundProof(false, 400, 'Mã yêu cầu hoàn tiền không hợp lệ.', $statusFilter);
}

$stExist = $db->prepare('SELECT Ma_Hoan_Tien, Ma_Dat_Phong, Trang_Thai FROM HOANTIEN WHERE Ma_Hoan_Tien = :rid LIMIT 1');
$stExist->execute([':rid' => $refundId]);
$htExist = $stExist->fetch(PDO::FETCH_ASSOC);
if (!$htExist) {
    $respondRefundProof(false, 404, 'Không tìm thấy yêu cầu hoàn tiền #' . $refundId . '.', $statusFilter);
}

// 4. Validate uploaded file (HTTP upload check + GD pixel re-encoding + outside-webroot storage)
$file = $_FILES['proof_file'] ?? [];
$err  = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
$tmp  = (string)($file['tmp_name'] ?? '');

if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
    $respondRefundProof(false, 400, 'Vui lòng chọn tệp ảnh chứng từ hoàn tiền hợp lệ (JPG, PNG hoặc WEBP, tối đa 5MB).', $statusFilter);
}

$imgRes = boProcessAndStoreRefundProofImage($tmp, $refundId, 5 * 1024 * 1024);
if (empty($imgRes['ok'])) {
    $respondRefundProof(
        false,
        (int)($imgRes['http_status'] ?? 400),
        (string)($imgRes['message'] ?? 'Không thể xử lý tệp ảnh chứng từ hoàn tiền.'),
        $statusFilter
    );
}

$storedName = (string)$imgRes['filename'];
$sha256     = (string)$imgRes['sha256'];
$destPath   = (string)$imgRes['full_path'];

// 5. Persist Anh_Chung_Tu, Anh_Chung_Tu_Sha256 & Ma_Giao_Dich_Hoan into HOANTIEN
$saveRes = boSaveRefundProofMetadata($db, $refundId, $storedName, $sha256, $maGiaoDichHoan, $userId, $userRole);
if (empty($saveRes['ok'])) {
    @unlink($destPath);
    $respondRefundProof(
        false,
        (int)($saveRes['http_status'] ?? 500),
        (string)($saveRes['message'] ?? 'Không thể lưu thông tin chứng từ hoàn tiền vào CSDL.'),
        $statusFilter
    );
}

if (function_exists('boLogSecurityAudit')) {
    boLogSecurityAudit(
        $db,
        'refund_proof_uploaded',
        'info',
        $userId,
        $userRole,
        "HOANTIEN #{$refundId} | File: {$storedName} | SHA256: " . substr($sha256, 0, 16)
        . ($maGiaoDichHoan !== '' ? (" | MaGD: {$maGiaoDichHoan}") : '')
    );
}

// 6. Send refund_updated email notification safely (deduped per proof sha prefix)
try {
    $bookingId = (int)($saveRes['booking_id'] ?? $htExist['Ma_Dat_Phong'] ?? 0);
    if ($bookingId > 0) {
        if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/../../includes/mail-functions.php')) {
            require_once __DIR__ . '/../../includes/mail-functions.php';
        }
        if (function_exists('sendBookingConfirmationEmail')) {
            sendBookingConfirmationEmail($db, $bookingId, 'refund_updated', 'refund_' . $refundId . '_proof_' . substr($sha256, 0, 8));
        }
    }
} catch (Throwable $mailErr) {
    // Email errors never break proof upload
}

$msg = 'Đã mã hóa an toàn (xóa EXIF) và đính kèm ảnh chứng từ hoàn tiền cho yêu cầu #' . $refundId
    . ($maGiaoDichHoan !== '' ? (' (Mã GD hoàn: ' . $maGiaoDichHoan . ')') : '') . '.';

$respondRefundProof(true, 200, $msg, $statusFilter, [
    'refund_id'         => $refundId,
    'file'              => $storedName,
    'sha256'            => $sha256,
    'ma_giao_dich_hoan' => $maGiaoDichHoan,
    'view_url'          => boGetRefundProofViewUrl($refundId),
]);
