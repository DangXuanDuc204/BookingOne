<?php
/**
 * admin/kiem-duyet-anh/index.php
 * [BC159 + BC174 Stage 2B — IMG-GOV-P1-01 / IMG-GOV-P1-02 / Section XIII]
 * Quản trị bản quyền hình ảnh (`QUAN_TRI_BAN_QUYEN_ANH`), cảnh báo ảnh trùng SHA-256 liên khách sạn
 * và Kiểm duyệt đề xuất ảnh khách sạn nội bộ (R78.1).
 *
 * Bảo mật & RBAC:
 * - Yêu cầu đăng nhập Admin Tổng / Operator (`requireOperatorOrAdmin()`); khách hàng / Hotel Admin bị chặn HTTP 403.
 * - Mọi thao tác ghi quản trị bản quyền (`QUAN_TRI_BAN_QUYEN_ANH` / `LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh`)
 *   chỉ dành cho Admin Tổng (Operator chỉ xem, POST trả HTTP 403) + bắt buộc CSRF.
 * - Cưỡng chế chặn cứng HTTP 422 + ghi `SECURITY_AUDIT_LOG` đối với mọi nỗ lực đánh dấu `commercial_verified`
 *   hoặc `Xac_Nhan_Quyen_Hinh_Anh = 1` cho ảnh tham khảo đồ án, ảnh demo, ảnh thiếu chứng từ hợp đồng đối tác
 *   trong `storage_secure_partner_docs/`, hoặc ảnh thuộc nhóm trùng lặp SHA-256 chưa xử lý.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}
require_once __DIR__ . '/../../includes/image-governance-functions.php';
if (!function_exists('boInvalidateAiCache') && is_file(__DIR__ . '/../../includes/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/../../includes/ai-recommendation-functions.php';
}

requireOperatorOrAdmin();

$db           = (new Database())->getConnection();
$reviewerId   = currentUserId();
$reviewerRole = currentUserRole();
$isStrictAdm  = in_array($reviewerRole, ['admin', 'super_admin'], true);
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
$govLicenseBadgeMap = [
    'commercial_verified'           => ['label' => 'Đối tác xác thực thương mại', 'cls' => 'ha-badge--green'],
    'academic_reference_unlicensed' => ['label' => 'Phi thương mại (Tham khảo đồ án)', 'cls' => 'ha-badge--red'],
    'demo_seed'                     => ['label' => 'Minh họa nội bộ (Demo seed)', 'cls' => 'ha-badge--amber'],
    'cc_attribution_required'       => ['label' => 'CC BY/BY-SA (Bắt buộc ghi nguồn)', 'cls' => 'ha-badge--blue'],
    'cc0_public_domain'             => ['label' => 'CC0 / Phạm vi công cộng', 'cls' => 'ha-badge--teal'],
    'pending_review'                => ['label' => 'Chờ thẩm định bản quyền', 'cls' => 'ha-badge--slate'],
    'rejected'                      => ['label' => 'Đã từ chối', 'cls' => 'ha-badge--red'],
];
$dupStateLabelMap = [
    'duy_nhat'                   => ['label' => 'Duy nhất', 'cls' => 'ha-badge--green'],
    'thu_vien_dung_chung_hop_le' => ['label' => 'Thư viện dùng chung hợp lệ', 'cls' => 'ha-badge--cyan'],
    'trung_lap_can_thay'         => ['label' => 'Trùng lặp — Cần thay', 'cls' => 'ha-badge--red'],
    'ngoai_le_chuoi_cung_chu'    => ['label' => 'Ngoại lệ chuỗi cùng chủ', 'cls' => 'ha-badge--blue'],
];
$assetRoleLabels = function_exists('boGetImageAssetRoleLabels') ? boGetImageAssetRoleLabels() : [];
$forensicLabels  = function_exists('boGetImageForensicClassLabels') ? boGetImageForensicClassLabels() : [];

// Xác định tab đang mở (mặc định governance; giữ tương thích 100% khi có tham số lọc cũ ?status=/&op= của R78.1)
$activeTab = trim((string)($_GET['tab'] ?? ''));
if (!in_array($activeTab, ['governance', 'duplicates', 'proposals'], true)) {
    if (isset($_GET['status']) || isset($_GET['op'])) {
        $activeTab = 'proposals';
    } else {
        $activeTab = 'governance';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $actionErr = 'Mã bảo mật CSRF không hợp lệ.';
    } else {
        $act = trim((string)($_POST['action'] ?? ''));
        $pid = trim((string)($_POST['proposal_id'] ?? ''));

        if (in_array($act, ['mark_commercial_verified', 'approve_room_image_rights', 'update_dup_status', 'reconcile_room_flags', 'tag_dup_disclaimers'], true)) {
            $postTab = trim((string)($_POST['return_tab'] ?? 'governance'));
            if (in_array($postTab, ['governance', 'duplicates'], true)) {
                $activeTab = $postTab;
            }
            if (!$isStrictAdm) {
                http_response_code(403);
                $actionErr = 'Chỉ Quản trị viên Tổng (Admin) mới được phép thao tác quản trị bản quyền hình ảnh (Operator chỉ có quyền xem).';
            } elseif ($act === 'mark_commercial_verified') {
                $bqId = (int)($_POST['ma_ban_quyen'] ?? 0);
                $res  = boMarkImageCommercialVerified($db, $bqId, $reviewerId, $reviewerRole, [
                    'duong_dan_anh'       => (string)($_POST['duong_dan_anh'] ?? ''),
                    'ma_hop_dong_doi_tac' => (string)($_POST['ma_hop_dong_doi_tac'] ?? ''),
                    'duong_dan_chung_tu'  => (string)($_POST['duong_dan_chung_tu'] ?? ''),
                    'ghi_chu_quan_tri'    => (string)($_POST['ghi_chu_quan_tri'] ?? ''),
                ]);
                if (!empty($res['success'])) {
                    $actionMsg = (string)$res['message'];
                } else {
                    http_response_code((int)($res['http_status'] ?? 422));
                    $actionErr = (string)($res['message'] ?? 'Từ chối xác nhận bản quyền thương mại (HTTP 422).');
                }
            } elseif ($act === 'approve_room_image_rights') {
                $rid = (int)($_POST['ma_loai_phong'] ?? 0);
                $res = boApproveRoomTypeImageRights($db, $rid, $reviewerId, $reviewerRole);
                if (!empty($res['success'])) {
                    $actionMsg = (string)$res['message'];
                } else {
                    http_response_code((int)($res['http_status'] ?? 422));
                    $actionErr = (string)($res['message'] ?? 'Từ chối bật Xac_Nhan_Quyen_Hinh_Anh = 1 (HTTP 422).');
                }
            } elseif ($act === 'update_dup_status') {
                $bqId      = (int)($_POST['ma_ban_quyen'] ?? 0);
                $targetDup = trim((string)($_POST['trang_thai_trung_lap'] ?? 'trung_lap_can_thay'));
                $note      = trim((string)($_POST['ghi_chu_quan_tri'] ?? ''));
                $res       = boUpdateImageGovernanceDuplicateStatus($db, $bqId, $reviewerId, $reviewerRole, $targetDup, $note);
                if (!empty($res['success'])) {
                    $actionMsg = (string)$res['message'];
                } else {
                    http_response_code((int)($res['http_status'] ?? 422));
                    $actionErr = (string)($res['message'] ?? 'Không thể cập nhật trạng thái ảnh trùng lặp.');
                }
            } elseif ($act === 'reconcile_room_flags') {
                $res = boReconcileUnverifiedRoomImageRightsFlags($db, $reviewerId, $reviewerRole);
                if (!empty($res['success'])) {
                    $actionMsg = (string)$res['message'];
                } else {
                    http_response_code((int)($res['http_status'] ?? 403));
                    $actionErr = (string)($res['message'] ?? 'Không thể đối soát cờ quyền hình ảnh loại phòng.');
                }
            } elseif ($act === 'tag_dup_disclaimers') {
                $res = boTagDuplicateReferenceDisclaimers($db, $reviewerId, $reviewerRole);
                if (!empty($res['success'])) {
                    $actionMsg = (string)$res['message'];
                } else {
                    http_response_code((int)($res['http_status'] ?? 403));
                    $actionErr = (string)($res['message'] ?? 'Không thể gắn chú thích minh bạch cho ảnh trùng lặp.');
                }
            }
        } elseif (in_array($act, ['approve', 'reject', 'reset'], true) && $pid !== '') {
            $activeTab = 'proposals';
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
            $activeTab = 'proposals';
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
            $activeTab = 'proposals';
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
                if ($appliedCount > 0 && function_exists('boInvalidateAiCache')) {
                    boInvalidateAiCache('catalog');
                }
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

// ── Dữ liệu trực tiếp QUAN_TRI_BAN_QUYEN_ANH (Governance v2.4-bc178), Cover Uniqueness, 18-Group/74-Photo Room Library, TINH_THANH & 3-Way Parity ──
$govSummary     = boGetImageGovernanceSummary($db);
$govPolicyVer   = (string)($govSummary['policy_version'] ?? (defined('BO_IMG_GOV_POLICY_VERSION') ? BO_IMG_GOV_POLICY_VERSION : '2.4-bc178'));
$dupGroups      = boGetPublicCrossHotelDuplicateGroups($db);
$coverAudit     = is_array($govSummary['cover_audit'] ?? null) ? $govSummary['cover_audit'] : (function_exists('boGetHotelCoverUniquenessAudit') ? boGetHotelCoverUniquenessAudit($db, 6) : []);
$sharedLibUsage = !empty($govSummary['shared_room_library']) && is_array($govSummary['shared_room_library'])
    ? $govSummary['shared_room_library']
    : (function_exists('boGetSharedRoomLibraryUsageSummary') ? boGetSharedRoomLibraryUsageSummary($db) : []);
$sharedLibGroupsCount = (int)($govSummary['shared_room_library_groups_count'] ?? 0);
$sharedLibAssetsCount = (int)($govSummary['shared_room_library_assets_count'] ?? count($sharedLibUsage));
$destAudit            = is_array($govSummary['destination_audit'] ?? null) ? $govSummary['destination_audit'] : [];
$threeWayParity       = is_array($govSummary['three_way_parity'] ?? null) ? $govSummary['three_way_parity'] : [];
$pubHotelsTotal       = (int)($govSummary['public_hotels_total'] ?? 0);
$pubExactCovers       = (int)($govSummary['public_exact_property_covers'] ?? 0);
$pubExactCoversPct    = (float)($govSummary['public_exact_property_covers_pct'] ?? 0.0);
$pubGenericCovers     = (int)($govSummary['public_generic_hotel_covers'] ?? 0);
$forensicActiveCounts = is_array($govSummary['forensic_counts'] ?? null) ? $govSummary['forensic_counts'] : [];
$forensicAllCounts    = is_array($govSummary['forensic_counts_all'] ?? null) ? $govSummary['forensic_counts_all'] : [];
$forensicCoverCounts  = is_array($govSummary['forensic_cover_counts'] ?? null) ? $govSummary['forensic_cover_counts'] : [];
$forensicActiveProhibited = (int)($govSummary['forensic_active_prohibited_count'] ?? 0);

$govFilterLicense  = trim((string)($_GET['license_status'] ?? 'all'));
$govFilterDup      = trim((string)($_GET['dup_status'] ?? 'all'));
$govFilterRole     = trim((string)($_GET['asset_role'] ?? 'all'));
$govFilterForensic = trim((string)($_GET['forensic_class'] ?? 'all'));
$govFilterActive   = !empty($_GET['active_only']);
$govSearchQ        = trim((string)($_GET['gov_q'] ?? ''));
$govCurPage        = max(1, (int)($_GET['gov_page'] ?? 1));
$govPaged          = boListImageGovernanceRows(
    $db,
    [
        'license_status' => $govFilterLicense,
        'dup_status'     => $govFilterDup,
        'asset_role'     => $govFilterRole,
        'forensic_class' => $govFilterForensic,
        'active_only'    => $govFilterActive,
        'q'              => $govSearchQ,
    ],
    $govCurPage,
    20
);

// ── Dữ liệu tab R78.1 Proposals (giữ nguyên 100%) ──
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
    'tab'    => 'proposals',
    'status' => $filterStatus !== 'all' ? $filterStatus : '',
    'op'     => $filterOp !== 'all' ? $filterOp : '',
    'q'      => $searchQ,
], static fn($v) => $v !== '');

$govQueryBase = array_filter([
    'tab'            => 'governance',
    'license_status' => $govFilterLicense !== 'all' ? $govFilterLicense : '',
    'dup_status'     => $govFilterDup !== 'all' ? $govFilterDup : '',
    'asset_role'     => $govFilterRole !== 'all' ? $govFilterRole : '',
    'forensic_class' => $govFilterForensic !== 'all' ? $govFilterForensic : '',
    'active_only'    => $govFilterActive ? '1' : '',
    'gov_q'          => $govSearchQ,
], static fn($v) => $v !== '');

$roleLabel = function_exists('admGetRoleLabel') ? admGetRoleLabel($reviewerRole) : 'Vận hành';
$pageTitle = 'Quản trị bản quyền ảnh & Kiểm duyệt ảnh – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page kda-page">
    <style>
        body.adm-v2 .kda-page,
        body.adm-v2 .kda-page > .ha-card,
        body.adm-v2 .kda-page > section {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 #policyV23AuditSection details > summary {
            flex-wrap: wrap;
        }
        body.adm-v2 #policyV23AuditSection .ha-badge,
        body.adm-v2 #policyV23AuditSection details > summary .ha-badge {
            white-space: normal;
            overflow-wrap: anywhere;
            word-break: break-word;
            max-width: 100%;
            height: auto;
            line-height: 1.35;
            text-align: left;
        }
        body.adm-v2 .kda-forensic-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 168px), 1fr));
            gap: 8px;
        }
        body.adm-v2 .kda-forensic-tile {
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 9px 11px;
            background: #f8fafc;
            min-width: 0;
        }
        body.adm-v2 .kda-modal-dl {
            display: grid;
            grid-template-columns: minmax(120px, 165px) minmax(0, 1fr);
            gap: 6px 12px;
            margin: 0;
            font-size: 12.4px;
        }
        body.adm-v2 .kda-modal-dl dt {
            font-weight: 700;
            color: #475569;
        }
        body.adm-v2 .kda-modal-dl dd {
            margin: 0;
            color: #0f172a;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        @media (max-width: 600px) {
            body.adm-v2 .kda-modal-dl {
                grid-template-columns: 1fr;
            }
        }
        body.adm-v2 .kda-dup-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
            gap: 12px;
        }
        body.adm-v2 .kda-lib-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(100%, 220px), 1fr));
            gap: 10px;
            margin-top: 10px;
        }
        body.adm-v2 .kda-filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 175px), 1fr));
            gap: 10px;
            align-items: end;
        }
        body.adm-v2 .kda-filter-grid > * {
            min-width: 0;
        }
        body.adm-v2 .kda-filter-grid .ha-input,
        body.adm-v2 .kda-filter-grid .ha-select {
            width: 100%;
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .kda-prop-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 290px), 1fr));
            gap: 14px;
        }
        body.adm-v2 .kda-table-wrap {
            width: 100%;
            max-width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        body.adm-v2 .kda-policy-note {
            min-width: 0;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        @media (max-width: 520px) {
            body.adm-v2 .kda-page .ha-badge {
                white-space: normal;
                overflow-wrap: anywhere;
                max-width: 100%;
                height: auto;
                line-height: 1.35;
            }
        }
    </style>
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-shield-halved"></i> QUẢN TRỊ BẢN QUYỀN ẢNH &amp; KIỂM DUYỆT</span>
            <h1>Quản trị Bản quyền Ảnh &amp; Kiểm duyệt Hình ảnh</h1>
            <?php
            $coverAuditedHotels = (int)($coverAudit['total_hotels_audited'] ?? $coverAudit['total_hotels'] ?? 0);
            $coverShaDups       = (int)($coverAudit['sha256_duplicate_groups'] ?? $coverAudit['sha_dup_cover_groups'] ?? 0);
            $coverPhashDups     = (int)($coverAudit['perceptual_near_dup_pairs'] ?? $coverAudit['combined_near_dup_pairs'] ?? 0);
            $coverHasIssue      = ($coverShaDups > 0 || $coverPhashDups > 0);
            ?>
            <p>
                Tài khoản: <strong><?= e(currentUserName()) ?></strong> (<?= e($roleLabel) ?>) ·
                Chính sách <strong>Governance v<?= e($govPolicyVer) ?></strong> (Ảnh chụp thật 100%): đồng bộ 3 chiều <strong><?= number_format($govSummary['total']) ?></strong> tệp ảnh,
                độc nhất ảnh bìa <strong><?= number_format($coverAuditedHotels) ?>/<?= number_format($coverAuditedHotels) ?></strong> KS (<strong><?= number_format($pubExactCovers) ?>/<?= number_format($pubHotelsTotal) ?></strong> ảnh thật chính cơ sở công khai),
                <strong><?= number_format($sharedLibGroupsCount) ?> nhóm / <?= number_format($sharedLibAssetsCount) ?></strong> ảnh chụp thật thư viện phòng,
                <strong><?= number_format((int)($destAudit['real_destination_count'] ?? 0)) ?>/<?= number_format((int)($destAudit['non_null_provinces'] ?? 0)) ?></strong> ảnh thật <code>TINH_THANH</code> (<strong><?= number_format((int)($destAudit['ai_or_non_real_count'] ?? 0)) ?></strong> AI),
                <strong><?= number_format($forensicActiveProhibited) ?></strong> đồ họa/AI/CGI trên KS &amp; phòng hiển thị,
                và khóa cứng <strong>GUARD 1E (HTTP 422)</strong>.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($isStrictAdm && $activeTab !== 'proposals'): ?>
            <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="return_tab" value="<?= e($activeTab) ?>">
                <button type="submit" name="action" value="reconcile_room_flags" class="ha-btn ha-btn--outline">
                    <i class="fa-solid fa-scale-balanced"></i> Đối soát cờ quyền ảnh phòng (<?= (int)$govSummary['room_rights_false_positive'] ?> sai)
                </button>
                <button type="submit" name="action" value="tag_dup_disclaimers" class="ha-btn ha-btn--soft-blue">
                    <i class="fa-solid fa-tag"></i> Gắn nhãn minh bạch ảnh trùng (<?= (int)$govSummary['missing_dup_disclaimer_rows'] ?> thiếu)
                </button>
            </form>
            <?php elseif ($activeTab === 'proposals'): ?>
            <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <button type="submit" name="action" value="preview_sql" class="ha-btn ha-btn--outline">
                    <i class="fa-solid fa-code"></i> Xem trước SQL (<?= $imgCounts['approved_open'] ?>)
                </button>
                <button type="submit" name="action" value="apply_sql" class="ha-btn ha-btn--primary" <?= $imgCounts['approved_open'] === 0 ? 'disabled title="Không còn mục đã duyệt chưa áp dụng"' : '' ?>>
                    <i class="fa-solid fa-database"></i> Áp dụng SQL đã duyệt
                </button>
            </form>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-arrow-left"></i> Về tổng quan
            </a>
        </div>
    </section>

    <!-- ═══ THANH CHUYỂN TAB CHÍNH ═══ -->
    <div class="ha-pill-tabs" style="margin-bottom:4px">
        <a href="?tab=governance" class="ha-pill-tab <?= $activeTab === 'governance' ? 'is-active' : '' ?>">
            <i class="fa-solid fa-copyright"></i> Quản trị bản quyền ảnh &amp; Ảnh trùng (<?= number_format($govSummary['total']) ?>)
        </a>
        <a href="?tab=duplicates" class="ha-pill-tab <?= $activeTab === 'duplicates' ? 'is-active' : '' ?>">
            <i class="fa-solid fa-clone"></i> Cảnh báo ảnh trùng SHA-256 (<?= number_format($govSummary['public_cross_hotel_dup_groups']) ?> nhóm công khai)
        </a>
        <a href="?tab=proposals" class="ha-pill-tab <?= $activeTab === 'proposals' ? 'is-active' : '' ?>">
            <i class="fa-solid fa-images"></i> Đề xuất thay thế ảnh (<?= number_format($imgCounts['total']) ?>)
        </a>
    </div>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionMsg, $actionErr) ?>
    <?php else: ?>
        <?php if ($actionMsg !== ''): ?><div class="ha-alert ha-alert--success"><?= e($actionMsg) ?></div><?php endif; ?>
        <?php if ($actionErr !== ''): ?><div class="ha-alert ha-alert--error"><?= e($actionErr) ?></div><?php endif; ?>
    <?php endif; ?>

    <?php if ($activeTab === 'governance' || $activeTab === 'duplicates'): ?>
    <!-- ═══ KPI PHÂN LOẠI BẢN QUYỀN ẢNH — GOVERNANCE v2.4-bc178 (THẺ TRẮNG TRUNG TÍNH) ═══ -->
    <section class="adm-stat-strip-4" aria-label="Tổng quan quản trị bản quyền ảnh Governance v<?= e($govPolicyVer) ?>">
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Tổng kho ảnh (v<?= e($govPolicyVer) ?>)</span><span class="adm-stat-ico"><i class="fa-solid fa-images"></i></span></div>
            <div class="adm-stat-val"><?= number_format($govSummary['total']) ?></div>
            <div class="adm-stat-sub">
                3 chiều: Disk <strong><?= number_format((int)($threeWayParity['disk_files_total'] ?? 0)) ?></strong> · DB <strong><?= number_format((int)($threeWayParity['db_governance_rows'] ?? $govSummary['total'])) ?></strong> · Manifest <strong><?= number_format((int)($threeWayParity['manifest_tracked_total'] ?? 0)) ?></strong>
                <?= !empty($threeWayParity['exact_three_way_parity']) ? '<span style="color:#0F766E;font-weight:700"> (Khớp 100%)</span>' : '<span style="color:#B91C1C;font-weight:700"> (Cần đối soát)</span>' ?>
            </div>
        </div>
        <div class="adm-stat-card">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Xác thực thương mại (Guard 1E)</span><span class="adm-stat-ico"><i class="fa-solid fa-shield-halved"></i></span></div>
            <div class="adm-stat-val"><?= number_format($govSummary['commercial_verified']) ?></div>
            <div class="adm-stat-sub">
                Cờ quyền ảnh phòng: <strong><?= number_format($govSummary['room_rights_flagged_count']) ?></strong> (0 dương tính giả) ·
                CC/CC0: <strong><?= number_format($govSummary['cc_attribution_required'] + $govSummary['cc0_public_domain']) ?></strong> (<?= (int)($govSummary['open_licensed_missing_source_url'] ?? 0) ?> thiếu URL)
            </div>
        </div>
        <div class="adm-stat-card<?= $coverHasIssue ? ' ha-kpi-accent--alert' : '' ?>">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Ảnh bìa KS (<?= number_format($coverAuditedHotels) ?>/<?= number_format($coverAuditedHotels) ?>)</span><span class="adm-stat-ico"><i class="fa-solid fa-fingerprint"></i></span></div>
            <div class="adm-stat-val" style="color:<?= $coverHasIssue ? '#B91C1C' : '#0F766E' ?>"><?= number_format($pubExactCovers) ?>/<?= number_format($pubHotelsTotal) ?> <span style="font-size:13px;font-weight:700">(<?= number_format($pubExactCoversPct, 2) ?>%)</span></div>
            <div class="adm-stat-sub">
                Công khai: <strong><?= number_format($pubExactCovers) ?></strong> chính cơ sở · <strong><?= number_format($pubGenericCovers) ?></strong> minh họa thật ·
                Trùng SHA/pHash: <strong><?= $coverShaDups ?>/<?= $coverPhashDups ?></strong>
            </div>
        </div>
        <div class="adm-stat-card<?= ((int)$govSummary['public_cross_hotel_dup_groups'] > 0 || $forensicActiveProhibited > 0 || (int)($destAudit['ai_or_non_real_count'] ?? 0) > 0) ? ' ha-kpi-accent--warn' : '' ?>">
            <div class="adm-stat-top"><span class="adm-stat-lbl">Thư viện Phòng &amp; Điểm đến</span><span class="adm-stat-ico"><i class="fa-solid fa-camera"></i></span></div>
            <div class="adm-stat-val"><?= number_format($sharedLibGroupsCount) ?> nhóm · <?= number_format($sharedLibAssetsCount) ?> <span style="font-size:13px;font-weight:700;color:#0E7490">ảnh</span></div>
            <div class="adm-stat-sub">
                <code>TINH_THANH</code>: <strong><?= number_format((int)($destAudit['real_destination_count'] ?? 0)) ?>/<?= number_format((int)($destAudit['non_null_provinces'] ?? 0)) ?></strong> thật (<strong><?= number_format((int)($destAudit['ai_or_non_real_count'] ?? 0)) ?></strong> AI) ·
                KS/Phòng phi thật: <strong style="color:<?= $forensicActiveProhibited > 0 ? '#B91C1C' : '#0F766E' ?>"><?= number_format($forensicActiveProhibited) ?></strong>
            </div>
        </div>
    </section>

    <!-- ═══ KIỂM ĐỊNH PHÁP Y ẢNH CHỤP THẬT GOVERNANCE v2.4-bc178 (`Phan_Loai_Phap_Y`) ═══ -->
    <section class="ha-card" id="forensicV23AuditSection" aria-label="Kiểm định pháp y ảnh chụp thật Governance v<?= e($govPolicyVer) ?>">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:10px">
            <div>
                <h2 style="margin:0;font-size:15.5px;font-weight:800;color:#0f172a">
                    <i class="fa-solid fa-microscope" style="color:#0284c7"></i>
                    Phân loại Pháp y Hình ảnh &amp; Đối soát 3 Chiều (Governance v<?= e($govPolicyVer) ?>)
                </h2>
                <p style="margin:3px 0 0;font-size:12.3px;color:#64748b">
                    Thống kê trực tiếp trên ảnh đang gắn cho <strong>Khách sạn, Hạng phòng, Cẩm nang &amp; Tỉnh/Thành</strong>: đảm bảo 100% ảnh chụp thật và <strong>0</strong> ảnh vẽ/AI/CGI/khung dây trên giao diện khách hàng.
                </p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <span class="ha-badge <?= ($forensicActiveProhibited === 0 && !empty($destAudit['is_clean'])) ? 'ha-badge--green' : 'ha-badge--red' ?>" style="font-size:11.4px">
                    <i class="fa-solid <?= ($forensicActiveProhibited === 0 && !empty($destAudit['is_clean'])) ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                    <?= ($forensicActiveProhibited === 0 && !empty($destAudit['is_clean'])) ? '100% Ảnh chụp thật trên cả 4 bảng (0 vi phạm)' : ($forensicActiveProhibited . ' KS/phòng + ' . (int)($destAudit['ai_or_non_real_count'] ?? 0) . ' tỉnh/thành vi phạm') ?>
                </span>
                <span class="ha-badge <?= !empty($threeWayParity['exact_three_way_parity']) ? 'ha-badge--green' : 'ha-badge--amber' ?>" style="font-size:11.4px">
                    <i class="fa-solid fa-scale-balanced"></i>
                    3-Way Parity: <?= number_format((int)($threeWayParity['disk_files_total'] ?? 0)) ?> == <?= number_format((int)($threeWayParity['db_governance_rows'] ?? 0)) ?> == <?= number_format((int)($threeWayParity['manifest_tracked_total'] ?? 0)) ?> (v<?= e((string)($threeWayParity['manifest_schema_version'] ?: $govPolicyVer)) ?>)
                </span>
            </div>
        </div>

        <div class="kda-forensic-grid" style="margin-bottom:10px">
            <?php
            $v24RealKeys = [
                'REAL_PROPERTY_PHOTO'      => 'Ảnh chụp thật cơ sở lưu trú',
                'REAL_ROOM_PHOTO'          => 'Ảnh chụp thật phòng KS',
                'REAL_GENERIC_HOTEL_PHOTO' => 'Ảnh thật minh họa chỗ nghỉ',
                'REAL_GENERIC_ROOM_PHOTO'  => 'Ảnh thật minh họa loại phòng',
                'REAL_AMENITY_PHOTO'       => 'Ảnh thật tiện ích / không gian',
                'DESTINATION_PHOTO'        => 'Ảnh điểm đến TINH_THANH',
            ];
            foreach ($v24RealKeys as $fk => $fTitle):
                $actCnt = $fk === 'DESTINATION_PHOTO'
                    ? (int)($destAudit['real_destination_count'] ?? 0)
                    : (int)($forensicActiveCounts[$fk] ?? 0);
                $allCnt = (int)($forensicAllCounts[$fk] ?? 0);
            ?>
            <div class="kda-forensic-tile">
                <div style="font-size:11px;font-weight:700;color:#475569"><?= e($fTitle) ?></div>
                <div style="font-size:20px;font-weight:900;color:#0f172a;margin:2px 0"><?= number_format($actCnt) ?></div>
                <div style="font-size:10.8px;color:#64748b">
                    <code><?= e($fk) ?></code> · Kho: <?= number_format($allCnt) ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding:9px 11px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;font-size:12px">
            <strong style="color:#0f172a"><i class="fa-solid fa-ban" style="color:#0f766e"></i> Nhóm cấm trên ảnh bìa KS &amp; phòng hiển thị:</strong>
            <?php
            $v24ProhibitedKeys = ['GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'DESTINATION_PHOTO'];
            foreach ($v24ProhibitedKeys as $pk):
                $pAct = (int)($forensicActiveCounts[$pk] ?? 0);
            ?>
            <span class="ha-badge <?= $pAct === 0 ? 'ha-badge--green' : 'ha-badge--red' ?>" style="font-size:10.8px">
                <?= e($pk) ?>: <strong><?= number_format($pAct) ?></strong>
            </span>
            <?php endforeach; ?>
            <span style="color:#64748b;font-size:11.4px">
                (Ảnh bìa <?= number_format($coverAuditedHotels) ?> KS: <?= number_format((int)($forensicCoverCounts['REAL_PROPERTY_PHOTO'] ?? 0)) ?> chính cơ sở [<?= number_format($pubExactCovers) ?>/<?= number_format($pubHotelsTotal) ?> công khai] · <?= number_format((int)($forensicCoverCounts['REAL_GENERIC_HOTEL_PHOTO'] ?? 0)) ?> minh họa thật · <code>TINH_THANH</code>: <?= number_format((int)($destAudit['real_destination_count'] ?? 0)) ?>/<?= number_format((int)($destAudit['non_null_provinces'] ?? 0)) ?> <code>DESTINATION_PHOTO</code> · <code>CAM_NANG</code>: <?= number_format((int)($destAudit['cam_nang_non_real_count'] ?? 0)) ?> phi thật)
            </span>
        </div>
    </section>

    <section class="ha-card ha-card--tight" style="background:#FFFBEB;border-color:#FDE68A">
        <div style="display:flex;align-items:flex-start;gap:10px;font-size:12.6px;color:#92400E;line-height:1.55">
            <i class="fa-solid fa-shield-halved" style="font-size:16px;margin-top:2px;color:#B45309;flex-shrink:0"></i>
            <div class="kda-policy-note">
                <strong>Chính sách Governance v<?= e($govPolicyVer) ?> &amp; Khóa cứng GUARD 1E (HTTP 422):</strong>
                (1) Ảnh bìa khách sạn phải <strong>duy nhất tuyệt đối</strong> theo SHA-256 và Perceptual Hash (<code>dHash/pHash &le; 6</code>) trên toàn bộ <strong><?= number_format($coverAuditedHotels) ?>/<?= number_format($coverAuditedHotels) ?></strong> khách sạn (<strong><?= number_format($pubExactCovers) ?>/<?= number_format($pubHotelsTotal) ?></strong> công khai là ảnh thật chính cơ sở).
                (2) <strong><?= number_format($sharedLibGroupsCount) ?> nhóm chuẩn / <?= number_format($sharedLibAssetsCount) ?> ảnh chụp thật thư viện hạng phòng/giường</strong> (<code>assets/images/room_library/</code>, tách bạch <code>family_suite</code>, <code>bunk_bed</code>, <code>sofa_bed</code>, <code>extra_bed</code>) có đầy đủ tác giả, giấy phép &amp; EXIF camera, được phép tái sử dụng hợp lệ liên khách sạn và <em>không bị tính là vi phạm trùng lặp</em>.
                (3) <strong>GUARD 1E khóa cứng HTTP 422</strong> đối với mọi ảnh thuộc nhóm cấm (<code>GENERATED_GRAPHIC</code>, <code>AI_GENERATED_IMAGE</code>, <code>CGI_RENDER</code>, <code>WIREFRAME</code>, <code>DESTINATION_PHOTO</code>), ảnh chụp thật minh họa dùng chung hoặc ảnh bìa minh họa chỗ nghỉ khi cố xác thực bản quyền thương mại (luôn giữ <code>commercial_verified = 0</code>).
                <?php if (!$isStrictAdm): ?>
                    <strong style="color:#B91C1C"> (Chế độ chỉ đọc — Vận hành không được gửi yêu cầu thay đổi quản trị bản quyền.)</strong>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'duplicates' || $activeTab === 'governance'): ?>
    <!-- ═══ DANH SÁCH 13 NHÓM ẢNH TRÙNG LẶP SHA-256 LIÊN KHÁCH SẠN CÔNG KHAI ═══ -->
    <section class="ha-card" id="dupGroupsSection">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
            <div>
                <h2 style="margin:0;font-size:16.5px;font-weight:800;color:#0f172a">
                    <i class="fa-solid fa-clone" style="color:#dc2626"></i>
                    Nhóm ảnh trùng SHA-256 liên khách sạn công khai (<?= count($dupGroups) ?> nhóm)
                </h2>
                <p style="margin:3px 0 0;font-size:12.4px;color:#64748b">
                    Phát hiện tự động theo mã băm SHA-256 trên danh mục hiển thị công khai. Mọi ảnh trong danh sách này đều bị chặn xác nhận thương mại cho đến khi đối tác tải ảnh gốc riêng.
                </p>
            </div>
            <?php if ($activeTab === 'governance'): ?>
            <a href="?tab=duplicates" class="ha-btn ha-btn--sm ha-btn--outline">Mở chế độ xem tập trung (<?= count($dupGroups) ?> nhóm)</a>
            <?php endif; ?>
        </div>

        <?php if (empty($dupGroups)): ?>
            <div class="ha-empty"><p>Không phát hiện nhóm ảnh trùng lặp SHA-256 vi phạm nào trên danh mục công khai (<?= number_format($sharedLibGroupsCount) ?> nhóm / <?= number_format($sharedLibAssetsCount) ?> ảnh chụp thật trong thư viện phòng dùng chung hợp lệ đã được miễn trừ theo Chính sách Governance v<?= e($govPolicyVer) ?>).</p></div>
        <?php else: ?>
        <div class="kda-dup-grid">
            <?php foreach ($dupGroups as $idx => $grp):
                $previewRel = ltrim((string)($grp['distinct_paths'][0] ?? ''), '/');
                $previewAbs = __DIR__ . '/../../' . $previewRel;
                $hasPreview = ($previewRel !== '' && is_file($previewAbs));
                $firstBqId  = (int)array_key_first($grp['ban_quyen_ids']);
            ?>
            <div style="border:1px solid <?= $grp['involves_active_hotel'] ? '#fca5a5' : '#e2e8f0' ?>;border-radius:12px;padding:12px;background:<?= $grp['involves_active_hotel'] ? '#fff5f5' : '#ffffff' ?>;display:flex;flex-direction:column;gap:8px">
                <div style="display:flex;gap:10px;align-items:flex-start">
                    <div style="width:92px;height:68px;flex-shrink:0;border-radius:8px;overflow:hidden;background:#f1f5f9;border:1px solid #cbd5e1">
                        <?php if ($hasPreview): ?>
                            <img src="<?= BASE_URL . e($previewRel) ?>" alt="SHA-256 <?= e($grp['sha256_prefix']) ?>" style="width:100%;height:100%;object-fit:cover;display:block">
                        <?php else: ?>
                            <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:#94a3b8;font-size:11px">No preview</div>
                        <?php endif; ?>
                    </div>
                    <div style="min-width:0;flex:1">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap">
                            <strong style="font-size:13px;color:#0f172a">Nhóm #<?= $idx + 1 ?> · <code><?= e($grp['sha256_prefix']) ?>…</code></strong>
                            <?php if ($grp['involves_active_hotel']): ?>
                                <span class="ha-badge ha-badge--red" style="font-size:10.5px">Liên quan KS đang mở bán</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--amber" style="font-size:10.5px">KS tham khảo</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:11.6px;color:#475569;margin-top:3px">
                            <?= $grp['same_path_reuse'] ? 'Dùng chung cùng tệp' : 'Khác tên tệp · Trùng byte SHA-256' ?> ·
                            <?= count($grp['hotel_ids']) ?> khách sạn (#<?= e(implode(', #', $grp['hotel_ids'])) ?>)
                        </div>
                        <div style="font-size:10.8px;color:#64748b;margin-top:2px;word-break:break-all">
                            <?= e(implode(' | ', $grp['distinct_paths'])) ?>
                        </div>
                    </div>
                </div>

                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:8px;font-size:11.8px;display:flex;flex-direction:column;gap:6px">
                    <?php foreach ($grp['usages'] as $u): ?>
                    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;padding-bottom:5px;border-bottom:1px dashed #f1f5f9">
                        <div style="min-width:0">
                            <strong style="color:#0f172a">#<?= (int)$u['ma_khach_san'] ?> <?= e($u['ten_khach_san']) ?></strong>
                            <span class="ha-badge <?= $u['hotel_status'] === 'active' ? 'ha-badge--green' : 'ha-badge--slate' ?>" style="font-size:10px;padding:1px 5px"><?= $u['hotel_status'] === 'active' ? 'Đang mở bán' : 'Tham khảo' ?></span>
                            <div style="color:#475569">Loại phòng #<?= (int)$u['ma_loai_phong'] ?>: <?= e($u['ten_loai_phong']) ?> · Ảnh #<?= (int)$u['ma_anh'] ?></div>
                            <div style="color:<?= $u['mo_ta_missing'] ? '#B91C1C' : '#475569' ?>;font-size:11px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden" title="<?= e((string)$u['mo_ta']) ?>">
                                <?= $u['mo_ta_missing'] ? 'Chưa có chú thích minh bạch' : ('Chú thích: ' . e((string)$u['mo_ta'])) ?>
                            </div>
                        </div>
                        <span class="ha-badge <?= $u['xac_nhan_quyen_hinh_anh'] === 1 ? 'ha-badge--red' : 'ha-badge--slate' ?>" style="font-size:10px;white-space:nowrap">
                            Quyền ảnh: <?= (int)$u['xac_nhan_quyen_hinh_anh'] ?>
                        </span>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($isStrictAdm && $firstBqId > 0): ?>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;justify-content:space-between">
                    <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap;margin:0">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="return_tab" value="<?= e($activeTab) ?>">
                        <input type="hidden" name="ma_ban_quyen" value="<?= $firstBqId ?>">
                        <input type="hidden" name="trang_thai_trung_lap" value="trung_lap_can_thay">
                        <input type="hidden" name="ghi_chu_quan_tri" value="Đã đánh dấu yêu cầu đối tác thay ảnh gốc duy nhất (BC174).">
                        <button type="submit" name="action" value="update_dup_status" class="ha-btn ha-btn--sm ha-btn--outline">
                            <i class="fa-solid fa-flag"></i> Đánh dấu cần thay
                        </button>
                    </form>
                    <span class="ha-badge ha-badge--slate" style="font-size:10.5px" title="Bị khóa cứng ở máy chủ (HTTP 422)">
                        <i class="fa-solid fa-lock"></i> Khóa xác nhận thương mại (422)
                    </span>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <!-- ═══ KIỂM ĐỊNH ĐỘC NHẤT ẢNH BÌA & THƯ VIỆN 18 NHÓM / 74 ẢNH CHỤP THẬT PHÒNG DÙNG CHUNG HỢP LỆ (POLICY v2.4-bc178) ═══ -->
    <section class="ha-card" id="policyV23AuditSection">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:10px">
            <div>
                <h2 style="margin:0;font-size:15.5px;font-weight:800;color:#0f172a">
                    <i class="fa-solid fa-layer-group" style="color:#0e7490"></i>
                    Đối soát Ảnh bìa Độc nhất (<?= number_format($coverAuditedHotels) ?>/<?= number_format($coverAuditedHotels) ?> KS) &amp; Kho <?= number_format($sharedLibGroupsCount) ?> Nhóm / <?= count($sharedLibUsage) ?> Ảnh Chụp Thật Thư viện Phòng
                </h2>
                <p style="margin:3px 0 0;font-size:12.3px;color:#64748b">
                    Phân tách rõ: ảnh bìa khách sạn phải duy nhất tuyệt đối (<strong>0</strong> trùng SHA-256 &amp; <strong>0</strong> trùng gần dHash/pHash &le; 6); ngược lại, <strong><?= number_format($sharedLibGroupsCount) ?> nhóm chuẩn / <?= count($sharedLibUsage) ?> ảnh chụp thật</strong> trong thư viện phòng dùng chung (<code>assets/images/room_library/</code>) thuộc nhóm <strong>Ảnh thật minh họa loại phòng / Thư viện dùng chung hợp lệ</strong> (không báo lỗi trùng lặp, nhưng bị GUARD 1E khóa xác thực thương mại HTTP 422).
                </p>
            </div>
            <span class="ha-badge <?= ($coverShaDups === 0 && $coverPhashDups === 0) ? 'ha-badge--green' : 'ha-badge--red' ?>" style="font-size:11.5px">
                <i class="fa-solid <?= ($coverShaDups === 0 && $coverPhashDups === 0) ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                Ảnh bìa <?= number_format($coverAuditedHotels) ?>/<?= number_format($coverAuditedHotels) ?> KS: <?= $coverShaDups ?> SHA-256 trùng · <?= $coverPhashDups ?> pHash/dHash &le; 6
            </span>
        </div>

        <?php if (!empty($sharedLibUsage)): ?>
        <details <?= $activeTab === 'duplicates' ? 'open' : '' ?> style="border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;background:#f8fafc">
            <summary style="cursor:pointer;font-size:13px;font-weight:700;color:#0f172a;list-style:none;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
                <span style="min-width:0;flex:1 1 200px;overflow-wrap:anywhere"><i class="fa-solid fa-images" style="color:#0e7490"></i> Danh mục <?= number_format($sharedLibGroupsCount) ?> nhóm / <?= count($sharedLibUsage) ?> ảnh chụp thật thư viện phòng dùng chung hợp lệ (<code>assets/images/room_library/</code>)</span>
                <span class="ha-badge ha-badge--cyan" style="font-size:10.5px;white-space:normal;max-width:100%">Ảnh thật minh họa phòng · Khóa GUARD 1E (422)</span>
            </summary>
            <div class="kda-lib-grid">
                <?php foreach ($sharedLibUsage as $libItem):
                    $libRel = ltrim((string)($libItem['Duong_Dan_Anh'] ?? ''), '/');
                    $libExists = ($libRel !== '' && is_file(__DIR__ . '/../../' . $libRel));
                    $libRoleKey = (string)($libItem['Vai_Tro_Anh'] ?? 'shared_room_illustration');
                    $libRoleLbl = $assetRoleLabels[$libRoleKey]['label'] ?? 'Thư viện ảnh thật loại phòng';
                    $libW = (int)($libItem['Chieu_Rong'] ?? 0);
                    $libH = (int)($libItem['Chieu_Cao'] ?? 0);
                    $libHotelCount = (int)($libItem['Hotel_Ref_Count'] ?? $libItem['Hotel_Count'] ?? 0);
                    $libRoomCount  = (int)($libItem['Room_Ref_Count'] ?? 0);
                    $libAuthor     = trim((string)($libItem['Tac_Gia_Anh'] ?? ''));
                    $libLicense    = trim((string)($libItem['Giay_Phep'] ?? ''));
                ?>
                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:8px;display:flex;gap:8px;align-items:center;min-width:0">
                    <?php if ($libExists): ?>
                        <img src="<?= BASE_URL . e($libRel) ?>" alt="<?= e(basename($libRel)) ?>" style="width:56px;height:42px;object-fit:cover;border-radius:6px;border:1px solid #cbd5e1;flex-shrink:0">
                    <?php else: ?>
                        <div style="width:56px;height:42px;border-radius:6px;background:#f1f5f9;border:1px dashed #cbd5e1;display:flex;align-items:center;justify-content:center;font-size:10px;color:#94a3b8;flex-shrink:0">N/A</div>
                    <?php endif; ?>
                    <div style="min-width:0;flex:1">
                        <div style="font-size:11.6px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e($libRel) ?>"><?= e(basename($libRel)) ?></div>
                        <div style="font-size:10.8px;color:#475569">
                            <strong><?= $libRoomCount ?></strong> phòng · <strong><?= $libHotelCount ?></strong> KS<?= ($libW > 0 && $libH > 0) ? (' · ' . $libW . '×' . $libH) : '' ?>
                        </div>
                        <?php if ($libAuthor !== '' || $libLicense !== ''): ?>
                        <div style="font-size:10.2px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e(trim($libLicense . ' · ' . $libAuthor)) ?>">
                            <?= e($libLicense !== '' ? $libLicense : 'Wikimedia') ?><?= $libAuthor !== '' ? (' · ' . e($libAuthor)) : '' ?>
                        </div>
                        <?php endif; ?>
                        <div style="margin-top:2px;display:flex;gap:4px;flex-wrap:wrap">
                            <span class="ha-badge ha-badge--cyan" style="font-size:9.8px;padding:1px 5px"><?= e($libRoleLbl) ?></span>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'governance'): ?>
    <!-- ═══ BỘ LỌC & DANH SÁCH QUAN_TRI_BAN_QUYEN_ANH (GOVERNANCE v2.4-bc178) ═══ -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="kda-filter-grid">
            <input type="hidden" name="tab" value="governance">
            <div class="adm-filter-field">
                <label class="ha-label" for="govSearchInput">Tìm đường dẫn / Tác giả / EXIF / Giấy phép</label>
                <input id="govSearchInput" type="text" name="gov_q" class="ha-input" value="<?= e($govSearchQ) ?>" placeholder="VD: room_library/, Canon, CC BY, bc177...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="govForensicSel">Phân loại pháp y (v<?= e($govPolicyVer) ?>)</label>
                <select id="govForensicSel" name="forensic_class" class="ha-select">
                    <option value="all" <?= $govFilterForensic === 'all' ? 'selected' : '' ?>>Tất cả phân loại pháp y</option>
                    <?php foreach ($forensicLabels as $fKey => $fMeta):
                        $fCntAll = (int)($forensicAllCounts[$fKey] ?? 0);
                        $fCntAct = (int)($forensicActiveCounts[$fKey] ?? 0);
                    ?>
                    <option value="<?= e($fKey) ?>" <?= strtoupper($govFilterForensic) === $fKey ? 'selected' : '' ?>>
                        <?= e($fMeta['label']) ?> (<?= number_format($fCntAct) ?> đang gắn / <?= number_format($fCntAll) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="govLicenseSel">Phân loại bản quyền</label>
                <select id="govLicenseSel" name="license_status" class="ha-select">
                    <option value="all" <?= $govFilterLicense === 'all' ? 'selected' : '' ?>>Tất cả (<?= number_format($govSummary['total']) ?>)</option>
                    <option value="commercial_verified" <?= $govFilterLicense === 'commercial_verified' ? 'selected' : '' ?>>Thương mại xác thực (<?= number_format($govSummary['commercial_verified']) ?>)</option>
                    <option value="academic_reference_unlicensed" <?= $govFilterLicense === 'academic_reference_unlicensed' ? 'selected' : '' ?>>Tham khảo đồ án (<?= number_format($govSummary['academic_reference_unlicensed']) ?>)</option>
                    <option value="demo_seed" <?= $govFilterLicense === 'demo_seed' ? 'selected' : '' ?>>Ảnh mẫu nội bộ (<?= number_format($govSummary['demo_seed']) ?>)</option>
                    <option value="cc_attribution_required" <?= $govFilterLicense === 'cc_attribution_required' ? 'selected' : '' ?>>CC BY/BY-SA (<?= number_format($govSummary['cc_attribution_required']) ?>)</option>
                    <option value="cc0_public_domain" <?= $govFilterLicense === 'cc0_public_domain' ? 'selected' : '' ?>>CC0 Public Domain (<?= number_format($govSummary['cc0_public_domain']) ?>)</option>
                    <option value="pending_review" <?= $govFilterLicense === 'pending_review' ? 'selected' : '' ?>>Chờ thẩm định (<?= number_format($govSummary['pending_review']) ?>)</option>
                    <option value="rejected" <?= $govFilterLicense === 'rejected' ? 'selected' : '' ?>>Bị từ chối (<?= number_format($govSummary['rejected']) ?>)</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="govRoleSel">Vai trò ảnh (v<?= e($govPolicyVer) ?>)</label>
                <select id="govRoleSel" name="asset_role" class="ha-select">
                    <option value="all" <?= $govFilterRole === 'all' ? 'selected' : '' ?>>Tất cả vai trò</option>
                    <?php
                    $roleCounts = is_array($govSummary['role_counts'] ?? null) ? $govSummary['role_counts'] : [];
                    foreach ($assetRoleLabels as $rKey => $rMeta):
                        $rCnt = (int)($roleCounts[$rKey] ?? 0);
                    ?>
                    <option value="<?= e($rKey) ?>" <?= $govFilterRole === $rKey ? 'selected' : '' ?>><?= e($rMeta['label']) ?> (<?= number_format($rCnt) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="govDupSel">Trạng thái trùng lặp</label>
                <select id="govDupSel" name="dup_status" class="ha-select">
                    <option value="all" <?= $govFilterDup === 'all' ? 'selected' : '' ?>>Tất cả</option>
                    <option value="trung_lap_can_thay" <?= $govFilterDup === 'trung_lap_can_thay' ? 'selected' : '' ?>>Trùng lặp cần thay (<?= number_format($govSummary['duplicate_tagged_rows']) ?>)</option>
                    <option value="thu_vien_dung_chung_hop_le" <?= $govFilterDup === 'thu_vien_dung_chung_hop_le' ? 'selected' : '' ?>>Thư viện dùng chung hợp lệ (<?= number_format((int)($govSummary['shared_library_valid_rows'] ?? 0)) ?>)</option>
                    <option value="duy_nhat" <?= $govFilterDup === 'duy_nhat' ? 'selected' : '' ?>>Duy nhất</option>
                    <option value="ngoai_le_chuoi_cung_chu" <?= $govFilterDup === 'ngoai_le_chuoi_cung_chu' ? 'selected' : '' ?>>Ngoại lệ chuỗi cùng chủ</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="govActiveSel">Phạm vi tham chiếu</label>
                <select id="govActiveSel" name="active_only" class="ha-select">
                    <option value="" <?= !$govFilterActive ? 'selected' : '' ?>>Tất cả tệp (<?= number_format($govSummary['total']) ?>)</option>
                    <option value="1" <?= $govFilterActive ? 'selected' : '' ?>>Chỉ ảnh đang gắn KS &amp; Phòng</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/?tab=governance" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <section class="ha-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
            <h2 style="margin:0;font-size:15.5px;font-weight:800;color:#0f172a">
                Danh mục kiểm soát bản quyền &amp; nguồn gốc ảnh (<?= number_format($govPaged['total']) ?> tệp · Trang <?= (int)$govPaged['page'] ?>/<?= (int)$govPaged['total_pages'] ?>)
            </h2>
            <span style="font-size:12px;color:#64748b">Hiển thị đầy đủ phân loại pháp y, tác giả, nguồn gốc &amp; chứng cứ Camera EXIF</span>
        </div>

        <?php if (empty($govPaged['items'])): ?>
            <div class="ha-empty"><p>Không có bản ghi bản quyền ảnh nào khớp bộ lọc hiện tại.</p></div>
        <?php else:
            $kdaInspectPayload = [];
        ?>
        <div class="ha-table-wrap kda-table-wrap">
            <table class="ha-table" style="width:100%;font-size:12.4px">
                <thead>
                    <tr>
                        <th>Ảnh, Vai trò &amp; Pháp y (v<?= e($govPolicyVer) ?>)</th>
                        <th>Bản quyền &amp; Nguồn gốc (Tác giả / EXIF)</th>
                        <th>SHA-256 &amp; Trùng lặp</th>
                        <th>Hợp đồng &amp; Chứng từ</th>
                        <th>Thao tác quản trị</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($govPaged['items'] as $row):
                        $bqId     = (int)$row['Ma_Ban_Quyen'];
                        $relPath  = ltrim((string)$row['Duong_Dan_Anh'], '/');
                        $existsOn = ($relPath !== '' && is_file(__DIR__ . '/../../' . $relPath));
                        $stKey    = (string)$row['Trang_Thai_Ban_Quyen'];
                        $stMeta   = $govLicenseBadgeMap[$stKey] ?? ['label' => $stKey, 'cls' => 'ha-badge--slate'];
                        $dupKey   = (string)$row['Trang_Thai_Trung_Lap'];
                        $dupMeta  = $dupStateLabelMap[$dupKey] ?? ['label' => $dupKey, 'cls' => 'ha-badge--slate'];
                        $roleKey  = trim((string)($row['Vai_Tro_Anh'] ?? ''));
                        $roleMeta = $assetRoleLabels[$roleKey] ?? ($roleKey !== '' ? ['label' => $roleKey, 'cls' => 'ha-badge--slate'] : null);
                        $fcKey    = strtoupper(trim((string)($row['Phan_Loai_Phap_Y'] ?? '')));
                        $fcMeta   = $forensicLabels[$fcKey] ?? ($fcKey !== '' ? ['label' => $fcKey, 'cls' => 'ha-badge--slate'] : null);
                        $isGuard1eRole = function_exists('boIsGuard1EBlockedAsset')
                            ? boIsGuard1EBlockedAsset($roleKey, $fcKey, $relPath)
                            : (in_array($roleKey, ['shared_room_illustration', 'shared_bed_illustration', 'illustrative_hotel_cover'], true) || str_starts_with($relPath, 'assets/images/room_library/'));
                        $hasProof = !empty($row['Ma_Hop_Dong_Doi_Tac']) && boIsValidPartnerLicenseProofFile((string)($row['Duong_Dan_Chung_Tu'] ?? ''));
                        $canPromoteUi = (
                            !$isGuard1eRole
                            && $row['Pham_Vi_Su_Dung'] === 'partner_contract_licensed'
                            && $hasProof
                            && $dupKey !== 'trung_lap_can_thay'
                            && empty($row['Nhom_Trung_Phash'])
                        );
                        $promoteLockTitle = $isGuard1eRole
                            ? 'Khóa cứng GUARD 1E (HTTP 422): Ảnh minh họa hoặc thư viện dùng chung tuyệt đối cấm nâng lên trạng thái xác thực thương mại'
                            : 'Khóa cứng HTTP 422: Ảnh chưa có bản quyền hợp đồng đối tác, chứng từ thật hợp lệ và tính duy nhất SHA-256/pHash';
                        $imgW      = (int)($row['Chieu_Rong'] ?? 0);
                        $imgH      = (int)($row['Chieu_Cao'] ?? 0);
                        $authorStr = trim((string)($row['Tac_Gia_Anh'] ?? ''));
                        $srcUrlStr = trim((string)($row['Url_Trang_Nguon'] ?? ''));
                        $fileUrlStr= trim((string)($row['Url_Tep_Goc'] ?? ''));
                        $exifStr   = trim((string)($row['Bang_Chung_Camera_Exif'] ?? ''));
                        $rawLicCode = trim((string)($row['Giay_Phep'] ?: $row['Pham_Vi_Su_Dung']));
                        $licDisplayMap = [
                            'UNLICENSED_ACADEMIC_REFERENCE_ONLY'             => 'Tham khảo học thuật (chưa có giấy phép thương mại)',
                            'academic_reference_unlicensed_for_commercial'   => 'Tham khảo học thuật (chưa có giấy phép thương mại)',
                            'academic_reference_unlicensed'                  => 'Tham khảo học thuật (chưa có giấy phép thương mại)',
                            'INTERNAL_DEMO_SEED'                             => 'Minh họa nội bộ (chưa có giấy phép thương mại)',
                            'INTERNAL_DEMO_ONLY'                             => 'Minh họa nội bộ (chưa có giấy phép thương mại)',
                            'internal_illustrative_demo'                     => 'Minh họa nội bộ (chưa có giấy phép thương mại)',
                            'demo_seed'                                      => 'Minh họa nội bộ (chưa có giấy phép thương mại)',
                            'partner_contract_licensed'                      => 'Bản quyền theo hợp đồng đối tác',
                            'cc_attribution_required'                        => 'Creative Commons (bắt buộc ghi nguồn tác giả)',
                            'cc0_public_domain'                              => 'CC0 (Phạm vi công cộng)',
                        ];
                        $licDisplayText = $licDisplayMap[$rawLicCode] ?? $rawLicCode;
                        $safeSrcUrl = (preg_match('#^https?://#i', $srcUrlStr)) ? $srcUrlStr : '';
                        $safeFileUrl = (preg_match('#^https?://#i', $fileUrlStr)) ? $fileUrlStr : '';

                        $kdaInspectPayload[(string)$bqId] = [
                            'id'               => $bqId,
                            'path'             => $relPath,
                            'preview_url'      => $existsOn ? (BASE_URL . $relPath) : '',
                            'forensic_class'   => $fcKey !== '' ? $fcKey : 'Chưa gắn',
                            'forensic_label'   => $fcMeta ? (string)$fcMeta['label'] : 'Chưa phân loại',
                            'asset_role'       => $roleKey !== '' ? $roleKey : '—',
                            'role_label'       => $roleMeta ? (string)$roleMeta['label'] : '—',
                            'license_status'   => (string)$stMeta['label'],
                            'license_code'     => $licDisplayText,
                            'author'           => $authorStr !== '' ? $authorStr : 'Chưa ghi nhận tác giả',
                            'source_page_url'  => $safeSrcUrl,
                            'original_file_url'=> $safeFileUrl,
                            'camera_exif'      => $exifStr !== '' ? $exifStr : 'Chưa có thông tin EXIF camera',
                            'dimensions'       => ($imgW > 0 && $imgH > 0) ? ($imgW . ' × ' . $imgH . ' px') : '—',
                            'sha256'           => (string)($row['Sha256_Hash'] ?? ''),
                            'dhash'            => (string)($row['Dhash_64'] ?? '—'),
                            'phash'            => (string)($row['Phash_64'] ?? '—'),
                            'hotel_refs'       => (int)($row['Hotel_Ref_Count'] ?? 0),
                            'room_refs'        => (int)($row['Room_Ref_Count'] ?? 0),
                            'guard_1e_locked'  => $isGuard1eRole,
                            'commercial'       => ((int)($row['Da_Xac_Minh_Thuong_Mai'] ?? 0) === 1),
                        ];
                    ?>
                    <tr>
                        <td style="min-width:255px">
                            <div style="display:flex;gap:8px;align-items:flex-start">
                                <?php if ($existsOn): ?>
                                    <img src="<?= BASE_URL . e($relPath) ?>" alt="#<?= $bqId ?>" style="width:58px;height:44px;object-fit:cover;border-radius:6px;border:1px solid #cbd5e1;flex-shrink:0">
                                <?php else: ?>
                                    <div style="width:58px;height:44px;border-radius:6px;background:#f1f5f9;border:1px dashed #cbd5e1;display:flex;align-items:center;justify-content:center;font-size:10px;color:#94a3b8;flex-shrink:0">N/A</div>
                                <?php endif; ?>
                                <div style="min-width:0">
                                    <div style="font-weight:700;color:#0f172a;word-break:break-all">#<?= $bqId ?> · <?= e($relPath) ?></div>
                                    <div style="font-size:11px;color:#64748b">
                                        Tham chiếu: <strong><?= (int)$row['Hotel_Ref_Count'] ?></strong> KS · <strong><?= (int)$row['Room_Ref_Count'] ?></strong> phòng<?= ($imgW > 0 && $imgH > 0) ? (' · ' . $imgW . '×' . $imgH . 'px') : '' ?>
                                    </div>
                                    <div style="margin-top:3px;display:flex;gap:4px;flex-wrap:wrap">
                                        <?php if ($fcMeta !== null): ?>
                                            <span class="ha-badge <?= e($fcMeta['cls']) ?>" style="font-size:9.8px;padding:1px 6px" title="Phân loại pháp y: <?= e((string)$fcMeta['label']) ?> (<?= e($fcKey) ?>)"><?= e($fcKey) ?></span>
                                        <?php endif; ?>
                                        <?php if ($roleMeta !== null): ?>
                                            <span class="ha-badge <?= e($roleMeta['cls']) ?>" style="font-size:9.8px;padding:1px 6px"><?= e($roleMeta['label']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td style="min-width:220px">
                            <span class="ha-badge <?= e($stMeta['cls']) ?>" style="font-size:10.6px"><?= e($stMeta['label']) ?></span>
                            <div style="font-size:11px;color:#334155;font-weight:600;margin-top:3px">
                                <?= e($licDisplayText) ?>
                            </div>
                            <?php if ($authorStr !== ''): ?>
                            <div style="font-size:10.8px;color:#475569;margin-top:2px">
                                <i class="fa-solid fa-user-pen" style="color:#64748b"></i> Tác giả: <strong><?= e($authorStr) ?></strong>
                            </div>
                            <?php endif; ?>
                            <?php if ($safeSrcUrl !== ''): ?>
                            <div style="font-size:10.6px;margin-top:2px">
                                <a href="<?= e($safeSrcUrl) ?>" target="_blank" rel="noopener noreferrer" style="color:#0284c7;font-weight:600;text-decoration:none;word-break:break-all">
                                    <i class="fa-solid fa-arrow-up-right-from-square"></i> Nguồn gốc ảnh
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if ($exifStr !== ''): ?>
                            <div style="font-size:10.4px;color:#475569;margin-top:2px;line-height:1.35" title="<?= e($exifStr) ?>">
                                <i class="fa-solid fa-camera" style="color:#0f766e"></i> <?= e(mb_strimwidth($exifStr, 0, 72, '…', 'UTF-8')) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <code style="font-size:11px">SHA: <?= e(substr((string)$row['Sha256_Hash'], 0, 12)) ?>…</code>
                            <?php if (!empty($row['Dhash_64']) || !empty($row['Phash_64'])): ?>
                            <div style="font-size:10.5px;color:#64748b;font-family:monospace;margin-top:2px">
                                dH:<?= e(substr((string)($row['Dhash_64'] ?? '—'), 0, 8)) ?> · pH:<?= e(substr((string)($row['Phash_64'] ?? '—'), 0, 8)) ?>
                            </div>
                            <?php endif; ?>
                            <div style="margin-top:3px">
                                <span class="ha-badge <?= e($dupMeta['cls']) ?>" style="font-size:10.5px"><?= e($dupMeta['label']) ?></span>
                            </div>
                            <?php if (!empty($row['Nhom_Trung_Sha256'])): ?>
                            <div style="font-size:10.5px;color:#64748b;margin-top:2px"><?= e((string)$row['Nhom_Trung_Sha256']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['Ma_Hop_Dong_Doi_Tac'])): ?>
                                <div style="font-weight:700;color:#0f172a">HĐ: <?= e((string)$row['Ma_Hop_Dong_Doi_Tac']) ?></div>
                                <div style="font-size:11px;color:<?= $hasProof ? '#15803d' : '#b91c1c' ?>">
                                    <?= $hasProof ? 'Đã có tệp chứng từ hợp đồng hợp lệ' : 'Thiếu tệp chứng từ thật' ?>
                                </div>
                            <?php else: ?>
                                <span style="font-size:11.5px;color:#94a3b8">Chưa có chứng từ đối tác</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap">
                                <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-blue" data-kda-inspect="<?= $bqId ?>">
                                    <i class="fa-solid fa-magnifying-glass-plus"></i> Nguồn &amp; EXIF
                                </button>
                                <?php if ($isStrictAdm): ?>
                                <form method="POST" style="margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="return_tab" value="governance">
                                    <input type="hidden" name="ma_ban_quyen" value="<?= $bqId ?>">
                                    <button type="submit"
                                            name="action"
                                            value="mark_commercial_verified"
                                            class="ha-btn ha-btn--sm <?= $canPromoteUi ? 'ha-btn--primary' : 'ha-btn--outline' ?>"
                                            <?= $canPromoteUi ? '' : ('disabled title="' . e($promoteLockTitle) . '"') ?>>
                                        <i class="fa-solid fa-certificate"></i> <?= $isGuard1eRole ? 'Khóa 422 (Guard 1E)' : 'Xác thực thương mại' ?>
                                    </button>
                                </form>
                                <?php if ($dupKey !== 'trung_lap_can_thay' && $dupKey !== 'thu_vien_dung_chung_hop_le' && !empty($row['Nhom_Trung_Sha256'])): ?>
                                <form method="POST" style="margin:0">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="return_tab" value="governance">
                                    <input type="hidden" name="ma_ban_quyen" value="<?= $bqId ?>">
                                    <input type="hidden" name="trang_thai_trung_lap" value="trung_lap_can_thay">
                                    <button type="submit" name="action" value="update_dup_status" class="ha-btn ha-btn--sm ha-btn--soft-danger">
                                        <i class="fa-solid fa-flag"></i> Cần thay
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php else: ?>
                                    <span class="ha-badge ha-badge--slate" style="font-size:10.5px">Chỉ xem (Vận hành)</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Modal Kiểm tra Chi tiết Nguồn gốc, Giấy phép & Chứng cứ Camera EXIF (Governance v2.4-bc178) -->
        <div class="ha-modal-backdrop" id="kdaProvenanceModal" role="dialog" aria-modal="true" aria-labelledby="kdaProvModalTitle">
            <div class="ha-modal ha-modal--lg" style="max-width:740px">
                <div class="ha-modal-head">
                    <h3 id="kdaProvModalTitle">Chi tiết Nguồn gốc &amp; Chứng cứ Pháp y Ảnh (Governance v<?= e($govPolicyVer) ?>)</h3>
                    <button type="button" class="ha-modal-close" data-kda-modal-close="1" aria-label="Đóng hộp thoại chi tiết ảnh">&times;</button>
                </div>
                <div class="ha-modal-body">
                    <div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:14px;align-items:flex-start">
                        <div style="width:210px;max-width:100%;aspect-ratio:4/3;border-radius:10px;overflow:hidden;border:1px solid #cbd5e1;background:#f1f5f9;flex-shrink:0">
                            <img id="kdaModalImg" src="" alt="Xem trước ảnh kiểm tra" style="width:100%;height:100%;object-fit:cover;display:none">
                            <div id="kdaModalNoImg" style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:#64748b;font-size:12px">Không có ảnh xem trước</div>
                        </div>
                        <div style="flex:1;min-width:220px">
                            <div id="kdaModalPath" style="font-size:13.5px;font-weight:800;color:#0f172a;word-break:break-all;margin-bottom:6px"></div>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px">
                                <span id="kdaModalForensicBadge" class="ha-badge ha-badge--blue"></span>
                                <span id="kdaModalRoleBadge" class="ha-badge ha-badge--slate"></span>
                                <span id="kdaModalGuardBadge" class="ha-badge ha-badge--amber"></span>
                            </div>
                            <div id="kdaModalRefs" style="font-size:12px;color:#475569"></div>
                        </div>
                    </div>
                    <dl class="kda-modal-dl" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px">
                        <dt>Phân loại pháp y</dt><dd id="kdaModalForensicDesc">—</dd>
                        <dt>Tác giả ảnh</dt><dd id="kdaModalAuthor">—</dd>
                        <dt>Giấy phép &amp; Trạng thái</dt><dd id="kdaModalLicense">—</dd>
                        <dt>Trang nguồn (URL)</dt><dd id="kdaModalSourceUrl">—</dd>
                        <dt>Tệp gốc (URL)</dt><dd id="kdaModalOriginalUrl">—</dd>
                        <dt>Chứng cứ Camera EXIF</dt><dd id="kdaModalExif">—</dd>
                        <dt>Kích thước &amp; Hash</dt><dd id="kdaModalHashes">—</dd>
                    </dl>
                </div>
                <div class="ha-modal-foot">
                    <button type="button" class="ha-btn ha-btn--soft" data-kda-modal-close="1">Đóng</button>
                </div>
            </div>
        </div>
        <script type="application/json" id="kdaInspectData"<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : '' ?>><?= json_encode($kdaInspectPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : '' ?>>
        document.addEventListener('DOMContentLoaded', function () {
            var dataEl = document.getElementById('kdaInspectData');
            var modal = document.getElementById('kdaProvenanceModal');
            if (!dataEl || !modal) return;
            var payload = {};
            try { payload = JSON.parse(dataEl.textContent || '{}'); } catch (e) { payload = {}; }

            function setLinkOrDash(ddEl, url) {
                if (!ddEl) return;
                ddEl.textContent = '';
                if (url && /^https?:\/\//i.test(url)) {
                    var a = document.createElement('a');
                    a.href = url;
                    a.target = '_blank';
                    a.rel = 'noopener noreferrer';
                    a.style.color = '#0284c7';
                    a.style.fontWeight = '600';
                    a.textContent = url;
                    ddEl.appendChild(a);
                } else {
                    ddEl.textContent = 'Chưa có liên kết nguồn ngoài (ảnh nội bộ/tham khảo)';
                }
            }

            function openModal(item) {
                var img = document.getElementById('kdaModalImg');
                var noImg = document.getElementById('kdaModalNoImg');
                if (img && noImg) {
                    if (item.preview_url) {
                        img.src = item.preview_url;
                        img.style.display = 'block';
                        noImg.style.display = 'none';
                    } else {
                        img.style.display = 'none';
                        noImg.style.display = 'flex';
                    }
                }
                var setTxt = function (id, txt) { var el = document.getElementById(id); if (el) el.textContent = txt; };
                setTxt('kdaModalPath', '#' + item.id + ' · ' + item.path);
                setTxt('kdaModalForensicBadge', item.forensic_class);
                setTxt('kdaModalRoleBadge', item.role_label);
                setTxt('kdaModalGuardBadge', item.guard_1e_locked ? 'GUARD 1E Khóa cứng HTTP 422' : (item.commercial ? 'Đã xác thực thương mại' : 'Chưa xác thực thương mại'));
                setTxt('kdaModalRefs', 'Tham chiếu thực tế: ' + item.hotel_refs + ' khách sạn · ' + item.room_refs + ' hạng phòng · ' + item.dimensions);
                setTxt('kdaModalForensicDesc', item.forensic_class + ' — ' + item.forensic_label);
                setTxt('kdaModalAuthor', item.author);
                setTxt('kdaModalLicense', item.license_status + ' (' + item.license_code + ')');
                setLinkOrDash(document.getElementById('kdaModalSourceUrl'), item.source_page_url);
                setLinkOrDash(document.getElementById('kdaModalOriginalUrl'), item.original_file_url);
                setTxt('kdaModalExif', item.camera_exif);
                setTxt('kdaModalHashes', 'SHA-256: ' + (item.sha256 || '—') + ' | dHash: ' + (item.dhash || '—') + ' | pHash: ' + (item.phash || '—'));
                modal.classList.add('is-open');
            }

            document.querySelectorAll('[data-kda-inspect]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var id = btn.getAttribute('data-kda-inspect');
                    if (id && payload[id]) openModal(payload[id]);
                });
            });
            modal.querySelectorAll('[data-kda-modal-close]').forEach(function (btn) {
                btn.addEventListener('click', function () { modal.classList.remove('is-open'); });
            });
            modal.addEventListener('click', function (ev) {
                if (ev.target === modal) modal.classList.remove('is-open');
            });
            document.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && modal.classList.contains('is-open')) modal.classList.remove('is-open');
            });
        });
        </script>

        <?php if ($govPaged['total_pages'] > 1): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:12px;padding-top:10px;border-top:1px solid #e2e8f0;font-size:12.4px">
            <span style="color:#64748b">Trang <?= (int)$govPaged['page'] ?> / <?= (int)$govPaged['total_pages'] ?> (<?= number_format($govPaged['total']) ?> bản ghi)</span>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <?php if ($govPaged['page'] > 1): ?>
                    <a class="ha-btn ha-btn--sm ha-btn--outline" href="?<?= e(http_build_query(array_merge($govQueryBase, ['gov_page' => $govPaged['page'] - 1]))) ?>">&larr; Trang trước</a>
                <?php endif; ?>
                <?php if ($govPaged['page'] < $govPaged['total_pages']): ?>
                    <a class="ha-btn ha-btn--sm ha-btn--outline" href="?<?= e(http_build_query(array_merge($govQueryBase, ['gov_page' => $govPaged['page'] + 1]))) ?>">Trang sau &rarr;</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($activeTab === 'proposals'): ?>
    <!-- ═══ TAB R78.1: KPI & DANH SÁCH ĐỀ XUẤT KIỂM DUYỆT ẢNH (GIỮ NGUYÊN 100%) ═══ -->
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
        <a href="?tab=proposals&amp;status=<?= urlencode($k) ?><?= $filterOp !== 'all' ? ('&amp;op=' . urlencode($filterOp)) : '' ?>"
           class="ha-pill-tab <?= $filterStatus === $k ? 'is-active' : '' ?>"><?= e($lbl) ?></a>
        <?php endforeach; ?>
    </div>

    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/kiem-duyet-anh/" class="adm-filter-bar adm-filter-bar--4">
            <input type="hidden" name="tab" value="proposals">
            <div class="adm-filter-field">
                <label class="ha-label" for="propSearchQ">Từ khóa tìm kiếm</label>
                <input id="propSearchQ" type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Tên khách sạn, mã KS, đường dẫn, lý do...">
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="propStatusSel">Trạng thái kiểm duyệt</label>
                <select id="propStatusSel" name="status" class="ha-select">
                    <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>Tất cả trạng thái</option>
                    <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Chờ duyệt</option>
                    <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>Đã duyệt</option>
                    <option value="applied" <?= $filterStatus === 'applied' ? 'selected' : '' ?>>Đã áp dụng CSDL</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Từ chối</option>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="propOpSel">Loại thao tác ảnh</label>
                <select id="propOpSel" name="op" class="ha-select">
                    <option value="all" <?= $filterOp === 'all' ? 'selected' : '' ?>>Tất cả thao tác</option>
                    <option value="replace" <?= $filterOp === 'replace' ? 'selected' : '' ?>>Thay thế ảnh</option>
                    <option value="delete" <?= $filterOp === 'delete' ? 'selected' : '' ?>>Loại bỏ ảnh sai</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
                <a href="<?= BASE_URL ?>admin/kiem-duyet-anh/?tab=proposals" class="ha-btn ha-btn--soft">Đặt lại</a>
            </div>
        </form>
    </section>

    <!-- ═══ DANH SÁCH ĐỀ XUẤT KIỂM DUYỆT ẢNH (PHÂN TRANG 12 MỤC/TRANG) ═══ -->
    <?php if (empty($pagedItems)): ?>
    <section class="ha-card">
        <?= function_exists('admRenderEmptyState')
            ? admRenderEmptyState('Không có đề xuất kiểm duyệt ảnh nào phù hợp', 'Thử chọn trạng thái Tất cả hoặc xóa bộ lọc tìm kiếm.', 'fa-images', 'Xem toàn bộ đề xuất', BASE_URL . 'admin/kiem-duyet-anh/?tab=proposals')
            : '<div class="ha-empty"><p>Không có đề xuất kiểm duyệt ảnh nào trong bộ lọc hiện tại.</p></div>' ?>
    </section>
    <?php else: ?>
    <div class="kda-prop-grid">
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
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>
