<?php
/**
 * [BC162 / BC164] includes/rating-functions.php
 * Bộ hàm dùng chung chuẩn hóa ĐÁNH GIÁ TRUNG THỰC:
 * - Tách bạch thang 1–5 cũ và 1–10 mới (tuyệt đối không nhân đôi điểm cũ, không bịa thêm đánh giá).
 * - [BC164] Chỉ tính các bản ghi DANHGIA có Trang_Thai = 'active' VÀ (nếu gắn Ma_Dat_Phong) đơn đặt
 *   phòng liên kết bắt buộc ở trạng thái 'da_tra_phong' (đã hoàn tất lưu trú thực tế).
 * - Kiểm tra điều kiện gửi đánh giá sau lưu trú (owner match + da_tra_phong + tối đa 1 đánh giá/đơn).
 * - Phát hiện / gắn nhãn minh bạch ẢNH MINH HỌA NỘI BỘ từ ANH_KHACHSAN.Mo_Ta & ANH_LOAI_PHONG.Mo_Ta.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}

/**
 * Kiểm tra bảng DANHGIA đã có cột Thang_Diem hay chưa (tương thích ngược trước & sau mig_bc162_03).
 */
function boDanhGiaHasScaleColumn(PDO $db): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $stmt = $db->query("SHOW COLUMNS FROM DANHGIA LIKE 'Thang_Diem'");
        $cache = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cache = false;
    }
    return $cache;
}

/**
 * Xác định thang điểm thực tế (5 hoặc 10) cho một bản ghi đánh giá DANHGIA.
 * - Nếu So_Diem > 5: chắc chắn thuộc thang 1–10.
 * - Nếu có cột Thang_Diem hợp lệ (5 hoặc 10): dùng đúng giá trị lưu trữ.
 * - Mặc định với dữ liệu lịch sử So_Diem <= 5 chưa có Thang_Diem: thang 1–5 (không tự nhân đôi).
 */
function boDetectReviewScale(array $reviewRow): int
{
    $score = (float)($reviewRow['So_Diem'] ?? 0);
    if ($score > 5.0) {
        return 10;
    }
    if (isset($reviewRow['Thang_Diem']) && $reviewRow['Thang_Diem'] !== null && $reviewRow['Thang_Diem'] !== '') {
        $explicit = (int)$reviewRow['Thang_Diem'];
        if ($explicit === 10) {
            return 10;
        }
        if ($explicit === 5) {
            return 5;
        }
    }
    return 5;
}

/**
 * [BC163] Quy đổi chuẩn hóa điểm đánh giá về thang 10 dùng chung phục vụ so sánh / xếp hạng / phân tích nội bộ.
 * Lưu ý minh bạch: hiển thị công khai vẫn luôn giữ nguyên thang điểm gốc (5.0/5 hoặc x.x/10) thông qua
 * boSummarizeHotelReviews(), không ghi đè điểm lưu trong CSDL.
 */
function boNormalizeRatingTo10(float $score, int $scale = 5): ?float
{
    if ($score <= 0.0) {
        return null;
    }
    $effectiveScale = ($scale === 10 || $score > 5.0) ? 10 : 5;
    if ($effectiveScale === 10) {
        return round(min(10.0, max(1.0, $score)), 2);
    }
    $clamped5 = min(5.0, max(1.0, $score));
    return round($clamped5 * 2.0, 2);
}

/**
 * Nhãn đánh giá tiếng Việt chính xác theo đúng thang điểm (1–5 hoặc 1–10).
 */
function boGetRatingLabelForScale(float $score, int $scale = 5): string
{
    if ($score <= 0.0) {
        return '';
    }
    if ($scale === 5) {
        if ($score >= 4.5) return 'Xuất sắc';
        if ($score >= 4.0) return 'Rất tốt';
        if ($score >= 3.5) return 'Tốt';
        if ($score >= 3.0) return 'Khá';
        return 'Bình thường';
    }
    if ($score >= 9.0) return 'Xuất sắc';
    if ($score >= 8.0) return 'Rất tốt';
    if ($score >= 7.0) return 'Tốt';
    if ($score >= 6.0) return 'Khá';
    return 'Bình thường';
}

