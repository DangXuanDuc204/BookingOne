<?php
/**
 * includes/hotel-management-functions.php
 * Nghiệp vụ quản lý Khách sạn (KHACHSAN) & Danh mục Loại phòng (LOAI_PHONG)
 * dành cho Quản trị viên (admin) và Chủ khách sạn / Đối tác (hotel_admin).
 *
 * Nguyên tắc bảo mật & toàn vẹn dữ liệu:
 * - Đối tác (hotel_admin) chỉ xem/sửa khách sạn thuộc quyền sở hữu (DOITAC) hoặc phân công (PHANCONG_ADMIN_KHACHSAN).
 * - Đối tác KHÔNG được tự duyệt KHACHSAN.Trang_Thai từ 'pending' sang 'active'.
 * - Không xóa cứng LOAI_PHONG đã phát sinh đơn đặt (DATPHONG_PHONG), tồn phòng (PHONG_TON) hoặc lịch sử giá (GIA_PHONG / LICH_SU_GIA_PHONG).
 */

if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}
if (!function_exists('boCanMarkImageCommercialVerified') && is_file(__DIR__ . '/image-governance-functions.php')) {
    require_once __DIR__ . '/image-governance-functions.php';
}
if (!function_exists('boClassifyRoomCapacityFit') && is_file(__DIR__ . '/capacity-fit-functions.php')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}

function makeRoomTypeSlug(string $text): string
{
    if (function_exists('_makeSlugKS')) {
        return str_replace('_', '-', _makeSlugKS($text));
    }
    $text = trim(mb_strtolower($text, 'UTF-8'));
    if (function_exists('iconv')) {
        $conv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if (is_string($conv) && $conv !== '') {
            $text = $conv;
        }
    }
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim((string)$text, '-');
    return $text !== '' ? $text : 'loai-phong';
}

/**
 * Lấy danh sách khách sạn thuộc quyền quản lý của user.
 */
