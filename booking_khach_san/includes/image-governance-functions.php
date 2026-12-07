<?php
/**
 * booking_khach_san/includes/image-governance-functions.php
 * [BC174 Stage 2B — IMG-GOV-P1-01 / IMG-GOV-P1-02 / Section XIII]
 *
 * Trung tâm quản trị bản quyền hình ảnh (`QUAN_TRI_BAN_QUYEN_ANH`) & phát hiện ảnh trùng SHA-256:
 * - Cưỡng chế chặn tuyệt đối (HTTP 422 + SECURITY_AUDIT_LOG 'IMAGE_COMMERCIAL_PROMOTION_BLOCKED')
 *   mọi yêu cầu gán `commercial_verified` / `Da_Xac_Minh_Thuong_Mai = 1` hoặc
 *   `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1` nếu ảnh thuộc nhóm `academic_reference_unlicensed`,
 *   `demo_seed`, `cc_attribution_required`, `cc0_public_domain`, thiếu chứng từ hợp đồng đối tác
 *   tồn tại trong `storage_secure_partner_docs/`, hoặc nằm trong nhóm trùng lặp SHA-256 liên khách sạn
 *   chưa xử lý.
 * - Cung cấp thống kê trực tiếp từ `QUAN_TRI_BAN_QUYEN_ANH`, danh sách nhóm trùng SHA-256 công khai
 *   và các thao tác vệ sinh dữ liệu có kiểm soát quyền Admin Tổng.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (!function_exists('boLogSecurityAudit') && is_file(__DIR__ . '/rate-limit-functions.php')) {
    require_once __DIR__ . '/rate-limit-functions.php';
}

if (!defined('BO_IMG_GOV_DUP_DISCLAIMER')) {
    define(
        'BO_IMG_GOV_DUP_DISCLAIMER',
        '[Ảnh tham khảo nội bộ đồ án — ảnh dùng chung giữa các khách sạn tham khảo, chưa xác thực bản quyền thương mại]'
    );
}

if (!defined('BO_IMG_GOV_POLICY_VERSION')) {
    define('BO_IMG_GOV_POLICY_VERSION', '2.4-bc178');
}

/**
 * [BC177 Governance v2.3] Nhãn tiếng Việt & trạng thái cưỡng chế pháp y ảnh (`QUAN_TRI_BAN_QUYEN_ANH.Phan_Loai_Phap_Y`).
 * Các nhóm phi ảnh thật (`GENERATED_GRAPHIC`, `AI_GENERATED_IMAGE`, `CGI_RENDER`, `WIREFRAME`, `DESTINATION_PHOTO`, `WRONG_PROPERTY`)
 * bị cấm tuyệt đối trên ảnh bìa khách sạn & ảnh hạng phòng hiển thị cho khách hàng, đồng thời bị khóa cứng GUARD 1E (HTTP 422).
 * Các nhóm ảnh chụp thật minh họa dùng chung (`REAL_GENERIC_ROOM_PHOTO`, `REAL_GENERIC_HOTEL_PHOTO`) được phép dùng kèm chú thích
 * minh bạch và luôn bị khóa cứng GUARD 1E (HTTP 422, `commercial_verified = 0`).
 */
function boGetImageForensicClassLabels(): array
{
    return [
        'REAL_PROPERTY_PHOTO'      => ['label' => 'Ảnh chụp thật cơ sở lưu trú',       'cls' => 'ha-badge--green',  'commercial_blocked' => false, 'prohibited_on_active' => false],
        'REAL_ROOM_PHOTO'          => ['label' => 'Ảnh chụp thật phòng khách sạn',     'cls' => 'ha-badge--green',  'commercial_blocked' => false, 'prohibited_on_active' => false],
        'REAL_GENERIC_ROOM_PHOTO'  => ['label' => 'Ảnh chụp thật minh họa loại phòng', 'cls' => 'ha-badge--cyan',   'commercial_blocked' => true,  'prohibited_on_active' => false],
        'REAL_GENERIC_HOTEL_PHOTO' => ['label' => 'Ảnh chụp thật minh họa chỗ nghỉ',   'cls' => 'ha-badge--amber',  'commercial_blocked' => true,  'prohibited_on_active' => false],
        'REAL_AMENITY_PHOTO'       => ['label' => 'Ảnh chụp thật tiện ích / không gian','cls' => 'ha-badge--blue',  'commercial_blocked' => false, 'prohibited_on_active' => false],
        'DESTINATION_PHOTO'        => ['label' => 'Ảnh điểm đến du lịch',              'cls' => 'ha-badge--purple', 'commercial_blocked' => true,  'prohibited_on_active' => true],
        'GENERATED_GRAPHIC'        => ['label' => 'Đồ họa vẽ (Cấm KS/Phòng)',          'cls' => 'ha-badge--red',    'commercial_blocked' => true,  'prohibited_on_active' => true],
        'AI_GENERATED_IMAGE'       => ['label' => 'Ảnh sinh bằng AI (Cấm KS/Phòng)',   'cls' => 'ha-badge--red',    'commercial_blocked' => true,  'prohibited_on_active' => true],
        'CGI_RENDER'               => ['label' => 'Ảnh dựng 3D/CGI (Cấm KS/Phòng)',    'cls' => 'ha-badge--red',    'commercial_blocked' => true,  'prohibited_on_active' => true],
        'WIREFRAME'                => ['label' => 'Khung Wireframe (Cấm KS/Phòng)',    'cls' => 'ha-badge--red',    'commercial_blocked' => true,  'prohibited_on_active' => true],
        'WRONG_PROPERTY'           => ['label' => 'Ảnh sai đối tượng (Không dùng)',    'cls' => 'ha-badge--red',    'commercial_blocked' => true,  'prohibited_on_active' => true],
    ];
}

/**
 * [BC177 Governance v2.3] Kiểm tra một bản ghi `QUAN_TRI_BAN_QUYEN_ANH` có thuộc diện khóa cứng GUARD 1E (HTTP 422) hay không.
 */
function boIsGuard1EBlockedAsset(string $assetRole, string $forensicClass, string $normPath = ''): bool
{
    $role = strtolower(trim($assetRole));
    $fc   = strtoupper(trim($forensicClass));
    $path = ltrim(str_replace('\\', '/', trim($normPath)), '/');

    $blockedRoles = ['shared_room_illustration', 'shared_bed_illustration', 'illustrative_hotel_cover'];
    if (in_array($role, $blockedRoles, true)) {
        return true;
    }
    $blockedForensics = [
        'GENERATED_GRAPHIC',
        'AI_GENERATED_IMAGE',
        'CGI_RENDER',
        'WIREFRAME',
        'DESTINATION_PHOTO',
        'WRONG_PROPERTY',
        'REAL_GENERIC_ROOM_PHOTO',
        'REAL_GENERIC_HOTEL_PHOTO',
    ];
    if ($fc !== '' && (in_array($fc, $blockedForensics, true) || str_starts_with($fc, 'REAL_GENERIC_'))) {
        return true;
    }
    if ($path !== '' && str_starts_with($path, 'assets/images/room_library/')) {
        return true;
    }
    return false;
}

/**
 * [BC177 Governance v2.3] Nhãn tiếng Việt cho 8 vai trò ảnh (`QUAN_TRI_BAN_QUYEN_ANH.Vai_Tro_Anh`).
 */
function boGetImageAssetRoleLabels(): array
{
    return [
        'hotel_cover'              => ['label' => 'Ảnh bìa khách sạn (duy nhất)',        'cls' => 'ha-badge--blue',   'commercial_blocked_role' => false],
        'illustrative_hotel_cover' => ['label' => 'Ảnh bìa chụp thật minh họa (422)',    'cls' => 'ha-badge--amber',  'commercial_blocked_role' => true],
        'hotel_gallery'            => ['label' => 'Ảnh không gian khách sạn',            'cls' => 'ha-badge--slate',  'commercial_blocked_role' => false],
        'real_room_photo'          => ['label' => 'Ảnh phòng thực tế',                   'cls' => 'ha-badge--green',  'commercial_blocked_role' => false],
        'shared_room_illustration' => ['label' => 'Thư viện ảnh thật loại phòng (422)',  'cls' => 'ha-badge--cyan',   'commercial_blocked_role' => true],
        'shared_bed_illustration'  => ['label' => 'Thư viện ảnh thật giường/tắm (422)',  'cls' => 'ha-badge--cyan',   'commercial_blocked_role' => true],
        'destination_banner'       => ['label' => 'Ảnh banner điểm đến',                 'cls' => 'ha-badge--purple', 'commercial_blocked_role' => false],
        'ui_asset'                 => ['label' => 'Tài nguyên giao diện',                'cls' => 'ha-badge--slate',  'commercial_blocked_role' => false],
    ];
}

/**
 * [BC176 Governance v2.2] Tính khoảng cách Hamming giữa hai mã băm cảm nhận 64-bit dạng hex 16 ký tự (dHash/pHash).
 * Trả về 65 nếu một trong hai chuỗi không hợp lệ.
 */
function boHexHammingDistance64(?string $hex1, ?string $hex2): int
{
    $a = strtolower(trim((string)$hex1));
    $b = strtolower(trim((string)$hex2));
    if (strlen($a) !== 16 || strlen($b) !== 16 || !ctype_xdigit($a) || !ctype_xdigit($b)) {
        return 65;
    }
    static $pop4 = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];
    $dist = 0;
    for ($i = 0; $i < 16; $i++) {
        $xor = hexdec($a[$i]) ^ hexdec($b[$i]);
        $dist += $pop4[$xor];
    }
    return $dist;
}

/**
 * [BC176 Governance v2.2] Kiểm toán tính duy nhất 100% ảnh bìa khách sạn trên toàn bộ danh mục (SHA-256 + dHash/pHash <= 6).
 */
