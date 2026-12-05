<?php
/**
 * admin/kiem-duyet-anh/index.php
 * [BC159] Kiểm duyệt ảnh khách sạn nội bộ (Admin v2).
 * - Hiển thị tên khách sạn, ảnh hiện tại, ảnh đề xuất, URL nguồn, lý do chọn/loại.
 * - Nút Duyệt / Từ chối / Đưa về chờ duyệt từng mục (lưu manifest JSON), khóa mục đã áp dụng (HTTP 409).
 * - Xem trước SQL & chỉ áp dụng SQL cho mục đã duyệt chưa áp dụng.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireOperatorOrAdmin();

$db           = (new Database())->getConnection();
$reviewerId   = currentUserId();
$reviewerRole = currentUserRole();
$csrf         = generateCsrfToken();

$envManifest  = trim((string)(getenv('BOOKINGONE_IMAGE_MANIFEST_PATH') ?: ''));
$manifestPath = $envManifest !== '' ? $envManifest : (__DIR__ . '/../../assets/images/IMAGE_MANIFEST_R78_1.json');
$manifest     = [];
if (is_file($manifestPath)) {
    $decoded = json_decode((string)file_get_contents($manifestPath), true);
    if (is_array($decoded)) {
        $manifest = $decoded;
    }
}

$proposals   = $manifest['proposals'] ?? [];
$actionMsg   = '';
$actionErr   = '';
$previewSqls = [];

$stLabelMap = [
    'pending'  => 'Chờ duyệt',
    'approved' => 'Đã duyệt',
    'rejected' => 'Từ chối',
    'applied'  => 'Đã áp dụng CSDL',
];
$opLabelMap = [
    'replace' => 'Thay thế ảnh',
    'delete'  => 'Loại bỏ ảnh sai',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $actionErr = 'Mã bảo mật CSRF không hợp lệ.';
    } else {
        $act = trim((string)($_POST['action'] ?? ''));
        $pid = trim((string)($_POST['proposal_id'] ?? ''));

        if (in_array($act, ['approve', 'reject', 'reset'], true) && $pid !== '') {
            $newSt = $act === 'approve' ? 'approved' : ($act === 'reject' ? 'rejected' : 'pending');
            $found = false;
            $lockedApplied = false;
            foreach ($proposals as &$p) {
                if (($p['id'] ?? '') === $pid) {
                    $found = true;
                    if (!empty($p['applied'])) {
                        $lockedApplied = true;
                        break;
                    }
                    $p['review_status'] = $newSt;
                    $p['reviewed_by']   = $reviewerId;
                    $p['reviewed_at']   = date('Y-m-d H:i:s');
                    break;
                }
            }
            unset($p);
            if ($lockedApplied) {
                http_response_code(409);
                $actionErr = "Mục #{$pid} đã được áp dụng vào CSDL trước đó và đã khóa thao tác kiểm duyệt.";
            } elseif ($found) {
                $manifest['proposals'] = $proposals;
                file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                $actionMsg = "Đã cập nhật trạng thái mục #{$pid} sang \"" . ($stLabelMap[$newSt] ?? 'Đã cập nhật') . '".';
            } else {
                http_response_code(404);
                $actionErr = 'Không tìm thấy mục đề xuất ảnh.';
            }
        } elseif ($act === 'preview_sql') {
            foreach ($proposals as $p) {
                if (($p['review_status'] ?? 'pending') !== 'approved' || !empty($p['applied'])) {
                    continue;
                }
                $hid = (int)($p['hotel_id'] ?? 0);
                $aid = (int)($p['anh_id'] ?? 0);
                $op  = (string)($p['op'] ?? 'replace');
                $newPath = (string)($p['proposed_path'] ?? '');
                if ($op === 'replace' && $aid > 0 && $newPath !== '') {
                    $previewSqls[] = "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh = " . $db->quote($newPath) . " WHERE Ma_Anh = {$aid} AND Ma_Khach_San = {$hid};";
                } elseif ($op === 'delete' && $aid > 0) {
                    $previewSqls[] = "DELETE FROM ANH_KHACHSAN WHERE Ma_Anh = {$aid} AND Ma_Khach_San = {$hid};";
                }
            }
            if (empty($previewSqls)) {
                $actionErr = 'Chưa có mục nào ở trạng thái Đã duyệt (chưa áp dụng) để xem trước câu lệnh SQL.';
            }
        } elseif ($act === 'apply_sql') {
            $appliedCount = 0;
            try {
                $db->beginTransaction();
                $stUpd = $db->prepare('UPDATE ANH_KHACHSAN SET Duong_Dan_Anh = :p WHERE Ma_Anh = :aid AND Ma_Khach_San = :hid');
                $stDel = $db->prepare('DELETE FROM ANH_KHACHSAN WHERE Ma_Anh = :aid AND Ma_Khach_San = :hid');
                foreach ($proposals as &$p) {
                    if (($p['review_status'] ?? 'pending') !== 'approved' || !empty($p['applied'])) {
                        continue;
                    }
                    $hid = (int)($p['hotel_id'] ?? 0);
                    $aid = (int)($p['anh_id'] ?? 0);
                    $op  = (string)($p['op'] ?? 'replace');
                    if ($op === 'replace' && $aid > 0 && !empty($p['proposed_path'])) {
                        $stUpd->execute([':p' => $p['proposed_path'], ':aid' => $aid, ':hid' => $hid]);
                        $p['applied'] = true;
                        $appliedCount++;
                    } elseif ($op === 'delete' && $aid > 0) {
                        $stDel->execute([':aid' => $aid, ':hid' => $hid]);
                        $p['applied'] = true;
                        $appliedCount++;
                    }
                }
                unset($p);
                $db->commit();
                $manifest['proposals'] = $proposals;
                file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                $actionMsg = "Đã áp dụng SQL thành công cho {$appliedCount} ảnh đã duyệt.";
            } catch (Throwable $ex) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $actionErr = 'Lỗi khi áp dụng SQL: ' . $ex->getMessage();
            }
        }
    }
}

// Thống kê tổng quan bộ dữ liệu kiểm duyệt ảnh & thư viện ảnh CSDL
$imgCounts = ['total' => count($proposals), 'pending' => 0, 'approved_open' => 0, 'applied' => 0, 'rejected' => 0];
foreach ($proposals as $pr) {
    $ps = (string)($pr['review_status'] ?? 'pending');
    if (!empty($pr['applied'])) {
        $imgCounts['applied']++;
    } elseif ($ps === 'approved') {
        $imgCounts['approved_open']++;
    } elseif ($ps === 'rejected') {
        $imgCounts['rejected']++;
    } else {
        $imgCounts['pending']++;
    }
}
$dbHotelImgCount = 0;
$dbRoomImgCount  = 0;
try {
    $dbHotelImgCount = (int)$db->query('SELECT COUNT(*) FROM ANH_KHACHSAN')->fetchColumn();
    $dbRoomImgCount  = (int)$db->query('SELECT COUNT(*) FROM ANH_LOAI_PHONG')->fetchColumn();
} catch (Throwable $e) {
}

$filterStatus = trim((string)($_GET['status'] ?? 'all'));
if (!in_array($filterStatus, ['all', 'pending', 'approved', 'rejected', 'applied'], true)) {
    $filterStatus = 'all';
}
$filterOp = trim((string)($_GET['op'] ?? 'all'));
if (!in_array($filterOp, ['all', 'replace', 'delete'], true)) {
    $filterOp = 'all';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

$filtered = array_values(array_filter($proposals, static function (array $p) use ($filterStatus, $filterOp, $searchQ): bool {
    $st = (string)($p['review_status'] ?? 'pending');
    $isApp = !empty($p['applied']);
    if ($filterStatus === 'applied' && !$isApp) {
        return false;
    } elseif (in_array($filterStatus, ['pending', 'approved', 'rejected'], true) && $st !== $filterStatus) {
        return false;
    }
    $op = (string)($p['op'] ?? 'replace');
    if ($filterOp !== 'all' && $op !== $filterOp) {
        return false;
    }
    if ($searchQ !== '') {
        $needle = mb_strtolower($searchQ, 'UTF-8');
        $hay = mb_strtolower(implode(' ', [
            '#' . (int)($p['hotel_id'] ?? 0),
            (string)($p['hotel_name'] ?? ''),
            (string)($p['reason'] ?? ''),
            (string)($p['current_path'] ?? ''),
            (string)($p['proposed_path'] ?? ''),
        ]), 'UTF-8');
        if (mb_strpos($hay, $needle, 0, 'UTF-8') === false) {
            return false;
        }
    }
    return true;
}));

$perPage    = 12;
$totalRows  = count($filtered);
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$curPage    = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedItems = array_slice($filtered, ($curPage - 1) * $perPage, $perPage);

$queryBase = array_filter([
    'status' => $filterStatus !== 'all' ? $filterStatus : '',
    'op'     => $filterOp !== 'all' ? $filterOp : '',
    'q'      => $searchQ,
], static fn($v) => $v !== '');

$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($reviewerRole) : 'Vận hành';
$pageTitle = 'Kiểm duyệt ảnh khách sạn – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-images"></i> KIỂM DUYỆT HÌNH ẢNH NỘI BỘ</span>
            <h1>Kiểm duyệt Ảnh Khách sạn</h1>
            <p>
                Tài khoản: <strong><?= e(currentUserName()) ?></strong> (<?= e($roleLabel) ?>) ·
                Đối chiếu ảnh hiện tại, ảnh đề xuất, nguồn kiểm chứng và xem trước câu lệnh SQL trước khi cập nhật cơ sở dữ liệu.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <button type="submit" name="action" value="preview_sql" class="ha-btn ha-btn--outline">
                    <i class="fa-solid fa-code"></i> Xem trước SQL (<?= $imgCounts['approved_open'] ?>)
                </button>
                <button type="submit" name="action" value="apply_sql" class="ha-btn ha-btn--primary" <?= $imgCounts['approved_open'] === 0 ? 'disabled title="Không còn mục đã duyệt chưa áp dụng"' : '' ?>>
                    <i class="fa-solid fa-database"></i> Áp dụng SQL đã duyệt
                </button>
            </form>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-arrow-left"></i> Về tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ KPI TỔNG QUAN KIỂM DUYỆT ẢNH ═══ -->
    <section class="adm-stat-strip-4">
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#64748b">Tổng đề xuất trong hồ sơ</div>
            <div style="font-size:26px;font-weight:900;color:#0f172a;margin:4px 0"><?= number_format($imgCounts['total']) ?></div>
            <div style="font-size:12px;color:#64748b">Kho ảnh CSDL: <?= number_format($dbHotelImgCount) ?> ảnh KS · <?= number_format($dbRoomImgCount) ?> ảnh phòng</div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#b45309">Đang chờ duyệt</div>
            <div style="font-size:26px;font-weight:900;color:#d97706;margin:4px 0"><?= number_format($imgCounts['pending']) ?></div>
            <div style="font-size:12px;color:#64748b">Cần nhân viên đối chiếu thủ công</div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#1d4ed8">Đã duyệt · Chờ áp dụng SQL</div>
            <div style="font-size:26px;font-weight:900;color:#2563eb;margin:4px 0"><?= number_format($imgCounts['approved_open']) ?></div>
            <div style="font-size:12px;color:#64748b">Sẵn sàng xem trước &amp; áp dụng</div>
        </div>
        <div class="adm-stat-card">
            <div style="font-size:12px;font-weight:700;color:#15803d">Đã áp dụng vào CSDL</div>
            <div style="font-size:26px;font-weight:900;color:#16a34a;margin:4px 0"><?= number_format($imgCounts['applied']) ?></div>
            <div style="font-size:12px;color:#64748b">Đã khóa chỉnh sửa · Từ chối: <?= number_format($imgCounts['rejected']) ?></div>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionMsg, $actionErr) ?>
    <?php else: ?>
        <?php if ($actionMsg !== ''): ?><div class="ha-alert ha-alert--success"><?= e($actionMsg) ?></div><?php endif; ?>
        <?php if ($actionErr !== ''): ?><div class="ha-alert ha-alert--error"><?= e($actionErr) ?></div><?php endif; ?>
    <?php endif; ?>

    <?php if (!empty($previewSqls)): ?>
    <section class="ha-card" style="background:#0f172a;color:#e2e8f0;border-color:#1e293b">
        <div style="font-size:13.5px;font-weight:800;color:#38bdf8;margin-bottom:8px">
            <i class="fa-solid fa-terminal"></i> Xem trước SQL (<?= count($previewSqls) ?> câu lệnh)
        </div>
        <pre style="margin:0;font-size:12px;line-height:1.55;overflow-x:auto"><?= e(implode("\n", $previewSqls)) ?></pre>
    </section>
    <?php endif; ?>

    <!-- ═══ THANH LỌC NHANH + TÌM KIẾM ═══ -->
    <div class="ha-pill-tabs">
        <?php foreach ([
            'all'      => 'Tất cả (' . $imgCounts['total'] . ')',
            'pending'  => 'Chờ duyệt (' . $imgCounts['pending'] . ')',
            'approved' => 'Đã duyệt (' . ($imgCounts['approved_open'] + $imgCounts['applied']) . ')',
            'applied'  => 'Đã áp dụng (' . $imgCounts['applied'] . ')',
            'rejected' => 'Từ chối (' . $imgCounts['rejected'] . ')',
        ] as $k => $lbl): ?>
        <a href="?status=<?= urlencode($k) ?><?= $filterOp !== 'all' ? ('&amp;op=' . urlencode($filterOp)) : '' ?>"
           class="ha-pill-tab <?= $filterStatus === $k ? 'is-active' : '' ?>"><?= e($lbl) ?></a>
        <?php endforeach; ?>
    </div>

    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="adm-filter-bar adm-filter-bar--4">
            <div class="adm-filter-field">
                <label class="ha-label">Từ khóa tìm kiếm</label>
                <input type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Tên khách sạn, mã KS, đường dẫn, lý do...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label">Trạng thái kiểm duyệt</label>
                <select name="status" class="ha-select">
                    <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>Tất cả trạng thái</option>
                    <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Chờ duyệt</option>
                    <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>Đã duyệt</option>
                    <option value="applied" <?= $filterStatus === 'applied' ? 'selected' : '' ?>>Đã áp dụng CSDL</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Từ chối</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label">Loại thao tác ảnh</label>
                <select name="op" class="ha-select">
                    <option value="all" <?= $filterOp === 'all' ? 'selected' : '' ?>>Tất cả thao tác</option>
                    <option value="replace" <?= $filterOp === 'replace' ? 'selected' : '' ?>>Thay thế ảnh</option>
                    <option value="delete" <?= $filterOp === 'delete' ? 'selected' : '' ?>>Loại bỏ ảnh sai</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH ĐỀ XUẤT KIỂM DUYỆT ẢNH (PHÂN TRANG 12 MỤC/TRANG) ═══ -->
    <?php if (empty($pagedItems)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Không có đề xuất kiểm duyệt ảnh nào phù hợp', 'Thử chọn trạng thái Tất cả hoặc xóa bộ lọc tìm kiếm.', 'fa-images', 'Xem toàn bộ đề xuất', BASE_URL . 'admin/kiem-duyet-anh/')
            : '<div class="ha-empty"><p>Không có đề xuất kiểm duyệt ảnh nào trong bộ lọc hiện tại.</p></div>' ?>
    </section>
    <?php else: ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px">
        <?php foreach ($pagedItems as $item):
            $st        = (string)($item['review_status'] ?? 'pending');
            $isApplied = !empty($item['applied']);
            $opType    = (string)($item['op'] ?? 'replace');
            $opLabel   = $opLabelMap[$opType] ?? 'Cập nhật ảnh';
            $revTime   = trim((string)($item['reviewed_at'] ?? ''));
            $revTimeFmt = $revTime !== '' ? (function_exists('admFormatDateTime') ? admFormatDateTime($revTime) : date('d/m/Y H:i', strtotime($revTime))) : '';
            $revBy     = (int)($item['reviewed_by'] ?? 0);
            $curRel    = ltrim((string)($item['current_path'] ?? ''), '/');
            $curExists = ($curRel !== '' && is_file(__DIR__ . '/../../' . $curRel));
            $propRel   = ltrim((string)($item['proposed_path'] ?? ''), '/');
            $propExists = ($propRel !== '' && is_file(__DIR__ . '/../../' . $propRel));
        ?>
        <section class="ha-card" style="margin:0;display:flex;flex-direction:column;justify-content:space-between;gap:10px">
            <div>
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;margin-bottom:10px">
                    <div style="min-width:0">
                        <strong style="font-size:14.5px;color:#0f172a;display:block">#<?= (int)($item['hotel_id'] ?? 0) ?> · <?= e((string)($item['hotel_name'] ?? '')) ?></strong>
                        <div style="font-size:11.8px;color:#64748b;margin-top:2px">
                            Ảnh #<?= (int)($item['anh_id'] ?? 0) ?> · <span class="ha-badge <?= $opType === 'delete' ? 'ha-badge--red' : 'ha-badge--blue' ?>" style="font-size:10.5px"><?= e($opLabel) ?></span>
                        </div>
                    </div>
                    <div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px">
                        <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('image_review', $isApplied ? 'applied' : $st) : '<span class="ha-badge ha-badge--green">' . e($stLabelMap[$isApplied ? 'applied' : $st] ?? 'Đã duyệt') . '</span>' ?>
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
                    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:8px">
                        <div style="font-size:11.5px;font-weight:700;color:#475569;margin-bottom:5px">Ảnh hiện tại</div>
                        <?php if ($curExists): ?>
                        <img src="<?= BASE_URL . $curRel ?>" alt="Ảnh hiện tại" style="width:100%;height:110px;object-fit:cover;border-radius:6px;margin-bottom:4px">
                        <?php else: ?>
                        <div style="height:110px;display:flex;flex-direction:column;align-items:center;justify-content:center;background:#f1f5f9;border:1px dashed #cbd5e1;border-radius:6px;color:#64748b;font-size:11.5px;font-weight:600;text-align:center;padding:6px;margin-bottom:4px">
                            <i class="fa-regular fa-image" style="font-size:18px;margin-bottom:4px;color:#94a3b8"></i>
                            <?= $curRel !== '' ? 'Đã gỡ tệp ảnh cũ' : 'Không có ảnh cũ' ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($curRel !== ''): ?>
                        <div style="font-size:10.5px;color:#64748b;word-break:break-all"><?= e($curRel) ?></div>
                        <?php endif; ?>
                    </div>

                    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:8px">
                        <div style="font-size:11.5px;font-weight:700;color:#0369a1;margin-bottom:5px">Sau xử lý / Đề xuất</div>
                        <?php if ($propExists): ?>
                        <img src="<?= BASE_URL . $propRel ?>" alt="Ảnh đề xuất" style="width:100%;height:110px;object-fit:cover;border-radius:6px;margin-bottom:4px">
                        <?php elseif ($propRel !== ''): ?>
                        <div style="height:110px;display:flex;align-items:center;justify-content:center;background:#eff6ff;border:1px dashed #93c5fd;border-radius:6px;color:#1d4ed8;font-size:11.5px;font-weight:600;text-align:center;padding:6px;margin-bottom:4px">
                            Chưa tải tệp đề xuất
                        </div>
                        <?php else: ?>
                        <div style="height:110px;display:flex;align-items:center;justify-content:center;background:#fef2f2;border:1px dashed #fecaca;border-radius:6px;color:#b91c1c;font-size:11.5px;font-weight:700;text-align:center;padding:6px;margin-bottom:4px">
                            Loại bỏ ảnh sai khỏi bộ sưu tập
                        </div>
                        <?php endif; ?>
                        <?php if ($propRel !== ''): ?>
                        <div style="font-size:10.5px;color:#0369a1;word-break:break-all"><?= e($propRel) ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="font-size:12.2px;color:#334155;line-height:1.5">
                    <div><strong>Lý do:</strong> <?= e((string)($item['reason'] ?? '—')) ?></div>
                    <div style="color:#64748b;word-break:break-all"><strong>Nguồn:</strong> <?= e((string)($item['source_url'] ?? 'Nội bộ')) ?></div>
                </div>
            </div>

            <div style="padding-top:8px;border-top:1px dashed #e2e8f0">
                <?php if ($isApplied): ?>
                <div style="font-size:11.8px;color:#475569;display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap">
                    <span class="ha-badge ha-badge--slate"><i class="fa-solid fa-lock"></i> Đã áp dụng CSDL — Khóa thao tác</span>
                    <?php if ($revBy > 0 || $revTimeFmt !== ''): ?>
                    <span style="color:#64748b">Duyệt bởi #<?= $revBy ?><?= $revTimeFmt !== '' ? (' · ' . e($revTimeFmt)) : '' ?></span>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;margin:0">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="proposal_id" value="<?= e((string)($item['id'] ?? '')) ?>">
                    <?php if ($st !== 'approved'): ?>
                    <button type="submit" name="action" value="approve" class="ha-btn ha-btn--sm ha-btn--primary"><i class="fa-solid fa-check"></i> Duyệt</button>
                    <?php endif; ?>
                    <?php if ($st !== 'rejected'): ?>
                    <button type="submit" name="action" value="reject" class="ha-btn ha-btn--sm ha-btn--soft-danger"><i class="fa-solid fa-xmark"></i> Từ chối</button>
                    <?php endif; ?>
                    <?php if ($st !== 'pending'): ?>
                    <button type="submit" name="action" value="reset" class="ha-btn ha-btn--sm ha-btn--outline"><i class="fa-solid fa-rotate-left"></i> Về chờ duyệt</button>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>

    <?php if ($totalPages > 1 && function_exists('admRenderPagination')): ?>
    <section class="ha-card ha-card--tight">
        <?= admRenderPagination($curPage, $totalPages, $totalRows, BASE_URL . 'admin/kiem-duyet-anh/', $queryBase) ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
