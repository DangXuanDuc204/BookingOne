<?php
/**
 * includes/room-card-8215.php
 * Card loại phòng cho khách sạn active (Báo cáo 91 chuẩn hóa):
 * - Không bịa giá gạch ngang (+15%), không bịa gói giá thứ 2 (+8%), không gắn cứng "Phòng phổ biến" / "Không thu tiền trước".
 * - Chỉ mở "Đặt phòng" trực tiếp khi có đủ: hợp đồng đối tác thương mại xác minh + giá xác minh + tồn phòng xác minh.
 * - Nếu loại phòng có sức chứa hợp lệ nhưng chưa xác minh giá hoặc tồn phòng: hiển thị "Giá cần xác nhận" + "Gửi yêu cầu đặt phòng".
 */
if (!isset($phong)) return;

if (!function_exists('boLocalizeRoomDescVi')) {
    /**
     * Chuyển đổi ghi chú đối chiếu nguồn tiếng Anh ở mô tả ngắn phòng sang tiếng Việt chuẩn khi hiển thị
     * (chỉ xử lý tầng hiển thị, không thay đổi dữ liệu gốc trong CSDL).
     */
    function boLocalizeRoomDescVi(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        $viOfficialNote = 'Thông số phòng đối chiếu từ website chính thức của cơ sở lưu trú';
        $enProvPattern = '/\b(?:Official|Published|Source\s*:|URL\s+slug|Spec\s+card|Detail\s+page|Header\s+badge|Body\s+states|'
            . 'Area,\s*bed|Area\s+set\s+to|Vietnamese\s+page|Features\s+bullet|beds\s+left\s+empty|zero-assumption|'
            . 'CMS\s+snippet|available\s+on\s+request|not\s+stated|not\s+specified|explicitly\s+(?:states|specifies|prints)|'
            . 'page\s+(?:states|specifies|displays|describes)|description\s+(?:states|specifies|explicitly)|'
            . 'listing\s+(?:states|specifies|card)|card\s+(?:specifies|notes|prints)|spec\s+(?:states|lists)|'
            . 'master\s+plan\s+specifies|archive\s+specifies|official\s+page|official\s+hotel\s+page)\b/iu';
        $viDiacriticPattern = '/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu';
        $enCommonPattern = '/\b(?:the|with|and|for|from|bed|beds|guests|adults|children|room|rooms|suite|states|specifies|lists|prints|official|published|source|available|request|bedroom|living|window|windowless|maximum|suitable|sleeps|crib|extra)\b/iu';

        $parts = preg_split('/\s*\|\s*/u', $s) ?: [$s];
        $out = [];
        $hasOfficialNote = false;
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $stripped = trim((string)preg_replace('/\s*[\(\[\-—;·]?\s*(?:Source\s*:|Official\s+verified\s+room\s+spec)[^\n]*$/iu', '', $part));
            if ($stripped !== $part) {
                $hasOfficialNote = true;
                $part = $stripped;
            }
            if ($part === '') {
                continue;
            }
            $isEnProv = (bool)preg_match($enProvPattern, $part);
            $isPureEn = !preg_match($viDiacriticPattern, $part) && (bool)preg_match($enCommonPattern, $part);
            if ($isEnProv || $isPureEn) {
                $hasOfficialNote = true;
            } else {
                $part = (string)preg_replace('/\bsqm\b/iu', 'm²', $part);
                $part = (string)preg_replace('/\btotal\b/iu', 'tổng diện tích', $part);
                $part = (string)preg_replace('/\bindoor\b/iu', 'trong nhà', $part);
                $part = (string)preg_replace('/\boutdoor\b/iu', 'ngoài trời', $part);
                $part = (string)preg_replace('/\bpool\b/iu', 'hồ bơi', $part);
                $out[] = $part;
            }
        }
        if ($hasOfficialNote) {
            $out[] = $viOfficialNote;
        }
        return implode(' · ', $out);
    }
}

