<?php
require_once __DIR__ . '/commission-functions.php';
/**
 * includes/booking-management-functions.php
 * Nghiệp vụ quản lý đơn đặt phòng dành cho Chủ khách sạn/Đối tác (hotel_admin) & Quản trị viên (admin).
 *
 * Nguyên tắc bảo mật & nghiệp vụ:
 * - Chỉ hotel_admin (khách sạn sở hữu qua DOITAC hoặc phân công qua PHANCONG_ADMIN_KHACHSAN) và admin được truy cập.
 * - Chỉ cho phép các bước chuyển trạng thái hợp lệ:
 *     cho_xac_nhan -> da_xac_nhan -> da_nhan_phong -> da_tra_phong
 * - Không cho phép đối tác tự ghi nhận thanh toán VNPay thành công, hoàn tiền, sửa số tiền, tồn phòng hay xóa cứng đơn.
 */

require_once __DIR__ . '/hotel-management-functions.php';
require_once __DIR__ . '/inventory-functions.php';
require_once __DIR__ . '/payment-functions.php';
require_once __DIR__ . '/service-functions.php';
if (is_file(__DIR__ . '/deposit-policy-functions.php')) {
    require_once __DIR__ . '/deposit-policy-functions.php';
}
if (is_file(__DIR__ . '/coupon-functions.php')) {
    require_once __DIR__ . '/coupon-functions.php';
}
if (is_file(__DIR__ . '/data-scope-functions.php')) {
    require_once __DIR__ . '/data-scope-functions.php';
}
if (is_file(__DIR__ . '/booking-hold-functions.php')) {
    require_once __DIR__ . '/booking-hold-functions.php';
}
if (is_file(__DIR__ . '/physical-room-functions.php')) {
    require_once __DIR__ . '/physical-room-functions.php';
}

function formatBookingAmountSafe(float $amount): string
{
    if (function_exists('formatPrice')) {
        return formatPrice($amount);
    }
    return number_format($amount, 0, ',', '.') . ' ₫';
}

function formatBookingDateSafe(?string $dateStr, bool $withTime = false): string
{
    $raw = trim((string)$dateStr);
    if ($raw === '') {
        return '—';
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return $raw;
    }
    return date($withTime ? 'd/m/Y H:i' : 'd/m/Y', $ts);
}

/**
 * [BC158] Ghi nhật ký kiểm toán vòng đời đơn đặt phòng (Check-in / Check-out / Xác nhận / Từ chối / Giải phóng giữ chỗ)
 * vào file JSONL nội bộ, không yêu cầu thay đổi schema CSDL.
 */
function logBookingLifecycleAuditEvent(array $event): void
{
    try {
        $logDir = dirname(__DIR__, 2) . '/runtime_logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $payload = array_merge([
            'timestamp' => date('c'),
            'db_name'   => defined('DB_NAME') ? DB_NAME : null,
        ], $event);
        @file_put_contents(
            $logDir . '/booking_lifecycle_audit.jsonl',
            json_encode($payload, JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    } catch (Throwable $e) {
        // Không làm gián đoạn luồng nghiệp vụ nếu không ghi được log file
    }
}

/**
 * [BC158] Lấy giờ nhận/trả phòng tiêu chuẩn từ CHINHSACH_KHACHSAN (fallback 14:00 / 12:00).
 */
function getHotelCheckinCheckoutTimes(PDO $db, int $hotelId, ?array $preloadedRow = null): array
{
    $ci = trim((string)($preloadedRow['Gio_Nhan_Phong'] ?? ''));
    $co = trim((string)($preloadedRow['Gio_Tra_Phong'] ?? ''));
    if ($ci === '' && $co === '' && $hotelId > 0) {
        try {
            $st = $db->prepare('SELECT Gio_Nhan_Phong, Gio_Tra_Phong FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
            $st->execute([':hid' => $hotelId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $ci = trim((string)($row['Gio_Nhan_Phong'] ?? ''));
                $co = trim((string)($row['Gio_Tra_Phong'] ?? ''));
            }
        } catch (Throwable $e) {
        }
    }
    $normTime = static function (string $t, string $fallback): string {
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t)) {
            return $fallback;
        }
        return strlen($t) === 5 ? ($t . ':00') : $t;
    };
    return [
        'checkin_time'  => $normTime($ci, '14:00:00'),
        'checkout_time' => $normTime($co, '12:00:00'),
    ];
}

/**
 * [BC158] Hàm đánh giá tập trung toàn bộ điều kiện vòng đời đơn đặt phòng (dùng chung cho Backend & UI):
 * - Chặn xác nhận đơn quá hạn giữ chỗ chưa thanh toán (#465), đơn quá ngày lưu trú (#429/#3/#4), hoặc chưa đáp ứng chính sách cọc/trả trước.
 * - Chặn Check-in sớm trước ngày nhận phòng (#427) hoặc quá ngày trả phòng (#2) và kiểm tra điều kiện thanh toán trước khi nhận phòng.
 * - Chặn Check-out trước ngày nhận phòng; cảnh báo trả phòng sớm & công nợ chưa thu đủ tại quầy.
 * - Đồng bộ điều kiện No-Show (sau Gio_Nhan_Phong + 2 giờ) giữa backend và hiển thị nút trên UI.
 */
