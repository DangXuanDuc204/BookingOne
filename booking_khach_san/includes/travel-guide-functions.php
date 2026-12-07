<?php
/**
 * [BC86.1.1 / BC172 SEC-P1-01 & SEC-P1-06] Nghiệp vụ Cẩm nang du lịch (CAM_NANG_DU_LICH)
 * & Ưu đãi hợp lệ trên trang chủ — kèm bộ lọc HTML an toàn chống Stored XSS và kiểm định ảnh chặt chẽ.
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
 * [BC172 SEC-P1-01] Kiểm tra và chuẩn hóa URL an toàn cho thẻ <a>, <img> và Anh_Dai_Dien.
 * Chặn tuyệt đối javascript:, vbscript:, data:, file:, phar:, protocol-relative // và path traversal.
 */
function boSanitizeTravelGuideUrl(string $rawUrl, bool $allowHash = false): string
{
    $url = trim($rawUrl);
    if ($url === '') {
        return '';
    }
    // Giải mã HTML entity và loại bỏ ký tự điều khiển ẩn dùng để vượt qua kiểm tra scheme
    $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $normalizedForCheck = preg_replace('/[\x00-\x20\x7F]+/', '', $decoded) ?? '';
    if ($normalizedForCheck === '' || strpos($normalizedForCheck, '\\') !== false) {
        return '';
    }
    if ($allowHash && $normalizedForCheck[0] === '#') {
        return preg_match('/^#[a-zA-Z0-9_\-]+$/', $normalizedForCheck) ? $normalizedForCheck : '';
    }
    // Chặn protocol-relative URL (//evil.com)
    if (strpos($normalizedForCheck, '//') === 0) {
        return '';
    }
    // Nếu có dấu ":" trước dấu "/" đầu tiên thì bắt buộc phải là http:// hoặc https://
    if (preg_match('/^([a-zA-Z][a-zA-Z0-9+\-.]*):/', $normalizedForCheck, $m)) {
        $scheme = strtolower($m[1]);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        return filter_var($decoded, FILTER_VALIDATE_URL) !== false ? $decoded : '';
    }
    // Đường dẫn tương đối an toàn (không chứa ..)
    if (strpos($normalizedForCheck, '..') !== false) {
        return '';
    }
    return $decoded;
}

/**
 * Kiểm tra an toàn riêng cho trường Anh_Dai_Dien của bài viết cẩm nang.
 */
function boIsValidGuideCoverPath(string $path): bool
{
    $trimmed = trim($path);
    if ($trimmed === '') {
        return false;
    }
    $clean = boSanitizeTravelGuideUrl($trimmed, false);
    if ($clean === '') {
        return false;
    }
    if (preg_match('#^https?://#i', $clean)) {
        return filter_var($clean, FILTER_VALIDATE_URL) !== false;
    }
    // Đường dẫn nội bộ chỉ chấp nhận trong assets/images/ (không chứa traversal hay ký tự lạ)
    return (bool)preg_match('#^assets/images/[a-zA-Z0-9/_\.\-]+$#', $clean)
        && strpos($clean, '..') === false;
}

/**
 * [BC172 SEC-P1-01] Bộ lọc HTML an toàn theo whitelist (allowlist) chống Stored XSS.
 * - Loại bỏ hoàn toàn <script>, <iframe>, <object>, <embed>, <style>, <svg>, <form>, <math>, <template>...
 * - Loại bỏ mọi thuộc tính sự kiện on* (onclick, onerror, onload...), style, srcdoc, formaction...
 * - Loại bỏ mọi URI javascript:/vbscript:/data: trong href/src.
 * - Giữ nguyên định dạng ngữ nghĩa an toàn: <p><br><b><strong><i><em><u><ul><ol><li><h2><h3><h4><blockquote><a><img>.
 */
