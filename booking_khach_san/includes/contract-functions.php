<?php
/**
 * [BC93 / BC162] Quản lý Hợp đồng Hợp tác Đối tác BookingOne (HOP_DONG_DOI_TAC):
 * Quy trình 6 bước chuẩn + Vòng đời ngày hiệu lực & gia hạn có kiểm soát:
 *   1. Khách sạn đăng ký (YEU_CAU_HOP_TAC)
 *   2. Admin kiểm tra hồ sơ pháp lý & đối chiếu tài liệu (TAI_LIEU_DOITAC)
 *   3. Admin / Vận hành soạn bản thảo hợp đồng (ban_thao — cho phép sửa trước khi gửi) -> gửi đối tác (cho_doi_tac_ky)
 *   4. Đối tác chấp thuận / ký kết điện tử (doi_tac_da_chap_thuan — cấm Admin tự ký thay)
 *   5. Admin Tổng xác minh hợp đồng & đối soát SHA-256 (da_xac_minh)
 *   6. Kích hoạt quyền kinh doanh (chỉ khi đủ tài liệu đã thẩm định, giá, tồn phòng & chính sách thanh toán)
 *
 * Gia hạn có kiểm soát:
 *   - Chỉ sinh bản thảo mới (ban_thao) từ hợp đồng đã xác minh / hết hiệu lực với kỳ hạn mới kế tiếp.
 *   - TUYỆT ĐỐI không tự động ký thay đối tác hay tự động xác minh hiệu lực.
 */

const CONTRACT_COMMISSION_MIN_PCT  = 0.01;
const CONTRACT_COMMISSION_MAX_PCT  = 50.0;
const CONTRACT_EXPIRING_WARN_DAYS  = 30;
const CONTRACT_INTERNAL_THESIS_TAG = '[BAN_THAO_NOI_BO_DO_AN]';

/**
 * [BC165] Nhận diện bản thảo hợp đồng nội bộ đồ án (chỉ phục vụ quản trị/kiểm thử nội bộ,
 * tuyệt đối không được kích hoạt thương mại hoặc giả mạo chữ ký đối tác).
 */
function isInternalThesisContractDraft(array $contractRow): bool
{
    $soHd  = strtoupper(trim((string)($contractRow['So_Hop_Dong'] ?? '')));
    $terms = (string)($contractRow['Dieu_Khoan_Bo_Sung'] ?? '');
    if (strpos($terms, CONTRACT_INTERNAL_THESIS_TAG) !== false) {
        return true;
    }
    if (str_starts_with($soHd, 'HD-NOIBO-') || str_starts_with($soHd, 'HD-THESIS-')) {
        return true;
    }
    return false;
}

/**
 * [BC165] Soạn bản thảo hợp đồng nội bộ đồ án với dữ liệu hợp lệ do Admin/Vận hành cung cấp.
 * - Luôn giữ ở trạng thái 'ban_thao' (chặn gửi ký thương mại, chặn tự ký, chặn kích hoạt thương mại).
 * - Tính SHA-256 toàn vẹn nội dung và ghi nhật ký LICH_SU_XAC_MINH_DOITAC.
 */
function createInternalThesisContractDraft(PDO $db, int $actorId, string $actorRole, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator'], true)) {
        return ['success' => false, 'http_status' => 403, 'reason' => 'forbidden', 'message' => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới được soạn bản thảo hợp đồng nội bộ.'];
    }
    if (!empty($input['send_to_partner']) || !empty($input['auto_sign']) || !empty($input['auto_verify'])) {
        return [
            'success'     => false,
            'http_status' => 409,
            'reason'      => 'internal_thesis_draft_commercial_activation_blocked',
            'message'     => 'Bản thảo hợp đồng nội bộ đồ án chỉ được lưu ở trạng thái Bản thảo (ban_thao) — tuyệt đối không được gửi ký, giả mạo chữ ký đối tác hoặc kích hoạt thương mại.',
        ];
    }

    $prepared = $input;
    $prepared['send_to_partner'] = false;
    $rawSoHd = trim((string)($prepared['so_hop_dong'] ?? ''));
    if ($rawSoHd === '') {
        $prepared['so_hop_dong'] = 'HD-NOIBO-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    } elseif (!str_starts_with(strtoupper($rawSoHd), 'HD-NOIBO-')) {
        $prepared['so_hop_dong'] = 'HD-NOIBO-' . $rawSoHd;
    }
    $rawTerms = trim((string)($prepared['dieu_khoan_bo_sung'] ?? ''));
    if (strpos($rawTerms, CONTRACT_INTERNAL_THESIS_TAG) === false) {
        $tagNote = CONTRACT_INTERNAL_THESIS_TAG . ' Bản thảo nội bộ phục vụ quản trị & bảo vệ đồ án — không có hiệu lực thương mại và không thay thế chữ ký pháp nhân đối tác.';
        $prepared['dieu_khoan_bo_sung'] = $rawTerms !== '' ? ($tagNote . "\n" . $rawTerms) : $tagNote;
    }

    $res = createOrUpdatePartnerContractDraft($db, $actorId, $actorRole, $prepared);
    if (!empty($res['success'])) {
        $res['is_internal_thesis_draft'] = true;
        $res['commercial_activation_allowed'] = false;
    }
    return $res;
}

/**
 * [BC165] Đánh giá tính đủ điều kiện kích hoạt thương mại Bước 6 của một bản ghi hợp đồng.
 */
function evaluateContractCommercialActivationEligibility(PDO $db, array $contractRow, ?string $referenceToday = null): array
{
    $blockers = [];
    $isInternal = isInternalThesisContractDraft($contractRow);
    if ($isInternal) {
        $blockers[] = 'internal_thesis_draft_blocked';
    }
    $status = (string)($contractRow['Trang_Thai_Hop_Dong'] ?? '');
    if ($status !== 'da_xac_minh') {
        $blockers[] = 'contract_not_admin_verified';
    }
    if (empty($contractRow['Ngay_Doi_Tac_Ky']) || empty($contractRow['Nguoi_Ky_Doi_Tac'])) {
        $blockers[] = 'partner_signature_missing';
    }
    $life = evaluateContractDateLifecycle($contractRow, $referenceToday);
    if (!empty($life['is_expired']) || $life['code'] === 'rejected' || $life['code'] === 'unscheduled') {
        $blockers[] = 'contract_date_lifecycle_' . (string)$life['code'];
    }
    $storedHash = trim((string)($contractRow['Noi_Dung_Snapshot_Hash'] ?? ''));
    $hashValid  = ($storedHash !== '' && hash_equals($storedHash, buildContractSnapshotHash($contractRow)));
    if (!$hashValid) {
        $blockers[] = 'snapshot_hash_invalid';
    }
    $docSummary = getContractSupportingDocumentSummary(
        $db,
        !empty($contractRow['Ma_Khach_San']) ? (int)$contractRow['Ma_Khach_San'] : null,
        !empty($contractRow['Ma_Doi_Tac']) ? (int)$contractRow['Ma_Doi_Tac'] : null,
        !empty($contractRow['Ma_Yeu_Cau']) ? (int)$contractRow['Ma_Yeu_Cau'] : null
    );
    if (empty($docSummary['has_verified_docs'])) {
        $blockers[] = 'verified_legal_documents_missing';
    }

    return [
        'eligible_for_commercial_activation' => empty($blockers),
        'is_internal_thesis_draft'           => $isInternal,
        'hash_valid'                         => $hashValid,
        'lifecycle'                          => $life,
        'document_verification'              => $docSummary,
        'blockers'                           => $blockers,
    ];
}

function getPartnerContractStatusMeta(string $status): array
{
    $map = [
        'ban_thao'               => ['label' => 'Bản thảo (Chưa gửi đối tác)', 'bg' => '#f1f5f9', 'fg' => '#475569'],
        'cho_doi_tac_ky'         => ['label' => 'Chờ đối tác chấp thuận / ký', 'bg' => '#fef3c7', 'fg' => '#92400e'],
        'doi_tac_da_chap_thuan'  => ['label' => 'Đối tác đã ký (Chờ Admin xác minh)', 'bg' => '#dbeafe', 'fg' => '#1e40af'],
        'da_xac_minh'            => ['label' => 'Đã xác minh hiệu lực', 'bg' => '#dcfce7', 'fg' => '#166534'],
        'tu_choi'                => ['label' => 'Từ chối / Hủy bỏ', 'bg' => '#fee2e2', 'fg' => '#991b1b'],
        'het_hieu_luc'           => ['label' => 'Hết hiệu lực', 'bg' => '#e2e8f0', 'fg' => '#475569'],
    ];
    return $map[$status] ?? ['label' => $status, 'bg' => '#f1f5f9', 'fg' => '#334155'];
}

function getContractPaymentPolicyLabel(string $code): string
{
    return match ($code) {
        'deposit_percent' => 'Đặt cọc theo % qua VNPAY',
        'deposit_fixed'   => 'Đặt cọc cố định',
        'prepay_100'      => 'Thanh toán trước 100%',
        'no_deposit'      => 'Không yêu cầu đặt cọc',
        default           => $code !== '' ? $code : 'Theo thỏa thuận',
    };
}

/**
 * Kiểm tra chuỗi ngày ISO YYYY-MM-DD hợp lệ theo đúng lịch (chặn 2027-02-29, 2026-02-30, 0000-00-00...).
 */
function parseStrictContractIsoDate(string $dateStr): ?DateTimeImmutable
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
 * [BC162] Kiểm tra chặt chẽ bộ ngày hợp đồng:
 * - Bắt buộc có Ngay_Bat_Dau và Ngay_Ket_Thuc hợp lệ theo lịch
 * - Ngay_Bat_Dau <= Ngay_Ket_Thuc
 * - Nếu truyền Ngay_Hieu_Luc (ngày áp dụng hoa hồng/chính sách) thì phải hợp lệ và nằm trong [Ngay_Bat_Dau, Ngay_Ket_Thuc]
 */
