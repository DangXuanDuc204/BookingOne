<?php
/**
 * admin/yeu-cau-dat-phong/index.php
 * [BC159] Quản lý yêu cầu đặt phòng & tư vấn khách sạn tham khảo (Admin v2).
 * - admin / operator: xem & xử lý toàn bộ.
 * - hotel_admin: chỉ yêu cầu thuộc khách sạn mình quản lý (chặn HTTP 403 nếu vượt phạm vi).
 * - customer / guest: bị chặn. Không thu tiền, không tạo đơn, không trừ tồn kho.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/inventory-functions.php';
require_once __DIR__ . '/../../includes/price-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/booking-request-functions.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

if (!function_exists('boCloseExpiredConsultationRequest')) {
    /**
     * [BC165] Đóng nội bộ có kiểm toán cho yêu cầu tư vấn đã qua ngày trả phòng (Ngay_Tra < today).
     * - Chuyển YEU_CAU_DAT_PHONG.Trang_Thai -> 'tu_choi' (tuyệt đối KHÔNG đánh dấu 'da_xac_nhan' / tư vấn thành công).
     * - Bắt buộc có lý do quá hạn lưu trú (>= 5 ký tự) và ghi LICH_SU_YEU_CAU_DAT_PHONG.
     * - Đồng bộ đóng toàn bộ YEU_CAU_DAT_PHONG_DICHVU đang 'cho_xac_nhan' đi kèm sang 'tu_choi'.
     * - Tuyệt đối KHÔNG gửi email cho khách hàng (internal audit close only).
     */
    function boCloseExpiredConsultationRequest(
        PDO $db,
        int $reqId,
        int $actorId,
        string $actorRole,
        ?array $allowedHotelIds,
        string $expiryReason,
        ?string $referenceToday = null
    ): array {
        if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator', 'hotel_admin'], true)) {
            return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Bạn không có quyền đóng yêu cầu tư vấn quá hạn.'];
        }
        if ($reqId <= 0) {
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_request_id', 'message' => 'Mã yêu cầu không hợp lệ.'];
        }
        $cleanReason = trim(preg_replace('/\s+/', ' ', $expiryReason) ?? '');
        if ($cleanReason === '' || mb_strlen($cleanReason, 'UTF-8') < 5) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'missing_expiry_reason',
                'message'     => 'Vui lòng nhập lý do đóng do quá hạn lưu trú (tối thiểu 5 ký tự) để lưu nhật ký kiểm toán.',
            ];
        }

        $today = ($referenceToday !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($referenceToday)))
            ? trim($referenceToday)
            : date('Y-m-d');

        $startedTx = false;
        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $startedTx = true;
            }
            $stLock = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Tra_Cuu, Ma_Khach_San, Ngay_Nhan, Ngay_Tra, Trang_Thai FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau = :id LIMIT 1 FOR UPDATE');
            $stLock->execute([':id' => $reqId]);
            $locked = $stLock->fetch(PDO::FETCH_ASSOC);
            if (!$locked) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 404, 'reason' => 'not_found', 'message' => 'Không tìm thấy yêu cầu đặt phòng.'];
            }
            if ($allowedHotelIds !== null && !in_array((int)$locked['Ma_Khach_San'], $allowedHotelIds, true)) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 403, 'reason' => 'hotel_out_of_scope', 'message' => 'Bạn không có quyền xử lý yêu cầu của khách sạn ngoài phạm vi được giao.'];
            }
            if (!in_array((string)$locked['Trang_Thai'], brOpenStatuses(), true)) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'reason' => 'already_closed', 'message' => 'Yêu cầu đã ở trạng thái cuối, không thể đóng lại.'];
            }
            $checkoutDate = substr((string)($locked['Ngay_Tra'] ?? ''), 0, 10);
            if ($checkoutDate === '' || $checkoutDate >= $today) {
                if ($startedTx) $db->rollBack();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'not_past_checkout',
                    'message'     => 'Chỉ được dùng thao tác "Đóng do quá hạn lưu trú" cho yêu cầu có ngày trả phòng đã qua (' . ($checkoutDate ?: 'N/A') . ' < ' . $today . ').',
                ];
            }

            $prefix = '[Đóng do quá hạn lưu trú] ';
            $fullNote = (stripos($cleanReason, '[Đóng do quá hạn lưu trú]') === 0)
                ? mb_substr($cleanReason, 0, 500, 'UTF-8')
                : mb_substr($prefix . $cleanReason, 0, 500, 'UTF-8');

            $up = $db->prepare("
                UPDATE YEU_CAU_DAT_PHONG
                SET Trang_Thai = 'tu_choi',
                    Ghi_Chu_Xu_Ly = :nt,
                    Nguon_Xac_Nhan = 'dong_qua_han_luu_tru_noi_bo',
                    Nguoi_Xu_Ly = :u,
                    Ngay_Xu_Ly = NOW()
                WHERE Ma_Yeu_Cau = :id AND Trang_Thai = :old_st
            ");
            $up->execute([
                ':nt'     => $fullNote,
                ':u'      => $actorId,
                ':id'     => $reqId,
                ':old_st' => (string)$locked['Trang_Thai'],
            ]);
            if ($up->rowCount() !== 1) {
                if ($startedTx) $db->rollBack();
                return ['success' => false, 'http_status' => 409, 'reason' => 'concurrent_update', 'message' => 'Yêu cầu vừa được cập nhật bởi phiên khác. Vui lòng tải lại trang.'];
            }

            // Đồng bộ đóng toàn bộ dịch vụ đi kèm đang 'cho_xac_nhan' sang 'tu_choi' (nội bộ, không gửi email)
            $upSvc = $db->prepare("
                UPDATE YEU_CAU_DAT_PHONG_DICHVU
                SET Trang_Thai = 'tu_choi',
                    Nguoi_Xu_Ly = :u,
                    Ngay_Xu_Ly = NOW(),
                    Ghi_Chu_Xu_Ly = :g
                WHERE Ma_Yeu_Cau = :id AND Trang_Thai = 'cho_xac_nhan'
            ");
            $upSvc->execute([
                ':u'  => $actorId,
                ':g'  => mb_substr('[Đóng do quá hạn lưu trú] Đóng đồng bộ kèm yêu cầu #' . $reqId . ' (nội bộ — không gửi email khách)', 0, 255, 'UTF-8'),
                ':id' => $reqId,
            ]);
            $closedServicesCount = $upSvc->rowCount();

            $auditNote = $fullNote . ($closedServicesCount > 0 ? " | Đã đóng kèm {$closedServicesCount} dịch vụ đi kèm sang Từ chối | Không gửi email khách" : ' | Không gửi email khách');
            $db->prepare('
                INSERT INTO LICH_SU_YEU_CAU_DAT_PHONG
                    (Ma_Yeu_Cau, Trang_Thai_Cu, Trang_Thai_Moi, Nguon_Xac_Nhan, Bang_Chung_Xac_Nhan, Ghi_Chu, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien)
                VALUES
                    (:id, :old, :new, :nx, :bc, :gc, :u, :role)
            ')->execute([
                ':id'   => $reqId,
                ':old'  => (string)$locked['Trang_Thai'],
                ':new'  => 'tu_choi',
                ':nx'   => 'dong_qua_han_luu_tru_noi_bo',
                ':bc'   => 'Ngay_Tra=' . $checkoutDate . ' < ' . $today,
                ':gc'   => mb_substr($auditNote, 0, 500, 'UTF-8'),
                ':u'    => $actorId,
                ':role' => $actorRole,
            ]);

            if ($startedTx) {
                $db->commit();
            }
            $svcMsg = $closedServicesCount > 0 ? " và đóng kèm {$closedServicesCount} dịch vụ đi kèm sang Từ chối" : '';
            return [
                'success'               => true,
                'http_status'           => 200,
                'request_id'            => $reqId,
                'old_status'            => (string)$locked['Trang_Thai'],
                'new_status'            => 'tu_choi',
                'closed_services_count' => $closedServicesCount,
                'email_sent'            => false,
                'audit_note'            => $fullNote,
                'message'               => "Đã đóng yêu cầu #{$reqId} do quá hạn lưu trú (Không thể đáp ứng){$svcMsg}, lưu nhật ký kiểm toán nội bộ (không gửi email cho khách).",
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'http_status' => 500, 'reason' => 'db_error', 'message' => 'Lỗi hệ thống khi đóng yêu cầu quá hạn lưu trú.'];
        }
    }
}