function boSanitizeTravelGuideHtml(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    // Xóa bỏ sớm các khối thẻ nguy hiểm kèm nội dung bên trong
    $html = preg_replace(
        '#<(script|style|iframe|object|embed|applet|svg|math|template|noscript|form)\b[^>]*>.*?</\1>#is',
        '',
        $html
    ) ?? '';
    $html = preg_replace(
        '#<(script|style|iframe|object|embed|applet|svg|math|template|form|input|button|textarea|select|meta|link|base)\b[^>]*/?>#is',
        '',
        $html
    ) ?? '';

    $allowedTags = [
        'p'          => [],
        'br'         => [],
        'b'          => [],
        'strong'     => [],
        'i'          => [],
        'em'         => [],
        'u'          => [],
        'ul'         => [],
        'ol'         => [],
        'li'         => [],
        'h2'         => [],
        'h3'         => [],
        'h4'         => [],
        'blockquote' => [],
        'a'          => ['href', 'title', 'target', 'rel'],
        'img'        => ['src', 'alt', 'title', 'loading'],
    ];

    $dropEntireTags = ['script', 'style', 'iframe', 'object', 'embed', 'applet', 'svg', 'math', 'template', 'form', 'head', 'meta', 'link', 'base'];

    if (!class_exists('DOMDocument')) {
        // Fallback an toàn khi máy chủ thiếu ext-dom
        $stripped = strip_tags($html, '<p><br><b><strong><i><em><u><ul><ol><li><h2><h3><h4><blockquote><a><img>');
        $stripped = preg_replace('/\s+on[a-z0-9_\-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $stripped) ?? '';
        $stripped = preg_replace('/\b(href|src)\s*=\s*(["\']?)\s*(?:javascript|vbscript|data):[^"\'>\s]*\2/i', '', $stripped) ?? '';
        return trim($stripped);
    }

    $prevUseErrors = libxml_use_internal_errors(true);
    try {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="bo-san-root">'
            . $html
            . '</div></body></html>';

        $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
        $dom->loadHTML($wrapped, $flags);

        $root = $dom->getElementById('bo-san-root');
        if (!$root) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $sanitizeNode = null;
        $sanitizeNode = static function (DOMNode $node) use (&$sanitizeNode, $allowedTags, $dropEntireTags): void {
            // Duyệt bản sao danh sách con để có thể xóa/thay thế an toàn
            $children = [];
            foreach ($node->childNodes as $child) {
                $children[] = $child;
            }

            foreach ($children as $child) {
                if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                    $node->removeChild($child);
                    continue;
                }
                if ($child->nodeType !== XML_ELEMENT_NODE) {
                    continue;
                }

                $tag = strtolower($child->nodeName);

                // Xóa cả thẻ lẫn nội dung với các phần tử thực thi/nhúng nguy hiểm
                if (in_array($tag, $dropEntireTags, true)) {
                    $node->removeChild($child);
                    continue;
                }

                // Xử lý đệ quy các node con trước
                $sanitizeNode($child);

                // Nếu thẻ không nằm trong allowlist -> giữ lại nội dung text/thẻ con hợp lệ, gỡ vỏ thẻ
                if (!array_key_exists($tag, $allowedTags)) {
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }

                // Lọc thuộc tính theo allowlist nghiêm ngặt
                $permittedAttrs = $allowedTags[$tag];
                $attrsToRemove  = [];
                if ($child->hasAttributes()) {
                    foreach ($child->attributes as $attr) {
                        $attrName = strtolower($attr->nodeName);
                        if (strpos($attrName, 'on') === 0 || !in_array($attrName, $permittedAttrs, true)) {
                            $attrsToRemove[] = $attr->nodeName;
                        }
                    }
                }
                foreach ($attrsToRemove as $attrName) {
                    if ($child instanceof DOMElement) {
                        $child->removeAttribute($attrName);
                    }
                }

                if ($child instanceof DOMElement) {
                    if ($tag === 'a') {
                        if ($child->hasAttribute('href')) {
                            $safeHref = boSanitizeTravelGuideUrl($child->getAttribute('href'), true);
                            if ($safeHref === '') {
                                $child->removeAttribute('href');
                            } else {
                                $child->setAttribute('href', $safeHref);
                            }
                        }
                        if ($child->hasAttribute('target')) {
                            if (strtolower(trim($child->getAttribute('target'))) === '_blank') {
                                $child->setAttribute('target', '_blank');
                                $child->setAttribute('rel', 'noopener noreferrer');
                            } else {
                                $child->removeAttribute('target');
                            }
                        } elseif ($child->hasAttribute('rel')) {
                            $child->setAttribute('rel', 'noopener noreferrer');
                        }
                    } elseif ($tag === 'img') {
                        $safeSrc = $child->hasAttribute('src')
                            ? boSanitizeTravelGuideUrl($child->getAttribute('src'), false)
                            : '';
                        if ($safeSrc === '') {
                            $node->removeChild($child);
                            continue;
                        }
                        $child->setAttribute('src', $safeSrc);
                        if (!$child->hasAttribute('loading')) {
                            $child->setAttribute('loading', 'lazy');
                        } else {
                            $child->setAttribute('loading', 'lazy');
                        }
                    }
                }
            }
        };

        $sanitizeNode($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return trim($out);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);
    }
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
    if (isset($fileData['error']) && (int)$fileData['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'message' => 'Tải ảnh thất bại (mã lỗi upload: ' . (int)$fileData['error'] . ').'];
    }

    $origName = basename(str_replace('\\', '/', trim((string)($fileData['name'] ?? ''))));
    $tmpPath  = (string)($fileData['tmp_name'] ?? '');
    $rawBytes = $fileData['raw_content'] ?? null;

    if ($origName === '') {
        return ['success' => false, 'message' => 'Tên file ảnh không hợp lệ.'];
    }
    if (preg_match('/\.(php\d*|phtml|phar|exe|bat|cmd|sh|js|html?|svg|cgi|pl|py)$/i', $origName)) {
        return ['success' => false, 'message' => 'Từ chối định dạng file không an toàn.'];
    }
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $allowedImageTypes = [
        'jpg'  => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG,
        'png'  => IMAGETYPE_PNG,
        'webp' => IMAGETYPE_WEBP,
    ];
    if (!isset($allowed[$ext])) {
        return ['success' => false, 'message' => 'Chỉ chấp nhận ảnh JPG, PNG hoặc WebP.'];
    }

    if ($rawBytes !== null && is_string($rawBytes)) {
        $bytes = $rawBytes;
    } elseif ($tmpPath !== '' && is_file($tmpPath) && is_readable($tmpPath)) {
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpPath)) {
            return ['success' => false, 'message' => 'Nguồn tệp tải lên không hợp lệ.'];
        }
        $bytes = (string)file_get_contents($tmpPath);
    } else {
        return ['success' => false, 'message' => 'Không đọc được file ảnh tải lên.'];
    }

    $size = strlen($bytes);
    if ($size < 32 || $size > 5 * 1024 * 1024) {
        return ['success' => false, 'message' => 'Kích thước ảnh phải từ 32 bytes đến 5 MB.'];
    }
    if (preg_match('/<\?php|<\?=|<script\b/i', substr($bytes, 0, 8192))) {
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

    // [BC172 SEC-P1-06] Bắt buộc kiểm tra MIME thực tế bằng finfo_open(FILEINFO_MIME_TYPE)
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if (!$fi) {
            return ['success' => false, 'message' => 'Không thể khởi tạo bộ kiểm định MIME ảnh.'];
        }
        $mime = ($tmpPath !== '' && is_file($tmpPath) && $rawBytes === null)
            ? (string)@finfo_file($fi, $tmpPath)
            : (string)@finfo_buffer($fi, $bytes);
        @finfo_close($fi);
        $allowedMimes = array_values(array_unique(array_values($allowed)));
        if ($mime === '' || !in_array($mime, $allowedMimes, true) || $mime !== $allowed[$ext]) {
            return ['success' => false, 'message' => "Định dạng MIME thực tế ({$mime}) không hợp lệ hoặc không khớp đuôi tệp."];
        }
    }

    $imgInfo = @getimagesizefromstring($bytes);
    if (!is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
        return ['success' => false, 'message' => 'Tệp tải lên không phải hình ảnh hợp lệ.'];
    }
    if ((int)$imgInfo[0] > 4096 || (int)$imgInfo[1] > 4096) {
        return ['success' => false, 'message' => 'Kích thước ảnh vượt quá giới hạn 4096×4096 pixels.'];
    }
    if ((int)($imgInfo[2] ?? 0) !== $allowedImageTypes[$ext]) {
        return ['success' => false, 'message' => 'Loại hình ảnh thực tế không khớp với phần mở rộng tệp.'];
    }

    // [BC174 WR-NFR-002] Bắt buộc giải mã và mã hóa lại điểm ảnh bằng GD để loại bỏ hoàn toàn EXIF / metadata / polyglot payload
    if (!extension_loaded('gd')) {
        return ['success' => false, 'message' => 'Máy chủ chưa kích hoạt thư viện GD để xử lý an toàn ảnh tải lên.'];
    }
    $imgW   = (int)$imgInfo[0];
    $imgH   = (int)$imgInfo[1];
    $srcImg = @imagecreatefromstring($bytes);
    if ($srcImg === false) {
        return ['success' => false, 'message' => 'Không thể giải mã dữ liệu hình ảnh bằng GD. Tệp có thể bị hỏng hoặc không hợp lệ.'];
    }
    $cleanImg = @imagecreatetruecolor($imgW, $imgH);
    if ($cleanImg === false) {
        @imagedestroy($srcImg);
        return ['success' => false, 'message' => 'Không thể khởi tạo bộ đệm xử lý ảnh trên máy chủ.'];
    }
    if ($ext === 'png' || $ext === 'webp') {
        imagealphablending($cleanImg, false);
        imagesavealpha($cleanImg, true);
        $transparent = imagecolorallocatealpha($cleanImg, 0, 0, 0, 127);
        imagefilledrectangle($cleanImg, 0, 0, $imgW, $imgH, $transparent);
    }
    imagecopy($cleanImg, $srcImg, 0, 0, 0, 0, $imgW, $imgH);
    @imagedestroy($srcImg);

    $canonicalExt = ($ext === 'jpeg') ? 'jpg' : $ext;
    ob_start();
    $encodedOk = match ($canonicalExt) {
        'jpg'  => @imagejpeg($cleanImg, null, 88),
        'png'  => @imagepng($cleanImg, null, 6),
        'webp' => function_exists('imagewebp') ? @imagewebp($cleanImg, null, 88) : false,
        default => false,
    };
    $cleanBytes = ob_get_clean();
    @imagedestroy($cleanImg);

    if (!$encodedOk || !is_string($cleanBytes) || strlen($cleanBytes) < 32) {
        return ['success' => false, 'message' => 'Không thể mã hóa lại ảnh cẩm nang an toàn bằng GD.'];
    }

    $dir = dirname(__DIR__) . '/assets/images/guides';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $fname = 'guide_' . date('YmdHis') . '_' . substr(hash('sha256', $cleanBytes), 0, 10) . '.' . $canonicalExt;
    if (file_put_contents($dir . '/' . $fname, $cleanBytes) === false) {
        return ['success' => false, 'message' => 'Không thể lưu ảnh cẩm nang.'];
    }
    return ['success' => true, 'relative_path' => 'assets/images/guides/' . $fname, 'gd_reencoded' => true];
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
    $noiDungRaw = trim((string)($input['noi_dung'] ?? ''));
    $noiDung   = boSanitizeTravelGuideHtml($noiDungRaw);
    $anhInput  = trim((string)($input['anh_dai_dien'] ?? ''));
    $anh       = $anhInput !== '' ? $anhInput : 'assets/images/destinations/bc178_dest_hoi_an.jpg';
    $nguon     = trim((string)($input['nguon_bai_viet'] ?? 'Biên tập BookingOne'));
    $trangThai = trim((string)($input['trang_thai'] ?? 'nhap'));
    $ngayXB    = trim((string)($input['ngay_xuat_ban'] ?? '')) ?: ($trangThai === 'xuat_ban' ? date('Y-m-d') : null);

    // Kiểm tra và từ chối mọi lỗi upload không phải UPLOAD_ERR_OK / UPLOAD_ERR_NO_FILE
    $upImg = $files['anh_dai_dien_file'] ?? null;
    if (is_array($upImg)) {
        $uploadErr = isset($upImg['error']) ? (int)$upImg['error'] : UPLOAD_ERR_OK;
        if ($uploadErr !== UPLOAD_ERR_OK && $uploadErr !== UPLOAD_ERR_NO_FILE) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Tải ảnh đại diện thất bại (mã lỗi upload: ' . $uploadErr . ').'];
        }
        if ($uploadErr === UPLOAD_ERR_OK && (!empty($upImg['name']) || !empty($upImg['raw_content']))) {
            $imgRes = validateAndStoreGuideImage($upImg);
            if (empty($imgRes['success'])) {
                return ['success' => false, 'http_status' => 400, 'message' => $imgRes['message'] ?? 'Ảnh tải lên không hợp lệ.'];
            }
            $anh = $imgRes['relative_path'];
        }
    }

    // Từ chối scheme không an toàn trên đường dẫn ảnh đại diện (javascript:, data:, vbscript:, traversal...)
    if (!boIsValidGuideCoverPath($anh)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Đường dẫn ảnh đại diện không hợp lệ hoặc sử dụng giao thức không an toàn.'];
    }

    $cats = getTravelGuideCategories();
    if (!isset($cats[$chuyenMuc])) {
        $chuyenMuc = 'diem_den';
    }
    if (!in_array($trangThai, ['nhap', 'xuat_ban'], true)) {
        $trangThai = 'nhap';
    }
    if ($tieuDe === '' || $tomTat === '' || $noiDung === '') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tiêu đề, Tóm tắt và Nội dung hợp lệ không được để trống.'];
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
