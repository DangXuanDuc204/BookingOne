<?php
/**
 * [BC86.1.1] Nghiệp vụ Cẩm nang du lịch (CAM_NANG_DU_LICH) & Ưu đãi hợp lệ trên trang chủ.
 */

function getTravelGuideCategories(): array
{
    return [
        'diem_den'               => ['label' => 'Điểm đến', 'icon' => 'fa-map-location-dot'],
        'kinh_nghiem_chon_phong' => ['label' => 'Kinh nghiệm chọn phòng', 'icon' => 'fa-bed'],
        'meo_dat_phong'          => ['label' => 'Mẹo đặt phòng', 'icon' => 'fa-lightbulb'],
        'du_lich_gia_dinh'       => ['label' => 'Du lịch gia đình', 'icon' => 'fa-people-roof'],
    ];
}

/**
 * Lấy danh sách bài viết đã xuất bản (chỉ hiển thị bài Trang_Thai = 'xuat_ban').
 */
function getPublishedTravelGuides(PDO $db, string $category = '', int $limit = 8): array
{
    $limit = max(1, min(50, $limit));
    $cats  = getTravelGuideCategories();
    $where = "Trang_Thai = 'xuat_ban'";
    $params = [];
    if ($category !== '' && isset($cats[$category])) {
        $where .= " AND Chuyen_Muc = :cat";
        $params[':cat'] = $category;
    }
    try {
        $st = $db->prepare("
            SELECT Ma_Bai_Viet, Tieu_De, Slug, Chuyen_Muc, Tom_Tat, Anh_Dai_Dien, Nguon_Bai_Viet, Ngay_Xuat_Ban
            FROM   CAM_NANG_DU_LICH
            WHERE  {$where}
            ORDER  BY COALESCE(Ngay_Xuat_Ban, DATE(Ngay_Tao)) DESC, Ma_Bai_Viet DESC
            LIMIT  {$limit}
        ");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Lấy chi tiết 1 bài viết đã xuất bản theo Slug.
 */
function getPublishedTravelGuideBySlug(PDO $db, string $slug): ?array
{
    $slug = trim($slug);
    if ($slug === '') {
        return null;
    }
    try {
        $st = $db->prepare("
            SELECT *
            FROM   CAM_NANG_DU_LICH
            WHERE  Slug = :slug AND Trang_Thai = 'xuat_ban'
            LIMIT  1
        ");
        $st->execute([':slug' => $slug]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Lấy danh sách bài viết cho Admin (tất cả trạng thái).
 */
function getAllTravelGuidesForAdmin(PDO $db, string $status = ''): array
{
    $where = '';
    $params = [];
    if (in_array($status, ['nhap', 'xuat_ban'], true)) {
        $where = 'WHERE c.Trang_Thai = :st';
        $params[':st'] = $status;
    }
    try {
        $st = $db->prepare("
            SELECT c.*, u.Ho_Ten AS Ten_Nguoi_Tao
            FROM   CAM_NANG_DU_LICH c
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = c.Nguoi_Tao
            {$where}
            ORDER  BY c.Ma_Bai_Viet DESC
        ");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function validateAndStoreGuideImage(array $fileData): array
{
    $origName = basename(str_replace('\\', '/', trim((string)($fileData['name'] ?? ''))));
    $tmpPath  = (string)($fileData['tmp_name'] ?? '');
    $rawBytes = $fileData['raw_content'] ?? null;

    if ($origName === '') {
        return ['success' => false, 'message' => 'Tên file ảnh không hợp lệ.'];
    }
    if (preg_match('/\.(php\d*|phtml|phar|exe|bat|cmd|sh|js|html?|svg)$/i', $origName)) {
        return ['success' => false, 'message' => 'Từ chối định dạng file không an toàn.'];
    }
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    if (!isset($allowed[$ext])) {
        return ['success' => false, 'message' => 'Chỉ chấp nhận ảnh JPG, PNG hoặc WebP.'];
    }
    if ($rawBytes !== null && is_string($rawBytes)) {
        $bytes = $rawBytes;
    } elseif ($tmpPath !== '' && is_file($tmpPath) && is_readable($tmpPath)) {
        $bytes = (string)file_get_contents($tmpPath);
    } else {
        return ['success' => false, 'message' => 'Không đọc được file ảnh tải lên.'];
    }
    $size = strlen($bytes);
    if ($size < 32 || $size > 5 * 1024 * 1024) {
        return ['success' => false, 'message' => 'Kích thước ảnh phải từ 32 bytes đến 5 MB.'];
    }
    if (preg_match('/<\?php|<\?=|<script\b/i', substr($bytes, 0, 4096))) {
        return ['success' => false, 'message' => 'Phát hiện mã thực thi không hợp lệ trong ảnh.'];
    }
    $magicOk = false;
    if ($ext === 'png') {
        $magicOk = (strncmp($bytes, "\x89PNG\r\n\x1a\n", 8) === 0);
    } elseif ($ext === 'jpg' || $ext === 'jpeg') {
        $magicOk = (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0);
    } elseif ($ext === 'webp') {
        $magicOk = (strncmp($bytes, 'RIFF', 4) === 0 && substr($bytes, 8, 4) === 'WEBP');
    }
    if (!$magicOk) {
        return ['success' => false, 'message' => 'Nội dung ảnh không khớp với định dạng khai báo.'];
    }
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) {
            $mime = (string)@finfo_buffer($fi, $bytes);
            @finfo_close($fi);
            if ($mime !== '' && $mime !== $allowed[$ext]) {
                return ['success' => false, 'message' => "MIME thực tế ({$mime}) không khớp."];
            }
        }
    }
    $dir = dirname(__DIR__) . '/assets/images/guides';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $fname = 'guide_' . date('YmdHis') . '_' . substr(hash('sha256', $bytes), 0, 10) . '.' . $ext;
    if (file_put_contents($dir . '/' . $fname, $bytes) === false) {
        return ['success' => false, 'message' => 'Không thể lưu ảnh cẩm nang.'];
    }
    return ['success' => true, 'relative_path' => 'assets/images/guides/' . $fname];
}

/**
 * Admin / Operator tạo mới hoặc cập nhật bài viết Cẩm nang du lịch.
 */
function saveTravelGuideAdmin(PDO $db, int $actorId, string $actorRole, array $input, array $files = []): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator', 'nhan_vien'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền quản lý bài viết cẩm nang.'];
    }
    $id        = (int)($input['ma_bai_viet'] ?? 0);
    $tieuDe    = trim((string)($input['tieu_de'] ?? ''));
    $chuyenMuc = trim((string)($input['chuyen_muc'] ?? 'diem_den'));
    $tomTat    = trim((string)($input['tom_tat'] ?? ''));
    $noiDung   = trim((string)($input['noi_dung'] ?? ''));
    $anh       = trim((string)($input['anh_dai_dien'] ?? 'assets/images/hotels/hotel_01/cover.jpg'));
    $nguon     = trim((string)($input['nguon_bai_viet'] ?? 'Biên tập BookingOne'));
    $trangThai = trim((string)($input['trang_thai'] ?? 'nhap'));
    $ngayXB    = trim((string)($input['ngay_xuat_ban'] ?? '')) ?: ($trangThai === 'xuat_ban' ? date('Y-m-d') : null);

    $upImg = $files['anh_dai_dien_file'] ?? null;
    if (is_array($upImg) && (!empty($upImg['name']) || !empty($upImg['raw_content']))) {
        if (!isset($upImg['error']) || (int)$upImg['error'] === UPLOAD_ERR_OK) {
            $imgRes = validateAndStoreGuideImage($upImg);
            if (empty($imgRes['success'])) {
                return ['success' => false, 'http_status' => 400, 'message' => $imgRes['message'] ?? 'Ảnh tải lên không hợp lệ.'];
            }
            $anh = $imgRes['relative_path'];
        }
    }

    $cats = getTravelGuideCategories();
    if (!isset($cats[$chuyenMuc])) {
        $chuyenMuc = 'diem_den';
    }
    if (!in_array($trangThai, ['nhap', 'xuat_ban'], true)) {
        $trangThai = 'nhap';
    }
    if ($tieuDe === '' || $tomTat === '' || $noiDung === '') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tiêu đề, Tóm tắt và Nội dung không được để trống.'];
    }
    if ($nguon === '') {
        $nguon = 'Biên tập BookingOne';
    }

    $rawSlug = function_exists('_makeSlugKS') ? _makeSlugKS($tieuDe) : strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $tieuDe));
    $slug    = trim(str_replace('_', '-', (string)$rawSlug), '-') ?: ('cam-nang-' . time());

    if ($id > 0) {
        $stChk = $db->prepare("SELECT Ma_Bai_Viet FROM CAM_NANG_DU_LICH WHERE Slug = :sl AND Ma_Bai_Viet <> :id LIMIT 1");
        $stChk->execute([':sl' => $slug, ':id' => $id]);
        if ($stChk->fetchColumn()) {
            $slug .= '-' . $id;
        }
        $upd = $db->prepare("
            UPDATE CAM_NANG_DU_LICH
            SET Tieu_De = :td, Slug = :sl, Chuyen_Muc = :cm, Tom_Tat = :tt, Noi_Dung = :nd,
                Anh_Dai_Dien = :anh, Nguon_Bai_Viet = :ng, Trang_Thai = :st, Ngay_Xuat_Ban = :nxb
            WHERE Ma_Bai_Viet = :id
        ");
        $upd->execute([
            ':td' => $tieuDe, ':sl' => $slug, ':cm' => $chuyenMuc, ':tt' => mb_substr($tomTat, 0, 500, 'UTF-8'),
            ':nd' => $noiDung, ':anh' => $anh, ':ng' => $nguon, ':st' => $trangThai, ':nxb' => $ngayXB, ':id' => $id,
        ]);
        return ['success' => true, 'http_status' => 200, 'article_id' => $id, 'slug' => $slug, 'message' => "Đã cập nhật bài viết #{$id} ({$trangThai})."];
    }

    $stChk = $db->prepare("SELECT COUNT(*) FROM CAM_NANG_DU_LICH WHERE Slug = :sl");
    $stChk->execute([':sl' => $slug]);
    if ((int)$stChk->fetchColumn() > 0) {
        $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
    }
    $ins = $db->prepare("
        INSERT INTO CAM_NANG_DU_LICH (Tieu_De, Slug, Chuyen_Muc, Tom_Tat, Noi_Dung, Anh_Dai_Dien, Nguon_Bai_Viet, Trang_Thai, Ngay_Xuat_Ban, Nguoi_Tao)
        VALUES (:td, :sl, :cm, :tt, :nd, :anh, :ng, :st, :nxb, :uid)
    ");
    $ins->execute([
        ':td' => $tieuDe, ':sl' => $slug, ':cm' => $chuyenMuc, ':tt' => mb_substr($tomTat, 0, 500, 'UTF-8'),
        ':nd' => $noiDung, ':anh' => $anh, ':ng' => $nguon, ':st' => $trangThai, ':nxb' => $ngayXB, ':uid' => $actorId,
    ]);
    $newId = (int)$db->lastInsertId();
    return ['success' => true, 'http_status' => 200, 'article_id' => $newId, 'slug' => $slug, 'message' => "Đã tạo bài viết mới #{$newId} ({$trangThai})."];
}

function deleteTravelGuideAdmin(PDO $db, int $actorId, string $actorRole, int $id): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Admin / Super Admin mới được xóa bài viết.'];
    }
    if ($id <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã bài viết không hợp lệ.'];
    }
    $db->prepare("DELETE FROM CAM_NANG_DU_LICH WHERE Ma_Bai_Viet = ?")->execute([$id]);
    return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa bài viết #{$id}."];
}

/**
 * Lấy danh sách ưu đãi / mã giảm giá thật đang có hiệu lực trên trang chủ
 * (loại trừ mã DEMO, mã hết hạn/hết lượt, và CHỈ hiển thị khi BookingOne có ít nhất 1 khách sạn công khai đang mở đặt phòng trực tuyến).
 */
function getActivePublicPromotionsForHome(PDO $db, int $limit = 6): array
{
    $limit = max(1, min(12, $limit));
    try {
        $st = $db->query("
            SELECT mg.Ma_Giam_Gia, mg.Code, mg.Loai_Giam, mg.Gia_Tri_Giam, mg.Gia_Tri_Don_Toi_Thieu,
                   mg.So_Luong, mg.So_Lan_Da_Dung,
                   km.Ten_Khuyen_Mai, km.Mo_Ta, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc
            FROM   MA_GIAM_GIA mg
            JOIN   KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
            WHERE  mg.Trang_Thai = 'active'
              AND  km.Trang_Thai = 'active'
              AND  km.Ngay_Bat_Dau <= CURDATE()
              AND  km.Ngay_Ket_Thuc >= CURDATE()
              AND  UPPER(mg.Code) NOT LIKE 'DEMO%'
              AND  COALESCE(km.Mo_Ta, '') NOT LIKE '%Demo%'
              AND  (mg.So_Luong IS NULL OR mg.So_Lan_Da_Dung < mg.So_Luong)
              AND  EXISTS (
                    SELECT 1
                    FROM   KHACHSAN k
                    JOIN   DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
                    WHERE  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                      AND  k.Trang_Thai = 'active'
                      AND  dt.Trang_Thai = 'active'
                      AND  dt.Trang_Thai_Xac_Minh = 'da_xac_minh'
                      AND  dt.Duoc_Phep_Nhan_Booking = 1
                      AND  (mg.Ma_Khach_San IS NULL OR mg.Ma_Khach_San = k.Ma_Khach_San)
                   )
            ORDER  BY km.Ngay_Ket_Thuc ASC, mg.Ma_Giam_Gia ASC
            LIMIT  {$limit}
        ");
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}