function getManageableHotelsForPartner(PDO $db, int $userId, string $role): array
{
    if ($userId <= 0) {
        return [];
    }
    if (in_array($role, ['admin', 'super_admin'], true)) {
        $stmt = $db->query("
            SELECT k.*, tt.Ten_Tinh_Thanh, d.Ten_Doi_Tac
            FROM   KHACHSAN k
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            LEFT JOIN DOITAC d      ON d.Ma_Doi_Tac    = k.Ma_Doi_Tac
            ORDER  BY k.Ma_Khach_San ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($role === 'hotel_admin') {
        $stmt = $db->prepare("
            SELECT DISTINCT k.*, tt.Ten_Tinh_Thanh, d.Ten_Doi_Tac
            FROM   KHACHSAN k
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            LEFT JOIN DOITAC d      ON d.Ma_Doi_Tac    = k.Ma_Doi_Tac
            WHERE  (d.Ma_Nguoi_Dung = :uid1 AND d.Trang_Thai = 'active')
                OR EXISTS (
                    SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN pak
                    WHERE  pak.Ma_Khach_San = k.Ma_Khach_San
                      AND  pak.Ma_Nguoi_Dung = :uid2
                )
            ORDER  BY k.Ma_Khach_San ASC
        ");
        $stmt->execute([':uid1' => $userId, ':uid2' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    return [];
}

/**
 * Kiểm tra quyền quản lý một khách sạn cụ thể ở backend.
 */
function userCanManageHotel(PDO $db, int $userId, string $role, int $hotelId): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin'], true)) {
        return [
            'allowed'     => false,
            'http_status' => 403,
            'message'     => 'Bạn không có quyền quản lý khách sạn và loại phòng.',
            'hotel'       => null,
        ];
    }
    if ($hotelId <= 0) {
        return [
            'allowed'     => false,
            'http_status' => 400,
            'message'     => 'Mã khách sạn không hợp lệ.',
            'hotel'       => null,
        ];
    }

    $st = $db->prepare('SELECT * FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $st->execute([':hid' => $hotelId]);
    $hotel = $st->fetch(PDO::FETCH_ASSOC);
    if (!$hotel) {
        return [
            'allowed'     => false,
            'http_status' => 404,
            'message'     => 'Không tìm thấy khách sạn.',
            'hotel'       => null,
        ];
    }

    if (in_array($role, ['admin', 'super_admin'], true)) {
        return ['allowed' => true, 'http_status' => 200, 'message' => 'OK', 'hotel' => $hotel];
    }

    $stOwn = $db->prepare("
        SELECT 1
        FROM   KHACHSAN k
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE  k.Ma_Khach_San = :hid
          AND  (
               (d.Ma_Nguoi_Dung = :uid1 AND d.Trang_Thai = 'active')
               OR EXISTS (
                   SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN pak
                   WHERE  pak.Ma_Khach_San = k.Ma_Khach_San
                     AND  pak.Ma_Nguoi_Dung = :uid2
               )
          )
        LIMIT 1
    ");
    $stOwn->execute([':hid' => $hotelId, ':uid1' => $userId, ':uid2' => $userId]);
    if (!$stOwn->fetchColumn()) {
        return [
            'allowed'     => false,
            'http_status' => 403,
            'message'     => 'Bạn không có quyền thao tác trên khách sạn của đối tác khác.',
            'hotel'       => null,
        ];
    }

    return ['allowed' => true, 'http_status' => 200, 'message' => 'OK', 'hotel' => $hotel];
}

/**
 * Cập nhật thông tin khách sạn (KHÔNG cho phép đối tác tự đổi Trang_Thai từ pending sang active).
 */
function updateManagedHotelInfo(PDO $db, int $userId, string $role, array $input): array
{
    $hotelId = (int)($input['ma_khach_san'] ?? 0);
    $perm    = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }

    $tenKS     = trim((string)($input['ten_khach_san'] ?? ''));
    $maTinh    = (int)($input['ma_tinh_thanh'] ?? 0);
    $diaChi    = trim((string)($input['dia_chi'] ?? ''));
    $loaiHinh  = trim((string)($input['loai_hinh'] ?? 'Khách sạn'));
    $soSao     = (int)($input['so_sao'] ?? 3);
    $moTaNgan  = trim((string)($input['mo_ta_ngan'] ?? ''));
    $moTaCT    = trim((string)($input['mo_ta_chi_tiet'] ?? ''));
    $viDoRaw   = trim((string)($input['vi_do'] ?? ''));
    $kinhDoRaw = trim((string)($input['kinh_do'] ?? ''));

    if ($tenKS === '' || mb_strlen($tenKS, 'UTF-8') > 200) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tên khách sạn không được để trống và tối đa 200 ký tự.'];
    }
    if ($diaChi === '' || mb_strlen($diaChi, 'UTF-8') > 255) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Địa chỉ khách sạn không hợp lệ.'];
    }
    if ($soSao < 1 || $soSao > 5) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Số sao khách sạn phải từ 1 đến 5.'];
    }
    if ($loaiHinh === '') {
        $loaiHinh = 'Khách sạn';
    }

    $stTinh = $db->prepare("SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Ma_Tinh_Thanh = :tid AND Trang_Thai = 'active' LIMIT 1");
    $stTinh->execute([':tid' => $maTinh]);
    if (!$stTinh->fetchColumn()) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tỉnh/Thành phố không hợp lệ.'];
    }

    $viDoToSave   = null;
    $kinhDoToSave = null;
    $stPrevCoord = $db->prepare('SELECT Vi_Do, Kinh_Do, Trang_Thai FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stPrevCoord->execute([':hid' => $hotelId]);
    $prevHotel = $stPrevCoord->fetch(PDO::FETCH_ASSOC) ?: [];

    $viDoToSave   = null;
    $kinhDoToSave = null;
    $geoWarning   = '';
    $coordChanged = false;
    $provinceMatch = true;

    if ($viDoRaw !== '' || $kinhDoRaw !== '') {
        $coordCheck = validateHotelCoordinates($viDoRaw, $kinhDoRaw);
        if (empty($coordCheck['valid'])) {
            return ['success' => false, 'http_status' => 400, 'message' => $coordCheck['message'] ?: 'Tọa độ khách sạn không hợp lệ.'];
        }
        $latVal = (float)$coordCheck['vi_do'];
        $lngVal = (float)$coordCheck['kinh_do'];
        $geoCheck = validateVietnamHotelLocation($latVal, $lngVal, $maTinh, $diaChi);
        if (empty($geoCheck['valid'])) {
            return ['success' => false, 'http_status' => 400, 'message' => $geoCheck['message']];
        }
        $viDoToSave   = (string)$coordCheck['vi_do'];
        $kinhDoToSave = (string)$coordCheck['kinh_do'];
        $geoWarning   = (string)($geoCheck['warning'] ?? '');
        $provinceMatch = !empty($geoCheck['province_match']);

        $oldLat = isset($prevHotel['Vi_Do']) && $prevHotel['Vi_Do'] !== null ? (float)$prevHotel['Vi_Do'] : null;
        $oldLng = isset($prevHotel['Kinh_Do']) && $prevHotel['Kinh_Do'] !== null ? (float)$prevHotel['Kinh_Do'] : null;
        $coordChanged = ($oldLat === null || $oldLng === null || abs($latVal - $oldLat) > 0.0001 || abs($lngVal - $oldLng) > 0.0001);
    }

    // Đối tác sửa vị trí hoặc tọa độ lệch tỉnh/thành không được vượt qua kiểm duyệt: đưa về pending để Admin duyệt
    $forcePendingForPartner = ($role === 'hotel_admin' && ($coordChanged || !$provinceMatch));

    // Lưu ý: Không cho phép đối tác tự duyệt từ 'pending' sang 'active'
    $upd = $db->prepare("
        UPDATE KHACHSAN
        SET Ten_Khach_San = :ten,
            Ma_Tinh_Thanh = :tinh,
            Dia_Chi = :dc,
            Loai_Hinh = :lh,
            So_Sao = :sao,
            Mo_Ta_Ngan = :mtn,
            Mo_Ta_Chi_Tiet = :mtct,
            Vi_Do = :lat,
            Kinh_Do = :lng,
            " . ($forcePendingForPartner ? "Trang_Thai = 'pending',\n            " : "") . "Ngay_Cap_Nhat = NOW()
        WHERE Ma_Khach_San = :hid
    ");
    $upd->execute([
        ':ten'  => $tenKS,
        ':tinh' => $maTinh,
        ':dc'   => $diaChi,
        ':lh'   => mb_substr($loaiHinh, 0, 100, 'UTF-8'),
        ':sao'  => $soSao,
        ':mtn'  => $moTaNgan !== '' ? mb_substr($moTaNgan, 0, 500, 'UTF-8') : null,
        ':mtct' => $moTaCT !== '' ? $moTaCT : null,
        ':lat'  => $viDoToSave,
        ':lng'  => $kinhDoToSave,
        ':hid'  => $hotelId,
    ]);

    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    $msg = 'Đã cập nhật thông tin khách sạn thành công.';
    if ($forcePendingForPartner) {
        $msg .= ' Thay đổi vị trí của đối tác cần Quản trị viên kiểm duyệt trước khi hiển thị công khai (trạng thái chuyển về Chờ duyệt).';
    }
    if ($geoWarning !== '') {
        $msg .= ' ' . $geoWarning;
    }

    return [
        'success'      => true,
        'http_status'  => 200,
        'message'      => $msg,
        'warning'      => $geoWarning,
        'needs_review' => $forcePendingForPartner || !$provinceMatch,
    ];
}

/**
 * [BC91.1 & BC91.2] Danh mục hạng phòng đề xuất đối chiếu từ nguồn website chính thức của khách sạn thiếu LOAI_PHONG.
 * CHỈ DÙNG ĐỂ ĐỐI CHIẾU & NẠP BIỂU MẪU — tuyệt đối không tự động ghi vào MySQL.
 */
function getOfficialRoomProposalsCatalog(): array
{
    return [
        191 => [
            'hotel_id'   => 191,
            'hotel_name' => 'Park Hyatt Saigon',
            'city'       => 'TP. Hồ Chí Minh',
            'source_url' => 'https://www.hyatt.com/en-US/hotel/vietnam/park-hyatt-saigon/saiph/rooms',
            'rooms'      => [
                ['name' => 'Park Room (King / Twin)', 'area_m2' => 34, 'area' => '34 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Park Deluxe King (Pool / Garden Access)', 'area_m2' => 41, 'area' => '41 m²', 'beds' => '1 giường King (sân hiên ra hồ bơi/vườn)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Park Suite', 'area_m2' => 70, 'area' => '70 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL chuẩn (tối đa 3 khách · TE chưa xác minh)'],
                ['name' => 'Lam Son Suite', 'area_m2' => 78, 'area' => '78 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL chuẩn (tối đa 3 khách · TE chưa xác minh)'],
                ['name' => 'Two-Bedroom Family Suite', 'area_m2' => 105, 'area' => '105 m²', 'beds' => '1 phòng King + 1 phòng 2 giường đơn', 'max_adults' => 4, 'max_children' => null, 'cap' => '4 NL · TE chưa xác minh'],
            ],
        ],
        181 => [
            'hotel_id'   => 181,
            'hotel_name' => 'Lotte Hotel Saigon',
            'city'       => 'TP. Hồ Chí Minh',
            'source_url' => 'https://www.lottehotel.com/saigon-hotel/en/rooms.html',
            'rooms'      => [
                ['name' => 'Deluxe Room (City / River View)', 'area_m2' => 37, 'area' => '37 m²', 'beds' => '1 giường King hoặc 2 giường đơn', 'max_adults' => 2, 'max_children' => null, 'cap' => 'Tối đa 2 khách · TE chưa xác minh'],
                ['name' => 'Executive Room (City / River View)', 'area_m2' => 37, 'area' => '37 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Executive Lounge)', 'max_adults' => 2, 'max_children' => null, 'cap' => 'Tối đa 2 khách · TE chưa xác minh'],
                ['name' => 'Deluxe Suite', 'area_m2' => 74, 'area' => '74 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => 'Tối đa 2 khách · TE chưa xác minh'],
            ],
        ],
        146 => [
            'hotel_id'   => 146,
            'hotel_name' => 'Meliá Hanoi',
            'city'       => 'Hà Nội',
            'source_url' => 'https://www.melia.com/en/hotels/vietnam/hanoi/melia-hanoi/rooms',
            'rooms'      => [
                ['name' => 'Deluxe Room', 'area_m2' => 32, 'area' => '32 m²', 'beds' => '1 giường King hoặc 2 giường đơn', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'The Level Premium Room', 'area_m2' => 32, 'area' => '32 m²', 'beds' => '1 giường King hoặc 2 giường đơn (tầng The Level)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'The Level Suite', 'area_m2' => 68, 'area' => '68 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
            ],
        ],
        157 => [
            'hotel_id'   => 157,
            'hotel_name' => 'JW Marriott Phu Quoc Emerald Bay Resort & Spa',
            'city'       => 'Phú Quốc',
            'source_url' => 'https://www.marriott.com/en-us/hotels/pqcjw-jw-marriott-phu-quoc-emerald-bay-resort-and-spa/rooms/',
            'rooms'      => [
                ['name' => 'Emerald Bay View Room', 'area_m2' => 53, 'area' => '53 m²', 'beds' => '1 giường King hoặc 2 giường đôi (Double)', 'max_adults' => 2, 'max_children' => null, 'cap' => 'Tối đa 3 khách · TE chưa tách riêng'],
                ['name' => 'Rue de Lamarck Room', 'area_m2' => 61, 'area' => '61 m²', 'beds' => '1 giường King hoặc 2 giường đôi (Double)', 'max_adults' => 2, 'max_children' => null, 'cap' => 'Tối đa 3 khách · TE chưa tách riêng'],
                ['name' => 'Turquoise Suite', 'area_m2' => 90, 'area' => '90 m²', 'beds' => '1 giường King + sofa bed, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => 'Tối đa 3 khách · TE chưa tách riêng'],
                ['name' => 'Three-Bedroom Villa', 'area_m2' => 400, 'area' => '400 m²', 'beds' => '3 phòng ngủ (2 King + 2 giường đôi), hồ bơi riêng', 'max_adults' => 6, 'max_children' => null, 'cap' => '6 NL · TE chưa xác minh'],
            ],
        ],
        303 => [
            'hotel_id'   => 303,
            'hotel_name' => 'Pullman Danang Beach Resort',
            'city'       => 'Đà Nẵng',
            'source_url' => 'https://www.pullman-danang.com/rooms-suites/',
            'rooms'      => [
                ['name' => 'Superior Room', 'area_m2' => 42, 'area' => '42 m²', 'beds' => '1 giường Queen hoặc 2 giường đơn (Single)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Deluxe Room', 'area_m2' => 42, 'area' => '42 m²', 'beds' => '1 giường Queen hoặc 2 giường đơn (Single)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Junior Suite', 'area_m2' => 72, 'area' => '72 m²', 'beds' => '1 giường King, phòng khách riêng & bồn Jacuzzi', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Family Suite (2 Bedrooms)', 'area_m2' => 122, 'area' => '122 m²', 'beds' => '1 phòng King + 1 phòng Hollywood Twin', 'max_adults' => 4, 'max_children' => null, 'cap' => '4 NL · TE chưa xác minh'],
            ],
        ],
        152 => [
            'hotel_id'   => 152,
            'hotel_name' => 'Vinpearl Resort Nha Trang',
            'city'       => 'Nha Trang',
            'source_url' => 'https://vinpearl.com/en/hotels/vinpearl-resort-nha-trang',
            'rooms'      => [
                ['name' => 'Deluxe Room', 'area_m2' => 32, 'area' => '32 m²', 'beds' => '1 giường Queen hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Grand Deluxe Room', 'area_m2' => 42, 'area' => '42 m²', 'beds' => '1 giường King/Queen hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Junior Suite', 'area_m2' => 45, 'area' => '42–48 m²', 'beds' => '1 giường King', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Deluxe Suite', 'area_m2' => 62, 'area' => '52–73 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Presidential Suite', 'area_m2' => 251, 'area' => '251 m²', 'beds' => '1 giường King, phòng khách & phòng ăn riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Three-Bedroom Villa', 'area_m2' => 370, 'area' => '370 m²', 'beds' => '3 phòng ngủ, hồ bơi riêng', 'max_adults' => 6, 'max_children' => null, 'cap' => '6 NL · TE chưa xác minh'],
            ],
        ],
        201 => [
            'hotel_id'   => 201,
            'hotel_name' => 'Hilton Da Nang',
            'city'       => 'Đà Nẵng',
            'source_url' => 'https://www.hilton.com/en/hotels/dadhitw-hilton-da-nang/rooms/',
            'rooms'      => [
                ['name' => 'King / Twin Guest Room', 'area_m2' => 37, 'area' => '36–37 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Family Twin Guest Room', 'area_m2' => 37, 'area' => '37 m²', 'beds' => '2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Executive Room (King / Twin)', 'area_m2' => 37, 'area' => '37 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Executive Lounge)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'King One Bedroom Suite', 'area_m2' => 60, 'area' => '60 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Family Connecting Room', 'area_m2' => 74, 'area' => '74 m²', 'beds' => '2 phòng thông nhau (King + Twin)', 'max_adults' => 4, 'max_children' => null, 'cap' => '4 NL · TE chưa xác minh'],
                ['name' => 'King Two Bedroom Presidential Suite', 'area_m2' => 202, 'area' => '202 m²', 'beds' => '2 phòng ngủ (King + Twin), phòng khách & bếp', 'max_adults' => 4, 'max_children' => null, 'cap' => '4 NL · TE chưa xác minh'],
            ],
        ],
        154 => [
            'hotel_id'   => 154,
            'hotel_name' => 'Sheraton Nha Trang Hotel & Spa',
            'city'       => 'Nha Trang',
            'source_url' => 'https://www.marriott.com/en-us/hotels/nhasi-sheraton-nha-trang-hotel-and-spa/rooms/',
            'rooms'      => [
                ['name' => 'Deluxe Room (Ocean View)', 'area_m2' => 33, 'area' => '32–33 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Club Room (Ocean View)', 'area_m2' => 33, 'area' => '33 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Club Lounge)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Premium Deluxe Room', 'area_m2' => 41, 'area' => '41 m²', 'beds' => '1 giường King hoặc 2 giường đơn', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Junior Suite', 'area_m2' => 49, 'area' => '49 m²', 'beds' => '1 giường King, ban công hướng biển', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Executive Suite', 'area_m2' => 70, 'area' => '70 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Two-Bedroom Apartment', 'area_m2' => 174, 'area' => '174 m²', 'beds' => '2 phòng ngủ, bếp riêng', 'max_adults' => 4, 'max_children' => null, 'cap' => '4 NL · TE chưa xác minh'],
            ],
        ],
        172 => [
            'hotel_id'   => 172,
            'hotel_name' => 'Holiday Inn Resort Ho Tram Beach',
            'city'       => 'Vũng Tàu',
            'source_url' => 'https://thegrandhotram.com/en/accommodation/holiday-inn-resort/',
            'rooms'      => [
                ['name' => 'Standard Room (King / Twin)', 'area_m2' => 39, 'area' => '39 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => '1-Bedroom Suite', 'area_m2' => 48, 'area' => '48 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => '2-Bedroom Suite (Ocean View)', 'area_m2' => 84, 'area' => '84 m²', 'beds' => '2 phòng ngủ, phòng khách & 2 phòng tắm', 'max_adults' => 4, 'max_children' => null, 'cap' => '4 NL · TE chưa xác minh'],
            ],
        ],
        176 => [
            'hotel_id'   => 176,
            'hotel_name' => 'Hoiana Hotel & Suites',
            'city'       => 'Hội An',
            'source_url' => 'https://www.hoiana.com/stay/hoiana-hotel-suites/',
            'rooms'      => [
                ['name' => 'Superior Suite', 'area_m2' => 70, 'area' => '70 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Deluxe Ocean View Suite', 'area_m2' => 80, 'area' => '80 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Executive Ocean View Suite', 'area_m2' => 160, 'area' => '160 m²', 'beds' => '1 giường King, phòng khách & phòng ăn riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Sky Pool Suite', 'area_m2' => 215, 'area' => '215 m²', 'beds' => '1 giường King, hồ bơi riêng trên cao', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
            ],
        ],
        304 => [
            'hotel_id'   => 304,
            'hotel_name' => 'Liberty Central Nha Trang Hotel',
            'city'       => 'Nha Trang',
            'source_url' => 'https://libertycentralnhatrang.com/',
            'rooms'      => [
                ['name' => 'Deluxe Room', 'area_m2' => 27, 'area' => '27 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Premier Ocean View Room', 'area_m2' => 27, 'area' => '27 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Twin)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Executive Room', 'area_m2' => 30, 'area' => '30 m²', 'beds' => '1 giường King hoặc 2 giường đơn (Executive Lounge)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Signature Ocean View Room', 'area_m2' => 35, 'area' => '35 m²', 'beds' => '1 giường King, tầm nhìn vịnh Nha Trang', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Liberty Central Suite', 'area_m2' => 45, 'area' => '45–55 m²', 'beds' => '1 giường King, phòng khách riêng', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
            ],
        ],
        298 => [
            'hotel_id'   => 298,
            'hotel_name' => 'Ana Mandara Villas Dalat Resort & Spa',
            'city'       => 'Đà Lạt',
            'source_url' => 'https://anamandara-resort.com/',
            'rooms'      => [
                ['name' => 'Le Petit Room', 'area_m2' => 22, 'area' => '22 m²', 'beds' => '1 giường đôi (Double)', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Villa Room', 'area_m2' => 28, 'area' => '28 m²', 'beds' => '1 giường Queen/Double hoặc 2 giường đơn', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Villa Studio', 'area_m2' => 40, 'area' => '40 m²', 'beds' => '1 giường King/Queen, góc tiếp khách', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Villa Suite', 'area_m2' => 52, 'area' => '52 m²', 'beds' => '1 giường King, phòng khách & lò sưởi', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Grande Suite', 'area_m2' => 65, 'area' => '65 m²', 'beds' => '1 giường King, không gian biệt thự cổ', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
                ['name' => 'Bellevue Suite', 'area_m2' => 70, 'area' => '70 m²', 'beds' => '1 giường King, ban công toàn cảnh 270°', 'max_adults' => 2, 'max_children' => null, 'cap' => '2 NL · TE chưa xác minh'],
            ],
        ],
    ];
}

/**
 * Ghi nhận nhật ký bổ sung & kiểm duyệt loại phòng (BC91.2).
 */
function recordRoomTypeModerationLog(
    PDO $db,
    int $roomTypeId,
    int $hotelId,
    string $roomName,
    string $action,
    ?string $prevStatus,
    string $nextStatus,
    ?string $sourceRef,
    int $confirmedSpecs,
    int $confirmedImage,
    int $userId,
    string $role,
    string $note = ''
): void {
    try {
        $ins = $db->prepare("
            INSERT INTO LICH_SU_KIEM_DUYET_LOAI_PHONG (
                Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hanh_Dong,
                Trang_Thai_Truoc, Trang_Thai_Sau, Nguon_Du_Lieu,
                Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh,
                Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :hid, :rname, :act,
                :prev_st, :next_st, :src,
                :cf_spec, :cf_img,
                :uid, :urole, :note
            )
        ");
        $ins->execute([
            ':rid'     => $roomTypeId,
            ':hid'     => $hotelId,
            ':rname'   => mb_substr($roomName, 0, 150, 'UTF-8'),
            ':act'     => mb_substr($action, 0, 40, 'UTF-8'),
            ':prev_st' => $prevStatus,
            ':next_st' => mb_substr($nextStatus, 0, 30, 'UTF-8'),
            ':src'     => ($sourceRef !== null && $sourceRef !== '') ? mb_substr($sourceRef, 0, 500, 'UTF-8') : null,
            ':cf_spec' => $confirmedSpecs ? 1 : 0,
            ':cf_img'  => $confirmedImage ? 1 : 0,
            ':uid'     => $userId,
            ':urole'   => mb_substr($role, 0, 40, 'UTF-8'),
            ':note'    => $note !== '' ? $note : null,
        ]);
    } catch (Throwable $e) {
        // Không làm gián đoạn giao dịch nếu bảng lịch sử chưa khởi tạo ở môi trường cũ
    }
}

/**
 * Lấy nhật ký bổ sung & kiểm duyệt loại phòng gần đây của một khách sạn.
 */
function getRoomTypeModerationLogs(PDO $db, int $hotelId, int $limit = 20): array
{
    try {
        $stmt = $db->prepare("
            SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
            FROM LICH_SU_KIEM_DUYET_LOAI_PHONG l
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Ma_Nguoi_Thuc_Hien
            WHERE l.Ma_Khach_San = :hid
            ORDER BY l.Ma_Lich_Su DESC
            LIMIT " . max(1, min(100, $limit)) . "
        ");
        $stmt->execute([':hid' => $hotelId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Lấy danh sách loại phòng của một khách sạn kèm số lượng bản ghi phụ thuộc & thông tin kiểm duyệt.
 */
function getHotelRoomTypesForAdmin(PDO $db, int $hotelId): array
{
    $stmt = $db->prepare("
        SELECT lp.*,
               u1.Ho_Ten AS Ten_Nguoi_Cap_Nhat,
               u2.Ho_Ten AS Ten_Nguoi_Duyet,
               (SELECT COUNT(*) FROM DATPHONG_PHONG dpp WHERE dpp.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS So_Don_Lien_Quan,
               (SELECT COUNT(*) FROM PHONG_TON pt WHERE pt.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS So_Lich_Ton,
               (SELECT COUNT(*) FROM GIA_PHONG gp WHERE gp.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS So_Lich_Gia,
               (SELECT COUNT(*) FROM LICH_SU_GIA_PHONG ls WHERE ls.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS So_Lich_Su_Gia
        FROM   LOAI_PHONG lp
        LEFT JOIN NGUOIDUNG u1 ON u1.Ma_Nguoi_Dung = lp.Nguoi_Cap_Nhat
        LEFT JOIN NGUOIDUNG u2 ON u2.Ma_Nguoi_Dung = lp.Nguoi_Duyet
        WHERE  lp.Ma_Khach_San = :hid
        ORDER  BY FIELD(lp.Trang_Thai, 'pending', 'active', 'inactive'), lp.Ma_Loai_Phong ASC
    ");
    $stmt->execute([':hid' => $hotelId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * [BC91.2] Thêm mới hoặc cập nhật loại phòng có kiểm duyệt cho đúng khách sạn thuộc quyền quản lý.
 * - Kiểm tra trùng tên loại phòng trong cùng khách sạn.
 * - Khi thêm mới: bắt buộc có nguồn đối chiếu + chủ động xác nhận thông số phòng & quyền sử dụng hình ảnh.
 * - Đối tác (hotel_admin) thêm mới luôn vào trạng thái 'pending' chờ Admin duyệt; không tự mở active.
 * - Ghi nhận người thực hiện, nguồn dữ liệu, thời điểm cập nhật; tuyệt đối KHÔNG tự thêm GIA_PHONG hoặc PHONG_TON.
 */
function saveManagedRoomType(PDO $db, int $userId, string $role, array $input): array
{
    $hotelId    = (int)($input['ma_khach_san'] ?? 0);
    $roomTypeId = (int)($input['ma_loai_phong'] ?? 0);

    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }

    $existingRoom = null;
    if ($roomTypeId > 0) {
        $stRoom = $db->prepare('SELECT * FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid LIMIT 1');
        $stRoom->execute([':rid' => $roomTypeId]);
        $existingRoom = $stRoom->fetch(PDO::FETCH_ASSOC);
        if (!$existingRoom) {
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng cần cập nhật.'];
        }
        if ((int)$existingRoom['Ma_Khach_San'] !== $hotelId) {
            return ['success' => false, 'http_status' => 403, 'message' => 'Không được phép sửa loại phòng thuộc khách sạn khác.'];
        }
    }

    $tenLP       = trim((string)($input['ten_loai_phong'] ?? ''));
    $loaiGiuong  = trim((string)($input['loai_giuong'] ?? ''));
    $dienTich    = $input['dien_tich_m2'] ?? '';
    $rawMaxAdult = array_key_exists('so_nguoi_lon_toi_da', $input)
        ? trim((string)$input['so_nguoi_lon_toi_da'])
        : (isset($existingRoom['So_Nguoi_Lon_Toi_Da']) && $existingRoom['So_Nguoi_Lon_Toi_Da'] !== null ? (string)(int)$existingRoom['So_Nguoi_Lon_Toi_Da'] : '');
    $sellModeTarget = strtolower(trim((string)($input['trang_thai_mo_ban'] ?? ($existingRoom['Trang_Thai_Mo_Ban'] ?? 'tham_khao'))));
    if (!in_array($sellModeTarget, ['mo_ban', 'tham_khao', 'cho_xac_minh', 'tam_ngung'], true)) {
        $sellModeTarget = (string)($existingRoom['Trang_Thai_Mo_Ban'] ?? 'tham_khao');
    }
    $isGoLiveRoom = ($sellModeTarget === 'mo_ban');
    $childMode   = trim((string)($input['chinh_sach_tre_em'] ?? ''));
    $rawMaxChild = trim((string)($input['so_tre_em_toi_da'] ?? ''));
    $rawSoPhong  = trim((string)($input['so_luong_phong'] ?? ''));
    $trangThai   = trim((string)($input['trang_thai'] ?? 'pending'));
    $moTaNgan    = trim((string)($input['mo_ta_ngan'] ?? ''));
    $moTaCT      = trim((string)($input['mo_ta_chi_tiet'] ?? ''));
    $nguonDL     = trim((string)($input['nguon_du_lieu'] ?? ''));
    $imgMode     = trim((string)($input['che_do_hinh_anh'] ?? 'default_system'));
    $customImg   = trim((string)($input['duong_dan_anh_rieng'] ?? ''));
    $roomLibPath = trim((string)($input['room_library_path'] ?? ''));
    $cfSpecs     = !empty($input['xac_nhan_thong_so']) && (string)$input['xac_nhan_thong_so'] === '1';
    $cfImg       = !empty($input['xac_nhan_quyen_hinh_anh']) && (string)$input['xac_nhan_quyen_hinh_anh'] === '1';

    // [BC176 Section XXI] Hạng phòng chuẩn, tổng sức chứa, chính sách tuổi trẻ em, giường phụ & cấu hình đa giường
    $hangPhongChuan = trim((string)($input['hang_phong_chuan'] ?? ($existingRoom['Hang_Phong_Chuan'] ?? '')));
    $validRoomCats  = boGetCanonicalRoomCategories();
    if ($hangPhongChuan !== '' && !isset($validRoomCats[$hangPhongChuan])) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Hạng phòng chuẩn không thuộc danh mục hợp lệ của BookingOne.'];
    }
    $hangPhongToSave = ($hangPhongChuan !== '') ? $hangPhongChuan : null;

    $rawTotalCap  = trim((string)($input['tong_suc_chua_toi_da'] ?? ''));
    $childAgePol  = trim((string)($input['chinh_sach_tuoi_tre_em'] ?? ($existingRoom['Chinh_Sach_Tuoi_Tre_Em'] ?? '')));
    $allowExtraBed = array_key_exists('cho_phep_giuong_phu', $input)
        ? (!empty($input['cho_phep_giuong_phu']) && (string)$input['cho_phep_giuong_phu'] !== '0' ? 1 : 0)
        : (int)($existingRoom['Cho_Phep_Giuong_Phu'] ?? 0);
    $rawExtraFee  = array_key_exists('phi_giuong_phu', $input)
        ? trim((string)$input['phi_giuong_phu'])
        : (isset($existingRoom['Phi_Giuong_Phu']) && $existingRoom['Phi_Giuong_Phu'] !== null ? (string)$existingRoom['Phi_Giuong_Phu'] : '');

    $extraFeeToSave = null;
    if ($allowExtraBed === 1 && $rawExtraFee !== '') {
        if (!is_numeric($rawExtraFee) || (float)$rawExtraFee < 0 || (float)$rawExtraFee > 50000000) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Phí giường phụ phải là số không âm (0 – 50.000.000 VNĐ).'];
        }
        $extraFeeToSave = round((float)$rawExtraFee, 2);
    } elseif ($rawExtraFee !== '' && (!is_numeric($rawExtraFee) || (float)$rawExtraFee < 0)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Phí giường phụ không được nhận giá trị âm.'];
    }

    // Parse multi-bed repeater inputs when submitted from BC176 Room Editor
    $bedEditorSubmitted = !empty($input['bed_editor_submitted']) || is_array($input['bed_type_id'] ?? null) || is_array($input['bed_configs'] ?? null);
    $validatedBeds      = [];
    $cauHinhLinhHoat    = (int)($existingRoom['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0);
    if ($bedEditorSubmitted) {
        $canonicalBeds = boGetCanonicalBedTypes($db);
        $bedsById      = [];
        foreach ($canonicalBeds as $cb) {
            $bedsById[(int)$cb['Ma_Loai_Giuong']] = $cb;
        }
        $rawBedRows = [];
        if (is_array($input['bed_configs'] ?? null)) {
            $rawBedRows = $input['bed_configs'];
        } else {
            $bTypes  = is_array($input['bed_type_id'] ?? null) ? $input['bed_type_id'] : [];
            $bQtys   = is_array($input['bed_qty'] ?? null) ? $input['bed_qty'] : [];
            $bGroups = is_array($input['bed_group'] ?? null) ? $input['bed_group'] : [];
            $bZones  = is_array($input['bed_zone'] ?? null) ? $input['bed_zone'] : [];
            $bNotes  = is_array($input['bed_note'] ?? null) ? $input['bed_note'] : [];
            $rowCnt  = max(count($bTypes), count($bQtys));
            for ($bi = 0; $bi < $rowCnt; $bi++) {
                $rawBedRows[] = [
                    'Nhom_Cau_Hinh'    => $bGroups[$bi] ?? 1,
                    'Ma_Loai_Giuong'   => $bTypes[$bi] ?? 0,
                    'So_Luong_Giuong'  => $bQtys[$bi] ?? 0,
                    'Vi_Tri_Phong_Ngu' => $bZones[$bi] ?? '',
                    'Ghi_Chu'          => $bNotes[$bi] ?? '',
                ];
            }
        }
        $mergedBeds = [];
        $distinctGroups = [];
        foreach ($rawBedRows as $bRow) {
            $btIdRaw = $bRow['Ma_Loai_Giuong'] ?? ($bRow['bed_type_id'] ?? '');
            $bqRaw   = $bRow['So_Luong_Giuong'] ?? ($bRow['bed_qty'] ?? '');
            $bgRaw   = $bRow['Nhom_Cau_Hinh'] ?? ($bRow['bed_group'] ?? 1);
            $bzRaw   = trim((string)($bRow['Vi_Tri_Phong_Ngu'] ?? ($bRow['bed_zone'] ?? '')));
            $bnRaw   = trim((string)($bRow['Ghi_Chu'] ?? ($bRow['bed_note'] ?? '')));

            if ((string)$btIdRaw === '' && (string)$bqRaw === '' && $bzRaw === '') {
                continue;
            }
            if (!is_numeric($bqRaw) || (int)$bqRaw <= 0 || (int)$bqRaw > 20 || (string)(int)$bqRaw !== trim((string)$bqRaw)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Số lượng giường ở mỗi dòng phải là số nguyên dương từ 1 đến 20 (không chấp nhận số 0 hoặc số âm).'];
            }
            $btId = (int)$btIdRaw;
            if (!isset($bedsById[$btId])) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Loại giường chuẩn được chọn không hợp lệ.'];
            }
            $bg = (int)$bgRaw;
            if ($bg < 1 || $bg > 5) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Nhóm cấu hình giường (Nhom_Cau_Hinh) phải nằm trong khoảng 1–5.'];
            }
            $zoneClean = mb_substr($bzRaw, 0, 80, 'UTF-8');
            $noteClean = $bnRaw !== '' ? mb_substr($bnRaw, 0, 255, 'UTF-8') : null;
            $tupleKey  = $bg . '|' . $btId . '|' . mb_strtolower($zoneClean, 'UTF-8');
            if (!isset($mergedBeds[$tupleKey])) {
                $mergedBeds[$tupleKey] = [
                    'Nhom_Cau_Hinh'     => $bg,
                    'Ma_Loai_Giuong'    => $btId,
                    'Ten_Tieng_Viet'    => (string)$bedsById[$btId]['Ten_Tieng_Viet'],
                    'Ma_Code'           => (string)$bedsById[$btId]['Ma_Code'],
                    'Suc_Chua_Mac_Dinh' => (int)$bedsById[$btId]['Suc_Chua_Mac_Dinh'],
                    'La_Giuong_Phu'     => (int)$bedsById[$btId]['La_Giuong_Phu'],
                    'So_Luong_Giuong'   => (int)$bqRaw,
                    'Vi_Tri_Phong_Ngu'  => $zoneClean,
                    'Ghi_Chu'           => $noteClean,
                ];
            } else {
                $mergedBeds[$tupleKey]['So_Luong_Giuong'] = min(20, $mergedBeds[$tupleKey]['So_Luong_Giuong'] + (int)$bqRaw);
            }
            $distinctGroups[$bg] = true;
        }
        if (empty($mergedBeds)) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng cấu hình ít nhất 1 giường hợp lệ (số lượng > 0) cho hạng phòng.'];
        }
        $validatedBeds   = array_values($mergedBeds);
        $cauHinhLinhHoat = count($distinctGroups) > 1 ? 1 : 0;
        $autoBedSummary  = boFormatBedConfigRowsVi($validatedBeds);
        if ($autoBedSummary !== '') {
            $loaiGiuong = $autoBedSummary;
        }
    }

    if ($tenLP === '' || mb_strlen($tenLP, 'UTF-8') > 150) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tên loại phòng không được để trống và tối đa 150 ký tự.'];
    }
    if ($loaiGiuong === '' || mb_strlen($loaiGiuong, 'UTF-8') > 150) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Loại giường không được để trống và tối đa 150 ký tự.'];
    }
    if (!is_numeric($dienTich) || (float)$dienTich <= 0 || (float)$dienTich > 2000) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Diện tích phòng (m²) phải lớn hơn 0 và không vượt quá 2000.'];
    }

    // [BC178 Layer 7] Bảo toàn NULL trên hạng phòng tham_khao / cho_xac_minh khi chưa khai báo người lớn;
    // chỉ bắt buộc So_Nguoi_Lon_Toi_Da > 0 & Tong_Suc_Chua_Toi_Da >= So_Nguoi_Lon_Toi_Da khi mở bán (mo_ban).
    $maxAdult = null;
    if ($rawMaxAdult === '') {
        if ($isGoLiveRoom) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Hạng phòng đang mở bán trực tuyến (mo_ban) bắt buộc khai báo Sức chứa người lớn tối đa từ 1 đến 20.'];
        }
        $maxAdult = null;
    } else {
        if (!ctype_digit($rawMaxAdult) || (int)$rawMaxAdult < 1 || (int)$rawMaxAdult > 20) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Sức chứa người lớn tối đa phải là số nguyên từ 1 đến 20 (hoặc để trống trên phòng tham khảo chưa xác minh).'];
        }
        $maxAdult = (int)$rawMaxAdult;
    }

    // 1. Tách rõ chính sách trẻ em: 'unverified' -> NULL (Chưa xác minh), 'not_allowed' -> 0 (Không cho phép TE), 'verified' -> 1..15
    $maxChild = null;
    if ($childMode === 'unverified') {
        $maxChild = null;
    } elseif ($childMode === 'not_allowed') {
        $maxChild = 0;
    } elseif ($childMode === 'verified') {
        if ($rawMaxChild === '' || !ctype_digit($rawMaxChild) || (int)$rawMaxChild < 1 || (int)$rawMaxChild > 15) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Khi chọn Đã xác minh sức chứa trẻ em, số trẻ em tối đa phải từ 1 đến 15 (nếu không nhận trẻ em hãy chọn Không cho phép trẻ em).'];
        }
        $maxChild = (int)$rawMaxChild;
    } else {
        if ($rawMaxChild === '') {
            $maxChild = null;
        } elseif (!is_numeric($rawMaxChild) || (int)$rawMaxChild < 0 || (int)$rawMaxChild > 15) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Sức chứa trẻ em tối đa phải từ 0 đến 15 hoặc để trống (Chưa xác minh).'];
        } else {
            $maxChild = (int)$rawMaxChild;
        }
    }

    // [BC176 + BC178 Layer 7] Kiểm tra cứng Tong_Suc_Chua_Toi_Da >= So_Nguoi_Lon_Toi_Da khi đã khai báo người lớn; bảo toàn NULL khi cả 2 cùng trống trên phòng tham_khao
    if ($rawTotalCap !== '') {
        if (!ctype_digit($rawTotalCap) || (int)$rawTotalCap < 1 || (int)$rawTotalCap > 30) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Tổng sức chứa tối đa (người lớn + trẻ em) phải là số nguyên từ 1 đến 30.'];
        }
        $tongSucChua = (int)$rawTotalCap;
        if ($maxAdult !== null && $tongSucChua < $maxAdult) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Tổng sức chứa tối đa (' . $tongSucChua . ' khách) không được nhỏ hơn số người lớn tối đa (' . $maxAdult . ' người lớn).'];
        }
    } else {
        if ($maxAdult !== null) {
            $defaultCap  = $maxAdult + ($maxChild !== null ? $maxChild : 0);
            $tongSucChua = isset($existingRoom['Tong_Suc_Chua_Toi_Da']) && (int)$existingRoom['Tong_Suc_Chua_Toi_Da'] >= $maxAdult
                ? (int)$existingRoom['Tong_Suc_Chua_Toi_Da']
                : min(30, max($maxAdult, $defaultCap));
        } else {
            // Cả So_Nguoi_Lon_Toi_Da và Tong_Suc_Chua_Toi_Da đều bỏ trống trên phòng tham_khao -> giữ NULL (UNKNOWN_CAPACITY), không tự bịa số
            $tongSucChua = null;
        }
    }

    // 2. Số lượng phòng vật lý (So_Luong_Phong): để trống / 0 = NULL (Chưa xác minh, không giả định mặc định 1 phòng vật lý)
    $soPhong = null;
    if ($rawSoPhong !== '' && $rawSoPhong !== '0') {
        if (!ctype_digit($rawSoPhong) || (int)$rawSoPhong < 1 || (int)$rawSoPhong > 500) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Số lượng phòng vật lý nếu đã xác minh phải là số nguyên từ 1 đến 500 (hoặc để trống nếu chưa xác minh).'];
        }
        $soPhong = (int)$rawSoPhong;
    }

    // [BC176] Bảo vệ đơn đặt phòng tương lai đã xác nhận (KHÔNG làm hỏng đơn hiện hữu khi giảm sức chứa / số phòng vật lý)
    $futureBookingCaution = '';
    if ($roomTypeId > 0) {
        $bookingGuard = boCheckRoomTypeConfirmedFutureBookingConflict(
            $db,
            $roomTypeId,
            $maxAdult,
            $maxChild,
            $tongSucChua,
            $soPhong
        );
        if (!empty($bookingGuard['blocking'])) {
            return [
                'success'     => false,
                'http_status' => 409,
                'error_code'  => 'confirmed_future_booking_conflict',
                'conflicts'   => $bookingGuard['conflicts'] ?? [],
                'message'     => (string)$bookingGuard['message'],
            ];
        }
        if (!empty($bookingGuard['has_active_future_bookings'])) {
            $futureBookingCaution = ' Lưu ý: Loại phòng đang có ' . (int)$bookingGuard['active_bookings_count'] . ' đơn tương lai đang hiệu lực (các đơn đã xác nhận được giữ nguyên, không bị thay đổi).';
        }
    }

    if (!in_array($trangThai, ['pending', 'active', 'inactive'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái loại phòng không hợp lệ.'];
    }
    if (!in_array($imgMode, ['default_system', 'custom_licensed', 'room_library'], true)) {
        $imgMode = ($customImg !== '') ? 'custom_licensed' : (($roomLibPath !== '') ? 'room_library' : 'default_system');
    }
    $usingRoomLibrary = ($imgMode === 'room_library' && $roomLibPath !== '');
    if ($usingRoomLibrary) {
        $libClean = ltrim(str_replace('\\', '/', $roomLibPath), '/');
        $rootDir  = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
        if (!preg_match('#^assets/images/room_library/[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$#', $libClean) || !is_file($rootDir . '/' . $libClean)) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Ảnh minh họa thư viện phòng được chọn không tồn tại trong assets/images/room_library/.'];
        }
        $roomLibPath = $libClean;
    }
    $usingCustomImage = ($imgMode === 'custom_licensed' || ($customImg !== '' && !$usingRoomLibrary));
    if ($usingCustomImage) {
        if ($customImg === '' || mb_strlen($customImg, 'UTF-8') > 255) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Khi chọn gắn ảnh khách sạn riêng, vui lòng cung cấp đường dẫn ảnh nội bộ hợp lệ.'];
        }
        if (preg_match('#^https?://#i', $customImg) || strpos($customImg, '..') !== false) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Không được nhúng trực tiếp URL ảnh bên ngoài hoặc đường dẫn không an toàn. Chỉ sử dụng ảnh đã được cấp phép lưu nội bộ.'];
        }
        if (!$cfImg) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Khi gắn ảnh khách sạn riêng, bắt buộc xác nhận có quyền sử dụng hình ảnh hợp pháp.'];
        }
        // [BC174 IMG-GOV-P1-01] Cưỡng chế kiểm tra quyền bản quyền thương mại & trùng SHA-256 trước khi cho bật Xac_Nhan_Quyen_Hinh_Anh=1
        if (function_exists('boCanMarkImageCommercialVerified')) {
            $imgGovCheck = boCanMarkImageCommercialVerified($db, $customImg);
            if (empty($imgGovCheck['allowed'])) {
                if (function_exists('boLogImageGovernanceBlockedEvent')) {
                    boLogImageGovernanceBlockedEvent(
                        $db,
                        $userId,
                        $role,
                        'Blocked saveManagedRoomType Xac_Nhan_Quyen_Hinh_Anh=1 on KS #' . $hotelId . ' path=' . $customImg . ' code=' . (string)($imgGovCheck['error_code'] ?? 'denied')
                    );
                }
                return [
                    'success'     => false,
                    'http_status' => 422,
                    'error_code'  => (string)($imgGovCheck['error_code'] ?? 'commercial_verification_denied'),
                    'message'     => (string)($imgGovCheck['message'] ?? 'Từ chối bật Xac_Nhan_Quyen_Hinh_Anh = 1 (HTTP 422): Ảnh chưa có chứng từ bản quyền thương mại hợp lệ.'),
                ];
            }
        }
    }

    // Kiểm tra trùng loại phòng trong cùng khách sạn (không phân biệt hoa thường / khoảng trắng đầu cuối)
    $stDup = $db->prepare("
        SELECT Ma_Loai_Phong, Ten_Loai_Phong
        FROM LOAI_PHONG
        WHERE Ma_Khach_San = :hid
          AND LOWER(TRIM(Ten_Loai_Phong)) = LOWER(TRIM(:ten))
          AND (:rid = 0 OR Ma_Loai_Phong != :rid2)
        LIMIT 1
    ");
    $stDup->execute([':hid' => $hotelId, ':ten' => $tenLP, ':rid' => $roomTypeId, ':rid2' => $roomTypeId]);
    $dupRow = $stDup->fetch(PDO::FETCH_ASSOC);
    if ($dupRow) {
        return [
            'success'     => false,
            'http_status' => 409,
            'message'     => 'Loại phòng "' . $tenLP . '" đã tồn tại trong khách sạn này (#' . (int)$dupRow['Ma_Loai_Phong'] . '). Không cho phép thêm trùng loại phòng.',
        ];
    }

    $isAdminReviewer = in_array($role, ['admin', 'super_admin', 'operator'], true);

    // Khi thêm phòng mới (hoặc chuyển từ pending sang active): bắt buộc nguồn đối chiếu & xác nhận thông số; quyền ảnh chỉ bắt buộc khi dùng ảnh riêng
    $prevStatus = $existingRoom ? (string)($existingRoom['Trang_Thai'] ?? 'active') : null;
    $requiresConfirmation = ($roomTypeId === 0) || ($prevStatus === 'pending' && $trangThai === 'active');

    if ($requiresConfirmation) {
        if ($nguonDL === '' || mb_strlen($nguonDL, 'UTF-8') > 500) {
            return [
                'success'     => false,
                'http_status' => 400,
                'message'     => 'Vui lòng nhập Nguồn đối chiếu dữ liệu hợp lệ (URL công bố chính thức hoặc hồ sơ đối tác xác minh, tối đa 500 ký tự).',
            ];
        }
        if (!$cfSpecs) {
            return [
                'success'     => false,
                'http_status' => 400,
                'message'     => 'Vui lòng chủ động tích xác nhận đã đối chiếu đúng Tên phòng, Diện tích, Loại giường và Sức chứa.',
            ];
        }
    }

    // Đối tác (hotel_admin) không được tự duyệt sang active khi thêm mới hoặc khi phòng đang pending
    if (!$isAdminReviewer) {
        if ($roomTypeId === 0 || $prevStatus === 'pending') {
            $trangThai = 'pending';
        }
    }

    $sourceToSave = $nguonDL !== '' ? mb_substr($nguonDL, 0, 500, 'UTF-8') : ($existingRoom['Nguon_Du_Lieu'] ?? null);
    $cfSpecsVal   = $cfSpecs ? 1 : (int)($existingRoom['Xac_Nhan_Thong_So'] ?? 0);
    // [BC176] Ảnh từ thư viện dùng chung KHÔNG BAO GIỜ bật Xac_Nhan_Quyen_Hinh_Anh = 1
    $cfImgVal     = ($usingCustomImage && !$usingRoomLibrary) ? ($cfImg ? 1 : 0) : 0;
    $childAgeSave = $childAgePol !== '' ? mb_substr($childAgePol, 0, 255, 'UTF-8') : null;

    if ($roomTypeId > 0) {
        $setApprovedSql = '';
        $paramsUpd = [
            ':ten'     => $tenLP,
            ':mtn'     => $moTaNgan !== '' ? mb_substr($moTaNgan, 0, 500, 'UTF-8') : null,
            ':mtct'    => $moTaCT !== '' ? $moTaCT : null,
            ':dt'      => round((float)$dienTich, 2),
            ':adult'   => $maxAdult,
            ':child'   => $maxChild,
            ':giuong'  => mb_substr($loaiGiuong, 0, 150, 'UTF-8'),
            ':sl'      => $soPhong,
            ':st'      => $trangThai,
            ':src'     => $sourceToSave,
            ':cf_spec' => $cfSpecsVal,
            ':cf_img'  => $cfImgVal,
            ':hpc'     => $hangPhongToSave,
            ':totcap'  => $tongSucChua,
            ':cage'    => $childAgeSave,
            ':xbed'    => $allowExtraBed,
            ':xfee'    => $extraFeeToSave,
            ':flex'    => $cauHinhLinhHoat,
            ':uid_upd' => $userId,
            ':rid'     => $roomTypeId,
            ':hid'     => $hotelId,
        ];
        if ($isAdminReviewer && $prevStatus !== 'active' && $trangThai === 'active') {
            $setApprovedSql = ', Nguoi_Duyet = :uid_app, Ngay_Duyet = NOW()';
            $paramsUpd[':uid_app'] = $userId;
        }
        $upd = $db->prepare("
            UPDATE LOAI_PHONG
            SET Ten_Loai_Phong = :ten,
                Mo_Ta_Ngan = :mtn,
                Mo_Ta_Chi_Tiet = :mtct,
                Dien_Tich_M2 = :dt,
                So_Nguoi_Lon_Toi_Da = :adult,
                So_Tre_Em_Toi_Da = :child,
                Loai_Giuong = :giuong,
                So_Luong_Phong = :sl,
                Trang_Thai = :st,
                Nguon_Du_Lieu = :src,
                Xac_Nhan_Thong_So = :cf_spec,
                Xac_Nhan_Quyen_Hinh_Anh = :cf_img,
                Hang_Phong_Chuan = :hpc,
                Tong_Suc_Chua_Toi_Da = :totcap,
                Chinh_Sach_Tuoi_Tre_Em = :cage,
                Cho_Phep_Giuong_Phu = :xbed,
                Phi_Giuong_Phu = :xfee,
                Cau_Hinh_Giuong_Linh_Hoat = :flex,
                Nguoi_Cap_Nhat = :uid_upd,
                Ngay_Cap_Nhat = NOW()
                {$setApprovedSql}
            WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid
        ");
        $upd->execute($paramsUpd);

        if ($bedEditorSubmitted && !empty($validatedBeds)) {
            boSyncRoomTypeBedConfigs($db, $roomTypeId, $validatedBeds);
        }
        if (!empty($input['room_amenities_submitted'])) {
            $amIds = is_array($input['room_amenity_ids'] ?? null) ? $input['room_amenity_ids'] : [];
            boSyncRoomTypeAmenities($db, $roomTypeId, $amIds);
        }
        if ($usingRoomLibrary && $roomLibPath !== '') {
            boAttachRoomLibraryImage($db, $userId, $role, $hotelId, $roomTypeId, $roomLibPath, true);
        }

        recordRoomTypeModerationLog(
            $db,
            $roomTypeId,
            $hotelId,
            $tenLP,
            ($prevStatus === 'pending' && $trangThai === 'active') ? 'duyet_phong' : 'cap_nhat',
            $prevStatus,
            $trangThai,
            $sourceToSave,
            $cfSpecsVal,
            $cfImgVal,
            $userId,
            $role,
            'Cập nhật thông số loại phòng & cấu hình giường'
        );

        if (function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        return [
            'success'      => true,
            'http_status'  => 200,
            'room_type_id' => $roomTypeId,
            'message'      => 'Đã cập nhật loại phòng #' . $roomTypeId . ' thành công.' . $futureBookingCaution,
        ];
    }

    $approvedBy = ($isAdminReviewer && $trangThai === 'active') ? $userId : null;
    $slug       = makeRoomTypeSlug($tenLP) . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $ins        = $db->prepare("
        INSERT INTO LOAI_PHONG (
            Ma_Khach_San, Ten_Loai_Phong, Slug, Mo_Ta_Ngan, Mo_Ta_Chi_Tiet,
            Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Loai_Giuong, So_Luong_Phong,
            Trang_Thai, Nguon_Du_Lieu, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh,
            Hang_Phong_Chuan, Tong_Suc_Chua_Toi_Da, Chinh_Sach_Tuoi_Tre_Em,
            Cho_Phep_Giuong_Phu, Phi_Giuong_Phu, Cau_Hinh_Giuong_Linh_Hoat,
            Nguoi_Cap_Nhat, Nguoi_Duyet, Ngay_Duyet
        ) VALUES (
            :hid, :ten, :slug, :mtn, :mtct,
            :dt, :adult, :child, :giuong, :sl,
            :st, :src, :cf_spec, :cf_img,
            :hpc, :totcap, :cage,
            :xbed, :xfee, :flex,
            :uid_upd, :uid_app, " . ($approvedBy !== null ? 'NOW()' : 'NULL') . "
        )
    ");
    $ins->execute([
        ':hid'     => $hotelId,
        ':ten'     => $tenLP,
        ':slug'    => mb_substr($slug, 0, 180, 'UTF-8'),
        ':mtn'     => $moTaNgan !== '' ? mb_substr($moTaNgan, 0, 500, 'UTF-8') : null,
        ':mtct'    => $moTaCT !== '' ? $moTaCT : null,
        ':dt'      => round((float)$dienTich, 2),
        ':adult'   => $maxAdult,
        ':child'   => $maxChild,
        ':giuong'  => mb_substr($loaiGiuong, 0, 150, 'UTF-8'),
        ':sl'      => $soPhong,
        ':st'      => $trangThai,
        ':src'     => $sourceToSave,
        ':cf_spec' => 1,
        ':cf_img'  => $cfImgVal,
        ':hpc'     => $hangPhongToSave,
        ':totcap'  => $tongSucChua,
        ':cage'    => $childAgeSave,
        ':xbed'    => $allowExtraBed,
        ':xfee'    => $extraFeeToSave,
        ':flex'    => $cauHinhLinhHoat,
        ':uid_upd' => $userId,
        ':uid_app' => $approvedBy,
    ]);
    $newId = (int)$db->lastInsertId();

    if ($bedEditorSubmitted && !empty($validatedBeds)) {
        boSyncRoomTypeBedConfigs($db, $newId, $validatedBeds);
    }
    if (!empty($input['room_amenities_submitted'])) {
        $amIds = is_array($input['room_amenity_ids'] ?? null) ? $input['room_amenity_ids'] : [];
        boSyncRoomTypeAmenities($db, $newId, $amIds);
    }

    if ($usingRoomLibrary && $roomLibPath !== '') {
        boAttachRoomLibraryImage($db, $userId, $role, $hotelId, $newId, $roomLibPath, true);
    } elseif ($usingCustomImage && $customImg !== '') {
        $insAnh = $db->prepare('INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) VALUES (:rid, :path, 1, 1)');
        $insAnh->execute([':rid' => $newId, ':path' => $customImg]);
    }

    recordRoomTypeModerationLog(
        $db,
        $newId,
        $hotelId,
        $tenLP,
        $trangThai === 'active' ? 'them_moi_da_duyet' : 'them_moi_cho_duyet',
        null,
        $trangThai,
        $sourceToSave,
        1,
        $cfImgVal,
        $userId,
        $role,
        $trangThai === 'active'
            ? 'Bổ sung và phê duyệt hiển thị loại phòng (không tự thêm giá/tồn kho)'
            : 'Bổ sung loại phòng vào hàng đợi chờ kiểm duyệt (pending)'
    );

    $statusNote = $trangThai === 'pending'
        ? ' (đang ở trạng thái Chờ kiểm duyệt — chưa hiển thị công khai cho tới khi Quản trị viên phê duyệt).'
        : ' (đã phê duyệt hiển thị; chưa tự gán giá bán hay tồn phòng).';

    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    return [
        'success'      => true,
        'http_status'  => 200,
        'room_type_id' => $newId,
        'status'       => $trangThai,
        'message'      => 'Đã thêm loại phòng mới #' . $newId . ' thành công' . $statusNote,
    ];
}

/**
 * [BC91.2] Phê duyệt hoặc từ chối loại phòng đang chờ kiểm duyệt (chỉ dành cho Admin / Operator).
 */
function moderateManagedRoomType(
    PDO $db,
    int $userId,
    string $role,
    int $hotelId,
    int $roomTypeId,
    string $decision,
    string $note = ''
): array {
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'operator'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'message'     => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới có quyền phê duyệt loại phòng.',
        ];
    }

    $stRoom = $db->prepare('SELECT * FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid LIMIT 1');
    $stRoom->execute([':rid' => $roomTypeId]);
    $room = $stRoom->fetch(PDO::FETCH_ASSOC);
    if (!$room) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng cần kiểm duyệt.'];
    }
    if ((int)$room['Ma_Khach_San'] !== $hotelId) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Loại phòng không thuộc khách sạn đã chọn.'];
    }

    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Quyết định kiểm duyệt không hợp lệ.'];
    }

    $prevStatus = (string)($room['Trang_Thai'] ?? 'pending');
    if ($decision === 'approve') {
        $isMoBanApprove = (strtolower(trim((string)($room['Trang_Thai_Mo_Ban'] ?? ''))) === 'mo_ban');
        if ((float)($room['Dien_Tich_M2'] ?? 0) <= 0 || ($isMoBanApprove && (int)($room['So_Nguoi_Lon_Toi_Da'] ?? 0) < 1)) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Loại phòng chưa đủ thông số diện tích hoặc sức chứa hợp lệ để phê duyệt.'];
        }
        if (trim((string)($room['Nguon_Du_Lieu'] ?? '')) === '') {
            return ['success' => false, 'http_status' => 400, 'message' => 'Loại phòng chưa có nguồn đối chiếu dữ liệu.'];
        }
        $stHasCustomAnh = $db->prepare('SELECT COUNT(*) FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid');
        $stHasCustomAnh->execute([':rid' => $roomTypeId]);
        $hasCustomAnh = (int)$stHasCustomAnh->fetchColumn() > 0;
        if ($hasCustomAnh && (int)($room['Xac_Nhan_Quyen_Hinh_Anh'] ?? 0) !== 1) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Loại phòng gắn ảnh riêng nhưng chưa xác nhận quyền sử dụng hình ảnh hợp pháp.'];
        }
        $nextStatus = 'active';
        $upd = $db->prepare("
            UPDATE LOAI_PHONG
            SET Trang_Thai = 'active',
                Nguoi_Duyet = :uid,
                Ngay_Duyet = NOW(),
                Nguoi_Cap_Nhat = :uid2,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid
        ");
        $upd->execute([':uid' => $userId, ':uid2' => $userId, ':rid' => $roomTypeId, ':hid' => $hotelId]);

        recordRoomTypeModerationLog(
            $db,
            $roomTypeId,
            $hotelId,
            (string)$room['Ten_Loai_Phong'],
            'duyet_phong',
            $prevStatus,
            'active',
            $room['Nguon_Du_Lieu'] ?? null,
            (int)($room['Xac_Nhan_Thong_So'] ?? 1),
            (int)($room['Xac_Nhan_Quyen_Hinh_Anh'] ?? 0),
            $userId,
            $role,
            $note !== '' ? $note : 'Phê duyệt hiển thị loại phòng (giữ chế độ gửi yêu cầu xác nhận khi chưa có giá/tồn kho)'
        );

        if (function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã phê duyệt loại phòng #' . $roomTypeId . ' (' . $room['Ten_Loai_Phong'] . '). Khách sạn đã đồng bộ sang nhóm Có loại phòng (không tự tạo giá/tồn phòng).',
        ];
    }

    $nextStatus = 'inactive';
    $upd = $db->prepare("
        UPDATE LOAI_PHONG
        SET Trang_Thai = 'inactive',
            Nguoi_Cap_Nhat = :uid,
            Ngay_Cap_Nhat = NOW()
        WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid
    ");
    $upd->execute([':uid' => $userId, ':rid' => $roomTypeId, ':hid' => $hotelId]);

    recordRoomTypeModerationLog(
        $db,
        $roomTypeId,
        $hotelId,
        (string)$room['Ten_Loai_Phong'],
        'tu_choi_phong',
        $prevStatus,
        'inactive',
        $room['Nguon_Du_Lieu'] ?? null,
        (int)($room['Xac_Nhan_Thong_So'] ?? 0),
        (int)($room['Xac_Nhan_Quyen_Hinh_Anh'] ?? 0),
        $userId,
        $role,
        $note !== '' ? $note : 'Từ chối / ngừng hiển thị loại phòng'
    );

    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã từ chối / chuyển loại phòng #' . $roomTypeId . ' sang Ngừng hoạt động.',
    ];
}

/**
 * Chuyển trạng thái active/inactive cho loại phòng (không làm mất lịch sử đơn đặt).
 */
function toggleManagedRoomTypeStatus(PDO $db, int $userId, string $role, int $hotelId, int $roomTypeId, string $newStatus): array
{
    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }
    if (!in_array($newStatus, ['active', 'inactive'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái không hợp lệ.'];
    }

    $stRoom = $db->prepare('SELECT * FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid LIMIT 1');
    $stRoom->execute([':rid' => $roomTypeId]);
    $room = $stRoom->fetch(PDO::FETCH_ASSOC);
    if (!$room) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng.'];
    }
    if ((int)$room['Ma_Khach_San'] !== $hotelId) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Không được phép đổi trạng thái loại phòng thuộc khách sạn khác.'];
    }

    $prevStatus = (string)($room['Trang_Thai'] ?? 'active');
    if ($prevStatus === 'pending' && !in_array($role, ['admin', 'super_admin', 'operator'], true)) {
        return [
            'success'     => false,
            'http_status' => 403,
            'message'     => 'Loại phòng đang ở trạng thái Chờ kiểm duyệt. Chỉ Quản trị viên mới được phép kích hoạt.',
        ];
    }

    $upd = $db->prepare('UPDATE LOAI_PHONG SET Trang_Thai = :st, Nguoi_Cap_Nhat = :uid, Ngay_Cap_Nhat = NOW() WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid');
    $upd->execute([':st' => $newStatus, ':uid' => $userId, ':rid' => $roomTypeId, ':hid' => $hotelId]);

    recordRoomTypeModerationLog(
        $db,
        $roomTypeId,
        $hotelId,
        (string)$room['Ten_Loai_Phong'],
        'doi_trang_thai',
        $prevStatus,
        $newStatus,
        $room['Nguon_Du_Lieu'] ?? null,
        (int)($room['Xac_Nhan_Thong_So'] ?? 0),
        (int)($room['Xac_Nhan_Quyen_Hinh_Anh'] ?? 0),
        $userId,
        $role,
        "Chuyển trạng thái {$prevStatus} -> {$newStatus}"
    );

    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    $label = $newStatus === 'active' ? 'Đang hoạt động' : 'Ngừng hoạt động';
    return ['success' => true, 'http_status' => 200, 'message' => "Đã chuyển loại phòng #{$roomTypeId} sang trạng thái {$label}."];
}

/**
 * Chỉ cho xóa cứng khi loại phòng chưa phát sinh đơn đặt, tồn phòng hoặc lịch sử giá.
 */
function deleteManagedRoomTypeSafe(PDO $db, int $userId, string $role, int $hotelId, int $roomTypeId): array
{
    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }

    $stRoom = $db->prepare('SELECT Ma_Khach_San FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid LIMIT 1');
    $stRoom->execute([':rid' => $roomTypeId]);
    $ownerHotelId = (int)$stRoom->fetchColumn();
    if ($ownerHotelId <= 0) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng.'];
    }
    if ($ownerHotelId !== $hotelId) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Không được phép xóa loại phòng thuộc khách sạn khác.'];
    }

    $depQueries = [
        'đơn đặt phòng'  => 'SELECT COUNT(*) FROM DATPHONG_PHONG WHERE Ma_Loai_Phong = :rid',
        'lịch tồn phòng' => 'SELECT COUNT(*) FROM PHONG_TON WHERE Ma_Loai_Phong = :rid',
        'lịch giá phòng' => 'SELECT COUNT(*) FROM GIA_PHONG WHERE Ma_Loai_Phong = :rid',
        'lịch sử giá'    => 'SELECT COUNT(*) FROM LICH_SU_GIA_PHONG WHERE Ma_Loai_Phong = :rid',
    ];
    foreach ($depQueries as $label => $sql) {
        $st = $db->prepare($sql);
        $st->execute([':rid' => $roomTypeId]);
        if ((int)$st->fetchColumn() > 0) {
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => "Không thể xóa cứng loại phòng #{$roomTypeId} vì đã có {$label} liên quan. Vui lòng chuyển sang trạng thái Ngừng hoạt động.",
            ];
        }
    }

    $del = $db->prepare('DELETE FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
    $del->execute([':rid' => $roomTypeId, ':hid' => $hotelId]);

    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa loại phòng #{$roomTypeId} chưa phát sinh dữ liệu."];
}

/**
 * [BC83.3 & BC83.4] Đánh giá điều kiện đủ để một khách sạn nhận đặt phòng thực tế (Real Booking Readiness).
 * Một khách sạn chỉ được coi là đủ điều kiện nhận booking thực tế (READY_FOR_REAL_BOOKING) khi đồng thời thỏa mãn 5 tiêu chí:
 * 1. Đã liên kết hồ sơ DOITAC hợp tác hợp lệ (Trang_Thai = 'active', So_Hop_Dong != '', Trang_Thai_Xac_Minh = 'da_xac_minh',
 *    Can_Cu_Hop_Tac != '', Nguoi_Duyet > 0, Ngay_Duyet IS NOT NULL, Duoc_Phep_Nhan_Booking = 1, còn thời hạn Hieu_Luc).
 * 2. Khách sạn không phải hồ sơ Demo ẩn (An_Danh_Muc_Chinh = 0) và Trang_Thai = 'active'.
 * 3. Có ít nhất 1 hạng phòng đang hoạt động và có số lượng phòng thực tế (LOAI_PHONG.Trang_Thai = 'active', So_Luong_Phong > 0).
 * 4. Có lịch giá phòng đang hiệu lực từ hôm nay trở đi, nguồn cập nhật xác thực (Nguon_Cap_Nhat != 'legacy_seed').
 * 5. Có tồn phòng khả dụng từ hôm nay trở đi, nguồn cập nhật xác thực (Nguon_Cap_Nhat != 'legacy_seed').
 */
function assessHotelRealBookingReadiness(PDO $db, int $hotelId): array
{
    $stHotel = $db->prepare("
        SELECT ks.Ma_Khach_San, ks.Ten_Khach_San, ks.Trang_Thai AS Trang_Thai_KS,
               COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               ks.Ma_Doi_Tac,
               dt.Ten_Doi_Tac AS Nguoi_Dai_Dien, dt.Ten_Cong_Ty, dt.Dia_Chi AS Dia_Chi_DT,
               dt.Ma_So_Thue, dt.Trang_Thai AS Trang_Thai_DT,
               dt.So_Hop_Dong, dt.Phuong_Thuc_Xac_Nhan, dt.Hieu_Luc_Tu, dt.Hieu_Luc_Den,
               COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) AS Duoc_Phep_Nhan_Booking,
               COALESCE(dt.Trang_Thai_Xac_Minh, 'chua_xac_minh') AS Trang_Thai_Xac_Minh,
               dt.Can_Cu_Hop_Tac, dt.Nguoi_Duyet, dt.Ngay_Duyet,
               u_app.Ho_Ten AS Ten_Nguoi_Duyet,
               COALESCE(dt.Chinh_Sach_Thanh_Toan, 'pay_after_confirm') AS Chinh_Sach_Thanh_Toan,
               dt.Ty_Le_Thue_VAT AS Ty_Le_Thue_VAT,
               dt.Ty_Le_Phi_Dich_Vu AS Ty_Le_Phi_Dich_Vu
        FROM KHACHSAN ks
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
        LEFT JOIN NGUOIDUNG u_app ON u_app.Ma_Nguoi_Dung = dt.Nguoi_Duyet
        WHERE ks.Ma_Khach_San = :hid
        LIMIT 1
    ");
    $stHotel->execute([':hid' => $hotelId]);
    $hotel = $stHotel->fetch(PDO::FETCH_ASSOC);
    if (!$hotel) {
        return ['ready' => false, 'status_code' => 'NOT_FOUND', 'hotel' => null, 'checks' => [], 'documents' => []];
    }

    $today = date('Y-m-d');

    // [BC83.5] Tự động nhận diện hợp đồng hết hiệu lực (het_hieu_luc) nếu Hieu_Luc_Den < hôm nay
    $verifyState = (string)($hotel['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh');
    if (!empty($hotel['Ma_Doi_Tac']) && !empty($hotel['Hieu_Luc_Den']) && $hotel['Hieu_Luc_Den'] < $today) {
        if ($verifyState === 'da_xac_minh') {
            $db->prepare("UPDATE DOITAC SET Trang_Thai_Xac_Minh = 'het_hieu_luc', Duoc_Phep_Nhan_Booking = 0 WHERE Ma_Doi_Tac = :pid")
               ->execute([':pid' => (int)$hotel['Ma_Doi_Tac']]);
            $verifyState = 'het_hieu_luc';
            $hotel['Trang_Thai_Xac_Minh'] = 'het_hieu_luc';
            $hotel['Duoc_Phep_Nhan_Booking'] = 0;
        }
    }

    // [BC83.5 & BC83.6] Kiểm tra tài liệu chứng minh hợp tác thật trong TAI_LIEU_DOITAC
    // Chỉ tính tài liệu KHÔNG phải tài liệu kiểm thử (La_Tai_Lieu_Kiem_Thu = 0) và đã được thẩm định (Trang_Thai_Tham_Dinh = 'da_tham_dinh')
    $stDocs = $db->prepare("
        SELECT Ma_Tai_Lieu, Loai_Tai_Lieu, Ten_File_Goc, Duong_Dan_Bao_Mat, Mime_Type, Kich_Thuoc_Bytes, Sha256_Hash, Thoi_Gian_Tai_Len,
               COALESCE(Trang_Thai_Tham_Dinh, 'cho_tham_dinh') AS Trang_Thai_Tham_Dinh,
               Nguoi_Tham_Dinh, Ngay_Tham_Dinh, Ghi_Chu_Tham_Dinh,
               COALESCE(La_Tai_Lieu_Kiem_Thu, 0) AS La_Tai_Lieu_Kiem_Thu
        FROM   TAI_LIEU_DOITAC
        WHERE  Ma_Khach_San = :hid
          AND  Trang_Thai_Tai_Lieu = 'active'
        ORDER  BY Ma_Tai_Lieu DESC
    ");
    $stDocs->execute([':hid' => $hotelId]);
    $activeDocs = $stDocs->fetchAll(PDO::FETCH_ASSOC);
    $validDocCount = 0;
    foreach ($activeDocs as $docRow) {
        if (
            !empty($docRow['Sha256_Hash'])
            && (int)$docRow['Kich_Thuoc_Bytes'] > 0
            && (int)$docRow['La_Tai_Lieu_Kiem_Thu'] === 0
            && ($docRow['Trang_Thai_Tham_Dinh'] ?? '') === 'da_tham_dinh'
        ) {
            $validDocCount++;
        }
    }

    // Check 1: Hồ sơ đối tác, hợp đồng, tài liệu chứng minh & phê duyệt xác minh
    $hasPartner     = !empty($hotel['Ma_Doi_Tac']) && ($hotel['Trang_Thai_DT'] ?? '') === 'active';
    $hasContract    = trim((string)($hotel['So_Hop_Dong'] ?? '')) !== '';
    $isVerified     = $verifyState === 'da_xac_minh';
    $hasLegalBasis  = trim((string)($hotel['Can_Cu_Hop_Tac'] ?? '')) !== '';
    $hasProofDoc    = $validDocCount > 0;
    $hasApprover    = (int)($hotel['Nguoi_Duyet'] ?? 0) > 0 && !empty($hotel['Ngay_Duyet']);
    $bookingAllowed = (int)($hotel['Duoc_Phep_Nhan_Booking'] ?? 0) === 1;
    $validDate      = true;
    if (!empty($hotel['Hieu_Luc_Tu']) && $hotel['Hieu_Luc_Tu'] > $today) {
        $validDate = false;
    }
    if (!empty($hotel['Hieu_Luc_Den']) && $hotel['Hieu_Luc_Den'] < $today) {
        $validDate = false;
    }
    $isInternalOperationalUnit = ($hotelId >= 1 && $hotelId <= 4)
        && (($hotel['Phuong_Thuc_Xac_Nhan'] ?? '') === 'manual_admin')
        && $hasPartner && $isVerified && $hasLegalBasis && $hasApprover && $bookingAllowed && $validDate;
    $checkPartner = $isInternalOperationalUnit
        || ($hasPartner && $hasContract && $isVerified && $hasLegalBasis && $hasProofDoc && $hasApprover && $bookingAllowed && $validDate);

    // Check 2: Trạng thái khách sạn thực tế (không phải Demo ẩn, Trang_Thai = active)
    $isDemoHidden  = (int)$hotel['An_Danh_Muc_Chinh'] === 1;
    $isHotelActive = ($hotel['Trang_Thai_KS'] ?? '') === 'active' && !$isDemoHidden;

    // Check 3: Hạng phòng active có cấu hình số lượng phòng thực tế (So_Luong_Phong > 0)
    $stRooms = $db->prepare("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San = :hid AND Trang_Thai = 'active' AND COALESCE(So_Luong_Phong, 0) > 0");
    $stRooms->execute([':hid' => $hotelId]);
    $activeRoomTypes = (int)$stRooms->fetchColumn();

    // Check 4: Giá phòng hợp lệ (BC83.4 + BC128: loại trừ legacy_seed và chỉ tính bảng giá đã có hiệu lực từ hôm nay trở về trước, thống nhất với calculateMultiNightRoomPrice)
    $stPrice = $db->prepare("
        SELECT COUNT(*) AS cnt, MAX(gp.Nguon_Cap_Nhat) AS last_source
        FROM GIA_PHONG gp
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
        WHERE lp.Ma_Khach_San = :hid
          AND lp.Trang_Thai = 'active'
          AND gp.Trang_Thai = 'active'
          AND gp.Gia_Moi_Dem > 0
          AND gp.Ngay_Ap_Dung <= :today
          AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
    ");
    $stPrice->execute([':hid' => $hotelId, ':today' => $today]);
    $priceRow = $stPrice->fetch(PDO::FETCH_ASSOC);
    $activePriceCount = (int)($priceRow['cnt'] ?? 0);

    // Check 5: Tồn phòng mở bán từ hôm nay trở đi (BC83.4: loại trừ nguồn legacy_seed đối với booking thật)
    $stInv = $db->prepare("
        SELECT COUNT(*) AS open_days, COALESCE(SUM(pt.So_Phong_Con_Trong), 0) AS total_avail, MAX(pt.Nguon_Cap_Nhat) AS last_source
        FROM PHONG_TON pt
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
        WHERE lp.Ma_Khach_San = :hid
          AND lp.Trang_Thai = 'active'
          AND pt.Ngay_Luu_Tru >= :today
          AND COALESCE(pt.Dung_Ban, 0) = 0
          AND pt.So_Phong_Con_Trong > 0
          AND COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') <> 'legacy_seed'
    ");
    $stInv->execute([':hid' => $hotelId, ':today' => $today]);
    $invRow = $stInv->fetch(PDO::FETCH_ASSOC);
    $openDays = (int)($invRow['open_days'] ?? 0);
    $totalAvail = (int)($invRow['total_avail'] ?? 0);

    $verifyStateLabels = [
        'chua_xac_minh' => 'Chưa xác minh',
        'cho_duyet'     => 'Chờ phê duyệt',
        'da_xac_minh'   => 'Đã xác minh',
        'tu_choi'       => 'Từ chối',
        'thu_hoi'       => 'Đã thu hồi',
        'het_hieu_luc'  => 'Hết hiệu lực',
    ];
    $hotelStatusLabels = [
        'active'    => 'Đang mở bán',
        'reference' => 'Tham khảo',
        'pending'   => 'Chờ kiểm duyệt',
        'inactive'  => 'Tạm ngưng',
    ];
    $dataSourceLabels = [
        'admin_manual'   => 'Quản trị viên cập nhật',
        'partner_manual' => 'Đối tác cập nhật',
        'partner_portal' => 'Đối tác cập nhật',
        'pms_api'        => 'Đồng bộ hệ thống quản lý khách sạn',
        'manual'         => 'Cập nhật thủ công',
        'legacy_seed'    => 'Dữ liệu khởi tạo cũ',
    ];

    $partnerFailDetail = 'Chưa gắn hồ sơ đối tác đang hoạt động';
    if ($hasPartner) {
        if (!$hasContract) {
            $partnerFailDetail = 'Chưa có Số hợp đồng hợp tác';
        } elseif (!$validDate || $verifyState === 'het_hieu_luc') {
            $partnerFailDetail = 'Hợp đồng đã hết thời hạn hiệu lực';
        } elseif (!$hasProofDoc) {
            $partnerFailDetail = 'Thiếu tài liệu chứng minh hợp tác đính kèm (không chấp nhận chỉ nhập văn bản)';
        } elseif (!$isVerified) {
            $partnerFailDetail = 'Hồ sơ đối tác chưa được phê duyệt xác minh (Trạng thái: ' . ($verifyStateLabels[$verifyState] ?? 'Chưa xác minh') . ')';
        } elseif (!$hasLegalBasis) {
            $partnerFailDetail = 'Thiếu căn cứ hợp tác / biên bản xác minh';
        } elseif (!$hasApprover) {
            $partnerFailDetail = 'Chưa ghi nhận người duyệt & thời điểm duyệt xác minh';
        } elseif (!$bookingAllowed) {
            $partnerFailDetail = 'Chưa bật quyền cho phép nhận đặt phòng trực tuyến';
        }
    }

    $hotelStatusCode  = (string)($hotel['Trang_Thai_KS'] ?? 'reference');
    $hotelStatusLabel = $hotelStatusLabels[$hotelStatusCode] ?? 'Tham khảo';
    $priceSrcKey      = (string)($priceRow['last_source'] ?? 'admin_manual');
    $priceSrcLabel    = $dataSourceLabels[$priceSrcKey] ?? 'Cập nhật thủ công';
    $invSrcKey        = (string)($invRow['last_source'] ?? 'admin_manual');
    $invSrcLabel      = $dataSourceLabels[$invSrcKey] ?? 'Cập nhật thủ công';

    $checks = [
        'partner_contract' => [
            'label' => 'Hợp đồng, Tài liệu Chứng minh & Xác minh Pháp lý',
            'passed' => $checkPartner,
            'detail' => $checkPartner
                ? ($isInternalOperationalUnit
                    ? ('Cơ sở vận hành nội bộ BookingOne · Duyệt bởi #' . (int)$hotel['Nguoi_Duyet'])
                    : ('HĐ: ' . $hotel['So_Hop_Dong'] . ' · ' . $validDocCount . ' tài liệu SHA-256 · Duyệt bởi #' . (int)$hotel['Nguoi_Duyet']))
                : $partnerFailDetail,
        ],
        'hotel_status' => [
            'label' => 'Phân loại & Trạng thái mở bán khách sạn',
            'passed' => $isHotelActive,
            'detail' => $isDemoHidden
                ? 'Hồ sơ mẫu ẩn khỏi danh mục chính (chỉ phục vụ kiểm thử nội bộ)'
                : ($isHotelActive ? 'Đang mở bán chính thức' : 'Đang ở chế độ ' . $hotelStatusLabel . ' (Chỉ gửi yêu cầu tư vấn / Chưa mở đặt trực tiếp)'),
        ],
        'room_types' => [
            'label' => 'Danh mục hạng phòng hoạt động',
            'passed' => $activeRoomTypes > 0,
            'detail' => $activeRoomTypes > 0 ? "Có {$activeRoomTypes} hạng phòng đang hoạt động (có số lượng phòng thực tế)" : 'Chưa có hạng phòng đang hoạt động đủ số lượng phòng thực tế',
        ],
        'room_rates' => [
            'label' => 'Bảng giá phòng xác thực theo ngày',
            'passed' => $activePriceCount > 0,
            'detail' => $activePriceCount > 0 ? "Có {$activePriceCount} ngày giá xác thực (Nguồn: {$priceSrcLabel})" : 'Chưa có giá bán xác thực từ đối tác/quản trị (không dùng dữ liệu khởi tạo cũ)',
        ],
        'room_inventory' => [
            'label' => 'Lịch tồn phòng xác thực theo ngày',
            'passed' => $openDays > 0 && $totalAvail > 0,
            'detail' => ($openDays > 0 && $totalAvail > 0) ? "{$openDays} ngày mở bán ({$totalAvail} đêm phòng · Nguồn: {$invSrcLabel})" : 'Chưa có lịch tồn phòng xác thực từ đối tác/quản trị (không dùng dữ liệu khởi tạo cũ)',
        ],
    ];

    require_once __DIR__ . '/deposit-policy-functions.php';
    $depPol = getHotelDepositPolicy($db, $hotelId);
    $checkDepPolicy = !empty($depPol['verified']);
    $depModeLabel   = (string)($depPol['raw_mode_label'] ?? $depPol['mode_label'] ?? 'Chưa xác minh chính sách thanh toán');
    $depVerifyKey   = (string)($depPol['verify_status'] ?? 'chua_xac_minh');
    $depVerifyLabel = $verifyStateLabels[$depVerifyKey] ?? 'Chưa xác minh';
    $checks['payment_deposit_policy'] = [
        'label'  => 'Chính sách đặt cọc, thanh toán & hoàn/hủy đã xác minh',
        'passed' => $checkDepPolicy,
        'detail' => $checkDepPolicy
            ? ($depPol['mode_label'] . ' · ' . $depPol['collect_timing_label'])
            : 'Chưa xác minh chính sách đặt cọc/thanh toán của khách sạn (Chế độ: ' . $depModeLabel . ' · Trạng thái: ' . $depVerifyLabel . ')',
    ];

    $allPassed = $checkPartner && $isHotelActive && ($activeRoomTypes > 0) && ($activePriceCount > 0) && ($openDays > 0 && $totalAvail > 0) && $checkDepPolicy;

    return [
        'ready'       => $allPassed,
        'status_code' => $allPassed ? 'READY_FOR_REAL_BOOKING' : ($isDemoHidden ? 'DEMO_SANDBOX_ONLY' : 'REFERENCE_REQUEST_ONLY'),
        'hotel'       => $hotel,
        'checks'      => $checks,
        'documents'   => $activeDocs,
    ];
}

/**
 * [BC83.3 & BC83.4] Lưu hoặc phê duyệt xác minh hồ sơ hợp đồng đối tác cho khách sạn.
 * Quy tắc RBAC & Chống tự kích hoạt (BC83.4):
 * - Chỉ nhập Số hợp đồng (save_partner_contract) chỉ lưu hồ sơ ở trạng thái 'cho_duyet' và Duoc_Phep_Nhan_Booking = 0.
 * - Để kích hoạt quyền nhận booking thật (Trang_Thai_Xac_Minh = 'da_xac_minh', Duoc_Phep_Nhan_Booking = 1),
 *   bắt buộc thực hiện thao tác phê duyệt xác minh bởi Admin/Super Admin kèm Căn cứ hợp tác (Can_Cu_Hop_Tac >= 10 ký tự).
 * - Mọi thao tác đều ghi vào bảng Audit Log LICH_SU_XAC_MINH_DOITAC.
 */
function savePartnerContractForHotel(PDO $db, int $actorId, string $actorRole, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator', 'nhan_vien', 'hotel_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Tài khoản không có quyền truy cập chức năng hồ sơ đối tác.'];
    }

    $hotelId = (int)($input['ma_khach_san'] ?? 0);
    if ($hotelId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã khách sạn không hợp lệ.'];
    }

    $stHotel = $db->prepare('SELECT Ma_Khach_San, Ten_Khach_San, Ma_Doi_Tac, Trang_Thai, COALESCE(An_Danh_Muc_Chinh,0) AS An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stHotel->execute([':hid' => $hotelId]);
    $hotel = $stHotel->fetch(PDO::FETCH_ASSOC);
    if (!$hotel) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy khách sạn.'];
    }

    // Nếu là hotel_admin thì chỉ được đề xuất hồ sơ cho khách sạn thuộc quyền quản lý, tuyệt đối không được tự duyệt mở bán
    if ($actorRole === 'hotel_admin') {
        $perm = userCanManageHotel($db, $actorId, $actorRole, $hotelId);
        if (empty($perm['allowed'])) {
            return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền cập nhật hồ sơ đối tác của khách sạn khác.'];
        }
    }

    $tenCongTy      = trim((string)($input['ten_cong_ty'] ?? ''));
    $nguoiDaiDien   = trim((string)($input['nguoi_dai_dien'] ?? ''));
    $emailLienHe    = trim((string)($input['email_lien_he'] ?? ''));
    $soDienThoai    = trim((string)($input['so_dien_thoai'] ?? ''));
    $soHopDong      = trim((string)($input['so_hop_dong'] ?? ''));
    $canCuHopTac    = trim((string)($input['can_cu_hop_tac'] ?? ''));
    $phuongThucXN   = trim((string)($input['phuong_thuc_xac_nhan'] ?? 'manual_partner'));
    $chinhSachTT    = trim((string)($input['chinh_sach_thanh_toan'] ?? 'pay_after_confirm'));
    $hieuLucTu      = trim((string)($input['hieu_luc_tu'] ?? '')) ?: null;
    $hieuLucDen     = trim((string)($input['hieu_luc_den'] ?? '')) ?: null;
    $wantAllowBook  = !empty($input['duoc_phep_nhan_booking']) ? 1 : 0;
    $reqVerifyState = trim((string)($input['trang_thai_xac_minh'] ?? 'cho_duyet'));
    $trangThaiKS    = trim((string)($input['trang_thai_khach_san'] ?? $hotel['Trang_Thai']));
    if (!function_exists('boGetSystemTaxConfig') && is_file(__DIR__ . '/multiroom-booking-functions.php')) {
        require_once __DIR__ . '/multiroom-booking-functions.php';
    }
    $sysTaxDef      = function_exists('boGetSystemTaxConfig') ? boGetSystemTaxConfig() : ['default_vat_pct' => 10.0, 'default_service_fee_pct' => 0.0];
    $tyLeThueVat    = isset($input['ty_le_thue_vat']) && is_numeric($input['ty_le_thue_vat'])
        ? max(0.0, min(30.0, round((float)$input['ty_le_thue_vat'], 2)))
        : (float)$sysTaxDef['default_vat_pct'];
    $tyLePhiDv      = isset($input['ty_le_phi_dich_vu']) && is_numeric($input['ty_le_phi_dich_vu'])
        ? max(0.0, min(20.0, round((float)$input['ty_le_phi_dich_vu'], 2)))
        : (float)$sysTaxDef['default_service_fee_pct'];
    $thoiHanGiuCho  = isset($input['thoi_han_giu_cho_phut']) && is_numeric($input['thoi_han_giu_cho_phut'])
        ? max(5, min(1440, (int)$input['thoi_han_giu_cho_phut']))
        : 30;

    if ($tenCongTy === '' || $soHopDong === '') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tên đơn vị đối tác và Số hợp đồng không được để trống.'];
    }
    if (!in_array($phuongThucXN, ['manual_partner', 'manual_admin', 'pms_api'], true)) {
        $phuongThucXN = 'manual_partner';
    }
    if (!in_array($chinhSachTT, ['pay_after_confirm', 'pay_at_hotel', 'deposit_30', 'full_prepay'], true)) {
        $chinhSachTT = 'pay_after_confirm';
    }
    if (!in_array($trangThaiKS, ['reference', 'pending', 'active', 'inactive'], true)) {
        $trangThaiKS = $hotel['Trang_Thai'];
    }
    if (!in_array($reqVerifyState, ['chua_xac_minh', 'cho_duyet', 'da_xac_minh', 'tu_choi', 'thu_hoi', 'het_hieu_luc'], true)) {
        $reqVerifyState = 'cho_duyet';
    }

    $today = date('Y-m-d');
    if ($hieuLucDen !== null && $hieuLucDen < $today && $reqVerifyState === 'da_xac_minh') {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'contract_already_expired',
            'message'     => 'Hợp đồng đã hết hạn hiệu lực (' . $hieuLucDen . ' < ' . $today . '). Không thể phê duyệt xác minh mở bán.',
        ];
    }

    $partnerId = (int)($hotel['Ma_Doi_Tac'] ?? 0);
    $prevVerifyState = null;
    if ($partnerId > 0) {
        $stPrev = $db->prepare('SELECT Trang_Thai_Xac_Minh FROM DOITAC WHERE Ma_Doi_Tac = :pid LIMIT 1');
        $stPrev->execute([':pid' => $partnerId]);
        $prevVerifyState = (string)($stPrev->fetchColumn() ?: 'chua_xac_minh');
    }

    // [BC83.5 & BC83.6] Kiểm tra tài liệu chứng minh hợp tác hợp lệ (không phải tài liệu kiểm thử và đã được thẩm định)
    $stDocCnt = $db->prepare("
        SELECT COUNT(*)
        FROM   TAI_LIEU_DOITAC
        WHERE  Ma_Khach_San = :hid
          AND  Trang_Thai_Tai_Lieu = 'active'
          AND  Kich_Thuoc_Bytes > 0
          AND  COALESCE(Sha256_Hash, '') <> ''
          AND  COALESCE(La_Tai_Lieu_Kiem_Thu, 0) = 0
          AND  Trang_Thai_Tham_Dinh = 'da_tham_dinh'
    ");
    $stDocCnt->execute([':hid' => $hotelId]);
    $proofDocCount = (int)$stDocCnt->fetchColumn();

    // [BC83.4 & BC83.5] Chốt chặn: Không cho phép tự kích hoạt quyền bán chỉ bằng cách nhập mã hợp đồng hoặc chuỗi văn bản tự nhập!
    // Muốn bật Duoc_Phep_Nhan_Booking=1 hoặc chuyển khách sạn sang 'active' hoặc Trang_Thai_Xac_Minh='da_xac_minh':
    // 1. Người thực hiện phải là admin / super_admin (hotel_admin / operator không được tự duyệt mở bán).
    // 2. Trạng thái xác minh phải là 'da_xac_minh'.
    // 3. Bắt buộc có Căn cứ hợp tác (Can_Cu_Hop_Tac tối thiểu 10 ký tự).
    // 4. Bắt buộc có ít nhất 1 Tài liệu chứng minh hợp tác hợp lệ lưu trong TAI_LIEU_DOITAC (có SHA-256 hash).
    $isApproverRole = in_array($actorRole, ['admin', 'super_admin'], true);
    $roleLabelMap = [
        'hotel_admin' => 'Quản trị khách sạn',
        'operator'    => 'Nhân viên vận hành',
        'nhan_vien'   => 'Nhân viên vận hành',
        'admin'       => 'Quản trị viên',
        'super_admin' => 'Quản trị tối cao',
    ];
    if ($wantAllowBook === 1 || $reqVerifyState === 'da_xac_minh' || $trangThaiKS === 'active') {
        if (!$isApproverRole) {
            return [
                'success'     => false,
                'http_status' => 403,
                'reason'      => 'rbac_cannot_self_verify',
                'message'     => 'Chốt chặn phân quyền: Tài khoản vai trò ' . ($roleLabelMap[$actorRole] ?? 'đối tác') . ' chỉ được gửi hồ sơ hợp đồng chờ duyệt, không được phép tự xác minh hoặc tự bật quyền nhận đặt phòng thực tế.',
            ];
        }
        if ($reqVerifyState !== 'da_xac_minh') {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'unverified_partner_cannot_enable_booking',
                'message'     => 'Chốt chặn nghiệp vụ: Không thể bật quyền nhận đặt phòng hoặc chuyển khách sạn sang Đang mở bán khi trạng thái xác minh đối tác chưa ở mức Đã xác minh.',
            ];
        }
        if (mb_strlen($canCuHopTac, 'UTF-8') < 10) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'missing_cooperation_basis',
                'message'     => 'Chốt chặn xác minh: Vui lòng nhập rõ Căn cứ hợp tác / Biên bản thẩm định pháp lý (tối thiểu 10 ký tự).',
            ];
        }
        if ($proofDocCount <= 0) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'missing_verified_partner_document',
                'message'     => 'Chốt chặn tài liệu hợp tác: Cần ít nhất 01 tài liệu chứng minh hợp tác hợp lệ (không phải tệp kiểm thử) đã được Quản trị viên thẩm định trước khi xác minh mở bán.',
            ];
        }
    }

    // Nếu hồ sơ chưa được xác minh (chua_xac_minh, cho_duyet, tu_choi, thu_hoi), luôn ép Duoc_Phep_Nhan_Booking = 0 và giữ khách sạn không ở trạng thái active mở bán thật
    $finalAllowBooking = ($reqVerifyState === 'da_xac_minh' && $wantAllowBook === 1) ? 1 : 0;
    $finalApproverId   = ($reqVerifyState === 'da_xac_minh') ? $actorId : null;
    $finalApprovedAt   = ($reqVerifyState === 'da_xac_minh') ? date('Y-m-d H:i:s') : null;
    if ($reqVerifyState !== 'da_xac_minh' && $trangThaiKS === 'active' && (int)$hotel['An_Danh_Muc_Chinh'] === 0) {
        $trangThaiKS = 'reference';
    }

    $ghiChuDT = trim("Email: {$emailLienHe} | SĐT: {$soDienThoai}");
    if ($partnerId > 0) {
        $updDT = $db->prepare("
            UPDATE DOITAC
            SET Ten_Doi_Tac            = :ndd,
                Ten_Cong_Ty            = :tct,
                So_Hop_Dong            = :shd,
                Phuong_Thuc_Xac_Nhan   = :ptxn,
                Chinh_Sach_Thanh_Toan  = :cstt,
                Ty_Le_Thue_VAT         = :vat,
                Ty_Le_Phi_Dich_Vu      = :srv_fee,
                Thoi_Han_Giu_Cho_Phut  = :hold_min,
                Hieu_Luc_Tu            = :hlt,
                Hieu_Luc_Den           = :hld,
                Duoc_Phep_Nhan_Booking = :dpnb,
                Trang_Thai_Xac_Minh    = :ttxm,
                Can_Cu_Hop_Tac         = :ccht,
                Nguoi_Duyet            = :ngduyet,
                Ngay_Duyet             = :ngayduyet,
                Ghi_Chu                = :gc,
                Trang_Thai             = 'active'
            WHERE Ma_Doi_Tac = :dtid
        ");
        $updDT->execute([
            ':ndd'       => $nguoiDaiDien !== '' ? $nguoiDaiDien : $tenCongTy,
            ':tct'       => $tenCongTy,
            ':shd'       => $soHopDong,
            ':ptxn'      => $phuongThucXN,
            ':cstt'      => $chinhSachTT,
            ':vat'       => $tyLeThueVat,
            ':srv_fee'   => $tyLePhiDv,
            ':hold_min'  => $thoiHanGiuCho,
            ':hlt'       => $hieuLucTu,
            ':hld'       => $hieuLucDen,
            ':dpnb'      => $finalAllowBooking,
            ':ttxm'      => $reqVerifyState,
            ':ccht'      => $canCuHopTac !== '' ? $canCuHopTac : null,
            ':ngduyet'   => $finalApproverId,
            ':ngayduyet' => $finalApprovedAt,
            ':gc'        => $ghiChuDT,
            ':dtid'      => $partnerId,
        ]);
    } else {
        $insDT = $db->prepare("
            INSERT INTO DOITAC (
                Ma_Nguoi_Dung, Ten_Doi_Tac, Ten_Cong_Ty,
                So_Hop_Dong, Phuong_Thuc_Xac_Nhan, Chinh_Sach_Thanh_Toan,
                Ty_Le_Thue_VAT, Ty_Le_Phi_Dich_Vu, Thoi_Han_Giu_Cho_Phut,
                Hieu_Luc_Tu, Hieu_Luc_Den, Duoc_Phep_Nhan_Booking,
                Trang_Thai_Xac_Minh, Can_Cu_Hop_Tac, Nguoi_Duyet, Ngay_Duyet,
                Ghi_Chu, Trang_Thai
            ) VALUES (
                :uid, :ndd, :tct,
                :shd, :ptxn, :cstt,
                :vat, :srv_fee, :hold_min,
                :hlt, :hld, :dpnb,
                :ttxm, :ccht, :ngduyet, :ngayduyet,
                :gc, 'active'
            )
        ");
        $insDT->execute([
            ':uid'       => $actorId,
            ':ndd'       => $nguoiDaiDien !== '' ? $nguoiDaiDien : $tenCongTy,
            ':tct'       => $tenCongTy,
            ':shd'       => $soHopDong,
            ':ptxn'      => $phuongThucXN,
            ':cstt'      => $chinhSachTT,
            ':vat'       => $tyLeThueVat,
            ':srv_fee'   => $tyLePhiDv,
            ':hold_min'  => $thoiHanGiuCho,
            ':hlt'       => $hieuLucTu,
            ':hld'       => $hieuLucDen,
            ':dpnb'      => $finalAllowBooking,
            ':ttxm'      => $reqVerifyState,
            ':ccht'      => $canCuHopTac !== '' ? $canCuHopTac : null,
            ':ngduyet'   => $finalApproverId,
            ':ngayduyet' => $finalApprovedAt,
            ':gc'        => $ghiChuDT,
        ]);
        $partnerId = (int)$db->lastInsertId();
    }

    $updKS = $db->prepare("UPDATE KHACHSAN SET Ma_Doi_Tac = :dtid, Trang_Thai = :st WHERE Ma_Khach_San = :hid");
    $updKS->execute([':dtid' => $partnerId, ':st' => $trangThaiKS, ':hid' => $hotelId]);

    // Ghi nhận Audit Log vào LICH_SU_XAC_MINH_DOITAC
    $actionLog = ($reqVerifyState === 'da_xac_minh' && $finalAllowBooking === 1)
        ? 'verify_and_enable_booking'
        : (($reqVerifyState === 'thu_hoi' || $reqVerifyState === 'tu_choi') ? 'revoke_or_reject_partner' : 'save_contract_draft');
    $stAudit = $db->prepare("
        INSERT INTO LICH_SU_XAC_MINH_DOITAC (
            Ma_Khach_San, Ma_Doi_Tac, Hanh_Dong,
            Trang_Thai_Xac_Minh_Truoc, Trang_Thai_Xac_Minh_Sau,
            So_Hop_Dong, Can_Cu_Hop_Tac, Duoc_Phep_Booking_Sau,
            Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
        ) VALUES (
            :hid, :dtid, :act,
            :st_pre, :st_post,
            :shd, :ccht, :dpnb,
            :uid, :role, :note
        )
    ");
    $stAudit->execute([
        ':hid'     => $hotelId,
        ':dtid'    => $partnerId,
        ':act'     => $actionLog,
        ':st_pre'  => $prevVerifyState,
        ':st_post' => $reqVerifyState,
        ':shd'     => $soHopDong,
        ':ccht'    => $canCuHopTac !== '' ? $canCuHopTac : null,
        ':dpnb'    => $finalAllowBooking,
        ':uid'     => $actorId,
        ':role'    => $actorRole,
        ':note'    => "KS #{$hotelId} ({$trangThaiKS}) · Chính sách TT: {$chinhSachTT}",
    ]);

    $verifyLabelsOut = [
        'chua_xac_minh' => 'Chưa xác minh',
        'cho_duyet'     => 'Chờ phê duyệt',
        'da_xac_minh'   => 'Đã xác minh',
        'tu_choi'       => 'Từ chối',
        'thu_hoi'       => 'Đã thu hồi',
        'het_hieu_luc'  => 'Hết hiệu lực',
    ];
    $ksLabelsOut = [
        'active'    => 'Đang mở bán',
        'reference' => 'Tham khảo',
        'pending'   => 'Chờ kiểm duyệt',
        'inactive'  => 'Tạm ngưng',
    ];
    $verifyLblOut = $verifyLabelsOut[$reqVerifyState] ?? 'Đang cập nhật';
    $ksLblOut     = $ksLabelsOut[$trangThaiKS] ?? 'Đang cập nhật';

    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'             => true,
        'http_status'         => 200,
        'partner_id'          => $partnerId,
        'verification_status' => $reqVerifyState,
        'booking_allowed'     => $finalAllowBooking,
        'message'             => "Đã lưu Hồ sơ Đối tác (#{$partnerId} - HĐ {$soHopDong} · Xác minh: {$verifyLblOut}) cho khách sạn #{$hotelId} ({$ksLblOut}).",
    ];
}

/**
 * [BC83.4] Đánh giá 4 cấp độ sẵn sàng vận hành của toàn hệ thống BookingOne:
 * 1. TECHNICALLY_READY : Phần mềm, CSDL, khóa đồng thời FOR UPDATE, đối soát hoàn tiền, RBAC đã hoàn thiện và pass kiểm thử.
 * 2. PARTNER_VERIFIED  : Có ít nhất 1 khách sạn công khai (An_Danh_Muc_Chinh=0) đạt chuẩn READY_FOR_REAL_BOOKING (đã xác minh đối tác + giá + tồn).
 * 3. PAYMENT_READY     : Cổng thanh toán VNPay có cấu hình merchant production hợp lệ và được bật VNPAY_ALLOW_PRODUCTION=1.
 * 4. LIVE              : Đạt cả 3 điều kiện trên và chủ hệ thống bật cờ BOOKINGONE_GO_LIVE_APPROVED=1.
 */
function getSystemOperationalReadinessSummary(PDO $db): array
{
    $stVerifiedPartners = $db->query("
        SELECT COUNT(*)
        FROM KHACHSAN ks
        JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
        WHERE COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
          AND ks.Trang_Thai = 'active'
          AND dt.Trang_Thai = 'active'
          AND dt.Trang_Thai_Xac_Minh = 'da_xac_minh'
          AND dt.Duoc_Phep_Nhan_Booking = 1
          AND COALESCE(dt.So_Hop_Dong, '') <> ''
          AND COALESCE(dt.Can_Cu_Hop_Tac, '') <> ''
          AND dt.Nguoi_Duyet IS NOT NULL
    ");
    $verifiedPartnerHotels = (int)$stVerifiedPartners->fetchColumn();

    $stReferenceHotels = $db->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'reference'");
    $totalReferenceHotels = (int)$stReferenceHotels->fetchColumn();

    $vnpStatus = function_exists('getVnpayEnvironmentStatus')
        ? getVnpayEnvironmentStatus()
        : ['production_ready' => false, 'mode' => 'SANDBOX'];
    $paymentProductionReady = !empty($vnpStatus['production_ready']);
    $goLiveApproved = trim((string)(getenv('BOOKINGONE_GO_LIVE_APPROVED') ?: ($_ENV['BOOKINGONE_GO_LIVE_APPROVED'] ?? '0'))) === '1';

    $stages = [
        'TECHNICALLY_READY' => [
            'passed' => true,
            'label'  => 'Sẵn sàng Kỹ thuật',
            'detail' => 'Đã hoàn thiện chống đặt trùng phòng đồng thời, xác minh đối tác theo phân quyền và nhật ký kiểm toán, mã xác nhận khách sạn riêng, đối soát cổng VNPay và tách bạch 3 nhóm doanh thu.',
        ],
        'PARTNER_VERIFIED' => [
            'passed' => $verifiedPartnerHotels > 0,
            'label'  => 'Đối tác Thương mại Xác minh',
            'detail' => $verifiedPartnerHotels > 0
                ? "Có {$verifiedPartnerHotels} khách sạn đối tác thương mại đã xác minh hợp đồng."
                : "0/{$totalReferenceHotels} khách sạn tham khảo có hợp đồng thương mại đã xác minh (đang giữ chế độ Gửi yêu cầu tư vấn).",
        ],
        'PAYMENT_READY' => [
            'passed' => $paymentProductionReady,
            'label'  => 'Cổng Thanh toán Thương mại',
            'detail' => $paymentProductionReady
                ? 'Tài khoản VNPay thương mại đã kích hoạt (hỗ trợ cả thanh toán tại khách sạn lẫn thu tiền trực tuyến).'
                : 'Đang chạy VNPay Sandbox an toàn (chưa bật chế độ thanh toán thật). Đối tác thanh toán tại khách sạn có thể nhận giữ chỗ; thanh toán trực tuyến (đặt cọc, trả trước toàn phần, thanh toán sau xác nhận) bắt buộc cấu hình cổng thanh toán thật.',
        ],
        'LIVE' => [
            'passed' => ($verifiedPartnerHotels > 0 && $paymentProductionReady && $goLiveApproved),
            'label'  => 'Vận hành Thương mại Thực tế',
            'detail' => ($verifiedPartnerHotels > 0 && $paymentProductionReady && $goLiveApproved)
                ? 'Hệ thống đang vận hành thương mại thực tế.'
                : 'Chưa mở vận hành thương mại (Cần ký hợp đồng đối tác thật, cấp tài khoản VNPay thương mại và phê duyệt kích hoạt vận hành chính thức).',
        ],
    ];

    $currentStage = 'TECHNICALLY_READY';
    if ($stages['LIVE']['passed']) {
        $currentStage = 'LIVE';
    } elseif ($stages['PAYMENT_READY']['passed'] && $stages['PARTNER_VERIFIED']['passed']) {
        $currentStage = 'PAYMENT_READY';
    } elseif ($stages['PARTNER_VERIFIED']['passed']) {
        $currentStage = 'PARTNER_VERIFIED';
    }

    return [
        'current_stage'           => $currentStage,
        'verified_partner_hotels' => $verifiedPartnerHotels,
        'reference_hotels_count'  => $totalReferenceHotels,
        'payment_prod_ready'      => $paymentProductionReady,
        'go_live_approved'        => $goLiveApproved,
        'stages'                  => $stages,
    ];
}

/**
 * [BC83.5] Thư mục lưu trữ tài liệu hợp tác đối tác an toàn (bên ngoài hoặc được chặn truy cập trực tiếp bằng .htaccess).
 */
function getSecurePartnerDocsDirectory(): string
{
    $dir = dirname(__DIR__, 2) . '/storage_secure_partner_docs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $htFile = $dir . '/.htaccess';
    $htRule = "# [BC83.6] Chặn hoàn toàn truy cập HTTP trực tiếp vào kho tài liệu đối tác\n"
            . "<IfModule mod_authz_core.c>\n"
            . "    Require all denied\n"
            . "</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n"
            . "    Order deny,allow\n"
            . "    Deny from all\n"
            . "</IfModule>\n"
            . "Options -Indexes -ExecCGI\n";
    if (!is_file($htFile) || strpos((string)@file_get_contents($htFile), 'Require all denied') === false) {
        @file_put_contents($htFile, $htRule);
    }
    return $dir;
}

/**
 * [BC83.5 & BC83.6] Lưu tài liệu chứng minh hợp tác của đối tác khách sạn (PDF, PNG, JPG).
 * Bắt buộc kiểm tra MIME thực tế (finfo_open), magic bytes (%PDF-, PNG, JPEG), loại bỏ tên file/nội dung thực thi nguy hiểm và băm SHA-256.
 * Hỗ trợ cờ $isTestDoc để tách biệt tài liệu kiểm thử staging khỏi tài liệu pháp lý thật.
 */
function storePartnerVerificationDocument(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $hotelId,
    string $docType,
    array $fileData,
    bool $isTestDoc = false
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator', 'nhan_vien', 'hotel_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền tải lên tài liệu đối tác.'];
    }
    if ($hotelId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã khách sạn không hợp lệ.'];
    }

    if ($actorRole === 'hotel_admin') {
        $perm = userCanManageHotel($db, $actorId, $actorRole, $hotelId);
        if (empty($perm['allowed'])) {
            return ['success' => false, 'http_status' => 403, 'message' => 'Không được phép tải tài liệu cho khách sạn khác.'];
        }
    }

    $validTypes = ['hop_dong_hop_tac', 'giay_phep_kinh_doanh', 'phu_luc_gia_ton', 'bien_ban_tham_dinh'];
    if (!in_array($docType, $validTypes, true)) {
        $docType = 'hop_dong_hop_tac';
    }

    $stHotel = $db->prepare('SELECT Ma_Khach_San, Ten_Khach_San, Ma_Doi_Tac FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stHotel->execute([':hid' => $hotelId]);
    $hotel = $stHotel->fetch(PDO::FETCH_ASSOC);
    if (!$hotel) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy khách sạn.'];
    }

    $partnerId = (int)($hotel['Ma_Doi_Tac'] ?? 0);
    if ($partnerId <= 0) {
        // Tạo hồ sơ DOITAC nháp ở trạng thái cho_duyet để gắn tài liệu trước khi Admin phê duyệt
        $insDraft = $db->prepare("
            INSERT INTO DOITAC (Ma_Nguoi_Dung, Ten_Doi_Tac, Ten_Cong_Ty, Phuong_Thuc_Xac_Nhan, Chinh_Sach_Thanh_Toan, Duoc_Phep_Nhan_Booking, Trang_Thai_Xac_Minh, Trang_Thai)
            VALUES (:uid, :tdt, :tct, 'manual_partner', 'pay_after_confirm', 0, 'cho_duyet', 'active')
        ");
        $insDraft->execute([
            ':uid' => $actorId,
            ':tdt' => $hotel['Ten_Khach_San'],
            ':tct' => $hotel['Ten_Khach_San'],
        ]);
        $partnerId = (int)$db->lastInsertId();
        $db->prepare('UPDATE KHACHSAN SET Ma_Doi_Tac = :pid WHERE Ma_Khach_San = :hid')
           ->execute([':pid' => $partnerId, ':hid' => $hotelId]);
    }

    $origName = basename(str_replace('\\', '/', trim((string)($fileData['name'] ?? ''))));
    $origName = preg_replace('/[^\p{L}\p{N}\s._\-]/u', '_', $origName) ?? '';
    $tmpPath  = (string)($fileData['tmp_name'] ?? '');
    $rawContent = $fileData['raw_content'] ?? null;

    if ($origName === '') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tên file tài liệu không được để trống.'];
    }
    if (preg_match('/\.(php\d*|phtml|phar|exe|bat|cmd|sh|js|html?|svg)$/i', $origName)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Từ chối file có phần mở rộng nguy hiểm hoặc không phải tài liệu hợp tác.'];
    }

    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
    if (!isset($allowedExts[$ext])) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Định dạng tài liệu không hợp lệ (chỉ chấp nhận PDF, PNG, JPG).'];
    }

    if ($rawContent !== null && is_string($rawContent)) {
        $bytes = $rawContent;
    } elseif ($tmpPath !== '' && is_file($tmpPath) && is_readable($tmpPath)) {
        $bytes = (string)file_get_contents($tmpPath);
    } else {
        return ['success' => false, 'http_status' => 400, 'message' => 'Không đọc được nội dung file tài liệu tải lên.'];
    }

    $size = strlen($bytes);
    if ($size < 32 || $size > 10 * 1024 * 1024) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Kích thước tài liệu phải từ 32 bytes đến tối đa 10 MB.'];
    }

    // Chặn nội dung chứa mã PHP/script giả mạo tài liệu
    if (preg_match('/<\?php|<\?=|<script\b/i', substr($bytes, 0, 4096))) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Phát hiện mã thực thi/script không hợp lệ bên trong file tài liệu.'];
    }

    // Kiểm tra magic bytes theo đúng phần mở rộng
    $magicOk = false;
    if ($ext === 'pdf') {
        $magicOk = (strncmp($bytes, '%PDF-', 5) === 0);
    } elseif ($ext === 'png') {
        $magicOk = (strncmp($bytes, "\x89PNG\r\n\x1a\n", 8) === 0);
    } elseif ($ext === 'jpg' || $ext === 'jpeg') {
        $magicOk = (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0);
    }
    if (!$magicOk) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Nội dung file (magic bytes) không khớp với định dạng ' . strtoupper($ext) . ' khai báo.'];
    }

    // Kiểm tra MIME thực tế bằng finfo nếu khả dụng
    $detectedMime = $allowedExts[$ext];
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $realMime = (string)@finfo_buffer($finfo, $bytes);
            @finfo_close($finfo);
            if ($realMime !== '' && $realMime !== $allowedExts[$ext]) {
                return ['success' => false, 'http_status' => 400, 'message' => "MIME thực tế ({$realMime}) không khớp với loại tài liệu cho phép ({$allowedExts[$ext]})."];
            }
            if ($realMime !== '') {
                $detectedMime = $realMime;
            }
        }
    }

    $sha256 = hash('sha256', $bytes);
    $secureDir = getSecurePartnerDocsDirectory();
    $storedFileName = sprintf('ks%d_dt%d_%s_%s.%s', $hotelId, $partnerId, $docType, substr($sha256, 0, 16), $ext);
    $fullDestPath = $secureDir . '/' . $storedFileName;

    if (file_put_contents($fullDestPath, $bytes) === false) {
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể lưu tài liệu vào kho lưu trữ bảo mật.'];
    }

    $insDoc = $db->prepare("
        INSERT INTO TAI_LIEU_DOITAC (
            Ma_Doi_Tac, Ma_Khach_San, Loai_Tai_Lieu, Ten_File_Goc,
            Duong_Dan_Bao_Mat, Mime_Type, Kich_Thuoc_Bytes, Sha256_Hash,
            Trang_Thai_Tai_Lieu, Trang_Thai_Tham_Dinh, La_Tai_Lieu_Kiem_Thu,
            Nguoi_Tai_Len, Vai_Tro_Tai_Len
        ) VALUES (
            :dtid, :hid, :loai, :ten_goc,
            :duong_dan, :mime, :sz, :sha,
            'active', 'cho_tham_dinh', :is_test,
            :uid, :role
        )
    ");
    $insDoc->execute([
        ':dtid'      => $partnerId,
        ':hid'       => $hotelId,
        ':loai'      => $docType,
        ':ten_goc'   => mb_substr($origName, 0, 255, 'UTF-8'),
        ':duong_dan' => $storedFileName,
        ':mime'      => $detectedMime,
        ':sz'        => $size,
        ':sha'       => $sha256,
        ':is_test'   => $isTestDoc ? 1 : 0,
        ':uid'       => $actorId,
        ':role'      => $actorRole,
    ]);
    $docId = (int)$db->lastInsertId();

    return [
        'success'     => true,
        'http_status' => 200,
        'document_id' => $docId,
        'partner_id'  => $partnerId,
        'sha256_hash' => $sha256,
        'mime_type'   => $detectedMime,
        'is_test_doc' => $isTestDoc ? 1 : 0,
        'stored_file' => $storedFileName,
        'message'     => "Đã tải lên & băm SHA-256 tài liệu hợp tác #{$docId} ({$origName}) ở trạng thái Chờ thẩm định.",
    ];
}