/**
 * [BC164] Trả về mệnh đề SQL chuẩn xác định một đánh giá hợp lệ sau lưu trú:
 *   dg.Trang_Thai = 'active' AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
 */
function boBuildValidReviewSqlPredicate(string $dgAlias = 'dg', string $dpAlias = 'dp'): string
{
    $dg = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($dgAlias)) ? trim($dgAlias) : 'dg';
    $dp = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($dpAlias)) ? trim($dpAlias) : 'dp';
    return "({$dg}.Trang_Thai = 'active' AND ({$dg}.Ma_Dat_Phong IS NULL OR {$dp}.Trang_Thai_Dat_Phong = 'da_tra_phong'))";
}

/**
 * [BC164] Kiểm tra 1 dòng đánh giá DANHGIA có đủ điều kiện hợp lệ để tính vào điểm hiển thị hay không.
 * - Nếu dòng có cột Trang_Thai: bắt buộc === 'active'.
 * - Nếu dòng gắn Ma_Dat_Phong > 0: bắt buộc đơn DATPHONG liên kết có trạng thái === 'da_tra_phong'.
 */
function boIsReviewRowPostStayEligible(array $row): bool
{
    if (array_key_exists('Trang_Thai', $row)) {
        $st = strtolower(trim((string)($row['Trang_Thai'] ?? '')));
        if ($st !== 'active') {
            return false;
        }
    }

    $bookingId = (int)($row['Ma_Dat_Phong'] ?? 0);
    if ($bookingId > 0) {
        $dpStatus = '';
        if (array_key_exists('Trang_Thai_Dat_Phong', $row)) {
            $dpStatus = trim((string)($row['Trang_Thai_Dat_Phong'] ?? ''));
        } elseif (array_key_exists('DP_Trang_Thai', $row)) {
            $dpStatus = trim((string)($row['DP_Trang_Thai'] ?? ''));
        }
        if ($dpStatus !== 'da_tra_phong') {
            return false;
        }
    }

    return true;
}

/**
 * [BC164] Phân loại trạng thái kiểm duyệt / cách ly một bản ghi DANHGIA phục vụ Admin kiểm duyệt & kiểm toán.
 *
 * @return array<string, mixed>
 */
