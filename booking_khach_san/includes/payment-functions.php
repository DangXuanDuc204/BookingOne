<?php
/**
 * includes/payment-functions.php
 * Chuẩn hóa trạng thái thanh toán đặt phòng (DATPHONG.Trang_Thai_Thanh_Toan)
 * và giao dịch thanh toán (THANHTOAN.Cong_Thanh_Toan, THANHTOAN.Trang_Thai).
 *
 * Quy ước ENUM chuẩn trong MySQL:
 * - DATPHONG.Trang_Thai_Thanh_Toan:
 *     'chua_thanh_toan', 'cho_xac_nhan_coc', 'dat_coc', 'da_thanh_toan', 'that_bai', 'hoan_tien'
 * - THANHTOAN.Cong_Thanh_Toan:
 *     'cash', 'bank_transfer', 'momo', 'vnpay'
 * - THANHTOAN.Trang_Thai:
 *     'cho_thanh_toan', 'thanh_cong', 'that_bai', 'hoan_tien'
 */

const VALID_BOOKING_PAYMENT_STATUSES = [
    'chua_thanh_toan',
    'cho_xac_nhan_coc',
    'dat_coc',
    'da_thanh_toan',
    'that_bai',
    'hoan_tien',
];

const VALID_TRANSACTION_STATUSES = [
    'cho_thanh_toan',
    'thanh_cong',
    'that_bai',
    'hoan_tien',
];

const VALID_PAYMENT_GATEWAYS = [
    'cash',
    'bank_transfer',
    'momo',
    'vnpay',
];

/**
 * Kiểm tra trạng thái thanh toán của DATPHONG có hợp lệ theo ENUM MySQL hay không.
 */
function isValidBookingPaymentStatus(string $status): bool
{
    return in_array($status, VALID_BOOKING_PAYMENT_STATUSES, true);
}

/**
 * Chuẩn hóa thông tin trạng thái thanh toán cũ/mới để hiển thị đồng bộ trên toàn website.
 */
function getBookingPaymentStatusMeta(string $status, ?array $datPhong = null): array
{
    $depSuffix = '';
    $isDepositOrder = false;
    if (is_array($datPhong)) {
        $polMode = (string)($datPhong['Chinh_Sach_Coc_Ap_Dung'] ?? '');
        $polPct  = isset($datPhong['Ty_Le_Coc_Ap_Dung']) && $datPhong['Ty_Le_Coc_Ap_Dung'] !== null
            ? rtrim(rtrim(number_format((float)$datPhong['Ty_Le_Coc_Ap_Dung'], 2, '.', ''), '0'), '.') . '%'
            : '';
        if ($polMode === 'deposit_percent') {
            $isDepositOrder = true;
            $depSuffix = $polPct !== '' ? (' (' . $polPct . ')') : '';
        } elseif ($polMode === 'deposit_fixed') {
            $isDepositOrder = true;
            $depSuffix = ' (cọc cố định)';
        } elseif ($polMode === '') {
            $depSuffix = ' 30%';
        }
    } else {
        $depSuffix = '';
    }

    return match ($status) {
        'chua_thanh_toan', 'unpaid' => [
            'code'  => 'chua_thanh_toan',
            'label' => $isDepositOrder ? ('Chưa đặt cọc' . $depSuffix) : 'Chưa thanh toán',
            'class' => 'status--pending',
            'icon'  => 'fa-clock',
        ],
        'cho_xac_nhan_coc', 'deposit_pending' => [
            'code'  => 'cho_xac_nhan_coc',
            'label' => 'Chưa đặt cọc' . $depSuffix,
            'class' => 'status--pending',
            'icon'  => 'fa-hourglass-half',
        ],
        'dat_coc', 'deposit_paid' => [
            'code'  => 'dat_coc',
            'label' => 'Đã đặt cọc' . $depSuffix,
            'class' => 'status--confirmed',
            'icon'  => 'fa-hand-holding-dollar',
        ],
        'da_thanh_toan', 'paid' => [
            'code'  => 'da_thanh_toan',
            'label' => 'Đã thanh toán đủ',
            'class' => 'status--done',
            'icon'  => 'fa-circle-check',
        ],
        'that_bai' => [
            'code'  => 'that_bai',
            'label' => $isDepositOrder ? ('Chưa đặt cọc' . $depSuffix) : 'Thanh toán thất bại',
            'class' => $isDepositOrder ? 'status--pending' : 'status--cancelled',
            'icon'  => 'fa-circle-xmark',
        ],
        'hoan_tien', 'refunded' => [
            'code'  => 'hoan_tien',
            'label' => 'Đã hoàn tiền',
            'class' => 'status--cancelled',
            'icon'  => 'fa-rotate-left',
        ],
        default => [
            'code'  => 'chua_thanh_toan',
            'label' => 'Chưa thanh toán',
            'class' => 'status--pending',
            'icon'  => 'fa-clock',
        ],
    };
}

function getConfirmedPaidAmount(PDO $db, int $bookingId): float
{
    if ($bookingId <= 0) {
        return 0.0;
    }
    $st = $db->prepare("SELECT COALESCE(SUM(So_Tien), 0) FROM THANHTOAN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'thanh_cong'");
    $st->execute([':id' => $bookingId]);
    return round(max(0.0, (float)$st->fetchColumn()), 2);
}

/**
 * Tổng số tiền đã hoàn thực tế (HOANTIEN.Trang_Thai = 'da_hoan_tien') của đơn đặt phòng.
 */
function getCompletedRefundedSum(PDO $db, int $bookingId): float
{
    if ($bookingId <= 0) {
        return 0.0;
    }
    $st = $db->prepare("SELECT COALESCE(SUM(So_Tien_Hoan_Thuc_Te), 0) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'da_hoan_tien'");
    $st->execute([':id' => $bookingId]);
    return round(max(0.0, (float)$st->fetchColumn()), 2);
}

/**
 * Tổng hợp các khoản hoàn tiền đã hoàn tất (HOANTIEN.Trang_Thai = 'da_hoan_tien') phân loại theo tác động công nợ.
 */
