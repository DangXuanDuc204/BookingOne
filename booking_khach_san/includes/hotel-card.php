<?php
/**
 * includes/hotel-card.php — [BC86.2 / BC175] Card chỗ nghỉ chuẩn OTA 3 cột:
 * Ảnh cố định 4:3 (tối đa 1 nhãn loại hình) · Thông tin cốt lõi · Đánh giá & Giá duy nhất + CTA.
 * Không badge nội bộ/kỹ thuật, không lặp giá, không hiển thị giá/đánh giá giả.
 */
if (!isset($ks)) return;
if (!function_exists('boResolveHotelCardRating')) {
    require_once __DIR__ . '/rating-functions.php';
}
if (!function_exists('boSanitizeCustomerHybridReason')) {
    require_once __DIR__ . '/listing-ui-helpers.php';
}

$cardRating = boResolveHotelCardRating($ks, (isset($db) && $db instanceof PDO) ? $db : null);

// [BC173 WR-SRCH-014 & Geo Honesty] Nạp 1 lần / request danh sách yêu thích & tọa độ ước lượng
static $boCardFavMap = null;
static $boCardEstCoordMap = null;
static $boCardFavAssetsRendered = false;

$cardHotelId = (int)$ks['Ma_Khach_San'];
$cardIsLoggedIn = function_exists('isLoggedIn') && isLoggedIn();
if ($boCardFavMap === null) {
    $boCardFavMap = [];
    if ($cardIsLoggedIn && isset($db) && $db instanceof PDO && function_exists('currentUserId')) {
        $favUid = (int)currentUserId();
        if ($favUid > 0) {
            try {
                $stFavAll = $db->prepare('SELECT Ma_Khach_San FROM YEUTHICH_KHACHSAN WHERE Ma_Nguoi_Dung = :uid');
                $stFavAll->execute([':uid' => $favUid]);
                foreach ($stFavAll->fetchAll(PDO::FETCH_COLUMN) as $favHid) {
                    $boCardFavMap[(int)$favHid] = true;
                }
            } catch (Throwable $favErr) {
                $boCardFavMap = [];
            }
        }
    }
}

if (array_key_exists('Toa_Do_Uoc_Luong', $ks)) {
    $cardIsEstimatedCoord = ((int)$ks['Toa_Do_Uoc_Luong'] === 1);
} else {
    if ($boCardEstCoordMap === null) {
        $boCardEstCoordMap = [];
        if (isset($db) && $db instanceof PDO) {
            try {
                $stEst = $db->query('SELECT Ma_Khach_San FROM KHACHSAN WHERE Toa_Do_Uoc_Luong = 1');
                if ($stEst) {
                    foreach ($stEst->fetchAll(PDO::FETCH_COLUMN) as $estHid) {
                        $boCardEstCoordMap[(int)$estHid] = true;
                    }
                }
            } catch (Throwable $estErr) {
                $boCardEstCoordMap = [];
            }
        }
    }
    $cardIsEstimatedCoord = !empty($boCardEstCoordMap[$cardHotelId]);
}
$cardIsFavorite = !empty($boCardFavMap[$cardHotelId]);

$anhKS = imageUrlKhachSan(
    $ks['Anh_Chinh'] ?? null,
    $ks['Ten_Khach_San'] ?? '',
    $ks['Ten_Tinh_Thanh'] ?? '',
    $ks['Loai_Hinh'] ?? ''
);

$detailParams = isset($demand['url_params']) && is_array($demand['url_params'])
    ? array_merge($demand['url_params'], ['id' => $cardHotelId])
    : ['id' => $cardHotelId];
if (!isset($demand['url_params'])) {
    if (!empty($checkin) && !empty($checkout)) {
        $detailParams['checkin']  = $checkin;
        $detailParams['checkout'] = $checkout;
    }
    if (!empty($guests))   $detailParams['guests']   = (int)$guests;
    if (!empty($children)) $detailParams['children'] = (int)$children;
    if (!empty($rooms))    $detailParams['rooms']    = (int)$rooms;
}
if (!empty($loaiHinh)) {
    $detailParams['loai_hinh'] = (string)$loaiHinh;
} elseif (!empty($_GET['loai_hinh']) && is_scalar($_GET['loai_hinh'])) {
    $detailParams['loai_hinh'] = trim((string)$_GET['loai_hinh']);
}
if (function_exists('appendDestinationParamsToArray')) {
    $detailParams = appendDestinationParamsToArray($detailParams, $destState ?? null);
}
$isReference = (($ks['Trang_Thai'] ?? 'active') === 'reference');
$detailUrl   = BASE_URL . 'chi-tiet-khach-san.php?' . http_build_query($detailParams);
$roomsHref   = $detailUrl . '#rooms';

