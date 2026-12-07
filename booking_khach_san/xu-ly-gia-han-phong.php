<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inventory-functions.php';
require_once __DIR__ . '/includes/price-functions.php';
require_once __DIR__ . '/includes/payment-functions.php';
require_once __DIR__ . '/includes/commission-functions.php';
if (is_file(__DIR__ . '/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/includes/booking-ops-functions.php';
}
if (is_file(__DIR__ . '/includes/physical-room-functions.php')) {
    require_once __DIR__ . '/includes/physical-room-functions.php';
}
if (is_file(__DIR__ . '/includes/service-functions.php')) {
    require_once __DIR__ . '/includes/service-functions.php';
}
if (is_file(__DIR__ . '/includes/deposit-policy-functions.php')) {
    require_once __DIR__ . '/includes/deposit-policy-functions.php';
}
if (is_file(__DIR__ . '/includes/mail-functions.php')) {
    require_once __DIR__ . '/includes/mail-functions.php';
}
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php');
    exit;
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.');
}

$db  = (new Database())->getConnection();
$uid = currentUserId();

// [BC172 WR-POST-007 + Wave 4 WR-ADM-014] NEVER trust client $_POST['room_type_id'] or $_POST['old_checkout'] for room/price calculation.
$bid          = (int)($_POST['booking_id'] ?? 0);
$newCheckout  = trim((string)($_POST['new_checkout'] ?? ''));
$extendMode   = trim((string)($_POST['extend_mode'] ?? 'instant'));
if (!in_array($extendMode, ['instant', 'request_review'], true)) {
    $extendMode = 'instant';
}
$customerNote = mb_substr(trim((string)($_POST['ghi_chu'] ?? '')), 0, 400, 'UTF-8');

$hasExtReqTable = false;
try {
    $hasExtReqTable = (bool)$db->query("SHOW TABLES LIKE 'YEU_CAU_GIA_HAN'")->fetchColumn();
} catch (Throwable $tblErr) {
    $hasExtReqTable = false;
}

$parsedNewCo = function_exists('boParseIsoDate')
    ? boParseIsoDate($newCheckout)
    : DateTimeImmutable::createFromFormat('!Y-m-d', $newCheckout);
if ($bid <= 0 || !$parsedNewCo || $parsedNewCo->format('Y-m-d') !== $newCheckout) {
    header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
    exit;
}

