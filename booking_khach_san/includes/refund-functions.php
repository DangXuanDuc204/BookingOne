<?php
require_once __DIR__ . '/data-classification-functions.php';
/**
 * includes/refund-functions.php
 * Nghiệp vụ Yêu cầu & Xử lý Hoàn tiền (HOANTIEN) cho BookingOne.
 *
 * Phân biệt rõ trạng thái:
 * - 'cho_xu_ly'     : Khách hàng mới gửi yêu cầu
 * - 'da_chap_thuan' : Operator/Admin đã chấp thuận hoàn tiền (CHƯA đánh dấu tiền đã hoàn về khách)
 * - 'tu_choi'       : Operator/Admin từ chối yêu cầu
 * - 'da_hoan_tien'  : Đã hoàn tiền thực tế (chỉ ghi nhận khi có mã tham chiếu & xác nhận bằng chứng hoàn tiền thủ công)
 */

require_once __DIR__ . '/payment-functions.php';

/**
 * [BC173 / WR-ADM-009] Kiểm tra cột tồn tại trên bảng HOANTIEN (cache theo request).
 */
function boRefundTableHasColumn(PDO $db, string $columnName): bool
{
    static $cache = [];
    $key = spl_object_id($db) . ':' . strtolower($columnName);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $st = $db->prepare('SHOW COLUMNS FROM HOANTIEN LIKE :col');
        $st->execute([':col' => $columnName]);
        $cache[$key] = (bool)$st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * [BC173 / WR-ADM-009] Thư mục lưu ảnh chứng từ hoàn tiền NGOÀI webroot (storage_private/refund_proofs/).
 */
function boGetRefundProofStorageDir(): string
{
    $dir = dirname(__DIR__, 2) . '/storage_private/refund_proofs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $htFile = $dir . '/.htaccess';
    $htRule = "# [BC173 / WR-ADM-009] Deny all direct HTTP access to refund proof vouchers\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
        . "Options -Indexes -ExecCGI\n";
    if (is_dir($dir) && (!is_file($htFile) || strpos((string)@file_get_contents($htFile), 'Require all denied') === false)) {
        @file_put_contents($htFile, $htRule);
    }
    return $dir;
}

/**
 * [BC173 / WR-ADM-009] Kiểm tra tên file chứng từ hoàn tiền an toàn và phân giải đường dẫn thực tế ngoài webroot.
 */
function boResolveRefundProofFilePath(string $storedFilename, ?string $overrideDir = null): ?string
{
    $clean = basename(trim(str_replace('\\', '/', $storedFilename)));
    if ($clean === '' || !preg_match('/^refund_ht(\d+)_\d{8}_\d{6}_[a-f0-9]{8}\.(jpg|png|webp)$/', $clean)) {
        return null;
    }

    $candidates = [];
    if ($overrideDir !== null && trim($overrideDir) !== '') {
        $candidates[] = rtrim($overrideDir, '/\\') . DIRECTORY_SEPARATOR . $clean;
    } else {
        $candidates[] = boGetRefundProofStorageDir() . DIRECTORY_SEPARATOR . $clean;
        $candidates[] = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage_secure_partner_docs'
            . DIRECTORY_SEPARATOR . 'refund_proofs' . DIRECTORY_SEPARATOR . $clean;
    }

    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            return $path;
        }
    }
    return null;
}

/**
 * [BC173 / WR-ADM-009] URL endpoint xem ảnh chứng từ hoàn tiền qua lớp kiểm soát RBAC.
 */
function boGetRefundProofViewUrl(int $refundId): string
{
    $base = defined('BASE_URL') ? BASE_URL : '/';
    return $base . 'admin/hoan-tien/upload-chung-tu.php?action=view&id=' . max(0, $refundId);
}

/**
 * [BC173 / WR-ADM-009] Xác thực, mã hóa lại pixel qua GD (xóa EXIF & polyglot) và lưu ảnh chứng từ hoàn tiền ngoài webroot.
 *
 * @return array{ok: bool, http_status?: int, message?: string, filename?: string, full_path?: string, sha256?: string, mime?: string, size?: int, width?: int, height?: int}
 */
function boProcessAndStoreRefundProofImage(string $srcPath, int $refundId, int $maxBytes = 5242880, ?string $targetDir = null): array
{
    if ($refundId <= 0) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Mã yêu cầu hoàn tiền không hợp lệ.'];
    }
    if ($srcPath === '' || !is_file($srcPath) || !is_readable($srcPath)) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Tệp ảnh chứng từ hoàn tiền không tồn tại hoặc không thể đọc.'];
    }

    $fileSize = @filesize($srcPath);
    if ($fileSize === false || $fileSize <= 0 || $fileSize > $maxBytes) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Dung lượng tệp chứng từ không hợp lệ (tối đa 5MB).'];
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
            $finfoMime = (string)@finfo_file($fi, $srcPath);
            @finfo_close($fi);
        }
    }
    $imgInfo = @getimagesize($srcPath);
    $imgW    = (int)($imgInfo[0] ?? 0);
    $imgH    = (int)($imgInfo[1] ?? 0);
    $imgMime = (string)($imgInfo['mime'] ?? '');

    if ($finfoMime === '' || !isset($extMap[$finfoMime])) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Định dạng tệp không hợp lệ. Chỉ chấp nhận ảnh JPG, PNG hoặc WEBP thực tế.'];
    }
    if (!$imgInfo || $imgMime !== $finfoMime) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Nội dung tệp không khớp định dạng ảnh hoặc tệp bị hỏng.'];
    }
    if ($imgW <= 0 || $imgH <= 0 || $imgW > 4096 || $imgH > 4096) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Kích thước ảnh vượt quá giới hạn cho phép (tối đa 4096×4096 px).'];
    }
    if (!extension_loaded('gd')) {
        return ['ok' => false, 'http_status' => 500, 'message' => 'Máy chủ chưa kích hoạt thư viện GD để mã hóa an toàn tệp ảnh.'];
    }

    $srcImg = match ($finfoMime) {
        'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($srcPath) : false,
        'image/png'  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($srcPath) : false,
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
        default      => false,
    };
    if ($srcImg === false) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Không thể giải mã tệp ảnh chứng từ. Vui lòng xuất lại ảnh JPG, PNG hoặc WEBP hợp lệ.'];
    }

    $cleanImg = @imagecreatetruecolor($imgW, $imgH);
    if ($cleanImg === false) {
        @imagedestroy($srcImg);
        return ['ok' => false, 'http_status' => 500, 'message' => 'Không thể khởi tạo bộ đệm xử lý ảnh trên máy chủ.'];
    }
    if ($finfoMime === 'image/png' || $finfoMime === 'image/webp') {
        imagealphablending($cleanImg, false);
        imagesavealpha($cleanImg, true);
        $transparent = imagecolorallocatealpha($cleanImg, 0, 0, 0, 127);
        imagefilledrectangle($cleanImg, 0, 0, $imgW, $imgH, $transparent);
    }
    imagecopy($cleanImg, $srcImg, 0, 0, 0, 0, $imgW, $imgH);
    @imagedestroy($srcImg);

    $storageDir = ($targetDir !== null && trim($targetDir) !== '')
        ? rtrim($targetDir, '/\\')
        : boGetRefundProofStorageDir();
    if (!is_dir($storageDir) && !@mkdir($storageDir, 0750, true)) {
        @imagedestroy($cleanImg);
        return ['ok' => false, 'http_status' => 500, 'message' => 'Không thể khởi tạo thư mục lưu trữ bảo mật ngoài webroot.'];
    }

    $storedName = sprintf(
        'refund_ht%d_%s_%s.%s',
        $refundId,
        date('Ymd_His'),
        bin2hex(random_bytes(4)),
        $extMap[$finfoMime]
    );
    $destPath = $storageDir . DIRECTORY_SEPARATOR . $storedName;

    $savedOk = match ($finfoMime) {
        'image/jpeg' => @imagejpeg($cleanImg, $destPath, 88),
        'image/png'  => @imagepng($cleanImg, $destPath, 6),
        'image/webp' => function_exists('imagewebp') ? @imagewebp($cleanImg, $destPath, 88) : false,
        default      => false,
    };
    @imagedestroy($cleanImg);

    if (!$savedOk || !is_file($destPath)) {
        @unlink($destPath);
        return ['ok' => false, 'http_status' => 500, 'message' => 'Không thể mã hóa và lưu tệp chứng từ vào kho lưu trữ bảo mật.'];
    }

    $storedSize = (int)@filesize($destPath);
    $sha256     = (string)(@hash_file('sha256', $destPath) ?: '');
    if ($storedSize <= 0 || $sha256 === '') {
        @unlink($destPath);
        return ['ok' => false, 'http_status' => 500, 'message' => 'Không thể tính mã băm SHA-256 cho tệp chứng từ.'];
    }

    return [
        'ok'        => true,
        'filename'  => $storedName,
        'full_path' => $destPath,
        'sha256'    => $sha256,
        'mime'      => $finfoMime,
        'size'      => $storedSize,
        'width'     => $imgW,
        'height'    => $imgH,
    ];
}

