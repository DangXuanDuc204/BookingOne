<?php
/**
 * admin/tin-nhan/index.php
 * [BC172 / WR-POST-009] Real DB-Backed Messaging & Support Ticket Inbox
 *
 * Strict RBAC:
 * - Unauthenticated: GET -> 302 login; POST -> 401.
 * - Customer / unauthorized role -> HTTP 403.
 * - hotel_admin: views & replies ONLY to TINNHAN_KHACHSAN threads for assigned hotels (userCanManageHotel()).
 *   Blocked (HTTP 403) from other hotels' threads and from LIEN_HE_HOTRO support tickets.
 * - operator & admin: views & replies to ALL TINNHAN_KHACHSAN threads AND manages LIEN_HE_HOTRO support tickets
 *   (status workflow moi -> dang_xu_ly -> da_phan_hoi -> dong + Phan_Hoi_Nhan_Vien).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/user-management-functions.php';
if (is_file(__DIR__ . '/../../includes/email-queue-functions.php')) {
    require_once __DIR__ . '/../../includes/email-queue-functions.php';
}

if (!isLoggedIn()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || isApiOrJsonRequest()) {
        http_response_code(401);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Vui lòng đăng nhập để truy cập hộp thư quản trị.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$userId     = currentUserId();
$userRole   = currentUserRole();
$isHotelAdm = isHotelAdmin();
$isStaffOps = canAccessOperations(); // operator, admin, super_admin

if (!$isHotelAdm && !$isStaffOps) {
    renderBookingOne403Page('Bạn không có quyền truy cập hộp thư tin nhắn & phiếu hỗ trợ quản trị.');
}

$db   = (new Database())->getConnection();
$csrf = generateCsrfToken();

// Defensive schema presence checks (graceful fallback if migration not yet applied)
$hasMsgTable         = false;
$hasTicketTable      = false;
$hasTicketClassCols  = false;
try {
    $hasMsgTable    = (bool)$db->query("SHOW TABLES LIKE 'TINNHAN_KHACHSAN'")->fetchColumn();
    $hasTicketTable = (bool)$db->query("SHOW TABLES LIKE 'LIEN_HE_HOTRO'")->fetchColumn();
    if ($hasTicketTable) {
        $hasTicketClassCols = (bool)$db->query("SHOW COLUMNS FROM LIEN_HE_HOTRO LIKE 'Phan_Loai'")->fetch(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('[BookingOne][admin/tin-nhan] SHOW TABLES failed: ' . $e->getMessage());
}

// Role-scoped manageable hotels
$manageableHotels = $isHotelAdm
    ? getManageableHotelsForPartner($db, $userId, $userRole)
    : getManageableHotelsForPartner($db, $userId, 'admin');
$allowedHotelIds  = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $manageableHotels);
$allowedHotelMap  = array_flip($allowedHotelIds);
$activeScopeHid   = $isHotelAdm ? resolvePartnerActiveHotelScope($manageableHotels) : 0;

// Active tab parsing + strict hotel_admin isolation from LIEN_HE_HOTRO
$requestedTab = trim((string)($_REQUEST['tab'] ?? 'messages'));
if ($requestedTab === 'tickets' && !$isStaffOps) {
    renderBookingOne403Page(
        'Tài khoản Quản trị khách sạn không có quyền truy cập danh sách phiếu hỗ trợ nền tảng.',
        BASE_URL . 'admin/tin-nhan/',
        'Quay về Tin nhắn khách hàng'
    );
}
$activeTab = ($requestedTab === 'tickets' && $isStaffOps) ? 'tickets' : 'messages';

$actionSuccess = '';
$actionError   = '';

// ── POST Actions (All CSRF-protected) ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    $postAction = trim((string)($_POST['action'] ?? ''));

    // Enforce RBAC BEFORE CSRF or alongside CSRF on forbidden cross-role actions
    if ($postAction === 'update_ticket' && !$isStaffOps) {
        renderBookingOne403Page(
            'Tài khoản Quản trị khách sạn không có quyền xử lý phiếu hỗ trợ nền tảng.',
            BASE_URL . 'admin/tin-nhan/',
            'Quay về Tin nhắn khách hàng'
        );
    }

    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } elseif ($postAction === 'reply_message') {
        $activeTab = 'messages';
        if (!$hasMsgTable) {
            http_response_code(503);
            $actionError = 'Hệ thống tin nhắn khách sạn hiện chưa sẵn sàng.';
        } else {
            $replyHotelId    = is_scalar($_POST['ma_khach_san'] ?? null) ? (int)$_POST['ma_khach_san'] : 0;
            $replyCustomerId = is_scalar($_POST['ma_nguoi_dung'] ?? null) ? (int)$_POST['ma_nguoi_dung'] : 0;
            $replyBookingId  = is_scalar($_POST['ma_dat_phong'] ?? null) ? max(0, (int)$_POST['ma_dat_phong']) : 0;
            $replyContent    = trim((string)($_POST['noi_dung'] ?? ''));

            if ($isHotelAdm) {
                $perm = userCanManageHotel($db, $userId, $userRole, $replyHotelId);
                if (empty($perm['allowed'])) {
                    renderBookingOne403Page(
                        (string)($perm['message'] ?? 'Bạn không có quyền trả lời tin nhắn của khách sạn ngoài phạm vi phân công.'),
                        BASE_URL . 'admin/tin-nhan/',
                        'Quay về Tin nhắn khách hàng'
                    );
                }
            }

            if ($replyHotelId <= 0 || $replyCustomerId <= 0) {
                http_response_code(400);
                $actionError = 'Thiếu thông tin khách sạn hoặc khách hàng cho hội thoại cần phản hồi.';
            } elseif ($replyContent === '' || mb_strlen($replyContent, 'UTF-8') > 2000) {
                http_response_code(400);
                $actionError = 'Nội dung phản hồi không được để trống và tối đa 2.000 ký tự.';
            } else {
                $rlAllowed = true;
                if (function_exists('boRateLimitCheck')) {
                    $rlKey = $userId . '|' . (function_exists('boGetClientIp') ? boGetClientIp() : '0.0.0.0');
                    $rlRes = boRateLimitCheck('admin_inbox_reply', $rlKey, 60, 600);
                    if (empty($rlRes['allowed'])) {
                        $rlAllowed = false;
                        http_response_code(429);
                        $actionError = 'Bạn gửi phản hồi quá nhanh. Vui lòng thử lại sau ' . (int)$rlRes['retry_after'] . ' giây.';
                    }
                }

                if ($rlAllowed) {
                    try {
                        $stKs = $db->prepare('SELECT Ma_Khach_San FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
                        $stKs->execute([':hid' => $replyHotelId]);
                        $stCust = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :cid LIMIT 1');
                        $stCust->execute([':cid' => $replyCustomerId]);

                        if (!$stKs->fetchColumn() || !$stCust->fetchColumn()) {
                            http_response_code(404);
                            $actionError = 'Không tìm thấy khách sạn hoặc tài khoản khách hàng tương ứng.';
                        } else {
                            $validBookingId = null;
                            if ($replyBookingId > 0) {
                                $stBk = $db->prepare('SELECT Ma_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :bid AND Ma_Khach_San = :hid AND Ma_Nguoi_Dung = :cid LIMIT 1');
                                $stBk->execute([':bid' => $replyBookingId, ':hid' => $replyHotelId, ':cid' => $replyCustomerId]);
                                if ($stBk->fetchColumn()) {
                                    $validBookingId = $replyBookingId;
                                }
                            }

                            $senderRoleEnum = $isHotelAdm ? 'hotel_admin' : ($userRole === 'operator' ? 'operator' : 'admin');

                            $db->beginTransaction();
                            $db->prepare("
                                UPDATE TINNHAN_KHACHSAN
                                SET Da_Doc = 1
                                WHERE Ma_Khach_San = :hid
                                  AND Ma_Nguoi_Dung = :cid
                                  AND Vai_Tro_Gui = 'customer'
                                  AND Da_Doc = 0
                            ")->execute([':hid' => $replyHotelId, ':cid' => $replyCustomerId]);

                            $db->prepare("
                                INSERT INTO TINNHAN_KHACHSAN (
                                    Ma_Nguoi_Dung, Ma_Khach_San, Ma_Dat_Phong,
                                    Vai_Tro_Gui, Ma_Nguoi_Gui, Noi_Dung, Da_Doc, Ngay_Gui
                                ) VALUES (
                                    :cid, :hid, :bid,
                                    :role, :sender, :content, 0, NOW()
                                )
                            ")->execute([
                                ':cid'     => $replyCustomerId,
                                ':hid'     => $replyHotelId,
                                ':bid'     => $validBookingId,
                                ':role'    => $senderRoleEnum,
                                ':sender'  => $userId,
                                ':content' => $replyContent,
                            ]);
                            $db->commit();

                            if (function_exists('boLogSecurityAudit')) {
                                boLogSecurityAudit(
                                    $db,
                                    'inbox_staff_reply',
                                    'info',
                                    $userId,
                                    $userRole,
                                    "Phản hồi hội thoại KS #{$replyHotelId} ↔ KH #{$replyCustomerId} (role={$senderRoleEnum})"
                                );
                            }
                            $actionSuccess = 'Đã gửi phản hồi tới khách hàng và đánh dấu đã đọc các tin nhắn trước đó.';
                        }
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        error_log('[BookingOne][WR-POST-009] reply_message failed: ' . $e->getMessage());
                        http_response_code(500);
                        $actionError = 'Lỗi hệ thống khi gửi tin nhắn phản hồi. Vui lòng thử lại.';
                    }
                }
            }
        }
    } elseif ($postAction === 'mark_thread_read') {
        $activeTab = 'messages';
        if ($hasMsgTable) {
            $mkHid = is_scalar($_POST['ma_khach_san'] ?? null) ? (int)$_POST['ma_khach_san'] : 0;
            $mkCid = is_scalar($_POST['ma_nguoi_dung'] ?? null) ? (int)$_POST['ma_nguoi_dung'] : 0;
            if ($isHotelAdm) {
                $perm = userCanManageHotel($db, $userId, $userRole, $mkHid);
                if (empty($perm['allowed'])) {
                    renderBookingOne403Page((string)($perm['message'] ?? 'Không có quyền thao tác hội thoại khách sạn này.'), BASE_URL . 'admin/tin-nhan/', 'Quay về Tin nhắn');
                }
            }
            if ($mkHid > 0 && $mkCid > 0) {
                $db->prepare("
                    UPDATE TINNHAN_KHACHSAN
                    SET Da_Doc = 1
                    WHERE Ma_Khach_San = :hid AND Ma_Nguoi_Dung = :cid AND Vai_Tro_Gui = 'customer' AND Da_Doc = 0
                ")->execute([':hid' => $mkHid, ':cid' => $mkCid]);
                $actionSuccess = 'Đã đánh dấu đã đọc toàn bộ tin nhắn khách hàng trong hội thoại.';
            }
        }
    } elseif ($postAction === 'update_ticket') {
        $activeTab = 'tickets';
        if (!$hasTicketTable) {
            http_response_code(503);
            $actionError = 'Bảng dữ liệu LIEN_HE_HOTRO chưa được khởi tạo.';
        } else {
            $tkRes = boUpdateSupportTicketByStaff($db, $userId, $userRole, $_POST);
            if (!empty($tkRes['success'])) {
                $actionSuccess = (string)$tkRes['message'];
            } else {
                if (!empty($tkRes['http_status']) && (int)$tkRes['http_status'] >= 400) {
                    http_response_code((int)$tkRes['http_status']);
                }
                $actionError = (string)($tkRes['message'] ?? 'Không thể cập nhật phiếu hỗ trợ.');
            }
        }
    } else {
        http_response_code(400);
        $actionError = 'Thao tác không được hỗ trợ.';
    }
}

// ── Filters & Scope Checks ───────────────────────────────────────────────────
$filterHotelId = isset($_GET['switch_hotel_id']) && is_scalar($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) && is_scalar($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
$filterHotelId = max(0, $filterHotelId);

if ($isHotelAdm && $filterHotelId > 0 && !isset($allowedHotelMap[$filterHotelId])) {
    renderBookingOne403Page(
        'Bạn không có quyền xem hộp thư tin nhắn của khách sạn #' . $filterHotelId . ' (ngoài phạm vi được phân công).',
        BASE_URL . 'admin/tin-nhan/',
        'Quay về Tin nhắn khách hàng'
    );
}

$selThreadHid = is_scalar($_REQUEST['thread_hotel_id'] ?? null)
    ? max(0, (int)$_REQUEST['thread_hotel_id'])
    : (is_scalar($_POST['ma_khach_san'] ?? null) ? max(0, (int)$_POST['ma_khach_san']) : 0);
$selThreadCid = is_scalar($_REQUEST['thread_customer_id'] ?? null)
    ? max(0, (int)$_REQUEST['thread_customer_id'])
    : (is_scalar($_POST['ma_nguoi_dung'] ?? null) ? max(0, (int)$_POST['ma_nguoi_dung']) : 0);

if ($isHotelAdm && $selThreadHid > 0 && !isset($allowedHotelMap[$selThreadHid])) {
    renderBookingOne403Page(
        'Bạn không có quyền truy cập hội thoại của khách sạn #' . $selThreadHid . ' (ngoài phạm vi được phân công).',
        BASE_URL . 'admin/tin-nhan/',
        'Quay về Tin nhắn khách hàng'
    );
}

$ticketCategoriesMeta = boGetSupportTicketCategories();
$ticketPrioritiesMeta = boGetSupportTicketPriorities();

$msgSearchQ   = is_string($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';
$unreadOnly   = !empty($_GET['unread_only']);
$ticketStatus = is_string($_GET['ticket_status'] ?? null) ? trim((string)$_GET['ticket_status']) : '';
if (!in_array($ticketStatus, ['', 'moi', 'dang_xu_ly', 'da_phan_hoi', 'dong'], true)) {
    $ticketStatus = '';
}
$ticketCategory = is_string($_GET['ticket_category'] ?? null) ? trim((string)$_GET['ticket_category']) : '';
if ($ticketCategory !== '' && $ticketCategory !== 'prv_only') {
    $normCat = boNormalizeSupportTicketCategory($ticketCategory);
    $ticketCategory = isset($ticketCategoriesMeta[$normCat]) ? $normCat : '';
}
$ticketPriority = is_string($_GET['ticket_priority'] ?? null) ? trim((string)$_GET['ticket_priority']) : '';
if (!in_array($ticketPriority, ['', 'thap', 'trung_binh', 'cao', 'khan_cap'], true)) {
    $ticketPriority = '';
}
$ticketSearchQ = is_string($_GET['tq'] ?? null) ? trim((string)$_GET['tq']) : '';

// ── Load Messaging Summary & Threads ─────────────────────────────────────────
$msgStats = [
    'total_threads'   => 0,
    'unread_messages' => 0,
    'total_messages'  => 0,
];
$threads        = [];
$activeThread   = null;
$threadMessages = [];

if ($hasMsgTable && (!$isHotelAdm || !empty($allowedHotelIds))) {
    try {
        $scopeWhere  = ['1=1'];
        $scopeParams = [];
        if ($isHotelAdm) {
            $inPh = implode(',', array_map('intval', $allowedHotelIds));
            $scopeWhere[] = "tn.Ma_Khach_San IN ({$inPh})";
        }
        $scopeSql = implode(' AND ', $scopeWhere);

        $stStat = $db->prepare("
            SELECT COUNT(DISTINCT CONCAT(tn.Ma_Khach_San, ':', tn.Ma_Nguoi_Dung)) AS total_threads,
                   COUNT(*) AS total_messages,
                   COALESCE(SUM(CASE WHEN tn.Vai_Tro_Gui = 'customer' AND tn.Da_Doc = 0 THEN 1 ELSE 0 END), 0) AS unread_messages
            FROM TINNHAN_KHACHSAN tn
            WHERE {$scopeSql}
        ");
        $stStat->execute($scopeParams);
        $sr = $stStat->fetch(PDO::FETCH_ASSOC) ?: [];
        $msgStats['total_threads']   = (int)($sr['total_threads'] ?? 0);
        $msgStats['total_messages']  = (int)($sr['total_messages'] ?? 0);
        $msgStats['unread_messages'] = (int)($sr['unread_messages'] ?? 0);

        $thWhere  = $scopeWhere;
        $thParams = $scopeParams;
        if ($filterHotelId > 0) {
            $thWhere[]         = 'tn.Ma_Khach_San = :fhid';
            $thParams[':fhid'] = $filterHotelId;
        }
        if ($msgSearchQ !== '') {
            $qLike = '%' . $msgSearchQ . '%';
            $thWhere[]       = '(nd.Ho_Ten LIKE :q1 OR nd.Email LIKE :q2 OR ks.Ten_Khach_San LIKE :q3 OR tn.Noi_Dung LIKE :q4)';
            $thParams[':q1'] = $qLike;
            $thParams[':q2'] = $qLike;
            $thParams[':q3'] = $qLike;
            $thParams[':q4'] = $qLike;
        }
        $thWhereSql = implode(' AND ', $thWhere);
        $havingSql  = $unreadOnly ? 'HAVING Unread_Count > 0' : '';

        $stThreads = $db->prepare("
            SELECT tn.Ma_Khach_San,
                   tn.Ma_Nguoi_Dung,
                   ks.Ten_Khach_San,
                   nd.Ho_Ten AS Customer_Name,
                   nd.Email AS Customer_Email,
                   nd.So_Dien_Thoai AS Customer_Phone,
                   COUNT(*) AS Total_Messages,
                   COALESCE(SUM(CASE WHEN tn.Vai_Tro_Gui = 'customer' AND tn.Da_Doc = 0 THEN 1 ELSE 0 END), 0) AS Unread_Count,
                   MAX(tn.Ngay_Gui) AS Last_Message_At,
                   MAX(tn.Ma_Tin_Nhan) AS Last_Message_Id,
                   MAX(tn.Ma_Dat_Phong) AS Latest_Booking_Id
            FROM TINNHAN_KHACHSAN tn
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = tn.Ma_Khach_San
            JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = tn.Ma_Nguoi_Dung
            WHERE {$thWhereSql}
            GROUP BY tn.Ma_Khach_San, tn.Ma_Nguoi_Dung, ks.Ten_Khach_San, nd.Ho_Ten, nd.Email, nd.So_Dien_Thoai
            {$havingSql}
            ORDER BY Unread_Count DESC, Last_Message_At DESC
            LIMIT 80
        ");
        $stThreads->execute($thParams);
        $threads = $stThreads->fetchAll(PDO::FETCH_ASSOC);

        // Fetch last message snippets cleanly in one query
        if (!empty($threads)) {
            $lastIds = array_values(array_unique(array_filter(array_map(
                static fn(array $r): int => (int)($r['Last_Message_Id'] ?? 0),
                $threads
            ))));
            $lastMsgMap = [];
            if (!empty($lastIds)) {
                $lIn = implode(',', $lastIds);
                $stLast = $db->query("SELECT Ma_Tin_Nhan, Noi_Dung, Vai_Tro_Gui FROM TINNHAN_KHACHSAN WHERE Ma_Tin_Nhan IN ({$lIn})");
                foreach ($stLast->fetchAll(PDO::FETCH_ASSOC) as $lm) {
                    $lastMsgMap[(int)$lm['Ma_Tin_Nhan']] = $lm;
                }
            }
            foreach ($threads as &$thRow) {
                $lm = $lastMsgMap[(int)$thRow['Last_Message_Id']] ?? null;
                $thRow['Last_Snippet'] = $lm ? (string)$lm['Noi_Dung'] : '';
                $thRow['Last_Role']    = $lm ? (string)$lm['Vai_Tro_Gui'] : 'customer';
            }
            unset($thRow);
        }

        // Auto-select first thread if none explicitly selected
        if ($selThreadHid === 0 && $selThreadCid === 0 && !empty($threads)) {
            $selThreadHid = (int)$threads[0]['Ma_Khach_San'];
            $selThreadCid = (int)$threads[0]['Ma_Nguoi_Dung'];
        }

        // Load selected thread details & mark unread customer messages as read when opened
        if ($selThreadHid > 0 && $selThreadCid > 0) {
            $canOpenThread = !$isHotelAdm || isset($allowedHotelMap[$selThreadHid]);
            if ($canOpenThread) {
                foreach ($threads as $thRow) {
                    if ((int)$thRow['Ma_Khach_San'] === $selThreadHid && (int)$thRow['Ma_Nguoi_Dung'] === $selThreadCid) {
                        $activeThread = $thRow;
                        break;
                    }
                }
                if (!$activeThread) {
                    $stMeta = $db->prepare("
                        SELECT ks.Ma_Khach_San, ks.Ten_Khach_San,
                               nd.Ma_Nguoi_Dung, nd.Ho_Ten AS Customer_Name, nd.Email AS Customer_Email, nd.So_Dien_Thoai AS Customer_Phone
                        FROM KHACHSAN ks
                        JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = :cid
                        WHERE ks.Ma_Khach_San = :hid
                        LIMIT 1
                    ");
                    $stMeta->execute([':cid' => $selThreadCid, ':hid' => $selThreadHid]);
                    $metaRow = $stMeta->fetch(PDO::FETCH_ASSOC);
                    if ($metaRow) {
                        $activeThread = array_merge($metaRow, ['Unread_Count' => 0, 'Latest_Booking_Id' => 0]);
                    }
                }

                if ($activeThread) {
                    // Mark customer messages as read when viewing an active thread on messages tab
                    if ($activeTab === 'messages') {
                        $stMark = $db->prepare("
                            UPDATE TINNHAN_KHACHSAN
                            SET Da_Doc = 1
                            WHERE Ma_Khach_San = :hid
                              AND Ma_Nguoi_Dung = :cid
                              AND Vai_Tro_Gui = 'customer'
                              AND Da_Doc = 0
                        ");
                        $stMark->execute([':hid' => $selThreadHid, ':cid' => $selThreadCid]);
                        $markedNow = $stMark->rowCount();
                        if ($markedNow > 0) {
                            $msgStats['unread_messages'] = max(0, $msgStats['unread_messages'] - $markedNow);
                            foreach ($threads as &$thRow) {
                                if ((int)$thRow['Ma_Khach_San'] === $selThreadHid && (int)$thRow['Ma_Nguoi_Dung'] === $selThreadCid) {
                                    $thRow['Unread_Count'] = 0;
                                }
                            }
                            unset($thRow);
                        }
                    }

                    $stMsgs = $db->prepare("
                        SELECT tn.*,
                               u.Ho_Ten AS Sender_Name,
                               dp.Ma_Don_Dat_Phong
                        FROM TINNHAN_KHACHSAN tn
                        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = tn.Ma_Nguoi_Gui
                        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tn.Ma_Dat_Phong
                        WHERE tn.Ma_Khach_San = :hid
                          AND tn.Ma_Nguoi_Dung = :cid
                        ORDER BY tn.Ngay_Gui ASC, tn.Ma_Tin_Nhan ASC
                        LIMIT 200
                    ");
                    $stMsgs->execute([':hid' => $selThreadHid, ':cid' => $selThreadCid]);
                    $threadMessages = $stMsgs->fetchAll(PDO::FETCH_ASSOC);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][admin/tin-nhan] Load threads failed: ' . $e->getMessage());
        if ($actionError === '') {
            $actionError = 'Không thể tải danh sách hội thoại tin nhắn.';
        }
    }
}

// ── Load Support Tickets (Operator & Admin ONLY) ─────────────────────────────
$ticketStats = [
    'total'       => 0,
    'moi'         => 0,
    'dang_xu_ly'  => 0,
    'da_phan_hoi' => 0,
    'dong'        => 0,
    'prv_total'   => 0,
];
$ticketsList = [];
$pdplRetentionByUid = [];
if ($isStaffOps && $hasTicketTable) {
    try {
        $stTkCnt = $db->query('SELECT Trang_Thai, COUNT(*) AS cnt FROM LIEN_HE_HOTRO GROUP BY Trang_Thai');
        foreach ($stTkCnt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
            $k = (string)$cr['Trang_Thai'];
            $v = (int)$cr['cnt'];
            if (isset($ticketStats[$k])) {
                $ticketStats[$k] = $v;
            }
            $ticketStats['total'] += $v;
        }
        $prvSql = $hasTicketClassCols
            ? "SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Ma_Ticket LIKE 'PRV-%' OR Phan_Loai = 'du_lieu_ca_nhan'"
            : "SELECT COUNT(*) FROM LIEN_HE_HOTRO WHERE Ma_Ticket LIKE 'PRV-%'";
        $ticketStats['prv_total'] = (int)$db->query($prvSql)->fetchColumn();

        $tkWhere  = ['1=1'];
        $tkParams = [];
        if ($ticketStatus !== '') {
            $tkWhere[]         = 'lh.Trang_Thai = :tst';
            $tkParams[':tst']  = $ticketStatus;
        }
        if ($ticketCategory === 'prv_only' || $ticketCategory === 'du_lieu_ca_nhan') {
            $tkWhere[] = $hasTicketClassCols
                ? "(lh.Phan_Loai = 'du_lieu_ca_nhan' OR lh.Ma_Ticket LIKE 'PRV-%')"
                : "lh.Ma_Ticket LIKE 'PRV-%'";
        } elseif ($ticketCategory === 'chung' && $hasTicketClassCols) {
            $tkWhere[] = "(lh.Phan_Loai = 'chung' AND lh.Ma_Ticket NOT LIKE 'PRV-%')";
        } elseif ($ticketCategory !== '' && $hasTicketClassCols) {
            $tkWhere[]        = 'lh.Phan_Loai = :tcat';
            $tkParams[':tcat'] = $ticketCategory;
        }
        if ($ticketPriority !== '' && $hasTicketClassCols) {
            $tkWhere[]        = 'lh.Muc_Do_Uu_Tien = :tprio';
            $tkParams[':tprio'] = $ticketPriority;
        }
        if ($ticketSearchQ !== '') {
            $tqLike = '%' . $ticketSearchQ . '%';
            $tkWhere[]         = '(lh.Ma_Ticket LIKE :tq1 OR lh.Ho_Ten LIKE :tq2 OR lh.Email LIKE :tq3 OR lh.Chu_De LIKE :tq4 OR lh.Noi_Dung LIKE :tq5)';
            $tkParams[':tq1']  = $tqLike;
            $tkParams[':tq2']  = $tqLike;
            $tkParams[':tq3']  = $tqLike;
            $tkParams[':tq4']  = $tqLike;
            $tkParams[':tq5']  = $tqLike;
        }
        $tkWhereSql = implode(' AND ', $tkWhere);
        $tkOrderSql = $hasTicketClassCols
            ? "FIELD(lh.Trang_Thai, 'moi', 'dang_xu_ly', 'da_phan_hoi', 'dong'), FIELD(lh.Muc_Do_Uu_Tien, 'khan_cap', 'cao', 'trung_binh', 'thap'), lh.Ngay_Tao DESC"
            : "FIELD(lh.Trang_Thai, 'moi', 'dang_xu_ly', 'da_phan_hoi', 'dong'), lh.Ngay_Tao DESC";

        $stTks = $db->prepare("
            SELECT lh.*,
                   u_staff.Ho_Ten AS Staff_Name,
                   u_cust.Ho_Ten AS Account_Name
            FROM LIEN_HE_HOTRO lh
            LEFT JOIN NGUOIDUNG u_staff ON u_staff.Ma_Nguoi_Dung = lh.Ma_Nguoi_Xu_Ly
            LEFT JOIN NGUOIDUNG u_cust  ON u_cust.Ma_Nguoi_Dung  = lh.Ma_Nguoi_Dung
            WHERE {$tkWhereSql}
            ORDER BY {$tkOrderSql}
            LIMIT 80
        ");
        $stTks->execute($tkParams);
        $ticketsList = $stTks->fetchAll(PDO::FETCH_ASSOC);

        // [BC178 / PDPL-GAP-01] Pre-load live PDPL retention/dispute summaries for PRV-* / PDPL tickets
        foreach ($ticketsList as $tkRowItem) {
            $tkCodeItem = strtoupper(trim((string)($tkRowItem['Ma_Ticket'] ?? '')));
            $tkCatItem  = (string)($tkRowItem['Phan_Loai'] ?? '');
            $tkUidItem  = (int)($tkRowItem['Ma_Nguoi_Dung'] ?? 0);
            if ($tkUidItem > 0 && (str_starts_with($tkCodeItem, 'PRV-') || $tkCatItem === 'du_lieu_ca_nhan')) {
                if (!isset($pdplRetentionByUid[$tkUidItem])) {
                    $pdplRetentionByUid[$tkUidItem] = boGetUserPdplRetentionSummary($db, $tkUidItem);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[BookingOne][admin/tin-nhan] Load tickets failed: ' . $e->getMessage());
    }
}

$ticketStatusMeta = [
    'moi'         => ['label' => 'Mới tiếp nhận', 'badge' => 'ha-badge--amber'],
    'dang_xu_ly'  => ['label' => 'Đang xử lý',    'badge' => 'ha-badge--blue'],
    'da_phan_hoi' => ['label' => 'Đã phản hồi',   'badge' => 'ha-badge--green'],
    'dong'        => ['label' => 'Đã đóng',       'badge' => 'ha-badge--slate'],
];

$roleLabelMap = [
    'customer'    => ['label' => 'Khách hàng',    'bg' => '#f1f5f9', 'fg' => '#334155'],
    'hotel_admin' => ['label' => 'Quản trị KS',   'bg' => '#dbeafe', 'fg' => '#1d4ed8'],
    'operator'    => ['label' => 'Vận hành CSKH', 'bg' => '#fef3c7', 'fg' => '#92400e'],
    'admin'       => ['label' => 'Admin Tổng',    'bg' => '#dcfce7', 'fg' => '#166534'],
];

$fmtInboxDT = static function (?string $dt): string {
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('d/m/Y H:i', $ts) : $dt;
};

$pageTitle = ($isHotelAdm ? 'Tin nhắn khách hàng' : 'Tin nhắn & Phiếu hỗ trợ') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<style>
.bo-inbox-grid {
    display: grid;
    grid-template-columns: minmax(270px, 340px) 1fr;
    gap: 16px;
    align-items: start;
}
@media (max-width: 960px) {
    .bo-inbox-grid { grid-template-columns: 1fr; }
}
.bo-thread-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 600px;
    overflow-y: auto;
    padding-right: 2px;
}
.bo-thread-item {
    display: block;
    text-decoration: none;
    padding: 12px 13px;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #0f172a;
    transition: border-color .15s, background .15s;
}
.bo-thread-item:hover { border-color: #93c5fd; background: #f8fafc; }
.bo-thread-item.is-active { border-color: #2563eb; background: #eff6ff; box-shadow: 0 0 0 2px rgba(37,99,235,.1); }
.bo-chat-stream {
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-height: 440px;
    overflow-y: auto;
    padding: 14px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    margin-bottom: 14px;
}
.bo-chat-bubble {
    max-width: 82%;
    padding: 10px 13px;
    border-radius: 12px;
    font-size: 13.2px;
    line-height: 1.5;
    word-break: break-word;
}
.bo-chat-bubble--customer {
    align-self: flex-start;
    background: #fff;
    border: 1px solid #cbd5e1;
    color: #0f172a;
}
.bo-chat-bubble--staff {
    align-self: flex-end;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    color: #0f172a;
}
.bo-ticket-card {
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 16px;
    background: #fff;
    margin-bottom: 12px;
}
</style>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-comments"></i> <?= $isHotelAdm ? 'HỘP THƯ ĐỐI TÁC KHÁCH SẠN' : 'TRUNG TÂM TIN NHẮN &amp; CSKH' ?></span>
            <h1><?= $isHotelAdm ? 'Tin nhắn khách hàng' : 'Tin nhắn khách sạn &amp; Phiếu hỗ trợ' ?></h1>
            <p>
                <?php if ($isHotelAdm): ?>
                    Tiếp nhận và phản hồi trực tiếp tin nhắn khách hàng gửi tới các khách sạn thuộc phạm vi phân công của bạn.
                <?php else: ?>
                    Quản lý toàn bộ hội thoại giữa khách hàng với các khách sạn và xử lý phiếu liên hệ hỗ trợ nền tảng.
                <?php endif; ?>
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=messages" class="ha-btn ha-btn--sm <?= $activeTab === 'messages' ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                <i class="fa-solid fa-message"></i> Tin nhắn KS (<?= (int)$msgStats['unread_messages'] ?> chưa đọc)
            </a>
            <?php if ($isStaffOps): ?>
            <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=tickets" class="ha-btn ha-btn--sm <?= $activeTab === 'tickets' ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                <i class="fa-solid fa-ticket"></i> Phiếu hỗ trợ (<?= (int)($ticketStats['moi'] + $ticketStats['dang_xu_ly']) ?> đang mở)
            </a>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <!-- KPI Strip -->
    <?php if ($isHotelAdm): ?>
    <section class="ha-grid-3">
        <div class="ha-card ha-card--tight">
            <div style="font-size:12px;font-weight:700;color:#64748b">Tổng hội thoại khách hàng</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)$msgStats['total_threads'] ?></div>
            <div style="font-size:11.5px;color:#64748b">Trong <?= count($manageableHotels) ?> khách sạn được phân công</div>
        </div>
        <div class="ha-card ha-card--tight" style="<?= (int)$msgStats['unread_messages'] > 0 ? 'border-left:3px solid #d97706;' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Tin nhắn khách chưa đọc</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)$msgStats['unread_messages'] ?></div>
            <div style="font-size:11.5px;color:#64748b">Tự động đánh dấu đã đọc khi mở hội thoại</div>
        </div>
        <div class="ha-card ha-card--tight">
            <div style="font-size:12px;font-weight:700;color:#64748b">Tổng số tin nhắn</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)$msgStats['total_messages'] ?></div>
            <div style="font-size:11.5px;color:#64748b">Lịch sử trao đổi khách hàng &amp; khách sạn</div>
        </div>
    </section>
    <?php else: ?>
    <section class="ha-grid-4">
        <div class="ha-card ha-card--tight" style="<?= (int)$msgStats['unread_messages'] > 0 ? 'border-left:3px solid #d97706;' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Hội thoại khách – KS</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)$msgStats['total_threads'] ?></div>
            <div style="font-size:11.5px;color:<?= (int)$msgStats['unread_messages'] > 0 ? '#b45309' : '#64748b' ?>;font-weight:600"><?= (int)$msgStats['unread_messages'] ?> tin chưa đọc</div>
        </div>
        <div class="ha-card ha-card--tight" style="<?= (int)$ticketStats['moi'] > 0 ? 'border-left:3px solid #d97706;' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Phiếu hỗ trợ mới</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)$ticketStats['moi'] ?></div>
            <div style="font-size:11.5px;color:#64748b">Cần tiếp nhận xử lý</div>
        </div>
        <div class="ha-card ha-card--tight">
            <div style="font-size:12px;font-weight:700;color:#64748b">Đang xử lý</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)$ticketStats['dang_xu_ly'] ?></div>
            <div style="font-size:11.5px;color:#64748b">Nhân viên đang theo dõi</div>
        </div>
        <div class="ha-card ha-card--tight">
            <div style="font-size:12px;font-weight:700;color:#64748b">Đã phản hồi / Đóng</div>
            <div style="font-size:24px;font-weight:800;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums"><?= (int)($ticketStats['da_phan_hoi'] + $ticketStats['dong']) ?></div>
            <div style="font-size:11.5px;color:#64748b">Tổng <?= (int)$ticketStats['total'] ?> phiếu hỗ trợ</div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'messages'): ?>
    <!-- ═══ TAB 1: INBOX ═══ -->
    <?php if (!$hasMsgTable): ?>
    <section class="ha-card">
        <div class="ha-empty">
            <i class="fa-solid fa-comments"></i>
            <div>Hộp thư tin nhắn khách sạn hiện chưa sẵn sàng. Vui lòng liên hệ Quản trị viên hệ thống.</div>
        </div>
    </section>
    <?php else: ?>
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/tin-nhan/" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end">
            <input type="hidden" name="tab" value="messages">
            <div>
                <label class="ha-label" for="tnFilterQ">Tìm kiếm hội thoại</label>
                <input id="tnFilterQ" type="text" name="q" class="ha-input" value="<?= e($msgSearchQ) ?>" placeholder="Tên khách, email, khách sạn, nội dung...">
            </div>
            <?php if ($isHotelAdm): ?>
            <input type="hidden" name="hotel_id" value="<?= (int)($filterHotelId ?: $activeScopeHid) ?>">
            <?php else: ?>
            <div>
                <label class="ha-label" for="tnFilterHotel">Khách sạn</label>
                <select id="tnFilterHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả khách sạn</option>
                    <?php foreach ($manageableHotels as $mh): ?>
                    <option value="<?= (int)$mh['Ma_Khach_San'] ?>" <?= (int)$mh['Ma_Khach_San'] === $filterHotelId ? 'selected' : '' ?>>
                        #<?= (int)$mh['Ma_Khach_San'] ?> · <?= e((string)$mh['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div style="display:flex;align-items:center;gap:8px;padding-bottom:6px">
                <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:700;color:#334155;cursor:pointer">
                    <input type="checkbox" name="unread_only" value="1" <?= $unreadOnly ? 'checked' : '' ?>>
                    <span>Chỉ hiện hội thoại chưa đọc</span>
                </label>
            </div>
            <div style="display:flex;gap:8px">
                <button type="submit" class="ha-btn ha-btn--primary" style="flex:1"><i class="fa-solid fa-filter"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=messages" class="ha-btn ha-btn--soft">Làm mới</a>
            </div>
        </form>
    </section>

    <div class="bo-inbox-grid">
        <!-- Left column: Thread List -->
        <section class="ha-card">
            <div class="ha-card-head">
                <h2 class="ha-card-title">Hội thoại (<?= count($threads) ?>)</h2>
            </div>
            <?php if (empty($threads)): ?>
            <div class="ha-empty" style="padding:24px 12px">
                <i class="fa-regular fa-comments"></i>
                <div>Chưa có hội thoại tin nhắn nào trong phạm vi đang chọn.</div>
            </div>
            <?php else: ?>
            <div class="bo-thread-list">
                <?php foreach ($threads as $th):
                    $tHid = (int)$th['Ma_Khach_San'];
                    $tCid = (int)$th['Ma_Nguoi_Dung'];
                    $isCur = ($tHid === $selThreadHid && $tCid === $selThreadCid);
                    $uCnt  = (int)$th['Unread_Count'];
                    $thUrl = BASE_URL . 'admin/tin-nhan/?' . http_build_query(array_filter([
                        'tab'                => 'messages',
                        'hotel_id'           => $filterHotelId > 0 ? $filterHotelId : null,
                        'q'                  => $msgSearchQ !== '' ? $msgSearchQ : null,
                        'unread_only'        => $unreadOnly ? '1' : null,
                        'thread_hotel_id'    => $tHid,
                        'thread_customer_id' => $tCid,
                    ], static fn($v) => $v !== null));
                ?>
                <a href="<?= e($thUrl) ?>" class="bo-thread-item <?= $isCur ? 'is-active' : '' ?>">
                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
                        <div style="font-weight:800;font-size:13.4px;color:#0f172a"><?= e((string)$th['Customer_Name']) ?></div>
                        <?php if ($uCnt > 0): ?>
                        <span class="ha-badge ha-badge--amber"><?= $uCnt ?> mới</span>
                        <?php else: ?>
                        <span style="font-size:11px;color:#64748b"><?= (int)$th['Total_Messages'] ?> tin</span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:11.8px;font-weight:700;color:#0284c7;margin-top:2px">
                        <i class="fa-solid fa-hotel"></i> #<?= $tHid ?> · <?= e((string)$th['Ten_Khach_San']) ?>
                    </div>
                    <div style="font-size:12px;color:#475569;margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                        <?= $th['Last_Role'] !== 'customer' ? '<strong>Bạn/CSKH:</strong> ' : '' ?><?= e(mb_substr((string)$th['Last_Snippet'], 0, 72, 'UTF-8')) ?>
                    </div>
                    <div style="font-size:11px;color:#94a3b8;margin-top:4px"><?= e($fmtInboxDT((string)$th['Last_Message_At'])) ?></div>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>

        <!-- Right column: Active Thread Conversation & Reply Box -->
        <section class="ha-card">
            <?php if (!$activeThread): ?>
            <div class="ha-empty" style="padding:42px 16px">
                <i class="fa-regular fa-envelope-open"></i>
                <div>Chọn một hội thoại ở cột bên trái để xem lịch sử trao đổi và gửi phản hồi cho khách hàng.</div>
            </div>
            <?php else: ?>
            <div class="ha-card-head">
                <div>
                    <h2 class="ha-card-title">
                        <?= e((string)$activeThread['Customer_Name']) ?>
                        <span style="font-weight:600;color:#64748b;font-size:13px">(#<?= (int)$activeThread['Ma_Nguoi_Dung'] ?> · <?= e((string)$activeThread['Customer_Email']) ?>)</span>
                    </h2>
                    <p class="ha-card-sub">
                        <i class="fa-solid fa-hotel" style="color:#0284c7"></i> #<?= (int)$activeThread['Ma_Khach_San'] ?> · <?= e((string)$activeThread['Ten_Khach_San']) ?>
                        <?php if (!empty($activeThread['Customer_Phone'])): ?>
                            · <i class="fa-solid fa-phone"></i> <?= e((string)$activeThread['Customer_Phone']) ?>
                        <?php endif; ?>
                    </p>
                </div>
                <form method="POST" action="<?= BASE_URL ?>admin/tin-nhan/?tab=messages&amp;thread_hotel_id=<?= (int)$activeThread['Ma_Khach_San'] ?>&amp;thread_customer_id=<?= (int)$activeThread['Ma_Nguoi_Dung'] ?>" style="margin:0">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="mark_thread_read">
                    <input type="hidden" name="ma_khach_san" value="<?= (int)$activeThread['Ma_Khach_San'] ?>">
                    <input type="hidden" name="ma_nguoi_dung" value="<?= (int)$activeThread['Ma_Nguoi_Dung'] ?>">
                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft"><i class="fa-solid fa-check-double"></i> Đánh dấu đã đọc</button>
                </form>
            </div>

            <div class="bo-chat-stream" id="boChatStream">
                <?php if (empty($threadMessages)): ?>
                <div style="text-align:center;color:#64748b;padding:20px;font-size:13px">Chưa có tin nhắn nào trong hội thoại này.</div>
                <?php else: ?>
                    <?php foreach ($threadMessages as $mItem):
                        $mRole   = (string)($mItem['Vai_Tro_Gui'] ?? 'customer');
                        $isCust  = ($mRole === 'customer');
                        $rmMeta  = $roleLabelMap[$mRole] ?? ['label' => $mRole, 'bg' => '#f1f5f9', 'fg' => '#334155'];
                    ?>
                    <div class="bo-chat-bubble <?= $isCust ? 'bo-chat-bubble--customer' : 'bo-chat-bubble--staff' ?>">
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:5px;font-size:11.4px">
                            <span class="ha-badge" style="background:<?= e($rmMeta['bg']) ?>;color:<?= e($rmMeta['fg']) ?>;font-size:10.5px;padding:2px 7px"><?= e($rmMeta['label']) ?></span>
                            <strong><?= e((string)($mItem['Sender_Name'] ?: ('#' . (int)$mItem['Ma_Nguoi_Gui']))) ?></strong>
                            <span style="color:#64748b">· <?= e($fmtInboxDT((string)$mItem['Ngay_Gui'])) ?></span>
                            <?php if (!empty($mItem['Ma_Don_Dat_Phong'])): ?>
                            <span class="ha-badge ha-badge--blue" style="font-size:10.5px;padding:1.5px 6px">Đơn <?= e((string)$mItem['Ma_Don_Dat_Phong']) ?></span>
                            <?php endif; ?>
                        </div>
                        <div><?= nl2br(e((string)$mItem['Noi_Dung'])) ?></div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <form method="POST" action="<?= BASE_URL ?>admin/tin-nhan/?tab=messages&amp;thread_hotel_id=<?= (int)$activeThread['Ma_Khach_San'] ?>&amp;thread_customer_id=<?= (int)$activeThread['Ma_Nguoi_Dung'] ?>">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="reply_message">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$activeThread['Ma_Khach_San'] ?>">
                <input type="hidden" name="ma_nguoi_dung" value="<?= (int)$activeThread['Ma_Nguoi_Dung'] ?>">
                <input type="hidden" name="ma_dat_phong" value="<?= (int)($activeThread['Latest_Booking_Id'] ?? 0) ?>">

                <label class="ha-label" for="inpStaffReply">Gửi phản hồi tới <?= e((string)$activeThread['Customer_Name']) ?></label>
                <textarea id="inpStaffReply" name="noi_dung" rows="3" required maxlength="2000" class="ha-textarea" placeholder="Nhập nội dung phản hồi rõ ràng, lịch sự cho khách hàng..."></textarea>
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:10px">
                    <span style="font-size:12px;color:#64748b">
                        Gửi dưới vai trò: <strong><?= e($isHotelAdm ? 'Quản trị khách sạn' : ($userRole === 'operator' ? 'Vận hành CSKH' : 'Admin Tổng')) ?></strong>
                    </span>
                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-paper-plane"></i> Gửi phản hồi</button>
                </div>
            </form>
            <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
            (function(){ var s = document.getElementById('boChatStream'); if (s) s.scrollTop = s.scrollHeight; })();
            </script>
            <?php endif; ?>
        </section>
    </div>
    <?php endif; ?>

    <?php elseif ($activeTab === 'tickets' && $isStaffOps): ?>
    <!-- ═══ TAB 2: SUPPORT TICKETS (Operator & Admin ONLY) ═══ -->
    <?php if (!$hasTicketTable): ?>
    <section class="ha-card">
        <div class="ha-empty">
            <i class="fa-solid fa-ticket"></i>
            <div>Hệ thống phiếu liên hệ hỗ trợ hiện chưa sẵn sàng. Vui lòng liên hệ Quản trị viên hệ thống.</div>
        </div>
    </section>
    <?php else: ?>
    <section class="ha-card ha-card--tight">
        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px">
            <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=tickets" class="ha-btn ha-btn--sm <?= ($ticketStatus === '' && $ticketCategory === '' && $ticketPriority === '') ? 'ha-btn--primary' : 'ha-btn--soft' ?>">Tất cả (<?= (int)$ticketStats['total'] ?>)</a>
            <?php foreach ($ticketStatusMeta as $stKey => $stInfo): ?>
            <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=tickets&amp;ticket_status=<?= urlencode($stKey) ?>" class="ha-btn ha-btn--sm <?= ($ticketStatus === $stKey && $ticketCategory !== 'prv_only') ? 'ha-btn--primary' : 'ha-btn--soft' ?>">
                <?= e($stInfo['label']) ?> (<?= (int)($ticketStats[$stKey] ?? 0) ?>)
            </a>
            <?php endforeach; ?>
            <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=tickets&amp;ticket_category=prv_only" class="ha-btn ha-btn--sm <?= $ticketCategory === 'prv_only' ? 'ha-btn--primary' : 'ha-btn--outline' ?>">
                <i class="fa-solid fa-user-shield"></i> Quyền dữ liệu PDPL / PRV-* (<?= (int)$ticketStats['prv_total'] ?>)
            </a>
        </div>
        <form method="GET" action="<?= BASE_URL ?>admin/tin-nhan/" style="display:grid;grid-template-columns:minmax(200px,1.5fr) repeat(2,minmax(160px,1fr)) auto auto;gap:10px;align-items:end">
            <input type="hidden" name="tab" value="tickets">
            <input type="hidden" name="ticket_status" value="<?= e($ticketStatus) ?>">
            <div>
                <label class="ha-label" for="tnTicketSearchQ">Tìm phiếu hỗ trợ</label>
                <input id="tnTicketSearchQ" type="text" name="tq" class="ha-input" value="<?= e($ticketSearchQ) ?>" placeholder="Mã ticket (LH-..., PRV-...), họ tên, email, chủ đề...">
            </div>
            <div>
                <label class="ha-label" for="tnTicketCat">Phân loại phiếu</label>
                <select id="tnTicketCat" name="ticket_category" class="ha-select">
                    <option value="">Tất cả phân loại</option>
                    <option value="prv_only" <?= $ticketCategory === 'prv_only' ? 'selected' : '' ?>>Chỉ phiếu PDPL (PRV-*)</option>
                    <?php foreach ($ticketCategoriesMeta as $catKey => $catMeta): ?>
                    <option value="<?= e($catKey) ?>" <?= $ticketCategory === $catKey ? 'selected' : '' ?>><?= e($catMeta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label" for="tnTicketPrio">Mức độ ưu tiên</label>
                <select id="tnTicketPrio" name="ticket_priority" class="ha-select">
                    <option value="">Tất cả mức độ</option>
                    <?php foreach ($ticketPrioritiesMeta as $prKey => $prMeta): ?>
                    <option value="<?= e($prKey) ?>" <?= $ticketPriority === $prKey ? 'selected' : '' ?>><?= e($prMeta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
            <a href="<?= BASE_URL ?>admin/tin-nhan/?tab=tickets" class="ha-btn ha-btn--soft">Đặt lại</a>
        </form>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách Phiếu liên hệ hỗ trợ (<?= count($ticketsList) ?>)</h2>
                <p class="ha-card-sub">Quy trình xử lý chuẩn: <strong>Mới tiếp nhận → Đang xử lý → Đã phản hồi → Đã đóng</strong>. Khi phản hồi/đóng phiếu, hệ thống tự động xếp hàng đợi email thông báo khách hàng và bảo toàn phản hồi cũ nếu để trống.</p>
            </div>
        </div>

        <?php if (empty($ticketsList)): ?>
        <div class="ha-empty">
            <i class="fa-solid fa-ticket"></i>
            <div>Không có phiếu hỗ trợ nào phù hợp bộ lọc hiện tại.</div>
        </div>
        <?php else: ?>
            <?php
            $tkFilterQs = http_build_query(array_filter([
                'tab'             => 'tickets',
                'ticket_status'   => $ticketStatus !== '' ? $ticketStatus : null,
                'ticket_category' => $ticketCategory !== '' ? $ticketCategory : null,
                'ticket_priority' => $ticketPriority !== '' ? $ticketPriority : null,
                'tq'              => $ticketSearchQ !== '' ? $ticketSearchQ : null,
            ], static fn($v) => $v !== null));
            foreach ($ticketsList as $tk):
                $tkId     = (int)$tk['Ma_Lien_He'];
                $tkCode   = (string)$tk['Ma_Ticket'];
                $tkSt     = (string)($tk['Trang_Thai'] ?? 'moi');
                $tkMeta   = $ticketStatusMeta[$tkSt] ?? ['label' => $tkSt, 'badge' => 'ha-badge--slate'];
                $tkCat    = boNormalizeSupportTicketCategory((string)($tk['Phan_Loai'] ?? ''), $tkCode);
                $tkCatMeta = $ticketCategoriesMeta[$tkCat] ?? ['label' => 'Chung / Khác', 'badge' => 'ha-badge--slate'];
                $isPrvPrefix = str_starts_with(strtoupper(trim($tkCode)), 'PRV-');
                $rawPrio  = trim((string)($tk['Muc_Do_Uu_Tien'] ?? ''));
                if ($rawPrio === '' || ($isPrvPrefix && $rawPrio === 'trung_binh' && empty($tk['Ma_Nguoi_Xu_Ly']))) {
                    $tkPrio = $isPrvPrefix ? 'cao' : 'trung_binh';
                } else {
                    $tkPrio = $rawPrio;
                }
                $tkPrioMeta = $ticketPrioritiesMeta[$tkPrio] ?? ['label' => 'Trung bình', 'badge' => 'ha-badge--blue'];
                $isPrvTicket = $isPrvPrefix || $tkCat === 'du_lieu_ca_nhan';
                $tkCustUid   = (int)($tk['Ma_Nguoi_Dung'] ?? 0);
                $pdplSummary = ($isPrvTicket && $tkCustUid > 0 && isset($pdplRetentionByUid[$tkCustUid]))
                    ? $pdplRetentionByUid[$tkCustUid]
                    : null;
            ?>
            <article class="bo-ticket-card" id="ticket-<?= $tkId ?>" style="<?= $isPrvTicket ? 'border-color:#c4b5fd;background:#fdfcff;' : '' ?>">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:10px">
                    <div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                            <span style="font-weight:900;font-size:14.5px;color:<?= $isPrvTicket ? '#6d28d9' : '#0284c7' ?>"><?= e($tkCode) ?></span>
                            <span class="ha-badge <?= e($tkMeta['badge']) ?>"><?= e($tkMeta['label']) ?></span>
                            <span class="ha-badge <?= e($tkCatMeta['badge']) ?>"><?= e($tkCatMeta['label']) ?></span>
                            <span class="ha-badge <?= e($tkPrioMeta['badge']) ?>">Ưu tiên: <?= e($tkPrioMeta['label']) ?></span>
                            <?php if ($tkCustUid > 0): ?>
                            <span class="ha-badge ha-badge--slate">TK #<?= $tkCustUid ?></span>
                            <?php endif; ?>
                        </div>
                        <h3 style="margin:6px 0 2px;font-size:15px;font-weight:800;color:#0f172a"><?= e((string)$tk['Chu_De']) ?></h3>
                        <div style="font-size:12.2px;color:#475569">
                            <i class="fa-solid fa-user"></i> <strong><?= e((string)$tk['Ho_Ten']) ?></strong> ·
                            <i class="fa-solid fa-envelope"></i> <?= e((string)$tk['Email']) ?>
                            <?php if (!empty($tk['So_Dien_Thoai'])): ?>
                            · <i class="fa-solid fa-phone"></i> <?= e((string)$tk['So_Dien_Thoai']) ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div style="text-align:right;font-size:11.6px;color:#64748b">
                        <div>Tạo lúc: <strong><?= e($fmtInboxDT((string)$tk['Ngay_Tao'])) ?></strong></div>
                        <?php if (!empty($tk['Ngay_Cap_Nhat'])): ?>
                        <div>Cập nhật: <strong><?= e($fmtInboxDT((string)$tk['Ngay_Cap_Nhat'])) ?></strong></div>
                        <?php endif; ?>
                        <?php if (!empty($tk['Staff_Name'])): ?>
                        <div>Người xử lý: <strong><?= e((string)$tk['Staff_Name']) ?></strong></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:11px 13px;font-size:13.2px;color:#1e293b;line-height:1.55;margin-bottom:12px">
                    <?= nl2br(e((string)$tk['Noi_Dung'])) ?>
                </div>

                <?php if ($isPrvTicket): ?>
                <!-- [BC178 / PDPL-GAP-01] Live PDPL 91/2025/QH15 Retention & Dispute Check Panel -->
                <div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:12px 14px;margin-bottom:12px">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                        <div style="font-size:12.5px;font-weight:800;color:#4c1d95">
                            <i class="fa-solid fa-scale-balanced"></i> Kiểm tra lưu trữ &amp; tranh chấp PDPL 91/2025/QH15 (trực tiếp từ CSDL)
                        </div>
                        <?php if ($pdplSummary && !empty($pdplSummary['found']) && isAdmin()): ?>
                        <a href="<?= BASE_URL ?>admin/nguoi-dung/?edit_user_id=<?= $tkCustUid ?>&amp;prv_ticket=<?= urlencode($tkCode) ?>#pdplActionCard"
                           class="ha-btn ha-btn--sm ha-btn--outline">
                            <i class="fa-solid fa-user-shield"></i> Mở xử lý PDPL TK #<?= $tkCustUid ?>
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php if (!$pdplSummary || empty($pdplSummary['found'])): ?>
                    <div style="font-size:12.2px;color:#5b21b6">
                        Phiếu không gắn mã tài khoản đăng nhập (khách gửi qua biểu mẫu khách vãng lai). Vui lòng đối chiếu email trong <a href="<?= BASE_URL ?>admin/nguoi-dung/?keyword=<?= urlencode((string)$tk['Email']) ?>">Quản lý tài khoản</a> trước khi xử lý.
                    </div>
                    <?php else:
                        $pc = $pdplSummary['counts'];
                        $recAct = (string)$pdplSummary['recommended_action'];
                        $verdictBg = $recAct === 'hard_delete' ? '#ecfdf5' : ($recAct === 'pseudonymize' ? '#eff6ff' : ($recAct === 'already_pseudonymized' ? '#f1f5f9' : '#fff1f2'));
                        $verdictFg = $recAct === 'hard_delete' ? '#065f46' : ($recAct === 'pseudonymize' ? '#1e40af' : ($recAct === 'already_pseudonymized' ? '#475569' : '#9f1239'));
                        $verdictBd = $recAct === 'hard_delete' ? '#a7f3d0' : ($recAct === 'pseudonymize' ? '#bfdbfe' : ($recAct === 'already_pseudonymized' ? '#cbd5e1' : '#fecdd3'));
                    ?>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;margin-bottom:8px;font-size:12px">
                        <div style="background:#fff;border:1px solid #e9d5ff;border-radius:8px;padding:7px 9px">
                            <div style="color:#64748b">Đơn đặt phòng</div>
                            <strong style="font-size:14px;color:#0f172a"><?= (int)$pc['datphong_total'] ?></strong>
                            <span style="color:<?= (int)$pc['datphong_active_or_instay'] > 0 ? '#dc2626' : '#15803d' ?>;font-weight:700"> (<?= (int)$pc['datphong_active_or_instay'] ?> đang/sắp ở)</span>
                        </div>
                        <div style="background:#fff;border:1px solid #e9d5ff;border-radius:8px;padding:7px 9px">
                            <div style="color:#64748b">Giao dịch TT</div>
                            <strong style="font-size:14px;color:#0f172a"><?= (int)$pc['thanhtoan_total'] ?></strong>
                        </div>
                        <div style="background:#fff;border:1px solid #e9d5ff;border-radius:8px;padding:7px 9px">
                            <div style="color:#64748b">Hoàn tiền</div>
                            <strong style="font-size:14px;color:#0f172a"><?= (int)$pc['hoantien_total'] ?></strong>
                            <span style="color:<?= (int)$pc['hoantien_open'] > 0 ? '#dc2626' : '#15803d' ?>;font-weight:700"> (<?= (int)$pc['hoantien_open'] ?> đang mở)</span>
                        </div>
                        <div style="background:#fff;border:1px solid #e9d5ff;border-radius:8px;padding:7px 9px">
                            <div style="color:#64748b">Khiếu nại mở</div>
                            <strong style="font-size:14px;color:<?= (int)$pc['lien_he_hotro_open_disputes'] > 0 ? '#dc2626' : '#0f172a' ?>"><?= (int)$pc['lien_he_hotro_open_disputes'] ?></strong>
                        </div>
                        <div style="background:#fff;border:1px solid #e9d5ff;border-radius:8px;padding:7px 9px">
                            <div style="color:#64748b">PII tùy chọn</div>
                            <strong style="font-size:13px;color:#0f172a"><?= (int)$pc['hanh_khach_luu_total'] ?> HK · <?= (int)$pc['yeuthich_total'] ?> YT</strong>
                        </div>
                    </div>
                    <div style="background:<?= e($verdictBg) ?>;color:<?= e($verdictFg) ?>;border:1px solid <?= e($verdictBd) ?>;border-radius:8px;padding:8px 10px;font-size:12.2px;font-weight:700">
                        <?= e((string)$pdplSummary['verdict_vi']) ?>
                        <div style="font-weight:500;margin-top:3px;opacity:.9">Căn cứ: <?= e((string)$pdplSummary['legal_basis_vi']) ?></div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <form method="POST" action="<?= BASE_URL ?>admin/tin-nhan/?<?= e($tkFilterQs) ?>#ticket-<?= $tkId ?>"
                      style="display:grid;grid-template-columns:minmax(220px,260px) 1fr;gap:12px;align-items:start;background:#fafdff;border:1px solid #dbeafe;border-radius:10px;padding:12px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="update_ticket">
                    <input type="hidden" name="ma_lien_he" value="<?= $tkId ?>">

                    <div style="display:flex;flex-direction:column;gap:8px">
                        <div>
                            <label class="ha-label" for="tnTicketSt_<?= $tkId ?>">Trạng thái xử lý</label>
                            <select id="tnTicketSt_<?= $tkId ?>" name="trang_thai" class="ha-select">
                                <option value="moi" <?= $tkSt === 'moi' ? 'selected' : '' ?>>Mới tiếp nhận</option>
                                <option value="dang_xu_ly" <?= $tkSt === 'dang_xu_ly' ? 'selected' : '' ?>>Đang xử lý</option>
                                <option value="da_phan_hoi" <?= $tkSt === 'da_phan_hoi' ? 'selected' : '' ?>>Đã phản hồi</option>
                                <option value="dong" <?= $tkSt === 'dong' ? 'selected' : '' ?>>Đã đóng</option>
                            </select>
                        </div>
                        <div>
                            <label class="ha-label" for="tnTicketCat_<?= $tkId ?>">Phân loại yêu cầu</label>
                            <select id="tnTicketCat_<?= $tkId ?>" name="phan_loai" class="ha-select">
                                <?php foreach ($ticketCategoriesMeta as $catKey => $catMeta): ?>
                                <option value="<?= e($catKey) ?>" <?= $tkCat === $catKey ? 'selected' : '' ?>><?= e($catMeta['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="ha-label" for="tnTicketPrio_<?= $tkId ?>">Mức độ ưu tiên</label>
                            <select id="tnTicketPrio_<?= $tkId ?>" name="muc_do_uu_tien" class="ha-select">
                                <?php foreach ($ticketPrioritiesMeta as $prKey => $prMeta): ?>
                                <option value="<?= e($prKey) ?>" <?= $tkPrio === $prKey ? 'selected' : '' ?>><?= e($prMeta['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="ha-label" for="tnTicketReply_<?= $tkId ?>">Phản hồi / Ghi chú nhân viên CSKH</label>
                        <textarea id="tnTicketReply_<?= $tkId ?>" name="phan_hoi_nhan_vien" rows="4" maxlength="3000" class="ha-textarea" placeholder="Nhập nội dung phản hồi cho khách hàng hoặc ghi chú kết quả xử lý..."><?= e((string)($tk['Phan_Hoi_Nhan_Vien'] ?? '')) ?></textarea>
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:8px">
                            <span style="font-size:11.6px;color:#64748b">
                                <i class="fa-solid fa-shield-check" style="color:#0284c7"></i> Khi đóng phiếu, phản hồi trước đó sẽ được bảo toàn nếu không nhập nội dung mới; tự động xếp hàng đợi email thông báo khách hàng.
                            </span>
                            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu trạng thái &amp; phản hồi</button>
                        </div>
                    </div>
                </form>
            </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