$distStatus   = (string)($ks['Trang_Thai_Khoang_Cach'] ?? '');
$distKmVal    = $ks['Khoang_Cach_Km'] ?? null;
$soSao        = max(0, min(5, (int)($ks['So_Sao'] ?? 0)));
$dEval        = is_array($ks['_demand_eval'] ?? null) ? $ks['_demand_eval'] : null;
$cardCapState = is_array($dEval) ? (string)($dEval['capacity_fit_state'] ?? '') : '';
$isInstantBook = !$isReference && (
    ($dEval !== null && ($dEval['tier'] ?? '') === 'A' && ($cardCapState === '' || $cardCapState === 'VERIFIED_FIT'))
    || ($dEval === null && (!empty($ks['Tong_Tien_Thap_Nhat']) || !empty($ks['Gia_Thap_Nhat'])))
);
$hasRoomPlan  = !empty($dEval['best_plan']['label']);
$isNoRoomHotel = (array_key_exists('So_Loai_Phong', $ks) && (int)$ks['So_Loai_Phong'] === 0)
    || (($dEval['tier'] ?? '') === 'C');
$hasChosenDates = !empty($hasDateFilter) && empty($demand['using_default_dates']);
$cleanAddress = !empty($ks['Dia_Chi']) ? boTruncateWords((string)$ks['Dia_Chi'], 82) : '';
$pubReason    = !empty($ks['_hybrid_reason'])
    ? boSanitizeCustomerHybridReason((string)$ks['_hybrid_reason'], $hasRoomPlan)
    : '';
$isAltComboReason = false;
if ($pubReason !== '') {
    $cardNightsForAi = max(1, (int)($ks['So_Dem_Tim'] ?? ($demand['nights'] ?? 1)));
    if (function_exists('boReconcileCardHybridReason')) {
        $reconciledAi     = boReconcileCardHybridReason($pubReason, $dEval, $cardNightsForAi);
        $pubReason        = (string)$reconciledAi['text'];
        $isAltComboReason = !empty($reconciledAi['is_alternative']);
    } elseif (function_exists('boNormalizeComboLabelVi')) {
        $pubReason = boNormalizeComboLabelVi($pubReason);
    }
}
$planLabelDisplay = $hasRoomPlan
    ? (function_exists('boNormalizeComboLabelVi') ? boNormalizeComboLabelVi((string)$dEval['best_plan']['label']) : (string)$dEval['best_plan']['label'])
    : '';
$cardCoverIllusNote = (isset($boCardImageRoles) && is_array($boCardImageRoles) && function_exists('boLookupImageRoleNote'))
    ? boLookupImageRoleNote($ks['Anh_Chinh'] ?? null, $boCardImageRoles)
    : '';
