<?php
/**
 * admin/kiem-duyet-khach-san/index.php
 * [BC159] Quản lý Đối tác (Nhóm 9 Hình 5.28) & Kiểm duyệt Khách sạn Đối tác (Admin v2).
 * Phục vụ đồng thời Nhân viên vận hành (operator) và Quản trị viên Tổng (admin) với phân quyền thao tác chặt chẽ:
 * - Operator & Admin Tổng: xem Danh sách đối tác, hồ sơ pháp lý, khách sạn quản lý, hợp đồng, hoa hồng; thẩm định yêu cầu hợp tác (Đang xác minh / Cần bổ sung); kiểm duyệt khách sạn.
 * - Chỉ Admin Tổng (isAdmin()): Duyệt cấp quyền / Từ chối hồ sơ hợp tác mới (YEU_CAU_HOP_TAC) và Kích hoạt / Tạm khóa hồ sơ đối tác (DOITAC). Operator gửi POST sẽ bị chặn HTTP 403.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-moderation-functions.php';
require_once __DIR__ . '/../../includes/partner-onboarding-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireOperatorOrAdmin();

$db           = (new Database())->getConnection();
$reviewerId   = currentUserId();
$reviewerRole = currentUserRole();
$isStrictAdm  = isAdmin();
$csrf         = generateCsrfToken();

$actionSuccess = '';
$actionError   = '';
$activeTab     = trim((string)($_GET['tab'] ?? 'partners'));
if (!in_array($activeTab, ['partners', 'applications', 'hotels'], true)) {
    $activeTab = 'partners';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $postAction = trim((string)($_POST['form_action'] ?? 'moderate_hotel'));
        if ($postAction === 'toggle_partner_status') {
            $activeTab = 'partners';
            // [BC159 / SEC] Chặn tuyệt đối Operator kích hoạt/tạm khóa đối tác
            if (!$isStrictAdm) {
                http_response_code(403);
                $actionError = 'Chỉ Quản trị viên Tổng (Admin Tổng) mới có quyền kích hoạt hoặc tạm khóa tài khoản đối tác.';
            } else {
                $partnerId = (int)($_POST['ma_doi_tac'] ?? 0);
                $targetSt  = trim((string)($_POST['target_partner_status'] ?? ''));
                $reason    = trim((string)($_POST['ly_do'] ?? ''));
                if ($partnerId <= 0 || !in_array($targetSt, ['active', 'inactive'], true)) {
                    http_response_code(400);
                    $actionError = 'Thông tin đối tác hoặc trạng thái đích không hợp lệ.';
                } elseif (mb_strlen($reason, 'UTF-8') < 5) {
                    http_response_code(400);
                    $actionError = 'Vui lòng nhập lý do điều chỉnh trạng thái đối tác (tối thiểu 5 ký tự).';
                } else {
                    try {
                        $db->beginTransaction();
                        $stLock = $db->prepare('SELECT Ma_Doi_Tac, Ten_Doi_Tac, Trang_Thai, Ghi_Chu FROM DOITAC WHERE Ma_Doi_Tac = :id LIMIT 1 FOR UPDATE');
                        $stLock->execute([':id' => $partnerId]);
                        $ptRow = $stLock->fetch(PDO::FETCH_ASSOC);
                        if (!$ptRow) {
                            $db->rollBack();
                            http_response_code(404);
                            $actionError = 'Không tìm thấy hồ sơ đối tác #' . $partnerId . '.';
                        } elseif ((string)$ptRow['Trang_Thai'] === $targetSt) {
                            $db->rollBack();
                            http_response_code(409);
                            $actionError = 'Đối tác #' . $partnerId . ' đã ở trạng thái này trước đó.';
                        } else {
                            $auditLine = '[' . date('d/m/Y H:i') . ' · Admin #' . $reviewerId . ' · ' . ($targetSt === 'active' ? 'Kích hoạt' : 'Tạm ngưng') . '] ' . mb_substr($reason, 0, 200, 'UTF-8');
                            $prevNote  = trim((string)($ptRow['Ghi_Chu'] ?? ''));
                            $newNote   = mb_substr(($prevNote !== '' ? ($prevNote . "\n") : '') . $auditLine, 0, 1000, 'UTF-8');
                            if ($targetSt === 'inactive') {
                                $db->prepare("UPDATE DOITAC SET Trang_Thai = 'inactive', Duoc_Phep_Nhan_Booking = 0, Ghi_Chu = :gc WHERE Ma_Doi_Tac = :id")
                                   ->execute([':gc' => $newNote, ':id' => $partnerId]);
                            } else {
                                $db->prepare("UPDATE DOITAC SET Trang_Thai = 'active', Ghi_Chu = :gc WHERE Ma_Doi_Tac = :id")
                                   ->execute([':gc' => $newNote, ':id' => $partnerId]);
                            }
                            $db->commit();
                            if (function_exists('boInvalidateAiCache')) {
                                boInvalidateAiCache('all');
                            }
                            $actionSuccess = 'Đã cập nhật trạng thái đối tác #' . $partnerId . ' (' . (string)$ptRow['Ten_Doi_Tac'] . ') sang ' . ($targetSt === 'active' ? 'Đang hoạt động' : 'Tạm ngưng') . '.';
                        }
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        http_response_code(500);
                        $actionError = 'Lỗi hệ thống khi cập nhật trạng thái đối tác.';
                    }
                }
            }
        } elseif ($postAction === 'update_partner_verification_note') {
            $activeTab = 'partners';
            // [BC163 / SEC] Chỉ Admin Tổng được phép chỉnh sửa Căn cứ hợp tác & Ghi chú xác minh đối tác (có Audit Log)
            if (!$isStrictAdm) {
                http_response_code(403);
                $actionError = 'Chỉ Quản trị viên Tổng (Admin Tổng) mới có quyền chỉnh sửa căn cứ hợp tác và ghi chú xác minh đối tác.';
            } else {
                $partnerId = (int)($_POST['ma_doi_tac'] ?? 0);
                $newBasis  = trim((string)($_POST['can_cu_hop_tac'] ?? ''));
                $newNoteIn = trim((string)($_POST['ghi_chu_xac_minh'] ?? ($_POST['ghi_chu'] ?? '')));
                $auditWhy  = trim((string)($_POST['ly_do'] ?? ''));

                if ($partnerId <= 0) {
                    http_response_code(400);
                    $actionError = 'Mã đối tác không hợp lệ.';
                } elseif (mb_strlen($newBasis, 'UTF-8') < 5 || mb_strlen($newBasis, 'UTF-8') > 255) {
                    http_response_code(400);
                    $actionError = 'Căn cứ hợp tác bắt buộc từ 5 đến 255 ký tự tiếng Việt chuẩn UTF-8.';
                } elseif (strpos($newBasis, '?') !== false || strpos($newNoteIn, '?') !== false) {
                    http_response_code(400);
                    $actionError = 'Nội dung căn cứ hợp tác / ghi chú xác minh không được chứa ký tự lỗi mã hóa "?". Vui lòng nhập chính xác văn bản gốc.';
                } elseif (mb_strlen($auditWhy, 'UTF-8') < 5 || mb_strlen($auditWhy, 'UTF-8') > 255) {
                    http_response_code(400);
                    $actionError = 'Vui lòng nhập lý do cập nhật căn cứ xác minh (tối thiểu 5 ký tự) để lưu nhật ký kiểm toán.';
                } else {
                    try {
                        $db->beginTransaction();
                        $stLock = $db->prepare('
                            SELECT Ma_Doi_Tac, Ten_Doi_Tac, So_Hop_Dong, Trang_Thai_Xac_Minh,
                                   Duoc_Phep_Nhan_Booking, Can_Cu_Hop_Tac, Ghi_Chu
                            FROM   DOITAC
                            WHERE  Ma_Doi_Tac = :id
                            LIMIT  1
                            FOR UPDATE
                        ');
                        $stLock->execute([':id' => $partnerId]);
                        $ptRow = $stLock->fetch(PDO::FETCH_ASSOC);
                        if (!$ptRow) {
                            $db->rollBack();
                            http_response_code(404);
                            $actionError = 'Không tìm thấy hồ sơ đối tác #' . $partnerId . '.';
                        } else {
                            $stHid = $db->prepare('SELECT Ma_Khach_San FROM KHACHSAN WHERE Ma_Doi_Tac = :id ORDER BY Ma_Khach_San ASC LIMIT 1');
                            $stHid->execute([':id' => $partnerId]);
                            $linkedHid = (int)($stHid->fetchColumn() ?: 0);

                            $auditLine = '[' . date('d/m/Y H:i') . ' · Admin #' . $reviewerId . ' · Cập nhật căn cứ] ' . mb_substr($auditWhy, 0, 180, 'UTF-8');
                            $mergedNote = $newNoteIn !== ''
                                ? mb_substr($newNoteIn . "\n" . $auditLine, 0, 1000, 'UTF-8')
                                : mb_substr((trim((string)($ptRow['Ghi_Chu'] ?? '')) !== '' ? (trim((string)$ptRow['Ghi_Chu']) . "\n") : '') . $auditLine, 0, 1000, 'UTF-8');

                            $db->prepare('UPDATE DOITAC SET Can_Cu_Hop_Tac = :ccht, Ghi_Chu = :gc WHERE Ma_Doi_Tac = :id')
                               ->execute([
                                   ':ccht' => $newBasis,
                                   ':gc'   => $mergedNote,
                                   ':id'   => $partnerId,
                               ]);

                            $verifyState = (string)($ptRow['Trang_Thai_Xac_Minh'] ?: 'chua_xac_minh');
                            $auditNoteDb = mb_substr(
                                'Cập nhật căn cứ đối tác #' . $partnerId . ' | Lý do: ' . $auditWhy,
                                0,
                                255,
                                'UTF-8'
                            );
                            $db->prepare('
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
                            ')->execute([
                                ':hid'     => $linkedHid,
                                ':dtid'    => $partnerId,
                                ':act'     => 'update_partner_verification_note',
                                ':st_pre'  => $verifyState,
                                ':st_post' => $verifyState,
                                ':shd'     => $ptRow['So_Hop_Dong'] ?? null,
                                ':ccht'    => $newBasis,
                                ':dpnb'    => (int)($ptRow['Duoc_Phep_Nhan_Booking'] ?? 0),
                                ':uid'     => $reviewerId,
                                ':role'    => $reviewerRole,
                                ':note'    => $auditNoteDb,
                            ]);

                            $db->commit();
                            if (function_exists('boInvalidateAiCache')) {
                                boInvalidateAiCache('all');
                            }
                            $actionSuccess = 'Đã cập nhật căn cứ hợp tác & ghi chú xác minh cho đối tác #' . $partnerId . ' (' . (string)$ptRow['Ten_Doi_Tac'] . ') và ghi nhận nhật ký kiểm toán.';
                        }
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        http_response_code(500);
                        $actionError = 'Lỗi hệ thống khi lưu căn cứ hợp tác và nhật ký xác minh đối tác.';
                    }
                }
            }
        } elseif ($postAction === 'process_partner_application') {
            $activeTab = 'applications';
            $res = processPartnerApplication(
                $db,
                $reviewerId,
                $reviewerRole,
                (int)($_POST['req_id'] ?? 0),
                trim((string)($_POST['target_status'] ?? '')),
                trim((string)($_POST['feedback'] ?? '')),
                false
            );
            if (!empty($res['success'])) {
                $actionSuccess = (string)$res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = (string)($res['message'] ?? 'Không thể xử lý hồ sơ hợp tác.');
            }
        } else {
            $activeTab = 'hotels';
            $res = moderatePartnerHotel($db, $reviewerId, $reviewerRole, $_POST);
            if (!empty($res['success'])) {
                $actionSuccess = (string)$res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = (string)($res['message'] ?? 'Không thể xử lý yêu cầu kiểm duyệt.');
            }
        }
    }
}

// ── TỔNG HỢP CHỈ SỐ MẠNG LƯỚI ĐỐI TÁC & KIỂM DUYỆT (REAL SQL — HÌNH 5.28) ──
$netStats = [
    'partners_total'      => 0,
    'partners_active'     => 0,
    'partners_inactive'   => 0,
    'partners_verified'   => 0,
    'hotels_total'        => 0,
    'hotels_active_pub'   => 0,
    'hotels_pending'      => 0,
    'hotels_reference'    => 0,
    'hotels_inactive'     => 0,
    'apps_total'          => 0,
    'apps_open'           => 0,
    'contracts_active'    => 0,
    'contracts_total'     => 0,
    'commission_hotels'   => 0,
];
try {
    $pAgg = $db->query("
        SELECT COUNT(*) AS tot,
               SUM(CASE WHEN Trang_Thai = 'active' THEN 1 ELSE 0 END) AS act,
               SUM(CASE WHEN Trang_Thai <> 'active' THEN 1 ELSE 0 END) AS inact,
               SUM(CASE WHEN Trang_Thai_Xac_Minh = 'da_xac_minh' THEN 1 ELSE 0 END) AS ver
        FROM DOITAC
    ")->fetch(PDO::FETCH_ASSOC);
    $netStats['partners_total']    = (int)($pAgg['tot'] ?? 0);
    $netStats['partners_active']   = (int)($pAgg['act'] ?? 0);
    $netStats['partners_inactive'] = (int)($pAgg['inact'] ?? 0);
    $netStats['partners_verified'] = (int)($pAgg['ver'] ?? 0);

    $hAgg = $db->query("
        SELECT COUNT(*) AS tot,
               SUM(CASE WHEN Trang_Thai = 'active' AND COALESCE(An_Danh_Muc_Chinh,0)=0 THEN 1 ELSE 0 END) AS act_pub,
               SUM(CASE WHEN Trang_Thai = 'pending' THEN 1 ELSE 0 END) AS pend,
               SUM(CASE WHEN Trang_Thai = 'reference' THEN 1 ELSE 0 END) AS ref_cnt,
               SUM(CASE WHEN Trang_Thai = 'inactive' THEN 1 ELSE 0 END) AS inact
        FROM KHACHSAN
    ")->fetch(PDO::FETCH_ASSOC);
    $netStats['hotels_total']      = (int)($hAgg['tot'] ?? 0);
    $netStats['hotels_active_pub'] = (int)($hAgg['act_pub'] ?? 0);
    $netStats['hotels_pending']    = (int)($hAgg['pend'] ?? 0);
    $netStats['hotels_reference']  = (int)($hAgg['ref_cnt'] ?? 0);
    $netStats['hotels_inactive']   = (int)($hAgg['inact'] ?? 0);

    $aAgg = $db->query("
        SELECT COUNT(*) AS tot,
               SUM(CASE WHEN Trang_Thai IN ('moi_tiep_nhan','dang_xac_minh','can_bo_sung') THEN 1 ELSE 0 END) AS open_cnt
        FROM YEU_CAU_HOP_TAC
    ")->fetch(PDO::FETCH_ASSOC);
    $netStats['apps_total'] = (int)($aAgg['tot'] ?? 0);
    $netStats['apps_open']  = (int)($aAgg['open_cnt'] ?? 0);

    $cAgg = $db->query("
        SELECT COUNT(*) AS tot,
               SUM(CASE WHEN Trang_Thai_Hop_Dong = 'da_xac_minh' THEN 1 ELSE 0 END) AS eff
        FROM HOP_DONG_DOI_TAC
    ")->fetch(PDO::FETCH_ASSOC);
    $netStats['contracts_total']  = (int)($cAgg['tot'] ?? 0);
    $netStats['contracts_active'] = (int)($cAgg['eff'] ?? 0);

    $netStats['commission_hotels'] = (int)$db->query("SELECT COUNT(DISTINCT Ma_Khach_San) FROM CAU_HINH_HOA_HONG WHERE Trang_Thai = 'active'")->fetchColumn();
} catch (Throwable $e) {
}
$activeRatioPct = $netStats['partners_total'] > 0
    ? round(($netStats['partners_active'] / $netStats['partners_total']) * 100, 1)
    : 0.0;

// ── TAB 1: DANH SÁCH ĐỐI TÁC (HÌNH 5.28) ──
$partnerQ      = trim((string)($_GET['pq'] ?? ''));
$partnerStatus = trim((string)($_GET['pstatus'] ?? ''));
$partnerVerify = trim((string)($_GET['pverify'] ?? ''));
$partners      = [];
$partnerHotelsMap = [];
$partnerCommissionMap = [];
$partnerContractMap   = [];

if ($activeTab === 'partners') {
    $pWhere  = ['1=1'];
    $pParams = [];
    if ($partnerQ !== '') {
        $pWhere[] = '(d.Ten_Doi_Tac LIKE :pq1 OR COALESCE(d.Ten_Cong_Ty,"") LIKE :pq2 OR COALESCE(d.Ma_So_Thue,"") LIKE :pq3 OR COALESCE(u.Ho_Ten,"") LIKE :pq4 OR COALESCE(u.Email,"") LIKE :pq5 OR COALESCE(u.So_Dien_Thoai,"") LIKE :pq6)';
        $pLike = '%' . $partnerQ . '%';
        $pParams[':pq1'] = $pLike;
        $pParams[':pq2'] = $pLike;
        $pParams[':pq3'] = $pLike;
        $pParams[':pq4'] = $pLike;
        $pParams[':pq5'] = $pLike;
        $pParams[':pq6'] = $pLike;
    }
    if (in_array($partnerStatus, ['active', 'inactive'], true)) {
        $pWhere[] = 'd.Trang_Thai = :pst';
        $pParams[':pst'] = $partnerStatus;
    }
    if (in_array($partnerVerify, ['da_xac_minh', 'cho_duyet', 'chua_xac_minh', 'tu_choi'], true)) {
        $pWhere[] = 'd.Trang_Thai_Xac_Minh = :pver';
        $pParams[':pver'] = $partnerVerify;
    }

    $stPt = $db->prepare("
        SELECT d.*,
               u.Ho_Ten AS User_Ho_Ten, u.Email AS User_Email, u.So_Dien_Thoai AS User_SDT,
               u.Vai_Tro AS User_Vai_Tro, u.Trang_Thai AS User_Trang_Thai,
               adm.Ho_Ten AS Ten_Nguoi_Duyet
        FROM DOITAC d
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = d.Ma_Nguoi_Dung
        LEFT JOIN NGUOIDUNG adm ON adm.Ma_Nguoi_Dung = d.Nguoi_Duyet
        WHERE " . implode(' AND ', $pWhere) . "
        ORDER BY FIELD(d.Trang_Thai,'active','inactive'), d.Ma_Doi_Tac DESC
    ");
    $stPt->execute($pParams);
    $partners = $stPt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($partners)) {
        $dtIds = array_map(static fn($r) => (int)$r['Ma_Doi_Tac'], $partners);
        $dtIn  = implode(',', $dtIds);

        // Khách sạn trực thuộc từng đối tác
        $stPH = $db->query("
            SELECT k.Ma_Khach_San, k.Ma_Doi_Tac, k.Ten_Khach_San, k.Trang_Thai, COALESCE(k.An_Danh_Muc_Chinh,0) AS An_Danh_Muc_Chinh,
                   tt.Ten_Tinh_Thanh
            FROM KHACHSAN k
            LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
            WHERE k.Ma_Doi_Tac IN ({$dtIn})
            ORDER BY k.Ma_Khach_San ASC
        ");
        $allManagedHids = [];
        foreach ($stPH->fetchAll(PDO::FETCH_ASSOC) as $hr) {
            $partnerHotelsMap[(int)$hr['Ma_Doi_Tac']][] = $hr;
            $allManagedHids[] = (int)$hr['Ma_Khach_San'];
        }

        // Tỷ lệ hoa hồng hiệu lực mới nhất theo từng KS của đối tác
        if (!empty($allManagedHids)) {
            $hidIn = implode(',', array_unique($allManagedHids));
            $stComm = $db->query("
                SELECT ch.Ma_Khach_San, ch.Ty_Le_Phan_Tram, ch.Ngay_Hieu_Luc
                FROM CAU_HINH_HOA_HONG ch
                WHERE ch.Ma_Khach_San IN ({$hidIn}) AND ch.Trang_Thai = 'active'
                ORDER BY ch.Ngay_Hieu_Luc DESC, ch.Ma_Cau_Hinh DESC
            ");
            foreach ($stComm->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                $chHid = (int)$cr['Ma_Khach_San'];
                if (!isset($partnerCommissionMap[$chHid])) {
                    $partnerCommissionMap[$chHid] = $cr;
                }
            }
        }

        // Hợp đồng mới nhất theo từng đối tác
        $stHD = $db->query("
            SELECT Ma_Hop_Dong, Ma_Doi_Tac, So_Hop_Dong, Trang_Thai_Hop_Dong, Ty_Le_Hoa_Hong, Ngay_Bat_Dau, Ngay_Ket_Thuc
            FROM HOP_DONG_DOI_TAC
            WHERE Ma_Doi_Tac IN ({$dtIn})
            ORDER BY Ma_Hop_Dong DESC
        ");
        foreach ($stHD->fetchAll(PDO::FETCH_ASSOC) as $hdRow) {
            $did = (int)$hdRow['Ma_Doi_Tac'];
            if (!isset($partnerContractMap[$did])) {
                $partnerContractMap[$did] = $hdRow;
            }
        }
    }
}

// ── TAB 2: YÊU CẦU HỢP TÁC MỚI ──
$appStatusFilter = trim((string)($_GET['app_status'] ?? ''));
$appSearchQ      = trim((string)($_GET['aq'] ?? ''));
$applications    = [];
$appHistory      = [];
if ($activeTab === 'applications') {
    $allApps = getPartnerApplicationsList($db, $appStatusFilter);
    if ($appSearchQ !== '') {
        $needle = mb_strtolower($appSearchQ, 'UTF-8');
        $applications = array_values(array_filter($allApps, static function (array $a) use ($needle): bool {
            $hay = mb_strtolower(implode(' ', [
                (string)($a['Ma_Ho_So'] ?? ''),
                (string)($a['Ten_Khach_San'] ?? ''),
                (string)($a['Ten_Phap_Nhan'] ?? ''),
                (string)($a['Ten_Nguoi_Dai_Dien'] ?? ''),
                (string)($a['Email'] ?? ''),
                (string)($a['So_Dien_Thoai'] ?? ''),
            ]), 'UTF-8');
            return mb_strpos($hay, $needle, 0, 'UTF-8') !== false;
        }));
    } else {
        $applications = $allApps;
    }
    $appHistory = getPartnerApplicationHistory($db, 0, 20);
}

// ── TAB 3: KIỂM DUYỆT KHÁCH SẠN ──
$statusFilter   = trim((string)($_GET['status'] ?? 'pending'));
if (!in_array($statusFilter, ['', 'pending', 'reference', 'active', 'inactive'], true)) {
    $statusFilter = 'pending';
}
$hotelSearchQ   = trim((string)($_GET['q'] ?? ''));
$hotelProvince  = (int)($_GET['province_id'] ?? 0);
$hotels         = [];
$modCoverMap    = [];
$history        = [];
$provincesList  = [];
if ($activeTab === 'hotels') {
    $provincesList = $db->query("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh FROM TINH_THANH WHERE Trang_Thai = 'active' ORDER BY Ten_Tinh_Thanh ASC")->fetchAll(PDO::FETCH_ASSOC);
    $allModHotels  = getHotelsForModeration($db, $statusFilter);
    $hotels = array_values(array_filter($allModHotels, static function (array $h) use ($hotelSearchQ, $hotelProvince): bool {
        if ($hotelProvince > 0 && (int)($h['Ma_Tinh_Thanh'] ?? 0) !== $hotelProvince) {
            return false;
        }
        if ($hotelSearchQ !== '') {
            $needle = mb_strtolower($hotelSearchQ, 'UTF-8');
            $hay = mb_strtolower(implode(' ', [
                '#' . (int)$h['Ma_Khach_San'],
                (string)($h['Ten_Khach_San'] ?? ''),
                (string)($h['Dia_Chi'] ?? ''),
                (string)($h['Ten_Tinh_Thanh'] ?? ''),
                (string)($h['Ten_Doi_Tac'] ?? ''),
            ]), 'UTF-8');
            if (mb_strpos($hay, $needle, 0, 'UTF-8') === false) {
                return false;
            }
        }
        return true;
    }));
    $modCoverMap = getHotelCoverImageMap($db, array_map(static fn($r) => (int)$r['Ma_Khach_San'], $hotels));
    $history     = getHotelModerationHistory($db, 0, 25);
}

$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($reviewerRole) : 'Vận hành';
$pageTitle = 'Quản lý đối tác & Kiểm duyệt khách sạn – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ COMPACT PAGE HEADER (Đã bỏ hộp adm-hero-dark lặp số liệu với dải KPI) ═══ -->
    <section class="ha-page-hero">
        <div style="min-width:0;flex:1 1 360px">
            <span class="ha-eyebrow"><i class="fa-solid fa-handshake"></i> QUẢN LÝ ĐỐI TÁC &amp; KIỂM DUYỆT CƠ SỞ LƯU TRÚ</span>
            <h1>Quản lý Đối tác &amp; Kiểm duyệt Khách sạn</h1>
            <p>
                Tài khoản: <strong><?= e(currentUserName()) ?></strong> (<?= e($roleLabel) ?>) ·
                Danh bạ đối tác (<?= number_format($netStats['partners_active']) ?> hoạt động · <?= number_format($netStats['partners_inactive']) ?> tạm ngưng), hồ sơ pháp lý, hợp đồng, hoa hồng và thẩm định mở bán.
            </p>
        </div>
        <div class="adm-hero-right">
            <div class="adm-hero-actions">
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="ha-btn ha-btn--primary ha-btn--sm">
                    <i class="fa-solid fa-file-contract"></i> Hợp đồng hợp tác &amp; PDF
                </a>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-percent"></i> Hoa hồng
                </a>
                <?php if (canManageInventory()): ?>
                <a href="<?= BASE_URL ?>admin/khach-san/" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-hotel"></i> Danh sách <?= number_format($netStats['hotels_total']) ?> KS
                </a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                    <i class="fa-solid fa-arrow-left"></i> Tổng quan
                </a>
            </div>
        </div>
    </section>

    <!-- ═══ 4 CHỈ SỐ TỔNG QUAN (THẺ TRẮNG TRUNG TÍNH, 0 LẶP) ═══ -->
    <section class="adm-stat-strip-4" aria-label="Tổng quan đối tác và kiểm duyệt">
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Tổng cơ sở lưu trú</span><span class="adm-stat-ico"><i class="fa-solid fa-hotel"></i></span></div>
            <div class="adm-stat-val"><?= number_format($netStats['hotels_total']) ?></div>
            <div class="adm-stat-sub"><?= $netStats['hotels_active_pub'] ?> mở bán công khai · <?= $netStats['hotels_pending'] ?> chờ duyệt</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Đối tác đã xác minh</span><span class="adm-stat-ico"><i class="fa-solid fa-building-user"></i></span></div>
            <div class="adm-stat-val"><?= number_format($netStats['partners_verified']) ?> <span style="font-size:14px;font-weight:600;color:#64748b">/ <?= number_format($netStats['partners_total']) ?></span></div>
            <div class="adm-stat-sub">Hoạt động: <?= number_format($netStats['partners_active']) ?> (<?= number_format($activeRatioPct, 1) ?>%)</div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Hợp đồng &amp; Hoa hồng</span><span class="adm-stat-ico"><i class="fa-solid fa-file-contract"></i></span></div>
            <div class="adm-stat-val"><?= number_format($netStats['contracts_active']) ?> <span style="font-size:14px;font-weight:600;color:#64748b">HĐ hiệu lực</span></div>
            <div class="adm-stat-sub"><?= $netStats['commission_hotels'] ?> KS đã cấu hình tỷ lệ hoa hồng</div>
        </div>
        <div class="adm-stat-card<?= ($netStats['hotels_pending'] + $netStats['apps_open']) > 0 ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Hàng đợi kiểm duyệt</span><span class="adm-stat-ico"><i class="fa-solid fa-clipboard-check"></i></span></div>
            <div class="adm-stat-val"><?= number_format($netStats['hotels_pending'] + $netStats['apps_open']) ?></div>
            <div class="adm-stat-sub"><?= $netStats['apps_open'] ?> hồ sơ hợp tác · <?= $netStats['hotels_pending'] ?> KS chờ duyệt</div>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><?= e($actionSuccess) ?></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><?= e($actionError) ?></div><?php endif; ?>
    <?php endif; ?>

    <!-- ═══ 3 TAB CHUYỂN ĐỔI NGHIỆP VỤ ═══ -->
    <div class="ha-tabs">
        <a href="?tab=partners" class="ha-tab-btn <?= $activeTab === 'partners' ? 'is-active' : '' ?>">
            <i class="fa-solid fa-building-user"></i> Danh sách đối tác (<?= $netStats['partners_total'] ?>)
        </a>
        <a href="?tab=applications" class="ha-tab-btn <?= $activeTab === 'applications' ? 'is-active' : '' ?>">
            <i class="fa-solid fa-file-signature"></i> Yêu cầu hợp tác mới (<?= $netStats['apps_total'] ?>)
        </a>
        <a href="?tab=hotels&amp;status=pending" class="ha-tab-btn <?= $activeTab === 'hotels' ? 'is-active' : '' ?>">
            <i class="fa-solid fa-hotel"></i> Kiểm duyệt khách sạn (<?= $netStats['hotels_pending'] ?> chờ duyệt)
        </a>
    </div>

    <?php if ($activeTab === 'partners'): ?>
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- TAB 1: DANH SÁCH ĐỐI TÁC (NHÓM 9 HÌNH 5.28)                         -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <section class="ha-card ha-card--tight">
        <div style="font-size:12.5px;font-weight:800;color:#334155;margin-bottom:8px">
            <i class="fa-solid fa-filter" style="color:#2563eb"></i> Lọc dữ liệu đối tác
        </div>
        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-filter-bar adm-filter-bar--4">
            <input type="hidden" name="tab" value="partners">
            <div class="adm-filter-field">
                <label class="ha-label" for="kdPartnerQ">Từ khóa</label>
                <input id="kdPartnerQ" type="text" name="pq" class="ha-input" value="<?= e($partnerQ) ?>" placeholder="Tên đối tác, pháp nhân, MST, email, SĐT...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="kdPartnerStatus">Trạng thái hoạt động</label>
                <select id="kdPartnerStatus" name="pstatus" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active" <?= $partnerStatus === 'active' ? 'selected' : '' ?>>Đang hoạt động</option>
                    <option value="inactive" <?= $partnerStatus === 'inactive' ? 'selected' : '' ?>>Tạm ngưng</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="kdPartnerVerify">Xác minh pháp lý</label>
                <select id="kdPartnerVerify" name="pverify" class="ha-select">
                    <option value="">Tất cả mức xác minh</option>
                    <option value="da_xac_minh" <?= $partnerVerify === 'da_xac_minh' ? 'selected' : '' ?>>Đã xác minh</option>
                    <option value="cho_duyet" <?= $partnerVerify === 'cho_duyet' ? 'selected' : '' ?>>Chờ duyệt</option>
                    <option value="chua_xac_minh" <?= $partnerVerify === 'chua_xac_minh' ? 'selected' : '' ?>>Chưa xác minh</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc dữ liệu</button>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=partners" class="ha-btn ha-btn--soft">Làm mới</a>
            </div>
        </form>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-address-book" style="color:#2563eb"></i> Danh sách đối tác hệ thống</h2>
                <p class="ha-card-sub">
                    Thông tin pháp nhân, liên hệ, số khách sạn quản lý, tình trạng hợp đồng và hoa hồng.
                    <?= $isStrictAdm ? 'Admin Tổng có thể kích hoạt / tạm khóa đối tác khi cần.' : 'Chế độ Vận hành: chỉ xem hồ sơ & điều phối hợp đồng/hoa hồng (khóa tài khoản thuộc quyền Admin Tổng).' ?>
                </p>
            </div>
            <span class="ha-badge ha-badge--blue"><?= count($partners) ?> bản ghi</span>
        </div>

        <?php if (empty($partners)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không tìm thấy đối tác phù hợp', 'Hãy thử xóa từ khóa hoặc đặt lại bộ lọc trạng thái.', 'fa-building-user', 'Xem tất cả đối tác', BASE_URL . 'admin/kiem-duyet-khach-san/?tab=partners') : '<div class="ha-empty"><p>Không có đối tác phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Mã ĐT</th>
                        <th>Đối tác &amp; Pháp nhân</th>
                        <th>Liên hệ &amp; Tài khoản</th>
                        <th>KS quản lý</th>
                        <th>Hợp đồng &amp; Hoa hồng</th>
                        <th>Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($partners as $pt):
                        $did      = (int)$pt['Ma_Doi_Tac'];
                        $ptHotels = $partnerHotelsMap[$did] ?? [];
                        $ptHd     = $partnerContractMap[$did] ?? null;
                        $ptName   = (string)($pt['Ten_Doi_Tac'] ?? ('Đối tác #' . $did));
                        $ptComp   = trim((string)($pt['Ten_Cong_Ty'] ?? ''));
                        $ptMst    = trim((string)($pt['Ma_So_Thue'] ?? ''));
                        $ptBasis  = trim((string)($pt['Can_Cu_Hop_Tac'] ?? ''));
                        $hasMojibake = ($ptBasis !== '' && (strpos($ptBasis, '?') !== false || preg_match('/[ÃÂÆÐÑÒÓÔÕÖØÙÚÛÜ]/u', $ptBasis)));
                        $initial  = mb_strtoupper(mb_substr($ptName, 0, 1, 'UTF-8'), 'UTF-8') ?: 'Đ';
                        $isPtAct  = ((string)($pt['Trang_Thai'] ?? '') === 'active');
                        $ptCreatedFmt = function_exists('admFormatDate') ? admFormatDate((string)($pt['Ngay_Tao'] ?? '')) : date('d/m/Y', strtotime((string)$pt['Ngay_Tao']));

                        // Tính hoa hồng hiệu lực trên các KS của đối tác
                        $rates = [];
                        foreach ($ptHotels as $phItem) {
                            $cInfo = $partnerCommissionMap[(int)$phItem['Ma_Khach_San']] ?? null;
                            if ($cInfo !== null) {
                                $rates[] = number_format((float)$cInfo['Ty_Le_Phan_Tram'], 1) . '%';
                            }
                        }
                        $rateSummary = !empty($rates) ? implode(', ', array_unique($rates)) : 'Chưa cấu hình';
                    ?>
                    <tr>
                        <td class="adm-nowrap"><span class="adm-code-pill">#<?= $did ?></span></td>
                        <td>
                            <div style="display:flex;align-items:flex-start;gap:9px">
                                <span class="adm-avatar-circle"><?= e($initial) ?></span>
                                <div style="min-width:0">
                                    <strong style="color:#0f172a;display:block"><?= e($ptName) ?></strong>
                                    <?php if ($ptComp !== '' && $ptComp !== $ptName): ?>
                                    <div style="font-size:11.6px;color:#475569"><?= e($ptComp) ?></div>
                                    <?php endif; ?>
                                    <div style="font-size:11.3px;color:#64748b">
                                        MST: <?= e($ptMst !== '' ? $ptMst : 'Chưa cập nhật') ?>
                                        <?php if ($hasMojibake): ?>
                                        <span class="ha-badge ha-badge--amber" style="margin-left:4px;font-size:10px" title="Bản ghi cũ có lỗi mã hóa ký tự ở cột Căn cứ hợp tác — chờ xác nhận thủ công">Lỗi font cũ</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight:700;color:#0f172a"><?= e((string)($pt['User_Ho_Ten'] ?? 'Chưa gắn TK')) ?></div>
                            <div style="font-size:11.6px;color:#475569"><?= e((string)($pt['User_Email'] ?? '—')) ?></div>
                            <div style="font-size:11.3px;color:#64748b">
                                SĐT: <?= e((string)($pt['User_SDT'] ?: 'Chưa có')) ?> ·
                                <?= function_exists('admGetRoleLabel') ? e(admGetRoleLabel((string)($pt['User_Vai_Tro'] ?? ''))) : 'Đối tác' ?>
                            </div>
                        </td>
                        <td>
                            <span class="ha-badge ha-badge--blue"><?= count($ptHotels) ?> KS</span>
                            <?php foreach (array_slice($ptHotels, 0, 2) as $mh): ?>
                            <div style="font-size:11.5px;color:#334155;margin-top:3px">
                                <?php if (canManageInventory()): ?>
                                    <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$mh['Ma_Khach_San'] ?>" style="color:#0284c7;text-decoration:none;font-weight:600">#<?= (int)$mh['Ma_Khach_San'] ?> · <?= e(mb_substr((string)$mh['Ten_Khach_San'], 0, 24, 'UTF-8')) ?></a>
                                <?php else: ?>
                                    <span>#<?= (int)$mh['Ma_Khach_San'] ?> · <?= e(mb_substr((string)$mh['Ten_Khach_San'], 0, 24, 'UTF-8')) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </td>
                        <td>
                            <div>
                                <?php if ($ptHd): ?>
                                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('contract', (string)$ptHd['Trang_Thai_Hop_Dong']) : '' ?>
                                <?php else: ?>
                                    <span class="ha-badge ha-badge--slate">Chưa có hợp đồng</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:11.5px;color:#475569;margin-top:4px">
                                Hoa hồng: <strong><?= e($rateSummary) ?></strong>
                            </div>
                        </td>
                        <td>
                            <div style="display:flex;flex-direction:column;gap:4px;align-items:flex-start">
                                <?php $ptVerKey = ((string)($pt['Trang_Thai_Xac_Minh'] ?? '') === 'cho_duyet') ? 'cho_xac_minh' : (string)($pt['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'); ?>
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('user', (string)($pt['Trang_Thai'] ?? 'inactive')) : '' ?>
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('partner_verify', $ptVerKey) : '' ?>
                                <span style="font-size:11px;color:#64748b">Tạo: <?= e($ptCreatedFmt) ?></span>
                            </div>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button" class="ha-btn ha-btn--sm ha-btn--outline" data-adm-modal-open="partnerModal_<?= $did ?>">
                                    <i class="fa-solid fa-eye"></i> Chi tiết
                                </button>
                                <?php if ($isStrictAdm): ?>
                                <div class="adm-action-menu">
                                    <button type="button" class="adm-action-menu-trigger" data-adm-menu-toggle aria-expanded="false" aria-haspopup="menu" aria-label="Thao tác đối tác #<?= $did ?>">
                                        Thao tác <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                                    </button>
                                    <div class="adm-action-menu-list" role="menu">
                                        <button type="button" class="adm-action-menu-item" role="menuitem" data-adm-modal-open="partnerNoteModal_<?= $did ?>">
                                            <i class="fa-solid fa-pen-to-square"></i> <?= $hasMojibake ? 'Chuẩn hóa căn cứ' : 'Sửa căn cứ' ?>
                                        </button>
                                        <button type="button" class="adm-action-menu-item<?= $isPtAct ? ' adm-action-menu-item--danger' : '' ?>" role="menuitem" data-adm-modal-open="partnerToggleModal_<?= $did ?>">
                                            <i class="fa-solid <?= $isPtAct ? 'fa-ban' : 'fa-circle-check' ?>"></i> <?= $isPtAct ? 'Tạm khóa đối tác' : 'Kích hoạt đối tác' ?>
                                        </button>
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
        <?php endif; ?>
    </section>

    <!-- Modals Chi tiết đối tác & Khóa/Mở (Admin Tổng) -->
    <?php foreach ($partners as $pt):
        $did      = (int)$pt['Ma_Doi_Tac'];
        $ptHotels = $partnerHotelsMap[$did] ?? [];
        $ptHd     = $partnerContractMap[$did] ?? null;
        $isPtAct  = ((string)($pt['Trang_Thai'] ?? '') === 'active');
        $payPolLbl = function_exists('admGetPaymentPolicyLabel') ? admGetPaymentPolicyLabel((string)($pt['Chinh_Sach_Thanh_Toan'] ?? '')) : 'Theo thỏa thuận';
    ?>
    <div class="ha-modal-backdrop" id="partnerModal_<?= $did ?>" role="dialog" aria-modal="true" aria-labelledby="partnerModalTitle_<?= $did ?>">
        <div class="ha-modal ha-modal--lg">
            <div class="ha-modal-head">
                <h3 id="partnerModalTitle_<?= $did ?>" style="margin:0;font-size:16px;font-weight:800">
                    <i class="fa-solid fa-building-user" style="color:#2563eb"></i> Hồ sơ Đối tác #<?= $did ?> · <?= e((string)$pt['Ten_Doi_Tac']) ?>
                </h3>
                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-adm-modal-close="partnerModal_<?= $did ?>"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="ha-modal-body">
                <div class="ha-field-grid-2" style="margin-bottom:12px">
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Pháp nhân &amp; Mã số thuế</div>
                        <div class="ha-field-val"><?= e((string)($pt['Ten_Cong_Ty'] ?: $pt['Ten_Doi_Tac'])) ?> · MST: <?= e((string)($pt['Ma_So_Thue'] ?: 'Chưa cập nhật')) ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Tài khoản phụ trách</div>
                        <div class="ha-field-val"><?= e((string)($pt['User_Ho_Ten'] ?? '—')) ?> (<?= e((string)($pt['User_Email'] ?? '—')) ?>)</div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Chính sách thanh toán &amp; Giữ chỗ</div>
                        <div class="ha-field-val"><?= e($payPolLbl) ?> · Giữ chỗ: <?= (int)($pt['Thoi_Han_Giu_Cho_Phut'] ?? 30) ?> phút · VAT <?= number_format((float)($pt['Ty_Le_Thue_VAT'] ?? 10), 1) ?>%</div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Trạng thái nhận đặt phòng</div>
                        <div class="ha-field-val">
                            <?= (int)($pt['Duoc_Phep_Nhan_Booking'] ?? 0) === 1 ? '<span class="ha-badge ha-badge--green">Được phép nhận đặt phòng</span>' : '<span class="ha-badge ha-badge--amber">Chưa mở nhận đặt phòng</span>' ?>
                            <?php if (!empty($pt['Ngay_Duyet'])): ?>
                            <div style="font-size:11.5px;color:#64748b;margin-top:3px">Duyệt ngày: <?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$pt['Ngay_Duyet'])) : e((string)$pt['Ngay_Duyet']) ?> (<?= e((string)($pt['Ten_Nguoi_Duyet'] ?? '')) ?>)</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="ha-field-box" style="margin-bottom:12px">
                    <div class="ha-field-lbl">Căn cứ hợp tác &amp; Ghi chú</div>
                    <div class="ha-field-val" style="font-size:12.8px;font-weight:500">
                        <?= e((string)($pt['Can_Cu_Hop_Tac'] ?: 'Chưa cập nhật căn cứ hợp tác')) ?>
                        <?php if (!empty($pt['Ghi_Chu'])): ?>
                        <div style="margin-top:6px;white-space:pre-line;color:#475569;font-size:12px"><?= e((string)$pt['Ghi_Chu']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Khách sạn đang quản lý (<?= count($ptHotels) ?>) &amp; Hợp đồng</div>
                    <div class="ha-field-val" style="font-size:12.8px;font-weight:500">
                        <?php if (empty($ptHotels)): ?>
                            Chưa gắn cơ sở lưu trú nào.
                        <?php else: ?>
                            <?php foreach ($ptHotels as $mh):
                                $cRow = $partnerCommissionMap[(int)$mh['Ma_Khach_San']] ?? null;
                            ?>
                            <div style="padding:4px 0;border-bottom:1px dashed #e2e8f0">
                                <strong>#<?= (int)$mh['Ma_Khach_San'] ?> · <?= e((string)$mh['Ten_Khach_San']) ?></strong>
                                (<?= e((string)($mh['Ten_Tinh_Thanh'] ?? '—')) ?>) ·
                                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel', (string)$mh['Trang_Thai']) : '' ?> ·
                                Hoa hồng: <strong><?= $cRow ? (number_format((float)$cRow['Ty_Le_Phan_Tram'], 1) . '%') : 'Chưa cấu hình' ?></strong>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <div style="margin-top:8px">
                            Hợp đồng mới nhất:
                            <?php if ($ptHd): ?>
                                <strong><?= e((string)$ptHd['So_Hop_Dong']) ?></strong> · <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('contract', (string)$ptHd['Trang_Thai_Hop_Dong']) : '' ?>
                            <?php else: ?>
                                <span style="color:#64748b">Chưa có bản ghi hợp đồng trong hệ thống</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="ha-modal-foot">
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="ha-btn ha-btn--sm ha-btn--outline"><i class="fa-solid fa-file-contract"></i> Quản lý hợp đồng</a>
                <a href="<?= BASE_URL ?>admin/hoa-hong/" class="ha-btn ha-btn--sm ha-btn--soft-blue"><i class="fa-solid fa-percent"></i> Điều chỉnh hoa hồng</a>
                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-adm-modal-close="partnerModal_<?= $did ?>">Đóng</button>
            </div>
        </div>
    </div>

    <?php if ($isStrictAdm):
        $ptBasisEdit = trim((string)($pt['Can_Cu_Hop_Tac'] ?? ''));
        $ptHasBadEnc = ($ptBasisEdit !== '' && (strpos($ptBasisEdit, '?') !== false || preg_match('/[ÃÂÆÐÑÒÓÔÕÖØÙÚÛÜ]/u', $ptBasisEdit)));
    ?>
    <div class="ha-modal-backdrop" id="partnerNoteModal_<?= $did ?>" role="dialog" aria-modal="true" aria-labelledby="partnerNoteModalTitle_<?= $did ?>">
        <div class="ha-modal">
            <div class="ha-modal-head">
                <h3 id="partnerNoteModalTitle_<?= $did ?>" style="margin:0;font-size:15.5px;font-weight:800">
                    <i class="fa-solid fa-pen-to-square" style="color:#2563eb"></i> Cập nhật Căn cứ hợp tác &amp; Ghi chú xác minh — Đối tác #<?= $did ?>
                </h3>
                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-adm-modal-close="partnerNoteModal_<?= $did ?>"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <form method="POST" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=partners">
                <div class="ha-modal-body" style="display:grid;gap:10px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="form_action" value="update_partner_verification_note">
                    <input type="hidden" name="ma_doi_tac" value="<?= $did ?>">
                    <p style="margin:0;font-size:12.8px;color:#334155;line-height:1.5">
                        Đối tác: <strong><?= e((string)$pt['Ten_Doi_Tac']) ?></strong>.
                        Mọi chỉnh sửa đều được lưu nhật ký kiểm toán đầy đủ vào bảng <code>LICH_SU_XAC_MINH_DOITAC</code> (chỉ dành cho Admin Tổng).
                    </p>
                    <?php if ($ptHasBadEnc): ?>
                    <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:8px 10px;font-size:12.2px;color:#92400e;line-height:1.5">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        Bản ghi hiện chứa ký tự lỗi mã hóa cũ (<code>?</code>) không thể tự suy đoán. Chủ dự án vui lòng nhập lại đúng căn cứ xác minh tiếng Việt chuẩn UTF-8.
                    </div>
                    <?php endif; ?>
                    <div>
                        <label class="ha-label" for="canCuInput_<?= $did ?>">Căn cứ hợp tác (5–255 ký tự, chuẩn UTF-8, không chứa "?") *</label>
                        <input id="canCuInput_<?= $did ?>" type="text" name="can_cu_hop_tac" required minlength="5" maxlength="255" class="ha-input"
                               value="<?= e($ptBasisEdit) ?>" placeholder="Nhập căn cứ hợp tác / vận hành nội bộ xác thực...">
                    </div>
                    <div>
                        <label class="ha-label" for="ghiChuXmInput_<?= $did ?>">Ghi chú xác minh đối tác (tùy chọn)</label>
                        <textarea id="ghiChuXmInput_<?= $did ?>" name="ghi_chu_xac_minh" rows="3" maxlength="900" class="ha-input" placeholder="Ghi chú xác minh bổ sung (không bắt buộc)..."><?= e((string)($pt['Ghi_Chu'] ?? '')) ?></textarea>
                    </div>
                    <div>
                        <label class="ha-label" for="lyDoXmInput_<?= $did ?>">Lý do chỉnh sửa (bắt buộc lưu Audit Log, tối thiểu 5 ký tự) *</label>
                        <input id="lyDoXmInput_<?= $did ?>" type="text" name="ly_do" required minlength="5" maxlength="255" class="ha-input" placeholder="VD: Chuẩn hóa văn bản tiếng Việt UTF-8 theo xác nhận của chủ dự án">
                    </div>
                </div>
                <div class="ha-modal-foot">
                    <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-adm-modal-close="partnerNoteModal_<?= $did ?>">Hủy</button>
                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--primary">
                        <i class="fa-solid fa-floppy-disk"></i> Lưu &amp; Ghi nhật ký kiểm toán
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="ha-modal-backdrop" id="partnerToggleModal_<?= $did ?>" role="dialog" aria-modal="true">
        <div class="ha-modal">
            <div class="ha-modal-head">
                <h3 style="margin:0;font-size:15.5px;font-weight:800"><?= $isPtAct ? 'Tạm khóa đối tác #' . $did : 'Kích hoạt lại đối tác #' . $did ?></h3>
                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-adm-modal-close="partnerToggleModal_<?= $did ?>"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <form method="POST" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=partners">
                <div class="ha-modal-body">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="form_action" value="toggle_partner_status">
                    <input type="hidden" name="ma_doi_tac" value="<?= $did ?>">
                    <input type="hidden" name="target_partner_status" value="<?= $isPtAct ? 'inactive' : 'active' ?>">
                    <p style="margin:0 0 10px;font-size:13.2px;color:#334155">
                        Đối tác: <strong><?= e((string)$pt['Ten_Doi_Tac']) ?></strong>.
                        <?= $isPtAct ? 'Khi tạm khóa, cờ cho phép nhận đặt phòng sẽ tự động tắt về 0.' : 'Kích hoạt lại trạng thái hoạt động cho hồ sơ đối tác.' ?>
                    </p>
                    <label class="ha-label" for="kdPartnerToggleReason_<?= $did ?>">Lý do thực hiện (bắt buộc, tối thiểu 5 ký tự) *</label>
                    <input id="kdPartnerToggleReason_<?= $did ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="Nhập lý do quản trị...">
                </div>
                <div class="ha-modal-foot">
                    <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-adm-modal-close="partnerToggleModal_<?= $did ?>">Hủy</button>
                    <button type="submit" class="ha-btn ha-btn--sm <?= $isPtAct ? 'ha-btn--soft-danger' : 'ha-btn--emerald' ?>">
                        <?= $isPtAct ? 'Xác nhận tạm khóa' : 'Xác nhận kích hoạt' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>

    <?php elseif ($activeTab === 'applications'): ?>
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- TAB 2: YÊU CẦU HỢP TÁC ĐỐI TÁC MỚI                                 -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-filter-bar adm-filter-bar--3">
            <input type="hidden" name="tab" value="applications">
            <div class="adm-filter-field">
                <label class="ha-label" for="kdAppQ">Từ khóa hồ sơ</label>
                <input id="kdAppQ" type="text" name="aq" class="ha-input" value="<?= e($appSearchQ) ?>" placeholder="Mã hồ sơ, khách sạn, pháp nhân, đại diện, email...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="kdAppStatus">Trạng thái thẩm định</label>
                <select id="kdAppStatus" name="app_status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach ([
                        'moi_tiep_nhan' => 'Mới tiếp nhận',
                        'dang_xac_minh' => 'Đang xác minh',
                        'can_bo_sung'   => 'Cần bổ sung hồ sơ',
                        'da_duyet'      => 'Đã duyệt cấp quyền',
                        'tu_choi'       => 'Từ chối',
                    ] as $aVal => $aLbl): ?>
                    <option value="<?= e($aVal) ?>" <?= $appStatusFilter === $aVal ? 'selected' : '' ?>><?= e($aLbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=applications" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-file-signature" style="color:#2563eb"></i> Danh sách Yêu cầu Hợp tác Đối tác (<?= count($applications) ?>)</h2>
                <p class="ha-card-sub">
                    <?= $isStrictAdm ? 'Admin Tổng có quyền thẩm định, phê duyệt cấp quyền đối tác hoặc từ chối hồ sơ.' : 'Nhân viên vận hành chuyển Đang xác minh / Cần bổ sung; quyền Duyệt cấp quyền và Từ chối thuộc Admin Tổng.' ?>
                </p>
            </div>
        </div>

        <?php if (empty($applications)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Chưa có hồ sơ đăng ký hợp tác nào', 'Khi đối tác gửi hồ sơ từ trang Hợp tác trên website, hồ sơ sẽ xuất hiện tại đây để thẩm định.', 'fa-file-signature') : '<div class="ha-empty"><p>Hiện chưa có hồ sơ đăng ký hợp tác nào trong mục đã chọn.</p></div>' ?>
        <?php else: foreach ($applications as $app):
            $payPropLbl = function_exists('admGetPaymentPolicyLabel') ? admGetPaymentPolicyLabel((string)($app['Chinh_Sach_Thanh_Toan_De_Xuat'] ?? '')) : 'Theo đề xuất';
            $appCreated = function_exists('admFormatDateTime') ? admFormatDateTime((string)$app['Ngay_Tao']) : date('d/m/Y H:i', strtotime((string)$app['Ngay_Tao']));
        ?>
        <div style="border:1px solid #e2e8f0;border-radius:12px;padding:15px;margin-bottom:14px;background:#fcfdff">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;margin-bottom:10px">
                <div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px">
                        <span class="adm-code-pill"><?= e((string)$app['Ma_Ho_So']) ?></span>
                        <strong style="font-size:15.5px;color:#0f172a"><?= e((string)$app['Ten_Khach_San']) ?></strong>
                    </div>
                    <div style="font-size:12.5px;color:#475569">
                        Hình thức: <strong><?= $app['Loai_Dang_Ky'] === 'khach_san_hien_co' ? ('Khách sạn hiện có (#' . (int)$app['Ma_Khach_San_Lien_Ket'] . ')') : 'Cơ sở mới' ?></strong> ·
                        Pháp nhân: <strong><?= e((string)$app['Ten_Phap_Nhan']) ?></strong> (MST: <?= e((string)($app['Ma_So_Thue'] ?: '—')) ?>) ·
                        Ngày gửi: <?= e($appCreated) ?>
                    </div>
                </div>
                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('partner_app', (string)$app['Trang_Thai']) : '' ?>
            </div>

            <div class="ha-field-grid-2" style="margin-bottom:10px">
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Người đại diện &amp; Liên hệ</div>
                    <div class="ha-field-val" style="font-size:12.8px">
                        <?= e((string)$app['Ten_Nguoi_Dai_Dien']) ?> (<?= e((string)($app['Chuc_Vu_Dai_Dien'] ?: 'Đại diện')) ?>) ·
                        <?= e((string)$app['Email']) ?> · <?= e((string)$app['So_Dien_Thoai']) ?>
                    </div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Địa chỉ &amp; Thanh toán đề xuất</div>
                    <div class="ha-field-val" style="font-size:12.8px">
                        <?= e((string)$app['Dia_Chi']) ?> (<?= e((string)($app['Ten_Tinh_Thanh'] ?? '—')) ?>) ·
                        <strong><?= e($payPropLbl) ?></strong>
                    </div>
                </div>
            </div>

            <div style="font-size:13px;color:#334155;background:#f8fafc;padding:10px 12px;border-radius:10px;border:1px solid #e2e8f0;margin-bottom:10px;line-height:1.6">
                <strong>Đề nghị hợp tác:</strong> <?= e((string)$app['De_Nghi_Hop_Tac']) ?><br>
                <strong>Tài liệu chứng minh:</strong>
                <?php if (!empty($app['Tai_Lieu_Dinh_Kem'])): ?>
                    <a href="<?= BASE_URL ?>admin/khach-san/tai-lieu.php?req_id=<?= (int)$app['Ma_Yeu_Cau'] ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:700">
                        <i class="fa-solid fa-file-shield"></i> <?= e((string)$app['Tai_Lieu_Ten_Goc']) ?>
                    </a>
                    <span style="font-size:11.5px;color:#64748b">(Mã kiểm tra toàn vẹn tệp nội bộ SHA-256: <?= e(substr((string)$app['Tai_Lieu_Sha256'], 0, 16)) ?>…)</span>
                <?php else: ?>
                    <span style="color:#b45309;font-weight:600">Chưa đính kèm tài liệu</span>
                <?php endif; ?>
                <?php if (!empty($app['Phan_Hoi_Admin'])): ?>
                <div style="margin-top:4px;color:#0369a1"><strong>Phản hồi thẩm định:</strong> <?= e((string)$app['Phan_Hoi_Admin']) ?></div>
                <?php endif; ?>
            </div>

            <?php if ($app['Trang_Thai'] !== 'da_duyet'): ?>
            <form method="POST" action="?tab=applications" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="form_action" value="process_partner_application">
                <input type="hidden" name="req_id" value="<?= (int)$app['Ma_Yeu_Cau'] ?>">
                <label class="sr-only" for="appFeedback_<?= (int)$app['Ma_Yeu_Cau'] ?>">Ghi chú thẩm định hồ sơ #<?= (int)$app['Ma_Yeu_Cau'] ?></label>
                <input id="appFeedback_<?= (int)$app['Ma_Yeu_Cau'] ?>" type="text" name="feedback" class="ha-input" placeholder="Nhập ghi chú thẩm định / yêu cầu bổ sung (bắt buộc khi yêu cầu bổ sung hoặc từ chối)..." style="flex:1;min-width:220px">
                <button type="submit" name="target_status" value="dang_xac_minh" class="ha-btn ha-btn--sm ha-btn--outline">Đang xác minh</button>
                <button type="submit" name="target_status" value="can_bo_sung" class="ha-btn ha-btn--sm ha-btn--outline">Cần bổ sung</button>
                <?php if ($isStrictAdm): ?>
                <button type="submit" name="target_status" value="da_duyet" class="ha-btn ha-btn--sm ha-btn--primary">Duyệt &amp; Cấp quyền Đối tác</button>
                <button type="submit" name="target_status" value="tu_choi" class="ha-btn ha-btn--sm ha-btn--soft-danger">Từ chối</button>
                <?php endif; ?>
            </form>
            <?php else: ?>
            <div style="font-size:12.8px;color:#15803d;font-weight:700">
                <i class="fa-solid fa-user-check"></i> Đã cấp quyền đối tác: Tài khoản #<?= (int)$app['Ma_Tai_Khoan_Doi_Tac'] ?> · Đối tác #<?= (int)$app['Ma_Doi_Tac_Tao'] ?> · Khách sạn #<?= (int)$app['Ma_Khach_San_Tao'] ?>
                <?php if (canManageInventory()): ?>
                (<a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$app['Ma_Khach_San_Tao'] ?>#partnerReadinessCard">Thẩm định mở bán</a>)
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; endif; ?>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7"></i> Lịch sử xử lý yêu cầu hợp tác (<?= count($appHistory) ?>)</h2>
        </div>
        <?php if (empty($appHistory)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Chưa có lịch sử xử lý yêu cầu hợp tác', '', 'fa-clock-rotate-left') : '<div class="ha-empty"><p>Chưa có lịch sử xử lý.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Hồ sơ</th>
                        <th>Chuyển trạng thái</th>
                        <th>Nội dung</th>
                        <th>Người xử lý</th>
                        <th>Thời gian</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($appHistory as $ah):
                        $ahRole = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)($ah['Vai_Tro_Thuc_Hien'] ?? '')) : 'Hệ thống';
                    ?>
                    <tr>
                        <td><span class="adm-code-pill"><?= e((string)$ah['Ma_Ho_So']) ?></span></td>
                        <td>
                            <?= !empty($ah['Trang_Thai_Truoc']) && function_exists('admRenderStatusBadge') ? admRenderStatusBadge('partner_app', (string)$ah['Trang_Thai_Truoc']) : '—' ?>
                            <span>→</span>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('partner_app', (string)$ah['Trang_Thai_Sau']) : '' ?>
                        </td>
                        <td style="font-size:12.3px"><?= e((string)$ah['Noi_Dung']) ?></td>
                        <td><?= e((string)($ah['Ten_Nguoi_Thuc_Hien'] ?: $ahRole)) ?></td>
                        <td class="adm-nowrap"><?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$ah['Thoi_Gian'])) : e((string)$ah['Thoi_Gian']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <?php else: ?>
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- TAB 3: KIỂM DUYỆT KHÁCH SẠN                                        -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <div class="ha-pill-tabs">
        <?php foreach ([
            'pending'   => 'Chờ duyệt (' . $netStats['hotels_pending'] . ')',
            'reference' => 'Tham khảo (' . $netStats['hotels_reference'] . ')',
            'active'    => 'Đang mở bán (' . ($netStats['hotels_total'] - $netStats['hotels_pending'] - $netStats['hotels_reference'] - $netStats['hotels_inactive']) . ')',
            'inactive'  => 'Từ chối / Tạm ngưng (' . $netStats['hotels_inactive'] . ')',
            ''          => 'Tất cả (' . $netStats['hotels_total'] . ')',
        ] as $stVal => $stLbl): ?>
        <a href="?tab=hotels&amp;status=<?= urlencode($stVal) ?>"
           class="ha-pill-tab <?= $statusFilter === $stVal ? 'is-active' : '' ?>"><?= e($stLbl) ?></a>
        <?php endforeach; ?>
    </div>

    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/" class="adm-filter-bar adm-filter-bar--4">
            <input type="hidden" name="tab" value="hotels">
            <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
            <div class="adm-filter-field">
                <label class="ha-label" for="kdHotelQ">Tìm khách sạn / Địa chỉ / Đối tác</label>
                <input id="kdHotelQ" type="text" name="q" class="ha-input" value="<?= e($hotelSearchQ) ?>" placeholder="Tên khách sạn, địa chỉ, đối tác...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="kdHotelProvince">Tỉnh / Thành phố</label>
                <select id="kdHotelProvince" name="province_id" class="ha-select">
                    <option value="0">Tất cả tỉnh / thành</option>
                    <?php foreach ($provincesList as $pv): ?>
                    <option value="<?= (int)$pv['Ma_Tinh_Thanh'] ?>" <?= $hotelProvince === (int)$pv['Ma_Tinh_Thanh'] ? 'selected' : '' ?>>
                        <?= e((string)$pv['Ten_Tinh_Thanh']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=<?= urlencode($statusFilter) ?>" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clipboard-check" style="color:#2563eb"></i> Hồ sơ khách sạn thẩm định (<?= count($hotels) ?>)</h2>
                <p class="ha-card-sub">Chỉ kích hoạt mở bán khi đã xác minh cơ sở thực tế, có đối tác hợp lệ và có hạng phòng kèm bảng giá VNĐ xác minh.</p>
            </div>
        </div>

        <?php if (empty($hotels)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có hồ sơ khách sạn trong bộ lọc hiện tại', 'Hãy thử chọn trạng thái khác hoặc đặt lại bộ lọc tìm kiếm.', 'fa-hotel') : '<div class="ha-empty"><p>Không có hồ sơ khách sạn nào.</p></div>' ?>
        <?php else: foreach (array_slice($hotels, 0, 30) as $h):
            $hid       = (int)$h['Ma_Khach_San'];
            $ready     = $h['_readiness'];
            $isPending = ((string)($h['Trang_Thai'] ?? '') === 'pending');
            $ownerRoleLbl = !empty($h['Vai_Tro_Chu_KS']) && function_exists('admGetRoleLabel') ? admGetRoleLabel((string)$h['Vai_Tro_Chu_KS']) : 'Chưa gắn';
        ?>
        <div style="border:1px solid #e2e8f0;border-radius:14px;padding:16px;margin-bottom:14px;background:#fcfdff">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;margin-bottom:12px">
                <div style="display:flex;align-items:center;gap:12px;min-width:0">
                    <?php
                    $covInfo = $modCoverMap[$hid] ?? null;
                    if (!empty($covInfo['has_real_image']) && !empty($covInfo['url'])):
                    ?>
                    <img src="<?= e((string)$covInfo['url']) ?>" alt="<?= e((string)$h['Ten_Khach_San']) ?>" style="width:76px;height:54px;object-fit:cover;border-radius:8px;border:1px solid #e2e8f0;flex-shrink:0">
                    <?php else: ?>
                    <span class="adm-thumb-empty adm-thumb--md"><i class="fa-regular fa-image"></i></span>
                    <?php endif; ?>
                    <div>
                        <strong style="font-size:15.5px;color:#0f172a">#<?= $hid ?> · <?= e((string)$h['Ten_Khach_San']) ?></strong>
                        <div style="font-size:12.6px;color:#475569;margin-top:2px">
                            Địa chỉ: <?= e((string)$h['Dia_Chi']) ?> (<?= e((string)($h['Ten_Tinh_Thanh'] ?? '—')) ?>) ·
                            Tọa độ: <strong><?= e((string)($h['Vi_Do'] ?? 'Chưa có')) ?>, <?= e((string)($h['Kinh_Do'] ?? 'Chưa có')) ?></strong>
                        </div>
                    </div>
                </div>
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                    <span class="ha-badge <?= !empty($ready['ready']) ? 'ha-badge--blue' : (!empty($ready['ready_reference']) ? 'ha-badge--cyan' : 'ha-badge--red') ?>">
                        <?= e((string)$ready['label']) ?>
                    </span>
                    <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel', (string)$h['Trang_Thai']) : '' ?>
                </div>
            </div>

            <div class="ha-field-box" style="margin-bottom:10px;font-size:12.8px;line-height:1.6">
                <strong>Website nguồn:</strong>
                <?php if (!empty($h['Website_Nguon'])): ?>
                    <a href="<?= e((string)$h['Website_Nguon']) ?>" target="_blank" rel="noopener noreferrer" style="color:#0284c7"><?= e((string)$h['Website_Nguon']) ?></a>
                <?php else: ?>
                    <span style="color:#64748b">Chưa cập nhật</span>
                <?php endif; ?>
                <?php if (!empty($h['Nguon_Du_Lieu'])): ?> · <strong>Nguồn đối chiếu:</strong> <?= e((string)$h['Nguon_Du_Lieu']) ?><?php endif; ?>
                <br>
                <strong>Đối tác gắn kèm:</strong> <?= e((string)($h['Ten_Doi_Tac'] ?? 'Chưa gắn đối tác')) ?>
                (<?= e((string)($h['Email_Chu_KS'] ?? '—')) ?> · SĐT: <?= e((string)($h['SDT_Chu_KS'] ?? '—')) ?> · Vai trò: <?= e($ownerRoleLbl) ?>)
                <?php if (!empty($ready['missing'])): ?>
                <div style="color:#b91c1c;margin-top:4px"><strong>Thiếu điều kiện mở bán:</strong> <?= e(implode('; ', $ready['missing'])) ?></div>
                <?php endif; ?>
            </div>

            <div class="ha-field-grid-2" style="margin-bottom:12px">
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Ảnh đại diện &amp; Bộ sưu tập (<?= count($h['_gallery'] ?? []) ?> ảnh)</div>
                    <?php if (!empty($h['_gallery'])): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">
                        <?php foreach (array_slice($h['_gallery'], 0, 5) as $idx => $gPath):
                            $gRel = ltrim((string)$gPath, '/');
                            if ($gRel !== '' && is_file(__DIR__ . '/../../' . $gRel)):
                        ?>
                        <img src="<?= asset($gRel) ?>" alt="Ảnh #<?= $idx + 1 ?>"
                             style="width:68px;height:48px;object-fit:cover;border-radius:6px;border:<?= $idx === 0 ? '2px solid #2563eb' : '1px solid #cbd5e1' ?>">
                        <?php endif; endforeach; ?>
                    </div>
                    <?php else: ?>
                    <span style="color:#b91c1c;font-size:12.5px">Chưa có ảnh đại diện / bộ sưu tập</span>
                    <?php endif; ?>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Hạng phòng &amp; Ảnh phòng (<?= count($h['_rooms'] ?? []) ?> hạng phòng)</div>
                    <?php if (!empty($h['_rooms'])): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">
                        <?php foreach (array_slice($h['_rooms'], 0, 4) as $rm): ?>
                        <div style="display:inline-flex;align-items:center;gap:6px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;padding:4px 7px;font-size:12px">
                            <?php if (!empty($rm['Anh_Phong']) && is_file(__DIR__ . '/../../' . ltrim((string)$rm['Anh_Phong'], '/'))): ?>
                            <img src="<?= asset($rm['Anh_Phong']) ?>" alt="<?= e((string)$rm['Ten_Loai_Phong']) ?>" style="width:40px;height:30px;object-fit:cover;border-radius:4px">
                            <?php endif; ?>
                            <span><?= e((string)$rm['Ten_Loai_Phong']) ?><?= !empty($rm['Dien_Tich_M2']) ? (' (' . (int)$rm['Dien_Tich_M2'] . 'm²)') : '' ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <span style="color:#64748b;font-size:12.5px">Chưa có hạng phòng xác minh</span>
                    <?php endif; ?>
                </div>
            </div>

            <form method="POST" action="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels&amp;status=<?= urlencode($statusFilter) ?>" style="display:grid;gap:10px;padding-top:10px;border-top:1px dashed #e2e8f0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="form_action" value="moderate_hotel">
                <input type="hidden" name="ma_khach_san" value="<?= $hid ?>">
                <div>
                    <label class="ha-label" for="kdHotelModReason_<?= $hid ?>">Lý do xét duyệt / Bằng chứng xác minh thực tế *</label>
                    <input id="kdHotelModReason_<?= $hid ?>" type="text" name="ly_do" required minlength="5" class="ha-input" placeholder="VD: Đã đối chiếu giấy phép kinh doanh & xác minh vị trí thực tế...">
                </div>
                <label for="kdHotelConfirm_<?= $hid ?>" style="display:flex;align-items:center;gap:8px;font-size:13px;color:#0f172a;cursor:pointer">
                    <input id="kdHotelConfirm_<?= $hid ?>" type="checkbox" name="confirm_verified" value="1">
                    Tôi xác nhận đã kiểm tra và xác minh thông tin cơ sở lưu trú (bắt buộc khi phê duyệt)
                </label>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <?php if ($isPending || ($h['Trang_Thai'] ?? '') === 'inactive'): ?>
                    <button type="submit" name="action" value="approve" class="ha-btn ha-btn--sm ha-btn--primary" <?= empty($ready['ready']) ? 'disabled title="Thiếu thông tin xác minh hoặc chưa có đối tác"' : '' ?>>
                        <i class="fa-solid fa-check"></i> Duyệt mở bán
                    </button>
                    <button type="submit" name="action" value="approve_reference" class="ha-btn ha-btn--sm ha-btn--soft-blue" <?= empty($ready['ready_reference']) ? 'disabled title="Thiếu tên, địa chỉ hoặc tọa độ"' : '' ?>>
                        <i class="fa-solid fa-eye"></i> Duyệt hiển thị tham khảo
                    </button>
                    <?php endif; ?>
                    <button type="submit" name="action" value="request_info" class="ha-btn ha-btn--sm ha-btn--outline">
                        <i class="fa-solid fa-file-circle-question"></i> Yêu cầu bổ sung
                    </button>
                    <?php if (($h['Trang_Thai'] ?? '') !== 'inactive'): ?>
                    <button type="submit" name="action" value="reject" class="ha-btn ha-btn--sm ha-btn--soft-danger">
                        <i class="fa-solid fa-ban"></i> Từ chối hồ sơ
                    </button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <?php endforeach; endif; ?>
        <?php if (count($hotels) > 30): ?>
        <div style="font-size:12.5px;color:#64748b;text-align:center;margin-top:8px">
            Đang hiển thị 30/<?= count($hotels) ?> khách sạn đầu tiên. Hãy dùng ô tìm kiếm hoặc bộ lọc Tỉnh/Thành để thu hẹp kết quả.
        </div>
        <?php endif; ?>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7"></i> Lịch sử kiểm duyệt gần đây (<?= count($history) ?>)</h2>
        </div>
        <?php if (empty($history)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Chưa có lịch sử kiểm duyệt khách sạn', '', 'fa-clock-rotate-left') : '<div class="ha-empty"><p>Chưa có lịch sử kiểm duyệt.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời gian</th>
                        <th>Khách sạn</th>
                        <th>Người xử lý</th>
                        <th>Hành động</th>
                        <th>Chuyển trạng thái</th>
                        <th>Lý do</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $row):
                        $rRole = function_exists('admGetRoleLabel') ? admGetRoleLabel((string)($row['Vai_Tro_Nguoi_Duyet'] ?? '')) : 'Vận hành';
                    ?>
                    <tr>
                        <td class="adm-nowrap"><?= function_exists('admFormatDateTime') ? e(admFormatDateTime((string)$row['Ngay_Xu_Ly'])) : e((string)$row['Ngay_Xu_Ly']) ?></td>
                        <td><strong>#<?= (int)$row['Ma_Khach_San'] ?> · <?= e((string)$row['Ten_Khach_San']) ?></strong></td>
                        <td>
                            <strong><?= e((string)$row['Ten_Nguoi_Duyet']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= e($rRole) ?></div>
                        </td>
                        <td><?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel_mod_action', (string)$row['Hanh_Dong']) : e((string)$row['Hanh_Dong']) ?></td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel', (string)$row['Trang_Thai_Truoc']) : '' ?>
                            <span>→</span>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('hotel', (string)$row['Trang_Thai_Sau']) : '' ?>
                        </td>
                        <td style="font-size:12.3px"><?= e((string)$row['Ly_Do']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
