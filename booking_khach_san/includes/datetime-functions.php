<?php
/**
 * includes/datetime-functions.php
 * Pure business-time, timezone (Asia/Ho_Chi_Minh / +07:00), and stay-date validation helpers.
 *
 * Quy tắc thống nhất toàn hệ thống BookingOne (BC162):
 *  - Múi giờ nghiệp vụ duy nhất: Asia/Ho_Chi_Minh (UTC+07:00, không có DST).
 *  - Lưu trữ & truyền tải backend: ISO-8601 YYYY-MM-DD / YYYY-MM-DD HH:ii:ss.
 *  - Hiển thị giao diện tiếng Việt: dd/mm/yyyy (và dd/mm/yyyy HH:ii).
 *  - Quy tắc đêm cuối tuần thống nhất với price-functions.php: Đêm Thứ 6 (ISO 5) & Đêm Thứ 7 (ISO 6).
 *  - Toàn bộ hàm hỗ trợ tiêm ?string $referenceToday để kiểm thử mô phỏng thời gian thuần logic
 *    mà không bao giờ chỉnh đồng hồ hệ điều hành.
 */

if (!defined('BO_BUSINESS_TIMEZONE')) {
    define('BO_BUSINESS_TIMEZONE', 'Asia/Ho_Chi_Minh');
}
if (!defined('BO_MYSQL_TIMEZONE_OFFSET')) {
    define('BO_MYSQL_TIMEZONE_OFFSET', '+07:00');
}
if (!defined('BO_DEFAULT_MAX_STAY_NIGHTS')) {
    define('BO_DEFAULT_MAX_STAY_NIGHTS', 365);
}

if (!function_exists('boBusinessTimezone')) {
    function boBusinessTimezone(): DateTimeZone
    {
        static $tz = null;
        if ($tz === null) {
            $tz = new DateTimeZone(BO_BUSINESS_TIMEZONE);
        }
        return $tz;
    }
}

if (!function_exists('boParseIsoDate')) {
    /**
     * Phân tích nghiêm ngặt chuỗi ngày ISO YYYY-MM-DD thành DateTimeImmutable (00:00:00 Asia/Ho_Chi_Minh).
     * Từ chối mọi ngày lịch không tồn tại (VD: 2027-02-29, 2026-04-31, 2026-02-30, 2026-13-01).
     */
    function boParseIsoDate(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m)) {
            return null;
        }
        $year  = (int)$m[1];
        $month = (int)$m[2];
        $day   = (int)$m[3];
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, boBusinessTimezone());
        if ($dt === false) {
            return null;
        }
        $errs = DateTimeImmutable::getLastErrors();
        if (is_array($errs) && (($errs['warning_count'] ?? 0) > 0 || ($errs['error_count'] ?? 0) > 0)) {
            return null;
        }
        return ($dt->format('Y-m-d') === $trimmed) ? $dt : null;
    }
}

if (!function_exists('boParseDateTime')) {
    /**
     * Phân tích chuỗi ngày hoặc ngày giờ hợp lệ về DateTimeImmutable theo múi giờ nghiệp vụ Asia/Ho_Chi_Minh.
     */
    function boParseDateTime(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || strpos($trimmed, '0000-00-00') === 0) {
            return null;
        }

        $isoDate = boParseIsoDate($trimmed);
        if ($isoDate !== null) {
            return $isoDate;
        }

        $tz = boBusinessTimezone();

        // Chuẩn MySQL DATETIME: YYYY-MM-DD HH:ii:ss hoặc YYYY-MM-DD HH:ii
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $trimmed, $m)) {
            $y = (int)$m[1];
            $mo = (int)$m[2];
            $d = (int)$m[3];
            $h = (int)$m[4];
            $mi = (int)$m[5];
            $s = isset($m[6]) ? (int)$m[6] : 0;
            if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59) {
                return null;
            }
            $norm = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s);
            $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $norm, $tz);
            return ($dt !== false && $dt->format('Y-m-d H:i:s') === $norm) ? $dt : null;
        }

        // ISO-8601 kèm timezone offset hoặc Z (VD: 2026-12-05T17:00:00Z -> 2026-12-06 00:00:00 +07:00)
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $trimmed, $m)) {
            if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) {
                return null;
            }
            try {
                return (new DateTimeImmutable($trimmed))->setTimezone($tz);
            } catch (Throwable $e) {
                return null;
            }
        }

        return null;
    }
}