/**
 * [BC83.6] Admin/Super Admin thẩm định tài liệu đối tác (da_tham_dinh / tu_choi) kèm Audit Log.
 * Tài liệu kiểm thử (La_Tai_Lieu_Kiem_Thu = 1) không thể được thẩm định làm căn cứ mở bán thật.
 */
function reviewPartnerVerificationDocument(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $docId,
    string $decision,
    string $note = ''
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Admin / Super Admin mới có quyền thẩm định tài liệu đối tác.'];
    }
    if (!in_array($decision, ['da_tham_dinh', 'tu_choi'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Quyết định thẩm định không hợp lệ.'];
    }
    $st = $db->prepare("
        SELECT Ma_Tai_Lieu, Ma_Doi_Tac, Ma_Khach_San, Ten_File_Goc,
               COALESCE(La_Tai_Lieu_Kiem_Thu, 0) AS La_Tai_Lieu_Kiem_Thu
        FROM   TAI_LIEU_DOITAC
        WHERE  Ma_Tai_Lieu = :id AND Trang_Thai_Tai_Lieu = 'active'
        LIMIT  1
    ");
    $st->execute([':id' => $docId]);
    $doc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$doc) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy tài liệu cần thẩm định.'];
    }
    if ((int)$doc['La_Tai_Lieu_Kiem_Thu'] === 1 && $decision === 'da_tham_dinh') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tài liệu đánh dấu kiểm thử không được phép thẩm định làm chứng từ hợp đồng thật.'];
    }

    $upd = $db->prepare("
        UPDATE TAI_LIEU_DOITAC
        SET Trang_Thai_Tham_Dinh = :dec,
            Nguoi_Tham_Dinh      = :uid,
            Ngay_Tham_Dinh       = NOW(),
            Ghi_Chu_Tham_Dinh    = :note
        WHERE Ma_Tai_Lieu = :id
    ");
    $upd->execute([
        ':dec'  => $decision,
        ':uid'  => $actorId,
        ':note' => mb_substr(trim($note), 0, 500, 'UTF-8') ?: null,
        ':id'   => $docId,
    ]);

    try {
        $db->prepare("
            INSERT INTO LICH_SU_XAC_MINH_DOITAC (
                Ma_Khach_San, Ma_Doi_Tac, Hanh_Dong,
                Trang_Thai_Xac_Minh_Truoc, Trang_Thai_Xac_Minh_Sau,
                So_Hop_Dong, Can_Cu_Hop_Tac, Duoc_Phep_Booking_Sau,
                Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :hid, :dtid, :act,
                NULL, NULL,
                NULL, NULL, 0,
                :uid, :role, :gc
            )
        ")->execute([
            ':hid'  => (int)$doc['Ma_Khach_San'],
            ':dtid' => (int)$doc['Ma_Doi_Tac'],
            ':act'  => 'review_partner_document_' . $decision,
            ':uid'  => $actorId,
            ':role' => $actorRole,
            ':gc'   => "Thẩm định tài liệu #{$docId} ({$doc['Ten_File_Goc']}): {$decision}" . ($note !== '' ? " — {$note}" : ''),
        ]);
    } catch (Throwable $e) {
    }

    $decLabel = $decision === 'da_tham_dinh' ? 'Đã thẩm định' : 'Từ chối';

    return [
        'success'     => true,
        'http_status' => 200,
        'document_id' => $docId,
        'decision'    => $decision,
        'message'     => "Đã cập nhật thẩm định tài liệu #{$docId} ({$doc['Ten_File_Goc']}) → {$decLabel}.",
    ];
}

