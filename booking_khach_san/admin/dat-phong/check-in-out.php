<?php
/**
 * [BC157 + BC158] admin/dat-phong/check-in-out.php
 * Màn hình lễ tân Check-in / Check-out chuyên biệt cho Hotel Admin (theo Hình 5.18 Nhóm 9).
 * Tái sử dụng 100% transitionManagedBookingStatus(), executeNoShowHandling(), releaseManagedExpiredBookingHoldById()
 * cùng bộ kiểm soát ngày/công nợ evaluateBookingLifecycleState() và ha-ui-helpers.php.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/booking-management-functions.php';
require_once __DIR__ . '/../../includes/booking-ops-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/physical-room-functions.php')) {
    require_once __DIR__ . '/../../includes/physical-room-functions.php';
}
if (is_file(__DIR__ . '/../../includes/service-functions.php')) {
    require_once __DIR__ . '/../../includes/service-functions.php';
}
if (is_file(__DIR__ . '/../../includes/rate-limit-functions.php')) {
    require_once __DIR__ . '/../../includes/rate-limit-functions.php';
}
if (is_file(__DIR__ . '/../../includes/data-scope-functions.php')) {
    require_once __DIR__ . '/../../includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$manageableHotels = getManageableHotelsForPartner($db, $userId, $userRole);
$allowedHotelMap  = [];
foreach ($manageableHotels as $_mh) {
    $allowedHotelMap[(int)$_mh['Ma_Khach_San']] = true;
}
$activeScopeHid = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;

// [BC172 Wave 4 / WR-HA-019] Defensive schema checks for additive front-desk tables
$hasIncidentalTable = false;
$hasStayLogTable    = false;
try {
    $hasIncidentalTable = (bool)$db->query("SHOW TABLES LIKE 'CHI_PHI_PHAT_SINH_LUUTRU'")->fetchColumn();
    $hasStayLogTable    = (bool)$db->query("SHOW TABLES LIKE 'LICHSU_LUUTRU'")->fetchColumn();
} catch (Throwable $tblErr) {
    $hasIncidentalTable = false;
    $hasStayLogTable    = false;
}

if (!function_exists('boCicoRecordStayHistory')) {
    function boCicoRecordStayHistory(
        PDO $db,
        bool $hasStayLogTable,
        int $bookingId,
        int $hotelId,
        string $hanhDong,
        string $soPhongThucTe,
        string $ghiChu,
        int $actorId
    ): void {
        if (!$hasStayLogTable || $bookingId <= 0 || $hotelId <= 0 || $actorId <= 0) {
            return;
        }
        $cleanAction = mb_substr(trim($hanhDong), 0, 40, 'UTF-8');
        $cleanRoom   = mb_substr(trim($soPhongThucTe), 0, 40, 'UTF-8');
        $cleanNote   = mb_substr(trim($ghiChu), 0, 500, 'UTF-8');
        try {
            $stIns = $db->prepare("
                INSERT INTO LICHSU_LUUTRU (
                    Ma_Dat_Phong, Ma_Khach_San, Hanh_Dong, So_Phong_Thuc_Te, Ghi_Chu, Ma_Nguoi_Thuc_Hien, Thoi_Gian
                ) VALUES (
                    :bid, :hid, :act, :room_no, :note, :uid, NOW()
                )
            ");
            $stIns->execute([
                ':bid'     => $bookingId,
                ':hid'     => $hotelId,
                ':act'     => $cleanAction !== '' ? $cleanAction : 'update',
                ':room_no' => $cleanRoom !== '' ? $cleanRoom : null,
                ':note'    => $cleanNote !== '' ? $cleanNote : null,
                ':uid'     => $actorId,
            ]);
        } catch (Throwable $logErr) {
            error_log('[WR-HA-019] LICHSU_LUUTRU insert skipped: ' . $logErr->getMessage());
        }
    }
}

if (!function_exists('boCicoGetStayActionMeta')) {
    function boCicoGetStayActionMeta(string $action): array
    {
        return match (strtolower(trim($action))) {
            'pre_assign'          => ['label' => 'Phân phòng trước',   'badge_class' => 'ha-badge--blue',   'icon' => 'fa-bookmark'],
            'pre_assign_released' => ['label' => 'Hủy phân phòng',     'badge_class' => 'ha-badge--slate',  'icon' => 'fa-bookmark'],
            'check_in'            => ['label' => 'Nhận phòng',         'badge_class' => 'ha-badge--purple', 'icon' => 'fa-right-to-bracket'],
            'check_out'           => ['label' => 'Trả phòng',          'badge_class' => 'ha-badge--green',  'icon' => 'fa-right-from-bracket'],
            'room_change'         => ['label' => 'Chuyển phòng',       'badge_class' => 'ha-badge--blue',   'icon' => 'fa-arrows-left-right'],
            'in_stay_service'     => ['label' => 'Dịch vụ lưu trú',    'badge_class' => 'ha-badge--blue',   'icon' => 'fa-concierge-bell'],
            'incidental_add'      => ['label' => 'Thêm phụ thu',       'badge_class' => 'ha-badge--amber',  'icon' => 'fa-receipt'],
            'incidental_status'   => ['label' => 'Đổi TT phụ thu',     'badge_class' => 'ha-badge--amber',  'icon' => 'fa-money-check-dollar'],
            'incidental_edit'     => ['label' => 'Sửa phụ thu',        'badge_class' => 'ha-badge--amber',  'icon' => 'fa-pen-to-square'],
            'incidental_void'     => ['label' => 'Hủy khoản phụ thu',  'badge_class' => 'ha-badge--red',    'icon' => 'fa-ban'],
            'no_show'             => ['label' => 'Khách không đến',    'badge_class' => 'ha-badge--red',    'icon' => 'fa-user-slash'],
            default               => ['label' => 'Cập nhật lưu trú',   'badge_class' => 'ha-badge--slate',  'icon' => 'fa-clock-rotate-left'],
        };
    }
}

if (!function_exists('boCicoAuditIncidentalMutation')) {
    /**
     * [BC178 PMS-BUG-11 + PMS-BUG-13a] Ghi song song cả LICHSU_LUUTRU và SECURITY_AUDIT_LOG
     * cho mọi thao tác tạo / đổi trạng thái / chỉnh sửa / hủy khoản CHI_PHI_PHAT_SINH_LUUTRU.
     */
    function boCicoAuditIncidentalMutation(
        PDO $db,
        bool $hasStayLogTable,
        int $bookingId,
        int $hotelId,
        string $stayAction,
        string $auditEvent,
        string $detail,
        int $actorId,
        string $actorRole,
        string $severity = 'info'
    ): void {
        $roomNosText = '';
        try {
            if ((bool)$db->query("SHOW TABLES LIKE 'PHAN_PHONG_LUUTRU'")->fetchColumn()) {
                $stRm = $db->prepare("
                    SELECT GROUP_CONCAT(p.So_Phong ORDER BY p.So_Phong ASC SEPARATOR ', ')
                    FROM   PHAN_PHONG_LUUTRU ppl
                    JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
                    WHERE  ppl.Ma_Dat_Phong = :bid AND ppl.Trang_Thai IN ('dang_o', 'dang_gan')
                ");
                $stRm->execute([':bid' => $bookingId]);
                $roomNosText = trim((string)($stRm->fetchColumn() ?: ''));
            }
        } catch (Throwable $e) {
            $roomNosText = '';
        }

        boCicoRecordStayHistory($db, $hasStayLogTable, $bookingId, $hotelId, $stayAction, $roomNosText, $detail, $actorId);

        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit(
                $db,
                $auditEvent,
                $severity,
                $actorId > 0 ? $actorId : null,
                $actorRole !== '' ? $actorRole : null,
                mb_substr('Booking #' . $bookingId . ' (Hotel #' . $hotelId . ') | ' . $detail, 0, 500, 'UTF-8')
            );
        }
    }
}

if (!function_exists('boCicoGetIncidentalStatusMeta')) {
    function boCicoGetIncidentalStatusMeta(string $status, string $moTa = ''): array
    {
        if (str_starts_with(trim($moTa), '[ĐÃ HỦY]')) {
            return ['label' => 'Đã hủy', 'badge_class' => 'ha-badge--red'];
        }
        return match (strtolower(trim($status))) {
            'da_thanh_toan'   => ['label' => 'Đã thanh toán',   'badge_class' => 'ha-badge--green'],
            'mien_phi'        => ['label' => 'Miễn phí',        'badge_class' => 'ha-badge--slate'],
            'da_huy'          => ['label' => 'Đã hủy',          'badge_class' => 'ha-badge--red'],
            default           => ['label' => 'Chưa thanh toán', 'badge_class' => 'ha-badge--amber'],
        };
    }
}

if (!function_exists('boCicoFormatIncidentalStatusLabel')) {
    function boCicoFormatIncidentalStatusLabel(string $status, string $moTa = ''): string
    {
        return (string)boCicoGetIncidentalStatusMeta($status, $moTa)['label'];
    }
}

if (!function_exists('boCicoParseMoneyInput')) {
    function boCicoParseMoneyInput(string $raw): float
    {
        $clean = trim($raw);
        if ($clean === '') {
            return 0.0;
        }
        $clean = str_replace(['₫', 'VND', 'vnd', ' '], '', $clean);
        if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $clean)) {
            $clean = str_replace(['.', ','], '', $clean);
        } else {
            $clean = str_replace(',', '', $clean);
        }
        return is_numeric($clean) ? round((float)$clean, 2) : 0.0;
    }
}

$rawHotelId = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
if ($rawHotelId > 0 && !isset($allowedHotelMap[$rawHotelId])) {
    renderBookingOne403Page('Bạn không có quyền truy cập màn hình Check-in / Check-out của khách sạn #' . $rawHotelId . '.', BASE_URL . 'admin/dat-phong/check-in-out.php', 'Quay về Check-in / Check-out');
}