if (!function_exists('boToday')) {
    /**
     * Trả về ngày hôm nay (YYYY-MM-DD) theo Asia/Ho_Chi_Minh.
     * Chấp nhận $referenceToday dạng YYYY-MM-DD hoặc ISO datetime (hỗ trợ kiểm thử 00:00 rollover).
     */
    function boToday(?string $referenceToday = null): string
    {
        if ($referenceToday !== null && trim($referenceToday) !== '') {
            $parsed = boParseDateTime($referenceToday);
            if ($parsed !== null) {
                return $parsed->format('Y-m-d');
            }
        }
        return (new DateTimeImmutable('now', boBusinessTimezone()))->format('Y-m-d');
    }
}

if (!function_exists('boNow')) {
    /**
     * Trả về thời điểm hiện tại (YYYY-MM-DD HH:ii:ss) theo Asia/Ho_Chi_Minh.
     * Nếu $referenceToday chỉ là YYYY-MM-DD, ghép với giờ:phút:giây hiện tại tại +07:00.
     * Nếu $referenceToday là datetime đầy đủ (kể cả UTC Z), quy đổi chuẩn về Asia/Ho_Chi_Minh.
     */
    function boNow(?string $referenceToday = null): string
    {
        $tz = boBusinessTimezone();
        $live = new DateTimeImmutable('now', $tz);
        if ($referenceToday !== null && trim($referenceToday) !== '') {
            $trimmed = trim($referenceToday);
            $onlyDate = boParseIsoDate($trimmed);
            if ($onlyDate !== null) {
                return $onlyDate->format('Y-m-d') . ' ' . $live->format('H:i:s');
            }
            $parsedDt = boParseDateTime($trimmed);
            if ($parsedDt !== null) {
                return $parsedDt->setTimezone($tz)->format('Y-m-d H:i:s');
            }
        }
        return $live->format('Y-m-d H:i:s');
    }
}

if (!function_exists('boAddDays')) {
    /**
     * Cộng / trừ chính xác số ngày lịch trên chuỗi ISO YYYY-MM-DD.
     */
    function boAddDays(string $ymd, int $days): ?string
    {
        $dt = boParseIsoDate($ymd);
        if ($dt === null) {
            return null;
        }
        $modifier = ($days >= 0 ? '+' : '') . $days . ' days';
        return $dt->modify($modifier)->format('Y-m-d');
    }
}

if (!function_exists('boTomorrow')) {
    /**
     * Trả về ngày mai (YYYY-MM-DD) tính từ boToday($referenceToday).
     */
    function boTomorrow(?string $referenceToday = null): string
    {
        $today = boToday($referenceToday);
        return (string)boAddDays($today, 1);
    }
}

if (!function_exists('boDefaultStayDates')) {
    /**
     * Trả về cặp ngày lưu trú mặc định động theo thời gian thực: mặc định hôm nay -> ngày mai (1 đêm).
     */
    function boDefaultStayDates(?string $referenceToday = null, int $checkinOffsetDays = 0, int $nights = 1): array
    {
        $today  = boToday($referenceToday);
        $offset = max(0, $checkinOffsetDays);
        $n      = max(1, $nights);
        $ci     = (string)boAddDays($today, $offset);
        $co     = (string)boAddDays($ci, $n);

        return [
            'today'       => $today,
            'checkin'     => $ci,
            'checkout'    => $co,
            'nights'      => $n,
            'checkin_vn'  => boFormatVnDate($ci),
            'checkout_vn' => boFormatVnDate($co),
        ];
    }
}