function evaluateBookingLifecycleState(
    PDO $db,
    array $dp,
    array $payInfo,
    ?array $hotelPolicy = null,
    ?int $nowTs = null
): array {
    $now         = $nowTs ?? time();
    $todayYmd    = date('Y-m-d', $now);
    $hotelId     = (int)($dp['Ma_Khach_San'] ?? 0);
    $status      = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
    $payStatus   = (string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan');
    $checkinYmd  = substr(trim((string)($dp['Ngay_Nhan_Phong'] ?? '')), 0, 10);
    $checkoutYmd = substr(trim((string)($dp['Ngay_Tra_Phong'] ?? '')), 0, 10);

    $times          = getHotelCheckinCheckoutTimes($db, $hotelId, $dp);
    $checkinTimeStr = $times['checkin_time'];
    $checkoutTimeStr = $times['checkout_time'];

    $todayMidTs    = strtotime($todayYmd . ' 00:00:00');
    $ciMidTs       = $checkinYmd !== '' ? strtotime($checkinYmd . ' 00:00:00') : false;
    $coMidTs       = $checkoutYmd !== '' ? strtotime($checkoutYmd . ' 00:00:00') : false;
    $daysUntilCi   = ($ciMidTs !== false && $todayMidTs !== false) ? (int)round(($ciMidTs - $todayMidTs) / 86400) : 0;
    $daysUntilCo   = ($coMidTs !== false && $todayMidTs !== false) ? (int)round(($coMidTs - $todayMidTs) / 86400) : 0;

    $confirmedPaid = round(max(0.0, (float)($payInfo['da_thanh_toan_gop'] ?? ($payInfo['da_thanh_toan'] ?? 0.0))), 2);
    $netPaid       = round(max(0.0, (float)($payInfo['da_thanh_toan'] ?? 0.0)), 2);
    $remaining     = round(max(0.0, (float)($payInfo['con_lai'] ?? 0.0)), 2);

    $isUnpaid         = in_array($payStatus, ['chua_thanh_toan', 'cho_xac_nhan_coc', 'that_bai'], true) && $confirmedPaid <= 0.01;
    $holdRaw          = trim((string)($dp['Thoi_Han_Giu_Cho'] ?? ''));
    $holdExpiresTs    = $holdRaw !== '' ? strtotime($holdRaw) : false;
    $isHoldExpired    = ($holdExpiresTs !== false && $holdExpiresTs < $now);
    $alreadyReleased  = ((int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1);
    $hasHotelConf     = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? '')) !== '';

    $isBeforeCheckin     = ($checkinYmd !== '' && $todayYmd < $checkinYmd);
    $isCheckinDay        = ($checkinYmd !== '' && $todayYmd === $checkinYmd);
    $isStayEnded         = ($checkoutYmd !== '' && $checkoutYmd < $todayYmd);
    $isPastOrAtCheckout  = ($checkoutYmd !== '' && $todayYmd >= $checkoutYmd);
    $isDuringStay        = ($checkinYmd !== '' && $checkoutYmd !== '' && $todayYmd >= $checkinYmd && $todayYmd < $checkoutYmd);

    $isExpiredUnpaidHold = ($status === 'cho_xac_nhan' && !$alreadyReleased && !$hasHotelConf && $isUnpaid && $isHoldExpired);
    $isPastStayPending   = ($status === 'cho_xac_nhan' && $isStayEnded);
    $isPastStayConfirmed = ($status === 'da_xac_nhan' && $isStayEnded);
    $isOverdueInHouse    = ($status === 'da_nhan_phong' && $checkoutYmd !== '' && $todayYmd > $checkoutYmd);

    if ($hotelPolicy === null && $hotelId > 0 && function_exists('getHotelDepositPolicy')) {
        $hotelPolicy = getHotelDepositPolicy($db, $hotelId);
    }
    $lockedDepMode = trim((string)($dp['Chinh_Sach_Coc_Ap_Dung'] ?? ''));
    $effectiveMode = $lockedDepMode !== '' ? $lockedDepMode : (string)($hotelPolicy['mode'] ?? '');
    $collectTiming = (string)($hotelPolicy['collect_timing'] ?? 'immediate_hold');
    $requiresUpfrontPay = in_array($effectiveMode, ['deposit_percent', 'deposit_fixed', 'prepay_100'], true)
        && $collectTiming !== 'after_hotel_confirm';

    $ciFmt   = formatBookingDateSafe($checkinYmd, false);
    $coFmt   = formatBookingDateSafe($checkoutYmd, false);
    $holdFmt = formatBookingDateSafe($holdRaw, true);

    // 1. Xác nhận đơn (cho_xac_nhan -> da_xac_nhan)
    $canConfirm         = false;
    $confirmBlockReason = '';
    if ($status === 'cho_xac_nhan') {
        if ($isExpiredUnpaidHold) {
            $confirmBlockReason = 'Đơn đặt phòng đã quá thời hạn giữ chỗ (' . $holdFmt . ') và chưa thanh toán, không thể xác nhận. Vui lòng giải phóng giữ chỗ quá hạn hoặc từ chối đơn.';
        } elseif ($isStayEnded) {
            $confirmBlockReason = ($netPaid > 0.01)
                ? 'Đơn đã quá ngày trả phòng (' . $coFmt . ') nhưng đã ghi nhận thanh toán ' . formatBookingAmountSafe($netPaid) . '. Không thể xác nhận mới — vui lòng từ chối đơn để tạo yêu cầu hoàn cọc/đối soát.'
                : 'Đơn đã quá ngày trả phòng (' . $coFmt . ') và chưa thanh toán, không thể xác nhận. Vui lòng từ chối để đóng đơn quá hạn.';
        } elseif ($isUnpaid && $requiresUpfrontPay) {
            $confirmBlockReason = 'Đơn đặt phòng thuộc chính sách đặt cọc/thanh toán trước khi xác nhận nhưng chưa ghi nhận thanh toán hợp lệ, không thể chuyển sang Đã xác nhận.';
        } else {
            $canConfirm = true;
        }
    }

    // 2. Giải phóng giữ chỗ quá hạn đơn lẻ (chỉ cho đơn chưa thanh toán quá hạn giữ chỗ)
    $canReleaseExpiredHold = $isExpiredUnpaidHold;

    // 3. Từ chối đơn (cho_xac_nhan -> da_huy)
    $canReject     = ($status === 'cho_xac_nhan');
    $rejectWarning = '';
    if ($canReject && $netPaid > 0.01) {
        $rejectWarning = 'Đơn đã ghi nhận thanh toán ' . formatBookingAmountSafe($netPaid) . '. Từ chối sẽ giải phóng tồn phòng và tạo yêu cầu hoàn tiền (Chờ xử lý), không tự động hoàn tiền.';
    }

    // 4. Check-in (da_xac_nhan -> da_nhan_phong)
    $canCheckin         = false;
    $checkinBlockReason = '';
    $checkinWarning     = '';
    $checkinTimingNote  = '';
    if ($status === 'da_xac_nhan') {
        if ($isBeforeCheckin) {
            $checkinBlockReason = 'Chưa đến ngày nhận phòng (' . $ciFmt . ' — còn ' . $daysUntilCi . ' ngày). Chỉ được phép Check-in từ ngày ' . $ciFmt . ' trở đi.';
        } elseif ($isPastOrAtCheckout) {
            $checkinBlockReason = 'Đơn đã qua thời hạn lưu trú (' . $ciFmt . ' → ' . $coFmt . '), không thể Check-in. Vui lòng xử lý No-Show hoặc đối soát với bộ phận vận hành.';
        } elseif ($effectiveMode === 'prepay_100' && $remaining > 0.01) {
            $checkinBlockReason = 'Đơn áp dụng chính sách Thanh toán trước 100% nhưng vẫn còn thiếu ' . formatBookingAmountSafe($remaining) . ', chưa đủ điều kiện Check-in.';
        } elseif (in_array($effectiveMode, ['deposit_percent', 'deposit_fixed'], true) && $isUnpaid) {
            $checkinBlockReason = 'Đơn yêu cầu đặt cọc trước nhưng chưa ghi nhận thanh toán hợp lệ, chưa đủ điều kiện Check-in.';
        } else {
            $canCheckin = true;
            $stdCiTs = $checkinYmd !== '' ? strtotime($checkinYmd . ' ' . $checkinTimeStr) : false;
            if ($isCheckinDay && $stdCiTs !== false && $now < $stdCiTs) {
                $checkinTimingNote = 'Nhận phòng sớm (trước giờ chuẩn ' . substr($checkinTimeStr, 0, 5) . ')';
            } elseif ($checkinYmd !== '' && $todayYmd > $checkinYmd) {
                $checkinTimingNote = 'Nhận phòng muộn (sau ngày dự kiến ' . $ciFmt . ')';
            }
            if ($remaining > 0.01) {
                $checkinWarning = 'Khách còn phải thanh toán tại quầy ' . formatBookingAmountSafe($remaining) . ' (hệ thống không tự ghi nhận thu tiền mặt).';
            }
        }
    }

    // 5. Check-out (da_nhan_phong -> da_tra_phong)
    $canCheckout         = false;
    $checkoutBlockReason = '';
    $checkoutWarning     = '';
    $isEarlyCheckout     = false;
    if ($status === 'da_nhan_phong') {
        if ($isBeforeCheckin) {
            $checkoutBlockReason = 'Chưa đến ngày nhận phòng (' . $ciFmt . '), không thể thực hiện Check-out trước thời gian lưu trú.';
        } else {
            $canCheckout = true;
            $coWarns = [];
            if ($checkoutYmd !== '' && $todayYmd < $checkoutYmd) {
                $isEarlyCheckout = true;
                $coWarns[] = 'Trả phòng sớm trước ngày dự kiến (' . $coFmt . ') — giữ nguyên công nợ/hóa đơn, không tự động hoàn tiền.';
            }
            if ($remaining > 0.01) {
                $coWarns[] = 'Còn số dư ' . formatBookingAmountSafe($remaining) . ' cần đối soát thu đủ tại quầy trước khi hoàn tất trả phòng.';
            }
            $checkoutWarning = implode(' ', $coWarns);
        }
    }

    // 6. No-Show (đồng bộ 100% quy tắc backend: sau Gio_Nhan_Phong + 2 giờ)
    $graceHours       = 2;
    $noShowAllowedTs  = ($checkinYmd !== '') ? (strtotime($checkinYmd . ' ' . $checkinTimeStr) + ($graceHours * 3600)) : false;
    $noShowAllowedAt  = ($noShowAllowedTs !== false) ? date('d/m/Y H:i', $noShowAllowedTs) : '';
    $canNoShow        = ($status === 'da_xac_nhan' && $noShowAllowedTs !== false && $now >= $noShowAllowedTs);
    $noShowBlockReason = '';
    if ($status === 'da_xac_nhan' && !$canNoShow) {
        $noShowBlockReason = 'No-Show chỉ mở sau giờ nhận phòng + ' . $graceHours . ' giờ (từ ' . $noShowAllowedAt . ').';
    }

    // 7. Nhãn tiến độ/cảnh báo tiếng Việt (thay thế hoàn toàn raw enum trên giao diện Lễ tân & Booking)
    $scheduleLabel = 'Theo lịch lưu trú';
    $scheduleClass = 'ha-badge--slate';
    if ($isExpiredUnpaidHold) {
        $scheduleLabel = 'Quá hạn giữ chỗ · Chưa TT';
        $scheduleClass = 'ha-badge--red';
    } elseif ($isPastStayPending && $netPaid > 0.01) {
        $scheduleLabel = 'Quá ngày lưu trú · Đã cọc';
        $scheduleClass = 'ha-badge--red';
    } elseif ($isPastStayPending) {
        $scheduleLabel = 'Quá ngày lưu trú · Chưa TT';
        $scheduleClass = 'ha-badge--red';
    } elseif ($isPastStayConfirmed) {
        $scheduleLabel = 'Quá ngày lưu trú · Chưa nhận';
        $scheduleClass = 'ha-badge--red';
    } elseif ($isOverdueInHouse) {
        $scheduleLabel = 'Quá hạn trả phòng';
        $scheduleClass = 'ha-badge--red';
    } elseif ($status === 'da_xac_nhan' && $isBeforeCheckin) {
        $scheduleLabel = 'Chưa đến ngày nhận · còn ' . $daysUntilCi . ' ngày';
        $scheduleClass = 'ha-badge--amber';
    } elseif ($status === 'da_xac_nhan' && $isCheckinDay) {
        $scheduleLabel = 'Nhận phòng hôm nay';
        $scheduleClass = 'ha-badge--blue';
    } elseif ($status === 'da_xac_nhan' && $isDuringStay) {
        $scheduleLabel = 'Đang trong kỳ lưu trú (nhận muộn)';
        $scheduleClass = 'ha-badge--amber';
    } elseif ($status === 'da_nhan_phong' && $checkoutYmd === $todayYmd) {
        $scheduleLabel = 'Trả phòng hôm nay';
        $scheduleClass = 'ha-badge--amber';
    } elseif ($status === 'da_nhan_phong') {
        $scheduleLabel = 'Đang lưu trú';
        $scheduleClass = 'ha-badge--purple';
    } elseif ($status === 'da_tra_phong') {
        $scheduleLabel = 'Đã hoàn tất lưu trú';
        $scheduleClass = 'ha-badge--green';
    } elseif ($status === 'da_huy') {
        $scheduleLabel = $alreadyReleased ? 'Đã hủy · Đã trả tồn' : 'Đã hủy';
        $scheduleClass = 'ha-badge--slate';
    } elseif ($status === 'cho_xac_nhan') {
        $scheduleLabel = 'Chờ khách sạn xác nhận';
        $scheduleClass = 'ha-badge--amber';
    }

    $isOverdue = $isExpiredUnpaidHold || $isPastStayPending || $isPastStayConfirmed || $isOverdueInHouse;
    $bookingIdVal = (int)($dp['Ma_Dat_Phong'] ?? 0);
    $isProtectedBooking = function_exists('boIsProtectedBookingHoldId')
        ? boIsProtectedBookingHoldId($bookingIdVal)
        : (function_exists('isProtectedBookingHoldId')
            ? isProtectedBookingHoldId($bookingIdVal)
            : in_array($bookingIdVal, [2, 3, 4, 427, 429, 465], true));
    $protectedHoldNote = $isProtectedBooking
        ? 'Đơn #' . $bookingIdVal . ' thuộc danh sách bảo vệ — không quét/giải phóng tự động; chỉ Quản trị viên mới được ghi đè kèm lý do.'
        : '';

    return [
        'today_ymd'                => $todayYmd,
        'checkin_ymd'              => $checkinYmd,
        'checkout_ymd'             => $checkoutYmd,
        'checkin_time'             => substr($checkinTimeStr, 0, 5),
        'checkout_time'            => substr($checkoutTimeStr, 0, 5),
        'days_until_checkin'       => $daysUntilCi,
        'days_until_checkout'      => $daysUntilCo,
        'is_unpaid'                => $isUnpaid,
        'is_hold_expired'          => $isHoldExpired,
        'is_expired_unpaid_hold'   => $isExpiredUnpaidHold,
        'is_stay_ended'            => $isStayEnded,
        'is_past_stay_pending'     => $isPastStayPending,
        'is_past_stay_confirmed'   => $isPastStayConfirmed,
        'is_overdue_inhouse'       => $isOverdueInHouse,
        'is_overdue'               => $isOverdue,
        'is_before_checkin'        => $isBeforeCheckin,
        'is_during_stay'           => $isDuringStay,
        'is_early_checkout'        => $isEarlyCheckout,
        'is_protected_booking'     => $isProtectedBooking,
        'protected_hold_note'      => $protectedHoldNote,
        'remaining_balance'        => $remaining,
        'can_confirm'              => $canConfirm,
        'confirm_block_reason'     => $confirmBlockReason,
        'can_release_expired_hold' => $canReleaseExpiredHold,
        'can_reject'               => $canReject,
        'reject_warning'           => $rejectWarning,
        'can_checkin'              => $canCheckin,
        'checkin_block_reason'     => $checkinBlockReason,
        'checkin_warning'          => $checkinWarning,
        'checkin_timing_note'      => $checkinTimingNote,
        'can_checkout'             => $canCheckout,
        'checkout_block_reason'    => $checkoutBlockReason,
        'checkout_warning'         => $checkoutWarning,
        'can_no_show'              => $canNoShow,
        'no_show_allowed_at'       => $noShowAllowedAt,
        'no_show_block_reason'     => $noShowBlockReason,
        'schedule_badge_label'     => $scheduleLabel,
        'schedule_badge_class'     => $scheduleClass,
    ];
}

