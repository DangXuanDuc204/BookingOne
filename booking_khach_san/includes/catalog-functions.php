<?php
/**
 * includes/catalog-functions.php
 * Quản lý Danh mục dùng chung cho Admin:
 * - TINH_THANH (Tỉnh/Thành phố)
 * - TIENNGHI (Tiện nghi khách sạn / phòng)
 * - KHUYENMAI (Chương trình khuyến mãi)
 * - MA_GIAM_GIA (Mã giảm giá)
 */

if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/ai-recommendation-functions.php';
}

function makeCatalogSlug(string $text): string
{
    $text = trim(mb_strtolower($text, 'UTF-8'));
    if (function_exists('iconv')) {
        $conv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if (is_string($conv) && $conv !== '') {
            $text = $conv;
        }
    }
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim((string)$text, '-');
    return $text !== '' ? $text : 'danh-muc';
}

function boCatalogHasColumn(PDO $db, string $table, string $column): bool
{
    static $cache = [];
    $key = strtolower($table) . '.' . strtolower($column);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $st = $db->prepare('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '` LIKE :col');
        $st->execute([':col' => $column]);
        $cache[$key] = (bool)$st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function getCatalogList(PDO $db, string $tab, string $keyword = '', string $status = ''): array
{
    $params = [];
    if ($tab === 'tinh_thanh') {
        $where = ['1=1'];
        if ($keyword !== '') {
            $where[]        = '(t.Ten_Tinh_Thanh LIKE :kw1 OR t.Slug LIKE :kw2)';
            $params[':kw1'] = '%' . $keyword . '%';
            $params[':kw2'] = '%' . $keyword . '%';
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $where[]       = 't.Trang_Thai = :st';
            $params[':st'] = $status;
        }
        $st = $db->prepare("
            SELECT t.*,
                   (SELECT COUNT(*) FROM KHACHSAN k WHERE k.Ma_Tinh_Thanh = t.Ma_Tinh_Thanh) AS So_Tham_Chieu
            FROM   TINH_THANH t
            WHERE  " . implode(' AND ', $where) . "
            ORDER  BY t.Ma_Tinh_Thanh ASC
        ");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($tab === 'tien_nghi') {
        $where = ['1=1'];
        if ($keyword !== '') {
            $where[]       = 'tn.Ten_Tien_Nghi LIKE :kw';
            $params[':kw'] = '%' . $keyword . '%';
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $where[]       = 'tn.Trang_Thai = :st';
            $params[':st'] = $status;
        }
        $st = $db->prepare("
            SELECT tn.*,
                   (SELECT COUNT(*) FROM KHACHSAN_TIENNGHI kt WHERE kt.Ma_Tien_Nghi = tn.Ma_Tien_Nghi)
                 + (SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI lpt WHERE lpt.Ma_Tien_Nghi = tn.Ma_Tien_Nghi)
                 + (SELECT COUNT(*) FROM DICHVU dv WHERE dv.Ma_Tien_Nghi_Lien_Ket = tn.Ma_Tien_Nghi) AS So_Tham_Chieu
            FROM   TIENNGHI tn
            WHERE  " . implode(' AND ', $where) . "
            ORDER  BY tn.Loai_Tien_Nghi ASC, tn.Ma_Tien_Nghi ASC
        ");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($tab === 'khuyen_mai') {
        $where = ['1=1'];
        if ($keyword !== '') {
            $where[]       = 'km.Ten_Khuyen_Mai LIKE :kw';
            $params[':kw'] = '%' . $keyword . '%';
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $where[]       = 'km.Trang_Thai = :st';
            $params[':st'] = $status;
        }
        $hasKmHotelCol = boCatalogHasColumn($db, 'KHUYENMAI', 'Ma_Khach_San');
        $joinHotelSql  = $hasKmHotelCol ? 'LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = km.Ma_Khach_San' : '';
        $selHotelSql   = $hasKmHotelCol ? ', ks.Ten_Khach_San' : '';
        $st = $db->prepare("
            SELECT km.*{$selHotelSql},
                   (SELECT COUNT(*) FROM MA_GIAM_GIA mg WHERE mg.Ma_Khuyen_Mai = km.Ma_Khuyen_Mai) AS So_Tham_Chieu
            FROM   KHUYENMAI km
            {$joinHotelSql}
            WHERE  " . implode(' AND ', $where) . "
            ORDER  BY km.Ma_Khuyen_Mai DESC
        ");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ma_giam_gia
    $where = ['1=1'];
    if ($keyword !== '') {
        $where[]        = '(mg.Code LIKE :kw1 OR COALESCE(km.Ten_Khuyen_Mai, "") LIKE :kw2)';
        $params[':kw1'] = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
    }
    if (in_array($status, ['active', 'inactive'], true)) {
        $where[]       = 'mg.Trang_Thai = :st';
        $params[':st'] = $status;
    }
    $st = $db->prepare("
        SELECT mg.*, km.Ten_Khuyen_Mai, km.Ngay_Bat_Dau, km.Ngay_Ket_Thuc
        FROM   MA_GIAM_GIA mg
        LEFT JOIN KHUYENMAI km ON km.Ma_Khuyen_Mai = mg.Ma_Khuyen_Mai
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY mg.Ma_Giam_Gia DESC
    ");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function handleCatalogAdminAction(PDO $db, string $actorRole, array $input): array
{
    $res = _boHandleCatalogAdminActionInner($db, $actorRole, $input);
    if (!empty($res['success']) && !$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('all');
    }
    return $res;
}

function _boHandleCatalogAdminActionInner(PDO $db, string $actorRole, array $input): array
{
    if (!in_array($actorRole, ['admin', 'super_admin'], true)) {
        return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ Quản trị viên mới được phép thay đổi danh mục dùng chung.'];
    }

    $tab    = trim((string)($input['tab'] ?? ''));
    $action = trim((string)($input['action'] ?? ''));
    if (!in_array($tab, ['tinh_thanh', 'tien_nghi', 'khuyen_mai', 'ma_giam_gia'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Loại danh mục không hợp lệ.'];
    }

    if ($tab === 'tinh_thanh') {
        $id = (int)($input['item_id'] ?? 0);
        if ($action === 'toggle') {
            $st = trim((string)($input['new_status'] ?? ''));
            if ($id <= 0 || !in_array($st, ['active', 'inactive'], true)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Dữ liệu trạng thái không hợp lệ.'];
            }
            $db->prepare('UPDATE TINH_THANH SET Trang_Thai = :st WHERE Ma_Tinh_Thanh = :id')->execute([':st' => $st, ':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã chuyển trạng thái tỉnh/thành #{$id} sang {$st}."];
        }
        if ($action === 'delete') {
            $stCnt = $db->prepare('SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Tinh_Thanh = :id');
            $stCnt->execute([':id' => $id]);
            if ((int)$stCnt->fetchColumn() > 0) {
                return ['success' => false, 'http_status' => 409, 'message' => "Không thể xóa tỉnh/thành #{$id} vì đang có khách sạn tham chiếu."];
            }
            $db->prepare('DELETE FROM TINH_THANH WHERE Ma_Tinh_Thanh = :id LIMIT 1')->execute([':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa tỉnh/thành #{$id}."];
        }
        if ($action === 'save') {
            $ten   = trim((string)($input['ten_tinh_thanh'] ?? ''));
            $slug  = trim((string)($input['slug'] ?? ''));
            $moTa  = trim((string)($input['mo_ta'] ?? ''));
            $stVal = trim((string)($input['trang_thai'] ?? 'active'));
            if ($ten === '' || mb_strlen($ten, 'UTF-8') > 100) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Tên tỉnh/thành không được rỗng và tối đa 100 ký tự.'];
            }
            $slug = makeCatalogSlug($slug !== '' ? $slug : $ten);
            if (!in_array($stVal, ['active', 'inactive'], true)) {
                $stVal = 'active';
            }
            $chk = $db->prepare('SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE (Slug = :sl OR LOWER(Ten_Tinh_Thanh) = LOWER(:ten)) AND Ma_Tinh_Thanh <> :id LIMIT 1');
            $chk->execute([':sl' => $slug, ':ten' => $ten, ':id' => $id]);
            if ($chk->fetchColumn()) {
                return ['success' => false, 'http_status' => 409, 'message' => 'Tên tỉnh/thành hoặc Slug đã tồn tại.'];
            }
            if ($id > 0) {
                $db->prepare('UPDATE TINH_THANH SET Ten_Tinh_Thanh = :ten, Slug = :sl, Mo_Ta = :mt, Trang_Thai = :st WHERE Ma_Tinh_Thanh = :id')
                   ->execute([':ten' => $ten, ':sl' => $slug, ':mt' => $moTa !== '' ? $moTa : null, ':st' => $stVal, ':id' => $id]);
                return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật tỉnh/thành #{$id}."];
            }
            $db->prepare('INSERT INTO TINH_THANH (Ten_Tinh_Thanh, Slug, Mo_Ta, Trang_Thai) VALUES (:ten, :sl, :mt, :st)')
               ->execute([':ten' => $ten, ':sl' => $slug, ':mt' => $moTa !== '' ? $moTa : null, ':st' => $stVal]);
            return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm tỉnh/thành mới #' . (int)$db->lastInsertId() . '.'];
        }
    }

    if ($tab === 'tien_nghi') {
        $id = (int)($input['item_id'] ?? 0);
        if ($action === 'toggle') {
            $st = trim((string)($input['new_status'] ?? ''));
            if ($id <= 0 || !in_array($st, ['active', 'inactive'], true)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Dữ liệu trạng thái không hợp lệ.'];
            }
            $db->prepare('UPDATE TIENNGHI SET Trang_Thai = :st WHERE Ma_Tien_Nghi = :id')->execute([':st' => $st, ':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã chuyển trạng thái tiện nghi #{$id} sang {$st}."];
        }
        if ($action === 'delete') {
            $refs = [
                'SELECT COUNT(*) FROM KHACHSAN_TIENNGHI WHERE Ma_Tien_Nghi = :id',
                'SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI WHERE Ma_Tien_Nghi = :id',
                'SELECT COUNT(*) FROM DICHVU WHERE Ma_Tien_Nghi_Lien_Ket = :id',
            ];
            foreach ($refs as $sql) {
                $sc = $db->prepare($sql);
                $sc->execute([':id' => $id]);
                if ((int)$sc->fetchColumn() > 0) {
                    return ['success' => false, 'http_status' => 409, 'message' => "Không thể xóa tiện nghi #{$id} vì đang được khách sạn/phòng/dịch vụ tham chiếu."];
                }
            }
            $db->prepare('DELETE FROM TIENNGHI WHERE Ma_Tien_Nghi = :id LIMIT 1')->execute([':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa tiện nghi #{$id}."];
        }
        if ($action === 'save') {
            $ten   = trim((string)($input['ten_tien_nghi'] ?? ''));
            $icon  = trim((string)($input['icon'] ?? 'fa-solid fa-check'));
            $loai  = trim((string)($input['loai_tien_nghi'] ?? 'hotel'));
            $stVal = trim((string)($input['trang_thai'] ?? 'active'));
            if ($ten === '' || mb_strlen($ten, 'UTF-8') > 120) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Tên tiện nghi không hợp lệ.'];
            }
            if (!in_array($loai, ['hotel', 'room'], true)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Loại tiện nghi phải là hotel hoặc room.'];
            }
            if (!in_array($stVal, ['active', 'inactive'], true)) {
                $stVal = 'active';
            }
            $chk = $db->prepare('SELECT Ma_Tien_Nghi FROM TIENNGHI WHERE LOWER(Ten_Tien_Nghi) = LOWER(:ten) AND Loai_Tien_Nghi = :loai AND Ma_Tien_Nghi <> :id LIMIT 1');
            $chk->execute([':ten' => $ten, ':loai' => $loai, ':id' => $id]);
            if ($chk->fetchColumn()) {
                return ['success' => false, 'http_status' => 409, 'message' => 'Tiện nghi này đã tồn tại trong cùng phân loại.'];
            }
            if ($id > 0) {
                $db->prepare('UPDATE TIENNGHI SET Ten_Tien_Nghi = :ten, Icon = :ic, Loai_Tien_Nghi = :loai, Trang_Thai = :st WHERE Ma_Tien_Nghi = :id')
                   ->execute([':ten' => $ten, ':ic' => $icon !== '' ? $icon : null, ':loai' => $loai, ':st' => $stVal, ':id' => $id]);
                return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật tiện nghi #{$id}."];
            }
            $db->prepare('INSERT INTO TIENNGHI (Ten_Tien_Nghi, Icon, Loai_Tien_Nghi, Trang_Thai) VALUES (:ten, :ic, :loai, :st)')
               ->execute([':ten' => $ten, ':ic' => $icon !== '' ? $icon : null, ':loai' => $loai, ':st' => $stVal]);
            return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm tiện nghi mới #' . (int)$db->lastInsertId() . '.'];
        }
    }

    if ($tab === 'khuyen_mai') {
        $id = (int)($input['item_id'] ?? 0);
        if ($action === 'toggle') {
            $st = trim((string)($input['new_status'] ?? ''));
            if ($id <= 0 || !in_array($st, ['active', 'inactive'], true)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Dữ liệu trạng thái không hợp lệ.'];
            }
            $db->prepare('UPDATE KHUYENMAI SET Trang_Thai = :st WHERE Ma_Khuyen_Mai = :id')->execute([':st' => $st, ':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã chuyển trạng thái khuyến mãi #{$id} sang {$st}."];
        }
        if ($action === 'delete') {
            $sc = $db->prepare('SELECT COUNT(*) FROM MA_GIAM_GIA WHERE Ma_Khuyen_Mai = :id');
            $sc->execute([':id' => $id]);
            if ((int)$sc->fetchColumn() > 0) {
                return ['success' => false, 'http_status' => 409, 'message' => "Không thể xóa chương trình khuyến mãi #{$id} vì đang có mã giảm giá tham chiếu."];
            }
            $db->prepare('DELETE FROM KHUYENMAI WHERE Ma_Khuyen_Mai = :id LIMIT 1')->execute([':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa chương trình khuyến mãi #{$id}."];
        }
        if ($action === 'save') {
            $ten   = trim((string)($input['ten_khuyen_mai'] ?? ''));
            $moTa  = trim((string)($input['mo_ta'] ?? ''));
            $bd    = trim((string)($input['ngay_bat_dau'] ?? ''));
            $kt    = trim((string)($input['ngay_ket_thuc'] ?? ''));
            $stVal = trim((string)($input['trang_thai'] ?? 'active'));
            $rx    = '/^\d{4}-\d{2}-\d{2}$/';
            if ($ten === '' || mb_strlen($ten, 'UTF-8') > 200) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Tên khuyến mãi không hợp lệ.'];
            }
            if (!preg_match($rx, $bd) || !preg_match($rx, $kt) || $kt < $bd) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Thời hạn khuyến mãi không hợp lệ (Ngày kết thúc phải >= Ngày bắt đầu).'];
            }
            if (!in_array($stVal, ['active', 'inactive'], true)) {
                $stVal = 'active';
            }

            // [BC173 / WR-ADM-012] Extended promo scope, discount value, date scope & auto-apply support
            $hasExtPromoCols = boCatalogHasColumn($db, 'KHUYENMAI', 'Pham_Vi_Ap_Dung')
                && boCatalogHasColumn($db, 'KHUYENMAI', 'Loai_Giam_Gia')
                && boCatalogHasColumn($db, 'KHUYENMAI', 'Gia_Tri_Giam');

            if ($hasExtPromoCols) {
                $phamViApDung = trim((string)($input['pham_vi_ap_dung'] ?? 'toan_he_thong'));
                if (!in_array($phamViApDung, ['toan_he_thong', 'khach_san'], true)) {
                    $phamViApDung = 'toan_he_thong';
                }
                $phamViNgay = trim((string)($input['pham_vi_ngay'] ?? 'booking_date'));
                if (!in_array($phamViNgay, ['booking_date', 'check_in'], true)) {
                    $phamViNgay = 'booking_date';
                }
                $hotelIdReq = (int)($input['ma_khach_san'] ?? 0);
                $hotelIdVal = null;
                if ($phamViApDung === 'khach_san') {
                    if ($hotelIdReq <= 0) {
                        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn khách sạn áp dụng khi chọn phạm vi theo khách sạn.'];
                    }
                    $stH = $db->prepare('SELECT Ma_Khach_San FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
                    $stH->execute([':hid' => $hotelIdReq]);
                    if (!$stH->fetchColumn()) {
                        return ['success' => false, 'http_status' => 400, 'message' => 'Khách sạn áp dụng không tồn tại trong hệ thống.'];
                    }
                    $hotelIdVal = $hotelIdReq;
                }

                $loaiGiamRaw = trim((string)($input['loai_giam_gia'] ?? 'percent'));
                $loaiGiamGia = in_array($loaiGiamRaw, ['fixed', 'so_tien'], true) ? 'fixed' : 'percent';
                $giaTriRaw   = $input['gia_tri_giam'] ?? '0';
                $donMinRaw   = $input['gia_tri_don_toi_thieu'] ?? '0';
                $tuDongAp    = !empty($input['tu_dong_ap_dung']) ? 1 : 0;

                if (!is_numeric($giaTriRaw) || (float)$giaTriRaw < 0) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị giảm khuyến mãi không được âm.'];
                }
                $giaTriGiam = round((float)$giaTriRaw, 2);
                if ($loaiGiamGia === 'percent' && $giaTriGiam > 100.0) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị giảm theo phần trăm không được vượt quá 100%.'];
                }
                if ($loaiGiamGia === 'fixed' && $giaTriGiam > 100000000.0) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị giảm cố định tối đa 100.000.000 ₫.'];
                }
                if ($tuDongAp === 1 && $giaTriGiam <= 0.0) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Chương trình bật Tự động áp dụng phải có Giá trị giảm lớn hơn 0.'];
                }
                if (!is_numeric($donMinRaw) || (float)$donMinRaw < 0) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị đơn tối thiểu không được âm.'];
                }
                $donMinVal = round((float)$donMinRaw, 2);

                $hasPhamViNgay = boCatalogHasColumn($db, 'KHUYENMAI', 'Pham_Vi_Ngay');
                $hasTuDongCol  = boCatalogHasColumn($db, 'KHUYENMAI', 'Tu_Dong_Ap_Dung');

                $extraSets = [
                    'Pham_Vi_Ap_Dung = :pv',
                    'Ma_Khach_San = :ks',
                    'Loai_Giam_Gia = :lgg',
                    'Gia_Tri_Giam = :gtg',
                    'Gia_Tri_Don_Toi_Thieu = :dmin',
                ];
                $extraCols = ['Pham_Vi_Ap_Dung', 'Ma_Khach_San', 'Loai_Giam_Gia', 'Gia_Tri_Giam', 'Gia_Tri_Don_Toi_Thieu'];
                $extraVals = [':pv', ':ks', ':lgg', ':gtg', ':dmin'];
                $execParams = [
                    ':ten'  => $ten,
                    ':mt'   => $moTa !== '' ? $moTa : null,
                    ':bd'   => $bd,
                    ':kt'   => $kt,
                    ':st'   => $stVal,
                    ':pv'   => $phamViApDung,
                    ':ks'   => $hotelIdVal,
                    ':lgg'  => $loaiGiamGia,
                    ':gtg'  => $giaTriGiam,
                    ':dmin' => $donMinVal,
                ];
                if ($hasPhamViNgay) {
                    $extraSets[] = 'Pham_Vi_Ngay = :pvn';
                    $extraCols[] = 'Pham_Vi_Ngay';
                    $extraVals[] = ':pvn';
                    $execParams[':pvn'] = $phamViNgay;
                }
                if ($hasTuDongCol) {
                    $extraSets[] = 'Tu_Dong_Ap_Dung = :td';
                    $extraCols[] = 'Tu_Dong_Ap_Dung';
                    $extraVals[] = ':td';
                    $execParams[':td'] = $tuDongAp;
                }

                if ($id > 0) {
                    $execParams[':id'] = $id;
                    $db->prepare('UPDATE KHUYENMAI SET Ten_Khuyen_Mai = :ten, Mo_Ta = :mt, Ngay_Bat_Dau = :bd, Ngay_Ket_Thuc = :kt, Trang_Thai = :st, ' . implode(', ', $extraSets) . ' WHERE Ma_Khuyen_Mai = :id')
                       ->execute($execParams);
                    return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật khuyến mãi #{$id}."];
                }
                $db->prepare('INSERT INTO KHUYENMAI (Ten_Khuyen_Mai, Mo_Ta, Ngay_Bat_Dau, Ngay_Ket_Thuc, Trang_Thai, ' . implode(', ', $extraCols) . ') VALUES (:ten, :mt, :bd, :kt, :st, ' . implode(', ', $extraVals) . ')')
                   ->execute($execParams);
                return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm chương trình khuyến mãi #' . (int)$db->lastInsertId() . '.'];
            }

            if ($id > 0) {
                $db->prepare('UPDATE KHUYENMAI SET Ten_Khuyen_Mai = :ten, Mo_Ta = :mt, Ngay_Bat_Dau = :bd, Ngay_Ket_Thuc = :kt, Trang_Thai = :st WHERE Ma_Khuyen_Mai = :id')
                   ->execute([':ten' => $ten, ':mt' => $moTa !== '' ? $moTa : null, ':bd' => $bd, ':kt' => $kt, ':st' => $stVal, ':id' => $id]);
                return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật khuyến mãi #{$id}."];
            }
            $db->prepare('INSERT INTO KHUYENMAI (Ten_Khuyen_Mai, Mo_Ta, Ngay_Bat_Dau, Ngay_Ket_Thuc, Trang_Thai) VALUES (:ten, :mt, :bd, :kt, :st)')
               ->execute([':ten' => $ten, ':mt' => $moTa !== '' ? $moTa : null, ':bd' => $bd, ':kt' => $kt, ':st' => $stVal]);
            return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm chương trình khuyến mãi #' . (int)$db->lastInsertId() . '.'];
        }
    }

    if ($tab === 'ma_giam_gia') {
        $id = (int)($input['item_id'] ?? 0);
        if ($action === 'toggle') {
            $st = trim((string)($input['new_status'] ?? ''));
            if ($id <= 0 || !in_array($st, ['active', 'inactive'], true)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Dữ liệu trạng thái không hợp lệ.'];
            }
            $db->prepare('UPDATE MA_GIAM_GIA SET Trang_Thai = :st WHERE Ma_Giam_Gia = :id')->execute([':st' => $st, ':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã chuyển trạng thái mã giảm giá #{$id} sang {$st}."];
        }
        if ($action === 'delete') {
            $sc = $db->prepare('SELECT So_Lan_Da_Dung FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :id LIMIT 1');
            $sc->execute([':id' => $id]);
            if ((int)$sc->fetchColumn() > 0) {
                return ['success' => false, 'http_status' => 409, 'message' => "Không thể xóa mã giảm giá #{$id} vì đã có lượt sử dụng."];
            }
            $db->prepare('DELETE FROM MA_GIAM_GIA WHERE Ma_Giam_Gia = :id LIMIT 1')->execute([':id' => $id]);
            return ['success' => true, 'http_status' => 200, 'message' => "Đã xóa mã giảm giá #{$id}."];
        }
        if ($action === 'save') {
            $code   = strtoupper(trim((string)($input['code'] ?? '')));
            $kmId   = (int)($input['ma_khuyen_mai'] ?? 0);
            $loai   = trim((string)($input['loai_giam'] ?? 'phan_tram'));
            $giaTri = $input['gia_tri_giam'] ?? '';
            $donMin = $input['gia_tri_don_toi_thieu'] ?? '0';
            $soLg   = trim((string)($input['so_luong'] ?? ''));
            $stVal  = trim((string)($input['trang_thai'] ?? 'active'));

            if (!preg_match('/^[A-Z0-9_-]{3,50}$/', $code)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Mã giảm giá chỉ gồm chữ hoa, số, dấu _/- (3–50 ký tự).'];
            }
            if (!in_array($loai, ['phan_tram', 'so_tien'], true)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Loại giảm giá không hợp lệ.'];
            }
            if (!is_numeric($giaTri) || (float)$giaTri <= 0 || ($loai === 'phan_tram' && (float)$giaTri > 100)) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị giảm không hợp lệ (Phần trăm: >0 đến 100; Số tiền: >0).'];
            }
            if (!is_numeric($donMin) || (float)$donMin < 0) {
                return ['success' => false, 'http_status' => 400, 'message' => 'Giá trị đơn tối thiểu không được âm.'];
            }
            $soLgVal = null;
            if ($soLg !== '') {
                if (!ctype_digit($soLg) || (int)$soLg < 1) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Giới hạn số lượng mã phải là số nguyên >= 1.'];
                }
                $soLgVal = (int)$soLg;
            }
            if ($kmId > 0) {
                $stKm = $db->prepare('SELECT Ngay_Ket_Thuc FROM KHUYENMAI WHERE Ma_Khuyen_Mai = :km LIMIT 1');
                $stKm->execute([':km' => $kmId]);
                $kmEnd = $stKm->fetchColumn();
                if ($kmEnd === false) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Chương trình khuyến mãi liên kết không tồn tại.'];
                }
                if ($stVal === 'active' && (string)$kmEnd < date('Y-m-d')) {
                    return ['success' => false, 'http_status' => 400, 'message' => 'Không thể kích hoạt mã gắn với chương trình khuyến mãi đã hết hạn.'];
                }
            }
            if (!in_array($stVal, ['active', 'inactive'], true)) {
                $stVal = 'active';
            }

            $chk = $db->prepare('SELECT Ma_Giam_Gia FROM MA_GIAM_GIA WHERE Code = :c AND Ma_Giam_Gia <> :id LIMIT 1');
            $chk->execute([':c' => $code, ':id' => $id]);
            if ($chk->fetchColumn()) {
                return ['success' => false, 'http_status' => 409, 'message' => 'Mã giảm giá đã tồn tại.'];
            }

            $tuDongMgg = !empty($input['tu_dong_ap_dung']) ? 1 : 0;
            $pvMgg     = trim((string)($input['pham_vi_ap_dung'] ?? 'booking_date'));
            if (!in_array($pvMgg, ['booking_date', 'check_in'], true)) {
                $pvMgg = 'booking_date';
            }
            $hasMggAuto = boCatalogHasColumn($db, 'MA_GIAM_GIA', 'Tu_Dong_Ap_Dung');
            $hasMggPv   = boCatalogHasColumn($db, 'MA_GIAM_GIA', 'Pham_Vi_Ap_Dung');

            if ($id > 0) {
                $sqlU = 'UPDATE MA_GIAM_GIA SET Ma_Khuyen_Mai = :km, Code = :c, Loai_Giam = :loai, Gia_Tri_Giam = :gt, Gia_Tri_Don_Toi_Thieu = :dmin, So_Luong = :sl, Trang_Thai = :st';
                $prmU = [
                    ':km' => $kmId > 0 ? $kmId : null, ':c' => $code, ':loai' => $loai,
                    ':gt' => round((float)$giaTri, 2), ':dmin' => round((float)$donMin, 2),
                    ':sl' => $soLgVal, ':st' => $stVal, ':id' => $id,
                ];
                if ($hasMggAuto) {
                    $sqlU .= ', Tu_Dong_Ap_Dung = :td';
                    $prmU[':td'] = $tuDongMgg;
                }
                if ($hasMggPv) {
                    $sqlU .= ', Pham_Vi_Ap_Dung = :pv';
                    $prmU[':pv'] = $pvMgg;
                }
                $sqlU .= ' WHERE Ma_Giam_Gia = :id';
                $db->prepare($sqlU)->execute($prmU);
                return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật mã giảm giá #{$id}."];
            }
            $colsI = ['Ma_Khuyen_Mai', 'Code', 'Loai_Giam', 'Gia_Tri_Giam', 'Gia_Tri_Don_Toi_Thieu', 'So_Luong', 'Trang_Thai'];
            $valsI = [':km', ':c', ':loai', ':gt', ':dmin', ':sl', ':st'];
            $prmI  = [
                ':km' => $kmId > 0 ? $kmId : null, ':c' => $code, ':loai' => $loai,
                ':gt' => round((float)$giaTri, 2), ':dmin' => round((float)$donMin, 2),
                ':sl' => $soLgVal, ':st' => $stVal,
            ];
            if ($hasMggAuto) {
                $colsI[] = 'Tu_Dong_Ap_Dung';
                $valsI[] = ':td';
                $prmI[':td'] = $tuDongMgg;
            }
            if ($hasMggPv) {
                $colsI[] = 'Pham_Vi_Ap_Dung';
                $valsI[] = ':pv';
                $prmI[':pv'] = $pvMgg;
            }
            $db->prepare('INSERT INTO MA_GIAM_GIA (' . implode(', ', $colsI) . ') VALUES (' . implode(', ', $valsI) . ')')
               ->execute($prmI);
            return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm mã giảm giá mới #' . (int)$db->lastInsertId() . '.'];
        }
    }

    return ['success' => false, 'http_status' => 400, 'message' => 'Thao tác không hợp lệ.'];
}