function boGetHotelCoverUniquenessAudit(PDO $db, int $hammingThreshold = 6): array
{
    $hammingThreshold = max(0, min(16, $hammingThreshold));
    $out = [
        'policy_version'          => BO_IMG_GOV_POLICY_VERSION,
        'hamming_threshold'       => $hammingThreshold,
        'total_hotels'            => 0,
        'public_hotels'           => 0,
        'non_public_hotels'       => 0,
        'total_covers_audited'    => 0,
        'hotels_missing_cover'    => 0,
        'sha256_duplicate_groups' => 0,
        'sha256_duplicate_list'   => [],
        'dhash_near_dup_pairs'    => 0,
        'phash_near_dup_pairs'    => 0,
        'combined_near_dup_pairs' => 0,
        'near_dup_pairs_sample'   => [],
        'is_clean'                => true,
    ];

    try {
        $sql = "
            SELECT k.Ma_Khach_San,
                   k.Ten_Khach_San,
                   k.Trang_Thai,
                   COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                   ak.Ma_Anh,
                   ak.Duong_Dan_Anh,
                   q.Ma_Ban_Quyen,
                   q.Vai_Tro_Anh,
                   q.Sha256_Hash,
                   q.Dhash_64,
                   q.Phash_64
            FROM KHACHSAN k
            LEFT JOIN ANH_KHACHSAN ak
                   ON ak.Ma_Anh = (
                       SELECT ak2.Ma_Anh
                       FROM ANH_KHACHSAN ak2
                       WHERE ak2.Ma_Khach_San = k.Ma_Khach_San
                       ORDER BY COALESCE(ak2.La_Anh_Chinh, 0) DESC, ak2.Thu_Tu_Hien_Thi ASC, ak2.Ma_Anh ASC
                       LIMIT 1
                   )
            LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                   ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(ak.Duong_Dan_Anh, '\\\\', '/'))
            ORDER BY k.Ma_Khach_San ASC
        ";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $out['total_hotels'] = count($rows);

        $covers = [];
        $bySha  = [];
        foreach ($rows as $r) {
            $isPub = ((int)$r['An_Danh_Muc_Chinh'] === 0 && in_array((string)$r['Trang_Thai'], ['active', 'reference'], true));
            if ($isPub) {
                $out['public_hotels']++;
            } else {
                $out['non_public_hotels']++;
            }
            $path = trim((string)($r['Duong_Dan_Anh'] ?? ''));
            if ($path === '') {
                $out['hotels_missing_cover']++;
                continue;
            }
            $sha = strtolower(trim((string)($r['Sha256_Hash'] ?? '')));
            $item = [
                'hotel_id'   => (int)$r['Ma_Khach_San'],
                'hotel_name' => (string)$r['Ten_Khach_San'],
                'is_public'  => $isPub,
                'path'       => $path,
                'role'       => (string)($r['Vai_Tro_Anh'] ?? 'hotel_cover'),
                'sha256'     => $sha,
                'dhash'      => strtolower(trim((string)($r['Dhash_64'] ?? ''))),
                'phash'      => strtolower(trim((string)($r['Phash_64'] ?? ''))),
            ];
            $covers[] = $item;
            if ($sha !== '') {
                $bySha[$sha][] = $item;
            }
        }
        $out['total_covers_audited'] = count($covers);

        foreach ($bySha as $sha => $grp) {
            if (count($grp) > 1) {
                $out['sha256_duplicate_groups']++;
                if (count($out['sha256_duplicate_list']) < 20) {
                    $out['sha256_duplicate_list'][] = [
                        'sha256_prefix' => substr($sha, 0, 16),
                        'hotel_ids'     => array_map(static fn(array $x): int => $x['hotel_id'], $grp),
                        'hotel_names'   => array_map(static fn(array $x): string => $x['hotel_name'], $grp),
                    ];
                }
            }
        }

        $n = count($covers);
        for ($i = 0; $i < $n; $i++) {
            $ci = $covers[$i];
            $di = $ci['dhash'];
            $pi = $ci['phash'];
            if (strlen($di) !== 16 && strlen($pi) !== 16) {
                continue;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $cj = $covers[$j];
                $dDist = (strlen($di) === 16 && strlen($cj['dhash']) === 16) ? boHexHammingDistance64($di, $cj['dhash']) : 65;
                $pDist = (strlen($pi) === 16 && strlen($cj['phash']) === 16) ? boHexHammingDistance64($pi, $cj['phash']) : 65;
                $hitD = ($dDist <= $hammingThreshold);
                $hitP = ($pDist <= $hammingThreshold);
                if ($hitD) {
                    $out['dhash_near_dup_pairs']++;
                }
                if ($hitP) {
                    $out['phash_near_dup_pairs']++;
                }
                if ($hitD || $hitP) {
                    $out['combined_near_dup_pairs']++;
                    if (count($out['near_dup_pairs_sample']) < 20) {
                        $out['near_dup_pairs_sample'][] = [
                            'hotel_a' => $ci['hotel_id'],
                            'name_a'  => $ci['hotel_name'],
                            'hotel_b' => $cj['hotel_id'],
                            'name_b'  => $cj['hotel_name'],
                            'dhash_distance' => $dDist <= 64 ? $dDist : null,
                            'phash_distance' => $pDist <= 64 ? $pDist : null,
                        ];
                    }
                }
            }
        }

        $out['is_clean'] = ($out['sha256_duplicate_groups'] === 0 && $out['combined_near_dup_pairs'] === 0 && $out['hotels_missing_cover'] === 0);
    } catch (Throwable $e) {
    }

    $out['total_hotels_audited']      = (int)$out['total_hotels'];
    $out['perceptual_near_dup_pairs'] = (int)$out['combined_near_dup_pairs'];
    $out['sha_dup_cover_groups']      = (int)$out['sha256_duplicate_groups'];

    return $out;
}

/**
 * [BC178 Governance v2.4] Thống kê kho 18 nhóm / 74 ảnh chụp thật thư viện phòng/giường dùng chung hợp lệ (`thu_vien_dung_chung_hop_le`)
 * kèm đầy đủ nguồn tác giả, giấy phép, chứng cứ camera EXIF, `Hotel_Ref_Count` & `Room_Ref_Count`.
 */
function boGetSharedRoomLibraryUsageSummary(PDO $db): array
{
    try {
        $sql = "
            SELECT q.Ma_Ban_Quyen,
                   q.Duong_Dan_Anh,
                   q.Vai_Tro_Anh,
                   q.Phan_Loai_Phap_Y,
                   q.Nhom_Phong_Thu_Vien,
                   q.Trang_Thai_Ban_Quyen,
                   q.Trang_Thai_Trung_Lap,
                   q.Chieu_Rong,
                   q.Chieu_Cao,
                   q.Tac_Gia_Anh,
                   q.Url_Trang_Nguon,
                   q.Url_Tep_Goc,
                   q.Bang_Chung_Camera_Exif,
                   q.Giay_Phep,
                   COUNT(DISTINCT a.Ma_Loai_Phong) AS Room_Ref_Count,
                   COUNT(DISTINCT lp.Ma_Khach_San) AS Hotel_Ref_Count,
                   COUNT(DISTINCT lp.Ma_Khach_San) AS Hotel_Count
            FROM QUAN_TRI_BAN_QUYEN_ANH q
            LEFT JOIN ANH_LOAI_PHONG a
                   ON TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/')) = q.Duong_Dan_Anh
            LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
            WHERE q.Trang_Thai_Trung_Lap = 'thu_vien_dung_chung_hop_le'
               OR q.Duong_Dan_Anh LIKE 'assets/images/room_library/%'
            GROUP BY q.Ma_Ban_Quyen
            ORDER BY q.Nhom_Phong_Thu_Vien ASC, q.Duong_Dan_Anh ASC
        ";
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Chuẩn hóa đường dẫn ảnh nội bộ (relative webroot path, forward slashes, chặn traversal / external URL).
 */
function boNormalizeImageGovernancePath(string $path): string
{
    $p = trim(str_replace('\\', '/', $path));
    $p = ltrim($p, '/');
    if ($p === '' || strpos($p, "\0") !== false || strpos($p, '..') !== false) {
        return '';
    }
    if (preg_match('#^(https?:|data:|javascript:|vbscript:|file:)#i', $p)) {
        return '';
    }
    return $p;
}

/**
 * Trả về đường dẫn tuyệt đối thư mục chứng từ đối tác ngoài webroot (`storage_secure_partner_docs`).
 */
function boGetPartnerDocsRootPath(): string
{
    if (function_exists('getSecurePartnerDocsDirectory')) {
        $dir = (string)getSecurePartnerDocsDirectory();
        if ($dir !== '') {
            return rtrim(str_replace('\\', '/', $dir), '/');
        }
    }
    return rtrim(str_replace('\\', '/', dirname(__DIR__, 2) . '/storage_secure_partner_docs'), '/');
}

/**
 * Kiểm tra đường dẫn chứng từ bản quyền ảnh đối tác có hợp lệ & thực sự tồn tại trong `storage_secure_partner_docs/`.
 */
function boIsValidPartnerLicenseProofFile(?string $proofPath): bool
{
    $raw = trim(str_replace('\\', '/', (string)$proofPath));
    if ($raw === '' || strpos($raw, "\0") !== false || strpos($raw, '..') !== false) {
        return false;
    }

    $rootPath = boGetPartnerDocsRootPath();
    $rootReal = realpath($rootPath);
    if ($rootReal === false || !is_dir($rootReal)) {
        return false;
    }
    $rootNorm = rtrim(str_replace('\\', '/', $rootReal), '/');

    $rel = ltrim($raw, '/');
    if (stripos($rel, 'storage_secure_partner_docs/') === 0) {
        $rel = substr($rel, strlen('storage_secure_partner_docs/'));
    }
    $rel = ltrim($rel, '/');
    if ($rel === '') {
        return false;
    }

    $candidate = $rootNorm . '/' . $rel;
    $candReal  = realpath($candidate);
    if ($candReal === false || !is_file($candReal)) {
        return false;
    }
    $candNorm = str_replace('\\', '/', $candReal);
    if (strpos($candNorm, $rootNorm . '/') !== 0) {
        return false;
    }

    return (@filesize($candReal) ?: 0) > 0;
}

/**
 * Helper ghi SECURITY_AUDIT_LOG khi chặn hành vi gán nhãn bản quyền thương mại trái quy định.
 */
function boLogImageGovernanceBlockedEvent(
    PDO $db,
    ?int $actorId,
    ?string $actorRole,
    string $contextDetail
): void {
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'IMAGE_COMMERCIAL_PROMOTION_BLOCKED',
            'warning',
            $actorId,
            $actorRole,
            $contextDetail
        );
        return;
    }

    try {
        $stmt = $db->prepare("
            INSERT INTO SECURITY_AUDIT_LOG
                (Thoi_Gian, Loai_Su_Kien, Muc_Do, Ma_Nguoi_Dung, Vai_Tro, IP_Address, Duong_Dan, Chi_Tiet)
            VALUES
                (NOW(), 'IMAGE_COMMERCIAL_PROMOTION_BLOCKED', 'warning', :uid, :role, :ip, :path, :detail)
        ");
        $stmt->execute([
            ':uid'    => ($actorId !== null && $actorId > 0) ? $actorId : null,
            ':role'   => $actorRole !== null && $actorRole !== '' ? substr($actorRole, 0, 30) : null,
            ':ip'     => substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 64),
            ':path'   => substr((string)($_SERVER['SCRIPT_NAME'] ?? PHP_SAPI), 0, 255),
            ':detail' => mb_substr($contextDetail, 0, 2000, 'UTF-8'),
        ]);
    } catch (Throwable $e) {
    }
}

/**
 * Tìm các khách sạn đang sử dụng cùng một mã băm SHA-256 (qua ANH_LOAI_PHONG và ANH_KHACHSAN).
 *
 * @return array<int,array{hotel_id:int,hotel_name:string,partner_id:?int,hotel_status:string,is_hidden:int,source_table:string,path:string}>
 */
function boFindHotelsSharingImageSha256(PDO $db, string $sha256Hash): array
{
    $hash = strtolower(trim($sha256Hash));
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
        return [];
    }

    $hotels = [];
    $sqlRoom = "
        SELECT DISTINCT ks.Ma_Khach_San, ks.Ten_Khach_San, ks.Ma_Doi_Tac, ks.Trang_Thai,
                        COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                        a.Duong_Dan_Anh
        FROM   ANH_LOAI_PHONG a
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        JOIN   KHACHSAN ks   ON ks.Ma_Khach_San  = lp.Ma_Khach_San
        JOIN   QUAN_TRI_BAN_QUYEN_ANH q
               ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        WHERE  q.Sha256_Hash = :h
    ";
    $stRoom = $db->prepare($sqlRoom);
    $stRoom->execute([':h' => $hash]);
    foreach ($stRoom->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $hid = (int)$r['Ma_Khach_San'];
        $hotels['R_' . $hid . '_' . $r['Duong_Dan_Anh']] = [
            'hotel_id'     => $hid,
            'hotel_name'   => (string)$r['Ten_Khach_San'],
            'partner_id'   => $r['Ma_Doi_Tac'] !== null ? (int)$r['Ma_Doi_Tac'] : null,
            'hotel_status' => (string)$r['Trang_Thai'],
            'is_hidden'    => (int)$r['An_Danh_Muc_Chinh'],
            'source_table' => 'ANH_LOAI_PHONG',
            'path'         => (string)$r['Duong_Dan_Anh'],
        ];
    }

    $sqlHotel = "
        SELECT DISTINCT ks.Ma_Khach_San, ks.Ten_Khach_San, ks.Ma_Doi_Tac, ks.Trang_Thai,
                        COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                        a.Duong_Dan_Anh
        FROM   ANH_KHACHSAN a
        JOIN   KHACHSAN ks ON ks.Ma_Khach_San = a.Ma_Khach_San
        JOIN   QUAN_TRI_BAN_QUYEN_ANH q
               ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        WHERE  q.Sha256_Hash = :h
    ";
    $stHotel = $db->prepare($sqlHotel);
    $stHotel->execute([':h' => $hash]);
    foreach ($stHotel->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $hid = (int)$r['Ma_Khach_San'];
        $hotels['H_' . $hid . '_' . $r['Duong_Dan_Anh']] = [
            'hotel_id'     => $hid,
            'hotel_name'   => (string)$r['Ten_Khach_San'],
            'partner_id'   => $r['Ma_Doi_Tac'] !== null ? (int)$r['Ma_Doi_Tac'] : null,
            'hotel_status' => (string)$r['Trang_Thai'],
            'is_hidden'    => (int)$r['An_Danh_Muc_Chinh'],
            'source_table' => 'ANH_KHACHSAN',
            'path'         => (string)$r['Duong_Dan_Anh'],
        ];
    }

    return array_values($hotels);
}

