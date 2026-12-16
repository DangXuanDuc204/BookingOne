<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/loyalty-functions.php';
requireLogin();

if (!function_exists('boProcessProfileAvatarFile')) {
    /**
     * [BC172W4 / WR-AUTH-009] Validate MIME via finfo, center-crop square & re-encode 256x256 JPEG avatar.
     *
     * @return array{ok: bool, rel_path?: string, full_path?: string, error?: string}
     */
    function boProcessProfileAvatarFile(string $srcPath, int $uid, string $avatarDir, int $maxBytes = 2097152): array
    {
        if ($uid <= 0 || $srcPath === '' || !is_file($srcPath) || !is_readable($srcPath)) {
            return ['ok' => false, 'error' => 'Tệp ảnh đại diện không hợp lệ.'];
        }
        $fileSize = @filesize($srcPath);
        if ($fileSize === false || $fileSize <= 0 || $fileSize > $maxBytes) {
            return ['ok' => false, 'error' => 'Ảnh đại diện vượt quá dung lượng tối đa 2 MB hoặc tệp rỗng.'];
        }
        if (!function_exists('finfo_open')) {
            return ['ok' => false, 'error' => 'Máy chủ chưa kích hoạt phần mở rộng kiểm tra định dạng ảnh (fileinfo).'];
        }
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo ? (string)@finfo_file($finfo, $srcPath) : '';
        if ($finfo) {
            @finfo_close($finfo);
        }
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mime, $allowedMimes, true)) {
            return ['ok' => false, 'error' => 'Chỉ chấp nhận ảnh đại diện định dạng JPG, PNG hoặc WEBP.'];
        }
        if (!extension_loaded('gd')) {
            return ['ok' => false, 'error' => 'Máy chủ chưa hỗ trợ xử lý ảnh (GD).'];
        }
        $imgInfo = @getimagesize($srcPath);
        if (!is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return ['ok' => false, 'error' => 'Tệp tải lên không phải hình ảnh hợp lệ.'];
        }
        $srcW = (int)$imgInfo[0];
        $srcH = (int)$imgInfo[1];
        if ($srcW <= 0 || $srcH <= 0 || $srcW > 8000 || $srcH > 8000) {
            return ['ok' => false, 'error' => 'Kích thước ảnh vượt quá giới hạn cho phép (tối đa 8000×8000 px).'];
        }

        $srcImg = false;
        if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $srcImg = @imagecreatefromjpeg($srcPath);
        } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $srcImg = @imagecreatefrompng($srcPath);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $srcImg = @imagecreatefromwebp($srcPath);
        }
        if (!$srcImg) {
            return ['ok' => false, 'error' => 'Không thể giải mã nội dung ảnh. Vui lòng chọn tệp JPG, PNG hoặc WEBP hợp lệ.'];
        }

        $actualW = imagesx($srcImg);
        $actualH = imagesy($srcImg);
        $side    = min($actualW, $actualH);
        $srcX    = (int)floor(($actualW - $side) / 2);
        $srcY    = (int)floor(($actualH - $side) / 2);

        $dstSize = 256;
        $dstImg  = imagecreatetruecolor($dstSize, $dstSize);
        if (!$dstImg) {
            imagedestroy($srcImg);
            return ['ok' => false, 'error' => 'Không thể khởi tạo bộ đệm xử lý ảnh đại diện.'];
        }
        $white = imagecolorallocate($dstImg, 255, 255, 255);
        imagefill($dstImg, 0, 0, $white);
        imagecopyresampled($dstImg, $srcImg, 0, 0, $srcX, $srcY, $dstSize, $dstSize, $side, $side);
        imagedestroy($srcImg);

        if (!is_dir($avatarDir) && !@mkdir($avatarDir, 0755, true)) {
            imagedestroy($dstImg);
            return ['ok' => false, 'error' => 'Không thể tạo thư mục lưu ảnh đại diện.'];
        }

        $hash     = bin2hex(random_bytes(8));
        $filename = 'u' . $uid . '_' . $hash . '.jpg';
        $fullPath = rtrim($avatarDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        $saved    = @imagejpeg($dstImg, $fullPath, 88);
        imagedestroy($dstImg);

        if (!$saved || !is_file($fullPath)) {
            return ['ok' => false, 'error' => 'Không thể lưu ảnh đại diện lên máy chủ.'];
        }

        return [
            'ok'        => true,
            'rel_path'  => 'assets/images/avatars/' . $filename,
            'full_path' => $fullPath,
        ];
    }
}

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Defensive column discovery for Wave 4 & BC173 additive columns on NGUOIDUNG
$userCols = [];
try {
    foreach ($db->query('SHOW COLUMNS FROM NGUOIDUNG')->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
        $userCols[strtolower((string)$cRow['Field'])] = true;
    }
} catch (Throwable $e) {
    $userCols = [];
}
$hasNgaySinhCol     = isset($userCols['ngay_sinh']);
$hasDiaChiCol       = isset($userCols['dia_chi']);
$hasForcePwCol      = isset($userCols['bat_buoc_doi_mat_khau']);
$hasAvatarCol       = isset($userCols['anh_dai_dien']);
$hasUsernameCol     = isset($userCols['ten_dang_nhap']);
$hasNgayDoiMkCol    = isset($userCols['ngay_doi_mat_khau']);