if (!function_exists('boFormatVnDate')) {
    /**
     * Định dạng ngày ISO (YYYY-MM-DD hoặc datetime hợp lệ) thành chuỗi tiếng Việt dd/mm/yyyy.
     */
    function boFormatVnDate(?string $value, string $fallback = ''): string
    {
        if ($value === null || trim($value) === '') {
            return $fallback;
        }
        $trimmed = trim($value);
        $parsed = boParseDateTime($trimmed);
        if ($parsed !== null) {
            return $parsed->format('d/m/Y');
        }
        // Chấp nhận chuỗi đã ở định dạng dd/mm/yyyy nếu là ngày lịch có thực
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $trimmed, $m)) {
            if (checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
                return $trimmed;
            }
        }
        return $fallback;
    }
}

if (!function_exists('boFormatVnDateTime')) {
    /**
     * Định dạng datetime hợp lệ sang chuẩn tiếng Việt dd/mm/yyyy HH:ii (hoặc kèm giây).
     */
    function boFormatVnDateTime(?string $value, string $fallback = '', bool $withSeconds = false): string
    {
        if ($value === null || trim($value) === '') {
            return $fallback;
        }
        $parsed = boParseDateTime($value);
        if ($parsed === null) {
            return $fallback;
        }
        return $parsed->format($withSeconds ? 'd/m/Y H:i:s' : 'd/m/Y H:i');
    }
}

if (!function_exists('boComputeNights')) {
    /**
     * Tính chính xác số đêm lịch giữa checkin và checkout bằng DateTimeImmutable::diff().
     * Trả về 0 nếu bất kỳ ngày nào không hợp lệ hoặc checkout <= checkin.
     */
    function boComputeNights(?string $checkin, ?string $checkout): int
    {
        $ci = boParseIsoDate($checkin);
        $co = boParseIsoDate($checkout);
        if ($ci === null || $co === null || $co <= $ci) {
            return 0;
        }
        return (int)$ci->diff($co)->days;
    }
}

if (!function_exists('boIsWeekendNight')) {
    /**
     * Xác định đêm lưu trú có phải đêm cuối tuần hay không theo chuẩn thống nhất với price-functions.php:
     * Đêm Thứ 6 (ISO 5) và Đêm Thứ 7 (ISO 6). Trả về false nếu ngày không hợp lệ.
     */
    function boIsWeekendNight(string $ymd): bool
    {
        $dt = boParseIsoDate($ymd);
        if ($dt === null) {
            return false;
        }
        $dow = (int)$dt->format('N'); // 1=Mon .. 5=Fri, 6=Sat, 7=Sun
        return $dow === 5 || $dow === 6;
    }
}

if (!function_exists('boGetStayNightDates')) {
    /**
     * Sinh danh sách các đêm lưu trú [checkin, checkout) bằng phép cộng ngày lịch chính xác.
     */
    function boGetStayNightDates(?string $checkin, ?string $checkout, int $maxNights = BO_DEFAULT_MAX_STAY_NIGHTS): array
    {
        $ci = boParseIsoDate($checkin);
        $co = boParseIsoDate($checkout);
        if ($ci === null || $co === null || $co <= $ci) {
            return [];
        }
        $nights = (int)$ci->diff($co)->days;
        if ($maxNights > 0 && $nights > $maxNights) {
            return [];
        }
        $dates = [];
        $cur = $ci;
        while ($cur < $co) {
            $dates[] = $cur->format('Y-m-d');
            $cur = $cur->modify('+1 day');
        }
        return $dates;
    }
}