function getRefundObligationSummary(PDO $db, int $bookingId): array
{
    $summary = [
        'total_refunded'    => 0.0,
        'giam_nghia_vu'     => 0.0, // boi_thuong_uu_dai: giảm nghĩa vụ phải thu của khách
        'huy_don'           => 0.0,
        'giam_gia_doi_ngay' => 0.0,
        'hoan_coc'          => 0.0,
        'thu_thua'          => 0.0,
    ];
    if ($bookingId <= 0) {
        return $summary;
    }

    $st = $db->prepare("
        SELECT Loai_Hoan_Tien, COALESCE(SUM(So_Tien_Hoan_Thuc_Te), 0) AS tong
        FROM   HOANTIEN
        WHERE  Ma_Dat_Phong = :id AND Trang_Thai = 'da_hoan_tien'
        GROUP  BY Loai_Hoan_Tien
    ");
    $st->execute([':id' => $bookingId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $type = (string)($row['Loai_Hoan_Tien'] ?? 'boi_thuong_uu_dai');
        $amt  = round(max(0.0, (float)($row['tong'] ?? 0)), 2);
        $summary['total_refunded'] = round($summary['total_refunded'] + $amt, 2);
        if (array_key_exists($type, $summary)) {
            $summary[$type] = round($summary[$type] + $amt, 2);
        }
        if ($type === 'boi_thuong_uu_dai') {
            $summary['giam_nghia_vu'] = round($summary['giam_nghia_vu'] + $amt, 2);
        }
    }

    return $summary;
}

/**
 * Nhãn hiển thị loại hoàn tiền.
 */
function getRefundTypeLabel(string $type): string
{
    return match ($type) {
        'huy_don'           => 'Hoàn tiền hủy đơn',
        'giam_gia_doi_ngay' => 'Hoàn trả dư đổi ngày',
        'boi_thuong_uu_dai' => 'Bồi thường / Giảm trừ nghĩa vụ',
        'hoan_coc'          => 'Hoàn một phần cọc',
        'thu_thua'          => 'Hoàn tiền thu thừa / sai số',
        default             => 'Hoàn tiền khác',
    };
}

/**
 * Số tiền đã thanh toán ròng thực tế = Tổng thanh toán thành công - Tổng đã hoàn thực tế.
 */
function getNetPaidAmount(PDO $db, int $bookingId): float
{
    if ($bookingId <= 0) {
        return 0.0;
    }
    $paid     = getConfirmedPaidAmount($db, $bookingId);
    $refunded = getCompletedRefundedSum($db, $bookingId);
    return round(max(0.0, $paid - $refunded), 2);
}

/**
 * Tính phân tách công nợ rõ ràng (có phân biệt loại hoàn tiền):
 * - tong_phai_thanh_toan : Tổng giá trị đơn đặt phòng (DATPHONG.Tong_Tien)
 * - giam_nghia_vu_hoan   : Khoản hoàn bồi thường / ưu đãi làm giảm nghĩa vụ phải thu
 * - nghia_vu_phai_thu    : Giá trị nghĩa vụ khách thực sự phải trả sau điều chỉnh (0 nếu đơn đã hủy/hoàn toàn bộ)
 * - da_thanh_toan        : Số tiền thực sự đã thanh toán ròng (đã trả - đã hoàn)
 * - con_lai              : Số tiền còn thiếu khách phải thanh toán thêm
 * - tra_du               : Số tiền khách đã trả vượt nghĩa vụ phải thu
 */
function calculateBookingPaymentBreakdown(
    array $datPhong,
    ?array $latestTx = null,
    ?float $confirmedPaidSum = null,
    ?float $completedRefundedSum = null,
    ?array $refundSummary = null
): array {
    $tongPhaiTra   = round(max(0.0, (float)($datPhong['Tong_Tien'] ?? 0)), 2);
    $rawStatus     = (string)($datPhong['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan');
    $bookingStatus = (string)($datPhong['Trang_Thai_Dat_Phong'] ?? '');
    $meta          = getBookingPaymentStatusMeta($rawStatus, $datPhong);
    $code          = $meta['code'];
    $lockedDepMode = (string)($datPhong['Chinh_Sach_Coc_Ap_Dung'] ?? '');
    $lockedDepPct  = isset($datPhong['Ty_Le_Coc_Ap_Dung']) && $datPhong['Ty_Le_Coc_Ap_Dung'] !== null
        ? round((float)$datPhong['Ty_Le_Coc_Ap_Dung'], 2)
        : null;
    $soTienCanCoc  = (array_key_exists('So_Tien_Can_Coc', $datPhong) && $datPhong['So_Tien_Can_Coc'] !== null)
        ? round(max(0.0, min($tongPhaiTra, (float)$datPhong['So_Tien_Can_Coc'])), 2)
        : round($tongPhaiTra * 0.30);
    $soTienCoc30   = $soTienCanCoc;
    $depAsciiTag   = 'Dat coc';
    $depVnShort    = 'Đặt cọc';
    if ($lockedDepMode === 'deposit_percent' && $lockedDepPct !== null) {
        $pStr = rtrim(rtrim(number_format($lockedDepPct, 2, '.', ''), '0'), '.');
        $depAsciiTag = "Dat coc {$pStr}%";
        $depVnShort  = "Đặt cọc {$pStr}%";
    } elseif ($lockedDepMode === 'deposit_fixed') {
        $depAsciiTag = 'Dat coc co dinh';
        $depVnShort  = 'Đặt cọc cố định';
    } elseif ($lockedDepMode === 'prepay_100') {
        $depAsciiTag = 'Thanh toan truoc 100%';
        $depVnShort  = 'Thanh toán trước 100%';
    } elseif ($lockedDepMode === '') {
        $depAsciiTag = 'Dat coc 30%';
        $depVnShort  = 'Đặt cọc 30%';
    }

    $refunded = ($refundSummary !== null)
        ? round(max(0.0, (float)($refundSummary['total_refunded'] ?? 0)), 2)
        : (($completedRefundedSum !== null) ? round(max(0.0, $completedRefundedSum), 2) : 0.0);
    $giamNghiaVu = ($refundSummary !== null)
        ? round(max(0.0, (float)($refundSummary['giam_nghia_vu'] ?? 0)), 2)
        : 0.0;

    $daThanhToan = 0.0;
    if ($confirmedPaidSum !== null) {
        $netPaid     = round(max(0.0, $confirmedPaidSum - $refunded), 2);
        $daThanhToan = ($code === 'hoan_tien' && $netPaid <= 0.01) ? 0.0 : $netPaid;
    } else {
        if ($code === 'da_thanh_toan') {
            $daThanhToan = round(max(0.0, $tongPhaiTra - $giamNghiaVu), 2);
        } elseif ($code === 'dat_coc') {
            if ($latestTx && ($latestTx['Trang_Thai'] ?? '') === 'thanh_cong' && (float)($latestTx['So_Tien'] ?? 0) > 0) {
                $daThanhToan = round(max(0.0, (float)$latestTx['So_Tien'] - $refunded), 2);
            } else {
                $daThanhToan = $soTienCoc30;
            }
        } elseif ($code === 'hoan_tien') {
            $daThanhToan = 0.0;
        }
    }

    $isCancelledOrRefunded = ($bookingStatus === 'da_huy') || ($code === 'hoan_tien' && $daThanhToan <= 0.01);
    if ($isCancelledOrRefunded) {
        $nghiaVuPhaiThu = 0.0;
        $conLai         = 0.0;
        $traDu          = 0.0;
        $diffStatus     = 'settled';
        $diffLabel      = ($bookingStatus === 'da_huy') ? 'Đơn đã hủy — không phát sinh công nợ' : 'Đã hoàn tiền';
    } else {
        $nghiaVuPhaiThu = round(max(0.0, $tongPhaiTra - $giamNghiaVu), 2);
        $conLai         = round(max(0.0, $nghiaVuPhaiThu - $daThanhToan), 2);
        $traDu          = round(max(0.0, $daThanhToan - $nghiaVuPhaiThu), 2);

        $diffStatus = 'settled';
        if ($giamNghiaVu > 0.01) {
            $diffLabel = 'Đã cân bằng (sau giảm trừ bồi thường)';
        } elseif ($tongPhaiTra <= 0.01 && (float)($datPhong['So_Tien_Giam'] ?? 0) > 0.01) {
            $diffLabel = 'Đã cân bằng (đơn 0 ₫ qua mã giảm giá)';
        } else {
            $diffLabel = 'Đã cân bằng';
        }
        if ($traDu > 0.01) {
            $diffStatus = 'overpaid';
            $diffLabel  = 'Trả dư — chờ hoàn tiền chênh lệch';
        } elseif ($conLai > 0.01 && $daThanhToan > 0.01) {
            $diffStatus = 'underpaid';
            $diffLabel  = 'Còn thiếu — cần thanh toán bổ sung';
        } elseif ($conLai > 0.01) {
            $diffStatus = 'unpaid';
            $diffLabel  = 'Chưa thanh toán';
        }
    }

    return [
        'status'               => $code,
        'label'                => $meta['label'],
        'class'                => $meta['class'],
        'icon'                 => $meta['icon'],
        'tong_phai_thanh_toan' => $tongPhaiTra,
        'giam_nghia_vu_hoan'   => $giamNghiaVu,
        'nghia_vu_phai_thu'    => $nghiaVuPhaiThu,
        'da_thanh_toan'        => $daThanhToan,
        'da_thanh_toan_gop'    => $confirmedPaidSum !== null ? round(max(0.0, $confirmedPaidSum), 2) : $daThanhToan,
        'da_hoan_tien'         => $refunded,
        'con_lai'              => $conLai,
        'tra_du'               => $traDu,
        'so_tien_can_coc'      => $soTienCanCoc,
        'so_tien_coc_30'       => $soTienCoc30,
        'chinh_sach_coc'       => $lockedDepMode,
        'ty_le_coc'            => $lockedDepPct,
        'deposit_ascii_tag'    => $depAsciiTag,
        'deposit_vn_short'     => $depVnShort,
        'thoi_diem_con_lai'    => $datPhong['Thoi_Diem_Thanh_Toan_Con_Lai'] ?? null,
        'diff_status'          => $diffStatus,
        'diff_label'           => $diffLabel,
    ];
}

/**
 * Đồng bộ lại DATPHONG.Trang_Thai_Thanh_Toan dựa trên nghĩa vụ phải thu thực tế và số đã thanh toán ròng.
 * - Đơn đã hủy: không chuyển thành chưa thanh toán; chỉ chuyển 'hoan_tien' nếu đã hoàn hết tiền đã thu.
 * - Hoàn tiền bồi thường/ưu đãi làm giảm nghĩa vụ phải thu: giữ 'da_thanh_toan', không biến thành nợ khách phải trả lại.
 */
function syncBookingPaymentStatusAfterAmountChange(PDO $db, int $bookingId, float $newTotal, string $currentStatus, string $bookingStatus = ''): string
{
    if ($bookingStatus === '' && $bookingId > 0) {
        $stBs = $db->prepare('SELECT Trang_Thai_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
        $stBs->execute([':id' => $bookingId]);
        $bookingStatus = (string)($stBs->fetchColumn() ?: '');
    }

    $paid          = getConfirmedPaidAmount($db, $bookingId);
    $refundSummary = getRefundObligationSummary($db, $bookingId);
    $refunded      = $refundSummary['total_refunded'];
    $giamNghiaVu   = $refundSummary['giam_nghia_vu'];
    $netPaid       = round(max(0.0, $paid - $refunded), 2);
    $nghiaVu       = round(max(0.0, $newTotal - $giamNghiaVu), 2);

    if ($bookingStatus === 'da_huy') {
        if ($refunded > 0.01 && $netPaid <= 0.01) {
            $target = 'hoan_tien';
        } else {
            $target = $currentStatus;
        }
    } elseif ($currentStatus === 'hoan_tien' && $netPaid <= 0.01) {
        $target = 'hoan_tien';
    } elseif ($refunded > 0.01 && $netPaid <= 0.01) {
        $target = 'hoan_tien';
    } elseif ($nghiaVu <= 0.01) {
        $target = 'da_thanh_toan';
    } elseif ($nghiaVu > 0 && $netPaid + 0.01 >= $nghiaVu) {
        $target = 'da_thanh_toan';
    } elseif ($netPaid > 0.01) {
        $target = 'dat_coc';
    } elseif (in_array($currentStatus, ['cho_xac_nhan_coc', 'that_bai'], true)) {
        $target = $currentStatus;
    } else {
        $target = 'chua_thanh_toan';
    }

    if ($target !== $currentStatus) {
        $db->prepare("UPDATE DATPHONG SET Trang_Thai_Thanh_Toan = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id")
           ->execute([':st' => $target, ':id' => $bookingId]);
    }

    return $target;
}

/**
 * Nhãn hiển thị phương thức thanh toán từ THANHTOAN.Cong_Thanh_Toan.
 */
function getPaymentGatewayLabel(string $gateway, bool $forAdmin = false): string
{
    return match ($gateway) {
        'cash', 'pay_at_hotel'       => 'Thanh toán tại khách sạn',
        'bank_transfer', 'deposit_demo', 'full_payment_demo' => 'Chuyển khoản ngân hàng',
        'momo'                       => 'Ví MoMo',
        'vnpay'                      => $forAdmin ? 'VNPAY (Sandbox)' : 'Cổng thanh toán VNPAY',
        default                      => ($forAdmin && $gateway !== '') ? $gateway : ($gateway !== '' ? 'Phương thức khác' : 'Chưa xác định'),
    };
}

/**
 * Nhãn & CSS class đồng bộ cho trạng thái từng dòng giao dịch THANHTOAN.Trang_Thai.
 */
function getTransactionStatusMeta(string $txStatus): array
{
    return match ($txStatus) {
        'thanh_cong', 'success', 'paid' => [
            'code'  => 'thanh_cong',
            'label' => 'Thành công',
            'class' => 'status--done',
        ],
        'cho_thanh_toan', 'pending' => [
            'code'  => 'cho_thanh_toan',
            'label' => 'Chờ xác nhận thanh toán',
            'class' => 'status--pending',
        ],
        'that_bai', 'failed' => [
            'code'  => 'that_bai',
            'label' => 'Thất bại / Đã hủy',
            'class' => 'status--cancelled',
        ],
        'hoan_tien', 'refunded' => [
            'code'  => 'hoan_tien',
            'label' => 'Đã hoàn tiền',
            'class' => 'status--cancelled',
        ],
        default => [
            'code'  => $txStatus,
            'label' => 'Đang xử lý',
            'class' => 'status--pending',
        ],
    };
}

/**
 * Cập nhật trạng thái thanh toán hợp lệ cho đơn đặt phòng (chặn tuyệt đối giá trị sai ENUM).
 */
function updateBookingPaymentStatus(PDO $db, int $bookingId, string $newStatus, ?string $txStatus = null): array
{
    if ($bookingId <= 0) {
        return ['ok' => false, 'reason' => 'invalid_booking_id', 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }
    if (!isValidBookingPaymentStatus($newStatus)) {
        return ['ok' => false, 'reason' => 'invalid_payment_status', 'message' => 'Trạng thái thanh toán không hợp lệ.'];
    }
    if ($txStatus !== null && !in_array($txStatus, VALID_TRANSACTION_STATUSES, true)) {
        return ['ok' => false, 'reason' => 'invalid_transaction_status', 'message' => 'Trạng thái giao dịch không hợp lệ.'];
    }

    $stmt = $db->prepare('UPDATE DATPHONG SET Trang_Thai_Thanh_Toan = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id');
    $stmt->execute([':st' => $newStatus, ':id' => $bookingId]);

    if ($txStatus !== null) {
        $stPick = $db->prepare("
            SELECT Ma_Thanh_Toan
            FROM   THANHTOAN
            WHERE  Ma_Dat_Phong = :id
            ORDER  BY FIELD(Trang_Thai, 'cho_thanh_toan', 'thanh_cong', 'that_bai', 'hoan_tien'), Ma_Thanh_Toan DESC
            LIMIT  1
        ");
        $stPick->execute([':id' => $bookingId]);
        $targetTxId = (int)$stPick->fetchColumn();
        if ($targetTxId > 0) {
            $stmtTx = $db->prepare('UPDATE THANHTOAN SET Trang_Thai = :tst WHERE Ma_Thanh_Toan = :txid');
            $stmtTx->execute([':tst' => $txStatus, ':txid' => $targetTxId]);
        }
    }

    return ['ok' => true, 'status' => $newStatus, 'message' => 'Cập nhật trạng thái thanh toán thành công.'];
}

/**
 * [BC158] Phân loại nguồn dữ liệu giao dịch thanh toán (Production xác minh / Kiểm thử Staging / Lịch sử).
 */
function getPaymentDataClassMeta(array $row): array
{
    $env = strtolower(trim((string)($row['Moi_Truong_Du_Lieu'] ?? '')));
    $src = strtolower(trim((string)($row['Nguon_Du_Lieu_Giao_Dich'] ?? '')));
    $ver = strtolower(trim((string)($row['Trang_Thai_Xac_Minh_Du_Lieu'] ?? '')));

    if ($env === 'production' && $ver === 'da_xac_minh') {
        return ['mode' => 'actual', 'label' => 'Production xác minh', 'bg' => '#dcfce7', 'fg' => '#166534'];
    }
    if (in_array($env, ['sandbox', 'staging', 'test', 'simulation'], true) || in_array($src, ['sandbox', 'vnpay_sandbox', 'test', 'fixture', 'simulation'], true)) {
        return ['mode' => 'test', 'label' => 'Kiểm thử / Sandbox', 'bg' => '#e0f2fe', 'fg' => '#0369a1'];
    }
    if ($env === 'internal_thesis' || in_array($src, ['website_internal', 'website_cash'], true)) {
        return ['mode' => 'internal_thesis', 'label' => 'Nội bộ đồ án (chưa xác minh)', 'bg' => '#ede9fe', 'fg' => '#5b21b6'];
    }
    return ['mode' => 'historical', 'label' => 'Lịch sử (chưa xác minh)', 'bg' => '#fef3c7', 'fg' => '#92400e'];
}

/**
 * [BC158] Phân loại trạng thái đối soát chi tiết từng dòng giao dịch THANHTOAN
 * (phân biệt rõ GD chờ trên đơn đã hủy, GD chờ quá hạn, link thử lại đã hủy trên đơn đã thu thành công,
 * và GD hoàn tiền lịch sử thiếu chứng từ HOANTIEN).
 */
function classifyPaymentTransactionState(array $txRow, ?int $nowTs = null): array
{
    $now       = $nowTs ?? time();
    $todayYmd  = date('Y-m-d', $now);
    $txSt      = (string)($txRow['Trang_Thai'] ?? '');
    $bkSt      = (string)($txRow['Trang_Thai_Dat_Phong'] ?? '');
    $hasPaidTx = (int)($txRow['Has_Paid_Tx'] ?? 0) > 0;
    $refProofs = (int)($txRow['So_Chung_Tu_Hoan'] ?? 0);

    if ($txSt === 'thanh_cong') {
        return ['code' => 'ok', 'note' => '', 'severity' => 'ok'];
    }

    if ($txSt === 'cho_thanh_toan') {
        if ($bkSt === 'da_huy') {
            return [
                'code'     => 'pending_cancelled_booking',
                'note'     => 'Đơn đã hủy — giao dịch chờ còn treo (không tính vào thực thu)',
                'severity' => 'warn',
            ];
        }
        if ($hasPaidTx) {
            return [
                'code'     => 'pending_superseded_paid',
                'note'     => 'Đơn đã có giao dịch thanh toán thành công khác',
                'severity' => 'info',
            ];
        }
        $holdExp = !empty($txRow['Thoi_Han_Giu_Cho']) ? strtotime((string)$txRow['Thoi_Han_Giu_Cho']) : false;
        $depExp  = !empty($txRow['Thoi_Han_Thanh_Toan_Coc']) ? strtotime((string)$txRow['Thoi_Han_Thanh_Toan_Coc']) : false;
        $coDate  = substr((string)($txRow['Ngay_Tra_Phong'] ?? ''), 0, 10);
        $isExpired = ($holdExp !== false && $holdExp < $now)
            || ($depExp !== false && $depExp < $now)
            || ($coDate !== '' && $coDate < $todayYmd);

        if ($isExpired) {
            return [
                'code'     => 'pending_expired',
                'note'     => 'Đã quá hạn thanh toán / giữ chỗ hoặc qua ngày lưu trú',
                'severity' => 'danger',
            ];
        }
        return ['code' => 'pending_active', 'note' => 'Đang trong hạn thanh toán', 'severity' => 'info'];
    }

    if ($txSt === 'that_bai') {
        if ($hasPaidTx) {
            return [
                'code'     => 'failed_superseded_paid',
                'note'     => 'Link thử lại cũ đã hủy — đơn đã thanh toán thành công ở giao dịch khác',
                'severity' => 'info',
            ];
        }
        return ['code' => 'failed_unrecovered', 'note' => 'Chưa thu được (hết hạn / thất bại)', 'severity' => 'warn'];
    }

    if ($txSt === 'hoan_tien') {
        if ($refProofs === 0) {
            return [
                'code'     => 'refund_unverified',
                'note'     => 'Hoàn tiền lịch sử chưa có chứng từ chi hoàn (HOANTIEN)',
                'severity' => 'warn',
            ];
        }
        return ['code' => 'refund_verified', 'note' => 'Đã có chứng từ hoàn tiền xác nhận', 'severity' => 'ok'];
    }

    return ['code' => 'other', 'note' => '', 'severity' => 'info'];
}

/**
 * [BC158] Tổng hợp đối soát thanh toán toàn phạm vi bằng SQL đầy đủ (KHÔNG bị cắt bởi LIMIT 100),
 * tách rõ: Thực thu (theo phân loại dữ liệu), Chờ thanh toán (hiệu lực / quá hạn / đơn hủy),
 * Thất bại (link thử lại đã thu thành công / chưa thu được), Hoàn tiền (HOANTIEN xác minh vs THANHTOAN lịch sử),
 * và Công nợ còn phải thu trên đơn hợp lệ.
 */
function getPaymentLedgerReconciliationSummary(PDO $db, array $allowedHotelIds, array $filters = []): array
{
    $empty = [
        'count'                       => 0,
        'thanh_cong'                  => 0.0,
        'thanh_cong_cnt'              => 0,
        'thanh_cong_bookings'         => 0,
        'cho_thanh_toan'              => 0.0,
        'cho_thanh_toan_cnt'          => 0,
        'cho_thanh_toan_bookings'     => 0,
        'pending_active_sum'          => 0.0,
        'pending_active_cnt'          => 0,
        'pending_active_dedup_sum'    => 0.0,
        'pending_expired_sum'         => 0.0,
        'pending_expired_cnt'         => 0,
        'pending_cancelled_sum'       => 0.0,
        'pending_cancelled_cnt'       => 0,
        'pending_superseded_sum'      => 0.0,
        'pending_superseded_cnt'      => 0,
        'pending_duplicate_retry_cnt' => 0,
        'that_bai'                    => 0.0,
        'that_bai_cnt'                => 0,
        'that_bai_bookings'           => 0,
        'failed_superseded_sum'       => 0.0,
        'failed_superseded_cnt'       => 0,
        'failed_unrecovered_sum'      => 0.0,
        'failed_unrecovered_cnt'      => 0,
        'hoan_tien'                   => 0.0,
        'hoan_tien_cnt'               => 0,
        'verified_refund_sum'         => 0.0,
        'verified_refund_cnt'         => 0,
        'unverified_hoan_count'       => 0,
        'unverified_hoan_sum'         => 0.0,
        'net_collected'               => 0.0,
        'by_class'                    => [
            'actual'     => ['collected' => 0.0, 'cnt' => 0],
            'historical' => ['collected' => 0.0, 'cnt' => 0],
            'test'       => ['collected' => 0.0, 'cnt' => 0],
        ],
        'receivables'                 => [
            'total'          => 0.0,
            'upcoming'       => 0.0,
            'overdue'        => 0.0,
            'bookings_cnt'   => 0,
            'upcoming_cnt'   => 0,
            'overdue_cnt'    => 0,
        ],
    ];

    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $allowedHotelIds), static fn($v) => $v > 0)));
    if (empty($cleanIds)) {
        return $empty;
    }

    $filterHotel = (int)($filters['hotel_id'] ?? 0);
    $scopeIds    = ($filterHotel > 0 && in_array($filterHotel, $cleanIds, true)) ? [$filterHotel] : $cleanIds;
    $inPh        = implode(',', $scopeIds);

    $rawScope   = isset($filters['scope']) ? trim((string)$filters['scope']) : '';
    $useScope   = ($rawScope !== '');
    $dataScope  = 'all';
    $dpScopeSql = '1=1';
    $ttScopeSql = '1=1';
    $htScopeSql = '1=1';
    $tpScopeSql = '1=1';
    $tp2ScopeSql = '1=1';
    $htgScopeSql = '1=1';
    $htrScopeSql = '1=1';
    if ($useScope) {
        require_once __DIR__ . '/data-scope-functions.php';
        $dataScope   = boNormalizeDataScope($rawScope, 'operational');
        $dpScopeSql  = boBuildBookingScopeWhere('dp', 'k', $dataScope);
        $ttScopeSql  = boBuildPaymentScopeWhere('tt', 'dp', 'k', $dataScope);
        $htScopeSql  = boBuildRefundScopeWhere('ht', 'dp', 'k', $dataScope);
        $tpScopeSql  = boBuildPaymentScopeWhere('tp', 'dp', 'k', $dataScope);
        $tp2ScopeSql = boBuildPaymentScopeWhere('tp2', 'dp', 'k', $dataScope);
        $htgScopeSql = boBuildRefundScopeWhere('htg', 'dp', 'k', $dataScope);
        $htrScopeSql = boBuildRefundScopeWhere('htr', 'dp', 'k', $dataScope);
    }

    $where  = ["dp.Ma_Khach_San IN ({$inPh})", $dpScopeSql, $ttScopeSql];
    $params = [];

    $filterStatus = trim((string)($filters['status'] ?? ''));
    if (in_array($filterStatus, VALID_TRANSACTION_STATUSES, true)) {
        $where[]       = 'tt.Trang_Thai = :st';
        $params[':st'] = $filterStatus;
    }
    $filterGateway = trim((string)($filters['gateway'] ?? ''));
    if (in_array($filterGateway, VALID_PAYMENT_GATEWAYS, true)) {
        $where[]       = 'tt.Cong_Thanh_Toan = :gw';
        $params[':gw'] = $filterGateway;
    }
    $searchQ = trim((string)($filters['q'] ?? ''));
    if ($searchQ !== '') {
        $where[]       = '(dp.Ma_Don_Dat_Phong LIKE :q1 OR tt.Ma_Giao_Dich LIKE :q2 OR dp.Ten_Nguoi_Lien_He LIKE :q3)';
        $params[':q1'] = '%' . $searchQ . '%';
        $params[':q2'] = '%' . $searchQ . '%';
        $params[':q3'] = '%' . $searchQ . '%';
    }
    $fromDate = trim((string)($filters['from_date'] ?? ''));
    if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $where[]       = 'DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) >= :fd';
        $params[':fd'] = $fromDate;
    }
    $toDate = trim((string)($filters['to_date'] ?? ''));
    if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $where[]       = 'DATE(COALESCE(tt.Ngay_Thanh_Toan, dp.Ngay_Tao)) <= :td';
        $params[':td'] = $toDate;
    }

    $whereSql = implode(' AND ', $where);
    $hasPaidExists = "EXISTS (SELECT 1 FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = tt.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong')";
    $hasRefProof   = "EXISTS (SELECT 1 FROM HOANTIEN ht WHERE ht.Ma_Dat_Phong = tt.Ma_Dat_Phong AND ht.Trang_Thai = 'da_hoan_tien')";
    $isExpiredExpr = "((dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW()) OR (dp.Thoi_Han_Thanh_Toan_Coc IS NOT NULL AND dp.Thoi_Han_Thanh_Toan_Coc < NOW()) OR dp.Ngay_Tra_Phong < CURDATE())";
    $actualExpr    = "(COALESCE(tt.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh')";
    $testExpr      = "(COALESCE(tt.Moi_Truong_Du_Lieu,'') IN ('sandbox','staging','test','simulation') OR COALESCE(tt.Nguon_Du_Lieu_Giao_Dich,'') IN ('sandbox','vnpay_sandbox','test','fixture','simulation'))";

    $sql = "
        SELECT
            COUNT(*) AS cnt_all,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai='thanh_cong' THEN tt.So_Tien ELSE 0 END), 0) AS sum_ok,
            SUM(CASE WHEN tt.Trang_Thai='thanh_cong' THEN 1 ELSE 0 END) AS cnt_ok,
            COUNT(DISTINCT CASE WHEN tt.Trang_Thai='thanh_cong' THEN tt.Ma_Dat_Phong ELSE NULL END) AS bk_ok,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' THEN tt.So_Tien ELSE 0 END), 0) AS sum_pending,
            SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' THEN 1 ELSE 0 END) AS cnt_pending,
            COUNT(DISTINCT CASE WHEN tt.Trang_Thai='cho_thanh_toan' THEN tt.Ma_Dat_Phong ELSE NULL END) AS bk_pending,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong='da_huy' THEN tt.So_Tien ELSE 0 END), 0) AS sum_pend_cancel,
            SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong='da_huy' THEN 1 ELSE 0 END) AS cnt_pend_cancel,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong!='da_huy' AND {$hasPaidExists} THEN tt.So_Tien ELSE 0 END), 0) AS sum_pend_sup,
            SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong!='da_huy' AND {$hasPaidExists} THEN 1 ELSE 0 END) AS cnt_pend_sup,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong!='da_huy' AND NOT {$hasPaidExists} AND {$isExpiredExpr} THEN tt.So_Tien ELSE 0 END), 0) AS sum_pend_exp,
            SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong!='da_huy' AND NOT {$hasPaidExists} AND {$isExpiredExpr} THEN 1 ELSE 0 END) AS cnt_pend_exp,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong!='da_huy' AND NOT {$hasPaidExists} AND NOT {$isExpiredExpr} THEN tt.So_Tien ELSE 0 END), 0) AS sum_pend_act,
            SUM(CASE WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong!='da_huy' AND NOT {$hasPaidExists} AND NOT {$isExpiredExpr} THEN 1 ELSE 0 END) AS cnt_pend_act,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='that_bai' THEN tt.So_Tien ELSE 0 END), 0) AS sum_fail,
            SUM(CASE WHEN tt.Trang_Thai='that_bai' THEN 1 ELSE 0 END) AS cnt_fail,
            COUNT(DISTINCT CASE WHEN tt.Trang_Thai='that_bai' THEN tt.Ma_Dat_Phong ELSE NULL END) AS bk_fail,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='that_bai' AND {$hasPaidExists} THEN tt.So_Tien ELSE 0 END), 0) AS sum_fail_sup,
            SUM(CASE WHEN tt.Trang_Thai='that_bai' AND {$hasPaidExists} THEN 1 ELSE 0 END) AS cnt_fail_sup,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='that_bai' AND NOT {$hasPaidExists} THEN tt.So_Tien ELSE 0 END), 0) AS sum_fail_unrec,
            SUM(CASE WHEN tt.Trang_Thai='that_bai' AND NOT {$hasPaidExists} THEN 1 ELSE 0 END) AS cnt_fail_unrec,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='hoan_tien' THEN tt.So_Tien ELSE 0 END), 0) AS sum_hoan,
            SUM(CASE WHEN tt.Trang_Thai='hoan_tien' THEN 1 ELSE 0 END) AS cnt_hoan,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='hoan_tien' AND NOT {$hasRefProof} THEN tt.So_Tien ELSE 0 END), 0) AS sum_unver_hoan,
            SUM(CASE WHEN tt.Trang_Thai='hoan_tien' AND NOT {$hasRefProof} THEN 1 ELSE 0 END) AS cnt_unver_hoan,

            COALESCE(SUM(CASE WHEN tt.Trang_Thai='thanh_cong' AND {$actualExpr} THEN tt.So_Tien ELSE 0 END), 0) AS ok_actual_sum,
            SUM(CASE WHEN tt.Trang_Thai='thanh_cong' AND {$actualExpr} THEN 1 ELSE 0 END) AS ok_actual_cnt,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai='thanh_cong' AND NOT {$actualExpr} AND {$testExpr} THEN tt.So_Tien ELSE 0 END), 0) AS ok_test_sum,
            SUM(CASE WHEN tt.Trang_Thai='thanh_cong' AND NOT {$actualExpr} AND {$testExpr} THEN 1 ELSE 0 END) AS ok_test_cnt,
            COALESCE(SUM(CASE WHEN tt.Trang_Thai='thanh_cong' AND NOT {$actualExpr} AND NOT {$testExpr} THEN tt.So_Tien ELSE 0 END), 0) AS ok_hist_sum,
            SUM(CASE WHEN tt.Trang_Thai='thanh_cong' AND NOT {$actualExpr} AND NOT {$testExpr} THEN 1 ELSE 0 END) AS ok_hist_cnt
        FROM THANHTOAN tt
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE {$whereSql}
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    $agg = $st->fetch(PDO::FETCH_ASSOC) ?: [];

    // Deduplicated active pending sum (max 1 active pending attempt per booking, preventing retry double-count)
    $stDedup = $db->prepare("
        SELECT COALESCE(SUM(per_bk.max_amt), 0)
        FROM (
            SELECT tt.Ma_Dat_Phong, MAX(tt.So_Tien) AS max_amt
            FROM THANHTOAN tt
            JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
            JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
            WHERE {$whereSql}
              AND tt.Trang_Thai = 'cho_thanh_toan'
              AND dp.Trang_Thai_Dat_Phong != 'da_huy'
              AND NOT {$hasPaidExists}
              AND NOT {$isExpiredExpr}
            GROUP BY tt.Ma_Dat_Phong
        ) per_bk
    ");
    $stDedup->execute($params);
    $pendingActiveDedup = round((float)$stDedup->fetchColumn(), 2);

    // Verified completed refunds in HOANTIEN for the same hotel/date/scope
    $refWhere  = ["dp.Ma_Khach_San IN ({$inPh})", "ht.Trang_Thai = 'da_hoan_tien'", $dpScopeSql, $htScopeSql];
    $refParams = [];
    if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $refWhere[]       = 'DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) >= :rfd';
        $refParams[':rfd'] = $fromDate;
    }
    if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $refWhere[]       = 'DATE(COALESCE(ht.Ngay_Hoan_Thanh, ht.Ngay_Xu_Ly, ht.Ngay_Yeu_Cau)) <= :rtd';
        $refParams[':rtd'] = $toDate;
    }
    $stRef = $db->prepare("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(ht.So_Tien_Hoan_Thuc_Te), 0) AS total_amt
        FROM HOANTIEN ht
        JOIN DATPHONG dp ON dp.Ma_Dat_Phong = ht.Ma_Dat_Phong
        JOIN KHACHSAN k  ON k.Ma_Khach_San  = dp.Ma_Khach_San
        WHERE " . implode(' AND ', $refWhere)
    );
    $stRef->execute($refParams);
    $refRow = $stRef->fetch(PDO::FETCH_ASSOC) ?: [];
    $verifiedRefSum = round((float)($refRow['total_amt'] ?? 0), 2);
    $verifiedRefCnt = (int)($refRow['cnt'] ?? 0);

    // Real remaining receivables on valid (non-cancelled) bookings in scope
    $recWhere  = ["dp.Ma_Khach_San IN ({$inPh})", "dp.Trang_Thai_Dat_Phong != 'da_huy'", $dpScopeSql];
    $recParams = [];
    if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $recWhere[]        = 'DATE(dp.Ngay_Tao) >= :bfd';
        $recParams[':bfd'] = $fromDate;
    }
    if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $recWhere[]        = 'DATE(dp.Ngay_Tao) <= :btd';
        $recParams[':btd'] = $toDate;
    }
    $stRec = $db->prepare("
        SELECT
            COALESCE(SUM(t.rem_amt), 0) AS total_rec,
            COALESCE(SUM(CASE WHEN t.is_overdue = 0 THEN t.rem_amt ELSE 0 END), 0) AS upcoming_rec,
            COALESCE(SUM(CASE WHEN t.is_overdue = 1 THEN t.rem_amt ELSE 0 END), 0) AS overdue_rec,
            SUM(CASE WHEN t.rem_amt > 0.01 THEN 1 ELSE 0 END) AS rec_bk_cnt,
            SUM(CASE WHEN t.rem_amt > 0.01 AND t.is_overdue = 0 THEN 1 ELSE 0 END) AS upcoming_cnt,
            SUM(CASE WHEN t.rem_amt > 0.01 AND t.is_overdue = 1 THEN 1 ELSE 0 END) AS overdue_cnt
        FROM (
            SELECT
                dp.Ma_Dat_Phong,
                GREATEST(0,
                    dp.Tong_Tien
                    - COALESCE((SELECT SUM(htg.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg WHERE htg.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htg.Trang_Thai = 'da_hoan_tien' AND htg.Loai_Hoan_Tien = 'boi_thuong_uu_dai' AND {$htgScopeSql}), 0)
                    - GREATEST(0,
                        COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong' AND {$tpScopeSql}), 0)
                        - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien' AND {$htrScopeSql}), 0)
                    )
                ) AS rem_amt,
                CASE WHEN dp.Ngay_Tra_Phong < CURDATE()
                       OR (dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(tp2.So_Tien) FROM THANHTOAN tp2 WHERE tp2.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp2.Trang_Thai = 'thanh_cong' AND {$tp2ScopeSql}), 0) <= 0.01)
                     THEN 1 ELSE 0 END AS is_overdue
            FROM DATPHONG dp
            JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE " . implode(' AND ', $recWhere) . "
        ) t
    ");
    $stRec->execute($recParams);
    $recRow = $stRec->fetch(PDO::FETCH_ASSOC) ?: [];

    $okSum      = round((float)($agg['sum_ok'] ?? 0), 2);
    $cntPending = (int)($agg['cnt_pending'] ?? 0);
    $bkPending  = (int)($agg['bk_pending'] ?? 0);

    return [
        'count'                       => (int)($agg['cnt_all'] ?? 0),
        'thanh_cong'                  => $okSum,
        'thanh_cong_cnt'              => (int)($agg['cnt_ok'] ?? 0),
        'thanh_cong_bookings'         => (int)($agg['bk_ok'] ?? 0),
        'cho_thanh_toan'              => round((float)($agg['sum_pending'] ?? 0), 2),
        'cho_thanh_toan_cnt'          => $cntPending,
        'cho_thanh_toan_bookings'     => $bkPending,
        'pending_active_sum'          => round((float)($agg['sum_pend_act'] ?? 0), 2),
        'pending_active_cnt'          => (int)($agg['cnt_pend_act'] ?? 0),
        'pending_active_dedup_sum'    => $pendingActiveDedup,
        'pending_expired_sum'         => round((float)($agg['sum_pend_exp'] ?? 0), 2),
        'pending_expired_cnt'         => (int)($agg['cnt_pend_exp'] ?? 0),
        'pending_cancelled_sum'       => round((float)($agg['sum_pend_cancel'] ?? 0), 2),
        'pending_cancelled_cnt'       => (int)($agg['cnt_pend_cancel'] ?? 0),
        'pending_superseded_sum'      => round((float)($agg['sum_pend_sup'] ?? 0), 2),
        'pending_superseded_cnt'      => (int)($agg['cnt_pend_sup'] ?? 0),
        'pending_duplicate_retry_cnt' => max(0, $cntPending - $bkPending),
        'that_bai'                    => round((float)($agg['sum_fail'] ?? 0), 2),
        'that_bai_cnt'                => (int)($agg['cnt_fail'] ?? 0),
        'that_bai_bookings'           => (int)($agg['bk_fail'] ?? 0),
        'failed_superseded_sum'       => round((float)($agg['sum_fail_sup'] ?? 0), 2),
        'failed_superseded_cnt'       => (int)($agg['cnt_fail_sup'] ?? 0),
        'failed_unrecovered_sum'      => round((float)($agg['sum_fail_unrec'] ?? 0), 2),
        'failed_unrecovered_cnt'      => (int)($agg['cnt_fail_unrec'] ?? 0),
        'hoan_tien'                   => round((float)($agg['sum_hoan'] ?? 0), 2),
        'hoan_tien_cnt'               => (int)($agg['cnt_hoan'] ?? 0),
        'verified_refund_sum'         => $verifiedRefSum,
        'verified_refund_cnt'         => $verifiedRefCnt,
        'unverified_hoan_count'       => (int)($agg['cnt_unver_hoan'] ?? 0),
        'unverified_hoan_sum'         => round((float)($agg['sum_unver_hoan'] ?? 0), 2),
        'net_collected'               => round(max(0.0, $okSum - $verifiedRefSum), 2),
        'by_class'                    => [
            'actual'     => ['collected' => round((float)($agg['ok_actual_sum'] ?? 0), 2), 'cnt' => (int)($agg['ok_actual_cnt'] ?? 0)],
            'historical' => ['collected' => round((float)($agg['ok_hist_sum'] ?? 0), 2),   'cnt' => (int)($agg['ok_hist_cnt'] ?? 0)],
            'test'       => ['collected' => round((float)($agg['ok_test_sum'] ?? 0), 2),   'cnt' => (int)($agg['ok_test_cnt'] ?? 0)],
        ],
        'receivables'                 => [
            'total'          => round((float)($recRow['total_rec'] ?? 0), 2),
            'upcoming'       => round((float)($recRow['upcoming_rec'] ?? 0), 2),
            'overdue'        => round((float)($recRow['overdue_rec'] ?? 0), 2),
            'bookings_cnt'   => (int)($recRow['rec_bk_cnt'] ?? 0),
            'upcoming_cnt'   => (int)($recRow['upcoming_cnt'] ?? 0),
            'overdue_cnt'    => (int)($recRow['overdue_cnt'] ?? 0),
        ],
    ];
}