/**
 * [BC83.5] Xem trước & mô phỏng tính giá mở bán (Go-Live Dry-Run Preview) cho khách sạn đối tác trước khi chính thức mở bán.
 * Kiểm tra đầy đủ: hợp đồng đã xác minh, tài liệu đính kèm SHA-256, giá phòng thực tế, thuế VAT + phí dịch vụ của đối tác, tồn phòng mở bán và chính sách thanh toán.
 */
function previewHotelGoLiveSimulation(PDO $db, int $hotelId, string $checkin = '', string $checkout = '', int $rooms = 1): array
{
    $readiness = assessHotelRealBookingReadiness($db, $hotelId);
    if (empty($readiness['hotel'])) {
        return ['ok' => false, 'message' => 'Không tìm thấy khách sạn.', 'readiness' => $readiness];
    }

    $hotel = $readiness['hotel'];
    if ($checkin === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkin)) {
        $checkin = date('Y-m-d', strtotime('+1 day'));
    }
    if ($checkout === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkout) || $checkout <= $checkin) {
        $checkout = date('Y-m-d', strtotime($checkin . ' +2 days'));
    }
    $rooms = max(1, $rooms);

    $stRooms = $db->prepare("
        SELECT Ma_Loai_Phong, Ten_Loai_Phong, So_Luong_Phong, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Trang_Thai
        FROM   LOAI_PHONG
        WHERE  Ma_Khach_San = :hid
          AND  Trang_Thai = 'active'
        ORDER  BY Ma_Loai_Phong ASC
    ");
    $stRooms->execute([':hid' => $hotelId]);
    $roomTypes = $stRooms->fetchAll(PDO::FETCH_ASSOC);

    if (!function_exists('boGetSystemTaxConfig') && is_file(__DIR__ . '/multiroom-booking-functions.php')) {
        require_once __DIR__ . '/multiroom-booking-functions.php';
    }
    $sysTaxGoLive = function_exists('boGetSystemTaxConfig') ? boGetSystemTaxConfig() : ['default_vat_pct' => 10.0, 'default_service_fee_pct' => 0.0];
    $vatPct = ($hotel['Ty_Le_Thue_VAT'] ?? null) !== null && is_numeric($hotel['Ty_Le_Thue_VAT'])
        ? (float)$hotel['Ty_Le_Thue_VAT']
        : (float)$sysTaxGoLive['default_vat_pct'];
    $srvPct = ($hotel['Ty_Le_Phi_Dich_Vu'] ?? null) !== null && is_numeric($hotel['Ty_Le_Phi_Dich_Vu'])
        ? (float)$hotel['Ty_Le_Phi_Dich_Vu']
        : (float)$sysTaxGoLive['default_service_fee_pct'];
    $totalTaxFeePct = $vatPct + $srvPct;

    require_once __DIR__ . '/price-functions.php';
    require_once __DIR__ . '/inventory-functions.php';

    $roomPreviews = [];
    foreach ($roomTypes as $rt) {
        $rid = (int)$rt['Ma_Loai_Phong'];
        $priceCalc = calculateMultiNightRoomPrice($db, $rid, $checkin, $checkout, $rooms);
        $availCheck = checkRoomAvailability($db, $rid, $checkin, $checkout, $rooms, false);

        $roomSub = !empty($priceCalc['ok']) ? (float)$priceCalc['room_total'] : 0.0;
        $taxFee  = round($roomSub * ($totalTaxFeePct / 100.0), 2);
        $grand   = round($roomSub + $taxFee, 2);

        $roomPreviews[] = [
            'room_type_id'   => $rid,
            'room_type_name' => $rt['Ten_Loai_Phong'],
            'physical_rooms' => (int)$rt['So_Luong_Phong'],
            'price_ok'       => !empty($priceCalc['ok']),
            'avail_ok'       => !empty($availCheck['available']),
            'min_available'  => (int)($availCheck['min_available'] ?? 0),
            'room_subtotal'  => $roomSub,
            'vat_pct'        => $vatPct,
            'service_fee_pct'=> $srvPct,
            'tax_fee_amount' => $taxFee,
            'grand_total'    => $grand,
            'bookable_now'   => !empty($readiness['ready']) && !empty($priceCalc['ok']) && !empty($availCheck['available']),
        ];
    }

    return [
        'ok'             => true,
        'hotel_id'       => $hotelId,
        'hotel_name'     => $hotel['Ten_Khach_San'],
        'ready_to_sell'  => !empty($readiness['ready']),
        'status_code'    => $readiness['status_code'],
        'checkin'        => $checkin,
        'checkout'       => $checkout,
        'rooms_requested'=> $rooms,
        'payment_policy' => $hotel['Chinh_Sach_Thanh_Toan'] ?? 'pay_after_confirm',
        'confirm_method' => $hotel['Phuong_Thuc_Xac_Nhan'] ?? 'manual_partner',
        'vat_pct'        => $vatPct,
        'service_fee_pct'=> $srvPct,
        'documents_count'=> count($readiness['documents'] ?? []),
        'room_previews'  => $roomPreviews,
        'readiness'      => $readiness,
    ];
}

