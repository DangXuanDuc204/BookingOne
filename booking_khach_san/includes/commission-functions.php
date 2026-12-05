<?php
/**
 * includes/commission-functions.php
 * Quản lý Chiết khấu Hoa hồng nền tảng (CAU_HINH_HOA_HONG, LICH_SU_HOA_HONG, HOA_HONG_DON).
 *
 * Cơ sở tính hoa hồng:
 *   Co_So_Tinh = max(0, Tam_Tinh (tiền phòng trước thuế) + Tong_Tien_Dich_Vu - So_Tien_Giam)
 *   (Không tính thuế/phí 10% vào doanh thu chia sẻ; không cộng thêm hoa hồng vào Tong_Tien khách trả.)
 *
 * Quy tắc:
 * - Không tự áp dụng tỷ lệ mặc định nếu khách sạn chưa cấu hình tỷ lệ hiệu lực tại thời điểm đặt.
 * - Lưu snapshot Ty_Le_Hoa_Hong vào HOA_HONG_DON để không làm thay đổi lịch sử khi chỉnh tỷ lệ mới.
 * - Phân biệt rõ Hoa hồng dự kiến với Hoa hồng thực nhận đủ điều kiện ghi nhận.
 */

require_once __DIR__ . '/payment-functions.php';
require_once __DIR__ . '/hotel-management-functions.php';
require_once __DIR__ . '/data-scope-functions.php';

const COMMISSION_RATE_MIN_PCT = 0.01; // > 0%
const COMMISSION_RATE_MAX_PCT = 50.0; // <= 50% theo chính sách sàn BookingOne

/**
 * Kiểm tra chuỗi ngày ISO YYYY-MM-DD hợp lệ theo lịch thực (chặn 2027-02-29, 2026-02-30, 0000-00-00...).
 */
function parseStrictCommissionIsoDate(string $dateStr): ?DateTimeImmutable
{
    $dateStr = trim($dateStr);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return null;
    }
    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr, $tz);
    if (!$dt || $dt->format('Y-m-d') !== $dateStr) {
        return null;
    }
    $year = (int)$dt->format('Y');
    if ($year < 2020 || $year > 2100) {
        return null;
    }
    return $dt;
}

/**
 * [BC162] Trích xuất ngày hết hiệu lực (Hieu_Luc_Den) của cấu hình hoa hồng (nếu có)
 * từ cột Hieu_Luc_Den hoặc thẻ chuẩn hóa [Hieu_Luc_Den:YYYY-MM-DD] trong Ghi_Chu (không cần DDL).
 */
function extractCommissionEffectiveEndDate(array $row): ?string
{
    if (!empty($row['Hieu_Luc_Den'])) {
        $dt = parseStrictCommissionIsoDate((string)$row['Hieu_Luc_Den']);
        if ($dt) {
            return $dt->format('Y-m-d');
        }
    }
    $note = (string)($row['Ghi_Chu'] ?? '');
    if ($note !== '' && preg_match('/\[Hieu_Luc_Den:(\d{4}-\d{2}-\d{2})\]/', $note, $m)) {
        $dt = parseStrictCommissionIsoDate($m[1]);
        if ($dt) {
            return $dt->format('Y-m-d');
        }
    }
    return null;
}

function stripCommissionMetadataFromNote(?string $note): string
{
    $clean = trim((string)$note);
    if ($clean === '') {
        return '';
    }
    $clean = preg_replace('/\s*\[Hieu_Luc_Den:\d{4}-\d{2}-\d{2}\]\s*/', ' ', $clean);
    return trim((string)preg_replace('/\s{2,}/', ' ', (string)$clean));
}

function buildCommissionNoteWithEndDate(string $humanNote, ?string $endDate): ?string
{
    $cleanHuman = stripCommissionMetadataFromNote($humanNote);
    if ($endDate === null || $endDate === '') {
        return $cleanHuman !== '' ? mb_substr($cleanHuman, 0, 255, 'UTF-8') : null;
    }
    $tag = '[Hieu_Luc_Den:' . $endDate . ']';
    if ($cleanHuman === '') {
        return $tag;
    }
    $maxHuman = max(0, 255 - strlen($tag) - 1);
    return mb_substr($cleanHuman, 0, $maxHuman, 'UTF-8') . ' ' . $tag;
}

/**
 * [BC162] Kiểm tra chồng lấn giữa 2 khoảng hiệu lực [startA, endA] và [startB, endB] (end = null nghĩa là mở đến vô hạn).
 */
function commissionDateRangesOverlap(string $startA, ?string $endA, string $startB, ?string $endB): bool
{
    $effEndA = ($endA !== null && $endA !== '') ? $endA : '9999-12-31';
    $effEndB = ($endB !== null && $endB !== '') ? $endB : '9999-12-31';
    return ($startA <= $effEndB) && ($startB <= $effEndA);
}

/**
 * Đếm số khách sạn trong phạm vi đang có cấu hình tỷ lệ hoa hồng active còn hiệu lực tại $referenceToday.
 */
function countActiveEffectiveCommissionHotels(PDO $db, array $hotelIds, ?string $referenceToday = null): int
{
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
    if (empty($cleanIds)) {
        return 0;
    }
    $tz    = new DateTimeZone('Asia/Ho_Chi_Minh');
    $today = ($referenceToday !== null && parseStrictCommissionIsoDate($referenceToday) !== null)
        ? trim($referenceToday)
        : (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $inPh = implode(',', $cleanIds);
    $st = $db->prepare("
        SELECT Ma_Khach_San, Ngay_Hieu_Luc, Ghi_Chu
        FROM   CAU_HINH_HOA_HONG
        WHERE  Ma_Khach_San IN ({$inPh})
          AND  Trang_Thai = 'active'
          AND  Ngay_Hieu_Luc <= :today
    ");
    $st->execute([':today' => $today]);
    $matchedHotels = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $endDt = extractCommissionEffectiveEndDate($r);
        if ($endDt !== null && $endDt < $today) {
            continue;
        }
        $matchedHotels[(int)$r['Ma_Khach_San']] = true;
    }
    return count($matchedHotels);
}

/**
 * [BC162] Tổng hợp giải trình minh bạch dữ liệu hoa hồng lịch sử (HOA_HONG_DON vs CAU_HINH_HOA_HONG) và ranh giới POL-02.
 */
function getHistoricalCommissionAuditExplanation(PDO $db): array
{
    $out = [
        'cau_hinh_active_count' => 0,
        'cau_hinh_total_count'  => 0,
        'r73_valid_count'       => 0,
        'r73_cancelled_count'   => 0,
        'r73_locked_rate_pct'   => null,
        'r73_expected_sum'      => 0.0,
        'r73_recognized_sum'    => 0.0,
        'other_missing_rate_cnt'=> 0,
        'policy_pol02_mode'     => 'cash_basis_net_paid',
    ];
    try {
        $cfgRow = $db->query("
            SELECT COUNT(*) AS total_cnt,
                   COALESCE(SUM(Trang_Thai = 'active'), 0) AS active_cnt
            FROM   CAU_HINH_HOA_HONG
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['cau_hinh_total_count']  = (int)($cfgRow['total_cnt'] ?? 0);
        $out['cau_hinh_active_count'] = (int)($cfgRow['active_cnt'] ?? 0);

        $r73Row = $db->query("
            SELECT
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' AND dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END), 0) AS r73_valid,
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' AND dp.Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END), 0) AS r73_cancel,
                MAX(CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' THEN hhd.Ty_Le_Hoa_Hong ELSE NULL END) AS r73_rate,
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' AND dp.Trang_Thai_Dat_Phong != 'da_huy' AND hhd.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan' THEN hhd.Tien_Hoa_Hong_Du_Kien ELSE 0 END), 0) AS r73_dk,
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' AND dp.Trang_Thai_Dat_Phong != 'da_huy' AND hhd.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan' THEN hhd.Tien_Hoa_Hong_Thuc_Nhan ELSE 0 END), 0) AS r73_tn,
                COALESCE(SUM(CASE WHEN dp.Ma_Don_Dat_Phong NOT LIKE 'R73-DEMO-%' AND hhd.Ty_Le_Hoa_Hong IS NULL THEN 1 ELSE 0 END), 0) AS other_null
            FROM HOA_HONG_DON hhd
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['r73_valid_count']        = (int)($r73Row['r73_valid'] ?? 0);
        $out['r73_cancelled_count']    = (int)($r73Row['r73_cancel'] ?? 0);
        $out['r73_locked_rate_pct']    = $r73Row['r73_rate'] !== null ? round((float)$r73Row['r73_rate'], 2) : null;
        $out['r73_expected_sum']       = round((float)($r73Row['r73_dk'] ?? 0), 2);
        $out['r73_recognized_sum']     = round((float)($r73Row['r73_tn'] ?? 0), 2);
        $out['other_missing_rate_cnt'] = (int)($r73Row['other_null'] ?? 0);
    } catch (Throwable $e) {
    }
    return $out;
}

