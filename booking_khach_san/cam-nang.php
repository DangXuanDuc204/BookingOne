<?php
/**
 * cam-nang.php — Trang đọc & khám phá Cẩm nang du lịch BookingOne (chỉ hiển thị bài đã xuất bản).
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/travel-guide-functions.php';

$db   = (new Database())->getConnection();
$cats = getTravelGuideCategories();

$slug = trim((string)($_GET['slug'] ?? ''));
$cat  = trim((string)($_GET['chuyen_muc'] ?? ''));

$article = $slug !== '' ? getPublishedTravelGuideBySlug($db, $slug) : null;
if ($slug !== '' && !$article) {
    http_response_code(404);
}

$articles = $article
    ? array_values(array_filter(getPublishedTravelGuides($db, '', 6), fn($a) => (int)$a['Ma_Bai_Viet'] !== (int)$article['Ma_Bai_Viet']))
    : getPublishedTravelGuides($db, $cat, 24);

$pageTitle = $article ? $article['Tieu_De'] : 'Cẩm nang du lịch – Kinh nghiệm đặt phòng';
$pageDesc  = $article ? $article['Tom_Tat'] : 'Tổng hợp kinh nghiệm chọn điểm đến, chọn hạng phòng và mẹo đặt phòng khách sạn trên BookingOne.';

include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/navbar.php';
?>
<main id="mainContent" style="background:#f8fafc;min-height:75vh;padding:28px 0 56px">
<div class="container">
    <?php if ($slug !== '' && !$article): ?>
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:40px;text-align:center">
            <h1 style="margin:0 0 8px;font-size:22px">Không tìm thấy bài viết</h1>
            <p style="color:#475569;margin-bottom:16px">Bài viết không tồn tại hoặc đang ở trạng thái bản nháp.</p>
            <a href="<?= BASE_URL ?>cam-nang.php" class="btn btn-primary">Xem tất cả cẩm nang</a>
        </div>
    <?php elseif ($article):
        $catInfo = $cats[$article['Chuyen_Muc']] ?? ['label' => 'Cẩm nang', 'icon' => 'fa-book-open'];
        $imgUrl = imageUrlKhachSan($article['Anh_Dai_Dien'], $article['Tieu_De'], '', 'Khách sạn');
    ?>
        <nav style="font-size:13px;color:#475569;margin-bottom:14px">
            <a href="<?= BASE_URL ?>" style="color:#0194f3;text-decoration:none">Trang chủ</a>
            <span> / </span>
            <a href="<?= BASE_URL ?>cam-nang.php" style="color:#0194f3;text-decoration:none">Cẩm nang du lịch</a>
            <span> / </span>
            <span><?= e($catInfo['label']) ?></span>
        </nav>

        <article style="background:#fff;border:1px solid #e2e8f0;border-radius:18px;overflow:hidden;max-width:880px;margin:0 auto 32px;box-shadow:0 8px 24px rgba(15,23,42,.06)">
            <img src="<?= e($imgUrl) ?>" alt="<?= e($article['Tieu_De']) ?>" loading="eager" fetchpriority="high" decoding="async" width="1200" height="675" style="width:100%;max-height:380px;object-fit:cover;display:block">
            <div style="padding:28px 32px">
                <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:10px;font-size:13px;color:#475569">
                    <span style="background:#e8f5fe;color:#0264c8;font-weight:700;padding:4px 10px;border-radius:999px">
                        <i class="fa-solid <?= e($catInfo['icon']) ?>"></i> <?= e($catInfo['label']) ?>
                    </span>
                    <span><i class="fa-regular fa-calendar"></i> <?= !empty($article['Ngay_Xuat_Ban']) ? e(date('d/m/Y', strtotime((string)$article['Ngay_Xuat_Ban']))) : '—' ?></span>
                    <span><i class="fa-solid fa-pen-nib"></i> <?= e($article['Nguon_Bai_Viet']) ?></span>
                </div>
                <h1 style="margin:0 0 12px;font-size:clamp(22px,2.8vw,30px);line-height:1.3;color:#0f172a"><?= e($article['Tieu_De']) ?></h1>
                <p style="font-size:16px;color:#334155;font-weight:600;line-height:1.6;margin:0 0 18px;padding-bottom:16px;border-bottom:1px solid #e2e8f0">
                    <?= e($article['Tom_Tat']) ?>
                </p>
                <div style="font-size:15.5px;line-height:1.78;color:#1e293b">
                    <?= boSanitizeTravelGuideHtml((string)$article['Noi_Dung']) ?>
                </div>
            </div>
        </article>

        <?php if (!empty($articles)): ?>
        <div style="max-width:880px;margin:0 auto">
            <h2 style="font-size:18px;font-weight:800;margin:0 0 14px;color:#0f172a">Bài viết liên quan</h2>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px">
                <?php foreach (array_slice($articles, 0, 3) as $rel):
                    $rImg = imageUrlKhachSan($rel['Anh_Dai_Dien'], $rel['Tieu_De'], '', 'Khách sạn');
                ?>
                <a href="<?= BASE_URL ?>cam-nang.php?slug=<?= urlencode($rel['Slug']) ?>"
                   style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;text-decoration:none;color:inherit;display:flex;flex-direction:column">
                    <img src="<?= e($rImg) ?>" alt="<?= e($rel['Tieu_De']) ?>" loading="lazy" decoding="async" width="600" height="360" style="width:100%;height:145px;object-fit:cover">
                    <div style="padding:12px 14px">
                        <div style="font-size:11.5px;color:#475569;margin-bottom:4px"><?= !empty($rel['Ngay_Xuat_Ban']) ? e(date('d/m/Y', strtotime((string)$rel['Ngay_Xuat_Ban']))) : '—' ?></div>
                        <h3 style="margin:0;font-size:14.5px;font-weight:700;color:#0f172a;line-height:1.4"><?= e($rel['Tieu_De']) ?></h3>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php else: ?>
        <div style="margin-bottom:20px">
            <h1 style="margin:0 0 6px;font-size:26px;font-weight:800;color:#0f172a">Cẩm nang du lịch &amp; Kinh nghiệm đặt phòng</h1>
            <p style="margin:0;color:#475569;font-size:14.5px">Bài viết chia sẻ kinh nghiệm thực tế từ đội ngũ BookingOne</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px">
            <a href="<?= BASE_URL ?>cam-nang.php" class="btn btn-sm <?= $cat === '' ? 'btn-primary' : 'btn-outline-primary' ?>" style="text-decoration:none">Tất cả</a>
            <?php foreach ($cats as $ck => $cv): ?>
            <a href="<?= BASE_URL ?>cam-nang.php?chuyen_muc=<?= urlencode($ck) ?>" class="btn btn-sm <?= $cat === $ck ? 'btn-primary' : 'btn-outline-primary' ?>" style="text-decoration:none">
                <i class="fa-solid <?= e($cv['icon']) ?>"></i> <?= e($cv['label']) ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php if (empty($articles)): ?>
            <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:30px;text-align:center;color:#475569">Chưa có bài viết đã xuất bản trong chuyên mục này.</div>
        <?php else: ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:18px">
                <?php foreach ($articles as $a):
                    $aCat = $cats[$a['Chuyen_Muc']] ?? ['label' => 'Cẩm nang', 'icon' => 'fa-book'];
                    $aImg = imageUrlKhachSan($a['Anh_Dai_Dien'], $a['Tieu_De'], '', 'Khách sạn');
                ?>
                <a href="<?= BASE_URL ?>cam-nang.php?slug=<?= urlencode($a['Slug']) ?>"
                   style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;text-decoration:none;color:inherit;display:flex;flex-direction:column;box-shadow:0 4px 12px rgba(15,23,42,.04)">
                    <img src="<?= e($aImg) ?>" alt="<?= e($a['Tieu_De']) ?>" loading="lazy" decoding="async" width="600" height="360" style="width:100%;height:175px;object-fit:cover">
                    <div style="padding:14px 16px;flex:1;display:flex;flex-direction:column">
                        <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.5px;color:#475569;margin-bottom:6px">
                            <span style="color:#0264c8;font-weight:700"><?= e($aCat['label']) ?></span>
                            <span><?= !empty($a['Ngay_Xuat_Ban']) ? e(date('d/m/Y', strtotime((string)$a['Ngay_Xuat_Ban']))) : '—' ?></span>
                        </div>
                        <h2 style="margin:0 0 6px;font-size:16px;font-weight:700;color:#0f172a;line-height:1.4"><?= e($a['Tieu_De']) ?></h2>
                        <p style="margin:0;font-size:13.5px;color:#475569;line-height:1.5"><?= e($a['Tom_Tat']) ?></p>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
</main>
<?php include __DIR__ . '/includes/footer.php'; ?>