/**
 * Khôi phục khách sạn đang bị ẩn (An_Danh_Muc_Chinh = 1) ra danh mục giới thiệu/chọn phòng
 * chỉ khi đã có ít nhất 1 loại phòng được Admin duyệt (active). Không tự mở đặt trực tiếp.
 */
function restoreHiddenHotelToCatalog(PDO $db, int $userId, string $userRole, int $hotelId): array
{
    if ($userRole !== 'admin' && $userRole !== 'operator') {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên / Vận hành mới được khôi phục khách sạn ra danh mục công khai.'];
    }
    if ($hotelId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã khách sạn không hợp lệ.'];
    }
    $st = $db->prepare("
        SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh, Nguon_Du_Lieu,
               (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = KHACHSAN.Ma_Khach_San AND lp.Trang_Thai = 'active') AS Active_Rooms
        FROM KHACHSAN
        WHERE Ma_Khach_San = :hid
        LIMIT 1
    ");
    $st->execute([':hid' => $hotelId]);
    $h = $st->fetch(PDO::FETCH_ASSOC);
    if (!$h) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy khách sạn.'];
    }
    if (($h['Nguon_Du_Lieu'] ?? '') === 'demo') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Không được công khai hồ sơ Demo ẩn ra danh mục chính.'];
    }
    if ((int)$h['Active_Rooms'] <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Cần phê duyệt ít nhất 1 loại phòng đang hoạt động trước khi khôi phục khách sạn ra danh mục công khai.'];
    }
    $upd = $db->prepare("UPDATE KHACHSAN SET An_Danh_Muc_Chinh = 0 WHERE Ma_Khach_San = :hid");
    $upd->execute([':hid' => $hotelId]);
    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }
    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => 'Đã khôi phục "' . $h['Ten_Khach_San'] . '" ra danh mục giới thiệu/chọn phòng (không tự mở đặt trực tiếp nếu thiếu giá/tồn/chính sách).',
    ];
}

/**
 * [BC94.3] Lấy danh sách khách sạn đang có LOAI_PHONG ở trạng thái pending để Admin duyệt hàng loạt.
 */
function getPendingModerationBatchesByHotel(PDO $db): array
{
    $rows = $db->query("
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.Dien_Tich_M2,
               lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Loai_Giuong, lp.So_Luong_Phong,
               lp.Nguon_Du_Lieu, lp.Xac_Nhan_Thong_So, lp.Xac_Nhan_Quyen_Hinh_Anh,
               k.Ten_Khach_San, k.Trang_Thai AS Hotel_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               k.Dia_Chi, k.Vi_Do, k.Kinh_Do, tt.Ten_Tinh_Thanh
        FROM   LOAI_PHONG lp
        JOIN   KHACHSAN   k  ON k.Ma_Khach_San   = lp.Ma_Khach_San
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE  lp.Trang_Thai = 'pending'
        ORDER  BY k.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $grouped = [];
    foreach ($rows as $r) {
        $hid = (int)$r['Ma_Khach_San'];
        if (!isset($grouped[$hid])) {
            $grouped[$hid] = [
                'hotel_id'          => $hid,
                'hotel_name'        => $r['Ten_Khach_San'],
                'city'              => $r['Ten_Tinh_Thanh'],
                'hotel_status'      => $r['Hotel_Trang_Thai'],
                'is_hidden'         => (int)$r['An_Danh_Muc_Chinh'] === 1,
                'has_verified_geo'  => !empty($r['Dia_Chi']) && $r['Vi_Do'] !== null && $r['Kinh_Do'] !== null,
                'rooms'             => [],
            ];
        }
        $hasUrl = !empty($r['Nguon_Du_Lieu']) && preg_match('#^https?://#i', (string)$r['Nguon_Du_Lieu']);
        $hasSpecs = (float)($r['Dien_Tich_M2'] ?? 0) > 0 && (int)($r['So_Nguoi_Lon_Toi_Da'] ?? 0) > 0 && trim((string)($r['Loai_Giuong'] ?? '')) !== '';
        if ($hasUrl && $hasSpecs) {
            $r['Moderation_Class'] = 'ready_reference';
            $r['Moderation_Label'] = 'Đủ thông tin duyệt tham khảo';
        } elseif ($hasUrl || $hasSpecs) {
            $r['Moderation_Class'] = 'needs_info';
            $r['Moderation_Label'] = 'Cần bổ sung / đối chiếu';
        } else {
            $r['Moderation_Class'] = 'invalid';
            $r['Moderation_Label'] = 'Không đạt, cần sửa dữ liệu';
        }
        $grouped[$hid]['rooms'][] = $r;
    }
    return array_values($grouped);
}

/**
 * [BC94.3] Admin/Vận hành duyệt hoặc từ chối hàng loạt LOAI_PHONG pending theo từng khách sạn.
 * Tự động kiểm tra điều kiện khôi phục khách sạn đang ẩn (An_Danh_Muc_Chinh = 0) hoặc công khai hồ sơ
 * giới thiệu (pending -> reference) nếu Admin tích chọn và có đủ >= 1 phòng active + địa chỉ/tọa độ.
 */
function batchModerateRoomTypesByHotel(
    PDO $db,
    int $userId,
    string $userRole,
    int $hotelId,
    array $roomIds,
    string $decision,
    int $confirmSpecs,
    int $confirmImage,
    bool $autoRestorePublic,
    string $note = '',
    string $imageMode = 'default_bookingone'
): array {
    if ($userRole !== 'admin' && $userRole !== 'operator') {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên / Vận hành mới có quyền duyệt hàng loạt loại phòng.'];
    }
    if ($hotelId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tham số khách sạn hoặc quyết định duyệt không hợp lệ.'];
    }
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $roomIds), static fn($v) => $v > 0)));
    if (empty($cleanIds)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn ít nhất 1 loại phòng đang chờ kiểm duyệt để xử lý.'];
    }
    $needsThirdPartyImageRights = ($imageMode === 'third_party');
    if ($decision === 'approve' && ($confirmSpecs !== 1 || ($needsThirdPartyImageRights && $confirmImage !== 1))) {
        return ['success' => false, 'http_status' => 400, 'message' => $needsThirdPartyImageRights
            ? 'Bắt buộc tích xác nhận thông số nguồn và quyền sử dụng hình ảnh bên thứ ba trước khi phê duyệt.'
            : 'Bắt buộc tích xác nhận đã đối chiếu thông số từ nguồn chính thức trước khi phê duyệt.'];
    }

    $nextStatus = $decision === 'approve' ? 'active' : 'inactive';
    $ph = implode(',', array_fill(0, count($cleanIds), '?'));
    $stFetch = $db->prepare("SELECT Ma_Loai_Phong, Ten_Loai_Phong, Nguon_Du_Lieu, Trang_Thai FROM LOAI_PHONG WHERE Ma_Khach_San = ? AND Trang_Thai = 'pending' AND Ma_Loai_Phong IN ($ph)");
    $stFetch->execute(array_merge([$hotelId], $cleanIds));
    $targets = $stFetch->fetchAll(PDO::FETCH_ASSOC);
    if (empty($targets)) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng chờ kiểm duyệt hợp lệ thuộc khách sạn #' . $hotelId . '.'];
    }

    $upd = $db->prepare("
        UPDATE LOAI_PHONG
        SET Trang_Thai = ?,
            Xac_Nhan_Thong_So = ?,
            Xac_Nhan_Quyen_Hinh_Anh = ?,
            Nguoi_Duyet = ?,
            Ngay_Duyet = NOW()
        WHERE Ma_Loai_Phong = ? AND Ma_Khach_San = ? AND Trang_Thai = 'pending'
    ");

    $processed = 0;
    $stRoomImgsChk = $db->prepare('SELECT Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = ?');
    foreach ($targets as $t) {
        $ridTarget = (int)$t['Ma_Loai_Phong'];
        // [BC174 IMG-GOV-P1-01] Tuyệt đối KHÔNG tự bật Xac_Nhan_Quyen_Hinh_Anh=1 nếu ảnh chưa đạt chuẩn thương mại
        $safeImgRightsFlag = 0;
        if ($decision === 'approve' && $confirmImage === 1) {
            $stRoomImgsChk->execute([$ridTarget]);
            $rImgPaths = $stRoomImgsChk->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($rImgPaths) && function_exists('boCanMarkImageCommercialVerified')) {
                $allCommercialOk = true;
                foreach ($rImgPaths as $rImgP) {
                    $gChk = boCanMarkImageCommercialVerified($db, (string)$rImgP);
                    if (empty($gChk['allowed'])) {
                        $allCommercialOk = false;
                        break;
                    }
                }
                if ($allCommercialOk) {
                    $safeImgRightsFlag = 1;
                } elseif ($needsThirdPartyImageRights) {
                    if (function_exists('boLogImageGovernanceBlockedEvent')) {
                        boLogImageGovernanceBlockedEvent(
                            $db,
                            $userId,
                            $userRole,
                            "Blocked batchModerateRoomTypesByHotel Xac_Nhan_Quyen_Hinh_Anh=1 on KS #{$hotelId} room #{$ridTarget}"
                        );
                    }
                    return [
                        'success'     => false,
                        'http_status' => 422,
                        'message'     => "Từ chối bật Xac_Nhan_Quyen_Hinh_Anh = 1 cho loại phòng #{$ridTarget} (HTTP 422): Ảnh liên kết chưa có chứng từ bản quyền thương mại đối tác hợp lệ.",
                    ];
                }
            }
        }

        $upd->execute([
            $nextStatus,
            $decision === 'approve' ? 1 : 0,
            $safeImgRightsFlag,
            $userId,
            $ridTarget,
            $hotelId,
        ]);
        if ($upd->rowCount() > 0) {
            $processed++;
            recordRoomTypeModerationLog(
                $db,
                $ridTarget,
                $hotelId,
                (string)$t['Ten_Loai_Phong'],
                $decision === 'approve' ? 'phe_duyet_hang_loat' : 'tu_choi_hang_loat',
                'pending',
                $nextStatus,
                $t['Nguon_Du_Lieu'] ?? null,
                $decision === 'approve' ? 1 : 0,
                $safeImgRightsFlag,
                $userId,
                $userRole,
                $note !== '' ? $note : 'Duyệt hàng loạt theo khách sạn.'
            );
        }
    }

    $restoredMsg = '';
    if ($decision === 'approve' && $autoRestorePublic && $processed > 0) {
        $hRow = $db->prepare("
            SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, COALESCE(An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                   Nguon_Du_Lieu, Dia_Chi, Vi_Do, Kinh_Do,
                   (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = KHACHSAN.Ma_Khach_San AND lp.Trang_Thai = 'active') AS Active_Rooms
            FROM KHACHSAN WHERE Ma_Khach_San = ? LIMIT 1
        ");
        $hRow->execute([$hotelId]);
        $h = $hRow->fetch(PDO::FETCH_ASSOC);
        if ($h && ($h['Nguon_Du_Lieu'] ?? '') !== 'demo' && (int)$h['Active_Rooms'] > 0) {
            if ($h['Trang_Thai'] === 'reference' && (int)$h['An_Danh_Muc_Chinh'] === 1) {
                $db->prepare("UPDATE KHACHSAN SET An_Danh_Muc_Chinh = 0 WHERE Ma_Khach_San = ?")->execute([$hotelId]);
                $restoredMsg = ' Đã tự động khôi phục khách sạn ra danh mục công khai (chỉ giới thiệu/chọn phòng).';
            } elseif ($h['Trang_Thai'] === 'pending' && !empty($h['Dia_Chi']) && $h['Vi_Do'] !== null && $h['Kinh_Do'] !== null) {
                $db->prepare("UPDATE KHACHSAN SET Trang_Thai = 'reference', An_Danh_Muc_Chinh = 0 WHERE Ma_Khach_San = ?")->execute([$hotelId]);
                $restoredMsg = ' Đã công khai hồ sơ thay thế ở trạng thái giới thiệu tham khảo.';
            }
        }
    }

    if ($processed > 0 && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'message'     => ($decision === 'approve' ? "Đã phê duyệt {$processed} loại phòng." : "Đã từ chối {$processed} loại phòng.") . $restoredMsg,
    ];
}

/**
 * [BC154] Xác định phạm vi khách sạn đang chọn trong phiên làm việc của Hotel Admin (0 = Tất cả KS được phân công).
 * Kiểm tra chặt chẽ với danh sách $manageableHotels ở phía server.
 */
function resolvePartnerActiveHotelScope(array $manageableHotels): int
{
    $allowedIds = [];
    foreach ($manageableHotels as $h) {
        $allowedIds[(int)$h['Ma_Khach_San']] = true;
    }
    if (isset($_GET['switch_hotel_id'])) {
        $req = (int)$_GET['switch_hotel_id'];
        if ($req === 0) {
            $_SESSION['ha_selected_hotel_id'] = 0;
        } elseif ($req > 0 && isset($allowedIds[$req])) {
            $_SESSION['ha_selected_hotel_id'] = $req;
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !isset($_GET['export'])) {
        // [BC158 SW-01] Đồng bộ ngược bộ lọc khách sạn hợp lệ trên trang (hotel_id / ma_khach_san) vào phiên Hotel Switcher.
        // Tuyệt đối không ghi nhận mã khách sạn ngoài phạm vi phân công để các chốt chặn HTTP 403 trên từng trang hoạt động nguyên vẹn.
        if (isset($_GET['hotel_id']) && $_GET['hotel_id'] !== '') {
            $req = (int)$_GET['hotel_id'];
            if ($req === 0) {
                $_SESSION['ha_selected_hotel_id'] = 0;
            } elseif ($req > 0 && isset($allowedIds[$req])) {
                $_SESSION['ha_selected_hotel_id'] = $req;
            }
        } elseif (isset($_GET['ma_khach_san']) && $_GET['ma_khach_san'] !== '') {
            $req = (int)$_GET['ma_khach_san'];
            if ($req > 0 && isset($allowedIds[$req])) {
                $_SESSION['ha_selected_hotel_id'] = $req;
            }
        }
    }
    $cur = (int)($_SESSION['ha_selected_hotel_id'] ?? 0);
    if ($cur > 0 && !isset($allowedIds[$cur])) {
        $_SESSION['ha_selected_hotel_id'] = 0;
        return 0;
    }
    return $cur;
}

/**
 * [BC154] Lấy bản đồ ảnh đại diện thực tế của các khách sạn từ ANH_KHACHSAN (không dùng ảnh giả / mượn ảnh KS khác).
 */
function getHotelCoverImageMap(PDO $db, array $hotelIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
    if (empty($ids)) {
        return [];
    }
    $in = implode(',', $ids);
    $rows = $db->query("
        SELECT Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Ma_Anh
        FROM   ANH_KHACHSAN
        WHERE  Ma_Khach_San IN ({$in})
        ORDER  BY Ma_Khach_San ASC, La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $map = [];
    foreach ($ids as $hid) {
        $map[$hid] = ['has_real_image' => false, 'path' => '', 'url' => '', 'count' => 0];
    }
    $rootDir = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
    foreach ($rows as $r) {
        $hid  = (int)$r['Ma_Khach_San'];
        $path = ltrim(trim((string)$r['Duong_Dan_Anh']), '/\\');
        $map[$hid]['count']++;
        if (!$map[$hid]['has_real_image'] && $path !== '') {
            if (preg_match('#^https?://#i', $path)) {
                $map[$hid]['has_real_image'] = true;
                $map[$hid]['path'] = $path;
                $map[$hid]['url']  = $path;
            } elseif (is_file($rootDir . '/' . $path)) {
                $map[$hid]['has_real_image'] = true;
                $map[$hid]['path'] = $path;
                $map[$hid]['url']  = function_exists('asset') ? asset($path) : (BASE_URL . $path);
            }
        }
    }
    return $map;
}

/**
 * [BC154] Render HTML ảnh thu nhỏ khách sạn hoặc placeholder BookingOne chuẩn (không dùng chung 1 ảnh giả).
 */
function renderAdminHotelThumbHtml(?array $imgMeta, string $hotelName, int $w = 64, int $h = 46): string
{
    $safeAlt = htmlspecialchars($hotelName, ENT_QUOTES, 'UTF-8');
    if (!empty($imgMeta['has_real_image']) && !empty($imgMeta['url'])) {
        $safeUrl = htmlspecialchars((string)$imgMeta['url'], ENT_QUOTES, 'UTF-8');
        return '<img src="' . $safeUrl . '" alt="' . $safeAlt . '" class="adm-hotel-thumb" style="width:' . $w . 'px;height:' . $h . 'px" loading="lazy">';
    }
    return '<span class="adm-no-img-box" style="width:' . $w . 'px;height:' . $h . 'px" title="Khách sạn chưa cập nhật ảnh đại diện">'
        . '<i class="fa-solid fa-hotel" style="font-size:13px;color:#0284c7"></i>'
        . '<span style="font-size:9.5px;line-height:1.1;margin-top:2px">Chưa có ảnh</span>'
        . '</span>';
}

/**
 * [BC154] Lấy danh sách ảnh của 1 khách sạn để quản lý trong admin/khach-san/.
 */
function getHotelImagesForAdmin(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0) {
        return [];
    }
    $st = $db->prepare("
        SELECT Ma_Anh, Ma_Khach_San, Duong_Dan_Anh, COALESCE(La_Anh_Chinh, 0) AS La_Anh_Chinh, COALESCE(Thu_Tu_Hien_Thi, 0) AS Thu_Tu_Hien_Thi
        FROM   ANH_KHACHSAN
        WHERE  Ma_Khach_San = :hid
        ORDER  BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC
    ");
    $st->execute([':hid' => $hotelId]);
    $list = $st->fetchAll(PDO::FETCH_ASSOC);
    $rootDir = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
    foreach ($list as &$item) {
        $p = ltrim(trim((string)$item['Duong_Dan_Anh']), '/\\');
        $item['_exists'] = ($p !== '' && (preg_match('#^https?://#i', $p) || is_file($rootDir . '/' . $p)));
        $item['_url']    = $item['_exists'] ? (preg_match('#^https?://#i', $p) ? $p : (function_exists('asset') ? asset($p) : (BASE_URL . $p))) : '';
    }
    unset($item);
    return $list;
}

/**
 * [BC154 + BC174 WR-NFR-002] Upload ảnh khách sạn thuộc phạm vi quản lý (JPG/PNG/WEBP, <= 5MB).
 * Bắt buộc kiểm tra is_uploaded_file (web), magic bytes, finfo MIME, getimagesize (<= 4096×4096)
 * và mã hóa lại toàn bộ điểm ảnh bằng GD để loại bỏ hoàn toàn EXIF / polyglot payload.
 */
function uploadManagedHotelImage(PDO $db, int $userId, string $role, int $hotelId, array $file, bool $makePrimary = false): array
{
    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }
    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_file($tmpPath) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn tệp hình ảnh hợp lệ (JPG, PNG, WEBP).'];
    }
    if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpPath)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Nguồn tệp tải lên không hợp lệ.'];
    }

    $actualSize = (int)(@filesize($tmpPath) ?: ($file['size'] ?? 0));
    if ($actualSize < 32 || $actualSize > 5 * 1024 * 1024) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Dung lượng ảnh không hợp lệ (từ 32 bytes đến tối đa 5MB).'];
    }

    $rawHeader = (string)@file_get_contents($tmpPath, false, null, 0, 16);
    $finfo     = new finfo(FILEINFO_MIME_TYPE);
    $mime      = (string)$finfo->file($tmpPath);
    $extMap    = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Định dạng tệp không được hỗ trợ. Chỉ chấp nhận JPG, PNG hoặc WEBP.'];
    }

    // Kiểm tra magic bytes khớp với MIME thực tế
    $magicOk = match ($mime) {
        'image/jpeg' => (strncmp($rawHeader, "\xFF\xD8\xFF", 3) === 0),
        'image/png'  => (strncmp($rawHeader, "\x89PNG\r\n\x1a\n", 8) === 0),
        'image/webp' => (strncmp($rawHeader, 'RIFF', 4) === 0 && substr($rawHeader, 8, 4) === 'WEBP'),
        default      => false,
    };
    if (!$magicOk) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Chữ ký tệp (magic bytes) không khớp định dạng ảnh hợp lệ.'];
    }

    $imgInfo = @getimagesize($tmpPath);
    $imgW    = (int)($imgInfo[0] ?? 0);
    $imgH    = (int)($imgInfo[1] ?? 0);
    $imgMime = (string)($imgInfo['mime'] ?? '');
    if ($imgInfo === false || $imgMime !== $mime || $imgW <= 0 || $imgH <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tệp tải lên không phải hình ảnh hợp lệ hoặc không khớp định dạng thực tế.'];
    }
    if ($imgW > 4096 || $imgH > 4096) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Kích thước điểm ảnh vượt giới hạn tối đa 4096×4096 pixels.'];
    }
    if (!extension_loaded('gd')) {
        return ['success' => false, 'http_status' => 500, 'message' => 'Máy chủ chưa kích hoạt thư viện GD để mã hóa lại ảnh an toàn.'];
    }

    $srcImg = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($tmpPath),
        'image/png'  => @imagecreatefrompng($tmpPath),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmpPath) : false,
        default      => false,
    };
    if ($srcImg === false) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Không thể giải mã tệp ảnh bằng GD. Tệp có thể bị hỏng hoặc giả mạo định dạng.'];
    }

    $cleanImg = @imagecreatetruecolor($imgW, $imgH);
    if ($cleanImg === false) {
        @imagedestroy($srcImg);
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể khởi tạo bộ đệm xử lý ảnh trên máy chủ.'];
    }
    if ($mime === 'image/png' || $mime === 'image/webp') {
        imagealphablending($cleanImg, false);
        imagesavealpha($cleanImg, true);
        $transparent = imagecolorallocatealpha($cleanImg, 0, 0, 0, 127);
        imagefilledrectangle($cleanImg, 0, 0, $imgW, $imgH, $transparent);
    }
    imagecopy($cleanImg, $srcImg, 0, 0, 0, 0, $imgW, $imgH);
    @imagedestroy($srcImg);

    $ext     = $extMap[$mime];
    $folder  = sprintf('assets/images/hotels/hotel_%02d', $hotelId);
    $rootDir = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
    $absDir  = $rootDir . '/' . $folder;
    if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
        @imagedestroy($cleanImg);
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể khởi tạo thư mục lưu ảnh khách sạn.'];
    }
    $fileName = 'gallery_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
    $relPath  = $folder . '/' . $fileName;
    $destPath = $absDir . '/' . $fileName;

    $savedOk = match ($mime) {
        'image/jpeg' => @imagejpeg($cleanImg, $destPath, 88),
        'image/png'  => @imagepng($cleanImg, $destPath, 6),
        'image/webp' => function_exists('imagewebp') ? @imagewebp($cleanImg, $destPath, 88) : false,
        default      => false,
    };
    @imagedestroy($cleanImg);

    if (!$savedOk || !is_file($destPath)) {
        @unlink($destPath);
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể mã hóa lại và lưu tệp ảnh tải lên.'];
    }

    $cntSt = $db->prepare('SELECT COUNT(*), COALESCE(MAX(Thu_Tu_Hien_Thi), 0) FROM ANH_KHACHSAN WHERE Ma_Khach_San = :hid');
    $cntSt->execute([':hid' => $hotelId]);
    [$existingCount, $maxOrder] = array_map('intval', $cntSt->fetch(PDO::FETCH_NUM) ?: [0, 0]);
    $isPrimary = ($makePrimary || $existingCount === 0) ? 1 : 0;

    $db->beginTransaction();
    try {
        if ($isPrimary === 1) {
            $db->prepare('UPDATE ANH_KHACHSAN SET La_Anh_Chinh = 0 WHERE Ma_Khach_San = :hid')->execute([':hid' => $hotelId]);
        }
        $ins = $db->prepare('INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) VALUES (:hid, :p, :prim, :ord)');
        $ins->execute([
            ':hid'  => $hotelId,
            ':p'    => $relPath,
            ':prim' => $isPrimary,
            ':ord'  => $maxOrder + 1,
        ]);
        $newImageId = (int)$db->lastInsertId();
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        @unlink($destPath);
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể lưu thông tin ảnh khách sạn vào CSDL.'];
    }

    if (function_exists('boRegisterUploadedImageInGovernance')) {
        boRegisterUploadedImageInGovernance($db, $relPath, $destPath, 'hotel_portal_upload_ks_' . $hotelId);
    }
    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    return [
        'success'       => true,
        'http_status'   => 200,
        'image_id'      => $newImageId,
        'relative_path' => $relPath,
        'gd_reencoded'  => true,
        'message'       => 'Đã kiểm duyệt định dạng, mã hóa lại điểm ảnh (xóa EXIF) và tải lên hình ảnh mới cho khách sạn #' . $hotelId . '.',
    ];
}

/**
 * [BC154] Đặt ảnh đại diện chính (La_Anh_Chinh = 1) cho khách sạn thuộc quyền quản lý.
 */
function setManagedHotelPrimaryImage(PDO $db, int $userId, string $role, int $hotelId, int $imageId): array
{
    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }
    $chk = $db->prepare('SELECT Ma_Anh FROM ANH_KHACHSAN WHERE Ma_Anh = :aid AND Ma_Khach_San = :hid LIMIT 1');
    $chk->execute([':aid' => $imageId, ':hid' => $hotelId]);
    if (!$chk->fetchColumn()) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy ảnh thuộc khách sạn này.'];
    }
    $db->beginTransaction();
    $db->prepare('UPDATE ANH_KHACHSAN SET La_Anh_Chinh = 0 WHERE Ma_Khach_San = :hid')->execute([':hid' => $hotelId]);
    $db->prepare('UPDATE ANH_KHACHSAN SET La_Anh_Chinh = 1 WHERE Ma_Anh = :aid AND Ma_Khach_San = :hid')->execute([':aid' => $imageId, ':hid' => $hotelId]);
    $db->commit();
    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }
    return ['success' => true, 'http_status' => 200, 'message' => 'Đã đặt ảnh #' . $imageId . ' làm ảnh đại diện chính của khách sạn.'];
}