// Lấy thông tin user
$stmt = $db->prepare("SELECT * FROM NGUOIDUNG WHERE Ma_Nguoi_Dung=:uid LIMIT 1");
$stmt->execute([':uid' => $uid]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$isGoogleOnly = (($user['Auth_Provider'] ?? 'local') === 'google') && !empty($user['Google_Sub']);
$isForcePw    = ((isset($_GET['force_pw']) && (string)$_GET['force_pw'] === '1')
    || ($hasForcePwCol && (int)($user['Bat_Buoc_Doi_Mat_Khau'] ?? 0) === 1));
$msgOk = $msgErr = '';
$privacyTicketCreated = '';

// Xử lý cập nhật thông tin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $msgErr = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } elseif ($_POST['action'] === 'update_profile') {
        $hoTen       = trim((string)($_POST['ho_ten'] ?? ''));
        $sdt         = trim((string)($_POST['so_dien_thoai'] ?? ''));
        $sdtDigits   = preg_replace('/\D+/', '', $sdt);
        $ngaySinh    = trim((string)($_POST['ngay_sinh'] ?? ''));
        $diaChiRaw   = trim((string)($_POST['dia_chi'] ?? ''));
        $diaChi      = trim((string)preg_replace('/[\r\n\0]+/', ' ', $diaChiRaw));
        $usernameRaw = trim((string)($_POST['ten_dang_nhap'] ?? ''));
        $usernameVal = ($usernameRaw !== '') ? strtolower($usernameRaw) : null;

        $dobValid = true;
        $dobStore = null;
        if ($hasNgaySinhCol && $ngaySinh !== '') {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ngaySinh, $mDob)) {
                $dobValid = false;
            } else {
                $y = (int)$mDob[1];
                $m = (int)$mDob[2];
                $d = (int)$mDob[3];
                if ($y < 1900 || !checkdate($m, $d, $y) || $ngaySinh > date('Y-m-d')) {
                    $dobValid = false;
                } else {
                    $dobStore = $ngaySinh;
                }
            }
        }

        $usernameValid = true;
        $usernameDup   = false;
        if ($hasUsernameCol && $usernameVal !== null) {
            if (!preg_match('/^[a-zA-Z0-9._-]{3,60}$/', $usernameVal)) {
                $usernameValid = false;
            } else {
                try {
                    $stDupU = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE LOWER(Ten_Dang_Nhap) = :uname AND Ma_Nguoi_Dung <> :uid LIMIT 1');
                    $stDupU->execute([':uname' => $usernameVal, ':uid' => $uid]);
                    if ($stDupU->fetchColumn()) {
                        $usernameDup = true;
                    }
                } catch (Throwable $e) {
                    $usernameDup = false;
                }
            }
        }

        $hasUploadedAvatar = isset($_FILES['avatar'])
            && is_array($_FILES['avatar'])
            && (int)($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        if ($hoTen === '' || mb_strlen($hoTen, 'UTF-8') > 100) {
            $msgErr = 'Họ tên không được để trống và tối đa 100 ký tự.';
        } elseif ($hasUsernameCol && !$usernameValid) {
            $msgErr = 'Tên đăng nhập chỉ gồm chữ, số, dấu chấm (.), gạch dưới (_), gạch ngang (-) và dài 3–60 ký tự.';
        } elseif ($hasUsernameCol && $usernameDup) {
            $msgErr = 'Tên đăng nhập này đã được tài khoản khác sử dụng. Vui lòng chọn tên khác.';
        } elseif ($sdt !== '' && (!preg_match('/^[0-9+\-\s().]{9,20}$/', $sdt) || strlen($sdtDigits) < 9 || strlen($sdtDigits) > 15)) {
            $msgErr = 'Số điện thoại không đúng định dạng (cần 9–15 chữ số).';
        } elseif (!$dobValid) {
            $msgErr = 'Ngày sinh không hợp lệ (định dạng YYYY-MM-DD, từ năm 1900 đến hiện tại).';
        } elseif ($hasDiaChiCol && mb_strlen($diaChi, 'UTF-8') > 255) {
            $msgErr = 'Địa chỉ tối đa 255 ký tự.';
        } else {
            $newAvatarRel = null;
            if ($hasUploadedAvatar && $hasAvatarCol) {
                $upErr = (int)($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($upErr === UPLOAD_ERR_INI_SIZE || $upErr === UPLOAD_ERR_FORM_SIZE) {
                    $msgErr = 'Ảnh đại diện vượt quá dung lượng tối đa 2 MB.';
                } elseif ($upErr !== UPLOAD_ERR_OK) {
                    $msgErr = 'Không thể tải lên ảnh đại diện (mã lỗi #' . $upErr . '). Vui lòng thử lại.';
                } else {
                    $tmpPath = (string)($_FILES['avatar']['tmp_name'] ?? '');
                    if (!is_uploaded_file($tmpPath)) {
                        $msgErr = 'Tệp ảnh đại diện tải lên không hợp lệ.';
                    } else {
                        $avatarDir = __DIR__ . '/assets/images/avatars';
                        $proc = boProcessProfileAvatarFile($tmpPath, $uid, $avatarDir, 2 * 1024 * 1024);
                        if (empty($proc['ok'])) {
                            $msgErr = (string)($proc['error'] ?? 'Không thể xử lý ảnh đại diện.');
                        } else {
                            $newAvatarRel = (string)$proc['rel_path'];
                        }
                    }
                }
            }

            if ($msgErr === '') {
                $setClauses = ['Ho_Ten = :ht', 'So_Dien_Thoai = :sdt'];
                $params     = [':ht' => $hoTen, ':sdt' => $sdt, ':uid' => $uid];

                if ($hasUsernameCol) {
                    $setClauses[]     = 'Ten_Dang_Nhap = :uname';
                    $params[':uname'] = $usernameVal;
                }
                if ($hasNgaySinhCol) {
                    $setClauses[]  = 'Ngay_Sinh = :ns';
                    $params[':ns'] = $dobStore;
                }
                if ($hasDiaChiCol) {
                    $setClauses[]  = 'Dia_Chi = :dc';
                    $params[':dc'] = ($diaChi !== '') ? $diaChi : null;
                }
                if ($hasAvatarCol && $newAvatarRel !== null) {
                    $setClauses[]  = 'Anh_Dai_Dien = :av';
                    $params[':av'] = $newAvatarRel;
                }
                $setClauses[] = 'Ngay_Cap_Nhat = NOW()';

                $oldAvatar = (string)($user['Anh_Dai_Dien'] ?? '');
                try {
                    $db->prepare('UPDATE NGUOIDUNG SET ' . implode(', ', $setClauses) . ' WHERE Ma_Nguoi_Dung = :uid')
                       ->execute($params);

                    // Xóa file ảnh đại diện cục bộ cũ một cách an toàn nếu vừa thay ảnh mới
                    if ($newAvatarRel !== null && $oldAvatar !== '' && $oldAvatar !== $newAvatarRel
                        && preg_match('#^assets/images/avatars/u\d+_[a-f0-9]+\.jpg$#', $oldAvatar)
                    ) {
                        $oldFull = __DIR__ . '/' . $oldAvatar;
                        if (is_file($oldFull)) {
                            @unlink($oldFull);
                        }
                    }

                    // Cập nhật session & biến hiển thị
                    $_SESSION['UserName'] = $hoTen;
                    $_SESSION['ho_ten']   = $hoTen;
                    $user['Ho_Ten']        = $hoTen;
                    $user['So_Dien_Thoai'] = $sdt;
                    if ($hasUsernameCol) {
                        $user['Ten_Dang_Nhap'] = $usernameVal;
                    }
                    if ($hasNgaySinhCol) {
                        $user['Ngay_Sinh'] = $dobStore;
                    }
                    if ($hasDiaChiCol) {
                        $user['Dia_Chi'] = ($diaChi !== '') ? $diaChi : null;
                    }
                    if ($hasAvatarCol && $newAvatarRel !== null) {
                        $user['Anh_Dai_Dien'] = $newAvatarRel;
                    }
                    $msgOk = $newAvatarRel !== null
                        ? 'Cập nhật hồ sơ cá nhân và ảnh đại diện thành công.'
                        : 'Cập nhật thông tin thành công.';
                } catch (Throwable $e) {
                    error_log('[BookingOne][ho-so] update_profile error: ' . $e->getMessage());
                    $msgErr = 'Không thể cập nhật thông tin lúc này (tên đăng nhập có thể đã tồn tại). Vui lòng thử lại.';
                }
            }
        }

    } elseif ($_POST['action'] === 'set_google_password') {
        $pwNew  = (string)($_POST['pw_new'] ?? '');
        $pwNew2 = (string)($_POST['pw_new2'] ?? '');

        if (!$isGoogleOnly) {
            $msgErr = 'Tài khoản của bạn đã có mật khẩu. Vui lòng dùng mục Đổi mật khẩu bên dưới.';
        } elseif ($pwNew === '' || $pwNew2 === '') {
            $msgErr = 'Vui lòng nhập đầy đủ mật khẩu mới và xác nhận mật khẩu.';
        } elseif (strlen($pwNew) < 8 || strlen($pwNew) > 128) {
            $msgErr = 'Mật khẩu mới phải có từ 8 đến 128 ký tự.';
        } elseif ($pwNew !== $pwNew2) {
            $msgErr = 'Mật khẩu nhập lại không khớp.';
        } else {
            $hash = password_hash($pwNew, PASSWORD_DEFAULT);
            $pwSetParts = ["Mat_Khau_Hash = :pw", "Auth_Provider = 'both'"];
            if ($hasForcePwCol) {
                $pwSetParts[] = 'Bat_Buoc_Doi_Mat_Khau = 0';
            }
            if ($hasNgayDoiMkCol) {
                $pwSetParts[] = 'Ngay_Doi_Mat_Khau = NOW()';
            }
            $pwSetParts[] = 'Ngay_Cap_Nhat = NOW()';
            $db->prepare('UPDATE NGUOIDUNG SET ' . implode(', ', $pwSetParts) . ' WHERE Ma_Nguoi_Dung = :uid')
               ->execute([':pw' => $hash, ':uid' => $uid]);
            refreshSessionAfterPasswordChange($hash);
            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit($db, 'password_set_google', 'info', $uid, currentUserRole(), 'Thiết lập mật khẩu cho tài khoản Google & xóa cờ bắt buộc đổi mật khẩu.');
            }
            $user['Mat_Khau_Hash'] = $hash;
            $user['Auth_Provider'] = 'both';
            if ($hasForcePwCol) {
                $user['Bat_Buoc_Doi_Mat_Khau'] = 0;
            }
            if ($hasNgayDoiMkCol) {
                $user['Ngay_Doi_Mat_Khau'] = date('Y-m-d H:i:s');
            }
            $isGoogleOnly = false;
            $isForcePw    = false;
            $msgOk = 'Thiết lập mật khẩu thành công. Bạn có thể đăng nhập bằng Email & Mật khẩu hoặc Google.';
        }

    } elseif ($_POST['action'] === 'change_password') {
        $pwCurrent = (string)($_POST['pw_current'] ?? '');
        $pwNew     = (string)($_POST['pw_new']     ?? '');
        $pwNew2    = (string)($_POST['pw_new2']    ?? '');

        if ($isGoogleOnly) {
            $msgErr = 'Tài khoản đăng nhập bằng Google chưa có mật khẩu riêng. Vui lòng dùng mục Thiết lập mật khẩu bên dưới.';
        } elseif ($pwCurrent === '' || $pwNew === '' || $pwNew2 === '') {
            $msgErr = 'Vui lòng điền đầy đủ thông tin mật khẩu.';
        } elseif (!verifyPassword($pwCurrent, (string)$user['Mat_Khau_Hash'])) {
            $msgErr = 'Mật khẩu hiện tại không đúng.';
        } elseif (strlen($pwNew) < 8 || strlen($pwNew) > 128) {
            $msgErr = 'Mật khẩu mới phải có từ 8 đến 128 ký tự.';
        } elseif ($pwNew !== $pwNew2) {
            $msgErr = 'Mật khẩu nhập lại không khớp.';
        } elseif ($isForcePw && $pwNew === $pwCurrent) {
            $msgErr = 'Mật khẩu mới phải khác mật khẩu tạm thời hiện tại.';
        } else {
            $hash = password_hash($pwNew, PASSWORD_DEFAULT);
            $pwSetParts = ['Mat_Khau_Hash = :pw'];
            if ($hasForcePwCol) {
                $pwSetParts[] = 'Bat_Buoc_Doi_Mat_Khau = 0';
            }
            if ($hasNgayDoiMkCol) {
                $pwSetParts[] = 'Ngay_Doi_Mat_Khau = NOW()';
            }
            $pwSetParts[] = 'Ngay_Cap_Nhat = NOW()';
            $db->prepare('UPDATE NGUOIDUNG SET ' . implode(', ', $pwSetParts) . ' WHERE Ma_Nguoi_Dung = :uid')
               ->execute([':pw' => $hash, ':uid' => $uid]);
            refreshSessionAfterPasswordChange($hash);
            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit($db, 'password_changed', 'info', $uid, currentUserRole(), $isForcePw ? 'Hoàn tất đổi mật khẩu bắt buộc lần đầu.' : 'Người dùng tự đổi mật khẩu trên hồ sơ cá nhân.');
            }
            $user['Mat_Khau_Hash'] = $hash;
            if ($hasForcePwCol) {
                $user['Bat_Buoc_Doi_Mat_Khau'] = 0;
            }
            if ($hasNgayDoiMkCol) {
                $user['Ngay_Doi_Mat_Khau'] = date('Y-m-d H:i:s');
            }
            $isForcePw = false;
            $msgOk = 'Đổi mật khẩu thành công.';
        }

    } elseif ($_POST['action'] === 'export_personal_data') {
        // [BC177 W2-PRIV-01] Tải bản sao dữ liệu cá nhân (JSON) theo Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15
        // Chỉ xuất trường an toàn của chính tài khoản đăng nhập (TUYỆT ĐỐI loại trừ Mat_Khau_Hash, Google_Sub, token, PII người khác)
        $safeProfile = [
            'ma_nguoi_dung'      => (int)($user['Ma_Nguoi_Dung'] ?? $uid),
            'ho_ten'             => (string)($user['Ho_Ten'] ?? ''),
            'email'              => (string)($user['Email'] ?? ''),
            'ten_dang_nhap'      => $hasUsernameCol ? ($user['Ten_Dang_Nhap'] ?? null) : null,
            'so_dien_thoai'      => $user['So_Dien_Thoai'] ?? null,
            'ngay_sinh'          => $hasNgaySinhCol ? ($user['Ngay_Sinh'] ?? null) : null,
            'dia_chi'            => $hasDiaChiCol ? ($user['Dia_Chi'] ?? null) : null,
            'vai_tro'            => (string)($user['Vai_Tro'] ?? 'customer'),
            'phuong_thuc_dn'     => (string)($user['Auth_Provider'] ?? 'local'),
            'trang_thai'         => (string)($user['Trang_Thai'] ?? 'active'),
            'cap_thanh_vien'     => (string)($user['Cap_Thanh_Vien'] ?? 'bronze'),
            'diem_tich_luy'      => (int)($user['Diem_Tich_Luy'] ?? 0),
            'ngay_tao'           => $user['Ngay_Tao'] ?? null,
            'ngay_cap_nhat'      => $user['Ngay_Cap_Nhat'] ?? null,
            'lan_dang_nhap_cuoi' => $user['Lan_Dang_Nhap_Cuoi'] ?? null,
        ];

        $bookingsExport = [];
        try {
            $stBkExp = $db->prepare("
                SELECT dp.Ma_Don_Dat_Phong, k.Ten_Khach_San, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
                       dp.So_Dem, dp.Tong_Tien, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Ngay_Tao
                FROM   DATPHONG dp
                LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
                WHERE  dp.Ma_Nguoi_Dung = :uid
                ORDER  BY dp.Ngay_Tao DESC, dp.Ma_Dat_Phong DESC
            ");
            $stBkExp->execute([':uid' => $uid]);
            foreach ($stBkExp->fetchAll(PDO::FETCH_ASSOC) as $bRow) {
                $bookingsExport[] = [
                    'ma_don_dat_phong'      => (string)($bRow['Ma_Don_Dat_Phong'] ?? ''),
                    'ten_khach_san'         => (string)($bRow['Ten_Khach_San'] ?? ''),
                    'ngay_nhan_phong'       => $bRow['Ngay_Nhan_Phong'] ?? null,
                    'ngay_tra_phong'        => $bRow['Ngay_Tra_Phong'] ?? null,
                    'so_dem'                => (int)($bRow['So_Dem'] ?? 0),
                    'tong_tien_vnd'         => (float)($bRow['Tong_Tien'] ?? 0),
                    'trang_thai_dat_phong'  => (string)($bRow['Trang_Thai_Dat_Phong'] ?? ''),
                    'trang_thai_thanh_toan' => (string)($bRow['Trang_Thai_Thanh_Toan'] ?? ''),
                    'ngay_tao'              => $bRow['Ngay_Tao'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $bookingsExport = [];
        }

        $ticketsExport = [];
        try {
            $stTkExp = $db->prepare("
                SELECT Ma_Ticket, Chu_De, Trang_Thai, Ngay_Tao, Ngay_Cap_Nhat
                FROM   LIEN_HE_HOTRO
                WHERE  Ma_Nguoi_Dung = :uid
                ORDER  BY Ngay_Tao DESC, Ma_Lien_He DESC
            ");
            $stTkExp->execute([':uid' => $uid]);
            foreach ($stTkExp->fetchAll(PDO::FETCH_ASSOC) as $tRow) {
                $ticketsExport[] = [
                    'ma_ticket'     => (string)($tRow['Ma_Ticket'] ?? ''),
                    'chu_de'        => (string)($tRow['Chu_De'] ?? ''),
                    'trang_thai'    => (string)($tRow['Trang_Thai'] ?? ''),
                    'ngay_tao'      => $tRow['Ngay_Tao'] ?? null,
                    'ngay_cap_nhat' => $tRow['Ngay_Cap_Nhat'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $ticketsExport = [];
        }

        $favoritesExport = [];
        try {
            $stFavExp = $db->prepare("
                SELECT k.Ten_Khach_San, yt.Ngay_Tao
                FROM   YEUTHICH_KHACHSAN yt
                JOIN   KHACHSAN k ON k.Ma_Khach_San = yt.Ma_Khach_San
                WHERE  yt.Ma_Nguoi_Dung = :uid
                ORDER  BY yt.Ngay_Tao DESC
            ");
            $stFavExp->execute([':uid' => $uid]);
            foreach ($stFavExp->fetchAll(PDO::FETCH_ASSOC) as $fRow) {
                $favoritesExport[] = [
                    'ten_khach_san' => (string)($fRow['Ten_Khach_San'] ?? ''),
                    'ngay_luu'      => $fRow['Ngay_Tao'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $favoritesExport = [];
        }

        // [BC178 PDPL-GAP-03] Bổ sung đầy đủ các bảng PII thuộc sở hữu của chính tài khoản đăng nhập:
        // HANH_KHACH_LUU (che số giấy tờ CCCD/Hộ chiếu), DANHGIA, YEU_CAU_DAT_PHONG, LICH_SU_DIEM_THUONG, TINNHAN_KHACHSAN
        $maskDocNumber = static function (?string $raw): ?string {
            $val = trim((string)$raw);
            if ($val === '') {
                return null;
            }
            $len = mb_strlen($val, 'UTF-8');
            if ($len <= 4) {
                return str_repeat('*', $len);
            }
            return str_repeat('*', max(4, $len - 4)) . mb_substr($val, -4, 4, 'UTF-8');
        };

        $passengersExport = [];
        try {
            $stPaxExp = $db->prepare("
                SELECT Ma_Hanh_Khach, Ho_Ten, Gioi_Tinh, Ngay_Sinh, Quoc_Tich,
                       So_Giay_To, So_Dien_Thoai, Email, Ghi_Chu, Ngay_Tao
                FROM   HANH_KHACH_LUU
                WHERE  Ma_Nguoi_Dung = :uid
                ORDER  BY Ma_Hanh_Khach DESC
            ");
            $stPaxExp->execute([':uid' => $uid]);
            foreach ($stPaxExp->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
                $passengersExport[] = [
                    'ma_hanh_khach'    => (int)$pRow['Ma_Hanh_Khach'],
                    'ho_ten'           => (string)($pRow['Ho_Ten'] ?? ''),
                    'gioi_tinh'        => $pRow['Gioi_Tinh'] ?? null,
                    'ngay_sinh'        => $pRow['Ngay_Sinh'] ?? null,
                    'quoc_tich'        => $pRow['Quoc_Tich'] ?? null,
                    'so_giay_to_masked'=> $maskDocNumber($pRow['So_Giay_To'] ?? null),
                    'so_dien_thoai'    => $pRow['So_Dien_Thoai'] ?? null,
                    'email'            => $pRow['Email'] ?? null,
                    'ghi_chu'          => $pRow['Ghi_Chu'] ?? null,
                    'ngay_tao'         => $pRow['Ngay_Tao'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $passengersExport = [];
        }

        $reviewsExport = [];
        try {
            $stRevExp = $db->prepare("
                SELECT dg.Ma_Danh_Gia, k.Ten_Khach_San, dg.So_Diem, dg.Thang_Diem,
                       dg.Tieu_De, dg.Noi_Dung, dg.Phan_Hoi_Khach_San, dg.Trang_Thai, dg.Ngay_Tao
                FROM   DANHGIA dg
                LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = dg.Ma_Khach_San
                WHERE  dg.Ma_Nguoi_Dung = :uid
                ORDER  BY dg.Ngay_Tao DESC, dg.Ma_Danh_Gia DESC
            ");
            $stRevExp->execute([':uid' => $uid]);
            foreach ($stRevExp->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
                $reviewsExport[] = [
                    'ma_danh_gia'        => (int)$rRow['Ma_Danh_Gia'],
                    'ten_khach_san'      => (string)($rRow['Ten_Khach_San'] ?? ''),
                    'so_diem'            => isset($rRow['So_Diem']) ? (float)$rRow['So_Diem'] : null,
                    'thang_diem'         => isset($rRow['Thang_Diem']) ? (int)$rRow['Thang_Diem'] : null,
                    'tieu_de'            => $rRow['Tieu_De'] ?? null,
                    'noi_dung'           => $rRow['Noi_Dung'] ?? null,
                    'phan_hoi_khach_san' => $rRow['Phan_Hoi_Khach_San'] ?? null,
                    'trang_thai'         => (string)($rRow['Trang_Thai'] ?? ''),
                    'ngay_tao'           => $rRow['Ngay_Tao'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $reviewsExport = [];
        }

        $bookingRequestsExport = [];
        try {
            $stBrExp = $db->prepare("
                SELECT yc.Ma_Tra_Cuu, k.Ten_Khach_San, yc.Loai_Yeu_Cau, yc.Ngay_Nhan, yc.Ngay_Tra,
                       yc.So_Nguoi_Lon, yc.So_Tre_Em, yc.So_Phong, yc.Ho_Ten_Lien_He,
                       yc.Email_Lien_He, yc.SDT_Lien_He, yc.Ghi_Chu_Khach, yc.Trang_Thai, yc.Ngay_Tao
                FROM   YEU_CAU_DAT_PHONG yc
                LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = yc.Ma_Khach_San
                WHERE  yc.Ma_Nguoi_Dung = :uid
                ORDER  BY yc.Ngay_Tao DESC, yc.Ma_Yeu_Cau DESC
            ");
            $stBrExp->execute([':uid' => $uid]);
            foreach ($stBrExp->fetchAll(PDO::FETCH_ASSOC) as $brRow) {
                $bookingRequestsExport[] = [
                    'ma_tra_cuu'     => (string)($brRow['Ma_Tra_Cuu'] ?? ''),
                    'ten_khach_san'  => (string)($brRow['Ten_Khach_San'] ?? ''),
                    'loai_yeu_cau'   => (string)($brRow['Loai_Yeu_Cau'] ?? ''),
                    'ngay_nhan'      => $brRow['Ngay_Nhan'] ?? null,
                    'ngay_tra'       => $brRow['Ngay_Tra'] ?? null,
                    'so_nguoi_lon'   => (int)($brRow['So_Nguoi_Lon'] ?? 0),
                    'so_tre_em'      => (int)($brRow['So_Tre_Em'] ?? 0),
                    'so_phong'       => (int)($brRow['So_Phong'] ?? 0),
                    'ho_ten_lien_he' => $brRow['Ho_Ten_Lien_He'] ?? null,
                    'email_lien_he'  => $brRow['Email_Lien_He'] ?? null,
                    'sdt_lien_he'    => $brRow['SDT_Lien_He'] ?? null,
                    'ghi_chu_khach'  => $brRow['Ghi_Chu_Khach'] ?? null,
                    'trang_thai'     => (string)($brRow['Trang_Thai'] ?? ''),
                    'ngay_tao'       => $brRow['Ngay_Tao'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $bookingRequestsExport = [];
        }

        $loyaltyExport = [];
        try {
            $stLoyExp = $db->prepare("
                SELECT Ma_Giao_Dich_Diem, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Ngay_Tao
                FROM   LICH_SU_DIEM_THUONG
                WHERE  Ma_Nguoi_Dung = :uid
                ORDER  BY Ngay_Tao DESC, Ma_Giao_Dich_Diem DESC
            ");
            $stLoyExp->execute([':uid' => $uid]);
            foreach ($stLoyExp->fetchAll(PDO::FETCH_ASSOC) as $lRow) {
                $loyaltyExport[] = [
                    'ma_giao_dich'   => (int)$lRow['Ma_Giao_Dich_Diem'],
                    'ma_dat_phong'   => $lRow['Ma_Dat_Phong'] !== null ? (int)$lRow['Ma_Dat_Phong'] : null,
                    'loai_giao_dich' => (string)($lRow['Loai_Giao_Dich'] ?? ''),
                    'so_diem'        => (int)($lRow['So_Diem'] ?? 0),
                    'so_du_sau'      => (int)($lRow['So_Du_Sau'] ?? 0),
                    'mo_ta'          => $lRow['Mo_Ta'] ?? null,
                    'ngay_tao'       => $lRow['Ngay_Tao'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $loyaltyExport = [];
        }

        $messagesExport = [];
        try {
            $stMsgExp = $db->prepare("
                SELECT tm.Ma_Tin_Nhan, k.Ten_Khach_San, tm.Ma_Dat_Phong, tm.Vai_Tro_Gui, tm.Noi_Dung, tm.Ngay_Gui
                FROM   TINNHAN_KHACHSAN tm
                LEFT JOIN KHACHSAN k ON k.Ma_Khach_San = tm.Ma_Khach_San
                WHERE  tm.Ma_Nguoi_Dung = :uid
                ORDER  BY tm.Ngay_Gui DESC, tm.Ma_Tin_Nhan DESC
            ");
            $stMsgExp->execute([':uid' => $uid]);
            foreach ($stMsgExp->fetchAll(PDO::FETCH_ASSOC) as $mRow) {
                $messagesExport[] = [
                    'ma_tin_nhan'   => (int)$mRow['Ma_Tin_Nhan'],
                    'ten_khach_san' => (string)($mRow['Ten_Khach_San'] ?? ''),
                    'ma_dat_phong'  => $mRow['Ma_Dat_Phong'] !== null ? (int)$mRow['Ma_Dat_Phong'] : null,
                    'vai_tro_gui'   => (string)($mRow['Vai_Tro_Gui'] ?? ''),
                    'noi_dung'      => (string)($mRow['Noi_Dung'] ?? ''),
                    'ngay_gui'      => $mRow['Ngay_Gui'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $messagesExport = [];
        }

        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'personal_data_export', 'info', $uid, currentUserRole(), 'Người dùng tải bản sao dữ liệu cá nhân (JSON v2 - Luật 91/2025/QH15).');
        }

        $exportPayload = [
            'schema_version'          => 'bookingone-pdpl-91-2025-v2',
            'legal_basis'             => 'Luật Bảo vệ dữ liệu cá nhân số 91/2025/QH15',
            'exported_at'             => date('c'),
            'ho_so_ca_nhan'           => $safeProfile,
            'hanh_khach_da_luu'       => $passengersExport,
            'lich_su_dat_phong'       => $bookingsExport,
            'yeu_cau_dat_phong'       => $bookingRequestsExport,
            'danh_gia_da_gui'         => $reviewsExport,
            'lich_su_diem_thuong'     => $loyaltyExport,
            'tin_nhan_khach_san'      => $messagesExport,
            'yeu_cau_ho_tro_bao_mat'  => $ticketsExport,
            'cho_nghi_yeu_thich'      => $favoritesExport,
        ];

        $fileName = 'bookingone-du-lieu-ca-nhan-u' . (int)$uid . '-' . date('Ymd') . '.json';
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        echo json_encode($exportPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;

    } elseif ($_POST['action'] === 'request_data_erasure') {
        // [BC177 W2-PRIV-01] Gửi yêu cầu xóa / ẩn danh dữ liệu cá nhân (lưu ticket theo dõi trong LIEN_HE_HOTRO)
        $confirmErasure = ((string)($_POST['confirm_erasure'] ?? '') === '1');
        $erasureReasonRaw = trim((string)($_POST['erasure_reason'] ?? ''));
        $erasureReason = trim((string)preg_replace('/[\r\n\0]+/', ' ', $erasureReasonRaw));

        if (!$confirmErasure) {
            $msgErr = 'Vui lòng tích chọn ô xác nhận trước khi gửi yêu cầu xóa hoặc ẩn danh dữ liệu cá nhân.';
        } elseif (mb_strlen($erasureReason, 'UTF-8') > 1000) {
            $msgErr = 'Ghi chú lý do yêu cầu tối đa 1.000 ký tự.';
        } else {
            $datePart = date('Ymd');
            $insertedTicket = '';
            $ticketBody = "Yêu cầu thực hiện quyền xóa / ẩn danh dữ liệu cá nhân theo Luật Bảo vệ dữ liệu cá nhân số 91/2025/QH15.\n"
                . "Mã tài khoản: #" . (int)$uid . "\n"
                . "Email tài khoản: " . (string)($user['Email'] ?? '') . "\n"
                . "Thời điểm xác nhận: " . date('Y-m-d H:i:s') . "\n"
                . "Ghi chú của chủ thể dữ liệu: " . ($erasureReason !== '' ? $erasureReason : 'Không ghi chú thêm.');
            try {
                // [BC178 DEF-QA-OPS-01] Gắn tường minh Phan_Loai='du_lieu_ca_nhan' & Muc_Do_Uu_Tien='cao' cho mọi phiếu PRV-*
                $lhColsPrv = [];
                try {
                    foreach ($db->query('SHOW COLUMNS FROM LIEN_HE_HOTRO')->fetchAll(PDO::FETCH_ASSOC) as $cRowPrv) {
                        $lhColsPrv[strtolower((string)$cRowPrv['Field'])] = true;
                    }
                } catch (Throwable $cePrv) {
                    $lhColsPrv = [];
                }
                $hasPrvCatCol = isset($lhColsPrv['phan_loai']);
                $hasPrvPriCol = isset($lhColsPrv['muc_do_uu_tien']);

                $prvInsertCols = ['Ma_Ticket', 'Ma_Nguoi_Dung', 'Ho_Ten', 'Email', 'So_Dien_Thoai', 'Chu_De', 'Noi_Dung', 'Trang_Thai'];
                $prvInsertVals = [':ticket', ':uid', ':ho_ten', ':email', ':sdt', ':chu_de', ':noi_dung', "'moi'"];
                if ($hasPrvCatCol) {
                    $prvInsertCols[] = 'Phan_Loai';
                    $prvInsertVals[] = ':phan_loai';
                }
                if ($hasPrvPriCol) {
                    $prvInsertCols[] = 'Muc_Do_Uu_Tien';
                    $prvInsertVals[] = ':muc_do_uu_tien';
                }
                $prvInsertCols[] = 'Ngay_Tao';
                $prvInsertCols[] = 'Ngay_Cap_Nhat';
                $prvInsertVals[] = 'NOW()';
                $prvInsertVals[] = 'NOW()';

                $stmtPrv = $db->prepare(
                    'INSERT INTO LIEN_HE_HOTRO (' . implode(', ', $prvInsertCols) . ') VALUES (' . implode(', ', $prvInsertVals) . ')'
                );
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    $candidate = 'PRV-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(2)));
                    try {
                        $prvParams = [
                            ':ticket'   => $candidate,
                            ':uid'      => $uid,
                            ':ho_ten'   => (string)($user['Ho_Ten'] ?? 'Khách hàng'),
                            ':email'    => (string)($user['Email'] ?? ''),
                            ':sdt'      => !empty($user['So_Dien_Thoai']) ? (string)$user['So_Dien_Thoai'] : null,
                            ':chu_de'   => 'Yêu cầu xóa / ẩn danh dữ liệu cá nhân (Luật 91/2025/QH15)',
                            ':noi_dung' => $ticketBody,
                        ];
                        if ($hasPrvCatCol) {
                            $prvParams[':phan_loai'] = 'du_lieu_ca_nhan';
                        }
                        if ($hasPrvPriCol) {
                            $prvParams[':muc_do_uu_tien'] = 'cao';
                        }
                        $stmtPrv->execute($prvParams);
                        $insertedTicket = $candidate;
                        break;
                    } catch (PDOException $ex) {
                        if ((string)$ex->getCode() === '23000') {
                            continue;
                        }
                        throw $ex;
                    }
                }
                if ($insertedTicket !== '') {
                    $privacyTicketCreated = $insertedTicket;
                    if (function_exists('boLogSecurityAudit')) {
                        boLogSecurityAudit($db, 'personal_data_erasure_request', 'info', $uid, currentUserRole(), 'Tạo yêu cầu xóa/ẩn danh dữ liệu cá nhân: ' . $insertedTicket);
                    }
                    $msgOk = 'Đã tiếp nhận yêu cầu xóa / ẩn danh dữ liệu cá nhân với mã theo dõi ' . $insertedTicket . '. Bộ phận bảo vệ dữ liệu sẽ kiểm tra và phản hồi theo quy định.';
                } else {
                    $msgErr = 'Không thể tạo mã theo dõi yêu cầu lúc này. Vui lòng thử lại sau.';
                }
            } catch (Throwable $e) {
                error_log('[BookingOne][ho-so] request_data_erasure error: ' . $e->getMessage());
                $msgErr = 'Không thể lưu yêu cầu xóa / ẩn danh dữ liệu lúc này. Vui lòng thử lại sau.';
            }
        }
    }
}

// Đọc tóm tắt Điểm thưởng & Hạng thành viên đồng bộ sổ cái (WR-AUTH-011)
$loyaltySummary = boGetUserLoyaltySummary($db, $uid);

// Đếm danh sách Hành khách đã lưu (WR-AUTH-012) để tạo lối tắt quản lý điền nhanh khi đặt phòng
$savedPassengersCount = 0;
try {
    $stPax = $db->prepare('SELECT COUNT(*) FROM HANH_KHACH_LUU WHERE Ma_Nguoi_Dung = :uid');
    $stPax->execute([':uid' => $uid]);
    $savedPassengersCount = (int)$stPax->fetchColumn();
} catch (Throwable $e) {
    $savedPassengersCount = 0;
}

$roleLabelMap = [
    'customer'    => 'Khách hàng',
    'hotel_admin' => 'Quản trị Khách sạn',
    'operator'    => 'Nhân viên Vận hành',
    'admin'       => 'Quản trị Hệ thống',
    'super_admin' => 'Quản trị Hệ thống',
];
$roleLabel = $roleLabelMap[(string)($user['Vai_Tro'] ?? '')] ?? (string)($user['Vai_Tro'] ?? '');
$authProviderLabel = match ((string)($user['Auth_Provider'] ?? 'local')) {
    'google' => 'Google (chưa thiết lập mật khẩu riêng)',
    'both'   => 'Email/Mật khẩu & Google',
    default  => 'Email & Mật khẩu',
};

// Resolve safe avatar URL (local validated file or strict https:// URL only — OAUTH-GAP-09)
$avatarUrl = '';
$rawAvatar = trim((string)($user['Anh_Dai_Dien'] ?? ''));
if ($rawAvatar !== '') {
    $normAv = str_replace('\\', '/', $rawAvatar);
    if (!str_contains($normAv, '..')
        && preg_match('#^assets/images/avatars/[a-zA-Z0-9._-]+$#', $normAv)
        && is_file(__DIR__ . '/' . $normAv)
    ) {
        $avatarUrl = asset($normAv);
    } elseif (preg_match('#^https://[^\s"\'<>]+$#i', $normAv)
        && filter_var($normAv, FILTER_VALIDATE_URL) !== false
    ) {
        $avatarUrl = $normAv;
    }
}
$userInitial      = mb_strtoupper(mb_substr(trim((string)($user['Ho_Ten'] ?? 'U')), 0, 1, 'UTF-8'), 'UTF-8') ?: 'U';
$dobDisplay       = ($hasNgaySinhCol && !empty($user['Ngay_Sinh'])) ? date('d/m/Y', strtotime((string)$user['Ngay_Sinh'])) : '—';
$addrDisplay      = ($hasDiaChiCol && trim((string)($user['Dia_Chi'] ?? '')) !== '') ? trim((string)$user['Dia_Chi']) : '—';
$usernameDisplay  = ($hasUsernameCol && trim((string)($user['Ten_Dang_Nhap'] ?? '')) !== '') ? trim((string)$user['Ten_Dang_Nhap']) : '—';
$lastPwChangeDisp = ($hasNgayDoiMkCol && !empty($user['Ngay_Doi_Mat_Khau'])) ? date('d/m/Y H:i', strtotime((string)$user['Ngay_Doi_Mat_Khau'])) : 'Chưa ghi nhận';

$pageTitle = 'Hồ sơ cá nhân – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content" id="mainContent">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-user-pen"></i> Hồ sơ cá nhân</h1>
    </div>

    <?php if ($isForcePw): ?>
    <div role="alert" style="background:#fffbeb;border:1.5px solid #f59e0b;border-radius:12px;padding:14px 16px;margin-bottom:16px;color:#92400e;font-size:13.8px;line-height:1.55;display:flex;align-items:flex-start;gap:12px">
        <i class="fa-solid fa-triangle-exclamation" style="color:#d97706;font-size:18px;margin-top:2px;flex-shrink:0"></i>
        <div>
            <strong style="display:block;margin-bottom:3px">Yêu cầu bắt buộc đổi mật khẩu</strong>
            Tài khoản của bạn đang sử dụng mật khẩu tạm thời hoặc được yêu cầu cập nhật bảo mật.
            Vui lòng đặt mật khẩu mới có <strong>tối thiểu 8 ký tự</strong> tại mục
            <a href="#passwordSection" style="color:#b45309;font-weight:700;text-decoration:underline">Đổi / Thiết lập mật khẩu bên dưới</a>.
        </div>
    </div>
    <?php endif; ?>

    <?php if ($msgOk): ?>
    <div class="alert-success">
        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
        <span><?= e($msgOk) ?></span>
        <?php if ($privacyTicketCreated !== ''): ?>
        <a href="<?= BASE_URL ?>ho-tro.php#my-support-tickets" style="margin-left:8px;font-weight:700;color:#15803D;text-decoration:underline">Theo dõi yêu cầu hỗ trợ</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($msgErr): ?>
    <div class="alert-error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($msgErr) ?></div>
    <?php endif; ?>

    <!-- Hạng thành viên, Điểm thưởng & Hành khách đã lưu (BookingOne Priority) -->
    <?php
    $boAllTiers = function_exists('boGetMemberTierConfig') ? boGetMemberTierConfig($db) : [];
    $boCurTierCode = strtolower((string)($loyaltySummary['tier_code'] ?? 'bronze'));
    $boTierDiscPct = (float)($loyaltySummary['tier_config']['ty_le_giam_gia'] ?? 0);
    $boTierDiscMax = (float)($loyaltySummary['tier_config']['giam_toi_da'] ?? 0);
    $boTierExtraHrs = (int)($loyaltySummary['tier_config']['gio_huy_mien_phi_them'] ?? 0);
    $boRedeemVndValue = (int)$loyaltySummary['available_points'] * (defined('BO_LOYALTY_REDEEM_VND_PER_POINT') ? (int)BO_LOYALTY_REDEEM_VND_PER_POINT : 100);
    ?>
    <div class="user-card" style="background:linear-gradient(135deg,#f8fbff 0%,#eef6ff 60%,#f0f9ff 100%);border:1px solid #bae6fd;padding:20px 22px">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap">
            <div style="display:flex;align-items:center;gap:14px;min-width:0">
                <div style="width:58px;height:58px;border-radius:16px;background:<?= e((string)$loyaltySummary['tier_badge_bg']) ?>;color:<?= e((string)$loyaltySummary['tier_color']) ?>;display:inline-flex;align-items:center;justify-content:center;font-size:25px;border:1.5px solid #cbd5e1;box-shadow:0 4px 12px rgba(15,23,42,.06);flex-shrink:0">
                    <i class="fa-solid <?= e((string)$loyaltySummary['tier_icon']) ?>"></i>
                </div>
                <div style="min-width:0">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <span style="font-size:11.5px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:#0284c7">Hạng thành viên hiện tại</span>
                        <span style="font-size:12px;font-weight:800;padding:3px 11px;border-radius:999px;background:<?= e((string)$loyaltySummary['tier_badge_bg']) ?>;color:<?= e((string)$loyaltySummary['tier_color']) ?>;border:1px solid #cbd5e1">
                            <i class="fa-solid <?= e((string)$loyaltySummary['tier_icon']) ?>"></i>
                            <?= e((string)$loyaltySummary['tier_name']) ?>
                        </span>
                    </div>
                    <div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-top:5px" class="bo-tabular">
                        <span style="font-size:26px;font-weight:800;color:#0f172a;line-height:1.15"><?= number_format((int)$loyaltySummary['available_points']) ?> <span style="font-size:14px;font-weight:600;color:#475569">điểm khả dụng</span></span>
                        <?php if ($boRedeemVndValue > 0): ?>
                        <span style="font-size:12.5px;font-weight:700;color:#0369a1;background:#e0f2fe;padding:2px 9px;border-radius:999px">≈ <?= formatPrice($boRedeemVndValue) ?> giảm trực tiếp</span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:12.5px;color:#475569;margin-top:5px;display:flex;gap:12px;flex-wrap:wrap" class="bo-tabular">
                        <span>Đã tích: <strong style="color:#16a34a">+<?= number_format((int)$loyaltySummary['earned_points']) ?></strong></span>
                        <span>Đã đổi: <strong style="color:#ea580c">-<?= number_format((int)$loyaltySummary['redeemed_points']) ?></strong></span>
                        <?php if ((int)$loyaltySummary['refunded_points'] > 0): ?>
                        <span>Hoàn hủy: <strong style="color:#2563eb">+<?= number_format((int)$loyaltySummary['refunded_points']) ?></strong></span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <a href="<?= BASE_URL ?>diem-thuong.php" class="btn btn-primary" style="font-size:13px;padding:8px 14px">
                    <i class="fa-solid fa-star"></i> Lịch sử điểm thưởng
                </a>
                <a href="<?= BASE_URL ?>hanh-khach.php" class="btn btn-outline" style="font-size:13px;padding:8px 14px;background:#fff">
                    <i class="fa-solid fa-users"></i> Hành khách đã lưu (<?= $savedPassengersCount ?>)
                </a>
            </div>
        </div>

        <!-- Quyền lợi đang mở khóa -->
        <div style="margin-top:14px;display:flex;flex-wrap:wrap;gap:8px">
            <span style="display:inline-flex;align-items:center;gap:6px;padding:5px 11px;border-radius:999px;background:#ffffff;border:1px solid #dbeafe;font-size:12px;font-weight:700;color:#1e293b">
                <i class="fa-solid fa-circle-check" style="color:#16a34a"></i> Tích 1 điểm / 10.000 VND
            </span>
            <?php if (!empty($loyaltySummary['tier_discount_active']) && $boTierDiscPct > 0): ?>
            <span style="display:inline-flex;align-items:center;gap:6px;padding:5px 11px;border-radius:999px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:12px;font-weight:700;color:#065f46">
                <i class="fa-solid fa-percent" style="color:#059669"></i> Giảm <?= e(rtrim(rtrim(number_format($boTierDiscPct, 2, '.', ''), '0'), '.')) ?>% giá phòng<?= $boTierDiscMax > 0 ? (' (tối đa ' . formatPrice($boTierDiscMax) . ')') : '' ?>
            </span>
            <?php endif; ?>
            <?php if (!empty($loyaltySummary['tier_cancel_policy_active']) && $boTierExtraHrs > 0): ?>
            <span style="display:inline-flex;align-items:center;gap:6px;padding:5px 11px;border-radius:999px;background:#eff6ff;border:1px solid #bfdbfe;font-size:12px;font-weight:700;color:#1d4ed8">
                <i class="fa-solid fa-clock-rotate-left" style="color:#2563eb"></i> Gia hạn +<?= $boTierExtraHrs ?> giờ hủy miễn phí
            </span>
            <?php endif; ?>
        </div>

        <?php if (!empty($boAllTiers)): ?>
        <!-- Lộ trình 4 hạng thành viên -->
        <div style="margin-top:14px;padding-top:14px;border-top:1px solid #dbeafe">
            <?php if (is_array($loyaltySummary['next_tier'] ?? null)): ?>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;color:#334155;margin-bottom:6px;gap:8px;flex-wrap:wrap" class="bo-tabular">
                <span>Tiến trình lên <strong><?= e((string)$loyaltySummary['next_tier']['ten_hien_thi']) ?></strong></span>
                <span>Còn thiếu <strong><?= number_format((int)$loyaltySummary['points_to_next_tier']) ?> điểm</strong></span>
            </div>
            <div style="background:#dbeafe;height:7px;border-radius:999px;overflow:hidden;margin-bottom:12px">
                <div style="background:linear-gradient(90deg,#0064D2,#0194F3);height:100%;width:<?= number_format((float)$loyaltySummary['progress_pct'], 1, '.', '') ?>%;border-radius:999px"></div>
            </div>
            <?php else: ?>
            <div style="font-size:12.5px;font-weight:700;color:#0369a1;margin-bottom:10px">
                <i class="fa-solid fa-gem"></i> Bạn đang ở hạng thành viên cao nhất của BookingOne!
            </div>
            <?php endif; ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:8px">
                <?php foreach ($boAllTiers as $tRow):
                    $tCode = strtolower((string)($tRow['ma_hang'] ?? 'bronze'));
                    $tMeta = boLoyaltyGetTierVisualMeta($tCode);
                    $isCur = ($tCode === $boCurTierCode);
                    $tDisc = (float)($tRow['ty_le_giam_gia'] ?? 0);
                ?>
                <div style="padding:9px 11px;border-radius:10px;background:<?= $isCur ? '#ffffff' : 'rgba(255,255,255,0.62)' ?>;border:<?= $isCur ? '1.5px solid #0064D2' : '1px solid #dbeafe' ?>;box-shadow:<?= $isCur ? '0 4px 12px rgba(0,100,210,.1)' : 'none' ?>">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:6px">
                        <span style="font-size:12.5px;font-weight:800;color:<?= e($tMeta['color']) ?>">
                            <i class="fa-solid <?= e($tMeta['icon']) ?>"></i> <?= e($tMeta['short_name']) ?>
                        </span>
                        <?php if ($isCur): ?>
                        <span style="font-size:10px;font-weight:800;padding:1px 6px;border-radius:999px;background:#0064D2;color:#fff">Hiện tại</span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:11.5px;color:#475569;margin-top:3px" class="bo-tabular">Từ <strong><?= number_format((int)($tRow['diem_toi_thieu'] ?? 0)) ?></strong> điểm</div>
                    <div style="font-size:11px;color:#0369a1;font-weight:700;margin-top:2px">
                        <?= $tDisc > 0 ? ('Giảm ' . e(rtrim(rtrim(number_format($tDisc, 2, '.', ''), '0'), '.')) . '% · +' . (int)($tRow['gio_huy_mien_phi_them'] ?? 0) . 'h hủy') : 'Tích & đổi điểm' ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Thông tin cơ bản -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-id-card"></i> Thông tin tài khoản</h2>
        <div style="display:flex;align-items:center;gap:16px;margin-bottom:18px;padding-bottom:16px;border-bottom:1px solid #f1f5f9;flex-wrap:wrap">
            <?php if ($avatarUrl !== ''): ?>
                <img src="<?= e($avatarUrl) ?>" alt="Ảnh đại diện <?= e($user['Ho_Ten']) ?>"
                     style="width:76px;height:76px;border-radius:50%;object-fit:cover;border:2px solid #bae6fd;box-shadow:0 4px 12px rgba(0,100,210,.16);flex-shrink:0">
            <?php else: ?>
                <div style="width:76px;height:76px;border-radius:50%;background:linear-gradient(135deg,#0064D2 0%,#0052AD 100%);color:#fff;font-size:28px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;box-shadow:0 4px 12px rgba(0,100,210,.2)">
                    <?= e($userInitial) ?>
                </div>
            <?php endif; ?>
            <div style="min-width:0">
                <div style="font-size:18px;font-weight:800;color:#0f172a"><?= e($user['Ho_Ten']) ?></div>
                <div style="font-size:13.5px;color:#64748b;margin-top:2px"><?= e($user['Email']) ?> · <?= e($roleLabel) ?></div>
            </div>
        </div>
        <div class="profile-info-grid">
            <div class="pi-item"><span>Họ tên</span><strong><?= e($user['Ho_Ten']) ?></strong></div>
            <div class="pi-item"><span>Email</span><strong><?= e($user['Email']) ?></strong></div>
            <?php if ($hasUsernameCol): ?>
            <div class="pi-item"><span>Tên đăng nhập</span><strong><?= e($usernameDisplay) ?></strong></div>
            <?php endif; ?>
            <div class="pi-item"><span>Số điện thoại</span><strong><?= e($user['So_Dien_Thoai'] ?: '—') ?></strong></div>
            <div class="pi-item"><span>Ngày sinh</span><strong><?= e($dobDisplay) ?></strong></div>
            <div class="pi-item"><span>Địa chỉ</span><strong><?= e($addrDisplay) ?></strong></div>
            <div class="pi-item"><span>Hạng thành viên</span><strong><?= e((string)$loyaltySummary['tier_name']) ?> (<?= number_format((int)$loyaltySummary['available_points']) ?> điểm)</strong></div>
            <div class="pi-item"><span>Vai trò</span><strong><?= e($roleLabel) ?></strong></div>
            <div class="pi-item"><span>Phương thức đăng nhập</span><strong><?= e($authProviderLabel) ?></strong></div>
            <?php if ($hasNgayDoiMkCol): ?>
            <div class="pi-item"><span>Đổi mật khẩu gần nhất</span><strong><?= e($lastPwChangeDisp) ?></strong></div>
            <?php endif; ?>
            <div class="pi-item"><span>Ngày tạo</span><strong><?= dateVN($user['Ngay_Tao']) ?></strong></div>
            <div class="pi-item"><span>Trạng thái</span>
                <span class="booking-status-badge <?= $user['Trang_Thai']==='active'?'status--done':'status--cancelled' ?>" style="display:inline-flex;align-items:center;gap:5px">
                    <i class="fa-solid <?= $user['Trang_Thai']==='active'?'fa-circle-check':'fa-ban' ?>" aria-hidden="true"></i>
                    <?= $user['Trang_Thai']==='active'?'Hoạt động':'Bị khóa' ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Form cập nhật thông tin -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-pen-to-square"></i> Cập nhật thông tin</h2>
        <form method="POST" action="" enctype="multipart/form-data" class="profile-form">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="update_profile">
            <div class="pf-grid">
                <div class="auth-field" style="grid-column:1 / -1">
                    <div id="avatarFieldLabel" style="font-size:13.5px;font-weight:600;color:#1e293b;margin-bottom:6px">
                        Ảnh đại diện <small style="color:#64748b;font-weight:400">(JPG, PNG, WEBP · tối đa 2 MB · tự động cắt vuông 256×256)</small>
                    </div>
                    <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;padding:12px 14px;border:1px dashed #cbd5e1;border-radius:10px;background:#f8fafc">
                        <div id="avatarPreviewWrap" style="width:56px;height:56px;border-radius:50%;overflow:hidden;flex-shrink:0;background:linear-gradient(135deg,#0064D2,#0052AD);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:800;font-size:20px;border:2px solid #e2e8f0">
                            <?php if ($avatarUrl !== ''): ?>
                                <img id="avatarPreviewImg" src="<?= e($avatarUrl) ?>" alt="Xem trước ảnh đại diện" style="width:100%;height:100%;object-fit:cover">
                            <?php else: ?>
                                <span id="avatarPreviewInitial"><?= e($userInitial) ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="bo-file-upload" style="flex:1;min-width:220px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                            <input type="file" id="avatar" name="avatar" class="sr-only" accept="image/jpeg,image/png,image/webp" aria-describedby="avatarFieldLabel">
                            <label for="avatar" class="bo-btn bo-btn--secondary bo-btn--sm" style="margin:0;cursor:pointer">
                                <i class="fa-solid fa-camera" aria-hidden="true"></i> Chọn ảnh đại diện
                            </label>
                            <span id="avatarFileName" class="bo-file-upload__name" style="font-size:13px;color:#64748b">Chưa chọn tệp nào</span>
                        </div>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="ho_ten">Họ và tên <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-user"></i>
                        <input type="text" id="ho_ten" name="ho_ten" maxlength="100"
                               value="<?= e($user['Ho_Ten']) ?>" required>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="profile_email">Email <small style="color:#64748b">(không thể thay đổi)</small></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-envelope"></i>
                        <input type="email" id="profile_email" value="<?= e($user['Email']) ?>" disabled
                               style="background:#f6f8fb;color:#64748b;cursor:not-allowed">
                    </div>
                </div>
                <?php if ($hasUsernameCol): ?>
                <div class="auth-field">
                    <label for="ten_dang_nhap">Tên đăng nhập <small style="color:#64748b">(tùy chọn · 3–60 ký tự)</small></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-at"></i>
                        <input type="text" id="ten_dang_nhap" name="ten_dang_nhap" maxlength="60"
                               pattern="[a-zA-Z0-9._\-]{3,60}"
                               value="<?= e((string)($user['Ten_Dang_Nhap'] ?? '')) ?>"
                               placeholder="vd: nguyen.van.a">
                    </div>
                </div>
                <?php endif; ?>
                <div class="auth-field">
                    <label for="so_dien_thoai">Số điện thoại</label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-phone"></i>
                        <input type="tel" id="so_dien_thoai" name="so_dien_thoai"
                               value="<?= e($user['So_Dien_Thoai'] ?? '') ?>"
                               placeholder="0901234567">
                    </div>
                </div>
                <div class="auth-field">
                    <label for="ngay_sinh">Ngày sinh</label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-cake-candles"></i>
                        <input type="date" id="ngay_sinh" name="ngay_sinh"
                               min="1900-01-01" max="<?= e(date('Y-m-d')) ?>"
                               value="<?= e((string)($user['Ngay_Sinh'] ?? '')) ?>">
                    </div>
                </div>
                <div class="auth-field" style="grid-column:1 / -1">
                    <label for="dia_chi">Địa chỉ liên hệ</label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-location-dot"></i>
                        <input type="text" id="dia_chi" name="dia_chi" maxlength="255"
                               value="<?= e((string)($user['Dia_Chi'] ?? '')) ?>"
                               placeholder="Số nhà, tên đường, phường/xã, quận/huyện, tỉnh/thành phố">
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:16px">
                <i class="fa-solid fa-floppy-disk"></i> Lưu thay đổi
            </button>
        </form>
    </div>

    <!-- Đổi / Thiết lập mật khẩu -->
    <div class="user-card" id="passwordSection"<?= $isForcePw ? ' style="border:1.5px solid #f59e0b;box-shadow:0 4px 16px rgba(245,158,11,.12)"' : '' ?>>
        <?php if ($isGoogleOnly): ?>
        <h2 class="user-card-title"><i class="fa-solid fa-lock"></i> Thiết lập mật khẩu cho tài khoản Google</h2>
        <div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;padding:12px 14px;margin-bottom:16px;color:#0369a1;font-size:13.5px;line-height:1.55">
            <i class="fa-brands fa-google"></i>
            Tài khoản của bạn được tạo qua <strong>Đăng nhập bằng Google</strong> nên chưa có mật khẩu riêng.
            Bạn có thể thiết lập mật khẩu ngay bên dưới mà không cần nhập mật khẩu hiện tại (liên kết Google vẫn được giữ nguyên).
        </div>
        <form method="POST" action="" class="profile-form">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="set_google_password">
            <div class="pf-grid">
                <div class="auth-field">
                    <label for="pw_new">Mật khẩu mới <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_new" name="pw_new" minlength="8" maxlength="128"
                               placeholder="Tối thiểu 8 ký tự" required>
                        <button type="button" class="auth-toggle-pw" data-toggle-pw="pw_new" aria-label="Hiện hoặc ẩn mật khẩu mới">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="pw_new2">Nhập lại mật khẩu mới <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_new2" name="pw_new2" minlength="8" maxlength="128"
                               placeholder="Nhập lại mật khẩu mới" required>
                        <button type="button" class="auth-toggle-pw" data-toggle-pw="pw_new2" aria-label="Hiện hoặc ẩn xác nhận mật khẩu">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:16px">
                <i class="fa-solid fa-key"></i> Thiết lập mật khẩu
            </button>
        </form>
        <?php else: ?>
        <h2 class="user-card-title"><i class="fa-solid fa-lock"></i> Đổi mật khẩu</h2>
        <form method="POST" action="" class="profile-form">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="change_password">
            <div class="pf-grid">
                <div class="auth-field">
                    <label for="pw_current">Mật khẩu hiện tại <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_current" name="pw_current"
                               placeholder="Nhập mật khẩu hiện tại" required>
                        <button type="button" class="auth-toggle-pw" data-toggle-pw="pw_current" aria-label="Hiện hoặc ẩn mật khẩu hiện tại">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="pw_new">Mật khẩu mới <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_new" name="pw_new" minlength="8" maxlength="128"
                               placeholder="Tối thiểu 8 ký tự" required>
                        <button type="button" class="auth-toggle-pw" data-toggle-pw="pw_new" aria-label="Hiện hoặc ẩn mật khẩu mới">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="auth-field">
                    <label for="pw_new2">Nhập lại mật khẩu mới <span class="req">*</span></label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-lock"></i>
                        <input type="password" id="pw_new2" name="pw_new2" minlength="8" maxlength="128"
                               placeholder="Nhập lại mật khẩu mới" required>
                        <button type="button" class="auth-toggle-pw" data-toggle-pw="pw_new2" aria-label="Hiện hoặc ẩn xác nhận mật khẩu">
                            <i class="fa-regular fa-eye"></i>
                        </button>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="margin-top:16px">
                <i class="fa-solid fa-key"></i> Đổi mật khẩu
            </button>
        </form>
        <?php endif; ?>
    </div>

    <!-- [BC177 W2-PRIV-01] Quyền dữ liệu cá nhân theo Luật Bảo vệ dữ liệu cá nhân 91/2025/QH15 -->
    <div class="user-card" id="privacyRightsCard" style="border:1px solid #CBD5E1">
        <h2 class="user-card-title"><i class="fa-solid fa-user-shield" aria-hidden="true"></i> Quyền dữ liệu cá nhân</h2>
        <p style="margin:0 0 16px;font-size:13.5px;color:#475569;line-height:1.6">
            Theo <strong>Luật Bảo vệ dữ liệu cá nhân (91/2025/QH15)</strong> và
            <a href="<?= BASE_URL ?>chinh-sach-bao-mat.php" style="color:#0064D2;font-weight:600;text-decoration:underline">Chính sách bảo mật</a>,
            bạn có quyền yêu cầu cung cấp bản sao dữ liệu cá nhân của mình hoặc gửi yêu cầu xóa / ẩn danh dữ liệu lưu trữ trên hệ thống.
        </p>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;align-items:start">
            <!-- 1. Tải bản sao dữ liệu cá nhân (JSON) -->
            <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:16px">
                <h3 style="margin:0 0 6px;font-size:15px;font-weight:700;color:#0F172A">
                    <i class="fa-solid fa-file-arrow-down" style="color:#0064D2;margin-right:6px" aria-hidden="true"></i>
                    Bản sao dữ liệu cá nhân
                </h3>
                <p style="margin:0 0 14px;font-size:13px;color:#475569;line-height:1.55">
                    Tải xuống tệp JSON (phiên bản v2, gồm 9 nhóm dữ liệu của riêng bạn): hồ sơ tài khoản, hành khách đã lưu (đã che số giấy tờ), lịch sử đặt phòng, yêu cầu đặt phòng, đánh giá đã gửi, lịch sử điểm thưởng, tin nhắn với khách sạn, yêu cầu hỗ trợ &amp; bảo mật và chỗ nghỉ yêu thích (không bao gồm mật khẩu hay mã xác thực bảo mật).
                </p>
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="action" value="export_personal_data">
                    <button type="submit" class="btn btn-primary" id="btnExportPersonalData" style="background:#0064D2;border-color:#0064D2;color:#FFFFFF;font-size:13.5px">
                        <i class="fa-solid fa-download" aria-hidden="true"></i> Tải bản sao dữ liệu cá nhân (JSON)
                    </button>
                </form>
            </div>

            <!-- 2. Gửi yêu cầu xóa / ẩn danh dữ liệu cá nhân -->
            <div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:10px;padding:16px">
                <h3 style="margin:0 0 6px;font-size:15px;font-weight:700;color:#991B1B">
                    <i class="fa-solid fa-user-slash" style="color:#B91C1C;margin-right:6px" aria-hidden="true"></i>
                    Yêu cầu xóa / ẩn danh dữ liệu cá nhân
                </h3>
                <p style="margin:0 0 12px;font-size:13px;color:#475569;line-height:1.55">
                    Yêu cầu được ghi nhận thành phiếu theo dõi để đội ngũ quản trị rà soát nghĩa vụ lưu giữ hóa đơn/đặt phòng theo pháp luật trước khi xóa hoặc ẩn danh dữ liệu.
                </p>
                <form method="POST" action="" id="privacyErasureForm">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="action" value="request_data_erasure">
                    <div style="margin-bottom:10px">
                        <label for="erasure_reason" style="display:block;font-size:12.5px;font-weight:600;color:#1E293B;margin-bottom:5px">
                            Lý do / phạm vi yêu cầu (tùy chọn)
                        </label>
                        <textarea id="erasure_reason" name="erasure_reason" rows="2" maxlength="1000"
                                  placeholder="Ví dụ: Đề nghị ẩn danh thông tin liên hệ sau khi hoàn tất lưu trú..."
                                  style="width:100%;padding:8px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;color:#0F172A;background:#FFFFFF;resize:vertical"></textarea>
                    </div>
                    <label for="confirm_erasure" style="display:flex;align-items:flex-start;gap:8px;font-size:12.5px;color:#1E293B;line-height:1.45;margin-bottom:12px;cursor:pointer">
                        <input type="checkbox" id="confirm_erasure" name="confirm_erasure" value="1" required style="margin-top:3px;flex-shrink:0">
                        <span>Tôi xác nhận muốn gửi yêu cầu xóa hoặc ẩn danh dữ liệu cá nhân gắn với tài khoản này và hiểu rằng một số chứng từ giao dịch có thể cần giữ lại theo quy định pháp luật.</span>
                    </label>
                    <button type="submit" class="btn" id="btnRequestDataErasure" style="background:#B91C1C;border:1px solid #B91C1C;color:#FFFFFF;font-size:13.5px;font-weight:600">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Gửi yêu cầu xóa / ẩn danh dữ liệu cá nhân
                    </button>
                </form>
            </div>
        </div>

        <div style="margin-top:14px;padding-top:12px;border-top:1px solid #E2E8F0;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;font-size:13px;color:#475569">
            <span><i class="fa-solid fa-circle-info" style="color:#0064D2;margin-right:5px" aria-hidden="true"></i> Bạn có thể theo dõi tiến độ xử lý các phiếu yêu cầu bảo mật tại Trung tâm hỗ trợ.</span>
            <a href="<?= BASE_URL ?>ho-tro.php#my-support-tickets" style="color:#0064D2;font-weight:700;text-decoration:none">
                Xem yêu cầu hỗ trợ của bạn <i class="fa-solid fa-arrow-right fa-xs" aria-hidden="true"></i>
            </a>
        </div>
    </div>

</main>
</div>
</div>
</div>
<script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
function togglePw(id,btn){
    var i=document.getElementById(id),ic=btn.querySelector('i');
    if(!i) return;
    i.type=i.type==='password'?'text':'password';
    if(ic) ic.className=i.type==='text'?'fa-regular fa-eye-slash':'fa-regular fa-eye';
}
function previewAvatarFile(input){
    var nameEl = document.getElementById('avatarFileName');
    if(!input || !input.files || !input.files[0]) {
        if(nameEl) nameEl.textContent = 'Chưa chọn tệp nào';
        return;
    }
    var file = input.files[0];
    if(file.size > 2 * 1024 * 1024){
        alert('Ảnh đại diện vượt quá dung lượng tối đa 2 MB.');
        input.value = '';
        if(nameEl) nameEl.textContent = 'Chưa chọn tệp nào';
        return;
    }
    if(nameEl) {
        nameEl.textContent = file.name;
        nameEl.style.color = '#0f172a';
    }
    var reader = new FileReader();
    reader.onload = function(e){
        var wrap = document.getElementById('avatarPreviewWrap');
        if(!wrap) return;
        wrap.innerHTML = '';
        var img = document.createElement('img');
        img.id = 'avatarPreviewImg';
        img.alt = 'Xem trước ảnh đại diện';
        img.src = String(e.target.result || '');
        img.style.width = '100%';
        img.style.height = '100%';
        img.style.objectFit = 'cover';
        wrap.appendChild(img);
    };
    reader.readAsDataURL(file);
}
document.addEventListener('DOMContentLoaded', function(){
    var avInput = document.getElementById('avatar');
    if(avInput){
        avInput.addEventListener('change', function(){ previewAvatarFile(avInput); });
    }
    document.querySelectorAll('.auth-toggle-pw[data-toggle-pw]').forEach(function(btn){
        btn.addEventListener('click', function(){
            togglePw(btn.getAttribute('data-toggle-pw'), btn);
        });
    });
});
</script>
<?php include 'includes/footer.php'; ?>