/**
 * [BC173 / WR-ADM-009] Kiểm soát RBAC xem ảnh chứng từ hoàn tiền:
 * Chỉ cho phép Admin Tổng / Operator HOẶC chính Khách hàng sở hữu đơn đặt phòng của yêu cầu hoàn tiền đó.
 * Mọi đối tượng khác (khách hàng khác, hotel_admin, khách vãng lai) trả 403.
 *
 * @return array{allowed: bool, http_status: int, message: string, refund?: array}
 */
function boCanUserViewRefundProof(PDO $db, int $refundId, int $userId, string $userRole): array
{
    if ($userId <= 0) {
        return ['allowed' => false, 'http_status' => 401, 'message' => 'Vui lòng đăng nhập để xem chứng từ hoàn tiền.'];
    }
    if ($refundId <= 0) {
        return ['allowed' => false, 'http_status' => 400, 'message' => 'Mã yêu cầu hoàn tiền không hợp lệ.'];
    }

    $stmt = $db->prepare("
        SELECT ht.Ma_Hoan_Tien, ht.Ma_Dat_Phong, ht.Ma_Nguoi_Yeu_Cau,
               ht.Anh_Chung_Tu, ht.Anh_Chung_Tu_Sha256, ht.Ma_Giao_Dich_Hoan,
               ht.Trang_Thai, dp.Ma_Nguoi_Dung AS Booking_Owner_Id, dp.Ma_Don_Dat_Phong
        FROM   HOANTIEN ht
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        WHERE  ht.Ma_Hoan_Tien = :rid
        LIMIT  1
    ");
    $stmt->execute([':rid' => $refundId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['allowed' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền #' . $refundId . '.'];
    }

    $isPlatformStaff = in_array($userRole, ['admin', 'super_admin', 'operator'], true);
    $isOwningCustomer = ((int)$row['Booking_Owner_Id'] === $userId) || ((int)$row['Ma_Nguoi_Yeu_Cau'] === $userId);

    if (!$isPlatformStaff && !$isOwningCustomer) {
        return [
            'allowed'     => false,
            'http_status' => 403,
            'message'     => 'Bạn không có quyền xem chứng từ hoàn tiền của yêu cầu #' . $refundId . '.',
        ];
    }

    return [
        'allowed'     => true,
        'http_status' => 200,
        'message'     => 'OK',
        'refund'      => $row,
    ];
}

/**
 * [BC173 / WR-ADM-009] Lưu metadata ảnh chứng từ hoàn tiền (Anh_Chung_Tu, Anh_Chung_Tu_Sha256, Ma_Giao_Dich_Hoan) vào HOANTIEN.
 * Tuân thủ thứ tự khóa chuẩn DATPHONG -> HOANTIEN.
 */
function boSaveRefundProofMetadata(
    PDO $db,
    int $refundId,
    string $storedFilename,
    string $sha256,
    string $maGiaoDichHoan = '',
    int $actorId = 0,
    string $actorRole = ''
): array {
    if ($refundId <= 0 || trim($storedFilename) === '' || !preg_match('/^[a-f0-9]{64}$/', strtolower($sha256))) {
        return ['ok' => false, 'http_status' => 400, 'message' => 'Dữ liệu chứng từ hoàn tiền không hợp lệ.'];
    }
    if ($actorId <= 0 || !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['ok' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền cập nhật chứng từ hoàn tiền.'];
    }

    $hasImgCol   = boRefundTableHasColumn($db, 'Anh_Chung_Tu');
    $hasShaCol   = boRefundTableHasColumn($db, 'Anh_Chung_Tu_Sha256');
    $hasTxCol    = boRefundTableHasColumn($db, 'Ma_Giao_Dich_Hoan');
    if (!$hasImgCol || !$hasShaCol) {
        return ['ok' => false, 'http_status' => 500, 'message' => 'CSDL chưa có cột lưu ảnh chứng từ hoàn tiền (Anh_Chung_Tu).'];
    }

    $maGiaoDichHoan = mb_substr(trim($maGiaoDichHoan), 0, 100, 'UTF-8');
    $oldFilename    = '';
    $startedTx      = false;

    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // Khóa theo thứ tự chuẩn toàn hệ thống: DATPHONG -> HOANTIEN
        $stFind = $db->prepare('SELECT Ma_Dat_Phong FROM HOANTIEN WHERE Ma_Hoan_Tien = :rid LIMIT 1');
        $stFind->execute([':rid' => $refundId]);
        $bookingId = (int)$stFind->fetchColumn();
        if ($bookingId <= 0) {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền #' . $refundId . '.'];
        }

        $stDp = $db->prepare('SELECT Ma_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stDp->execute([':bid' => $bookingId]);
        if (!$stDp->fetchColumn()) {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng liên quan.'];
        }

        $stHt = $db->prepare('SELECT Ma_Hoan_Tien, Anh_Chung_Tu FROM HOANTIEN WHERE Ma_Hoan_Tien = :rid LIMIT 1 FOR UPDATE');
        $stHt->execute([':rid' => $refundId]);
        $htRow = $stHt->fetch(PDO::FETCH_ASSOC);
        if (!$htRow) {
            if ($startedTx) $db->rollBack();
            return ['ok' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
        }
        $oldFilename = trim((string)($htRow['Anh_Chung_Tu'] ?? ''));

        $setSql = 'Anh_Chung_Tu = :img, Anh_Chung_Tu_Sha256 = :sha';
        $params = [
            ':img' => $storedFilename,
            ':sha' => strtolower($sha256),
            ':rid' => $refundId,
        ];
        if ($hasTxCol && $maGiaoDichHoan !== '') {
            $setSql .= ', Ma_Giao_Dich_Hoan = :mgd';
            $params[':mgd'] = $maGiaoDichHoan;
        }

        $db->prepare("UPDATE HOANTIEN SET {$setSql} WHERE Ma_Hoan_Tien = :rid")->execute($params);

        if ($startedTx) {
            $db->commit();
        }

        // Xóa tệp cũ chỉ sau khi DB đã commit thành công (không xóa nếu cùng tên)
        if ($oldFilename !== '' && $oldFilename !== $storedFilename) {
            $oldPath = boResolveRefundProofFilePath($oldFilename);
            if ($oldPath !== null && is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        return [
            'ok'         => true,
            'http_status'=> 200,
            'booking_id' => $bookingId,
            'filename'   => $storedFilename,
            'sha256'     => strtolower($sha256),
            'message'    => 'Đã lưu ảnh chứng từ hoàn tiền cho yêu cầu #' . $refundId . '.',
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi lưu thông tin chứng từ hoàn tiền.'];
    }
}

function getRefundStatusMeta(string $status): array
{
    return match ($status) {
        'cho_xu_ly'     => ['label' => 'Chờ xử lý',              'bg' => '#fef3c7', 'fg' => '#92400e'],
        'da_chap_thuan' => ['label' => 'Đã chấp thuận (Chờ chi)', 'bg' => '#dbeafe', 'fg' => '#1e40af'],
        'tu_choi'       => ['label' => 'Từ chối',                'bg' => '#fee2e2', 'fg' => '#991b1b'],
        'da_hoan_tien'  => ['label' => 'Đã hoàn tiền thành công', 'bg' => '#dcfce7', 'fg' => '#166534'],
        default         => ['label' => $status,                   'bg' => '#f1f5f9', 'fg' => '#334155'],
    };
}

/**
 * Phân biệt rõ kênh hoàn tiền nội bộ thủ công vs trạng thái xác nhận VNPAY.
 * Không bao giờ hiển thị "VNPAY đã xác nhận" nếu chưa có phản hồi hợp lệ từ VNPAY Refund API.
 */
function getRefundChannelMeta(string $channel): array
{
    return match ($channel) {
        'vnpay_da_xac_nhan'   => ['label' => 'VNPAY đã xác nhận hoàn trả',   'bg' => '#dcfce7', 'fg' => '#166534'],
        'vnpay_chua_xac_nhan' => ['label' => 'VNPAY chưa xác nhận',          'bg' => '#fef3c7', 'fg' => '#92400e'],
        'hoan_noi_bo'         => ['label' => 'Hoàn tiền nội bộ (Thủ công)',  'bg' => '#e0f2fe', 'fg' => '#0369a1'],
        default               => ['label' => 'Hoàn tiền nội bộ (Thủ công)',  'bg' => '#e0f2fe', 'fg' => '#0369a1'],
    };
}

function getCompletedRefundedAmount(PDO $db, int $bookingId): float
{
    if ($bookingId <= 0) {
        return 0.0;
    }
    $st = $db->prepare("SELECT COALESCE(SUM(So_Tien_Hoan_Thuc_Te), 0) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'da_hoan_tien'");
    $st->execute([':id' => $bookingId]);
    return round(max(0.0, (float)$st->fetchColumn()), 2);
}

function getRefundEligibilityForBooking(PDO $db, array $dp): array
{
    $bookingId       = (int)($dp['Ma_Dat_Phong'] ?? 0);
    $confirmedPaid   = getConfirmedPaidAmount($db, $bookingId);
    $alreadyRefunded = getCompletedRefundedAmount($db, $bookingId);
    $maxRefundable   = (($dp['Trang_Thai_Thanh_Toan'] ?? '') === 'hoan_tien')
        ? 0.0
        : round(max(0.0, $confirmedPaid - $alreadyRefunded), 2);

    require_once __DIR__ . '/deposit-policy-functions.php';
    $policy = calculateBookingCancelRefundByPolicy($dp, $maxRefundable);

    return [
        'confirmed_paid'   => $confirmedPaid,
        'already_refunded' => $alreadyRefunded,
        'max_refundable'   => $maxRefundable,
        'policy'           => $policy,
    ];
}

/**
 * Khách hàng gửi yêu cầu hoàn tiền cho đơn thuộc tài khoản của mình.
 */
function createRefundRequest(PDO $db, int $userId, int $bookingId, array $input): array
{
    if ($userId <= 0 || $bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin đơn đặt phòng không hợp lệ.'];
    }

    $lyDo      = trim((string)($input['ly_do'] ?? ''));
    $phuongThuc = trim((string)($input['phuong_thuc'] ?? 'chuyen_khoan'));
    $ghiChu    = trim((string)($input['ghi_chu'] ?? ''));
    $rawAmount = trim((string)($input['so_tien'] ?? ''));

    if ($lyDo === '' || mb_strlen($lyDo, 'UTF-8') > 100) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn lý do hoàn tiền hợp lệ.'];
    }
    if (!in_array($phuongThuc, ['chuyen_khoan', 'vi_dien_tu', 'tien_mat'], true)) {
        $phuongThuc = 'chuyen_khoan';
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id AND Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId, ':uid' => $userId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền gửi yêu cầu hoàn tiền cho đơn này.'];
        }

        $elig = getRefundEligibilityForBooking($db, $dp);
        if ($elig['confirmed_paid'] <= 0) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 400, 'message' => 'Đơn đặt phòng chưa phát sinh thanh toán thành công nên không thể hoàn tiền.'];
        }
        if ($elig['max_refundable'] <= 0) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Đơn đặt phòng đã được hoàn hết số tiền hợp lệ.'];
        }

        $stDup = $db->prepare("SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan')");
        $stDup->execute([':id' => $bookingId]);
        if ((int)$stDup->fetchColumn() > 0) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Đơn đặt phòng này đang có yêu cầu hoàn tiền chờ xử lý hoặc đã chấp thuận.'];
        }

        $requestedAmount = $elig['max_refundable'];
        if ($rawAmount !== '') {
            if (!is_numeric($rawAmount) || (float)$rawAmount <= 0) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Số tiền đề nghị hoàn phải lớn hơn 0.'];
            }
            $requestedAmount = round((float)$rawAmount, 2);
            if ($requestedAmount > $elig['max_refundable'] + 0.01) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Số tiền đề nghị hoàn vượt quá số tiền thực tế đã thanh toán còn có thể hoàn.'];
            }
        }

        $validRefundTypes = ['huy_don', 'giam_gia_doi_ngay', 'boi_thuong_uu_dai', 'hoan_coc', 'thu_thua'];
        $loaiHoanTien     = trim((string)($input['loai_hoan_tien'] ?? ''));
        if (!in_array($loaiHoanTien, $validRefundTypes, true)) {
            if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy' || $lyDo === 'huy_don') {
                $loaiHoanTien = 'huy_don';
            } elseif ($lyDo === 'thanh_toan_sai') {
                $loaiHoanTien = 'thu_thua';
            } elseif ($lyDo === 'hoan_coc') {
                $loaiHoanTien = 'hoan_coc';
            } else {
                $loaiHoanTien = 'boi_thuong_uu_dai';
            }
        }

        $ins = $db->prepare("
            INSERT INTO HOANTIEN (
                Ma_Dat_Phong, Ma_Nguoi_Yeu_Cau, So_Tien_Da_Thanh_Toan, So_Tien_De_Nghi,
                So_Tien_Hoan_Thuc_Te, Ly_Do, Loai_Hoan_Tien, Phuong_Thuc, Ghi_Chu, Trang_Thai, Ngay_Yeu_Cau,
                Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
            ) VALUES (
                :dp_id, :uid, :paid, :req_amt,
                0.00, :ly_do, :loai_ht, :pt, :ghi_chu, 'cho_xu_ly', NOW(), :data_source, :data_env, :data_verify
            )
        ");
        $rfEnv    = !empty($dp['Moi_Truong_Du_Lieu']) ? (string)$dp['Moi_Truong_Du_Lieu'] : currentDataEnvironment();
        $rfVerify = !empty($dp['Trang_Thai_Xac_Minh_Du_Lieu']) ? (string)$dp['Trang_Thai_Xac_Minh_Du_Lieu'] : currentVerificationStatus();
        $ins->execute([
            ':dp_id'       => $bookingId,
            ':uid'         => $userId,
            ':paid'        => $elig['confirmed_paid'],
            ':req_amt'     => $requestedAmount,
            ':ly_do'       => $lyDo,
            ':loai_ht'     => $loaiHoanTien,
            ':pt'          => $phuongThuc,
            ':ghi_chu'     => $ghiChu !== '' ? $ghiChu : null,
            ':data_source' => currentTransactionSource(),
            ':data_env'    => $rfEnv,
            ':data_verify' => $rfVerify,
        ]);
        $newId = (int)$db->lastInsertId();

        if ($startedTx) {
            $db->commit();
        }
        return ['success' => true, 'http_status' => 200, 'refund_id' => $newId, 'message' => 'Đã ghi nhận yêu cầu hoàn tiền #' . $newId . '.'];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể lưu yêu cầu hoàn tiền.'];
    }
}

