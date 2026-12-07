<?php
/**
 * admin/khach-san/index.php
 * Quản lý Khách sạn & Danh mục Loại phòng (KHACHSAN, LOAI_PHONG)
 * dành cho Quản trị viên (admin) và Chủ khách sạn / Đối tác (hotel_admin).
 * [BC159] Upgraded Admin Tổng non-Hotel-Admin view to Admin v2 (Nhóm 9 Hình 5.27: 207-Hotel Directory + Detail Workspace).
 * Hotel Admin view (admin/includes/ha-views/khach-san.php) preserved 100% untouched.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/deposit-policy-functions.php';
require_once __DIR__ . '/../../includes/data-scope-functions.php';
require_once __DIR__ . '/../../includes/capacity-fit-functions.php';

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$manageableHotels = getManageableHotelsForPartner($db, $userId, $userRole);
$hotelsById = [];
foreach ($manageableHotels as $h) {
    $hotelsById[(int)$h['Ma_Khach_San']] = $h;
}

$actionSuccess = '';
$actionError   = '';

$activeScopeHotelId = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
$requestedHotelId = is_scalar($_REQUEST['ma_khach_san'] ?? null) ? (int)$_REQUEST['ma_khach_san'] : 0;
if ($requestedHotelId === 0 && isset($_GET['hotel_id']) && is_scalar($_GET['hotel_id'])) {
    $requestedHotelId = (int)$_GET['hotel_id'];
}
if (isset($_GET['switch_hotel_id']) && is_scalar($_GET['switch_hotel_id']) && (int)$_GET['switch_hotel_id'] > 0) {
    $requestedHotelId = (int)$_GET['switch_hotel_id'];
}

if ($userRole === 'hotel_admin') {
    $defaultHotelId = ($activeScopeHotelId > 0 && isset($hotelsById[$activeScopeHotelId]))
        ? $activeScopeHotelId
        : (!empty($manageableHotels) ? (int)$manageableHotels[0]['Ma_Khach_San'] : 0);
    $selectedHotelId = $requestedHotelId > 0 ? $requestedHotelId : $defaultHotelId;
} else {
    // Admin Tổng: default 0 -> 207-Hotel Master Directory (Hình 5.27); ?ma_khach_san=ID -> Hotel Detail & Rooms Workspace
    $selectedHotelId = $requestedHotelId > 0 ? $requestedHotelId : 0;
}

if ($requestedHotelId > 0 && !isset($hotelsById[$requestedHotelId]) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    renderBookingOne403Page('Bạn không có quyền truy cập khách sạn #' . $requestedHotelId . ' (chỉ được quản lý các khách sạn thuộc quyền đối tác được phân công).', BASE_URL . 'admin/khach-san/', 'Quay về Khách sạn được phân công');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        $res    = ['success' => false, 'http_status' => 400, 'message' => 'Thao tác không hợp lệ.'];

        if ($action === 'update_hotel') {
            $res = updateManagedHotelInfo($db, $userId, $userRole, $_POST);
        } elseif ($action === 'restore_hidden_hotel') {
            $res = restoreHiddenHotelToCatalog($db, $userId, $userRole, (int)($_POST['ma_khach_san'] ?? 0));
        } elseif ($action === 'batch_moderate_hotel_rooms') {
            $res = batchModerateRoomTypesByHotel(
                $db,
                $userId,
                $userRole,
                (int)($_POST['batch_hotel_id'] ?? 0),
                (array)($_POST['room_ids'] ?? []),
                trim((string)($_POST['decision'] ?? '')),
                !empty($_POST['confirm_specs']) ? 1 : 0,
                !empty($_POST['confirm_image_rights']) ? 1 : 0,
                !empty($_POST['auto_restore_public']),
                trim((string)($_POST['moderation_note'] ?? '')),
                trim((string)($_POST['image_mode'] ?? 'default_bookingone'))
            );
        } elseif ($action === 'save_room_type') {
            $res = saveManagedRoomType($db, $userId, $userRole, $_POST);
        } elseif ($action === 'moderate_room_type') {
            $res = moderateManagedRoomType(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                (int)($_POST['ma_loai_phong'] ?? 0),
                trim((string)($_POST['decision'] ?? '')),
                trim((string)($_POST['moderation_note'] ?? ''))
            );
        } elseif ($action === 'toggle_room_status') {
            $res = toggleManagedRoomTypeStatus(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                (int)($_POST['ma_loai_phong'] ?? 0),
                trim((string)($_POST['new_status'] ?? ''))
            );
        } elseif ($action === 'delete_room_type') {
            $res = deleteManagedRoomTypeSafe(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                (int)($_POST['ma_loai_phong'] ?? 0)
            );
        } elseif ($action === 'save_partner_contract') {
            $res = savePartnerContractForHotel($db, $userId, $userRole, $_POST);
        } elseif ($action === 'save_deposit_policy') {
            $res = saveHotelDepositPolicy($db, $userId, $userRole, $_POST);
        } elseif ($action === 'upload_partner_doc') {
            $docFile = $_FILES['partner_doc_file'] ?? [];
            $res = storePartnerVerificationDocument(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                trim((string)($_POST['loai_tai_lieu'] ?? 'hop_dong_hop_tac')),
                $docFile,
                false
            );
        } elseif ($action === 'review_partner_doc') {
            $res = reviewPartnerVerificationDocument(
                $db,
                $userId,
                $userRole,
                (int)($_POST['document_id'] ?? 0),
                trim((string)($_POST['decision'] ?? '')),
                trim((string)($_POST['review_note'] ?? ''))
            );
        } elseif ($action === 'upload_hotel_image') {
            $res = uploadManagedHotelImage(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                $_FILES['hotel_image_file'] ?? [],
                !empty($_POST['la_anh_chinh'])
            );
        } elseif ($action === 'set_primary_hotel_image') {
            $res = setManagedHotelPrimaryImage(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                (int)($_POST['ma_anh'] ?? 0)
            );
        } elseif ($action === 'delete_hotel_image') {
            $res = deleteManagedHotelImage(
                $db,
                $userId,
                $userRole,
                (int)($_POST['ma_khach_san'] ?? 0),
                (int)($_POST['ma_anh'] ?? 0)
            );
        } elseif ($action === 'save_hotel_amenities_policy') {
            $targetHid = (int)($_POST['ma_khach_san'] ?? 0);
            $perm = userCanManageHotel($db, $userId, $userRole, $targetHid);
            if (empty($perm['allowed'])) {
                $res = [
                    'success'     => false,
                    'http_status' => (int)($perm['http_status'] ?? 403),
                    'message'     => (string)($perm['message'] ?? 'Bạn không có quyền cập nhật tiện nghi và nội quy của khách sạn này.'),
                ];
            } else {
                $rawCheckin  = trim((string)($_POST['gio_nhan_phong'] ?? '14:00'));
                $rawCheckout = trim((string)($_POST['gio_tra_phong'] ?? '12:00'));
                $parseStayTime = static function (string $val, string $fallback): ?string {
                    if ($val === '') {
                        return $fallback;
                    }
                    if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $val, $m)) {
                        return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
                    }
                    return null;
                };
                $gioNhanPhong = $parseStayTime($rawCheckin, '14:00:00');
                $gioTraPhong  = $parseStayTime($rawCheckout, '12:00:00');

                if ($gioNhanPhong === null || $gioTraPhong === null) {
                    $res = [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => 'Giờ nhận phòng hoặc giờ trả phòng không hợp lệ (định dạng HH:MM, từ 00:00 đến 23:59).',
                    ];
                } else {
                    $csTreEm    = trim((string)($_POST['chinh_sach_tre_em'] ?? ''));
                    $csThuCung  = trim((string)($_POST['chinh_sach_thu_cung'] ?? ''));
                    $csHutThuoc = trim((string)($_POST['chinh_sach_hut_thuoc'] ?? ''));
                    $qdKhac     = trim((string)($_POST['quy_dinh_khac'] ?? ''));

                    $csTreEm    = $csTreEm !== '' ? mb_substr($csTreEm, 0, 1000, 'UTF-8') : null;
                    $csThuCung  = $csThuCung !== '' ? mb_substr($csThuCung, 0, 1000, 'UTF-8') : null;
                    $csHutThuoc = $csHutThuoc !== '' ? mb_substr($csHutThuoc, 0, 1000, 'UTF-8') : null;
                    $qdKhac     = $qdKhac !== '' ? mb_substr($qdKhac, 0, 2000, 'UTF-8') : null;

                    $rawAmenityIds = is_array($_POST['tien_nghi_ids'] ?? null) ? $_POST['tien_nghi_ids'] : [];
                    $reqAmenityIds = array_values(array_unique(array_filter(
                        array_map(static fn($v): int => is_scalar($v) ? (int)$v : 0, $rawAmenityIds),
                        static fn(int $v): bool => $v > 0
                    )));

                    $validActiveIds = array_map(
                        'intval',
                        $db->query("SELECT Ma_Tien_Nghi FROM TIENNGHI WHERE Trang_Thai = 'active'")->fetchAll(PDO::FETCH_COLUMN)
                    );
                    $validActiveSet = array_flip($validActiveIds);
                    $cleanAmenityIds = array_values(array_filter(
                        $reqAmenityIds,
                        static fn(int $tid): bool => isset($validActiveSet[$tid])
                    ));

                    $startedTx = false;
                    try {
                        if (!$db->inTransaction()) {
                            $db->beginTransaction();
                            $startedTx = true;
                        }

                        // 1. Sync KHACHSAN_TIENNGHI atomically inside transaction
                        $db->prepare('DELETE FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :hid')
                           ->execute([':hid' => $targetHid]);
                        if (!empty($cleanAmenityIds)) {
                            $insTn = $db->prepare('INSERT INTO KHACHSAN_TIENNGHI (Ma_Khach_San, Ma_Tien_Nghi) VALUES (:hid, :tid)');
                            foreach ($cleanAmenityIds as $tid) {
                                $insTn->execute([':hid' => $targetHid, ':tid' => $tid]);
                            }
                        }

                        // 2. Upsert CHINHSACH_KHACHSAN stay policy columns ONLY (preserving deposit/cancel verification untouched)
                        $stCs = $db->prepare('SELECT Ma_Chinh_Sach FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1 FOR UPDATE');
                        $stCs->execute([':hid' => $targetHid]);
                        $csId = (int)$stCs->fetchColumn();
                        if ($csId > 0) {
                            $db->prepare("
                                UPDATE CHINHSACH_KHACHSAN
                                SET Gio_Nhan_Phong = :gnp,
                                    Gio_Tra_Phong = :gtp,
                                    Chinh_Sach_Tre_Em = :tre_em,
                                    Chinh_Sach_Thu_Cung = :thu_cung,
                                    Chinh_Sach_Hut_Thuoc = :hut_thuoc,
                                    Quy_Dinh_Khac = :qd_khac
                                WHERE Ma_Chinh_Sach = :csid
                            ")->execute([
                                ':gnp'       => $gioNhanPhong,
                                ':gtp'       => $gioTraPhong,
                                ':tre_em'    => $csTreEm,
                                ':thu_cung'  => $csThuCung,
                                ':hut_thuoc' => $csHutThuoc,
                                ':qd_khac'   => $qdKhac,
                                ':csid'      => $csId,
                            ]);
                        } else {
                            $db->prepare("
                                INSERT INTO CHINHSACH_KHACHSAN (
                                    Ma_Khach_San, Gio_Nhan_Phong, Gio_Tra_Phong,
                                    Chinh_Sach_Tre_Em, Chinh_Sach_Thu_Cung, Chinh_Sach_Hut_Thuoc, Quy_Dinh_Khac
                                ) VALUES (
                                    :hid, :gnp, :gtp,
                                    :tre_em, :thu_cung, :hut_thuoc, :qd_khac
                                )
                            ")->execute([
                                ':hid'       => $targetHid,
                                ':gnp'       => $gioNhanPhong,
                                ':gtp'       => $gioTraPhong,
                                ':tre_em'    => $csTreEm,
                                ':thu_cung'  => $csThuCung,
                                ':hut_thuoc' => $csHutThuoc,
                                ':qd_khac'   => $qdKhac,
                            ]);
                        }

                        $db->prepare('UPDATE KHACHSAN SET Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San = :hid')
                           ->execute([':hid' => $targetHid]);

                        if ($startedTx) {
                            $db->commit();
                        }
                        if (function_exists('boInvalidateAiCache')) {
                            boInvalidateAiCache('catalog');
                        }

                        if (function_exists('boLogSecurityAudit')) {
                            boLogSecurityAudit(
                                $db,
                                'hotel_amenities_policy_updated',
                                'info',
                                $userId,
                                $userRole,
                                "KS #{$targetHid}: đồng bộ " . count($cleanAmenityIds) . " tiện nghi & giờ nhận/trả " . substr($gioNhanPhong, 0, 5) . "/" . substr($gioTraPhong, 0, 5)
                            );
                        }

                        $res = [
                            'success'     => true,
                            'http_status' => 200,
                            'message'     => 'Đã lưu ' . count($cleanAmenityIds) . ' tiện nghi và cập nhật nội quy lưu trú (nhận phòng ' . substr($gioNhanPhong, 0, 5) . ' · trả phòng ' . substr($gioTraPhong, 0, 5) . ') cho khách sạn #' . $targetHid . '.',
                        ];
                    } catch (Throwable $e) {
                        if ($startedTx && $db->inTransaction()) {
                            $db->rollBack();
                        }
                        error_log('[BookingOne][WR-HA-009] save_hotel_amenities_policy failed: ' . $e->getMessage());
                        $res = [
                            'success'     => false,
                            'http_status' => 500,
                            'message'     => 'Lỗi hệ thống khi lưu tiện nghi và nội quy lưu trú. Vui lòng thử lại.',
                        ];
                    }
                }
            }
        } elseif ($action === 'save_date_change_policy') {
            // [BC174 / WR-POST-006] Cấu hình chế độ đổi ngày lưu trú (require_approval vs instant) & hạn xử lý (giờ)
            $targetHid = (int)($_POST['ma_khach_san'] ?? 0);
            $perm = userCanManageHotel($db, $userId, $userRole, $targetHid);
            if (empty($perm['allowed'])) {
                $res = [
                    'success'     => false,
                    'http_status' => (int)($perm['http_status'] ?? 403),
                    'message'     => (string)($perm['message'] ?? 'Bạn không có quyền cập nhật chính sách đổi ngày của khách sạn này.'),
                ];
            } else {
                $modeReq  = trim((string)($_POST['che_do_doi_ngay'] ?? 'require_approval'));
                $hoursRaw = trim((string)($_POST['han_xu_ly_doi_ngay_gio'] ?? '24'));
                if (!in_array($modeReq, ['require_approval', 'instant'], true)) {
                    $res = [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => 'Chế độ đổi ngày lưu trú không hợp lệ (chỉ chấp nhận require_approval hoặc instant).',
                    ];
                } elseif (!preg_match('/^\d+$/', $hoursRaw) || (int)$hoursRaw < 1 || (int)$hoursRaw > 168) {
                    $res = [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => 'Hạn xử lý yêu cầu đổi ngày phải là số nguyên từ 1 đến 168 giờ.',
                    ];
                } else {
                    $hoursVal = (int)$hoursRaw;
                    $startedTx = false;
                    try {
                        if (!$db->inTransaction()) {
                            $db->beginTransaction();
                            $startedTx = true;
                        }
                        $stCs = $db->prepare('SELECT Ma_Chinh_Sach FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1 FOR UPDATE');
                        $stCs->execute([':hid' => $targetHid]);
                        $csId = (int)$stCs->fetchColumn();
                        if ($csId > 0) {
                            $db->prepare('
                                UPDATE CHINHSACH_KHACHSAN
                                SET Che_Do_Doi_Ngay = :mode,
                                    Han_Xu_Ly_Doi_Ngay_Gio = :hrs
                                WHERE Ma_Chinh_Sach = :csid
                            ')->execute([
                                ':mode' => $modeReq,
                                ':hrs'  => $hoursVal,
                                ':csid' => $csId,
                            ]);
                        } else {
                            $db->prepare("
                                INSERT INTO CHINHSACH_KHACHSAN (
                                    Ma_Khach_San, Gio_Nhan_Phong, Gio_Tra_Phong,
                                    Loai_Chinh_Sach_Thanh_Toan, Trang_Thai_Xac_Minh_Chinh_Sach,
                                    Che_Do_Doi_Ngay, Han_Xu_Ly_Doi_Ngay_Gio
                                ) VALUES (
                                    :hid, '14:00:00', '12:00:00',
                                    'unverified', 'chua_xac_minh',
                                    :mode, :hrs
                                )
                            ")->execute([
                                ':hid'  => $targetHid,
                                ':mode' => $modeReq,
                                ':hrs'  => $hoursVal,
                            ]);
                        }
                        $db->prepare('UPDATE KHACHSAN SET Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San = :hid')
                           ->execute([':hid' => $targetHid]);
                        if ($startedTx) {
                            $db->commit();
                        }
                        if (function_exists('boLogSecurityAudit')) {
                            boLogSecurityAudit(
                                $db,
                                'hotel_date_change_policy_updated',
                                'info',
                                $userId,
                                $userRole,
                                "KS #{$targetHid}: Che_Do_Doi_Ngay={$modeReq}, Han_Xu_Ly_Doi_Ngay_Gio={$hoursVal}h"
                            );
                        }
                        $modeLabel = ($modeReq === 'instant')
                            ? 'Đổi ngày tức thì (instant)'
                            : "Cần khách sạn xét duyệt (require_approval · hạn xử lý {$hoursVal} giờ)";
                        $res = [
                            'success'     => true,
                            'http_status' => 200,
                            'message'     => "Đã cập nhật chính sách đổi ngày lưu trú cho khách sạn #{$targetHid}: {$modeLabel}.",
                        ];
                    } catch (Throwable $dcErr) {
                        if ($startedTx && $db->inTransaction()) {
                            $db->rollBack();
                        }
                        error_log('[BookingOne][BC174] save_date_change_policy failed: ' . $dcErr->getMessage());
                        $res = [
                            'success'     => false,
                            'http_status' => 500,
                            'message'     => 'Lỗi hệ thống khi lưu chính sách đổi ngày lưu trú.',
                        ];
                    }
                }
            }
        } elseif ($action === 'save_hotel_manager_pin') {
            // [BC173 / WR-HA-002] Cấu hình PIN quản lý khách sạn (4–8 chữ số, mặc định tắt)
            $targetHid  = (int)($_POST['ma_khach_san'] ?? 0);
            $perm       = userCanManageHotel($db, $userId, $userRole, $targetHid);
            if (empty($perm['allowed'])) {
                $res = [
                    'success'     => false,
                    'http_status' => (int)($perm['http_status'] ?? 403),
                    'message'     => (string)($perm['message'] ?? 'Bạn không có quyền cấu hình PIN quản lý cho khách sạn này.'),
                ];
            } else {
                $requirePin  = !empty($_POST['yeu_cau_pin_quan_ly']);
                $newPin      = trim((string)($_POST['ma_pin_quan_ly'] ?? ''));
                $confirmPin  = trim((string)($_POST['ma_pin_quan_ly_confirm'] ?? ''));
                $curPassword = (string)($_POST['current_password'] ?? '');

                $stUserPw = $db->prepare('SELECT Mat_Khau_Hash FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
                $stUserPw->execute([':uid' => $userId]);
                $storedHash = (string)($stUserPw->fetchColumn() ?: '');

                $stPinCur = $db->prepare('SELECT Ma_PIN_Quan_Ly_Hash, Yeu_Cau_PIN_Quan_Ly FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
                $stPinCur->execute([':hid' => $targetHid]);
                $curPinRow = $stPinCur->fetch(PDO::FETCH_ASSOC) ?: [];
                $hasExistingPin = trim((string)($curPinRow['Ma_PIN_Quan_Ly_Hash'] ?? '')) !== '';

                if ($curPassword === '' || $storedHash === '' || !password_verify($curPassword, $storedHash)) {
                    $res = [
                        'success'     => false,
                        'http_status' => 403,
                        'message'     => 'Mật khẩu tài khoản hiện tại không chính xác. Vui lòng xác nhận đúng mật khẩu để thay đổi cấu hình PIN.',
                    ];
                } elseif ($newPin !== '' && !preg_match('/^\d{4,8}$/', $newPin)) {
                    $res = [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => 'Mã PIN quản lý phải gồm từ 4 đến 8 chữ số (0–9).',
                    ];
                } elseif ($newPin !== '' && !hash_equals($newPin, $confirmPin)) {
                    $res = [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => 'Xác nhận mã PIN mới không khớp.',
                    ];
                } elseif ($requirePin && $newPin === '' && !$hasExistingPin) {
                    $res = [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => 'Khách sạn chưa có mã PIN. Vui lòng nhập mã PIN 4–8 chữ số khi bật yêu cầu xác thực PIN.',
                    ];
                } else {
                    if (function_exists('boSetHotelManagerPin')) {
                        $pinRes = boSetHotelManagerPin($db, $targetHid, $newPin, $requirePin, $userId, $userRole);
                        $isOk   = !empty($pinRes['success']) || !empty($pinRes['ok']);
                        $res = [
                            'success'     => $isOk,
                            'http_status' => $isOk ? 200 : (int)($pinRes['http_status'] ?? 400),
                            'message'     => (string)($pinRes['message'] ?? ($isOk ? 'Đã cập nhật PIN quản lý khách sạn #' . $targetHid . '.' : 'Không thể cập nhật PIN quản lý.')),
                        ];
                    } else {
                        try {
                            if ($newPin !== '') {
                                $salt = bin2hex(random_bytes(16));
                                $hash = hash_pbkdf2('sha256', $newPin, $salt, 100000, 64);
                                $db->prepare('
                                    UPDATE KHACHSAN
                                    SET Ma_PIN_Quan_Ly_Hash = :h,
                                        Ma_PIN_Quan_Ly_Salt = :s,
                                        Yeu_Cau_PIN_Quan_Ly = :req,
                                        Ngay_Cap_Nhat_PIN   = NOW(),
                                        Ngay_Cap_Nhat       = NOW()
                                    WHERE Ma_Khach_San = :hid
                                ')->execute([
                                    ':h'   => $hash,
                                    ':s'   => $salt,
                                    ':req' => $requirePin ? 1 : 0,
                                    ':hid' => $targetHid,
                                ]);
                            } else {
                                $db->prepare('
                                    UPDATE KHACHSAN
                                    SET Yeu_Cau_PIN_Quan_Ly = :req,
                                        Ngay_Cap_Nhat       = NOW()
                                    WHERE Ma_Khach_San = :hid
                                ')->execute([
                                    ':req' => $requirePin ? 1 : 0,
                                    ':hid' => $targetHid,
                                ]);
                            }
                            if (function_exists('boLogSecurityAudit')) {
                                boLogSecurityAudit(
                                    $db,
                                    'hotel_pin_updated',
                                    'info',
                                    $userId,
                                    $userRole,
                                    "KS #{$targetHid}: Yeu_Cau_PIN_Quan_Ly=" . ($requirePin ? '1' : '0') . ($newPin !== '' ? ' (rotated PIN)' : ' (toggle only)')
                                );
                            }
                            $res = [
                                'success'     => true,
                                'http_status' => 200,
                                'message'     => $requirePin
                                    ? 'Đã bật bảo vệ PIN quản lý' . ($newPin !== '' ? ' và lưu mã PIN mới' : '') . ' cho khách sạn #' . $targetHid . '.'
                                    : 'Đã tắt yêu cầu xác thực PIN quản lý cho khách sạn #' . $targetHid . '.',
                            ];
                        } catch (Throwable $pinErr) {
                            error_log('[WR-HA-002] save_hotel_manager_pin error: ' . $pinErr->getMessage());
                            $res = [
                                'success'     => false,
                                'http_status' => 500,
                                'message'     => 'Lỗi hệ thống khi lưu cấu hình PIN quản lý.',
                            ];
                        }
                    }
                    if (!empty($res['success']) && $requirePin) {
                        if (!isset($_SESSION['ha_pin_verified']) || !is_array($_SESSION['ha_pin_verified'])) {
                            $_SESSION['ha_pin_verified'] = [];
                        }
                        $_SESSION['ha_pin_verified'][$targetHid] = time();
                    }
                }
            }
        } elseif ($action === 'create_hotel_admin' || $action === 'submit_new_hotel_partner') {
            // [BC173 / WR-ADM-003 & WR-HA-003] Admin Tổng thêm mới KS trực tiếp / Hotel Admin đăng ký thêm cơ sở lưu trú (pending)
            $isAdminCreate = ($action === 'create_hotel_admin');
            if ($isAdminCreate && !in_array($userRole, ['admin', 'super_admin'], true)) {
                $res = [
                    'success'     => false,
                    'http_status' => 403,
                    'message'     => 'Chỉ Quản trị viên Tổng mới có quyền tạo mới khách sạn trực tiếp.',
                ];
            } elseif (!$isAdminCreate && !in_array($userRole, ['hotel_admin', 'admin', 'super_admin'], true)) {
                $res = [
                    'success'     => false,
                    'http_status' => 403,
                    'message'     => 'Bạn không có quyền đăng ký thêm cơ sở lưu trú.',
                ];
            } else {
                $tenKs    = trim((string)($_POST['ten_khach_san'] ?? ''));
                $maTinh   = (int)($_POST['ma_tinh_thanh'] ?? 0);
                $diaChi   = trim((string)($_POST['dia_chi'] ?? ''));
                $loaiHinh = trim((string)($_POST['loai_hinh'] ?? 'Khách sạn'));
                if ($loaiHinh === '') {
                    $loaiHinh = 'Khách sạn';
                }
                $soSao    = max(1, min(5, (int)($_POST['so_sao'] ?? 3)));
                $moTaNgan = trim((string)($_POST['mo_ta_ngan'] ?? ''));
                $viDoRaw  = trim((string)($_POST['vi_do'] ?? ''));
                $kinhDoRaw = trim((string)($_POST['kinh_do'] ?? ''));
                $viDoVal  = ($viDoRaw !== '' && is_numeric($viDoRaw) && (float)$viDoRaw >= -90 && (float)$viDoRaw <= 90) ? (string)round((float)$viDoRaw, 7) : null;
                $kinhDoVal = ($kinhDoRaw !== '' && is_numeric($kinhDoRaw) && (float)$kinhDoRaw >= -180 && (float)$kinhDoRaw <= 180) ? (string)round((float)$kinhDoRaw, 7) : null;

                $stTinhChk = $db->prepare("SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Ma_Tinh_Thanh = :tid AND Trang_Thai = 'active' LIMIT 1");
                $stTinhChk->execute([':tid' => $maTinh]);
                $validTinh = (int)$stTinhChk->fetchColumn() > 0;

                $maDoiTacVal = null;
                $partnerInvalid = false;
                if ($isAdminCreate) {
                    $reqDoiTac = (int)($_POST['ma_doi_tac'] ?? 0);
                    if ($reqDoiTac > 0) {
                        $stDtChk = $db->prepare('SELECT Ma_Doi_Tac FROM DOITAC WHERE Ma_Doi_Tac = :did LIMIT 1');
                        $stDtChk->execute([':did' => $reqDoiTac]);
                        if ((int)$stDtChk->fetchColumn() > 0) {
                            $maDoiTacVal = $reqDoiTac;
                        } else {
                            $partnerInvalid = true;
                        }
                    }
                    $reqStatus = trim((string)($_POST['trang_thai'] ?? 'pending'));
                    if (!in_array($reqStatus, ['pending', 'reference', 'inactive', 'active'], true)) {
                        $reqStatus = 'pending';
                    }
                    $sourceTag = 'admin_created';
                } else {
                    // Hotel Admin: ALWAYS pending awaiting Admin approval, linked to partner's DOITAC
                    $stMyDt = $db->prepare('SELECT Ma_Doi_Tac FROM DOITAC WHERE Ma_Nguoi_Dung = :uid ORDER BY Ma_Doi_Tac ASC LIMIT 1');
                    $stMyDt->execute([':uid' => $userId]);
                    $foundDt = (int)$stMyDt->fetchColumn();
                    if ($foundDt > 0) {
                        $maDoiTacVal = $foundDt;
                    } else {
                        foreach ($manageableHotels as $_mhItem) {
                            if (!empty($_mhItem['Ma_Doi_Tac'])) {
                                $maDoiTacVal = (int)$_mhItem['Ma_Doi_Tac'];
                                break;
                            }
                        }
                    }
                    $reqStatus = 'pending';
                    $sourceTag = 'partner_portal_submission';
                }

                if (mb_strlen($tenKs, 'UTF-8') < 3 || mb_strlen($tenKs, 'UTF-8') > 200) {
                    $res = ['success' => false, 'http_status' => 400, 'message' => 'Tên khách sạn phải có từ 3 đến 200 ký tự.'];
                } elseif (!$validTinh) {
                    $res = ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn Tỉnh / Thành phố hợp lệ.'];
                } elseif (mb_strlen($diaChi, 'UTF-8') < 5 || mb_strlen($diaChi, 'UTF-8') > 255) {
                    $res = ['success' => false, 'http_status' => 400, 'message' => 'Địa chỉ khách sạn phải có từ 5 đến 255 ký tự.'];
                } elseif ($partnerInvalid) {
                    $res = ['success' => false, 'http_status' => 400, 'message' => 'Đối tác được chọn không tồn tại trong hệ thống.'];
                } else {
                    $slugBase = mb_strtolower($tenKs, 'UTF-8');
                    $slugBase = str_replace(['đ', 'Đ'], 'd', $slugBase);
                    if (function_exists('iconv')) {
                        $convSlug = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slugBase);
                        if (is_string($convSlug) && $convSlug !== '') {
                            $slugBase = $convSlug;
                        }
                    }
                    $slugBase = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($slugBase)), '-');
                    if ($slugBase === '') {
                        $slugBase = 'khach-san';
                    }
                    $slugBase = substr($slugBase, 0, 180);
                    $finalSlug = $slugBase;
                    $slugIdx = 2;
                    $stSlugChk = $db->prepare('SELECT Ma_Khach_San FROM KHACHSAN WHERE Slug = :sl LIMIT 1');
                    while (true) {
                        $stSlugChk->execute([':sl' => $finalSlug]);
                        if (!$stSlugChk->fetchColumn()) {
                            break;
                        }
                        $finalSlug = $slugBase . '-' . $slugIdx;
                        $slugIdx++;
                        if ($slugIdx > 50) {
                            $finalSlug = $slugBase . '-' . bin2hex(random_bytes(3));
                            break;
                        }
                    }

                    try {
                        $db->beginTransaction();
                        $db->prepare("
                            INSERT INTO KHACHSAN (
                                Ma_Doi_Tac, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi,
                                Mo_Ta_Ngan, Loai_Hinh, So_Sao, Vi_Do, Kinh_Do,
                                Nguon_Du_Lieu, Trang_Thai, Noi_Bat, An_Danh_Muc_Chinh
                            ) VALUES (
                                :dt, :tinh, :ten, :slug, :dc,
                                :mtn, :lh, :sao, :vd, :kd,
                                :src, :st, 0, 0
                            )
                        ")->execute([
                            ':dt'   => $maDoiTacVal,
                            ':tinh' => $maTinh,
                            ':ten'  => $tenKs,
                            ':slug' => $finalSlug,
                            ':dc'   => $diaChi,
                            ':mtn'  => $moTaNgan !== '' ? mb_substr($moTaNgan, 0, 500, 'UTF-8') : null,
                            ':lh'   => mb_substr($loaiHinh, 0, 100, 'UTF-8'),
                            ':sao'  => $soSao,
                            ':vd'   => $viDoVal,
                            ':kd'   => $kinhDoVal,
                            ':src'  => $sourceTag,
                            ':st'   => $reqStatus,
                        ]);
                        $newHotelId = (int)$db->lastInsertId();

                        // Create default CHINHSACH_KHACHSAN
                        $db->prepare("
                            INSERT INTO CHINHSACH_KHACHSAN (
                                Ma_Khach_San, Gio_Nhan_Phong, Gio_Tra_Phong,
                                Loai_Chinh_Sach_Thanh_Toan, Trang_Thai_Xac_Minh_Chinh_Sach
                            ) VALUES (:hid, '14:00:00', '12:00:00', 'unverified', 'chua_xac_minh')
                        ")->execute([':hid' => $newHotelId]);

                        if (!$isAdminCreate) {
                            // Assign creator Hotel Admin so they can manage & complete profile while pending approval
                            $db->prepare('INSERT IGNORE INTO PHANCONG_ADMIN_KHACHSAN (Ma_Nguoi_Dung, Ma_Khach_San) VALUES (:uid, :hid)')
                               ->execute([':uid' => $userId, ':hid' => $newHotelId]);
                        } elseif ($maDoiTacVal !== null && !empty($_POST['assign_partner_owner'])) {
                            $stOwn = $db->prepare("SELECT Ma_Nguoi_Dung FROM DOITAC WHERE Ma_Doi_Tac = :did LIMIT 1");
                            $stOwn->execute([':did' => $maDoiTacVal]);
                            $ownerUid = (int)$stOwn->fetchColumn();
                            if ($ownerUid > 0) {
                                $db->prepare('INSERT IGNORE INTO PHANCONG_ADMIN_KHACHSAN (Ma_Nguoi_Dung, Ma_Khach_San) VALUES (:uid, :hid)')
                                   ->execute([':uid' => $ownerUid, ':hid' => $newHotelId]);
                            }
                        }

                        $db->commit();
                        if (function_exists('boInvalidateAiCache')) {
                            boInvalidateAiCache('all');
                        }

                        if (function_exists('boLogSecurityAudit')) {
                            boLogSecurityAudit(
                                $db,
                                $isAdminCreate ? 'admin_hotel_created' : 'partner_hotel_submitted',
                                'info',
                                $userId,
                                $userRole,
                                "Created KHACHSAN #{$newHotelId} ({$tenKs}) status={$reqStatus}"
                            );
                        }

                        $res = [
                            'success'      => true,
                            'http_status'  => 200,
                            'new_hotel_id' => $newHotelId,
                            'message'      => $isAdminCreate
                                ? ('Đã thêm mới khách sạn #' . $newHotelId . ' (' . $tenKs . ') với trạng thái "' . $reqStatus . '".')
                                : ('Đã gửi đăng ký cơ sở lưu trú mới #' . $newHotelId . ' (' . $tenKs . ') ở trạng thái Chờ kiểm duyệt (pending). Quản trị viên sẽ thẩm định trước khi mở bán công khai.'),
                        ];
                    } catch (Throwable $chErr) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        error_log('[WR-ADM-003/WR-HA-003] create hotel error: ' . $chErr->getMessage());
                        $res = [
                            'success'     => false,
                            'http_status' => 500,
                            'message'     => 'Lỗi hệ thống khi tạo hồ sơ khách sạn mới. Vui lòng thử lại.',
                        ];
                    }
                }
            }
        }

        if (!empty($res['success'])) {
            $actionSuccess = $res['message'];
            $manageableHotels = getManageableHotelsForPartner($db, $userId, $userRole);
            $hotelsById = [];
            foreach ($manageableHotels as $h) {
                $hotelsById[(int)$h['Ma_Khach_San']] = $h;
            }
            if (!empty($res['new_hotel_id']) && isset($hotelsById[(int)$res['new_hotel_id']])) {
                $selectedHotelId = (int)$res['new_hotel_id'];
            }
        } else {
            if ((int)($res['http_status'] ?? 0) === 403) {
                renderBookingOne403Page((string)($res['message'] ?? 'Bạn không có quyền thao tác trên khách sạn này.'), BASE_URL . 'admin/khach-san/', 'Quay về Khách sạn được phân công');
            }
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = $res['message'] ?? 'Không thể xử lý yêu cầu.';
        }
    }
}

$selectedHotel   = ($selectedHotelId > 0) ? ($hotelsById[$selectedHotelId] ?? null) : null;
$roomTypes       = $selectedHotel ? getHotelRoomTypesForAdmin($db, $selectedHotelId) : [];
$hotelImages     = $selectedHotel ? getHotelImagesForAdmin($db, $selectedHotelId) : [];
$hotelCoverMap   = $selectedHotel ? getHotelCoverImageMap($db, [$selectedHotelId]) : [];
$roomModLogs     = $selectedHotel ? getRoomTypeModerationLogs($db, $selectedHotelId, 15) : [];
$readiness       = $selectedHotel ? assessHotelRealBookingReadiness($db, $selectedHotelId) : null;
$sellChecklist   = ($selectedHotel && function_exists('boEvaluateHotelSellabilityChecklist')) ? boEvaluateHotelSellabilityChecklist($db, $selectedHotelId) : null;
$goLivePreview   = $selectedHotel ? previewHotelGoLiveSimulation($db, $selectedHotelId) : null;
$hotelDepPolicy  = $selectedHotel ? getHotelDepositPolicy($db, $selectedHotelId) : null;
$depPolicyLogs   = $selectedHotel ? getHotelDepositPolicyHistory($db, $selectedHotelId, 12) : [];
$proposalCatalog = getOfficialRoomProposalsCatalog();
$hotelProposal   = $proposalCatalog[$selectedHotelId] ?? null;
$isAdminReviewer = in_array($userRole, ['admin', 'super_admin', 'operator'], true);

// [BC172 / WR-HA-009] Danh mục tiện nghi (TIENNGHI) & nội quy lưu trú (CHINHSACH_KHACHSAN) cho khách sạn đang chọn
$allAmenitiesCatalog = [];
$selectedAmenityIds  = [];
$selectedAmenityMap  = [];
$hotelStayPolicyRow  = null;
if ($selectedHotel) {
    try {
        $allAmenitiesCatalog = $db->query("
            SELECT Ma_Tien_Nghi, Ten_Tien_Nghi, Icon, COALESCE(Loai_Tien_Nghi, 'hotel') AS Loai_Tien_Nghi
            FROM   TIENNGHI
            WHERE  Trang_Thai = 'active'
            ORDER  BY FIELD(COALESCE(Loai_Tien_Nghi, 'hotel'), 'hotel', 'room'), Ten_Tien_Nghi ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stCurTn = $db->prepare('SELECT Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :hid');
        $stCurTn->execute([':hid' => $selectedHotelId]);
        $selectedAmenityIds = array_map('intval', $stCurTn->fetchAll(PDO::FETCH_COLUMN));
        $selectedAmenityMap = array_flip($selectedAmenityIds);

        $stStayPol = $db->prepare('SELECT * FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
        $stStayPol->execute([':hid' => $selectedHotelId]);
        $hotelStayPolicyRow = $stStayPol->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('[BookingOne][WR-HA-009] Load amenities/stay policy failed: ' . $e->getMessage());
    }
}

$editRoomId = is_scalar($_GET['edit_room_id'] ?? null) ? (int)$_GET['edit_room_id'] : 0;
$editingRoom = null;
if ($editRoomId > 0) {
    foreach ($roomTypes as $rt) {
        if ((int)$rt['Ma_Loai_Phong'] === $editRoomId) {
            $editingRoom = $rt;
            break;
        }
    }
}

$prefillRoom = null;
if (!$editingRoom) {
    if ($hotelProposal && isset($_GET['proposal_idx']) && is_scalar($_GET['proposal_idx']) && $_GET['proposal_idx'] !== '') {
        $pIdx = (int)$_GET['proposal_idx'];
        if (isset($hotelProposal['rooms'][$pIdx])) {
            $prItem = $hotelProposal['rooms'][$pIdx];
            $prefillRoom = [
                'Ten_Loai_Phong'      => $prItem['name'],
                'Dien_Tich_M2'        => $prItem['area_m2'],
                'Loai_Giuong'         => $prItem['beds'],
                'So_Nguoi_Lon_Toi_Da' => $prItem['max_adults'],
                'So_Tre_Em_Toi_Da'    => $prItem['max_children'],
                'So_Luong_Phong'      => null,
                'Nguon_Du_Lieu'       => $hotelProposal['source_url'],
            ];
        }
    } elseif (!empty($_GET['prefill_name']) && is_string($_GET['prefill_name'])) {
        $prefillRoom = [
            'Ten_Loai_Phong'      => trim((string)$_GET['prefill_name']),
            'Dien_Tich_M2'        => (float)($_GET['prefill_area'] ?? 32),
            'Loai_Giuong'         => trim((string)($_GET['prefill_beds'] ?? '1 giường King')),
            'So_Nguoi_Lon_Toi_Da' => (isset($_GET['prefill_adults']) && $_GET['prefill_adults'] !== '') ? max(1, (int)$_GET['prefill_adults']) : null,
            'So_Tre_Em_Toi_Da'    => (isset($_GET['prefill_children']) && $_GET['prefill_children'] !== '') ? max(0, (int)$_GET['prefill_children']) : null,
            'Tong_Suc_Chua_Toi_Da'=> (isset($_GET['prefill_total']) && $_GET['prefill_total'] !== '') ? max(1, (int)$_GET['prefill_total']) : null,
            'So_Luong_Phong'      => null,
            'Nguon_Du_Lieu'       => trim((string)($_GET['prefill_source'] ?? '')),
        ];
    }
}

$stmtTinh = $db->query("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh FROM TINH_THANH WHERE Trang_Thai = 'active' ORDER BY Ten_Tinh_Thanh ASC");
$tinhList = $stmtTinh->fetchAll(PDO::FETCH_ASSOC);

$hotelStatusLabels = [
    'active'    => ['label' => 'Đang mở bán', 'bg' => '#dcfce7', 'fg' => '#166534'],
    'reference' => ['label' => 'Tham khảo', 'bg' => '#e0f2fe', 'fg' => '#0369a1'],
    'pending'   => ['label' => 'Chờ kiểm duyệt', 'bg' => '#fef3c7', 'fg' => '#92400e'],
    'inactive'  => ['label' => 'Tạm ngưng', 'bg' => '#fee2e2', 'fg' => '#991b1b'],
];

$pageTitle = (isHotelAdmin() ? 'Thông tin khách sạn' : 'Quản lý khách sạn toàn hệ thống') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/khach-san.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// ── ADMIN TỔNG DIRECTORY DATA (Nhóm 9 Hình 5.27 — All 207 Hotels) ────────────
$fmtNum = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT  = static fn(?string $v): string => function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');
$fmtDate = static fn(?string $v): string => function_exists('admFormatDate') ? admFormatDate($v) : ($v ? date('d/m/Y', strtotime($v)) : '—');

$dirSummary = [
    'total'                   => count($manageableHotels),
    'active'                  => 0,
    'operational_active'      => 0,
    'historical_demo'         => 0,
    'reference'               => 0,
    'reference_public'        => 0,
    'reference_hidden'        => 0,
    'pending'                 => 0,
    'inactive'                => 0,
    'public'                  => 0,
    'hidden'                  => 0,
    'pending_or_inactive'     => 0,
    'public_has_rooms'        => 0,
    'public_missing_rooms'    => 0,
    'public_exact_coords'     => 0,
    'public_estimated_coords' => 0,
];
foreach ($manageableHotels as $mh) {
    $st = (string)($mh['Trang_Thai'] ?? '');
    if (isset($dirSummary[$st])) {
        $dirSummary[$st]++;
    }
    $isHid = ((int)($mh['An_Danh_Muc_Chinh'] ?? 0) === 1);
    if ($st === 'active') {
        if ($isHid) {
            $dirSummary['historical_demo']++;
        } else {
            $dirSummary['operational_active']++;
        }
    } elseif ($st === 'reference') {
        if ($isHid) {
            $dirSummary['reference_hidden']++;
        } else {
            $dirSummary['reference_public']++;
        }
    }
    if ($isHid) {
        $dirSummary['hidden']++;
    } elseif (in_array($st, ['active', 'reference'], true)) {
        $dirSummary['public']++;
    } else {
        $dirSummary['pending_or_inactive']++;
    }
}

try {
    $compRow = $db->query("
        SELECT
            COALESCE(SUM(EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)), 0) AS pub_has_rooms,
            COALESCE(SUM(NOT EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San)), 0) AS pub_missing_rooms,
            COALESCE(SUM(COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1), 0) AS pub_est_coords,
            COALESCE(SUM(COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0 AND k.Vi_Do IS NOT NULL AND k.Kinh_Do IS NOT NULL), 0) AS pub_exact_coords
        FROM KHACHSAN k
        WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND k.Trang_Thai IN ('active', 'reference')
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $dirSummary['public_has_rooms']        = (int)($compRow['pub_has_rooms'] ?? 0);
    $dirSummary['public_missing_rooms']    = (int)($compRow['pub_missing_rooms'] ?? 0);
    $dirSummary['public_estimated_coords'] = (int)($compRow['pub_est_coords'] ?? 0);
    $dirSummary['public_exact_coords']     = (int)($compRow['pub_exact_coords'] ?? 0);
} catch (Throwable $e) {
}

$dataScopeOptions = boGetDataScopeOptions();
$scopeCounts = [];
foreach ($dataScopeOptions as $scKey => $_scMeta) {
    $scWhere = boBuildHotelScopeWhere('k', $scKey);
    $scopeCounts[$scKey] = (int)$db->query("SELECT COUNT(*) FROM KHACHSAN k WHERE {$scWhere}")->fetchColumn();
}

$partnersAll = $db->query('SELECT Ma_Doi_Tac, Ten_Doi_Tac FROM DOITAC ORDER BY Ma_Doi_Tac ASC')->fetchAll(PDO::FETCH_ASSOC);

// Directory filters & pagination when $selectedHotel === null
// [BC164] Hardened scope parsing: safely falls back to 'operational' on invalid/tampered/array ?scope= / ?data_scope=
// and enforces role boundaries via boResolveScopeForRole() without ever echoing raw input into SQL or HTML.
$scopeParamMalformed = (isset($_GET['scope']) && !is_string($_GET['scope']))
    || (isset($_GET['data_scope']) && !is_string($_GET['data_scope']));
$rawScopeParam = '';
if (!$scopeParamMalformed) {
    if (isset($_GET['scope']) && is_string($_GET['scope']) && trim($_GET['scope']) !== '') {
        $rawScopeParam = $_GET['scope'];
    } elseif (isset($_GET['data_scope']) && is_string($_GET['data_scope']) && trim($_GET['data_scope']) !== '') {
        $rawScopeParam = $_GET['data_scope'];
    }
}
$dirFilters = [
    'scope'        => '',
    'q'            => is_string($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '',
    'status'       => is_string($_GET['status'] ?? null) ? trim((string)$_GET['status']) : '',
    'tinh_id'      => is_scalar($_GET['tinh_id'] ?? null) ? max(0, (int)$_GET['tinh_id']) : 0,
    'region'       => is_string($_GET['region'] ?? null) ? trim((string)$_GET['region']) : '',
    'visibility'   => is_string($_GET['visibility'] ?? null) ? trim((string)$_GET['visibility']) : '',
    'partner'      => is_string($_GET['partner'] ?? null) ? trim((string)$_GET['partner']) : '',
    'room_filter'  => is_string($_GET['room_filter'] ?? null) ? trim((string)$_GET['room_filter']) : '',
    'coord_filter' => is_string($_GET['coord_filter'] ?? null) ? trim((string)$_GET['coord_filter']) : '',
];
$bc176PriorityRegions = [
    'TP. Hồ Chí Minh' => 'TP. Hồ Chí Minh',
    'Đà Nẵng'         => 'Đà Nẵng',
    'Hà Nội'          => 'Hà Nội',
    'Vũng Tàu'        => 'Vũng Tàu',
    'Đà Lạt'          => 'Đà Lạt',
    'Bình Dương'      => 'Bình Dương',
    'other'           => 'Các khu vực khác',
];
if ($dirFilters['region'] !== '' && !isset($bc176PriorityRegions[$dirFilters['region']])) {
    $dirFilters['region'] = '';
}
if (!in_array($dirFilters['status'], ['', 'active', 'reference', 'pending', 'inactive'], true)) {
    $dirFilters['status'] = '';
}
if (!in_array($dirFilters['visibility'], ['', 'public', 'hidden'], true)) {
    $dirFilters['visibility'] = '';
}
if (!in_array($dirFilters['room_filter'], ['', 'missing_rooms', 'has_rooms'], true)) {
    $dirFilters['room_filter'] = '';
}
if (!in_array($dirFilters['coord_filter'], ['', 'estimated', 'exact'], true)) {
    $dirFilters['coord_filter'] = '';
}
$hasCompletenessFilter = ($dirFilters['room_filter'] !== '' || $dirFilters['coord_filter'] !== '');
$hasExplicitSubFilter = ($dirFilters['q'] !== '' || $dirFilters['status'] !== '' || $dirFilters['tinh_id'] > 0 || $dirFilters['region'] !== '' || $dirFilters['visibility'] !== '' || $dirFilters['partner'] !== '' || $hasCompletenessFilter);
$hasLocationOrKeywordFilter = ($dirFilters['q'] !== '' || $dirFilters['tinh_id'] > 0 || $dirFilters['region'] !== '' || $hasCompletenessFilter);
$scopeExplicit = (!$scopeParamMalformed && $rawScopeParam !== '');
$scopeExplicitLocked = (!empty($_GET['lock_scope']) && (string)$_GET['lock_scope'] === '1');
$isExplicitAllPublic = ($scopeExplicit && strtolower(trim($rawScopeParam)) === 'all_public');
$autoPublicRefMode = false;

if ($scopeParamMalformed) {
    $dirFilters['scope'] = 'operational';
} elseif ($isExplicitAllPublic) {
    $dirFilters['scope'] = boResolveScopeForRole('all', $userRole, 'operational');
    $autoPublicRefMode   = true;
} elseif ($scopeExplicit) {
    $dirFilters['scope'] = boResolveScopeForRole($rawScopeParam, $userRole, 'operational');
    // [DEF-SADM-BC176-06] Broaden to public verified reference hotels when filtering by region/province/keyword unless operational is explicitly locked
    if (
        $dirFilters['scope'] === 'operational'
        && $hasLocationOrKeywordFilter
        && !$scopeExplicitLocked
        && $dirFilters['visibility'] !== 'hidden'
    ) {
        $dirFilters['scope'] = boResolveScopeForRole('all', $userRole, 'operational');
        $autoPublicRefMode   = true;
    }
} else {
    // [BC163/BC164/BC176] Default directory view shows active operational hotels (KS #1..#4), cleanly separating
    // quarantined historical sample hotels (KS #5..#50); auto-widens to public verified reference hotels on region/province/keyword filters.
    $defaultAdminScope = $hasExplicitSubFilter ? 'all' : 'operational';
    $dirFilters['scope'] = boResolveScopeForRole($defaultAdminScope, $userRole, 'operational');
    if (
        $hasExplicitSubFilter
        && $dirFilters['visibility'] === ''
        && !in_array($dirFilters['status'], ['pending', 'inactive'], true)
    ) {
        $autoPublicRefMode = true;
    }
}
$activeScopeMeta = boGetDataScopeMeta($dirFilters['scope'], 'operational');
if ($autoPublicRefMode) {
    $activeScopeMeta['label']       = 'Danh mục công khai (gồm tham khảo)';
    $activeScopeMeta['short_label'] = 'Công khai';
    $activeScopeMeta['badge_class'] = 'ha-badge--blue';
    $activeScopeMeta['description'] = 'Hiển thị các khách sạn đang mở bán và hồ sơ tham khảo công khai (tự động cách ly 46 cơ sở mẫu lịch sử ẩn).';
}

$dirRows       = [];
$dirCoverMap   = [];
$dirTotalRows  = 0;
$dirPage       = max(1, is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1);
$dirPerPage    = 15;
$dirTotalPages = 1;

if (!$selectedHotel) {
    $where  = ['1=1', boBuildHotelScopeWhere('k', $dirFilters['scope'])];
    $params = [];
    if ($dirFilters['q'] !== '') {
        $qLike = '%' . $dirFilters['q'] . '%';
        if (ctype_digit($dirFilters['q'])) {
            $where[]         = '(k.Ma_Khach_San = :qid OR k.Ten_Khach_San LIKE :q1 OR k.Dia_Chi LIKE :q2)';
            $params[':qid']  = (int)$dirFilters['q'];
            $params[':q1']   = $qLike;
            $params[':q2']   = $qLike;
        } else {
            $where[]        = '(k.Ten_Khach_San LIKE :q1 OR k.Dia_Chi LIKE :q2 OR tt.Ten_Tinh_Thanh LIKE :q3)';
            $params[':q1']  = $qLike;
            $params[':q2']  = $qLike;
            $params[':q3']  = $qLike;
        }
    }
    if ($dirFilters['status'] !== '') {
        $where[]        = 'k.Trang_Thai = :st';
        $params[':st']  = $dirFilters['status'];
    }
    if ($dirFilters['tinh_id'] > 0) {
        $where[]        = 'k.Ma_Tinh_Thanh = :tid';
        $params[':tid'] = $dirFilters['tinh_id'];
    }
    if ($dirFilters['region'] !== '') {
        if ($dirFilters['region'] === 'other') {
            $where[] = "(COALESCE(NULLIF(tt.Ten_Tinh_Thanh, ''), k.Khu_Vuc_Du_Lich, '') NOT IN ('TP. Hồ Chí Minh','Đà Nẵng','Hà Nội','Vũng Tàu','Đà Lạt','Bình Dương'))";
        } else {
            $where[]        = "(k.Khu_Vuc_Du_Lich = :reg1 OR tt.Ten_Tinh_Thanh = :reg2)";
            $params[':reg1'] = $dirFilters['region'];
            $params[':reg2'] = $dirFilters['region'];
        }
    }
    if ($dirFilters['visibility'] === 'public' || ($autoPublicRefMode && $dirFilters['visibility'] === '')) {
        $where[] = "COALESCE(k.An_Danh_Muc_Chinh,0) = 0 AND k.Trang_Thai IN ('active','reference')";
    } elseif ($dirFilters['visibility'] === 'hidden') {
        $where[] = 'COALESCE(k.An_Danh_Muc_Chinh,0) = 1';
    }
    if ($dirFilters['partner'] === 'has_partner') {
        $where[] = 'k.Ma_Doi_Tac IS NOT NULL';
    } elseif ($dirFilters['partner'] === 'no_partner') {
        $where[] = 'k.Ma_Doi_Tac IS NULL';
    } elseif ($dirFilters['partner'] !== '' && ctype_digit($dirFilters['partner'])) {
        $where[]         = 'k.Ma_Doi_Tac = :pid';
        $params[':pid']  = (int)$dirFilters['partner'];
    }
    if ($dirFilters['room_filter'] === 'missing_rooms') {
        $where[] = 'NOT EXISTS (SELECT 1 FROM LOAI_PHONG lp_f WHERE lp_f.Ma_Khach_San = k.Ma_Khach_San)';
    } elseif ($dirFilters['room_filter'] === 'has_rooms') {
        $where[] = 'EXISTS (SELECT 1 FROM LOAI_PHONG lp_f WHERE lp_f.Ma_Khach_San = k.Ma_Khach_San)';
    }
    if ($dirFilters['coord_filter'] === 'estimated') {
        $where[] = 'COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1';
    } elseif ($dirFilters['coord_filter'] === 'exact') {
        $where[] = 'COALESCE(k.Toa_Do_Uoc_Luong, 0) = 0 AND k.Vi_Do IS NOT NULL AND k.Kinh_Do IS NOT NULL';
    }

    $whereSql = implode(' AND ', $where);
    $stCnt = $db->prepare("
        SELECT COUNT(*)
        FROM KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE {$whereSql}
    ");
    $stCnt->execute($params);
    $dirTotalRows  = (int)$stCnt->fetchColumn();
    $dirTotalPages = max(1, (int)ceil($dirTotalRows / $dirPerPage));
    if ($dirPage > $dirTotalPages) {
        $dirPage = $dirTotalPages;
    }
    $offset = ($dirPage - 1) * $dirPerPage;

    $stList = $db->prepare("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.So_Sao, k.Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               COALESCE(k.Toa_Do_Uoc_Luong, 0) AS Toa_Do_Uoc_Luong,
               k.Vi_Do, k.Kinh_Do,
               k.Nguon_Du_Lieu, k.Ma_Doi_Tac, k.Loai_Hinh,
               k.Khu_Vuc_Du_Lich, k.Osm_Id, k.Wikidata_Qid, k.Ngay_Xac_Minh_Ho_So,
               tt.Ten_Tinh_Thanh,
               d.Ten_Doi_Tac,
               (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active') AS Active_Rooms,
               (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San) AS Total_Rooms,
               (SELECT COUNT(DISTINCT gp.Ma_Loai_Phong)
                FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
                WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active' AND gp.Trang_Thai = 'active' AND gp.Gia_Moi_Dem > 0) AS Priced_Rooms,
               (SELECT COUNT(DISTINCT pt.Ma_Loai_Phong)
                FROM PHONG_TON pt JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
                WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active' AND pt.Ngay_Luu_Tru >= CURDATE() AND pt.So_Phong_Con_Trong > 0 AND COALESCE(pt.Dung_Ban, 0) = 0) AS Stocked_Rooms,
               (SELECT COUNT(*) FROM DANHGIA dg WHERE dg.Ma_Khach_San = k.Ma_Khach_San AND dg.Trang_Thai = 'active') AS Reviews_Cnt,
               (SELECT ROUND(AVG(dg.So_Diem), 1) FROM DANHGIA dg WHERE dg.Ma_Khach_San = k.Ma_Khach_San AND dg.Trang_Thai = 'active') AS Avg_Rating,
               (SELECT COUNT(*) FROM DATPHONG dp WHERE dp.Ma_Khach_San = k.Ma_Khach_San) AS Bookings_Cnt
        FROM KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        LEFT JOIN DOITAC d ON d.Ma_Doi_Tac = k.Ma_Doi_Tac
        WHERE {$whereSql}
        ORDER BY COALESCE(k.An_Danh_Muc_Chinh, 0) ASC, FIELD(k.Trang_Thai, 'active', 'pending', 'reference', 'inactive'), k.Ma_Khach_San ASC
        LIMIT {$dirPerPage} OFFSET {$offset}
    ");
    $stList->execute($params);
    $dirRows     = $stList->fetchAll(PDO::FETCH_ASSOC);
    $dirIds      = array_map(static fn($r) => (int)$r['Ma_Khach_San'], $dirRows);
    $dirCoverMap = !empty($dirIds) ? getHotelCoverImageMap($db, $dirIds) : [];
}
?>

<div class="ha-page">
    <!-- ═══ HEADER QUẢN LÝ KHÁCH SẠN (Nhóm 9 Hình 5.27) ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-hotel"></i> QUẢN LÝ CƠ SỞ LƯU TRÚ · TOÀN HỆ THỐNG</span>
            <h1><?= $selectedHotel ? ('Hồ sơ Khách sạn #' . (int)$selectedHotel['Ma_Khach_San'] . ' · ' . e($selectedHotel['Ten_Khach_San'])) : ('Quản lý Khách sạn Toàn hệ thống (' . $fmtNum($dirSummary['total']) . ' cơ sở)') ?></h1>
            <p>
                <?php if ($selectedHotel): ?>
                    Cập nhật thông tin hồ sơ, tọa độ bản đồ, thư viện ảnh, điều kiện đối tác, chính sách cọc và danh mục hạng phòng.
                <?php else: ?>
                    Theo dõi toàn bộ <?= $fmtNum($dirSummary['total']) ?> cơ sở lưu trú trên BookingOne · Phân tách rõ trạng thái mở bán, tham khảo, chờ duyệt, tạm ngưng và phạm vi hiển thị công khai.
                <?php endif; ?>
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <button type="button" class="ha-btn ha-btn--primary ha-btn--sm" data-adm-modal-open="admCreateHotelModal">
                <i class="fa-solid fa-plus"></i> Thêm mới khách sạn
            </button>
            <?php if ($selectedHotel): ?>
            <a href="<?= BASE_URL ?>admin/khach-san/" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-list"></i> Danh sách <?= $fmtNum($dirSummary['total']) ?> khách sạn
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-clipboard-list"></i> Kiểm kê <?= $fmtNum($dirSummary['public']) ?> KS công khai
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="ha-btn ha-btn--soft-amber ha-btn--sm">
                <i class="fa-solid fa-clipboard-check"></i> Chờ duyệt (<?= $dirSummary['pending'] ?>)
            </a>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=partners" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-handshake"></i> Đối tác (<?= count($partnersAll) ?>)
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><div><?= e($actionSuccess) ?></div></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><div><?= e($actionError) ?></div></div><?php endif; ?>
    <?php endif; ?>

    <?php if (!$selectedHotel): ?>
    <!-- ═══ DẢI KPI PHÂN TÁCH DANH MỤC KHÁCH SẠN ═══ -->
    <section class="ha-kpi-strip-6">
        <a href="<?= BASE_URL ?>admin/khach-san/?scope=operational" class="ha-kpi-accent" style="text-decoration:none">
            <div class="ha-kpi-accent-top"><span>Mở bán vận hành</span><i class="fa-solid fa-circle-check" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($dirSummary['operational_active']) ?></div>
            <div class="ha-kpi-accent-sub">Công khai đặt phòng</div>
        </a>
        <a href="<?= BASE_URL ?>admin/khach-san/?scope=all&amp;status=reference" class="ha-kpi-accent" style="text-decoration:none">
            <div class="ha-kpi-accent-top"><span>Hồ sơ tham khảo</span><i class="fa-solid fa-eye" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($dirSummary['reference']) ?></div>
            <div class="ha-kpi-accent-sub"><?= $fmtNum($dirSummary['reference_public']) ?> công khai · <?= $fmtNum($dirSummary['reference_hidden']) ?> ẩn</div>
        </a>
        <a href="<?= BASE_URL ?>admin/khach-san/?scope=all&amp;status=pending" class="ha-kpi-accent <?= (int)$dirSummary['pending'] > 0 ? 'ha-kpi-accent--orange' : '' ?>" style="text-decoration:none">
            <div class="ha-kpi-accent-top"><span>Chờ kiểm duyệt</span><i class="fa-solid fa-clock" style="color:<?= (int)$dirSummary['pending'] > 0 ? '#d97706' : '#64748b' ?>"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($dirSummary['pending']) ?></div>
            <div class="ha-kpi-accent-sub">Cần thẩm định hồ sơ</div>
        </a>
        <a href="<?= BASE_URL ?>admin/khach-san/?scope=historical_demo" class="ha-kpi-accent" style="text-decoration:none">
            <div class="ha-kpi-accent-top"><span>Kho lịch sử mẫu</span><i class="fa-solid fa-box-archive" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($dirSummary['historical_demo']) ?></div>
            <div class="ha-kpi-accent-sub">Đã cách ly · bảo lưu</div>
        </a>
        <a href="<?= BASE_URL ?>admin/khach-san/?scope=all&amp;status=inactive" class="ha-kpi-accent" style="text-decoration:none">
            <div class="ha-kpi-accent-top"><span>Tạm ngưng</span><i class="fa-solid fa-ban" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($dirSummary['inactive']) ?></div>
            <div class="ha-kpi-accent-sub">Đã hợp nhất / Ngưng</div>
        </a>
        <a href="<?= BASE_URL ?>admin/khach-san/?scope=all" class="ha-kpi-accent" style="text-decoration:none">
            <div class="ha-kpi-accent-top"><span>Toàn bộ CSDL</span><i class="fa-solid fa-hotel" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($dirSummary['total']) ?></div>
            <div class="ha-kpi-accent-sub"><?= $fmtNum($dirSummary['public']) ?> công khai · <?= $fmtNum($dirSummary['hidden']) ?> ẩn · <?= $fmtNum($dirSummary['pending_or_inactive']) ?> chờ/ngưng</div>
        </a>
    </section>

    <!-- ═══ CHUYỂN PHẠM VI DỮ LIỆU CHÍNH THỨC (BC163) ═══ -->
    <section class="ha-card ha-card--tight">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px">
            <div style="font-size:12.5px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:6px">
                <i class="fa-solid fa-layer-group" style="color:#2563eb"></i>
                <span>Phạm vi dữ liệu danh mục:</span>
                <span class="ha-badge <?= e((string)$activeScopeMeta['badge_class']) ?>"><?= e((string)$activeScopeMeta['label']) ?></span>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px" role="navigation" aria-label="Chọn phạm vi dữ liệu khách sạn">
                <?php foreach ($dataScopeOptions as $scKey => $scMeta):
                    $isCurScope = ($dirFilters['scope'] === $scKey);
                    $scCnt = (int)($scopeCounts[$scKey] ?? 0);
                ?>
                <a href="<?= BASE_URL ?>admin/khach-san/?scope=<?= urlencode($scKey) ?>"
                   class="ha-btn ha-btn--sm <?= $isCurScope ? 'ha-btn--primary' : 'ha-btn--soft' ?>">
                    <?= e((string)$scMeta['short_label']) ?> (<?= $fmtNum($scCnt) ?>)
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div style="font-size:12.2px;color:#475569;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:8px 12px;margin-bottom:12px">
            <i class="fa-solid fa-circle-info" style="color:#0284c7;margin-right:5px"></i>
            <?= e((string)$activeScopeMeta['description']) ?>
            <?php if ($dirFilters['scope'] === 'operational'): ?>
                Để xem <?= $fmtNum($dirSummary['reference']) ?> hồ sơ tham khảo, <?= $fmtNum($dirSummary['pending']) ?> hồ sơ chờ duyệt hoặc <?= $fmtNum($dirSummary['historical_demo']) ?> khách sạn mẫu lịch sử đã cách ly, chọn nhanh trên dải thẻ phía trên hoặc chuyển phạm vi.
            <?php elseif ($dirFilters['scope'] === 'historical_demo'): ?>
                Các cơ sở này gắn với đơn, giao dịch và đánh giá lịch sử nên được cách ly khỏi danh mục công khai và không xóa cứng.
            <?php endif; ?>
        </div>

        <style>
            body.adm-v2 .adm-filter-bar.adm-ks-filter-bar {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
            @media (max-width: 1180px) {
                body.adm-v2 .adm-filter-bar.adm-ks-filter-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            }
            @media (max-width: 640px) {
                body.adm-v2 .adm-filter-bar.adm-ks-filter-bar { grid-template-columns: 1fr; }
            }
            body.adm-v2 .adm-table.adm-khach-san-table { min-width: 920px; }
            body.adm-v2 .adm-table.adm-khach-san-table td {
                overflow-wrap: break-word;
                word-break: normal;
            }
            body.adm-v2 .adm-table.adm-khach-san-table th:first-child,
            body.adm-v2 .adm-table.adm-khach-san-table td:first-child { min-width: 280px; }
            body.adm-v2 .adm-table.adm-khach-san-table th:nth-child(3),
            body.adm-v2 .adm-table.adm-khach-san-table td:nth-child(3) { min-width: 165px; }
        </style>
        <form method="GET" action="<?= BASE_URL ?>admin/khach-san/" class="adm-filter-bar adm-ks-filter-bar">
            <?php if ($scopeExplicit && !$autoPublicRefMode && $dirFilters['scope'] !== 'operational'): ?>
            <input type="hidden" name="scope" value="<?= e($dirFilters['scope']) ?>">
            <?php endif; ?>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksSearchQ">Tìm khách sạn / Mã / Địa chỉ</label>
                <input id="ksSearchQ" type="text" name="q" value="<?= e($dirFilters['q']) ?>" placeholder="Nhập ID, tên khách sạn, địa chỉ..." class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterStatus">Trạng thái hồ sơ</label>
                <select id="ksFilterStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active" <?= $dirFilters['status'] === 'active' ? 'selected' : '' ?>>Đang mở bán (<?= $dirSummary['active'] ?>)</option>
                    <option value="reference" <?= $dirFilters['status'] === 'reference' ? 'selected' : '' ?>>Tham khảo (<?= $dirSummary['reference'] ?>)</option>
                    <option value="pending" <?= $dirFilters['status'] === 'pending' ? 'selected' : '' ?>>Chờ duyệt (<?= $dirSummary['pending'] ?>)</option>
                    <option value="inactive" <?= $dirFilters['status'] === 'inactive' ? 'selected' : '' ?>>Tạm ngưng (<?= $dirSummary['inactive'] ?>)</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterTinh">Tỉnh / Thành phố</label>
                <select id="ksFilterTinh" name="tinh_id" class="ha-select">
                    <option value="0">Tất cả tỉnh thành (<?= count($tinhList) ?>)</option>
                    <?php foreach ($tinhList as $t): ?>
                    <option value="<?= (int)$t['Ma_Tinh_Thanh'] ?>" <?= (int)$t['Ma_Tinh_Thanh'] === $dirFilters['tinh_id'] ? 'selected' : '' ?>><?= e($t['Ten_Tinh_Thanh']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterRegion">Vùng trọng điểm (6 vùng + Bình Dương)</label>
                <select id="ksFilterRegion" name="region" class="ha-select">
                    <option value="">Tất cả khu vực</option>
                    <?php foreach ($bc176PriorityRegions as $regKey => $regLbl): ?>
                    <option value="<?= e($regKey) ?>" <?= $dirFilters['region'] === $regKey ? 'selected' : '' ?>><?= e($regLbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterVis">Hiển thị công khai</label>
                <select id="ksFilterVis" name="visibility" class="ha-select">
                    <option value="">Tất cả hiển thị</option>
                    <option value="public" <?= $dirFilters['visibility'] === 'public' ? 'selected' : '' ?>>Công khai trên sàn (<?= $dirSummary['public'] ?>)</option>
                    <option value="hidden" <?= $dirFilters['visibility'] === 'hidden' ? 'selected' : '' ?>>Đang ẩn danh mục (<?= $dirSummary['hidden'] ?>)</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterPartner">Đối tác sở hữu</label>
                <select id="ksFilterPartner" name="partner" class="ha-select">
                    <option value="">Tất cả đối tác</option>
                    <option value="has_partner" <?= $dirFilters['partner'] === 'has_partner' ? 'selected' : '' ?>>Đã gắn đối tác</option>
                    <option value="no_partner" <?= $dirFilters['partner'] === 'no_partner' ? 'selected' : '' ?>>Chưa gắn đối tác</option>
                    <?php foreach ($partnersAll as $pt): ?>
                    <option value="<?= (int)$pt['Ma_Doi_Tac'] ?>" <?= $dirFilters['partner'] === (string)(int)$pt['Ma_Doi_Tac'] ? 'selected' : '' ?>>#<?= (int)$pt['Ma_Doi_Tac'] ?> · <?= e((string)$pt['Ten_Doi_Tac']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterRoom">Độ phủ hạng phòng</label>
                <select id="ksFilterRoom" name="room_filter" class="ha-select">
                    <option value="">Tất cả trạng thái phòng</option>
                    <option value="missing_rooms" <?= $dirFilters['room_filter'] === 'missing_rooms' ? 'selected' : '' ?>>Chưa có hạng phòng (<?= $fmtNum($dirSummary['public_missing_rooms']) ?> KS công khai)</option>
                    <option value="has_rooms" <?= $dirFilters['room_filter'] === 'has_rooms' ? 'selected' : '' ?>>Đã có hạng phòng (<?= $fmtNum($dirSummary['public_has_rooms']) ?> KS công khai)</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="ksFilterCoord">Độ chính xác tọa độ</label>
                <select id="ksFilterCoord" name="coord_filter" class="ha-select">
                    <option value="">Tất cả tọa độ</option>
                    <option value="estimated" <?= $dirFilters['coord_filter'] === 'estimated' ? 'selected' : '' ?>>Tọa độ ước lượng (<?= $fmtNum($dirSummary['public_estimated_coords']) ?> KS công khai)</option>
                    <option value="exact" <?= $dirFilters['coord_filter'] === 'exact' ? 'selected' : '' ?>>Tọa độ chính xác (<?= $fmtNum($dirSummary['public_exact_coords']) ?> KS công khai)</option>
                </select>
            </div>
            <div class="adm-filter-actions" style="grid-column:1 / -1;justify-content:space-between;flex-wrap:wrap;gap:8px">
                <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;room_filter=missing_rooms" class="ha-btn ha-btn--sm <?= $dirFilters['room_filter'] === 'missing_rooms' ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                        <i class="fa-solid fa-bed"></i> Chưa có hạng phòng (<?= $fmtNum($dirSummary['public_missing_rooms']) ?>)
                    </a>
                    <a href="<?= BASE_URL ?>admin/khach-san/?visibility=public&amp;coord_filter=estimated" class="ha-btn ha-btn--sm <?= $dirFilters['coord_filter'] === 'estimated' ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                        <i class="fa-solid fa-location-crosshairs"></i> Tọa độ ước lượng (<?= $fmtNum($dirSummary['public_estimated_coords']) ?>)
                    </a>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                    <a href="<?= BASE_URL ?>admin/khach-san/" class="ha-btn ha-btn--soft ha-btn--sm">Vận hành mặc định</a>
                    <a href="<?= BASE_URL ?>admin/khach-san/?scope=all" class="ha-btn ha-btn--outline ha-btn--sm">Xem toàn bộ (<?= $fmtNum($dirSummary['total']) ?>)</a>
                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Lọc danh mục</button>
                </div>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH KHÁCH SẠN TOÀN HỆ THỐNG (Nhóm 9 Hình 5.27) ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách Cơ sở Lưu trú · <?= e((string)$activeScopeMeta['label']) ?> (<?= $fmtNum($dirTotalRows) ?> kết quả)</h2>
                <p class="ha-card-sub">Trang <?= $dirPage ?> / <?= $dirTotalPages ?> · Hiển thị ảnh đại diện, nguồn dữ liệu, trạng thái, đối tác và độ phủ phòng/giá/tồn kho.</p>
            </div>
        </div>

        <?php if (empty($dirRows)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Không có cơ sở lưu trú trong phạm vi đã chọn', 'Chưa có khách sạn khớp với phạm vi dữ liệu hoặc bộ lọc hiện tại. Bạn có thể chuyển về phạm vi Vận hành hiện tại hoặc Toàn bộ dữ liệu.', 'fa-hotel', 'Xem tất cả ' . $fmtNum($dirSummary['total']) . ' khách sạn', BASE_URL . 'admin/khach-san/?scope=all')
                : '<div class="ha-empty"><p>Không tìm thấy khách sạn phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap adm-table-wrap">
            <table class="adm-table adm-table--dense adm-khach-san-table">
                <thead>
                    <tr>
                        <th>Khách sạn &amp; Địa chỉ</th>
                        <th style="width:168px">Trạng thái &amp; Phạm vi</th>
                        <th style="width:165px">Đối tác</th>
                        <th style="width:195px">Hạng phòng · Giá · Tồn</th>
                        <th class="adm-col-actions" style="width:175px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dirRows as $row):
                        $hid      = (int)$row['Ma_Khach_San'];
                        $st       = (string)$row['Trang_Thai'];
                        $isHid    = ((int)$row['An_Danh_Muc_Chinh'] === 1);
                        $isPub    = (!$isHid && in_array($st, ['active', 'reference'], true));
                        $rowClass = boClassifyDataRecordSource($row);
                        $cov      = $dirCoverMap[$hid] ?? null;
                        $actRm    = (int)$row['Active_Rooms'];
                        $prRm     = (int)$row['Priced_Rooms'];
                        $stRm     = (int)$row['Stocked_Rooms'];
                        $rvCnt    = (int)$row['Reviews_Cnt'];
                        $avgRt    = $row['Avg_Rating'] !== null ? number_format((float)$row['Avg_Rating'], 1) : null;
                        $bkCnt    = (int)$row['Bookings_Cnt'];
                        $rowChecklist = (!$isHid && function_exists('boEvaluateHotelSellabilityChecklist'))
                            ? boEvaluateHotelSellabilityChecklist($db, $hid)
                            : null;
                        $rowRegionLbl = trim((string)($row['Khu_Vuc_Du_Lich'] ?: ($row['Ten_Tinh_Thanh'] ?? '')));
                        $hasOsmMeta   = !empty($row['Osm_Id']) || !empty($row['Wikidata_Qid']);
                    ?>
                    <tr>
                        <td>
                            <div style="display:flex;align-items:flex-start;gap:11px;min-width:0">
                                <?php if (!empty($cov['has_real_image'])): ?>
                                    <span class="adm-thumb adm-thumb--md"><img src="<?= e($cov['url']) ?>" alt="<?= e((string)$row['Ten_Khach_San']) ?>"></span>
                                <?php else: ?>
                                    <span class="adm-thumb adm-thumb--md adm-thumb-empty"><i class="fa-solid fa-hotel"></i></span>
                                <?php endif; ?>
                                <div style="min-width:0">
                                    <div style="font-weight:800;color:#0f172a;line-height:1.3">
                                        <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= $hid ?>" style="color:#0f172a;text-decoration:none">
                                            #<?= $hid ?> · <?= e((string)$row['Ten_Khach_San']) ?>
                                        </a>
                                    </div>
                                    <div style="font-size:11.8px;color:#475569;margin-top:2px;white-space:normal;word-break:break-word">
                                        <i class="fa-solid fa-location-dot" style="color:#0284c7"></i>
                                        <?= e((string)$row['Dia_Chi']) ?><?= !empty($row['Ten_Tinh_Thanh']) ? ' · <strong>' . e((string)$row['Ten_Tinh_Thanh']) . '</strong>' : '' ?>
                                    </div>
                                    <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:4px;font-size:11.2px;color:#64748b">
                                        <span><i class="fa-solid fa-star" style="color:#f59e0b"></i> <?= ((int)($row['So_Sao'] ?? 0) > 0) ? ((int)$row['So_Sao'] . ' sao') : 'Chưa phân hạng' ?></span>
                                        <?php if ($avgRt !== null): ?>
                                            <span class="adm-rating-pill"><?= $avgRt ?> ★ (<?= $rvCnt ?>)</span>
                                        <?php endif; ?>
                                        <span>· <?= $fmtNum($bkCnt) ?> đơn</span>
                                        <?php if ($rowRegionLbl !== ''): ?>
                                            <span class="ha-badge ha-badge--slate" style="font-size:10px;padding:1px 6px"><?= e($rowRegionLbl) ?></span>
                                        <?php endif; ?>
                                        <?php if ($hasOsmMeta): ?>
                                            <span class="ha-badge ha-badge--cyan" style="font-size:10px;padding:1px 6px" title="<?= e(trim((string)($row['Osm_Id'] ?? '') . ' ' . (string)($row['Wikidata_Qid'] ?? ''))) ?>">
                                                <i class="fa-solid fa-globe"></i> <?= !empty($row['Wikidata_Qid']) ? e((string)$row['Wikidata_Qid']) : 'OSM' ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ((int)($row['Toa_Do_Uoc_Luong'] ?? 0) === 1): ?>
                                            <span class="ha-badge ha-badge--amber" style="font-size:10px;padding:1px 6px" title="Tọa độ ước lượng theo khu vực — cần xác minh ghim MapLibre chính xác">
                                                <i class="fa-solid fa-location-crosshairs"></i> Tọa độ ước lượng
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?php
                                $rowStatusLbl = function_exists('admGetStatusMeta')
                                    ? (string)(admGetStatusMeta('hotel', $st)['label'] ?? '')
                                    : (string)($hotelStatusLabels[$st]['label'] ?? $st);
                                $rowScopeLbl  = trim((string)($rowClass['scope_label'] ?? ''));
                                $showScopePill = ($rowScopeLbl !== ''
                                    && mb_strtolower($rowScopeLbl, 'UTF-8') !== mb_strtolower(trim($rowStatusLbl), 'UTF-8')
                                    && !($st === 'reference' && $isHid));
                            ?>
                            <div style="display:flex;flex-direction:column;gap:5px;align-items:flex-start">
                                <?= function_exists('admRenderStatusBadge')
                                    ? admRenderStatusBadge('hotel', $st)
                                    : '<span class="ha-badge ha-badge--slate">' . e($hotelStatusLabels[$st]['label'] ?? $st) . '</span>' ?>
                                <?php if (!empty($rowChecklist['is_internal_operational'])): ?>
                                    <span class="ha-badge ha-badge--blue" style="font-size:10.5px"><i class="fa-solid fa-building-shield"></i> Vận hành nội bộ</span>
                                <?php endif; ?>
                                <?php if ($showScopePill): ?>
                                <span class="ha-badge <?= e((string)$rowClass['badge_class']) ?>" title="<?= e((string)$rowClass['reason']) ?>">
                                    <?= e($rowScopeLbl) ?>
                                </span>
                                <?php endif; ?>
                                <?php if ($isPub): ?>
                                    <span class="ha-badge ha-badge--green"><i class="fa-solid fa-globe"></i> Công khai</span>
                                <?php elseif ($isHid): ?>
                                    <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-eye-slash"></i> Đang ẩn</span>
                                <?php else: ?>
                                    <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-lock"></i> Nội bộ</span>
                                <?php endif; ?>
                                <?php if ($rowChecklist && empty($rowChecklist['is_hidden_demo'])): ?>
                                    <span class="ha-badge <?= e((string)$rowChecklist['overall_badge_cls']) ?>" style="font-size:10.2px" title="Checklist 13 bước mở bán đối tác: <?= (int)$rowChecklist['passed_count'] ?>/13 đạt · <?= (int)$rowChecklist['hard_blocker_count'] ?> chặn cứng">
                                        13B: <?= (int)$rowChecklist['passed_count'] ?>/13<?= (int)$rowChecklist['hard_blocker_count'] > 0 ? (' · ' . (int)$rowChecklist['hard_blocker_count'] . ' chặn') : '' ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?php if (!empty($row['Ten_Doi_Tac'])): ?>
                                <div style="font-weight:700;color:#0f172a;font-size:12.4px"><?= e((string)$row['Ten_Doi_Tac']) ?></div>
                                <div style="font-size:11.2px;color:#64748b">Mã đối tác #<?= (int)$row['Ma_Doi_Tac'] ?></div>
                            <?php else: ?>
                                <span style="font-size:12px;color:#94a3b8">Chưa gắn đối tác</span>
                            <?php endif; ?>
                        </td>
                        <td style="min-width:165px">
                            <?php $totRm = (int)($row['Total_Rooms'] ?? $actRm); ?>
                            <div style="font-size:12.2px;font-weight:700;color:#0f172a;margin-bottom:4px">
                                <?php if ($totRm === 0): ?>
                                    <span class="ha-badge ha-badge--amber" style="font-size:10.5px">Chưa có hạng phòng</span>
                                <?php elseif ($actRm > 0): ?>
                                    <?= $actRm ?> hạng phòng mở
                                <?php else: ?>
                                    <span style="color:#dc2626">0 hạng phòng mở</span> (<?= $totRm ?> tổng)
                                <?php endif; ?>
                            </div>
                            <div style="display:flex;flex-wrap:wrap;gap:4px">
                                <span class="ha-badge <?= $prRm > 0 ? 'ha-badge--green' : 'ha-badge--slate' ?>" style="font-size:10.8px;padding:2px 7px">
                                    Giá: <?= $prRm ?>/<?= $actRm ?>
                                </span>
                                <span class="ha-badge <?= $stRm > 0 ? 'ha-badge--blue' : 'ha-badge--slate' ?>" style="font-size:10.8px;padding:2px 7px">
                                    Tồn: <?= $stRm ?>/<?= $actRm ?>
                                </span>
                            </div>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= $hid ?>" class="ha-btn ha-btn--outline ha-btn--sm" title="Quản lý hồ sơ &amp; hạng phòng">
                                    <i class="fa-solid fa-pen-to-square"></i> Quản lý
                                </a>
                                <?php if ($st === 'pending' || $st === 'active' || $isPub): ?>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <?php if ($st === 'pending'): ?>
                                        <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" class="adm-action-menu-item" role="menuitem">
                                            <i class="fa-solid fa-clipboard-check"></i> Mở kiểm duyệt
                                        </a>
                                        <?php elseif ($st === 'active'): ?>
                                        <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= $hid ?>" class="adm-action-menu-item" role="menuitem">
                                            <i class="fa-solid fa-tags"></i> Bảng giá phòng
                                        </a>
                                        <?php endif; ?>
                                        <?php if ($isPub): ?>
                                        <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>" target="_blank" rel="noopener" class="adm-action-menu-item" role="menuitem">
                                            <i class="fa-solid fa-arrow-up-right-from-square"></i> Xem trang công khai
                                        </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php
        $dirQueryParams = array_filter($dirFilters, static fn($v) => $v !== '' && $v !== 0);
        if ($autoPublicRefMode) {
            $dirQueryParams['scope'] = 'all_public';
        }
        if (function_exists('admRenderPagination')) {
            echo admRenderPagination($dirPage, $dirTotalPages, $dirTotalRows, BASE_URL . 'admin/khach-san/', $dirQueryParams, 'page');
        }
        ?>
        <?php endif; ?>
    </section>

    <?php else:
        $selCover = $hotelCoverMap[$selectedHotelId] ?? null;
        $selectedHotelClass = boClassifyDataRecordSource($selectedHotel);
    ?>
    <style>
        body.adm-v2 .ha-page,
        body.adm-v2 .ha-page > .ha-card,
        body.adm-v2 .ha-page > section {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .ha-page input[type="file"] {
            max-width: 100%;
        }
        body.adm-v2 .adm-ks-quick-span2 {
            grid-column: span 2;
            min-width: 0;
        }
        body.adm-v2 .adm-ks-quick-span2 .ha-select {
            min-width: 0;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .adm-partner-contract-grid {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 14px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
            gap: 10px;
            box-sizing: border-box;
            max-width: 100%;
        }
        body.adm-v2 .adm-partner-contract-grid > div {
            min-width: 0;
        }
        body.adm-v2 .adm-partner-contract-grid .ha-input,
        body.adm-v2 .adm-partner-contract-grid .ha-select {
            min-width: 0;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .adm-partner-contract-grid .adm-ctr-span2 {
            grid-column: span 2;
        }
        body.adm-v2 .adm-partner-contract-grid .adm-ctr-pair {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 6px;
        }
        body.adm-v2 .adm-partner-contract-grid .adm-ctr-pair > input {
            min-width: 0;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .adm-detail-auto-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
            gap: 12px;
        }
        body.adm-v2 .adm-detail-auto-grid > div {
            min-width: 0;
        }
        body.adm-v2 .adm-detail-auto-grid .ha-input,
        body.adm-v2 .adm-detail-auto-grid .ha-select,
        body.adm-v2 .adm-detail-auto-grid .ha-textarea {
            min-width: 0;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .adm-checklist-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 255px), 1fr));
            gap: 8px;
            margin-top: 9px;
        }
        body.adm-v2 .adm-checklist-grid > div {
            min-width: 0;
            overflow-wrap: anywhere;
        }
        body.adm-v2 #partnerReadinessCard code {
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        @media (max-width: 900px) {
            body.adm-v2 .adm-partner-contract-grid .adm-ctr-pair {
                grid-template-columns: 1fr;
            }
        }
        @media (max-width: 768px) {
            body.adm-v2 .adm-ks-quick-span2 {
                grid-column: 1 / -1;
            }
            body.adm-v2 .adm-partner-contract-grid {
                grid-template-columns: 1fr;
            }
            body.adm-v2 .adm-partner-contract-grid .adm-ctr-span2 {
                grid-column: 1 / -1;
            }
        }
        @media (max-width: 520px) {
            body.adm-v2 .ha-page .ha-badge {
                white-space: normal;
                overflow-wrap: anywhere;
                max-width: 100%;
                height: auto;
                line-height: 1.35;
            }
        }
    </style>
    <!-- ═══ CHUYỂN NHANH KHÁCH SẠN ĐANG QUẢN LÝ ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/khach-san/" class="adm-filter-bar adm-filter-bar--3">
            <div class="adm-filter-field adm-ks-quick-span2">
                <label class="ha-label" for="selHotel">Chuyển nhanh khách sạn khác trong hệ thống</label>
                <select id="selHotel" name="ma_khach_san" class="ha-select">
                    <?php foreach ($manageableHotels as $h):
                        $hLbl = $hotelStatusLabels[(string)$h['Trang_Thai']]['label'] ?? (string)$h['Trang_Thai'];
                        $hCls = boClassifyDataRecordSource($h);
                        if (!empty($hCls['is_historical_demo'])) {
                            $hLbl = 'Lịch sử mẫu ẩn';
                        }
                    ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $selectedHotelId ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?> (<?= e($hLbl) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-arrow-right-arrow-left"></i> Mở hồ sơ</button>
                <a href="<?= BASE_URL ?>admin/khach-san/?scope=all" class="ha-btn ha-btn--soft ha-btn--sm">Danh sách <?= $fmtNum($dirSummary['total']) ?> KS</a>
            </div>
        </form>
    </section>

    <!-- ═══ THÔNG TIN HỒ SƠ KHÁCH SẠN & BẢN ĐỒ TỌA ĐỘ ═══ -->
    <section class="ha-card">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px;margin-bottom:16px;padding-bottom:14px;border-bottom:1px solid #edf2f7">
            <div style="display:flex;align-items:center;gap:14px;min-width:0">
                <?= function_exists('admRenderThumbnail')
                    ? admRenderThumbnail($selCover, (string)$selectedHotel['Ten_Khach_San'], 'lg')
                    : renderAdminHotelThumbHtml($selCover, (string)$selectedHotel['Ten_Khach_San'], 96, 68) ?>
                <div style="min-width:0">
                    <h2 class="ha-card-title" style="font-size:18px;margin-bottom:4px">
                        #<?= (int)$selectedHotel['Ma_Khach_San'] ?> · <?= e($selectedHotel['Ten_Khach_San']) ?>
                    </h2>
                    <div style="font-size:12.8px;color:#475569">
                        <i class="fa-solid fa-location-dot" style="color:#0284c7"></i> <?= e($selectedHotel['Dia_Chi']) ?>
                        · <strong style="color:#d97706"><i class="fa-solid fa-star"></i> <?= ((int)($selectedHotel['So_Sao'] ?? 0) > 0) ? ((int)$selectedHotel['So_Sao'] . ' sao') : 'Chưa phân hạng' ?></strong>
                        · <?= count($hotelImages) ?> hình ảnh
                    </div>
                </div>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-tags"></i> Lịch giá
                </a>
                <a href="<?= BASE_URL ?>admin/ton-phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-calendar-days"></i> Lịch tồn
                </a>
                <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-chart-pie"></i> Báo cáo KS
                </a>
                <?php
                    $selStVal     = (string)$selectedHotel['Trang_Thai'];
                    $selStatusLbl = function_exists('admGetStatusMeta')
                        ? (string)(admGetStatusMeta('hotel', $selStVal)['label'] ?? '')
                        : (string)($hotelStatusLabels[$selStVal]['label'] ?? $selStVal);
                    $selScopeLbl  = trim((string)($selectedHotelClass['scope_label'] ?? ''));
                    if ($selScopeLbl !== '' && mb_strtolower($selScopeLbl, 'UTF-8') !== mb_strtolower(trim($selStatusLbl), 'UTF-8')):
                ?>
                <span class="ha-badge <?= e((string)$selectedHotelClass['badge_class']) ?>" title="<?= e((string)$selectedHotelClass['reason']) ?>">
                    <?= e($selScopeLbl) ?>
                </span>
                <?php endif; ?>
                <?= function_exists('admRenderStatusBadge')
                    ? admRenderStatusBadge('hotel', $selStVal)
                    : '<span class="ha-badge ha-badge--blue">' . e($hotelStatusLabels[$selStVal]['label'] ?? $selStVal) . '</span>' ?>
            </div>
        </div>

        <?php if (($selectedHotel['Trang_Thai'] ?? '') === 'pending'): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:14px">
            <i class="fa-solid fa-clock"></i>
            <div>Khách sạn đang ở trạng thái <strong>Chờ kiểm duyệt</strong>. Thực hiện thẩm định chính thức tại <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=pending" style="font-weight:700;color:#92400e">Kiểm duyệt khách sạn</a>.</div>
        </div>
        <?php endif; ?>

        <?php if (!empty($selectedHotelClass['is_historical_demo'])): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:14px">
            <i class="fa-solid fa-box-archive"></i>
            <div><strong>Hồ sơ thuộc kho Lịch sử mẫu bảo lưu:</strong> Cơ sở này đang được cách ly khỏi danh mục công khai, tìm kiếm, bản đồ và gợi ý AI để bảo toàn dữ liệu đơn đặt phòng, giao dịch và đánh giá lịch sử (không xóa cứng và không tự mở bán thương mại).</div>
        </div>
        <?php elseif ((int)($selectedHotel['An_Danh_Muc_Chinh'] ?? 0) === 1): ?>
        <div class="ha-alert ha-alert--info" style="margin-bottom:14px;justify-content:space-between;align-items:center;flex-wrap:wrap">
            <div><i class="fa-solid fa-eye-slash"></i> Khách sạn đang <strong>ẩn khỏi danh mục công khai / bản đồ / gợi ý AI</strong> do thiếu loại phòng được duyệt.</div>
            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="restore_hidden_hotel">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">Khôi phục ra danh mục công khai</button>
            </form>
        </div>
        <?php endif; ?>

        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>" class="adm-detail-auto-grid">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="update_hotel">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div>
                <label class="ha-label" for="admKsTen">Tên khách sạn *</label>
                <input id="admKsTen" type="text" name="ten_khach_san" required maxlength="200" value="<?= e($selectedHotel['Ten_Khach_San']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admKsTinh">Tỉnh/Thành phố *</label>
                <select id="admKsTinh" name="ma_tinh_thanh" class="ha-select">
                    <?php foreach ($tinhList as $t): ?>
                    <option value="<?= (int)$t['Ma_Tinh_Thanh'] ?>" <?= (int)$t['Ma_Tinh_Thanh'] === (int)$selectedHotel['Ma_Tinh_Thanh'] ? 'selected' : '' ?>><?= e($t['Ten_Tinh_Thanh']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="admEditHotelType">Loại hình</label>
                <?php
                    $canonicalPropertyTypes = ['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ', 'Hostel'];
                    $curEditPropType = trim((string)($selectedHotel['Loai_Hinh'] ?? 'Khách sạn'));
                    $editPropTypeOpts = $canonicalPropertyTypes;
                    if ($curEditPropType !== '' && !in_array($curEditPropType, $editPropTypeOpts, true)) {
                        $editPropTypeOpts[] = $curEditPropType;
                    }
                ?>
                <select id="admEditHotelType" name="loai_hinh" class="ha-select">
                    <?php foreach ($editPropTypeOpts as $_eLh): ?>
                    <option value="<?= e($_eLh) ?>" <?= $curEditPropType === $_eLh ? 'selected' : '' ?>><?= e($_eLh) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="admKsSao">Hạng sao (1–5)</label>
                <input id="admKsSao" type="number" name="so_sao" min="1" max="5" value="<?= (int)($selectedHotel['So_Sao'] ?? 3) ?>" class="ha-input">
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="admKsDiaChi">Địa chỉ *</label>
                <input id="admKsDiaChi" type="text" name="dia_chi" required maxlength="255" value="<?= e($selectedHotel['Dia_Chi']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admInputViDo">Vĩ độ (Latitude)</label>
                <input type="text" id="admInputViDo" name="vi_do" value="<?= e((string)($selectedHotel['Vi_Do'] ?? '')) ?>" placeholder="VD: 10.776900" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admInputKinhDo">Kinh độ (Longitude)</label>
                <input type="text" id="admInputKinhDo" name="kinh_do" value="<?= e((string)($selectedHotel['Kinh_Do'] ?? '')) ?>" placeholder="VD: 106.700900" class="ha-input">
            </div>
            <div style="grid-column:1 / -1">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:6px">
                    <span class="ha-label" style="margin:0"><i class="fa-solid fa-map-location-dot" style="color:#0194f3"></i> Chọn vị trí trên bản đồ (nhấp hoặc kéo ghim)</span>
                    <span id="admMapPickerStatus" style="font-size:12px;color:#0369a1;font-weight:600"></span>
                </div>
                <div id="admHotelMapPicker" style="width:100%;height:280px;border-radius:12px;border:1.5px solid #cbd5e1;overflow:hidden;background:#f1f5f9"></div>
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="admKsMoTaNgan">Mô tả ngắn</label>
                <input id="admKsMoTaNgan" type="text" name="mo_ta_ngan" maxlength="500" value="<?= e((string)($selectedHotel['Mo_Ta_Ngan'] ?? '')) ?>" class="ha-input">
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="admKsMoTaCT">Mô tả chi tiết</label>
                <textarea id="admKsMoTaCT" name="mo_ta_chi_tiet" rows="2" class="ha-textarea"><?= e((string)($selectedHotel['Mo_Ta_Chi_Tiet'] ?? '')) ?></textarea>
            </div>
            <div style="grid-column:1 / -1;display:flex;justify-content:flex-end">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu thông tin khách sạn</button>
            </div>
        </form>
    </section>

    <!-- ═══ QUẢN LÝ HÌNH ẢNH KHÁCH SẠN ═══ -->
    <section id="hotelImagesCard" class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-images" style="color:#0284c7;margin-right:6px"></i> Thư viện Hình ảnh Khách sạn (<?= count($hotelImages) ?> ảnh)</h2>
                <p class="ha-card-sub">Ảnh lưu thực tế trong hệ thống · Tải thêm ảnh mới (JPG/PNG/WEBP tối đa 5MB) hoặc đặt ảnh đại diện chính.</p>
            </div>
        </div>

        <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#hotelImagesCard"
              style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px;margin-bottom:14px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="upload_hotel_image">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
            <label class="sr-only" for="inpHotelImageFile">Chọn tệp ảnh khách sạn tải lên</label>
            <input type="file" id="inpHotelImageFile" name="hotel_image_file" accept=".jpg,.jpeg,.png,.webp" required style="font-size:13px">
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:600;color:#334155;cursor:pointer">
                <input type="checkbox" name="la_anh_chinh" value="1" <?= empty($hotelImages) ? 'checked' : '' ?>>
                <span>Đặt làm ảnh đại diện chính</span>
            </label>
            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-upload"></i> Tải ảnh lên</button>
            <div id="hotelUploadPreviewBox" style="display:none;width:100%;margin-top:8px;padding:10px;background:#fff;border:1.5px dashed #0284c7;border-radius:8px;align-items:center;gap:12px">
                <img id="hotelUploadPreviewImg" src="" alt="Xem trước ảnh tải lên" style="width:120px;height:80px;object-fit:cover;border-radius:6px;border:1px solid #cbd5e1">
                <div style="font-size:12.5px;color:#334155">
                    <div style="font-weight:700;color:#0284c7"><i class="fa-solid fa-eye"></i> Xem trước ảnh trước khi lưu:</div>
                    <div id="hotelUploadPreviewMeta" style="color:#475569;margin-top:2px"></div>
                </div>
            </div>
        </form>
        <script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
        function previewHotelUploadImage(inp) {
            var box = document.getElementById('hotelUploadPreviewBox');
            var img = document.getElementById('hotelUploadPreviewImg');
            var meta = document.getElementById('hotelUploadPreviewMeta');
            if (!box || !img || !inp.files || !inp.files[0]) {
                if (box) box.style.display = 'none';
                return;
            }
            var f = inp.files[0];
            var reader = new FileReader();
            reader.onload = function(ev) {
                img.src = ev.target.result;
                if (meta) meta.textContent = f.name + ' (' + Math.round(f.size / 1024) + ' KB · ' + (f.type || 'image') + ')';
                box.style.display = 'flex';
            };
            reader.readAsDataURL(f);
        }
        (function () {
            var fileInp = document.getElementById('inpHotelImageFile');
            if (fileInp) {
                fileInp.addEventListener('change', function () {
                    previewHotelUploadImage(this);
                });
            }
        })();
        </script>

        <?php if (empty($hotelImages)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có hình ảnh khách sạn', 'Hãy tải ảnh thực tế để hiển thị trên danh mục và trang chi tiết khách sạn.', 'fa-image')
                : '<div class="ha-empty"><p>Chưa có hình ảnh khách sạn.</p></div>' ?>
        <?php else: ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%, 200px),1fr));gap:12px">
                <?php foreach ($hotelImages as $imgItem):
                    $isPrim = ((int)$imgItem['La_Anh_Chinh'] === 1);
                ?>
                <div style="border:<?= $isPrim ? '2px solid #2563eb' : '1px solid #e2e8f0' ?>;border-radius:12px;overflow:hidden;background:#fff">
                    <div style="position:relative;height:126px;background:#f1f5f9">
                        <?php if (!empty($imgItem['_exists'])): ?>
                            <img src="<?= e($imgItem['_url']) ?>" alt="Ảnh #<?= (int)$imgItem['Ma_Anh'] ?>" style="width:100%;height:100%;object-fit:cover;display:block">
                        <?php else: ?>
                            <div class="ha-no-img ha-no-img--sm"><i class="fa-regular fa-image"></i><span>Thiếu tệp ảnh</span></div>
                        <?php endif; ?>
                        <?php if ($isPrim): ?>
                            <span class="ha-badge ha-badge--blue" style="position:absolute;top:8px;left:8px;background:#2563eb;color:#fff">Ảnh chính</span>
                        <?php endif; ?>
                    </div>
                    <div style="padding:8px 10px;font-size:11.8px;color:#475569">
                        <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:6px" title="<?= e($imgItem['Duong_Dan_Anh']) ?>">
                            #<?= (int)$imgItem['Ma_Anh'] ?> · <?= e(basename((string)$imgItem['Duong_Dan_Anh'])) ?>
                        </div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap">
                            <?php if (!$isPrim): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#hotelImagesCard" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="set_primary_hotel_image">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_anh" value="<?= (int)$imgItem['Ma_Anh'] ?>">
                                <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm" style="padding:4px 9px;font-size:11.5px">Đặt ảnh chính</button>
                            </form>
                            <?php endif; ?>
                            <?php if (count($hotelImages) > 1): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#hotelImagesCard" style="display:inline"
                                  data-adm-confirm="Xác nhận xóa hình ảnh này khỏi khách sạn?">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="delete_hotel_image">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_anh" value="<?= (int)$imgItem['Ma_Anh'] ?>">
                                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" style="padding:4px 9px;font-size:11.5px">Xóa</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- ═══ HỒ SƠ ĐỐI TÁC & KIỂM ĐỊNH ĐIỀU KIỆN MỞ BÁN ═══ -->
    <?php if ($readiness):
        $rHotel  = $readiness['hotel'] ?? [];
        $isReady = !empty($readiness['ready']);
    ?>
    <section id="partnerReadinessCard" class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-file-signature" style="color:#0284c7;margin-right:6px"></i> Hồ sơ Đối tác &amp; Kiểm định Điều kiện Mở bán Trực tiếp</h2>
                <p class="ha-card-sub">Khách sạn chỉ được mở nhận đặt phòng &amp; thanh toán trực tuyến khi đáp ứng đầy đủ 6 tiêu chí: hợp đồng, trạng thái, hạng phòng, giá, tồn phòng và chính sách đặt cọc/thanh toán.</p>
            </div>
            <?php if ($isReady): ?>
                <span class="ha-badge ha-badge--green"><i class="fa-solid fa-circle-check"></i> Đủ điều kiện nhận đặt phòng trực tiếp</span>
            <?php elseif (($readiness['status_code'] ?? '') === 'DEMO_SANDBOX_ONLY'): ?>
                <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-flask"></i> Hồ sơ mẫu kiểm thử nội bộ</span>
            <?php else: ?>
                <span class="ha-badge ha-badge--cyan"><i class="fa-solid fa-shield-halved"></i> Chế độ tham khảo / Chưa mở đặt trực tiếp</span>
            <?php endif; ?>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%, 220px),1fr));gap:10px;margin-bottom:16px">
            <?php foreach ($readiness['checks'] as $ck): ?>
            <div style="padding:10px 12px;border-radius:10px;border:1px solid <?= $ck['passed'] ? '#bbf7d0' : '#fde68a' ?>;background:<?= $ck['passed'] ? '#f0fdf4' : '#fffbeb' ?>">
                <div style="font-size:12.4px;font-weight:800;color:<?= $ck['passed'] ? '#166534' : '#92400e' ?>;margin-bottom:3px">
                    <i class="fa-solid <?= $ck['passed'] ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <?= e($ck['label']) ?>
                </div>
                <div style="font-size:12px;color:#334155"><?= e($ck['detail']) ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if ($sellChecklist && !empty($sellChecklist['found'])): ?>
        <!-- [BC176 Section XXIII] Checklist 13 Bước Sẵn Sàng Mở Bán Đối Tác + Nguồn gốc OSM/Wikidata -->
        <div style="background:#ffffff;border:1px solid #cbd5e1;border-radius:12px;padding:14px;margin-bottom:16px">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                <div>
                    <div style="font-size:13.8px;font-weight:800;color:#0f172a">
                        <i class="fa-solid fa-list-check" style="color:#0284c7"></i>
                        Checklist 13 Bước Mở Bán Đối Tác: <?= (int)$sellChecklist['passed_count'] ?>/13 đạt
                    </div>
                    <div style="font-size:11.8px;color:#475569;margin-top:2px">
                        Hotel Admin (Bước 1–11): <strong><?= (int)$sellChecklist['hotel_admin_steps_done'] ?>/11</strong> ·
                        Admin Tổng (Bước 12–13): <strong><?= (int)$sellChecklist['admin_steps_done'] ?>/2</strong> ·
                        Nguồn dữ liệu: <code><?= e((string)($sellChecklist['provenance']['nguon_du_lieu'] ?: 'N/A')) ?></code>
                        <?php if (!empty($sellChecklist['provenance']['khu_vuc_du_lich'])): ?>
                            · Vùng: <strong><?= e((string)$sellChecklist['provenance']['khu_vuc_du_lich']) ?></strong>
                        <?php endif; ?>
                        <?php if (!empty($sellChecklist['provenance']['osm_id'])): ?>
                            · OSM: <code><?= e((string)$sellChecklist['provenance']['osm_id']) ?></code>
                        <?php endif; ?>
                        <?php if (!empty($sellChecklist['provenance']['wikidata_qid'])): ?>
                            · Wikidata: <code><?= e((string)$sellChecklist['provenance']['wikidata_qid']) ?></code>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="display:flex;gap:5px;flex-wrap:wrap">
                    <?php if (!empty($sellChecklist['is_internal_operational'])): ?>
                        <span class="ha-badge ha-badge--blue"><i class="fa-solid fa-building-shield"></i> Vận hành nội bộ</span>
                    <?php endif; ?>
                    <span class="ha-badge <?= e((string)$sellChecklist['overall_badge_cls']) ?>"><?= e((string)$sellChecklist['overall_label']) ?></span>
                    <span class="ha-badge ha-badge--slate" title="Hệ thống tuyệt đối không tự động chuyển hồ sơ tham khảo sang mở bán"><i class="fa-solid fa-lock"></i> Không tự mở bán</span>
                </div>
            </div>
            <?php if (empty($sellChecklist['is_hidden_demo']) && !empty($sellChecklist['steps'])): ?>
            <details style="border:1px solid #e2e8f0;border-radius:10px;padding:9px 11px;background:#f8fafc">
                <summary style="cursor:pointer;font-size:12.4px;font-weight:700;color:#0f172a;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;list-style:none">
                    <span>Xem chi tiết 13 bước (<?= (int)$sellChecklist['hard_blocker_count'] ?> chặn cứng · <?= (int)$sellChecklist['warning_count'] ?> khuyến nghị)</span>
                    <span style="font-size:11.4px;color:#0284c7">Mở / Thu gọn</span>
                </summary>
                <div class="adm-checklist-grid">
                    <?php foreach ($sellChecklist['steps'] as $stItem):
                        $isOk    = !empty($stItem['passed']);
                        $isBlock = (!$isOk && ($stItem['severity'] ?? '') === 'hard_blocker');
                        $bdC     = $isOk ? '#bbf7d0' : ($isBlock ? '#fecaca' : '#fde68a');
                        $bgC     = $isOk ? '#ffffff' : ($isBlock ? '#fef2f2' : '#fffbeb');
                        $txC     = $isOk ? '#15803d' : ($isBlock ? '#b91c1c' : '#b45309');
                    ?>
                    <div style="padding:8px 10px;border-radius:8px;border:1px solid <?= $bdC ?>;background:<?= $bgC ?>;font-size:11.8px">
                        <div style="display:flex;justify-content:space-between;gap:5px;font-weight:800;color:<?= $txC ?>;margin-bottom:3px">
                            <span>B<?= (int)$stItem['step_no'] ?>. <?= e((string)$stItem['title']) ?></span>
                            <span class="ha-badge <?= ($stItem['owner_role'] ?? '') === 'admin' ? 'ha-badge--slate' : 'ha-badge--blue' ?>" style="font-size:9.6px;padding:1px 5px"><?= e((string)$stItem['owner_label']) ?></span>
                        </div>
                        <div style="color:#334155;line-height:1.4"><?= e((string)$stItem['detail']) ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (in_array($userRole, ['admin', 'super_admin', 'nhan_vien'], true)): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#partnerReadinessCard"
              class="adm-partner-contract-grid">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_partner_contract">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div>
                <label class="ha-label" for="admCtrTenCty">Đơn vị Đối tác / Pháp nhân *</label>
                <input id="admCtrTenCty" type="text" name="ten_cong_ty" required value="<?= e((string)($rHotel['Ten_Cong_Ty'] ?? $selectedHotel['Ten_Khach_San'])) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admCtrSoHD">Số Hợp đồng Hợp tác *</label>
                <input id="admCtrSoHD" type="text" name="so_hop_dong" required placeholder="VD: HD-BO-2026-001" value="<?= e((string)($rHotel['So_Hop_Dong'] ?? '')) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admCtrDaiDien">Người đại diện liên hệ</label>
                <input id="admCtrDaiDien" type="text" name="nguoi_dai_dien" placeholder="Họ tên đại diện" value="<?= e((string)($rHotel['Nguoi_Dai_Dien'] ?? '')) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admCtrPtxn">Phương thức Xác nhận phòng</label>
                <?php $ptxn = $rHotel['Phuong_Thuc_Xac_Nhan'] ?? 'manual_partner'; ?>
                <select id="admCtrPtxn" name="phuong_thuc_xac_nhan" class="ha-select">
                    <option value="manual_partner" <?= $ptxn === 'manual_partner' ? 'selected' : '' ?>>Đối tác xác nhận trực tiếp</option>
                    <option value="manual_admin" <?= $ptxn === 'manual_admin' ? 'selected' : '' ?>>Vận hành xác nhận qua liên hệ KS</option>
                    <option value="pms_api" <?= $ptxn === 'pms_api' ? 'selected' : '' ?>>Đồng bộ hệ thống PMS / API</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="admCtrCstt">Chính sách thu tiền</label>
                <?php $cstt = $rHotel['Chinh_Sach_Thanh_Toan'] ?? 'pay_after_confirm'; ?>
                <select id="admCtrCstt" name="chinh_sach_thanh_toan" class="ha-select">
                    <option value="pay_after_confirm" <?= $cstt === 'pay_after_confirm' ? 'selected' : '' ?>>Thu tiền sau khi KS xác nhận phòng</option>
                    <option value="full_prepay" <?= $cstt === 'full_prepay' ? 'selected' : '' ?>>Thanh toán trước 100% khi giữ chỗ</option>
                    <option value="deposit_30" <?= $cstt === 'deposit_30' ? 'selected' : '' ?>>Đặt cọc 30% sau xác nhận</option>
                    <option value="pay_at_hotel" <?= $cstt === 'pay_at_hotel' ? 'selected' : '' ?>>Thanh toán tại khách sạn</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="admCtrTu">Hiệu lực từ ngày – đến ngày</label>
                <div class="adm-ctr-pair">
                    <input id="admCtrTu" type="date" name="hieu_luc_tu" value="<?= e((string)($rHotel['Hieu_Luc_Tu'] ?? date('Y-01-01'))) ?>" class="ha-input" style="padding:7px 8px">
                    <input id="admCtrDen" aria-label="Hiệu lực đến ngày" type="date" name="hieu_luc_den" value="<?= e((string)($rHotel['Hieu_Luc_Den'] ?? date('Y-12-31', strtotime('+1 year')))) ?>" class="ha-input" style="padding:7px 8px">
                </div>
            </div>
            <div>
                <label class="ha-label" for="admCtrVat">Thuế VAT (%) &amp; Phí dịch vụ (%)</label>
                <div class="adm-ctr-pair">
                    <input id="admCtrVat" type="number" step="0.5" min="0" max="30" name="ty_le_thue_vat" value="<?= e((string)($rHotel['Ty_Le_Thue_VAT'] ?? '10.00')) ?>" class="ha-input" placeholder="VAT %">
                    <input id="admCtrFee" aria-label="Phí dịch vụ phần trăm" type="number" step="0.5" min="0" max="20" name="ty_le_phi_dich_vu" value="<?= e((string)($rHotel['Ty_Le_Phi_Dich_Vu'] ?? '0.00')) ?>" class="ha-input" placeholder="Phí DV %">
                </div>
            </div>
            <div>
                <label class="ha-label" for="admCtrHoldMin">Thời hạn giữ chỗ (phút, 5–1440)</label>
                <input id="admCtrHoldMin" type="number" min="5" max="1440" name="thoi_han_giu_cho_phut" value="<?= (int)($rHotel['Thoi_Han_Giu_Cho_Phut'] ?? 30) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admCtrTtxm">Trạng thái Xác minh Pháp lý</label>
                <?php $ttxm = $rHotel['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'; ?>
                <select id="admCtrTtxm" name="trang_thai_xac_minh" class="ha-select">
                    <option value="chua_xac_minh" <?= $ttxm === 'chua_xac_minh' ? 'selected' : '' ?>>Chưa thẩm định</option>
                    <option value="cho_duyet" <?= $ttxm === 'cho_duyet' ? 'selected' : '' ?>>Đã nộp hợp đồng — Chờ duyệt</option>
                    <option value="da_xac_minh" <?= $ttxm === 'da_xac_minh' ? 'selected' : '' ?>>Đã thẩm định &amp; phê duyệt</option>
                    <option value="tu_choi" <?= $ttxm === 'tu_choi' ? 'selected' : '' ?>>Từ chối xác minh</option>
                    <option value="thu_hoi" <?= $ttxm === 'thu_hoi' ? 'selected' : '' ?>>Thu hồi quyền mở bán</option>
                    <option value="het_hieu_luc" <?= $ttxm === 'het_hieu_luc' ? 'selected' : '' ?>>Hết hạn hợp đồng</option>
                </select>
            </div>
            <div class="adm-ctr-span2">
                <label class="ha-label" for="admCtrCanCu">Căn cứ Hợp tác / Biên bản Thẩm định * (Tối thiểu 10 ký tự khi duyệt mở bán)</label>
                <input id="admCtrCanCu" type="text" name="can_cu_hop_tac" placeholder="VD: Biên bản thẩm định pháp lý &amp; phụ lục giá ký ngày..." value="<?= e((string)($rHotel['Can_Cu_Hop_Tac'] ?? '')) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admCtrKsSt">Trạng thái vận hành Khách sạn</label>
                <?php $curSt = $selectedHotel['Trang_Thai'] ?? 'reference'; ?>
                <select id="admCtrKsSt" name="trang_thai_khach_san" class="ha-select">
                    <option value="reference" <?= $curSt === 'reference' ? 'selected' : '' ?>>Tham khảo (Chỉ nhận yêu cầu tư vấn)</option>
                    <option value="active" <?= $curSt === 'active' ? 'selected' : '' ?>>Mở bán trực tiếp</option>
                    <option value="pending" <?= $curSt === 'pending' ? 'selected' : '' ?>>Chờ kiểm duyệt</option>
                    <option value="inactive" <?= $curSt === 'inactive' ? 'selected' : '' ?>>Tạm ngưng</option>
                </select>
            </div>
            <div style="display:flex;align-items:center;gap:8px;padding-top:18px">
                <input type="checkbox" id="chkAllowBooking" name="duoc_phep_nhan_booking" value="1" <?= !empty($rHotel['Duoc_Phep_Nhan_Booking']) ? 'checked' : '' ?>>
                <label for="chkAllowBooking" style="font-size:12.5px;font-weight:700;color:#0f172a;cursor:pointer">Cho phép nhận đặt phòng thực tế</label>
            </div>
            <?php if (!empty($rHotel['Nguoi_Duyet'])): ?>
            <div class="ha-alert ha-alert--success" style="grid-column:1 / -1">
                <i class="fa-solid fa-user-check"></i>
                <div>
                    Đã phê duyệt xác minh bởi: <strong><?= e((string)($rHotel['Ten_Nguoi_Duyet'] ?? ('Quản trị #' . (int)$rHotel['Nguoi_Duyet']))) ?></strong>
                    vào lúc <strong><?= e($fmtDT((string)$rHotel['Ngay_Duyet'])) ?></strong> · Căn cứ: <em><?= e((string)$rHotel['Can_Cu_Hop_Tac']) ?></em>
                </div>
            </div>
            <?php endif; ?>
            <div style="grid-column:1 / -1;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <span style="font-size:11.8px;color:#64748b"><i class="fa-solid fa-lock"></i> Bắt buộc có tài liệu chứng minh (kiểm tra toàn vẹn SHA-256 nội bộ) &amp; phê duyệt xác minh trước khi mở bán.</span>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-file-contract"></i> Lưu &amp; Xác minh Hợp đồng</button>
            </div>
        </form>

        <div class="ha-grid-2" style="margin-top:14px">
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                <h3 style="margin:0 0 8px;font-size:13.8px;font-weight:800;color:#0f172a"><i class="fa-solid fa-file-shield" style="color:#0284c7"></i> Kho Tài liệu Chứng minh Hợp tác</h3>
                <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#partnerReadinessCard"
                      style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="upload_partner_doc">
                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                    <label class="sr-only" for="admDocTypeSel">Loại tài liệu đối tác</label>
                    <select id="admDocTypeSel" name="loai_tai_lieu" class="ha-select" style="width:auto;padding:6px 9px;font-size:12px">
                        <option value="hop_dong_hop_tac">Hợp đồng hợp tác</option>
                        <option value="giay_phep_kinh_doanh">Giấy phép ĐKKD</option>
                        <option value="phu_luc_gia_ton">Phụ lục Giá &amp; Tồn phòng</option>
                        <option value="bien_ban_tham_dinh">Biên bản Thẩm định</option>
                    </select>
                    <label class="sr-only" for="admDocFileInp">Chọn tệp tài liệu chứng minh hợp tác</label>
                    <input id="admDocFileInp" type="file" name="partner_doc_file" accept=".pdf,.png,.jpg,.jpeg" required style="font-size:12px;max-width:200px">
                    <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm"><i class="fa-solid fa-upload"></i> Tải tài liệu</button>
                </form>
                <?php $docsList = $readiness['documents'] ?? []; ?>
                <?php if (empty($docsList)): ?>
                    <div class="ha-alert ha-alert--warn" style="padding:9px 12px;font-size:12.2px">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        <div>Chưa có tài liệu chứng minh hợp tác nào được tải lên. Hệ thống tạm khóa mở bán trực tiếp.</div>
                    </div>
                <?php else: foreach ($docsList as $dItem):
                    $tdState    = (string)($dItem['Trang_Thai_Tham_Dinh'] ?? 'cho_tham_dinh');
                    $isTestFlag = !empty($dItem['La_Tai_Lieu_Kiem_Thu']);
                    $tdLabel    = $tdState === 'da_tham_dinh' ? 'Đã thẩm định' : ($tdState === 'tu_choi' ? 'Từ chối' : 'Chờ thẩm định');
                    $tdTone     = $tdState === 'da_tham_dinh' ? 'ha-badge--green' : ($tdState === 'tu_choi' ? 'ha-badge--red' : 'ha-badge--amber');
                ?>
                    <div style="padding:8px 10px;background:#fff;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:6px;font-size:12px">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap">
                            <strong><?= e($dItem['Ten_File_Goc']) ?></strong>
                            <span class="ha-badge <?= $tdTone ?>"><?= e($tdLabel) ?></span>
                        </div>
                        <?php if ($isTestFlag): ?>
                        <div style="font-size:11px;color:#b45309;font-weight:700;margin-top:2px"><i class="fa-solid fa-flask"></i> Tài liệu kiểm thử — không dùng mở bán thương mại</div>
                        <?php endif; ?>
                        <div style="font-size:11px;color:#475569;margin-top:4px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
                            <span>Mã kiểm toàn vẹn SHA-256: <code><?= e(substr((string)$dItem['Sha256_Hash'], 0, 18)) ?>…</code></span>
                            <span style="display:flex;gap:6px;align-items:center">
                                <a href="<?= BASE_URL ?>admin/khach-san/tai-lieu.php?id=<?= (int)$dItem['Ma_Tai_Lieu'] ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:700;text-decoration:none"><i class="fa-solid fa-eye"></i> Xem</a>
                                <?php if (in_array($userRole, ['admin', 'super_admin'], true) && !$isTestFlag && $tdState !== 'da_tham_dinh'): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#partnerReadinessCard" style="display:inline">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="review_partner_doc">
                                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                    <input type="hidden" name="document_id" value="<?= (int)$dItem['Ma_Tai_Lieu'] ?>">
                                    <input type="hidden" name="decision" value="da_tham_dinh">
                                    <button type="submit" class="ha-btn ha-btn--emerald ha-btn--sm" style="padding:3px 8px;font-size:11px">Thẩm định Đạt</button>
                                </form>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>

            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                <h3 style="margin:0 0 8px;font-size:13.8px;font-weight:800;color:#0f172a"><i class="fa-solid fa-magnifying-glass-dollar" style="color:#0284c7"></i> Mô phỏng Kiểm tra Mở bán (2 đêm)</h3>
                <?php if ($goLivePreview && !empty($goLivePreview['room_previews'])): ?>
                    <div style="font-size:12px;color:#334155;margin-bottom:8px">
                        Lưu trú thử: <strong><?= e($fmtDate((string)$goLivePreview['checkin'])) ?> → <?= e($fmtDate((string)$goLivePreview['checkout'])) ?></strong> ·
                        VAT <?= number_format((float)$goLivePreview['vat_pct'], 1) ?>% + Phí DV <?= number_format((float)$goLivePreview['service_fee_pct'], 1) ?>%
                    </div>
                    <div class="ha-table-wrap">
                        <table class="adm-table adm-table--dense" style="font-size:12px">
                            <thead>
                                <tr>
                                    <th>Hạng phòng</th>
                                    <th style="text-align:right">Giá 2 đêm</th>
                                    <th style="text-align:right">Tổng thu</th>
                                    <th>Trạng thái</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_slice($goLivePreview['room_previews'], 0, 4) as $rp): ?>
                                <tr>
                                    <td><strong><?= e($rp['room_type_name']) ?></strong></td>
                                    <td style="text-align:right"><?= $rp['price_ok'] ? formatPrice($rp['room_subtotal']) : 'Chưa có giá' ?></td>
                                    <td style="text-align:right"><strong><?= $rp['price_ok'] ? formatPrice($rp['grand_total']) : '—' ?></strong></td>
                                    <td>
                                        <?php if ($rp['bookable_now']): ?>
                                            <span class="ha-badge ha-badge--green">Sẵn sàng (<?= (int)$rp['min_available'] ?> trống)</span>
                                        <?php else: ?>
                                            <span class="ha-badge ha-badge--amber">Chưa mở bán</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div style="font-size:12.5px;color:#64748b">Khách sạn chưa có hạng phòng hoạt động để mô phỏng giá mở bán.</div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- ═══ CHÍNH SÁCH ĐẶT CỌC, THANH TOÁN & HOÀN/HỦY ═══ -->
    <?php if ($hotelDepPolicy):
        $dpMode  = (string)$hotelDepPolicy['mode'];
        $dpVerSt = (string)$hotelDepPolicy['verify_status'];
        $isRefKs = (($selectedHotel['Trang_Thai'] ?? '') === 'reference');
    ?>
    <section id="depositPolicyCard" class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-hand-holding-dollar" style="color:#0284c7;margin-right:6px"></i> Chính sách Đặt cọc, Thanh toán &amp; Hoàn/Hủy</h2>
                <p class="ha-card-sub">Tính toán 100% tại máy chủ · Đơn đã tạo trước đó giữ nguyên ảnh chụp chính sách, không bị ảnh hưởng khi cập nhật.</p>
            </div>
            <?= function_exists('admRenderStatusBadge')
                ? admRenderStatusBadge('data_verify', $dpVerSt)
                : '<span class="ha-badge ha-badge--slate">' . e($dpVerSt) . '</span>' ?>
        </div>

        <?php if ($isRefKs): ?>
        <div class="ha-alert ha-alert--info" style="margin-bottom:12px">
            <i class="fa-solid fa-shield-halved"></i>
            <div>Khách sạn đang ở trạng thái <strong>Tham khảo</strong>: hệ thống giữ mặc định <strong>Chưa xác minh chính sách thanh toán</strong>, không tự gán mức cọc cho tới khi có hợp đồng thương mại hợp lệ.</div>
        </div>
        <?php endif; ?>

        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#depositPolicyCard"
              class="adm-detail-auto-grid" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_deposit_policy">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div>
                <label class="ha-label" for="selDepMode">Chế độ đặt cọc / thanh toán *</label>
                <select name="loai_chinh_sach_thanh_toan" id="selDepMode" class="ha-select">
                    <option value="unverified" <?= $dpMode === 'unverified' ? 'selected' : '' ?>>Chưa xác minh chính sách thanh toán</option>
                    <option value="no_deposit" <?= $dpMode === 'no_deposit' ? 'selected' : '' ?>>Không yêu cầu đặt cọc (0 ₫ trả trước)</option>
                    <option value="deposit_percent" <?= $dpMode === 'deposit_percent' ? 'selected' : '' ?>>Đặt cọc theo % tổng đơn</option>
                    <option value="deposit_fixed" <?= $dpMode === 'deposit_fixed' ? 'selected' : '' ?>>Đặt cọc số tiền cố định (VNĐ)</option>
                    <option value="prepay_100" <?= $dpMode === 'prepay_100' ? 'selected' : '' ?>>Thanh toán trước 100%</option>
                </select>
            </div>
            <div id="wrapDepPct" style="display:<?= $dpMode === 'deposit_percent' ? 'block' : 'none' ?>">
                <label class="ha-label" for="admDepPct">Tỷ lệ đặt cọc (1% – 99%) *</label>
                <input id="admDepPct" type="number" step="0.5" min="1" max="99" name="ty_le_coc" placeholder="VD: 25"
                       value="<?= e($hotelDepPolicy['deposit_percent'] !== null ? (string)$hotelDepPolicy['deposit_percent'] : '') ?>" class="ha-input">
            </div>
            <div id="wrapDepFixed" style="display:<?= $dpMode === 'deposit_fixed' ? 'block' : 'none' ?>">
                <label class="ha-label" for="admDepFix">Số tiền cọc cố định (VNĐ) *</label>
                <input id="admDepFix" type="number" step="1000" min="10000" max="500000000" name="so_tien_coc_co_dinh" placeholder="VD: 500000"
                       value="<?= e($hotelDepPolicy['deposit_fixed'] !== null ? (string)(int)$hotelDepPolicy['deposit_fixed'] : '') ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admDepCond">Điều kiện thu cọc / trả trước</label>
                <select id="admDepCond" name="dieu_kien_thu_tien" class="ha-select">
                    <option value="after_hotel_confirm" <?= $hotelDepPolicy['collect_timing'] === 'after_hotel_confirm' ? 'selected' : '' ?>>Sau khi khách sạn xác nhận giữ phòng</option>
                    <option value="immediate_hold" <?= $hotelDepPolicy['collect_timing'] === 'immediate_hold' ? 'selected' : '' ?>>Thu ngay khi đặt giữ chỗ trên hệ thống</option>
                    <option value="at_checkin" <?= $hotelDepPolicy['collect_timing'] === 'at_checkin' ? 'selected' : '' ?>>Thu trực tiếp khi nhận phòng</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="admDepDeadline">Thời hạn thanh toán cọc (phút)</label>
                <input id="admDepDeadline" type="number" min="5" max="2880" name="thoi_han_thanh_toan_coc_phut" value="<?= (int)$hotelDepPolicy['payment_deadline_minutes'] ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admDepBalance">Thời điểm thanh toán phần còn lại</label>
                <select id="admDepBalance" name="thoi_diem_thanh_toan_con_lai" class="ha-select">
                    <option value="at_checkin" <?= $hotelDepPolicy['balance_timing'] === 'at_checkin' ? 'selected' : '' ?>>Tại khách sạn khi nhận phòng</option>
                    <option value="before_checkin_24h" <?= $hotelDepPolicy['balance_timing'] === 'before_checkin_24h' ? 'selected' : '' ?>>Trước giờ nhận phòng 24 giờ</option>
                    <option value="not_applicable" <?= $hotelDepPolicy['balance_timing'] === 'not_applicable' ? 'selected' : '' ?>>Không áp dụng (trả đủ 100%)</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="admDepFreeHours">Hủy miễn phí trước nhận phòng (giờ)</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="checkbox" aria-label="Cho phép hủy miễn phí trước hạn" name="cho_phep_huy_mien_phi" value="1" <?= $hotelDepPolicy['free_cancel_allowed'] ? 'checked' : '' ?>>
                    <input id="admDepFreeHours" type="number" min="0" max="720" name="so_gio_truoc_checkin_mien_phi" value="<?= (int)$hotelDepPolicy['free_cancel_hours'] ?>" class="ha-input">
                </div>
            </div>
            <div>
                <label class="ha-label" for="admDepLateRef">% Hoàn tiền nếu hủy sau hạn (0–100%)</label>
                <input id="admDepLateRef" type="number" step="5" min="0" max="100" name="ty_le_hoan_sau_han" value="<?= e((string)$hotelDepPolicy['late_refund_percent']) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admDepVerify">Trạng thái xác minh chính sách</label>
                <select id="admDepVerify" name="trang_thai_xac_minh_chinh_sach" class="ha-select">
                    <option value="chua_xac_minh" <?= $dpVerSt === 'chua_xac_minh' ? 'selected' : '' ?>>Chưa xác minh</option>
                    <option value="cho_duyet" <?= $dpVerSt === 'cho_duyet' ? 'selected' : '' ?>>Chờ duyệt</option>
                    <option value="da_xac_minh" <?= $dpVerSt === 'da_xac_minh' ? 'selected' : '' ?>>Đã xác minh &amp; áp dụng</option>
                </select>
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="admDepCancelTxt">Mô tả chính sách hoàn / hủy hiển thị cho khách</label>
                <input id="admDepCancelTxt" type="text" name="chinh_sach_huy" maxlength="500" value="<?= e($hotelDepPolicy['cancel_text']) ?>" placeholder="Để trống để hệ thống tự tổng hợp theo thông số..." class="ha-input">
            </div>
            <div style="grid-column:1 / -1;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12.2px;color:#475569">Đang áp dụng: <strong><?= e($hotelDepPolicy['raw_mode_label'] ?? $hotelDepPolicy['mode_label']) ?></strong> · <?= e($hotelDepPolicy['cancel_summary']) ?></span>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu chính sách đặt cọc</button>
            </div>
        </form>

        <?php if (!empty($depPolicyLogs)): ?>
        <div style="margin-top:14px">
            <div style="font-size:12.8px;font-weight:700;color:#334155;margin-bottom:8px">Lịch sử thay đổi chính sách thanh toán &amp; đặt cọc</div>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Thời điểm</th>
                            <th>Hành động</th>
                            <th>Nội dung cập nhật</th>
                            <th>Người thực hiện</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($depPolicyLogs as $pl): ?>
                        <tr>
                            <td class="adm-nowrap"><?= e($fmtDT((string)$pl['Ngay_Thuc_Hien'])) ?></td>
                            <td><span class="ha-badge ha-badge--blue"><?= e((string)$pl['Hanh_Dong']) ?></span></td>
                            <td style="white-space:normal;word-break:break-word"><?= e((string)$pl['Ghi_Chu']) ?></td>
                            <td><?= e((string)($pl['Ten_Nguoi_Thuc_Hien'] ?: ('#' . (int)$pl['Ma_Nguoi_Thuc_Hien']))) ?> · <?= function_exists('admRenderRoleBadge') ? admRenderRoleBadge((string)$pl['Vai_Tro_Thuc_Hien']) : e((string)$pl['Vai_Tro_Thuc_Hien']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- ═══ TIỆN NGHI KHÁCH SẠN & NỘI QUY LƯU TRÚ (WR-HA-009) ═══ -->
    <?php
        $admHotelAms = array_values(array_filter($allAmenitiesCatalog, static fn(array $a): bool => ($a['Loai_Tien_Nghi'] ?? 'hotel') === 'hotel'));
        $admRoomAms  = array_values(array_filter($allAmenitiesCatalog, static fn(array $a): bool => ($a['Loai_Tien_Nghi'] ?? 'hotel') !== 'hotel'));
        $admCheckinVal  = substr((string)($hotelStayPolicyRow['Gio_Nhan_Phong'] ?? '14:00:00'), 0, 5);
        $admCheckoutVal = substr((string)($hotelStayPolicyRow['Gio_Tra_Phong'] ?? '12:00:00'), 0, 5);
    ?>
    <section id="hotelAmenitiesPolicyCard" class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-sliders" style="color:#0284c7;margin-right:6px"></i> Tiện nghi Khách sạn &amp; Nội quy Lưu trú (<?= count($selectedAmenityIds) ?> tiện nghi)</h2>
                <p class="ha-card-sub">Đồng bộ trực tiếp danh mục tiện nghi khách sạn và giờ nhận/trả phòng, nội quy trẻ em, thú cưng, hút thuốc hiển thị trên trang chi tiết khách sạn.</p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= count($selectedAmenityIds) ?> / <?= count($allAmenitiesCatalog) ?> đang bật</span>
        </div>

        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#hotelAmenitiesPolicyCard" style="display:flex;flex-direction:column;gap:16px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_hotel_amenities_policy">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                    <div style="font-size:13.2px;font-weight:800;color:#0f172a"><i class="fa-solid fa-hotel" style="color:#0284c7;margin-right:5px"></i> Tiện nghi chung khách sạn (<?= count($admHotelAms) ?>)</div>
                    <div style="display:flex;gap:6px">
                        <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" data-adm-amenity-toggle="all">Chọn tất cả</button>
                        <button type="button" class="ha-btn ha-btn--outline ha-btn--sm" data-adm-amenity-toggle="none">Bỏ chọn</button>
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px">
                    <?php foreach ($admHotelAms as $am):
                        $amId = (int)$am['Ma_Tien_Nghi'];
                        $isOn = isset($selectedAmenityMap[$amId]);
                    ?>
                    <label style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:9px;border:1px solid <?= $isOn ? '#93c5fd' : '#e2e8f0' ?>;background:<?= $isOn ? '#eff6ff' : '#fff' ?>;font-size:12.6px;font-weight:600;color:#1e293b;cursor:pointer">
                        <input type="checkbox" name="tien_nghi_ids[]" value="<?= $amId ?>" <?= $isOn ? 'checked' : '' ?>>
                        <span><?= e((string)$am['Ten_Tien_Nghi']) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>

                <?php if (!empty($admRoomAms)): ?>
                <div style="font-size:13.2px;font-weight:800;color:#0f172a;margin:14px 0 8px"><i class="fa-solid fa-bed" style="color:#0284c7;margin-right:5px"></i> Tiện nghi phòng nổi bật (<?= count($admRoomAms) ?>)</div>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px">
                    <?php foreach ($admRoomAms as $am):
                        $amId = (int)$am['Ma_Tien_Nghi'];
                        $isOn = isset($selectedAmenityMap[$amId]);
                    ?>
                    <label style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:9px;border:1px solid <?= $isOn ? '#93c5fd' : '#e2e8f0' ?>;background:<?= $isOn ? '#eff6ff' : '#fff' ?>;font-size:12.6px;font-weight:600;color:#1e293b;cursor:pointer">
                        <input type="checkbox" name="tien_nghi_ids[]" value="<?= $amId ?>" <?= $isOn ? 'checked' : '' ?>>
                        <span><?= e((string)$am['Ten_Tien_Nghi']) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-detail-auto-grid" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                <div>
                    <label class="ha-label" for="admStayCheckin">Giờ nhận phòng (Check-in) *</label>
                    <input id="admStayCheckin" type="time" name="gio_nhan_phong" required value="<?= e($admCheckinVal) ?>" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="admStayCheckout">Giờ trả phòng (Check-out) *</label>
                    <input id="admStayCheckout" type="time" name="gio_tra_phong" required value="<?= e($admCheckoutVal) ?>" class="ha-input">
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="admStayChildPol">Chính sách trẻ em &amp; giường phụ</label>
                    <textarea id="admStayChildPol" name="chinh_sach_tre_em" rows="2" maxlength="1000" class="ha-textarea" placeholder="VD: Trẻ em dưới 6 tuổi miễn phí ngủ chung giường với bố mẹ..."><?= e((string)($hotelStayPolicyRow['Chinh_Sach_Tre_Em'] ?? '')) ?></textarea>
                </div>
                <div>
                    <label class="ha-label" for="admStayPetsPol">Chính sách thú cưng</label>
                    <textarea id="admStayPetsPol" name="chinh_sach_thu_cung" rows="2" maxlength="1000" class="ha-textarea" placeholder="VD: Không cho phép mang thú cưng."><?= e((string)($hotelStayPolicyRow['Chinh_Sach_Thu_Cung'] ?? '')) ?></textarea>
                </div>
                <div>
                    <label class="ha-label" for="admStaySmokePol">Chính sách hút thuốc</label>
                    <textarea id="admStaySmokePol" name="chinh_sach_hut_thuoc" rows="2" maxlength="1000" class="ha-textarea" placeholder="VD: Không hút thuốc trong phòng; có khu vực hút thuốc riêng."><?= e((string)($hotelStayPolicyRow['Chinh_Sach_Hut_Thuoc'] ?? '')) ?></textarea>
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="admStayOtherPol">Quy định lưu trú khác</label>
                    <textarea id="admStayOtherPol" name="quy_dinh_khac" rows="2" maxlength="2000" class="ha-textarea" placeholder="VD: Vui lòng xuất trình CCCD/Hộ chiếu khi làm thủ tục nhận phòng..."><?= e((string)($hotelStayPolicyRow['Quy_Dinh_Khac'] ?? '')) ?></textarea>
                </div>
                <div style="grid-column:1 / -1;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                    <span style="font-size:12px;color:#64748b"><i class="fa-solid fa-shield-halved"></i> Thao tác chỉ cập nhật tiện nghi &amp; nội quy lưu trú, giữ nguyên trạng thái xác minh đặt cọc/hủy.</span>
                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu tiện nghi &amp; nội quy lưu trú</button>
                </div>
            </div>
        </form>
    </section>

    <!-- ═══ DUYỆT HÀNG LOẠT LOẠI PHÒNG CHỜ DUYỆT ═══ -->
    <?php
    $pendingBatches = getPendingModerationBatchesByHotel($db);
    if (!empty($pendingBatches)):
    ?>
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-layer-group" style="color:#2563eb;margin-right:6px"></i> Duyệt hàng loạt loại phòng chờ duyệt (<?= count($pendingBatches) ?> khách sạn)</h2>
                <p class="ha-card-sub">Đối chiếu nguồn chính thức trước khi chuyển trạng thái và khôi phục hiển thị danh mục.</p>
            </div>
        </div>
        <?php foreach ($pendingBatches as $batch): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>" style="border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:12px;background:#f8fafc">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="batch_moderate_hotel_rooms">
            <input type="hidden" name="batch_hotel_id" value="<?= (int)$batch['hotel_id'] ?>">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                <div>
                    <strong>#<?= (int)$batch['hotel_id'] ?> · <?= e($batch['hotel_name']) ?></strong> (<?= e($batch['city']) ?>)
                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel', (string)$batch['hotel_status']) : '' ?>
                </div>
                <span class="ha-badge ha-badge--amber"><?= count($batch['rooms']) ?> phòng chờ duyệt</span>
            </div>
            <div class="ha-table-wrap" style="margin-bottom:10px">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th style="width:46px;text-align:center">Chọn</th>
                            <th>Hạng phòng</th>
                            <th>Diện tích / Giường</th>
                            <th>Thông tin bổ sung</th>
                            <th>Nguồn đối chiếu</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($batch['rooms'] as $br):
                            $brCapFit   = boClassifyRoomCapacityFit($br, 1, 0, 1);
                            $brCapBadge = boFormatRoomCapacityBadgeVi($brCapFit, true);
                            $brToneCss  = $brCapBadge['tone'] === 'emerald'
                                ? 'background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0'
                                : ($brCapBadge['tone'] === 'amber'
                                    ? 'background:#fffbeb;color:#92400e;border:1px solid #fcd34d'
                                    : 'background:#f1f5f9;color:#475569;border:1px solid #cbd5e1');
                        ?>
                        <tr>
                            <td style="text-align:center"><input type="checkbox" aria-label="Chọn duyệt loại phòng #<?= (int)$br['Ma_Loai_Phong'] ?>" name="room_ids[]" value="<?= (int)$br['Ma_Loai_Phong'] ?>" checked></td>
                            <td><strong><?= e($br['Ten_Loai_Phong']) ?></strong></td>
                            <td>
                                <?= number_format((float)$br['Dien_Tich_M2'], 0) ?> m² ·
                                <span class="ha-badge" style="<?= $brToneCss ?>;font-size:10.5px"><?= e((string)$brCapBadge['detail_vi']) ?></span> ·
                                <?= e((string)$br['Loai_Giuong']) ?>
                            </td>
                            <td>TE: <?= ($br['So_Tre_Em_Toi_Da'] ?? null) === null ? 'Chưa xác minh' : (int)$br['So_Tre_Em_Toi_Da'] ?> · SL: <?= ($br['So_Luong_Phong'] ?? null) === null ? 'Chưa xác minh' : (int)$br['So_Luong_Phong'] ?></td>
                            <td><?php if (!empty($br['Nguon_Du_Lieu'])): ?><a href="<?= e($br['Nguon_Du_Lieu']) ?>" target="_blank" rel="noopener"><?= e(mb_substr((string)$br['Nguon_Du_Lieu'], 0, 40)) ?></a><?php else: ?>—<?php endif; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;font-size:12.5px;margin-bottom:10px">
                <label><input type="checkbox" name="confirm_specs" value="1"> Xác nhận đã đối chiếu thông số nguồn chính thức</label>
                <label class="sr-only" for="batchImgMode_<?= (int)$batch['hotel_id'] ?>">Chế độ ảnh phê duyệt hàng loạt</label>
                <select id="batchImgMode_<?= (int)$batch['hotel_id'] ?>" name="image_mode" class="ha-select" style="width:auto;padding:5px 8px;font-size:12px">
                    <option value="default_bookingone">Ảnh mặc định BookingOne</option>
                    <option value="third_party">Ảnh khách sạn bên thứ 3</option>
                </select>
                <label><input type="checkbox" name="confirm_image_rights" value="1"> Xác nhận quyền ảnh bên thứ 3</label>
                <label><input type="checkbox" name="auto_restore_public" value="1" checked> Khôi phục danh mục giới thiệu</label>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <label class="sr-only" for="batchModNote_<?= (int)$batch['hotel_id'] ?>">Ghi chú kiểm duyệt hàng loạt</label>
                <input id="batchModNote_<?= (int)$batch['hotel_id'] ?>" type="text" name="moderation_note" placeholder="Ghi chú kiểm duyệt..." class="ha-input" style="flex:1;min-width:180px">
                <button type="submit" name="decision" value="approve" class="ha-btn ha-btn--primary ha-btn--sm">Phê duyệt hàng loạt</button>
                <button type="submit" name="decision" value="reject" class="ha-btn ha-btn--soft-danger ha-btn--sm">Từ chối hàng loạt</button>
            </div>
        </form>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <!-- ═══ DANH MỤC LOẠI PHÒNG CỦA KHÁCH SẠN ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-bed" style="color:#2563eb;margin-right:6px"></i> Danh mục Loại phòng (<?= count($roomTypes) ?>)</h2>
                <p class="ha-card-sub">Quản lý cấu hình diện tích, sức chứa, nguồn đối chiếu và trạng thái mở bán từng hạng phòng.</p>
            </div>
            <a href="#roomForm" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-plus"></i> Thêm loại phòng</a>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:60px">ID</th>
                        <th>Tên loại phòng &amp; Nguồn</th>
                        <th style="width:90px">Diện tích</th>
                        <th style="width:130px">Sức chứa</th>
                        <th style="width:95px">Số phòng</th>
                        <th style="width:135px">Trạng thái</th>
                        <th class="adm-col-actions" style="width:210px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($roomTypes)): ?>
                    <tr><td colspan="7" style="text-align:center;color:#64748b;padding:18px">Khách sạn chưa có loại phòng nào.</td></tr>
                    <?php else: foreach ($roomTypes as $rt):
                        $hasDeps = ((int)$rt['So_Don_Lien_Quan'] + (int)$rt['So_Lich_Ton'] + (int)$rt['So_Lich_Gia'] + (int)$rt['So_Lich_Su_Gia']) > 0;
                        $rtSt    = (string)($rt['Trang_Thai'] ?? 'active');
                        $isAct   = $rtSt === 'active';
                        $isPend  = $rtSt === 'pending';
                    ?>
                    <tr>
                        <td><strong>#<?= (int)$rt['Ma_Loai_Phong'] ?></strong></td>
                        <td>
                            <strong><?= e($rt['Ten_Loai_Phong']) ?></strong>
                            <div style="color:#64748b;font-size:12px"><?= e((string)($rt['Loai_Giuong'] ?? '')) ?></div>
                            <?php if (!empty($rt['Nguon_Du_Lieu'])): ?>
                            <div style="font-size:11.2px;color:#0369a1;margin-top:2px;word-break:break-word">
                                Nguồn: <?php if (preg_match('#^https?://#i', (string)$rt['Nguon_Du_Lieu'])): ?>
                                <a href="<?= e($rt['Nguon_Du_Lieu']) ?>" target="_blank" rel="noopener"><?= e(mb_substr((string)$rt['Nguon_Du_Lieu'], 0, 52)) ?></a>
                                <?php else: ?><?= e(mb_substr((string)$rt['Nguon_Du_Lieu'], 0, 52)) ?><?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap"><?= number_format((float)$rt['Dien_Tich_M2'], 0) ?> m²</td>
                        <td>
                            <?php
                                $rtCapFit   = boClassifyRoomCapacityFit($rt, 1, 0, 1);
                                $rtCapBadge = boFormatRoomCapacityBadgeVi($rtCapFit, true);
                                $rtToneCss  = $rtCapBadge['tone'] === 'emerald'
                                    ? 'background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0'
                                    : ($rtCapBadge['tone'] === 'amber'
                                        ? 'background:#fffbeb;color:#92400e;border:1px solid #fcd34d'
                                        : 'background:#f1f5f9;color:#475569;border:1px solid #cbd5e1');
                                $rtTierLabel = $rtCapFit['state'] === BO_CAP_VERIFIED_FIT
                                    ? 'Xác thực NL'
                                    : ($rtCapFit['state'] === BO_CAP_CONDITIONAL_FIT ? 'Có điều kiện' : 'Chưa công bố');
                            ?>
                            <div>
                                <span class="ha-badge" style="<?= $rtToneCss ?>;font-size:10.2px;padding:1px 6px"><?= e($rtTierLabel) ?></span>
                            </div>
                            <div style="font-size:11.6px;color:#334155;margin-top:3px"><?= e((string)$rtCapBadge['detail_vi']) ?></div>
                            <?php if (($rt['So_Tre_Em_Toi_Da'] ?? null) === null && $rtCapFit['max_adults'] !== null): ?>
                                <div style="color:#b45309;font-size:11px">TE: Chưa xác minh (hiệu lực 0)</div>
                            <?php elseif (($rt['So_Tre_Em_Toi_Da'] ?? null) !== null && (int)$rt['So_Tre_Em_Toi_Da'] === 0): ?>
                                <div style="color:#64748b;font-size:11px">Không nhận trẻ em (0 TE)</div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= (($rt['So_Luong_Phong'] ?? null) === null || (int)$rt['So_Luong_Phong'] <= 0)
                                ? '<span style="color:#64748b;font-size:11.8px">Chưa XM</span>'
                                : ('<strong>' . (int)$rt['So_Luong_Phong'] . '</strong>') ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('room', $rtSt)
                                : '<span class="ha-badge ha-badge--blue">' . e($rtSt) . '</span>' ?>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&amp;edit_room_id=<?= (int)$rt['Ma_Loai_Phong'] ?>#roomForm"
                                   class="ha-btn ha-btn--outline ha-btn--sm">Sửa</a>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Thao tác <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <?php if ($isPend && $isAdminReviewer): ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="moderate_room_type">
                                            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                            <input type="hidden" name="ma_loai_phong" value="<?= (int)$rt['Ma_Loai_Phong'] ?>">
                                            <input type="hidden" name="decision" value="approve">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem"><i class="fa-solid fa-check"></i> Phê duyệt</button>
                                        </form>
                                        <?php endif; ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="toggle_room_status">
                                            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                            <input type="hidden" name="ma_loai_phong" value="<?= (int)$rt['Ma_Loai_Phong'] ?>">
                                            <input type="hidden" name="new_status" value="<?= $isAct ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem"><i class="fa-solid <?= $isAct ? 'fa-pause' : 'fa-play' ?>"></i> <?= $isAct ? 'Ngừng hoạt động' : 'Mở bán lại' ?></button>
                                        </form>
                                        <?php if (!$hasDeps): ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>" style="margin:0"
                                              data-adm-confirm="Xác nhận xóa loại phòng chưa phát sinh dữ liệu này?">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="delete_room_type">
                                            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                            <input type="hidden" name="ma_loai_phong" value="<?= (int)$rt['Ma_Loai_Phong'] ?>">
                                            <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem"><i class="fa-solid fa-trash-can"></i> Xóa loại phòng</button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ═══ FORM THÊM / SỬA LOẠI PHÒNG ═══ -->
    <?php
        $formSrcRoom = $editingRoom ?: ($prefillRoom ?: []);
        $curRoomSt   = (string)($editingRoom['Trang_Thai'] ?? 'pending');
        $curSource   = (string)($formSrcRoom['Nguon_Du_Lieu'] ?? ($hotelProposal['source_url'] ?? ($selectedHotel['Website_Nguon'] ?? '')));
    ?>
    <section id="roomForm" class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><?= $editingRoom ? ('Chỉnh sửa loại phòng #' . (int)$editingRoom['Ma_Loai_Phong']) : 'Thêm loại phòng mới (Có kiểm duyệt)' ?></h2>
            <?php if ($editingRoom || $prefillRoom): ?>
            <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#roomForm" class="ha-btn ha-btn--soft ha-btn--sm">Làm mới biểu mẫu</a>
            <?php endif; ?>
        </div>

        <?php if ($hotelProposal && !$editingRoom): ?>
        <div class="ha-alert ha-alert--info" style="margin-bottom:12px;flex-direction:column;align-items:stretch">
            <div>
                <strong><i class="fa-solid fa-book-open-reader"></i> Nạp nhanh từ đề xuất nguồn chính thức:</strong>
                <a href="<?= e($hotelProposal['source_url']) ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:700"><?= e($hotelProposal['source_url']) ?></a>
                <span style="color:#475569">(Chỉ nạp vào biểu mẫu — không tự động lưu)</span>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px">
                <?php foreach ($hotelProposal['rooms'] as $pIdx => $pRoom): ?>
                <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&amp;proposal_idx=<?= (int)$pIdx ?>#roomForm" class="ha-btn ha-btn--outline ha-btn--sm">
                    + <?= e($pRoom['name']) ?> (<?= (int)$pRoom['area_m2'] ?>m²)
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>#roomForm" class="adm-detail-auto-grid">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_room_type">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
            <input type="hidden" name="ma_loai_phong" value="<?= (int)($editingRoom['Ma_Loai_Phong'] ?? 0) ?>">

            <div>
                <label class="ha-label" for="admRmTen">Tên loại phòng *</label>
                <input id="admRmTen" type="text" name="ten_loai_phong" required maxlength="150" value="<?= e((string)($formSrcRoom['Ten_Loai_Phong'] ?? '')) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admRmGiuong">Loại giường *</label>
                <input id="admRmGiuong" type="text" name="loai_giuong" required maxlength="150" value="<?= e((string)($formSrcRoom['Loai_Giuong'] ?? '1 giường đôi')) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admRmArea">Diện tích (m²) *</label>
                <input id="admRmArea" type="number" name="dien_tich_m2" step="0.5" min="1" max="2000" required value="<?= e((string)($formSrcRoom['Dien_Tich_M2'] ?? '25')) ?>" class="ha-input">
            </div>
            <?php
                $isRoomGoLiveMode = (($formSrcRoom['Trang_Thai_Mo_Ban'] ?? '') === 'mo_ban');
                $rawFormAdults    = $formSrcRoom['So_Nguoi_Lon_Toi_Da'] ?? null;
                $curFormAdults    = ($rawFormAdults !== null && $rawFormAdults !== '' && (int)$rawFormAdults > 0)
                    ? (string)(int)$rawFormAdults
                    : '';
                $rawFormTotalCap  = $formSrcRoom['Tong_Suc_Chua_Toi_Da'] ?? null;
                $curFormTotalCap  = ($rawFormTotalCap !== null && $rawFormTotalCap !== '' && (int)$rawFormTotalCap > 0)
                    ? (string)(int)$rawFormTotalCap
                    : '';
            ?>
            <div>
                <label class="ha-label" for="admRmAdults">Người lớn tối đa <?= $isRoomGoLiveMode ? '*' : '(tùy chọn · phòng tham khảo)' ?></label>
                <input id="admRmAdults" type="number" name="so_nguoi_lon_toi_da" min="1" max="20"
                       <?= $isRoomGoLiveMode ? 'required' : '' ?>
                       placeholder="Để trống = Chưa tách giới hạn NL"
                       value="<?= e($curFormAdults) ?>" class="ha-input">
                <?php if (!$isRoomGoLiveMode): ?>
                <div style="font-size:11px;color:#64748b;margin-top:3px">Chỉ bắt buộc (&gt; 0) khi chuyển sang Mở bán (<code>mo_ban</code>); để trống giữ nguyên <code>NULL</code>.</div>
                <?php endif; ?>
            </div>
            <div>
                <label class="ha-label" for="admRmTotalCap">Tổng sức chứa tối đa (tùy chọn)</label>
                <input id="admRmTotalCap" type="number" name="tong_suc_chua_toi_da" min="1" max="30"
                       placeholder="Để trống nếu chưa công bố"
                       value="<?= e($curFormTotalCap) ?>" class="ha-input">
                <div style="font-size:11px;color:#64748b;margin-top:3px">Dùng cho phòng chỉ công bố tổng khách tối đa (<code>CONDITIONAL_FIT</code>) hoặc ràng buộc tổng NL+TE.</div>
            </div>
            <?php
                $rawFormChild = $formSrcRoom['So_Tre_Em_Toi_Da'] ?? null;
                if ($rawFormChild === null || $rawFormChild === '') {
                    $curChildPolicy = 'unverified'; $curChildCount = '';
                } elseif ((int)$rawFormChild === 0) {
                    $curChildPolicy = 'not_allowed'; $curChildCount = '0';
                } else {
                    $curChildPolicy = 'verified'; $curChildCount = (string)(int)$rawFormChild;
                }
                $rawFormQty = $formSrcRoom['So_Luong_Phong'] ?? null;
                $curPhysQty = ($rawFormQty !== null && (int)$rawFormQty > 0) ? (string)(int)$rawFormQty : '';
            ?>
            <div>
                <label class="ha-label" for="selChildPolicy">Chính sách trẻ em *</label>
                <select name="chinh_sach_tre_em" id="selChildPolicy" class="ha-select">
                    <option value="unverified" <?= $curChildPolicy === 'unverified' ? 'selected' : '' ?>>Chưa xác minh</option>
                    <option value="not_allowed" <?= $curChildPolicy === 'not_allowed' ? 'selected' : '' ?>>Không cho phép trẻ em</option>
                    <option value="verified" <?= $curChildPolicy === 'verified' ? 'selected' : '' ?>>Đã xác minh số trẻ em tối đa</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="inpChildMax">Số trẻ em tối đa</label>
                <input type="number" id="inpChildMax" name="so_tre_em_toi_da" min="1" max="15" placeholder="Nhập khi đã xác minh"
                       value="<?= e($curChildPolicy === 'verified' ? $curChildCount : '') ?>" <?= $curChildPolicy !== 'verified' ? 'disabled' : '' ?> class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admRmQty">Số phòng vật lý (tùy chọn)</label>
                <input id="admRmQty" type="number" name="so_luong_phong" min="1" max="500" placeholder="Để trống = Chưa xác minh" value="<?= e($curPhysQty) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="admRmStatus">Trạng thái kiểm duyệt</label>
                <select id="admRmStatus" name="trang_thai" class="ha-select">
                    <option value="pending" <?= $curRoomSt === 'pending' ? 'selected' : '' ?>>Chờ kiểm duyệt</option>
                    <option value="active" <?= $curRoomSt === 'active' ? 'selected' : '' ?>>Phê duyệt hiển thị</option>
                    <option value="inactive" <?= $curRoomSt === 'inactive' ? 'selected' : '' ?>>Ngừng hoạt động</option>
                </select>
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="admRmSrc">Nguồn đối chiếu dữ liệu *</label>
                <input id="admRmSrc" type="text" name="nguon_du_lieu" <?= !$editingRoom ? 'required' : '' ?> maxlength="500" value="<?= e($curSource) ?>" class="ha-input">
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="admRmDesc">Mô tả ngắn</label>
                <input id="admRmDesc" type="text" name="mo_ta_ngan" maxlength="500" value="<?= e((string)($formSrcRoom['Mo_Ta_Ngan'] ?? '')) ?>" class="ha-input">
            </div>
            <div style="grid-column:1 / -1">
                <label class="ha-label" for="selRoomImgMode">Chế độ hình ảnh loại phòng</label>
                <select name="che_do_hinh_anh" id="selRoomImgMode" class="ha-select">
                    <option value="default_system" selected>Dùng ảnh mặc định hợp lệ của BookingOne</option>
                    <option value="custom_licensed">Gắn ảnh khách sạn riêng lưu nội bộ (cần xác nhận quyền sử dụng)</option>
                </select>
                <div id="customImgRightsBox" style="display:none;margin-top:8px;padding:10px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px">
                    <label class="ha-label" for="admRmCustomImg">Đường dẫn ảnh nội bộ đã cấp phép *</label>
                    <input id="admRmCustomImg" type="text" name="duong_dan_anh_rieng" maxlength="255" placeholder="VD: assets/images/rooms/licensed_hotel_room.jpg" class="ha-input" style="margin-bottom:8px">
                    <label style="display:flex;align-items:flex-start;gap:8px;font-size:12.8px;color:#92400e;cursor:pointer">
                        <input type="checkbox" id="cbImgRights" name="xac_nhan_quyen_hinh_anh" value="1" style="margin-top:3px">
                        <span>Tôi xác nhận có quyền sử dụng hợp pháp đối với hình ảnh khách sạn riêng ở trên.</span>
                    </label>
                </div>
            </div>
            <div style="grid-column:1 / -1;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px">
                <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;color:#334155;cursor:pointer">
                    <input type="checkbox" name="xac_nhan_thong_so" value="1" <?= (!$editingRoom || $curRoomSt === 'pending') ? 'required' : 'checked' ?> style="margin-top:3px">
                    <span>Tôi đã đối chiếu nguồn dữ liệu và chủ động xác nhận chính xác Tên loại phòng, Diện tích, Loại giường và Sức chứa.</span>
                </label>
            </div>
            <div style="grid-column:1 / -1;display:flex;justify-content:flex-end">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> <?= $editingRoom ? 'Cập nhật loại phòng' : 'Xác nhận &amp; Lưu loại phòng' ?></button>
            </div>
        </form>
    </section>

    <!-- ═══ NHẬT KÝ BỔ SUNG & KIỂM DUYỆT LOẠI PHÒNG ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i> Nhật ký Bổ sung &amp; Kiểm duyệt Loại phòng (#<?= (int)$selectedHotelId ?>)</h2>
        </div>
        <?php if (empty($roomModLogs)): ?>
            <p class="ha-card-sub">Chưa có nhật ký bổ sung hoặc kiểm duyệt loại phòng cho khách sạn này.</p>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Loại phòng</th>
                        <th>Hành động</th>
                        <th>Trạng thái</th>
                        <th>Người thực hiện</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($roomModLogs as $ml): ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)$ml['Ngay_Thuc_Hien'])) ?></td>
                        <td><strong>#<?= (int)$ml['Ma_Loai_Phong'] ?> · <?= e($ml['Ten_Loai_Phong']) ?></strong></td>
                        <td><span class="ha-badge ha-badge--blue"><?= e($ml['Hanh_Dong']) ?></span></td>
                        <td>
                            <?= $ml['Trang_Thai_Truoc'] ? (function_exists('admRenderStatusBadge') ? admRenderStatusBadge('room', (string)$ml['Trang_Thai_Truoc']) : e((string)$ml['Trang_Thai_Truoc'])) : '—' ?>
                            →
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('room', (string)$ml['Trang_Thai_Sau']) : e((string)$ml['Trang_Thai_Sau']) ?>
                        </td>
                        <td><?= e((string)($ml['Ten_Nguoi_Thuc_Hien'] ?: ('#' . (int)$ml['Ma_Nguoi_Thuc_Hien']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<!-- [BC173 / WR-ADM-003] Modal Thêm mới Khách sạn (Admin Tổng) -->
<div class="ha-modal-backdrop" id="admCreateHotelModal" role="dialog" aria-modal="true" aria-labelledby="admCreateHotelTitle">
    <div class="ha-modal" style="max-width:660px">
        <div class="ha-modal-head">
            <h3 id="admCreateHotelTitle"><i class="fa-solid fa-hotel" style="color:#0284c7;margin-right:6px"></i>Thêm mới khách sạn (Admin Tổng)</h3>
            <button type="button" class="ha-modal-close" data-adm-modal-close="admCreateHotelModal" aria-label="Đóng">&times;</button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="create_hotel_admin">
            <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="admNewHotelName">Tên khách sạn *</label>
                    <input id="admNewHotelName" type="text" name="ten_khach_san" required minlength="3" maxlength="200" class="ha-input" placeholder="VD: BookingOne Heritage Hotel &amp; Spa">
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelTinh">Tỉnh / Thành phố *</label>
                    <select id="admNewHotelTinh" name="ma_tinh_thanh" required class="ha-select">
                        <option value="">-- Chọn tỉnh / thành phố --</option>
                        <?php foreach ($tinhList as $tOpt): ?>
                        <option value="<?= (int)$tOpt['Ma_Tinh_Thanh'] ?>"><?= e((string)$tOpt['Ten_Tinh_Thanh']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelPartner">Đối tác sở hữu</label>
                    <select id="admNewHotelPartner" name="ma_doi_tac" class="ha-select">
                        <option value="0">Chưa gắn đối tác (nội bộ / tham khảo)</option>
                        <?php foreach ($partnersAll as $ptOpt): ?>
                        <option value="<?= (int)$ptOpt['Ma_Doi_Tac'] ?>">#<?= (int)$ptOpt['Ma_Doi_Tac'] ?> · <?= e((string)$ptOpt['Ten_Doi_Tac']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelType">Loại hình lưu trú</label>
                    <select id="admNewHotelType" name="loai_hinh" class="ha-select">
                        <?php foreach (['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ', 'Hostel'] as $_lhOpt): ?>
                        <option value="<?= e($_lhOpt) ?>"><?= e($_lhOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelStars">Hạng sao (1–5)</label>
                    <input id="admNewHotelStars" type="number" name="so_sao" min="1" max="5" value="4" class="ha-input">
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="admNewHotelAddr">Địa chỉ đầy đủ *</label>
                    <input id="admNewHotelAddr" type="text" name="dia_chi" required minlength="5" maxlength="255" class="ha-input" placeholder="Số nhà, tên đường, phường/xã, quận/huyện...">
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelLat">Vĩ độ (tùy chọn)</label>
                    <input id="admNewHotelLat" type="text" name="vi_do" class="ha-input" placeholder="VD: 10.776900">
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelLng">Kinh độ (tùy chọn)</label>
                    <input id="admNewHotelLng" type="text" name="kinh_do" class="ha-input" placeholder="VD: 106.700900">
                </div>
                <div>
                    <label class="ha-label" for="admNewHotelStatus">Trạng thái khởi tạo</label>
                    <select id="admNewHotelStatus" name="trang_thai" class="ha-select">
                        <option value="pending" selected>Chờ kiểm duyệt (khuyến nghị)</option>
                        <option value="reference">Hồ sơ tham khảo</option>
                        <option value="inactive">Tạm ngưng</option>
                        <option value="active">Đang mở bán</option>
                    </select>
                </div>
                <div style="display:flex;align-items:flex-end;padding-bottom:6px">
                    <label style="display:inline-flex;align-items:center;gap:7px;font-size:12.6px;font-weight:600;color:#334155;cursor:pointer">
                        <input type="checkbox" name="assign_partner_owner" value="1" checked>
                        <span>Tự động phân công cho chủ tài khoản đối tác</span>
                    </label>
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="admNewHotelDesc">Mô tả ngắn</label>
                    <textarea id="admNewHotelDesc" name="mo_ta_ngan" rows="2" maxlength="500" class="ha-textarea" placeholder="Giới thiệu ngắn gọn về cơ sở lưu trú..."></textarea>
                </div>
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft" data-adm-modal-close="admCreateHotelModal">Hủy</button>
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-plus"></i> Tạo mới khách sạn</button>
            </div>
        </form>
    </div>
</div>

<?php if ($selectedHotel): ?>
<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/../../assets/vendor/maplibre/maplibre-gl.css') ?>">
<script src="<?= asset('assets/vendor/maplibre/maplibre-gl.js') ?>?v=<?= filemtime(__DIR__ . '/../../assets/vendor/maplibre/maplibre-gl.js') ?>"></script>
<script src="<?= asset('assets/js/bookingone-map.js') ?>?v=<?= filemtime(__DIR__ . '/../../assets/js/bookingone-map.js') ?>"></script>
<script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
document.addEventListener('DOMContentLoaded', function () {
    if (window.BookingOneMap && document.getElementById('admHotelMapPicker')) {
        window.BookingOneMap.initCoordinatePicker({
            mapId: 'admHotelMapPicker',
            latInputId: 'admInputViDo',
            lngInputId: 'admInputKinhDo',
            statusId: 'admMapPickerStatus',
            boundaryUrl: '<?= asset('assets/data/vietnam-boundary.geojson') ?>?v=<?= filemtime(__DIR__ . '/../../assets/data/vietnam-boundary.geojson') ?>',
            provincesUrl: '<?= asset('assets/data/vietnam-provinces.json') ?>?v=<?= filemtime(__DIR__ . '/../../assets/data/vietnam-provinces.json') ?>'
        });
    }

    var selDepMode = document.getElementById('selDepMode');
    if (selDepMode) {
        var syncDepModeFields = function () {
            var m = selDepMode.value;
            var wrapPct = document.getElementById('wrapDepPct');
            var wrapFix = document.getElementById('wrapDepFixed');
            if (wrapPct) wrapPct.style.display = (m === 'deposit_percent' ? 'block' : 'none');
            if (wrapFix) wrapFix.style.display = (m === 'deposit_fixed' ? 'block' : 'none');
        };
        selDepMode.addEventListener('change', syncDepModeFields);
    }

    document.querySelectorAll('[data-adm-amenity-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var checked = (btn.getAttribute('data-adm-amenity-toggle') === 'all');
            document.querySelectorAll('#hotelAmenitiesPolicyCard input[name="tien_nghi_ids[]"]').forEach(function (cb) {
                cb.checked = checked;
            });
        });
    });

    var selChildPolicy = document.getElementById('selChildPolicy');
    if (selChildPolicy) {
        selChildPolicy.addEventListener('change', function () {
            var inp = document.getElementById('inpChildMax');
            if (inp) {
                var isVerified = (selChildPolicy.value === 'verified');
                inp.disabled = !isVerified;
                if (!isVerified) inp.value = '';
            }
        });
    }

    var selRoomImgMode = document.getElementById('selRoomImgMode');
    if (selRoomImgMode) {
        selRoomImgMode.addEventListener('change', function () {
            var isCustom = (selRoomImgMode.value === 'custom_licensed');
            var box = document.getElementById('customImgRightsBox');
            var cb = document.getElementById('cbImgRights');
            if (box) box.style.display = (isCustom ? 'block' : 'none');
            if (cb) {
                cb.required = isCustom;
                if (!isCustom) cb.checked = false;
            }
        });
    }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
