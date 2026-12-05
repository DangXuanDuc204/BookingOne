<?php
/**
 * includes/coupon-functions.php
 * Kiểm tra điều kiện & tính toán giảm giá từ MA_GIAM_GIA + KHUYENMAI tại server.
 */

function validateAndCalculateCoupon(
    PDO $db,
    string $rawCode,
    int $hotelId,
    float $tienPhong,
    float $tienDichVu,
    float $thuePhi,
    bool $forUpdate = false
): array {
    $code          = strtoupper(trim($rawCode));
    $tongTruocGiam = round(max(0.0, $tienPhong + $tienDichVu + $thuePhi), 2);

    if ($code === '') {
        return [
            'ok'            => true,
            'applied'       => false,
            'coupon_id'     => null,
            'code'          => '',
            'discount'      => 0.0,
            'total_before'  => $tongTruocGiam,
            'total_after'   => $tongTruocGiam,
            'deposit_30'    => round($tongTruocGiam * 0.30),
            'reason'        => '',
            'message'       => '',
        ];
    }

    $sql = "
        SELECT mg.*,
               km.Ten_Khuyen_Mai,
               km.Ngay_Bat_Dau,
               km.Ngay_Ket_Thuc,
               km.Trang_Thai AS KM_Trang_Thai
        FROM   MA_GIAM_GIA mg
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        WHERE  UPPER(mg.Code) = :code
        LIMIT  1
    " . ($forUpdate ? ' FOR UPDATE' : '');

    $st = $db->prepare($sql);
    $st->execute([':code' => $code]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    $fail = static function (string $reason, string $msg) use ($code, $tongTruocGiam): array {
        return [
            'ok'            => false,
            'applied'       => false,
            'coupon_id'     => null,
            'code'          => $code,
            'discount'      => 0.0,
            'total_before'  => $tongTruocGiam,
            'total_after'   => $tongTruocGiam,
            'deposit_30'    => round($tongTruocGiam * 0.30),
            'reason'        => $reason,
            'message'       => $msg,
        ];
    };

    if (!$row) {
        return $fail('not_found', 'Mã giảm giá không tồn tại.');
    }
    if (($row['Trang_Thai'] ?? '') !== 'active') {
        return $fail('inactive', 'Mã giảm giá hiện đang tạm ngưng.');
    }

    if (!empty($row['Ma_Khuyen_Mai'])) {
        if (($row['KM_Trang_Thai'] ?? '') !== 'active') {
            return $fail('campaign_inactive', 'Chương trình khuyến mãi của mã này không hoạt động.');
        }
        $today = date('Y-m-d');
        if (!empty($row['Ngay_Bat_Dau']) && $today < (string)$row['Ngay_Bat_Dau']) {
            return $fail('not_started', 'Mã giảm giá chưa đến thời gian áp dụng.');
        }
        if (!empty($row['Ngay_Ket_Thuc']) && $today > (string)$row['Ngay_Ket_Thuc']) {
            return $fail('expired', 'Mã giảm giá đã hết hạn sử dụng.');
        }
    }

    $scopeHotelId = (int)($row['Ma_Khach_San'] ?? 0);
    if ($scopeHotelId > 0 && $scopeHotelId !== $hotelId) {
        return $fail('wrong_hotel', 'Mã giảm giá này không áp dụng cho khách sạn đang chọn.');
    }

    $soLuong     = $row['So_Luong'] !== null ? (int)$row['So_Luong'] : null;
    $soLanDaDung = (int)($row['So_Lan_Da_Dung'] ?? 0);
    if ($soLuong !== null && $soLuong > 0 && $soLanDaDung >= $soLuong) {
        return $fail('out_of_uses', 'Mã giảm giá đã hết lượt sử dụng.');
    }

    $donToiThieu = round(max(0.0, (float)($row['Gia_Tri_Don_Toi_Thieu'] ?? 0)), 2);
    if ($donToiThieu > 0 && $tongTruocGiam + 0.01 < $donToiThieu) {
        return $fail(
            'min_order',
            'Đơn đặt phòng cần đạt tối thiểu ' . number_format($donToiThieu, 0, ',', '.') . ' ₫ để áp dụng mã này.'
        );
    }

    $loaiGiam   = (string)($row['Loai_Giam'] ?? 'phan_tram');
    $giaTriGiam = max(0.0, (float)($row['Gia_Tri_Giam'] ?? 0));
    if ($loaiGiam === 'phan_tram') {
        $pct         = min(100.0, $giaTriGiam);
        $rawDiscount = round($tongTruocGiam * ($pct / 100.0));
    } else {
        $rawDiscount = round($giaTriGiam);
    }

    $discount   = round(min($tongTruocGiam, max(0.0, $rawDiscount)), 2);
    $totalAfter = round(max(0.0, $tongTruocGiam - $discount), 2);

    return [
        'ok'            => true,
        'applied'       => true,
        'coupon_id'     => (int)$row['Ma_Giam_Gia'],
        'code'          => (string)$row['Code'],
        'loai_giam'     => $loaiGiam,
        'gia_tri_giam'  => $giaTriGiam,
        'discount'      => $discount,
        'total_before'  => $tongTruocGiam,
        'total_after'   => $totalAfter,
        'deposit_30'    => round($totalAfter * 0.30),
        'reason'        => '',
        'message'       => 'Áp dụng mã ' . (string)$row['Code'] . ' thành công: giảm ' . number_format($discount, 0, ',', '.') . ' ₫.',
    ];
}

function consumeCouponUsage(PDO $db, int $maGiamGia): bool
{
    if ($maGiamGia <= 0) {
        return false;
    }
    $st = $db->prepare("
        UPDATE MA_GIAM_GIA
        SET    So_Lan_Da_Dung = So_Lan_Da_Dung + 1
        WHERE  Ma_Giam_Gia = :id
          AND  Trang_Thai = 'active'
          AND  (So_Luong IS NULL OR So_Luong <= 0 OR So_Lan_Da_Dung < So_Luong)
    ");
    $st->execute([':id' => $maGiamGia]);
    return $st->rowCount() === 1;
}

/**
 * Hoàn trả 1 lượt sử dụng mã giảm giá khi hủy đơn (chỉ gọi trong transaction đã khóa DATPHONG).
 */
function restoreCouponUsageOnCancel(PDO $db, int $maGiamGia): bool
{
    if ($maGiamGia <= 0) {
        return false;
    }
    $stLock = $db->prepare('SELECT Ma_Giam_Gia, So_Lan_Da_Dung FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :id LIMIT 1 FOR UPDATE');
    $stLock->execute([':id' => $maGiamGia]);
    $row = $stLock->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['So_Lan_Da_Dung'] <= 0) {
        return false;
    }
    $stUpd = $db->prepare('UPDATE MA_GIAM_GIA SET So_Lan_Da_Dung = GREATEST(0, So_Lan_Da_Dung - 1) WHERE Ma_Giam_Gia = :id AND So_Lan_Da_Dung > 0');
    $stUpd->execute([':id' => $maGiamGia]);
    return $stUpd->rowCount() === 1;
}
