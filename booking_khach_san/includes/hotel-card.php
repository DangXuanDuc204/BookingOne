<?php
/**
 * includes/hotel-card.php — [BC86.2] Card khách sạn 3 cột kiểu Traveloka (Ảnh trái · Thông tin giữa · Giá/CTA phải)
 * Không hiển thị số lượng hạng phòng, không nhồi mô tả dài, không hiển thị giá/đánh giá giả.
 */
if (!isset($ks)) return;
if (!function_exists('boResolveHotelCardRating')) {
    require_once __DIR__ . '/rating-functions.php';
}

$cardRating = boResolveHotelCardRating($ks, (isset($db) && $db instanceof PDO) ? $db : null);
$cardIllusCaption = boGetHotelIllustrativeCaption($ks, (isset($db) && $db instanceof PDO) ? $db : null);

$anhKS = imageUrlKhachSan(
    $ks['Anh_Chinh'] ?? null,
    $ks['Ten_Khach_San'] ?? '',
    $ks['Ten_Tinh_Thanh'] ?? '',
    $ks['Loai_Hinh'] ?? ''
);

$detailParams = isset($demand['url_params']) && is_array($demand['url_params'])
    ? array_merge($demand['url_params'], ['id' => (int)$ks['Ma_Khach_San']])
    : ['id' => (int)$ks['Ma_Khach_San']];
if (!isset($demand['url_params'])) {
    if (!empty($checkin) && !empty($checkout)) {
        $detailParams['checkin']  = $checkin;
        $detailParams['checkout'] = $checkout;
    }
    if (!empty($guests))   $detailParams['guests']   = (int)$guests;
    if (!empty($children)) $detailParams['children'] = (int)$children;
    if (!empty($rooms))    $detailParams['rooms']    = (int)$rooms;
}
if (function_exists('appendDestinationParamsToArray')) {
    $detailParams = appendDestinationParamsToArray($detailParams, $destState ?? null);
}
$isReference = (($ks['Trang_Thai'] ?? 'active') === 'reference');
$detailUrl   = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($detailParams);
$roomsHref   = $detailUrl . '#rooms';

