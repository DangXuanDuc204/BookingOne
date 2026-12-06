<?php
/**
 * [BC84.1] Nghiệp vụ tiếp nhận đăng ký hợp tác đối tác khách sạn thật,
 * thẩm định hồ sơ, phản hồi bổ sung và cấp quyền hotel_admin khi Admin phê duyệt.
 *
 * Nguyên tắc bảo toàn & an toàn:
 * - Không tự tạo tài khoản hotel_admin hay bản ghi KHACHSAN khi mới gửi form đăng ký.
 * - Không tự xác nhận người đăng ký là chủ khách sạn khi chưa có Admin thẩm định.
 * - Không tự bật Duoc_Phep_Nhan_Booking=1 hay chuyển reference -> active khi chưa đủ hợp đồng, giá & tồn thật.
 */

require_once __DIR__ . '/hotel-management-functions.php';

/**
 * Danh sách nhãn trạng thái yêu cầu hợp tác đối tác.
 */
function getPartnerApplicationStatusMeta(string $status): array
{
    $map = [
        'moi_tiep_nhan' => ['label' => 'Mới tiếp nhận', 'bg' => '#e0f2fe', 'fg' => '#0369a1'],
        'dang_xac_minh' => ['label' => 'Đang xác minh', 'bg' => '#fef3c7', 'fg' => '#92400e'],
        'can_bo_sung'   => ['label' => 'Cần bổ sung hồ sơ', 'bg' => '#ffedd5', 'fg' => '#c2410c'],
        'da_duyet'      => ['label' => 'Đã duyệt cấp quyền', 'bg' => '#dcfce7', 'fg' => '#166534'],
        'tu_choi'       => ['label' => 'Từ chối', 'bg' => '#fee2e2', 'fg' => '#991b1b'],
    ];
    return $map[$status] ?? ['label' => $status, 'bg' => '#f1f5f9', 'fg' => '#475569'];
}

/**
 * Kiểm tra & lưu tài liệu đính kèm khi đối tác gửi yêu cầu hợp tác (PDF/PNG/JPG).
 */
function validateAndStorePartnerApplicationDoc(array $fileData, string $hoSoCode): array
{
    $origName   = basename(str_replace('\\', '/', trim((string)($fileData['name'] ?? ''))));
    $origName   = preg_replace('/[^\p{L}\p{N}\s._\-]/u', '_', $origName) ?? '';
    $tmpPath    = (string)($fileData['tmp_name'] ?? '');
    $rawContent = $fileData['raw_content'] ?? null;

    if ($origName === '') {
        return ['success' => false, 'message' => 'Tên file tài liệu không được để trống.'];
    }
    if (preg_match('/\.(php\d*|phtml|phar|exe|bat|cmd|sh|js|html?|svg)$/i', $origName)) {
        return ['success' => false, 'message' => 'Từ chối file có phần mở rộng nguy hiểm hoặc không phải tài liệu hợp tác.'];
    }

    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
    if (!isset($allowedExts[$ext])) {
        return ['success' => false, 'message' => 'Tài liệu chỉ chấp nhận định dạng PDF, PNG hoặc JPG.'];
    }

    if ($rawContent !== null && is_string($rawContent)) {
        $bytes = $rawContent;
    } elseif ($tmpPath !== '' && is_file($tmpPath) && is_readable($tmpPath)) {
        $bytes = (string)file_get_contents($tmpPath);
    } else {
        return ['success' => false, 'message' => 'Không đọc được nội dung file tài liệu tải lên.'];
    }

    $size = strlen($bytes);
    if ($size < 32 || $size > 10 * 1024 * 1024) {
        return ['success' => false, 'message' => 'Kích thước tài liệu phải từ 32 bytes đến tối đa 10 MB.'];
    }
    if (preg_match('/<\?php|<\?=|<script\b/i', substr($bytes, 0, 4096))) {
        return ['success' => false, 'message' => 'Phát hiện mã thực thi/script không hợp lệ trong tài liệu.'];
    }

    $magicOk = false;
    if ($ext === 'pdf') {
        $magicOk = (strncmp($bytes, '%PDF-', 5) === 0);
    } elseif ($ext === 'png') {
        $magicOk = (strncmp($bytes, "\x89PNG\r\n\x1a\n", 8) === 0);
    } elseif ($ext === 'jpg' || $ext === 'jpeg') {
        $magicOk = (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0);
    }
    if (!$magicOk) {
        return ['success' => false, 'message' => 'Nội dung file (magic bytes) không khớp với định dạng ' . strtoupper($ext) . '.'];
    }

    $detectedMime = $allowedExts[$ext];
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $realMime = (string)@finfo_buffer($finfo, $bytes);
            @finfo_close($finfo);
            if ($realMime !== '' && $realMime !== $allowedExts[$ext]) {
                return ['success' => false, 'message' => "MIME thực tế ({$realMime}) không khớp với loại tài liệu cho phép."];
            }
            if ($realMime !== '') {
                $detectedMime = $realMime;
            }
        }
    }

    $sha256    = hash('sha256', $bytes);
    $secureDir = getSecurePartnerDocsDirectory();
    $safeName  = sprintf('app_%s_%s.%s', preg_replace('/[^a-zA-Z0-9_\-]/', '', $hoSoCode), substr($sha256, 0, 12), $ext);
    if (file_put_contents($secureDir . '/' . $safeName, $bytes) === false) {
        return ['success' => false, 'message' => 'Không thể lưu tài liệu vào kho bảo mật.'];
    }

    return [
        'success'     => true,
        'stored_file' => $safeName,
        'orig_name'   => mb_substr($origName, 0, 255, 'UTF-8'),
        'mime_type'   => $detectedMime,
        'size'        => $size,
        'sha256'      => $sha256,
    ];
}

