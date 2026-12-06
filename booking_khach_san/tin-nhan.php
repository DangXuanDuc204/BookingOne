<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

// 1. Lấy các cuộc trò chuyện thực tế trong TINNHAN_KHACHSAN, nhóm theo KHACHSAN
$threadsByHotel = [];
try {
    $stmtMsg = $db->prepare("
        SELECT tn.Ma_Khach_San,
               k.Ten_Khach_San,
               (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
                ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS,
               COUNT(tn.Ma_Tin_Nhan) AS Tong_Tin_Nhan,
               SUM(CASE WHEN tn.Vai_Tro_Gui <> 'customer' AND tn.Da_Doc = 0 THEN 1 ELSE 0 END) AS Chua_Doc,
               MAX(tn.Ma_Tin_Nhan) AS Last_Msg_Id,
               MAX(tn.Ngay_Gui) AS Last_Msg_Time
        FROM TINNHAN_KHACHSAN tn
        JOIN KHACHSAN k ON k.Ma_Khach_San = tn.Ma_Khach_San
        WHERE tn.Ma_Nguoi_Dung = :uid
        GROUP BY tn.Ma_Khach_San, k.Ten_Khach_San
        ORDER BY Last_Msg_Time DESC, Last_Msg_Id DESC
    ");
    $stmtMsg->execute([':uid' => $uid]);
    $msgGroups = $stmtMsg->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($msgGroups)) {
        $lastIds = array_values(array_filter(array_map(static fn($r) => (int)($r['Last_Msg_Id'] ?? 0), $msgGroups)));
        $lastMsgMap = [];
        if (!empty($lastIds)) {
            $placeholders = implode(',', array_fill(0, count($lastIds), '?'));
            $stmtLast = $db->prepare("
                SELECT tn.Ma_Tin_Nhan, tn.Noi_Dung, tn.Vai_Tro_Gui, tn.Ngay_Gui, tn.Ma_Dat_Phong,
                       dp.Ma_Don_Dat_Phong
                FROM TINNHAN_KHACHSAN tn
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tn.Ma_Dat_Phong
                WHERE tn.Ma_Tin_Nhan IN ($placeholders)
            ");
            $stmtLast->execute($lastIds);
            foreach ($stmtLast->fetchAll(PDO::FETCH_ASSOC) as $lm) {
                $lastMsgMap[(int)$lm['Ma_Tin_Nhan']] = $lm;
            }
        }

        foreach ($msgGroups as $g) {
            $ksId = (int)$g['Ma_Khach_San'];
            $last = $lastMsgMap[(int)($g['Last_Msg_Id'] ?? 0)] ?? null;
            $threadsByHotel[$ksId] = [
                'Ma_Khach_San'       => $ksId,
                'Ten_Khach_San'      => (string)$g['Ten_Khach_San'],
                'Anh_KS'             => $g['Anh_KS'] ?? '',
                'has_messages'       => true,
                'Tong_Tin_Nhan'      => (int)$g['Tong_Tin_Nhan'],
                'Chua_Doc'           => (int)$g['Chua_Doc'],
                'Last_Text'          => (string)($last['Noi_Dung'] ?? ''),
                'Last_Sender_Role'   => (string)($last['Vai_Tro_Gui'] ?? 'customer'),
                'Last_Time'          => (string)($last['Ngay_Gui'] ?? $g['Last_Msg_Time']),
                'Ma_Dat_Phong'       => !empty($last['Ma_Dat_Phong']) ? (int)$last['Ma_Dat_Phong'] : 0,
                'Ma_Don_Dat_Phong'   => (string)($last['Ma_Don_Dat_Phong'] ?? ''),
                'Sort_Time'          => (string)($last['Ngay_Gui'] ?? $g['Last_Msg_Time']),
            ];
        }
    }
} catch (Throwable $e) {
    error_log('[BookingOne][tin-nhan] Load threads failed: ' . $e->getMessage());
}

// 2. Bổ sung các khách sạn khách đã từng đặt phòng (nhóm theo KHACHSAN) để có thể mở hội thoại mới
try {
    $stmtBk = $db->prepare("
        SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ma_Khach_San, dp.Ngay_Tao,
               k.Ten_Khach_San,
               (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
                ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        WHERE dp.Ma_Nguoi_Dung = :uid
        ORDER BY dp.Ngay_Tao DESC, dp.Ma_Dat_Phong DESC
    ");
    $stmtBk->execute([':uid' => $uid]);
    foreach ($stmtBk->fetchAll(PDO::FETCH_ASSOC) as $dp) {
        $ksId = (int)$dp['Ma_Khach_San'];
        if (isset($threadsByHotel[$ksId])) {
            if ($threadsByHotel[$ksId]['Ma_Dat_Phong'] <= 0) {
                $threadsByHotel[$ksId]['Ma_Dat_Phong']     = (int)$dp['Ma_Dat_Phong'];
                $threadsByHotel[$ksId]['Ma_Don_Dat_Phong'] = (string)$dp['Ma_Don_Dat_Phong'];
            }
            continue;
        }
        $threadsByHotel[$ksId] = [
            'Ma_Khach_San'       => $ksId,
            'Ten_Khach_San'      => (string)$dp['Ten_Khach_San'],
            'Anh_KS'             => $dp['Anh_KS'] ?? '',
            'has_messages'       => false,
            'Tong_Tin_Nhan'      => 0,
            'Chua_Doc'           => 0,
            'Last_Text'          => '',
            'Last_Sender_Role'   => '',
            'Last_Time'          => (string)$dp['Ngay_Tao'],
            'Ma_Dat_Phong'       => (int)$dp['Ma_Dat_Phong'],
            'Ma_Don_Dat_Phong'   => (string)$dp['Ma_Don_Dat_Phong'],
            'Sort_Time'          => (string)$dp['Ngay_Tao'],
        ];
    }
} catch (Throwable $e) {
    error_log('[BookingOne][tin-nhan] Load bookings failed: ' . $e->getMessage());
}

$threads = array_values($threadsByHotel);
usort($threads, static function (array $a, array $b): int {
    if ($a['has_messages'] !== $b['has_messages']) {
        return $a['has_messages'] ? -1 : 1;
    }
    return strcmp((string)$b['Sort_Time'], (string)$a['Sort_Time']);
});

$totalUnread = 0;
foreach ($threads as $t) {
    $totalUnread += (int)$t['Chua_Doc'];
}

function boFormatChatSenderPrefix(string $role): string
{
    switch ($role) {
        case 'customer':
            return 'Bạn: ';
        case 'hotel_admin':
            return 'Khách sạn: ';
        case 'operator':
            return 'Vận hành: ';
        case 'admin':
            return 'Quản trị: ';
        default:
            return '';
    }
}

$pageTitle = 'Tin nhắn – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
        <div>
            <h1><i class="fa-solid fa-comments"></i> Trung tâm tin nhắn</h1>
            <p>Trao đổi trực tiếp với khách sạn và đội ngũ hỗ trợ BookingOne</p>
        </div>
        <?php if ($totalUnread > 0): ?>
        <span style="display:inline-flex;align-items:center;gap:6px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;padding:6px 12px;border-radius:20px;font-size:12px;font-weight:700">
            <i class="fa-solid fa-envelope-open-text"></i> <?= (int)$totalUnread ?> phản hồi mới chưa đọc
        </span>
        <?php endif; ?>
    </div>

    <?php if (!empty($threads)): ?>
    <div class="conversation-list" style="gap:10px">
        <?php foreach ($threads as $th):
            $chatHref = BASE_URL . 'chat-khach-san.php?hotel_id=' . (int)$th['Ma_Khach_San'];
            if ((int)$th['Ma_Dat_Phong'] > 0) {
                $chatHref .= '&booking_id=' . (int)$th['Ma_Dat_Phong'];
            }
            $hasMsg  = !empty($th['has_messages']);
            $preview = $hasMsg
                ? boFormatChatSenderPrefix((string)$th['Last_Sender_Role']) . mb_substr((string)$th['Last_Text'], 0, 90, 'UTF-8')
                  . (mb_strlen((string)$th['Last_Text'], 'UTF-8') > 90 ? '…' : '')
                : 'Chưa có tin nhắn nào — Nhấn để gửi câu hỏi cho khách sạn.';
            $timeDisplay = !empty($th['Last_Time']) ? date('H:i d/m/Y', strtotime((string)$th['Last_Time'])) : '';
        ?>
        <a href="<?= e($chatHref) ?>" class="conversation-item">
            <div class="ci-img">
                <img src="<?= e(imageUrlKhachSan($th['Anh_KS'], $th['Ten_Khach_San'], '')) ?>"
                     alt="<?= e($th['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
            </div>
            <div class="ci-body">
                <div class="ci-top">
                    <strong><?= e($th['Ten_Khach_San']) ?></strong>
                    <span class="ci-time"><?= e($timeDisplay) ?></span>
                </div>
                <div class="ci-code">
                    <?php if ($th['Ma_Don_Dat_Phong'] !== ''): ?>
                        <span>Đơn gần nhất: <?= e($th['Ma_Don_Dat_Phong']) ?></span>
                    <?php else: ?>
                        <span>Hội thoại khách sạn</span>
                    <?php endif; ?>
                    <?php if ($hasMsg): ?>
                        <span style="color:#94a3b8;margin-left:8px">· <?= (int)$th['Tong_Tin_Nhan'] ?> tin nhắn</span>
                    <?php endif; ?>
                </div>
                <div class="ci-last" style="<?= !$hasMsg ? 'font-style:italic;color:#94a3b8' : '' ?>">
                    <?= e($preview) ?>
                </div>
            </div>
            <?php if ((int)$th['Chua_Doc'] > 0): ?>
            <span class="ci-unread" title="Phản hồi chưa đọc"><?= (int)$th['Chua_Doc'] ?></span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-regular fa-comments"></i>
        <p>Bạn chưa có cuộc trò chuyện nào với khách sạn.</p>
        <p style="font-size:13px;color:#94a3b8;margin-top:-6px">Sau khi đặt phòng hoặc gửi yêu cầu hỗ trợ, toàn bộ tin nhắn giữa bạn và khách sạn sẽ được lưu trữ tại đây.</p>
        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:8px">
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
            <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-outline-primary">Liên hệ hỗ trợ</a>
        </div>
    </div>
    <?php endif; ?>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
