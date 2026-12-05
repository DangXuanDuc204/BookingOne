<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pageTitle = 'Điểm thưởng – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-star"></i> Điểm thưởng</h1>
        <p>Tích lũy điểm và đổi ưu đãi hấp dẫn</p>
    </div>

    <!-- Tổng điểm -->
    <div class="user-card points-hero-card">
        <div class="phc-left">
            <div class="phc-icon"><i class="fa-solid fa-star"></i></div>
            <div>
                <div class="phc-num">0</div>
                <div class="phc-label">Điểm tích lũy</div>
            </div>
        </div>
        <div class="phc-right">
            <span class="phc-tier"><i class="fa-solid fa-medal"></i> Thành viên Bronze Priority</span>
            <p>Đặt phòng để tích lũy điểm và nâng hạng thành viên</p>
        </div>
    </div>

    <!-- Cách tích điểm -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-circle-info"></i> Cách tích lũy điểm</h2>
        <div class="points-earn-grid">
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#e6f3fe;color:#0194f3"><i class="fa-solid fa-hotel"></i></div>
                <h3>Đặt phòng khách sạn</h3>
                <p>Nhận <strong>1 điểm</strong> cho mỗi <strong>10.000₫</strong> chi tiêu</p>
            </div>
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#f0fdf4;color:#16a34a"><i class="fa-solid fa-star"></i></div>
                <h3>Đánh giá khách sạn</h3>
                <p>Nhận <strong>50 điểm</strong> cho mỗi đánh giá sau lưu trú</p>
            </div>
            <div class="points-earn-card">
                <div class="pec-icon" style="background:#fff7ed;color:#ea580c"><i class="fa-solid fa-user-plus"></i></div>
                <h3>Giới thiệu bạn bè</h3>
                <p>Nhận <strong>200 điểm</strong> khi bạn bè đặt phòng đầu tiên</p>
            </div>
        </div>
    </div>

    <!-- Hạng thành viên -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-trophy"></i> Hạng thành viên</h2>
        <div class="tier-list">
            <?php
            $tiers = [
                ['name'=>'Bronze','color'=>'#cd7f32','min'=>0,   'max'=>999,  'icon'=>'fa-medal',  'perks'=>['Tích điểm cơ bản','Ưu đãi thành viên']],
                ['name'=>'Silver','color'=>'#94a3b8','min'=>1000,'max'=>4999, 'icon'=>'fa-award',  'perks'=>['Tích điểm x1.5','Ưu đãi đặc biệt','Hỗ trợ ưu tiên']],
                ['name'=>'Gold',  'color'=>'#f59e0b','min'=>5000,'max'=>14999,'icon'=>'fa-crown',  'perks'=>['Tích điểm x2','Nâng hạng phòng miễn phí','Check-in sớm']],
                ['name'=>'Platinum','color'=>'#0194f3','min'=>15000,'max'=>null,'icon'=>'fa-gem', 'perks'=>['Tích điểm x3','Concierge riêng','Ưu đãi VIP']],
            ];
            foreach ($tiers as $tier):
                $isCurrent = $tier['name'] === 'Bronze';
            ?>
            <div class="tier-item <?= $isCurrent ? 'tier-item--current' : '' ?>">
                <div class="ti-icon" style="color:<?= $tier['color'] ?>"><i class="fa-solid <?= $tier['icon'] ?>"></i></div>
                <div class="ti-info">
                    <strong style="color:<?= $tier['color'] ?>"><?= $tier['name'] ?> Priority</strong>
                    <span><?= number_format($tier['min']) ?><?= $tier['max'] ? '–'.number_format($tier['max']) : '+' ?> điểm</span>
                </div>
                <div class="ti-perks">
                    <?php foreach ($tier['perks'] as $p): ?>
                    <span><i class="fa-solid fa-check" style="color:#16a34a"></i> <?= $p ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($isCurrent): ?>
                <span class="ti-current-badge">Hạng hiện tại</span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Lịch sử điểm (demo) -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Lịch sử điểm</h2>
        <div class="user-empty" style="padding:24px 0">
            <i class="fa-solid fa-star"></i>
            <p>Chưa có lịch sử điểm. Hãy đặt phòng để bắt đầu tích lũy!</p>
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
        </div>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
