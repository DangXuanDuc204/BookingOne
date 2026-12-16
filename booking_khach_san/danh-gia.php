<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/datetime-functions.php';
require_once __DIR__ . '/includes/rating-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// Nhận booking_id từ GET (hỗ trợ cả ?id= và ?booking_id=)
$bid = (int)($_GET['booking_id'] ?? $_GET['id'] ?? 0);

if ($bid <= 0) {
    header('Location: ' . BASE_URL . 'dat-phong-cua-toi.php'); exit;
}

// Lấy đơn – bắt buộc thuộc user hiện tại
$stmt = $db->prepare("
    SELECT dp.*, k.Ten_Khach_San, k.Ma_Khach_San AS KS_Id, k.So_Sao,
           tt.Ten_Tinh_Thanh,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS,
           (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
            FROM DATPHONG_PHONG dpp
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
            WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Ten_Phong
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid
    LIMIT 1
");
$stmt->execute([':id' => $bid, ':uid' => $uid]);
$dp = $stmt->fetch();

// Kiểm tra điều kiện đánh giá sau lưu trú theo chuẩn BC164 (da_tra_phong + owner match + 1 đánh giá/đơn)
$daDanhGia = null;
$canReview = false;
if ($dp) {
    $eligCheck = boEvaluateBookingReviewEligibility($db, $bid, $uid, false);
    $daDanhGia = $eligCheck['existing_review'] ?? null;
    $canReview = !empty($eligCheck['eligible']);
}

$bookingStatusLabels = [
    'cho_xac_nhan'  => 'Chờ xác nhận',
    'da_xac_nhan'   => 'Đã xác nhận (chưa hoàn tất lưu trú)',
    'da_nhan_phong' => 'Đang lưu trú (chưa trả phòng)',
    'da_tra_phong'  => 'Đã trả phòng (hoàn tất lưu trú)',
    'da_huy'        => 'Đã hủy',
];

// Lỗi từ redirect
$errorMsg = '';
switch ($_GET['error'] ?? '') {
    case 'not_completed': $errorMsg = 'Chỉ khách hàng đã hoàn tất trả phòng mới có thể gửi đánh giá.'; break;
    case 'already':       $errorMsg = 'Đơn đặt phòng này đã có đánh giá trước đó (tối đa 1 đánh giá/đơn).'; break;
    case 'failed':        $errorMsg = 'Gửi đánh giá thất bại. Vui lòng thử lại.'; break;
    case 'invalid':       $errorMsg = 'Thông tin đánh giá không hợp lệ.'; break;
}

$pageTitle = 'Đánh giá khách sạn – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>

<div class="review-page">
<div class="review-container">

    <!-- Breadcrumb -->
    <nav class="booking-breadcrumb">
        <a href="<?= BASE_URL ?>">Trang chủ</a>
        <i class="fa-solid fa-chevron-right fa-xs"></i>
        <a href="<?= BASE_URL ?>dat-phong-cua-toi.php">Đặt phòng của tôi</a>
        <i class="fa-solid fa-chevron-right fa-xs"></i>
        <span>Đánh giá khách sạn</span>
    </nav>

    <h1 class="review-page-title">
        <i class="fa-solid fa-star"></i> Đánh giá khách sạn
    </h1>

    <?php if ($errorMsg): ?>
    <div class="alert-error" style="margin-bottom:16px">
        <i class="fa-solid fa-circle-exclamation"></i> <?= e($errorMsg) ?>
    </div>
    <?php endif; ?>

    <?php if (!$dp): ?>
    <!-- Không tìm thấy đơn -->
    <div class="review-form-card">
        <div class="user-empty">
            <i class="fa-solid fa-ban"></i>
            <p>Không tìm thấy đơn đặt phòng.</p>
            <a href="<?= BASE_URL ?>dat-phong-cua-toi.php" class="btn btn-primary">
                <i class="fa-solid fa-arrow-left"></i> Đặt phòng của tôi
            </a>
        </div>
    </div>

    <?php elseif ($daDanhGia): ?>
    <!-- Đã đánh giá rồi -->
    <div class="review-hotel-summary">
        <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], $dp['Ten_Tinh_Thanh']) ?>"
             alt="<?= e($dp['Ten_Khach_San']) ?>" class="rhs-img">
        <div class="rhs-info">
            <h2><?= e($dp['Ten_Khach_San']) ?></h2>
            <p><i class="fa-solid fa-location-dot"></i> <?= e($dp['Ten_Tinh_Thanh']) ?></p>
            <p><i class="fa-regular fa-calendar"></i> <?= dateVN($dp['Ngay_Nhan_Phong']) ?> → <?= dateVN($dp['Ngay_Tra_Phong']) ?></p>
            <?php if (!empty($dp['Ten_Phong'])): ?>
            <p><i class="fa-solid fa-door-open"></i> <?= e($dp['Ten_Phong']) ?></p>
            <?php endif; ?>
        </div>
    </div>
    <div class="review-form-card">
        <div class="review-done-state">
            <div class="review-done-icon"><i class="fa-solid fa-circle-check"></i></div>
            <h3>Bạn đã đánh giá khách sạn này</h3>
            <div class="review-done-detail">
                <div class="review-done-score">
                    <span class="rds-num"><?= (int)$daDanhGia['So_Diem'] ?></span>
                    <span class="rds-label">/ <?= boDetectReviewScale($daDanhGia) ?></span>
                </div>
                <div class="review-done-text">
                    <?php if (($daDanhGia['Trang_Thai'] ?? '') === 'hidden' && ($dp['Trang_Thai_Dat_Phong'] ?? '') !== 'da_tra_phong'): ?>
                    <p style="margin:0 0 6px;padding:6px 10px;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:12.5px">
                        <i class="fa-solid fa-shield-halved"></i> Bản ghi đánh giá này đang được cách ly khỏi điểm công khai vì đơn đặt phòng chưa hoàn tất trả phòng.
                    </p>
                    <?php endif; ?>
                    <?php if (!empty($daDanhGia['Tieu_De'])): ?>
                    <strong><?= e($daDanhGia['Tieu_De']) ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($daDanhGia['Noi_Dung'])): ?>
                    <p><?= e($daDanhGia['Noi_Dung']) ?></p>
                    <?php endif; ?>
                    <span class="review-done-date"><i class="fa-regular fa-clock"></i> <?= dateVN($daDanhGia['Ngay_Tao']) ?></span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bid ?>" class="btn btn-outline-primary">
                <i class="fa-solid fa-arrow-left"></i> Quay lại chi tiết đơn
            </a>
        </div>
    </div>

    <?php elseif (!$canReview): ?>
    <!-- Chưa đủ điều kiện -->
    <div class="review-form-card">
        <div class="user-empty">
            <i class="fa-solid fa-clock"></i>
            <p><strong>Bạn chỉ có thể đánh giá sau khi đã hoàn tất lưu trú.</strong></p>
            <p style="font-size:13px;color:#94a3b8">
                Trạng thái hiện tại: <em><?= e($bookingStatusLabels[$dp['Trang_Thai_Dat_Phong']] ?? $dp['Trang_Thai_Dat_Phong']) ?></em>
            </p>
            <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bid ?>" class="btn btn-outline-primary">
                <i class="fa-solid fa-arrow-left"></i> Quay lại chi tiết đơn
            </a>
        </div>
    </div>

    <?php else: ?>
    <!-- Form đánh giá -->

    <!-- Thông tin khách sạn -->
    <div class="review-hotel-summary">
        <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], $dp['Ten_Tinh_Thanh']) ?>"
             alt="<?= e($dp['Ten_Khach_San']) ?>" class="rhs-img">
        <div class="rhs-info">
            <h2><?= e($dp['Ten_Khach_San']) ?></h2>
            <p><i class="fa-solid fa-location-dot"></i> <?= e($dp['Ten_Tinh_Thanh']) ?></p>
            <p><i class="fa-solid fa-hashtag"></i> <?= e($dp['Ma_Don_Dat_Phong']) ?></p>
            <p><i class="fa-regular fa-calendar"></i> <?= dateVN($dp['Ngay_Nhan_Phong']) ?> → <?= dateVN($dp['Ngay_Tra_Phong']) ?></p>
            <?php if (!empty($dp['Ten_Phong'])): ?>
            <p><i class="fa-solid fa-door-open"></i> <?= e($dp['Ten_Phong']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="review-form-card">
        <h2 class="review-form-title">
            <i class="fa-solid fa-pen-to-square"></i> Chia sẻ trải nghiệm của bạn
        </h2>
        <p class="review-form-sub">Đánh giá của bạn giúp những khách hàng khác có lựa chọn tốt hơn.</p>

        <form method="POST" action="<?= BASE_URL ?>xu-ly-danh-gia.php" id="reviewForm">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="booking_id" value="<?= $bid ?>">
            <input type="hidden" name="hotel_id"   value="<?= (int)$dp['KS_Id'] ?>">
            <input type="hidden" name="rating"     id="ratingInput" value="10">

            <!-- Chọn điểm -->
            <div class="review-field">
                <label class="review-label">Điểm đánh giá <span class="req">*</span></label>
                <div class="rating-selector" id="ratingSelector">
                    <?php for ($i = 1; $i <= 10; $i++): ?>
                    <button type="button"
                            class="rating-option <?= $i === 10 ? 'active' : '' ?>"
                            data-val="<?= $i ?>">
                        <?= $i ?>
                    </button>
                    <?php endfor; ?>
                </div>
                <div class="rating-label-text" id="ratingLabelText">Xuất sắc</div>
            </div>

            <style>
                .rv-chip-wrap {
                    display: flex;
                    flex-wrap: wrap;
                    gap: 8px;
                    margin: 8px 0 10px;
                }
                .rv-chip {
                    display: inline-flex;
                    align-items: center;
                    gap: 5px;
                    padding: 6px 12px;
                    border-radius: 999px;
                    border: 1px solid #cbd5e1;
                    background: #f8fafc;
                    color: #334155;
                    font-size: 12.6px;
                    font-weight: 600;
                    cursor: pointer;
                    transition: all 0.15s ease;
                }
                .rv-chip:hover {
                    border-color: #0284c7;
                    background: #eff6ff;
                    color: #0369a1;
                }
                .rv-chip.is-selected {
                    border-color: #0284c7;
                    background: #0284c7;
                    color: #ffffff;
                    box-shadow: 0 3px 10px -3px rgba(2, 132, 199, 0.45);
                }
                .rv-chip-hint {
                    font-size: 12px;
                    color: #64748b;
                    margin-top: 2px;
                }
            </style>

            <!-- Tiêu đề (Chọn nhanh + Tự ghi) -->
            <div class="review-field">
                <label class="review-label" for="rv_title">Tiêu đề <span class="req">*</span></label>
                <div class="rv-chip-hint">Chọn nhanh gợi ý hoặc tự nhập tiêu đề của bạn:</div>
                <div class="rv-chip-wrap" id="rvTitleChips">
                    <?php foreach ([
                        'Trải nghiệm tuyệt vời, rất đáng tiền!',
                        'Phòng sạch sẽ, vị trí trung tâm',
                        'Nhân viên nhiệt tình, phục vụ chuyên nghiệp',
                        'Phù hợp cho kỳ nghỉ dưỡng & gia đình',
                        'Sẽ quay lại vào lần tới',
                    ] as $_qt): ?>
                    <button type="button" class="rv-chip" data-title-chip="<?= e($_qt) ?>">
                        <i class="fa-solid fa-sparkles" style="font-size:11px"></i> <?= e($_qt) ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <div class="auth-input-wrap">
                    <i class="fa-solid fa-pen"></i>
                    <input type="text" id="rv_title" name="title"
                           placeholder="Tóm tắt trải nghiệm của bạn (có thể chọn nhanh phía trên hoặc tự nhập)"
                           maxlength="200" required
                           value="<?= e($_GET['title'] ?? '') ?>">
                </div>
            </div>

            <!-- Nội dung (Chọn nhiều ý + Tự ghi thêm) -->
            <div class="review-field">
                <label class="review-label" for="rv_content">Nội dung đánh giá <span class="req">*</span></label>
                <div class="rv-chip-hint">Chạm chọn nhiều điểm nổi bật (tự động điền vào khung bên dưới) và tự ghi thêm cảm nhận:</div>
                <div class="rv-chip-wrap" id="rvContentChips">
                    <?php foreach ([
                        'Phòng sạch sẽ, thoáng mát',
                        'Nhân viên thân thiện, check-in nhanh gọn',
                        'Vị trí trung tâm, rất dễ di chuyển',
                        'Giường êm ái, cách âm tốt',
                        'Bữa sáng ngon, đa dạng món',
                        'View đẹp, đúng như hình ảnh',
                        'Tiện nghi đầy đủ, Wifi mạnh',
                        'Giá cả hợp lý, dịch vụ chu đáo',
                    ] as $_qc): ?>
                    <button type="button" class="rv-chip" data-content-chip="<?= e($_qc) ?>">
                        <i class="fa-solid fa-plus" style="font-size:10.5px"></i> <?= e($_qc) ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <textarea id="rv_content" name="content"
                          class="review-textarea"
                          rows="5"
                          placeholder="Chọn nhanh các nhận xét phía trên hoặc tự viết cảm nhận chi tiết của bạn về phòng ốc, dịch vụ, vị trí..."
                          required><?= e($_GET['content'] ?? '') ?></textarea>
            </div>

            <!-- Xác nhận -->
            <div class="review-field">
                <label class="review-confirm-label">
                    <input type="checkbox" name="confirm_review" value="1" required>
                    <span>Tôi xác nhận đánh giá này dựa trên trải nghiệm lưu trú thực tế của tôi tại khách sạn.</span>
                </label>
            </div>

            <!-- Nút -->
            <div class="review-actions">
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bid ?>"
                   class="btn btn-outline-primary">
                    <i class="fa-solid fa-arrow-left"></i> Hủy
                </a>
                <button type="submit" class="review-submit-btn">
                    <i class="fa-solid fa-paper-plane"></i> Gửi đánh giá
                </button>
            </div>
        </form>
    </div>

    <?php endif; ?>

</div><!-- /.review-container -->
</div><!-- /.review-page -->

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
var ratingLabels = {
    1:'Rất tệ', 2:'Tệ', 3:'Kém', 4:'Dưới trung bình', 5:'Trung bình',
    6:'Khá', 7:'Tốt', 8:'Rất tốt', 9:'Tuyệt vời', 10:'Xuất sắc'
};
function setRating(val) {
    document.getElementById('ratingInput').value = val;
    document.querySelectorAll('.rating-option').forEach(function(btn) {
        btn.classList.toggle('active', parseInt(btn.dataset.val) <= val);
    });
    document.getElementById('ratingLabelText').textContent = ratingLabels[val] || '';
}
document.querySelectorAll('.rating-option[data-val]').forEach(function(btn) {
    btn.addEventListener('click', function() {
        setRating(parseInt(btn.dataset.val || '10', 10) || 10);
    });
});

// Chọn nhanh tiêu đề (1 chạm điền vào ô Tiêu đề, vẫn cho tự sửa)
var titleInput = document.getElementById('rv_title');
document.querySelectorAll('[data-title-chip]').forEach(function(chip) {
    chip.addEventListener('click', function() {
        var val = chip.getAttribute('data-title-chip') || '';
        document.querySelectorAll('[data-title-chip]').forEach(function(c) {
            c.classList.toggle('is-selected', c === chip);
        });
        if (titleInput) {
            titleInput.value = val;
            titleInput.focus();
        }
    });
});

// Chọn nhiều nhận xét nhanh (tự nối / gỡ trong khung Nội dung, giữ nguyên phần người dùng tự viết)
var contentInput = document.getElementById('rv_content');
document.querySelectorAll('[data-content-chip]').forEach(function(chip) {
    chip.addEventListener('click', function() {
        var phrase = (chip.getAttribute('data-content-chip') || '').trim();
        if (!phrase || !contentInput) return;
        var isSel = chip.classList.toggle('is-selected');
        var ic = chip.querySelector('i');
        if (ic) ic.className = isSel ? 'fa-solid fa-check' : 'fa-solid fa-plus';

        var cur = contentInput.value.trim();
        var parts = cur ? cur.split(/\s*\.\s*/).map(function(s) { return s.trim(); }).filter(Boolean) : [];
        if (isSel) {
            if (parts.indexOf(phrase) === -1) parts.push(phrase);
        } else {
            parts = parts.filter(function(s) { return s !== phrase; });
        }
        contentInput.value = parts.length ? (parts.join('. ') + '.') : '';
    });
});
</script>

<?php include 'includes/footer.php'; ?>
