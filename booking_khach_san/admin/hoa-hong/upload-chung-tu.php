<?php
/**
 * admin/hoa-hong/upload-chung-tu.php
 * [BC172 / WR-HA-021] Upload & RBAC-protected viewer for Commission Payment Proofs.
 *
 * Security controls:
 * - POST upload: requireInventoryManager() + CSRF + boRateLimitCheck() + userCanManageHotel()
 *   + finfo MIME whitelist (JPG/PNG/WEBP) + getimagesize dimension cap (<= 4096x4096)
 *   + GD pixel re-encoding (strips EXIF & embedded polyglot payloads)
 *   + outside-webroot storage in storage_secure_partner_docs/commission_proofs/ (.htaccess denied)
 *   + defensive DB linkage to KY_QUYET_TOAN_HOA_HONG / LICH_SU_QUYET_TOAN_HOA_HONG / DOI_SOAT_HOA_HONG / HOA_HONG_DON
 * - GET ?view=<file>: RBAC-gated inline viewer (hotel_admin strictly scoped to own hotels via filename hotel ID).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';

$secureBaseDir = getSecurePartnerDocsDirectory();
$proofDir      = $secureBaseDir . '/commission_proofs';
if (!is_dir($proofDir)) {
    @mkdir($proofDir, 0750, true);
}
$proofHt = $proofDir . '/.htaccess';
if (!is_file($proofHt)) {
    @file_put_contents(
        $proofHt,
        "# [BC172 / WR-HA-021] Deny all direct HTTP access to commission payment proofs\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
        . "Options -Indexes -ExecCGI\n"
    );
}

$respondProof = static function (bool $ok, int $httpStatus, string $message, int $hotelId = 0, array $extra = []): void {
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
        renderBookingOne403Page($message, BASE_URL . 'admin/hoa-hong/', 'Quay về Đối soát hoa hồng');
    }

    $_SESSION['ha_comm_proof_flash'] = [
        'type'    => $ok ? 'success' : 'error',
        'message' => $message,
    ];
    $redir = BASE_URL . 'admin/hoa-hong/' . ($hotelId > 0 ? ('?hotel_id=' . $hotelId) : '') . '#commissionProofCard';
    header('Location: ' . $redir);
    exit;
};

// ── GET ?view=<stored_file> : Secure RBAC-controlled proof viewer ────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['view']) && is_string($_GET['view']) && trim($_GET['view']) !== '') {
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . 'dang-nhap.php');
        exit;
    }
    $userId   = currentUserId();
    $userRole = currentUserRole();
    if (!in_array($userRole, ['admin', 'super_admin', 'operator', 'hotel_admin'], true)) {
        renderBookingOne403Page('Bạn không có quyền xem chứng từ chuyển khoản hoa hồng.');
    }

    $reqFile = basename(trim($_GET['view']));
    if (!preg_match('/^proof_ks(\d+)_ky(\d+)_\d{8}_\d{6}_[a-f0-9]{8}\.(jpg|png|webp)$/', $reqFile, $m)) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo '400 Bad Request: Tên tệp chứng từ không hợp lệ.';
        exit;
    }

    $fileHotelId = (int)$m[1];
    $db = (new Database())->getConnection();
    if ($userRole === 'hotel_admin') {
        $perm = userCanManageHotel($db, $userId, $userRole, $fileHotelId);
        if (empty($perm['allowed'])) {
            renderBookingOne403Page('Bạn chỉ được xem chứng từ hoa hồng của khách sạn thuộc quyền quản lý.', BASE_URL . 'admin/hoa-hong/', 'Quay về Đối soát hoa hồng');
        }
    }

    $fullPath = $proofDir . '/' . $reqFile;
    if (!is_file($fullPath) || !is_readable($fullPath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '404 Not Found: Không tìm thấy tệp chứng từ.';
        exit;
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

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($fullPath));
    header('Content-Disposition: inline; filename="' . $reqFile . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    readfile($fullPath);
    exit;
}

// ── Upload requires Inventory Manager (hotel_admin or admin) ─────────────────
requireInventoryManager();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'admin/hoa-hong/#commissionProofCard');
    exit;
}

$userId   = currentUserId();
$userRole = currentUserRole();
$db       = (new Database())->getConnection();

// 1. CSRF verification
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $respondProof(false, 403, 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác tải chứng từ bị từ chối.');
}

// 2. Rate limiting (20 uploads / 15 minutes per user+IP)
if (function_exists('boRateLimitCheck')) {
    $rlKey = $userId . '|' . (function_exists('boGetClientIp') ? boGetClientIp() : '0.0.0.0');
    $rlRes = boRateLimitCheck('commission_proof_upload', $rlKey, 20, 900);
    if (empty($rlRes['allowed'])) {
        $respondProof(false, 429, 'Bạn đã gửi quá nhiều yêu cầu tải chứng từ. Vui lòng thử lại sau ' . (int)$rlRes['retry_after'] . ' giây.');
    }
}

// 3. Hotel scope RBAC check
$hotelId   = is_scalar($_POST['ma_khach_san'] ?? null) ? (int)$_POST['ma_khach_san'] : 0;
$periodId  = is_scalar($_POST['ma_ky_quyet_toan'] ?? null) ? max(0, (int)$_POST['ma_ky_quyet_toan']) : 0;
$bookingId = is_scalar($_POST['ma_dat_phong'] ?? null) ? max(0, (int)$_POST['ma_dat_phong']) : 0;

$perm = userCanManageHotel($db, $userId, $userRole, $hotelId);
if (empty($perm['allowed'])) {
    $respondProof(false, (int)($perm['http_status'] ?? 403), (string)($perm['message'] ?? 'Bạn không có quyền tải chứng từ cho khách sạn này.'));
}

// 4. Validate metadata fields
$refCode = trim((string)($_POST['ma_chung_tu'] ?? ''));
$refCode = preg_replace('/\s+/', ' ', $refCode) ?? '';
if (mb_strlen($refCode, 'UTF-8') < 3 || mb_strlen($refCode, 'UTF-8') > 80) {
    $respondProof(false, 400, 'Vui lòng nhập mã chứng từ / mã giao dịch chuyển khoản hợp lệ (3–80 ký tự).', $hotelId);
}

$rawAmount = trim((string)($_POST['so_tien_chuyen'] ?? ''));
$amountVnd = null;
if ($rawAmount !== '') {
    $normAmt = str_replace([',', '.', ' '], '', $rawAmount);
    if (!ctype_digit($normAmt)) {
        $respondProof(false, 400, 'Số tiền chuyển khoản phải là số nguyên dương (VNĐ).', $hotelId);
    }
    $amountVnd = (int)$normAmt;
    if ($amountVnd < 0 || $amountVnd > 100000000000) {
        $respondProof(false, 400, 'Số tiền chuyển khoản nằm ngoài phạm vi hợp lệ.', $hotelId);
    }
}

$note = mb_substr(trim((string)($_POST['ghi_chu'] ?? '')), 0, 200, 'UTF-8');

// Verify settlement period belongs to this hotel (if selected)
$periodRow = null;
if ($periodId > 0) {
    try {
        $stPer = $db->prepare('SELECT Ma_Ky_Quyet_Toan, Ma_Khach_San, Trang_Thai FROM KY_QUYET_TOAN_HOA_HONG WHERE Ma_Ky_Quyet_Toan = :pid LIMIT 1');
        $stPer->execute([':pid' => $periodId]);
        $periodRow = $stPer->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$periodRow) {
            $respondProof(false, 404, 'Không tìm thấy kỳ quyết toán hoa hồng #' . $periodId . '.', $hotelId);
        }
        if ((int)$periodRow['Ma_Khach_San'] !== $hotelId) {
            $respondProof(false, 403, 'Kỳ quyết toán #' . $periodId . ' không thuộc khách sạn #' . $hotelId . '.', $hotelId);
        }
    } catch (Throwable $e) {
        $periodId  = 0;
        $periodRow = null;
    }
}

// 5. Strict image validation: upload error, size <= 5MB, finfo MIME whitelist, getimagesize, GD pixel re-encoding
$file = $_FILES['proof_file'] ?? [];
$err  = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
$size = (int)($file['size'] ?? 0);
$tmp  = (string)($file['tmp_name'] ?? '');

if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
    $respondProof(false, 400, 'Vui lòng chọn tệp ảnh chứng từ chuyển khoản hợp lệ (JPG, PNG hoặc WEBP, tối đa 5MB).', $hotelId);
}
if ($size <= 0 || $size > 5 * 1024 * 1024) {
    $respondProof(false, 400, 'Dung lượng tệp chứng từ không hợp lệ (tối đa 5MB).', $hotelId);
}

$extMap = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];
$finfoMime = '';
if (function_exists('finfo_open')) {
    $fi = @finfo_open(FILEINFO_MIME_TYPE);
    if ($fi !== false) {
        $finfoMime = (string)@finfo_file($fi, $tmp);
        @finfo_close($fi);
    }
}
$imgInfo = @getimagesize($tmp);
$imgW    = (int)($imgInfo[0] ?? 0);
$imgH    = (int)($imgInfo[1] ?? 0);
$imgMime = (string)($imgInfo['mime'] ?? '');

if ($finfoMime === '' || !isset($extMap[$finfoMime])) {
    $respondProof(false, 400, 'Định dạng tệp không hợp lệ. Chỉ chấp nhận ảnh JPG, PNG hoặc WEBP thực tế (kiểm tra finfo).', $hotelId);
}
if (!$imgInfo || $imgMime !== $finfoMime) {
    $respondProof(false, 400, 'Nội dung tệp không khớp định dạng ảnh hoặc tệp bị hỏng.', $hotelId);
}
if ($imgW <= 0 || $imgH <= 0 || $imgW > 4096 || $imgH > 4096) {
    $respondProof(false, 400, 'Kích thước điểm ảnh vượt quá giới hạn cho phép (tối đa 4096×4096 px).', $hotelId);
}
if (!extension_loaded('gd')) {
    $respondProof(false, 500, 'Máy chủ chưa kích hoạt thư viện GD để mã hóa an toàn tệp ảnh.', $hotelId);
}

$srcImg = match ($finfoMime) {
    'image/jpeg' => @imagecreatefromjpeg($tmp),
    'image/png'  => @imagecreatefrompng($tmp),
    'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
    default      => false,
};
if ($srcImg === false) {
    $respondProof(false, 400, 'Không thể giải mã tệp ảnh chứng từ. Vui lòng xuất lại ảnh JPG/PNG hợp lệ.', $hotelId);
}

$cleanImg = @imagecreatetruecolor($imgW, $imgH);
if ($cleanImg === false) {
    @imagedestroy($srcImg);
    $respondProof(false, 500, 'Không thể khởi tạo bộ đệm xử lý ảnh trên máy chủ.', $hotelId);
}
if ($finfoMime === 'image/png' || $finfoMime === 'image/webp') {
    imagealphablending($cleanImg, false);
    imagesavealpha($cleanImg, true);
    $transparent = imagecolorallocatealpha($cleanImg, 0, 0, 0, 127);
    imagefilledrectangle($cleanImg, 0, 0, $imgW, $imgH, $transparent);
}
imagecopy($cleanImg, $srcImg, 0, 0, 0, 0, $imgW, $imgH);
@imagedestroy($srcImg);

$storedName = sprintf(
    'proof_ks%d_ky%d_%s_%s.%s',
    $hotelId,
    $periodId,
    date('Ymd_His'),
    bin2hex(random_bytes(4)),
    $extMap[$finfoMime]
);
$destPath = $proofDir . '/' . $storedName;

$savedOk = match ($finfoMime) {
    'image/jpeg' => @imagejpeg($cleanImg, $destPath, 88),
    'image/png'  => @imagepng($cleanImg, $destPath, 6),
    'image/webp' => function_exists('imagewebp') ? @imagewebp($cleanImg, $destPath, 88) : false,
    default      => false,
};
@imagedestroy($cleanImg);

if (!$savedOk || !is_file($destPath)) {
    @unlink($destPath);
    $respondProof(false, 500, 'Không thể mã hóa và lưu tệp chứng từ vào kho lưu trữ bảo mật.', $hotelId);
}

$storedSize = (int)@filesize($destPath);
$sha256     = (string)(@hash_file('sha256', $destPath) ?: '');
$origName   = preg_replace('/[^\p{L}\p{N}\s._\-]/u', '_', basename(str_replace('\\', '/', (string)($file['name'] ?? $storedName)))) ?: $storedName;

// 6. Append structured proof metadata record in outside-webroot manifest per hotel
$manifestEntry = [
    'file'            => $storedName,
    'orig_name'       => mb_substr($origName, 0, 180, 'UTF-8'),
    'hotel_id'        => $hotelId,
    'period_id'       => $periodId,
    'booking_id'      => $bookingId,
    'ref_code'        => $refCode,
    'amount_vnd'      => $amountVnd,
    'note'            => $note,
    'mime'            => $finfoMime,
    'size_bytes'      => $storedSize,
    'sha256'          => $sha256,
    'uploaded_by'     => $userId,
    'uploaded_by_nm'  => currentUserName(),
    'uploaded_role'   => $userRole,
    'uploaded_at'     => date('Y-m-d H:i:s'),
    'review_status'   => 'cho_doi_soat',
];
$manifestFile = $proofDir . '/manifest_ks' . $hotelId . '.jsonl';
@file_put_contents(
    $manifestFile,
    json_encode($manifestEntry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
    FILE_APPEND | LOCK_EX
);

// 7. Defensive DB updates — match live schema with zero broken SQL
$dbLinked = [];
$tableHasColumn = static function (PDO $pdo, string $table, string $column): bool {
    try {
        $st = $pdo->prepare('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '` LIKE :col');
        $st->execute([':col' => $column]);
        return (bool)$st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
};

// 7a. Update KY_QUYET_TOAN_HOA_HONG & LICH_SU_QUYET_TOAN_HOA_HONG when period is selected
if ($periodId > 0 && $periodRow) {
    try {
        foreach (['Chung_Tu_Thanh_Toan', 'Anh_Chung_Tu', 'File_Chung_Tu'] as $colCand) {
            if ($tableHasColumn($db, 'KY_QUYET_TOAN_HOA_HONG', $colCand)) {
                $db->prepare("UPDATE KY_QUYET_TOAN_HOA_HONG SET `{$colCand}` = :fn, Ngay_Cap_Nhat = NOW() WHERE Ma_Ky_Quyet_Toan = :pid AND Ma_Khach_San = :hid")
                   ->execute([':fn' => $storedName, ':pid' => $periodId, ':hid' => $hotelId]);
                $dbLinked[] = "KY_QUYET_TOAN_HOA_HONG.{$colCand}";
                break;
            }
        }
        $curSt = (string)($periodRow['Trang_Thai'] ?? 'cho_xac_nhan_chi');
        $histNote = mb_substr('Chứng từ ảnh: ' . $storedName . ($note !== '' ? (' | ' . $note) : ''), 0, 255, 'UTF-8');
        $db->prepare("
            INSERT INTO LICH_SU_QUYET_TOAN_HOA_HONG (
                Ma_Ky_Quyet_Toan, Hanh_Dong, Trang_Thai_Cu, Trang_Thai_Moi, Ma_Chung_Tu, Ma_Nguoi_Thuc_Hien, Ghi_Chu
            ) VALUES (:ky, 'doi_tac_tai_chung_tu', :sc, :sm, :ref, :uid, :note)
        ")->execute([
            ':ky'   => $periodId,
            ':sc'   => $curSt,
            ':sm'   => $curSt,
            ':ref'  => mb_substr($refCode, 0, 100, 'UTF-8'),
            ':uid'  => $userId,
            ':note' => $histNote,
        ]);
        $dbLinked[] = 'LICH_SU_QUYET_TOAN_HOA_HONG';
    } catch (Throwable $e) {
        error_log('[BookingOne][WR-HA-021] KY_QUYET_TOAN linkage note: ' . $e->getMessage());
    }
}

// 7b. Defensively check optional proof column on DOI_SOAT_HOA_HONG or HOA_HONG_DON if present
foreach (['DOI_SOAT_HOA_HONG', 'HOA_HONG_DON'] as $optTbl) {
    foreach (['Chung_Tu_Thanh_Toan', 'Anh_Chung_Tu', 'File_Chung_Tu'] as $colCand) {
        if ($tableHasColumn($db, $optTbl, $colCand)) {
            try {
                if ($optTbl === 'HOA_HONG_DON' && $bookingId > 0) {
                    $db->prepare("UPDATE HOA_HONG_DON SET `{$colCand}` = :fn WHERE Ma_Dat_Phong = :bid AND Ma_Khach_San = :hid")
                       ->execute([':fn' => $storedName, ':bid' => $bookingId, ':hid' => $hotelId]);
                    $dbLinked[] = "HOA_HONG_DON.{$colCand}";
                } elseif ($optTbl === 'DOI_SOAT_HOA_HONG' && $periodId > 0 && $tableHasColumn($db, $optTbl, 'Ma_Ky_Quyet_Toan')) {
                    $db->prepare("UPDATE DOI_SOAT_HOA_HONG SET `{$colCand}` = :fn WHERE Ma_Ky_Quyet_Toan = :pid AND Ma_Khach_San = :hid")
                       ->execute([':fn' => $storedName, ':pid' => $periodId, ':hid' => $hotelId]);
                    $dbLinked[] = "DOI_SOAT_HOA_HONG.{$colCand}";
                }
            } catch (Throwable $e) {
                error_log('[BookingOne][WR-HA-021] Optional table update note: ' . $e->getMessage());
            }
            break;
        }
    }
}

if (function_exists('boLogSecurityAudit')) {
    boLogSecurityAudit(
        $db,
        'commission_proof_uploaded',
        'info',
        $userId,
        $userRole,
        "KS #{$hotelId}" . ($periodId > 0 ? " Kỳ #{$periodId}" : '') . " | Chứng từ: {$refCode} | File: {$storedName} | SHA256: " . substr($sha256, 0, 16)
    );
}

$msg = 'Đã mã hóa an toàn (xóa EXIF) và lưu chứng từ chuyển khoản ' . $refCode . ' cho khách sạn #' . $hotelId
    . ($periodId > 0 ? (' (Kỳ quyết toán #' . $periodId . ')') : '')
    . '. Quản trị viên sẽ đối chiếu trước khi xác nhận quyết toán.';

$respondProof(true, 200, $msg, $hotelId, [
    'file'      => $storedName,
    'sha256'    => $sha256,
    'db_linked' => $dbLinked,
]);
