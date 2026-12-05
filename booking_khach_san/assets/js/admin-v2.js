/**
 * BookingOne Admin v2 Interactive Helpers (BC157 / BC158 / BC159)
 * Shared across Hotel Admin, Operator, and Admin Tổng:
 * Modal open/close, accessible styled confirmation (preserving HTML5 validation
 * and submitter button name/value), tabs, drawer Escape handling, and Vietnamese date formatting.
 */
(function () {
    'use strict';

    window.haFormatDateVN = function (ymd) {
        if (!ymd) return '';
        var s = String(ymd).trim();
        var m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (m) {
            return m[3] + '/' + m[2] + '/' + m[1];
        }
        return s;
    };
    window.admFormatDateVN = window.haFormatDateVN;

    window.haOpenModal = function (id) {
        var el = document.getElementById(id);
        if (!el) return;
        el.classList.add('is-open');
        document.body.style.overflow = 'hidden';
    };
    window.admOpenModal = window.haOpenModal;

    window.haCloseModal = function (id) {
        var el = id ? document.getElementById(id) : document.querySelector('.ha-modal-backdrop.is-open');
        if (!el) return;
        el.classList.remove('is-open');
        if (!document.querySelector('.ha-modal-backdrop.is-open')) {
            document.body.style.overflow = '';
        }
    };
    window.admCloseModal = window.haCloseModal;

    // Close modals on backdrop click or open/close trigger buttons (supports both ha-* and adm-*)
    document.addEventListener('click', function (e) {
        if (e.target && e.target.classList && e.target.classList.contains('ha-modal-backdrop')) {
            e.target.classList.remove('is-open');
            if (!document.querySelector('.ha-modal-backdrop.is-open')) {
                document.body.style.overflow = '';
            }
        }
        var closeBtn = e.target.closest('[data-ha-modal-close], [data-adm-modal-close]');
        if (closeBtn) {
            var targetId = closeBtn.getAttribute('data-ha-modal-close') || closeBtn.getAttribute('data-adm-modal-close');
            window.haCloseModal(targetId || null);
        }
        var openBtn = e.target.closest('[data-ha-modal-open], [data-adm-modal-open]');
        if (openBtn) {
            e.preventDefault();
            var openId = openBtn.getAttribute('data-ha-modal-open') || openBtn.getAttribute('data-adm-modal-open');
            if (openId) window.haOpenModal(openId);
        }
    });

    // Escape closes active modal or mobile sidebar drawer
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (document.querySelector('.ha-modal-backdrop.is-open')) {
            window.haCloseModal(null);
            return;
        }
        var sidebar = document.getElementById('admSidebar');
        var backdrop = document.getElementById('admDrawerBackdrop');
        if (sidebar && sidebar.classList.contains('is-open')) {
            sidebar.classList.remove('is-open');
            if (backdrop) backdrop.classList.remove('is-open');
            document.body.style.overflow = '';
        }
    });

    // Tab switcher for [data-ha-tab] and [data-adm-tab]
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-ha-tab], [data-adm-tab]');
        if (!btn) return;
        var isAdm = btn.hasAttribute('data-adm-tab') && !btn.hasAttribute('data-ha-tab');
        var grpAttr = isAdm ? 'data-adm-tab-group' : 'data-ha-tab-group';
        var tabAttr = isAdm ? 'data-adm-tab' : 'data-ha-tab';
        var paneAttr = isAdm ? 'data-adm-pane' : 'data-ha-pane';
        var grp = btn.getAttribute(grpAttr) || 'default';
        var key = btn.getAttribute(tabAttr);

        document.querySelectorAll('[' + tabAttr + '][' + grpAttr + '="' + grp + '"]').forEach(function (b) {
            b.classList.toggle('is-active', b === btn);
        });
        document.querySelectorAll('[' + paneAttr + '][' + grpAttr + '="' + grp + '"]').forEach(function (p) {
            p.style.display = (p.getAttribute(paneAttr) === key) ? '' : 'none';
        });
        window.dispatchEvent(new Event('resize'));
    });

    // Global Styled Confirm Modal (replaces native confirm for [data-ha-confirm] & [data-adm-confirm])
    var pendingForm = null;
    var pendingTrigger = null;

    document.addEventListener('click', function (e) {
        var trig = e.target.closest('[data-ha-confirm], [data-adm-confirm]');
        if (!trig) return;
        if (trig.getAttribute('data-ha-confirmed') === '1') {
            trig.removeAttribute('data-ha-confirmed');
            return;
        }
        var modal = document.getElementById('haGlobalConfirmModal');
        if (!modal) return;
        var form = trig.closest('form');
        if (!form) return;

        // Run native HTML5 validation first (e.g. required reason fields) before opening confirm modal
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
            e.preventDefault();
            return;
        }

        e.preventDefault();
        pendingForm = form;
        pendingTrigger = trig;
        var titleEl = document.getElementById('haConfirmTitle');
        var msgEl = document.getElementById('haConfirmMessage');
        var okBtn = document.getElementById('haConfirmProceedBtn');
        var titleTxt = trig.getAttribute('data-ha-confirm-title') || trig.getAttribute('data-adm-confirm-title') || 'Xác nhận thao tác';
        var msgTxt = trig.getAttribute('data-ha-confirm') || trig.getAttribute('data-adm-confirm') || 'Bạn chắc chắn muốn thực hiện thao tác này?';
        var tone = trig.getAttribute('data-ha-confirm-tone') || trig.getAttribute('data-adm-confirm-tone') || 'primary';

        if (titleEl) titleEl.textContent = titleTxt;
        if (msgEl) msgEl.textContent = msgTxt;
        if (okBtn) {
            okBtn.classList.remove('ha-btn--primary', 'ha-btn--soft-danger', 'ha-btn--emerald');
            okBtn.classList.add(tone === 'danger' ? 'ha-btn--soft-danger' : (tone === 'emerald' ? 'ha-btn--emerald' : 'ha-btn--primary'));
        }
        window.haOpenModal('haGlobalConfirmModal');
    });

    var confirmOk = document.getElementById('haConfirmProceedBtn');
    if (confirmOk) {
        confirmOk.addEventListener('click', function () {
            if (!pendingForm) return;
            var f = pendingForm;
            var t = pendingTrigger;
            pendingForm = null;
            pendingTrigger = null;
            window.haCloseModal('haGlobalConfirmModal');
            if (t && typeof f.requestSubmit === 'function') {
                t.setAttribute('data-ha-confirmed', '1');
                try {
                    f.requestSubmit(t);
                    return;
                } catch (err) {
                    t.removeAttribute('data-ha-confirmed');
                }
            }
            f.submit();
        });
    }
})();