/**
 * [BC158 + BC163] Tổng hợp cảnh báo vận hành booking theo phạm vi khách sạn và phạm vi dữ liệu chuẩn hóa.
 */
function getHotelBookingAlertsSummary(PDO $db, array $hotelIds, ?int $nowTs = null, ?string $dataScope = null): array
{
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $hotelIds), static fn(int $id): bool => $id > 0)));
    $counts = [
        'expired_unpaid_holds'     => 0,
        'past_stay_paid_pending'   => 0,
        'past_stay_unpaid_pending' => 0,
        'past_stay_confirmed'      => 0,
        'overdue_inhouse'          => 0,
        'pending_actionable'       => 0,
        'total_overdue_issues'     => 0,
    ];
    if (empty($cleanIds)) {
        return ['counts' => $counts, 'alerts' => []];
    }

    $now      = $nowTs ?? time();
    $todayYmd = date('Y-m-d', $now);
    $nowSql   = date('Y-m-d H:i:s', $now);
    $inSql    = implode(',', $cleanIds);
    $hParam   = count($cleanIds) === 1 ? ('&hotel_id=' . $cleanIds[0]) : '';
    $hParamQ  = count($cleanIds) === 1 ? ('?hotel_id=' . $cleanIds[0]) : '';

    $scopeWhereSql = '';
    $scopeParam    = '';
    if ($dataScope !== null && function_exists('boNormalizeDataScope') && function_exists('boBuildBookingScopeWhere')) {
        $normScope     = boNormalizeDataScope($dataScope, 'operational');
        $scopeWhereSql = ' AND ' . boBuildBookingScopeWhere('dp', 'k', $normScope);
        $scopeParam    = '&data_scope=' . urlencode($normScope);
    }

    try {
        $st = $db->prepare("
            SELECT dp.Ma_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                   dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.Thoi_Han_Giu_Cho,
                   COALESCE(dp.Da_Giai_Phong_Giu_Cho, 0) AS Da_Giai_Phong_Giu_Cho,
                   COALESCE(dp.Ma_Xac_Nhan_Khach_San, '') AS Ma_Xac_Nhan_Khach_San,
                   COALESCE((SELECT SUM(tt.So_Tien) FROM THANHTOAN tt WHERE tt.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tt.Trang_Thai = 'thanh_cong'), 0) AS Paid_Sum
            FROM DATPHONG dp
            JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE dp.Ma_Khach_San IN ({$inSql})
              AND dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong')
              {$scopeWhereSql}
        ");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stCode   = (string)$r['Trang_Thai_Dat_Phong'];
            $payCode  = (string)($r['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan');
            $paidSum  = (float)($r['Paid_Sum'] ?? 0);
            $isPaid   = ($paidSum > 0.01 || in_array($payCode, ['dat_coc', 'da_thanh_toan'], true));
            $coYmd    = substr((string)($r['Ngay_Tra_Phong'] ?? ''), 0, 10);
            $holdRaw  = trim((string)($r['Thoi_Han_Giu_Cho'] ?? ''));
            $released = ((int)($r['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1);
            $hasConf  = trim((string)($r['Ma_Xac_Nhan_Khach_San'] ?? '')) !== '';
            $isHoldExp = ($holdRaw !== '' && $holdRaw <= $nowSql);
            $stayEnded = ($coYmd !== '' && $coYmd < $todayYmd);

            if ($stCode === 'cho_xac_nhan') {
                if (!$isPaid && !$released && !$hasConf && $isHoldExp) {
                    $counts['expired_unpaid_holds']++;
                } elseif ($stayEnded && $isPaid) {
                    $counts['past_stay_paid_pending']++;
                } elseif ($stayEnded && !$isPaid) {
                    $counts['past_stay_unpaid_pending']++;
                } else {
                    $counts['pending_actionable']++;
                }
            } elseif ($stCode === 'da_xac_nhan' && $stayEnded) {
                $counts['past_stay_confirmed']++;
            } elseif ($stCode === 'da_nhan_phong' && $stayEnded) {
                $counts['overdue_inhouse']++;
            }
        }
    } catch (Throwable $e) {
    }

    $counts['total_overdue_issues'] = $counts['expired_unpaid_holds']
        + $counts['past_stay_paid_pending']
        + $counts['past_stay_unpaid_pending']
        + $counts['past_stay_confirmed']
        + $counts['overdue_inhouse'];

    $baseUrl = defined('BASE_URL') ? BASE_URL : '/';
    $alerts  = [];

    if ($counts['overdue_inhouse'] > 0) {
        $alerts[] = [
            'key'          => 'booking.overdue_inhouse',
            'severity'     => 'critical',
            'category'     => 'Lễ tân',
            'title'        => 'Có ' . $counts['overdue_inhouse'] . ' đơn đang lưu trú đã quá ngày trả phòng',
            'cause'        => 'Khách đã quá ngày trả phòng dự kiến nhưng chưa hoàn tất Check-out trên hệ thống.',
            'count'        => $counts['overdue_inhouse'],
            'action_label' => 'Xử lý Check-out',
            'action_url'   => $baseUrl . 'admin/dat-phong/check-in-out.php?tab=tra-hom-nay' . $hParam . $scopeParam,
        ];
    }

    if ($counts['past_stay_paid_pending'] > 0) {
        $alerts[] = [
            'key'          => 'booking.past_stay_paid_pending',
            'severity'     => 'critical',
            'category'     => 'Đơn đặt phòng',
            'title'        => 'Có ' . $counts['past_stay_paid_pending'] . ' đơn đã đặt cọc/thanh toán nhưng quá ngày lưu trú chưa xác nhận',
            'cause'        => 'Đơn đã phát sinh tiền cọc nên được bảo vệ khỏi tự động hủy; nay đã qua ngày trả phòng và cần đối soát từ chối/hoàn cọc.',
            'count'        => $counts['past_stay_paid_pending'],
            'action_label' => 'Đối soát đơn chờ',
            'action_url'   => $baseUrl . 'admin/dat-phong/?status=cho_xac_nhan' . $hParam . $scopeParam,
        ];
    }

    if ($counts['expired_unpaid_holds'] > 0) {
        $alerts[] = [
            'key'          => 'booking.expired_unpaid_holds',
            'severity'     => 'action',
            'category'     => 'Giữ chỗ',
            'title'        => 'Có ' . $counts['expired_unpaid_holds'] . ' đơn giữ chỗ chưa thanh toán đã quá hạn (đang khóa tồn phòng)',
            'cause'        => 'Tác vụ quét giữ chỗ tự động hiện đang tạm dừng hoặc chưa chạy sau khi đơn hết hạn giữ chỗ. Không thể xác nhận đơn này — cần giải phóng giữ chỗ quá hạn.',
            'count'        => $counts['expired_unpaid_holds'],
            'action_label' => 'Kiểm tra & giải phóng',
            'action_url'   => $baseUrl . 'admin/dat-phong/?status=cho_xac_nhan' . $hParam . $scopeParam,
        ];
    }

    if ($counts['past_stay_confirmed'] > 0) {
        $alerts[] = [
            'key'          => 'booking.past_stay_confirmed',
            'severity'     => 'action',
            'category'     => 'Lễ tân',
            'title'        => 'Có ' . $counts['past_stay_confirmed'] . ' đơn đã xác nhận nhưng quá ngày lưu trú chưa Check-in',
            'cause'        => 'Đơn lịch sử/quá hạn ở trạng thái Đã xác nhận đã qua ngày trả phòng, không thể Check-in mới — cần xem xét No-Show hoặc đối soát vận hành.',
            'count'        => $counts['past_stay_confirmed'],
            'action_label' => 'Xem mục quá hạn',
            'action_url'   => $baseUrl . 'admin/dat-phong/check-in-out.php?tab=qua-han' . $hParam . $scopeParam,
        ];
    }

    if ($counts['past_stay_unpaid_pending'] > 0) {
        $alerts[] = [
            'key'          => 'booking.past_stay_unpaid_pending',
            'severity'     => 'info',
            'category'     => 'Đơn đặt phòng',
            'title'        => 'Có ' . $counts['past_stay_unpaid_pending'] . ' đơn chưa thanh toán lịch sử đã quá ngày lưu trú vẫn ở trạng thái Chờ xác nhận',
            'cause'        => 'Các đơn lịch sử không có mốc giữ chỗ tự động nên không bị hủy tự động; hệ thống đã chặn xác nhận để tránh sai lệch vận hành.',
            'count'        => $counts['past_stay_unpaid_pending'],
            'action_label' => 'Xem đơn chờ',
            'action_url'   => $baseUrl . 'admin/dat-phong/?status=cho_xac_nhan' . $hParam . $scopeParam . '#bookingListCard',
        ];
    }

    if ($counts['pending_actionable'] > 0) {
        $alerts[] = [
            'key'          => 'booking.pending_actionable',
            'severity'     => 'action',
            'category'     => 'Đơn đặt phòng',
            'title'        => 'Có ' . $counts['pending_actionable'] . ' đơn đặt phòng mới đang chờ xác nhận',
            'cause'        => 'Cần kiểm tra phòng trống và nhập mã xác nhận khách sạn (PMS) trong thời hạn giữ chỗ.',
            'count'        => $counts['pending_actionable'],
            'action_label' => 'Xác nhận ngay',
            'action_url'   => $baseUrl . 'admin/dat-phong/?status=cho_xac_nhan' . $hParam . $scopeParam . '#bookingListCard',
        ];
    }

    return [
        'counts' => $counts,
        'alerts' => $alerts,
    ];
}

function getPartnerBookingTransitions(): array
{
    return [
        'cho_xac_nhan'  => ['da_xac_nhan'   => 'Xác nhận đơn'],
        'da_xac_nhan'   => ['da_nhan_phong' => 'Đánh dấu đã nhận phòng'],
        'da_nhan_phong' => ['da_tra_phong'  => 'Đánh dấu đã trả phòng'],
    ];
}

function getPartnerBookingStatusMeta(string $status): array
{
    return match ($status) {
        'cho_xac_nhan'  => ['label' => 'Chờ xác nhận',  'bg' => '#fef3c7', 'fg' => '#92400e'],
        'da_xac_nhan'   => ['label' => 'Đã xác nhận',   'bg' => '#dbeafe', 'fg' => '#1e40af'],
        'da_nhan_phong' => ['label' => 'Đã nhận phòng', 'bg' => '#e0e7ff', 'fg' => '#3730a3'],
        'da_tra_phong'  => ['label' => 'Đã trả phòng',  'bg' => '#dcfce7', 'fg' => '#166534'],
        'da_huy'        => ['label' => 'Đã hủy',        'bg' => '#fee2e2', 'fg' => '#991b1b'],
        default         => ['label' => $status,         'bg' => '#f1f5f9', 'fg' => '#334155'],
    };
}

/**
 * [BC163] Đếm số lượng đơn đặt phòng theo các phạm vi dữ liệu chuẩn hóa trong phạm vi khách sạn được phép quản lý.
 */
function getManagedBookingsScopeCounts(PDO $db, int $userId, string $role, int $filterHotelId = 0): array
{
    $counts = [
        'operational'         => 0,
        'historical_demo'     => 0,
        'all'                 => 0,
        'sandbox'             => 0,
        'internal_thesis'     => 0,
        'commercial_verified' => 0,
    ];
    $hotels = getManageableHotelsForPartner($db, $userId, $role);
    if (empty($hotels)) {
        return $counts;
    }
    $hotelIds = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $hotels);
    $params   = [];
    if ($filterHotelId > 0) {
        if (!in_array($filterHotelId, $hotelIds, true)) {
            return $counts;
        }
        $hotelWhere     = 'dp.Ma_Khach_San = :hid';
        $params[':hid'] = $filterHotelId;
    } else {
        $ph = [];
        foreach ($hotelIds as $idx => $hid) {
            $k = ':hid_' . $idx;
            $ph[] = $k;
            $params[$k] = $hid;
        }
        $hotelWhere = 'dp.Ma_Khach_San IN (' . implode(',', $ph) . ')';
    }

    if (!function_exists('boBuildBookingScopeWhere')) {
        $st = $db->prepare("SELECT COUNT(*) FROM DATPHONG dp WHERE {$hotelWhere}");
        $st->execute($params);
        $tot = (int)$st->fetchColumn();
        $counts['operational'] = $tot;
        $counts['all']         = $tot;
        return $counts;
    }

    foreach (array_keys($counts) as $scopeKey) {
        $scopeSql = boBuildBookingScopeWhere('dp', 'k', $scopeKey);
        $st = $db->prepare("
            SELECT COUNT(*)
            FROM   DATPHONG dp
            JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
            WHERE  {$hotelWhere}
              AND  {$scopeSql}
        ");
        $st->execute($params);
        $counts[$scopeKey] = (int)$st->fetchColumn();
    }
    return $counts;
}

/**
 * Lấy danh sách đơn đặt phòng thuộc quyền quản lý của user, có lọc theo khách sạn/mã đơn/ngày lưu trú/trạng thái/phạm vi dữ liệu.
 */
function getManagedBookingsList(PDO $db, int $userId, string $role, array $filters = []): array
{
    $hotels = getManageableHotelsForPartner($db, $userId, $role);
    if (empty($hotels)) {
        return [];
    }
    $hotelIds = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $hotels);

    $where  = [];
    $params = [];

    $filterHotelId = (int)($filters['hotel_id'] ?? 0);
    if ($filterHotelId > 0) {
        if (!in_array($filterHotelId, $hotelIds, true)) {
            return [];
        }
        $where[]           = 'dp.Ma_Khach_San = :hid';
        $params[':hid']    = $filterHotelId;
    } else {
        $placeholders = [];
        foreach ($hotelIds as $idx => $hid) {
            $ph = ':hid_' . $idx;
            $placeholders[] = $ph;
            $params[$ph]    = $hid;
        }
        $where[] = 'dp.Ma_Khach_San IN (' . implode(',', $placeholders) . ')';
    }

    // [BC163] Áp dụng phân tách phạm vi dữ liệu chuẩn hóa (mặc định operational cho Admin khi có tham số)
    $rawDataScope = trim((string)($filters['data_scope'] ?? ''));
    if ($rawDataScope !== '' && function_exists('boBuildBookingScopeWhere') && function_exists('boNormalizeDataScope')) {
        $normScope = boNormalizeDataScope($rawDataScope, 'operational');
        $where[]   = boBuildBookingScopeWhere('dp', 'k', $normScope);
    }

    $bookingCode = trim((string)($filters['booking_code'] ?? ''));
    if ($bookingCode !== '') {
        $where[]        = '(dp.Ma_Don_Dat_Phong LIKE :code1 OR dp.Ten_Nguoi_Lien_He LIKE :code2)';
        $params[':code1'] = '%' . $bookingCode . '%';
        $params[':code2'] = '%' . $bookingCode . '%';
    }

    $stayDate = trim((string)($filters['stay_date'] ?? ''));
    if ($stayDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $stayDate)) {
        $where[]       = '(dp.Ngay_Nhan_Phong <= :sd1 AND dp.Ngay_Tra_Phong >= :sd2)';
        $params[':sd1'] = $stayDate;
        $params[':sd2'] = $stayDate;
    }

    $status = trim((string)($filters['status'] ?? ''));
    $validStatuses = ['cho_xac_nhan', 'da_xac_nhan', 'da_nhan_phong', 'da_tra_phong', 'da_huy'];
    if ($status !== '' && in_array($status, $validStatuses, true)) {
        $where[]       = 'dp.Trang_Thai_Dat_Phong = :st';
        $params[':st'] = $status;
    }

    $sql = "
        SELECT dp.*,
               k.Ten_Khach_San,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               k.Trang_Thai AS Hotel_Trang_Thai,
               k.Nguon_Du_Lieu AS Hotel_Nguon_Du_Lieu,
               cs.Gio_Nhan_Phong,
               cs.Gio_Tra_Phong,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Total_Rooms,
               (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS So_Luong_Phong,
               (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Summary,
               (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
                FROM DATPHONG_PHONG dpp
                JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Ten_Loai_Phong,
               (SELECT COUNT(*)
                FROM DATPHONG_PHONG dpp
                WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Room_Types_Count
        FROM   DATPHONG dp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = dp.Ma_Khach_San
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY dp.Ngay_Tao DESC, dp.Ma_Dat_Phong DESC
        LIMIT  250
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $policyCache = [];
    foreach ($rows as &$row) {
        $bid               = (int)$row['Ma_Dat_Phong'];
        $hid               = (int)$row['Ma_Khach_San'];
        if (!array_key_exists($hid, $policyCache)) {
            $policyCache[$hid] = function_exists('getHotelDepositPolicy') ? getHotelDepositPolicy($db, $hid) : null;
        }
        $confirmedPaid     = getConfirmedPaidAmount($db, $bid);
        $refundSummary     = getRefundObligationSummary($db, $bid);
        $completedRefunded = $refundSummary['total_refunded'];
        $stTx              = $db->prepare('SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC LIMIT 1');
        $stTx->execute([':id' => $bid]);
        $latestTx = $stTx->fetch(PDO::FETCH_ASSOC) ?: null;
        $row['_pay_info']  = calculateBookingPaymentBreakdown($row, $latestTx, $confirmedPaid, $completedRefunded, $refundSummary);
        $row['_latest_tx'] = $latestTx;
        $row['_lifecycle'] = evaluateBookingLifecycleState($db, $row, $row['_pay_info'], $policyCache[$hid]);
        if (function_exists('boClassifyDataRecordSource')) {
            $row['_data_source'] = boClassifyDataRecordSource($row);
        }
    }
    unset($row);

    return $rows;
}

/**
 * Lấy chi tiết một đơn đặt phòng kèm kiểm tra quyền sở hữu khách sạn ở backend.
 */
function getManagedBookingDetail(PDO $db, int $userId, string $role, int $bookingId): array
{
    if ($bookingId <= 0) {
        return ['allowed' => false, 'http_status' => 400, 'message' => 'Mã đơn đặt phòng không hợp lệ.', 'booking' => null];
    }

    $stmt = $db->prepare("
        SELECT dp.*, k.Ten_Khach_San, k.Dia_Chi, cs.Gio_Nhan_Phong, cs.Gio_Tra_Phong
        FROM   DATPHONG dp
        JOIN   KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        LEFT JOIN CHINHSACH_KHACHSAN cs ON cs.Ma_Khach_San = dp.Ma_Khach_San
        WHERE  dp.Ma_Dat_Phong = :id
        LIMIT  1
    ");
    $stmt->execute([':id' => $bookingId]);
    $dp = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$dp) {
        return ['allowed' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.', 'booking' => null];
    }

    $perm = userCanManageHotel($db, $userId, $role, (int)$dp['Ma_Khach_San']);
    if (empty($perm['allowed'])) {
        return ['allowed' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message'], 'booking' => null];
    }

    $stRooms = $db->prepare("
        SELECT dpp.*, lp.Ten_Loai_Phong, lp.Loai_Giuong
        FROM   DATPHONG_PHONG dpp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
        WHERE  dpp.Ma_Dat_Phong = :id
        ORDER  BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
    ");
    $stRooms->execute([':id' => $bookingId]);
    $rooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);

    $services = getBookingServicesByBookingId($db, $bookingId);

    // [BC173 WR-HA-019] Chi phí phát sinh lưu trú (CHI_PHI_PHAT_SINH_LUUTRU — tách biệt khỏi DATPHONG.Tong_Tien)
    if (!function_exists('boGetBookingIncidentalCharges') && is_file(__DIR__ . '/booking-ops-functions.php')) {
        require_once __DIR__ . '/booking-ops-functions.php';
    }
    $incidentals = function_exists('boGetBookingIncidentalCharges')
        ? boGetBookingIncidentalCharges($db, $bookingId)
        : ['items' => [], 'count' => 0, 'total' => 0.0, 'gross_total' => 0.0, 'paid_at_desk' => 0.0, 'unpaid' => 0.0, 'waived' => 0.0];

    // [BC173 WR-BOOK-010] Danh sách khách lưu trú (KHACH_O)
    $guests = [];
    try {
        $stGuests = $db->prepare('SELECT * FROM KHACH_O WHERE Ma_Dat_Phong = :id ORDER BY Ma_Khach_O ASC');
        $stGuests->execute([':id' => $bookingId]);
        $guests = $stGuests->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $gErr) {
        $guests = [];
    }

    // [BC173 PHYSICAL-ROOMS] Danh sách phòng vật lý đã phân bổ (PHAN_PHONG_LUUTRU + PHONG)
    $assignedRooms = [];
    try {
        $stAss = $db->prepare("
            SELECT ppl.*, p.So_Phong, p.Tang, p.Khu_Vuc, p.Trang_Thai_Phong, lp.Ten_Loai_Phong
            FROM   PHAN_PHONG_LUUTRU ppl
            JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
            LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
            WHERE  ppl.Ma_Dat_Phong = :id
            ORDER  BY ppl.Ma_Phan_Phong ASC
        ");
        $stAss->execute([':id' => $bookingId]);
        $assignedRooms = $stAss->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $arErr) {
        $assignedRooms = [];
    }

    // [BC173 WR-ADM-014] Lịch sử yêu cầu gia hạn lưu trú của đơn (YEU_CAU_GIA_HAN)
    $extensionRequests = [];
    try {
        $stExt = $db->prepare('SELECT * FROM YEU_CAU_GIA_HAN WHERE Ma_Dat_Phong = :id ORDER BY Ma_Yeu_Cau DESC');
        $stExt->execute([':id' => $bookingId]);
        $extensionRequests = $stExt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $erErr) {
        $extensionRequests = [];
    }

    $stTx = $db->prepare('SELECT * FROM THANHTOAN WHERE Ma_Dat_Phong = :id ORDER BY Ngay_Thanh_Toan DESC, Ma_Thanh_Toan DESC');
    $stTx->execute([':id' => $bookingId]);
    $txList = $stTx->fetchAll(PDO::FETCH_ASSOC);

    $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
    $refundSummary     = getRefundObligationSummary($db, $bookingId);
    $completedRefunded = $refundSummary['total_refunded'];
    $payInfo           = calculateBookingPaymentBreakdown($dp, $txList[0] ?? null, $confirmedPaid, $completedRefunded, $refundSummary);
    $lifecycle         = evaluateBookingLifecycleState($db, $dp, $payInfo);

    return [
        'allowed'            => true,
        'http_status'        => 200,
        'booking'            => $dp,
        'rooms'              => $rooms,
        'services'           => $services,
        'incidentals'        => $incidentals,
        'guests'             => $guests,
        'assigned_rooms'     => $assignedRooms,
        'extension_requests' => $extensionRequests,
        'transactions'       => $txList,
        'pay_info'           => $payInfo,
        'lifecycle'          => $lifecycle,
    ];
}

/**
 * Chuyển trạng thái đơn đặt phòng hợp lệ cho đối tác (có khóa dòng FOR UPDATE chống thao tác lặp).
 * Tuyệt đối không thay đổi Trang_Thai_Thanh_Toan, THANHTOAN, Tong_Tien hay PHONG_TON.
 */
function transitionManagedBookingStatus(
    PDO $db,
    int $userId,
    string $role,
    int $bookingId,
    string $targetStatus,
    string $hotelConfirmationCode = '',
    string $confirmationNote = '',
    array $options = []
): array {
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin', 'doi_tac'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền xử lý đơn đặt phòng.'];
    }
    if ($bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }
    $validTargets = ['da_xac_nhan', 'da_nhan_phong', 'da_tra_phong'];
    if (!in_array($targetStatus, $validTargets, true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái đích không hợp lệ đối với đối tác.'];
    }

    $hotelConfirmationCode = trim($hotelConfirmationCode);
    $confirmationNote      = trim($confirmationNote);
    $fromPhysicalRoomFlow  = !empty($options['from_physical_room_flow']);
    $confirmUnpaidInc      = !empty($options['confirm_unpaid_incidentals']);
    $physicalSyncNote      = '';
    $releasedRoomNumbers   = [];
    $promotedRoomNumbers   = [];

    $startedTx    = false;
    $useSavepoint = false;
    $spName       = 'bo_trans_st_sp_' . (int)$bookingId;
    $rollbackLocal = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };
    $commitLocal = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
        if ($startedTx && $db->inTransaction()) {
            $db->commit();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            $db->exec('RELEASE SAVEPOINT ' . $spName);
            $useSavepoint = false;
        }
    };
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT ' . $spName);
            $useSavepoint = true;
        }

        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            $rollbackLocal();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $perm = userCanManageHotel($db, $userId, $role, (int)$dp['Ma_Khach_San']);
        if (empty($perm['allowed'])) {
            $rollbackLocal();
            return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
        }

        $currentStatus = (string)$dp['Trang_Thai_Dat_Phong'];
        if ($currentStatus === $targetStatus) {
            $rollbackLocal();
            return ['success' => false, 'http_status' => 409, 'message' => 'Đơn đặt phòng đã ở trạng thái này trước đó (chống thao tác lặp).'];
        }

        $transitions = getPartnerBookingTransitions();
        if (empty($transitions[$currentStatus][$targetStatus])) {
            $rollbackLocal();
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => "Không thể chuyển trạng thái đơn từ '{$currentStatus}' sang '{$targetStatus}'.",
            ];
        }

        $confirmedPaid     = getConfirmedPaidAmount($db, $bookingId);
        $refundSummary     = getRefundObligationSummary($db, $bookingId);
        $completedRefunded = $refundSummary['total_refunded'];
        $payInfo           = calculateBookingPaymentBreakdown($dp, null, $confirmedPaid, $completedRefunded, $refundSummary);
        $lifecycle         = evaluateBookingLifecycleState($db, $dp, $payInfo);
        $lifecycleWarning  = '';

        // [BC83.3 + BC119 + BC158] Khi khách sạn xác nhận đơn (cho_xac_nhan -> da_xac_nhan):
        // kiểm tra hết hạn giữ chỗ, quá ngày lưu trú, chính sách đặt cọc/trả trước và bắt buộc có Mã xác nhận KS.
        if ($targetStatus === 'da_xac_nhan') {
            if (empty($lifecycle['can_confirm'])) {
                $rollbackLocal();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => $lifecycle['confirm_block_reason'] !== ''
                        ? $lifecycle['confirm_block_reason']
                        : 'Đơn đặt phòng không đủ điều kiện để xác nhận.',
                ];
            }

            if ($hotelConfirmationCode === '') {
                $hotelConfirmationCode = trim((string)($dp['Ma_Xac_Nhan_Khach_San'] ?? ''));
            }
            if ($hotelConfirmationCode === '' || mb_strlen($hotelConfirmationCode, 'UTF-8') < 4) {
                $rollbackLocal();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Khi xác nhận đặt phòng, bắt buộc nhập Mã xác nhận từ khách sạn (tối thiểu 4 ký tự, phân biệt với mã đơn BookingOne).',
                ];
            }
            if (strcasecmp($hotelConfirmationCode, (string)$dp['Ma_Don_Dat_Phong']) === 0) {
                $rollbackLocal();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Mã xác nhận từ khách sạn phải là mã xác nhận riêng của khách sạn/PMS, không được trùng với mã đơn BookingOne.',
                ];
            }

            $depDeadlineSql = '';
            $deadlineMin = 60;
            if (function_exists('getHotelDepositPolicy')) {
                $polConf = getHotelDepositPolicy($db, (int)$dp['Ma_Khach_San']);
                $deadlineMin = max(5, min(2880, (int)($polConf['payment_deadline_minutes'] ?? 60)));
                if (($polConf['collect_timing'] ?? '') === 'after_hotel_confirm' && (float)($dp['So_Tien_Can_Coc'] ?? 0) > 0) {
                    $depDeadlineSql = ', Thoi_Han_Thanh_Toan_Coc = DATE_ADD(NOW(), INTERVAL ' . $deadlineMin . ' MINUTE)';
                }
            }

            $upd = $db->prepare("
                UPDATE DATPHONG
                SET Trang_Thai_Dat_Phong       = :st,
                    Ma_Xac_Nhan_Khach_San      = :macks,
                    Nguoi_Xac_Nhan_Khach_San   = :uid,
                    Ngay_Xac_Nhan_Khach_San    = NOW(),
                    Ghi_Chu_Xac_Nhan_Khach_San = :note,
                    Ngay_Cap_Nhat              = NOW()
                    {$depDeadlineSql}
                WHERE Ma_Dat_Phong = :id
            ");
            $upd->execute([
                ':st'    => $targetStatus,
                ':macks' => mb_substr($hotelConfirmationCode, 0, 80, 'UTF-8'),
                ':uid'   => $userId,
                ':note'  => $confirmationNote !== '' ? mb_substr($confirmationNote, 0, 255, 'UTF-8') : null,
                ':id'    => $bookingId,
            ]);

            // Chuyển tồn phòng từ Giữ chỗ (So_Phong_Giu_Cho) sang Đã xác nhận (So_Phong_Da_Xac_Nhan) theo đúng thứ tự Ma_Loai_Phong ASC
            $stRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
            $stRooms->execute([':id' => $bookingId]);
            $confirmRoomRows = $stRooms->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($confirmRoomRows) && function_exists('boOpsLockPhongTonSorted')) {
                boOpsLockPhongTonSorted(
                    $db,
                    array_map(static fn(array $x): int => (int)$x['Ma_Loai_Phong'], $confirmRoomRows),
                    (string)$dp['Ngay_Nhan_Phong'],
                    (string)$dp['Ngay_Tra_Phong']
                );
            }
            foreach ($confirmRoomRows as $rm) {
                confirmHeldInventory(
                    $db,
                    (int)$rm['Ma_Loai_Phong'],
                    (string)$dp['Ngay_Nhan_Phong'],
                    (string)$dp['Ngay_Tra_Phong'],
                    max(1, (int)$rm['So_Luong_Phong'])
                );
                if (function_exists('logRoomHoldAudit')) {
                    logRoomHoldAudit(
                        $db,
                        $bookingId,
                        (int)$dp['Ma_Khach_San'],
                        (int)$rm['Ma_Loai_Phong'],
                        max(1, (int)$rm['So_Luong_Phong']),
                        'hold_confirmed',
                        $dp['Thoi_Han_Giu_Cho'] ?? null,
                        $currentStatus,
                        'da_xac_nhan',
                        $userId,
                        $role,
                        'Đã xác nhận phòng với mã KS: ' . $hotelConfirmationCode
                    );
                }
            }
        } elseif ($targetStatus === 'da_nhan_phong') {
            // [BC158] Check-in guardrail: chặn nhận phòng sớm trước ngày lưu trú, quá ngày trả phòng hoặc thiếu điều kiện thanh toán bắt buộc
            if (empty($lifecycle['can_checkin'])) {
                $rollbackLocal();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => $lifecycle['checkin_block_reason'] !== ''
                        ? $lifecycle['checkin_block_reason']
                        : 'Đơn đặt phòng chưa đủ điều kiện Check-in.',
                ];
            }

            // [BC178 PMS-BUG-01] Khi khách sạn đã có kho PHONG vật lý và gọi trực tiếp transitionManagedBookingStatus():
            // bắt buộc đã phân phòng trước (dang_gan) để tự động chuyển tiếp sang dang_o + OCCUPIED, hoặc yêu cầu phân phòng tại check-in-out.php!
            $mustPromotePreAssigned = false;
            if (!$fromPhysicalRoomFlow && function_exists('boInspectBookingPhysicalCheckInReadiness')) {
                $physReady = boInspectBookingPhysicalCheckInReadiness($db, $bookingId);
                if (!empty($physReady['has_physical_inventory'])) {
                    if (!empty($physReady['is_fully_pre_assigned'])) {
                        $mustPromotePreAssigned = true;
                    } else {
                        $rollbackLocal();
                        $redirUrl = (defined('BASE_URL') ? BASE_URL : '/') . 'admin/dat-phong/check-in-out.php?tab=sap-nhan&q='
                            . urlencode((string)$dp['Ma_Don_Dat_Phong']) . '&hotel_id=' . (int)$dp['Ma_Khach_San'];
                        return [
                            'success'      => false,
                            'http_status'  => 409,
                            'reason'       => 'physical_room_assignment_required',
                            'redirect_url' => $redirUrl,
                            'message'      => 'Khách sạn đã cấu hình danh sách phòng vật lý nhưng đơn ' . (string)$dp['Ma_Don_Dat_Phong']
                                . ' chưa gán đủ số phòng vật lý (' . (int)$physReady['pre_assigned_count'] . '/' . (int)$physReady['required_physical_qty']
                                . '). Vui lòng phân phòng tại màn hình Lễ tân Check-in / Check-out trước khi nhận phòng.',
                        ];
                    }
                }
            }

            $existingNote = trim((string)($dp['Ghi_Chu_Xac_Nhan_Khach_San'] ?? ''));
            $stampParts   = ['Check-in #' . $userId . ' ' . date('d/m H:i')];
            if (!empty($lifecycle['checkin_timing_note'])) {
                $stampParts[] = $lifecycle['checkin_timing_note'];
            }
            if ($confirmationNote !== '') {
                $stampParts[] = mb_substr($confirmationNote, 0, 80, 'UTF-8');
            }
            $stampText = '[' . implode(' · ', $stampParts) . ']';
            $combinedNote = $existingNote !== '' ? ($existingNote . ' | ' . $stampText) : $stampText;
            if (mb_strlen($combinedNote, 'UTF-8') > 255) {
                $combinedNote = mb_substr($combinedNote, 0, 252, 'UTF-8') . '...';
            }

            $upd = $db->prepare('UPDATE DATPHONG SET Trang_Thai_Dat_Phong = :st, Ghi_Chu_Xac_Nhan_Khach_San = :note, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id');
            $upd->execute([':st' => $targetStatus, ':note' => $combinedNote, ':id' => $bookingId]);

            if ($mustPromotePreAssigned && function_exists('boAssignPhysicalRoomsAtCheckIn')) {
                $promRes = boAssignPhysicalRoomsAtCheckIn(
                    $db,
                    $bookingId,
                    [],
                    $userId,
                    $role,
                    '',
                    $confirmationNote,
                    false
                );
                if (empty($promRes['success'])) {
                    $rollbackLocal();
                    return [
                        'success'     => false,
                        'http_status' => (int)($promRes['http_status'] ?? 409),
                        'reason'      => (string)($promRes['reason'] ?? 'physical_room_promote_failed'),
                        'message'     => (string)($promRes['message'] ?? 'Không thể kích hoạt phòng vật lý đã phân trước khi Check-in.'),
                    ];
                }
                if (!empty($promRes['room_numbers_text'])) {
                    $physicalSyncNote = ' (Đã kích hoạt phòng vật lý: ' . (string)$promRes['room_numbers_text'] . ')';
                    $promotedRoomNumbers = array_values(array_map('trim', explode(',', (string)$promRes['room_numbers_text'])));
                }
            }

            $lifecycleWarning = trim(($lifecycle['checkin_timing_note'] !== '' ? ($lifecycle['checkin_timing_note'] . '. ') : '') . $lifecycle['checkin_warning']);
        } elseif ($targetStatus === 'da_tra_phong') {
            // [BC158] Check-out guardrail: chặn trả phòng trước ngày nhận phòng; ghi dấu trả phòng sớm/công nợ còn lại
            if (empty($lifecycle['can_checkout'])) {
                $rollbackLocal();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => $lifecycle['checkout_block_reason'] !== ''
                        ? $lifecycle['checkout_block_reason']
                        : 'Đơn đặt phòng chưa đủ điều kiện Check-out.',
                ];
            }
            $existingNote = trim((string)($dp['Ghi_Chu_Xac_Nhan_Khach_San'] ?? ''));
            $stampParts   = [(!empty($lifecycle['is_early_checkout']) ? 'Check-out sớm #' : 'Check-out #') . $userId . ' ' . date('d/m H:i')];
            if ($confirmationNote !== '') {
                $stampParts[] = mb_substr($confirmationNote, 0, 80, 'UTF-8');
            }
            $stampText = '[' . implode(' · ', $stampParts) . ']';
            $combinedNote = $existingNote !== '' ? ($existingNote . ' | ' . $stampText) : $stampText;
            if (mb_strlen($combinedNote, 'UTF-8') > 255) {
                $combinedNote = mb_substr($combinedNote, 0, 252, 'UTF-8') . '...';
            }

            $upd = $db->prepare('UPDATE DATPHONG SET Trang_Thai_Dat_Phong = :st, Ghi_Chu_Xac_Nhan_Khach_San = :note, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id');
            $upd->execute([':st' => $targetStatus, ':note' => $combinedNote, ':id' => $bookingId]);

            // [BC178 PMS-BUG-01 + PMS-BUG-06] Luôn giải phóng PHAN_PHONG_LUUTRU (dang_o -> da_tra) & PHONG (OCCUPIED -> CLEANING)
            // và kiểm định phụ thu chưa thanh toán ngay cả khi Check-out từ admin/dat-phong/index.php hoặc ha-views/booking.php!
            if (!$fromPhysicalRoomFlow && function_exists('boReleasePhysicalRoomsOnCheckOut')) {
                $relRes = boReleasePhysicalRoomsOnCheckOut(
                    $db,
                    $bookingId,
                    $userId,
                    $role,
                    '',
                    $confirmationNote,
                    false,
                    ['confirm_unpaid_incidentals' => $confirmUnpaidInc]
                );
                if (empty($relRes['success'])) {
                    $rollbackLocal();
                    return [
                        'success'                  => false,
                        'http_status'              => (int)($relRes['http_status'] ?? 409),
                        'reason'                   => (string)($relRes['reason'] ?? 'physical_room_checkout_failed'),
                        'unpaid_incidentals_count' => (int)($relRes['unpaid_incidentals_count'] ?? 0),
                        'unpaid_incidentals_total' => (float)($relRes['unpaid_incidentals_total'] ?? 0.0),
                        'message'                  => (string)($relRes['message'] ?? 'Không thể giải phóng phòng vật lý khi Check-out.'),
                    ];
                }
                if (!empty($relRes['released_room_numbers'])) {
                    $releasedRoomNumbers = (array)$relRes['released_room_numbers'];
                    $physicalSyncNote = ' (Đã giải phóng phòng ' . implode(', ', $releasedRoomNumbers) . ' → Đang dọn)';
                }
            }

            $lifecycleWarning = $lifecycle['checkout_warning'];

            // [BC173 WR-BOOK-015] Tự động tích điểm thưởng idempotent cho đơn hoàn tất trả phòng đã thanh toán đủ
            if (!function_exists('boAwardLoyaltyPointsForCompletedBooking') && is_file(__DIR__ . '/loyalty-functions.php')) {
                require_once __DIR__ . '/loyalty-functions.php';
            }
            if (function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
                try {
                    boAwardLoyaltyPointsForCompletedBooking($db, $bookingId, $userId);
                } catch (Throwable $loyErr) {
                    error_log('[transition][loyalty-award] ' . $loyErr->getMessage());
                }
            }
        } else {
            $upd = $db->prepare('UPDATE DATPHONG SET Trang_Thai_Dat_Phong = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Dat_Phong = :id');
            $upd->execute([':st' => $targetStatus, ':id' => $bookingId]);
        }

        // Đồng bộ snapshot hoa hồng nền tảng HOA_HONG_DON
        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }

        $commitLocal();

        logBookingLifecycleAuditEvent([
            'action'            => 'transition_' . $targetStatus,
            'booking_id'        => $bookingId,
            'booking_code'      => (string)($dp['Ma_Don_Dat_Phong'] ?? ''),
            'hotel_id'          => (int)($dp['Ma_Khach_San'] ?? 0),
            'from_status'       => $currentStatus,
            'to_status'         => $targetStatus,
            'actor_id'          => $userId,
            'actor_role'        => $role,
            'stay_checkin'      => (string)($dp['Ngay_Nhan_Phong'] ?? ''),
            'stay_checkout'     => (string)($dp['Ngay_Tra_Phong'] ?? ''),
            'remaining_balance' => (float)($lifecycle['remaining_balance'] ?? 0.0),
            'early_checkout'    => !empty($lifecycle['is_early_checkout']),
            'timing_note'       => (string)($lifecycle['checkin_timing_note'] ?? ''),
            'note'              => $confirmationNote,
            'hotel_conf_code'   => $hotelConfirmationCode,
        ]);

        if ($targetStatus === 'da_xac_nhan') {
            try {
                if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                    require_once __DIR__ . '/mail-functions.php';
                }
                if (function_exists('sendBookingConfirmationEmail')) {
                    sendBookingConfirmationEmail($db, $bookingId, 'hotel_confirmed', 'hotel_confirmed_' . preg_replace('/[^A-Za-z0-9_-]/', '', $hotelConfirmationCode));
                }
            } catch (Throwable $mailErr) {
                // Không làm hỏng thao tác xác nhận đơn nếu SMTP chưa bật
            }
        }

        $meta = getPartnerBookingStatusMeta($targetStatus);
        $extraMsg = ($targetStatus === 'da_xac_nhan' && $hotelConfirmationCode !== '')
            ? " (Mã xác nhận KS: {$hotelConfirmationCode})"
            : '';
        $warnSuffix = $lifecycleWarning !== '' ? (' ' . $lifecycleWarning) : '';
        return [
            'success'                 => true,
            'http_status'             => 200,
            'hotel_confirmation_code' => $hotelConfirmationCode,
            'released_room_numbers'   => $releasedRoomNumbers,
            'promoted_room_numbers'   => $promotedRoomNumbers,
            'warning'                 => $lifecycleWarning,
            'message'                 => 'Đã cập nhật đơn ' . $dp['Ma_Don_Dat_Phong'] . ' sang trạng thái: ' . $meta['label'] . $extraMsg . '.' . $physicalSyncNote . $warnSuffix,
        ];
    } catch (Throwable $e) {
        $rollbackLocal();
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể cập nhật trạng thái đơn đặt phòng.'];
    }
}

