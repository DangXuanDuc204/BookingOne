<?php
/**
 * includes/booking-request-functions.php
 * Báo cáo 81.1 - Luồng "Gửi yêu cầu đặt phòng" cho khách sạn tham khảo (reference) có hạng phòng thật.
 * Không thu tiền, không tạo đơn đặt phòng, không trừ tồn kho. Khách sạn/quản trị xác nhận thủ công.
 */

if (!function_exists('boClassifyRoomCapacityFit') && is_file(__DIR__ . '/capacity-fit-functions.php')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}

function brStatusMeta(): array
{
    return [
        'cho_xu_ly'             => ['label' => 'Chờ xử lý',               'bg' => '#fef3c7', 'fg' => '#92400e'],
        'dang_lien_he'          => ['label' => 'Đang liên hệ',            'bg' => '#dbeafe', 'fg' => '#1e40af'],
        'cho_khach_san_xac_nhan'=> ['label' => 'Chờ khách sạn xác nhận',  'bg' => '#e0f2fe', 'fg' => '#0369a1'],
        'da_xac_nhan'           => ['label' => 'Đã được khách sạn xác nhận','bg' => '#dcfce7', 'fg' => '#166534'],
        'tu_choi'               => ['label' => 'Không thể đáp ứng',       'bg' => '#fee2e2', 'fg' => '#991b1b'],
        'da_huy'                => ['label' => 'Đã hủy',                  'bg' => '#e2e8f0', 'fg' => '#334155'],
    ];
}

/** Trạng thái còn có thể xử lý / hủy */
function brOpenStatuses(): array
{
    return ['cho_xu_ly', 'dang_lien_he', 'cho_khach_san_xac_nhan'];
}

function brGenerateCode(PDO $db): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 8; $try++) {
        $code = 'YC';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $st = $db->prepare('SELECT 1 FROM YEU_CAU_DAT_PHONG WHERE Ma_Tra_Cuu = :c LIMIT 1');
        $st->execute([':c' => $code]);
        if (!$st->fetchColumn()) {
            return $code;
        }
    }
    throw new RuntimeException('Không tạo được mã tra cứu.');
}