function boClassifyReviewModerationState(array $row): array
{
    $status    = strtolower(trim((string)($row['Trang_Thai'] ?? 'active')));
    $bookingId = (int)($row['Ma_Dat_Phong'] ?? 0);
    $dpStatus  = trim((string)($row['DP_Trang_Thai'] ?? ($row['Trang_Thai_Dat_Phong'] ?? '')));

    if ($bookingId > 0 && $dpStatus !== 'da_tra_phong') {
        $isQuarantined = ($status === 'hidden');
        $dpHumanMap = [
            'da_huy'        => 'Đơn đã hủy',
            'cho_xac_nhan'  => 'Chờ xác nhận',
            'da_xac_nhan'   => 'Đã xác nhận, chưa trả phòng',
            'da_nhan_phong' => 'Đang lưu trú, chưa trả phòng',
            'khong_den'     => 'Khách không đến',
        ];
        $dpHuman = $dpHumanMap[$dpStatus] ?? 'Chưa hoàn tất lưu trú';

        return [
            'code'                  => $isQuarantined ? 'quarantined_uncompleted' : 'invalid_active_uncompleted',
            'is_post_stay_eligible' => false,
            'is_quarantined'        => $isQuarantined,
            'is_unlinked_sample'    => false,
            'can_restore_public'    => false,
            'badge_label'           => $isQuarantined
                ? 'Cách ly — Chưa đủ điều kiện sau lưu trú'
                : 'Không hợp lệ — Chưa đủ điều kiện sau lưu trú',
            'badge_class'           => $isQuarantined ? 'ha-badge--amber' : 'ha-badge--red',
            'reason'                => 'Đơn liên kết DP #' . $bookingId . ' đang ở trạng thái: ' . $dpHuman . ' (yêu cầu hoàn tất trả phòng).',
        ];
    }

    if ($bookingId <= 0) {
        return [
            'code'                  => $status === 'active' ? 'unlinked_sample_active' : 'unlinked_sample_hidden',
            'is_post_stay_eligible' => ($status === 'active'),
            'is_quarantined'        => false,
            'is_unlinked_sample'    => true,
            'can_restore_public'    => true,
            'badge_label'           => $status === 'active' ? 'Đang hiển thị (mẫu lịch sử)' : 'Đã ẩn',
            'badge_class'           => $status === 'active' ? 'ha-badge--slate' : 'ha-badge--red',
            'reason'                => 'Đánh giá mẫu không gắn đơn đặt phòng.',
        ];
    }

    return [
        'code'                  => $status === 'active' ? 'eligible_active' : 'moderated_hidden',
        'is_post_stay_eligible' => ($status === 'active'),
        'is_quarantined'        => false,
        'is_unlinked_sample'    => false,
        'can_restore_public'    => true,
        'badge_label'           => $status === 'active' ? 'Đang hiển thị (Hợp lệ sau lưu trú)' : 'Đã ẩn kiểm duyệt',
        'badge_class'           => $status === 'active' ? 'ha-badge--green' : 'ha-badge--red',
        'reason'                => 'Đơn liên kết DP #' . $bookingId . ' đã hoàn tất trả phòng.',
    ];
}

/**
 * [BC164] Kiểm tra điều kiện gửi đánh giá sau lưu trú (Single Source of Truth cho danh-gia.php & xu-ly-danh-gia.php):
 * - Đơn tồn tại & thuộc đúng chủ đơn ($userId === DATPHONG.Ma_Nguoi_Dung).
 * - Trang_Thai_Dat_Phong === 'da_tra_phong' (tuyệt đối không chấp nhận da_huy/cho_xac_nhan/da_xac_nhan/da_nhan_phong).
 * - Ngày trả phòng <= ngày hiện tại theo múi giờ nghiệp vụ (+07:00).
 * - Tối đa 1 bản ghi DANHGIA cho mỗi Ma_Dat_Phong.
 *
 * @return array<string, mixed>
 */