/**
 * [BC174 HARD GUARD — IMG-GOV-P1-01 / GUARD-1 / GUARD-2]
 * Kiểm tra một đường dẫn ảnh có ĐỦ ĐIỀU KIỆN pháp lý & kỹ thuật để đánh dấu `commercial_verified`
 * / `Da_Xac_Minh_Thuong_Mai = 1` / `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1` hay không.
 *
 * Trả về mảng có khóa: allowed (bool), http_status (200|422), error_code, reasons[], message, record, duplicate_hotel_ids[].
 */
function boCanMarkImageCommercialVerified(PDO $db, string $imagePath, array $options = []): array
{
    $normPath = boNormalizeImageGovernancePath($imagePath);
    if ($normPath === '') {
        return [
            'allowed'             => false,
            'http_status'         => 422,
            'error_code'          => 'invalid_image_path',
            'reasons'             => ['Đường dẫn ảnh không hợp lệ hoặc sử dụng URL ngoài hệ thống.'],
            'message'             => 'Từ chối xác nhận thương mại (HTTP 422): Đường dẫn ảnh không hợp lệ.',
            'image_path'          => $imagePath,
            'record'              => null,
            'sha256_hash'         => null,
            'duplicate_hotel_ids' => [],
        ];
    }

    $st = $db->prepare('SELECT * FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh = :p LIMIT 1');
    $st->execute([':p' => $normPath]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return [
            'allowed'             => false,
            'http_status'         => 422,
            'error_code'          => 'untracked_image',
            'reasons'             => ['Tệp ảnh chưa được đăng ký và đối soát bản quyền trong QUAN_TRI_BAN_QUYEN_ANH.'],
            'message'             => 'Từ chối xác nhận thương mại (HTTP 422): Ảnh chưa có hồ sơ bản quyền trong QUAN_TRI_BAN_QUYEN_ANH.',
            'image_path'          => $normPath,
            'record'              => null,
            'sha256_hash'         => null,
            'duplicate_hotel_ids' => [],
        ];
    }

    $reasons          = [];
    $primaryErrorCode = '';
    $licenseStatus    = (string)($row['Trang_Thai_Ban_Quyen'] ?? '');
    $usageScope       = (string)($row['Pham_Vi_Su_Dung'] ?? '');
    $dupStatus        = (string)($row['Trang_Thai_Trung_Lap'] ?? 'duy_nhat');
    $dupGroup         = trim((string)($row['Nhom_Trung_Sha256'] ?? ''));
    $phashDupGroup    = trim((string)($row['Nhom_Trung_Phash'] ?? ''));
    $assetRole        = strtolower(trim((string)($row['Vai_Tro_Anh'] ?? '')));
    $forensicClass    = strtoupper(trim((string)($row['Phan_Loai_Phap_Y'] ?? '')));
    $allowCrossReuse  = ((int)($row['Cho_Phep_Tai_Su_Dung_Lien_KS'] ?? 0) === 1);
    $sha256           = strtolower(trim((string)($row['Sha256_Hash'] ?? '')));

    $contractCode = trim((string)($options['ma_hop_dong_doi_tac'] ?? ($row['Ma_Hop_Dong_Doi_Tac'] ?? '')));
    $proofDocPath = trim((string)($options['duong_dan_chung_tu'] ?? ($row['Duong_Dan_Chung_Tu'] ?? '')));

    // [BC177 Governance v2.3] GUARD 1E: Tuyệt đối cấm nâng ảnh đồ họa/AI/CGI/Wireframe/REAL_GENERIC_* hoặc ảnh minh họa dùng chung lên commercial_verified (HTTP 422)
    $blockedCommercialRoles    = ['shared_room_illustration', 'shared_bed_illustration', 'illustrative_hotel_cover'];
    $blockedCommercialForensic = [
        'GENERATED_GRAPHIC',
        'AI_GENERATED_IMAGE',
        'CGI_RENDER',
        'WIREFRAME',
        'DESTINATION_PHOTO',
        'WRONG_PROPERTY',
        'REAL_GENERIC_ROOM_PHOTO',
        'REAL_GENERIC_HOTEL_PHOTO',
    ];
    $isGuard1eRole     = in_array($assetRole, $blockedCommercialRoles, true) || str_starts_with($normPath, 'assets/images/room_library/');
    $isGuard1eForensic = ($forensicClass !== '' && (in_array($forensicClass, $blockedCommercialForensic, true) || str_starts_with($forensicClass, 'REAL_GENERIC_')));
    $guard1eTriggered  = ($isGuard1eRole || $isGuard1eForensic);

    if ($isGuard1eForensic) {
        $primaryErrorCode = 'guard_1e_forensic_class_blocked';
        $forensicLabelsMap = boGetImageForensicClassLabels();
        $fcLabelVi         = $forensicLabelsMap[$forensicClass]['label'] ?? $forensicClass;
        $reasons[] = "GUARD 1E (v2.4): Phân loại pháp y '{$fcLabelVi}' ({$forensicClass}) tuyệt đối bị cấm nâng lên commercial_verified (HTTP 422).";
    }
    if ($isGuard1eRole) {
        $primaryErrorCode = $primaryErrorCode ?: 'guard_1e_illustrative_or_shared_role_blocked';
        $roleLabelsMap = boGetImageAssetRoleLabels();
        $roleLabelVi   = $roleLabelsMap[$assetRole]['label'] ?? ($assetRole !== '' ? $assetRole : 'shared_room_library');
        $reasons[] = "GUARD 1E: Vai trò ảnh '{$roleLabelVi}' ({$assetRole}) thuộc nhóm minh họa/thư viện dùng chung — tuyệt đối cấm chuyển sang commercial_verified (HTTP 422).";
    }

    // GUARD 1A: Tuyệt đối cấm chuyển nhãn ảnh tham khảo đồ án / ảnh demo seed / ảnh bị từ chối sang thương mại
    if ($licenseStatus === 'academic_reference_unlicensed' || $usageScope === 'academic_reference_unlicensed_for_commercial') {
        $primaryErrorCode = $primaryErrorCode ?: 'academic_reference_unlicensed_blocked';
        $reasons[] = 'Ảnh thuộc nhóm tham khảo đồ án chưa cấp phép thương mại (academic_reference_unlicensed) — tuyệt đối không được gắn nhãn thương mại.';
    }
    if ($licenseStatus === 'demo_seed' || $usageScope === 'internal_illustrative_demo') {
        $primaryErrorCode = $primaryErrorCode ?: 'demo_seed_blocked';
        $reasons[] = 'Ảnh thuộc nhóm minh họa nội bộ (demo_seed) — không được phép xác nhận bản quyền thương mại.';
    }
    if ($licenseStatus === 'rejected') {
        $primaryErrorCode = $primaryErrorCode ?: 'rejected_asset_blocked';
        $reasons[] = 'Ảnh đang ở trạng thái Bị từ chối (rejected).';
    }

    // GUARD 1B: Bắt buộc Pham_Vi_Su_Dung === 'partner_contract_licensed'
    if ($usageScope !== 'partner_contract_licensed') {
        $primaryErrorCode = $primaryErrorCode ?: 'missing_partner_contract_scope';
        $reasons[] = "Phạm vi sử dụng hiện tại là '{$usageScope}' (yêu cầu bắt buộc 'partner_contract_licensed' mới được cấp nhãn thương mại).";
    }

    // GUARD 1C: Bắt buộc có mã hợp đồng đối tác hợp lệ
    if ($contractCode === '' || mb_strlen($contractCode, 'UTF-8') < 3) {
        $primaryErrorCode = $primaryErrorCode ?: 'missing_partner_contract_code';
        $reasons[] = 'Thiếu mã hợp đồng đối tác (Ma_Hop_Dong_Doi_Tac).';
    }

    // GUARD 1D: Bắt buộc có tệp chứng từ thực sự tồn tại trong storage_secure_partner_docs/
    if (!boIsValidPartnerLicenseProofFile($proofDocPath)) {
        $primaryErrorCode = $primaryErrorCode ?: 'missing_verified_license_proof_file';
        $reasons[] = 'Thiếu chứng từ cấp phép hình ảnh hợp lệ tồn tại trong thư mục bảo mật storage_secure_partner_docs/.';
    }

    // GUARD 2: Chặn ảnh trùng lặp SHA-256 / pHash liên khách sạn chưa xử lý
    // (Riêng thu_vien_dung_chung_hop_le được công nhận tái sử dụng hợp lệ ở vai trò minh họa và đã bị GUARD 1E khóa thương mại)
    $isAuthorizedSharedLibrary = ($dupStatus === 'thu_vien_dung_chung_hop_le')
        || ($allowCrossReuse && in_array($assetRole, ['shared_room_illustration', 'shared_bed_illustration'], true));

    $sharedUsages      = (!$isAuthorizedSharedLibrary && $sha256 !== '') ? boFindHotelsSharingImageSha256($db, $sha256) : [];
    $distinctHotelIds  = [];
    $distinctPartners  = [];
    $hasNullPartner    = false;
    foreach ($sharedUsages as $u) {
        $distinctHotelIds[(int)$u['hotel_id']] = true;
        if ($u['partner_id'] === null) {
            $hasNullPartner = true;
        } else {
            $distinctPartners[(int)$u['partner_id']] = true;
        }
    }
    $dupHotelIdList = array_keys($distinctHotelIds);
    sort($dupHotelIdList);

    $hasCrossHotelConflict = !$isAuthorizedSharedLibrary
        && count($dupHotelIdList) > 1
        && ($hasNullPartner || count($distinctPartners) > 1 || $dupStatus !== 'ngoai_le_chuoi_cung_chu');

    if (!$isAuthorizedSharedLibrary && ($dupStatus === 'trung_lap_can_thay' || ($dupGroup !== '' && $dupStatus !== 'ngoai_le_chuoi_cung_chu') || $hasCrossHotelConflict)) {
        $primaryErrorCode = $primaryErrorCode ?: 'unresolved_sha256_duplicate_group';
        $hotelListStr = !empty($dupHotelIdList) ? (' (KS #' . implode(', #', $dupHotelIdList) . ')') : '';
        $reasons[] = 'Ảnh thuộc nhóm trùng lặp SHA-256 liên khách sạn chưa xử lý' . $hotelListStr . ' — không thể xác nhận bản quyền thương mại.';
    }
    if (!$isAuthorizedSharedLibrary && $phashDupGroup !== '' && in_array($assetRole, ['hotel_cover', 'illustrative_hotel_cover'], true)) {
        $primaryErrorCode = $primaryErrorCode ?: 'unresolved_cover_phash_collision';
        $reasons[] = 'Ảnh bìa khách sạn nằm trong nhóm cận trùng perceptual hash (' . $phashDupGroup . ') — cần thay ảnh bìa duy nhất.';
    }

    if (!empty($reasons)) {
        return [
            'allowed'             => false,
            'http_status'         => 422,
            'error_code'          => $primaryErrorCode ?: 'commercial_verification_denied',
            'guard_1e_triggered'  => $guard1eTriggered,
            'vai_tro_anh'         => $assetRole,
            'phan_loai_phap_y'    => $forensicClass,
            'reasons'             => $reasons,
            'message'             => 'Từ chối xác nhận bản quyền thương mại (HTTP 422): ' . implode(' ', $reasons),
            'image_path'          => $normPath,
            'record'              => $row,
            'sha256_hash'         => $sha256,
            'duplicate_hotel_ids' => $dupHotelIdList,
        ];
    }

    return [
        'allowed'             => true,
        'http_status'         => 200,
        'error_code'          => 'ok',
        'guard_1e_triggered'  => false,
        'vai_tro_anh'         => $assetRole,
        'phan_loai_phap_y'    => $forensicClass,
        'reasons'             => [],
        'message'             => 'Ảnh đáp ứng đầy đủ điều kiện bản quyền thương mại đối tác.',
        'image_path'          => $normPath,
        'record'              => $row,
        'sha256_hash'         => $sha256,
        'duplicate_hotel_ids' => $dupHotelIdList,
    ];
}