if (!function_exists('boValidateStayDateRange')) {
    /**
     * Kiểm tra toàn diện khoảng ngày lưu trú [checkin, checkout):
     *  - Cả 2 ngày phải đúng định dạng YYYY-MM-DD và là ngày lịch có thực (chặn 2027-02-29, 2026-04-31...).
     *  - Chặn ngày nhận phòng trong quá khứ (checkin < today) khi $allowPastCheckin = false.
     *  - Bắt buộc checkout > checkin (tối thiểu 1 đêm).
     *  - Tính chính xác số đêm qua cuối tháng, cuối năm, năm nhuận và giao thừa 00:00.
     *
     * @return array{
     *   valid: bool,
     *   reason: string,
     *   errors: string[],
     *   message: string,
     *   today: string,
     *   checkin: ?string,
     *   checkout: ?string,
     *   checkin_vn: string,
     *   checkout_vn: string,
     *   nights: int
     * }
     */
    function boValidateStayDateRange(
        ?string $checkin,
        ?string $checkout,
        bool $allowPastCheckin = false,
        ?string $referenceToday = null,
        int $maxNights = BO_DEFAULT_MAX_STAY_NIGHTS
    ): array {
        $today  = boToday($referenceToday);
        $errors = [];
        $reason = 'ok';

        $ciDt = boParseIsoDate($checkin);
        $coDt = boParseIsoDate($checkout);

        $ciIso = $ciDt ? $ciDt->format('Y-m-d') : null;
        $coIso = $coDt ? $coDt->format('Y-m-d') : null;

        if ($ciDt === null) {
            $errors[] = 'Ngày nhận phòng không hợp lệ (phải là ngày lịch có thực theo định dạng YYYY-MM-DD).';
            $reason   = 'invalid_checkin';
        }
        if ($coDt === null) {
            $errors[] = 'Ngày trả phòng không hợp lệ (phải là ngày lịch có thực theo định dạng YYYY-MM-DD).';
            if ($reason === 'ok') {
                $reason = 'invalid_checkout';
            }
        }

        $nights = 0;
        if ($ciDt !== null && $coDt !== null) {
            if (!$allowPastCheckin && $ciIso < $today) {
                $errors[] = 'Ngày nhận phòng (' . boFormatVnDate($ciIso) . ') không thể ở trong quá khứ (hôm nay là ' . boFormatVnDate($today) . ').';
                $reason   = 'past_checkin';
            }
            if ($coIso <= $ciIso) {
                $errors[] = 'Ngày trả phòng (' . boFormatVnDate($coIso) . ') phải sau ngày nhận phòng (' . boFormatVnDate($ciIso) . ') ít nhất 1 đêm.';
                if ($reason === 'ok') {
                    $reason = 'checkout_not_after_checkin';
                }
            } else {
                $nights = (int)$ciDt->diff($coDt)->days;
                if ($maxNights > 0 && $nights > $maxNights) {
                    $errors[] = 'Số đêm lưu trú (' . $nights . ' đêm) vượt quá giới hạn tối đa ' . $maxNights . ' đêm cho một đơn đặt phòng.';
                    if ($reason === 'ok') {
                        $reason = 'exceeds_max_nights';
                    }
                }
            }
        }

        $valid = empty($errors);
        return [
            'valid'       => $valid,
            'reason'      => $valid ? 'ok' : $reason,
            'errors'      => $errors,
            'message'     => $valid ? '' : implode(' ', $errors),
            'today'       => $today,
            'checkin'     => $ciIso,
            'checkout'    => $coIso,
            'checkin_vn'  => $ciIso !== null ? boFormatVnDate($ciIso) : '',
            'checkout_vn' => $coIso !== null ? boFormatVnDate($coIso) : '',
            'nights'      => $valid ? $nights : 0,
        ];
    }
}