// ── Transaction (khóa DATPHONG + DATPHONG_PHONG + PHONG_TON, tính lại VAT & bảo toàn kho xác nhận) ──
try {
    $db->beginTransaction();

    $stmtLock = $db->prepare("
        SELECT dp.*
        FROM   DATPHONG dp
        WHERE  dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
        LIMIT  1
        FOR UPDATE
    ");
    $stmtLock->execute([':id' => $bid, ':uid' => $uid]);
    $dp = $stmtLock->fetch(PDO::FETCH_ASSOC);

    $allowExtend = ['da_xac_nhan', 'da_nhan_phong'];
    if (!$dp || !in_array((string)$dp['Trang_Thai_Dat_Phong'], $allowExtend, true)) {
        $db->rollBack();
        header('Location: ' . BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&error=cannot_extend');
        exit;
    }

    $oldCheckinDb  = (string)$dp['Ngay_Nhan_Phong'];
    $oldCheckoutDb = (string)$dp['Ngay_Tra_Phong'];
    if ($newCheckout <= $oldCheckoutDb) {
        $db->rollBack();
        header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
        exit;
    }

    if (function_exists('boValidateStayDateRange')) {
        $rangeVal = boValidateStayDateRange($oldCheckinDb, $newCheckout, true);
        if (empty($rangeVal['valid'])) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
            exit;
        }
    }

    // Luôn đọc Ma_Loai_Phong và So_Luong_Phong trực tiếp từ DATPHONG_PHONG theo thứ tự Ma_Loai_Phong ASC chống deadlock
    $stRooms = $db->prepare("
        SELECT Ma_Dat_Phong_Phong, Ma_Loai_Phong, Gia_Moi_Dem, So_Luong_Phong, Thanh_Tien
        FROM   DATPHONG_PHONG
        WHERE  Ma_Dat_Phong = :id
        ORDER  BY Ma_Loai_Phong ASC, Ma_Dat_Phong_Phong ASC
        FOR UPDATE
    ");
    $stRooms->execute([':id' => $bid]);
    $roomRows = $stRooms->fetchAll(PDO::FETCH_ASSOC);
    if (empty($roomRows)) {
        $db->rollBack();
        header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
        exit;
    }

    $soNgayGiaHan = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckoutDb)) / 86400));
    $soNgayMoi    = max(1, (int)((strtotime($newCheckout) - strtotime($oldCheckinDb)) / 86400));

    // Đọc tỷ lệ thuế VAT & phí dịch vụ theo cấu hình DOITAC của khách sạn (fallback 10% nếu chưa cấu hình)
    $taxFeePct = 10.0;
    try {
        $stHotelTax = $db->prepare("
            SELECT COALESCE(dt.Ty_Le_Thue_VAT, 10.00) + COALESCE(dt.Ty_Le_Phi_Dich_Vu, 0.00) AS total_tax_pct
            FROM   KHACHSAN ks
            LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = ks.Ma_Doi_Tac
            WHERE  ks.Ma_Khach_San = :hid
            LIMIT  1
        ");
        $stHotelTax->execute([':hid' => (int)$dp['Ma_Khach_San']]);
        $rawTaxPct = $stHotelTax->fetchColumn();
        if ($rawTaxPct !== false && is_numeric($rawTaxPct)) {
            $taxFeePct = max(0.0, min(50.0, (float)$rawTaxPct));
        }
    } catch (Throwable $taxErr) {
        $taxFeePct = 10.0;
    }

    // [BC172 Wave 4 / WR-ADM-014] Chế độ gửi yêu cầu nhân viên duyệt thủ công (YEU_CAU_GIA_HAN = cho_duyet)
    if ($extendMode === 'request_review') {
        if (!$hasExtReqTable) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=table_missing');
            exit;
        }
        $stDupReq = $db->prepare("
            SELECT Ma_Yeu_Cau
            FROM   YEU_CAU_GIA_HAN
            WHERE  Ma_Dat_Phong = :bid
              AND  Ngay_Tra_Moi = :co_new
              AND  Trang_Thai = 'cho_duyet'
            LIMIT  1
            FOR UPDATE
        ");
        $stDupReq->execute([':bid' => $bid, ':co_new' => $newCheckout]);
        if ($stDupReq->fetchColumn()) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=duplicate_pending');
            exit;
        }

        $estRoomTotal    = 0.0;
        $usedFallbackEst = false;
        $availNotes      = [];
        foreach ($roomRows as $rRow) {
            $rtId    = (int)($rRow['Ma_Loai_Phong'] ?? 0);
            $soPhong = max(1, (int)($rRow['So_Luong_Phong'] ?? 1));
            if ($rtId <= 0) {
                $db->rollBack();
                header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
                exit;
            }
            $priceCalc = calculateMultiNightRoomPrice($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
            if (!empty($priceCalc['ok'])) {
                $estRoomTotal = round($estRoomTotal + (float)($priceCalc['room_total'] ?? 0), 2);
            } else {
                $usedFallbackEst = true;
                $estRoomTotal = round($estRoomTotal + ((float)($rRow['Gia_Moi_Dem'] ?? 0) * $soPhong * $soNgayGiaHan), 2);
            }
            $availPeek = checkRoomAvailability($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, false, $bid);
            if (empty($availPeek['available'])) {
                $availNotes[] = 'Cần kiểm tra tồn phòng thủ công';
            }
        }
        if (function_exists('boAssertAssignedPhysicalRoomsConflictFreeForDates')) {
            $physReqPeek = boAssertAssignedPhysicalRoomsConflictFreeForDates($db, $bid, $oldCheckinDb, $newCheckout);
            if (empty($physReqPeek['ok'])) {
                $availNotes[] = 'Cảnh báo phòng vật lý đang gán bị xung đột lịch (cần chuyển phòng khi duyệt)';
            }
        }
        $estTax      = round($estRoomTotal * ($taxFeePct / 100.0));
        $estTotalFee = round(max(0.0, $estRoomTotal + $estTax), 2);

        $noteParts = [];
        if ($customerNote !== '') {
            $noteParts[] = 'Khách ghi chú: ' . $customerNote;
        }
        $sysCtx = sprintf(
            'Yêu cầu duyệt thủ công (+%d đêm: %s → %s, thuế/phí %.2f%%%s)',
            $soNgayGiaHan,
            date('d/m/Y', strtotime($oldCheckoutDb)),
            date('d/m/Y', strtotime($newCheckout)),
            $taxFeePct,
            $usedFallbackEst ? ', giá ước tính theo đơn gốc' : ''
        );
        if (!empty($availNotes)) {
            $sysCtx .= ' · ' . implode('; ', array_unique($availNotes));
        }
        $noteParts[] = $sysCtx;

        $db->prepare("
            INSERT INTO YEU_CAU_GIA_HAN (
                Ma_Dat_Phong, Ma_Nguoi_Dung, Ma_Khach_San,
                Ngay_Tra_Cu, Ngay_Tra_Moi, So_Dem_Them, Chi_Phi_Du_Kien,
                Trang_Thai, Ghi_Chu, Ma_Nguoi_Xu_Ly, Ngay_Tao, Ngay_Cap_Nhat
            ) VALUES (
                :bid, :uid, :hid,
                :co_old, :co_new, :nights, :est_fee,
                'cho_duyet', :ghi_chu, NULL, NOW(), NOW()
            )
        ")->execute([
            ':bid'     => $bid,
            ':uid'     => $uid,
            ':hid'     => (int)$dp['Ma_Khach_San'],
            ':co_old'  => $oldCheckoutDb,
            ':co_new'  => $newCheckout,
            ':nights'  => $soNgayGiaHan,
            ':est_fee' => $estTotalFee,
            ':ghi_chu' => implode(' | ', $noteParts),
        ]);

        $db->commit();
        header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&requested=1');
        exit;
    }

    $isConfirmedBooking = in_array((string)$dp['Trang_Thai_Dat_Phong'], ['da_xac_nhan', 'da_nhan_phong'], true)
        || !empty($dp['Ma_Xac_Nhan_Khach_San']);
    $hasExplicitLateCheckout = function_exists('boBookingHasExplicitLateCheckout')
        && boBookingHasExplicitLateCheckout($db, $bid);

    // [BC173 WR-BOOK-002] Khóa trước toàn bộ dòng PHONG_TON của tất cả hạng phòng theo thứ tự chuẩn
    $roomTypeIdsExt = [];
    foreach ($roomRows as $_rrId) {
        $rtTmp = (int)($_rrId['Ma_Loai_Phong'] ?? 0);
        if ($rtTmp > 0) {
            $roomTypeIdsExt[] = $rtTmp;
        }
    }
    $maxExtNight = date('Y-m-d', strtotime($newCheckout . ' -1 day'));
    $maxLockDate = $hasExplicitLateCheckout ? $newCheckout : $maxExtNight;
    if (function_exists('boOpsLockPhongTonSorted') && !empty($roomTypeIdsExt)) {
        boOpsLockPhongTonSorted($db, $roomTypeIdsExt, $oldCheckoutDb, $maxLockDate);
    }

    // [BC178 PMS-BUG-04] Khóa & kiểm định phòng vật lý đang gán (dang_gan / dang_o) trước khi gia hạn tự động
    if (function_exists('boAssertAssignedPhysicalRoomsConflictFreeForDates')) {
        $physExtInstantChk = boAssertAssignedPhysicalRoomsConflictFreeForDates($db, $bid, $oldCheckinDb, $newCheckout);
        if (empty($physExtInstantChk['ok'])) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=no_room&reason=physical_room_conflict&suggested_checkout=' . urlencode($newCheckout));
            exit;
        }
    }

    // Pha 1: Kiểm tra toàn bộ giá + tồn phòng + quỹ Trả phòng muộn 15:00 (#96) cho MỌI hạng phòng trước khi trừ kho
    $tienGiaHan  = 0.0;
    $roomUpdates = [];
    foreach ($roomRows as $rRow) {
        $rtId    = (int)($rRow['Ma_Loai_Phong'] ?? 0);
        $soPhong = max(1, (int)($rRow['So_Luong_Phong'] ?? 1));
        if ($rtId <= 0) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=invalid');
            exit;
        }

        $priceCalc = calculateMultiNightRoomPrice($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong);
        if (empty($priceCalc['ok'])) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=price_missing&suggested_checkout=' . urlencode($newCheckout));
            exit;
        }
        $roomExtTotal = round((float)($priceCalc['room_total'] ?? 0), 2);

        $availCheck = checkRoomAvailability($db, $rtId, $oldCheckoutDb, $newCheckout, $soPhong, true, $bid);
        if (empty($availCheck['available'])) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=no_room&suggested_checkout=' . urlencode($newCheckout));
            exit;
        }

        if ($hasExplicitLateCheckout && function_exists('boAssertLateCheckoutCapacityWithLock')) {
            $lcEval = boAssertLateCheckoutCapacityWithLock($db, $rtId, $newCheckout, $soPhong, $bid);
            if (empty($lcEval['ok'])) {
                $db->rollBack();
                header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=no_room&suggested_checkout=' . urlencode($newCheckout));
                exit;
            }
        }

        $tienGiaHan = round($tienGiaHan + $roomExtTotal, 2);
        $roomUpdates[] = [
            'dpp_id'            => (int)$rRow['Ma_Dat_Phong_Phong'],
            'room_type_id'      => $rtId,
            'so_phong'          => $soPhong,
            'thanh_tien_moi'    => round((float)$rRow['Thanh_Tien'] + $roomExtTotal, 2),
            'nightly_breakdown' => (array)($priceCalc['nightly_breakdown'] ?? []),
        ];
    }

    // Pha 2: Trừ kho nguyên tử cho tất cả hạng phòng sau khi mọi kiểm tra đã đạt
    foreach ($roomUpdates as $ruStock) {
        if (!decreaseInventory($db, $ruStock['room_type_id'], $oldCheckoutDb, $newCheckout, $ruStock['so_phong'], $bid)) {
            $db->rollBack();
            header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=no_room&suggested_checkout=' . urlencode($newCheckout));
            exit;
        }
        if ($isConfirmedBooking) {
            confirmHeldInventory($db, $ruStock['room_type_id'], $oldCheckoutDb, $newCheckout, $ruStock['so_phong']);
        }
    }

    $hasThuePhiCol = array_key_exists('Thue_Phi', $dp);
    $stSvc = $db->prepare('SELECT COALESCE(SUM(Thanh_Tien), 0) FROM DATPHONG_DICHVU WHERE Ma_Dat_Phong = :id');
    $stSvc->execute([':id' => $bid]);
    $tienDichVu  = round((float)$stSvc->fetchColumn(), 2);
    $soTienGiam  = round(max(0.0, (float)($dp['So_Tien_Giam'] ?? 0)), 2);
    $oldTongTien = round((float)$dp['Tong_Tien'], 2);
    $oldTamTinh  = round((float)$dp['Tam_Tinh'], 2);

    $thueCu = ($hasThuePhiCol && (float)$dp['Thue_Phi'] > 0.01)
        ? round((float)$dp['Thue_Phi'], 2)
        : round(max(0.0, $oldTongTien - ($oldTamTinh + $tienDichVu - $soTienGiam)), 2);
    $thueGiaHan = round($tienGiaHan * ($taxFeePct / 100.0));
    $thuePhiMoi = round($thueCu + $thueGiaHan, 2);
    $tamTinhMoi = round($oldTamTinh + $tienGiaHan, 2);
    $tongMoi    = round(max(0.0, $oldTongTien + $tienGiaHan + $thueGiaHan), 2);
    $priceDiff  = round($tongMoi - $oldTongTien, 2);

    $ghiChu = trim(((string)($dp['Yeu_Cau_Dac_Biet'] ?? '') !== '' ? $dp['Yeu_Cau_Dac_Biet'] . ' | ' : '')
        . 'Gia hạn đến ' . date('d/m/Y', strtotime($newCheckout)) . ' (thêm ' . $soNgayGiaHan . ' đêm)');

    $confirmedPaid = getConfirmedPaidAmount($db, $bid);
    $newPayStatus = syncBookingPaymentStatusAfterAmountChange(
        $db,
        $bid,
        $tongMoi,
        (string)$dp['Trang_Thai_Thanh_Toan'],
        (string)$dp['Trang_Thai_Dat_Phong']
    );

    // 1. Cập nhật DATPHONG (bao gồm Thue_Phi nếu cột tồn tại)
    $setClauses = [
        'Ngay_Tra_Phong        = :co',
        'So_Dem                = :nd',
        'Tam_Tinh              = :tt_tam',
        'Tong_Tien             = :tt',
        'Trang_Thai_Thanh_Toan = :pay_st',
        'Yeu_Cau_Dac_Biet      = :gc',
        'Ngay_Cap_Nhat         = NOW()',
    ];
    $updParams = [
        ':co'     => $newCheckout,
        ':nd'     => $soNgayMoi,
        ':tt_tam' => $tamTinhMoi,
        ':tt'     => $tongMoi,
        ':pay_st' => $newPayStatus,
        ':gc'     => $ghiChu,
        ':id'     => $bid,
    ];
    if ($hasThuePhiCol) {
        $setClauses[]           = 'Thue_Phi              = :thue_phi';
        $updParams[':thue_phi'] = $thuePhiMoi;
    }
    if ($confirmedPaid <= 0.01 && array_key_exists('So_Tien_Can_Coc', $dp) && function_exists('calculateBookingDepositSummary')) {
        $depPolicy = function_exists('getHotelDepositPolicy') ? getHotelDepositPolicy($db, (int)$dp['Ma_Khach_San']) : null;
        if (is_array($depPolicy)) {
            $depRecalc = calculateBookingDepositSummary($depPolicy, $tongMoi);
            $setClauses[]            = 'So_Tien_Can_Coc       = :can_coc';
            $updParams[':can_coc']   = round((float)($depRecalc['required_deposit'] ?? 0), 2);
        }
    }
    $db->prepare('UPDATE DATPHONG SET ' . implode(', ', $setClauses) . ' WHERE Ma_Dat_Phong = :id')
       ->execute($updParams);

    // 2. Cập nhật DATPHONG_PHONG & lưu snapshot giá từng đêm mới vào DATPHONG_GIA_PHONG
    $stUpdDpp = $db->prepare("
        UPDATE DATPHONG_PHONG
        SET Gia_Moi_Dem = :avg_price,
            Thanh_Tien  = :tt
        WHERE Ma_Dat_Phong_Phong = :pid
    ");
    $stDelSnap = $db->prepare('DELETE FROM DATPHONG_GIA_PHONG WHERE Ma_Dat_Phong_Phong = :pid AND Ngay_Luu_Tru >= :co_old');
    $stInsSnap = $db->prepare("
        INSERT INTO DATPHONG_GIA_PHONG (Ma_Dat_Phong_Phong, Ngay_Luu_Tru, Gia_Moi_Dem)
        VALUES (:pid, :ngay, :gia)
    ");
    foreach ($roomUpdates as $ru) {
        $avgPrice = round($ru['thanh_tien_moi'] / max(1, $soNgayMoi * $ru['so_phong']), 2);
        $stUpdDpp->execute([
            ':avg_price' => $avgPrice,
            ':tt'        => $ru['thanh_tien_moi'],
            ':pid'       => $ru['dpp_id'],
        ]);
        $stDelSnap->execute([':pid' => $ru['dpp_id'], ':co_old' => $oldCheckoutDb]);
        foreach ($ru['nightly_breakdown'] as $nightRow) {
            $stInsSnap->execute([
                ':pid'  => $ru['dpp_id'],
                ':ngay' => (string)$nightRow['ngay'],
                ':gia'  => (float)$nightRow['gia_thuc_te'],
            ]);
        }
    }

    // 3. [BC172 WR-POST-007] TUYỆT ĐỐI KHÔNG sửa So_Tien của bản ghi THANHTOAN đang cho_thanh_toan
    // để tránh phá vỡ liên kết VNPAY đang mở (gây IPN 04 Invalid amount). Khách sẽ thanh toán phần chênh lệch qua giao dịch mới.

    // 4. Ghi nhận lịch sử gia hạn vào LICH_SU_HO_TRO_DON
    try {
        $db->prepare("
            INSERT INTO LICH_SU_HO_TRO_DON (
                Ma_Dat_Phong, Ma_Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Thao_Tac,
                Ngay_Nhan_Truoc, Ngay_Tra_Truoc, Ngay_Nhan_Sau, Ngay_Tra_Sau,
                Tong_Tien_Truoc, Tong_Tien_Sau, Chenh_Lech_Tien, Da_Thanh_Toan, Ly_Do, Ngay_Thuc_Hien
            ) VALUES (
                :dp_id, :uid, :role, 'change_date',
                :ci_old, :co_old, :ci_new, :co_new,
                :t_old, :t_new, :diff, :paid, :ly_do, NOW()
            )
        ")->execute([
            ':dp_id'  => $bid,
            ':uid'    => $uid,
            ':role'   => currentUserRole() ?: 'customer',
            ':ci_old' => $oldCheckinDb,
            ':co_old' => $oldCheckoutDb,
            ':ci_new' => $oldCheckinDb,
            ':co_new' => $newCheckout,
            ':t_old'  => $oldTongTien,
            ':t_new'  => $tongMoi,
            ':diff'   => $priceDiff,
            ':paid'   => $confirmedPaid,
            ':ly_do'  => sprintf(
                'Gia hạn phòng thêm %d đêm (%s → %s), thuế/phí %.2f%% (+%s ₫)',
                $soNgayGiaHan,
                date('d/m/Y', strtotime($oldCheckoutDb)),
                date('d/m/Y', strtotime($newCheckout)),
                $taxFeePct,
                number_format($priceDiff, 0, ',', '.')
            ),
        ]);
    } catch (Throwable $auditErr) {
        error_log('[extend] audit insert skipped: ' . $auditErr->getMessage());
    }

    // 4b. [BC172 Wave 4 / WR-ADM-014] Ghi nhận bản ghi hoàn tất vào YEU_CAU_GIA_HAN
    if ($hasExtReqTable) {
        try {
            $ycNoteParts = [];
            if ($customerNote !== '') {
                $ycNoteParts[] = 'Khách ghi chú: ' . $customerNote;
            }
            $ycNoteParts[] = sprintf(
                'Gia hạn tự động hoàn tất (+%d đêm: %s → %s, thuế/phí %.2f%%, chênh lệch +%s ₫)',
                $soNgayGiaHan,
                date('d/m/Y', strtotime($oldCheckoutDb)),
                date('d/m/Y', strtotime($newCheckout)),
                $taxFeePct,
                number_format($priceDiff, 0, ',', '.')
            );
            $db->prepare("
                INSERT INTO YEU_CAU_GIA_HAN (
                    Ma_Dat_Phong, Ma_Nguoi_Dung, Ma_Khach_San,
                    Ngay_Tra_Cu, Ngay_Tra_Moi, So_Dem_Them, Chi_Phi_Du_Kien,
                    Trang_Thai, Ghi_Chu, Ma_Nguoi_Xu_Ly, Ngay_Tao, Ngay_Cap_Nhat
                ) VALUES (
                    :bid, :uid, :hid,
                    :co_old, :co_new, :nights, :fee,
                    'da_hoan_tat', :ghi_chu, NULL, NOW(), NOW()
                )
            ")->execute([
                ':bid'     => $bid,
                ':uid'     => $uid,
                ':hid'     => (int)$dp['Ma_Khach_San'],
                ':co_old'  => $oldCheckoutDb,
                ':co_new'  => $newCheckout,
                ':nights'  => $soNgayGiaHan,
                ':fee'     => $priceDiff,
                ':ghi_chu' => implode(' | ', $ycNoteParts),
            ]);
        } catch (Throwable $ycErr) {
            error_log('[WR-ADM-014] YEU_CAU_GIA_HAN insert skipped: ' . $ycErr->getMessage());
        }
    }

    // 5. Đồng bộ hoa hồng đơn
    syncBookingCommissionSnapshot($db, $bid);

    $db->commit();

    // 6. Phát thông báo trong ứng dụng & email xác nhận gia hạn (post-commit, không chặn chuyển hướng)
    try {
        if (function_exists('boEmitInAppBookingAlert')) {
            boEmitInAppBookingAlert(
                $db,
                $bid,
                (int)$dp['Ma_Khach_San'],
                $uid,
                'Gia hạn lưu trú thành công',
                sprintf(
                    'Đơn %s đã được gia hạn thêm %d đêm đến %s (chênh lệch +%s ₫).',
                    (string)($dp['Ma_Don_Dat_Phong'] ?? ('#' . $bid)),
                    $soNgayGiaHan,
                    date('d/m/Y', strtotime($newCheckout)),
                    number_format($priceDiff, 0, ',', '.')
                ),
                'booking_extended',
                'operator',
                $uid
            );
        }
        $extDedupSuffix = 'ext_instant_' . $bid . '_' . str_replace('-', '', $newCheckout);
        $extEmailCtx    = [
            'old_checkout' => $oldCheckoutDb,
            'new_checkout' => $newCheckout,
            'extra_nights' => $soNgayGiaHan,
            'price_diff'   => $priceDiff,
        ];
        if (!$db->inTransaction() && function_exists('sendBookingConfirmationEmail')) {
            sendBookingConfirmationEmail($db, $bid, 'booking_extended', $extDedupSuffix, null, $extEmailCtx);
        }
        if (!$db->inTransaction() && function_exists('sendPartnerBookingNotificationEmail')) {
            sendPartnerBookingNotificationEmail($db, $bid, 'booking_extended', $extDedupSuffix, null, $extEmailCtx);
        }
    } catch (Throwable $notifyErr) {
        error_log('[extend] post-commit notification skipped: ' . $notifyErr->getMessage());
    }

    $remainingAfter = max(0.0, round($tongMoi - $confirmedPaid, 2));
    $redirUrl = BASE_URL . 'chi-tiet-don-dat-phong.php?id=' . $bid . '&extended=1'
        . ($remainingAfter > 0.01 ? '&pay_balance=1' : '');
    header('Location: ' . $redirUrl);

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('[extend] error: ' . $e->getMessage());
    header('Location: ' . BASE_URL . 'gia-han-phong.php?id=' . $bid . '&error=failed');
}
exit;