$giaHienTai        = (float)($phong['Gia_Hien_Tai'] ?? 0);
$anhPhong          = imageUrlPhong($phong['Anh_Phong'] ?? null, $phong['Ten_Loai_Phong'] ?? '', '');
$phongConTrong     = isset($phong['Phong_Con_Trong']) ? max(0, (int)$phong['Phong_Con_Trong']) : 0;
$availInfo         = $phong['Avail_Info'] ?? null;
$requestedGuests   = isset($guests) ? max(1, (int)$guests) : 2;
$requestedChild    = isset($children) ? max(0, (int)$children) : 0;
$requestedRooms    = isset($phong['Effective_Rooms_Needed'])
    ? max(1, (int)$phong['Effective_Rooms_Needed'])
    : (isset($rooms) ? max(1, (int)$rooms) : 1);

if (!function_exists('boClassifyRoomCapacityFit')) {
    require_once __DIR__ . '/capacity-fit-functions.php';
}
if (!function_exists('checkRoomCapacity')) {
    require_once __DIR__ . '/inventory-functions.php';
}
$capFit            = is_array($phong['Cap_Fit'] ?? null)
    ? $phong['Cap_Fit']
    : boClassifyRoomCapacityFit($phong, $requestedGuests, $requestedChild, $requestedRooms);
$capBadge          = is_array($phong['Cap_Badge'] ?? null)
    ? $phong['Cap_Badge']
    : boFormatRoomCapacityBadgeVi($capFit, true);
$capState          = (string)($capFit['state'] ?? BO_CAP_UNKNOWN_CAPACITY);
$capTone           = (string)($capBadge['tone'] ?? 'slate');
$capInfo           = $phong['Cap_Info'] ?? checkRoomCapacity($phong, $requestedGuests, $requestedRooms, $requestedChild);
$multiRoomEligible = !empty($phong['Multi_Room_Eligible']) && $capFit['max_adults'] !== null && (($phong['Trang_Thai_Mo_Ban'] ?? '') === 'mo_ban');
$isRefDisplayOnly  = !empty($phong['Reference_Display_Only']) || (($phong['Trang_Thai_Mo_Ban'] ?? '') !== 'mo_ban');
if ($capState !== BO_CAP_VERIFIED_FIT && !$multiRoomEligible && !$isRefDisplayOnly) {
    return;
}
$singleCapOk       = ($capState === BO_CAP_VERIFIED_FIT);
$soNguoi           = $capFit['max_adults'] !== null ? (int)$capFit['max_adults'] : 0;
$maxChildPerRoom   = (int)$capFit['effective_children'];
$maxTotalPerRoom   = $capFit['effective_total'] !== null ? (int)$capFit['effective_total'] : 0;
$roomCapLabelVi    = (string)$capBadge['detail_vi'];
$refPriceVndRC     = ($isRefDisplayOnly && isset($phong['Gia_Tham_Khao_VND']) && is_numeric($phong['Gia_Tham_Khao_VND']) && (float)$phong['Gia_Tham_Khao_VND'] > 0)
    ? (float)$phong['Gia_Tham_Khao_VND']
    : 0.0;
$roomBedCfg        = is_array($phong['_bed_config'] ?? null) ? $phong['_bed_config'] : null;
$roomBedIconsHtml  = function_exists('boRenderRoomBedIconsHtml')
    ? boRenderRoomBedIconsHtml($phong, $roomBedCfg)
    : (!empty($phong['Loai_Giuong']) ? '<i class="fa-solid fa-bed" aria-hidden="true"></i> ' . e((string)$phong['Loai_Giuong']) : '');
$roomImgIllusNote  = trim((string)($phong['_img_role_note'] ?? ''));
$roomMatchesBed    = !empty($phong['_matches_bed_filter']);
$extraBedAllowed   = ((int)($phong['Cho_Phep_Giuong_Phu'] ?? 0) === 1);
$extraBedFee       = isset($phong['Phi_Giuong_Phu']) && is_numeric($phong['Phi_Giuong_Phu']) ? (float)$phong['Phi_Giuong_Phu'] : 0.0;
$minRoomsSelect    = max(1, (int)($capFit['min_rooms_verified'] ?? ($capFit['min_rooms_conditional'] ?? 1)));
$effectiveReqRooms = max($requestedRooms, $minRoomsSelect);