function validateContractDateRange(string $ngayBatDau, string $ngayKetThuc, ?string $ngayHieuLuc = null): array
{
    $startRaw = trim($ngayBatDau);
    $endRaw   = trim($ngayKetThuc);
    if ($startRaw === '' || $endRaw === '') {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'missing_contract_dates',
            'message'     => 'Bắt buộc nhập đầy đủ Ngày bắt đầu và Ngày kết thúc hiệu lực hợp đồng.',
        ];
    }

    $startDt = parseStrictContractIsoDate($startRaw);
    $endDt   = parseStrictContractIsoDate($endRaw);
    if (!$startDt || !$endDt) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_contract_date',
            'message'     => 'Ngày bắt đầu hoặc Ngày kết thúc hợp đồng không đúng định dạng lịch (YYYY-MM-DD).',
        ];
    }
    if ($startRaw > $endRaw) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_contract_date_range',
            'message'     => 'Thời hạn hợp đồng không hợp lệ: Ngày bắt đầu phải nhỏ hơn hoặc bằng Ngày kết thúc.',
        ];
    }

    $effClean = null;
    if ($ngayHieuLuc !== null && trim($ngayHieuLuc) !== '') {
        $effRaw = trim($ngayHieuLuc);
        $effDt  = parseStrictContractIsoDate($effRaw);
        if (!$effDt) {
            return [
                'ok'          => false,
                'http_status' => 400,
                'reason'      => 'invalid_effective_date',
                'message'     => 'Ngày hiệu lực áp dụng không đúng định dạng lịch (YYYY-MM-DD).',
            ];
        }
        if ($effRaw < $startRaw || $effRaw > $endRaw) {
            return [
                'ok'          => false,
                'http_status' => 400,
                'reason'      => 'effective_date_out_of_contract_range',
                'message'     => 'Ngày hiệu lực phải nằm trong phạm vi từ Ngày bắt đầu đến Ngày kết thúc của hợp đồng.',
            ];
        }
        $effClean = $effRaw;
    }

    $durationDays = (int)$startDt->diff($endDt)->days + 1;

    return [
        'ok'            => true,
        'ngay_bat_dau'  => $startRaw,
        'ngay_ket_thuc' => $endRaw,
        'ngay_hieu_luc' => $effClean,
        'duration_days' => $durationDays,
    ];
}

/**
 * [BC162] Đánh giá tự động trạng thái vòng đời theo ngày hiệu lực hợp đồng:
 *   - Còn hiệu lực (> 30 ngày)
 *   - Sắp hết hạn ≤30 ngày (0..30 ngày)
 *   - Đã hết hạn (< hôm nay hoặc trạng thái het_hieu_luc)
 *   - Chưa đến ngày hiệu lực (Ngay_Bat_Dau > hôm nay)
 *   - Đã từ chối / Hủy bỏ (tu_choi)
 *
 * Hỗ trợ tiêm $referenceToday (YYYY-MM-DD) để kiểm thử mốc thời gian thuần mà không đụng đồng hồ hệ thống.
 */