/**
 * [BC154] Xóa ảnh khách sạn thuộc quyền quản lý (tự chuyển ảnh chính nếu xóa ảnh đang là ảnh bìa).
 */
function deleteManagedHotelImage(PDO $db, int $userId, string $role, int $hotelId, int $imageId): array
{
    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
    }
    $chk = $db->prepare('SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh FROM ANH_KHACHSAN WHERE Ma_Anh = :aid AND Ma_Khach_San = :hid LIMIT 1');
    $chk->execute([':aid' => $imageId, ':hid' => $hotelId]);
    $row = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy ảnh thuộc khách sạn này.'];
    }
    $cntSt = $db->prepare('SELECT COUNT(*) FROM ANH_KHACHSAN WHERE Ma_Khach_San = :hid');
    $cntSt->execute([':hid' => $hotelId]);
    if ((int)$cntSt->fetchColumn() <= 1) {
        return ['success' => false, 'http_status' => 409, 'message' => 'Không thể xóa ảnh duy nhất của khách sạn. Vui lòng tải ảnh mới trước khi xóa ảnh cũ.'];
    }

    $db->beginTransaction();
    $db->prepare('DELETE FROM ANH_KHACHSAN WHERE Ma_Anh = :aid AND Ma_Khach_San = :hid')->execute([':aid' => $imageId, ':hid' => $hotelId]);
    if ((int)$row['La_Anh_Chinh'] === 1) {
        $nextSt = $db->prepare('SELECT Ma_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San = :hid ORDER BY Thu_Tu_Hien_Thi ASC, Ma_Anh ASC LIMIT 1');
        $nextSt->execute([':hid' => $hotelId]);
        $nextId = (int)$nextSt->fetchColumn();
        if ($nextId > 0) {
            $db->prepare('UPDATE ANH_KHACHSAN SET La_Anh_Chinh = 1 WHERE Ma_Anh = :aid')->execute([':aid' => $nextId]);
        }
    }
    $db->commit();

    $relPath = ltrim((string)$row['Duong_Dan_Anh'], '/\\');
    if (strpos($relPath, 'gallery_') !== false) {
        $rootDir = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
        if (is_file($rootDir . '/' . $relPath)) {
            @unlink($rootDir . '/' . $relPath);
        }
    }
    if (function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }
    return ['success' => true, 'http_status' => 200, 'message' => 'Đã xóa ảnh #' . $imageId . ' khỏi khách sạn.'];
}

// ============================================================================
// [BC173 / WR-HA-002] HOTEL MANAGER PIN (PBKDF2-HMAC-SHA256 + PER-HOTEL SALT)
// ============================================================================

if (!defined('BO_MANAGER_PIN_PBKDF2_ITERATIONS')) {
    define('BO_MANAGER_PIN_PBKDF2_ITERATIONS', 100000);
}
if (!defined('BO_MANAGER_PIN_PBKDF2_LENGTH')) {
    define('BO_MANAGER_PIN_PBKDF2_LENGTH', 64);
}
if (!defined('BO_MANAGER_PIN_SESSION_TTL')) {
    define('BO_MANAGER_PIN_SESSION_TTL', 1800); // 30 minutes
}
if (!defined('BO_MANAGER_PIN_MAX_ATTEMPTS')) {
    define('BO_MANAGER_PIN_MAX_ATTEMPTS', 5);
}
if (!defined('BO_MANAGER_PIN_LOCKOUT_WINDOW')) {
    define('BO_MANAGER_PIN_LOCKOUT_WINDOW', 900); // 15 minutes
}

/**
 * Internal helper: ensure rate-limit & security audit functions are loaded.
 */
function boEnsureManagerPinSecurityLibs(): void
{
    if (!function_exists('boRateLimitCheck') || !function_exists('boLogSecurityAudit')) {
        $rlFile = __DIR__ . '/rate-limit-functions.php';
        if (is_file($rlFile)) {
            require_once $rlFile;
        }
    }
}

/**
 * Internal helper: defensive check that KHACHSAN PIN columns exist in live DB.
 */
function boHotelManagerPinColumnsExist(PDO $db): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $st = $db->query("SHOW COLUMNS FROM KHACHSAN LIKE 'Yeu_Cau_PIN_Quan_Ly'");
        $cached = (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        $cached = false;
    }
    return $cached;
}

/**
 * Internal helper: resolve actor role when caller passes only $actorId.
 */
function boResolveActorRoleForPin(PDO $db, int $actorId, ?string $actorRole = null): string
{
    $roleClean = trim((string)$actorRole);
    if ($roleClean !== '') {
        return $roleClean;
    }
    if (function_exists('currentUserId') && function_exists('currentUserRole') && currentUserId() === $actorId && $actorId > 0) {
        $sessRole = trim((string)currentUserRole());
        if ($sessRole !== '') {
            return $sessRole;
        }
    }
    if ($actorId <= 0) {
        return '';
    }
    try {
        $st = $db->prepare('SELECT Vai_Tro FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
        $st->execute([':uid' => $actorId]);
        return trim((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Compute PBKDF2-HMAC-SHA256 hash of a hotel manager PIN using cryptographic per-hotel salt.
 */
function boHashHotelManagerPin(string $pin, string $salt): string
{
    return hash_pbkdf2(
        'sha256',
        $pin,
        $salt,
        BO_MANAGER_PIN_PBKDF2_ITERATIONS,
        BO_MANAGER_PIN_PBKDF2_LENGTH,
        false
    );
}

/**
 * Check whether a hotel actively requires Hotel Manager PIN verification (WR-HA-002).
 * Returns false whenever Yeu_Cau_PIN_Quan_Ly = 0 or no PIN hash is configured yet.
 */
function boHotelRequiresManagerPin(PDO $db, int $hotelId): bool
{
    if ($hotelId <= 0 || !boHotelManagerPinColumnsExist($db)) {
        return false;
    }
    try {
        $st = $db->prepare("
            SELECT Yeu_Cau_PIN_Quan_Ly, Ma_PIN_Quan_Ly_Hash
            FROM   KHACHSAN
            WHERE  Ma_Khach_San = :hid
            LIMIT  1
        ");
        $st->execute([':hid' => $hotelId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        return ((int)($row['Yeu_Cau_PIN_Quan_Ly'] ?? 0) === 1)
            && trim((string)($row['Ma_PIN_Quan_Ly_Hash'] ?? '')) !== '';
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Check if the current PHP session has verified the Manager PIN for $hotelId within TTL (default 30 min).
 */
function boIsHotelManagerPinSessionVerified(int $hotelId, int $ttlSeconds = BO_MANAGER_PIN_SESSION_TTL): bool
{
    if ($hotelId <= 0 || !isset($_SESSION) || !is_array($_SESSION)) {
        return false;
    }
    $ttl = max(60, $ttlSeconds);
    $ts = 0;
    if (isset($_SESSION['ha_pin_verified'][$hotelId])) {
        $ts = (int)$_SESSION['ha_pin_verified'][$hotelId];
    } elseif (isset($_SESSION['bo_hotel_pin_unlocked'][$hotelId])) {
        $ts = (int)$_SESSION['bo_hotel_pin_unlocked'][$hotelId];
    }
    if ($ts <= 0) {
        return false;
    }
    if ((time() - $ts) > $ttl) {
        unset($_SESSION['ha_pin_verified'][$hotelId], $_SESSION['bo_hotel_pin_unlocked'][$hotelId]);
        return false;
    }
    return true;
}

/**
 * Record session-scoped Manager PIN verification timestamp for $hotelId.
 */
function boMarkHotelManagerPinSessionVerified(int $hotelId): void
{
    if ($hotelId <= 0) {
        return;
    }
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = [];
    }
    if (!isset($_SESSION['ha_pin_verified']) || !is_array($_SESSION['ha_pin_verified'])) {
        $_SESSION['ha_pin_verified'] = [];
    }
    if (!isset($_SESSION['bo_hotel_pin_unlocked']) || !is_array($_SESSION['bo_hotel_pin_unlocked'])) {
        $_SESSION['bo_hotel_pin_unlocked'] = [];
    }
    $now = time();
    $_SESSION['ha_pin_verified'][$hotelId]       = $now;
    $_SESSION['bo_hotel_pin_unlocked'][$hotelId] = $now;
}

/**
 * Clear session-scoped Manager PIN verification state (single hotel or all hotels).
 */
function boClearHotelManagerPinSession(?int $hotelId = null): void
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return;
    }
    if ($hotelId === null) {
        unset($_SESSION['ha_pin_verified'], $_SESSION['bo_hotel_pin_unlocked']);
        return;
    }
    unset($_SESSION['ha_pin_verified'][$hotelId], $_SESSION['bo_hotel_pin_unlocked'][$hotelId]);
}

/**
 * Read non-secret Manager PIN configuration status for a hotel (never exposes hash or salt).
 */
function boGetHotelManagerPinStatus(PDO $db, int $hotelId): array
{
    $empty = [
        'hotel_id'         => $hotelId,
        'supported'        => false,
        'has_pin'          => false,
        'require_pin'      => false,
        'updated_at'       => null,
        'session_verified' => false,
        'ttl_remaining'    => 0,
    ];
    if ($hotelId <= 0 || !boHotelManagerPinColumnsExist($db)) {
        return $empty;
    }
    try {
        $st = $db->prepare("
            SELECT Ma_PIN_Quan_Ly_Hash, Yeu_Cau_PIN_Quan_Ly, Ngay_Cap_Nhat_PIN
            FROM   KHACHSAN
            WHERE  Ma_Khach_San = :hid
            LIMIT  1
        ");
        $st->execute([':hid' => $hotelId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $empty;
        }
        $hasPin     = trim((string)($row['Ma_PIN_Quan_Ly_Hash'] ?? '')) !== '';
        $requirePin = ((int)($row['Yeu_Cau_PIN_Quan_Ly'] ?? 0) === 1) && $hasPin;
        $verified   = boIsHotelManagerPinSessionVerified($hotelId);
        $ttlRem     = 0;
        if ($verified) {
            $ts = (int)($_SESSION['ha_pin_verified'][$hotelId] ?? ($_SESSION['bo_hotel_pin_unlocked'][$hotelId] ?? 0));
            $ttlRem = max(0, BO_MANAGER_PIN_SESSION_TTL - (time() - $ts));
        }
        return [
            'hotel_id'         => $hotelId,
            'supported'        => true,
            'has_pin'          => $hasPin,
            'require_pin'      => $requirePin,
            'updated_at'       => $row['Ngay_Cap_Nhat_PIN'] ?? null,
            'session_verified' => $verified,
            'ttl_remaining'    => $ttlRem,
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}

/**
 * Set, rotate, or toggle Hotel Manager PIN (WR-HA-002).
 * Uses cryptographic per-hotel random salt (bin2hex(random_bytes(16))) + PBKDF2-HMAC-SHA256 (100,000 iterations).
 */
function boSetHotelManagerPin(
    PDO $db,
    int $hotelId,
    string $pin,
    bool $requirePin,
    int $actorId,
    ?string $actorRole = null
): array {
    boEnsureManagerPinSecurityLibs();

    if (!boHotelManagerPinColumnsExist($db)) {
        return [
            'success'     => false,
            'http_status' => 503,
            'message'     => 'Cơ sở dữ liệu chưa có cột cấu hình PIN quản lý khách sạn.',
        ];
    }
    if ($hotelId <= 0 || $actorId <= 0) {
        return [
            'success'     => false,
            'http_status' => 400,
            'message'     => 'Thông tin khách sạn hoặc người thực hiện không hợp lệ.',
        ];
    }

    $resolvedRole = boResolveActorRoleForPin($db, $actorId, $actorRole);
    $perm = userCanManageHotel($db, $actorId, $resolvedRole, $hotelId);
    if (empty($perm['allowed'])) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'hotel_pin_set_denied', 'warning', $actorId, $resolvedRole, 'Unauthorized Manager PIN update attempt on hotel #' . $hotelId);
        }
        return [
            'success'     => false,
            'http_status' => (int)($perm['http_status'] ?? 403),
            'message'     => (string)($perm['message'] ?? 'Bạn không có quyền cấu hình PIN quản lý cho khách sạn này.'),
        ];
    }

    $pinClean = trim($pin);
    $existingHash = trim((string)($perm['hotel']['Ma_PIN_Quan_Ly_Hash'] ?? ''));
    $existingSalt = trim((string)($perm['hotel']['Ma_PIN_Quan_Ly_Salt'] ?? ''));

    if ($pinClean !== '') {
        if (!preg_match('/^\d{4,8}$/', $pinClean)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'message'     => 'Mã PIN quản lý phải gồm từ 4 đến 8 chữ số (0–9).',
            ];
        }
        $salt = bin2hex(random_bytes(16));
        $hash = boHashHotelManagerPin($pinClean, $salt);

        $upd = $db->prepare("
            UPDATE KHACHSAN
            SET Ma_PIN_Quan_Ly_Hash = :hash,
                Ma_PIN_Quan_Ly_Salt = :salt,
                Yeu_Cau_PIN_Quan_Ly = :req,
                Ngay_Cap_Nhat_PIN   = NOW(),
                Ngay_Cap_Nhat       = NOW()
            WHERE Ma_Khach_San = :hid
        ");
        $upd->execute([
            ':hash' => $hash,
            ':salt' => $salt,
            ':req'  => $requirePin ? 1 : 0,
            ':hid'  => $hotelId,
        ]);

        if (function_exists('boRateLimitReset')) {
            boRateLimitReset('hotel_manager_pin', $actorId . '|' . $hotelId);
        }
        if ($requirePin) {
            boMarkHotelManagerPinSessionVerified($hotelId);
        } else {
            boClearHotelManagerPinSession($hotelId);
        }
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                $db,
                'hotel_pin_updated',
                'info',
                $actorId,
                $resolvedRole,
                'Hotel #' . $hotelId . ' Manager PIN updated (require_pin=' . ($requirePin ? '1' : '0') . ', algo=pbkdf2_sha256_100k)'
            );
        }

        return [
            'success'     => true,
            'http_status' => 200,
            'hotel_id'    => $hotelId,
            'require_pin' => $requirePin,
            'pin_updated' => true,
            'message'     => $requirePin
                ? 'Đã lưu mã PIN quản lý và bật yêu cầu xác thực PIN cho khách sạn.'
                : 'Đã cập nhật mã PIN quản lý (hiện đang tắt yêu cầu xác thực PIN).',
        ];
    }

    // Empty $pinClean: toggle Yeu_Cau_PIN_Quan_Ly only
    if ($requirePin && ($existingHash === '' || $existingSalt === '')) {
        return [
            'success'     => false,
            'http_status' => 400,
            'message'     => 'Vui lòng thiết lập mã PIN quản lý mới (4–8 chữ số) trước khi bật chế độ yêu cầu PIN.',
        ];
    }

    $updToggle = $db->prepare("
        UPDATE KHACHSAN
        SET Yeu_Cau_PIN_Quan_Ly = :req,
            Ngay_Cap_Nhat_PIN   = NOW(),
            Ngay_Cap_Nhat       = NOW()
        WHERE Ma_Khach_San = :hid
    ");
    $updToggle->execute([
        ':req' => $requirePin ? 1 : 0,
        ':hid' => $hotelId,
    ]);

    if ($requirePin) {
        boMarkHotelManagerPinSessionVerified($hotelId);
    } else {
        boClearHotelManagerPinSession($hotelId);
    }

    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            'hotel_pin_toggled',
            'info',
            $actorId,
            $resolvedRole,
            'Hotel #' . $hotelId . ' Manager PIN requirement toggled to ' . ($requirePin ? 'ENABLED' : 'DISABLED')
        );
    }

    return [
        'success'     => true,
        'http_status' => 200,
        'hotel_id'    => $hotelId,
        'require_pin' => $requirePin,
        'pin_updated' => false,
        'message'     => $requirePin
            ? 'Đã bật yêu cầu xác thực PIN quản lý cho khách sạn.'
            : 'Đã tắt yêu cầu xác thực PIN quản lý cho khách sạn.',
    ];
}

/**
 * Blueprint-compatible alias wrapper for boSetHotelManagerPin().
 */
function boSaveHotelManagerPin(PDO $db, int $hotelId, int $actorId, ?string $newPin, bool $enableFlag): array
{
    return boSetHotelManagerPin($db, $hotelId, (string)($newPin ?? ''), $enableFlag, $actorId);
}

/**
 * Verify Hotel Manager PIN with rate-limiting (5 failed attempts / 15 min), hash_equals,
 * security audit logging, and 30-min session unlock (WR-HA-002).
 */
function boVerifyHotelManagerPin(
    PDO $db,
    int $hotelId,
    string $pin,
    int $actorId,
    ?string $actorRole = null
): array {
    boEnsureManagerPinSecurityLibs();

    if (!boHotelManagerPinColumnsExist($db)) {
        return [
            'success'     => false,
            'verified'    => false,
            'locked'      => false,
            'attempts'    => 0,
            'remaining'   => BO_MANAGER_PIN_MAX_ATTEMPTS,
            'retry_after' => 0,
            'http_status' => 503,
            'message'     => 'Tính năng xác thực PIN quản lý chưa sẵn sàng trên cơ sở dữ liệu.',
        ];
    }

    if ($hotelId <= 0 || $actorId <= 0) {
        return [
            'success'     => false,
            'verified'    => false,
            'locked'      => false,
            'attempts'    => 0,
            'remaining'   => BO_MANAGER_PIN_MAX_ATTEMPTS,
            'retry_after' => 0,
            'http_status' => 400,
            'message'     => 'Thông tin xác thực PIN không hợp lệ.',
        ];
    }

    $resolvedRole = boResolveActorRoleForPin($db, $actorId, $actorRole);
    $perm = userCanManageHotel($db, $actorId, $resolvedRole, $hotelId);
    if (empty($perm['allowed'])) {
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'hotel_pin_verify_denied', 'warning', $actorId, $resolvedRole, 'Unauthorized Manager PIN verification attempt on hotel #' . $hotelId);
        }
        return [
            'success'     => false,
            'verified'    => false,
            'locked'      => false,
            'attempts'    => 0,
            'remaining'   => 0,
            'retry_after' => 0,
            'http_status' => (int)($perm['http_status'] ?? 403),
            'message'     => (string)($perm['message'] ?? 'Bạn không có quyền truy cập khách sạn này.'),
        ];
    }

    $rateKey = $actorId . '|' . $hotelId;
    if (function_exists('boRateLimitCheck')) {
        $rlPre = boRateLimitCheck(
            'hotel_manager_pin',
            $rateKey,
            BO_MANAGER_PIN_MAX_ATTEMPTS,
            BO_MANAGER_PIN_LOCKOUT_WINDOW,
            false
        );
        if (empty($rlPre['allowed'])) {
            $retrySec = max(1, (int)($rlPre['retry_after'] ?? BO_MANAGER_PIN_LOCKOUT_WINDOW));
            $retryMin = max(1, (int)ceil($retrySec / 60));
            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit(
                    $db,
                    'hotel_pin_rate_limited',
                    'warning',
                    $actorId,
                    $resolvedRole,
                    'Hotel #' . $hotelId . ' Manager PIN locked out (attempts=' . (int)$rlPre['attempts'] . ', retry_after=' . $retrySec . 's)'
                );
            }
            return [
                'success'     => false,
                'verified'    => false,
                'locked'      => true,
                'attempts'    => (int)$rlPre['attempts'],
                'remaining'   => 0,
                'retry_after' => $retrySec,
                'http_status' => 429,
                'message'     => 'Bạn đã nhập sai mã PIN quá ' . BO_MANAGER_PIN_MAX_ATTEMPTS . ' lần. Tài khoản tạm khóa xác thực PIN cho khách sạn này trong khoảng ' . $retryMin . ' phút.',
            ];
        }
    }

    $storedHash = trim((string)($perm['hotel']['Ma_PIN_Quan_Ly_Hash'] ?? ''));
    $storedSalt = trim((string)($perm['hotel']['Ma_PIN_Quan_Ly_Salt'] ?? ''));
    if ($storedHash === '') {
        return [
            'success'     => false,
            'verified'    => false,
            'locked'      => false,
            'attempts'    => 0,
            'remaining'   => BO_MANAGER_PIN_MAX_ATTEMPTS,
            'retry_after' => 0,
            'http_status' => 400,
            'message'     => 'Khách sạn này chưa thiết lập mã PIN quản lý.',
        ];
    }

    $pinClean = trim($pin);
    $matched  = false;
    if ($pinClean !== '') {
        if ($storedSalt !== '' && !str_starts_with($storedHash, '$2')) {
            $computedHash = boHashHotelManagerPin($pinClean, $storedSalt);
            $matched      = hash_equals($storedHash, $computedHash);
        } elseif (str_starts_with($storedHash, '$2')) {
            $matched = password_verify($pinClean, $storedHash);
        }
    }

    if ($matched) {
        if (function_exists('boRateLimitReset')) {
            boRateLimitReset('hotel_manager_pin', $rateKey);
        }
        boMarkHotelManagerPinSessionVerified($hotelId);
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                $db,
                'hotel_pin_verified',
                'info',
                $actorId,
                $resolvedRole,
                'Hotel #' . $hotelId . ' Manager PIN verified successfully (session TTL ' . BO_MANAGER_PIN_SESSION_TTL . 's)'
            );
        }
        return [
            'success'     => true,
            'verified'    => true,
            'locked'      => false,
            'attempts'    => 0,
            'remaining'   => BO_MANAGER_PIN_MAX_ATTEMPTS,
            'retry_after' => 0,
            'ttl_seconds' => BO_MANAGER_PIN_SESSION_TTL,
            'hotel_id'    => $hotelId,
            'http_status' => 200,
            'message'     => 'Xác thực mã PIN quản lý khách sạn thành công.',
        ];
    }

    // Wrong PIN -> record failure against rate limit window
    $attempts   = 1;
    $remaining  = BO_MANAGER_PIN_MAX_ATTEMPTS - 1;
    $retryAfter = 0;
    if (function_exists('boRateLimitCheck')) {
        $rlAfter    = boRateLimitCheck(
            'hotel_manager_pin',
            $rateKey,
            BO_MANAGER_PIN_MAX_ATTEMPTS,
            BO_MANAGER_PIN_LOCKOUT_WINDOW,
            true
        );
        $attempts   = (int)($rlAfter['attempts'] ?? 1);
        $remaining  = (int)($rlAfter['remaining'] ?? 0);
        $retryAfter = ($remaining <= 0) ? BO_MANAGER_PIN_LOCKOUT_WINDOW : 0;
    }
    $isLocked = ($remaining <= 0);

    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit(
            $db,
            $isLocked ? 'hotel_pin_lockout' : 'hotel_pin_failed',
            $isLocked ? 'high' : 'warning',
            $actorId,
            $resolvedRole,
            'Hotel #' . $hotelId . ' Manager PIN verification failed (attempts=' . $attempts . '/' . BO_MANAGER_PIN_MAX_ATTEMPTS . ')'
        );
    }

    return [
        'success'     => false,
        'verified'    => false,
        'locked'      => $isLocked,
        'attempts'    => $attempts,
        'remaining'   => $remaining,
        'retry_after' => $retryAfter,
        'http_status' => $isLocked ? 429 : 401,
        'message'     => $isLocked
            ? 'Mã PIN quản lý không chính xác. Đã vượt quá ' . BO_MANAGER_PIN_MAX_ATTEMPTS . ' lần thử — tạm khóa xác thực trong 15 phút.'
            : 'Mã PIN quản lý không chính xác. Bạn còn ' . $remaining . ' lần thử trước khi tạm khóa 15 phút.',
    ];
}

/**
 * Evaluate whether the current actor must pass Manager PIN verification before accessing $hotelId.
 * Admin / Super Admin bypasses; hotels with Yeu_Cau_PIN_Quan_Ly = 0 bypass; valid 30-min session slides & passes.
 */
function boCheckHotelManagerPinGate(
    PDO $db,
    int $hotelId,
    int $userId,
    string $role,
    string $returnUrl = ''
): array {
    boEnsureManagerPinSecurityLibs();
    if ($hotelId <= 0 || in_array($role, ['admin', 'super_admin'], true)) {
        return ['required' => false, 'verified' => true, 'allowed' => true, 'redirect_url' => ''];
    }
    if (!boHotelRequiresManagerPin($db, $hotelId)) {
        return ['required' => false, 'verified' => true, 'allowed' => true, 'redirect_url' => ''];
    }
    if (boIsHotelManagerPinSessionVerified($hotelId)) {
        // Sliding TTL refresh while actively operating inside the hotel scope
        boMarkHotelManagerPinSessionVerified($hotelId);
        return ['required' => true, 'verified' => true, 'allowed' => true, 'redirect_url' => ''];
    }

    $base = defined('BASE_URL') ? BASE_URL : '/';
    $safeReturn = $base . 'admin/';
    $candidate  = trim($returnUrl);
    if ($candidate !== '' && function_exists('boIsSafeLocalRedirect') && boIsSafeLocalRedirect($candidate, true)) {
        $safeReturn = $candidate;
    }
    $verifyUrl = $base . 'admin/xac-thuc-pin.php?hotel_id=' . $hotelId . '&redirect=' . urlencode($safeReturn);

    return [
        'required'     => true,
        'verified'     => false,
        'allowed'      => false,
        'redirect_url' => $verifyUrl,
    ];
}

/**
 * Enforce Hotel Manager PIN verification on protected Hotel Admin routes (WR-HA-002).
 * Redirects to admin/xac-thuc-pin.php (or emits HTTP 423 JSON for AJAX requests) if PIN is required and not unlocked.
 */
function boRequireHotelManagerPinOrRedirect(PDO $db, int $hotelId, string $returnUrl = ''): void
{
    $uid  = function_exists('currentUserId') ? currentUserId() : 0;
    $role = function_exists('currentUserRole') ? currentUserRole() : '';
    $gate = boCheckHotelManagerPinGate($db, $hotelId, $uid, $role, $returnUrl);
    if (!empty($gate['allowed'])) {
        return;
    }
    if (function_exists('isApiOrJsonRequest') && isApiOrJsonRequest()) {
        if (!headers_sent()) {
            http_response_code(423);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'           => false,
            'success'      => false,
            'pin_required' => true,
            'hotel_id'     => $hotelId,
            'redirect_url' => $gate['redirect_url'],
            'message'      => 'Vui lòng xác thực mã PIN quản lý khách sạn trước khi tiếp tục.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!headers_sent()) {
        header('Location: ' . $gate['redirect_url']);
    }
    exit;
}

// ============================================================================
// [BC176 Section XXI & XXIII] MULTI-BED STRUCTURED CONFIG + 13-STEP SELLABILITY
// ============================================================================

/**
 * Danh mục 17 hạng phòng chuẩn khớp ENUM `LOAI_PHONG.Hang_Phong_Chuan`.
 */
function boGetCanonicalRoomCategories(): array
{
    return [
        'Standard'        => 'Standard (Tiêu chuẩn)',
        'Superior'        => 'Superior (Cao cấp tiêu chuẩn)',
        'Deluxe'          => 'Deluxe (Hạng sang)',
        'Executive'       => 'Executive (Thương gia)',
        'Suite'           => 'Suite (Phòng Suite riêng khách)',
        'Single'          => 'Single (Phòng đơn)',
        'Double'          => 'Double (Phòng đôi 1 giường)',
        'Twin'            => 'Twin (Phòng 2 giường đơn)',
        'Triple'          => 'Triple (Phòng 3 khách)',
        'Quadruple'       => 'Quadruple (Phòng 4 khách)',
        'Family Room'     => 'Family Room (Phòng gia đình)',
        'Family Suite'    => 'Family Suite (Suite gia đình)',
        'Connecting Room' => 'Connecting Room (Phòng thông nhau)',
        'Studio'          => 'Studio (Phòng Studio)',
        'Apartment'       => 'Apartment (Căn hộ dịch vụ)',
        'Bungalow'        => 'Bungalow (Nhà gỗ / Bungalow)',
        'Villa'           => 'Villa (Biệt thự)',
    ];
}

/**
 * Lấy 7 loại giường chuẩn từ `loai_giuong_chuan` (fallback an toàn nếu bảng chưa sẵn).
 */
function boGetCanonicalBedTypes(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $rows = $db->query("
            SELECT Ma_Loai_Giuong, Ma_Code, Ten_Tieng_Viet, Ten_Tieng_Anh,
                   Goi_Y_Suc_Chua_Nguoi AS Suc_Chua_Mac_Dinh, La_Giuong_Phu, Thu_Tu_Hien_Thi
            FROM loai_giuong_chuan
            ORDER BY Thu_Tu_Hien_Thi ASC, Ma_Loai_Giuong ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rows)) {
            $cache = $rows;
            return $cache;
        }
    } catch (Throwable $e) {
    }
    $cache = [
        ['Ma_Loai_Giuong' => 1, 'Ma_Code' => 'single',    'Ten_Tieng_Viet' => 'Giường đơn',   'Ten_Tieng_Anh' => 'Single Bed', 'Suc_Chua_Mac_Dinh' => 1, 'La_Giuong_Phu' => 0, 'Thu_Tu_Hien_Thi' => 1],
        ['Ma_Loai_Giuong' => 2, 'Ma_Code' => 'double',    'Ten_Tieng_Viet' => 'Giường đôi',   'Ten_Tieng_Anh' => 'Double Bed', 'Suc_Chua_Mac_Dinh' => 2, 'La_Giuong_Phu' => 0, 'Thu_Tu_Hien_Thi' => 2],
        ['Ma_Loai_Giuong' => 3, 'Ma_Code' => 'queen',     'Ten_Tieng_Viet' => 'Giường Queen', 'Ten_Tieng_Anh' => 'Queen Bed',  'Suc_Chua_Mac_Dinh' => 2, 'La_Giuong_Phu' => 0, 'Thu_Tu_Hien_Thi' => 3],
        ['Ma_Loai_Giuong' => 4, 'Ma_Code' => 'king',      'Ten_Tieng_Viet' => 'Giường King',  'Ten_Tieng_Anh' => 'King Bed',   'Suc_Chua_Mac_Dinh' => 2, 'La_Giuong_Phu' => 0, 'Thu_Tu_Hien_Thi' => 4],
        ['Ma_Loai_Giuong' => 5, 'Ma_Code' => 'bunk',      'Ten_Tieng_Viet' => 'Giường tầng',  'Ten_Tieng_Anh' => 'Bunk Bed',   'Suc_Chua_Mac_Dinh' => 2, 'La_Giuong_Phu' => 0, 'Thu_Tu_Hien_Thi' => 5],
        ['Ma_Loai_Giuong' => 6, 'Ma_Code' => 'sofa_bed',  'Ten_Tieng_Viet' => 'Sofa giường',  'Ten_Tieng_Anh' => 'Sofa Bed',   'Suc_Chua_Mac_Dinh' => 1, 'La_Giuong_Phu' => 0, 'Thu_Tu_Hien_Thi' => 6],
        ['Ma_Loai_Giuong' => 7, 'Ma_Code' => 'extra_bed', 'Ten_Tieng_Viet' => 'Giường phụ',   'Ten_Tieng_Anh' => 'Extra Bed',  'Suc_Chua_Mac_Dinh' => 1, 'La_Giuong_Phu' => 1, 'Thu_Tu_Hien_Thi' => 7],
    ];
    return $cache;
}

