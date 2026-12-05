<?php
/**
 * [BC83.6] Endpoint xem/tải tài liệu đối tác có kiểm soát phân quyền (RBAC) & kiểm tra toàn vẹn SHA-256.
 * Tài liệu trong storage_secure_partner_docs bị chặn truy cập HTTP trực tiếp (.htaccess).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';

if (!isLoggedIn()) {
    http_response_code(403);
    exit('403 Forbidden: Vui lòng đăng nhập.');
}

$userId   = (int)currentUserId();
$userRole = strtolower(trim((string)currentUserRole()));
$allowedRoles = ['admin', 'super_admin', 'operator', 'nhan_vien', 'hotel_admin'];
if (!in_array($userRole, $allowedRoles, true)) {
    http_response_code(403);
    exit('403 Forbidden: Tài khoản không có quyền truy cập kho tài liệu đối tác.');
}

$docId = (int)($_GET['id'] ?? 0);
$reqId = (int)($_GET['req_id'] ?? 0);
if ($docId <= 0 && $reqId <= 0) {
    http_response_code(400);
    exit('400 Bad Request: Thiếu mã tài liệu.');
}

$db = (new Database())->getConnection();
if ($reqId > 0) {
    if (!in_array($userRole, ['admin', 'super_admin', 'operator', 'nhan_vien'], true)) {
        http_response_code(403);
        exit('403 Forbidden: Chỉ Admin / Vận hành mới được xem tài liệu hồ sơ đăng ký hợp tác.');
    }
    $st = $db->prepare("
        SELECT Ma_Yeu_Cau, Tai_Lieu_Ten_Goc AS Ten_File_Goc, Tai_Lieu_Dinh_Kem AS Duong_Dan_Bao_Mat,
               Tai_Lieu_Mime AS Mime_Type, Tai_Lieu_Sha256 AS Sha256_Hash
        FROM   YEU_CAU_HOP_TAC
        WHERE  Ma_Yeu_Cau = :rid AND COALESCE(Tai_Lieu_Dinh_Kem, '') <> ''
        LIMIT  1
    ");
    $st->execute([':rid' => $reqId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) {
        http_response_code(404);
        exit('404 Not Found: Không tìm thấy tài liệu đính kèm của hồ sơ.');
    }
} else {
    $st = $db->prepare("
        SELECT Ma_Tai_Lieu, Ma_Doi_Tac, Ma_Khach_San, Ten_File_Goc, Duong_Dan_Bao_Mat,
               Mime_Type, Kich_Thuoc_Bytes, Sha256_Hash, Trang_Thai_Tai_Lieu
        FROM   TAI_LIEU_DOITAC
        WHERE  Ma_Tai_Lieu = :id AND Trang_Thai_Tai_Lieu = 'active'
        LIMIT  1
    ");
    $st->execute([':id' => $docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) {
        http_response_code(404);
        exit('404 Not Found: Không tìm thấy tài liệu.');
    }

    if ($userRole === 'hotel_admin') {
        $perm = userCanManageHotel($db, $userId, $userRole, (int)$doc['Ma_Khach_San']);
        if (empty($perm['allowed'])) {
            http_response_code(403);
            exit('403 Forbidden: Bạn chỉ được xem tài liệu của khách sạn thuộc quyền quản lý.');
        }
    }
}

$safeFileName = basename((string)$doc['Duong_Dan_Bao_Mat']);
$fullPath = getSecurePartnerDocsDirectory() . '/' . $safeFileName;
if (!is_file($fullPath) || !is_readable($fullPath)) {
    http_response_code(404);
    exit('404 Not Found: File vật lý không tồn tại trong kho bảo mật.');
}

$actualHash = hash_file('sha256', $fullPath);
if ($actualHash === false || !hash_equals((string)$doc['Sha256_Hash'], $actualHash)) {
    http_response_code(409);
    exit('409 Conflict: Kiểm tra toàn vẹn SHA-256 thất bại.');
}

$mime = (string)($doc['Mime_Type'] ?: 'application/octet-stream');
$allowedMimes = ['application/pdf', 'image/png', 'image/jpeg'];
if (!in_array($mime, $allowedMimes, true)) {
    $mime = 'application/octet-stream';
}

$disposition = (!empty($_GET['download'])) ? 'attachment' : 'inline';
$dlName = preg_replace('/[^\p{L}\p{N}._\-]/u', '_', (string)$doc['Ten_File_Goc']) ?: $safeFileName;

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: ' . $disposition . '; filename="' . $dlName . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
readfile($fullPath);
exit;
