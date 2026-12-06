/* [T-UX-03] BookingOne Reusable Client-Side Double-Submit Guard for Transactional Forms */
(function (window, document) {
    'use strict';

    var GUARDED_FORMS = [];

    function getSubmitButtons(form) {
        return Array.prototype.slice.call(
            form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]')
        );
    }

    function restoreForm(form) {
        if (!form) return;
        form.dataset.boSubmitting = '0';
        form.removeAttribute('aria-busy');
        getSubmitButtons(form).forEach(function (btn) {
            if (btn.dataset.boGuardApplied === '1') {
                if (btn.tagName === 'INPUT') {
                    if (typeof btn.dataset.boOrigValue === 'string') {
                        btn.value = btn.dataset.boOrigValue;
                    }
                } else if (typeof btn.dataset.boOrigHtml === 'string') {
                    btn.innerHTML = btn.dataset.boOrigHtml;
                }
                btn.disabled = btn.dataset.boOrigDisabled === '1';
                btn.removeAttribute('aria-disabled');
                delete btn.dataset.boGuardApplied;
            }
        });
    }

    function attach(formOrSelector, options) {
        var form = typeof formOrSelector === 'string'
            ? document.querySelector(formOrSelector)
            : formOrSelector;
        if (!form || form.dataset.boDoubleSubmitAttached === '1') return;
        form.dataset.boDoubleSubmitAttached = '1';
        form.dataset.boSubmitting = '0';

        var opts = options || {};
        var processingText = opts.processingText || form.getAttribute('data-bo-processing-text') || 'Đang xử lý...';

        if (GUARDED_FORMS.indexOf(form) === -1) {
            GUARDED_FORMS.push(form);
        }

        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
                var firstInvalid = form.querySelector(':invalid');
                if (firstInvalid && typeof firstInvalid.focus === 'function') {
                    firstInvalid.focus();
                }
                return;
            }
            if (form.dataset.boSubmitting === '1') {
                event.preventDefault();
                return;
            }

            form.dataset.boSubmitting = '1';
            form.setAttribute('aria-busy', 'true');

            var submitter = event.submitter || null;
            var buttons = getSubmitButtons(form);
            var primaryBtn = (submitter && buttons.indexOf(submitter) !== -1) ? submitter : (buttons[0] || null);

            buttons.forEach(function (btn) {
                if (btn.dataset.boGuardApplied === '1') return;
                btn.dataset.boGuardApplied = '1';
                btn.dataset.boOrigDisabled = btn.disabled ? '1' : '0';
                if (btn.tagName === 'INPUT') {
                    btn.dataset.boOrigValue = btn.value;
                    if (btn === primaryBtn) {
                        btn.value = processingText;
                    }
                } else {
                    btn.dataset.boOrigHtml = btn.innerHTML;
                    if (btn === primaryBtn) {
                        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> ' + processingText;
                    }
                }
                btn.disabled = true;
                btn.setAttribute('aria-disabled', 'true');
            });
        });
    }

    function initAll() {
        document.querySelectorAll('form[data-bo-double-submit-guard]').forEach(function (form) {
            attach(form);
        });
    }

    window.addEventListener('pageshow', function () {
        GUARDED_FORMS.forEach(restoreForm);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }

    window.BookingOneFormGuard = {
        attach: attach,
        restore: restoreForm,
        initAll: initAll
    };
})(window, document);
