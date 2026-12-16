<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/rating-functions.php';
require_once __DIR__ . '/includes/booking-request-functions.php';
$db = (new Database())->getConnection();

// [BC179 Wave 2] Đồng bộ TripContext theo phiên (0 PII, 1-click reset ?reset_trip_context=1)
$tripCtx = function_exists('boUpdateTripContextFromRequest')
    ? boUpdateTripContextFromRequest(array_merge($_GET, !empty($_GET['id']) ? ['selected_hotel_id' => (int)$_GET['id']] : []))
    : (function_exists('boGetTripContext') ? boGetTripContext() : []);

// ── Nhận tham số ─────────────────────────────────────────────────────────────
$destState       = resolveCustomerDestination($_GET);
$detailDemandSrc = $_GET;
// [BC178 W3-UX-01] Hỗ trợ alias tham số tiếng Việt (nguoi_lon, tre_em, so_phong) khi thiếu tham số chuẩn (ưu tiên canonical)
if ((!isset($detailDemandSrc['adults']) || trim((string)$detailDemandSrc['adults']) === '')
    && (!isset($detailDemandSrc['guests']) || trim((string)$detailDemandSrc['guests']) === '')
    && isset($detailDemandSrc['nguoi_lon']) && trim((string)$detailDemandSrc['nguoi_lon']) !== '') {
    $detailDemandSrc['adults'] = trim((string)$detailDemandSrc['nguoi_lon']);
}
if ((!isset($detailDemandSrc['children']) || trim((string)$detailDemandSrc['children']) === '')
    && isset($detailDemandSrc['tre_em']) && trim((string)$detailDemandSrc['tre_em']) !== '') {
    $detailDemandSrc['children'] = trim((string)$detailDemandSrc['tre_em']);
}
if ((!isset($detailDemandSrc['rooms']) || trim((string)$detailDemandSrc['rooms']) === '')
    && isset($detailDemandSrc['so_phong']) && trim((string)$detailDemandSrc['so_phong']) !== '') {
    $detailDemandSrc['rooms'] = trim((string)$detailDemandSrc['so_phong']);
}
// [BC179 DEF-BC179-UI-02 FIX] Khi mở chi-tiet-khach-san.php không truyền tham số URL tường minh,
// đồng bộ mặc định form #rooms (checkin/checkout/adults/children/rooms/room_mode) trực tiếp từ boGetTripContext()
// để banner TripContext, form #rooms và payload nút "Đặt các phòng đã chọn" khớp 100%.
$sessionTripCtx = function_exists('boGetTripContext') ? boGetTripContext() : $tripCtx;
if (!empty($sessionTripCtx['has_active_context'])) {
    $hasUrlCheckin = isset($detailDemandSrc['checkin']) && trim((string)$detailDemandSrc['checkin']) !== '';
    $hasUrlCheckout = isset($detailDemandSrc['checkout']) && trim((string)$detailDemandSrc['checkout']) !== '';
    if (!$hasUrlCheckin && !empty($sessionTripCtx['checkin'])) {
        $detailDemandSrc['checkin'] = (string)$sessionTripCtx['checkin'];
    }
    if (!$hasUrlCheckout && !empty($sessionTripCtx['checkout'])) {
        $detailDemandSrc['checkout'] = (string)$sessionTripCtx['checkout'];
    }
    $hasUrlAdults = (isset($detailDemandSrc['adults']) && trim((string)$detailDemandSrc['adults']) !== '')
        || (isset($detailDemandSrc['guests']) && trim((string)$detailDemandSrc['guests']) !== '');
    if (!$hasUrlAdults && isset($sessionTripCtx['adults']) && (int)$sessionTripCtx['adults'] >= 1) {
        $detailDemandSrc['adults'] = (string)(int)$sessionTripCtx['adults'];
    }
    $hasUrlChildren = isset($detailDemandSrc['children']) && trim((string)$detailDemandSrc['children']) !== '';
    if (!$hasUrlChildren && isset($sessionTripCtx['children']) && (int)$sessionTripCtx['children'] >= 0) {
        $detailDemandSrc['children'] = (string)(int)$sessionTripCtx['children'];
    }
    $hasUrlRoomMode = (isset($detailDemandSrc['room_mode']) && trim((string)$detailDemandSrc['room_mode']) !== '')
        || (isset($detailDemandSrc['rooms_mode']) && trim((string)$detailDemandSrc['rooms_mode']) !== '');
    $hasUrlRooms = isset($detailDemandSrc['rooms']) && trim((string)$detailDemandSrc['rooms']) !== '';
    if (!$hasUrlRoomMode && !$hasUrlRooms) {
        $ctxRmMode = (string)($sessionTripCtx['room_mode'] ?? 'auto');
        $ctxRooms  = isset($sessionTripCtx['rooms']) ? (int)$sessionTripCtx['rooms'] : 0;
        if ($ctxRmMode === 'manual' && $ctxRooms >= 1) {
            $detailDemandSrc['room_mode'] = 'manual';
            $detailDemandSrc['rooms']     = (string)$ctxRooms;
        } else {
            $detailDemandSrc['room_mode'] = 'auto';
        }
    }
    $hasUrlBeds = !empty($detailDemandSrc['bed_types']);
    if (!$hasUrlBeds && !empty($sessionTripCtx['bed_types']) && is_array($sessionTripCtx['bed_types'])) {
        $detailDemandSrc['bed_types'] = $sessionTripCtx['bed_types'];
    }
}
$demand          = parseSearchDemand($detailDemandSrc);
$id              = (int)($_GET['id'] ?? 0);
$checkin         = $demand['checkin'];
$checkout        = $demand['checkout'];
$adults          = $demand['adults'];
$guests          = $demand['adults'];
$children        = $demand['children'];
$rooms           = $demand['rooms']; // NULL khi room_mode=auto (TUYỆT ĐỐI không ép về 1!)
$requestedRooms  = $rooms !== null ? (int)$rooms : 1;
$roomsDisplayVal = $requestedRooms;
$roomMode        = $demand['room_mode'];
$bedTypes        = $demand['bed_types'] ?? [];
$bedMode         = $demand['bed_mode'] ?? 'required';
$checkinDisplay  = $demand['checkin'];
$checkoutDisplay = $demand['checkout'];
$soDem           = $demand['nights'];

// Tham số dịch vụ gợi ý AI mang từ trang Gợi ý AI / URL
// [AI-OPTIN-P1-01] TUYỆT ĐỐI KHÔNG tự động tick sẵn dịch vụ trả phí trừ khi khách hàng đã chủ động xác nhận opt-in (ai_svc_confirmed=1 / svc_optin=1)
$detailAiSvcConfirmed = (!empty($_GET['ai_svc_confirmed']) && (string)$_GET['ai_svc_confirmed'] === '1')
    || (!empty($_GET['svc_optin']) && (string)$_GET['svc_optin'] === '1');
$detailPreselectedAiSvc = [];
if ($detailAiSvcConfirmed && isset($_GET['ai_svc'])) {
    $rawDetailAiSvc = is_array($_GET['ai_svc']) ? $_GET['ai_svc'] : explode(',', (string)$_GET['ai_svc']);
    foreach ($rawDetailAiSvc as $rawSid) {
        $sidInt = (int)trim((string)$rawSid);
        if ($sidInt > 0) $detailPreselectedAiSvc[$sidInt] = true;
    }
}
$rawDetailTripParam = array_key_exists('trip_type', $_GET)
    ? trim((string)$_GET['trip_type'])
    : (string)($tripCtx['trip_type'] ?? '');
$detailTripType = function_exists('boNormalizeTripType')
    ? boNormalizeTripType($rawDetailTripParam)
    : $rawDetailTripParam;
if (!in_array($detailTripType, ['cong_tac', 'nghi_duong', 'gia_dinh', 'cap_doi', 'nhom_ban', 'tiet_kiem', 'luu_tru_dai_ngay'], true)) {
    $detailTripType = '';
}
$rawDetailSvcBudget = trim((string)($_GET['service_budget'] ?? ''));
$detailServiceBudget = ($rawDetailSvcBudget !== '' && is_numeric($rawDetailSvcBudget) && (float)$rawDetailSvcBudget >= 0)
    ? (float)$rawDetailSvcBudget
    : null;
$rawDetailSvcNeeds = $_GET['service_needs'] ?? [];
$detailServiceNeeds = is_array($rawDetailSvcNeeds)
    ? array_values(array_filter(array_map('trim', $rawDetailSvcNeeds)))
    : array_values(array_filter(array_map('trim', explode(',', (string)$rawDetailSvcNeeds))));