$distStatus = $ks['Trang_Thai_Khoang_Cach'] ?? '';
$distKmVal  = $ks['Khoang_Cach_Km'] ?? null;
?>
<article class="tvl-hcard" data-hotel-id="<?= (int)$ks['Ma_Khach_San'] ?>" data-lat="<?= e((string)($ks['Vi_Do'] ?? '')) ?>" data-lng="<?= e((string)($ks['Kinh_Do'] ?? '')) ?>" onclick="if(!event.target.closest('a,button')){window.location.href=<?= htmlspecialchars(json_encode($roomsHref), ENT_QUOTES, 'UTF-8') ?>;}">
    <!-- Cột 1: Ảnh lớn -->
    <a href="<?= e($roomsHref) ?>" class="tvl-hcard__media">
        <img src="<?= $anhKS ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy">
        <?php if (!empty($ks['Loai_Hinh'])): ?>
        <span class="tvl-hcard__type"><?= e($ks['Loai_Hinh']) ?></span>
        <?php endif; ?>
        <?= boRenderIllustrativeMediaBadge($cardIllusCaption, 'hcard') ?>
        <?php if ($isReference): ?>
        <span class="tvl-hcard__status tvl-hcard__status--consult"><i class="fa-regular fa-comment-dots"></i> Tư vấn đặt phòng</span>
        <?php elseif (!empty($ks['Tong_Tien_Thap_Nhat']) || !empty($ks['Gia_Thap_Nhat'])): ?>
        <span class="tvl-hcard__status tvl-hcard__status--instant"><i class="fa-solid fa-bolt"></i> Xác minh đặt ngay</span>
        <?php endif; ?>
    </a>

    <!-- Cột 2: Thông tin cốt lõi -->
    <div class="tvl-hcard__mid">
        <div class="tvl-hcard__head-row">
            <h3 class="tvl-hcard__title">
                <a href="<?= e($roomsHref) ?>"><?= e($ks['Ten_Khach_San']) ?></a>
            </h3>
        </div>

        <?php if ((int)($ks['So_Sao'] ?? 0) > 0): ?>
        <div class="tvl-hcard__stars" aria-label="<?= (int)$ks['So_Sao'] ?> sao">
            <?php for ($i = 1; $i <= 5; $i++): ?>
            <i class="fa-solid fa-star <?= $i <= (int)$ks['So_Sao'] ? 'star--on' : 'star--off' ?>"></i>
            <?php endfor; ?>
        </div>
        <?php endif; ?>

        <div class="tvl-hcard__loc">
            <i class="fa-solid fa-location-dot"></i>
            <span>
                <strong><?= e($ks['Ten_Tinh_Thanh'] ?? '') ?></strong>
                <?php if (!empty($ks['Dia_Chi'])): ?>
                · <?= e(mb_substr((string)$ks['Dia_Chi'], 0, 75)) ?>
                <?php endif; ?>
            </span>
        </div>

        <?php if ($distKmVal !== null && $distStatus === 'valid'): ?>
        <div class="tvl-hcard__dist">
            <i class="fa-solid fa-route"></i>
            <span>Cách điểm đến <?= e($ks['Nhan_Khoang_Cach'] ?? (number_format((float)$distKmVal, 2, '.', '') . ' km')) ?> (<?= e($ks['Nhan_Loai_Khoang_Cach'] ?? 'Khoảng cách đường thẳng') ?>)</span>
        </div>
        <?php endif; ?>

        <?php
        $dEval = is_array($ks['_demand_eval'] ?? null) ? $ks['_demand_eval'] : null;
        if (!empty($dEval)):
            $tier = $dEval['tier'] ?? 'B';
            $badgeBg = $tier === 'A' ? '#dcfce7' : ($tier === 'B' ? '#eff6ff' : '#fef3c7');
            $badgeCol = $tier === 'A' ? '#166534' : ($tier === 'B' ? '#0264c8' : '#92400e');
        ?>
        <div style="margin-top:6px;display:flex;flex-direction:column;gap:4px">
            <span style="display:inline-flex;align-items:center;gap:5px;width:fit-content;padding:3px 8px;border-radius:6px;font-size:11.5px;font-weight:700;background:<?= $badgeBg ?>;color:<?= $badgeCol ?>">
                <i class="fa-solid <?= $tier === 'A' ? 'fa-circle-check' : ($tier === 'B' ? 'fa-bed' : 'fa-circle-info') ?>"></i>
                <?= e($dEval['tier_label']) ?>
            </span>
            <?php if (!empty($dEval['best_plan'])): ?>
            <span style="font-size:12px;color:#334155">
                Đề xuất: <strong><?= e($dEval['best_plan']['label']) ?></strong>
                <?php if (!empty($dEval['best_plan']['allocation']) && count($dEval['best_plan']['allocation']) > 1):
                    $distParts = array_map(static fn($a) => ($a['adults'] + $a['children']) . ' khách', $dEval['best_plan']['allocation']);
                ?>
                (<?= e(implode(' · ', array_slice($distParts, 0, 5))) ?><?= count($distParts) > 5 ? '…' : '' ?>)
                <?php endif; ?>
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($ks['_hybrid_reason'])):
            $pubReason = formatPublicHybridReason((string)$ks['_hybrid_reason']);
            if ($pubReason !== ''):
        ?>
        <div class="tvl-hcard__ai">
            <i class="fa-solid fa-wand-magic-sparkles"></i> <?= e($pubReason) ?>
        </div>
        <?php endif; endif; ?>
    </div>

    <!-- Cột 3: Trạng thái giá & CTA -->
    <div class="tvl-hcard__right">
        <?php if (!$isReference && !empty($cardRating['has_reviews'])): ?>
        <div class="tvl-hcard__rating" <?= !empty($cardRating['scale_note']) ? 'title="' . e($cardRating['scale_note']) . '"' : '' ?>>
            <div class="tvl-hcard__rtext">
                <?= e($cardRating['primary_label']) ?>
                <small><?= number_format((int)$cardRating['total_count']) ?> đánh giá</small>
            </div>
            <span class="tvl-hcard__score" style="white-space:nowrap"><?= e($cardRating['formatted_score']) ?></span>
        </div>
        <?php elseif (!$isReference): ?>
        <div class="tvl-hcard__rating tvl-hcard__rating--unrated" style="justify-content:flex-end;color:#64748b;font-size:11.8px;font-weight:600;gap:5px">
            <i class="fa-regular fa-star" aria-hidden="true"></i>
            <span>Chưa có đánh giá sau lưu trú</span>
        </div>
        <?php else: ?>
        <div></div>
        <?php endif; ?>

        <?php $isNoRoomHotel = (array_key_exists('So_Loai_Phong', $ks) && (int)$ks['So_Loai_Phong'] === 0) || (($dEval['tier'] ?? '') === 'C'); ?>
        <div class="tvl-hcard__price-box">
            <?php if (!$isReference && !empty($ks['Tong_Tien_Thap_Nhat']) && !empty($ks['So_Dem_Tim'])): ?>
                <span class="tvl-hcard__price-label">Giá phòng xác minh</span>
                <span class="tvl-hcard__price-val"><?= formatPrice((float)$ks['Tong_Tien_Thap_Nhat']) ?></span>
                <span class="tvl-hcard__price-sub">/ <?= (int)$ks['So_Dem_Tim'] ?> đêm × <?= (int)($ks['So_Phong_Tim'] ?? 1) ?> phòng</span>
            <?php elseif (!$isReference && !empty($ks['Gia_Thap_Nhat'])): ?>
                <span class="tvl-hcard__price-label">Giá phòng xác minh từ</span>
                <span class="tvl-hcard__price-val"><?= formatPrice((float)$ks['Gia_Thap_Nhat']) ?></span>
                <span class="tvl-hcard__price-sub">/ đêm</span>
            <?php elseif ($isNoRoomHotel): ?>
                <span class="tvl-hcard__price-pending">Chưa có thông tin phòng</span>
                <span class="tvl-hcard__price-sub">Liên hệ tư vấn trực tiếp</span>
            <?php else: ?>
                <span class="tvl-hcard__price-pending">Giá cần xác nhận</span>
                <span class="tvl-hcard__price-sub"><?= $isReference ? 'Gửi yêu cầu kiểm tra giá và phòng' : 'Gửi yêu cầu đặt phòng' ?></span>
            <?php endif; ?>
        </div>

        <a href="<?= e($roomsHref) ?>" class="tvl-hcard__cta">
            <span><?= $isNoRoomHotel ? 'Xem chi tiết' : 'Xem phòng' ?></span>
            <i class="fa-solid fa-arrow-right fa-xs"></i>
        </a>
    </div>
</article>