if (defined('BO_YCDP_FUNCTIONS_ONLY') && BO_YCDP_FUNCTIONS_ONLY === true) {
    return;
}

if (!isLoggedIn()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || isApiOrJsonRequest()) {
        http_response_code(401);
        echo 'Vui lòng đăng nhập.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$userId    = currentUserId();
$userRole  = currentUserRole();
$isOps     = canAccessOperations();
$isPartner = isHotelAdmin();
if (!$isOps && !$isPartner) {
    renderBookingOne403Page('Bạn không có quyền truy cập trang yêu cầu đặt phòng.');
}

$db = (new Database())->getConnection();
$partnerHotels = [];
$activeScopeHid = 0;
if ($isOps) {
    $allowedIds = null; // toàn bộ
} else {
    $partnerHotels = getManageableHotelsForPartner($db, $userId, $userRole);
    $allowedIds    = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $partnerHotels);

    // [BC159 / SEC-04] Chặn chặt tham số hotel_id / switch_hotel_id vượt phạm vi được phân công
    $reqScopeHid = isset($_GET['switch_hotel_id'])
        ? (int)$_GET['switch_hotel_id']
        : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : null);
    if ($reqScopeHid !== null && $reqScopeHid > 0 && !in_array($reqScopeHid, $allowedIds, true)) {
        renderBookingOne403Page(
            'Bạn không có quyền truy cập yêu cầu đặt phòng của khách sạn #' . $reqScopeHid . ' (ngoài phạm vi được phân công).',
            BASE_URL . 'admin/yeu-cau-dat-phong/',
            'Quay về Yêu cầu đặt phòng'
        );
    }
    $activeScopeHid = resolvePartnerActiveHotelScope($partnerHotels);
}

$flash    = '';
$flashErr = '';
if (!empty($_SESSION['admin_service_flash'])) {
    $flash = (string)$_SESSION['admin_service_flash'];
    unset($_SESSION['admin_service_flash']);
}
if (!empty($_SESSION['admin_service_flash_err'])) {
    $flashErr = (string)$_SESSION['admin_service_flash_err'];
    unset($_SESSION['admin_service_flash_err']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $flashErr = 'Phiên làm việc không hợp lệ (CSRF).';
    } else {
        if (($_POST['service_action'] ?? '') === 'update') {
            $sid = (int)($_POST['service_id'] ?? 0);
            $sst = (string)($_POST['service_status'] ?? '');
            $allowedSvc = ['cho_xac_nhan', 'da_xac_nhan', 'tu_choi'];
            $chk = $db->prepare('SELECT ycd.Ma_Yeu_Cau_Dich_Vu, y.Ma_Khach_San FROM YEU_CAU_DAT_PHONG_DICHVU ycd JOIN YEU_CAU_DAT_PHONG y ON y.Ma_Yeu_Cau = ycd.Ma_Yeu_Cau WHERE ycd.Ma_Yeu_Cau_Dich_Vu = :s');
            $chk->execute([':s' => $sid]);
            $svc = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$svc) {
                http_response_code(404);
                $flashErr = 'Không tìm thấy yêu cầu dịch vụ đi kèm.';
            } elseif ($allowedIds !== null && !in_array((int)$svc['Ma_Khach_San'], $allowedIds, true)) {
                http_response_code(403);
                $flashErr = 'Bạn không có quyền xử lý dịch vụ của khách sạn ngoài phạm vi được giao.';
            } elseif (!in_array($sst, $allowedSvc, true)) {
                http_response_code(400);
                $flashErr = 'Trạng thái dịch vụ không hợp lệ.';
            } else {
                $db->prepare('UPDATE YEU_CAU_DAT_PHONG_DICHVU SET Trang_Thai = :st, Nguoi_Xu_Ly = :u, Ngay_Xu_Ly = NOW(), Ghi_Chu_Xu_Ly = :g WHERE Ma_Yeu_Cau_Dich_Vu = :s')
                   ->execute([
                       ':st' => $sst,
                       ':u'  => $userId,
                       ':g'  => 'Cập nhật nội bộ (chưa phải xác nhận chính thức từ khách sạn)',
                       ':s'  => $sid,
                   ]);
                $_SESSION['admin_service_flash'] = 'Đã cập nhật trạng thái dịch vụ đi kèm #' . $sid . ' và ghi nhận người xử lý.';
                header('Location: ' . BASE_URL . 'admin/yeu-cau-dat-phong/');
                exit;
            }
        } elseif (($_POST['request_action'] ?? '') === 'quick_claim') {
            $claimId = (int)($_POST['request_id'] ?? $_POST['id'] ?? 0);
            $stClaim = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Khach_San, Trang_Thai FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau = :id LIMIT 1');
            $stClaim->execute([':id' => $claimId]);
            $claimReq = $stClaim->fetch(PDO::FETCH_ASSOC);
            if (!$claimReq) {
                $flashErr = 'Không tìm thấy yêu cầu đặt phòng.';
            } elseif ($allowedIds !== null && !in_array((int)$claimReq['Ma_Khach_San'], $allowedIds, true)) {
                http_response_code(403);
                $flashErr = 'Bạn không có quyền tiếp nhận yêu cầu này.';
            } elseif ((string)$claimReq['Trang_Thai'] !== 'cho_xu_ly') {
                $flash = 'Yêu cầu #' . $claimId . ' đã được tiếp nhận trước đó.';
            } else {
                $db->prepare("UPDATE YEU_CAU_DAT_PHONG SET Trang_Thai = 'dang_lien_he', Ghi_Chu_Xu_Ly = COALESCE(NULLIF(Ghi_Chu_Xu_Ly,''), 'Nhân viên vận hành tiếp nhận xử lý nhanh') WHERE Ma_Yeu_Cau = :id")
                   ->execute([':id' => $claimId]);
                try {
                    $db->prepare("INSERT INTO LICH_SU_YEU_CAU_DAT_PHONG (Ma_Yeu_Cau, Trang_Thai_Cu, Trang_Thai_Moi, Ghi_Chu, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien) VALUES (:id, 'cho_xu_ly', 'dang_lien_he', 'Nhận xử lý nhanh (1-click)', :uid, :role)")
                       ->execute([':id' => $claimId, ':uid' => $userId, ':role' => $userRole]);
                } catch (Throwable $e) {
                    // Bỏ qua an toàn nếu bảng lịch sử khác cột
                }
                $flash = 'Đã tiếp nhận xử lý nhanh yêu cầu #' . $claimId . ' (chuyển sang Đang liên hệ).';
            }
        } elseif (($_POST['request_action'] ?? '') === 'close_expired') {
            $expId     = (int)($_POST['id'] ?? 0);
            $expReason = (string)($_POST['expiry_reason'] ?? '');
            $expRes    = boCloseExpiredConsultationRequest($db, $expId, $userId, $userRole, $allowedIds, $expReason);
            if (!empty($expRes['success'])) {
                $flash = (string)$expRes['message'];
            } else {
                http_response_code((int)($expRes['http_status'] ?? 400));
                $flashErr = (string)($expRes['message'] ?? 'Không thể đóng yêu cầu quá hạn.');
            }
        } else {
            $id     = (int)($_POST['id'] ?? 0);
            $newSt  = (string)($_POST['trang_thai'] ?? '');
            $note   = mb_substr(trim((string)($_POST['ghi_chu'] ?? '')), 0, 500, 'UTF-8');
            $nguon  = mb_substr(trim((string)($_POST['nguon_xac_nhan'] ?? '')), 0, 255, 'UTF-8');
            $bangCh = mb_substr(trim((string)($_POST['bang_chung_xac_nhan'] ?? '')), 0, 500, 'UTF-8');
            $allowedTargets = ['dang_lien_he', 'cho_khach_san_xac_nhan', 'da_xac_nhan', 'tu_choi'];
            $row = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Khach_San, Ngay_Tra, Trang_Thai FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau = :id');
            $row->execute([':id' => $id]);
            $req = $row->fetch(PDO::FETCH_ASSOC);
            $reqIsPastCheckout = $req && !empty($req['Ngay_Tra']) && substr((string)$req['Ngay_Tra'], 0, 10) < date('Y-m-d');
            if (!$req) {
                http_response_code(404);
                $flashErr = 'Không tìm thấy yêu cầu.';
            } elseif ($allowedIds !== null && !in_array((int)$req['Ma_Khach_San'], $allowedIds, true)) {
                http_response_code(403);
                $flashErr = 'Bạn không có quyền xử lý yêu cầu của khách sạn này.';
            } elseif (!in_array($newSt, $allowedTargets, true)) {
                http_response_code(400);
                $flashErr = 'Trạng thái không hợp lệ.';
            } elseif (!in_array($req['Trang_Thai'], brOpenStatuses(), true)) {
                http_response_code(409);
                $flashErr = 'Yêu cầu đã ở trạng thái cuối, không thể thay đổi.';
            } elseif ($newSt === 'da_xac_nhan' && $reqIsPastCheckout) {
                http_response_code(409);
                $flashErr = 'Không thể đánh dấu "Đã được khách sạn xác nhận" cho yêu cầu có ngày lưu trú đã qua. Vui lòng dùng thao tác "Đóng do quá hạn lưu trú" hoặc hướng dẫn khách tạo yêu cầu mới.';
            } elseif ($newSt === 'da_xac_nhan' && ($nguon === '' || $bangCh === '')) {
                http_response_code(400);
                $flashErr = 'Chỉ được chuyển sang "Đã được khách sạn xác nhận" khi nhập đầy đủ Nguồn xác nhận và Bằng chứng xác nhận.';
            } elseif ($newSt === 'tu_choi' && $note === '') {
                http_response_code(400);
                $flashErr = 'Vui lòng nhập lý do khi từ chối yêu cầu.';
            } else {
                $db->beginTransaction();
                try {
                    $lockRow = $db->prepare('SELECT Ma_Yeu_Cau, Ma_Khach_San, Trang_Thai FROM YEU_CAU_DAT_PHONG WHERE Ma_Yeu_Cau = :id FOR UPDATE');
                    $lockRow->execute([':id' => $id]);
                    $locked = $lockRow->fetch(PDO::FETCH_ASSOC);
                    if (!$locked) {
                        $db->rollBack();
                        http_response_code(404);
                        $flashErr = 'Không tìm thấy yêu cầu.';
                    } elseif ($allowedIds !== null && !in_array((int)$locked['Ma_Khach_San'], $allowedIds, true)) {
                        $db->rollBack();
                        http_response_code(403);
                        $flashErr = 'Bạn không có quyền xử lý yêu cầu của khách sạn này.';
                    } elseif (!in_array($locked['Trang_Thai'], brOpenStatuses(), true)) {
                        $db->rollBack();
                        http_response_code(409);
                        $flashErr = 'Yêu cầu đã ở trạng thái cuối, không thể thay đổi.';
                    } elseif ($locked['Trang_Thai'] === $newSt) {
                        $db->rollBack();
                        http_response_code(409);
                        $flashErr = 'Yêu cầu đã ở trạng thái này rồi.';
                    } else {
                        $up = $db->prepare("UPDATE YEU_CAU_DAT_PHONG SET Trang_Thai = :st, Ghi_Chu_Xu_Ly = :nt, Nguon_Xac_Nhan = COALESCE(NULLIF(:nx,''), Nguon_Xac_Nhan), Bang_Chung_Xac_Nhan = COALESCE(NULLIF(:bc,''), Bang_Chung_Xac_Nhan), Nguoi_Xu_Ly = :u, Ngay_Xu_Ly = NOW() WHERE Ma_Yeu_Cau = :id AND Trang_Thai = :old_st");
                        $up->execute([
                            ':st'     => $newSt,
                            ':nt'     => ($note !== '' ? $note : null),
                            ':nx'     => $nguon,
                            ':bc'     => $bangCh,
                            ':u'      => $userId,
                            ':id'     => $id,
                            ':old_st' => $locked['Trang_Thai'],
                        ]);
                        if ($up->rowCount() !== 1) {
                            $db->rollBack();
                            $flashErr = 'Yêu cầu vừa được cập nhật bởi phiên khác. Vui lòng tải lại trang.';
                        } else {
                            $db->prepare('INSERT INTO LICH_SU_YEU_CAU_DAT_PHONG (Ma_Yeu_Cau, Trang_Thai_Cu, Trang_Thai_Moi, Nguon_Xac_Nhan, Bang_Chung_Xac_Nhan, Ghi_Chu, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien) VALUES (:id, :old, :new, :nx, :bc, :gc, :u, :role)')
                               ->execute([
                                   ':id'   => $id,
                                   ':old'  => $locked['Trang_Thai'],
                                   ':new'  => $newSt,
                                   ':nx'   => ($nguon !== '' ? $nguon : null),
                                   ':bc'   => ($bangCh !== '' ? $bangCh : null),
                                   ':gc'   => ($note !== '' ? $note : null),
                                   ':u'    => $userId,
                                   ':role' => $userRole,
                               ]);
                            $db->commit();
                            $stLabelMap = brStatusMeta();
                            $newLbl = $stLabelMap[$newSt]['label'] ?? 'Đã cập nhật';
                            $flash = 'Đã cập nhật yêu cầu #' . $id . ' sang "' . $newLbl . '" và lưu nhật ký xử lý.';
                        }
                    }
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $flashErr = 'Lỗi khi cập nhật trạng thái yêu cầu.';
                }
            }
        }
    }
}