$verifiedContract  = !$isRefDisplayOnly && !empty($phong['Verified_Contract']) && (($phong['Trang_Thai_Mo_Ban'] ?? '') === 'mo_ban');
$verifiedPayPolicy = trim((string)($phong['Verified_Pay_Policy_Txt'] ?? ''));
$priceCalc         = $phong['Price_Calc'] ?? null;
$hasValidPrice     = ($verifiedContract && $giaHienTai > 0 && ($priceCalc === null || !empty($priceCalc['ok'])));
$tongTienPhongRC   = (float)($phong['Tong_Tien_Phong'] ?? 0);
$oneRoomTotalRC    = (float)($phong['One_Room_Total'] ?? ($priceCalc['one_room_total'] ?? ($giaHienTai * max(1, (int)($phong['So_Dem_Luu_Tru'] ?? 1)))));
$soDemRC           = (int)($phong['So_Dem_Luu_Tru'] ?? 1);
// STRICT BC178 GATE: Đặt ngay trực tuyến CHỈ khi state === VERIFIED_FIT VÀ Trang_Thai_Mo_Ban === 'mo_ban'
$isRoomAvailable   = (!$isRefDisplayOnly && $singleCapOk && !empty($capFit['allow_instant_booking']) && $verifiedContract && $phongConTrong > 0 && $phongConTrong >= $effectiveReqRooms && $minRoomsSelect <= 20 && $hasValidPrice);
$isCartBookable    = (!$isRefDisplayOnly && $capFit['max_adults'] !== null && !empty($enableMultiRoomCart) && $verifiedContract && $hasValidPrice && $phongConTrong > 0 && $oneRoomTotalRC > 0);
$maxRoomsSelect    = $isRoomAvailable ? min(20, $phongConTrong) : 0;
$maxCartSelect     = $isCartBookable ? min(10, $phongConTrong) : 0;
$selectedRooms     = $isRoomAvailable ? min(max($requestedRooms, $minRoomsSelect), $maxRoomsSelect) : $effectiveReqRooms;
$roomCardId        = 'rc_' . (int)$phong['Ma_Loai_Phong'];

$baseBookingParams = [
    'hotel_id' => $id,
    'room_id'  => (int)$phong['Ma_Loai_Phong'],
    'checkin'  => $checkinDisplay,
    'checkout' => $checkoutDisplay,
    'adults'   => $requestedGuests,
    'guests'   => $requestedGuests,
];
if ($requestedChild > 0) {
    $baseBookingParams['children'] = $requestedChild;
}
if (function_exists('appendDestinationParamsToArray')) {
    $baseBookingParams = appendDestinationParamsToArray($baseBookingParams, $destState ?? null);
}
$baseBookingUrl = BASE_URL . 'dat-phong.php?' . http_build_query($baseBookingParams);

