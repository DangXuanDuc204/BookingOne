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
require_once __DIR__ . '/../../includes/capacity-fit-functions.php';

requireOperatorOrAdmin();

$db        = (new Database())->getConnection();
$actorId   = currentUserId();
$actorRole = currentUserRole();
$csrf      = generateCsrfToken();

// [BC172 Wave 4 / WR-ADM-014 + BC174 WR-POST-006] Defensive check for additive YEU_CAU_GIA_HAN & YEU_CAU_DOI_NGAY tables
$hasExtReqTable = false;
$hasReschedReqTable = false;
try {
    $hasExtReqTable = (bool)$db->query("SHOW TABLES LIKE 'YEU_CAU_GIA_HAN'")->fetchColumn();
} catch (Throwable $tblErr) {
    $hasExtReqTable = false;
}
try {
    $hasReschedReqTable = (bool)$db->query("SHOW TABLES LIKE 'YEU_CAU_DOI_NGAY'")->fetchColumn();
} catch (Throwable $tblErr) {
    $hasReschedReqTable = false;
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
                            if (function_exists('boEmitInAppBookingAlert')) {
                                boEmitInAppBookingAlert(
                                    $db,
                                    (int)($reqRow['Ma_Dat_Phong'] ?? 0),
                                    (int)($reqRow['Ma_Khach_San'] ?? 0),
                                    (int)($reqRow['Ma_Nguoi_Dung'] ?? 0),
                                    'Yêu cầu gia hạn lưu trú bị từ chối',
                                    'Yêu cầu gia hạn #' . $requestId . ' không được chấp thuận. Lý do: ' . mb_substr($lyDo, 0, 260, 'UTF-8'),
                                    'extension_rejected',
                                    $actorRole,
                                    $actorId
                                );
                            }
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
                        if (function_exists('boEmitInAppBookingAlert')) {
                            boEmitInAppBookingAlert(
                                $db,
                                (int)($reqRow['Ma_Dat_Phong'] ?? 0),
                                (int)($reqRow['Ma_Khach_San'] ?? 0),
                                (int)($reqRow['Ma_Nguoi_Dung'] ?? 0),
                                'Yêu cầu gia hạn đang được xử lý',
                                'Yêu cầu gia hạn #' . $requestId . ' đã được chấp thuận sơ bộ và đang chờ áp dụng tồn phòng.',
                                'extension_approved_pending',
                                $actorRole,
                                $actorId
                            );
                        }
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
                // [BC173 WR-ADM-014] Dùng hàm dùng chung boApproveStayExtensionRequest() (đa phòng, khóa sắp xếp chống deadlock, đồng bộ tổng tiền/cọc/hoa hồng + thông báo)
                $extRes = boApproveStayExtensionRequest($db, $requestId, $actorId, $actorRole, $lyDo, null);
                if (!empty($extRes['success'])) {
                    $actionSuccess = (string)($extRes['message'] ?? ('Đã duyệt & hoàn tất yêu cầu gia hạn #' . $requestId . '.'));
                } else {
                    if (!empty($extRes['http_status']) && (int)$extRes['http_status'] >= 400) {
                        http_response_code((int)$extRes['http_status']);
                    }
                    $actionError = (string)($extRes['message'] ?? 'Không thể áp dụng yêu cầu gia hạn lưu trú. Vui lòng thử lại.');
                }
            }
        } elseif (in_array($action, ['approve_date_change_request', 'reject_date_change_request'], true)) {
            $requestId = (int)($_POST['request_id'] ?? 0);
            if (!in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
                http_response_code(403);
                $actionError = 'Bạn không có quyền xét duyệt yêu cầu đổi ngày lưu trú.';
            } elseif (!$hasReschedReqTable) {
                http_response_code(503);
                $actionError = 'Bảng YEU_CAU_DOI_NGAY chưa sẵn sàng trên cơ sở dữ liệu.';
            } elseif ($requestId <= 0) {
                http_response_code(400);
                $actionError = 'Mã yêu cầu đổi ngày không hợp lệ.';
            } elseif ($action === 'reject_date_change_request') {
                $dcRes = boRejectDateChangeRequest($db, $requestId, $actorId, $actorRole, $lyDo, null);
                if (!empty($dcRes['success'])) {
                    $actionSuccess = (string)($dcRes['message'] ?? ('Đã từ chối yêu cầu đổi ngày #' . $requestId . '.'));
                } else {
                    if (!empty($dcRes['http_status']) && (int)$dcRes['http_status'] >= 400) {
                        http_response_code((int)$dcRes['http_status']);
                    }
                    $actionError = (string)($dcRes['message'] ?? 'Không thể từ chối yêu cầu đổi ngày.');
                }
            } else {
                $dcRes = boApproveDateChangeRequest($db, $requestId, $actorId, $actorRole, $lyDo, null);
                if (!empty($dcRes['success'])) {
                    $actionSuccess = (string)($dcRes['message'] ?? ('Đã duyệt yêu cầu đổi ngày #' . $requestId . '.'));
                } else {
                    if (!empty($dcRes['http_status']) && (int)$dcRes['http_status'] >= 400) {
                        http_response_code((int)$dcRes['http_status']);
                    }
                    $actionError = (string)($dcRes['message'] ?? 'Không thể duyệt yêu cầu đổi ngày.');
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
           (SELECT GROUP_CONCAT(CONCAT(lp2.Ten_Loai_Phong, ' ×', dpp2.So_Luong_Phong) ORDER BY dpp2.Ma_Loai_Phong ASC, dpp2.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
            FROM DATPHONG_PHONG dpp2
            JOIN LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = dpp2.Ma_Loai_Phong
            WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
           (SELECT GROUP_CONCAT(CONCAT(lp2.Ten_Loai_Phong, ' ×', dpp2.So_Luong_Phong) ORDER BY dpp2.Ma_Loai_Phong ASC, dpp2.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
            FROM DATPHONG_PHONG dpp2
            JOIN LOAI_PHONG lp2 ON lp2.Ma_Loai_Phong = dpp2.Ma_Loai_Phong
            WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Ten_Loai_Phong,
           (SELECT COALESCE(SUM(dpp2.So_Luong_Phong), 0)
            FROM DATPHONG_PHONG dpp2
            WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
           (SELECT COALESCE(SUM(dpp2.So_Luong_Phong), 0)
            FROM DATPHONG_PHONG dpp2
            WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS So_Luong_Phong,
           (SELECT COUNT(*)
            FROM DATPHONG_PHONG dpp2
            WHERE dpp2.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Types_Count
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = dp.Ma_Khach_San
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

// [BC172 / AI-P1-01 / WR-OPS-006 + BC173 WR-HA-019 + DEF-BC173-OPS-01 + BC176 Section XXII]
// Batch-load DATPHONG_PHONG (with bed configs), DATPHONG_DICHVU, CHI_PHI_PHAT_SINH_LUUTRU, KHACH_O & LICH_SU_DIEM_THUONG
if (!function_exists('boGetRoomTypeBedConfigs') && is_file(__DIR__ . '/../../includes/hotel-management-functions.php')) {
    require_once __DIR__ . '/../../includes/hotel-management-functions.php';
}
$opsRoomsMap       = [];
$opsRoomBedMap     = [];
$opsServicesMap    = [];
$opsIncidentalsMap = [];
$opsGuestsMap      = [];
$opsLoyaltyMap     = [];
if (!empty($pagedBookings)) {
    $opsBids = array_values(array_unique(array_filter(array_map(
        static fn(array $r): int => (int)($r['Ma_Dat_Phong'] ?? 0),
        $pagedBookings
    ))));
    if (!empty($opsBids)) {
        $opsInSql = implode(',', $opsBids);
        try {
            $stOpsRms = $db->query("
                SELECT dpp.Ma_Dat_Phong, dpp.Ma_Loai_Phong, dpp.So_Luong_Phong,
                       dpp.So_Nguoi_Lon, dpp.So_Tre_Em, dpp.Thanh_Tien,
                       lp.Ten_Loai_Phong, lp.Loai_Giuong, lp.Hang_Phong_Chuan
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong IN ({$opsInSql})
                ORDER BY dpp.Ma_Dat_Phong ASC, dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
            ");
            $opsRmTypeIds = [];
            foreach ($stOpsRms->fetchAll(PDO::FETCH_ASSOC) as $rLine) {
                $opsRoomsMap[(int)$rLine['Ma_Dat_Phong']][] = $rLine;
                $opsRmTypeIds[] = (int)$rLine['Ma_Loai_Phong'];
            }
            if (!empty($opsRmTypeIds) && function_exists('boGetRoomTypeBedConfigs')) {
                $opsRoomBedMap = boGetRoomTypeBedConfigs($db, $opsRmTypeIds);
            }
        } catch (Throwable $e) {
            $opsRoomsMap = [];
        }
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
        try {
            $stOpsInc = $db->query("
                SELECT Ma_Dat_Phong,
                       COUNT(*) AS cnt,
                       COALESCE(SUM(CASE WHEN Trang_Thai <> 'mien_phi' THEN So_Tien ELSE 0 END), 0) AS total_charge,
                       COALESCE(SUM(CASE WHEN Trang_Thai = 'chua_thanh_toan' THEN So_Tien ELSE 0 END), 0) AS unpaid_charge
                FROM CHI_PHI_PHAT_SINH_LUUTRU
                WHERE Ma_Dat_Phong IN ({$opsInSql})
                GROUP BY Ma_Dat_Phong
            ");
            foreach ($stOpsInc->fetchAll(PDO::FETCH_ASSOC) as $incRow) {
                $opsIncidentalsMap[(int)$incRow['Ma_Dat_Phong']] = $incRow;
            }
        } catch (Throwable $e) {
            $opsIncidentalsMap = [];
        }
        try {
            $stOpsGuests = $db->query("
                SELECT Ma_Khach_O, Ma_Dat_Phong, Ho_Ten, So_Giay_To, Quoc_Tich
                FROM KHACH_O
                WHERE Ma_Dat_Phong IN ({$opsInSql})
                ORDER BY Ma_Dat_Phong ASC, Ma_Khach_O ASC
            ");
            foreach ($stOpsGuests->fetchAll(PDO::FETCH_ASSOC) as $gRow) {
                $opsGuestsMap[(int)$gRow['Ma_Dat_Phong']][] = $gRow;
            }
        } catch (Throwable $e) {
            $opsGuestsMap = [];
        }
        try {
            $stOpsLoyalty = $db->query("
                SELECT Ma_Dat_Phong, Loai_Giao_Dich, So_Diem
                FROM LICH_SU_DIEM_THUONG
                WHERE Ma_Dat_Phong IN ({$opsInSql})
                ORDER BY Ma_Dat_Phong ASC, Ma_Giao_Dich_Diem ASC
            ");
            foreach ($stOpsLoyalty->fetchAll(PDO::FETCH_ASSOC) as $lpRow) {
                $lpBid  = (int)$lpRow['Ma_Dat_Phong'];
                $lpType = (string)($lpRow['Loai_Giao_Dich'] ?? '');
                $lpPts  = (int)($lpRow['So_Diem'] ?? 0);
                if (!isset($opsLoyaltyMap[$lpBid])) {
                    $opsLoyaltyMap[$lpBid] = ['redeemed_pts' => 0, 'earned_pts' => 0];
                }
                if ($lpType === 'redeem_booking') {
                    $opsLoyaltyMap[$lpBid]['redeemed_pts'] += abs($lpPts);
                } elseif ($lpType === 'earn_booking' && $lpPts > 0) {
                    $opsLoyaltyMap[$lpBid]['earned_pts'] += $lpPts;
                }
            }
        } catch (Throwable $e) {
            $opsLoyaltyMap = [];
        }
    }
}

// Kiểm tra trạng thái sống của tác vụ lịch quét giữ chỗ tự động (lich_su_chay_tac_vu_giu_phong)
$opsHoldSchedLatest     = null;
$opsHoldSchedMinutesAgo = null;
$opsHoldSchedLastTime   = '';
$opsHoldSchedActive     = false;
try {
    $stOpsSched = $db->query('
        SELECT Ma_Lan_Chay, Nguon_Kich_Hoat, Thoi_Gian_Bat_Dau, Thoi_Gian_Ket_Thuc, Trang_Thai
        FROM   lich_su_chay_tac_vu_giu_phong
        ORDER  BY Ma_Lan_Chay DESC
        LIMIT  10
    ');
    foreach ($stOpsSched->fetchAll(PDO::FETCH_ASSOC) as $_osr) {
        $src = strtolower(trim((string)($_osr['Nguon_Kich_Hoat'] ?? '')));
        if ($opsHoldSchedLatest === null) {
            $opsHoldSchedLatest = $_osr;
        }
        if (str_contains($src, 'scheduler') || str_contains($src, 'cron') || str_contains($src, 'auto') || str_contains($src, 'task')) {
            $opsHoldSchedLatest = $_osr;
            break;
        }
    }
    if (is_array($opsHoldSchedLatest)) {
        $opsHoldSchedLastTime = (string)($opsHoldSchedLatest['Thoi_Gian_Ket_Thuc'] ?: ($opsHoldSchedLatest['Thoi_Gian_Bat_Dau'] ?? ''));
        if ($opsHoldSchedLastTime !== '') {
            $tsOpsHold = strtotime($opsHoldSchedLastTime);
            if ($tsOpsHold !== false) {
                $opsHoldSchedMinutesAgo = max(0, (int)floor((time() - $tsOpsHold) / 60));
                if ($opsHoldSchedMinutesAgo <= 20) {
                    $opsHoldSchedActive = true;
                }
            }
        }
    }
} catch (Throwable $e) {
    $opsHoldSchedLatest = null;
}

// [BC178 / DEF-BC177-OP-01 FIX] Quick Support Helper: Unified 4-State Multi-Room & Alternative Bed Combo Finder (read-only)
$comboHotelsList = [];
try {
    $comboHotelsList = $db->query("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai, tt.Ten_Tinh_Thanh
        FROM KHACHSAN k
        LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND k.Trang_Thai IN ('active', 'reference')
          AND EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active')
        ORDER BY FIELD(k.Trang_Thai, 'active', 'reference'), k.Ma_Khach_San ASC
        LIMIT 500
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}
$comboBedTypes                = function_exists('boGetCanonicalBedTypes') ? boGetCanonicalBedTypes($db) : [];
$comboHotelId                 = max(0, (int)($_GET['combo_hotel_id'] ?? 0));
$comboAdults                  = max(1, min(16, (int)($_GET['combo_adults'] ?? 4)));
$comboChildren                = max(0, min(12, (int)($_GET['combo_children'] ?? 0)));
$comboBedTypeId               = max(0, (int)($_GET['combo_bed_type'] ?? 0));
$comboBedModeRaw              = strtolower(trim((string)($_GET['combo_bed_mode'] ?? 'preferred')));
$comboBedMode                 = in_array($comboBedModeRaw, ['required', 'preferred'], true) ? $comboBedModeRaw : 'preferred';
$comboCheckin                 = trim((string)($_GET['combo_checkin'] ?? ''));
$comboCheckout                = trim((string)($_GET['combo_checkout'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $comboCheckin)) {
    $comboCheckin = date('Y-m-d', strtotime('+1 day'));
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $comboCheckout) || $comboCheckout <= $comboCheckin) {
    $comboCheckout = date('Y-m-d', strtotime($comboCheckin . ' +1 day'));
}
$comboUnifiedSolverRes        = null;
$comboServiceAdvisory         = null;
$comboTripContextInferred     = function_exists('boInferSituationalTripPersona')
    ? boInferSituationalTripPersona($comboAdults, $comboChildren, max(1, (int)round((strtotime($comboCheckout) - strtotime($comboCheckin)) / 86400)), 1, $comboCheckin, '')
    : ['label_vi' => 'Tư vấn đoàn khách'];
$comboVerifiedSingleOpts      = [];
$comboVerifiedMultiOpts       = [];
$comboConditionalSingleOpts   = [];
$comboConditionalMultiOpts    = [];
$comboUnknownRooms            = [];
$comboNotFitSingleCount       = 0;
$comboAnyBedMatch             = ($comboBedTypeId === 0);
$comboMissingBedRooms         = 0;
$comboNullCapRooms            = 0;
$comboTotalActiveRooms        = 0;
$comboAllNullCapacity         = false;
$comboSelectedBedLabel        = '';
$comboSelectedBedCode         = '';
foreach ($comboBedTypes as $_cbt) {
    if ((int)$_cbt['Ma_Loai_Giuong'] === $comboBedTypeId) {
        $comboSelectedBedLabel = (string)$_cbt['Ten_Tieng_Viet'];
        $comboSelectedBedCode  = strtolower(trim((string)($_cbt['Ma_Code'] ?? '')));
        break;
    }
}
$comboSolverBedTypes = ($comboBedTypeId > 0 && $comboSelectedBedCode !== '') ? [$comboSelectedBedCode] : [];
if ($comboHotelId > 0) {
    try {
        // Strictly select raw nullable capacity fields (ZERO blind COALESCE adult/child fabrication!)
        $stCR = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan, lp.Loai_Giuong,
                   lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Tong_Suc_Chua_Toi_Da,
                   lp.Dien_Tich_M2, lp.Cho_Phep_Giuong_Phu, lp.Trang_Thai_Mo_Ban
            FROM LOAI_PHONG lp
            JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
            WHERE lp.Ma_Khach_San = :hid
              AND lp.Trang_Thai = 'active'
              AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
            ORDER BY (lp.So_Nguoi_Lon_Toi_Da IS NULL) ASC,
                     lp.So_Nguoi_Lon_Toi_Da DESC,
                     (lp.Tong_Suc_Chua_Toi_Da IS NULL) ASC,
                     lp.Tong_Suc_Chua_Toi_Da DESC,
                     lp.Ma_Loai_Phong ASC
        ");
        $stCR->execute([':hid' => $comboHotelId]);
        $cRooms = $stCR->fetchAll(PDO::FETCH_ASSOC);
        $comboTotalActiveRooms = count($cRooms);
        $cRids  = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $cRooms);
        $cBeds  = (!empty($cRids) && function_exists('boGetRoomTypeBedConfigs')) ? boGetRoomTypeBedConfigs($db, $cRids) : [];
        $needTotal = $comboAdults + $comboChildren;
        $knownCapRooms = [];
        foreach ($cRooms as $cr) {
            $crId  = (int)$cr['Ma_Loai_Phong'];
            $bList = $cBeds[$crId] ?? [];
            $hasStructuredBeds = !empty($bList);
            if (!$hasStructuredBeds) {
                $comboMissingBedRooms++;
            }
            $fit   = boClassifyRoomCapacityFit($cr, $comboAdults, $comboChildren, 1);
            $badge = boFormatRoomCapacityBadgeVi($fit, true);

            $cr['_fit']                 = $fit;
            $cr['_badge']               = $badge;
            $cr['_has_structured_beds'] = $hasStructuredBeds;
            $cr['_bed_summary'] = ($hasStructuredBeds && function_exists('boFormatBedConfigRowsVi'))
                ? boFormatBedConfigRowsVi($bList)
                : (string)($cr['Loai_Giuong'] ?: 'Chưa rõ giường');
            $hasPreferredBed = ($comboBedTypeId === 0);
            foreach ($bList as $bl) {
                if ((int)$bl['Ma_Loai_Giuong'] === $comboBedTypeId) {
                    $hasPreferredBed = true;
                    break;
                }
            }
            if ($comboBedTypeId > 0 && $hasPreferredBed) {
                $comboAnyBedMatch = true;
            }
            $cr['_matches_bed'] = $hasPreferredBed;

            if ($fit['state'] === BO_CAP_UNKNOWN_CAPACITY) {
                $comboNullCapRooms++;
                $comboUnknownRooms[] = $cr;
            } else {
                $bedOkSingle = !($comboBedTypeId > 0 && $comboBedMode === 'required' && !$hasPreferredBed);
                if ($bedOkSingle) {
                    $knownCapRooms[] = $cr;
                }
                if ($bedOkSingle && $fit['state'] === BO_CAP_VERIFIED_FIT) {
                    $comboVerifiedSingleOpts[] = $cr;
                } elseif ($bedOkSingle && $fit['state'] === BO_CAP_CONDITIONAL_FIT) {
                    $comboConditionalSingleOpts[] = $cr;
                } else {
                    $comboNotFitSingleCount++;
                }
            }
        }
        $comboAllNullCapacity = ($comboTotalActiveRooms > 0 && $comboNullCapRooms === $comboTotalActiveRooms);

        // Build 2-room combinations strictly via unified boClassifyComboCapacityFit() (enforces adults, children & total!)
        $nEn = count($knownCapRooms);
        for ($i = 0; $i < $nEn; $i++) {
            for ($j = $i; $j < $nEn; $j++) {
                $rA = $knownCapRooms[$i];
                $rB = $knownCapRooms[$j];
                $comboItems = ($i === $j)
                    ? [['room' => $rA, 'qty' => 2]]
                    : [['room' => $rA, 'qty' => 1], ['room' => $rB, 'qty' => 1]];
                $comboFit = boClassifyComboCapacityFit($comboItems, $comboAdults, $comboChildren);
                if ($comboFit['state'] !== BO_CAP_VERIFIED_FIT && $comboFit['state'] !== BO_CAP_CONDITIONAL_FIT) {
                    continue;
                }
                $comboBadge    = boFormatRoomCapacityBadgeVi($comboFit, true);
                $bedMatchScore = ($rA['_matches_bed'] ? 1 : 0) + ($rB['_matches_bed'] ? 1 : 0);
                if ($comboBedTypeId > 0 && $comboBedMode === 'required' && $bedMatchScore < 2) {
                    continue;
                }
                $sumTot        = (int)($comboFit['effective_total'] ?? $comboFit['max_total'] ?? $needTotal);
                $entry = [
                    'room_a'    => $rA,
                    'room_b'    => $rB,
                    'same_type' => ($i === $j),
                    'fit'       => $comboFit,
                    'badge'     => $comboBadge,
                    'bed_score' => $bedMatchScore,
                    'slack'     => max(0, $sumTot - $needTotal),
                ];
                if ($comboFit['state'] === BO_CAP_VERIFIED_FIT) {
                    $comboVerifiedMultiOpts[] = $entry;
                } else {
                    $comboConditionalMultiOpts[] = $entry;
                }
            }
        }
        $sortComboFn = static function (array $a, array $b): int {
            if ($b['bed_score'] !== $a['bed_score']) {
                return $b['bed_score'] <=> $a['bed_score'];
            }
            return $a['slack'] <=> $b['slack'];
        };
        usort($comboVerifiedMultiOpts, $sortComboFn);
        usort($comboConditionalMultiOpts, $sortComboFn);
        $comboVerifiedMultiOpts    = array_slice($comboVerifiedMultiOpts, 0, 6);
        $comboConditionalMultiOpts = array_slice($comboConditionalMultiOpts, 0, 6);

        // [BC180 WP4 AUD-180-08] Truyền đầy đủ bộ lọc giường ($comboSolverBedTypes) & chế độ ($comboBedMode: required|preferred) vào bộ giải tổ hợp đa phòng
        if (!function_exists('brSuggestMultiRoomCombosForHotel') && is_file(__DIR__ . '/../../includes/booking-request-functions.php')) {
            require_once __DIR__ . '/../../includes/booking-request-functions.php';
        }
        if (function_exists('brSuggestMultiRoomCombosForHotel')) {
            $comboUnifiedSolverRes = brSuggestMultiRoomCombosForHotel(
                $db,
                $comboHotelId,
                $comboAdults,
                $comboChildren,
                $comboCheckin,
                $comboCheckout,
                'auto',
                null,
                $comboSolverBedTypes,
                $comboBedMode
            );
        }
        if (function_exists('brRecommendServicesForCheckout')) {
            $comboNights = max(1, (int)round((strtotime($comboCheckout) - strtotime($comboCheckin)) / 86400));
            $comboBestRoomIds = [];
            $comboBestRoomQtyMap = [];
            if (is_array($comboUnifiedSolverRes['best_plan']['counts_by_id'] ?? null)) {
                foreach ($comboUnifiedSolverRes['best_plan']['counts_by_id'] as $cbRid => $cbQty) {
                    if ((int)$cbRid > 0 && (int)$cbQty > 0) {
                        $comboBestRoomIds[] = (int)$cbRid;
                        $comboBestRoomQtyMap[(int)$cbRid] = (int)$cbQty;
                    }
                }
            }
            $comboServiceAdvisory = brRecommendServicesForCheckout(
                $db,
                $comboHotelId,
                !empty($comboBestRoomIds) ? $comboBestRoomIds[0] : null,
                $comboAdults,
                $comboChildren,
                $comboNights,
                '',
                [],
                3,
                null,
                $comboCheckout,
                max(1, (int)($comboUnifiedSolverRes['best_plan']['total_rooms'] ?? 1)),
                $comboBestRoomIds,
                $comboCheckin,
                $comboBestRoomQtyMap
            );
        }
    } catch (Throwable $e) {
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

// [BC174 WR-POST-006] Tải hàng đợi yêu cầu đổi ngày lưu trú (YEU_CAU_DOI_NGAY) cho Operator & Admin Tổng
$rescheduleRequests     = [];
$pendingReschedReqCount = 0;
if ($hasReschedReqTable && function_exists('boGetDateChangeRequestsForQueue')) {
    $rescheduleRequests = boGetDateChangeRequestsForQueue($db, ['limit' => 30]);
    foreach ($rescheduleRequests as $_dr) {
        if ((string)($_dr['Trang_Thai'] ?? '') === 'cho_duyet') {
            $pendingReschedReqCount++;
        }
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
<div class="ha-page ops-htd-page">
    <style>
        body.adm-v2 .ops-htd-page,
        body.adm-v2 .ops-htd-page > section,
        body.adm-v2 .ops-htd-page .ha-card {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .ops-htd-page .ha-input,
        body.adm-v2 .ops-htd-page .ha-select {
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .ops-htd-page .ops-combo-form {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 170px), 1fr));
            gap: 10px;
            align-items: end;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 12px;
            box-sizing: border-box;
            max-width: 100%;
        }
        body.adm-v2 .ops-htd-page .ops-combo-form > div {
            min-width: 0;
        }
        body.adm-v2 .ops-htd-page .ops-combo-form .ha-select,
        body.adm-v2 .ops-htd-page .ops-combo-form .ha-input {
            width: 100%;
            min-width: 0;
            max-width: 100%;
        }
        body.adm-v2 .ops-htd-page .ops-combo-results-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
            gap: 12px;
            margin-top: 12px;
        }
        body.adm-v2 .ops-htd-page .ops-combo-results-grid > div {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        @media (max-width: 520px) {
            body.adm-v2 .ops-htd-page .ha-badge,
            body.adm-v2 .ops-htd-page .adm-code-pill {
                max-width: 100%;
                white-space: normal;
                overflow-wrap: anywhere;
                word-break: break-word;
                height: auto;
                line-height: 1.35;
            }
            body.adm-v2 .ops-htd-page .ha-input {
                min-width: 0 !important;
                max-width: 100%;
            }
            body.adm-v2 .ops-htd-page input[type="date"] {
                width: 100% !important;
                max-width: 100%;
            }
        }
    </style>
    <!-- ═══ HERO HEADER ═══ -->
    <section style="background:linear-gradient(135deg,#0f766e 0%,#0284c7 62%,#0ea5e9 100%);border-radius:16px;padding:20px 24px;color:#fff;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:16px;box-shadow:0 10px 26px -10px rgba(2,132,199,0.38)">
        <div>
            <div style="font-size:11.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:rgba(255,255,255,0.86)">
                <i class="fa-solid fa-headset"></i> Chăm sóc khách hàng &amp; Vòng đời đơn
            </div>
            <h1 style="margin:2px 0 4px;font-size:20px;font-weight:800;color:#fff">Hỗ trợ Hủy, Đổi ngày &amp; Đơn quá hạn</h1>
            <p style="margin:0;font-size:13px;color:rgba(255,255,255,0.92)">
                Kiểm tra tồn phòng, đổi ngày lưu trú, hỗ trợ hủy đơn và theo dõi các yêu cầu phát sinh của khách hàng.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/hoan-tien/" style="display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;background:rgba(255,255,255,0.18);color:#fff;font-weight:600;font-size:13px;text-decoration:none;border:1px solid rgba(255,255,255,0.32)">
                <i class="fa-solid fa-rotate-left"></i> Hàng đợi hoàn tiền
            </a>
            <a href="<?= BASE_URL ?>admin/" style="display:inline-flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;background:#fff;color:#0f766e;font-weight:700;font-size:13px;text-decoration:none">
                <i class="fa-solid fa-arrow-left"></i> Về tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ KPI & PHÂN RÃ ĐƠN QUÁ HẠN (Calm Neutral Cards) ═══ -->
    <section class="adm-stat-strip-4">
        <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=operational&amp;overdue=1" class="adm-stat-card" style="text-decoration:none;color:inherit;<?= (int)$overdueSummary['public_total'] > 0 ? 'border-left:3px solid #b91c1c;' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Đơn quá hạn (Vận hành hiện tại)</div>
            <div style="font-size:26px;font-weight:800;color:<?= (int)$overdueSummary['public_total'] > 0 ? '#b91c1c' : '#0f172a' ?>;margin:4px 0;font-variant-numeric:tabular-nums"><?= number_format($overdueSummary['public_total']) ?></div>
            <div style="font-size:11.8px;color:#64748b">
                <?= !empty($overdueSummary['public_ids']) ? ('Mã đơn: ' . e(implode(', ', array_slice($overdueSummary['public_ids'], 0, 6)))) : 'Không có đơn quá hạn' ?>
            </div>
        </a>
        <a href="#reschedule-requests" class="adm-stat-card" style="text-decoration:none;color:inherit;<?= ((int)$pendingReschedReqCount + (int)$pendingExtReqCount) > 0 ? 'border-left:3px solid #d97706;' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Yêu cầu đổi ngày &amp; Gia hạn</div>
            <div style="font-size:26px;font-weight:800;color:<?= ((int)$pendingReschedReqCount + (int)$pendingExtReqCount) > 0 ? '#d97706' : '#0f172a' ?>;margin:4px 0;font-variant-numeric:tabular-nums"><?= number_format((int)$pendingReschedReqCount + (int)$pendingExtReqCount) ?></div>
            <div style="font-size:11.8px;color:#64748b"><?= (int)$pendingReschedReqCount ?> đổi ngày · <?= (int)$pendingExtReqCount ?> gia hạn chờ duyệt</div>
        </a>
        <a href="#late-payments" class="adm-stat-card" style="text-decoration:none;color:inherit;<?= count($lateExceptions) > 0 ? 'border-left:3px solid #d97706;' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Thanh toán muộn cần xử lý</div>
            <div style="font-size:26px;font-weight:800;color:#0f172a;margin:4px 0;font-variant-numeric:tabular-nums"><?= number_format(count($lateExceptions)) ?></div>
            <div style="font-size:11.8px;color:#64748b">IPN thành công trên đơn đã hủy</div>
        </a>
        <a href="#support-history" class="adm-stat-card" style="text-decoration:none;color:inherit">
            <div style="font-size:12px;font-weight:700;color:#64748b">Lịch sử hỗ trợ gần nhất</div>
            <div style="font-size:26px;font-weight:800;color:#0f172a;margin:4px 0;font-variant-numeric:tabular-nums"><?= number_format(count($history)) ?></div>
            <div style="font-size:11.8px;color:#64748b">Ghi nhận đầy đủ nhật ký thao tác</div>
        </a>
    </section>

    <!-- ═══ THANH CHUYỂN 4 SHEET ĐỘC LẬP (KHÔNG KÉO DÀI TRANG) ═══ -->
    <?php
    $htReqCount = (int)$pendingReschedReqCount + (int)$pendingExtReqCount;
    $htHoldLateCount = (int)($holdPreview['eligible_count'] ?? 0) + count($lateExceptions);
    ?>
    <div class="bo-adm-tabs" id="htSheetTabs" role="tablist" aria-label="Phân khu hỗ trợ đơn đặt phòng" style="margin-bottom:0">
        <button type="button" class="bo-adm-tab-btn is-active" role="tab" aria-selected="true" data-ht-sheet="bookings">
            <i class="fa-solid fa-list-check" style="color:#0284c7"></i>
            <span>Danh sách đơn đặt phòng</span>
            <span class="bo-adm-tab-cnt"><?= number_format($totalRows) ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn" role="tab" aria-selected="false" data-ht-sheet="requests">
            <i class="fa-solid fa-calendar-days" style="color:#d97706"></i>
            <span>Đổi ngày &amp; Gia hạn</span>
            <span class="bo-adm-tab-cnt"><?= $htReqCount ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn" role="tab" aria-selected="false" data-ht-sheet="holds">
            <i class="fa-solid fa-clock-rotate-left" style="color:#e11d48"></i>
            <span>Giữ chỗ &amp; TT muộn</span>
            <span class="bo-adm-tab-cnt"><?= $htHoldLateCount ?></span>
        </button>
        <button type="button" class="bo-adm-tab-btn" role="tab" aria-selected="false" data-ht-sheet="tools">
            <i class="fa-solid fa-layer-group" style="color:#0f766e"></i>
            <span>Tổ hợp đa phòng &amp; Lịch sử</span>
            <span class="bo-adm-tab-cnt"><?= count($history) ?></span>
        </button>
    </div>

    <?php if ($overdueSummary['public_total'] > 0): ?>
    <!-- Chi tiết phân rã đơn quá hạn trên KS công khai -->
    <section class="ha-card ha-card--tight" style="border-color:#fecaca;background:#fffafa">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div>
                <div style="font-size:13.5px;font-weight:800;color:#991b1b;margin-bottom:4px">
                    <i class="fa-solid fa-triangle-exclamation"></i>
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

    <!-- ═══ QUÉT & GIẢI PHÓNG GIỮ CHỖ QUÁ HẠN (COLLAPSIBLE SUMMARY BAR) ═══ -->
    <section id="controlled-hold-panel" class="ha-card ha-card--tight bo-adm-tab-pane" data-ht-pane="holds" style="border-color:#e2e8f0;background:#ffffff">
        <details <?= $expandHoldPreview ? 'open' : '' ?>>
            <summary style="cursor:pointer;list-style:none;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <i class="fa-solid fa-clock-rotate-left" style="color:#0064d2"></i>
                    <strong style="font-size:14px;color:#0f172a">Quét &amp; giải phóng giữ chỗ quá hạn (có xem trước)</strong>
                    <span style="font-size:12px;color:#64748b">
                        <?php if ($opsHoldSchedActive): ?>
                            · Quét tự động mỗi 5 phút <strong style="color:#047857">(đang hoạt động)</strong>
                        <?php elseif ($opsHoldSchedMinutesAgo !== null): ?>
                            · Lượt quét gần nhất cách đây <?= number_format((int)$opsHoldSchedMinutesAgo) ?> phút
                        <?php else: ?>
                            · Chưa ghi nhận lượt quét tự động
                        <?php endif; ?>
                    </span>
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <span class="ha-badge <?= ((int)($holdPreview['eligible_count'] ?? 0) > 0) ? 'ha-badge--red' : 'ha-badge--green' ?>">
                        Đủ ĐK: <?= (int)($holdPreview['eligible_count'] ?? 0) ?> đơn (<?= (int)($holdPreview['eligible_rooms_total'] ?? 0) ?> phòng)
                    </span>
                    <span class="ha-badge ha-badge--amber">
                        <i class="fa-solid fa-shield-halved"></i> Bảo vệ: <?= (int)($holdPreview['protected_skipped_count'] ?? 0) ?>
                    </span>
                    <span class="ha-badge ha-badge--blue">
                        <i class="fa-solid fa-lock"></i> Đã cọc/TT: <?= (int)($holdPreview['paid_protected_count'] ?? 0) ?>
                    </span>
                    <span style="font-size:11.8px;color:#0064d2;font-weight:700">Mở công cụ ▾</span>
                </div>
            </summary>

            <div style="margin-top:12px;padding-top:12px;border-top:1px solid #f1f5f9">
                <p class="ha-card-sub" style="margin:0 0 10px">
                    Bảo vệ tuyệt đối đơn đã đặt cọc/thanh toán và danh sách đơn bảo vệ (<?= count((array)($holdPreview['protected_booking_ids'] ?? [])) ?> đơn). Tối đa <?= (int)($holdPreview['max_limit'] ?? 50) ?> đơn/lượt, có khóa chống chạy trùng;
                    <?php if ($opsHoldSchedActive): ?>
                        lịch quét tự động mỗi 5 phút hiện <strong style="color:#047857">đang hoạt động</strong> (lượt gần nhất #<?= (int)($opsHoldSchedLatest['Ma_Lan_Chay'] ?? 0) ?> cách đây <?= number_format((int)$opsHoldSchedMinutesAgo) ?> phút).
                    <?php elseif ($opsHoldSchedMinutesAgo !== null): ?>
                        lịch quét tự động hiện <strong style="color:#b45309">chưa ghi nhận lượt mới trong <?= number_format((int)$opsHoldSchedMinutesAgo) ?> phút qua</strong> (gần nhất lúc <?= function_exists('admFormatDateTime') ? e(admFormatDateTime($opsHoldSchedLastTime)) : e($opsHoldSchedLastTime) ?>).
                    <?php else: ?>
                        lịch quét tự động hiện <strong style="color:#b45309">chưa có bản ghi lượt chạy</strong>.
                    <?php endif; ?>
                </p>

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

                <?php
                $opsPreviewAll = array_merge(
                    (array)($holdPreview['eligible_items'] ?? []),
                    (array)($holdPreview['protected_items'] ?? []),
                    (array)($holdPreview['paid_blocked_items'] ?? []),
                    (array)($holdPreview['confirmed_blocked_items'] ?? [])
                );
                ?>
                <?php if (empty($opsPreviewAll)): ?>
                    <div style="font-size:12.4px;color:#475569;padding:8px 4px">Hiện không có đơn chờ xác nhận nào quá hạn giữ chỗ.</div>
                <?php else: ?>
                <div class="ha-table-wrap" style="margin-top:8px">
                    <table class="adm-table adm-table--dense">
                        <thead>
                            <tr>
                                <th style="width:145px">Đơn đặt phòng</th>
                                <th>Khách sạn &amp; Lưu trú</th>
                                <th style="width:130px">Hạn giữ chỗ</th>
                                <th class="adm-money" style="width:130px">Thanh toán</th>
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
                                <td class="adm-money">
                                    <strong><?= formatPrice((float)$piRow['total_amount']) ?></strong>
                                    <div style="font-size:11.4px;color:#047857;font-weight:600">Đã thu: <?= formatPrice((float)$piRow['confirmed_paid']) ?></div>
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
            </div>
        </details>
    </section>

    <!-- ═══ BỘ LỌC TRA CỨU ĐƠN ═══ -->
    <section class="ha-card ha-card--tight bo-adm-tab-pane is-active" data-ht-pane="bookings">
        <form method="GET" action="<?= BASE_URL ?>admin/ho-tro-don/" style="display:flex;flex-direction:column;gap:10px">
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end">
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label" for="opsFilterKeyword">Mã đơn / Khách / SĐT / Khách sạn</label>
                    <input id="opsFilterKeyword" type="text" name="keyword" class="ha-input" value="<?= e($keyword) ?>" placeholder="VD: BK2026..., #465, Saigon Luxury...">
                </div>
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label" for="opsFilterStatus">Trạng thái đơn</label>
                    <select id="opsFilterStatus" name="status" class="ha-select">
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
                    <label class="ha-label" for="opsFilterFrom">Nhận phòng từ ngày</label>
                    <input id="opsFilterFrom" type="date" name="date_from" class="ha-input" value="<?= e($dateFrom) ?>" style="min-width:0;width:100%">
                </div>
                <div class="adm-filter-field" style="min-width:0">
                    <label class="ha-label" for="opsFilterTo">Nhận phòng đến ngày</label>
                    <input id="opsFilterTo" type="date" name="date_to" class="ha-input" value="<?= e($dateTo) ?>" style="min-width:0;width:100%">
                </div>
            </div>
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
                <label for="opsFilterOverdue" style="display:inline-flex;align-items:center;gap:7px;font-size:12.8px;font-weight:700;color:#b91c1c;cursor:pointer;padding:7px 11px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca">
                    <input id="opsFilterOverdue" type="checkbox" name="overdue" value="1" <?= $overdueOnly ? 'checked' : '' ?>> Chỉ hiển thị đơn quá hạn
                </label>
                <div class="adm-filter-actions" style="justify-content:flex-end">
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Tra cứu</button>
                    <a href="<?= BASE_URL ?>admin/ho-tro-don/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft">Đặt lại</a>
                </div>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH ĐƠN ĐẶT PHÒNG CẦN HỖ TRỢ ═══ -->
    <section class="ha-card bo-adm-tab-pane is-active" data-ht-pane="bookings">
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
                ? admRenderEmptyState('Không tìm thấy đơn đặt phòng phù hợp', 'Hãy thử nới rộng bộ lọc trạng thái hoặc ngày lưu trú.', 'fa-calendar-xmark', 'Xem tất cả đơn', BASE_URL . 'admin/ho-tro-don/')
                : '<div class="ha-empty"><p>Không tìm thấy đơn đặt phòng phù hợp.</p></div>' ?>
        <?php else:
            $viewSupportId = max(0, (int)($_GET['view_id'] ?? 0));
            $selectedSupportBk = null;
            $baseListQuery = $_GET;
            unset($baseListQuery['view_id']);
            $closeSupportModalUrl = BASE_URL . 'admin/ho-tro-don/' . (!empty($baseListQuery) ? ('?' . http_build_query($baseListQuery)) : '');
        ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="min-width:155px">Mã đơn</th>
                        <th style="min-width:210px">Khách sạn &amp; Phòng</th>
                        <th style="min-width:160px">Khách liên hệ</th>
                        <th style="min-width:155px">Lưu trú</th>
                        <th style="min-width:155px">Tổng tiền &amp; Trạng thái</th>
                        <th style="min-width:130px;text-align:right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pagedBookings as $bkRow):
                    $rowBid = (int)$bkRow['Ma_Dat_Phong'];
                    if ($viewSupportId > 0 && $rowBid === $viewSupportId) {
                        $selectedSupportBk = $bkRow;
                    }
                    $rowAllowSup = in_array((string)$bkRow['Trang_Thai_Dat_Phong'], ['cho_xac_nhan', 'da_xac_nhan'], true);
                    $rowStay = function_exists('admFormatDateRange') ? admFormatDateRange((string)$bkRow['Ngay_Nhan_Phong'], (string)$bkRow['Ngay_Tra_Phong']) : ($bkRow['Ngay_Nhan_Phong'] . ' → ' . $bkRow['Ngay_Tra_Phong']);
                    $rowRoomSum = trim((string)($bkRow['Room_Summary'] ?? $bkRow['Ten_Loai_Phong'] ?? ''));
                    $rowTotalRooms = max(1, (int)($bkRow['Total_Rooms'] ?? $bkRow['So_Luong_Phong'] ?? 1));
                    $rowViewUrl = BASE_URL . 'admin/ho-tro-don/?' . http_build_query(array_merge($baseListQuery, ['view_id' => $rowBid]));
                ?>
                    <tr>
                        <td>
                            <span class="adm-code-pill">#<?= $rowBid ?></span>
                            <div style="font-size:11.5px;color:#475569;font-weight:700;margin-top:3px"><?= e((string)$bkRow['Ma_Don_Dat_Phong']) ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700;color:#0f172a;font-size:13.5px"><?= e((string)$bkRow['Ten_Khach_San']) ?></div>
                            <div style="font-size:12px;color:#64748b;margin-top:2px"><?= e($rowRoomSum !== '' ? $rowRoomSum : ('Hạng phòng ×' . $rowTotalRooms)) ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700;color:#0f172a;font-size:13px"><?= e((string)$bkRow['Ten_Nguoi_Lien_He']) ?></div>
                            <div style="font-size:12px;color:#64748b"><?= e((string)$bkRow['So_Dien_Thoai_Lien_He']) ?></div>
                        </td>
                        <td class="bo-tabular">
                            <div style="font-size:12.5px;font-weight:700;color:#1e293b;white-space:nowrap"><?= e($rowStay) ?></div>
                            <div style="font-size:11.5px;color:#64748b"><?= (int)$bkRow['So_Dem'] ?> đêm</div>
                        </td>
                        <td>
                            <div style="font-weight:800;color:#0f172a;font-size:13.5px;margin-bottom:4px" class="bo-tabular"><?= formatPrice((float)$bkRow['Tong_Tien']) ?></div>
                            <div style="display:flex;gap:4px;flex-wrap:wrap">
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('booking', (string)$bkRow['Trang_Thai_Dat_Phong']) : '' ?>
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)$bkRow['Trang_Thai_Thanh_Toan']) : '' ?>
                            </div>
                        </td>
                        <td style="text-align:right">
                            <a href="<?= e($rowViewUrl) ?>" class="ha-btn ha-btn--sm <?= $rowAllowSup ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                                <i class="fa-solid <?= $rowAllowSup ? 'fa-sliders' : 'fa-eye' ?>"></i> <?= $rowAllowSup ? 'Xem & Xử lý' : 'Chi tiết' ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($selectedSupportBk !== null):
            $modalBookings = [$selectedSupportBk];
        ?>
        <!-- Floating Modal Popup: Chi tiết & Hỗ trợ hủy / đổi ngày đơn đặt phòng -->
        <div class="ha-bk-modal-backdrop is-open" id="admSupportOrderModal" role="dialog" aria-modal="true" aria-label="Chi tiết đơn đặt phòng" data-close-url="<?= e($closeSupportModalUrl) ?>">
            <div class="ha-bk-modal-dialog" style="max-width:960px;width:95vw;max-height:92vh;overflow-y:auto;padding:20px 22px">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid #e2e8f0">
                    <div style="font-size:14px;font-weight:800;color:#0f172a">
                        <i class="fa-solid fa-headset" style="color:#0064d2"></i> Chi tiết &amp; Hỗ trợ đơn #<?= (int)$selectedSupportBk['Ma_Dat_Phong'] ?>
                    </div>
                    <a href="<?= e($closeSupportModalUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft">
                        <i class="fa-solid fa-xmark"></i> Đóng
                    </a>
                </div>
            <?php foreach ($modalBookings as $bk):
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
                $_bkAccent = !empty($lc['is_overdue']) ? '#dc2626'
                    : ((string)$bk['Trang_Thai_Dat_Phong'] === 'da_tra_phong' ? '#059669'
                    : ((string)$bk['Trang_Thai_Dat_Phong'] === 'da_huy' ? '#94a3b8' : '#0284c7'));
            ?>
            <div style="border:1.5px solid <?= !empty($lc['is_overdue']) ? '#fca5a5' : '#cbd5e1' ?>;border-left:5px solid <?= $_bkAccent ?>;border-radius:14px;padding:18px 20px;background:#ffffff;box-shadow:0 6px 18px -8px rgba(15,23,42,0.12)">
                <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid #e2e8f0">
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
                            <?php
                            $bkRoomSummary = trim((string)($bk['Room_Summary'] ?? $bk['Ten_Loai_Phong'] ?? ''));
                            $bkRoomTypes   = max(1, (int)($bk['Room_Types_Count'] ?? 1));
                            $bkTotalRooms  = max(1, (int)($bk['Total_Rooms'] ?? $bk['So_Luong_Phong'] ?? 1));
                            $bkIncRow      = $opsIncidentalsMap[$bid] ?? null;
                            $opsBkGuests   = $opsGuestsMap[$bid] ?? [];
                            $opsBkLoyalty  = $opsLoyaltyMap[$bid] ?? ['redeemed_pts' => 0, 'earned_pts' => 0];
                            $opsRedeemed   = (int)($opsBkLoyalty['redeemed_pts'] ?? 0);
                            $opsDiscCode   = strtoupper(trim((string)($bk['Ma_Code_Giam_Gia'] ?? '')));
                            $opsDiscAmt    = round(max(0.0, (float)($bk['So_Tien_Giam'] ?? 0)), 2);
                            $opsIsLoyalty  = ($opsRedeemed > 0 || $opsDiscCode === 'DIEM_THUONG');
                            ?>
                            <?= e($bkRoomSummary !== '' ? $bkRoomSummary : ('Hạng phòng tiêu chuẩn ×' . $bkTotalRooms)) ?>
                            <?php if ($bkRoomTypes > 1): ?>
                            <span class="ha-badge ha-badge--blue" style="font-size:11px;padding:1px 6px;margin-left:3px"><?= $bkRoomTypes ?> hạng · <?= $bkTotalRooms ?> phòng</span>
                            <?php endif; ?>
                            <?php if ($bkIncRow && (int)($bkIncRow['cnt'] ?? 0) > 0): ?>
                            <span class="ha-badge ha-badge--amber" style="font-size:11px;padding:1px 6px;margin-left:3px" title="Chi phí phát sinh tại khách sạn (tách khỏi tiền phòng OTA)">Phát sinh: <?= formatPrice((float)$bkIncRow['total_charge']) ?></span>
                            <?php endif; ?>
                             · Liên hệ: <strong><?= e((string)$bk['Ten_Nguoi_Lien_He']) ?></strong> (<?= e((string)$bk['So_Dien_Thoai_Lien_He']) ?>)
                        </div>
                        <?php if (!empty($opsBkGuests)): ?>
                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:5px;margin-top:6px;font-size:12px;color:#334155">
                            <span style="font-weight:700;color:#0369a1"><i class="fa-solid fa-users"></i> Khách lưu trú (<?= count($opsBkGuests) ?>):</span>
                            <?php foreach ($opsBkGuests as $og): ?>
                            <span class="ha-badge ha-badge--slate" style="font-size:11.2px;padding:2px 8px">
                                <i class="fa-regular fa-id-card"></i>
                                <?= e((string)($og['Ho_Ten'] ?? '')) ?>
                                <?= !empty($og['So_Giay_To']) ? (' · GT: ' . e((string)$og['So_Giay_To'])) : '' ?>
                                <?= !empty($og['Quoc_Tich']) ? (' · ' . e((string)$og['Quoc_Tich'])) : '' ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('booking', (string)$bk['Trang_Thai_Dat_Phong']) : '' ?>
                        <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)$bk['Trang_Thai_Thanh_Toan']) : '' ?>
                        <span class="ha-badge <?= e((string)($lc['schedule_badge_class'] ?? 'ha-badge--slate')) ?>">
                            <?= e((string)($lc['schedule_badge_label'] ?? 'Theo lịch lưu trú')) ?>
                        </span>
                        <a href="<?= BASE_URL ?>in-phieu-dat-phong.php?id=<?= $bid ?>" class="ha-btn ha-btn--outline ha-btn--sm" style="padding:4px 10px;font-size:11.6px">
                            <i class="fa-solid fa-file-invoice"></i> Xem phiếu đặt phòng
                        </a>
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
                        <?php if ($opsIsLoyalty): ?>
                        <div style="font-size:11.3px;color:#0064d2;font-weight:700;margin-top:3px">
                            <i class="fa-solid fa-coins"></i> Đổi điểm thưởng: <?= $opsRedeemed > 0 ? ('-' . number_format($opsRedeemed, 0, ',', '.') . ' điểm') : 'Điểm thưởng' ?><?= $opsDiscAmt > 0.01 ? (' (-' . formatPrice($opsDiscAmt) . ')') : '' ?>
                        </div>
                        <?php elseif ($opsDiscAmt > 0.01): ?>
                        <div style="font-size:11.3px;color:#15803d;font-weight:700;margin-top:3px">
                            Giảm giá<?= $opsDiscCode !== '' ? (' (' . e($opsDiscCode) . ')') : '' ?>: -<?= formatPrice($opsDiscAmt) ?>
                        </div>
                        <?php endif; ?>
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
                // [BC176 Section XXII] Room lines & exact bed configuration breakdown per room line (especially for multi-room bookings)
                $opsBkRooms = $opsRoomsMap[$bid] ?? [];
                if (!empty($opsBkRooms)):
                    $opsBkTotalRooms = 0;
                    foreach ($opsBkRooms as $_orLine) {
                        $opsBkTotalRooms += max(1, (int)($_orLine['So_Luong_Phong'] ?? 1));
                    }
                ?>
                <div style="margin-bottom:10px;padding:8px 11px;border-radius:9px;border:1px solid #cbd5e1;background:#ffffff">
                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:6px;margin-bottom:5px">
                        <span style="font-size:11.5px;font-weight:800;color:#0f172a">
                            <i class="fa-solid fa-bed" style="color:#0284c7"></i> Chi tiết hạng phòng &amp; cấu hình giường (<?= count($opsBkRooms) ?> dòng · <?= $opsBkTotalRooms ?> phòng)
                        </span>
                        <?php if (count($opsBkRooms) > 1 || $opsBkTotalRooms > 1): ?>
                        <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 6px"><i class="fa-solid fa-layer-group"></i> Đơn đa phòng</span>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;flex-direction:column;gap:4px">
                        <?php foreach ($opsBkRooms as $_orl):
                            $_orRid = (int)$_orl['Ma_Loai_Phong'];
                            $_orQty = max(1, (int)($_orl['So_Luong_Phong'] ?? 1));
                            $_orBeds = $opsRoomBedMap[$_orRid] ?? [];
                            $_orBedTxt = (!empty($_orBeds) && function_exists('boFormatBedConfigRowsVi'))
                                ? boFormatBedConfigRowsVi($_orBeds)
                                : trim((string)($_orl['Loai_Giuong'] ?? ''));
                        ?>
                        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:6px;font-size:12px;padding:4px 8px;border-radius:6px;background:#f8fafc;border:1px solid #e2e8f0">
                            <div>
                                <strong style="color:#0f172a"><?= e((string)$_orl['Ten_Loai_Phong']) ?></strong>
                                <?php if (!empty($_orl['Hang_Phong_Chuan'])): ?>
                                    <span class="ha-badge ha-badge--slate" style="font-size:9.8px;padding:1px 5px;margin-left:3px"><?= e((string)$_orl['Hang_Phong_Chuan']) ?></span>
                                <?php endif; ?>
                                × <strong><?= $_orQty ?> phòng</strong>
                                <?php if (isset($_orl['So_Nguoi_Lon'])): ?>
                                    <span style="color:#64748b;font-size:11.2px">(<?= (int)$_orl['So_Nguoi_Lon'] ?> NL<?= (int)($_orl['So_Tre_Em'] ?? 0) > 0 ? (', ' . (int)$_orl['So_Tre_Em'] . ' TE') : '' ?>)</span>
                                <?php endif; ?>
                            </div>
                            <span style="font-size:11.5px;font-weight:700;color:#0369a1">
                                <i class="fa-solid fa-bed" style="font-size:10px"></i>
                                <?= e($_orBedTxt !== '' ? $_orBedTxt : 'Chưa cấu hình giường') ?>
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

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
                <details style="margin-top:8px;padding-top:10px;border-top:1px dashed #cbd5e1">
                    <summary style="cursor:pointer;font-size:12.6px;font-weight:700;color:#0284c7;user-select:none;display:inline-flex;align-items:center;gap:6px">
                        <i class="fa-solid fa-sliders"></i> Mở thao tác hỗ trợ (Hủy đơn / Đổi ngày / No-Show)
                    </summary>
                <div style="display:grid;gap:10px;margin-top:10px;padding:12px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0">
                    <!-- Hỗ trợ hủy đơn -->
                    <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                          style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"
                          data-adm-confirm="Xác nhận hỗ trợ HỦY đơn <?= e((string)$bk['Ma_Don_Dat_Phong']) ?> và hoàn trả tồn phòng theo từng đêm?<?= $grossPaid > 0.01 ? ' Lưu ý: Đơn đã có thanh toán xác nhận, hệ thống sẽ không tự động chi hoàn tiền qua VNPay.' : '' ?>"
                          data-adm-confirm-title="Xác nhận hỗ trợ hủy đơn"
                          data-adm-confirm-tone="danger">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="support_cancel">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <label for="opsCancelReason_<?= $bid ?>" class="sr-only">Lý do hỗ trợ hủy đơn #<?= $bid ?></label>
                        <input id="opsCancelReason_<?= $bid ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do hỗ trợ hủy đơn (tối thiểu 5 ký tự)..." style="flex:1;min-width:210px">
                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger"><i class="fa-solid fa-ban"></i> Hỗ trợ hủy đơn</button>
                    </form>

                    <!-- Hỗ trợ đổi ngày lưu trú -->
                    <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>"
                          style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="support_change_date">
                        <input type="hidden" name="booking_id" value="<?= $bid ?>">
                        <label for="opsChgCi_<?= $bid ?>" class="sr-only">Ngày nhận phòng mới đơn #<?= $bid ?></label>
                        <input id="opsChgCi_<?= $bid ?>" type="date" name="new_checkin" class="ha-input" value="<?= e((string)$bk['Ngay_Nhan_Phong']) ?>" style="width:auto">
                        <label for="opsChgCo_<?= $bid ?>" class="sr-only">Ngày trả phòng mới đơn #<?= $bid ?></label>
                        <input id="opsChgCo_<?= $bid ?>" type="date" name="new_checkout" class="ha-input" value="<?= e((string)$bk['Ngay_Tra_Phong']) ?>" style="width:auto">
                        <label for="opsChgReason_<?= $bid ?>" class="sr-only">Lý do đổi ngày đơn #<?= $bid ?></label>
                        <input id="opsChgReason_<?= $bid ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do đổi ngày (tối thiểu 5 ký tự)..." style="flex:1;min-width:170px">
                        <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary"><i class="fa-solid fa-calendar-days"></i> Đổi ngày</button>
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
                                <label for="opsOvReason_<?= $bid ?>" class="sr-only">Lý do ghi đè khóa bảo vệ đơn #<?= $bid ?></label>
                                <input id="opsOvReason_<?= $bid ?>" type="text" name="override_reason" required minlength="8" class="ha-input" placeholder="Lý do Quản trị viên ghi đè (>= 8 ký tự)..." style="flex:1;min-width:210px">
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
                            <label for="opsNoShowReason_<?= $bid ?>" class="sr-only">Ghi chú khách không đến nhận phòng đơn #<?= $bid ?></label>
                            <input id="opsNoShowReason_<?= $bid ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Ghi chú khách không đến nhận phòng (tối thiểu 5 ký tự)..." style="flex:1;min-width:210px">
                            <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-amber"><i class="fa-solid fa-user-slash"></i> Đánh dấu khách không đến</button>
                        </form>
                        <?php else: ?>
                        <div style="font-size:12px;color:#64748b">
                            <i class="fa-regular fa-clock"></i> <?= e((string)($lc['no_show_block_reason'] ?? 'Chưa đến thời điểm cho phép đánh dấu khách không đến.')) ?>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                </details>
                <?php else: ?>
                <div style="font-size:12.5px;color:#64748b;padding-top:6px;border-top:1px dashed #e2e8f0">
                    Đơn ở trạng thái <strong><?= function_exists('admGetStatusMeta') ? e(admGetStatusMeta('booking', (string)$bk['Trang_Thai_Dat_Phong'])['label']) : 'Đã kết thúc' ?></strong> không hỗ trợ hủy hoặc đổi ngày.
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            </div>
        </div>
        <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
        (function () {
            var modal = document.getElementById('admSupportOrderModal');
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

        <?php if ($totalPages > 1 && function_exists('admRenderPagination')): ?>
            <?= admRenderPagination($curPage, $totalPages, $totalRows, BASE_URL . 'admin/ho-tro-don/', $currentQuery) ?>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- ═══ [BC176 Section XXII] HỖ TRỢ NHANH TỔ HỢP ĐA PHÒNG & CẤU HÌNH GIƯỜNG THAY THẾ ═══ -->
    <section id="multi-room-combo-helper" class="ha-card bo-adm-tab-pane" data-ht-pane="tools" style="background:#ffffff;border:1px solid #cbd5e1">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <h2 class="ha-card-title" style="color:#0f172a">
                    <i class="fa-solid fa-layer-group" style="color:#0284c7;margin-right:6px"></i>Hỗ trợ tìm tổ hợp đa phòng &amp; cấu hình giường thay thế
                </h2>
                <p class="ha-card-sub">
                    Tra cứu nhanh cho nhân viên vận hành khi khách đoàn / gia đình cần ghép nhiều phòng hoặc đổi sang loại giường thay thế trên danh mục công khai (chỉ đọc).
                </p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= count($comboHotelsList) ?> KS công khai có hạng phòng</span>
        </div>
        <form method="GET" action="<?= BASE_URL ?>admin/ho-tro-don/#multi-room-combo-helper" class="ops-combo-form">
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <div>
                <label class="ha-label" for="opsComboHotel">Khách sạn cần tư vấn</label>
                <select id="opsComboHotel" name="combo_hotel_id" class="ha-select">
                    <option value="0">-- Chọn khách sạn công khai --</option>
                    <?php foreach ($comboHotelsList as $ch): ?>
                    <option value="<?= (int)$ch['Ma_Khach_San'] ?>" <?= (int)$ch['Ma_Khach_San'] === $comboHotelId ? 'selected' : '' ?>>
                        #<?= (int)$ch['Ma_Khach_San'] ?> · <?= e((string)$ch['Ten_Khach_San']) ?><?= !empty($ch['Ten_Tinh_Thanh']) ? (' (' . e((string)$ch['Ten_Tinh_Thanh']) . ')') : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="opsComboAdults">Số người lớn</label>
                <input id="opsComboAdults" type="number" name="combo_adults" min="1" max="16" value="<?= $comboAdults ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="opsComboChildren">Số trẻ em</label>
                <input id="opsComboChildren" type="number" name="combo_children" min="0" max="12" value="<?= $comboChildren ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="opsComboBedType">Loại giường</label>
                <select id="opsComboBedType" name="combo_bed_type" class="ha-select">
                    <option value="0">Bất kỳ loại giường nào</option>
                    <?php foreach ($comboBedTypes as $cbt): ?>
                    <option value="<?= (int)$cbt['Ma_Loai_Giuong'] ?>" <?= (int)$cbt['Ma_Loai_Giuong'] === $comboBedTypeId ? 'selected' : '' ?>>
                        <?= e((string)$cbt['Ten_Tieng_Viet']) ?> (<?= (int)$cbt['Suc_Chua_Mac_Dinh'] ?> khách)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="opsComboBedMode">Chế độ lọc giường</label>
                <select id="opsComboBedMode" name="combo_bed_mode" class="ha-select">
                    <option value="preferred" <?= $comboBedMode === 'preferred' ? 'selected' : '' ?>>Ưu tiên loại giường này</option>
                    <option value="required" <?= $comboBedMode === 'required' ? 'selected' : '' ?>>Bắt buộc đúng loại giường</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="opsComboCheckin">Nhận phòng</label>
                <input id="opsComboCheckin" type="date" name="combo_checkin" value="<?= e($comboCheckin) ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="opsComboCheckout">Trả phòng</label>
                <input id="opsComboCheckout" type="date" name="combo_checkout" value="<?= e($comboCheckout) ?>" class="ha-input">
            </div>
            <div>
                <button type="submit" class="ha-btn ha-btn--primary" style="width:100%"><i class="fa-solid fa-magnifying-glass"></i> Tìm tổ hợp phù hợp</button>
            </div>
        </form>

        <?php if ($comboHotelId > 0):
            $verifiedTotalCount    = count($comboVerifiedSingleOpts) + count($comboVerifiedMultiOpts);
            $conditionalTotalCount = count($comboConditionalSingleOpts) + count($comboConditionalMultiOpts);
            $unknownTotalCount     = count($comboUnknownRooms);
        ?>
        <!-- [BC178 / DEF-BC177-OP-01] 4-State Capacity Summary Strip -->
        <div id="opsCombo4StateSummary" style="margin-top:10px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:12px">
            <span class="ha-badge" style="background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0">
                <i class="fa-solid fa-circle-check"></i> Đáp ứng xác thực (VERIFIED_FIT): <?= $verifiedTotalCount ?> phương án (<?= count($comboVerifiedSingleOpts) ?> đơn · <?= count($comboVerifiedMultiOpts) ?> ghép 2P)
            </span>
            <span class="ha-badge" style="background:#fffbeb;color:#92400e;border:1px solid #fcd34d">
                <i class="fa-solid fa-triangle-exclamation"></i> Phù hợp có điều kiện (CONDITIONAL_FIT): <?= $conditionalTotalCount ?> phương án (<?= count($comboConditionalSingleOpts) ?> đơn · <?= count($comboConditionalMultiOpts) ?> ghép 2P)
            </span>
            <span class="ha-badge" style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1">
                <i class="fa-solid fa-circle-question"></i> Chưa công bố (UNKNOWN_CAPACITY): <?= $unknownTotalCount ?> hạng phòng
            </span>
            <?php if ($comboNotFitSingleCount > 0): ?>
            <span style="color:#9f1239;font-size:11.6px;font-weight:700">
                <i class="fa-solid fa-ban"></i> Đã loại <?= $comboNotFitSingleCount ?> hạng phòng đơn không đủ sức chứa (NOT_FIT)
            </span>
            <?php endif; ?>
        </div>

        <?php if ($comboBedTypeId > 0 && !$comboAnyBedMatch): ?>
        <div style="margin-top:10px;padding:9px 12px;border-radius:9px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:12.2px;font-weight:600;display:flex;align-items:flex-start;gap:8px">
            <i class="fa-solid fa-circle-info" style="margin-top:2px;color:#d97706;flex-shrink:0"></i>
            <span>Khách sạn này hiện không có hạng phòng cấu hình <strong><?= e($comboSelectedBedLabel !== '' ? $comboSelectedBedLabel : 'loại giường đã chọn') ?></strong> — hệ thống đang hiển thị các phương án giường thay thế đáp ứng sức chứa để nhân viên tư vấn cho khách.</span>
        </div>
        <?php endif; ?>
        <?php if ($comboMissingBedRooms > 0): ?>
        <div style="margin-top:8px;padding:8px 12px;border-radius:9px;background:#f8fafc;border:1px solid #cbd5e1;color:#475569;font-size:11.8px;display:flex;align-items:flex-start;gap:8px">
            <i class="fa-solid fa-triangle-exclamation" style="margin-top:2px;color:#d97706;flex-shrink:0"></i>
            <span>Lưu ý QC: Khách sạn có <strong><?= $comboMissingBedRooms ?></strong> hạng phòng đang hiển thị theo mô tả văn bản gốc do chưa có cấu hình giường chuẩn (được gắn nhãn nhắc nhở bên dưới).</span>
        </div>
        <?php endif; ?>

        <!-- [BC180 WP4 AUD-180-08] Tư vấn tổ hợp đa phòng theo ngày & tồn kho thực tế (đã lọc giường chính xác) -->
        <?php if (is_array($comboUnifiedSolverRes) && !empty($comboUnifiedSolverRes['plans'])): ?>
        <div id="opsUnifiedKMaxAdvisory" style="margin-top:10px;border:1.5px solid #93c5fd;border-radius:12px;padding:12px;background:#eff6ff">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                <div style="font-size:13px;font-weight:800;color:#1e3a8a">
                    <i class="fa-solid fa-wand-magic-sparkles"></i> Tư vấn tổ hợp đa phòng theo ngày (<?= e(date('d/m/Y', strtotime($comboCheckin))) ?> → <?= e(date('d/m/Y', strtotime($comboCheckout))) ?> · Ngữ cảnh: <?= e((string)($comboTripContextInferred['label_vi'] ?? 'Tiêu chuẩn')) ?>)
                </div>
                <span class="ha-badge" style="background:#1d4ed8;color:#fff;font-size:10.5px">Tối ưu tổ hợp đa phòng (bảo đảm người lớn đi kèm trẻ em)</span>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:8px">
                <?php foreach (array_slice((array)$comboUnifiedSolverRes['plans'], 0, 4) as $uPlan): ?>
                <div style="background:#fff;border:1px solid #bfdbfe;border-radius:9px;padding:9px 11px;font-size:12px">
                    <div style="font-weight:800;color:#0f172a"><?= e((string)$uPlan['label']) ?></div>
                    <div style="color:#0369a1;font-size:11.5px;margin-top:2px">
                        <?= (int)$uPlan['total_rooms'] ?> phòng · <?= e((string)$uPlan['status_note']) ?>
                        <?php if (!empty($uPlan['total_price']) && (float)$uPlan['total_price'] > 0): ?>
                            · <strong><?= number_format((float)$uPlan['total_price'], 0, ',', '.') ?> ₫</strong> (gồm thuế dự kiến: <?= number_format((float)($uPlan['payable_total_price'] ?? $uPlan['total_price']), 0, ',', '.') ?> ₫)
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if (is_array($comboServiceAdvisory) && (!empty($comboServiceAdvisory['recommended']) || !empty($comboServiceAdvisory['included']))): ?>
            <div style="margin-top:8px;padding-top:8px;border-top:1px dashed #93c5fd;font-size:11.8px;color:#1e40af;display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                <strong>Dịch vụ tư vấn kèm theo (bỏ chọn mặc định):</strong>
                <?php foreach (array_slice((array)($comboServiceAdvisory['recommended'] ?? []), 0, 3) as $cSvc): ?>
                <span style="background:#fff;border:1px solid #bfdbfe;border-radius:999px;padding:2px 9px;font-weight:600">
                    <?= e((string)$cSvc['service_name']) ?> (<?= e((string)$cSvc['price_label']) ?>)
                </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php elseif ($comboBedTypeId > 0 && $comboBedMode === 'required' && is_array($comboUnifiedSolverRes) && empty($comboUnifiedSolverRes['plans'])): ?>
        <div id="opsUnifiedBedRequiredWarning" style="margin-top:10px;padding:10px 13px;border-radius:10px;background:#fffbeb;border:1.5px solid #fcd34d;color:#92400e;font-size:12.4px;font-weight:600;display:flex;align-items:flex-start;gap:8px">
            <i class="fa-solid fa-triangle-exclamation" style="margin-top:2px;color:#d97706;flex-shrink:0" aria-hidden="true"></i>
            <span>Không có tổ hợp phòng đáp ứng <strong>bắt buộc</strong> loại giường <strong><?= e($comboSelectedBedLabel !== '' ? $comboSelectedBedLabel : 'đã chọn') ?></strong> trong khoảng ngày đã chọn (<?= e(date('d/m/Y', strtotime($comboCheckin))) ?> → <?= e(date('d/m/Y', strtotime($comboCheckout))) ?>). Vui lòng đổi sang chế độ <em>Ưu tiên loại giường này</em> hoặc tư vấn khách sạn khác.</span>
        </div>
        <?php endif; ?>

        <!-- ═══ BUCKET 1: VERIFIED_FIT (EMERALD GREEN #ecfdf5) ═══ -->
        <div id="opsComboBucketVerified" style="margin-top:12px;border:1.5px solid #a7f3d0;border-radius:12px;padding:12px;background:#ecfdf5">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                <div style="font-size:13.2px;font-weight:800;color:#065f46">
                    <i class="fa-solid fa-shield-check"></i> Tầng 1 · Đáp ứng xác thực sức chứa (VERIFIED_FIT) — Đủ giới hạn người lớn, trẻ em &amp; tổng khách
                </div>
                <span class="ha-badge" style="background:#065f46;color:#ffffff;font-size:10.5px">Đủ điều kiện tư vấn chốt / đặt ngay (nếu đang mở bán)</span>
            </div>
            <?php if ($verifiedTotalCount === 0): ?>
            <div style="background:#ffffff;border:1px dashed #6ee7b7;border-radius:8px;padding:10px 12px;font-size:12.2px;color:#065f46">
                Không có phương án <strong>VERIFIED_FIT</strong> nào (có giới hạn người lớn tách bạch rõ ràng) cho <?= $comboAdults ?> người lớn<?= $comboChildren > 0 ? (' + ' . $comboChildren . ' trẻ em') : '' ?> tại khách sạn này.
                <?php if ($conditionalTotalCount > 0): ?>
                    Xem <strong><?= $conditionalTotalCount ?> phương án Phù hợp có điều kiện (tầng Hổ phách)</strong> bên dưới và bắt buộc xác nhận giới hạn người lớn với khách sạn.
                <?php elseif ($unknownTotalCount > 0): ?>
                    Mở <strong>Ngăn kéo tham khảo Chưa công bố sức chứa (tầng Xám)</strong> bên dưới để liên hệ khách sạn xác nhận trực tiếp.
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="ops-combo-results-grid" style="margin-top:0">
                <div style="border:1px solid #a7f3d0;border-radius:10px;padding:11px;background:#ffffff">
                    <div style="font-size:12.4px;font-weight:800;color:#065f46;margin-bottom:8px">
                        <i class="fa-solid fa-door-open"></i> 1 phòng đơn lẻ xác thực (<?= count($comboVerifiedSingleOpts) ?>)
                    </div>
                    <?php if (empty($comboVerifiedSingleOpts)): ?>
                        <div style="font-size:12px;color:#64748b">Không có 1 phòng đơn lẻ xác thực đáp ứng <?= $comboAdults ?> NL<?= $comboChildren > 0 ? (' + ' . $comboChildren . ' TE') : '' ?>.</div>
                    <?php else: ?>
                    <div style="display:flex;flex-direction:column;gap:6px">
                        <?php foreach ($comboVerifiedSingleOpts as $so):
                            $soArea  = (float)($so['Dien_Tich_M2'] ?? 0);
                            $soBadge = $so['_badge'];
                        ?>
                        <div style="padding:8px 10px;border-radius:8px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:12px">
                            <div style="font-weight:800;color:#065f46;display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                                <span>#<?= (int)$so['Ma_Loai_Phong'] ?> · <?= e((string)$so['Ten_Loai_Phong']) ?></span>
                                <span class="ha-badge" style="background:#d1fae5;color:#065f46;font-size:9.8px;padding:1px 6px"><?= e((string)$soBadge['label_vi']) ?></span>
                                <?php if (!empty($so['_matches_bed']) && $comboBedTypeId > 0): ?>
                                    <span class="ha-badge ha-badge--green" style="font-size:9.8px;padding:1px 5px">Khớp loại giường</span>
                                <?php endif; ?>
                                <?php if (empty($so['_has_structured_beds'])): ?>
                                    <span class="ha-badge ha-badge--amber" style="font-size:9.8px;padding:1px 5px"><i class="fa-solid fa-circle-info"></i> Thiếu cấu hình giường chuẩn</span>
                                <?php endif; ?>
                            </div>
                            <div style="color:#0369a1;margin-top:2px"><i class="fa-solid fa-bed"></i> <?= e((string)$so['_bed_summary']) ?></div>
                            <div style="color:#065f46;font-size:11.3px;margin-top:2px">
                                <?= e((string)$soBadge['detail_vi']) ?><?= $soArea > 0 ? (' · ' . number_format($soArea, 0) . ' m²') : '' ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div style="border:1px solid #a7f3d0;border-radius:10px;padding:11px;background:#ffffff">
                    <div style="font-size:12.4px;font-weight:800;color:#065f46;margin-bottom:8px">
                        <i class="fa-solid fa-layer-group"></i> Tổ hợp 2 phòng xác thực (<?= count($comboVerifiedMultiOpts) ?>)
                    </div>
                    <?php if (empty($comboVerifiedMultiOpts)): ?>
                        <div style="font-size:12px;color:#64748b">Không có tổ hợp 2 phòng xác thực cho <?= $comboAdults ?> NL<?= $comboChildren > 0 ? (' + ' . $comboChildren . ' TE') : '' ?>.</div>
                    <?php else: ?>
                    <div style="display:flex;flex-direction:column;gap:6px">
                        <?php foreach ($comboVerifiedMultiOpts as $mo):
                            $moMissingBeds = empty($mo['room_a']['_has_structured_beds']) || empty($mo['room_b']['_has_structured_beds']);
                            $moBadge = $mo['badge'];
                        ?>
                        <div style="padding:8px 10px;border-radius:8px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:12px">
                            <div style="font-weight:800;color:#065f46;display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                                <span>
                                <?php if ($mo['same_type']): ?>
                                    2× <?= e((string)$mo['room_a']['Ten_Loai_Phong']) ?>
                                <?php else: ?>
                                    1× <?= e((string)$mo['room_a']['Ten_Loai_Phong']) ?> + 1× <?= e((string)$mo['room_b']['Ten_Loai_Phong']) ?>
                                <?php endif; ?>
                                </span>
                                <span class="ha-badge" style="background:#d1fae5;color:#065f46;font-size:9.8px;padding:1px 6px"><?= e((string)$moBadge['label_vi']) ?></span>
                                <?php if ($comboBedTypeId > 0 && (int)($mo['bed_score'] ?? 0) > 0): ?>
                                    <span class="ha-badge ha-badge--green" style="font-size:9.8px;padding:1px 5px">Khớp loại giường ưu tiên</span>
                                <?php endif; ?>
                                <?php if ($moMissingBeds): ?>
                                    <span class="ha-badge ha-badge--amber" style="font-size:9.8px;padding:1px 5px"><i class="fa-solid fa-circle-info"></i> Thiếu cấu hình giường chuẩn</span>
                                <?php endif; ?>
                            </div>
                            <div style="color:#0369a1;font-size:11.4px;margin-top:2px">
                                <i class="fa-solid fa-bed"></i>
                                <?php if ($mo['same_type']): ?>
                                    Mỗi phòng: <?= e((string)$mo['room_a']['_bed_summary']) ?>
                                <?php else: ?>
                                    P1: <?= e((string)$mo['room_a']['_bed_summary']) ?> | P2: <?= e((string)$mo['room_b']['_bed_summary']) ?>
                                <?php endif; ?>
                            </div>
                            <div style="color:#065f46;font-size:11.3px;margin-top:2px">
                                Tổng tổ hợp: <?= e((string)$moBadge['detail_vi']) ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- ═══ BUCKET 2: CONDITIONAL_FIT (AMBER #fffbeb) ═══ -->
        <?php if ($conditionalTotalCount > 0): ?>
        <div id="opsComboBucketConditional" style="margin-top:12px;border:1.5px solid #fcd34d;border-radius:12px;padding:12px;background:#fffbeb">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                <div style="font-size:13.2px;font-weight:800;color:#92400e">
                    <i class="fa-solid fa-triangle-exclamation"></i> Tầng 2 · Phù hợp có điều kiện — cần xác nhận giới hạn người lớn (CONDITIONAL_FIT)
                </div>
                <span class="ha-badge" style="background:#92400e;color:#ffffff;font-size:10.5px">BẮT BUỘC XÁC NHẬN VỚI KHÁCH SẠN</span>
            </div>
            <div style="background:#fef3c7;border:1px solid #fcd34d;border-radius:8px;padding:8px 10px;font-size:11.9px;color:#92400e;margin-bottom:10px;font-weight:600">
                <i class="fa-solid fa-phone-volume"></i> Lưu ý vận hành bắt buộc: Các hạng phòng dưới đây chỉ công bố <strong>tổng sức chứa tối đa</strong>, chưa tách rõ <strong>giới hạn người lớn tối đa</strong>. Tuyệt đối KHÔNG cam kết tức thì — nhân viên CSKH phải liên hệ khách sạn xác nhận giới hạn người lớn/phụ thu trước khi chốt cho khách.
            </div>
            <div class="ops-combo-results-grid" style="margin-top:0">
                <div style="border:1px solid #fcd34d;border-radius:10px;padding:11px;background:#ffffff">
                    <div style="font-size:12.4px;font-weight:800;color:#92400e;margin-bottom:8px">
                        <i class="fa-solid fa-door-open"></i> 1 phòng có điều kiện (<?= count($comboConditionalSingleOpts) ?>)
                    </div>
                    <?php if (empty($comboConditionalSingleOpts)): ?>
                        <div style="font-size:12px;color:#78716c">Không có phương án 1 phòng có điều kiện cho <?= $comboAdults ?> NL<?= $comboChildren > 0 ? (' + ' . $comboChildren . ' TE') : '' ?>.</div>
                    <?php else: ?>
                    <div style="display:flex;flex-direction:column;gap:6px">
                        <?php foreach ($comboConditionalSingleOpts as $so):
                            $soArea  = (float)($so['Dien_Tich_M2'] ?? 0);
                            $soBadge = $so['_badge'];
                        ?>
                        <div style="padding:8px 10px;border-radius:8px;background:#fffbeb;border:1px solid #fcd34d;font-size:12px">
                            <div style="font-weight:800;color:#92400e;display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                                <span>#<?= (int)$so['Ma_Loai_Phong'] ?> · <?= e((string)$so['Ten_Loai_Phong']) ?></span>
                                <span class="ha-badge" style="background:#fef3c7;color:#92400e;border:1px solid #fcd34d;font-size:9.8px;padding:1px 6px"><?= e((string)$soBadge['label_vi']) ?></span>
                                <?php if (!empty($so['_matches_bed']) && $comboBedTypeId > 0): ?>
                                    <span class="ha-badge ha-badge--green" style="font-size:9.8px;padding:1px 5px">Khớp loại giường</span>
                                <?php endif; ?>
                                <?php if (empty($so['_has_structured_beds'])): ?>
                                    <span class="ha-badge ha-badge--amber" style="font-size:9.8px;padding:1px 5px"><i class="fa-solid fa-circle-info"></i> Chưa có cấu hình giường</span>
                                <?php endif; ?>
                            </div>
                            <div style="color:#0369a1;margin-top:2px"><i class="fa-solid fa-bed"></i> <?= e((string)$so['_bed_summary']) ?></div>
                            <div style="color:#92400e;font-size:11.3px;margin-top:2px">
                                <?= e((string)$soBadge['detail_vi']) ?><?= $soArea > 0 ? (' · ' . number_format($soArea, 0) . ' m²') : '' ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div style="border:1px solid #fcd34d;border-radius:10px;padding:11px;background:#ffffff">
                    <div style="font-size:12.4px;font-weight:800;color:#92400e;margin-bottom:8px">
                        <i class="fa-solid fa-layer-group"></i> Tổ hợp 2 phòng có điều kiện (<?= count($comboConditionalMultiOpts) ?>)
                    </div>
                    <?php if (empty($comboConditionalMultiOpts)): ?>
                        <div style="font-size:12px;color:#78716c">Không có tổ hợp 2 phòng có điều kiện.</div>
                    <?php else: ?>
                    <div style="display:flex;flex-direction:column;gap:6px">
                        <?php foreach ($comboConditionalMultiOpts as $mo):
                            $moMissingBeds = empty($mo['room_a']['_has_structured_beds']) || empty($mo['room_b']['_has_structured_beds']);
                            $moBadge = $mo['badge'];
                        ?>
                        <div style="padding:8px 10px;border-radius:8px;background:#fffbeb;border:1px solid #fcd34d;font-size:12px">
                            <div style="font-weight:800;color:#92400e;display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                                <span>
                                <?php if ($mo['same_type']): ?>
                                    2× <?= e((string)$mo['room_a']['Ten_Loai_Phong']) ?>
                                <?php else: ?>
                                    1× <?= e((string)$mo['room_a']['Ten_Loai_Phong']) ?> + 1× <?= e((string)$mo['room_b']['Ten_Loai_Phong']) ?>
                                <?php endif; ?>
                                </span>
                                <span class="ha-badge" style="background:#fef3c7;color:#92400e;border:1px solid #fcd34d;font-size:9.8px;padding:1px 6px"><?= e((string)$moBadge['label_vi']) ?></span>
                                <?php if ($moMissingBeds): ?>
                                    <span class="ha-badge ha-badge--amber" style="font-size:9.8px;padding:1px 5px"><i class="fa-solid fa-circle-info"></i> Chưa có cấu hình giường</span>
                                <?php endif; ?>
                            </div>
                            <div style="color:#0369a1;font-size:11.4px;margin-top:2px">
                                <i class="fa-solid fa-bed"></i>
                                <?php if ($mo['same_type']): ?>
                                    Mỗi phòng: <?= e((string)$mo['room_a']['_bed_summary']) ?>
                                <?php else: ?>
                                    P1: <?= e((string)$mo['room_a']['_bed_summary']) ?> | P2: <?= e((string)$mo['room_b']['_bed_summary']) ?>
                                <?php endif; ?>
                            </div>
                            <div style="color:#92400e;font-size:11.3px;margin-top:2px">
                                Tổng tổ hợp: <?= e((string)$moBadge['detail_vi']) ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ═══ BUCKET 3: UNKNOWN_CAPACITY (SLATE COLLAPSED CONSULTATION DRAWER) ═══ -->
        <?php if ($unknownTotalCount > 0): ?>
        <details id="opsComboUnknownDrawer" <?= ($verifiedTotalCount === 0 && $conditionalTotalCount === 0) ? 'open' : '' ?> style="margin-top:12px;border:1.5px solid #cbd5e1;border-radius:12px;padding:11px 13px;background:#f1f5f9">
            <summary style="cursor:pointer;font-size:13px;font-weight:800;color:#475569;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <span>
                    <i class="fa-solid fa-folder-open"></i> Tầng 3 · Ngăn kéo tham khảo — Chưa công bố sức chứa (<?= $unknownTotalCount ?> hạng phòng UNKNOWN_CAPACITY)
                </span>
                <span class="ha-badge" style="background:#475569;color:#ffffff;font-size:10.5px">Chưa công bố sức chứa · Gọi xác nhận KS</span>
            </summary>
            <div style="margin-top:9px;font-size:12px;color:#475569;margin-bottom:8px">
                Cơ sở chưa công bố cả <strong>giới hạn người lớn tối đa</strong> lẫn <strong>tổng sức chứa tối đa</strong> cho các hạng phòng này. Hệ thống giữ lại trong ngăn kéo tham khảo để nhân viên vận hành tư vấn và gọi xác nhận trực tiếp với khách sạn (không đưa vào phương án khớp tự động).
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:8px">
                <?php foreach ($comboUnknownRooms as $ur):
                    $urArea  = (float)($ur['Dien_Tich_M2'] ?? 0);
                    $urBadge = $ur['_badge'];
                ?>
                <div style="padding:8px 10px;border-radius:8px;background:#ffffff;border:1px solid #cbd5e1;font-size:12px">
                    <div style="font-weight:800;color:#334155;display:flex;flex-wrap:wrap;align-items:center;gap:5px">
                        <span>#<?= (int)$ur['Ma_Loai_Phong'] ?> · <?= e((string)$ur['Ten_Loai_Phong']) ?></span>
                        <span class="ha-badge" style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;font-size:9.8px;padding:1px 6px"><?= e((string)$urBadge['label_vi']) ?></span>
                        <?php if (empty($ur['_has_structured_beds'])): ?>
                            <span class="ha-badge ha-badge--amber" style="font-size:9.8px;padding:1px 5px"><i class="fa-solid fa-circle-info"></i> Chưa có cấu hình giường</span>
                        <?php endif; ?>
                    </div>
                    <div style="color:#0369a1;margin-top:2px;font-size:11.4px"><i class="fa-solid fa-bed"></i> <?= e((string)$ur['_bed_summary']) ?></div>
                    <div style="color:#64748b;font-size:11.2px;margin-top:2px">
                        <?= e((string)$urBadge['detail_vi']) ?><?= $urArea > 0 ? (' · ' . number_format($urArea, 0) . ' m²') : '' ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- ═══ YÊU CẦU ĐỔI NGÀY LƯU TRÚ ═══ -->
    <section id="reschedule-requests" class="ha-card bo-adm-tab-pane" data-ht-pane="requests" style="border-color:<?= $pendingReschedReqCount > 0 ? '#fcd34d' : '#e2e8f0' ?>;<?= $pendingReschedReqCount > 0 ? 'border-left:3px solid #d97706;' : '' ?>">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title" style="color:#0f172a">
                    <i class="fa-solid fa-calendar-days" style="color:#64748b;margin-right:6px"></i>Yêu cầu đổi ngày lưu trú (<?= count($rescheduleRequests) ?>)
                </h2>
                <p class="ha-card-sub">
                    Hàng đợi xét duyệt yêu cầu thay đổi ngày nhận/trả phòng (hỗ trợ đơn 1 hoặc nhiều hạng phòng). Khi duyệt, hệ thống tự động dịch chuyển tồn phòng nguyên tử, tính lại giá và mở thanh toán phần chênh lệch tăng qua VNPAY.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge <?= $pendingReschedReqCount > 0 ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $pendingReschedReqCount > 0 ? 'fa-clock' : 'fa-circle-check' ?>"></i>
                    Chờ duyệt: <?= $pendingReschedReqCount ?>
                </span>
            </div>
        </div>
        <?php if (!$hasReschedReqTable): ?>
            <div class="ha-empty"><p>Hệ thống yêu cầu đổi ngày lưu trú đang chờ đồng bộ cấu trúc dữ liệu.</p></div>
        <?php elseif (empty($rescheduleRequests)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Chưa có yêu cầu đổi ngày lưu trú nào', 'Khi khách hàng gửi yêu cầu đổi ngày lưu trú cần xét duyệt, danh sách sẽ hiển thị tại đây để nhân viên vận hành và khách sạn xử lý.', 'fa-calendar-days')
                : '<div class="ha-empty"><p>Chưa có yêu cầu đổi ngày lưu trú nào.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:155px">Yêu cầu &amp; Đơn</th>
                        <th>Khách sạn, Phòng &amp; Khách</th>
                        <th style="width:190px">Ngày cũ → Ngày mới</th>
                        <th class="adm-money" style="width:140px">Chênh lệch</th>
                        <th style="width:145px">Trạng thái</th>
                        <th>Lý do &amp; Người xử lý</th>
                        <th class="adm-col-actions" style="width:210px">Xử lý yêu cầu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rescheduleRequests as $dr):
                        $drId   = (int)$dr['Ma_Yeu_Cau_Doi_Ngay'];
                        $drBid  = (int)$dr['Ma_Dat_Phong'];
                        $drSt   = (string)($dr['Trang_Thai'] ?? 'cho_duyet');
                        $drMeta = function_exists('boGetDateChangeRequestStatusMeta') ? boGetDateChangeRequestStatusMeta($drSt) : ['short_label' => $drSt, 'badge_class' => 'ha-badge--slate', 'icon' => 'fa-clock'];
                        $drOldCi = function_exists('admFormatDate') ? admFormatDate((string)$dr['Ngay_Nhan_Cu']) : date('d/m/Y', strtotime((string)$dr['Ngay_Nhan_Cu']));
                        $drOldCo = function_exists('admFormatDate') ? admFormatDate((string)$dr['Ngay_Tra_Cu']) : date('d/m/Y', strtotime((string)$dr['Ngay_Tra_Cu']));
                        $drNewCi = function_exists('admFormatDate') ? admFormatDate((string)$dr['Ngay_Nhan_Moi']) : date('d/m/Y', strtotime((string)$dr['Ngay_Nhan_Moi']));
                        $drNewCo = function_exists('admFormatDate') ? admFormatDate((string)$dr['Ngay_Tra_Moi']) : date('d/m/Y', strtotime((string)$dr['Ngay_Tra_Moi']));
                        $drDiff  = (float)($dr['Chenh_Lech_Tien'] ?? 0);
                        $drDue   = (float)($dr['Con_Thieu_Sau_Doi'] ?? 0);
                        $drOver  = (float)($dr['Tra_Du_Sau_Doi'] ?? 0);
                    ?>
                    <tr>
                        <td>
                            <span class="adm-code-pill">#DN<?= $drId ?> · <?= e((string)$dr['Ma_Don_Dat_Phong']) ?></span>
                            <div style="font-size:11.4px;color:#64748b;margin-top:3px">
                                Đơn #<?= $drBid ?> · <?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$dr['Ngay_Tao'])) : e((string)$dr['Ngay_Tao']) ?>
                            </div>
                        </td>
                        <td>
                            <strong><?= e((string)$dr['Ten_Khach_San']) ?></strong>
                            <div style="font-size:11.6px;color:#334155">
                                <?= e((string)($dr['Room_Summary'] ?: 'Hạng phòng đã đặt')) ?>
                                <?php if ((int)($dr['Room_Types_Count'] ?? 1) > 1): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10px;padding:1px 5px"><?= (int)$dr['Room_Types_Count'] ?> hạng phòng</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:11.5px;color:#475569">
                                <?= e((string)($dr['Ten_Nguoi_Lien_He'] ?: $dr['Ten_Khach_Yeu_Cau'])) ?>
                                <?= !empty($dr['So_Dien_Thoai_Lien_He']) ? (' · ' . e((string)$dr['So_Dien_Thoai_Lien_He'])) : '' ?>
                            </div>
                        </td>
                        <td style="font-size:12px">
                            <div style="color:#64748b"><?= e($drOldCi) ?> → <?= e($drOldCo) ?> (<?= (int)$dr['So_Dem_Cu'] ?>đ)</div>
                            <div style="color:#0064d2;font-weight:800"><?= e($drNewCi) ?> → <?= e($drNewCo) ?> (<?= (int)$dr['So_Dem_Moi'] ?>đ)</div>
                            <?php if ($drSt === 'cho_duyet' && !empty($dr['Han_Xu_Ly'])): ?>
                            <div style="font-size:11px;color:#b45309;font-weight:700"><i class="fa-regular fa-clock"></i> Hạn: <?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$dr['Han_Xu_Ly'])) : e((string)$dr['Han_Xu_Ly']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-money">
                            <strong style="color:<?= $drDiff > 0.01 ? '#b45309' : ($drDiff < -0.01 ? '#047857' : '#475569') ?>">
                                <?= $drDiff > 0.01 ? '+' : '' ?><?= formatPrice($drDiff) ?>
                            </strong>
                            <div style="font-size:11.2px;color:#64748b;font-weight:500">Cũ: <?= formatPrice((float)$dr['Tong_Tien_Cu']) ?></div>
                            <div style="font-size:11.2px;color:#0f172a;font-weight:700">Mới: <?= formatPrice((float)$dr['Tong_Tien_Moi']) ?></div>
                            <?php if ($drDue > 0.01): ?>
                            <div style="font-size:10.8px;color:#b91c1c">Thiếu VNPAY: <?= formatPrice($drDue) ?></div>
                            <?php elseif ($drOver > 0.01): ?>
                            <div style="font-size:10.8px;color:#0369a1">Trả dư: <?= formatPrice($drOver) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="ha-badge <?= e($drMeta['badge_class']) ?>">
                                <i class="fa-solid <?= e($drMeta['icon']) ?>"></i> <?= e($drMeta['short_label']) ?>
                            </span>
                        </td>
                        <td style="font-size:12px;color:#334155;white-space:normal;max-width:250px">
                            <?php if (!empty($dr['Ly_Do_Khach'])): ?>
                            <div><span style="color:#64748b">Khách:</span> <?= e((string)$dr['Ly_Do_Khach']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($dr['Ly_Do_Xu_Ly'])): ?>
                            <div style="margin-top:2px"><strong>Xử lý:</strong> <?= e((string)$dr['Ly_Do_Xu_Ly']) ?></div>
                            <?php endif; ?>
                            <div style="font-size:11.2px;color:#64748b;margin-top:3px">
                                <?php if (!empty($dr['Ten_Nguoi_Xu_Ly'])): ?>
                                    Xử lý bởi: <strong><?= e((string)$dr['Ten_Nguoi_Xu_Ly']) ?></strong>
                                <?php elseif ($drSt === 'het_han'): ?>
                                    Xử lý bởi: <strong>Hệ thống tự động</strong>
                                <?php else: ?>
                                    Chưa có người xử lý
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-col-actions">
                            <?php if ($drSt === 'cho_duyet'): ?>
                            <div style="display:inline-flex;gap:6px;align-items:center;justify-content:flex-end;flex-wrap:wrap">
                                <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#reschedule-requests"
                                      style="display:inline;margin:0"
                                      data-adm-confirm-title="Duyệt &amp; áp dụng đổi ngày #DN<?= $drId ?>"
                                      data-adm-confirm="Duyệt yêu cầu đổi ngày #DN<?= $drId ?> cho đơn <?= e((string)$dr['Ma_Don_Dat_Phong']) ?> sang <?= e($drNewCi) ?> → <?= e($drNewCo) ?>? Hệ thống sẽ dịch chuyển tồn phòng nguyên tử cho toàn bộ hạng phòng và cập nhật công nợ.">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_date_change_request">
                                    <input type="hidden" name="request_id" value="<?= $drId ?>">
                                    <input type="hidden" name="ly_do" value="">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">
                                        <i class="fa-solid fa-check"></i> Duyệt
                                    </button>
                                </form>
                                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-danger"
                                        data-ops-reject-open="1"
                                        data-reject-action="reject_date_change_request"
                                        data-reject-id="<?= $drId ?>"
                                        data-reject-minlen="4"
                                        data-reject-anchor="#reschedule-requests"
                                        data-reject-title="Từ chối yêu cầu đổi ngày #DN<?= $drId ?> (<?= e((string)$dr['Ma_Don_Dat_Phong']) ?>)">
                                    <i class="fa-solid fa-xmark"></i> Từ chối
                                </button>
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

    <!-- ═══ YÊU CẦU GIA HẠN LƯU TRÚ ═══ -->
    <section id="extension-requests" class="ha-card bo-adm-tab-pane" data-ht-pane="requests" style="border-color:<?= $pendingExtReqCount > 0 ? '#bfdbfe' : '#e2e8f0' ?>;<?= $pendingExtReqCount > 0 ? 'border-left:3px solid #0064d2;' : '' ?>">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title" style="color:#0f172a">
                    <i class="fa-solid fa-calendar-plus" style="color:#64748b;margin-right:6px"></i>Yêu cầu gia hạn lưu trú (<?= count($extensionRequests) ?>)
                </h2>
                <p class="ha-card-sub">
                    Theo dõi và xét duyệt các yêu cầu gia hạn ngày trả phòng từ khách hàng. Khi duyệt áp dụng, hệ thống tự động kiểm tra tồn phòng, lịch giá từng đêm, thuế/phí và cập nhật công nợ thanh toán trực tuyến qua VNPay.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="ha-badge <?= $pendingExtReqCount > 0 ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                    <i class="fa-solid <?= $pendingExtReqCount > 0 ? 'fa-clock' : 'fa-circle-check' ?>"></i>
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
                        <th class="adm-money" style="width:130px">Chi phí dự kiến</th>
                        <th style="width:150px">Trạng thái</th>
                        <th>Ghi chú &amp; Người xử lý</th>
                        <th class="adm-col-actions" style="width:210px">Xử lý yêu cầu</th>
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
                            <div style="color:#0064d2;font-weight:700">+<?= (int)$er['So_Dem_Them'] ?> đêm</div>
                        </td>
                        <td class="adm-money">
                            <strong style="color:#0f172a"><?= formatPrice((float)$er['Chi_Phi_Du_Kien']) ?></strong>
                            <div style="font-size:11.2px;color:#64748b;font-weight:500">Tổng đơn: <?= formatPrice((float)$er['Tong_Tien']) ?></div>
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
                            <div style="display:inline-flex;gap:6px;align-items:center;justify-content:flex-end">
                                <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#extension-requests"
                                      style="display:inline;margin:0"
                                      data-adm-confirm="Duyệt và áp dụng gia hạn yêu cầu #YC<?= $erId ?> cho đơn <?= e((string)$er['Ma_Don_Dat_Phong']) ?> (+<?= (int)$er['So_Dem_Them'] ?> đêm đến <?= e($erNew) ?>)? Hệ thống sẽ giữ thêm tồn phòng và cập nhật công nợ thanh toán."
                                      data-adm-confirm-title="Duyệt &amp; áp dụng gia hạn lưu trú">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="approve_extension_request">
                                    <input type="hidden" name="request_id" value="<?= $erId ?>">
                                    <input type="hidden" name="ly_do" value="">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">
                                        <i class="fa-solid fa-check"></i> Duyệt
                                    </button>
                                </form>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-expanded="false" aria-haspopup="menu">
                                        Thêm <i class="fa-solid fa-chevron-down" style="font-size:10px"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <?php if ($erSt === 'cho_duyet'): ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>#extension-requests" style="margin:0">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="mark_extension_approved">
                                            <input type="hidden" name="request_id" value="<?= $erId ?>">
                                            <button type="submit" class="adm-action-menu-item" role="menuitem">
                                                <i class="fa-solid fa-thumbs-up" style="width:14px"></i> Duyệt chờ xử lý
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                        <button type="button" class="adm-action-menu-item adm-action-menu-item--danger" role="menuitem"
                                                data-ops-reject-open="1"
                                                data-reject-action="reject_extension_request"
                                                data-reject-id="<?= $erId ?>"
                                                data-reject-minlen="5"
                                                data-reject-anchor="#extension-requests"
                                                data-reject-title="Từ chối yêu cầu gia hạn #YC<?= $erId ?> (<?= e((string)$er['Ma_Don_Dat_Phong']) ?>)">
                                            <i class="fa-solid fa-xmark" style="width:14px"></i> Từ chối yêu cầu
                                        </button>
                                    </div>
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
    <section id="late-payments" class="ha-card bo-adm-tab-pane" data-ht-pane="holds" style="border-color:#fdba74">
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
                            <?php if (!empty($le['Room_Summary'])): ?>
                            <div style="font-size:11.4px;color:#475569"><?= e((string)$le['Room_Summary']) ?></div>
                            <?php endif; ?>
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
                                <label for="opsLateAcc_<?= (int)$le['Ma_Dat_Phong'] ?>" class="sr-only">Ghi chú tiếp nhận thanh toán muộn đơn #<?= (int)$le['Ma_Dat_Phong'] ?></label>
                                <input id="opsLateAcc_<?= (int)$le['Ma_Dat_Phong'] ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Ghi chú kiểm tra chứng từ..." style="width:160px;padding:5px 8px;font-size:12px">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">Tiếp nhận</button>
                            </form>
                            <?php elseif ($le['Trang_Thai_Xu_Ly'] === 'dang_tiep_nhan'): ?>
                            <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="late_payment_queue_refund">
                                <input type="hidden" name="booking_id" value="<?= (int)$le['Ma_Dat_Phong'] ?>">
                                <label for="opsLateRef_<?= (int)$le['Ma_Dat_Phong'] ?>" class="sr-only">Lý do chuyển hoàn tiền đơn #<?= (int)$le['Ma_Dat_Phong'] ?></label>
                                <input id="opsLateRef_<?= (int)$le['Ma_Dat_Phong'] ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Lý do chuyển hoàn tiền..." style="width:160px;padding:5px 8px;font-size:12px">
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
    <section id="support-history" class="ha-card bo-adm-tab-pane" data-ht-pane="tools">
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
                        <th class="adm-money">Chênh lệch</th>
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
                            <div style="color:#0064d2;font-weight:600">Sau: <?= e($newRng) ?></div>
                        </td>
                        <td class="adm-money"><?= formatPrice((float)$h['Chenh_Lech_Tien']) ?></td>
                        <td style="font-size:12.3px"><?= e(function_exists('formatEmbeddedIsoDatesToVn') ? formatEmbeddedIsoDatesToVn((string)$h['Ly_Do']) : (string)$h['Ly_Do']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Reusable CSP-safe Reject Request Modal (Date-change & Extension requests) -->
    <div class="ha-modal-backdrop" id="opsRejectRequestModal" role="dialog" aria-modal="true" aria-labelledby="opsRejectModalTitle">
        <div class="ha-modal">
            <div class="ha-modal-head">
                <h3 id="opsRejectModalTitle">Từ chối yêu cầu</h3>
                <button type="button" class="ha-modal-close" data-ha-modal-close="opsRejectRequestModal" aria-label="Đóng">&times;</button>
            </div>
            <form method="POST" id="opsRejectRequestForm" action="<?= BASE_URL ?>admin/ho-tro-don/<?= e($formQuerySuffix) ?>">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" id="opsRejectActionInput" value="">
                <input type="hidden" name="request_id" id="opsRejectIdInput" value="0">
                <div class="ha-modal-body" style="display:flex;flex-direction:column;gap:10px">
                    <p style="margin:0;font-size:13px;color:#475569">
                        Đơn đặt phòng và tồn phòng gốc sẽ được giữ nguyên sau khi từ chối. Vui lòng ghi rõ lý do gửi khách hàng.
                    </p>
                    <div>
                        <label class="ha-label" for="opsRejectReasonInput">Lý do từ chối *</label>
                        <textarea id="opsRejectReasonInput" name="ly_do" rows="3" required minlength="4" maxlength="300" class="ha-textarea" placeholder="Nhập lý do từ chối cụ thể..."></textarea>
                    </div>
                </div>
                <div class="ha-modal-foot">
                    <button type="button" class="ha-btn ha-btn--soft" data-ha-modal-close="opsRejectRequestModal">Hủy</button>
                    <button type="submit" class="ha-btn ha-btn--soft-danger"><i class="fa-solid fa-xmark"></i> Xác nhận từ chối</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var baseAction = <?= json_encode(BASE_URL . 'admin/ho-tro-don/' . $formQuerySuffix, JSON_UNESCAPED_SLASHES) ?>;
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-ops-reject-open]');
        if (!btn) return;
        var form = document.getElementById('opsRejectRequestForm');
        var actInp = document.getElementById('opsRejectActionInput');
        var idInp = document.getElementById('opsRejectIdInput');
        var reasonInp = document.getElementById('opsRejectReasonInput');
        var titleEl = document.getElementById('opsRejectModalTitle');
        if (!form || !actInp || !idInp || !reasonInp) return;

        actInp.value = btn.getAttribute('data-reject-action') || '';
        idInp.value = btn.getAttribute('data-reject-id') || '0';
        var minLen = parseInt(btn.getAttribute('data-reject-minlen') || '4', 10) || 4;
        reasonInp.minLength = minLen;
        reasonInp.value = '';
        var anchor = btn.getAttribute('data-reject-anchor') || '';
        form.setAttribute('action', baseAction + anchor);
        if (titleEl) titleEl.textContent = btn.getAttribute('data-reject-title') || 'Từ chối yêu cầu';

        if (typeof window.haOpenModal === 'function') {
            window.haOpenModal('opsRejectRequestModal');
        } else {
            var m = document.getElementById('opsRejectRequestModal');
            if (m) m.classList.add('is-open');
        }
        setTimeout(function () { reasonInp.focus(); }, 60);
    });

    // Chuyển 4 Sheet độc lập trên trang Hỗ trợ đơn (tự động mở đúng Sheet theo anchor URL)
    var htTabs = document.getElementById('htSheetTabs');
    if (htTabs) {
        var htBtns  = htTabs.querySelectorAll('[data-ht-sheet]');
        var htPanes = document.querySelectorAll('[data-ht-pane]');
        function openHtSheet(name) {
            htBtns.forEach(function (b) {
                var active = b.getAttribute('data-ht-sheet') === name;
                b.classList.toggle('is-active', active);
                b.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            htPanes.forEach(function (p) {
                p.classList.toggle('is-active', p.getAttribute('data-ht-pane') === name);
            });
        }
        htBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                openHtSheet(btn.getAttribute('data-ht-sheet'));
            });
        });
        var hashMap = {
            '#reschedule-requests': 'requests',
            '#extension-requests': 'requests',
            '#controlled-hold-panel': 'holds',
            '#late-payments': 'holds',
            '#multi-room-combo-helper': 'tools',
            '#support-history': 'tools'
        };
        document.addEventListener('click', function (ev) {
            var a = ev.target.closest('a[href^="#"]');
            if (!a) return;
            var h = a.getAttribute('href');
            if (hashMap[h]) {
                openHtSheet(hashMap[h]);
            }
        });
        if (window.location.hash && hashMap[window.location.hash]) {
            openHtSheet(hashMap[window.location.hash]);
        }
    }
})();
</script>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