/**
 * Tải hàng loạt cấu hình giường cấu trúc (`loai_phong_giuong` + `loai_giuong_chuan`) cho nhiều `Ma_Loai_Phong`.
 */
function boGetRoomTypeBedConfigs(PDO $db, array $roomTypeIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $roomTypeIds), static fn($v) => $v > 0)));
    if (empty($ids)) {
        return [];
    }
    $map = [];
    foreach ($ids as $id) {
        $map[$id] = [];
    }
    try {
        $in   = implode(',', $ids);
        $rows = $db->query("
            SELECT lpg.Ma_Cau_Hinh_Giuong, lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh,
                   lpg.Ma_Loai_Giuong, lpg.So_Luong_Giuong, lpg.Vi_Tri_Phong_Ngu, lpg.Ghi_Chu,
                   lgc.Ma_Code, lgc.Ten_Tieng_Viet, lgc.Ten_Tieng_Anh,
                   lgc.Goi_Y_Suc_Chua_Nguoi AS Suc_Chua_Mac_Dinh, lgc.La_Giuong_Phu
            FROM loai_phong_giuong lpg
            JOIN loai_giuong_chuan lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
            WHERE lpg.Ma_Loai_Phong IN ({$in})
            ORDER BY lpg.Ma_Loai_Phong ASC, lpg.Nhom_Cau_Hinh ASC, lgc.Thu_Tu_Hien_Thi ASC, lpg.Ma_Cau_Hinh_Giuong ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $map[(int)$r['Ma_Loai_Phong']][] = $r;
        }
    } catch (Throwable $e) {
    }
    return $map;
}

/**
 * Tạo chuỗi tiếng Việt tóm tắt cấu hình giường cho thẻ khách hàng & cột `LOAI_PHONG.Loai_Giuong`.
 * Hỗ trợ nhóm lựa chọn linh hoạt (`Nhom_Cau_Hinh` 1 vs 2 -> nối bằng " hoặc ") và khu vực phòng ngủ.
 */
if (!function_exists('boFormatBedConfigRowsVi')) {
function boFormatBedConfigRowsVi(array $bedRows): string
{
    if (empty($bedRows)) {
        return '';
    }
    $byGroup = [];
    foreach ($bedRows as $b) {
        $qty = (int)($b['So_Luong_Giuong'] ?? 0);
        if ($qty <= 0) {
            continue;
        }
        $grp   = max(1, (int)($b['Nhom_Cau_Hinh'] ?? 1));
        $name  = trim((string)($b['Ten_Tieng_Viet'] ?? 'giường'));
        // Lowercase initial "Giường" -> "giường" (giữ nguyên "Sofa giường")
        if (mb_strpos($name, 'Giường', 0, 'UTF-8') === 0) {
            $name = 'giường' . mb_substr($name, 6, null, 'UTF-8');
        }
        $zone  = trim((string)($b['Vi_Tri_Phong_Ngu'] ?? ''));
        $label = $qty . ' ' . $name . ($zone !== '' ? (' (' . $zone . ')') : '');
        $byGroup[$grp][] = $label;
    }
    if (empty($byGroup)) {
        return '';
    }
    ksort($byGroup);
    $groupParts = [];
    foreach ($byGroup as $items) {
        $groupParts[] = implode(' + ', $items);
    }
    return mb_substr(implode(' hoặc ', $groupParts), 0, 150, 'UTF-8');
}
}

/**
 * Đồng bộ bảng `loai_phong_giuong` cho 1 `Ma_Loai_Phong` từ danh sách cấu hình giường đã kiểm định.
 */