/**
 * Thử đánh dấu một bản ghi `QUAN_TRI_BAN_QUYEN_ANH` thành `commercial_verified` (`Da_Xac_Minh_Thuong_Mai = 1`).
 * Luôn kiểm tra RBAC Admin Tổng (HTTP 403) và bộ chặn cứng HTTP 422 + SECURITY_AUDIT_LOG.
 */
function boMarkImageCommercialVerified(
    PDO $db,
    int $banQuyenId,
    int $actorId,
    string $actorRole = 'admin',
    array $proof = []
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        boLogImageGovernanceBlockedEvent(
            $db,
            $actorId > 0 ? $actorId : null,
            $actorRole,
            "RBAC 403: actor #{$actorId} ({$actorRole}) attempted commercial_verified on ban_quyen #{$banQuyenId}"
        );
        return [
            'success'     => false,
            'http_status' => 403,
            'error_code'  => 'admin_only',
            'message'     => 'Chỉ Quản trị viên Tổng (Admin) mới có quyền xác nhận bản quyền ảnh thương mại.',
        ];
    }

    $row = null;
    if ($banQuyenId > 0) {
        $st = $db->prepare('SELECT * FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Ma_Ban_Quyen = :id LIMIT 1');
        $st->execute([':id' => $banQuyenId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif (!empty($proof['duong_dan_anh'])) {
        $norm = boNormalizeImageGovernancePath((string)$proof['duong_dan_anh']);
        if ($norm !== '') {
            $st = $db->prepare('SELECT * FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh = :p LIMIT 1');
            $st->execute([':p' => $norm]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }

    if (!$row) {
        return [
            'success'     => false,
            'http_status' => 404,
            'error_code'  => 'record_not_found',
            'message'     => 'Không tìm thấy bản ghi bản quyền ảnh trong QUAN_TRI_BAN_QUYEN_ANH.',
        ];
    }

    $check = boCanMarkImageCommercialVerified($db, (string)$row['Duong_Dan_Anh'], $proof);
    if (empty($check['allowed'])) {
        boLogImageGovernanceBlockedEvent(
            $db,
            $actorId,
            $actorRole,
            sprintf(
                'Blocked commercial_verified on QUAN_TRI_BAN_QUYEN_ANH #%d (%s) [status=%s, scope=%s, dup=%s]: %s',
                (int)$row['Ma_Ban_Quyen'],
                (string)$row['Duong_Dan_Anh'],
                (string)$row['Trang_Thai_Ban_Quyen'],
                (string)$row['Pham_Vi_Su_Dung'],
                (string)$row['Trang_Thai_Trung_Lap'],
                (string)$check['error_code']
            )
        );
        return [
            'success'             => false,
            'http_status'         => 422,
            'error_code'          => $check['error_code'],
            'reasons'             => $check['reasons'],
            'duplicate_hotel_ids' => $check['duplicate_hotel_ids'],
            'message'             => $check['message'],
        ];
    }

    $contractCode = trim((string)($proof['ma_hop_dong_doi_tac'] ?? ($row['Ma_Hop_Dong_Doi_Tac'] ?? '')));
    $proofDocPath = trim((string)($proof['duong_dan_chung_tu'] ?? ($row['Duong_Dan_Chung_Tu'] ?? '')));
    $adminNote    = trim((string)($proof['ghi_chu_quan_tri'] ?? ($row['Ghi_Chu_Quan_Tri'] ?? '')));

    $upd = $db->prepare("
        UPDATE QUAN_TRI_BAN_QUYEN_ANH
        SET Trang_Thai_Ban_Quyen   = 'commercial_verified',
            Pham_Vi_Su_Dung        = 'partner_contract_licensed',
            Da_Xac_Minh_Thuong_Mai = 1,
            Ma_Hop_Dong_Doi_Tac    = :hd,
            Duong_Dan_Chung_Tu     = :ct,
            Ghi_Chu_Quan_Tri       = :gc,
            Ma_Nguoi_Duyet         = :uid,
            Ngay_Duyet             = NOW()
        WHERE Ma_Ban_Quyen = :id
    ");
    $upd->execute([
        ':hd'  => mb_substr($contractCode, 0, 120, 'UTF-8'),
        ':ct'  => mb_substr($proofDocPath, 0, 255, 'UTF-8'),
        ':gc'  => $adminNote !== '' ? mb_substr($adminNote, 0, 500, 'UTF-8') : null,
        ':uid' => $actorId,
        ':id'  => (int)$row['Ma_Ban_Quyen'],
    ]);

    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'IMAGE_COMMERCIAL_VERIFIED',
            'info',
            $actorId,
            $actorRole,
            'Approved commercial_verified on QUAN_TRI_BAN_QUYEN_ANH #' . (int)$row['Ma_Ban_Quyen']
                . ' (' . (string)$row['Duong_Dan_Anh'] . ') contract=' . $contractCode
        );
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'ban_quyen_id'=> (int)$row['Ma_Ban_Quyen'],
        'message'     => 'Đã xác nhận bản quyền thương mại cho ảnh #' . (int)$row['Ma_Ban_Quyen'] . ' theo hợp đồng ' . $contractCode . '.',
    ];
}

/**
 * [BC174 HARD GUARD — IMG-GOV-P1-01]
 * Phê duyệt cờ `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1` cho một loại phòng.
 * Cưỡng chế từ chối HTTP 422 + ghi `SECURITY_AUDIT_LOG` ('IMAGE_COMMERCIAL_PROMOTION_BLOCKED')
 * nếu loại phòng chưa có ảnh hoặc BẤT KỲ ảnh nào liên kết trong `ANH_LOAI_PHONG` không vượt qua
 * `boCanMarkImageCommercialVerified()`.
 */
function boApproveRoomTypeImageRights(
    PDO $db,
    int $roomTypeId,
    int $actorId,
    string $actorRole = 'admin'
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        boLogImageGovernanceBlockedEvent(
            $db,
            $actorId > 0 ? $actorId : null,
            $actorRole,
            "RBAC 403: actor #{$actorId} ({$actorRole}) attempted LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh=1 on room_type #{$roomTypeId}"
        );
        return [
            'success'     => false,
            'http_status' => 403,
            'error_code'  => 'admin_only',
            'message'     => 'Chỉ Quản trị viên Tổng (Admin) mới có quyền xác nhận bản quyền hình ảnh loại phòng.',
        ];
    }

    if ($roomTypeId <= 0) {
        return [
            'success'     => false,
            'http_status' => 400,
            'error_code'  => 'invalid_room_type_id',
            'message'     => 'Mã loại phòng không hợp lệ.',
        ];
    }

    $stRoom = $db->prepare('SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Xac_Nhan_Quyen_Hinh_Anh FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid LIMIT 1');
    $stRoom->execute([':rid' => $roomTypeId]);
    $room = $stRoom->fetch(PDO::FETCH_ASSOC);
    if (!$room) {
        return [
            'success'     => false,
            'http_status' => 404,
            'error_code'  => 'room_type_not_found',
            'message'     => 'Không tìm thấy loại phòng #' . $roomTypeId . '.',
        ];
    }

    $stImgs = $db->prepare('SELECT Ma_Anh, Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid ORDER BY La_Anh_Chinh DESC, Ma_Anh ASC');
    $stImgs->execute([':rid' => $roomTypeId]);
    $images = $stImgs->fetchAll(PDO::FETCH_ASSOC);

    if (empty($images)) {
        boLogImageGovernanceBlockedEvent(
            $db,
            $actorId,
            $actorRole,
            "Blocked LOAI_PHONG #{$roomTypeId} (KS #" . (int)$room['Ma_Khach_San'] . ") Xac_Nhan_Quyen_Hinh_Anh=1: room_has_no_images"
        );
        return [
            'success'        => false,
            'http_status'    => 422,
            'error_code'     => 'room_has_no_images',
            'room_type_id'   => $roomTypeId,
            'blocked_images' => [],
            'message'        => 'Từ chối xác nhận bản quyền ảnh loại phòng #' . $roomTypeId . ' (HTTP 422): Loại phòng chưa có hình ảnh đã xác thực trong ANH_LOAI_PHONG.',
        ];
    }

    $blocked = [];
    foreach ($images as $img) {
        $chk = boCanMarkImageCommercialVerified($db, (string)$img['Duong_Dan_Anh']);
        if (empty($chk['allowed'])) {
            $blocked[] = [
                'ma_anh'              => (int)$img['Ma_Anh'],
                'image_path'          => (string)$img['Duong_Dan_Anh'],
                'error_code'          => (string)$chk['error_code'],
                'reasons'             => (array)$chk['reasons'],
                'duplicate_hotel_ids' => (array)$chk['duplicate_hotel_ids'],
            ];
        }
    }

    if (!empty($blocked)) {
        $first = $blocked[0];
        boLogImageGovernanceBlockedEvent(
            $db,
            $actorId,
            $actorRole,
            sprintf(
                'Blocked LOAI_PHONG #%d (KS #%d) Xac_Nhan_Quyen_Hinh_Anh=1: %d/%d images failed commercial guard (first=%s code=%s)',
                $roomTypeId,
                (int)$room['Ma_Khach_San'],
                count($blocked),
                count($images),
                (string)$first['image_path'],
                (string)$first['error_code']
            )
        );
        return [
            'success'        => false,
            'http_status'    => 422,
            'error_code'     => (string)$first['error_code'],
            'room_type_id'   => $roomTypeId,
            'blocked_images' => $blocked,
            'message'        => sprintf(
                'Từ chối bật Xac_Nhan_Quyen_Hinh_Anh = 1 cho loại phòng #%d (HTTP 422): %d/%d ảnh chưa đủ chứng từ bản quyền thương mại hoặc thuộc nhóm trùng lặp (%s).',
                $roomTypeId,
                count($blocked),
                count($images),
                implode(' ', (array)$first['reasons'])
            ),
        ];
    }

    $upd = $db->prepare('UPDATE LOAI_PHONG SET Xac_Nhan_Quyen_Hinh_Anh = 1, Nguoi_Cap_Nhat = :uid, Ngay_Cap_Nhat = NOW() WHERE Ma_Loai_Phong = :rid');
    $upd->execute([':uid' => $actorId, ':rid' => $roomTypeId]);

    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'ROOM_TYPE_IMAGE_RIGHTS_APPROVED',
            'info',
            $actorId,
            $actorRole,
            "Approved LOAI_PHONG #{$roomTypeId} (KS #" . (int)$room['Ma_Khach_San'] . ") Xac_Nhan_Quyen_Hinh_Anh=1 across " . count($images) . " verified partner images"
        );
    }

    return [
        'success'      => true,
        'http_status'  => 200,
        'room_type_id' => $roomTypeId,
        'message'      => 'Đã xác nhận bản quyền thương mại cho toàn bộ ' . count($images) . ' ảnh của loại phòng #' . $roomTypeId . '.',
    ];
}