// [BC173 / WR-HA-002] Enforce Hotel Manager PIN gate when explicitly enabled on hotel (default Yeu_Cau_PIN_Quan_Ly = 0)
if ($userRole === 'hotel_admin' && $rawHotelId > 0 && function_exists('boRequireHotelManagerPinOrRedirect')) {
    $cicoScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $cicoCurUrl = !empty($_SERVER['HTTP_HOST'])
        ? ($cicoScheme . '://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? ''))
        : (BASE_URL . 'admin/dat-phong/check-in-out.php?hotel_id=' . $rawHotelId);
    boRequireHotelManagerPinOrRedirect($db, $rawHotelId, $cicoCurUrl);
}

$hasPhysicalRoomTables = function_exists('boPhysicalRoomTablesExist') ? boPhysicalRoomTablesExist($db) : false;

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $actionError = 'Mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $act = trim((string)($_POST['action'] ?? ''));
        if ($act === 'transition_status') {
            $target        = trim((string)($_POST['target_status'] ?? ''));
            $postBookingId = (int)($_POST['booking_id'] ?? 0);
            $soPhongThucTe = mb_substr(trim((string)($_POST['so_phong_thuc_te'] ?? '')), 0, 40, 'UTF-8');
            $ghiChuLeTan   = mb_substr(trim((string)($_POST['ghi_chu_le_tan'] ?? '')), 0, 200, 'UTF-8');
            if (!in_array($target, ['da_nhan_phong', 'da_tra_phong'], true)) {
                http_response_code(400);
                $actionError = 'Màn hình Check-in / Check-out chỉ hỗ trợ chuyển trạng thái Nhận phòng hoặc Trả phòng.';
            } elseif ($target === 'da_nhan_phong' && function_exists('boAssignPhysicalRoomsAtCheckIn')) {
                $assignRoomsPost = (isset($_POST['assign_rooms']) && is_array($_POST['assign_rooms'])) ? $_POST['assign_rooms'] : [];
                $res = boAssignPhysicalRoomsAtCheckIn(
                    $db,
                    $postBookingId,
                    $assignRoomsPost,
                    $userId,
                    $userRole,
                    $soPhongThucTe,
                    $ghiChuLeTan,
                    true
                );
                if (!empty($res['success'])) {
                    $actionSuccess = (string)$res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = (string)($res['message'] ?? 'Không thể hoàn tất thủ tục Check-in.');
                }
            } elseif ($target === 'da_tra_phong' && function_exists('boReleasePhysicalRoomsOnCheckOut')) {
                $res = boReleasePhysicalRoomsOnCheckOut(
                    $db,
                    $postBookingId,
                    $userId,
                    $userRole,
                    $soPhongThucTe,
                    $ghiChuLeTan,
                    true,
                    [
                        'confirm_unpaid_incidentals' => !empty($_POST['confirm_unpaid_incidentals']),
                    ]
                );
                if (!empty($res['success'])) {
                    $actionSuccess = (string)$res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = (string)($res['message'] ?? 'Không thể hoàn tất thủ tục Check-out.');
                }
            } else {
                $noteForTransition = $ghiChuLeTan;
                if ($soPhongThucTe !== '') {
                    $roomTag = 'Phòng ' . $soPhongThucTe;
                    $noteForTransition = $noteForTransition !== '' ? ($roomTag . ' · ' . $noteForTransition) : $roomTag;
                }
                $res = transitionManagedBookingStatus(
                    $db,
                    $userId,
                    $userRole,
                    $postBookingId,
                    $target,
                    '',
                    $noteForTransition
                );
                if (!empty($res['success'])) {
                    $actionSuccess = $res['message'];
                    if ($hasStayLogTable && $postBookingId > 0) {
                        $stBkHid = $db->prepare('SELECT Ma_Khach_San FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
                        $stBkHid->execute([':id' => $postBookingId]);
                        $bkHid = (int)$stBkHid->fetchColumn();
                        if ($bkHid > 0) {
                            $permCheck = userCanManageHotel($db, $userId, $userRole, $bkHid);
                            if (!empty($permCheck['allowed'])) {
                                boCicoRecordStayHistory(
                                    $db,
                                    $hasStayLogTable,
                                    $postBookingId,
                                    $bkHid,
                                    $target === 'da_nhan_phong' ? 'check_in' : 'check_out',
                                    $soPhongThucTe,
                                    $ghiChuLeTan !== ''
                                        ? $ghiChuLeTan
                                        : ($target === 'da_nhan_phong' ? 'Lễ tân xác nhận nhận phòng' : 'Lễ tân xác nhận hoàn tất trả phòng'),
                                    $userId
                                );
                            }
                        }
                    }
                    if ($soPhongThucTe !== '') {
                        $actionSuccess .= ' (Phòng thực tế: ' . $soPhongThucTe . ')';
                    }
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể cập nhật trạng thái nhận/trả phòng.';
                }
            }
        } elseif ($act === 'pre_assign_physical_room') {
            if (!function_exists('boPreAssignPhysicalRoomsForBooking')) {
                http_response_code(503);
                $actionError = 'Tính năng phân phòng trước Check-in chưa sẵn sàng.';
            } else {
                $preAssignPost = (isset($_POST['pre_assign_rooms']) && is_array($_POST['pre_assign_rooms'])) ? $_POST['pre_assign_rooms'] : [];
                $res = boPreAssignPhysicalRoomsForBooking(
                    $db,
                    (int)($_POST['booking_id'] ?? 0),
                    $preAssignPost,
                    $userId,
                    $userRole,
                    trim((string)($_POST['pre_assign_note'] ?? '')),
                    true
                );
                if (!empty($res['success'])) {
                    $actionSuccess = (string)$res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = (string)($res['message'] ?? 'Không thể phân phòng trước Check-in.');
                }
            }
        } elseif ($act === 'add_instay_catalog_service') {
            if (!function_exists('boAddInStayCatalogService')) {
                http_response_code(503);
                $actionError = 'Tính năng thêm dịch vụ danh mục khách sạn chưa sẵn sàng.';
            } else {
                $res = boAddInStayCatalogService(
                    $db,
                    (int)($_POST['booking_id'] ?? 0),
                    (int)($_POST['service_id'] ?? 0),
                    max(1, (int)($_POST['quantity'] ?? 1)),
                    $userId,
                    $userRole,
                    trim((string)($_POST['trang_thai'] ?? 'chua_thanh_toan')),
                    trim((string)($_POST['service_note'] ?? ''))
                );
                if (!empty($res['success'])) {
                    $actionSuccess = (string)$res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = (string)($res['message'] ?? 'Không thể ghi nhận dịch vụ phát sinh.');
                }
            }
        } elseif ($act === 'transfer_physical_room') {
            if (!function_exists('boTransferPhysicalRoomDuringStay')) {
                http_response_code(503);
                $actionError = 'Tính năng chuyển phòng vật lý chưa sẵn sàng.';
            } else {
                $res = boTransferPhysicalRoomDuringStay(
                    $db,
                    (int)($_POST['booking_id'] ?? 0),
                    (int)($_POST['old_room_id'] ?? 0),
                    (int)($_POST['new_room_id'] ?? 0),
                    trim((string)($_POST['transfer_reason'] ?? '')),
                    $userId,
                    $userRole,
                    !empty($_POST['allow_upgrade'])
                );
                if (!empty($res['success'])) {
                    $actionSuccess = (string)$res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = (string)($res['message'] ?? 'Không thể thực hiện chuyển phòng.');
                }
            }
        } elseif ($act === 'mark_room_ready') {
            if (!function_exists('boMarkPhysicalRoomHousekeepingReady')) {
                http_response_code(503);
                $actionError = 'Tính năng cập nhật trạng thái dọn phòng chưa sẵn sàng.';
            } else {
                $res = boMarkPhysicalRoomHousekeepingReady(
                    $db,
                    $userId,
                    $userRole,
                    (int)($_POST['ma_phong'] ?? 0),
                    'Lễ tân xác nhận buồng phòng đã dọn xong'
                );
                if (!empty($res['success'])) {
                    $actionSuccess = (string)$res['message'];
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = (string)($res['message'] ?? 'Không thể cập nhật trạng thái sẵn sàng của phòng.');
                }
            }
        } elseif ($act === 'mark_no_show') {
            $postBookingId = (int)($_POST['booking_id'] ?? 0);
            $lyDoNoShow    = trim((string)($_POST['ly_do_no_show'] ?? 'Khách không đến nhận phòng'));
            $soPhongThucTe = mb_substr(trim((string)($_POST['so_phong_thuc_te'] ?? '')), 0, 40, 'UTF-8');
            $res = executeNoShowHandling($db, $userId, $userRole, $postBookingId, $lyDoNoShow);
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
                if ($hasStayLogTable && $postBookingId > 0) {
                    $stBkHid = $db->prepare('SELECT Ma_Khach_San FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
                    $stBkHid->execute([':id' => $postBookingId]);
                    $bkHid = (int)$stBkHid->fetchColumn();
                    if ($bkHid > 0) {
                        $permCheck = userCanManageHotel($db, $userId, $userRole, $bkHid);
                        if (!empty($permCheck['allowed'])) {
                            boCicoRecordStayHistory(
                                $db,
                                $hasStayLogTable,
                                $postBookingId,
                                $bkHid,
                                'no_show',
                                $soPhongThucTe,
                                $lyDoNoShow !== '' ? $lyDoNoShow : 'Khách không đến nhận phòng theo lịch',
                                $userId
                            );
                        }
                    }
                }
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể xử lý No-Show.';
            }
        } elseif ($act === 'release_expired_hold') {
            $res = releaseManagedExpiredBookingHoldById($db, $userId, $userRole, (int)($_POST['booking_id'] ?? 0));
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể giải phóng giữ chỗ quá hạn.';
            }
        } elseif ($act === 'add_incidental_charge') {
            if (!$hasIncidentalTable) {
                http_response_code(503);
                $actionError = 'Tính năng chi phí phát sinh lưu trú chưa sẵn sàng trên cơ sở dữ liệu.';
            } else {
                $postBookingId = (int)($_POST['booking_id'] ?? 0);
                $categoryRaw   = trim((string)($_POST['incidental_category'] ?? ''));
                // [BC178 PMS-BUG-11] Added explicit 'Phụ thu trả phòng muộn' category
                $allowedCats   = ['Minibar', 'Giặt ủi', 'Giường phụ', 'Phụ thu trả phòng muộn', 'Hư hỏng', 'Dịch vụ khác'];
                $categorySafe  = in_array($categoryRaw, $allowedCats, true) ? $categoryRaw : '';
                $moTaInput     = trim((string)($_POST['mo_ta'] ?? ''));
                $soTien        = boCicoParseMoneyInput((string)($_POST['so_tien'] ?? ''));
                $initStatus    = trim((string)($_POST['trang_thai'] ?? 'chua_thanh_toan'));
                if (!in_array($initStatus, ['chua_thanh_toan', 'da_thanh_toan', 'mien_phi'], true)) {
                    $initStatus = 'chua_thanh_toan';
                }

                if ($categorySafe !== '' && $categorySafe !== 'Dịch vụ khác') {
                    $moTaFinal = $moTaInput !== '' ? ($categorySafe . ' — ' . $moTaInput) : $categorySafe;
                } else {
                    $moTaFinal = $moTaInput;
                }
                $moTaFinal = mb_substr(trim($moTaFinal), 0, 255, 'UTF-8');

                if ($postBookingId <= 0) {
                    http_response_code(400);
                    $actionError = 'Mã đơn đặt phòng không hợp lệ.';
                } elseif (mb_strlen($moTaFinal, 'UTF-8') < 2) {
                    http_response_code(400);
                    $actionError = 'Vui lòng chọn loại phụ thu hoặc nhập mô tả chi phí phát sinh (tối thiểu 2 ký tự).';
                } elseif ($soTien <= 0.0 || $soTien > 1000000000.0) {
                    http_response_code(400);
                    $actionError = 'Số tiền chi phí phát sinh phải lớn hơn 0 ₫ và nằm trong giới hạn hợp lệ.';
                } else {
                    $stBk = $db->prepare('SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Khach_San, Trang_Thai_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
                    $stBk->execute([':id' => $postBookingId]);
                    $bkTarget = $stBk->fetch(PDO::FETCH_ASSOC);
                    if (!$bkTarget) {
                        http_response_code(404);
                        $actionError = 'Không tìm thấy đơn đặt phòng.';
                    } else {
                        $perm = userCanManageHotel($db, $userId, $userRole, (int)$bkTarget['Ma_Khach_San']);
                        if (empty($perm['allowed'])) {
                            http_response_code((int)($perm['http_status'] ?? 403));
                            $actionError = (string)($perm['message'] ?? 'Bạn không có quyền thêm chi phí phát sinh cho khách sạn này.');
                        } elseif (!in_array((string)$bkTarget['Trang_Thai_Dat_Phong'], ['da_xac_nhan', 'da_nhan_phong', 'da_tra_phong'], true)) {
                            http_response_code(409);
                            $actionError = 'Chỉ ghi nhận chi phí phát sinh cho đơn đã xác nhận, đang lưu trú hoặc đã trả phòng.';
                        } else {
                            try {
                                $stInsCp = $db->prepare("
                                    INSERT INTO CHI_PHI_PHAT_SINH_LUUTRU (
                                        Ma_Dat_Phong, Ma_Khach_San, Mo_Ta, So_Tien, Trang_Thai, Ma_Nguoi_Tao, Ngay_Tao
                                    ) VALUES (
                                        :bid, :hid, :mo_ta, :so_tien, :st, :uid, NOW()
                                    )
                                ");
                                $stInsCp->execute([
                                    ':bid'     => $postBookingId,
                                    ':hid'     => (int)$bkTarget['Ma_Khach_San'],
                                    ':mo_ta'   => $moTaFinal,
                                    ':so_tien' => $soTien,
                                    ':st'      => $initStatus,
                                    ':uid'     => $userId,
                                ]);
                                $newChargeId = (int)$db->lastInsertId();
                                $stMeta = boCicoGetIncidentalStatusMeta($initStatus, $moTaFinal);
                                // [BC178 PMS-BUG-11 + PMS-BUG-13a] Dual audit log (LICHSU_LUUTRU + SECURITY_AUDIT_LOG)
                                boCicoAuditIncidentalMutation(
                                    $db,
                                    $hasStayLogTable,
                                    $postBookingId,
                                    (int)$bkTarget['Ma_Khach_San'],
                                    'incidental_add',
                                    'incidental_charge_added',
                                    'Thêm phụ thu #' . $newChargeId . ': "' . $moTaFinal . '" (' . number_format($soTien, 0, ',', '.') . ' ₫ · ' . boCicoFormatIncidentalStatusLabel($initStatus, $moTaFinal) . ')',
                                    $userId,
                                    $userRole
                                );
                                $actionSuccess = 'Đã thêm chi phí phát sinh "' . $moTaFinal . '" (' . formatPrice($soTien) . ' · ' . $stMeta['label'] . ') cho đơn ' . (string)$bkTarget['Ma_Don_Dat_Phong'] . '.';
                            } catch (Throwable $cpErr) {
                                http_response_code(500);
                                error_log('[WR-HA-019] add_incidental_charge error: ' . $cpErr->getMessage());
                                $actionError = 'Không thể lưu chi phí phát sinh. Vui lòng thử lại.';
                            }
                        }
                    }
                }
            }
        } elseif ($act === 'update_incidental_status') {
            if (!$hasIncidentalTable) {
                http_response_code(503);
                $actionError = 'Tính năng chi phí phát sinh lưu trú chưa sẵn sàng trên cơ sở dữ liệu.';
            } else {
                $chargeId      = (int)($_POST['charge_id'] ?? 0);
                $postBookingId = (int)($_POST['booking_id'] ?? 0);
                $newStatus     = trim((string)($_POST['new_status'] ?? ''));
                if ($chargeId <= 0 || !in_array($newStatus, ['chua_thanh_toan', 'da_thanh_toan', 'mien_phi'], true)) {
                    http_response_code(400);
                    $actionError = 'Thông tin cập nhật trạng thái chi phí phát sinh không hợp lệ.';
                } else {
                    $stCp = $db->prepare("
                        SELECT cp.Ma_Chi_Phi, cp.Ma_Dat_Phong, cp.Ma_Khach_San, cp.Mo_Ta, cp.So_Tien, cp.Trang_Thai,
                               dp.Ma_Don_Dat_Phong
                        FROM CHI_PHI_PHAT_SINH_LUUTRU cp
                        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong
                        WHERE cp.Ma_Chi_Phi = :cid
                        LIMIT 1
                    ");
                    $stCp->execute([':cid' => $chargeId]);
                    $cpRow = $stCp->fetch(PDO::FETCH_ASSOC);
                    if (!$cpRow || ($postBookingId > 0 && (int)$cpRow['Ma_Dat_Phong'] !== $postBookingId)) {
                        http_response_code(404);
                        $actionError = 'Không tìm thấy khoản chi phí phát sinh tương ứng.';
                    } elseif (str_starts_with(trim((string)$cpRow['Mo_Ta']), '[ĐÃ HỦY]')) {
                        http_response_code(409);
                        $actionError = 'Khoản chi phí phát sinh này đã bị hủy trước đó, không thể đổi trạng thái thu.';
                    } else {
                        $perm = userCanManageHotel($db, $userId, $userRole, (int)$cpRow['Ma_Khach_San']);
                        if (empty($perm['allowed'])) {
                            http_response_code((int)($perm['http_status'] ?? 403));
                            $actionError = (string)($perm['message'] ?? 'Bạn không có quyền cập nhật chi phí phát sinh của khách sạn này.');
                        } else {
                            try {
                                $oldSt = (string)$cpRow['Trang_Thai'];
                                $stUpdCp = $db->prepare('UPDATE CHI_PHI_PHAT_SINH_LUUTRU SET Trang_Thai = :st WHERE Ma_Chi_Phi = :cid AND Ma_Khach_San = :hid');
                                $stUpdCp->execute([
                                    ':st'  => $newStatus,
                                    ':cid' => $chargeId,
                                    ':hid' => (int)$cpRow['Ma_Khach_San'],
                                ]);
                                // [BC178 PMS-BUG-11 + PMS-BUG-13a + DEF-BC178-HA-06] Dual audit log với nhãn trạng thái tiếng Việt chuẩn
                                $oldStLabel = boCicoFormatIncidentalStatusLabel($oldSt, (string)$cpRow['Mo_Ta']);
                                $newStLabel = boCicoFormatIncidentalStatusLabel($newStatus, (string)$cpRow['Mo_Ta']);
                                boCicoAuditIncidentalMutation(
                                    $db,
                                    $hasStayLogTable,
                                    (int)$cpRow['Ma_Dat_Phong'],
                                    (int)$cpRow['Ma_Khach_San'],
                                    'incidental_status',
                                    'incidental_charge_status_updated',
                                    'Đổi trạng thái phụ thu #' . $chargeId . ' ("' . (string)$cpRow['Mo_Ta'] . '", ' . number_format((float)$cpRow['So_Tien'], 0, ',', '.') . ' ₫): ' . $oldStLabel . ' -> ' . $newStLabel,
                                    $userId,
                                    $userRole
                                );
                                $stMeta = boCicoGetIncidentalStatusMeta($newStatus, (string)$cpRow['Mo_Ta']);
                                $actionSuccess = 'Đã cập nhật khoản "' . (string)$cpRow['Mo_Ta'] . '" (đơn ' . (string)$cpRow['Ma_Don_Dat_Phong'] . ') sang trạng thái: ' . $stMeta['label'] . '.';
                            } catch (Throwable $updErr) {
                                http_response_code(500);
                                error_log('[WR-HA-019] update_incidental_status error: ' . $updErr->getMessage());
                                $actionError = 'Không thể cập nhật trạng thái chi phí phát sinh.';
                            }
                        }
                    }
                }
            }
        } elseif ($act === 'edit_incidental_charge') {
            // [BC178 PMS-BUG-11 + PMS-BUG-13a] Safe edit incidental description/amount with full old->new audit trail
            if (!$hasIncidentalTable) {
                http_response_code(503);
                $actionError = 'Tính năng chi phí phát sinh lưu trú chưa sẵn sàng trên cơ sở dữ liệu.';
            } else {
                $chargeId      = (int)($_POST['charge_id'] ?? 0);
                $postBookingId = (int)($_POST['booking_id'] ?? 0);
                $editMoTa      = mb_substr(trim((string)($_POST['mo_ta'] ?? '')), 0, 255, 'UTF-8');
                $editSoTien    = boCicoParseMoneyInput((string)($_POST['so_tien'] ?? ''));
                $editReason    = mb_substr(trim((string)($_POST['edit_reason'] ?? '')), 0, 150, 'UTF-8');
                if ($chargeId <= 0 || mb_strlen($editMoTa, 'UTF-8') < 2 || $editSoTien <= 0.0 || $editSoTien > 1000000000.0) {
                    http_response_code(400);
                    $actionError = 'Thông tin chỉnh sửa khoản phụ thu không hợp lệ (mô tả >= 2 ký tự, số tiền > 0 ₫).';
                } elseif (str_starts_with($editMoTa, '[ĐÃ HỦY]')) {
                    http_response_code(400);
                    $actionError = 'Vui lòng dùng thao tác Hủy khoản nếu muốn vô hiệu hóa khoản phụ thu.';
                } else {
                    $stCp = $db->prepare("
                        SELECT cp.*, dp.Ma_Don_Dat_Phong
                        FROM   CHI_PHI_PHAT_SINH_LUUTRU cp
                        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong
                        WHERE  cp.Ma_Chi_Phi = :cid
                        LIMIT  1
                    ");
                    $stCp->execute([':cid' => $chargeId]);
                    $cpRow = $stCp->fetch(PDO::FETCH_ASSOC);
                    if (!$cpRow || ($postBookingId > 0 && (int)$cpRow['Ma_Dat_Phong'] !== $postBookingId)) {
                        http_response_code(404);
                        $actionError = 'Không tìm thấy khoản phụ thu cần chỉnh sửa.';
                    } elseif (str_starts_with(trim((string)$cpRow['Mo_Ta']), '[ĐÃ HỦY]')) {
                        http_response_code(409);
                        $actionError = 'Không thể chỉnh sửa khoản phụ thu đã hủy.';
                    } else {
                        $perm = userCanManageHotel($db, $userId, $userRole, (int)$cpRow['Ma_Khach_San']);
                        if (empty($perm['allowed'])) {
                            http_response_code((int)($perm['http_status'] ?? 403));
                            $actionError = (string)($perm['message'] ?? 'Bạn không có quyền chỉnh sửa phụ thu của khách sạn này.');
                        } else {
                            try {
                                $oldMoTa = (string)$cpRow['Mo_Ta'];
                                $oldAmt  = round((float)$cpRow['So_Tien'], 2);
                                $db->prepare('UPDATE CHI_PHI_PHAT_SINH_LUUTRU SET Mo_Ta = :mt, So_Tien = :amt WHERE Ma_Chi_Phi = :cid AND Ma_Khach_San = :hid')
                                   ->execute([
                                       ':mt'  => $editMoTa,
                                       ':amt' => $editSoTien,
                                       ':cid' => $chargeId,
                                       ':hid' => (int)$cpRow['Ma_Khach_San'],
                                   ]);
                                boCicoAuditIncidentalMutation(
                                    $db,
                                    $hasStayLogTable,
                                    (int)$cpRow['Ma_Dat_Phong'],
                                    (int)$cpRow['Ma_Khach_San'],
                                    'incidental_edit',
                                    'incidental_charge_edited',
                                    'Chỉnh sửa phụ thu #' . $chargeId . ': "' . $oldMoTa . '" (' . number_format($oldAmt, 0, ',', '.') . ' ₫) -> "' . $editMoTa . '" (' . number_format($editSoTien, 0, ',', '.') . ' ₫)' . ($editReason !== '' ? (' | Lý do: ' . $editReason) : ''),
                                    $userId,
                                    $userRole
                                );
                                $actionSuccess = 'Đã chỉnh sửa khoản phụ thu #' . $chargeId . ' cho đơn ' . (string)$cpRow['Ma_Don_Dat_Phong'] . '.';
                            } catch (Throwable $editErr) {
                                http_response_code(500);
                                error_log('[BC178][PMS-BUG-11] edit_incidental_charge error: ' . $editErr->getMessage());
                                $actionError = 'Không thể chỉnh sửa khoản phụ thu.';
                            }
                        }
                    }
                }
            }
        } elseif ($act === 'void_incidental_charge') {
            // [BC178 PMS-BUG-11 + PMS-BUG-13a] Accounting-safe void (sets So_Tien=0, Trang_Thai='mien_phi', [ĐÃ HỦY] tag + dual audit)
            if (!$hasIncidentalTable) {
                http_response_code(503);
                $actionError = 'Tính năng chi phí phát sinh lưu trú chưa sẵn sàng trên cơ sở dữ liệu.';
            } else {
                $chargeId      = (int)($_POST['charge_id'] ?? 0);
                $postBookingId = (int)($_POST['booking_id'] ?? 0);
                $voidReason    = mb_substr(trim((string)($_POST['void_reason'] ?? '')), 0, 150, 'UTF-8');
                if ($chargeId <= 0 || mb_strlen($voidReason, 'UTF-8') < 3) {
                    http_response_code(400);
                    $actionError = 'Vui lòng nhập lý do hủy khoản phụ thu (tối thiểu 3 ký tự).';
                } else {
                    $stCp = $db->prepare("
                        SELECT cp.*, dp.Ma_Don_Dat_Phong
                        FROM   CHI_PHI_PHAT_SINH_LUUTRU cp
                        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = cp.Ma_Dat_Phong
                        WHERE  cp.Ma_Chi_Phi = :cid
                        LIMIT  1
                    ");
                    $stCp->execute([':cid' => $chargeId]);
                    $cpRow = $stCp->fetch(PDO::FETCH_ASSOC);
                    if (!$cpRow || ($postBookingId > 0 && (int)$cpRow['Ma_Dat_Phong'] !== $postBookingId)) {
                        http_response_code(404);
                        $actionError = 'Không tìm thấy khoản phụ thu cần hủy.';
                    } elseif (str_starts_with(trim((string)$cpRow['Mo_Ta']), '[ĐÃ HỦY]')) {
                        http_response_code(409);
                        $actionError = 'Khoản phụ thu này đã được hủy trước đó.';
                    } else {
                        $perm = userCanManageHotel($db, $userId, $userRole, (int)$cpRow['Ma_Khach_San']);
                        if (empty($perm['allowed'])) {
                            http_response_code((int)($perm['http_status'] ?? 403));
                            $actionError = (string)($perm['message'] ?? 'Bạn không có quyền hủy khoản phụ thu của khách sạn này.');
                        } else {
                            try {
                                $oldMoTa   = (string)$cpRow['Mo_Ta'];
                                $oldAmt    = round((float)$cpRow['So_Tien'], 2);
                                $oldSt     = (string)$cpRow['Trang_Thai'];
                                $voidMoTa  = mb_substr('[ĐÃ HỦY] ' . $oldMoTa . ' (Gốc: ' . number_format($oldAmt, 0, ',', '.') . ' ₫ · ' . $voidReason . ')', 0, 255, 'UTF-8');
                                $db->prepare("UPDATE CHI_PHI_PHAT_SINH_LUUTRU SET Mo_Ta = :mt, So_Tien = 0.00, Trang_Thai = 'mien_phi' WHERE Ma_Chi_Phi = :cid AND Ma_Khach_San = :hid")
                                   ->execute([
                                       ':mt'  => $voidMoTa,
                                       ':cid' => $chargeId,
                                       ':hid' => (int)$cpRow['Ma_Khach_San'],
                                   ]);
                                $oldStLabel = boCicoFormatIncidentalStatusLabel($oldSt, $oldMoTa);
                                boCicoAuditIncidentalMutation(
                                    $db,
                                    $hasStayLogTable,
                                    (int)$cpRow['Ma_Dat_Phong'],
                                    (int)$cpRow['Ma_Khach_San'],
                                    'incidental_void',
                                    'incidental_charge_voided',
                                    'Hủy khoản phụ thu #' . $chargeId . ': "' . $oldMoTa . '" (số tiền gốc ' . number_format($oldAmt, 0, ',', '.') . ' ₫, trạng thái: ' . $oldStLabel . ' -> Đã hủy) | Lý do: ' . $voidReason,
                                    $userId,
                                    $userRole,
                                    'warning'
                                );
                                $actionSuccess = 'Đã hủy khoản phụ thu #' . $chargeId . ' (bảo toàn dấu vết đối soát) cho đơn ' . (string)$cpRow['Ma_Don_Dat_Phong'] . '.';
                            } catch (Throwable $voidErr) {
                                http_response_code(500);
                                error_log('[BC178][PMS-BUG-11] void_incidental_charge error: ' . $voidErr->getMessage());
                                $actionError = 'Không thể hủy khoản phụ thu.';
                            }
                        }
                    }
                }
            }
        } else {
            http_response_code(400);
            $actionError = 'Thao tác không hợp lệ.';
        }
    }
}

$tab       = trim((string)($_GET['tab'] ?? 'tat-ca'));
$validTabs = ['sap-nhan', 'dang-o', 'tra-hom-nay', 'da-tra', 'qua-han', 'tat-ca'];
if (!in_array($tab, $validTabs, true)) {
    $tab = 'tat-ca';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

// [BC163] Phân tách phạm vi dữ liệu chuẩn hóa — mặc định 'operational' (Vận hành hiện tại)
$rawScopeInput = isset($_GET['data_scope'])
    ? trim((string)$_GET['data_scope'])
    : (isset($_GET['scope']) ? trim((string)$_GET['scope']) : '');
if (strtolower($rawScopeInput) === 'public') {
    $rawScopeInput = 'operational';
}
$dataScope = function_exists('boResolveScopeForRole')
    ? boResolveScopeForRole($rawScopeInput, $userRole, 'operational')
    : (function_exists('boNormalizeDataScope')
        ? boNormalizeDataScope($rawScopeInput, 'operational')
        : 'operational');
$scopeMeta = function_exists('boGetDataScopeMeta')
    ? boGetDataScopeMeta($dataScope, 'operational')
    : ['key' => $dataScope, 'label' => 'Vận hành hiện tại', 'short_label' => 'Vận hành', 'badge_class' => 'ha-badge--green', 'description' => ''];
$scopeCounts = getManagedBookingsScopeCounts($db, $userId, $userRole, $rawHotelId);
$isAdminRole = in_array($userRole, ['admin', 'super_admin'], true);

$allRows = getManagedBookingsList($db, $userId, $userRole, [
    'hotel_id'     => $rawHotelId,
    'booking_code' => $searchQ,
    'data_scope'   => $dataScope,
]);
$coverMap = getHotelCoverImageMap($db, array_keys($allowedHotelMap));
$todayYmd = date('Y-m-d');
$scopeAlertIds = $rawHotelId > 0 ? [$rawHotelId] : array_keys($allowedHotelMap);
$cicoAlertsSummary = getHotelBookingAlertsSummary($db, $scopeAlertIds, null, $isAdminRole ? $dataScope : null);

$counts = ['sap_nhan' => 0, 'dang_o' => 0, 'tra_hom_nay' => 0, 'da_tra' => 0, 'qua_han' => 0];
$displayRows = [];
foreach ($allRows as $row) {
    $st = (string)$row['Trang_Thai_Dat_Phong'];
    $co = substr((string)$row['Ngay_Tra_Phong'], 0, 10);
    $lc = $row['_lifecycle'] ?? evaluateBookingLifecycleState($db, $row, $row['_pay_info']);

    // Chỉ tính vào "Sắp nhận" các đơn đã xác nhận chưa qua ngày lưu trú; đơn quá hạn tách riêng sang "Quá hạn"
    $isSapNhan   = ($st === 'da_xac_nhan' && empty($lc['is_stay_ended']));
    $isDangO     = ($st === 'da_nhan_phong');
    $isTraHomNay = ($st === 'da_nhan_phong' && $co <= $todayYmd);
    $isDaTra     = ($st === 'da_tra_phong');
    $isQuaHan    = !empty($lc['is_overdue']);

    if ($isSapNhan)   $counts['sap_nhan']++;
    if ($isDangO)     $counts['dang_o']++;
    if ($isTraHomNay) $counts['tra_hom_nay']++;
    if ($isDaTra)     $counts['da_tra']++;
    if ($isQuaHan)    $counts['qua_han']++;

    $match = match ($tab) {
        'sap-nhan'    => $isSapNhan,
        'dang-o'      => $isDangO,
        'tra-hom-nay' => $isTraHomNay,
        'da-tra'      => $isDaTra,
        'qua-han'     => $isQuaHan,
        default       => true,
    };
    if ($match) {
        $displayRows[] = $row;
    }
}

// [BC163] Phân trang danh sách Check-in / Check-out để tránh dump hàng trăm thẻ lịch sử mẫu
$cicoPerPage    = 12;
$cicoTotalRows  = count($displayRows);
$cicoTotalPages = max(1, (int)ceil($cicoTotalRows / $cicoPerPage));
$cicoPage       = max(1, min($cicoTotalPages, is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1));
$pagedDisplayRows = array_slice($displayRows, ($cicoPage - 1) * $cicoPerPage, $cicoPerPage);

// [BC172 / AI-P1-01 + WR-HA-019 + BC173 Physical Rooms & Multi-Room & KHACH_O] Batch-load front-desk card details
$cicoServicesMap       = [];
$cicoIncidentalsMap    = [];
$cicoStayLogsMap       = [];
$cicoRoomLinesMap      = [];
$cicoAssignmentsMap    = [];
$cicoGuestsMap         = [];
$cicoHotelRoomTypeCnts = [];
$cicoHotelCatalogSvcs  = [];
if (!empty($pagedDisplayRows)) {
    $cicoBids = array_values(array_unique(array_filter(array_map(
        static fn(array $r): int => (int)($r['Ma_Dat_Phong'] ?? 0),
        $pagedDisplayRows
    ))));
    $cicoHids = array_values(array_unique(array_filter(array_map(
        static fn(array $r): int => (int)($r['Ma_Khach_San'] ?? 0),
        $pagedDisplayRows
    ))));
    if ($hasPhysicalRoomTables && function_exists('boGetHotelPhysicalRoomCountByRoomType')) {
        foreach ($cicoHids as $_chId) {
            $cicoHotelRoomTypeCnts[$_chId] = boGetHotelPhysicalRoomCountByRoomType($db, $_chId);
        }
    }
    if (function_exists('boGetHotelVerifiedInStayCatalogServices')) {
        foreach ($cicoHids as $_chId) {
            $cicoHotelCatalogSvcs[$_chId] = boGetHotelVerifiedInStayCatalogServices($db, $_chId);
        }
    }
    if (!empty($cicoBids)) {
        $cicoInSql = implode(',', $cicoBids);
        try {
            $stCicoLines = $db->query("
                SELECT dpp.Ma_Dat_Phong_Phong, dpp.Ma_Dat_Phong, dpp.Ma_Loai_Phong, dpp.So_Luong_Phong,
                       dpp.So_Nguoi_Lon, dpp.So_Tre_Em, lp.Ten_Loai_Phong
                FROM   DATPHONG_PHONG dpp
                JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE  dpp.Ma_Dat_Phong IN ({$cicoInSql})
                ORDER  BY dpp.Ma_Dat_Phong ASC, dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
            ");
            foreach ($stCicoLines->fetchAll(PDO::FETCH_ASSOC) as $rlRow) {
                $cicoRoomLinesMap[(int)$rlRow['Ma_Dat_Phong']][] = $rlRow;
            }
        } catch (Throwable $e) {
            $cicoRoomLinesMap = [];
        }

        if ($hasPhysicalRoomTables && function_exists('boGetBookingsPhysicalRoomAssignmentsBatch')) {
            try {
                $cicoAssignmentsMap = boGetBookingsPhysicalRoomAssignmentsBatch($db, $cicoBids);
            } catch (Throwable $e) {
                $cicoAssignmentsMap = [];
            }
        }

        try {
            $stCicoGuests = $db->query("
                SELECT Ma_Khach_O, Ma_Dat_Phong, Ho_Ten, So_Giay_To, Quoc_Tich, Ngay_Sinh
                FROM   KHACH_O
                WHERE  Ma_Dat_Phong IN ({$cicoInSql})
                ORDER  BY Ma_Dat_Phong ASC, Ma_Khach_O ASC
            ");
            foreach ($stCicoGuests->fetchAll(PDO::FETCH_ASSOC) as $gRow) {
                $cicoGuestsMap[(int)$gRow['Ma_Dat_Phong']][] = $gRow;
            }
        } catch (Throwable $e) {
            $cicoGuestsMap = [];
        }

        try {
            $stCicoSvc = $db->query("
                SELECT dpdv.Ma_Dat_Phong, dpdv.Ma_Dich_Vu, dpdv.So_Luong, dpdv.Don_Gia, dpdv.Thanh_Tien, dpdv.Ghi_Chu,
                       dv.Ten_Dich_Vu, dv.Loai_Dich_Vu
                FROM DATPHONG_DICHVU dpdv
                JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                WHERE dpdv.Ma_Dat_Phong IN ({$cicoInSql})
                ORDER BY dpdv.Ma_Dat_Phong ASC, dpdv.Ma_DP_Dich_Vu ASC
            ");
            foreach ($stCicoSvc->fetchAll(PDO::FETCH_ASSOC) as $svRow) {
                $cicoServicesMap[(int)$svRow['Ma_Dat_Phong']][] = $svRow;
            }
        } catch (Throwable $e) {
            $cicoServicesMap = [];
        }

        if ($hasIncidentalTable) {
            try {
                $stCicoCp = $db->query("
                    SELECT cp.Ma_Chi_Phi, cp.Ma_Dat_Phong, cp.Ma_Khach_San, cp.Mo_Ta, cp.So_Tien, cp.Trang_Thai,
                           cp.Ma_Nguoi_Tao, cp.Ngay_Tao, u.Ho_Ten AS Ten_Nguoi_Tao
                    FROM CHI_PHI_PHAT_SINH_LUUTRU cp
                    LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = cp.Ma_Nguoi_Tao
                    WHERE cp.Ma_Dat_Phong IN ({$cicoInSql})
                    ORDER BY cp.Ma_Dat_Phong ASC, cp.Ma_Chi_Phi ASC
                ");
                foreach ($stCicoCp->fetchAll(PDO::FETCH_ASSOC) as $cpItem) {
                    $cicoIncidentalsMap[(int)$cpItem['Ma_Dat_Phong']][] = $cpItem;
                }
            } catch (Throwable $e) {
                $cicoIncidentalsMap = [];
            }
        }

        if ($hasStayLogTable) {
            try {
                $stCicoLog = $db->query("
                    SELECT ls.Ma_Lich_Su, ls.Ma_Dat_Phong, ls.Ma_Khach_San, ls.Hanh_Dong, ls.So_Phong_Thuc_Te,
                           ls.Ghi_Chu, ls.Ma_Nguoi_Thuc_Hien, ls.Thoi_Gian, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
                    FROM LICHSU_LUUTRU ls
                    LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = ls.Ma_Nguoi_Thuc_Hien
                    WHERE ls.Ma_Dat_Phong IN ({$cicoInSql})
                    ORDER BY ls.Ma_Dat_Phong ASC, ls.Thoi_Gian DESC, ls.Ma_Lich_Su DESC
                ");
                foreach ($stCicoLog->fetchAll(PDO::FETCH_ASSOC) as $lgItem) {
                    $cicoStayLogsMap[(int)$lgItem['Ma_Dat_Phong']][] = $lgItem;
                }
            } catch (Throwable $e) {
                $cicoStayLogsMap = [];
            }
        }
    }
}

$postQuery = http_build_query(array_filter([
    'tab'        => $tab,
    'q'          => $searchQ !== '' ? $searchQ : null,
    'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
    'data_scope' => $dataScope,
    'page'       => $cicoPage > 1 ? $cicoPage : null,
]));
$postActionUrl = BASE_URL . 'admin/dat-phong/check-in-out.php' . ($postQuery !== '' ? ('?' . $postQuery) : '');
$cicoPaginationQuery = array_filter([
    'tab'        => $tab,
    'q'          => $searchQ !== '' ? $searchQ : null,
    'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
    'data_scope' => $dataScope,
], static fn($v) => $v !== null && $v !== '');
$cicoScopeTabs = $isAdminRole
    ? [
        'operational'     => ['label' => 'Vận hành hiện tại', 'count' => (int)($scopeCounts['operational'] ?? 0)],
        'historical_demo' => ['label' => 'Lịch sử mẫu',       'count' => (int)($scopeCounts['historical_demo'] ?? 0)],
        'all'             => ['label' => 'Toàn bộ dữ liệu',   'count' => (int)($scopeCounts['all'] ?? 0)],
    ]
    : [
        'operational'     => ['label' => 'Vận hành hiện tại', 'count' => (int)($scopeCounts['operational'] ?? 0)],
    ];
if (!isset($cicoScopeTabs[$dataScope])) {
    $cicoScopeTabs[$dataScope] = [
        'label' => (string)($scopeMeta['label'] ?? $dataScope),
        'count' => (int)($scopeCounts[$dataScope] ?? count($allRows)),
    ];
}

$pageTitle = 'Check-in / Check-out – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- Front Desk Hero (Hinh 5.18) -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-bell-concierge"></i> LỄ TÂN KHÁCH SẠN</span>
            <h1>Check-in / Check-out</h1>
            <p>Quản lý khách sắp nhận phòng, đang lưu trú, dự kiến trả phòng hôm nay, gán phòng vật lý, chuyển phòng giữa kỳ và đối soát chi phí phát sinh trong phạm vi khách sạn được phân công.</p>
            <div style="margin-top:9px;display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/phong/index.php<?= $rawHotelId > 0 ? ('?hotel_id=' . (int)$rawHotelId) : '' ?>" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-door-open"></i> Quản lý phòng vật lý &amp; Buồng phòng
                </a>
            </div>
        </div>
        <div class="ha-fd-counters">
            <div class="ha-fd-counter">
                <span>Sắp nhận</span>
                <strong style="color:#0f172a"><?= $counts['sap_nhan'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Đang ở</span>
                <strong style="color:#0f172a"><?= $counts['dang_o'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Trả hôm nay</span>
                <strong style="color:#0f172a"><?= $counts['tra_hom_nay'] ?></strong>
            </div>
            <div class="ha-fd-counter">
                <span>Đã trả</span>
                <strong style="color:#0f172a"><?= $counts['da_tra'] ?></strong>
            </div>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <?php if (!empty($cicoAlertsSummary['alerts']) && function_exists('haRenderAlertStack')): ?>
    <?= haRenderAlertStack($cicoAlertsSummary['alerts'], ['heading' => 'Lưu ý lễ tân & đơn quá hạn', 'max_visible' => 2]) ?>
    <?php endif; ?>

    <?php if ($isAdminRole): ?>
    <!-- [BC163] Bộ chuyển phạm vi dữ liệu lễ tân -->
    <section class="ha-card ha-card--tight" aria-label="Phạm vi dữ liệu lễ tân">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12.4px;font-weight:800;color:#334155"><i class="fa-solid fa-layer-group" style="color:#2563eb;margin-right:4px"></i>Phạm vi dữ liệu:</span>
                <div class="ha-pill-tabs">
                    <?php foreach ($cicoScopeTabs as $sk => $sm):
                        $sLink = http_build_query(array_filter([
                            'data_scope' => $sk,
                            'tab'        => $tab,
                            'q'          => $searchQ !== '' ? $searchQ : null,
                            'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
                        ]));
                    ?>
                    <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?<?= e($sLink) ?>" class="ha-pill-tab <?= $dataScope === $sk ? 'is-active' : '' ?>">
                        <?= e($sm['label']) ?> (<?= number_format($sm['count'], 0, ',', '.') ?>)
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="font-size:12px;color:#475569">
                <?= e((string)($scopeMeta['description'] ?? 'Mặc định chỉ hiển thị đơn vận hành hiện tại.')) ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- Tabs + Search Bar (Hinh 5.18) -->
    <section class="ha-card ha-card--tight" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div class="ha-pill-tabs">
            <?php
            $tabList = [
                'sap-nhan'    => 'Sắp nhận phòng (' . $counts['sap_nhan'] . ')',
                'dang-o'      => 'Đang lưu trú (' . $counts['dang_o'] . ')',
                'tra-hom-nay' => 'Dự kiến trả phòng (' . $counts['tra_hom_nay'] . ')',
                'da-tra'      => 'Đã hoàn thành (' . $counts['da_tra'] . ')',
                'qua-han'     => 'Quá hạn / Cần xử lý (' . $counts['qua_han'] . ')',
                'tat-ca'      => 'Tất cả (' . count($allRows) . ')',
            ];
            foreach ($tabList as $tk => $tl):
                $qLink = http_build_query(array_filter([
                    'tab'        => $tk,
                    'q'          => $searchQ !== '' ? $searchQ : null,
                    'hotel_id'   => $rawHotelId > 0 ? $rawHotelId : null,
                    'data_scope' => $dataScope,
                ]));
            ?>
            <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?<?= e($qLink) ?>" class="ha-pill-tab <?= $tab === $tk ? 'is-active' : '' ?>"><?= e($tl) ?></a>
            <?php endforeach; ?>
        </div>

        <form method="GET" action="<?= BASE_URL ?>admin/dat-phong/check-in-out.php" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <?php if ($rawHotelId > 0): ?><input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>"><?php endif; ?>
            <label for="cicoSearchQ" class="sr-only">Tìm mã đơn hoặc tên khách hàng</label>
            <input id="cicoSearchQ" type="text" name="q" class="ha-input" style="width:240px" placeholder="Mã đơn, tên khách..." value="<?= e($searchQ) ?>">
            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Tìm</button>
        </form>
    </section>

    <!-- Front Desk Booking Cards (Hinh 5.18) -->
    <?php if (empty($pagedDisplayRows)): ?>
    <section class="ha-card ha-empty">
        <i class="fa-solid fa-door-open"></i>
        <div style="font-weight:700;color:#334155;margin-bottom:4px">Không có đơn lưu trú nào trong mục này</div>
        <div style="font-size:12.8px">Chọn tab "Tất cả" hoặc chuyển phạm vi dữ liệu để tra cứu thêm đơn lịch sử.</div>
    </section>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:14px">
        <?php foreach ($pagedDisplayRows as $bk):
            $st      = (string)$bk['Trang_Thai_Dat_Phong'];
            $payInfo = $bk['_pay_info'];
            $lc      = $bk['_lifecycle'] ?? evaluateBookingLifecycleState($db, $bk, $payInfo);
            $bid     = (int)$bk['Ma_Dat_Phong'];
            $detailUrl = BASE_URL . 'admin/dat-phong/?view_id=' . $bid . '&data_scope=' . urlencode($dataScope) . ($rawHotelId > 0 ? '&hotel_id=' . $rawHotelId : '');
            $bkStayLogs = $cicoStayLogsMap[$bid] ?? [];
            $bkRoomLines = $cicoRoomLinesMap[$bid] ?? [];
            $bkAssignments = $cicoAssignmentsMap[$bid] ?? [];
            $bkActiveAssignments = array_values(array_filter(
                $bkAssignments,
                static fn(array $a): bool => (string)($a['Trang_Thai'] ?? '') === 'dang_o'
            ));
            $bkPreAssignments = array_values(array_filter(
                $bkAssignments,
                static fn(array $a): bool => (string)($a['Trang_Thai'] ?? '') === 'dang_gan'
            ));
            $bkPreAssignedByDpp = [];
            foreach ($bkPreAssignments as $_pa) {
                $bkPreAssignedByDpp[(int)$_pa['Ma_Dat_Phong_Phong']][] = (int)$_pa['Ma_Phong'];
            }
            $bkCleaningReleased = array_values(array_filter(
                $bkAssignments,
                static fn(array $a): bool => (string)($a['Trang_Thai'] ?? '') === 'da_tra' && (string)($a['Trang_Thai_Phong'] ?? '') === 'CLEANING'
            ));
            $bkStayGuests = $cicoGuestsMap[$bid] ?? [];
            $bkHotelId    = (int)$bk['Ma_Khach_San'];
            $bkRtCfgMap   = $cicoHotelRoomTypeCnts[$bkHotelId] ?? [];
            $bkHasAnyPhysicalConfigured = false;
            $bkTotalRoomUnits = 0;
            $bkRoomSummaryParts = [];
            foreach ($bkRoomLines as $_rlItem) {
                $_rlQty = max(1, (int)($_rlItem['So_Luong_Phong'] ?? 1));
                $bkTotalRoomUnits += $_rlQty;
                $bkRoomSummaryParts[] = (string)$_rlItem['Ten_Loai_Phong'] . ' ×' . $_rlQty;
                if ((int)($bkRtCfgMap[(int)$_rlItem['Ma_Loai_Phong']] ?? 0) > 0) {
                    $bkHasAnyPhysicalConfigured = true;
                }
            }
            if ($bkTotalRoomUnits <= 0) {
                $bkTotalRoomUnits = max(1, (int)($bk['So_Luong_Phong'] ?? 1));
            }
            $bkRoomSummaryLabel = !empty($bkRoomSummaryParts)
                ? implode(', ', $bkRoomSummaryParts)
                : (string)($bk['Ten_Loai_Phong'] ?? '');

            $bkLatestRoomNo = '';
            if (!empty($bkActiveAssignments)) {
                $bkLatestRoomNo = implode(', ', array_map(static fn($a) => (string)$a['So_Phong'], $bkActiveAssignments));
            } elseif (!empty($bkPreAssignments)) {
                $bkLatestRoomNo = implode(', ', array_map(static fn($a) => (string)$a['So_Phong'], $bkPreAssignments));
            } else {
                foreach ($bkStayLogs as $_lgTmp) {
                    if (!empty($_lgTmp['So_Phong_Thuc_Te'])) {
                        $bkLatestRoomNo = (string)$_lgTmp['So_Phong_Thuc_Te'];
                        break;
                    }
                }
            }
            $bkIncidentals    = $cicoIncidentalsMap[$bid] ?? [];
            $bkIncBillableSum = 0.0;
            $bkIncUnpaidSum   = 0.0;
            $bkIncPaidSum     = 0.0;
            foreach ($bkIncidentals as $_cpTmp) {
                $_cpAmt  = (float)($_cpTmp['So_Tien'] ?? 0);
                $_cpSt   = (string)($_cpTmp['Trang_Thai'] ?? 'chua_thanh_toan');
                $_cpDesc = trim((string)($_cpTmp['Mo_Ta'] ?? ''));
                if (str_starts_with($_cpDesc, '[ĐÃ HỦY]')) {
                    continue;
                }
                if ($_cpSt === 'chua_thanh_toan') {
                    $bkIncBillableSum += $_cpAmt;
                    $bkIncUnpaidSum   += $_cpAmt;
                } elseif ($_cpSt === 'da_thanh_toan') {
                    $bkIncBillableSum += $_cpAmt;
                    $bkIncPaidSum     += $_cpAmt;
                }
            }
            $canAddIncidental = $hasIncidentalTable && in_array($st, ['da_xac_nhan', 'da_nhan_phong', 'da_tra_phong'], true);
            $bkCatalogSvcs    = $cicoHotelCatalogSvcs[$bkHotelId] ?? [];
            $canAddCatalogSvc = $hasIncidentalTable && in_array($st, ['da_xac_nhan', 'da_nhan_phong'], true) && !empty($bkCatalogSvcs);
        ?>
        <article class="ha-fd-card">
            <!-- Left Code Box -->
            <div class="ha-fd-codebox">
                <div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase">MÃ ĐƠN</div>
                <div style="font-size:13.4px;font-weight:900;color:#0f172a;word-break:break-word"><?= e($bk['Ma_Don_Dat_Phong']) ?></div>
                <div>
                    <?= haRenderBookingStatusBadge($st) ?>
                </div>
                <div style="font-size:11px;color:#475569;margin-top:2px">#<?= $bid ?> · <?= e($bk['Ten_Khach_San']) ?></div>
            </div>

            <!-- Middle Guest & Metrics -->
            <div style="min-width:0">
                <div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:8px">
                    <div>
                        <div style="font-size:15.5px;font-weight:800;color:#0f172a"><?= e($bk['Ten_Nguoi_Lien_He']) ?></div>
                        <div style="font-size:12px;color:#64748b">
                            <?= e($bk['So_Dien_Thoai_Lien_He']) ?>
                            <?= !empty($bk['Email_Lien_He']) ? ' · ' . e($bk['Email_Lien_He']) : '' ?>
                        </div>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap">
                        <?php if (!empty($bk['_data_source']['scope_label'])): ?>
                        <span class="ha-badge <?= e((string)($bk['_data_source']['badge_class'] ?? 'ha-badge--slate')) ?>"><?= e((string)$bk['_data_source']['scope_label']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($lc['is_protected_booking'])): ?>
                        <span class="ha-badge ha-badge--amber" title="<?= e((string)($lc['protected_hold_note'] ?? '')) ?>"><i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ</span>
                        <?php endif; ?>
                        <?php if ($bkLatestRoomNo !== ''): ?>
                        <span class="ha-badge ha-badge--purple" title="Số phòng thực tế ghi nhận tại lễ tân"><i class="fa-solid fa-door-closed"></i> <?= e($bkLatestRoomNo) ?></span>
                        <?php endif; ?>
                        <span class="ha-badge <?= e($lc['schedule_badge_class']) ?>"><?= e($lc['schedule_badge_label']) ?></span>
                        <?= haRenderPaymentStatusBadge((string)$payInfo['status']) ?>
                    </div>
                </div>

                <div class="ha-fd-metrics">
                    <div class="ha-fd-metric">
                        <span>Nhận phòng</span>
                        <strong><?= e(haFormatDate($bk['Ngay_Nhan_Phong'])) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Trả phòng</span>
                        <strong><?= e(haFormatDate($bk['Ngay_Tra_Phong'])) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Phòng</span>
                        <strong><?= $bkTotalRoomUnits ?> phòng</strong>
                        <div style="font-size:10.5px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e($bkRoomSummaryLabel) ?>"><?= e($bkRoomSummaryLabel) ?></div>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Tổng tiền</span>
                        <strong style="color:#0f172a"><?= formatPrice($payInfo['tong_phai_thanh_toan']) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Đã thanh toán</span>
                        <strong style="color:#047857"><?= formatPrice($payInfo['da_thanh_toan']) ?></strong>
                    </div>
                    <div class="ha-fd-metric">
                        <span>Cần thu còn lại</span>
                        <strong style="color:<?= $payInfo['con_lai'] > 0 ? '#b91c1c' : '#0f172a' ?>"><?= formatPrice($payInfo['con_lai']) ?></strong>
                    </div>
                </div>

                <div class="ha-grid-2" style="gap:8px">
                    <div class="ha-field-box" style="padding:7px 10px">
                        <div class="ha-field-lbl">Xác nhận khách sạn (PMS)</div>
                        <div style="font-size:12.2px;font-weight:700;color:#334155">
                            <?= !empty($bk['Ma_Xac_Nhan_Khach_San']) ? e($bk['Ma_Xac_Nhan_Khach_San']) : 'Chưa cấp mã xác nhận KS' ?>
                        </div>
                    </div>
                    <div class="ha-field-box" style="padding:7px 10px">
                        <div class="ha-field-lbl">Ghi chú lễ tân / Trạng thái vận hành</div>
                        <div style="font-size:12.2px;font-weight:600;color:#475569">
                            <?php if (!empty($bk['Ghi_Chu_Xac_Nhan_Khach_San'])): ?>
                                <?= e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$bk['Ghi_Chu_Xac_Nhan_Khach_San']) : (string)$bk['Ghi_Chu_Xac_Nhan_Khach_San']) ?>
                            <?php elseif (!empty($lc['is_expired_unpaid_hold'])): ?>
                                Hạn giữ chỗ <?= e(haFormatDateTime($bk['Thoi_Han_Giu_Cho'])) ?> đã quá hạn — cần giải phóng giữ chỗ
                            <?php elseif (!empty($lc['is_past_stay_pending']) && $payInfo['da_thanh_toan'] > 0.01): ?>
                                Đơn đã cọc nhưng quá ngày lưu trú — cần đối soát từ chối / hoàn cọc
                            <?php elseif ($st === 'da_nhan_phong'): ?>
                                Khách đang lưu trú tại khách sạn<?= $payInfo['con_lai'] > 0.01 ? (' · Còn thu tại quầy ' . formatPrice($payInfo['con_lai'])) : '' ?>
                            <?php elseif ($st === 'da_tra_phong'): ?>
                                Đã hoàn tất trả phòng
                            <?php elseif ($st === 'da_huy'): ?>
                                <?= !empty($bk['Ly_Do_Giai_Phong']) ? e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$bk['Ly_Do_Giai_Phong']) : (string)$bk['Ly_Do_Giai_Phong']) : 'Đơn đã hủy' ?>
                            <?php else: ?>
                                Giờ nhận phòng chuẩn: <?= e($lc['checkin_time']) ?><?= $payInfo['con_lai'] > 0.01 ? (' · Còn thu tại quầy ' . formatPrice($payInfo['con_lai'])) : '' ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php
                $bkServices = $cicoServicesMap[$bid] ?? [];
                $bkSvcTotal = 0.0;
                $hasLateCheckout = false;
                foreach ($bkServices as $_svItem) {
                    $bkSvcTotal += (float)($_svItem['Thanh_Tien'] ?? 0);
                    $_svNameLow = mb_strtolower((string)($_svItem['Ten_Dich_Vu'] ?? ''), 'UTF-8');
                    if ((int)($_svItem['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($_svNameLow, 'trả phòng muộn') || str_contains($_svNameLow, 'late checkout')) {
                        $hasLateCheckout = true;
                    }
                }
                ?>
                <div style="margin-top:8px;padding:8px 10px;border-radius:9px;border:1px solid <?= $hasLateCheckout ? '#f59e0b' : (!empty($bkServices) ? '#bfdbfe' : '#e2e8f0') ?>;background:<?= $hasLateCheckout ? '#fffbeb' : (!empty($bkServices) ? '#f0f9ff' : '#f8fafc') ?>">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:<?= !empty($bkServices) ? '5px' : '0' ?>">
                        <span style="font-size:11.2px;font-weight:800;color:<?= $hasLateCheckout ? '#92400e' : (!empty($bkServices) ? '#0369a1' : '#64748b') ?>;text-transform:uppercase;letter-spacing:.03em">
                            <i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm đã đặt (<?= count($bkServices) ?>)
                        </span>
                        <?php if (!empty($bkServices)): ?>
                        <span style="font-size:11.5px;font-weight:800;color:#0f172a">
                            Tổng dịch vụ: <?= $bkSvcTotal > 0 ? formatPrice($bkSvcTotal) : 'Miễn phí' ?>
                        </span>
                        <?php else: ?>
                        <span style="font-size:11.5px;color:#64748b">Không có dịch vụ đặt thêm</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($bkServices)): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($bkServices as $sv):
                            $svName = (string)($sv['Ten_Dich_Vu'] ?? 'Dịch vụ');
                            $svQty  = max(1, (int)($sv['So_Luong'] ?? 1));
                            $svAmt  = (float)($sv['Thanh_Tien'] ?? 0);
                            $svLow  = mb_strtolower($svName, 'UTF-8');
                            $isLate = ((int)($sv['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($svLow, 'trả phòng muộn') || str_contains($svLow, 'late checkout'));
                        ?>
                        <span class="ha-badge <?= $isLate ? 'ha-badge--amber' : 'ha-badge--blue' ?>" style="font-size:11.3px;padding:3px 8px">
                            <i class="fa-solid <?= $isLate ? 'fa-clock' : 'fa-check' ?>"></i>
                            <?= e($svName) ?> × <?= $svQty ?> (<?= $svAmt > 0 ? formatPrice($svAmt) : 'Miễn phí' ?>)
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($bkStayGuests)): ?>
                <!-- [BC173 / WR-BOOK-010] Danh sách khách lưu trú (KHACH_O) -->
                <div style="margin-top:8px;padding:7px 10px;border-radius:9px;border:1px solid #e0e7ff;background:#eef2ff">
                    <div style="font-size:11px;font-weight:800;color:#3730a3;text-transform:uppercase;letter-spacing:.03em;margin-bottom:5px">
                        <i class="fa-solid fa-users"></i> Danh sách khách lưu trú đã khai báo (<?= count($bkStayGuests) ?>)
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($bkStayGuests as $gst):
                            $gDetails = array_filter([
                                !empty($gst['So_Giay_To']) ? ('CCCD/HC: ' . (string)$gst['So_Giay_To']) : '',
                                !empty($gst['Quoc_Tich']) ? (string)$gst['Quoc_Tich'] : '',
                                !empty($gst['Ngay_Sinh']) ? ('NS: ' . haFormatDate((string)$gst['Ngay_Sinh'])) : '',
                            ]);
                        ?>
                        <span class="ha-badge ha-badge--blue" style="font-size:11.1px;padding:3px 8px">
                            <i class="fa-regular fa-id-card"></i>
                            <?= e((string)$gst['Ho_Ten']) ?><?= !empty($gDetails) ? (' · ' . e(implode(' · ', $gDetails))) : '' ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($bkAssignments)): ?>
                <!-- [BC173 Section IV] Phân phòng vật lý & Lịch sử chuyển phòng (PHAN_PHONG_LUUTRU) -->
                <div style="margin-top:8px;padding:7px 10px;border-radius:9px;border:1px solid #c4b5fd;background:#f5f3ff">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:5px">
                        <span style="font-size:11px;font-weight:800;color:#5b21b6;text-transform:uppercase;letter-spacing:.03em">
                            <i class="fa-solid fa-key"></i> Phòng vật lý đã gán / chuyển phòng (<?= count($bkAssignments) ?>)
                        </span>
                        <a href="<?= BASE_URL ?>admin/phong/index.php?hotel_id=<?= $bkHotelId ?>" style="font-size:11px;font-weight:700;color:#4f46e5">Quản lý buồng phòng →</a>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                        <?php foreach ($bkAssignments as $asg):
                            $asgSt = (string)$asg['Trang_Thai'];
                            $asgLbl = match ($asgSt) {
                                'dang_o'    => 'Đang ở',
                                'da_chuyen' => 'Đã chuyển đi',
                                'da_tra'    => 'Đã trả phòng',
                                'da_huy'    => 'Đã hủy',
                                default     => 'Đã gán',
                            };
                            $asgCls = match ($asgSt) {
                                'dang_o'    => 'ha-badge--purple',
                                'da_chuyen' => 'ha-badge--amber',
                                'da_tra'    => 'ha-badge--green',
                                default     => 'ha-badge--slate',
                            };
                            $rmMeta = function_exists('boGetPhysicalRoomStatusMeta')
                                ? boGetPhysicalRoomStatusMeta((string)($asg['Trang_Thai_Phong'] ?? ''))
                                : ['label' => (string)($asg['Trang_Thai_Phong'] ?? '')];
                        ?>
                        <span class="ha-badge <?= e($asgCls) ?>" style="font-size:11.1px;padding:3px 8px" title="<?= !empty($asg['Ly_Do_Chuyen']) ? ('Lý do chuyển: ' . e((string)$asg['Ly_Do_Chuyen'])) : e((string)$asg['Ten_Loai_Phong']) ?>">
                            <i class="fa-solid fa-door-closed"></i>
                            <?= !empty($asg['So_Phong_Truoc']) ? (e((string)$asg['So_Phong_Truoc']) . ' → ') : '' ?>
                            <strong><?= e((string)$asg['So_Phong']) ?></strong>
                            (<?= e((string)$asg['Ten_Loai_Phong']) ?> · <?= e($asgLbl) ?> · Buồng: <?= e($rmMeta['label']) ?>)
                        </span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($hasStayLogTable && !empty($bkStayLogs)): ?>
                <!-- [BC172 Wave 4 / WR-HA-019] Nhật ký lưu trú (LICHSU_LUUTRU) -->
                <div style="margin-top:8px;padding:7px 10px;border-radius:9px;border:1px solid #ddd6fe;background:#faf5ff">
                    <div style="font-size:11px;font-weight:800;color:#6d28d9;text-transform:uppercase;letter-spacing:.03em;margin-bottom:5px">
                        <i class="fa-solid fa-clock-rotate-left"></i> Nhật ký lưu trú lễ tân (<?= count($bkStayLogs) ?>)
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach (array_slice($bkStayLogs, 0, 4) as $lg):
                            $lgMeta = boCicoGetStayActionMeta((string)($lg['Hanh_Dong'] ?? ''));
                            $lgRoom = trim((string)($lg['So_Phong_Thuc_Te'] ?? ''));
                            $lgTime = haFormatDateTime((string)($lg['Thoi_Gian'] ?? ''));
                            $lgActor = trim((string)($lg['Ten_Nguoi_Thuc_Hien'] ?? ''));
                            $lgNote = trim((string)($lg['Ghi_Chu'] ?? ''));
                        ?>
                        <span class="ha-badge <?= e($lgMeta['badge_class']) ?>" style="font-size:11.1px;padding:3px 8px" title="<?= e($lgNote !== '' ? $lgNote : $lgMeta['label']) ?>">
                            <i class="fa-solid <?= e($lgMeta['icon']) ?>"></i>
                            <?= e($lgMeta['label']) ?><?= $lgRoom !== '' ? (' · ' . e($lgRoom)) : '' ?> · <?= e($lgTime) ?><?= $lgActor !== '' ? (' (' . e($lgActor) . ')') : '' ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($canAddIncidental || !empty($bkIncidentals)): ?>
                <!-- [BC172 Wave 4 / WR-HA-019] Chi phí phát sinh lưu trú (CHI_PHI_PHAT_SINH_LUUTRU) -->
                <div style="margin-top:8px;padding:8px 10px;border-radius:9px;border:1px solid <?= $bkIncUnpaidSum > 0.01 ? '#fcd34d' : (!empty($bkIncidentals) ? '#a7f3d0' : '#e2e8f0') ?>;background:<?= $bkIncUnpaidSum > 0.01 ? '#fffdf2' : (!empty($bkIncidentals) ? '#f0fdf4' : '#f8fafc') ?>">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:<?= !empty($bkIncidentals) ? '6px' : '4px' ?>">
                        <span style="font-size:11.2px;font-weight:800;color:<?= $bkIncUnpaidSum > 0.01 ? '#92400e' : '#0f766e' ?>;text-transform:uppercase;letter-spacing:.03em">
                            <i class="fa-solid fa-receipt"></i> Chi phí phát sinh lưu trú (<?= count($bkIncidentals) ?>)
                        </span>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:11.5px;font-weight:700">
                            <?php if (!empty($bkIncidentals)): ?>
                            <span style="color:#0f172a">Tổng phụ thu: <?= formatPrice($bkIncBillableSum) ?></span>
                            <?php if ($bkIncUnpaidSum > 0.01): ?>
                            <span style="color:#dc2626">Chưa thu: <?= formatPrice($bkIncUnpaidSum) ?></span>
                            <?php endif; ?>
                            <?php if ($bkIncPaidSum > 0.01): ?>
                            <span style="color:#059669">Đã thu: <?= formatPrice($bkIncPaidSum) ?></span>
                            <?php endif; ?>
                            <?php else: ?>
                            <span style="color:#64748b;font-weight:500">Chưa phát sinh phụ thu tại quầy</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($bkIncidentals)): ?>
                    <div style="display:flex;flex-direction:column;gap:5px;margin-bottom:6px">
                        <?php foreach ($bkIncidentals as $cp):
                            $cpId     = (int)$cp['Ma_Chi_Phi'];
                            $cpSt     = (string)($cp['Trang_Thai'] ?? 'chua_thanh_toan');
                            $cpMoTa   = (string)($cp['Mo_Ta'] ?? '');
                            $cpVoided = str_starts_with(trim($cpMoTa), '[ĐÃ HỦY]');
                            $cpMeta   = boCicoGetIncidentalStatusMeta($cpSt, $cpMoTa);
                            $cpAmt    = (float)($cp['So_Tien'] ?? 0);
                        ?>
                        <div style="display:flex;flex-direction:column;gap:5px;padding:6px 8px;border-radius:7px;background:<?= $cpVoided ? '#fef2f2' : '#fff' ?>;border:1px solid <?= $cpVoided ? '#fecaca' : '#e2e8f0' ?>;font-size:12px">
                            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px">
                                <div style="min-width:0;flex:1">
                                    <strong style="color:<?= $cpVoided ? '#991b1b' : '#0f172a' ?>;<?= $cpVoided ? 'text-decoration:line-through' : '' ?>"><?= e($cpMoTa) ?></strong>
                                    <span style="color:<?= $cpVoided ? '#94a3b8' : '#ea580c' ?>;font-weight:800;margin-left:6px"><?= formatPrice($cpAmt) ?></span>
                                    <span style="color:#64748b;font-size:11px;margin-left:6px"><?= e(haFormatDateTime((string)($cp['Ngay_Tao'] ?? ''))) ?></span>
                                </div>
                                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                                    <span class="ha-badge <?= e($cpMeta['badge_class']) ?>" style="font-size:10.8px;padding:2px 7px"><?= e($cpMeta['label']) ?></span>
                                    <?php if ($hasIncidentalTable && !$cpVoided): ?>
                                        <?php if ($cpSt !== 'da_thanh_toan'): ?>
                                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:inline;margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="update_incidental_status">
                                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                                            <input type="hidden" name="charge_id" value="<?= $cpId ?>">
                                            <input type="hidden" name="new_status" value="da_thanh_toan">
                                            <button type="submit" class="ha-btn ha-btn--sm" style="padding:2px 7px;font-size:11px;background:#dcfce7;color:#15803d;border:1px solid #86efac">Đã thu</button>
                                        </form>
                                        <?php endif; ?>
                                        <?php if ($cpSt !== 'mien_phi'): ?>
                                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:inline;margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="update_incidental_status">
                                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                                            <input type="hidden" name="charge_id" value="<?= $cpId ?>">
                                            <input type="hidden" name="new_status" value="mien_phi">
                                            <button type="submit" class="ha-btn ha-btn--sm" style="padding:2px 7px;font-size:11px;background:#f1f5f9;color:#475569;border:1px solid #cbd5e1">Miễn phí</button>
                                        </form>
                                        <?php endif; ?>
                                        <?php if ($cpSt !== 'chua_thanh_toan'): ?>
                                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:inline;margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="update_incidental_status">
                                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                                            <input type="hidden" name="charge_id" value="<?= $cpId ?>">
                                            <input type="hidden" name="new_status" value="chua_thanh_toan">
                                            <button type="submit" class="ha-btn ha-btn--sm" style="padding:2px 7px;font-size:11px;background:#fef3c7;color:#b45309;border:1px solid #fde68a">Chưa thu</button>
                                        </form>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($hasIncidentalTable && !$cpVoided): ?>
                            <div style="display:flex;flex-wrap:wrap;gap:10px;border-top:1px dashed #f1f5f9;padding-top:4px">
                                <details style="flex:1;min-width:180px">
                                    <summary style="cursor:pointer;font-size:11px;font-weight:700;color:#475569;user-select:none"><i class="fa-solid fa-pen-to-square"></i> Sửa khoản</summary>
                                    <form method="POST" action="<?= e($postActionUrl) ?>" style="display:grid;grid-template-columns:1.5fr 1fr 1fr auto;gap:5px;margin-top:5px;align-items:end">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="edit_incidental_charge">
                                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                                        <input type="hidden" name="charge_id" value="<?= $cpId ?>">
                                        <input type="text" name="mo_ta" required maxlength="255" class="ha-input" style="padding:4px 6px;font-size:11.5px" value="<?= e($cpMoTa) ?>" aria-label="Mô tả phụ thu">
                                        <input type="number" name="so_tien" required min="1000" step="1000" class="ha-input" style="padding:4px 6px;font-size:11.5px" value="<?= (int)round($cpAmt) ?>" aria-label="Số tiền phụ thu">
                                        <input type="text" name="edit_reason" maxlength="150" class="ha-input" style="padding:4px 6px;font-size:11.5px" placeholder="Lý do sửa (tùy chọn)" aria-label="Lý do chỉnh sửa">
                                        <button type="submit" class="ha-btn ha-btn--soft-blue ha-btn--sm" style="padding:4px 8px;font-size:11px">Lưu</button>
                                    </form>
                                </details>
                                <details>
                                    <summary style="cursor:pointer;font-size:11px;font-weight:700;color:#b91c1c;user-select:none"><i class="fa-solid fa-ban"></i> Hủy khoản</summary>
                                    <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;gap:5px;margin-top:5px;align-items:center">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="void_incidental_charge">
                                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                                        <input type="hidden" name="charge_id" value="<?= $cpId ?>">
                                        <input type="text" name="void_reason" required minlength="3" maxlength="150" class="ha-input" style="padding:4px 6px;font-size:11.5px;width:180px" placeholder="Lý do hủy (>= 3 ký tự)" aria-label="Lý do hủy khoản phụ thu">
                                        <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" style="padding:4px 8px;font-size:11px">Xác nhận hủy</button>
                                    </form>
                                </details>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php if ($canAddCatalogSvc): ?>
                    <!-- [BC178 PMS-BUG-10] Attach verified hotel catalog service (KHACHSAN_DICHVU) during stay -->
                    <details style="margin-bottom:6px;padding:6px 8px;border-radius:7px;background:#eff6ff;border:1px solid #bfdbfe">
                        <summary style="cursor:pointer;font-size:11.8px;font-weight:700;color:#1d4ed8;user-select:none">
                            <i class="fa-solid fa-concierge-bell"></i> Gắn dịch vụ từ danh mục khách sạn (<?= count($bkCatalogSvcs) ?> dịch vụ đã xác minh · tự điền đơn giá)
                        </summary>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:6px;margin-top:7px;align-items:end">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="add_instay_catalog_service">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <div style="grid-column:span 2;min-width:200px">
                                <label for="cicoCatSvc_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#1e3a8a;margin-bottom:2px">Dịch vụ khách sạn (tự điền giá chuẩn)</label>
                                <select id="cicoCatSvc_<?= $bid ?>" name="service_id" required class="ha-select" style="padding:5px 7px;font-size:12px">
                                    <option value="">-- Chọn dịch vụ danh mục KS --</option>
                                    <?php foreach ($bkCatalogSvcs as $csvc): ?>
                                    <option value="<?= (int)$csvc['Ma_Dich_Vu'] ?>">
                                        <?= e((string)$csvc['Ten_Dich_Vu']) ?> — <?= !empty($csvc['Is_Free']) ? 'Miễn phí' : (formatPrice((float)$csvc['Effective_Price']) . (!empty($csvc['Don_Vi_Tinh']) ? (' / ' . e((string)$csvc['Don_Vi_Tinh'])) : '')) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="cicoCatQty_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#1e3a8a;margin-bottom:2px">Số lượng</label>
                                <input id="cicoCatQty_<?= $bid ?>" type="number" name="quantity" min="1" max="50" value="1" required class="ha-input" style="padding:5px 8px;font-size:12px">
                            </div>
                            <div>
                                <label for="cicoCatSt_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#1e3a8a;margin-bottom:2px">Trạng thái thu</label>
                                <select id="cicoCatSt_<?= $bid ?>" name="trang_thai" class="ha-select" style="padding:5px 7px;font-size:12px">
                                    <option value="chua_thanh_toan">Chưa thanh toán</option>
                                    <option value="da_thanh_toan">Đã thu tại quầy</option>
                                    <option value="mien_phi">Miễn phí</option>
                                </select>
                            </div>
                            <div>
                                <label for="cicoCatNote_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#1e3a8a;margin-bottom:2px">Ghi chú (tùy chọn)</label>
                                <input id="cicoCatNote_<?= $bid ?>" type="text" name="service_note" maxlength="100" class="ha-input" style="padding:5px 8px;font-size:12px" placeholder="VD: Giao lúc 18:00">
                            </div>
                            <div>
                                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="width:100%;padding:6px 10px;font-size:12px">
                                    <i class="fa-solid fa-plus"></i> Ghi nhận DV
                                </button>
                            </div>
                        </form>
                    </details>
                    <?php endif; ?>

                    <?php if ($canAddIncidental): ?>
                    <details>
                        <summary style="cursor:pointer;font-size:11.8px;font-weight:700;color:#0369a1;user-select:none">
                            <i class="fa-solid fa-plus-circle"></i> Thêm chi phí phát sinh (Minibar, Giặt ủi, Giường phụ, Phụ thu trả phòng muộn, Hư hỏng...)
                        </summary>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:6px;margin-top:7px;align-items:end">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="add_incidental_charge">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <div>
                                <label for="cicoIncCat_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:2px">Nhóm phụ thu</label>
                                <select id="cicoIncCat_<?= $bid ?>" name="incidental_category" class="ha-select" style="padding:5px 7px;font-size:12px">
                                    <option value="Minibar">Minibar</option>
                                    <option value="Giặt ủi">Giặt ủi</option>
                                    <option value="Giường phụ">Giường phụ</option>
                                    <option value="Phụ thu trả phòng muộn">Phụ thu trả phòng muộn</option>
                                    <option value="Hư hỏng">Hư hỏng</option>
                                    <option value="Dịch vụ khác">Dịch vụ khác</option>
                                </select>
                            </div>
                            <div>
                                <label for="cicoIncDesc_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:2px">Mô tả chi tiết</label>
                                <input id="cicoIncDesc_<?= $bid ?>" type="text" name="mo_ta" maxlength="200" class="ha-input" style="padding:5px 8px;font-size:12px" placeholder="VD: 2 chai nước, giặt áo...">
                            </div>
                            <div>
                                <label for="cicoIncAmt_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:2px">Số tiền (₫)</label>
                                <input id="cicoIncAmt_<?= $bid ?>" type="number" name="so_tien" min="1000" step="1000" required class="ha-input" style="padding:5px 8px;font-size:12px" placeholder="VD: 150000">
                            </div>
                            <div>
                                <label for="cicoIncSt_<?= $bid ?>" style="display:block;font-size:10.5px;font-weight:700;color:#475569;margin-bottom:2px">Trạng thái</label>
                                <select id="cicoIncSt_<?= $bid ?>" name="trang_thai" class="ha-select" style="padding:5px 7px;font-size:12px">
                                    <option value="chua_thanh_toan">Chưa thanh toán</option>
                                    <option value="da_thanh_toan">Đã thanh toán</option>
                                    <option value="mien_phi">Miễn phí</option>
                                </select>
                            </div>
                            <div>
                                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="width:100%;padding:6px 10px;font-size:12px">
                                    <i class="fa-solid fa-plus"></i> Ghi nhận
                                </button>
                            </div>
                        </form>
                    </details>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Right Action Box -->
            <div class="ha-fd-actionbox">
                <?php if ($st === 'da_xac_nhan'): ?>
                    <?php if (!empty($lc['can_checkin'])):
                        $ciConfirmTxt = 'Đánh dấu khách đã nhận phòng (Check-in) cho đơn ' . $bk['Ma_Don_Dat_Phong'] . '?';
                        if ($lc['checkin_timing_note'] !== '') {
                            $ciConfirmTxt .= ' ' . $lc['checkin_timing_note'] . '.';
                        }
                        if ($lc['checkin_warning'] !== '') {
                            $ciConfirmTxt .= ' ' . $lc['checkin_warning'];
                        }
                    ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;flex-direction:column;gap:6px">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="transition_status">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="hidden" name="target_status" value="da_nhan_phong">
                        <?php if ($hasPhysicalRoomTables && $bkHasAnyPhysicalConfigured && !empty($bkRoomLines) && function_exists('boGetAvailablePhysicalRoomsForBooking')): ?>
                            <?php
                            $ciStr = substr((string)$bk['Ngay_Nhan_Phong'], 0, 10);
                            $coStr = substr((string)$bk['Ngay_Tra_Phong'], 0, 10);
                            foreach ($bkRoomLines as $rl):
                                $dppId   = (int)$rl['Ma_Dat_Phong_Phong'];
                                $rtId    = (int)$rl['Ma_Loai_Phong'];
                                $qtyNeed = max(1, (int)$rl['So_Luong_Phong']);
                                $cfgCnt  = (int)($bkRtCfgMap[$rtId] ?? 0);
                                if ($cfgCnt > 0):
                                    $availPhys = boGetAvailablePhysicalRoomsForBooking($db, $bkHotelId, $rtId, $ciStr, $coStr, $bid, $hasLateCheckout, false);
                                    $preIdsForLine = $bkPreAssignedByDpp[$dppId] ?? [];
                                    for ($slotIdx = 1; $slotIdx <= $qtyNeed; $slotIdx++):
                                        $preSelPid = (int)($preIdsForLine[$slotIdx - 1] ?? 0);
                            ?>
                            <div>
                                <label for="cicoAssign_<?= $bid ?>_<?= $dppId ?>_<?= $slotIdx ?>" style="display:block;font-size:10.5px;font-weight:700;color:#334155;margin-bottom:2px">
                                    <?= e((string)$rl['Ten_Loai_Phong']) ?><?= $qtyNeed > 1 ? (' #' . $slotIdx) : '' ?>
                                </label>
                                <select id="cicoAssign_<?= $bid ?>_<?= $dppId ?>_<?= $slotIdx ?>" name="assign_rooms[<?= $dppId ?>][]" class="ha-select" style="padding:5px 7px;font-size:12px;width:100%" <?= !empty($availPhys) ? 'required' : '' ?>>
                                    <option value="">-- Chọn số phòng sẵn sàng (<?= count($availPhys) ?>) --</option>
                                    <?php foreach ($availPhys as $ap): ?>
                                    <option value="<?= (int)$ap['Ma_Phong'] ?>" <?= (int)$ap['Ma_Phong'] === $preSelPid ? 'selected' : '' ?>>
                                        <?= e((string)$ap['So_Phong']) ?><?= !empty($ap['Tang']) ? (' · ' . e((string)$ap['Tang'])) : '' ?><?= !empty($ap['Khu_Vuc']) ? (' (' . e((string)$ap['Khu_Vuc']) . ')') : '' ?><?= (int)$ap['Ma_Phong'] === $preSelPid ? ' ★ Đã gán trước' : '' ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (empty($availPhys)): ?>
                                <div style="font-size:10.5px;color:#b45309;margin-top:2px">Chưa có phòng vật lý ở trạng thái Sẵn sàng — kiểm tra mục Đang dọn hoặc nhập tay bên dưới.</div>
                                <?php endif; ?>
                            </div>
                            <?php
                                    endfor;
                                endif;
                            endforeach;
                            ?>
                            <label for="cicoRoomNo_<?= $bid ?>" class="sr-only">Số phòng nhập tay cho đơn #<?= $bid ?></label>
                            <input id="cicoRoomNo_<?= $bid ?>" type="text" name="so_phong_thuc_te" maxlength="40" class="ha-input" style="padding:5px 8px;font-size:11.8px;width:100%" placeholder="Số phòng nhập tay (nếu dự phòng)" value="<?= e($bkLatestRoomNo) ?>">
                        <?php else: ?>
                            <label for="cicoRoomNo_<?= $bid ?>" class="sr-only">Số phòng thực tế cho đơn #<?= $bid ?></label>
                            <input id="cicoRoomNo_<?= $bid ?>" type="text" name="so_phong_thuc_te" maxlength="40" class="ha-input" style="padding:5px 8px;font-size:12px;width:100%" placeholder="Số phòng thực tế (VD: P.305)" value="<?= e($bkLatestRoomNo) ?>">
                            <div style="font-size:10.5px;color:#64748b;line-height:1.35">
                                Chế độ nhập tay linh hoạt (KS chưa khai báo bảng phòng vật lý).
                            </div>
                        <?php endif; ?>
                        <label for="cicoNoteIn_<?= $bid ?>" class="sr-only">Ghi chú lễ tân khi check-in đơn #<?= $bid ?></label>
                        <input id="cicoNoteIn_<?= $bid ?>" type="text" name="ghi_chu_le_tan" maxlength="160" class="ha-input" style="padding:5px 8px;font-size:12px;width:100%" placeholder="Ghi chú lễ tân (tùy chọn)">
                        <button type="submit" class="ha-btn ha-btn--primary" style="width:100%" data-ha-confirm-title="Xác nhận Check-in" data-ha-confirm="<?= e($ciConfirmTxt) ?>">
                            <i class="fa-solid fa-right-to-bracket"></i> Check-in
                        </button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" style="width:100%;opacity:.72;cursor:not-allowed" disabled title="<?= e((string)$lc['checkin_block_reason']) ?>">
                        <i class="fa-solid fa-lock"></i> Chưa thể Check-in
                    </button>
                    <div style="font-size:11px;color:#9a3412;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:6px 8px;line-height:1.4">
                        <?= !empty($lc['is_before_checkin'])
                            ? ('Mở từ ' . e(haFormatDate($bk['Ngay_Nhan_Phong'])) . ' (còn ' . (int)$lc['days_until_checkin'] . ' ngày)')
                            : e((string)$lc['checkin_block_reason']) ?>
                    </div>
                    <?php endif; ?>

                    <?php if ($hasPhysicalRoomTables && $bkHasAnyPhysicalConfigured && !empty($bkRoomLines) && empty($lc['is_stay_ended']) && function_exists('boGetAvailablePhysicalRoomsForBooking')): ?>
                    <!-- [BC178 PMS-BUG-02] Pre-assign physical room(s) (dang_gan) on confirmed bookings -->
                    <details style="margin-top:4px;border:1px solid #c7d2fe;border-radius:8px;padding:6px 8px;background:#eef2ff">
                        <summary style="cursor:pointer;font-size:11.5px;font-weight:800;color:#3730a3;user-select:none">
                            <i class="fa-solid fa-bookmark"></i> <?= !empty($bkPreAssignments) ? ('Đổi phân phòng trước (' . count($bkPreAssignments) . ')') : 'Phân phòng trước (dự kiến)' ?>
                        </summary>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;flex-direction:column;gap:5px;margin-top:6px">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="pre_assign_physical_room">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <?php
                            $preCiStr = substr((string)$bk['Ngay_Nhan_Phong'], 0, 10);
                            $preCoStr = substr((string)$bk['Ngay_Tra_Phong'], 0, 10);
                            foreach ($bkRoomLines as $prl):
                                $preDppId = (int)$prl['Ma_Dat_Phong_Phong'];
                                $preRtId  = (int)$prl['Ma_Loai_Phong'];
                                $preQty   = max(1, (int)$prl['So_Luong_Phong']);
                                if ((int)($bkRtCfgMap[$preRtId] ?? 0) <= 0) {
                                    continue;
                                }
                                $preCandidates = boGetAvailablePhysicalRoomsForBooking($db, $bkHotelId, $preRtId, $preCiStr, $preCoStr, $bid, $hasLateCheckout, true);
                                $curPreIds = $bkPreAssignedByDpp[$preDppId] ?? [];
                                for ($ps = 1; $ps <= $preQty; $ps++):
                                    $curSel = (int)($curPreIds[$ps - 1] ?? 0);
                            ?>
                            <label for="cicoPre_<?= $bid ?>_<?= $preDppId ?>_<?= $ps ?>" style="font-size:10.5px;font-weight:700;color:#334155">
                                <?= e((string)$prl['Ten_Loai_Phong']) ?><?= $preQty > 1 ? (' #' . $ps) : '' ?>
                            </label>
                            <select id="cicoPre_<?= $bid ?>_<?= $preDppId ?>_<?= $ps ?>" name="pre_assign_rooms[<?= $preDppId ?>][]" required class="ha-select" style="padding:4px 6px;font-size:11.5px">
                                <option value="">-- Chọn phòng gán trước (<?= count($preCandidates) ?>) --</option>
                                <?php foreach ($preCandidates as $pc): ?>
                                <option value="<?= (int)$pc['Ma_Phong'] ?>" <?= (int)$pc['Ma_Phong'] === $curSel ? 'selected' : '' ?>>
                                    <?= e((string)$pc['So_Phong']) ?><?= !empty($pc['Tang']) ? (' · ' . e((string)$pc['Tang'])) : '' ?><?= !empty($pc['Khu_Vuc']) ? (' (' . e((string)$pc['Khu_Vuc']) . ')') : '' ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <?php endfor; endforeach; ?>
                            <input type="text" name="pre_assign_note" maxlength="160" class="ha-input" style="padding:4px 6px;font-size:11.5px" placeholder="Ghi chú phân phòng trước (tùy chọn)" aria-label="Ghi chú phân phòng trước">
                            <button type="submit" class="ha-btn ha-btn--soft-blue ha-btn--sm" style="width:100%;justify-content:center">
                                <i class="fa-solid fa-check"></i> Lưu phân phòng trước
                            </button>
                        </form>
                    </details>
                    <?php endif; ?>

                    <?php if (!empty($lc['can_no_show'])): ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="mark_no_show">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="hidden" name="ly_do_no_show" value="Khách không đến nhận phòng theo lịch">
                        <button type="submit" class="ha-btn ha-btn--soft-amber ha-btn--sm" style="width:100%" data-ha-confirm-title="Xác nhận No-Show" data-ha-confirm="Đánh dấu khách không đến (No-Show) và giải phóng tồn phòng cho đơn <?= e($bk['Ma_Don_Dat_Phong']) ?>?">
                            <i class="fa-solid fa-user-slash"></i> No-Show
                        </button>
                    </form>
                    <?php else: ?>
                    <div style="font-size:11px;color:#64748b;text-align:center;padding:4px 6px">
                        <i class="fa-regular fa-clock"></i> No-Show mở từ <?= e($lc['no_show_allowed_at']) ?>
                    </div>
                    <?php endif; ?>

                <?php elseif ($st === 'da_nhan_phong'): ?>
                    <?php if (!empty($lc['can_checkout'])):
                        $coConfirmTxt = 'Hoàn tất thủ tục trả phòng (Check-out) cho đơn ' . $bk['Ma_Don_Dat_Phong'] . '?';
                        if ($lc['checkout_warning'] !== '') {
                            $coConfirmTxt .= ' ' . $lc['checkout_warning'];
                        }
                        if ($bkIncUnpaidSum > 0.01) {
                            $coConfirmTxt .= ' Lưu ý: Còn ' . formatPrice($bkIncUnpaidSum) . ' chi phí phát sinh lưu trú chưa thanh toán tại quầy.';
                        }
                    ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;flex-direction:column;gap:6px">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="transition_status">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="hidden" name="target_status" value="da_tra_phong">
                        <?php if (!empty($bkActiveAssignments)): ?>
                        <div style="font-size:11px;color:#5b21b6;background:#f5f3ff;border:1px solid #ddd6fe;border-radius:7px;padding:5px 7px;line-height:1.35">
                            <i class="fa-solid fa-broom"></i> Trả phòng sẽ chuyển <strong><?= e($bkLatestRoomNo) ?></strong> sang trạng thái <strong>Đang dọn</strong>.
                        </div>
                        <input type="hidden" name="so_phong_thuc_te" value="<?= e($bkLatestRoomNo) ?>">
                        <?php else: ?>
                        <label for="cicoOutRoom_<?= $bid ?>" class="sr-only">Số phòng trả cho đơn #<?= $bid ?></label>
                        <input id="cicoOutRoom_<?= $bid ?>" type="text" name="so_phong_thuc_te" maxlength="40" class="ha-input" style="padding:5px 8px;font-size:12px;width:100%" placeholder="Số phòng trả (VD: P.305)" value="<?= e($bkLatestRoomNo) ?>">
                        <?php endif; ?>
                        <label for="cicoOutNote_<?= $bid ?>" class="sr-only">Ghi chú trả phòng cho đơn #<?= $bid ?></label>
                        <input id="cicoOutNote_<?= $bid ?>" type="text" name="ghi_chu_le_tan" maxlength="160" class="ha-input" style="padding:5px 8px;font-size:12px;width:100%" placeholder="Ghi chú trả phòng (tùy chọn)">
                        <?php if ($bkIncUnpaidSum > 0.01): ?>
                        <!-- [BC178 PMS-BUG-06] Mandatory server-verified acknowledgement for unpaid counter incidentals -->
                        <label style="display:flex;align-items:flex-start;gap:6px;font-size:11px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:7px;padding:6px 7px;line-height:1.35;cursor:pointer">
                            <input type="checkbox" name="confirm_unpaid_incidentals" value="1" required style="margin-top:2px">
                            <span>Xác nhận vẫn Check-out dù còn <strong><?= formatPrice($bkIncUnpaidSum) ?></strong> phụ thu chưa thu tại quầy (ghi nhật ký lưu trú).</span>
                        </label>
                        <?php endif; ?>
                        <button type="submit" class="ha-btn ha-btn--primary" style="width:100%" data-ha-confirm-title="Xác nhận Check-out" data-ha-confirm="<?= e($coConfirmTxt) ?>">
                            <i class="fa-solid fa-right-from-bracket"></i> Check-out
                        </button>
                    </form>
                    <?php if ($hasPhysicalRoomTables && !empty($bkActiveAssignments) && function_exists('boGetAvailablePhysicalRoomsForBooking')):
                        $transferCandidates = boGetAvailablePhysicalRoomsForBooking(
                            $db,
                            $bkHotelId,
                            0,
                            max($todayYmd, substr((string)$bk['Ngay_Nhan_Phong'], 0, 10)),
                            substr((string)$bk['Ngay_Tra_Phong'], 0, 10),
                            $bid,
                            $hasLateCheckout
                        );
                    ?>
                    <details style="margin-top:4px;border:1px solid #bfdbfe;border-radius:8px;padding:6px 8px;background:#f0f9ff">
                        <summary style="cursor:pointer;font-size:11.5px;font-weight:800;color:#0369a1;user-select:none">
                            <i class="fa-solid fa-arrows-left-right"></i> Chuyển phòng giữa kỳ
                        </summary>
                        <?php if (empty($transferCandidates)): ?>
                        <div style="font-size:11px;color:#64748b;margin-top:6px">Hiện chưa còn phòng vật lý nào ở trạng thái Sẵn sàng tại khách sạn để chuyển.</div>
                        <?php else: ?>
                        <form method="POST" action="<?= e($postActionUrl) ?>" style="display:flex;flex-direction:column;gap:5px;margin-top:6px">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="transfer_physical_room">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <label for="cicoTrOld_<?= $bid ?>" class="sr-only">Phòng hiện tại cần chuyển</label>
                            <select id="cicoTrOld_<?= $bid ?>" name="old_room_id" required class="ha-select" style="padding:4px 6px;font-size:11.5px">
                                <?php foreach ($bkActiveAssignments as $oa): ?>
                                <option value="<?= (int)$oa['Ma_Phong'] ?>">Từ: <?= e((string)$oa['So_Phong']) ?> (<?= e((string)$oa['Ten_Loai_Phong']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <label for="cicoTrNew_<?= $bid ?>" class="sr-only">Phòng mới sẵn sàng</label>
                            <select id="cicoTrNew_<?= $bid ?>" name="new_room_id" required class="ha-select" style="padding:4px 6px;font-size:11.5px">
                                <option value="">-- Chọn phòng mới sẵn sàng --</option>
                                <?php foreach ($transferCandidates as $tc): ?>
                                <option value="<?= (int)$tc['Ma_Phong'] ?>">
                                    Sang: <?= e((string)$tc['So_Phong']) ?> · <?= e((string)$tc['Ten_Loai_Phong']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <label for="cicoTrReason_<?= $bid ?>" class="sr-only">Lý do chuyển phòng</label>
                            <input id="cicoTrReason_<?= $bid ?>" type="text" name="transfer_reason" required minlength="3" maxlength="200" class="ha-input" style="padding:4px 6px;font-size:11.5px" placeholder="Lý do chuyển (VD: Điều hòa ồn, khách yêu cầu...)">
                            <label style="font-size:10.8px;color:#334155;display:flex;align-items:center;gap:5px;cursor:pointer">
                                <input type="checkbox" name="allow_upgrade" value="1"> Cho phép chuyển khác hạng / nâng hạng
                            </label>
                            <button type="submit" class="ha-btn ha-btn--soft-blue ha-btn--sm" style="width:100%;justify-content:center">
                                <i class="fa-solid fa-right-left"></i> Xác nhận chuyển phòng
                            </button>
                        </form>
                        <?php endif; ?>
                    </details>
                    <?php endif; ?>
                    <?php else: ?>
                    <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" style="width:100%;opacity:.72;cursor:not-allowed" disabled title="<?= e((string)$lc['checkout_block_reason']) ?>">
                        <i class="fa-solid fa-lock"></i> Chưa thể Check-out
                    </button>
                    <?php endif; ?>

                <?php elseif ($st === 'cho_xac_nhan'): ?>
                    <?php if (!empty($lc['can_release_expired_hold'])): ?>
                        <?php if (!empty($lc['is_protected_booking'])): ?>
                        <button type="button" class="ha-btn ha-btn--soft-amber ha-btn--sm" style="width:100%;opacity:.88;cursor:not-allowed" disabled title="<?= e((string)($lc['protected_hold_note'] ?? '')) ?>">
                            <i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ (Khóa)
                        </button>
                        <?php else: ?>
                        <form method="POST" action="<?= e($postActionUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="release_expired_hold">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" style="width:100%" data-ha-confirm-title="Giải phóng giữ chỗ quá hạn" data-ha-confirm="Hủy đơn chưa thanh toán đã quá hạn giữ chỗ <?= e($bk['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng về kho?">
                                <i class="fa-solid fa-clock-rotate-left"></i> Giải phóng giữ chỗ
                            </button>
                        </form>
                        <?php endif; ?>
                    <?php elseif (!empty($lc['can_confirm'])): ?>
                    <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--soft-blue ha-btn--sm" style="width:100%">
                        <i class="fa-solid fa-check-double"></i> Xác nhận đơn trước
                    </a>
                    <?php else: ?>
                    <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--soft-amber ha-btn--sm" style="width:100%" title="<?= e((string)$lc['confirm_block_reason']) ?>">
                        <i class="fa-solid fa-scale-balanced"></i> Đối soát / Từ chối đơn
                    </a>
                    <?php endif; ?>

                <?php else: ?>
                <?php if ($st === 'da_tra_phong' && !empty($bkCleaningReleased)): ?>
                    <?php foreach ($bkCleaningReleased as $clRm): ?>
                    <form method="POST" action="<?= e($postActionUrl) ?>" style="margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="mark_room_ready">
                        <input type="hidden" name="ma_phong" value="<?= (int)$clRm['Ma_Phong'] ?>">
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm" style="width:100%;justify-content:center">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> Dọn xong <?= e((string)$clRm['So_Phong']) ?>
                        </button>
                    </form>
                    <?php endforeach; ?>
                <?php else: ?>
                <div style="border:1.5px dashed #cbd5e1;border-radius:10px;padding:12px 10px;text-align:center;font-size:12px;font-weight:700;color:#64748b">
                    <i class="fa-regular fa-circle-check"></i> Không có thao tác
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <a href="<?= e($detailUrl) ?>" class="ha-btn ha-btn--soft ha-btn--sm" style="width:100%">
                    <i class="fa-regular fa-eye"></i> Chi tiết đơn
                </a>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php if ($cicoTotalPages > 1): ?>
        <?php if (function_exists('admRenderPagination')): ?>
            <?= admRenderPagination($cicoPage, $cicoTotalPages, $cicoTotalRows, BASE_URL . 'admin/dat-phong/check-in-out.php', $cicoPaginationQuery, 'page') ?>
        <?php else: ?>
        <div class="ha-pagination">
            <div>Hiển thị <?= count($pagedDisplayRows) ?> / <?= $cicoTotalRows ?> đơn (Trang <?= $cicoPage ?>/<?= $cicoTotalPages ?>)</div>
            <div class="ha-page-links">
                <?php for ($pg = 1; $pg <= $cicoTotalPages; $pg++):
                    $pgQs = http_build_query(array_merge($cicoPaginationQuery, ['page' => $pg]));
                ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/check-in-out.php?<?= e($pgQs) ?>" class="ha-page-link <?= $pg === $cicoPage ? 'is-active' : '' ?>"><?= $pg ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
