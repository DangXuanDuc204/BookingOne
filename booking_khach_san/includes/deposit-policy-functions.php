<?php
/**
 * includes/deposit-policy-functions.php
 * [Báo cáo 92] Quản lý cấu hình Chính sách Đặt cọc, Thanh toán & Hoàn/Hủy theo từng khách sạn,
 * tính toán tiền cọc / số dư hoàn toàn tại backend, lưu snapshot bất biến trên DATPHONG và ghi nhật ký kiểm toán.
 *
 * Nguyên tắc bắt buộc:
 * - Hỗ trợ đủ 5 chế độ: unverified, no_deposit, deposit_percent, deposit_fixed, prepay_100.
 * - Tuyệt đối KHÔNG tự gán mức cọc 20%, 30%, 50% hay 100% cho 144 khách sạn reference.
 * - Chỉ mở thanh toán thương mại khi khách sạn active + đối tác xác minh + giá xác minh + tồn phòng xác minh + chính sách đã xác minh (da_xac_minh).
 * - Mọi phép tính tiền cọc, số tiền còn lại và tiền hoàn đều thực hiện tại backend, khóa snapshot trên DATPHONG khi tạo đơn.
 */

const VALID_DEPOSIT_POLICY_MODES = [
    'unverified',
    'no_deposit',
    'deposit_percent',
    'deposit_fixed',
    'prepay_100',
];

const VALID_COLLECT_TIMINGS = [
    'after_hotel_confirm',
    'immediate_hold',
    'at_checkin',
];

const VALID_BALANCE_TIMINGS = [
    'at_checkin',
    'before_checkin_24h',
    'not_applicable',
];

function getDepositPolicyModeLabel(string $mode, ?float $pct = null, ?float $fixed = null): string
{
    return match ($mode) {
        'no_deposit'      => 'Không yêu cầu đặt cọc',
        'deposit_percent' => 'Đặt cọc ' . rtrim(rtrim(number_format((float)$pct, 2, '.', ''), '0'), '.') . '%',
        'deposit_fixed'   => 'Đặt cọc cố định ' . number_format((float)$fixed, 0, ',', '.') . ' ₫',
        'prepay_100'      => 'Thanh toán trước 100%',
        default           => 'Chưa xác minh chính sách thanh toán',
    };
}

function getCollectTimingLabel(string $timing): string
{
    return match ($timing) {
        'immediate_hold'      => 'Thanh toán ngay khi đặt giữ phòng',
        'after_hotel_confirm' => 'Thanh toán sau khi khách sạn xác nhận giữ phòng',
        'at_checkin'          => 'Thanh toán trực tiếp tại khách sạn khi nhận phòng',
        default               => 'Theo xác nhận của khách sạn',
    };
}

function getBalanceTimingLabel(string $timing): string
{
    return match ($timing) {
        'at_checkin'         => 'Thanh toán tại khách sạn khi nhận phòng',
        'before_checkin_24h' => 'Thanh toán trước giờ nhận phòng 24 giờ',
        'not_applicable'     => 'Không còn số dư phải trả thêm (0 ₫)',
        default              => 'Thanh toán tại khách sạn khi nhận phòng',
    };
}

function formatCancelPolicySummary(bool $freeCancel, int $freeHours, float $lateRefundPct): string
{
    $latePctStr = rtrim(rtrim(number_format($lateRefundPct, 2, '.', ''), '0'), '.');
    if ($freeCancel && $freeHours > 0) {
        $afterTxt = $lateRefundPct > 0
            ? "hủy muộn hơn hoàn {$latePctStr}% số tiền đã trả"
            : 'hủy muộn hơn không hoàn cọc/tiền đã trả';
        return "Hủy miễn phí (hoàn 100%) trước nhận phòng {$freeHours} giờ; {$afterTxt}.";
    }
    if ($freeCancel && $freeHours === 0) {
        return 'Hủy miễn phí (hoàn 100%) trước thời điểm nhận phòng.';
    }
    if ($lateRefundPct > 0) {
        return "Không miễn phí hủy toàn phần — khi hủy hoàn {$latePctStr}% số tiền đã thanh toán.";
    }
    return 'Không hoàn tiền / không hoàn cọc khi hủy đơn.';
}

/**
 * Đọc chính sách đặt cọc, thanh toán & hoàn/hủy của một khách sạn.
 * 144 khách sạn reference luôn trả về mode = 'unverified', verified = false.
 */
