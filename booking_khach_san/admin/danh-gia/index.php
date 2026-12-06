<?php
/**
 * [BC154 / BC159] admin/danh-gia/index.php
 * Quản lý & Theo dõi Đánh giá Khách sạn (DANHGIA):
 * - hotel_admin: chỉ đọc đánh giá của các khách sạn được phân công qua ha-views/danh-gia.php (100% nguyên vẹn; HTTP 403 nếu POST hoặc vượt phạm vi KS).
 * - operator / admin: xem toàn hệ thống, lọc theo khách sạn / mức sao / trạng thái hiển thị / từ khóa và ẩn/hiện đánh giá vi phạm (đồng bộ lại điểm TB khách sạn).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
require_once __DIR__ . '/../../includes/rating-functions.php';
if (is_file(__DIR__ . '/../../includes/data-scope-functions.php')) {
    require_once __DIR__ . '/../../includes/data-scope-functions.php';
}
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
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

$userId     = currentUserId();
$userRole   = currentUserRole();
$isOpsOrAdm = canAccessOperations();
$isPartner  = isHotelAdmin();

if (!$isOpsOrAdm && !$isPartner) {
    renderBookingOne403Page('Bạn không có quyền truy cập phân hệ Đánh giá khách sạn.');
}

$db   = (new Database())->getConnection();
$csrf = generateCsrfToken();

$actionSuccess = '';
$actionError   = '';

// [BC172 / WR-HA-020] Defensive column check for DANHGIA hotel reply columns
$dgReplyCols = ['has_text' => false, 'has_date' => false, 'has_user' => false];
try {
    $stDgCols = $db->query('SHOW COLUMNS FROM DANHGIA');
    foreach ($stDgCols->fetchAll(PDO::FETCH_ASSOC) as $_dgCol) {
        $_fn = (string)($_dgCol['Field'] ?? '');
        if ($_fn === 'Phan_Hoi_Khach_San') {
            $dgReplyCols['has_text'] = true;
        } elseif ($_fn === 'Ngay_Phan_Hoi') {
            $dgReplyCols['has_date'] = true;
        } elseif ($_fn === 'Ma_Nguoi_Phan_Hoi') {
            $dgReplyCols['has_user'] = true;
        }
    }
} catch (Throwable $e) {
}
$hasHotelReplySupport = $dgReplyCols['has_text'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = trim((string)($_POST['action'] ?? 'moderate_status'));
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $actionError = 'Mã bảo mật CSRF không hợp lệ.';
    } elseif ($postAction === 'hotel_reply') {
        if (!$isPartner && !in_array($userRole, ['admin', 'super_admin'], true)) {
            http_response_code(403);
            $actionError = 'Chỉ Quản trị Khách sạn (trong phạm vi được giao) hoặc Quản trị viên mới được gửi phản hồi chính thức.';
        } elseif (!$hasHotelReplySupport) {
            http_response_code(503);
            $actionError = 'Tính năng phản hồi đánh giá đang chờ cập nhật cấu trúc dữ liệu phản hồi.';
        } else {
            $revId     = (int)($_POST['ma_danh_gia'] ?? 0);
            $replyText = trim((string)($_POST['phan_hoi_khach_san'] ?? ''));
            $replyLen  = mb_strlen($replyText, 'UTF-8');
            if ($revId <= 0 || $replyLen < 5 || $replyLen > 1500) {
                http_response_code(400);
                $actionError = 'Nội dung phản hồi chính thức của khách sạn cần từ 5 đến 1.500 ký tự.';
            } else {
                $stChk = $db->prepare('
                    SELECT dg.Ma_Danh_Gia, dg.Ma_Khach_San, dg.Trang_Thai, dg.Ma_Dat_Phong,
                           dp.Trang_Thai_Dat_Phong AS DP_Trang_Thai
                    FROM   DANHGIA dg
                    LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                    WHERE  dg.Ma_Danh_Gia = :id
                    LIMIT  1
                ');
                $stChk->execute([':id' => $revId]);
                $chkRow = $stChk->fetch(PDO::FETCH_ASSOC);
                if (!$chkRow) {
                    http_response_code(404);
                    $actionError = 'Không tìm thấy đánh giá #' . $revId . '.';
                } else {
                    $hid  = (int)$chkRow['Ma_Khach_San'];
                    $perm = userCanManageHotel($db, $userId, $userRole, $hid);
                    if (empty($perm['allowed'])) {
                        http_response_code(403);
                        $actionError = 'Bạn không có quyền phản hồi đánh giá của khách sạn #' . $hid . ' (ngoài phạm vi được phân công).';
                    } elseif ($isPartner && ((string)$chkRow['Trang_Thai'] !== 'active' || (!empty($chkRow['Ma_Dat_Phong']) && trim((string)($chkRow['DP_Trang_Thai'] ?? '')) !== 'da_tra_phong'))) {
                        http_response_code(409);
                        $actionError = 'Chỉ được gửi phản hồi cho đánh giá hợp lệ đang hiển thị công khai.';
                    } else {
                        $setClauses = ['Phan_Hoi_Khach_San = :reply'];
                        $updParams  = [':reply' => $replyText, ':id' => $revId];
                        if ($dgReplyCols['has_date']) {
                            $setClauses[] = 'Ngay_Phan_Hoi = NOW()';
                        }
                        if ($dgReplyCols['has_user']) {
                            $setClauses[]     = 'Ma_Nguoi_Phan_Hoi = :uid';
                            $updParams[':uid'] = $userId;
                        }
                        $stUpd = $db->prepare('UPDATE DANHGIA SET ' . implode(', ', $setClauses) . ' WHERE Ma_Danh_Gia = :id');
                        $stUpd->execute($updParams);
                        $actionSuccess = 'Đã lưu phản hồi chính thức từ khách sạn cho đánh giá #' . $revId . '.';
                    }
                }
            }
        }
    } elseif (!$isOpsOrAdm) {
        http_response_code(403);
        $actionError = 'Đối tác khách sạn chỉ được gửi phản hồi công khai, không được phép tự ẩn hoặc xóa đánh giá của khách hàng.';
    } else {
        $revId     = (int)($_POST['ma_danh_gia'] ?? 0);
        $newStatus = trim((string)($_POST['new_status'] ?? ''));
        if ($revId > 0 && in_array($newStatus, ['active', 'hidden'], true)) {
            $stChk = $db->prepare('
                SELECT dg.Ma_Khach_San, dg.Ma_Dat_Phong, dp.Trang_Thai_Dat_Phong AS DP_Trang_Thai
                FROM   DANHGIA dg
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                WHERE  dg.Ma_Danh_Gia = :id
                LIMIT  1
            ');
            $stChk->execute([':id' => $revId]);
            $chkRow = $stChk->fetch(PDO::FETCH_ASSOC);
            $hid = (int)($chkRow['Ma_Khach_San'] ?? 0);
            if ($hid > 0) {
                $linkedBid = (int)($chkRow['Ma_Dat_Phong'] ?? 0);
                $linkedDpSt = trim((string)($chkRow['DP_Trang_Thai'] ?? ''));
                if ($newStatus === 'active' && $linkedBid > 0 && $linkedDpSt !== 'da_tra_phong') {
                    http_response_code(409);
                    $actionError = 'Không thể khôi phục hiển thị công khai đánh giá #' . $revId
                        . ' vì đơn đặt phòng liên kết DP #' . $linkedBid . ' chưa hoàn tất trả phòng (trạng thái hiện tại: '
                        . ($linkedDpSt !== '' ? $linkedDpSt : 'không xác định')
                        . '). Bản ghi phải duy trì trạng thái Cách ly — Chưa đủ điều kiện sau lưu trú.';
                } else {
                    $db->prepare('UPDATE DANHGIA SET Trang_Thai = :st WHERE Ma_Danh_Gia = :id')->execute([':st' => $newStatus, ':id' => $revId]);
                    if (function_exists('boSyncHotelRatingCache')) {
                        boSyncHotelRatingCache($db, $hid);
                    } else {
                        $db->prepare("
                            UPDATE KHACHSAN
                            SET Diem_Danh_Gia = COALESCE((
                                    SELECT ROUND(AVG(dg.So_Diem), 1)
                                    FROM DANHGIA dg
                                    LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                                    WHERE dg.Ma_Khach_San = :h1 AND dg.Trang_Thai = 'active'
                                      AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
                                ), 0),
                                So_Luong_Danh_Gia = (
                                    SELECT COUNT(*)
                                    FROM DANHGIA dg
                                    LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
                                    WHERE dg.Ma_Khach_San = :h2 AND dg.Trang_Thai = 'active'
                                      AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
                                )
                            WHERE Ma_Khach_San = :h3
                        ")->execute([':h1' => $hid, ':h2' => $hid, ':h3' => $hid]);
                    }
                    $actionSuccess = $newStatus === 'hidden'
                        ? ('Đã cách ly / ẩn đánh giá #' . $revId . ' và đồng bộ lại điểm trung bình khách sạn.')
                        : ('Đã khôi phục hiển thị đánh giá #' . $revId . ' và đồng bộ lại điểm trung bình khách sạn.');
                }
            } else {
                http_response_code(404);
                $actionError = 'Không tìm thấy bản ghi đánh giá.';
            }
        } else {
            http_response_code(400);
            $actionError = 'Tham số cập nhật đánh giá không hợp lệ.';
        }
    }
}

$hotels = $isOpsOrAdm
    ? getManageableHotelsForPartner($db, $userId, 'admin')
    : getManageableHotelsForPartner($db, $userId, $userRole);
$allowedHotelIds = array_map(static fn($h) => (int)$h['Ma_Khach_San'], $hotels);
$activeScopeHid  = $isPartner ? resolvePartnerActiveHotelScope($hotels) : 0;

$filterHotel = isset($_GET['switch_hotel_id'])
    ? (int)$_GET['switch_hotel_id']
    : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
if ($filterHotel > 0 && !in_array($filterHotel, $allowedHotelIds, true)) {
    renderBookingOne403Page('Bạn không có quyền xem đánh giá của khách sạn #' . $filterHotel . ' (ngoài phạm vi được phân công).', BASE_URL . 'admin/danh-gia/', 'Quay về Đánh giá');
}

$filterStars  = (int)($_GET['stars'] ?? 0);
$filterStatus = $isOpsOrAdm ? trim((string)($_GET['status'] ?? '')) : '';
if (!in_array($filterStatus, ['', 'active', 'hidden', 'quarantined'], true)) {
    $filterStatus = '';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

// [BC163] Tách phạm vi dữ liệu đánh giá (Vận hành hiện tại vs Lịch sử mẫu vs Toàn bộ) cho Admin & Operator
$hasScopeHelper = function_exists('boNormalizeDataScope') && function_exists('boBuildReviewScopeWhere');
$rawScopeParam  = trim((string)($_GET['data_scope'] ?? ($_GET['scope'] ?? '')));
$dataScope      = ($isOpsOrAdm && $hasScopeHelper)
    ? boNormalizeDataScope($rawScopeParam, 'operational')
    : 'all';
$scopeMeta      = ($hasScopeHelper && function_exists('boGetDataScopeMeta'))
    ? boGetDataScopeMeta($dataScope, 'operational')
    : ['key' => $dataScope, 'label' => 'Toàn bộ dữ liệu', 'description' => '', 'badge_class' => 'ha-badge--blue'];
$scopeCounts    = [
    'operational'         => 0,
    'historical_demo'     => 0,
    'internal_thesis'     => 0,
    'sandbox'             => 0,
    'commercial_verified' => 0,
    'all'                 => 0,
];
if ($isOpsOrAdm && $hasScopeHelper && !empty($allowedHotelIds)) {
    foreach (array_keys($scopeCounts) as $_sk) {
        try {
            $_sw = boBuildReviewScopeWhere('dg', 'k', $_sk);
            $scopeCounts[$_sk] = (int)$db->query("
                SELECT COUNT(*)
                FROM   DANHGIA dg
                JOIN   KHACHSAN k ON k.Ma_Khach_San = dg.Ma_Khach_San
                WHERE  {$_sw}
            ")->fetchColumn();
        } catch (Throwable $e) {
            $scopeCounts[$_sk] = 0;
        }
    }
}

$reviews  = [];
$stats    = [
    'total'                => 0,
    'avg'                  => 0.0,
    'five_star'            => 0,
    'active_cnt'           => 0,
    'eligible_active_cnt'  => 0,
    'hidden_cnt'           => 0,
    'quarantined_cnt'      => 0,
    'uncompleted_link_cnt' => 0,
    'unlinked_cnt'         => 0,
];
$starDist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$ratingSummary = boSummarizeHotelReviews([]);
$coverMap = [];
$reviewAuditMap = [];

if (!empty($allowedHotelIds)) {
    $inPh   = implode(',', array_map('intval', $allowedHotelIds));
    $where  = ["dg.Ma_Khach_San IN ({$inPh})"];
    $params = [];
    if ($isOpsOrAdm && $hasScopeHelper) {
        $where[] = boBuildReviewScopeWhere('dg', 'k', $dataScope);
    }
    if ($isPartner) {
        $where[] = boBuildValidReviewSqlPredicate('dg', 'dp');
    } elseif ($filterStatus === 'quarantined') {
        $where[] = "(dg.Ma_Dat_Phong IS NOT NULL AND COALESCE(dp.Trang_Thai_Dat_Phong, '') <> 'da_tra_phong')";
    } elseif ($filterStatus !== '') {
        $where[]           = 'dg.Trang_Thai = :rev_st';
        $params[':rev_st'] = $filterStatus;
    }
    if ($filterHotel > 0) {
        $where[]        = 'dg.Ma_Khach_San = :hid';
        $params[':hid'] = $filterHotel;
    }
    if ($filterStars >= 1 && $filterStars <= 5) {
        $where[]          = 'dg.So_Diem = :stars';
        $params[':stars'] = $filterStars;
    }
    if ($searchQ !== '') {
        $where[]       = '(dg.Tieu_De LIKE :q1 OR dg.Noi_Dung LIKE :q2 OR u.Ho_Ten LIKE :q3 OR k.Ten_Khach_San LIKE :q4)';
        $qLike = '%' . $searchQ . '%';
        $params[':q1'] = $qLike;
        $params[':q2'] = $qLike;
        $params[':q3'] = $qLike;
        $params[':q4'] = $qLike;
    }

    $limitClause = $isPartner ? 'LIMIT 100' : 'LIMIT 500';
    $stmt = $db->prepare("
        SELECT dg.*, k.Ten_Khach_San,
               k.Trang_Thai AS Hotel_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               k.Nguon_Du_Lieu AS Hotel_Nguon_Du_Lieu,
               COALESCE(u.Ho_Ten, 'Khách lưu trú') AS Ten_Khach_Hang,
               dp.Ma_Don_Dat_Phong,
               dp.Trang_Thai_Dat_Phong AS DP_Trang_Thai,
               dp.Moi_Truong_Du_Lieu,
               dp.Nguon_Du_Lieu_Giao_Dich,
               dp.Trang_Thai_Xac_Minh_Du_Lieu
        FROM   DANHGIA dg
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dg.Ma_Khach_San
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = dg.Ma_Nguoi_Dung
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY dg.Ma_Danh_Gia DESC
        {$limitClause}
    ");
    $stmt->execute($params);
    $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $ratingSummary = boSummarizeHotelReviews($reviews);
    foreach ($reviews as $rv) {
        $stats['total']++;
        $modState = boClassifyReviewModerationState($rv);
        $isEligibleRow = boIsReviewRowPostStayEligible($rv);
        if ($isEligibleRow) {
            $stats['eligible_active_cnt']++;
            $rvScale = boDetectReviewScale($rv);
            $rvRaw   = (float)$rv['So_Diem'];
            $starBucket = ($rvScale === 10)
                ? max(1, min(5, (int)round($rvRaw / 2.0)))
                : max(1, min(5, (int)round($rvRaw)));
            $starDist[$starBucket] = ($starDist[$starBucket] ?? 0) + 1;
            if ($starBucket === 5) {
                $stats['five_star']++;
            }
        }
        if ((string)$rv['Trang_Thai'] === 'active') {
            $stats['active_cnt']++;
        } else {
            $stats['hidden_cnt']++;
        }
        if (!empty($modState['is_quarantined'])) {
            $stats['quarantined_cnt']++;
        }
        if (empty($rv['Ma_Dat_Phong'])) {
            $stats['unlinked_cnt']++;
        } elseif (trim((string)($rv['DP_Trang_Thai'] ?? '')) !== 'da_tra_phong') {
            $stats['uncompleted_link_cnt']++;
        }
    }
    if ($ratingSummary['has_reviews'] && $ratingSummary['primary_score'] !== null) {
        $stats['avg'] = (float)$ratingSummary['primary_score'];
    }
    $coverMap = getHotelCoverImageMap($db, array_map(static fn($r) => (int)$r['Ma_Khach_San'], $reviews));

    // Nạp nhật ký phân loại / cách ly DANHGIA từ LICH_SU_PHAN_LOAI_DU_LIEU (1 truy vấn nhẹ, 0 N+1)
    if ($isOpsOrAdm && !empty($reviews)) {
        try {
            $stAudit = $db->query("
                SELECT Ma_Doi_Tuong, Ly_Do, Ngay_Thuc_Hien
                FROM   LICH_SU_PHAN_LOAI_DU_LIEU
                WHERE  Loai_Doi_Tuong = 'danhgia'
                ORDER  BY Ma_Lich_Su DESC
            ");
            foreach ($stAudit->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
                $dgKey = (int)$aRow['Ma_Doi_Tuong'];
                if ($dgKey > 0 && !isset($reviewAuditMap[$dgKey])) {
                    $reviewAuditMap[$dgKey] = $aRow;
                }
            }
        } catch (Throwable $e) {
            $reviewAuditMap = [];
        }
    }
}

$pageTitle = (isHotelAdmin() ? 'Đánh giá khách hàng' : 'Đánh giá Khách sạn') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/danh-gia.php';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

// ═══ OPERATOR & ADMIN TỔNG ADMIN v2 VIEW ═══
$revPerPage    = 15;
$revTotalRows  = count($reviews);
$revTotalPages = max(1, (int)ceil($revTotalRows / $revPerPage));
$revCurPage    = max(1, min($revTotalPages, (int)($_GET['page'] ?? 1)));
$pagedReviews  = array_slice($reviews, ($revCurPage - 1) * $revPerPage, $revPerPage);

$revQueryParams = array_filter([
    'data_scope' => $hasScopeHelper ? $dataScope : '',
    'hotel_id'   => $filterHotel > 0 ? (string)$filterHotel : '',
    'stars'      => $filterStars > 0 ? (string)$filterStars : '',
    'status'     => $filterStatus,
    'q'          => $searchQ,
], static fn($v) => $v !== '');
$revPostActionUrl = BASE_URL . 'admin/danh-gia/' . (!empty($revQueryParams) ? ('?' . http_build_query($revQueryParams)) : '');
$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : 'Vận hành';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-star"></i> KIỂM DUYỆT ĐÁNH GIÁ KHÁCH HÀNG</span>
            <h1>Đánh giá &amp; Phản hồi Khách hàng</h1>
            <p>
                Vai trò: <strong><?= e($roleLabel) ?></strong> ·
                Theo dõi điểm đánh giá toàn nền tảng, lọc theo khách sạn / số sao / trạng thái hiển thị và ẩn/khôi phục đánh giá vi phạm (tự động đồng bộ điểm trung bình khách sạn).
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-arrow-left"></i> Về tổng quan
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><?= e($actionSuccess) ?></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><?= e($actionError) ?></div><?php endif; ?>
    <?php endif; ?>

    <?php if ($hasScopeHelper): ?>
    <!-- ═══ PHẠM VI DỮ LIỆU ĐÁNH GIÁ (BC163: TÁCH VẬN HÀNH HIỆN TẠI VS LỊCH SỬ MẪU) ═══ -->
    <section class="ha-card ha-card--tight" data-review-scope-switcher="1">
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
            <div class="ha-pill-tabs" style="margin:0">
                <?php foreach ([
                    'operational'         => 'Vận hành hiện tại (' . $scopeCounts['operational'] . ')',
                    'historical_demo'     => 'Lịch sử mẫu (' . $scopeCounts['historical_demo'] . ')',
                    'all'                 => 'Toàn bộ dữ liệu (' . $scopeCounts['all'] . ')',
                    'internal_thesis'     => 'Nội bộ đồ án (' . $scopeCounts['internal_thesis'] . ')',
                    'sandbox'             => 'Sandbox (' . $scopeCounts['sandbox'] . ')',
                    'commercial_verified' => 'Thương mại xác minh (' . $scopeCounts['commercial_verified'] . ')',
                ] as $scKey => $scLabel): ?>
                <a href="<?= BASE_URL ?>admin/danh-gia/?data_scope=<?= urlencode($scKey) ?>"
                   class="ha-pill-tab <?= $dataScope === $scKey ? 'is-active' : '' ?>">
                    <?= e($scLabel) ?>
                </a>
                <?php endforeach; ?>
            </div>
            <span class="ha-badge <?= e((string)($scopeMeta['badge_class'] ?? 'ha-badge--blue')) ?>">
                Phạm vi: <?= e((string)($scopeMeta['label'] ?? 'Vận hành hiện tại')) ?>
            </span>
        </div>
        <?php if (!empty($scopeMeta['description'])): ?>
        <p style="margin:8px 0 0;font-size:12.2px;color:#475569;line-height:1.45">
            <i class="fa-solid fa-layer-group" style="color:#2563eb"></i> <?= e((string)$scopeMeta['description']) ?>
        </p>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- ═══ TỔNG QUAN ĐIỂM SAO & PHÂN BỐ ═══ -->
    <section class="ha-card">
        <div class="ha-rating-summary">
            <div style="text-align:center;padding:14px;background:#f8fbff;border:1px solid #dbeafe;border-radius:14px">
                <div style="font-size:11px;font-weight:800;color:#2563eb;text-transform:uppercase;letter-spacing:.06em">Điểm trung bình theo phạm vi &amp; bộ lọc</div>
                <div style="font-size:38px;font-weight:900;color:#0f172a;line-height:1.15;margin:6px 0">
                    <?php if (!empty($ratingSummary['has_reviews'])): ?>
                        <?= number_format((float)$ratingSummary['primary_score'], 1) ?>
                        <span style="font-size:16px;color:#64748b;font-weight:700">/ <?= (int)$ratingSummary['primary_scale'] ?>.0</span>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </div>
                <?php if (!empty($ratingSummary['has_reviews']) && $ratingSummary['normalized_score_10'] !== null): ?>
                <div style="font-size:11.8px;color:#0369a1;font-weight:700;margin-bottom:4px">
                    Quy đổi thống nhất nội bộ: <?= number_format((float)$ratingSummary['normalized_score_10'], 1) ?>/10 · <?= e((string)$ratingSummary['primary_label']) ?>
                </div>
                <?php else: ?>
                <div style="font-size:12px;color:#64748b;font-weight:700;margin-bottom:4px">
                    Chưa có đánh giá sau lưu trú hợp lệ
                </div>
                <?php endif; ?>
                <div style="color:#f59e0b;font-size:16px;margin-bottom:6px">
                    <?php
                    $starVisual = 0;
                    if (!empty($ratingSummary['has_reviews'])) {
                        $starVisual = ((int)$ratingSummary['primary_scale'] === 10)
                            ? (int)round(((float)$ratingSummary['primary_score']) / 2.0)
                            : (int)round((float)$ratingSummary['primary_score']);
                    }
                    for ($i = 1; $i <= 5; $i++): ?>
                        <i class="<?= (!empty($ratingSummary['has_reviews']) && $i <= $starVisual) ? 'fa-solid' : 'fa-regular' ?> fa-star"></i>
                    <?php endfor; ?>
                </div>
                <div style="font-size:12.5px;font-weight:700;color:#475569">
                    <?= number_format($stats['total']) ?> bản ghi · Hợp lệ sau lưu trú: <?= number_format($stats['eligible_active_cnt']) ?> · Đã ẩn/Cách ly: <?= number_format($stats['hidden_cnt']) ?>
                </div>
                <?php if (!empty($ratingSummary['scale_note'])): ?>
                <div style="font-size:11.3px;color:#64748b;margin-top:4px"><?= e((string)$ratingSummary['scale_note']) ?></div>
                <?php endif; ?>
                <?php if ($stats['uncompleted_link_cnt'] > 0 || $stats['unlinked_cnt'] > 0): ?>
                <div style="font-size:11.3px;color:#b45309;margin-top:4px">
                    <i class="fa-solid fa-shield-halved"></i>
                    <?= $stats['uncompleted_link_cnt'] > 0 ? ($stats['uncompleted_link_cnt'] . ' đánh giá cách ly — chưa đủ điều kiện sau lưu trú (loại khỏi điểm công khai & AI)') : '' ?>
                    <?= ($stats['uncompleted_link_cnt'] > 0 && $stats['unlinked_cnt'] > 0) ? ' · ' : '' ?>
                    <?= $stats['unlinked_cnt'] > 0 ? ($stats['unlinked_cnt'] . ' đánh giá mẫu không gắn đơn') : '' ?>
                </div>
                <?php endif; ?>
            </div>

            <div>
                <div style="font-size:13px;font-weight:800;color:#0f172a;margin-bottom:10px">Phân bố đánh giá hợp lệ theo mức sao</div>
                <?php $starDenom = max(0, (int)$stats['eligible_active_cnt']); for ($s = 5; $s >= 1; $s--):
                    $cnt = $starDist[$s] ?? 0;
                    $pct = $starDenom > 0 ? round(($cnt / $starDenom) * 100) : 0;
                ?>
                <div class="ha-star-row">
                    <span><?= $s ?> <i class="fa-solid fa-star" style="color:#f59e0b"></i></span>
                    <div class="ha-star-track"><div class="ha-star-fill" style="width:<?= $pct ?>%"></div></div>
                    <span style="text-align:right;color:#64748b"><?= $cnt ?></span>
                </div>
                <?php endfor; ?>
            </div>
        </div>
    </section>

    <!-- ═══ BỘ LỌC TÌM KIẾM & KIỂM DUYỆT ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/danh-gia/" class="adm-filter-bar adm-filter-bar--5">
            <?php if ($hasScopeHelper): ?>
            <input type="hidden" name="data_scope" value="<?= e($dataScope) ?>">
            <?php endif; ?>
            <div class="adm-filter-field">
                <label class="ha-label" for="dgFilterHotel">Khách sạn</label>
                <select id="dgFilterHotel" name="hotel_id" class="ha-select">
                    <option value="0">Tất cả khách sạn</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filterHotel ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e((string)$h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dgFilterStars">Mức sao</label>
                <select id="dgFilterStars" name="stars" class="ha-select">
                    <option value="0">Tất cả mức sao</option>
                    <?php for ($s = 5; $s >= 1; $s--): ?>
                    <option value="<?= $s ?>" <?= $filterStars === $s ? 'selected' : '' ?>><?= $s ?> sao</option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dgFilterStatus">Trạng thái hiển thị</label>
                <select id="dgFilterStatus" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Đang hiển thị</option>
                    <option value="hidden" <?= $filterStatus === 'hidden' ? 'selected' : '' ?>>Đã ẩn / Cách ly</option>
                    <option value="quarantined" <?= $filterStatus === 'quarantined' ? 'selected' : '' ?>>Cách ly — Chưa đủ điều kiện sau lưu trú</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="dgFilterQ">Từ khóa</label>
                <input id="dgFilterQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Tên khách, tiêu đề, nội dung...">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/danh-gia/?data_scope=<?= urlencode($dataScope) ?>" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH ĐÁNH GIÁ ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-comments" style="color:#2563eb"></i> Danh sách đánh giá (<?= number_format($revTotalRows) ?>)</h2>
                <p class="ha-card-sub">Hiển thị trang <?= $revCurPage ?> / <?= $revTotalPages ?>.</p>
            </div>
        </div>

        <?php if (empty($pagedReviews)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có đánh giá phù hợp trong phạm vi đang chọn', 'Thử chuyển phạm vi dữ liệu (Vận hành hiện tại / Lịch sử mẫu / Toàn bộ) hoặc đặt lại bộ lọc.', 'fa-star', 'Xem toàn bộ đánh giá', BASE_URL . 'admin/danh-gia/?data_scope=all') : '<div class="ha-empty"><p>Không có đánh giá nào phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Khách sạn</th>
                        <th>Khách hàng &amp; Thời điểm</th>
                        <th>Điểm sao</th>
                        <th>Nội dung nhận xét</th>
                        <th>Trạng thái</th>
                        <th class="adm-col-actions">Kiểm duyệt</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pagedReviews as $rv):
                        $hid   = (int)$rv['Ma_Khach_San'];
                        $isAct = ((string)$rv['Trang_Thai'] === 'active');
                        $rvDateFmt = function_exists('admFormatDate') ? admFormatDate((string)($rv['Ngay_Tao'] ?? '')) : date('d/m/Y', strtotime((string)$rv['Ngay_Tao']));
                        $rvScale = boDetectReviewScale($rv);
                        $rvScoreVal = (float)$rv['So_Diem'];
                        $rvNorm10 = boNormalizeRatingTo10($rvScoreVal, $rvScale);
                        $rvSourceInfo = function_exists('boClassifyDataRecordSource') ? boClassifyDataRecordSource($rv) : null;
                        $dpStCode = trim((string)($rv['DP_Trang_Thai'] ?? ''));
                        $modState = boClassifyReviewModerationState($rv);
                        $auditRow = $reviewAuditMap[(int)$rv['Ma_Danh_Gia']] ?? null;
                        $dpStLabels = [
                            'da_huy'        => 'Đơn đã hủy',
                            'cho_xac_nhan'  => 'Chờ xác nhận',
                            'da_xac_nhan'   => 'Đã xác nhận (chưa lưu trú xong)',
                            'da_nhan_phong' => 'Đang lưu trú',
                            'da_tra_phong'  => 'Đã hoàn tất lưu trú',
                            'khong_den'     => 'Khách không đến',
                        ];
                    ?>
                    <tr>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px">
                                <?php $rvCov = $coverMap[$hid] ?? null; if (!empty($rvCov['has_real_image']) && !empty($rvCov['url'])): ?>
                                <img src="<?= e((string)$rvCov['url']) ?>" alt="<?= e((string)$rv['Ten_Khach_San']) ?>" style="width:48px;height:34px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0;flex-shrink:0">
                                <?php else: ?>
                                <span class="adm-thumb-empty adm-thumb--sm"><i class="fa-regular fa-image"></i></span>
                                <?php endif; ?>
                                <div style="min-width:0">
                                    <strong style="color:#0f172a;display:block"><?= e((string)$rv['Ten_Khach_San']) ?></strong>
                                    <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;margin-top:2px">
                                        <span style="font-size:11.3px;color:#64748b">KS #<?= $hid ?></span>
                                        <?php if ($rvSourceInfo !== null): ?>
                                        <span class="ha-badge <?= e((string)$rvSourceInfo['badge_class']) ?>" style="font-size:10px;padding:1px 6px"><?= e((string)$rvSourceInfo['scope_label']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <strong style="color:#0f172a"><?= e((string)$rv['Ten_Khach_Hang']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b">
                                <?= !empty($rv['Ma_Don_Dat_Phong']) ? ('Đơn: ' . e((string)$rv['Ma_Don_Dat_Phong']) . ' · ') : '' ?><?= e($rvDateFmt) ?>
                            </div>
                            <?php if (empty($rv['Ma_Dat_Phong'])): ?>
                            <span class="ha-badge ha-badge--slate" style="font-size:10px;margin-top:3px">Không gắn đơn (mẫu)</span>
                            <?php elseif ($dpStCode !== 'da_tra_phong'): ?>
                            <span class="ha-badge ha-badge--amber" style="font-size:10px;margin-top:3px" title="Đánh giá gắn với đơn chưa hoàn tất lưu trú hoặc đã hủy">
                                <?= e($dpStLabels[$dpStCode] ?? 'Chưa hoàn tất lưu trú') ?>
                            </span>
                            <?php endif; ?>
                        </td>
                        <td class="adm-nowrap">
                            <span class="adm-rating-pill"<?= $rvNorm10 !== null ? (' title="Quy đổi chuẩn hóa nội bộ: ' . number_format($rvNorm10, 1) . '/10"') : '' ?>>
                                <i class="fa-solid fa-star"></i> <?= rtrim(rtrim(number_format($rvScoreVal, 1, '.', ''), '0'), '.') ?>/<?= $rvScale ?>
                            </span>
                            <?php if ($rvScale === 5 && $rvNorm10 !== null): ?>
                            <div style="font-size:10.5px;color:#64748b;margin-top:2px">Thang 5 (≈ <?= number_format($rvNorm10, 1) ?>/10)</div>
                            <?php endif; ?>
                        </td>
                        <td style="max-width:340px">
                            <?php if (!empty($rv['Tieu_De'])): ?>
                            <strong style="display:block;color:#0f172a;margin-bottom:2px"><?= e((string)$rv['Tieu_De']) ?></strong>
                            <?php endif; ?>
                            <span style="font-size:12.5px;color:#334155"><?= e((string)$rv['Noi_Dung']) ?></span>
                            <?php if (!empty($rv['Phan_Hoi_Khach_San'])): ?>
                            <div style="margin-top:6px;padding:6px 9px;border-radius:8px;background:#f0f9ff;border-left:3px solid #0284c7;font-size:11.8px;color:#0f172a">
                                <div style="font-weight:800;color:#0369a1;margin-bottom:2px">
                                    <i class="fa-solid fa-reply"></i> Phản hồi từ khách sạn
                                    <?php if (!empty($rv['Ngay_Phan_Hoi'])): ?>
                                    <span style="font-weight:500;color:#64748b">· <?= e(function_exists('admFormatDateTime') ? admFormatDateTime((string)$rv['Ngay_Phan_Hoi']) : date('d/m/Y H:i', strtotime((string)$rv['Ngay_Phan_Hoi']))) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div><?= e((string)$rv['Phan_Hoi_Khach_San']) ?></div>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (empty($modState['can_restore_public'])): ?>
                            <span class="ha-badge <?= e((string)$modState['badge_class']) ?>" data-review-quarantined="1" title="<?= e((string)$modState['reason']) ?>">
                                <i class="fa-solid fa-shield-halved"></i> <?= e((string)$modState['badge_label']) ?>
                            </span>
                            <div style="font-size:10.8px;color:#64748b;margin-top:3px;line-height:1.35">
                                <?= e(!empty($auditRow['Ly_Do']) ? (string)$auditRow['Ly_Do'] : (string)$modState['reason']) ?>
                            </div>
                            <?php else: ?>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('review', (string)$rv['Trang_Thai']) : ('<span class="ha-badge ' . ($isAct ? 'ha-badge--green' : 'ha-badge--red') . '">' . ($isAct ? 'Đang hiển thị' : 'Đã ẩn') . '</span>') ?>
                            <?php endif; ?>
                        </td>
                        <td class="adm-col-actions">
                            <?php if (empty($modState['can_restore_public']) && !$isAct): ?>
                            <span class="ha-badge ha-badge--slate" title="Không thể khôi phục hiển thị công khai khi đơn chưa hoàn tất trả phòng; bản ghi được giữ nguyên để đối chiếu kiểm toán.">
                                <i class="fa-solid fa-lock"></i> Đã cách ly (bảo toàn lịch sử)
                            </span>
                            <?php else: ?>
                            <form method="POST" action="<?= e($revPostActionUrl) ?>" style="display:inline;margin:0">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="ma_danh_gia" value="<?= (int)$rv['Ma_Danh_Gia'] ?>">
                                <input type="hidden" name="new_status" value="<?= $isAct ? 'hidden' : 'active' ?>">
                                <button type="submit" class="ha-btn ha-btn--sm <?= $isAct ? 'ha-btn--soft-danger' : 'ha-btn--primary' ?>">
                                    <i class="fa-solid <?= $isAct ? 'fa-eye-slash' : 'fa-eye' ?>"></i>
                                    <?= $isAct ? (empty($modState['can_restore_public']) ? 'Cách ly ngay' : 'Ẩn đánh giá') : 'Hiển thị lại' ?>
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($revTotalPages > 1 && function_exists('admRenderPagination')): ?>
            <?= admRenderPagination($revCurPage, $revTotalPages, $revTotalRows, BASE_URL . 'admin/danh-gia/', $revQueryParams) ?>
        <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