function boSyncRoomTypeBedConfigs(PDO $db, int $roomTypeId, array $validatedBeds): void
{
    if ($roomTypeId <= 0 || empty($validatedBeds)) {
        return;
    }
    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $db->prepare('DELETE FROM loai_phong_giuong WHERE Ma_Loai_Phong = :rid')->execute([':rid' => $roomTypeId]);
        $ins = $db->prepare("
            INSERT INTO loai_phong_giuong (
                Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu
            ) VALUES (:rid, :grp, :btid, :qty, :zone, :note)
        ");
        foreach ($validatedBeds as $b) {
            $ins->execute([
                ':rid'  => $roomTypeId,
                ':grp'  => (int)$b['Nhom_Cau_Hinh'],
                ':btid' => (int)$b['Ma_Loai_Giuong'],
                ':qty'  => (int)$b['So_Luong_Giuong'],
                ':zone' => (string)($b['Vi_Tri_Phong_Ngu'] ?? ''),
                ':note' => ($b['Ghi_Chu'] ?? null) !== '' ? $b['Ghi_Chu'] : null,
            ]);
        }
        if ($startedTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[BookingOne][BC176] boSyncRoomTypeBedConfigs failed: ' . $e->getMessage());
    }
}

/**
 * Đồng bộ tiện nghi phòng (`LOAI_PHONG_TIENNGHI`) từ danh sách `Ma_Tien_Nghi` hợp lệ.
 */
function boSyncRoomTypeAmenities(PDO $db, int $roomTypeId, array $amenityIds): void
{
    if ($roomTypeId <= 0) {
        return;
    }
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $amenityIds), static fn($v) => $v > 0)));
    try {
        $validIds = [];
        if (!empty($cleanIds)) {
            $in = implode(',', $cleanIds);
            $validIds = array_map('intval', $db->query("SELECT Ma_Tien_Nghi FROM TIENNGHI WHERE Trang_Thai = 'active' AND Ma_Tien_Nghi IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
        }
        $db->prepare('DELETE FROM LOAI_PHONG_TIENNGHI WHERE Ma_Loai_Phong = :rid')->execute([':rid' => $roomTypeId]);
        if (!empty($validIds)) {
            $ins = $db->prepare('INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (:rid, :tid)');
            foreach ($validIds as $tid) {
                $ins->execute([':rid' => $roomTypeId, ':tid' => $tid]);
            }
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][BC176] boSyncRoomTypeAmenities failed: ' . $e->getMessage());
    }
}

/**
 * [BC176] Kiểm tra bảo vệ các đơn đặt phòng tương lai đã xác nhận/chờ xác nhận/đã nhận phòng
 * khi Hotel Admin hạ sức chứa hoặc giảm số lượng phòng vật lý.
 * TUYỆT ĐỐI CHỈ ĐỌC — không bao giờ chỉnh sửa bản ghi DATPHONG / DATPHONG_PHONG.
 */
function boCheckRoomTypeConfirmedFutureBookingConflict(
    PDO $db,
    int $roomTypeId,
    ?int $newMaxAdults,
    ?int $newMaxChildren,
    ?int $newTotalCapacity,
    ?int $newPhysicalQty = null
): array {
    $res = [
        'has_active_future_bookings' => false,
        'active_bookings_count'      => 0,
        'conflicting_booking_count'  => 0,
        'blocking'                   => false,
        'conflicts'                  => [],
        'message'                    => '',
    ];
    if ($roomTypeId <= 0) {
        return $res;
    }
    try {
        $st = $db->prepare("
            SELECT dp.Ma_Dat_Phong,
                   dp.Ma_Don_Dat_Phong,
                   dp.Trang_Thai_Dat_Phong,
                   dp.Trang_Thai_Thanh_Toan,
                   dp.Ngay_Nhan_Phong,
                   dp.Ngay_Tra_Phong,
                   COALESCE(dpp.So_Nguoi_Lon, 1) AS So_Nguoi_Lon,
                   COALESCE(dpp.So_Tre_Em, 0) AS So_Tre_Em,
                   GREATEST(1, COALESCE(dpp.So_Luong_Phong, 1)) AS Line_Rooms
            FROM DATPHONG_PHONG dpp
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dpp.Ma_Dat_Phong
            WHERE dpp.Ma_Loai_Phong = :rid
              AND (
                  dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong')
                  OR (
                      dp.Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')
                      AND dp.Trang_Thai_Thanh_Toan IN ('dat_coc', 'da_thanh_toan')
                  )
              )
              AND dp.Ngay_Tra_Phong > CURDATE()
            ORDER BY dp.Ngay_Nhan_Phong ASC, dp.Ma_Dat_Phong ASC
        ");
        $st->execute([':rid' => $roomTypeId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return $res;
        }
        $res['has_active_future_bookings'] = true;
        $res['active_bookings_count']      = count($rows);

        $conflicts = [];
        foreach ($rows as $b) {
            $code        = trim((string)($b['Ma_Don_Dat_Phong'] ?? '')) !== ''
                ? (string)$b['Ma_Don_Dat_Phong']
                : ('#' . (int)$b['Ma_Dat_Phong']);
            $lineRooms   = max(1, (int)($b['Line_Rooms'] ?? 1));
            $adultsPerRm = (int)ceil(max(1, (int)$b['So_Nguoi_Lon']) / $lineRooms);
            $childPerRm  = (int)ceil(max(0, (int)$b['So_Tre_Em']) / $lineRooms);
            $totalPerRm  = (int)ceil((max(1, (int)$b['So_Nguoi_Lon']) + max(0, (int)$b['So_Tre_Em'])) / $lineRooms);

            $reasons = [];
            if ($newMaxAdults === null) {
                $reasons[] = 'không được xóa trống sức chứa người lớn khi đang có đơn tương lai hiệu lực';
            } elseif ($newMaxAdults < $adultsPerRm) {
                $reasons[] = "người lớn/phòng yêu cầu {$adultsPerRm} > mới {$newMaxAdults}";
            }
            if ($newMaxChildren !== null && $childPerRm > $newMaxChildren) {
                $reasons[] = "trẻ em/phòng yêu cầu {$childPerRm} > mới {$newMaxChildren}";
            }
            if ($newTotalCapacity === null) {
                $reasons[] = 'không được xóa trống tổng sức chứa khi đang có đơn tương lai hiệu lực';
            } elseif ($newTotalCapacity < $totalPerRm) {
                $reasons[] = "tổng khách/phòng yêu cầu {$totalPerRm} > mới {$newTotalCapacity}";
            }
            if ($newPhysicalQty !== null && $newPhysicalQty < $lineRooms) {
                $reasons[] = "số phòng đã đặt {$lineRooms} > số phòng vật lý mới {$newPhysicalQty}";
            }
            if (!empty($reasons)) {
                $conflicts[] = $code . ' (' . $b['Ngay_Nhan_Phong'] . ' → ' . $b['Ngay_Tra_Phong'] . ': ' . implode('; ', $reasons) . ')';
            }
        }
        if (!empty($conflicts)) {
            $res['blocking']                  = true;
            $res['conflicting_booking_count'] = count($conflicts);
            $res['conflicts']                 = $conflicts;
            $res['message']                   = 'Từ chối giảm sức chứa / số phòng vật lý (HTTP 409) để bảo vệ ' . count($conflicts)
                . ' đơn đặt phòng tương lai đang hiệu lực: ' . implode(' | ', array_slice($conflicts, 0, 3))
                . '. Các đơn đã xác nhận tuyệt đối không bị sửa đổi.';
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][BC176] boCheckRoomTypeConfirmedFutureBookingConflict failed for roomTypeId=' . $roomTypeId . ': ' . $e->getMessage());
        $res['error']    = true;
        $res['blocking'] = true;
        $res['message']  = 'Không thể kiểm tra danh sách đơn đặt phòng tương lai đang hiệu lực để bảo vệ đơn đã xác nhận (lỗi truy vấn bảo vệ). Vui lòng thử lại sau.';
    }
    return $res;
}

/**
 * [BC178 Governance v2.4] Metadata 18 nhóm ảnh chụp thật trong thư viện phòng dùng chung (`assets/images/room_library/` — 74 ảnh thật).
 * Tách bạch 100% `bunk_bed`, `sofa_bed`, `extra_bed`, `family_suite` (0 trộn lẫn giường tầng vào extra_bed).
 * Phục vụ phân nhóm `<optgroup>` & kiểm tra tương thích cấu hình giường trực tiếp trên màn hình Quản lý Loại phòng.
 */
function boGetSharedRoomLibraryCategoryMeta(): array
{
    return [
        'single_room' => [
            'order'      => 1,
            'label'      => 'Phòng Đơn (1 giường đơn)',
            'bed_hint'   => 'Phù hợp cấu hình 1 giường đơn (Single)',
            'bed_codes'  => ['SINGLE'],
        ],
        'double_room' => [
            'order'      => 2,
            'label'      => 'Phòng Đôi Tiêu Chuẩn (1 giường đôi)',
            'bed_hint'   => 'Phù hợp cấu hình 1 giường đôi (Double / Queen)',
            'bed_codes'  => ['DOUBLE', 'QUEEN', 'KING'],
        ],
        'twin_room' => [
            'order'      => 3,
            'label'      => 'Phòng 2 Giường Đơn (Twin)',
            'bed_hint'   => 'Phù hợp cấu hình 2 giường đơn tách biệt (Twin)',
            'bed_codes'  => ['SINGLE'],
        ],
        'triple_room' => [
            'order'      => 4,
            'label'      => 'Phòng Ba Người (Triple)',
            'bed_hint'   => 'Phù hợp 1 giường đôi + 1 giường đơn hoặc 3 giường đơn',
            'bed_codes'  => ['SINGLE', 'DOUBLE', 'QUEEN', 'KING'],
        ],
        'quadruple_room' => [
            'order'      => 5,
            'label'      => 'Phòng Bốn Người (2 Giường Đôi)',
            'bed_hint'   => 'Phù hợp 2 giường đôi lớn hoặc 4 khách',
            'bed_codes'  => ['DOUBLE', 'QUEEN', 'KING', 'SINGLE'],
        ],
        'family_room' => [
            'order'      => 6,
            'label'      => 'Phòng Gia Đình (Family Room)',
            'bed_hint'   => 'Phù hợp phòng gia đình nhiều giường / 2 giường lớn',
            'bed_codes'  => ['DOUBLE', 'QUEEN', 'KING', 'SINGLE', 'BUNK'],
        ],
        'family_suite' => [
            'order'      => 7,
            'label'      => 'Family Suite (Phòng Khách & Đa Khu Ngủ)',
            'bed_hint'   => 'Phù hợp Suite gia đình có phòng khách hoặc nhiều phòng ngủ',
            'bed_codes'  => ['KING', 'QUEEN', 'DOUBLE', 'SINGLE', 'SOFA_BED'],
        ],
        'deluxe_room' => [
            'order'      => 8,
            'label'      => 'Phòng Deluxe Cao Cấp',
            'bed_hint'   => 'Phù hợp phòng Deluxe giường đôi / King / Queen',
            'bed_codes'  => ['KING', 'QUEEN', 'DOUBLE', 'SINGLE'],
        ],
        'king_room' => [
            'order'      => 9,
            'label'      => 'Phòng Giường King (2.0m)',
            'bed_hint'   => 'Phù hợp cấu hình giường King cỡ lớn',
            'bed_codes'  => ['KING'],
        ],
        'queen_room' => [
            'order'      => 10,
            'label'      => 'Phòng Giường Queen (1.8m)',
            'bed_hint'   => 'Phù hợp cấu hình giường Queen cỡ lớn',
            'bed_codes'  => ['QUEEN', 'DOUBLE'],
        ],
        'connecting_room' => [
            'order'      => 11,
            'label'      => 'Phòng Thông Nhau (Connecting Room)',
            'bed_hint'   => 'Phù hợp 2 phòng ngủ liền kề có cửa thông nhau',
            'bed_codes'  => ['KING', 'QUEEN', 'DOUBLE', 'SINGLE'],
        ],
        'apartment' => [
            'order'      => 12,
            'label'      => 'Căn Hộ Dịch Vụ (Apartment / Studio)',
            'bed_hint'   => 'Phù hợp căn hộ có phòng khách & bếp riêng',
            'bed_codes'  => ['KING', 'QUEEN', 'DOUBLE', 'SINGLE', 'SOFA_BED'],
        ],
        'villa' => [
            'order'      => 13,
            'label'      => 'Biệt Thự Nghỉ Dưỡng (Villa)',
            'bed_hint'   => 'Phù hợp biệt thự nghỉ dưỡng / hồ bơi riêng',
            'bed_codes'  => ['KING', 'QUEEN', 'DOUBLE', 'SINGLE', 'SOFA_BED'],
        ],
        'bungalow' => [
            'order'      => 14,
            'label'      => 'Bungalow Sân Vườn / Ven Biển',
            'bed_hint'   => 'Phù hợp Bungalow sân vườn / ven biển',
            'bed_codes'  => ['KING', 'QUEEN', 'DOUBLE', 'SINGLE'],
        ],
        'bunk_bed' => [
            'order'      => 15,
            'label'      => 'Phòng Giường Tầng (Bunk Bed)',
            'bed_hint'   => 'Phù hợp phòng giường tầng (Bunk Bed / Dorm / phòng gia đình có giường tầng)',
            'bed_codes'  => ['BUNK'],
        ],
        'sofa_bed' => [
            'order'      => 16,
            'label'      => 'Phòng Giường Sofa (Sofa Bed)',
            'bed_hint'   => 'Phù hợp phòng hoặc Suite có giường sofa (Sofa Bed)',
            'bed_codes'  => ['SOFA_BED'],
        ],
        'extra_bed' => [
            'order'      => 17,
            'label'      => 'Giường Phụ Kê Thêm (Extra Bed / Rollaway)',
            'bed_hint'   => 'Phù hợp phòng có hỗ trợ kê thêm giường phụ (Extra Bed)',
            'bed_codes'  => ['EXTRA_BED'],
        ],
        'bathroom_standard' => [
            'order'      => 18,
            'label'      => 'Phòng Tắm Riêng Tiêu Chuẩn (Ảnh phụ)',
            'bed_hint'   => 'Ảnh phòng tắm dùng làm ảnh phụ minh họa (khuyến nghị đặt ảnh giường làm ảnh chính)',
            'bed_codes'  => ['*'],
        ],
    ];
}

/**
 * [BC178 Governance v2.4] Tự động phát hiện toàn bộ 74 ảnh chụp thật trong `assets/images/room_library/`
 * chia theo 18 nhóm hạng phòng/giường chuẩn, kèm nguồn tác giả, giấy phép & chứng cứ Camera EXIF.
 * Mọi tệp đều mang `Phan_Loai_Phap_Y = 'REAL_GENERIC_ROOM_PHOTO'`, `thu_vien_dung_chung_hop_le`, `commercial_verified = 0`.
 */
function boGetSharedRoomLibraryCatalog(PDO $db): array
{
    $rootDir  = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
    $libDir   = $rootDir . '/assets/images/room_library';
    $catMeta  = boGetSharedRoomLibraryCategoryMeta();

    $govMetaByPath = [];
    try {
        $rows = $db->query("
            SELECT Duong_Dan_Anh, Vai_Tro_Anh, Phan_Loai_Phap_Y, Nhom_Phong_Thu_Vien,
                   Chieu_Rong, Chieu_Cao, Trang_Thai_Trung_Lap,
                   Tac_Gia_Anh, Giay_Phep, Url_Trang_Nguon, Bang_Chung_Camera_Exif
            FROM QUAN_TRI_BAN_QUYEN_ANH
            WHERE Duong_Dan_Anh LIKE 'assets/images/room_library/%'
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $govMetaByPath[ltrim((string)$r['Duong_Dan_Anh'], '/')] = $r;
        }
    } catch (Throwable $e) {
    }

    $items = [];
    if (is_dir($libDir)) {
        $files = @scandir($libDir) ?: [];
        sort($files);
        foreach ($files as $fn) {
            if ($fn === '.' || $fn === '..' || !preg_match('/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$/i', $fn)) {
                continue;
            }
            $rel  = 'assets/images/room_library/' . $fn;
            $gm   = $govMetaByPath[$rel] ?? [];
            $stem = pathinfo($fn, PATHINFO_FILENAME);

            $variantNo = 1;
            $derivedGroup = $stem;
            if (preg_match('/^(.+?)_(\d+)$/', $stem, $m)) {
                $derivedGroup = $m[1];
                $variantNo    = max(1, (int)$m[2]);
            }
            $groupKey = trim((string)($gm['Nhom_Phong_Thu_Vien'] ?? ''));
            if ($groupKey === '' || !isset($catMeta[$groupKey])) {
                $groupKey = isset($catMeta[$derivedGroup]) ? $derivedGroup : $derivedGroup;
            }
            $gMeta = $catMeta[$groupKey] ?? [
                'order'     => 99,
                'label'     => ucwords(str_replace('_', ' ', $groupKey)),
                'bed_hint'  => 'Ảnh chụp thật minh họa loại phòng',
                'bed_codes' => ['*'],
            ];

            $variantTag = $variantNo === 1 ? 'Ảnh chính #1' : ('Biến thể #' . $variantNo);
            $items[] = [
                'filename'        => $fn,
                'path'            => $rel,
                'url'             => (defined('BASE_URL') ? BASE_URL : '/') . $rel,
                'label'           => $gMeta['label'] . ' — ' . $variantTag,
                'category_tag'    => $groupKey,
                'group_key'       => $groupKey,
                'group_label'     => $gMeta['label'],
                'group_order'     => (int)$gMeta['order'],
                'variant_no'      => $variantNo,
                'bed_hint'        => (string)$gMeta['bed_hint'],
                'bed_codes'       => (array)$gMeta['bed_codes'],
                'vai_tro_anh'     => (string)($gm['Vai_Tro_Anh'] ?? 'shared_room_illustration'),
                'forensic_class'  => (string)($gm['Phan_Loai_Phap_Y'] ?? 'REAL_GENERIC_ROOM_PHOTO'),
                'author'          => trim((string)($gm['Tac_Gia_Anh'] ?? '')),
                'license'         => trim((string)($gm['Giay_Phep'] ?? '')),
                'source_url'      => trim((string)($gm['Url_Trang_Nguon'] ?? '')),
                'camera_exif'     => trim((string)($gm['Bang_Chung_Camera_Exif'] ?? '')),
                'width'           => (int)($gm['Chieu_Rong'] ?? 1200),
                'height'          => (int)($gm['Chieu_Cao'] ?? 900),
                'dup_status'      => (string)($gm['Trang_Thai_Trung_Lap'] ?? 'thu_vien_dung_chung_hop_le'),
            ];
        }
    }

    usort($items, static function (array $a, array $b): int {
        if ($a['group_order'] !== $b['group_order']) {
            return $a['group_order'] <=> $b['group_order'];
        }
        if ($a['variant_no'] !== $b['variant_no']) {
            return $a['variant_no'] <=> $b['variant_no'];
        }
        return strcmp($a['filename'], $b['filename']);
    });

    return $items;
}

/**
 * [BC178] Nhóm danh mục 74 ảnh thật thư viện phòng thành 18 nhóm `<optgroup>` theo thứ tự chuẩn.
 */
function boGroupSharedRoomLibraryCatalog(array $items): array
{
    $grouped = [];
    foreach ($items as $it) {
        $gk = (string)($it['group_key'] ?? $it['category_tag'] ?? 'other');
        if (!isset($grouped[$gk])) {
            $grouped[$gk] = [
                'group_key'   => $gk,
                'group_label' => (string)($it['group_label'] ?? $gk),
                'bed_hint'    => (string)($it['bed_hint'] ?? ''),
                'items'       => [],
            ];
        }
        $grouped[$gk]['items'][] = $it;
    }
    return $grouped;
}

/**
 * [BC177 Governance v2.3] Gắn ảnh chụp thật minh họa từ thư viện dùng chung (`assets/images/room_library/`) cho một hạng phòng.
 * Luôn giữ `Xac_Nhan_Quyen_Hinh_Anh = 0` và `commercial_verified = 0` (khóa GUARD 1E HTTP 422).
 */
function boAttachRoomLibraryImage(
    PDO $db,
    int $userId,
    string $role,
    int $hotelId,
    int $roomTypeId,
    string $libraryPath,
    bool $setPrimary = true
): array {
    $perm = userCanManageHotel($db, $userId, $role, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => (int)($perm['http_status'] ?? 403), 'message' => (string)$perm['message']];
    }
    $stOwn = $db->prepare('SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
    $stOwn->execute([':rid' => $roomTypeId, ':hid' => $hotelId]);
    if (!$stOwn->fetchColumn()) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng thuộc khách sạn này.'];
    }
    $relClean = ltrim(str_replace('\\', '/', trim($libraryPath)), '/');
    $rootDir  = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__);
    if (!preg_match('#^assets/images/room_library/[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$#', $relClean) || !is_file($rootDir . '/' . $relClean)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Đường dẫn ảnh thư viện minh họa không hợp lệ.'];
    }
    try {
        $startedTx = false;
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        if ($setPrimary) {
            $db->prepare('UPDATE ANH_LOAI_PHONG SET La_Anh_Chinh = 0 WHERE Ma_Loai_Phong = :rid')->execute([':rid' => $roomTypeId]);
        }
        $stEx = $db->prepare('SELECT Ma_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Duong_Dan_Anh = :p LIMIT 1');
        $stEx->execute([':rid' => $roomTypeId, ':p' => $relClean]);
        $exId = (int)$stEx->fetchColumn();
        $caption = 'Ảnh chụp thực tế minh họa loại phòng từ thư viện dùng chung BookingOne (REAL_GENERIC_ROOM_PHOTO · không phải ảnh chụp trực tiếp phòng đối tác · commercial_verified = 0).';
        if ($exId > 0) {
            if ($setPrimary) {
                $db->prepare('UPDATE ANH_LOAI_PHONG SET La_Anh_Chinh = 1, Mo_Ta = :m WHERE Ma_Anh = :aid')->execute([':m' => $caption, ':aid' => $exId]);
            }
        } else {
            $db->prepare('INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, Mo_Ta, La_Anh_Chinh, Thu_Tu_Hien_Thi) VALUES (:rid, :p, :m, :prim, 0)')
               ->execute([':rid' => $roomTypeId, ':p' => $relClean, ':m' => $caption, ':prim' => $setPrimary ? 1 : 0]);
        }
        // Bảo đảm Xac_Nhan_Quyen_Hinh_Anh luôn = 0 khi gắn ảnh thư viện dùng chung
        $db->prepare('UPDATE LOAI_PHONG SET Xac_Nhan_Quyen_Hinh_Anh = 0 WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid')
           ->execute([':rid' => $roomTypeId, ':hid' => $hotelId]);
        if ($startedTx) {
            $db->commit();
        }
        if (function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'message'     => 'Đã gắn ảnh chụp thật thư viện phòng (' . basename($relClean) . ') cho loại phòng #' . $roomTypeId . ' (REAL_GENERIC_ROOM_PHOTO · chưa xác thực thương mại).',
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể gắn ảnh thư viện minh họa lúc này.'];
    }
}

/**
 * [BC176 Section XXIII] Bộ đánh giá Checklist 13 bước sẵn sàng mở bán đối tác (`boEvaluateHotelSellabilityChecklist`).
 *
 * Nguyên tắc bắt buộc:
 * - TUYỆT ĐỐI CHỈ ĐỌC — KHÔNG BAO GIỜ tự động mở bán bất kỳ khách sạn nào (`can_auto_open = false`).
 * - Tách bạch Hard Blockers (chặn cứng mở bán) vs Recommended Warnings (cảnh báo khuyến nghị).
 * - Gắn nhãn minh bạch `#1..#4` là `Vận hành nội bộ` (`is_internal_operational = true`).
 * - Lọc / loại trừ 46 khách sạn mẫu ẩn (`An_Danh_Muc_Chinh = 1` -> `HIDDEN_DEMO_EXCLUDED`).
 * - Phân tách thẩm quyền: Hotel Admin hoàn thiện Bước 1–11; Admin Tổng thẩm định & mở bán Bước 12–13.
 */
function boEvaluateHotelSellabilityChecklist(PDO $conn, int $hotelId): array
{
    $baseUrl = defined('BASE_URL') ? BASE_URL : '/';
    if ($hotelId <= 0) {
        return [
            'found'                 => false,
            'hotel_id'              => $hotelId,
            'overall_code'          => 'NOT_FOUND',
            'overall_label'         => 'Không tìm thấy khách sạn',
            'overall_badge_cls'     => 'ha-badge--red',
            'is_hidden_demo'        => false,
            'is_internal_operational' => false,
            'internal_tag'          => '',
            'can_auto_open'         => false,
            'can_submit_for_approval' => false,
            'can_admin_open_sales'  => false,
            'total_steps'           => 13,
            'passed_count'          => 0,
            'hard_blocker_count'    => 1,
            'warning_count'         => 0,
            'hard_blockers'         => [],
            'warnings'              => [],
            'steps'                 => [],
        ];
    }

    $stH = $conn->prepare("
        SELECT k.*, tt.Ten_Tinh_Thanh, d.Ten_Doi_Tac, d.Trang_Thai AS DoiTac_Trang_Thai
        FROM KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE k.Ma_Khach_San = :hid
        LIMIT 1
    ");
    $stH->execute([':hid' => $hotelId]);
    $hotel = $stH->fetch(PDO::FETCH_ASSOC);
    if (!$hotel) {
        return [
            'found'                 => false,
            'hotel_id'              => $hotelId,
            'overall_code'          => 'NOT_FOUND',
            'overall_label'         => 'Không tìm thấy khách sạn #' . $hotelId,
            'overall_badge_cls'     => 'ha-badge--red',
            'is_hidden_demo'        => false,
            'is_internal_operational' => false,
            'internal_tag'          => '',
            'can_auto_open'         => false,
            'can_submit_for_approval' => false,
            'can_admin_open_sales'  => false,
            'total_steps'           => 13,
            'passed_count'          => 0,
            'hard_blocker_count'    => 1,
            'warning_count'         => 0,
            'hard_blockers'         => [],
            'warnings'              => [],
            'steps'                 => [],
        ];
    }

    $isHiddenDemo = ((int)($hotel['An_Danh_Muc_Chinh'] ?? 0) === 1);
    $status       = (string)($hotel['Trang_Thai'] ?? 'reference');
    $isInternalOp = (!$isHiddenDemo && $status === 'active' && ($hotelId <= 4 || stripos((string)($hotel['Nguon_Du_Lieu'] ?? ''), 'internal') !== false));
    $provenance   = [
        'nguon_du_lieu'       => (string)($hotel['Nguon_Du_Lieu'] ?? ''),
        'khu_vuc_du_lich'     => (string)($hotel['Khu_Vuc_Du_Lich'] ?? ''),
        'osm_id'              => (string)($hotel['Osm_Id'] ?? ''),
        'wikidata_qid'        => (string)($hotel['Wikidata_Qid'] ?? ''),
        'ngay_xac_minh_ho_so' => $hotel['Ngay_Xac_Minh_Ho_So'] ?? null,
    ];

    if ($isHiddenDemo) {
        return [
            'found'                   => true,
            'hotel_id'                => $hotelId,
            'hotel_name'              => (string)$hotel['Ten_Khach_San'],
            'hotel_status'            => $status,
            'overall_code'            => 'HIDDEN_DEMO_EXCLUDED',
            'overall_label'           => 'Hồ sơ mẫu đã cách ly (không thuộc danh mục công khai)',
            'overall_badge_cls'       => 'ha-badge--slate',
            'is_hidden_demo'          => true,
            'is_internal_operational' => false,
            'internal_tag'            => '',
            'can_auto_open'           => false,
            'can_submit_for_approval' => false,
            'can_admin_open_sales'    => false,
            'total_steps'             => 13,
            'passed_count'            => 0,
            'hard_blocker_count'      => 1,
            'warning_count'           => 0,
            'hotel_admin_steps_done'  => 0,
            'hotel_admin_steps_total' => 11,
            'admin_steps_done'        => 0,
            'admin_steps_total'       => 2,
            'hard_blockers'           => [[
                'step_no' => 0,
                'key'     => 'hidden_demo_excluded',
                'title'   => 'Cơ sở thuộc nhóm mẫu lịch sử đã ẩn khỏi danh mục công khai',
                'detail'  => 'Bị loại trừ khỏi danh mục công khai và quy trình mở bán đối tác.',
            ]],
            'warnings'                => [],
            'steps'                   => [],
            'provenance'              => $provenance,
        ];
    }

    // Load active rooms, bed configs, prices, inventory, amenities, policies, images, partner contract & docs (READ-ONLY)
    $stRooms = $conn->prepare("
        SELECT Ma_Loai_Phong, Ten_Loai_Phong, Hang_Phong_Chuan, Dien_Tich_M2,
               So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da,
               Loai_Giuong, Trang_Thai, Trang_Thai_Mo_Ban, Xac_Nhan_Quyen_Hinh_Anh
        FROM LOAI_PHONG
        WHERE Ma_Khach_San = :hid
        ORDER BY Ma_Loai_Phong ASC
    ");
    $stRooms->execute([':hid' => $hotelId]);
    $allRooms    = $stRooms->fetchAll(PDO::FETCH_ASSOC);
    $activeRooms = array_values(array_filter($allRooms, static fn($r) => ($r['Trang_Thai'] ?? '') === 'active'));
    $activeRids  = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $activeRooms);
    $bedMap      = !empty($activeRids) ? boGetRoomTypeBedConfigs($conn, $activeRids) : [];

    // Priced & stocked active rooms
    $pricedActiveRooms  = 0;
    $stockedActiveRooms = 0;
    $roomAmenityRooms   = 0;
    $roomImgRooms       = 0;
    if (!empty($activeRids)) {
        $inR = implode(',', $activeRids);
        $pricedActiveRooms = (int)$conn->query("
            SELECT COUNT(DISTINCT Ma_Loai_Phong)
            FROM GIA_PHONG
            WHERE Ma_Loai_Phong IN ({$inR}) AND Trang_Thai = 'active' AND Gia_Moi_Dem > 0
        ")->fetchColumn();
        $stockedActiveRooms = (int)$conn->query("
            SELECT COUNT(DISTINCT Ma_Loai_Phong)
            FROM PHONG_TON
            WHERE Ma_Loai_Phong IN ({$inR}) AND Ngay_Luu_Tru >= CURDATE() AND So_Phong_Con_Trong > 0 AND COALESCE(Dung_Ban, 0) = 0
        ")->fetchColumn();
        $roomAmenityRooms = (int)$conn->query("
            SELECT COUNT(DISTINCT Ma_Loai_Phong)
            FROM LOAI_PHONG_TIENNGHI
            WHERE Ma_Loai_Phong IN ({$inR})
        ")->fetchColumn();
        $roomImgRooms = (int)$conn->query("
            SELECT COUNT(DISTINCT Ma_Loai_Phong)
            FROM ANH_LOAI_PHONG
            WHERE Ma_Loai_Phong IN ({$inR})
        ")->fetchColumn();
    }

    // Hotel amenities & stay policy
    $stHAm = $conn->prepare('SELECT COUNT(*) FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :hid');
    $stHAm->execute([':hid' => $hotelId]);
    $hotelAmenityCount = (int)$stHAm->fetchColumn();

    $stPol = $conn->prepare('SELECT * FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stPol->execute([':hid' => $hotelId]);
    $stayPol = $stPol->fetch(PDO::FETCH_ASSOC) ?: null;

    // Hotel images + Governance v2.3 checks
    $stHImg = $conn->prepare('SELECT Duong_Dan_Anh, La_Anh_Chinh FROM ANH_KHACHSAN WHERE Ma_Khach_San = :hid ORDER BY La_Anh_Chinh DESC, Ma_Anh ASC');
    $stHImg->execute([':hid' => $hotelId]);
    $hotelImgs      = $stHImg->fetchAll(PDO::FETCH_ASSOC);
    $coverPath      = !empty($hotelImgs) ? ltrim((string)$hotelImgs[0]['Duong_Dan_Anh'], '/') : '';
    $coverDupViolation = false;
    $coverNonReal      = false;
    $commercialImgCnt  = 0;
    try {
        if ($coverPath !== '') {
            $stCovGov = $conn->prepare('SELECT Trang_Thai_Trung_Lap, Nhom_Trung_Phash, Trang_Thai_Ban_Quyen, Phan_Loai_Phap_Y FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh = :p LIMIT 1');
            $stCovGov->execute([':p' => $coverPath]);
            $covGov = $stCovGov->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($covGov && (($covGov['Trang_Thai_Trung_Lap'] ?? '') === 'trung_lap_can_thay' || !empty($covGov['Nhom_Trung_Phash']))) {
                $coverDupViolation = true;
            }
            $covFc = strtoupper(trim((string)($covGov['Phan_Loai_Phap_Y'] ?? '')));
            if (in_array($covFc, ['GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'DESTINATION_PHOTO', 'WRONG_PROPERTY'], true)) {
                $coverNonReal = true;
            }
            if ($covGov && ($covGov['Trang_Thai_Ban_Quyen'] ?? '') === 'commercial_verified') {
                $commercialImgCnt++;
            }
        }
    } catch (Throwable $e) {
    }

    // Partner contract & documents
    $contract = null;
    $realDocsCount = 0;
    $approvedRealDocsCount = 0;
    try {
        $stCon = $conn->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Khach_San = :hid ORDER BY Ma_Hop_Dong DESC LIMIT 1');
        $stCon->execute([':hid' => $hotelId]);
        $contract = $stCon->fetch(PDO::FETCH_ASSOC) ?: null;

        $stDoc = $conn->prepare("
            SELECT COUNT(*) AS total_real,
                   SUM(CASE WHEN Trang_Thai_Tham_Dinh = 'da_tham_dinh' THEN 1 ELSE 0 END) AS approved_real
            FROM TAI_LIEU_DOI_TAC
            WHERE Ma_Khach_San = :hid AND COALESCE(La_Tai_Lieu_Kiem_Thu, 0) = 0
        ");
        $stDoc->execute([':hid' => $hotelId]);
        $docRow = $stDoc->fetch(PDO::FETCH_ASSOC) ?: [];
        $realDocsCount         = (int)($docRow['total_real'] ?? 0);
        $approvedRealDocsCount = (int)($docRow['approved_real'] ?? 0);
    } catch (Throwable $e) {
    }

    // Evaluate all 13 steps cleanly
    $steps = [];
    $addStep = static function (
        int $no,
        string $key,
        string $title,
        string $ownerRole,
        string $severity,
        bool $passed,
        string $detail,
        string $actionUrl = ''
    ) use (&$steps): void {
        $steps[] = [
            'step_no'     => $no,
            'key'         => $key,
            'title'       => $title,
            'owner_role'  => $ownerRole,
            'owner_label' => $ownerRole === 'admin' ? 'Admin Tổng' : 'Hotel Admin',
            'severity'    => $severity,
            'status'      => $passed ? 'passed' : ($severity === 'hard_blocker' ? 'blocked' : 'warning'),
            'passed'      => $passed,
            'detail'      => $detail,
            'action_url'  => $actionUrl,
        ];
    };

    // Step 1: Hồ sơ khách sạn
    $hasName  = trim((string)($hotel['Ten_Khach_San'] ?? '')) !== '';
    $hasAddr  = trim((string)($hotel['Dia_Chi'] ?? '')) !== '';
    $hasTinh  = (int)($hotel['Ma_Tinh_Thanh'] ?? 0) > 0;
    $hasCoord = ($hotel['Vi_Do'] !== null && $hotel['Kinh_Do'] !== null && (float)$hotel['Vi_Do'] != 0.0 && (float)$hotel['Kinh_Do'] != 0.0);
    $hasDesc  = trim((string)($hotel['Mo_Ta_Ngan'] ?? '')) !== '';
    $s1Pass   = $hasName && $hasAddr && $hasTinh && $hasCoord;
    $s1Miss   = [];
    if (!$hasAddr) $s1Miss[] = 'địa chỉ';
    if (!$hasTinh) $s1Miss[] = 'tỉnh/thành';
    if (!$hasCoord) $s1Miss[] = 'tọa độ GPS';
    if (!$hasDesc) $s1Miss[] = 'mô tả ngắn (khuyến nghị)';
    $addStep(
        1,
        '01_ho_so_khach_san',
        'Hồ sơ khách sạn',
        'hotel_admin',
        'hard_blocker',
        $s1Pass,
        $s1Pass
            ? ('Đủ tên, địa chỉ, tỉnh/thành & tọa độ (' . round((float)$hotel['Vi_Do'], 4) . ', ' . round((float)$hotel['Kinh_Do'], 4) . ')' . ($hasDesc ? '.' : ' — nên bổ sung mô tả ngắn.'))
            : ('Thiếu thông tin bắt buộc: ' . implode(', ', $s1Miss) . '.'),
        $baseUrl . 'admin/khach-san/?ma_khach_san=' . $hotelId . '&tab=edit'
    );

    // Step 2: Hạng phòng
    $activeRoomsValid = array_values(array_filter($activeRooms, static fn($r) => (float)($r['Dien_Tich_M2'] ?? 0) > 0));
    $roomsWithStdCat  = array_values(array_filter($activeRoomsValid, static fn($r) => trim((string)($r['Hang_Phong_Chuan'] ?? '')) !== ''));
    $s2Pass           = count($activeRoomsValid) > 0;
    $addStep(
        2,
        '02_hang_phong',
        'Hạng phòng',
        'hotel_admin',
        'hard_blocker',
        $s2Pass,
        $s2Pass
            ? (count($activeRoomsValid) . ' hạng phòng hoạt động (' . count($roomsWithStdCat) . '/' . count($activeRoomsValid) . ' đã chuẩn hóa hạng phòng).')
            : 'Chưa có hạng phòng nào đang hoạt động.',
        $baseUrl . 'admin/loai-phong/?hotel_id=' . $hotelId
    );

    // Step 3: Cấu hình giường
    $roomsWithStructuredBeds = 0;
    foreach ($activeRooms as $ar) {
        if (!empty($bedMap[(int)$ar['Ma_Loai_Phong']])) {
            $roomsWithStructuredBeds++;
        }
    }
    $s3Pass = count($activeRooms) > 0 && ($roomsWithStructuredBeds === count($activeRooms));
    $addStep(
        3,
        '03_cau_hinh_giuong',
        'Cấu hình giường',
        'hotel_admin',
        'hard_blocker',
        $s3Pass,
        count($activeRooms) === 0
            ? 'Chưa có hạng phòng để cấu hình giường.'
            : ($roomsWithStructuredBeds . '/' . count($activeRooms) . ' hạng phòng đã thiết lập cấu hình giường chuẩn.'),
        $baseUrl . 'admin/loai-phong/?hotel_id=' . $hotelId
    );

    // Step 4: Sức chứa (BC178 Layer 7 — phân tách 4 trạng thái VERIFIED_FIT / CONDITIONAL_FIT / UNKNOWN_CAPACITY / lệch tổng)
    $capValidCount       = 0;
    $capTotalOnlyCount   = 0;
    $capUnknownCount     = 0;
    $capMismatchCount    = 0;
    foreach ($activeRooms as $ar) {
        $meta = function_exists('boExtractRoomCapacityMeta')
            ? boExtractRoomCapacityMeta($ar)
            : [
                'max_adults'      => (isset($ar['So_Nguoi_Lon_Toi_Da']) && (int)$ar['So_Nguoi_Lon_Toi_Da'] > 0) ? (int)$ar['So_Nguoi_Lon_Toi_Da'] : null,
                'max_total'       => (isset($ar['Tong_Suc_Chua_Toi_Da']) && (int)$ar['Tong_Suc_Chua_Toi_Da'] > 0) ? (int)$ar['Tong_Suc_Chua_Toi_Da'] : null,
                'effective_total' => (isset($ar['Tong_Suc_Chua_Toi_Da']) && (int)$ar['Tong_Suc_Chua_Toi_Da'] > 0) ? (int)$ar['Tong_Suc_Chua_Toi_Da'] : ((isset($ar['So_Nguoi_Lon_Toi_Da']) && (int)$ar['So_Nguoi_Lon_Toi_Da'] > 0) ? (int)$ar['So_Nguoi_Lon_Toi_Da'] : null),
                'intrinsic_tier'  => (isset($ar['So_Nguoi_Lon_Toi_Da']) && (int)$ar['So_Nguoi_Lon_Toi_Da'] > 0) ? 'explicit_adult' : ((isset($ar['Tong_Suc_Chua_Toi_Da']) && (int)$ar['Tong_Suc_Chua_Toi_Da'] > 0) ? 'total_only' : 'unknown'),
            ];
        if ($meta['intrinsic_tier'] === 'explicit_adult') {
            $ad  = (int)$meta['max_adults'];
            $tot = (int)($meta['effective_total'] ?? $ad);
            if ($tot >= $ad) {
                $capValidCount++;
            } else {
                $capMismatchCount++;
            }
        } elseif ($meta['intrinsic_tier'] === 'total_only') {
            $capTotalOnlyCount++;
        } else {
            $capUnknownCount++;
        }
    }
    $capIssues = $capTotalOnlyCount + $capUnknownCount + $capMismatchCount;
    $capacityReadinessBreakdown = [
        'total_active_rooms'     => count($activeRooms),
        'explicit_adult'         => $capValidCount,
        'total_only_conditional' => $capTotalOnlyCount,
        'unknown_capacity'       => $capUnknownCount,
        'invalid_mismatch'       => $capMismatchCount,
    ];
    $s4Pass = count($activeRooms) > 0 && $capIssues === 0;
    $s4DetailParts = [];
    if (count($activeRooms) === 0) {
        $s4Detail = 'Chưa có hạng phòng để kiểm tra sức chứa.';
    } elseif ($s4Pass) {
        $s4Detail = $capValidCount . '/' . count($activeRooms) . ' hạng phòng đã xác thực giới hạn người lớn & tổng sức chứa (sẵn sàng VERIFIED_FIT).';
    } else {
        $s4DetailParts[] = $capValidCount . '/' . count($activeRooms) . ' xác thực NL';
        if ($capTotalOnlyCount > 0) {
            $s4DetailParts[] = $capTotalOnlyCount . ' chỉ có tổng khách (CONDITIONAL_FIT — cần bổ sung người lớn tối đa trước khi mở bán)';
        }
        if ($capUnknownCount > 0) {
            $s4DetailParts[] = $capUnknownCount . ' chưa công bố sức chứa (UNKNOWN_CAPACITY)';
        }
        if ($capMismatchCount > 0) {
            $s4DetailParts[] = $capMismatchCount . ' lệch tổng sức chứa < người lớn';
        }
        $s4Detail = implode(' · ', $s4DetailParts) . '.';
    }
    $addStep(
        4,
        '04_suc_chua',
        'Sức chứa & Trẻ em',
        'hotel_admin',
        'hard_blocker',
        $s4Pass,
        $s4Detail,
        $baseUrl . 'admin/loai-phong/?hotel_id=' . $hotelId
    );

    // Step 5: Giá bán VNĐ
    $s5Pass = count($activeRooms) > 0 && $pricedActiveRooms > 0;
    $addStep(
        5,
        '05_gia_ban',
        'Giá bán (VNĐ)',
        'hotel_admin',
        'hard_blocker',
        $s5Pass,
        $s5Pass
            ? ($pricedActiveRooms . '/' . count($activeRooms) . ' hạng phòng đã cấu hình lịch giá bán hoạt động.')
            : 'Chưa thiết lập lịch giá bán thực tế cho hạng phòng.',
        $baseUrl . 'admin/gia-phong/?hotel_id=' . $hotelId
    );

    // Step 6: Tồn phòng
    $s6Pass = count($activeRooms) > 0 && $stockedActiveRooms > 0;
    $addStep(
        6,
        '06_ton_phong',
        'Tồn phòng mở bán',
        'hotel_admin',
        'hard_blocker',
        $s6Pass,
        $s6Pass
            ? ($stockedActiveRooms . '/' . count($activeRooms) . ' hạng phòng có lịch tồn phòng còn trống từ hôm nay.')
            : 'Chưa khai báo lịch tồn phòng còn trống từ ngày hiện tại trở đi.',
        $baseUrl . 'admin/ton-phong/?hotel_id=' . $hotelId
    );

    // Step 7: Dịch vụ & Tiện nghi (Recommended Warning)
    $s7Pass = ($hotelAmenityCount >= 3 && (count($activeRooms) === 0 || $roomAmenityRooms > 0));
    $addStep(
        7,
        '07_dich_vu_tien_nghi',
        'Dịch vụ & Tiện nghi',
        'hotel_admin',
        'warning',
        $s7Pass,
        'Khách sạn có ' . $hotelAmenityCount . ' tiện nghi chung · ' . $roomAmenityRooms . '/' . count($activeRooms) . ' hạng phòng có tiện nghi phòng' . ($s7Pass ? '.' : ' (khuyến nghị bổ sung ≥ 3 tiện nghi KS & tiện nghi phòng).'),
        $baseUrl . 'admin/khach-san/?ma_khach_san=' . $hotelId . '&tab=amenities'
    );

    // Step 8: Chính sách lưu trú & Đặt cọc/Hủy
    $polHasTime = ($stayPol && !empty($stayPol['Gio_Nhan_Phong']) && !empty($stayPol['Gio_Tra_Phong']));
    $polStatus  = (string)($stayPol['Trang_Thai_Xac_Minh_Chinh_Sach'] ?? 'chua_xac_minh');
    $polStatusViMap = [
        'da_xac_minh'   => 'Đã xác minh',
        'cho_duyet'     => 'Chờ duyệt',
        'chua_xac_minh' => 'Chưa xác minh',
    ];
    $polStatusVi = $polStatusViMap[$polStatus] ?? 'Chưa xác minh';
    $s8Pass     = $polHasTime && ($polStatus !== 'chua_xac_minh' || $isInternalOp);
    $addStep(
        8,
        '08_chinh_sach_luu_tru',
        'Chính sách lưu trú & Hủy/Cọc',
        'hotel_admin',
        'hard_blocker',
        $s8Pass,
        $polHasTime
            ? ('Nhận ' . substr((string)$stayPol['Gio_Nhan_Phong'], 0, 5) . ' / Trả ' . substr((string)$stayPol['Gio_Tra_Phong'], 0, 5) . ' · Xác minh chính sách: ' . $polStatusVi . '.')
            : 'Chưa cấu hình chính sách lưu trú (giờ nhận/trả phòng, hủy phòng, đặt cọc).',
        $baseUrl . 'admin/khach-san/?ma_khach_san=' . $hotelId . '&tab=policy'
    );

    // Step 9: Hình ảnh & Bản quyền (Governance v2.3)
    $hasCover = $coverPath !== '';
    $s9Pass   = $hasCover && !$coverDupViolation && !$coverNonReal && (count($activeRooms) > 0 && $roomImgRooms > 0);
    $s9Note   = !$hasCover
        ? 'Chưa có ảnh đại diện khách sạn.'
        : ($coverNonReal
            ? 'Ảnh bìa không đạt chuẩn ảnh chụp thật (Governance v2.3) — bắt buộc thay bằng ảnh chụp thật cơ sở.'
            : ($coverDupViolation
                ? 'Ảnh bìa vi phạm trùng lặp SHA-256/pHash — bắt buộc thay ảnh riêng.'
                : (count($hotelImgs) . ' ảnh KS · ' . $roomImgRooms . '/' . count($activeRooms) . ' hạng phòng có ảnh chụp thật' . ($commercialImgCnt === 0 ? ' (chưa có chứng từ ảnh xác thực thương mại — khuyến nghị tải ảnh thật có quyền sử dụng).' : ' (đã có ảnh xác thực thương mại).'))));
    $addStep(
        9,
        '09_hinh_anh_ban_quyen',
        'Hình ảnh & Bản quyền (v2.3)',
        'hotel_admin',
        'hard_blocker',
        $s9Pass,
        $s9Note,
        $baseUrl . 'admin/khach-san/?ma_khach_san=' . $hotelId . '&tab=images'
    );

    // Step 10: Tự kiểm tra trước gửi duyệt (Recommended Warning)
    $unverifiedRoomsCnt = 0;
    foreach ($activeRooms as $ar) {
        if (($ar['Trang_Thai_Mo_Ban'] ?? '') === 'cho_xac_minh') {
            $unverifiedRoomsCnt++;
        }
    }
    $s10Pass = ($s1Pass && $s2Pass && $s3Pass && $s4Pass && $unverifiedRoomsCnt === 0);
    $addStep(
        10,
        '10_kiem_tra_truoc_gui',
        'Kiểm tra hiển thị & QC phòng',
        'hotel_admin',
        'warning',
        $s10Pass,
        $unverifiedRoomsCnt > 0
            ? ('Còn ' . $unverifiedRoomsCnt . ' hạng phòng ở trạng thái Chờ xác minh cần rà soát trước khi gửi duyệt.')
            : ($s10Pass ? 'Thông số hiển thị thẻ khách hàng & phòng/giường đã khớp, sẵn sàng gửi duyệt.' : 'Cần hoàn tất hồ sơ, phòng, giường và sức chứa trước khi tự kiểm tra.'),
        $baseUrl . 'admin/loai-phong/?hotel_id=' . $hotelId
    );

    // Step 11: Gửi duyệt đối tác (Hồ sơ đối tác + Hợp đồng + Tài liệu thật)
    $hasPartner = !empty($hotel['Ma_Doi_Tac']) && (($hotel['DoiTac_Trang_Thai'] ?? '') === 'active');
    $hasContractSubmitted = $contract !== null && trim((string)($contract['So_Hop_Dong'] ?? '')) !== '';
    $s11Pass    = $hasPartner && $hasContractSubmitted && $realDocsCount > 0;
    $addStep(
        11,
        '11_gui_duyet_doi_tac',
        'Hồ sơ đối tác & Gửi duyệt',
        'hotel_admin',
        'hard_blocker',
        $s11Pass,
        $s11Pass
            ? ('Đối tác #' . (int)$hotel['Ma_Doi_Tac'] . ' · HĐ ' . $contract['So_Hop_Dong'] . ' · ' . $realDocsCount . ' tài liệu thật đã nộp.')
            : ($isInternalOp
                ? 'Đang chạy ở chế độ Vận hành nội bộ (#1..#4) — chưa nộp bộ hồ sơ thương mại bên thứ ba.'
                : ('Thiếu điều kiện đối tác: ' . (!$hasPartner ? 'chưa gắn hồ sơ đối tác đang hoạt động' : (!$hasContractSubmitted ? 'chưa có hợp đồng' : 'chưa tải tài liệu chứng minh thật (không dùng tài liệu kiểm thử)')) . '.')),
        $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php'
    );

    // Step 12: Xét duyệt Admin Tổng (tách biệt thẩm quyền)
    $contractVerified = ($contract !== null && ($contract['Trang_Thai_Xac_Minh'] ?? '') === 'da_xac_minh');
    $s12Pass          = $contractVerified && $approvedRealDocsCount > 0;
    $addStep(
        12,
        '12_xet_duyet_admin_tong',
        'Thẩm định & Phê duyệt (Admin Tổng)',
        'admin',
        'hard_blocker',
        $s12Pass,
        $s12Pass
            ? ('Admin Tổng đã thẩm định hợp đồng (Đã xác minh) & ' . $approvedRealDocsCount . ' tài liệu đạt chuẩn.')
            : ($isInternalOp
                ? 'Vận hành nội bộ được cấp phép kiểm thử vận hành — không có hợp đồng đối tác thương mại bên ngoài.'
                : 'Chỉ Admin Tổng có thẩm quyền thẩm định hợp đồng và tài liệu (tách biệt vai trò Hotel Admin).'),
        $baseUrl . 'admin/khach-san/?ma_khach_san=' . $hotelId . '#partnerReadinessCard'
    );

    // Step 13: Mở bán trực tiếp (Admin Tổng kích hoạt thủ công — KHÔNG BAO GIỜ tự mở bán!)
    $allowBookingFlag = (int)($hotel['Duoc_Phep_Nhan_Booking'] ?? 0) === 1;
    $s13Pass          = ($status === 'active' && !$isHiddenDemo && ($allowBookingFlag || $isInternalOp));
    $statusViMap = [
        'active'    => 'Đang mở bán',
        'reference' => 'Hồ sơ tham khảo',
        'pending'   => 'Chờ kiểm duyệt',
        'inactive'  => 'Tạm ngưng',
    ];
    $statusVi = $statusViMap[$status] ?? $status;
    $addStep(
        13,
        '13_mo_ban_truc_tiep',
        'Kích hoạt mở bán trực tiếp',
        'admin',
        'hard_blocker',
        $s13Pass,
        $s13Pass
            ? ($isInternalOp ? 'Đang mở bán công khai (nhãn Vận hành nội bộ #1..#4).' : 'Đã được Admin Tổng kích hoạt mở bán trực tiếp trên sàn.')
            : 'Chưa mở bán trực tiếp (trạng thái hiện tại: ' . $statusVi . '). Hệ thống tuyệt đối không tự động mở bán hồ sơ tham khảo.',
        $baseUrl . 'admin/khach-san/?ma_khach_san=' . $hotelId . '#partnerReadinessCard'
    );

    $hardBlockers = [];
    $warnings     = [];
    $passedCount  = 0;
    $haDone       = 0;
    $admDone      = 0;
    foreach ($steps as $st) {
        if ($st['passed']) {
            $passedCount++;
            if ($st['owner_role'] === 'hotel_admin') {
                $haDone++;
            } else {
                $admDone++;
            }
        } elseif ($st['severity'] === 'hard_blocker') {
            $hardBlockers[] = $st;
        } else {
            $warnings[] = $st;
        }
    }

    $haHardBlockers = array_values(array_filter($hardBlockers, static fn($b) => $b['owner_role'] === 'hotel_admin'));
    $s1To12Hard     = array_values(array_filter($hardBlockers, static fn($b) => $b['step_no'] <= 12));

    $canSubmitForApproval = empty($haHardBlockers);
    $canAdminOpenSales    = empty($s1To12Hard);

    if ($isInternalOp) {
        $overallCode     = 'INTERNAL_OPERATIONAL';
        $overallLabel    = 'Vận hành nội bộ (Đang mở bán)';
        $overallBadgeCls = 'ha-badge--blue';
    } elseif ($s13Pass && empty($hardBlockers)) {
        $overallCode     = 'LIVE_COMMERCIAL';
        $overallLabel    = 'Đang mở bán thương mại';
        $overallBadgeCls = 'ha-badge--green';
    } elseif ($canAdminOpenSales) {
        $overallCode     = 'SAN_SANG_MO_BAN';
        $overallLabel    = 'Đủ điều kiện — Chờ Admin mở bán';
        $overallBadgeCls = 'ha-badge--green';
    } elseif ($canSubmitForApproval) {
        $overallCode     = 'SAN_SANG_GUI_DUYET';
        $overallLabel    = 'Đủ điều kiện gửi duyệt (Chờ Admin Tổng)';
        $overallBadgeCls = 'ha-badge--amber';
    } else {
        $overallCode     = 'CHUA_DU_DIEU_KIEN_GUI_DUYET';
        $overallLabel    = 'Chưa đủ điều kiện mở bán (' . count($hardBlockers) . ' chặn cứng)';
        $overallBadgeCls = 'ha-badge--red';
    }

    return [
        'found'                   => true,
        'hotel_id'                => $hotelId,
        'hotel_name'              => (string)$hotel['Ten_Khach_San'],
        'hotel_status'            => $status,
        'overall_code'            => $overallCode,
        'overall_label'           => $overallLabel,
        'overall_badge_cls'       => $overallBadgeCls,
        'is_hidden_demo'          => false,
        'is_internal_operational' => $isInternalOp,
        'internal_tag'            => $isInternalOp ? 'Vận hành nội bộ' : '',
        'can_auto_open'           => false, // LOCKED: NEVER auto-open any hotel!
        'can_submit_for_approval' => $canSubmitForApproval,
        'can_admin_open_sales'    => $canAdminOpenSales,
        'total_steps'             => 13,
        'passed_count'            => $passedCount,
        'hard_blocker_count'      => count($hardBlockers),
        'warning_count'           => count($warnings),
        'hotel_admin_steps_done'  => $haDone,
        'hotel_admin_steps_total' => 11,
        'admin_steps_done'        => $admDone,
        'admin_steps_total'       => 2,
        'hard_blockers'           => $hardBlockers,
        'warnings'                => $warnings,
        'steps'                        => $steps,
        'capacity_readiness_breakdown' => $capacityReadinessBreakdown,
        'provenance'                   => $provenance,
    ];
}