function evaluateContractDateLifecycle(array $contract, ?string $referenceToday = null, int $expiringThresholdDays = CONTRACT_EXPIRING_WARN_DAYS): array
{
    $tz    = new DateTimeZone('Asia/Ho_Chi_Minh');
    $today = ($referenceToday !== null && parseStrictContractIsoDate($referenceToday) !== null)
        ? trim($referenceToday)
        : (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $todayDt = parseStrictContractIsoDate($today) ?: new DateTimeImmutable('today', $tz);

    $status  = (string)($contract['Trang_Thai_Hop_Dong'] ?? '');
    $start   = trim((string)($contract['Ngay_Bat_Dau'] ?? ($contract['Hieu_Luc_Tu'] ?? '')));
    $end     = trim((string)($contract['Ngay_Ket_Thuc'] ?? ($contract['Hieu_Luc_Den'] ?? '')));
    $startDt = parseStrictContractIsoDate($start);
    $endDt   = parseStrictContractIsoDate($end);

    if ($status === 'tu_choi') {
        return [
            'code'             => 'rejected',
            'label'            => 'Đã từ chối / Hủy bỏ',
            'detail'           => 'Hợp đồng không còn giá trị áp dụng',
            'badge_class'      => 'ha-badge--red',
            'bg'               => '#fee2e2',
            'fg'               => '#991b1b',
            'is_expired'       => false,
            'is_expiring_soon' => false,
            'is_active_period' => false,
            'days_remaining'   => null,
            'reference_today'  => $today,
        ];
    }

    if (!$endDt) {
        return [
            'code'             => 'unscheduled',
            'label'            => 'Chưa xác định thời hạn',
            'detail'           => 'Thiếu ngày kết thúc hiệu lực',
            'badge_class'      => 'ha-badge--slate',
            'bg'               => '#f1f5f9',
            'fg'               => '#475569',
            'is_expired'       => false,
            'is_expiring_soon' => false,
            'is_active_period' => false,
            'days_remaining'   => null,
            'reference_today'  => $today,
        ];
    }

    $diff = $todayDt->diff($endDt);
    $daysRemaining = $diff->invert ? -(int)$diff->days : (int)$diff->days;

    if ($status === 'het_hieu_luc' || $daysRemaining < 0) {
        $overdueDays = $daysRemaining < 0 ? abs($daysRemaining) : 0;
        return [
            'code'             => 'expired',
            'label'            => 'Đã hết hạn',
            'detail'           => $overdueDays > 0 ? "Quá hạn {$overdueDays} ngày" : 'Đã đánh dấu hết hiệu lực',
            'badge_class'      => 'ha-badge--red',
            'bg'               => '#fee2e2',
            'fg'               => '#991b1b',
            'is_expired'       => true,
            'is_expiring_soon' => false,
            'is_active_period' => false,
            'days_remaining'   => $daysRemaining,
            'reference_today'  => $today,
        ];
    }

    if ($startDt && $start > $today) {
        $untilStart = (int)$todayDt->diff($startDt)->days;
        return [
            'code'             => 'not_started',
            'label'            => 'Chưa đến hiệu lực',
            'detail'           => "Bắt đầu sau {$untilStart} ngày",
            'badge_class'      => 'ha-badge--blue',
            'bg'               => '#dbeafe',
            'fg'               => '#1e40af',
            'is_expired'       => false,
            'is_expiring_soon' => false,
            'is_active_period' => false,
            'days_remaining'   => $daysRemaining,
            'reference_today'  => $today,
        ];
    }

    if ($daysRemaining <= max(1, $expiringThresholdDays)) {
        return [
            'code'             => 'expiring_soon',
            'label'            => 'Sắp hết hạn ≤' . max(1, $expiringThresholdDays) . ' ngày',
            'detail'           => $daysRemaining === 0 ? 'Hết hạn hôm nay' : "Còn {$daysRemaining} ngày",
            'badge_class'      => 'ha-badge--amber',
            'bg'               => '#fef3c7',
            'fg'               => '#92400e',
            'is_expired'       => false,
            'is_expiring_soon' => true,
            'is_active_period' => true,
            'days_remaining'   => $daysRemaining,
            'reference_today'  => $today,
        ];
    }

    return [
        'code'             => 'active_valid',
        'label'            => 'Còn hiệu lực',
        'detail'           => "Còn {$daysRemaining} ngày",
        'badge_class'      => 'ha-badge--green',
        'bg'               => '#dcfce7',
        'fg'               => '#166534',
        'is_expired'       => false,
        'is_expiring_soon' => false,
        'is_active_period' => true,
        'days_remaining'   => $daysRemaining,
        'reference_today'  => $today,
    ];
}

/**
 * [BC162] Đối chiếu tài liệu chứng minh hợp tác trong TAI_LIEU_DOITAC & YEU_CAU_HOP_TAC.
 */
function getContractSupportingDocumentSummary(PDO $db, ?int $hotelId, ?int $partnerId, ?int $reqId = null): array
{
    $out = [
        'total_docs'             => 0,
        'verified_real_docs'     => 0,
        'pending_docs'           => 0,
        'rejected_docs'          => 0,
        'test_docs'              => 0,
        'has_request_attachment' => false,
        'has_verified_docs'      => false,
        'status_code'            => 'missing',
        'label'                  => 'Chưa có tài liệu pháp lý thẩm định',
        'badge_class'            => 'ha-badge--amber',
    ];

    $conds  = [];
    $params = [];
    if ($hotelId !== null && $hotelId > 0) {
        $conds[]        = 'Ma_Khach_San = :hid';
        $params[':hid'] = $hotelId;
    }
    if ($partnerId !== null && $partnerId > 0) {
        $conds[]        = 'Ma_Doi_Tac = :pid';
        $params[':pid'] = $partnerId;
    }

    if (!empty($conds)) {
        try {
            $st = $db->prepare("
                SELECT Trang_Thai_Tham_Dinh, COALESCE(La_Tai_Lieu_Kiem_Thu, 0) AS La_Tai_Lieu_Kiem_Thu,
                       Sha256_Hash, Kich_Thuoc_Bytes
                FROM   TAI_LIEU_DOITAC
                WHERE  Trang_Thai_Tai_Lieu = 'active'
                  AND  (" . implode(' OR ', $conds) . ")
            ");
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $doc) {
                $out['total_docs']++;
                $isTest = ((int)$doc['La_Tai_Lieu_Kiem_Thu'] === 1);
                if ($isTest) {
                    $out['test_docs']++;
                    continue;
                }
                $stTd = (string)($doc['Trang_Thai_Tham_Dinh'] ?? 'cho_tham_dinh');
                $hashOk = trim((string)($doc['Sha256_Hash'] ?? '')) !== '' && (int)($doc['Kich_Thuoc_Bytes'] ?? 0) > 0;
                if ($stTd === 'da_tham_dinh' && $hashOk) {
                    $out['verified_real_docs']++;
                } elseif ($stTd === 'tu_choi') {
                    $out['rejected_docs']++;
                } else {
                    $out['pending_docs']++;
                }
            }
        } catch (Throwable $e) {
        }
    }

    if ($reqId !== null && $reqId > 0) {
        try {
            $stReq = $db->prepare('SELECT Tai_Lieu_Sha256, Tai_Lieu_Size FROM YEU_CAU_HOP_TAC WHERE Ma_Yeu_Cau = :rid LIMIT 1');
            $stReq->execute([':rid' => $reqId]);
            $rRow = $stReq->fetch(PDO::FETCH_ASSOC);
            if ($rRow && trim((string)($rRow['Tai_Lieu_Sha256'] ?? '')) !== '' && (int)($rRow['Tai_Lieu_Size'] ?? 0) > 0) {
                $out['has_request_attachment'] = true;
            }
        } catch (Throwable $e) {
        }
    }

    $out['has_verified_docs'] = ($out['verified_real_docs'] > 0);
    if ($out['verified_real_docs'] > 0) {
        $out['status_code'] = 'verified';
        $out['label']       = 'Đã thẩm định ' . $out['verified_real_docs'] . ' tài liệu pháp lý';
        $out['badge_class'] = 'ha-badge--green';
    } elseif ($out['pending_docs'] > 0) {
        $out['status_code'] = 'pending';
        $out['label']       = 'Chờ thẩm định ' . $out['pending_docs'] . ' tài liệu';
        $out['badge_class'] = 'ha-badge--blue';
    } elseif ($out['rejected_docs'] > 0) {
        $out['status_code'] = 'rejected_only';
        $out['label']       = 'Tài liệu bị từ chối (' . $out['rejected_docs'] . ')';
        $out['badge_class'] = 'ha-badge--red';
    } elseif ($out['has_request_attachment']) {
        $out['status_code'] = 'request_attached';
        $out['label']       = 'Có đính kèm hồ sơ đăng ký (chưa thẩm định)';
        $out['badge_class'] = 'ha-badge--amber';
    }

    return $out;
}

/**
 * [BC162] Ghi nhật ký kiểm toán thao tác vòng đời hợp đồng vào bảng LICH_SU_XAC_MINH_DOITAC.
 */
function logPartnerContractAudit(PDO $db, array $entry): void
{
    try {
        $st = $db->prepare("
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
        ");
        $st->execute([
            ':hid'     => max(0, (int)($entry['ma_khach_san'] ?? 0)),
            ':dtid'    => !empty($entry['ma_doi_tac']) ? (int)$entry['ma_doi_tac'] : null,
            ':act'     => mb_substr((string)($entry['hanh_dong'] ?? 'contract_event'), 0, 60, 'UTF-8'),
            ':st_pre'  => isset($entry['trang_thai_truoc']) && $entry['trang_thai_truoc'] !== null
                ? mb_substr((string)$entry['trang_thai_truoc'], 0, 32, 'UTF-8')
                : null,
            ':st_post' => mb_substr((string)($entry['trang_thai_sau'] ?? 'ban_thao'), 0, 32, 'UTF-8'),
            ':shd'     => isset($entry['so_hop_dong']) && $entry['so_hop_dong'] !== ''
                ? mb_substr((string)$entry['so_hop_dong'], 0, 80, 'UTF-8')
                : null,
            ':ccht'    => isset($entry['can_cu']) && $entry['can_cu'] !== ''
                ? mb_substr((string)$entry['can_cu'], 0, 255, 'UTF-8')
                : null,
            ':dpnb'    => !empty($entry['duoc_phep_booking_sau']) ? 1 : 0,
            ':uid'     => (int)($entry['nguoi_thuc_hien'] ?? 0),
            ':role'    => mb_substr((string)($entry['vai_tro'] ?? ''), 0, 50, 'UTF-8'),
            ':note'    => isset($entry['ghi_chu']) && $entry['ghi_chu'] !== ''
                ? mb_substr((string)$entry['ghi_chu'], 0, 255, 'UTF-8')
                : null,
        ]);
    } catch (Throwable $e) {
        // Không làm hỏng giao dịch chính nếu bảng log không khả dụng trong môi trường tối giản
    }
}

function getPartnerContractAuditLogs(PDO $db, int $limit = 25): array
{
    $limit = max(1, min(100, $limit));
    try {
        return $db->query("
            SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien, ks.Ten_Khach_San
            FROM   LICH_SU_XAC_MINH_DOITAC l
            LEFT JOIN NGUOIDUNG u  ON u.Ma_Nguoi_Dung = l.Nguoi_Thuc_Hien
            LEFT JOIN KHACHSAN ks  ON ks.Ma_Khach_San = l.Ma_Khach_San
            ORDER  BY l.Ma_Log DESC
            LIMIT  {$limit}
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function getContractAuditActionLabel(string $action): string
{
    return match ($action) {
        'contract_draft_created'           => 'Soạn bản thảo hợp đồng',
        'contract_draft_created_and_sent'  => 'Soạn & gửi đối tác ký',
        'contract_draft_updated'           => 'Chỉnh sửa bản thảo',
        'contract_draft_updated_and_sent'  => 'Chỉnh sửa & gửi đối tác ký',
        'contract_renewal_draft_created'   => 'Tạo bản thảo gia hạn',
        'contract_sent_to_partner'         => 'Gửi hợp đồng cho đối tác',
        'contract_partner_signed'          => 'Đối tác chấp thuận / ký',
        'contract_admin_verified'          => 'Admin xác minh hiệu lực',
        'contract_rejected'                => 'Từ chối / Hủy hợp đồng',
        'verify_and_enable_booking'        => 'Xác minh đối tác & mở bán',
        'revoke_or_reject_partner'         => 'Thu hồi / Từ chối đối tác',
        'save_contract_draft'              => 'Cập nhật hồ sơ đối tác',
        default                            => $action,
    };
}

function buildContractSnapshotHash(array $row): string
{
    $payload = [
        'so_hop_dong'          => (string)($row['So_Hop_Dong'] ?? ''),
        'ten_phap_nhan'        => (string)($row['Ten_Phap_Nhan'] ?? ''),
        'ma_so_thue'           => (string)($row['Ma_So_Thue'] ?? ''),
        'ten_khach_san'        => (string)($row['Ten_Khach_San'] ?? ''),
        'ty_le_hoa_hong'       => number_format((float)($row['Ty_Le_Hoa_Hong'] ?? 0), 2, '.', ''),
        'chinh_sach_tt'        => (string)($row['Chinh_Sach_Thanh_Toan'] ?? ''),
        'chinh_sach_huy'       => (string)($row['Chinh_Sach_Huy_Mac_Dinh'] ?? ''),
        'ngay_bat_dau'         => (string)($row['Ngay_Bat_Dau'] ?? ''),
        'ngay_ket_thuc'        => (string)($row['Ngay_Ket_Thuc'] ?? ''),
        'dieu_khoan_bo_sung'   => (string)($row['Dieu_Khoan_Bo_Sung'] ?? ''),
    ];
    return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
}

/**
 * Chuẩn hóa & kiểm tra trường đầu vào cho Soạn mới / Chỉnh sửa bản thảo hợp đồng.
 */
function normalizeAndValidateContractDraftInput(PDO $db, array $input, ?string $existingSoHopDong = null): array
{
    $soHopDong = trim((string)($input['so_hop_dong'] ?? ($existingSoHopDong ?? '')));
    if ($soHopDong === '') {
        $soHopDong = 'HD-BO-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    }
    $tenPhapNhan = trim((string)($input['ten_phap_nhan'] ?? ''));
    $maSoThue    = trim((string)($input['ma_so_thue'] ?? ''));
    $tenDaiDien  = trim((string)($input['ten_nguoi_dai_dien'] ?? ''));
    $chucVu      = trim((string)($input['chuc_vu_dai_dien'] ?? 'Đại diện theo pháp luật'));
    $email       = trim((string)($input['email_doi_tac'] ?? ''));
    $phone       = trim((string)($input['so_dien_thoai'] ?? ''));
    $tenKS       = trim((string)($input['ten_khach_san'] ?? ''));
    $diaChiKS    = trim((string)($input['dia_chi_khach_san'] ?? ''));

    $rawHoaHong = trim((string)($input['ty_le_hoa_hong'] ?? ''));
    if ($rawHoaHong === '') {
        $rawHoaHong = '12.0';
    }
    if (
        !is_numeric($rawHoaHong)
        || (float)$rawHoaHong < CONTRACT_COMMISSION_MIN_PCT
        || (float)$rawHoaHong > CONTRACT_COMMISSION_MAX_PCT
    ) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_commission_rate',
            'message'     => 'Tỷ lệ hoa hồng hợp đồng phải lớn hơn 0% và không vượt quá 50%.',
        ];
    }
    $hoaHong = round((float)$rawHoaHong, 2);

    $csThanhToan = trim((string)($input['chinh_sach_thanh_toan'] ?? 'deposit_percent'));
    if (!in_array($csThanhToan, ['deposit_percent', 'deposit_fixed', 'prepay_100', 'no_deposit'], true)) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_payment_policy',
            'message'     => 'Chính sách thanh toán hợp đồng không hợp lệ.',
        ];
    }

    // Luôn bảo đảm giá trị UTF-8 sạch để tránh rơi vào DEFAULT cũ bị lỗi mã hóa của cột MySQL
    $csHuy = trim((string)($input['chinh_sach_huy_mac_dinh'] ?? ''));
    if ($csHuy === '') {
        $csHuy = 'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác';
    }
    if ($chucVu === '') {
        $chucVu = 'Đại diện theo pháp luật';
    }

    $ngayBD      = trim((string)($input['ngay_bat_dau'] ?? ''));
    $ngayKT      = trim((string)($input['ngay_ket_thuc'] ?? ''));
    $ngayHieuLuc = array_key_exists('ngay_hieu_luc', $input) ? trim((string)$input['ngay_hieu_luc']) : null;
    $dieuKhoan   = trim((string)($input['dieu_khoan_bo_sung'] ?? ''));
    $maYeuCau    = (int)($input['ma_yeu_cau'] ?? 0) ?: null;
    $maDoiTac    = (int)($input['ma_doi_tac'] ?? 0) ?: null;
    $maKhachSan  = (int)($input['ma_khach_san'] ?? 0) ?: null;

    if ($tenPhapNhan === '' || $tenDaiDien === '' || $email === '' || $phone === '' || $tenKS === '') {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'missing_required_fields',
            'message'     => 'Vui lòng nhập đầy đủ Tên pháp nhân, Người đại diện, Email, SĐT và Tên khách sạn.',
        ];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_email',
            'message'     => 'Địa chỉ Email đối tác không đúng định dạng hợp lệ.',
        ];
    }
    if (!preg_match('/^[0-9+\-\.\s\(\)]{8,25}$/', $phone)) {
        return [
            'ok'          => false,
            'http_status' => 400,
            'reason'      => 'invalid_phone',
            'message'     => 'Số điện thoại đối tác không hợp lệ (8–25 ký tự số).',
        ];
    }

    $dateVal = validateContractDateRange($ngayBD, $ngayKT, $ngayHieuLuc);
    if (empty($dateVal['ok'])) {
        return $dateVal;
    }

    if ($maKhachSan !== null) {
        $stChkKs = $db->prepare('SELECT Ma_Doi_Tac FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
        $stChkKs->execute([':hid' => $maKhachSan]);
        $ksDt = $stChkKs->fetchColumn();
        if ($ksDt === false) {
            return [
                'ok'          => false,
                'http_status' => 404,
                'reason'      => 'hotel_not_found',
                'message'     => 'Không tìm thấy khách sạn được gắn với hợp đồng.',
            ];
        }
        if ($maDoiTac === null && $ksDt !== null && (int)$ksDt > 0) {
            $maDoiTac = (int)$ksDt;
        }
    }
    if ($maDoiTac !== null) {
        $stChkDt = $db->prepare('SELECT Ma_Doi_Tac FROM DOITAC WHERE Ma_Doi_Tac = :pid LIMIT 1');
        $stChkDt->execute([':pid' => $maDoiTac]);
        if (!$stChkDt->fetchColumn()) {
            return [
                'ok'          => false,
                'http_status' => 404,
                'reason'      => 'partner_not_found',
                'message'     => 'Không tìm thấy hồ sơ đối tác được gắn với hợp đồng.',
            ];
        }
    }

    $snapHash = buildContractSnapshotHash([
        'So_Hop_Dong'             => $soHopDong,
        'Ten_Phap_Nhan'           => $tenPhapNhan,
        'Ma_So_Thue'              => $maSoThue,
        'Ten_Khach_San'           => $tenKS,
        'Ty_Le_Hoa_Hong'          => $hoaHong,
        'Chinh_Sach_Thanh_Toan'   => $csThanhToan,
        'Chinh_Sach_Huy_Mac_Dinh' => $csHuy,
        'Ngay_Bat_Dau'            => $dateVal['ngay_bat_dau'],
        'Ngay_Ket_Thuc'           => $dateVal['ngay_ket_thuc'],
        'Dieu_Khoan_Bo_Sung'      => $dieuKhoan,
    ]);

    return [
        'ok'                      => true,
        'so_hop_dong'             => mb_substr($soHopDong, 0, 80, 'UTF-8'),
        'ma_yeu_cau'              => $maYeuCau,
        'ma_doi_tac'              => $maDoiTac,
        'ma_khach_san'            => $maKhachSan,
        'ten_phap_nhan'           => mb_substr($tenPhapNhan, 0, 255, 'UTF-8'),
        'ma_so_thue'              => $maSoThue !== '' ? mb_substr($maSoThue, 0, 50, 'UTF-8') : null,
        'ten_nguoi_dai_dien'      => mb_substr($tenDaiDien, 0, 150, 'UTF-8'),
        'chuc_vu_dai_dien'        => mb_substr($chucVu, 0, 100, 'UTF-8'),
        'email_doi_tac'           => mb_substr($email, 0, 150, 'UTF-8'),
        'so_dien_thoai'           => mb_substr($phone, 0, 30, 'UTF-8'),
        'ten_khach_san'           => mb_substr($tenKS, 0, 255, 'UTF-8'),
        'dia_chi_khach_san'       => $diaChiKS !== '' ? mb_substr($diaChiKS, 0, 255, 'UTF-8') : 'Chưa cập nhật',
        'ty_le_hoa_hong'          => $hoaHong,
        'chinh_sach_thanh_toan'   => $csThanhToan,
        'chinh_sach_huy_mac_dinh' => mb_substr($csHuy, 0, 255, 'UTF-8'),
        'ngay_bat_dau'            => $dateVal['ngay_bat_dau'],
        'ngay_ket_thuc'           => $dateVal['ngay_ket_thuc'],
        'ngay_hieu_luc'           => $dateVal['ngay_hieu_luc'],
        'dieu_khoan_bo_sung'      => $dieuKhoan !== '' ? $dieuKhoan : null,
        'snapshot_hash'           => $snapHash,
    ];
}

function createOrUpdatePartnerContractDraft(PDO $db, int $actorId, string $actorRole, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới được soạn hợp đồng hợp tác.'];
    }

    $editContractId = (int)($input['contract_id'] ?? 0);
    if ($editContractId > 0) {
        return updatePartnerContractDraft($db, $actorId, $actorRole, $editContractId, $input);
    }

    $norm = normalizeAndValidateContractDraftInput($db, $input, null);
    if (empty($norm['ok'])) {
        return [
            'success'     => false,
            'http_status' => (int)($norm['http_status'] ?? 400),
            'reason'      => $norm['reason'] ?? 'validation_failed',
            'message'     => $norm['message'] ?? 'Dữ liệu hợp đồng không hợp lệ.',
        ];
    }

    $sendToPartner = !empty($input['send_to_partner']);
    if ($sendToPartner) {
        $todayStr = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
        if ($norm['ngay_ket_thuc'] < $todayStr) {
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'cannot_send_expired_contract',
                'message'     => 'Không thể gửi ngay hợp đồng đã quá ngày kết thúc hiệu lực. Vui lòng cập nhật lại thời hạn.',
            ];
        }
    }

    $targetStatus = $sendToPartner ? 'cho_doi_tac_ky' : 'ban_thao';

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare("
            INSERT INTO HOP_DONG_DOI_TAC (
                Ma_Yeu_Cau, Ma_Doi_Tac, Ma_Khach_San, So_Hop_Dong,
                Ten_Phap_Nhan, Ma_So_Thue, Ten_Nguoi_Dai_Dien, Chuc_Vu_Dai_Dien,
                Email_Doi_Tac, So_Dien_Thoai, Ten_Khach_San, Dia_Chi_Khach_San,
                Ty_Le_Hoa_Hong, Chinh_Sach_Thanh_Toan, Chinh_Sach_Huy_Mac_Dinh,
                Ngay_Bat_Dau, Ngay_Ket_Thuc, Dieu_Khoan_Bo_Sung,
                Trang_Thai_Hop_Dong, Nguoi_Soan, Ngay_Soan, Noi_Dung_Snapshot_Hash
            ) VALUES (
                :myc, :mdt, :mks, :so_hd,
                :tpn, :mst, :tdd, :cv,
                :em, :sdt, :tks, :dcks,
                :hh, :cstt, :csh,
                :nbd, :nkt, :dkbs,
                :st, :ns, NOW(), :hash
            )
        ");
        $st->execute([
            ':myc'   => $norm['ma_yeu_cau'],
            ':mdt'   => $norm['ma_doi_tac'],
            ':mks'   => $norm['ma_khach_san'],
            ':so_hd' => $norm['so_hop_dong'],
            ':tpn'   => $norm['ten_phap_nhan'],
            ':mst'   => $norm['ma_so_thue'],
            ':tdd'   => $norm['ten_nguoi_dai_dien'],
            ':cv'    => $norm['chuc_vu_dai_dien'],
            ':em'    => $norm['email_doi_tac'],
            ':sdt'   => $norm['so_dien_thoai'],
            ':tks'   => $norm['ten_khach_san'],
            ':dcks'  => $norm['dia_chi_khach_san'],
            ':hh'    => $norm['ty_le_hoa_hong'],
            ':cstt'  => $norm['chinh_sach_thanh_toan'],
            ':csh'   => $norm['chinh_sach_huy_mac_dinh'],
            ':nbd'   => $norm['ngay_bat_dau'],
            ':nkt'   => $norm['ngay_ket_thuc'],
            ':dkbs'  => $norm['dieu_khoan_bo_sung'],
            ':st'    => $targetStatus,
            ':ns'    => $actorId,
            ':hash'  => $norm['snapshot_hash'],
        ]);
        $newId = (int)$db->lastInsertId();

        logPartnerContractAudit($db, [
            'ma_khach_san'     => $norm['ma_khach_san'] ?? 0,
            'ma_doi_tac'       => $norm['ma_doi_tac'],
            'hanh_dong'        => $sendToPartner ? 'contract_draft_created_and_sent' : 'contract_draft_created',
            'trang_thai_truoc' => null,
            'trang_thai_sau'   => $targetStatus,
            'so_hop_dong'      => $norm['so_hop_dong'],
            'can_cu'           => "Kỳ hạn {$norm['ngay_bat_dau']}..{$norm['ngay_ket_thuc']} · Hoa hồng {$norm['ty_le_hoa_hong']}%",
            'nguoi_thuc_hien'  => $actorId,
            'vai_tro'          => $actorRole,
            'ghi_chu'          => "HĐ #{$newId} ({$norm['ten_khach_san']}) · SHA-256: " . substr($norm['snapshot_hash'], 0, 12),
        ]);

        if ($startedTx) {
            $db->commit();
        }
        return [
            'success'       => true,
            'http_status'   => 200,
            'contract_id'   => $newId,
            'so_hop_dong'   => $norm['so_hop_dong'],
            'status'        => $targetStatus,
            'snapshot_hash' => $norm['snapshot_hash'],
            'message'       => "Đã tạo hợp đồng {$norm['so_hop_dong']} ({$targetStatus}).",
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 400, 'reason' => 'duplicate_or_db_error', 'message' => 'Không thể lưu hợp đồng (có thể trùng Số hợp đồng).'];
    }
}