function getCustomerRefundRequests(PDO $db, int $userId): array
{
    $stmt = $db->prepare("
        SELECT ht.*, dp.Ma_Don_Dat_Phong, dp.Tong_Tien, k.Ten_Khach_San
        FROM   HOANTIEN ht
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE  ht.Ma_Nguoi_Yeu_Cau = :uid
        ORDER  BY ht.Ma_Hoan_Tien DESC
    ");
    $stmt->execute([':uid' => $userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getRefundRequestsForAdmin(PDO $db, string $statusFilter = ''): array
{
    $where  = '1=1';
    $params = [];
    if ($statusFilter === 'cho_doi_soat_vnpay') {
        $where = "ht.Trang_Thai IN ('cho_xu_ly','da_chap_thuan') AND (ht.Ma_Tham_Chieu_Hoan_Tien LIKE 'INIT_API:%' OR ht.Ma_Tham_Chieu_Hoan_Tien LIKE 'PENDING_API:%' OR ht.Ma_Tham_Chieu_Hoan_Tien LIKE 'RESP_%')";
    } elseif (in_array($statusFilter, ['cho_xu_ly', 'da_chap_thuan', 'tu_choi', 'da_hoan_tien'], true)) {
        $where         = 'ht.Trang_Thai = :st';
        $params[':st'] = $statusFilter;
    }

    $stmt = $db->prepare("
        SELECT ht.*,
               dp.Ma_Don_Dat_Phong, dp.Tong_Tien, dp.Ngay_Nhan_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
               k.Ten_Khach_San,
               u_req.Ho_Ten AS Ten_Nguoi_Yeu_Cau, u_req.Email AS Email_Nguoi_Yeu_Cau,
               u_proc.Ho_Ten AS Ten_Nguoi_Xu_Ly, u_proc.Vai_Tro AS Vai_Tro_Xu_Ly,
               (SELECT tt.Ma_Giao_Dich FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = ht.Ma_Dat_Phong AND tt.Cong_Thanh_Toan = 'vnpay' AND tt.Trang_Thai = 'thanh_cong' ORDER BY tt.Ma_Thanh_Toan DESC LIMIT 1) AS Orig_Ma_Giao_Dich,
               (SELECT tt.So_Tien FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = ht.Ma_Dat_Phong AND tt.Cong_Thanh_Toan = 'vnpay' AND tt.Trang_Thai = 'thanh_cong' ORDER BY tt.Ma_Thanh_Toan DESC LIMIT 1) AS Orig_So_Tien
        FROM   HOANTIEN ht
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        JOIN   NGUOIDUNG u_req ON u_req.Ma_Nguoi_Dung = ht.Ma_Nguoi_Yeu_Cau
        LEFT JOIN NGUOIDUNG u_proc ON u_proc.Ma_Nguoi_Dung = ht.Ma_Nguoi_Xu_Ly
        WHERE  {$where}
        ORDER  BY FIELD(ht.Trang_Thai, 'cho_xu_ly', 'da_chap_thuan', 'da_hoan_tien', 'tu_choi'), ht.Ma_Hoan_Tien DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['_elig'] = getRefundEligibilityForBooking($db, $r);
    }
    unset($r);

    return $rows;
}

/**
 * Operator / Admin xét duyệt và ghi nhận hoàn tiền thực tế thủ công.
 *
 * @param string $action 'approve' | 'reject' | 'complete_manual'
 */
function processRefundDecision(PDO $db, int $processorId, string $processorRole, int $refundId, string $action, array $input): array
{
    if ($processorId <= 0 || !in_array($processorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền xử lý hoàn tiền.'];
    }
    if ($refundId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã yêu cầu hoàn tiền không hợp lệ.'];
    }
    if (!in_array($action, ['approve', 'reject', 'complete_manual'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thao tác xử lý hoàn tiền không hợp lệ.'];
    }

    $lyDoXuLy = trim((string)($input['ly_do_xu_ly'] ?? ''));

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // Thứ tự khóa chuẩn toàn hệ thống: DATPHONG -> HOANTIEN (phòng deadlock với executeBookingCancellation)
        $stFind = $db->prepare('SELECT Ma_Dat_Phong FROM HOANTIEN WHERE Ma_Hoan_Tien = :rid LIMIT 1');
        $stFind->execute([':rid' => $refundId]);
        $bookingId = (int)$stFind->fetchColumn();
        if ($bookingId <= 0) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
        }

        $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $stDp->execute([':id' => $bookingId]);
        $dp = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng liên quan.'];
        }

        $stHt = $db->prepare('SELECT * FROM HOANTIEN WHERE Ma_Hoan_Tien = :rid LIMIT 1 FOR UPDATE');
        $stHt->execute([':rid' => $refundId]);
        $ht = $stHt->fetch(PDO::FETCH_ASSOC);
        if (!$ht) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
        }

        if ((int)$ht['Ma_Nguoi_Yeu_Cau'] === $processorId) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 403, 'message' => 'Không được phép tự duyệt yêu cầu hoàn tiền của chính mình.'];
        }

        $currentStatus = (string)$ht['Trang_Thai'];
        $elig          = getRefundEligibilityForBooking($db, $dp);

        if ($action === 'approve') {
            if ($currentStatus !== 'cho_xu_ly') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Yêu cầu hoàn tiền không ở trạng thái Chờ xử lý (chống duyệt lặp).'];
            }
            if ($lyDoXuLy === '' || mb_strlen($lyDoXuLy, 'UTF-8') < 5) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do/ghi chú chấp thuận (tối thiểu 5 ký tự).'];
            }

            $rawApproveAmt = trim((string)($input['so_tien_duyet'] ?? ''));
            $approveAmt    = $rawApproveAmt !== '' ? round((float)$rawApproveAmt, 2) : (float)$ht['So_Tien_De_Nghi'];
            if ($approveAmt <= 0 || $approveAmt > $elig['max_refundable'] + 0.01) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Số tiền chấp thuận hoàn vượt quá số tiền thực tế còn có thể hoàn (' . number_format($elig['max_refundable'], 0, ',', '.') . ' ₫).'];
            }

            $validRefundTypes = ['huy_don', 'giam_gia_doi_ngay', 'boi_thuong_uu_dai', 'hoan_coc', 'thu_thua'];
            $newLoai          = trim((string)($input['loai_hoan_tien'] ?? ''));
            $loaiHoanTien     = in_array($newLoai, $validRefundTypes, true)
                ? $newLoai
                : (string)($ht['Loai_Hoan_Tien'] ?? 'boi_thuong_uu_dai');

            $upd = $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai = 'da_chap_thuan',
                    So_Tien_De_Nghi = :amt,
                    Loai_Hoan_Tien = :loai_ht,
                    Ma_Nguoi_Xu_Ly = :pid,
                    Ly_Do_Xu_Ly = :ly_do,
                    Ngay_Xu_Ly = NOW()
                WHERE Ma_Hoan_Tien = :rid
            ");
            $upd->execute([
                ':amt'     => $approveAmt,
                ':loai_ht' => $loaiHoanTien,
                ':pid'     => $processorId,
                ':ly_do'   => $lyDoXuLy,
                ':rid'     => $refundId,
            ]);
            // Lưu ý: KHÔNG tự gán DATPHONG/THANHTOAN='hoan_tien' khi mới chấp thuận; phải chờ xác nhận đã chi hoàn tiền thực tế.
            $msg = "Đã chấp thuận yêu cầu hoàn tiền #{$refundId} (chờ ghi nhận chứng từ chi hoàn tiền thực tế).";
        } elseif ($action === 'reject') {
            if (!in_array($currentStatus, ['cho_xu_ly', 'da_chap_thuan'], true)) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Yêu cầu hoàn tiền đã hoàn tất hoặc bị từ chối trước đó.'];
            }
            if ($lyDoXuLy === '' || mb_strlen($lyDoXuLy, 'UTF-8') < 5) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do từ chối (tối thiểu 5 ký tự).'];
            }
            $upd = $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai = 'tu_choi',
                    Ma_Nguoi_Xu_Ly = :pid,
                    Ly_Do_Xu_Ly = :ly_do,
                    Ngay_Xu_Ly = NOW()
                WHERE Ma_Hoan_Tien = :rid
            ");
            $upd->execute([
                ':pid'   => $processorId,
                ':ly_do' => $lyDoXuLy,
                ':rid'   => $refundId,
            ]);
            $msg = "Đã từ chối yêu cầu hoàn tiền #{$refundId}.";
        } else { // complete_manual
            if ($currentStatus !== 'da_chap_thuan') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ được ghi nhận hoàn tiền thành công cho yêu cầu Đã chấp thuận (chống hoàn tiền 2 lần).'];
            }
            $confirmProof = !empty($input['confirm_manual_proof']);
            $refCode      = trim((string)($input['ma_tham_chieu'] ?? ''));
            $kenhHoanTien = trim((string)($input['kenh_hoan_tien'] ?? 'hoan_noi_bo'));
            if ($kenhHoanTien === 'vnpay_da_xac_nhan') {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Chưa có xác nhận từ VNPAY Refund API — không được đánh dấu đã hoàn tiền qua VNPAY. Chỉ ghi nhận Hoàn tiền nội bộ có chứng từ thủ công.'];
            }
            if (!in_array($kenhHoanTien, ['hoan_noi_bo', 'vnpay_chua_xac_nhan'], true)) {
                $kenhHoanTien = 'hoan_noi_bo';
            }
            if (!$confirmProof || $refCode === '' || mb_strlen($refCode, 'UTF-8') < 5) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Cần tích xác nhận và nhập mã tham chiếu chứng từ hoàn tiền thủ công (tối thiểu 5 ký tự).'];
            }

            $rawActualAmt = trim((string)($input['so_tien_thuc_te'] ?? ''));
            $actualAmt    = $rawActualAmt !== '' ? round((float)$rawActualAmt, 2) : (float)$ht['So_Tien_De_Nghi'];
            if ($actualAmt <= 0 || $actualAmt > $elig['max_refundable'] + 0.01) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Số tiền hoàn thực tế vượt quá số dư có thể hoàn.'];
            }

            $proofFileName = trim((string)($input['anh_chung_tu'] ?? ''));
            $proofSha256   = strtolower(trim((string)($input['anh_chung_tu_sha256'] ?? '')));
            $maGiaoDichHoan = mb_substr(trim((string)($input['ma_giao_dich_hoan'] ?? '')), 0, 100, 'UTF-8');
            if ($maGiaoDichHoan === '') {
                $maGiaoDichHoan = mb_substr($refCode, 0, 100, 'UTF-8');
            }

            $extraSetSql = '';
            $updParams = [
                ':kenh'   => $kenhHoanTien,
                ':amt'    => $actualAmt,
                ':ref'    => mb_substr($refCode, 0, 120, 'UTF-8'),
                ':pid'    => $processorId,
                ':ly_do'  => $lyDoXuLy,
                ':ly_do2' => $lyDoXuLy,
                ':rid'    => $refundId,
            ];
            if ($proofFileName !== '' && preg_match('/^[a-f0-9]{64}$/', $proofSha256)
                && boRefundTableHasColumn($db, 'Anh_Chung_Tu')
                && boRefundTableHasColumn($db, 'Anh_Chung_Tu_Sha256')
            ) {
                $extraSetSql .= ", Anh_Chung_Tu = :proof_img, Anh_Chung_Tu_Sha256 = :proof_sha";
                $updParams[':proof_img'] = $proofFileName;
                $updParams[':proof_sha'] = $proofSha256;
            }
            if ($maGiaoDichHoan !== '' && boRefundTableHasColumn($db, 'Ma_Giao_Dich_Hoan')) {
                $extraSetSql .= ", Ma_Giao_Dich_Hoan = :mgd_hoan";
                $updParams[':mgd_hoan'] = $maGiaoDichHoan;
            }

            $upd = $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai = 'da_hoan_tien',
                    Kenh_Hoan_Tien = :kenh,
                    So_Tien_Hoan_Thuc_Te = :amt,
                    Ma_Tham_Chieu_Hoan_Tien = :ref,
                    Ma_Nguoi_Xu_Ly = :pid,
                    Ly_Do_Xu_Ly = CASE WHEN :ly_do <> '' THEN :ly_do2 ELSE Ly_Do_Xu_Ly END,
                    Ngay_Hoan_Thanh = NOW(){$extraSetSql}
                WHERE Ma_Hoan_Tien = :rid
            ");
            $upd->execute($updParams);

            // Đồng bộ lại DATPHONG.Trang_Thai_Thanh_Toan theo nghĩa vụ phải thu & số đã thanh toán ròng sau hoàn tiền;
            // giữ nguyên các dòng THANHTOAN gốc để bảo toàn lịch sử giao dịch.
            syncBookingPaymentStatusAfterAmountChange(
                $db,
                $bookingId,
                (float)$dp['Tong_Tien'],
                (string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'),
                (string)($dp['Trang_Thai_Dat_Phong'] ?? '')
            );

            // [BC83.3] Đồng bộ lại snapshot hoa hồng HOA_HONG_DON sau khi chi hoàn tiền thực tế
            require_once __DIR__ . '/commission-functions.php';
            if (function_exists('syncBookingCommissionSnapshot')) {
                syncBookingCommissionSnapshot($db, $bookingId);
            }

            $msg = "Đã ghi nhận hoàn tiền thủ công thành công cho yêu cầu #{$refundId} (Mã tham chiếu: {$refCode}).";
        }

        if ($startedTx) {
            $db->commit();
        }
        try {
            if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                require_once __DIR__ . '/mail-functions.php';
            }
            if (function_exists('sendBookingConfirmationEmail')) {
                sendBookingConfirmationEmail($db, $bookingId, 'refund_updated', 'refund_' . $refundId . '_' . $action);
            }
        } catch (Throwable $mailErr) {}
        return ['success' => true, 'http_status' => 200, 'message' => $msg];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi xử lý hoàn tiền.'];
    }
}

