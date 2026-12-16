<?php
/**
 * [BC157] admin/loai-phong/index.php
 * Quản lý Loại phòng trực quan cho Hotel Admin (theo Hình 5.19 Nhóm 9).
 * Tái sử dụng 100% nghiệp vụ saveManagedRoomType(), toggleManagedRoomTypeStatus(),
 * deleteManagedRoomTypeSafe() và kiểm tra phạm vi khách sạn hiện có.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
if (is_file(__DIR__ . '/../../includes/capacity-fit-functions.php')) {
    require_once __DIR__ . '/../../includes/capacity-fit-functions.php';
}
if (is_file(__DIR__ . '/../../includes/inventory-functions.php')) {
    require_once __DIR__ . '/../../includes/inventory-functions.php';
}
if (is_file(__DIR__ . '/../../includes/price-functions.php')) {
    require_once __DIR__ . '/../../includes/price-functions.php';
}

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$manageableHotels = getManageableHotelsForPartner($db, $userId, $userRole);
$hotelsById       = [];
foreach ($manageableHotels as $_h) {
    $hotelsById[(int)$_h['Ma_Khach_San']] = $_h;
}

$activeScopeHid = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
$rawHotelId     = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);

if ($rawHotelId > 0 && !isset($hotelsById[$rawHotelId])) {
    renderBookingOne403Page('Bạn không có quyền truy cập loại phòng của khách sạn #' . $rawHotelId . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/loai-phong/', 'Quay về Quản lý loại phòng');
}

$actionSuccess = '';
$actionError   = '';
$isAdminReviewer = in_array($userRole, ['admin', 'super_admin', 'operator'], true);

// ── POST Handlers (reuse existing safe backend logic + room photo upload) ───
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } else {
        $act = trim((string)($_POST['action'] ?? ''));
        $res = ['success' => false, 'http_status' => 400, 'message' => 'Thao tác không hợp lệ.'];

        if ($act === 'save_room_type') {
            $res = saveManagedRoomType($db, $userId, $userRole, $_POST);
        } elseif ($act === 'attach_room_library_image') {
            $res = boAttachRoomLibraryImage(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                (int)($_POST['ma_loai_phong'] ?? 0),
                trim((string)($_POST['room_library_path'] ?? '')),
                !empty($_POST['la_anh_chinh'])
            );
        } elseif ($act === 'toggle_room_status') {
            $res = toggleManagedRoomTypeStatus($db, $userId, $userRole, (int)($_POST['ma_khach_san'] ?? 0), (int)($_POST['ma_loai_phong'] ?? 0), trim((string)($_POST['new_status'] ?? '')));
        } elseif ($act === 'delete_room_type') {
            $res = deleteManagedRoomTypeSafe($db, $userId, $userRole, (int)($_POST['ma_khach_san'] ?? 0), (int)($_POST['ma_loai_phong'] ?? 0));
        } elseif ($act === 'upload_room_image') {
            $hid = (int)($_POST['ma_khach_san'] ?? 0);
            $rid = (int)($_POST['ma_loai_phong'] ?? 0);
            $perm = userCanManageHotel($db, $userId, $userRole, $hid);
            if (empty($perm['allowed'])) {
                $res = ['success' => false, 'http_status' => 403, 'message' => $perm['message']];
            } else {
                $stOwnR = $db->prepare('SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
                $stOwnR->execute([':rid' => $rid, ':hid' => $hid]);
                if (!$stOwnR->fetchColumn()) {
                    $res = ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy loại phòng thuộc khách sạn này.'];
                } else {
                    $file = $_FILES['room_image_file'] ?? [];
                    $err  = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
                    $size = (int)($file['size'] ?? 0);
                    $tmp  = (string)($file['tmp_name'] ?? '');
                    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                        $res = ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn tệp ảnh hợp lệ.'];
                    } elseif ($size <= 0 || $size > 5 * 1024 * 1024) {
                        $res = ['success' => false, 'http_status' => 400, 'message' => 'Kích thước ảnh không được vượt quá 5MB.'];
                    } else {
                        // [BC172 / IMG-P0-02 / SEC-P1-06] Strict finfo MIME whitelist + 4096x4096 dimension cap + GD re-encoding (strips EXIF & embedded payloads)
                        $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                        $finfoMime = '';
                        if (function_exists('finfo_open')) {
                            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                            if ($finfo !== false) {
                                $finfoMime = (string)@finfo_file($finfo, $tmp);
                                @finfo_close($finfo);
                            }
                        }
                        $imgInfo = @getimagesize($tmp);
                        $imgW    = (int)($imgInfo[0] ?? 0);
                        $imgH    = (int)($imgInfo[1] ?? 0);
                        $imgMime = (string)($imgInfo['mime'] ?? '');

                        if ($finfoMime === '' || !isset($extMap[$finfoMime])) {
                            $res = ['success' => false, 'http_status' => 400, 'message' => 'Chỉ chấp nhận tệp ảnh JPG, PNG hoặc WEBP hợp lệ (kiểm tra định dạng thực tế finfo).'];
                        } elseif (!$imgInfo || $imgMime !== $finfoMime) {
                            $res = ['success' => false, 'http_status' => 400, 'message' => 'Nội dung ảnh không khớp định dạng hoặc tệp ảnh bị lỗi.'];
                        } elseif ($imgW <= 0 || $imgH <= 0 || $imgW > 4096 || $imgH > 4096) {
                            $res = ['success' => false, 'http_status' => 400, 'message' => 'Kích thước điểm ảnh vượt giới hạn cho phép (tối đa 4096×4096 px).'];
                        } elseif (!extension_loaded('gd')) {
                            $res = ['success' => false, 'http_status' => 500, 'message' => 'Máy chủ chưa kích hoạt thư viện GD để xử lý an toàn tệp ảnh.'];
                        } else {
                            $srcImg = match ($finfoMime) {
                                'image/jpeg' => @imagecreatefromjpeg($tmp),
                                'image/png'  => @imagecreatefrompng($tmp),
                                'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
                                default      => false,
                            };
                            if ($srcImg === false) {
                                $res = ['success' => false, 'http_status' => 400, 'message' => 'Không thể giải mã tệp ảnh. Tệp có thể bị hỏng hoặc không đúng định dạng ảnh thực tế.'];
                            } else {
                                $cleanImg = @imagecreatetruecolor($imgW, $imgH);
                                if ($cleanImg === false) {
                                    @imagedestroy($srcImg);
                                    $res = ['success' => false, 'http_status' => 500, 'message' => 'Không thể khởi tạo bộ đệm xử lý ảnh trên máy chủ.'];
                                } else {
                                    if ($finfoMime === 'image/png' || $finfoMime === 'image/webp') {
                                        imagealphablending($cleanImg, false);
                                        imagesavealpha($cleanImg, true);
                                        $transparent = imagecolorallocatealpha($cleanImg, 0, 0, 0, 127);
                                        imagefilledrectangle($cleanImg, 0, 0, $imgW, $imgH, $transparent);
                                    }
                                    imagecopy($cleanImg, $srcImg, 0, 0, 0, 0, $imgW, $imgH);
                                    @imagedestroy($srcImg);

                                    $dirRel = 'assets/images/rooms/room_' . str_pad((string)$rid, 3, '0', STR_PAD_LEFT);
                                    $dirAbs = __DIR__ . '/../../' . $dirRel;
                                    if (!is_dir($dirAbs)) {
                                        @mkdir($dirAbs, 0775, true);
                                    }
                                    $fname    = 'upload_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $extMap[$finfoMime];
                                    $destPath = $dirAbs . '/' . $fname;
                                    $relUrl   = $dirRel . '/' . $fname;

                                    $savedOk = match ($finfoMime) {
                                        'image/jpeg' => @imagejpeg($cleanImg, $destPath, 88),
                                        'image/png'  => @imagepng($cleanImg, $destPath, 6),
                                        'image/webp' => function_exists('imagewebp') ? @imagewebp($cleanImg, $destPath, 88) : false,
                                        default      => false,
                                    };
                                    @imagedestroy($cleanImg);

                                    if ($savedOk && is_file($destPath)) {
                                        try {
                                            $db->beginTransaction();
                                            $setPrim = !empty($_POST['la_anh_chinh']) ? 1 : 0;
                                            if ($setPrim === 1) {
                                                $db->prepare('UPDATE ANH_LOAI_PHONG SET La_Anh_Chinh = 0 WHERE Ma_Loai_Phong = :rid')->execute([':rid' => $rid]);
                                            }
                                            $db->prepare('INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) VALUES (:rid, :p, :prim, 0)')
                                               ->execute([':rid' => $rid, ':p' => $relUrl, ':prim' => $setPrim]);
                                            $db->commit();
                                            if (function_exists('boRegisterUploadedImageInGovernance')) {
                                                boRegisterUploadedImageInGovernance($db, $relUrl, $destPath, 'room_portal_upload_lp_' . $rid, 'real_room_photo');
                                            }
                                            if (function_exists('boInvalidateAiCache')) {
                                                boInvalidateAiCache('catalog');
                                            }
                                            $res = ['success' => true, 'http_status' => 200, 'message' => 'Đã kiểm duyệt định dạng, mã hóa lại an toàn (xóa EXIF) và tải lên ảnh mới cho loại phòng #' . $rid . '.'];
                                        } catch (Throwable $e) {
                                            if ($db->inTransaction()) {
                                                $db->rollBack();
                                            }
                                            @unlink($destPath);
                                            $res = ['success' => false, 'http_status' => 500, 'message' => 'Không thể lưu bản ghi ảnh vào cơ sở dữ liệu.'];
                                        }
                                    } else {
                                        @unlink($destPath);
                                        $res = ['success' => false, 'http_status' => 500, 'message' => 'Không thể mã hóa và lưu tệp ảnh lên máy chủ.'];
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } elseif ($act === 'set_primary_room_image') {
            $hid = (int)($_POST['ma_khach_san'] ?? 0);
            $rid = (int)($_POST['ma_loai_phong'] ?? 0);
            $imgId = (int)($_POST['ma_anh'] ?? 0);
            $perm = userCanManageHotel($db, $userId, $userRole, $hid);
            if (empty($perm['allowed'])) {
                $res = ['success' => false, 'http_status' => 403, 'message' => $perm['message']];
            } else {
                // [SEC-01] Verify room type belongs to authorized hotel and image belongs to room type
                $stOwnR = $db->prepare('SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
                $stOwnR->execute([':rid' => $rid, ':hid' => $hid]);
                if (!$stOwnR->fetchColumn()) {
                    $res = ['success' => false, 'http_status' => 403, 'message' => 'Loại phòng #' . $rid . ' không thuộc khách sạn #' . $hid . ' hoặc ngoài phạm vi được phân công.'];
                } else {
                    $stImgOwn = $db->prepare('SELECT Ma_Anh FROM ANH_LOAI_PHONG WHERE Ma_Anh = :aid AND Ma_Loai_Phong = :rid LIMIT 1');
                    $stImgOwn->execute([':aid' => $imgId, ':rid' => $rid]);
                    if (!$stImgOwn->fetchColumn()) {
                        $res = ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy ảnh #' . $imgId . ' thuộc loại phòng #' . $rid . '.'];
                    } else {
                        try {
                            $db->beginTransaction();
                            $db->prepare('UPDATE ANH_LOAI_PHONG SET La_Anh_Chinh = 0 WHERE Ma_Loai_Phong = :rid')->execute([':rid' => $rid]);
                            $db->prepare('UPDATE ANH_LOAI_PHONG SET La_Anh_Chinh = 1 WHERE Ma_Anh = :aid AND Ma_Loai_Phong = :rid')->execute([':aid' => $imgId, ':rid' => $rid]);
                            $db->commit();
                            if (function_exists('boInvalidateAiCache')) {
                                boInvalidateAiCache('catalog');
                            }
                            $res = ['success' => true, 'http_status' => 200, 'message' => 'Đã cập nhật ảnh đại diện chính cho loại phòng #' . $rid . '.'];
                        } catch (Throwable $e) {
                            if ($db->inTransaction()) {
                                $db->rollBack();
                            }
                            $res = ['success' => false, 'http_status' => 500, 'message' => 'Không thể cập nhật ảnh đại diện chính lúc này.'];
                        }
                    }
                }
            }
        } elseif ($act === 'delete_room_image') {
            $hid = (int)($_POST['ma_khach_san'] ?? 0);
            $rid = (int)($_POST['ma_loai_phong'] ?? 0);
            $imgId = (int)($_POST['ma_anh'] ?? 0);
            $perm = userCanManageHotel($db, $userId, $userRole, $hid);
            if (empty($perm['allowed'])) {
                $res = ['success' => false, 'http_status' => 403, 'message' => $perm['message']];
            } else {
                // [SEC-01] Verify room type belongs to authorized hotel and image belongs to room type
                $stOwnR = $db->prepare('SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
                $stOwnR->execute([':rid' => $rid, ':hid' => $hid]);
                if (!$stOwnR->fetchColumn()) {
                    $res = ['success' => false, 'http_status' => 403, 'message' => 'Loại phòng #' . $rid . ' không thuộc khách sạn #' . $hid . ' hoặc ngoài phạm vi được phân công.'];
                } else {
                    $stImg = $db->prepare('SELECT Ma_Anh, Duong_Dan_Anh, COALESCE(La_Anh_Chinh, 0) AS La_Anh_Chinh FROM ANH_LOAI_PHONG WHERE Ma_Anh = :aid AND Ma_Loai_Phong = :rid LIMIT 1');
                    $stImg->execute([':aid' => $imgId, ':rid' => $rid]);
                    $imgRow = $stImg->fetch(PDO::FETCH_ASSOC);
                    if (!$imgRow) {
                        $res = ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy ảnh #' . $imgId . ' thuộc loại phòng #' . $rid . '.'];
                    } else {
                        $stCnt = $db->prepare('SELECT COUNT(*) FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid');
                        $stCnt->execute([':rid' => $rid]);
                        if ((int)$stCnt->fetchColumn() <= 1) {
                            $res = ['success' => false, 'http_status' => 400, 'message' => 'Không thể xóa ảnh cuối cùng của loại phòng.'];
                        } else {
                            $relPath = (string)$imgRow['Duong_Dan_Anh'];
                            $wasPrimary = ((int)$imgRow['La_Anh_Chinh'] === 1);
                            try {
                                $db->beginTransaction();
                                $db->prepare('DELETE FROM ANH_LOAI_PHONG WHERE Ma_Anh = :aid AND Ma_Loai_Phong = :rid')->execute([':aid' => $imgId, ':rid' => $rid]);
                                if ($wasPrimary) {
                                    $stNext = $db->prepare('SELECT Ma_Anh FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong = :rid ORDER BY Thu_Tu_Hien_Thi ASC, Ma_Anh ASC LIMIT 1');
                                    $stNext->execute([':rid' => $rid]);
                                    $nextId = (int)$stNext->fetchColumn();
                                    if ($nextId > 0) {
                                        $db->prepare('UPDATE ANH_LOAI_PHONG SET La_Anh_Chinh = 1 WHERE Ma_Anh = :aid AND Ma_Loai_Phong = :rid')->execute([':aid' => $nextId, ':rid' => $rid]);
                                    }
                                }
                                $db->commit();
                                if ($relPath !== '' && strpos($relPath, 'upload_') !== false) {
                                    $abs = __DIR__ . '/../../' . ltrim($relPath, '/');
                                    if (is_file($abs)) @unlink($abs);
                                }
                                if (function_exists('boInvalidateAiCache')) {
                                    boInvalidateAiCache('catalog');
                                }
                                $res = ['success' => true, 'http_status' => 200, 'message' => 'Đã xóa ảnh #' . $imgId . ' khỏi loại phòng.'];
                            } catch (Throwable $e) {
                                if ($db->inTransaction()) {
                                    $db->rollBack();
                                }
                                $res = ['success' => false, 'http_status' => 500, 'message' => 'Không thể xóa ảnh loại phòng lúc này.'];
                            }
                        }
                    }
                }
            }
        }

        if (!empty($res['success'])) {
            $actionSuccess = (string)$res['message'];
        } else {
            if ((int)($res['http_status'] ?? 0) === 403) {
                renderBookingOne403Page((string)($res['message'] ?? 'Bạn không có quyền thực hiện thao tác này.'), BASE_URL . 'admin/loai-phong/', 'Quay về Quản lý loại phòng');
            }
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = (string)($res['message'] ?? 'Không thể xử lý yêu cầu.');
        }
    }
}

$filterQ      = trim((string)($_GET['q'] ?? ''));
$filterStatus = trim((string)($_GET['status'] ?? ''));
$targetHids   = $rawHotelId > 0 ? [$rawHotelId] : array_keys($hotelsById);

$allRooms     = [];
$roomImagesMap = [];
$roomAmenitiesMap = [];
$roomAmenityIdsMap = [];
$roomBedConfigsMap = [];
$roomRefPriceMap  = [];
$hotelCoverMap = !empty($targetHids) ? getHotelCoverImageMap($db, $targetHids) : [];

$canonicalRoomCats  = boGetCanonicalRoomCategories();
$canonicalBedTypes  = boGetCanonicalBedTypes($db);
$sharedRoomLibrary  = boGetSharedRoomLibraryCatalog($db);
$sharedRoomLibGroups = function_exists('boGroupSharedRoomLibraryCatalog')
    ? boGroupSharedRoomLibraryCatalog($sharedRoomLibrary)
    : [];
$allRoomAmenitiesCatalog = [];
try {
    $allRoomAmenitiesCatalog = $db->query("
        SELECT Ma_Tien_Nghi, Ten_Tien_Nghi
        FROM TIENNGHI
        WHERE Trang_Thai = 'active' AND COALESCE(Loai_Tien_Nghi, 'room') = 'room'
        ORDER BY Ten_Tien_Nghi ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

if (!empty($targetHids)) {
    foreach ($targetHids as $hid) {
        $list = getHotelRoomTypesForAdmin($db, (int)$hid);
        foreach ($list as $item) {
            $item['_hotel_name'] = (string)($hotelsById[(int)$hid]['Ten_Khach_San'] ?? ('KS #' . $hid));
            $allRooms[] = $item;
        }
    }

    $ridList = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $allRooms);
    if (!empty($ridList)) {
        $ridSql = implode(',', $ridList);
        $roomBedConfigsMap = boGetRoomTypeBedConfigs($db, $ridList);

        // Images from ANH_LOAI_PHONG (with local file hash for duplicate detection; shared room_library is valid reuse)
        $stImgs = $db->query("SELECT * FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong IN ($ridSql) ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC");
        foreach ($stImgs->fetchAll(PDO::FETCH_ASSOC) as $im) {
            $rid = (int)$im['Ma_Loai_Phong'];
            $rel = ltrim((string)$im['Duong_Dan_Anh'], '/');
            $abs = __DIR__ . '/../../' . $rel;
            $exists = is_file($abs);
            $im['_url']               = BASE_URL . $rel;
            $im['_exists']            = $exists;
            $im['_is_shared_library'] = str_starts_with($rel, 'assets/images/room_library/');
            $im['_hash']              = $exists ? (@md5_file($abs) ?: '') : '';
            $roomImagesMap[$rid][] = $im;
        }

        // Amenities from LOAI_PHONG_TIENNGHI
        $stTn = $db->query("
            SELECT lpt.Ma_Loai_Phong, lpt.Ma_Tien_Nghi, tn.Ten_Tien_Nghi
            FROM LOAI_PHONG_TIENNGHI lpt
            JOIN TIENNGHI tn ON tn.Ma_Tien_Nghi = lpt.Ma_Tien_Nghi
            WHERE lpt.Ma_Loai_Phong IN ($ridSql)
            ORDER BY tn.Ten_Tien_Nghi ASC
        ");
        foreach ($stTn->fetchAll(PDO::FETCH_ASSOC) as $tr) {
            $trRid = (int)$tr['Ma_Loai_Phong'];
            $roomAmenitiesMap[$trRid][]    = (string)$tr['Ten_Tien_Nghi'];
            $roomAmenityIdsMap[$trRid][]   = (int)$tr['Ma_Tien_Nghi'];
        }

        // Effective price snapshot synced with Pricing engine (Agent 01 hook or safe 3-state fallback)
        $todayStr = date('Y-m-d');
        if (function_exists('getRoomEffectivePriceSnapshot')) {
            $roomRefPriceMap = getRoomEffectivePriceSnapshot($db, $ridList, $todayStr);
        } else {
            $stPr = $db->query("
                SELECT gp.Ma_Loai_Phong,
                       COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) AS Gia_Thuc_Te,
                       gp.Gia_Moi_Dem, gp.Ngay_Ap_Dung
                FROM GIA_PHONG gp
                WHERE gp.Ma_Loai_Phong IN ($ridSql)
                  AND gp.Trang_Thai = 'active'
                  AND gp.Ngay_Ap_Dung <= '$todayStr'
                ORDER BY gp.Ngay_Ap_Dung DESC, gp.Ma_Gia DESC
            ");
            foreach ($stPr->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                $rid = (int)$pr['Ma_Loai_Phong'];
                if (!isset($roomRefPriceMap[$rid])) {
                    $effDate = (string)$pr['Ngay_Ap_Dung'];
                    $roomRefPriceMap[$rid] = [
                        'effective_price'     => (float)$pr['Gia_Thuc_Te'],
                        'listed_price'        => (float)$pr['Gia_Moi_Dem'],
                        'effective_from_date' => $effDate,
                        'pricing_mode'        => ($effDate === $todayStr) ? 'explicit' : 'inherited',
                    ];
                }
            }
        }
    }
}

// Detect duplicate primary room photos & rooms missing dedicated photos (transparent DATA_REQUIRED diagnostics)
$primaryHashGroups = [];
$roomsMissingOwnPhoto = [];
foreach ($allRooms as $_rChk) {
    $_rid = (int)$_rChk['Ma_Loai_Phong'];
    $_prim = null;
    foreach (($roomImagesMap[$_rid] ?? []) as $_im) {
        if (!empty($_im['_exists'])) {
            $_prim = $_im;
            break;
        }
    }
    if (!$_prim) {
        $roomsMissingOwnPhoto[] = (string)$_rChk['Ten_Loai_Phong'];
    } elseif (!empty($_prim['_hash']) && empty($_prim['_is_shared_library'])) {
        $primaryHashGroups[$_prim['_hash']][] = [
            'rid'   => $_rid,
            'hid'   => (int)$_rChk['Ma_Khach_San'],
            'name'  => (string)$_rChk['Ten_Loai_Phong'],
            'hotel' => (string)$_rChk['_hotel_name'],
        ];
    }
}
$duplicateRoomPeerMap = [];
$duplicateGroupSummary = [];
$duplicateHiddenRoomCount = 0;
foreach ($primaryHashGroups as $_hVal => $_grp) {
    if (count($_grp) > 1) {
        $names = array_map(static fn($x) => $x['name'] . ' (KS #' . $x['hid'] . ')', $_grp);
        $duplicateGroupSummary[] = implode(', ', $names);
        foreach ($_grp as $_gItem) {
            $others = array_values(array_filter($_grp, static fn($x) => $x['rid'] !== $_gItem['rid']));
            $duplicateRoomPeerMap[$_gItem['rid']] = array_map(static fn($x) => $x['name'], $others);
            $gHotel = $hotelsById[$_gItem['hid']] ?? [];
            if (!empty($gHotel['An_Danh_Muc_Chinh']) || stripos((string)($_gItem['hotel'] ?? ''), '[Demo]') !== false) {
                $duplicateHiddenRoomCount++;
            }
        }
    }
}

$roomPageAlerts = [];
if (!empty($roomsMissingOwnPhoto)) {
    $roomPageAlerts[] = [
        'key'      => 'rooms.missing_own_photos',
        'severity' => 'missing_data',
        'category' => 'rooms',
        'title'    => 'Có ' . count($roomsMissingOwnPhoto) . ' hạng phòng chưa có ảnh riêng',
        'cause'    => 'Hệ thống hiển thị khung giữ chỗ chuẩn (không lấy nhầm ảnh sảnh khách sạn). Vui lòng tải ảnh thật bằng nút "Ảnh" trên từng thẻ phòng.',
        'count'    => count($roomsMissingOwnPhoto),
    ];
}

$cntAll = count($allRooms);
$cntAct = 0;
$cntOff = 0;
$cntCapExplicit = 0;
$cntCapTotalOnly = 0;
$cntCapUnknown = 0;
foreach ($allRooms as $r) {
    if (($r['Trang_Thai'] ?? '') === 'active') $cntAct++;
    else $cntOff++;
    $rCapMeta = function_exists('boExtractRoomCapacityMeta') ? boExtractRoomCapacityMeta($r) : ['intrinsic_tier' => 'unknown'];
    if (($rCapMeta['intrinsic_tier'] ?? '') === 'explicit_adult') {
        $cntCapExplicit++;
    } elseif (($rCapMeta['intrinsic_tier'] ?? '') === 'total_only') {
        $cntCapTotalOnly++;
    } else {
        $cntCapUnknown++;
    }
}

$filteredRooms = array_values(array_filter($allRooms, static function (array $r) use ($filterQ, $filterStatus): bool {
    if ($filterStatus !== '' && (string)($r['Trang_Thai'] ?? '') !== $filterStatus) {
        return false;
    }
    if ($filterQ !== '') {
        $hay = mb_strtolower(($r['Ten_Loai_Phong'] ?? '') . ' ' . ($r['Loai_Giuong'] ?? '') . ' ' . ($r['Mo_Ta_Ngan'] ?? '') . ' ' . ($r['_hotel_name'] ?? ''), 'UTF-8');
        if (mb_strpos($hay, mb_strtolower($filterQ, 'UTF-8')) === false) {
            return false;
        }
    }
    return true;
}));

$editRoomId = (int)($_GET['edit_room_id'] ?? 0);
$editingRoom = null;
if ($editRoomId > 0) {
    foreach ($allRooms as $r) {
        if ((int)$r['Ma_Loai_Phong'] === $editRoomId) {
            $editingRoom = $r;
            break;
        }
    }
    if (!$editingRoom) {
        renderBookingOne403Page('Bạn không có quyền chỉnh sửa loại phòng #' . $editRoomId . ' (ngoài phạm vi khách sạn được phân công).', BASE_URL . 'admin/loai-phong/', 'Quay về Quản lý loại phòng');
    }
}

$imgRoomId = (int)($_GET['img_room_id'] ?? 0);
$imgRoom   = null;
if ($imgRoomId > 0) {
    foreach ($allRooms as $r) {
        if ((int)$r['Ma_Loai_Phong'] === $imgRoomId) {
            $imgRoom = $r;
            break;
        }
    }
    if (!$imgRoom) {
        renderBookingOne403Page('Bạn không có quyền quản lý hình ảnh loại phòng #' . $imgRoomId . ' (ngoài phạm vi khách sạn được phân công).', BASE_URL . 'admin/loai-phong/', 'Quay về Quản lý loại phòng');
    }
}

$defaultFormHotelId = $editingRoom ? (int)$editingRoom['Ma_Khach_San'] : ($rawHotelId > 0 ? $rawHotelId : (!empty($manageableHotels) ? (int)$manageableHotels[0]['Ma_Khach_San'] : 0));

$pageTitle = 'Quản lý loại phòng – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<style>
.adm-collapsible-note {
    background: #FFFBEB;
    border: 1px solid #FDE68A;
    border-left: 4px solid #D97706;
    border-radius: 12px;
    padding: 10px 14px;
    margin-bottom: 14px;
    color: #92400E;
    font-size: 13px;
}
.adm-collapsible-note > summary {
    cursor: pointer;
    list-style: none;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    font-weight: 700;
    color: #78350F;
    user-select: none;
}
.adm-collapsible-note > summary::-webkit-details-marker { display: none; }
.adm-collapsible-note-body {
    margin-top: 10px;
    padding-top: 10px;
    border-top: 1px dashed #FCD34D;
    font-size: 12.2px;
    line-height: 1.55;
    color: #78350F;
    max-height: 220px;
    overflow-y: auto;
}
body.adm-v2 .ha-rt-card {
    grid-template-columns: 120px minmax(0, 1fr) 128px;
    gap: 18px;
    align-items: start;
}
body.adm-v2 .ha-rt-thumb {
    width: 120px;
    max-width: 100%;
    flex-shrink: 0;
}
@media (max-width: 1120px) {
    body.adm-v2 .ha-rt-card {
        grid-template-columns: 120px minmax(0, 1fr);
        gap: 18px;
    }
    body.adm-v2 .ha-rt-thumb {
        width: 120px;
        max-width: 100%;
    }
}
@media (max-width: 640px) {
    body.adm-v2 .ha-rt-card {
        grid-template-columns: 1fr;
        gap: 14px;
    }
    body.adm-v2 .ha-rt-thumb {
        width: 100%;
        max-width: none;
        height: 150px;
    }
}
</style>
<div class="ha-page">
    <!-- Hero Header (Hinh 5.19) -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-bed"></i> HẠNG PHÒNG KHÁCH SẠN</span>
            <h1>Quản lý loại phòng</h1>
            <p>Xem, thêm, sửa, quản lý hình ảnh thực tế và trạng thái bán của các loại phòng. Giá phòng và tồn phòng được điều phối tại các mục riêng.</p>
        </div>
        <?php if (!empty($manageableHotels)): ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="ha-btn ha-btn--primary" data-ha-modal-open="haRoomFormModal">
                <i class="fa-solid fa-plus"></i> Thêm loại phòng
            </button>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>
    <?php if (!empty($duplicateGroupSummary)):
        $dupTotalCount = count($duplicateRoomPeerMap);
        $dupAllHiddenDemo = ($duplicateHiddenRoomCount > 0 && $duplicateHiddenRoomCount === $dupTotalCount);
    ?>
    <details class="adm-collapsible-note">
        <summary>
            <span style="display:inline-flex;align-items:center;gap:8px;min-width:0">
                <i class="fa-solid fa-clone" style="color:#D97706"></i>
                <span>
                    <?= $dupAllHiddenDemo
                        ? 'Lưu ý ảnh đại diện trùng lặp trên nhóm khách sạn mẫu ẩn (không ảnh hưởng danh mục công khai)'
                        : 'Lưu ý ảnh đại diện dùng chung giữa các hạng phòng' ?>
                </span>
            </span>
            <span style="display:inline-flex;align-items:center;gap:8px;flex-shrink:0">
                <span class="ha-badge ha-badge--amber"><?= number_format($dupTotalCount) ?> hạng phòng</span>
                <span style="font-size:11.8px;color:#92400E;font-weight:600">Xem chi tiết <i class="fa-solid fa-chevron-down" style="font-size:10px"></i></span>
            </span>
        </summary>
        <div class="adm-collapsible-note-body">
            <p style="margin:0 0 8px">
                Danh mục công khai hiện không còn ảnh phòng trùng liên khách sạn. Chi tiết <?= number_format($dupTotalCount) ?> hạng phòng dùng chung tệp ảnh<?= $duplicateHiddenRoomCount > 0 ? (' (gồm ' . number_format($duplicateHiddenRoomCount) . ' hạng phòng thuộc nhóm mẫu ẩn danh mục)') : '' ?>:
            </p>
            <ul style="margin:0;padding-left:18px;display:flex;flex-direction:column;gap:4px">
                <?php foreach ($duplicateGroupSummary as $_dupLine): ?>
                <li><?= e($_dupLine) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </details>
    <?php endif; ?>
    <?php if (!empty($roomPageAlerts)): ?>
    <?= haRenderAlertStack($roomPageAlerts, ['max_visible' => 2]) ?>
    <?php endif; ?>

    <?php if (empty($manageableHotels)): ?>
    <div class="ha-card ha-empty">
        <i class="fa-solid fa-bed"></i>
        <p style="margin:0">Tài khoản chưa được phân công khách sạn nào.</p>
    </div>
    <?php else: ?>

    <!-- 2-Column Workspace (Hinh 5.19: Filter Left + Visual Cards Right) -->
    <div class="ha-split-2col">
        <!-- Left Filter Card -->
        <aside class="ha-card ha-card--tight">
            <span class="ha-eyebrow" style="margin-bottom:6px">BỘ LỌC</span>
            <h2 class="ha-card-title" style="margin-bottom:12px">Lọc loại phòng</h2>

            <form method="GET" action="<?= BASE_URL ?>admin/loai-phong/" style="display:flex;flex-direction:column;gap:11px">
                <?php if ($userRole === 'hotel_admin'): ?>
                <input type="hidden" name="hotel_id" value="<?= (int)($rawHotelId ?: $activeScopeHid) ?>">
                <?php else: ?>
                <div>
                    <label class="ha-label" for="lpFilterHotel">Khách sạn</label>
                    <select id="lpFilterHotel" name="hotel_id" class="ha-select">
                        <option value="0">Tất cả KS (<?= count($manageableHotels) ?>)</option>
                        <?php foreach ($manageableHotels as $h): ?>
                        <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $rawHotelId ? 'selected' : '' ?>>
                            #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div>
                    <label class="ha-label" for="lpFilterQ">Từ khóa</label>
                    <input id="lpFilterQ" type="text" name="q" class="ha-input" placeholder="Tên phòng, loại giường, mô tả..." value="<?= e($filterQ) ?>">
                </div>
                <div>
                    <label class="ha-label" for="lpFilterStatus">Trạng thái</label>
                    <select id="lpFilterStatus" name="status" class="ha-select">
                        <option value="">Tất cả</option>
                        <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Đang hoạt động</option>
                        <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Chờ kiểm duyệt</option>
                        <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Ngừng hoạt động</option>
                    </select>
                </div>
                <button type="submit" class="ha-btn ha-btn--navy" style="width:100%">
                    <i class="fa-solid fa-magnifying-glass"></i> Lọc loại phòng
                </button>
            </form>

            <!-- Summary Counters (Hinh 5.19 bottom left) -->
            <div style="margin-top:16px;padding-top:14px;border-top:1px solid #edf2f7;display:flex;flex-direction:column;gap:8px">
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:700;color:#475569">
                    <span>TẤT CẢ</span>
                    <span class="ha-badge ha-badge--blue"><?= $cntAll ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:700;color:#475569">
                    <span>ĐANG HOẠT ĐỘNG</span>
                    <span class="ha-badge ha-badge--green"><?= $cntAct ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:700;color:#475569">
                    <span>CHỜ DUYỆT / NGỪNG</span>
                    <span class="ha-badge ha-badge--slate"><?= $cntOff ?></span>
                </div>
            </div>
            <!-- [BC178 Layer 7] Phân tầng 4 trạng thái sức chứa trung thực -->
            <div style="margin-top:12px;padding-top:12px;border-top:1px solid #edf2f7;display:flex;flex-direction:column;gap:7px">
                <span class="ha-eyebrow" style="margin-bottom:2px">SẴN SÀNG SỨC CHỨA (4 TRẠNG THÁI)</span>
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.6px;font-weight:700;color:#047857">
                    <span>Đã xác thực NL</span>
                    <span class="ha-badge ha-badge--green"><?= $cntCapExplicit ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.6px;font-weight:700;color:#b45309">
                    <span>Chỉ tổng khách (Có ĐK)</span>
                    <span class="ha-badge ha-badge--amber"><?= $cntCapTotalOnly ?></span>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.6px;font-weight:700;color:#475569">
                    <span>Chưa công bố</span>
                    <span class="ha-badge ha-badge--slate"><?= $cntCapUnknown ?></span>
                </div>
            </div>
        </aside>

        <!-- Right Visual Room Type Cards -->
        <div>
            <div class="ha-card ha-card--tight" style="margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                <div>
                    <span class="ha-eyebrow" style="margin-bottom:4px">DANH SÁCH</span>
                    <h2 class="ha-card-title">Các loại phòng đang quản lý (<?= count($filteredRooms) ?>)</h2>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <a href="<?= BASE_URL ?>admin/gia-phong/" class="ha-btn ha-btn--sm ha-btn--soft-blue"><i class="fa-solid fa-tags"></i> Quản lý giá</a>
                    <a href="<?= BASE_URL ?>admin/ton-phong/" class="ha-btn ha-btn--sm ha-btn--soft-blue"><i class="fa-solid fa-calendar-days"></i> Quản lý tồn</a>
                </div>
            </div>

            <?php if (empty($filteredRooms)): ?>
            <div class="ha-card ha-empty">
                <i class="fa-solid fa-bed"></i>
                <div style="font-weight:700;color:#334155;margin-bottom:4px">Không có loại phòng nào phù hợp bộ lọc</div>
                <div style="font-size:12.8px">Hãy thử xóa bộ lọc hoặc thêm loại phòng mới.</div>
            </div>
            <?php else: ?>
                <?php foreach ($filteredRooms as $rt):
                    $rid     = (int)$rt['Ma_Loai_Phong'];
                    $hid     = (int)$rt['Ma_Khach_San'];
                    $hasDeps = ((int)$rt['So_Don_Lien_Quan'] + (int)$rt['So_Lich_Ton'] + (int)$rt['So_Lich_Gia'] + (int)$rt['So_Lich_Su_Gia']) > 0;
                    $rtSt    = (string)($rt['Trang_Thai'] ?? 'active');
                    $isAct   = $rtSt === 'active';
                    $isPend  = $rtSt === 'pending';
                    $imgs    = $roomImagesMap[$rid] ?? [];
                    $primImg = null;
                    foreach ($imgs as $_im) {
                        if (!empty($_im['_exists'])) { $primImg = $_im; break; }
                    }
                    $tns     = $roomAmenitiesMap[$rid] ?? [];
                    $bedRows = $roomBedConfigsMap[$rid] ?? [];
                    $bedSumDisplay = !empty($bedRows) ? boFormatBedConfigRowsVi($bedRows) : (string)($rt['Loai_Giuong'] ?: 'Chưa rõ giường');
                    $roomCatStd = trim((string)($rt['Hang_Phong_Chuan'] ?? ''));
                    $rtCapMeta  = function_exists('boExtractRoomCapacityMeta')
                        ? boExtractRoomCapacityMeta($rt)
                        : ['max_adults' => null, 'max_children' => null, 'max_total' => null, 'effective_total' => null, 'intrinsic_tier' => 'unknown'];
                    $rtCapTier  = (string)$rtCapMeta['intrinsic_tier'];
                    $rtCapText  = function_exists('boFormatRoomCapacitySummaryText')
                        ? boFormatRoomCapacitySummaryText($rt)
                        : 'Chưa công bố sức chứa';
                    $sellSt     = (string)($rt['Trang_Thai_Mo_Ban'] ?? '');
                    $refPr   = $roomRefPriceMap[$rid] ?? null;
                    $dupPeers = $duplicateRoomPeerMap[$rid] ?? [];
                    $codeTag = 'LP' . str_pad((string)$rid, 3, '0', STR_PAD_LEFT);
                    $effPriceVal = null;
                    $effPriceMode = 'missing';
                    $effPriceDate = '';
                    if (is_array($refPr)) {
                        $effPriceVal  = $refPr['gia_thuc_te'] ?? ($refPr['effective_price'] ?? ($refPr['Gia_Thuc_Te'] ?? null));
                        $effPriceMode = (string)($refPr['pricing_mode'] ?? ($effPriceVal !== null ? 'inherited' : 'missing'));
                        $effPriceDate = (string)($refPr['effective_from_date'] ?? ($refPr['Ngay_Ap_Dung'] ?? ''));
                        if ($effPriceVal === null || (float)$effPriceVal <= 0) {
                            $effPriceMode = 'missing';
                        }
                    }
                ?>
                <article class="ha-rt-card">
                    <!-- Real Room Photo Thumbnail or Valid Shared Room Library Illustration -->
                    <div class="ha-rt-thumb" style="<?= $primImg ? '' : 'background:transparent;border:0;padding:0' ?>">
                        <?php if ($primImg): ?>
                            <img src="<?= e($primImg['_url']) ?>" alt="<?= e($rt['Ten_Loai_Phong']) ?>">
                            <?php if (!empty($primImg['_is_shared_library'])): ?>
                            <span class="ha-badge ha-badge--cyan" style="position:absolute;top:6px;left:6px;font-size:9.8px;padding:2px 6px" title="Ảnh minh họa từ thư viện dùng chung BookingOne (chưa xác thực thương mại)">
                                <i class="fa-solid fa-layer-group"></i> Thư viện mẫu
                            </span>
                            <?php elseif (!empty($dupPeers)): ?>
                            <span class="ha-rt-dup-tag" title="Ảnh đại diện đang trùng với: <?= e(implode(', ', $dupPeers)) ?> — nên tải ảnh riêng">
                                <i class="fa-solid fa-clone"></i> Trùng ảnh
                            </span>
                            <?php endif; ?>
                            <span class="ha-rt-code-tag"><?= e($codeTag) ?></span>
                        <?php else: ?>
                            <?= haRenderMissingImagePlaceholder('Chưa có ảnh phòng', $codeTag, 'md') ?>
                        <?php endif; ?>
                    </div>

                    <!-- Room Specs & Metrics -->
                    <div style="min-width:0">
                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px">
                            <h3 style="margin:0;font-size:16.5px;font-weight:800;color:#0f172a"><?= e($rt['Ten_Loai_Phong']) ?></h3>
                            <?= haRenderEntityStatusBadge($rtSt, 'room') ?>
                            <?php if ($roomCatStd !== ''): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10.8px"><?= e($roomCatStd) ?></span>
                            <?php endif; ?>
                            <?php if ($sellSt === 'cho_xac_minh'): ?>
                                <span class="ha-badge ha-badge--amber" style="font-size:10.5px"><i class="fa-solid fa-clipboard-check"></i> Cần xác minh QC</span>
                            <?php endif; ?>
                            <?php if ($rtCapTier === 'explicit_adult'): ?>
                                <span class="ha-badge ha-badge--green" style="font-size:10.5px" data-cap-tier="explicit_adult"><i class="fa-solid fa-user-check"></i> Sức chứa xác thực</span>
                            <?php elseif ($rtCapTier === 'total_only'): ?>
                                <span class="ha-badge ha-badge--amber" style="font-size:10.5px" data-cap-tier="total_only"><i class="fa-solid fa-triangle-exclamation"></i> Chưa tách giới hạn NL</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--slate" style="font-size:10.5px" data-cap-tier="unknown"><i class="fa-solid fa-circle-question"></i> Chưa công bố sức chứa</span>
                            <?php endif; ?>
                            <span class="ha-badge ha-badge--slate">#<?= $hid ?> · <?= e($rt['_hotel_name']) ?></span>
                        </div>

                        <div class="ha-spec-chips">
                            <span class="ha-spec-chip"><i class="fa-solid fa-bed" style="color:#2563eb"></i> <?= e($bedSumDisplay) ?></span>
                            <?php if ($rtCapTier === 'explicit_adult'): ?>
                                <span class="ha-spec-chip"><i class="fa-solid fa-user" style="color:#0284c7"></i> <?= (int)$rtCapMeta['max_adults'] ?> người lớn</span>
                                <span class="ha-spec-chip"><i class="fa-solid fa-child" style="color:#06b6d4"></i> <?= ($rtCapMeta['max_children'] === null) ? 'TE chưa xác minh' : ((int)$rtCapMeta['max_children'] . ' trẻ em') ?></span>
                                <span class="ha-spec-chip"><i class="fa-solid fa-users" style="color:#0f766e"></i> Tối đa <?= (int)$rtCapMeta['effective_total'] ?> khách</span>
                            <?php elseif ($rtCapTier === 'total_only'): ?>
                                <span class="ha-spec-chip" style="background:#fffbeb;border-color:#fde68a;color:#92400e"><i class="fa-solid fa-users" style="color:#d97706"></i> <?= e($rtCapText) ?></span>
                                <span class="ha-spec-chip"><i class="fa-solid fa-child" style="color:#06b6d4"></i> <?= ($rtCapMeta['max_children'] === null) ? 'TE chưa xác minh' : ((int)$rtCapMeta['max_children'] . ' trẻ em') ?></span>
                            <?php else: ?>
                                <span class="ha-spec-chip" style="background:#f1f5f9;color:#475569"><i class="fa-solid fa-users" style="color:#64748b"></i> Chưa công bố sức chứa</span>
                            <?php endif; ?>
                            <span class="ha-spec-chip"><i class="fa-solid fa-ruler-combined" style="color:#7c3aed"></i> <?= number_format((float)$rt['Dien_Tich_M2'], 0) ?> m²</span>
                            <span class="ha-spec-chip"><i class="fa-solid fa-door-closed" style="color:#059669"></i> <?= ((int)$rt['So_Luong_Phong'] > 0) ? ((int)$rt['So_Luong_Phong'] . ' phòng') : 'SL chưa xác minh' ?></span>
                            <?php if (!empty($rt['Cho_Phep_Giuong_Phu'])): ?>
                            <span class="ha-spec-chip"><i class="fa-solid fa-plus" style="color:#d97706"></i> Giường phụ<?= isset($rt['Phi_Giuong_Phu']) && $rt['Phi_Giuong_Phu'] !== null ? (' (+' . formatPrice((float)$rt['Phi_Giuong_Phu']) . ')') : '' ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($bedRows)): ?>
                        <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:6px">
                            <?php foreach ($bedRows as $br): ?>
                            <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:6px;background:#f8fafc;border:1px solid #e2e8f0;font-size:11px;color:#334155">
                                <strong style="color:#0f172a">N<?= (int)$br['Nhom_Cau_Hinh'] ?>:</strong>
                                <?= (int)$br['So_Luong_Giuong'] ?>× <?= e((string)$br['Ten_Tieng_Viet']) ?>
                                <?= trim((string)($br['Vi_Tri_Phong_Ngu'] ?? '')) !== '' ? ('· ' . e((string)$br['Vi_Tri_Phong_Ngu'])) : '' ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <div class="ha-rt-stats">
                            <div class="ha-rt-stat">
                                <div class="ha-field-lbl">Giá hiệu lực hôm nay</div>
                                <?php if ($effPriceMode === 'explicit' && $effPriceVal !== null): ?>
                                    <div style="font-size:14px;font-weight:800;color:#059669"><?= formatPrice((float)$effPriceVal) ?></div>
                                    <div style="font-size:11px;color:#047857;margin-top:2px">Lịch ngày <?= e(haFormatDate($effPriceDate)) ?></div>
                                <?php elseif ($effPriceMode === 'inherited' && $effPriceVal !== null): ?>
                                    <div style="font-size:14px;font-weight:800;color:#b45309"><?= formatPrice((float)$effPriceVal) ?></div>
                                    <div style="font-size:10.8px;color:#92400e;margin-top:2px">
                                        Kế thừa từ <?= e(haFormatDate($effPriceDate)) ?> ·
                                        <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= $hid ?>&room_type_id=<?= $rid ?>" style="color:#2563eb;font-weight:700;text-decoration:none">Cập nhật giá</a>
                                    </div>
                                <?php else: ?>
                                    <div style="font-size:12.4px;font-weight:800;color:#dc2626">Chưa cấu hình giá bán</div>
                                    <div style="font-size:10.8px;margin-top:2px">
                                        <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= $hid ?>&room_type_id=<?= $rid ?>" style="color:#2563eb;font-weight:700;text-decoration:none">Thiết lập ngay →</a>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="ha-rt-stat">
                                <div class="ha-field-lbl">Tiện nghi (<?= count($tns) ?>)</div>
                                <div style="font-size:12px;font-weight:700;color:#334155;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e(implode(', ', $tns)) ?>">
                                    <?= !empty($tns) ? e(implode(', ', array_slice($tns, 0, 3))) : 'Chưa gắn tiện nghi' ?>
                                </div>
                            </div>
                            <div class="ha-rt-stat">
                                <div class="ha-field-lbl">Ảnh &amp; Dữ liệu liên kết</div>
                                <div style="font-size:12.5px;font-weight:800;color:#0f172a">
                                    <?= count($imgs) ?> ảnh · <?= (int)$rt['So_Don_Lien_Quan'] > 0 ? ((int)$rt['So_Don_Lien_Quan'] . ' đơn đặt') : 'Chưa có đơn' ?>
                                </div>
                            </div>
                        </div>

                        <?php if (!empty($rt['Mo_Ta_Ngan'])): ?>
                        <div style="margin-top:9px;padding:8px 11px;border-radius:9px;background:#f8fafc;border:1px solid #edf2f7;font-size:12.4px;color:#475569">
                            <?= e((string)$rt['Mo_Ta_Ngan']) ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Right Action Column -->
                    <div class="ha-rt-actions" style="display:flex;flex-direction:column;gap:7px">
                        <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>&edit_room_id=<?= $rid ?>" class="ha-btn ha-btn--sm ha-btn--soft-blue" style="width:100%">
                            <i class="fa-solid fa-pen"></i> Sửa
                        </a>
                        <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>&img_room_id=<?= $rid ?>" class="ha-btn ha-btn--sm ha-btn--outline" style="width:100%">
                            <i class="fa-regular fa-images"></i> Ảnh (<?= count($imgs) ?>)
                        </a>
                        <?php if (!$isPend || $isAdminReviewer): ?>
                        <form method="POST" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="toggle_room_status">
                            <input type="hidden" name="ma_khach_san" value="<?= $hid ?>">
                            <input type="hidden" name="ma_loai_phong" value="<?= $rid ?>">
                            <input type="hidden" name="new_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft" style="width:100%">
                                <?= $isAct ? 'Ngừng bán' : 'Kích hoạt' ?>
                            </button>
                        </form>
                        <?php endif; ?>
                        <?php if (!$hasDeps): ?>
                        <form method="POST" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="delete_room_type">
                            <input type="hidden" name="ma_khach_san" value="<?= $hid ?>">
                            <input type="hidden" name="ma_loai_phong" value="<?= $rid ?>">
                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger" style="width:100%" data-ha-confirm-title="Xóa loại phòng" data-ha-confirm="Xóa loại phòng chưa có dữ liệu liên kết '<?= e($rt['Ten_Loai_Phong']) ?>'?">
                                <i class="fa-regular fa-trash-can"></i> Xóa
                            </button>
                        </form>
                        <?php else: ?>
                        <div style="font-size:10.8px;color:#94a3b8;text-align:center;padding:3px" title="Loại phòng đã có lịch giá, tồn phòng hoặc đơn đặt — bảo vệ toàn vẹn dữ liệu">
                            <i class="fa-solid fa-lock"></i> Đã khóa xóa
                        </div>
                        <?php endif; ?>
                    </div>
                </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Modal: Add / Edit Room Type (BC176 Multi-Bed Editor + Live Customer Card Preview) -->
    <?php
        $fRoom = $editingRoom ?: [];
        $curRoomSt = (string)($editingRoom['Trang_Thai'] ?? 'pending');
        $rawChild = $fRoom['So_Tre_Em_Toi_Da'] ?? null;
        $childPol = ($rawChild === null || $rawChild === '') ? 'unverified' : ((int)$rawChild === 0 ? 'not_allowed' : 'verified');
        $fBedRows = $editingRoom ? ($roomBedConfigsMap[(int)$editingRoom['Ma_Loai_Phong']] ?? []) : [];
        if (empty($fBedRows)) {
            $fBedRows = [[
                'Nhom_Cau_Hinh'    => 1,
                'Ma_Loai_Giuong'   => 2,
                'So_Luong_Giuong'  => 1,
                'Vi_Tri_Phong_Ngu' => '',
            ]];
        }
        $fAmenityIds = $editingRoom ? ($roomAmenityIdsMap[(int)$editingRoom['Ma_Loai_Phong']] ?? []) : [];
        $fAmenitySet = array_flip($fAmenityIds);
        $fSellStatus = strtolower(trim((string)($fRoom['Trang_Thai_Mo_Ban'] ?? 'tham_khao')));
        if (!in_array($fSellStatus, ['mo_ban', 'tham_khao', 'cho_xac_minh', 'tam_ngung'], true)) {
            $fSellStatus = 'tham_khao';
        }
        $isMoBanForm = ($fSellStatus === 'mo_ban');
        // [BC178 Layer 7] TUYỆT ĐỐI KHÔNG tự điền '2' khi So_Nguoi_Lon_Toi_Da IS NULL trên phòng tham_khao!
        $fAdultsVal = (isset($fRoom['So_Nguoi_Lon_Toi_Da']) && $fRoom['So_Nguoi_Lon_Toi_Da'] !== null && $fRoom['So_Nguoi_Lon_Toi_Da'] !== '' && (int)$fRoom['So_Nguoi_Lon_Toi_Da'] > 0)
            ? (int)$fRoom['So_Nguoi_Lon_Toi_Da']
            : null;
        $fTotalCapVal = (isset($fRoom['Tong_Suc_Chua_Toi_Da']) && $fRoom['Tong_Suc_Chua_Toi_Da'] !== null && $fRoom['Tong_Suc_Chua_Toi_Da'] !== '' && (int)$fRoom['Tong_Suc_Chua_Toi_Da'] > 0)
            ? (int)$fRoom['Tong_Suc_Chua_Toi_Da']
            : null;
        $editingFutureBookingInfo = $editingRoom
            ? boCheckRoomTypeConfirmedFutureBookingConflict($db, (int)$editingRoom['Ma_Loai_Phong'], $fAdultsVal, $rawChild !== null ? (int)$rawChild : null, $fTotalCapVal, !empty($fRoom['So_Luong_Phong']) ? (int)$fRoom['So_Luong_Phong'] : null)
            : ['has_active_future_bookings' => false, 'active_bookings_count' => 0];
    ?>
    <div class="ha-modal-backdrop <?= $editingRoom ? 'is-open' : '' ?>" id="haRoomFormModal" role="dialog" aria-modal="true" aria-labelledby="haRoomModalTitle">
        <div class="ha-modal ha-modal--lg" style="max-width:860px">
            <div class="ha-modal-head">
                <h3 id="haRoomModalTitle"><?= $editingRoom ? ('Chỉnh sửa hạng phòng & cấu hình giường #' . (int)$editingRoom['Ma_Loai_Phong']) : 'Thêm hạng phòng & cấu hình đa giường' ?></h3>
                <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>" class="ha-modal-close" style="display:inline-flex;align-items:center;justify-content:center;text-decoration:none" data-ha-modal-close="haRoomFormModal" aria-label="Đóng hộp thoại">&times;</a>
            </div>
            <form method="POST" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>" id="haRoomEditorForm">
                <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="save_room_type">
                    <input type="hidden" name="ma_loai_phong" value="<?= (int)($editingRoom['Ma_Loai_Phong'] ?? 0) ?>">
                    <input type="hidden" name="trang_thai_mo_ban" value="<?= e($fSellStatus) ?>">
                    <input type="hidden" name="bed_editor_submitted" value="1">
                    <input type="hidden" name="room_amenities_submitted" value="1">

                    <?php if (!empty($editingFutureBookingInfo['has_active_future_bookings'])): ?>
                    <div style="grid-column:1/-1;background:#FFFBEB;border:1px solid #FDE68A;border-radius:10px;padding:10px 12px;font-size:12.4px;color:#92400E">
                        <i class="fa-solid fa-shield-halved" style="color:#D97706"></i>
                        <strong>Bảo vệ đơn đặt phòng tương lai:</strong> Hạng phòng này đang có <strong><?= (int)$editingFutureBookingInfo['active_bookings_count'] ?></strong> đơn tương lai đã/đang xác nhận. Hệ thống sẽ chặn (HTTP 409) nếu bạn hạ sức chứa hoặc số lượng phòng vật lý thấp hơn các đơn đã xác nhận (tuyệt đối không làm thay đổi đơn cũ).
                    </div>
                    <?php endif; ?>

                    <div>
                        <label class="ha-label" for="lpModHotel">Khách sạn áp dụng *</label>
                        <select id="lpModHotel" name="ma_khach_san" class="ha-select" required>
                            <?php foreach ($manageableHotels as $h): ?>
                            <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $defaultFormHotelId ? 'selected' : '' ?>>
                                #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="lpModName">Tên loại phòng *</label>
                        <input id="lpModName" type="text" name="ten_loai_phong" class="ha-input" required maxlength="150" value="<?= e((string)($fRoom['Ten_Loai_Phong'] ?? '')) ?>">
                    </div>
                    <div>
                        <label class="ha-label" for="lpModCat">Hạng phòng chuẩn</label>
                        <select id="lpModCat" name="hang_phong_chuan" class="ha-select">
                            <option value="">-- Chọn hạng phòng chuẩn --</option>
                            <?php foreach ($canonicalRoomCats as $catKey => $catLbl): ?>
                            <option value="<?= e($catKey) ?>" <?= ((string)($fRoom['Hang_Phong_Chuan'] ?? '')) === $catKey ? 'selected' : '' ?>><?= e($catLbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="lpModArea">Diện tích (m²) *</label>
                        <input id="lpModArea" type="number" name="dien_tich_m2" class="ha-input" step="0.5" min="1" max="2000" required value="<?= e((string)($fRoom['Dien_Tich_M2'] ?? '28')) ?>">
                    </div>

                    <!-- Multi-Bed Repeater -->
                    <style>
                        body.adm-v2 .lp-bed-row {
                            display: grid;
                            grid-template-columns: minmax(152px, 165px) minmax(150px, 1.2fr) 82px minmax(120px, 1fr) 38px;
                            gap: 8px;
                            align-items: end;
                            background: #fff;
                            border: 1px solid #e2e8f0;
                            border-radius: 8px;
                            padding: 8px;
                        }
                        body.adm-v2 .lp-bed-row > div {
                            min-width: 0;
                        }
                        body.adm-v2 .lp-bed-row .lp-bed-grp {
                            min-width: 152px;
                            width: 100%;
                            box-sizing: border-box;
                        }
                        @media (max-width: 640px) {
                            body.adm-v2 .lp-bed-row {
                                grid-template-columns: 1fr;
                            }
                            body.adm-v2 .lp-bed-row .lp-bed-grp {
                                min-width: 0;
                            }
                        }
                    </style>
                    <div style="grid-column:1/-1;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:12px">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                            <div>
                                <div style="font-size:13px;font-weight:800;color:#0f172a">
                                    <i class="fa-solid fa-bed" style="color:#2563eb"></i> Cấu hình đa giường chuẩn *
                                </div>
                                <div style="font-size:11.5px;color:#64748b">Thêm nhiều dòng cho phòng nhiều giường/nhiều phòng ngủ, hoặc đặt Nhóm 2 để tạo lựa chọn linh hoạt ("hoặc").</div>
                            </div>
                            <button type="button" id="btnAddBedRow" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                                <i class="fa-solid fa-plus"></i> Thêm dòng giường
                            </button>
                        </div>
                        <div id="lpBedRowsContainer" style="display:flex;flex-direction:column;gap:8px">
                            <?php foreach ($fBedRows as $bIdx => $bRow): ?>
                            <div class="lp-bed-row">
                                <div>
                                    <label class="ha-label" for="bedGrp_<?= $bIdx ?>" style="font-size:11px">Nhóm cấu hình</label>
                                    <select id="bedGrp_<?= $bIdx ?>" name="bed_group[]" class="ha-select lp-bed-grp" style="font-size:12.2px;padding:6px 8px">
                                        <option value="1" <?= (int)($bRow['Nhom_Cau_Hinh'] ?? 1) === 1 ? 'selected' : '' ?>>Nhóm 1 (Chính)</option>
                                        <option value="2" <?= (int)($bRow['Nhom_Cau_Hinh'] ?? 1) === 2 ? 'selected' : '' ?>>Nhóm 2 (Hoặc)</option>
                                        <option value="3" <?= (int)($bRow['Nhom_Cau_Hinh'] ?? 1) === 3 ? 'selected' : '' ?>>Nhóm 3 (Hoặc)</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="ha-label" for="bedType_<?= $bIdx ?>" style="font-size:11px">Loại giường (7 chuẩn)</label>
                                    <select id="bedType_<?= $bIdx ?>" name="bed_type_id[]" class="ha-select lp-bed-type" style="font-size:12.2px;padding:6px 8px" required>
                                        <?php foreach ($canonicalBedTypes as $bt): ?>
                                        <option value="<?= (int)$bt['Ma_Loai_Giuong'] ?>"
                                                data-cap="<?= (int)$bt['Suc_Chua_Mac_Dinh'] ?>"
                                                data-code="<?= e((string)($bt['Ma_Code'] ?? '')) ?>"
                                                data-label="<?= e((string)$bt['Ten_Tieng_Viet']) ?>"
                                                <?= (int)($bRow['Ma_Loai_Giuong'] ?? 2) === (int)$bt['Ma_Loai_Giuong'] ? 'selected' : '' ?>>
                                            <?= e((string)$bt['Ten_Tieng_Viet']) ?> (<?= (int)$bt['Suc_Chua_Mac_Dinh'] ?> khách)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label class="ha-label" for="bedQty_<?= $bIdx ?>" style="font-size:11px">Số lượng</label>
                                    <input id="bedQty_<?= $bIdx ?>" type="number" name="bed_qty[]" class="ha-input lp-bed-qty" min="1" max="20" required value="<?= max(1, (int)($bRow['So_Luong_Giuong'] ?? 1)) ?>" style="font-size:12.2px;padding:6px 8px">
                                </div>
                                <div>
                                    <label class="ha-label" for="bedZone_<?= $bIdx ?>" style="font-size:11px">Khu vực / Phòng ngủ</label>
                                    <input id="bedZone_<?= $bIdx ?>" type="text" name="bed_zone[]" class="ha-input lp-bed-zone" maxlength="80" value="<?= e((string)($bRow['Vi_Tri_Phong_Ngu'] ?? '')) ?>" placeholder="VD: Phòng ngủ 1" style="font-size:12.2px;padding:6px 8px">
                                </div>
                                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-danger lp-remove-bed-btn" aria-label="Xóa dòng giường này" title="Xóa dòng giường" style="padding:7px 0;justify-content:center">
                                    <i class="fa-solid fa-trash-can"></i>
                                </button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div style="margin-top:8px">
                            <label class="ha-label" for="lpModBed" style="font-size:11.2px">Tóm tắt cấu hình giường hiển thị cho khách (tự động đồng bộ)</label>
                            <input id="lpModBed" type="text" name="loai_giuong" class="ha-input" readonly maxlength="150" value="<?= e((string)($fRoom['Loai_Giuong'] ?? '1 giường đôi')) ?>" style="background:#f1f5f9;font-size:12.2px">
                        </div>
                    </div>

                    <!-- Occupancy & Extra Bed (BC178 Layer 7: giữ trống -> NULL trên tham_khao, chỉ required trên mo_ban) -->
                    <div>
                        <label class="ha-label" for="lpModAdults">Người lớn tối đa <?= $isMoBanForm ? '*' : '(tùy chọn trên tham khảo)' ?></label>
                        <input id="lpModAdults" type="number" name="so_nguoi_lon_toi_da" class="ha-input" min="1" max="20" <?= $isMoBanForm ? 'required' : '' ?> value="<?= $fAdultsVal !== null ? (int)$fAdultsVal : '' ?>" placeholder="<?= $isMoBanForm ? 'VD: 2' : 'Để trống nếu chưa xác minh' ?>">
                    </div>
                    <div>
                        <label class="ha-label" for="haModChildPolicy">Chính sách trẻ em *</label>
                        <select id="haModChildPolicy" name="chinh_sach_tre_em" class="ha-select">
                            <option value="unverified" <?= $childPol === 'unverified' ? 'selected' : '' ?>>Chưa xác minh</option>
                            <option value="not_allowed" <?= $childPol === 'not_allowed' ? 'selected' : '' ?>>Không nhận trẻ em (0)</option>
                            <option value="verified" <?= $childPol === 'verified' ? 'selected' : '' ?>>Đã xác minh số TE</option>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="haModChild">Số trẻ em tối đa</label>
                        <input type="number" id="haModChild" name="so_tre_em_toi_da" class="ha-input" min="1" max="15" value="<?= $childPol === 'verified' ? (int)$rawChild : '' ?>" <?= $childPol !== 'verified' ? 'disabled' : '' ?>>
                    </div>
                    <div>
                        <label class="ha-label" for="lpModTotalCap">Tổng sức chứa tối đa (NL+TE) <?= $isMoBanForm ? '*' : '(tùy chọn)' ?></label>
                        <input id="lpModTotalCap" type="number" name="tong_suc_chua_toi_da" class="ha-input" min="1" max="30" <?= $isMoBanForm ? 'required' : '' ?> value="<?= $fTotalCapVal !== null ? (int)$fTotalCapVal : '' ?>" placeholder="<?= $isMoBanForm ? 'VD: 2' : 'Để trống nếu chưa công bố' ?>">
                    </div>
                    <div>
                        <label class="ha-label" for="lpModQty">Số phòng vật lý</label>
                        <input id="lpModQty" type="number" name="so_luong_phong" class="ha-input" min="1" max="500" value="<?= ((int)($fRoom['So_Luong_Phong'] ?? 0) > 0) ? (int)$fRoom['So_Luong_Phong'] : '' ?>" placeholder="Để trống nếu chưa xác minh">
                    </div>
                    <div>
                        <label class="ha-label" for="lpModChildAge">Chính sách độ tuổi trẻ em</label>
                        <input id="lpModChildAge" type="text" name="chinh_sach_tuoi_tre_em" class="ha-input" maxlength="255" value="<?= e((string)($fRoom['Chinh_Sach_Tuoi_Tre_Em'] ?? '')) ?>" placeholder="VD: Miễn phí trẻ dưới 6 tuổi ngủ chung">
                    </div>
                    <div>
                        <label class="ha-label" for="lpModExtraBed">Cho phép kê giường phụ</label>
                        <select id="lpModExtraBed" name="cho_phep_giuong_phu" class="ha-select">
                            <option value="0" <?= empty($fRoom['Cho_Phep_Giuong_Phu']) ? 'selected' : '' ?>>Không hỗ trợ giường phụ</option>
                            <option value="1" <?= !empty($fRoom['Cho_Phep_Giuong_Phu']) ? 'selected' : '' ?>>Có hỗ trợ kê giường phụ</option>
                        </select>
                    </div>
                    <div>
                        <label class="ha-label" for="lpModExtraFee">Phụ thu giường phụ (VNĐ/đêm)</label>
                        <input id="lpModExtraFee" type="number" name="phi_giuong_phu" class="ha-input" min="0" max="50000000" step="10000" value="<?= isset($fRoom['Phi_Giuong_Phu']) && $fRoom['Phi_Giuong_Phu'] !== null ? (int)$fRoom['Phi_Giuong_Phu'] : '' ?>" placeholder="VD: 350000">
                    </div>

                    <!-- Live Customer Card Preview + Mismatch Detector -->
                    <div id="lpLivePreviewCard" style="grid-column:1/-1;background:#ffffff;border:1.5px solid #cbd5e1;border-radius:12px;padding:12px">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px">
                            <span style="font-size:11.5px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:#0284c7">
                                <i class="fa-solid fa-eye"></i> Xem trước thẻ phòng phía Khách hàng
                            </span>
                            <span id="lpPreviewCatBadge" class="ha-badge ha-badge--blue" style="font-size:10.5px"><?= e((string)($fRoom['Hang_Phong_Chuan'] ?? 'Chưa chọn hạng chuẩn')) ?></span>
                        </div>
                        <div id="lpPreviewTitle" style="font-size:15px;font-weight:800;color:#0f172a"><?= e((string)($fRoom['Ten_Loai_Phong'] ?? 'Tên loại phòng')) ?></div>
                        <div id="lpPreviewSummary" style="font-size:13px;font-weight:700;color:#334155;margin-top:4px"><?= $editingRoom ? e(boFormatRoomCapacitySummaryText($fRoom)) : 'Đang đồng bộ xem trước cấu hình phòng...' ?></div>
                        <div id="lpPreviewSub" style="font-size:11.8px;color:#64748b;margin-top:3px"></div>
                        <div id="lpLivePreviewWarn" style="display:none;margin-top:8px;padding:8px 10px;border-radius:8px;font-size:12px;font-weight:700"></div>
                    </div>

                    <!-- Room Amenities -->
                    <?php if (!empty($allRoomAmenitiesCatalog)): ?>
                    <div style="grid-column:1/-1;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                        <div style="font-size:12.2px;font-weight:800;color:#0f172a;margin-bottom:6px">
                            <i class="fa-solid fa-sliders" style="color:#2563eb"></i> Tiện nghi trong phòng (<?= count($allRoomAmenitiesCatalog) ?>)
                        </div>
                        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(165px,1fr));gap:6px">
                            <?php foreach ($allRoomAmenitiesCatalog as $ram):
                                $ramId = (int)$ram['Ma_Tien_Nghi'];
                            ?>
                            <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#334155;cursor:pointer">
                                <input type="checkbox" name="room_amenity_ids[]" value="<?= $ramId ?>" <?= isset($fAmenitySet[$ramId]) ? 'checked' : '' ?>>
                                <span><?= e((string)$ram['Ten_Tien_Nghi']) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Optional Curated 74-Photo / 18-Group Real Room Library Picker (BC178 Governance v2.4) -->
                    <div style="grid-column:1/-1;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:11px 12px">
                        <label class="ha-label" for="lpModRoomLib">
                            <i class="fa-solid fa-camera" style="color:#0284c7"></i>
                            Chọn ảnh chụp thật từ thư viện phòng dùng chung (<?= count($sharedRoomLibrary) ?> ảnh thật · <?= count($sharedRoomLibGroups) ?> nhóm hạng phòng/giường · ảnh minh họa dùng chung, chưa xác thực thương mại)
                        </label>
                        <select id="lpModRoomLib" name="room_library_path" class="ha-select">
                            <option value="">-- Không đổi ảnh (hoặc tải ảnh chụp thật riêng bằng nút Ảnh) --</option>
                            <?php foreach ($sharedRoomLibGroups as $libGrp): ?>
                            <optgroup label="<?= e((string)$libGrp['group_label']) ?> (<?= count($libGrp['items']) ?> ảnh thật)">
                                <?php foreach ($libGrp['items'] as $libOpt): ?>
                                <option value="<?= e($libOpt['path']) ?>"
                                        data-url="<?= e($libOpt['url']) ?>"
                                        data-group="<?= e((string)$libOpt['group_key']) ?>"
                                        data-group-label="<?= e((string)$libOpt['group_label']) ?>"
                                        data-bed-hint="<?= e((string)$libOpt['bed_hint']) ?>"
                                        data-bed-codes="<?= e(implode(',', (array)$libOpt['bed_codes'])) ?>"
                                        data-license="<?= e((string)($libOpt['license'] ?: 'Wikimedia CC')) ?>"
                                        data-author="<?= e((string)($libOpt['author'] ?: 'Wikimedia Commons')) ?>"
                                        data-dims="<?= (int)$libOpt['width'] ?>×<?= (int)$libOpt['height'] ?>">
                                    <?= e($libOpt['label']) ?> (<?= e($libOpt['filename']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" id="lpModImgMode" name="che_do_hinh_anh" value="default_system">
                        <div id="lpModRoomLibPreview" style="display:none;margin-top:9px;background:#ffffff;border:1px solid #cbd5e1;border-radius:10px;padding:10px;gap:12px;align-items:flex-start;flex-wrap:wrap">
                            <img id="lpModRoomLibPreviewImg" src="<?= e(haGetTransparentImagePlaceholderUri()) ?>" alt="Xem trước ảnh thư viện phòng thật" style="width:128px;height:96px;object-fit:cover;border-radius:8px;border:1px solid #cbd5e1;flex-shrink:0">
                            <div style="flex:1;min-width:190px;font-size:12px;color:#334155;line-height:1.45">
                                <div id="lpModRoomLibPreviewTitle" style="font-weight:800;color:#0f172a"></div>
                                <div id="lpModRoomLibPreviewMeta" style="font-size:11.4px;color:#64748b;margin-top:2px"></div>
                                <div id="lpModRoomLibBedNotice" style="margin-top:6px;padding:6px 8px;border-radius:7px;font-size:11.6px;font-weight:700"></div>
                            </div>
                        </div>
                    </div>

                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="lpModSource">Nguồn đối chiếu dữ liệu *</label>
                        <input id="lpModSource" type="text" name="nguon_du_lieu" class="ha-input" <?= !$editingRoom ? 'required' : '' ?> maxlength="500" value="<?= e((string)($fRoom['Nguon_Du_Lieu'] ?? 'Hồ sơ đối tác khách sạn BookingOne')) ?>">
                    </div>
                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="lpModDesc">Mô tả ngắn</label>
                        <input id="lpModDesc" type="text" name="mo_ta_ngan" class="ha-input" maxlength="500" value="<?= e((string)($fRoom['Mo_Ta_Ngan'] ?? '')) ?>">
                    </div>
                    <?php if (!$isAdminReviewer && (!$editingRoom || $curRoomSt === 'pending')): ?>
                    <input type="hidden" name="trang_thai" value="pending">
                    <?php else: ?>
                    <input type="hidden" name="trang_thai" value="<?= e($curRoomSt) ?>">
                    <?php endif; ?>
                    <div style="grid-column:1/-1;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                        <label style="display:flex;align-items:flex-start;gap:8px;font-size:12.6px;color:#334155;cursor:pointer">
                            <input type="checkbox" name="xac_nhan_thong_so" value="1" <?= (!$editingRoom || $curRoomSt === 'pending') ? 'required' : 'checked' ?> style="margin-top:3px">
                            <span>Tôi xác nhận thông số Tên loại phòng, Hạng phòng chuẩn, Cấu hình đa giường, Diện tích và Sức chứa khớp thực tế khách sạn.</span>
                        </label>
                    </div>
                </div>
                <div class="ha-modal-foot">
                    <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>" class="ha-btn ha-btn--soft" data-ha-modal-close="haRoomFormModal">Hủy</a>
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu loại phòng</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal: Room Image Management (ANH_LOAI_PHONG + Shared Room Library Picker) -->
    <?php if ($imgRoom):
        $mRid = (int)$imgRoom['Ma_Loai_Phong'];
        $mHid = (int)$imgRoom['Ma_Khach_San'];
        $mImgs = $roomImagesMap[$mRid] ?? [];
    ?>
    <div class="ha-modal-backdrop is-open" id="haRoomImgModal" role="dialog" aria-modal="true" aria-labelledby="haRoomImgModalTitle">
        <div class="ha-modal ha-modal--lg">
            <div class="ha-modal-head">
                <h3 id="haRoomImgModalTitle">Hình ảnh loại phòng: <?= e($imgRoom['Ten_Loai_Phong']) ?> (#<?= $mRid ?>)</h3>
                <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>" class="ha-modal-close" style="display:inline-flex;align-items:center;justify-content:center;text-decoration:none" aria-label="Đóng hộp thoại ảnh">&times;</a>
            </div>
            <div class="ha-modal-body">
                <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>&img_room_id=<?= $mRid ?>"
                      style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px;margin-bottom:12px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="upload_room_image">
                    <input type="hidden" name="ma_khach_san" value="<?= $mHid ?>">
                    <input type="hidden" name="ma_loai_phong" value="<?= $mRid ?>">
                    <label class="sr-only" for="haRoomUploadInput">Chọn tệp hình ảnh thật loại phòng</label>
                    <input id="haRoomUploadInput" type="file" name="room_image_file" accept=".jpg,.jpeg,.png,.webp" required style="font-size:12.5px">
                    <label style="font-size:12.5px;font-weight:700;display:inline-flex;align-items:center;gap:5px"><input type="checkbox" name="la_anh_chinh" value="1"> Đặt ảnh chính</label>
                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary"><i class="fa-solid fa-upload"></i> Tải ảnh chụp thật</button>
                    <div id="roomUploadPreview" style="display:none;width:100%;align-items:center;gap:10px;padding:8px;background:#fff;border:1.5px dashed #2563eb;border-radius:8px">
                        <img id="roomUploadPreviewImg" src="<?= e(haGetTransparentImagePlaceholderUri()) ?>" alt="Xem trước ảnh phòng" style="width:96px;height:64px;object-fit:cover;border-radius:6px">
                        <div id="roomUploadPreviewMeta" style="font-size:12px;color:#334155"></div>
                    </div>
                </form>

                <?php if (!empty($sharedRoomLibrary)):
                    $imgRoomBedRows   = $roomBedConfigsMap[$mRid] ?? [];
                    $imgRoomBedCodes  = array_values(array_unique(array_filter(array_map(static fn(array $br): string => strtoupper(trim((string)($br['Ma_Code'] ?? ''))), $imgRoomBedRows))));
                    $imgRoomBedSumTxt = !empty($imgRoomBedRows) ? boFormatBedConfigRowsVi($imgRoomBedRows) : (string)($imgRoom['Loai_Giuong'] ?? '');
                ?>
                <form method="POST" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>&img_room_id=<?= $mRid ?>"
                      style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:12px;margin-bottom:14px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="attach_room_library_image">
                    <input type="hidden" name="ma_khach_san" value="<?= $mHid ?>">
                    <input type="hidden" name="ma_loai_phong" value="<?= $mRid ?>">
                    <div style="flex:1;min-width:240px">
                        <label class="ha-label" for="haRoomLibSelect" style="color:#0f172a">
                            <i class="fa-solid fa-camera" style="color:#0284c7"></i>
                            Hoặc chọn từ kho <?= count($sharedRoomLibrary) ?> ảnh chụp thật thư viện phòng (<?= count($sharedRoomLibGroups) ?> nhóm hạng phòng/giường · ảnh chụp thật minh họa dùng chung, chưa xác thực thương mại)
                        </label>
                        <select id="haRoomLibSelect"
                                name="room_library_path"
                                class="ha-select"
                                data-room-bed-codes="<?= e(implode(',', $imgRoomBedCodes)) ?>"
                                data-room-bed-summary="<?= e($imgRoomBedSumTxt) ?>"
                                required>
                            <option value="">-- Chọn ảnh chụp thật khớp nhóm giường của phòng --</option>
                            <?php foreach ($sharedRoomLibGroups as $libGrp): ?>
                            <optgroup label="<?= e((string)$libGrp['group_label']) ?> (<?= count($libGrp['items']) ?> ảnh thật)">
                                <?php foreach ($libGrp['items'] as $libOpt): ?>
                                <option value="<?= e($libOpt['path']) ?>"
                                        data-url="<?= e($libOpt['url']) ?>"
                                        data-group="<?= e((string)$libOpt['group_key']) ?>"
                                        data-group-label="<?= e((string)$libOpt['group_label']) ?>"
                                        data-bed-hint="<?= e((string)$libOpt['bed_hint']) ?>"
                                        data-bed-codes="<?= e(implode(',', (array)$libOpt['bed_codes'])) ?>"
                                        data-license="<?= e((string)($libOpt['license'] ?: 'Wikimedia CC')) ?>"
                                        data-author="<?= e((string)($libOpt['author'] ?: 'Wikimedia Commons')) ?>"
                                        data-dims="<?= (int)$libOpt['width'] ?>×<?= (int)$libOpt['height'] ?>">
                                    <?= e($libOpt['label']) ?> (<?= e($libOpt['filename']) ?>)
                                </option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <label style="font-size:12.2px;font-weight:700;display:inline-flex;align-items:center;gap:5px;padding-bottom:8px"><input type="checkbox" name="la_anh_chinh" value="1" checked> Đặt ảnh chính</label>
                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-blue"><i class="fa-solid fa-layer-group"></i> Gắn ảnh thư viện</button>
                    <div id="haRoomLibPreview" style="display:none;width:100%;background:#ffffff;border:1px solid #cbd5e1;border-radius:10px;padding:10px;gap:12px;align-items:flex-start;flex-wrap:wrap">
                        <img id="haRoomLibPreviewImg" src="<?= e(haGetTransparentImagePlaceholderUri()) ?>" alt="Xem trước ảnh thư viện phòng thật" style="width:128px;height:96px;object-fit:cover;border-radius:8px;border:1px solid #cbd5e1;flex-shrink:0">
                        <div style="flex:1;min-width:190px;font-size:12px;color:#334155;line-height:1.45">
                            <div id="haRoomLibPreviewTitle" style="font-weight:800;color:#0f172a"></div>
                            <div id="haRoomLibPreviewMeta" style="font-size:11.4px;color:#64748b;margin-top:2px"></div>
                            <div id="haRoomLibBedNotice" style="margin-top:6px;padding:6px 8px;border-radius:7px;font-size:11.6px;font-weight:700"></div>
                        </div>
                    </div>
                </form>
                <?php endif; ?>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px">
                    <?php foreach ($mImgs as $mi):
                        $isP = ((int)$mi['La_Anh_Chinh'] === 1);
                    ?>
                    <div style="border:<?= $isP ? '2px solid #2563eb' : '1px solid #e2e8f0' ?>;border-radius:10px;overflow:hidden">
                        <div style="height:110px;background:#f1f5f9;position:relative">
                            <?php if (!empty($mi['_exists'])): ?>
                                <img src="<?= e($mi['_url']) ?>" alt="Ảnh phòng #<?= (int)$mi['Ma_Anh'] ?>" style="width:100%;height:100%;object-fit:cover;display:block">
                            <?php else: ?>
                                <?= haRenderMissingImagePlaceholder('Tệp ảnh không tồn tại', '', 'sm') ?>
                            <?php endif; ?>
                            <?php if ($isP): ?><span class="ha-badge ha-badge--blue" style="position:absolute;top:6px;left:6px">Ảnh chính</span><?php endif; ?>
                            <?php if (!empty($mi['_is_shared_library'])): ?><span class="ha-badge ha-badge--cyan" style="position:absolute;bottom:6px;left:6px;font-size:9.8px">Thư viện mẫu</span><?php endif; ?>
                        </div>
                        <div style="padding:8px;display:flex;gap:6px;flex-wrap:wrap">
                            <?php if (!$isP): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>&img_room_id=<?= $mRid ?>">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="set_primary_room_image">
                                <input type="hidden" name="ma_khach_san" value="<?= $mHid ?>">
                                <input type="hidden" name="ma_loai_phong" value="<?= $mRid ?>">
                                <input type="hidden" name="ma_anh" value="<?= (int)$mi['Ma_Anh'] ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-blue">Ảnh chính</button>
                            </form>
                            <?php endif; ?>
                            <?php if (count($mImgs) > 1): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= $rawHotelId ?>&img_room_id=<?= $mRid ?>">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="delete_room_image">
                                <input type="hidden" name="ma_khach_san" value="<?= $mHid ?>">
                                <input type="hidden" name="ma_loai_phong" value="<?= $mRid ?>">
                                <input type="hidden" name="ma_anh" value="<?= (int)$mi['Ma_Anh'] ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger" data-ha-confirm-title="Xóa ảnh phòng" data-ha-confirm="Xóa hình ảnh này khỏi loại phòng?">Xóa</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
<script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
document.addEventListener('DOMContentLoaded', function () {
    var cpSel = document.getElementById('haModChildPolicy');
    var cpInp = document.getElementById('haModChild');
    var adultsInp = document.getElementById('lpModAdults');
    var totCapInp = document.getElementById('lpModTotalCap');
    var nameInp = document.getElementById('lpModName');
    var catSel = document.getElementById('lpModCat');
    var areaInp = document.getElementById('lpModArea');
    var bedSumInp = document.getElementById('lpModBed');
    var extraSel = document.getElementById('lpModExtraBed');
    var extraFeeInp = document.getElementById('lpModExtraFee');
    var childAgeInp = document.getElementById('lpModChildAge');
    var roomLibSel = document.getElementById('lpModRoomLib');
    var imgModeInp = document.getElementById('lpModImgMode');
    var bedContainer = document.getElementById('lpBedRowsContainer');
    var addBedBtn = document.getElementById('btnAddBedRow');
    var bedRowSeq = bedContainer ? bedContainer.querySelectorAll('.lp-bed-row').length : 1;

    var bedTypeCatalog = <?= json_encode(array_map(static fn($bt) => [
        'id'    => (int)$bt['Ma_Loai_Giuong'],
        'code'  => (string)($bt['Ma_Code'] ?? ''),
        'label' => (string)$bt['Ten_Tieng_Viet'],
        'cap'   => (int)$bt['Suc_Chua_Mac_Dinh'],
    ], $canonicalBedTypes), JSON_UNESCAPED_UNICODE) ?>;

    function lcBedLabel(lbl) {
        if (!lbl) return 'giường';
        return lbl.indexOf('Giường') === 0 ? ('giường' + lbl.slice(6)) : lbl;
    }

    function updateRoomLivePreview() {
        var rows = bedContainer ? bedContainer.querySelectorAll('.lp-bed-row') : [];
        var groups = {};
        var groupCaps = {};
        var totalBedsCount = 0;
        var invalidQty = false;

        rows.forEach(function (row) {
            var grpSel = row.querySelector('.lp-bed-grp');
            var typSel = row.querySelector('.lp-bed-type');
            var qtyInp = row.querySelector('.lp-bed-qty');
            var zoneInp = row.querySelector('.lp-bed-zone');
            var grp = parseInt(grpSel ? grpSel.value : '1', 10) || 1;
            var qty = parseInt(qtyInp ? qtyInp.value : '0', 10);
            var opt = typSel && typSel.options[typSel.selectedIndex] ? typSel.options[typSel.selectedIndex] : null;
            var bLbl = opt ? (opt.getAttribute('data-label') || opt.textContent) : 'Giường đôi';
            var bCap = opt ? (parseInt(opt.getAttribute('data-cap') || '2', 10) || 2) : 2;
            var zone = zoneInp ? zoneInp.value.trim() : '';

            if (isNaN(qty) || qty <= 0) {
                invalidQty = true;
                return;
            }
            totalBedsCount += qty;
            if (!groups[grp]) groups[grp] = [];
            if (!groupCaps[grp]) groupCaps[grp] = 0;
            groupCaps[grp] += qty * bCap;
            groups[grp].push(qty + ' ' + lcBedLabel(bLbl) + (zone ? (' (' + zone + ')') : ''));
        });

        var grpKeys = Object.keys(groups).sort(function (a, b) { return parseInt(a, 10) - parseInt(b, 10); });
        var bedText = grpKeys.map(function (k) { return groups[k].join(' + '); }).join(' hoặc ');
        if (!bedText) bedText = 'Chưa có cấu hình giường hợp lệ';
        if (bedSumInp) bedSumInp.value = bedText;

        var adultsRaw = adultsInp ? adultsInp.value.trim() : '';
        var adults = adultsRaw !== '' ? (parseInt(adultsRaw, 10) || 0) : null;
        var childPolicy = cpSel ? cpSel.value : 'unverified';
        var children = (childPolicy === 'verified') ? (parseInt(cpInp ? cpInp.value : '0', 10) || 0) : (childPolicy === 'not_allowed' ? 0 : null);
        var totCapRaw = totCapInp ? totCapInp.value.trim() : '';
        var totCap = totCapRaw !== '' ? (parseInt(totCapRaw, 10) || 0) : null;
        var area = areaInp ? areaInp.value : '28';
        var rName = (nameInp && nameInp.value.trim()) ? nameInp.value.trim() : 'Tên hạng phòng';
        var rCat = (catSel && catSel.value) ? catSel.value : 'Chưa chọn hạng chuẩn';

        var guestStr = '';
        if (adults !== null && adults > 0) {
            guestStr = 'Tối đa ' + adults + ' người lớn';
            if (children !== null && children > 0) guestStr += ', ' + children + ' trẻ em';
            else if (children === 0) guestStr += ' (không nhận trẻ em)';
            else guestStr += ' (TE chưa xác minh)';
            if (totCap !== null && totCap > 0) guestStr += ' · Tổng tối đa ' + totCap + ' khách';
        } else if (totCap !== null && totCap > 0) {
            guestStr = 'Tối đa ' + totCap + ' khách (chưa tách giới hạn người lớn)';
        } else {
            guestStr = 'Chưa công bố sức chứa';
        }

        var pTitle = document.getElementById('lpPreviewTitle');
        var pCat = document.getElementById('lpPreviewCatBadge');
        var pSum = document.getElementById('lpPreviewSummary');
        var pSub = document.getElementById('lpPreviewSub');
        var pWarn = document.getElementById('lpLivePreviewWarn');

        if (pTitle) pTitle.textContent = rName;
        if (pCat) pCat.textContent = rCat;
        if (pSum) pSum.textContent = bedText + ' · ' + guestStr + ' · ' + area + ' m²';

        var subParts = [];
        if (extraSel && extraSel.value === '1') {
            var fee = extraFeeInp && extraFeeInp.value !== '' ? Number(extraFeeInp.value).toLocaleString('vi-VN') + '₫/đêm' : 'theo chính sách KS';
            subParts.push('Hỗ trợ giường phụ (' + fee + ')');
        }
        if (childAgeInp && childAgeInp.value.trim()) {
            subParts.push('Tuổi TE: ' + childAgeInp.value.trim());
        }
        if (pSub) pSub.textContent = subParts.join(' · ');

        var maxBedCap = 0;
        grpKeys.forEach(function (k) { if (groupCaps[k] > maxBedCap) maxBedCap = groupCaps[k]; });
        var extraAllowance = (extraSel && extraSel.value === '1') ? 1 : 0;

        var warns = [];
        var isHardErr = false;
        if (invalidQty || totalBedsCount <= 0) {
            warns.push('Phải có ít nhất 1 giường với số lượng nguyên dương (> 0).');
            isHardErr = true;
        }
        if (adults !== null && totCap !== null && totCap < adults) {
            warns.push('Lỗi sức chứa: Tổng sức chứa tối đa (' + totCap + ') nhỏ hơn số người lớn tối đa (' + adults + '). Máy chủ sẽ từ chối lưu.');
            isHardErr = true;
        }
        if (adults !== null && maxBedCap > 0 && adults > (maxBedCap + extraAllowance)) {
            warns.push('Cảnh báo lệch cấu hình giường: ' + adults + ' người lớn vượt quá sức chứa tiêu chuẩn của cấu hình giường hiện tại (' + maxBedCap + ' chỗ nằm' + (extraAllowance ? ' + 1 giường phụ' : '') + '). Vui lòng kiểm tra lại số giường hoặc sức chứa!');
        }

        if (pWarn) {
            if (warns.length > 0) {
                pWarn.style.display = 'block';
                pWarn.style.background = isHardErr ? '#FEF2F2' : '#FFFBEB';
                pWarn.style.border = '1px solid ' + (isHardErr ? '#FECACA' : '#FDE68A');
                pWarn.style.color = isHardErr ? '#B91C1C' : '#92400E';
                pWarn.textContent = warns.join(' ');
            } else {
                pWarn.style.display = 'none';
            }
        }
    }

    function createBedRowElement() {
        var idx = bedRowSeq++;
        var div = document.createElement('div');
        div.className = 'lp-bed-row';

        var optsHtml = bedTypeCatalog.map(function (b) {
            return '<option value="' + b.id + '" data-cap="' + b.cap + '" data-code="' + (b.code || '').replace(/"/g, '&quot;') + '" data-label="' + b.label.replace(/"/g, '&quot;') + '">' + b.label + ' (' + b.cap + ' khách)</option>';
        }).join('');

        div.innerHTML =
            '<div><label class="ha-label" for="bedGrp_' + idx + '" style="font-size:11px">Nhóm cấu hình</label>' +
            '<select id="bedGrp_' + idx + '" name="bed_group[]" class="ha-select lp-bed-grp" style="font-size:12.2px;padding:6px 8px">' +
            '<option value="1">Nhóm 1 (Chính)</option><option value="2">Nhóm 2 (Hoặc)</option><option value="3">Nhóm 3 (Hoặc)</option></select></div>' +
            '<div><label class="ha-label" for="bedType_' + idx + '" style="font-size:11px">Loại giường (7 chuẩn)</label>' +
            '<select id="bedType_' + idx + '" name="bed_type_id[]" class="ha-select lp-bed-type" style="font-size:12.2px;padding:6px 8px" required>' + optsHtml + '</select></div>' +
            '<div><label class="ha-label" for="bedQty_' + idx + '" style="font-size:11px">Số lượng</label>' +
            '<input id="bedQty_' + idx + '" type="number" name="bed_qty[]" class="ha-input lp-bed-qty" min="1" max="20" required value="1" style="font-size:12.2px;padding:6px 8px"></div>' +
            '<div><label class="ha-label" for="bedZone_' + idx + '" style="font-size:11px">Khu vực / Phòng ngủ</label>' +
            '<input id="bedZone_' + idx + '" type="text" name="bed_zone[]" class="ha-input lp-bed-zone" maxlength="80" placeholder="VD: Phòng ngủ 2" style="font-size:12.2px;padding:6px 8px"></div>' +
            '<button type="button" class="ha-btn ha-btn--sm ha-btn--soft-danger lp-remove-bed-btn" aria-label="Xóa dòng giường này" title="Xóa dòng giường" style="padding:7px 0;justify-content:center"><i class="fa-solid fa-trash-can"></i></button>';
        return div;
    }

    if (addBedBtn && bedContainer) {
        addBedBtn.addEventListener('click', function () {
            bedContainer.appendChild(createBedRowElement());
            updateRoomLivePreview();
        });
        bedContainer.addEventListener('click', function (ev) {
            var rmBtn = ev.target.closest('.lp-remove-bed-btn');
            if (!rmBtn) return;
            var allRows = bedContainer.querySelectorAll('.lp-bed-row');
            if (allRows.length <= 1) return;
            var rowEl = rmBtn.closest('.lp-bed-row');
            if (rowEl) rowEl.remove();
            updateRoomLivePreview();
        });
        bedContainer.addEventListener('input', updateRoomLivePreview);
        bedContainer.addEventListener('change', updateRoomLivePreview);
    }

    if (cpSel && cpInp) {
        cpSel.addEventListener('change', function () {
            cpInp.disabled = (cpSel.value !== 'verified');
            if (cpInp.disabled) cpInp.value = '';
            updateRoomLivePreview();
        });
    }
    function getEditorSelectedBedCodes() {
        var codes = [];
        var totalSingle = 0;
        var rows = bedContainer ? bedContainer.querySelectorAll('.lp-bed-row') : [];
        rows.forEach(function (row) {
            var typSel = row.querySelector('.lp-bed-type');
            var qtyInp = row.querySelector('.lp-bed-qty');
            var opt = typSel && typSel.options[typSel.selectedIndex] ? typSel.options[typSel.selectedIndex] : null;
            var code = opt ? (opt.getAttribute('data-code') || '').toUpperCase() : '';
            var qty = parseInt(qtyInp ? qtyInp.value : '1', 10) || 1;
            if (code && codes.indexOf(code) === -1) codes.push(code);
            if (code === 'SINGLE') totalSingle += qty;
        });
        return { codes: codes, totalSingle: totalSingle };
    }

    function renderRoomLibraryPreview(selEl, boxId, imgId, titleId, metaId, noticeId, roomBedCodes, roomBedSummary) {
        var box = document.getElementById(boxId);
        if (!selEl || !box) return;
        var opt = selEl.options[selEl.selectedIndex];
        if (!opt || !selEl.value) {
            box.style.display = 'none';
            return;
        }
        var url = opt.getAttribute('data-url') || '';
        var grpKey = opt.getAttribute('data-group') || '';
        var grpLbl = opt.getAttribute('data-group-label') || '';
        var bedHint = opt.getAttribute('data-bed-hint') || '';
        var expectedRaw = opt.getAttribute('data-bed-codes') || '';
        var expected = expectedRaw ? expectedRaw.split(',').filter(Boolean) : [];
        var lic = opt.getAttribute('data-license') || '';
        var author = opt.getAttribute('data-author') || '';
        var dims = opt.getAttribute('data-dims') || '';

        var imgEl = document.getElementById(imgId);
        var titleEl = document.getElementById(titleId);
        var metaEl = document.getElementById(metaId);
        var noticeEl = document.getElementById(noticeId);

        if (imgEl && url) imgEl.src = url;
        if (titleEl) titleEl.textContent = opt.textContent.trim();
        if (metaEl) {
            metaEl.textContent = 'Ảnh chụp thật minh họa loại phòng (thư viện dùng chung · chưa xác thực thương mại) · ' + dims + 'px · ' + lic + (author ? (' · Tác giả: ' + author) : '');
        }
        if (noticeEl) {
            var isMatch = true;
            var msg = '';
            if (grpKey === 'bathroom_standard') {
                isMatch = false;
                msg = 'Lưu ý tương thích: ' + bedHint;
            } else if (expected.indexOf('*') !== -1 || !roomBedCodes || roomBedCodes.length === 0) {
                isMatch = true;
                msg = 'Gợi ý tương thích giường: ' + bedHint + (roomBedSummary ? (' (Phòng hiện tại: ' + roomBedSummary + ')') : '') + '.';
            } else {
                var overlap = roomBedCodes.some(function (c) { return expected.indexOf(c) !== -1; });
                isMatch = overlap;
                msg = overlap
                    ? ('Khớp cấu hình giường: ảnh nhóm "' + grpLbl + '" tương thích với "' + (roomBedSummary || roomBedCodes.join(', ')) + '".')
                    : ('Cảnh báo lệch giường: ảnh nhóm "' + grpLbl + '" (' + bedHint + ') có thể chưa khớp với cấu hình phòng hiện tại ("' + (roomBedSummary || roomBedCodes.join(', ')) + '"). Hãy chọn đúng nhóm giường!');
            }
            noticeEl.textContent = msg;
            noticeEl.style.background = isMatch ? '#F0FDF4' : '#FFFBEB';
            noticeEl.style.border = '1px solid ' + (isMatch ? '#BBF7D0' : '#FDE68A');
            noticeEl.style.color = isMatch ? '#166534' : '#92400E';
        }
        box.style.display = 'flex';
    }

    function updateModalRoomLibPreview() {
        if (!roomLibSel) return;
        var st = getEditorSelectedBedCodes();
        var sum = bedSumInp ? bedSumInp.value : '';
        renderRoomLibraryPreview(roomLibSel, 'lpModRoomLibPreview', 'lpModRoomLibPreviewImg', 'lpModRoomLibPreviewTitle', 'lpModRoomLibPreviewMeta', 'lpModRoomLibBedNotice', st.codes, sum);
    }

    if (roomLibSel && imgModeInp) {
        roomLibSel.addEventListener('change', function () {
            imgModeInp.value = roomLibSel.value ? 'room_library' : 'default_system';
            updateModalRoomLibPreview();
        });
    }
    if (bedContainer) {
        bedContainer.addEventListener('change', updateModalRoomLibPreview);
        bedContainer.addEventListener('input', updateModalRoomLibPreview);
    }

    var imgLibSel = document.getElementById('haRoomLibSelect');
    if (imgLibSel) {
        var rmCodes = (imgLibSel.getAttribute('data-room-bed-codes') || '').split(',').filter(Boolean);
        var rmSum = imgLibSel.getAttribute('data-room-bed-summary') || '';
        imgLibSel.addEventListener('change', function () {
            renderRoomLibraryPreview(imgLibSel, 'haRoomLibPreview', 'haRoomLibPreviewImg', 'haRoomLibPreviewTitle', 'haRoomLibPreviewMeta', 'haRoomLibBedNotice', rmCodes, rmSum);
        });
    }
    [adultsInp, cpInp, totCapInp, nameInp, catSel, areaInp, extraSel, extraFeeInp, childAgeInp].forEach(function (el) {
        if (!el) return;
        el.addEventListener('input', updateRoomLivePreview);
        el.addEventListener('change', updateRoomLivePreview);
    });
    updateRoomLivePreview();

    var upInp = document.getElementById('haRoomUploadInput');
    if (upInp) {
        upInp.addEventListener('change', function () {
            var b = document.getElementById('roomUploadPreview');
            var im = document.getElementById('roomUploadPreviewImg');
            var m = document.getElementById('roomUploadPreviewMeta');
            if (!upInp.files || !upInp.files[0]) { if (b) b.style.display = 'none'; return; }
            var f = upInp.files[0], r = new FileReader();
            r.onload = function (ev) {
                if (im) im.src = ev.target.result;
                if (m) m.textContent = f.name + ' (' + Math.round(f.size / 1024) + ' KB)';
                if (b) b.style.display = 'flex';
            };
            r.readAsDataURL(f);
        });
    }
});
</script>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