/**
 * [BC162] Chỉnh sửa bản thảo hợp đồng (chỉ cho phép khi Trang_Thai_Hop_Dong = 'ban_thao', trước khi gửi đối tác).
 * Tự động tính lại mã kiểm chứng toàn vẹn nội dung SHA-256 và ghi audit log.
 */
function updatePartnerContractDraft(PDO $db, int $actorId, string $actorRole, int $contractId, array $input): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới được chỉnh sửa bản thảo hợp đồng.'];
    }
    if ($contractId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã hợp đồng cần chỉnh sửa không hợp lệ.'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $contractId]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hợp đồng cần chỉnh sửa.'];
        }
        if ((string)$existing['Trang_Thai_Hop_Dong'] !== 'ban_thao') {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => 'contract_not_editable',
                'message'     => 'Chỉ được chỉnh sửa hợp đồng đang ở trạng thái Bản thảo (trước khi gửi đối tác). Hợp đồng đã gửi/ký/xác minh được khóa để bảo toàn tính toàn vẹn SHA-256.',
            ];
        }

        $mergedInput = [
            'ma_yeu_cau'              => array_key_exists('ma_yeu_cau', $input) ? $input['ma_yeu_cau'] : $existing['Ma_Yeu_Cau'],
            'ma_doi_tac'              => array_key_exists('ma_doi_tac', $input) ? $input['ma_doi_tac'] : $existing['Ma_Doi_Tac'],
            'ma_khach_san'            => array_key_exists('ma_khach_san', $input) ? $input['ma_khach_san'] : $existing['Ma_Khach_San'],
            'so_hop_dong'             => array_key_exists('so_hop_dong', $input) && trim((string)$input['so_hop_dong']) !== '' ? $input['so_hop_dong'] : $existing['So_Hop_Dong'],
            'ten_phap_nhan'           => array_key_exists('ten_phap_nhan', $input) ? $input['ten_phap_nhan'] : $existing['Ten_Phap_Nhan'],
            'ma_so_thue'              => array_key_exists('ma_so_thue', $input) ? $input['ma_so_thue'] : $existing['Ma_So_Thue'],
            'ten_nguoi_dai_dien'      => array_key_exists('ten_nguoi_dai_dien', $input) ? $input['ten_nguoi_dai_dien'] : $existing['Ten_Nguoi_Dai_Dien'],
            'chuc_vu_dai_dien'        => array_key_exists('chuc_vu_dai_dien', $input) ? $input['chuc_vu_dai_dien'] : $existing['Chuc_Vu_Dai_Dien'],
            'email_doi_tac'           => array_key_exists('email_doi_tac', $input) ? $input['email_doi_tac'] : $existing['Email_Doi_Tac'],
            'so_dien_thoai'           => array_key_exists('so_dien_thoai', $input) ? $input['so_dien_thoai'] : $existing['So_Dien_Thoai'],
            'ten_khach_san'           => array_key_exists('ten_khach_san', $input) ? $input['ten_khach_san'] : $existing['Ten_Khach_San'],
            'dia_chi_khach_san'       => array_key_exists('dia_chi_khach_san', $input) ? $input['dia_chi_khach_san'] : $existing['Dia_Chi_Khach_San'],
            'ty_le_hoa_hong'          => array_key_exists('ty_le_hoa_hong', $input) ? $input['ty_le_hoa_hong'] : $existing['Ty_Le_Hoa_Hong'],
            'chinh_sach_thanh_toan'   => array_key_exists('chinh_sach_thanh_toan', $input) ? $input['chinh_sach_thanh_toan'] : $existing['Chinh_Sach_Thanh_Toan'],
            'chinh_sach_huy_mac_dinh' => array_key_exists('chinh_sach_huy_mac_dinh', $input) ? $input['chinh_sach_huy_mac_dinh'] : $existing['Chinh_Sach_Huy_Mac_Dinh'],
            'ngay_bat_dau'            => array_key_exists('ngay_bat_dau', $input) ? $input['ngay_bat_dau'] : $existing['Ngay_Bat_Dau'],
            'ngay_ket_thuc'           => array_key_exists('ngay_ket_thuc', $input) ? $input['ngay_ket_thuc'] : $existing['Ngay_Ket_Thuc'],
            'dieu_khoan_bo_sung'      => array_key_exists('dieu_khoan_bo_sung', $input) ? $input['dieu_khoan_bo_sung'] : $existing['Dieu_Khoan_Bo_Sung'],
        ];
        if (array_key_exists('ngay_hieu_luc', $input)) {
            $mergedInput['ngay_hieu_luc'] = $input['ngay_hieu_luc'];
        }

        $norm = normalizeAndValidateContractDraftInput($db, $mergedInput, (string)$existing['So_Hop_Dong']);
        if (empty($norm['ok'])) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => (int)($norm['http_status'] ?? 400),
                'reason'      => $norm['reason'] ?? 'validation_failed',
                'message'     => $norm['message'] ?? 'Dữ liệu chỉnh sửa bản thảo không hợp lệ.',
            ];
        }

        $sendToPartner = !empty($input['send_to_partner']);
        if ($sendToPartner) {
            $todayStr = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
            if ($norm['ngay_ket_thuc'] < $todayStr) {
                if ($startedTx) $db->rollBack();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'reason'      => 'cannot_send_expired_contract',
                    'message'     => 'Không thể gửi bản thảo đã quá ngày kết thúc hiệu lực.',
                ];
            }
        }
        $targetStatus = $sendToPartner ? 'cho_doi_tac_ky' : 'ban_thao';

        $upd = $db->prepare("
            UPDATE HOP_DONG_DOI_TAC
            SET Ma_Yeu_Cau              = :myc,
                Ma_Doi_Tac              = :mdt,
                Ma_Khach_San            = :mks,
                So_Hop_Dong             = :so_hd,
                Ten_Phap_Nhan           = :tpn,
                Ma_So_Thue              = :mst,
                Ten_Nguoi_Dai_Dien      = :tdd,
                Chuc_Vu_Dai_Dien        = :cv,
                Email_Doi_Tac           = :em,
                So_Dien_Thoai           = :sdt,
                Ten_Khach_San           = :tks,
                Dia_Chi_Khach_San       = :dcks,
                Ty_Le_Hoa_Hong          = :hh,
                Chinh_Sach_Thanh_Toan   = :cstt,
                Chinh_Sach_Huy_Mac_Dinh = :csh,
                Ngay_Bat_Dau            = :nbd,
                Ngay_Ket_Thuc           = :nkt,
                Dieu_Khoan_Bo_Sung      = :dkbs,
                Trang_Thai_Hop_Dong     = :st,
                Noi_Dung_Snapshot_Hash  = :hash,
                Ngay_Cap_Nhat           = NOW()
            WHERE Ma_Hop_Dong = :id AND Trang_Thai_Hop_Dong = 'ban_thao'
        ");
        $upd->execute([
            ':myc'   => $norm['ma_yeu_cau'],
            ':mdt'   => $norm['ma_doi_tac'],
            ':mks'   => $norm['ma_khach_san'],
            ':so_hd' => $norm['so_hop_dong'],
            ':tpn'   => $norm['ten_phap_nhan'],
            ':mst'   => $norm['ma_so_thue'],
            ':tdd'   => $norm['ten_nguoi_dai_dien'],
            ':cv'    => $norm['chuc_vu_dai_dien'],
            ':em'    => $norm['email_doi_tac'],
            ':sdt'   => $norm['so_dien_thoai'],
            ':tks'   => $norm['ten_khach_san'],
            ':dcks'  => $norm['dia_chi_khach_san'],
            ':hh'    => $norm['ty_le_hoa_hong'],
            ':cstt'  => $norm['chinh_sach_thanh_toan'],
            ':csh'   => $norm['chinh_sach_huy_mac_dinh'],
            ':nbd'   => $norm['ngay_bat_dau'],
            ':nkt'   => $norm['ngay_ket_thuc'],
            ':dkbs'  => $norm['dieu_khoan_bo_sung'],
            ':st'    => $targetStatus,
            ':hash'  => $norm['snapshot_hash'],
            ':id'    => $contractId,
        ]);

        logPartnerContractAudit($db, [
            'ma_khach_san'     => $norm['ma_khach_san'] ?? 0,
            'ma_doi_tac'       => $norm['ma_doi_tac'],
            'hanh_dong'        => $sendToPartner ? 'contract_draft_updated_and_sent' : 'contract_draft_updated',
            'trang_thai_truoc' => 'ban_thao',
            'trang_thai_sau'   => $targetStatus,
            'so_hop_dong'      => $norm['so_hop_dong'],
            'can_cu'           => "Kỳ hạn {$norm['ngay_bat_dau']}..{$norm['ngay_ket_thuc']} · Hoa hồng {$norm['ty_le_hoa_hong']}%",
            'nguoi_thuc_hien'  => $actorId,
            'vai_tro'          => $actorRole,
            'ghi_chu'          => "Cập nhật bản thảo #{$contractId} · SHA-256 mới: " . substr($norm['snapshot_hash'], 0, 12),
        ]);

        if ($startedTx) {
            $db->commit();
        }
        return [
            'success'       => true,
            'http_status'   => 200,
            'contract_id'   => $contractId,
            'so_hop_dong'   => $norm['so_hop_dong'],
            'status'        => $targetStatus,
            'snapshot_hash' => $norm['snapshot_hash'],
            'message'       => "Đã cập nhật bản thảo hợp đồng {$norm['so_hop_dong']} ({$targetStatus}).",
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 400, 'reason' => 'update_draft_error', 'message' => 'Không thể cập nhật bản thảo hợp đồng (có thể trùng Số hợp đồng).'];
    }
}