/**
 * [BC178 Governance v2.4] Kiểm định 100% ảnh điểm đến `TINH_THANH.Hinh_Anh` (`DESTINATION_PHOTO`, 0 AI)
 * và bảng `CAM_NANG_DU_LICH.Anh_Dai_Dien` (0 phi ảnh thật).
 */
function boGetDestinationPhotoAudit(PDO $db): array
{
    $out = [
        'total_provinces'             => 0,
        'non_null_provinces'          => 0,
        'null_provinces'              => 0,
        'real_destination_count'      => 0,
        'ai_or_non_real_count'        => 0,
        'forensic_breakdown'          => [],
        'cam_nang_total'              => 0,
        'cam_nang_non_real_count'     => 0,
        'is_clean'                    => true,
    ];
    try {
        $rows = $db->query("
            SELECT tt.Ma_Tinh_Thanh,
                   tt.Hinh_Anh,
                   UPPER(TRIM(COALESCE(q.Phan_Loai_Phap_Y, ''))) AS fc
            FROM TINH_THANH tt
            LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                   ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(COALESCE(tt.Hinh_Anh, ''), '\\\\', '/'))
        ")->fetchAll(PDO::FETCH_ASSOC);
        $out['total_provinces'] = count($rows);
        foreach ($rows as $r) {
            $img = trim((string)($r['Hinh_Anh'] ?? ''));
            if ($img === '') {
                $out['null_provinces']++;
                continue;
            }
            $out['non_null_provinces']++;
            $fc = (string)$r['fc'];
            $fcKey = $fc !== '' ? $fc : 'UNTRACKED';
            $out['forensic_breakdown'][$fcKey] = ($out['forensic_breakdown'][$fcKey] ?? 0) + 1;
            if ($fc === 'DESTINATION_PHOTO') {
                $out['real_destination_count']++;
            } else {
                $out['ai_or_non_real_count']++;
            }
        }
    } catch (Throwable $e) {
    }

    try {
        $cnRows = $db->query("
            SELECT cn.Ma_Bai_Viet,
                   UPPER(TRIM(COALESCE(q.Phan_Loai_Phap_Y, ''))) AS fc
            FROM CAM_NANG_DU_LICH cn
            LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                   ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(COALESCE(cn.Anh_Dai_Dien, ''), '\\\\', '/'))
            WHERE cn.Anh_Dai_Dien IS NOT NULL AND TRIM(cn.Anh_Dai_Dien) <> ''
        ")->fetchAll(PDO::FETCH_ASSOC);
        $out['cam_nang_total'] = count($cnRows);
        $nonRealSet = ['AI_GENERATED_IMAGE', 'CGI_RENDER', 'GENERATED_GRAPHIC', 'WIREFRAME', 'WRONG_PROPERTY', ''];
        foreach ($cnRows as $cr) {
            if (in_array((string)$cr['fc'], $nonRealSet, true)) {
                $out['cam_nang_non_real_count']++;
            }
        }
    } catch (Throwable $e) {
    }

    $out['is_clean'] = ($out['ai_or_non_real_count'] === 0 && $out['cam_nang_non_real_count'] === 0);
    return $out;
}

/**
 * [BC178 Governance v2.4] Đối soát đồng bộ 3 chiều trực tiếp:
 * Disk (`assets/images/*`) == DB (`QUAN_TRI_BAN_QUYEN_ANH`) == Manifest (`IMAGE_LICENSES.json` v2.4-bc178).
 */
function boGetImageThreeWayParityAudit(PDO $db): array
{
    $out = [
        'policy_version'              => BO_IMG_GOV_POLICY_VERSION,
        'manifest_schema_version'     => '',
        'disk_files_total'            => 0,
        'db_governance_rows'          => 0,
        'manifest_tracked_total'      => 0,
        'manifest_untracked_total'    => 0,
        'manifest_commercial_verified'=> 0,
        'exact_three_way_parity'      => false,
    ];

    try {
        $out['db_governance_rows'] = (int)$db->query('SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH')->fetchColumn();
    } catch (Throwable $e) {
    }

    $imgDir = dirname(__DIR__) . '/assets/images';
    if (is_dir($imgDir)) {
        try {
            $imgExts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'avif'];
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($imgDir, FilesystemIterator::SKIP_DOTS)
            );
            $cnt = 0;
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                if (in_array(strtolower($file->getExtension()), $imgExts, true)) {
                    $cnt++;
                }
            }
            $out['disk_files_total'] = $cnt;
        } catch (Throwable $e) {
        }
    }

    $licPath = $imgDir . '/IMAGE_LICENSES.json';
    if (is_file($licPath) && is_readable($licPath)) {
        $raw = @file_get_contents($licPath);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && is_array($decoded['_schema_and_governance'] ?? null)) {
                $sg = $decoded['_schema_and_governance'];
                $out['manifest_schema_version']      = (string)($sg['schema_version'] ?? '');
                $out['manifest_tracked_total']       = (int)($sg['tracked_disk_files_total'] ?? ($sg['disk_files_total'] ?? 0));
                $out['manifest_untracked_total']     = (int)($sg['untracked_disk_files_total'] ?? 0);
                $out['manifest_commercial_verified'] = (int)($sg['verified_commercial_partner_hotel_photos_count'] ?? 0);
            }
        }
    }

    $out['exact_three_way_parity'] = (
        $out['disk_files_total'] > 0
        && $out['disk_files_total'] === $out['db_governance_rows']
        && $out['disk_files_total'] === $out['manifest_tracked_total']
        && $out['manifest_untracked_total'] === 0
    );

    return $out;
}

/**
 * Thống kê KPI trực tiếp từ bảng `QUAN_TRI_BAN_QUYEN_ANH` & cờ `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh`.
 */