$requestFallbackUrl = BASE_URL . 'yeu-cau-dat-phong.php?' . http_build_query(array_filter([
    'room'     => (int)$phong['Ma_Loai_Phong'],
    'checkin'  => $checkinDisplay,
    'checkout' => $checkoutDisplay,
    'adults'   => $requestedGuests,
    'children' => $requestedChild,
    'rooms'    => $effectiveReqRooms,
], static fn($v) => $v !== ''));
?>
<div class="tvd-rcard"<?= $roomMatchesBed ? ' style="border-color:#0194F3"' : '' ?>>
    <div class="tvd-rcard__header">
        <h3 class="tvd-rcard__name">
            <?= e($phong['Ten_Loai_Phong']) ?>
            <?php if ($roomMatchesBed): ?>
            <span class="tvd-rcard__match-pill">Khớp bộ lọc giường</span>
            <?php endif; ?>
        </h3>
    </div>

    <div class="tvd-rcard__body">
        <div class="tvd-rcard__left">
            <div class="tvd-rcard__img-wrap bo-media-4x3">
                <img src="<?= e($anhPhong) ?>" alt="<?= e($phong['Ten_Loai_Phong']) ?>" loading="lazy" decoding="async" width="1200" height="900">
            </div>
            <div class="tvd-rcard__specs">
                <?php if (!empty($phong['Dien_Tich_M2'])): ?>
                <span class="tvd-rcard__spec"><i class="fa-solid fa-expand" aria-hidden="true"></i> <?= (int)$phong['Dien_Tich_M2'] ?> m²</span>
                <?php endif; ?>
                <?php if ($roomBedIconsHtml !== ''): ?>
                <span class="tvd-rcard__spec"><?= $roomBedIconsHtml ?></span>
                <?php endif; ?>
                <?php if ($extraBedAllowed): ?>
                <span class="tvd-rcard__spec"><i class="fa-solid fa-circle-plus" aria-hidden="true"></i> Hỗ trợ giường phụ<?= $extraBedFee > 0 ? (' (+' . formatPrice($extraBedFee) . '/đêm)') : '' ?></span>
                <?php endif; ?>
            </div>
            <?php if (!empty($tnPhong)): ?>
            <div class="tvd-rcard__ams">
                <?php foreach (array_slice($tnPhong ?? [], 0, 6) as $tn):
                    $rawIcon = trim((string)($tn['Icon'] ?? ''));
                    if ($rawIcon === '' || preg_match('/^fa-[a-z0-9-]+$/i', $rawIcon) || preg_match('/\b(fa-bathtub|fa-safe|fa-vault|fa-air-conditioner|fa-refrigerator|fa-dryer)\b/i', $rawIcon)) {
                        $tnLower = mb_strtolower((string)($tn['Ten_Tien_Nghi'] ?? ''), 'UTF-8');
                        if (str_contains($tnLower, 'bồn tắm')) $safeIcon = 'fa-solid fa-bath';
                        elseif (str_contains($tnLower, 'két')) $safeIcon = 'fa-solid fa-lock';
                        elseif (str_contains($tnLower, 'wifi')) $safeIcon = 'fa-solid fa-wifi';
                        elseif (str_contains($tnLower, 'điều hòa')) $safeIcon = 'fa-solid fa-snowflake';
                        elseif (str_contains($tnLower, 'tủ lạnh')) $safeIcon = 'fa-solid fa-cube';
                        elseif (str_contains($tnLower, 'vòi tắm')) $safeIcon = 'fa-solid fa-shower';
                        else $safeIcon = 'fa-solid fa-check';
                    } else {
                        $safeIcon = $rawIcon;
                    }
                ?>
                <span class="tvd-rcard__am">
                    <i class="<?= e($safeIcon) ?>" aria-hidden="true"></i>
                    <span><?= e($tn['Ten_Tien_Nghi']) ?></span>
                </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="tvd-rcard__table">
            <div class="tvd-rcard__thead" aria-hidden="true">
                <div>Lựa chọn phòng</div>
                <div class="tvd-rcard__th-center">Khách</div>
                <div class="tvd-rcard__th-right">Giá/phòng/đêm</div>
                <div class="tvd-rcard__th-center">Phòng</div>
                <div></div>
            </div>

            <div class="tvd-rcard__trow">
                <div class="tvd-rcard__col-opt">
                    <div class="tvd-rcard__opt-title">
                        <?= $verifiedPayPolicy !== '' ? 'Tiêu chuẩn · Xác nhận ngay' : 'Tiêu chuẩn' ?>
                    </div>
                    <div class="tvd-rcard__policies">
                        <?php if ($verifiedPayPolicy !== ''):
                            $polParts = array_filter(array_map('trim', explode('·', $verifiedPayPolicy)));
                            foreach ($polParts as $pp):
                                $isGreen = (stripos($pp, 'miễn phí hủy') !== false || stripos($pp, 'hoàn') !== false);
                        ?>
                        <div class="tvd-rcard__pol-item <?= $isGreen ? 'tvd-rcard__pol-item--green' : '' ?>">
                            <i class="fa-solid <?= $isGreen ? 'fa-check' : 'fa-circle-info' ?>" aria-hidden="true"></i>
                            <span><?= e($pp) ?></span>
                        </div>
                        <?php endforeach; else: ?>
                        <div class="tvd-rcard__pol-item tvd-rcard__pol-item--muted">
                            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                            <span>Chính sách thanh toán xác nhận theo phản hồi khách sạn</span>
                        </div>
                        <?php endif; ?>
                        <?php if ($capState !== BO_CAP_VERIFIED_FIT && !empty($capBadge['label_vi'])): ?>
                        <div class="tvd-rcard__pol-item tvd-rcard__pol-item--muted" data-capacity-fit-state="<?= e($capState) ?>">
                            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                            <span><?= e($capBadge['label_vi']) ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($phong['Mo_Ta_Ngan'])):
                        $rcDisplayDesc = boLocalizeRoomDescVi((string)$phong['Mo_Ta_Ngan']);
                        if ($rcDisplayDesc !== ''):
                    ?>
                    <p class="tvd-rcard__desc"><?= e(mb_substr($rcDisplayDesc, 0, 120, 'UTF-8')) ?></p>
                    <?php endif; endif; ?>
                </div>

                <div class="tvd-rcard__col-guest" title="<?= e($roomCapLabelVi) ?>">
                    <span class="tvd-rcard__guest-num">
                        <i class="fa-solid fa-user" aria-hidden="true"></i>
                        <?= $soNguoi > 0 ? (int)$soNguoi : max(1, $maxTotalPerRoom) ?>
                    </span>
                    <?php if ($maxChildPerRoom > 0): ?>
                    <span class="tvd-rcard__guest-sub">+<?= (int)$maxChildPerRoom ?> trẻ em</span>
                    <?php endif; ?>
                </div>

                <div class="tvd-rcard__col-price">
                    <?php if ($hasValidPrice): ?>
                        <?php if (!$singleCapOk && $oneRoomTotalRC > 0): ?>
                        <div class="tvd-rcard__price bo-tabular"><?= formatPrice($giaHienTai) ?></div>
                        <div class="tvd-rcard__price-sub">Tổng <?= $soDemRC ?> đêm: <?= formatPrice($oneRoomTotalRC) ?></div>
                        <?php elseif ($tongTienPhongRC > 0): ?>
                        <div class="tvd-rcard__price bo-tabular"><?= formatPrice($giaHienTai) ?></div>
                        <div class="tvd-rcard__price-sub">Tổng <?= $soDemRC ?> đêm × <?= $effectiveReqRooms ?> phòng: <?= formatPrice($tongTienPhongRC) ?></div>
                        <?php else: ?>
                        <div class="tvd-rcard__price bo-tabular"><?= formatPrice($giaHienTai) ?></div>
                        <?php endif; ?>
                        <div class="tvd-rcard__price-tax">
                            <span>Chưa bao gồm thuế và phí</span>
                            <span class="bo-price-pop-wrap">
                                <button type="button" class="bo-price-pop-btn" data-bo-price-pop-btn="1" aria-expanded="false" title="Xem chi tiết giá phòng">
                                    <i class="fa-solid fa-circle-info" aria-hidden="true"></i> Chi tiết
                                </button>
                                <div class="bo-price-pop-card" role="dialog" aria-label="Chi tiết giá phòng">
                                    <div class="bo-price-pop-title">Chi tiết giá dự kiến</div>
                                    <div class="bo-price-pop-row">
                                        <span>Giá phòng / đêm</span>
                                        <strong><?= formatPrice($giaHienTai) ?></strong>
                                    </div>
                                    <div class="bo-price-pop-row">
                                        <span>Thời gian &amp; số lượng</span>
                                        <strong><?= (int)$soDemRC ?> đêm × <?= (int)$effectiveReqRooms ?> phòng</strong>
                                    </div>
                                    <?php $_popSubTotal = $tongTienPhongRC > 0 ? $tongTienPhongRC : ($oneRoomTotalRC > 0 ? $oneRoomTotalRC : ($giaHienTai * max(1, (int)$soDemRC))); ?>
                                    <div class="bo-price-pop-row bo-price-pop-row--total">
                                        <span>Tạm tính tiền phòng</span>
                                        <strong><?= formatPrice($_popSubTotal) ?></strong>
                                    </div>
                                    <div class="bo-price-pop-note">
                                        Thuế VAT, phí dịch vụ và ưu đãi thành viên sẽ được hiển thị rõ ở bước thanh toán.
                                    </div>
                                </div>
                            </span>
                        </div>
                        <?php
                        static $__boPricePopAssetPrinted = false;
                        if (!$__boPricePopAssetPrinted):
                            $__boPricePopAssetPrinted = true;
                        ?>
                        <style>
                        .bo-price-pop-wrap { position: relative; display: inline-block; margin-left: 4px; }
                        .bo-price-pop-btn {
                            border: 0; background: transparent; color: #0194f3; font-size: 11.5px; font-weight: 700;
                            cursor: pointer; padding: 0 2px; display: inline-flex; align-items: center; gap: 3px;
                        }
                        .bo-price-pop-btn:hover { text-decoration: underline; }
                        .bo-price-pop-card {
                            display: none; position: absolute; right: 0; bottom: calc(100% + 8px); width: 270px;
                            background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px 14px;
                            box-shadow: 0 14px 32px -8px rgba(15, 23, 42, 0.24); z-index: 60; text-align: left; color: #0f172a;
                        }
                        .bo-price-pop-card.is-open { display: block; }
                        .bo-price-pop-title { font-size: 12.8px; font-weight: 800; color: #0f172a; margin-bottom: 8px; padding-bottom: 6px; border-bottom: 1px solid #f1f5f9; }
                        .bo-price-pop-row { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: #475569; margin-bottom: 5px; }
                        .bo-price-pop-row strong { color: #0f172a; font-weight: 700; }
                        .bo-price-pop-row--total { margin-top: 6px; padding-top: 6px; border-top: 1px dashed #e2e8f0; font-size: 12.6px; color: #0f172a; }
                        .bo-price-pop-row--total strong { color: #ff5e1f; font-size: 13.5px; }
                        .bo-price-pop-note { margin-top: 7px; font-size: 11px; color: #64748b; line-height: 1.4; background: #f8fafc; padding: 6px 8px; border-radius: 8px; }
                        </style>
                        <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
                        (function () {
                            if (window.__boPricePopBound) return;
                            window.__boPricePopBound = true;
                            function closeAllPricePops(exceptCard) {
                                document.querySelectorAll('.bo-price-pop-card.is-open').forEach(function (c) {
                                    if (c !== exceptCard) {
                                        c.classList.remove('is-open');
                                        var b = c.parentElement && c.parentElement.querySelector('[data-bo-price-pop-btn]');
                                        if (b) b.setAttribute('aria-expanded', 'false');
                                    }
                                });
                            }
                            document.addEventListener('click', function (ev) {
                                var btn = ev.target.closest('[data-bo-price-pop-btn]');
                                if (btn) {
                                    ev.preventDefault();
                                    ev.stopPropagation();
                                    var card = btn.parentElement && btn.parentElement.querySelector('.bo-price-pop-card');
                                    if (!card) return;
                                    var willOpen = !card.classList.contains('is-open');
                                    closeAllPricePops(card);
                                    card.classList.toggle('is-open', willOpen);
                                    btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                                    return;
                                }
                                if (!ev.target.closest('.bo-price-pop-card')) {
                                    closeAllPricePops(null);
                                }
                            });
                            document.addEventListener('keydown', function (ev) {
                                if (ev.key === 'Escape') closeAllPricePops(null);
                            });
                        })();
                        </script>
                        <?php endif; ?>
                    <?php elseif ($refPriceVndRC > 0): ?>
                        <div class="tvd-rcard__price bo-tabular" style="font-size:15px"><?= formatPrice($refPriceVndRC) ?></div>
                        <div class="tvd-rcard__price-sub">Giá tham khảo / đêm</div>
                    <?php else: ?>
                        <div class="tvd-room__confirm-lbl"><?= $isRefDisplayOnly ? 'Chưa mở đặt trực tuyến' : 'Chưa có giá cho ngày đã chọn' ?></div>
                    <?php endif; ?>
                </div>

                <div class="tvd-rcard__col-qty">
                    <?php if ($isRoomAvailable): ?>
                    <label for="<?= $roomCardId ?>_qty1" class="sr-only">Số lượng <?= e($phong['Ten_Loai_Phong']) ?></label>
                    <select class="tvd-rcard__qty" id="<?= $roomCardId ?>_qty1" aria-label="Số phòng muốn đặt">
                        <?php for ($q = $minRoomsSelect; $q <= $maxRoomsSelect; $q++): ?>
                        <option value="<?= $q ?>" <?= $q === $selectedRooms ? 'selected' : '' ?>>×<?= $q ?></option>
                        <?php endfor; ?>
                    </select>
                    <?php else: ?>
                    <span class="tvd-rcard__qty-static">×<?= (int)$effectiveReqRooms ?></span>
                    <?php endif; ?>
                </div>

                <div class="tvd-rcard__col-cta">
                    <?php if ($isRoomAvailable): ?>
                    <a href="<?= e($baseBookingUrl . '&rooms=' . $selectedRooms) ?>"
                       class="tvd-rcard__cta"
                       id="<?= $roomCardId ?>_btn1"
                       data-base="<?= e($baseBookingUrl) ?>"
                       data-qty="<?= $roomCardId ?>_qty1"
                       data-max="<?= $phongConTrong ?>"
                       data-choose-room-qty="1">
                        <span>Chọn</span>
                    </a>
                    <div class="tvd-rcard__avail-txt <?= $phongConTrong <= 5 ? 'tvd-rcard__avail-txt--low' : '' ?>">
                        <?= $phongConTrong <= 5 ? ('Chỉ còn ' . $phongConTrong . ' phòng') : ('Còn ' . $phongConTrong . ' phòng') ?>
                    </div>
                    <?php elseif ($isCartBookable && !$singleCapOk): ?>
                    <div class="tvd-rcard__avail-txt">Còn <?= $phongConTrong ?> phòng</div>
                    <div class="tvd-rcard__price-sub">Chọn ghép bên dưới</div>
                    <?php elseif ($verifiedContract && $hasValidPrice && ($availInfo['reason'] ?? '') !== 'missing_dates' && empty($availInfo['missing_dates']) && $phongConTrong === 0): ?>
                    <span class="tvd-rcard__avail tvd-rcard__avail--out">Hết phòng</span>
                    <?php else: ?>
                    <a href="<?= e($requestFallbackUrl) ?>" class="tvd-rcard__cta tvd-rcard__cta--outline">
                        <span>Gửi yêu cầu</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isCartBookable): ?>
            <div class="bo-mrcart-picker tvd-rcard__multi-row">
                <span class="tvd-rcard__multi-label">
                    <i class="fa-solid fa-layer-group" aria-hidden="true"></i>
                    Đặt ghép nhiều loại phòng trong cùng 1 đơn:
                </span>
                <div class="tvd-rcard__multi-ctrl">
                    <button type="button"
                            class="bo-mrcart-step-btn"
                            data-cart-step="-1"
                            data-cart-target="<?= (int)$phong['Ma_Loai_Phong'] ?>"
                            aria-label="Giảm số lượng <?= e($phong['Ten_Loai_Phong']) ?>">−</button>
                    <input type="number"
                           autocomplete="off"
                           class="bo-mrcart-qty-input"
                           id="boCartQty_<?= (int)$phong['Ma_Loai_Phong'] ?>"
                           value="0" min="0" max="<?= (int)$maxCartSelect ?>"
                           data-cart-room-id="<?= (int)$phong['Ma_Loai_Phong'] ?>"
                           data-cart-room-name="<?= e($phong['Ten_Loai_Phong']) ?>"
                           data-cart-one-room-total="<?= htmlspecialchars((string)$oneRoomTotalRC, ENT_QUOTES, 'UTF-8') ?>"
                           data-cart-max-avail="<?= (int)$maxCartSelect ?>"
                           data-cart-max-adults="<?= (int)$soNguoi ?>"
                           data-cart-max-children="<?= (int)$maxChildPerRoom ?>"
                           data-cart-max-total="<?= (int)$maxTotalPerRoom ?>"
                           aria-label="Số lượng ghép phòng <?= e($phong['Ten_Loai_Phong']) ?>">
                    <button type="button"
                            class="bo-mrcart-step-btn bo-mrcart-step-btn--plus"
                            data-cart-step="1"
                            data-cart-target="<?= (int)$phong['Ma_Loai_Phong'] ?>"
                            aria-label="Tăng số lượng <?= e($phong['Ten_Loai_Phong']) ?>">+</button>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
if (typeof chooseRoomWithQty !== 'function') {
    function chooseRoomWithQty(btn) {
        var qtyId    = btn.getAttribute('data-qty');
        var base     = btn.getAttribute('data-base');
        var maxAvail = parseInt(btn.getAttribute('data-max') || '0', 10);
        var select   = document.getElementById(qtyId);
        var rooms    = select ? parseInt(select.value, 10) : 0;
        if (!rooms || rooms < 1 || maxAvail < 1 || rooms > maxAvail) {
            alert('Số lượng phòng chọn không hợp lệ hoặc vượt quá số phòng còn trống.');
            return false;
        }
        window.location.href = base + '&rooms=' + rooms;
    }
}
if (!window.__boChooseRoomQtyBound) {
    window.__boChooseRoomQtyBound = true;
    document.addEventListener('click', function (ev) {
        var btn = ev.target && ev.target.closest ? ev.target.closest('[data-choose-room-qty="1"]') : null;
        if (!btn) return;
        ev.preventDefault();
        chooseRoomWithQty(btn);
    });
}
</script>