$planBedSummary = trim((string)($dEval['best_plan']['bed_summary_vi'] ?? ''));
?>
<article class="tvl-hcard" data-hotel-id="<?= $cardHotelId ?>" data-lat="<?= e((string)($ks['Vi_Do'] ?? '')) ?>" data-lng="<?= e((string)($ks['Kinh_Do'] ?? '')) ?>" data-card-href="<?= e($roomsHref) ?>">
    <!-- Cột 1: Khung ảnh khóa tỷ lệ 4:3 sạch badge -->
    <div class="tvl-hcard__media-col">
        <a href="<?= e($roomsHref) ?>" class="tvl-hcard__media" aria-label="Xem <?= e($ks['Ten_Khach_San']) ?>">
            <img src="<?= $anhKS ?>" alt="<?= e($ks['Ten_Khach_San']) ?>" loading="lazy" decoding="async" width="1200" height="900">
            <?php if (!empty($ks['Loai_Hinh'])): ?>
            <span class="tvl-hcard__type"><?= e($ks['Loai_Hinh']) ?></span>
            <?php endif; ?>
        </a>
        <?php if ($cardCoverIllusNote !== ''): ?>
        <span class="bo-media-illus-note"><?= e($cardCoverIllusNote) ?></span>
        <?php endif; ?>
    </div>

    <!-- Cột 2: Thông tin cốt lõi -->
    <div class="tvl-hcard__mid">
        <div class="tvl-hcard__head-row" style="display:flex;align-items:flex-start;justify-content:space-between;gap:8px">
            <h3 class="tvl-hcard__title" style="flex:1;min-width:0">
                <a href="<?= e($roomsHref) ?>"><?= e($ks['Ten_Khach_San']) ?></a>
            </h3>
            <button type="button"
                    class="tvl-hcard__fav-btn<?= $cardIsFavorite ? ' is-liked' : '' ?>"
                    data-hotel-id="<?= $cardHotelId ?>"
                    data-liked="<?= $cardIsFavorite ? '1' : '0' ?>"
                    aria-pressed="<?= $cardIsFavorite ? 'true' : 'false' ?>"
                    aria-label="<?= $cardIsFavorite ? ('Bỏ ' . e($ks['Ten_Khach_San']) . ' khỏi yêu thích') : ('Lưu ' . e($ks['Ten_Khach_San']) . ' vào yêu thích') ?>"
                    title="<?= $cardIsFavorite ? 'Bỏ yêu thích' : 'Lưu yêu thích' ?>"
                    style="flex-shrink:0;width:32px;height:32px;border-radius:999px;border:1px solid <?= $cardIsFavorite ? '#fecdd3' : '#e2e8f0' ?>;background:<?= $cardIsFavorite ? '#fff1f2' : '#fff' ?>;color:<?= $cardIsFavorite ? '#e11d48' : '#64748b' ?>;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;transition:all .15s ease">
                <i class="<?= $cardIsFavorite ? 'fa-solid' : 'fa-regular' ?> fa-heart" aria-hidden="true"></i>
            </button>
        </div>

        <?php if ($soSao > 0): ?>
        <div class="tvl-hcard__stars" aria-label="Tiêu chuẩn <?= $soSao ?> sao">
            <?php for ($i = 1; $i <= 5; $i++): ?>
            <i class="fa-solid fa-star <?= $i <= $soSao ? 'star--on' : 'star--off' ?>" aria-hidden="true"></i>
            <?php endfor; ?>
            <span style="margin-left:4px;font-size:12px;font-weight:600;color:var(--bo-text-muted,#64748B)"><?= $soSao ?> sao</span>
        </div>
        <?php endif; ?>

        <div class="tvl-hcard__loc">
            <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
            <span>
                <strong><?= e($ks['Ten_Tinh_Thanh'] ?? '') ?></strong>
                <?php if ($cleanAddress !== ''): ?>
                · <?= e($cleanAddress) ?>
                <?php endif; ?>
            </span>
        </div>

        <?php if ($cardIsEstimatedCoord): ?>
        <div class="tvl-hcard__est-coord" data-estimated-coords="1" style="margin-top:2px">
            <span style="display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:6px;background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);color:var(--bo-warning,#B45309);font-size:11.5px;font-weight:600"
                  title="Tọa độ tham chiếu theo khu vực, không tính khoảng cách chính xác theo số nhà">
                <i class="fa-solid fa-map-pin" aria-hidden="true"></i> Vị trí ước lượng theo khu vực
            </span>
        </div>
        <?php elseif ($distKmVal !== null && $distStatus === 'valid'):
            $isRoadDistCard = (($ks['Loai_Khoang_Cach'] ?? 'straight_line') === 'road');
        ?>
        <div class="tvl-hcard__dist" title="<?= $isRoadDistCard ? 'Khoảng cách đường bộ ước tính đến điểm đến đã chọn' : 'Khoảng cách đường chim bay (Haversine) — không phải quãng đường di chuyển đường bộ' ?>">
            <i class="fa-solid <?= $isRoadDistCard ? 'fa-road' : 'fa-compass' ?>" aria-hidden="true"></i>
            <span>Cách điểm đến <?= e($ks['Nhan_Khoang_Cach'] ?? (number_format((float)$distKmVal, 1, ',', '.') . ' km')) ?><?= $isRoadDistCard ? ' (đường bộ)' : ' (đường chim bay)' ?></span>
        </div>
        <?php endif; ?>

        <?php if ($isInstantBook || $hasRoomPlan || $cardCapState === 'VERIFIED_FIT' || $cardCapState === 'CONDITIONAL_FIT' || $cardCapState === 'UNKNOWN_CAPACITY'): ?>
        <div style="margin-top:2px;display:flex;flex-direction:column;gap:4px">
            <?php if ($isInstantBook): ?>
            <span style="display:inline-flex;align-items:center;gap:5px;width:fit-content;padding:2px 8px;border-radius:6px;font-size:11.5px;font-weight:700;background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46" data-capacity-fit-state="VERIFIED_FIT">
                <i class="fa-solid fa-bolt" aria-hidden="true"></i> Đặt ngay trực tuyến · Đáp ứng xác thực sức chứa
            </span>
            <?php elseif ($cardCapState === 'VERIFIED_FIT'): ?>
            <span style="display:inline-flex;align-items:center;gap:5px;width:fit-content;padding:2px 8px;border-radius:6px;font-size:11.5px;font-weight:700;background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46" data-capacity-fit-state="VERIFIED_FIT">
                <i class="fa-solid fa-circle-check" aria-hidden="true"></i> Đáp ứng xác thực sức chứa<?= $isReference ? ' · Gửi yêu cầu kiểm tra phòng' : '' ?>
            </span>
            <?php elseif ($cardCapState === 'CONDITIONAL_FIT'): ?>
            <span style="display:inline-flex;align-items:center;gap:5px;width:fit-content;padding:2px 8px;border-radius:6px;font-size:11.5px;font-weight:700;background:#fffbeb;border:1px solid #fcd34d;color:#92400e" data-capacity-fit-state="CONDITIONAL_FIT">
                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Phù hợp có điều kiện — cần xác nhận giới hạn người lớn
            </span>
            <?php elseif ($cardCapState === 'UNKNOWN_CAPACITY'): ?>
            <span style="display:inline-flex;align-items:center;gap:5px;width:fit-content;padding:2px 8px;border-radius:6px;font-size:11.5px;font-weight:700;background:#f1f5f9;border:1px solid #cbd5e1;color:#475569" data-capacity-fit-state="UNKNOWN_CAPACITY">
                <i class="fa-solid fa-circle-question" aria-hidden="true"></i> Chưa công bố sức chứa
            </span>
            <?php endif; ?>
            <?php if ($hasRoomPlan): ?>
            <span style="font-size:12.5px;color:var(--bo-text-secondary,#475569);line-height:1.45">
                <i class="fa-solid fa-bed fa-xs" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:4px"></i>
                Gợi ý phòng: <strong style="color:var(--bo-text,#0F172A)"><?= e($planLabelDisplay) ?></strong>
                <?php if ($planBedSummary !== ''): ?>
                · <span><?= e($planBedSummary) ?></span>
                <?php endif; ?>
                <?php if (!empty($dEval['best_plan']['allocation']) && count($dEval['best_plan']['allocation']) > 1):
                    $distParts = array_map(static fn($a) => ($a['adults'] + $a['children']) . ' khách', $dEval['best_plan']['allocation']);
                ?>
                (<?= e(implode(' · ', array_slice($distParts, 0, 4))) ?><?= count($distParts) > 4 ? '…' : '' ?>)
                <?php endif; ?>
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($pubReason !== ''): ?>
        <div class="tvl-hcard__ai<?= $isAltComboReason ? ' tvl-hcard__ai--alt' : '' ?>">
            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
            <span><?= e($pubReason) ?></span>
        </div>
        <?php endif; ?>
    </div>

    <!-- Cột 3: Đánh giá khách hàng + Giá duy nhất + CTA -->
    <div class="tvl-hcard__right">
        <?php if (!empty($cardRating['has_reviews'])): ?>
        <div class="tvl-hcard__rating" <?= !empty($cardRating['scale_note']) ? 'title="' . e($cardRating['scale_note']) . '"' : '' ?>>
            <div class="tvl-hcard__rtext">
                <?= e($cardRating['primary_label']) ?>
                <small><?= number_format((int)$cardRating['total_count']) ?> đánh giá</small>
            </div>
            <span class="tvl-hcard__score" style="white-space:nowrap"><?= e($cardRating['formatted_score']) ?></span>
        </div>
        <?php else: ?>
        <div class="tvl-hcard__rating tvl-hcard__rating--unrated" style="justify-content:flex-end;color:var(--bo-text-muted,#64748B);font-size:12px;font-weight:500;gap:5px">
            <i class="fa-regular fa-comment-dots" aria-hidden="true"></i>
            <span>Chưa có đánh giá</span>
        </div>
        <?php endif; ?>

        <div class="tvl-hcard__price-box">
            <?php if (!$isReference && !empty($ks['Tong_Tien_Thap_Nhat']) && !empty($ks['So_Dem_Tim'])): ?>
                <span class="tvl-hcard__price-label">Tổng giá phòng</span>
                <span class="tvl-hcard__price-val"><?= formatPrice((float)$ks['Tong_Tien_Thap_Nhat']) ?></span>
                <span class="tvl-hcard__price-sub">/ <?= (int)$ks['So_Dem_Tim'] ?> đêm · <?= (int)($ks['So_Phong_Tim'] ?? 1) ?> phòng</span>
            <?php elseif (!$isReference && !empty($ks['Gia_Thap_Nhat'])): ?>
                <span class="tvl-hcard__price-label">Giá từ</span>
                <span class="tvl-hcard__price-val"><?= formatPrice((float)$ks['Gia_Thap_Nhat']) ?></span>
                <span class="tvl-hcard__price-sub">/ đêm</span>
            <?php elseif ($isNoRoomHotel): ?>
                <span class="tvl-hcard__price-pending" style="font-size:13px;color:var(--bo-text-secondary,#475569)">Chưa mở đặt trực tuyến · Liên hệ đối tác</span>
                <span class="tvl-hcard__price-sub">Xem thông tin chi tiết chỗ nghỉ</span>
            <?php else: ?>
                <span class="tvl-hcard__price-pending" style="font-size:13px;color:var(--bo-text-secondary,#475569)"><?= $hasChosenDates ? 'Chưa có giá cho ngày đã chọn' : 'Chưa mở đặt trực tuyến · Liên hệ đối tác' ?></span>
                <span class="tvl-hcard__price-sub">Gửi yêu cầu kiểm tra phòng</span>
            <?php endif; ?>
        </div>

        <a href="<?= e($roomsHref) ?>" class="tvl-hcard__cta">
            <span><?= $isNoRoomHotel ? 'Xem chi tiết' : 'Xem phòng' ?></span>
            <i class="fa-solid fa-arrow-right fa-xs" aria-hidden="true"></i>
        </a>
    </div>