/**
 * Khách sạn / Admin từ chối đơn đang chờ xác nhận (cho_xac_nhan -> da_huy):
 * - Giải phóng tồn phòng giữ chỗ, ghi lịch sử người thực hiện & thời gian.
 * - Bảo toàn nguyên vẹn giao dịch đặt cọc đã thanh toán (không xóa THANHTOAN, không tự đánh dấu đã hoàn tiền).
 */
function rejectManagedBooking(
    PDO $db,
    int $userId,
    string $role,
    int $bookingId,
    string $rejectReason = '',
    array $options = []
): array {
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin', 'doi_tac'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền từ chối đơn đặt phòng.'];
    }
    $rejectReason = trim($rejectReason);
    if ($bookingId <= 0 || mb_strlen($rejectReason, 'UTF-8') < 4) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do từ chối đơn (tối thiểu 4 ký tự).'];
    }

    $skipEmail   = !empty($options['skip_email']);
    $skipFileLog = !empty($options['skip_file_log']);

    $startedTx    = false;
    $useSavepoint = false;
    $spName       = 'bo_reject_bk_' . $bookingId;
    $rollbackStep = static function () use ($db, &$startedTx, &$useSavepoint, $spName): void {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
            $startedTx = false;
        } elseif ($useSavepoint && $db->inTransaction()) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT ' . $spName);
                $db->exec('RELEASE SAVEPOINT ' . $spName);
            } catch (Throwable $spErr) {
            }
            $useSavepoint = false;
        }
    };
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        } else {
            $db->exec('SAVEPOINT ' . $spName);
            $useSavepoint = true;
        }
        $st = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1 FOR UPDATE');
        $st->execute([':id' => $bookingId]);
        $dp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$dp) {
            $rollbackStep();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }
        $perm = userCanManageHotel($db, $userId, $role, (int)$dp['Ma_Khach_San']);
        if (empty($perm['allowed'])) {
            $rollbackStep();
            return ['success' => false, 'http_status' => $perm['http_status'], 'message' => $perm['message']];
        }
        if ((string)$dp['Trang_Thai_Dat_Phong'] !== 'cho_xac_nhan') {
            $rollbackStep();
            return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ từ chối được đơn đang ở trạng thái Chờ xác nhận.'];
        }

        $wasHoldAlreadyReleased = ((int)($dp['Da_Giai_Phong_Giu_Cho'] ?? 0) === 1);

        $upd = $db->prepare("
            UPDATE DATPHONG
            SET Trang_Thai_Dat_Phong        = 'da_huy',
                Nguoi_Xac_Nhan_Khach_San    = :uid,
                Ngay_Xac_Nhan_Khach_San     = NOW(),
                Ghi_Chu_Xac_Nhan_Khach_San  = :note,
                Da_Giai_Phong_Giu_Cho       = 1,
                Thoi_Gian_Giai_Phong        = COALESCE(Thoi_Gian_Giai_Phong, NOW()),
                Ly_Do_Giai_Phong            = :reason,
                Ngay_Cap_Nhat               = NOW()
            WHERE Ma_Dat_Phong = :id
        ");
        $noteText = mb_substr('Từ chối đơn: ' . $rejectReason, 0, 255, 'UTF-8');
        $upd->execute([
            ':uid'    => $userId,
            ':note'   => $noteText,
            ':reason' => 'hotel_rejected',
            ':id'     => $bookingId,
        ]);

        // [BC178 PMS-BUG-05] Giải phóng phân phòng dự kiến (dang_gan -> da_huy) khi khách sạn từ chối đơn
        if (function_exists('boReleasePreAssignedPhysicalRoomsOnCancel')) {
            boReleasePreAssignedPhysicalRoomsOnCancel($db, $bookingId, $userId, $role, $noteText);
        }

        // [BC158] Vô hiệu hóa các giao dịch cho_thanh_toan còn treo khi khách sạn từ chối đơn (tránh tồn đọng công nợ ảo như #383/#444).
        // Bảo toàn 100% các giao dịch thanh_cong / hoan_tien đã phát sinh.
        $db->prepare("
            UPDATE THANHTOAN
            SET Trang_Thai = 'that_bai',
                Noi_Dung   = CONCAT(COALESCE(Noi_Dung, ''), ' | Khach san tu choi don')
            WHERE Ma_Dat_Phong = :id
              AND Trang_Thai = 'cho_thanh_toan'
        ")->execute([':id' => $bookingId]);

        if (!$wasHoldAlreadyReleased) {
            $stRooms = $db->prepare('SELECT Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :id ORDER BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC');
            $stRooms->execute([':id' => $bookingId]);
            $rejRooms = $stRooms->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rejRooms) && function_exists('boOpsLockPhongTonSorted') && !empty($dp['Ngay_Nhan_Phong']) && !empty($dp['Ngay_Tra_Phong'])) {
                boOpsLockPhongTonSorted(
                    $db,
                    array_map(static fn(array $x): int => (int)$x['Ma_Loai_Phong'], $rejRooms),
                    (string)$dp['Ngay_Nhan_Phong'],
                    (string)$dp['Ngay_Tra_Phong']
                );
            }
            foreach ($rejRooms as $rm) {
                increaseInventory($db, (int)$rm['Ma_Loai_Phong'], (string)$dp['Ngay_Nhan_Phong'], (string)$dp['Ngay_Tra_Phong'], max(1, (int)$rm['So_Luong_Phong']), false);
                if (function_exists('logRoomHoldAudit')) {
                    logRoomHoldAudit($db, $bookingId, (int)$dp['Ma_Khach_San'], (int)$rm['Ma_Loai_Phong'], max(1, (int)$rm['So_Luong_Phong']), 'hold_cancelled_released', $dp['Thoi_Han_Giu_Cho'] ?? null, 'cho_xac_nhan', 'da_huy', $userId, $role, $noteText);
                }
            }
        }

        if (!empty($dp['Ma_Giam_Gia']) && function_exists('restoreCouponUsageOnCancel')) {
            restoreCouponUsageOnCancel($db, (int)$dp['Ma_Giam_Gia']);
        }

        // [BC173 WR-BOOK-015] Tự động hoàn lại điểm thưởng đã quy đổi khi khách sạn từ chối đơn
        if (!function_exists('boRefundLoyaltyPointsOnCancel') && is_file(__DIR__ . '/loyalty-functions.php')) {
            require_once __DIR__ . '/loyalty-functions.php';
        }
        if (function_exists('boRefundLoyaltyPointsOnCancel')) {
            try {
                boRefundLoyaltyPointsOnCancel($db, $bookingId, $userId, $noteText);
            } catch (Throwable $loyErr) {
                error_log('[reject][loyalty-refund] ' . $loyErr->getMessage());
            }
        }

        $paidAmount = getConfirmedPaidAmount($db, $bookingId);

        // Ghi lịch sử hủy đơn vào HUY_DATPHONG (chống trùng dòng)
        $stDupHuy = $db->prepare('SELECT COUNT(*) FROM HUY_DATPHONG WHERE Ma_Dat_Phong = :id');
        $stDupHuy->execute([':id' => $bookingId]);
        if ((int)$stDupHuy->fetchColumn() === 0) {
            $db->prepare("
                INSERT INTO HUY_DATPHONG (Ma_Dat_Phong, Ma_Nguoi_Huy, Ly_Do_Huy, So_Tien_Hoan, Ngay_Huy)
                VALUES (:bid, :uid, :ly_do, :hoan, NOW())
            ")->execute([
                ':bid'   => $bookingId,
                ':uid'   => $userId,
                ':ly_do' => $noteText,
                ':hoan'  => $paidAmount,
            ]);
        }

        $createdRefundId = 0;
        if ($paidAmount > 0.01) {
            $stDupRf = $db->prepare("SELECT COUNT(*) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai IN ('cho_xu_ly','da_chap_thuan','da_hoan_tien')");
            $stDupRf->execute([':id' => $bookingId]);
            if ((int)$stDupRf->fetchColumn() === 0) {
                $rfReqUser = (int)($dp['Ma_Nguoi_Dung'] ?? 0) > 0 ? (int)$dp['Ma_Nguoi_Dung'] : $userId;
                $rfEnv     = !empty($dp['Moi_Truong_Du_Lieu']) ? (string)$dp['Moi_Truong_Du_Lieu'] : currentDataEnvironment();
                $rfVerify  = !empty($dp['Trang_Thai_Xac_Minh_Du_Lieu']) ? (string)$dp['Trang_Thai_Xac_Minh_Du_Lieu'] : currentVerificationStatus();
                $insRf = $db->prepare("
                    INSERT INTO HOANTIEN (
                        Ma_Dat_Phong, Ma_Nguoi_Yeu_Cau, So_Tien_Da_Thanh_Toan, So_Tien_De_Nghi,
                        So_Tien_Hoan_Thuc_Te, Ly_Do, Loai_Hoan_Tien, Phuong_Thuc, Kenh_Hoan_Tien,
                        Ghi_Chu, Trang_Thai, Ngay_Yeu_Cau,
                        Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
                    ) VALUES (
                        :dp_id, :uid, :paid, :req_amt,
                        0.00, 'hoan_coc', 'hoan_coc', 'vnpay_sandbox', 'vnpay_chua_xac_nhan',
                        :ghi_chu, 'cho_xu_ly', NOW(),
                        :data_source, :data_env, :data_verify
                    )
                ");
                $insRf->execute([
                    ':dp_id'       => $bookingId,
                    ':uid'         => $rfReqUser,
                    ':paid'        => $paidAmount,
                    ':req_amt'     => $paidAmount,
                    ':ghi_chu'     => $noteText,
                    ':data_source' => currentTransactionSource(),
                    ':data_env'    => $rfEnv,
                    ':data_verify' => $rfVerify,
                ]);
                $createdRefundId = (int)$db->lastInsertId();
            }
        }

        if (function_exists('syncBookingCommissionSnapshot')) {
            syncBookingCommissionSnapshot($db, $bookingId);
        }
        if ($startedTx) {
            $db->commit();
        } elseif ($useSavepoint) {
            $db->exec('RELEASE SAVEPOINT ' . $spName);
        }

        if (!$skipFileLog) {
            logBookingLifecycleAuditEvent([
                'action'       => 'reject_booking',
                'booking_id'   => $bookingId,
                'booking_code' => (string)($dp['Ma_Don_Dat_Phong'] ?? ''),
                'hotel_id'     => (int)($dp['Ma_Khach_San'] ?? 0),
                'from_status'  => 'cho_xac_nhan',
                'to_status'    => 'da_huy',
                'actor_id'     => $userId,
                'actor_role'   => $role,
                'paid_amount'  => $paidAmount,
                'refund_id'    => $createdRefundId,
                'note'         => $rejectReason,
            ]);
        }

        if (!$skipEmail) {
            try {
                if (!function_exists('sendBookingConfirmationEmail') && is_file(__DIR__ . '/mail-functions.php')) {
                    require_once __DIR__ . '/mail-functions.php';
                }
                if (function_exists('sendBookingConfirmationEmail')) {
                    sendBookingConfirmationEmail($db, $bookingId, 'hotel_rejected', 'hotel_rejected_' . $bookingId);
                }
            } catch (Throwable $mailErr) {
                // Không làm hỏng thao tác từ chối đơn
            }
        }

        $refundHint = $paidAmount > 0.01
            ? ' Đã tạo yêu cầu hoàn cọc #' . ($createdRefundId > 0 ? $createdRefundId : '') . ' (' . number_format($paidAmount, 0, ',', '.') . ' ₫ · Chờ xử lý hoàn tiền).'
            : '';
        return [
            'success'     => true,
            'http_status' => 200,
            'refund_id'   => $createdRefundId,
            'message'     => 'Đã từ chối đơn ' . $dp['Ma_Don_Dat_Phong'] . ' và giải phóng tồn phòng.' . $refundHint,
        ];
    } catch (Throwable $e) {
        $rollbackStep();
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể từ chối đơn đặt phòng.'];
    }
}