/** Hạng phòng thật của khách sạn công khai (reference hoặc active, không ẩn khỏi danh mục chính). */
function brFetchRoom(PDO $db, int $roomId): ?array
{
    $st = $db->prepare("
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong,
               lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Tong_Suc_Chua_Toi_Da,
               lp.Trang_Thai_Mo_Ban, lp.Loai_Giuong, lp.Dien_Tich_M2,
               k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai, k.Dia_Chi, tt.Ten_Tinh_Thanh
        FROM LOAI_PHONG lp
        JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE lp.Ma_Loai_Phong = :id
          AND lp.Trang_Thai = 'active'
          AND k.Trang_Thai IN ('reference', 'active')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        LIMIT 1
    ");
    $st->execute([':id' => $roomId]);
    $row = $st->fetch();
    return $row ?: null;
}

/** Khách sạn công khai (reference) chưa có hạng phòng cụ thể -> cho phép yêu cầu tư vấn cấp khách sạn. */
function brFetchHotelForConsult(PDO $db, int $hotelId): ?array
{
    $st = $db->prepare("
        SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai AS KS_Trang_Thai, k.Dia_Chi, tt.Ten_Tinh_Thanh
        FROM KHACHSAN k
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE k.Ma_Khach_San = :id
          AND k.Trang_Thai IN ('reference', 'active')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
        LIMIT 1
    ");
    $st->execute([':id' => $hotelId]);
    $row = $st->fetch();
    if (!$row) { return null; }
    $row['Ma_Loai_Phong']       = null;
    $row['Ten_Loai_Phong']      = null;
    // Đây là yêu cầu tư vấn cấp khách sạn, không phải một hạng phòng đã xác minh.
    // Không gán sức chứa thay thế vì điều đó có thể khiến giao diện kết luận sai
    // về số phòng/phù hợp khi khách sạn chưa công bố danh mục phòng.
    $row['So_Nguoi_Lon_Toi_Da']  = null;
    $row['So_Tre_Em_Toi_Da']     = null;
    $row['Tong_Suc_Chua_Toi_Da'] = null;
    $row['Trang_Thai_Mo_Ban']    = 'tham_khao';
    $row['Loai_Giuong']          = null;
    return $row;
}

/**
 * [BC178 Layer 5] Validate booking consultation request input using the unified 4-state classifier.
 * - NEVER fabricates adult=1 or child=2 when DB columns are NULL.
 * - Strictly blocks provable NOT_FIT requests.
 * - Allows VERIFIED_FIT, and allows CONDITIONAL_FIT / UNKNOWN_CAPACITY consultation requests
 *   ONLY with explicit recorded `capacity_fit_state` & `requires_adult_limit_confirmation` metadata.
 *
 * @return array{
 *   errors: string[],
 *   data: array<string, mixed>,
 *   capacity_fit_state: string,
 *   requires_adult_limit_confirmation: bool,
 *   capacity_fit_badge_vi: string,
 *   capacity_fit_badge_tone: string,
 *   capacity_fit: array<string, mixed>|null
 * }
 */
function brValidateInput(array $in, array $room): array
{
    $errors = [];
    $today  = date('Y-m-d');
    $d = [
        'checkin'  => trim((string)($in['checkin'] ?? '')),
        'checkout' => trim((string)($in['checkout'] ?? '')),
        'adults'   => (int)($in['adults'] ?? 0),
        'children' => (int)($in['children'] ?? 0),
        'rooms'    => (int)($in['rooms'] ?? 1),
        'name'     => trim((string)($in['name'] ?? '')),
        'email'    => trim((string)($in['email'] ?? '')),
        'phone'    => trim((string)($in['phone'] ?? '')),
        'note'     => trim((string)($in['note'] ?? '')),
    ];
    $okDate = static fn(string $s): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
    if (!$okDate($d['checkin']) || !$okDate($d['checkout'])) {
        $errors[] = 'Vui lòng chọn ngày nhận và ngày trả phòng hợp lệ.';
    } else {
        if ($d['checkin'] < $today) {
            $errors[] = 'Ngày nhận phòng không được nằm trong quá khứ.';
        }
        if ($d['checkout'] <= $d['checkin']) {
            $errors[] = 'Ngày trả phòng phải sau ngày nhận phòng.';
        } elseif ((strtotime($d['checkout']) - strtotime($d['checkin'])) / 86400 > 30) {
            $errors[] = 'Thời gian lưu trú tối đa cho một yêu cầu là 30 đêm.';
        }
    }
    if ($d['rooms'] < 1 || $d['rooms'] > 50) {
        $errors[] = 'Số phòng phải từ 1 đến 50.';
    }
    if ($d['adults'] < 1) {
        $errors[] = 'Cần ít nhất 1 người lớn.';
    }
    if ($d['children'] < 0) {
        $errors[] = 'Số trẻ em không hợp lệ.';
    }

    $isConsultOnly        = empty($room['Ma_Loai_Phong']);
    $capacityFit          = null;
    $capacityState        = BO_CAP_UNKNOWN_CAPACITY;
    $requiresAdultConfirm = true;
    $badgeVi              = 'Chưa công bố sức chứa';
    $badgeTone            = 'slate';

    if ($isConsultOnly) {
        // Yêu cầu tư vấn cấp khách sạn (chưa chọn hạng phòng cụ thể): áp dụng hàng rào chống lạm dụng biểu mẫu + quy tắc >= 1 người lớn/phòng
        if ($d['rooms'] > $d['adults']) {
            $errors[] = 'Mỗi phòng lưu trú cần có ít nhất 1 người lớn đi kèm (số phòng không được lớn hơn số người lớn).';
        }
        if ($d['adults'] > 200) {
            $errors[] = 'Số lượng người lớn vượt giới hạn gửi yêu cầu trực tuyến (tối đa 200 người lớn).';
        }
        if ($d['children'] > 100) {
            $errors[] = 'Số lượng trẻ em vượt giới hạn gửi yêu cầu trực tuyến (tối đa 100 trẻ em).';
        }
    } elseif ($d['adults'] >= 1 && $d['children'] >= 0 && $d['rooms'] >= 1) {
        $capacityFit          = boClassifyRoomCapacityFit($room, $d['adults'], $d['children'], $d['rooms']);
        $badge                = boFormatRoomCapacityBadgeVi($capacityFit, true);
        $capacityState        = (string)$capacityFit['state'];
        $requiresAdultConfirm = !empty($capacityFit['requires_adult_limit_confirmation']);
        $badgeVi              = (string)$badge['label_vi'];
        $badgeTone            = (string)$badge['tone'];

        if ($capacityState === BO_CAP_NOT_FIT) {
            $rc   = (string)($capacityFit['reason_code'] ?? '');
            $maxA = $capacityFit['max_adults'];
            $maxC = $capacityFit['max_children'];
            $effT = $capacityFit['effective_total'];
            if ($rc === 'excess_rooms_exceed_adults') {
                $errors[] = 'Mỗi phòng lưu trú bắt buộc phải có ít nhất 1 người lớn đi kèm: không thể yêu cầu ' . $d['rooms'] . ' phòng cho ' . $d['adults'] . ' người lớn.';
            } elseif ($rc === 'unsupervised_child_room') {
                $errors[] = 'Mỗi phòng có trẻ em bắt buộc phải có ít nhất 1 người lớn đi kèm trong cùng phòng. Vui lòng chọn hạng phòng gia đình hoặc điều chỉnh số phòng phù hợp.';
            } elseif ($rc === 'adult_limit_exceeded' && $maxA !== null) {
                $errors[] = 'Hạng phòng này nhận tối đa ' . ((int)$maxA * $d['rooms']) . ' người lớn cho ' . $d['rooms'] . ' phòng (tối đa ' . (int)$maxA . ' người lớn/phòng).';
            } elseif ($rc === 'child_limit_exceeded') {
                if ($maxA !== null && $maxC === null) {
                    $errors[] = 'Hạng phòng này chưa xác minh chính sách trẻ em (mức xác minh hiện tại: 0 trẻ em). Vui lòng điều chỉnh số khách hoặc chọn hạng phòng phù hợp.';
                } elseif ($maxC !== null && (int)$maxC === 0) {
                    $errors[] = 'Hạng phòng này đã xác minh không nhận thêm trẻ em.';
                } else {
                    $errors[] = 'Số lượng trẻ em (' . $d['children'] . ') vượt sức chứa tối đa của ' . $d['rooms'] . ' phòng (tối đa ' . ((int)$maxC * $d['rooms']) . ' trẻ em).';
                }
            } else {
                $totalGuests = $d['adults'] + $d['children'];
                $totalCap    = ($effT !== null) ? ((int)$effT * $d['rooms']) : 0;
                $errors[]    = 'Tổng số khách (' . $totalGuests . ' khách) vượt tổng sức chứa tối đa của ' . $d['rooms'] . ' phòng (tối đa ' . $totalCap . ' khách).';
            }
        } elseif ($capacityState === BO_CAP_UNKNOWN_CAPACITY) {
            if ($d['adults'] > 200 || $d['children'] > 100) {
                $errors[] = 'Số lượng khách vượt giới hạn gửi yêu cầu trực tuyến (tối đa 200 người lớn, 100 trẻ em).';
            }
        }
    }

    if (mb_strlen($d['name']) < 2 || mb_strlen($d['name']) > 100) {
        $errors[] = 'Vui lòng nhập họ tên người liên hệ (2–100 ký tự).';
    }
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($d['email']) > 150) {
        $errors[] = 'Email liên hệ không hợp lệ.';
    }
    if (!preg_match('/^[0-9+\s().-]{8,20}$/', $d['phone'])) {
        $errors[] = 'Số điện thoại liên hệ không hợp lệ.';
    }
    if (mb_strlen($d['note']) > 500) {
        $errors[] = 'Ghi chú tối đa 500 ký tự.';
    }

    $d['capacity_fit_state']                = $capacityState;
    $d['requires_adult_limit_confirmation'] = $requiresAdultConfirm;
    $d['capacity_fit_badge_vi']             = $badgeVi;
    $d['capacity_fit_badge_tone']           = $badgeTone;

    return [
        'errors'                            => $errors,
        'data'                              => $d,
        'capacity_fit_state'                => $capacityState,
        'requires_adult_limit_confirmation' => $requiresAdultConfirm,
        'capacity_fit_badge_vi'             => $badgeVi,
        'capacity_fit_badge_tone'           => $badgeTone,
        'capacity_fit'                      => $capacityFit,
    ];
}

/** @return array{ok: bool, code?: string, error?: string} */
function brCreateRequest(PDO $db, int $userId, array $room, array $d, array $serviceIds = []): array
{
    // Chống spam: tối đa 5 yêu cầu trong 1 giờ cho mỗi tài khoản
    $rl = $db->prepare("SELECT COUNT(*) FROM YEU_CAU_DAT_PHONG WHERE Ma_Nguoi_Dung = :u AND Ngay_Tao >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $rl->execute([':u' => $userId]);
    if ((int)$rl->fetchColumn() >= 5) {
        return ['ok' => false, 'error' => 'Bạn đã gửi quá nhiều yêu cầu trong 1 giờ. Vui lòng thử lại sau.'];
    }
    $isConsult = empty($room['Ma_Loai_Phong']);
    if ($isConsult) {
        $dup = $db->prepare("
            SELECT Ma_Tra_Cuu FROM YEU_CAU_DAT_PHONG
            WHERE Ma_Nguoi_Dung = :u AND Ma_Khach_San = :h AND Ma_Loai_Phong IS NULL AND Ngay_Nhan = :ci AND Ngay_Tra = :co
              AND Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan') LIMIT 1
        ");
        $dup->execute([':u' => $userId, ':h' => (int)$room['Ma_Khach_San'], ':ci' => $d['checkin'], ':co' => $d['checkout']]);
    } else {
        $dup = $db->prepare("
            SELECT Ma_Tra_Cuu FROM YEU_CAU_DAT_PHONG
            WHERE Ma_Nguoi_Dung = :u AND Ma_Loai_Phong = :r AND Ngay_Nhan = :ci AND Ngay_Tra = :co
              AND Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan') LIMIT 1
        ");
        $dup->execute([':u' => $userId, ':r' => (int)$room['Ma_Loai_Phong'], ':ci' => $d['checkin'], ':co' => $d['checkout']]);
    }
    $existing = $dup->fetchColumn();
    if ($existing) {
        return ['ok' => false, 'error' => 'Bạn đã có yêu cầu đang xử lý cho lựa chọn và ngày này (mã ' . $existing . ').'];
    }
    $code = brGenerateCode($db);
    $serviceIds = array_values(array_unique(array_filter(array_map('intval',$serviceIds))));
    if ($serviceIds) {
        $marks=implode(',',array_fill(0,count($serviceIds),'?'));
        $chkSvc=$db->prepare("SELECT COUNT(DISTINCT ksd.Ma_Dich_Vu) FROM KHACHSAN_DICHVU ksd JOIN DICHVU dv ON dv.Ma_Dich_Vu=ksd.Ma_Dich_Vu WHERE ksd.Ma_Khach_San=? AND ksd.Ma_Dich_Vu IN ($marks) AND ksd.Trang_Thai='active' AND ksd.Trang_Thai_Xac_Minh='da_xac_minh' AND dv.Trang_Thai='active'");
        $chkSvc->execute(array_merge([(int)$room['Ma_Khach_San']],$serviceIds));
        if ((int)$chkSvc->fetchColumn() !== count($serviceIds)) return ['ok'=>false,'error'=>'Dịch vụ không thuộc khách sạn hoặc chưa được xác minh.'];
    }
    $capStateSave = trim((string)($d['capacity_fit_state'] ?? ''));
    $reqAdultConfSave = !empty($d['requires_adult_limit_confirmation']);
    if ($capStateSave === '' && !$isConsult && function_exists('boClassifyRoomCapacityFit')) {
        $fitSave          = boClassifyRoomCapacityFit($room, (int)$d['adults'], (int)$d['children'], max(1, (int)$d['rooms']));
        $capStateSave     = (string)$fitSave['state'];
        $reqAdultConfSave = !empty($fitSave['requires_adult_limit_confirmation']);
    } elseif ($capStateSave === '' && $isConsult) {
        $capStateSave     = BO_CAP_UNKNOWN_CAPACITY;
        $reqAdultConfSave = true;
    }
    $noteToSave = trim((string)($d['note'] ?? ''));
    if (in_array($capStateSave, [BO_CAP_CONDITIONAL_FIT, BO_CAP_UNKNOWN_CAPACITY], true) || $reqAdultConfSave) {
        $metaTag = '[CAP_STATE:' . ($capStateSave !== '' ? $capStateSave : BO_CAP_UNKNOWN_CAPACITY) . '|CONFIRM_ADULT_LIMIT:1]';
        if (strpos($noteToSave, '[CAP_STATE:') === false) {
            $noteToSave = trim(($noteToSave !== '' ? ($noteToSave . ' ') : '') . $metaTag);
        }
    }
    $ins = $db->prepare("
        INSERT INTO YEU_CAU_DAT_PHONG
            (Ma_Tra_Cuu, Ma_Nguoi_Dung, Ma_Khach_San, Ma_Loai_Phong, Loai_Yeu_Cau, Ngay_Nhan, Ngay_Tra, So_Nguoi_Lon, So_Tre_Em, So_Phong,
             Ho_Ten_Lien_He, Email_Lien_He, SDT_Lien_He, Ghi_Chu_Khach)
        VALUES (:code, :u, :h, :r, :lyc, :ci, :co, :ad, :ch, :ro, :n, :em, :ph, :nt)
    ");
    $startedTx = !$db->inTransaction();
    if ($startedTx) {
        $db->beginTransaction();
    }
    try { $ins->execute([
        ':code' => $code, ':u' => $userId, ':h' => (int)$room['Ma_Khach_San'],
        ':r' => $isConsult ? null : (int)$room['Ma_Loai_Phong'],
        ':lyc' => $isConsult ? 'tu_van_khach_san' : 'chon_phong',
        ':ci' => $d['checkin'], ':co' => $d['checkout'], ':ad' => $d['adults'], ':ch' => $d['children'], ':ro' => $d['rooms'],
        ':n' => $d['name'], ':em' => $d['email'], ':ph' => $d['phone'], ':nt' => ($noteToSave !== '' ? $noteToSave : null),
    ]);
    $reqId=(int)$db->lastInsertId();
    if ($serviceIds && !$isConsult) {
        $sv=$db->prepare("INSERT INTO YEU_CAU_DAT_PHONG_DICHVU (Ma_Yeu_Cau,Ma_Dich_Vu) SELECT :r,dv.Ma_Dich_Vu FROM DICHVU dv JOIN KHACHSAN_DICHVU ksd ON ksd.Ma_Dich_Vu=dv.Ma_Dich_Vu WHERE ksd.Ma_Khach_San=:h AND dv.Ma_Dich_Vu=:s AND ksd.Trang_Thai='active' AND ksd.Trang_Thai_Xac_Minh='da_xac_minh'");
        foreach (array_unique(array_map('intval',$serviceIds)) as $sid) { $sv->execute([':r'=>$reqId,':h'=>(int)$room['Ma_Khach_San'],':s'=>$sid]); }
    }
    if ($startedTx) {
        $db->commit();
    }
    return [
        'ok'                                => true,
        'code'                              => $code,
        'capacity_fit_state'                => $capStateSave,
        'requires_adult_limit_confirmation' => $reqAdultConfSave,
    ];
    } catch (Throwable $e) { if ($startedTx && $db->inTransaction()) $db->rollBack(); throw $e; }
}

/**
 * [BC179 AUD-BC179-06 / BS-01..08] Unified PHP Multi-Room Combo Fallback Solver (K_min..K_max with Theorem-1 supervision).
 * Used both as PHP fallback for booking consultation requests and by Admin Operator Combo Finder (fixing BS-08).
 *
 * @return array<string, mixed>
 */
function brSuggestMultiRoomCombosForHotel(
    PDO $db,
    int $hotelId,
    int $adults,
    int $children = 0,
    ?string $checkin = null,
    ?string $checkout = null,
    string $roomMode = 'auto',
    ?int $rooms = null,
    array $bedTypes = [],
    string $bedMode = 'preferred'
): array {
    if ($hotelId <= 0) {
        return ['ok' => false, 'plans' => [], 'best_plan' => null, 'tier' => 'D', 'capacity_fit_state' => BO_CAP_NOT_FIT];
    }
    if (!function_exists('evaluateHotelForDemand') && is_file(__DIR__ . '/search-demand-functions.php')) {
        require_once __DIR__ . '/search-demand-functions.php';
    }
    if (!function_exists('evaluateHotelForDemand')) {
        return ['ok' => false, 'plans' => [], 'best_plan' => null, 'tier' => 'D', 'capacity_fit_state' => BO_CAP_NOT_FIT];
    }

    $stH = $db->prepare("
        SELECT Ma_Khach_San, Ten_Khach_San, Trang_Thai, Ma_Doi_Tac
        FROM KHACHSAN
        WHERE Ma_Khach_San = :hid AND COALESCE(An_Danh_Muc_Chinh, 0) = 0
        LIMIT 1
    ");
    $stH->execute([':hid' => $hotelId]);
    $hotelRow = $stH->fetch(PDO::FETCH_ASSOC);
    if (!$hotelRow) {
        return ['ok' => false, 'plans' => [], 'best_plan' => null, 'tier' => 'D', 'capacity_fit_state' => BO_CAP_NOT_FIT];
    }

    $stR = $db->prepare("
        SELECT lp.*
        FROM LOAI_PHONG lp
        WHERE lp.Ma_Khach_San = :hid AND lp.Trang_Thai = 'active'
        ORDER BY lp.Ma_Loai_Phong ASC
    ");
    $stR->execute([':hid' => $hotelId]);
    $roomRows = $stR->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($roomRows) && function_exists('boFetchStructuredBedsForRoomTypes')) {
        $rIds = array_map(static fn($r) => (int)$r['Ma_Loai_Phong'], $roomRows);
        $bedsMap = boFetchStructuredBedsForRoomTypes($db, $rIds);
        foreach ($roomRows as &$rr) {
            $rid = (int)$rr['Ma_Loai_Phong'];
            $rr['_bed_config'] = $bedsMap[$rid] ?? null;
            if (function_exists('boBuildRoomBedTags')) {
                $rr['_bed_tags'] = boBuildRoomBedTags($rr, $rr['_bed_config']);
            }
            if (function_exists('boFormatRoomBedSummaryVi')) {
                $rr['_bed_summary_vi'] = boFormatRoomBedSummaryVi($rr, $rr['_bed_config'], false);
            }
        }
        unset($rr);
    }

    $ci = ($checkin !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkin)) ? $checkin : date('Y-m-d', strtotime('+1 day'));
    $co = ($checkout !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkout) && $checkout > $ci)
        ? $checkout
        : date('Y-m-d', strtotime($ci . ' +1 day'));
    $nights = max(1, (int)round((strtotime($co) - strtotime($ci)) / 86400));

    $demand = [
        'checkin'                => $ci,
        'checkout'               => $co,
        'nights'                 => $nights,
        'date_valid'             => true,
        'adults'                 => max(1, $adults),
        'children'               => max(0, $children),
        'room_mode'              => ($roomMode === 'manual' && $rooms !== null && $rooms >= 1) ? 'manual' : 'auto',
        'rooms'                  => ($roomMode === 'manual' && $rooms !== null && $rooms >= 1) ? $rooms : null,
        'bed_types'              => array_values(array_unique(array_filter(array_map('strval', $bedTypes)))),
        'bed_mode'               => in_array($bedMode, ['required', 'preferred'], true) ? $bedMode : 'preferred',
        'has_strict_room_demand' => false,
    ];

    $eval = evaluateHotelForDemand($db, $hotelRow, $roomRows, $demand);
    return array_merge(['ok' => !empty($eval['is_match'])], $eval);
}

/** Rút gọn lý do hiển thị cho khách hàng (không lộ công thức, trọng số, mã nội bộ #96, hoặc xác suất mua tại VN). */
function brFormatShortServiceReason(string $rawReason): string
{
    $cleanRaw = (string)preg_replace('/\([^)]*(?:tồn thô|#96|lift|support|confidence|portugal|xgb|score)[^)]*\)/iu', '', $rawReason);
    $cleanRaw = (string)preg_replace('/\b#96\b/u', '', $cleanRaw);
    $parts = array_filter(array_map('trim', preg_split('/\s*(?:;|·)\s*/u', rtrim($cleanRaw, '.')) ?: []));
    $clean = [];
    foreach ($parts as $p) {
        if (stripos($p, 'Giá cần khách sạn xác nhận') !== false) continue;
        if (preg_match('/(xác suất mua|tỷ lệ mua tại Việt Nam|Portugal|XGBoost|Hybrid Score|Lift=|Confidence=)/iu', $p)) continue;
        if ($p !== '' && !in_array($p, $clean, true)) {
            $clean[] = $p;
        }
    }
    if (!$clean) {
        return 'Dịch vụ đã xác minh tại khách sạn';
    }
    return implode(' · ', array_slice($clean, 0, 2));
}

/**
 * [BC180 WP7 AUD-180-07] Tính điểm phụ trợ tình huống bị chặn chặt `<= 0.15` (đồng bộ 100% với Python `_compute_bounded_situational_prior`).
 *
 * @return array{0: float, 1: ?string}
 */
function brComputeBoundedSituationalPrior(
    string $personaId,
    string $tenNorm,
    string $moTaNorm,
    string $loaiDv,
    bool $isBreakfast,
    bool $isParking,
    bool $isLateCheckout
): array {
    $txt        = $tenNorm . ' ' . $moTaNorm;
    $isLaundry  = (strpos($txt, 'giat') !== false) || (strpos($txt, 'laundry') !== false);
    $isAirport  = (strpos($txt, 'san bay') !== false) || (strpos($txt, 'airport') !== false) || (strpos($txt, 'dua don') !== false);
    $isMeeting  = (strpos($txt, 'hoi nghi') !== false) || (strpos($txt, 'phong hop') !== false) || (strpos($txt, 'hoi hop') !== false) || (strpos($txt, 'meeting') !== false);
    $isSpa      = (strpos($txt, 'spa') !== false) || (strpos($txt, 'massage') !== false) || (strpos($txt, 'tam bun') !== false) || (strpos($txt, 'onsen') !== false) || ($loaiDv === 'thu_gian');
    $isTour     = (strpos($txt, 'tour') !== false) || (strpos($txt, 'tham quan') !== false) || (strpos($txt, 'sinh thai') !== false) || (strpos($txt, 'di san') !== false);
    $isDining   = $isBreakfast || ($loaiDv === 'an_uong') || (strpos($txt, 'buffet') !== false) || (strpos($txt, 'am thuc') !== false) || (strpos($txt, 'nha hang') !== false);

    $boost = 0.0;
    $chip  = null;
    if ($personaId === 'P1_FAMILY_KIDS') {
        if ($isDining)       { $boost = 0.13; $chip = 'Tiện lợi cho gia đình có trẻ nhỏ'; }
        elseif ($isAirport)  { $boost = 0.11; $chip = 'Thuận tiện di chuyển cùng trẻ nhỏ'; }
        elseif ($isTour)     { $boost = 0.09; $chip = 'Trải nghiệm phù hợp cho cả gia đình'; }
    } elseif ($personaId === 'P2_LONG_STAY') {
        if ($isLaundry)      { $boost = 0.15; $chip = 'Thiết thực cho kỳ lưu trú nhiều đêm'; }
        elseif ($isDining)   { $boost = 0.10; $chip = 'Tiện lợi dùng bữa cho kỳ ở dài ngày'; }
        elseif ($isAirport)  { $boost = 0.08; $chip = 'Thuận tiện di chuyển nhiều hành lý'; }
        elseif ($isSpa)      { $boost = 0.07; $chip = 'Thư giãn phục hồi trong kỳ lưu trú dài'; }
    } elseif ($personaId === 'P3_WEEKDAY_SHORT') {
        if ($isAirport)      { $boost = 0.13; $chip = 'Tiết kiệm thời gian di chuyển sân bay'; }
        elseif ($isMeeting)  { $boost = 0.13; $chip = 'Hỗ trợ làm việc và tiếp khách tại chỗ'; }
        elseif ($isLaundry)  { $boost = 0.11; $chip = 'Tiện chuẩn bị trang phục gọn gàng trong ngày'; }
        elseif ($isParking)  { $boost = 0.10; $chip = 'Thuận tiện đỗ xe cho lịch trình ngắn ngày'; }
        elseif ($isLateCheckout) { $boost = 0.08; $chip = 'Linh hoạt giờ trả phòng buổi chiều'; }
    } elseif ($personaId === 'P4_GROUP_MULTIROOM') {
        if ($isAirport)      { $boost = 0.14; $chip = 'Thuận tiện đưa đón chung cho cả đoàn'; }
        elseif ($isTour)     { $boost = 0.12; $chip = 'Hoạt động tham quan phù hợp đi theo nhóm'; }
        elseif ($isDining)   { $boost = 0.11; $chip = 'Tiện dùng bữa tập trung cho đoàn nhiều phòng'; }
        elseif ($isParking)  { $boost = 0.09; $chip = 'Thuận tiện gửi xe cho đoàn khách'; }
    } else {
        // P5_LEISURE_COUPLE
        if ($isSpa)          { $boost = 0.14; $chip = 'Trải nghiệm thư giãn nổi bật tại điểm đến'; }
        elseif ($isDining)   { $boost = 0.11; $chip = 'Trải nghiệm ẩm thực thuận tiện tại chỗ nghỉ'; }
        elseif ($isTour)     { $boost = 0.09; $chip = 'Gợi ý khám phá trải nghiệm bản địa'; }
        elseif ($isLateCheckout) { $boost = 0.08; $chip = 'Thong thả nghỉ ngơi thêm trước giờ khởi hành'; }
    }

    return [min(0.15, max(0.0, round($boost, 4))), $chip];
}

/**
 * [BC180 WP7 AUD-180-07] Rule-Based fallback bằng PHP đồng bộ 100% hợp đồng Python `goi_y_dich_vu.py`:
 * - Chuẩn hóa persona `P1..P7` & solo short-stay (`1A, 1–2N -> cong_tac`)
 * - Chuẩn hóa token `service_needs` có gạch dưới (`hoi_hop`, `dua_don`, `tour_sinh_thai`, `giat_ui`, `mien_phi`)
 * - Bữa sáng / chỗ đậu xe parity + bounded situational prior `<= 0.15`
 * - `service_budget === 0`: miễn phí `0 đ` (`price_score=1.0`) luôn xếp trên chưa có giá `NULL` (`0.25`) và có phí (`0.0`)
 * - Tie-breaker xác định: `(-score, price_is_null ASC, price_vnd ASC, service_id ASC)` & `default_selected = false`
 */
function brRuleBasedServiceFallback(
    array $verifiedRows,
    int $adults,
    int $children,
    int $nights,
    string $tripType,
    array $needs,
    ?float $serviceBudget = null,
    int $rooms = 1,
    ?string $checkinDate = null
): array {
    $totalGuests = max(1, $adults + max(0, $children));
    $norm = static function (string $s): string {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $map = ['à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
                'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
                'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
                'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d'];
        return strtr($s, $map);
    };
    $normSpace = static function (string $s) use ($norm): string {
        $t = preg_replace('/[_\-]+/', ' ', $norm($s));
        return trim((string)preg_replace('/\s+/', ' ', (string)$t));
    };

    $inferredMeta = function_exists('boInferSituationalTripPersona')
        ? boInferSituationalTripPersona($adults, $children, $nights, $rooms, $checkinDate, $tripType)
        : ['persona_id' => 'P5_LEISURE_COUPLE', 'trip_type' => $norm($tripType), 'service_persona' => $norm($tripType), 'label_vi' => '', 'inferred' => false];
    $effectiveTrip = $norm((string)($inferredMeta['trip_type'] ?? $tripType));
    $personaId     = (string)($inferredMeta['persona_id'] ?? 'P5_LEISURE_COUPLE');

    $needTokens = [];
    foreach ($needs as $nRaw) {
        $tok = $normSpace((string)$nRaw);
        if ($tok !== '') {
            $needTokens[] = $tok;
        }
    }
    $needTokens = array_values(array_unique($needTokens));

    // Synonym expansions cho token nhu cầu chuẩn (hoi_hop, dua_don, tour_sinh_thai, giat_ui, mien_phi, ...)
    $needSynonyms = [
        'hoi hop'         => ['hoi hop', 'hoi nghi', 'phong hop', 'meeting', 'mice'],
        'hoi nghi'        => ['hoi nghi', 'hoi hop', 'phong hop', 'meeting', 'mice'],
        'dua don'         => ['dua don', 'san bay', 'airport', 'shuttle', 'xe dua don'],
        'dua don san bay' => ['dua don', 'san bay', 'airport', 'shuttle'],
        'tour sinh thai'  => ['tour sinh thai', 'sinh thai', 'tour', 'tham quan'],
        'giat ui'         => ['giat ui', 'giat la', 'giat', 'laundry'],
        'an uong'         => ['an uong', 'nha hang', 'buffet', 'am thuc', 'bua sang'],
        'bua sang'        => ['bua sang', 'an sang', 'buffet', 'breakfast'],
        'spa'             => ['spa', 'massage', 'tam bun', 'onsen', 'tri lieu'],
    ];

    // Thu thập giá trả phí hợp lệ để tính relative price_score khi service_budget === null (đồng bộ Python)
    $paidPrices = [];
    foreach ($verifiedRows as $rTmp) {
        if (!empty($rTmp['Bao_Gom_Trong_Gia_Phong']) || (!empty($rTmp['LP_Bao_Gom_Trong_Gia_Phong']) && empty($rTmp['_partial_cart_inclusion']))) {
            continue;
        }
        $rpTmp = array_key_exists('LP_Gia_Dich_Vu', $rTmp) && $rTmp['LP_Gia_Dich_Vu'] !== null
            ? $rTmp['LP_Gia_Dich_Vu']
            : $rTmp['Gia_Dich_Vu'];
        if ($rpTmp !== null && (float)$rpTmp > 0.0) {
            $paidPrices[] = (float)$rpTmp;
        }
    }
    $minP = !empty($paidPrices) ? min($paidPrices) : 0.0;
    $maxP = !empty($paidPrices) ? max($paidPrices) : 0.0;

    $out = [];
    foreach ($verifiedRows as $row) {
        // [BC172 AI-P1-04 / BC180 WP7] Chỉ loại nếu toàn bộ giỏ đã bao gồm trong giá phòng (giữ lại partial_cart_inclusion!)
        if (!empty($row['Bao_Gom_Trong_Gia_Phong']) || (!empty($row['LP_Bao_Gom_Trong_Gia_Phong']) && empty($row['_partial_cart_inclusion']))) {
            continue;
        }
        $minG = max(1, (int)($row['Ap_Dung_Tu_So_Nguoi'] ?? 1));
        if ($totalGuests < $minG) {
            continue;
        }

        $sid       = (int)$row['Ma_Dich_Vu'];
        $nameNorm  = $normSpace((string)$row['Ten_Dich_Vu']);
        $descNorm  = $normSpace((string)($row['Mo_Ta'] ?? ''));
        $cat       = $norm((string)($row['Loai_Dich_Vu'] ?? 'khac'));
        $catSpace  = $normSpace($cat);
        $unit      = trim((string)($row['Don_Vi_Tinh'] ?? ''));
        $unitNorm  = $normSpace($unit);

        $rawPrice = array_key_exists('LP_Gia_Dich_Vu', $row) && $row['LP_Gia_Dich_Vu'] !== null
            ? $row['LP_Gia_Dich_Vu']
            : $row['Gia_Dich_Vu'];
        $price  = $rawPrice !== null ? (float)$rawPrice : null;
        $isFree = !empty($row['LP_Mien_Phi']) || !empty($row['Mien_Phi']) || ($price !== null && $price == 0.0);
        if ($isFree && $price === null) {
            $price = 0.0;
        }
        $hasVerifiedPrice = ($price !== null);

        $isBreakfast = (strpos($nameNorm, 'bua sang') !== false) || (strpos($nameNorm, 'an sang') !== false) || (strpos($nameNorm, 'breakfast') !== false);
        $isParking   = (strpos($nameNorm, 'dau xe') !== false) || (strpos($nameNorm, 'do xe') !== false) || (strpos($nameNorm, 'gui xe') !== false) || (strpos($nameNorm, 'parking') !== false);
        $isLateCo    = (function_exists('boIsLateCheckoutService') && boIsLateCheckoutService($sid, (string)$row['Ten_Dich_Vu']))
            || ($sid === 96)
            || (strpos($nameNorm, 'tra phong muon') !== false);

        // 1. Need Score (0.40)
        $needScore = 0.45;
        $reasons   = [];
        $hits      = [];
        if ($needTokens) {
            foreach ($needTokens as $t) {
                if ($t === 'mien phi' || $t === 'free') {
                    if ($isFree) {
                        $hits[] = $t;
                    }
                    continue;
                }
                $cands = $needSynonyms[$t] ?? [$t];
                $matchedTok = false;
                foreach ($cands as $cSub) {
                    if (strpos($nameNorm, $cSub) !== false || strpos($descNorm, $cSub) !== false || $cSub === $catSpace) {
                        $matchedTok = true;
                        break;
                    }
                }
                if ($matchedTok) {
                    $hits[] = $t;
                }
            }
            if ($hits) {
                $needScore = 0.95;
                $reasons[] = 'Khớp nhu cầu (' . implode(', ', $hits) . ')';
            } else {
                $needScore = 0.30;
            }
        }
        if ($isBreakfast) {
            $needScore = min(1.0, $needScore + 0.30);
            $reasons[] = 'Ưu tiên gợi ý bữa sáng tiện lợi cho lưu trú';
        }
        if ($isParking) {
            $needScore = min(1.0, $needScore + 0.25);
            $reasons[] = 'Ưu tiên gợi ý chỗ đậu xe an toàn';
        }

        if ($effectiveTrip === 'cong_tac') {
            if ($cat === 'di_chuyen')     { $needScore = min(1.0, $needScore + 0.30); $reasons[] = 'Thuận tiện cho lịch trình công tác'; }
            elseif ($cat === 'tien_ich')  { $needScore = min(1.0, $needScore + 0.22); $reasons[] = 'Hữu ích cho chuyến đi công tác'; }
            elseif ($cat === 'an_uong')   { $needScore = min(1.0, $needScore + 0.12); $reasons[] = 'Tiết kiệm thời gian khi công tác'; }
        } elseif ($effectiveTrip === 'nghi_duong') {
            if ($cat === 'thu_gian')      { $needScore = min(1.0, $needScore + 0.32); $reasons[] = 'Phù hợp kỳ nghỉ thư giãn'; }
            elseif ($cat === 'an_uong')   { $needScore = min(1.0, $needScore + 0.16); $reasons[] = 'Phù hợp trải nghiệm nghỉ dưỡng'; }
        } elseif ($effectiveTrip === 'gia_dinh') {
            if ($cat === 'an_uong')       { $needScore = min(1.0, $needScore + ($children > 0 ? 0.18 : 0.14)); $reasons[] = $children > 0 ? 'Thuận tiện cho gia đình có trẻ nhỏ' : 'Phù hợp chuyến đi gia đình'; }
            elseif ($cat === 'di_chuyen') { $needScore = min(1.0, $needScore + 0.12); $reasons[] = $children > 0 ? 'Giảm di chuyển cho gia đình có trẻ nhỏ' : 'Thuận tiện di chuyển cho gia đình'; }
        } elseif ($effectiveTrip === 'cap_doi') {
            if ($cat === 'thu_gian')      { $needScore = min(1.0, $needScore + 0.26); $reasons[] = 'Phù hợp kỳ nghỉ cặp đôi'; }
            elseif ($cat === 'an_uong')   { $needScore = min(1.0, $needScore + 0.18); $reasons[] = 'Phù hợp kỳ nghỉ cặp đôi'; }
            elseif ($cat === 'tien_ich')  { $needScore = min(1.0, $needScore + 0.10); $reasons[] = 'Thêm tiện nghi cho cặp đôi'; }
        } elseif (in_array($effectiveTrip, ['nhom_ban', 'doan_nhom'], true)) {
            if ($cat === 'di_chuyen')     { $needScore = min(1.0, $needScore + 0.20); $reasons[] = 'Thuận tiện đưa đón cho đoàn nhiều phòng'; }
            elseif ($cat === 'an_uong')   { $needScore = min(1.0, $needScore + 0.18); $reasons[] = 'Tiện lợi ăn uống cùng nhóm đông'; }
            elseif ($cat === 'thu_gian')  { $needScore = min(1.0, $needScore + 0.14); $reasons[] = 'Phù hợp trải nghiệm theo nhóm'; }
        } elseif ($effectiveTrip === 'luu_tru_dai_ngay') {
            if ($cat === 'tien_ich')      { $needScore = min(1.0, $needScore + 0.22); $reasons[] = 'Rất hữu ích cho kỳ nghỉ từ ' . $nights . ' đêm'; }
            elseif ($cat === 'an_uong')   { $needScore = min(1.0, $needScore + 0.14); $reasons[] = 'Tiện lợi cho lưu trú dài ngày'; }
            elseif ($cat === 'thu_gian')  { $needScore = min(1.0, $needScore + 0.12); $reasons[] = 'Giúp thư giãn trong kỳ nghỉ dài ngày'; }
        } elseif ($effectiveTrip === 'tiet_kiem') {
            if ($isFree) {
                $needScore = min(1.0, $needScore + 0.25);
                $reasons[] = 'Dịch vụ miễn phí tiết kiệm chi phí';
            } elseif ($cat === 'di_chuyen') {
                $needScore = min(1.0, $needScore + 0.16);
            } elseif ($cat === 'tien_ich') {
                $needScore = min(1.0, $needScore + 0.14);
            }
        }

        if ($nights >= 3 && $cat === 'tien_ich') {
            $needScore = min(1.0, $needScore + 0.20);
            $reasons[] = 'Hữu ích cho kỳ nghỉ từ 3 đêm';
        } elseif ($nights >= 3 && $cat === 'thu_gian') {
            $needScore = min(1.0, $needScore + 0.10);
            $reasons[] = 'Hữu ích cho kỳ nghỉ từ 3 đêm';
        } elseif ($nights === 1 && $cat === 'di_chuyen') {
            $needScore = min(1.0, $needScore + 0.12);
        }

        // 2. Price Score (0.30) — đồng bộ chuẩn NHS06 (service_budget === 0: miễn phí 1.0 > NULL 0.25 > có phí 0.0)
        $priceScore    = null;
        $overSvcBudget = false;
        if ($isFree || ($hasVerifiedPrice && $price == 0.0)) {
            $priceScore = 1.0;
            $reasons[]  = 'Dịch vụ miễn phí tại khách sạn';
        } elseif ($serviceBudget !== null && $serviceBudget == 0.0) {
            if (!$hasVerifiedPrice) {
                $priceScore = 0.25;
                $reasons[]  = 'Chưa niêm yết giá cố định (ưu tiên dịch vụ miễn phí)';
            } else {
                $priceScore    = 0.0;
                $overSvcBudget = true;
                $reasons[]     = 'Vượt ngân sách dịch vụ (0 đ)';
            }
        } elseif (!$hasVerifiedPrice) {
            $priceScore = null;
        } elseif ($serviceBudget !== null && $serviceBudget > 0.0) {
            if ($price <= $serviceBudget) {
                $priceScore = 1.0;
                $reasons[]  = 'Phù hợp ngân sách dịch vụ (' . number_format($serviceBudget, 0, ',', '.') . ' đ)';
            } else {
                $overRatio     = ($price - $serviceBudget) / max($serviceBudget, 1.0);
                $priceScore    = max(0.0, 1.0 - 1.25 * $overRatio);
                $overSvcBudget = true;
                $reasons[]     = 'Vượt ngân sách dịch vụ (' . number_format($serviceBudget, 0, ',', '.') . ' đ)';
            }
        } else {
            // service_budget === null: tính relative price_score đồng bộ Python
            $priceScore = ($maxP > $minP)
                ? (1.0 - 0.5 * (($price - $minP) / ($maxP - $minP)))
                : 0.90;
        }

        // 3. Context Score (0.15)
        $ctxScore = 0.65;
        if (strpos($unitNorm, 'ngay') !== false && $nights >= 1) {
            $ctxScore = 0.90;
        }
        if ($isBreakfast || $isParking) {
            $ctxScore = 1.0;
        }
        if ($nights >= 3 && in_array($cat, ['tien_ich', 'thu_gian'], true)) {
            $ctxScore = min(1.0, $ctxScore + 0.25);
        }
        if ($nights === 1 && $cat === 'di_chuyen') {
            $ctxScore = min(1.0, $ctxScore + 0.25);
        }
        if ($children > 0 && in_array($cat, ['an_uong', 'di_chuyen'], true)) {
            $ctxScore = min(1.0, $ctxScore + 0.15);
        }

        if ($priceScore === null) {
            $baseRuleScore = 0.55 * $needScore + 0.15 * 1.0 + 0.30 * $ctxScore;
        } else {
            $baseRuleScore = 0.40 * $needScore + 0.30 * $priceScore + 0.15 * 1.0 + 0.15 * $ctxScore;
        }

        [$priorTiebreaker, $situChip] = brComputeBoundedSituationalPrior(
            $personaId,
            $nameNorm,
            $descNorm,
            $cat,
            $isBreakfast,
            $isParking,
            $isLateCo
        );
        if ($situChip !== null && !in_array($situChip, $reasons, true)) {
            $reasons[] = $situChip;
        }
        if (!empty($row['_partial_cart_inclusion'])) {
            $payR = max(1, (int)($row['_payable_rooms_count'] ?? 1));
            $reasons[] = 'Chỉ tính phí cho ' . $payR . ' phòng chưa bao gồm trong tổ hợp';
        }

        // AUD-180-07: Prior tiebreaker bị chặn tuyệt đối <= 0.15
        $score = round(min(1.0, max(0.0, 0.85 * $baseRuleScore + $priorTiebreaker)), 4);

        $out[] = [
            'service_id'            => $sid,
            'service_name'          => (string)$row['Ten_Dich_Vu'],
            'service_category'      => (string)($row['Loai_Dich_Vu'] ?? 'khac'),
            'description'           => (string)($row['Mo_Ta'] ?? ''),
            'unit'                  => $unit,
            'price_vnd'             => $price,
            'is_free'               => $isFree,
            'included_in_room_rate' => false,
            'partial_cart_inclusion'=> !empty($row['_partial_cart_inclusion']),
            'included_rooms_count'  => (int)($row['_included_rooms_count'] ?? 0),
            'payable_rooms_count'   => (int)($row['_payable_rooms_count'] ?? $rooms),
            'default_selected'      => false,
            'over_service_budget'   => $overSvcBudget,
            'prior_contribution'    => $priorTiebreaker,
            'price_label'           => $price === null ? 'Giá cần khách sạn xác nhận' : ($isFree ? 'Miễn phí' : number_format($price, 0, ',', '.') . ' đ' . ($unit !== '' ? '/' . $unit : '')),
            'score'                 => $score,
            'reason'                => $reasons ? implode(' · ', array_slice(array_unique($reasons), 0, 2)) : 'Dịch vụ đã xác minh tại khách sạn',
        ];
    }

    // Unified tie-breaker: (-score, price_is_null ASC, price_vnd ASC, service_id ASC)
    usort($out, static function (array $a, array $b): int {
        $cmpScore = ($b['score'] <=> $a['score']);
        if ($cmpScore !== 0) {
            return $cmpScore;
        }
        $aNull = ($a['price_vnd'] === null) ? 1 : 0;
        $bNull = ($b['price_vnd'] === null) ? 1 : 0;
        if ($aNull !== $bNull) {
            return $aNull <=> $bNull;
        }
        $aPrice = $a['price_vnd'] !== null ? (float)$a['price_vnd'] : INF;
        $bPrice = $b['price_vnd'] !== null ? (float)$b['price_vnd'] : INF;
        if ($aPrice !== $bPrice) {
            return $aPrice <=> $bPrice;
        }
        return $a['service_id'] <=> $b['service_id'];
    });
    return $out;
}

/**
 * [BC179 AUD-BC179-08 / DEF-178A-07] Gọi Flask ServiceRecommender (có fallback Rule-Based PHP nếu Flask offline).
 * - Hỗ trợ 1 hoặc NHIỀU room_type_ids (giỏ đa phòng) để chống tính phí trùng trên toàn bộ giỏ phòng!
 * - Tự động suy luận ngữ cảnh tình huống (gia_dinh / luu_tru_dai_ngay / doan_nhom / cong_tac) khi trip_type rỗng.
 * - Tuyệt đối giữ default_selected = false trên mọi dịch vụ trả phí và chặn dịch vụ #96 hết quỹ quay vòng.
 *
 * @param int|null    $roomId       Phòng chính (tương thích ngược)
 * @param int[]       $roomTypeIds  Danh sách toàn bộ Ma_Loai_Phong trong giỏ đa phòng (tùy chọn)
 * @param string|null $checkinDate  Ngày nhận phòng YYYY-MM-DD (phục vụ suy luận công tác trong tuần)
 */
function brRecommendServicesForCheckout(
    PDO $db,
    int $hotelId,
    ?int $roomId,
    int $adults,
    int $children,
    int $nights,
    string $tripType = '',
    array $serviceNeeds = [],
    int $topK = 2,
    ?float $serviceBudget = null,
    ?string $checkoutDate = null,
    int $rooms = 1,
    array $roomTypeIds = [],
    ?string $checkinDate = null,
    array $roomTypeQuantities = []
): array {
    // Hợp nhất danh sách room_type_ids từ $roomId, $roomTypeIds và $roomTypeQuantities
    $allRoomIds = [];
    if ($roomId !== null && $roomId > 0) {
        $allRoomIds[] = $roomId;
    }
    foreach ($roomTypeIds as $ridItem) {
        if ((int)$ridItem > 0) {
            $allRoomIds[] = (int)$ridItem;
        }
    }
    foreach ($roomTypeQuantities as $qRid => $qVal) {
        if ((int)$qRid > 0 && (int)$qVal > 0) {
            $allRoomIds[] = (int)$qRid;
        }
    }
    $allRoomIds = array_values(array_unique($allRoomIds));
    $primaryRoomId = !empty($allRoomIds) ? $allRoomIds[0] : null;

    // Xây dựng bản đồ số lượng chính xác theo từng loại phòng (cart_qty_by_lp)
    $cartQtyByLp = [];
    foreach ($allRoomIds as $ridKey) {
        if (isset($roomTypeQuantities[$ridKey]) && (int)$roomTypeQuantities[$ridKey] > 0) {
            $cartQtyByLp[$ridKey] = (int)$roomTypeQuantities[$ridKey];
        } else {
            $cartQtyByLp[$ridKey] = (count($allRoomIds) === 1 && $rooms > 1) ? $rooms : 1;
        }
    }
    $totalCartRooms = !empty($cartQtyByLp) ? array_sum($cartQtyByLp) : max(1, $rooms);

    // Suy luận ngữ cảnh tình huống khi khách không chọn trip_type thủ công
    $inferredContext = function_exists('boInferSituationalTripPersona')
        ? boInferSituationalTripPersona($adults, $children, $nights, $rooms, $checkinDate, $tripType)
        : [
            'trip_type'       => trim($tripType),
            'service_persona' => trim($tripType),
            'label_vi'        => trim($tripType) !== '' ? trim($tripType) : 'Kỳ nghỉ tiêu chuẩn',
            'inferred'        => trim($tripType) === '',
        ];

    $sql = "
        SELECT dv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Mo_Ta, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh,
               dv.Ma_Tien_Nghi_Lien_Ket,
               ksd.Gia_Dich_Vu, ksd.Mien_Phi, ksd.Bao_Gom_Trong_Gia_Phong,
               ksd.Ap_Dung_Tu_So_Nguoi, ksd.Nguon_Xac_Minh_URL
        FROM KHACHSAN_DICHVU ksd
        JOIN DICHVU dv ON dv.Ma_Dich_Vu = ksd.Ma_Dich_Vu
        WHERE ksd.Ma_Khach_San = :h AND ksd.Trang_Thai = 'active'
          AND ksd.Trang_Thai_Xac_Minh = 'da_xac_minh' AND dv.Trang_Thai = 'active'
        ORDER BY dv.Ma_Dich_Vu ASC
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute([':h' => $hotelId]);
    $verifiedRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$verifiedRows) {
        return [
            'source'           => 'none',
            'algorithm'        => 'none',
            'recommended'      => [],
            'others'           => [],
            'other'            => [],
            'included'         => [],
            'all_ranked'       => [],
            'inferred_context' => $inferredContext,
            'default_selected' => false,
        ];
    }

    // Nạp override LOAI_PHONG_DICHVU cho TẤT CẢ các loại phòng trong giỏ (chống bán trùng đa phòng!)
    $lpdByService = [];
    if (!empty($allRoomIds)) {
        try {
            $phRooms = implode(',', array_fill(0, count($allRoomIds), '?'));
            $stLpd = $db->prepare("
                SELECT Ma_Loai_Phong, Ma_Dich_Vu, Gia_Dich_Vu, Mien_Phi, Bao_Gom_Trong_Gia_Phong, Trang_Thai
                FROM LOAI_PHONG_DICHVU
                WHERE Ma_Loai_Phong IN ({$phRooms})
            ");
            $stLpd->execute($allRoomIds);
            foreach ($stLpd->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $lpdByService[(int)$lr['Ma_Dich_Vu']][(int)$lr['Ma_Loai_Phong']] = $lr;
            }
        } catch (Throwable $e) {
            $lpdByService = [];
        }
    }

    // Kiểm tra tiện nghi đã có miễn phí tại khách sạn / TẤT CẢ loại phòng trong giỏ
    $hotelAmenities = [];
    $roomAmenitiesByRid = [];
    try {
        $stAm = $db->prepare("SELECT Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :h");
        $stAm->execute([':h' => $hotelId]);
        foreach ($stAm->fetchAll(PDO::FETCH_COLUMN) as $amId) {
            $hotelAmenities[(int)$amId] = true;
        }
        if (!empty($allRoomIds)) {
            $phAmR = implode(',', array_fill(0, count($allRoomIds), '?'));
            $stAmR = $db->prepare("SELECT Ma_Loai_Phong, Ma_Tien_Nghi FROM LOAI_PHONG_TIENNGHI WHERE Ma_Loai_Phong IN ({$phAmR})");
            $stAmR->execute($allRoomIds);
            foreach ($stAmR->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $roomAmenitiesByRid[(int)$ar['Ma_Loai_Phong']][(int)$ar['Ma_Tien_Nghi']] = true;
            }
        }
    } catch (Throwable $e) {
        // Không làm gián đoạn nếu truy vấn phụ lỗi
    }

    // Kiểm tra suất quay vòng dịch vụ Trả phòng muộn (#96) theo đúng số lượng phòng từng hạng trong giỏ (`cart_qty_by_lp`)
    $lateCheckoutBlocked = false;
    if ($checkoutDate !== null && trim($checkoutDate) !== '' && !empty($allRoomIds)) {
        if (!function_exists('checkLateCheckoutTurnoverAvailability') && is_file(__DIR__ . '/service-functions.php')) {
            require_once __DIR__ . '/service-functions.php';
        }
        if (function_exists('checkLateCheckoutTurnoverAvailability')) {
            foreach ($allRoomIds as $chkRid) {
                try {
                    $reqQtyForLp = max(1, (int)($cartQtyByLp[$chkRid] ?? 1));
                    $lcRes = checkLateCheckoutTurnoverAvailability($db, $chkRid, trim($checkoutDate), $reqQtyForLp);
                    if (is_array($lcRes) && array_key_exists('available', $lcRes) && empty($lcRes['available'])) {
                        $lateCheckoutBlocked = true;
                        break;
                    }
                } catch (Throwable $e) {
                }
            }
        }
    }

    $selectableRows = [];
    $selectableById = [];
    $includedOut    = [];
    foreach ($verifiedRows as $vr) {
        $sid = (int)$vr['Ma_Dich_Vu'];
        $lpMap = $lpdByService[$sid] ?? [];

        // Nếu mọi phòng trong giỏ đều vô hiệu hóa dịch vụ này -> bỏ qua
        if (!empty($allRoomIds) && count($lpMap) === count($allRoomIds)) {
            $allInactive = true;
            foreach ($lpMap as $lrItem) {
                if (($lrItem['Trang_Thai'] ?? 'active') === 'active') {
                    $allInactive = false;
                    break;
                }
            }
            if ($allInactive) {
                continue;
            }
        }

        // Chặn gợi ý dịch vụ Trả phòng muộn (#96) nếu đã hết quỹ quay vòng ngày trả phòng
        $isLateCheckoutSvc = (function_exists('boIsLateCheckoutService') && boIsLateCheckoutService($sid, (string)$vr['Ten_Dich_Vu']))
            || ($sid === 96)
            || (mb_stripos((string)$vr['Ten_Dich_Vu'], 'trả phòng muộn', 0, 'UTF-8') !== false);
        if ($lateCheckoutBlocked && $isLateCheckoutSvc) {
            continue;
        }

        // [BC180 WP7] Đồng bộ quy tắc bao gồm đa phòng với Python:
        // - Toàn bộ phòng trong giỏ đều bao gồm (all_cart_included) hoặc tiện nghi khách sạn / INTERSECTION mọi phòng -> tách sang includedOut
        // - Một phần phòng trong giỏ bao gồm (partial_cart_inclusion) -> giữ lại để bán cho số phòng còn lại (kèm chú thích minh bạch)
        $includedRoomsCnt = 0;
        $lpPrice = null;
        $lpFree  = false;
        foreach ($allRoomIds as $ridCheck) {
            if (isset($lpMap[$ridCheck]) && (($lpMap[$ridCheck]['Trang_Thai'] ?? 'active') === 'active')) {
                if (!empty($lpMap[$ridCheck]['Bao_Gom_Trong_Gia_Phong'])) {
                    $includedRoomsCnt += max(1, (int)($cartQtyByLp[$ridCheck] ?? 1));
                }
                if ($lpPrice === null && $lpMap[$ridCheck]['Gia_Dich_Vu'] !== null) {
                    $lpPrice = $lpMap[$ridCheck]['Gia_Dich_Vu'];
                }
                if (!empty($lpMap[$ridCheck]['Mien_Phi'])) {
                    $lpFree = true;
                }
            }
        }
        $allCartRoomsIncluded = (!empty($allRoomIds) && $includedRoomsCnt >= $totalCartRooms);
        $partialCartInclusion = (!empty($allRoomIds) && $includedRoomsCnt > 0 && $includedRoomsCnt < $totalCartRooms);

        $vr['LP_Gia_Dich_Vu']             = $lpPrice;
        $vr['LP_Mien_Phi']                = $lpFree ? 1 : 0;
        $vr['LP_Bao_Gom_Trong_Gia_Phong'] = $allCartRoomsIncluded ? 1 : 0;
        $vr['_partial_cart_inclusion']    = $partialCartInclusion;
        $vr['_included_rooms_count']      = $includedRoomsCnt;
        $vr['_payable_rooms_count']       = max(0, $totalCartRooms - $includedRoomsCnt);

        $linkedAm = !empty($vr['Ma_Tien_Nghi_Lien_Ket']) ? (int)$vr['Ma_Tien_Nghi_Lien_Ket'] : 0;
        $linkedInAllSelectedRooms = false;
        if ($linkedAm > 0 && !empty($allRoomIds)) {
            $linkedInAllSelectedRooms = true;
            foreach ($allRoomIds as $ridCheck) {
                if (!isset($roomAmenitiesByRid[$ridCheck][$linkedAm])) {
                    $linkedInAllSelectedRooms = false;
                    break;
                }
            }
        }

        $isIncluded = !empty($vr['Bao_Gom_Trong_Gia_Phong'])
            || $allCartRoomsIncluded
            || ($linkedAm > 0 && (isset($hotelAmenities[$linkedAm]) || $linkedInAllSelectedRooms));

        if ($isIncluded) {
            $includedOut[] = [
                'service_id'            => $sid,
                'service_name'          => (string)$vr['Ten_Dich_Vu'],
                'service_category'      => (string)($vr['Loai_Dich_Vu'] ?? 'khac'),
                'description'           => (string)($vr['Mo_Ta'] ?? ''),
                'unit'                  => trim((string)($vr['Don_Vi_Tinh'] ?? '')),
                'price_vnd'             => 0.0,
                'is_free'               => true,
                'included_in_room_rate' => true,
                'default_selected'      => false,
                'price_label'           => 'Đã bao gồm trong giá phòng (0 đ)',
                'reason'                => 'Đã bao gồm miễn phí trong giá phòng / tiện nghi khách sạn — không tính phí trùng.',
            ];
            continue;
        }
        $selectableRows[]     = $vr;
        $selectableById[$sid] = $vr;
    }

    if (!$selectableRows) {
        return [
            'source'           => 'catalog_included_only',
            'algorithm'        => 'rule_based_service_scoring',
            'recommended'      => [],
            'others'           => [],
            'other'            => [],
            'included'         => $includedOut,
            'all_ranked'       => [],
            'inferred_context' => $inferredContext,
            'default_selected' => false,
        ];
    }

    $ranked  = [];
    $source  = 'flask_service_recommender';
    $algo    = 'rule_based_service_scoring';
    $flaskOk = false;

    $reqPayload = [
        'hotel_id'             => $hotelId,
        'room_type_id'         => $primaryRoomId,
        'room_type_ids'        => $allRoomIds,
        'room_type_quantities' => $cartQtyByLp,
        'adults'               => max(1, $adults),
        'children'             => max(0, $children),
        'nights'               => max(1, $nights),
        'rooms'                => max(1, $totalCartRooms),
        'trip_type'            => trim($tripType) !== '' ? trim($tripType) : (string)$inferredContext['trip_type'],
        'service_needs'        => array_values($serviceNeeds),
        'top_k'                => max(1, min(20, count($verifiedRows))),
    ];
    if ($checkinDate !== null && trim($checkinDate) !== '') {
        $reqPayload['checkin'] = trim($checkinDate);
    }
    if ($serviceBudget !== null && $serviceBudget >= 0.0) {
        $reqPayload['service_budget'] = $serviceBudget;
    }
    if ($checkoutDate !== null && trim($checkoutDate) !== '') {
        $reqPayload['checkout_date'] = trim($checkoutDate);
        $reqPayload['checkout']      = trim($checkoutDate);
    }
    $payload = json_encode($reqPayload, JSON_UNESCAPED_UNICODE);

    $flaskBaseUrl = function_exists('boGetAiApiBaseUrl')
        ? boGetAiApiBaseUrl()
        : (defined('FLASK_RECOMMENDATION_API_URL')
            ? rtrim((string)FLASK_RECOMMENDATION_API_URL, '/')
            : 'http://127.0.0.1:5000');
    $flaskTimeout = defined('FLASK_API_TIMEOUT_SECONDS')
        ? min(3.0, max(1.0, (float)FLASK_API_TIMEOUT_SECONDS))
        : 2.0;

    if (!function_exists('boBuildAiInternalHeaderString') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
        require_once __DIR__ . '/ai-recommendation-functions.php';
    }
    $svcHeaderStr = function_exists('boBuildAiInternalHeaderString')
        ? boBuildAiInternalHeaderString(['Content-Type: application/json', 'Accept: application/json'])
        : "Content-Type: application/json\r\nAccept: application/json\r\n";

    // [Perf] Cache phản hồi gợi ý dịch vụ AI trong 300s (tự xóa khi boInvalidateAiCache() chạy)
    $svcCacheKey = $flaskBaseUrl . '/api/service-recommendations|' . (string)$payload;
    $decoded = null;
    if (function_exists('boPerfCacheGet')) {
        $cachedSvc = boPerfCacheGet('svc', $svcCacheKey, 300);
        if (is_array($cachedSvc) && !empty($cachedSvc['success'])) {
            $decoded = $cachedSvc;
        }
    }
    if ($decoded === null) {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => $svcHeaderStr,
                'content'       => $payload,
                'timeout'       => $flaskTimeout,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($flaskBaseUrl . '/api/service-recommendations', false, $ctx);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && !empty($decoded['success']) && function_exists('boPerfCacheSet')) {
            boPerfCacheSet('svc', $svcCacheKey, $decoded);
        }
    }

    if (is_array($decoded) && !empty($decoded['success'])) {
        $flaskOk = true;
        $algo = (string)($decoded['algorithm'] ?? 'rule_based_service_scoring');
        if (isset($decoded['inferred_context']) && is_array($decoded['inferred_context'])) {
            $inferredContext = array_merge($inferredContext, $decoded['inferred_context']);
        }
        $apiList = (array)($decoded['ranked_services'] ?? array_merge((array)($decoded['recommended'] ?? []), (array)($decoded['other'] ?? $decoded['others'] ?? [])));
        $seenSids = [];
        foreach ($apiList as $it) {
            $sid = (int)($it['service_id'] ?? 0);
            // Bảo vệ: chỉ nhận dịch vụ đã xác minh, thuộc hotel_id, chưa xử lý và KHÔNG nằm trong Bao_Gom_Trong_Gia_Phong=1
            if ($sid <= 0 || isset($seenSids[$sid]) || !isset($selectableById[$sid]) || !empty($it['included_in_room_rate'])) {
                continue;
            }
            $seenSids[$sid] = true;
            $vr = $selectableById[$sid];
            $rawPrice = array_key_exists('LP_Gia_Dich_Vu', $vr) && $vr['LP_Gia_Dich_Vu'] !== null
                ? $vr['LP_Gia_Dich_Vu']
                : $vr['Gia_Dich_Vu'];
            $price = $rawPrice !== null ? (float)$rawPrice : null;
            $isFree = !empty($vr['LP_Mien_Phi']) || !empty($vr['Mien_Phi']) || ($price !== null && $price == 0.0);
            $unit = trim((string)($vr['Don_Vi_Tinh'] ?? ''));
            $overSvcBudget = !empty($it['over_service_budget'])
                || ($serviceBudget !== null && $serviceBudget >= 0.0 && !$isFree && $price !== null && $price > $serviceBudget);
            $ranked[] = [
                'service_id'            => $sid,
                'service_name'          => (string)$vr['Ten_Dich_Vu'],
                'service_category'      => (string)($vr['Loai_Dich_Vu'] ?? 'khac'),
                'description'           => (string)($vr['Mo_Ta'] ?? ''),
                'unit'                  => $unit,
                'price_vnd'             => $price,
                'is_free'               => $isFree,
                'included_in_room_rate' => false,
                'default_selected'      => false,
                'over_service_budget'   => $overSvcBudget,
                'price_label'           => $price === null ? 'Giá cần khách sạn xác nhận' : ($isFree ? 'Miễn phí' : number_format($price, 0, ',', '.') . ' đ' . ($unit !== '' ? '/' . $unit : '')),
                'score'                 => (float)($it['score'] ?? $it['suitability_score'] ?? 0),
                'reason'                => brFormatShortServiceReason((string)($it['reason'] ?? '')),
            ];
        }
        // Bảo đảm mọi dịch vụ hợp lệ còn lại không bị rơi khỏi danh sách
        foreach ($selectableRows as $vrRem) {
            $sidRem = (int)$vrRem['Ma_Dich_Vu'];
            if (isset($seenSids[$sidRem])) continue;
            $rawPrice = array_key_exists('LP_Gia_Dich_Vu', $vrRem) && $vrRem['LP_Gia_Dich_Vu'] !== null
                ? $vrRem['LP_Gia_Dich_Vu']
                : $vrRem['Gia_Dich_Vu'];
            $price  = $rawPrice !== null ? (float)$rawPrice : null;
            $isFree = !empty($vrRem['LP_Mien_Phi']) || !empty($vrRem['Mien_Phi']) || ($price !== null && $price == 0.0);
            $unit   = trim((string)($vrRem['Don_Vi_Tinh'] ?? ''));
            $ranked[] = [
                'service_id'            => $sidRem,
                'service_name'          => (string)$vrRem['Ten_Dich_Vu'],
                'service_category'      => (string)($vrRem['Loai_Dich_Vu'] ?? 'khac'),
                'description'           => (string)($vrRem['Mo_Ta'] ?? ''),
                'unit'                  => $unit,
                'price_vnd'             => $price,
                'is_free'               => $isFree,
                'included_in_room_rate' => false,
                'default_selected'      => false,
                'over_service_budget'   => ($serviceBudget !== null && $serviceBudget >= 0.0 && !$isFree && $price !== null && $price > $serviceBudget),
                'price_label'           => $price === null ? 'Giá cần khách sạn xác nhận' : ($isFree ? 'Miễn phí' : number_format($price, 0, ',', '.') . ' đ' . ($unit !== '' ? '/' . $unit : '')),
                'score'                 => 0.45,
                'reason'                => 'Dịch vụ tùy chọn đã xác minh tại khách sạn',
            ];
        }
    }

    if (!$flaskOk || empty($ranked)) {
        $source = 'php_rule_based_fallback';
        $ranked = brRuleBasedServiceFallback($selectableRows, $adults, $children, $nights, $tripType, $serviceNeeds, $serviceBudget, $rooms, $checkinDate);
    }
    if (function_exists('logAiRuntimeEvent')) {
        logAiRuntimeEvent('service_recommendation', $source === 'flask_service_recommender' ? 'AI' : 'fallback', $source, [
            'hotel_id'  => $hotelId,
            'room_ids'  => $allRoomIds,
            'count'     => count($ranked),
        ]);
    }

    $recommended = [];
    $others      = [];
    // [DEF-178A-07 FIX] Luôn kích hoạt ngữ cảnh tình huống tự động (children>0 / nights>=3 / rooms>=2 / công tác ngắn ngày)
    // kể cả khi trip_type rỗng, nhưng TUYỆT ĐỐI giữ default_selected=false cho mọi dịch vụ!
    $hasSituationalSignal = trim($tripType) !== ''
        || !empty(array_filter($serviceNeeds))
        || ($serviceBudget !== null && $serviceBudget >= 0.0)
        || $children > 0
        || $nights >= 3
        || $rooms >= 2
        || !empty($inferredContext['trip_type']);

    foreach ($ranked as $item) {
        $item['default_selected'] = false;
        // [BC180 WP7 AUD-180-07] Bỏ ngưỡng cắt cứng score < 0.60 gây rớt Rank-2 hợp lệ sang $others!
        // Giữ nguyên thứ tự điểm từ Python/PHP và tuyệt đối bảo toàn over_service_budget + default_selected = false.
        if ($hasSituationalSignal && count($recommended) < $topK && empty($item['over_service_budget'])) {
            $recommended[] = $item;
        } else {
            $others[] = $item;
        }
    }
    return [
        'source'           => $source,
        'algorithm'        => $algo,
        'recommended'      => $recommended,
        'others'           => $others,
        'other'            => $others,
        'included'         => $includedOut,
        'all_ranked'       => $ranked,
        'inferred_context' => $inferredContext,
        'default_selected' => false,
    ];
}