function getCommissionStatusMeta(string $status): array
{
    return match ($status) {
        'chua_cau_hinh'    => ['label' => 'Chưa cấu hình tỷ lệ',      'bg' => '#f1f5f9', 'fg' => '#475569'],
        'chua_du_dieu_kien'=> ['label' => 'Chưa đủ ĐK (Chưa thanh toán)', 'bg' => '#fef3c7', 'fg' => '#92400e'],
        'du_kien_dat_coc'  => ['label' => 'Dự kiến (Đã cọc / Hoàn 1 phần)', 'bg' => '#dbeafe', 'fg' => '#1e40af'],
        'du_dieu_kien'     => ['label' => 'Đủ điều kiện ghi nhận',    'bg' => '#dcfce7', 'fg' => '#166534'],
        'da_huy_hoac_hoan' => ['label' => 'Đã hủy / Hoàn toàn bộ',   'bg' => '#fee2e2', 'fg' => '#991b1b'],
        default            => ['label' => $status,                     'bg' => '#f1f5f9', 'fg' => '#334155'],
    };
}

/**
 * [BC162] Cấu hình tỷ lệ hoa hồng (0 < Ty_Le <= 50%) theo khách sạn và khoảng hiệu lực [Hieu_Luc_Tu, Hieu_Luc_Den].
 * - Chặn chặt tỷ lệ <= 0% hoặc > 50% (chính sách sàn).
 * - Chặn ngày không tồn tại trên lịch thực (vd 2027-02-29) và chặn Hieu_Luc_Tu > Hieu_Luc_Den.
 * - Chặn chồng lấn khoảng ngày giữa các cấu hình active cùng khách sạn (hoặc cùng đối tác khi bật check_partner_overlap).
 * - Ghi lịch sử đầy đủ vào LICH_SU_HOA_HONG và chỉ đồng bộ đơn mới chưa chốt tỷ lệ nằm trong khoảng hiệu lực.
 * Chỉ operator hoặc admin được phép thực hiện.
 */