function boGetImageGovernanceSummary(PDO $db): array
{
    $emptyForensicCounts = [
        'REAL_PROPERTY_PHOTO'      => 0,
        'REAL_ROOM_PHOTO'          => 0,
        'REAL_GENERIC_ROOM_PHOTO'  => 0,
        'REAL_GENERIC_HOTEL_PHOTO' => 0,
        'REAL_AMENITY_PHOTO'       => 0,
        'GENERATED_GRAPHIC'        => 0,
        'AI_GENERATED_IMAGE'       => 0,
        'CGI_RENDER'               => 0,
        'WIREFRAME'                => 0,
        'DESTINATION_PHOTO'        => 0,
        'WRONG_PROPERTY'           => 0,
    ];
    $summary = [
        'policy_version'                   => BO_IMG_GOV_POLICY_VERSION,
        'total'                            => 0,
        'commercial_verified'              => 0,
        'academic_reference_unlicensed'    => 0,
        'demo_seed'                        => 0,
        'cc_attribution_required'          => 0,
        'cc0_public_domain'                => 0,
        'pending_review'                   => 0,
        'rejected'                         => 0,
        'da_xac_minh_thuong_mai_count'     => 0,
        'duplicate_tagged_rows'            => 0,
        'shared_library_valid_rows'        => 0,
        'shared_room_library_assets_count' => 0,
        'shared_room_library_groups_count' => 0,
        'shared_room_library'              => [],
        'public_cross_hotel_dup_groups'    => 0,
        'public_hotels_total'              => 0,
        'public_exact_property_covers'     => 0,
        'public_generic_hotel_covers'      => 0,
        'public_exact_property_covers_pct' => 0.0,
        'room_rights_flagged_count'        => 0,
        'room_rights_false_positive'       => 0,
        'missing_dup_disclaimer_rows'      => 0,
        'role_counts'                      => [],
        'forensic_counts'                  => $emptyForensicCounts,
        'forensic_counts_all'              => $emptyForensicCounts,
        'forensic_cover_counts'            => $emptyForensicCounts,
        'forensic_active_real_count'       => 0,
        'forensic_active_prohibited_count' => 0,
        'provenance_exif_count'            => 0,
        'provenance_source_url_count'      => 0,
        'open_licensed_missing_source_url' => 0,
        'destination_audit'                => [],
        'three_way_parity'                 => [],
        'cover_audit'                      => [
            'total_hotels'            => 0,
            'total_covers_audited'    => 0,
            'sha256_duplicate_groups' => 0,
            'dhash_near_dup_pairs'    => 0,
            'phash_near_dup_pairs'    => 0,
            'combined_near_dup_pairs' => 0,
            'is_clean'                => true,
        ],
    ];

    try {
        $rows = $db->query('
            SELECT Trang_Thai_Ban_Quyen,
                   COUNT(*) AS cnt,
                   SUM(CASE WHEN Da_Xac_Minh_Thuong_Mai = 1 THEN 1 ELSE 0 END) AS comm_cnt,
                   SUM(CASE WHEN Trang_Thai_Trung_Lap = \'trung_lap_can_thay\' THEN 1 ELSE 0 END) AS dup_cnt,
                   SUM(CASE WHEN Trang_Thai_Trung_Lap = \'thu_vien_dung_chung_hop_le\' THEN 1 ELSE 0 END) AS shared_valid_cnt
            FROM QUAN_TRI_BAN_QUYEN_ANH
            GROUP BY Trang_Thai_Ban_Quyen
        ')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $st  = (string)$r['Trang_Thai_Ban_Quyen'];
            $cnt = (int)$r['cnt'];
            $summary['total'] += $cnt;
            $summary['da_xac_minh_thuong_mai_count'] += (int)$r['comm_cnt'];
            $summary['duplicate_tagged_rows'] += (int)$r['dup_cnt'];
            $summary['shared_library_valid_rows'] += (int)$r['shared_valid_cnt'];
            if (array_key_exists($st, $summary)) {
                $summary[$st] = $cnt;
            }
        }

        try {
            $roleRows = $db->query('SELECT Vai_Tro_Anh, COUNT(*) AS cnt FROM QUAN_TRI_BAN_QUYEN_ANH GROUP BY Vai_Tro_Anh')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($roleRows as $rr) {
                $summary['role_counts'][(string)$rr['Vai_Tro_Anh']] = (int)$rr['cnt'];
            }
            $summary['shared_room_library_assets_count'] = (int)$db->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh LIKE 'assets/images/room_library/%'")->fetchColumn();
            $summary['shared_room_library_groups_count'] = (int)$db->query("SELECT COUNT(DISTINCT Nhom_Phong_Thu_Vien) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh LIKE 'assets/images/room_library/%' AND Nhom_Phong_Thu_Vien IS NOT NULL AND TRIM(Nhom_Phong_Thu_Vien) <> ''")->fetchColumn();
        } catch (Throwable $e) {
        }

        // [BC177 Governance v2.3] Forensic class counts (`Phan_Loai_Phap_Y`) on active hotel/room references + full inventory + primary covers
        try {
            $fActRows = $db->query("
                SELECT UPPER(TRIM(COALESCE(q.Phan_Loai_Phap_Y, ''))) AS fc,
                       COUNT(DISTINCT q.Ma_Ban_Quyen) AS cnt
                FROM QUAN_TRI_BAN_QUYEN_ANH q
                WHERE EXISTS (
                          SELECT 1 FROM ANH_KHACHSAN ak
                          WHERE TRIM(LEADING '/' FROM REPLACE(ak.Duong_Dan_Anh, '\\\\', '/')) = q.Duong_Dan_Anh
                      )
                   OR EXISTS (
                          SELECT 1 FROM ANH_LOAI_PHONG al
                          WHERE TRIM(LEADING '/' FROM REPLACE(al.Duong_Dan_Anh, '\\\\', '/')) = q.Duong_Dan_Anh
                      )
                GROUP BY fc
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($fActRows as $fr) {
                $k = (string)$fr['fc'];
                if ($k !== '') {
                    $summary['forensic_counts'][$k] = (int)$fr['cnt'];
                }
            }

            $fAllRows = $db->query("
                SELECT UPPER(TRIM(COALESCE(Phan_Loai_Phap_Y, ''))) AS fc, COUNT(*) AS cnt
                FROM QUAN_TRI_BAN_QUYEN_ANH
                GROUP BY fc
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($fAllRows as $fr) {
                $k = (string)$fr['fc'];
                if ($k !== '') {
                    $summary['forensic_counts_all'][$k] = (int)$fr['cnt'];
                }
            }

            $fCovRows = $db->query("
                SELECT UPPER(TRIM(COALESCE(q.Phan_Loai_Phap_Y, ''))) AS fc, COUNT(*) AS cnt
                FROM KHACHSAN k
                LEFT JOIN ANH_KHACHSAN ak
                       ON ak.Ma_Anh = (
                           SELECT ak2.Ma_Anh FROM ANH_KHACHSAN ak2
                           WHERE ak2.Ma_Khach_San = k.Ma_Khach_San
                           ORDER BY COALESCE(ak2.La_Anh_Chinh, 0) DESC, ak2.Thu_Tu_Hien_Thi ASC, ak2.Ma_Anh ASC
                           LIMIT 1
                       )
                LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                       ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(ak.Duong_Dan_Anh, '\\\\', '/'))
                GROUP BY fc
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($fCovRows as $fr) {
                $k = (string)$fr['fc'];
                if ($k !== '') {
                    $summary['forensic_cover_counts'][$k] = (int)$fr['cnt'];
                }
            }

            $summary['forensic_active_real_count'] =
                (int)($summary['forensic_counts']['REAL_PROPERTY_PHOTO'] ?? 0)
                + (int)($summary['forensic_counts']['REAL_ROOM_PHOTO'] ?? 0)
                + (int)($summary['forensic_counts']['REAL_GENERIC_ROOM_PHOTO'] ?? 0)
                + (int)($summary['forensic_counts']['REAL_GENERIC_HOTEL_PHOTO'] ?? 0)
                + (int)($summary['forensic_counts']['REAL_AMENITY_PHOTO'] ?? 0);

            $summary['forensic_active_prohibited_count'] =
                (int)($summary['forensic_counts']['GENERATED_GRAPHIC'] ?? 0)
                + (int)($summary['forensic_counts']['AI_GENERATED_IMAGE'] ?? 0)
                + (int)($summary['forensic_counts']['CGI_RENDER'] ?? 0)
                + (int)($summary['forensic_counts']['WIREFRAME'] ?? 0)
                + (int)($summary['forensic_counts']['DESTINATION_PHOTO'] ?? 0)
                + (int)($summary['forensic_counts']['WRONG_PROPERTY'] ?? 0);

            $provRow = $db->query("
                SELECT SUM(CASE WHEN Bang_Chung_Camera_Exif IS NOT NULL AND TRIM(Bang_Chung_Camera_Exif) <> '' THEN 1 ELSE 0 END) AS exif_cnt,
                       SUM(CASE WHEN Url_Trang_Nguon IS NOT NULL AND TRIM(Url_Trang_Nguon) <> '' THEN 1 ELSE 0 END) AS url_cnt,
                       SUM(CASE WHEN Trang_Thai_Ban_Quyen IN ('cc_attribution_required', 'cc0_public_domain')
                                     AND (Url_Trang_Nguon IS NULL OR TRIM(Url_Trang_Nguon) = '') THEN 1 ELSE 0 END) AS open_missing_url
                FROM QUAN_TRI_BAN_QUYEN_ANH
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
            $summary['provenance_exif_count']            = (int)($provRow['exif_cnt'] ?? 0);
            $summary['provenance_source_url_count']      = (int)($provRow['url_cnt'] ?? 0);
            $summary['open_licensed_missing_source_url'] = (int)($provRow['open_missing_url'] ?? 0);

            // [BC178 Governance v2.4] Exact vs generic cover split on public catalog (296 public hotels)
            $pubCovRows = $db->query("
                SELECT UPPER(TRIM(COALESCE(q.Phan_Loai_Phap_Y, ''))) AS fc, COUNT(*) AS cnt
                FROM KHACHSAN k
                LEFT JOIN ANH_KHACHSAN ak
                       ON ak.Ma_Anh = (
                           SELECT ak2.Ma_Anh FROM ANH_KHACHSAN ak2
                           WHERE ak2.Ma_Khach_San = k.Ma_Khach_San
                           ORDER BY COALESCE(ak2.La_Anh_Chinh, 0) DESC, ak2.Thu_Tu_Hien_Thi ASC, ak2.Ma_Anh ASC
                           LIMIT 1
                       )
                LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                       ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(ak.Duong_Dan_Anh, '\\\\', '/'))
                WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                  AND k.Trang_Thai IN ('active', 'reference')
                GROUP BY fc
            ")->fetchAll(PDO::FETCH_ASSOC);
            $pubTotal = 0;
            foreach ($pubCovRows as $pcr) {
                $c = (int)$pcr['cnt'];
                $pubTotal += $c;
                if ((string)$pcr['fc'] === 'REAL_PROPERTY_PHOTO') {
                    $summary['public_exact_property_covers'] = $c;
                } elseif ((string)$pcr['fc'] === 'REAL_GENERIC_HOTEL_PHOTO') {
                    $summary['public_generic_hotel_covers'] = $c;
                }
            }
            $summary['public_hotels_total'] = $pubTotal;
            $summary['public_exact_property_covers_pct'] = $pubTotal > 0
                ? round(($summary['public_exact_property_covers'] / $pubTotal) * 100, 2)
                : 0.0;
        } catch (Throwable $e) {
        }

        $summary['destination_audit'] = boGetDestinationPhotoAudit($db);
        $summary['three_way_parity']  = boGetImageThreeWayParityAudit($db);

        $summary['shared_room_library'] = boGetSharedRoomLibraryUsageSummary($db);
        if ($summary['shared_room_library_assets_count'] === 0 && !empty($summary['shared_room_library'])) {
            $summary['shared_room_library_assets_count'] = count($summary['shared_room_library']);
        }

        $summary['room_rights_flagged_count'] = (int)$db->query('SELECT COUNT(*) FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1')->fetchColumn();

        $stFp = $db->query("
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong)
            FROM LOAI_PHONG lp
            LEFT JOIN ANH_LOAI_PHONG a ON a.Ma_Loai_Phong = lp.Ma_Loai_Phong
            LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q
                   ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
            WHERE lp.Xac_Nhan_Quyen_Hinh_Anh = 1
              AND (
                  a.Ma_Anh IS NULL
                  OR q.Ma_Ban_Quyen IS NULL
                  OR q.Da_Xac_Minh_Thuong_Mai <> 1
                  OR q.Pham_Vi_Su_Dung <> 'partner_contract_licensed'
              )
        ");
        $summary['room_rights_false_positive'] = (int)$stFp->fetchColumn();

        $dupGroups = boGetPublicCrossHotelDuplicateGroups($db);
        $summary['public_cross_hotel_dup_groups'] = count($dupGroups);
        $missingDesc = 0;
        foreach ($dupGroups as $g) {
            foreach ($g['usages'] as $u) {
                if (($u['hotel_status'] ?? '') === 'reference' && !empty($u['mo_ta_missing'])) {
                    $missingDesc++;
                }
            }
        }
        $summary['missing_dup_disclaimer_rows'] = $missingDesc;

        $coverAudit = boGetHotelCoverUniquenessAudit($db, 6);
        $summary['cover_audit'] = [
            'total_hotels'              => (int)$coverAudit['total_hotels'],
            'total_hotels_audited'      => (int)($coverAudit['total_hotels_audited'] ?? $coverAudit['total_hotels']),
            'total_covers_audited'      => (int)$coverAudit['total_covers_audited'],
            'public_hotels'             => (int)($coverAudit['public_hotels'] ?? 0),
            'non_public_hotels'         => (int)($coverAudit['non_public_hotels'] ?? 0),
            'hotels_missing_cover'      => (int)$coverAudit['hotels_missing_cover'],
            'sha256_duplicate_groups'   => (int)$coverAudit['sha256_duplicate_groups'],
            'sha_dup_cover_groups'      => (int)($coverAudit['sha_dup_cover_groups'] ?? $coverAudit['sha256_duplicate_groups']),
            'dhash_near_dup_pairs'      => (int)$coverAudit['dhash_near_dup_pairs'],
            'phash_near_dup_pairs'      => (int)$coverAudit['phash_near_dup_pairs'],
            'combined_near_dup_pairs'   => (int)$coverAudit['combined_near_dup_pairs'],
            'perceptual_near_dup_pairs' => (int)($coverAudit['perceptual_near_dup_pairs'] ?? $coverAudit['combined_near_dup_pairs']),
            'is_clean'                  => !empty($coverAudit['is_clean']),
        ];
    } catch (Throwable $e) {
    }

    return $summary;
}

/**
 * [BC176 Governance v2.2] Trả về các nhóm ảnh phòng trùng lặp SHA-256 vi phạm liên khách sạn trên danh mục công khai.
 * Tự động loại trừ kho thư viện ảnh minh họa dùng chung hợp lệ (`thu_vien_dung_chung_hop_le` /
 * `shared_room_illustration` / `shared_bed_illustration` với `Cho_Phep_Tai_Su_Dung_Lien_KS = 1`).
 */
function boGetPublicCrossHotelDuplicateGroups(PDO $db): array
{
    $sql = "
        SELECT q.Sha256_Hash,
               q.Ma_Ban_Quyen,
               q.Duong_Dan_Anh AS Gov_Path,
               q.Vai_Tro_Anh,
               q.Trang_Thai_Ban_Quyen,
               q.Pham_Vi_Su_Dung,
               q.Da_Xac_Minh_Thuong_Mai,
               q.Nhom_Trung_Sha256,
               q.Trang_Thai_Trung_Lap,
               q.Ghi_Chu_Quan_Tri,
               a.Ma_Anh,
               a.Duong_Dan_Anh,
               a.Mo_Ta,
               lp.Ma_Loai_Phong,
               lp.Ten_Loai_Phong,
               lp.Xac_Nhan_Quyen_Hinh_Anh,
               ks.Ma_Khach_San,
               ks.Ten_Khach_San,
               ks.Ma_Doi_Tac,
               ks.Trang_Thai AS Hotel_Trang_Thai
        FROM   ANH_LOAI_PHONG a
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        JOIN   KHACHSAN ks   ON ks.Ma_Khach_San  = lp.Ma_Khach_San
        JOIN   QUAN_TRI_BAN_QUYEN_ANH q
               ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        WHERE  COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
          AND  ks.Trang_Thai IN ('active', 'reference')
          AND  q.Trang_Thai_Trung_Lap <> 'thu_vien_dung_chung_hop_le'
          AND  COALESCE(q.Cho_Phep_Tai_Su_Dung_Lien_KS, 0) = 0
          AND  COALESCE(q.Vai_Tro_Anh, 'real_room_photo') NOT IN ('shared_room_illustration', 'shared_bed_illustration')
          AND  q.Sha256_Hash IN (
               SELECT q2.Sha256_Hash
               FROM   ANH_LOAI_PHONG a2
               JOIN   LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = a2.Ma_Loai_Phong
               JOIN   KHACHSAN ks2   ON ks2.Ma_Khach_San  = lp2.Ma_Khach_San
               JOIN   QUAN_TRI_BAN_QUYEN_ANH q2
                      ON q2.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a2.Duong_Dan_Anh, '\\\\', '/'))
               WHERE  COALESCE(ks2.An_Danh_Muc_Chinh, 0) = 0
                 AND  ks2.Trang_Thai IN ('active', 'reference')
                 AND  q2.Trang_Thai_Trung_Lap <> 'thu_vien_dung_chung_hop_le'
                 AND  COALESCE(q2.Cho_Phep_Tai_Su_Dung_Lien_KS, 0) = 0
                 AND  COALESCE(q2.Vai_Tro_Anh, 'real_room_photo') NOT IN ('shared_room_illustration', 'shared_bed_illustration')
               GROUP  BY q2.Sha256_Hash
               HAVING COUNT(DISTINCT ks2.Ma_Khach_San) > 1
          )
        ORDER  BY q.Sha256_Hash ASC, ks.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC, a.Ma_Anh ASC
    ";

    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $grouped = [];
    foreach ($rows as $r) {
        $hash = (string)$r['Sha256_Hash'];
        if (!isset($grouped[$hash])) {
            $grouped[$hash] = [
                'sha256_hash'            => $hash,
                'sha256_prefix'          => substr($hash, 0, 16),
                'nhom_trung_sha256'      => (string)($r['Nhom_Trung_Sha256'] ?: ('sha256:' . substr($hash, 0, 16))),
                'involves_active_hotel'  => false,
                'distinct_paths'         => [],
                'hotel_ids'              => [],
                'ban_quyen_ids'          => [],
                'trang_thai_trung_lap'   => (string)$r['Trang_Thai_Trung_Lap'],
                'license_statuses'       => [],
                'usages'                 => [],
            ];
        }
        $hid  = (int)$r['Ma_Khach_San'];
        $path = (string)$r['Duong_Dan_Anh'];
        $bqId = (int)$r['Ma_Ban_Quyen'];
        $stH  = (string)$r['Hotel_Trang_Thai'];
        if ($stH === 'active') {
            $grouped[$hash]['involves_active_hotel'] = true;
        }
        $grouped[$hash]['distinct_paths'][$path] = true;
        $grouped[$hash]['hotel_ids'][$hid] = true;
        $grouped[$hash]['ban_quyen_ids'][$bqId] = $path;
        $grouped[$hash]['license_statuses'][(string)$r['Trang_Thai_Ban_Quyen']] = true;
        $grouped[$hash]['usages'][] = [
            'ma_anh'                  => (int)$r['Ma_Anh'],
            'ma_ban_quyen'            => $bqId,
            'ma_khach_san'            => $hid,
            'ten_khach_san'           => (string)$r['Ten_Khach_San'],
            'ma_doi_tac'              => $r['Ma_Doi_Tac'] !== null ? (int)$r['Ma_Doi_Tac'] : null,
            'hotel_status'            => $stH,
            'ma_loai_phong'           => (int)$r['Ma_Loai_Phong'],
            'ten_loai_phong'          => (string)$r['Ten_Loai_Phong'],
            'duong_dan_anh'           => $path,
            'mo_ta'                   => (string)($r['Mo_Ta'] ?? ''),
            'mo_ta_missing'           => trim((string)($r['Mo_Ta'] ?? '')) === '',
            'xac_nhan_quyen_hinh_anh' => (int)$r['Xac_Nhan_Quyen_Hinh_Anh'],
            'trang_thai_ban_quyen'    => (string)$r['Trang_Thai_Ban_Quyen'],
            'trang_thai_trung_lap'    => (string)$r['Trang_Thai_Trung_Lap'],
            'ghi_chu_quan_tri'        => (string)($r['Ghi_Chu_Quan_Tri'] ?? ''),
        ];
    }

    $result = [];
    foreach ($grouped as $g) {
        $g['distinct_paths']   = array_keys($g['distinct_paths']);
        $g['same_path_reuse']  = (count($g['distinct_paths']) === 1);
        $g['hotel_ids']        = array_keys($g['hotel_ids']);
        sort($g['hotel_ids']);
        $g['license_statuses'] = array_keys($g['license_statuses']);
        $result[] = $g;
    }

    usort($result, static function (array $a, array $b): int {
        if ($a['involves_active_hotel'] !== $b['involves_active_hotel']) {
            return $a['involves_active_hotel'] ? -1 : 1;
        }
        return strcmp($a['sha256_hash'], $b['sha256_hash']);
    });

    return $result;
}

/**
 * Truy vấn phân trang danh sách `QUAN_TRI_BAN_QUYEN_ANH` cho màn hình quản trị.
 */
function boListImageGovernanceRows(PDO $db, array $filters = [], int $page = 1, int $perPage = 20): array
{
    $page    = max(1, $page);
    $perPage = max(5, min(100, $perPage));
    $where   = ['1=1'];
    $params  = [];

    $status = trim((string)($filters['license_status'] ?? 'all'));
    $validStatuses = [
        'commercial_verified',
        'academic_reference_unlicensed',
        'cc_attribution_required',
        'cc0_public_domain',
        'demo_seed',
        'pending_review',
        'rejected',
    ];
    if (in_array($status, $validStatuses, true)) {
        $where[]       = 'q.Trang_Thai_Ban_Quyen = :st';
        $params[':st'] = $status;
    }

    $dupFilter = trim((string)($filters['dup_status'] ?? 'all'));
    if (in_array($dupFilter, ['duy_nhat', 'trung_lap_can_thay', 'ngoai_le_chuoi_cung_chu', 'thu_vien_dung_chung_hop_le'], true)) {
        $where[]        = 'q.Trang_Thai_Trung_Lap = :dup';
        $params[':dup'] = $dupFilter;
    }

    $roleFilter = trim((string)($filters['asset_role'] ?? 'all'));
    $validRoles = array_keys(boGetImageAssetRoleLabels());
    if (in_array($roleFilter, $validRoles, true)) {
        $where[]         = 'q.Vai_Tro_Anh = :role';
        $params[':role'] = $roleFilter;
    }

    $forensicFilter = strtoupper(trim((string)($filters['forensic_class'] ?? 'all')));
    $validForensics = array_keys(boGetImageForensicClassLabels());
    if (in_array($forensicFilter, $validForensics, true)) {
        $where[]             = 'q.Phan_Loai_Phap_Y = :forensic';
        $params[':forensic'] = $forensicFilter;
    }

    $activeRefOnly = !empty($filters['active_only']);
    if ($activeRefOnly) {
        $where[] = "(EXISTS (SELECT 1 FROM ANH_KHACHSAN ak WHERE TRIM(LEADING '/' FROM REPLACE(ak.Duong_Dan_Anh, '\\\\', '/')) = q.Duong_Dan_Anh) OR EXISTS (SELECT 1 FROM ANH_LOAI_PHONG al WHERE TRIM(LEADING '/' FROM REPLACE(al.Duong_Dan_Anh, '\\\\', '/')) = q.Duong_Dan_Anh))";
    }

    $q = trim((string)($filters['q'] ?? ''));
    if ($q !== '') {
        $where[]        = '(q.Duong_Dan_Anh LIKE :q1 OR q.Sha256_Hash LIKE :q2 OR COALESCE(q.Giay_Phep, \'\') LIKE :q3 OR COALESCE(q.Nguon_Goc, \'\') LIKE :q4 OR COALESCE(q.Ma_Hop_Dong_Doi_Tac, \'\') LIKE :q5 OR COALESCE(q.Tac_Gia_Anh, \'\') LIKE :q6 OR COALESCE(q.Url_Trang_Nguon, \'\') LIKE :q7 OR COALESCE(q.Bang_Chung_Camera_Exif, \'\') LIKE :q8 OR COALESCE(q.Phan_Loai_Phap_Y, \'\') LIKE :q9)';
        $like           = '%' . $q . '%';
        $params[':q1']  = $like;
        $params[':q2']  = $like;
        $params[':q3']  = $like;
        $params[':q4']  = $like;
        $params[':q5']  = $like;
        $params[':q6']  = $like;
        $params[':q7']  = $like;
        $params[':q8']  = $like;
        $params[':q9']  = $like;
    }

    $whereSql = implode(' AND ', $where);
    $stCnt = $db->prepare("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH q WHERE {$whereSql}");
    $stCnt->execute($params);
    $total = (int)$stCnt->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $sql = "
        SELECT q.*
        FROM   QUAN_TRI_BAN_QUYEN_ANH q
        WHERE  {$whereSql}
        ORDER  BY
               CASE WHEN q.Trang_Thai_Trung_Lap = 'trung_lap_can_thay' THEN 0 ELSE 1 END ASC,
               q.Da_Xac_Minh_Thuong_Mai DESC,
               q.Ma_Ban_Quyen ASC
        LIMIT  {$perPage} OFFSET {$offset}
    ";
    $stRows = $db->prepare($sql);
    $stRows->execute($params);
    $items = $stRows->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($items)) {
        $normPaths = [];
        foreach ($items as $it) {
            $np = trim((string)($it['Duong_Dan_Anh'] ?? ''));
            if ($np !== '') {
                $normPaths[$np] = true;
            }
        }
        $hotelCoverCntByPath = [];
        $roomRefCntByPath    = [];
        $hotelIdsByPath      = [];

        if (!empty($normPaths)) {
            $pathList = array_keys($normPaths);
            $ph       = implode(',', array_fill(0, count($pathList), '?'));

            try {
                $stAk = $db->prepare("
                    SELECT TRIM(LEADING '/' FROM REPLACE(Duong_Dan_Anh, '\\\\', '/')) AS p,
                           Ma_Khach_San
                    FROM ANH_KHACHSAN
                    WHERE TRIM(LEADING '/' FROM REPLACE(Duong_Dan_Anh, '\\\\', '/')) IN ({$ph})
                ");
                $stAk->execute($pathList);
                foreach ($stAk->fetchAll(PDO::FETCH_ASSOC) as $akRow) {
                    $p = (string)$akRow['p'];
                    $hotelCoverCntByPath[$p] = ($hotelCoverCntByPath[$p] ?? 0) + 1;
                    $hotelIdsByPath[$p][(int)$akRow['Ma_Khach_San']] = true;
                }
            } catch (Throwable $e) {
            }

            try {
                $stAl = $db->prepare("
                    SELECT TRIM(LEADING '/' FROM REPLACE(al.Duong_Dan_Anh, '\\\\', '/')) AS p,
                           al.Ma_Loai_Phong,
                           lp.Ma_Khach_San
                    FROM ANH_LOAI_PHONG al
                    LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = al.Ma_Loai_Phong
                    WHERE TRIM(LEADING '/' FROM REPLACE(al.Duong_Dan_Anh, '\\\\', '/')) IN ({$ph})
                ");
                $stAl->execute($pathList);
                $roomIdsByPath = [];
                foreach ($stAl->fetchAll(PDO::FETCH_ASSOC) as $alRow) {
                    $p = (string)$alRow['p'];
                    $roomIdsByPath[$p][(int)$alRow['Ma_Loai_Phong']] = true;
                    if (!empty($alRow['Ma_Khach_San'])) {
                        $hotelIdsByPath[$p][(int)$alRow['Ma_Khach_San']] = true;
                    }
                }
                foreach ($roomIdsByPath as $p => $rSet) {
                    $roomRefCntByPath[$p] = count($rSet);
                }
            } catch (Throwable $e) {
            }
        }

        foreach ($items as &$it) {
            $p = trim((string)($it['Duong_Dan_Anh'] ?? ''));
            $it['Hotel_Cover_Ref_Count'] = (int)($hotelCoverCntByPath[$p] ?? 0);
            $it['Room_Ref_Count']        = (int)($roomRefCntByPath[$p] ?? 0);
            $it['Hotel_Ref_Count']       = isset($hotelIdsByPath[$p]) ? count($hotelIdsByPath[$p]) : 0;
        }
        unset($it);
    }

    return [
        'items'       => $items,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
    ];
}

/**
 * Admin Tổng cập nhật trạng thái xử lý ảnh trùng lặp hoặc ghi chú quản trị trên `QUAN_TRI_BAN_QUYEN_ANH`.
 * Không bao giờ bật `Da_Xac_Minh_Thuong_Mai = 1` qua hàm này.
 */
function boUpdateImageGovernanceDuplicateStatus(
    PDO $db,
    int $banQuyenId,
    int $actorId,
    string $actorRole,
    string $targetDupStatus,
    string $note = ''
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'message'     => 'Chỉ Quản trị viên Tổng (Admin) mới được cập nhật trạng thái quản trị bản quyền ảnh.',
        ];
    }
    if ($banQuyenId <= 0 || !in_array($targetDupStatus, ['trung_lap_can_thay', 'ngoai_le_chuoi_cung_chu'], true)) {
        return [
            'success'     => false,
            'http_status' => 400,
            'message'     => 'Tham số cập nhật trạng thái trùng lặp ảnh không hợp lệ.',
        ];
    }

    $st = $db->prepare('SELECT * FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Ma_Ban_Quyen = :id LIMIT 1');
    $st->execute([':id' => $banQuyenId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'success'     => false,
            'http_status' => 404,
            'message'     => 'Không tìm thấy bản ghi ảnh #' . $banQuyenId . '.',
        ];
    }

    // Nếu đánh dấu ngoại lệ chuỗi cùng chủ: BẮT BUỘC tất cả khách sạn dùng cùng SHA-256 phải có cùng Ma_Doi_Tac != NULL
    if ($targetDupStatus === 'ngoai_le_chuoi_cung_chu') {
        $usages = boFindHotelsSharingImageSha256($db, (string)$row['Sha256_Hash']);
        $partnerIds = [];
        $hasNullPartner = false;
        foreach ($usages as $u) {
            if ($u['partner_id'] === null) {
                $hasNullPartner = true;
            } else {
                $partnerIds[(int)$u['partner_id']] = true;
            }
        }
        if (empty($usages) || $hasNullPartner || count($partnerIds) !== 1) {
            boLogImageGovernanceBlockedEvent(
                $db,
                $actorId,
                $actorRole,
                "Blocked ngoai_le_chuoi_cung_chu on QUAN_TRI_BAN_QUYEN_ANH #{$banQuyenId}: hotels do not share a single verified Ma_Doi_Tac"
            );
            return [
                'success'     => false,
                'http_status' => 422,
                'message'     => 'Từ chối gán ngoại lệ chuỗi cùng chủ (HTTP 422): Các khách sạn dùng chung SHA-256 này không thuộc cùng một đối tác (Ma_Doi_Tac) đã xác minh.',
            ];
        }
    }

    $cleanNote = trim($note);
    $upd = $db->prepare('
        UPDATE QUAN_TRI_BAN_QUYEN_ANH
        SET Trang_Thai_Trung_Lap = :dup,
            Ghi_Chu_Quan_Tri     = COALESCE(NULLIF(:gc, \'\'), Ghi_Chu_Quan_Tri),
            Ma_Nguoi_Duyet       = :uid,
            Ngay_Duyet           = NOW()
        WHERE Ma_Ban_Quyen = :id
    ');
    $upd->execute([
        ':dup' => $targetDupStatus,
        ':gc'  => mb_substr($cleanNote, 0, 500, 'UTF-8'),
        ':uid' => $actorId,
        ':id'  => $banQuyenId,
    ]);

    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'IMAGE_GOVERNANCE_DUP_UPDATED',
            'info',
            $actorId,
            $actorRole,
            "Updated QUAN_TRI_BAN_QUYEN_ANH #{$banQuyenId} Trang_Thai_Trung_Lap={$targetDupStatus}"
        );
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã cập nhật trạng thái xử lý ảnh trùng #' . $banQuyenId . ' sang "' . $targetDupStatus . '".',
    ];
}

/**
 * Thao tác vệ sinh 1 chạm (idempotent): rà soát và đưa về 0 mọi cờ `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1`
 * không có đủ chứng từ bản quyền thương mại trong `QUAN_TRI_BAN_QUYEN_ANH`.
 */
function boReconcileUnverifiedRoomImageRightsFlags(PDO $db, int $actorId, string $actorRole): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên Tổng mới được thực hiện đối soát cờ bản quyền ảnh.'];
    }

    $roomIds = $db->query('SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1')->fetchAll(PDO::FETCH_COLUMN);
    $resetCount = 0;
    $stImgs = $db->prepare('SELECT Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid');
    $stReset = $db->prepare('UPDATE LOAI_PHONG SET Xac_Nhan_Quyen_Hinh_Anh = 0, Nguoi_Cap_Nhat = :uid, Ngay_Cap_Nhat = NOW() WHERE Ma_Loai_Phong = :rid');

    foreach ($roomIds as $rawRid) {
        $rid = (int)$rawRid;
        $stImgs->execute([':rid' => $rid]);
        $imgs = $stImgs->fetchAll(PDO::FETCH_COLUMN);
        $allValid = !empty($imgs);
        if ($allValid) {
            foreach ($imgs as $path) {
                $chk = boCanMarkImageCommercialVerified($db, (string)$path);
                if (empty($chk['allowed'])) {
                    $allValid = false;
                    break;
                }
            }
        }
        if (!$allValid) {
            $stReset->execute([':uid' => $actorId, ':rid' => $rid]);
            $resetCount += $stReset->rowCount();
        }
    }

    if ($resetCount > 0 && function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'IMAGE_RIGHTS_RECONCILED',
            'info',
            $actorId,
            $actorRole,
            "Reset {$resetCount} false-positive LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh flags back to 0"
        );
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'reset_count' => $resetCount,
        'message'     => $resetCount > 0
            ? "Đã rà soát và đặt lại {$resetCount} cờ LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh sai lệch về 0."
            : 'Toàn bộ cờ LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh đang sạch (0 bản ghi dương tính giả).',
    ];
}