function boEvaluateBookingReviewEligibility(PDO $db, int $bookingId, int $userId, bool $forUpdate = false): array
{
    if ($bookingId <= 0 || $userId <= 0) {
        return [
            'eligible'        => false,
            'error_code'      => 'invalid',
            'http_status'     => 400,
            'message'         => 'Thông tin đơn đặt phòng không hợp lệ.',
            'booking'         => null,
            'existing_review' => null,
        ];
    }

    $lockSql = $forUpdate ? ' FOR UPDATE' : '';
    $st = $db->prepare("
        SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Nguoi_Dung, Ma_Khach_San,
               Trang_Thai_Dat_Phong, Ngay_Nhan_Phong, Ngay_Tra_Phong
        FROM   DATPHONG
        WHERE  Ma_Dat_Phong = :bid
        LIMIT  1{$lockSql}
    ");
    $st->execute([':bid' => $bookingId]);
    $dp = $st->fetch(PDO::FETCH_ASSOC);

    if (!$dp) {
        return [
            'eligible'        => false,
            'error_code'      => 'not_found',
            'http_status'     => 404,
            'message'         => 'Không tìm thấy đơn đặt phòng.',
            'booking'         => null,
            'existing_review' => null,
        ];
    }

    if ((int)$dp['Ma_Nguoi_Dung'] !== $userId) {
        return [
            'eligible'        => false,
            'error_code'      => 'forbidden_owner',
            'http_status'     => 403,
            'message'         => 'Bạn không phải chủ sở hữu của đơn đặt phòng này.',
            'booking'         => null,
            'existing_review' => null,
        ];
    }

    // Kiểm tra đã có bản ghi DANHGIA nào gắn Ma_Dat_Phong chưa (1 đánh giá / 1 đơn)
    $stDg = $db->prepare("
        SELECT *
        FROM   DANHGIA
        WHERE  Ma_Dat_Phong = :bid
        ORDER  BY Ma_Danh_Gia ASC
        LIMIT  1{$lockSql}
    ");
    $stDg->execute([':bid' => $bookingId]);
    $existing = $stDg->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($existing) {
        return [
            'eligible'        => false,
            'error_code'      => 'already',
            'http_status'     => 409,
            'message'         => 'Đơn đặt phòng này đã có đánh giá trước đó (tối đa 1 đánh giá cho mỗi đơn).',
            'booking'         => $dp,
            'existing_review' => $existing,
        ];
    }

    // Bắt buộc trạng thái đúng 'da_tra_phong'
    if (trim((string)$dp['Trang_Thai_Dat_Phong']) !== 'da_tra_phong') {
        return [
            'eligible'        => false,
            'error_code'      => 'not_completed',
            'http_status'     => 409,
            'message'         => 'Chỉ khách hàng đã hoàn tất trả phòng mới được gửi đánh giá.',
            'booking'         => $dp,
            'existing_review' => null,
        ];
    }

    $todayIso = function_exists('boToday') ? boToday() : date('Y-m-d');
    $checkoutIso = substr(trim((string)($dp['Ngay_Tra_Phong'] ?? '')), 0, 10);
    if ($checkoutIso === '' || $checkoutIso > $todayIso) {
        return [
            'eligible'        => false,
            'error_code'      => 'not_completed',
            'http_status'     => 409,
            'message'         => 'Chưa đến thời điểm hoàn tất trả phòng để gửi đánh giá.',
            'booking'         => $dp,
            'existing_review' => null,
        ];
    }

    return [
        'eligible'        => true,
        'error_code'      => '',
        'http_status'     => 200,
        'message'         => '',
        'booking'         => $dp,
        'existing_review' => null,
    ];
}

/**
 * Tổng hợp danh sách các bản ghi DANHGIA hợp lệ sau lưu trú của một khách sạn một cách trung thực:
 * - [BC164] Bắt buộc Trang_Thai = 'active' VÀ (nếu có Ma_Dat_Phong) đơn DATPHONG phải ở trạng thái 'da_tra_phong'.
 * - Tách riêng nhóm thang 1–5 và thang 1–10 (KHÔNG nhân đôi điểm 1–5 thành 1–10).
 * - Nếu chỉ có 1 thang điểm: hiển thị đúng thang điểm đó (ví dụ 5.0/5 hoặc 8.8/10).
 * - Nếu có đồng thời cả hai thang điểm (mixed): ưu tiên hiển thị thang 1–10 mới kèm ghi chú minh bạch
 *   số lượng & điểm TB của nhóm thang 1–5 cũ.
 */
function boSummarizeHotelReviews(array $reviewRows): array
{
    $sum5 = 0.0;
    $cnt5 = 0;
    $sum10 = 0.0;
    $cnt10 = 0;
    $normSum = 0.0;
    $norm10Sum = 0.0;

    foreach ($reviewRows as $row) {
        if (!is_array($row) || !boIsReviewRowPostStayEligible($row)) {
            continue;
        }
        $score = (float)($row['So_Diem'] ?? 0);
        if ($score <= 0.0) {
            continue;
        }
        $scale = boDetectReviewScale($row);
        $norm10 = boNormalizeRatingTo10($score, $scale);
        if ($norm10 !== null) {
            $norm10Sum += $norm10;
        }
        if ($scale === 10) {
            $clamped = min(10.0, max(1.0, $score));
            $sum10 += $clamped;
            $cnt10++;
            $normSum += ($clamped / 10.0);
        } else {
            $clamped = min(5.0, max(1.0, $score));
            $sum5 += $clamped;
            $cnt5++;
            $normSum += ($clamped / 5.0);
        }
    }

    $total = $cnt5 + $cnt10;
    if ($total === 0) {
        return [
            'has_reviews'         => false,
            'total_count'         => 0,
            'scale_5_count'       => 0,
            'scale_5_avg'         => null,
            'scale_10_count'      => 0,
            'scale_10_avg'        => null,
            'display_mode'        => 'unrated',
            'primary_score'       => null,
            'primary_scale'       => null,
            'primary_label'       => '',
            'formatted_score'     => '',
            'empty_label'         => 'Chưa có đánh giá sau lưu trú',
            'scale_note'          => '',
            'normalized_ratio'    => null,
            'normalized_score_10' => null,
        ];
    }

    $avg5  = $cnt5 > 0 ? round($sum5 / $cnt5, 1) : null;
    $avg10 = $cnt10 > 0 ? round($sum10 / $cnt10, 1) : null;
    $normRatio = round($normSum / $total, 4);
    $normScore10 = round($norm10Sum / $total, 2);

    if ($cnt10 > 0 && $cnt5 === 0) {
        return [
            'has_reviews'         => true,
            'total_count'         => $total,
            'scale_5_count'       => 0,
            'scale_5_avg'         => null,
            'scale_10_count'      => $cnt10,
            'scale_10_avg'        => $avg10,
            'display_mode'        => 'scale_10',
            'primary_score'       => $avg10,
            'primary_scale'       => 10,
            'primary_label'       => boGetRatingLabelForScale((float)$avg10, 10),
            'formatted_score'     => number_format((float)$avg10, 1) . '/10',
            'scale_note'          => '',
            'normalized_ratio'    => $normRatio,
            'normalized_score_10' => $normScore10,
        ];
    }

    if ($cnt5 > 0 && $cnt10 === 0) {
        return [
            'has_reviews'         => true,
            'total_count'         => $total,
            'scale_5_count'       => $cnt5,
            'scale_5_avg'         => $avg5,
            'scale_10_count'      => 0,
            'scale_10_avg'        => null,
            'display_mode'        => 'scale_5',
            'primary_score'       => $avg5,
            'primary_scale'       => 5,
            'primary_label'       => boGetRatingLabelForScale((float)$avg5, 5),
            'formatted_score'     => number_format((float)$avg5, 1) . '/5',
            'scale_note'          => '',
            'normalized_ratio'    => $normRatio,
            'normalized_score_10' => $normScore10,
        ];
    }

    // Mixed: có cả đánh giá mới (1-10) và đánh giá cũ (1-5) — tách bạch hoàn toàn, KHÔNG tự nhân đôi
    $note = 'Gồm ' . $cnt10 . ' đánh giá thang 1–10 (TB ' . number_format((float)$avg10, 1) . '/10) và '
          . $cnt5 . ' đánh giá cũ thang 1–5 (TB ' . number_format((float)$avg5, 1) . '/5; không quy đổi nhân đôi).';

    return [
        'has_reviews'         => true,
        'total_count'         => $total,
        'scale_5_count'       => $cnt5,
        'scale_5_avg'         => $avg5,
        'scale_10_count'      => $cnt10,
        'scale_10_avg'        => $avg10,
        'display_mode'        => 'mixed',
        'primary_score'       => $avg10,
        'primary_scale'       => 10,
        'primary_label'       => boGetRatingLabelForScale((float)$avg10, 10),
        'formatted_score'     => number_format((float)$avg10, 1) . '/10',
        'scale_note'          => $note,
        'normalized_ratio'    => $normRatio,
        'normalized_score_10' => $normScore10,
    ];
}

/**
 * Nạp toàn bộ tóm tắt đánh giá DANHGIA hợp lệ sau lưu trú theo từng Ma_Khach_San trong 1 truy vấn duy nhất (cached theo request).
 * [BC164] Bắt buộc dg.Trang_Thai = 'active' AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong').
 * Đảm bảo 0 truy vấn N+1 kể cả khi gọi trong vòng lặp hotel-card.php từ tim-kiem.php.
 *
 * @return array<int, array<string, mixed>>
 */
function boGetAllActiveHotelRatingSummaries(PDO $db, bool $forceRefresh = false): array
{
    static $cachedSummaries = null;
    if ($cachedSummaries !== null && !$forceRefresh) {
        return $cachedSummaries;
    }

    $cachedSummaries = [];
    try {
        $scaleCol = boDanhGiaHasScaleColumn($db) ? ', dg.Thang_Diem' : '';
        $validWhere = boBuildValidReviewSqlPredicate('dg', 'dp');
        $stmt = $db->query("
            SELECT dg.Ma_Khach_San, dg.Ma_Dat_Phong, dg.So_Diem{$scaleCol}, dg.Trang_Thai,
                   dp.Trang_Thai_Dat_Phong
            FROM   DANHGIA dg
            LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
            WHERE  {$validWhere}
        ");
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hid = (int)$row['Ma_Khach_San'];
            if ($hid > 0) {
                $grouped[$hid][] = $row;
            }
        }
        foreach ($grouped as $hid => $rows) {
            $summary = boSummarizeHotelReviews($rows);
            if (!empty($summary['has_reviews'])) {
                $cachedSummaries[$hid] = $summary;
            }
        }
    } catch (Throwable $e) {
        $cachedSummaries = [];
    }

    return $cachedSummaries;
}

/**
 * Lấy tóm tắt đánh giá trung thực cho một tập danh sách Ma_Khach_San (bulk, 0 N+1).
 *
 * @param int[] $hotelIds
 * @return array<int, array<string, mixed>>
 */
function boFetchHotelRatingSummaries(PDO $db, array $hotelIds): array
{
    $all = boGetAllActiveHotelRatingSummaries($db);
    $empty = boSummarizeHotelReviews([]);
    $out = [];
    foreach ($hotelIds as $rawId) {
        $hid = (int)$rawId;
        if ($hid > 0) {
            $out[$hid] = $all[$hid] ?? $empty;
        }
    }
    return $out;
}

/**
 * Chuẩn hóa thông tin đánh giá hiển thị cho một thẻ khách sạn (hotel-card.php, index.php, chi-tiet-khach-san.php).
 * Luôn ưu tiên dữ liệu thực từ bảng DANHGIA (tránh hiển thị bộ đếm cũ 943 khi chưa đồng bộ).
 */
function boResolveHotelCardRating(array $hotelRow, ?PDO $db = null): array
{
    if (isset($hotelRow['_rating_summary']) && is_array($hotelRow['_rating_summary'])) {
        return $hotelRow['_rating_summary'];
    }

    $hid = (int)($hotelRow['Ma_Khach_San'] ?? 0);
    if ($db instanceof PDO && $hid > 0) {
        $all = boGetAllActiveHotelRatingSummaries($db);
        return $all[$hid] ?? boSummarizeHotelReviews([]);
    }

    // Fallback thuần dữ liệu mảng khi không có $db
    $cnt = (int)($hotelRow['So_Danh_Gia'] ?? $hotelRow['So_Luong_Danh_Gia'] ?? 0);
    $avg = (float)($hotelRow['Diem_Danh_Gia'] ?? 0);
    if ($cnt <= 0 || $avg <= 0.0) {
        return boSummarizeHotelReviews([]);
    }
    $scale = ($avg <= 5.0) ? 5 : 10;
    return [
        'has_reviews'      => true,
        'total_count'      => $cnt,
        'scale_5_count'    => $scale === 5 ? $cnt : 0,
        'scale_5_avg'      => $scale === 5 ? round($avg, 1) : null,
        'scale_10_count'   => $scale === 10 ? $cnt : 0,
        'scale_10_avg'     => $scale === 10 ? round($avg, 1) : null,
        'display_mode'     => $scale === 5 ? 'scale_5' : 'scale_10',
        'primary_score'    => round($avg, 1),
        'primary_scale'    => $scale,
        'primary_label'    => boGetRatingLabelForScale($avg, $scale),
        'formatted_score'     => number_format($avg, 1) . '/' . $scale,
        'scale_note'          => '',
        'normalized_ratio'    => round($avg / $scale, 4),
        'normalized_score_10' => boNormalizeRatingTo10($avg, $scale),
    ];
}

/**
 * Đồng bộ lại bộ đệm KHACHSAN.Diem_Danh_Gia & KHACHSAN.So_Luong_Danh_Gia từ các bản ghi DANHGIA
 * hợp lệ sau lưu trú thực tế (Trang_Thai = 'active' và nếu gắn đơn thì DATPHONG = 'da_tra_phong').
 */
function boSyncHotelRatingCache(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0) {
        return boSummarizeHotelReviews([]);
    }
    $scaleCol   = boDanhGiaHasScaleColumn($db) ? ', dg.Thang_Diem' : '';
    $validWhere = boBuildValidReviewSqlPredicate('dg', 'dp');
    $st = $db->prepare("
        SELECT dg.Ma_Dat_Phong, dg.So_Diem{$scaleCol}, dg.Trang_Thai,
               dp.Trang_Thai_Dat_Phong
        FROM   DANHGIA dg
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE  dg.Ma_Khach_San = :hid
          AND  {$validWhere}
    ");
    $st->execute([':hid' => $hotelId]);
    $summary = boSummarizeHotelReviews($st->fetchAll(PDO::FETCH_ASSOC));

    $storedScore = $summary['primary_score'] !== null ? round((float)$summary['primary_score'], 1) : 0.0;
    $storedCount = (int)$summary['total_count'];

    $upd = $db->prepare('UPDATE KHACHSAN SET Diem_Danh_Gia = :score, So_Luong_Danh_Gia = :cnt WHERE Ma_Khach_San = :hid');
    $upd->execute([
        ':score' => $storedScore,
        ':cnt'   => $storedCount,
        ':hid'   => $hotelId,
    ]);

    // Làm mới cache request hiện tại để hiển thị ngay trạng thái đồng bộ
    boGetAllActiveHotelRatingSummaries($db, true);

    return $summary;
}

// ============================================================================
// NHÃN ẢNH MINH HỌA NỘI BỘ (ĐỌC TỪ ANH_KHACHSAN.Mo_Ta & ANH_LOAI_PHONG.Mo_Ta)
// ============================================================================

/**
 * Kiểm tra chuỗi Mo_Ta có chỉ rõ đây là ảnh minh họa nội bộ đồ án hay không.
 */
function boIsIllustrativeMediaCaption(?string $moTa): bool
{
    $txt = trim((string)$moTa);
    if ($txt === '') {
        return false;
    }
    $lower = mb_strtolower($txt, 'UTF-8');
    $markers = [
        'minh họa',
        'minh hoa',
        'chờ ảnh đối tác',
        'cho anh doi tac',
        'nội bộ đồ án',
        'noi bo do an',
        'phối cảnh 3d',
        'phoi canh 3d',
    ];
    foreach ($markers as $m) {
        if (mb_strpos($lower, $m) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Nạp bản đồ [Ma_Khach_San => Mo_Ta] cho các ảnh đại diện có chú thích minh họa nội bộ (1 truy vấn nhẹ, cached).
 *
 * @return array<int, string>
 */
function boFetchIllustrativeCoverMap(PDO $db): array
{
    static $coverMap = null;
    if ($coverMap !== null) {
        return $coverMap;
    }
    $coverMap = [];
    try {
        $stmt = $db->query("
            SELECT Ma_Khach_San, Mo_Ta
            FROM   ANH_KHACHSAN
            WHERE  La_Anh_Chinh = 1
              AND  Mo_Ta IS NOT NULL
              AND  Mo_Ta <> ''
            ORDER  BY Thu_Tu_Hien_Thi ASC, Ma_Anh ASC
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hid = (int)$row['Ma_Khach_San'];
            $desc = trim((string)$row['Mo_Ta']);
            if ($hid > 0 && !isset($coverMap[$hid]) && boIsIllustrativeMediaCaption($desc)) {
                $coverMap[$hid] = $desc;
            }
        }
    } catch (Throwable $e) {
        // Cột Mo_Ta có thể chưa tồn tại trên môi trường cũ
        $coverMap = [];
    }
    return $coverMap;
}

/**
 * Lấy chú thích ảnh minh họa nội bộ cho một khách sạn (trả '' nếu là ảnh xác thực hoặc không có chú thích minh họa).
 */
function boGetHotelIllustrativeCaption(array $hotelRow, ?PDO $db = null): string
{
    if (array_key_exists('Anh_Chinh_Mo_Ta', $hotelRow)) {
        $raw = trim((string)($hotelRow['Anh_Chinh_Mo_Ta'] ?? ''));
        return boIsIllustrativeMediaCaption($raw) ? $raw : '';
    }
    $hid = (int)($hotelRow['Ma_Khach_San'] ?? 0);
    if ($db instanceof PDO && $hid > 0) {
        $map = boFetchIllustrativeCoverMap($db);
        return $map[$hid] ?? '';
    }
    return '';
}

/**
 * Render badge tinh gọn "Hình ảnh minh họa" với chú thích thân thiện (không lộ ghi chú nội bộ từ Mo_Ta).
 *
 * @param string|null $moTa    Nội dung cột Mo_Ta từ ANH_KHACHSAN / ANH_LOAI_PHONG
 * @param string      $variant 'hcard' (top-right hotel-card) | 'home' (bottom-right index card) | 'gallery' (top-left detail gallery) | 'inline' (room card)
 */
function boRenderIllustrativeMediaBadge(?string $moTa, string $variant = 'hcard'): string
{
    if (!boIsIllustrativeMediaCaption($moTa)) {
        return '';
    }
    $tooltip = htmlspecialchars('Hình ảnh mang tính minh họa cho không gian lưu trú.', ENT_QUOTES, 'UTF-8');

    if ($variant === 'inline') {
        return '<div class="bo-illustrative-badge bo-illustrative-badge--inline" data-illustrative-media="1" title="' . $tooltip . '" '
            . 'style="display:inline-flex;align-items:center;gap:5px;width:fit-content;max-width:100%;padding:2px 8px;border-radius:6px;'
            . 'background:#fef3c7;border:1px solid #fde68a;color:#92400e;font-size:11px;font-weight:700;line-height:1.35">'
            . '<i class="fa-regular fa-image" aria-hidden="true"></i>'
            . '<span>Hình ảnh minh họa</span>'
            . '</div>';
    }

    $posStyle = match ($variant) {
        'home'    => 'bottom:8px;right:8px;',
        'gallery' => 'top:12px;left:12px;z-index:4;',
        default   => 'top:10px;right:10px;z-index:3;',
    };

    return '<span class="bo-illustrative-badge bo-illustrative-badge--' . htmlspecialchars($variant, ENT_QUOTES, 'UTF-8') . '" '
        . 'data-illustrative-media="1" title="' . $tooltip . '" '
        . 'style="position:absolute;' . $posStyle . 'display:inline-flex;align-items:center;gap:4px;'
        . 'padding:3px 8px;border-radius:6px;background:rgba(15,23,42,0.78);backdrop-filter:blur(4px);'
        . 'border:1px solid rgba(254,240,138,0.45);color:#fef9c3;font-size:10.5px;font-weight:700;'
        . 'line-height:1.25;letter-spacing:0.01em;pointer-events:auto;max-width:calc(100% - 20px);white-space:nowrap">'
        . '<i class="fa-regular fa-image" aria-hidden="true"></i>'
        . '<span>Hình ảnh minh họa</span>'
        . '</span>';
}