function saveCommissionRate(PDO $db, int $actorId, string $actorRole, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền cấu hình tỷ lệ hoa hồng.'];
    }

    $hotelId = (int)($input['ma_khach_san'] ?? 0);
    $rawRate = trim((string)($input['ty_le_phan_tram'] ?? ''));
    $effDate = trim((string)($input['ngay_hieu_luc'] ?? ($input['hieu_luc_tu'] ?? '')));
    $endDate = trim((string)($input['hieu_luc_den'] ?? ($input['ngay_het_hieu_luc'] ?? '')));
    $status  = trim((string)($input['trang_thai'] ?? 'active'));
    $ghiChu  = trim((string)($input['ghi_chu'] ?? ''));
    $checkPartnerOverlap = !empty($input['check_partner_overlap']);

    if ($hotelId <= 0) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_hotel', 'message' => 'Vui lòng chọn khách sạn hợp lệ.'];
    }
    if (
        $rawRate === ''
        || !is_numeric($rawRate)
        || (float)$rawRate < COMMISSION_RATE_MIN_PCT
        || (float)$rawRate > COMMISSION_RATE_MAX_PCT
    ) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_commission_rate',
            'message'     => 'Tỷ lệ hoa hồng phải lớn hơn 0% và không vượt quá 50% theo quy định chính sách sàn.',
        ];
    }
    if ($effDate === '' || parseStrictCommissionIsoDate($effDate) === null) {
        return [
            'success'     => false,
            'http_status' => 400,
            'reason'      => 'invalid_effective_start_date',
            'message'     => 'Ngày hiệu lực bắt đầu không hợp lệ hoặc không tồn tại trên lịch thực (YYYY-MM-DD).',
        ];
    }
    $effEndClean = null;
    if ($endDate !== '') {
        if (parseStrictCommissionIsoDate($endDate) === null) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_effective_end_date',
                'message'     => 'Ngày hết hiệu lực không hợp lệ hoặc không tồn tại trên lịch thực (YYYY-MM-DD).',
            ];
        }
        if ($effDate > $endDate) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'invalid_effective_date_range',
                'message'     => 'Khoảng hiệu lực hoa hồng không hợp lệ: Hiệu lực từ ngày phải nhỏ hơn hoặc bằng Hiệu lực đến ngày.',
            ];
        }
        $effEndClean = $endDate;
    }
    if (!in_array($status, ['active', 'inactive'], true)) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_status', 'message' => 'Trạng thái cấu hình không hợp lệ.'];
    }

    $rate = round((float)$rawRate, 2);

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $stKs = $db->prepare('SELECT Ma_Khach_San, Ma_Doi_Tac FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1 FOR UPDATE');
        $stKs->execute([':hid' => $hotelId]);
        $ksRow = $stKs->fetch(PDO::FETCH_ASSOC);
        if (!$ksRow) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'reason' => 'hotel_not_found', 'message' => 'Không tìm thấy khách sạn.'];
        }
        $partnerId = !empty($ksRow['Ma_Doi_Tac']) ? (int)$ksRow['Ma_Doi_Tac'] : null;

        // Kiểm tra trùng / chồng lấn khoảng hiệu lực giữa các cấu hình active cùng khách sạn
        if ($status === 'active') {
            $stAct = $db->prepare("
                SELECT Ma_Cau_Hinh, Ma_Khach_San, Ty_Le_Phan_Tram, Ngay_Hieu_Luc, Ghi_Chu
                FROM   CAU_HINH_HOA_HONG
                WHERE  Ma_Khach_San = :hid
                  AND  Trang_Thai = 'active'
                ORDER  BY Ngay_Hieu_Luc ASC
                FOR UPDATE
            ");
            $stAct->execute([':hid' => $hotelId]);
            foreach ($stAct->fetchAll(PDO::FETCH_ASSOC) as $ex) {
                $exStart = (string)$ex['Ngay_Hieu_Luc'];
                $exEnd   = extractCommissionEffectiveEndDate($ex);
                if (commissionDateRangesOverlap($effDate, $effEndClean, $exStart, $exEnd)) {
                    if ($startedTx) $db->rollBack();
                    $exStartVn  = date('d/m/Y', strtotime($exStart));
                    $exEndVn    = $exEnd !== null ? date('d/m/Y', strtotime($exEnd)) : 'không giới hạn';
                    $exRangeTxt = $exStartVn . ' → ' . $exEndVn;
                    return [
                        'success'     => false,
                        'http_status' => 409,
                        'reason'      => 'overlapping_commission_period',
                        'conflict_id' => (int)$ex['Ma_Cau_Hinh'],
                        'message'     => "Khoảng hiệu lực trùng hoặc chồng lấn với cấu hình đang áp dụng #{$ex['Ma_Cau_Hinh']} ({$ex['Ty_Le_Phan_Tram']}%, {$exRangeTxt}) của khách sạn #{$hotelId}. Vui lòng ngưng áp dụng cấu hình cũ hoặc chọn kỳ kế tiếp không chồng lấn.",
                    ];
                }
            }

            if ($checkPartnerOverlap && $partnerId !== null) {
                $stPartnerAct = $db->prepare("
                    SELECT c.Ma_Cau_Hinh, c.Ma_Khach_San, c.Ty_Le_Phan_Tram, c.Ngay_Hieu_Luc, c.Ghi_Chu
                    FROM   CAU_HINH_HOA_HONG c
                    JOIN   KHACHSAN k ON k.Ma_Khach_San = c.Ma_Khach_San
                    WHERE  k.Ma_Doi_Tac = :pid
                      AND  c.Ma_Khach_San <> :hid
                      AND  c.Trang_Thai = 'active'
                    FOR UPDATE
                ");
                $stPartnerAct->execute([':pid' => $partnerId, ':hid' => $hotelId]);
                foreach ($stPartnerAct->fetchAll(PDO::FETCH_ASSOC) as $pex) {
                    $pStart = (string)$pex['Ngay_Hieu_Luc'];
                    $pEnd   = extractCommissionEffectiveEndDate($pex);
                    if (commissionDateRangesOverlap($effDate, $effEndClean, $pStart, $pEnd)) {
                        if ($startedTx) $db->rollBack();
                        return [
                            'success'     => false,
                            'http_status' => 409,
                            'reason'      => 'overlapping_partner_commission_period',
                            'conflict_id' => (int)$pex['Ma_Cau_Hinh'],
                            'message'     => "Khoảng hiệu lực chồng lấn với cấu hình hoa hồng đang áp dụng của cùng đối tác #{$partnerId} (cấu hình #{$pex['Ma_Cau_Hinh']}, KS #{$pex['Ma_Khach_San']}).",
                        ];
                    }
                }
            }
        }

        $stOld = $db->prepare('SELECT Ma_Cau_Hinh, Ty_Le_Phan_Tram, Trang_Thai FROM CAU_HINH_HOA_HONG WHERE Ma_Khach_San = :hid AND Ngay_Hieu_Luc = :ngay LIMIT 1 FOR UPDATE');
        $stOld->execute([':hid' => $hotelId, ':ngay' => $effDate]);
        $sameDateRow = $stOld->fetch(PDO::FETCH_ASSOC);
        $oldRateVal  = null;
        if ($sameDateRow) {
            $oldRateVal = (float)$sameDateRow['Ty_Le_Phan_Tram'];
        } else {
            $stPrev = $db->prepare("SELECT Ty_Le_Phan_Tram FROM CAU_HINH_HOA_HONG WHERE Ma_Khach_San = :hid AND Trang_Thai = 'active' ORDER BY Ngay_Hieu_Luc DESC LIMIT 1");
            $stPrev->execute([':hid' => $hotelId]);
            $prevCol = $stPrev->fetchColumn();
            if ($prevCol !== false && $prevCol !== null) {
                $oldRateVal = (float)$prevCol;
            }
        }

        $packedNote = buildCommissionNoteWithEndDate($ghiChu, $effEndClean);

        $up = $db->prepare("
            INSERT INTO CAU_HINH_HOA_HONG (Ma_Khach_San, Ty_Le_Phan_Tram, Ngay_Hieu_Luc, Trang_Thai, Ma_Nguoi_Tao, Ghi_Chu, Ngay_Tao)
            VALUES (:hid, :rate, :ngay, :st, :uid, :note, NOW())
            ON DUPLICATE KEY UPDATE
                Ty_Le_Phan_Tram = VALUES(Ty_Le_Phan_Tram),
                Trang_Thai = VALUES(Trang_Thai),
                Ma_Nguoi_Tao = VALUES(Ma_Nguoi_Tao),
                Ghi_Chu = VALUES(Ghi_Chu)
        ");
        $up->execute([
            ':hid'  => $hotelId,
            ':rate' => $rate,
            ':ngay' => $effDate,
            ':st'   => $status,
            ':uid'  => $actorId,
            ':note' => $packedNote,
        ]);

        $histHumanNote = stripCommissionMetadataFromNote($ghiChu);
        $histDetail    = ($histHumanNote !== '' ? $histHumanNote : ($status === 'inactive' ? 'Ngưng áp dụng tỷ lệ hoa hồng' : 'Cập nhật tỷ lệ hoa hồng'));
        if ($effEndClean !== null) {
            $histDetail .= " (Hiệu lực {$effDate} → {$effEndClean})";
        }
        $insHist = $db->prepare("
            INSERT INTO LICH_SU_HOA_HONG (Ma_Khach_San, Ty_Le_Cu, Ty_Le_Moi, Ngay_Hieu_Luc, Ma_Nguoi_Thuc_Hien, Ghi_Chu, Ngay_Thay_Doi)
            VALUES (:hid, :old_r, :new_r, :ngay, :uid, :note, NOW())
        ");
        $insHist->execute([
            ':hid'   => $hotelId,
            ':old_r' => $oldRateVal,
            ':new_r' => $rate,
            ':ngay'  => $effDate,
            ':uid'   => $actorId,
            ':note'  => mb_substr($histDetail, 0, 255, 'UTF-8'),
        ]);

        // Đồng bộ ngay các đơn hợp lệ (không hủy) thuộc khách sạn này chưa có tỷ lệ snapshot và nằm trong khoảng hiệu lực (không ghi đè đơn đã chốt tỷ lệ)
        $syncedCount = 0;
        if ($status === 'active') {
            $endCondSql = $effEndClean !== null ? ' AND DATE(dp.Ngay_Tao) <= :eff_end' : '';
            $stUnsynced = $db->prepare("
                SELECT dp.Ma_Dat_Phong
                FROM   DATPHONG dp
                LEFT JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
                WHERE  dp.Ma_Khach_San = :hid
                  AND  dp.Trang_Thai_Dat_Phong != 'da_huy'
                  AND  DATE(dp.Ngay_Tao) >= :eff
                  {$endCondSql}
                  AND  (hhd.Ma_Dat_Phong IS NULL OR hhd.Ty_Le_Hoa_Hong IS NULL)
                ORDER  BY dp.Ma_Dat_Phong ASC
            ");
            $syncParams = [':hid' => $hotelId, ':eff' => $effDate];
            if ($effEndClean !== null) {
                $syncParams[':eff_end'] = $effEndClean;
            }
            $stUnsynced->execute($syncParams);
            foreach ($stUnsynced->fetchAll(PDO::FETCH_COLUMN) as $uBid) {
                syncBookingCommissionSnapshot($db, (int)$uBid);
                $syncedCount++;
            }
        }

        if ($startedTx) {
            $db->commit();
        }
        $effStartVn = date('d/m/Y', strtotime($effDate));
        $effEndVn   = $effEndClean !== null ? date('d/m/Y', strtotime($effEndClean)) : null;
        $rangeLabel = $effEndVn !== null ? "từ {$effStartVn} đến {$effEndVn}" : "từ {$effStartVn}";
        $syncNote   = $syncedCount > 0 ? " (đã đồng bộ {$syncedCount} đơn chưa có tỷ lệ trong kỳ)." : '.';
        return [
            'success'      => true,
            'http_status'  => 200,
            'synced_count' => $syncedCount,
            'hieu_luc_tu'  => $effDate,
            'hieu_luc_den' => $effEndClean,
            'message'      => "Đã lưu tỷ lệ hoa hồng {$rate}% cho khách sạn #{$hotelId} (hiệu lực {$rangeLabel}){$syncNote}",
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi lưu cấu hình hoa hồng.'];
    }
}

/**
 * [BC162] Ngưng áp dụng một cấu hình tỷ lệ hoa hồng đang active (giải phóng khoảng hiệu lực để lập kỳ mới, ghi audit log).
 */
function deactivateCommissionRate(PDO $db, int $actorId, string $actorRole, int $configId, string $reason = ''): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['operator', 'admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền ngưng áp dụng cấu hình hoa hồng.'];
    }
    if ($configId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã cấu hình hoa hồng không hợp lệ.'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM CAU_HINH_HOA_HONG WHERE Ma_Cau_Hinh = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $configId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy cấu hình hoa hồng.'];
        }
        if ((string)$row['Trang_Thai'] === 'inactive') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Cấu hình hoa hồng này đã ở trạng thái Ngưng áp dụng trước đó.'];
        }

        $db->prepare("UPDATE CAU_HINH_HOA_HONG SET Trang_Thai = 'inactive' WHERE Ma_Cau_Hinh = :id")
           ->execute([':id' => $configId]);

        $noteTxt = 'Ngưng áp dụng cấu hình #' . $configId . ($reason !== '' ? (': ' . $reason) : '');
        $db->prepare("
            INSERT INTO LICH_SU_HOA_HONG (Ma_Khach_San, Ty_Le_Cu, Ty_Le_Moi, Ngay_Hieu_Luc, Ma_Nguoi_Thuc_Hien, Ghi_Chu, Ngay_Thay_Doi)
            VALUES (:hid, :old_r, :new_r, :ngay, :uid, :note, NOW())
        ")->execute([
            ':hid'   => (int)$row['Ma_Khach_San'],
            ':old_r' => (float)$row['Ty_Le_Phan_Tram'],
            ':new_r' => (float)$row['Ty_Le_Phan_Tram'],
            ':ngay'  => (string)$row['Ngay_Hieu_Luc'],
            ':uid'   => $actorId,
            ':note'  => mb_substr($noteTxt, 0, 255, 'UTF-8'),
        ]);

        if ($startedTx) $db->commit();
        return ['success' => true, 'http_status' => 200, 'message' => "Đã ngưng áp dụng cấu hình hoa hồng #{$configId} (KS #{$row['Ma_Khach_San']})."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi ngưng áp dụng cấu hình hoa hồng.'];
    }
}