/**
 * [BC158 / SEC-02 + BC162] Giải phóng giữ chỗ quá hạn cho MỘT đơn đặt phòng cụ thể, có kiểm tra chặt chẽ RBAC theo khách sạn.
 * Bảo vệ tuyệt đối các đơn đã thanh toán/đặt cọc (#429), đã xác nhận (#427), đơn lịch sử không có hạn giữ chỗ (#3/#4),
 * và danh sách đơn bảo vệ (#2, #3, #4, #427, #429, #465 — chỉ Admin ghi đè kèm lý do).
 */
function releaseManagedExpiredBookingHoldById(PDO $db, int $userId, string $role, int $bookingId, array $options = []): array
{
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin', 'doi_tac'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền giải phóng giữ chỗ quá hạn.'];
    }
    if ($bookingId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã đơn đặt phòng không hợp lệ.'];
    }

    $st = $db->prepare('SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Khach_San FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
    $st->execute([':id' => $bookingId]);
    $dp = $st->fetch(PDO::FETCH_ASSOC);
    if (!$dp) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
    }

    $perm = userCanManageHotel($db, $userId, $role, (int)$dp['Ma_Khach_San']);
    if (empty($perm['allowed'])) {
        return ['success' => false, 'http_status' => $perm['http_status'] ?? 403, 'message' => $perm['message'] ?? 'Bạn không có quyền thao tác trên khách sạn này.'];
    }

    if (!function_exists('boReleaseSingleExpiredBookingHold') && is_file(__DIR__ . '/booking-hold-functions.php')) {
        require_once __DIR__ . '/booking-hold-functions.php';
    }
    if (!function_exists('boReleaseSingleExpiredBookingHold') && !function_exists('releaseSingleExpiredBookingHold') && is_file(__DIR__ . '/booking-ops-functions.php')) {
        require_once __DIR__ . '/booking-ops-functions.php';
    }
    if (!function_exists('boReleaseSingleExpiredBookingHold') && !function_exists('releaseSingleExpiredBookingHold')) {
        return ['success' => false, 'http_status' => 500, 'message' => 'Không tìm thấy dịch vụ giải phóng giữ chỗ.'];
    }

    $allowOverride    = !empty($options['allow_protected_override']);
    $overrideReason   = trim((string)($options['override_reason'] ?? ''));
    $ownerApprovalRef = trim((string)($options['owner_approval_ref'] ?? ''));
    if ($allowOverride && !in_array($role, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên Tổng mới có quyền ghi đè khóa bảo vệ đơn đặt phòng.'];
    }
    if ($allowOverride && mb_strlen($overrideReason, 'UTF-8') < 8) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do ghi đè khóa bảo vệ (tối thiểu 8 ký tự).'];
    }

    $releaseOpts = array_merge($options, [
        'allow_protected_override' => $allowOverride,
        'single_id_explicit'       => true,
        'override_reason'          => $overrideReason,
        'owner_approval_ref'       => $ownerApprovalRef,
        'capture_rollback'         => true,
    ]);
    $res = function_exists('boReleaseSingleExpiredBookingHold')
        ? boReleaseSingleExpiredBookingHold($db, $bookingId, $userId, $role, $releaseOpts)
        : releaseSingleExpiredBookingHold($db, $bookingId, $userId, $role, $releaseOpts);
    if (!empty($res['released'])) {
        if (empty($options['skip_file_log'])) {
            logBookingLifecycleAuditEvent([
                'action'               => 'release_expired_hold_single',
                'booking_id'           => $bookingId,
                'booking_code'         => (string)($dp['Ma_Don_Dat_Phong'] ?? ''),
                'hotel_id'             => (int)($dp['Ma_Khach_San'] ?? 0),
                'from_status'          => 'cho_xac_nhan',
                'to_status'            => 'da_huy',
                'actor_id'             => $userId,
                'actor_role'           => $role,
                'released_rooms'       => (int)($res['released_rooms'] ?? 0),
                'protected_overridden' => !empty($res['protected_overridden']),
                'owner_approval_ref'   => $allowOverride ? $ownerApprovalRef : '',
                'override_reason'      => $allowOverride ? $overrideReason : '',
            ]);
        }
        return [
            'success'        => true,
            'http_status'    => 200,
            'released_rooms' => (int)($res['released_rooms'] ?? 0),
            'rollback_entry' => $res['rollback_entry'] ?? null,
            'message'        => (string)($res['message'] ?? 'Đã giải phóng giữ chỗ quá hạn thành công.'),
        ];
    }

    return [
        'success'     => false,
        'http_status' => 409,
        'reason'      => (string)($res['reason'] ?? 'cannot_release'),
        'protected'   => !empty($res['protected']),
        'message'     => (string)($res['message'] ?? 'Đơn không thuộc diện giải phóng giữ chỗ quá hạn.'),
    ];
}

