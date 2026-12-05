<?php
/**
 * includes/catalog-functions.php
 * Quản lý Danh mục dùng chung cho Admin:
 * - TINH_THANH (Tỉnh/Thành phố)
 * - TIENNGHI (Tiện nghi khách sạn / phòng)
 * - KHUYENMAI (Chương trình khuyến mãi)
 * - MA_GIAM_GIA (Mã giảm giá)
 */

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
        $st = $db->prepare("
            SELECT km.*,
                   (SELECT COUNT(*) FROM MA_GIAM_GIA mg WHERE mg.Ma_Khuyen_Mai = km.Ma_Khuyen_Mai) AS So_Tham_Chieu
            FROM   KHUYENMAI km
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

            if ($id > 0) {
                $db->prepare('UPDATE MA_GIAM_GIA SET Ma_Khuyen_Mai = :km, Code = :c, Loai_Giam = :loai, Gia_Tri_Giam = :gt, Gia_Tri_Don_Toi_Thieu = :dmin, So_Luong = :sl, Trang_Thai = :st WHERE Ma_Giam_Gia = :id')
                   ->execute([
                       ':km' => $kmId > 0 ? $kmId : null, ':c' => $code, ':loai' => $loai,
                       ':gt' => round((float)$giaTri, 2), ':dmin' => round((float)$donMin, 2),
                       ':sl' => $soLgVal, ':st' => $stVal, ':id' => $id,
                   ]);
                return ['success' => true, 'http_status' => 200, 'message' => "Đã cập nhật mã giảm giá #{$id}."];
            }
            $db->prepare('INSERT INTO MA_GIAM_GIA (Ma_Khuyen_Mai, Code, Loai_Giam, Gia_Tri_Giam, Gia_Tri_Don_Toi_Thieu, So_Luong, Trang_Thai) VALUES (:km, :c, :loai, :gt, :dmin, :sl, :st)')
               ->execute([
                   ':km' => $kmId > 0 ? $kmId : null, ':c' => $code, ':loai' => $loai,
                   ':gt' => round((float)$giaTri, 2), ':dmin' => round((float)$donMin, 2),
                   ':sl' => $soLgVal, ':st' => $stVal,
               ]);
            return ['success' => true, 'http_status' => 200, 'message' => 'Đã thêm mã giảm giá mới #' . (int)$db->lastInsertId() . '.'];
        }
    }

    return ['success' => false, 'http_status' => 400, 'message' => 'Thao tác không hợp lệ.'];
}
