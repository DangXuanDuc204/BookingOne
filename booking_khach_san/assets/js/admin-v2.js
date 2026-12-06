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
        if (el.id === 'haGlobalConfirmModal') {
            if (pendingForm) pendingForm._haLastSubmitter = null;
            pendingForm = null;
            pendingTrigger = null;
        }
        if (!document.querySelector('.ha-modal-backdrop.is-open')) {
            document.body.style.overflow = '';
        }
    };
    window.admCloseModal = window.haCloseModal;

    // Close modals on backdrop click or open/close trigger buttons (supports both ha-* and adm-*)
    document.addEventListener('click', function (e) {
        if (e.target && e.target.classList && e.target.classList.contains('ha-modal-backdrop')) {
            e.target.classList.remove('is-open');
            if (e.target.id === 'haGlobalConfirmModal') {
                if (pendingForm) pendingForm._haLastSubmitter = null;
                pendingForm = null;
                pendingTrigger = null;
            }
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

    // Escape closes active action menu, modal, or mobile sidebar drawer
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var openMenu = document.querySelector('.adm-action-menu.is-open');
        if (openMenu) {
            closeAllActionMenus();
            var trigBtn = openMenu.querySelector('[data-adm-menu-toggle], .adm-action-menu-trigger');
            if (trigBtn && typeof trigBtn.focus === 'function') trigBtn.focus();
            return;
        }
        if (document.querySelector('.ha-modal-backdrop.is-open')) {
            window.haCloseModal(null);
            return;
        }
        var sidebar = document.getElementById('admSidebar');
        var backdrop = document.getElementById('admDrawerBackdrop');
        if (sidebar && sidebar.classList.contains('is-open')) {
            sidebar.classList.remove('is-open');
            if (backdrop) backdrop.classList.remove('is-open');
            var btnOpen = document.getElementById('admDrawerToggle');
            if (btnOpen) btnOpen.setAttribute('aria-expanded', 'false');
            document.body.style.overflow = '';
        }
    });

    // [BC175] Collapsible Sidebar Domain Groups ([data-adm-nav-toggle]) with per-role localStorage persistence
    function getNavStorageKey() {
        var cls = (document.body && document.body.className) ? document.body.className : '';
        var m = cls.match(/\badm-role-(hotel|operator|admin)\b/);
        return 'bo_adm_nav_collapsed_v1:' + (m ? m[1] : 'default');
    }

    function readNavCollapsedMap() {
        try {
            var raw = window.localStorage.getItem(getNavStorageKey());
            if (!raw) return {};
            var parsed = JSON.parse(raw);
            return (parsed && typeof parsed === 'object') ? parsed : {};
        } catch (err) {
            return {};
        }
    }

    function writeNavCollapsedMap(map) {
        try {
            window.localStorage.setItem(getNavStorageKey(), JSON.stringify(map || {}));
        } catch (err) {
            // Ignore storage quota/private-mode restrictions
        }
    }

    function initCollapsibleSidebarGroups() {
        var groups = document.querySelectorAll('.adm-nav-group[data-adm-nav-group]');
        if (!groups.length) return;
        var saved = readNavCollapsedMap();
        groups.forEach(function (grp) {
            var gid = grp.getAttribute('data-adm-nav-group') || '';
            var btn = grp.querySelector('[data-adm-nav-toggle]');
            if (!gid || !btn) return;
            var hasActive = !!grp.querySelector('.adm-nav-link.active');
            var isCollapsed = !hasActive && saved[gid] === true;
            grp.classList.toggle('is-collapsed', isCollapsed);
            btn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
        });
    }

    document.addEventListener('click', function (e) {
        if (!e.target || typeof e.target.closest !== 'function') return;
        var toggle = e.target.closest('[data-adm-nav-toggle]');
        if (!toggle) return;
        var grp = toggle.closest('.adm-nav-group');
        if (!grp) return;
        var gid = toggle.getAttribute('data-adm-nav-toggle') || grp.getAttribute('data-adm-nav-group') || '';
        var nextCollapsed = !grp.classList.contains('is-collapsed');
        grp.classList.toggle('is-collapsed', nextCollapsed);
        toggle.setAttribute('aria-expanded', nextCollapsed ? 'false' : 'true');
        if (gid) {
            var map = readNavCollapsedMap();
            if (nextCollapsed) map[gid] = true;
            else delete map[gid];
            writeNavCollapsedMap(map);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initCollapsibleSidebarGroups);
    } else {
        initCollapsibleSidebarGroups();
    }

    // [BC175] Compact Row Action Dropdown Menus (.adm-action-menu / [data-adm-menu-toggle])
    function closeAllActionMenus(exceptMenu) {
        document.querySelectorAll('.adm-action-menu.is-open').forEach(function (menu) {
            if (exceptMenu && menu === exceptMenu) return;
            menu.classList.remove('is-open');
            var trig = menu.querySelector('[data-adm-menu-toggle], .adm-action-menu-trigger');
            if (trig) trig.setAttribute('aria-expanded', 'false');
        });
    }

    document.addEventListener('click', function (e) {
        if (!e.target || typeof e.target.closest !== 'function') return;
        var trig = e.target.closest('[data-adm-menu-toggle], .adm-action-menu-trigger');
        if (trig) {
            var menu = trig.closest('.adm-action-menu');
            if (!menu) return;
            e.preventDefault();
            e.stopPropagation();
            var willOpen = !menu.classList.contains('is-open');
            closeAllActionMenus(menu);
            menu.classList.toggle('is-open', willOpen);
            trig.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            return;
        }
        var insideMenu = e.target.closest('.adm-action-menu');
        if (!insideMenu) {
            closeAllActionMenus(null);
            return;
        }
        if (e.target.closest('a.adm-action-menu-item')) {
            closeAllActionMenus(null);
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

    function isAdminSubmitButton(el) {
        if (!el || !el.tagName) return false;
        var tag = el.tagName.toUpperCase();
        if (tag === 'BUTTON') {
            var bType = (el.getAttribute && el.getAttribute('type')) || '';
            return bType === '' || bType.toLowerCase() === 'submit';
        }
        if (tag === 'INPUT') {
            var iType = (el.getAttribute && el.getAttribute('type')) || el.type || '';
            return iType.toLowerCase() === 'submit';
        }
        return false;
    }

    function isAdminButtonLike(el) {
        if (!el || !el.tagName) return false;
        var tag = el.tagName.toUpperCase();
        if (tag === 'BUTTON') return true;
        if (tag === 'INPUT') {
            var iType = (el.getAttribute && el.getAttribute('type')) || el.type || '';
            var lower = iType.toLowerCase();
            return lower === 'submit' || lower === 'button';
        }
        return false;
    }

    function hasConfirmAttr(el) {
        return !!(el && el.hasAttribute && (el.hasAttribute('data-ha-confirm') || el.hasAttribute('data-adm-confirm')));
    }

    function openAdminConfirmModal(form, confirmSource, submitterBtn) {
        var titleEl = document.getElementById('haConfirmTitle');
        var msgEl = document.getElementById('haConfirmMessage');
        var okBtn = document.getElementById('haConfirmProceedBtn');
        var titleTxt = confirmSource.getAttribute('data-ha-confirm-title') || confirmSource.getAttribute('data-adm-confirm-title') || 'Xác nhận thao tác';
        var msgTxt = confirmSource.getAttribute('data-ha-confirm') || confirmSource.getAttribute('data-adm-confirm') || 'Bạn chắc chắn muốn thực hiện thao tác này?';
        var tone = confirmSource.getAttribute('data-ha-confirm-tone') || confirmSource.getAttribute('data-adm-confirm-tone') || 'primary';

        pendingForm = form;
        pendingTrigger = (submitterBtn && submitterBtn !== form && isAdminSubmitButton(submitterBtn)) ? submitterBtn : null;

        if (titleEl) titleEl.textContent = titleTxt;
        if (msgEl) msgEl.textContent = msgTxt;
        if (okBtn) {
            restoreAdminConfirmBtn();
            okBtn.disabled = false;
            okBtn.classList.remove('ha-btn--primary', 'ha-btn--soft-danger', 'ha-btn--emerald');
            okBtn.classList.add(tone === 'danger' ? 'ha-btn--soft-danger' : (tone === 'emerald' ? 'ha-btn--emerald' : 'ha-btn--primary'));
        }
        window.haOpenModal('haGlobalConfirmModal');
    }

    document.addEventListener('click', function (e) {
        if (!e.target || typeof e.target.closest !== 'function') return;
        var trig = e.target.closest('[data-ha-confirm], [data-adm-confirm]');
        if (!trig) return;

        var form = null;
        var confirmSource = trig;
        var submitterBtn = null;

        if (trig.tagName === 'FORM') {
            // [DEF-BC173-OPS-04] When [data-ha-confirm]/[data-adm-confirm] is placed on <form>,
            // NEVER intercept clicks on non-submit children (<input type="text">, <textarea>, <select>, <label>);
            // ONLY intercept clicks on an actual submit button belonging to this form.
            var clickedBtn = e.target.closest('button[type="submit"], button:not([type]), button[type=""], input[type="submit"]');
            if (!clickedBtn || !isAdminSubmitButton(clickedBtn) || clickedBtn.disabled) {
                return;
            }
            var btnForm = clickedBtn.form || clickedBtn.closest('form');
            if (btnForm !== trig) {
                return;
            }
            form = trig;
            submitterBtn = clickedBtn;
        } else {
            if (trig.disabled) return;
            form = trig.form || trig.closest('form');
            if (!form) return;
            submitterBtn = isAdminSubmitButton(trig) ? trig : null;
        }

        if (form.getAttribute('data-ha-submitting') === '1') {
            e.preventDefault();
            return;
        }
        if (form.getAttribute('data-ha-confirmed') === '1' || (submitterBtn && submitterBtn.getAttribute('data-ha-confirmed') === '1')) {
            form.removeAttribute('data-ha-confirmed');
            if (submitterBtn) submitterBtn.removeAttribute('data-ha-confirmed');
            return;
        }
        var modal = document.getElementById('haGlobalConfirmModal');
        if (!modal) return;

        if (submitterBtn) {
            form._haLastSubmitter = submitterBtn;
        }

        // Run native HTML5 validation first (e.g. required reason fields) before opening confirm modal
        var skipValidity = form.noValidate || (submitterBtn && submitterBtn.formNoValidate);
        if (!skipValidity && typeof form.reportValidity === 'function' && !form.reportValidity()) {
            e.preventDefault();
            return;
        }

        e.preventDefault();
        openAdminConfirmModal(form, confirmSource, submitterBtn);
    });

    // Global Double-Submit Guard for Admin v2 POST forms & #haConfirmProceedBtn (BC170 ADM-01)
    var lockedAdminForms = [];

    function getAdminSubmitButtons(form, extraBtn) {
        var list = Array.prototype.slice.call(
            form.querySelectorAll('button[type="submit"], button:not([type]), button[type=""], input[type="submit"]')
        );
        var formId = (form.getAttribute && form.getAttribute('id')) || '';
        if (formId) {
            document.querySelectorAll('[form="' + formId.replace(/"/g, '\\"') + '"]').forEach(function (el) {
                if (isAdminSubmitButton(el) && list.indexOf(el) === -1) {
                    list.push(el);
                }
            });
        }
        // [DEF-BC173-OPS-04] Strictly accept ONLY real BUTTON or INPUT[type="submit"|"button"] elements;
        // NEVER push a <form> or non-button element so lockAdminForm can never overwrite form.innerHTML.
        if (extraBtn && extraBtn !== form && isAdminButtonLike(extraBtn) && list.indexOf(extraBtn) === -1) {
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
            if (!isAdminButtonLike(btn) || btn.dataset.haGuardApplied !== '1') return;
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

        var safeSubmitter = (submitter && submitter !== form && isAdminButtonLike(submitter)) ? submitter : null;

        // Preserve clicked submitter name/value in a hidden input BEFORE disabling it
        form.querySelectorAll('input[data-ha-submitter-mirror="1"]').forEach(function (el) {
            el.parentNode && el.parentNode.removeChild(el);
        });
        if (safeSubmitter && safeSubmitter.name && !safeSubmitter.disabled) {
            var mirror = document.createElement('input');
            mirror.type = 'hidden';
            mirror.name = safeSubmitter.name;
            mirror.value = safeSubmitter.value || '';
            mirror.setAttribute('data-ha-submitter-mirror', '1');
            form.appendChild(mirror);
        }

        var buttons = getAdminSubmitButtons(form, safeSubmitter);
        var primaryBtn = (safeSubmitter && buttons.indexOf(safeSubmitter) !== -1) ? safeSubmitter : (buttons[0] || null);
        form._haLockedButtons = buttons;

        buttons.forEach(function (btn) {
            if (!isAdminButtonLike(btn) || btn.dataset.haGuardApplied === '1') return;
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
        if (!e.target || typeof e.target.closest !== 'function') return;
        var btn = e.target.closest('button[type="submit"], button:not([type]), button[type=""], input[type="submit"]');
        if (!btn || !isAdminSubmitButton(btn) || btn.disabled) return;
        var form = btn.form || btn.closest('form');
        if (form) {
            form._haLastSubmitter = btn;
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        if (e.defaultPrevented) return;

        var rawSubmitter = e.submitter || form._haLastSubmitter || null;
        var submitter = (rawSubmitter && rawSubmitter !== form && isAdminSubmitButton(rawSubmitter)) ? rawSubmitter : null;

        var wasConfirmed = form.getAttribute('data-ha-confirmed') === '1'
            || (submitter && submitter.getAttribute('data-ha-confirmed') === '1');
        if (wasConfirmed) {
            form.removeAttribute('data-ha-confirmed');
            if (submitter) submitter.removeAttribute('data-ha-confirmed');
        } else {
            // [DEF-BC173-OPS-04] Support native submit (e.g. Enter key in input) on <form data-adm-confirm>
            var confirmSource = hasConfirmAttr(submitter) ? submitter : (hasConfirmAttr(form) ? form : null);
            if (confirmSource) {
                var modal = document.getElementById('haGlobalConfirmModal');
                if (modal) {
                    if (form.getAttribute('data-ha-submitting') === '1') {
                        e.preventDefault();
                        return;
                    }
                    var skipConfirmValidity = form.noValidate || (submitter && submitter.formNoValidate);
                    if (!skipConfirmValidity && typeof form.reportValidity === 'function' && !form.reportValidity()) {
                        e.preventDefault();
                        return;
                    }
                    e.preventDefault();
                    openAdminConfirmModal(form, confirmSource, submitter);
                    return;
                }
            }
        }

        if (!shouldLockAdminForm(form)) return;
        var skipLockValidity = form.noValidate || (submitter && submitter.formNoValidate);
        if (!skipLockValidity && typeof form.checkValidity === 'function' && !form.checkValidity()) return;
        if (form.getAttribute('data-ha-submitting') === '1') {
            e.preventDefault();
            return;
        }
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

            // [DEF-BC173-OPS-04] Only pass a real submit button belonging to f into requestSubmit(t)
            var validSubmitter = (
                t && t !== f
                && isAdminSubmitButton(t)
                && !t.disabled
                && (t.form === f || (typeof f.contains === 'function' && f.contains(t)))
            ) ? t : null;

            var skipValidity = f.noValidate || (validSubmitter && validSubmitter.formNoValidate);
            if (!skipValidity && typeof f.checkValidity === 'function' && !f.checkValidity()) {
                window.haCloseModal('haGlobalConfirmModal');
                if (typeof f.reportValidity === 'function') f.reportValidity();
                return;
            }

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
            f.setAttribute('data-ha-confirmed', '1');
            if (validSubmitter) {
                validSubmitter.setAttribute('data-ha-confirmed', '1');
            }
            if (validSubmitter && typeof f.requestSubmit === 'function') {
                try {
                    f.requestSubmit(validSubmitter);
                    f.removeAttribute('data-ha-confirmed');
                    validSubmitter.removeAttribute('data-ha-confirmed');
                    return;
                } catch (err) {
                    validSubmitter.removeAttribute('data-ha-confirmed');
                }
            } else if (!validSubmitter && typeof f.requestSubmit === 'function') {
                try {
                    f.requestSubmit();
                    f.removeAttribute('data-ha-confirmed');
                    return;
                } catch (err) {
                    // fallback below
                }
            }
            f.removeAttribute('data-ha-confirmed');
            if (validSubmitter) validSubmitter.removeAttribute('data-ha-confirmed');
            lockAdminForm(f, validSubmitter);
            if (typeof HTMLFormElement !== 'undefined' && HTMLFormElement.prototype && typeof HTMLFormElement.prototype.submit === 'function') {
                HTMLFormElement.prototype.submit.call(f);
            } else {
                f.submit();
            }
        });
    }
})();
