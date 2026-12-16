<?php
/**
 * ajax/hotel-reviews-live.php
 * Trả về điểm đánh giá đồng bộ mới nhất & danh sách đánh giá TÍCH CỰC (>= 8/10)
 * để khung Tổng quan tự cập nhật ngay lập tức khi có khách gửi đánh giá mới.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/rating-functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$hotelId = isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : 0;
if ($hotelId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_hotel_id'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $db = (new Database())->getConnection();
    $summaryMap = boFetchHotelRatingSummaries($db, [$hotelId]);
    $summary = $summaryMap[$hotelId] ?? boSummarizeHotelReviews([]);

    $dgScaleSelect = boDanhGiaHasScaleColumn($db) ? ', dg.Thang_Diem' : '';
    $dgValidWhere  = boBuildValidReviewSqlPredicate('dg', 'dp');
    $stmt = $db->prepare("
        SELECT dg.Ma_Danh_Gia, dg.So_Diem{$dgScaleSelect}, dg.Tieu_De, dg.Noi_Dung, dg.Ngay_Tao,
               COALESCE(nd.Ho_Ten, 'Khách hàng') AS Ho_Ten
        FROM   DANHGIA dg
        LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dg.Ma_Nguoi_Dung
        LEFT JOIN DATPHONG dp  ON dp.Ma_Dat_Phong  = dg.Ma_Dat_Phong
        WHERE  dg.Ma_Khach_San = :id
          AND  {$dgValidWhere}
        ORDER  BY dg.Ngay_Tao DESC, dg.Ma_Danh_Gia DESC
        LIMIT  12
    ");
    $stmt->execute([':id' => $hotelId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $positiveReviews = [];
    $nowTs = time();
    foreach ($rows as $dgRow) {
        $scRaw = (float)($dgRow['So_Diem'] ?? 0);
        $scMax = (int)($dgRow['Thang_Diem'] ?? 10);
        $sc10  = ($scMax === 10) ? $scRaw : ($scRaw * 2.0);
        if ($sc10 < 8.0) {
            continue;
        }
        $tsVal = strtotime((string)($dgRow['Ngay_Tao'] ?? '')) ?: $nowTs;
        $diffSec = max(0, $nowTs - $tsVal);
        if ($diffSec < 60) {
            $timeAgo = 'Vừa xong';
        } elseif ($diffSec < 3600) {
            $timeAgo = (int)floor($diffSec / 60) . ' phút trước';
        } elseif ($diffSec < 86400) {
            $timeAgo = (int)floor($diffSec / 3600) . ' giờ trước';
        } elseif ($diffSec < 172800) {
            $timeAgo = 'Hôm qua';
        } else {
            $timeAgo = min(30, (int)floor($diffSec / 86400)) . ' ngày trước';
        }
        $positiveReviews[] = [
            'id'       => (int)$dgRow['Ma_Danh_Gia'],
            'author'   => trim((string)($dgRow['Ho_Ten'] ?? 'Khách hàng')),
            'score10'  => number_format($sc10, 1, ',', ''),
            'title'    => trim((string)($dgRow['Tieu_De'] ?? '')),
            'body'     => trim((string)($dgRow['Noi_Dung'] ?? '')),
            'time_ago' => $timeAgo,
        ];
    }

    $score10 = (float)($summary['normalized_score_10'] ?? $summary['primary_score'] ?? 0.0);
    echo json_encode([
        'ok'               => true,
        'hotel_id'         => $hotelId,
        'has_reviews'      => !empty($summary['has_reviews']),
        'score_10'         => round($score10, 1),
        'score_10_vi'      => number_format($score10, 1, ',', ''),
        'formatted_score'  => (string)($summary['formatted_score'] ?? (number_format($score10, 1) . '/10')),
        'label'            => (string)($summary['primary_label'] ?? ''),
        'total_count'      => (int)($summary['total_count'] ?? 0),
        'positive_reviews' => $positiveReviews,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'server_error'], JSON_UNESCAPED_UNICODE);
}
