<?php
/**
 * admin/ho-tro-don/index.php
 * [BC159] Trung tâm Hỗ trợ Hủy, Đổi ngày & Xử lý Đơn Quá hạn (Admin v2).
 * Dành cho Nhân viên vận hành (operator) và Quản trị viên Tổng (admin).
 * Tái sử dụng trọn vẹn chuẩn vòng đời BC158 evaluateBookingLifecycleState() & calculateBookingPaymentBreakdown().
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
if (is_file(__DIR__ . '/../../includes/datetime-functions.php')) {
    require_once __DIR__ . '/../../includes/datetime-functions.php';
}
require_once __DIR__ . '/../../includes/booking-ops-functions.php';
require_once __DIR__ . '/../../includes/booking-management-functions.php';
if (is_file(__DIR__ . '/../../includes/data-scope-functions.php')) {
    require_once __DIR__ . '/../../includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireOperatorOrAdmin();

$db        = (new Database())->getConnection();
$actorId   = currentUserId();
$actorRole = currentUserRole();
$csrf      = generateCsrfToken();

// [BC172 Wave 4 / WR-ADM-014] Defensive check for additive YEU_CAU_GIA_HAN table
$hasExtReqTable = false;
try {
    $hasExtReqTable = (bool)$db->query("SHOW TABLES LIKE 'YEU_CAU_GIA_HAN'")->fetchColumn();
} catch (Throwable $tblErr) {
    $hasExtReqTable = false;
}

if (!function_exists('boOpsGetExtensionStatusMeta')) {
    function boOpsGetExtensionStatusMeta(string $status): array
    {
        return match (strtolower(trim($status))) {
            'da_hoan_tat' => ['label' => 'Đã hoàn tất', 'badge_class' => 'ha-badge--green', 'icon' => 'fa-circle-check'],
            'da_duyet'    => ['label' => 'Đã duyệt',    'badge_class' => 'ha-badge--blue',  'icon' => 'fa-thumbs-up'],
            'tu_choi'     => ['label' => 'Từ chối',     'badge_class' => 'ha-badge--red',   'icon' => 'fa-ban'],
            default       => ['label' => 'Chờ duyệt',   'badge_class' => 'ha-badge--amber', 'icon' => 'fa-clock'],
        };
    }
}

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $action    = trim((string)($_POST['action'] ?? ''));
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        $lyDo      = trim((string)($_POST['ly_do'] ?? ''));

        if ($action === 'release_expired_hold') {
            $allowOverride  = !empty($_POST['allow_protected_override']);
            $overrideReason = trim((string)($_POST['override_reason'] ?? ''));
            if ($allowOverride && !in_array($actorRole, ['admin', 'super_admin'], true)) {
                http_response_code(403);
                $actionError = 'Chỉ Quản trị viên Tổng mới có quyền ghi đè khóa bảo vệ đơn đặt phòng.';
            } elseif ($allowOverride && mb_strlen($overrideReason, 'UTF-8') < 8) {
                http_response_code(400);
                $actionError = 'Khi ghi đè khóa bảo vệ đơn đặt phòng, bắt buộc nhập lý do tối thiểu 8 ký tự.';
            } else {
                $res = releaseSingleExpiredBookingHold($db, $bookingId, $actorId, $actorRole, [
                    'allow_protected_override' => $allowOverride,
                    'override_reason'          => $overrideReason,
                    'capture_rollback'         => true,
                ]);
                if (!empty($res['released'])) {
                    $actionSuccess = (string)($res['message'] ?? 'Đã giải phóng giữ chỗ quá hạn.');
                } else {
                    http_response_code(409);
                    $actionError = (string)($res['message'] ?? 'Không thể giải phóng giữ chỗ cho đơn này.');
                }
            }
        } elseif ($action === 'controlled_hold_release') {
            $holdMode       = trim((string)($_POST['hold_mode'] ?? 'preview'));
            $isDryRun       = ($holdMode !== 'execute');
            $reqLimit       = max(1, min(50, (int)($_POST['hold_limit'] ?? 50)));
            $allowOverride  = !empty($_POST['allow_protected_override']);
            $overrideReason = trim((string)($_POST['override_reason'] ?? ''));

            if (!$isDryRun && !in_array($actorRole, ['admin', 'super_admin'], true)) {
                http_response_code(403);
                $actionError = 'Chỉ Quản trị viên Tổng mới có quyền thực thi giải phóng giữ chỗ quá hạn hàng loạt. Nhân viên vận hành chỉ được xem trước (chỉ đọc) hoặc xử lý từng đơn không thuộc danh sách bảo vệ.';
            } else {
                $ctrlRes = executeControlledExpiredHoldRelease($db, [
                    'dry_run'                  => $isDryRun,
                    'limit'                    => $reqLimit,
                    'trigger_source'           => $isDryRun ? 'ops_ui_preview' : ($actorRole . '_controlled_release'),
                    'actor_id'                 => $actorId,
                    'actor_role'               => $actorRole,
                    'allow_protected_override' => $allowOverride,
                    'override_reason'          => $overrideReason,
                ]);
                if (!empty($ctrlRes['success'])) {
                    $actionSuccess = (string)($ctrlRes['message'] ?? 'Đã hoàn tất kiểm tra giữ chỗ quá hạn.');
                    if ($isDryRun) {
                        $postedHoldPreview = $ctrlRes;
                    }
                } else {
                    if (!empty($ctrlRes['http_status']) && (int)$ctrlRes['http_status'] >= 400) {
                        http_response_code((int)$ctrlRes['http_status']);
                    }
                    $actionError = (string)($ctrlRes['message'] ?? 'Không thể thực hiện quét giữ chỗ quá hạn.');
                }
            }
        } elseif (in_array($action, ['approve_extension_request', 'mark_extension_approved', 'reject_extension_request'], true)) {
            $requestId = (int)($_POST['request_id'] ?? 0);
            if (!in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
                http_response_code(403);
                $actionError = 'Bạn không có quyền xét duyệt yêu cầu gia hạn lưu trú.';
            } elseif (!$hasExtReqTable) {
                http_response_code(503);
                $actionError = 'Bảng quản lý yêu cầu gia hạn lưu trú chưa sẵn sàng trên cơ sở dữ liệu.';
            } elseif ($requestId <= 0) {
                http_response_code(400);
                $actionError = 'Mã yêu cầu gia hạn không hợp lệ.';
            } elseif ($action === 'reject_extension_request') {
                if ($lyDo === '' || mb_strlen($lyDo, 'UTF-8') < 5) {
                    http_response_code(400);
                    $actionError = 'Khi từ chối yêu cầu gia hạn, vui lòng nhập lý do tối thiểu 5 ký tự.';
                } else {
                    try {
                        $db->beginTransaction();
                        $stReq = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1 FOR UPDATE');
                        $stReq->execute([':rid' => $requestId]);
                        $reqRow = $stReq->fetch(PDO::FETCH_ASSOC);
                        if (!$reqRow) {
                            $db->rollBack();
                            http_response_code(404);
                            $actionError = 'Không tìm thấy yêu cầu gia hạn #' . $requestId . '.';
                        } elseif (!in_array((string)$reqRow['Trang_Thai'], ['cho_duyet', 'da_duyet'], true)) {
                            $db->rollBack();
                            http_response_code(409);
                            $actionError = 'Yêu cầu gia hạn #' . $requestId . ' đã ở trạng thái kết thúc, không thể từ chối lại.';
                        } else {
                            $prevNote = trim((string)($reqRow['Ghi_Chu'] ?? ''));
                            $newNote  = ($prevNote !== '' ? ($prevNote . ' | ') : '') . 'Từ chối (' . date('d/m/Y H:i') . '): ' . mb_substr($lyDo, 0, 300, 'UTF-8');
                            $db->prepare("
                                UPDATE YEU_CAU_GIA_HAN
                                SET Trang_Thai = 'tu_choi',
                                    Ma_Nguoi_Xu_Ly = :uid,
                                    Ghi_Chu = :note,
                                    Ngay_Cap_Nhat = NOW()
                                WHERE Ma_Yeu_Cau = :rid
                            ")->execute([
                                ':uid'  => $actorId,
                                ':note' => $newNote,
                                ':rid'  => $requestId,
                            ]);
                            $db->commit();
                            $actionSuccess = 'Đã từ chối yêu cầu gia hạn #' . $requestId . '.';
                        }
                    } catch (Throwable $rejErr) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        http_response_code(500);
                        error_log('[WR-ADM-014] reject_extension_request error: ' . $rejErr->getMessage());
                        $actionError = 'Không thể từ chối yêu cầu gia hạn. Vui lòng thử lại.';
                    }
                }
            } elseif ($action === 'mark_extension_approved') {
                try {
                    $db->beginTransaction();
                    $stReq = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1 FOR UPDATE');
                    $stReq->execute([':rid' => $requestId]);
                    $reqRow = $stReq->fetch(PDO::FETCH_ASSOC);
                    if (!$reqRow) {
                        $db->rollBack();
                        http_response_code(404);
                        $actionError = 'Không tìm thấy yêu cầu gia hạn #' . $requestId . '.';
                    } elseif ((string)$reqRow['Trang_Thai'] !== 'cho_duyet') {
                        $db->rollBack();
                        http_response_code(409);
                        $actionError = 'Chỉ có thể chấp thuận yêu cầu gia hạn đang ở trạng thái Chờ duyệt.';
                    } else {
                        $staffNote = $lyDo !== '' ? mb_substr($lyDo, 0, 300, 'UTF-8') : 'Đã duyệt yêu cầu (chờ áp dụng/đối soát khách sạn)';
                        $prevNote  = trim((string)($reqRow['Ghi_Chu'] ?? ''));
                        $newNote   = ($prevNote !== '' ? ($prevNote . ' | ') : '') . 'Đã duyệt (' . date('d/m/Y H:i') . '): ' . $staffNote;
                        $db->prepare("
                            UPDATE YEU_CAU_GIA_HAN
                            SET Trang_Thai = 'da_duyet',
                                Ma_Nguoi_Xu_Ly = :uid,
                                Ghi_Chu = :note,
                                Ngay_Cap_Nhat = NOW()
                            WHERE Ma_Yeu_Cau = :rid
                        ")->execute([
                            ':uid'  => $actorId,
                            ':note' => $newNote,
                            ':rid'  => $requestId,
                        ]);
                        $db->commit();
                        $actionSuccess = 'Đã chuyển yêu cầu gia hạn #' . $requestId . ' sang trạng thái Đã duyệt.';
                    }
                } catch (Throwable $appErr) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    http_response_code(500);
                    error_log('[WR-ADM-014] mark_extension_approved error: ' . $appErr->getMessage());
                    $actionError = 'Không thể cập nhật trạng thái duyệt yêu cầu gia hạn.';
                }
            } else {
                // approve_extension_request: duyệt & áp dụng nguyên tử gia hạn vào DATPHONG + PHONG_TON + LICH_SU_HO_TRO_DON -> da_hoan_tat
                try {
                    $db->beginTransaction();
                    $stReq = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1 FOR UPDATE');
                    $stReq->execute([':rid' => $requestId]);
                    $reqRow = $stReq->fetch(PDO::FETCH_ASSOC);
                    if (!$reqRow) {
                        $db->rollBack();
                        http_response_code(404);
                        $actionError = 'Không tìm thấy yêu cầu gia hạn #' . $requestId . '.';
                    } elseif (!in_array((string)$reqRow['Trang_Thai'], ['cho_duyet', 'da_duyet'], true)) {
                        $db->rollBack();
                        http_response_code(409);
                        $actionError = 'Yêu cầu gia hạn #' . $requestId . ' đã được hoàn tất hoặc từ chối trước đó.';
                    } else {
                        $reqBid      = (int)$reqRow['Ma_Dat_Phong'];
                        $newCheckout = substr(trim((string)$reqRow['Ngay_Tra_Moi']), 0, 10);

                        $stDp = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
                        $stDp->execute([':bid' => $reqBid]);
                        $dpExt = $stDp->fetch(PDO::FETCH_ASSOC);

                        if (!$dpExt || !in_array((string)$dpExt['Trang_Thai_Dat_Phong'], ['da_xac_nhan', 'da_nhan_phong'], true)) {
                            $db->rollBack();
                            http_response_code(409);
                            $actionError = 'Đơn #' . $reqBid . ' không còn ở trạng thái Đã xác nhận hoặc Đang lưu trú để áp dụng gia hạn.';
                        } else {
                            $oldCheckinDb  = substr((string)$dpExt['Ngay_Nhan_Phong'], 0, 10);
                            $oldCheckoutDb = substr((string)$dpExt['Ngay_Tra_Phong'], 0, 10);
                            $validRange = true;
                            if ($newCheckout <= $oldCheckoutDb) {
                                $validRange = false;
                            } elseif (function_exists('boValidateStayDateRange')) {
                                $rv = boValidateStayDateRange($oldCheckinDb, $newCheckout, true);
                                $validRange = !empty($rv['valid']);
                            }
                            if (!$validRange) {
                                $db->rollBack();
                                http_response_code(409);
                                $actionError = 'Ngày trả phòng đề xuất (' . admFormatDate($newCheckout) . ') không còn hợp lệ so với ngày trả hiện tại (' . admFormatDate($oldCheckoutDb) . ').';
                            } else {
                                $stRm = $db->prepare("
                                    SELECT Ma_Dat_Phong_Phong, Ma_Loai_Phong, Gia_Moi_Dem, So_Luong_Phong, Thanh_Tien
                                    FROM DATPHONG_PHONG
                                    WHERE Ma_Dat_Phong = :bid
                                    ORDER BY Ma_Dat_Phong_Phong ASC
                                    FOR UPDATE
                                ");
                                $stRm->execute([':bid' => $reqBid]);
                                $rmRows = $stRm->fetchAll(PDO::FETCH_ASSOC);
                                if (empty($rmRows)) {
                                    $db->rollBack();
                                    http_response_code(409);
                                    $actionError = 'Đơn #' . $reqBid . ' thiếu chi tiết hạng phòng, không thể áp dụng gia hạn.';
                                } else {
                                    $soDemThem = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckoutDb)) / 86400));
                                    $soDemMoi  = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckinDb)) / 86400));
                                    $hasExplicitLc = function_exists('boBookingHasExplicitLateCheckout') && boBookingHasExplicitLateCheckout($db, $reqBid);
                                    $tienGiaHan = 0.0;
                                    $rmUpdates  = [];
                                    $applyBlock = '';

                                    foreach ($rmRows as $rRow) {
                                        $rtId    = (int)($rRow['Ma_Loai_Phong'] ?? 0);
                                        $soPhong = max(1, (int)($rRow['So_Luong_Phong'] ?? 1));
                                        $pCalc   = calculateMultiNightRoomPrice($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
                                        if (empty($pCalc['ok'])) {
                                            $applyBlock = 'Một số đêm gia hạn chưa có lịch giá hợp lệ (' . (string)($pCalc['message'] ?? 'thiếu giá phòng') . ').';
                                            break;
                                        }
                                        $avChk = checkRoomAvailability($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, true, $reqBid);
                                        if (empty($avChk['available']) || !decreaseInventory($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, $reqBid)) {
                                            $applyBlock = 'Không đủ tồn phòng trống cho khoảng ngày gia hạn ' . admFormatDateRange($oldCheckoutDb, $newCheckout) . '.';
                                            break;
                                        }
                                        confirmHeldInventory($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
                                        if ($hasExplicitLc && function_exists('boAssertLateCheckoutCapacityWithLock')) {
                                            $lcEval = boAssertLateCheckoutCapacityWithLock($db, $rtId, $newCheckout, $soPhong, $reqBid);
                                            if (empty($lcEval['ok'])) {
                                                $applyBlock = 'Không đủ quỹ phòng quay vòng cho dịch vụ Trả phòng muộn 15:00 vào ngày ' . admFormatDate($newCheckout) . '.';
                                                break;
                                            }
                                        }
                                        $rmExt = round((float)($pCalc['room_total'] ?? 0), 2);
                                        $tienGiaHan = round($tienGiaHan + $rmExt, 2);
                                        $rmUpdates[] = [
                                            'dpp_id'            => (int)$rRow['Ma_Dat_Phong_Phong'],
                                            'so_phong'          => $soPhong,
                                            'thanh_tien_moi'    => round((float)$rRow['Thanh_Tien'] + $rmExt, 2),
                                            'nightly_breakdown' => (array)($pCalc['nightly_breakdown'] ?? []),
                                        ];
                                    }

                                    if ($applyBlock !== '') {
                                        $db->rollBack();
                                        http_response_code(409);
                                        $actionError = 'Không thể áp dụng tự động yêu cầu gia hạn #' . $requestId . ': ' . $applyBlock . ' Bạn có thể cập nhật giá/tồn phòng trước hoặc dùng nút "Duyệt chờ xử lý" / "Từ chối".';
                                    } else {
                                        $taxFeePct = 10.0;
                                        try {
                                            $stTxPct = $db->prepare("
                                                SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00)
                                                FROM KHACHSAN ks
                                                LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
                                                WHERE ks.Ma_Khach_San = :hid
                                                LIMIT 1
                                            ");
                                            $stTxPct->execute([':hid' => (int)$dpExt['Ma_Khach_San']]);
                                            $rawPct = $stTxPct->fetchColumn();
                                            if ($rawPct !== false && is_numeric($rawPct)) {
                                                $taxFeePct = max(0.0, min(50.0, (float)$rawPct));
                                            }
                                        } catch (Throwable $txErr) {
                                            $taxFeePct = 10.0;
                                        }

                                        $hasThuePhiCol = array_key_exists('Thue_Phi', $dpExt);
                                        $stSvcExt = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :id');
                                        $stSvcExt->execute([':id' => $reqBid]);
                                        $tienDichVuExt = round((float)$stSvcExt->fetchColumn(), 2);
                                        $soTienGiamExt = round(max(0.0, (float)($dpExt['So_Tien_Giam'] ?? 0)), 2);
                                        $oldTongExt    = round((float)$dpExt['Tong_Tien'], 2);
                                        $oldTamExt     = round((float)$dpExt['Tam_Tinh'], 2);
                                        $thueCuExt     = ($hasThuePhiCol && (float)$dpExt['Thue_Phi'] > 0.01)
                                            ? round((float)$dpExt['Thue_Phi'], 2)
                                            : round(max(0.0, $oldTongExt - ($oldTamExt + $tienDichVuExt - $soTienGiamExt)), 2);
                                        $thueGiaHanExt = round($tienGiaHan * ($taxFeePct / 100.0));
                                        $thuePhiMoiExt = round($thueCuExt + $thueGiaHanExt, 2);
                                        $tamTinhMoiExt = round($oldTamExt + $tienGiaHan, 2);
                                        $tongMoiExt    = round(max(0.0, $oldTongExt + $tienGiaHan + $thueGiaHanExt), 2);
                                        $priceDiffExt  = round($tongMoiExt - $oldTongExt, 2);
                                        $confirmedPaidExt = getConfirmedPaidAmount($db, $reqBid);
                                        $newPayStatusExt  = syncBookingPaymentStatusAfterAmountChange(
                                            $db,
                                            $reqBid,
                                            $tongMoiExt,
                                            (string)$dpExt['Trang_Thai_Thanh_Toan'],
                                            (string)$dpExt['Trang_Thai_Dat_Phong']
                                        );

                                        $ghiChuDp = trim(((string)($dpExt['Yeu_Cau_Dac_Biet'] ?? '') !== '' ? $dpExt['Yeu_Cau_Dac_Biet'] . ' | ' : '')
                                            . 'Duyệt gia hạn #' . $requestId . ' đến ' . date('d/m/Y', strtotime($newCheckout)) . ' (+' . $soDemThem . ' đêm)');

                                        $setExt = [
                                            'Ngay_Tra_Phong        = :co',
                                            'So_Dem                = :nd',
                                            'Tam_Tinh              = :tam',
                                            'Tong_Tien             = :tong',
                                            'Trang_Thai_Thanh_Toan = :pay_st',
                                            'Yeu_Cau_Dac_Biet      = :gc',
                                            'Ngay_Cap_Nhat         = NOW()',
                                        ];
                                        $parExt = [
                                            ':co'     => $newCheckout,
                                            ':nd'     => $soDemMoi,
                                            ':tam'    => $tamTinhMoiExt,
                                            ':tong'   => $tongMoiExt,
                                            ':pay_st' => $newPayStatusExt,
                                            ':gc'     => $ghiChuDp,
                                            ':id'     => $reqBid,
                                        ];
                                        if ($hasThuePhiCol) {
                                            $setExt[]            = 'Thue_Phi = :thue_phi';
                                            $parExt[':thue_phi'] = $thuePhiMoiExt;
                                        }
                                        $db->prepare('UPDATE DATPHONG SET ' . implode(', ', $setExt) . ' WHERE Ma_Dat_Phong = :id')->execute($parExt);

                                        $stUpdDppExt = $db->prepare('UPDATE DATPHONG_PHONG SET Gia_Moi_Dem = :avg_p, Thanh_Tien = :tt WHERE Ma_Dat_Phong_Phong = :pid');
                                        $stDelSnExt  = $db->prepare('DELETE FROM DATPHONG_GIA_PHONG WHERE Ma_Dat_Phong_Phong = :pid AND Ngay_Luu_Tru >= :co_old');
                                        $stInsSnExt  = $db->prepare('INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem) VALUES (:pid, :ngay, :gia)');
                                        foreach ($rmUpdates as $ru) {
                                            $avgP = round($ru['thanh_tien_moi'] / max(1, $soDemMoi * $ru['so_phong']), 2);
                                            $stUpdDppExt->execute([':avg_p' => $avgP, ':tt' => $ru['thanh_tien_moi'], ':pid' => $ru['dpp_id']]);
                                            $stDelSnExt->execute([':pid' => $ru['dpp_id'], ':co_old' => $oldCheckoutDb]);
                                            foreach ($ru['nightly_breakdown'] as $nr) {
                                                $stInsSnExt->execute([':pid' => $ru['dpp_id'], ':ngay' => (string)$nr['ngay'], ':gia' => (float)$nr['gia_thuc_te']]);
                                            }
                                        }

                                        $staffApproveNote = $lyDo !== '' ? mb_substr($lyDo, 0, 240, 'UTF-8') : 'Duyệt & áp dụng gia hạn lưu trú theo yêu cầu khách hàng';
                                        try {
                                            $db->prepare("
                                                INSERT INTO LICH_SU_HO_TRO_DON (
                                                    Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                                                    Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                                                    Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
                                                ) VALUES (
                                                    :dp_id, :uid, :role, 'change_date',
                                                    :ci_old, :co_old, :ci_new, :co_new,
                                                    :t_old, :t_new, :diff, :paid, :ly_do, NOW()
                                                )
                                            ")->execute([
                                                ':dp_id'  => $reqBid,
                                                ':uid'    => $actorId,
                                                ':role'   => $actorRole,
                                                ':ci_old' => $oldCheckinDb,
                                                ':co_old' => $oldCheckoutDb,
                                                ':ci_new' => $oldCheckinDb,
                                                ':co_new' => $newCheckout,
                                                ':t_old'  => $oldTongExt,
                                                ':t_new'  => $tongMoiExt,
                                                ':diff'   => $priceDiffExt,
                                                ':paid'   => $confirmedPaidExt,
                                                ':ly_do'  => sprintf(
                                                    'Duyệt yêu cầu gia hạn #%d (+%d đêm: %s → %s, thuế/phí %.2f%%, +%s ₫) · %s',
                                                    $requestId,
                                                    $soDemThem,
                                                    date('d/m/Y', strtotime($oldCheckoutDb)),
                                                    date('d/m/Y', strtotime($newCheckout)),
                                                    $taxFeePct,
                                                    number_format($priceDiffExt, 0, ',', '.'),
                                                    $staffApproveNote
                                                ),
                                            ]);
                                        } catch (Throwable $audErr) {
                                            error_log('[WR-ADM-014] LICH_SU_HO_TRO_DON insert skipped: ' . $audErr->getMessage());
                                        }

                                        $prevNote = trim((string)($reqRow['Ghi_Chu'] ?? ''));
                                        $newNote  = ($prevNote !== '' ? ($prevNote . ' | ') : '')
                                            . 'Hoàn tất duyệt (' . date('d/m/Y H:i') . '): ' . $staffApproveNote
                                            . ' (chênh lệch +' . number_format($priceDiffExt, 0, ',', '.') . ' ₫)';
                                        $db->prepare("
                                            UPDATE YEU_CAU_GIA_HAN
                                            SET Ngay_Tra_Cu = :co_old,
                                                So_Dem_Them = :nights,
                                                Chi_Phi_Du_Kien = :diff,
                                                Trang_Thai = 'da_hoan_tat',
                                                Ma_Nguoi_Xu_Ly = :uid,
                                                Ghi_Chu = :note,
                                                Ngay_Cap_Nhat = NOW()
                                            WHERE Ma_Yeu_Cau = :rid
                                        ")->execute([
                                            ':co_old' => $oldCheckoutDb,
                                            ':nights' => $soDemThem,
                                            ':diff'   => $priceDiffExt,
                                            ':uid'    => $actorId,
                                            ':note'   => $newNote,
                                            ':rid'    => $requestId,
                                        ]);

                                        if (function_exists('syncBookingCommissionSnapshot')) {
                                            syncBookingCommissionSnapshot($db, $reqBid);
                                        }
                                        $db->commit();

                                        $conLaiAfter = max(0.0, round($tongMoiExt - $confirmedPaidExt, 2));
                                        $actionSuccess = 'Đã duyệt & hoàn tất gia hạn yêu cầu #' . $requestId
                                            . ' cho đơn ' . (string)$dpExt['Ma_Don_Dat_Phong']
                                            . ' (trả phòng mới ' . admFormatDate($newCheckout) . ', chênh lệch +' . formatPrice($priceDiffExt)
                                            . ($conLaiAfter > 0.01 ? (', khách còn thanh toán ' . formatPrice($conLaiAfter) . ' qua VNPAY / tại quầy') : '')
                                            . ').';
                                    }
                                }
                            }
                        }
                    }
                } catch (Throwable $extErr) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    http_response_code(500);
                    error_log('[WR-ADM-014] approve_extension_request error: ' . $extErr->getMessage());
                    $actionError = 'Không thể áp dụng yêu cầu gia hạn lưu trú. Vui lòng thử lại.';
                }
            }
        } elseif ($lyDo === '' || mb_strlen($lyDo, 'UTF-8') < 5) {
            http_response_code(400);
            $actionError = 'Vui lòng nhập lý do hỗ trợ xử lý (tối thiểu 5 ký tự).';
        } elseif ($action === 'support_cancel') {
            $res = executeBookingCancellation($db, $actorId, $actorRole, $bookingId, $lyDo, true);
            if (!empty($res['success'])) {
                $actionSuccess = (string)$res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = (string)$res['message'];
            }
        } elseif ($action === 'support_change_date') {
            $res = executeBookingDateChange(
                $db,
                $actorId,
                $actorRole,
                $bookingId,
                trim((string)($_POST['new_checkin'] ?? '')),
                trim((string)($_POST['new_checkout'] ?? '')),
                $lyDo,
                true
            );
            if (!empty($res['success'])) {
                $actionSuccess = (string)$res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = (string)$res['message'];
            }
        } elseif ($action === 'mark_no_show') {
            $res = executeNoShowHandling($db, $actorId, $actorRole, $bookingId, $lyDo);
            if (!empty($res['success'])) {
                $actionSuccess = (string)$res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = (string)$res['message'];
            }
        } elseif ($action === 'late_payment_accept' || $action === 'late_payment_queue_refund') {
            $decision = ($action === 'late_payment_accept') ? 'accept_evidence' : 'queue_manual_refund';
            $res = handleLatePaymentException($db, $actorId, $actorRole, $bookingId, $decision, $lyDo);
            if (!empty($res['success'])) {
                $actionSuccess = (string)$res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = (string)$res['message'];
            }
        } else {
            http_response_code(400);
            $actionError = 'Thao tác không hợp lệ.';
        }
    }
}

// [BC163] Bộ lọc chuẩn hóa: ?data_scope=operational (mặc định) | historical_demo | all (hỗ trợ alias ?scope=public|all)
$keyword  = trim((string)($_GET['keyword'] ?? ($_GET['q'] ?? '')));
$status   = trim((string)($_GET['status'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo   = trim((string)($_GET['date_to'] ?? ''));
$rawScopeInput = isset($_GET['data_scope'])
    ? trim((string)$_GET['data_scope'])
    : (isset($_GET['scope']) ? trim((string)$_GET['scope']) : '');
if (strtolower($rawScopeInput) === 'public') {
    $rawScopeInput = 'operational';
}
$dataScope = function_exists('boNormalizeDataScope')
    ? boNormalizeDataScope($rawScopeInput, 'operational')
    : ($rawScopeInput !== '' ? $rawScopeInput : 'operational');
$scopeMeta = function_exists('boGetDataScopeMeta')
    ? boGetDataScopeMeta($dataScope, 'operational')
    : ['key' => $dataScope, 'label' => 'Vận hành hiện tại', 'short_label' => 'Vận hành', 'badge_class' => 'ha-badge--green', 'description' => ''];
$overdueOnly = ((string)($_GET['overdue'] ?? '') === '1');
if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}
if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}
$validStatuses = ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'da_huy'];
if ($status !== '' && !in_array($status, $validStatuses, true)) {
    $status = '';
}

$opsScopeCounts = ['operational' => 0, 'historical_demo' => 0, 'all' => 0];
if (function_exists('boBuildBookingScopeWhere')) {
    foreach (array_keys($opsScopeCounts) as $scKey) {
        $scWhere = boBuildBookingScopeWhere('dp', 'k', $scKey);
        $opsScopeCounts[$scKey] = (int)$db->query("SELECT COUNT(*) FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE {$scWhere}")->fetchColumn();
    }
} else {
    $opsScopeCounts['all'] = (int)$db->query('SELECT COUNT(*) FROM DATPHONG')->fetchColumn();
    $opsScopeCounts['operational'] = (int)$db->query('SELECT COUNT(*) FROM DATPHONG dp JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0')->fetchColumn();
    $opsScopeCounts['historical_demo'] = max(0, $opsScopeCounts['all'] - $opsScopeCounts['operational']);
}

// Thống kê quá hạn toàn nền tảng vs KS công khai dùng đúng evaluateBookingLifecycleState()
$overdueSummary = [
    'public_total'              => 0,
    'public_expired_unpaid'     => 0,
    'public_past_paid_pending'  => 0,
    'public_past_confirmed'     => 0,
    'public_past_unpaid_pending'=> 0,
    'public_overdue_inhouse'    => 0,
    'demo_total'                => 0,
    'all_total'                 => 0,
    'public_ids'                => [],
];

$policyCache = [];
$stOpenAll = $db->query("
    SELECT dp.*, k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
           cs.Gio_Nhan_Phong, cs.Gio_Tra_Phong
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = dp.Ma_Khach_San
    WHERE dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong')
    ORDER BY dp.Ma_Dat_Phong DESC
");
foreach ($stOpenAll->fetchAll(PDO::FETCH_ASSOC) as $oRow) {
    $oid = (int)$oRow['Ma_Dat_Phong'];
    $hid = (int)$oRow['Ma_Khach_San'];
    if (!array_key_exists($hid, $policyCache)) {
        $policyCache[$hid] = function_exists('getHotelDepositPolicy') ? getHotelDepositPolicy($db, $hid) : null;
    }
    $paid = getConfirmedPaidAmount($db, $oid);
    $refS = getRefundObligationSummary($db, $oid);
    $pInf = calculateBookingPaymentBreakdown($oRow, null, $paid, (float)$refS['total_refunded'], $refS);
    $lc   = evaluateBookingLifecycleState($db, $oRow, $pInf, $policyCache[$hid]);
    if (!empty($lc['is_overdue'])) {
        $overdueSummary['all_total']++;
        if ((int)$oRow['An_Danh_Muc_Chinh'] === 0) {
            $overdueSummary['public_total']++;
            $overdueSummary['public_ids'][] = '#' . $oid;
            if (!empty($lc['is_expired_unpaid_hold'])) {
                $overdueSummary['public_expired_unpaid']++;
            } elseif (!empty($lc['is_past_stay_pending']) && $paid > 0.01) {
                $overdueSummary['public_past_paid_pending']++;
            } elseif (!empty($lc['is_past_stay_confirmed'])) {
                $overdueSummary['public_past_confirmed']++;
            } elseif (!empty($lc['is_overdue_inhouse'])) {
                $overdueSummary['public_overdue_inhouse']++;
            } else {
                $overdueSummary['public_past_unpaid_pending']++;
            }
        } else {
            $overdueSummary['demo_total']++;
        }
    }
}

// Truy vấn danh sách đơn hỗ trợ theo bộ lọc & phạm vi dữ liệu chuẩn hóa
$where  = ['1=1'];
$params = [];
if (function_exists('boBuildBookingScopeWhere')) {
    $where[] = boBuildBookingScopeWhere('dp', 'k', $dataScope);
} elseif ($dataScope === 'operational') {
    $where[] = 'COALESCE(k.An_Danh_Muc_Chinh, 0) = 0';
} elseif ($dataScope === 'historical_demo') {
    $where[] = 'COALESCE(k.An_Danh_Muc_Chinh, 0) = 1';
}
if ($keyword !== '') {
    $kwNum = ltrim($keyword, '#');
    if (ctype_digit($kwNum)) {
        $where[]        = '(dp.Ma_Dat_Phong = :kw_id OR dp.Ma_Don_Dat_Phong LIKE :kw1 OR dp.Ten_Nguoi_Lien_He LIKE :kw2 OR dp.So_Dien_Thoai_Lien_He LIKE :kw3 OR k.Ten_Khach_San LIKE :kw4)';
        $params[':kw_id'] = (int)$kwNum;
    } else {
        $where[] = '(dp.Ma_Don_Dat_Phong LIKE :kw1 OR dp.Ten_Nguoi_Lien_He LIKE :kw2 OR dp.So_Dien_Thoai_Lien_He LIKE :kw3 OR k.Ten_Khach_San LIKE :kw4)';
    }
    $kwLike = '%' . $keyword . '%';
    $params[':kw1'] = $kwLike;
    $params[':kw2'] = $kwLike;
    $params[':kw3'] = $kwLike;
    $params[':kw4'] = $kwLike;
}
if ($status !== '') {
    $where[]       = 'dp.Trang_Thai_Dat_Phong = :st';
    $params[':st'] = $status;
}
if ($dateFrom !== '') {
    $where[]       = 'dp.Ngay_Nhan_Phong >= :df';
    $params[':df'] = $dateFrom;
}
if ($dateTo !== '') {
    $where[]       = 'dp.Ngay_Nhan_Phong <= :dt';
    $params[':dt'] = $dateTo;
}
if ($overdueOnly) {
    $where[] = "dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan','da_xac_nhan','da_nhan_phong')";
}

$stmtBk = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
           k.Trang_Thai AS Hotel_Trang_Thai, k.Nguon_Du_Lieu AS Hotel_Nguon_Du_Lieu,
           cs.Gio_Nhan_Phong, cs.Gio_Tra_Phong,
           lp.Ten_Loai_Phong, dpp.So_Luong_Phong
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = dp.Ma_Khach_San
    LEFT JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
    LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
    WHERE " . implode(' AND ', $where) . "
    ORDER BY COALESCE(k.An_Danh_Muc_Chinh, 0) ASC, dp.Ma_Dat_Phong DESC
    LIMIT 150
");
$stmtBk->execute($params);
$rawBookings = $stmtBk->fetchAll(PDO::FETCH_ASSOC);

$bookings = [];
foreach ($rawBookings as $bk) {
    $bid = (int)$bk['Ma_Dat_Phong'];
    $hid = (int)$bk['Ma_Khach_San'];
    if (!array_key_exists($hid, $policyCache)) {
        $policyCache[$hid] = function_exists('getHotelDepositPolicy') ? getHotelDepositPolicy($db, $hid) : null;
    }
    $confirmedPaid = getConfirmedPaidAmount($db, $bid);
    $refundSum     = getRefundObligationSummary($db, $bid);
    $stTx          = $db->prepare('SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC LIMIT 1');
    $stTx->execute([':id' => $bid]);
    $latestTx      = $stTx->fetch(PDO::FETCH_ASSOC) ?: null;
    $payInfo       = calculateBookingPaymentBreakdown($bk, $latestTx, $confirmedPaid, (float)$refundSum['total_refunded'], $refundSum);
    $lifecycle     = evaluateBookingLifecycleState($db, $bk, $payInfo, $policyCache[$hid]);

    if ($overdueOnly && empty($lifecycle['is_overdue'])) {
        continue;
    }
    $bk['_confirmed_paid'] = $confirmedPaid;
    $bk['_pay_info']       = $payInfo;
    $bk['_lifecycle']      = $lifecycle;
    $bk['_policy']         = $policyCache[$hid];
    if (function_exists('boClassifyDataRecordSource')) {
        $bk['_data_source'] = boClassifyDataRecordSource($bk);
    }
    $bookings[]            = $bk;
}

// Phân trang danh sách đơn hỗ trợ
$perPage     = 12;
$totalRows   = count($bookings);
$totalPages  = max(1, (int)ceil($totalRows / $perPage));
$curPage     = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedBookings = array_slice($bookings, ($curPage - 1) * $perPage, $perPage);

// [BC172 / AI-P1-01 / WR-OPS-006] Batch-load DATPHONG_DICHVU + DICHVU for support booking cards
$opsServicesMap = [];
if (!empty($pagedBookings)) {
    $opsBids = array_values(array_unique(array_filter(array_map(
        static fn(array $r): int => (int)($r['Ma_Dat_Phong'] ?? 0),
        $pagedBookings
    ))));
    if (!empty($opsBids)) {
        $opsInSql = implode(',', $opsBids);
        try {
            $stOpsSvc = $db->query("
                SELECT dpdv.Ma_Dat_Phong, dpdv.Ma_Dich_Vu, dpdv.So_Luong, dpdv.Don_Gia, dpdv.Thanh_Tien, dpdv.Ghi_Chu,
                       dv.Ten_Dich_Vu, dv.Loai_Dich_Vu
                FROM DATPHONG_DICHVU dpdv
                JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                WHERE dpdv.Ma_Dat_Phong IN ({$opsInSql})
                ORDER BY dpdv.Ma_Dat_Phong ASC, dpdv.Ma_DP_Dich_Vu ASC
            ");
            foreach ($stOpsSvc->fetchAll(PDO::FETCH_ASSOC) as $svRow) {
                $opsServicesMap[(int)$svRow['Ma_Dat_Phong']][] = $svRow;
            }
        } catch (Throwable $e) {
            $opsServicesMap = [];
        }
    }
}

$history        = getBookingSupportHistory($db, 25);
$lateExceptions = getLatePaymentExceptions($db, 50);

// [BC172 Wave 4 / WR-ADM-014] Tải danh sách yêu cầu gia hạn lưu trú gần nhất (phòng thủ khi bảng chưa tồn tại)
$extensionRequests     = [];
$pendingExtReqCount    = 0;
if ($hasExtReqTable) {
    try {
        $stExtReqs = $db->query("
            SELECT yc.*,
                   dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                   dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong AS Ngay_Tra_Hien_Tai, dp.Tong_Tien,
                   dp.Ten_Nguoi_Lien_He, dp.So_Dien_Thoai_Lien_He,
                   ks.Ten_Khach_San,
                   u_req.Ho_Ten AS Ten_Khach_Yeu_Cau,
                   u_act.Ho_Ten AS Ten_Nguoi_Xu_Ly
            FROM YEU_CAU_GIA_HAN yc
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = yc.Ma_Dat_Phong
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = yc.Ma_Khach_San
            LEFT JOIN NGUOIDUNG u_req ON u_req.Ma_Nguoi_Dung = yc.Ma_Nguoi_Dung
            LEFT JOIN NGUOIDUNG u_act ON u_act.Ma_Nguoi_Dung = yc.Ma_Nguoi_Xu_Ly
            ORDER BY FIELD(yc.Trang_Thai, 'cho_duyet', 'da_duyet', 'da_hoan_tat', 'tu_choi') ASC, yc.Ma_Yeu_Cau DESC
            LIMIT 30
        ");
        $extensionRequests = $stExtReqs->fetchAll(PDO::FETCH_ASSOC);
        foreach ($extensionRequests as $_er) {
            if ((string)($_er['Trang_Thai'] ?? '') === 'cho_duyet') {
                $pendingExtReqCount++;
            }
        }
    } catch (Throwable $extLoadErr) {
        $extensionRequests  = [];
        $pendingExtReqCount = 0;
    }
}
$roleLabel      = function_exists('admGetRoleLabel') ? admGetRoleLabel($actorRole) : 'Vận hành';
$isAdminActor   = in_array($actorRole, ['admin', 'super_admin'], true);
$holdPreviewLimit = max(1, min(50, (int)($_REQUEST['hold_limit'] ?? 50)));
$holdPreview    = isset($postedHoldPreview) && is_array($postedHoldPreview)
    ? $postedHoldPreview
    : previewExpiredBookingHolds($db, [
        'limit'      => $holdPreviewLimit,
        'actor_role' => $actorRole,
    ]);
$expandHoldPreview = isset($postedHoldPreview) || ((string)($_GET['preview_holds'] ?? '') === '1');

$currentQuery = array_filter([
    'keyword'    => $keyword,
    'status'     => $status,
    'date_from'  => $dateFrom,
    'date_to'    => $dateTo,
    'data_scope' => $dataScope,
    'overdue'    => $overdueOnly ? '1' : '',
], static fn($v) => $v !== '');
$formQuerySuffix = !empty($currentQuery) ? ('?' . http_build_query($currentQuery)) : '';
$opsScopeTabs = [
    'operational'     => ['label' => 'Vận hành hiện tại', 'count' => (int)$opsScopeCounts['operational']],
    'historical_demo' => ['label' => 'Lịch sử mẫu',       'count' => (int)$opsScopeCounts['historical_demo']],
    'all'             => ['label' => 'Toàn bộ dữ liệu',   'count' => (int)$opsScopeCounts['all']],
];
if (!isset($opsScopeTabs[$dataScope])) {
    $opsScopeTabs[$dataScope] = [
        'label' => (string)($scopeMeta['label'] ?? $dataScope),
        'count' => $totalRows,
    ];
}

$pageTitle = 'Hỗ trợ hủy & đổi ngày đơn đặt phòng – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-headset"></i> CHĂM SÓC KHÁCH HÀNG &amp; VÒNG ĐỜI ĐƠN</span>
            <h1>Hỗ trợ Hủy, Đổi ngày &amp; Đơn quá hạn</h1>
            <p>
                Tài khoản: <strong><?= e(currentUserName()) ?></strong> (<?= e($roleLabel) ?>) ·
                Kiểm tra tồn phòng, giá từng đêm mới, công nợ đặt cọc và phân loại đơn quá hạn theo chuẩn BookingOne (không tự ý sửa giao dịch VNPay hay tự động hoàn tiền).
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($hasExtReqTable): ?>
            <a href="#extension-requests" class="ha-btn <?= $pendingExtReqCount > 0 ? 'ha-btn--soft-amber' : 'ha-btn--outline' ?>">
                <i class="fa-solid fa-calendar-plus"></i> Yêu cầu gia hạn (<?= $pendingExtReqCount ?> chờ duyệt)
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/hoan-tien/" class="ha-btn ha-btn--outline">
                <i class="fa-solid fa-rotate-left"></i> Hàng đợi hoàn tiền
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-arrow-left"></i> Về trang tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ KPI & PHÂN RÃ ĐƠN QUÁ HẠN (BC158 + BC163 SCOPE) ═══ -->
    <section class="adm-stat-strip-4">
        <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="adm-stat-card" style="text-decoration:none;color:inherit;border-left:4px solid #ef4444">
            <div style="font-size:12px;font-weight:700;color:#b91c1c">Đơn quá hạn (Vận hành hiện tại)</div>
            <div style="font-size:26px;font-weight:900;color:#dc2626;margin:4px 0"><?= number_format($overdueSummary['public_total']) ?></div>
            <div style="font-size:11.8px;color:#64748b">
                <?= !empty($overdueSummary['public_ids']) ? ('Mã đơn: ' . e(implode(', ', array_slice($overdueSummary['public_ids'], 0, 6)))) : 'Không có đơn quá hạn' ?>
            </div>
        </a>
        <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=historical_demo&amp;overdue=1" class="adm-stat-card" style="text-decoration:none;color:inherit;border-left:4px solid #f59e0b">
            <div style="font-size:12px;font-weight:700;color:#b45309">Lưu trữ lịch sử mẫu quá hạn</div>
            <div style="font-size:26px;font-weight:900;color:#d97706;margin:4px 0"><?= number_format($overdueSummary['demo_total']) ?></div>
            <div style="font-size:11.8px;color:#64748b">Tổng toàn hệ thống: <?= $overdueSummary['all_total'] ?> (<?= $overdueSummary['public_total'] ?> vận hành · <?= $overdueSummary['demo_total'] ?> lịch sử mẫu)</div>
        </a>
        <a href="#late-payments" class="adm-stat-card" style="text-decoration:none;color:inherit;border-left:4px solid #ea580c">
            <div style="font-size:12px;font-weight:700;color:#9a3412">Thanh toán muộn cần xử lý</div>
            <div style="font-size:26px;font-weight:900;color:#ea580c;margin:4px 0"><?= number_format(count($lateExceptions)) ?></div>
            <div style="font-size:11.8px;color:#64748b">IPN thành công trên đơn đã hủy</div>
        </a>
        <a href="#support-history" class="adm-stat-card" style="text-decoration:none;color:inherit;border-left:4px solid #2563eb">
            <div style="font-size:12px;font-weight:700;color:#1d4ed8">Lịch sử hỗ trợ gần nhất</div>
            <div style="font-size:26px;font-weight:900;color:#2563eb;margin:4px 0"><?= number_format(count($history)) ?></div>
            <div style="font-size:11.8px;color:#64748b">Ghi nhận đầy đủ nhật ký thao tác</div>
        </a>
    </section>

    <?php if ($overdueSummary['public_total'] > 0): ?>
    <!-- Chi tiết phân rã đơn quá hạn trên KS công khai -->
    <section class="ha-card ha-card--tight" style="border-color:#fecaca;background:#fffafa">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div>
                <div style="font-size:13.5px;font-weight:800;color:#991b1b;margin-bottom:4px">
                    <i class="fa-solid fa-shield-exclamation"></i>
                    Phân rã <?= $overdueSummary['public_total'] ?> đơn quá hạn trên khách sạn đang công khai
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px;font-size:12px">
                    <span class="ha-badge ha-badge--red">Quá hạn giữ chỗ chưa TT: <?= $overdueSummary['public_expired_unpaid'] ?></span>
                    <span class="ha-badge ha-badge--orange">Quá ngày lưu trú · Đã cọc (bảo vệ): <?= $overdueSummary['public_past_paid_pending'] ?></span>
                    <span class="ha-badge ha-badge--amber">Quá ngày · Đã xác nhận chưa nhận: <?= $overdueSummary['public_past_confirmed'] ?></span>
                    <span class="ha-badge ha-badge--slate">Quá ngày · Chờ XN chưa TT: <?= $overdueSummary['public_past_unpaid_pending'] ?></span>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="ha-btn ha-btn--sm <?= ($dataScope === 'operational' && $overdueOnly) ? 'ha-btn--primary' : 'ha-btn--soft-danger' ?>">
                    Lọc <?= $overdueSummary['public_total'] ?> đơn quá hạn vận hành
                </a>
                <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational" class="ha-btn ha-btn--sm <?= ($dataScope === 'operational' && !$overdueOnly) ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                    Tất cả đơn vận hành hiện tại
                </a>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><?= e($actionSuccess) ?></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><?= e($actionError) ?></div><?php endif; ?>
    <?php endif; ?>

    <!-- ═══ [BC162] QUÉT & GIẢI PHÓNG GIỮ CHỖ QUÁ HẠN (CÓ XEM TRƯỚC) ═══ -->
    <section id="controlled-hold-panel" class="ha-card ha-card--tight" style="border-color:#bfdbfe;background:#f8fbff">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <h2 class="ha-card-title" style="font-size:15.5px">
                    <i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i>
                    Quét &amp; giải phóng giữ chỗ quá hạn (có xem trước)
                </h2>
                <p class="ha-card-sub" style="margin-top:2px">
                    Bảo vệ tuyệt đối đơn đã đặt cọc/thanh toán và chốt khóa danh sách đơn bảo vệ (#<?= e(implode(', #', (array)($holdPreview['protected_booking_ids'] ?? []))) ?>). Tối đa <?= (int)($holdPreview['max_limit'] ?? 50) ?> đơn/lượt, có khóa chống chạy trùng; lịch quét tự động máy chủ hiện <strong title="Windows Task Scheduler \BookingOne_ReleaseExpiredHolds = Disabled">đang tắt (chờ duyệt thương mại)</strong>.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge <?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'ha-badge--red' : 'ha-badge--green' ?>">
                    Đủ ĐK giải phóng: <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn (<?= (int)($holdPreview['eligible_rooms_total'] ?? 0) ?> phòng)
                </span>
                <span class="ha-badge ha-badge--amber">
                    <i class="fa-solid fa-shield-halved"></i> Khóa bảo vệ: <?= (int)($holdPreview['protected_skipped_count'] ?? 0) ?> đơn
                </span>
                <span class="ha-badge ha-badge--blue">
                    <i class="fa-solid fa-lock"></i> Đã cọc/TT: <?= (int)($holdPreview['paid_protected_count'] ?? 0) ?> đơn
                </span>
            </div>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:10px">
            <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#controlled-hold-panel" style="display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="controlled_hold_release">
                <input type="hidden" name="hold_mode" value="preview">
                <label class="ha-label" for="opsHoldLimit" style="margin:0">Giới hạn lượt:</label>
                <select id="opsHoldLimit" name="hold_limit" class="ha-select" style="width:auto;padding:5px 10px">
                    <?php foreach ([10, 25, 50] as $limOpt): ?>
                    <option value="<?= $limOpt ?>" <?= $holdPreviewLimit === $limOpt ? 'selected' : '' ?>><?= $limOpt ?> đơn</option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-magnifying-glass"></i> Xem trước ngay (0 ghi dữ liệu)
                </button>
            </form>

            <?php if ($isAdminActor): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#controlled-hold-panel"
                  style="display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center"
                  data-adm-confirm="Thực thi giải phóng <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn giữ chỗ quá hạn đủ điều kiện (KHÔNG tác động đơn bảo vệ và đơn đã cọc/thanh toán)?"
                  data-adm-confirm-title="Giải phóng giữ chỗ quá hạn có kiểm soát"
                  data-adm-confirm-tone="danger">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="controlled_hold_release">
                <input type="hidden" name="hold_mode" value="execute">
                <input type="hidden" name="hold_limit" value="<?= (int)$holdPreviewLimit ?>">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" <?= ((int)($holdPreview['eligible_count'] ?? 0) === 0) ? 'disabled style="opacity:.6;cursor:not-allowed"' : '' ?>>
                    <i class="fa-solid fa-broom"></i> Giải phóng <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn đủ điều kiện
                </button>
            </form>
            <?php else: ?>
            <span class="ha-badge ha-badge--slate" title="Nhân viên vận hành chỉ được xem trước hoặc xử lý từng đơn không thuộc danh sách bảo vệ.">
                <i class="fa-solid fa-lock"></i> Giải phóng hàng loạt chỉ dành cho Quản trị viên Tổng
            </span>
            <?php endif; ?>
        </div>

        <details <?= $expandHoldPreview ? 'open' : '' ?>>
            <summary style="cursor:pointer;font-size:12.6px;font-weight:700;color:#1e3a8a">
                Chi tiết đối chiếu xem trước (<?= (int)($holdPreview['scanned_total'] ?? 0) ?> đơn hết hạn giữ chỗ được kiểm tra lúc <?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)($holdPreview['reference_now'] ?? ''))) : e((string)($holdPreview['reference_now'] ?? '')) ?>)
            </summary>
            <?php
            $opsPreviewAll = array_merge(
                (array)($holdPreview['eligible_items'] ?? []),
                (array)($holdPreview['protected_items'] ?? []),
                (array)($holdPreview['paid_blocked_items'] ?? []),
                (array)($holdPreview['confirmed_blocked_items'] ?? [])
            );
            ?>
            <?php if (empty($opsPreviewAll)): ?>
                <div style="font-size:12.4px;color:#475569;padding:10px 4px">Hiện không có đơn chờ xác nhận nào quá hạn giữ chỗ.</div>
            <?php else: ?>
            <div class="ha-table-wrap" style="margin-top:8px">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th style="width:145px">Đơn đặt phòng</th>
                            <th>Khách sạn &amp; Lưu trú</th>
                            <th style="width:130px">Hạn giữ chỗ</th>
                            <th style="width:130px">Thanh toán</th>
                            <th style="width:170px">Trạng thái bảo vệ</th>
                            <th>Lý do</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($opsPreviewAll as $piRow):
                            $dec = (string)($piRow['decision'] ?? '');
                            $decBadge = match ($dec) {
                                'eligible'                  => '<span class="ha-badge ha-badge--red"><i class="fa-solid fa-unlock"></i> Đủ ĐK giải phóng</span>',
                                'protected_locked'          => '<span class="ha-badge ha-badge--amber"><i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ (Khóa)</span>',
                                'blocked_paid_or_deposited' => '<span class="ha-badge ha-badge--green"><i class="fa-solid fa-lock"></i> Đã cọc/TT (Bảo vệ)</span>',
                                default                     => '<span class="ha-badge ha-badge--blue"><i class="fa-solid fa-lock"></i> Đã xác nhận</span>',
                            };
                            $piRange = function_exists('admFormatDateRange') ? admFormatDateRange((string)$piRow['checkin'], (string)$piRow['checkout']) : ($piRow['checkin'] . ' → ' . $piRow['checkout']);
                            $piHold  = function_exists('admFormatDateTime') ? admFormatDateTime((string)$piRow['hold_expires_at']) : (string)$piRow['hold_expires_at'];
                        ?>
                        <tr>
                            <td><span class="adm-code-pill">#<?= (int)$piRow['booking_id'] ?> · <?= e((string)$piRow['booking_code']) ?></span></td>
                            <td>
                                <strong><?= e((string)$piRow['hotel_name']) ?></strong>
                                <div style="font-size:11.6px;color:#475569"><?= e((string)$piRow['room_summary']) ?> · <?= e($piRange) ?></div>
                            </td>
                            <td class="adm-nowrap"><?= e($piHold) ?></td>
                            <td class="adm-nowrap">
                                <strong><?= formatPrice((float)$piRow['total_amount']) ?></strong>
                                <div style="font-size:11.4px;color:#15803d">Đã thu: <?= formatPrice((float)$piRow['confirmed_paid']) ?></div>
                            </td>
                            <td><?= $decBadge ?></td>
                            <td style="font-size:12px;color:#334155;white-space:normal">
                                <div><?= e((string)$piRow['reason']) ?></div>
                                <?php if ($dec !== 'blocked_paid_or_deposited' && $dec !== 'blocked_confirmed' && (!empty($piRow['stock_release_preview']) || !empty($piRow['pending_tx_impact']))):
                                    $impParts = [];
                                    if (!empty($piRow['room_nights_impact'])) {
                                        $impParts[] = '+' . (int)$piRow['room_nights_impact'] . ' đêm phòng trả kho';
                                    }
                                    if (!empty($piRow['stock_release_preview'][0])) {
                                        $sp0 = $piRow['stock_release_preview'][0];
                                        $sp0Dt = function_exists('admFormatDate') ? admFormatDate((string)$sp0['ngay_luu_tru']) : date('d/m/Y', strtotime((string)$sp0['ngay_luu_tru']));
                                        $impParts[] = 'Ngày ' . $sp0Dt . ': ' . (int)$sp0['before_con_trong'] . '→' . (int)$sp0['projected_after_con_trong'] . ' trống';
                                    }
                                    if (!empty($piRow['pending_tx_ids'])) {
                                        $impParts[] = 'Đóng GD chờ #' . implode(', #', (array)$piRow['pending_tx_ids']);
                                    }
                                ?>
                                <div style="font-size:11.3px;color:#0369a1;margin-top:3px">
                                    <strong>Dự kiến nếu duyệt giải phóng:</strong> <?= e(implode(' · ', $impParts)) ?>
                                </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </details>
    </section>

    <!-- ═══ [BC163] BỘ CHUYỂN PHẠM VI DỮ LIỆU (MẶC ĐỊNH: VẬN HÀNH HIỆN TẠI) ═══ -->
    <section class="ha-card ha-card--tight" aria-label="Phạm vi dữ liệu hỗ trợ đơn">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12.4px;font-weight:800;color:#334155"><i class="fa-solid fa-layer-group" style="color:#2563eb;margin-right:4px"></i>Phạm vi dữ liệu:</span>
                <div class="ha-pill-tabs">
                    <?php foreach ($opsScopeTabs as $sk => $sm):
                        $tabUrl = BASE_URL . 'admin/ho-tro-don/?' . http_build_query(array_filter([
                            'data_scope' => $sk,
                            'keyword'    => $keyword,
                            'status'     => $status,
                            'date_from'  => $dateFrom,
                            'date_to'    => $dateTo,
                            'overdue'    => $overdueOnly ? '1' : '',
                        ], static fn($v) => $v !== ''));
                    ?>
                    <a href="<?= e($tabUrl) ?>" class="ha-pill-tab <?= $dataScope === $sk ? 'is-active' : '' ?>">
                        <?= e($sm['label']) ?> (<?= number_format($sm['count'], 0, ',', '.') ?>)
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="font-size:12px;color:#475569;max-width:520px">
                <?= e((string)($scopeMeta['description'] ?? 'Mặc định hiển thị đơn vận hành hiện tại, tách riêng kho lịch sử mẫu.')) ?>
            </div>
        </div>
    </section>

    <!-- ═══ BỘ LỌC TRA CỨU ĐƠN ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/ho-tro-don/" style="display:flex;flex-direction:column;gap:10px">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;align-items:end">
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label">Mã đơn / Khách / SĐT / Khách sạn</label>
                    <input type="text" name="keyword" class="ha-input" value="<?= e($keyword) ?>" placeholder="VD: BK2026..., #465, Saigon Luxury...">
                </div>
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label">Trạng thái đơn</label>
                    <select name="status" class="ha-select">
                        <option value="">Tất cả trạng thái</option>
                        <?php foreach ([
                            'cho_xac_nhan'  => 'Chờ xác nhận',
                            'da_xac_nhan'   => 'Đã xác nhận',
                            'da_nhan_phong' => 'Đang lưu trú',
                            'da_tra_phong'  => 'Đã hoàn thành',
                            'da_huy'        => 'Đã hủy',
                        ] as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label">Phạm vi dữ liệu</label>
                    <select name="data_scope" class="ha-select">
                        <option value="operational" <?= $dataScope === 'operational' ? 'selected' : '' ?>>Vận hành hiện tại (<?= (int)$opsScopeCounts['operational'] ?>)</option>
                        <option value="historical_demo" <?= $dataScope === 'historical_demo' ? 'selected' : '' ?>>Lịch sử mẫu (<?= (int)$opsScopeCounts['historical_demo'] ?>)</option>
                        <option value="all" <?= $dataScope === 'all' ? 'selected' : '' ?>>Toàn bộ dữ liệu (<?= (int)$opsScopeCounts['all'] ?>)</option>
                        <?php if (!in_array($dataScope, ['operational', 'historical_demo', 'all'], true)): ?>
                        <option value="<?= e($dataScope) ?>" selected><?= e((string)($scopeMeta['label'] ?? $dataScope)) ?></option>
                        <?php endif; ?>
                    </select>
                </div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end">
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label">Nhận phòng từ ngày</label>
                    <input type="date" name="date_from" class="ha-input" value="<?= e($dateFrom) ?>" aria-label="Từ ngày" style="min-width:0;width:100%">
                </div>
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label">Nhận phòng đến ngày</label>
                    <input type="date" name="date_to" class="ha-input" value="<?= e($dateTo) ?>" aria-label="Đến ngày" style="min-width:0;width:100%">
                </div>
                <div style="display:flex;align-items:center;min-height:38px">
                    <label style="display:inline-flex;align-items:center;gap:7px;font-size:12.8px;font-weight:700;color:#b91c1c;cursor:pointer;padding:7px 11px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca">
                        <input type="checkbox" name="overdue" value="1" <?= $overdueOnly ? 'checked' : '' ?>> Chỉ hiển thị đơn quá hạn
                    </label>
                </div>
                <div class="adm-filter-actions" style="justify-content:flex-end">
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Tra cứu</button>
                    <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft">Đặt lại</a>
                </div>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH ĐƠN ĐẶT PHÒNG CẦN HỖ TRỢ ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-list-check" style="color:#2563eb"></i> Danh sách đơn đặt phòng · <?= e((string)($scopeMeta['label'] ?? 'Vận hành hiện tại')) ?> (<?= number_format($totalRows) ?>)</h2>
                <p class="ha-card-sub">
                    <?= $overdueOnly ? 'Đang lọc riêng các đơn quá hạn cần rà soát xử lý trong phạm vi đang chọn.' : e((string)($scopeMeta['description'] ?? 'Hiển thị đơn vận hành hiện tại, tách riêng kho lịch sử mẫu.')) ?>
                </p>
            </div>
        </div>

        <?php if (empty($pagedBookings)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Không tìm thấy đơn đặt phòng phù hợp', 'Hãy thử nới rộng bộ lọc trạng thái, ngày lưu trú hoặc chuyển phạm vi sang Toàn bộ dữ liệu.', 'fa-calendar-xmark', 'Xem toàn bộ dữ liệu', BASE_URL . 'admin/ho-tro-don/?data_scope=all')
                : '<div class="ha-empty"><p>Không tìm thấy đơn đặt phòng phù hợp.</p></div>' ?>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:14px">
            <?php foreach ($pagedBookings as $bk):
                $bid          = (int)$bk['Ma_Dat_Phong'];
                $allowSupport = in_array((string)$bk['Trang_Thai_Dat_Phong'], ['cho_xac_nhan', 'da_xac_nhan'], true);
                $lc           = $bk['_lifecycle'];
                $pi           = $bk['_pay_info'];
                $isHiddenDemo = ((int)($bk['An_Danh_Muc_Chinh'] ?? 0) === 1);
                $stayRange    = function_exists('admFormatDateRange') ? admFormatDateRange((string)$bk['Ngay_Nhan_Phong'], (string)$bk['Ngay_Tra_Phong']) : ($bk['Ngay_Nhan_Phong'] . ' → ' . $bk['Ngay_Tra_Phong']);
                $holdRaw      = trim((string)($bk['Thoi_Han_Giu_Cho'] ?? ''));
                $holdFmt      = $holdRaw !== '' ? (function_exists('admFormatDateTime') ? admFormatDateTime($holdRaw) : date('d/m/Y H:i', strtotime($holdRaw))) : 'Không đặt hạn tự động';
                $policyCode   = trim((string)($bk['Chinh_Sach_Coc_Ap_Dung'] ?? ($bk['_policy']['mode'] ?? '')));
                $policyLabel  = function_exists('admGetPaymentPolicyLabel') ? admGetPaymentPolicyLabel($policyCode) : 'Theo quy định khách sạn';
                $grossPaid    = (float)($pi['da_thanh_toan_gop'] ?? $bk['_confirmed_paid']);
                $netPaid      = (float)($pi['da_thanh_toan'] ?? $bk['_confirmed_paid']);
                $refundedAmt  = (float)($pi['da_hoan_tien'] ?? 0.0);
                $remainingAmt = (float)($pi['con_lai'] ?? max(0.0, (float)$bk['Tong_Tien'] - $netPaid));
            ?>
            <div style="border:1px solid <?= !empty($lc['is_overdue']) ? '#fca5a5' : '#e2e8f0' ?>;border-radius:14px;padding:15px 16px;background:<?= !empty($lc['is_overdue']) ? '#fffdfd' : '#fcfdff' ?>">
                <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:10px">
                    <div>
                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:7px;margin-bottom:4px">
                            <span class="adm-code-pill">#<?= $bid ?> · <?= e((string)$bk['Ma_Don_Dat_Phong']) ?></span>
                            <strong style="font-size:15px;color:#0f172a"><?= e((string)$bk['Ten_Khach_San']) ?></strong>
                            <?php if (!empty($lc['is_protected_booking'])): ?>
                                <span class="ha-badge ha-badge--amber" title="<?= e((string)($lc['protected_hold_note'] ?? '')) ?>"><i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ</span>
                            <?php endif; ?>
                            <?php if (!empty($bk['_data_source']['scope_label'])): ?>
                                <span class="ha-badge <?= e((string)($bk['_data_source']['badge_class'] ?? 'ha-badge--slate')) ?>"><?= e((string)$bk['_data_source']['scope_label']) ?></span>
                            <?php elseif ($isHiddenDemo): ?>
                                <span class="ha-badge ha-badge--slate">Lịch sử mẫu</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--green">Vận hành hiện tại</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:12.6px;color:#475569">
                            <?= e((string)($bk['Ten_Loai_Phong'] ?? 'Hạng phòng tiêu chuẩn')) ?> × <?= max(1, (int)($bk['So_Luong_Phong'] ?? 1)) ?> phòng ·
                            Khách: <strong><?= e((string)$bk['Ten_Nguoi_Lien_He']) ?></strong> (<?= e((string)$bk['So_Dien_Thoai_Lien_He']) ?>)
                        </div>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('booking', (string)$bk['Trang_Thai_Dat_Phong']) : '' ?>
                        <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)$bk['Trang_Thai_Thanh_Toan']) : '' ?>
                        <span class="ha-badge <?= e((string)($lc['schedule_badge_class'] ?? 'ha-badge--slate')) ?>">
                            <?= e((string)($lc['schedule_badge_label'] ?? 'Theo lịch lưu trú')) ?>
                        </span>
                    </div>
                </div>

                <!-- Chi tiết lưu trú, đặt cọc & thanh toán -->
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:8px;margin-bottom:12px">
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Lưu trú (<?= (int)$bk['So_Dem'] ?> đêm)</div>
                        <div class="ha-field-val"><?= e($stayRange) ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Tổng giá trị đơn</div>
                        <div class="ha-field-val"><?= formatPrice((float)$bk['Tong_Tien']) ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Đã thu / Còn lại</div>
                        <div class="ha-field-val">
                            <span style="color:#15803d"><?= formatPrice($netPaid) ?></span>
                            <span style="color:#64748b;font-weight:600"> / Còn <?= formatPrice($remainingAmt) ?></span>
                            <?php if ($refundedAmt > 0.01): ?>
                            <div style="font-size:11px;color:#7c3aed">Đã hoàn: <?= formatPrice($refundedAmt) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Chính sách cọc &amp; Giữ chỗ</div>
                        <div class="ha-field-val" style="font-size:12.2px">
                            <?= e($policyLabel) ?>
                            <div style="font-size:11.2px;color:#64748b">Hạn giữ: <?= e($holdFmt) ?></div>
                        </div>
                    </div>
                </div>

                <?php
                $opsBkServices = $opsServicesMap[$bid] ?? [];
                $opsBkSvcTotal = 0.0;
                $opsHasLate    = false;
                foreach ($opsBkServices as $_osv) {
                    $opsBkSvcTotal += (float)($_osv['Thanh_Tien'] ?? 0);
                    $_osvLow = mb_strtolower((string)($_osv['Ten_Dich_Vu'] ?? ''), 'UTF-8');
                    if ((int)($_osv['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($_osvLow, 'trả phòng muộn') || str_contains($_osvLow, 'late checkout')) {
                        $opsHasLate = true;
                    }
                }
                ?>
                <div style="margin-bottom:10px;padding:8px 11px;border-radius:9px;border:1px solid <?= $opsHasLate ? '#f59e0b' : (!empty($opsBkServices) ? '#bfdbfe' : '#e2e8f0') ?>;background:<?= $opsHasLate ? '#fffbeb' : (!empty($opsBkServices) ? '#f0f9ff' : '#f8fafc') ?>">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;margin-bottom:<?= !empty($opsBkServices) ? '5px' : '0' ?>">
                        <span style="font-size:11.4px;font-weight:800;color:<?= $opsHasLate ? '#92400e' : (!empty($opsBkServices) ? '#0369a1' : '#64748b') ?>">
                            <i class="fa-solid fa-concierge-bell"></i> Dịch vụ đi kèm (<?= count($opsBkServices) ?>)
                        </span>
                        <?php if (!empty($opsBkServices)): ?>
                        <span style="font-size:11.6px;font-weight:800;color:#0f172a">
                            Tổng dịch vụ: <?= $opsBkSvcTotal > 0 ? formatPrice($opsBkSvcTotal) : 'Miễn phí' ?>
                        </span>
                        <?php else: ?>
                        <span style="font-size:11.5px;color:#64748b">Không có dịch vụ đặt thêm</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($opsBkServices)): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:6px">
                        <?php foreach ($opsBkServices as $osv):
                            $osvName = (string)($osv['Ten_Dich_Vu'] ?? 'Dịch vụ');
                            $osvQty  = max(1, (int)($osv['So_Luong'] ?? 1));
                            $osvAmt  = (float)($osv['Thanh_Tien'] ?? 0);
                            $osvLow  = mb_strtolower($osvName, 'UTF-8');
                            $osvLate = ((int)($osv['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($osvLow, 'trả phòng muộn') || str_contains($osvLow, 'late checkout'));
                        ?>
                        <span class="ha-badge <?= $osvLate ? 'ha-badge--amber' : 'ha-badge--blue' ?>" style="font-size:11.4px;padding:3px 8px">
                            <i class="fa-solid <?= $osvLate ? 'fa-clock' : 'fa-check' ?>"></i>
                            <?= e($osvName) ?> × <?= $osvQty ?> (<?= $osvAmt > 0 ? formatPrice($osvAmt) : 'Miễn phí' ?>)
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($lc['confirm_block_reason']) && $bk['Trang_Thai_Dat_Phong'] === 'cho_xac_nhan'): ?>
                <div style="margin-bottom:10px;padding:8px 11px;border-radius:8px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:12.3px;font-weight:600">
                    <i class="fa-solid fa-circle-info"></i> <?= e((string)$lc['confirm_block_reason']) ?>
                </div>
                <?php endif; ?>

                <?php if ($allowSupport): ?>
                <div style="display:grid;gap:8px;padding-top:8px;border-top:1px dashed #e2e8f0">
                    <!-- Hỗ trợ hủy đơn -->
                    <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                          style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"
                          data-adm-confirm="Xác nhận hỗ trợ HỦY đơn <?= e((string)$bk['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng theo từng đêm?<?= $grossPaid > 0.01 ? ' Lưu ý: Đơn đã có thanh toán xác nhận, hệ thống sẽ không tự động chi hoàn tiền qua VNPay.' : '' ?>"
                          data-adm-confirm-title="Xác nhận hỗ trợ hủy đơn"
                          data-adm-confirm-tone="danger">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="support_cancel">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do hỗ trợ hủy đơn (tối thiểu 5 ký tự)..." style="flex:1;min-width:210px">
                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger"><i class="fa-solid fa-ban"></i> Hỗ trợ hủy đơn</button>
                    </form>

                    <!-- Hỗ trợ đổi ngày lưu trú -->
                    <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                          style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="support_change_date">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <input type="date" name="new_checkin" class="ha-input" value="<?= e((string)$bk['Ngay_Nhan_Phong']) ?>" style="width:auto" aria-label="Ngày nhận mới">
                        <input type="date" name="new_checkout" class="ha-input" value="<?= e((string)$bk['Ngay_Tra_Phong']) ?>" style="width:auto" aria-label="Ngày trả mới">
                        <input type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do đổi ngày (tối thiểu 5 ký tự)..." style="flex:1;min-width:170px">
                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary"><i class="fa-solid fa-calendar-pen"></i> Đổi ngày</button>
                    </form>

                    <!-- Giải phóng giữ chỗ quá hạn (có chốt bảo vệ cho danh sách đơn trọng yếu #465) -->
                    <?php if (!empty($lc['can_release_expired_hold'])): ?>
                        <?php if (!empty($lc['is_protected_booking'])): ?>
                            <?php if ($isAdminActor): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                                  style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"
                                  data-adm-confirm="Đơn #<?= $bid ?> (<?= e((string)$bk['Ma_Don_Dat_Phong']) ?>) thuộc DANH SÁCH BẢO VỆ. Xác nhận Quản trị viên ghi đè khóa bảo vệ để giải phóng giữ chỗ quá hạn?"
                                  data-adm-confirm-title="Ghi đè khóa bảo vệ (Admin)"
                                  data-adm-confirm-tone="danger">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="release_expired_hold">
                                <input type="hidden" name="booking_id" value="<?= $bid ?>">
                                <input type="hidden" name="allow_protected_override" value="1">
                                <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-shield-halved"></i> Khóa đơn bảo vệ</span>
                                <input type="text" name="override_reason" required minlength="8" class="ha-input" placeholder="Lý do Quản trị viên ghi đè (>= 8 ký tự)..." style="flex:1;min-width:210px">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger"><i class="fa-solid fa-unlock-keyhole"></i> Ghi đè &amp; giải phóng</button>
                            </form>
                            <?php else: ?>
                            <div style="font-size:12.2px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:7px 10px;font-weight:600">
                                <i class="fa-solid fa-shield-halved"></i> <?= e((string)($lc['protected_hold_note'] ?? 'Đơn thuộc danh sách bảo vệ — chỉ Quản trị viên Tổng mới có quyền ghi đè giải phóng kèm lý do.')) ?>
                            </div>
                            <?php endif; ?>
                        <?php else: ?>
                        <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                              style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"
                              data-adm-confirm="Giải phóng tồn phòng đang giữ chỗ quá hạn cho đơn chưa thanh toán <?= e((string)$bk['Ma_Don_Dat_Phong']) ?>?"
                              data-adm-confirm-title="Giải phóng giữ chỗ quá hạn"
                              data-adm-confirm-tone="danger">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="release_expired_hold">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <span style="font-size:12.2px;color:#b91c1c;font-weight:600;flex:1">
                                <i class="fa-solid fa-unlock-keyhole"></i> Đơn chưa thanh toán đã hết hạn giữ chỗ — có thể giải phóng tồn phòng ngay.
                            </span>
                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-amber">Giải phóng giữ chỗ quá hạn</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- Đánh dấu khách không đến (đồng bộ 100% quy tắc backend: chỉ mở khi can_no_show=true) -->
                    <?php if ($bk['Trang_Thai_Dat_Phong'] === 'da_xac_nhan'): ?>
                        <?php if (!empty($lc['can_no_show'])): ?>
                        <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                              style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"
                              data-adm-confirm="Đánh dấu Khách không đến nhận phòng cho đơn <?= e((string)$bk['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng?"
                              data-adm-confirm-title="Xác nhận khách không đến"
                              data-adm-confirm-tone="danger">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="mark_no_show">
                            <input type="hidden" name="booking_id" value="<?= $bid ?>">
                            <input type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Ghi chú khách không đến nhận phòng (tối thiểu 5 ký tự)..." style="flex:1;min-width:210px">
                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-amber"><i class="fa-solid fa-user-slash"></i> Đánh dấu khách không đến</button>
                        </form>
                        <?php else: ?>
                        <div style="font-size:12px;color:#64748b">
                            <i class="fa-regular fa-clock"></i> <?= e((string)($lc['no_show_block_reason'] ?? 'Chưa đến thời điểm cho phép đánh dấu khách không đến.')) ?>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div style="font-size:12.5px;color:#64748b;padding-top:6px;border-top:1px dashed #e2e8f0">
                    Đơn ở trạng thái <strong><?= function_exists('admGetStatusMeta') ? e(admGetStatusMeta('booking', (string)$bk['Trang_Thai_Dat_Phong'])['label']) : 'Đã kết thúc' ?></strong> không hỗ trợ hủy hoặc đổi ngày.
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1 && function_exists('admRenderPagination')): ?>
            <?= admRenderPagination($curPage, $totalPages, $totalRows, BASE_URL . 'admin/ho-tro-don/', $currentQuery) ?>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- ═══ [BC172 Wave 4 / WR-ADM-014] YÊU CẦU GIA HẠN LƯU TRÚ ═══ -->
    <section id="extension-requests" class="ha-card" data-table="YEU_CAU_GIA_HAN" style="border-color:#93c5fd">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title" style="color:#1d4ed8">
                    <i class="fa-solid fa-calendar-plus"></i> Yêu cầu gia hạn lưu trú (<?= count($extensionRequests) ?>)
                </h2>
                <p class="ha-card-sub">
                    Theo dõi và xét duyệt các yêu cầu gia hạn ngày trả phòng từ khách hàng. Khi duyệt áp dụng, hệ thống tự động kiểm tra tồn phòng, lịch giá từng đêm, thuế/phí và cập nhật công nợ thanh toán trực tuyến qua VNPay.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge <?= $pendingExtReqCount > 0 ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    Chờ duyệt: <?= $pendingExtReqCount ?>
                </span>
            </div>
        </div>
        <?php if (!$hasExtReqTable): ?>
            <div class="ha-empty"><p>Chức năng quản lý yêu cầu gia hạn lưu trú đang chờ đồng bộ cấu trúc dữ liệu.</p></div>
        <?php elseif (empty($extensionRequests)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có yêu cầu gia hạn lưu trú nào', 'Khi khách hàng thực hiện gia hạn hoặc gửi yêu cầu gia hạn cần duyệt thủ công, danh sách sẽ hiển thị tại đây.', 'fa-calendar-plus')
                : '<div class="ha-empty"><p>Chưa có yêu cầu gia hạn lưu trú nào.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:155px">Yêu cầu &amp; Đơn</th>
                        <th>Khách sạn &amp; Khách hàng</th>
                        <th style="width:180px">Ngày gia hạn</th>
                        <th style="width:130px">Chi phí dự kiến</th>
                        <th style="width:150px">Trạng thái</th>
                        <th>Ghi chú &amp; Người xử lý</th>
                        <th class="adm-col-actions" style="width:280px">Xử lý yêu cầu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($extensionRequests as $er):
                        $erId   = (int)$er['Ma_Yeu_Cau'];
                        $erBid  = (int)$er['Ma_Dat_Phong'];
                        $erSt   = (string)($er['Trang_Thai'] ?? 'cho_duyet');
                        $erMeta = boOpsGetExtensionStatusMeta($erSt);
                        $erOld  = function_exists('admFormatDate') ? admFormatDate((string)$er['Ngay_Tra_Cu']) : date('d/m/Y', strtotime((string)$er['Ngay_Tra_Cu']));
                        $erNew  = function_exists('admFormatDate') ? admFormatDate((string)$er['Ngay_Tra_Moi']) : date('d/m/Y', strtotime((string)$er['Ngay_Tra_Moi']));
                        $erNote = trim((string)($er['Ghi_Chu'] ?? ''));
                        if ($erNote !== '' && function_exists('admFormatEmbeddedIsoDates')) {
                            $erNote = admFormatEmbeddedIsoDates($erNote);
                        }
                    ?>
                    <tr>
                        <td>
                            <span class="adm-code-pill">#YC<?= $erId ?> · <?= e((string)$er['Ma_Don_Dat_Phong']) ?></span>
                            <div style="font-size:11.4px;color:#64748b;margin-top:3px">
                                Đơn #<?= $erBid ?> · <?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$er['Ngay_Tao'])) : e((string)$er['Ngay_Tao']) ?>
                            </div>
                        </td>
                        <td>
                            <strong><?= e((string)$er['Ten_Khach_San']) ?></strong>
                            <div style="font-size:11.8px;color:#475569">
                                <?= e((string)($er['Ten_Nguoi_Lien_He'] ?: $er['Ten_Khach_Yeu_Cau'])) ?>
                                <?= !empty($er['So_Dien_Thoai_Lien_He']) ? (' · ' . e((string)$er['So_Dien_Thoai_Lien_He'])) : '' ?>
                            </div>
                            <div style="margin-top:3px;display:flex;gap:4px;flex-wrap:wrap">
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('booking', (string)$er['Trang_Thai_Dat_Phong']) : '' ?>
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)$er['Trang_Thai_Thanh_Toan']) : '' ?>
                            </div>
                        </td>
                        <td style="font-size:12.2px">
                            <div><strong><?= e($erOld) ?> → <?= e($erNew) ?></strong></div>
                            <div style="color:#0284c7;font-weight:700">+<?= (int)$er['So_Dem_Them'] ?> đêm</div>
                        </td>
                        <td class="adm-nowrap">
                            <strong style="color:#ea580c"><?= formatPrice((float)$er['Chi_Phi_Du_Kien']) ?></strong>
                            <div style="font-size:11.2px;color:#64748b">Tổng đơn: <?= formatPrice((float)$er['Tong_Tien']) ?></div>
                        </td>
                        <td>
                            <span class="ha-badge <?= e($erMeta['badge_class']) ?>">
                                <i class="fa-solid <?= e($erMeta['icon']) ?>"></i> <?= e($erMeta['label']) ?>
                            </span>
                        </td>
                        <td style="font-size:12px;color:#334155;white-space:normal;max-width:260px">
                            <div><?= $erNote !== '' ? e($erNote) : '<span style="color:#94a3b8">—</span>' ?></div>
                            <div style="font-size:11.2px;color:#64748b;margin-top:3px">
                                <?php if (!empty($er['Ten_Nguoi_Xu_Ly'])): ?>
                                    Xử lý bởi: <strong><?= e((string)$er['Ten_Nguoi_Xu_Ly']) ?></strong>
                                <?php elseif ($erSt === 'da_hoan_tat'): ?>
                                    Xử lý bởi: <strong>Hệ thống tự động</strong>
                                <?php else: ?>
                                    Chưa có người xử lý
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-col-actions">
                            <?php if ($erSt === 'cho_duyet' || $erSt === 'da_duyet'): ?>
                            <div style="display:flex;flex-direction:column;gap:6px;align-items:stretch">
                                <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#extension-requests"
                                      style="display:flex;gap:5px;flex-wrap:wrap;align-items:center"
                                      data-adm-confirm="Duyệt và áp dụng gia hạn yêu cầu #YC<?= $erId ?> cho đơn <?= e((string)$er['Ma_Don_Dat_Phong']) ?> (+<?= (int)$er['So_Dem_Them'] ?> đêm đến <?= e($erNew) ?>)? Hệ thống sẽ giữ thêm tồn phòng và cập nhật công nợ thanh toán."
                                      data-adm-confirm-title="Duyệt &amp; áp dụng gia hạn lưu trú">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_extension_request">
                                    <input type="hidden" name="request_id" value="<?= $erId ?>">
                                    <input type="text" name="ly_do" class="ha-input" placeholder="Ghi chú duyệt (tùy chọn)..." style="flex:1;min-width:120px;padding:4px 7px;font-size:11.8px">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">
                                        <i class="fa-solid fa-check"></i> Duyệt &amp; áp dụng
                                    </button>
                                </form>
                                <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center">
                                    <?php if ($erSt === 'cho_duyet'): ?>
                                    <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#extension-requests" style="margin:0">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="mark_extension_approved">
                                        <input type="hidden" name="request_id" value="<?= $erId ?>">
                                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--outline" title="Chuyển sang trạng thái Đã duyệt trước khi áp dụng tồn phòng">
                                            <i class="fa-solid fa-thumbs-up"></i> Duyệt chờ xử lý
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#extension-requests"
                                          style="display:flex;gap:5px;flex:1;min-width:160px;align-items:center"
                                          data-adm-confirm="Xác nhận TỪ CHỐI yêu cầu gia hạn #YC<?= $erId ?> của đơn <?= e((string)$er['Ma_Don_Dat_Phong']) ?>?"
                                          data-adm-confirm-title="Từ chối yêu cầu gia hạn"
                                          data-adm-confirm-tone="danger">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="reject_extension_request">
                                        <input type="hidden" name="request_id" value="<?= $erId ?>">
                                        <input type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do từ chối (>= 5 ký tự)..." style="flex:1;min-width:110px;padding:4px 7px;font-size:11.8px">
                                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">
                                            <i class="fa-solid fa-xmark"></i> Từ chối
                                        </button>
                                    </form>
                                </div>
                            </div>
                            <?php else: ?>
                            <span class="ha-badge ha-badge--slate">Đã khóa xử lý</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ THANH TOÁN MUỘN CẦN XỬ LÝ ═══ -->
    <section id="late-payments" class="ha-card" style="border-color:#fdba74">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title" style="color:#9a3412"><i class="fa-solid fa-triangle-exclamation"></i> Thanh toán muộn cần xử lý (<?= count($lateExceptions) ?>)</h2>
                <p class="ha-card-sub">Đơn đã hủy quá hạn nhưng phát sinh giao dịch VNPay thành công đến muộn. Không tự khôi phục phòng khi hết tồn; không tự động chi hoàn tiền.</p>
            </div>
        </div>
        <?php if (empty($lateExceptions)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có ngoại lệ thanh toán muộn', 'Hiện chưa phát sinh đơn hủy nào nhận được thanh toán thành công đến muộn.', 'fa-circle-check') : '<div class="ha-empty"><p>Không có đơn thanh toán muộn nào cần xử lý.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Đơn &amp; Khách sạn</th>
                        <th>Giao dịch &amp; Số tiền</th>
                        <th>Tình trạng phòng</th>
                        <th>Trạng thái xử lý</th>
                        <th class="adm-col-actions">Xử lý ngoại lệ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lateExceptions as $le): ?>
                    <tr>
                        <td>
                            <strong><?= e((string)$le['Ma_Don_Dat_Phong']) ?></strong>
                            <div style="font-size:11.8px;color:#64748b">#<?= (int)$le['Ma_Dat_Phong'] ?> · <?= e((string)$le['Ten_Khach_San']) ?></div>
                        </td>
                        <td>
                            <span class="adm-code-pill"><?= e((string)$le['Ma_Giao_Dich']) ?></span>
                            <div style="font-weight:700;color:#15803d;margin-top:2px"><?= formatPrice((float)$le['So_Tien_Da_Thu']) ?></div>
                            <div style="font-size:11.5px;color:#64748b"><?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$le['Ngay_Thanh_Toan'])) : e((string)$le['Ngay_Thanh_Toan']) ?></div>
                        </td>
                        <td><?= e((string)$le['Tinh_Trang_Phong']) ?></td>
                        <td>
                            <span class="ha-badge ha-badge--amber"><?= e((string)$le['Trang_Thai_Xu_Ly_Label']) ?></span>
                            <?php if (!empty($le['Ma_Hoan_Tien'])): ?>
                            <div style="margin-top:4px;font-size:11.8px">
                                <a href="<?= BASE_URL ?>admin/hoan-tien/?status=<?= urlencode((string)($le['Hoan_Tien_Trang_Thai'] ?? '')) ?>" style="color:#0284c7;font-weight:700;text-decoration:none">
                                    Phiếu hoàn #<?= (int)$le['Ma_Hoan_Tien'] ?>
                                </a>
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('refund', (string)($le['Hoan_Tien_Trang_Thai'] ?? 'cho_xu_ly')) : '' ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-col-actions">
                            <?php if ($le['Trang_Thai_Xu_Ly'] === 'chua_xu_ly'): ?>
                            <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="late_payment_accept">
                                <input type="hidden" name="booking_id" value="<?= (int)$le['Ma_Dat_Phong'] ?>">
                                <input type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Ghi chú kiểm tra chứng từ..." style="width:160px;padding:5px 8px;font-size:12px">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">Tiếp nhận</button>
                            </form>
                            <?php elseif ($le['Trang_Thai_Xu_Ly'] === 'dang_tiep_nhan'): ?>
                            <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="late_payment_queue_refund">
                                <input type="hidden" name="booking_id" value="<?= (int)$le['Ma_Dat_Phong'] ?>">
                                <input type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do chuyển hoàn tiền..." style="width:160px;padding:5px 8px;font-size:12px">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">Chuyển hoàn tiền</button>
                            </form>
                            <?php else: ?>
                            <span class="ha-badge ha-badge--green">Đã khóa xử lý</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ LỊCH SỬ HỖ TRỢ HỦY / ĐỔI NGÀY ═══ -->
    <section id="support-history" class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7"></i> Lịch sử hỗ trợ hủy / đổi ngày (<?= count($history) ?>)</h2>
                <p class="ha-card-sub">Lưu vết đầy đủ người xử lý, chênh lệch tiền và lý do hỗ trợ sau đặt phòng.</p>
            </div>
        </div>
        <?php if (empty($history)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Chưa có lịch sử hỗ trợ đơn', 'Các thao tác hỗ trợ hủy đơn và đổi ngày lưu trú sẽ được ghi nhận đầy đủ tại đây.', 'fa-clock-rotate-left') : '<div class="ha-empty"><p>Chưa có lịch sử hỗ trợ nào.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời gian</th>
                        <th>Mã đơn</th>
                        <th>Người xử lý</th>
                        <th>Thao tác</th>
                        <th>Lịch lưu trú trước → sau</th>
                        <th>Chênh lệch</th>
                        <th>Lý do</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $h):
                        $oldRng = function_exists('admFormatDateRange') ? admFormatDateRange((string)$h['Ngay_Nhan_Truoc'], (string)$h['Ngay_Tra_Truoc']) : ($h['Ngay_Nhan_Truoc'] . '→' . $h['Ngay_Tra_Truoc']);
                        $newRng = !empty($h['Ngay_Nhan_Sau'])
                            ? (function_exists('admFormatDateRange') ? admFormatDateRange((string)$h['Ngay_Nhan_Sau'], (string)$h['Ngay_Tra_Sau']) : ($h['Ngay_Nhan_Sau'] . '→' . $h['Ngay_Tra_Sau']))
                            : 'Đã hủy đơn';
                        $hRoleLbl = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)$h['Vai_Tro_Thuc_Hien']) : 'Vận hành';
                    ?>
                    <tr>
                        <td class="adm-nowrap"><?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$h['Ngay_Thuc_Hien'])) : e((string)$h['Ngay_Thuc_Hien']) ?></td>
                        <td><span class="adm-code-pill"><?= e((string)$h['Ma_Don_Dat_Phong']) ?></span></td>
                        <td>
                            <strong><?= e((string)$h['Ten_Nguoi_Thuc_Hien']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= e($hRoleLbl) ?></div>
                        </td>
                        <td><?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('support_op', (string)$h['Thao_Tac']) : e((string)$h['Thao_Tac']) ?></td>
                        <td style="font-size:12px">
                            <div>Trước: <?= e($oldRng) ?></div>
                            <div style="color:#0284c7;font-weight:600">Sau: <?= e($newRng) ?></div>
                        </td>
                        <td class="adm-nowrap"><strong><?= formatPrice((float)$h['Chenh_Lech_Tien']) ?></strong></td>
                        <td style="font-size:12.3px"><?= e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$h['Ly_Do']) : (string)$h['Ly_Do']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