/**
 * [BC162] Gia hạn có kiểm soát: tạo BẢN THẢO MỚI (ban_thao) từ hợp đồng đã xác minh hoặc hết hiệu lực
 * với kỳ hạn mới kế tiếp.
 * TUYỆT ĐỐI KHÔNG tự ký thay đối tác, KHÔNG tự xác minh hiệu lực, KHÔNG sửa bảng DOITAC.
 */
function createPartnerContractRenewalDraft(
    PDO $db,
    int $actorId,
    string $actorRole,
    int $sourceContractId,
    array $overrides = [],
    ?string $referenceToday = null
): array {
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới được tạo bản thảo gia hạn hợp đồng.'];
    }
    if ($sourceContractId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã hợp đồng gốc cần gia hạn không hợp lệ.'];
    }

    $tz    = new DateTimeZone('Asia/Ho_Chi_Minh');
    $today = ($referenceToday !== null && parseStrictContractIsoDate($referenceToday) !== null)
        ? trim($referenceToday)
        : (new DateTimeImmutable('now', $tz))->format('Y-m-d');

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $sourceContractId]);
        $src = $st->fetch(PDO::FETCH_ASSOC);
        if (!$src) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hợp đồng gốc để tạo bản thảo gia hạn.'];
        }

        $srcStatus = (string)$src['Trang_Thai_Hop_Dong'];
        if (!in_array($srcStatus, ['da_xac_minh', 'het_hieu_luc'], true)) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => 'source_contract_not_renewable',
                'message'     => 'Chỉ tạo được bản thảo gia hạn từ hợp đồng đã xác minh hiệu lực hoặc đã hết hiệu lực.',
            ];
        }

        $srcEndDt = parseStrictContractIsoDate((string)$src['Ngay_Ket_Thuc']);
        $todayDt  = parseStrictContractIsoDate($today) ?: new DateTimeImmutable('today', $tz);
        if (!$srcEndDt) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 400, 'message' => 'Ngày kết thúc của hợp đồng gốc không hợp lệ.'];
        }

        $nextAfterSrcEnd = $srcEndDt->modify('+1 day');
        $defaultStartDt  = ($nextAfterSrcEnd > $todayDt) ? $nextAfterSrcEnd : $todayDt;
        $defaultEndDt    = $defaultStartDt->modify('+1 year')->modify('-1 day');

        $newStart = trim((string)($overrides['ngay_bat_dau'] ?? $defaultStartDt->format('Y-m-d')));
        $newEnd   = trim((string)($overrides['ngay_ket_thuc'] ?? $defaultEndDt->format('Y-m-d')));
        $effOpt   = array_key_exists('ngay_hieu_luc', $overrides) ? trim((string)$overrides['ngay_hieu_luc']) : null;

        $dateVal = validateContractDateRange($newStart, $newEnd, $effOpt);
        if (empty($dateVal['ok'])) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => (int)($dateVal['http_status'] ?? 400),
                'reason'      => $dateVal['reason'] ?? 'invalid_renewal_dates',
                'message'     => $dateVal['message'] ?? 'Kỳ hạn gia hạn không hợp lệ.',
            ];
        }
        if ($dateVal['ngay_ket_thuc'] <= (string)$src['Ngay_Ket_Thuc']) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => 400,
                'reason'      => 'renewal_must_extend_end_date',
                'message'     => 'Ngày kết thúc của bản thảo gia hạn phải lớn hơn ngày kết thúc hợp đồng gốc (' . $src['Ngay_Ket_Thuc'] . ').',
            ];
        }

        $newSoHopDong = trim((string)($overrides['so_hop_dong'] ?? ''));
        if ($newSoHopDong === '') {
            $newSoHopDong = 'HD-BO-GH-' . str_replace('-', '', $today) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        }

        $newRate = array_key_exists('ty_le_hoa_hong', $overrides)
            ? trim((string)$overrides['ty_le_hoa_hong'])
            : (string)$src['Ty_Le_Hoa_Hong'];
        if (!is_numeric($newRate) || (float)$newRate < CONTRACT_COMMISSION_MIN_PCT || (float)$newRate > CONTRACT_COMMISSION_MAX_PCT) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 400, 'reason' => 'invalid_commission_rate', 'message' => 'Tỷ lệ hoa hồng bản thảo gia hạn phải lớn hơn 0% và không vượt quá 50%.'];
        }
        $newRateVal = round((float)$newRate, 2);

        $renewalNote = sprintf(
            '[Gia hạn từ hợp đồng %s (%s → %s) — Bản thảo chờ rà soát, đối tác ký và Admin xác minh]',
            (string)$src['So_Hop_Dong'],
            (string)$src['Ngay_Bat_Dau'],
            (string)$src['Ngay_Ket_Thuc']
        );
        $baseClause = trim((string)($overrides['dieu_khoan_bo_sung'] ?? ($src['Dieu_Khoan_Bo_Sung'] ?? '')));
        $finalClause = ($baseClause !== '' && strpos($baseClause, (string)$src['So_Hop_Dong']) === false)
            ? ($baseClause . "\n" . $renewalNote)
            : ($baseClause !== '' ? $baseClause : $renewalNote);

        $snapHash = buildContractSnapshotHash([
            'So_Hop_Dong'             => $newSoHopDong,
            'Ten_Phap_Nhan'           => (string)$src['Ten_Phap_Nhan'],
            'Ma_So_Thue'              => (string)($src['Ma_So_Thue'] ?? ''),
            'Ten_Khach_San'           => (string)$src['Ten_Khach_San'],
            'Ty_Le_Hoa_Hong'          => $newRateVal,
            'Chinh_Sach_Thanh_Toan'   => (string)$src['Chinh_Sach_Thanh_Toan'],
            'Chinh_Sach_Huy_Mac_Dinh' => (string)$src['Chinh_Sach_Huy_Mac_Dinh'],
            'Ngay_Bat_Dau'            => $dateVal['ngay_bat_dau'],
            'Ngay_Ket_Thuc'           => $dateVal['ngay_ket_thuc'],
            'Dieu_Khoan_Bo_Sung'      => $finalClause,
        ]);

        // BẮT BUỘC khởi tạo ở trạng thái 'ban_thao' với chữ ký đối tác & xác minh Admin = NULL
        $ins = $db->prepare("
            INSERT INTO HOP_DONG_DOI_TAC (
                Ma_Yeu_Cau, Ma_Doi_Tac, Ma_Khach_San, So_Hop_Dong,
                Ten_Phap_Nhan, Ma_So_Thue, Ten_Nguoi_Dai_Dien, Chuc_Vu_Dai_Dien,
                Email_Doi_Tac, So_Dien_Thoai, Ten_Khach_San, Dia_Chi_Khach_San,
                Ty_Le_Hoa_Hong, Chinh_Sach_Thanh_Toan, Chinh_Sach_Huy_Mac_Dinh,
                Ngay_Bat_Dau, Ngay_Ket_Thuc, Dieu_Khoan_Bo_Sung,
                Trang_Thai_Hop_Dong, Nguoi_Soan, Ngay_Soan,
                Nguoi_Ky_Doi_Tac, Ten_Nguoi_Ky_Doi_Tac, Ngay_Doi_Tac_Ky, Ip_Doi_Tac_Ky,
                Nguoi_Xac_Minh, Ngay_Xac_Minh, Noi_Dung_Snapshot_Hash
            ) VALUES (
                :myc, :mdt, :mks, :so_hd,
                :tpn, :mst, :tdd, :cv,
                :em, :sdt, :tks, :dcks,
                :hh, :cstt, :csh,
                :nbd, :nkt, :dkbs,
                'ban_thao', :ns, NOW(),
                NULL, NULL, NULL, NULL,
                NULL, NULL, :hash
            )
        ");
        $ins->execute([
            ':myc'   => $src['Ma_Yeu_Cau'],
            ':mdt'   => $src['Ma_Doi_Tac'],
            ':mks'   => $src['Ma_Khach_San'],
            ':so_hd' => mb_substr($newSoHopDong, 0, 80, 'UTF-8'),
            ':tpn'   => $src['Ten_Phap_Nhan'],
            ':mst'   => $src['Ma_So_Thue'],
            ':tdd'   => $src['Ten_Nguoi_Dai_Dien'],
            ':cv'    => $src['Chuc_Vu_Dai_Dien'],
            ':em'    => $src['Email_Doi_Tac'],
            ':sdt'   => $src['So_Dien_Thoai'],
            ':tks'   => $src['Ten_Khach_San'],
            ':dcks'  => $src['Dia_Chi_Khach_San'],
            ':hh'    => $newRateVal,
            ':cstt'  => $src['Chinh_Sach_Thanh_Toan'],
            ':csh'   => $src['Chinh_Sach_Huy_Mac_Dinh'],
            ':nbd'   => $dateVal['ngay_bat_dau'],
            ':nkt'   => $dateVal['ngay_ket_thuc'],
            ':dkbs'  => $finalClause,
            ':ns'    => $actorId,
            ':hash'  => $snapHash,
        ]);
        $renewalId = (int)$db->lastInsertId();

        logPartnerContractAudit($db, [
            'ma_khach_san'     => (int)($src['Ma_Khach_San'] ?? 0),
            'ma_doi_tac'       => $src['Ma_Doi_Tac'],
            'hanh_dong'        => 'contract_renewal_draft_created',
            'trang_thai_truoc' => $srcStatus,
            'trang_thai_sau'   => 'ban_thao',
            'so_hop_dong'      => $newSoHopDong,
            'can_cu'           => "Gia hạn từ {$src['So_Hop_Dong']} sang kỳ {$dateVal['ngay_bat_dau']}..{$dateVal['ngay_ket_thuc']}",
            'nguoi_thuc_hien'  => $actorId,
            'vai_tro'          => $actorRole,
            'ghi_chu'          => "Bản thảo gia hạn #{$renewalId} từ HĐ #{$sourceContractId} (chưa gửi, chưa ký, chưa xác minh)",
        ]);

        if ($startedTx) {
            $db->commit();
        }
        $fmtStartVn = date('d/m/Y', strtotime($dateVal['ngay_bat_dau']));
        $fmtEndVn   = date('d/m/Y', strtotime($dateVal['ngay_ket_thuc']));
        return [
            'success'            => true,
            'http_status'        => 200,
            'contract_id'        => $renewalId,
            'source_contract_id' => $sourceContractId,
            'so_hop_dong'        => $newSoHopDong,
            'status'             => 'ban_thao',
            'ngay_bat_dau'       => $dateVal['ngay_bat_dau'],
            'ngay_ket_thuc'      => $dateVal['ngay_ket_thuc'],
            'snapshot_hash'      => $snapHash,
            'message'            => "Đã tạo bản thảo gia hạn {$newSoHopDong} ({$fmtStartVn} → {$fmtEndVn}) ở trạng thái Bản thảo. Vui lòng rà soát trước khi gửi đối tác ký.",
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi tạo bản thảo gia hạn hợp đồng.'];
    }
}