/**
 * Xác thực độc lập JSON phản hồi từ VNPAY Refund API (chữ ký HMAC-SHA512, giao dịch gốc, số tiền, trạng thái hoàn).
 * Tuyệt đối không chấp nhận việc Admin tự nhập tay các trường khớp hoặc dùng QueryDR của giao dịch thanh toán làm bằng chứng hoàn tiền.
 */
function verifyVnpayRefundEvidencePayload(string $rawPayload, string $origTxnRef, string $oldReqId, float $actualAmt, ?array $vnpayConfig = null): array
{
    $rawPayload = trim($rawPayload);
    if ($rawPayload === '') {
        return [
            'ok' => false,
            'message' => 'Thiếu JSON phản hồi xác thực từ VNPAY Refund API (có chữ ký vnp_SecureHash). Không cho phép xác nhận hoàn tiền chỉ bằng dữ liệu Admin tự nhập tay.',
        ];
    }

    $decoded = json_decode($rawPayload, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'message' => 'Dữ liệu JSON bằng chứng VNPAY không hợp lệ.'];
    }

    $cmd = strtolower(trim((string)($decoded['vnp_Command'] ?? '')));
    if ($cmd === 'querydr') {
        return [
            'ok' => false,
            'message' => 'Không được coi QueryDR của giao dịch thanh toán là bằng chứng hoàn tiền. Chỉ chấp nhận phản hồi hoàn tiền thực tế từ VNPAY (vnp_Command=refund) có chữ ký hợp lệ.',
        ];
    }
    if ($cmd !== 'refund') {
        return ['ok' => false, 'message' => 'Bằng chứng VNPAY phải có vnp_Command=refund được VNPAY xác nhận hoàn tiền.'];
    }

    require_once __DIR__ . '/vnpay-functions.php';
    $cfg = $vnpayConfig ?? getVnpayConfig();
    $hashSecret = trim((string)($cfg['hash_secret'] ?? ''));
    $tmnCode    = trim((string)($cfg['tmn_code'] ?? ''));
    if ($hashSecret === '' || $tmnCode === '') {
        return ['ok' => false, 'message' => 'Chưa cấu hình khóa xác thực VNPAY để kiểm tra chữ ký bằng chứng.'];
    }

    $payloadTmn = trim((string)($decoded['vnp_TmnCode'] ?? ''));
    if ($payloadTmn === '' || !hash_equals($tmnCode, $payloadTmn)) {
        return ['ok' => false, 'message' => 'vnp_TmnCode trong bằng chứng không khớp với cấu hình hệ thống.'];
    }

    $providedHash = strtolower(trim((string)($decoded['vnp_SecureHash'] ?? '')));
    if ($providedHash === '') {
        return ['ok' => false, 'message' => 'Bằng chứng VNPAY thiếu chữ ký xác thực vnp_SecureHash.'];
    }

    $respCode = trim((string)($decoded['vnp_ResponseCode'] ?? ''));
    $vnpMsg   = trim((string)($decoded['vnp_Message'] ?? ''));
    $respTxNo = trim((string)($decoded['vnp_TransactionNo'] ?? ''));
    $txStatus = trim((string)($decoded['vnp_TransactionStatus'] ?? ''));
    $txType   = trim((string)($decoded['vnp_TransactionType'] ?? ''));

    $signFields = [
        (string)($decoded['vnp_ResponseId'] ?? ''),
        (string)($decoded['vnp_Command'] ?? ''),
        $respCode,
        $vnpMsg,
        $payloadTmn,
        (string)($decoded['vnp_TxnRef'] ?? ''),
        (string)($decoded['vnp_Amount'] ?? ''),
        (string)($decoded['vnp_BankCode'] ?? ''),
        (string)($decoded['vnp_PayDate'] ?? ''),
        $respTxNo,
        $txType,
        $txStatus,
        (string)($decoded['vnp_OrderInfo'] ?? ''),
    ];
    $expectedHash = hash_hmac('sha512', implode('|', $signFields), $hashSecret);
    if (!hash_equals($expectedHash, $providedHash)) {
        return ['ok' => false, 'message' => 'Chữ ký vnp_SecureHash trên bằng chứng VNPAY không hợp lệ — từ chối xác nhận hoàn tiền.'];
    }

    if ($respCode !== '00' || $txStatus !== '00') {
        return ['ok' => false, 'message' => 'Phản hồi VNPAY chưa xác nhận hoàn tiền thành công (vnp_ResponseCode=' . $respCode . ', vnp_TransactionStatus=' . $txStatus . ').'];
    }
    if (!in_array($txType, ['02', '03'], true)) {
        return ['ok' => false, 'message' => 'vnp_TransactionType không phải giao dịch hoàn tiền (cần 02 hoặc 03).'];
    }

    $payloadTxnRef = trim((string)($decoded['vnp_TxnRef'] ?? ''));
    if ($origTxnRef === '' || $payloadTxnRef === '' || !hash_equals($origTxnRef, $payloadTxnRef)) {
        return ['ok' => false, 'message' => 'vnp_TxnRef trên bằng chứng VNPAY không khớp giao dịch thanh toán gốc.'];
    }

    $payloadReqId = trim((string)($decoded['vnp_RequestId'] ?? ''));
    if ($oldReqId !== '' && $payloadReqId !== '' && !hash_equals($oldReqId, $payloadReqId)) {
        return ['ok' => false, 'message' => 'vnp_RequestId trên bằng chứng VNPAY không khớp Vnp_Request_Id của yêu cầu hoàn tiền.'];
    }

    $rawAmt = trim((string)($decoded['vnp_Amount'] ?? ''));
    if ($rawAmt === '' || !ctype_digit($rawAmt)) {
        return ['ok' => false, 'message' => 'vnp_Amount trên bằng chứng VNPAY không hợp lệ.'];
    }
    $payloadAmtVnd = round(((float)$rawAmt) / 100, 2);
    if (abs($payloadAmtVnd - $actualAmt) > 0.01) {
        return ['ok' => false, 'message' => 'Số tiền trên bằng chứng VNPAY (' . $payloadAmtVnd . ') không khớp số tiền hoàn thực tế (' . $actualAmt . ').'];
    }

    return [
        'ok'          => true,
        'resp_id'     => trim((string)($decoded['vnp_ResponseId'] ?? '')),
        'trans_no'    => $respTxNo,
        'pay_date'    => trim((string)($decoded['vnp_PayDate'] ?? '')),
        'hash_prefix' => substr($providedHash, 0, 16),
    ];
}

