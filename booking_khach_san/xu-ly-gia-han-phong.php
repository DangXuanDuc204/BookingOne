<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
require_once __DIR__ . '/includes/commission-functions.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit;
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.');
}

$db  = (new Database())->getConnection();
$uid = currentUserId();

$bid         = (int)  ($_POST['booking_id']   ?? 0);
$oldCheckout = trim(   $_POST['old_checkout']  ?? '');
$newCheckout = trim(   $_POST['new_checkout']  ?? '');
$roomTypeId  = (int)  ($_POST['room_type_id'] ?? 0);

// ── Validate cơ bản ───────────────────────────────────────────────────────────
if ($bid <= 0
    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $oldCheckout)
    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newCheckout)
    || $newCheckout <= $oldCheckout)
{
    header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
    exit;
}

// ── Transaction (khóa dòng DATPHONG + PHONG_TON + đồng bộ thanh toán & hoa hồng) ──
try {
    $db->beginTransaction();

    $stmtLock = $db->prepare("
        SELECT dp.Ma_Dat_Phong, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
               dp.So_Dem, dp.Tong_Tien, dp.Tam_Tinh, dp.Yeu_Cau_Dac_Biet,
               dpp.Ma_Dat_Phong_Phong, dpp.Ma_Loai_Phong,
               dpp.Gia_Moi_Dem, dpp.So_Luong_Phong, dpp.Thanh_Tien
        FROM DATPHONG dp
        LEFT JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
        WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
        LIMIT 1
        FOR UPDATE
    ");
    $stmtLock->execute([':id' => $bid, ':uid' => $uid]);
    $dp = $stmtLock->fetch();

    $allowExtend = ['da_xac_nhan', 'da_nhan_phong'];
    if (!$dp || !in_array($dp['Trang_Thai_Dat_Phong'], $allowExtend, true)) {
        $db->rollBack();
        header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&error=cannot_extend');
        exit;
    }

    if ($newCheckout <= $dp['Ngay_Tra_Phong']) {
        $db->rollBack();
        header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
        exit;
    }

    $soPhong = max(1, (int)($dp['So_Luong_Phong'] ?? 1));
    $rtId    = $roomTypeId > 0 ? $roomTypeId : (int)($dp['Ma_Loai_Phong'] ?? 0);

    $soNgayGiaHan = max(1, (int)((strtotime($newCheckout) - strtotime($dp['Ngay_Tra_Phong'])) / 86400));
    $soNgayMoi    = max(1, (int)((strtotime($newCheckout) - strtotime($dp['Ngay_Nhan_Phong'])) / 86400));
    $tienGiaHan   = (float)($dp['Gia_Moi_Dem'] ?? 0) * $soPhong * $soNgayGiaHan;

    if ($rtId > 0) {
        $priceCalc = calculateMultiNightRoomPrice($db, $rtId, $dp['Ngay_Tra_Phong'], $newCheckout, $soPhong);
        if (empty($priceCalc['ok'])) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=price_missing');
            exit;
        }
        $tienGiaHan = (float)($priceCalc['room_total'] ?? 0);

        $availCheck = checkRoomAvailability($db, $rtId, $dp['Ngay_Tra_Phong'], $newCheckout, $soPhong, true);
        if (!$availCheck['available'] || !decreaseInventory($db, $rtId, $dp['Ngay_Tra_Phong'], $newCheckout, $soPhong)) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=no_room');
            exit;
        }
    }

    $tamTinhMoi   = (float)$dp['Tam_Tinh'] + $tienGiaHan;
    $tongMoi      = (float)$dp['Tong_Tien'] + $tienGiaHan;
    $thanhTienMoi = (float)$dp['Thanh_Tien'] + $tienGiaHan;
    $ghiChu       = trim(($dp['Yeu_Cau_Dac_Biet'] ? $dp['Yeu_Cau_Dac_Biet'] . ' | ' : '')
        . 'Gia hạn đến ' . $newCheckout . ' (thêm ' . $soNgayGiaHan . ' đêm)');

    $newPayStatus = syncBookingPaymentStatusAfterAmountChange(
        $db,
        $bid,
        $tongMoi,
        (string)$dp['Trang_Thai_Thanh_Toan'],
        (string)$dp['Trang_Thai_Dat_Phong']
    );

    // 1. Cập nhật DATPHONG
    $db->prepare("
        UPDATE DATPHONG
        SET Ngay_Tra_Phong        = :co,
            So_Dem                = :nd,
            Tam_Tinh              = :tt_tam,
            Tong_Tien             = :tt,
            Trang_Thai_Thanh_Toan = :pay_st,
            Yeu_Cau_Dac_Biet      = :gc,
            Ngay_Cap_Nhat         = NOW()
        WHERE Ma_Dat_Phong = :id
    ")->execute([
        ':co'     => $newCheckout,
        ':nd'     => $soNgayMoi,
        ':tt_tam' => $tamTinhMoi,
        ':tt'     => $tongMoi,
        ':pay_st' => $newPayStatus,
        ':gc'     => $ghiChu,
        ':id'     => $bid,
    ]);

    // 2. Cập nhật DATPHONG_PHONG nếu có
    if (!empty($dp['Ma_Dat_Phong_Phong'])) {
        $db->prepare("
            UPDATE DATPHONG_PHONG
            SET Thanh_Tien = :tt
            WHERE Ma_Dat_Phong_Phong = :pid
        ")->execute([
            ':tt'  => $thanhTienMoi,
            ':pid' => $dp['Ma_Dat_Phong_Phong'],
        ]);
    }

    // 3. Cập nhật THANHTOAN chờ thanh toán nếu có
    $db->prepare("
        UPDATE THANHTOAN
        SET So_Tien = :tt
        WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'cho_thanh_toan'
    ")->execute([':tt' => $tongMoi, ':id' => $bid]);

    // 4. Đồng bộ hoa hồng đơn
    syncBookingCommissionSnapshot($db, $bid);

    $db->commit();

    header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&extended=1');

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('[extend] error: ' . $e->getMessage());
    header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=failed');
}
exit;
