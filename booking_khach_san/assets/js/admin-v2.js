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
            if (okBtn.dataset.haGuardApplied === '1') {
                if (typeof okBtn.dataset.haOrigHtml === 'string') {
                    okBtn.innerHTML = okBtn.dataset.haOrigHtml;
                }
                okBtn.disabled = false;
                okBtn.removeAttribute('aria-disabled');
                okBtn.removeAttribute('aria-busy');
                delete okBtn.dataset.haGuardApplied;
            }
            okBtn.classList.remove('ha-btn--primary', 'ha-btn--soft-danger', 'ha-btn--emerald');
            okBtn.classList.add(tone === 'danger' ? 'ha-btn--soft-danger' : (tone === 'emerald' ? 'ha-btn--emerald' : 'ha-btn--primary'));
        }
        window.haOpenModal('haGlobalConfirmModal');
    });

    // Global Double-Submit Guard for Admin v2 POST forms & #haConfirmProceedBtn (BC170 ADM-01)
    var lockedAdminForms = [];

    function getAdminSubmitButtons(form, extraBtn) {
        var list = Array.prototype.slice.call(
            form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]')
        );
        var formId = (form.getAttribute && form.getAttribute('id')) || '';
        if (formId) {
            document.querySelectorAll('[form="' + formId.replace(/"/g, '\\"') + '"]').forEach(function (el) {
                var tag = el.tagName;
                var type = (el.getAttribute('type') || '').toLowerCase();
                if ((tag === 'BUTTON' && (!type || type === 'submit')) || (tag === 'INPUT' && type === 'submit')) {
                    if (list.indexOf(el) === -1) list.push(el);
                }
            });
        }
        if (extraBtn && list.indexOf(extraBtn) === -1) {
            list.push(extraBtn);
        }
        return list;
    }

    function restoreAdminConfirmBtn() {
        var okBtn = document.getElementById('haConfirmProceedBtn');
        if (!okBtn) return;
        if (okBtn._haUnlockTimer) {
            clearTimeout(okBtn._haUnlockTimer);
            okBtn._haUnlockTimer = null;
        }
        if (okBtn.dataset.haGuardApplied === '1') {
            if (typeof okBtn.dataset.haOrigHtml === 'string') {
                okBtn.innerHTML = okBtn.dataset.haOrigHtml;
            }
            okBtn.disabled = okBtn.dataset.haOrigDisabled === '1';
            okBtn.removeAttribute('aria-disabled');
            okBtn.removeAttribute('aria-busy');
            delete okBtn.dataset.haGuardApplied;
        }
    }

    function unlockAdminForm(form) {
        if (!form) return;
        if (form._haUnlockTimer) {
            clearTimeout(form._haUnlockTimer);
            form._haUnlockTimer = null;
        }
        form.removeAttribute('data-ha-submitting');
        form.removeAttribute('aria-busy');
        form.querySelectorAll('input[data-ha-submitter-mirror="1"]').forEach(function (el) {
            el.parentNode && el.parentNode.removeChild(el);
        });
        var btns = form._haLockedButtons || getAdminSubmitButtons(form);
        btns.forEach(function (btn) {
            if (!btn || btn.dataset.haGuardApplied !== '1') return;
            if (btn.tagName === 'INPUT') {
                if (typeof btn.dataset.haOrigValue === 'string') {
                    btn.value = btn.dataset.haOrigValue;
                }
            } else if (typeof btn.dataset.haOrigHtml === 'string') {
                btn.innerHTML = btn.dataset.haOrigHtml;
            }
            btn.disabled = btn.dataset.haOrigDisabled === '1';
            btn.removeAttribute('aria-disabled');
            btn.removeAttribute('aria-busy');
            delete btn.dataset.haGuardApplied;
        });
        form._haLockedButtons = null;
        form._haLastSubmitter = null;
        var idx = lockedAdminForms.indexOf(form);
        if (idx !== -1) lockedAdminForms.splice(idx, 1);
    }

    function shouldLockAdminForm(form) {
        if (!form || form.tagName !== 'FORM') return false;
        if ((form.getAttribute('method') || '').toLowerCase() !== 'post') return false;
        if (form.getAttribute('data-no-lock') === '1') return false;
        if ((form.getAttribute('target') || '').toLowerCase() === '_blank') return false;
        return true;
    }

    function lockAdminForm(form, submitter) {
        if (!shouldLockAdminForm(form)) return;
        form.setAttribute('data-ha-submitting', '1');
        form.setAttribute('aria-busy', 'true');

        // Preserve clicked submitter name/value in a hidden input BEFORE disabling it
        form.querySelectorAll('input[data-ha-submitter-mirror="1"]').forEach(function (el) {
            el.parentNode && el.parentNode.removeChild(el);
        });
        if (submitter && submitter.name && !submitter.disabled) {
            var mirror = document.createElement('input');
            mirror.type = 'hidden';
            mirror.name = submitter.name;
            mirror.value = submitter.value || '';
            mirror.setAttribute('data-ha-submitter-mirror', '1');
            form.appendChild(mirror);
        }

        var buttons = getAdminSubmitButtons(form, submitter);
        var primaryBtn = (submitter && buttons.indexOf(submitter) !== -1) ? submitter : (buttons[0] || null);
        form._haLockedButtons = buttons;

        buttons.forEach(function (btn) {
            if (btn.dataset.haGuardApplied === '1') return;
            btn.dataset.haGuardApplied = '1';
            btn.dataset.haOrigDisabled = btn.disabled ? '1' : '0';
            if (btn.tagName === 'INPUT') {
                btn.dataset.haOrigValue = btn.value;
                if (btn === primaryBtn) {
                    btn.value = 'Đang xử lý...';
                }
            } else {
                btn.dataset.haOrigHtml = btn.innerHTML;
                if (btn === primaryBtn) {
                    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Đang xử lý...';
                }
            }
            btn.disabled = true;
            btn.setAttribute('aria-disabled', 'true');
            btn.setAttribute('aria-busy', 'true');
        });

        if (lockedAdminForms.indexOf(form) === -1) {
            lockedAdminForms.push(form);
        }
        if (form._haUnlockTimer) clearTimeout(form._haUnlockTimer);
        form._haUnlockTimer = setTimeout(function () {
            unlockAdminForm(form);
        }, 12000);
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('button[type="submit"], button:not([type]), input[type="submit"]');
        if (!btn) return;
        var form = btn.form || btn.closest('form');
        if (form) {
            form._haLastSubmitter = btn;
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!shouldLockAdminForm(form)) return;
        if (e.defaultPrevented) return;
        if (typeof form.checkValidity === 'function' && !form.checkValidity()) return;
        if (form.getAttribute('data-ha-submitting') === '1') {
            e.preventDefault();
            return;
        }
        var submitter = e.submitter || form._haLastSubmitter || null;
        lockAdminForm(form, submitter);
    });

    window.addEventListener('pageshow', function () {
        lockedAdminForms.slice().forEach(unlockAdminForm);
        restoreAdminConfirmBtn();
    });

    var confirmOk = document.getElementById('haConfirmProceedBtn');
    if (confirmOk) {
        confirmOk.addEventListener('click', function () {
            if (!pendingForm || confirmOk.dataset.haGuardApplied === '1') return;
            var f = pendingForm;
            var t = pendingTrigger;
            pendingForm = null;
            pendingTrigger = null;

            confirmOk.dataset.haGuardApplied = '1';
            confirmOk.dataset.haOrigDisabled = confirmOk.disabled ? '1' : '0';
            confirmOk.dataset.haOrigHtml = confirmOk.innerHTML;
            confirmOk.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Đang xử lý...';
            confirmOk.disabled = true;
            confirmOk.setAttribute('aria-disabled', 'true');
            confirmOk.setAttribute('aria-busy', 'true');
            if (confirmOk._haUnlockTimer) clearTimeout(confirmOk._haUnlockTimer);
            confirmOk._haUnlockTimer = setTimeout(restoreAdminConfirmBtn, 12000);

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
            lockAdminForm(f, t);
            f.submit();
        });
    }
})();