function sendPartnerContractToSign(PDO $db, int $actorId, string $actorRole, int $contractId, ?string $referenceToday = null): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới được gửi hợp đồng cho đối tác.'];
    }
    if ($contractId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã hợp đồng không hợp lệ.'];
    }

    $today = ($referenceToday !== null && parseStrictContractIsoDate($referenceToday) !== null)
        ? trim($referenceToday)
        : (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $contractId]);
        $hd = $st->fetch(PDO::FETCH_ASSOC);
        if (!$hd) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hợp đồng.'];
        }
        if ((string)$hd['Trang_Thai_Hop_Dong'] !== 'ban_thao') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ gửi được hợp đồng đang ở trạng thái Bản thảo.'];
        }
        if (isInternalThesisContractDraft($hd)) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => 'internal_thesis_draft_cannot_send_commercial',
                'message'     => 'Bản thảo nội bộ đồ án (' . CONTRACT_INTERNAL_THESIS_TAG . ') chỉ phục vụ quản trị/kiểm thử nội bộ — không được gửi vào luồng ký kết thương mại.',
            ];
        }
        if ((string)($hd['Ngay_Ket_Thuc'] ?? '') < $today) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'contract_already_expired', 'message' => 'Bản thảo hợp đồng đã quá ngày kết thúc hiệu lực. Vui lòng chỉnh sửa ngày trước khi gửi đối tác.'];
        }
        $storedHash = trim((string)($hd['Noi_Dung_Snapshot_Hash'] ?? ''));
        if ($storedHash !== '' && !hash_equals($storedHash, buildContractSnapshotHash($hd))) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'snapshot_hash_mismatch', 'message' => 'Mã kiểm chứng toàn vẹn SHA-256 của bản thảo không khớp. Vui lòng rà soát lại trước khi gửi.'];
        }

        $upd = $db->prepare("UPDATE HOP_DONG_DOI_TAC SET Trang_Thai_Hop_Dong = 'cho_doi_tac_ky', Ngay_Cap_Nhat = NOW() WHERE Ma_Hop_Dong = :id AND Trang_Thai_Hop_Dong = 'ban_thao'");
        $upd->execute([':id' => $contractId]);
        if ($upd->rowCount() !== 1) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Trạng thái hợp đồng đã thay đổi trước đó.'];
        }

        logPartnerContractAudit($db, [
            'ma_khach_san'     => (int)($hd['Ma_Khach_San'] ?? 0),
            'ma_doi_tac'       => $hd['Ma_Doi_Tac'],
            'hanh_dong'        => 'contract_sent_to_partner',
            'trang_thai_truoc' => 'ban_thao',
            'trang_thai_sau'   => 'cho_doi_tac_ky',
            'so_hop_dong'      => (string)$hd['So_Hop_Dong'],
            'can_cu'           => "Gửi đối tác {$hd['Email_Doi_Tac']} chấp thuận",
            'nguoi_thuc_hien'  => $actorId,
            'vai_tro'          => $actorRole,
            'ghi_chu'          => "HĐ #{$contractId} chuyển sang Chờ đối tác ký kết",
        ]);

        if ($startedTx) $db->commit();
        return ['success' => true, 'http_status' => 200, 'message' => "Đã gửi hợp đồng {$hd['So_Hop_Dong']} sang trạng thái Chờ đối tác ký kết."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi gửi hợp đồng cho đối tác.'];
    }
}