</article>
<?php if (!$boCardFavAssetsRendered):
    $boCardFavAssetsRendered = true;
    $boCardCsrfToken = function_exists('generateCsrfToken') ? generateCsrfToken() : '';
?>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    if (window.__boHotelCardFavBound) return;
    window.__boHotelCardFavBound = true;
    var favEndpoint = <?= json_encode(BASE_URL . 'toggle-yeu-thich.php', JSON_UNESCAPED_SLASHES) ?>;
    var loginUrl    = <?= json_encode(BASE_URL . 'dang-nhap.php', JSON_UNESCAPED_SLASHES) ?>;
    var csrfToken   = <?= json_encode($boCardCsrfToken) ?>;

    function applyFavBtnState(btn, liked) {
        btn.setAttribute('data-liked', liked ? '1' : '0');
        btn.setAttribute('aria-pressed', liked ? 'true' : 'false');
        btn.setAttribute('title', liked ? 'Bỏ yêu thích' : 'Lưu yêu thích');
        btn.setAttribute('aria-label', liked ? 'Bỏ khỏi danh sách yêu thích' : 'Lưu vào danh sách yêu thích');
        btn.classList.toggle('is-liked', liked);
        btn.style.borderColor = liked ? '#fecdd3' : '#e2e8f0';
        btn.style.background  = liked ? '#fff1f2' : '#fff';
        btn.style.color       = liked ? '#e11d48' : '#64748b';
        var ico = btn.querySelector('i');
        if (ico) {
            ico.classList.toggle('fa-solid', liked);
            ico.classList.toggle('fa-regular', !liked);
        }
    }

    document.addEventListener('click', function(ev){
        var btn = ev.target && ev.target.closest ? ev.target.closest('.tvl-hcard__fav-btn') : null;
        if (!btn) {
            var card = ev.target && ev.target.closest ? ev.target.closest('article.tvl-hcard[data-card-href]') : null;
            if (card && !ev.target.closest('a,button,input,select,label')) {
                var cardHref = card.getAttribute('data-card-href');
                if (cardHref) window.location.href = cardHref;
            }
            return;
        }
        ev.preventDefault();
        ev.stopPropagation();
        if (btn.disabled) return;
        var hid = btn.getAttribute('data-hotel-id');
        if (!hid) return;
        btn.disabled = true;
        fetch(favEndpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-CSRF-Token': csrfToken
            },
            body: 'hotel_id=' + encodeURIComponent(hid) + '&csrf_token=' + encodeURIComponent(csrfToken)
        }).then(function(resp){
            if (resp.status === 401) {
                window.location.href = loginUrl + '?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
                return null;
            }
            return resp.json();
        }).then(function(data){
            if (data && data.success) {
                var liked = !!data.liked;
                document.querySelectorAll('.tvl-hcard__fav-btn[data-hotel-id="' + hid + '"]').forEach(function(el){
                    applyFavBtnState(el, liked);
                });
            }
        }).catch(function(){}).finally(function(){
            btn.disabled = false;
        });
    });
})();
</script>
<?php endif; ?>