/**
 * [BC95.5] Đối soát yêu cầu hoàn tiền VNPAY đang ở trạng thái chưa rõ kết quả (INIT_API / PENDING_API / RESP_).
 * - Không cho phép tự mở khóa để retry Refund API.
 * - Chỉ xác nhận hoàn tiền thành công khi có bằng chứng VNPAY hợp lệ (Merchant Portal / QueryDR / VNPAY Support).
 * - Khi kết luận VNPAY chưa hoàn, giữ nguyên Vnp_Request_Id lịch sử và chuyển sang quy trình hoàn nội bộ có chứng từ.
 *
 * @param string $outcome 'vnpay_confirmed' | 'vnpay_not_refunded'
 */
function reconcilePendingVnpayRefund(PDO $db, int $processorId, string $processorRole, int $refundId, string $outcome, array $input): array
{
    if ($processorId <= 0 || !in_array($processorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền đối soát hoàn tiền VNPAY.'];
    }
    if ($refundId <= 0 || !in_array($outcome, ['vnpay_confirmed', 'vnpay_not_refunded'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Dữ liệu kết luận đối soát không hợp lệ.'];
    }

    $evidenceSource = trim((string)($input['nguon_bang_chung'] ?? ''));
    $validSources   = ['vnpay_merchant_portal', 'vnpay_querydr', 'vnpay_support_email', 'ke_toan_doi_soat'];
    if (!in_array($evidenceSource, $validSources, true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn nguồn bằng chứng đối soát hợp lệ.'];
    }

    $refCode    = trim((string)($input['ma_tham_chieu_doi_soat'] ?? ''));
    $reconcileAt= trim((string)($input['thoi_gian_doi_soat'] ?? ''));
    $note       = trim((string)($input['ghi_chu_doi_soat'] ?? ''));
    if (mb_strlen($refCode, 'UTF-8') < 4 || $reconcileAt === '' || mb_strlen($note, 'UTF-8') < 4) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Bắt buộc nhập đủ Mã tham chiếu (>=4 ký tự), Thời gian đối soát và Ghi chú bằng chứng (>=4 ký tự).'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // [BC173 / VNP-BC173-02] Thứ tự khóa chuẩn toàn hệ thống: DATPHONG -> HOANTIEN
        // (khắc phục AB-BA deadlock với processRefundDecision(), vnpay-functions.php và executeBookingCancellation())
        $stFind = $db->prepare('SELECT Ma_Dat_Phong FROM HOANTIEN WHERE Ma_Hoan_Tien = :id LIMIT 1');
        $stFind->execute([':id' => $refundId]);
        $bookingId = (int)$stFind->fetchColumn();
        if ($bookingId <= 0) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
        }

        $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $stDp->execute([':id' => $bookingId]);
        $dp = $stDp->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng liên quan.'];
        }

        $st = $db->prepare('SELECT * FROM HOANTIEN WHERE Ma_Hoan_Tien = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $refundId]);
        $ht = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ht) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy yêu cầu hoàn tiền.'];
        }
        if ((int)$ht['Ma_Dat_Phong'] !== $bookingId) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Dữ liệu liên kết đơn đặt phòng của yêu cầu hoàn tiền đã thay đổi.'];
        }
        if ((string)$ht['Trang_Thai'] === 'da_hoan_tien') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Yêu cầu hoàn tiền đã hoàn tất trước đó (chống hoàn trùng).'];
        }
        if (!in_array((string)$ht['Trang_Thai'], ['cho_xu_ly', 'da_chap_thuan'], true)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Yêu cầu không ở trạng thái chờ xử lý để đối soát.'];
        }

        $curRef = trim((string)($ht['Ma_Tham_Chieu_Hoan_Tien'] ?? ''));
        $isPendingReconcile = (
            strpos($curRef, 'INIT_API:') === 0
            || strpos($curRef, 'PENDING_API:') === 0
            || strpos($curRef, 'RESP_') === 0
        );
        if (!$isPendingReconcile) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Yêu cầu không ở trạng thái chờ đối soát VNPAY (INIT_API / PENDING_API / RESP_).'];
        }

        $elig = getRefundEligibilityForBooking($db, $dp);
        $oldReqId = trim((string)($ht['Vnp_Request_Id'] ?? ''));

        $stOrigPay = $db->prepare("
            SELECT Ma_Giao_Dich, So_Tien, Trang_Thai
            FROM THANHTOAN
            WHERE Ma_Dat_Phong = :dp AND Cong_Thanh_Toan = 'vnpay' AND Trang_Thai = 'thanh_cong'
            ORDER BY Ma_Thanh_Toan DESC
            LIMIT 1
        ");
        $stOrigPay->execute([':dp' => $bookingId]);
        $origPay = $stOrigPay->fetch(PDO::FETCH_ASSOC) ?: [];
        $origTxnRef = trim((string)($origPay['Ma_Giao_Dich'] ?? ''));

        $rawPayload = trim((string)($input['evidence_payload'] ?? ''));

        $auditLog = sprintf(
            '[DOI_SOAT_VNPAY][%s][By:#%d(%s)][Nguon:%s][Ref:%s][ThoiGian:%s] %s | ReqId=%s | Txn=%s',
            $outcome,
            $processorId,
            $processorRole,
            $evidenceSource,
            $refCode,
            $reconcileAt,
            $note,
            $oldReqId !== '' ? $oldReqId : 'N/A',
            $origTxnRef !== '' ? $origTxnRef : 'N/A'
        );

        $verifyMetaRef = null;
        if ($outcome === 'vnpay_confirmed') {
            if (!in_array($evidenceSource, ['vnpay_merchant_portal', 'vnpay_querydr', 'vnpay_support_email'], true)) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Chỉ được xác nhận VNPAY đã hoàn khi có bằng chứng xác thực từ VNPAY.'];
            }
            $rawActualAmt = trim((string)($input['so_tien_thuc_te'] ?? ''));
            $actualAmt    = $rawActualAmt !== '' ? round((float)$rawActualAmt, 2) : round((float)$ht['So_Tien_De_Nghi'], 2);
            if ($actualAmt <= 0 || $actualAmt > $elig['max_refundable'] + 0.01) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => 'Số tiền đối soát vượt quá số dư có thể hoàn (' . $elig['max_refundable'] . ').'];
            }

            $vnpCfgOverride = isset($input['_vnpay_config']) && is_array($input['_vnpay_config']) ? $input['_vnpay_config'] : null;
            $verify = verifyVnpayRefundEvidencePayload($rawPayload, $origTxnRef, $oldReqId, $actualAmt, $vnpCfgOverride);
            if (empty($verify['ok'])) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 400, 'message' => $verify['message']];
            }

            $verifyMetaRef = mb_substr(
                sprintf('VNP_SIG_OK:%s:%s:%s', $verify['resp_id'] ?: 'NA', $verify['trans_no'] ?: 'NA', $verify['hash_prefix']),
                0,
                100,
                'UTF-8'
            );

            $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai = 'da_hoan_tien',
                    Kenh_Hoan_Tien = 'vnpay_da_xac_nhan',
                    So_Tien_Hoan_Thuc_Te = :amt,
                    Ma_Tham_Chieu_Hoan_Tien = :ref,
                    Ma_Nguoi_Xu_Ly = :pid,
                    Ly_Do_Xu_Ly = :audit,
                    Trang_Thai_Xac_Minh_Du_Lieu = 'da_xac_minh_vnpay',
                    Ma_Tham_Chieu_Xac_Minh = :vref,
                    Ngay_Xac_Minh_Du_Lieu = NOW(),
                    Nguoi_Xac_Minh_Du_Lieu = :vuid,
                    Ngay_Xu_Ly = NOW(),
                    Ngay_Hoan_Thanh = NOW()
                WHERE Ma_Hoan_Tien = :rid
            ")->execute([
                ':amt'   => $actualAmt,
                ':ref'   => mb_substr($refCode, 0, 120, 'UTF-8'),
                ':pid'   => $processorId,
                ':audit' => mb_substr($auditLog, 0, 500, 'UTF-8'),
                ':vref'  => $verifyMetaRef,
                ':vuid'  => $processorId,
                ':rid'   => $refundId,
            ]);

            syncBookingPaymentStatusAfterAmountChange($db, $bookingId, (float)$dp['Tong_Tien'], (string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), (string)($dp['Trang_Thai_Dat_Phong'] ?? ''));
            require_once __DIR__ . '/commission-functions.php';
            if (function_exists('syncBookingCommissionSnapshot')) {
                syncBookingCommissionSnapshot($db, $bookingId);
            }
            $msg = "Đã đối soát xác nhận VNPAY đã hoàn tiền thành công cho yêu cầu #{$refundId} (Mã VNPAY: {$refCode}, giữ nguyên lịch sử RequestId).";
        } else {
            // Kết luận VNPAY chưa hoàn: giữ nguyên Vnp_Request_Id lịch sử, khóa retry Refund API (UNPAID_VERIFIED), chuyển sang quy trình hoàn nội bộ có chứng từ
            $verifiedLockRef = 'UNPAID_VERIFIED:' . ($oldReqId !== '' ? $oldReqId : ('RF' . $refundId));
            $db->prepare("
                UPDATE HOANTIEN
                SET Trang_Thai = 'da_chap_thuan',
                    Kenh_Hoan_Tien = 'hoan_noi_bo',
                    Ma_Tham_Chieu_Hoan_Tien = :lock_ref,
                    Ma_Nguoi_Xu_Ly = :pid,
                    Ly_Do_Xu_Ly = :audit,
                    Ngay_Xu_Ly = NOW()
                WHERE Ma_Hoan_Tien = :rid
            ")->execute([
                ':lock_ref' => mb_substr($verifiedLockRef, 0, 120, 'UTF-8'),
                ':pid'      => $processorId,
                ':audit'    => mb_substr($auditLog, 0, 500, 'UTF-8'),
                ':rid'      => $refundId,
            ]);
            $msg = "Đã đối soát kết luận VNPAY chưa hoàn cho yêu cầu #{$refundId}. Đã giữ nguyên Vnp_Request_Id lịch sử và chuyển sang quy trình hoàn nội bộ có chứng từ.";
        }

        $reconcileLogDir = dirname(__DIR__, 2) . '/storage_secure_config';
        if (is_dir($reconcileLogDir)) {
            @file_put_contents($reconcileLogDir . '/vnpay_refund_reconcile.log', json_encode([
                'ts'           => date('c'),
                'refund_id'    => $refundId,
                'booking_id'   => $bookingId,
                'outcome'      => $outcome,
                'actor_id'     => $processorId,
                'actor_role'   => $processorRole,
                'source'       => $evidenceSource,
                'ref_code'     => $refCode,
                'request_id'   => $oldReqId,
                'orig_txn_ref' => $origTxnRef,
                'verify_ref'   => $verifyMetaRef,
            ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
        }

        if ($startedTx) {
            $db->commit();
        }
        try {
            if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                require_once __DIR__ . '/mail-functions.php';
            }
            if (function_exists('sendBookingConfirmationEmail')) {
                sendBookingConfirmationEmail($db, $bookingId, 'refund_updated', 'refund_' . $refundId . '_' . $outcome);
            }
        } catch (Throwable $mailErr) {}
        return ['success' => true, 'http_status' => 200, 'message' => $msg];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi đối soát yêu cầu hoàn tiền.'];
    }
}