$filterSt   = trim((string)($_GET['status'] ?? ''));
$searchQ    = trim((string)($_GET['q'] ?? ''));
$dateFrom   = trim((string)($_GET['date_from'] ?? ''));
$dateTo     = trim((string)($_GET['date_to'] ?? ''));
$focusId    = max(0, (int)($_GET['id'] ?? 0));
if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}

$meta = brStatusMeta();
$scopeWhere = [];
if ($allowedIds !== null) {
    if ($activeScopeHid > 0 && in_array($activeScopeHid, $allowedIds, true)) {
        $scopeWhere[] = 'y.Ma_Khach_San = ' . (int)$activeScopeHid;
    } elseif (!$allowedIds) {
        $scopeWhere[] = '1=0';
    } else {
        $scopeWhere[] = 'y.Ma_Khach_San IN (' . implode(',', array_map('intval', $allowedIds)) . ')';
    }
}

// Đếm đầy đủ theo phạm vi (không bị ảnh hưởng bởi bộ lọc trạng thái)
$kpiCounts = array_fill_keys(array_keys($meta), 0);
$scopeTotal = 0;
$cntSql = 'SELECT y.Trang_Thai, COUNT(*) AS cnt FROM YEU_CAU_DAT_PHONG y'
        . ($scopeWhere ? ' WHERE ' . implode(' AND ', $scopeWhere) : '')
        . ' GROUP BY y.Trang_Thai';
foreach ($db->query($cntSql)->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
    $sk = (string)$cRow['Trang_Thai'];
    $cv = (int)$cRow['cnt'];
    $scopeTotal += $cv;
    if (isset($kpiCounts[$sk])) {
        $kpiCounts[$sk] = $cv;
    }
}
$openTotal = (int)($kpiCounts['cho_xu_ly'] ?? 0)
           + (int)($kpiCounts['dang_lien_he'] ?? 0)
           + (int)($kpiCounts['cho_khach_san_xac_nhan'] ?? 0);
$confirmedTotal = (int)($kpiCounts['da_xac_nhan'] ?? 0);
$closedOtherTotal = (int)($kpiCounts['tu_choi'] ?? 0) + (int)($kpiCounts['da_huy'] ?? 0);