/**
 * Tìm tỷ lệ hoa hồng hiệu lực cho một khách sạn tại ngày đặt phòng (tôn trọng cả Ngay_Hieu_Luc và Hieu_Luc_Den).
 */
function findEffectiveCommissionRate(PDO $db, int $hotelId, string $bookingDate): ?float
{
    $bkDay = substr(trim($bookingDate), 0, 10);
    if (parseStrictCommissionIsoDate($bkDay) === null) {
        return null;
    }
    $st = $db->prepare("
        SELECT Ty_Le_Phan_Tram, Ngay_Hieu_Luc, Ghi_Chu
        FROM   CAU_HINH_HOA_HONG
        WHERE  Ma_Khach_San = :hid
          AND  Trang_Thai   = 'active'
          AND  Ngay_Hieu_Luc <= :dt
        ORDER  BY Ngay_Hieu_Luc DESC, Ma_Cau_Hinh DESC
    ");
    $st->execute([':hid' => $hotelId, ':dt' => $bkDay]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $endDate = extractCommissionEffectiveEndDate($row);
        if ($endDate !== null && $bkDay > $endDate) {
            continue;
        }
        return round((float)$row['Ty_Le_Phan_Tram'], 2);
    }
    return null;
}

/**
 * Đồng bộ snapshot HOA_HONG_DON cho 1 đơn đặt phòng (idempotent qua UNIQUE uk_hhd_dp).
 * Bảo toàn Ty_Le_Hoa_Hong đã chốt trước đó nếu có; phản ánh thay đổi giá trị đơn, hủy, hoàn tiền.
 */
function syncBookingCommissionSnapshot(PDO $db, int $bookingId): ?array
{
    $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
    $st->execute([':id' => $bookingId]);
    $dp = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dp) {
        return null;
    }

    $hotelId = (int)$dp['Ma_Khach_San'];

    $stExist = $db->prepare('SELECT Ty_Le_Hoa_Hong FROM HOA_HONG_DON WHERE Ma_Dat_Phong = :id LIMIT 1');
    $stExist->execute([':id' => $bookingId]);
    $existingRate = $stExist->fetchColumn();

    if ($existingRate !== false && $existingRate !== null) {
        $rate = round((float)$existingRate, 2);
    } else {
        $rate = findEffectiveCommissionRate($db, $hotelId, (string)$dp['Ngay_Tao']);
    }

    $stSvc = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :id');
    $stSvc->execute([':id' => $bookingId]);
    $tienDichVu = (float)$stSvc->fetchColumn();

    $coSoTinh = round(max(0.0, (float)$dp['Tam_Tinh'] + $tienDichVu - (float)($dp['So_Tien_Giam'] ?? 0)), 2);

    $confirmedPaid = getConfirmedPaidAmount($db, $bookingId);
    $refundSummary = getRefundObligationSummary($db, $bookingId);
    $refundedAmt   = $refundSummary['total_refunded'];
    $giamNghiaVu   = $refundSummary['giam_nghia_vu'];
    $netPaid       = round(max(0.0, $confirmedPaid - $refundedAmt), 2);
    $tongTien      = round((float)$dp['Tong_Tien'], 2);
    $effectiveCoSo = round(max(0.0, $coSoTinh - $giamNghiaVu), 2);
    $effectiveTong = round(max(0.0, $tongTien - $giamNghiaVu), 2);

    $bookingStatus      = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
    $paymentStatus      = (string)($dp['Trang_Thai_Thanh_Toan'] ?? '');
    $isCancelledBooking = ($bookingStatus === 'da_huy');
    $isFullyRefunded    = ($paymentStatus === 'hoan_tien' && $netPaid <= 0.01);
    // [BC161 / BUG-FIN-02] Đơn đã hủy (da_huy) — kể cả trường hợp tạm giữ tiền đã thu chờ hoàn trả bắt buộc
    // (vd: IPN muộn hết phòng [NGOAI_LE_THANH_TOAN_MUON] hoặc hủy sau thanh toán chưa kịp chi hoàn) —
    // tuyệt đối KHÔNG được đánh dấu du_dieu_kien hay ghi nhận hoa hồng/quyết toán đối tác.
    // Khoản tiền thu ròng trên đơn hủy được tách riêng là nghĩa vụ hoàn trả (refund_obligation),
    // trong khi hoa hồng dự kiến & thực nhận = 0 và trạng thái = da_huy_hoac_hoan để đồng nhất
    // 100% giữa Dashboard, Báo cáo Khách sạn (bao-cao.php) và Đối soát/Quyết toán Hoa hồng.
    $refundObligation   = $isCancelledBooking ? $netPaid : 0.0;

    if ($isCancelledBooking || $isFullyRefunded) {
        $status   = 'da_huy_hoac_hoan';
        $duKien   = 0.0;
        $thucNhan = 0.0;
    } elseif ($rate === null) {
        $duKien   = 0.0;
        $thucNhan = 0.0;
        $status   = 'chua_cau_hinh';
    } else {
        $duKien = round($effectiveCoSo * ($rate / 100.0), 2);

        if ($netPaid <= 0.0 && $effectiveTong > 0.0) {
            $status   = 'chua_du_dieu_kien';
            $thucNhan = 0.0;
        } elseif ($effectiveTong > 0.0 && ($netPaid + 0.01) < $effectiveTong) {
            $status   = 'du_kien_dat_coc';
            $ratio    = min(1.0, $netPaid / $effectiveTong);
            $thucNhan = round($duKien * $ratio, 2);
        } else {
            $status   = 'du_dieu_kien';
            $thucNhan = $duKien;
        }
    }

    $up = $db->prepare("
        INSERT INTO HOA_HONG_DON (
            Ma_Dat_Phong, Ma_Khach_San, Ty_Le_Hoa_Hong, Co_So_Tinh,
            Tien_Hoa_Hong_Du_Kien, Tien_Hoa_Hong_Thuc_Nhan, Trang_Thai_Ghi_Nhan, Ngay_Cap_Nhat
        ) VALUES (
            :dp_id, :hid, :rate, :coso, :dk, :tn, :st, NOW()
        )
        ON DUPLICATE KEY UPDATE
            Ty_Le_Hoa_Hong          = COALESCE(HOA_HONG_DON.Ty_Le_Hoa_Hong, VALUES(Ty_Le_Hoa_Hong)),
            Co_So_Tinh              = VALUES(Co_So_Tinh),
            Tien_Hoa_Hong_Du_Kien   = VALUES(Tien_Hoa_Hong_Du_Kien),
            Tien_Hoa_Hong_Thuc_Nhan = VALUES(Tien_Hoa_Hong_Thuc_Nhan),
            Trang_Thai_Ghi_Nhan     = VALUES(Trang_Thai_Ghi_Nhan),
            Ngay_Cap_Nhat           = NOW()
    ");
    $up->execute([
        ':dp_id' => $bookingId,
        ':hid'   => $hotelId,
        ':rate'  => $rate,
        ':coso'  => $coSoTinh,
        ':dk'    => $duKien,
        ':tn'    => $thucNhan,
        ':st'    => $status,
    ]);

    return [
        'booking_id'                => $bookingId,
        'booking_status'            => $bookingStatus,
        'rate'                      => $rate,
        'co_so'                     => $coSoTinh,
        'du_kien'                   => $duKien,
        'thuc_nhan'                 => $thucNhan,
        'status'                    => $status,
        'net_paid'                  => $netPaid,
        'refund_obligation'         => $refundObligation,
        'is_cancelled_holding_cash' => ($isCancelledBooking && $netPaid > 0.01),
    ];
}

function getCommissionReportData(PDO $db, array $allowedHotelIds, array $filters = []): array
{
    $emptySummary = [
        'du_kien'                  => 0.0,
        'thuc_nhan'                => 0.0,
        'count'                    => 0,
        'valid_count'              => 0,
        'cancelled_count'          => 0,
        'co_so_tinh_valid'         => 0.0,
        'co_so_tinh_cancelled'     => 0.0,
        'co_so_tinh_total'         => 0.0,
        'missing_rate_valid_count' => 0,
        'missing_rate_total_count' => 0,
        'configured_hotels_count'  => 0,
        'total_scope_hotels_count' => 0,
        'scope_paid_amt'             => 0.0,
        'scope_valid_paid_amt'       => 0.0,
        'scope_refunded_amt'         => 0.0,
        'cancelled_unrefunded_count' => 0,
        'cancelled_unrefunded_cash'  => 0.0,
    ];
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $allowedHotelIds), static fn($v) => $v > 0)));
    if (empty($cleanIds)) {
        return ['rows' => [], 'summary' => $emptySummary];
    }

    $filterHotel = (int)($filters['hotel_id'] ?? 0);
    $scopeIds    = ($filterHotel > 0 && in_array($filterHotel, $cleanIds, true)) ? [$filterHotel] : $cleanIds;
    $inPh        = implode(',', $scopeIds);

    // [BC158] Chỉ khởi tạo snapshot cho các đơn CHƯA có dòng HOA_HONG_DON (tránh ghi đè DB trên mọi request GET chỉ đọc)
    $stMissing = $db->query("
        SELECT dp.Ma_Dat_Phong
        FROM   DATPHONG dp
        LEFT JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE  dp.Ma_Khach_San IN ({$inPh})
          AND  hhd.Ma_Dat_Phong IS NULL
        ORDER  BY dp.Ma_Dat_Phong DESC
        LIMIT  50
    ");
    foreach ($stMissing->fetchAll(PDO::FETCH_COLUMN) as $bid) {
        syncBookingCommissionSnapshot($db, (int)$bid);
    }

    $dataScope = isset($filters['scope']) && trim((string)$filters['scope']) !== ''
        ? boNormalizeDataScope((string)$filters['scope'], 'operational')
        : 'all';
    $dpScopeSql = boBuildBookingScopeWhere('dp', 'k', $dataScope);
    $ttScopeSql = boBuildPaymentScopeWhere('tt', 'dp', 'k', $dataScope);
    $tpScopeSql = boBuildPaymentScopeWhere('tp', 'dp', 'k', $dataScope);
    $htScopeSql = boBuildRefundScopeWhere('ht', 'dp', 'k', $dataScope);
    $htrScopeSql = boBuildRefundScopeWhere('htr', 'dp', 'k', $dataScope);

    $where  = ["hhd.Ma_Khach_San IN ({$inPh})", $dpScopeSql];
    $params = [];

    $fromDate = trim((string)($filters['from_date'] ?? ''));
    if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $where[]       = 'DATE(dp.Ngay_Tao) >= :fd';
        $params[':fd'] = $fromDate;
    }
    $toDate = trim((string)($filters['to_date'] ?? ''));
    if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $where[]       = 'DATE(dp.Ngay_Tao) <= :td';
        $params[':td'] = $toDate;
    }
    $status = trim((string)($filters['status'] ?? ''));
    if (in_array($status, ['chua_cau_hinh', 'chua_du_dieu_kien', 'du_kien_dat_coc', 'du_dieu_kien', 'da_huy_hoac_hoan'], true)) {
        $where[]       = 'hhd.Trang_Thai_Ghi_Nhan = :st';
        $params[':st'] = $status;
    }
    $whereSql = implode(' AND ', $where);

    // [BC158 / BC163] Tính tổng KPI đầy đủ từ SQL (KHÔNG bị cắt bởi LIMIT 100), tách rõ đơn hợp lệ vs đơn đã hủy theo 6 phạm vi chuẩn
    $stSum = $db->prepare("
        SELECT
            COUNT(*) AS total_cnt,
            SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS valid_cnt,
            SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END) AS cancel_cnt,
            COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN hhd.Co_So_Tinh ELSE 0 END), 0) AS coso_valid,
            COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN hhd.Co_So_Tinh ELSE 0 END), 0) AS coso_cancel,
            COALESCE(SUM(hhd.Co_So_Tinh), 0) AS coso_total,
            COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' AND hhd.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan' THEN hhd.Tien_Hoa_Hong_Du_Kien ELSE 0 END), 0) AS sum_dk,
            COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' AND hhd.Trang_Thai_Ghi_Nhan != 'da_huy_hoac_hoan' THEN hhd.Tien_Hoa_Hong_Thuc_Nhan ELSE 0 END), 0) AS sum_tn,
            SUM(CASE WHEN hhd.Ty_Le_Hoa_Hong IS NULL AND dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS miss_valid_cnt,
            SUM(CASE WHEN hhd.Ty_Le_Hoa_Hong IS NULL THEN 1 ELSE 0 END) AS miss_total_cnt
        FROM HOA_HONG_DON hhd
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE {$whereSql}
    ");
    $stSum->execute($params);
    $sumRow = $stSum->fetch(PDO::FETCH_ASSOC) ?: [];

    // Tính Tiền thực thu & Tiền đã hoàn ĐỒNG BỘ đúng bộ lọc ngày / khách sạn / trạng thái / phạm vi 6-scope,
    // tách rõ tiền thu trên đơn hợp lệ vs nghĩa vụ hoàn trả đang treo trên đơn đã hủy (BUG-FIN-02).
    $stPaid = $db->prepare("
        SELECT COALESCE(SUM(tt.So_Tien), 0) AS total_paid,
               COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN tt.So_Tien ELSE 0 END), 0) AS valid_paid
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE {$whereSql}
          AND {$ttScopeSql}
          AND tt.Trang_Thai = 'thanh_cong'
    ");
    $stPaid->execute($params);
    $paidRow           = $stPaid->fetch(PDO::FETCH_ASSOC) ?: [];
    $scopePaidAmt      = round((float)($paidRow['total_paid'] ?? 0), 2);
    $scopeValidPaidAmt = round((float)($paidRow['valid_paid'] ?? 0), 2);

    $stCancelHeld = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN t.held_cash > 0.01 THEN 1 ELSE 0 END), 0) AS cnt,
            COALESCE(SUM(CASE WHEN t.held_cash > 0.01 THEN t.held_cash ELSE 0 END), 0) AS total_held
        FROM (
            SELECT dp.Ma_Dat_Phong,
                   GREATEST(0,
                       COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong' AND {$tpScopeSql}), 0)
                       - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien' AND {$htrScopeSql}), 0)
                   ) AS held_cash
            FROM HOA_HONG_DON hhd
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE {$whereSql}
              AND dp.Trang_Thai_Dat_Phong = 'da_huy'
        ) t
    ");
    $stCancelHeld->execute($params);
    $cancelHeldRow          = $stCancelHeld->fetch(PDO::FETCH_ASSOC) ?: [];
    $cancelledUnrefundedCnt = (int)($cancelHeldRow['cnt'] ?? 0);
    $cancelledUnrefundedAmt = round((float)($cancelHeldRow['total_held'] ?? 0), 2);

    $stRef = $db->prepare("
        SELECT COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0)
        FROM HOANTIEN ht
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE {$whereSql}
          AND {$htScopeSql}
          AND ht.Trang_Thai = 'da_hoan_tien'
    ");
    $stRef->execute($params);
    $scopeRefAmt = round((float)$stRef->fetchColumn(), 2);

    // Đếm khách sạn trong phạm vi hiển thị (nếu lọc theo scope, thu hẹp về khách sạn thuộc scope tương ứng)
    $scopeHotelCountIds = $scopeIds;
    if ($filterHotel <= 0 && $dataScope !== 'all') {
        try {
            $ksScopeWhere = boBuildHotelScopeWhere('k', $dataScope);
            $stScH = $db->query("SELECT k.Ma_Khach_San FROM KHACHSAN k WHERE k.Ma_Khach_San IN ({$inPh}) AND {$ksScopeWhere}");
            $scopeHotelCountIds = array_map('intval', $stScH->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            $scopeHotelCountIds = $scopeIds;
        }
    }
    $cfgHotelsCnt = countActiveEffectiveCommissionHotels($db, $scopeHotelCountIds);

    $limit = max(1, min(500, (int)($filters['limit'] ?? 100)));
    $stmt = $db->prepare("
        SELECT hhd.*, dp.Ma_Don_Dat_Phong, dp.Tong_Tien, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
               dp.Ngay_Tao, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
               dp.Moi_Truong_Du_Lieu, dp.Nguon_Du_Lieu_Giao_Dich, dp.Trang_Thai_Xac_Minh_Du_Lieu,
               k.Ten_Khach_San, COALESCE(k.An_Danh_Muc_Chinh, 0) AS Hotel_An_Danh_Muc_Chinh, k.Trang_Thai AS Hotel_Trang_Thai
        FROM   HOA_HONG_DON hhd
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
        JOIN   KHACHSAN k  ON k.Ma_Khach_San  = hhd.Ma_Khach_San
        WHERE  {$whereSql}
        ORDER  BY hhd.Ma_Dat_Phong DESC
        LIMIT  {$limit}
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'scope'   => $dataScope,
        'rows'    => $rows,
        'summary' => [
            'scope'                      => $dataScope,
            'du_kien'                    => round((float)($sumRow['sum_dk'] ?? 0), 2),
            'thuc_nhan'                  => round((float)($sumRow['sum_tn'] ?? 0), 2),
            'count'                      => (int)($sumRow['total_cnt'] ?? 0),
            'valid_count'                => (int)($sumRow['valid_cnt'] ?? 0),
            'cancelled_count'            => (int)($sumRow['cancel_cnt'] ?? 0),
            'co_so_tinh_valid'           => round((float)($sumRow['coso_valid'] ?? 0), 2),
            'co_so_tinh_cancelled'       => round((float)($sumRow['coso_cancel'] ?? 0), 2),
            'co_so_tinh_total'           => round((float)($sumRow['coso_total'] ?? 0), 2),
            'missing_rate_valid_count'   => (int)($sumRow['miss_valid_cnt'] ?? 0),
            'missing_rate_total_count'   => (int)($sumRow['miss_total_cnt'] ?? 0),
            'configured_hotels_count'    => $cfgHotelsCnt,
            'total_scope_hotels_count'   => count($scopeHotelCountIds),
            'scope_paid_amt'             => $scopePaidAmt,
            'scope_valid_paid_amt'       => $scopeValidPaidAmt,
            'scope_refunded_amt'         => $scopeRefAmt,
            'cancelled_unrefunded_count' => $cancelledUnrefundedCnt,
            'cancelled_unrefunded_cash'  => $cancelledUnrefundedAmt,
        ],
    ];
}