// ── Lấy khách sạn ────────────────────────────────────────────────────────────
$ks = null;
if ($id > 0) {
    $allowHiddenDemoForOps = canAccessOperations();
    $hiddenClause = $allowHiddenDemoForOps ? '' : 'AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0';
    $stmt = $db->prepare("
        SELECT k.*, tt.Ten_Tinh_Thanh,
               dt.Trang_Thai_Xac_Minh AS DT_Xac_Minh,
               dt.Duoc_Phep_Nhan_Booking AS DT_Allow_Book,
               dt.Chinh_Sach_Thanh_Toan AS DT_Pay_Policy,
               (SELECT COUNT(*) FROM LOAI_PHONG lp0 WHERE lp0.Ma_Khach_San = k.Ma_Khach_San AND lp0.Trang_Thai = 'active') AS Active_Room_Count
        FROM   KHACHSAN k
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC dt  ON dt.Ma_Doi_Tac    = k.Ma_Doi_Tac
        WHERE  k.Ma_Khach_San = :id
          AND  k.Trang_Thai IN ('active', 'reference')
          {$hiddenClause}
        LIMIT  1
    ");
    $stmt->execute([':id' => $id]);
    $ks = $stmt->fetch();
}

// Lưu lịch sử khách sạn đã xem vào session và CSDL (nếu đã đăng nhập)
if ($ks) {
    if (!isset($_SESSION['recently_viewed']) || !is_array($_SESSION['recently_viewed'])) {
        $_SESSION['recently_viewed'] = [];
    }
    $_SESSION['recently_viewed'] = array_values(array_unique(array_merge([$id], $_SESSION['recently_viewed'])));
    if (count($_SESSION['recently_viewed']) > 24) {
        $_SESSION['recently_viewed'] = array_slice($_SESSION['recently_viewed'], 0, 24);
    }
    if (function_exists('isLoggedIn') && isLoggedIn() && currentUserId() > 0) {
        try {
            $uidView = currentUserId();
            $db->prepare("
                INSERT INTO KHACHSAN_DA_XEM (Ma_Nguoi_Dung, Ma_Khach_San, Lan_Xem_Cuoi)
                VALUES (:uid, :hid, NOW())
                ON DUPLICATE KEY UPDATE Lan_Xem_Cuoi = NOW()
            ")->execute([':uid' => $uidView, ':hid' => $id]);
            $db->prepare("
                DELETE FROM KHACHSAN_DA_XEM
                WHERE Ma_Nguoi_Dung = :uid
                  AND Ma_Khach_San NOT IN (
                      SELECT Ma_Khach_San FROM (
                          SELECT Ma_Khach_San
                          FROM KHACHSAN_DA_XEM
                          WHERE Ma_Nguoi_Dung = :uid2
                          ORDER BY Lan_Xem_Cuoi DESC
                          LIMIT 24
                      ) AS keep_rows
                  )
            ")->execute([':uid' => $uidView, ':uid2' => $uidView]);
        } catch (Throwable $e) {
            // Không làm gián đoạn trang chi tiết nếu lỗi ghi lịch sử
        }
    }
}

// ── Không tìm thấy ───────────────────────────────────────────────────────────
if (!$ks) {
    $pageTitle = 'Không tìm thấy khách sạn';
    include 'includes/header.php';
    include 'includes/navbar.php';
    ?>
    <div class="not-found-wrap">
        <div class="not-found-card">
            <i class="fa-solid fa-hotel not-found-icon"></i>
            <h2>Không tìm thấy khách sạn</h2>
            <p>Khách sạn không tồn tại hoặc đã ngừng hoạt động.</p>
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">
                <i class="fa-solid fa-arrow-left"></i> Quay lại danh sách
            </a>
        </div>
    </div>
    <?php
    include 'includes/footer.php';
    exit;
}

// Tính khoảng cách từ điểm đến của khách hàng đến khách sạn qua module Python tinh_khoang_cach.py
require_once __DIR__ . '/includes/deposit-policy-functions.php';
$ks = calculateSingleHotelDistance($ks, $destState, 2);
// [BC173 Priority 6] Xử lý tọa độ ước lượng cấp tỉnh/khu vực (Toa_Do_Uoc_Luong = 1): không hiển thị khoảng cách chính xác giả tạo
$isEstimatedCoord = ((int)($ks['Toa_Do_Uoc_Luong'] ?? 0) === 1);
$coordPrecision   = (string)($ks['Muc_Do_Chinh_Xac_Toa_Do'] ?? 'chua_xac_minh');
if ($isEstimatedCoord) {
    $ks['Trang_Thai_Khoang_Cach']    = 'estimated_centroid';
    $ks['Khoang_Cach_Km']            = null;
    $ks['Khoang_Cach_Duong_Thang_Km']= null;
    $ks['Khoang_Cach_Duong_Bo_Km']   = null;
    $ks['Nhan_Khoang_Cach']          = 'Vị trí ước lượng theo khu vực';
    $ks['Ghi_Chu_Khoang_Cach']       = 'Tọa độ ước lượng theo trung tâm tỉnh/khu vực — không tính khoảng cách chính xác.';
}
$isReferenceHotel = (($ks['Trang_Thai'] ?? 'active') === 'reference');
$hasActiveRoomsInDb = ((int)($ks['Active_Room_Count'] ?? 0) > 0);
$hotelDepositPolicy = getHotelDepositPolicy($db, $id);
$hasVerifiedCommercialContract = (!$isReferenceHotel && ($ks['DT_Xac_Minh'] ?? '') === 'da_xac_minh' && (int)($ks['DT_Allow_Book'] ?? 0) === 1 && !empty($hotelDepositPolicy['verified']));
$verifiedPayPolicyText = $hasVerifiedCommercialContract
    ? ($hotelDepositPolicy['mode_label'] . ' · ' . $hotelDepositPolicy['collect_timing_label'] . ' · ' . $hotelDepositPolicy['cancel_summary'])
    : '';
$isIllustrativeSample = ((int)($ks['Ma_Khach_San'] ?? 0) <= 7 || stripos((string)($ks['Ten_Khach_San'] ?? ''), '[Demo]') !== false);
$isHotelFavorite = false;
if (function_exists('isLoggedIn') && isLoggedIn() && currentUserId() > 0) {
    try {
        $favStmt = $db->prepare('SELECT 1 FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid LIMIT 1');
        $favStmt->execute([':uid' => currentUserId(), ':hid' => $id]);
        $isHotelFavorite = (bool)$favStmt->fetchColumn();
    } catch (Throwable $e) {
        // Yêu thích là tính năng bổ trợ; trang chi tiết vẫn hiển thị khi dữ liệu cũ thiếu bảng này.
    }
}

// ── Ảnh khách sạn ────────────────────────────────────────────────────────────
$stmtAnh = $db->prepare("
    SELECT Duong_Dan_Anh, Mo_Ta, La_Anh_Chinh, Thu_Tu_Hien_Thi
    FROM   ANH_KHACHSAN
    WHERE  Ma_Khach_San = :id
    ORDER  BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC
    LIMIT  10
");
$stmtAnh->execute([':id' => $id]);
$danhSachAnh = $stmtAnh->fetchAll();

// Build gallery URLs & collect image paths for CC attribution / illustrative provenance lookup
$galleryUrls = [];
$galleryRawPathByUrl = [];
$galleryMetaByUrl = [];
$heroIllustrative = false;
$tenKS_gallery    = $ks['Ten_Khach_San'] ?? '';
$tinhThanh_gallery = $ks['Ten_Tinh_Thanh'] ?? '';

$boNormImgRel = static function (?string $rawPath): string {
    $p = ltrim(str_replace('\\', '/', trim((string)$rawPath)), '/');
    return $p;
};

foreach ($danhSachAnh as $a) {
    $url = imageUrlKhachSan($a['Duong_Dan_Anh'], $tenKS_gallery, $tinhThanh_gallery);
    $moTaAnh = trim((string)($a['Mo_Ta'] ?? ''));
    $rawRel = $boNormImgRel($a['Duong_Dan_Anh'] ?? '');
    if (boIsIllustrativeMediaCaption($moTaAnh)) {
        $heroIllustrative = true;
    }
    if ($url !== '' && strpos($url, 'default-property') === false) {
        $galleryUrls[] = $url;
        if (!isset($galleryRawPathByUrl[$url]) && $rawRel !== '') {
            $galleryRawPathByUrl[$url] = $rawRel;
        }
        if (!isset($galleryMetaByUrl[$url]) && $moTaAnh !== '') {
            $galleryMetaByUrl[$url] = $moTaAnh;
        }
    }
}
if (empty($galleryUrls) && !empty($danhSachAnh)) {
    foreach ($danhSachAnh as $a) {
        $url = imageUrlKhachSan($a['Duong_Dan_Anh'], $tenKS_gallery, $tinhThanh_gallery);
        $moTaAnh = trim((string)($a['Mo_Ta'] ?? ''));
        $rawRel = $boNormImgRel($a['Duong_Dan_Anh'] ?? '');
        $galleryUrls[] = $url;
        if (!isset($galleryRawPathByUrl[$url]) && $rawRel !== '') {
            $galleryRawPathByUrl[$url] = $rawRel;
        }
        if (!isset($galleryMetaByUrl[$url]) && $moTaAnh !== '') {
            $galleryMetaByUrl[$url] = $moTaAnh;
        }
    }
}

if (empty($galleryUrls)) {
    $galleryUrls[] = imageUrlKhachSan(null, $tenKS_gallery, $tinhThanh_gallery, $ks['Loai_Hinh'] ?? '');
}
$galleryUrls = array_values(array_unique($galleryUrls));

// Phân nhóm ảnh Khách sạn / Phòng cho Lightbox (không nhân bản ảnh, kèm kiểm tra quyền tác giả CC từ QUAN_TRI_BAN_QUYEN_ANH)
$galleryRawEntries = [];
foreach ($galleryUrls as $gIdx => $gUrl) {
    $gMoTa = (string)($galleryMetaByUrl[$gUrl] ?? '');
    $gRel  = (string)($galleryRawPathByUrl[$gUrl] ?? '');
    $galleryRawEntries[] = [
        'url'      => $gUrl,
        'rel_path' => $gRel,
        'cat'      => 'hotel',
        'label'    => ($ks['Ten_Khach_San'] ?? 'Khách sạn') . ' — Ảnh ' . ($gIdx + 1),
        'mo_ta'    => $gMoTa,
    ];
}
try {
    $stmtRoomPics = $db->prepare("
        SELECT alp.Duong_Dan_Anh, alp.Mo_Ta, lp.Ten_Loai_Phong
        FROM   ANH_LOAI_PHONG alp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = alp.Ma_Loai_Phong
        WHERE  lp.Ma_Khach_San = :id AND lp.Trang_Thai = 'active'
        ORDER  BY alp.La_Anh_Chinh DESC, alp.Thu_Tu_Hien_Thi ASC
        LIMIT  12
    ");
    $stmtRoomPics->execute([':id' => $id]);
    $seenUrls = array_flip($galleryUrls);
    foreach ($stmtRoomPics->fetchAll() as $rpPic) {
        $rpUrl = imageUrlPhong($rpPic['Duong_Dan_Anh'] ?? null, $rpPic['Ten_Loai_Phong'] ?? '');
        if ($rpUrl && strpos($rpUrl, 'default-room') === false && !isset($seenUrls[$rpUrl])) {
            $seenUrls[$rpUrl] = true;
            $rpMoTa = trim((string)($rpPic['Mo_Ta'] ?? ''));
            $galleryRawEntries[] = [
                'url'      => $rpUrl,
                'rel_path' => $boNormImgRel($rpPic['Duong_Dan_Anh'] ?? ''),
                'cat'      => 'room',
                'label'    => (string)($rpPic['Ten_Loai_Phong'] ?? 'Phòng nghỉ'),
                'mo_ta'    => $rpMoTa,
            ];
        }
    }
} catch (Throwable $e) {
    // Bỏ qua nếu không có ảnh phòng
}

// Tra cứu thông tin bản quyền CC / minh họa từ QUAN_TRI_BAN_QUYEN_ANH (Section IX)
$imgRightsByPath = [];
try {
    $relCandidates = [];
    foreach ($galleryRawEntries as $ge) {
        $rp = $ge['rel_path'];
        if ($rp === '') continue;
        $relCandidates[$rp] = true;
        if (strpos($rp, 'assets/') !== 0) {
            $relCandidates['assets/images/hotels/' . $rp] = true;
            $relCandidates['assets/images/rooms/' . $rp]  = true;
        }
    }
    if (!empty($relCandidates)) {
        $candList = array_keys($relCandidates);
        $phImg = implode(',', array_fill(0, count($candList), '?'));
        $stGov = $db->prepare("
            SELECT Duong_Dan_Anh, Vai_Tro_Anh, Phan_Loai_Phap_Y, Trang_Thai_Ban_Quyen,
                   Can_Ghi_Nguon_Tac_Gia, Giay_Phep, Ghi_Chu_Tac_Gia, Tac_Gia_Anh, Url_Trang_Nguon
            FROM   QUAN_TRI_BAN_QUYEN_ANH
            WHERE  Duong_Dan_Anh IN ($phImg)
        ");
        $stGov->execute($candList);
        foreach ($stGov->fetchAll(PDO::FETCH_ASSOC) as $gr) {
            $kPath = $boNormImgRel($gr['Duong_Dan_Anh'] ?? '');
            if ($kPath !== '') $imgRightsByPath[$kPath] = $gr;
        }
    }
} catch (Throwable $e) {
    $imgRightsByPath = [];
}

$boBuildCcCredit = static function (?array $govRow): array {
    if (!$govRow) return ['credit' => '', 'url' => ''];
    $needCc = ((int)($govRow['Can_Ghi_Nguon_Tac_Gia'] ?? 0) === 1)
        || (($govRow['Trang_Thai_Ban_Quyen'] ?? '') === 'cc_attribution_required');
    if (!$needCc) return ['credit' => '', 'url' => ''];
    $author  = trim((string)($govRow['Tac_Gia_Anh'] ?? ''));
    $rawNote = trim((string)($govRow['Ghi_Chu_Tac_Gia'] ?? ''));
    $lic     = trim((string)($govRow['Giay_Phep'] ?? ''));
    $srcUrl  = trim((string)($govRow['Url_Trang_Nguon'] ?? ''));
    if ($srcUrl === '' && preg_match('#https?://\S+#u', $rawNote, $mUrl)) {
        $srcUrl = rtrim($mUrl[0], '.,;>');
    }
    if ($author !== '') {
        $cleanNote = 'Ảnh: ' . $author . ($lic !== '' ? ' (' . $lic . ')' : '');
    } else {
        $cleanNote = trim((string)preg_replace('#\s*(?:—|–|-)\s*https?://\S+#iu', '', $rawNote));
        $cleanNote = trim((string)preg_replace('/^Photo:\s*/iu', 'Ảnh: ', $cleanNote));
        if ($cleanNote === '') {
            $cleanNote = 'Ảnh: Wikimedia Commons' . ($lic !== '' ? ' (' . $lic . ')' : '');
        }
    }
    return ['credit' => $cleanNote, 'url' => $srcUrl];
};

$galleryItems = [];
$galleryCcCredits = [];
$heroIllusRoleNote = '';
foreach ($galleryRawEntries as $ge) {
    $rp = $ge['rel_path'];
    $govRow = $imgRightsByPath[$rp]
        ?? $imgRightsByPath['assets/images/hotels/' . $rp]
        ?? $imgRightsByPath['assets/images/rooms/' . $rp]
        ?? null;
    $ccInfo = $boBuildCcCredit($govRow);
    $vRole  = (string)($govRow['Vai_Tro_Anh'] ?? '');
    $fClass = strtoupper(trim((string)($govRow['Phan_Loai_Phap_Y'] ?? '')));
    $itemIllusNote = '';
    if ($fClass === 'REAL_GENERIC_HOTEL_PHOTO') {
        $itemIllusNote = 'Ảnh chụp minh họa chỗ nghỉ';
    } elseif ($fClass === 'REAL_GENERIC_ROOM_PHOTO') {
        $itemIllusNote = 'Ảnh chụp minh họa loại phòng';
    } elseif (!in_array($fClass, ['REAL_PROPERTY_PHOTO', 'REAL_ROOM_PHOTO', 'REAL_AMENITY_PHOTO'], true)) {
        if ($vRole === 'illustrative_hotel_cover') {
            $itemIllusNote = 'Ảnh chụp minh họa chỗ nghỉ';
        } elseif ($vRole === 'shared_room_illustration' || $vRole === 'shared_bed_illustration' || strpos($rp, 'room_library/') !== false) {
            $itemIllusNote = 'Ảnh chụp minh họa loại phòng';
        }
    }
    $isIllus = ($itemIllusNote !== '');
    if ($ge['cat'] === 'hotel' && $itemIllusNote === 'Ảnh chụp minh họa chỗ nghỉ' && $heroIllusRoleNote === '') {
        $heroIllusRoleNote = 'Ảnh chụp minh họa chỗ nghỉ';
    } elseif ($ge['cat'] === 'hotel' && in_array($fClass, ['REAL_PROPERTY_PHOTO', 'REAL_ROOM_PHOTO'], true)) {
        // Ảnh chụp thực tế cơ sở lưu trú: không gắn nhãn minh họa chung
        $heroIllustrative = false;
    }
    if ($ccInfo['credit'] !== '' && count($galleryCcCredits) < 2 && !isset($galleryCcCredits[$ccInfo['credit']])) {
        $galleryCcCredits[$ccInfo['credit']] = $ccInfo['url'];
    }
    // KHÔNG bao giờ xuất raw ANH_KHACHSAN.Mo_Ta nội bộ ra HTML/JS khách hàng
    $galleryItems[] = [
        'url'             => $ge['url'],
        'cat'             => $ge['cat'],
        'label'           => $ge['label'],
        'cc_credit'       => $ccInfo['credit'],
        'cc_url'          => $ccInfo['url'],
        'is_illustrative' => $isIllus,
        'illus_note'      => $itemIllusNote,
    ];
}

// Helper lọc lý do gợi ý phòng cho khách (chống lặp 'Giá thực tế' và bỏ mã nội bộ #96 / tồn thô)
$cleanCustomerRoomReason = static function (string $raw): string {
    $txt = formatPublicHybridReason($raw);
    if ($txt === '') return '';
    $txt = (string)preg_replace('/\s*\(tồn thô[^)]*\)/iu', '', $txt);
    $txt = (string)preg_replace('/\b#96\b/u', '', $txt);
    $parts = preg_split('/\s*[·•]\s*/u', $txt) ?: [];
    $kept = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p === '') continue;
        if (preg_match('/^(Giá thực tế|Điểm Hybrid|Hybrid Score|Content=|Price=|Amenity=|Distance=|Toa_Do_Uoc_Luong)/iu', $p)) continue;
        $kept[] = $p;
    }
    return implode(' · ', $kept);
};

if (!function_exists('boLocalizeRoomDescVi')) {
    /**
     * Chuyển đổi ghi chú đối chiếu nguồn tiếng Anh ở mô tả ngắn phòng sang tiếng Việt chuẩn khi hiển thị
     * (chỉ xử lý tầng hiển thị, không thay đổi dữ liệu gốc trong CSDL).
     */
    function boLocalizeRoomDescVi(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        $viOfficialNote = 'Thông số phòng đối chiếu từ website chính thức của cơ sở lưu trú';
        $enProvPattern = '/\b(?:Official|Published|Source\s*:|URL\s+slug|Spec\s+card|Detail\s+page|Header\s+badge|Body\s+states|'
            . 'Area,\s*bed|Area\s+set\s+to|Vietnamese\s+page|Features\s+bullet|beds\s+left\s+empty|zero-assumption|'
            . 'CMS\s+snippet|available\s+on\s+request|not\s+stated|not\s+specified|explicitly\s+(?:states|specifies|prints)|'
            . 'page\s+(?:states|specifies|displays|describes)|description\s+(?:states|specifies|explicitly)|'
            . 'listing\s+(?:states|specifies|card)|card\s+(?:specifies|notes|prints)|spec\s+(?:states|lists)|'
            . 'master\s+plan\s+specifies|archive\s+specifies|official\s+page|official\s+hotel\s+page)\b/iu';
        $viDiacriticPattern = '/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu';
        $enCommonPattern = '/\b(?:the|with|and|for|from|bed|beds|guests|adults|children|room|rooms|suite|states|specifies|lists|prints|official|published|source|available|request|bedroom|living|window|windowless|maximum|suitable|sleeps|crib|extra)\b/iu';

        $parts = preg_split('/\s*\|\s*/u', $s) ?: [$s];
        $out = [];
        $hasOfficialNote = false;
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $stripped = trim((string)preg_replace('/\s*[\(\[\-—;·]?\s*(?:Source\s*:|Official\s+verified\s+room\s+spec)[^\n]*$/iu', '', $part));
            if ($stripped !== $part) {
                $hasOfficialNote = true;
                $part = $stripped;
            }
            if ($part === '') {
                continue;
            }
            $isEnProv = (bool)preg_match($enProvPattern, $part);
            $isPureEn = !preg_match($viDiacriticPattern, $part) && (bool)preg_match($enCommonPattern, $part);
            if ($isEnProv || $isPureEn) {
                $hasOfficialNote = true;
            } else {
                $part = (string)preg_replace('/\bsqm\b/iu', 'm²', $part);
                $part = (string)preg_replace('/\btotal\b/iu', 'tổng diện tích', $part);
                $part = (string)preg_replace('/\bindoor\b/iu', 'trong nhà', $part);
                $part = (string)preg_replace('/\boutdoor\b/iu', 'ngoài trời', $part);
                $part = (string)preg_replace('/\bpool\b/iu', 'hồ bơi', $part);
                $out[] = $part;
            }
        }
        if ($hasOfficialNote) {
            $out[] = $viOfficialNote;
        }
        return implode(' · ', $out);
    }
}

// ── Giá thấp nhất (chỉ lấy khi khách sạn thương mại đã xác minh hợp đồng & tồn phòng) ──
$giaThapNhat = 0.0;

// ── Tiện nghi khách sạn ──────────────────────────────────────────────────────
$stmtTN = $db->prepare("
    SELECT t.Ma_Tien_Nghi, t.Ten_Tien_Nghi, t.Icon
    FROM   TIENNGHI t
    JOIN   KHACHSAN_TIENNGHI kt ON kt.Ma_Tien_Nghi = t.Ma_Tien_Nghi
    WHERE  kt.Ma_Khach_San = :id AND t.Trang_Thai = 'active'
    ORDER  BY t.Ten_Tien_Nghi
");
$stmtTN->execute([':id' => $id]);
$tienNghi = $stmtTN->fetchAll();

// ── Chính sách ───────────────────────────────────────────────────────────────
$stmtCS = $db->prepare("SELECT * FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :id LIMIT 1");
$stmtCS->execute([':id' => $id]);
$chinhSach = $stmtCS->fetch();

// ── Dịch vụ đi kèm tại khách sạn (chỉ đọc để khách xem trước khi đặt phòng) ──
$dichVuDiKem = [];
try {
    $stmtDV = $db->prepare("
        SELECT dv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Don_Vi_Tinh, dv.Mo_Ta, dv.Loai_Dich_Vu,
               ksdv.Gia_Dich_Vu, ksdv.Mien_Phi, ksdv.Bao_Gom_Trong_Gia_Phong
        FROM   KHACHSAN_DICHVU ksdv
        JOIN   DICHVU dv ON dv.Ma_Dich_Vu = ksdv.Ma_Dich_Vu
        WHERE  ksdv.Ma_Khach_San = :id
          AND  ksdv.Trang_Thai = 'active'
          AND  dv.Trang_Thai = 'active'
        ORDER  BY ksdv.Bao_Gom_Trong_Gia_Phong DESC, ksdv.Mien_Phi DESC, ksdv.Gia_Dich_Vu ASC, dv.Ten_Dich_Vu ASC
    ");
    $stmtDV->execute([':id' => $id]);
    $dichVuDiKem = $stmtDV->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $dichVuDiKem = [];
}

// ── Đánh giá (đồng bộ trung thực theo DANHGIA hợp lệ sau lưu trú, tách bạch thang 1–5 và 1–10) ──
$dgScaleSelect = boDanhGiaHasScaleColumn($db) ? ', dg.Thang_Diem' : '';
$dgValidWhere  = boBuildValidReviewSqlPredicate('dg', 'dp');
$stmtDG = $db->prepare("
    SELECT dg.So_Diem{$dgScaleSelect}, dg.Ma_Dat_Phong, dg.Trang_Thai, dg.Tieu_De, dg.Noi_Dung, dg.Ngay_Tao,
           dp.Trang_Thai_Dat_Phong,
           COALESCE(nd.Ho_Ten, 'Khách ẩn danh') AS Ho_Ten
    FROM   DANHGIA dg
    LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dg.Ma_Nguoi_Dung
    LEFT JOIN DATPHONG dp  ON dp.Ma_Dat_Phong  = dg.Ma_Dat_Phong
    WHERE  dg.Ma_Khach_San = :id
      AND  {$dgValidWhere}
    ORDER  BY dg.Ngay_Tao DESC
    LIMIT  10
");
$stmtDG->execute([':id' => $id]);
$danhGia = $stmtDG->fetchAll();
$hotelRatingSummary = boFetchHotelRatingSummaries($db, [$id])[$id] ?? boSummarizeHotelReviews($danhGia);

// ── Loại phòng (sửa lỗi biến undefined $rawGuests và hỗ trợ cả auto/manual room_mode) ─
$danhSachPhong = [];
if ($guests >= 1 && $children >= 0) {
    $stmtLP = $db->prepare("
        SELECT lp.*,
               (SELECT alp.Duong_Dan_Anh
                FROM   ANH_LOAI_PHONG alp
                WHERE  alp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND alp.La_Anh_Chinh = 1
                ORDER  BY alp.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Phong,
               (SELECT alp.Mo_Ta
                FROM   ANH_LOAI_PHONG alp
                WHERE  alp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND alp.La_Anh_Chinh = 1
                ORDER  BY alp.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Phong_Mo_Ta
        FROM   LOAI_PHONG lp
        WHERE  lp.Ma_Khach_San        = :id
          AND  lp.Trang_Thai          = 'active'
          AND  (
                 (lp.So_Nguoi_Lon_Toi_Da IS NOT NULL AND lp.So_Nguoi_Lon_Toi_Da > 0)
                 OR lp.Trang_Thai_Mo_Ban = 'tham_khao'
               )
          AND  (lp.So_Tre_Em_Toi_Da IS NULL OR lp.So_Tre_Em_Toi_Da >= 0)
        ORDER  BY lp.Ma_Loai_Phong ASC
    ");
    $stmtLP->execute([':id' => $id]);
    $rawRoomsList = $stmtLP->fetchAll();

    // [BC176] Tải cấu hình giường cấu trúc & vai trò ảnh phòng theo lô (0 N+1)
    $rawRoomIdsDetail = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $rawRoomsList);
    $detailRoomBedsMap = function_exists('boGetRoomBedConfigsBatch')
        ? boGetRoomBedConfigsBatch($db, $rawRoomIdsDetail)
        : [];
    $detailRoomImgRoles = function_exists('boGetImageRolesBatch')
        ? boGetImageRolesBatch($db, array_column($rawRoomsList, 'Anh_Phong'))
        : [];
    foreach ($rawRoomsList as &$rrInit) {
        $rrId = (int)$rrInit['Ma_Loai_Phong'];
        $bCfgInit = $detailRoomBedsMap[$rrId] ?? null;
        $rrInit['_bed_config']     = $bCfgInit;
        $rrInit['_bed_tags']       = function_exists('boBuildRoomBedTags') ? boBuildRoomBedTags($rrInit, $bCfgInit) : [];
        $rrInit['_bed_summary_vi'] = function_exists('boFormatRoomBedSummaryVi')
            ? boFormatRoomBedSummaryVi($rrInit, $bCfgInit, false)
            : trim((string)($rrInit['Loai_Giuong'] ?? ''));
        $rrInit['_img_role_note']  = function_exists('boLookupImageRoleNote')
            ? boLookupImageRoleNote($rrInit['Anh_Phong'] ?? null, $detailRoomImgRoles)
            : '';
        $rrInit['_matches_bed_filter'] = (!empty($bedTypes) && !empty(array_intersect($bedTypes, $rrInit['_bed_tags'])));
    }
    unset($rrInit);

    // Đánh giá tổ hợp phòng tối ưu (single / multi homogeneous / multi heterogeneous) bằng bộ giải dùng chung
    $detailActiveEval = (!$isReferenceHotel && !empty($rawRoomsList))
        ? evaluateHotelForDemand($db, $ks, $rawRoomsList, $demand)
        : null;

    // Đồng bộ kiểm tra sức chứa, tồn phòng và giá nhiều đêm cho từng loại phòng
    $minValidStayAvg = null;
    $hotelHasMultipleRoomTypes = (count($rawRoomsList) >= 2);
    $bookableCartRoomCount = 0;
    $hasAnyAvailableRoomNow = false;
    foreach ($rawRoomsList as $phongItem) {
        $ridItem = (int)$phongItem['Ma_Loai_Phong'];
        $isRefModeItem = (($phongItem['Trang_Thai_Mo_Ban'] ?? '') === 'tham_khao');
        $hasAdultsItem = isset($phongItem['So_Nguoi_Lon_Toi_Da'])
            && $phongItem['So_Nguoi_Lon_Toi_Da'] !== ''
            && (int)$phongItem['So_Nguoi_Lon_Toi_Da'] > 0;
        $rawCItem = $phongItem['So_Tre_Em_Toi_Da'] ?? null;
        $childUnverifiedItem = ($rawCItem === null || $rawCItem === '');
        $maxCItem = $childUnverifiedItem ? 0 : max(0, (int)$rawCItem);
        $effCItem = $childUnverifiedItem ? 0 : $maxCItem;

        // [BC178] Đánh giá 4 trạng thái thống nhất cho từng loại phòng (KHÔNG bịa child=2 hay adult=1/2)
        $metaItem = boExtractRoomCapacityMeta($phongItem);
        $fitSingleItem = boClassifyRoomCapacityFit($phongItem, $guests, $children, 1);
        $autoRoomsNeeded = $fitSingleItem['min_rooms_verified']
            ?? $fitSingleItem['min_rooms_conditional']
            ?? 1;
        $effRooms = ($roomMode === 'auto') ? max(1, (int)$autoRoomsNeeded) : max(1, (int)$roomsDisplayVal);
        $fitItem = boClassifyRoomCapacityFit($phongItem, $guests, $children, $effRooms);
        $badgeItem = boFormatRoomCapacityBadgeVi($fitItem, true);

        // Phòng tham_khao hoặc chưa mở bán: hiển thị trung thực 4 trạng thái, KHÔNG mở đặt ngay
        if ($isRefModeItem || ($phongItem['Trang_Thai_Mo_Ban'] ?? '') !== 'mo_ban') {
            $phongItem['Phong_Con_Trong']         = 0;
            $phongItem['Avail_Info']              = ['available' => false, 'min_available' => 0, 'reason' => 'reference_only'];
            $phongItem['Cap_Info']                = [
                'available'           => ($fitItem['state'] === BO_CAP_VERIFIED_FIT),
                'reason'              => $fitItem['reason_code'],
                'max_adults_per_room' => $fitItem['max_adults'],
                'min_rooms_needed'    => $fitItem['min_rooms_verified'] ?? $fitItem['min_rooms_conditional'] ?? $effRooms,
            ];
            $phongItem['Cap_Fit']                 = $fitItem;
            $phongItem['Cap_Badge']               = $badgeItem;
            $phongItem['Price_Calc']              = ['ok' => false, 'avg_nightly_price' => 0.0, 'room_total' => 0.0];
            $phongItem['Effective_Rooms_Needed']  = $effRooms;
            $phongItem['Verified_Contract']       = false;
            $phongItem['Verified_Pay_Policy_Txt'] = '';
            $phongItem['Gia_Hien_Tai']            = 0.0;
            $phongItem['Tong_Tien_Phong']         = 0.0;
            $phongItem['One_Room_Total']          = 0.0;
            $phongItem['Max_Adults_Per_Room']     = $fitItem['max_adults'];
            $phongItem['Max_Children_Per_Room']   = $fitItem['max_children'];
            $phongItem['Multi_Room_Eligible']     = false;
            $phongItem['Reference_Display_Only']  = true;
            $phongItem['So_Dem_Luu_Tru']          = $soDem;
            $danhSachPhong[] = $phongItem;
            continue;
        }

        if ($fitItem['max_adults'] === null) {
            continue;
        }
        $maxAItem = (int)$fitItem['max_adults'];

        $capInfo = checkRoomCapacity($phongItem, $guests, $effRooms, $children);
        // Đồng bộ chặt với boClassifyRoomCapacityFit() (bắt buộc kiểm tra cả Tong_Suc_Chua_Toi_Da)
        $capInfo['available']           = ($fitItem['state'] === BO_CAP_VERIFIED_FIT);
        $capInfo['max_adults_per_room'] = $maxAItem;
        $capInfo['min_rooms_needed']    = $fitItem['min_rooms_verified'] ?? $effRooms;
        $multiEligibleItem   = false;
        $oneRoomTotalVal     = 0.0;
        $isBookableRoomItem  = ($hasVerifiedCommercialContract && (($phongItem['Trang_Thai_Mo_Ban'] ?? '') === 'mo_ban'));

        if ($fitItem['state'] !== BO_CAP_VERIFIED_FIT) {
            // [WR-BOOK-002] Nếu khách sạn thương mại có 2+ loại phòng mo_ban: cho phép ghép nhiều loại phòng trong giỏ (KHÔNG bịa child=2!)
            if ($isBookableRoomItem && $hotelHasMultipleRoomTypes) {
                $availInfo = checkRoomAvailability($db, $ridItem, $checkinDisplay, $checkoutDisplay, 1);
                $priceCalc = calculateMultiNightRoomPrice($db, $ridItem, $checkinDisplay, $checkoutDisplay, 1);
                if (!empty($availInfo['available']) && !empty($priceCalc['ok'])) {
                    $multiEligibleItem = true;
                    $oneRoomTotalVal   = (float)$priceCalc['one_room_total'];
                }
            } else {
                continue;
            }
        } else {
            $availInfo = $isBookableRoomItem
                ? checkRoomAvailability($db, $ridItem, $checkinDisplay, $checkoutDisplay, $effRooms)
                : ['available' => false, 'min_available' => 0, 'reason' => 'unverified_contract'];
            $priceCalc = $isBookableRoomItem
                ? calculateMultiNightRoomPrice($db, $ridItem, $checkinDisplay, $checkoutDisplay, $effRooms)
                : ['ok' => false, 'avg_nightly_price' => 0.0, 'room_total' => 0.0];
            if ($isBookableRoomItem && !empty($priceCalc['ok'])) {
                $oneRoomTotalVal = (float)($priceCalc['one_room_total'] ?? 0);
                if ((int)($availInfo['min_available'] ?? 0) > 0) {
                    $multiEligibleItem = true;
                }
            }
        }

        $phongItem['Phong_Con_Trong']         = (int)($availInfo['min_available'] ?? 0);
        $phongItem['Avail_Info']              = $availInfo;
        $phongItem['Cap_Info']                = $capInfo;
        $phongItem['Cap_Fit']                 = $fitItem;
        $phongItem['Cap_Badge']               = $badgeItem;
        $phongItem['Price_Calc']              = $priceCalc;
        $phongItem['Effective_Rooms_Needed']  = $effRooms;
        $phongItem['Verified_Contract']       = $isBookableRoomItem;
        $phongItem['Verified_Pay_Policy_Txt'] = $isBookableRoomItem ? $verifiedPayPolicyText : '';
        $phongItem['Gia_Hien_Tai']            = ($isBookableRoomItem && !empty($priceCalc['ok'])) ? (float)$priceCalc['avg_nightly_price'] : 0.0;
        $phongItem['Tong_Tien_Phong']         = ($isBookableRoomItem && !empty($priceCalc['ok'])) ? (float)$priceCalc['room_total'] : 0.0;
        $phongItem['One_Room_Total']          = $oneRoomTotalVal;
        $phongItem['Max_Adults_Per_Room']     = $maxAItem;
        $phongItem['Max_Children_Per_Room']   = $fitItem['effective_children'];
        $phongItem['Multi_Room_Eligible']     = $multiEligibleItem;
        $phongItem['So_Dem_Luu_Tru']          = $soDem;
        if ($multiEligibleItem) {
            $bookableCartRoomCount++;
            $hasAnyAvailableRoomNow = true;
        }
        if ($isBookableRoomItem && !empty($priceCalc['ok']) && !empty($availInfo['available'])) {
            $hasAnyAvailableRoomNow = true;
            $avgP = (float)$priceCalc['avg_nightly_price'];
            if ($minValidStayAvg === null || $avgP < $minValidStayAvg) {
                $minValidStayAvg = $avgP;
            }
        }
        $danhSachPhong[] = $phongItem;
    }
    $enableMultiRoomCart = ($hasVerifiedCommercialContract && $bookableCartRoomCount >= 2);
    if ($minValidStayAvg !== null) {
        $giaThapNhat = $minValidStayAvg;
    }
    usort($danhSachPhong, function ($a, $b) {
        $pa = (float)($a['Gia_Hien_Tai'] ?? 0);
        $pb = (float)($b['Gia_Hien_Tai'] ?? 0);
        if ($pa <= 0 && $pb > 0) return 1;
        if ($pb <= 0 && $pa > 0) return -1;
        return $pa <=> $pb;
    });

    // Xếp hạng các hạng phòng hợp lệ thuộc đúng khách sạn bằng một lần gọi Hybrid.
    $roomHybrid = rankHotelsWithHybrid(
        array_map(function ($room) use ($id) {
            return [
                'Ma_Khach_San' => $id,
                'Ma_Loai_Phong' => (int)$room['Ma_Loai_Phong'],
                'Ten_Khach_San' => '',
                'Ten_Tinh_Thanh' => '',
            ];
        }, $danhSachPhong),
        [
            'checkin' => $checkinDisplay, 'checkout' => $checkoutDisplay,
            'adults' => $guests, 'children' => $children, 'rooms' => $rooms, 'room_mode' => $roomMode,
            'bed_types' => $bedTypes, 'bed_mode' => $bedMode,
            // Đã cố định hotel_id ở SQL; không gửi tên tỉnh chưa canonical để tránh
            // loại nhầm toàn bộ room reference khi API không nhận alias địa phương.
            'city' => '',
            'mode' => (($ks['Trang_Thai'] ?? 'active') === 'reference') ? 'reference' : 'auto',
            'dest_lat' => $destState['dest_lat'] ?? null, 'dest_lng' => $destState['dest_lng'] ?? null,
        ]
    );
    // API trả recommendation theo room_type_id; áp dụng thứ tự Hybrid cho đúng các phòng thuộc khách sạn.
    $roomHybridActive = !empty($roomHybrid['active']);
    if ($roomHybridActive) {
        foreach ($danhSachPhong as &$room) {
            $rec = $roomHybrid['items'][(int)$room['Ma_Loai_Phong']] ?? null;
            $room['_hybrid_score'] = $rec ? (float)($rec['hybrid_score'] ?? $rec['diem_tong_hop'] ?? 0) : null;
            $room['_hybrid_reason'] = $rec ? (string)($rec['reason'] ?? $rec['ly_do_goi_y'] ?? 'Đáp ứng điều kiện lưu trú đã chọn.') : '';
        }
        unset($room);
        usort($danhSachPhong, function ($a, $b) {
            if ($a['_hybrid_score'] === null && $b['_hybrid_score'] !== null) return 1;
            if ($b['_hybrid_score'] === null && $a['_hybrid_score'] !== null) return -1;
            return (float)($b['_hybrid_score'] ?? 0) <=> (float)($a['_hybrid_score'] ?? 0);
        });
    }
}

// Tiện nghi từng phòng
$tienNghiPhong = [];
if (!empty($danhSachPhong)) {
    $roomIds = array_column($danhSachPhong, 'Ma_Loai_Phong');
    $ph = implode(',', array_fill(0, count($roomIds), '?'));
    $stmtRTN = $db->prepare("
        SELECT lpt.Ma_Loai_Phong, t.Ten_Tien_Nghi, t.Icon
        FROM   LOAI_PHONG_TIENNGHI lpt
        JOIN   TIENNGHI t ON t.Ma_Tien_Nghi = lpt.Ma_Tien_Nghi
        WHERE  lpt.Ma_Loai_Phong IN ($ph) AND t.Trang_Thai = 'active'
    ");
    $stmtRTN->execute($roomIds);
    foreach ($stmtRTN->fetchAll() as $row) {
        $tienNghiPhong[$row['Ma_Loai_Phong']][] = $row;
    }
}

// [WR-SRCH-013] Nếu khách sạn thương mại hết phòng (hoặc không có hạng phòng khả dụng) cho ngày đã chọn:
// tự động tìm tối đa 3 khung ngày thay thế (+1/+2/+7 ngày) tại cùng KS & tối đa 4 khách sạn thay thế còn phòng trống thực tế (PHONG_TON > 0)
$soldOutAltDates  = [];
$soldOutAltHotels = [];
if (!$isReferenceHotel && $hasActiveRoomsInDb && empty($hasAnyAvailableRoomNow)) {
    try {
        // 1) Đề xuất ngày thay thế còn phòng tại cùng khách sạn
        $activeRidsThisHotel = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $rawRoomsList ?? []);
        if (!empty($activeRidsThisHotel) && $hasVerifiedCommercialContract) {
            foreach ([1, 2, 7] as $shiftDays) {
                $altCi = date('Y-m-d', strtotime($checkinDisplay . ' +' . $shiftDays . ' days'));
                $altCo = date('Y-m-d', strtotime($altCi . ' +' . max(1, $soDem) . ' days'));
                $bestAltPrice = null;
                $altAvailRoomName = '';
                foreach ($rawRoomsList as $rAlt) {
                    $ridAlt = (int)$rAlt['Ma_Loai_Phong'];
                    $avAlt = checkRoomAvailability($db, $ridAlt, $altCi, $altCo, 1);
                    if (!empty($avAlt['available'])) {
                        $prAlt = calculateMultiNightRoomPrice($db, $ridAlt, $altCi, $altCo, 1);
                        if (!empty($prAlt['ok'])) {
                            $avgPAlt = (float)$prAlt['avg_nightly_price'];
                            if ($bestAltPrice === null || $avgPAlt < $bestAltPrice) {
                                $bestAltPrice = $avgPAlt;
                                $altAvailRoomName = (string)$rAlt['Ten_Loai_Phong'];
                            }
                        }
                    }
                }
                if ($bestAltPrice !== null) {
                    $soldOutAltDates[] = [
                        'checkin'   => $altCi,
                        'checkout'  => $altCo,
                        'room_name' => $altAvailRoomName,
                        'avg_price' => $bestAltPrice,
                        'url'       => BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query(array_filter([
                            'id'       => $id,
                            'checkin'  => $altCi,
                            'checkout' => $altCo,
                            'guests'   => $guests,
                            'children' => $children > 0 ? $children : '',
                            'room_mode'=> $roomMode,
                            'rooms'    => $roomMode === 'manual' ? $roomsDisplayVal : '',
                        ], static fn($v) => $v !== '')) . '#rooms',
                    ];
                }
            }
        }

        // 2) Đề xuất tối đa 4 khách sạn thay thế còn phòng trống thực tế (ưu tiên cùng tỉnh/thành)
        $stAltH = $db->prepare("
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.So_Sao, k.Dia_Chi, k.Ma_Tinh_Thanh,
                   tt.Ten_Tinh_Thanh,
                   (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1 ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Chinh
            FROM   KHACHSAN k
            JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            JOIN   DOITAC dt     ON dt.Ma_Doi_Tac    = k.Ma_Doi_Tac
            WHERE  k.Ma_Khach_San <> :cur_id
              AND  k.Trang_Thai = 'active'
              AND  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
              AND  dt.Trang_Thai_Xac_Minh = 'da_xac_minh'
              AND  dt.Duoc_Phep_Nhan_Booking = 1
            ORDER  BY (k.Ma_Tinh_Thanh = :same_tinh) DESC, k.So_Sao DESC, k.Ma_Khach_San ASC
            LIMIT  10
        ");
        $stAltH->execute([':cur_id' => $id, ':same_tinh' => (int)($ks['Ma_Tinh_Thanh'] ?? 0)]);
        $altHotelCandidates = $stAltH->fetchAll(PDO::FETCH_ASSOC);
        // [BC178 PERF-N1-02] Tải theo lô tồn phòng & đơn giá cho tối đa 10 KS ứng viên trong 3 truy vấn IN(...)
        $altHotelIdsBatch = array_map(static fn($r) => (int)$r['Ma_Khach_San'], $altHotelCandidates);
        $altRatesBatch = function_exists('boBatchLoadAlternativeHotelRates')
            ? boBatchLoadAlternativeHotelRates($db, $altHotelIdsBatch, $checkinDisplay, $checkoutDisplay)
            : [];
        foreach ($altHotelCandidates as $ah) {
            if (count($soldOutAltHotels) >= 4) break;
            $ahId = (int)$ah['Ma_Khach_San'];
            if (!isset($altRatesBatch[$ahId])) {
                continue;
            }
            $minAhPrice = (float)$altRatesBatch[$ahId]['min_price'];
            $minAhAvail = (int)$altRatesBatch[$ahId]['min_avail'];
            $soldOutAltHotels[] = [
                'hotel_id'  => $ahId,
                'name'      => (string)$ah['Ten_Khach_San'],
                'stars'     => (int)($ah['So_Sao'] ?? 0),
                'city'      => (string)($ah['Ten_Tinh_Thanh'] ?? ''),
                'address'   => (string)($ah['Dia_Chi'] ?? ''),
                'image'     => imageUrlKhachSan($ah['Anh_Chinh'] ?? null, (string)$ah['Ten_Khach_San'], (string)($ah['Ten_Tinh_Thanh'] ?? '')),
                'min_price' => $minAhPrice,
                'min_avail' => $minAhAvail,
                'url'       => BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query(array_filter([
                    'id'       => $ahId,
                    'checkin'  => $checkinDisplay,
                    'checkout' => $checkoutDisplay,
                    'guests'   => $guests,
                    'children' => $children > 0 ? $children : '',
                    'rooms'    => $roomsDisplayVal,
                ], static fn($v) => $v !== '')) . '#rooms',
            ];
        }
    } catch (Throwable $e) {
        $soldOutAltDates  = [];
        $soldOutAltHotels = [];
    }
}

$pageTitle = e($ks['Ten_Khach_San']) . ' – ' . SITE_NAME;
$pageDesc  = e($ks['Mo_Ta_Ngan'] ?? '');

include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/css/detail-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/detail-tvlk.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/map-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/map-tvlk.css') ?>">
<style>
.tvd-tabs-wrap { max-width: 100%; overflow: hidden; }
.tvd-tabs-wrap .container { position: relative; }
.bo-trip-context-bar { display: none !important; }
.tvd-tabs {
    display: flex;
    flex-wrap: nowrap;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
    white-space: nowrap;
    max-width: 100%;
    padding-right: 24px;
}
.tvd-tabs::-webkit-scrollbar { display: none; }
.tvd-tab { flex: 0 0 auto; white-space: nowrap; }
.tvd-tab.active, .tvd-breadcrumb a, .tvd-addr i, .tvd-addr a { color: var(--bo-primary, #0064D2); }
.tvd-tab.active { border-bottom-color: var(--bo-primary, #0064D2); }
.tvd-rating-badge { background: var(--bo-primary, #0064D2); }
.tvd-icon-btn { white-space: nowrap; flex-shrink: 0; }
.tvd-price-val, .tvd-rcard__price { font-variant-numeric: tabular-nums; color: var(--bo-cta-text, #C2410C); }
.tvd-gallery--single { height: auto !important; aspect-ratio: 16 / 9; max-height: 460px; }
.tvd-rcard__img-wrap { aspect-ratio: 4 / 3; height: auto !important; overflow: hidden; }
.tvd-rcard__img-wrap img { width: 100%; height: 100%; object-fit: cover; object-position: center; }
.tvd-room__img { width: 100%; aspect-ratio: 4 / 3; height: auto !important; object-fit: cover; object-position: center; }
.bo-gallery-caption {
    margin-top: 8px;
    font-size: 12px;
    color: var(--bo-text-muted, #475569);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px 14px;
    line-height: 1.45;
}
.bo-gallery-caption a { color: var(--bo-primary, #0064D2); text-decoration: underline; }
.bo-bed-spec { display: inline-flex; align-items: center; flex-wrap: wrap; gap: 5px; }
.bo-bed-icons { display: inline-flex; align-items: center; gap: 3px; color: var(--bo-primary, #0064D2); }
.bo-bed-glyph { font-size: 12px; position: relative; display: inline-flex; align-items: center; }
.bo-bed-glyph--single { font-size: 11px; }
.bo-bed-glyph--king .bo-bed-glyph__sup { font-size: 7.5px; color: #D97706; margin-left: -3px; margin-top: -7px; }
.bo-media-illus-note { display: inline-block; margin-top: 6px; padding: 3px 8px; border-radius: 6px; background: #F1F5F9; color: #475569; font-size: 11px; font-weight: 500; line-height: 1.35; }
@media (max-width: 640px) {
    .tvd-tabs-wrap .container { padding-left: 12px; padding-right: 12px; }
    .tvd-tabs-wrap .container::after {
        content: "";
        position: absolute;
        top: 0;
        right: 12px;
        bottom: 1px;
        width: 42px;
        pointer-events: none;
        background: linear-gradient(to right, rgba(255,255,255,0) 0%, rgba(255,255,255,0.85) 55%, rgba(255,255,255,1) 100%);
    }
    .tvd-tabs { gap: 2px; padding-right: 40px; }
    .tvd-tab { padding: 11px 10px; font-size: 13px; min-height: 44px; }
}
.tvd-services-sub {
    margin: -6px 0 14px;
    font-size: 13px;
    color: #475569;
    display: flex;
    align-items: center;
    gap: 6px;
}
.tvd-services-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
    gap: 10px;
}
.tvd-service-item {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 11px 13px;
    background: #f8fafc;
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-width: 0;
}
.tvd-service-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px;
}
.tvd-service-name {
    font-size: 13.5px;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.35;
}
.tvd-service-badge {
    font-size: 11px;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 999px;
    white-space: nowrap;
    flex-shrink: 0;
}
.tvd-service-badge--inc { background: #ede9fe; color: #5b21b6; }
.tvd-service-badge--free { background: #dcfce7; color: #166534; }
.tvd-service-badge--paid { background: #e0f2fe; color: #0369a1; }
.tvd-service-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-size: 12.5px;
    color: #475569;
    flex-wrap: wrap;
}
.tvd-service-price { font-weight: 700; color: #0f172a; }
.tvd-service-note { font-size: 11.5px; color: #64748b; }
.tvd-service-desc { font-size: 12px; color: #64748b; line-height: 1.45; margin: 0; }
</style>

<div class="tvd-page">

<!-- ═══ BREADCRUMB ══════════════════════════════════════════════════════════ -->
<div class="tvd-breadcrumb-bar">
    <div class="container">
        <?php
        $bcLoaiHinh = trim((string)($ks['Loai_Hinh'] ?? 'Khách sạn'));
        $bcKsParams = appendDestinationParamsToArray(['loai_hinh' => $bcLoaiHinh], $destState);
        $bcKsUrl    = BASE_URL . 'khach-san.php?' . http_build_query($bcKsParams);
        ?>
        <nav class="tvd-breadcrumb" aria-label="Breadcrumb">
            <a href="<?= BASE_URL ?>">Trang chủ</a>
            <span>/</span>
            <a href="<?= e($bcKsUrl) ?>"><?= e($bcLoaiHinh) ?></a>
            <?php if (!empty($ks['Ten_Tinh_Thanh'])): ?>
            <span>/</span>
            <a href="<?= BASE_URL ?>tim-kiem.php?keyword=<?= urlencode($ks['Ten_Tinh_Thanh']) ?>"><?= e($ks['Ten_Tinh_Thanh']) ?></a>
            <?php endif; ?>
            <span>/</span>
            <span class="bc-current"><?= e($ks['Ten_Khach_San']) ?></span>
        </nav>
    </div>
</div>

<!-- ═══ HEADER & GALLERY MOSAIC ═════════════════════════════════════════════ -->
<div class="tvd-hero-wrap">
    <div class="container">
        <div class="tvd-header-row">
            <div class="tvd-title-col">
                <div class="tvd-badges-top">
                    <?php if (!empty($ks['Loai_Hinh'])): ?>
                    <span class="tvd-type-pill"><?= e($ks['Loai_Hinh']) ?></span>
                    <?php endif; ?>
                    <span class="tvd-stars" aria-label="<?= (int)($ks['So_Sao'] ?? 0) ?> sao">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                        <i class="fa-solid fa-star <?= $i <= (int)($ks['So_Sao'] ?? 0) ? 'star--on' : 'star--off' ?>"></i>
                        <?php endfor; ?>
                    </span>
                </div>
                <h1 class="tvd-hotel-name"><?= e($ks['Ten_Khach_San']) ?></h1>
                <p class="tvd-addr">
                    <i class="fa-solid fa-location-dot"></i>
                    <span><?= e($ks['Dia_Chi'] ?? '') ?></span>
                    <?php if (!empty($ks['Ten_Tinh_Thanh'])): ?>
                    · <a href="<?= BASE_URL ?>tim-kiem.php?keyword=<?= urlencode($ks['Ten_Tinh_Thanh']) ?>"><?= e($ks['Ten_Tinh_Thanh']) ?></a>
                    <?php endif; ?>
                </p>
                <?php if ($isEstimatedCoord): ?>
                <div class="tvd-dist-pill" id="detailHeaderEstimatedCoordBadge" data-estimated-coords="1" style="background:#fef3c7;border:1px solid #fcd34d;color:#92400e">
                    <i class="fa-solid fa-location-crosshairs"></i>
                    <span><strong>Vị trí ước lượng theo khu vực</strong> (tọa độ mang tính tham khảo theo khu vực — không đo khoảng cách chính xác)</span>
                </div>
                <?php elseif (($ks['Khoang_Cach_Km'] ?? null) !== null && ($ks['Trang_Thai_Khoang_Cach'] ?? '') === 'valid'):
                    $isRoadHdr = (($ks['Loai_Khoang_Cach'] ?? 'straight_line') === 'road');
                ?>
                <div class="tvd-dist-pill" id="detailHeaderDistanceBox" title="<?= e($ks['Nhan_Loai_Khoang_Cach'] ?? 'Khoảng cách đường chim bay (Haversine) — không phải quãng đường di chuyển đường bộ') ?>">
                    <i class="fa-solid <?= $isRoadHdr ? 'fa-road' : 'fa-compass' ?>" aria-hidden="true"></i>
                    <span>Cách điểm đến đã chọn: <strong><?= e($ks['Nhan_Khoang_Cach']) ?></strong><?= $isRoadHdr ? ' (đường bộ)' : ' (đường chim bay)' ?></span>
                </div>
                <?php endif; ?>
                <?php if (!$isReferenceHotel && !empty($hotelRatingSummary['has_reviews'])): ?>
                <div class="tvd-rating-inline" <?= !empty($hotelRatingSummary['scale_note']) ? 'title="' . e($hotelRatingSummary['scale_note']) . '"' : '' ?>>
                    <span class="tvd-rating-badge" id="tvdHdrRatingScore"><?= e($hotelRatingSummary['formatted_score']) ?></span>
                    <strong id="tvdHdrRatingLabel"><?= e($hotelRatingSummary['primary_label']) ?></strong>
                    <span id="tvdHdrRatingCount" style="color:#64748b;font-size:13px">(<?= number_format((int)$hotelRatingSummary['total_count']) ?> đánh giá)</span>
                </div>
                <?php elseif (!$isReferenceHotel): ?>
                <div class="tvd-rating-inline tvd-rating-inline--unrated" style="color:#64748b;font-size:13px;font-weight:600">
                    <i class="fa-regular fa-star" aria-hidden="true"></i>
                    <span>Chưa có đánh giá sau lưu trú</span>
                </div>
                <?php endif; ?>
            </div>

            <div class="tvd-action-col">
                <div class="tvd-quick-btns" aria-label="Thao tác khách sạn">
                    <button type="button" class="tvd-icon-btn <?= $isHotelFavorite ? 'is-favorite' : '' ?>" id="hotelFavoriteButton" data-hotel-id="<?= (int)$id ?>" data-login="<?= function_exists('isLoggedIn') && isLoggedIn() ? '1' : '0' ?>" aria-pressed="<?= $isHotelFavorite ? 'true' : 'false' ?>" title="Lưu khách sạn">
                        <i class="<?= $isHotelFavorite ? 'fa-solid' : 'fa-regular' ?> fa-heart"></i><span><?= $isHotelFavorite ? 'Đã lưu' : 'Yêu thích' ?></span>
                    </button>
                    <button type="button" class="tvd-icon-btn" id="hotelShareButton" title="Sao chép liên kết khách sạn">
                        <i class="fa-solid fa-share-nodes"></i><span>Chia sẻ</span>
                    </button>
                </div>
                <div class="tvd-price-cta">
                    <div class="tvd-price-meta">
                        <?php if (!$hasActiveRoomsInDb): ?>
                        <span class="tvd-price-lbl">Trạng thái đặt phòng</span>
                        <span class="tvd-price-confirm">Chưa mở đặt trực tuyến · Liên hệ đối tác</span>
                        <?php elseif (!$isReferenceHotel && $giaThapNhat > 0): ?>
                        <span class="tvd-price-lbl">Giá/phòng/đêm từ</span>
                        <span class="tvd-price-val"><?= formatPrice($giaThapNhat) ?></span>
                        <?php else: ?>
                        <span class="tvd-price-lbl">Trạng thái giá</span>
                        <span class="tvd-price-confirm">Chưa có giá cho ngày đã chọn</span>
                        <?php endif; ?>
                    </div>
                    <a href="#rooms" class="tvd-btn-orange scroll-to-rooms">
                        <i class="fa-solid <?= !$hasActiveRoomsInDb ? 'fa-paper-plane' : 'fa-door-open' ?>"></i>
                        <?= !$hasActiveRoomsInDb ? 'Liên hệ tư vấn' : 'Chọn phòng' ?>
                    </a>
                </div>
            </div>
        </div>

        <!-- Mosaic Gallery: 1 ảnh chính + tối đa 4 ảnh phụ (tận dụng ảnh phòng nếu ảnh chính KS chỉ có 1 ảnh để giữ bố cục OTA cân đối) -->
        <?php
        $totalPhotos = count($galleryItems);
        $mosaicItems = array_slice($galleryItems, 0, 5);
        $mosaicMain  = $mosaicItems[0] ?? ['url' => $galleryUrls[0], 'label' => ($ks['Ten_Khach_San'] ?? 'Khách sạn')];
        $mosaicSubs  = array_slice($mosaicItems, 1, 4);
        $subCount    = count($mosaicSubs);
        $subGridClass = $subCount > 0 ? 'tvd-gallery__subs tvd-gallery__subs--' . $subCount : '';
        ?>
        <div class="tvd-gallery <?= $subCount === 0 ? 'tvd-gallery--single' : '' ?>" id="hotelGallery">
            <div class="tvd-gallery__main" id="tvdMainGalleryTouch" data-open-gallery="0" role="button" tabindex="0" aria-label="Xem ảnh lớn <?= e($ks['Ten_Khach_San']) ?>">
                <img src="<?= e($mosaicMain['url']) ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" id="galleryMainImg" loading="eager" fetchpriority="high" decoding="async" width="1200" height="750">
                <span class="tvd-mobile-counter" id="tvdMobileCounter">1 / <?= $totalPhotos ?></span>
            </div>
            <?php if ($subCount > 0): ?>
            <div class="<?= $subGridClass ?>">
                <?php foreach ($mosaicSubs as $sIdx => $subItem): ?>
                <div class="tvd-gallery__sub" data-open-gallery="<?= $sIdx + 1 ?>" role="button" tabindex="0" aria-label="Xem ảnh <?= $sIdx + 2 ?> của <?= e($ks['Ten_Khach_San']) ?>">
                    <img src="<?= e($subItem['url']) ?>" alt="<?= e($subItem['label'] ?? (($ks['Ten_Khach_San'] ?? '') . ' - Ảnh ' . ($sIdx + 2))) ?>" loading="lazy" decoding="async" width="600" height="450">
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <button type="button" class="tvd-gallery-all-btn" data-open-gallery="0">
                <i class="fa-regular fa-images" aria-hidden="true"></i> Xem tất cả ảnh (<?= $totalPhotos ?>)
            </button>
        </div>
    </div>
</div>

<!-- ═══ STICKY TAB ĐIỀU HƯỚNG ══════════════════════════════════════════════ -->
<div class="tvd-tabs-wrap">
    <div class="container">
        <nav class="tvd-tabs" id="detailTabs" aria-label="Điều hướng chi tiết">
            <a href="#overview"  class="tvd-tab active" data-target="overview">Tổng quan</a>
            <a href="#location"  class="tvd-tab" data-target="location">Vị trí</a>
            <a href="#amenities" class="tvd-tab" data-target="amenities">Tiện nghi</a>
            <a href="#rooms"     class="tvd-tab" data-target="rooms">Phòng</a>
            <?php if (!empty($dichVuDiKem)): ?>
            <a href="#services"  class="tvd-tab" data-target="services">Dịch vụ</a>
            <?php endif; ?>
            <a href="#policies"  class="tvd-tab" data-target="policies">Chính sách</a>
            <?php if (!empty($danhGia) || !$isReferenceHotel): ?>
            <a href="#reviews"   class="tvd-tab" data-target="reviews">Đánh giá<?= !empty($danhGia) ? (' (' . (int)$hotelRatingSummary['total_count'] . ')') : '' ?></a>
            <?php endif; ?>
        </nav>
    </div>
</div>

<!-- ═══ NỘI DUNG CHÍNH 2 CỘT ═══════════════════════════════════════════════ -->
<div class="tvd-body">
    <div class="container">
        <div class="tvd-layout">
            <main class="tvd-main" id="detailMain">

                <!-- TỔNG QUAN (TRAVELOKA 3-COLUMN BENTO + MÔ TẢ) -->
                <?php
                // 1. Lọc chỉ lấy đánh giá TÍCH CỰC (>= 8/10 hoặc >= 4/5) cho khung nổi bật
                $ovPositiveReviews = [];
                foreach ($danhGia as $dgRow) {
                    $scRaw = (float)($dgRow['So_Diem'] ?? 0);
                    $scMax = (int)($dgRow['Thang_Diem'] ?? 5);
                    $sc10  = ($scMax === 10) ? $scRaw : ($scRaw * 2.0);
                    if ($sc10 < 8.0) continue;
                    $tsVal = strtotime((string)($dgRow['Ngay_Tao'] ?? '')) ?: time();
                    $diffSec = max(60, time() - $tsVal);
                    if ($diffSec < 3600) {
                        $timeAgo = max(1, (int)floor($diffSec / 60)) . ' phút trước';
                    } elseif ($diffSec < 86400) {
                        $timeAgo = (int)floor($diffSec / 3600) . ' giờ trước';
                    } elseif ($diffSec < 172800) {
                        $timeAgo = 'Hôm qua';
                    } else {
                        $timeAgo = min(30, (int)floor($diffSec / 86400)) . ' ngày trước';
                    }
                    $rawName = trim((string)($dgRow['Ho_Ten'] ?? 'Khách hàng'));
                    $ovPositiveReviews[] = [
                        'author'   => $rawName,
                        'score10'  => number_format($sc10, 1, ',', ''),
                        'title'    => trim((string)($dgRow['Tieu_De'] ?? '')),
                        'body'     => trim((string)($dgRow['Noi_Dung'] ?? '')),
                        'time_ago' => $timeAgo,
                    ];
                }
                $ovScore10Num = 0.0;
                $ovTotalRev = (int)($hotelRatingSummary['total_count'] ?? count($danhGia));
                if (!empty($hotelRatingSummary['has_reviews'])) {
                    $ovScore10Num = (float)($hotelRatingSummary['normalized_score_10'] ?? $hotelRatingSummary['primary_score'] ?? 0);
                }
                if ($ovScore10Num <= 0 && !empty($ovPositiveReviews)) {
                    $ovScore10Num = 9.0;
                }
                $ovScoreLabel = !empty($hotelRatingSummary['primary_label'])
                    ? (string)$hotelRatingSummary['primary_label']
                    : ($ovScore10Num >= 9.0 ? 'Tuyệt vời' : ($ovScore10Num >= 8.5 ? 'Ấn tượng' : 'Rất tốt'));

                // 2. Lấy tối đa 6 địa điểm lân cận theo tọa độ khách sạn cho cột "Trong khu vực"
                $ovNearbyList = [];
                $ovCoord = validateHotelCoordinates($ks['Vi_Do'] ?? null, $ks['Kinh_Do'] ?? null);
                if (!empty($ovCoord['valid']) && empty($ovCoord['is_null'])) {
                    $ovLat = (float)$ovCoord['vi_do'];
                    $ovLng = (float)$ovCoord['kinh_do'];
                    try {
                        $ovLmRows = $db->query("SELECT Ten_Dia_Danh, Loai_Dia_Danh, Vi_Do, Kinh_Do FROM DIA_DANH_DU_LICH WHERE Trang_Thai='active' AND Vi_Do IS NOT NULL AND Kinh_Do IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($ovLmRows as $lmR) {
                            $dKm = function_exists('haversineDistanceKm')
                                ? haversineDistanceKm($ovLat, $ovLng, (float)$lmR['Vi_Do'], (float)$lmR['Kinh_Do'])
                                : (6371.0 * 2.0 * asin(min(1.0, sqrt(pow(sin(deg2rad(((float)$lmR['Vi_Do'] - $ovLat) / 2.0)), 2) + cos(deg2rad($ovLat)) * cos(deg2rad((float)$lmR['Vi_Do'])) * pow(sin(deg2rad(((float)$lmR['Kinh_Do'] - $ovLng) / 2.0)), 2)))));
                            $ovNearbyList[] = [
                                'name'    => (string)$lmR['Ten_Dia_Danh'],
                                'dist_km' => round($dKm, 2),
                            ];
                        }
                        usort($ovNearbyList, static fn($a, $b) => $a['dist_km'] <=> $b['dist_km']);
                        $ovNearbyList = array_slice($ovNearbyList, 0, 6);
                    } catch (Throwable $e) {
                        $ovNearbyList = [];
                    }
                }
                ?>
                <section class="tvd-ov-section" id="overview">
                    <div class="tvd-ov-grid">
                        <!-- CỘT 1: ĐÁNH GIÁ TÍCH CỰC NỔI BẬT (TỰ CẬP NHẬT) -->
                        <div class="tvd-ov-card tvd-ov-card--reviews">
                            <div class="tvd-ov-rev-head">
                                <div class="tvd-ov-score-wrap">
                                    <span class="tvd-ov-score-big" id="tvdOvScoreBig"><?= number_format($ovScore10Num, 1, ',', '') ?></span><span class="tvd-ov-score-den">/10</span>
                                </div>
                                <div class="tvd-ov-score-meta">
                                    <div class="tvd-ov-score-lbl" id="tvdOvScoreLbl"><?= e($ovScoreLabel) ?></div>
                                    <a href="#reviews" class="tvd-ov-link" id="tvdOvRevCountLink"><?= number_format($ovTotalRev) ?> đánh giá <i class="fa-solid fa-chevron-right fa-2xs"></i></a>
                                </div>
                                <span class="tvd-ov-live-pill" title="Hệ thống tự động chọn lọc các đánh giá tích cực mới nhất">
                                    <span class="tvd-ov-live-dot"></span> Mới cập nhật
                                </span>
                            </div>

                            <div class="tvd-ov-subhead">Khách nói gì về kỳ nghỉ của họ</div>

                            <div class="tvd-ov-rev-list" id="tvdOvPosReviews"
                                 data-reviews="<?= e(json_encode($ovPositiveReviews, JSON_UNESCAPED_UNICODE)) ?>">
                                <?php foreach (array_slice($ovPositiveReviews, 0, 2) as $pr): ?>
                                <article class="tvd-ov-rev-item">
                                    <div class="tvd-ov-rev-top">
                                        <span class="tvd-ov-rev-author"><?= e($pr['author']) ?></span>
                                        <span class="tvd-ov-rev-time"><i class="fa-regular fa-clock"></i> <?= e($pr['time_ago']) ?></span>
                                        <span class="tvd-ov-rev-score"><i class="fa-solid fa-star"></i> <?= e($pr['score10']) ?> / 10</span>
                                    </div>
                                    <p class="tvd-ov-rev-text"><?= e(mb_substr($pr['body'] !== '' ? $pr['body'] : $pr['title'], 0, 118, 'UTF-8')) ?></p>
                                </article>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- CỘT 2: TRONG KHU VỰC -->
                        <div class="tvd-ov-card tvd-ov-card--area">
                            <div class="tvd-ov-card-head">
                                <h3>Trong khu vực</h3>
                                <a href="#location" class="tvd-ov-link" id="tvdOvOpenMapLink">Xem bản đồ <i class="fa-solid fa-chevron-right fa-2xs"></i></a>
                            </div>
                            <div class="tvd-ov-addr">
                                <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                                <span><?= e($ks['Dia_Chi'] ?? ($ks['Ten_Tinh_Thanh'] ?? '')) ?></span>
                            </div>
                            <div class="tvd-ov-area-tag">
                                <i class="fa-solid fa-compass" aria-hidden="true"></i>
                                <span>Khu vực thuận tiện di chuyển · <?= e($ks['Ten_Tinh_Thanh'] ?? '') ?></span>
                            </div>
                            <?php if (!empty($ovNearbyList)): ?>
                            <ul class="tvd-ov-poi-list">
                                <?php foreach ($ovNearbyList as $poi):
                                    $dStr = $poi['dist_km'] < 1.0
                                        ? ((int)round($poi['dist_km'] * 1000) . ' m')
                                        : (number_format($poi['dist_km'], 2, '.', '') . ' km');
                                ?>
                                <li>
                                    <span class="tvd-ov-poi-name"><i class="fa-solid fa-location-pin"></i> <?= e($poi['name']) ?></span>
                                    <span class="tvd-ov-poi-dist"><?= e($dStr) ?></span>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                        </div>

                        <!-- CỘT 3: TIỆN ÍCH CHÍNH -->
                        <div class="tvd-ov-card tvd-ov-card--ams">
                            <div class="tvd-ov-card-head">
                                <h3>Tiện ích chính</h3>
                                <a href="#amenities" class="tvd-ov-link">Xem thêm <i class="fa-solid fa-chevron-right fa-2xs"></i></a>
                            </div>
                            <ul class="tvd-ov-am-list">
                                <?php foreach (array_slice($tienNghiKS ?? [], 0, 8) as $tnMain): ?>
                                <li>
                                    <i class="fa-solid fa-check" aria-hidden="true"></i>
                                    <span><?= e($tnMain['Ten_Tien_Nghi']) ?></span>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <?php
                    $rawDesc = !empty($ks['Mo_Ta_Chi_Tiet']) ? (string)$ks['Mo_Ta_Chi_Tiet'] : (string)($ks['Mo_Ta_Ngan'] ?? '');
                    if ($rawDesc !== ''):
                        $cleanDesc = trim(html_entity_decode(strip_tags($rawDesc), ENT_QUOTES, 'UTF-8'));
                        $isLongDesc = mb_strlen($cleanDesc, 'UTF-8') > 240;
                    ?>
                    <div class="tvd-ov-desc-box">
                        <div class="tvd-desc-text <?= $isLongDesc ? 'is-clamped' : '' ?>" id="tvdDescText"><?= nl2br(e($cleanDesc)) ?></div>
                        <?php if ($isLongDesc): ?>
                        <button type="button" class="tvd-desc-toggle" id="tvdDescToggle" aria-expanded="false">Xem thêm <i class="fa-solid fa-chevron-right fa-2xs"></i></button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </section>
                <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                (function(){
                    // 1. Tự động luân chuyển & đồng bộ đánh giá TÍCH CỰC mới nhất mỗi 15 giây
                    var box = document.getElementById('tvdOvPosReviews');
                    var liveEndpoint = <?= json_encode(BASE_URL . 'ajax/hotel-reviews-live.php?hotel_id=' . (int)$id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                    if (box) {
                        try {
                            var list = JSON.parse(box.getAttribute('data-reviews') || '[]');
                            var idx = 0;
                            var lastTopId = (list[0] && list[0].id) ? list[0].id : 0;
                            function escH(s) {
                                return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
                            }
                            function renderPair(pair) {
                                box.style.opacity = '0.45';
                                setTimeout(function(){
                                    box.innerHTML = pair.map(function(pr){
                                        var txt = (pr.body || pr.title || '').slice(0, 118);
                                        return '<article class="tvd-ov-rev-item">'
                                            + '<div class="tvd-ov-rev-top">'
                                            + '<span class="tvd-ov-rev-author">' + escH(pr.author) + '</span>'
                                            + '<span class="tvd-ov-rev-time"><i class="fa-regular fa-clock"></i> ' + escH(pr.time_ago) + '</span>'
                                            + '<span class="tvd-ov-rev-score"><i class="fa-solid fa-star"></i> ' + escH(pr.score10) + ' / 10</span>'
                                            + '</div>'
                                            + '<p class="tvd-ov-rev-text">' + escH(txt) + '</p>'
                                            + '</article>';
                                    }).join('');
                                    box.style.opacity = '1';
                                }, 180);
                            }
                            function syncLiveReviews(rotate) {
                                fetch(liveEndpoint, { credentials: 'same-origin' })
                                    .then(function(r){ return r.ok ? r.json() : null; })
                                    .then(function(data){
                                        if (!data || !data.ok) return;
                                        if (data.has_reviews) {
                                            var elBig = document.getElementById('tvdOvScoreBig');
                                            var elLbl = document.getElementById('tvdOvScoreLbl');
                                            var elCnt = document.getElementById('tvdOvRevCountLink');
                                            var hSc   = document.getElementById('tvdHdrRatingScore');
                                            var hLb   = document.getElementById('tvdHdrRatingLabel');
                                            var hCn   = document.getElementById('tvdHdrRatingCount');
                                            if (elBig) elBig.textContent = data.score_10_vi;
                                            if (elLbl) elLbl.textContent = data.label;
                                            if (elCnt) elCnt.innerHTML = Number(data.total_count).toLocaleString('vi-VN') + ' đánh giá <i class="fa-solid fa-chevron-right fa-2xs"></i>';
                                            if (hSc)   hSc.textContent = data.formatted_score;
                                            if (hLb)   hLb.textContent = data.label;
                                            if (hCn)   hCn.textContent = '(' + Number(data.total_count).toLocaleString('vi-VN') + ' đánh giá)';
                                        }
                                        if (Array.isArray(data.positive_reviews) && data.positive_reviews.length > 0) {
                                            var newTopId = data.positive_reviews[0].id || 0;
                                            var hasNew = (newTopId && newTopId !== lastTopId);
                                            list = data.positive_reviews;
                                            if (hasNew) {
                                                lastTopId = newTopId;
                                                idx = 0;
                                                renderPair(list.slice(0, 2));
                                                return;
                                            }
                                        }
                                        if (rotate && Array.isArray(list) && list.length > 2) {
                                            idx = (idx + 1) % list.length;
                                            renderPair([list[idx], list[(idx + 1) % list.length]]);
                                        }
                                    })
                                    .catch(function(){
                                        if (rotate && Array.isArray(list) && list.length > 2) {
                                            idx = (idx + 1) % list.length;
                                            renderPair([list[idx], list[(idx + 1) % list.length]]);
                                        }
                                    });
                            }
                            setInterval(function(){ syncLiveReviews(true); }, 15000);
                        } catch (e) {}
                    }
                    // 2. Link "Xem bản đồ >" ở cột Trong khu vực mở thẳng Traveloka Map Modal nếu có
                    var mapLink = document.getElementById('tvdOvOpenMapLink');
                    if (mapLink) {
                        mapLink.addEventListener('click', function(ev){
                            var modalBtn = document.getElementById('boOpenDetailMapModalBtn');
                            if (modalBtn) {
                                ev.preventDefault();
                                modalBtn.click();
                            }
                        });
                    }
                })();
                </script>

                <!-- VỊ TRÍ -->
                <?php $coordCheckView = validateHotelCoordinates($ks['Vi_Do'] ?? null, $ks['Kinh_Do'] ?? null); ?>
                <section class="tvd-card" id="location">
                    <h2 class="tvd-card-title">
                        <i class="fa-solid fa-map-location-dot"></i> Vị trí
                    </h2>
                    <div class="tvd-location-box">
                        <div>
                            <div style="font-weight:700;font-size:14.5px;color:#0f172a;margin-bottom:4px">
                                <?= e($ks['Dia_Chi'] ?? '') ?>
                            </div>
                            <div style="font-size:13px;color:#475569">
                                <?= e($ks['Ten_Tinh_Thanh'] ?? '') ?>
                                <?php if ($isEstimatedCoord): ?>
                                · <span data-estimated-coords="1" style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;background:#fef3c7;border:1px solid #fcd34d;color:#92400e;font-size:11.5px;font-weight:700"><i class="fa-solid fa-location-crosshairs"></i> Vị trí ước lượng theo khu vực</span>
                                <?php elseif ($coordCheckView['valid'] && !$coordCheckView['is_null']): ?>
                                · <span style="color:var(--bo-primary,#0064D2);font-weight:600">Vị trí chính xác trên bản đồ</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($isEstimatedCoord): ?>
                            <div id="detailEstimatedCoordNotice" data-estimated-coords="1" style="margin-top:8px;padding:8px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:12.3px;color:#92400e;line-height:1.45">
                                <i class="fa-solid fa-triangle-exclamation"></i>
                                <strong>Vị trí ước lượng theo khu vực:</strong> Tọa độ ghim bản đồ được lấy theo trung tâm tỉnh/khu vực nên hệ thống không hiển thị khoảng cách km chính xác. Nút chỉ đường Google Maps sẽ dẫn theo <strong>địa chỉ thực tế</strong> của khách sạn.
                            </div>
                            <?php elseif (!empty($destState['has_destination']) && !empty($destState['valid']) && ($ks['Khoang_Cach_Km'] ?? null) !== null && ($ks['Trang_Thai_Khoang_Cach'] ?? '') === 'valid'):
                                $isRoadLocBox = (($ks['Loai_Khoang_Cach'] ?? 'straight_line') === 'road');
                                $rawDestSrcBox = strtolower(trim((string)($destState['dest_source'] ?? '')));
                                $canOptInRoadPreview = !$isEstimatedCoord
                                    && !$isRoadLocBox
                                    && in_array($rawDestSrcBox, ['landmark', 'db_landmark', 'map_pin'], true)
                                    && isset($destState['dest_lat'], $destState['dest_lng'])
                                    && is_numeric($destState['dest_lat'])
                                    && is_numeric($destState['dest_lng']);
                                $optInOriginType = ($rawDestSrcBox === 'map_pin') ? 'map_pin' : 'landmark';
                            ?>
                            <div id="detailCustomerDestBox" title="<?= e($ks['Nhan_Loai_Khoang_Cach'] ?? 'Khoảng cách đường chim bay (Haversine) — không phải quãng đường đường bộ') ?>" style="margin-top:8px;padding:7px 11px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;font-size:12.5px;color:#0369a1;display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap">
                                <i class="fa-solid <?= $isRoadLocBox ? 'fa-road' : 'fa-compass' ?>" aria-hidden="true"></i>
                                <span>Cách <strong><?= e($destState['dest_place']) ?></strong>: <strong><?= e($ks['Nhan_Khoang_Cach']) ?></strong> (<?= $isRoadLocBox ? 'đường bộ' : 'đường chim bay — Haversine' ?>)</span>
                            </div>
                            <?php if ($canOptInRoadPreview): ?>
                            <div id="detailRoadPreviewWrap" style="margin-top:8px;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                                <button type="button"
                                        id="btnRoadDistancePreview"
                                        class="bo-btn bo-btn--outline"
                                        data-api-url="<?= e(BASE_URL . 'api/road-distance-preview.php') ?>"
                                        data-hotel-id="<?= (int)$ks['Ma_Khach_San'] ?>"
                                        data-origin-type="<?= e($optInOriginType) ?>"
                                        data-origin-lat="<?= e((string)(float)$destState['dest_lat']) ?>"
                                        data-origin-lng="<?= e((string)(float)$destState['dest_lng']) ?>"
                                        style="padding:5px 11px;font-size:12.2px;border-radius:8px;border:1px solid #0284c7;background:#fff;color:#0369a1;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:6px">
                                    <i class="fa-solid fa-route" aria-hidden="true"></i>
                                    <span>Xem quãng đường lái xe ước tính</span>
                                </button>
                                <span id="roadDistancePreviewResult" aria-live="polite" style="font-size:12.3px;color:#334155"></span>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php
                        $isVietnamDetailCoord = $coordCheckView['valid'] && !$coordCheckView['is_null']
                            && (float)$coordCheckView['vi_do'] >= 8.0 && (float)$coordCheckView['vi_do'] <= 24.0
                            && (float)$coordCheckView['kinh_do'] >= 102.0 && (float)$coordCheckView['kinh_do'] <= 110.0;
                        $streetDestQuery = trim(implode(', ', array_filter([
                            (string)($ks['Ten_Khach_San'] ?? ''),
                            (string)($ks['Dia_Chi'] ?? ''),
                            (string)($ks['Ten_Tinh_Thanh'] ?? ''),
                            'Việt Nam',
                        ])));
                        $gmapsDirUrl = '';
                        if ($isEstimatedCoord && $streetDestQuery !== '') {
                            // [Priority 6] Khi Toa_Do_Uoc_Luong=1: chỉ đường Google Maps theo địa chỉ đường phố thực tế thay vì tâm tỉnh
                            $gmapsDirUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode($streetDestQuery);
                        } elseif ($isVietnamDetailCoord) {
                            $gmapsDirUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode($coordCheckView['vi_do'] . ',' . $coordCheckView['kinh_do']);
                        } elseif ($streetDestQuery !== '') {
                            $gmapsDirUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode($streetDestQuery);
                        }
                        if ($gmapsDirUrl !== ''):
                        ?>
                        <div>
                            <a href="<?= e($gmapsDirUrl) ?>" id="tvdGoogleMapsDirLink" target="_blank" rel="noopener noreferrer" class="tvd-dir-gmaps" style="background:var(--bo-cta,#C2410C);color:#fff;border-color:var(--bo-cta,#C2410C)" data-dir-mode="<?= $isEstimatedCoord ? 'street_address' : 'coordinates' ?>">
                                <i class="fa-solid fa-diamond-turn-right"></i> <?= $isEstimatedCoord ? 'Chỉ đường theo địa chỉ (Google Maps)' : 'Chỉ đường bằng Google Maps' ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($isVietnamDetailCoord):
                        $detailMapLat = (float)$coordCheckView['vi_do'];
                        $detailMapLng = (float)$coordCheckView['kinh_do'];
                        $detailNearbyLandmarks = [];
                        $detailNearbyHotels = [];
                        try {
                            $lmStmt = $db->query("
                                SELECT Ten_Dia_Danh, Loai_Dia_Danh, Vi_Do, Kinh_Do
                                FROM DIA_DANH_DU_LICH
                                WHERE Trang_Thai = 'active' AND Vi_Do IS NOT NULL AND Kinh_Do IS NOT NULL
                            ");
                            foreach ($lmStmt->fetchAll(PDO::FETCH_ASSOC) as $lmRow) {
                                $dKm = function_exists('haversineDistanceKm')
                                    ? haversineDistanceKm($detailMapLat, $detailMapLng, (float)$lmRow['Vi_Do'], (float)$lmRow['Kinh_Do'])
                                    : (6371.0 * 2.0 * asin(min(1.0, sqrt(pow(sin(deg2rad(((float)$lmRow['Vi_Do'] - $detailMapLat) / 2.0)), 2) + cos(deg2rad($detailMapLat)) * cos(deg2rad((float)$lmRow['Vi_Do'])) * pow(sin(deg2rad(((float)$lmRow['Kinh_Do'] - $detailMapLng) / 2.0)), 2)))));
                                if ($dKm <= 25.0) {
                                    $detailNearbyLandmarks[] = [
                                        'name' => (string)$lmRow['Ten_Dia_Danh'],
                                        'type' => (string)$lmRow['Loai_Dia_Danh'],
                                        'lat' => (float)$lmRow['Vi_Do'],
                                        'lng' => (float)$lmRow['Kinh_Do'],
                                        'dist_km' => round($dKm, 3),
                                    ];
                                }
                            }
                            usort($detailNearbyLandmarks, static fn($a, $b) => $a['dist_km'] <=> $b['dist_km']);
                            $detailNearbyLandmarks = array_slice($detailNearbyLandmarks, 0, 12);

                            $nhStmt = $db->prepare("
                                SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.Loai_Hinh, k.So_Sao, k.Vi_Do, k.Kinh_Do
                                FROM KHACHSAN k
                                WHERE k.Trang_Thai IN ('active', 'reference')
                                  AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
                                  AND COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0
                                  AND k.Ma_Khach_San != ?
                                  AND k.Vi_Do IS NOT NULL AND k.Kinh_Do IS NOT NULL
                            ");
                            $nhStmt->execute([(int)$ks['Ma_Khach_San']]);
                            $rawNearbyHotels = [];
                            foreach ($nhStmt->fetchAll(PDO::FETCH_ASSOC) as $nhRow) {
                                $dKm = function_exists('haversineDistanceKm')
                                    ? haversineDistanceKm($detailMapLat, $detailMapLng, (float)$nhRow['Vi_Do'], (float)$nhRow['Kinh_Do'])
                                    : (6371.0 * 2.0 * asin(min(1.0, sqrt(pow(sin(deg2rad(((float)$nhRow['Vi_Do'] - $detailMapLat) / 2.0)), 2) + cos(deg2rad($detailMapLat)) * cos(deg2rad((float)$nhRow['Vi_Do'])) * pow(sin(deg2rad(((float)$nhRow['Kinh_Do'] - $detailMapLng) / 2.0)), 2)))));
                                if ($dKm <= 15.0) {
                                    $rawNearbyHotels[] = [
                                        'id' => (int)$nhRow['Ma_Khach_San'],
                                        'name' => (string)$nhRow['Ten_Khach_San'],
                                        'address' => (string)($nhRow['Dia_Chi'] ?? ''),
                                        'propertyType' => (string)($nhRow['Loai_Hinh'] ?? 'Khách sạn'),
                                        'stars' => (int)($nhRow['So_Sao'] ?? 0),
                                        'lat' => (float)$nhRow['Vi_Do'],
                                        'lng' => (float)$nhRow['Kinh_Do'],
                                        'dist_km' => round($dKm, 3),
                                        'url' => BASE_URL . 'chi-tiet-khach-san.php?id=' . (int)$nhRow['Ma_Khach_San'],
                                    ];
                                }
                            }
                            usort($rawNearbyHotels, static fn($a, $b) => $a['dist_km'] <=> $b['dist_km']);
                            $rawNearbyHotels = array_slice($rawNearbyHotels, 0, 12);
                            $nhCoverMap = (function_exists('getHotelCoverImageMap') && !empty($rawNearbyHotels))
                                ? getHotelCoverImageMap($db, array_map(static fn($x) => (int)$x['id'], $rawNearbyHotels))
                                : [];
                            foreach ($rawNearbyHotels as $nhItem) {
                                $cov = $nhCoverMap[$nhItem['id']] ?? null;
                                $nhItem['image'] = (!empty($cov['has_real_image']) && !empty($cov['url'])) ? (string)$cov['url'] : '';
                                $detailNearbyHotels[] = $nhItem;
                            }
                        } catch (Throwable $e) {
                            $detailNearbyLandmarks = [];
                            $detailNearbyHotels = [];
                        }
                    ?>
                    <div class="tvd-map-box" id="tvdDetailMap"></div>
                    <script src="<?= asset('assets/vendor/maplibre/maplibre-gl.js') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.js') ?>"></script>
                    <script src="<?= asset('assets/js/bookingone-map.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/bookingone-map.js') ?>"></script>
                    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                    document.addEventListener('DOMContentLoaded', function () {
                        if (window.BookingOneMap) {
                            window.BookingOneMap.initDetailMap({
                                lat: <?= json_encode($detailMapLat, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                                lng: <?= json_encode($detailMapLng, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                                name: <?= json_encode((string)$ks['Ten_Khach_San'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
                                address: <?= json_encode((string)($ks['Dia_Chi'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
                                propertyType: <?= json_encode((string)($ks['Loai_Hinh'] ?? 'khach_san'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
                                coordsEstimated: <?= $isEstimatedCoord ? 'true' : 'false' ?>,
                                nearbyLandmarks: <?= json_encode($detailNearbyLandmarks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
                                nearbyHotels: <?= json_encode($detailNearbyHotels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
                                geocodeUrl: <?= json_encode(BASE_URL . 'ajax/geocode-cache.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                                detailBaseUrl: <?= json_encode(BASE_URL . 'chi-tiet-khach-san.php?id=', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
                            });
                        }

                        var roadBtn = document.getElementById('btnRoadDistancePreview');
                        var roadOut = document.getElementById('roadDistancePreviewResult');
                        if (roadBtn && roadOut) {
                            roadBtn.addEventListener('click', function () {
                                var apiUrl = roadBtn.getAttribute('data-api-url') || '';
                                var hid = roadBtn.getAttribute('data-hotel-id') || '';
                                var oType = roadBtn.getAttribute('data-origin-type') || 'landmark';
                                var oLat = roadBtn.getAttribute('data-origin-lat') || '';
                                var oLng = roadBtn.getAttribute('data-origin-lng') || '';
                                if (!apiUrl || !hid || !oLat || !oLng) {
                                    return;
                                }
                                roadBtn.disabled = true;
                                roadOut.textContent = 'Đang ước tính quãng đường đường bộ...';
                                var qs = new URLSearchParams({
                                    hotel_id: hid,
                                    origin_type: oType,
                                    origin_lat: oLat,
                                    origin_lng: oLng
                                });
                                fetch(apiUrl + '?' + qs.toString(), { credentials: 'same-origin' })
                                    .then(function (r) { return r.json(); })
                                    .then(function (data) {
                                        if (data && data.road_available && data.road_km !== null) {
                                            var durTxt = (data.road_duration_min !== null && data.road_duration_min !== undefined)
                                                ? (' · ~' + Math.max(1, Math.round(Number(data.road_duration_min))) + ' phút lái xe')
                                                : '';
                                            roadOut.textContent = 'Đường bộ ước tính (OSRM/OSM): '
                                                + Number(data.road_km).toFixed(2) + ' km' + durTxt
                                                + ' (so với đường chim bay ' + Number(data.haversine_km).toFixed(2) + ' km · © OpenStreetMap contributors)';
                                        } else {
                                            var havTxt = (data && data.haversine_km !== null && data.haversine_km !== undefined)
                                                ? (Number(data.haversine_km).toFixed(2) + ' km')
                                                : '';
                                            roadOut.textContent = 'Tuyến đường bộ tạm thời không khả dụng — đang hiển thị khoảng cách đường chim bay (Haversine)' + (havTxt ? ': ' + havTxt : '') + '.';
                                        }
                                    })
                                    .catch(function () {
                                        roadOut.textContent = 'Không thể kết nối máy chủ định tuyến — đang giữ khoảng cách đường chim bay (Haversine).';
                                    })
                                    .finally(function () {
                                        roadBtn.disabled = false;
                                    });
                            });
                        }
                    });
                    </script>
                    <?php endif; ?>
                </section>

                <!-- TIỆN NGHI -->
                <section class="tvd-card" id="amenities">
                    <h2 class="tvd-card-title">
                        <i class="fa-solid fa-star"></i> Tiện nghi nổi bật
                    </h2>
                    <?php if (!empty($tienNghi)):
                    $iconMap = [
                        'wifi'        => 'fa-solid fa-wifi',
                        'wi-fi'       => 'fa-solid fa-wifi',
                        'internet'    => 'fa-solid fa-wifi',
                        'hồ bơi'      => 'fa-solid fa-person-swimming',
                        'bể bơi'      => 'fa-solid fa-person-swimming',
                        'swimming'    => 'fa-solid fa-person-swimming',
                        'gym'         => 'fa-solid fa-dumbbell',
                        'thể dục'     => 'fa-solid fa-dumbbell',
                        'fitness'     => 'fa-solid fa-dumbbell',
                        'spa'         => 'fa-solid fa-spa',
                        'massage'     => 'fa-solid fa-spa',
                        'nhà hàng'    => 'fa-solid fa-utensils',
                        'restaurant'  => 'fa-solid fa-utensils',
                        'ăn sáng'     => 'fa-solid fa-mug-hot',
                        'bữa sáng'    => 'fa-solid fa-mug-hot',
                        'breakfast'   => 'fa-solid fa-mug-hot',
                        'bar'         => 'fa-solid fa-martini-glass',
                        'điều hòa'    => 'fa-solid fa-snowflake',
                        'air'         => 'fa-solid fa-snowflake',
                        'điều hoà'    => 'fa-solid fa-snowflake',
                        'đỗ xe'       => 'fa-solid fa-square-parking',
                        'bãi đỗ'      => 'fa-solid fa-square-parking',
                        'parking'     => 'fa-solid fa-square-parking',
                        'thang máy'   => 'fa-solid fa-elevator',
                        'elevator'    => 'fa-solid fa-elevator',
                        'giặt'        => 'fa-solid fa-shirt',
                        'laundry'     => 'fa-solid fa-shirt',
                        'phòng họp'   => 'fa-solid fa-people-group',
                        'meeting'     => 'fa-solid fa-people-group',
                        'lễ tân'      => 'fa-solid fa-bell-concierge',
                        'reception'   => 'fa-solid fa-bell-concierge',
                        '24'          => 'fa-solid fa-clock',
                        'trẻ em'      => 'fa-solid fa-child',
                        'children'    => 'fa-solid fa-child',
                        'thú cưng'    => 'fa-solid fa-paw',
                        'pet'         => 'fa-solid fa-paw',
                        'xe đưa đón'  => 'fa-solid fa-van-shuttle',
                        'shuttle'     => 'fa-solid fa-van-shuttle',
                        'airport'     => 'fa-solid fa-plane',
                        'sân bay'     => 'fa-solid fa-plane',
                        'biển'        => 'fa-solid fa-umbrella-beach',
                        'beach'       => 'fa-solid fa-umbrella-beach',
                        'view'        => 'fa-solid fa-mountain-sun',
                        'tầm nhìn'    => 'fa-solid fa-mountain-sun',
                        'két'         => 'fa-solid fa-lock',
                        'safe'        => 'fa-solid fa-lock',
                        'tủ lạnh'     => 'fa-solid fa-temperature-low',
                        'minibar'     => 'fa-solid fa-temperature-low',
                        'tv'          => 'fa-solid fa-tv',
                        'tivi'        => 'fa-solid fa-tv',
                        'ban công'    => 'fa-solid fa-door-open',
                        'balcony'     => 'fa-solid fa-door-open',
                    ];
                    if (!function_exists('getAmenityIcon')) {
                        function getAmenityIcon(string $name, string $dbIcon): string {
                            if (!empty($dbIcon)) return $dbIcon;
                            $lower = mb_strtolower($name, 'UTF-8');
                            global $iconMap;
                            foreach ($iconMap as $kw => $icon) {
                                if (mb_strpos($lower, $kw) !== false) return $icon;
                            }
                            return 'fa-solid fa-circle-check';
                        }
                    }
                    ?>
                    <div class="tvd-amenities-grid">
                        <?php foreach ($tienNghi as $tn):
                            $icon = getAmenityIcon($tn['Ten_Tien_Nghi'], $tn['Icon'] ?? '');
                        ?>
                        <div class="tvd-amenity">
                            <i class="<?= e($icon) ?>"></i>
                            <span><?= e($tn['Ten_Tien_Nghi']) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p style="color:#64748b;font-size:13.5px;margin:0">Tiện nghi chi tiết đang được cập nhật.</p>
                    <?php endif; ?>
                </section>

                <!-- CHỌN PHÒNG / THÔNG TIN PHÒNG -->
                <section class="tvd-card" id="rooms">
                    <h2 class="tvd-card-title">
                        <i class="fa-solid <?= $hasActiveRoomsInDb ? 'fa-door-open' : 'fa-concierge-bell' ?>"></i>
                        <?= !$hasActiveRoomsInDb ? 'Thông tin phòng &amp; liên hệ tư vấn' : ($isReferenceHotel ? 'Danh mục loại phòng &amp; gửi yêu cầu' : 'Chọn phòng') ?>
                    </h2>

                    <?php if ($isReferenceHotel): ?>
                    <div class="tvd-ref-strip" id="referenceHotelNotice">
                        <span><i class="fa-solid fa-circle-info" style="color:#0284c7;margin-right:6px"></i><strong><?= $hasActiveRoomsInDb ? 'Thông tin giá và phòng cần được xác nhận.' : 'Chưa mở đặt trực tuyến · Liên hệ đối tác.' ?></strong> <?= $hasActiveRoomsInDb ? 'Gửi yêu cầu để kiểm tra phòng trống, báo giá và chính sách thanh toán.' : 'Gửi yêu cầu để bộ phận tư vấn kết nối kiểm tra phòng trống và báo giá.' ?></span>
                    </div>
                    <?php if ($hasActiveRoomsInDb): ?>
                    <form method="GET" action="<?= BASE_URL ?>chi-tiet-khach-san.php#rooms" class="tvd-room-bar" id="refRoomFilterForm">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <div class="tvd-rf">
                            <label for="refCheckin"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Nhận phòng</label>
                            <input type="date" name="checkin" id="refCheckin" value="<?= e($checkinDisplay) ?>" min="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="tvd-rf">
                            <label for="refCheckout"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Trả phòng</label>
                            <input type="date" name="checkout" id="refCheckout" value="<?= e($checkoutDisplay) ?>" min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                        </div>
                        <div class="tvd-rf">
                            <label for="refGuests"><i class="fa-solid fa-user-group" aria-hidden="true"></i> Người lớn</label>
                            <input type="number" name="adults" id="refGuests" value="<?= (int)$guests ?>" min="1" max="200">
                        </div>
                        <div class="tvd-rf">
                            <label for="refChildren"><i class="fa-solid fa-child" aria-hidden="true"></i> Trẻ em</label>
                            <input type="number" name="children" id="refChildren" value="<?= (int)$children ?>" min="0" max="50">
                        </div>
                        <div class="tvd-rf">
                            <label for="refRoomMode"><i class="fa-solid fa-sliders" aria-hidden="true"></i> Chế độ phòng</label>
                            <select name="room_mode" id="refRoomMode" style="padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;background:#fff">
                                <option value="auto" <?= $roomMode === 'auto' ? 'selected' : '' ?>>Tự đề xuất phòng</option>
                                <option value="manual" <?= $roomMode === 'manual' ? 'selected' : '' ?>>Tự chọn số phòng</option>
                            </select>
                        </div>
                        <div class="tvd-rf">
                            <label for="refRooms"><i class="fa-solid fa-bed" aria-hidden="true"></i> Số phòng</label>
                            <input type="number" name="rooms" id="refRooms" value="<?= $roomMode === 'auto' ? '' : (int)$roomsDisplayVal ?>" placeholder="Tự đề xuất" min="1" max="50" <?= $roomMode === 'auto' ? 'disabled' : '' ?>>
                        </div>
                        <button type="submit" class="tvd-btn-update">
                            <i class="fa-solid fa-arrows-rotate"></i> Cập nhật
                        </button>
                    </form>
                    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                    (function(){
                        var m = document.getElementById('refRoomMode');
                        var r = document.getElementById('refRooms');
                        if (m && r) m.addEventListener('change', function(){ r.disabled = (m.value === 'auto'); });
                    })();
                    </script>
                    <?php endif; ?>
                    <?php
                    $stmtRefRooms = $db->prepare("
                        SELECT lp.*,
                               (SELECT alp.Duong_Dan_Anh FROM ANH_LOAI_PHONG alp
                                WHERE alp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND alp.La_Anh_Chinh = 1
                                ORDER BY alp.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Phong,
                               (SELECT alp.Mo_Ta FROM ANH_LOAI_PHONG alp
                                WHERE alp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND alp.La_Anh_Chinh = 1
                                ORDER BY alp.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_Phong_Mo_Ta
                        FROM LOAI_PHONG lp
                        WHERE lp.Ma_Khach_San = :id AND lp.Trang_Thai = 'active'
                        ORDER BY lp.Ma_Loai_Phong ASC
                    ");
                    $stmtRefRooms->execute([':id' => $id]);
                    $refRoomsList = $stmtRefRooms->fetchAll();
                    $refRoomBedsMap = (!empty($refRoomsList) && function_exists('boGetRoomBedConfigsBatch'))
                        ? boGetRoomBedConfigsBatch($db, array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $refRoomsList))
                        : [];
                    $refRoomImgRoles = (!empty($refRoomsList) && function_exists('boGetImageRolesBatch'))
                        ? boGetImageRolesBatch($db, array_column($refRoomsList, 'Anh_Phong'))
                        : [];
                    foreach ($refRoomsList as &$refRr) {
                        $rrid = (int)$refRr['Ma_Loai_Phong'];
                        $bCfgRef = $refRoomBedsMap[$rrid] ?? null;
                        $refRr['_bed_config']     = $bCfgRef;
                        $refRr['_bed_tags']       = function_exists('boBuildRoomBedTags') ? boBuildRoomBedTags($refRr, $bCfgRef) : [];
                        $refRr['_bed_summary_vi'] = function_exists('boFormatRoomBedSummaryVi')
                            ? boFormatRoomBedSummaryVi($refRr, $bCfgRef, false)
                            : trim((string)($refRr['Loai_Giuong'] ?? ''));
                        $refRr['_img_role_note']  = function_exists('boLookupImageRoleNote')
                            ? boLookupImageRoleNote($refRr['Anh_Phong'] ?? null, $refRoomImgRoles)
                            : '';
                    }
                    unset($refRr);
                    $refHybrid = rankHotelsWithHybrid(array_map(static function(array $r) use ($id): array {
                        return ['Ma_Khach_San'=>$id, 'Ma_Loai_Phong'=>(int)$r['Ma_Loai_Phong']];
                    }, $refRoomsList), [
                        'checkin'=>$checkinDisplay, 'checkout'=>$checkoutDisplay,
                        'adults'=>$guests, 'children'=>$children, 'rooms'=>$rooms, 'room_mode'=>$roomMode,
                        'bed_types'=>$bedTypes, 'bed_mode'=>$bedMode,
                        'mode'=>'reference', 'city'=>'',
                    ]);
                    $refHybridItems = $refHybrid['items'] ?? [];
                    $roomAmenitiesMap = [];
                    if (!empty($refRoomsList)) {
                        $roomIds = array_map(static fn(array $r): int => (int)$r['Ma_Loai_Phong'], $refRoomsList);
                        $inSql = implode(',', $roomIds);
                        $stmtRoomAm = $db->query("
                            SELECT lpt.Ma_Loai_Phong, t.Ten_Tien_Nghi, t.Icon
                            FROM LOAI_PHONG_TIENNGHI lpt
                            JOIN TIENNGHI t ON t.Ma_Tien_Nghi = lpt.Ma_Tien_Nghi
                            WHERE lpt.Ma_Loai_Phong IN ({$inSql}) AND t.Trang_Thai = 'active' AND t.Loai_Tien_Nghi = 'room'
                            ORDER BY t.Ma_Tien_Nghi ASC
                        ");
                        foreach ($stmtRoomAm->fetchAll() as $ra) {
                            $roomAmenitiesMap[(int)$ra['Ma_Loai_Phong']][] = $ra;
                        }
                    }
                    if (!empty($refRoomsList)):
                        $detailEval = evaluateHotelForDemand($db, $ks, $refRoomsList, $demand);
                        $detailCapState = (string)($detailEval['capacity_fit_state'] ?? BO_CAP_UNKNOWN_CAPACITY);
                        $detailPlanTone = ($detailCapState === BO_CAP_VERIFIED_FIT)
                            ? 'emerald'
                            : ($detailCapState === BO_CAP_CONDITIONAL_FIT ? 'amber' : ($detailCapState === BO_CAP_UNKNOWN_CAPACITY ? 'slate' : 'rose'));

                        // Phân loại 4 trạng thái & sắp xếp danh sách phòng tham khảo theo thứ tự ưu tiên 1->4
                        $refRoomCheckQty = ($roomMode === 'auto') ? 1 : max(1, (int)$roomsDisplayVal);
                        foreach ($refRoomsList as &$rpSortItem) {
                            $fitBaseSort = boClassifyRoomCapacityFit($rpSortItem, $guests, $children, $refRoomCheckQty);
                            $rpSortItem['_cap_fit_base'] = $fitBaseSort;
                        }
                        unset($rpSortItem);
                        usort($refRoomsList, static function (array $a, array $b): int {
                            $ra = (int)($a['_cap_fit_base']['rank_priority'] ?? 4);
                            $rb = (int)($b['_cap_fit_base']['rank_priority'] ?? 4);
                            if ($ra !== $rb) return $ra <=> $rb;
                            return (int)$a['Ma_Loai_Phong'] <=> (int)$b['Ma_Loai_Phong'];
                        });

                        if (!empty($detailEval['best_plan'])):
                            $bp = $detailEval['best_plan'];
                            $bpHref = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query(array_filter([
                                'room'       => (int)$bp['primary_room_id'],
                                'checkin'    => $checkinDisplay,
                                'checkout'   => $checkoutDisplay,
                                'adults'     => $guests,
                                'children'   => $children,
                                'child_ages' => !empty($demand['child_ages']) ? implode(',', $demand['child_ages']) : '',
                                'rooms'      => (int)$bp['total_rooms'],
                            ], static fn($v) => $v !== ''));
                    ?>
                    <div id="detailSmartPlanBox" class="bo-cap-plan-box bo-cap-plan-box--<?= e($detailPlanTone) ?>" data-capacity-fit-state="<?= e($detailCapState) ?>">
                        <div>
                            <div><strong><?= e($detailEval['tier_label']) ?></strong> cho <strong><?= e($demand['summary_label']) ?></strong></div>
                            <div style="margin-top:3px">Phương án đề xuất: <strong><?= e($bp['label']) ?></strong> (<?= (int)$bp['total_rooms'] ?> phòng)</div>
                            <?php if ($detailCapState === BO_CAP_CONDITIONAL_FIT): ?>
                            <div style="margin-top:4px;font-size:12px"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Lưu ý: Hạng phòng chỉ công bố tổng sức chứa, chưa tách giới hạn người lớn — cần xác nhận trực tiếp với khách sạn trước khi đặt.</div>
                            <?php endif; ?>
                        </div>
                        <a href="<?= e($bpHref) ?>" class="tvd-btn-update" style="text-decoration:none;background:var(--bo-cta,#C2410C);color:#fff;border-color:var(--bo-cta,#C2410C)">
                            <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <?= $detailCapState === BO_CAP_CONDITIONAL_FIT ? 'Kiểm tra sức chứa &amp; giá' : 'Yêu cầu theo phương án này' ?>
                        </a>
                    </div>
                    <?php elseif ($detailCapState === BO_CAP_UNKNOWN_CAPACITY): ?>
                    <div id="detailSmartPlanBox" class="bo-cap-plan-box bo-cap-plan-box--slate" data-capacity-fit-state="UNKNOWN_CAPACITY">
                        <div>
                            <strong>Chưa công bố sức chứa</strong> cho danh mục phòng hiện tại — vui lòng gửi yêu cầu để khách sạn xác nhận giới hạn khách &amp; báo giá cho <strong><?= e($demand['summary_label']) ?></strong>.
                        </div>
                    </div>
                    <?php elseif ($detailEval['tier'] === 'D'): ?>
                    <div id="detailSmartPlanBox" class="bo-cap-plan-box bo-cap-plan-box--rose" data-capacity-fit-state="NOT_FIT">
                        <div>
                            <strong>Không đủ sức chứa với <?= e($demand['summary_label']) ?>:</strong> <?= e(implode(' ', $detailEval['suggestions'] ?? [])) ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="tvd-rooms-list">
                        <?php foreach ($refRoomsList as $rp):
                            $rpRawImgPath = trim((string)($rp['Anh_Phong'] ?? ''));
                            $rpImg = imageUrlPhong($rpRawImgPath, $rp['Ten_Loai_Phong'], $ks['Ten_Khach_San'] ?? '');

                            // [BC178] Phân loại 4 trạng thái thống nhất (0 bịa sức chứa, 0 $rpFitsManual = true trên UNKNOWN_CAPACITY!)
                            $rpFitBase = is_array($rp['_cap_fit_base'] ?? null)
                                ? $rp['_cap_fit_base']
                                : boClassifyRoomCapacityFit($rp, $guests, $children, $refRoomCheckQty);
                            $rpFitBadge = boFormatRoomCapacityBadgeVi($rpFitBase, true);
                            $rpState    = (string)$rpFitBase['state'];
                            $rpTone     = (string)$rpFitBadge['tone'];
                            $rpCapLabel = (string)$rpFitBadge['detail_vi'];

                            $rpMaxA        = $rpFitBase['max_adults'];
                            $rpMaxC        = $rpFitBase['max_children'];
                            $rpMaxTotal    = $rpFitBase['max_total'];
                            $rpHasAdults   = ($rpMaxA !== null);
                            $rpHasTotal    = ($rpMaxTotal !== null);
                            $rpCapUnknown  = ($rpState === BO_CAP_UNKNOWN_CAPACITY);
                            $rpChildUnverified = ($rpMaxC === null);
                            $rpRoomsNeeded = $rpFitBase['min_rooms_verified'] ?? $rpFitBase['min_rooms_conditional'];
                            $rpRefPriceVnd = (isset($rp['Gia_Tham_Khao_VND']) && is_numeric($rp['Gia_Tham_Khao_VND']) && (float)$rp['Gia_Tham_Khao_VND'] > 0)
                                ? (float)$rp['Gia_Tham_Khao_VND']
                                : 0.0;

                            // Trong chế độ thủ công: CHỈ cho gửi yêu cầu khi VERIFIED_FIT hoặc CONDITIONAL_FIT hoặc UNKNOWN_CAPACITY (với nhãn Kiểm tra sức chứa); CHẶN NOT_FIT.
                            // Lưu ý: KHÔNG BAO GIỜ gán $rpFitsManual = true cho UNKNOWN_CAPACITY như thể phòng đã đạt sức chứa!
                            $rpIsVerifiedFit    = ($rpState === BO_CAP_VERIFIED_FIT);
                            $rpIsConditionalFit = ($rpState === BO_CAP_CONDITIONAL_FIT);
                            $rpIsNotFit         = ($rpState === BO_CAP_NOT_FIT);
                            $rpAllowConsultCta  = !$rpIsNotFit || ($roomMode === 'auto' && $rpRoomsNeeded !== null);
                            $rpRoomsToSend      = ($roomMode === 'auto') ? ($rpRoomsNeeded ?? 1) : $roomsDisplayVal;

                            $rpBedIconsHtml = function_exists('boRenderRoomBedIconsHtml')
                                ? boRenderRoomBedIconsHtml($rp, $rp['_bed_config'] ?? null)
                                : (!empty($rp['Loai_Giuong']) ? '<i class="fa-solid fa-bed" aria-hidden="true"></i> ' . e((string)$rp['Loai_Giuong']) : '');
                            $rpImgIllusNote = trim((string)($rp['_img_role_note'] ?? ''));
                            $isPlanCard = !empty($bp) && (int)$bp['primary_room_id'] === (int)$rp['Ma_Loai_Phong'];
                            $reqHref = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query(array_filter([
                                'room'       => (int)$rp['Ma_Loai_Phong'],
                                'checkin'    => $checkinDisplay,
                                'checkout'   => $checkoutDisplay,
                                'adults'     => $guests,
                                'children'   => $children,
                                'child_ages' => !empty($demand['child_ages']) ? implode(',', $demand['child_ages']) : '',
                                'rooms'      => (int)$rpRoomsToSend,
                            ], static fn($v) => $v !== ''));
                            $rpNeedCapConfirmCta = $rpCapUnknown || $rpIsConditionalFit || !empty($rpFitBase['requires_adult_limit_confirmation']);
                        ?>
                        <div class="tvd-room" data-capacity-fit-state="<?= e($rpState) ?>" <?= $isPlanCard ? 'style="border:2px solid var(--bo-primary,#0064D2);background:#f8fbff"' : '' ?>>
                            <div class="tvd-room__left">
                                <?php if ($rpRawImgPath === ''): ?>
                                <div class="tvd-room__img" style="display:flex;flex-direction:column;align-items:center;justify-content:center;background:#F1F5F9;color:#475569;border:1px dashed #CBD5E1;gap:6px;font-size:12px;font-weight:600">
                                    <i class="fa-regular fa-image" style="font-size:22px;color:#64748B" aria-hidden="true"></i>
                                    <span>Đang cập nhật ảnh phòng</span>
                                </div>
                                <?php else: ?>
                                <img src="<?= e($rpImg) ?>" alt="<?= e($rp['Ten_Loai_Phong']) ?>" class="tvd-room__img" loading="lazy" decoding="async" width="1200" height="900">
                                <?php if ($rpImgIllusNote !== ''): ?>
                                <span class="bo-media-illus-note"><?= e($rpImgIllusNote) ?></span>
                                <?php endif; ?>
                                <?php endif; ?>
                                <h3 class="tvd-room__name">
                                    <?= e($rp['Ten_Loai_Phong']) ?>
                                    <?php if ($isPlanCard): ?>
                                    <span style="display:inline-block;margin-left:6px;padding:2px 8px;border-radius:999px;background:var(--bo-primary,#0064D2);color:#fff;font-size:11px;font-weight:700;vertical-align:middle">Phương án đề xuất</span>
                                    <?php endif; ?>
                                </h3>
                                <div class="tvd-room__specs">
                                    <?php if (!empty($rp['Dien_Tich_M2'])): ?><span><i class="fa-solid fa-expand" aria-hidden="true"></i> <?= (int)$rp['Dien_Tich_M2'] ?> m²</span><?php endif; ?>
                                    <?php if ($rpBedIconsHtml !== ''): ?><span><?= $rpBedIconsHtml ?></span><?php endif; ?>
                                    <span><i class="fa-solid fa-user-group" aria-hidden="true"></i> <?= e($rpCapLabel) ?></span>
                                    <span class="bo-cap-badge bo-cap-badge--<?= e($rpTone) ?>" data-capacity-fit-state="<?= e($rpState) ?>">
                                        <i class="fa-solid <?= $rpIsVerifiedFit ? 'fa-circle-check' : ($rpIsConditionalFit ? 'fa-triangle-exclamation' : ($rpCapUnknown ? 'fa-circle-question' : 'fa-circle-xmark')) ?>" aria-hidden="true"></i>
                                        <span><?= e($rpFitBadge['label_vi']) ?><?php if ($rpIsVerifiedFit && $rpRoomsNeeded !== null): ?> · <?= (int)$rpRoomsToSend ?> phòng<?php elseif ($rpIsConditionalFit): ?> · dự kiến <?= (int)$rpRoomsToSend ?> phòng<?php elseif ($rpIsNotFit && $rpRoomsNeeded !== null): ?> (cần tối thiểu <?= (int)$rpRoomsNeeded ?> phòng<?= !$rpHasAdults ? ' — cần xác nhận giới hạn người lớn' : '' ?>)<?php endif; ?></span>
                                    </span>
                                </div>
                            </div>
                            <div class="tvd-room__mid">
                                <?php $recRef = $refHybridItems[(int)$rp['Ma_Loai_Phong']] ?? null; ?>
                                <?php if ($recRef):
                                    $cleanRefReason = $cleanCustomerRoomReason((string)($recRef['reason'] ?? ''));
                                ?>
                                <span class="tvd-ai-pill"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Đề xuất phù hợp</span>
                                <?php if ($cleanRefReason !== ''): ?>
                                <p class="tvd-ai-reason"><?= e($cleanRefReason) ?></p>
                                <?php endif; ?>
                                <?php endif; ?>
                                <?php if (!empty($rp['Mo_Ta_Ngan'])):
                                    $rpDisplayDesc = boLocalizeRoomDescVi((string)$rp['Mo_Ta_Ngan']);
                                ?>
                                <?php if ($rpDisplayDesc !== ''): ?>
                                <p style="margin:0;font-size:13px;color:#475569;line-height:1.5"><?= e($rpDisplayDesc) ?></p>
                                <?php endif; ?>
                                <?php endif; ?>
                                <?php $thisRoomAmenities = $roomAmenitiesMap[(int)$rp['Ma_Loai_Phong']] ?? []; ?>
                                <?php if (!empty($thisRoomAmenities)): ?>
                                <div class="tvd-room__ams">
                                    <?php foreach ($thisRoomAmenities as $ra): ?>
                                    <span class="tvd-room__am-pill"><i class="fa-solid fa-check" aria-hidden="true"></i> <?= e($ra['Ten_Tien_Nghi']) ?></span>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                                <div class="tvd-room__policy">
                                    <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
                                    <span><?= e($verifiedPayPolicyText !== '' ? $verifiedPayPolicyText : 'Chờ khách sạn xác nhận phòng, giá & chính sách thanh toán') ?></span>
                                </div>
                            </div>
                            <div class="tvd-room__right">
                                <div>
                                    <?php if ($rpRefPriceVnd > 0): ?>
                                    <div class="tvd-room__ref-price bo-tabular" style="font-size:13.5px;font-weight:700;color:var(--bo-cta-text,#C2410C);line-height:1.4">
                                        Giá tham khảo: <?= formatPrice($rpRefPriceVnd) ?>/đêm (website chính thức)
                                    </div>
                                    <div class="tvd-room__confirm-lbl" style="margin-top:3px;font-size:12px;color:var(--bo-text-secondary,#475569)">Chưa mở đặt trực tuyến</div>
                                    <?php else: ?>
                                    <div class="tvd-room__confirm-lbl" style="color:var(--bo-text-secondary,#475569)">Chưa mở đặt trực tuyến</div>
                                    <?php endif; ?>
                                    <div class="tvd-room__sub"><?= (int)$rpRoomsToSend ?> × <?= e($rp['Ten_Loai_Phong']) ?></div>
                                </div>
                                <?php if ($rpAllowConsultCta): ?>
                                <a class="tvd-btn-orange btn-request-booking"
                                   data-room-id="<?= (int)$rp['Ma_Loai_Phong'] ?>"
                                   data-max-a="<?= $rpHasAdults ? (int)$rpMaxA : '' ?>"
                                   data-max-c="<?= $rpChildUnverified ? '' : (int)$rpMaxC ?>"
                                   data-max-total="<?= $rpHasTotal ? (int)$rpMaxTotal : '' ?>"
                                   data-cap-unknown="<?= $rpCapUnknown ? '1' : '0' ?>"
                                   data-cap-state="<?= e($rpState) ?>"
                                   data-child-unverified="<?= $rpChildUnverified ? '1' : '0' ?>"
                                   data-room-name="<?= e($rp['Ten_Loai_Phong']) ?>"
                                   style="width:100%;padding:10px 12px;white-space:normal;line-height:1.3;min-height:44px;text-align:center"
                                   href="<?= e($reqHref) ?>">
                                    <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <?= $rpNeedCapConfirmCta ? 'Kiểm tra sức chứa &amp; giá' : 'Gửi yêu cầu đặt phòng' ?>
                                </a>
                                <?php else: ?>
                                <span class="bo-cap-badge bo-cap-badge--rose" style="width:100%;justify-content:center;text-align:center">
                                    Không đủ sức chứa trong <?= (int)$roomsDisplayVal ?> phòng<?= $rpRoomsNeeded !== null ? (' (dự kiến cần ' . (int)$rpRoomsNeeded . ' phòng)') : '' ?>
                                </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:18px">
                        <h3 style="margin:0 0 6px;font-size:15.5px;color:#0f172a"><i class="fa-solid fa-concierge-bell" style="color:#0284c7"></i> Chưa có thông tin phòng · Liên hệ tư vấn</h3>
                        <p style="margin:0 0 12px;font-size:13.5px;color:#475569;line-height:1.55">
                            Khách sạn hiện chưa có danh mục loại phòng trên hệ thống. Bạn có thể gửi yêu cầu để bộ phận tư vấn kiểm tra phòng trống và báo giá.
                        </p>
                        <a class="tvd-btn-orange btn-request-consult" data-hotel-id="<?= (int)$id ?>"
                           href="<?= BASE_URL ?>yeu-cau-dat-phong.php?hotel=<?= (int)$id ?>&amp;checkin=<?= e($checkinDisplay) ?>&amp;checkout=<?= e($checkoutDisplay) ?>&amp;adults=<?= (int)$guests ?>&amp;rooms=<?= (int)$roomsDisplayVal ?>">
                            <i class="fa-solid fa-paper-plane"></i> Liên hệ tư vấn
                        </a>
                    </div>
                    <?php endif; ?>
                    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                    (function(){
                        const ci = document.getElementById('refCheckin');
                        const co = document.getElementById('refCheckout');
                        const gu = document.getElementById('refGuests');
                        const ch = document.getElementById('refChildren');
                        const mode = document.getElementById('refRoomMode');
                        const rm = document.getElementById('refRooms');
                        function syncLinks(){
                            if (!ci || !co || !gu) return;
                            const adults = Math.max(1, parseInt(gu.value || '2', 10) || 2);
                            const children = ch ? Math.max(0, parseInt(ch.value || '0', 10) || 0) : 0;
                            const isAuto = !mode || mode.value === 'auto';
                            const manualRooms = rm ? Math.max(1, parseInt(rm.value || '1', 10) || 1) : 1;
                            document.querySelectorAll('.btn-request-booking[data-room-id]').forEach(function(a){
                                const rawMaxA = a.getAttribute('data-max-a') || '';
                                const rawMaxC = a.getAttribute('data-max-c') || '';
                                const rawMaxTot = a.getAttribute('data-max-total') || '';
                                const capUnknown = a.getAttribute('data-cap-unknown') === '1';
                                const maxA = rawMaxA ? parseInt(rawMaxA, 10) : 0;
                                const maxC = rawMaxC ? parseInt(rawMaxC, 10) : 0;
                                const maxTot = rawMaxTot ? parseInt(rawMaxTot, 10) : 0;
                                const childUnverified = a.getAttribute('data-child-unverified') === '1';
                                let needed = manualRooms;
                                if (isAuto) {
                                    if (maxA > 0) {
                                        needed = Math.max(1, Math.ceil(adults / maxA), (children > 0 && !childUnverified && maxC > 0) ? Math.ceil(children / maxC) : 1);
                                    } else if (maxTot > 0) {
                                        needed = Math.max(1, Math.ceil((adults + children) / maxTot));
                                    } else {
                                        needed = 1;
                                    }
                                }
                                const q = 'checkin=' + encodeURIComponent(ci.value) + '&checkout=' + encodeURIComponent(co.value)
                                    + '&adults=' + encodeURIComponent(adults) + '&children=' + encodeURIComponent(children)
                                    + '&rooms=' + encodeURIComponent(needed);
                                a.href = '<?= BASE_URL ?>yeu-cau-dat-phong.php?room=' + a.getAttribute('data-room-id') + '&' + q;
                                const isConditional = (maxA === 0 && maxTot > 0);
                                a.innerHTML = '<i class="fa-solid fa-paper-plane" aria-hidden="true"></i> ' + ((capUnknown || isConditional || (children > 0 && childUnverified)) ? 'Kiểm tra sức chứa &amp; giá' : 'Gửi yêu cầu đặt phòng');
                                const sub = a.closest('.tvd-room__right')?.querySelector('.tvd-room__sub');
                                if (sub && a.getAttribute('data-room-name')) {
                                    sub.textContent = needed + ' × ' + a.getAttribute('data-room-name');
                                }
                            });
                            document.querySelectorAll('.btn-request-consult[data-hotel-id]').forEach(function(a){
                                const rConsult = isAuto ? 1 : manualRooms;
                                const q = 'checkin=' + encodeURIComponent(ci.value) + '&checkout=' + encodeURIComponent(co.value)
                                    + '&adults=' + encodeURIComponent(adults) + '&children=' + encodeURIComponent(children)
                                    + '&rooms=' + encodeURIComponent(rConsult);
                                a.href = '<?= BASE_URL ?>yeu-cau-dat-phong.php?hotel=' + a.getAttribute('data-hotel-id') + '&' + q;
                            });
                        }
                        [ci, co, gu, ch, mode, rm].forEach(function(el){ if (el) el.addEventListener('change', syncLinks); });
                    })();
                    </script>
                    <?php else: ?>
                    <!-- Form lọc ngày -->
                    <form method="GET" action="<?= BASE_URL ?>chi-tiet-khach-san.php#rooms" class="tvd-room-bar" id="actRoomFilterForm">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <input type="hidden" name="dest_lat"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lat']) : '' ?>">
                        <input type="hidden" name="dest_lng"    value="<?= $destState['has_destination'] ? e((string)$destState['dest_lng']) : '' ?>">
                        <input type="hidden" name="dest_place"  value="<?= $destState['has_destination'] ? e((string)$destState['dest_place']) : '' ?>">
                        <input type="hidden" name="dest_source" value="<?= $destState['has_destination'] ? e((string)$destState['dest_source']) : '' ?>">
                        <?php foreach ($bedTypes as $keepBt): ?><input type="hidden" name="bed_types[]" value="<?= e($keepBt) ?>"><?php endforeach; ?>
                        <?php if (!empty($bedTypes)): ?><input type="hidden" name="bed_mode" value="<?= e($bedMode) ?>"><?php endif; ?>
                        <?php if ($detailTripType !== ''): ?><input type="hidden" name="trip_type" value="<?= e($detailTripType) ?>"><?php endif; ?>
                        <?php if ($detailServiceBudget !== null): ?><input type="hidden" name="service_budget" value="<?= e((string)(int)$detailServiceBudget) ?>"><?php endif; ?>
                        <?php if (!empty($detailPreselectedAiSvc)): ?><input type="hidden" name="ai_svc_confirmed" value="1"><?php endif; ?>
                        <?php foreach (array_keys($detailPreselectedAiSvc) as $keepSid): ?><input type="hidden" name="ai_svc[]" value="<?= (int)$keepSid ?>"><?php endforeach; ?>
                        <div class="tvd-rf">
                            <label for="actCheckin"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Nhận phòng</label>
                            <input type="date" id="actCheckin" name="checkin" value="<?= e($checkinDisplay) ?>" min="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="tvd-rf">
                            <label for="actCheckout"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Trả phòng</label>
                            <input type="date" id="actCheckout" name="checkout" value="<?= e($checkoutDisplay) ?>" min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                        </div>
                        <div class="tvd-rf">
                            <label for="actGuests"><i class="fa-solid fa-user" aria-hidden="true"></i> Người lớn</label>
                            <input type="number" id="actGuests" name="adults" value="<?= (int)$guests ?>" min="1" max="50">
                        </div>
                        <div class="tvd-rf">
                            <label for="actChildren"><i class="fa-solid fa-child" aria-hidden="true"></i> Trẻ em</label>
                            <input type="number" id="actChildren" name="children" value="<?= (int)$children ?>" min="0" max="20">
                        </div>
                        <input type="hidden" name="room_mode" value="manual">
                        <div class="tvd-rf">
                            <label for="actRooms"><i class="fa-solid fa-door-closed" aria-hidden="true"></i> Số phòng</label>
                            <input type="number" id="actRooms" name="rooms" value="<?= max(1, (int)$roomsDisplayVal) ?>" min="1" max="20">
                        </div>
                        <button type="submit" class="tvd-btn-update">
                            <i class="fa-solid fa-rotate"></i> Cập nhật
                        </button>
                    </form>
                    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                    (function(){
                        var am = document.getElementById('actRoomMode');
                        var ar = document.getElementById('actRooms');
                        if (am && ar) am.addEventListener('change', function(){
                            var isAuto = (am.value === 'auto');
                            ar.disabled = isAuto;
                            if (isAuto) ar.value = '';
                            else if (!ar.value) ar.value = '1';
                        });
                    })();
                    </script>

                    <?php
                    // [BC176] Hiển thị hộp Tổ hợp phòng đề xuất (hỗ trợ cả tổ hợp đồng nhất & hỗn hợp 1×Double + 1×Twin) với 1-click đặt ngay
                    $activeBestPlan = is_array($detailActiveEval['best_plan'] ?? null) ? $detailActiveEval['best_plan'] : null;
                    if ($hasVerifiedCommercialContract && $activeBestPlan && !empty($activeBestPlan['verified_inventory']) && ((int)$activeBestPlan['total_rooms'] >= 2 || !empty($bedTypes))):
                        $comboDirectParams = [
                            'hotel_id' => $id,
                            'checkin'  => $checkinDisplay,
                            'checkout' => $checkoutDisplay,
                            'adults'   => $guests,
                            'guests'   => $guests,
                            'children' => $children,
                        ];
                        if (function_exists('appendDestinationParamsToArray')) {
                            $comboDirectParams = appendDestinationParamsToArray($comboDirectParams, $destState ?? null);
                        }
                        $comboQueryParts = [http_build_query($comboDirectParams)];
                        foreach (($activeBestPlan['checkout_items'] ?? []) as $cRid => $cQty) {
                            $comboQueryParts[] = 'items[' . (int)$cRid . ']=' . (int)$cQty;
                        }
                        $comboCheckoutUrl = BASE_URL . 'dat-phong.php?' . implode('&', $comboQueryParts);
                    ?>
                    <div id="boDetailComboBox" style="margin:0 0 14px;padding:13px 15px;border-radius:12px;background:#F0FDF4;border:1.5px solid #BBF7D0;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
                        <div style="flex:1;min-width:240px">
                            <div style="font-size:13px;font-weight:800;color:#166534;display:flex;align-items:center;gap:6px">
                                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                                <span>Phương án tối ưu cho <?= e($demand['summary_label']) ?></span>
                            </div>
                            <div style="font-size:14px;font-weight:700;color:#0F172A;margin-top:3px">
                                <?= e((string)$activeBestPlan['label']) ?>
                                <?php if (!empty($activeBestPlan['bed_summary_vi'])): ?>
                                <span style="font-weight:500;color:#475569"> · <?= e((string)$activeBestPlan['bed_summary_vi']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:12.5px;color:#475569;margin-top:3px">
                                Tổng sức chứa: <strong><?= (int)$activeBestPlan['total_max_adults'] ?> người lớn<?= (int)$activeBestPlan['total_max_children'] > 0 ? (', ' . (int)$activeBestPlan['total_max_children'] . ' trẻ em') : '' ?></strong>
                                · Tổng giá <?= (int)$soDem ?> đêm: <strong style="color:#C2410C"><?= formatPrice((float)$activeBestPlan['total_price']) ?></strong>
                            </div>
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                            <?php if (function_exists('boRenderTripContextSummaryBar')) {
                        echo boRenderTripContextSummaryBar([
                            'context'       => $tripCtx,
                            'base_url'      => BASE_URL . 'chi-tiet-khach-san.php',
                            'preserve_keys' => ['id', 'slug', 'checkin', 'checkout', 'adults', 'guests', 'children', 'rooms', 'room_mode'],
                        ]);
                    } ?>
                    <?php if (!empty($enableMultiRoomCart)): ?>
                            <button type="button" id="boPrefillBestComboBtn"
                                    data-combo-items="<?= e(json_encode($activeBestPlan['checkout_items'] ?? [], JSON_UNESCAPED_UNICODE)) ?>"
                                    style="padding:9px 13px;border-radius:8px;border:1px solid #0194F3;background:#fff;color:#0194F3;font-size:13px;font-weight:700;cursor:pointer">
                                Chọn tổ hợp này
                            </button>
                            <?php endif; ?>
                            <a href="<?= e($comboCheckoutUrl) ?>" class="tvd-btn-orange" style="text-decoration:none;padding:9px 15px;font-size:13.5px">
                                <i class="fa-solid fa-calendar-check" aria-hidden="true"></i> Đặt tổ hợp phòng này
                            </a>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Danh sách phòng (khách sạn active) -->
                    <?php if (!$hasActiveRoomsInDb): ?>
                    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:18px">
                        <h3 style="margin:0 0 6px;font-size:15.5px;color:#0f172a"><i class="fa-solid fa-concierge-bell" style="color:#0284c7"></i> Chưa có thông tin phòng · Liên hệ tư vấn</h3>
                        <p style="margin:0 0 12px;font-size:13.5px;color:#475569;line-height:1.55">
                            Khách sạn hiện chưa có danh mục loại phòng được công bố. Bạn có thể gửi yêu cầu để được tư vấn trực tiếp.
                        </p>
                        <a class="tvd-btn-orange btn-request-consult"
                           href="<?= BASE_URL ?>yeu-cau-dat-phong.php?hotel=<?= (int)$id ?>&amp;checkin=<?= e($checkinDisplay) ?>&amp;checkout=<?= e($checkoutDisplay) ?>&amp;adults=<?= (int)$guests ?>&amp;children=<?= (int)$children ?>&amp;rooms=<?= (int)$roomsDisplayVal ?>">
                            <i class="fa-solid fa-paper-plane"></i> Liên hệ tư vấn
                        </a>
                    </div>
                    <?php elseif (!empty($danhSachPhong)): ?>
                    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                    window.BO_DETAIL_INIT_AI_SVC = <?= json_encode(array_values(array_map('intval', array_keys($detailPreselectedAiSvc))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                    window.getSelectedDetailAiServices = function() {
                        var boxes = document.querySelectorAll('.tvd-ai-svc-checkbox');
                        if (!boxes.length) {
                            return Array.isArray(window.BO_DETAIL_INIT_AI_SVC) ? window.BO_DETAIL_INIT_AI_SVC.slice() : [];
                        }
                        var out = [];
                        boxes.forEach(function(cb) {
                            if (cb.checked) {
                                var sid = parseInt(cb.value, 10);
                                if (sid > 0 && out.indexOf(sid) === -1) out.push(sid);
                            }
                        });
                        return out;
                    };
                    function chooseRoomWithQty(btn) {
                        var qtyId    = btn.getAttribute('data-qty');
                        var base     = btn.getAttribute('data-base');
                        var maxAvail = parseInt(btn.getAttribute('data-max') || '0', 10);
                        var select   = document.getElementById(qtyId);
                        var rooms    = select ? parseInt(select.value, 10) : 0;
                        if (!rooms || rooms < 1 || maxAvail < 1 || rooms > maxAvail) {
                            alert('Số lượng phòng chọn không hợp lệ hoặc vượt quá số phòng còn trống.');
                            return false;
                        }
                        var url = base + '&rooms=' + rooms;
                        var selSvcs = window.getSelectedDetailAiServices();
                        if (selSvcs.length) {
                            url += '&ai_svc_confirmed=1&' + selSvcs.map(function(s){ return 'ai_svc[]=' + encodeURIComponent(s); }).join('&');
                        }
                        var tripEl = document.getElementById('detailAiTripType');
                        if (tripEl && tripEl.value) {
                            url += '&trip_type=' + encodeURIComponent(tripEl.value);
                        }
                        var bdgEl = document.getElementById('detailAiSvcBudget');
                        if (bdgEl && bdgEl.value.trim() !== '') {
                            url += '&service_budget=' + encodeURIComponent(bdgEl.value.trim());
                        }
                        window.location.href = url;
                    }
                    </script>
                    <?php if (function_exists('boRenderTripContextSummaryBar')) {
                        echo boRenderTripContextSummaryBar([
                            'context'       => $tripCtx,
                            'base_url'      => BASE_URL . 'chi-tiet-khach-san.php',
                            'preserve_keys' => ['id', 'slug', 'checkin', 'checkout', 'adults', 'guests', 'children', 'rooms', 'room_mode'],
                        ]);
                    } ?>
                    <?php if (!empty($enableMultiRoomCart)): ?>
                    <div id="boMultiRoomCartBar" style="display:none;margin:0 0 16px;padding:12px 16px;border-radius:12px;background:#F0F9FF;border:1.5px solid #BAE6FD;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
                        <div style="flex:1;min-width:240px">
                            <div style="font-size:13.5px;font-weight:800;color:#0369A1;display:flex;align-items:center;gap:6px">
                                <i class="fa-solid fa-bed" style="color:#0194F3"></i>
                                <span>Phòng đã chọn trong đơn</span>
                            </div>
                            <div id="boMultiRoomCartDetails" style="font-size:12.5px;color:#334155;margin-top:4px;line-height:1.45"></div>
                            <div id="boMultiRoomCartCapStatus" style="font-size:12px;margin-top:4px;display:none"></div>
                        </div>
                        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                            <div style="text-align:right">
                                <div style="font-size:11px;color:#64748b;font-weight:600">Tạm tính (<?= (int)$soDem ?> đêm)</div>
                                <div id="boMultiRoomCartTotal" style="font-size:17px;font-weight:800;color:#FF5E1F">0 ₫</div>
                            </div>
                            <button type="button" id="boMultiRoomClearBtn" style="display:none;padding:8px 12px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;color:#475569;font-size:12.5px;font-weight:700;cursor:pointer">
                                Hủy chọn
                            </button>
                            <button type="button" id="boMultiRoomCheckoutBtn" disabled style="padding:10px 18px;border-radius:8px;border:1px solid #cbd5e1;background:#e2e8f0;color:#475569;font-size:13.5px;font-weight:700;cursor:not-allowed;display:inline-flex;align-items:center;gap:7px">
                                <i class="fa-solid fa-calendar-check"></i>
                                <span>Tiếp tục đặt phòng</span>
                            </button>
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="room-list">
                        <?php foreach ($danhSachPhong as $phong):
                            $tnPhong = $tienNghiPhong[$phong['Ma_Loai_Phong']] ?? [];
                            include __DIR__ . '/includes/room-card-8215.php';
                        endforeach; ?>
                    </div>
                    <?php if (!empty($enableMultiRoomCart)):
                        $multiCartBaseParams = [
                            'hotel_id' => $id,
                            'checkin'  => $checkinDisplay,
                            'checkout' => $checkoutDisplay,
                            'adults'   => $guests,
                            'guests'   => $guests,
                        ];
                        if ($children > 0) $multiCartBaseParams['children'] = $children;
                        if (function_exists('appendDestinationParamsToArray')) {
                            $multiCartBaseParams = appendDestinationParamsToArray($multiCartBaseParams, $destState ?? null);
                        }
                    ?>
                    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                    (function(){
                        var reqAdults   = <?= (int)$guests ?>;
                        var reqChildren = <?= (int)$children ?>;
                        var baseUrl     = <?= json_encode(BASE_URL . 'dat-phong.php?' . http_build_query($multiCartBaseParams), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                        var detailsEl   = document.getElementById('boMultiRoomCartDetails');
                        var capEl       = document.getElementById('boMultiRoomCartCapStatus');
                        var totalEl     = document.getElementById('boMultiRoomCartTotal');
                        var checkoutBtn = document.getElementById('boMultiRoomCheckoutBtn');
                        var clearBtn    = document.getElementById('boMultiRoomClearBtn');
                        if (!checkoutBtn) return;

                        function fmtVnd(n) { return Math.round(n).toLocaleString('vi-VN') + ' ₫'; }

                        function readCartState() {
                            var items = [];
                            var totalRooms = 0, totalAdultsCap = 0, totalChildCap = 0, totalOverallCap = 0, sumSupervisedChildCap = 0, sumJointSupCap = 0, totalVnd = 0;
                            document.querySelectorAll('.bo-mrcart-qty-input').forEach(function(inp){
                                var maxAv = parseInt(inp.getAttribute('data-cart-max-avail') || '0', 10);
                                var val = Math.max(0, Math.min(maxAv, parseInt(inp.value || '0', 10) || 0));
                                inp.value = val;
                                if (val > 0) {
                                    var rid = parseInt(inp.getAttribute('data-cart-room-id') || '0', 10);
                                    var rName = inp.getAttribute('data-cart-room-name') || ('Phòng #' + rid);
                                    var onePrice = parseFloat(inp.getAttribute('data-cart-one-room-total') || '0') || 0;
                                    var maxA = parseInt(inp.getAttribute('data-cart-max-adults') || '2', 10);
                                    var maxC = parseInt(inp.getAttribute('data-cart-max-children') || '0', 10);
                                    var maxT = parseInt(inp.getAttribute('data-cart-max-total') || String(maxA + maxC), 10);
                                    var cSup = Math.min(maxC, Math.max(0, maxT - 1));
                                    var tSup = Math.min(maxA + cSup, maxT);
                                    items.push({ rid: rid, name: rName, qty: val, subtotal: onePrice * val });
                                    totalRooms += val;
                                    totalAdultsCap += maxA * val;
                                    totalChildCap += maxC * val;
                                    totalOverallCap += maxT * val;
                                    sumSupervisedChildCap += cSup * val;
                                    sumJointSupCap += tSup * val;
                                    totalVnd += onePrice * val;
                                }
                            });
                            items.sort(function(a, b){ return a.rid - b.rid; });
                            return {
                                items: items,
                                totalRooms: totalRooms,
                                totalAdultsCap: totalAdultsCap,
                                totalChildCap: totalChildCap,
                                totalOverallCap: totalOverallCap,
                                sumSupervisedChildCap: sumSupervisedChildCap,
                                sumJointSupCap: sumJointSupCap,
                                totalVnd: totalVnd
                            };
                        }

                        var lastCartSig = '';
                        function emitCartRoomChange(st) {
                            var rids = st.items.map(function(it){ return it.rid; });
                            var sig = st.items.map(function(it){ return it.rid + ':' + it.qty; }).join(',') + '|' + st.totalRooms;
                            if (sig === lastCartSig) return;
                            lastCartSig = sig;
                            window.dispatchEvent(new CustomEvent('bo:roomCartChanged', {
                                detail: { roomIds: rids, totalRooms: st.totalRooms }
                            }));
                        }

                        function syncCartUi() {
                            var st = readCartState();
                            var barEl = document.getElementById('boMultiRoomCartBar');
                            if (totalEl) totalEl.textContent = fmtVnd(st.totalVnd);
                            if (st.totalRooms === 0) {
                                if (barEl) barEl.style.display = 'none';
                                if (detailsEl) detailsEl.textContent = '';
                                if (capEl) capEl.style.display = 'none';
                                if (clearBtn) clearBtn.style.display = 'none';
                                checkoutBtn.disabled = true;
                                checkoutBtn.style.background = '#e2e8f0';
                                checkoutBtn.style.color = '#475569';
                                checkoutBtn.style.borderColor = '#cbd5e1';
                                checkoutBtn.style.cursor = 'not-allowed';
                                emitCartRoomChange(st);
                                return;
                            }
                            if (barEl) barEl.style.display = 'flex';
                            if (clearBtn) clearBtn.style.display = 'inline-block';
                            var summaryParts = st.items.map(function(it){ return it.name + ' ×' + it.qty; });
                            if (detailsEl) {
                                detailsEl.textContent = 'Đã chọn ' + st.totalRooms + ' phòng: ' + summaryParts.join(' + ');
                            }
                            // [BC179 AUD-BC179-07 VULN-GC-01 FIX] Theorem-1 Adult Supervision & Conservation Check
                            var adultsPerRoomOk = (reqAdults >= st.totalRooms);
                            var capOk = adultsPerRoomOk
                                && (st.totalAdultsCap >= reqAdults)
                                && (st.sumSupervisedChildCap >= reqChildren)
                                && (st.sumJointSupCap >= (reqAdults + reqChildren))
                                && (st.totalRooms <= 20);
                            if (capEl) {
                                capEl.style.display = 'block';
                                if (st.totalRooms > 20) {
                                    capEl.style.color = '#b91c1c';
                                    capEl.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> Tổng số phòng vượt giới hạn 20 phòng/đơn.';
                                } else if (!adultsPerRoomOk) {
                                    capEl.style.color = '#b91c1c';
                                    capEl.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> Mỗi phòng lưu trú cần có ít nhất 1 người lớn đi kèm: không thể chọn ' + st.totalRooms + ' phòng cho ' + reqAdults + ' người lớn.';
                                } else if (capOk) {
                                    capEl.style.color = '#166534';
                                    capEl.innerHTML = '<i class="fa-solid fa-circle-check"></i> Đủ sức chứa cho ' + reqAdults + ' người lớn' + (reqChildren > 0 ? (', ' + reqChildren + ' trẻ em') : '') + '.';
                                } else if (st.sumSupervisedChildCap < reqChildren) {
                                    capEl.style.color = '#b45309';
                                    capEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Mỗi phòng có trẻ em cần ít nhất 1 người lớn đi kèm (sức chứa trẻ em hợp lệ hiện tại: ' + st.sumSupervisedChildCap + '/' + reqChildren + ') — vui lòng chọn hạng phòng gia đình hoặc sức chứa lớn hơn.';
                                } else {
                                    capEl.style.color = '#b45309';
                                    capEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Sức chứa hiện tại (' + st.totalAdultsCap + ' người lớn, ' + st.sumSupervisedChildCap + ' trẻ em) chưa đủ cho ' + reqAdults + ' người lớn' + (reqChildren > 0 ? (', ' + reqChildren + ' trẻ em') : '') + ' — vui lòng chọn thêm phòng.';
                                }
                            }
                            checkoutBtn.disabled = !capOk;
                            checkoutBtn.style.background = capOk ? '#0194F3' : '#e2e8f0';
                            checkoutBtn.style.color = capOk ? '#ffffff' : '#475569';
                            checkoutBtn.style.borderColor = capOk ? '#0194F3' : '#cbd5e1';
                            checkoutBtn.style.cursor = capOk ? 'pointer' : 'not-allowed';
                            emitCartRoomChange(st);
                        }
                        // Đảm bảo không bị trình duyệt tự điền lại số lượng cũ khi tải trang
                        document.querySelectorAll('.bo-mrcart-qty-input').forEach(function(inp){ inp.value = '0'; });
                        syncCartUi();

                        // [BC179 DEF-BC179-UI-01 FIX] CSP-safe delegated stepper listener:
                        // cập nhật #boCartQty_* trong [0, max], phát sự kiện input/change, đồng bộ #boMultiRoomCartBar
                        // và kích hoạt bo:roomCartChanged -> POST /api/service-recommendations.php
                        if (!window.__boMrCartStepperBound) {
                            window.__boMrCartStepperBound = true;
                            document.addEventListener('click', function(ev){
                                var btn = ev.target && ev.target.closest ? ev.target.closest('button.bo-mrcart-step-btn[data-cart-step]') : null;
                                if (!btn) return;
                                ev.preventDefault();
                                var rid = btn.getAttribute('data-cart-target');
                                var step = parseInt(btn.getAttribute('data-cart-step') || '0', 10);
                                if (isNaN(step) || step === 0) return;
                                var picker = btn.closest ? btn.closest('.bo-mrcart-picker') : null;
                                var inp = (rid ? document.getElementById('boCartQty_' + rid) : null)
                                    || (picker ? picker.querySelector('.bo-mrcart-qty-input') : null);
                                if (!inp) return;
                                var minAv = parseInt(inp.getAttribute('min') || '0', 10);
                                if (isNaN(minAv) || minAv < 0) minAv = 0;
                                var maxAv = parseInt(inp.getAttribute('data-cart-max-avail') || inp.getAttribute('max') || '0', 10);
                                if (isNaN(maxAv) || maxAv < 0) maxAv = 0;
                                var cur = parseInt(inp.value || '0', 10);
                                if (isNaN(cur)) cur = 0;
                                var nextVal = Math.max(minAv, Math.min(maxAv, cur + step));
                                inp.value = String(nextVal);
                                inp.dispatchEvent(new Event('input', { bubbles: true }));
                                inp.dispatchEvent(new Event('change', { bubbles: true }));
                                syncCartUi();
                            });
                        }
                        document.querySelectorAll('.bo-mrcart-qty-input').forEach(function(inp){
                            inp.addEventListener('change', syncCartUi);
                            inp.addEventListener('input', syncCartUi);
                        });
                        if (clearBtn) {
                            clearBtn.addEventListener('click', function(){
                                document.querySelectorAll('.bo-mrcart-qty-input').forEach(function(inp){
                                    inp.value = '0';
                                    inp.dispatchEvent(new Event('input', { bubbles: true }));
                                    inp.dispatchEvent(new Event('change', { bubbles: true }));
                                });
                                syncCartUi();
                            });
                        }
                        var prefillBtn = document.getElementById('boPrefillBestComboBtn');
                        if (prefillBtn) {
                            prefillBtn.addEventListener('click', function(){
                                try {
                                    var map = JSON.parse(prefillBtn.getAttribute('data-combo-items') || '{}');
                                    document.querySelectorAll('.bo-mrcart-qty-input').forEach(function(inp){
                                        var rid = inp.getAttribute('data-cart-room-id');
                                        inp.value = String((rid && map[rid]) ? parseInt(map[rid], 10) : 0);
                                        inp.dispatchEvent(new Event('input', { bubbles: true }));
                                        inp.dispatchEvent(new Event('change', { bubbles: true }));
                                    });
                                    syncCartUi();
                                    var cartBar = document.getElementById('boMultiRoomCartBar');
                                    if (cartBar) cartBar.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                } catch (e) {}
                            });
                        }
                        checkoutBtn.addEventListener('click', function(){
                            var st = readCartState();
                            if (!st.items.length || checkoutBtn.disabled) return;
                            var url = baseUrl;
                            if (st.items.length === 1) {
                                url += '&room_id=' + encodeURIComponent(st.items[0].rid) + '&rooms=' + encodeURIComponent(st.items[0].qty);
                            } else {
                                st.items.forEach(function(it){
                                    url += '&items[' + encodeURIComponent(it.rid) + ']=' + encodeURIComponent(it.qty);
                                });
                            }
                            if (typeof window.getSelectedDetailAiServices === 'function') {
                                var selSvcs = window.getSelectedDetailAiServices();
                                if (selSvcs.length) {
                                    url += '&ai_svc_confirmed=1&' + selSvcs.map(function(s){ return 'ai_svc[]=' + encodeURIComponent(s); }).join('&');
                                }
                            }
                            var tripEl = document.getElementById('detailAiTripType');
                            if (tripEl && tripEl.value) url += '&trip_type=' + encodeURIComponent(tripEl.value);
                            var bdgEl = document.getElementById('detailAiSvcBudget');
                            if (bdgEl && bdgEl.value.trim() !== '') url += '&service_budget=' + encodeURIComponent(bdgEl.value.trim());
                            window.location.href = url;
                        });
                        syncCartUi();
                    })();
                    </script>
                    <?php endif; ?>
                    <?php else: ?>
                    <div class="no-results" style="padding:24px 0">
                        <div class="no-results__icon"><i class="fa-solid fa-door-closed"></i></div>
                        <h3>Không có phòng phù hợp sức chứa</h3>
                        <p>Không có loại phòng nào đáp ứng sức chứa cho <?= (int)$guests ?> người lớn<?= $children > 0 ? ', ' . (int)$children . ' trẻ em' : '' ?><?= $roomMode === 'manual' ? (' với ' . (int)$roomsDisplayVal . ' phòng') : '' ?>. Hãy thử tăng số phòng hoặc dùng chế độ Tự đề xuất phòng.</p>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($soldOutAltDates) || !empty($soldOutAltHotels)): ?>
                    <div id="boSoldOutAlternativesBox" style="margin-top:16px;padding:16px;border-radius:12px;background:#fff7ed;border:1.5px solid #fdba74">
                        <div style="font-size:14.5px;font-weight:800;color:#9a3412;margin-bottom:8px;display:flex;align-items:center;gap:7px">
                            <i class="fa-solid fa-calendar-days"></i>
                            <span>Gợi ý ngày lưu trú / khách sạn thay thế còn phòng trống</span>
                        </div>
                        <?php if (!empty($soldOutAltDates)): ?>
                        <div style="margin-bottom:12px">
                            <div style="font-size:12.5px;font-weight:700;color:#7c2d12;margin-bottom:6px">Các ngày gần nhất còn phòng tại <?= e($ks['Ten_Khach_San']) ?>:</div>
                            <div style="display:flex;flex-wrap:wrap;gap:8px">
                                <?php foreach ($soldOutAltDates as $ad): ?>
                                <a href="<?= e($ad['url']) ?>" style="display:inline-flex;flex-direction:column;gap:2px;padding:8px 12px;border-radius:9px;background:#fff;border:1px solid #fdba74;text-decoration:none;color:#0f172a;font-size:12.5px">
                                    <strong><?= e(boFormatVnDate($ad['checkin'])) ?> → <?= e(boFormatVnDate($ad['checkout'])) ?></strong>
                                    <span style="color:#0369a1;font-size:11.8px"><?= e($ad['room_name']) ?> · từ <?= formatPrice($ad['avg_price']) ?>/đêm</span>
                                </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($soldOutAltHotels)): ?>
                        <div>
                            <div style="font-size:12.5px;font-weight:700;color:#7c2d12;margin-bottom:6px">Khách sạn thay thế còn phòng trống ngày <?= e(boFormatVnDate($checkinDisplay)) ?> → <?= e(boFormatVnDate($checkoutDisplay)) ?>:</div>
                            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px">
                                <?php foreach ($soldOutAltHotels as $ah): ?>
                                <a href="<?= e($ah['url']) ?>" style="display:flex;gap:10px;align-items:center;padding:8px;border-radius:10px;background:#fff;border:1px solid #fed7aa;text-decoration:none;color:#0f172a">
                                    <img src="<?= e($ah['image']) ?>" alt="<?= e($ah['name']) ?>" style="width:54px;height:54px;border-radius:8px;object-fit:cover;flex-shrink:0" loading="lazy" decoding="async" width="54" height="54">
                                    <div style="min-width:0">
                                        <div style="font-size:12.8px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($ah['name']) ?></div>
                                        <div style="font-size:11.5px;color:#475569"><?= e($ah['city']) ?> · Còn <?= (int)$ah['min_avail'] ?> phòng</div>
                                        <div style="font-size:12px;font-weight:800;color:var(--bo-cta-text,#C2410C)">Từ <?= formatPrice($ah['min_price']) ?>/đêm</div>
                                    </div>
                                </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </section>

                <!-- DỊCH VỤ ĐI KÈM GỢI Ý BỞI AI (TƯƠNG TÁC CHỌN & MANG SANG ĐẶT PHÒNG) -->
                <?php if (!empty($dichVuDiKem)):
                    $firstRoomForAiSvc = !empty($danhSachPhong[0]['Ma_Loai_Phong']) ? (int)$danhSachPhong[0]['Ma_Loai_Phong'] : null;
                    $detailAiSvcRes = brRecommendServicesForCheckout(
                        $db,
                        $id,
                        $firstRoomForAiSvc,
                        $guests,
                        $children,
                        $soDem,
                        $detailTripType,
                        $detailServiceNeeds,
                        5,
                        $detailServiceBudget,
                        $checkoutDisplay,
                        $roomsDisplayVal,
                        $firstRoomForAiSvc !== null ? [$firstRoomForAiSvc] : [],
                        $checkinDisplay
                    );
                    $detailIncludedSvcs   = is_array($detailAiSvcRes['included'] ?? null) ? $detailAiSvcRes['included'] : [];
                    $detailSelectableSvcs = is_array($detailAiSvcRes['all_ranked'] ?? null) ? $detailAiSvcRes['all_ranked'] : [];
                    $detailInferredCtx    = is_array($detailAiSvcRes['inferred_context'] ?? null) ? $detailAiSvcRes['inferred_context'] : [];
                    $detailTopRecIds = [];
                    foreach ((array)($detailAiSvcRes['recommended'] ?? []) as $recItem) {
                        if (!empty($recItem['service_id'])) $detailTopRecIds[(int)$recItem['service_id']] = true;
                    }
                    // Nếu khách sạn có dịch vụ chưa xác minh cũ nhưng không nằm trong selectable/included, vẫn tách rõ Bao_Gom_Trong_Gia_Phong=1
                    if (empty($detailIncludedSvcs) && empty($detailSelectableSvcs)) {
                        foreach ($dichVuDiKem as $dv) {
                            if (!empty($dv['Bao_Gom_Trong_Gia_Phong'])) {
                                $detailIncludedSvcs[] = [
                                    'service_id'   => (int)$dv['Ma_Dich_Vu'],
                                    'service_name' => (string)$dv['Ten_Dich_Vu'],
                                    'unit'         => trim((string)($dv['Don_Vi_Tinh'] ?? '')),
                                    'description'  => trim((string)($dv['Mo_Ta'] ?? '')),
                                ];
                            }
                        }
                    }
                ?>
                <section class="tvd-card" id="services"
                         data-hotel-id="<?= (int)$id ?>"
                         data-room-id="<?= $firstRoomForAiSvc !== null ? (int)$firstRoomForAiSvc : 0 ?>"
                         data-room-ids="<?= $firstRoomForAiSvc !== null ? (int)$firstRoomForAiSvc : '' ?>"
                         data-adults="<?= (int)$guests ?>"
                         data-children="<?= (int)$children ?>"
                         data-nights="<?= (int)$soDem ?>"
                         data-rooms="<?= (int)$roomsDisplayVal ?>"
                         data-checkin="<?= e($checkinDisplay) ?>"
                         data-checkout="<?= e($checkoutDisplay) ?>">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px">
                        <h2 class="tvd-card-title" style="margin:0">
                            <i class="fa-solid fa-concierge-bell" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Dịch vụ đi kèm tùy chọn
                        </h2>
                        <span class="bo-badge bo-badge--info" id="detailAiSourceBadge">
                            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                            <?= !empty($detailInferredCtx['label_vi']) ? ('Gợi ý phù hợp · ' . e((string)$detailInferredCtx['label_vi'])) : 'Gợi ý phù hợp cho kỳ nghỉ' ?>
                        </span>
                    </div>
                    <p class="tvd-services-sub" style="margin-bottom:12px">
                        <i class="fa-solid fa-circle-info" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i>
                        <span>Chọn phòng hoặc mục đích chuyến đi để tự động cập nhật dịch vụ phù hợp — mọi dịch vụ trả phí luôn bỏ chọn mặc định cho đến khi bạn chủ động tích chọn.</span>
                    </p>

                    <!-- Thanh lọc nhu cầu dịch vụ -->
                    <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;margin-bottom:14px">
                        <label for="detailAiTripType" style="font-size:12.5px;font-weight:700;color:#334155;display:inline-flex;align-items:center;gap:6px">
                            Chuyến đi:
                            <select id="detailAiTripType" style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;background:#fff">
                                <option value="" <?= $detailTripType === '' ? 'selected' : '' ?>>-- Tự nhận diện theo đoàn khách --</option>
                                <option value="cong_tac" <?= $detailTripType === 'cong_tac' ? 'selected' : '' ?>>Công tác</option>
                                <option value="nghi_duong" <?= $detailTripType === 'nghi_duong' ? 'selected' : '' ?>>Nghỉ dưỡng</option>
                                <option value="gia_dinh" <?= $detailTripType === 'gia_dinh' ? 'selected' : '' ?>>Gia đình</option>
                                <option value="cap_doi" <?= $detailTripType === 'cap_doi' ? 'selected' : '' ?>>Cặp đôi</option>
                                <option value="nhom_ban" <?= $detailTripType === 'nhom_ban' ? 'selected' : '' ?>>Nhóm đông</option>
                                <option value="tiet_kiem" <?= $detailTripType === 'tiet_kiem' ? 'selected' : '' ?>>Tiết kiệm</option>
                                <option value="luu_tru_dai_ngay" <?= $detailTripType === 'luu_tru_dai_ngay' ? 'selected' : '' ?>>Lưu trú dài ngày</option>
                            </select>
                        </label>
                        <label for="detailAiSvcBudget" style="font-size:12.5px;font-weight:700;color:#334155;display:inline-flex;align-items:center;gap:6px">
                            Ngân sách DV:
                            <input type="number" id="detailAiSvcBudget" min="0" step="50000" placeholder="VD: 200000"
                                   value="<?= $detailServiceBudget !== null ? e((string)(int)$detailServiceBudget) : '' ?>"
                                   style="width:125px;padding:6px 9px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;background:#fff">
                        </label>
                        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                            <?php foreach (['an_uong' => 'Ăn uống', 'dua don san bay' => 'Đưa đón sân bay', 'spa' => 'Spa / Thư giãn', 'giat ui' => 'Giặt ủi'] as $dnk => $dnl):
                                $dnAct = in_array($dnk, $detailServiceNeeds, true);
                            ?>
                            <button type="button" class="detail-ai-need-chip <?= $dnAct ? 'is-active' : '' ?>" data-need="<?= e($dnk) ?>"
                                    style="border:1px solid <?= $dnAct ? '#0064D2' : '#cbd5e1' ?>;background:<?= $dnAct ? '#0064D2' : '#fff' ?>;color:<?= $dnAct ? '#fff' : '#334155' ?>;border-radius:999px;padding:4px 10px;font-size:12px;font-weight:600;cursor:pointer">
                                <?= e($dnl) ?>
                            </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div id="detailAiIncludedWrap">
                    <?php if (!empty($detailIncludedSvcs)): ?>
                    <div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:10px 12px;margin-bottom:14px">
                        <div style="font-size:12.5px;font-weight:700;color:#5b21b6;margin-bottom:6px">
                            <i class="fa-solid fa-gift"></i> Đã bao gồm trong giá phòng (0 ₫ — không cần chọn mua thêm)
                        </div>
                        <div style="display:flex;flex-wrap:wrap;gap:6px">
                            <?php foreach ($detailIncludedSvcs as $inc): ?>
                            <span style="background:#fff;border:1px solid #ddd6fe;color:#5b21b6;font-size:12px;padding:4px 10px;border-radius:999px;font-weight:600">
                                <i class="fa-solid fa-check"></i> <?= e((string)$inc['service_name']) ?><?php if (!empty($inc['unit'])): ?> (<?= e((string)$inc['unit']) ?>)<?php endif; ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    </div>

                    <div id="detailAiServicesGrid" class="tvd-services-grid">
                        <?php if (!empty($detailSelectableSvcs)): ?>
                            <?php foreach ($detailSelectableSvcs as $svIdx => $sv):
                                $sid       = (int)$sv['service_id'];
                                $svFree    = !empty($sv['is_free']);
                                $svPrice   = $sv['price_vnd'] !== null ? (float)$sv['price_vnd'] : null;
                                $svUnit    = trim((string)($sv['unit'] ?? ''));
                                $svScore   = (float)($sv['score'] ?? 0);
                                $svIsTop   = isset($detailTopRecIds[$sid]) || ($svIdx < 2 && $svScore >= 0.60);
                                $svChecked = isset($detailPreselectedAiSvc[$sid]);
                                $svOverBdg = !empty($sv['over_service_budget']);
                            ?>
                            <label class="tvd-service-item detail-ai-svc-card" style="cursor:pointer;border:1.5px solid <?= $svChecked ? '#0064D2' : ($svIsTop ? '#BFDBFE' : '#e2e8f0') ?>;background:<?= $svChecked ? '#EFF6FF' : '#fff' ?>;display:block">
                                <div class="tvd-service-top" style="align-items:flex-start;gap:8px">
                                    <span style="display:flex;align-items:flex-start;gap:8px">
                                        <input type="checkbox" class="tvd-ai-svc-checkbox" value="<?= $sid ?>" <?= $svChecked ? 'checked' : '' ?> style="margin-top:3px;width:16px;height:16px">
                                        <span class="tvd-service-name"><?= e((string)$sv['service_name']) ?></span>
                                    </span>
                                    <span style="display:flex;flex-wrap:wrap;gap:4px;justify-content:flex-end">
                                        <?php if ($svIsTop): ?>
                                        <span class="tvd-service-badge" style="background:#0064D2;color:#fff">Gợi ý cho bạn</span>
                                        <?php endif; ?>
                                        <?php if ($svFree): ?>
                                        <span class="tvd-service-badge tvd-service-badge--free">Miễn phí</span>
                                        <?php else: ?>
                                        <span class="tvd-service-badge tvd-service-badge--paid">Tùy chọn</span>
                                        <?php endif; ?>
                                        <?php if ($svOverBdg): ?>
                                        <span class="tvd-service-badge" style="background:#fee2e2;color:#b91c1c">Vượt ngân sách DV</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <div class="tvd-service-meta">
                                    <span class="tvd-service-price bo-tabular">
                                        <?= $svPrice === null ? 'Liên hệ báo giá' : ($svFree ? '0 ₫' : formatPrice($svPrice)) ?><?php if ($svUnit !== '' && $svPrice !== null): ?> / <?= e($svUnit) ?><?php endif; ?>
                                    </span>
                                    <span class="tvd-service-note"><?= $svChecked ? 'Đã chọn mang sang đặt phòng' : 'Tích để chọn kèm phòng' ?></span>
                                </div>
                                <?php
                                $cleanSvReason = $cleanCustomerRoomReason((string)($sv['reason'] ?? ''));
                                if ($cleanSvReason !== ''): ?>
                                <p class="tvd-service-desc" style="color:var(--bo-primary,#0064D2);margin-top:4px"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> <?= e($cleanSvReason) ?></p>
                                <?php elseif (!empty($sv['description'])): ?>
                                <p class="tvd-service-desc"><?= e((string)$sv['description']) ?></p>
                                <?php endif; ?>
                            </label>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div style="grid-column:1/-1;font-size:13px;color:#64748b;padding:8px 2px">
                                <i class="fa-solid fa-circle-info"></i> Hiện không có dịch vụ chọn thêm nào khác ngoài các tiện ích đã bao gồm trong giá phòng.
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($detailSelectableSvcs)): ?>
                    <div style="margin-top:14px;padding:10px 14px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
                        <div id="detailAiSelectedSummary" style="font-size:13px;font-weight:700;color:#0369a1">
                            <?php $initSelCnt = count(array_intersect(array_keys($detailPreselectedAiSvc), array_map(static fn($x) => (int)$x['service_id'], $detailSelectableSvcs))); ?>
                            <?= $initSelCnt > 0
                                ? ('Đã chọn ' . $initSelCnt . ' dịch vụ đi kèm — tự động đính kèm khi bạn bấm Đặt phòng.')
                                : 'Tích chọn dịch vụ bạn thích ở trên, sau đó chọn phòng để mang thẳng sang trang thanh toán.' ?>
                        </div>
                        <a href="#rooms" class="tvd-btn-orange" style="padding:7px 14px;font-size:13px;text-decoration:none">
                            <i class="fa-solid fa-arrow-up"></i> Chọn phòng &amp; mang sang đặt phòng
                        </a>
                    </div>
                    <?php endif; ?>
                </section>
                <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                (function(){
                    var sec = document.getElementById('services');
                    var grid = document.getElementById('detailAiServicesGrid');
                    var tripSel = document.getElementById('detailAiTripType');
                    var bdgEl = document.getElementById('detailAiSvcBudget');
                    var summaryEl = document.getElementById('detailAiSelectedSummary');
                    var srcBadge = document.getElementById('detailAiSourceBadge');
                    if (!sec || !grid) return;

                    function escHtml(s){ return String(s||'').replace(/[&<>"']/g, function(m){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]; }); }

                    function syncDetailRoomCtaLinks() {
                        var selected = [];
                        grid.querySelectorAll('.tvd-ai-svc-checkbox').forEach(function(cb){
                            var card = cb.closest('.detail-ai-svc-card');
                            if (card) {
                                card.style.borderColor = cb.checked ? '#0064D2' : '#e2e8f0';
                                card.style.background = cb.checked ? '#EFF6FF' : '#fff';
                                var noteEl = card.querySelector('.tvd-service-note');
                                if (noteEl) noteEl.textContent = cb.checked ? 'Đã chọn mang sang đặt phòng' : 'Tích để chọn kèm phòng';
                            }
                            if (cb.checked) {
                                var sid = parseInt(cb.value, 10);
                                if (sid > 0) selected.push(sid);
                            }
                        });
                        window.BO_DETAIL_INIT_AI_SVC = selected.slice();
                        if (summaryEl) {
                            summaryEl.textContent = selected.length > 0
                                ? ('Đã chọn ' + selected.length + ' dịch vụ đi kèm — tự động đính kèm khi bạn bấm Đặt phòng.')
                                : 'Tích chọn dịch vụ bạn thích ở trên, sau đó chọn phòng để mang thẳng sang trang thanh toán.';
                        }
                        var extraParts = selected.length > 0
                            ? ['ai_svc_confirmed=1'].concat(selected.map(function(s){ return 'ai_svc[]=' + encodeURIComponent(s); }))
                            : [];
                        if (tripSel && tripSel.value) extraParts.push('trip_type=' + encodeURIComponent(tripSel.value));
                        if (bdgEl && bdgEl.value.trim() !== '') extraParts.push('service_budget=' + encodeURIComponent(bdgEl.value.trim()));
                        var extraQs = extraParts.join('&');

                        document.querySelectorAll('.tvd-rcard__cta[data-base]').forEach(function(a){
                            var base = a.getAttribute('data-base') || '';
                            var qtyEl = document.getElementById(a.getAttribute('data-qty') || '');
                            var rVal = qtyEl ? parseInt(qtyEl.value || '1', 10) : 1;
                            a.setAttribute('href', base + '&rooms=' + rVal + (extraQs ? '&' + extraQs : ''));
                        });
                        document.querySelectorAll('a.btn-request-room, a.tvd-rcard__cta:not([data-base])').forEach(function(a){
                            var href = a.getAttribute('href') || '';
                            if (href.indexOf('yeu-cau-dat-phong.php') === -1) return;
                            var orig = a.getAttribute('data-orig-href') || href;
                            if (!a.getAttribute('data-orig-href')) a.setAttribute('data-orig-href', orig);
                            var clean = orig.replace(/([&?])(ai_svc(\[\])?|trip_type|service_budget)=[^&]*/g, '').replace(/[&?]$/, '');
                            a.setAttribute('href', clean + (extraQs ? (clean.indexOf('?') === -1 ? '?' : '&') + extraQs : ''));
                        });
                    }

                    let boSvcReqSeq = 0;

                    async function refreshDetailAiServices(overrideRoomIds, overrideRoomsCount, overrideRoomQtyMap) {
                        const reqSeq = ++boSvcReqSeq;
                        var checkedSet = new Set(Array.from(grid.querySelectorAll('.tvd-ai-svc-checkbox:checked')).map(function(cb){ return String(cb.value); }));
                        var needs = Array.from(sec.querySelectorAll('.detail-ai-need-chip.is-active')).map(function(b){ return b.getAttribute('data-need'); });
                        var budgetNum = bdgEl && bdgEl.value.trim() !== '' ? parseFloat(bdgEl.value.trim()) : null;
                        var activeRoomIds = Array.isArray(overrideRoomIds) && overrideRoomIds.length
                            ? overrideRoomIds
                            : String(sec.getAttribute('data-room-ids') || '').split(',').map(function(x){ return parseInt(x, 10); }).filter(function(x){ return x > 0; });
                        var primaryRoomId = activeRoomIds.length ? activeRoomIds[0] : (parseInt(sec.getAttribute('data-room-id') || '0', 10) || null);
                        var activeRoomsCnt = (typeof overrideRoomsCount === 'number' && overrideRoomsCount > 0)
                            ? overrideRoomsCount
                            : parseInt(sec.getAttribute('data-rooms') || '1', 10);
                        var roomQtyPayload = {};
                        if (overrideRoomQtyMap && typeof overrideRoomQtyMap === 'object') {
                            Object.keys(overrideRoomQtyMap).forEach(function(k){
                                var qv = parseInt(overrideRoomQtyMap[k], 10);
                                if (parseInt(k, 10) > 0 && qv > 0) roomQtyPayload[String(parseInt(k, 10))] = qv;
                            });
                        } else if (activeRoomIds.length === 1 && primaryRoomId) {
                            roomQtyPayload[String(primaryRoomId)] = Math.max(1, activeRoomsCnt);
                        }
                        try {
                            var resp = await fetch('<?= BASE_URL ?>api/service-recommendations.php', {
                                method: 'POST',
                                headers: {'Content-Type': 'application/json'},
                                body: JSON.stringify({
                                    hotel_id: parseInt(sec.getAttribute('data-hotel-id') || '0', 10),
                                    room_type_id: primaryRoomId,
                                    room_type_ids: activeRoomIds,
                                    room_type_quantities: roomQtyPayload,
                                    adults: parseInt(sec.getAttribute('data-adults') || '2', 10),
                                    children: parseInt(sec.getAttribute('data-children') || '0', 10),
                                    nights: parseInt(sec.getAttribute('data-nights') || '1', 10),
                                    rooms: activeRoomsCnt,
                                    checkin: sec.getAttribute('data-checkin') || '',
                                    checkout_date: sec.getAttribute('data-checkout') || '',
                                    trip_type: tripSel ? tripSel.value : '',
                                    service_budget: (budgetNum !== null && !isNaN(budgetNum) && budgetNum >= 0) ? budgetNum : null,
                                    service_needs: needs,
                                    top_k: 5
                                })
                            });
                            var data = await resp.json();
                            if (reqSeq !== boSvcReqSeq) return;
                            if (!data || !data.success) return;
                            if (srcBadge) {
                                var ctxLbl = (data.inferred_context && data.inferred_context.label_vi) ? ('Gợi ý phù hợp · ' + escHtml(data.inferred_context.label_vi)) : 'Gợi ý phù hợp cho kỳ nghỉ';
                                srcBadge.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> ' + ctxLbl;
                            }
                            var incWrap = document.getElementById('detailAiIncludedWrap');
                            if (incWrap) {
                                var incArr = Array.isArray(data.included) ? data.included : [];
                                if (incArr.length) {
                                    var incChips = incArr.map(function(ic){
                                        return '<span style="background:#fff;border:1px solid #ddd6fe;color:#5b21b6;font-size:12px;padding:4px 10px;border-radius:999px;font-weight:600">'
                                            + '<i class="fa-solid fa-check"></i> ' + escHtml(ic.service_name) + (ic.unit ? (' (' + escHtml(ic.unit) + ')') : '') + '</span>';
                                    }).join('');
                                    incWrap.innerHTML = '<div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:10px 12px;margin-bottom:14px">'
                                        + '<div style="font-size:12.5px;font-weight:700;color:#5b21b6;margin-bottom:6px"><i class="fa-solid fa-gift"></i> Đã bao gồm trong giá phòng (0 ₫ — không cần chọn mua thêm)</div>'
                                        + '<div style="display:flex;flex-wrap:wrap;gap:6px">' + incChips + '</div></div>';
                                } else {
                                    incWrap.innerHTML = '';
                                }
                            }
                            var recIdSet = new Set((data.recommended || []).map(function(x){ return String(x.service_id); }));
                            var list = Array.isArray(data.all_ranked) && data.all_ranked.length
                                ? data.all_ranked
                                : (data.recommended || []).concat(data.others || []);
                            if (!list.length) {
                                grid.innerHTML = '<div style="grid-column:1/-1;font-size:13px;color:#64748b;padding:8px 2px"><i class="fa-solid fa-circle-info"></i> Hiện không có dịch vụ chọn thêm nào khác ngoài các tiện ích đã bao gồm trong giá phòng.</div>';
                                syncDetailRoomCtaLinks();
                                return;
                            }
                            function cleanSvcReason(raw) {
                                return String(raw || '')
                                    .replace(/\s*\(tồn thô[^)]*\)/gi, '')
                                    .replace(/\b#96\b/g, '')
                                    .split(/\s*[·•]\s*/)
                                    .map(function(p){ return p.trim(); })
                                    .filter(function(p){ return p && !/^Giá thực tế\b/i.test(p); })
                                    .join(' · ');
                            }
                            var html = '';
                            list.forEach(function(sv, idx){
                                var sidStr = String(sv.service_id);
                                var isChk = checkedSet.has(sidStr);
                                var isTop = recIdSet.has(sidStr);
                                var badges = '';
                                if (isTop) badges += '<span class="tvd-service-badge" style="background:#0064D2;color:#fff">Gợi ý phù hợp</span>';
                                badges += sv.is_free
                                    ? '<span class="tvd-service-badge tvd-service-badge--free">Miễn phí</span>'
                                    : '<span class="tvd-service-badge tvd-service-badge--paid">Tùy chọn</span>';
                                if (sv.over_service_budget) badges += '<span class="tvd-service-badge" style="background:#fee2e2;color:#b91c1c">Vượt ngân sách DV</span>';
                                var rsn = cleanSvcReason(sv.reason || '');
                                html += '<label class="tvd-service-item detail-ai-svc-card" style="cursor:pointer;border:1.5px solid ' + (isChk ? '#0064D2' : (isTop ? '#BFDBFE' : '#e2e8f0')) + ';background:' + (isChk ? '#EFF6FF' : '#fff') + ';display:block">'
                                    + '<div class="tvd-service-top" style="align-items:flex-start;gap:8px">'
                                    + '<span style="display:flex;align-items:flex-start;gap:8px"><input type="checkbox" class="tvd-ai-svc-checkbox" value="' + escHtml(sidStr) + '" ' + (isChk ? 'checked' : '') + ' style="margin-top:3px;width:16px;height:16px">'
                                    + '<span class="tvd-service-name">' + escHtml(sv.service_name) + '</span></span>'
                                    + '<span style="display:flex;flex-wrap:wrap;gap:4px;justify-content:flex-end">' + badges + '</span></div>'
                                    + '<div class="tvd-service-meta"><span class="tvd-service-price bo-tabular">' + escHtml(sv.price_label || '') + '</span>'
                                    + '<span class="tvd-service-note">' + (isChk ? 'Đã chọn mang sang đặt phòng' : 'Tích để chọn kèm phòng') + '</span></div>'
                                    + (rsn ? '<p class="tvd-service-desc" style="color:#0064D2;margin-top:4px"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> ' + escHtml(rsn) + '</p>' : '')
                                    + '</label>';
                            });
                            grid.innerHTML = html;
                            grid.querySelectorAll('.tvd-ai-svc-checkbox').forEach(function(cb){ cb.addEventListener('change', syncDetailRoomCtaLinks); });
                            syncDetailRoomCtaLinks();
                        } catch (e) {}
                    }

                    // [BC179 DEF-178A-07 FIX] Tự động đồng bộ dịch vụ khi khách đổi phòng hoặc giỏ đa phòng (#boMultiRoomCartBar)
                    window.addEventListener('bo:roomCartChanged', function(ev){
                        var detail = (ev && ev.detail) ? ev.detail : {};
                        var rids = Array.isArray(detail.roomIds) ? detail.roomIds : [];
                        var totR = (typeof detail.totalRooms === 'number' && detail.totalRooms > 0) ? detail.totalRooms : parseInt(sec.getAttribute('data-rooms') || '1', 10);
                        if (rids.length) {
                            sec.setAttribute('data-room-ids', rids.join(','));
                            sec.setAttribute('data-room-id', String(rids[0]));
                        }
                        var qtyMap = (detail.roomQuantities && typeof detail.roomQuantities === 'object') ? detail.roomQuantities : null;
                        refreshDetailAiServices(rids.length ? rids : null, totR, qtyMap);
                    });

                    document.querySelectorAll('.tvd-rcard__cta[data-base]').forEach(function(ctaLink){
                        var qtyId = ctaLink.getAttribute('data-qty') || '';
                        var qtySel = qtyId ? document.getElementById(qtyId) : null;
                        if (qtySel) {
                            qtySel.addEventListener('change', function(){
                                var m = (ctaLink.getAttribute('data-base') || '').match(/room_id=(\d+)/);
                                var ridSel = m ? parseInt(m[1], 10) : 0;
                                var rCnt = parseInt(qtySel.value || '1', 10) || 1;
                                if (ridSel > 0) {
                                    sec.setAttribute('data-room-id', String(ridSel));
                                    sec.setAttribute('data-room-ids', String(ridSel));
                                    refreshDetailAiServices([ridSel], rCnt);
                                }
                            });
                        }
                    });

                    grid.querySelectorAll('.tvd-ai-svc-checkbox').forEach(function(cb){ cb.addEventListener('change', syncDetailRoomCtaLinks); });
                    sec.querySelectorAll('.detail-ai-need-chip').forEach(function(btn){
                        btn.addEventListener('click', function(){
                            var act = btn.classList.toggle('is-active');
                            btn.style.background = act ? '#0064D2' : '#fff';
                            btn.style.color = act ? '#fff' : '#334155';
                            btn.style.borderColor = act ? '#0064D2' : '#cbd5e1';
                            refreshDetailAiServices();
                        });
                    });
                    if (tripSel) tripSel.addEventListener('change', function(){ refreshDetailAiServices(); });
                    if (bdgEl) bdgEl.addEventListener('change', function(){ refreshDetailAiServices(); });
                    document.addEventListener('DOMContentLoaded', syncDetailRoomCtaLinks);
                    syncDetailRoomCtaLinks();
                })();
                </script>
                <?php endif; ?>

                <!-- [BC179 Wave 2 — Touchpoint 4] CHỖ NGHỈ TƯƠNG TỰ GẦN ĐÂY (Top-4 via :5000/api/similar-hotels + PHP fallback) -->
                <?php
                $similarHotelsRes = function_exists('boFetchSimilarHotelsFromAiOrFallback')
                    ? boFetchSimilarHotelsFromAiOrFallback($db, $id, [
                        'limit'           => 4,
                        'max_distance_km' => 35,
                        'checkin'         => $checkinDisplay,
                        'checkout'        => $checkoutDisplay,
                        'adults'          => $guests,
                        'children'        => $children,
                    ])
                    : ['hotels' => []];
                $similarHotelsList = is_array($similarHotelsRes['hotels'] ?? null) ? $similarHotelsRes['hotels'] : [];
                if (!empty($similarHotelsList)):
                    $simBaseParams = [
                        'checkin'  => $checkinDisplay,
                        'checkout' => $checkoutDisplay,
                        'adults'   => $guests,
                    ];
                    if ($children > 0) $simBaseParams['children'] = $children;
                    if ($roomMode === 'manual' && $rooms !== null) {
                        $simBaseParams['room_mode'] = 'manual';
                        $simBaseParams['rooms']     = $rooms;
                    }
                    if ($detailTripType !== '') $simBaseParams['trip_type'] = $detailTripType;
                ?>
                <section class="tvd-card" id="similar-hotels" aria-labelledby="similarHotelsHeading">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:12px">
                        <h2 class="tvd-card-title" id="similarHotelsHeading" style="margin:0">
                            <i class="fa-solid fa-compass" style="color:var(--bo-primary,#0064D2)" aria-hidden="true"></i> Chỗ nghỉ tương tự gần đây
                        </h2>
                        <span style="font-size:12px;color:#475569;font-weight:600">Lựa chọn thay thế cùng phong cách &amp; tiện nghi</span>
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px">
                        <?php
                        $renderedSimIds = [];
                        foreach ($similarHotelsList as $simH):
                            $simId   = (int)($simH['Ma_Khach_San'] ?? 0);
                            if ($simId <= 0 || $simId === (int)$id || isset($renderedSimIds[$simId])) {
                                continue;
                            }
                            $renderedSimIds[$simId] = true;
                            $simHref = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query(array_merge(['id' => $simId], $simBaseParams));
                            $simImg  = imageUrlKhachSan($simH['Anh_Chinh'] ?? null, (string)($simH['Loai_Hinh'] ?? 'Khách sạn'), (string)($simH['Ten_Khach_San'] ?? ''));
                            $simPrice = (isset($simH['Gia_Tu']) && (float)$simH['Gia_Tu'] > 0 && ($simH['Trang_Thai'] ?? '') === 'active')
                                ? (float)$simH['Gia_Tu']
                                : null;
                        ?>
                        <a href="<?= e($simHref) ?>" style="display:flex;flex-direction:column;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;text-decoration:none;color:#0f172a;background:#fff;transition:box-shadow .15s">
                            <div style="position:relative;aspect-ratio:4/3;background:#f1f5f9;overflow:hidden">
                                <img src="<?= e($simImg) ?>" alt="<?= e((string)$simH['Ten_Khach_San']) ?>" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover">
                                <?php if (!empty($simH['Loai_Hinh'])): ?>
                                <span style="position:absolute;top:8px;left:8px;background:rgba(15,23,42,.78);color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px"><?= e((string)$simH['Loai_Hinh']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div style="padding:10px 12px;display:flex;flex-direction:column;gap:4px;flex:1">
                                <div style="font-size:13.5px;font-weight:800;line-height:1.35;color:#0f172a"><?= e((string)$simH['Ten_Khach_San']) ?></div>
                                <div style="font-size:11.8px;color:#475569">
                                    <i class="fa-solid fa-location-dot" style="color:#0284c7" aria-hidden="true"></i>
                                    <?= e((string)($simH['Ten_Tinh_Thanh'] ?? '')) ?>
                                    <?php if ($simH['distance_km'] !== null): ?> · Cách <?= e(number_format((float)$simH['distance_km'], 1, '.', '')) ?> km<?php endif; ?>
                                </div>
                                <?php if (!empty($simH['reason_vi'])): ?>
                                <div style="font-size:11.5px;color:#0369a1;background:#f0f9ff;border:1px solid #bae6fd;border-radius:6px;padding:3px 7px;margin-top:2px;font-weight:600">
                                    <?= e((string)$simH['reason_vi']) ?>
                                </div>
                                <?php endif; ?>
                                <div style="margin-top:auto;padding-top:6px;font-size:12.8px;font-weight:800;color:var(--bo-cta-text,#C2410C)">
                                    <?php if ($simPrice !== null): ?>
                                        Từ <?= formatPrice($simPrice) ?><span style="font-size:11px;font-weight:500;color:#64748b">/đêm</span>
                                    <?php else: ?>
                                        <span style="color:#0369a1;font-weight:700">Xem chi tiết &amp; gửi yêu cầu</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endif; ?>

                <!-- CHÍNH SÁCH -->
                <section class="tvd-card" id="policies">
                    <h2 class="tvd-card-title">
                        <i class="fa-solid fa-file-lines"></i> Chính sách lưu trú
                    </h2>
                    <?php if ($chinhSach):
                        $fmtPolicyTime = static function ($raw): string {
                            $t = trim((string)($raw ?? ''));
                            $clean = preg_replace('/\b(\d{1,2}:\d{2}):\d{2}\b/', '$1', $t);
                            return $clean !== null ? $clean : $t;
                        };
                        $policies = [
                            ['fa-solid fa-right-to-bracket',  'Nhận phòng',  $fmtPolicyTime($chinhSach['Gio_Nhan_Phong'] ?? '')],
                            ['fa-solid fa-right-from-bracket','Trả phòng',   $fmtPolicyTime($chinhSach['Gio_Tra_Phong']  ?? '')],
                            ['fa-solid fa-ban',               'Hủy phòng',   trim((string)($chinhSach['Chinh_Sach_Huy']      ?? ''))],
                            ['fa-solid fa-child',             'Trẻ em',      trim((string)($chinhSach['Chinh_Sach_Tre_Em']   ?? ''))],
                            ['fa-solid fa-paw',               'Thú cưng',    trim((string)($chinhSach['Chinh_Sach_Thu_Cung'] ?? ''))],
                            ['fa-solid fa-smoking-ban',       'Hút thuốc',   trim((string)($chinhSach['Chinh_Sach_Hut_Thuoc']?? ''))],
                        ];
                        $nonEmptyPolicies = array_filter($policies, static fn($p) => $p[2] !== '');
                    ?>
                    <?php if (!empty($nonEmptyPolicies) || !empty($chinhSach['Quy_Dinh_Khac'])): ?>
                    <div class="tvd-policy-grid">
                        <?php foreach ($nonEmptyPolicies as [$icon, $label, $val]): ?>
                        <div class="tvd-policy-item">
                            <i class="<?= $icon ?>"></i>
                            <div>
                                <span class="tvd-policy-lbl"><?= $label ?></span>
                                <span class="tvd-policy-val"><?= e($val) ?></span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!empty($chinhSach['Quy_Dinh_Khac'])): ?>
                        <div class="tvd-policy-item tvd-policy-item--full">
                            <i class="fa-solid fa-circle-info"></i>
                            <div>
                                <span class="tvd-policy-lbl">Quy định khác</span>
                                <span class="tvd-policy-val"><?= e($chinhSach['Quy_Dinh_Khac']) ?></span>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <p style="color:#64748b;font-size:13.5px;margin:0">Chính sách nhận/trả phòng và hủy phòng sẽ được xác nhận trực tiếp khi đặt phòng.</p>
                    <?php endif; ?>
                    <?php else: ?>
                    <p style="color:#64748b;font-size:13.5px;margin:0">Chính sách nhận/trả phòng và hủy phòng sẽ được xác nhận trực tiếp khi đặt phòng.</p>
                    <?php endif; ?>
                </section>

                <!-- ĐÁNH GIÁ (chỉ hiển thị đánh giá hợp lệ sau lưu trú; minh bạch trạng thái chưa có đánh giá) -->
                <?php if (!empty($danhGia)): ?>
                <section class="tvd-card" id="reviews">
                    <h2 class="tvd-card-title">
                        <i class="fa-solid fa-comments"></i> Đánh giá của khách
                    </h2>
                    <div class="reviews-summary">
                        <div class="review-avg">
                            <span class="review-avg-num"><?= number_format((float)($hotelRatingSummary['primary_score'] ?? 0), 1) ?><small style="font-size:18px;font-weight:700;color:#64748b">/<?= (int)($hotelRatingSummary['primary_scale'] ?? 5) ?></small></span>
                            <div>
                                <span class="review-avg-label"><?= e($hotelRatingSummary['primary_label'] ?: 'Đánh giá') ?></span>
                                <span class="review-avg-cnt"><?= number_format((int)$hotelRatingSummary['total_count']) ?> đánh giá</span>
                                <?php if (!empty($hotelRatingSummary['scale_note'])): ?>
                                <span style="display:block;margin-top:4px;font-size:12px;color:#475569"><?= e($hotelRatingSummary['scale_note']) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="review-list">
                        <?php foreach ($danhGia as $dg): ?>
                        <div class="review-card">
                            <div class="review-header">
                                <div class="review-avatar"><?= mb_substr($dg['Ho_Ten'], 0, 1, 'UTF-8') ?></div>
                                <div class="review-meta">
                                    <strong><?= e($dg['Ho_Ten']) ?></strong>
                                    <span><?= dateVN($dg['Ngay_Tao']) ?></span>
                                </div>
                                <span class="review-score"><?= (int)$dg['So_Diem'] ?>/<?= boDetectReviewScale($dg) ?></span>
                            </div>
                            <?php if (!empty($dg['Tieu_De'])): ?>
                            <p class="review-title"><?= e($dg['Tieu_De']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($dg['Noi_Dung'])): ?>
                            <p class="review-body"><?= e($dg['Noi_Dung']) ?></p>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php elseif (!$isReferenceHotel): ?>
                <section class="tvd-card" id="reviews">
                    <h2 class="tvd-card-title">
                        <i class="fa-solid fa-comments"></i> Đánh giá của khách
                    </h2>
                    <div class="reviews-summary" style="background:#f8fafc;border:1px dashed #cbd5e1">
                        <div style="display:flex;align-items:center;gap:12px;color:#475569;font-size:13.5px;line-height:1.5">
                            <i class="fa-regular fa-star" style="font-size:20px;color:#94a3b8;flex-shrink:0" aria-hidden="true"></i>
                            <div>
                                <strong style="display:block;color:#0f172a;margin-bottom:2px">Chưa có đánh giá sau lưu trú</strong>
                                <span>Chỉ khách hàng đã hoàn tất trả phòng thực tế tại BookingOne mới có thể gửi đánh giá nhằm bảo đảm tính xác thực và công bằng.</span>
                            </div>
                        </div>
                    </div>
                </section>
                <?php endif; ?>

            </main><!-- /.tvd-main -->
        </div>
    </div>
</div>

</div><!-- /.tvd-page -->

<!-- ═══ GALLERY LIGHTBOX MODAL ══════════════════════════════════════════════ -->
<?php
$hasHotelCat = count(array_filter($galleryItems, static fn($it) => $it['cat'] === 'hotel')) > 0;
$hasRoomCat  = count(array_filter($galleryItems, static fn($it) => $it['cat'] === 'room')) > 0;
?>
<div class="tvd-modal" id="galleryModal" role="dialog" aria-modal="true" aria-label="Thư viện ảnh">
    <div class="tvd-modal-top">
        <div class="tvd-modal-tabs">
            <button type="button" class="tvd-modal-cat active" data-cat="all">Tất cả (<?= count($galleryItems) ?>)</button>
            <?php if ($hasHotelCat && $hasRoomCat): ?>
            <button type="button" class="tvd-modal-cat" data-cat="hotel">Khách sạn</button>
            <button type="button" class="tvd-modal-cat" data-cat="room">Phòng nghỉ</button>
            <?php endif; ?>
        </div>
        <button type="button" class="tvd-modal-close" data-gallery-close="1" aria-label="Đóng">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>
    <div class="tvd-modal-stage" id="galleryModalStage">
        <button type="button" class="tvd-modal-nav tvd-modal-prev" data-gallery-nav="-1" aria-label="Ảnh trước">
            <i class="fa-solid fa-chevron-left"></i>
        </button>
        <img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="Gallery" id="galleryModalImg" loading="lazy" decoding="async" width="1200" height="800">
        <button type="button" class="tvd-modal-nav tvd-modal-next" data-gallery-nav="1" aria-label="Ảnh tiếp theo">
            <i class="fa-solid fa-chevron-right"></i>
        </button>
    </div>
    <div class="tvd-modal-caption" id="galleryCounter"></div>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
// Gallery data (categorized + touch swipe + keyboard + focus trap + discreet CC attribution)
var allGalleryItems = <?= json_encode($galleryItems, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
var filteredGallery = allGalleryItems.slice();
var currentGalleryIdx = 0;
var galleryLastFocus = null;

function renderGalleryFrame() {
    if (!filteredGallery.length) return;
    var item = filteredGallery[currentGalleryIdx];
    var imgEl = document.getElementById('galleryModalImg');
    var capEl = document.getElementById('galleryCounter');
    if (imgEl) {
        imgEl.src = item.url;
        imgEl.alt = item.label || 'Thư viện ảnh';
    }
    if (capEl) {
        capEl.textContent = '';
        var baseText = (currentGalleryIdx + 1) + ' / ' + filteredGallery.length + ' · ' + (item.label || '');
        if (item.illus_note) {
            baseText += ' · ' + item.illus_note;
        }
        if (item.cc_credit) {
            baseText += ' · ' + item.cc_credit;
        }
        capEl.appendChild(document.createTextNode(baseText));
        if (item.cc_credit && item.cc_url && /^https?:\/\//i.test(item.cc_url)) {
            capEl.appendChild(document.createTextNode(' ('));
            var a = document.createElement('a');
            a.href = item.cc_url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            a.textContent = 'Nguồn';
            a.style.color = '#93c5fd';
            a.style.textDecoration = 'underline';
            capEl.appendChild(a);
            capEl.appendChild(document.createTextNode(')'));
        }
    }
}
function openGallery(idx) {
    galleryLastFocus = document.activeElement;
    filteredGallery = allGalleryItems.slice();
    document.querySelectorAll('.tvd-modal-cat').forEach(function(b){ b.classList.toggle('active', b.dataset.cat === 'all'); });
    currentGalleryIdx = Math.max(0, Math.min(idx || 0, filteredGallery.length - 1));
    renderGalleryFrame();
    var modal = document.getElementById('galleryModal');
    if (modal) {
        modal.classList.add('open');
        var closeBtn = modal.querySelector('[data-gallery-close="1"]');
        if (closeBtn) closeBtn.focus();
    }
    document.body.style.overflow = 'hidden';
}
function closeGallery() {
    var modal = document.getElementById('galleryModal');
    if (modal) modal.classList.remove('open');
    document.body.style.overflow = '';
    if (galleryLastFocus && typeof galleryLastFocus.focus === 'function') {
        galleryLastFocus.focus();
    }
}
function galleryNav(dir) {
    if (!filteredGallery.length) return;
    currentGalleryIdx = (currentGalleryIdx + dir + filteredGallery.length) % filteredGallery.length;
    renderGalleryFrame();
}
document.querySelectorAll('.tvd-modal-cat').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var cat = btn.dataset.cat;
        document.querySelectorAll('.tvd-modal-cat').forEach(function(b){ b.classList.toggle('active', b === btn); });
        filteredGallery = cat === 'all' ? allGalleryItems.slice() : allGalleryItems.filter(function(it){ return it.cat === cat; });
        currentGalleryIdx = 0;
        renderGalleryFrame();
    });
});
document.querySelectorAll('[data-open-gallery]').forEach(function(el) {
    el.addEventListener('click', function() {
        openGallery(parseInt(el.getAttribute('data-open-gallery') || '0', 10) || 0);
    });
    el.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            openGallery(parseInt(el.getAttribute('data-open-gallery') || '0', 10) || 0);
        }
    });
});
document.querySelectorAll('[data-gallery-close="1"]').forEach(function(el) {
    el.addEventListener('click', closeGallery);
});
document.querySelectorAll('[data-gallery-nav]').forEach(function(el) {
    el.addEventListener('click', function() {
        galleryNav(parseInt(el.getAttribute('data-gallery-nav') || '0', 10) || 0);
    });
});
var galleryStageBackdrop = document.getElementById('galleryModalStage');
if (galleryStageBackdrop) {
    galleryStageBackdrop.addEventListener('click', function(e) {
        if (e.target === galleryStageBackdrop) closeGallery();
    });
}
document.addEventListener('keydown', function(e) {
    var modal = document.getElementById('galleryModal');
    if (!modal || !modal.classList.contains('open')) return;
    if (e.key === 'ArrowLeft')  { e.preventDefault(); galleryNav(-1); }
    if (e.key === 'ArrowRight') { e.preventDefault(); galleryNav(1); }
    if (e.key === 'Escape')     { e.preventDefault(); closeGallery(); }
    if (e.key === 'Tab') {
        var focusables = Array.prototype.slice.call(modal.querySelectorAll('button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])')).filter(function(el){ return el.offsetParent !== null; });
        if (focusables.length) {
            var first = focusables[0], last = focusables[focusables.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    }
});

// Touch swipe trên Mobile (Gallery chính & Lightbox)
(function(){
    var modalStage = document.getElementById('galleryModalStage');
    if (modalStage) {
        var startX = 0;
        modalStage.addEventListener('touchstart', function(e){ startX = e.changedTouches[0].clientX; }, {passive:true});
        modalStage.addEventListener('touchend', function(e){
            var dx = e.changedTouches[0].clientX - startX;
            if (Math.abs(dx) > 40) galleryNav(dx < 0 ? 1 : -1);
        }, {passive:true});
    }
    var mainTouch = document.getElementById('tvdMainGalleryTouch');
    var mainImg = document.getElementById('galleryMainImg');
    var mobCounter = document.getElementById('tvdMobileCounter');
    if (mainTouch && mainImg && allGalleryItems.length > 1) {
        var mStartX = 0, mIdx = 0;
        mainTouch.addEventListener('touchstart', function(e){ mStartX = e.changedTouches[0].clientX; }, {passive:true});
        mainTouch.addEventListener('touchend', function(e){
            var dx = e.changedTouches[0].clientX - mStartX;
            if (Math.abs(dx) > 40) {
                e.stopPropagation();
                mIdx = (mIdx + (dx < 0 ? 1 : -1) + allGalleryItems.length) % allGalleryItems.length;
                mainImg.src = allGalleryItems[mIdx].url;
                if (mobCounter) mobCounter.textContent = (mIdx + 1) + ' / ' + allGalleryItems.length;
            }
        }, {passive:true});
    }
})();

// Mô tả Xem thêm / Thu gọn
(function(){
    var toggle = document.getElementById('tvdDescToggle');
    var text = document.getElementById('tvdDescText');
    if (toggle && text) {
        toggle.addEventListener('click', function(){
            var clamped = text.classList.toggle('is-clamped');
            toggle.textContent = clamped ? 'Xem thêm' : 'Thu gọn';
            toggle.setAttribute('aria-expanded', clamped ? 'false' : 'true');
        });
    }
})();

// Scroll to rooms
document.querySelectorAll('.scroll-to-rooms').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        var el = document.getElementById('rooms');
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
});

// Sticky Tab active on scroll & click (aligned with DOM section order)
(function() {
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.tvd-tab'));
    var sections = ['overview','location','amenities','rooms','services','policies','reviews'].filter(function(id) {
        return !!document.getElementById(id);
    });
    if (!tabs.length || !sections.length) return;
    function setActiveTab(activeId) {
        tabs.forEach(function(t) {
            var isAct = t.dataset.target === activeId;
            t.classList.toggle('active', isAct);
            if (isAct && typeof t.scrollIntoView === 'function') {
                var nav = t.parentElement;
                if (nav && nav.scrollWidth > nav.clientWidth) {
                    var targetLeft = t.offsetLeft - Math.max(0, (nav.clientWidth - t.offsetWidth) / 2);
                    nav.scrollTo({ left: Math.max(0, targetLeft), behavior: 'smooth' });
                }
            }
        });
    }
    function updateTab() {
        var scrollY = window.scrollY + 175;
        var active = sections[0];
        sections.forEach(function(id) {
            var el = document.getElementById(id);
            if (!el) return;
            var top = el.getBoundingClientRect().top + window.scrollY;
            if (top <= scrollY) active = id;
        });
        setActiveTab(active);
    }
    window.addEventListener('scroll', updateTab, { passive: true });
    updateTab();
    tabs.forEach(function(tab) {
        tab.addEventListener('click', function(e) {
            e.preventDefault();
            var targetId = tab.dataset.target;
            var el = document.getElementById(targetId);
            if (el) {
                setActiveTab(targetId);
                el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });
})();

// Yêu thích & Chia sẻ
(function () {
    var favorite = document.getElementById('hotelFavoriteButton');
    var share = document.getElementById('hotelShareButton');
    if (favorite) favorite.addEventListener('click', function () {
        if (favorite.dataset.login !== '1') {
            window.location.href = '<?= BASE_URL ?>dang-nhap.php';
            return;
        }
        favorite.disabled = true;
        fetch('<?= BASE_URL ?>toggle-yeu-thich.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'hotel_id=' + encodeURIComponent(favorite.dataset.hotelId) + '&csrf_token=' + encodeURIComponent('<?= e(generateCsrfToken()) ?>')
        }).then(function (r) { return r.json(); }).then(function (data) {
            if (!data || !data.success) return;
            favorite.classList.toggle('is-favorite', !!data.liked);
            favorite.setAttribute('aria-pressed', data.liked ? 'true' : 'false');
            favorite.querySelector('i').className = (data.liked ? 'fa-solid' : 'fa-regular') + ' fa-heart';
            favorite.querySelector('span').textContent = data.liked ? 'Đã lưu' : 'Yêu thích';
        }).catch(function () {}).finally(function () { favorite.disabled = false; });
    });
    if (share) share.addEventListener('click', function () {
        var done = function () { share.classList.add('is-done'); share.querySelector('span').textContent = 'Đã sao chép'; setTimeout(function(){ share.classList.remove('is-done'); share.querySelector('span').textContent = 'Chia sẻ'; }, 1800); };
        if (navigator.share) { navigator.share({title: document.title, url: window.location.href}).catch(function(){}); return; }
        if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(window.location.href).then(done).catch(function(){}); }
    });
})();
</script>

<?php include 'includes/footer.php'; ?>

