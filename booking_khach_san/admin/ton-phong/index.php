<?php
/**
 * admin/ton-phong/index.php
 * Quản lý lịch tồn phòng theo ngày (PHONG_TON) dành cho Quản trị viên & Chủ khách sạn (hotel_admin).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/inventory-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/price-functions.php')) {
    require_once __DIR__ . '/../../includes/price-functions.php';
}
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$manageableHotels = ($userRole === 'hotel_admin') ? getManageableHotelsForPartner($db, $userId, $userRole) : [];
$hotelsById       = [];
foreach ($manageableHotels as $_mh) {
    $hotelsById[(int)$_mh['Ma_Khach_San']] = $_mh;
}

// [BC158 SEC-05] Chặn HTTP 403 đối với hotel_id / switch_hotel_id nằm ngoài phạm vi phân công trước khi cập nhật session Switcher
if ($userRole === 'hotel_admin') {
    if (isset($_GET['switch_hotel_id']) && $_GET['switch_hotel_id'] !== '') {
        $reqSwHid = (int)$_GET['switch_hotel_id'];
        if ($reqSwHid > 0 && !isset($hotelsById[$reqSwHid])) {
            renderBookingOne403Page(
                'Bạn không có quyền truy cập lịch tồn phòng của khách sạn #' . $reqSwHid . ' (ngoài phạm vi được phân công).',
                BASE_URL . 'admin/ton-phong/',
                'Quay về Lịch tồn phòng'
            );
        }
    }
    if (isset($_GET['hotel_id']) && $_GET['hotel_id'] !== '') {
        $reqGetHid = (int)$_GET['hotel_id'];
        if ($reqGetHid > 0 && !isset($hotelsById[$reqGetHid])) {
            renderBookingOne403Page(
                'Bạn không có quyền truy cập lịch tồn phòng của khách sạn #' . $reqGetHid . ' (ngoài phạm vi được phân công).',
                BASE_URL . 'admin/ton-phong/',
                'Quay về Lịch tồn phòng'
            );
        }
    }
}

$activeScopeHid   = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;

// Lấy danh sách loại phòng thuộc quyền quản lý
$manageableRooms = getManageableRoomTypes($db, $userId, $userRole);
$roomsById       = [];
$defaultRoomId   = !empty($manageableRooms) ? (int)$manageableRooms[0]['Ma_Loai_Phong'] : 0;
foreach ($manageableRooms as $rm) {
    $roomsById[(int)$rm['Ma_Loai_Phong']] = $rm;
    if ($activeScopeHid > 0 && (int)$rm['Ma_Khach_San'] === $activeScopeHid && ($defaultRoomId === 0 || (int)($roomsById[$defaultRoomId]['Ma_Khach_San'] ?? 0) !== $activeScopeHid)) {
        $defaultRoomId = (int)$rm['Ma_Loai_Phong'];
    }
}

$defaultToday    = function_exists('boToday') ? (string)boToday() : date('Y-m-d');
$defaultEnd14    = function_exists('boAddDays') ? (string)boAddDays($defaultToday, 13) : date('Y-m-d', strtotime('+13 days'));
$requestedRoomId = (isset($_GET['switch_hotel_id'])) ? 0 : (int)($_REQUEST['room_type_id'] ?? 0);
$selectedRoomId  = $requestedRoomId > 0 ? $requestedRoomId : $defaultRoomId;
$viewStart       = trim((string)($_REQUEST['view_start'] ?? $defaultToday));
$viewEnd         = trim((string)($_REQUEST['view_end']   ?? $defaultEnd14));

if (empty(getInclusiveDateRange($viewStart, $viewEnd, 90))) {
    $viewStart = $defaultToday;
    $viewEnd   = $defaultEnd14;
}

$actionSuccess = '';
$actionError   = '';
$rollingHorizonDays      = (int)($_REQUEST['rolling_horizon_days'] ?? 365);
if (!in_array($rollingHorizonDays, [90, 180, 365], true) && ($rollingHorizonDays < 30 || $rollingHorizonDays > 365)) {
    $rollingHorizonDays = 365;
}
$rollingHotelId          = isset($_REQUEST['rolling_hotel_id'])
    ? max(0, (int)$_REQUEST['rolling_hotel_id'])
    : ($userRole === 'hotel_admin' ? $activeScopeHid : max(0, (int)($_GET['hotel_id'] ?? 0)));
$rollingPreview          = null;
$rollingPreviewRequested = false;

if ($requestedRoomId > 0 && !isset($roomsById[$requestedRoomId]) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    renderBookingOne403Page('Bạn không có quyền truy cập loại phòng #' . $requestedRoomId . ' (ngoài phạm vi khách sạn được phân công).', BASE_URL . 'admin/ton-phong/', 'Quay về Lịch tồn phòng');
}

// ── Xử lý POST (Mở bán / Dừng bán / Mở lại / Gia hạn cửa sổ lịch tương lai) ─
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $postAction = trim((string)($_POST['action'] ?? ''));
        if ($postAction === 'rolling_inventory_preview' || $postAction === 'rolling_inventory_apply') {
            $reqDays = (int)($_POST['rolling_horizon_days'] ?? 365);
            $reqHid  = max(0, (int)($_POST['rolling_hotel_id'] ?? 0));
            $reqRid  = max(0, (int)($_POST['rolling_room_type_id'] ?? 0));
            $rollingOpts = [
                'horizon_days'  => $reqDays,
                'hotel_ids'     => $reqHid > 0 ? [$reqHid] : [],
                'room_type_ids' => $reqRid > 0 ? [$reqRid] : [],
                'actor_user_id' => $userId,
                'actor_role'    => $userRole,
            ];
            if ($postAction === 'rolling_inventory_preview') {
                $res = previewRollingInventoryExtension($db, $rollingOpts);
                if (!empty($res['ok'])) {
                    $rollingPreview          = $res;
                    $rollingPreviewRequested = true;
                    $rollingHorizonDays      = (int)$res['horizon_days'];
                    $rollingHotelId          = $reqHid;
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể xem trước gia hạn cửa sổ tồn phòng.';
                }
            } else {
                $res = executeRollingInventoryExtension($db, $rollingOpts);
                if (!empty($res['ok'])) {
                    $actionSuccess      = (string)$res['message'];
                    $rollingHorizonDays = (int)$res['horizon_days'];
                    $rollingHotelId     = $reqHid;
                    $rollingPreview     = previewRollingInventoryExtension($db, $rollingOpts);
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể gia hạn cửa sổ lịch tồn phòng tương lai.';
                }
            }
        } elseif ($postAction === 'save_planner_grid') {
            $res = saveRoomInventoryPlannerGrid($db, $userId, $userRole, (array)($_POST['cells'] ?? []));
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể cập nhật lịch tồn phòng.';
            }
        } else {
            $res = manageRoomInventoryRange($db, $userId, $userRole, $_POST);
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể cập nhật lịch tồn phòng.';
            }
        }
    }
}

$rollingPublicHotels = ($userRole === 'hotel_admin')
    ? $manageableHotels
    : $db->query("
        SELECT Ma_Khach_San, Ten_Khach_San
        FROM   KHACHSAN
        WHERE  Trang_Thai = 'active'
          AND  COALESCE(An_Danh_Muc_Chinh, 0) = 0
        ORDER  BY Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

if ($rollingPreview === null) {
    $defaultRollingOpts = [
        'horizon_days'  => $rollingHorizonDays,
        'hotel_ids'     => $rollingHotelId > 0 ? [$rollingHotelId] : [],
        'actor_user_id' => $userId,
        'actor_role'    => $userRole,
    ];
    $tmpPrev = previewRollingInventoryExtension($db, $defaultRollingOpts);
    if (!empty($tmpPrev['ok'])) {
        $rollingPreview = $tmpPrev;
    }
}

$fmtDate = static fn(?string $v): string => function_exists('haFormatDate') ? haFormatDate($v) : (function_exists('admFormatDate') ? admFormatDate($v) : ($v ? dateVN($v) : '—'));

$renderRollingInventorySection = static function () use (
    $csrf, $viewStart, $viewEnd, $selectedRoomId, $activeScopeHid, $userRole,
    $rollingHorizonDays, $rollingHotelId, $rollingPublicHotels,
    $rollingPreview, $rollingPreviewRequested, $fmtDate
): void {
    $qHotelId = ($userRole === 'hotel_admin') ? $activeScopeHid : max(0, (int)($_GET['hotel_id'] ?? 0));
    $qParams  = array_filter([
        'hotel_id'     => $qHotelId > 0 ? $qHotelId : null,
        'room_type_id' => $selectedRoomId > 0 ? $selectedRoomId : null,
        'view_start'   => $viewStart,
        'view_end'     => $viewEnd,
    ], static fn($v) => $v !== null);
    $formAction = BASE_URL . 'admin/ton-phong/' . (!empty($qParams) ? ('?' . http_build_query($qParams)) : '') . '#rollingCalendarSection';
    $rp         = is_array($rollingPreview) ? $rollingPreview : null;
    $wouldAdd   = $rp ? (int)($rp['added'] ?? 0) : 0;
    $skipExist  = $rp ? (int)($rp['skipped_existing'] ?? 0) : 0;
    $skipInelig = $rp ? (int)($rp['skipped_ineligible'] ?? 0) : 0;
    $perRoom    = $rp ? (array)($rp['per_room'] ?? []) : [];
    $ineligList = $rp ? (array)($rp['ineligible_rooms'] ?? []) : [];
    $polWarns   = $rp ? (array)($rp['warnings'] ?? []) : [];
    $hStartFmt  = $rp && !empty($rp['horizon_start']) ? $fmtDate((string)$rp['horizon_start']) : '—';
    $hEndFmt    = $rp && !empty($rp['horizon_end']) ? $fmtDate((string)$rp['horizon_end']) : '—';
    ?>
    <section class="ha-card" id="rollingCalendarSection" style="border-left:4px solid #059669">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow" style="margin-bottom:4px"><i class="fa-solid fa-arrows-rotate"></i> CỬA SỔ LỊCH TỒN PHÒNG TƯƠNG LAI ĐỘNG · 12 CHỐT CHẶN CHÍNH SÁCH</span>
                <h2 class="ha-card-title">Duy trì cửa sổ lịch tương lai (90 / 180 / 365 ngày)</h2>
                <p class="ha-card-sub">
                    Chỉ hiển thị và khởi tạo cho các hạng phòng đang có số lượng phòng hoạt động (thuộc KS công khai, đối tác xác minh và có giá nền hợp lệ) · <strong>Bảo toàn 100% phòng đã đặt, giữ chỗ, bảo trì, dừng bán</strong> · <strong>Tôn trọng dừng bán dài hạn &amp; khối bảo trì toàn bộ</strong> · Khóa giao dịch an toàn đồng thời.
                </p>
            </div>
            <?php if ($rp): ?>
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                <span class="ha-badge ha-badge--blue"><?= e($hStartFmt) ?> → <?= e($hEndFmt) ?> (<?= (int)$rp['horizon_days'] ?> ngày)</span>
                <?php if ($wouldAdd === 0): ?>
                    <span class="ha-badge ha-badge--green"><i class="fa-solid fa-circle-check"></i> Đã phủ đủ <?= (int)$rp['horizon_days'] ?> ngày</span>
                <?php else: ?>
                    <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-calendar-plus"></i> Cần bổ sung <?= number_format($wouldAdd) ?> ô tồn</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <form method="POST" action="<?= e($formAction) ?>" id="rollingInventoryForm" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:14px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
            <input type="hidden" name="view_start" value="<?= e($viewStart) ?>">
            <input type="hidden" name="view_end" value="<?= e($viewEnd) ?>">

            <div style="min-width:190px;flex:1 1 200px">
                <label class="ha-label" for="rollingInvHorizon">Cửa sổ lịch tương lai</label>
                <select name="rolling_horizon_days" id="rollingInvHorizon" class="ha-select">
                    <option value="90" <?= $rollingHorizonDays === 90 ? 'selected' : '' ?>>90 ngày tới</option>
                    <option value="180" <?= $rollingHorizonDays === 180 ? 'selected' : '' ?>>180 ngày tới</option>
                    <option value="365" <?= $rollingHorizonDays === 365 ? 'selected' : '' ?>>365 ngày tới (Khuyến nghị chuẩn)</option>
                </select>
            </div>

            <div style="min-width:220px;flex:1.4 1 240px">
                <label class="ha-label" for="rollingInvHotel">Phạm vi khách sạn công khai</label>
                <select name="rolling_hotel_id" id="rollingInvHotel" class="ha-select">
                    <option value="0" <?= $rollingHotelId === 0 ? 'selected' : '' ?>>Tất cả KS công khai trong phạm vi (<?= count($rollingPublicHotels) ?> KS)</option>
                    <?php foreach ($rollingPublicHotels as $ph): ?>
                    <option value="<?= (int)$ph['Ma_Khach_San'] ?>" <?= (int)$ph['Ma_Khach_San'] === $rollingHotelId ? 'selected' : '' ?>>
                        #<?= (int)$ph['Ma_Khach_San'] ?> · <?= e((string)$ph['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <button type="submit" name="action" value="rolling_inventory_preview" class="ha-btn ha-btn--outline ha-btn--sm" id="btnRollingInvPreview">
                    <i class="fa-solid fa-eye"></i> Xem trước (Preview)
                </button>
                <button type="submit" name="action" value="rolling_inventory_apply" class="ha-btn ha-btn--emerald ha-btn--sm" id="btnRollingInvApply"
                        data-confirm="Xác nhận áp dụng gia hạn cửa sổ lịch tồn phòng tương lai? Mọi ngày đã tồn tại (đã đặt, giữ chỗ, bảo trì, dừng bán) đều được giữ nguyên 100%.">
                    <i class="fa-solid fa-play"></i> Áp dụng gia hạn
                </button>
            </div>
        </form>

        <?php if ($rp): ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:12px">
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Dòng sẽ thêm mới</div>
                <div style="font-size:20px;font-weight:900;color:<?= $wouldAdd > 0 ? '#059669' : '#15803d' ?>"><?= number_format($wouldAdd) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Giữ nguyên (đã có tồn)</div>
                <div style="font-size:20px;font-weight:900;color:#334155"><?= number_format($skipExist) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Phòng bỏ qua (ngoài chuẩn)</div>
                <div style="font-size:20px;font-weight:900;color:#64748b"><?= number_format($skipInelig) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Bảo vệ ngày đã có</div>
                <div style="font-size:20px;font-weight:900;color:#0284c7">100%</div>
            </div>
        </div>

        <?php if (!empty($polWarns)): ?>
        <div class="ha-alert ha-alert--warn" style="margin-bottom:10px">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <div>
                <strong>Lưu ý chính sách bảo toàn (<?= count($polWarns) ?>):</strong>
                <?php foreach (array_slice($polWarns, 0, 5) as $pw): ?>
                <div style="font-size:12.2px;margin-top:2px">• <strong><?= e((string)($pw['room_name'] ?? ('LP #' . (int)($pw['room_type_id'] ?? 0)))) ?></strong>: <?= e((string)($pw['message'] ?? '')) ?></div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($perRoom)): ?>
        <details <?= ($rollingPreviewRequested || $wouldAdd > 0) ? 'open' : '' ?> style="margin-top:6px">
            <summary style="cursor:pointer;font-size:12.6px;font-weight:700;color:#047857;margin-bottom:8px">
                <i class="fa-solid fa-list-check"></i> Chi tiết dự kiến theo từng hạng phòng công khai (<?= count($perRoom) ?> hạng phòng đủ điều kiện)
            </summary>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Khách sạn &amp; Loại phòng</th>
                            <th style="text-align:center">Chính sách</th>
                            <th style="text-align:center">Phòng vật lý</th>
                            <th>Lịch tồn xa nhất</th>
                            <th style="text-align:center">Còn lại</th>
                            <th style="text-align:center">Thêm mới</th>
                            <th style="text-align:center">Giữ nguyên</th>
                            <th>Khoảng bổ sung mới</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($perRoom as $pr):
                            $rem = (int)($pr['remaining_days_before'] ?? 0);
                            $add = (int)($pr['would_add'] ?? 0);
                            $prWarns = (array)($pr['policy_warnings'] ?? []);
                        ?>
                        <tr>
                            <td>
                                <strong><?= e((string)$pr['room_name']) ?></strong>
                                <div style="font-size:11.2px;color:#64748b">#<?= (int)$pr['hotel_id'] ?> · <?= e((string)$pr['hotel_name']) ?></div>
                            </td>
                            <td style="text-align:center">
                                <span class="ha-badge ha-badge--green">Đủ điều kiện</span>
                                <?php if (!empty($prWarns)): ?>
                                <div style="font-size:10.5px;color:#b45309;margin-top:2px"><?= count($prWarns) ?> lưu ý bảo toàn</div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center"><strong><?= (int)$pr['physical_rooms'] ?></strong> phòng</td>
                            <td class="adm-nowrap"><?= $pr['current_max_date'] ? e($fmtDate((string)$pr['current_max_date'])) : 'Chưa có' ?></td>
                            <td style="text-align:center">
                                <span class="ha-badge <?= $rem < 30 ? 'ha-badge--red' : ($rem < 90 ? 'ha-badge--amber' : 'ha-badge--green') ?>"><?= $rem ?> ngày</span>
                            </td>
                            <td style="text-align:center">
                                <strong style="color:<?= $add > 0 ? '#059669' : '#15803d' ?>">+<?= number_format($add) ?></strong>
                            </td>
                            <td style="text-align:center"><?= number_format((int)$pr['skipped_existing']) ?></td>
                            <td class="adm-nowrap">
                                <?php if (!empty($pr['first_new_date']) && !empty($pr['last_new_date'])): ?>
                                    <?= e($fmtDate((string)$pr['first_new_date'])) ?> → <?= e($fmtDate((string)$pr['last_new_date'])) ?>
                                <?php else: ?>
                                    <span style="color:#15803d;font-weight:600">Đã đủ cửa sổ</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if (!empty($ineligList)): ?>
        <details open style="margin-top:10px">
            <summary style="cursor:pointer;font-size:12.4px;font-weight:700;color:#b45309;margin-bottom:8px">
                <i class="fa-solid fa-ban"></i> Hạng phòng bị chặn theo chính sách tự động gia hạn (<?= count($ineligList) ?>)
            </summary>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Khách sạn &amp; Loại phòng</th>
                            <th>Trạng thái</th>
                            <th>Mã lý do</th>
                            <th>Chi tiết chính sách chặn</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ineligList as $ir): ?>
                        <tr>
                            <td><strong><?= e((string)$ir['room_name']) ?></strong> <span style="font-size:11.2px;color:#64748b">(#<?= (int)$ir['hotel_id'] ?> · <?= e((string)$ir['hotel_name']) ?>)</span></td>
                            <td><span class="ha-badge ha-badge--red">Bị chặn</span></td>
                            <td><code><?= e((string)($ir['ineligible_reason'] ?? $ir['reason'] ?? '')) ?></code></td>
                            <td><?= e((string)($ir['ineligible_label'] ?? $ir['reason'] ?? '')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php
};

$pageTitle = (isHotelAdmin() ? 'Quản lý tồn phòng' : 'Quản lý lịch tồn phòng') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/ton-phong.php';
    echo '<div class="ha-page" style="margin-top:18px">';
    $renderRollingInventorySection();
    echo '</div>';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}

$selectedRoom = $roomsById[$selectedRoomId] ?? null;
$calendarRows = $selectedRoom ? getRoomInventoryCalendar($db, $selectedRoomId, $viewStart, $viewEnd) : [];
$invCoverMap  = $selectedRoom ? getHotelCoverImageMap($db, [(int)$selectedRoom['Ma_Khach_San']]) : [];
$maxInvDate   = null;
$invOpenDays  = 0;
$invMissingDays = 0;
$invStopOrFull  = 0;
if ($selectedRoom) {
    $stMax = $db->prepare('SELECT MAX(Ngay_Luu_Tru) FROM PHONG_TON WHERE Ma_Loai_Phong = :rid');
    $stMax->execute([':rid' => $selectedRoomId]);
    $maxInvDate = $stMax->fetchColumn() ?: null;
    foreach ($calendarRows as $_ir) {
        if (empty($_ir['has_record'])) {
            $invMissingDays++;
        } elseif ((int)$_ir['dung_ban'] === 1 || (int)$_ir['so_phong_con_trong'] <= 0) {
            $invStopOrFull++;
        } else {
            $invOpenDays++;
        }
    }
}
$fmtInvSrc = static function (?string $src): string {
    $k = strtolower(trim((string)$src));
    return match ($k) {
        'admin_manual', 'hotel_admin_manual', 'partner_manual', 'planner_grid' => 'Cập nhật thủ công',
        'partner_portal' => 'Đối tác khách sạn',
        'rolling_calendar' => 'Gia hạn lịch tương lai',
        'legacy_seed', 'seed' => 'Dữ liệu khởi tạo',
        'booking_sync' => 'Đồng bộ đơn đặt',
        '' => '—',
        default => 'Hệ thống',
    };
};
?>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-calendar-days"></i> QUẢN LÝ TỒN PHÒNG · TOÀN HỆ THỐNG</span>
            <h1>Quản lý Lịch Tồn phòng theo Ngày</h1>
            <p>
                Theo dõi tồn kho phòng theo ngày, đóng/mở bán linh hoạt và bảo vệ tuyệt đối số phòng đã đặt (không giảm tổng phòng bán xuống dưới số phòng đã đặt + bảo trì).
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/gia-phong/" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-tags"></i> Lịch giá phòng
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div id="invSuccessAlert" class="ha-alert ha-alert--success">
        <i class="fa-solid fa-circle-check"></i><div><?= e($actionSuccess) ?></div>
    </div>
    <?php endif; ?>

    <?php if ($actionError !== ''): ?>
    <div id="invErrorAlert" class="ha-alert ha-alert--error">
        <i class="fa-solid fa-circle-exclamation"></i><div><?= e($actionError) ?></div>
    </div>
    <?php endif; ?>

    <?php if (empty($manageableRooms)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Chưa có loại phòng để quản lý tồn kho', 'Tài khoản hiện chưa có khách sạn hoặc loại phòng nào thuộc quyền quản lý.', 'fa-hotel')
            : '<div class="ha-empty"><p>Chưa có loại phòng thuộc quyền quản lý.</p></div>' ?>
    </section>
    <?php else: ?>

    <!-- ═══ BỘ LỌC XEM LỊCH THEO LOẠI PHÒNG & KHOẢNG NGÀY ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/ton-phong/" class="adm-filter-bar adm-filter-bar--4">
            <div class="adm-filter-field">
                <label class="ha-label" for="selRoomType">Chọn khách sạn &amp; loại phòng</label>
                <select id="selRoomType" name="room_type_id" class="ha-select">
                    <?php foreach ($manageableRooms as $rm): ?>
                    <option value="<?= (int)$rm['Ma_Loai_Phong'] ?>" <?= (int)$rm['Ma_Loai_Phong'] === $selectedRoomId ? 'selected' : '' ?>>
                        #<?= (int)$rm['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$rm['Ten_Khach_San'], 0, 26, '...', 'UTF-8')) ?> — <?= e($rm['Ten_Loai_Phong']) ?> (<?= (int)$rm['So_Luong_Phong'] ?> phòng)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="viewStartInput">Từ ngày</label>
                <input type="date" id="viewStartInput" name="view_start" value="<?= e($viewStart) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="viewEndInput">Đến ngày</label>
                <input type="date" id="viewEndInput" name="view_end" value="<?= e($viewEnd) ?>" class="ha-input">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Xem lịch</button>
            </div>
        </form>
    </section>

    <?php if ($selectedRoom): ?>
    <div class="ha-alert <?= $invMissingDays > 0 ? 'ha-alert--error' : ($invStopOrFull > 0 ? 'ha-alert--warn' : 'ha-alert--success') ?>" style="justify-content:space-between;align-items:center;flex-wrap:wrap">
        <div style="display:flex;align-items:center;gap:12px;min-width:0">
            <?= renderAdminHotelThumbHtml($invCoverMap[(int)$selectedRoom['Ma_Khach_San']] ?? null, (string)$selectedRoom['Ten_Khach_San'], 54, 38) ?>
            <div>
                <strong><?= e($selectedRoom['Ten_Khach_San']) ?> — <?= e($selectedRoom['Ten_Loai_Phong']) ?></strong>
                <div style="font-size:12.4px;font-weight:500;margin-top:2px">
                    Khoảng xem <strong><?= e($fmtDate($viewStart)) ?> → <?= e($fmtDate($viewEnd)) ?></strong>:
                    đang mở bán <strong><?= $invOpenDays ?>/<?= count($calendarRows) ?></strong> ngày
                    <?php if ($invMissingDays > 0): ?>
                        · <strong><?= $invMissingDays ?> ngày chưa tạo lịch tồn phòng</strong>
                    <?php endif; ?>
                    <?php if ($invStopOrFull > 0): ?>
                        · <strong><?= $invStopOrFull ?> ngày dừng bán hoặc hết phòng</strong>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <span class="ha-badge ha-badge--blue">Lịch tồn xa nhất: <?= $maxInvDate ? e($fmtDate((string)$maxInvDate)) : 'Chưa có' ?></span>
    </div>

    <!-- ═══ [BC162] DUY TRÌ CỬA SỔ LỊCH TỒN PHÒNG TƯƠNG LAI (90 / 180 / 365 NGÀY) ═══ -->
    <?php $renderRollingInventorySection(); ?>

    <!-- ═══ FORM MỞ BÁN / DỪNG BÁN / MỞ LẠI THEO KHOẢNG NGÀY ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-sliders" style="color:#0284c7;margin-right:6px"></i> Cập nhật Tồn phòng Hàng loạt: <?= e($selectedRoom['Ten_Loai_Phong']) ?></h2>
                <p class="ha-card-sub">Số phòng vật lý tối đa: <strong><?= (int)$selectedRoom['So_Luong_Phong'] ?> phòng</strong> · Số phòng đã đặt luôn ở chế độ chỉ đọc do hệ thống đặt phòng tự động đồng bộ.</p>
            </div>
        </div>

        <form method="POST" action="<?= BASE_URL ?>admin/ton-phong/" id="bulkInventoryForm"
              style="display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:12px;align-items:end">
            <input type="hidden" name="csrf_token"   value="<?= e($csrf) ?>">
            <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
            <input type="hidden" name="view_start"   value="<?= e($viewStart) ?>">
            <input type="hidden" name="view_end"     value="<?= e($viewEnd) ?>">

            <div>
                <label class="ha-label" for="bulkStartDate">Từ ngày</label>
                <input type="date" id="bulkStartDate" name="start_date" value="<?= e($viewStart) ?>" required class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="bulkEndDate">Đến ngày</label>
                <input type="date" id="bulkEndDate" name="end_date" value="<?= e($viewEnd) ?>" required class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="bulkAction">Thao tác</label>
                <select id="bulkAction" name="action" class="ha-select">
                    <option value="open_sell">Mở bán / Đặt số phòng bán</option>
                    <option value="stop_sell">Dừng bán tạm thời</option>
                    <option value="reopen_sell">Mở bán trở lại</option>
                </select>
            </div>
            <div>
                <label class="ha-label" for="bulkTotalRooms">Tổng phòng mở bán (1–<?= (int)$selectedRoom['So_Luong_Phong'] ?>)</label>
                <input type="number" id="bulkTotalRooms" name="tong_so_phong" min="1" max="<?= (int)$selectedRoom['So_Luong_Phong'] ?>" value="<?= (int)$selectedRoom['So_Luong_Phong'] ?>" class="ha-input">
            </div>
            <div>
                <label class="ha-label" for="bulkMaintRooms">Phòng bảo trì</label>
                <input type="number" id="bulkMaintRooms" name="so_phong_bao_tri" min="0" max="<?= (int)$selectedRoom['So_Luong_Phong'] ?>" value="0" class="ha-input">
            </div>
            <div style="grid-column:1 / -1;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
                <span style="font-size:12px;color:#64748b"><i class="fa-solid fa-shield-halved"></i> Không thể giảm tổng phòng bán xuống thấp hơn (Đã đặt + Bảo trì), không giảm phòng còn trống thấp hơn số phòng cam kết Trả phòng muộn 15:00 (#96), và không vượt quá <?= (int)$selectedRoom['So_Luong_Phong'] ?> phòng thực tế.</span>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Áp dụng lịch tồn phòng</button>
            </div>
        </form>
    </section>

    <!-- ═══ BẢNG LỊCH TỒN PHÒNG THEO TỪNG NGÀY ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-table-cells" style="color:#0284c7;margin-right:6px"></i> Lịch Tồn phòng theo Ngày (<?= count($calendarRows) ?> ngày)</h2>
            <span class="ha-badge ha-badge--amber">Đêm cuối tuần: Thứ 6 – Thứ 7</span>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:130px">Ngày lưu trú</th>
                        <th style="width:140px">Trạng thái</th>
                        <th style="text-align:center">Tổng / Bảo trì</th>
                        <th style="text-align:center">Đã đặt (Giữ / XN)</th>
                        <th style="text-align:center">Còn trống</th>
                        <th>Nguồn dữ liệu</th>
                        <th class="adm-col-actions" style="width:145px">Thao tác nhanh</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($calendarRows as $row):
                        $isWknd = function_exists('haIsWeekendNight') ? haIsWeekendNight((string)$row['ngay']) : in_array((int)date('N', strtotime((string)$row['ngay'])), [5, 6], true);
                    ?>
                    <tr>
                        <td class="adm-nowrap">
                            <strong><?= e($fmtDate((string)$row['ngay'])) ?></strong>
                            <?php if ($isWknd): ?>
                            <div><span class="ha-badge ha-badge--amber" style="font-size:10px;padding:1px 6px">Cuối tuần</span></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!$row['has_record']): ?>
                                <span class="ha-badge ha-badge--slate">Chưa mở bán</span>
                            <?php elseif ($row['dung_ban'] === 1): ?>
                                <span class="ha-badge ha-badge--red">Dừng bán</span>
                            <?php elseif ($row['so_phong_con_trong'] <= 0): ?>
                                <span class="ha-badge ha-badge--amber">Hết phòng</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--green">Đang mở bán</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center">
                            <?php if ($row['has_record']): ?>
                                <strong><?= (int)$row['tong_so_phong'] ?></strong>
                                <span style="color:#64748b;font-size:11.8px"> / BT: <?= (int)($row['so_phong_bao_tri'] ?? 0) ?></span>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td style="text-align:center">
                            <?php if ($row['has_record']): ?>
                                <strong style="color:#0284c7"><?= (int)$row['so_phong_da_dat'] ?></strong>
                                <div style="font-size:11.2px;color:#64748b"><?= (int)($row['so_phong_giu_cho'] ?? 0) ?> giữ · <?= (int)($row['so_phong_da_xac_nhan'] ?? 0) ?> XN</div>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td style="text-align:center">
                            <?php if ($row['has_record']): ?>
                                <strong style="font-size:14px;color:<?= ($row['so_phong_con_trong'] > 0 && $row['dung_ban'] === 0) ? '#15803d' : '#64748b' ?>"><?= (int)$row['so_phong_con_trong'] ?></strong>
                                <?php if ((int)($row['late_checkout_reserved_rooms'] ?? 0) > 0): ?>
                                <div style="font-size:10.8px;color:#b45309;font-weight:600" title="Số phòng đang cam kết Trả phòng muộn 15:00 (#96) trả phòng trong ngày này — bảo vệ quay vòng 2 chiều">
                                    Giữ #96: <?= (int)$row['late_checkout_reserved_rooms'] ?> · Nhận 14h: <?= (int)($row['effective_available_for_arrival'] ?? 0) ?>
                                </div>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['has_record']): ?>
                                <?= e($fmtInvSrc((string)($row['nguon_cap_nhat'] ?? 'legacy_seed'))) ?>
                                <?php if (!empty($row['nguoi_cap_nhat_id'])): ?>
                                    <div style="font-size:11px;color:#64748b">#<?= (int)$row['nguoi_cap_nhat_id'] ?> · <?= e((string)($row['ten_nguoi_cap_nhat'] ?? '')) ?></div>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <?php if (!$row['has_record']): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/ton-phong/" style="display:inline-flex;gap:5px;align-items:center">
                                    <input type="hidden" name="csrf_token"   value="<?= e($csrf) ?>">
                                    <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
                                    <input type="hidden" name="view_start"   value="<?= e($viewStart) ?>">
                                    <input type="hidden" name="view_end"     value="<?= e($viewEnd) ?>">
                                    <input type="hidden" name="start_date"   value="<?= e($row['ngay']) ?>">
                                    <input type="hidden" name="end_date"     value="<?= e($row['ngay']) ?>">
                                    <input type="hidden" name="action"       value="open_sell">
                                    <label class="sr-only" for="tpQuickRooms_<?= e($row['ngay']) ?>">Số phòng mở bán ngày <?= e($fmtDate((string)$row['ngay'])) ?></label>
                                    <input id="tpQuickRooms_<?= e($row['ngay']) ?>" type="number" name="tong_so_phong" min="1" max="<?= (int)$selectedRoom['So_Luong_Phong'] ?>" value="<?= (int)$selectedRoom['So_Luong_Phong'] ?>" class="ha-input" style="width:52px;padding:4px 6px;font-size:12px">
                                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">Mở bán</button>
                                </form>
                                <?php elseif ($row['dung_ban'] === 0): ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/ton-phong/" style="display:inline">
                                    <input type="hidden" name="csrf_token"   value="<?= e($csrf) ?>">
                                    <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
                                    <input type="hidden" name="view_start"   value="<?= e($viewStart) ?>">
                                    <input type="hidden" name="view_end"     value="<?= e($viewEnd) ?>">
                                    <input type="hidden" name="start_date"   value="<?= e($row['ngay']) ?>">
                                    <input type="hidden" name="end_date"     value="<?= e($row['ngay']) ?>">
                                    <input type="hidden" name="action"       value="stop_sell">
                                    <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm">Dừng bán</button>
                                </form>
                                <?php else: ?>
                                <form method="POST" action="<?= BASE_URL ?>admin/ton-phong/" style="display:inline">
                                    <input type="hidden" name="csrf_token"   value="<?= e($csrf) ?>">
                                    <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
                                    <input type="hidden" name="view_start"   value="<?= e($viewStart) ?>">
                                    <input type="hidden" name="view_end"     value="<?= e($viewEnd) ?>">
                                    <input type="hidden" name="start_date"   value="<?= e($row['ngay']) ?>">
                                    <input type="hidden" name="end_date"     value="<?= e($row['ngay']) ?>">
                                    <input type="hidden" name="action"       value="reopen_sell">
                                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">Mở lại</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php
    // [BC176 / OBS-BC175-DIR-02] Display-time localized inventory audit history (preserves immutable LICH_SU_TON_PHONG DB rows)
    $admInvHistory = function_exists('getRecentInventoryHistory') ? getRecentInventoryHistory($db, [$selectedRoomId], 15) : [];
    ?>
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i> Nhật ký Thay đổi Tồn phòng Gần nhất (<?= count($admInvHistory) ?>)</h2>
                <p class="ha-card-sub">Hiển thị lịch sử thay đổi tồn phòng đã chuẩn hóa tiếng Việt (giữ nguyên 100% dữ liệu kiểm toán gốc trong cơ sở dữ liệu).</p>
            </div>
        </div>
        <?php if (empty($admInvHistory)): ?>
        <div style="font-size:12.8px;color:#64748b">Chưa có biến động tồn phòng nào được ghi nhận cho hạng phòng này.</div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Ngày lưu trú</th>
                        <th style="text-align:center">Tổng phòng</th>
                        <th style="text-align:center">Còn trống</th>
                        <th>Người thực hiện</th>
                        <th>Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($admInvHistory as $histRow): ?>
                    <tr>
                        <td class="adm-nowrap"><?= e(function_exists('admFormatDateTime') ? admFormatDateTime((string)($histRow['Thoi_Diem_Thay_Doi'] ?? '')) : (string)($histRow['Thoi_Diem_Thay_Doi'] ?? '—')) ?></td>
                        <td class="adm-nowrap"><strong><?= e($fmtDate((string)($histRow['Ngay_Luu_Tru'] ?? ''))) ?></strong></td>
                        <td style="text-align:center" class="adm-nowrap">
                            <?= $histRow['Tong_So_Phong_Truoc'] !== null ? (int)$histRow['Tong_So_Phong_Truoc'] : 'Mới' ?> → <strong><?= (int)($histRow['Tong_So_Phong_Sau'] ?? 0) ?></strong>
                        </td>
                        <td style="text-align:center" class="adm-nowrap">
                            <?= $histRow['So_Phong_Trong_Truoc'] !== null ? (int)$histRow['So_Phong_Trong_Truoc'] : '—' ?> → <strong><?= (int)($histRow['So_Phong_Trong_Sau'] ?? 0) ?></strong>
                        </td>
                        <td style="font-size:12px">
                            <?= e((string)($histRow['Ten_Nguoi_Thuc_Hien'] ?? 'Hệ thống')) ?>
                        </td>
                        <td style="font-size:12px;color:#475569;white-space:normal;word-break:break-word">
                            <?= e(function_exists('admFormatAuditNote') ? admFormatAuditNote($histRow['Ghi_Chu'] ?? null) : (string)($histRow['Ghi_Chu'] ?? '—')) ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