/**
 * Thao tác vệ sinh 1 chạm (idempotent): gắn nhãn chú thích trung thực `ANH_LOAI_PHONG.Mo_Ta`
 * cho mọi ảnh tham khảo nằm trong nhóm trùng lặp SHA-256 liên khách sạn còn đang trống `Mo_Ta`.
 */
function boTagDuplicateReferenceDisclaimers(PDO $db, int $actorId, string $actorRole): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên Tổng mới được gắn nhãn chú thích ảnh trùng lặp.'];
    }

    $groups  = boGetPublicCrossHotelDuplicateGroups($db);
    $upd     = $db->prepare('UPDATE ANH_LOAI_PHONG SET Mo_Ta = :mt WHERE Ma_Anh = :aid AND (Mo_Ta IS NULL OR TRIM(Mo_Ta) = \'\')');
    $tagged  = 0;
    foreach ($groups as $g) {
        foreach ($g['usages'] as $u) {
            if (($u['hotel_status'] ?? '') === 'reference' && !empty($u['mo_ta_missing'])) {
                $upd->execute([':mt' => BO_IMG_GOV_DUP_DISCLAIMER, ':aid' => (int)$u['ma_anh']]);
                $tagged += $upd->rowCount();
            }
        }
    }

    if ($tagged > 0 && function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'IMAGE_DUPLICATE_DISCLAIMERS_TAGGED',
            'info',
            $actorId,
            $actorRole,
            "Tagged honest reference disclaimer on {$tagged} duplicate ANH_LOAI_PHONG rows"
        );
    }

    return [
        'success'      => true,
        'http_status'  => 200,
        'tagged_count' => $tagged,
        'message'      => $tagged > 0
            ? "Đã gắn nhãn minh bạch cho {$tagged} bản ghi ảnh tham khảo trùng SHA-256."
            : 'Toàn bộ ảnh tham khảo trong 13 nhóm trùng lặp SHA-256 đã có chú thích minh bạch đầy đủ.',
    ];
}

