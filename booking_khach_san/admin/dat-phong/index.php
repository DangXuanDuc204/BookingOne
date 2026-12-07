<?php
/**
 * admin/dat-phong/index.php
 * Quản lý đơn đặt phòng dành cho Chủ khách sạn/Đối tác (hotel_admin) & Quản trị viên (admin).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/booking-management-functions.php';
require_once __DIR__ . '/../../includes/booking-ops-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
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
$activeScopeHid   = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
$actionSuccess    = '';
$actionError      = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        if ($action === 'transition_status') {
            $res = transitionManagedBookingStatus(
                $db,
                $userId,
                $userRole,
                (int)($_POST['booking_id'] ?? 0),
                trim((string)($_POST['target_status'] ?? '')),
                trim((string)($_POST['ma_xac_nhan_khach_san'] ?? '')),
                trim((string)($_POST['ghi_chu_xac_nhan'] ?? ''))
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể cập nhật trạng thái đơn.';
            }
        } elseif ($action === 'reject_booking') {
            $res = rejectManagedBooking(
                $db,
                $userId,
                $userRole,
                (int)($_POST['booking_id'] ?? 0),
                trim((string)($_POST['ly_do_tu_choi'] ?? ''))
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể từ chối đơn.';
            }
        } elseif ($action === 'mark_no_show') {
            $res = executeNoShowHandling($db, $userId, $userRole, (int)($_POST['booking_id'] ?? 0), trim((string)($_POST['ly_do_no_show'] ?? '')));
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể xử lý No-Show.';
            }
        } elseif ($action === 'release_expired_hold') {
            $res = releaseManagedExpiredBookingHoldById(
                $db,
                $userId,
                $userRole,
                (int)($_POST['booking_id'] ?? 0),
                [
                    'allow_protected_override' => !empty($_POST['allow_protected_override']),
                    'override_reason'          => trim((string)($_POST['override_reason'] ?? '')),
                ]
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể giải phóng giữ chỗ quá hạn.';
            }
        } elseif ($action === 'sweep_expired_holds' || $action === 'controlled_hold_release') {
            if (!in_array($userRole, ['admin', 'super_admin'], true)) {
                http_response_code(403);
                $actionError = 'Chỉ Quản trị viên Tổng mới có quyền quét và giải phóng giữ chỗ quá hạn hàng loạt.';
            } else {
                $holdMode       = trim((string)($_POST['hold_mode'] ?? ($action === 'controlled_hold_release' ? 'preview' : 'execute')));
                $isDryRun       = ($holdMode !== 'execute');
                $reqSweepHid    = isset($_POST['hotel_id']) ? (int)$_POST['hotel_id'] : 0;
                $reqLimit       = max(1, min(50, (int)($_POST['hold_limit'] ?? 50)));
                $allowOverride  = !empty($_POST['allow_protected_override']);
                $overrideReason = trim((string)($_POST['override_reason'] ?? ''));

                $sweepRes = releaseManagedExpiredBookingHoldsScoped(
                    $db,
                    $userId,
                    $userRole,
                    $reqSweepHid,
                    $reqLimit,
                    [
                        'dry_run'                  => $isDryRun,
                        'trigger_source'           => $isDryRun ? 'admin_ui_preview' : 'admin_manual_controlled',
                        'allow_protected_override' => $allowOverride,
                        'override_reason'          => $overrideReason,
                    ]
                );
                if (!empty($sweepRes['success'])) {
                    $actionSuccess = (string)$sweepRes['message'];
                    if ($isDryRun) {
                        $postedHoldPreview = $sweepRes;
                    }
                } else {
                    if (!empty($sweepRes['http_status']) && (int)$sweepRes['http_status'] >= 400) {
                        http_response_code((int)$sweepRes['http_status']);
                    }
                    $actionError = $sweepRes['message'] ?? 'Không thể quét giữ chỗ quá hạn.';
                }
            }
        } elseif ($action === 'approve_extension_request' || $action === 'reject_extension_request') {
            $extReqId = (int)($_POST['request_id'] ?? 0);
            $extNote  = trim((string)($_POST['ghi_chu_xu_ly'] ?? ''));
            if ($extReqId <= 0) {
                http_response_code(400);
                $actionError = 'Mã yêu cầu gia hạn không hợp lệ.';
            } else {
                $stExtChk = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1');
                $stExtChk->execute([':rid' => $extReqId]);
                $extChkRow = $stExtChk->fetch(PDO::FETCH_ASSOC);
                if (!$extChkRow) {
                    http_response_code(404);
                    $actionError = 'Không tìm thấy yêu cầu gia hạn #' . $extReqId . '.';
                } else {
                    $extPerm = userCanManageHotel($db, $userId, $userRole, (int)$extChkRow['Ma_Khach_San']);
                    if (empty($extPerm['allowed'])) {
                        http_response_code((int)($extPerm['http_status'] ?? 403));
                        $actionError = (string)($extPerm['message'] ?? 'Bạn không có quyền xử lý yêu cầu gia hạn của khách sạn này.');
                    } elseif ($action === 'reject_extension_request') {
                        if (mb_strlen($extNote, 'UTF-8') < 4) {
                            http_response_code(400);
                            $actionError = 'Vui lòng nhập lý do từ chối gia hạn (tối thiểu 4 ký tự).';
                        } else {
                            try {
                                $db->beginTransaction();
                                $stLk = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1 FOR UPDATE');
                                $stLk->execute([':rid' => $extReqId]);
                                $curExt = $stLk->fetch(PDO::FETCH_ASSOC);
                                if (!$curExt || !in_array((string)$curExt['Trang_Thai'], ['cho_duyet', 'da_duyet'], true)) {
                                    $db->rollBack();
                                    http_response_code(409);
                                    $actionError = 'Yêu cầu gia hạn #' . $extReqId . ' không còn ở trạng thái chờ xử lý.';
                                } else {
                                    $oldGhiChu = trim((string)($curExt['Ghi_Chu'] ?? ''));
                                    $newGhiChu = trim(($oldGhiChu !== '' ? ($oldGhiChu . ' | ') : '') . 'Từ chối (' . $userRole . '): ' . $extNote);
                                    $db->prepare("
                                        UPDATE YEU_CAU_GIA_HAN
                                        SET Trang_Thai = 'tu_choi',
                                            Ghi_Chu = :gc,
                                            Ma_Nguoi_Xu_Ly = :uid,
                                            Ngay_Cap_Nhat = NOW()
                                        WHERE Ma_Yeu_Cau = :rid
                                    ")->execute([
                                        ':gc'  => mb_substr($newGhiChu, 0, 1000, 'UTF-8'),
                                        ':uid' => $userId,
                                        ':rid' => $extReqId,
                                    ]);
                                    if (function_exists('boEmitInAppBookingAlert')) {
                                        boEmitInAppBookingAlert(
                                            $db,
                                            (int)$curExt['Ma_Dat_Phong'],
                                            (int)$curExt['Ma_Khach_San'],
                                            (int)$curExt['Ma_Nguoi_Dung'],
                                            'Yêu cầu gia hạn lưu trú #' . $extReqId . ' chưa được chấp thuận',
                                            'Khách sạn đã từ chối yêu cầu gia hạn đến ngày ' . date('d/m/Y', strtotime((string)$curExt['Ngay_Tra_Moi'])) . '. Lý do: ' . $extNote,
                                            'extension_rejected',
                                            $userRole,
                                            $userId
                                        );
                                    }
                                    $db->commit();
                                    $actionSuccess = 'Đã từ chối yêu cầu gia hạn #' . $extReqId . '.';
                                }
                            } catch (Throwable $rejErr) {
                                if ($db->inTransaction()) {
                                    $db->rollBack();
                                }
                                http_response_code(500);
                                error_log('[WR-ADM-014] reject_extension_request error: ' . $rejErr->getMessage());
                                $actionError = 'Lỗi hệ thống khi từ chối yêu cầu gia hạn.';
                            }
                        }
                    } else {
                        // approve_extension_request — call shared boApproveStayExtensionRequest() when available
                        if (function_exists('boApproveStayExtensionRequest')) {
                            $extRes = boApproveStayExtensionRequest(
                                $db,
                                $extReqId,
                                $userId,
                                $userRole,
                                $extNote,
                                isHotelAdmin() ? array_keys($allowedHotelMap) : null
                            );
                            if (!empty($extRes['success'])) {
                                $actionSuccess = (string)($extRes['message'] ?? ('Đã duyệt và áp dụng yêu cầu gia hạn #' . $extReqId . '.'));
                            } else {
                                if (!empty($extRes['http_status']) && (int)$extRes['http_status'] >= 400) {
                                    http_response_code((int)$extRes['http_status']);
                                }
                                $actionError = (string)($extRes['message'] ?? 'Không thể duyệt yêu cầu gia hạn #' . $extReqId . '.');
                            }
                        } else {
                            // Atomic multi-room sorted-lock fallback when sibling helper is not yet loaded
                            try {
                                $db->beginTransaction();
                                $stReq = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Yeu_Cau = :rid LIMIT 1 FOR UPDATE');
                                $stReq->execute([':rid' => $extReqId]);
                                $reqRow = $stReq->fetch(PDO::FETCH_ASSOC);
                                if (!$reqRow || !in_array((string)$reqRow['Trang_Thai'], ['cho_duyet', 'da_duyet'], true)) {
                                    $db->rollBack();
                                    http_response_code(409);
                                    $actionError = 'Yêu cầu gia hạn #' . $extReqId . ' đã được xử lý trước đó.';
                                } else {
                                    $reqBid = (int)$reqRow['Ma_Dat_Phong'];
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
                                        if ($newCheckout <= $oldCheckoutDb) {
                                            $db->rollBack();
                                            http_response_code(409);
                                            $actionError = 'Ngày trả phòng đề xuất không hợp lệ so với ngày trả hiện tại.';
                                        } else {
                                            $stRm = $db->prepare("
                                                SELECT Ma_Dat_Phong_Phong, Ma_Loai_Phong, Gia_Moi_Dem, So_Luong_Phong, Thanh_Tien
                                                FROM DATPHONG_PHONG
                                                WHERE Ma_Dat_Phong = :bid
                                                ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC
                                                FOR UPDATE
                                            ");
                                            $stRm->execute([':bid' => $reqBid]);
                                            $rmRows = $stRm->fetchAll(PDO::FETCH_ASSOC);
                                            if (empty($rmRows)) {
                                                $db->rollBack();
                                                http_response_code(409);
                                                $actionError = 'Đơn #' . $reqBid . ' thiếu chi tiết hạng phòng.';
                                            } else {
                                                $soDemMoi = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckinDb)) / 86400));
                                                $tienGiaHan = 0.0;
                                                $rmUpdates = [];
                                                $applyBlock = '';
                                                foreach ($rmRows as $rRow) {
                                                    $rtId = (int)$rRow['Ma_Loai_Phong'];
                                                    $soPhong = max(1, (int)$rRow['So_Luong_Phong']);
                                                    $pCalc = calculateMultiNightRoomPrice($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
                                                    if (empty($pCalc['ok'])) {
                                                        $applyBlock = 'Thiếu lịch giá hợp lệ cho các đêm gia hạn.';
                                                        break;
                                                    }
                                                    $avChk = checkRoomAvailability($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, true, $reqBid);
                                                    if (empty($avChk['available']) || !decreaseInventory($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, $reqBid)) {
                                                        $applyBlock = 'Không đủ tồn phòng trống cho khoảng ngày gia hạn.';
                                                        break;
                                                    }
                                                    confirmHeldInventory($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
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
                                                    $actionError = 'Không thể duyệt gia hạn #' . $extReqId . ': ' . $applyBlock;
                                                } else {
                                                    foreach ($rmUpdates as $ru) {
                                                        $newAvgNight = round($ru['thanh_tien_moi'] / max(1, $soDemMoi * $ru['so_phong']), 2);
                                                        $db->prepare('UPDATE DATPHONG_PHONG SET Gia_Moi_Dem = :g, Thanh_Tien = :tt WHERE Ma_Dat_Phong_Phong = :id')
                                                           ->execute([':g' => $newAvgNight, ':tt' => $ru['thanh_tien_moi'], ':id' => $ru['dpp_id']]);
                                                        $insNight = $db->prepare('INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem) VALUES (:dpp, :ngay, :gia) ON DUPLICATE KEY UPDATE Gia_Moi_Dem = VALUES(Gia_Moi_Dem)');
                                                        foreach ($ru['nightly_breakdown'] as $nb) {
                                                            $insNight->execute([':dpp' => $ru['dpp_id'], ':ngay' => $nb['ngay'], ':gia' => $nb['gia']]);
                                                        }
                                                    }
                                                    $newTamTinh = round((float)$dpExt['Tam_Tinh'] + $tienGiaHan, 2);
                                                    $stTax = $db->prepare('SELECT COALESCE(dt.Ty_Le_Thue_VAT, 0) AS vat, COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0) AS fee FROM KHACHSAN ks LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac WHERE ks.Ma_Khach_San = :hid LIMIT 1');
                                                    $stTax->execute([':hid' => (int)$dpExt['Ma_Khach_San']]);
                                                    $txR = $stTax->fetch(PDO::FETCH_ASSOC) ?: ['vat' => 0, 'fee' => 0];
                                                    $extraTax = round($tienGiaHan * (((float)$txR['vat'] + (float)$txR['fee']) / 100), 2);
                                                    $newTax = round((float)($dpExt['Thue_Phi'] ?? 0) + $extraTax, 2);
                                                    $newTongTien = round((float)$dpExt['Tong_Tien'] + $tienGiaHan + $extraTax, 2);
                                                    $db->prepare('UPDATE DATPHONG SET Ngay_Tra_Phong = :co, So_Dem = :sd, Tam_Tinh = :tt, Thue_Phi = :tp, Tong_Tien = :tong, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :bid')
                                                       ->execute([':co' => $newCheckout, ':sd' => $soDemMoi, ':tt' => $newTamTinh, ':tp' => $newTax, ':tong' => $newTongTien, ':bid' => $reqBid]);
                                                    $oldGc = trim((string)($reqRow['Ghi_Chu'] ?? ''));
                                                    $finGc = trim(($oldGc !== '' ? ($oldGc . ' | ') : '') . 'Đã duyệt áp dụng (' . $userRole . ')' . ($extNote !== '' ? (': ' . $extNote) : ''));
                                                    $db->prepare("UPDATE YEU_CAU_GIA_HAN SET Trang_Thai = 'da_hoan_tat', Chi_Phi_Du_Kien = :cp, Ghi_Chu = :gc, Ma_Nguoi_Xu_Ly = :uid, Ngay_Cap_Nhat = NOW() WHERE Ma_Yeu_Cau = :rid")
                                                       ->execute([':cp' => round($tienGiaHan + $extraTax, 2), ':gc' => mb_substr($finGc, 0, 1000, 'UTF-8'), ':uid' => $userId, ':rid' => $extReqId]);
                                                    if (function_exists('boEmitInAppBookingAlert')) {
                                                        boEmitInAppBookingAlert(
                                                            $db,
                                                            $reqBid,
                                                            (int)$dpExt['Ma_Khach_San'],
                                                            (int)$reqRow['Ma_Nguoi_Dung'],
                                                            'Yêu cầu gia hạn lưu trú #' . $extReqId . ' đã được chấp thuận',
                                                            'Đơn #' . $reqBid . ' đã được gia hạn đến ' . date('d/m/Y', strtotime($newCheckout)) . ' (phụ thu +' . number_format($tienGiaHan + $extraTax, 0, ',', '.') . ' ₫).',
                                                            'extension_approved',
                                                            $userRole,
                                                            $userId
                                                        );
                                                    }
                                                    $db->commit();
                                                    $actionSuccess = 'Đã duyệt và áp dụng gia hạn #' . $extReqId . ' cho đơn #' . $reqBid . ' đến ' . date('d/m/Y', strtotime($newCheckout)) . ' (+' . formatPrice($tienGiaHan + $extraTax) . ').';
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
                                error_log('[WR-ADM-014] approve_extension_request fallback error: ' . $extErr->getMessage());
                                $actionError = 'Lỗi hệ thống khi áp dụng gia hạn lưu trú.';
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'approve_date_change_request' || $action === 'reject_date_change_request') {
            $dcReqId   = (int)($_POST['request_id'] ?? 0);
            $dcNote    = trim((string)($_POST['ghi_chu_xu_ly'] ?? ''));
            $scopedIds = isHotelAdmin() ? array_keys($allowedHotelMap) : null;
            if ($action === 'approve_date_change_request') {
                $dcRes = boApproveDateChangeRequest($db, $dcReqId, $userId, $userRole, $dcNote, $scopedIds);
            } else {
                $dcRes = boRejectDateChangeRequest($db, $dcReqId, $userId, $userRole, $dcNote, $scopedIds);
            }
            if (!empty($dcRes['success'])) {
                $actionSuccess = (string)($dcRes['message'] ?? ('Đã xử lý yêu cầu đổi ngày #' . $dcReqId . '.'));
            } else {
                if (!empty($dcRes['http_status']) && (int)$dcRes['http_status'] >= 400) {
                    http_response_code((int)$dcRes['http_status']);
                }
                $actionError = (string)($dcRes['message'] ?? ('Không thể xử lý yêu cầu đổi ngày #' . $dcReqId . '.'));
            }
        } elseif ($action === 'update_hotel_reschedule_policy') {
            $polHotelId = (int)($_POST['policy_hotel_id'] ?? 0);
            $polMode    = trim((string)($_POST['che_do_doi_ngay'] ?? 'require_approval'));
            $polSla     = (int)($_POST['han_xu_ly_doi_ngay_gio'] ?? 24);
            $polRes     = boUpdateHotelDateChangePolicy($db, $polHotelId, $polMode, $polSla, $userId, $userRole);
            if (!empty($polRes['success'])) {
                $actionSuccess = (string)($polRes['message'] ?? 'Đã cập nhật chính sách đổi ngày.');
            } else {
                if (!empty($polRes['http_status']) && (int)$polRes['http_status'] >= 400) {
                    http_response_code((int)$polRes['http_status']);
                }
                $actionError = (string)($polRes['message'] ?? 'Không thể cập nhật chính sách đổi ngày.');
            }
        } else {
            http_response_code(400);
            $actionError = 'Thao tác không được hỗ trợ.';
        }
    }
}

$rawHotelId = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
if ($rawHotelId > 0 && !isset($allowedHotelMap[$rawHotelId])) {
    renderBookingOne403Page('Bạn không có quyền xem đơn đặt phòng của khách sạn #' . $rawHotelId . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/dat-phong/', 'Quay về Đơn đặt phòng');
}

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

$filters = [
    'hotel_id'     => $rawHotelId,
    'booking_code' => trim((string)($_GET['booking_code'] ?? '')),
    'stay_date'    => trim((string)($_GET['stay_date'] ?? '')),
    'status'       => trim((string)($_GET['status'] ?? '')),
    'data_scope'   => $dataScope,
];

$bookingsRaw  = getManagedBookingsList($db, $userId, $userRole, $filters);
// [BC173 / WR-BOOK-002] Defensively deduplicate by Ma_Dat_Phong so multi-room bookings NEVER produce duplicate rows
$bookings     = [];
$_seenBkIds   = [];
foreach ($bookingsRaw as $_bRaw) {
    $_bidKey = (int)($_bRaw['Ma_Dat_Phong'] ?? 0);
    if ($_bidKey > 0 && isset($_seenBkIds[$_bidKey])) {
        continue;
    }
    if ($_bidKey > 0) {
        $_seenBkIds[$_bidKey] = true;
    }
    $bookings[] = $_bRaw;
}
$bkHotelIds   = array_map(static fn($b) => (int)($b['Ma_Khach_San'] ?? 0), $bookings);
$bkCoverMap   = getHotelCoverImageMap($db, array_merge(array_keys($allowedHotelMap), $bkHotelIds));
$transitions  = getPartnerBookingTransitions();
$sweepHistory = getHoldSweepRunHistory($db, 10);
$scopeAlertIds = $rawHotelId > 0 ? [$rawHotelId] : array_keys($allowedHotelMap);
$bookingAlertsSummary = getHotelBookingAlertsSummary($db, $scopeAlertIds, null, isHotelAdmin() ? null : $dataScope);
$holdPreviewLimit = max(1, min(50, (int)($_REQUEST['hold_limit'] ?? 50)));
$holdPreview = isset($postedHoldPreview) && is_array($postedHoldPreview)
    ? $postedHoldPreview
    : previewExpiredBookingHolds($db, [
        'hotel_ids'  => $rawHotelId > 0 ? [$rawHotelId] : [],
        'limit'      => $holdPreviewLimit,
        'actor_role' => $userRole,
    ]);
$expandHoldPreview = isset($postedHoldPreview) || ((string)($_GET['preview_holds'] ?? '') === '1');

$viewId     = (int)($_REQUEST['view_id'] ?? ($_POST['booking_id'] ?? 0));
$detailData = null;
if ($viewId > 0) {
    $detailRes = getManagedBookingDetail($db, $userId, $userRole, $viewId);
    if (!empty($detailRes['allowed'])) {
        $detailData = $detailRes;
    } elseif ($actionError === '' && !empty($detailRes['http_status']) && (int)$detailRes['http_status'] >= 400) {
        http_response_code((int)$detailRes['http_status']);
        $actionError = $detailRes['message'];
    }
}

// [BC172 / AI-P1-01 / DEF-HADM-01 + BC173 / WR-BOOK-002 / WR-HA-019 / WR-ADM-014]
// Batch-load multi-room lines, booked services, incidental charges, physical room assignments, and pending stay extensions
$dpRoomsMap         = [];
$dpServicesMap      = [];
$dpIncidentalsMap   = [];
$dpAssignedRoomsMap = [];
$dpDateChangeMap    = [];
if (!empty($bookings)) {
    $dpBids = array_values(array_unique(array_filter(array_map(
        static fn(array $r): int => (int)($r['Ma_Dat_Phong'] ?? 0),
        $bookings
    ))));
    if (!empty($dpBids)) {
        $dpInSql = implode(',', $dpBids);
        try {
            $stDpRms = $db->query("
                SELECT dpp.Ma_Dat_Phong, dpp.Ma_Dat_Phong_Phong, dpp.Ma_Loai_Phong,
                       dpp.So_Luong_Phong, dpp.So_Nguoi_Lon, dpp.So_Tre_Em,
                       dpp.Gia_Moi_Dem, dpp.Thanh_Tien, lp.Ten_Loai_Phong,
                       lp.Loai_Giuong, lp.Hang_Phong_Chuan
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong IN ({$dpInSql})
                ORDER BY dpp.Ma_Dat_Phong ASC, dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
            ");
            foreach ($stDpRms->fetchAll(PDO::FETCH_ASSOC) as $rmRow) {
                $dpRoomsMap[(int)$rmRow['Ma_Dat_Phong']][] = $rmRow;
            }
        } catch (Throwable $e) {
            $dpRoomsMap = [];
        }
        try {
            $stDpSvc = $db->query("
                SELECT dpdv.Ma_Dat_Phong, dpdv.Ma_Dich_Vu, dpdv.So_Luong, dpdv.Don_Gia, dpdv.Thanh_Tien,
                       dv.Ten_Dich_Vu
                FROM DATPHONG_DICHVU dpdv
                JOIN DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                WHERE dpdv.Ma_Dat_Phong IN ({$dpInSql})
                ORDER BY dpdv.Ma_Dat_Phong ASC, dpdv.Ma_DP_Dich_Vu ASC
            ");
            foreach ($stDpSvc->fetchAll(PDO::FETCH_ASSOC) as $svRow) {
                $dpServicesMap[(int)$svRow['Ma_Dat_Phong']][] = $svRow;
            }
        } catch (Throwable $e) {
            $dpServicesMap = [];
        }
        try {
            $stDpInc = $db->query("
                SELECT Ma_Dat_Phong,
                       COUNT(*) AS cnt,
                       COALESCE(SUM(CASE WHEN Trang_Thai != 'mien_phi' THEN So_Tien ELSE 0 END), 0) AS total_amt,
                       COALESCE(SUM(CASE WHEN Trang_Thai = 'chua_thanh_toan' THEN So_Tien ELSE 0 END), 0) AS unpaid_amt,
                       COALESCE(SUM(CASE WHEN Trang_Thai = 'da_thanh_toan' THEN So_Tien ELSE 0 END), 0) AS paid_amt
                FROM CHI_PHI_PHAT_SINH_LUUTRU
                WHERE Ma_Dat_Phong IN ({$dpInSql})
                GROUP BY Ma_Dat_Phong
            ");
            foreach ($stDpInc->fetchAll(PDO::FETCH_ASSOC) as $incRow) {
                $dpIncidentalsMap[(int)$incRow['Ma_Dat_Phong']] = [
                    'count'  => (int)$incRow['cnt'],
                    'total'  => round((float)$incRow['total_amt'], 2),
                    'unpaid' => round((float)$incRow['unpaid_amt'], 2),
                    'paid'   => round((float)$incRow['paid_amt'], 2),
                ];
            }
        } catch (Throwable $e) {
            $dpIncidentalsMap = [];
        }
        try {
            $stDpPhys = $db->query("
                SELECT ppl.Ma_Dat_Phong, p.So_Phong, ppl.Trang_Thai
                FROM PHAN_PHONG_LUUTRU ppl
                JOIN PHONG p ON p.Ma_Phong = ppl.Ma_Phong
                WHERE ppl.Ma_Dat_Phong IN ({$dpInSql})
                  AND ppl.Trang_Thai IN ('dang_gan', 'dang_o', 'da_tra')
                ORDER BY ppl.Ma_Dat_Phong ASC, ppl.Ma_Phan_Phong ASC
            ");
            foreach ($stDpPhys->fetchAll(PDO::FETCH_ASSOC) as $prRow) {
                $dpAssignedRoomsMap[(int)$prRow['Ma_Dat_Phong']][] = $prRow;
            }
        } catch (Throwable $e) {
            $dpAssignedRoomsMap = [];
        }
        if (function_exists('boGetPendingDateChangeCountsByBookingIds')) {
            $dpDateChangeMap = boGetPendingDateChangeCountsByBookingIds($db, $dpBids);
        }
    }
}

// [BC176 Section XXII] Batch-load structured bed configurations (`loai_phong_giuong`) for all booking room lines
$dpRoomBedConfigsMap = [];
$_allDpRoomTypeIds   = [];
foreach ($dpRoomsMap as $_rmList) {
    foreach ($_rmList as $_rmItem) {
        if (!empty($_rmItem['Ma_Loai_Phong'])) {
            $_allDpRoomTypeIds[] = (int)$_rmItem['Ma_Loai_Phong'];
        }
    }
}
if (!empty($detailData['rooms'])) {
    foreach ($detailData['rooms'] as $_dRm) {
        if (!empty($_dRm['Ma_Loai_Phong'])) {
            $_allDpRoomTypeIds[] = (int)$_dRm['Ma_Loai_Phong'];
        }
    }
}
if (!empty($_allDpRoomTypeIds) && function_exists('boGetRoomTypeBedConfigs')) {
    $dpRoomBedConfigsMap = boGetRoomTypeBedConfigs($db, $_allDpRoomTypeIds);
}
$dpFormatRoomBedSummary = static function (array $rm) use ($dpRoomBedConfigsMap): string {
    $rid = (int)($rm['Ma_Loai_Phong'] ?? 0);
    $beds = $dpRoomBedConfigsMap[$rid] ?? [];
    if (!empty($beds) && function_exists('boFormatBedConfigRowsVi')) {
        $s = boFormatBedConfigRowsVi($beds);
        if ($s !== '') {
            return $s;
        }
    }
    return trim((string)($rm['Loai_Giuong'] ?? ''));
};

// [BC174 WR-POST-006] Hàng đợi yêu cầu đổi ngày lưu trú (YEU_CAU_DOI_NGAY) & chính sách chế độ đổi ngày theo khách sạn
$pendingDateChangeRequests = [];
if (!empty($scopeAlertIds) && function_exists('boGetDateChangeRequestsForQueue')) {
    $pendingDateChangeRequests = boGetDateChangeRequestsForQueue($db, [
        'hotel_ids' => $scopeAlertIds,
        'statuses'  => ['cho_duyet'],
        'limit'     => 30,
    ]);
}
$policyTargetHotelId = $rawHotelId > 0
    ? $rawHotelId
    : (!empty($manageableHotels) ? (int)($manageableHotels[0]['Ma_Khach_San'] ?? 0) : 0);
$activeHotelDateChangePolicy = ($policyTargetHotelId > 0 && function_exists('boGetHotelDateChangePolicy'))
    ? boGetHotelDateChangePolicy($db, $policyTargetHotelId)
    : ['hotel_id' => 0, 'mode' => 'require_approval', 'sla_hours' => 24, 'mode_label' => 'Cần khách sạn xét duyệt trong 24 giờ'];

// Pending stay-extension requests scoped to active hotel(s) (WR-ADM-014)
$pendingExtensions = [];
if (!empty($scopeAlertIds)) {
    $extScopeSql = implode(',', array_map('intval', $scopeAlertIds));
    try {
        $pendingExtensions = $db->query("
            SELECT yc.*, dp.Ma_Don_Dat_Phong, dp.Ten_Nguoi_Lien_He, dp.So_Dien_Thoai_Lien_He,
                   dp.Ngay_Nhan_Phong, dp.Trang_Thai_Dat_Phong, dp.Tong_Tien,
                   ks.Ten_Khach_San,
                   (SELECT GROUP_CONCAT(CONCAT(lp2.Ten_Loai_Phong, ' ×', dpp2.So_Luong_Phong) ORDER BY dpp2.Ma_Loai_Phong ASC SEPARATOR ', ')
                    FROM DATPHONG_PHONG dpp2
                    JOIN LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = dpp2.Ma_Loai_Phong
                    WHERE dpp2.Ma_Dat_Phong = yc.Ma_Dat_Phong) AS Room_Summary
            FROM YEU_CAU_GIA_HAN yc
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = yc.Ma_Dat_Phong
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = yc.Ma_Khach_San
            WHERE yc.Ma_Khach_San IN ({$extScopeSql})
              AND yc.Trang_Thai IN ('cho_duyet', 'da_duyet')
            ORDER BY FIELD(yc.Trang_Thai, 'cho_duyet', 'da_duyet'), yc.Ngay_Tao ASC
            LIMIT 30
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $pendingExtensions = [];
    }
}

// Enrich selected booking detail with incidentals, staying guests (KHACH_O), physical rooms, extension history, and loyalty points
$detailIncidentals   = ['items' => [], 'total' => 0.0, 'paid_at_desk' => 0.0, 'unpaid' => 0.0, 'waived' => 0.0];
$detailGuests        = [];
$detailAssignedRooms = [];
$detailExtensions    = [];
$detailDateChangeRequests = [];
$detailLoyalty       = ['redeemed_pts' => 0, 'earned_pts' => 0];
if ($detailData && !empty($detailData['booking']['Ma_Dat_Phong'])) {
    $detBid = (int)$detailData['booking']['Ma_Dat_Phong'];
    if (function_exists('boGetBookingIncidentalCharges')) {
        $incRes = boGetBookingIncidentalCharges($db, $detBid);
        if (is_array($incRes)) {
            $detailIncidentals = array_merge($detailIncidentals, $incRes);
        }
    } else {
        try {
            $stIncDet = $db->prepare('SELECT * FROM CHI_PHI_PHAT_SINH_LUUTRU WHERE Ma_Dat_Phong = :bid ORDER BY Ma_Chi_Phi ASC');
            $stIncDet->execute([':bid' => $detBid]);
            $incItems = $stIncDet->fetchAll(PDO::FETCH_ASSOC);
            $incPaid = 0.0; $incUnpaid = 0.0; $incWaived = 0.0;
            foreach ($incItems as $itI) {
                $amt = (float)($itI['So_Tien'] ?? 0);
                $stI = (string)($itI['Trang_Thai'] ?? 'chua_thanh_toan');
                if ($stI === 'da_thanh_toan' || $stI === 'da_thu_tai_quay') {
                    $incPaid += $amt;
                } elseif ($stI === 'mien_phi') {
                    $incWaived += $amt;
                } else {
                    $incUnpaid += $amt;
                }
            }
            $detailIncidentals = [
                'items'        => $incItems,
                'total'        => round($incPaid + $incUnpaid, 2),
                'paid_at_desk' => round($incPaid, 2),
                'unpaid'       => round($incUnpaid, 2),
                'waived'       => round($incWaived, 2),
            ];
        } catch (Throwable $e) {
        }
    }
    try {
        $stKo = $db->prepare('SELECT * FROM KHACH_O WHERE Ma_Dat_Phong = :bid ORDER BY Ma_Khach_O ASC');
        $stKo->execute([':bid' => $detBid]);
        $detailGuests = $stKo->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $detailGuests = [];
    }
    try {
        $stPpl = $db->prepare("
            SELECT ppl.*, p.So_Phong, p.Tang, p.Khu_Vuc, lp.Ten_Loai_Phong
            FROM PHAN_PHONG_LUUTRU ppl
            JOIN PHONG p ON p.Ma_Phong = ppl.Ma_Phong
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
            WHERE ppl.Ma_Dat_Phong = :bid
            ORDER BY ppl.Ma_Phan_Phong ASC
        ");
        $stPpl->execute([':bid' => $detBid]);
        $detailAssignedRooms = $stPpl->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $detailAssignedRooms = [];
    }
    try {
        $stExtD = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Dat_Phong = :bid ORDER BY Ma_Yeu_Cau DESC');
        $stExtD->execute([':bid' => $detBid]);
        $detailExtensions = $stExtD->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $detailExtensions = [];
    }
    if (function_exists('boGetDateChangeRequestsForBooking')) {
        $detailDateChangeRequests = boGetDateChangeRequestsForBooking($db, $detBid);
    }
    try {
        $stLpDet = $db->prepare('SELECT Loai_Giao_Dich, So_Diem FROM LICH_SU_DIEM_THUONG WHERE Ma_Dat_Phong = :bid ORDER BY Ma_Giao_Dich_Diem ASC');
        $stLpDet->execute([':bid' => $detBid]);
        foreach ($stLpDet->fetchAll(PDO::FETCH_ASSOC) as $lpRow) {
            $lpType = (string)($lpRow['Loai_Giao_Dich'] ?? '');
            $lpPts  = (int)($lpRow['So_Diem'] ?? 0);
            if ($lpType === 'redeem_booking') {
                $detailLoyalty['redeemed_pts'] += abs($lpPts);
            } elseif ($lpType === 'earn_booking' && $lpPts > 0) {
                $detailLoyalty['earned_pts'] += $lpPts;
            }
        }
    } catch (Throwable $e) {
        $detailLoyalty = ['redeemed_pts' => 0, 'earned_pts' => 0];
    }
    if ($detailLoyalty['redeemed_pts'] <= 0 && !empty($detailData['booking']['Diem_Thuong_Su_Dung'])) {
        $detailLoyalty['redeemed_pts'] = abs((int)$detailData['booking']['Diem_Thuong_Su_Dung']);
    }
}

$pageTitle = (isHotelAdmin() ? 'Quản lý booking và thanh toán' : 'Quản lý đơn đặt phòng') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/booking.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

$fmtMoney = static fn($v): string => function_exists('admFormatMoney') ? admFormatMoney($v) : formatPrice((float)$v);
$fmtNum   = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
$fmtDT    = static fn(?string $v): string => function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—');
$fmtDate  = static fn(?string $v): string => function_exists('admFormatDate') ? admFormatDate($v) : ($v ? dateVN($v) : '—');

$bkKpi = ['total' => count($bookings), 'pending' => 0, 'confirmed' => 0, 'inhouse_done' => 0, 'cancelled' => 0];
foreach ($bookings as $_bItem) {
    $_st = (string)($_bItem['Trang_Thai_Dat_Phong'] ?? '');
    if ($_st === 'cho_xac_nhan') $bkKpi['pending']++;
    elseif ($_st === 'da_xac_nhan') $bkKpi['confirmed']++;
    elseif (in_array($_st, ['da_nhan_phong', 'da_tra_phong'], true)) $bkKpi['inhouse_done']++;
    elseif (in_array($_st, ['da_huy', 'khong_den', 'no_show'], true)) $bkKpi['cancelled']++;
}
$bkPage       = max(1, is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1);
$bkPerPage    = 20;
$bkTotalRows  = count($bookings);
$bkTotalPages = max(1, (int)ceil($bkTotalRows / $bkPerPage));
if ($bkPage > $bkTotalPages) {
    $bkPage = $bkTotalPages;
}
$pagedBookings = array_slice($bookings, ($bkPage - 1) * $bkPerPage, $bkPerPage);
$scopeBaseQuery = array_filter([
    'booking_code' => $filters['booking_code'],
    'stay_date'    => $filters['stay_date'],
    'status'       => $filters['status'],
], static fn($v) => $v !== '' && $v !== 0);
$scopeSwitcherTabs = [
    'operational'     => ['label' => 'Vận hành hiện tại', 'count' => (int)($scopeCounts['operational'] ?? 0)],
    'historical_demo' => ['label' => 'Lịch sử mẫu',       'count' => (int)($scopeCounts['historical_demo'] ?? 0)],
    'all'             => ['label' => 'Toàn bộ dữ liệu',   'count' => (int)($scopeCounts['all'] ?? 0)],
];
if (!isset($scopeSwitcherTabs[$dataScope])) {
    $scopeSwitcherTabs[$dataScope] = [
        'label' => (string)($scopeMeta['label'] ?? $dataScope),
        'count' => (int)($scopeCounts[$dataScope] ?? count($bookings)),
    ];
}
$hotelDropdownOptions = array_values(array_filter($manageableHotels, static function (array $h) use ($dataScope, $rawHotelId): bool {
    $hid = (int)($h['Ma_Khach_San'] ?? 0);
    if ($hid === $rawHotelId && $rawHotelId > 0) {
        return true;
    }
    $isHidden = ((int)($h['An_Danh_Muc_Chinh'] ?? 0) === 1);
    $st = (string)($h['Trang_Thai'] ?? '');
    if ($dataScope === 'operational') {
        return !$isHidden && $st === 'active';
    }
    if ($dataScope === 'historical_demo') {
        return $isHidden && $st === 'active';
    }
    return true;
}));
$curViewQuerySuffix = '&data_scope=' . urlencode($dataScope) . ($rawHotelId > 0 ? ('&hotel_id=' . $rawHotelId) : '');
?>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-calendar-check"></i> QUẢN LÝ ĐẶT PHÒNG · <?= e(mb_strtoupper((string)($scopeMeta['label'] ?? 'VẬN HÀNH HIỆN TẠI'), 'UTF-8')) ?></span>
            <h1>Quản lý Đơn đặt phòng Toàn hệ thống</h1>
            <p>
                Theo dõi, tra cứu chi tiết, xác nhận mã đặt phòng khách sạn, nhận/trả phòng, xử lý quá hạn giữ chỗ và kiểm soát toàn bộ vòng đời đơn đặt phòng.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a href="#admRescheduleQueue" class="ha-btn <?= !empty($pendingDateChangeRequests) ? 'ha-btn--soft-amber' : 'ha-btn--outline' ?> ha-btn--sm">
                <i class="fa-solid fa-calendar-days"></i> Yêu cầu đổi ngày (<?= count($pendingDateChangeRequests) ?>)
            </a>
            <a href="#controlled-hold-panel" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-shield-halved"></i> Quét &amp; giải phóng giữ chỗ quá hạn (có xem trước)
                <span class="ha-badge <?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'ha-badge--red' : 'ha-badge--amber' ?>" style="margin-left:4px">
                    <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đủ ĐK · <?= (int)($holdPreview['protected_skipped_count'] ?? 0) ?> bảo vệ
                </span>
            </a>
            <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                <i class="fa-solid fa-headset"></i> Hỗ trợ hủy / đổi đơn
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><div><?= e($actionSuccess) ?></div></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><div><?= e($actionError) ?></div></div><?php endif; ?>
    <?php endif; ?>

    <!-- [BC163] Bộ chuyển phạm vi dữ liệu: Vận hành hiện tại (mặc định) / Lịch sử mẫu / Toàn bộ dữ liệu -->
    <section class="ha-card ha-card--tight" aria-label="Phạm vi dữ liệu đơn đặt phòng">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12.4px;font-weight:800;color:#334155"><i class="fa-solid fa-layer-group" style="color:#2563eb;margin-right:4px"></i>Phạm vi dữ liệu:</span>
                <div class="ha-pill-tabs">
                    <?php foreach ($scopeSwitcherTabs as $sk => $sm):
                        $tabQs = http_build_query(array_merge($scopeBaseQuery, ['data_scope' => $sk]));
                    ?>
                    <a href="<?= BASE_URL ?>admin/dat-phong/?<?= e($tabQs) ?>" class="ha-pill-tab <?= $dataScope === $sk ? 'is-active' : '' ?>">
                        <?= e($sm['label']) ?> (<?= $fmtNum($sm['count']) ?>)
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="font-size:12px;color:#475569;max-width:520px">
                <?= e((string)($scopeMeta['description'] ?? 'Mặc định hiển thị đơn vận hành hiện tại, tách riêng kho lịch sử mẫu.')) ?>
            </div>
        </div>
    </section>

    <section class="adm-stat-strip-4">
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Đơn đang hiển thị</span><i class="fa-solid fa-calendar-check" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($bkKpi['total']) ?></div>
            <div class="ha-kpi-accent-sub">Theo bộ lọc hiện tại</div>
        </div>
        <div class="adm-stat-card <?= (int)$bkKpi['pending'] > 0 ? 'ha-kpi-accent--orange' : '' ?>">
            <div class="ha-kpi-accent-top"><span>Chờ xác nhận</span><i class="fa-solid fa-hourglass-half" style="color:<?= (int)$bkKpi['pending'] > 0 ? '#d97706' : '#64748b' ?>"></i></div>
            <div class="ha-kpi-accent-val"<?= (int)$bkKpi['pending'] > 0 ? ' style="color:#b45309"' : '' ?>><?= $fmtNum($bkKpi['pending']) ?></div>
            <div class="ha-kpi-accent-sub">Cần nhập mã XN hoặc xử lý quá hạn</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Đã xác nhận / Lưu trú</span><i class="fa-solid fa-bed" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($bkKpi['confirmed'] + $bkKpi['inhouse_done']) ?></div>
            <div class="ha-kpi-accent-sub"><?= $bkKpi['confirmed'] ?> đã XN · <?= $bkKpi['inhouse_done'] ?> lưu trú/hoàn tất</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-kpi-accent-top"><span>Đã hủy / Không đến</span><i class="fa-solid fa-ban" style="color:#64748b"></i></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($bkKpi['cancelled']) ?></div>
            <div class="ha-kpi-accent-sub">Đã đóng vòng đời đơn</div>
        </div>
    </section>

    <?php if (!empty($bookingAlertsSummary['alerts']) && function_exists('admRenderAlertStack')): ?>
        <?= admRenderAlertStack($bookingAlertsSummary['alerts'], [
            'heading'     => 'Cảnh báo vòng đời đơn đặt phòng',
            'max_visible' => 3,
        ]) ?>
    <?php endif; ?>

    <?php if (!empty($pendingExtensions)): ?>
    <section class="ha-card ha-card--tight" id="admExtensionQueue" style="border:1.5px solid #38bdf8;background:#f0f9ff">
        <div class="ha-card-head" style="margin-bottom:8px">
            <div>
                <h2 class="ha-card-title" style="font-size:15.5px"><i class="fa-solid fa-calendar-plus" style="color:#0284c7;margin-right:6px"></i>Yêu cầu gia hạn lưu trú chờ xử lý (<?= count($pendingExtensions) ?>)</h2>
                <p class="ha-card-sub" style="margin-top:2px">Duyệt yêu cầu sẽ kiểm tra &amp; đồng bộ tồn phòng cho tất cả hạng phòng trong đơn.</p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= count($pendingExtensions) ?> yêu cầu</span>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense" style="background:#fff">
                <thead>
                    <tr>
                        <th>Đơn &amp; Khách hàng</th>
                        <th>Khách sạn &amp; Phòng</th>
                        <th>Đề xuất gia hạn</th>
                        <th style="text-align:right">Dự kiến</th>
                        <th class="adm-col-actions">Xử lý</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingExtensions as $pExt):
                        $extReqId = (int)$pExt['Ma_Yeu_Cau'];
                        $extBid   = (int)$pExt['Ma_Dat_Phong'];
                    ?>
                    <tr>
                        <td>
                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= $extBid ?><?= e($curViewQuerySuffix) ?>" style="font-weight:800;color:#1d4ed8;text-decoration:none"><?= e((string)$pExt['Ma_Don_Dat_Phong']) ?></a>
                            <div style="font-size:11.5px;color:#475569"><?= e((string)$pExt['Ten_Nguoi_Lien_He']) ?></div>
                        </td>
                        <td>
                            <strong><?= e((string)$pExt['Ten_Khach_San']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= e((string)($pExt['Room_Summary'] ?: 'Hạng phòng')) ?></div>
                        </td>
                        <td class="adm-nowrap">
                            <?= e($fmtDate((string)$pExt['Ngay_Tra_Cu'])) ?> → <strong><?= e($fmtDate((string)$pExt['Ngay_Tra_Moi'])) ?></strong> (+<?= (int)$pExt['So_Dem_Them'] ?>đ)
                        </td>
                        <td style="text-align:right;font-weight:800;color:#059669"><?= $fmtMoney((float)($pExt['Chi_Phi_Du_Kien'] ?? 0)) ?></td>
                        <td class="adm-col-actions">
                            <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>#admExtensionQueue" style="display:inline-flex;gap:4px">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_extension_request">
                                    <input type="hidden" name="request_id" value="<?= $extReqId ?>">
                                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Duyệt</button>
                                </form>
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= $extBid ?><?= e($curViewQuerySuffix) ?>" class="ha-btn ha-btn--outline ha-btn--sm">Chi tiết</a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <!-- Hàng đợi duyệt yêu cầu đổi ngày lưu trú -->
    <section class="ha-card ha-card--tight" id="admRescheduleQueue" style="border:1px solid <?= !empty($pendingDateChangeRequests) ? '#f59e0b' : '#e2e8f0' ?>;background:<?= !empty($pendingDateChangeRequests) ? '#fffdf5' : '#ffffff' ?>">
        <details <?= !empty($pendingDateChangeRequests) ? 'open' : '' ?>>
            <summary style="cursor:pointer;list-style:none;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <i class="fa-solid fa-calendar-days" style="color:<?= !empty($pendingDateChangeRequests) ? '#d97706' : '#64748b' ?>"></i>
                    <strong style="font-size:14.5px;color:#0f172a">Yêu cầu đổi ngày lưu trú &amp; cấu hình chế độ duyệt</strong>
                    <span class="ha-badge <?= !empty($pendingDateChangeRequests) ? 'ha-badge--amber' : 'ha-badge--slate' ?>">
                        <?= count($pendingDateChangeRequests) ?> chờ duyệt
                    </span>
                </div>
                <span style="font-size:12px;color:#64748b">Nhấn để mở rộng / thu gọn</span>
            </summary>
            <div style="margin-top:12px;padding-top:10px;border-top:1px solid #e2e8f0">
        <div class="ha-card-head" style="margin-bottom:8px">
            <div>
                <p class="ha-card-sub" style="margin-top:0">
                    Duyệt yêu cầu sẽ khóa &amp; dịch chuyển tồn phòng nguyên tử cho tất cả hạng phòng, tính lại giá live từng đêm, đồng bộ công nợ (chỉ thanh toán chênh lệch tăng qua VNPAY, không tự đánh dấu đã thanh toán).
                </p>
            </div>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                <?php if ($policyTargetHotelId > 0): ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>#admRescheduleQueue"
                      style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;background:#f8fafc;padding:5px 8px;border-radius:8px;border:1px solid #e2e8f0">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="update_hotel_reschedule_policy">
                    <label class="sr-only" for="dpPolicyHotel">Khách sạn áp dụng chế độ đổi ngày</label>
                    <select id="dpPolicyHotel" name="policy_hotel_id" class="ha-select" style="width:auto;max-width:170px;padding:4px 8px;font-size:11.5px">
                        <?php foreach ($hotelDropdownOptions as $ph): ?>
                        <option value="<?= (int)$ph['Ma_Khach_San'] ?>" <?= (int)$ph['Ma_Khach_San'] === $policyTargetHotelId ? 'selected' : '' ?>>
                            #<?= (int)$ph['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$ph['Ten_Khach_San'], 0, 22, '...', 'UTF-8')) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <label class="sr-only" for="dpPolicyMode">Chế độ duyệt đổi ngày</label>
                    <select id="dpPolicyMode" name="che_do_doi_ngay" class="ha-select" style="width:auto;padding:4px 8px;font-size:11.5px">
                        <option value="require_approval" <?= (($activeHotelDateChangePolicy['mode'] ?? '') === 'require_approval') ? 'selected' : '' ?>>Cần KS duyệt</option>
                        <option value="instant" <?= (($activeHotelDateChangePolicy['mode'] ?? '') === 'instant') ? 'selected' : '' ?>>Đổi ngày tức thì</option>
                    </select>
                    <label class="sr-only" for="dpPolicySla">Thời hạn xử lý đổi ngày (giờ)</label>
                    <input id="dpPolicySla" type="number" name="han_xu_ly_doi_ngay_gio" min="1" max="168" value="<?= (int)($activeHotelDateChangePolicy['sla_hours'] ?? 24) ?>" class="ha-input" style="width:66px;padding:4px 6px;font-size:11.5px" title="Thời hạn duyệt SLA (giờ)">
                    <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm" style="padding:4px 9px;font-size:11.5px">Lưu chế độ</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if (empty($pendingDateChangeRequests)): ?>
        <div style="font-size:12.5px;color:#64748b;padding:4px 2px">Hiện không có yêu cầu đổi ngày lưu trú nào đang chờ xét duyệt trong phạm vi.</div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense" style="background:#fff">
                <thead>
                    <tr>
                        <th>Yêu cầu &amp; Đơn</th>
                        <th>Khách sạn &amp; Phòng</th>
                        <th>Lịch cũ → Lịch mới</th>
                        <th style="text-align:right">Chênh lệch &amp; Tổng mới</th>
                        <th>Lý do &amp; Hạn SLA</th>
                        <th class="adm-col-actions" style="width:270px">Xử lý</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingDateChangeRequests as $pDc):
                        $dcReqId = (int)$pDc['Ma_Yeu_Cau_Doi_Ngay'];
                        $dcBid   = (int)$pDc['Ma_Dat_Phong'];
                        $dcDiff  = (float)($pDc['Chenh_Lech_Tien'] ?? 0);
                        $dcDue   = (float)($pDc['Con_Thieu_Sau_Doi'] ?? 0);
                        $dcOver  = (float)($pDc['Tra_Du_Sau_Doi'] ?? 0);
                    ?>
                    <tr>
                        <td class="adm-nowrap">
                            <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= $dcBid ?><?= e($curViewQuerySuffix) ?>" style="font-weight:800;color:#0064D2;text-decoration:none">
                                #DN<?= $dcReqId ?> · <?= e((string)$pDc['Ma_Don_Dat_Phong']) ?>
                            </a>
                            <div style="font-size:11.4px;color:#475569"><?= e((string)$pDc['Ten_Nguoi_Lien_He']) ?> · <?= e((string)$pDc['So_Dien_Thoai_Lien_He']) ?></div>
                        </td>
                        <td>
                            <strong><?= e((string)$pDc['Ten_Khach_San']) ?></strong>
                            <div style="font-size:11.5px;color:#475569">
                                <?= e((string)($pDc['Room_Summary'] ?: 'Hạng phòng đã đặt')) ?>
                                <?php if ((int)($pDc['Room_Types_Count'] ?? 1) > 1): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 5px"><?= (int)$pDc['Room_Types_Count'] ?> hạng phòng</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-nowrap" style="font-size:11.8px">
                            <div style="color:#64748b"><?= e($fmtDate((string)$pDc['Ngay_Nhan_Cu'])) ?> → <?= e($fmtDate((string)$pDc['Ngay_Tra_Cu'])) ?> (<?= (int)$pDc['So_Dem_Cu'] ?>đ)</div>
                            <div style="color:#0284c7;font-weight:800"><?= e($fmtDate((string)$pDc['Ngay_Nhan_Moi'])) ?> → <?= e($fmtDate((string)$pDc['Ngay_Tra_Moi'])) ?> (<?= (int)$pDc['So_Dem_Moi'] ?>đ)</div>
                        </td>
                        <td class="adm-money">
                            <div style="font-weight:800;color:<?= $dcDiff > 0.01 ? '#b45309' : ($dcDiff < -0.01 ? '#15803d' : '#475569') ?>">
                                <?= $dcDiff > 0.01 ? '+' : '' ?><?= $fmtMoney($dcDiff) ?>
                            </div>
                            <div style="font-size:11.2px;color:#334155">Mới: <?= $fmtMoney((float)$pDc['Tong_Tien_Moi']) ?></div>
                            <?php if ($dcDue > 0.01): ?>
                            <div style="font-size:10.8px;color:#dc2626">Thiếu VNPAY: <?= $fmtMoney($dcDue) ?></div>
                            <?php elseif ($dcOver > 0.01): ?>
                            <div style="font-size:10.8px;color:#0284c7">Trả dư: <?= $fmtMoney($dcOver) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:11.6px;white-space:normal;max-width:210px">
                            <div><?= e((string)($pDc['Ly_Do_Khach'] ?: '—')) ?></div>
                            <div style="color:#b45309;font-weight:700;margin-top:2px">Hạn: <?= e($fmtDT((string)$pDc['Han_Xu_Ly'])) ?></div>
                        </td>
                        <td class="adm-col-actions">
                            <div style="display:flex;flex-direction:column;gap:5px;align-items:stretch">
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>#admRescheduleQueue"
                                      style="display:flex;gap:4px;align-items:center">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_date_change_request">
                                    <input type="hidden" name="request_id" value="<?= $dcReqId ?>">
                                    <label class="sr-only" for="dcApproveNote_<?= $dcReqId ?>">Ghi chú duyệt đổi ngày #DN<?= $dcReqId ?></label>
                                    <input id="dcApproveNote_<?= $dcReqId ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="flex:1;min-width:105px;padding:4px 7px;font-size:11.5px" placeholder="Ghi chú duyệt...">
                                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"
                                            data-adm-confirm-title="Duyệt yêu cầu đổi ngày #DN<?= $dcReqId ?>"
                                            data-adm-confirm="Xác nhận duyệt đổi ngày #DN<?= $dcReqId ?> cho đơn <?= e((string)$pDc['Ma_Don_Dat_Phong']) ?> sang <?= e($fmtDate((string)$pDc['Ngay_Nhan_Moi'])) ?> → <?= e($fmtDate((string)$pDc['Ngay_Tra_Moi'])) ?>? Hệ thống sẽ dịch chuyển tồn phòng nguyên tử và cập nhật công nợ.">
                                        <i class="fa-solid fa-check"></i> Duyệt
                                    </button>
                                </form>
                                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>#admRescheduleQueue"
                                      style="display:flex;gap:4px;align-items:center">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="reject_date_change_request">
                                    <input type="hidden" name="request_id" value="<?= $dcReqId ?>">
                                    <label class="sr-only" for="dcRejectNote_<?= $dcReqId ?>">Lý do từ chối đổi ngày #DN<?= $dcReqId ?></label>
                                    <input id="dcRejectNote_<?= $dcReqId ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="flex:1;min-width:105px;padding:4px 7px;font-size:11.5px;border-color:#fca5a5" placeholder="Lý do từ chối *">
                                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"
                                            data-adm-confirm-title="Từ chối yêu cầu đổi ngày #DN<?= $dcReqId ?>"
                                            data-adm-confirm="Xác nhận TỪ CHỐI yêu cầu đổi ngày #DN<?= $dcReqId ?>? Lịch và tồn phòng ban đầu sẽ giữ nguyên."
                                            data-adm-confirm-tone="danger">
                                        <i class="fa-solid fa-xmark"></i> Từ chối
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
            </div>
        </details>
    </section>

    <!-- [BC162 / DEF-BC173-SADM-01] Quét & giải phóng giữ chỗ quá hạn có xem trước (Admin Tổng) -->
    <?php
    $dpHoldSchedLatest     = null;
    $dpHoldSchedMinutesAgo = null;
    $dpHoldSchedLastTime   = '';
    $dpHoldSchedActive     = false;
    foreach ((array)$sweepHistory as $_sr) {
        $src = strtolower(trim((string)($_sr['Nguon_Kich_Hoat'] ?? '')));
        if ($dpHoldSchedLatest === null) {
            $dpHoldSchedLatest = $_sr;
        }
        if (str_contains($src, 'scheduler') || str_contains($src, 'cron') || str_contains($src, 'auto') || str_contains($src, 'task')) {
            $dpHoldSchedLatest = $_sr;
            break;
        }
    }
    if (is_array($dpHoldSchedLatest)) {
        $dpHoldSchedLastTime = (string)($dpHoldSchedLatest['Thoi_Gian_Ket_Thuc'] ?: ($dpHoldSchedLatest['Thoi_Gian_Bat_Dau'] ?? ''));
        if ($dpHoldSchedLastTime !== '') {
            $tsDpHold = strtotime($dpHoldSchedLastTime);
            if ($tsDpHold !== false) {
                $dpHoldSchedMinutesAgo = max(0, (int)floor((time() - $tsDpHold) / 60));
                if ($dpHoldSchedMinutesAgo <= 20) {
                    $dpHoldSchedActive = true;
                }
            }
        }
    }
    ?>
    <section id="controlled-hold-panel" class="ha-card ha-card--tight" style="border-color:<?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? '#fca5a5' : '#e2e8f0' ?>;background:#ffffff">
        <details <?= ($expandHoldPreview || (int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'open' : '' ?>>
            <summary style="cursor:pointer;list-style:none;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <i class="fa-solid fa-clock-rotate-left" style="color:#0064D2"></i>
                    <strong style="font-size:14.5px;color:#0f172a">Quét &amp; giải phóng giữ chỗ quá hạn (có xem trước)</strong>
                    <span class="ha-badge <?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'ha-badge--red' : 'ha-badge--slate' ?>">
                        Đủ ĐK: <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn
                    </span>
                    <span class="ha-badge ha-badge--amber" title="Danh sách bảo vệ: #<?= e(implode(', #', (array)($holdPreview['protected_booking_ids'] ?? []))) ?>">
                        <i class="fa-solid fa-shield-halved"></i> Bảo vệ: <?= (int)($holdPreview['protected_skipped_count'] ?? 0) ?>
                    </span>
                </div>
                <span style="font-size:12px;color:#64748b">Nhấn để mở rộng / thu gọn</span>
            </summary>
            <div style="margin-top:12px;padding-top:10px;border-top:1px solid #e2e8f0">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <p class="ha-card-sub" style="margin-top:0">
                    Chỉ Quản trị viên Tổng được giải phóng hàng loạt (tối đa <?= (int)($holdPreview['max_limit'] ?? 50) ?> đơn/lượt, có khóa chống chạy trùng). Đơn đã cọc/thanh toán và danh sách đơn bảo vệ được khóa an toàn;
                    <?php if ($dpHoldSchedActive): ?>
                        lịch quét tự động của hệ thống hiện
                        <strong style="color:#15803d" title="Lượt chạy gần nhất #<?= (int)($dpHoldSchedLatest['Ma_Lan_Chay'] ?? 0) ?> lúc <?= e($fmtDT($dpHoldSchedLastTime)) ?>">đang hoạt động tự động mỗi 5 phút</strong>
                        (lượt gần nhất #<?= (int)($dpHoldSchedLatest['Ma_Lan_Chay'] ?? 0) ?> cách đây <?= number_format((int)$dpHoldSchedMinutesAgo) ?> phút).
                    <?php elseif ($dpHoldSchedMinutesAgo !== null): ?>
                        lịch quét tự động của hệ thống hiện
                        <strong style="color:#b45309">chưa ghi nhận lượt chạy mới trong <?= number_format((int)$dpHoldSchedMinutesAgo) ?> phút qua</strong>
                        (gần nhất lúc <?= e($fmtDT($dpHoldSchedLastTime)) ?> — kiểm tra chi tiết tại <a href="<?= BASE_URL ?>admin/he-thong/" style="color:#0064D2">Quản trị hệ thống</a>).
                    <?php else: ?>
                        lịch quét tự động của hệ thống hiện
                        <strong style="color:#b45309">chưa có bản ghi lượt chạy tự động</strong>.
                    <?php endif; ?>
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge ha-badge--blue">
                    <i class="fa-solid fa-lock"></i> Đã cọc/TT bảo vệ tuyệt đối: <?= (int)($holdPreview['paid_protected_count'] ?? 0) ?> đơn
                </span>
            </div>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:10px">
            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>&preview_holds=1#controlled-hold-panel" style="display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="controlled_hold_release">
                <input type="hidden" name="hold_mode" value="preview">
                <input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>">
                <label class="ha-label" for="dpHoldLimit" style="margin:0">Giới hạn lượt:</label>
                <select id="dpHoldLimit" name="hold_limit" class="ha-select" style="width:auto;padding:5px 10px">
                    <?php foreach ([10, 25, 50] as $limOpt): ?>
                    <option value="<?= $limOpt ?>" <?= $holdPreviewLimit === $limOpt ? 'selected' : '' ?>><?= $limOpt ?> đơn</option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-magnifying-glass"></i> Xem trước ngay (0 ghi dữ liệu)
                </button>
            </form>

            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?><?= $rawHotelId > 0 ? ('&hotel_id=' . (int)$rawHotelId) : '' ?>#controlled-hold-panel"
                  style="display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center"
                  data-adm-confirm="Thực thi giải phóng <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn giữ chỗ quá hạn đủ điều kiện (KHÔNG đụng đơn bảo vệ hoặc đơn đã cọc/thanh toán)?"
                  data-adm-confirm-title="Giải phóng giữ chỗ quá hạn có kiểm soát"
                  data-adm-confirm-tone="danger">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="controlled_hold_release">
                <input type="hidden" name="hold_mode" value="execute">
                <input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>">
                <input type="hidden" name="hold_limit" value="<?= (int)$holdPreviewLimit ?>">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm" <?= ((int)($holdPreview['eligible_count'] ?? 0) === 0) ? 'disabled style="opacity:.6;cursor:not-allowed"' : '' ?>>
                    <i class="fa-solid fa-broom"></i> Giải phóng <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn đủ điều kiện
                </button>
            </form>
        </div>

        <details <?= $expandHoldPreview ? 'open' : '' ?>>
            <summary style="cursor:pointer;font-size:12.6px;font-weight:700;color:#1e3a8a">
                Chi tiết đối chiếu xem trước (<?= (int)($holdPreview['scanned_total'] ?? 0) ?> đơn hết hạn giữ chỗ được kiểm tra lúc <?= e($fmtDT((string)($holdPreview['reference_now'] ?? ''))) ?>)
            </summary>
            <?php
            $previewRowsAll = array_merge(
                (array)($holdPreview['eligible_items'] ?? []),
                (array)($holdPreview['protected_items'] ?? []),
                (array)($holdPreview['paid_blocked_items'] ?? []),
                (array)($holdPreview['confirmed_blocked_items'] ?? [])
            );
            ?>
            <?php if (empty($previewRowsAll)): ?>
                <div style="font-size:12.4px;color:#475569;padding:10px 4px">Hiện không có đơn chờ xác nhận nào quá hạn giữ chỗ trong phạm vi đang chọn.</div>
            <?php else: ?>
            <div class="ha-table-wrap" style="margin-top:8px">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th style="width:140px">Đơn đặt phòng</th>
                            <th>Khách sạn &amp; Lưu trú</th>
                            <th style="width:130px">Hạn giữ chỗ</th>
                            <th style="width:130px">Thanh toán</th>
                            <th style="width:170px">Quyết định bảo vệ</th>
                            <th>Lý do chi tiết</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previewRowsAll as $piRow):
                            $dec = (string)($piRow['decision'] ?? '');
                            $decBadge = match ($dec) {
                                'eligible'                  => '<span class="ha-badge ha-badge--red"><i class="fa-solid fa-unlock"></i> Đủ ĐK giải phóng</span>',
                                'protected_locked'          => '<span class="ha-badge ha-badge--amber"><i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ (Khóa)</span>',
                                'blocked_paid_or_deposited' => '<span class="ha-badge ha-badge--green"><i class="fa-solid fa-lock"></i> Đã cọc/TT (Bảo vệ)</span>',
                                default                     => '<span class="ha-badge ha-badge--blue"><i class="fa-solid fa-lock"></i> Đã xác nhận</span>',
                            };
                        ?>
                        <tr>
                            <td>
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$piRow['booking_id'] ?>" style="font-weight:800;color:#1d4ed8;text-decoration:none">
                                    #<?= (int)$piRow['booking_id'] ?> · <?= e((string)$piRow['booking_code']) ?>
                                </a>
                            </td>
                            <td>
                                <strong><?= e((string)$piRow['hotel_name']) ?></strong>
                                <div style="font-size:11.6px;color:#475569">
                                    <?= e((string)$piRow['room_summary']) ?> · <?= e($fmtDate((string)$piRow['checkin'])) ?> → <?= e($fmtDate((string)$piRow['checkout'])) ?>
                                </div>
                            </td>
                            <td class="adm-nowrap"><?= e($fmtDT((string)$piRow['hold_expires_at'])) ?></td>
                            <td class="adm-nowrap">
                                <strong><?= $fmtMoney((float)$piRow['total_amount']) ?></strong>
                                <div style="font-size:11.4px;color:#15803d">Đã thu: <?= $fmtMoney((float)$piRow['confirmed_paid']) ?></div>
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
                                        $impParts[] = 'Ngày ' . $fmtDate((string)$sp0['ngay_luu_tru']) . ': ' . (int)$sp0['before_con_trong'] . '→' . (int)$sp0['projected_after_con_trong'] . ' trống';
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
            </div>
        </details>
    </section>

    <?php if (empty($manageableHotels)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Chưa có khách sạn trong phạm vi quản lý', 'Tài khoản hiện chưa có cơ sở lưu trú nào thuộc quyền quản lý.', 'fa-calendar-xmark')
            : '<div class="ha-empty"><p>Chưa có khách sạn thuộc quyền quản lý.</p></div>' ?>
    </section>
    <?php else: ?>

    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/dat-phong/" class="adm-filter-bar adm-filter-bar--5">
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="dpHotel">Khách sạn</label>
                <select id="dpHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả trong phạm vi (<?= count($hotelDropdownOptions) ?>)</option>
                    <?php foreach ($hotelDropdownOptions as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filters['hotel_id'] ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$h['Ten_Khach_San'], 0, 38, '...', 'UTF-8')) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dpCode">Mã đơn / Tên khách</label>
                <input id="dpCode" type="text" name="booking_code" placeholder="VD: BK2026..." value="<?= e($filters['booking_code']) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dpStayDate">Ngày lưu trú</label>
                <input id="dpStayDate" type="date" name="stay_date" value="<?= e($filters['stay_date']) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dpStatus">Trạng thái đơn</label>
                <select id="dpStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach (['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'da_huy'] as $stCode):
                        $stMeta = getPartnerBookingStatusMeta($stCode);
                    ?>
                    <option value="<?= e($stCode) ?>" <?= $filters['status'] === $stCode ? 'selected' : '' ?>><?= e($stMeta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft ha-btn--sm">Đặt lại</a>
            </div>
        </form>
    </section>

    <?php if ($detailData):
        $dp       = $detailData['booking'];
        $payInfo  = $detailData['pay_info'];
        $nextOpts = $transitions[(string)$dp['Trang_Thai_Dat_Phong']] ?? [];
    ?>
    <section class="ha-card" style="border:1.5px solid #93c5fd">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-file-invoice"></i> CHI TIẾT ĐƠN ĐẶT PHÒNG</span>
                <h2 class="ha-card-title">Đơn <?= e($dp['Ma_Don_Dat_Phong']) ?> (#<?= (int)$dp['Ma_Dat_Phong'] ?>)</h2>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <?php if (!empty($detailData['lifecycle']['is_protected_booking'])): ?>
                <span class="ha-badge ha-badge--amber" title="<?= e((string)($detailData['lifecycle']['protected_hold_note'] ?? '')) ?>">
                    <i class="fa-solid fa-shield-halved"></i> Đơn bảo vệ
                </span>
                <?php endif; ?>
                <?= function_exists('admRenderStatusBadge')
                    ? admRenderStatusBadge('booking', (string)$dp['Trang_Thai_Dat_Phong'])
                    : '<span class="ha-badge ha-badge--blue">' . e((string)$dp['Trang_Thai_Dat_Phong']) . '</span>' ?>
                <a href="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft ha-btn--sm">Đóng chi tiết</a>
            </div>
        </div>

        <div class="ha-grid-3" style="margin-bottom:14px">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thông tin khách hàng</div>
                <div class="ha-field-val" style="font-weight:700"><?= e($dp['Ten_Nguoi_Lien_He']) ?></div>
                <div style="font-size:12.4px;color:#475569;margin-top:4px">
                    SĐT: <?= e($dp['So_Dien_Thoai_Lien_He']) ?><br>
                    Email: <?= e((string)($dp['Email_Lien_He'] ?? '—')) ?>
                </div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Lưu trú &amp; Phòng</div>
                <div style="display:flex;align-items:center;gap:8px;margin:4px 0">
                    <?= renderAdminHotelThumbHtml($bkCoverMap[(int)($dp['Ma_Khach_San'] ?? 0)] ?? null, (string)$dp['Ten_Khach_San'], 48, 34) ?>
                    <strong><?= e($dp['Ten_Khach_San']) ?></strong>
                </div>
                <div style="font-size:12.4px;color:#334155;line-height:1.55">
                    <?php
                    $detRoomsList = !empty($detailData['rooms']) ? $detailData['rooms'] : ($dpRoomsMap[(int)$dp['Ma_Dat_Phong']] ?? []);
                    $detTotalRoomsCnt = 0;
                    foreach ($detRoomsList as $rm):
                        $rmQty = max(1, (int)($rm['So_Luong_Phong'] ?? 1));
                        $detTotalRoomsCnt += $rmQty;
                        $rmBedStr = $dpFormatRoomBedSummary($rm);
                    ?>
                    <div style="display:flex;justify-content:space-between;gap:8px;padding:3px 0;border-bottom:1px dashed #e2e8f0">
                        <div>
                            <span>• <strong><?= e($rm['Ten_Loai_Phong']) ?></strong> × <?= $rmQty ?> phòng
                                <?php if (isset($rm['So_Nguoi_Lon'])): ?>
                                    <span style="color:#64748b;font-size:11.3px">(<?= (int)$rm['So_Nguoi_Lon'] ?> NL<?= (int)($rm['So_Tre_Em'] ?? 0) > 0 ? (', ' . (int)$rm['So_Tre_Em'] . ' TE') : '' ?>)</span>
                                <?php endif; ?>
                            </span>
                            <?php if ($rmBedStr !== ''): ?>
                                <div style="font-size:11.2px;color:#0369a1;margin-left:10px">
                                    <i class="fa-solid fa-bed" style="font-size:10px"></i> Giường/phòng: <?= e($rmBedStr) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if (isset($rm['Thanh_Tien'])): ?>
                        <strong style="white-space:nowrap"><?= $fmtMoney((float)$rm['Thanh_Tien']) ?></strong>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <?php if (count($detRoomsList) > 1): ?>
                    <div style="margin:4px 0"><span class="ha-badge ha-badge--blue" style="font-size:10.5px"><i class="fa-solid fa-layer-group"></i> Đơn đa hạng phòng: <?= count($detRoomsList) ?> loại · <?= $detTotalRoomsCnt ?> phòng</span></div>
                    <?php endif; ?>
                    <?php if (!empty($detailAssignedRooms)): ?>
                    <div style="margin:5px 0;display:flex;flex-wrap:wrap;gap:4px;align-items:center">
                        <span style="font-size:11.5px;color:#475569">Phòng vật lý:</span>
                        <?php foreach ($detailAssignedRooms as $ar): ?>
                        <span class="ha-badge <?= ($ar['Trang_Thai'] ?? '') === 'dang_o' ? 'ha-badge--green' : 'ha-badge--slate' ?>" style="font-size:10.5px">
                            <i class="fa-solid fa-door-closed"></i> P.<?= e((string)$ar['So_Phong']) ?><?= !empty($ar['Tang']) ? (' (T.' . e((string)$ar['Tang']) . ')') : '' ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    Thời gian: <strong><?= e($fmtDate((string)$dp['Ngay_Nhan_Phong'])) ?> → <?= e($fmtDate((string)$dp['Ngay_Tra_Phong'])) ?></strong> (<?= (int)$dp['So_Dem'] ?> đêm)<br>
                    Mã xác nhận KS:
                    <?php if (!empty($dp['Ma_Xac_Nhan_Khach_San'])): ?>
                        <span class="ha-badge ha-badge--blue"><?= e($dp['Ma_Xac_Nhan_Khach_San']) ?></span>
                    <?php else: ?>
                        <span style="color:#d97706;font-weight:700">Chưa có mã xác nhận</span>
                    <?php endif; ?>
                    <?php if (!empty($dp['Ghi_Chu_Xac_Nhan_Khach_San'])): ?>
                    <br>Ghi chú xử lý: <strong><?= e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) : (string)$dp['Ghi_Chu_Xac_Nhan_Khach_San']) ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($dp['Thoi_Han_Giu_Cho'])): ?>
                    <br>Hạn giữ chỗ: <strong><?= e($fmtDT((string)$dp['Thoi_Han_Giu_Cho'])) ?></strong>
                    <?php if (!empty($dp['Da_Giai_Phong_Giu_Cho'])): ?>
                        <span class="ha-badge ha-badge--red">Đã giải phóng quá hạn</span>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php
                $dpTongTien  = round((float)($payInfo['tong_phai_thanh_toan'] ?? ($dp['Tong_Tien'] ?? 0)), 2);
                $dpTamTinh   = round((float)($dp['Tam_Tinh'] ?? 0), 2);
                $dpSvcTotal  = 0.0;
                foreach ((array)($detailData['services'] ?? []) as $_svItem) {
                    $dpSvcTotal += (float)($_svItem['Thanh_Tien'] ?? 0);
                }
                $dpSvcTotal  = round($dpSvcTotal, 2);
                $dpDiscount  = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);
                $dpStoredTax = isset($dp['Thue_Phi']) ? round(max(0.0, (float)$dp['Thue_Phi']), 2) : 0.0;
                $dpResidTax  = ($dpTamTinh > 0.01)
                    ? round($dpTongTien - ($dpTamTinh + $dpSvcTotal - $dpDiscount), 2)
                    : $dpStoredTax;
                $dpTaxShow   = ($dpStoredTax > 0.01 && abs($dpStoredTax - $dpResidTax) <= 1.0)
                    ? $dpStoredTax
                    : max(0.0, $dpResidTax);
            ?>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Thanh toán (Chỉ đọc)</div>
                <div style="font-size:12.6px;color:#334155;line-height:1.6">
                    <div style="margin-bottom:6px">
                        Trạng thái: <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)($payInfo['status'] ?? '')) : e((string)$payInfo['label']) ?>
                    </div>
                    <div style="border-top:1px dashed #cbd5e1;padding-top:6px;margin-bottom:6px;display:flex;flex-direction:column;gap:2px;font-size:12.2px">
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Tiền phòng (Tạm tính):</span>
                            <strong><?= $fmtMoney($dpTamTinh) ?></strong>
                        </div>
                        <?php if ($dpSvcTotal > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Dịch vụ đi kèm:</span>
                            <strong><?= $fmtMoney($dpSvcTotal) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php
                            $dpDiscCode    = trim((string)($dp['Ma_Code_Giam_Gia'] ?? ''));
                            $dpRedeemedPts = (int)($detailLoyalty['redeemed_pts'] ?? 0);
                            $dpEarnedPts   = (int)($detailLoyalty['earned_pts'] ?? 0);
                            $dpDiscParts   = [];
                            if ($dpDiscCode !== '') {
                                $dpDiscParts[] = $dpDiscCode;
                            } elseif ($dpRedeemedPts > 0) {
                                $dpDiscParts[] = 'DIEM_THUONG';
                            }
                            if ($dpRedeemedPts > 0) {
                                $dpDiscParts[] = '-' . number_format($dpRedeemedPts, 0, ',', '.') . ' điểm';
                            }
                        ?>
                        <?php if ($dpDiscount > 0.01 || $dpRedeemedPts > 0): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#15803d">Giảm giá<?= !empty($dpDiscParts) ? (' (' . e(implode(' · ', $dpDiscParts)) . ')') : '' ?>:</span>
                            <strong style="color:#15803d">-<?= $fmtMoney($dpDiscount) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php if ($dpEarnedPts > 0): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#0284c7">Điểm thưởng tích lũy:</span>
                            <strong style="color:#0284c7">+<?= number_format($dpEarnedPts, 0, ',', '.') ?> điểm</strong>
                        </div>
                        <?php endif; ?>
                        <?php if ($dpTaxShow > 0.01): ?>
                        <div style="display:flex;justify-content:space-between;gap:8px">
                            <span style="color:#64748b">Thuế VAT &amp; phí:</span>
                            <strong><?= $fmtMoney($dpTaxShow) ?></strong>
                        </div>
                        <?php endif; ?>
                        <div style="display:flex;justify-content:space-between;gap:8px;border-top:1px solid #e2e8f0;margin-top:3px;padding-top:4px;font-size:12.8px">
                            <span style="font-weight:700;color:#0f172a">Tổng thanh toán:</span>
                            <strong style="color:#0f172a"><?= $fmtMoney($dpTongTien) ?></strong>
                        </div>
                    </div>
                    <?php if (($payInfo['so_tien_can_coc'] ?? 0) > 0 && ($payInfo['chinh_sach_coc'] ?? '') !== 'no_deposit'): ?>
                    Mức cọc: <strong style="color:#1d4ed8"><?= $fmtMoney($payInfo['so_tien_can_coc']) ?></strong><br>
                    <?php endif; ?>
                    Đã thu: <strong style="color:#15803d"><?= $fmtMoney($payInfo['da_thanh_toan']) ?></strong> ·
                    <?php if (($payInfo['tra_du'] ?? 0) > 0): ?>
                    Trả dư: <strong style="color:#0284c7"><?= $fmtMoney($payInfo['tra_du']) ?></strong>
                    <?php else: ?>
                    Còn lại: <strong style="color:#ea580c"><?= $fmtMoney($payInfo['con_lai']) ?></strong>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($detailData['services'])): ?>
        <div style="margin-bottom:14px;font-size:12.8px">
            <strong>Dịch vụ đi kèm:</strong>
            <?php foreach ($detailData['services'] as $sv): ?>
            <span class="ha-badge ha-badge--slate" style="margin:4px 4px 0 0">
                <?= e($sv['Ten_Dich_Vu']) ?> × <?= (int)$sv['So_Luong'] ?> (<?= (float)$sv['Thanh_Tien'] == 0.0 ? 'Miễn phí' : $fmtMoney((float)$sv['Thanh_Tien']) ?>)
            </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailGuests)): ?>
        <div style="margin-bottom:14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
            <div style="font-size:12.4px;font-weight:800;color:#0f172a;margin-bottom:6px">
                <i class="fa-solid fa-users" style="color:#0284c7;margin-right:5px"></i>Danh sách khách lưu trú (KHACH_O · <?= count($detailGuests) ?> khách)
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px">
                <?php foreach ($detailGuests as $gItem): ?>
                <span class="ha-badge ha-badge--slate" style="font-size:11.3px;padding:4px 8px">
                    <i class="fa-regular fa-id-card"></i>
                    <?= e((string)$gItem['Ho_Ten']) ?>
                    <?= !empty($gItem['So_Giay_To']) ? (' · GT: ' . e((string)$gItem['So_Giay_To'])) : '' ?>
                    <?= !empty($gItem['Quoc_Tich']) ? (' · ' . e((string)$gItem['Quoc_Tich'])) : '' ?>
                </span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailIncidentals['items'])):
            $admIncTotal  = (float)($detailIncidentals['total'] ?? 0);
            $admIncPaid   = (float)($detailIncidentals['paid_at_desk'] ?? 0);
            $admIncUnpaid = (float)($detailIncidentals['unpaid'] ?? 0);
            $admIncWaived = (float)($detailIncidentals['waived'] ?? 0);
        ?>
        <div style="margin-bottom:14px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                <div style="font-size:12.8px;font-weight:800;color:#92400e">
                    <i class="fa-solid fa-receipt" style="margin-right:5px"></i>Chi phí phát sinh tại khách sạn (<?= count($detailIncidentals['items']) ?> mục · Tách riêng ngoài hoa hồng OTA)
                </div>
                <div style="font-size:12px;color:#78350f">
                    Đã thu tại quầy: <strong style="color:#15803d"><?= $fmtMoney($admIncPaid) ?></strong> ·
                    Chưa thu: <strong style="color:#dc2626"><?= $fmtMoney($admIncUnpaid) ?></strong>
                    <?php if ($admIncWaived > 0): ?> · Miễn phí: <strong><?= $fmtMoney($admIncWaived) ?></strong><?php endif; ?>
                </div>
            </div>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense" style="background:#fff">
                    <thead>
                        <tr><th>Mô tả phụ thu</th><th style="text-align:right">Số tiền</th><th>Trạng thái</th><th>Thời điểm</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($detailIncidentals['items'] as $icRow):
                            $icSt = (string)($icRow['Trang_Thai'] ?? 'chua_thanh_toan');
                            $icBadge = ($icSt === 'da_thanh_toan' || $icSt === 'da_thu_tai_quay')
                                ? '<span class="ha-badge ha-badge--green">Đã thu tại quầy</span>'
                                : ($icSt === 'mien_phi' ? '<span class="ha-badge ha-badge--slate">Miễn phí</span>' : '<span class="ha-badge ha-badge--amber">Chưa thu</span>');
                        ?>
                        <tr>
                            <td><?= e((string)($icRow['Mo_Ta'] ?? 'Phụ thu lưu trú')) ?></td>
                            <td style="text-align:right;font-weight:700"><?= $fmtMoney((float)($icRow['So_Tien'] ?? 0)) ?></td>
                            <td><?= $icBadge ?></td>
                            <td class="adm-nowrap"><?= e($fmtDT((string)($icRow['Ngay_Tao'] ?? ''))) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="margin-top:8px;padding-top:6px;border-top:1px dashed #fcd34d;display:flex;justify-content:space-between;font-size:12.6px;font-weight:800;color:#0f172a">
                <span>Tổng thanh toán bao gồm phụ thu tại quầy (Đơn OTA + Phụ thu):</span>
                <span><?= $fmtMoney($dpTongTien + $admIncTotal) ?></span>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailExtensions)): ?>
        <div style="margin-bottom:14px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;padding:12px">
            <div style="font-size:12.8px;font-weight:800;color:#0369a1;margin-bottom:8px">
                <i class="fa-solid fa-calendar-plus" style="margin-right:5px"></i>Yêu cầu gia hạn lưu trú của đơn (<?= count($detailExtensions) ?>)
            </div>
            <?php foreach ($detailExtensions as $dExt):
                $dExtSt = (string)($dExt['Trang_Thai'] ?? '');
                $dExtCanAct = in_array($dExtSt, ['cho_duyet', 'da_duyet'], true);
            ?>
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:8px;background:#fff;border:1px solid #e0f2fe;border-radius:8px;margin-bottom:6px;font-size:12.2px">
                <div>
                    <strong>#<?= (int)$dExt['Ma_Yeu_Cau'] ?></strong>:
                    <?= e($fmtDate((string)$dExt['Ngay_Tra_Cu'])) ?> → <strong><?= e($fmtDate((string)$dExt['Ngay_Tra_Moi'])) ?></strong>
                    (+<?= (int)$dExt['So_Dem_Them'] ?> đêm · Dự kiến <?= $fmtMoney((float)$dExt['Chi_Phi_Du_Kien']) ?>)
                    <span class="ha-badge <?= $dExtSt === 'da_hoan_tat' ? 'ha-badge--green' : ($dExtSt === 'tu_choi' ? 'ha-badge--red' : 'ha-badge--amber') ?>" style="margin-left:4px"><?= e($dExtSt) ?></span>
                    <?php if (!empty($dExt['Ghi_Chu'])): ?><div style="font-size:11.4px;color:#475569;margin-top:2px"><?= e((string)$dExt['Ghi_Chu']) ?></div><?php endif; ?>
                </div>
                <?php if ($dExtCanAct): ?>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" style="display:inline-flex;gap:6px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="approve_extension_request">
                        <input type="hidden" name="request_id" value="<?= (int)$dExt['Ma_Yeu_Cau'] ?>">
                        <label class="sr-only" for="extApproveNote_<?= (int)$dExt['Ma_Yeu_Cau'] ?>">Ghi chú duyệt gia hạn</label>
                        <input id="extApproveNote_<?= (int)$dExt['Ma_Yeu_Cau'] ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="width:160px;padding:5px 8px" placeholder="Ghi chú duyệt...">
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Duyệt &amp; áp dụng</button>
                    </form>
                    <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" style="display:inline-flex;gap:6px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="reject_extension_request">
                        <input type="hidden" name="request_id" value="<?= (int)$dExt['Ma_Yeu_Cau'] ?>">
                        <label class="sr-only" for="extRejectNote_<?= (int)$dExt['Ma_Yeu_Cau'] ?>">Lý do từ chối gia hạn</label>
                        <input id="extRejectNote_<?= (int)$dExt['Ma_Yeu_Cau'] ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="width:150px;padding:5px 8px" placeholder="Lý do từ chối *">
                        <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-xmark"></i> Từ chối</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($detailDateChangeRequests)): ?>
        <div style="margin-bottom:14px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px">
            <div style="font-size:12.8px;font-weight:800;color:#b45309;margin-bottom:8px">
                <i class="fa-solid fa-calendar-days" style="margin-right:5px"></i>Yêu cầu đổi ngày lưu trú của đơn (<?= count($detailDateChangeRequests) ?>)
            </div>
            <?php foreach ($detailDateChangeRequests as $dDc):
                $dDcId   = (int)$dDc['Ma_Yeu_Cau_Doi_Ngay'];
                $dDcSt   = (string)($dDc['Trang_Thai'] ?? 'cho_duyet');
                $dDcMeta = function_exists('boGetDateChangeRequestStatusMeta') ? boGetDateChangeRequestStatusMeta($dDcSt) : ['short_label' => $dDcSt, 'badge_class' => 'ha-badge--slate'];
                $dDcDiff = (float)($dDc['Chenh_Lech_Tien'] ?? 0);
            ?>
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:8px;background:#fff;border:1px solid #fde68a;border-radius:8px;margin-bottom:6px;font-size:12.2px">
                <div>
                    <strong>#DN<?= $dDcId ?></strong>:
                    <?= e($fmtDate((string)$dDc['Ngay_Nhan_Cu'])) ?>→<?= e($fmtDate((string)$dDc['Ngay_Tra_Cu'])) ?>
                    ⇒ <strong style="color:#0284c7"><?= e($fmtDate((string)$dDc['Ngay_Nhan_Moi'])) ?>→<?= e($fmtDate((string)$dDc['Ngay_Tra_Moi'])) ?></strong>
                    (Chênh lệch <?= $dDcDiff > 0.01 ? '+' : '' ?><?= $fmtMoney($dDcDiff) ?>)
                    <span class="ha-badge <?= e($dDcMeta['badge_class']) ?>" style="margin-left:4px"><?= e($dDcMeta['short_label']) ?></span>
                    <?php if (!empty($dDc['Ly_Do_Khach'])): ?><div style="font-size:11.4px;color:#475569;margin-top:2px">Khách: <?= e((string)$dDc['Ly_Do_Khach']) ?></div><?php endif; ?>
                    <?php if (!empty($dDc['Ly_Do_Xu_Ly'])): ?><div style="font-size:11.4px;color:#0f172a;margin-top:2px">Xử lý: <?= e((string)$dDc['Ly_Do_Xu_Ly']) ?></div><?php endif; ?>
                </div>
                <?php if ($dDcSt === 'cho_duyet'): ?>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" style="display:inline-flex;gap:5px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="approve_date_change_request">
                        <input type="hidden" name="request_id" value="<?= $dDcId ?>">
                        <label class="sr-only" for="detDcApprove_<?= $dDcId ?>">Ghi chú duyệt đổi ngày</label>
                        <input id="detDcApprove_<?= $dDcId ?>" type="text" name="ghi_chu_xu_ly" class="ha-input" style="width:150px;padding:5px 8px" placeholder="Ghi chú duyệt...">
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> Duyệt đổi ngày</button>
                    </form>
                    <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" style="display:inline-flex;gap:5px;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="reject_date_change_request">
                        <input type="hidden" name="request_id" value="<?= $dDcId ?>">
                        <label class="sr-only" for="detDcReject_<?= $dDcId ?>">Lý do từ chối đổi ngày</label>
                        <input id="detDcReject_<?= $dDcId ?>" type="text" name="ghi_chu_xu_ly" required minlength="4" class="ha-input" style="width:140px;padding:5px 8px" placeholder="Lý do từ chối *">
                        <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-xmark"></i> Từ chối</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($nextOpts)):
            $lc = $detailData['lifecycle'] ?? evaluateBookingLifecycleState($db, $dp, $payInfo);
        ?>
        <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:12px;border-top:1px solid #edf2f7;align-items:center">
            <?php foreach ($nextOpts as $nextCode => $nextLabel):
                $canRunNext = match ($nextCode) {
                    'da_xac_nhan'   => !empty($lc['can_confirm']),
                    'da_nhan_phong' => !empty($lc['can_checkin']),
                    'da_tra_phong'  => !empty($lc['can_checkout']),
                    default         => true,
                };
                $blockWhy = match ($nextCode) {
                    'da_xac_nhan'   => (string)($lc['confirm_block_reason'] ?? ''),
                    'da_nhan_phong' => (string)($lc['checkin_block_reason'] ?? ''),
                    'da_tra_phong'  => (string)($lc['checkout_block_reason'] ?? ''),
                    default         => '',
                };
            ?>
            <?php if ($canRunNext): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="transition_status">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <input type="hidden" name="target_status" value="<?= e($nextCode) ?>">
                <?php if ($nextCode === 'da_xac_nhan'): ?>
                <label class="sr-only" for="dpHotelConfirmCode">Mã xác nhận khách sạn</label>
                <input id="dpHotelConfirmCode" type="text" name="ma_xac_nhan_khach_san" required minlength="4" maxlength="80"
                       placeholder="Nhập Mã xác nhận KS *" value="<?= e((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? '')) ?>"
                       class="ha-input" style="width:220px;padding:7px 10px">
                <label class="sr-only" for="dpHotelConfirmNote">Ghi chú xác nhận</label>
                <input id="dpHotelConfirmNote" type="text" name="ghi_chu_xac_nhan" maxlength="255" placeholder="Ghi chú xác nhận (tùy chọn)"
                       class="ha-input" style="width:200px;padding:7px 10px">
                <?php endif; ?>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-check"></i> <?= e($nextLabel) ?></button>
            </form>
            <?php else: ?>
            <div class="ha-alert ha-alert--warn" style="padding:7px 12px;font-size:12.4px">
                <i class="fa-solid fa-lock"></i>
                <div><strong><?= e($nextLabel) ?> bị khóa:</strong> <?= e($blockWhy) ?></div>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>

            <?php if (!empty($lc['can_release_expired_hold'])): ?>
                <?php if (!empty($lc['is_protected_booking'])): ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center"
                      data-adm-confirm="Đơn #<?= (int)$dp['Ma_Dat_Phong'] ?> thuộc DANH SÁCH ĐƠN BẢO VỆ. Bạn chắc chắn muốn ghi đè khóa bảo vệ để giải phóng giữ chỗ quá hạn cho đơn này?"
                      data-adm-confirm-title="Ghi đè khóa đơn bảo vệ (Admin)"
                      data-adm-confirm-tone="danger">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="release_expired_hold">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <input type="hidden" name="allow_protected_override" value="1">
                    <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-shield-halved"></i> Khóa đơn bảo vệ</span>
                    <label class="sr-only" for="dpOverrideReason">Lý do Admin ghi đè khóa bảo vệ</label>
                    <input id="dpOverrideReason" type="text" name="override_reason" required minlength="8" maxlength="200" placeholder="Lý do Admin ghi đè (>= 8 ký tự)..." class="ha-input" style="width:230px;padding:7px 10px">
                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-unlock-keyhole"></i> Ghi đè &amp; giải phóng</button>
                </form>
                <?php else: ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline"
                      data-adm-confirm="Giải phóng giữ chỗ quá hạn và trả lại tồn phòng cho đơn này?">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="release_expired_hold">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-clock-rotate-left"></i> Giải phóng giữ chỗ quá hạn</button>
                </form>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'cho_xac_nhan'): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center"
                  data-adm-confirm="Xác nhận từ chối đơn này và giải phóng tồn phòng?">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="reject_booking">
                <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                <label class="sr-only" for="dpRejectReason">Lý do từ chối đơn</label>
                <input id="dpRejectReason" type="text" name="ly_do_tu_choi" required minlength="4" maxlength="200" placeholder="Lý do từ chối (tối thiểu 4 ký tự)" class="ha-input" style="width:210px;padding:7px 10px">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm"><i class="fa-solid fa-ban"></i> Từ chối đơn</button>
            </form>
            <?php endif; ?>

            <?php if (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_xac_nhan'): ?>
                <?php if (!empty($lc['can_no_show'])): ?>
                <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$dp['Ma_Dat_Phong'] ?>" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="mark_no_show">
                    <input type="hidden" name="booking_id" value="<?= (int)$dp['Ma_Dat_Phong'] ?>">
                    <label class="sr-only" for="dpNoShowReason">Ghi chú khách không đến</label>
                    <input id="dpNoShowReason" type="text" name="ly_do_no_show" required minlength="4" maxlength="200" placeholder="Ghi chú khách không đến..." class="ha-input" style="width:200px;padding:7px 10px">
                    <button type="submit" class="ha-btn ha-btn--soft-amber ha-btn--sm"><i class="fa-solid fa-user-slash"></i> Đánh dấu không đến</button>
                </form>
                <?php else: ?>
                <span style="font-size:12px;color:#64748b"><i class="fa-regular fa-clock"></i> <?= e((string)($lc['no_show_block_reason'] ?? '')) ?></span>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách Đơn đặt phòng (<?= count($bookings) ?>)</h2>
                <p class="ha-card-sub">Hiển thị mã đơn, khách hàng, khách sạn, lịch lưu trú, trạng thái thanh toán và thao tác vòng đời.</p>
            </div>
        </div>

        <?php if (empty($bookings)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Không có đơn đặt phòng phù hợp', 'Hãy thử đặt lại bộ lọc khách sạn, mã đơn hoặc trạng thái để xem toàn bộ danh sách.', 'fa-calendar-xmark', 'Xem tất cả đơn', BASE_URL . 'admin/dat-phong/')
                : '<div class="ha-empty"><p>Không có đơn đặt phòng phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:155px">Mã đơn</th>
                        <th style="width:155px">Khách hàng</th>
                        <th>Khách sạn &amp; Lưu trú</th>
                        <th style="width:170px;text-align:right">Thanh toán</th>
                        <th style="width:125px">Trạng thái</th>
                        <th class="adm-col-actions" style="width:165px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pagedBookings as $bk):
                        $payInfo  = $bk['_pay_info'];
                        $nextOpts = $transitions[(string)$bk['Trang_Thai_Dat_Phong']] ?? [];
                        $bkLc     = $bk['_lifecycle'] ?? evaluateBookingLifecycleState($db, $bk, $payInfo);
                        $bkCov    = $bkCoverMap[(int)($bk['Ma_Khach_San'] ?? 0)] ?? null;
                    ?>
                    <tr>
                        <td>
                            <div class="adm-nowrap" style="font-weight:800;color:#0f172a"><?= e($bk['Ma_Don_Dat_Phong']) ?></div>
                            <div style="font-size:11.5px;color:#64748b">#<?= (int)$bk['Ma_Dat_Phong'] ?></div>
                            <?php if (!empty($bk['_data_source']['scope_label'])): ?>
                            <div style="margin-top:3px"><span class="ha-badge <?= e((string)($bk['_data_source']['badge_class'] ?? 'ha-badge--slate')) ?>" style="font-size:10px;padding:1.5px 6px"><?= e((string)$bk['_data_source']['scope_label']) ?></span></div>
                            <?php endif; ?>
                            <?php if (!empty($bkLc['is_protected_booking'])): ?>
                            <div style="margin-top:3px"><span class="ha-badge ha-badge--amber" style="font-size:10.5px;padding:2px 6px" title="<?= e((string)($bkLc['protected_hold_note'] ?? '')) ?>"><i class="fa-solid fa-shield-halved"></i> Bảo vệ</span></div>
                            <?php endif; ?>
                            <?php if (!empty($bk['Ma_Xac_Nhan_Khach_San'])): ?>
                            <div style="font-size:11px;color:#0369a1;font-weight:700">KS: <?= e($bk['Ma_Xac_Nhan_Khach_San']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?= e($bk['Ten_Nguoi_Lien_He']) ?></strong>
                            <div style="font-size:11.8px;color:#64748b"><?= e($bk['So_Dien_Thoai_Lien_He']) ?></div>
                        </td>
                        <td>
                            <div style="display:flex;align-items:flex-start;gap:8px;min-width:0">
                                <?php if (!empty($bkCov['has_real_image'])): ?>
                                    <span class="adm-thumb adm-thumb--sm"><img src="<?= e($bkCov['url']) ?>" alt="<?= e((string)$bk['Ten_Khach_San']) ?>"></span>
                                <?php else: ?>
                                    <span class="adm-thumb adm-thumb--sm adm-thumb-empty"><i class="fa-solid fa-hotel"></i></span>
                                <?php endif; ?>
                                <div style="min-width:0">
                                    <strong style="color:#0f172a"><?= e($bk['Ten_Khach_San']) ?></strong>
                                    <?php
                                    $rowRoomLines = $dpRoomsMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                                    if (!empty($rowRoomLines)):
                                        $rowTotalRmQty = 0;
                                        foreach ($rowRoomLines as $_rl) {
                                            $rowTotalRmQty += max(1, (int)($_rl['So_Luong_Phong'] ?? 1));
                                        }
                                    ?>
                                    <div style="font-size:11.6px;color:#475569;margin-top:1px">
                                        <?php foreach ($rowRoomLines as $_rlIdx => $_rl):
                                            $_rlBed = $dpFormatRoomBedSummary($_rl);
                                        ?>
                                            <div>
                                                <?= e((string)$_rl['Ten_Loai_Phong']) ?> ×<?= max(1, (int)($_rl['So_Luong_Phong'] ?? 1)) ?>
                                                <?php if ($_rlBed !== ''): ?>
                                                    <span style="color:#0369a1;font-size:10.8px">· <i class="fa-solid fa-bed" style="font-size:9.5px"></i> <?= e($_rlBed) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (count($rowRoomLines) > 1): ?>
                                            <span class="ha-badge ha-badge--blue" style="font-size:9.8px;padding:1px 5px;margin-top:2px">Đa phòng · <?= $rowTotalRmQty ?>P</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php else: ?>
                                    <div style="font-size:11.6px;color:#64748b"><?= e((string)($bk['Ten_Loai_Phong'] ?? '')) ?> × <?= (int)($bk['So_Luong_Phong'] ?? 1) ?></div>
                                    <?php endif; ?>
                                    <div style="font-size:11.6px;color:#334155;margin-top:2px">
                                        <?= e($fmtDate((string)$bk['Ngay_Nhan_Phong'])) ?> → <?= e($fmtDate((string)$bk['Ngay_Tra_Phong'])) ?> (<?= (int)$bk['So_Dem'] ?> đêm)
                                    </div>
                                    <?php
                                    $rowAssigned = $dpAssignedRoomsMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                                    $rowInc      = $dpIncidentalsMap[(int)$bk['Ma_Dat_Phong']] ?? null;
                                    if (!empty($rowAssigned) || ($rowInc && $rowInc['count'] > 0)):
                                    ?>
                                    <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:3px">
                                        <?php foreach ($rowAssigned as $_ra): ?>
                                        <span class="ha-badge ha-badge--green" style="font-size:10px;padding:1px 6px"><i class="fa-solid fa-door-closed"></i> P.<?= e((string)$_ra['So_Phong']) ?></span>
                                        <?php endforeach; ?>
                                        <?php if ($rowInc && $rowInc['count'] > 0): ?>
                                        <span class="ha-badge ha-badge--amber" style="font-size:10px;padding:1px 6px" title="Phụ thu phát sinh tại khách sạn">
                                            <i class="fa-solid fa-receipt"></i> Phụ thu: <?= $fmtMoney((float)$rowInc['total']) ?>
                                        </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php
                                    $rowSvcs = $dpServicesMap[(int)$bk['Ma_Dat_Phong']] ?? [];
                                    if (!empty($rowSvcs)):
                                    ?>
                                    <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px">
                                        <?php foreach ($rowSvcs as $rsv):
                                            $rsvName = (string)($rsv['Ten_Dich_Vu'] ?? 'Dịch vụ');
                                            $rsvQty  = max(1, (int)($rsv['So_Luong'] ?? 1));
                                            $rsvAmt  = (float)($rsv['Thanh_Tien'] ?? 0);
                                            $rsvLow  = mb_strtolower($rsvName, 'UTF-8');
                                            $rsvLate = ((int)($rsv['Ma_Dich_Vu'] ?? 0) === 96 || str_contains($rsvLow, 'trả phòng muộn') || str_contains($rsvLow, 'late checkout'));
                                        ?>
                                        <span class="ha-badge <?= $rsvLate ? 'ha-badge--amber' : 'ha-badge--blue' ?>" style="font-size:10.3px;padding:1.5px 6px" title="<?= e($rsvName . ' × ' . $rsvQty . ' (' . ($rsvAmt > 0 ? $fmtMoney($rsvAmt) : 'Miễn phí') . ')') ?>">
                                            <i class="fa-solid <?= $rsvLate ? 'fa-clock' : 'fa-concierge-bell' ?>"></i>
                                            <?= e($rsvName) ?> ×<?= $rsvQty ?> (<?= $rsvAmt > 0 ? $fmtMoney($rsvAmt) : 'Miễn phí' ?>)
                                        </span>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td class="adm-money">
                            <strong><?= $fmtMoney($payInfo['tong_phai_thanh_toan']) ?></strong>
                            <div style="font-size:11.4px;color:#15803d">Đã thu: <?= $fmtMoney($payInfo['da_thanh_toan']) ?></div>
                            <div style="margin-top:3px">
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)($payInfo['status'] ?? '')) : e((string)$payInfo['label']) ?>
                            </div>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('booking', (string)$bk['Trang_Thai_Dat_Phong'])
                                : '<span class="ha-badge ha-badge--blue">' . e((string)$bk['Trang_Thai_Dat_Phong']) . '</span>' ?>
                        </td>
                        <td class="adm-col-actions">
                            <?php
                                $rowExtraMenuItems = [];
                                foreach ($nextOpts as $nextCode => $nextLabel) {
                                    if ($nextCode === 'da_xac_nhan') {
                                        if (!empty($bkLc['can_confirm'])) {
                                            $rowExtraMenuItems[] = ['type' => 'link', 'label' => 'Xác nhận đơn', 'icon' => 'fa-check', 'href' => BASE_URL . 'admin/dat-phong/?view_id=' . (int)$bk['Ma_Dat_Phong'] . $curViewQuerySuffix, 'danger' => false];
                                        } elseif (!empty($bkLc['can_release_expired_hold'])) {
                                            if (!empty($bkLc['is_protected_booking'])) {
                                                $rowExtraMenuItems[] = ['type' => 'link', 'label' => 'Xem khóa bảo vệ', 'icon' => 'fa-shield-halved', 'href' => BASE_URL . 'admin/dat-phong/?view_id=' . (int)$bk['Ma_Dat_Phong'] . $curViewQuerySuffix, 'danger' => false];
                                            } else {
                                                $rowExtraMenuItems[] = ['type' => 'release', 'label' => 'Giải phóng giữ chỗ', 'icon' => 'fa-clock-rotate-left', 'danger' => true];
                                            }
                                        }
                                    } elseif (($nextCode === 'da_nhan_phong' && !empty($bkLc['can_checkin'])) || ($nextCode === 'da_tra_phong' && !empty($bkLc['can_checkout']))) {
                                        $rowExtraMenuItems[] = ['type' => 'transition', 'code' => $nextCode, 'label' => $nextLabel, 'icon' => $nextCode === 'da_nhan_phong' ? 'fa-door-open' : 'fa-door-closed', 'danger' => false];
                                    }
                                }
                            ?>
                            <div class="adm-actions-cell">
                                <a href="<?= BASE_URL ?>admin/dat-phong/?view_id=<?= (int)$bk['Ma_Dat_Phong'] ?><?= e($curViewQuerySuffix) ?>" class="ha-btn ha-btn--outline ha-btn--sm">Chi tiết</a>
                                <?php if (!empty($rowExtraMenuItems)): ?>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-haspopup="menu" aria-expanded="false">
                                        Xử lý <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <?php foreach ($rowExtraMenuItems as $_mi): ?>
                                            <?php if ($_mi['type'] === 'link'): ?>
                                            <a href="<?= e($_mi['href']) ?>" class="adm-action-menu-item" role="menuitem">
                                                <i class="fa-solid <?= e($_mi['icon']) ?>"></i> <?= e($_mi['label']) ?>
                                            </a>
                                            <?php elseif ($_mi['type'] === 'release'): ?>
                                            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" style="margin:0" data-adm-confirm="Giải phóng giữ chỗ quá hạn cho đơn này?">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                <input type="hidden" name="action" value="release_expired_hold">
                                                <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                                <button type="submit" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem">
                                                    <i class="fa-solid <?= e($_mi['icon']) ?>"></i> <?= e($_mi['label']) ?>
                                                </button>
                                            </form>
                                            <?php elseif ($_mi['type'] === 'transition'): ?>
                                            <form method="POST" action="<?= BASE_URL ?>admin/dat-phong/?data_scope=<?= urlencode($dataScope) ?>" style="margin:0">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                <input type="hidden" name="action" value="transition_status">
                                                <input type="hidden" name="booking_id" value="<?= (int)$bk['Ma_Dat_Phong'] ?>">
                                                <input type="hidden" name="target_status" value="<?= e($_mi['code']) ?>">
                                                <button type="submit" class="adm-action-menu-item" role="menuitem">
                                                    <i class="fa-solid <?= e($_mi['icon']) ?>"></i> <?= e($_mi['label']) ?>
                                                </button>
                                            </form>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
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
        $bkQueryParams = array_filter($filters, static fn($v) => $v !== '' && $v !== 0);
        if (function_exists('admRenderPagination')) {
            echo admRenderPagination($bkPage, $bkTotalPages, $bkTotalRows, BASE_URL . 'admin/dat-phong/', $bkQueryParams, 'page');
        }
        ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i> Lịch sử Quét &amp; Giải phóng Giữ chỗ Quá hạn</h2>
                <p class="ha-card-sub">Theo dõi các lượt chạy thủ công hoặc định kỳ với cơ chế khóa chống chạy đồng thời.</p>
            </div>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th class="adm-nowrap" style="width:72px;min-width:56px">ID</th>
                        <th style="width:155px">Nguồn kích hoạt</th>
                        <th style="width:140px">Bắt đầu</th>
                        <th style="width:140px">Kết thúc</th>
                        <th style="width:115px">Trạng thái</th>
                        <th style="width:190px">Kết quả quét</th>
                        <th>Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($sweepHistory)): ?>
                    <tr><td colspan="7" style="text-align:center;color:#64748b;padding:16px">Chưa có lượt chạy nào được ghi nhận.</td></tr>
                    <?php else: foreach ($sweepHistory as $run):
                        $trigLbl = function_exists('haGetSweepTriggerLabel') ? haGetSweepTriggerLabel((string)($run['Nguon_Kich_Hoat'] ?? '')) : (string)($run['Nguon_Kich_Hoat'] ?? '');
                        $stBadge = function_exists('haRenderSweepStatusBadge') ? haRenderSweepStatusBadge((string)($run['Trang_Thai'] ?? '')) : e((string)($run['Trang_Thai'] ?? ''));
                    ?>
                    <tr>
                        <td class="adm-nowrap" style="min-width:56px"><strong>#<?= (int)$run['Ma_Lan_Chay'] ?></strong></td>
                        <td><?= e($trigLbl) ?></td>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($run['Thoi_Gian_Bat_Dau'] ?? ''))) ?></td>
                        <td class="adm-nowrap"><?= e($fmtDT((string)($run['Thoi_Gian_Ket_Thuc'] ?? ''))) ?></td>
                        <td><?= $stBadge ?></td>
                        <td class="adm-nowrap"><?= (int)$run['So_Don_Quet'] ?> quét · <strong><?= (int)$run['So_Don_Giai_Phong'] ?></strong> đơn · <?= (int)$run['So_Phong_Giai_Phong'] ?> phòng</td>
                        <td style="white-space:normal;word-break:break-word;color:#475569"><?= e($run['Chi_Tiet_Loi'] ? (function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$run['Chi_Tiet_Loi']) : (string)$run['Chi_Tiet_Loi']) : 'Hoàn tất bình thường') ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