$where  = $scopeWhere;
$params = [];
if ($focusId > 0) {
    $where[]       = 'y.Ma_Yeu_Cau = :fid';
    $params[':fid'] = $focusId;
}
if ($filterSt !== '' && isset($meta[$filterSt])) {
    $where[]      = 'y.Trang_Thai = :st';
    $params[':st'] = $filterSt;
}
if ($searchQ !== '') {
    $where[]       = '(y.Ma_Tra_Cuu LIKE :q1 OR k.Ten_Khach_San LIKE :q2 OR y.Ho_Ten_Lien_He LIKE :q3 OR y.Email_Lien_He LIKE :q4 OR y.SDT_Lien_He LIKE :q5)';
    $qVal = '%' . $searchQ . '%';
    $params[':q1'] = $qVal;
    $params[':q2'] = $qVal;
    $params[':q3'] = $qVal;
    $params[':q4'] = $qVal;
    $params[':q5'] = $qVal;
}
if ($dateFrom !== '') {
    $where[]        = 'y.Ngay_Nhan >= :df';
    $params[':df']  = $dateFrom;
}
if ($dateTo !== '') {
    $where[]        = 'y.Ngay_Nhan <= :dt';
    $params[':dt']  = $dateTo;
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
$stCnt = $db->prepare("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG y JOIN KHACHSAN k ON k.Ma_Khach_San = y.Ma_Khach_San" . $whereSql);
$stCnt->execute($params);
$totalRows  = (int)$stCnt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$sql = "SELECT y.*, COALESCE(lp.Ten_Loai_Phong, 'Tư vấn lưu trú cấp khách sạn') AS Ten_Loai_Phong,
               k.Ten_Khach_San, u_proc.Ho_Ten AS Ten_Nguoi_Xu_Ly
        FROM YEU_CAU_DAT_PHONG y
        LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = y.Ma_Loai_Phong
        JOIN KHACHSAN k ON k.Ma_Khach_San = y.Ma_Khach_San
        LEFT JOIN NGUOIDUNG u_proc ON u_proc.Ma_Nguoi_Dung = y.Nguoi_Xu_Ly"
     . $whereSql
     . " ORDER BY FIELD(y.Trang_Thai,'cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan','da_xac_nhan','tu_choi','da_huy'), y.Ngay_Tao DESC LIMIT {$perPage} OFFSET {$offset}";
$st = $db->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$serviceByReq = [];
$logsByReq    = [];
if ($rows) {
    $reqIds = array_map(static fn($x) => (int)$x['Ma_Yeu_Cau'], $rows);
    $idList = implode(',', $reqIds);
    $qSvc = $db->query("SELECT ycd.Ma_Yeu_Cau, ycd.Ma_Yeu_Cau_Dich_Vu, dv.Ten_Dich_Vu, ycd.Trang_Thai FROM YEU_CAU_DAT_PHONG_DICHVU ycd JOIN DICHVU dv ON dv.Ma_Dich_Vu = ycd.Ma_Dich_Vu WHERE ycd.Ma_Yeu_Cau IN ({$idList})");
    foreach ($qSvc->fetchAll(PDO::FETCH_ASSOC) as $sv) {
        $serviceByReq[(int)$sv['Ma_Yeu_Cau']][] = $sv;
    }
    $qLogs = $db->query("SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien FROM LICH_SU_YEU_CAU_DAT_PHONG l LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Nguoi_Thuc_Hien WHERE l.Ma_Yeu_Cau IN ({$idList}) ORDER BY l.Ngay_Tao ASC");
    foreach ($qLogs->fetchAll(PDO::FETCH_ASSOC) as $lg) {
        $logsByReq[(int)$lg['Ma_Yeu_Cau']][] = $lg;
    }
}

$svcStatusLabelMap = [
    'cho_xac_nhan' => ['Chờ xác nhận', 'ha-badge--amber'],
    'da_xac_nhan'  => ['Đã xác nhận nội bộ', 'ha-badge--green'],
    'tu_choi'      => ['Từ chối dịch vụ', 'ha-badge--red'],
];
$csrf = generateCsrfToken();
$todayYmd = date('Y-m-d');
$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : 'Vận hành';

$pageTitle = 'Yêu cầu đặt phòng – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<style>
.yc-hero-pro {
    background: linear-gradient(135deg, #0f766e 0%, #0284c7 62%, #0ea5e9 100%);
    border-radius: 16px; padding: 20px 24px; color: #fff;
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;
    box-shadow: 0 10px 26px -10px rgba(2, 132, 199, 0.38);
}
.yc-hero-pro h1 { margin: 2px 0 4px; font-size: 20px; font-weight: 800; color: #fff; }
.yc-hero-pro p { margin: 0; font-size: 13px; color: rgba(255,255,255,0.92); }
.yc-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
@media (max-width: 1024px) { .yc-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px) { .yc-kpi-grid { grid-template-columns: 1fr; } }
.yc-kpi-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 16px 18px;
    text-decoration: none; color: inherit; display: flex; align-items: flex-start; justify-content: space-between; gap: 12px;
    box-shadow: 0 4px 14px -6px rgba(15,23,42,0.06); transition: transform .15s, border-color .15s;
}
.yc-kpi-card:hover { transform: translateY(-2px); border-color: #cbd5e1; }
.yc-kpi-ico { width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 17px; flex-shrink: 0; }
.yc-filter-grid {
    display: grid; grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr) minmax(0, 1fr) auto; gap: 12px; align-items: end;
}
@media (max-width: 900px) { .yc-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 560px) { .yc-filter-grid { grid-template-columns: 1fr; } }
.yc-log-details summary {
    cursor: pointer; font-size: 12.4px; font-weight: 700; color: #475569; user-select: none; list-style: none;
    display: inline-flex; align-items: center; gap: 6px; padding: 4px 0;
}
.yc-log-details summary::-webkit-details-marker { display: none; }
</style>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="yc-hero-pro">
        <div>
            <div style="font-size:11.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:rgba(255,255,255,0.86)">
                <i class="fa-solid fa-paper-plane"></i> Điều phối tư vấn &amp; đặt phòng
            </div>
            <h1>Quản lý Yêu cầu Đặt phòng</h1>
            <p>Tiếp nhận, liên hệ khách hàng và xác nhận phòng theo yêu cầu — không thu tiền trực tuyến.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($isOps): ?>
            <a href="<?= BASE_URL ?>admin/ho-tro-don/" style="display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;background:rgba(255,255,255,0.18);color:#fff;font-weight:600;font-size:13px;text-decoration:none;border:1px solid rgba(255,255,255,0.32)">
                <i class="fa-solid fa-headset"></i> Hỗ trợ đơn
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/" style="display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;background:#fff;color:#0f766e;font-weight:700;font-size:13px;text-decoration:none">
                <i class="fa-solid fa-arrow-left"></i> Về tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ KPI TỔNG QUAN YÊU CẦU ═══ -->
    <section class="yc-kpi-grid">
        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="yc-kpi-card">
            <div>
                <div style="font-size:12.2px;font-weight:600;color:#64748b">Tổng yêu cầu</div>
                <div style="font-size:24px;font-weight:800;color:#0f172a;margin:4px 0"><?= number_format($scopeTotal) ?></div>
                <div style="font-size:11.8px;color:#64748b">Khớp bộ lọc: <?= number_format($totalRows) ?></div>
            </div>
            <div class="yc-kpi-ico" style="background:#eff6ff;color:#0284c7"><i class="fa-solid fa-inbox"></i></div>
        </a>
        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?status=cho_xu_ly" class="yc-kpi-card" style="<?= $openTotal > 0 ? 'border-color:#fcd34d;background:#fffdf5' : '' ?>">
            <div>
                <div style="font-size:12.2px;font-weight:600;color:#64748b">Đang mở cần xử lý</div>
                <div style="font-size:24px;font-weight:800;color:<?= $openTotal > 0 ? '#d97706' : '#0f172a' ?>;margin:4px 0"><?= number_format($openTotal) ?></div>
                <div style="font-size:11.8px;color:#64748b">Chờ xử lý: <?= (int)$kpiCounts['cho_xu_ly'] ?> · Đang liên hệ: <?= (int)$kpiCounts['dang_lien_he'] ?></div>
            </div>
            <div class="yc-kpi-ico" style="background:#fffbeb;color:#d97706"><i class="fa-solid fa-clock"></i></div>
        </a>
        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?status=da_xac_nhan" class="yc-kpi-card">
            <div>
                <div style="font-size:12.2px;font-weight:600;color:#64748b">Đã được KS xác nhận</div>
                <div style="font-size:24px;font-weight:800;color:#059669;margin:4px 0"><?= number_format($confirmedTotal) ?></div>
                <div style="font-size:11.8px;color:#64748b">Đã lưu bằng chứng xác nhận</div>
            </div>
            <div class="yc-kpi-ico" style="background:#ecfdf5;color:#059669"><i class="fa-solid fa-circle-check"></i></div>
        </a>
        <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?status=tu_choi" class="yc-kpi-card">
            <div>
                <div style="font-size:12.2px;font-weight:600;color:#64748b">Không đáp ứng / Đã hủy</div>
                <div style="font-size:24px;font-weight:800;color:#475569;margin:4px 0"><?= number_format($closedOtherTotal) ?></div>
                <div style="font-size:11.8px;color:#64748b">Từ chối: <?= (int)$kpiCounts['tu_choi'] ?> · Khách hủy: <?= (int)$kpiCounts['da_huy'] ?></div>
            </div>
            <div class="yc-kpi-ico" style="background:#f1f5f9;color:#64748b"><i class="fa-solid fa-ban"></i></div>
        </a>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($flash, $flashErr) ?>
    <?php else: ?>
        <?php if ($flash !== ''): ?><div class="ha-alert ha-alert--success"><?= e($flash) ?></div><?php endif; ?>
        <?php if ($flashErr !== ''): ?><div class="ha-alert ha-alert--error"><?= e($flashErr) ?></div><?php endif; ?>
    <?php endif; ?>

    <!-- ═══ BỘ LỌC & TAB TRẠNG THÁI GỌN GÀNG TRONG 1 KHỐI RÕ RÀNG ═══ -->
    <section class="ha-card ha-card--tight">
        <div class="bo-adm-tabs" style="margin-bottom:14px">
            <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="bo-adm-tab-btn <?= ($filterSt === '' && $focusId === 0) ? 'is-active' : '' ?>" style="text-decoration:none">
                Tất cả <span class="bo-adm-tab-cnt"><?= $scopeTotal ?></span>
            </a>
            <?php foreach ($meta as $mk => $mv): ?>
            <a href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/?status=<?= urlencode($mk) ?>"
               class="bo-adm-tab-btn <?= $filterSt === $mk ? 'is-active' : '' ?>" style="text-decoration:none">
                <?= e($mv['label']) ?> <span class="bo-adm-tab-cnt"><?= (int)($kpiCounts[$mk] ?? 0) ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <form method="GET" action="<?= BASE_URL ?>admin/yeu-cau-dat-phong/" class="yc-filter-grid">
            <?php if ($filterSt !== ''): ?>
            <input type="hidden" name="status" value="<?= e($filterSt) ?>">
            <?php endif; ?>
            <div>
                <label class="ha-label" for="ycFilterQ">Tìm kiếm nhanh</label>
                <input id="ycFilterQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Mã tra cứu, khách sạn, tên khách, SĐT...">
            </div>
            <div>
                <label class="ha-label" for="ycFilterFrom">Nhận phòng từ ngày</label>
                <input id="ycFilterFrom" type="date" name="date_from" class="ha-input" value="<?= e($dateFrom) ?>">
            </div>
            <div>
                <label class="ha-label" for="ycFilterTo">Đến ngày</label>
                <input id="ycFilterTo" type="date" name="date_to" class="ha-input" value="<?= e($dateTo) ?>">
            </div>
            <div style="display:flex;gap:8px">
                <button class="ha-btn ha-btn--primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a class="ha-btn ha-btn--soft" href="<?= BASE_URL ?>admin/yeu-cau-dat-phong/">Đặt lại</a>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH YÊU CẦU TƯ VẤN (BẢNG GỌN) + POPUP XỬ LÝ NỔI ═══ -->
    <?php
    $reqBaseParams = array_filter([
        'status'    => $filterSt,
        'q'         => $searchQ,
        'date_from' => $dateFrom,
        'date_to'   => $dateTo,
        'page'      => $page > 1 ? $page : '',
    ], static fn($v) => $v !== '' && $v !== 0);
    $reqCloseUrl = BASE_URL . 'admin/yeu-cau-dat-phong/' . (!empty($reqBaseParams) ? ('?' . http_build_query($reqBaseParams)) : '');
    $reqBuildRowUrl = static function (int $rid) use ($reqBaseParams): string {
        $p = $reqBaseParams;
        $p['id'] = $rid;
        return BASE_URL . 'admin/yeu-cau-dat-phong/?' . http_build_query($p);
    };
    $focusRow = null;
    if ($focusId > 0) {
        foreach ($rows as $_candidateRow) {
            if ((int)$_candidateRow['Ma_Yeu_Cau'] === $focusId) {
                $focusRow = $_candidateRow;
                break;
            }
        }
    }
    ?>
    <?php if (empty($rows)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Không có yêu cầu đặt phòng phù hợp', 'Thử thay đổi từ khóa tìm kiếm, trạng thái hoặc khoảng ngày nhận phòng.', 'fa-inbox', 'Xem tất cả yêu cầu', BASE_URL . 'admin/yeu-cau-dat-phong/')
            : '<div class="ha-empty"><i class="fa-solid fa-inbox"></i><p>Chưa có yêu cầu đặt phòng nào phù hợp.</p></div>' ?>
    </section>
    <?php else: ?>
    <section class="ha-card" id="reqListCard" style="scroll-margin-top:84px">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách yêu cầu đặt phòng (<?= number_format($totalRows) ?>)</h2>
                <p class="ha-card-sub">Bấm <strong>Xem / Xử lý</strong> để mở bảng chi tiết nổi, xem gợi ý tổ hợp phòng và cập nhật tiến độ tư vấn.</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr>
                        <th style="min-width:155px">Mã yêu cầu</th>
                        <th style="min-width:230px">Khách sạn &amp; Hạng phòng</th>
                        <th style="min-width:190px">Khách hàng</th>
                        <th style="min-width:210px">Lịch lưu trú</th>
                        <th style="min-width:145px">Trạng thái</th>
                        <th style="text-align:right;min-width:140px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r):
                        $reqId      = (int)$r['Ma_Yeu_Cau'];
                        $isOpen     = in_array((string)$r['Trang_Thai'], brOpenStatuses(), true);
                        $isPast     = !empty($r['Ngay_Tra']) && substr((string)$r['Ngay_Tra'], 0, 10) < $todayYmd;
                        $dateRng    = function_exists('admFormatDateRange') ? admFormatDateRange((string)$r['Ngay_Nhan'], (string)$r['Ngay_Tra']) : (date('d/m/Y', strtotime((string)$r['Ngay_Nhan'])) . ' → ' . date('d/m/Y', strtotime((string)$r['Ngay_Tra'])));
                        $createdFmt = function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Tao']) : date('d/m/Y H:i', strtotime((string)$r['Ngay_Tao']));
                        $typeLabel  = ((string)($r['Loai_Yeu_Cau'] ?? '') === 'tu_van_khach_san') ? 'Tư vấn cấp KS' : 'Chọn hạng phòng';
                        $rowOpenUrl = $reqBuildRowUrl($reqId);
                    ?>
                    <tr <?= $focusId === $reqId ? 'style="background:#eff6ff"' : '' ?>>
                        <td style="vertical-align:top">
                            <a href="<?= e($rowOpenUrl) ?>" style="font-weight:800;color:#2563eb;text-decoration:none;font-size:13px;display:block">
                                #<?= $reqId ?> · <?= e((string)$r['Ma_Tra_Cuu']) ?>
                            </a>
                            <div style="font-size:11.6px;color:#64748b;margin-top:4px"><?= e($createdFmt) ?></div>
                            <span class="ha-badge ha-badge--slate" style="font-size:10.5px;padding:2px 7px;margin-top:5px"><?= e($typeLabel) ?></span>
                        </td>
                        <td style="vertical-align:top">
                            <strong style="font-size:13.2px;color:#0f172a;display:block"><?= e((string)$r['Ten_Khach_San']) ?></strong>
                            <div style="font-size:12px;color:#475569;margin-top:4px">
                                <i class="fa-solid fa-bed" style="font-size:10.5px;color:#0284c7;margin-right:4px"></i><?= e((string)$r['Ten_Loai_Phong']) ?>
                            </div>
                            <?php if (!empty($serviceByReq[$reqId])): ?>
                            <div style="margin-top:5px">
                                <span class="ha-badge ha-badge--blue" style="font-size:10.5px;padding:2px 7px">
                                    <i class="fa-solid fa-concierge-bell"></i> <?= count($serviceByReq[$reqId]) ?> dịch vụ quan tâm
                                </span>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td style="vertical-align:top">
                            <strong style="font-size:13px;color:#0f172a;display:block"><?= e((string)$r['Ho_Ten_Lien_He']) ?></strong>
                            <div style="font-size:12px;color:#334155;margin-top:4px;white-space:nowrap">
                                <i class="fa-solid fa-phone" style="font-size:10.5px;color:#0284c7;margin-right:4px"></i><?= e((string)$r['SDT_Lien_He']) ?>
                            </div>
                            <?php if (!empty($r['Email_Lien_He'])): ?>
                            <div style="font-size:11.5px;color:#64748b;margin-top:2px;word-break:break-word"><?= e((string)$r['Email_Lien_He']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="vertical-align:top">
                            <div style="display:inline-flex;align-items:center;gap:6px;padding:4px 9px;border-radius:8px;background:#f1f5f9;color:#334155;font-size:11.8px;font-weight:600;white-space:nowrap">
                                <i class="fa-regular fa-calendar" style="color:#0284c7"></i> <?= e($dateRng) ?>
                            </div>
                            <div style="font-size:12px;color:#475569;margin-top:5px">
                                <strong><?= (int)$r['So_Phong'] ?> phòng</strong> · <?= (int)$r['So_Nguoi_Lon'] ?> người lớn<?= (int)$r['So_Tre_Em'] > 0 ? (', ' . (int)$r['So_Tre_Em'] . ' trẻ em') : '' ?>
                            </div>
                        </td>
                        <td style="vertical-align:top">
                            <div style="display:flex;flex-direction:column;gap:5px;align-items:flex-start">
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$r['Trang_Thai']) : '<span class="ha-badge ha-badge--amber">' . e($meta[$r['Trang_Thai']]['label'] ?? 'Chờ xử lý') . '</span>' ?>
                                <?php if ($isOpen && $isPast): ?>
                                <span class="ha-badge ha-badge--red" style="font-size:10.5px;padding:2px 7px"><i class="fa-solid fa-clock"></i> Ngày ở đã qua</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td style="vertical-align:top;text-align:right">
                            <div style="display:flex;flex-direction:column;gap:6px;align-items:flex-end">
                                <a href="<?= e($rowOpenUrl) ?>" class="ha-btn ha-btn--sm <?= $isOpen ? 'ha-btn--primary' : 'ha-btn--soft-blue' ?>" style="white-space:nowrap">
                                    <i class="fa-regular <?= $isOpen ? 'fa-pen-to-square' : 'fa-eye' ?>"></i> <?= $isOpen ? 'Xử lý' : 'Xem' ?>
                                </a>
                                <?php if ((string)$r['Trang_Thai'] === 'cho_xu_ly' && !$isPast): ?>
                                <form method="POST" action="<?= e($reqCloseUrl) ?>" style="margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="request_action" value="quick_claim">
                                    <input type="hidden" name="id" value="<?= $reqId ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-blue" style="white-space:nowrap" title="Nhận xử lý & chuyển sang Đang liên hệ">
                                        <i class="fa-solid fa-phone-volume"></i> Nhận xử lý
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($focusRow):
        $r          = $focusRow;
        $reqId      = (int)$r['Ma_Yeu_Cau'];
        $isOpen     = in_array((string)$r['Trang_Thai'], brOpenStatuses(), true);
        $isPast     = !empty($r['Ngay_Tra']) && substr((string)$r['Ngay_Tra'], 0, 10) < $todayYmd;
        $dateRng    = function_exists('admFormatDateRange') ? admFormatDateRange((string)$r['Ngay_Nhan'], (string)$r['Ngay_Tra']) : (date('d/m/Y', strtotime((string)$r['Ngay_Nhan'])) . ' → ' . date('d/m/Y', strtotime((string)$r['Ngay_Tra'])));
        $createdFmt = function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Tao']) : date('d/m/Y H:i', strtotime((string)$r['Ngay_Tao']));
        $typeLabel  = ((string)($r['Loai_Yeu_Cau'] ?? '') === 'tu_van_khach_san') ? 'Tư vấn cấp khách sạn' : 'Chọn hạng phòng';
    ?>
    <div class="ha-bk-modal-backdrop" id="admReqDetailModal" role="dialog" aria-modal="true" aria-label="Chi tiết yêu cầu #<?= $reqId ?>" data-close-url="<?= e($reqCloseUrl) ?>">
    <section class="ha-bk-modal-dialog">
        <div class="ha-card-head" style="margin-bottom:14px">
            <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px">
                    <span class="adm-code-pill">#<?= $reqId ?> · <?= e((string)$r['Ma_Tra_Cuu']) ?></span>
                    <strong style="font-size:16px;color:#0f172a"><?= e((string)$r['Ten_Khach_San']) ?></strong>
                    <span class="ha-badge ha-badge--slate"><?= e($typeLabel) ?></span>
                    <?php if ($isOpen && $isPast): ?>
                    <span class="ha-badge ha-badge--red"><i class="fa-solid fa-clock"></i> Ngày lưu trú đã qua</span>
                    <?php endif; ?>
                </div>
                <div style="font-size:12.5px;color:#64748b">
                    Tạo lúc <?= e($createdFmt) ?> · Hạng phòng: <strong style="color:#334155"><?= e((string)$r['Ten_Loai_Phong']) ?></strong>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$r['Trang_Thai']) : '<span class="ha-badge ha-badge--amber">' . e($meta[$r['Trang_Thai']]['label'] ?? 'Chờ xử lý') . '</span>' ?>
                <a href="<?= e($reqCloseUrl) ?>" class="ha-btn ha-btn--soft ha-btn--sm" title="Đóng (Esc)"><i class="fa-solid fa-xmark"></i> Đóng</a>
            </div>
        </div>

        <div class="ha-field-grid-2" style="margin-bottom:14px">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin lưu trú</div>
                <div class="ha-field-val">
                    <?= e($dateRng) ?> · <?= (int)$r['So_Phong'] ?> phòng ·
                    <?= (int)$r['So_Nguoi_Lon'] ?> người lớn<?= (int)$r['So_Tre_Em'] > 0 ? (', ' . (int)$r['So_Tre_Em'] . ' trẻ em') : '' ?>
                </div>
                <?php if ($isOpen && !$isPast):
                    $reqNightsAdv = max(1, (int)round((strtotime((string)$r['Ngay_Tra']) - strtotime((string)$r['Ngay_Nhan'])) / 86400));
                    $reqCtxAdv    = ['label_vi' => 'Tư vấn lưu trú'];
                    $reqComboAdv  = null;
                    $reqSvcAdv    = null;
                    try {
                        if (function_exists('boInferSituationalTripPersona')) {
                            $reqCtxAdv = boInferSituationalTripPersona((int)$r['So_Nguoi_Lon'], (int)$r['So_Tre_Em'], $reqNightsAdv, max(1, (int)$r['So_Phong']), substr((string)$r['Ngay_Nhan'], 0, 10), '');
                        }
                        if (function_exists('brSuggestMultiRoomCombosForHotel')) {
                            $reqComboAdv = brSuggestMultiRoomCombosForHotel($db, (int)$r['Ma_Khach_San'], (int)$r['So_Nguoi_Lon'], (int)$r['So_Tre_Em'], substr((string)$r['Ngay_Nhan'], 0, 10), substr((string)$r['Ngay_Tra'], 0, 10), 'auto');
                        }
                        if (function_exists('brRecommendServicesForCheckout')) {
                            $reqSvcAdv = brRecommendServicesForCheckout($db, (int)$r['Ma_Khach_San'], !empty($r['Ma_Loai_Phong']) ? (int)$r['Ma_Loai_Phong'] : null, (int)$r['So_Nguoi_Lon'], (int)$r['So_Tre_Em'], $reqNightsAdv, '', [], 2, null, substr((string)$r['Ngay_Tra'], 0, 10), max(1, (int)$r['So_Phong']), !empty($r['Ma_Loai_Phong']) ? [(int)$r['Ma_Loai_Phong']] : [], substr((string)$r['Ngay_Nhan'], 0, 10));
                        }
                    } catch (Throwable $_advEx) {
                        // Không để lỗi phụ trợ làm ngắt giao diện popup
                    }
                ?>
                <div style="margin-top:8px;padding:8px 10px;border-radius:8px;background:#f0f9ff;border:1px solid #bae6fd;font-size:12px;color:#0c4a6e;line-height:1.5">
                    <div><strong>Ngữ cảnh chuyến đi:</strong> <?= e((string)($reqCtxAdv['label_vi'] ?? 'Tiêu chuẩn')) ?> (<?= $reqNightsAdv ?> đêm)</div>
                    <?php if (is_array($reqComboAdv) && !empty($reqComboAdv['best_plan'])): ?>
                    <div><strong>Tổ hợp phòng đề xuất:</strong> <?= e((string)$reqComboAdv['best_plan']['label']) ?></div>
                    <?php endif; ?>
                    <?php if (is_array($reqSvcAdv) && !empty($reqSvcAdv['recommended'])): ?>
                    <div><strong>Dịch vụ phù hợp gợi ý tư vấn:</strong> <?= e(implode(', ', array_map(static fn($s) => (string)$s['service_name'], array_slice($reqSvcAdv['recommended'], 0, 2)))) ?></div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin liên hệ khách hàng</div>
                <div class="ha-field-val" style="line-height:1.6">
                    <strong><?= e((string)$r['Ho_Ten_Lien_He']) ?></strong><br>
                    SĐT: <?= e((string)$r['SDT_Lien_He']) ?><br>
                    Email: <?= e((string)$r['Email_Lien_He']) ?>
                </div>
            </div>
        </div>

        <?php if (!empty($r['Ghi_Chu_Khach'])): ?>
        <div style="margin-bottom:14px;padding:10px 12px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;font-size:13px;color:#334155">
            <strong><i class="fa-regular fa-comment-dots" style="color:#0284c7"></i> Ghi chú từ khách hàng:</strong>
            <?= e((string)$r['Ghi_Chu_Khach']) ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($serviceByReq[$reqId])): ?>
        <div style="margin-bottom:14px;padding:10px 12px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;font-size:13px">
            <div style="font-weight:800;color:#0369a1;margin-bottom:6px"><i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm khách quan tâm</div>
            <div style="display:flex;flex-direction:column;gap:8px">
                <?php foreach ($serviceByReq[$reqId] as $sv):
                    [$svLbl, $svCls] = $svcStatusLabelMap[(string)$sv['Trang_Thai']] ?? ['Chờ xác nhận', 'ha-badge--slate'];
                ?>
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;background:#fff;padding:7px 10px;border-radius:8px;border:1px solid #dbeafe">
                    <div>
                        <strong><?= e((string)$sv['Ten_Dich_Vu']) ?></strong>
                        <span class="ha-badge <?= e($svCls) ?>" style="margin-left:6px"><?= e($svLbl) ?></span>
                    </div>
                    <form method="POST" action="<?= e($reqBuildRowUrl($reqId)) ?>" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="service_action" value="update">
                        <input type="hidden" name="service_id" value="<?= (int)$sv['Ma_Yeu_Cau_Dich_Vu'] ?>">
                        <label for="ycSvcSt_<?= (int)$sv['Ma_Yeu_Cau_Dich_Vu'] ?>" class="sr-only">Trạng thái dịch vụ <?= e((string)$sv['Ten_Dich_Vu']) ?></label>
                        <select id="ycSvcSt_<?= (int)$sv['Ma_Yeu_Cau_Dich_Vu'] ?>" name="service_status" class="ha-select" style="width:auto;padding:5px 8px;font-size:12.5px">
                            <option value="cho_xac_nhan" <?= $sv['Trang_Thai'] === 'cho_xac_nhan' ? 'selected' : '' ?>>Chờ xác nhận</option>
                            <option value="da_xac_nhan" <?= $sv['Trang_Thai'] === 'da_xac_nhan' ? 'selected' : '' ?>>Đã xác nhận nội bộ</option>
                            <option value="tu_choi" <?= $sv['Trang_Thai'] === 'tu_choi' ? 'selected' : '' ?>>Từ chối dịch vụ</option>
                        </select>
                        <button class="ha-btn ha-btn--sm ha-btn--soft-blue" type="submit">Cập nhật DV</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($isOpen): ?>
        <?php if ($isPast):
            $pendingLinkedSvcs = array_values(array_filter(
                $serviceByReq[$reqId] ?? [],
                static fn(array $sv): bool => ((string)($sv['Trang_Thai'] ?? '')) === 'cho_xac_nhan'
            ));
            $pendingSvcIdsTxt = implode(', ', array_map(static fn(array $sv): string => '#' . (int)$sv['Ma_Yeu_Cau_Dich_Vu'], $pendingLinkedSvcs));
        ?>
        <form method="POST" action="<?= e($reqCloseUrl) ?>"
              style="padding:12px;border-radius:12px;background:#fef2f2;border:1px solid #fecaca;margin-bottom:12px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="request_action" value="close_expired">
            <input type="hidden" name="id" value="<?= $reqId ?>">
            <div style="font-size:12.5px;font-weight:800;color:#991b1b;margin-bottom:6px">
                <i class="fa-solid fa-calendar-xmark"></i> Đóng do quá hạn lưu trú (Nội bộ — không gửi email khách)
            </div>
            <div style="font-size:12px;color:#7f1d1d;margin-bottom:8px">
                Ngày trả phòng (<?= e(!empty($r['Ngay_Tra']) ? date('d/m/Y', strtotime((string)$r['Ngay_Tra'])) : '—') ?>) đã qua. Thao tác này chuyển yêu cầu #<?= $reqId ?> sang <strong>Không thể đáp ứng</strong><?= !empty($pendingLinkedSvcs) ? (' và đóng ' . count($pendingLinkedSvcs) . ' dịch vụ đi kèm đang chờ (' . e($pendingSvcIdsTxt) . ')') : '' ?>.
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
                <div style="flex:1 1 320px">
                    <label class="ha-label" for="ycExpReason_<?= $reqId ?>" style="color:#991b1b">Lý do đóng do quá hạn lưu trú (bắt buộc)</label>
                    <input id="ycExpReason_<?= $reqId ?>" type="text" name="expiry_reason" required minlength="5" maxlength="450" class="ha-input"
                           placeholder="VD: Ngày lưu trú đã qua (quá hạn), đóng nội bộ theo xác nhận vận hành">
                </div>
                <div>
                    <button type="submit" class="ha-btn" style="background:#b91c1c;color:#fff;border-color:#b91c1c">
                        <i class="fa-solid fa-box-archive"></i> Đóng do quá hạn
                    </button>
                </div>
            </div>
        </form>
        <?php endif; ?>
        <form method="POST" action="<?= e($reqCloseUrl) ?>"
              style="padding:14px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= $reqId ?>">
            <div style="font-size:12.5px;font-weight:800;color:#334155;margin-bottom:10px">
                <i class="fa-solid fa-sliders" style="color:#2563eb"></i> Cập nhật tiến độ xử lý yêu cầu #<?= $reqId ?>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">
                <div>
                    <label class="ha-label" for="ycUpdSt_<?= $reqId ?>">Trạng thái mới</label>
                    <select id="ycUpdSt_<?= $reqId ?>" name="trang_thai" class="ha-select">
                        <option value="dang_lien_he" <?= $r['Trang_Thai'] === 'cho_xu_ly' ? 'selected' : '' ?>>Đang liên hệ</option>
                        <option value="cho_khach_san_xac_nhan" <?= $r['Trang_Thai'] === 'dang_lien_he' ? 'selected' : '' ?>>Chờ khách sạn xác nhận</option>
                        <?php if (!$isPast): ?>
                        <option value="da_xac_nhan">Đã được khách sạn xác nhận</option>
                        <?php endif; ?>
                        <option value="tu_choi" <?= $isPast ? 'selected' : '' ?>>Không thể đáp ứng</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="ycUpdSrc_<?= $reqId ?>">Nguồn xác nhận</label>
                    <input id="ycUpdSrc_<?= $reqId ?>" type="text" name="nguon_xac_nhan" maxlength="255" class="ha-input" placeholder="Email/SĐT KS (khi xác nhận)">
                </div>
                <div>
                    <label class="ha-label" for="ycUpdProof_<?= $reqId ?>">Bằng chứng / Mã KS</label>
                    <input id="ycUpdProof_<?= $reqId ?>" type="text" name="bang_chung_xac_nhan" maxlength="500" class="ha-input" placeholder="Mã xác nhận KS (khi xác nhận)">
                </div>
                <div>
                    <label class="ha-label" for="ycUpdNote_<?= $reqId ?>">Ghi chú / Lý do từ chối</label>
                    <input id="ycUpdNote_<?= $reqId ?>" type="text" name="ghi_chu" maxlength="500" class="ha-input" placeholder="Nhập ghi chú xử lý...">
                </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px">
                <a href="<?= e($reqCloseUrl) ?>" class="ha-btn ha-btn--soft ha-btn--sm">Hủy</a>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Lưu cập nhật</button>
            </div>
        </form>
        <?php else:
            $fmtConfirmSrc = static function (?string $raw): string {
                $val = trim((string)$raw);
                $map = [
                    'dong_qua_han_luu_tru_noi_bo' => 'Đã đóng do quá hạn lưu trữ nội bộ',
                ];
                return $map[$val] ?? $val;
            };
            $isRejectedOrClosed = in_array((string)($r['Trang_Thai'] ?? ''), ['tu_choi', 'da_huy'], true);
            $auditBoxStyle = $isRejectedOrClosed
                ? 'padding:10px 12px;border-radius:10px;background:#f8fafc;border:1px solid #cbd5e1;font-size:13px;color:#334155;margin-bottom:8px'
                : 'padding:10px 12px;border-radius:10px;background:#f0fdf4;border:1px solid #bbf7d0;font-size:13px;color:#166534;margin-bottom:8px';
        ?>
            <?php if (!empty($r['Nguon_Xac_Nhan']) || !empty($r['Bang_Chung_Xac_Nhan'])): ?>
            <div style="<?= $auditBoxStyle ?>">
                <strong>Nguồn xác nhận:</strong> <?= e($fmtConfirmSrc($r['Nguon_Xac_Nhan'] ?? '')) ?> ·
                <strong>Bằng chứng:</strong> <?= e((string)($r['Bang_Chung_Xac_Nhan'] ?? '')) ?>
                <?php if (!empty($r['Ten_Nguoi_Xu_Ly'])): ?> · <strong>Người xử lý:</strong> <?= e((string)$r['Ten_Nguoi_Xu_Ly']) ?><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($r['Ghi_Chu_Xu_Ly'])): ?>
            <div style="font-size:13px;color:#334155"><strong>Ghi chú xử lý:</strong> <?= e((string)$r['Ghi_Chu_Xu_Ly']) ?></div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!empty($logsByReq[$reqId])): ?>
        <details class="yc-log-details" style="margin-top:12px;padding-top:10px;border-top:1px dashed #e2e8f0">
            <summary>
                <i class="fa-solid fa-clock-rotate-left" style="color:#0284c7"></i>
                <span>Xem nhật ký xử lý (<?= count($logsByReq[$reqId]) ?> mục)</span>
            </summary>
            <div style="display:flex;flex-direction:column;gap:6px;margin-top:8px;padding:10px 12px;border-radius:10px;background:#f8fafc;font-size:12.3px;color:#475569">
                <?php foreach ($logsByReq[$reqId] as $lg):
                    $lgTime = function_exists('admFormatDateTime') ? admFormatDateTime((string)$lg['Ngay_Tao']) : date('d/m/Y H:i', strtotime((string)$lg['Ngay_Tao']));
                    $lgActor = trim((string)($lg['Ten_Nguoi_Thuc_Hien'] ?? '')) ?: ('Tài khoản #' . (int)$lg['Nguoi_Thuc_Hien']);
                    $lgRole  = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)$lg['Vai_Tro_Thuc_Hien']) : 'Vận hành';
                    $lgSrcRaw = trim((string)($lg['Nguon_Xac_Nhan'] ?? ''));
                    $lgSrcFmt = $lgSrcRaw === 'dong_qua_han_luu_tru_noi_bo' ? 'Đã đóng do quá hạn lưu trữ nội bộ' : $lgSrcRaw;
                ?>
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px">
                    <span style="color:#64748b">[<?= e($lgTime) ?>]</span>
                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$lg['Trang_Thai_Cu']) : e($meta[$lg['Trang_Thai_Cu']]['label'] ?? '') ?>
                    <span>→</span>
                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('request', (string)$lg['Trang_Thai_Moi']) : e($meta[$lg['Trang_Thai_Moi']]['label'] ?? '') ?>
                    <span>· <strong><?= e($lgActor) ?></strong> (<?= e($lgRole) ?>)</span>
                    <?php if ($lgSrcFmt !== ''): ?><span>· Nguồn: <?= e($lgSrcFmt) ?></span><?php endif; ?>
                    <?php if (!empty($lg['Ghi_Chu'])): ?><span>· <?= e((string)$lg['Ghi_Chu']) ?></span><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
    </section>
    </div>
    <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
    (function () {
        var modal = document.getElementById('admReqDetailModal');
        if (!modal) return;
        var closeUrl = modal.getAttribute('data-close-url') || '';
        document.body.style.overflow = 'hidden';
        modal.addEventListener('click', function (e) {
            if (e.target === modal && closeUrl) window.location.href = closeUrl;
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && closeUrl) window.location.href = closeUrl;
        });
    })();
    </script>
    <?php endif; ?>
    <?php if (!empty($rows)):
    $pgFrom = $totalRows > 0 ? ($offset + 1) : 0;
    $pgTo   = min($totalRows, $offset + count($rows));
    $pgParams = array_filter([
        'status'    => $filterSt,
        'q'         => $searchQ,
        'date_from' => $dateFrom,
        'date_to'   => $dateTo,
        'id'        => $focusId > 0 ? $focusId : '',
    ], static fn($v) => $v !== '' && $v !== 0);
    $pgBuildUrl = static function (int $p) use ($pgParams): string {
        $q = $pgParams;
        $q['page'] = $p;
        return BASE_URL . 'admin/yeu-cau-dat-phong/?' . http_build_query($q);
    };
    ?>
    <section class="ha-card ha-card--tight">
        <div class="ha-pagination" style="margin-top:0;padding-top:0;border-top:0">
            <div>Hiển thị <strong><?= number_format($pgFrom) ?>–<?= number_format($pgTo) ?></strong> / <strong><?= number_format($totalRows) ?></strong> bản ghi &bull; Trang <strong><?= $page ?></strong> / <strong><?= $totalPages ?></strong></div>
            <?php if ($totalPages > 1): ?>
            <div class="ha-page-links">
                <?php if ($page > 1): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($page - 1)) ?>" aria-label="Trang trước"><i class="fa-solid fa-chevron-left"></i></a>
                <?php endif; ?>
                <?php
                $pgStart = max(1, $page - 2);
                $pgEnd   = min($totalPages, $page + 2);
                if ($pgStart > 1): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl(1)) ?>">1</a>
                <?php if ($pgStart > 2): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <?php endif;
                for ($i = $pgStart; $i <= $pgEnd; $i++): ?>
                <a class="ha-page-link<?= $i === $page ? ' is-active' : '' ?>" href="<?= e($pgBuildUrl($i)) ?>"><?= $i ?></a>
                <?php endfor;
                if ($pgEnd < $totalPages): ?>
                <?php if ($pgEnd < $totalPages - 1): ?><span class="ha-page-link" style="pointer-events:none;border-color:transparent">…</span><?php endif; ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($totalPages)) ?>"><?= $totalPages ?></a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                <a class="ha-page-link" href="<?= e($pgBuildUrl($page + 1)) ?>" aria-label="Trang sau"><i class="fa-solid fa-chevron-right"></i></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