function getSettlementStatusMeta(string $status): array
{
    return match ($status) {
        'nhap'             => ['label' => 'Bản nháp',              'bg' => '#f1f5f9', 'fg' => '#475569'],
        'cho_xac_nhan_chi' => ['label' => 'Chờ xác nhận chi trả',  'bg' => '#fef3c7', 'fg' => '#92400e'],
        'da_quyet_toan'    => ['label' => 'Đã quyết toán / Đã chi', 'bg' => '#dcfce7', 'fg' => '#166534'],
        'da_huy'           => ['label' => 'Đã hủy kỳ đối soát',    'bg' => '#fee2e2', 'fg' => '#991b1b'],
        default            => ['label' => $status,                  'bg' => '#f1f5f9', 'fg' => '#334155'],
    };
}

/**
 * Tạo kỳ đối soát & quyết toán hoa hồng cho 1 khách sạn trong khoảng [tu_ngay, den_ngay].
 * Chỉ admin / super_admin được phép tạo. Chống trùng kỳ và chống quyết toán trùng đơn.
 */
function createCommissionSettlementPeriod(PDO $db, int $actorId, string $actorRole, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên (Admin) mới có quyền tạo kỳ quyết toán hoa hồng.'];
    }

    $hotelId = (int)($input['ma_khach_san'] ?? 0);
    $tuNgay  = trim((string)($input['tu_ngay'] ?? ''));
    $denNgay = trim((string)($input['den_ngay'] ?? ''));
    $ghiChu  = trim((string)($input['ghi_chu'] ?? ''));

    if ($hotelId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn khách sạn cần đối soát.'];
    }
    if (parseStrictCommissionIsoDate($tuNgay) === null || parseStrictCommissionIsoDate($denNgay) === null || $tuNgay > $denNgay) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_settlement_date_range', 'message' => 'Khoảng ngày đối soát không hợp lệ (Từ ngày <= Đến ngày và đúng lịch YYYY-MM-DD).'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $stKs = $db->prepare('SELECT Ma_Khach_San, Ten_Khach_San FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1 FOR UPDATE');
        $stKs->execute([':hid' => $hotelId]);
        $ksRow = $stKs->fetch(PDO::FETCH_ASSOC);
        if (!$ksRow) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy khách sạn.'];
        }

        // Chống tạo kỳ trùng hoặc chồng lấn ngày cho cùng khách sạn
        $stOverlap = $db->prepare("
            SELECT Ma_Ky_Quyet_Toan
            FROM   KY_QUYET_TOAN_HOA_HONG
            WHERE  Ma_Khach_San = :hid
              AND  Trang_Thai IN ('nhap', 'cho_xac_nhan_chi', 'da_quyet_toan')
              AND  Tu_Ngay <= :den
              AND  Den_Ngay >= :tu
            LIMIT  1 FOR UPDATE
        ");
        $stOverlap->execute([':hid' => $hotelId, ':tu' => $tuNgay, ':den' => $denNgay]);
        if ($stOverlap->fetchColumn()) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'overlapping_settlement_period', 'message' => 'Đã tồn tại kỳ quyết toán hiệu lực trùng hoặc chồng lấn khoảng ngày này cho khách sạn.'];
        }

        // Khóa và đồng bộ các đơn hợp lệ (không gồm đơn đã hủy) thuộc khách sạn trong kỳ
        $stDp = $db->prepare("
            SELECT Ma_Dat_Phong
            FROM   DATPHONG
            WHERE  Ma_Khach_San = :hid
              AND  Trang_Thai_Dat_Phong != 'da_huy'
              AND  DATE(Ngay_Tao) BETWEEN :tu AND :den
            ORDER  BY Ma_Dat_Phong ASC
            FOR UPDATE
        ");
        $stDp->execute([':hid' => $hotelId, ':tu' => $tuNgay, ':den' => $denNgay]);
        $bookingIds = $stDp->fetchAll(PDO::FETCH_COLUMN);

        $eligibleItems = [];
        $sumThu  = 0.0;
        $sumHoan = 0.0;
        $sumCoSo = 0.0;
        $sumHH   = 0.0;

        $stLockedCheck = $db->prepare("SELECT Ma_Chi_Tiet FROM CHI_TIET_QUYET_TOAN_HOA_HONG WHERE Active_Booking_Lock = :bid LIMIT 1 FOR UPDATE");

        foreach ($bookingIds as $bidRaw) {
            $bid = (int)$bidRaw;
            $snap = syncBookingCommissionSnapshot($db, $bid);
            if (!$snap || ($snap['booking_status'] ?? '') === 'da_huy' || ($snap['status'] ?? '') !== 'du_dieu_kien' || $snap['rate'] === null) {
                continue;
            }
            $stLockedCheck->execute([':bid' => $bid]);
            if ($stLockedCheck->fetchColumn()) {
                continue; // Đã quyết toán ở kỳ khác
            }

            $paidAmt     = getConfirmedPaidAmount($db, $bid);
            $refSummary  = getRefundObligationSummary($db, $bid);
            $refundedAmt = (float)$refSummary['total_refunded'];
            $netRev      = round(max(0.0, $paidAmt - $refundedAmt), 2);
            $coSo        = (float)$snap['co_so'];
            $hhAmt       = (float)$snap['thuc_nhan'];

            $eligibleItems[] = [
                'ma_dat_phong' => $bid,
                'rate'         => (float)$snap['rate'],
                'thu'          => $paidAmt,
                'hoan'         => $refundedAmt,
                'net'          => $netRev,
                'co_so'        => $coSo,
                'hh'           => $hhAmt,
            ];
            $sumThu  += $paidAmt;
            $sumHoan += $refundedAmt;
            $sumCoSo += $coSo;
            $sumHH   += $hhAmt;
        }

        if (empty($eligibleItems)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 400, 'reason' => 'no_eligible_bookings', 'message' => 'Không có đơn đặt phòng đủ điều kiện chưa quyết toán trong khoảng ngày đã chọn.'];
        }

        $doanhThuThuan = round(max(0.0, $sumThu - $sumHoan), 2);
        $insKy = $db->prepare("
            INSERT INTO KY_QUYET_TOAN_HOA_HONG (
                Ma_Khach_San, Tu_Ngay, Den_Ngay, So_Don_Hop_Le,
                Tong_Thu_Hop_Le, Tong_Hoan_Thuc_Te, Doanh_Thu_Thuan,
                Co_So_Tinh_Hoa_Hong, Tong_Hoa_Hong_Phai_Quyet_Toan,
                Trang_Thai, Ghi_Chu, Ma_Nguoi_Tao
            ) VALUES (
                :hid, :tu, :den, :cnt,
                :thu, :hoan, :net,
                :coso, :hh,
                'cho_xac_nhan_chi', :note, :uid
            )
        ");
        $insKy->execute([
            ':hid'  => $hotelId,
            ':tu'   => $tuNgay,
            ':den'  => $denNgay,
            ':cnt'  => count($eligibleItems),
            ':thu'  => round($sumThu, 2),
            ':hoan' => round($sumHoan, 2),
            ':net'  => $doanhThuThuan,
            ':coso' => round($sumCoSo, 2),
            ':hh'   => round($sumHH, 2),
            ':note' => $ghiChu !== '' ? mb_substr($ghiChu, 0, 255, 'UTF-8') : null,
            ':uid'  => $actorId,
        ]);
        $kyId = (int)$db->lastInsertId();

        $insDet = $db->prepare("
            INSERT INTO CHI_TIET_QUYET_TOAN_HOA_HONG (
                Ma_Ky_Quyet_Toan, Ma_Dat_Phong, Active_Booking_Lock,
                Ty_Le_Hoa_Hong_Snapshot, Tien_Thu_Hop_Le, Tien_Hoan_Thuc_Te,
                Doanh_Thu_Thuan, Co_So_Tinh, Tien_Hoa_Hong_Quyet_Toan, Trang_Thai_Hieu_Luc
            ) VALUES (
                :ky, :dp, :lock_dp, :rate, :thu, :hoan, :net, :coso, :hh, 'hieu_luc'
            )
        ");
        foreach ($eligibleItems as $it) {
            $insDet->execute([
                ':ky'      => $kyId,
                ':dp'      => $it['ma_dat_phong'],
                ':lock_dp' => $it['ma_dat_phong'],
                ':rate'    => $it['rate'],
                ':thu'     => $it['thu'],
                ':hoan'    => $it['hoan'],
                ':net'     => $it['net'],
                ':coso'    => $it['co_so'],
                ':hh'      => $it['hh'],
            ]);
        }

        $db->prepare("
            INSERT INTO LICH_SU_QUYET_TOAN_HOA_HONG (
                Ma_Ky_Quyet_Toan, Hanh_Dong, Trang_Thai_Cu, Trang_Thai_Moi, Ma_Nguoi_Thuc_Hien, Ghi_Chu
            ) VALUES (:ky, 'tao_ky_doi_soat', NULL, 'cho_xac_nhan_chi', :uid, :note)
        ")->execute([
            ':ky'   => $kyId,
            ':uid'  => $actorId,
            ':note' => 'Tạo kỳ đối soát ' . count($eligibleItems) . ' đơn đủ điều kiện',
        ]);

        if ($startedTx) $db->commit();
        return [
            'success'      => true,
            'http_status'  => 200,
            'period_id'    => $kyId,
            'eligible_cnt' => count($eligibleItems),
            'total_hh'     => round($sumHH, 2),
            'message'      => "Đã tạo kỳ đối soát #{$kyId} gồm " . count($eligibleItems) . " đơn (hoa hồng chờ chi: " . number_format($sumHH, 0, ',', '.') . " đ).",
        ];
    } catch (PDOException $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        if ((string)$e->getCode() === '23000') {
            return ['success' => false, 'http_status' => 409, 'reason' => 'duplicate_booking_settlement', 'message' => 'Đơn đặt phòng đã nằm trong kỳ quyết toán hiệu lực khác.'];
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi tạo kỳ đối soát hoa hồng.'];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi tạo kỳ đối soát hoa hồng.'];
    }
}

