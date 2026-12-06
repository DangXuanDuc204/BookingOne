<?php
/**
 * admin/gia-phong/index.php
 * Quản lý giá phòng theo thời điểm (GIA_PHONG) & Lịch sử thay đổi giá (LICH_SU_GIA_PHONG)
 * dành cho Quản trị viên (admin / super_admin) và Chủ khách sạn / Đối tác (hotel_admin).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/inventory-functions.php';
require_once __DIR__ . '/../../includes/price-functions.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

requireInventoryManager();

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$csrf     = generateCsrfToken();

$manageableHotels = ($userRole === 'hotel_admin') ? getManageableHotelsForPartner($db, $userId, $userRole) : [];
$allowedHotelMap  = [];
foreach ($manageableHotels as $_mh) {
    $allowedHotelMap[(int)$_mh['Ma_Khach_San']] = $_mh;
}

// [BC158 SEC-05] Chặn HTTP 403 nghiêm ngặt nếu hotel_admin truyền hotel_id hoặc switch_hotel_id ngoài phạm vi
if ($userRole === 'hotel_admin') {
    if (isset($_GET['switch_hotel_id'])) {
        $reqSwitchHid = (int)$_GET['switch_hotel_id'];
        if ($reqSwitchHid > 0 && !isset($allowedHotelMap[$reqSwitchHid])) {
            renderBookingOne403Page(
                'Bạn không có quyền truy cập khách sạn #' . $reqSwitchHid . ' (ngoài phạm vi khách sạn được phân công).',
                BASE_URL . 'admin/gia-phong/',
                'Quay về Giá phòng'
            );
        }
    }
    if (isset($_GET['hotel_id'])) {
        $reqFilterHid = (int)$_GET['hotel_id'];
        if ($reqFilterHid > 0 && !isset($allowedHotelMap[$reqFilterHid])) {
            renderBookingOne403Page(
                'Bạn không có quyền truy cập bảng giá của khách sạn #' . $reqFilterHid . ' (ngoài phạm vi khách sạn được phân công).',
                BASE_URL . 'admin/gia-phong/',
                'Quay về Giá phòng'
            );
        }
    }
}

$activeScopeHid = ($userRole === 'hotel_admin') ? resolvePartnerActiveHotelScope($manageableHotels) : 0;
if ($userRole === 'hotel_admin') {
    $filterHotelId = isset($_GET['switch_hotel_id'])
        ? (int)$_GET['switch_hotel_id']
        : (isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : $activeScopeHid);
    if ($filterHotelId > 0 && !isset($allowedHotelMap[$filterHotelId])) {
        renderBookingOne403Page(
            'Bạn không có quyền truy cập bảng giá của khách sạn #' . $filterHotelId . ' (ngoài phạm vi khách sạn được phân công).',
            BASE_URL . 'admin/gia-phong/',
            'Quay về Giá phòng'
        );
    }
} else {
    $filterHotelId = max(0, (int)($_GET['hotel_id'] ?? 0));
}

$manageableRooms = getManageableRoomTypes($db, $userId, $userRole);
$roomsById       = [];
$defaultRoomId   = !empty($manageableRooms) ? (int)$manageableRooms[0]['Ma_Loai_Phong'] : 0;
$preferredHid    = $filterHotelId > 0 ? $filterHotelId : $activeScopeHid;
foreach ($manageableRooms as $rm) {
    $roomsById[(int)$rm['Ma_Loai_Phong']] = $rm;
    if (
        $preferredHid > 0
        && (int)$rm['Ma_Khach_San'] === $preferredHid
        && ($defaultRoomId === 0 || (int)($roomsById[$defaultRoomId]['Ma_Khach_San'] ?? 0) !== $preferredHid)
    ) {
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
$rollingHotelId          = isset($_REQUEST['rolling_hotel_id']) ? max(0, (int)$_REQUEST['rolling_hotel_id']) : ($filterHotelId > 0 ? $filterHotelId : 0);
$rollingPreview          = null;
$rollingPreviewRequested = false;

if ($requestedRoomId > 0 && !isset($roomsById[$requestedRoomId]) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    renderBookingOne403Page('Bạn không có quyền truy cập loại phòng #' . $requestedRoomId . ' (ngoài phạm vi khách sạn được phân công).', BASE_URL . 'admin/gia-phong/', 'Quay về Giá phòng');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $postAction = trim((string)($_POST['action'] ?? ''));
        if ($postAction === 'rolling_price_preview' || $postAction === 'rolling_price_apply') {
            $reqDays  = (int)($_POST['rolling_horizon_days'] ?? 365);
            $reqHid   = max(0, (int)($_POST['rolling_hotel_id'] ?? 0));
            $reqRid   = max(0, (int)($_POST['rolling_room_type_id'] ?? 0));
            $rollingOpts = [
                'horizon_days'  => $reqDays,
                'hotel_ids'     => $reqHid > 0 ? [$reqHid] : [],
                'room_type_ids' => $reqRid > 0 ? [$reqRid] : [],
                'actor_user_id' => $userId,
                'actor_role'    => $userRole,
            ];
            if ($postAction === 'rolling_price_preview') {
                $res = previewRollingPriceExtension($db, $rollingOpts);
                if (!empty($res['ok'])) {
                    $rollingPreview          = $res;
                    $rollingPreviewRequested = true;
                    $rollingHorizonDays      = (int)$res['horizon_days'];
                    $rollingHotelId          = $reqHid;
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể xem trước gia hạn cửa sổ lịch giá.';
                }
            } else {
                $res = executeRollingPriceExtension($db, $rollingOpts);
                if (!empty($res['ok'])) {
                    $actionSuccess      = (string)$res['message'];
                    $rollingHorizonDays = (int)$res['horizon_days'];
                    $rollingHotelId     = $reqHid;
                    $rollingPreview     = previewRollingPriceExtension($db, $rollingOpts);
                } else {
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể gia hạn cửa sổ lịch giá tương lai.';
                }
            }
        } else {
            $res = manageRoomPriceRange($db, $userId, $userRole, $_POST);
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể cập nhật giá phòng.';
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
    $tmpPrev = previewRollingPriceExtension($db, $defaultRollingOpts);
    if (!empty($tmpPrev['ok'])) {
        $rollingPreview = $tmpPrev;
    }
}

$selectedRoom  = $roomsById[$selectedRoomId] ?? null;
$calendarRows  = $selectedRoom ? getRoomPriceCalendar($db, $selectedRoomId, $viewStart, $viewEnd) : [];
$priceHistory  = $selectedRoom ? getRoomPriceHistory($db, $selectedRoomId, 50) : [];
$promotions    = getActivePromotionsForPricing($db);
$priceCoverMap = $selectedRoom ? getHotelCoverImageMap($db, [(int)$selectedRoom['Ma_Khach_San']]) : [];
$maxPriceDate  = null;
$configuredDays = 0;
$inheritedDays  = 0;
$missingDays    = 0;
if ($selectedRoom) {
    $stMax = $db->prepare("
        SELECT MAX(Ngay_Ap_Dung)
        FROM   GIA_PHONG
        WHERE  Ma_Loai_Phong = :rid
          AND  Trang_Thai = 'active'
          AND  Gia_Moi_Dem > 0
    ");
    $stMax->execute([':rid' => $selectedRoomId]);
    $maxPriceDate = $stMax->fetchColumn() ?: null;
    foreach ($calendarRows as $_cr) {
        $mode = (string)($_cr['pricing_mode'] ?? (!empty($_cr['has_record']) ? 'explicit' : 'missing'));
        if ($mode === 'explicit') {
            $configuredDays++;
        } elseif ($mode === 'inherited') {
            $inheritedDays++;
        } else {
            $missingDays++;
        }
    }
}

$fmtDate = static fn(?string $v): string => function_exists('haFormatDate') ? haFormatDate($v) : (function_exists('admFormatDate') ? admFormatDate($v) : ($v ? dateVN($v) : '—'));
$fmtDT   = static fn(?string $v): string => function_exists('haFormatDateTime') ? haFormatDateTime($v) : (function_exists('admFormatDateTime') ? admFormatDateTime($v) : ($v ? date('d/m/Y H:i', strtotime($v)) : '—'));

$renderRollingPriceSection = static function () use (
    $csrf, $viewStart, $viewEnd, $selectedRoomId, $filterHotelId,
    $rollingHorizonDays, $rollingHotelId, $rollingPublicHotels,
    $rollingPreview, $rollingPreviewRequested, $fmtDate
): void {
    $qParams = array_filter([
        'hotel_id'     => $filterHotelId > 0 ? $filterHotelId : null,
        'room_type_id' => $selectedRoomId > 0 ? $selectedRoomId : null,
        'view_start'   => $viewStart,
        'view_end'     => $viewEnd,
    ], static fn($v) => $v !== null);
    $formAction = BASE_URL . 'admin/gia-phong/' . (!empty($qParams) ? ('?' . http_build_query($qParams)) : '') . '#rollingCalendarSection';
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
    <section class="ha-card" id="rollingCalendarSection" style="border-left:4px solid #0284c7">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow" style="margin-bottom:4px"><i class="fa-solid fa-arrows-rotate"></i> CỬA SỔ LỊCH GIÁ TƯƠNG LAI ĐỘNG · 12 CHỐT CHẶN CHÍNH SÁCH</span>
                <h2 class="ha-card-title">Duy trì cửa sổ lịch tương lai (90 / 180 / 365 ngày)</h2>
                <p class="ha-card-sub">
                    Chỉ hiển thị các hạng phòng đang có số lượng phòng hoạt động (thuộc KS công khai, đối tác đã xác minh và có giá nền xác thực; không dùng giá dự báo AI/ML) · <strong>0% phụ thu cuối tuần</strong> · <strong>Không ghi đè giá đặc biệt</strong> · <strong>Không kéo dài khuyến mãi hết hạn</strong> · <strong>Tôn trọng dừng bán dài hạn &amp; khối bảo trì</strong>.
                </p>
            </div>
            <?php if ($rp): ?>
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                <span class="ha-badge ha-badge--blue"><?= e($hStartFmt) ?> → <?= e($hEndFmt) ?> (<?= (int)$rp['horizon_days'] ?> ngày)</span>
                <?php if ($wouldAdd === 0): ?>
                    <span class="ha-badge ha-badge--green"><i class="fa-solid fa-circle-check"></i> Đã phủ đủ <?= (int)$rp['horizon_days'] ?> ngày</span>
                <?php else: ?>
                    <span class="ha-badge ha-badge--amber"><i class="fa-solid fa-calendar-plus"></i> Cần bổ sung <?= number_format($wouldAdd) ?> ô giá</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <form method="POST" action="<?= e($formAction) ?>" id="rollingPriceForm" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:14px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
            <input type="hidden" name="view_start" value="<?= e($viewStart) ?>">
            <input type="hidden" name="view_end" value="<?= e($viewEnd) ?>">

            <div style="min-width:190px;flex:1 1 200px">
                <label class="ha-label" for="rollingPriceHorizon">Cửa sổ lịch tương lai</label>
                <select name="rolling_horizon_days" id="rollingPriceHorizon" class="ha-select">
                    <option value="90" <?= $rollingHorizonDays === 90 ? 'selected' : '' ?>>90 ngày tới</option>
                    <option value="180" <?= $rollingHorizonDays === 180 ? 'selected' : '' ?>>180 ngày tới</option>
                    <option value="365" <?= $rollingHorizonDays === 365 ? 'selected' : '' ?>>365 ngày tới (Khuyến nghị chuẩn)</option>
                </select>
            </div>

            <div style="min-width:220px;flex:1.4 1 240px">
                <label class="ha-label" for="rollingPriceHotel">Phạm vi khách sạn công khai</label>
                <select name="rolling_hotel_id" id="rollingPriceHotel" class="ha-select">
                    <option value="0" <?= $rollingHotelId === 0 ? 'selected' : '' ?>>Tất cả KS công khai trong phạm vi (<?= count($rollingPublicHotels) ?> KS)</option>
                    <?php foreach ($rollingPublicHotels as $ph): ?>
                    <option value="<?= (int)$ph['Ma_Khach_San'] ?>" <?= (int)$ph['Ma_Khach_San'] === $rollingHotelId ? 'selected' : '' ?>>
                        #<?= (int)$ph['Ma_Khach_San'] ?> · <?= e((string)$ph['Ten_Khach_San']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <button type="submit" name="action" value="rolling_price_preview" class="ha-btn ha-btn--outline ha-btn--sm" id="btnRollingPricePreview">
                    <i class="fa-solid fa-eye"></i> Xem trước (Preview)
                </button>
                <button type="submit" name="action" value="rolling_price_apply" class="ha-btn ha-btn--primary ha-btn--sm" id="btnRollingPriceApply"
                        data-confirm="Xác nhận áp dụng gia hạn cửa sổ lịch giá tương lai? Các ngày đã có giá sẽ được giữ nguyên 100%, không ghi đè và không thêm phụ thu cuối tuần.">
                    <i class="fa-solid fa-play"></i> Áp dụng gia hạn
                </button>
            </div>
        </form>

        <?php if ($rp): ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:12px">
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Dòng sẽ thêm mới</div>
                <div style="font-size:20px;font-weight:900;color:<?= $wouldAdd > 0 ? '#0284c7' : '#15803d' ?>"><?= number_format($wouldAdd) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Giữ nguyên (đã có giá)</div>
                <div style="font-size:20px;font-weight:900;color:#334155"><?= number_format($skipExist) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Phòng bỏ qua (ngoài chuẩn)</div>
                <div style="font-size:20px;font-weight:900;color:#64748b"><?= number_format($skipInelig) ?></div>
            </div>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                <div style="font-size:11.2px;font-weight:700;color:#64748b;text-transform:uppercase">Phụ thu cuối tuần</div>
                <div style="font-size:20px;font-weight:900;color:#15803d">0%</div>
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
            <summary style="cursor:pointer;font-size:12.6px;font-weight:700;color:#0369a1;margin-bottom:8px">
                <i class="fa-solid fa-list-check"></i> Chi tiết dự kiến theo từng hạng phòng công khai (<?= count($perRoom) ?> hạng phòng đủ điều kiện)
            </summary>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Khách sạn &amp; Loại phòng</th>
                            <th style="text-align:center">Chính sách</th>
                            <th style="text-align:right">Giá nền áp dụng</th>
                            <th>Lịch hiện tại xa nhất</th>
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
                            <td style="text-align:right" class="adm-nowrap">
                                <strong><?= formatPrice((float)$pr['base_effective_price']) ?></strong>
                                <?php if ($pr['base_promo_price'] !== null): ?>
                                <div style="font-size:11px;color:#64748b;text-decoration:line-through"><?= formatPrice((float)$pr['base_listed_price']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="adm-nowrap"><?= $pr['current_max_date'] ? e($fmtDate((string)$pr['current_max_date'])) : 'Chưa có' ?></td>
                            <td style="text-align:center">
                                <span class="ha-badge <?= $rem < 30 ? 'ha-badge--red' : ($rem < 90 ? 'ha-badge--amber' : 'ha-badge--green') ?>"><?= $rem ?> ngày</span>
                            </td>
                            <td style="text-align:center">
                                <strong style="color:<?= $add > 0 ? '#0284c7' : '#15803d' ?>">+<?= number_format($add) ?></strong>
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

$pageTitle = (isHotelAdmin() ? 'Quản lý giá phòng' : 'Quản lý giá phòng theo thời điểm') . ' – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
if (isHotelAdmin()) {
    include __DIR__ . '/../includes/ha-views/gia-phong.php';
    echo '<div class="ha-page" style="margin-top:18px">';
    $renderRollingPriceSection();
    echo '</div>';
    include __DIR__ . '/../includes/admin-shell-bottom.php';
    exit;
}
$fmtPriceSrc = static function (?string $src): string {
    $k = strtolower(trim((string)$src));
    return match ($k) {
        'admin_manual', 'hotel_admin_manual', 'partner_manual' => 'Cập nhật thủ công',
        'partner_portal' => 'Đối tác khách sạn',
        'rolling_calendar' => 'Gia hạn lịch tương lai',
        'legacy_seed', 'seed' => 'Dữ liệu khởi tạo',
        'bulk_update' => 'Cập nhật hàng loạt',
        'pms_sync' => 'Đồng bộ PMS',
        '' => '—',
        default => 'Hệ thống',
    };
};
?>

<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-tags"></i> QUẢN LÝ GIÁ PHÒNG · TOÀN HỆ THỐNG</span>
            <h1>Quản lý Giá phòng theo Thời điểm &amp; Lịch sử Giá</h1>
            <p>
                Mỗi ngày áp dụng duy nhất một mức giá hiệu lực · Phân tách rõ 3 trạng thái: <strong>Giá riêng theo ngày</strong>, <strong>Kế thừa giá nền</strong> và <strong>Thiếu giá (chặn đặt)</strong> · Mọi thay đổi được lưu lịch sử và không ảnh hưởng đơn đã chốt.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>admin/ton-phong/" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-calendar-days"></i> Lịch tồn phòng
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div id="priceSuccessAlert" class="ha-alert ha-alert--success">
        <i class="fa-solid fa-circle-check"></i><div><?= e($actionSuccess) ?></div>
    </div>
    <?php endif; ?>

    <?php if ($actionError !== ''): ?>
    <div id="priceErrorAlert" class="ha-alert ha-alert--error">
        <i class="fa-solid fa-circle-exclamation"></i><div><?= e($actionError) ?></div>
    </div>
    <?php endif; ?>

    <?php if (empty($manageableRooms)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Chưa có loại phòng để cấu hình giá', 'Tài khoản hiện chưa có khách sạn hoặc loại phòng nào thuộc quyền quản lý.', 'fa-hotel')
            : '<div class="ha-empty"><p>Chưa có loại phòng thuộc quyền quản lý.</p></div>' ?>
    </section>
    <?php else: ?>

    <!-- ═══ BỘ LỌC XEM LỊCH GIÁ ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/gia-phong/" class="adm-filter-bar adm-filter-bar--4">
            <div class="adm-filter-field">
                <label class="ha-label" for="selPriceRoom">Chọn khách sạn &amp; loại phòng</label>
                <select id="selPriceRoom" name="room_type_id" class="ha-select">
                    <?php foreach ($manageableRooms as $rm): ?>
                    <option value="<?= (int)$rm['Ma_Loai_Phong'] ?>" <?= (int)$rm['Ma_Loai_Phong'] === $selectedRoomId ? 'selected' : '' ?>>
                        #<?= (int)$rm['Ma_Khach_San'] ?> · <?= e(mb_strimwidth((string)$rm['Ten_Khach_San'], 0, 28, '...', 'UTF-8')) ?> — <?= e($rm['Ten_Loai_Phong']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="pViewStart">Từ ngày</label>
                <input type="date" id="pViewStart" name="view_start" value="<?= e($viewStart) ?>" class="ha-input">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="pViewEnd">Đến ngày</label>
                <input type="date" id="pViewEnd" name="view_end" value="<?= e($viewEnd) ?>" class="ha-input">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Xem lịch giá</button>
            </div>
        </form>
    </section>

    <?php if ($selectedRoom): ?>
    <div class="ha-alert <?= $missingDays > 0 ? 'ha-alert--error' : ($inheritedDays > 0 ? 'ha-alert--warn' : 'ha-alert--success') ?>" style="justify-content:space-between;align-items:center;flex-wrap:wrap">
        <div style="display:flex;align-items:center;gap:12px;min-width:0">
            <?= renderAdminHotelThumbHtml($priceCoverMap[(int)$selectedRoom['Ma_Khach_San']] ?? null, (string)$selectedRoom['Ten_Khach_San'], 54, 38) ?>
            <div>
                <strong><?= e($selectedRoom['Ten_Khach_San']) ?> — <?= e($selectedRoom['Ten_Loai_Phong']) ?></strong>
                <div style="font-size:12.4px;font-weight:500;margin-top:2px">
                    Khoảng xem <strong><?= e($fmtDate($viewStart)) ?> → <?= e($fmtDate($viewEnd)) ?></strong>:
                    giá riêng <strong><?= $configuredDays ?>/<?= count($calendarRows) ?></strong> ngày
                    <?php if ($missingDays > 0): ?>
                        · <strong>Thiếu hoàn toàn <?= $missingDays ?> ngày (chặn đặt)!</strong>
                    <?php elseif ($inheritedDays > 0): ?>
                        · <strong><?= $inheritedDays ?> ngày đang kế thừa giá nền (khách vẫn đặt được).</strong>
                    <?php else: ?>
                        · Đã phủ đủ 100% lịch giá riêng trong khoảng xem.
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <span class="ha-badge ha-badge--blue">Dữ liệu giá xa nhất: <?= $maxPriceDate ? e($fmtDate((string)$maxPriceDate)) : 'Chưa có' ?></span>
    </div>
    <?php endif; ?>

    <!-- ═══ [BC162] DUY TRÌ CỬA SỔ LỊCH GIÁ TƯƠNG LAI (90 / 180 / 365 NGÀY) ═══ -->
    <?php $renderRollingPriceSection(); ?>

    <!-- ═══ FORM CẤU HÌNH GIÁ THEO KHOẢNG NGÀY / CUỐI TUẦN / KHUYẾN MÃI ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-pen-to-square" style="color:#0284c7;margin-right:6px"></i> Thiết lập / Cập nhật Giá theo Khoảng ngày</h2>
                <p class="ha-card-sub">Áp dụng quy tắc chuẩn đêm cuối tuần <strong>Thứ 6 – Thứ 7</strong> thống nhất với Hotel Admin &amp; khách hàng.</p>
            </div>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/gia-phong/">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="room_type_id" value="<?= (int)$selectedRoomId ?>">
            <input type="hidden" name="view_start" value="<?= e($viewStart) ?>">
            <input type="hidden" name="view_end" value="<?= e($viewEnd) ?>">

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:12px;margin-bottom:12px">
                <div>
                    <label class="ha-label" for="gpFormStartDate">Từ ngày *</label>
                    <input id="gpFormStartDate" type="date" name="start_date" value="<?= e($viewStart) ?>" required class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="gpFormEndDate">Đến ngày *</label>
                    <input id="gpFormEndDate" type="date" name="end_date" value="<?= e($viewEnd) ?>" required class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="priceDayScope">Phạm vi áp dụng</label>
                    <select name="day_scope" id="priceDayScope" class="ha-select">
                        <option value="all">Tất cả các ngày trong khoảng</option>
                        <option value="weekday">Chỉ ngày thường (CN – T5)</option>
                        <option value="weekend">Chỉ đêm cuối tuần (T6 – T7)</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="gpFormListedPrice">Giá niêm yết (VNĐ/đêm) *</label>
                    <input id="gpFormListedPrice" type="number" name="gia_moi_dem" min="1000" step="1000" required placeholder="VD: 1500000" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="gpFormPromoPrice">Giá khuyến mãi (tùy chọn)</label>
                    <input id="gpFormPromoPrice" type="number" name="gia_khuyen_mai" min="1000" step="1000" placeholder="Nhỏ hơn giá niêm yết" class="ha-input">
                </div>
                <div>
                    <label class="ha-label" for="gpFormPromoCampaign">Chương trình khuyến mãi</label>
                    <select id="gpFormPromoCampaign" name="ma_khuyen_mai" class="ha-select">
                        <option value="">-- Không gắn chương trình --</option>
                        <?php foreach ($promotions as $km): ?>
                        <option value="<?= (int)$km['Ma_Khuyen_Mai'] ?>"><?= e($km['Ten_Khuyen_Mai']) ?> (<?= e($fmtDate((string)$km['Ngay_Bat_Dau'])) ?>–<?= e($fmtDate((string)$km['Ngay_Ket_Thuc'])) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px;margin-bottom:12px">
                <label for="chkWeekendPrice" style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:700;color:#0f172a;cursor:pointer">
                    <input type="checkbox" name="use_weekend_price" value="1" id="chkWeekendPrice">
                    <span>Áp dụng mức giá riêng cho Đêm cuối tuần (Thứ 6 &amp; Thứ 7)</span>
                </label>
                <div id="weekendInputs" style="display:none;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-top:10px">
                    <div>
                        <label class="ha-label" for="gpFormWkListed">Giá niêm yết cuối tuần (VNĐ)</label>
                        <input id="gpFormWkListed" type="number" name="gia_cuoi_tuan" min="1000" step="1000" placeholder="VD: 1850000" class="ha-input">
                    </div>
                    <div>
                        <label class="ha-label" for="gpFormWkPromo">Giá khuyến mãi cuối tuần (tùy chọn)</label>
                        <input id="gpFormWkPromo" type="number" name="gia_khuyen_mai_cuoi_tuan" min="1000" step="1000" placeholder="Nhỏ hơn giá cuối tuần" class="ha-input">
                    </div>
                </div>
            </div>

            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
                <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;flex:1;min-width:0">
                    <label for="gpFormOverwrite" style="display:inline-flex;align-items:center;gap:6px;font-size:12.8px;color:#334155;cursor:pointer">
                        <input id="gpFormOverwrite" type="checkbox" name="overwrite_existing" value="1">
                        <span>Ghi đè các ngày đã có giá (ghi lịch sử thay đổi)</span>
                    </label>
                    <label class="sr-only" for="gpAdjustNote">Ghi chú lý do điều chỉnh giá</label>
                    <input id="gpAdjustNote" type="text" name="ghi_chu" maxlength="255" placeholder="Ghi chú lý do điều chỉnh giá..." class="ha-input" style="max-width:280px;padding:7px 10px">
                </div>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu giá phòng</button>
            </div>
        </form>
    </section>

    <!-- ═══ BẢNG LỊCH GIÁ THEO TỪNG NGÀY ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-calendar-week" style="color:#0284c7;margin-right:6px"></i> Lịch giá theo ngày (<?= count($calendarRows) ?> ngày)</h2>
        </div>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:115px">Ngày</th>
                        <th style="width:140px">Loại ngày</th>
                        <th style="text-align:right">Giá niêm yết</th>
                        <th style="text-align:right">Giá khuyến mãi</th>
                        <th style="text-align:right">Giá bán thực tế</th>
                        <th>Nguồn dữ liệu</th>
                        <th style="width:155px">Trạng thái</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($calendarRows as $row):
                        $mode = (string)($row['pricing_mode'] ?? (!empty($row['has_record']) ? 'explicit' : 'missing'));
                    ?>
                    <tr>
                        <td class="adm-nowrap"><strong><?= e($fmtDate((string)$row['ngay'])) ?></strong></td>
                        <td>
                            <?= $row['loai_ngay'] === 'cuoi_tuan'
                                ? '<span class="ha-badge ha-badge--amber">Cuối tuần (T6–T7)</span>'
                                : '<span class="ha-badge ha-badge--slate">Ngày thường</span>' ?>
                        </td>
                        <td class="adm-money"><?= $row['effective_listed'] !== null ? formatPrice($row['effective_listed']) : '—' ?></td>
                        <td class="adm-money"><?= $row['effective_promo'] !== null ? formatPrice($row['effective_promo']) : '—' ?></td>
                        <td class="adm-money">
                            <?php if ($mode === 'explicit'): ?>
                                <strong style="color:#15803d"><?= formatPrice($row['effective_actual']) ?></strong>
                            <?php elseif ($mode === 'inherited'): ?>
                                <strong style="color:#b45309"><?= formatPrice($row['effective_actual']) ?></strong>
                                <div style="font-size:11px;color:#92400e">Từ <?= e($fmtDate((string)$row['effective_from_date'])) ?></div>
                            <?php else: ?>
                                <strong style="color:#dc2626">Thiếu giá</strong>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= e($fmtPriceSrc($row['nguon_cap_nhat'] ?? '')) ?>
                            <?php if (!empty($row['nguoi_cap_nhat_id'])): ?>
                                <div style="font-size:11px;color:#64748b">#<?= (int)$row['nguoi_cap_nhat_id'] ?> · <?= e((string)($row['ten_nguoi_cap_nhat'] ?? '')) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($mode === 'explicit'): ?>
                                <span class="ha-badge ha-badge--green">Giá riêng theo ngày</span>
                            <?php elseif ($mode === 'inherited'): ?>
                                <span class="ha-badge ha-badge--amber">Kế thừa giá nền</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--red">Thiếu giá (chặn đặt)</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ═══ LỊCH SỬ THAY ĐỔI GIÁ THỰC TẾ ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <h2 class="ha-card-title"><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;margin-right:6px"></i> Lịch sử Thay đổi Giá (<?= count($priceHistory) ?>)</h2>
        </div>
        <?php if (empty($priceHistory)): ?>
            <p class="ha-card-sub">Chưa có biến động thay đổi giá nào được ghi nhận cho loại phòng này.</p>
        <?php else: ?>
        <div class="ha-table-wrap adm-table-wrap">
            <table class="adm-table adm-table--dense" style="min-width:860px">
                <thead>
                    <tr>
                        <th>Thời điểm</th>
                        <th>Ngày áp dụng</th>
                        <th>Loại ngày</th>
                        <th class="adm-money" style="white-space:nowrap;text-align:right">Giá trước</th>
                        <th class="adm-money" style="white-space:nowrap;text-align:right">Giá sau</th>
                        <th>Người thực hiện</th>
                        <th style="min-width:210px">Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($priceHistory as $ls): ?>
                    <tr>
                        <td class="adm-nowrap"><?= e($fmtDT((string)$ls['Thoi_Diem_Thay_Doi'])) ?></td>
                        <td class="adm-nowrap"><strong><?= e($fmtDate((string)$ls['Ngay_Ap_Dung'])) ?></strong></td>
                        <td class="adm-nowrap"><?= $ls['Loai_Ngay'] === 'cuoi_tuan' ? 'Đêm cuối tuần (T6–T7)' : 'Ngày thường' ?></td>
                        <td class="adm-money" style="white-space:nowrap;text-align:right;font-variant-numeric:tabular-nums"><?= $ls['Gia_Thuc_Te_Truoc'] !== null ? formatPrice((float)$ls['Gia_Thuc_Te_Truoc']) : 'Mới tạo' ?></td>
                        <td class="adm-money" style="white-space:nowrap;text-align:right;font-variant-numeric:tabular-nums"><strong><?= formatPrice((float)$ls['Gia_Thuc_Te_Sau']) ?></strong></td>
                        <td><?= e($ls['Ten_Nguoi_Thuc_Hien']) ?> · <?= function_exists('admRenderRoleBadge') ? admRenderRoleBadge((string)$ls['Vai_Tro_Thuc_Hien']) : e((string)$ls['Vai_Tro_Thuc_Hien']) ?></td>
                        <td style="min-width:210px;white-space:normal;word-break:normal;overflow-wrap:break-word"><?= e((string)($ls['Ghi_Chu'] ?? '—')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
document.addEventListener('DOMContentLoaded', function () {
    var chk = document.getElementById('chkWeekendPrice');
    var wrap = document.getElementById('weekendInputs');
    if (chk && wrap) {
        var sync = function () { wrap.style.display = chk.checked ? 'grid' : 'none'; };
        chk.addEventListener('change', sync);
        sync();
    }
});
</script>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
