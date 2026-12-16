<?php
/**
 * admin/cam-nang/index.php
 * [BC159] Quản trị bài viết Cẩm nang du lịch (Admin v2 — CRUD + nháp/xuất bản + lọc/tìm kiếm).
 * - Operator & Admin Tổng: tạo mới, chỉnh sửa, chuyển nháp/xuất bản.
 * - Chỉ Admin Tổng (isAdmin()): xóa bài viết (Operator bị chặn HTTP 403 trong deleteTravelGuideAdmin).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/travel-guide-functions.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireOperatorOrAdmin();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$isAdm    = isAdmin();
$csrf     = generateCsrfToken();
$cats     = getTravelGuideCategories();

$actionSuccess = '';
$actionError   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $actionError = 'Mã bảo mật CSRF không hợp lệ.';
    } else {
        $act = trim((string)($_POST['action'] ?? 'save'));
        if ($act === 'delete') {
            $res = deleteTravelGuideAdmin($db, $userId, $userRole, (int)($_POST['ma_bai_viet'] ?? 0));
        } else {
            $res = saveTravelGuideAdmin($db, $userId, $userRole, $_POST, $_FILES);
        }
        if (!empty($res['success'])) {
            $rawMsg = (string)($res['message'] ?? 'Đã lưu thay đổi bài viết.');
            $actionSuccess = str_replace(['(xuat_ban)', '(nhap)'], ['(Đã xuất bản)', '(Bản nháp)'], $rawMsg);
        } else {
            if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                http_response_code((int)$res['http_status']);
            }
            $actionError = (string)($res['message'] ?? 'Không thể xử lý yêu cầu.');
        }
    }
}

$editId      = (int)($_GET['edit_id'] ?? 0);
$filterCat   = trim((string)($_GET['cat'] ?? ''));
$filterSt    = trim((string)($_GET['status'] ?? ''));
$searchQ     = trim((string)($_GET['q'] ?? ''));

$allArticles = getAllTravelGuidesForAdmin($db);
$editing     = null;
$cntPub      = 0;
$cntDraft    = 0;
$usedCats    = [];
foreach ($allArticles as $ar) {
    if ((int)$ar['Ma_Bai_Viet'] === $editId) {
        $editing = $ar;
    }
    if ((string)$ar['Trang_Thai'] === 'xuat_ban') {
        $cntPub++;
    } else {
        $cntDraft++;
    }
    if (!empty($ar['Chuyen_Muc'])) {
        $usedCats[(string)$ar['Chuyen_Muc']] = true;
    }
}

$articles = array_values(array_filter($allArticles, static function (array $a) use ($filterCat, $filterSt, $searchQ): bool {
    if ($filterCat !== '' && (string)$a['Chuyen_Muc'] !== $filterCat) {
        return false;
    }
    if (in_array($filterSt, ['xuat_ban', 'nhap'], true) && (string)$a['Trang_Thai'] !== $filterSt) {
        return false;
    }
    if ($searchQ !== '') {
        $needle = mb_strtolower($searchQ, 'UTF-8');
        $hay = mb_strtolower(implode(' ', [
            '#' . (int)$a['Ma_Bai_Viet'],
            (string)($a['Tieu_De'] ?? ''),
            (string)($a['Tom_Tat'] ?? ''),
            (string)($a['Nguon_Bai_Viet'] ?? ''),
        ]), 'UTF-8');
        if (mb_strpos($hay, $needle, 0, 'UTF-8') === false) {
            return false;
        }
    }
    return true;
}));

$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($userRole) : 'Vận hành';
$pageTitle = 'Quản lý Cẩm nang du lịch – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-book-open"></i> BIÊN TẬP CẨM NANG DU LỊCH</span>
            <h1>Quản lý Cẩm nang Du lịch</h1>
            <p>
                Tài khoản: <strong><?= e(currentUserName()) ?></strong> (<?= e($roleLabel) ?>) ·
                Chỉ bài viết ở trạng thái <strong>Đã xuất bản</strong> mới hiển thị công khai trên Trang chủ và mục Cẩm nang du lịch.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="ha-btn ha-btn--primary" id="btnOpenGuideEditor">
                <i class="fa-solid fa-plus"></i> Soạn bài viết mới
            </button>
            <a href="<?= BASE_URL ?>cam-nang.php" target="_blank" rel="noopener" class="ha-btn ha-btn--outline">
                <i class="fa-solid fa-arrow-up-right-from-square"></i> Xem trang Cẩm nang
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-arrow-left"></i> Về tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ 4 CHỈ SỐ TỔNG QUAN BÀI VIẾT ═══ -->
    <section class="adm-stat-strip-4">
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#64748b">Tổng số bài viết</div>
            <div style="font-size:26px;font-weight:900;color:#0f172a;margin:4px 0"><?= number_format(count($allArticles)) ?></div>
            <div style="font-size:12px;color:#64748b">Đang hiển thị theo lọc: <?= number_format(count($articles)) ?></div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#64748b">Đã xuất bản công khai</div>
            <div style="font-size:26px;font-weight:900;color:#0f172a;margin:4px 0"><?= number_format($cntPub) ?></div>
            <div style="font-size:12px;color:#64748b">Hiển thị trên Trang chủ &amp; Cẩm nang</div>
        </div>
        <div class="adm-stat-card <?= $cntDraft > 0 ? 'ha-kpi-accent--orange' : '' ?>">
            <div style="font-size:12px;font-weight:700;color:#64748b">Bản nháp nội bộ</div>
            <div style="font-size:26px;font-weight:900;color:#0f172a;margin:4px 0"><?= number_format($cntDraft) ?></div>
            <div style="font-size:12px;color:#64748b">Chờ hoàn thiện trước khi xuất bản</div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#64748b">Độ phủ chuyên mục</div>
            <div style="font-size:26px;font-weight:900;color:#0f172a;margin:4px 0"><?= count($usedCats) ?> / <?= count($cats) ?></div>
            <div style="font-size:12px;color:#64748b"><?= $isAdm ? 'Admin Tổng: Toàn quyền CRUD' : 'Vận hành: Tạo & biên tập (không xóa)' ?></div>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><?= e($actionSuccess) ?></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><?= e($actionError) ?></div><?php endif; ?>
    <?php endif; ?>

    <!-- ═══ MODAL POPUP SOẠN / CHỈNH SỬA BÀI VIẾT ═══ -->
    <?php $guideModalOpen = ($editing !== null || $actionError !== ''); ?>
    <div class="ha-bk-modal-backdrop <?= $guideModalOpen ? '' : 'is-hidden' ?>" id="admGuideEditorModal" role="dialog" aria-modal="true" aria-label="Biên tập bài viết Cẩm nang" data-is-editing="<?= $editing ? '1' : '0' ?>" data-close-url="<?= e(BASE_URL . 'admin/cam-nang/') ?>">
    <section class="ha-bk-modal-dialog ha-bk-modal-dialog--md" id="guideEditorCard">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">
                    <i class="fa-solid <?= $editing ? 'fa-pen-to-square' : 'fa-circle-plus' ?>" style="color:#2563eb"></i>
                    <?= $editing ? ('Chỉnh sửa bài viết #' . (int)$editing['Ma_Bai_Viet']) : 'Soạn bài viết Cẩm nang mới' ?>
                </h2>
                <p class="ha-card-sub">Hỗ trợ tải ảnh đại diện (JPG/PNG/WebP tối đa 5MB) hoặc chọn đường dẫn ảnh có sẵn trong hệ thống.</p>
            </div>
            <?php if ($editing): ?>
            <a href="<?= BASE_URL ?>admin/cam-nang/" class="ha-btn ha-btn--sm ha-btn--soft" title="Đóng (Esc)"><i class="fa-solid fa-xmark"></i> Đóng</a>
            <?php else: ?>
            <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" id="btnCloseGuideEditor" title="Đóng (Esc)"><i class="fa-solid fa-xmark"></i> Đóng</button>
            <?php endif; ?>
        </div>

        <form method="POST" enctype="multipart/form-data" style="display:grid;gap:12px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="ma_bai_viet" value="<?= (int)($editing['Ma_Bai_Viet'] ?? 0) ?>">

            <div>
                <label class="ha-label" for="cnTieuDe">Tiêu đề bài viết *</label>
                <input id="cnTieuDe" type="text" name="tieu_de" required class="ha-input" value="<?= e((string)($editing['Tieu_De'] ?? '')) ?>" placeholder="VD: Kinh nghiệm chọn khách sạn gần trung tâm khi đi công tác...">
            </div>

            <div class="ha-field-grid-2">
                <div>
                    <label class="ha-label" for="cnChuyenMuc">Chuyên mục</label>
                    <select id="cnChuyenMuc" name="chuyen_muc" class="ha-select">
                        <?php foreach ($cats as $ck => $cv): ?>
                        <option value="<?= e($ck) ?>" <?= ($editing['Chuyen_Muc'] ?? '') === $ck ? 'selected' : '' ?>><?= e($cv['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="cnTrangThai">Trạng thái xuất bản</label>
                    <select id="cnTrangThai" name="trang_thai" class="ha-select">
                        <option value="nhap" <?= ($editing['Trang_Thai'] ?? '') === 'nhap' ? 'selected' : '' ?>>Bản nháp (ẩn công khai)</option>
                        <option value="xuat_ban" <?= ($editing['Trang_Thai'] ?? 'xuat_ban') === 'xuat_ban' ? 'selected' : '' ?>>Xuất bản công khai</option>
                    </select>
                </div>
            </div>

            <div class="ha-field-grid-2">
                <div>
                    <label class="ha-label" for="cnAnhFile">Ảnh đại diện (Tải tệp JPG/PNG/WebP hoặc nhập đường dẫn)</label>
                    <input id="cnAnhFile" type="file" name="anh_dai_dien_file" accept=".jpg,.jpeg,.png,.webp" style="font-size:12.5px;margin-bottom:6px;display:block">
                    <label class="sr-only" for="cnAnhPath">Đường dẫn ảnh đại diện</label>
                    <input id="cnAnhPath" type="text" name="anh_dai_dien" class="ha-input" value="<?= e((string)($editing['Anh_Dai_Dien'] ?? 'assets/images/destinations/bc178_dest_hoi_an.jpg')) ?>">
                </div>
                <div>
                    <label class="ha-label" for="cnNgayXuatBan">Ngày xuất bản &amp; Nguồn biên tập</label>
                    <div style="display:grid;grid-template-columns:160px 1fr;gap:8px">
                        <input id="cnNgayXuatBan" type="date" name="ngay_xuat_ban" class="ha-input" value="<?= e((string)($editing['Ngay_Xuat_Ban'] ?? date('Y-m-d'))) ?>">
                        <label class="sr-only" for="cnNguon">Nguồn biên tập</label>
                        <input id="cnNguon" type="text" name="nguon_bai_viet" class="ha-input" value="<?= e((string)($editing['Nguon_Bai_Viet'] ?? 'Biên tập BookingOne')) ?>">
                    </div>
                </div>
            </div>

            <div>
                <label class="ha-label" for="cnTomTat">Tóm tắt ngắn *</label>
                <textarea id="cnTomTat" name="tom_tat" rows="2" required class="ha-textarea" placeholder="Mô tả ngắn gọn nội dung nổi bật của bài viết (hiển thị trên thẻ bài viết)..."><?= e((string)($editing['Tom_Tat'] ?? '')) ?></textarea>
            </div>

            <div>
                <label class="ha-label" for="cnNoiDung">Nội dung bài viết *</label>
                <textarea id="cnNoiDung" name="noi_dung" rows="5" required class="ha-textarea" placeholder="Nhập nội dung chi tiết bài viết..."><?= e((string)($editing['Noi_Dung'] ?? '')) ?></textarea>
            </div>

            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button type="submit" class="ha-btn ha-btn--primary">
                    <i class="fa-solid fa-floppy-disk"></i> <?= $editing ? 'Lưu cập nhật bài viết' : 'Đăng / Lưu bài viết' ?>
                </button>
                <?php if ($editing): ?>
                <a href="<?= BASE_URL ?>admin/cam-nang/" class="ha-btn ha-btn--soft">Hủy sửa</a>
                <?php else: ?>
                <button type="button" class="ha-btn ha-btn--soft" id="btnCancelGuideEditor">Hủy</button>
                <?php endif; ?>
            </div>
        </form>
    </section>
    </div>

    <!-- ═══ BỘ LỌC & DANH SÁCH BÀI VIẾT ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/cam-nang/" class="adm-filter-bar adm-filter-bar--4">
            <div class="adm-filter-field">
                <label class="ha-label" for="cnFilterQ">Tìm bài viết</label>
                <input id="cnFilterQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Tiêu đề, tóm tắt, nguồn...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="cnFilterCat">Chuyên mục</label>
                <select id="cnFilterCat" name="cat" class="ha-select">
                    <option value="">Tất cả chuyên mục</option>
                    <?php foreach ($cats as $ck => $cv): ?>
                    <option value="<?= e($ck) ?>" <?= $filterCat === $ck ? 'selected' : '' ?>><?= e($cv['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="cnFilterSt">Trạng thái</label>
                <select id="cnFilterSt" name="status" class="ha-select">
                    <option value="">Tất cả trạng thái</option>
                    <option value="xuat_ban" <?= $filterSt === 'xuat_ban' ? 'selected' : '' ?>>Đã xuất bản</option>
                    <option value="nhap" <?= $filterSt === 'nhap' ? 'selected' : '' ?>>Bản nháp</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/cam-nang/" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-list" style="color:#2563eb"></i> Danh sách bài viết Cẩm nang (<?= count($articles) ?>)</h2>
        </div>

        <?php if (empty($articles)): ?>
            <?= function_exists('admRenderEmptyState') ? admRenderEmptyState('Không có bài viết phù hợp', 'Thử thay đổi bộ lọc chuyên mục hoặc từ khóa tìm kiếm.', 'fa-book-open', 'Xem tất cả bài viết', BASE_URL . 'admin/cam-nang/') : '<div class="ha-empty"><p>Chưa có bài viết nào phù hợp.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Mã</th>
                        <th>Bài viết &amp; Ảnh bìa</th>
                        <th>Chuyên mục</th>
                        <th>Trạng thái</th>
                        <th>Ngày xuất bản</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($articles as $a):
                        $aid    = (int)$a['Ma_Bai_Viet'];
                        $catLbl = $cats[$a['Chuyen_Muc']]['label'] ?? 'Điểm đến';
                        $pubFmt = !empty($a['Ngay_Xuat_Ban'])
                            ? (function_exists('admFormatDate') ? admFormatDate((string)$a['Ngay_Xuat_Ban']) : date('d/m/Y', strtotime((string)$a['Ngay_Xuat_Ban'])))
                            : 'Chưa đặt ngày';
                        $imgRel = ltrim((string)($a['Anh_Dai_Dien'] ?? ''), '/');
                        $imgOk  = ($imgRel !== '' && is_file(__DIR__ . '/../../' . $imgRel));
                    ?>
                    <tr>
                        <td class="adm-nowrap"><span class="adm-code-pill">#<?= $aid ?></span></td>
                        <td>
                            <div style="display:flex;align-items:center;gap:10px">
                                <?php if ($imgOk): ?>
                                <img src="<?= BASE_URL . $imgRel ?>" alt="<?= e((string)$a['Tieu_De']) ?>"
                                     style="width:54px;height:38px;object-fit:cover;border-radius:7px;flex-shrink:0;border:1px solid #e2e8f0">
                                <?php else: ?>
                                <div class="adm-thumb-empty" style="width:54px;height:38px;font-size:12px"><i class="fa-solid fa-book-open"></i></div>
                                <?php endif; ?>
                                <div style="min-width:0">
                                    <strong style="color:#0f172a;display:block"><?= e((string)$a['Tieu_De']) ?></strong>
                                    <div style="font-size:11.6px;color:#64748b"><?= e((string)($a['Nguon_Bai_Viet'] ?: 'Biên tập BookingOne')) ?></div>
                                </div>
                            </div>
                        </td>
                        <td><span class="ha-badge ha-badge--blue"><?= e($catLbl) ?></span></td>
                        <td><?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('guide', (string)$a['Trang_Thai']) : '<span class="ha-badge ha-badge--green">' . ($a['Trang_Thai'] === 'xuat_ban' ? 'Đã xuất bản' : 'Bản nháp') . '</span>' ?></td>
                        <td class="adm-nowrap"><?= e($pubFmt) ?></td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <a href="?edit_id=<?= $aid ?>#guideEditorCard" class="ha-btn ha-btn--sm ha-btn--outline">Sửa</a>
                                <?php if ((string)$a['Trang_Thai'] === 'xuat_ban'): ?>
                                <a href="<?= BASE_URL ?>cam-nang.php?slug=<?= urlencode((string)$a['Slug']) ?>" target="_blank" rel="noopener" class="ha-btn ha-btn--sm ha-btn--soft-blue">Xem</a>
                                <?php endif; ?>
                                <?php if ($isAdm): ?>
                                <form method="POST" style="display:inline;margin:0"
                                      data-adm-confirm="Bạn có chắc chắn muốn xóa vĩnh viễn bài viết #<?= $aid ?>?"
                                      data-adm-confirm-title="Xác nhận xóa bài viết"
                                      data-adm-confirm-tone="danger">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="ma_bai_viet" value="<?= $aid ?>">
                                    <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">Xóa</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var modal = document.getElementById('admGuideEditorModal');
    var btnOpen = document.getElementById('btnOpenGuideEditor');
    var btnClose = document.getElementById('btnCloseGuideEditor');
    var btnCancel = document.getElementById('btnCancelGuideEditor');
    if (!modal) return;
    var isEditing = modal.getAttribute('data-is-editing') === '1';
    var closeUrl = modal.getAttribute('data-close-url') || '';

    function closeModal() {
        if (isEditing && closeUrl) {
            window.location.href = closeUrl;
            return;
        }
        modal.classList.add('is-hidden');
        document.body.style.overflow = '';
    }
    function openModal() {
        modal.classList.remove('is-hidden');
        document.body.style.overflow = 'hidden';
    }

    if (!modal.classList.contains('is-hidden')) {
        document.body.style.overflow = 'hidden';
    }
    if (btnOpen) btnOpen.addEventListener('click', openModal);
    if (btnClose) btnClose.addEventListener('click', closeModal);
    if (btnCancel) btnCancel.addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) {
        if (e.target === modal) closeModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.classList.contains('is-hidden')) closeModal();
    });
})();
</script>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
