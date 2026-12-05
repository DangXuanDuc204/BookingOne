<?php
/**
 * [BC157] Hotel Admin Customer Reviews View (Inspired by Nhom 9 — Hinh 5.22)
 * Strictly read-only for Hotel Admin (no delete/hide/moderate actions).
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
if (is_file(__DIR__ . '/../../../includes/rating-functions.php')) {
    require_once __DIR__ . '/../../../includes/rating-functions.php';
}

// Fetch email & room type metadata for displayed reviews + honest rating summary (1-5 legacy vs 1-10 post-checkout)
$starDist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$scopeRevRows  = [];
$scopeRevTotal = 0;
$revEmailMap   = [];
$revRoomMap    = [];

if (!empty($allowedHotelIds)) {
    $distScopeIds = $filterHotel > 0 ? [$filterHotel] : $allowedHotelIds;
    $distIn = implode(',', array_map('intval', $distScopeIds));
    $scaleColSql = (function_exists('boDanhGiaHasScaleColumn') && boDanhGiaHasScaleColumn($db)) ? ', dg.Thang_Diem' : '';
    $stDist = $db->query("
        SELECT dg.So_Diem{$scaleColSql}
        FROM DANHGIA dg
        LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = dg.Ma_Dat_Phong
        WHERE dg.Ma_Khach_San IN ($distIn)
          AND dg.Trang_Thai = 'active'
          AND (dg.Ma_Dat_Phong IS NULL OR dp.Trang_Thai_Dat_Phong = 'da_tra_phong')
    ");
    $scopeRevRows = $stDist->fetchAll(PDO::FETCH_ASSOC);
    foreach ($scopeRevRows as $dr) {
        $rvScale = function_exists('boDetectReviewScale') ? boDetectReviewScale($dr) : (((float)$dr['So_Diem'] > 5.0) ? 10 : 5);
        $rawSc   = (float)$dr['So_Diem'];
        if ($rawSc <= 0.0) {
            continue;
        }
        $bucket = $rvScale === 10
            ? max(1, min(5, (int)round($rawSc / 2.0)))
            : max(1, min(5, (int)round($rawSc)));
        $starDist[$bucket]++;
        $scopeRevTotal++;
    }

    if (!empty($reviews)) {
        $uids = array_values(array_unique(array_filter(array_map(static fn($r) => (int)($r['Ma_Nguoi_Dung'] ?? 0), $reviews))));
        if (!empty($uids)) {
            $uIn = implode(',', $uids);
            foreach ($db->query("SELECT Ma_Nguoi_Dung, Email FROM NGUOIDUNG WHERE Ma_Nguoi_Dung IN ($uIn)")->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $revEmailMap[(int)$ur['Ma_Nguoi_Dung']] = (string)$ur['Email'];
            }
        }
        $bids = array_values(array_unique(array_filter(array_map(static fn($r) => (int)($r['Ma_Dat_Phong'] ?? 0), $reviews))));
        if (!empty($bids)) {
            $bIn = implode(',', $bids);
            foreach ($db->query("SELECT dpp.Ma_Dat_Phong, lp.Ten_Loai_Phong FROM DATPHONG_PHONG dpp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong WHERE dpp.Ma_Dat_Phong IN ($bIn)")->fetchAll(PDO::FETCH_ASSOC) as $br) {
                $revRoomMap[(int)$br['Ma_Dat_Phong']] = (string)$br['Ten_Loai_Phong'];
            }
        }
    }
}
$scopeRatingSummary = function_exists('boSummarizeHotelReviews')
    ? boSummarizeHotelReviews($scopeRevRows)
    : ['has_reviews' => $scopeRevTotal > 0, 'total_count' => $scopeRevTotal, 'primary_score' => null, 'primary_scale' => 5, 'scale_note' => ''];
$scopeRevAvg   = $scopeRatingSummary['primary_score'] !== null ? (float)$scopeRatingSummary['primary_score'] : 0.0;
$scopeRevScale = (int)($scopeRatingSummary['primary_scale'] ?? 5);
$scopeStarFill = $scopeRevTotal > 0 ? (int)round($scopeRevScale === 10 ? ($scopeRevAvg / 2.0) : $scopeRevAvg) : 0;

// Pagination (consistent with Booking management)
$revPerPage    = 12;
$revTotalRows  = count($reviews);
$revTotalPages = max(1, (int)ceil($revTotalRows / $revPerPage));
$revCurPage    = max(1, min($revTotalPages, (int)($_GET['page'] ?? 1)));
$pagedReviews  = array_slice($reviews, ($revCurPage - 1) * $revPerPage, $revPerPage);
?>
<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-star"></i> ĐÁNH GIÁ KHÁCH HÀNG</span>
            <h1>Đánh giá khách hàng</h1>
            <p>Theo dõi điểm trung bình, phân bố số sao và nhận xét thực tế của khách lưu trú (chế độ chỉ đọc theo quyền Quản trị khách sạn).</p>
        </div>
        <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Chế độ chỉ đọc</span>
    </section>

    <!-- Rating Overview + Star Distribution (Hinh 5.22) -->
    <section class="ha-card">
        <div class="ha-rating-summary">
            <div style="text-align:center;padding:14px;background:#f8fbff;border:1px solid #dbeafe;border-radius:14px">
                <div style="font-size:11px;font-weight:800;color:#2563eb;text-transform:uppercase;letter-spacing:.06em">Điểm đánh giá trung bình</div>
                <div style="font-size:38px;font-weight:900;color:#0f172a;line-height:1.15;margin:6px 0">
                    <?php if ($scopeRevTotal > 0): ?>
                        <?= number_format($scopeRevAvg, 1) ?>
                        <span style="font-size:16px;color:#64748b;font-weight:700">/ <?= $scopeRevScale ?>.0</span>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </div>
                <div style="color:#f59e0b;font-size:16px;margin-bottom:6px">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                        <i class="<?= ($scopeRevTotal > 0 && $i <= $scopeStarFill) ? 'fa-solid' : 'fa-regular' ?> fa-star"></i>
                    <?php endfor; ?>
                </div>
                <div style="font-size:12.5px;font-weight:700;color:#475569">
                    <?= $scopeRevTotal > 0 ? ($scopeRevTotal . ' đánh giá thực tế') : 'Chưa có đánh giá sau lưu trú' ?>
                </div>
                <?php if (!empty($scopeRatingSummary['scale_note'])): ?>
                <div style="font-size:11px;color:#64748b;margin-top:4px"><?= e((string)$scopeRatingSummary['scale_note']) ?></div>
                <?php endif; ?>
            </div>

            <div>
                <div style="font-size:13px;font-weight:800;color:#0f172a;margin-bottom:10px">Phân bố đánh giá theo số sao</div>
                <?php for ($s = 5; $s >= 1; $s--):
                    $cnt = $starDist[$s] ?? 0;
                    $pct = $scopeRevTotal > 0 ? round(($cnt / $scopeRevTotal) * 100) : 0;
                ?>
                <div class="ha-star-row">
                    <span><?= $s ?> <i class="fa-solid fa-star" style="color:#f59e0b"></i></span>
                    <div class="ha-star-track"><div class="ha-star-fill" style="width:<?= $pct ?>%"></div></div>
                    <span style="text-align:right;color:#64748b"><?= $cnt ?></span>
                </div>
                <?php endfor; ?>
            </div>
        </div>
    </section>

    <!-- Filter Bar (Hinh 5.22) -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/danh-gia/" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;align-items:end">
            <div>
                <label class="ha-label">Khách sạn</label>
                <select name="hotel_id" class="ha-select">
                    <option value="0">Tất cả KS được giao (<?= count($hotels) ?>)</option>
                    <?php foreach ($hotels as $h): ?>
                    <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $filterHotel ? 'selected' : '' ?>>
                        #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Số điểm</label>
                <select name="stars" class="ha-select">
                    <option value="0">-- Tất cả --</option>
                    <?php for ($s = 5; $s >= 1; $s--): ?>
                    <option value="<?= $s ?>" <?= $filterStars === $s ? 'selected' : '' ?>><?= $s ?> sao</option>
                    <?php endfor; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Từ khóa</label>
                <input type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Tên khách / nội dung đánh giá...">
            </div>
            <div style="display:flex;gap:8px">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc dữ liệu</button>
                <a href="<?= BASE_URL ?>admin/danh-gia/" class="ha-btn ha-btn--soft">Làm mới</a>
            </div>
        </form>
    </section>

    <!-- Reviews Table (Hinh 5.22) -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title">Danh sách đánh giá (<?= count($reviews) ?>)</h2>
            <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Chế độ chỉ đọc</span>
        </div>

        <?php if (empty($reviews)): ?>
        <div class="ha-empty">
            <i class="fa-regular fa-comments"></i>
            <div style="font-weight:700;color:#334155">Chưa có đánh giá nào phù hợp bộ lọc</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Khách hàng</th>
                        <th>Khách sạn / Phòng</th>
                        <th>Điểm</th>
                        <th>Nội dung</th>
                        <th>Ngày tạo</th>
                        <th style="text-align:right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pagedReviews as $rv):
                        $rid = (int)$rv['Ma_Danh_Gia'];
                        $hid = (int)$rv['Ma_Khach_San'];
                        $em  = $revEmailMap[(int)($rv['Ma_Nguoi_Dung'] ?? 0)] ?? '—';
                        $rmT = $revRoomMap[(int)($rv['Ma_Dat_Phong'] ?? 0)] ?? '';
                        $formattedDate = haFormatDateTime((string)($rv['Ngay_Tao'] ?? ''));
                        $rvScale = function_exists('boDetectReviewScale') ? boDetectReviewScale($rv) : (((float)$rv['So_Diem'] > 5.0) ? 10 : 5);
                        $payload = [
                            'id' => $rid,
                            'guest' => (string)$rv['Ten_Khach_Hang'],
                            'email' => $em,
                            'hotel' => (string)$rv['Ten_Khach_San'],
                            'room' => $rmT ?: 'Không gắn cụ thể',
                            'booking' => (string)($rv['Ma_Don_Dat_Phong'] ?? '—'),
                            'score' => (int)$rv['So_Diem'],
                            'scale' => $rvScale,
                            'title' => (string)($rv['Tieu_De'] ?? ''),
                            'body' => (string)($rv['Noi_Dung'] ?? ''),
                            'date' => $formattedDate,
                        ];
                    ?>
                    <tr>
                        <td>#<?= $rid ?></td>
                        <td>
                            <strong><?= e($rv['Ten_Khach_Hang']) ?></strong>
                            <div style="font-size:11.5px;color:#64748b"><?= e($em) ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700;color:#0f172a"><?= e($rv['Ten_Khach_San']) ?></div>
                            <div style="font-size:11.5px;color:#64748b">
                                <?= $rmT !== '' ? e($rmT) : (!empty($rv['Ma_Don_Dat_Phong']) ? 'Đơn ' . e($rv['Ma_Don_Dat_Phong']) : 'Lưu trú tại KS') ?>
                            </div>
                        </td>
                        <td style="white-space:nowrap;font-weight:800;color:#f59e0b">
                            <?= (int)$rv['So_Diem'] ?> / <?= $rvScale ?> <i class="fa-solid fa-star"></i>
                        </td>
                        <td style="max-width:360px">
                            <?php if (!empty($rv['Tieu_De'])): ?>
                                <div style="font-weight:700;color:#0f172a;margin-bottom:2px"><?= e($rv['Tieu_De']) ?></div>
                            <?php endif; ?>
                            <div style="font-size:12.6px;color:#475569"><?= e(mb_substr((string)$rv['Noi_Dung'], 0, 120, 'UTF-8')) ?><?= mb_strlen((string)$rv['Noi_Dung'], 'UTF-8') > 120 ? '…' : '' ?></div>
                        </td>
                        <td style="white-space:nowrap;font-size:12px;color:#64748b"><?= e($formattedDate) ?></td>
                        <td style="text-align:right">
                            <button type="button" class="ha-btn ha-btn--sm ha-btn--cyan"
                                    onclick='openReviewDetail(<?= json_encode($payload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>
                                <i class="fa-regular fa-eye"></i> Chi tiết
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($revTotalPages > 1): ?>
        <div class="ha-pagination">
            <div>Hiển thị <?= count($pagedReviews) ?> / <?= $revTotalRows ?> đánh giá (Trang <?= $revCurPage ?>/<?= $revTotalPages ?>)</div>
            <div class="ha-page-links">
                <?php for ($pg = 1; $pg <= $revTotalPages; $pg++):
                    $qs = $_GET;
                    $qs['page'] = $pg;
                ?>
                <a href="<?= BASE_URL ?>admin/danh-gia/?<?= e(http_build_query($qs)) ?>" class="ha-page-link <?= $pg === $revCurPage ? 'is-active' : '' ?>"><?= $pg ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Review Detail Modal -->
    <div class="ha-modal-backdrop" id="haReviewModal" role="dialog" aria-modal="true">
        <div class="ha-modal">
            <div class="ha-modal-head">
                <h3 id="rmTitle">Chi tiết đánh giá</h3>
                <button type="button" class="ha-modal-close" data-ha-modal-close="haReviewModal">&times;</button>
            </div>
            <div class="ha-modal-body" id="rmBody" style="font-size:13.5px;color:#334155;line-height:1.6"></div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft" data-ha-modal-close="haReviewModal">Đóng</button>
            </div>
        </div>
    </div>
    <script>
    function openReviewDetail(d) {
        var sc = d.scale || (Number(d.score) > 5 ? 10 : 5);
        document.getElementById('rmTitle').textContent = 'Đánh giá #' + d.id + ' · ' + d.score + '/' + sc + ' ★';
        var html = '<div class="ha-field-grid-2" style="margin-bottom:12px">' +
            '<div class="ha-field-box"><div class="ha-field-lbl">Khách hàng</div><div class="ha-field-val">' + escH(d.guest) + '</div><div style="font-size:12px;color:#64748b">' + escH(d.email) + '</div></div>' +
            '<div class="ha-field-box"><div class="ha-field-lbl">Khách sạn &amp; Phòng</div><div class="ha-field-val">' + escH(d.hotel) + '</div><div style="font-size:12px;color:#64748b">' + escH(d.room) + ' · Đơn ' + escH(d.booking) + '</div></div>' +
            '</div>' +
            '<div class="ha-field-box"><div class="ha-field-lbl">Nội dung nhận xét (' + escH(d.date) + ')</div>' +
            (d.title ? '<div style="font-weight:800;margin-bottom:4px">' + escH(d.title) + '</div>' : '') +
            '<div>' + escH(d.body) + '</div></div>';
        document.getElementById('rmBody').innerHTML = html;
        window.haOpenModal('haReviewModal');
    }
    function escH(s) {
        return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    </script>
</div>