function partnerSignContract(PDO $db, int $partnerUserId, string $partnerRole, string $partnerEmail, int $contractId, string $signerName, string $clientIp = '', ?string $referenceToday = null): array
{
    if ($partnerUserId <= 0 || !in_array($partnerRole, ['hotel_admin', 'doi_tac', 'customer'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Quản trị viên không được tự ký thay cho Đối tác (chống giả mạo chữ ký).'];
    }
    $signerName = trim($signerName);
    if ($signerName === '' || mb_strlen($signerName, 'UTF-8') < 3) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập đầy đủ họ tên người đại diện ký kết.'];
    }

    $today = ($referenceToday !== null && parseStrictContractIsoDate($referenceToday) !== null)
        ? trim($referenceToday)
        : (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $contractId]);
        $hd = $st->fetch(PDO::FETCH_ASSOC);
        if (!$hd) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hợp đồng.'];
        }
        if ((string)$hd['Trang_Thai_Hop_Dong'] !== 'cho_doi_tac_ky') {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Hợp đồng không ở trạng thái Chờ đối tác chấp thuận / ký.'];
        }
        if ((string)($hd['Ngay_Ket_Thuc'] ?? '') < $today) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'contract_already_expired', 'message' => 'Hợp đồng đã quá ngày kết thúc hiệu lực, không thể ký kết. Vui lòng liên hệ Quản trị viên để lập bản thảo mới.'];
        }

        // Kiểm tra quyền đối tác sở hữu email, Ma_Doi_Tac hoặc được phân công quản lý Ma_Khach_San (PHANCONG_ADMIN_KHACHSAN)
        $ownsByEmail = $partnerEmail !== '' && strcasecmp((string)$hd['Email_Doi_Tac'], $partnerEmail) === 0;
        $ownsByPartner = false;
        if (!empty($hd['Ma_Doi_Tac'])) {
            $stDt = $db->prepare('SELECT Ma_Nguoi_Dung FROM DOITAC WHERE Ma_Doi_Tac = :dt LIMIT 1');
            $stDt->execute([':dt' => (int)$hd['Ma_Doi_Tac']]);
            $ownsByPartner = ((int)$stDt->fetchColumn() === $partnerUserId);
        }
        $ownsByAssignedHotel = false;
        if ($partnerRole === 'hotel_admin' && !empty($hd['Ma_Khach_San'])) {
            $stAs = $db->prepare('SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid LIMIT 1');
            $stAs->execute([':uid' => $partnerUserId, ':hid' => (int)$hd['Ma_Khach_San']]);
            $ownsByAssignedHotel = (bool)$stAs->fetchColumn();
        }
        if (!$ownsByEmail && !$ownsByPartner && !$ownsByAssignedHotel) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không phải đối tác đại diện hoặc quản trị khách sạn được phân công của hợp đồng này.'];
        }

        $storedHash = trim((string)($hd['Noi_Dung_Snapshot_Hash'] ?? ''));
        if ($storedHash !== '' && !hash_equals($storedHash, buildContractSnapshotHash($hd))) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Mã kiểm chứng nội dung hợp đồng (SHA-256) không khớp. Vui lòng liên hệ Quản trị viên kiểm tra trước khi ký.'];
        }

        $upd = $db->prepare("
            UPDATE HOP_DONG_DOI_TAC
            SET Trang_Thai_Hop_Dong = 'doi_tac_da_chap_thuan',
                Nguoi_Ky_Doi_Tac    = :uid,
                Ten_Nguoi_Ky_Doi_Tac = :sname,
                Ngay_Doi_Tac_Ky     = NOW(),
                Ip_Doi_Tac_Ky       = :ip
            WHERE Ma_Hop_Dong = :id AND Trang_Thai_Hop_Dong = 'cho_doi_tac_ky'
        ");
        $upd->execute([
            ':uid'   => $partnerUserId,
            ':sname' => mb_substr($signerName, 0, 150, 'UTF-8'),
            ':ip'    => mb_substr($clientIp, 0, 45, 'UTF-8'),
            ':id'    => $contractId,
        ]);
        if ($upd->rowCount() !== 1) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Hợp đồng đã được ký kết trước đó (chống thao tác lặp).'];
        }

        logPartnerContractAudit($db, [
            'ma_khach_san'     => (int)($hd['Ma_Khach_San'] ?? 0),
            'ma_doi_tac'       => $hd['Ma_Doi_Tac'],
            'hanh_dong'        => 'contract_partner_signed',
            'trang_thai_truoc' => 'cho_doi_tac_ky',
            'trang_thai_sau'   => 'doi_tac_da_chap_thuan',
            'so_hop_dong'      => (string)$hd['So_Hop_Dong'],
            'can_cu'           => "Đối tác ký điện tử: {$signerName}",
            'nguoi_thuc_hien'  => $partnerUserId,
            'vai_tro'          => $partnerRole,
            'ghi_chu'          => "HĐ #{$contractId} đã ký bởi {$signerName}" . ($clientIp !== '' ? " (IP: {$clientIp})" : ''),
        ]);

        if ($startedTx) $db->commit();
        return ['success' => true, 'http_status' => 200, 'message' => "Đối tác {$signerName} đã chấp thuận & ký kết hợp đồng {$hd['So_Hop_Dong']}. Chờ Admin xác minh hiệu lực."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi ký kết hợp đồng.'];
    }
}

