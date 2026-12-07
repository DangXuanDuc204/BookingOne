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
        // Yêu cầu tư vấn cấp khách sạn (chưa chọn hạng phòng cụ thể): áp dụng hàng rào chống lạm dụng biểu mẫu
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
            if ($rc === 'adult_limit_exceeded' && $maxA !== null) {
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

/** Rút gọn lý do hiển thị cho khách hàng (không lộ công thức, trọng số, JSON). */
function brFormatShortServiceReason(string $rawReason): string
{
    $parts = array_filter(array_map('trim', explode(';', rtrim($rawReason, '.'))));
    $clean = [];
    foreach ($parts as $p) {
        if (stripos($p, 'Giá cần khách sạn xác nhận') !== false) continue;
        $clean[] = $p;
    }
    if (!$clean) {
        return 'Dịch vụ đã xác minh tại khách sạn';
    }
    return implode(' · ', array_slice($clean, 0, 2));
}

/** Rule-Based fallback bằng PHP khi Flask API offline (chỉ dùng dịch vụ đã xác minh của đúng hotel_id, loại trừ Bao_Gom_Trong_Gia_Phong=1). */
function brRuleBasedServiceFallback(array $verifiedRows, int $adults, int $children, int $nights, string $tripType, array $needs, ?float $serviceBudget = null): array
{
    $totalGuests = max(1, $adults + max(0, $children));
    $norm = static function (string $s): string {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $map = ['à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
                'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
                'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
                'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d'];
        return strtr($s, $map);
    };
    $trip = $norm($tripType);
    $needTokens = array_values(array_filter(array_map($norm, $needs)));
    $out = [];
    foreach ($verifiedRows as $row) {
        // [BC172 AI-P1-04] Tuyệt đối không gợi ý bán thêm dịch vụ đã bao gồm trong giá phòng
        if (!empty($row['Bao_Gom_Trong_Gia_Phong']) || !empty($row['LP_Bao_Gom_Trong_Gia_Phong'])) {
            continue;
        }
        $minG = max(1, (int)($row['Ap_Dung_Tu_So_Nguoi'] ?? 1));
        if ($totalGuests < $minG) continue;
        $nameNorm = $norm((string)$row['Ten_Dich_Vu']);
        $descNorm = $norm((string)($row['Mo_Ta'] ?? ''));
        $cat = $norm((string)($row['Loai_Dich_Vu'] ?? 'khac'));
        $needScore = 0.45;
        $reasons = [];
        if ($needTokens) {
            $hits = [];
            foreach ($needTokens as $t) {
                if (strpos($nameNorm, $t) !== false || strpos($descNorm, $t) !== false || $t === $cat) $hits[] = $t;
            }
            if ($hits) {
                $needScore = 0.95;
                $reasons[] = 'Khớp nhu cầu (' . implode(', ', $hits) . ')';
            } else {
                $needScore = 0.30;
            }
        }
        if ($trip === 'cong_tac') {
            if ($cat === 'di_chuyen') { $needScore = min(1.0, $needScore + 0.30); $reasons[] = 'Phù hợp chuyến công tác'; }
            elseif ($cat === 'tien_ich') { $needScore = min(1.0, $needScore + 0.22); $reasons[] = 'Phù hợp chuyến công tác'; }
            elseif ($cat === 'an_uong') { $needScore = min(1.0, $needScore + 0.12); $reasons[] = 'Phù hợp chuyến công tác'; }
        } elseif ($trip === 'nghi_duong') {
            if ($cat === 'thu_gian') { $needScore = min(1.0, $needScore + 0.32); $reasons[] = 'Phù hợp chuyến nghỉ dưỡng'; }
            elseif ($cat === 'an_uong') { $needScore = min(1.0, $needScore + 0.16); $reasons[] = 'Phù hợp chuyến nghỉ dưỡng'; }
        } elseif ($trip === 'gia_dinh') {
            if (in_array($cat, ['an_uong', 'di_chuyen'], true)) {
                $needScore = min(1.0, $needScore + ($cat === 'an_uong' ? ($children > 0 ? 0.18 : 0.12) : 0.12));
                $reasons[] = $children > 0 ? 'Thuận tiện cho gia đình có trẻ nhỏ' : 'Phù hợp chuyến đi gia đình';
            }
        } elseif ($trip === 'cap_doi') {
            if ($cat === 'thu_gian') { $needScore = min(1.0, $needScore + 0.26); $reasons[] = 'Phù hợp kỳ nghỉ cặp đôi'; }
            elseif ($cat === 'an_uong') { $needScore = min(1.0, $needScore + 0.18); $reasons[] = 'Phù hợp kỳ nghỉ cặp đôi'; }
            elseif ($cat === 'tien_ich') { $needScore = min(1.0, $needScore + 0.10); $reasons[] = 'Phù hợp kỳ nghỉ cặp đôi'; }
        } elseif ($trip === 'nhom_ban') {
            if ($cat === 'di_chuyen') { $needScore = min(1.0, $needScore + 0.20); $reasons[] = 'Phù hợp chuyến đi nhóm bạn'; }
            elseif ($cat === 'an_uong') { $needScore = min(1.0, $needScore + 0.18); $reasons[] = 'Phù hợp chuyến đi nhóm bạn'; }
            elseif ($cat === 'thu_gian') { $needScore = min(1.0, $needScore + 0.14); $reasons[] = 'Phù hợp chuyến đi nhóm bạn'; }
        } elseif ($trip === 'mot_minh') {
            if ($cat === 'di_chuyen') { $needScore = min(1.0, $needScore + 0.16); $reasons[] = 'Thuận tiện cho khách đi một mình'; }
            elseif ($cat === 'tien_ich') { $needScore = min(1.0, $needScore + 0.14); $reasons[] = 'Thuận tiện cho khách đi một mình'; }
        }
        if ($nights >= 3 && in_array($cat, ['tien_ich', 'thu_gian'], true)) {
            $needScore = min(1.0, $needScore + ($cat === 'tien_ich' ? 0.20 : 0.10));
            $reasons[] = 'Hữu ích cho kỳ nghỉ từ 3 đêm';
        }
        $ctxScore = 0.65;
        if ($nights >= 3 && in_array($cat, ['tien_ich', 'thu_gian'], true)) $ctxScore = min(1.0, $ctxScore + 0.25);
        if ($nights === 1 && $cat === 'di_chuyen') $ctxScore = min(1.0, $ctxScore + 0.25);
        if ($children > 0 && in_array($cat, ['an_uong', 'di_chuyen'], true)) $ctxScore = min(1.0, $ctxScore + 0.15);

        $rawPrice = array_key_exists('LP_Gia_Dich_Vu', $row) && $row['LP_Gia_Dich_Vu'] !== null
            ? $row['LP_Gia_Dich_Vu']
            : $row['Gia_Dich_Vu'];
        $price = $rawPrice !== null ? (float)$rawPrice : null;
        $isFree = !empty($row['LP_Mien_Phi']) || !empty($row['Mien_Phi']) || ($price !== null && $price == 0.0);
        if ($isFree && $price === null) {
            $price = 0.0;
        }
        $overSvcBudget = false;
        if ($serviceBudget !== null && $serviceBudget >= 0.0 && $price !== null) {
            if ($isFree || $price == 0.0) {
                $priceScore = 1.0;
            } elseif ($serviceBudget == 0.0) {
                $priceScore = 0.0;
                $overSvcBudget = true;
                $reasons[] = 'Vượt ngân sách dịch vụ (0 đ)';
            } elseif ($price <= $serviceBudget) {
                $priceScore = 1.0;
                $reasons[] = 'Phù hợp ngân sách dịch vụ (' . number_format($serviceBudget, 0, ',', '.') . ' đ)';
            } else {
                $overRatio = ($price - $serviceBudget) / max($serviceBudget, 1.0);
                $priceScore = max(0.0, 1.0 - 1.25 * $overRatio);
                $overSvcBudget = true;
                $reasons[] = 'Vượt ngân sách dịch vụ (' . number_format($serviceBudget, 0, ',', '.') . ' đ)';
            }
            $score = round(min(1.0, max(0.0, 0.40 * $needScore + 0.30 * $priceScore + 0.15 * 1.0 + 0.15 * $ctxScore)), 4);
        } else {
            $score = round(min(1.0, max(0.0, 0.55 * $needScore + 0.15 * 1.0 + 0.30 * $ctxScore)), 4);
        }

        $unit = trim((string)($row['Don_Vi_Tinh'] ?? ''));
        $out[] = [
            'service_id' => (int)$row['Ma_Dich_Vu'],
            'service_name' => (string)$row['Ten_Dich_Vu'],
            'service_category' => (string)($row['Loai_Dich_Vu'] ?? 'khac'),
            'description' => (string)($row['Mo_Ta'] ?? ''),
            'unit' => $unit,
            'price_vnd' => $price,
            'is_free' => $isFree,
            'included_in_room_rate' => false,
            'over_service_budget' => $overSvcBudget,
            'price_label' => $price === null ? 'Giá cần khách sạn xác nhận' : ($isFree ? 'Miễn phí' : number_format($price, 0, ',', '.') . ' đ' . ($unit !== '' ? '/' . $unit : '')),
            'score' => $score,
            'reason' => $reasons ? implode(' · ', array_slice(array_unique($reasons), 0, 2)) : 'Dịch vụ đã xác minh tại khách sạn',
        ];
    }
    usort($out, static fn($a, $b) => ($b['score'] <=> $a['score']) ?: ($a['service_id'] <=> $b['service_id']));
    return $out;
}

/**
 * Gọi Flask ServiceRecommender (có fallback Rule-Based PHP nếu Flask offline).
 * Luôn chỉ trả về dịch vụ đã xác minh của đúng hotel_id và tách riêng Bao_Gom_Trong_Gia_Phong=1.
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
    int $rooms = 1
): array {
    $sql = "
        SELECT dv.Ma_Dich_Vu, dv.Ten_Dich_Vu, dv.Mo_Ta, dv.Loai_Dich_Vu, dv.Don_Vi_Tinh,
               dv.Ma_Tien_Nghi_Lien_Ket,
               ksd.Gia_Dich_Vu, ksd.Mien_Phi, ksd.Bao_Gom_Trong_Gia_Phong,
               ksd.Ap_Dung_Tu_So_Nguoi, ksd.Nguon_Xac_Minh_URL
    ";
    $params = [':h' => $hotelId];
    if ($roomId !== null && $roomId > 0) {
        $sql .= ",
               lpd.Gia_Dich_Vu AS LP_Gia_Dich_Vu,
               lpd.Mien_Phi AS LP_Mien_Phi,
               lpd.Bao_Gom_Trong_Gia_Phong AS LP_Bao_Gom_Trong_Gia_Phong,
               lpd.Trang_Thai AS LP_Trang_Thai
        FROM KHACHSAN_DICHVU ksd
        JOIN DICHVU dv ON dv.Ma_Dich_Vu = ksd.Ma_Dich_Vu
        LEFT JOIN LOAI_PHONG_DICHVU lpd ON lpd.Ma_Loai_Phong = :rid AND lpd.Ma_Dich_Vu = dv.Ma_Dich_Vu
        WHERE ksd.Ma_Khach_San = :h AND ksd.Trang_Thai = 'active'
          AND ksd.Trang_Thai_Xac_Minh = 'da_xac_minh' AND dv.Trang_Thai = 'active'
          AND (lpd.Trang_Thai IS NULL OR lpd.Trang_Thai = 'active')
        ORDER BY dv.Ma_Dich_Vu ASC
        ";
        $params[':rid'] = $roomId;
    } else {
        $sql .= "
        FROM KHACHSAN_DICHVU ksd
        JOIN DICHVU dv ON dv.Ma_Dich_Vu = ksd.Ma_Dich_Vu
        WHERE ksd.Ma_Khach_San = :h AND ksd.Trang_Thai = 'active'
          AND ksd.Trang_Thai_Xac_Minh = 'da_xac_minh' AND dv.Trang_Thai = 'active'
        ORDER BY dv.Ma_Dich_Vu ASC
        ";
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $verifiedRows = $stmt->fetchAll();
    if (!$verifiedRows) {
        return ['source' => 'none', 'algorithm' => 'none', 'recommended' => [], 'others' => [], 'included' => [], 'all_ranked' => []];
    }

    // Kiểm tra tiện nghi đã có miễn phí tại khách sạn / loại phòng để chống bán trùng đồng bộ với Flask
    $existingAmenities = [];
    try {
        $stAm = $db->prepare("SELECT Ma_Tien_Nghi FROM KHACHSAN_TIENNGHI WHERE Ma_Khach_San = :h");
        $stAm->execute([':h' => $hotelId]);
        foreach ($stAm->fetchAll(PDO::FETCH_COLUMN) as $amId) {
            $existingAmenities[(int)$amId] = true;
        }
        if ($roomId !== null && $roomId > 0) {
            $stAmR = $db->prepare("SELECT Ma_Tien_Nghi FROM LOAI_PHONG_TIENNGHI WHERE Ma_Loai_Phong = :r");
            $stAmR->execute([':r' => $roomId]);
            foreach ($stAmR->fetchAll(PDO::FETCH_COLUMN) as $amId) {
                $existingAmenities[(int)$amId] = true;
            }
        }
    } catch (Throwable $e) {
        // Không làm gián đoạn nếu truy vấn phụ lỗi
    }

    $selectableRows = [];
    $selectableById = [];
    $includedOut = [];
    foreach ($verifiedRows as $vr) {
        $sid = (int)$vr['Ma_Dich_Vu'];
        $linkedAm = !empty($vr['Ma_Tien_Nghi_Lien_Ket']) ? (int)$vr['Ma_Tien_Nghi_Lien_Ket'] : 0;
        $isIncluded = !empty($vr['Bao_Gom_Trong_Gia_Phong'])
            || !empty($vr['LP_Bao_Gom_Trong_Gia_Phong'])
            || ($linkedAm > 0 && isset($existingAmenities[$linkedAm]));
        if ($isIncluded) {
            $includedOut[] = [
                'service_id' => $sid,
                'service_name' => (string)$vr['Ten_Dich_Vu'],
                'service_category' => (string)($vr['Loai_Dich_Vu'] ?? 'khac'),
                'description' => (string)($vr['Mo_Ta'] ?? ''),
                'unit' => trim((string)($vr['Don_Vi_Tinh'] ?? '')),
                'price_vnd' => 0.0,
                'is_free' => true,
                'included_in_room_rate' => true,
                'price_label' => 'Đã bao gồm trong giá phòng (0 đ)',
                'reason' => 'Đã bao gồm miễn phí trong giá phòng / tiện nghi khách sạn — không tính phí trùng.',
            ];
            continue;
        }
        $selectableRows[] = $vr;
        $selectableById[$sid] = $vr;
    }

    if (!$selectableRows) {
        return [
            'source' => 'catalog_included_only',
            'algorithm' => 'rule_based_service_scoring',
            'recommended' => [],
            'others' => [],
            'included' => $includedOut,
            'all_ranked' => [],
        ];
    }

    $ranked = [];
    $source = 'flask_service_recommender';
    $algo = 'rule_based_service_scoring';
    $flaskOk = false;

    $reqPayload = [
        'hotel_id' => $hotelId,
        'room_type_id' => $roomId,
        'adults' => max(1, $adults),
        'children' => max(0, $children),
        'nights' => max(1, $nights),
        'rooms' => max(1, $rooms),
        'trip_type' => $tripType,
        'service_needs' => array_values($serviceNeeds),
        'top_k' => max(1, min(20, count($verifiedRows))),
    ];
    if ($serviceBudget !== null && $serviceBudget >= 0.0) {
        $reqPayload['service_budget'] = $serviceBudget;
    }
    if ($checkoutDate !== null && trim($checkoutDate) !== '') {
        $reqPayload['checkout_date'] = trim($checkoutDate);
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

    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => $svcHeaderStr,
            'content' => $payload,
            'timeout' => $flaskTimeout,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($flaskBaseUrl . '/api/service-recommendations', false, $ctx);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;

    if (is_array($decoded) && !empty($decoded['success'])) {
        $flaskOk = true;
        $algo = (string)($decoded['algorithm'] ?? 'rule_based_service_scoring');
        foreach ((array)($decoded['ranked_services'] ?? []) as $it) {
            $sid = (int)($it['service_id'] ?? 0);
            // Bảo vệ: chỉ nhận dịch vụ đã xác minh, thuộc hotel_id và KHÔNG nằm trong Bao_Gom_Trong_Gia_Phong=1
            if (!isset($selectableById[$sid]) || !empty($it['included_in_room_rate'])) continue;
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
                'service_id' => $sid,
                'service_name' => (string)$vr['Ten_Dich_Vu'],
                'service_category' => (string)($vr['Loai_Dich_Vu'] ?? 'khac'),
                'description' => (string)($vr['Mo_Ta'] ?? ''),
                'unit' => $unit,
                'price_vnd' => $price,
                'is_free' => $isFree,
                'included_in_room_rate' => false,
                'over_service_budget' => $overSvcBudget,
                'price_label' => $price === null ? 'Giá cần khách sạn xác nhận' : ($isFree ? 'Miễn phí' : number_format($price, 0, ',', '.') . ' đ' . ($unit !== '' ? '/' . $unit : '')),
                'score' => (float)($it['score'] ?? $it['suitability_score'] ?? 0),
                'reason' => brFormatShortServiceReason((string)($it['reason'] ?? '')),
            ];
        }
    }

    if (!$flaskOk) {
        $source = 'php_rule_based_fallback';
        $ranked = brRuleBasedServiceFallback($selectableRows, $adults, $children, $nights, $tripType, $serviceNeeds, $serviceBudget);
    }
    if (function_exists('logAiRuntimeEvent')) {
        logAiRuntimeEvent('service_recommendation', $source === 'flask_service_recommender' ? 'AI' : 'fallback', $source, [
            'hotel_id' => $hotelId,
            'count'    => count($ranked),
        ]);
    }

    $recommended = [];
    $others = [];
    $hasContext = trim($tripType) !== '' || !empty(array_filter($serviceNeeds)) || ($serviceBudget !== null && $serviceBudget >= 0.0);
    foreach ($ranked as $item) {
        if ($hasContext && count($recommended) < $topK && $item['score'] >= 0.62) {
            $recommended[] = $item;
        } else {
            $others[] = $item;
        }
    }
    return [
        'source' => $source,
        'algorithm' => $algo,
        'recommended' => $recommended,
        'others' => $others,
        'included' => $includedOut,
        'all_ranked' => $ranked,
    ];
}