/**
 * [BC158 / SEC-02 + BC162] Quét & giải phóng giữ chỗ quá hạn có kiểm soát theo đúng phạm vi quyền:
 * - Tái sử dụng 100% executeControlledExpiredHoldRelease() (khóa GET_LOCK, giới hạn tối đa 50/lượt,
 *   bảo vệ tuyệt đối đơn cọc/thanh toán và danh sách đơn bảo vệ #2/#3/#4/#427/#429/#465).
 * - admin / super_admin: chạy toàn hệ thống hoặc theo hotel_id chỉ định; được phép xem trước hoặc ghi đè kèm lý do.
 * - hotel_admin / doi_tac: bị giới hạn phạm vi khách sạn được giao (trả 403 nếu ngoài phạm vi hoặc chưa phân công).
 */
function releaseManagedExpiredBookingHoldsScoped(
    PDO $db,
    int $userId,
    string $role,
    int $filterHotelId = 0,
    int $limit = 50,
    array $options = []
): array {
    if ($userId <= 0 || !in_array($role, ['admin', 'super_admin', 'hotel_admin', 'doi_tac'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền quét giữ chỗ quá hạn.'];
    }

    if (!function_exists('boExecuteControlledExpiredHoldRelease') && is_file(__DIR__ . '/booking-hold-functions.php')) {
        require_once __DIR__ . '/booking-hold-functions.php';
    }
    if (!function_exists('boExecuteControlledExpiredHoldRelease') && !function_exists('executeControlledExpiredHoldRelease') && is_file(__DIR__ . '/booking-ops-functions.php')) {
        require_once __DIR__ . '/booking-ops-functions.php';
    }

    $scopeIds = [];
    if (in_array($role, ['admin', 'super_admin'], true)) {
        if ($filterHotelId > 0) {
            $scopeIds = [$filterHotelId];
        }
        $triggerSource = $filterHotelId > 0 ? 'admin_manual_scoped' : 'admin_manual';
    } else {
        $hotels = getManageableHotelsForPartner($db, $userId, $role);
        if (empty($hotels)) {
            return ['success' => false, 'http_status' => 403, 'message' => 'Tài khoản của bạn chưa được phân công khách sạn nào để thực hiện quét giữ chỗ quá hạn.'];
        }
        $allowedIds = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $hotels);
        if ($filterHotelId > 0) {
            if (!in_array($filterHotelId, $allowedIds, true)) {
                return ['success' => false, 'http_status' => 403, 'message' => 'Bạn không có quyền quét giữ chỗ cho khách sạn #' . $filterHotelId . ' (ngoài phạm vi phân công).'];
            }
            $scopeIds = [$filterHotelId];
        } else {
            $scopeIds = $allowedIds;
        }
        $triggerSource = 'hotel_admin_manual';
    }

    $execOpts = array_merge($options, [
        'trigger_source' => $options['trigger_source'] ?? $triggerSource,
        'actor_id'       => $userId,
        'actor_role'     => $role,
        'hotel_ids'      => $scopeIds,
        'max_orders'     => max(1, min(50, $limit)),
        'limit'          => max(1, min(50, $limit)),
    ]);
    return function_exists('boExecuteControlledExpiredHoldRelease')
        ? boExecuteControlledExpiredHoldRelease($db, $execOpts)
        : executeControlledExpiredHoldRelease($db, $execOpts);
}