function adminVerifySignedContract(PDO $db, int $adminId, string $adminRole, int $contractId, array $options = []): array
{
    if ($adminId <= 0 || !in_array($adminRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên mới được xác minh hiệu lực hợp đồng.'];
    }

    $refToday = isset($options['reference_today']) ? (string)$options['reference_today'] : null;
    $today = ($refToday !== null && parseStrictContractIsoDate($refToday) !== null)
        ? trim($refToday)
        : (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
    $requireVerifiedDocs = !empty($options['require_verified_docs']);

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $contractId]);
        $hd = $st->fetch(PDO::FETCH_ASSOC);
        if (!$hd) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hợp đồng.'];
        }
        if ((string)$hd['Trang_Thai_Hop_Dong'] !== 'doi_tac_da_chap_thuan' || empty($hd['Ngay_Doi_Tac_Ky'])) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Không thể xác minh khi Đối tác chưa chấp thuận & ký kết hợp đồng (chống giả mạo xác nhận pháp lý).'];
        }
        if (isInternalThesisContractDraft($hd)) {
            if ($startedTx) $db->rollBack();
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => 'internal_thesis_draft_commercial_activation_blocked',
                'message'     => 'Bản thảo nội bộ đồ án (' . CONTRACT_INTERNAL_THESIS_TAG . ') tuyệt đối không được xác minh kích hoạt hợp đồng thương mại hoặc cập nhật DOITAC.Trang_Thai_Xac_Minh.',
            ];
        }
        if ((string)($hd['Ngay_Ket_Thuc'] ?? '') < $today) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'reason' => 'contract_already_expired', 'message' => 'Hợp đồng đã quá ngày kết thúc hiệu lực (' . $hd['Ngay_Ket_Thuc'] . '), không thể xác minh hiệu lực.'];
        }
        $storedHash = trim((string)($hd['Noi_Dung_Snapshot_Hash'] ?? ''));
        if ($storedHash !== '' && !hash_equals($storedHash, buildContractSnapshotHash($hd))) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Nội dung hợp đồng đã bị sai lệch so với mã kiểm chứng SHA-256 ban đầu.'];
        }

        $docSummary = getContractSupportingDocumentSummary(
            $db,
            !empty($hd['Ma_Khach_San']) ? (int)$hd['Ma_Khach_San'] : null,
            !empty($hd['Ma_Doi_Tac']) ? (int)$hd['Ma_Doi_Tac'] : null,
            !empty($hd['Ma_Yeu_Cau']) ? (int)$hd['Ma_Yeu_Cau'] : null
        );
        if ($requireVerifiedDocs && empty($docSummary['has_verified_docs'])) {
            if ($startedTx) $db->rollBack();
            return [
                'success'               => false,
                'http_status'           => 409,
                'reason'                => 'missing_verified_partner_documents',
                'document_verification' => $docSummary,
                'message'               => 'Chưa có tài liệu pháp lý đối tác đã thẩm định — không thể hoàn tất xác minh khi bật chế độ kiểm chứng tài liệu bắt buộc.',
            ];
        }

        $upd = $db->prepare("
            UPDATE HOP_DONG_DOI_TAC
            SET Trang_Thai_Hop_Dong = 'da_xac_minh',
                Nguoi_Xac_Minh      = :aid,
                Ngay_Xac_Minh       = NOW()
            WHERE Ma_Hop_Dong = :id AND Trang_Thai_Hop_Dong = 'doi_tac_da_chap_thuan'
        ");
        $upd->execute([':aid' => $adminId, ':id' => $contractId]);
        if ($upd->rowCount() !== 1) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Hợp đồng đã được xác minh trước đó.'];
        }

        if (!empty($hd['Ma_Doi_Tac'])) {
            $db->prepare("
                UPDATE DOITAC
                SET So_Hop_Dong = :so_hd,
                    Hieu_Luc_Tu = :tu,
                    Hieu_Luc_Den = :den,
                    Trang_Thai_Xac_Minh = 'da_xac_minh',
                    Can_Cu_Hop_Tac = :cc,
                    Nguoi_Duyet = :aid,
                    Ngay_Duyet = NOW()
                WHERE Ma_Doi_Tac = :dt
            ")->execute([
                ':so_hd' => $hd['So_Hop_Dong'],
                ':tu'    => $hd['Ngay_Bat_Dau'],
                ':den'   => $hd['Ngay_Ket_Thuc'],
                ':cc'    => 'Hợp đồng điện tử đã đối tác ký & Admin xác minh: ' . $hd['So_Hop_Dong'],
                ':aid'   => $adminId,
                ':dt'    => (int)$hd['Ma_Doi_Tac'],
            ]);
        }

        $rateConfigured = false;
        if (!empty($hd['Ma_Khach_San'])) {
            $stRate = $db->prepare("SELECT 1 FROM CAU_HINH_HOA_HONG WHERE Ma_Khach_San = :hid AND Trang_Thai = 'active' LIMIT 1");
            $stRate->execute([':hid' => (int)$hd['Ma_Khach_San']]);
            $rateConfigured = (bool)$stRate->fetchColumn();
        }

        logPartnerContractAudit($db, [
            'ma_khach_san'     => (int)($hd['Ma_Khach_San'] ?? 0),
            'ma_doi_tac'       => $hd['Ma_Doi_Tac'],
            'hanh_dong'        => 'contract_admin_verified',
            'trang_thai_truoc' => 'doi_tac_da_chap_thuan',
            'trang_thai_sau'   => 'da_xac_minh',
            'so_hop_dong'      => (string)$hd['So_Hop_Dong'],
            'can_cu'           => "Kỳ hạn {$hd['Ngay_Bat_Dau']}..{$hd['Ngay_Ket_Thuc']} · Tài liệu thẩm định: {$docSummary['verified_real_docs']}",
            'nguoi_thuc_hien'  => $adminId,
            'vai_tro'          => $adminRole,
            'ghi_chu'          => "Admin #{$adminId} xác minh hiệu lực HĐ #{$contractId} (chưa tự mở bán thương mại nếu thiếu bước 6)",
        ]);

        if ($startedTx) $db->commit();
        $hints = [];
        if (!$rateConfigured && !empty($hd['Ma_Khach_San'])) {
            $hints[] = 'cần cấu hình tỷ lệ hoa hồng tương ứng (' . number_format((float)$hd['Ty_Le_Hoa_Hong'], 1) . '%) tại mục Quản lý Hoa hồng';
        }
        if (empty($docSummary['has_verified_docs'])) {
            $hints[] = 'chưa có tài liệu pháp lý đối tác đã thẩm định nên chưa tự kích hoạt mở bán thương mại Bước 6';
        }
        $hintStr = !empty($hints) ? (' Lưu ý: ' . implode('; ', $hints) . '.') : '';
        return [
            'success'                    => true,
            'http_status'                => 200,
            'commission_rate_configured' => $rateConfigured,
            'document_verification'      => $docSummary,
            'message'                    => "Đã xác minh hiệu lực hợp đồng {$hd['So_Hop_Dong']}.{$hintStr}",
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi khi xác minh hợp đồng.'];
    }
}

/**
 * [BC162] Từ chối / Hủy bỏ hợp đồng chưa xác minh hiệu lực (ghi audit log đầy đủ).
 */
function rejectOrCancelPartnerContract(PDO $db, int $actorId, string $actorRole, int $contractId, string $reason = ''): array
{
    if ($actorId <= 0 || !in_array($actorRole, ['admin', 'super_admin', 'operator'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên hoặc Nhân viên vận hành mới được hủy bản thảo/hợp đồng chờ xử lý.'];
    }
    if ($contractId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã hợp đồng không hợp lệ.'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $contractId]);
        $hd = $st->fetch(PDO::FETCH_ASSOC);
        if (!$hd) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy hợp đồng.'];
        }
        $oldSt = (string)$hd['Trang_Thai_Hop_Dong'];
        if (!in_array($oldSt, ['ban_thao', 'cho_doi_tac_ky', 'doi_tac_da_chap_thuan'], true)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Không thể hủy hợp đồng đã xác minh hiệu lực, đã từ chối hoặc đã hết hiệu lực.'];
        }
        if ($oldSt === 'doi_tac_da_chap_thuan' && !in_array($actorRole, ['admin', 'super_admin'], true)) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Admin Tổng mới có quyền từ chối hợp đồng đối tác đã ký.'];
        }

        $upd = $db->prepare("UPDATE HOP_DONG_DOI_TAC SET Trang_Thai_Hop_Dong = 'tu_choi', Ngay_Cap_Nhat = NOW() WHERE Ma_Hop_Dong = :id AND Trang_Thai_Hop_Dong = :old");
        $upd->execute([':id' => $contractId, ':old' => $oldSt]);
        if ($upd->rowCount() !== 1) {
            if ($startedTx) $db->rollBack();
            return ['success' => false, 'http_status' => 409, 'message' => 'Trạng thái hợp đồng đã thay đổi trước đó.'];
        }

        logPartnerContractAudit($db, [
            'ma_khach_san'     => (int)($hd['Ma_Khach_San'] ?? 0),
            'ma_doi_tac'       => $hd['Ma_Doi_Tac'],
            'hanh_dong'        => 'contract_rejected',
            'trang_thai_truoc' => $oldSt,
            'trang_thai_sau'   => 'tu_choi',
            'so_hop_dong'      => (string)$hd['So_Hop_Dong'],
            'can_cu'           => $reason !== '' ? $reason : 'Từ chối / Hủy bỏ hợp đồng trước khi kích hoạt',
            'nguoi_thuc_hien'  => $actorId,
            'vai_tro'          => $actorRole,
            'ghi_chu'          => "Hủy HĐ #{$contractId} từ trạng thái {$oldSt}",
        ]);

        if ($startedTx) $db->commit();
        return ['success' => true, 'http_status' => 200, 'message' => "Đã chuyển hợp đồng {$hd['So_Hop_Dong']} sang trạng thái Từ chối / Hủy bỏ."];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi hủy hợp đồng.'];
    }
}