if (!function_exists('boGetRollingHorizonWindow')) {
    /**
     * [BC163] Tính toán cửa sổ lịch tương lai động [horizon_start, horizon_end] (mặc định 365 ngày)
     * hoàn toàn theo boToday($referenceToday), không hardcode ngày.
     * Lưu ý ranh giới check-out: đêm lưu trú cuối cùng trong cửa sổ là horizon_end (ngày thứ N),
     * do đó ngày trả phòng hợp lệ tối đa cho đêm cuối là horizon_end + 1 ngày (day_max_checkout).
     */
    function boGetRollingHorizonWindow(?string $referenceToday = null, int $horizonDays = 365): array
    {
        $today = boToday($referenceToday);
        $days  = max(1, min(365, $horizonDays));
        $end   = (string)boAddDays($today, $days - 1);
        $maxCo = (string)boAddDays($end, 1);

        return [
            'today'               => $today,
            'horizon_days'        => $days,
            'horizon_start'       => $today,
            'horizon_end'         => $end,
            'horizon_start_vn'    => boFormatVnDate($today),
            'horizon_end_vn'      => boFormatVnDate($end),
            'day_max_checkout'    => $maxCo,
            'day_max_checkout_vn' => boFormatVnDate($maxCo),
        ];
    }
}

if (!function_exists('boCheckStayAgainstCalendarHorizon')) {
    /**
     * [BC163] Kiểm tra cặp ngày lưu trú [checkin, checkout) so với ranh giới cửa sổ lịch tương lai ($calendarMaxDate).
     * Quy ước nửa mở [checkin, checkout):
     *  - Check-in = horizon_end (VD: 2027-12-04), Check-out = horizon_end + 1 (2027-12-05) -> 1 đêm [2027-12-04] => HỢP LỆ (within_horizon = true).
     *  - Check-in = horizon_end (2027-12-04), Check-out = horizon_end + 2 (2027-12-06) -> đêm 2027-12-05 vượt ranh giới => overflow_nights = ['2027-12-05'].
     */
    function boCheckStayAgainstCalendarHorizon(
        ?string $checkin,
        ?string $checkout,
        ?string $calendarMaxDate,
        ?string $referenceToday = null,
        bool $allowPastCheckin = false
    ): array {
        $base = boValidateStayDateRange($checkin, $checkout, $allowPastCheckin, $referenceToday);
        $maxDt = boParseIsoDate($calendarMaxDate);
        $maxIso = $maxDt ? $maxDt->format('Y-m-d') : null;

        if (!$base['valid']) {
            return array_merge($base, [
                'within_horizon'    => false,
                'calendar_max_date' => $maxIso,
                'last_stay_night'   => null,
                'overflow_nights'   => [],
            ]);
        }

        $stayNights = boGetStayNightDates($base['checkin'], $base['checkout']);
        $lastNight  = !empty($stayNights) ? $stayNights[count($stayNights) - 1] : null;
        if ($maxIso === null) {
            return array_merge($base, [
                'within_horizon'    => false,
                'reason'            => 'missing_calendar_horizon',
                'message'           => 'Hạng phòng chưa có dữ liệu cửa sổ lịch tương lai hợp lệ.',
                'calendar_max_date' => null,
                'last_stay_night'   => $lastNight,
                'overflow_nights'   => $stayNights,
            ]);
        }

        $overflow = [];
        foreach ($stayNights as $n) {
            if ($n > $maxIso) {
                $overflow[] = $n;
            }
        }

        $within = empty($overflow);
        $msg = $within
            ? ''
            : sprintf(
                'Khoảng lưu trú có %d đêm (%s) vượt quá ranh giới lịch mở bán hiện tại (%s).',
                count($overflow),
                boFormatVnDate($overflow[0]) . (count($overflow) > 1 ? (' → ' . boFormatVnDate($overflow[count($overflow) - 1])) : ''),
                boFormatVnDate($maxIso)
            );

        return array_merge($base, [
            'within_horizon'    => $within,
            'reason'            => $within ? 'ok' : 'exceeds_calendar_horizon',
            'message'           => $msg,
            'calendar_max_date' => $maxIso,
            'last_stay_night'   => $lastNight,
            'overflow_nights'   => $overflow,
        ]);
    }
}