/**
 * Xác nhận đã chi trả / quyết toán hoa hồng với mã chứng từ chuyển tiền bắt buộc.
 */
function confirmCommissionSettlementPayout(PDO $db, int $actorId, string $actorRole, int $periodId, string $receiptCode, string $note = ''): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên (Admin) mới có quyền xác nhận chi trả quyết toán.'];
    }
    $receiptCode = trim($receiptCode);
    if ($periodId <= 0 || $receiptCode === '' || mb_strlen($receiptCode, 'UTF-8') < 3) {
        return ['success' => false, 'http_status' => 400, 'reason' => 'missing_receipt_code', 'message' => 'Bắt buộc nhập mã chứng từ chuyển tiền hợp lệ (tối thiểu 3 ký tự) trước khi xác nhận đã quyết toán.'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM KY_QUYET_TOAN_HOA_HONG WHERE Ma_Ky_Quyet_Toan = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $periodId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy kỳ quyết toán.'];
        }
        $oldStatus = (string)$row['Trang_Thai'];
        if ($oldStatus === 'da_quyet_toan') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'already_settled', 'message' => 'Kỳ quyết toán này đã được xác nhận chi trả trước đó.'];
        }
        if ($oldStatus === 'da_huy') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'period_cancelled', 'message' => 'Không thể xác nhận chi trả cho kỳ đã bị hủy.'];
        }

        // Chống sử dụng trùng một mã chứng từ chuyển tiền cho nhiều kỳ đã quyết toán khác nhau
        $stDupReceipt = $db->prepare("
            SELECT Ma_Ky_Quyet_Toan
            FROM   KY_QUYET_TOAN_HOA_HONG
            WHERE  Trang_Thai = 'da_quyet_toan'
              AND  Ma_Chung_Tu_Chuyen_Tien = :ref
              AND  Ma_Ky_Quyet_Toan <> :id
            LIMIT  1 FOR UPDATE
        ");
        $stDupReceipt->execute([':ref' => mb_substr($receiptCode, 0, 100, 'UTF-8'), ':id' => $periodId]);
        $dupKy = $stDupReceipt->fetchColumn();
        if ($dupKy) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'duplicate_receipt_code', 'message' => "Mã chứng từ chuyển tiền {$receiptCode} đã được dùng cho kỳ quyết toán #{$dupKy}."];
        }

        $db->prepare("
            UPDATE KY_QUYET_TOAN_HOA_HONG
            SET    Trang_Thai = 'da_quyet_toan',
                   Ma_Chung_Tu_Chuyen_Tien = :ref,
                   Ngay_Xac_Nhan_Chuyen_Tien = NOW(),
                   Ma_Nguoi_Xac_Nhan = :uid,
                   Ghi_Chu = COALESCE(:note, Ghi_Chu)
            WHERE  Ma_Ky_Quyet_Toan = :id
        ")->execute([
            ':ref'  => mb_substr($receiptCode, 0, 100, 'UTF-8'),
            ':uid'  => $actorId,
            ':note' => $note !== '' ? mb_substr($note, 0, 255, 'UTF-8') : null,
            ':id'   => $periodId,
        ]);

        $db->prepare("
            INSERT INTO LICH_SU_QUYET_TOAN_HOA_HONG (
                Ma_Ky_Quyet_Toan, Hanh_Dong, Trang_Thai_Cu, Trang_Thai_Moi, Ma_Chung_Tu, Ma_Nguoi_Thuc_Hien, Ghi_Chu
            ) VALUES (:ky, 'xac_nhan_chuyen_tien', :old_st, 'da_quyet_toan', :ref, :uid, :note)
        ")->execute([
            ':ky'     => $periodId,
            ':old_st' => $oldStatus,
            ':ref'    => mb_substr($receiptCode, 0, 100, 'UTF-8'),
            ':uid'    => $actorId,
            ':note'   => $note !== '' ? mb_substr($note, 0, 255, 'UTF-8') : 'Xác nhận chuyển tiền quyết toán',
        ]);

        if ($startedTx) $db->commit();
        return ['success' => true, 'http_status' => 200, 'message' => "Đã xác nhận quyết toán kỳ #{$periodId} (chứng từ: {$receiptCode})."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi xác nhận chi trả quyết toán.'];
    }
}