function getHotelDepositPolicy(PDO $db, int $hotelId): array
{
    $default = [
        'hotel_id'                 => $hotelId,
        'hotel_status'             => 'reference',
        'is_demo_hidden'           => false,
        'mode'                     => 'unverified',
        'verified'                 => false,
        'verify_status'            => 'chua_xac_minh',
        'deposit_percent'          => null,
        'deposit_fixed'            => null,
        'collect_timing'           => 'after_hotel_confirm',
        'payment_deadline_minutes' => 60,
        'balance_timing'           => 'at_checkin',
        'free_cancel_allowed'      => true,
        'free_cancel_hours'        => 72,
        'late_refund_percent'      => 0.0,
        'cancel_text'              => '',
        'mode_label'               => 'Chưa xác minh chính sách thanh toán',
        'collect_timing_label'     => 'Chờ khách sạn xác nhận',
        'balance_timing_label'     => 'Chờ khách sạn xác nhận',
        'cancel_summary'           => 'Chính sách hoàn/hủy sẽ được xác nhận trực tiếp khi đặt phòng.',
        'updated_by'               => null,
        'updated_at'               => null,
        'approved_by'              => null,
        'approved_at'              => null,
    ];

    if ($hotelId <= 0) {
        return $default;
    }

    $st = $db->prepare("
        SELECT ks.Ma_Khach_San, ks.Trang_Thai AS KS_Trang_Thai, COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               ks.Ma_Doi_Tac,
               dt.Trang_Thai_Xac_Minh AS DT_Xac_Minh, COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) AS DT_Allow_Book,
               dt.Chinh_Sach_Thanh_Toan AS DT_Pay_Policy, COALESCE(dt.Thoi_Han_Giu_Cho_Phut, 30) AS DT_Hold_Min,
               cs.*
        FROM KHACHSAN ks
        LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
        LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = ks.Ma_Khach_San
        WHERE ks.Ma_Khach_San = :hid
        LIMIT 1
    ");
    $st->execute([':hid' => $hotelId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $default;
    }

    $ksStatus     = (string)($row['KS_Trang_Thai'] ?? 'reference');
    $isDemoHidden = ((int)($row['An_Danh_Muc_Chinh'] ?? 0) === 1);
    $partnerOk    = (($row['DT_Xac_Minh'] ?? '') === 'da_xac_minh' && (int)($row['DT_Allow_Book'] ?? 0) === 1);

    $rawMode   = (string)($row['Loai_Chinh_Sach_Thanh_Toan'] ?? 'unverified');
    $verifySt  = (string)($row['Trang_Thai_Xac_Minh_Chinh_Sach'] ?? 'chua_xac_minh');

    // 144 khách sạn reference không bao giờ tự nhận chính sách đặt cọc đã xác minh
    if ($ksStatus === 'reference') {
        $default['hotel_status']  = 'reference';
        $default['verify_status'] = $verifySt;
        if ($rawMode !== 'unverified') {
            // Nếu đang cấu hình nháp trong Admin vẫn trả thông số để Admin xem form, nhưng verified = false tuyệt đối
            $pct   = $row['Ty_Le_Coc'] !== null ? (float)$row['Ty_Le_Coc'] : null;
            $fixed = $row['So_Tien_Coc_Co_Dinh'] !== null ? (float)$row['So_Tien_Coc_Co_Dinh'] : null;
            return array_merge($default, [
                'mode'                     => $rawMode,
                'verified'                 => false,
                'deposit_percent'          => $pct,
                'deposit_fixed'            => $fixed,
                'collect_timing'           => (string)($row['Dieu_Kien_Thu_Tien'] ?? 'after_hotel_confirm'),
                'payment_deadline_minutes' => max(5, (int)($row['Thoi_Han_Thanh_Toan_Coc_Phut'] ?? 60)),
                'balance_timing'           => (string)($row['Thoi_Diem_Thanh_Toan_Con_Lai'] ?? 'at_checkin'),
                'free_cancel_allowed'      => !empty($row['Cho_Phep_Huy_Mien_Phi']),
                'free_cancel_hours'        => max(0, (int)($row['So_Gio_Truoc_Checkin_Mien_Phi'] ?? 72)),
                'late_refund_percent'      => max(0.0, min(100.0, (float)($row['Ty_Le_Hoan_Sau_Han'] ?? 0))),
                'cancel_text'              => (string)($row['Chinh_Sach_Huy'] ?? ''),
            ]);
        }
        return $default;
    }

    // Với 50 khách sạn Demo ẩn (An_Danh_Muc_Chinh=1) chưa cấu hình CHINHSACH_KHACHSAN mới: giữ tương thích dữ liệu lịch sử
    if ($isDemoHidden && $rawMode === 'unverified') {
        $dtPol = (string)($row['DT_Pay_Policy'] ?? 'pay_at_hotel');
        if ($dtPol === 'deposit_30') {
            $rawMode = 'deposit_percent';
            $row['Ty_Le_Coc'] = 30.0;
            $verifySt = 'da_xac_minh';
        } elseif ($dtPol === 'full_prepay') {
            $rawMode = 'prepay_100';
            $row['Dieu_Kien_Thu_Tien'] = 'immediate_hold';
            $row['Thoi_Diem_Thanh_Toan_Con_Lai'] = 'not_applicable';
            $verifySt = 'da_xac_minh';
        } else {
            $rawMode = 'no_deposit';
            $row['Dieu_Kien_Thu_Tien'] = 'at_checkin';
            $verifySt = 'da_xac_minh';
        }
    }

    $pct         = ($rawMode === 'deposit_percent' && $row['Ty_Le_Coc'] !== null) ? round((float)$row['Ty_Le_Coc'], 2) : null;
    $fixed       = ($rawMode === 'deposit_fixed' && $row['So_Tien_Coc_Co_Dinh'] !== null) ? round((float)$row['So_Tien_Coc_Co_Dinh'], 2) : null;
    $collectTime = (string)($row['Dieu_Kien_Thu_Tien'] ?? ($rawMode === 'no_deposit' ? 'at_checkin' : 'after_hotel_confirm'));
    $deadlineMin = max(5, min(2880, (int)($row['Thoi_Han_Thanh_Toan_Coc_Phut'] ?? ($row['DT_Hold_Min'] ?? 60))));
    $balTime     = $rawMode === 'prepay_100'
        ? 'not_applicable'
        : ($rawMode === 'no_deposit' ? 'at_checkin' : (string)($row['Thoi_Diem_Thanh_Toan_Con_Lai'] ?? 'at_checkin'));
    $freeCancel  = isset($row['Cho_Phep_Huy_Mien_Phi']) ? ((int)$row['Cho_Phep_Huy_Mien_Phi'] === 1) : true;
    $freeHours   = max(0, min(720, (int)($row['So_Gio_Truoc_Checkin_Mien_Phi'] ?? 72)));
    $latePct     = max(0.0, min(100.0, round((float)($row['Ty_Le_Hoan_Sau_Han'] ?? 0.0), 2)));
    $cancelText  = trim((string)($row['Chinh_Sach_Huy'] ?? ''));

    $isVerified = ($ksStatus === 'active')
        && ($rawMode !== 'unverified')
        && ($verifySt === 'da_xac_minh')
        && ($partnerOk || $isDemoHidden)
        && ($rawMode !== 'deposit_percent' || ($pct !== null && $pct > 0 && $pct < 100))
        && ($rawMode !== 'deposit_fixed' || ($fixed !== null && $fixed > 0));

    $cancelSummary = $cancelText !== '' ? $cancelText : formatCancelPolicySummary($freeCancel, $freeHours, $latePct);

    return [
        'hotel_id'                 => $hotelId,
        'hotel_status'             => $ksStatus,
        'is_demo_hidden'           => $isDemoHidden,
        'mode'                     => $rawMode,
        'verified'                 => $isVerified,
        'verify_status'            => $verifySt,
        'deposit_percent'          => $pct,
        'deposit_fixed'            => $fixed,
        'collect_timing'           => $collectTime,
        'payment_deadline_minutes' => $deadlineMin,
        'balance_timing'           => $balTime,
        'free_cancel_allowed'      => $freeCancel,
        'free_cancel_hours'        => $freeHours,
        'late_refund_percent'      => $latePct,
        'cancel_text'              => $cancelText,
        'mode_label'               => $isVerified ? getDepositPolicyModeLabel($rawMode, $pct, $fixed) : 'Chưa xác minh chính sách thanh toán',
        'raw_mode_label'           => getDepositPolicyModeLabel($rawMode, $pct, $fixed),
        'collect_timing_label'     => getCollectTimingLabel($collectTime),
        'balance_timing_label'     => getBalanceTimingLabel($balTime),
        'cancel_summary'           => $cancelSummary,
        'updated_by'               => $row['Nguoi_Cap_Nhat_Chinh_Sach'] ?? null,
        'updated_at'               => $row['Ngay_Cap_Nhat_Chinh_Sach'] ?? null,
        'approved_by'              => $row['Nguoi_Duyet_Chinh_Sach'] ?? null,
        'approved_at'              => $row['Ngay_Duyet_Chinh_Sach'] ?? null,
    ];
}

/**
 * Tính toán tiền cọc, số dư còn lại và thời điểm thanh toán hoàn toàn ở Backend.
 * [BC173] Hỗ trợ đầy đủ đơn 1 phòng lẫn đơn nhiều loại phòng (WR-BOOK-002) với tỷ lệ cọc động từ CHINHSACH_KHACHSAN,
 * tuyệt đối không tự mặc định 30% khi thiếu hoặc sai tỷ lệ cọc.
 */
function calculateDepositAmountsForTotal(float $grandTotal, array $policy, int $totalRooms = 1, int $nights = 1): array
{
    $total      = round(max(0.0, $grandTotal), 2);
    $safeRooms  = max(1, $totalRooms);
    $safeNights = max(1, $nights);
    $mode       = (string)($policy['mode'] ?? 'unverified');
    $ver        = !empty($policy['verified']);

    if (!$ver || $mode === 'unverified') {
        return [
            'verified'             => false,
            'mode'                 => 'unverified',
            'grand_total'          => $total,
            'total_rooms'          => $safeRooms,
            'nights'               => $safeNights,
            'is_multi_room'        => ($safeRooms > 1),
            'deposit_required'     => 0.0,
            'remaining_balance'    => $total,
            'deposit_percent_used' => null,
            'pay_now_label'        => 'Chưa mở thu tiền trực tuyến (chờ xác minh chính sách)',
            'balance_label'        => 'Chờ khách sạn xác nhận',
        ];
    }

    if ($total <= 0.0) {
        return [
            'verified'             => true,
            'mode'                 => $mode,
            'grand_total'          => 0.0,
            'total_rooms'          => $safeRooms,
            'nights'               => $safeNights,
            'is_multi_room'        => ($safeRooms > 1),
            'deposit_required'     => 0.0,
            'remaining_balance'    => 0.0,
            'deposit_percent_used' => null,
            'pay_now_label'        => '0 ₫',
            'balance_label'        => 'Không còn số dư (0 ₫)',
        ];
    }

    if ($mode === 'no_deposit') {
        return [
            'verified'             => true,
            'mode'                 => 'no_deposit',
            'grand_total'          => $total,
            'total_rooms'          => $safeRooms,
            'nights'               => $safeNights,
            'is_multi_room'        => ($safeRooms > 1),
            'deposit_required'     => 0.0,
            'remaining_balance'    => $total,
            'deposit_percent_used' => 0.0,
            'pay_now_label'        => 'Không yêu cầu đặt cọc trước (0 ₫)',
            'balance_label'        => getBalanceTimingLabel((string)($policy['balance_timing'] ?? 'at_checkin')),
        ];
    }

    if ($mode === 'deposit_percent') {
        // Tuyệt đối không mặc định cứng 30% nếu chính sách khách sạn thiếu tỷ lệ cọc hợp lệ (fail-closed).
        $rawPct = $policy['deposit_percent'] ?? null;
        if ($rawPct === null || !is_numeric($rawPct) || (float)$rawPct <= 0.0 || (float)$rawPct >= 100.0) {
            return [
                'verified'             => false,
                'mode'                 => 'unverified',
                'grand_total'          => $total,
                'total_rooms'          => $safeRooms,
                'nights'               => $safeNights,
                'is_multi_room'        => ($safeRooms > 1),
                'deposit_required'     => 0.0,
                'remaining_balance'    => $total,
                'deposit_percent_used' => null,
                'pay_now_label'        => 'Chưa cấu hình tỷ lệ đặt cọc hợp lệ (chờ xác minh chính sách)',
                'balance_label'        => 'Chờ khách sạn xác nhận',
            ];
        }
        $pct = round(max(1.0, min(99.0, (float)$rawPct)), 2);
        $dep = round($total * ($pct / 100.0));
        $dep = min($total, max(0.0, $dep));
        $rem = round(max(0.0, $total - $dep), 2);
        return [
            'verified'             => true,
            'mode'                 => 'deposit_percent',
            'grand_total'          => $total,
            'total_rooms'          => $safeRooms,
            'nights'               => $safeNights,
            'is_multi_room'        => ($safeRooms > 1),
            'deposit_required'     => $dep,
            'remaining_balance'    => $rem,
            'deposit_percent_used' => $pct,
            'pay_now_label'        => getDepositPolicyModeLabel('deposit_percent', $pct, null) . ' (' . getCollectTimingLabel((string)($policy['collect_timing'] ?? 'after_hotel_confirm')) . ')',
            'balance_label'        => $rem > 0 ? getBalanceTimingLabel((string)($policy['balance_timing'] ?? 'at_checkin')) : 'Không còn số dư (0 ₫)',
        ];
    }

    if ($mode === 'deposit_fixed') {
        $rawFixed = $policy['deposit_fixed'] ?? null;
        if ($rawFixed === null || !is_numeric($rawFixed) || (float)$rawFixed <= 0.0) {
            return [
                'verified'             => false,
                'mode'                 => 'unverified',
                'grand_total'          => $total,
                'total_rooms'          => $safeRooms,
                'nights'               => $safeNights,
                'is_multi_room'        => ($safeRooms > 1),
                'deposit_required'     => 0.0,
                'remaining_balance'    => $total,
                'deposit_percent_used' => null,
                'pay_now_label'        => 'Chưa cấu hình mức đặt cọc cố định hợp lệ (chờ xác minh chính sách)',
                'balance_label'        => 'Chờ khách sạn xác nhận',
            ];
        }
        $fixed = round((float)$rawFixed, 2);
        $dep   = min($total, round($fixed));
        $rem   = round(max(0.0, $total - $dep), 2);
        return [
            'verified'             => true,
            'mode'                 => 'deposit_fixed',
            'grand_total'          => $total,
            'total_rooms'          => $safeRooms,
            'nights'               => $safeNights,
            'is_multi_room'        => ($safeRooms > 1),
            'deposit_required'     => $dep,
            'remaining_balance'    => $rem,
            'deposit_percent_used' => null,
            'pay_now_label'        => getDepositPolicyModeLabel('deposit_fixed', null, $dep) . ' (' . getCollectTimingLabel((string)($policy['collect_timing'] ?? 'after_hotel_confirm')) . ')',
            'balance_label'        => $rem > 0 ? getBalanceTimingLabel((string)($policy['balance_timing'] ?? 'at_checkin')) : 'Đã thu đủ theo mức cọc cố định (0 ₫ còn lại)',
        ];
    }

    // prepay_100
    return [
        'verified'             => true,
        'mode'                 => 'prepay_100',
        'grand_total'          => $total,
        'total_rooms'          => $safeRooms,
        'nights'               => $safeNights,
        'is_multi_room'        => ($safeRooms > 1),
        'deposit_required'     => $total,
        'remaining_balance'    => 0.0,
        'deposit_percent_used' => 100.0,
        'pay_now_label'        => 'Thanh toán trước 100% (' . getCollectTimingLabel((string)($policy['collect_timing'] ?? 'immediate_hold')) . ')',
        'balance_label'        => 'Không còn số dư phải trả thêm (0 ₫)',
    ];
}

/**
 * [BC173] Tính toán tiền cọc & snapshot chính sách hủy cho đơn đặt nhiều loại phòng (hoặc 1 loại phòng).
 * Hỗ trợ mảng $roomLines dạng [ ['So_Luong_Phong'=>2,...] ] hoặc map [room_type_id => qty].
 */
function calculateDepositAmountsForMultiRoomOrder(
    PDO $db,
    int $hotelId,
    array $roomLines,
    float $grandTotal,
    ?array $policy = null,
    int $nights = 1
): array {
    $totalRooms        = 0;
    $distinctRoomTypes = 0;

    foreach ($roomLines as $line) {
        if (is_array($line)) {
            $qty = (int)($line['So_Luong_Phong'] ?? ($line['so_luong_phong'] ?? ($line['qty'] ?? ($line['rooms'] ?? 1))));
            if ($qty > 0) {
                $totalRooms += $qty;
                $distinctRoomTypes++;
            }
        } elseif (is_numeric($line)) {
            $qty = (int)$line;
            if ($qty > 0) {
                $totalRooms += $qty;
                $distinctRoomTypes++;
            }
        }
    }

    $totalRooms        = max(1, $totalRooms);
    $distinctRoomTypes = max(1, $distinctRoomTypes);
    $resolvedPolicy    = $policy ?? getHotelDepositPolicy($db, $hotelId);
    $calc              = calculateDepositAmountsForTotal($grandTotal, $resolvedPolicy, $totalRooms, $nights);

    $calc['hotel_id']            = $hotelId;
    $calc['distinct_room_types'] = $distinctRoomTypes;
    $calc['total_rooms']         = $totalRooms;
    $calc['nights']              = max(1, $nights);
    $calc['is_multi_room']       = ($distinctRoomTypes > 1 || $totalRooms > 1);
    $calc['cancel_policy_snapshot'] = [
        'mode'                     => (string)($resolvedPolicy['mode'] ?? 'unverified'),
        'deposit_percent'          => $resolvedPolicy['deposit_percent'] ?? null,
        'deposit_fixed'            => $resolvedPolicy['deposit_fixed'] ?? null,
        'free_cancel_allowed'      => !empty($resolvedPolicy['free_cancel_allowed']),
        'free_cancel_hours'        => max(0, (int)($resolvedPolicy['free_cancel_hours'] ?? 72)),
        'late_refund_percent'      => max(0.0, min(100.0, (float)($resolvedPolicy['late_refund_percent'] ?? 0.0))),
        'cancel_summary'           => (string)($resolvedPolicy['cancel_summary'] ?? ''),
        'distinct_room_types'      => $distinctRoomTypes,
        'total_rooms'              => $totalRooms,
    ];

    return $calc;
}

/**
 * Lưu cấu hình chính sách đặt cọc, điều kiện thanh toán, thời hạn & chính sách hoàn/hủy của khách sạn.
 * Kiểm tra RBAC (userCanManageHotel), dữ liệu đầu vào và ghi LICH_SU_CHINH_SACH_THANH_TOAN.
 */
function saveHotelDepositPolicy(PDO $db, int $actorId, string $actorRole, array $input): array
{
    require_once __DIR__ . '/hotel-management-functions.php';
    $hotelId = (int)($input['ma_khach_san'] ?? 0);

    $perm = userCanManageHotel($db, $actorId, $actorRole, $hotelId);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'] ?? 403, 'message' => $perm['message'] ?? 'Không có quyền quản lý khách sạn này.'];
    }

    $stKs = $db->prepare('SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, Ma_Doi_Tac, COALESCE(An_Danh_Muc_Chinh,0) AS An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stKs->execute([':hid' => $hotelId]);
    $ks = $stKs->fetch(PDO::FETCH_ASSOC);
    if (!$ks) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy khách sạn.'];
    }

    $mode        = trim((string)($input['loai_chinh_sach_thanh_toan'] ?? 'unverified'));
    $rawPct      = trim((string)($input['ty_le_coc'] ?? ''));
    $rawFixed    = trim((string)($input['so_tien_coc_co_dinh'] ?? ''));
    $collectTime = trim((string)($input['dieu_kien_thu_tien'] ?? 'after_hotel_confirm'));
    $deadlineMin = (int)($input['thoi_han_thanh_toan_coc_phut'] ?? 60);
    $balTime     = trim((string)($input['thoi_diem_thanh_toan_con_lai'] ?? 'at_checkin'));
    $freeCancel  = !empty($input['cho_phep_huy_mien_phi']) ? 1 : 0;
    $freeHours   = (int)($input['so_gio_truoc_checkin_mien_phi'] ?? 72);
    $latePctRaw  = trim((string)($input['ty_le_hoan_sau_han'] ?? '0'));
    $cancelText  = trim((string)($input['chinh_sach_huy'] ?? ''));
    $reqVerify   = trim((string)($input['trang_thai_xac_minh_chinh_sach'] ?? ''));
    $note        = trim((string)($input['ghi_chu_chinh_sach'] ?? ''));

    if (!in_array($mode, VALID_DEPOSIT_POLICY_MODES, true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Loại chính sách thanh toán/đặt cọc không hợp lệ.'];
    }

    $pctToSave   = null;
    $fixedToSave = null;
    if ($mode === 'deposit_percent') {
        if ($rawPct === '' || !is_numeric($rawPct) || (float)$rawPct < 1 || (float)$rawPct > 99) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Tỷ lệ đặt cọc (%) phải nằm trong khoảng từ 1% đến 99% (nếu 100% hãy chọn Thanh toán trước 100%).'];
        }
        $pctToSave = round((float)$rawPct, 2);
    } elseif ($mode === 'deposit_fixed') {
        if ($rawFixed === '' || !is_numeric($rawFixed) || (float)$rawFixed < 10000 || (float)$rawFixed > 500000000) {
            return ['success' => false, 'http_status' => 400, 'message' => 'Số tiền đặt cọc cố định phải từ 10.000 ₫ đến 500.000.000 ₫.'];
        }
        $fixedToSave = round((float)$rawFixed, 2);
    }

    if ($mode === 'no_deposit') {
        $collectTime = 'at_checkin';
        $balTime     = 'at_checkin';
    } elseif ($mode === 'prepay_100') {
        if (!in_array($collectTime, ['immediate_hold', 'after_hotel_confirm'], true)) {
            $collectTime = 'immediate_hold';
        }
        $balTime = 'not_applicable';
    } else {
        if (!in_array($collectTime, VALID_COLLECT_TIMINGS, true)) {
            $collectTime = 'after_hotel_confirm';
        }
        if (!in_array($balTime, ['at_checkin', 'before_checkin_24h'], true)) {
            $balTime = 'at_checkin';
        }
    }

    if ($deadlineMin < 5 || $deadlineMin > 2880) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thời hạn thanh toán cọc phải từ 5 đến 2880 phút (48 giờ).'];
    }
    if ($freeHours < 0 || $freeHours > 720) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Số giờ hủy miễn phí trước nhận phòng phải từ 0 đến 720 giờ (30 ngày).'];
    }
    if ($latePctRaw === '' || !is_numeric($latePctRaw) || (float)$latePctRaw < 0 || (float)$latePctRaw > 100) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Tỷ lệ hoàn tiền sau hạn miễn phí phải từ 0% đến 100%.'];
    }
    $latePct = round((float)$latePctRaw, 2);

    // Chặn tự gán chính sách đặt cọc xác minh cho khách sạn reference (Yêu cầu 8)
    if (($ks['Trang_Thai'] ?? '') === 'reference' && $mode !== 'unverified') {
        return [
            'success'     => false,
            'http_status' => 400,
            'message'     => 'Khách sạn đang ở trạng thái tham khảo (reference) chưa có hợp đồng thương mại — không được gán mức đặt cọc hoặc mở chính sách thanh toán thương mại.',
        ];
    }

    $isAdminApprover = in_array($actorRole, ['admin', 'super_admin', 'operator'], true);
    if (!$isAdminApprover && $reqVerify === 'da_xac_minh') {
        return [
            'success'     => false,
            'http_status' => 403,
            'message'     => 'Tài khoản đối tác (hotel_admin) chỉ được gửi cấu hình chờ duyệt (cho_duyet), không được tự xác minh chính sách thanh toán.',
        ];
    }

    if ($mode === 'unverified') {
        $finalVerify = 'chua_xac_minh';
    } elseif ($isAdminApprover) {
        $finalVerify = in_array($reqVerify, ['chua_xac_minh', 'cho_duyet', 'da_xac_minh'], true) ? $reqVerify : 'da_xac_minh';
    } else {
        $finalVerify = 'cho_duyet';
    }

    if ($cancelText === '') {
        $cancelText = formatCancelPolicySummary((bool)$freeCancel, $freeHours, $latePct);
    }

    $beforePolicy = getHotelDepositPolicy($db, $hotelId);
    $beforeSnap = [
        'mode'                     => $beforePolicy['mode'],
        'verify_status'            => $beforePolicy['verify_status'],
        'deposit_percent'          => $beforePolicy['deposit_percent'],
        'deposit_fixed'            => $beforePolicy['deposit_fixed'],
        'collect_timing'           => $beforePolicy['collect_timing'],
        'payment_deadline_minutes' => $beforePolicy['payment_deadline_minutes'],
        'balance_timing'           => $beforePolicy['balance_timing'],
        'free_cancel_allowed'      => $beforePolicy['free_cancel_allowed'],
        'free_cancel_hours'        => $beforePolicy['free_cancel_hours'],
        'late_refund_percent'      => $beforePolicy['late_refund_percent'],
    ];

    $stExist = $db->prepare('SELECT Ma_Chinh_Sach FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
    $stExist->execute([':hid' => $hotelId]);
    $csId = (int)$stExist->fetchColumn();

    $approvedBy = ($finalVerify === 'da_xac_minh' && $isAdminApprover) ? $actorId : null;
    $approvedAt = ($finalVerify === 'da_xac_minh' && $isAdminApprover) ? date('Y-m-d H:i:s') : null;

    if ($csId > 0) {
        $upd = $db->prepare("
            UPDATE CHINHSACH_KHACHSAN
            SET Loai_Chinh_Sach_Thanh_Toan     = :mode,
                Ty_Le_Coc                      = :pct,
                So_Tien_Coc_Co_Dinh            = :fixed,
                Dieu_Kien_Thu_Tien             = :collect,
                Thoi_Han_Thanh_Toan_Coc_Phut   = :dl_min,
                Thoi_Diem_Thanh_Toan_Con_Lai   = :bal_time,
                Cho_Phep_Huy_Mien_Phi          = :free_ok,
                So_Gio_Truoc_Checkin_Mien_Phi  = :free_h,
                Ty_Le_Hoan_Sau_Han             = :late_pct,
                Chinh_Sach_Huy                 = :huy_txt,
                Trang_Thai_Xac_Minh_Chinh_Sach = :ver_st,
                Nguoi_Cap_Nhat_Chinh_Sach      = :uid_upd,
                Ngay_Cap_Nhat_Chinh_Sach       = NOW(),
                Nguoi_Duyet_Chinh_Sach         = :uid_app,
                Ngay_Duyet_Chinh_Sach          = :dt_app
            WHERE Ma_Chinh_Sach = :csid
        ");
        $upd->execute([
            ':mode'     => $mode,
            ':pct'      => $pctToSave,
            ':fixed'    => $fixedToSave,
            ':collect'  => $collectTime,
            ':dl_min'   => $deadlineMin,
            ':bal_time' => $balTime,
            ':free_ok'  => $freeCancel,
            ':free_h'   => $freeHours,
            ':late_pct' => $latePct,
            ':huy_txt'  => $cancelText,
            ':ver_st'   => $finalVerify,
            ':uid_upd'  => $actorId,
            ':uid_app'  => $approvedBy,
            ':dt_app'   => $approvedAt,
            ':csid'     => $csId,
        ]);
    } else {
        $ins = $db->prepare("
            INSERT INTO CHINHSACH_KHACHSAN (
                Ma_Khach_San, Chinh_Sach_Huy,
                Loai_Chinh_Sach_Thanh_Toan, Ty_Le_Coc, So_Tien_Coc_Co_Dinh,
                Dieu_Kien_Thu_Tien, Thoi_Han_Thanh_Toan_Coc_Phut, Thoi_Diem_Thanh_Toan_Con_Lai,
                Cho_Phep_Huy_Mien_Phi, So_Gio_Truoc_Checkin_Mien_Phi, Ty_Le_Hoan_Sau_Han,
                Trang_Thai_Xac_Minh_Chinh_Sach, Nguoi_Cap_Nhat_Chinh_Sach, Ngay_Cap_Nhat_Chinh_Sach,
                Nguoi_Duyet_Chinh_Sach, Ngay_Duyet_Chinh_Sach
            ) VALUES (
                :hid, :huy_txt,
                :mode, :pct, :fixed,
                :collect, :dl_min, :bal_time,
                :free_ok, :free_h, :late_pct,
                :ver_st, :uid_upd, NOW(),
                :uid_app, :dt_app
            )
        ");
        $ins->execute([
            ':hid'      => $hotelId,
            ':huy_txt'  => $cancelText,
            ':mode'     => $mode,
            ':pct'      => $pctToSave,
            ':fixed'    => $fixedToSave,
            ':collect'  => $collectTime,
            ':dl_min'   => $deadlineMin,
            ':bal_time' => $balTime,
            ':free_ok'  => $freeCancel,
            ':free_h'   => $freeHours,
            ':late_pct' => $latePct,
            ':ver_st'   => $finalVerify,
            ':uid_upd'  => $actorId,
            ':uid_app'  => $approvedBy,
            ':dt_app'   => $approvedAt,
        ]);
    }

    // Đồng bộ trường tóm tắt trên DOITAC (nếu có) khi chính sách đã được xác minh
    if ($finalVerify === 'da_xac_minh' && !empty($ks['Ma_Doi_Tac'])) {
        $dtPayMap = match ($mode) {
            'no_deposit' => 'pay_at_hotel',
            'prepay_100' => ($collectTime === 'immediate_hold' ? 'full_prepay' : 'pay_after_confirm'),
            default      => 'deposit_30',
        };
        $db->prepare('UPDATE DOITAC SET Chinh_Sach_Thanh_Toan = :p, Thoi_Han_Giu_Cho_Phut = :hm WHERE Ma_Doi_Tac = :pid')
           ->execute([':p' => $dtPayMap, ':hm' => min(1440, $deadlineMin), ':pid' => (int)$ks['Ma_Doi_Tac']]);
    }

    $afterSnap = [
        'mode'                     => $mode,
        'verify_status'            => $finalVerify,
        'deposit_percent'          => $pctToSave,
        'deposit_fixed'            => $fixedToSave,
        'collect_timing'           => $collectTime,
        'payment_deadline_minutes' => $deadlineMin,
        'balance_timing'           => $balTime,
        'free_cancel_allowed'      => (bool)$freeCancel,
        'free_cancel_hours'        => $freeHours,
        'late_refund_percent'      => $latePct,
    ];

    $insLog = $db->prepare("
        INSERT INTO LICH_SU_CHINH_SACH_THANH_TOAN (
            Ma_Khach_San, Hanh_Dong, Chinh_Sach_Truoc, Chinh_Sach_Sau,
            Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
        ) VALUES (
            :hid, :act, :prev_json, :next_json,
            :uid, :urole, :note
        )
    ");
    $insLog->execute([
        ':hid'       => $hotelId,
        ':act'       => $finalVerify === 'da_xac_minh' ? 'xac_minh_chinh_sach' : ($isAdminApprover ? 'cap_nhat_admin' : 'cap_nhat_doi_tac'),
        ':prev_json' => json_encode($beforeSnap, JSON_UNESCAPED_UNICODE),
        ':next_json' => json_encode($afterSnap, JSON_UNESCAPED_UNICODE),
        ':uid'       => $actorId,
        ':urole'     => $actorRole,
        ':note'      => $note !== '' ? mb_substr($note, 0, 500, 'UTF-8') : getDepositPolicyModeLabel($mode, $pctToSave, $fixedToSave),
    ]);

    return [
        'success'       => true,
        'http_status'   => 200,
        'verify_status' => $finalVerify,
        'message'       => 'Đã lưu cấu hình chính sách đặt cọc & thanh toán (' . getDepositPolicyModeLabel($mode, $pctToSave, $fixedToSave) . ' · Trạng thái: ' . $finalVerify . '). Các đơn đã tạo trước đó giữ nguyên snapshot không bị thay đổi.',
    ];
}

function getHotelDepositPolicyHistory(PDO $db, int $hotelId, int $limit = 15): array
{
    try {
        $st = $db->prepare("
            SELECT l.*, u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
            FROM LICH_SU_CHINH_SACH_THANH_TOAN l
            LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Ma_Nguoi_Thuc_Hien
            WHERE l.Ma_Khach_San = :hid
            ORDER BY l.Ma_Lich_Su DESC
            LIMIT " . max(1, min(50, $limit)) . "
        ");
        $st->execute([':hid' => $hotelId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Tính số tiền hoàn khi hủy đơn dựa trên Snapshot_Chinh_Sach_Huy đã khóa trên DATPHONG
 * kết hợp ưu đãi chính sách hủy theo hạng thành viên (CAU_HINH_HANG_THANH_VIEN) khi được Admin Tổng kích hoạt.
 * - Khi Kich_Hoat = 0 hoặc Kich_Hoat_Chinh_Sach_Huy = 0: giữ nguyên 100% chính sách hủy tiêu chuẩn của khách sạn.
 * - Khi được kích hoạt: mở rộng mốc hủy miễn phí thêm Gio_Huy_Mien_Phi_Them giờ và/hoặc nâng sàn hoàn tiền muộn
 *   lên max(base_late_refund_pct, Ty_Le_Hoan_Tien_Uu_Dai) để thành viên không bao giờ thiệt hơn chính sách gốc.
 * Nếu đơn lịch sử chưa có Snapshot_Chinh_Sach_Huy thì giữ nguyên quy tắc cũ calculateCancelRefund().
 */
function calculateBookingCancelRefundByPolicy(array $dp, float $netPaid, ?int $nowTs = null, ?PDO $db = null): array
{
    $netPaid = round(max(0.0, $netPaid), 2);
    if ($netPaid <= 0.0) {
        return [
            'refund_pct'          => 0,
            'base_refund_pct'     => 0,
            'refund_amount'       => 0.0,
            'fee_amount'          => 0.0,
            'hours_before'        => 0,
            'policy_label'        => 'Chưa phát sinh khoản thu ròng cần hoàn',
            'tier_policy_applied' => false,
            'tier_cancel_policy'  => null,
        ];
    }

    // Đánh giá chính sách hủy theo hạng (config-driven; mặc định inactive khi Kich_Hoat=0)
    $tierCancel = null;
    if (isset($dp['_tier_cancel_policy']) && is_array($dp['_tier_cancel_policy'])) {
        $tierCancel = $dp['_tier_cancel_policy'];
    } else {
        $pdo = ($db instanceof PDO)
            ? $db
            : ((isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) ? $GLOBALS['db'] : null);
        $userId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
        if ($pdo instanceof PDO && $userId > 0) {
            if (!function_exists('boEvaluateTierCancelPolicy') && is_file(__DIR__ . '/loyalty-functions.php')) {
                require_once __DIR__ . '/loyalty-functions.php';
            }
            if (function_exists('boEvaluateTierCancelPolicy')) {
                try {
                    $tierCancel = boEvaluateTierCancelPolicy($pdo, $userId);
                } catch (Throwable $e) {
                    $tierCancel = null;
                }
            }
        }
    }

    $tierActive    = is_array($tierCancel) && !empty($tierCancel['active']);
    $tierExtraHrs  = $tierActive ? max(0, (int)($tierCancel['extra_free_cancel_hours'] ?? 0)) : 0;
    $tierPrefPct   = ($tierActive && isset($tierCancel['preferential_refund_pct']) && $tierCancel['preferential_refund_pct'] !== null)
        ? round(max(0.0, min(100.0, (float)$tierCancel['preferential_refund_pct'])), 2)
        : null;
    $tierNameLabel = $tierActive ? trim((string)($tierCancel['tier_name'] ?? 'Thành viên')) : '';

    $now       = $nowTs ?? time();
    $checkinTs = strtotime(((string)($dp['Ngay_Nhan_Phong'] ?? date('Y-m-d'))) . ' 14:00:00');
    $hoursLeft = ($checkinTs !== false) ? (($checkinTs - $now) / 3600.0) : 0.0;

    $snapRaw = $dp['Snapshot_Chinh_Sach_Huy'] ?? null;
    $snap    = (is_string($snapRaw) && trim($snapRaw) !== '') ? json_decode($snapRaw, true) : null;

    if (!is_array($snap)) {
        if (function_exists('calculateCancelRefund')) {
            $base = calculateCancelRefund((string)($dp['Ngay_Nhan_Phong'] ?? date('Y-m-d')), $netPaid);
            $basePct   = round((float)($base['refund_pct'] ?? 0.0), 2);
            $finalPct  = $basePct;
            $label     = (string)($base['policy_label'] ?? '');
            $applied   = false;

            if ($tierActive) {
                $effectiveFreeHrs = max(0, 72 - $tierExtraHrs);
                if ($tierExtraHrs > 0 && $hoursLeft >= $effectiveFreeHrs && $finalPct < 100.0) {
                    $finalPct = 100.0;
                    $applied  = true;
                    $label    = "Hủy trước nhận phòng >= {$effectiveFreeHrs} giờ (gia hạn +{$tierExtraHrs} giờ ưu đãi {$tierNameLabel}) — hoàn 100%";
                } elseif ($tierPrefPct !== null && $tierPrefPct > $finalPct) {
                    $finalPct = $tierPrefPct;
                    $applied  = true;
                    $pctStr   = rtrim(rtrim(number_format($finalPct, 2, '.', ''), '0'), '.');
                    $label    = "Áp dụng tỷ lệ hoàn tiền ưu đãi {$tierNameLabel} — hoàn {$pctStr}%";
                }
            }

            $refundAmt = min($netPaid, round($netPaid * ($finalPct / 100.0)));
            $feeAmt    = round(max(0.0, $netPaid - $refundAmt), 2);

            return array_merge($base, [
                'refund_pct'          => $finalPct,
                'base_refund_pct'     => $basePct,
                'refund_amount'       => $refundAmt,
                'fee_amount'          => $feeAmt,
                'hours_before'        => round($hoursLeft, 1),
                'policy_label'        => $label,
                'tier_policy_applied' => $applied,
                'tier_cancel_policy'  => $tierCancel,
            ]);
        }

        return [
            'refund_pct'          => 0,
            'base_refund_pct'     => 0,
            'refund_amount'       => 0.0,
            'fee_amount'          => $netPaid,
            'hours_before'        => round($hoursLeft, 1),
            'policy_label'        => 'Không hoàn tiền',
            'tier_policy_applied' => false,
            'tier_cancel_policy'  => $tierCancel,
        ];
    }

    $freeOk    = !empty($snap['free_cancel_allowed']);
    $freeHours = max(0, (int)($snap['free_cancel_hours'] ?? 72));
    $latePct   = max(0.0, min(100.0, (float)($snap['late_refund_percent'] ?? 0.0)));

    // 1. Tính theo chính sách gốc của khách sạn đã khóa trên đơn
    if ($freeOk && $hoursLeft >= $freeHours) {
        $basePct   = 100.0;
        $baseLabel = "Hủy trước nhận phòng >= {$freeHours} giờ — hoàn 100% theo chính sách đã khóa trên đơn";
    } else {
        $basePct   = $latePct;
        $baseLabel = $basePct > 0
            ? ("Hủy sau mốc miễn phí ({$freeHours} giờ) — hoàn {$basePct}% theo chính sách đơn")
            : 'Hủy ngoài thời hạn miễn phí / gói không hoàn — không hoàn tiền cọc';
    }

    $finalPct          = $basePct;
    $label             = $baseLabel;
    $tierPolicyApplied = false;

    // 2. Nếu chính sách hủy theo hạng đang kích hoạt, áp dụng phần có lợi hơn cho thành viên
    if ($tierActive) {
        $effectiveFreeHours = $freeOk ? max(0, $freeHours - $tierExtraHrs) : $freeHours;
        $effectiveLatePct   = ($tierPrefPct !== null) ? max($latePct, $tierPrefPct) : $latePct;

        if ($freeOk && $tierExtraHrs > 0 && $hoursLeft >= $effectiveFreeHours && $basePct < 100.0) {
            $finalPct          = 100.0;
            $tierPolicyApplied = true;
            $label             = "Hủy trước nhận phòng >= {$effectiveFreeHours} giờ (mốc gốc {$freeHours} giờ, gia hạn +{$tierExtraHrs} giờ ưu đãi {$tierNameLabel}) — hoàn 100%";
        } elseif ($effectiveLatePct > $finalPct) {
            $finalPct          = $effectiveLatePct;
            $tierPolicyApplied = true;
            $pctStr            = rtrim(rtrim(number_format($finalPct, 2, '.', ''), '0'), '.');
            $label             = "Hủy sau mốc miễn phí ({$freeHours} giờ) — hoàn {$pctStr}% theo ưu đãi {$tierNameLabel}";
        }
    }

    $refundAmt = min($netPaid, round($netPaid * ($finalPct / 100.0)));
    $feeAmt    = round(max(0.0, $netPaid - $refundAmt), 2);

    return [
        'refund_pct'          => $finalPct,
        'base_refund_pct'     => $basePct,
        'refund_amount'       => $refundAmt,
        'fee_amount'          => $feeAmt,
        'hours_before'        => round($hoursLeft, 1),
        'policy_label'        => $label,
        'tier_policy_applied' => $tierPolicyApplied,
        'tier_cancel_policy'  => $tierCancel,
    ];
}