/**
 * Tiếp nhận hồ sơ đăng ký hợp tác từ trang hop-tac.php vào YEU_CAU_HOP_TAC.
 * Không tự cấp quyền hotel_admin và không tự thêm vào bảng KHACHSAN.
 */
function submitPartnerOnboardingApplication(PDO $db, array $input, array $files = [], string $clientIp = ''): array
{
    // 1. Chống spam honeypot
    if (trim((string)($input['website_url'] ?? '')) !== '') {
        return ['success' => false, 'errors' => ['Yêu cầu không hợp lệ (nghi ngờ spam tự động).'], 'reason' => 'honeypot_triggered'];
    }

    $loaiDangKy = trim((string)($input['loai_dang_ky'] ?? 'co_so_moi'));
    if (!in_array($loaiDangKy, ['khach_san_hien_co', 'co_so_moi'], true)) {
        $loaiDangKy = 'co_so_moi';
    }
    $existingHotelId = (int)($input['ma_khach_san_lien_ket'] ?? 0);

    $name          = trim((string)($input['partner_name'] ?? ''));
    $chucVu        = trim((string)($input['chuc_vu_dai_dien'] ?? ''));
    $email         = strtolower(trim((string)($input['partner_email'] ?? '')));
    $phone         = trim((string)($input['partner_phone'] ?? ''));
    $hotelName     = trim((string)($input['hotel_name'] ?? ''));
    $tenPhapNhan   = trim((string)($input['ten_phap_nhan'] ?? ''));
    $maSoThue      = trim((string)($input['ma_so_thue'] ?? ''));
    $cityInput     = trim((string)($input['city'] ?? ''));
    $address       = trim((string)($input['address'] ?? ''));
    $numRooms      = max(0, (int)($input['num_rooms'] ?? 0));
    $deNghiHopTac  = trim((string)($input['de_nghi_hop_tac'] ?? ($input['note'] ?? '')));
    $chinhSachTT   = trim((string)($input['chinh_sach_thanh_toan_de_xuat'] ?? 'pay_at_hotel'));
    if (!in_array($chinhSachTT, ['pay_at_hotel', 'pay_after_confirm', 'deposit_30', 'full_prepay'], true)) {
        $chinhSachTT = 'pay_at_hotel';
    }

    $rawViDo         = isset($input['vi_do']) ? trim((string)$input['vi_do']) : '';
    $rawKinhDo       = isset($input['kinh_do']) ? trim((string)$input['kinh_do']) : '';
    $confirmLocation = !empty($input['confirm_location']) ? 1 : 0;
    $locationSource  = trim((string)($input['location_source'] ?? 'manual'));

    $errors = [];
    if ($name === '') {
        $errors[] = 'Vui lòng nhập họ và tên người đại diện.';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Email liên hệ không hợp lệ.';
    }
    if ($phone === '' || !preg_match('/^[0-9+\s().\-]{8,20}$/', $phone)) {
        $errors[] = 'Số điện thoại liên hệ không hợp lệ (8–20 ký tự số).';
    }
    if ($tenPhapNhan === '') {
        $errors[] = 'Vui lòng nhập Tên pháp nhân / Doanh nghiệp / Hộ kinh doanh.';
    }
    if ($deNghiHopTac === '' || mb_strlen($deNghiHopTac, 'UTF-8') < 10) {
        $errors[] = 'Vui lòng nêu rõ đề nghị hợp tác (tối thiểu 10 ký tự).';
    }

    $linkedHotel = null;
    if ($loaiDangKy === 'khach_san_hien_co') {
        if ($existingHotelId <= 0) {
            $errors[] = 'Vui lòng chọn khách sạn hiện có trên BookingOne để liên kết.';
        } else {
            $stH = $db->prepare("
                SELECT Ma_Khach_San, Ten_Khach_San, Ma_Tinh_Thanh, Dia_Chi, Vi_Do, Kinh_Do
                FROM   KHACHSAN
                WHERE  Ma_Khach_San = :hid AND COALESCE(An_Danh_Muc_Chinh, 0) = 0
                LIMIT  1
            ");
            $stH->execute([':hid' => $existingHotelId]);
            $linkedHotel = $stH->fetch(PDO::FETCH_ASSOC);
            if (!$linkedHotel) {
                $errors[] = 'Không tìm thấy khách sạn công khai đã chọn trên hệ thống.';
            } else {
                if ($hotelName === '') {
                    $hotelName = (string)$linkedHotel['Ten_Khach_San'];
                }
                if ($address === '') {
                    $address = (string)$linkedHotel['Dia_Chi'];
                }
            }
        }
    } else {
        if ($hotelName === '') {
            $errors[] = 'Vui lòng nhập tên khách sạn / cơ sở lưu trú.';
        }
        if ($cityInput === '') {
            $errors[] = 'Vui lòng chọn tỉnh/thành phố.';
        }
        if ($address === '') {
            $errors[] = 'Vui lòng nhập địa chỉ khách sạn.';
        }
    }

    // Xác định Tỉnh/Thành
    $maTinhThanh = $linkedHotel ? (int)$linkedHotel['Ma_Tinh_Thanh'] : 0;
    $cityName    = '';
    if ($maTinhThanh > 0) {
        $stT = $db->prepare("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh FROM TINH_THANH WHERE Ma_Tinh_Thanh = ? LIMIT 1");
        $stT->execute([$maTinhThanh]);
        $tRow = $stT->fetch(PDO::FETCH_ASSOC);
        $cityName = (string)($tRow['Ten_Tinh_Thanh'] ?? '');
    } elseif ($cityInput !== '') {
        $allTinh  = $db->query("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh FROM TINH_THANH WHERE Trang_Thai = 'active' ORDER BY Ma_Tinh_Thanh")->fetchAll(PDO::FETCH_ASSOC);
        $cityNorm = _makeSlugKS($cityInput);
        foreach ($allTinh as $t) {
            if (is_numeric($cityInput) && (int)$cityInput === (int)$t['Ma_Tinh_Thanh']) {
                $maTinhThanh = (int)$t['Ma_Tinh_Thanh'];
                $cityName    = (string)$t['Ten_Tinh_Thanh'];
                break;
            }
            $tSlug = _makeSlugKS($t['Ten_Tinh_Thanh']);
            if ($cityNorm === $tSlug || strpos($tSlug, $cityNorm) !== false || strpos($cityNorm, $tSlug) !== false) {
                $maTinhThanh = (int)$t['Ma_Tinh_Thanh'];
                $cityName    = (string)$t['Ten_Tinh_Thanh'];
                break;
            }
        }
        if ($maTinhThanh <= 0) {
            $errors[] = 'Tỉnh/Thành phố "' . $cityInput . '" không có trong danh mục hỗ trợ.';
        }
    }

    // Kiểm tra tọa độ nếu có nhập
    $viDoToSave   = $linkedHotel && $rawViDo === '' ? $linkedHotel['Vi_Do'] : null;
    $kinhDoToSave = $linkedHotel && $rawKinhDo === '' ? $linkedHotel['Kinh_Do'] : null;
    if ($rawViDo !== '' || $rawKinhDo !== '') {
        $coordCheck = validateHotelCoordinates($rawViDo !== '' ? $rawViDo : null, $rawKinhDo !== '' ? $rawKinhDo : null);
        if (!$coordCheck['valid']) {
            $errors[] = $coordCheck['message'];
        } elseif (!$coordCheck['is_null'] && $cityName !== '') {
            $addrVerify = verifyHotelAddressAndCoordinates($address, $cityName, $coordCheck['vi_do'], $coordCheck['kinh_do']);
            if (!$addrVerify['region_matched']) {
                $errors[] = $addrVerify['message'];
            } else {
                $viDoToSave   = (string)$coordCheck['vi_do'];
                $kinhDoToSave = (string)$coordCheck['kinh_do'];
            }
        }
    }

    // Chống spam theo IP/Email (tối đa 3 hồ sơ trong 10 phút) & chống đăng ký trùng hồ sơ đang mở
    if (empty($errors)) {
        $stRate = $db->prepare("
            SELECT COUNT(*) FROM YEU_CAU_HOP_TAC
            WHERE  (Email = :email OR (:ip1 <> '' AND Ip_Gui = :ip2))
              AND  Ngay_Tao >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $stRate->execute([':email' => $email, ':ip1' => $clientIp, ':ip2' => $clientIp]);
        if ((int)$stRate->fetchColumn() >= 3) {
            $errors[] = 'Bạn đã gửi nhiều yêu cầu liên tiếp trong thời gian ngắn. Vui lòng thử lại sau 10 phút.';
        }

        $stDup = $db->prepare("
            SELECT Ma_Ho_So FROM YEU_CAU_HOP_TAC
            WHERE  Email = :email
              AND  Trang_Thai IN ('moi_tiep_nhan', 'dang_xac_minh', 'can_bo_sung')
              AND  (
                    (:hid > 0 AND Ma_Khach_San_Lien_Ket = :hid2)
                    OR LOWER(Ten_Khach_San) = LOWER(:hname)
                   )
            LIMIT 1
        ");
        $stDup->execute([
            ':email' => $email,
            ':hid'   => $existingHotelId,
            ':hid2'  => $existingHotelId,
            ':hname' => $hotelName,
        ]);
        $dupCode = $stDup->fetchColumn();
        if ($dupCode) {
            $errors[] = "Email này đã có hồ sơ hợp tác ({$dupCode}) đang được xử lý cho khách sạn này. Không thể gửi trùng.";
        }
    }

    if (!empty($errors)) {
        return ['success' => false, 'errors' => $errors, 'reason' => 'validation_failed'];
    }

    $maHoSo = 'HT' . date('YmdHis') . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    $docInfo = null;
    $uploadedDoc = $files['partner_proof_doc'] ?? null;
    if (is_array($uploadedDoc) && (!empty($uploadedDoc['name']) || !empty($uploadedDoc['raw_content']))) {
        if (isset($uploadedDoc['error']) && (int)$uploadedDoc['error'] !== UPLOAD_ERR_OK && (int)$uploadedDoc['error'] !== UPLOAD_ERR_NO_FILE) {
            return ['success' => false, 'errors' => ['Lỗi tải lên file tài liệu (mã lỗi ' . (int)$uploadedDoc['error'] . ').']];
        }
        if (!isset($uploadedDoc['error']) || (int)$uploadedDoc['error'] === UPLOAD_ERR_OK) {
            $docRes = validateAndStorePartnerApplicationDoc($uploadedDoc, $maHoSo);
            if (empty($docRes['success'])) {
                return ['success' => false, 'errors' => [$docRes['message'] ?? 'Tài liệu đính kèm không hợp lệ.']];
            }
            $docInfo = $docRes;
        }
    }

    $submitterUserId = (function_exists('currentUserId') && currentUserId() > 0)
        ? currentUserId()
        : (isset($_SESSION['UserId']) && (int)$_SESSION['UserId'] > 0
            ? (int)$_SESSION['UserId']
            : (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0 ? (int)$_SESSION['user_id'] : null));

    $ins = $db->prepare("
        INSERT INTO YEU_CAU_HOP_TAC (
            Ma_Ho_So, Loai_Dang_Ky, Ma_Khach_San_Lien_Ket, Ma_Nguoi_Dung_Gui,
            Ten_Nguoi_Dai_Dien, Chuc_Vu_Dai_Dien, Email, So_Dien_Thoai,
            Ten_Khach_San, Ten_Phap_Nhan, Ma_So_Thue, Ma_Tinh_Thanh, Dia_Chi,
            So_Phong_Du_Kien, Vi_Do, Kinh_Do, Xac_Nhan_Vi_Tri, Nguon_Vi_Tri,
            De_Nghi_Hop_Tac, Chinh_Sach_Thanh_Toan_De_Xuat,
            Tai_Lieu_Dinh_Kem, Tai_Lieu_Ten_Goc, Tai_Lieu_Mime, Tai_Lieu_Size, Tai_Lieu_Sha256,
            Trang_Thai, Ip_Gui
        ) VALUES (
            :mhs, :loai, :hid, :uid,
            :rep, :chucvu, :email, :phone,
            :hname, :phapnhan, :mst, :tid, :addr,
            :rooms, :lat, :lng, :xnvtri, :nguon_vtri,
            :denghi, :cstt,
            :doc_file, :doc_orig, :doc_mime, :doc_size, :doc_sha,
            'moi_tiep_nhan', :ip
        )
    ");
    $ins->execute([
        ':mhs'        => $maHoSo,
        ':loai'       => $loaiDangKy,
        ':hid'        => $existingHotelId > 0 ? $existingHotelId : null,
        ':uid'        => $submitterUserId,
        ':rep'        => $name,
        ':chucvu'     => $chucVu !== '' ? $chucVu : null,
        ':email'      => $email,
        ':phone'      => $phone,
        ':hname'      => $hotelName,
        ':phapnhan'   => $tenPhapNhan,
        ':mst'        => $maSoThue !== '' ? $maSoThue : null,
        ':tid'        => $maTinhThanh,
        ':addr'       => $address,
        ':rooms'      => $numRooms,
        ':lat'        => $viDoToSave,
        ':lng'        => $kinhDoToSave,
        ':xnvtri'     => $confirmLocation,
        ':nguon_vtri' => mb_substr($locationSource, 0, 50),
        ':denghi'     => $deNghiHopTac,
        ':cstt'       => $chinhSachTT,
        ':doc_file'   => $docInfo ? $docInfo['stored_file'] : null,
        ':doc_orig'   => $docInfo ? $docInfo['orig_name'] : null,
        ':doc_mime'   => $docInfo ? $docInfo['mime_type'] : null,
        ':doc_size'   => $docInfo ? (int)$docInfo['size'] : 0,
        ':doc_sha'    => $docInfo ? $docInfo['sha256'] : null,
        ':ip'         => $clientIp !== '' ? mb_substr($clientIp, 0, 45) : null,
    ]);
    $reqId = (int)$db->lastInsertId();

    $db->prepare("
        INSERT INTO LICH_SU_YEU_CAU_HOP_TAC (Ma_Yeu_Cau, Trang_Thai_Truoc, Trang_Thai_Sau, Hanh_Dong, Noi_Dung, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien)
        VALUES (?, NULL, 'moi_tiep_nhan', 'submit_application', ?, ?, ?)
    ")->execute([
        $reqId,
        "Tiếp nhận hồ sơ {$maHoSo} ({$loaiDangKy}) cho {$hotelName} - Pháp nhân: {$tenPhapNhan}.",
        $submitterUserId,
        $submitterUserId ? 'registered_user' : 'guest_applicant',
    ]);

    return [
        'success'         => true,
        'request_id'      => $reqId,
        'ma_ho_so'        => $maHoSo,
        'loai_dang_ky'    => $loaiDangKy,
        'hotel_name'      => $hotelName,
        'ten_phap_nhan'   => $tenPhapNhan,
        'city_name'       => $cityName,
        'address'         => $address,
        'vi_do'           => $viDoToSave,
        'kinh_do'         => $kinhDoToSave,
        'has_doc'         => $docInfo !== null,
        'status'          => 'moi_tiep_nhan',
    ];
}

/**
 * Lấy danh sách yêu cầu hợp tác cho Admin / Operator.
 */
function getPartnerApplicationsList(PDO $db, string $statusFilter = ''): array
{
    $where  = '';
    $params = [];
    if ($statusFilter !== '' && in_array($statusFilter, ['moi_tiep_nhan', 'dang_xac_minh', 'can_bo_sung', 'da_duyet', 'tu_choi'], true)) {
        $where = 'WHERE yc.Trang_Thai = :st';
        $params[':st'] = $statusFilter;
    }
    $st = $db->prepare("
        SELECT yc.*, tt.Ten_Tinh_Thanh,
               ks.Ten_Khach_San AS Ten_KS_Lien_Ket, ks.Trang_Thai AS KS_Trang_Thai,
               u.Ho_Ten AS Ten_Nguoi_Xu_Ly
        FROM   YEU_CAU_HOP_TAC yc
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = yc.Ma_Tinh_Thanh
        LEFT JOIN KHACHSAN ks   ON ks.Ma_Khach_San = yc.Ma_Khach_San_Lien_Ket
        LEFT JOIN NGUOIDUNG u   ON u.Ma_Nguoi_Dung = yc.Nguoi_Xu_Ly
        {$where}
        ORDER  BY yc.Ma_Yeu_Cau DESC
    ");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Lấy lịch sử xử lý yêu cầu hợp tác.
 */
function getPartnerApplicationHistory(PDO $db, int $reqId = 0, int $limit = 25): array
{
    $limit = max(1, min(100, $limit));
    $where = $reqId > 0 ? 'WHERE ls.Ma_Yeu_Cau = ' . $reqId : '';
    return $db->query("
        SELECT ls.*, yc.Ma_Ho_So, yc.Ten_Khach_San, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM   LICH_SU_YEU_CAU_HOP_TAC ls
        JOIN   YEU_CAU_HOP_TAC yc ON yc.Ma_Yeu_Cau = ls.Ma_Yeu_Cau
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = ls.Nguoi_Thuc_Hien
        {$where}
        ORDER  BY ls.Ma_Lich_Su DESC
        LIMIT  {$limit}
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Admin / Operator xử lý hồ sơ yêu cầu hợp tác.
 * Chỉ admin / super_admin mới được duyệt cấp quyền đối tác (da_duyet) hoặc từ chối (tu_choi).
 * Khi duyệt: tạo/gắn tài khoản hotel_admin + DOITAC (Duoc_Phep_Nhan_Booking=0) + liên kết KHACHSAN (giữ reference hoặc pending),
 * không tự mở bán LIVE nếu chưa có hợp đồng + giá + tồn phòng thật được thẩm định.
 */
function processPartnerApplication(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $reqId,
    string $targetStatus,
    string $feedback = '',
    bool $isTestApplication = false
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator', 'nhan_vien'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền xử lý hồ sơ hợp tác.'];
    }
    $validStatuses = ['dang_xac_minh', 'can_bo_sung', 'da_duyet', 'tu_choi'];
    if (!in_array($targetStatus, $validStatuses, true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái xử lý không hợp lệ.'];
    }
    if (in_array($targetStatus, ['da_duyet', 'tu_choi'], true) && !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Admin / Super Admin mới có quyền Duyệt cấp quyền hoặc Từ chối hồ sơ đối tác.'];
    }
    if (in_array($targetStatus, ['can_bo_sung', 'tu_choi'], true) && mb_strlen(trim($feedback), 'UTF-8') < 5) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập nội dung phản hồi / lý do (tối thiểu 5 ký tự).'];
    }

    $st = $db->prepare("SELECT * FROM YEU_CAU_HOP_TAC WHERE Ma_Yeu_Cau = :id LIMIT 1");
    $st->execute([':id' => $reqId]);
    $req = $st->fetch(PDO::FETCH_ASSOC);
    if (!$req) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hồ sơ yêu cầu hợp tác.'];
    }
    if ($req['Trang_Thai'] === 'da_duyet' && $targetStatus === 'da_duyet') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Hồ sơ này đã được duyệt cấp quyền đối tác trước đó.'];
    }

    $prevStatus       = (string)$req['Trang_Thai'];
    $createdPartner   = $req['Ma_Doi_Tac_Tao'] ? (int)$req['Ma_Doi_Tac_Tao'] : null;
    $createdHotel     = $req['Ma_Khach_San_Tao'] ? (int)$req['Ma_Khach_San_Tao'] : null;
    $createdUser      = $req['Ma_Tai_Khoan_Doi_Tac'] ? (int)$req['Ma_Tai_Khoan_Doi_Tac'] : null;
    $isNewPartnerUser = false;
    $rawSetupToken    = null;

    $startedTx    = false;
    $useSavepoint = false;
    $rollbackPartnerTx = static function () use ($db, &$startedTx, &$useSavepoint): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT bo_partner_app_sp');
                $db->exec('RELEASE SAVEPOINT bo_partner_app_sp');
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };

    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT bo_partner_app_sp');
            $useSavepoint = true;
        }

        if ($targetStatus === 'da_duyet') {
            if (empty($req['Tai_Lieu_Dinh_Kem']) || empty($req['Tai_Lieu_Sha256'])) {
                $rollbackPartnerTx();
                return ['success' => false, 'http_status' => 400, 'message' => 'Hồ sơ chưa có tài liệu chứng minh quyền đại diện/hợp tác. Vui lòng yêu cầu bổ sung trước khi duyệt.'];
            }

            // 1. Tìm hoặc cấp tài khoản hotel_admin theo Email
            $stU = $db->prepare("SELECT Ma_Nguoi_Dung, Vai_Tro FROM NGUOIDUNG WHERE Email = :email LIMIT 1");
            $stU->execute([':email' => $req['Email']]);
            $uRow = $stU->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $createdUser = (int)$uRow['Ma_Nguoi_Dung'];
                if (in_array($uRow['Vai_Tro'], ['customer', 'khach_hang'], true)) {
                    $db->prepare("UPDATE NGUOIDUNG SET Vai_Tro = 'hotel_admin', Trang_Thai = 'active' WHERE Ma_Nguoi_Dung = ?")
                       ->execute([$createdUser]);
                }
            } else {
                // [BC173 / WR-AUTH-004] Tạo tài khoản hotel_admin mới với mật khẩu tạm ngẫu nhiên an toàn
                // và LUÔN bật Bat_Buoc_Doi_Mat_Khau = 1 để bắt buộc đổi mật khẩu ở lần đăng nhập đầu tiên;
                // đồng thời cấp token thiết lập mật khẩu dùng 1 lần gửi qua email cho đối tác.
                $hasForcePwCol = false;
                try {
                    $stFpCol = $db->query("SHOW COLUMNS FROM NGUOIDUNG LIKE 'Bat_Buoc_Doi_Mat_Khau'");
                    $hasForcePwCol = (bool)$stFpCol->fetch(PDO::FETCH_ASSOC);
                } catch (Throwable $colErr) {
                    $hasForcePwCol = false;
                }
                if ($hasForcePwCol) {
                    $db->prepare("
                        INSERT INTO NGUOIDUNG (Ho_Ten, Email, So_Dien_Thoai, Mat_Khau_Hash, Vai_Tro, Trang_Thai, Bat_Buoc_Doi_Mat_Khau)
                        VALUES (?, ?, ?, ?, 'hotel_admin', 'active', 1)
                    ")->execute([
                        $req['Ten_Nguoi_Dai_Dien'],
                        $req['Email'],
                        $req['So_Dien_Thoai'],
                        password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
                    ]);
                } else {
                    $db->prepare("
                        INSERT INTO NGUOIDUNG (Ho_Ten, Email, So_Dien_Thoai, Mat_Khau_Hash, Vai_Tro, Trang_Thai)
                        VALUES (?, ?, ?, ?, 'hotel_admin', 'active')
                    ")->execute([
                        $req['Ten_Nguoi_Dai_Dien'],
                        $req['Email'],
                        $req['So_Dien_Thoai'],
                        password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
                    ]);
                }
                $createdUser      = (int)$db->lastInsertId();
                $isNewPartnerUser = true;
            }

            // 2. Tạo bản ghi DOITAC (Duoc_Phep_Nhan_Booking=0, Trang_Thai_Xac_Minh='cho_duyet' chờ ký hợp đồng & nhập giá/tồn thật)
            $db->prepare("
                INSERT INTO DOITAC (
                    Ma_Nguoi_Dung, Ten_Doi_Tac, Ten_Cong_Ty, Dia_Chi, Ma_So_Thue,
                    Phuong_Thuc_Xac_Nhan, Chinh_Sach_Thanh_Toan,
                    Duoc_Phep_Nhan_Booking, Trang_Thai_Xac_Minh, Ghi_Chu, Trang_Thai
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    'manual_partner', ?,
                    0, 'cho_duyet', ?, 'active'
                )
            ")->execute([
                $createdUser,
                $req['Ten_Nguoi_Dai_Dien'],
                $req['Ten_Phap_Nhan'],
                $req['Dia_Chi'],
                $req['Ma_So_Thue'],
                $req['Chinh_Sach_Thanh_Toan_De_Xuat'],
                "Cấp quyền đối tác từ hồ sơ {$req['Ma_Ho_So']} bởi Admin #{$actorId}. " . trim($feedback),
            ]);
            $createdPartner = (int)$db->lastInsertId();

            // 3. Liên kết khách sạn hiện có (giữ nguyên trạng thái reference) hoặc tạo cơ sở mới ở trạng thái pending
            if ($req['Loai_Dang_Ky'] === 'khach_san_hien_co' && !empty($req['Ma_Khach_San_Lien_Ket'])) {
                $createdHotel = (int)$req['Ma_Khach_San_Lien_Ket'];
                $db->prepare("UPDATE KHACHSAN SET Ma_Doi_Tac = ? WHERE Ma_Khach_San = ?")
                   ->execute([$createdPartner, $createdHotel]);
            } else {
                // Kiểm tra chống tạo bản ghi khách sạn trùng (cùng tên & tỉnh/thành)
                $stDupKS = $db->prepare("
                    SELECT Ma_Khach_San
                    FROM   KHACHSAN
                    WHERE  Ma_Tinh_Thanh = ?
                      AND  LOWER(TRIM(Ten_Khach_San)) = LOWER(TRIM(?))
                    LIMIT  1
                ");
                $stDupKS->execute([(int)$req['Ma_Tinh_Thanh'], $req['Ten_Khach_San']]);
                $dupHotelId = (int)($stDupKS->fetchColumn() ?: 0);
                if ($dupHotelId > 0) {
                    $createdHotel = $dupHotelId;
                    $db->prepare("UPDATE KHACHSAN SET Ma_Doi_Tac = ? WHERE Ma_Khach_San = ?")
                       ->execute([$createdPartner, $createdHotel]);
                } else {
                    $baseSlug = str_replace('_', '-', _makeSlugKS($req['Ten_Khach_San'])) ?: 'khach-san-doi-tac';
                    $uniqSlug = $baseSlug . '-pending-' . strtolower(substr(bin2hex(random_bytes(3)), 0, 6));
                    $db->prepare("
                        INSERT INTO KHACHSAN (
                            Ma_Doi_Tac, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi,
                            Mo_Ta_Ngan, Loai_Hinh, So_Sao, Vi_Do, Kinh_Do, Trang_Thai, Noi_Bat
                        ) VALUES (?, ?, ?, ?, ?, ?, 'hotel', 3, ?, ?, 'pending', 0)
                    ")->execute([
                        $createdPartner,
                        (int)$req['Ma_Tinh_Thanh'],
                        $req['Ten_Khach_San'],
                        $uniqSlug,
                        $req['Dia_Chi'],
                        mb_substr((string)$req['De_Nghi_Hop_Tac'], 0, 220, 'UTF-8'),
                        $req['Vi_Do'],
                        $req['Kinh_Do'],
                    ]);
                    $createdHotel = (int)$db->lastInsertId();
                }
            }

            // 3b. [BC172] Phân công quản trị khách sạn vào PHANCONG_ADMIN_KHACHSAN (chống lockout tài khoản hotel_admin mới duyệt)
            if ($createdUser > 0 && $createdHotel > 0) {
                $db->prepare("
                    INSERT IGNORE INTO PHANCONG_ADMIN_KHACHSAN (Ma_Nguoi_Dung, Ma_Khach_San)
                    SELECT :uid, :hid
                    FROM   DUAL
                    WHERE  NOT EXISTS (
                        SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN
                        WHERE  Ma_Nguoi_Dung = :uid2 AND Ma_Khach_San = :hid2
                    )
                ")->execute([
                    ':uid'  => $createdUser,
                    ':hid'  => $createdHotel,
                    ':uid2' => $createdUser,
                    ':hid2' => $createdHotel,
                ]);
            }

            // 3c. [BC172] Cấp mã thiết lập mật khẩu dùng 1 lần (hiệu lực 24 giờ, chỉ lưu SHA-256 hash) cho tài khoản đối tác mới tạo
            if ($isNewPartnerUser && $createdUser > 0) {
                try {
                    $rawSetupToken  = bin2hex(random_bytes(32));
                    $setupTokenHash = hash('sha256', $rawSetupToken);
                    $reqIpSafe      = substr((string)($_SERVER['REMOTE_ADDR'] ?? 'partner_approval'), 0, 45);
                    $db->prepare("
                        INSERT INTO PASSWORD_RESET_TOKENS (Ma_Nguoi_Dung, Token_Hash, Expires_At, Request_IP, Created_At)
                        VALUES (:uid, :hash, DATE_ADD(NOW(), INTERVAL 24 HOUR), :ip, NOW())
                    ")->execute([
                        ':uid'  => $createdUser,
                        ':hash' => $setupTokenHash,
                        ':ip'   => $reqIpSafe,
                    ]);
                } catch (Throwable $tokErr) {
                    $rawSetupToken = null;
                    error_log('[partner-onboarding] password setup token insert skipped: ' . $tokErr->getMessage());
                }
            }

            // 4. Ghi nhận tài liệu vào TAI_LIEU_DOITAC (ở trạng thái cho_tham_dinh để Admin thẩm định hợp đồng trước khi mở bán)
            $db->prepare("
                INSERT INTO TAI_LIEU_DOITAC (
                    Ma_Doi_Tac, Ma_Khach_San, Loai_Tai_Lieu, Ten_File_Goc,
                    Duong_Dan_Bao_Mat, Mime_Type, Kich_Thuoc_Bytes, Sha256_Hash,
                    Trang_Thai_Tai_Lieu, Trang_Thai_Tham_Dinh, La_Tai_Lieu_Kiem_Thu,
                    Nguoi_Tai_Len, Vai_Tro_Tai_Len
                ) VALUES (?, ?, 'hop_dong_hop_tac', ?, ?, ?, ?, ?, 'active', 'cho_tham_dinh', ?, ?, 'partner_applicant')
            ")->execute([
                $createdPartner,
                $createdHotel,
                $req['Tai_Lieu_Ten_Goc'],
                $req['Tai_Lieu_Dinh_Kem'],
                $req['Tai_Lieu_Mime'],
                (int)$req['Tai_Lieu_Size'],
                $req['Tai_Lieu_Sha256'],
                $isTestApplication ? 1 : 0,
                $createdUser,
            ]);
        }

        $db->prepare("
            UPDATE YEU_CAU_HOP_TAC
            SET Trang_Thai = :st,
                Phan_Hoi_Admin = :fb,
                Nguoi_Xu_Ly = :uid,
                Thoi_Gian_Xu_Ly = NOW(),
                Ma_Doi_Tac_Tao = :dtid,
                Ma_Khach_San_Tao = :hid,
                Ma_Tai_Khoan_Doi_Tac = :duid
            WHERE Ma_Yeu_Cau = :id
        ")->execute([
            ':st'   => $targetStatus,
            ':fb'   => trim($feedback) !== '' ? trim($feedback) : $req['Phan_Hoi_Admin'],
            ':uid'  => $actorId,
            ':dtid' => $createdPartner,
            ':hid'  => $createdHotel,
            ':duid' => $createdUser,
            ':id'   => $reqId,
        ]);

        $db->prepare("
            INSERT INTO LICH_SU_YEU_CAU_HOP_TAC (Ma_Yeu_Cau, Trang_Thai_Truoc, Trang_Thai_Sau, Hanh_Dong, Noi_Dung, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $reqId,
            $prevStatus,
            $targetStatus,
            'process_' . $targetStatus,
            trim($feedback) !== '' ? trim($feedback) : "Chuyển trạng thái {$prevStatus} -> {$targetStatus}",
            $actorId,
            $actorRole,
        ]);

        if ($startedTx) {
            $db->commit();
            $startedTx = false;
        } elseif ($useSavepoint) {
            $db->exec('RELEASE SAVEPOINT bo_partner_app_sp');
            $useSavepoint = false;
        }
    } catch (Throwable $e) {
        $rollbackPartnerTx();
        error_log('[partner-onboarding] processPartnerApplication error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi xử lý hồ sơ hợp tác. Vui lòng thử lại sau.'];
    }

    // [BC172] Gửi email kích hoạt / thiết lập mật khẩu đối tác SAU KHI commit (lỗi SMTP không làm rollback phê duyệt; không bao giờ log mật khẩu/token)
    $onboardingEmailDispatched = false;
    if ($targetStatus === 'da_duyet' && !$isTestApplication && !empty($req['Email'])) {
        try {
            if (!function_exists('sendPartnerOnboardingApprovedEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                require_once __DIR__ . '/mail-functions.php';
            }
            if (function_exists('sendPartnerOnboardingApprovedEmail')) {
                $setupUrl = ($rawSetupToken !== null && $rawSetupToken !== '')
                    ? (boGetSafeEmailBaseUrl() . 'dat-lai-mat-khau.php?token=' . urlencode($rawSetupToken))
                    : null;
                $mailRes = sendPartnerOnboardingApprovedEmail(
                    (string)$req['Email'],
                    (string)$req['Ten_Nguoi_Dai_Dien'],
                    (string)$req['Ten_Khach_San'],
                    (string)$req['Ma_Ho_So'],
                    $setupUrl
                );
                $onboardingEmailDispatched = !empty($mailRes['ok']);
            }
        } catch (Throwable $mailErr) {
            error_log('[partner-onboarding] onboarding email failed: ' . $mailErr->getMessage());
        }
    }
    $rawSetupToken = null;

    return [
        'success'                  => true,
        'http_status'              => 200,
        'status'                   => $targetStatus,
        'partner_id'               => $createdPartner,
        'hotel_id'                 => $createdHotel,
        'user_id'                  => $createdUser,
        'is_new_partner_user'      => $isNewPartnerUser,
        'force_password_change'    => $isNewPartnerUser,
        'onboarding_email_sent'    => $onboardingEmailDispatched,
        'message'                  => "Đã cập nhật hồ sơ {$req['Ma_Ho_So']} sang trạng thái {$targetStatus}.",
    ];
}

/**
 * [BC84.2] Tra cứu trạng thái hồ sơ hợp tác bằng Mã hồ sơ + Email đăng ký.
 */
function lookupPartnerApplicationByCodeAndEmail(PDO $db, string $maHoSo, string $email): ?array
{
    $maHoSo = trim($maHoSo);
    $email  = strtolower(trim($email));
    if ($maHoSo === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $st = $db->prepare("
        SELECT yc.Ma_Yeu_Cau, yc.Ma_Ho_So, yc.Ten_Khach_San, yc.Ten_Phap_Nhan,
               yc.Trang_Thai, yc.Phan_Hoi_Admin, yc.Ngay_Tao, yc.Thoi_Gian_Xu_Ly,
               yc.Ma_Khach_San_Tao
        FROM   YEU_CAU_HOP_TAC yc
        WHERE  yc.Ma_Ho_So = :mhs AND LOWER(yc.Email) = :email
        LIMIT  1
    ");
    $st->execute([':mhs' => $maHoSo, ':email' => $email]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