/**
 * Hủy kỳ quyết toán chưa chi trả (nhap / cho_xac_nhan_chi) và giải phóng khóa đơn.
 */
function cancelCommissionSettlementPeriod(PDO $db, int $actorId, string $actorRole, int $periodId, string $reason = ''): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên (Admin) mới có quyền hủy kỳ quyết toán.'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM KY_QUYET_TOAN_HOA_HONG WHERE Ma_Ky_Quyet_Toan = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $periodId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy kỳ quyết toán.'];
        }
        $oldStatus = (string)$row['Trang_Thai'];
        if (in_array($oldStatus, ['da_quyet_toan', 'da_huy'], true)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Không thể hủy kỳ đã quyết toán hoặc đã hủy trước đó.'];
        }

        $db->prepare("UPDATE KY_QUYET_TOAN_HOA_HONG SET Trang_Thai = 'da_huy' WHERE Ma_Ky_Quyet_Toan = :id")->execute([':id' => $periodId]);
        $db->prepare("UPDATE CHI_TIET_QUYET_TOAN_HOA_HONG SET Trang_Thai_Hieu_Luc = 'da_thu_hoi', Active_Booking_Lock = NULL WHERE Ma_Ky_Quyet_Toan = :id")->execute([':id' => $periodId]);
        $db->prepare("
            INSERT INTO LICH_SU_QUYET_TOAN_HOA_HONG (
                Ma_Ky_Quyet_Toan, Hanh_Dong, Trang_Thai_Cu, Trang_Thai_Moi, Ma_Nguoi_Thuc_Hien, Ghi_Chu
            ) VALUES (:ky, 'huy_ky', :old_st, 'da_huy', :uid, :note)
        ")->execute([
            ':ky'     => $periodId,
            ':old_st' => $oldStatus,
            ':uid'    => $actorId,
            ':note'   => $reason !== '' ? mb_substr($reason, 0, 255, 'UTF-8') : 'Hủy kỳ đối soát',
        ]);

        if ($startedTx) $db->commit();
        return ['success' => true, 'http_status' => 200, 'message' => "Đã hủy kỳ đối soát #{$periodId} và giải phóng các đơn liên quan."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi hủy kỳ quyết toán.'];
    }
}