/**
 * [BC158] Tổng hợp cảnh báo Tài chính, Hoa hồng & Hợp đồng cho Dashboard Hotel Admin
 * (đồng bộ schema cảnh báo 4 cấp của includes/ha-ui-helpers.php).
 */
function getHotelFinanceAlertsSummary(PDO $db, array $hotelIds): array
{
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn($v) => $v > 0)));
    $baseUrl  = defined('BASE_URL') ? BASE_URL : '/';
    $out = [
        'total_scope_hotels'             => count($cleanIds),
        'configured_commission_hotels'   => 0,
        'unconfigured_commission_hotels' => count($cleanIds),
        'missing_rate_valid_bookings'    => 0,
        'active_contracts_count'         => 0,
        'pending_sign_contracts_count'   => 0,
        'pending_cancelled_tx_count'     => 0,
        'pending_cancelled_tx_sum'       => 0.0,
        'pending_expired_tx_count'       => 0,
        'pending_expired_tx_sum'         => 0.0,
        'unverified_refund_count'        => 0,
        'unverified_refund_sum'          => 0.0,
        'has_only_non_prod_revenue'      => false,
        'alerts'                         => [],
    ];
    if (empty($cleanIds)) {
        return $out;
    }

    $inPh = implode(',', $cleanIds);

    $paySummary = getPaymentLedgerReconciliationSummary($db, $cleanIds);
    $out['pending_cancelled_tx_count'] = $paySummary['pending_cancelled_cnt'];
    $out['pending_cancelled_tx_sum']   = $paySummary['pending_cancelled_sum'];
    $out['pending_expired_tx_count']   = $paySummary['pending_expired_cnt'];
    $out['pending_expired_tx_sum']     = $paySummary['pending_expired_sum'];
    $out['unverified_refund_count']    = $paySummary['unverified_hoan_count'];
    $out['unverified_refund_sum']      = $paySummary['unverified_hoan_sum'];
    $out['has_only_non_prod_revenue']  = ($paySummary['thanh_cong'] > 0.0 && $paySummary['by_class']['actual']['collected'] <= 0.0);

    try {
        $cfgCnt = (int)$db->query("
            SELECT COUNT(DISTINCT Ma_Khach_San)
            FROM CAU_HINH_HOA_HONG
            WHERE Ma_Khach_San IN ({$inPh})
              AND Trang_Thai = 'active'
              AND Ngay_Hieu_Luc <= CURDATE()
        ")->fetchColumn();
        $out['configured_commission_hotels']   = $cfgCnt;
        $out['unconfigured_commission_hotels'] = max(0, count($cleanIds) - $cfgCnt);

        $out['missing_rate_valid_bookings'] = (int)$db->query("
            SELECT COUNT(*)
            FROM DATPHONG dp
            LEFT JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
            WHERE dp.Ma_Khach_San IN ({$inPh})
              AND dp.Trang_Thai_Dat_Phong != 'da_huy'
              AND (hhd.Ma_Dat_Phong IS NULL OR hhd.Ty_Le_Hoa_Hong IS NULL)
        ")->fetchColumn();
    } catch (Throwable $e) {
    }

    try {
        $stHd = $db->query("
            SELECT
                SUM(CASE WHEN Trang_Thai_Hop_Dong = 'da_xac_minh' AND Ngay_Ket_Thuc >= CURDATE() THEN 1 ELSE 0 END) AS active_cnt,
                SUM(CASE WHEN Trang_Thai_Hop_Dong = 'cho_doi_tac_ky' THEN 1 ELSE 0 END) AS wait_sign_cnt
            FROM HOP_DONG_DOI_TAC
            WHERE Ma_Khach_San IN ({$inPh})
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['active_contracts_count']       = (int)($stHd['active_cnt'] ?? 0);
        $out['pending_sign_contracts_count'] = (int)($stHd['wait_sign_cnt'] ?? 0);
    } catch (Throwable $e) {
    }

    $alerts = [];

    if ($out['pending_sign_contracts_count'] > 0) {
        $alerts[] = [
            'key'          => 'finance.contracts_pending_sign',
            'severity'     => 'action',
            'category'     => 'Hợp đồng',
            'title'        => 'Có ' . $out['pending_sign_contracts_count'] . ' hợp đồng hợp tác chờ đối tác ký kết',
            'cause'        => 'Admin/Vận hành đã gửi bản thảo hợp đồng điện tử cần người đại diện khách sạn xem xét và xác nhận ký kết.',
            'count'        => $out['pending_sign_contracts_count'],
            'action_label' => 'Xem & ký hợp đồng',
            'action_url'   => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php',
        ];
    }

    if ($out['unconfigured_commission_hotels'] > 0) {
        $validMiss = $out['missing_rate_valid_bookings'];
        $alerts[] = [
            'key'          => 'finance.commission_unconfigured',
            'severity'     => 'missing_data',
            'category'     => 'Hoa hồng',
            'title'        => $out['unconfigured_commission_hotels'] . '/' . $out['total_scope_hotels'] . ' khách sạn chưa cấu hình tỷ lệ hoa hồng',
            'cause'        => ($validMiss > 0 ? "Có {$validMiss} đơn đặt phòng hợp lệ chưa có tỷ lệ chiết khấu hiệu lực nên hoa hồng dự kiến và thực nhận đang ghi nhận 0 ₫. " : '')
                . 'Tỷ lệ hoa hồng do Quản trị viên hoặc Vận hành BookingOne thiết lập; hệ thống không tự gán tỷ lệ giả định.',
            'count'        => $validMiss > 0 ? $validMiss : $out['unconfigured_commission_hotels'],
            'action_label' => 'Xem đối soát hoa hồng',
            'action_url'   => $baseUrl . 'admin/hoa-hong/',
        ];
    }

    if ($out['pending_expired_tx_count'] > 0 || $out['pending_cancelled_tx_count'] > 0) {
        $parts = [];
        if ($out['pending_expired_tx_count'] > 0) {
            $parts[] = $out['pending_expired_tx_count'] . ' giao dịch quá hạn (' . number_format($out['pending_expired_tx_sum'], 0, ',', '.') . ' ₫)';
        }
        if ($out['pending_cancelled_tx_count'] > 0) {
            $parts[] = $out['pending_cancelled_tx_count'] . ' giao dịch chờ treo trên đơn đã hủy (' . number_format($out['pending_cancelled_tx_sum'], 0, ',', '.') . ' ₫)';
        }
        $alerts[] = [
            'key'          => 'finance.pending_tx_anomalies',
            'severity'     => $out['pending_expired_tx_count'] > 0 ? 'action' : 'info',
            'category'     => 'Thanh toán',
            'title'        => 'Phát hiện ' . ($out['pending_expired_tx_count'] + $out['pending_cancelled_tx_count']) . ' giao dịch chờ thanh toán cần đối soát',
            'cause'        => 'Gồm ' . implode(' và ', $parts) . '. Các khoản này không được tính vào doanh thu thực thu.',
            'count'        => $out['pending_expired_tx_count'] + $out['pending_cancelled_tx_count'],
            'action_label' => 'Mở nhật ký thanh toán',
            'action_url'   => $baseUrl . 'admin/thanh-toan/?status=cho_thanh_toan',
        ];
    }

    if ($out['active_contracts_count'] === 0 && $out['pending_sign_contracts_count'] === 0) {
        $alerts[] = [
            'key'          => 'finance.contracts_missing',
            'severity'     => 'info',
            'category'     => 'Hợp đồng',
            'title'        => 'Chưa có hợp đồng hợp tác điện tử hiệu lực trong phạm vi đang chọn',
            'cause'        => 'Các khách sạn trong phạm vi hiện chưa phát sinh bản ghi hợp đồng thương mại điện tử đã xác minh (hồ sơ đối tác nội bộ/kiểm thử chưa gắn số hợp đồng thương mại).',
            'count'        => 0,
            'action_label' => 'Xem mục Hợp đồng',
            'action_url'   => $baseUrl . 'admin/kiem-duyet-khach-san/hop-dong.php',
        ];
    }

    if ($out['unverified_refund_count'] > 0) {
        $alerts[] = [
            'key'          => 'finance.unverified_historical_refunds',
            'severity'     => 'action',
            'category'     => 'Hoàn tiền',
            'title'        => $out['unverified_refund_count'] . ' giao dịch hoàn tiền lịch sử chưa có chứng từ đối soát',
            'cause'        => 'Tổng giá trị ' . number_format($out['unverified_refund_sum'], 0, ',', '.') . ' ₫ chỉ ghi nhận trạng thái hoàn trên nhật ký giao dịch, chưa có chứng từ chi hoàn xác nhận.',
            'count'        => $out['unverified_refund_count'],
            'action_label' => 'Tra cứu giao dịch hoàn',
            'action_url'   => $baseUrl . 'admin/thanh-toan/?status=hoan_tien',
        ];
    }

    $out['alerts'] = $alerts;
    return $out;
}
