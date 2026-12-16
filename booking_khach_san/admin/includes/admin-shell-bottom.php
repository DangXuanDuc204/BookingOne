<?php
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
$_admV2Bottom = (function_exists('isHotelAdmin') && isHotelAdmin())
    || (function_exists('isOperator') && isOperator())
    || (function_exists('isAdmin') && isAdmin());
?>
        </main><!-- /.adm-content -->
    </div><!-- /.adm-main -->
</div><!-- /.adm-shell -->

<?php if ($_admV2Bottom): ?>
<div class="ha-modal-backdrop" id="haGlobalConfirmModal" role="dialog" aria-modal="true" aria-labelledby="haConfirmTitle" aria-describedby="haConfirmMessage">
    <div class="ha-modal" style="max-width:460px">
        <div class="ha-modal-head">
            <h3 id="haConfirmTitle">Xác nhận thao tác</h3>
            <button type="button" class="ha-modal-close" data-ha-modal-close="haGlobalConfirmModal" aria-label="Đóng">&times;</button>
        </div>
        <div class="ha-modal-body">
            <p id="haConfirmMessage" style="margin:0;font-size:13.8px;color:#334155;line-height:1.55;white-space:pre-line"></p>
        </div>
        <div class="ha-modal-foot">
            <button type="button" class="ha-btn ha-btn--soft" data-ha-modal-close="haGlobalConfirmModal">Hủy bỏ</button>
            <button type="button" class="ha-btn ha-btn--primary" id="haConfirmProceedBtn">Xác nhận thực hiện</button>
        </div>
    </div>
</div>
<?php if (is_file(__DIR__ . '/../../assets/js/admin-v2.js')): ?>
<script src="<?= asset('assets/js/admin-v2.js') ?>?v=<?= filemtime(__DIR__ . '/../../assets/js/admin-v2.js') ?>"></script>
<?php endif; ?>
<?php endif; ?>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var sidebar = document.getElementById('admSidebar');
    var backdrop = document.getElementById('admDrawerBackdrop');
    var btnOpen = document.getElementById('admDrawerToggle');
    var btnClose = document.getElementById('admSidebarClose');
    function setDrawer(open) {
        if (!sidebar || !backdrop) return;
        sidebar.classList.toggle('is-open', open);
        backdrop.classList.toggle('is-open', open);
        if (btnOpen) btnOpen.setAttribute('aria-expanded', open ? 'true' : 'false');
        document.body.style.overflow = open ? 'hidden' : '';
    }
    if (btnOpen) btnOpen.addEventListener('click', function () { setDrawer(true); });
    if (btnClose) btnClose.addEventListener('click', function () { setDrawer(false); });
    if (backdrop) backdrop.addEventListener('click', function () { setDrawer(false); });

    // Đóng / mở thanh điều hướng bên trái trên Desktop (nhớ trạng thái trong localStorage)
    var desktopSbOpenBtn  = document.getElementById('admDesktopSidebarToggle');
    var desktopSbCloseBtn = document.getElementById('admSidebarCollapseBtn');
    var SB_KEY = 'bo_adm_sidebar_collapsed_v1';
    function applyDesktopSidebar(collapsed) {
        document.body.classList.toggle('adm-sidebar-collapsed', collapsed);
        if (desktopSbOpenBtn) {
            desktopSbOpenBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
        if (desktopSbCloseBtn) {
            desktopSbCloseBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
    }
    try {
        if (window.localStorage.getItem(SB_KEY) === '1') {
            applyDesktopSidebar(true);
        }
    } catch (e) {}
    if (desktopSbCloseBtn) {
        desktopSbCloseBtn.addEventListener('click', function () {
            applyDesktopSidebar(true);
            try { window.localStorage.setItem(SB_KEY, '1'); } catch (e) {}
        });
    }
    if (desktopSbOpenBtn) {
        desktopSbOpenBtn.addEventListener('click', function () {
            applyDesktopSidebar(false);
            try { window.localStorage.setItem(SB_KEY, '0'); } catch (e) {}
        });
    }

    // Popover Chuông thông báo việc chờ xử lý trên Topbar Admin (click-outside & Esc để đóng)
    var notifWrap = document.getElementById('admNotifPopoverWrap');
    var notifBtn  = document.getElementById('admNotifPopoverBtn');
    var notifCard = document.getElementById('admNotifPopoverCard');
    if (notifWrap && notifBtn && notifCard) {
        function setNotifPop(open) {
            notifCard.classList.toggle('is-open', open);
            notifBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        notifBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            setNotifPop(!notifCard.classList.contains('is-open'));
        });
        document.addEventListener('click', function (ev) {
            if (notifCard.classList.contains('is-open') && !notifWrap.contains(ev.target)) {
                setNotifPop(false);
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && notifCard.classList.contains('is-open')) {
                setNotifPop(false);
            }
        });
    }

    // Tự động bọc các bảng dữ liệu trong .adm-table-wrap để không tràn ngang trên Mobile/Tablet
    document.querySelectorAll('.adm-content table').forEach(function (tbl) {
        if (tbl.closest('.adm-table-wrap') || tbl.closest('.ha-table-wrap') || tbl.closest('.ha-planner-scroll') || tbl.closest('.table-responsive')) return;
        var wrap = document.createElement('div');
        wrap.className = 'adm-table-wrap';
        tbl.parentNode.insertBefore(wrap, tbl);
        wrap.appendChild(tbl);
    });

    // Xác nhận thống nhất cho các nút có data-confirm (legacy)
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-confirm]');
        if (!el) return;
        var msg = el.getAttribute('data-confirm') || 'Bạn chắc chắn muốn thực hiện thao tác này?';
        if (!window.confirm(msg)) {
            e.preventDefault();
        }
    });

    // [BC174 WR-NFR-002] CSP-safe auto-submit & form confirm handlers (0 inline on*=)
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (el && el.getAttribute && el.getAttribute('data-auto-submit') === '1') {
            var fm = el.form || (el.closest ? el.closest('form') : null);
            if (fm) fm.submit();
        }
    });
    document.addEventListener('submit', function (e) {
        var fm = e.target;
        if (!fm || fm.tagName !== 'FORM') return;
        var msg = fm.getAttribute('data-confirm-submit');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
        }
    });
})();
</script>
</body>
</html>