/**
 * Tự động ghi nhận một tệp ảnh mới tải lên vào `QUAN_TRI_BAN_QUYEN_ANH` ở trạng thái `pending_review`
 * (Da_Xac_Minh_Thuong_Mai = 0, tuyệt đối không tự xác nhận thương mại).
 */
function boRegisterUploadedImageInGovernance(
    PDO $db,
    string $relativePath,
    string $absolutePath,
    string $sourceNote = 'hotel_portal_upload',
    string $assetRole = 'real_room_photo'
): bool {
    $normPath = boNormalizeImageGovernancePath($relativePath);
    if ($normPath === '' || !is_file($absolutePath)) {
        return false;
    }
    $hash = @hash_file('sha256', $absolutePath);
    if (!is_string($hash) || strlen($hash) !== 64) {
        return false;
    }
    $validRoles = array_keys(boGetImageAssetRoleLabels());
    if (!in_array($assetRole, $validRoles, true)) {
        $assetRole = 'real_room_photo';
    }
    $imgSize = @getimagesize($absolutePath);
    $imgW    = ($imgSize && !empty($imgSize[0])) ? (int)$imgSize[0] : null;
    $imgH    = ($imgSize && !empty($imgSize[1])) ? (int)$imgSize[1] : null;
    $imgAr   = ($imgW !== null && $imgH !== null && $imgH > 0) ? round($imgW / $imgH, 4) : null;

    try {
        $stDup = $db->prepare('SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Sha256_Hash = :h AND Duong_Dan_Anh <> :p');
        $stDup->execute([':h' => $hash, ':p' => $normPath]);
        $isDup = ((int)$stDup->fetchColumn() > 0);
        $dupGroup = $isDup ? ('sha256:' . substr($hash, 0, 16)) : null;
        $dupState = $isDup ? 'trung_lap_can_thay' : 'duy_nhat';

        $forensicClass = match ($assetRole) {
            'hotel_cover', 'hotel_gallery' => 'REAL_PROPERTY_PHOTO',
            'illustrative_hotel_cover'     => 'REAL_GENERIC_HOTEL_PHOTO',
            'shared_room_illustration', 'shared_bed_illustration' => 'REAL_GENERIC_ROOM_PHOTO',
            'destination_banner'           => 'DESTINATION_PHOTO',
            default                        => 'REAL_ROOM_PHOTO',
        };

        $stmt = $db->prepare("
            INSERT INTO QUAN_TRI_BAN_QUYEN_ANH (
                Duong_Dan_Anh, Vai_Tro_Anh, Phan_Loai_Phap_Y, Cho_Phep_Tai_Su_Dung_Lien_KS,
                Sha256_Hash, Chieu_Rong, Chieu_Cao, Ty_Le_Khung_Hinh,
                Trang_Thai_Ban_Quyen, Pham_Vi_Su_Dung,
                Da_Xac_Minh_Thuong_Mai, Can_Ghi_Nguon_Tac_Gia, Nguon_Goc,
                Nhom_Trung_Sha256, Trang_Thai_Trung_Lap
            ) VALUES (
                :p, :role, :fc, 0,
                :h, :w, :ht, :ar,
                'pending_review', 'internal_illustrative_demo',
                0, 0, :src,
                :dg, :ds
            )
            ON DUPLICATE KEY UPDATE
                Phan_Loai_Phap_Y     = COALESCE(Phan_Loai_Phap_Y, VALUES(Phan_Loai_Phap_Y)),
                Sha256_Hash          = VALUES(Sha256_Hash),
                Chieu_Rong           = VALUES(Chieu_Rong),
                Chieu_Cao            = VALUES(Chieu_Cao),
                Ty_Le_Khung_Hinh     = VALUES(Ty_Le_Khung_Hinh),
                Nhom_Trung_Sha256    = VALUES(Nhom_Trung_Sha256),
                Trang_Thai_Trung_Lap = VALUES(Trang_Thai_Trung_Lap)
        ");
        $stmt->execute([
            ':p'    => $normPath,
            ':role' => $assetRole,
            ':fc'   => $forensicClass,
            ':h'    => $hash,
            ':w'    => $imgW,
            ':ht'   => $imgH,
            ':ar'   => $imgAr,
            ':src'  => mb_substr($sourceNote, 0, 500, 'UTF-8'),
            ':dg'   => $dupGroup,
            ':ds'   => $dupState,
        ]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