function getCommissionSettlementPeriods(PDO $db, array $allowedHotelIds, array $filters = []): array
{
    if (empty($allowedHotelIds)) {
        return ['periods' => [], 'details_by_period' => [], 'settled_total' => 0.0, 'pending_payout_total' => 0.0];
    }
    $inPh   = implode(',', array_map('intval', $allowedHotelIds));
    $where  = ["kqt.Ma_Khach_San IN ({$inPh})"];
    $params = [];
    $hid    = (int)($filters['hotel_id'] ?? 0);
    if ($hid > 0 && in_array($hid, $allowedHotelIds, true)) {
        $where[]        = 'kqt.Ma_Khach_San = :hid';
        $params[':hid'] = $hid;
    }

    $st = $db->prepare("
        SELECT kqt.*, ks.Ten_Khach_San,
               u1.Ho_Ten AS Ten_Nguoi_Tao,
               u2.Ho_Ten AS Ten_Nguoi_Xac_Nhan
        FROM   KY_QUYET_TOAN_HOA_HONG kqt
        JOIN   KHACHSAN ks ON ks.Ma_Khach_San = kqt.Ma_Khach_San
        LEFT JOIN NGUOIDUNG u1 ON u1.Ma_Nguoi_Dung = kqt.Ma_Nguoi_Tao
        LEFT JOIN NGUOIDUNG u2 ON u2.Ma_Nguoi_Dung = kqt.Ma_Nguoi_Xac_Nhan
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY kqt.Ma_Ky_Quyet_Toan DESC
        LIMIT  50
    ");
    $st->execute($params);
    $periods = $st->fetchAll(PDO::FETCH_ASSOC);

    $settledTotal = 0.0;
    $pendingTotal = 0.0;
    $periodIds    = [];
    foreach ($periods as $p) {
        $periodIds[] = (int)$p['Ma_Ky_Quyet_Toan'];
        if (($p['Trang_Thai'] ?? '') === 'da_quyet_toan') {
            $settledTotal += (float)$p['Tong_Hoa_Hong_Phai_Quyet_Toan'];
        } elseif (in_array($p['Trang_Thai'] ?? '', ['nhap', 'cho_xac_nhan_chi'], true)) {
            $pendingTotal += (float)$p['Tong_Hoa_Hong_Phai_Quyet_Toan'];
        }
    }

    $detailsByPeriod = [];
    if (!empty($periodIds)) {
        $pIn = implode(',', $periodIds);
        $stDet = $db->query("
            SELECT ct.*, dp.Ma_Don_Dat_Phong, dp.Ngay_Tao AS Ngay_Dat
            FROM   CHI_TIET_QUYET_TOAN_HOA_HONG ct
            JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ct.Ma_Dat_Phong
            WHERE  ct.Ma_Ky_Quyet_Toan IN ({$pIn})
            ORDER  BY ct.Ma_Chi_Tiet ASC
        ");
        foreach ($stDet->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $detailsByPeriod[(int)$d['Ma_Ky_Quyet_Toan']][] = $d;
        }
    }

    return [
        'periods'              => $periods,
        'details_by_period'    => $detailsByPeriod,
        'settled_total'        => round($settledTotal, 2),
        'pending_payout_total' => round($pendingTotal, 2),
    ];
}
