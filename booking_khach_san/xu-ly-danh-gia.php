<?php
/**
 * [BC164] xu-ly-danh-gia.php
 * Tiếp nhận đánh giá sau lưu trú của khách hàng với ràng buộc chặt chẽ:
 * - Bắt buộc đăng nhập, POST + CSRF hợp lệ.
 * - Khóa dòng DATPHONG FOR UPDATE trong transaction: bắt buộc đúng chủ đơn (owner match),
 *   DATPHONG.Trang_Thai_Dat_Phong === 'da_tra_phong', Ngay_Tra_Phong <= hôm nay (+07:00),
 *   khớp Ma_Khach_San và tối đa 1 đánh giá / 1 đơn đặt phòng.
 * - Lưu rõ Thang_Diem = 10 (thang 1–10) và đồng bộ điểm khách sạn qua boSyncHotelRatingCache().
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/rating-functions.php';
requireLogin();

$wantsJson = function_exists('isApiOrJsonRequest') && isApiOrJsonRequest();
$failReview = static function (int $httpStatus, string $errorCode, string $message, string $redirectUrl) use ($wantsJson): never {
    if ($wantsJson) {
        http_response_code($httpStatus);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'    => false,
            'error_code' => $errorCode,
            'message'    => $message,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . $redirectUrl);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $failReview(405, 'method_not_allowed', 'Chỉ hỗ trợ phương thức POST.', BASE_URL . 'dat-phong-cua-toi.php');
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error_code' => 'csrf_invalid', 'message' => 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    exit('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.');
}

$db  = (new Database())->getConnection();
$uid = currentUserId();

$bid           = (int)($_POST['booking_id']     ?? 0);
$hotelId       = (int)($_POST['hotel_id']       ?? 0);
$rating        = (int)($_POST['rating']         ?? 0);
$title         = trim((string)($_POST['title']   ?? ''));
$content       = trim((string)($_POST['content'] ?? ''));
$confirmReview = isset($_POST['confirm_review']);

// ── Validate cơ bản ──────────────────────────────────────────────────────────
$errors = [];
if ($bid     <= 0)                         $errors[] = 'invalid';
if ($hotelId <= 0)                         $errors[] = 'invalid';
if ($rating < 1 || $rating > 10)           $errors[] = 'invalid';
if ($title === '' || mb_strlen($title, 'UTF-8') > 200) $errors[] = 'invalid';
if ($content === '')                       $errors[] = 'invalid';
if (!$confirmReview)                       $errors[] = 'invalid';

if (!empty($errors)) {
    $failReview(
        400,
        'invalid',
        'Thông tin đánh giá không hợp lệ (điểm 1–10, tiêu đề, nội dung và xác nhận lưu trú là bắt buộc).',
        BASE_URL . 'danh-gia.php?booking_id=' . $bid . '&error=invalid'
    );
}

// ── Kiểm tra điều kiện sau lưu trú + lưu đánh giá nguyên tử trong transaction ─
try {
    $db->beginTransaction();

    $elig = boEvaluateBookingReviewEligibility($db, $bid, $uid, true);
    if (empty($elig['eligible'])) {
        $db->rollBack();
        $code = (string)($elig['error_code'] ?? 'not_completed');
        $http = (int)($elig['http_status'] ?? 409);
        $msg  = (string)($elig['message'] ?? 'Đơn đặt phòng chưa đủ điều kiện gửi đánh giá.');
        $redirect = in_array($code, ['not_found', 'forbidden_owner'], true)
            ? (BASE_URL . 'dat-phong-cua-toi.php')
            : (BASE_URL . 'danh-gia.php?booking_id=' . $bid . '&error=' . urlencode($code));
        $failReview($http, $code, $msg, $redirect);
    }

    $dp = $elig['booking'];
    if ((int)$dp['Ma_Khach_San'] !== $hotelId) {
        $db->rollBack();
        $failReview(
            400,
            'hotel_mismatch',
            'Khách sạn không khớp với đơn đặt phòng.',
            BASE_URL . 'dat-phong-cua-toi.php'
        );
    }

    // Insert DANHGIA (ghi rõ Thang_Diem = 10 khi cột tồn tại để không rơi vào DEFAULT 5)
    if (boDanhGiaHasScaleColumn($db)) {
        $db->prepare("
            INSERT INTO DANHGIA
                (Ma_Nguoi_Dung, Ma_Khach_San, Ma_Dat_Phong, So_Diem, Thang_Diem, Tieu_De, Noi_Dung, Trang_Thai, Ngay_Tao)
            VALUES
                (:uid, :hid, :bid, :diem, 10, :tieu_de, :noi_dung, 'active', NOW())
        ")->execute([
            ':uid'      => $uid,
            ':hid'      => $hotelId,
            ':bid'      => $bid,
            ':diem'     => $rating,
            ':tieu_de'  => $title,
            ':noi_dung' => $content,
        ]);
    } else {
        $db->prepare("
            INSERT INTO DANHGIA
                (Ma_Nguoi_Dung, Ma_Khach_San, Ma_Dat_Phong, So_Diem, Tieu_De, Noi_Dung, Trang_Thai, Ngay_Tao)
            VALUES
                (:uid, :hid, :bid, :diem, :tieu_de, :noi_dung, 'active', NOW())
        ")->execute([
            ':uid'      => $uid,
            ':hid'      => $hotelId,
            ':bid'      => $bid,
            ':diem'     => $rating,
            ':tieu_de'  => $title,
            ':noi_dung' => $content,
        ]);
    }

    // Đồng bộ lại điểm trung bình & số lượng đánh giá khách sạn chuẩn BC164
    boSyncHotelRatingCache($db, $hotelId);

    $db->commit();

    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'    => true,
            'booking_id' => $bid,
            'hotel_id'   => $hotelId,
            'message'    => 'Cảm ơn bạn đã gửi đánh giá sau lưu trú.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&reviewed=1');
    exit;

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $failReview(
        500,
        'failed',
        'Gửi đánh giá thất bại. Vui lòng thử lại.',
        BASE_URL . 'danh-gia.php?booking_id=' . $bid . '&error=failed'
    );
}
